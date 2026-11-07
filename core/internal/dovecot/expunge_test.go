package dovecot

import (
	"context"
	"errors"
	"fmt"
	"math/rand"
	"os"
	"strings"
	"testing"
	"time"
)

var pairs3 = []Pair{
	{101, "1678874400.M1P100.lab.example.test,S=180"},
	{102, "1717243200.M2P100.lab.example.test,S=192"},
	{105, "1762385400.M3P100.lab.example.test"},
}

// The form of plan 5.3 R6e, token by token, as task I2 pinned it on
// Dovecot 2.3 and 2.4 (docs/contract/0.3.0-pinned-dovecot.md, entries 1
// and 3): every pair in its own parentheses, joined by OR, inside an
// outer pair, one pair alone included.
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
	sameArgv(t, f.argv(), "expunge", "-u", alice, "--", "mailbox-guid", inboxG, "(", "(", "uid", "101", "guid", pairs3[0].GUID, ")", ")", "before", "1730000000")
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

// The expunge ignores the run's cancellation, so the client's deadline
// is its only bound: a doveadm stalled on a held lock is still stopped
// with SIGTERM and reported as a timeout, even when the caller's context
// is already cancelled.
func TestExpungeHasADeadline(t *testing.T) {
	f := newFake(t)
	f.c.Timeout = 300 * time.Millisecond
	f.c.Env["FAKE_SLEEP"] = "30"
	ctx, cancel := context.WithCancel(bg)
	cancel()
	start := time.Now()
	err := f.c.Expunge(ctx, alice, inboxG, pairs3, true, 1730000000)
	if !errors.Is(err, ErrTimeout) {
		t.Fatalf("err = %v", err)
	}
	if d := time.Since(start); d > 10*time.Second {
		t.Errorf("took %s", d)
	}
	if _, err := os.Stat(f.args + ".term"); err != nil {
		t.Error("doveadm was not sent SIGTERM")
	}
}

// Exit 0 with more stderr than can be read fails the call: an Error:
// line could be in the part that was not kept.
func TestExpungeRefusesUnreadStderr(t *testing.T) {
	f := newFake(t)
	line := "doveadm(alice@example.test): Warning: something\n"
	f.errFile(strings.Repeat(line, maxStderr/len(line)+2))
	err := f.c.Expunge(bg, alice, inboxG, pairs3, true, 1730000000)
	if err == nil || !strings.Contains(err.Error(), "could not all be read") {
		t.Fatalf("err = %v", err)
	}
}

// ExpungeBatches splits pairs into batches that keep both the client's
// batch and the 64 KiB of arguments, so Expunge never refuses one of
// them, even for Maildir GUIDs carrying a long host name.
func TestExpungeBatchesFitTheLimits(t *testing.T) {
	long := func(n, guidLen int) []Pair {
		p := make([]Pair, n)
		for i := range p {
			g := fmt.Sprintf("%d.M%dP1.", 1700000000+i, i)
			g += strings.Repeat("h", guidLen-len(g)-len(".example.test")) + ".example.test"
			p[i] = Pair{uint32(4000000000 + i), g}
		}
		return p
	}
	for _, tc := range []struct {
		batch, n, guidLen int
	}{
		{0, 500, 90}, {0, 1234, 130}, {2000, 2000, 90}, {2000, 4001, 40}, {3, 7, 50}, {0, 1, 200},
	} {
		f := newFake(t)
		f.c.ExpungeBatch = tc.batch
		pairs := long(tc.n, tc.guidLen)
		batches, err := f.c.ExpungeBatches(alice, inboxG, pairs)
		if err != nil {
			t.Fatalf("%+v: %v", tc, err)
		}
		var joined []Pair
		limit := tc.batch
		if limit == 0 {
			limit = DefaultExpungeBatch
		}
		for _, b := range batches {
			if len(b) == 0 || len(b) > limit {
				t.Errorf("%+v: a batch of %d", tc, len(b))
			}
			if err := f.c.Expunge(bg, alice, inboxG, b, true, 1<<62); err != nil {
				t.Errorf("%+v: Expunge refused a batch it was given: %v", tc, err)
			}
			joined = append(joined, b...)
		}
		if len(joined) != len(pairs) {
			t.Fatalf("%+v: %d pairs in the batches, %d given", tc, len(joined), len(pairs))
		}
		for i := range pairs {
			if joined[i] != pairs[i] {
				t.Fatalf("%+v: pair %d is %v, not %v", tc, i, joined[i], pairs[i])
			}
		}
		if tc.guidLen == 130 && len(batches) < 3 {
			t.Errorf("%+v: %d batches: 130-byte GUIDs do not fit 500 to 64 KiB", tc, len(batches))
		}
	}
	// 500 pairs of 120-byte GUIDs do not fit 64 KiB at the default batch:
	// Expunge refuses them whole, and the helper splits them.
	f := newFake(t)
	if err := f.c.Expunge(bg, alice, inboxG, long(500, 120), true, 1730000000); err == nil {
		t.Error("500 pairs of 120-byte GUIDs accepted in one expunge")
	}
	if b, err := f.c.ExpungeBatches(alice, inboxG, long(500, 120)); err != nil || len(b) != 2 {
		t.Errorf("500 pairs of 120-byte GUIDs: %d batches, %v", len(b), err)
	}
}

