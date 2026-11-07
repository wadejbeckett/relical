package archive

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// tick runs the copy an hour after the last one with restic's clock at
// the copy's, so a snapshot's time in the repository is the time its
// commit recorded.
func (f *copyFix) tick() CopyResult {
	f.t.Helper()
	f.rs.SetNow(f.clock.Add(time.Hour))
	return f.ok()
}

func (f *copyFix) rebuildEnv() RebuildEnv {
	return RebuildEnv{Paths: f.p, Now: func() time.Time { return f.clock },
		Repo: func(o keys.Owner) (RebuildRepo, error) { return f.env.RepoFor(o.AID, mustKey(f.t, f.p, o.AID)) }}
}

func (f *copyFix) rebuild(dryRun bool) RebuildResult {
	f.t.Helper()
	res, err := Rebuild(context.Background(), f.rebuildEnv(), f.aid(), "", dryRun)
	if err != nil {
		f.t.Fatalf("rebuild: %v", err)
	}
	return res
}

// indexDump renders what a rebuild must reproduce, numbers resolved to
// ids and SHA-256s: snapshots, contents (size, holding snapshot),
// mailboxes, folders (identity, names, UIDVALIDITY, alive, exempt),
// instances and runs (run id, snapshots, counts). The confirmation state
// and the listing caches, which a rebuild resets, are left out.
func indexDump(t *testing.T, path string) string {
	t.Helper()
	var lines []string
	add := func(format string, a ...any) { lines = append(lines, fmt.Sprintf(format, a...)) }
	err := index.NewWriter(path).View(func(r *index.ReadTx) error {
		snapOf := func(n uint32) string {
			s, ok, err := r.SnapshotN(n)
			if err != nil || !ok {
				return fmt.Sprintf("missing-%d", n)
			}
			return s.ID.String()[:12]
		}
		if err := r.ForEachSnapshot(func(s index.Snapshot) error {
			add("snap %s t=%d rid=%s b=%d rseq=%d kind=%s contents=%d dap=%d state=%d",
				s.ID.String()[:12], s.Time, s.RID, s.Batch, s.Rseq, s.Kind, s.Contents, s.DataAddedPacked, s.State)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachContent(func(c index.Content) error {
			add("content %s size=%d snap=%s", c.SHA.String()[:12], c.Size, snapOf(c.Snap))
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachMailbox(func(m index.Mailbox) error {
			add("mbx %d %v inbox=%s first=%d last=%d live=%v", m.Mbx, m.Locals, m.InboxGUID, m.FirstSeen, m.LastSeen, m.Live)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachFolder(func(f index.Folder) error {
			add("folder %s mbx=%d %q uidv=%d alive=%v exempt=%q", f.FGUID, f.Mbx, f.Names, f.UIDValidity, f.Alive, f.Exempt)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachInstanceAll(func(in index.Instance) error {
			c, _, _ := r.ContentN(in.Content)
			add("inst %s/%d/%d %s %s size=%d recv=%d flags=%s added=%d gone=%d why=%s",
				in.FGUID, in.UIDValidity, in.UID, in.GUID, c.SHA.String()[:12], in.Size, in.Received,
				index.FlagString(in.Flags), in.AddedRseq, in.GoneRseq, in.GoneWhy)
			return nil
		}); err != nil {
			return err
		}
		return r.ForEachRun(func(run index.Run) error {
			var ids []string
			for _, n := range run.Snapshots {
				ids = append(ids, snapOf(n))
			}
			add("run %d %s snaps=%v adds=%d gones=%d", run.Rseq, run.RID, ids, run.Adds, run.Gones)
			return nil
		})
	})
	if err != nil {
		t.Fatalf("dump of %s: %v", path, err)
	}
	sort.Strings(lines)
	return strings.Join(lines, "\n")
}

// history makes an archive with deliveries, a deletion, a flag change and
// a move over five runs, with checkpoints every two batches. It records
// the snapshot ids in the order the runs wrote them, and returns those of
// the checkpoints.
func (f *copyFix) history() []string {
	f.t.Helper()
	f.env.Archive.CheckpointEveryBatches = 2
	f.dc.AddUser(bob, -1)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.record(f.tick())
	three := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "one\n"})
	f.record(f.tick())
	f.dc.Delete(alice, "INBOX", f.dc.Bases(alice, "INBOX")[0])
	f.dc.SetFlags(alice, "INBOX.Work", f.dc.Bases(alice, "INBOX.Work")[0], "FS")
	f.record(f.tick())
	f.dc.Move(alice, "INBOX", "INBOX.Work", three)
	f.record(f.tick())
	f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "four\n"})
	f.record(f.tick())
	var cps []string
	for _, id := range f.written {
		if f.snapshotRow(id).Kind == index.KindCheckpoint {
			cps = append(cps, id)
		}
	}
	if len(cps) < 2 {
		f.t.Fatalf("the history wrote %d checkpoints, the tests need two", len(cps))
	}
	if f.snapshotRow(f.written[len(f.written)-1]).Kind == index.KindCheckpoint {
		f.t.Fatal("the history ends with a checkpoint: no manifest is read after it")
	}
	return cps
}

// record appends the snapshots a run wrote, in the order of their
// numbers in the index.
func (f *copyFix) record(r CopyResult) {
	f.t.Helper()
	known := map[string]bool{}
	for _, id := range f.written {
		known[id] = true
	}
	var fresh []index.Snapshot
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachSnapshot(func(s index.Snapshot) error {
			if !known[s.ID.String()] {
				fresh = append(fresh, s)
			}
			return nil
		})
	})
	sort.Slice(fresh, func(i, j int) bool { return fresh[i].N < fresh[j].N })
	for _, s := range fresh {
		f.written = append(f.written, s.ID.String())
	}
}

// after counts the snapshots written after snapshot id.
func (f *copyFix) after(id string) int {
	for i, w := range f.written {
		if w == id {
			return len(f.written) - 1 - i
		}
	}
	f.t.Fatalf("snapshot %s was not written", id)
	return 0
}

func (f *copyFix) metaOf() index.Meta {
	f.t.Helper()
	var m index.Meta
	f.read(func(r *index.ReadTx) error {
		var err error
		m, err = r.Meta()
		return err
	})
	return m
}

// The rebuilt index equals the live one but for the confirmation: every
// content pending, every folder dirty, a full listing needed and no mode
// seen; the old index is kept as a .bak, and the next run confirms every
// content again with no alarm.
func TestRebuildEqualsTheLiveIndexExceptConfirmation(t *testing.T) {
	f := newCheckedFix(t)
	cps := f.history()
	want := indexDump(t, f.p.Index(f.aid()))
	before := f.metaOf()
	contents := len(f.contents())
	f.clock = f.clock.Add(time.Minute)

	res := f.rebuild(false)
	newest := cps[len(cps)-1]
	if res.DryRun || res.Checkpoint == nil || *res.Checkpoint != newest || res.LaterSnapshots != f.after(newest) || len(res.Warnings) != 0 {
		t.Fatalf("result %+v", res)
	}
	bak := "index.db." + rebuildStamp(f.clock) + ".bak"
	if res.Kept == nil || *res.Kept != bak {
		t.Fatalf("kept %v, want %s", res.Kept, bak)
	}
	if got := indexDump(t, filepath.Join(f.p.Dir(f.aid()), bak)); got != want {
		t.Fatalf("the .bak is not the old index")
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Fatalf("the rebuilt index differs from the live one:\nwant\n%s\ngot\n%s", want, got)
	}
	for _, c := range f.contents() {
		if c.State != index.ContentPending || c.ConfirmedAt != 0 {
			t.Errorf("content %+v", c)
		}
	}
	f.read(func(r *index.ReadTx) error {
		return r.ForEachFolder(func(fo index.Folder) error {
			if !fo.Dirty {
				t.Errorf("folder %s is not dirty", fo.FGUID)
			}
			return nil
		})
	})
	m := f.metaOf()
	if !m.FullListingNeeded || m.RebuiltAt != f.clock.Unix() || m.ModeSeen != "" || m.AgeSeen != 0 || m.RepoID != before.RepoID ||
		m.State != before.State || m.StateSince != before.StateSince || m.Binding != before.Binding || m.SubscriptionName != before.SubscriptionName {
		t.Errorf("meta %+v, before %+v", m, before)
	}
	if !reflect.DeepEqual(res.Total.Current, res.Total.Rebuilt) || res.Total.Rebuilt.Contents != contents || len(res.Mailboxes) != 2 {
		t.Errorf("comparison %+v", res)
	}
	for _, mb := range res.Mailboxes {
		if mb.Current != mb.Rebuilt || !strings.HasSuffix(mb.Login, "@example.test") {
			t.Errorf("mailbox %+v", mb)
		}
	}
	if left, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "rebuild-*")); len(left) != 0 {
		t.Errorf("work files left: %v", left)
	}

	r := f.tick()
	if r.Confirmed != contents || len(r.Alarms) != 0 || r.NewContents != 0 {
		t.Fatalf("the run after the rebuild %+v", r)
	}
	for _, c := range f.contents() {
		if c.State != index.ContentConfirmed {
			t.Errorf("after the run: content %+v", c)
		}
	}
	if m := f.metaOf(); m.FullListingNeeded {
		t.Errorf("a full listing ran, but full_listing_needed is still set")
	}
}

