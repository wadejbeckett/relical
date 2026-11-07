package archive

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

func resticFault(command string, times int) resticmodel.Fault {
	return resticmodel.Fault{Command: command, Times: times, Exit: 1, Stderr: "Fatal: unable to open repository: connection lost"}
}

// recordingReconciler is the real reconcile, keeping what each call
// returned.
type recordingReconciler struct {
	outs []Reconciled
}

func (r *recordingReconciler) Reconcile(ctx context.Context, run *Run) (Reconciled, error) {
	out, err := RepositoryReconciler{}.Reconcile(ctx, run)
	r.outs = append(r.outs, out)
	return out, err
}

func (r *recordingReconciler) last() Reconciled { return r.outs[len(r.outs)-1] }

// writeSnapshot writes a snapshot into the archive's repository as
// another writer would: a directory holding one file, with host and tags.
func (f *copyFix) writeSnapshot(host string, tags ...string) string {
	f.t.Helper()
	dir := filepath.Join(f.t.TempDir(), "other")
	if err := os.Mkdir(dir, 0o700); err != nil {
		f.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, "file"), []byte(host+strings.Join(tags, ",")), 0o600); err != nil {
		f.t.Fatal(err)
	}
	saved := f.env.ServerID
	f.env.ServerID = host
	defer func() { f.env.ServerID = saved }()
	repo, err := f.env.RepoFor(f.aid(), mustKey(f.t, f.p, f.aid()))
	if err != nil {
		f.t.Fatal(err)
	}
	b, err := repo.BackupDir(context.Background(), dir, tags)
	if err != nil {
		f.t.Fatal(err)
	}
	return b.Summary.SnapshotID
}

func (f *copyFix) runs() []index.Run {
	f.t.Helper()
	var out []index.Run
	f.read(func(r *index.ReadTx) error {
		return r.ForEachRun(func(run index.Run) error { out = append(out, run); return nil })
	})
	return out
}

func (f *copyFix) uidOf(login, folder, guid string) uint32 {
	f.t.Helper()
	fo := f.folder(login, folder)
	var uid uint32
	f.read(func(r *index.ReadTx) error {
		return r.ForEachInstance(fo.FGUID, fo.UIDValidity, func(in index.Instance) error {
			if in.GUID == guid {
				uid = in.UID
			}
			return nil
		})
	})
	if uid == 0 {
		f.t.Fatalf("no instance of %s in %s", guid, folder)
	}
	return uid
}

// removeArchived records messages guids of the folder as removed by
// Relical (as the removal pipeline does, 5.3 R6d and R6g) and deletes
// them from the mailbox.
func (f *copyFix) removeArchived(login, folder string, guids ...string) {
	f.t.Helper()
	fo := f.folder(login, folder)
	var pairs []index.Pair
	for _, guid := range guids {
		pairs = append(pairs, index.Pair{UID: f.uidOf(login, folder, guid), GUID: guid})
	}
	w := index.NewWriter(f.p.Index(f.aid()))
	rseq, err := w.StartRun("r20261106T120000Z-0a0b0c", f.clock.Unix())
	if err != nil {
		f.t.Fatal(err)
	}
	if err := w.JournalRemoval(index.Journal{Job: "j1", Mailbox: "alice", FGUID: fo.FGUID, UIDValidity: fo.UIDValidity, Pairs: pairs}); err != nil {
		f.t.Fatal(err)
	}
	if err := w.RecordRemoval(index.Removal{Rseq: rseq, Why: index.GoneRemoved, FGUID: fo.FGUID, UIDValidity: fo.UIDValidity, Pairs: pairs, Last: true}); err != nil {
		f.t.Fatal(err)
	}
	if err := w.EndRun(rseq, f.clock.Unix(), index.RunOK, false); err != nil {
		f.t.Fatal(err)
	}
	for _, guid := range guids {
		f.dc.Delete(login, folder, guid)
	}
}

// killed is the panic a hook raises to stop a run where a kill would.
type killed struct{}

// copyKilled runs the copy and stops it with a panic from a hook, as a
// SIGKILL would stop the process there.
func (f *copyFix) copyKilled() {
	f.t.Helper()
	defer func() {
		if v := recover(); v != nil {
			if _, ok := v.(killed); !ok {
				panic(v)
			}
		}
	}()
	f.copy()
	f.t.Fatal("the run was not stopped")
}

// A kill between restic's exit and the batch's commit (5.1 step 10)
// leaves a snapshot the index does not know, of a run the index started:
// the next run imports it from its manifest with no alarm, confirms it,
// and ends the stopped run as interrupted. Both on the archive's very
// first batch and on a later run's first batch.
func TestReconcileImportsTheSnapshotAKillLeft(t *testing.T) {
	for _, first := range []bool{true, false} {
		t.Run(fmt.Sprintf("first=%v", first), func(t *testing.T) {
			f := newCheckedFix(t)
			if !first {
				f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n"})
				f.ok()
			}
			guid := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			f.env.hooks.afterBackup = func() { panic(killed{}) }
			f.copyKilled()
			f.env.hooks.afterBackup = nil
			snaps := f.snapshots()
			orphan := snaps[len(snaps)-1].ID
			runs := f.runs()
			stopped := runs[len(runs)-1]
			if stopped.Result != index.RunRunning || len(stopped.Snapshots) != 0 || len(f.contents()) != len(snaps)-1 {
				t.Fatalf("after the kill: runs %+v, contents %d", runs, len(f.contents()))
			}
			backups := f.rs.CallsTo(f.repo(), "backup")
			r := f.ok()
			if len(r.Alarms) != 0 || len(f.alarms()) != 0 || r.NewContents != 0 || f.rs.CallsTo(f.repo(), "backup") != backups {
				t.Fatalf("the next run: %+v, alarms %v", r, f.alarms())
			}
			if !strings.Contains(strings.Join(r.Warnings, "\n"), "now recorded from its manifest") {
				t.Errorf("warnings %v", r.Warnings)
			}
			s := f.snapshotRow(orphan)
			if s.ConfirmedAt == 0 || s.Rseq != stopped.Rseq || f.content("one\n").State != index.ContentConfirmed || f.pendingCount() != 0 {
				t.Errorf("the imported snapshot %+v, content %+v", s, f.content("one\n"))
			}
			if got := f.live(alice, "INBOX"); !contains(got, guid) {
				t.Errorf("live %v", got)
			}
			for _, run := range f.runs() {
				if run.Rseq == stopped.Rseq && (run.Result != index.RunInterrupted || !reflect.DeepEqual(run.Snapshots, []uint32{s.N})) {
					t.Errorf("the stopped run %+v", run)
				}
			}
			if len(f.snapshots()) != len(snaps) {
				t.Errorf("the next run wrote %d snapshots", len(f.snapshots())-len(snaps))
			}
		})
	}
}

