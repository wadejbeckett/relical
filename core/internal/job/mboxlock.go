package job

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

// ErrMailboxBusy is the error of LockMailbox when another process held
// the mailbox's lock for longer than the caller would wait.
var ErrMailboxBusy = errors.New("mailbox is busy")

// busyError says which mailbox was busy and is ErrMailboxBusy.
type busyError struct{ msg string }

func (e *busyError) Error() string        { return e.msg }
func (e *busyError) Is(target error) bool { return target == ErrMailboxBusy }

// mailboxLockPoll is how often LockMailbox tries the lock again.
const mailboxLockPoll = 100 * time.Millisecond

// MailboxLockPath is the lock file of the mailbox login:
// <stateDir>/locks/mbox-<first 16 hex digits of sha256(login)>.lock. The
// login is hashed so that any login gives a plain file name.
func MailboxLockPath(stateDir, login string) string {
	sum := sha256.Sum256([]byte(login))
	return filepath.Join(stateDir, "locks", "mbox-"+hex.EncodeToString(sum[:])[:16]+".lock")
}

// LockMailbox takes the exclusive lock of the mailbox login, waiting up
// to wait for another holder to release it, or until ctx ends. Every
// command that writes into a live mailbox holds it for as long as it
// writes: each mail restore into it (the backup restore and the archive
// restore wait), and the removal of archived mail from it (which passes
// wait 0, tries once and skips a busy mailbox). A holder that dies
// releases it with its file descriptor. After the wait the error wraps
// ErrMailboxBusy.
func LockMailbox(ctx context.Context, stateDir, login string, wait time.Duration) (func(), error) {
	path := MailboxLockPath(stateDir, login)
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	deadline := time.Now().Add(wait)
	for {
		err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
		if err == nil {
			return func() {
				syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
				f.Close()
			}, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, fmt.Errorf("lock of mailbox %s: %w", login, err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			held := "holds its lock"
			if wait > 0 {
				held = "held its lock for more than " + wait.String()
			}
			return nil, &busyError{fmt.Sprintf("mailbox %s is busy: another restore into it, or a removal of archived mail from it, %s", login, held)}
		}
		select {
		case <-ctx.Done():
			f.Close()
			return nil, fmt.Errorf("stopped waiting for the lock of mailbox %s: %w", login, ctx.Err())
		case <-time.After(mailboxLockPoll):
		}
	}
}
