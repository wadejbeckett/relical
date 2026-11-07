package index

import (
	"errors"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// small is a short history for one property: one mailbox (alice), its
// manifests written to files so a rebuild can read them.
type small struct {
	*scenario
	path string
}

func newSmall(t *testing.T) *small {
	return &small{scenario: &scenario{t: t, dir: t.TempDir(), batches: map[string]Batch{}}, path: newIndex(t)}
}

// batch prepares a manifest of run rseq and commits it.
func (s *small) batch(name string, rseq uint32, batch int, kind string, lines ...manifest.Line) {
	s.t.Helper()
	prev := ""
	if n := len(s.sources); n > 0 {
		prev = s.sources[n-1].Snapshot.String()
	}
	s.prepare(name, header(ridOf(int(rseq)), rseq, batch, kind, prev, int(rseq)*10+batch), 10, lines)
	if _, err := testWriter(s.path, 1).CommitBatch(s.batches[name]); err != nil {
		s.t.Fatalf("commit %s: %v", name, err)
	}
}

func (s *small) start(rseq uint32) {
	s.t.Helper()
	if _, err := testWriter(s.path, 1).StartRun(ridOf(int(rseq)), int64(rseq)*1000); err != nil {
		s.t.Fatal(err)
	}
}

func (s *small) rebuild() string {
	s.t.Helper()
	path := newIndex(s.t)
	res, err := Replay(path, nil, s.sources, ReplayOptions{Now: 9, chunk: 2})
	if err != nil {
		s.t.Fatal(err)
	}
	if res.Skipped != 0 || len(res.Truncated) != 0 || len(res.Unreadable) != 0 || len(res.Foreign) != 0 {
		s.t.Fatalf("rebuild %+v", res)
	}
	return path
}

func instanceOf(t *testing.T, path string, f string, uidv, uid uint32) Instance {
	t.Helper()
	var in Instance
	if err := Read(path, func(r *ReadTx) error {
		var ok bool
		var err error
		in, ok, err = r.instance(guidOf(f), uidv, uid)
		if err == nil && !ok {
			t.Fatalf("no instance %s/%d/%d", f, uidv, uid)
		}
		return err
	}); err != nil {
		t.Fatal(err)
	}
	return in
}

func mailboxAlice() manifest.Line {
	return &manifest.Mailbox{Mbx: 1, Local: "alice", InboxGUID: hexOf("inbox alice", 32)}
}

func folderLine(name string, uidv uint32) manifest.Line {
	return &manifest.Folder{Mbx: 1, FGUID: guidHex(name), UIDValidity: uidv, Name: "INBOX." + name}
}

func contentLine(c string) manifest.Line { return &manifest.Content{SHA: shaHex(c), Size: 100} }

func addLine(f string, uid uint32, guid, c string) manifest.Line {
	return &manifest.Add{FGUID: guidHex(f), UID: uid, GUID: guid, SHA: shaHex(c), Size: 100, Recv: 1000, Flags: "S"}
}

func removalLine(f string, uidv, uid uint32, guid, c string) manifest.Line {
	return &manifest.Removal{FGUID: guidHex(f), UIDValidity: uidv, UID: uid, GUID: guid, SHA: shaHex(c),
		Job: "j20261106T041000Z-aa11bb", Removed: "2026-11-06T04:10:22Z", VerifiedSnapshot: snapHex("m1"),
		Reason: manifest.ReasonAge}
}

// TestARemovalIsMatchedByItsOwnUIDValidity records a removal whose folder
// got a new UIDVALIDITY between the expunge and the record (a crash, then a
// listing that found the folder recreated), and a manifest whose `folder`
// line of the new UIDVALIDITY comes before the `removal` line of the old
// one. The message stays recorded as removed by Relical in the live index
// and in an index rebuilt from the manifests.
func TestARemovalIsMatchedByItsOwnUIDValidity(t *testing.T) {
	journal := Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: "alice", FGUID: guidOf("F"), UIDValidity: 10,
		Pairs: []Pair{{UID: 5, GUID: "g5"}}}
	removal := Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 10, Pairs: journal.Pairs}
	check := func(s *small, name string) {
		t.Helper()
		for _, p := range []string{s.path, s.rebuild()} {
			if in := instanceOf(t, p, "F", 10, 5); in.GoneWhy != GoneRemoved || in.GoneRseq != 2 {
				t.Errorf("%s: the removed message is recorded as %+v", name, in)
			}
		}
		if got, want := logicalDump(t, s.rebuild()), logicalDump(t, s.path); got != want {
			t.Errorf("%s: the rebuild differs:\n%s", name, diff(want, got))
		}
	}

	t.Run("recorded after the folder changed", func(t *testing.T) {
		s := newSmall(t)
		s.start(1)
		s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 10), contentLine("c5"), addLine("F", 5, "g5", "c5"))
		s.start(2)
		w := testWriter(s.path, 2)
		if err := w.JournalRemoval(journal); err != nil {
			t.Fatal(err)
		}
		// The expunge ran; the process stopped before RecordRemoval. The
		// next listing finds the folder with a new UIDVALIDITY.
		s.batch("m2", 2, 1, manifest.KindEvents, folderLine("F", 11))
		if in := instanceOf(t, s.path, "F", 10, 5); in.GoneWhy != GoneFolder {
			t.Fatalf("before the record: %+v", in)
		}
		if err := w.RecordRemoval(removal); err != nil {
			t.Fatal(err)
		}
		s.batch("m3", 2, 2, manifest.KindEvents, removalLine("F", 10, 5, "g5", "c5"))
		check(s, "recorded after the folder changed")
	})

	t.Run("a folder line before the removal line", func(t *testing.T) {
		s := newSmall(t)
		s.start(1)
		s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 10), contentLine("c5"), addLine("F", 5, "g5", "c5"))
		s.start(2)
		w := testWriter(s.path, 2)
		if err := w.JournalRemoval(journal); err != nil {
			t.Fatal(err)
		}
		if err := w.RecordRemoval(removal); err != nil {
			t.Fatal(err)
		}
		s.batch("m2", 2, 1, manifest.KindEvents, folderLine("F", 11), removalLine("F", 10, 5, "g5", "c5"))
		check(s, "a folder line before the removal line")
	})

	t.Run("refusals", func(t *testing.T) {
		s := newSmall(t)
		s.start(1)
		s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 10), contentLine("c5"), addLine("F", 5, "g5", "c5"))
		w := testWriter(s.path, 2)
		if err := w.JournalRemoval(journal); err != nil {
			t.Fatal(err)
		}
		before := rawDump(t, s.path)
		for name, r := range map[string]Removal{
			"no UIDVALIDITY":      {Rseq: 1, Why: GoneRemoved, FGUID: guidOf("F"), Pairs: journal.Pairs},
			"another UIDVALIDITY": {Rseq: 1, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 11, Pairs: journal.Pairs},
			"an unknown folder":   {Rseq: 1, Why: GoneRemoved, FGUID: guidOf("G"), UIDValidity: 10, Pairs: journal.Pairs},
		} {
			if err := w.RecordRemoval(r); err == nil {
				t.Errorf("%s: accepted", name)
			}
		}
		if rawDump(t, s.path) != before {
			t.Fatal("a refused removal changed the index")
		}
	})
}

