package job

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

// StateLockWait is how long a writer of state.json waits for another
// process to finish its write; a variable so that tests can shorten it.
var StateLockWait = 30 * time.Second

// stateLockPoll is how often LockState tries the lock again.
const stateLockPoll = 20 * time.Millisecond

// LockState takes the exclusive lock <dir>/state.lock, waiting up to wait
// for another holder to release it. Every read-merge-write of state.json
// (and, from 0.3.0, of usage.json) runs under it, so processes that hold
// different run locks (the nightly backup under relical.lock, the archive
// run under archive.lock) never lose each other's results. It is held
// only around the write itself, never across a restic or doveadm call.
func LockState(dir string, wait time.Duration) (func(), error) {
	f, err := os.OpenFile(filepath.Join(dir, "state.lock"), os.O_CREATE|os.O_RDWR, 0o600)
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
			return nil, fmt.Errorf("state.lock: %w", err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			return nil, fmt.Errorf("another relical process held state.lock for more than %s; the state was not saved", wait)
		}
		time.Sleep(stateLockPoll)
	}
}
