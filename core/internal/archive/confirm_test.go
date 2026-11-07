package archive

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// newCheckedFix is the copy fixture with the real confirmation and
// reconcile (plan 5.2 and 5.6) in place of the stand-ins.
func newCheckedFix(t *testing.T) *copyFix {
	t.Helper()
	f := newCopyFix(t)
	f.env.Reconciler = RepositoryReconciler{}
	f.env.Confirmer = ReadBackConfirmer{}
	return f
}

func (f *copyFix) alarms() []index.Alarm {
	f.t.Helper()
	var out []index.Alarm
	f.read(func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error { out = append(out, a); return nil })
	})
	return out
}

func (f *copyFix) unacknowledged() bool {
	f.t.Helper()
	var u bool
	f.read(func(r *index.ReadTx) error {
		var err error
		u, err = r.Unacknowledged()
		return err
	})
	return u
}

func (f *copyFix) content(body string) index.Content {
	f.t.Helper()
	sha, err := index.ParseSHA(shaOf(body))
	if err != nil {
		f.t.Fatal(err)
	}
	var c index.Content
	f.read(func(r *index.ReadTx) error {
		var ok bool
		var err error
		c, ok, err = r.Content(sha)
		if err == nil && !ok {
			f.t.Fatalf("no content for %q", body)
		}
		return err
	})
	return c
}

func (f *copyFix) snapshotRow(id string) index.Snapshot {
	f.t.Helper()
	sid, err := index.ParseSnapID(id)
	if err != nil {
		f.t.Fatal(err)
	}
	var s index.Snapshot
	f.read(func(r *index.ReadTx) error {
		var ok bool
		var err error
		s, ok, err = r.Snapshot(sid)
		if err == nil && !ok {
			f.t.Fatalf("snapshot %s is not in the index", id)
		}
		return err
	})
	return s
}

func (f *copyFix) pendingCount() int {
	f.t.Helper()
	n := 0
	f.read(func(r *index.ReadTx) error {
		return r.ForEachPending(func(index.Pending) error { n++; return nil })
	})
	return n
}

// detailOf decodes an alarm's detail.
func detailOf(t *testing.T, a index.Alarm) map[string]any {
	t.Helper()
	var d map[string]any
	if err := json.Unmarshal(a.Detail, &d); err != nil {
		t.Fatal(err)
	}
	return d
}

func strs(v any) []string {
	l, _ := v.([]any)
	var out []string
	for _, x := range l {
		s, _ := x.(string)
		out = append(out, s)
	}
	sort.Strings(out)
	return out
}

// staged is the path of a content in the stage.
func (f *copyFix) staged(body string) string {
	sha := shaOf(body)
	return filepath.Join(f.stage(), "c", sha[:2], sha)
}

// Every content of a batch is read back from the repository through a
// fresh cache and confirmed by its own bytes, in the same run; the
// read-back's cache is gone when the run ends.
func TestConfirmReadsEveryContentBack(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	r := f.ok()
	if r.Confirmed != 2 || len(r.Alarms) != 0 {
		t.Fatalf("result %+v", r)
	}
	for _, c := range f.contents() {
		if c.State != index.ContentConfirmed || c.ConfirmedAt != f.clock.Unix() {
			t.Errorf("content %+v", c)
		}
	}
	s := f.snapshotRow(f.snapshots()[0].ID)
	if s.ConfirmedAt == 0 || f.pendingCount() != 0 {
		t.Errorf("snapshot %+v, %d pending", s, f.pendingCount())
	}
	var dumps []resticmodel.Call
	for _, c := range f.rs.Calls() {
		if testutil.ResticCommand(c.Argv) == "dump" {
			dumps = append(dumps, c)
		}
	}
	if len(dumps) != 1 {
		t.Fatalf("%d dumps", len(dumps))
	}
	// The read-back opened a cache of its own (its lock file stays
	// beside them) and removed it when the run ended.
	if _, err := os.Stat(filepath.Join(f.tmp, "fresh-cache-"+f.aid()+".lock")); err != nil {
		t.Errorf("no read-back cache was made: %v", err)
	}
	left, _ := filepath.Glob(filepath.Join(f.tmp, "fresh-cache-"+f.aid()+"-*"))
	if len(left) != 0 {
		t.Errorf("the read-back's cache was left: %v", left)
	}
}