// A dry run leaves the index as it is, keeps the rebuilt file beside it
// and compares the two; the contract fixture's shape is its answer.
func TestRebuildDryRunKeepsTheRebuiltFileBeside(t *testing.T) {
	f := newCheckedFix(t)
	f.history()
	path := f.p.Index(f.aid())
	want := indexDump(t, path)
	f.clock = f.clock.Add(time.Minute)
	res := f.rebuild(true)
	name := "index.db.rebuild-" + rebuildStamp(f.clock)
	if !res.DryRun || res.Kept == nil || *res.Kept != name || res.Total.Current != res.Total.Rebuilt {
		t.Fatalf("result %+v", res)
	}
	if got := indexDump(t, filepath.Join(f.p.Dir(f.aid()), name)); got != want {
		t.Errorf("the kept file is not the rebuild")
	}
	if got := indexDump(t, path); got != want {
		t.Errorf("the dry run changed the index")
	}
	for _, c := range f.contents() {
		if c.State != index.ContentConfirmed {
			t.Errorf("the dry run changed content %+v", c)
		}
	}
	if m := f.metaOf(); m.FullListingNeeded || m.RebuiltAt != 0 {
		t.Errorf("the dry run changed meta %+v", m)
	}
	if baks, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*.bak")); len(baks) != 0 {
		t.Errorf("a dry run moved the index aside: %v", baks)
	}
}

