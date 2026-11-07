package index

import (
	"errors"
	"path/filepath"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

func journalOf(t *testing.T, path string) *Journal {
	t.Helper()
	var j *Journal
	if err := Read(path, func(r *ReadTx) error {
		var err error
		j, err = r.Journal()
		return err
	}); err != nil {
		t.Fatal(err)
	}
	return j
}

func journalUIDs(j *Journal) []uint32 {
	if j == nil {
		return nil
	}
	var uids []uint32
	for _, p := range j.Pairs {
		uids = append(uids, p.UID)
	}
	return uids
}

// TestTheRemovalJournalCoversEveryBatchOfAnExpunge: a folder's pairs are
// journalled once and expunged in batches (5.3 R6d to R6g). Each batch's
// record takes its pairs out of the journal; the journal stays until the
// last record, which also drops the pairs the expunge left (flagged ones,
// back to the candidate pool). A journal is never replaced while it is
// unresolved, and a removal it does not cover is refused.
func TestTheRemovalJournalCoversEveryBatchOfAnExpunge(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1), folderLine("G", 1),
		contentLine("c1"), contentLine("c2"), contentLine("c3"), contentLine("c4"),
		addLine("F", 1, "g1", "c1"), addLine("F", 2, "g2", "c2"), addLine("F", 3, "g3", "c3"),
		addLine("F", 4, "g4", "c4"), addLine("G", 1, "h1", "c1"))
	s.start(2)
	w := testWriter(s.path, 2)
	journal := Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: "alice", FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 1, GUID: "g1"}, {UID: 2, GUID: "g2"}, {UID: 3, GUID: "g3"}}}
	if err := w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 1, GUID: "g1"}}}); !errors.Is(err, ErrConflict) {
		t.Fatalf("a removal without a journal: %v", err)
	}
	if err := w.JournalRemoval(journal); err != nil {
		t.Fatal(err)
	}

	before := rawDump(t, s.path)
	other := journal
	other.Pairs = []Pair{{UID: 4, GUID: "g4"}}
	if err := w.JournalRemoval(other); !errors.Is(err, ErrConflict) {
		t.Errorf("a second journal over an unresolved one: %v", err)
	}
	for name, r := range map[string]Removal{
		"a pair the journal does not name": {Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
			Pairs: []Pair{{UID: 4, GUID: "g4"}}},
		"another folder": {Rseq: 2, Why: GoneRemoved, FGUID: guidOf("G"), UIDValidity: 1,
			Pairs: []Pair{{UID: 1, GUID: "h1"}}},
		"a pair named twice": {Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
			Pairs: []Pair{{UID: 1, GUID: "g1"}, {UID: 1, GUID: "g1"}}},
	} {
		if err := w.RecordRemoval(r); !errors.Is(err, ErrConflict) {
			t.Errorf("%s: %v", name, err)
		}
	}
	if rawDump(t, s.path) != before {
		t.Fatal("a refused journal or removal changed the index")
	}

	// The first batch: uid 1. The journal keeps uids 2 and 3.
	if err := w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 1, GUID: "g1"}}}); err != nil {
		t.Fatal(err)
	}
	if got := journalUIDs(journalOf(t, s.path)); len(got) != 2 || got[0] != 2 || got[1] != 3 {
		t.Fatalf("after the first batch the journal holds %v", got)
	}
	// The second batch: uid 2; uid 3 was flagged and the guard left it.
	if err := w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 2, GUID: "g2"}}}); err != nil {
		t.Fatal(err)
	}
	if got := journalUIDs(journalOf(t, s.path)); len(got) != 1 || got[0] != 3 {
		t.Fatalf("after the second batch the journal holds %v", got)
	}
	if err := w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1, Last: true}); err != nil {
		t.Fatal(err)
	}
	if j := journalOf(t, s.path); j != nil {
		t.Fatalf("the last record left the journal %+v", j)
	}
	for uid, why := range map[uint32]GoneWhy{1: GoneRemoved, 2: GoneRemoved, 3: Live} {
		if in := instanceOf(t, s.path, "F", 1, uid); in.GoneWhy != why {
			t.Errorf("uid %d is %s, want %s", uid, in.GoneWhy, why)
		}
	}
	// Resolved, the folder can be journalled again.
	if err := w.JournalRemoval(Journal{Job: "j20261106T051000Z-cc22dd", Mailbox: "alice", FGUID: guidOf("F"),
		UIDValidity: 1, Pairs: []Pair{{UID: 3, GUID: "g3"}}}); err != nil {
		t.Fatal(err)
	}
	// A last record that names every pair left clears it as well.
	if err := w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 3, GUID: "g3"}}}); err != nil {
		t.Fatal(err)
	}
	if j := journalOf(t, s.path); j != nil {
		t.Fatalf("a record of every pair left the journal %+v", j)
	}
}

