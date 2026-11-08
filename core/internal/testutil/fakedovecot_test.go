package testutil_test

import (
	"bytes"
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
)

func TestMain(m *testing.M) { os.Exit(testutil.MainWithFakes(m)) }

var bg = context.Background()

const alice = "alice@example.test"

var (
	old   = time.Now().Add(-30 * 24 * time.Hour).Truncate(time.Second)
	young = time.Now().Add(-time.Hour).Truncate(time.Second)
	cut   = time.Now().Add(-24 * time.Hour).Unix()
)

func newDovecot(t *testing.T, version string) (*testutil.Dovecot, *dovecot.Client) {
	t.Helper()
	d := testutil.NewDovecot(t, version)
	d.AddUser(alice, 10240)
	return d, &dovecot.Client{Bin: d.Bin, Env: d.Env(), Timeout: 30 * time.Second}
}

// doveadm runs the fake directly and returns stdout, stderr and the exit code.
func doveadm(t *testing.T, d *testutil.Dovecot, args ...string) (string, string, int) {
	t.Helper()
	cmd := exec.Command(d.Bin, args...)
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "FAKEDOVECOT_ROOT=" + d.Root}
	var out, errb bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errb
	err := cmd.Run()
	code := 0
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		code = ee.ExitCode()
	} else if err != nil {
		t.Fatal(err)
	}
	return out.String(), errb.String(), code
}

type uidGUID struct {
	uid  uint32
	guid string
}

