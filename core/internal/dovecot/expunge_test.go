package dovecot

import (
	"context"
	"fmt"
	"os"
	"strings"
	"testing"
)

var pairs3 = []Pair{
	{101, "1678874400.M1P100.lab.example.test,S=180"},
	{102, "1717243200.M2P100.lab.example.test,S=192"},
	{105, "1762385400.M3P100.lab.example.test"},
}

// The form of plan 5.3 R6e, token by token (checked on Dovecot 2.3.19.1:
// one pair alone in one pair of parentheses, several each in their own
// and joined by OR inside an outer pair).
func TestExpungeArgv(t *testing.T) {
	f := newFake(t)
	if err := f.c.Expunge(bg, alice, inboxG, pairs3, true, 1730000000); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "expunge", "-u", alice, "--", "mailbox-guid", inboxG,
		"(", "(", "uid", "101", "guid", pairs3[0].GUID, ")", "OR", "(", "uid", "102", "guid", pairs3[1].GUID, ")", "OR", "(", "uid", "105", "guid", pairs3[2].GUID, ")", ")",
		"NOT", "FLAGGED", "before", "1730000000")
	if err := f.c.Expunge(bg, alice, inboxG, pairs3[:1], false, 1730000000); err != nil {
		t.Fatal(err)
	}
	sameArgv(t, f.argv(), "expunge", "-u", alice, "--", "mailbox-guid", inboxG, "(", "uid", "101", "guid", pairs3[0].GUID, ")", "before", "1730000000")
}

// The reviewer's attacks: no form without a folder GUID, a date only as
// unix seconds and always present, never more than the batch.
func TestExpungeRefusals(t *testing.T) {
	f := newFake(t)
	f.c.ExpungeBatch = 3
	four := append(append([]Pair{}, pairs3...), Pair{106, "x"})
	for name, call := range map[string]func() error{
		"no pairs":         func() error { return f.c.Expunge(bg, alice, inboxG, nil, true, 1) },
		"over the batch":   func() error { return f.c.Expunge(bg, alice, inboxG, four, true, 1730000000) },
		"no folder GUID":   func() error { return f.c.Expunge(bg, alice, "", pairs3, true, 1730000000) },
		"a folder name":    func() error { return f.c.Expunge(bg, alice, "INBOX.Sent", pairs3, true, 1730000000) },
		"no date":          func() error { return f.c.Expunge(bg, alice, inboxG, pairs3, true, 0) },
		"negative date":    func() error { return f.c.Expunge(bg, alice, inboxG, pairs3, true, -1) },
		"uid 0":            func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{0, "a"}}, true, 1730000000) },
		"uid twice":        func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{1, "a"}, {1, "b"}}, true, 1730000000) },
		"empty guid":       func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{1, ""}}, true, 1730000000) },
		"guid parenthesis": func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{1, ")"}}, true, 1730000000) },
		"guid space":       func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{1, "a OR all"}}, true, 1730000000) },
		"guid control":     func() error { return f.c.Expunge(bg, alice, inboxG, []Pair{{1, "a\nb"}}, true, 1730000000) },
		"login as option":  func() error { return f.c.Expunge(bg, "-A", inboxG, pairs3, true, 1730000000) },
	} {
		if err := call(); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
	if f.ran() {
		t.Errorf("doveadm ran: %q", f.argv())
	}
}

// The default batch is 500, the largest allowed 2,000, and 64 KiB of
// arguments is a limit of its own.
func TestExpungeBatchAndArgvLimits(t *testing.T) {
	many := func(n, guidLen int) []Pair {
		p := make([]Pair, n)
		for i := range p {
			g := fmt.Sprintf("%d.M%dP1.example.test", 1700000000+i, i)
			if len(g) < guidLen {
				g += strings.Repeat("x", guidLen-len(g))
			}
			p[i] = Pair{uint32(i + 1), g}
		}
		return p
	}
	f := newFake(t)
	if err := f.c.Expunge(bg, alice, inboxG, many(500, 40), true, 1730000000); err != nil {
		t.Errorf("500 pairs: %v", err)
	}
	if err := f.c.Expunge(bg, alice, inboxG, many(501, 40), true, 1730000000); err == nil {
		t.Error("501 pairs accepted with the default batch")
	}
	f.c.ExpungeBatch = 5000
	if err := f.c.Expunge(bg, alice, inboxG, many(2001, 10), true, 1730000000); err == nil {
		t.Error("2,001 pairs accepted")
	}
	f.c.ExpungeBatch = 2000
	os.Remove(f.args)
	if err := f.c.Expunge(bg, alice, inboxG, many(1000, 60), true, 1730000000); err == nil || !strings.Contains(err.Error(), "more than 65536") {
		t.Errorf("1,000 pairs of 60-byte GUIDs: %v", err)
	}
	if f.ran() {
		t.Error("doveadm ran for an argument vector over 64 KiB")
	}
}

// A stop of the run does not interrupt an expunge: it runs on a context
// that ignores cancellation.
func TestExpungeIgnoresCancellation(t *testing.T) {
	f := newFake(t)
	ctx, cancel := context.WithCancel(bg)
	cancel()
	if err := f.c.Expunge(ctx, alice, inboxG, pairs3, true, 1730000000); err != nil {
		t.Fatal(err)
	}
	if !f.ran() {
		t.Error("a cancelled context stopped the expunge")
	}
}

// Exit 0 with an Error: line fails the call; a warning does not.
func TestExpungeReadsStderr(t *testing.T) {
	f := newFake(t)
	f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test): Error: Mailbox INBOX: Transaction commit failed"
	if err := f.c.Expunge(bg, alice, inboxG, pairs3, true, 1730000000); err == nil || !strings.Contains(err.Error(), "reported errors despite exit 0") {
		t.Errorf("err = %v", err)
	}
	f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test): Warning: something"
	if err := f.c.Expunge(bg, alice, inboxG, pairs3, true, 1730000000); err != nil {
		t.Errorf("err = %v", err)
	}
}