// Exit 3 with a summary and one file restic could not read: that content
// is bad (partial) with no alarm, its folder dirty, and the next run
// stages it again and confirms it.
func TestConfirmExit3UnreadableFileIsStagedAgainWithoutAlarm(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Fatal("this test makes a file unreadable, which root reads all the same: run it as another user")
	}
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	var mode os.FileMode
	f.env.hooks.beforeBackup = func(string) {
		st, err := os.Stat(f.staged("three\n"))
		if err != nil {
			t.Fatal(err)
		}
		mode = st.Mode().Perm()
		os.Chmod(f.staged("three\n"), 0)
	}
	f.env.hooks.afterBackup = func() { os.Chmod(f.staged("three\n"), mode) }
	r := f.ok()
	if len(r.Alarms) != 0 || r.Confirmed != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "restic could not read") {
		t.Fatalf("result %+v", r)
	}
	if c := f.content("three\n"); c.State != index.ContentBad || c.BadWhy != index.BadPartial {
		t.Errorf("the unreadable content %+v", c)
	}
	if c := f.content("two\n"); c.State != index.ContentConfirmed {
		t.Errorf("the readable content %+v", c)
	}
	if !f.folder(alice, "INBOX").Dirty || len(f.alarms()) != 0 {
		t.Fatalf("dirty %v, alarms %v", f.folder(alice, "INBOX").Dirty, f.alarms())
	}
	f.env.hooks.beforeBackup, f.env.hooks.afterBackup = nil, nil
	r = f.ok()
	if r.NewContents != 1 || r.Confirmed != 1 || len(r.Alarms) != 0 {
		t.Errorf("the next run %+v", r)
	}
	if c := f.content("three\n"); c.State != index.ContentConfirmed {
		t.Errorf("after the next run %+v", c)
	}
	if len(f.alarms()) != 0 || f.folder(alice, "INBOX").Dirty {
		t.Errorf("alarms %v", f.alarms())
	}
}

// A member absent from the read-back that restic did not name raises an
// integrity alarm, also in an exit-3 batch whose other absent member
// restic did name (that one stays without alarm).
func TestConfirmAbsentMemberWithoutAnErrorRaisesIntegrity(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Fatal("this test makes a file unreadable, which root reads all the same: run it as another user")
	}
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "unreadable\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "vanished\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "fine\n"})
	var mode os.FileMode
	f.env.hooks.beforeBackup = func(string) {
		st, _ := os.Stat(f.staged("unreadable\n"))
		mode = st.Mode().Perm()
		os.Chmod(f.staged("unreadable\n"), 0)
		// Gone from the stage without restic knowing: restic backs up
		// the stage without it and names no error for it.
		os.Remove(f.staged("vanished\n"))
	}
	f.env.hooks.afterBackup = func() { os.Chmod(f.staged("unreadable\n"), mode) }
	r := f.ok()
	if len(r.Alarms) != 1 || r.Confirmed != 1 {
		t.Fatalf("result %+v", r)
	}
	al := f.alarms()
	if len(al) != 1 || al[0].Kind != index.AlarmIntegrity || al[0].ID != r.Alarms[0] {
		t.Fatalf("alarms %+v", al)
	}
	d := detailOf(t, al[0])
	if !reflect.DeepEqual(strs(d["missing"]), []string{shaOf("vanished\n")}) || len(strs(d["mismatch"])) != 0 ||
		d["detail"] != "1 content failed read-back (snapshot "+f.snapshots()[1].ID+")" {
		t.Errorf("detail %v", d)
	}
	if c := f.content("vanished\n"); c.State != index.ContentBad || c.BadWhy != index.BadMismatch {
		t.Errorf("vanished %+v", c)
	}
	if c := f.content("unreadable\n"); c.State != index.ContentBad || c.BadWhy != index.BadPartial {
		t.Errorf("unreadable %+v", c)
	}
	if !f.unacknowledged() {
		t.Error("the integrity alarm does not freeze removal")
	}
	f.env.hooks.beforeBackup, f.env.hooks.afterBackup = nil, nil
	if r := f.ok(); r.NewContents != 2 || r.Confirmed != 2 || len(r.Alarms) != 0 {
		t.Errorf("the next run %+v", r)
	}
}

