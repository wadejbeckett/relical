package dovecot

import (
	"context"
	"errors"
	"fmt"
	"reflect"
	"strings"
	"testing"
	"time"
)

var bg = context.Background()

const (
	alice   = "alice@example.test"
	inboxG  = "d588773410aced6ade0d0000d23dd890"
	sentG24 = "72ec6d1c11aced6a721000006811dde9"
)

// Status: the 0.2.1 form, fields as one argument after "--", masks after
// them, columns read by the header whatever their order.
func TestStatusOfEveryFolder(t *testing.T) {
	f := newFake(t)
	f.out("status-24-folders.tab")
	got, err := f.c.Status(bg, alice, []string{"guid", "uidvalidity", "uidnext", "messages", "vsize"}, Masks("INBOX.")...)
	if err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "-f", "tab", "mailbox", "status", "-u", alice, "--", "guid uidvalidity uidnext messages vsize", "INBOX", "INBOX.*")
	want := []Folder{
		{Name: "INBOX", GUID: "70ec6d1c11aced6a721000006811dde9", UIDValidity: 1793960977, UIDNext: 6, Messages: 5, VSize: 1010},
		{Name: "INBOX.-dash", GUID: "8032b92011aced6a771000006811dde9", UIDValidity: 1793960986, UIDNext: 5, Messages: 4, VSize: 811},
		{Name: "INBOX.Träger", GUID: "984e0d2011aced6a761000006811dde9", UIDValidity: 1793960985, UIDNext: 6, Messages: 5, VSize: 1040},
		{Name: "INBOX.My Folder", GUID: "d011681f11aced6a751000006811dde9", UIDValidity: 1793960984, UIDNext: 5, Messages: 4, VSize: 859},
		{Name: "INBOX.Work.Projects", GUID: "d04aa31e11aced6a741000006811dde9", UIDValidity: 1793960983, UIDNext: 7, Messages: 6, VSize: 1326},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("got  %+v\nwant %+v", got, want)
	}
}

// The restore's form: messages of a target and everything below it.
func TestStatusOfARestoreTarget(t *testing.T) {
	f := newFake(t)
	f.out("status-24-all.tab")
	got, err := f.c.Status(bg, alice, []string{"messages", "highestmodseq"}, "Restored 2026-10-15 fedcba98*")
	if err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "-f", "tab", "mailbox", "status", "-u", alice, "--", "messages highestmodseq", "Restored 2026-10-15 fedcba98*")
	if len(got) != 1 || got[0] != (Folder{Name: "INBOX", Messages: 5, HighestModseq: 4}) {
		t.Errorf("%+v", got)
	}
}

// A header with no rows (a pattern that matches nothing) and no answer at
// all both give no folders.
func TestStatusWithNoRows(t *testing.T) {
	for _, out := range []string{"status-24-star.tab", ""} {
		f := newFake(t)
		f.out(out)
		got, err := f.c.Status(bg, alice, []string{"guid", "messages"}, "*")
		if err != nil || len(got) != 0 {
			t.Errorf("%q: %v %v", out, got, err)
		}
	}
}

// Answers that cannot be read fail the call, never pass as an empty list.
func TestStatusRefusesWhatItCannotRead(t *testing.T) {
	for name, out := range map[string]string{
		"no header":         "INBOX messages=1\n",
		"column missing":    "mailbox\tguid\nINBOX\t70ec6d1c11aced6a721000006811dde9\n",
		"no mailbox column": "messages\tguid\n5\t70ec6d1c11aced6a721000006811dde9\n",
		"short line":        "mailbox\tmessages\nINBOX\t5\nINBOX.Sent\n",
		"long line":         "mailbox\tmessages\nINBOX\t5\tx\n",
		"not a number":      "mailbox\tmessages\nINBOX\t-5\n",
		"empty number":      "mailbox\tmessages\nINBOX\t\n",
		"no name":           "mailbox\tmessages\n\t5\n",
		"bad guid":          "mailbox\tmessages\tguid\nINBOX\t5\t70EC6D1C11ACED6A721000006811DDE9\n",
		"uidvalidity > 32b": "mailbox\tmessages\tuidvalidity\nINBOX\t5\t4294967296\n",
	} {
		f := newFake(t)
		f.out(out)
		fields := []string{"messages"}
		if strings.Contains(out, "guid") {
			fields = append(fields, "guid")
		}
		if strings.Contains(out, "uidvalidity") {
			fields = append(fields, "uidvalidity")
		}
		_, err := f.c.Status(bg, alice, fields, "INBOX*")
		if err == nil || !strings.Contains(err.Error(), "doveadm mailbox status for "+alice) {
			t.Errorf("%s: err = %v", name, err)
		}
	}
}