// clean clears every folder's dirty mark, as a listing that begins now.
func clean(t *testing.T, path string, folders ...string) {
	t.Helper()
	w := testWriter(path, 1)
	var seen uint64
	if err := w.View(func(r *ReadTx) error { seen = r.DirtySeq(); return nil }); err != nil {
		t.Fatal(err)
	}
	var states []FolderState
	for _, f := range folders {
		states = append(states, FolderState{FGUID: guidOf(f), Seen: seen})
	}
	if err := w.UpdateFolders(states); err != nil {
		t.Fatal(err)
	}
}

// A listing that began before a content was marked bad never clears the
// folder's dirty mark; one that began after it does.
func TestADirtyMarkOutlivesAnEarlierListing(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("FA", 1), contentLine("c1"), addLine("FA", 1, "ga", "c1"))
	w := testWriter(s.path, 1)
	var before uint64
	if err := w.View(func(r *ReadTx) error { before = r.DirtySeq(); return nil }); err != nil {
		t.Fatal(err)
	}
	if _, err := w.MarkBad([]SHA{shaOf("c1")}, BadMismatch, nil); err != nil {
		t.Fatal(err)
	}
	if err := w.UpdateFolders([]FolderState{{FGUID: guidOf("FA"), Seen: before}}); err != nil {
		t.Fatal(err)
	}
	if got := dirtyFolders(t, s.path); got != "FA" {
		t.Fatalf("a listing older than the mark cleared it: dirty %q", got)
	}
	clean(t, s.path, "FA")
	if got := dirtyFolders(t, s.path); got != "" {
		t.Errorf("a listing newer than the mark left dirty %q", got)
	}
}