func listing(t *testing.T, c *dovecot.Client, folderGUID string) []dovecot.Message {
	t.Helper()
	var out []dovecot.Message
	err := c.Fetch(bg, alice, folderGUID, []string{"uid", "guid", "flags", "date.received.unixtime", "size.physical"}, func(m dovecot.Message) error {
		out = append(out, m)
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return out
}

func guidsOf(ms []dovecot.Message) []string {
	var out []string
	for _, m := range ms {
		out = append(out, m.GUID)
	}
	sort.Strings(out)
	return out
}

func sorted(s ...string) []string { sort.Strings(s); return s }

func folderOf(t *testing.T, c *dovecot.Client, name string) dovecot.Folder {
	t.Helper()
	fs, err := c.Status(bg, alice, []string{"guid", "uidvalidity", "uidnext", "messages", "highestmodseq", "vsize"}, name)
	if err != nil {
		t.Fatal(err)
	}
	if len(fs) != 1 {
		t.Fatalf("status of %s: %+v", name, fs)
	}
	return fs[0]
}

// The pinned forms of task I2 (core/tests/e2e/dovecot-forms.sh, which
// passed on Dovecot 2.3.19.1 and 2.4.5 with 38 checks; task C18 added
// four, for D11) pass against the fake of each version. A fake that
// accepted a query Dovecot refuses, or removed what Dovecot keeps, fails a
// check of that script.
func TestFakeDovecotPassesThePinnedForms(t *testing.T) {
	script, err := filepath.Abs("../../tests/e2e/dovecot-forms.sh")
	if err != nil {
		t.Fatal(err)
	}
	for _, v := range []struct{ version, name string }{{"2.3", "2.3.19.1"}, {"2.4", "2.4.5"}} {
		t.Run(v.version, func(t *testing.T) {
			d := testutil.NewDovecot(t, v.version)
			d.AddUser("forms@example.test", 10240)
			cmd := exec.Command("bash", script, "forms@example.test")
			cmd.Env = []string{"PATH=" + d.PathDir + ":" + os.Getenv("PATH"), "FAKEDOVECOT_ROOT=" + d.Root, "LC_ALL=C.UTF-8"}
			out, err := cmd.CombinedOutput()
			if err != nil || !strings.Contains(string(out), "DOVECOT FORMS PASS on "+v.name+" (42 checks)") {
				t.Fatalf("%v\n%s", err, out)
			}
		})
	}
}

// Plan C7: a guarded expunge removes exactly the pairs whose uid and GUID
// both match, that are not flagged and are older than the cut-off: the
// file goes, its uidlist line goes, the quota drops; nothing else changes.
func TestGuardedExpungeRemovesExactlyTheMatchingPairs(t *testing.T) {
	for _, version := range []string{"2.3", "2.4"} {
		t.Run(version, func(t *testing.T) {
			d, c := newDovecot(t, version)
			a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old, Flags: "S"})
			b := d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old, Flags: "FS"})
			cc := d.Deliver(alice, "INBOX", testutil.Mail{Body: "c\n", Received: old, Flags: "S"})
			dd := d.Deliver(alice, "INBOX", testutil.Mail{Body: "d\n", Received: young})
			e := d.Deliver(alice, "INBOX", testutil.Mail{Body: "e\n", Received: old})
			twin := d.Copy(alice, "INBOX", "INBOX.Twin", a)
			g := folderOf(t, c, "INBOX").GUID
			uid := map[string]uint32{}
			for _, m := range listing(t, c, g) {
				uid[m.GUID] = m.UID
			}
			if _, err := c.QuotaGet(bg, alice); err != nil {
				t.Fatal(err)
			}
			before, _ := os.ReadFile(filepath.Join(d.Maildir(alice), "maildirsize"))
			pairs := []dovecot.Pair{{UID: uid[a], GUID: a}, {UID: uid[b], GUID: b}, {UID: uid[cc], GUID: e}, {UID: uid[dd], GUID: dd}}
			if err := c.Expunge(bg, alice, g, pairs, true, cut); err != nil {
				t.Fatal(err)
			}
			if got, want := d.Bases(alice, "INBOX"), sorted(b, cc, dd, e); !reflect.DeepEqual(got, want) {
				t.Errorf("INBOX holds %v, want %v", got, want)
			}
			if got := d.Bases(alice, "INBOX.Twin"); !reflect.DeepEqual(got, []string{twin}) {
				t.Errorf("the twin folder holds %v", got)
			}
			if ms := listing(t, c, folderOf(t, c, "INBOX.Twin").GUID); len(ms) != 1 || ms[0].GUID != a {
				t.Errorf("the twin folder lists %+v, want message %s", ms, a)
			}
			ul, _ := os.ReadFile(filepath.Join(d.Dir(alice, "INBOX"), "dovecot-uidlist"))
			if strings.Contains(string(ul), a) || !strings.Contains(string(ul), b) {
				t.Errorf("uidlist after the expunge:\n%s", ul)
			}
			after, _ := os.ReadFile(filepath.Join(d.Maildir(alice), "maildirsize"))
			if !strings.HasSuffix(string(after), "-2 -1\n") || !strings.HasPrefix(string(after), string(before)) {
				t.Errorf("maildirsize %q -> %q", before, after)
			}
			got := listing(t, c, g)
			if !reflect.DeepEqual(guidsOf(got), sorted(b, cc, dd, e)) {
				t.Errorf("fetch after the expunge: %+v", got)
			}
			for _, m := range got {
				if m.UID != uid[m.GUID] {
					t.Errorf("%s changed uid %d -> %d", m.GUID, uid[m.GUID], m.UID)
				}
			}
		})
	}
}

// Plan C7: a pair whose GUID is wrong removes nothing, nor does a wrong
// folder GUID, and both exit 0 (I2 4, 5).
func TestExpungeWithAWrongGUIDRemovesNothing(t *testing.T) {
	d, c := newDovecot(t, "2.4")
	a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old})
	b := d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old})
	other := d.Copy(alice, "INBOX", "INBOX.Other", a)
	g := folderOf(t, c, "INBOX").GUID
	ms := listing(t, c, g)
	if err := c.Expunge(bg, alice, g, []dovecot.Pair{{UID: ms[0].UID, GUID: ms[1].GUID}, {UID: ms[1].UID, GUID: ms[0].GUID}}, true, cut); err != nil {
		t.Fatal(err)
	}
	if err := c.Expunge(bg, alice, "0123456789abcdef0123456789abcdef", []dovecot.Pair{{UID: ms[0].UID, GUID: ms[0].GUID}}, true, cut); err != nil {
		t.Fatal(err)
	}
	if got := d.Bases(alice, "INBOX"); !reflect.DeepEqual(got, sorted(a, b)) {
		t.Errorf("INBOX holds %v", got)
	}
	if got := d.Bases(alice, "INBOX.Other"); !reflect.DeepEqual(got, []string{other}) {
		t.Errorf("INBOX.Other holds %v", got)
	}
}

