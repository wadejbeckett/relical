package job

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

// The lock of a mailbox is <state_dir>/locks/mbox-<first 16 hex digits
// of sha256(login)>.lock (plan 3.5), so every command that writes into
// the mailbox, whichever package it is in, meets the same file.
func TestMailboxLockPath(t *testing.T) {
	dir := t.TempDir()
	sum := sha256.Sum256([]byte("alice@example.test"))
	want := filepath.Join(dir, "locks", "mbox-"+hex.EncodeToString(sum[:])[:16]+".lock")
	if got := MailboxLockPath(dir, "alice@example.test"); got != want {
		t.Fatalf("path = %s, want %s", got, want)
	}
	unlock, err := LockMailbox(context.Background(), dir, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	fi, err := os.Stat(want)
	if err != nil {
		t.Fatalf("lock file not created: %v", err)
	}
	if fi.Mode().Perm() != 0o600 {
		t.Errorf("lock file mode %v, want 0600", fi.Mode().Perm())
	}
	if di, err := os.Stat(filepath.Join(dir, "locks")); err != nil || di.Mode().Perm() != 0o700 {
		t.Errorf("locks directory: %v %v, want 0700", di, err)
	}
}

func TestLockMailboxWaitsForTheHolderThenSaysBusy(t *testing.T) {
	dir := t.TempDir()
	unlock, err := LockMailbox(context.Background(), dir, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	start := time.Now()
	_, err = LockMailbox(context.Background(), dir, "alice@example.test", 150*time.Millisecond)
	if !errors.Is(err, ErrMailboxBusy) || !strings.Contains(err.Error(), "alice@example.test") {
		t.Fatalf("a held lock was taken, or the error does not say busy: %v", err)
	}
	if d := time.Since(start); d < 150*time.Millisecond {
		t.Errorf("gave up after %s, before its wait", d)
	}
	// Wait 0 tries once: the form removal uses to skip a busy mailbox.
	start = time.Now()
	if _, err := LockMailbox(context.Background(), dir, "alice@example.test", 0); !errors.Is(err, ErrMailboxBusy) {
		t.Fatalf("wait 0 took a held lock: %v", err)
	}
	if d := time.Since(start); d > time.Second {
		t.Errorf("wait 0 waited %s", d)
	}
	go func() {
		time.Sleep(100 * time.Millisecond)
		unlock()
	}()
	u2, err := LockMailbox(context.Background(), dir, "alice@example.test", 5*time.Second)
	if err != nil {
		t.Fatalf("not taken after the holder released it: %v", err)
	}
	u2()
}

func TestLockMailboxIsPerMailbox(t *testing.T) {
	dir := t.TempDir()
	unlock, err := LockMailbox(context.Background(), dir, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	u2, err := LockMailbox(context.Background(), dir, "bob@example.test", 0)
	if err != nil {
		t.Fatalf("another mailbox's lock blocked this one: %v", err)
	}
	u2()
}

func TestLockMailboxStopsWaitingWhenCancelled(t *testing.T) {
	dir := t.TempDir()
	unlock, err := LockMailbox(context.Background(), dir, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
	defer cancel()
	start := time.Now()
	_, err = LockMailbox(ctx, dir, "alice@example.test", time.Minute)
	if err == nil || !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err = %v, want the context's error", err)
	}
	if d := time.Since(start); d > 5*time.Second {
		t.Errorf("waited %s after the context ended", d)
	}
}