func dirtyFolders(t *testing.T, path string) string {
	t.Helper()
	var names []string
	if err := Read(path, func(r *ReadTx) error {
		return r.ForEachFolder(func(f Folder) error {
			if f.Dirty {
				names = append(names, strings.TrimPrefix(f.Name(), "INBOX."))
			}
			return nil
		})
	}); err != nil {
		t.Fatal(err)
	}
	sort.Strings(names)
	return strings.Join(names, " ")
}

// TestBadAndLostContentsDirtyTheFoldersOfTheirLiveInstances: c1 is live in
// FA and gone from FB, c2 live in FC. A bad or lost content marks dirty
// exactly the folders holding a live instance of it, so the next run
// re-stages it there.
func TestBadAndLostContentsDirtyTheFoldersOfTheirLiveInstances(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("FA", 1), folderLine("FB", 2), folderLine("FC", 3),
		contentLine("c1"), contentLine("c2"), addLine("FA", 1, "ga", "c1"), addLine("FB", 1, "gb", "c1"), addLine("FC", 1, "gc", "c2"))
	s.batch("m2", 1, 2, manifest.KindEvents, &manifest.Gone{FGUID: guidHex("FB"), UID: 1, Why: manifest.WhyMailbox})
	w := testWriter(s.path, 1)
	all := []string{"FA", "FB", "FC"}
	if got := dirtyFolders(t, s.path); got != "" {
		t.Fatalf("dirty from the start: %q", got)
	}
	for _, c := range []struct {
		name string
		do   func() error
		want string
	}{
		{"a read-back that found c1 bad", func() error {
			_, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c2")},
				Bad: []BadContent{{SHA: shaOf("c1"), Why: BadMismatch}}})
			return err
		}, "FA"},
		{"c1 marked bad", func() error { _, err := w.MarkBad([]SHA{shaOf("c1")}, BadMismatch, nil); return err }, "FA"},
		{"m1 lost", func() error { _, err := w.MarkLost([]SnapID{snapID("m1")}, nil, nil); return err }, "FA FC"},
		{"c1 lost", func() error { _, err := w.MarkLost(nil, []SHA{shaOf("c1")}, nil); return err }, "FA"},
	} {
		clean(t, s.path, all...)
		if err := c.do(); err != nil {
			t.Fatalf("%s: %v", c.name, err)
		}
		if got := dirtyFolders(t, s.path); got != c.want {
			t.Errorf("%s: dirty folders %q, want %q", c.name, got, c.want)
		}
	}
}

