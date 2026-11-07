package archive

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"syscall"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// The first run creates the archive and archives every message: one
// snapshot of the stage (paths: the stage alone), tagged as plan 3.2
// says, holding each distinct content once under its SHA-256, and a
// manifest whose lines the index then holds.
func TestCopyFirstRunArchivesEveryMessage(t *testing.T) {
	f := newCopyFix(t)
	b1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n", Flags: "S"})
	b2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n", New: true})
	b3 := f.dc.Deliver(alice, "INBOX.Sent", testutil.Mail{Body: "one\n", Flags: "FS"})
	r := f.ok()
	if !r.Created || r.Batches != 1 || r.Added != 3 || r.NewContents != 2 || r.NewBytes != 8 || r.BehindBytes != 0 {
		t.Fatalf("result %+v", r)
	}
	snaps := f.snapshots()
	if len(snaps) != 1 {
		t.Fatalf("%d snapshots", len(snaps))
	}
	s := snaps[0]
	if !reflect.DeepEqual(s.Paths, []string{f.stage()}) || s.Hostname != "host.example.test" {
		t.Errorf("paths %v host %s", s.Paths, s.Hostname)
	}
	for _, tag := range []string{"archive", "aid:" + f.aid(), "rid:" + r.RID + ".1", "kind:content"} {
		if !hasTag(s, tag) {
			t.Errorf("snapshot tags %v lack %s", s.Tags, tag)
		}
	}
	got := stagedContents(t, s)
	want := map[string]string{}
	for _, body := range []string{"one\n", "two\n"} {
		sha := shaOf(body)
		want[sha[:2]+"/"+sha] = sha
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("staged contents %v, want %v (each named by the SHA-256 of its bytes)", got, want)
	}
	h, lines := f.manifestOf(s)
	if h.Kind != "content" || h.Batch != 1 || h.RID != r.RID || h.Prev != "" || h.Binding != guidA || h.ServerID != "host.example.test" {
		t.Errorf("header %+v", h)
	}
	if k := kindsOf(lines); k["mailbox"] != 1 || k["folder"] != 2 || k["content"] != 2 || k["add"] != 3 {
		t.Errorf("manifest lines %v", k)
	}
	if got := f.live(alice, "INBOX"); !reflect.DeepEqual(got, sortedOf(b1, b2)) {
		t.Errorf("INBOX instances %v", got)
	}
	if got := f.live(alice, "INBOX.Sent"); !reflect.DeepEqual(got, []string{b3}) {
		t.Errorf("Sent instances %v", got)
	}
	for _, c := range f.contents() {
		if c.State != index.ContentPending {
			t.Errorf("content %s is %s before its confirmation", c.SHA, c.State)
		}
	}
	if len(f.conf.batches) != 1 || f.conf.batches[0].Contents != 2 || f.conf.batches[0].Snapshot.String() != s.ID {
		t.Errorf("confirmations %+v", f.conf.batches)
	}
	if got := stageFiles(f.stage()); len(got) != 0 {
		t.Errorf("the stage still holds %v", got)
	}
	m := meta(t, f.p, f.aid())
	if m.FirstPassComplete || m.BehindBytes != 0 || m.LastRseq != 1 || !m.LastRunOK {
		t.Errorf("meta %+v (nothing was read back, so the first pass is not complete)", m)
	}
	if !r.KeyCreated {
		t.Error("the run that made the archive's key did not report it")
	}
	sum, err := index.ReadSummary(f.p.Summary(f.aid()))
	if err != nil || sum.Messages != 3 || sum.Contents != 2 {
		t.Errorf("summary %+v %v", sum, err)
	}
	if f.rec.calls != 1 || f.rec.rids[0] != "" {
		t.Errorf("reconcile ran %d times, the first with run id %q (it comes before the run starts)", f.rec.calls, f.rec.rids[0])
	}
}

func sortedOf(s ...string) []string { sort.Strings(s); return s }

// An archive with no change: no fetch, no backup, and restic is asked only
// for the repository's config id and to unlock (finding P2: an unchanged
// archive's run costs two restic calls here plus reconcile's); doveadm
// twice per mailbox (its path and its folders). New mail in one folder
// adds one fetch, one path of that folder and one backup.
func TestCopyCallsOfAnUnchangedArchiveAndOfOneNewMessage(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.ok()
	before, dBefore := f.resticCalls(), len(f.dc.Calls())
	r := f.ok()
	after := f.resticCalls()
	diff := map[string]int{}
	for k, v := range after {
		if d := v - before[k]; d != 0 {
			diff[k] = d
		}
	}
	if !reflect.DeepEqual(diff, map[string]int{"cat config": 1, "unlock": 1}) {
		t.Errorf("an unchanged archive's run made restic calls %v", diff)
	}
	calls := f.dc.Calls()[dBefore:]
	var cmds []string
	for _, c := range calls {
		cmds = append(cmds, testutil.CommandOf(c))
	}
	if !reflect.DeepEqual(cmds, []string{"mailbox path", "mailbox status"}) {
		t.Errorf("an unchanged mailbox's doveadm calls %v", cmds)
	}
	if r.Batches != 0 || len(f.snapshots()) != 1 {
		t.Errorf("an unchanged archive wrote %d batches", r.Batches)
	}
	var runs []index.Run
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachRun(func(run index.Run) error { runs = append(runs, run); return nil })
	})
	if len(runs) != 2 || runs[1].Result != index.RunOK || len(runs[1].Snapshots) != 0 {
		t.Errorf("runs %+v", runs)
	}

	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "three\n"})
	before, dBefore = f.resticCalls(), len(f.dc.Calls())
	f.ok()
	after = f.resticCalls()
	diff = map[string]int{}
	for k, v := range after {
		if d := v - before[k]; d != 0 {
			diff[k] = d
		}
	}
	if !reflect.DeepEqual(diff, map[string]int{"cat config": 1, "unlock": 1, "backup": 1}) {
		t.Errorf("a run with one new message made restic calls %v", diff)
	}
	cmds = nil
	for _, c := range f.dc.Calls()[dBefore:] {
		cmds = append(cmds, testutil.CommandOf(c))
	}
	if !reflect.DeepEqual(cmds, []string{"mailbox path", "mailbox status", "fetch", "mailbox path"}) {
		t.Errorf("one new message's doveadm calls %v", cmds)
	}
}