// Plan C7: a subcommand the fake does not know exits 64, as doveadm does
// (lab Q10); a real form the model does not implement exits 99, never 0.
func TestUnknownDoveadmCommandExits64(t *testing.T) {
	d, _ := newDovecot(t, "2.3")
	for _, args := range [][]string{{"frobnicate", "-u", alice}, {"mailbox", "frobnicate", "-u", alice}, {}} {
		if _, _, code := doveadm(t, d, args...); code != 64 {
			t.Errorf("%q: exit %d, want 64", args, code)
		}
	}
	for _, args := range [][]string{
		{"fetch", "-u", alice, "uid", "--", "all"},                      // no -f tab
		{"-f", "tab", "fetch", "-u", alice, "hdr.subject", "--", "all"}, // a field not modelled
		{"search", "-u", alice, "--", "larger", "100"},                  // a key not modelled
		{"-f", "tab", "mailbox", "status", "-u", alice, "--", "recent", "INBOX"},
		{"config", "-h", "mail_location"},
	} {
		if _, stderr, code := doveadm(t, d, args...); code != dovecotmodel.ExitNotModelled || !strings.Contains(stderr, "not modelled") {
			t.Errorf("%q: exit %d, %s", args, code, stderr)
		}
	}
}

// The query grammar refuses what Dovecot refuses (lab Q4, Q5) with exit
// 75, and an option-like name before "--" with 64 (lab Q3).
func TestQueriesDovecotRefuses(t *testing.T) {
	d, c := newDovecot(t, "2.4")
	d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old})
	g := folderOf(t, c, "INBOX").GUID
	for _, q := range [][]string{
		{"mailbox-guid", g, "uid", "1", "guid", "x", "OR", "uid", "2", "guid", "y"},
		{"mailbox-guid", g, "(", "uid", "1", "guid", "x", "OR", "uid", "2", "guid", "y", ")"},
		{"mailbox-guid", g, "OR", "(", "uid", "1", ")", "(", "uid", "2", ")"},
		{"mailbox-guid", g, "uid", "abc"},
		{"mailbox-guid", g, "uid"},
		{"mailbox-guid", g, "before", "1y"},
		{"mailbox-guid", g, "(", "uid", "1"},
		{"mailbox-guid", g, "frob"},
	} {
		args := append([]string{"expunge", "-u", alice, "--"}, q...)
		if _, stderr, code := doveadm(t, d, args...); code != 75 || !strings.Contains(stderr, "Fatal:") {
			t.Errorf("%q: exit %d, %s", q, code, stderr)
		}
	}
	if _, stderr, code := doveadm(t, d, "search", "-u", alice, "mailbox", "-dash", "all"); code != 64 || !strings.Contains(stderr, "invalid option -- 'd'") {
		t.Errorf("mailbox -dash without --: exit %d, %s", code, stderr)
	}
	if got := d.Bases(alice, "INBOX"); len(got) != 1 {
		t.Errorf("a refused expunge removed mail: %v", got)
	}
}