func TestApplyExemptRegistersARestoreFolder(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("FA", 1))
	if err := testWriter(s.path, 1).ApplyExempt(guidOf("FA"), restoreID); err != nil {
		t.Fatal(err)
	}
	if err := Read(s.path, func(r *ReadTx) error {
		f, _, err := r.Folder(guidOf("FA"))
		if f.Exempt != restoreID {
			t.Errorf("folder %+v", f)
		}
		return err
	}); err != nil {
		t.Fatal(err)
	}
}

// TestABatchOfAnotherArchiveIsRefused: the same batch is accepted with the
// index's archive id and refused with another one.
func TestABatchOfAnotherArchiveIsRefused(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	b := s.batches["b6"]
	b.Snapshot = snapID("x")
	b.Lines = []manifest.Line{&manifest.Content{SHA: shaHex("new"), Size: 1}}

	same := filepath.Join(t.TempDir(), "same.db")
	copyFile(t, path, same)
	if _, err := testWriter(same, 1).CommitBatch(b); err != nil {
		t.Fatalf("the batch of this archive: %v", err)
	}
	before := rawDump(t, path)
	b.Header.AID = "a0000000000000000"
	if _, err := testWriter(path, 1).CommitBatch(b); !errors.Is(err, ErrConflict) {
		t.Fatalf("the batch of another archive: %v", err)
	}
	if rawDump(t, path) != before {
		t.Fatal("a refused batch changed the index")
	}
}

// TestUnloseSkipsAContentStagedAgainElsewhere: after a rollback the live
// message's content c1 was staged again in m2; when m1 comes back, the
// removed message's content c2 is confirmed again and c1 stays with m2.
func TestUnloseSkipsAContentStagedAgainElsewhere(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1),
		contentLine("c1"), contentLine("c2"), addLine("F", 1, "g1", "c1"), addLine("F", 2, "g2", "c2"))
	w := testWriter(s.path, 1)
	if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1"), shaOf("c2")}}); err != nil {
		t.Fatal(err)
	}
	if err := w.JournalRemoval(Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: "alice", FGUID: guidOf("F"),
		UIDValidity: 1, Pairs: []Pair{{UID: 2, GUID: "g2"}}}); err != nil {
		t.Fatal(err)
	}
	if err := w.RecordRemoval(Removal{Rseq: 1, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 2, GUID: "g2"}}}); err != nil {
		t.Fatal(err)
	}
	if _, err := w.MarkLost([]SnapID{snapID("m1")}, nil, nil); err != nil {
		t.Fatal(err)
	}
	s.start(2)
	s.batch("m2", 2, 1, manifest.KindContent, contentLine("c1"))
	skipped, aid, err := w.Unlose(snapID("m1"), []SHA{shaOf("c1"), shaOf("c2")}, 7,
		&Alarm{Kind: AlarmIntegrity, Raised: 7, Detail: []byte(`{"detail":"1 content failed read-back"}`)})
	if err != nil {
		t.Fatal(err)
	}
	if len(skipped) != 1 || skipped[0] != shaOf("c1") || aid == "" {
		t.Errorf("skipped %v, alarm %q", skipped, aid)
	}
	if err := Read(s.path, func(r *ReadTx) error {
		m1, _, _ := r.Snapshot(snapID("m1"))
		m2, _, _ := r.Snapshot(snapID("m2"))
		c1, _, _ := r.Content(shaOf("c1"))
		c2, _, _ := r.Content(shaOf("c2"))
		if m1.State != SnapOK || c2.State != ContentConfirmed || c2.ConfirmedAt != 7 || c2.Snap != m1.N {
			t.Errorf("m1 %+v c2 %+v", m1, c2)
		}
		if c1.State != ContentPending || c1.Snap != m2.N {
			t.Errorf("c1 %+v", c1)
		}
		if a, ok, _ := r.Alarm(aid); !ok || a.Kind != AlarmIntegrity {
			t.Errorf("alarm %s %+v", aid, a)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

// TestConfirmCoversEveryContentOfTheBatch: a read-back that leaves a
// content of the batch unclassified is refused, and the batch stays
// pending.
func TestConfirmCoversEveryContentOfTheBatch(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1),
		contentLine("c1"), contentLine("c2"), addLine("F", 1, "g1", "c1"), addLine("F", 2, "g2", "c2"))
	w := testWriter(s.path, 1)
	before := rawDump(t, s.path)
	for name, c := range map[string]Confirmation{
		"one of two":       {Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1")}},
		"one twice":        {Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1"), shaOf("c2")}, Bad: []BadContent{{SHA: shaOf("c1")}}},
		"none":             {Snapshot: snapID("m1"), At: 5},
		"an extra":         {Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1"), shaOf("c2"), shaOf("c3")}},
		"another snapshot": {Snapshot: snapID("none"), At: 5},
	} {
		if _, err := w.Confirm(c); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	if rawDump(t, s.path) != before {
		t.Fatal("a refused confirmation changed the index")
	}
	if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c2")},
		Bad: []BadContent{{SHA: shaOf("c1"), Why: BadMismatch}}}); err != nil {
		t.Fatal(err)
	}
	if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 6, Good: []SHA{shaOf("c2")},
		Bad: []BadContent{{SHA: shaOf("c1"), Why: BadMismatch}}}); !errors.Is(err, ErrNotFound) {
		t.Fatalf("a second confirmation: %v", err)
	}
}

// TestAContentStagedAgainLeavesItsOldBatch: c1 of the unconfirmed m1 is
// lost and staged again in m2; m1's read-back then covers c2 alone.
func TestAContentStagedAgainLeavesItsOldBatch(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1),
		contentLine("c1"), contentLine("c2"), addLine("F", 1, "g1", "c1"), addLine("F", 2, "g2", "c2"))
	w := testWriter(s.path, 1)
	if _, err := w.MarkLost(nil, []SHA{shaOf("c1")}, nil); err != nil {
		t.Fatal(err)
	}
	s.batch("m2", 1, 2, manifest.KindContent, contentLine("c1"))
	if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c2")}}); err != nil {
		t.Fatal(err)
	}
	if _, err := w.Confirm(Confirmation{Snapshot: snapID("m2"), At: 5, Good: []SHA{shaOf("c1")}}); err != nil {
		t.Fatal(err)
	}
}