// A member whose bytes changed at the destination (restic reads it
// without an error) makes only that content bad, with an integrity alarm;
// the batch's other content is confirmed, and the next run stages the bad
// one again.
func TestConfirmCorruptedMemberMarksOnlyThatContentBad(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "good\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "damaged\n"})
	f.env.hooks.afterBackup = func() {
		snaps := f.snapshots()
		s := snaps[len(snaps)-1]
		f.rs.ReplaceFile(f.repo(), s.ID, f.staged("damaged\n"), []byte("damaged at the destination\n"))
	}
	r := f.ok()
	if len(r.Alarms) != 1 || r.Confirmed != 1 {
		t.Fatalf("result %+v", r)
	}
	if c := f.content("damaged\n"); c.State != index.ContentBad || c.BadWhy != index.BadMismatch {
		t.Errorf("damaged %+v", c)
	}
	if c := f.content("good\n"); c.State != index.ContentConfirmed {
		t.Errorf("good %+v", c)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("an earlier content %+v", c)
	}
	d := detailOf(t, f.alarms()[0])
	if !reflect.DeepEqual(strs(d["mismatch"]), []string{shaOf("damaged\n")}) || len(strs(d["missing"])) != 0 {
		t.Errorf("detail %v", d)
	}
	f.env.hooks.afterBackup = nil
	if r := f.ok(); r.NewContents != 1 || r.Confirmed != 1 {
		t.Errorf("the next run %+v", r)
	}
	if c := f.content("damaged\n"); c.State != index.ContentConfirmed {
		t.Errorf("after the next run %+v", c)
	}
}

// A read-back that fails as a whole changes no content; it is repeated by
// each next run's reconcile, the third failure in a row raises one
// integrity alarm, and a read-back that works confirms the batch.
func TestConfirmThreeDumpFailuresRaiseIntegrity(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.rs.Fault(resticmodel.Fault{Command: "dump", Times: 4, Exit: 1, Stderr: "Fatal: unable to open repository: connection lost"})
	for i := 1; i <= 4; i++ {
		r := f.ok()
		s := f.snapshotRow(f.snapshots()[0].ID)
		if int(s.DumpFailures) != i || s.ConfirmedAt != 0 || f.content("one\n").State != index.ContentPending || f.pendingCount() != 1 {
			t.Fatalf("run %d: snapshot %+v, content %+v", i, s, f.content("one\n"))
		}
		wantAlarms := 0
		if i == dumpFailureAlarmAt {
			wantAlarms = 1
		}
		if len(r.Alarms) != wantAlarms || !strings.Contains(strings.Join(r.Warnings, "\n"), "could not be read back") {
			t.Fatalf("run %d: %+v", i, r)
		}
	}
	al := f.alarms()
	if len(al) != 1 || al[0].Kind != index.AlarmIntegrity || !strings.Contains(detailOf(t, al[0])["detail"].(string), f.snapshots()[0].ID) {
		t.Fatalf("alarms %+v", al)
	}
	r := f.ok()
	if r.Confirmed != 1 || f.content("one\n").State != index.ContentConfirmed || f.pendingCount() != 0 {
		t.Errorf("the read-back that worked: %+v", r)
	}
	if s := f.snapshotRow(f.snapshots()[0].ID); s.DumpFailures != 0 || s.ConfirmedAt == 0 {
		t.Errorf("snapshot %+v", s)
	}
}

// The manifest read back must be the one written: a changed manifest
// raises an integrity alarm, while the contents are still judged by
// their own bytes.
func TestConfirmChangedManifestRaisesIntegrity(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.env.hooks.afterBackup = func() {
		s := f.snapshots()[0]
		f.rs.ReplaceFile(f.repo(), s.ID, filepath.Join(f.stage(), "manifest.jsonl"), []byte("{}\n"))
	}
	r := f.ok()
	if len(r.Alarms) != 1 || r.Confirmed != 1 || f.content("one\n").State != index.ContentConfirmed {
		t.Fatalf("result %+v", r)
	}
	if d := detailOf(t, f.alarms()[0]); d["manifest"] != "differs" {
		t.Errorf("detail %v", d)
	}
}