// The status skip and its converses (9.1): a delete plus a delivery keeps
// the count but changes uidnext; a flag change changes highestmodseq.
// Each is fetched; a quiet folder is not.
func TestCopyStatusSkipAndItsConverses(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	w1 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work\n"})
	f.ok()

	f.dc.Delete(alice, "INBOX", m1)
	m3 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	n := f.dc.CallsTo("fetch")
	r := f.ok()
	if f.dc.CallsTo("fetch") != n+1 {
		t.Fatalf("a delete plus a delivery (same count, new uidnext) was not fetched once: %d", f.dc.CallsTo("fetch")-n)
	}
	if got := f.live(alice, "INBOX"); len(got) != 2 || !contains(got, m3) || contains(got, m1) {
		t.Errorf("INBOX after a delete and a delivery: %v", got)
	}
	_, lines := f.manifestOf(f.snapshots()[1])
	if k := kindsOf(lines); k["gone"] != 1 || k["add"] != 1 || k["content"] != 1 || k["folder"] != 0 {
		t.Errorf("lines %v", k)
	}
	if r.Gone != 1 || r.Added != 1 {
		t.Errorf("result %+v", r)
	}

	f.dc.SetFlags(alice, "INBOX.Work", w1, "F")
	n = f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n+1 {
		t.Fatalf("a flag change (new highestmodseq) was not fetched once")
	}
	s := f.snapshots()[2]
	h, lines := f.manifestOf(s)
	if h.Kind != "events" || !hasTag(s, "kind:events") || len(stagedContents(t, s)) != 0 {
		t.Errorf("a flag change wrote kind %s, contents %v", h.Kind, stagedContents(t, s))
	}
	if len(lines) != 1 {
		t.Fatalf("lines %+v", lines)
	}
	if fl, ok := lines[0].(*manifest.Flags); !ok || fl.Flags != "F" {
		t.Errorf("line %+v", lines[0])
	}
	var flags uint8
	fo := f.folder(alice, "INBOX.Work")
	f.read(func(rt *index.ReadTx) error {
		in, _, err := rt.Instance(fo.FGUID, 1)
		flags = in.Flags
		return err
	})
	if index.FlagString(flags) != "F" {
		t.Errorf("flags in the index %q", index.FlagString(flags))
	}
	n = f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n {
		t.Errorf("quiet folders were fetched")
	}
}

func contains(s []string, v string) bool {
	for _, x := range s {
		if x == v {
			return true
		}
	}
	return false
}

const fetchHeader = "uid\tguid\tflags\tsize.physical\tdate.received.unixtime\tstorageid\n"

// A fetch whose rows do not come in ascending UID fails its folder:
// nothing of it is recorded, the other folders are archived.
func TestCopyNonAscendingFetchFailsTheFolder(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.CreateFolder(alice, "INBOX.Work")
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	// INBOX is fetched first; the fault answers for Work.
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fetchHeader})
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fetchHeader + "2\tb\t\\Seen\t4\t1700000000\tb\n1\ta\t\\Seen\t4\t1700000000\ta\n"})
	r := f.copy()
	// The first fault answered INBOX with no rows although status said 1
	// message: skipped as vanished. The second answered Work out of order.
	if !r.OK() || len(r.Warnings) != 2 {
		t.Fatalf("result %+v", r)
	}
	if !strings.Contains(r.Warnings[0], "vanished") || !strings.Contains(r.Warnings[1], "after uid 2") {
		t.Errorf("warnings %q", r.Warnings)
	}
	if f.known(alice, "INBOX.Work") || f.known(alice, "INBOX") {
		t.Errorf("a folder whose listing failed was recorded")
	}
	r = f.ok()
	if len(f.live(alice, "INBOX")) != 1 || len(f.live(alice, "INBOX.Work")) != 1 {
		t.Errorf("the next run did not archive both folders: %+v", r)
	}
}

// A UID that holds another message than the index has under the same
// UIDVALIDITY raises uid-reused, once, and skips the folder.
func TestCopyUIDReuseRaisesAnAlarm(t *testing.T) {
	f := newCopyFix(t)
	b1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	before := f.live(alice, "INBOX")
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	reused := fetchHeader + "1\tother-guid\t\t4\t1700000000\tother-guid\n2\tnew-guid\t\t4\t1700000000\tnew-guid\n"
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 2, Stdout: reused})
	r := f.ok()
	if len(r.Alarms) != 1 {
		t.Fatalf("alarms %v", r.Alarms)
	}
	var alarms []index.Alarm
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachAlarm(func(a index.Alarm) error { alarms = append(alarms, a); return nil })
	})
	if len(alarms) != 1 || alarms[0].Kind != index.AlarmUIDReused || !strings.Contains(string(alarms[0].Detail), b1) {
		t.Fatalf("alarms %+v", alarms)
	}
	if got := f.live(alice, "INBOX"); !reflect.DeepEqual(got, before) || r.Batches != 0 {
		t.Errorf("the folder was recorded: %v, %d batches", got, r.Batches)
	}
	r = f.ok()
	if len(r.Alarms) != 0 {
		t.Errorf("the same reuse raised a second alarm %v", r.Alarms)
	}
}

// A fetch that exits 75 with Error lines (messages vanished) is repeated
// once; a second failure skips the folder with nothing recorded.
func TestCopyFetchOfVanishedMessagesIsRetriedOnce(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	vanished := "doveadm(" + alice + "): Error: fetch(guid) failed for box=INBOX uid=1: Message was expunged"
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Exit: 75, Stderr: vanished})
	r := f.ok()
	if f.dc.CallsTo("fetch") != 2 || len(f.live(alice, "INBOX")) != 1 {
		t.Fatalf("retry: %d fetches, %+v", f.dc.CallsTo("fetch"), r)
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 2, Exit: 75, Stderr: vanished})
	r = f.ok()
	if f.dc.CallsTo("fetch") != 4 || len(f.live(alice, "INBOX")) != 1 || r.Batches != 0 || len(r.Warnings) != 1 {
		t.Errorf("two failures: %d fetches, %v, %+v", f.dc.CallsTo("fetch"), f.live(alice, "INBOX"), r)
	}
}

// A folder that vanished on 2.4 (status counts messages, fetch exits 0
// with none) is skipped: its instances are not taken as gone.
func TestCopyVanishedFolderRecordsNoGones(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "three\n"})
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fetchHeader})
	r := f.ok()
	if len(f.live(alice, "INBOX.Work")) != 2 || r.Gone != 0 || r.Batches != 0 {
		t.Errorf("a vanished folder's listing changed the index: %v %+v", f.live(alice, "INBOX.Work"), r)
	}
	f.ok()
	if len(f.live(alice, "INBOX.Work")) != 3 {
		t.Errorf("the next run did not archive the folder")
	}
}