// Status: Dovecot's column order, read by the client's header parser;
// uidnext and highestmodseq move as the plan's skip test expects (one
// delete plus one delivery changes uidnext; a flag change changes only
// highestmodseq).
func TestStatusTracksDeliveriesAndFlags(t *testing.T) {
	d, c := newDovecot(t, "2.3")
	out, _, code := doveadm(t, d, "-f", "tab", "mailbox", "status", "-u", alice, "--", "guid vsize messages uidnext", "INBOX", "INBOX.*")
	if code != 0 || !strings.HasPrefix(out, "mailbox\tmessages\tuidnext\tvsize\tguid\n") {
		t.Fatalf("exit %d: %q", code, out)
	}
	a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\nb\n", Received: old})
	f1 := folderOf(t, c, "INBOX")
	if f1.Messages != 1 || f1.UIDNext != 2 || f1.VSize != 6 {
		t.Fatalf("%+v", f1)
	}
	d.SetFlags(alice, "INBOX", a, "S")
	f2 := folderOf(t, c, "INBOX")
	if f2.HighestModseq <= f1.HighestModseq || f2.UIDNext != f1.UIDNext || f2.Messages != 1 || f2.GUID != f1.GUID || f2.UIDValidity != f1.UIDValidity {
		t.Fatalf("flag change: %+v -> %+v", f1, f2)
	}
	d.Delete(alice, "INBOX", a)
	d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old})
	f3 := folderOf(t, c, "INBOX")
	if f3.Messages != 1 || f3.UIDNext != 3 {
		t.Fatalf("delete and delivery: %+v", f3)
	}
	f4 := folderOf(t, c, "INBOX")
	if f4 != f3 {
		t.Fatalf("an unchanged folder changed: %+v -> %+v", f3, f4)
	}
	if _, err := c.Status(bg, alice, []string{"messages"}, "INBOX.Nope"); !errors.Is(err, dovecot.ErrNoMailbox) {
		t.Errorf("a missing folder: %v", err)
	}
	if fs, err := c.Status(bg, alice, []string{"messages"}, "*", "INBOX*"); err != nil || len(fs) != 0 {
		t.Errorf("masks that match nothing under the prefix: %v %v", fs, err)
	}
}

// Lab Q9: the uidlist lost with the index kept: status answers as before,
// the next fetch fails with exit 75 and an Error line per message, then
// every message has a new uid under a new GUID and the same UIDVALIDITY.
// uidlist and index lost: new GUID and UIDVALIDITY, uids from 1. Message
// GUIDs stay through both.
func TestLostUIDListRenumbers(t *testing.T) {
	d, c := newDovecot(t, "2.4")
	a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old})
	b := d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old})
	f0 := folderOf(t, c, "INBOX")
	d.LoseUIDList(alice, "INBOX")
	if f := folderOf(t, c, "INBOX"); f != f0 {
		t.Errorf("status after the loss: %+v, want %+v", f, f0)
	}
	err := c.Fetch(bg, alice, f0.GUID, []string{"uid", "guid"}, func(dovecot.Message) error { return nil })
	var de *dovecot.Error
	if !errors.As(err, &de) || de.Exit != 75 || strings.Count(de.Stderr, "Message was expunged") != 2 {
		t.Fatalf("fetch on the stale index: %v", err)
	}
	f1 := folderOf(t, c, "INBOX")
	if f1.GUID == f0.GUID || f1.UIDValidity != f0.UIDValidity || f1.UIDNext != 5 || f1.Messages != 2 {
		t.Fatalf("after the loss: %+v, before %+v", f1, f0)
	}
	ms := listing(t, c, f1.GUID)
	if !reflect.DeepEqual(guidsOf(ms), sorted(a, b)) || ms[0].UID != 3 || ms[1].UID != 4 {
		t.Errorf("renumbered: %+v", ms)
	}
	d.LoseUIDList(alice, "INBOX")
	d.LoseIndex(alice, "INBOX")
	f2 := folderOf(t, c, "INBOX")
	if f2.GUID == f1.GUID || f2.UIDValidity == f1.UIDValidity || f2.UIDNext != 3 {
		t.Fatalf("after losing both: %+v, before %+v", f2, f1)
	}
	if ms := listing(t, c, f2.GUID); !reflect.DeepEqual(guidsOf(ms), sorted(a, b)) || ms[0].UID != 1 {
		t.Errorf("after losing both: %+v", ms)
	}
}