// TestAConfirmationIsJudgedAlikeOnTheLiveAndTheRebuiltIndex: m1 holds c1
// and c2, and c2 is lost (live: the snapshot lacks its file; rebuilt: Holds
// says so). The read-back names every content the index records in the
// snapshot, lost ones too (they read back absent, so bad), on both.
func TestAConfirmationIsJudgedAlikeOnTheLiveAndTheRebuiltIndex(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1),
		contentLine("c1"), contentLine("c2"), addLine("F", 1, "g1", "c1"), addLine("F", 2, "g2", "c2"))
	w := testWriter(s.path, 1)
	if _, err := w.MarkLost(nil, []SHA{shaOf("c2")}, nil); err != nil {
		t.Fatal(err)
	}
	// A checkpoint snapshot after m1, so m1 is rebuilt from the checkpoint
	// as well as from its manifest.
	s.prepare("cp", header(ridOf(1), 1, 2, manifest.KindCheckpoint, snapHex("m1"), 12), 10, nil)
	cp := &s.sources[len(s.sources)-1]
	cp.Checkpoint = filepath.Join(s.dir, "cp-"+manifest.CheckpointName)
	if err := w.View(func(r *ReadTx) error {
		_, _, err := r.WriteCheckpoint(cp.Checkpoint, time.Unix(100, 0))
		return err
	}); err != nil {
		t.Fatal(err)
	}
	if _, err := w.CommitBatch(s.batches["cp"]); err != nil {
		t.Fatal(err)
	}
	paths := map[string]string{"live": s.path}
	for name, from := range map[string]*ReplaySource{"rebuilt from the manifests": nil, "rebuilt from the checkpoint": cp} {
		rebuilt := newIndex(t)
		if _, err := Replay(rebuilt, from, s.sources, ReplayOptions{
			Holds: func(_ SnapID, sha SHA) (bool, error) { return sha != shaOf("c2"), nil },
		}); err != nil {
			t.Fatal(err)
		}
		paths[name] = rebuilt
	}
	for name, path := range paths {
		w := testWriter(path, 1)
		if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1")}}); err == nil {
			t.Errorf("%s: a read-back that leaves the lost content out was accepted", name)
		}
		if _, err := w.Confirm(Confirmation{Snapshot: snapID("m1"), At: 5, Good: []SHA{shaOf("c1")},
			Bad: []BadContent{{SHA: shaOf("c2"), Why: BadMismatch}}}); err != nil {
			t.Errorf("%s: a read-back that names every content: %v", name, err)
		}
	}
}

// TestAReplayOverAFailedReplayIsRefused: a rebuild that fails after some
// chunks committed leaves rows but no snapshot; a second Replay onto that
// file is refused rather than counting its contents twice.
func TestAReplayOverAFailedReplayIsRefused(t *testing.T) {
	s := newScenario(t)
	s.run()
	path := newIndex(t)
	calls := 0
	boom := errors.New("restic ls failed")
	_, err := Replay(path, nil, s.sources, ReplayOptions{chunk: 2,
		Holds: func(SnapID, SHA) (bool, error) {
			if calls++; calls == 2 {
				return false, boom
			}
			return true, nil
		}})
	if !errors.Is(err, boom) {
		t.Fatalf("the failing replay: %v", err)
	}
	if _, err := Replay(path, nil, s.sources, ReplayOptions{}); !errors.Is(err, ErrNotFresh) {
		t.Fatalf("a replay over a failed replay: %v", err)
	}
}

// TestARebuildResetsTheModeAndAgeSeen: a rebuild file created with the
// archive's meta (mode_seen copy-delete, age_seen 30) reads copy and
// unbounded after Replay, so the removal grace starts again (3.4, 5.6).
func TestARebuildResetsTheModeAndAgeSeen(t *testing.T) {
	s := newScenario(t)
	s.run()
	path := filepath.Join(t.TempDir(), "rebuild", testAID, "index.db")
	m := testMeta()
	m.ModeSeen, m.AgeSeen = "copy-delete", 30
	if err := Create(path, m); err != nil {
		t.Fatal(err)
	}
	if _, err := Replay(path, s.cp, s.sources, ReplayOptions{Now: 7}); err != nil {
		t.Fatal(err)
	}
	if err := Read(path, func(r *ReadTx) error {
		got, err := r.Meta()
		if err != nil {
			return err
		}
		if got.Mode() != "copy" {
			t.Errorf("mode %q after a rebuild", got.Mode())
		}
		if days, bounded := got.Age(); bounded {
			t.Errorf("age %d bounded after a rebuild", days)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

// TestAListingClearsTheRemovalJournal: the copy's listing resolves a
// journal a crash left (5.3, crash and restart). ClearJournal clears the
// journal of the job it names, does nothing without one, and refuses
// another job's; the journal keeps whether it was a clean-up's.
func TestAListingClearsTheRemovalJournal(t *testing.T) {
	s := newSmall(t)
	s.start(1)
	s.batch("m1", 1, 1, manifest.KindContent, mailboxAlice(), folderLine("F", 1), contentLine("c1"),
		addLine("F", 1, "g1", "c1"))
	w := testWriter(s.path, 1)
	if err := w.ClearJournal("j20261106T041000Z-aa11bb"); err != nil {
		t.Fatalf("no journal to clear: %v", err)
	}
	journal := Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: "alice", FGUID: guidOf("F"), UIDValidity: 1,
		Pairs: []Pair{{UID: 1, GUID: "g1"}}, Cleanup: true}
	if err := w.JournalRemoval(journal); err != nil {
		t.Fatal(err)
	}
	if j := journalOf(t, s.path); j == nil || !j.Cleanup || j.Why() != GoneCleanup || len(j.Pairs) != 1 {
		t.Fatalf("journal %+v", j)
	}
	if err := w.ClearJournal("j20261106T051000Z-cc22dd"); !errors.Is(err, ErrConflict) {
		t.Errorf("another job's journal: %v", err)
	}
	if err := w.ClearJournal(journal.Job); err != nil {
		t.Fatal(err)
	}
	if j := journalOf(t, s.path); j != nil {
		t.Errorf("journal %+v after its clearing", j)
	}
	journal.Cleanup = false
	if err := w.JournalRemoval(journal); err != nil {
		t.Fatal(err)
	}
	if j := journalOf(t, s.path); j == nil || j.Cleanup || j.Why() != GoneRemoved {
		t.Errorf("journal %+v", j)
	}
}