// The staged file is the inode that was hashed: Dovecot renames the file
// (a flag change) and a new file takes its old name after it was hashed,
// and the stage still links the hashed bytes.
func TestCopyLinksTheHashedDescriptor(t *testing.T) {
	f := newCopyFix(t)
	base := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "the original\n"})
	file := f.dc.Files(alice, "INBOX")[0]
	var st syscall.Stat_t
	if err := syscall.Stat(file.Path, &st); err != nil {
		t.Fatal(err)
	}
	f.env.hooks.afterHash = func(name string) {
		f.env.hooks.afterHash = nil
		if err := os.Rename(file.Path, file.Path+"S"); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(file.Path, []byte("an impostor!\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	var staged syscall.Stat_t
	f.env.hooks.beforeBackup = func(stage string) {
		sha := shaOf("the original\n")
		if err := syscall.Stat(filepath.Join(stage, "c", sha[:2], sha), &staged); err != nil {
			t.Fatal(err)
		}
	}
	f.ok()
	if staged.Ino != st.Ino {
		t.Errorf("the stage links inode %d, the hashed file was %d", staged.Ino, st.Ino)
	}
	got := stagedContents(t, f.snapshots()[0])
	sha := shaOf("the original\n")
	if len(got) != 1 || got[sha[:2]+"/"+sha] != sha {
		t.Errorf("staged %v", got)
	}
	_ = base
}

// A file that vanished between the scan and its open is left out, and
// its folder is listed again by the next run.
func TestCopyLeavesOutAVanishedFile(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	b2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.env.hooks.afterHash = func(string) {
		f.env.hooks.afterHash = nil
		for _, fl := range f.dc.Files(alice, "INBOX") {
			if fl.Base == b2 {
				os.Remove(fl.Path)
			}
		}
	}
	r := f.ok()
	if len(f.live(alice, "INBOX")) != 1 || !f.folder(alice, "INBOX").Dirty {
		t.Errorf("INBOX: %v dirty %v", f.live(alice, "INBOX"), f.folder(alice, "INBOX").Dirty)
	}
	if !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("warnings %q", r.Warnings)
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Errorf("a run that left a message out completed the first pass")
	}
	n := f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n+1 || f.folder(alice, "INBOX").Dirty {
		t.Errorf("a dirty folder was not listed again, or stayed dirty")
	}
}

// A message expunged after it was hashed and before its descriptor was
// linked into the stage (the inode has no name left, so linkat answers
// ENOENT) is left out like any message that changed during the run: the
// run goes on, the folder is listed again by the next run.
func TestCopyLeavesOutAMessageRemovedBeforeItsLink(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "kept\n"})
	gone := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "expunged\n"})
	f.env.hooks.afterHash = func(name string) {
		if !strings.HasPrefix(name, gone) {
			return
		}
		f.env.hooks.afterHash = nil
		for _, fl := range f.dc.Files(alice, "INBOX") {
			if fl.Base == gone {
				if err := os.Remove(fl.Path); err != nil {
					t.Fatal(err)
				}
			}
		}
	}
	r := f.ok()
	if len(f.live(alice, "INBOX")) != 1 || !f.folder(alice, "INBOX").Dirty {
		t.Errorf("INBOX: %v dirty %v", f.live(alice, "INBOX"), f.folder(alice, "INBOX").Dirty)
	}
	if !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("warnings %q", r.Warnings)
	}
}

// A file whose size differs from its ,S= value is left out.
func TestCopySizeInTheNameMustAgree(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "four\n", Base: "1700000000.M1P1.fake.example.test,S=999"})
	r := f.ok()
	if len(f.live(alice, "INBOX")) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("a ,S= mismatch was archived: %v %q", f.live(alice, "INBOX"), r.Warnings)
	}
	// Dovecot takes size.physical from ,S=, so the listing above already
	// disagreed with the file. Here the listing agrees with the file and
	// only the name does not.
	g := newCopyFix(t)
	base := "1700000000.M2P1.fake.example.test,S=999"
	g.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "four\n", Base: base})
	g.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fetchHeader + "1\t" + base + "\t\t5\t1700000000\t" + base + "\n"})
	r = g.ok()
	if len(g.live(alice, "INBOX")) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("a file whose ,S= disagrees with its size was archived: %v %q", g.live(alice, "INBOX"), r.Warnings)
	}
}

// A stage on another file system than the Maildir fails the mailbox:
// no copy is made instead of the link.
func TestCopyCrossDeviceFailsTheMailbox(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	linkat = func(int, string, int, string, int) error { return unix.EXDEV }
	defer func() { linkat = unix.Linkat }()
	r := f.copy()
	if r.OK() || !strings.Contains(strings.Join(r.Failures, "\n"), "another file system") {
		t.Fatalf("result %+v", r)
	}
	if len(f.contents()) != 0 || len(f.live(alice, "INBOX")) != 0 {
		t.Errorf("a mailbox whose link failed recorded contents")
	}
	if got := stageFiles(f.stage()); len(got) != 0 {
		t.Errorf("stage %v", got)
	}
}

// A content the archive holds already is recorded against the new
// instance without being staged again, but the moved file is hashed
// again: a move whose bytes differ gives a new content.
func TestCopyContentAlreadyArchivedIsNotStaged(t *testing.T) {
	f := newCopyFix(t)
	b := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "same\n"})
	f.ok()
	f.dc.CreateFolder(alice, "INBOX.Work")
	f.dc.Copy(alice, "INBOX", "INBOX.Work", b)
	var stage []string
	f.env.hooks.beforeBackup = func(dir string) { stage = stageFiles(dir) }
	r := f.ok()
	if !reflect.DeepEqual(stage, []string{manifest.ManifestName}) || r.NewContents != 0 || r.Added != 1 {
		t.Errorf("a copy staged %v: %+v", stage, r)
	}
	if len(f.contents()) != 1 {
		t.Errorf("contents %d", len(f.contents()))
	}
	// A move into Sent whose bytes changed (same size) is hashed again.
	f.dc.Move(alice, "INBOX", "INBOX.Sent", b)
	fl := f.dc.Files(alice, "INBOX.Sent")[0]
	os.Chmod(fl.Path, 0o600)
	if err := os.WriteFile(fl.Path, []byte("diff\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	r = f.ok()
	if r.NewContents != 1 || len(f.contents()) != 2 {
		t.Errorf("a moved message was not hashed again: %+v", r)
	}
}

// Dovecot keeps a message's GUID when it copies or moves it, but gives
// the new file another name (C18, observed on Dovecot 2.3). The copy finds
// the file by its storage id: a message moved after it was archived is
// recorded in its new folder, and one moved before its first run is
// archived with its bytes, both without a warning.
func TestCopyFindsAMovedMessageByItsStorageID(t *testing.T) {
	f := newCopyFix(t)
	a := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "archived, then moved\n"})
	f.ok()
	moved := f.dc.Move(alice, "INBOX", "INBOX.Work", a)
	b := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "moved before its first run\n"})
	early := f.dc.Move(alice, "INBOX", "INBOX.Sent", b)
	if moved == a || early == b {
		t.Fatal("the fake kept the file names; the test needs Dovecot's renaming copy")
	}
	r := f.ok()
	if len(r.Warnings) != 0 || r.Added != 2 || r.NewContents != 1 || r.Gone != 1 {
		t.Fatalf("result %+v", r)
	}
	if got := f.live(alice, "INBOX.Work"); !reflect.DeepEqual(got, []string{a}) {
		t.Errorf("Work holds %v, want message %s", got, a)
	}
	if got := f.live(alice, "INBOX.Sent"); !reflect.DeepEqual(got, []string{b}) {
		t.Errorf("Sent holds %v, want message %s", got, b)
	}
	if f.folder(alice, "INBOX.Work").Dirty || f.folder(alice, "INBOX.Sent").Dirty {
		t.Error("a folder of a moved message stays dirty")
	}
	if c := f.content("moved before its first run\n"); c.Size != uint64(len("moved before its first run\n")) {
		t.Errorf("content %+v", c)
	}
	sha := shaOf("moved before its first run\n")
	snaps := f.snapshots()
	if got := stagedContents(t, snaps[len(snaps)-1]); !reflect.DeepEqual(got, map[string]string{sha[:2] + "/" + sha: sha}) {
		t.Errorf("the run staged %v", got)
	}
	if r := f.ok(); r.Added != 0 || r.NewContents != 0 || len(r.Warnings) != 0 {
		t.Errorf("the next run %+v", r)
	}
}