// A snapshot the repository no longer holds (absent from restic list
// snapshots of a clean listing) is lost with its contents: the live
// messages among them are archived again by the same run, the
// repository-rollback alarm names the message Relical removed whose copy
// was there, removal freezes and the run fails. Nothing is initialised,
// and the index keeps every record. When the snapshot is back, reconcile
// reads it back and returns its contents to confirmed.
func TestReconcileRollbackAndRecovery(t *testing.T) {
	f := newCheckedFix(t)
	removed := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "removed later\n"})
	kept := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "still here\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "second batch\n"})
	f.ok()
	f.removeArchived(alice, "INBOX", removed)
	first := f.snapshots()[0].ID
	saved, err := os.ReadFile(filepath.Join(f.repo(), "snapshots", first))
	if err != nil {
		t.Fatal(err)
	}
	f.rs.DropSnapshot(f.repo(), first)
	inits := f.rs.CallsTo(f.repo(), "init")
	r := f.copy()
	if r.OK() || len(r.Alarms) != 1 || !strings.Contains(strings.Join(r.Failures, "\n"), "no longer holds 1 snapshot") {
		t.Fatalf("the rollback run %+v", r)
	}
	al := f.alarms()
	if len(al) != 1 || al[0].Kind != index.AlarmRollback || !f.unacknowledged() {
		t.Fatalf("alarms %+v", al)
	}
	d := detailOf(t, al[0])
	byMailbox, _ := d["removed"].(map[string]any)
	msgs, _ := byMailbox["alice"].([]any)
	if len(byMailbox) != 1 || len(msgs) != 1 || msgs[0].(map[string]any)["message_guid"] != removed ||
		msgs[0].(map[string]any)["folder"] != "INBOX" || !reflect.DeepEqual(strs(d["snapshots"]), []string{first}) ||
		!strings.Contains(d["detail"].(string), "1 message that Relical removed may no longer exist anywhere") {
		t.Errorf("detail %v", d)
	}
	if s := f.snapshotRow(first); s.State != index.SnapLost {
		t.Errorf("snapshot %+v", s)
	}
	if c := f.content("removed later\n"); c.State != index.ContentLost {
		t.Errorf("the removed message's content %+v", c)
	}
	// The live message was archived again by the same run.
	if c := f.content("still here\n"); c.State != index.ContentConfirmed || c.Snap == f.snapshotRow(first).N || r.NewContents != 1 {
		t.Errorf("the live message's content %+v, %+v", c, r)
	}
	if f.rs.CallsTo(f.repo(), "init") != inits {
		t.Error("a rollback initialised the repository")
	}
	if got := f.live(alice, "INBOX"); !reflect.DeepEqual(got, []string{kept}) {
		t.Errorf("live %v", got)
	}
	// The next run raises nothing new.
	if r := f.ok(); len(r.Alarms) != 0 || len(f.alarms()) != 1 {
		t.Errorf("the run after %+v", r)
	}

	// The snapshot is back (a restored destination).
	if err := os.WriteFile(filepath.Join(f.repo(), "snapshots", first), saved, 0o600); err != nil {
		t.Fatal(err)
	}
	r = f.ok()
	if len(r.Alarms) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "in the repository again: 1 content read back") {
		t.Fatalf("the recovery %+v", r)
	}
	if s := f.snapshotRow(first); s.State != index.SnapOK {
		t.Errorf("snapshot %+v", s)
	}
	if c := f.content("removed later\n"); c.State != index.ContentConfirmed || c.Snap != f.snapshotRow(first).N {
		t.Errorf("the removed message's content %+v", c)
	}
	if c := f.content("still here\n"); c.State != index.ContentConfirmed || c.Snap == f.snapshotRow(first).N {
		t.Errorf("the content archived again %+v", c)
	}
	led, err := ReadLedger(f.p)
	if err != nil {
		t.Fatal(err)
	}
	found := false
	for _, e := range led {
		if e.Event == EventLostRecovered && e.AID == f.aid() && e.Detail["snapshot"] == first && e.Detail["contents"] == "1" {
			found = true
		}
	}
	if !found {
		t.Errorf("no ledger line for the recovery: %+v", led)
	}
}