// A checkpoint cut short at the destination is not used: the one before
// it is, with the manifests after that, and the index is the same.
func TestRebuildFallsBackFromATruncatedCheckpoint(t *testing.T) {
	f := newCheckedFix(t)
	cps := f.history()
	want := indexDump(t, f.p.Index(f.aid()))
	newest, older := cps[len(cps)-1], cps[len(cps)-2]
	var ck *resticmodel.Snapshot
	for _, s := range f.snapshots() {
		if s.ID == newest {
			ck = s
		}
	}
	body := f.fileOf(ck, manifest.CheckpointName)
	cut := body[:strings.LastIndex(strings.TrimSuffix(string(body), "\n"), "\n")+1]
	f.rs.ReplaceFile(f.repo(), newest, ck.Paths[0]+"/"+manifest.CheckpointName, cut)

	res := f.rebuild(false)
	if res.Checkpoint == nil || *res.Checkpoint != older || res.LaterSnapshots != f.after(older) {
		t.Fatalf("result %+v, want checkpoint %s", res, older)
	}
	if len(res.Warnings) != 1 || !strings.Contains(res.Warnings[0], "checkpoint "+newest+" cannot be used") {
		t.Errorf("warnings %q", res.Warnings)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Fatalf("the rebuild from the older checkpoint differs:\nwant\n%s\ngot\n%s", want, got)
	}
}

