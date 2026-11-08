package index

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

func TestOpenForWritingAMissingFileFails(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "index.db")
	w := testWriter(path, 1)
	if _, err := w.StartRun(ridOf(1), 1); !errors.Is(err, ErrMissing) {
		t.Fatalf("write to a missing index: %v, want ErrMissing", err)
	}
	if err := Read(path, func(*ReadTx) error { return nil }); !errors.Is(err, ErrMissing) {
		t.Fatalf("read of a missing index: %v, want ErrMissing", err)
	}
	if err := w.View(func(*ReadTx) error { return nil }); !errors.Is(err, ErrMissing) {
		t.Fatalf("view of a missing index: %v, want ErrMissing", err)
	}
	if _, err := os.Stat(path); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("an open created the index: %v", err)
	}

	// An empty file (a crash of whatever made it) is refused, not
	// initialised as a fresh database.
	if err := os.WriteFile(path, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := w.StartRun(ridOf(1), 1); !errors.Is(err, ErrNotIndex) {
		t.Fatalf("write to an empty file: %v, want ErrNotIndex", err)
	}
	if st, _ := os.Stat(path); st.Size() != 0 {
		t.Fatalf("the empty file was written to: %d bytes", st.Size())
	}
}

func TestCreateRefusesAnExistingIndexAndAnOpenDirectory(t *testing.T) {
	path := newIndex(t)
	before := rawDump(t, path)
	m := testMeta()
	m.DomainName = "other.example.test"
	if err := Create(path, m); err == nil {
		t.Fatal("Create over an existing index succeeded")
	}
	if rawDump(t, path) != before {
		t.Fatal("a refused Create changed the index")
	}
	st, _ := os.Stat(path)
	if st.Mode().Perm() != 0o600 {
		t.Fatalf("mode %v", st.Mode().Perm())
	}
	if dst, _ := os.Stat(filepath.Dir(path)); dst.Mode().Perm() != 0o700 {
		t.Fatalf("directory mode %v", dst.Mode().Perm())
	}

	open := filepath.Join(t.TempDir(), "open")
	if err := os.Mkdir(open, 0o755); err != nil {
		t.Fatal(err)
	}
	if err := Create(filepath.Join(open, "index.db"), testMeta()); err == nil {
		t.Fatal("Create in a directory open to others succeeded")
	}
	bad := testMeta()
	bad.AID = "a123"
	if err := Create(filepath.Join(t.TempDir(), "x", "index.db"), bad); err == nil {
		t.Fatal("Create with a bad archive id succeeded")
	}
}