// An unreadable or corrupt snapshot file (named by list snapshots, left
// out of snapshots with restic's "Ignoring" line and exit 0) is a failed
// listing: nothing becomes lost, no alarm, removal is skipped, copying
// goes on; the third failed listing in a row raises one integrity alarm,
// and a clean listing resets the count.
func TestReconcileFailedListingChangesNothing(t *testing.T) {
	for _, corrupt := range []bool{false, true} {
		t.Run(fmt.Sprintf("corrupt=%v", corrupt), func(t *testing.T) {
			f := newCheckedFix(t)
			rec := &recordingReconciler{}
			f.env.Reconciler = rec
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			f.ok()
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
			f.ok()
			first := f.snapshots()[0].ID
			second := f.snapshots()[1].ID
			saved, err := os.ReadFile(filepath.Join(f.repo(), "snapshots", first))
			if err != nil {
				t.Fatal(err)
			}
			if corrupt {
				f.rs.CorruptSnapshot(f.repo(), first)
			} else {
				f.rs.MakeUnreadable(f.repo(), first)
			}
			// Also gone at the backend: a clean listing would make it
			// lost, a failed one must not.
			f.rs.DropSnapshot(f.repo(), second)
			for i := 1; i <= 4; i++ {
				f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("more %d\n", i)})
				r := f.ok()
				out := rec.last()
				if out.CleanListing || r.NewContents != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "could not be read completely") {
					t.Fatalf("run %d: %+v, reconcile %+v", i, r, out)
				}
				want := 0
				if i == listingFailureAlarmAt {
					want = 1
				}
				if len(r.Alarms) != want {
					t.Fatalf("run %d: alarms %v", i, r.Alarms)
				}
				if m := meta(t, f.p, f.aid()); m.ListingFailures != int64(i) {
					t.Errorf("run %d: listing failures %d", i, m.ListingFailures)
				}
				for _, id := range []string{first, second} {
					if s := f.snapshotRow(id); s.State != index.SnapOK {
						t.Errorf("run %d: snapshot %s %+v", i, id, s)
					}
				}
				for _, c := range f.contents() {
					if c.State == index.ContentLost {
						t.Errorf("run %d: content %+v lost", i, c)
					}
				}
			}
			al := f.alarms()
			if len(al) != 1 || al[0].Kind != index.AlarmIntegrity || !reflect.DeepEqual(strs(detailOf(t, al[0])["snapshot_files"]), []string{first}) {
				t.Fatalf("alarms %+v", al)
			}
			if corrupt {
				if err := os.WriteFile(filepath.Join(f.repo(), "snapshots", first), saved, 0o600); err != nil {
					t.Fatal(err)
				}
			} else {
				f.rs.MakeReadable(f.repo(), first)
			}
			// The listing is clean again: the dropped snapshot is lost
			// now, and the count is reset.
			r := f.copy()
			if !rec.last().CleanListing || meta(t, f.p, f.aid()).ListingFailures != 0 || r.OK() {
				t.Errorf("the clean listing: %+v, %+v", r, rec.last())
			}
			if s := f.snapshotRow(second); s.State != index.SnapLost {
				t.Errorf("the dropped snapshot %+v", s)
			}
		})
	}
}

// A run of another server_id (a renamed or replaced server) raises no
// alarm: the snapshots the index knows are accepted whatever host wrote
// them, copying goes on and hosts gains the new name.
func TestReconcileServerIDChangeRaisesNothing(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.env.ServerID = "new-host.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	r := f.ok()
	if len(r.Alarms) != 0 || r.NewContents != 1 || len(f.alarms()) != 0 {
		t.Fatalf("result %+v", r)
	}
	o, _, err := Locate(f.p, guidA)
	if err != nil {
		t.Fatal(err)
	}
	if n := len(o.Hosts); n != 2 || o.Hosts[1].ServerID != "new-host.example.test" {
		t.Errorf("hosts %+v", o.Hosts)
	}
	snaps := f.snapshots()
	if snaps[0].Hostname != "host.example.test" || snaps[1].Hostname != "new-host.example.test" {
		t.Errorf("hosts of the snapshots %s %s", snaps[0].Hostname, snaps[1].Hostname)
	}
	f.env.ServerID = "host.example.test"
	if r := f.ok(); len(r.Alarms) != 0 {
		t.Errorf("back on the first host: %+v", r)
	}
}

// Snapshots unknown to the index whose run id it never started: a host
// outside the archive's hosts raises foreign-snapshot, a host inside it
// index-behind, and another archive's id foreign-snapshot. Each is named
// once, freezes removal, and copying goes on; none is imported.
func TestReconcileUnknownSnapshots(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	aid := f.aid()
	outside := f.writeSnapshot("cloned.example.test", "aid:"+aid, "rid:r20261101T000000Z-aaaaaa.1", "kind:content")
	inside := f.writeSnapshot("host.example.test", "aid:"+aid, "rid:r20261101T000000Z-bbbbbb.1", "kind:content")
	other := f.writeSnapshot("host.example.test", "aid:a9999999999999999", "rid:r20261101T000000Z-cccccc.1", "kind:content")
	untagged := f.writeSnapshot("host.example.test")
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	r := f.ok()
	if len(r.Alarms) != 2 || r.NewContents != 1 || !f.unacknowledged() {
		t.Fatalf("result %+v", r)
	}
	kinds := map[string][]string{}
	for _, a := range f.alarms() {
		kinds[a.Kind] = snapStrings(a.Snapshots)
	}
	want := map[string][]string{
		index.AlarmForeignSnapshot: sortedOf(outside, other, untagged),
		index.AlarmIndexBehind:     {inside},
	}
	if !reflect.DeepEqual(kinds, want) {
		t.Errorf("alarms %v, want %v", kinds, want)
	}
	for _, id := range []string{outside, inside, other, untagged} {
		sid, _ := index.ParseSnapID(id)
		f.read(func(rt *index.ReadTx) error {
			if _, ok, _ := rt.Snapshot(sid); ok {
				t.Errorf("snapshot %s was imported", id)
			}
			return nil
		})
	}
	if r := f.ok(); len(r.Alarms) != 0 || len(f.alarms()) != 2 {
		t.Errorf("the same snapshots alarmed again: %+v", r)
	}
}