// TestReplayLeavesOutSourcesOfAnotherArchive: a manifest of another
// archive is reported and not imported; a checkpoint of another archive is
// refused before anything is written.
func TestReplayLeavesOutSourcesOfAnotherArchive(t *testing.T) {
	s := newScenario(t)
	s.run()
	foreign := newScenario(t)
	h := header(ridOf(9), 9, 1, manifest.KindContent, "", 50)
	h.AID = "a0000000000000000"
	foreign.prepare("other", h, 10, []manifest.Line{
		&manifest.Mailbox{Mbx: 7, Local: "carol", InboxGUID: hexOf("inbox carol", 32)},
		&manifest.Folder{Mbx: 7, FGUID: guidHex("other"), UIDValidity: 1, Name: "INBOX"},
		contentLine("other"), addLine("other", 1, "go", "other"),
	})
	srcs := append(append([]ReplaySource{}, s.sources...), foreign.sources...)

	want := newIndex(t)
	if _, err := Replay(want, s.cp, s.sources, ReplayOptions{}); err != nil {
		t.Fatal(err)
	}
	path := newIndex(t)
	res, err := Replay(path, s.cp, srcs, ReplayOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Foreign) != 1 || res.Foreign[0] != snapID("other") {
		t.Fatalf("result %+v", res)
	}
	if got := logicalDump(t, path); got != logicalDump(t, want) {
		t.Fatalf("the other archive's manifest was imported:\n%s", diff(logicalDump(t, want), got))
	}

	// The index of another archive: the checkpoint is refused untouched,
	// and every manifest is left out.
	other := filepath.Join(t.TempDir(), "archive", "a0000000000000000", "index.db")
	m := testMeta()
	m.AID = "a0000000000000000"
	if err := Create(other, m); err != nil {
		t.Fatal(err)
	}
	empty := rawDump(t, other)
	if _, err := Replay(other, s.cp, s.sources, ReplayOptions{}); !errors.Is(err, ErrForeign) {
		t.Fatalf("a checkpoint of another archive: %v", err)
	}
	if rawDump(t, other) != empty {
		t.Fatal("a refused checkpoint wrote to the index")
	}
	res, err = Replay(other, nil, s.sources, ReplayOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if res.Snapshots != 0 || len(res.Foreign) != len(s.sources) {
		t.Fatalf("result %+v", res)
	}
}

// TestARebuiltIndexListsItsSnapshotsAsPending: after a rebuild every
// snapshot holding pending contents has its pend row with their count, so
// the normal runs confirm them again.
func TestARebuiltIndexListsItsSnapshotsAsPending(t *testing.T) {
	s := newScenario(t)
	s.run()
	for _, cp := range []*ReplaySource{nil, s.cp} {
		path := newIndex(t)
		if _, err := Replay(path, cp, s.sources, ReplayOptions{chunk: 2}); err != nil {
			t.Fatal(err)
		}
		got := map[SnapID]uint32{}
		var sums []int64
		if err := Read(path, func(r *ReadTx) error {
			return r.ForEachPending(func(p Pending) error {
				got[p.Snap] = p.Contents
				sums = append(sums, p.ManifestSize)
				return nil
			})
		}); err != nil {
			t.Fatal(err)
		}
		want := map[SnapID]uint32{snapID("b1"): 2, snapID("b3"): 2, snapID("b5"): 1}
		if len(got) != len(want) {
			t.Fatalf("checkpoint %v: pending %v", cp != nil, got)
		}
		for id, n := range want {
			if got[id] != n {
				t.Errorf("checkpoint %v: snapshot %s pending %d, want %d", cp != nil, id.String()[:8], got[id], n)
			}
		}
		if cp == nil {
			for _, n := range sums {
				if n == 0 {
					t.Errorf("a pend row rebuilt from a manifest has no manifest sum")
				}
			}
		}
		w := testWriter(path, 1)
		for id, shas := range map[string][]SHA{"b1": {shaOf("c1"), shaOf("c2")}, "b3": {shaOf("c3"), shaOf("c4")}, "b5": {shaOf("c5")}} {
			if _, err := w.Confirm(Confirmation{Snapshot: snapID(id), At: 100, Good: shas}); err != nil {
				t.Errorf("checkpoint %v: confirm %s: %v", cp != nil, id, err)
			}
		}
	}
}

// TestABatchIsRecordedWhenTheMoveAfterItFails: the batch transaction
// commits, then the move of its new contents out of `cnew` cannot open the
// file. CommitBatch reports the batch as recorded, and the next one
// finishes the move.
func TestABatchIsRecordedWhenTheMoveAfterItFails(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.prepare("m1", header(ridOf(1), 1, 1, manifest.KindContent, "", 11), 10, []manifest.Line{
		mailboxAlice(), folderLine("F", 1), contentLine("c1"), addLine("F", 1, "g1", "c1")})
	w := testWriter(s.path, 1)
	away := s.path + ".away"
	armed := false
	w.hook = func(p string) {
		switch {
		case p == "put snapid":
			armed = true
		case armed && p == "commit":
			armed = false
			if err := os.Rename(s.path, away); err != nil {
				t.Fatal(err)
			}
		}
	}
	n, err := w.CommitBatch(s.batches["m1"])
	if err != nil || n == 0 {
		t.Fatalf("CommitBatch: %d %v", n, err)
	}
	if err := os.Rename(away, s.path); err != nil {
		t.Fatal(err)
	}
	moved := func() (left int) {
		if err := Read(s.path, func(r *ReadTx) error {
			if c, ok, err := r.Content(shaOf("c1")); err != nil || !ok || c.N == 0 {
				t.Errorf("c1 %+v %v %v", c, ok, err)
			}
			return r.b(bCnew).ForEach(func(k, v []byte) error { left++; return nil })
		}); err != nil {
			t.Fatal(err)
		}
		return left
	}
	if moved() != 1 {
		t.Fatal("the move was not interrupted")
	}
	w.hook = nil
	s.batch("m2", 1, 2, manifest.KindEvents)
	if moved() != 0 {
		t.Fatal("the next batch did not finish the move")
	}
}

// An add for a UID recorded gone with its folder, of the same message and
// content, brings the instance back live (a listing had left the folder
// out), in the live index and in one rebuilt from the manifests; an add of
// another message under a recorded UID is refused.
func TestAnAddBringsBackAnInstanceGoneWithItsFolder(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("FA", 1), contentLine("c1"), addLine("FA", 1, "ga", "c1"))
	s.batch("m2", 1, 2, manifest.KindEvents, &manifest.FolderGone{FGUID: guidHex("FA")})
	if in := instanceOf(t, s.path, "FA", 1, 1); in.Live() {
		t.Fatalf("instance %+v", in)
	}
	s.start(2)
	s.batch("m3", 2, 1, manifest.KindEvents, folderLine("FA", 1), addLine("FA", 1, "ga", "c1"))
	for _, path := range []string{s.path, s.rebuild()} {
		if in := instanceOf(t, path, "FA", 1, 1); !in.Live() || in.AddedRseq != 1 {
			t.Errorf("the instance did not come back: %+v", in)
		}
	}
	s.batch("m4", 2, 2, manifest.KindEvents, &manifest.Gone{FGUID: guidHex("FA"), UID: 1, Why: manifest.WhyMailbox})
	s.prepare("m5", header(ridOf(2), 2, 3, manifest.KindEvents, s.sources[len(s.sources)-1].Snapshot.String(), 23), 10,
		[]manifest.Line{addLine("FA", 1, "another", "c1")})
	if _, err := testWriter(s.path, 1).CommitBatch(s.batches["m5"]); err == nil {
		t.Error("an add of another message under a recorded UID was accepted")
	}
}