// A rename keeps GUID and UIDVALIDITY (lab Q9); delete and re-create gives
// new ones; a copy keeps the message GUID under a new uid (lab Q1).
func TestFolderIdentityThroughRenameAndRecreate(t *testing.T) {
	d, c := newDovecot(t, "2.3")
	a := d.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "a\n", Received: old})
	f0 := folderOf(t, c, "INBOX.Work")
	d.RenameFolder(alice, "INBOX.Work", "INBOX.Job")
	if f := folderOf(t, c, "INBOX.Job"); f.GUID != f0.GUID || f.UIDValidity != f0.UIDValidity {
		t.Errorf("rename: %+v -> %+v", f0, f)
	}
	if err := c.MailboxDelete(bg, alice, "INBOX.Job"); err != nil {
		t.Fatal(err)
	}
	d.CreateFolder(alice, "INBOX.Job")
	if f := folderOf(t, c, "INBOX.Job"); f.GUID == f0.GUID || f.UIDValidity == f0.UIDValidity || f.Messages != 0 {
		t.Errorf("re-create: %+v -> %+v", f0, f)
	}
	d.Deliver(alice, "INBOX", testutil.Mail{Body: "x\n", Received: old, Base: a})
	d.Copy(alice, "INBOX", "INBOX.Job", a)
	ms := listing(t, c, folderOf(t, c, "INBOX.Job").GUID)
	if len(ms) != 1 || ms[0].GUID != a {
		t.Errorf("copy: %+v", ms)
	}
	if err := c.MailboxDelete(bg, alice, "INBOX.Gone"); !errors.Is(err, dovecot.ErrNoMailbox) {
		t.Errorf("delete of a missing folder: %v", err)
	}
}

// Import: the stage's INBOX arrives as TARGET.INBOX, folders by name with
// flags and received dates; on 2.4 without -p the UTF-8 folder and the one
// with a bare "&" are left out silently (I2 9); 2.3 refuses -p with 64.
func TestImportOfAStage(t *testing.T) {
	for _, tc := range []struct {
		version string
		utf8    bool
		want    map[string]int
	}{
		{"2.4", true, map[string]int{"INBOX.R.INBOX": 1, "INBOX.R.Plain": 1, "INBOX.R.Träger": 2, "INBOX.R.R&D": 1}},
		{"2.4", false, map[string]int{"INBOX.R.INBOX": 1, "INBOX.R.Plain": 1}},
		{"2.3", false, map[string]int{"INBOX.R.INBOX": 1, "INBOX.R.Plain": 1, "INBOX.R.Träger": 2, "INBOX.R.R&D": 1}},
	} {
		t.Run(tc.version, func(t *testing.T) {
			_, c := newDovecot(t, tc.version)
			stage := filepath.Join(t.TempDir(), "Maildir")
			tr, rd := ".Träger", ".R&D"
			if tc.version == "2.3" {
				tr, rd = ".Tr&AOQ-ger", ".R&-D"
			}
			put := func(dir, name string, mtime time.Time) {
				p := filepath.Join(stage, dir, "cur", name)
				if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
					t.Fatal(err)
				}
				os.WriteFile(p, []byte("m\n"), 0o600)
				os.Chtimes(p, mtime, mtime)
			}
			put("", "1.M1.s:2,S", old)
			put(tr, "1.M2.s:2,S", old)
			put(tr, "1.M3.s:2,FS", young)
			put(rd, "1.M4.s:2,", old)
			put(".Plain", "1.M5.s:2,S", old)
			if err := c.Import(bg, dovecot.Import{Login: alice, Source: stage, Target: "INBOX.R", UTF8: tc.utf8}); err != nil {
				t.Fatal(err)
			}
			fs, err := c.Status(bg, alice, []string{"messages"}, "INBOX.R.*")
			if err != nil {
				t.Fatal(err)
			}
			got := map[string]int{}
			for _, f := range fs {
				got[f.Name] = f.Messages
			}
			if !reflect.DeepEqual(got, tc.want) {
				t.Fatalf("imported %v, want %v", got, tc.want)
			}
			if tc.want["INBOX.R.Träger"] == 2 {
				ms := listing(t, c, folderOf(t, c, "INBOX.R.Träger").GUID)
				if ms[1].GUID != "1.M3.s" || !ms[1].Flagged() || ms[1].Received != young.Unix() || ms[0].Received != old.Unix() {
					t.Errorf("Träger: %+v", ms)
				}
			}
			if tc.version == "2.3" {
				err := c.Import(bg, dovecot.Import{Login: alice, Source: stage, Target: "INBOX.P", UTF8: true})
				if !errors.Is(err, dovecot.ErrUsage) {
					t.Errorf("2.3 with -p: %v", err)
				}
			}
		})
	}
}