func TestStatusRefusesBadRequests(t *testing.T) {
	f := newFake(t)
	for name, call := range map[string]func() error{
		"no fields":     func() error { _, err := f.c.Status(bg, alice, nil, "INBOX"); return err },
		"unknown field": func() error { _, err := f.c.Status(bg, alice, []string{"date.saved"}, "INBOX"); return err },
		"no masks":      func() error { _, err := f.c.Status(bg, alice, []string{"messages"}); return err },
		"empty mask":    func() error { _, err := f.c.Status(bg, alice, []string{"messages"}, ""); return err },
		"control mask":  func() error { _, err := f.c.Status(bg, alice, []string{"messages"}, "INBOX.\n"); return err },
		"login option":  func() error { _, err := f.c.Status(bg, "-x", []string{"messages"}, "INBOX"); return err },
		"login empty":   func() error { _, err := f.c.Status(bg, "", []string{"messages"}, "INBOX"); return err },
		"login space":   func() error { _, err := f.c.Status(bg, "a b@example.test", []string{"messages"}, "INBOX"); return err },
		"login newline": func() error { _, err := f.c.Status(bg, "a\n@example.test", []string{"messages"}, "INBOX"); return err },
	} {
		if err := call(); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
	if f.ran() {
		t.Errorf("doveadm ran: %q", f.argv())
	}
	// A folder named that does not exist: exit 68 on both versions.
	f.c.Env["FAKE_EXIT"] = "68"
	f.out("mailbox\tmessages\n")
	if _, err := f.c.Status(bg, alice, []string{"messages"}, "INBOX.NoSuch"); !errors.Is(err, ErrNoMailbox) {
		t.Errorf("err = %v", err)
	}
}

func TestMasksAndBelow(t *testing.T) {
	for prefix, want := range map[string][]string{"INBOX.": {"INBOX", "INBOX.*"}, "INBOX/": {"INBOX", "INBOX/*"}, "": {"*"}} {
		if got := Masks(prefix); !reflect.DeepEqual(got, want) {
			t.Errorf("Masks(%q) = %q", prefix, got)
		}
	}
	for _, c := range []struct{ name, sep, rest string }{
		{"T.Sent", ".", "Sent"}, {"T/Work/Projects", "/", "Work/Projects"}, {"T.Work.Projects", ".", "Work.Projects"},
		{"T", "", ""}, {"T.", "", ""}, {"TX.Sent", "", ""}, {"Other.T.Sent", "", ""},
	} {
		sep, rest, ok := Below("T", c.name)
		if ok != (c.sep != "") || sep != c.sep || rest != c.rest {
			t.Errorf("Below(T, %q) = %q %q %v", c.name, sep, rest, ok)
		}
	}
}

// Fetch: the folder is always named by its GUID, then "all"; rows in
// Dovecot's column order are read by the header (2.3 and 2.4 answers).
func TestFetchReadsTheLabAnswers(t *testing.T) {
	f := newFake(t)
	f.out("fetch-23-inbox.tab")
	var got []Message
	fields := []string{"uid", "guid", "flags", "size.physical", "date.received.unixtime"}
	if err := f.c.Fetch(bg, alice, inboxG, fields, func(m Message) error { got = append(got, m); return nil }); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "-f", "tab", "fetch", "-u", alice, "uid guid flags size.physical date.received.unixtime", "--", "mailbox-guid", inboxG, "all")
	if len(got) != 5 {
		t.Fatalf("%d rows", len(got))
	}
	want3 := Message{UID: 3, GUID: "1717243200.M2P100.lab.example.test,S=192", Flags: []string{`\Flagged`, `\Seen`, `\Recent`, "$Important"}, Size: 192, Received: 1717243200}
	if !reflect.DeepEqual(got[2], want3) || !got[2].Flagged() || got[1].Flagged() {
		t.Errorf("row 3 %+v", got[2])
	}
	if got[3].GUID != "1762385400.M3P100.lab.example.test" || got[0].Received != 1793960977 {
		t.Errorf("%+v", got)
	}

	f = newFake(t)
	f.out("fetch-24-sent.tab")
	got = nil
	if err := f.c.Fetch(bg, alice, sentG24, []string{"uid", "guid", "flags", "date.received.unixtime"}, func(m Message) error { got = append(got, m); return nil }); err != nil {
		t.Fatal(err)
	}
	if len(got) != 4 || got[1].UID != 2 || !got[1].Flagged() || got[3].GUID != "1762389000.M8P100.lab.example.test,S=207" || got[3].Received != 1762389000 {
		t.Errorf("%+v", got)
	}
}