// An acknowledged foreign-snapshot alarm is not raised again for the
// snapshots it named, which are never imported (nor stop the copy when a
// failed listing cannot load them); a new foreign snapshot raises a new
// alarm naming only it.
func TestReconcileAcknowledgedForeignSnapshotsStayQuiet(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	s1 := f.writeSnapshot("cloned.example.test", "aid:"+f.aid(), "rid:r20261101T000000Z-aaaaaa.1", "kind:content")
	r := f.ok()
	if len(r.Alarms) != 1 {
		t.Fatalf("result %+v", r)
	}
	if _, err := Acknowledge(f.p, f.aid(), r.Alarms[0], "admin", f.clock); err != nil {
		t.Fatal(err)
	}
	if r := f.ok(); len(r.Alarms) != 0 || f.unacknowledged() {
		t.Fatalf("after the acknowledgement %+v", r)
	}
	// Unloadable in a failed listing, it does not stop the copy: it is
	// known not to be this archive's.
	f.rs.MakeUnreadable(f.repo(), s1)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "during a failed listing\n"})
	if r := f.ok(); r.NewContents != 1 || len(r.Alarms) != 0 {
		t.Fatalf("a failed listing with the acknowledged snapshot unloaded %+v", r)
	}
	f.rs.MakeReadable(f.repo(), s1)
	s2 := f.writeSnapshot("cloned.example.test", "aid:"+f.aid(), "rid:r20261102T000000Z-aaaaaa.1", "kind:content")
	r = f.ok()
	if len(r.Alarms) != 1 {
		t.Fatalf("a new foreign snapshot %+v", r)
	}
	for _, a := range f.alarms() {
		if a.ID == r.Alarms[0] && !reflect.DeepEqual(snapStrings(a.Snapshots), []string{s2}) {
			t.Errorf("the new alarm names %v, not only %s (the acknowledged %s)", snapStrings(a.Snapshots), s2, s1)
		}
	}
}

// A snapshot that carries a run id this index started but whose manifest
// does not continue the index (here its previous snapshot is unknown) is
// not imported: it raises index-behind.
func TestReconcileOwnRunWithAnUnknownPrevIsNotImported(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.env.hooks.afterBackup = func() { panic(killed{}) }
	f.copyKilled()
	f.env.hooks.afterBackup = nil
	snaps := f.snapshots()
	orphan := snaps[len(snaps)-1].ID
	// An index that knows the stopped run but not the first run nor its
	// snapshot (as an index restored from an older copy could): the
	// orphan's prev is then a snapshot it does not know.
	m := meta(t, f.p, f.aid())
	runs := f.runs()
	stopped := runs[len(runs)-1]
	m.LastRseq = int64(stopped.Rseq) - 1
	if err := os.Remove(f.p.Index(f.aid())); err != nil {
		t.Fatal(err)
	}
	if err := index.Create(f.p.Index(f.aid()), m); err != nil {
		t.Fatal(err)
	}
	if rseq, err := index.NewWriter(f.p.Index(f.aid())).StartRun(stopped.RID, stopped.Start); err != nil || rseq != stopped.Rseq {
		t.Fatalf("rseq %d: %v", rseq, err)
	}
	r := f.ok()
	kinds := map[string][]string{}
	for _, a := range f.alarms() {
		kinds[a.Kind] = snapStrings(a.Snapshots)
	}
	if !reflect.DeepEqual(kinds[index.AlarmIndexBehind], sortedOf(snaps[0].ID, orphan)) || len(kinds) != 1 ||
		!strings.Contains(strings.Join(r.Warnings, "\n"), "previous snapshot "+snaps[0].ID+" is unknown to the index") {
		t.Errorf("alarms %v, result %+v", kinds, r)
	}
	sid, _ := index.ParseSnapID(orphan)
	f.read(func(rt *index.ReadTx) error {
		if _, ok, _ := rt.Snapshot(sid); ok {
			t.Error("the orphan was imported")
		}
		return nil
	})
}

// restic is asked few things per run (finding P2): an unchanged archive's
// run lists the snapshots twice (files and loaded) besides config and
// unlock; new mail in one folder adds its backup and one read-back.
func TestReconcileAndConfirmResticCalls(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.ok()
	diffOf := func(before map[string]int) map[string]int {
		d := map[string]int{}
		for k, v := range f.resticCalls() {
			if n := v - before[k]; n != 0 {
				d[k] = n
			}
		}
		return d
	}
	before := f.resticCalls()
	f.ok()
	if d := diffOf(before); !reflect.DeepEqual(d, map[string]int{"cat config": 1, "unlock": 1, "list snapshots": 1, "snapshots": 1}) {
		t.Errorf("an unchanged archive's run: %v", d)
	}
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "three\n"})
	before = f.resticCalls()
	f.ok()
	if d := diffOf(before); !reflect.DeepEqual(d, map[string]int{"cat config": 1, "unlock": 1, "list snapshots": 1, "snapshots": 1, "backup": 1, "dump": 1}) {
		t.Errorf("a run with one new message: %v", d)
	}
}

// A failing restic list snapshots stops the run before anything is
// written.
func TestReconcileListingCommandFailureStopsTheRun(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	backups := f.rs.CallsTo(f.repo(), "backup")
	f.rs.Fault(resticFault("list", 1))
	r := f.copy()
	if r.OK() || f.rs.CallsTo(f.repo(), "backup") != backups || !strings.Contains(strings.Join(r.Failures, "\n"), "restic list snapshots") {
		t.Errorf("result %+v", r)
	}
}

// dumpsOf counts the restic dump calls that read snapshot id.
func (f *copyFix) dumpsOf(id string) int {
	f.t.Helper()
	n := 0
	for _, c := range f.rs.Calls() {
		if c.Repo != f.repo() || testutil.ResticCommand(c.Argv) != "dump" {
			continue
		}
		for _, a := range c.Argv {
			if strings.HasPrefix(a, id) {
				n++
				break
			}
		}
	}
	return n
}