func TestAFileThatIsNotAnIndexIsRefused(t *testing.T) {
	path := filepath.Join(t.TempDir(), "index.db")
	if err := os.WriteFile(path, []byte(strings.Repeat("not bbolt ", 1000)), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := Read(path, func(*ReadTx) error { return nil }); !errors.Is(err, ErrNotIndex) {
		t.Fatalf("read: %v", err)
	}
}

func TestAbsentModeAndAgeReadAsCopyAndUnbounded(t *testing.T) {
	path := newIndex(t)
	var m Meta
	if err := Read(path, func(r *ReadTx) error { var err error; m, err = r.Meta(); return err }); err != nil {
		t.Fatal(err)
	}
	if m.Mode() != "copy" {
		t.Fatalf("mode %q", m.Mode())
	}
	if _, bounded := m.Age(); bounded {
		t.Fatal("an absent age_seen reads bounded")
	}
	if m.Schema != Schema || m.AID != testAID || m.State != "active" {
		t.Fatalf("meta %+v", m)
	}
	w := testWriter(path, 1)
	if err := w.UpdateMeta(func(m *Meta) error { m.ModeSeen, m.AgeSeen = "copy-delete", 730; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := w.UpdateMeta(func(m *Meta) error { m.AID = "a0000000000000000"; return nil }); !errors.Is(err, ErrConflict) {
		t.Fatalf("changing the archive id: %v", err)
	}
	if err := Read(path, func(r *ReadTx) error { var err error; m, err = r.Meta(); return err }); err != nil {
		t.Fatal(err)
	}
	if d, bounded := m.Age(); m.Mode() != "copy-delete" || !bounded || d != 730 {
		t.Fatalf("mode %q age %d %v", m.Mode(), d, bounded)
	}
	// Clearing them (as a rebuild, adoption or resumption does) deletes the
	// keys, so they read as absent again.
	if err := w.UpdateMeta(func(m *Meta) error { m.ModeSeen, m.AgeSeen = "", 0; return nil }); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(rawDump(t, path), fmt.Sprintf("%x", "mode_seen")) {
		t.Fatal("mode_seen is still stored")
	}
}

func TestScenarioRecordsEveryTransaction(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	err := Read(path, func(r *ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		if m.LastRseq != 3 || m.LastCheckpointRseq != 2 || m.LastRunOK || m.LastFullListing == 0 || m.ModeSeen != "copy-delete" {
			t.Errorf("meta %+v", m)
		}
		c1, _, _ := r.Content(shaOf("c1"))
		c3, _, _ := r.Content(shaOf("c3"))
		c4, _, _ := r.Content(shaOf("c4"))
		c5, _, _ := r.Content(shaOf("c5"))
		b3, _, _ := r.Snapshot(snapID("b3"))
		if c1.State != ContentConfirmed || c3.State != ContentConfirmed || c3.Snap != b3.N {
			t.Errorf("c1 %+v c3 %+v (b3 is %d)", c1, c3, b3.N)
		}
		if c4.State != ContentBad || c4.BadWhy != BadPartial || c5.State != ContentPending {
			t.Errorf("c4 %+v c5 %+v", c4, c5)
		}
		if b3.State != SnapOK || b3.ConfirmedAt == 0 {
			t.Errorf("b3 %+v", b3)
		}
		b4, _, _ := r.Snapshot(snapID("b4"))
		if b4.DumpFailures != 1 {
			t.Errorf("b4 %+v", b4)
		}
		if _, ok, _ := r.Pending(snapID("b1")); ok {
			t.Error("b1 is still pending after its confirmation")
		}
		if p, ok, _ := r.Pending(snapID("b5")); !ok || p.Contents != 1 || p.ManifestSize == 0 {
			t.Errorf("b5 pending %+v %v", p, ok)
		}
		if _, ok, _ := r.Pending(snapID("cp")); ok {
			t.Error("the checkpoint snapshot has a pend row")
		}
		f1, _, _ := r.Folder(guidOf("F1"))
		if f1.UIDValidity != 101 || f1.HighestModseq != 12 || f1.Dirty {
			t.Errorf("F1 %+v", f1)
		}
		f2, _, _ := r.Folder(guidOf("F2"))
		if f2.Name() != "INBOX.Projekte" || len(f2.Names) != 2 || f2.Exempt != restoreID {
			t.Errorf("F2 %+v", f2)
		}
		f3, _, _ := r.Folder(guidOf("F3"))
		f4, _, _ := r.Folder(guidOf("F4"))
		f5, _, _ := r.Folder(guidOf("F5"))
		if f3.Alive || f4.Alive || !f5.Alive || !f5.Dirty || f5.Name() != "INBOX.Neu2" {
			t.Errorf("F3 %+v F4 %+v F5 %+v", f3, f4, f5)
		}
		old, _, _ := r.instance(guidOf("F1"), 100, 1)
		cur, _, _ := r.Instance(guidOf("F1"), 1)
		if old.GUID != "g1" || old.GoneWhy != GoneFolder || FlagString(old.Flags) != "FS" || cur.GUID != "g7" || !cur.Live() {
			t.Errorf("F1 uid 1: old %+v current %+v", old, cur)
		}
		removed, _, _ := r.Instance(guidOf("F2"), 2)
		if removed.GoneWhy != GoneRemoved || removed.GoneRseq != 2 {
			t.Errorf("removed %+v", removed)
		}
		bob, _, _ := r.Instance(guidOf("F3"), 1)
		alice, _, _ := r.Mailbox(1)
		if bob.GoneWhy != GoneMailbox || len(alice.Locals) != 2 || alice.Locals[1] != "alice2" {
			t.Errorf("bob %+v alice %+v", bob, alice)
		}
		var holders []string
		if err := r.ForEachInstanceOf(c1.N, func(in Instance) error {
			holders = append(holders, fmt.Sprintf("%s/%d", in.FGUID.String()[:4], in.UID))
			return nil
		}); err != nil {
			return err
		}
		if len(holders) != 3 {
			t.Errorf("holders of c1 %v", holders)
		}
		run2, _, _ := r.Run(2)
		if run2.Adds != 2 || run2.Gones != 4 || len(run2.Snapshots) != 3 || run2.Result != RunOK {
			t.Errorf("run 2 %+v", run2)
		}
		run3, _, _ := r.Run(3)
		if run3.Result != RunFailed {
			t.Errorf("run 3 %+v", run3)
		}
		if _, ok := r.AckedSnapshot(snapID("foreign")); !ok {
			t.Error("the acknowledged foreign snapshot is not recorded")
		}
		n := 0
		unacked := 0
		if err := r.ForEachAlarm(func(a Alarm) error {
			n++
			if a.Acked == 0 {
				unacked++
			}
			return nil
		}); err != nil {
			return err
		}
		if n != 3 || unacked != 2 {
			t.Errorf("alarms %d, unacknowledged %d", n, unacked)
		}
		if g, _ := r.Grace(); g == nil || g.Messages != 2 {
			t.Errorf("grace %+v", g)
		}
		if j, _ := r.Journal(); j != nil {
			t.Errorf("journal left after the removal: %+v", j)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

func TestTransactionsRefuseWhatContradictsTheIndex(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	before := rawDump(t, path)
	w := testWriter(path, 99)
	b5 := s.batches["b5"]

	cases := map[string]func() error{
		"a snapshot twice": func() error { _, err := w.CommitBatch(b5); return err },
		"a run not started": func() error {
			// Lines the index would take from a started run: only the run
			// refuses them.
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Header.Rseq, b.Header.RID = 9, ridOf(9)
			b.Lines = []manifest.Line{&manifest.Content{SHA: shaHex("new"), Size: 1}}
			_, err := w.CommitBatch(b)
			return err
		},
		"an add into a gone folder": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Content{SHA: shaHex("new"), Size: 1},
				&manifest.Add{FGUID: guidHex("F4"), UID: 9, GUID: "gX", SHA: shaHex("new"), Size: 1}}
			_, err := w.CommitBatch(b)
			return err
		},
		"a removal line naming another content": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Removal{FGUID: guidHex("F2"), UIDValidity: 200, UID: 1, GUID: "g3",
				SHA: shaHex("c1"), Job: "j20261106T041000Z-aa11bb", Removed: "2026-11-06T04:10:22Z",
				VerifiedSnapshot: snapHex("b1"), Reason: manifest.ReasonAge}}
			_, err := w.CommitBatch(b)
			return err
		},
		"another archive": func() error {
			b := b5
			b.Snapshot = snapID("x")
			b.Header.AID = "a0000000000000000"
			_, err := w.CommitBatch(b)
			return err
		},
		"a UID recorded already": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Add{FGUID: guidHex("F1"), UID: 1, GUID: "gX", SHA: shaHex("c1"), Size: 100, Flags: ""}}
			_, err := w.CommitBatch(b)
			return err
		},
		"a confirmed content staged again": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Content{SHA: shaHex("c1"), Size: 100}}
			_, err := w.CommitBatch(b)
			return err
		},
		"a content named twice in one batch": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Content{SHA: shaHex("new"), Size: 1}, &manifest.Content{SHA: shaHex("new"), Size: 1}}
			_, err := w.CommitBatch(b)
			return err
		},
		"an add of an unknown content": func() error {
			b := s.batches["b6"]
			b.Snapshot = snapID("x")
			b.Lines = []manifest.Line{&manifest.Add{FGUID: guidHex("F1"), UID: 50, GUID: "gX", SHA: shaHex("none"), Size: 1}}
			_, err := w.CommitBatch(b)
			return err
		},
		"a removal of a gone instance": func() error {
			return w.RecordRemoval(Removal{Rseq: 3, Why: GoneRemoved, FGUID: guidOf("F2"), UIDValidity: 200, Pairs: []Pair{{UID: 2, GUID: "g4"}}})
		},
		"a removal with the wrong GUID": func() error {
			return w.RecordRemoval(Removal{Rseq: 3, Why: GoneRemoved, FGUID: guidOf("F2"), UIDValidity: 200, Pairs: []Pair{{UID: 1, GUID: "other"}}})
		},
		"an ack twice":                    func() error { return w.Ack(s.alarmID, "admin", 5) },
		"an exempt for an unknown folder": func() error { return w.ApplyExempt(guidOf("none"), restoreID) },
		"a confirmation of another snapshot's content": func() error {
			_, err := w.Confirm(Confirmation{Snapshot: snapID("b5"), At: 1, Good: []SHA{shaOf("c1")}})
			return err
		},
		"a foreign alarm without snapshots": func() error { _, err := w.Alarm(Alarm{Kind: AlarmForeignSnapshot, Raised: 1}); return err },
		"an unknown alarm kind":             func() error { _, err := w.Alarm(Alarm{Kind: "mystery", Raised: 1}); return err },
		"a run started twice":               func() error { _, err := w.StartRun(ridOf(3), 1); return err },
	}
	for name, fn := range cases {
		if err := fn(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	if rawDump(t, path) != before {
		t.Fatal("a refused transaction changed the index")
	}
}

type crashed struct{ point string }

// TestACrashAtAnyWriteLeavesTheStateBeforeOrAfter crashes every
// transaction of the scenario at every write it makes (an injected panic
// between two writes, or just before the commit) and checks that the index
// is then exactly as before the transaction, and that the next attempt
// reaches exactly the state of an uninterrupted run.
func TestACrashAtAnyWriteLeavesTheStateBeforeOrAfter(t *testing.T) {
	s := newScenario(t)
	steps := s.steps()
	dir := t.TempDir()

	// The uninterrupted run, keeping the file before each step.
	path := newIndex(t)
	var before []string
	var dumps []string
	for i, st := range steps {
		snap := filepath.Join(dir, fmt.Sprintf("before-%02d.db", i))
		copyFile(t, path, snap)
		before = append(before, snap)
		dumps = append(dumps, rawDump(t, path))
		if err := st.do(testWriter(path, int64(i))); err != nil {
			t.Fatalf("step %s: %v", st.name, err)
		}
	}
	dumps = append(dumps, rawDump(t, path))
	final := dumps[len(dumps)-1]

	points, afterCommit := 0, 0
	for i, st := range steps {
		continued := map[string]bool{}
		for k := 1; ; k++ {
			work := filepath.Join(dir, "work.db")
			copyFile(t, before[i], work)
			w := testWriter(work, int64(i))
			n := 0
			w.hook = func(p string) {
				n++
				if n == k {
					panic(crashed{p})
				}
			}
			var hit *crashed
			func() {
				defer func() {
					if r := recover(); r != nil {
						c, ok := r.(crashed)
						if !ok {
							panic(r)
						}
						hit = &c
					}
				}()
				if err := st.do(w); err != nil {
					t.Fatalf("step %s: %v", st.name, err)
				}
			}()
			if hit == nil {
				// k is past the last write of the step.
				if got := rawDump(t, work); got != dumps[i+1] {
					t.Fatalf("step %s without a crash differs:\n%s", st.name, diff(dumps[i+1], got))
				}
				break
			}
			points++
			switch got := rawDump(t, work); got {
			case dumps[i]:
				// Nothing of the step was committed: the next run repeats it.
				if err := st.do(testWriter(work, int64(i))); err != nil {
					t.Fatalf("step %s after a crash at %d: %v", st.name, k, err)
				}
				if got := rawDump(t, work); got != dumps[i+1] {
					t.Fatalf("step %s after a crash at %d differs from the uninterrupted run:\n%s", st.name, k, diff(dumps[i+1], got))
				}
			case dumps[i+1]:
				afterCommit++
				// The step's transaction was committed and the crash came in
				// the move of its new contents from cnew into content.
				if !strings.HasPrefix(hit.point, "put content") && !strings.HasPrefix(hit.point, "delete cnew") && hit.point != "commit" {
					t.Fatalf("step %s crashed at %s after its commit", st.name, hit.point)
				}
			default:
				// A plan writes its items before its row: a crash between
				// leaves items no row holds, which DropPlans deletes, and
				// nothing else.
				d := diff(dumps[i], got)
				orphans := d != ""
				for _, l := range strings.Split(d, "\n") {
					orphans = orphans && strings.HasPrefix(l, "+ planitem ")
				}
				if !orphans {
					t.Fatalf("step %s crashed at write %d (%s) left a half state:\n%s", st.name, k, hit.point, d)
				}
				if _, err := testWriter(work, int64(i)).DropPlans(0); err != nil {
					t.Fatal(err)
				}
				if got := rawDump(t, work); got != dumps[i] {
					t.Fatalf("step %s crashed at %d: DropPlans left\n%s", st.name, k, diff(dumps[i], got))
				}
				if err := st.do(testWriter(work, int64(i))); err != nil {
					t.Fatalf("step %s after a crash at %d: %v", st.name, k, err)
				}
				if got := rawDump(t, work); got != dumps[i+1] {
					t.Fatalf("step %s after a crash at %d differs from the uninterrupted run:\n%s", st.name, k, diff(dumps[i+1], got))
				}
			}
			kind := "in the transaction"
			if strings.HasPrefix(hit.point, "put content") || strings.HasPrefix(hit.point, "delete cnew") {
				kind = "in the move of new contents"
			}
			if !continued[kind] {
				continued[kind] = true
				// From here the rest of the history runs as usual.
				for j := i + 1; j < len(steps); j++ {
					if err := steps[j].do(testWriter(work, int64(j))); err != nil {
						t.Fatalf("step %s after a crash in %s: %v", steps[j].name, st.name, err)
					}
				}
				if got := rawDump(t, work); got != final {
					t.Fatalf("the history after a crash in %s ends elsewhere:\n%s", st.name, diff(final, got))
				}
			}
		}
	}
	if points < 150 || afterCommit == 0 {
		t.Fatalf("only %d crash points were exercised, %d after a commit", points, afterCommit)
	}
	t.Logf("%d crash points across %d transactions", points, len(steps))
}

func TestRebuildFromCheckpointAndManifestsEqualsTheLiveIndex(t *testing.T) {
	s := newScenario(t)
	live := s.run()
	want := logicalDump(t, live)

	check := func(name string, cp *ReplaySource) {
		path := newIndex(t)
		res, err := Replay(path, cp, s.sources, ReplayOptions{Now: 99, chunk: 3})
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		if res.Skipped != 0 || len(res.Truncated) != 0 || len(res.Unreadable) != 0 || res.Lost != 0 {
			t.Fatalf("%s: %+v", name, res)
		}
		if got := logicalDump(t, path); got != want {
			t.Fatalf("%s differs from the live index:\n%s", name, diff(want, got))
		}
		err = Read(path, func(r *ReadTx) error {
			m, err := r.Meta()
			if err != nil {
				return err
			}
			if !m.FullListingNeeded || m.RebuiltAt != 99 || m.ModeSeen != "" || m.AgeSeen != 0 || m.LastRseq != 3 || m.LastCheckpointRseq != 2 {
				t.Errorf("%s: meta %+v", name, m)
			}
			if err := r.ForEachContent(func(c Content) error {
				if c.State != ContentPending {
					t.Errorf("%s: content %s is %s", name, c.SHA, c.State)
				}
				return nil
			}); err != nil {
				return err
			}
			return r.ForEachFolder(func(f Folder) error {
				if !f.Dirty {
					t.Errorf("%s: folder %s is not dirty", name, f.FGUID)
				}
				return nil
			})
		})
		if err != nil {
			t.Fatal(err)
		}
	}
	check("from the checkpoint", s.cp)
	check("from the manifests alone", nil)

	// The manifests in another order give the same index.
	rev := make([]ReplaySource, len(s.sources))
	for i, src := range s.sources {
		rev[len(rev)-1-i] = src
	}
	path := newIndex(t)
	if _, err := Replay(path, nil, rev, ReplayOptions{}); err != nil {
		t.Fatal(err)
	}
	if got := logicalDump(t, path); got != want {
		t.Fatalf("reversed sources differ:\n%s", diff(want, got))
	}
	if _, err := Replay(path, nil, rev, ReplayOptions{}); !errors.Is(err, ErrNotFresh) {
		t.Fatalf("a second replay onto the same index: %v", err)
	}
}

func TestRebuildRefusesABadCheckpointBeforeWriting(t *testing.T) {
	s := newScenario(t)
	s.run()
	b, err := os.ReadFile(s.cp.Checkpoint)
	if err != nil {
		t.Fatal(err)
	}
	cut := filepath.Join(t.TempDir(), "cut.jsonl")
	if err := os.WriteFile(cut, b[:len(b)-10], 0o600); err != nil {
		t.Fatal(err)
	}
	cp := *s.cp
	cp.Checkpoint = cut
	path := newIndex(t)
	empty := rawDump(t, path)
	if _, err := Replay(path, &cp, s.sources, ReplayOptions{}); !errors.Is(err, manifest.ErrTruncated) {
		t.Fatalf("a cut checkpoint: %v", err)
	}
	if rawDump(t, path) != empty {
		t.Fatal("a refused checkpoint wrote to the index")
	}
	// The caller then falls back to the manifests (or an older checkpoint)
	// on the same fresh file.
	if _, err := Replay(path, nil, s.sources, ReplayOptions{}); err != nil {
		t.Fatal(err)
	}
}

func TestReplayOfATruncatedManifestTakesItsContentsNotItsEvents(t *testing.T) {
	s := newScenario(t)
	srcs := append([]ReplaySource{}, s.sources[:2]...) // b1 and b2
	for i, name := range []string{"b1", "b2"} {
		b, err := os.ReadFile(srcs[i].Manifest)
		if err != nil {
			t.Fatal(err)
		}
		// Cut b1 after its content lines, b2 before its trailer.
		var keep int
		lines := strings.SplitAfter(string(b), "\n")
		if name == "b1" {
			keep = len(strings.Join(lines[:8], ""))
		} else {
			keep = len(b) - len(lines[len(lines)-2]) - 1
		}
		p := filepath.Join(t.TempDir(), name)
		if err := os.WriteFile(p, b[:keep], 0o600); err != nil {
			t.Fatal(err)
		}
		srcs[i].Manifest = p
	}
	path := newIndex(t)
	res, err := Replay(path, nil, srcs, ReplayOptions{})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.Truncated) != 2 || res.Snapshots != 2 {
		t.Fatalf("result %+v", res)
	}
	err = Read(path, func(r *ReadTx) error {
		n := 0
		if err := r.ForEachContent(func(Content) error { n++; return nil }); err != nil {
			return err
		}
		if n != 3 {
			t.Errorf("%d contents, want the 3 named before the cut", n)
		}
		inst := 0
		if err := r.ForEachInstanceAll(func(Instance) error { inst++; return nil }); err != nil {
			return err
		}
		if inst != 0 {
			t.Errorf("%d instances from manifests whose events must not apply", inst)
		}
		for _, name := range []string{"b1", "b2"} {
			if _, ok, _ := r.Snapshot(snapID(name)); !ok {
				t.Errorf("snapshot %s not recorded", name)
			}
		}
		if _, ok, _ := r.RunByRID(ridOf(1)); !ok {
			t.Error("the run of a truncated manifest has no runs row")
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}

	// With the snapshot's own listing (restic ls), the contents come from
	// what it holds.
	path = newIndex(t)
	_, err = Replay(path, nil, srcs[:1], ReplayOptions{
		List: func(sid SnapID, fn func(SHA, uint64) error) error {
			for _, c := range []string{"c1", "c2", "c3", "extra"} {
				if err := fn(shaOf(c), 10); err != nil {
					return err
				}
			}
			return nil
		},
	})
	if err != nil {
		t.Fatal(err)
	}
	if err := Read(path, func(r *ReadTx) error {
		if _, ok, _ := r.Content(shaOf("extra")); !ok {
			t.Error("a content the snapshot lists is missing")
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

func TestReplayRecordsAContentItsSnapshotLacksAsLost(t *testing.T) {
	s := newScenario(t)
	s.run()
	for _, cp := range []*ReplaySource{nil, s.cp} {
		path := newIndex(t)
		res, err := Replay(path, cp, s.sources, ReplayOptions{
			Holds: func(sid SnapID, sha SHA) (bool, error) { return sha != shaOf("c2"), nil },
		})
		if err != nil {
			t.Fatal(err)
		}
		if cp == nil && res.Lost != 1 {
			t.Fatalf("result %+v", res)
		}
		if err := Read(path, func(r *ReadTx) error {
			c, ok, _ := r.Content(shaOf("c2"))
			if !ok || c.State != ContentLost {
				t.Errorf("c2 %+v %v", c, ok)
			}
			in, ok, _ := r.Instance(guidOf("F1"), 1)
			if !ok || in.Content != c.N {
				t.Errorf("the instance of the lost content is not kept: %+v", in)
			}
			return nil
		}); err != nil {
			t.Fatal(err)
		}
	}
}

func TestCheckpointIsSortedAndStable(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	dir := t.TempDir()
	var sums []manifest.Sum
	for i := 0; i < 2; i++ {
		p := filepath.Join(dir, fmt.Sprintf("%d.jsonl", i))
		if err := Read(path, func(r *ReadTx) error {
			sum, through, err := r.WriteCheckpoint(p, time.Unix(1793960977, 0))
			if through != 3 {
				t.Errorf("through %d", through)
			}
			sums = append(sums, sum)
			return err
		}); err != nil {
			t.Fatal(err)
		}
	}
	if sums[0] != sums[1] {
		t.Fatal("two checkpoints of one index differ")
	}
	f, err := os.Open(filepath.Join(dir, "0.jsonl"))
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	counts := map[string]int{}
	if _, _, err := manifest.ReadCheckpoint(f, func(l manifest.CkLine) error {
		counts[fmt.Sprintf("%T", l)]++
		return nil
	}); err != nil {
		t.Fatalf("the reader refuses the writer's checkpoint: %v", err)
	}
	want := map[string]int{"*manifest.CkSnap": 7, "*manifest.CkMailbox": 2, "*manifest.CkFolder": 5,
		"*manifest.CkContent": 5, "*manifest.CkInst": 9, "*manifest.CkRun": 3, "*manifest.CkExempt": 1}
	for k, v := range want {
		if counts[k] != v {
			t.Errorf("%s: %d lines, want %d", k, counts[k], v)
		}
	}
}

func TestJoinFolderMergesAndRefusesDisorder(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	listing := func(uids ...uint32) func() (Listed, bool, error) {
		i := 0
		return func() (Listed, bool, error) {
			if i == len(uids) {
				return Listed{}, false, nil
			}
			i++
			return Listed{UID: uids[i-1]}, true, nil
		}
	}
	var got []string
	err := Read(path, func(r *ReadTx) error {
		return r.JoinFolder(guidOf("F1"), listing(2, 3), func(l *Listed, in *Instance) error {
			switch {
			case l != nil && in != nil:
				got = append(got, fmt.Sprintf("both %d %s", l.UID, in.GUID))
			case l != nil:
				got = append(got, fmt.Sprintf("listed %d", l.UID))
			default:
				got = append(got, fmt.Sprintf("index %d %s", in.UID, in.GUID))
			}
			return nil
		})
	})
	if err != nil {
		t.Fatal(err)
	}
	// F1 under UIDVALIDITY 101 has live uid 1 (g7) and uid 2 (g8); the
	// instances of UIDVALIDITY 100 are not joined.
	if strings.Join(got, ", ") != "index 1 g7, both 2 g8, listed 3" {
		t.Fatalf("join %q", got)
	}
	err = Read(path, func(r *ReadTx) error {
		return r.JoinFolder(guidOf("F1"), listing(2, 2), func(*Listed, *Instance) error { return nil })
	})
	if !errors.Is(err, ErrNotAscending) {
		t.Fatalf("a repeated UID: %v", err)
	}
	err = Read(path, func(r *ReadTx) error {
		return r.JoinFolder(guidOf("F1"), listing(3, 1), func(*Listed, *Instance) error { return nil })
	})
	if !errors.Is(err, ErrNotAscending) {
		t.Fatalf("a descending listing: %v", err)
	}
}

// TestAReaderNeverHoldsTheFileAcrossAnExternalCommand: a restore copies its
// selection out inside Read and runs its download after Read returned, so a
// writer's open succeeds while the download runs. The control shows that a
// reader still inside its transaction does block a writer, so the test can
// tell the two apart.
func TestAReaderNeverHoldsTheFileAcrossAnExternalCommand(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	selection := filepath.Join(t.TempDir(), "selection")
	var lines []string
	if err := Read(path, func(r *ReadTx) error {
		return r.ForEachInstance(guidOf("F2"), 200, func(in Instance) error {
			c, _, err := r.ContentN(in.Content)
			lines = append(lines, "/c/"+c.SHA.String()[:2]+"/"+c.SHA.String())
			return err
		})
	}); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(selection, []byte(strings.Join(lines, "\n")+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}

	download := exec.Command("sleep", "1")
	if err := download.Start(); err != nil {
		t.Fatal(err)
	}
	w := testWriter(path, 7)
	w.timeout = 200 * time.Millisecond
	if _, err := w.StartRun(ridOf(4), 1); err != nil {
		t.Fatalf("a writer could not open while the download ran: %v", err)
	}
	if err := download.Wait(); err != nil {
		t.Fatal(err)
	}

	// Control: inside a read transaction the writer times out.
	err := Read(path, func(*ReadTx) error {
		_, err := w.StartRun(ridOf(5), 1)
		if !errors.Is(err, ErrBusy) {
			t.Errorf("a writer during a read transaction: %v, want ErrBusy", err)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}

func TestAReaderTimesOutOnAWriterAndFallsBackToTheSummary(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	sumPath := filepath.Join(filepath.Dir(path), SummaryName)
	var sum Summary
	if err := Read(path, func(r *ReadTx) error { var err error; sum, err = r.Summarize(); return err }); err != nil {
		t.Fatal(err)
	}
	if err := WriteSummary(sumPath, sum); err != nil {
		t.Fatal(err)
	}

	w := testWriter(path, 8)
	inside := make(chan struct{})
	release := make(chan struct{})
	w.hook = func(string) {
		select {
		case <-inside:
		default:
			close(inside)
			<-release
		}
	}
	done := make(chan error)
	go func() { _, err := w.StartRun(ridOf(6), 1); done <- err }()
	<-inside
	err := readWith(path, 100*time.Millisecond, func(*ReadTx) error { return nil })
	close(release)
	if werr := <-done; werr != nil {
		t.Fatal(werr)
	}
	if !errors.Is(err, ErrBusy) {
		t.Fatalf("a reader during a write: %v, want ErrBusy", err)
	}
	got, err := ReadSummary(sumPath)
	if err != nil {
		t.Fatal(err)
	}
	if got.Messages != sum.Messages || got.AID != testAID {
		t.Fatalf("summary %+v", got)
	}
}

func TestSummaryCounts(t *testing.T) {
	s := newScenario(t)
	path := s.run()
	var sum Summary
	if err := Read(path, func(r *ReadTx) error { var err error; sum, err = r.Summarize(); return err }); err != nil {
		t.Fatal(err)
	}
	if sum.Mailboxes != 2 || sum.Messages != 9 || sum.Contents != 5 || sum.ArchivedBytes != 1500 {
		t.Fatalf("counts %+v", sum)
	}
	if sum.StoredBytes != 1000+10+700+10+50+500+10 || *sum.StoredBytesMethod != "packed-sum" {
		t.Fatalf("stored %d %v", sum.StoredBytes, *sum.StoredBytesMethod)
	}
	if *sum.Oldest != "1970-01-01T00:16:40Z" || *sum.Newest != "1970-01-01T02:30:00Z" {
		t.Fatalf("dates %v %v", *sum.Oldest, *sum.Newest)
	}
	if sum.Alarms != 2 || sum.Grace == nil || sum.LastRun == nil || sum.LastSuccess == nil || *sum.LastSuccess == *sum.LastRun {
		t.Fatalf("summary %+v", sum)
	}
	w := testWriter(path, 9)
	if err := w.UpdateMeta(func(m *Meta) error { m.StoredRaw, m.StoredRawAt = 42, 1893456000; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := Read(path, func(r *ReadTx) error { var err error; sum, err = r.Summarize(); return err }); err != nil {
		t.Fatal(err)
	}
	if sum.StoredBytes != 42 || *sum.StoredBytesMethod != "raw-data" {
		t.Fatalf("raw-data %+v", sum)
	}
}

func TestABatchFromAFileMustBeTheManifestWritten(t *testing.T) {
	s := newScenario(t)
	path := newIndex(t)
	steps := s.steps()
	for i, st := range steps[:7] { // up to b3
		if err := st.do(testWriter(path, int64(i))); err != nil {
			t.Fatalf("%s: %v", st.name, err)
		}
	}
	before := rawDump(t, path)
	w := testWriter(path, 50)
	src := s.sources[s.indexOf("b3")]
	b := Batch{Snapshot: src.Snapshot, Time: src.Time, Manifest: src.Manifest, Pending: &Pending{Stage: "/s", ManifestSHA: [32]byte{1}, ManifestSize: 5}}
	if _, err := w.CommitBatch(b); !errors.Is(err, ErrConflict) {
		t.Fatalf("a manifest with another sum: %v", err)
	}
	raw, err := os.ReadFile(src.Manifest)
	if err != nil {
		t.Fatal(err)
	}
	cut := filepath.Join(t.TempDir(), "cut")
	if err := os.WriteFile(cut, raw[:len(raw)-20], 0o600); err != nil {
		t.Fatal(err)
	}
	b.Manifest, b.Pending = cut, &Pending{Stage: "/s"}
	if _, err := w.CommitBatch(b); !errors.Is(err, manifest.ErrTruncated) {
		t.Fatalf("a truncated manifest: %v", err)
	}
	b.Header = s.batches["b3"].Header
	if _, err := w.CommitBatch(b); err == nil {
		t.Fatal("a batch with a file and a header was accepted")
	}
	if rawDump(t, path) != before {
		t.Fatal("a refused batch changed the index")
	}
	b = Batch{Snapshot: src.Snapshot, Time: src.Time, Manifest: src.Manifest, Pending: &Pending{Stage: "/s"}}
	if _, err := w.CommitBatch(b); err != nil {
		t.Fatal(err)
	}
	if err := Read(path, func(r *ReadTx) error {
		p, ok, err := r.Pending(src.Snapshot)
		if err != nil || !ok || p.ManifestSize != int64(len(raw)) || p.Contents != 2 {
			t.Errorf("pending %+v %v %v", p, ok, err)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

// PlanItem finds one item of a plan by its instance key, without walking
// the plan: only that plan's item, with its GUID.
func TestPlanItemLookup(t *testing.T) {
	path := newIndex(t)
	w := testWriter(path, 1)
	plan := func(f string, uid uint32, guid string) string {
		id, err := w.Plan(Plan{Kind: "cleanup", Cutoff: 5000, Mailbox: "alice", Created: 100, Expires: 100 + 86400,
			Mailboxes: []PlanMailbox{{Login: "alice@example.test", Items: 1}}},
			func(add func(PlanItem) error) error {
				return add(PlanItem{FGUID: guidOf(f), UIDValidity: 7, UID: uid, GUID: guid})
			})
		if err != nil {
			t.Fatal(err)
		}
		return id
	}
	p1 := plan("F1", 3, "g3")
	p2 := plan("F1", 4, "g4")
	if err := w.View(func(r *ReadTx) error {
		for _, c := range []struct {
			id   string
			f    string
			uidv uint32
			uid  uint32
			want string
		}{
			{p1, "F1", 7, 3, "g3"}, {p2, "F1", 7, 4, "g4"},
			{p1, "F1", 7, 4, ""}, {p2, "F1", 7, 3, ""}, {p1, "F2", 7, 3, ""}, {p1, "F1", 8, 3, ""}, {"p0123456789abcdef", "F1", 7, 3, ""},
		} {
			got, ok := r.PlanItem(c.id, guidOf(c.f), c.uidv, c.uid)
			if got != c.want || ok != (c.want != "") {
				t.Errorf("%s %s %d %d: %q %v, want %q", c.id, c.f, c.uidv, c.uid, got, ok, c.want)
			}
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

// A plan keeps its counts by mailbox; a plan whose mailboxes do not
// count its items is refused and leaves nothing behind.
func TestPlanMailboxes(t *testing.T) {
	path := newIndex(t)
	w := testWriter(path, 1)
	items := func(n int) func(add func(PlanItem) error) error {
		return func(add func(PlanItem) error) error {
			for i := 1; i <= n; i++ {
				if err := add(PlanItem{FGUID: guidOf("F1"), UIDValidity: 7, UID: uint32(i), GUID: fmt.Sprintf("g%d", i)}); err != nil {
					return err
				}
			}
			return nil
		}
	}
	boxes := []PlanMailbox{{Login: "alice@example.test", Items: 2}, {Login: "bob@example.test", Items: 1}}
	id, err := w.Plan(Plan{Kind: "cleanup", Cutoff: 5000, Created: 100, Expires: 100 + 86400, Mailboxes: boxes}, items(3))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := w.Plan(Plan{Kind: "cleanup", Cutoff: 5000, Created: 100, Expires: 100 + 86400, Mailboxes: boxes}, items(4)); err == nil ||
		!strings.Contains(err.Error(), "has 4 items, its mailboxes count 3") {
		t.Errorf("a plan its mailboxes do not count: %v", err)
	}
	if err := w.View(func(r *ReadTx) error {
		p, ok, err := r.Plan(id)
		if err != nil || !ok || p.Items != 3 || fmt.Sprint(p.Mailboxes) != fmt.Sprint(boxes) {
			t.Errorf("plan %+v %v %v", p, ok, err)
		}
		plans, n := 0, 0
		if err := r.ForEachPlan(func(Plan) error { plans++; return nil }); err != nil {
			return err
		}
		if err := r.b(bPlanItem).ForEach(func(k, v []byte) error { n++; return nil }); err != nil {
			return err
		}
		if plans != 1 || n != 3 {
			t.Errorf("%d plans, %d items: the refused plan left some", plans, n)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}

// DropPlans deletes the expired plans with their items and the items no
// plan row holds, in transactions of at most planChunk items, and keeps
// the plans still valid with all their items.
func TestDropPlans(t *testing.T) {
	defer func(n int) { planChunk = n }(planChunk)
	planChunk = 2
	path := newIndex(t)
	w := testWriter(path, 1)
	plan := func(expires int64, n int) string {
		id, err := w.Plan(Plan{Kind: "cleanup", Cutoff: 5000, Created: 100, Expires: expires, Mailboxes: []PlanMailbox{{Login: "alice@example.test", Items: uint32(n)}}},
			func(add func(PlanItem) error) error {
				for i := 1; i <= n; i++ {
					// 0xff first bytes: an item key past the id's own
					// bytes must not be taken for another plan's.
					var g GUID
					for j := range g {
						g[j] = 0xff
					}
					if err := add(PlanItem{FGUID: g, UIDValidity: 7, UID: uint32(i), GUID: fmt.Sprintf("g%d", i)}); err != nil {
						return err
					}
				}
				return nil
			})
		if err != nil {
			t.Fatal(err)
		}
		return id
	}
	old1, keep, old2 := plan(1000, 5), plan(5000, 3), plan(2000, 1)
	// Items a dry run left without their row.
	if err := w.update(func(t *wtx) error {
		for uid := uint32(1); uid <= 3; uid++ {
			if err := t.put(bPlanItem, append([]byte("p00000000000000aa"), instKey(guidOf("F1"), 7, uid)...), []byte("x")); err != nil {
				return err
			}
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	n, err := w.DropPlans(2000)
	if err != nil || n != 2 {
		t.Fatalf("dropped %d: %v", n, err)
	}
	if err := w.View(func(r *ReadTx) error {
		var ids []string
		r.ForEachPlan(func(p Plan) error { ids = append(ids, p.ID); return nil })
		if len(ids) != 1 || ids[0] != keep {
			t.Errorf("plans left %q, want %s (dropped %s %s)", ids, keep, old1, old2)
		}
		items := map[string]int{}
		r.b(bPlanItem).ForEach(func(k, v []byte) error { items[string(k[:planIDLen])]++; return nil })
		if len(items) != 1 || items[keep] != 3 {
			t.Errorf("items left %v", items)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
}