// Fetch reads storageid, the Maildir base name of the message's file.
// The answer is Dovecot 2.3's after a move (C18 e2e): the moved message
// keeps its GUID under a file name that is not that GUID.
func TestFetchReadsTheStorageID(t *testing.T) {
	f := newFake(t)
	f.out("uid\tguid\tstorageid\n2\t1724964788.M10P1.e2e\t1724964788.M10P1.e2e\n" +
		"3\t1759524788.M8P1.e2e\t1794084868.M338557P1142.host.example.test,S=98,W=103\n")
	var got []Message
	if err := f.c.Fetch(bg, alice, inboxG, []string{"uid", "guid", "storageid"}, func(m Message) error { got = append(got, m); return nil }); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "-f", "tab", "fetch", "-u", alice, "uid guid storageid", "--", "mailbox-guid", inboxG, "all")
	want := []Message{{UID: 2, GUID: "1724964788.M10P1.e2e", StorageID: "1724964788.M10P1.e2e"},
		{UID: 3, GUID: "1759524788.M8P1.e2e", StorageID: "1794084868.M338557P1142.host.example.test,S=98,W=103"}}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("got %+v", got)
	}
	for name, out := range map[string]string{
		"storageid with slash": "uid\tguid\tstorageid\n1\ta\t../x\n",
		"storageid empty":      "uid\tguid\tstorageid\n1\ta\t\n",
		"storageid control":    "uid\tguid\tstorageid\n1\ta\tb\x01c\n",
		"no storageid column":  "uid\tguid\n1\ta\n",
	} {
		f := newFake(t)
		f.out(out)
		err := f.c.Fetch(bg, alice, inboxG, []string{"uid", "guid", "storageid"}, func(Message) error { return nil })
		if err == nil || !strings.Contains(err.Error(), "doveadm fetch for "+alice) {
			t.Errorf("%s: err = %v", name, err)
		}
	}
}

func TestFetchRefusesWhatItCannotTrust(t *testing.T) {
	for name, out := range map[string]string{
		"uid not ascending": "uid\tguid\n1\ta\n3\tb\n2\tc\n",
		"uid repeated":      "uid\tguid\n1\ta\n1\tb\n",
		"uid zero":          "uid\tguid\n0\ta\n",
		"uid not a number":  "uid\tguid\nx\ta\n",
		"guid with slash":   "uid\tguid\n1\t../x\n",
		"guid empty":        "uid\tguid\n1\t\n",
		"guid control":      "uid\tguid\n1\ta\x01b\n",
		"no guid column":    "uid\tflags\n1\t\\Seen\n",
		"short row":         "uid\tguid\n1\n",
	} {
		f := newFake(t)
		f.out(out)
		var n int
		err := f.c.Fetch(bg, alice, inboxG, []string{"uid", "guid"}, func(Message) error { n++; return nil })
		if err == nil || !strings.Contains(err.Error(), "doveadm fetch for "+alice) {
			t.Errorf("%s: err = %v", name, err)
		}
	}
}