// A live instance of a bad content is staged again although its folder
// is otherwise unchanged (5.1 step 6 repair; the confirmation marked the
// folder dirty).
func TestCopyRepairReStagesABadContent(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	b := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "bad later\n"})
	f.ok()
	sha, _ := index.ParseSHA(shaOf("bad later\n"))
	if _, err := index.NewWriter(f.p.Index(f.aid())).MarkBad([]index.SHA{sha}, index.BadMismatch, nil); err != nil {
		t.Fatal(err)
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Fatal("marking the content bad left its folder clean")
	}
	r := f.ok()
	s := f.snapshots()[1]
	_, lines := f.manifestOf(s)
	if k := kindsOf(lines); k["content"] != 1 || k["add"] != 0 || len(k) != 1 {
		t.Errorf("the repair wrote %v", k)
	}
	if got := stagedContents(t, s); got[sha.String()[:2]+"/"+sha.String()] != sha.String() {
		t.Errorf("the repair staged %v", got)
	}
	c := f.contents()
	if len(c) != 1 || c[0].State != index.ContentConfirmed || c[0].Snap != 2 || r.NewContents != 1 {
		t.Errorf("content %+v, result %+v", c, r)
	}
	if got := f.live(alice, "INBOX"); !reflect.DeepEqual(got, []string{b}) {
		t.Errorf("instances %v", got)
	}
}

// Exit 3 with a summary: the snapshot is recorded, with the stage paths
// restic could not read kept with the batch for its confirmation.
func TestCopyExit3KeepsTheUnreadablePaths(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.ok() // creates the archive, so the stage path is known
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	sha := shaOf("three\n")
	item := filepath.Join(f.stage(), "c", sha[:2], sha)
	msg := fmt.Sprintf(`{"message_type":"error","error":{"message":"open %s: permission denied"},"during":"archival","item":%q}`, item, item)
	f.rs.Fault(resticmodel.Fault{Command: "backup", Times: 1, Run: true, Exit: 3, Stderr: msg})
	r := f.ok()
	if r.Batches != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "could not read 1 file") {
		t.Fatalf("result %+v", r)
	}
	b := f.conf.batches[1]
	if !reflect.DeepEqual(b.ErrorPaths, []string{"c/" + sha[:2] + "/" + sha}) {
		t.Errorf("error paths %v", b.ErrorPaths)
	}
	var p index.Pending
	f.read(func(rt *index.ReadTx) error {
		var err error
		p, _, err = rt.Pending(b.Snapshot)
		return err
	})
	if !reflect.DeepEqual(p.ErrorPaths, b.ErrorPaths) || p.Contents != 1 {
		t.Errorf("pend %+v", p)
	}
}

// A backup restic did not complete, and a dry run's summary, record
// nothing: no snapshot, content or instance, no listing state; the stage
// is emptied and the run fails. The run's start was committed before the
// backup.
func TestCopyRecordsNothingBeforeResticReturns(t *testing.T) {
	dryRun := `{"message_type":"summary","dry_run":true,"files_new":1,"snapshot_id":"` + strings.Repeat("ab", 32) + `"}` + "\n"
	for _, fault := range []resticmodel.Fault{
		{Command: "backup", Times: 1, Exit: 1, Stderr: "Fatal: unable to save snapshot: connection lost"},
		{Command: "backup", Times: 1, Stdout: dryRun},
	} {
		f := newCopyFix(t)
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
		f.rs.Fault(fault)
		f.env.hooks.beforeBackup = func(string) {
			var runs []index.Run
			snaps, insts := 0, 0
			f.read(func(rt *index.ReadTx) error {
				rt.ForEachRun(func(r index.Run) error { runs = append(runs, r); return nil })
				rt.ForEachSnapshot(func(index.Snapshot) error { snaps++; return nil })
				return rt.ForEachInstanceAll(func(index.Instance) error { insts++; return nil })
			})
			if len(runs) != 1 || runs[0].Result != index.RunRunning || snaps != 0 || insts != 0 {
				t.Errorf("before the backup: runs %+v, %d snapshots, %d instances", runs, snaps, insts)
			}
		}
		r := f.copy()
		if r.OK() || r.Batches != 0 {
			t.Fatalf("result %+v", r)
		}
		if len(f.contents()) != 0 || f.known(alice, "INBOX") {
			t.Errorf("a failed backup recorded something")
		}
		if got := stageFiles(f.stage()); len(got) != 0 {
			t.Errorf("stage %v", got)
		}
		var run index.Run
		f.read(func(rt *index.ReadTx) error {
			var err error
			run, _, err = rt.Run(1)
			return err
		})
		if run.Result != index.RunFailed {
			t.Errorf("run %+v", run)
		}
		if len(f.conf.batches) != 0 {
			t.Errorf("an unrecorded batch was confirmed")
		}
	}
}

// Batches close at batch_max_contents and batch_max_bytes, each a
// snapshot whose header's prev is the one before; the run budget stops
// the staging, leaves the rest behind (dirty, behind_bytes) for the next
// run, which completes it.
func TestCopyBatchLimitsAndBudget(t *testing.T) {
	f := newCopyFix(t)
	for i := 0; i < 5; i++ {
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("message %d\n", i)})
	}
	f.env.Archive.BatchMaxContents = 2
	r := f.ok()
	snaps := f.snapshots()
	if r.Batches != 3 || len(snaps) != 3 {
		t.Fatalf("%d batches, %d snapshots", r.Batches, len(snaps))
	}
	prev := ""
	for i, s := range snaps {
		h, _ := f.manifestOf(s)
		if h.Batch != i+1 || h.Prev != prev || !hasTag(s, fmt.Sprintf("rid:%s.%d", r.RID, i+1)) {
			t.Errorf("batch %d: header %+v tags %v", i+1, h, s.Tags)
		}
		prev = s.ID
	}

	g := newCopyFix(t)
	for i := 0; i < 4; i++ {
		g.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("message %d\n", i)})
	}
	g.conf.all = true
	g.env.Archive.BatchMaxBytes = 20
	g.env.Archive.RunBudgetBytes = 30
	r = g.ok()
	if r.Batches != 2 || r.NewContents != 3 || r.BehindBytes != 10 || r.Behind == "" || !g.folder(alice, "INBOX").Dirty {
		t.Fatalf("budget: %+v, dirty %v", r, g.folder(alice, "INBOX").Dirty)
	}
	if m := meta(t, g.p, g.aid()); m.BehindBytes != 10 || m.FirstPassComplete {
		t.Errorf("meta behind %d first pass %v", m.BehindBytes, m.FirstPassComplete)
	}
	r = g.ok()
	if r.NewContents != 1 || r.BehindBytes != 0 || len(g.live(alice, "INBOX")) != 4 || !meta(t, g.p, g.aid()).FirstPassComplete {
		t.Errorf("the next run: %+v", r)
	}
}

// After the time limit no folder is listed and no batch begun; what is
// left is behind, and no mailbox is taken as gone.
func TestCopyTimeLimit(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.AddUser(bob, -1)
	f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "two\n"})
	f.env.Deadline = f.clock
	n := f.dc.CallsTo("mailbox status")
	r := f.ok()
	if f.dc.CallsTo("mailbox status") != n || r.Batches != 0 || r.Behind == "" {
		t.Errorf("past the time limit: %d status calls, %+v", f.dc.CallsTo("mailbox status")-n, r)
	}
	var live int
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachMailbox(func(m index.Mailbox) error {
			if m.Live {
				live++
			}
			return nil
		})
	})
	if live != 1 {
		t.Errorf("%d live mailboxes", live)
	}
}