// An own run's snapshot that a kill left and that cannot be read this
// run (the dump of its manifest fails, or its file is the one a failed
// listing could not load) stops the archive's run before anything is
// staged: copying on would archive its messages a second time, and the
// orphan could then never be imported. The next run imports it with no
// alarm, and nothing stays frozen.
func TestReconcileUnreadOwnOrphanStopsTheCopy(t *testing.T) {
	for _, how := range []string{"dump", "listing"} {
		t.Run(how, func(t *testing.T) {
			f := newCheckedFix(t)
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n"})
			f.ok()
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			f.env.hooks.afterBackup = func() { panic(killed{}) }
			f.copyKilled()
			f.env.hooks.afterBackup = nil
			snaps := f.snapshots()
			orphan := snaps[len(snaps)-1].ID
			if how == "dump" {
				f.rs.Fault(resticFault("dump", 1))
			} else {
				f.rs.MakeUnreadable(f.repo(), orphan)
			}
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
			backups := f.rs.CallsTo(f.repo(), "backup")
			r := f.copy()
			if r.OK() || len(r.Alarms) != 0 || r.NewContents != 0 || f.rs.CallsTo(f.repo(), "backup") != backups ||
				!strings.Contains(strings.Join(r.Failures, "\n"), orphan) {
				t.Fatalf("the run that could not read the orphan: %+v", r)
			}
			if how == "listing" {
				f.rs.MakeReadable(f.repo(), orphan)
			}
			r = f.ok()
			if len(r.Alarms) != 0 || r.NewContents != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "now recorded from its manifest") {
				t.Fatalf("the run after: %+v", r)
			}
			if r := f.ok(); len(r.Alarms) != 0 || len(f.alarms()) != 0 || f.unacknowledged() {
				t.Fatalf("the run after that: %+v, alarms %+v", r, f.alarms())
			}
			if c := f.content("one\n"); c.State != index.ContentConfirmed || c.Snap != f.snapshotRow(orphan).N {
				t.Errorf("the orphan's content %+v", c)
			}
			if c := f.content("two\n"); c.State != index.ContentConfirmed {
				t.Errorf("the new content %+v", c)
			}
		})
	}
}

// A lost snapshot that is in the repository again returns to confirmed
// only the contents whose bytes read back: a member changed at the
// destination and a member gone from it stay lost, and one integrity
// alarm names both; nothing else changes state.
func TestReconcileRecoveryConfirmsOnlyWhatReadsBack(t *testing.T) {
	f := newCheckedFix(t)
	intact := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "intact\n"})
	damaged := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "damaged\n"})
	absent := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "absent\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "second batch\n"})
	f.ok()
	f.removeArchived(alice, "INBOX", intact, damaged, absent)
	first := f.snapshots()[0].ID
	saved, err := os.ReadFile(filepath.Join(f.repo(), "snapshots", first))
	if err != nil {
		t.Fatal(err)
	}
	f.rs.DropSnapshot(f.repo(), first)
	if r := f.copy(); r.OK() || len(r.Alarms) != 1 {
		t.Fatalf("the rollback run %+v", r)
	}
	if err := os.WriteFile(filepath.Join(f.repo(), "snapshots", first), saved, 0o600); err != nil {
		t.Fatal(err)
	}
	f.rs.ReplaceFile(f.repo(), first, f.staged("damaged\n"), []byte("damaged at the destination\n"))
	f.rs.RemoveFile(f.repo(), first, f.staged("absent\n"))
	r := f.ok()
	if r.Confirmed != 1 || len(r.Alarms) != 1 {
		t.Fatalf("the recovery %+v", r)
	}
	n := f.snapshotRow(first).N
	if c := f.content("intact\n"); c.State != index.ContentConfirmed || c.Snap != n {
		t.Errorf("intact %+v", c)
	}
	for _, body := range []string{"damaged\n", "absent\n"} {
		if c := f.content(body); c.State != index.ContentLost {
			t.Errorf("%q %+v", body, c)
		}
	}
	if c := f.content("second batch\n"); c.State != index.ContentConfirmed || c.Snap == n {
		t.Errorf("the second batch %+v", c)
	}
	var al *index.Alarm
	for _, a := range f.alarms() {
		if a.ID == r.Alarms[0] {
			a := a
			al = &a
		}
	}
	if al == nil || al.Kind != index.AlarmIntegrity {
		t.Fatalf("alarms %+v", f.alarms())
	}
	d := detailOf(t, *al)
	if !reflect.DeepEqual(strs(d["mismatch"]), []string{shaOf("damaged\n")}) || !reflect.DeepEqual(strs(d["missing"]), []string{shaOf("absent\n")}) ||
		d["snapshot"] != first {
		t.Errorf("detail %v", d)
	}
}

// A snapshot lost while it was still pending is confirmed by its
// read-back when it is in the repository again.
func TestReconcileRecoversALostPendingSnapshot(t *testing.T) {
	f := newCheckedFix(t)
	guid := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.rs.Fault(resticFault("dump", 1))
	f.ok()
	first := f.snapshots()[0].ID
	if f.pendingCount() != 1 || f.content("one\n").State != index.ContentPending {
		t.Fatalf("not pending: %+v", f.content("one\n"))
	}
	f.dc.Delete(alice, "INBOX", guid)
	saved, err := os.ReadFile(filepath.Join(f.repo(), "snapshots", first))
	if err != nil {
		t.Fatal(err)
	}
	f.rs.DropSnapshot(f.repo(), first)
	if r := f.copy(); r.OK() || f.snapshotRow(first).State != index.SnapLost || f.content("one\n").State != index.ContentLost {
		t.Fatalf("the rollback run %+v, content %+v", r, f.content("one\n"))
	}
	if err := os.WriteFile(filepath.Join(f.repo(), "snapshots", first), saved, 0o600); err != nil {
		t.Fatal(err)
	}
	r := f.ok()
	if r.Confirmed != 1 || len(r.Alarms) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "in the repository again: 1 content read back") {
		t.Fatalf("the recovery %+v", r)
	}
	s := f.snapshotRow(first)
	if c := f.content("one\n"); s.State != index.SnapOK || s.ConfirmedAt == 0 || c.State != index.ContentConfirmed || c.Snap != s.N || f.pendingCount() != 0 {
		t.Errorf("snapshot %+v, content %+v, pending %d", s, c, f.pendingCount())
	}
}