// The reviewer's attack: a query without a mailbox key. Fetch has no form
// without a folder GUID, and refuses a GUID that is not one.
func TestFetchAlwaysNamesTheFolder(t *testing.T) {
	f := newFake(t)
	for _, g := range []string{"", "all", "INBOX", "0123456789abcdef0123456789abcde", inboxG + " uid 1", strings.ToUpper(inboxG)} {
		if err := f.c.Fetch(bg, alice, g, []string{"uid"}, func(Message) error { return nil }); err == nil {
			t.Errorf("folder GUID %q accepted", g)
		}
	}
	for _, fields := range [][]string{{"guid"}, {"uid", "date.saved.unixtime"}, {"uid", "hdr.subject"}} {
		if err := f.c.Fetch(bg, alice, inboxG, fields, func(Message) error { return nil }); err == nil {
			t.Errorf("fields %q accepted", fields)
		}
	}
	if f.ran() {
		t.Errorf("doveadm ran: %q", f.argv())
	}
	// Exit 75 (vanished messages) after some rows is ErrFatal.
	f.out("uid\n1\n")
	f.c.Env["FAKE_EXIT"] = "75"
	f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test): Error: cmd fetch: fetch(guid) failed for box=INBOX uid=2: Message was expunged"
	if err := f.c.Fetch(bg, alice, inboxG, []string{"uid"}, func(Message) error { return nil }); !errors.Is(err, ErrFatal) {
		t.Errorf("err = %v", err)
	}
}

func TestMailboxPath(t *testing.T) {
	f := newFake(t)
	f.out("/var/qmail/mailnames/example.test/alice/Maildir/.Träger\n")
	p, err := f.c.MailboxPath(bg, alice, "INBOX.Träger")
	if err != nil || p != "/var/qmail/mailnames/example.test/alice/Maildir/.Träger" {
		t.Fatalf("%q %v", p, err)
	}
	sameArgv(t, f.argv(), "mailbox", "path", "-u", alice, "--", "INBOX.Träger")
	// "-dash" without the prefix: Dovecot prints nothing (lab Q2).
	for _, out := range []string{"", "\n", "relative/Maildir\n", "/a/../b\n", "/a\n/b\n"} {
		f.out(out)
		if p, err := f.c.MailboxPath(bg, alice, "-dash"); err == nil {
			t.Errorf("answer %q gave %q", out, p)
		}
	}
	f.out("")
	f.c.Env["FAKE_EXIT"] = "67"
	if _, err := f.c.MailboxPath(bg, alice, "INBOX"); !errors.Is(err, ErrNoUser) {
		t.Errorf("err = %v", err)
	}
}

// ListUTF8: only the exact answer yes counts; a failure is an error, never false.
func TestListUTF8(t *testing.T) {
	for out, want := range map[string]bool{"yes\n": true, "yes": true, "\n": false, "": false, "no\n": false, "YES\n": false, "yes please\n": false} {
		f := newFake(t)
		f.out(out)
		got, err := f.c.ListUTF8(bg)
		if err != nil || got != want {
			t.Errorf("%q: %v %v", out, got, err)
		}
		sameArgv(t, f.argv(), "config", "-h", "mailbox_list_utf8")
	}
	f := newFake(t)
	f.out("yes\n")
	f.c.Env["FAKE_EXIT"] = "89"
	if got, err := f.c.ListUTF8(bg); err == nil || got {
		t.Errorf("a failed doveadm config gave %v %v", got, err)
	}
}