// The configuration answer and its failure, as ListUTF8 reads them.
func TestConfigAnswers(t *testing.T) {
	d23, c23 := newDovecot(t, "2.3")
	d24, c24 := newDovecot(t, "2.4")
	if yes, err := c23.ListUTF8(bg); yes || err != nil {
		t.Errorf("2.3: %v %v", yes, err)
	}
	if yes, err := c24.ListUTF8(bg); !yes || err != nil {
		t.Errorf("2.4: %v %v", yes, err)
	}
	d23.ConfigAnswer("YES")
	if yes, err := c23.ListUTF8(bg); yes || err != nil {
		t.Errorf("YES: %v %v", yes, err)
	}
	d24.ConfigFails(75)
	if _, err := c24.ListUTF8(bg); !errors.Is(err, dovecot.ErrFatal) {
		t.Errorf("failing config: %v", err)
	}
}

// Users, paths and missing folders per version (lab Q2, Q10).
func TestUsersPathsAndMissingFolders(t *testing.T) {
	d23, c23 := newDovecot(t, "2.3")
	if _, err := c23.QuotaGet(bg, "bob@example.test"); !errors.Is(err, dovecot.ErrNoUser) {
		t.Errorf("unknown user: %v", err)
	}
	if p, err := c23.MailboxPath(bg, alice, "INBOX.Träger"); err != nil || p != filepath.Join(d23.Maildir(alice), ".Tr&AOQ-ger") {
		t.Errorf("2.3 path: %q %v", p, err)
	}
	if out, _, code := doveadm(t, d23, "mailbox", "path", "-u", alice, "--", "-dash"); out != "" || code != 0 {
		t.Errorf("an unprefixed name: %q exit %d", out, code)
	}
	if _, err := c23.MailboxPath(bg, alice, "-dash"); err == nil {
		t.Error("MailboxPath accepted an empty answer")
	}
	search := func(d *testutil.Dovecot) int {
		_, _, code := doveadm(t, d, "search", "-u", alice, "--", "mailbox", "INBOX.Nope", "all")
		return code
	}
	if code := search(d23); code != 68 {
		t.Errorf("2.3 search of a missing name: exit %d", code)
	}
	d24 := testutil.NewDovecot(t, "2.4")
	d24.AddUser(alice, -1)
	if code := search(d24); code != 0 {
		t.Errorf("2.4 search of a missing name: exit %d", code)
	}
}

// Faults: an expunge that exits 0 and removes nothing; Error lines on
// demand with exit 0; a fault limited to a number of calls.
func TestDovecotFaults(t *testing.T) {
	d, c := newDovecot(t, "2.4")
	a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old})
	g := folderOf(t, c, "INBOX").GUID
	uid := listing(t, c, g)[0].UID
	d.Fault(dovecotmodel.Fault{Command: "expunge", Times: 1})
	if err := c.Expunge(bg, alice, g, []dovecot.Pair{{UID: uid, GUID: a}}, true, cut); err != nil {
		t.Fatal(err)
	}
	if got := d.Bases(alice, "INBOX"); len(got) != 1 {
		t.Fatalf("the silent expunge removed %v", got)
	}
	d.Fault(dovecotmodel.Fault{Command: "expunge", Run: true, Times: 1, Stderr: "doveadm(" + alice + "): Error: cmd expunge: Mailbox INBOX: Transaction commit failed"})
	if err := c.Expunge(bg, alice, g, []dovecot.Pair{{UID: uid, GUID: a}}, true, cut); err == nil || !strings.Contains(err.Error(), "Transaction commit failed") {
		t.Fatalf("an Error line with exit 0: %v", err)
	}
	if got := d.Bases(alice, "INBOX"); len(got) != 0 {
		t.Fatalf("the expunge with Run did not remove: %v", got)
	}
	if n := d.CallsTo("expunge"); n != 2 {
		t.Errorf("%d expunge calls", n)
	}
	d.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: "uid\tguid\n2\tb\n1\ta\n"})
	err := c.Fetch(bg, alice, g, []string{"uid", "guid"}, func(dovecot.Message) error { return nil })
	if err == nil || !strings.Contains(err.Error(), "uid 1 after uid 2") {
		t.Errorf("a fetch answer given out of order: %v", err)
	}
	if got := listing(t, c, g); len(got) != 0 {
		t.Errorf("the fault outlived its one call: %v", got)
	}
}