// A run stopped by the time limit before it listed anything does not
// know how much is behind: the archive keeps the behind bytes an earlier
// run measured instead of reading as caught up.
func TestCopyTimeLimitKeepsTheBehindBytes(t *testing.T) {
	f := newCopyFix(t)
	for i := 0; i < 4; i++ {
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("message %d\n", i)})
	}
	f.env.Archive.BatchMaxBytes = 20
	f.env.Archive.RunBudgetBytes = 30
	if r := f.ok(); r.BehindBytes != 10 {
		t.Fatalf("budget: %+v", r)
	}
	f.env.Deadline = f.clock
	r := f.ok()
	if m := meta(t, f.p, f.aid()); m.BehindBytes != 10 || r.BehindBytes != 10 || r.Behind == "" {
		t.Errorf("past the time limit: meta behind %d, result %+v", m.BehindBytes, r)
	}
}

// Two owner files carrying one binding: nothing is created, copied or
// listed for the domain, and the ledger records it once.
func TestCopyDuplicateBindingDoesNothing(t *testing.T) {
	f := newCopyFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	place(t, f.p, placed{aid: aid2, guid: guidA})
	for i := 0; i < 2; i++ {
		r := f.copy()
		if r.OK() || !strings.Contains(strings.Join(r.Failures, ""), "duplicate-binding") {
			t.Fatalf("result %+v", r)
		}
	}
	if len(f.rs.Calls()) != 0 || len(f.dc.Calls()) != 0 {
		t.Errorf("restic %d and doveadm %d calls", len(f.rs.Calls()), len(f.dc.Calls()))
	}
	if n := len(events(t, f.p, EventDuplicateBinding)); n != 1 {
		t.Errorf("%d duplicate-binding ledger lines", n)
	}
}

// A repository whose config id is not the one the index recorded raises
// repository-replaced (once), stops the archive and is never initialised.
func TestCopyReplacedRepositoryIsNeverInitialised(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	if err := os.RemoveAll(f.repo()); err != nil {
		t.Fatal(err)
	}
	for i := 0; i < 2; i++ {
		r := f.copy()
		if r.OK() || !strings.Contains(strings.Join(r.Failures, ""), "not the one this archive created") || len(r.Alarms) != 1-i {
			t.Fatalf("run %d: %+v", i, r)
		}
	}
	if f.rs.CallsTo(f.repo(), "init") != 1 || f.rs.CallsTo(f.repo(), "backup") != 1 || f.rec.calls != 1 {
		t.Errorf("init %d backup %d reconcile %d", f.rs.CallsTo(f.repo(), "init"), f.rs.CallsTo(f.repo(), "backup"), f.rec.calls)
	}
	var kinds []string
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachAlarm(func(a index.Alarm) error { kinds = append(kinds, a.Kind); return nil })
	})
	if !reflect.DeepEqual(kinds, []string{index.AlarmReplaced}) {
		t.Errorf("alarms %v", kinds)
	}
}

// Preconditions: a busy archive, a frozen domain or archive, too little
// space on the state file system: skipped with nothing run.
func TestCopyPreconditions(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	rc, dc := len(f.rs.Calls()), len(f.dc.Calls())
	l, err := LockRun(f.p, f.aid(), 0)
	if err != nil {
		t.Fatal(err)
	}
	if r := f.copy(); r.Skipped == "" || !r.OK() {
		t.Errorf("busy: %+v", r)
	}
	l.Release()
	f.cd.Domain.State, f.cd.Domain.FrozenBy = "frozen", []string{"admin"}
	if r := f.copy(); !strings.Contains(r.Skipped, "frozen") {
		t.Errorf("frozen domain: %+v", r)
	}
	f.cd.Domain.State, f.cd.Domain.FrozenBy = "active", []string{}
	if err := index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error { m.State = StateFrozen; return nil }); err != nil {
		t.Fatal(err)
	}
	if r := f.copy(); !strings.Contains(r.Skipped, "frozen") {
		t.Errorf("frozen archive: %+v", r)
	}
	index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error { m.State = StateActive; return nil })
	f.env.FreeSpace = func(string) (uint64, error) { return 1 << 30, nil }
	if r := f.copy(); !strings.Contains(r.Skipped, "bytes free") {
		t.Errorf("no space: %+v", r)
	}
	if len(f.rs.Calls()) != rc || len(f.dc.Calls()) != dc {
		t.Errorf("a skipped archive ran restic or doveadm")
	}
}

// Renames, deleted folders and mailboxes: a rename is a rename line only
// (no fetch), a deleted folder is folder-gone, a mailbox no longer found
// is mailbox-gone; a mailbox whose user Dovecot no longer has, or whose
// Maildir is not the one Dovecot uses, is skipped and never gone.
func TestCopyRenamesAndGoneFoldersAndMailboxes(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.dc.Deliver(alice, "INBOX.Old", testutil.Mail{Body: "three\n"})
	f.dc.AddUser(bob, -1)
	f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "four\n"})
	f.ok()
	work := f.folder(alice, "INBOX.Work").FGUID
	old := f.folder(alice, "INBOX.Old").FGUID
	f.dc.RenameFolder(alice, "INBOX.Work", "INBOX.Projects")
	f.dc.DeleteFolder(alice, "INBOX.Old")
	n := f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n {
		t.Errorf("a rename was fetched")
	}
	var wf, of index.Folder
	f.read(func(rt *index.ReadTx) error {
		wf, _, _ = rt.Folder(work)
		of, _, _ = rt.Folder(old)
		return nil
	})
	if !reflect.DeepEqual(wf.Names, []string{"INBOX.Work", "INBOX.Projects"}) || !wf.Alive || of.Alive {
		t.Errorf("work %+v old %+v", wf, of)
	}
	// bob's user vanishes from Dovecot: skipped, not gone.
	bobDir := filepath.Dir(f.dc.Maildir(bob))
	f.dc.RemoveUser(bob)
	r := f.ok()
	if !strings.Contains(strings.Join(r.Warnings, ""), "does not exist") {
		t.Errorf("warnings %q", r.Warnings)
	}
	if f.mailboxLive(t, "bob") != true {
		t.Errorf("a mailbox Dovecot could not list was taken as gone")
	}
	// bob's Maildir is removed: mailbox-gone.
	os.RemoveAll(bobDir)
	f.ok()
	if f.mailboxLive(t, "bob") {
		t.Errorf("a mailbox no longer found is live")
	}
	// alice's Maildir is not the one Dovecot gives: skipped.
	f.env.Mailboxes = func(d string) ([]locator.Mailbox, error) {
		ms, err := locator.Pattern(f.mailRoot + "/{domain}/{mailbox}/Maildir").Mailboxes(d)
		for i := range ms {
			ms[i].Path += "/"
		}
		return ms, err
	}
	n = f.dc.CallsTo("mailbox status")
	r = f.ok()
	if f.dc.CallsTo("mailbox status") != n || !strings.Contains(strings.Join(r.Warnings, ""), "Dovecot keeps it in") || !f.mailboxLive(t, "alice") {
		t.Errorf("a Maildir mismatch: %q", r.Warnings)
	}
}

func (f *copyFix) mailboxLive(t *testing.T, local string) bool {
	t.Helper()
	live := false
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachMailbox(func(m index.Mailbox) error {
			if m.Locals[len(m.Locals)-1] == local {
				live = m.Live
			}
			return nil
		})
	})
	return live
}