// Without a usable checkpoint every manifest is read.
func TestRebuildWithoutACheckpointReadsEveryManifest(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	res := f.rebuild(false)
	if res.Checkpoint != nil || res.LaterSnapshots != len(f.snapshots()) {
		t.Fatalf("result %+v", res)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Fatalf("differs:\nwant\n%s\ngot\n%s", want, got)
	}
}

// A content the manifests name but whose snapshot does not list its
// file is not trusted: it is recorded lost, its folder is dirty, and the
// next run archives the message again.
func TestRebuildTrustsNoManifestLineWithoutTheFile(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	snap := f.snapshots()[0]
	sha := shaOf("one\n")
	f.rs.RemoveFile(f.repo(), snap.ID, snap.Paths[0]+"/c/"+sha[:2]+"/"+sha)

	res := f.rebuild(false)
	if len(res.Warnings) != 1 || !strings.Contains(res.Warnings[0], "1 content named by the manifests is not in its snapshot") {
		t.Fatalf("warnings %q", res.Warnings)
	}
	if c := f.content("one\n"); c.State != index.ContentLost {
		t.Errorf("the content without its file is %v", c.State)
	}
	if c := f.content("two\n"); c.State != index.ContentPending {
		t.Errorf("the content with its file is %v", c.State)
	}
	// The confirmation of the snapshot reads the file back absent: the
	// destination lost it, and an integrity alarm says so.
	r := f.tick()
	if r.NewContents != 1 || r.Confirmed != 2 || len(r.Alarms) != 1 || len(f.alarmsOf(index.AlarmIntegrity)) != 1 {
		t.Fatalf("the run after the rebuild %+v", r)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed || c.Snap == f.snapshotRow(snap.ID).N {
		t.Errorf("the message was not archived again: %+v", c)
	}
}

// Snapshots written under an earlier server id are known after a
// rebuild: the next run, under a new server id, raises no alarm. An
// index.db that is missing is rebuilt by the run itself.
func TestARunRebuildsAMissingIndexAndAnEarlierHostRaisesNoAlarm(t *testing.T) {
	f := newCheckedFix(t)
	f.env.ServerID = "old.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	if err := os.Remove(f.p.Index(f.aid())); err != nil {
		t.Fatal(err)
	}
	// The owner file of the replacement server names only its own host.
	o, err := keys.ReadOwner(f.p.Keys, f.aid())
	if err != nil {
		t.Fatal(err)
	}
	o.Hosts = o.Hosts[:0]
	o.AddHost("host.example.test", f.clock)
	if err := keys.RewriteOwner(f.p.Keys, o); err != nil {
		t.Fatal(err)
	}
	f.env.ServerID = "host.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})

	r := f.tick()
	if len(r.Alarms) != 0 || r.NewContents != 1 || r.Confirmed != 3 {
		t.Fatalf("the run %+v", r)
	}
	joined := strings.Join(r.Warnings, "\n")
	if !strings.Contains(joined, "index.db was missing; it was rebuilt from the repository") {
		t.Errorf("warnings %q", r.Warnings)
	}
	if baks, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*.bak")); len(baks) != 0 {
		t.Errorf("nothing was there to move aside, yet: %v", baks)
	}
	got := indexDump(t, f.p.Index(f.aid()))
	for _, l := range strings.Split(want, "\n") {
		if !strings.Contains(got, l) {
			t.Errorf("the rebuilt index lost %q", l)
		}
	}
	if len(f.alarms()) != 0 {
		t.Errorf("alarms %+v", f.alarms())
	}
	// And the next run as well.
	if r := f.tick(); len(r.Alarms) != 0 {
		t.Errorf("the second run %+v", r)
	}
}