func TestImportArgv(t *testing.T) {
	src := "/var/lib/relical/restore/run-1/var/qmail/mailnames/example.test/alice/Maildir"
	for _, c := range []struct {
		im   Import
		want []string
	}{
		{Import{Login: alice, Source: src, Target: "INBOX.Restored 2026-10-15 fedcba98"},
			[]string{"import", "-s", "-u", alice, "--", "maildir:" + src, "INBOX.Restored 2026-10-15 fedcba98", "all"}},
		{Import{Login: alice, Source: src, Target: "INBOX.R", UTF8: true},
			[]string{"import", "-s", "-u", alice, "-p", "mailbox_list_utf8=yes", "--", "maildir:" + src, "INBOX.R", "all"}},
		{Import{Login: alice, Source: src, Target: "INBOX.R", Folder: "-dash"},
			[]string{"import", "-s", "-u", alice, "--", "maildir:" + src, "INBOX.R", "mailbox", "-dash"}},
		{Import{Login: alice, Source: src, Target: "INBOX.R", UTF8: true, Folder: "Träger", Since: 1704067200, Before: 1735689600},
			[]string{"import", "-s", "-u", alice, "-p", "mailbox_list_utf8=yes", "--", "maildir:" + src, "INBOX.R", "mailbox", "Träger", "since", "1704067200", "before", "1735689600"}},
		{Import{Login: alice, Source: src, Target: "INBOX.R", Before: 1735689600},
			[]string{"import", "-s", "-u", alice, "--", "maildir:" + src, "INBOX.R", "before", "1735689600"}},
	} {
		f := newFake(t)
		if err := f.c.Import(bg, c.im); err != nil {
			t.Fatal(err)
		}
		sameArgv(t, f.argv(), c.want...)
	}
}

func TestImportRefusals(t *testing.T) {
	f := newFake(t)
	for _, im := range []Import{
		{Login: alice, Source: "/stage/Maildir:INDEX=MEMORY", Target: "INBOX.R"},
		{Login: alice, Source: "stage/Maildir", Target: "INBOX.R"},
		{Login: alice, Source: "/stage/../Maildir", Target: "INBOX.R"},
		{Login: alice, Source: "/stage/Maildir", Target: ""},
		{Login: alice, Source: "/stage/Maildir", Target: "INBOX.R\n"},
		{Login: alice, Source: "/stage/Maildir", Target: "INBOX.R", Folder: "a\tb"},
		{Login: alice, Source: "/stage/Maildir", Target: "INBOX.R", Since: -1},
		{Login: alice, Source: "/stage/Maildir", Target: "INBOX.R", Since: 20, Before: 10},
		{Login: "-x", Source: "/stage/Maildir", Target: "INBOX.R"},
	} {
		if err := f.c.Import(bg, im); err == nil {
			t.Errorf("%+v accepted", im)
		}
	}
	if f.ran() {
		t.Errorf("doveadm ran: %q", f.argv())
	}
}

// Exit 0 with an error line about the stage fails; other error lines do not.
func TestImportReadsStderr(t *testing.T) {
	im := Import{Login: alice, Source: "/stage/run-1/Maildir", Target: "INBOX.R", ErrorScope: "/stage/run-1"}
	f := newFake(t)
	f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test)<1><x>: Error: opendir(/stage/run-1/Maildir) failed: Permission denied"
	if err := f.c.Import(bg, im); err == nil || !strings.Contains(err.Error(), "reported errors reading the restored copy despite exit 0: doveadm(alice@example.test)<1><x>: Error: opendir(") {
		t.Errorf("err = %v", err)
	}
	f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test)<1><x>: Error: Mailbox INBOX: Deleting corrupted cache: File too small\nWarning: Fixed a duplicate"
	if err := f.c.Import(bg, im); err != nil {
		t.Errorf("err = %v", err)
	}
	f.c.Env["FAKE_ERR"] = "Error: x /stage/run-1/y"
	im.ErrorScope = ""
	if err := f.c.Import(bg, im); err != nil {
		t.Errorf("a line outside the source failed the import: %v", err)
	}
	delete(f.c.Env, "FAKE_ERR")
	f.errFile(strings.Repeat("Warning: Fixed a duplicate\n", maxStderr/20))
	if err := f.c.Import(bg, im); err == nil || !strings.Contains(err.Error(), "could not all be read") {
		t.Errorf("err = %v", err)
	}
}