// The exempt files of the domain are applied to the index under run.lock
// (folder.exempt, an exempt line), also for a folder new in the run.
func TestCopyAppliesExemptFiles(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Restored archive 2026-11-06 4f2a9c1e", testutil.Mail{Body: "two\n"})
	g := f.dc.FolderGUID(alice, "INBOX.Restored archive 2026-11-06 4f2a9c1e")
	dir := filepath.Join(f.p.State, "archive", "exempt", guidA)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	restore := "20261106091200-4f2a9c1e0b3d4f5e6a7b8c9d"
	b, _ := json.Marshal(exemptFile{FGUID: g, Mailbox: alice, Restore: restore, Created: "2026-11-06T09:12:00Z"})
	if err := os.WriteFile(filepath.Join(dir, g+".json"), b, 0o600); err != nil {
		t.Fatal(err)
	}
	// A file that names another folder than its own is not applied.
	bad, _ := json.Marshal(exemptFile{FGUID: strings.Repeat("a", 32), Mailbox: alice, Restore: restore})
	os.WriteFile(filepath.Join(dir, strings.Repeat("b", 32)+".json"), bad, 0o600)
	r := f.ok()
	if fo := f.folder(alice, "INBOX.Restored archive 2026-11-06 4f2a9c1e"); fo.Exempt != restore {
		t.Errorf("exempt %q", fo.Exempt)
	}
	if fo := f.folder(alice, "INBOX"); fo.Exempt != "" {
		t.Errorf("INBOX exempt %q", fo.Exempt)
	}
	_, lines := f.manifestOf(f.snapshots()[0])
	if kindsOf(lines)["exempt"] != 1 || !strings.Contains(strings.Join(r.Warnings, ""), "not valid") {
		t.Errorf("lines %v warnings %q", kindsOf(lines), r.Warnings)
	}
	r = f.ok()
	if r.Batches != 0 {
		t.Errorf("an applied exempt file was written again")
	}
}

// A new server id is appended to the archive's hosts; copying goes on.
func TestCopyNewServerIDIsAppended(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.env.ServerID = "new-host.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	r := f.ok()
	o := owner(t, f.p, f.aid())
	if len(o.Hosts) != 2 || o.Hosts[1].ServerID != "new-host.example.test" || r.Batches != 1 || len(r.Alarms) != 0 {
		t.Errorf("hosts %+v result %+v", o.Hosts, r)
	}
	h, _ := f.manifestOf(f.snapshots()[1])
	if h.ServerID != "new-host.example.test" || f.snapshots()[1].Hostname != "new-host.example.test" {
		t.Errorf("header %+v", h)
	}
}

// A checkpoint is written after checkpoint_every_batches snapshots: its
// stage holds only the manifest (kind checkpoint) and checkpoint.jsonl.
func TestCopyWritesCheckpoints(t *testing.T) {
	f := newCopyFix(t)
	f.env.Archive.CheckpointEveryBatches = 2
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	if len(f.snapshots()) != 1 {
		t.Fatalf("%d snapshots after one batch", len(f.snapshots()))
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	r := f.ok()
	snaps := f.snapshots()
	if len(snaps) != 3 || r.Batches != 2 {
		t.Fatalf("%d snapshots, %d batches", len(snaps), r.Batches)
	}
	ck := snaps[2]
	h, lines := f.manifestOf(ck)
	if h.Kind != "checkpoint" || len(lines) != 0 || !hasTag(ck, "kind:checkpoint") || h.Batch != 2 {
		t.Errorf("checkpoint header %+v tags %v", h, ck.Tags)
	}
	var names []string
	for _, n := range ck.Nodes {
		if n.Type == "file" {
			names = append(names, strings.TrimPrefix(n.Path, ck.Paths[0]+"/"))
		}
	}
	sort.Strings(names)
	if !reflect.DeepEqual(names, []string{manifest.CheckpointName, manifest.ManifestName}) {
		t.Errorf("checkpoint files %v", names)
	}
	if _, _, err := manifest.ReadCheckpoint(strings.NewReader(string(f.fileOf(ck, manifest.CheckpointName))), func(manifest.CkLine) error { return nil }); err != nil {
		t.Errorf("checkpoint.jsonl: %v", err)
	}
	if c := f.conf.batches[2]; c.Kind != index.KindCheckpoint || c.Checkpoint == nil {
		t.Errorf("the checkpoint's confirmation %+v", c)
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.ok()
	if len(f.snapshots()) != 4 {
		t.Errorf("a checkpoint after one batch")
	}
}

// A reconcile error stops the run before anything is written; a reconcile
// failure (a rollback) fails the run while copying goes on.
func TestCopyReconcile(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.rec.err = errors.New("restic list snapshots: connection lost")
	r := f.copy()
	if r.OK() || len(f.contents()) != 0 || f.rs.CallsTo("", "backup") != 0 {
		t.Fatalf("a reconcile error: %+v", r)
	}
	f.rec.err = nil
	f.rec.out = Reconciled{Failures: []string{"repository rolled back"}, Warnings: []string{"w"}}
	r = f.copy()
	if r.OK() || r.Batches != 1 || len(f.live(alice, "INBOX")) != 1 || !contains(r.Warnings, "w") {
		t.Errorf("a rollback: %+v", r)
	}
	var run index.Run
	f.read(func(rt *index.ReadTx) error {
		var err error
		run, _, err = rt.Run(1)
		return err
	})
	if run.Result != index.RunFailed {
		t.Errorf("run %+v", run)
	}
}

// A cancelled context interrupts the run.
func TestCopyInterrupted(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	ctx, cancel := context.WithCancel(context.Background())
	f.env.hooks.afterHash = func(string) { cancel() }
	f.clock = f.clock.Add(time.Hour)
	r := Copy(ctx, f.env, f.cd)
	if !r.Interrupted || r.Batches != 0 {
		t.Fatalf("result %+v", r)
	}
	var run index.Run
	f.read(func(rt *index.ReadTx) error {
		var err error
		run, _, err = rt.Run(2)
		return err
	})
	if run.Result != index.RunInterrupted || len(f.live(alice, "INBOX")) != 1 {
		t.Errorf("run %+v", run)
	}
}

// A new archive's owner file and index exist before its repository, and a
// stopped creation is completed by the next run.
func TestCopyCompletesAStoppedCreation(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.rs.Fault(resticmodel.Fault{Command: "init", Times: 1, Exit: 1, Stderr: "Fatal: create repository: connection lost"})
	if r := f.copy(); r.OK() || !r.KeyCreated || r.AID != f.aid() {
		t.Fatalf("a creation that failed after making the key: %+v", r)
	}
	if m := meta(t, f.p, f.aid()); m.RepoID != "" {
		t.Fatalf("repo id %q", m.RepoID)
	}
	r := f.ok()
	if r.Created || !r.KeyCreated || len(f.live(alice, "INBOX")) != 1 || meta(t, f.p, f.aid()).RepoID == "" {
		t.Errorf("result %+v", r)
	}
	if r := f.ok(); r.KeyCreated {
		t.Errorf("a run of a complete archive reported a new key: %+v", r)
	}
	if _, err := keys.ReadOwner(f.p.Keys, f.aid()); err != nil {
		t.Error(err)
	}
}

// markFirstBad marks the contents of the first batch it sees bad, as the
// confirmation (task C13) does with a member that does not match.
type markFirstBad struct{ n int }

func (m *markFirstBad) Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error) {
	m.n++
	if m.n != 1 {
		return Confirmed{}, nil
	}
	var bad []index.SHA
	if err := r.Index.View(func(rt *index.ReadTx) error {
		return rt.ForEachContent(func(ct index.Content) error {
			if ct.Snap == b.Number {
				bad = append(bad, ct.SHA)
			}
			return nil
		})
	}); err != nil {
		return Confirmed{}, err
	}
	_, err := r.Index.MarkBad(bad, index.BadMismatch, nil)
	return Confirmed{}, err
}

// A folder whose staging spans two batches keeps the dirty mark the first
// batch's confirmation set: the listing state, recorded with a later
// batch, does not clear it, and the next run stages the bad content again.
func TestCopyDirtyMarkOfAConfirmationSurvivesTheListing(t *testing.T) {
	f := newCopyFix(t)
	f.env.Confirmer = &markFirstBad{}
	f.env.Archive.BatchMaxContents = 1
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	if r := f.ok(); r.Batches != 2 {
		t.Fatalf("batches %d", r.Batches)
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Fatal("the folder state of a later batch cleared the dirty mark of the first batch's confirmation")
	}
	n := f.dc.CallsTo("fetch")
	r := f.ok()
	if f.dc.CallsTo("fetch") != n+1 || r.NewContents != 1 {
		t.Errorf("the bad content was not staged again: %d fetches, %+v", f.dc.CallsTo("fetch")-n, r)
	}
	for _, c := range f.contents() {
		if c.State == index.ContentBad {
			t.Errorf("content %s is still bad", c.SHA)
		}
	}
	if f.folder(alice, "INBOX").Dirty {
		t.Error("the folder stayed dirty after its repair")
	}
}

// A backup that fails, or a dry run's summary, for a folder the index
// knows records none of its listing state, so the next run lists it again
// and archives its new message.
func TestCopyFailedBackupOfAKnownFolderRecordsNoListingState(t *testing.T) {
	dryRun := `{"message_type":"summary","dry_run":true,"files_new":1,"snapshot_id":"` + strings.Repeat("ab", 32) + `"}` + "\n"
	for _, fault := range []resticmodel.Fault{
		{Command: "backup", Times: 1, Exit: 1, Stderr: "Fatal: unable to save snapshot: connection lost"},
		{Command: "backup", Times: 1, Stdout: dryRun},
	} {
		f := newCopyFix(t)
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
		f.ok()
		before, snaps, contents := f.folder(alice, "INBOX"), len(f.snapshots()), len(f.contents())
		f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
		f.rs.Fault(fault)
		if r := f.copy(); r.OK() || r.Batches != 0 {
			t.Fatalf("result %+v", r)
		}
		after := f.folder(alice, "INBOX")
		if after.UIDNext != before.UIDNext || after.Messages != before.Messages || after.HighestModseq != before.HighestModseq || after.ListedAt != before.ListedAt {
			t.Errorf("a failed backup recorded the listing: before %+v, after %+v", before, after)
		}
		if len(f.snapshots()) != snaps || len(f.contents()) != contents || len(f.live(alice, "INBOX")) != 1 {
			t.Errorf("a failed backup recorded something")
		}
		f.ok()
		if got := f.live(alice, "INBOX"); len(got) != 2 {
			t.Errorf("the next run archived %v", got)
		}
	}
}

// badConfirmer reads every batch back as bad.
type badConfirmer struct{}

func (badConfirmer) Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error) {
	var bad []index.BadContent
	if err := r.Index.View(func(rt *index.ReadTx) error {
		return rt.ForEachContent(func(ct index.Content) error {
			if ct.Snap == b.Number && ct.State == index.ContentPending {
				bad = append(bad, index.BadContent{SHA: ct.SHA, Why: index.BadMismatch})
			}
			return nil
		})
	}); err != nil {
		return Confirmed{}, err
	}
	_, err := r.Index.Confirm(index.Confirmation{Snapshot: b.Snapshot, At: r.Now().Unix(), Bad: bad})
	return Confirmed{}, err
}