// A rebuild refuses a listing that is not clean and changes nothing.
func TestRebuildRefusesAFailedListing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	f.rs.MakeUnreadable(f.repo(), f.snapshots()[0].ID)
	for _, dry := range []bool{true, false} {
		_, err := Rebuild(context.Background(), f.rebuildEnv(), "", "example.test", dry)
		if err == nil || !strings.Contains(err.Error(), "could not be read completely") || !strings.Contains(err.Error(), "nothing was rebuilt") {
			t.Errorf("dry run %v: %v", dry, err)
		}
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the index changed")
	}
	left, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*rebuild*"))
	baks, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*.bak"))
	if len(left)+len(baks) != 0 {
		t.Errorf("files left: %v %v", left, baks)
	}
}

// A .bak is never overwritten: one in the way stops the rebuild, the
// index stays, and an earlier rebuild's .bak survives a later one.
func TestRebuildNeverOverwritesABak(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	dir := f.p.Dir(f.aid())
	want := indexDump(t, f.p.Index(f.aid()))
	first := f.rebuild(false)
	firstBak, err := os.ReadFile(filepath.Join(dir, *first.Kept))
	if err != nil {
		t.Fatal(err)
	}

	f.clock = f.clock.Add(time.Minute)
	in := filepath.Join(dir, "index.db."+rebuildStamp(f.clock)+".bak")
	if err := os.WriteFile(in, []byte("an older copy"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := Rebuild(context.Background(), f.rebuildEnv(), f.aid(), "", false); err == nil || !strings.Contains(err.Error(), "nothing was rebuilt") {
		t.Fatalf("a rebuild over a .bak: %v", err)
	}
	if b, _ := os.ReadFile(in); string(b) != "an older copy" {
		t.Errorf("the .bak in the way was overwritten")
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the index changed")
	}
	if left, _ := filepath.Glob(filepath.Join(dir, "index.db.rebuild-*")); len(left) != 0 {
		t.Errorf("rebuild files left: %v", left)
	}

	f.clock = f.clock.Add(time.Minute)
	f.rebuild(false)
	if b, err := os.ReadFile(filepath.Join(dir, *first.Kept)); err != nil || string(b) != string(firstBak) {
		t.Errorf("the first rebuild's .bak changed: %v", err)
	}
}

// Alarms, their acknowledgements and the snapshots acknowledged alarms
// put into ackedsnap are carried into the rebuilt index: a rebuild never
// lifts a freeze on removal.
func TestRebuildCarriesTheAlarms(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	other := f.writeSnapshot("clone.example.test", "aid:a9999999999999999")
	f.tick()
	foreign := f.alarmsOf(index.AlarmForeignSnapshot)
	if len(foreign) != 1 {
		t.Fatalf("alarms %+v", f.alarms())
	}
	if _, err := Acknowledge(f.p, f.aid(), foreign[0].ID, "admin", f.clock); err != nil {
		t.Fatal(err)
	}
	w := index.NewWriter(f.p.Index(f.aid()))
	open, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(), Detail: []byte(`{"detail":"1 content failed read-back"}`)})
	if err != nil {
		t.Fatal(err)
	}
	wantAlarms := f.alarms()

	f.rebuild(false)
	if got := f.alarms(); !reflect.DeepEqual(got, wantAlarms) {
		t.Fatalf("alarms\n%+v\nwant\n%+v", got, wantAlarms)
	}
	if !f.unacknowledged() {
		t.Errorf("alarm %s no longer freezes removal", open)
	}
	id, _ := index.ParseSnapID(other)
	f.read(func(r *index.ReadTx) error {
		if a, ok := r.AckedSnapshot(id); !ok || a != foreign[0].ID {
			t.Errorf("ackedsnap of %s: %q %v", other, a, ok)
		}
		return nil
	})
	if r := f.tick(); len(r.Alarms) != 0 {
		t.Errorf("the acknowledged foreign snapshot alarms again: %+v", r)
	}
}

// A busy archive is not rebuilt.
func TestRebuildWaitsForTheRunLock(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	l, err := LockRun(f.p, f.aid(), 0)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Release()
	saved := RebuildLockWait
	RebuildLockWait = 50 * time.Millisecond
	defer func() { RebuildLockWait = saved }()
	if _, err := Rebuild(context.Background(), f.rebuildEnv(), f.aid(), "", true); err == nil || !strings.Contains(err.Error(), "is busy") {
		t.Errorf("rebuild of a busy archive: %v", err)
	}
}