// A lost snapshot whose messages are all in a folder that has not
// changed since has them archived again by the rollback run itself.
func TestReconcileRollbackRestagesAnUnchangedFolder(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "inbox\n"})
	f.ok()
	first := f.snapshots()[0].ID
	n := f.snapshotRow(first).N
	f.rs.DropSnapshot(f.repo(), first)
	r := f.copy()
	if r.OK() || r.NewContents != 1 {
		t.Fatalf("the rollback run %+v", r)
	}
	if c := f.content("work\n"); c.State != index.ContentConfirmed || c.Snap == n {
		t.Errorf("the lost snapshot's content %+v", c)
	}
	if c := f.content("inbox\n"); c.State != index.ContentConfirmed {
		t.Errorf("the other content %+v", c)
	}
}

// A pending snapshot whose file a failed listing could not load is not
// read back: no dump of it, and its failed read-backs are not counted.
func TestReconcileFailedListingLeavesAnUnloadedPendingSnapshotAlone(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.rs.Fault(resticFault("dump", 1))
	f.ok()
	first := f.snapshots()[0].ID
	if s := f.snapshotRow(first); s.DumpFailures != 1 || f.pendingCount() != 1 {
		t.Fatalf("snapshot %+v", s)
	}
	f.rs.MakeUnreadable(f.repo(), first)
	dumps := f.dumpsOf(first)
	for i := 1; i <= 2; i++ {
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("more %d\n", i)})
		r := f.ok()
		if r.NewContents != 1 || f.dumpsOf(first) != dumps || f.snapshotRow(first).DumpFailures != 1 ||
			f.content("one\n").State != index.ContentPending {
			t.Fatalf("run %d: %+v, dumps %d, snapshot %+v", i, r, f.dumpsOf(first)-dumps, f.snapshotRow(first))
		}
	}
	f.rs.MakeReadable(f.repo(), first)
	if r := f.ok(); f.content("one\n").State != index.ContentConfirmed || f.pendingCount() != 0 {
		t.Errorf("the clean listing %+v", r)
	}
}