// quota get: Dovecot's columns, KiB, the name per version, and quota
// counted from maildirsize, which files written straight into the Maildir
// do not reach until a recalc (I2 6, 10).
func TestQuota(t *testing.T) {
	d, c := newDovecot(t, "2.3")
	d.Deliver(alice, "INBOX", testutil.Mail{Body: strings.Repeat("x", 4096), Received: old})
	q, err := c.QuotaGet(bg, alice)
	if err != nil {
		t.Fatal(err)
	}
	if len(q) != 2 || q[0] != (dovecot.Quota{Root: "User quota", Type: "STORAGE", Value: 4, Limit: 10240}) || q[1].Type != "MESSAGE" || q[1].Value != 1 {
		t.Fatalf("%+v", q)
	}
	d.Deliver(alice, "INBOX", testutil.Mail{Body: strings.Repeat("y", 4096), Received: old})
	if q, _ := c.QuotaGet(bg, alice); q[0].Value != 4 {
		t.Errorf("a file written straight in counted before recalc: %+v", q)
	}
	if _, _, code := doveadm(t, d, "quota", "recalc", "-u", alice); code != 0 {
		t.Fatal(code)
	}
	if q, _ := c.QuotaGet(bg, alice); q[0].Value != 8 {
		t.Errorf("after recalc: %+v", q)
	}
	d.SetUser(alice, func(u *dovecotmodel.User) { u.NoQuotaPlugin = true })
	if _, err := c.QuotaGet(bg, alice); !errors.Is(err, dovecot.ErrFatal) {
		t.Errorf("without the plugin: %v", err)
	}
}

// Every call is logged with its argument vector.
func TestDoveadmCallsAreLogged(t *testing.T) {
	d, c := newDovecot(t, "2.3")
	c.ListUTF8(bg)
	c.Status(bg, alice, []string{"messages"}, "INBOX")
	got := d.Calls()
	want := [][]string{{"config", "-h", "mailbox_list_utf8"}, {"-f", "tab", "mailbox", "status", "-u", alice, "--", "messages", "INBOX"}}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("%q", got)
	}
	if d.CallsTo("mailbox status") != 1 || d.CallsTo("config") != 1 {
		t.Errorf("counts %d %d", d.CallsTo("mailbox status"), d.CallsTo("config"))
	}
}

// Plan C7 and contract A7: a search or an expunge on a folder whose
// uidlist was lost, before any read has renumbered it, fails with exit 75
// and an "expunged" line per match and removes nothing, so an expunge
// naming the old (uid, GUID) pairs cannot reach the files under their
// stale uids. The next status shows the folder's new GUID.
func TestSearchAndExpungeOnALostUIDListRemoveNothing(t *testing.T) {
	for _, version := range []string{"2.3", "2.4"} {
		for _, cmd := range []string{"search", "expunge"} {
			t.Run(version+"/"+cmd, func(t *testing.T) {
				d, c := newDovecot(t, version)
				a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old})
				b := d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old})
				f0 := folderOf(t, c, "INBOX")
				ms := listing(t, c, f0.GUID)
				files := d.Files(alice, "INBOX")
				d.LoseUIDList(alice, "INBOX")
				args := []string{cmd, "-u", alice, "--", "mailbox-guid", f0.GUID, "("}
				for i, m := range ms {
					if i > 0 {
						args = append(args, "OR")
					}
					args = append(args, "(", "uid", strconv.FormatUint(uint64(m.UID), 10), "guid", m.GUID, ")")
				}
				args = append(args, ")", "NOT", "FLAGGED", "before", strconv.FormatInt(cut, 10))
				out, stderr, code := doveadm(t, d, args...)
				if code != 75 || out != "" || strings.Count(stderr, "Message was expunged") != 2 {
					t.Fatalf("%s on the stale index: exit %d, stdout %q, stderr %q", cmd, code, out, stderr)
				}
				if got := d.Bases(alice, "INBOX"); !reflect.DeepEqual(got, sorted(a, b)) {
					t.Errorf("INBOX holds %v after the %s", got, cmd)
				}
				for _, f := range files {
					if _, err := os.Stat(f.Path); err != nil {
						t.Errorf("%s: %v", f.Path, err)
					}
				}
				if f1 := folderOf(t, c, "INBOX"); f1.GUID == f0.GUID || f1.Messages != 2 {
					t.Errorf("status after the failed %s: %+v, before %+v", cmd, f1, f0)
				}
			})
		}
	}
}