// A manifest cut short gives no event, and its contents are taken from
// what its snapshot lists, never from its own lines.
func TestRebuildTakesTheContentsOfACutShortManifestFromTheListing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	first := f.snapshots()[0]
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.tick()
	// Only the header is left: no content line, no trailer.
	body := f.fileOf(first, manifest.ManifestName)
	cut := body[:strings.Index(string(body), "\n")+1]
	f.rs.ReplaceFile(f.repo(), first.ID, first.Paths[0]+"/"+manifest.ManifestName, cut)

	res := f.rebuild(false)
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "the manifest of snapshot "+first.ID+" is cut short") {
		t.Fatalf("warnings %q", res.Warnings)
	}
	n := f.snapshotRow(first.ID).N
	for _, body := range []string{"one\n", "two\n"} {
		if c := f.content(body); c.State != index.ContentPending || c.Snap != n || c.Size != uint64(len(body)) {
			t.Errorf("%q: %+v, want pending in snapshot %d", body, c, n)
		}
	}
}

// A content listing that fails for a reason other than damaged data (a
// lost connection) is tried again, and the rebuild is then as if it had
// not failed.
func TestRebuildListsAgainAfterAFailedListing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	f.rs.Fault(resticmodel.Fault{Command: "ls", Times: 1, Exit: 1, Stderr: "Fatal: unable to open repository at sftp:box:archive: unable to start the sftp session, error: unexpected EOF"})
	res := f.rebuild(false)
	if len(res.Warnings) != 0 {
		t.Errorf("warnings %q", res.Warnings)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the rebuilt index differs:\nwant\n%s\ngot\n%s", want, got)
	}
	if c := f.content("one\n"); c.State != index.ContentPending {
		t.Errorf("one is %v", c.State)
	}
}

// A content listing that fails twice for a reason other than damaged data
// stops the rebuild, with nothing changed.
func TestRebuildStopsWhenTheListingKeepsFailing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	f.rs.Fault(resticmodel.Fault{Command: "ls", Exit: 1, Stderr: "Fatal: unable to open repository at sftp:box:archive: unable to start the sftp session, error: unexpected EOF"})
	for _, dry := range []bool{true, false} {
		_, err := Rebuild(context.Background(), f.rebuildEnv(), f.aid(), "", dry)
		if err == nil || !strings.Contains(err.Error(), "nothing was rebuilt") || !strings.Contains(err.Error(), "sftp session") {
			t.Errorf("dry run %v: %v", dry, err)
		}
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the index changed")
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one is %v", c.State)
	}
	left, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*rebuild*"))
	baks, _ := filepath.Glob(filepath.Join(f.p.Dir(f.aid()), "*.bak"))
	if len(left)+len(baks) != 0 {
		t.Errorf("files left: %v %v", left, baks)
	}
}

// A snapshot whose tree restic cannot decrypt is taken as holding
// nothing, even the files restic listed before it stopped: its contents
// are lost, and the warning names it.
func TestRebuildTakesADamagedTreeAsHoldingNothing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	snap := f.snapshots()[0]
	// restic 0.19.1's message; the fake lists every file before it.
	f.rs.Fault(resticmodel.Fault{Command: "ls", Times: 1, Run: true, Exit: 1,
		Stderr: `{"message_type":"exit_error","code":1,"message":"decrypting blob <tree/fceb599e> from pack ` + strings.Repeat("b6", 32) + ` failed: ciphertext verification failed"}`})
	res := f.rebuild(false)
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "the contents of snapshot "+snap.ID+" could not be listed") {
		t.Errorf("warnings %q", res.Warnings)
	}
	if c := f.content("one\n"); c.State != index.ContentLost {
		t.Errorf("one is %v", c.State)
	}
	if n := f.rs.CallsTo(f.repo(), "ls"); n != 1 {
		t.Errorf("restic ls ran %d times; damaged data is not listed again", n)
	}
}