// ExpungeBatches refuses what Expunge would refuse, before any batch.
func TestExpungeBatchesRefusals(t *testing.T) {
	f := newFake(t)
	for name, call := range map[string]func() error{
		"no pairs":        func() error { _, err := f.c.ExpungeBatches(alice, inboxG, nil); return err },
		"no folder GUID":  func() error { _, err := f.c.ExpungeBatches(alice, "", pairs3); return err },
		"login as option": func() error { _, err := f.c.ExpungeBatches("-A", inboxG, pairs3); return err },
		"uid 0":           func() error { _, err := f.c.ExpungeBatches(alice, inboxG, []Pair{{0, "a"}}); return err },
		"bad guid":        func() error { _, err := f.c.ExpungeBatches(alice, inboxG, []Pair{{1, "a b"}}); return err },
		"uid twice apart": func() error {
			p := make([]Pair, 0, 600)
			for i := 1; i <= 600; i++ {
				p = append(p, Pair{uint32(i), "g"})
			}
			p = append(p, Pair{1, "h"})
			_, err := f.c.ExpungeBatches(alice, inboxG, p)
			return err
		},
		"one pair over 64 KiB": func() error {
			_, err := f.c.ExpungeBatches(alice, inboxG, []Pair{{1, strings.Repeat("g", maxExpungeArgv)}})
			return err
		},
	} {
		if err := call(); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
	if f.ran() {
		t.Errorf("doveadm ran: %q", f.argv())
	}
}

// Property: whatever the GUID lengths and the batch size, every batch
// ExpungeBatches makes builds an argument vector under 64 KiB, and the
// batches hold every pair once, in order (plan 9.1).
func TestExpungeBatchesArgvProperty(t *testing.T) {
	rnd := rand.New(rand.NewSource(20261106))
	for i := 0; i < 200; i++ {
		n := 1 + rnd.Intn(3000)
		batch := rnd.Intn(MaxExpungeBatch + 1)
		pairs := make([]Pair, n)
		for j := range pairs {
			l := 1 + rnd.Intn(240)
			b := make([]byte, l)
			for k := range b {
				b[k] = "abcdefghijklmnopqrstuvwxyz0123456789.,=MPS"[rnd.Intn(42)]
			}
			pairs[j] = Pair{UID: uint32(1 + j + rnd.Intn(1000)*n), GUID: string(b)}
		}
		seen := map[uint32]bool{}
		uniq := pairs[:0]
		for _, p := range pairs {
			if !seen[p.UID] {
				seen[p.UID] = true
				uniq = append(uniq, p)
			}
		}
		c := &Client{ExpungeBatch: batch}
		batches, err := c.ExpungeBatches(alice, inboxG, uniq)
		if err != nil {
			t.Fatalf("case %d: %v", i, err)
		}
		k := 0
		for _, b := range batches {
			args, err := expungeArgs(alice, inboxG, b, rnd.Intn(2) == 0, 1<<40+int64(rnd.Intn(1<<30)), c.expungeBatch())
			if err != nil {
				t.Fatalf("case %d: a batch of %d pairs: %v", i, len(b), err)
			}
			size := 0
			for _, a := range args {
				size += len(a) + 1
			}
			if size >= 64*1024 {
				t.Fatalf("case %d: a batch of %d pairs needs %d bytes", i, len(b), size)
			}
			for _, p := range b {
				if uniq[k] != p {
					t.Fatalf("case %d: pair %d out of order", i, k)
				}
				k++
			}
		}
		if k != len(uniq) {
			t.Fatalf("case %d: %d of %d pairs batched", i, k, len(uniq))
		}
	}
}