// Orphans of stopped runs are imported in prev order: when one cannot be
// read, the ones after it (which may continue it) wait for the run that
// reads it, and none of them raises an alarm.
func TestReconcileOrphansAfterAnUnreadOneWait(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.env.hooks.afterBackup = func() { panic(killed{}) }
	f.copyKilled()
	f.env.hooks.afterBackup = nil
	before, err := os.ReadFile(f.p.Index(f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	f.ok() // imports the first orphan
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.env.hooks.afterBackup = func() { panic(killed{}) }
	f.copyKilled()
	f.env.hooks.afterBackup = nil
	snaps := f.snapshots()
	first, second := snaps[len(snaps)-2].ID, snaps[len(snaps)-1].ID
	// An index that knows the three runs but neither orphan (as one
	// copied back from before the import would): the second orphan's prev
	// is the first.
	runs := f.runs()
	if err := os.WriteFile(f.p.Index(f.aid()), before, 0o600); err != nil {
		t.Fatal(err)
	}
	w := index.NewWriter(f.p.Index(f.aid()))
	for _, run := range runs[len(runs)-2:] {
		if rseq, err := w.StartRun(run.RID, run.Start); err != nil || rseq != run.Rseq {
			t.Fatalf("rseq %d: %v", rseq, err)
		}
	}
	if h, _ := f.manifestOf(snaps[len(snaps)-1]); h.Prev != first {
		t.Fatalf("the second orphan's prev is %s, not %s", h.Prev, first)
	}
	f.rs.Fault(resticFault("dump", 1))
	r := f.copy()
	if r.OK() || len(r.Alarms) != 0 || len(f.alarms()) != 0 || !strings.Contains(strings.Join(r.Failures, "\n"), first) {
		t.Fatalf("the run that could not read the first orphan: %+v, alarms %+v", r, f.alarms())
	}
	r = f.ok()
	if len(r.Alarms) != 0 || len(f.alarms()) != 0 || f.unacknowledged() {
		t.Fatalf("the run that read them: %+v, alarms %+v", r, f.alarms())
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed || c.Snap != f.snapshotRow(first).N {
		t.Errorf("one %+v", c)
	}
	if c := f.content("two\n"); c.State != index.ContentConfirmed || c.Snap != f.snapshotRow(second).N {
		t.Errorf("two %+v", c)
	}
}

// An own run's snapshot that stays unreadable stops the copy run after
// run, but not silently and not for good: the third stop in a row raises
// one integrity alarm naming it (or the listing failure's alarm names
// it), a fourth stop raises nothing new, and acknowledging that alarm
// lets the copy go on without it: its messages are archived again, the
// snapshot is never imported, and nothing stays frozen.
func TestReconcileUnreadOwnOrphanAlarmsAndItsAcknowledgementResumesTheCopy(t *testing.T) {
	for _, how := range []string{"dump", "listing"} {
		t.Run(how, func(t *testing.T) {
			f := newCheckedFix(t)
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n"})
			f.ok()
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			f.env.hooks.afterBackup = func() { panic(killed{}) }
			f.copyKilled()
			f.env.hooks.afterBackup = nil
			snaps := f.snapshots()
			orphan := snaps[len(snaps)-1].ID
			if how == "dump" {
				f.rs.Fault(resticFault("dump", 4))
			} else {
				f.rs.MakeUnreadable(f.repo(), orphan)
			}
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
			backups := f.rs.CallsTo(f.repo(), "backup")
			var alarm string
			for i := 1; i <= 4; i++ {
				r := f.copy()
				if r.OK() || r.NewContents != 0 || f.rs.CallsTo(f.repo(), "backup") != backups ||
					!strings.Contains(strings.Join(r.Failures, "\n"), orphan) {
					t.Fatalf("stop %d: %+v", i, r)
				}
				if m := meta(t, f.p, f.aid()); m.UnreadStops != int64(i) {
					t.Errorf("stop %d: unread stops %d", i, m.UnreadStops)
				}
				want := 0
				if i == 3 {
					want = 1
				}
				if len(r.Alarms) != want || (i < 3 && len(f.alarms()) != 0) {
					t.Fatalf("stop %d: alarms %v, %+v", i, r.Alarms, f.alarms())
				}
				if i == 3 {
					alarm = r.Alarms[0]
				}
			}
			al := f.alarms()
			if len(al) != 1 || al[0].ID != alarm || al[0].Kind != index.AlarmIntegrity || !contains(snapStrings(al[0].Snapshots), orphan) || !f.unacknowledged() {
				t.Fatalf("alarms %+v", al)
			}
			ack, err := Acknowledge(f.p, f.aid(), alarm, "admin", f.clock)
			if err != nil {
				t.Fatal(err)
			}
			if !contains(ack.Snapshots, orphan) {
				t.Errorf("the acknowledgement %+v", ack)
			}
			r := f.ok()
			if len(r.Alarms) != 0 || r.NewContents != 2 || f.unacknowledged() || meta(t, f.p, f.aid()).UnreadStops != 0 {
				t.Fatalf("after the acknowledgement: %+v, alarms %+v", r, f.alarms())
			}
			for _, body := range []string{"one\n", "two\n"} {
				if c := f.content(body); c.State != index.ContentConfirmed {
					t.Errorf("%q %+v", body, c)
				}
			}
			sid, _ := index.ParseSnapID(orphan)
			f.read(func(rt *index.ReadTx) error {
				if _, ok, _ := rt.Snapshot(sid); ok {
					t.Error("the acknowledged orphan was imported")
				}
				return nil
			})
			if how == "listing" {
				f.rs.MakeReadable(f.repo(), orphan)
			}
			if r := f.ok(); len(r.Alarms) != 0 || len(f.alarms()) != 1 || f.unacknowledged() {
				t.Fatalf("the run after: %+v, alarms %+v", r, f.alarms())
			}
		})
	}
}

// Only an import that does not fit the index (a conflict, a manifest of
// the wrong form) makes an own run's snapshot index-behind. Any other
// error recording it (a local write that failed) stops the run with no
// alarm, nothing copied, and the next run imports it.
func TestReconcileImportErrorThatIsNoConflictStopsTheRun(t *testing.T) {
	for _, conflicting := range []bool{false, true} {
		t.Run(fmt.Sprintf("conflict=%v", conflicting), func(t *testing.T) {
			f := newCheckedFix(t)
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n"})
			f.ok()
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			f.env.hooks.afterBackup = func() { panic(killed{}) }
			f.copyKilled()
			f.env.hooks.afterBackup = nil
			snaps := f.snapshots()
			orphan := snaps[len(snaps)-1].ID
			f.env.hooks.importCommit = func(index.Batch) (uint32, error) {
				if conflicting {
					return 0, fmt.Errorf("%w: content is archived and confirmed already", index.ErrConflict)
				}
				return 0, fmt.Errorf("manifest x: %w", errors.New("input/output error"))
			}
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
			backups := f.rs.CallsTo(f.repo(), "backup")
			r := f.copy()
			f.env.hooks.importCommit = nil
			if conflicting {
				al := f.alarmsOf(index.AlarmIndexBehind)
				if len(al) != 1 || !reflect.DeepEqual(snapStrings(al[0].Snapshots), []string{orphan}) {
					t.Fatalf("a conflicting import: %+v, alarms %+v", r, f.alarms())
				}
				return
			}
			if r.OK() || len(r.Alarms) != 0 || len(f.alarms()) != 0 || r.NewContents != 0 || f.rs.CallsTo(f.repo(), "backup") != backups ||
				!strings.Contains(strings.Join(r.Failures, "\n"), "input/output error") {
				t.Fatalf("the run whose import failed: %+v, alarms %+v", r, f.alarms())
			}
			r = f.ok()
			if len(r.Alarms) != 0 || len(f.alarms()) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "now recorded from its manifest") {
				t.Fatalf("the run after: %+v", r)
			}
			if c := f.content("one\n"); c.State != index.ContentConfirmed || c.Snap != f.snapshotRow(orphan).N {
				t.Errorf("the orphan's content %+v", c)
			}
		})
	}
}

// copyStoppedAt runs the copy with the recovery stopped, as a kill would
// stop it, after its k-th durable write; it reports whether the run got
// that far.
func (f *copyFix) copyStoppedAt(k int) (stopped bool) {
	f.t.Helper()
	n := 0
	f.env.hooks.recoveryWrite = func() {
		if n++; n == k {
			panic(killed{})
		}
	}
	defer func() {
		f.env.hooks.recoveryWrite = nil
		if v := recover(); v != nil {
			if _, ok := v.(killed); !ok {
				panic(v)
			}
			stopped = true
		}
	}()
	f.copy()
	return false
}

// The recovery of a lost snapshot is restartable: a kill after any of
// its writes leaves it for the next run, which completes it. The
// snapshot ends ok, the damaged content lost with its integrity alarm,
// and the ledger records the recovery. Both for a snapshot that was
// confirmed and one still pending when it was lost.
func TestReconcileRecoveryIsRestartableAfterEveryWrite(t *testing.T) {
	for _, pending := range []bool{false, true} {
		for k := 1; ; k++ {
			stopped := false
			t.Run(fmt.Sprintf("pending=%v/kill=%d", pending, k), func(t *testing.T) {
				f := newCheckedFix(t)
				intact := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "intact\n"})
				damaged := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "damaged\n"})
				if pending {
					// The first batch's read-back fails at its run and at
					// the next run's reconcile: it is still pending when
					// it is lost.
					f.rs.Fault(resticFault("dump", 2))
				}
				f.ok()
				f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "second batch\n"})
				f.ok()
				f.removeArchived(alice, "INBOX", intact, damaged)
				first := f.snapshots()[0].ID
				saved, err := os.ReadFile(filepath.Join(f.repo(), "snapshots", first))
				if err != nil {
					t.Fatal(err)
				}
				f.rs.DropSnapshot(f.repo(), first)
				if r := f.copy(); r.OK() {
					t.Fatalf("the rollback run %+v", r)
				}
				if err := os.WriteFile(filepath.Join(f.repo(), "snapshots", first), saved, 0o600); err != nil {
					t.Fatal(err)
				}
				f.rs.ReplaceFile(f.repo(), first, f.staged("damaged\n"), []byte("damaged at the destination\n"))
				stopped = f.copyStoppedAt(k)
				f.ok()
				f.ok()
				n := f.snapshotRow(first)
				if n.State != index.SnapOK {
					t.Errorf("snapshot %+v", n)
				}
				if c := f.content("intact\n"); c.State != index.ContentConfirmed || c.Snap != n.N {
					t.Errorf("intact %+v", c)
				}
				if c := f.content("damaged\n"); c.State == index.ContentConfirmed {
					t.Errorf("damaged %+v", c)
				}
				named := 0
				for _, a := range f.alarmsOf(index.AlarmIntegrity) {
					d := detailOf(t, a)
					if contains(append(strs(d["mismatch"]), strs(d["missing"])...), shaOf("damaged\n")) {
						named++
					}
				}
				if named != 1 {
					t.Errorf("%d integrity alarms name the damaged content: %+v", named, f.alarms())
				}
				led, err := ReadLedger(f.p)
				if err != nil {
					t.Fatal(err)
				}
				found := false
				for _, e := range led {
					if e.Event == EventLostRecovered && e.Detail["snapshot"] == first {
						found = true
					}
				}
				if !found {
					t.Errorf("no ledger line for the recovery: %+v", led)
				}
			})
			if !stopped {
				break
			}
		}
	}
}