// The first pass is complete only once everything archived was read back
// (5.9 item 2): not while a batch waits for its confirmation, nor when the
// read-back found a content bad.
func TestCopyFirstPassWaitsForTheReadBack(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Fatal("a first pass none of which was read back is complete")
	}
	f.conf.all = true
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.ok()
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Fatal("the first pass is complete while the first batch waits for its confirmation")
	}
	// The next run's reconcile (task C13) reads the first batch back.
	first := f.conf.batches[0]
	if _, err := (&testConfirmer{all: true}).Confirm(context.Background(), &Run{Index: index.NewWriter(f.p.Index(f.aid())), Now: f.env.Now}, first); err != nil {
		t.Fatal(err)
	}
	f.ok()
	if !meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass is not complete once everything was read back")
	}

	g := newCopyFix(t)
	g.env.Confirmer = badConfirmer{}
	g.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	g.ok()
	if meta(t, g.p, g.aid()).FirstPassComplete {
		t.Error("the first pass is complete although its content read back bad")
	}
}

// After a rebuild (full_listing_needed) no folder is status-skipped, and a
// complete run clears the flag.
func TestCopyFullListingNeededListsEveryFolder(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	f.ok()
	if err := index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error {
		m.FullListingNeeded = true
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	n := f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n+2 {
		t.Errorf("a full listing fetched %d folders, not 2", f.dc.CallsTo("fetch")-n)
	}
	if meta(t, f.p, f.aid()).FullListingNeeded {
		t.Error("a complete full listing left full_listing_needed set")
	}
	n = f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n {
		t.Error("the run after the full listing fetched unchanged folders")
	}
}

// A repair whose live file now hashes to other bytes is left out as
// changed: no content is staged, the content stays bad, the folder dirty.
func TestCopyRepairOfAFileThatHashesDifferentlyIsLeftOut(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "bad later\n"})
	f.ok()
	sha, _ := index.ParseSHA(shaOf("bad later\n"))
	if _, err := index.NewWriter(f.p.Index(f.aid())).MarkBad([]index.SHA{sha}, index.BadMismatch, nil); err != nil {
		t.Fatal(err)
	}
	fl := f.dc.Files(alice, "INBOX")[0]
	os.Chmod(fl.Path, 0o600)
	if err := os.WriteFile(fl.Path, []byte("not later\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	r := f.ok()
	if r.NewContents != 0 || r.Batches != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("result %+v", r)
	}
	if c := f.contents(); len(c) != 1 || c[0].State != index.ContentBad {
		t.Errorf("contents %+v", c)
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Error("the folder of a repair left out is not dirty")
	}
}