// Contract A7: the raw "quota get" output names the quota "User quota" on
// 2.3 and "user" on 2.4, and an unset limit is "-".
func TestQuotaNamePerVersion(t *testing.T) {
	for _, v := range []struct{ version, name string }{{"2.3", "User quota"}, {"2.4", "user"}} {
		t.Run(v.version, func(t *testing.T) {
			d := testutil.NewDovecot(t, v.version)
			d.AddUser(alice, 10240)
			d.AddUser("bob@example.test", -1)
			out, _, code := doveadm(t, d, "-f", "tab", "quota", "get", "-u", alice)
			want := "Quota name\tType\tValue\tLimit\t%\n" + v.name + "\tSTORAGE\t0\t10240\t0\n" + v.name + "\tMESSAGE\t0\t-\t0\n"
			if code != 0 || out != want {
				t.Errorf("exit %d, output %q, want %q", code, out, want)
			}
			out, _, code = doveadm(t, d, "-f", "tab", "quota", "get", "-u", "bob@example.test")
			if code != 0 || !strings.Contains(out, "\n"+v.name+"\tSTORAGE\t0\t-\t0\n") {
				t.Errorf("unset limit: exit %d, output %q", code, out)
			}
		})
	}
}

// "before" matches only what was received strictly before the date and
// "since" what was received at or after it, so an expunge never removes
// a message received exactly at the cut-off.
func TestBeforeAndSinceAtTheCutOff(t *testing.T) {
	at := time.Unix(cut, 0)
	for _, v := range []struct {
		key        string
		keepsAtCut bool // the message received at the cut-off stays
	}{{"before", true}, {"since", false}} {
		t.Run(v.key, func(t *testing.T) {
			d, c := newDovecot(t, "2.4")
			atCut := d.Deliver(alice, "INBOX", testutil.Mail{Body: "at\n", Received: at})
			earlier := d.Deliver(alice, "INBOX", testutil.Mail{Body: "earlier\n", Received: at.Add(-time.Second)})
			g := folderOf(t, c, "INBOX").GUID
			if _, stderr, code := doveadm(t, d, "expunge", "-u", alice, "--", "mailbox-guid", g, v.key, strconv.FormatInt(cut, 10)); code != 0 {
				t.Fatalf("exit %d: %s", code, stderr)
			}
			want := []string{earlier}
			if v.keepsAtCut {
				want = []string{atCut}
			}
			if got := d.Bases(alice, "INBOX"); !reflect.DeepEqual(got, want) {
				t.Errorf("INBOX holds %v, want %v", got, want)
			}
		})
	}
}

// SetReceived changes the received date fetch gives for one message,
// and only for it; the message keeps its uid and GUID.
func TestSetReceivedChangesOneMessage(t *testing.T) {
	d, c := newDovecot(t, "2.3")
	a := d.Deliver(alice, "INBOX", testutil.Mail{Body: "a\n", Received: old, Flags: "S"})
	b := d.Deliver(alice, "INBOX", testutil.Mail{Body: "b\n", Received: old, Flags: "S"})
	g := folderOf(t, c, "INBOX").GUID
	before := listing(t, c, g)
	d.SetReceived(alice, "INBOX", a, old.Add(-48*time.Hour))
	after := listing(t, c, g)
	if len(before) != 2 || len(after) != 2 {
		t.Fatalf("before %+v after %+v", before, after)
	}
	for i, m := range after {
		want := old.Unix()
		if m.GUID == a {
			want = old.Add(-48 * time.Hour).Unix()
		} else if m.GUID != b {
			t.Errorf("message %+v", m)
		}
		if m.Received != want || m.UID != before[i].UID || m.GUID != before[i].GUID {
			t.Errorf("message %+v, was %+v; want received %d", m, before[i], want)
		}
	}
}