// The repository-rollback alarm's size does not grow with the messages
// it concerns: it keeps a count per mailbox and a bounded sample of
// them, and the whole list is written to a file beside the index that
// the alarm names.
func TestReconcileRollbackAlarmIsBounded(t *testing.T) {
	saved := rollbackSample
	rollbackSample = 2
	defer func() { rollbackSample = saved }()
	f := newCheckedFix(t)
	var removed []string
	for i := 0; i < 5; i++ {
		removed = append(removed, f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("removed %d\n", i)}))
	}
	f.ok()
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "second batch\n"})
	f.ok()
	f.removeArchived(alice, "INBOX", removed...)
	first := f.snapshots()[0].ID
	f.rs.DropSnapshot(f.repo(), first)
	if r := f.copy(); r.OK() || len(r.Alarms) != 1 {
		t.Fatalf("the rollback run %+v", r)
	}
	al := f.alarmsOf(index.AlarmRollback)
	if len(al) != 1 {
		t.Fatalf("alarms %+v", f.alarms())
	}
	d := detailOf(t, al[0])
	sample, _ := d["removed"].(map[string]any)
	msgs, _ := sample["alice"].([]any)
	counts, _ := d["removed_counts"].(map[string]any)
	if len(msgs) != 2 || counts["alice"] != float64(5) || !strings.Contains(d["detail"].(string), "5 messages that Relical removed") {
		t.Fatalf("detail %v", d)
	}
	path, _ := d["removed_list"].(string)
	if filepath.Dir(path) != f.p.Dir(f.aid()) {
		t.Fatalf("the list %q is not beside the index", path)
	}
	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	var got []string
	for _, line := range strings.Split(strings.TrimSpace(string(b)), "\n") {
		var e struct {
			Mailbox string `json:"mailbox"`
			GUID    string `json:"message_guid"`
		}
		if err := json.Unmarshal([]byte(line), &e); err != nil || e.Mailbox != "alice" {
			t.Fatalf("line %q: %v", line, err)
		}
		got = append(got, e.GUID)
	}
	if !reflect.DeepEqual(sortedOf(got...), sortedOf(removed...)) {
		t.Errorf("the list names %v, want %v", got, removed)
	}
}

// A very large set of removed messages leaves the alarm's detail small
// and the full list on disk.
func TestRemovedListStaysBounded(t *testing.T) {
	dir := t.TempDir()
	l := &removedList{dir: dir, now: time.Date(2026, 11, 6, 3, 0, 0, 0, time.UTC)}
	const n = 200000
	for i := 0; i < n; i++ {
		m := removedMessage{Folder: "INBOX", GUID: fmt.Sprintf("%032x", i), UID: uint32(i + 1), Received: "2026-01-01T00:00:00Z", Content: strings.Repeat("a", 64)}
		if err := l.add(fmt.Sprintf("user%d", i%7), m); err != nil {
			t.Fatal(err)
		}
	}
	fields, err := l.finish()
	if err != nil {
		t.Fatal(err)
	}
	b, err := json.Marshal(fields)
	if err != nil {
		t.Fatal(err)
	}
	if len(b) > 256<<10 {
		t.Errorf("the alarm's fields are %d bytes", len(b))
	}
	data, err := os.ReadFile(fields["removed_list"].(string))
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Count(string(data), "\n"); got != n {
		t.Errorf("the list has %d lines", got)
	}
}