// A snapshot with this archive's id written by a cloned server is a
// foreign snapshot; once its alarm is acknowledged it is never imported
// (5.6 step 3), by a rebuild neither.
func TestRebuildNeverImportsAnAcknowledgedSnapshot(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	// The clone: a copy of this server's archive state and owner file,
	// writing under its own host name, then this server's state as it
	// was.
	dir := f.p.Dir(f.aid())
	saved := filepath.Join(t.TempDir(), "state")
	copyTree(t, dir, saved)
	owner, err := keys.ReadOwner(f.p.Keys, f.aid())
	if err != nil {
		t.Fatal(err)
	}
	before := len(f.snapshots())
	server := f.env.ServerID
	f.env.ServerID = "clone.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	f.env.ServerID = server
	snaps := f.snapshots()
	if len(snaps) != before+1 {
		t.Fatalf("the clone wrote %d snapshots, the test needs one", len(snaps)-before)
	}
	clone := snaps[len(snaps)-1].ID
	if err := os.RemoveAll(dir); err != nil {
		t.Fatal(err)
	}
	copyTree(t, saved, dir)
	if err := keys.RewriteOwner(f.p.Keys, owner); err != nil {
		t.Fatal(err)
	}

	f.tick()
	foreign := f.alarmsOf(index.AlarmForeignSnapshot)
	if len(foreign) != 1 || len(foreign[0].Snapshots) != 1 || foreign[0].Snapshots[0].String() != clone {
		t.Fatalf("alarms %+v", f.alarms())
	}
	if _, err := Acknowledge(f.p, f.aid(), foreign[0].ID, "admin", f.clock); err != nil {
		t.Fatal(err)
	}
	want := indexDump(t, f.p.Index(f.aid()))
	if strings.Contains(want, clone[:12]) {
		t.Fatal("the index knows the clone's snapshot before the rebuild")
	}

	res := f.rebuild(false)
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "acknowledged") {
		t.Errorf("warnings %q", res.Warnings)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the rebuild imported the acknowledged snapshot:\nwant\n%s\ngot\n%s", want, got)
	}
	if r := f.tick(); len(r.Alarms) != 0 {
		t.Errorf("the run after the rebuild %+v", r)
	}
}

// A rebuild that has put the rebuilt index in place is reported as done
// even when summary.json cannot be written after that: a warning says
// what failed.
func TestARebuildDoneBeforeAFailureAfterItIsReportedDone(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	want := indexDump(t, f.p.Index(f.aid()))
	if err := os.Remove(f.p.Summary(f.aid())); err != nil && !os.IsNotExist(err) {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(f.p.Summary(f.aid()), "x"), 0o700); err != nil {
		t.Fatal(err)
	}
	res, err := Rebuild(context.Background(), f.rebuildEnv(), f.aid(), "", false)
	if err != nil {
		t.Fatalf("rebuild: %v", err)
	}
	if res.Kept == nil || !strings.Contains(strings.Join(res.Warnings, "\n"), "summary.json could not be written") {
		t.Errorf("result %+v", res)
	}
	if c := f.content("one\n"); c.State != index.ContentPending {
		t.Errorf("the index was not replaced: one is %v", c.State)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the rebuilt index differs")
	}
}

// A snapshot whose tree restic 0.19.1 no longer has ("id <tree> not found
// in repository", as after a repair packs that could not salvage it) is
// taken as holding nothing, like a damaged one: listed once, its contents
// lost, the warning names it, and the rebuild finishes.
func TestRebuildTakesASnapshotWithoutItsTreeAsHoldingNothing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	snap := f.snapshots()[0]
	f.rs.DropTree(f.repo(), snap.ID, snap.Paths[0]+"/c/"+shaOf("one\n")[:2])
	res := f.rebuild(false)
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "the contents of snapshot "+snap.ID+" could not be listed") {
		t.Errorf("warnings %q", res.Warnings)
	}
	if c := f.content("one\n"); c.State != index.ContentLost {
		t.Errorf("one is %v", c.State)
	}
	if n := f.rs.CallsTo(f.repo(), "ls"); n != 1 {
		t.Errorf("restic ls ran %d times; a tree that is gone is not listed again", n)
	}
}