// TestAckOfAnIntegrityAlarmRecordsItsUnknownSnapshots: acknowledging an
// integrity alarm puts the snapshots it names that the index does not
// know into ackedsnap, and leaves out the ones it knows; another kind
// (index-behind) records none.
func TestAckOfAnIntegrityAlarmRecordsItsUnknownSnapshots(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1), contentLine("c1"), addLine("F", 1, "g1", "c1"))
	w := testWriter(s.path, 1)
	integrity, err := w.Alarm(Alarm{Kind: AlarmIntegrity, Raised: 5, Detail: []byte(`{"detail":"unread"}`),
		Snapshots: []SnapID{snapID("m1"), snapID("orphan")}})
	if err != nil {
		t.Fatal(err)
	}
	behind, err := w.Alarm(Alarm{Kind: AlarmIndexBehind, Raised: 5, Detail: []byte(`{"detail":"behind"}`),
		Snapshots: []SnapID{snapID("behind")}})
	if err != nil {
		t.Fatal(err)
	}
	for _, id := range []string{integrity, behind} {
		if err := w.Ack(id, "admin", 6); err != nil {
			t.Fatal(err)
		}
	}
	if err := Read(s.path, func(r *ReadTx) error {
		for name, want := range map[string]bool{"orphan": true, "m1": false, "behind": false} {
			if _, ok := r.AckedSnapshot(snapID(name)); ok != want {
				t.Errorf("%s in ackedsnap: %v", name, ok)
			}
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}
