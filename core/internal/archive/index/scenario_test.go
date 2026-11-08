package index

import (
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

const restoreID = "20261106091200-4f2a9c1e0b3d4f5e6a7b8c9d"

// step is one typed transaction of the scenario.
type step struct {
	name string
	do   func(w *Writer) error
}

// scenario is a history of three runs that uses every transaction and
// every manifest line type. Its manifests are written to files first, as
// the copy pipeline writes them before restic, so a rebuild can read them.
type scenario struct {
	t       testing.TB
	dir     string
	sources []ReplaySource // every snapshot, in commit order
	cp      *ReplaySource
	batches map[string]Batch
	alarmID string
}

func newScenario(t testing.TB) *scenario {
	s := &scenario{t: t, dir: t.TempDir(), batches: map[string]Batch{}}
	g := guidHex
	sh := shaHex
	inboxA, inboxB := hexOf("inbox alice", 32), hexOf("inbox bob", 32)
	add := func(f string, uid uint32, guid, c string, size uint64, recv int64, flags string) manifest.Line {
		return &manifest.Add{FGUID: g(f), UID: uid, GUID: guid, SHA: sh(c), Size: size, Recv: recv, Flags: flags}
	}
	content := func(c string, size uint64) manifest.Line { return &manifest.Content{SHA: sh(c), Size: size} }

	s.prepare("b1", header(ridOf(1), 1, 1, manifest.KindContent, "", 10), 1000, []manifest.Line{
		&manifest.Mailbox{Mbx: 1, Local: "alice", InboxGUID: inboxA},
		&manifest.Folder{Mbx: 1, FGUID: g("F1"), UIDValidity: 100, Name: "INBOX"},
		&manifest.Folder{Mbx: 1, FGUID: g("F2"), UIDValidity: 200, Name: "INBOX.Träger"},
		&manifest.Folder{Mbx: 1, FGUID: g("F4"), UIDValidity: 400, Name: "INBOX.Old"},
		content("c1", 100), content("c2", 200), content("c3", 300),
		add("F1", 1, "g1", "c1", 100, 1000, "S"),
		add("F1", 2, "g2", "c2", 200, 2000, ""),
		add("F2", 1, "g3", "c3", 300, 3000, "FS"),
		add("F2", 2, "g4", "c1", 100, 4000, "S"),
		add("F4", 1, "g5", "c2", 200, 5000, ""),
	})
	s.prepare("b2", header(ridOf(1), 1, 2, manifest.KindEvents, snapHex("b1"), 11), 10, []manifest.Line{
		&manifest.Flags{FGUID: g("F1"), UID: 1, Flags: "FS"},
		&manifest.Rename{FGUID: g("F2"), Name: "INBOX.Projekte"},
		&manifest.Gone{FGUID: g("F1"), UID: 2, Why: manifest.WhyMailbox},
	})
	s.prepare("b3", header(ridOf(2), 2, 1, manifest.KindContent, snapHex("b2"), 20), 700, []manifest.Line{
		&manifest.Mailbox{Mbx: 2, Local: "bob", InboxGUID: inboxB},
		&manifest.Folder{Mbx: 2, FGUID: g("F3"), UIDValidity: 300, Name: "INBOX"},
		&manifest.Folder{Mbx: 1, FGUID: g("F1"), UIDValidity: 101, Name: "INBOX"},
		content("c3", 300), content("c4", 400),
		add("F3", 1, "g6", "c4", 400, 6000, ""),
		add("F1", 1, "g7", "c2", 200, 7000, "S"),
		&manifest.Exempt{FGUID: g("F2"), Restore: restoreID},
		&manifest.FolderGone{FGUID: g("F4")},
	})
	s.prepare("b4", header(ridOf(2), 2, 2, manifest.KindEvents, snapHex("b3"), 21), 10, []manifest.Line{
		&manifest.Removal{FGUID: g("F2"), UIDValidity: 200, UID: 2, GUID: "g4", SHA: sh("c1"), Job: "j20261106T041000Z-aa11bb",
			Removed: "2026-11-06T04:10:22Z", VerifiedSnapshot: snapHex("b1"), Reason: manifest.ReasonAge},
		&manifest.MailboxGone{Mbx: 2},
	})
	s.prepare("cp", header(ridOf(2), 2, 3, manifest.KindCheckpoint, snapHex("b4"), 22), 50, nil)
	s.cp = &s.sources[len(s.sources)-1]
	s.cp.Checkpoint = filepath.Join(s.dir, "cp-"+manifest.CheckpointName)
	s.prepare("b5", header(ridOf(3), 3, 1, manifest.KindContent, snapHex("cp"), 30), 500, []manifest.Line{
		&manifest.Folder{Mbx: 1, FGUID: g("F5"), UIDValidity: 500, Name: "INBOX.Neu"},
		content("c5", 500),
		add("F1", 2, "g8", "c5", 500, 8000, ""),
		add("F5", 1, "g9", "c1", 100, 9000, "R"),
		&manifest.Flags{FGUID: g("F2"), UID: 1, Flags: ""},
		&manifest.Rename{FGUID: g("F5"), Name: "INBOX.Neu2"},
	})
	s.prepare("b6", header(ridOf(3), 3, 2, manifest.KindEvents, snapHex("b5"), 31), 10, []manifest.Line{
		&manifest.Gone{FGUID: g("F5"), UID: 1, Why: manifest.WhyMailbox},
		&manifest.Mailbox{Mbx: 1, Local: "alice2", InboxGUID: inboxA},
	})
	return s
}

func (s *scenario) prepare(name string, h manifest.Header, dataAdded uint64, lines []manifest.Line) {
	path := filepath.Join(s.dir, name+"-"+manifest.ManifestName)
	w, err := manifest.Create(path, h)
	if err != nil {
		s.t.Fatalf("manifest %s: %v", name, err)
	}
	for _, l := range lines {
		if err := w.Write(l); err != nil {
			s.t.Fatalf("manifest %s: %v", name, err)
		}
	}
	sum, err := w.Close()
	if err != nil {
		s.t.Fatalf("manifest %s: %v", name, err)
	}
	ct, err := time.Parse(time.RFC3339, h.Created)
	if err != nil {
		s.t.Fatal(err)
	}
	src := ReplaySource{Snapshot: snapID(name), Time: ct.Unix() + 5, DataAddedPacked: dataAdded, Manifest: path}
	s.sources = append(s.sources, src)
	b := Batch{Snapshot: src.Snapshot, Time: src.Time, DataAddedPacked: dataAdded, Header: h, Lines: lines}
	if h.Kind != manifest.KindCheckpoint {
		b.Pending = &Pending{Stage: "/var/qmail/mailnames/.relical-archive/" + testAID + "/stage",
			ManifestSHA: sum.SHA256, ManifestSize: sum.Size}
	}
	s.batches[name] = b
}

// commit records a batch; b3 and b5 are streamed from their manifest
// files, the others given as lines.
func (s *scenario) commit(name string, folders ...FolderState) step {
	return step{"commit " + name, func(w *Writer) error {
		b := s.batches[name]
		b.Folders = folders
		if name == "b3" || name == "b5" {
			b.Manifest = s.sources[s.indexOf(name)].Manifest
			b.Header, b.Lines = manifest.Header{}, nil
		}
		_, err := w.CommitBatch(b)
		return err
	}}
}

func (s *scenario) indexOf(name string) int {
	for i, src := range s.sources {
		if src.Snapshot == snapID(name) {
			return i
		}
	}
	s.t.Fatalf("no snapshot %s", name)
	return -1
}

func (s *scenario) steps() []step {
	g := guidOf
	at := func(m int) int64 { return time.Date(2026, 11, 6, 4, m, 0, 0, time.UTC).Unix() }
	return []step{
		{"start run 1", func(w *Writer) error { _, err := w.StartRun(ridOf(1), at(0)); return err }},
		s.commit("b1",
			FolderState{FGUID: g("F1"), UIDNext: 3, Messages: 2, HighestModseq: 9, ListedAt: at(1)},
			FolderState{FGUID: g("F2"), UIDNext: 3, Messages: 2, HighestModseq: 4, ListedAt: at(1)}),
		{"confirm b1", func(w *Writer) error {
			_, err := w.Confirm(Confirmation{Snapshot: snapID("b1"), At: at(2), Good: []SHA{shaOf("c1"), shaOf("c2")},
				Bad:   []BadContent{{SHA: shaOf("c3"), Why: BadMismatch}},
				Alarm: &Alarm{Kind: AlarmIntegrity, Raised: at(2), Detail: []byte(`{"contents":["c3"]}`)}})
			return err
		}},
		s.commit("b2"),
		{"end run 1", func(w *Writer) error { return w.EndRun(1, at(3), RunOK, true) }},
		{"start run 2", func(w *Writer) error { _, err := w.StartRun(ridOf(2), at(10)); return err }},
		{"apply exempt", func(w *Writer) error { return w.ApplyExempt(g("F2"), restoreID) }},
		s.commit("b3"),
		{"mark b3 lost", func(w *Writer) error {
			_, err := w.MarkLost([]SnapID{snapID("b3")}, nil, &Alarm{Kind: AlarmRollback, Raised: at(11)})
			return err
		}},
		{"unlose b3", func(w *Writer) error {
			_, _, err := w.Unlose(snapID("b3"), []SHA{shaOf("c3"), shaOf("c4")}, at(12), nil)
			return err
		}},
		{"confirm b3", func(w *Writer) error {
			_, err := w.Confirm(Confirmation{Snapshot: snapID("b3"), At: at(12), Good: []SHA{shaOf("c3"), shaOf("c4")}})
			return err
		}},
		{"journal removal", func(w *Writer) error {
			return w.JournalRemoval(Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: "alice", FGUID: g("F2"),
				UIDValidity: 200, Pairs: []Pair{{UID: 2, GUID: "g4"}}})
		}},
		{"record removal", func(w *Writer) error {
			return w.RecordRemoval(Removal{Rseq: 2, Why: GoneRemoved, FGUID: g("F2"), UIDValidity: 200, Pairs: []Pair{{UID: 2, GUID: "g4"}}})
		}},
		s.commit("b4"),
		{"raise foreign alarm", func(w *Writer) error {
			id, err := w.Alarm(Alarm{Kind: AlarmForeignSnapshot, Raised: at(13), Snapshots: []SnapID{snapID("foreign")}})
			s.alarmID = id
			return err
		}},
		{"ack foreign alarm", func(w *Writer) error { return w.Ack(s.alarmID, "admin", at(14)) }},
		{"plan", func(w *Writer) error {
			_, err := w.Plan(Plan{Kind: "cleanup", Cutoff: 5000, Mailbox: "alice", Created: at(15), Expires: at(15) + 86400, Bytes: 300,
				Mailboxes: []PlanMailbox{{Login: "alice@example.test", Items: 2}}},
				func(add func(PlanItem) error) error {
					if err := add(PlanItem{FGUID: g("F2"), UIDValidity: 200, UID: 1, GUID: "g3"}); err != nil {
						return err
					}
					return add(PlanItem{FGUID: g("F1"), UIDValidity: 101, UID: 1, GUID: "g7"})
				})
			return err
		}},
		{"set grace", func(w *Writer) error {
			return w.SetGrace(&Grace{Created: at(16), Due: at(16) + 86400, Messages: 2, Bytes: 300})
		}},
		{"update meta", func(w *Writer) error {
			return w.UpdateMeta(func(m *Meta) error { m.ModeSeen, m.AgeSeen, m.WidenedAt = "copy-delete", 730, at(16); return nil })
		}},
		{"dump failed", func(w *Writer) error { _, _, err := w.DumpFailed(snapID("b4"), 3, nil); return err }},
		{"mark c4 bad", func(w *Writer) error { _, err := w.MarkBad([]SHA{shaOf("c4")}, BadPartial, nil); return err }},
		{"checkpoint", func(w *Writer) error {
			os.Remove(s.cp.Checkpoint)
			if err := w.View(func(r *ReadTx) error {
				_, _, err := r.WriteCheckpoint(s.cp.Checkpoint, time.Unix(at(17), 0))
				return err
			}); err != nil {
				return err
			}
			_, err := w.CommitBatch(s.batches["cp"])
			return err
		}},
		{"end run 2", func(w *Writer) error { return w.EndRun(2, at(18), RunOK, false) }},
		{"start run 3", func(w *Writer) error { _, err := w.StartRun(ridOf(3), at(20)); return err }},
		s.commit("b5", FolderState{FGUID: g("F5"), UIDNext: 2, Messages: 1, ListedAt: at(21), Dirty: true}),
		s.commit("b6"),
		{"update folders", func(w *Writer) error {
			return w.UpdateFolders([]FolderState{{FGUID: g("F1"), UIDNext: 3, Messages: 2, HighestModseq: 12, ListedAt: at(22)}})
		}},
		{"end run 3", func(w *Writer) error { return w.EndRun(3, at(23), RunFailed, false) }},
	}
}

// run applies every step to a new index and returns its path.
func (s *scenario) run() string {
	path := newIndex(s.t)
	for i, st := range s.steps() {
		if err := st.do(testWriter(path, int64(i))); err != nil {
			s.t.Fatalf("step %d %s: %v", i, st.name, err)
		}
	}
	return path
}