func TestMailboxDelete(t *testing.T) {
	f := newFake(t)
	if err := f.c.MailboxDelete(bg, alice, "-Restored"); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "mailbox", "delete", "-r", "-s", "-u", alice, "--", "-Restored")
	f.c.Env["FAKE_EXIT"] = "68"
	if err := f.c.MailboxDelete(bg, alice, "INBOX.R"); !errors.Is(err, ErrNoMailbox) {
		t.Errorf("err = %v", err)
	}
}

func TestListArgv(t *testing.T) {
	f := newFake(t)
	f.out("INBOX\nINBOX.Sent\n")
	var got []string
	if err := f.c.List(bg, alice, func(n string) error { got = append(got, n); return nil }); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "mailbox", "list", "-u", alice)
	if fmt.Sprint(got) != "[INBOX INBOX.Sent]" {
		t.Errorf("%q", got)
	}
	stop := errors.New("found")
	if err := f.c.List(bg, alice, func(string) error { return stop }); err != stop {
		t.Errorf("err = %v", err)
	}
}

func TestQuotaGet(t *testing.T) {
	f := newFake(t)
	f.out("quota-23.tab")
	q, err := f.c.QuotaGet(bg, alice)
	if err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "-f", "tab", "quota", "get", "-u", alice)
	want := []Quota{{Root: "User quota", Type: "STORAGE", Value: 1, Limit: 1048576}, {Root: "User quota", Type: "MESSAGE", Value: 1, Limit: -1}}
	if !reflect.DeepEqual(q, want) {
		t.Errorf("%+v", q)
	}
	if left, ok := StorageLeft(q); !ok || left != (1048576-1)*1024 {
		t.Errorf("%d %v", left, ok)
	}
	f.out("quota-23-unlimited.tab")
	q, err = f.c.QuotaGet(bg, alice)
	if _, ok := StorageLeft(q); err != nil || ok {
		t.Errorf("unlimited: %+v %v", q, err)
	}
	if left, ok := StorageLeft([]Quota{{Type: "STORAGE", Value: 10, Limit: 8}, {Type: "STORAGE", Value: 1, Limit: 100}}); !ok || left != 0 {
		t.Errorf("over quota: %d %v", left, ok)
	}
	for _, out := range []string{"Quota name\tType\tValue\tLimit\t%\nUser quota\tSTORAGE\tx\t1\t0\n", "Quota name\tType\tValue\tLimit\t%\nUser quota\tSTORAGE\t1\t1.5\t0\n", "root\ttype\tvalue\n"} {
		f.out(out)
		if q, err := f.c.QuotaGet(bg, alice); err == nil {
			t.Errorf("%q gave %+v", out, q)
		}
	}
	// A user that does not exist: header, exit 67.
	f.out("Quota name\tType\tValue\tLimit\t%\n")
	f.c.Env["FAKE_EXIT"] = "67"
	if _, err := f.c.QuotaGet(bg, "nobody@example.test"); !errors.Is(err, ErrNoUser) {
		t.Errorf("err = %v", err)
	}
}

// An import takes its own deadline: none when negative, so a long copy
// is not cut off by the client's bound for stalls.
func TestImportDeadline(t *testing.T) {
	im := Import{Login: alice, Source: "/stage/Maildir", Target: "INBOX.R"}
	f := newFake(t)
	f.c.Timeout = 200 * time.Millisecond
	f.c.Env["FAKE_SLEEP"] = "1"
	if err := f.c.Import(bg, im); !errors.Is(err, ErrTimeout) {
		t.Errorf("the client's deadline: %v", err)
	}
	im.Deadline = -1
	if err := f.c.Import(bg, im); err != nil {
		t.Errorf("no deadline: %v", err)
	}
	im.Deadline = 100 * time.Millisecond
	f.c.Timeout = time.Minute
	if err := f.c.Import(bg, im); !errors.Is(err, ErrTimeout) || !strings.Contains(err.Error(), "within 100ms") {
		t.Errorf("its own deadline: %v", err)
	}
}