// A message whose bytes hash to a content the index holds with another
// size is left out as changed (the index would refuse its add line).
func TestCopyContentOfAnotherSizeIsLeftOut(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	// A content row of the bytes "two\n" with another size, as a damaged
	// index could hold it.
	w := index.NewWriter(f.p.Index(f.aid()))
	rid := "r20261106T030500Z-3fa8c2"
	rseq, err := w.StartRun(rid, f.clock.Unix())
	if err != nil {
		t.Fatal(err)
	}
	prev := f.snapshots()[0].ID
	id, _ := index.ParseSnapID(strings.Repeat("cd", 32))
	if _, err := w.CommitBatch(index.Batch{Snapshot: id, Time: f.clock.Unix(),
		Header: manifest.Header{Format: manifest.ManifestFormat, Version: manifest.Version, AID: f.aid(), Binding: guidA,
			Domain: "example.test", DomainID: "17", SubscriptionID: "17", RID: rid, Batch: 1, Rseq: rseq, Kind: manifest.KindContent,
			Prev: prev, Created: manifest.FormatTime(f.clock), ServerID: "host.example.test", Relical: "0.3.0-test"},
		Lines: []manifest.Line{&manifest.Content{SHA: shaOf("two\n"), Size: 999}}}); err != nil {
		t.Fatal(err)
	}
	if err := w.EndRun(rseq, f.clock.Unix(), index.RunOK, false); err != nil {
		t.Fatal(err)
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	r := f.ok()
	if len(f.live(alice, "INBOX")) != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") || !f.folder(alice, "INBOX").Dirty {
		t.Errorf("result %+v, live %v", r, f.live(alice, "INBOX"))
	}
}

// A folder a listing left out (its instances were recorded gone with the
// folder) that comes back with the same GUID and UIDVALIDITY has its
// messages live again: their flags are followed and a later delete is
// recorded.
func TestCopyReturningFolderBringsItsMessagesBack(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "inbox\n"})
	w1 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work one\n"})
	w2 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work two\n"})
	f.ok()
	dir, away := f.dc.Dir(alice, "INBOX.Work"), filepath.Join(f.mailRoot, "away")
	if err := os.Rename(dir, away); err != nil {
		t.Fatal(err)
	}
	if r := f.ok(); r.Gone != 2 {
		t.Fatalf("the left-out folder: %+v", r)
	}
	if err := os.Rename(away, dir); err != nil {
		t.Fatal(err)
	}
	r := f.ok()
	if got := f.live(alice, "INBOX.Work"); !reflect.DeepEqual(got, sortedOf(w1, w2)) || r.Added != 2 || r.NewContents != 0 {
		t.Fatalf("the returning folder: live %v, %+v", got, r)
	}
	for _, w := range r.Warnings {
		if strings.Contains(w, "recorded as gone") {
			t.Errorf("warning %q", w)
		}
	}
	f.dc.SetFlags(alice, "INBOX.Work", w1, "F")
	f.dc.Delete(alice, "INBOX.Work", w2)
	if r := f.ok(); r.Gone != 1 {
		t.Errorf("the delete after the return: %+v", r)
	}
	fo := f.folder(alice, "INBOX.Work")
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachInstance(fo.FGUID, fo.UIDValidity, func(in index.Instance) error {
			if in.GUID == w1 && (!in.Live() || index.FlagString(in.Flags) != "F") {
				t.Errorf("instance %+v", in)
			}
			if in.GUID == w2 && in.Live() {
				t.Errorf("instance %+v", in)
			}
			return nil
		})
	})
}

// A bad content whose only live instance was moved (so its file name is
// no longer its GUID) is staged again from the moved file: the repair
// finds the file by its storage id and clears the folder's dirty mark.
func TestCopyRepairReStagesAMovedMessage(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	b := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "bad after the move\n"})
	f.ok()
	if nb := f.dc.Move(alice, "INBOX", "INBOX.Work", b); nb == b {
		t.Fatal("the fake kept the file name; the test needs Dovecot's renaming move")
	}
	f.ok()
	sha, _ := index.ParseSHA(shaOf("bad after the move\n"))
	if _, err := index.NewWriter(f.p.Index(f.aid())).MarkBad([]index.SHA{sha}, index.BadMismatch, nil); err != nil {
		t.Fatal(err)
	}
	if !f.folder(alice, "INBOX.Work").Dirty {
		t.Fatal("marking the content bad left the moved message's folder clean")
	}
	r := f.ok()
	if r.NewContents != 1 || len(r.Warnings) != 0 {
		t.Errorf("the repair of a moved message: %+v", r)
	}
	snaps := f.snapshots()
	if got := stagedContents(t, snaps[len(snaps)-1]); got[sha.String()[:2]+"/"+sha.String()] != sha.String() {
		t.Errorf("the repair staged %v", got)
	}
	if c := f.contents(); len(c) != 1 || c[0].State != index.ContentConfirmed {
		t.Errorf("contents %+v", c)
	}
	if f.folder(alice, "INBOX.Work").Dirty {
		t.Error("the folder stayed dirty after its repair")
	}
	if got := f.live(alice, "INBOX.Work"); !reflect.DeepEqual(got, []string{b}) {
		t.Errorf("Work holds %v, want message %s", got, b)
	}
}

// A moved message (file name not its GUID) recorded gone with its folder
// is live again when the folder returns: the revive reads the file by its
// storage id.
func TestCopyReviveOfAMovedMessage(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	a := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "moved, gone, back\n"})
	if nb := f.dc.Move(alice, "INBOX", "INBOX.Work", a); nb == a {
		t.Fatal("the fake kept the file name; the test needs Dovecot's renaming move")
	}
	f.ok()
	dir, away := f.dc.Dir(alice, "INBOX.Work"), filepath.Join(f.mailRoot, "away")
	if err := os.Rename(dir, away); err != nil {
		t.Fatal(err)
	}
	if r := f.ok(); r.Gone != 1 {
		t.Fatalf("the left-out folder: %+v", r)
	}
	if err := os.Rename(away, dir); err != nil {
		t.Fatal(err)
	}
	r := f.ok()
	if got := f.live(alice, "INBOX.Work"); !reflect.DeepEqual(got, []string{a}) || r.Added != 1 || r.NewContents != 0 || len(r.Warnings) != 0 {
		t.Fatalf("the returning folder: live %v, %+v", got, r)
	}
	if f.folder(alice, "INBOX.Work").Dirty {
		t.Error("the returning folder stayed dirty")
	}
}

// After a copy or move the new file name carries Dovecot's ,S=; that
// name, not the GUID, is checked against the file's size.
func TestCopySizeInTheMovedNameMustAgree(t *testing.T) {
	f := newCopyFix(t)
	guid := "1700000000.M3P1.fake.example.test"
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "four\n", Base: guid})
	f.dc.CreateFolder(alice, "INBOX.Work")
	f.ok()
	nb := f.dc.Copy(alice, "INBOX", "INBOX.Work", guid)
	if !strings.HasSuffix(nb, ",S=5") {
		t.Fatalf("the copy is named %s; the test needs Dovecot's ,S= in the new name", nb)
	}
	fl := f.dc.Files(alice, "INBOX.Work")[0]
	os.Chmod(fl.Path, 0o600)
	body := "four and more\n"
	if err := os.WriteFile(fl.Path, []byte(body), 0o600); err != nil {
		t.Fatal(err)
	}
	// The listing agrees with the file; only the new name does not.
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fmt.Sprintf("%s1\t%s\t\t%d\t1700000000\t%s\n", fetchHeader, guid, len(body), nb)})
	n := f.dc.CallsTo("fetch")
	r := f.ok()
	if f.dc.CallsTo("fetch") != n+1 {
		t.Fatalf("the run fetched %d folders, want only the copy's", f.dc.CallsTo("fetch")-n)
	}
	if len(f.live(alice, "INBOX.Work")) != 0 || !strings.Contains(strings.Join(r.Warnings, "\n"), "changed during the run") {
		t.Errorf("a moved file whose ,S= disagrees with its size was archived: %v %q", f.live(alice, "INBOX.Work"), r.Warnings)
	}
}
