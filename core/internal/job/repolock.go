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

	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// The repository lock (contract 0.4.0, "The repository lock"). Several
// jobs, and the 0.3.0 runs, write to one subscription's repository at one
// destination. restic's prune and check lock a repository exclusively and
// the core passes --retry-lock 30m, so a prune beside a long backup would
// fail after 30 minutes. With jobs in the config, each run therefore takes
// a lock of its own per repository and waits for it as long as it takes
// (the systemd unit's TimeoutStartSec bounds a run):
//
//   - shared around a backup of one subscription (BackupSubscription,
//     BackupPanelConfig), so backups of several jobs run side by side;
//   - exclusive around forget and prune (Forget, forgetJob), check
//     (Check) and adopt (Adopt).
//
// The lock is locks/repo-<hash>.lock, where hash is the first 16 hex
// digits of the SHA-256 of the repository string with {subscription}
// filled in, so two destination names with one repository share a lock
// and two subscriptions never do. Linux flock is not fair, so a writer
// waiting beside back-to-back backups could wait for ever; beside each
// lock an intent lock, locks/repo-<hash>.intent, gives writers the
// preference: an exclusive taker holds the intent lock exclusively while
// it waits for the repository lock, and a shared taker passes the intent
// lock shared on its way in, so once a forget waits no new backup starts
// ahead of it. Neither file is ever named job-*.lock (the extension reads
// those as running jobs). A run never holds two repository locks at once.
// Two leaf locks sit under it, each held without waiting for anything
// else: locks/repo-<hash>.init around restic init (lockInit) and
// locks/key-<hash>.lock, keyed by the subscription's name, around the
// key and owner files (lockKey).
//
// Readers (snapshots, ls, restore, stats, the screens) take none; restic's
// own lock wait stays the backstop against other hosts and stray
// processes. A config without jobs takes no lock and creates no file:
// relical.lock already keeps its runs apart, as in 0.3.0.

// RepoLockPoll is how often a waiting run tries the repository lock
// again; a variable so that tests can shorten it.
var RepoLockPoll = time.Second

// RepoLockBase is the name, without its extension, of the repository
// lock and intent files of repository (with {subscription} filled in):
// "repo-" and the first 16 hex digits of its SHA-256.
func RepoLockBase(repository string) string {
	sum := sha256.Sum256([]byte(repository))
	return "repo-" + hex.EncodeToString(sum[:])[:16]
}

// RepoLock is one taker's hold on the files of one repository lock.
type RepoLock struct {
	lock, intent *os.File
}

// TakeRepoLock takes the repository lock of repository in the state
// directory's locks/: shared, or exclusive with the writer preference of
// the intent lock. It waits as long as ctx lets it, trying again every
// RepoLockPoll, and calls waiting (when not nil) once, the first time it
// has to wait. A cancelled ctx ends the wait with ctx's error and nothing
// held. Release frees the lock.
func TakeRepoLock(ctx context.Context, stateDir, repository string, exclusive bool, waiting func()) (*RepoLock, error) {
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	dir := filepath.Join(stateDir, "locks")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	base := filepath.Join(dir, RepoLockBase(repository))
	intent, err := os.OpenFile(base+".intent", os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	lock, err := os.OpenFile(base+".lock", os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		intent.Close()
		return nil, err
	}
	how := syscall.LOCK_SH
	if exclusive {
		how = syscall.LOCK_EX
	}
	waited := false
	wait := func() {
		if !waited && waiting != nil {
			waiting()
		}
		waited = true
	}
	fail := func(err error) (*RepoLock, error) {
		intent.Close() // closing the last descriptor drops its flock
		lock.Close()
		return nil, err
	}
	// The intent lock first, in the taker's own mode: an exclusive taker
	// keeps every later taker out while it waits for the repository.
	if err := flockWait(ctx, intent, how, wait); err != nil {
		return fail(err)
	}
	if err := flockWait(ctx, lock, how, wait); err != nil {
		return fail(err)
	}
	syscall.Flock(int(intent.Fd()), syscall.LOCK_UN)
	intent.Close()
	return &RepoLock{lock: lock}, nil
}

// Release frees the repository lock.
func (l *RepoLock) Release() {
	if l == nil || l.lock == nil {
		return
	}
	syscall.Flock(int(l.lock.Fd()), syscall.LOCK_UN)
	l.lock.Close()
	l.lock = nil
}

// flockWait takes flock how on f, trying again every RepoLockPoll until
// ctx ends; wait is called before each wait.
func flockWait(ctx context.Context, f *os.File, how int, wait func()) error {
	for {
		err := syscall.Flock(int(f.Fd()), how|syscall.LOCK_NB)
		if err == nil {
			return nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			return fmt.Errorf("locks/%s: %w", filepath.Base(f.Name()), err)
		}
		wait()
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(RepoLockPoll):
		}
	}
}

// RepoWaitNote, RepoWaitEndNote and RepoWaitStoppedNote are the run log's
// notes of a wait for a repository lock (contract 0.4.0, "The repository
// lock"; the lab run reads them): the first when the wait starts, then
// one of the others when it ends.
func RepoWaitNote(sub, dest string) string {
	return fmt.Sprintf("waiting for the repository of %s at %s", sub, dest)
}

func RepoWaitEndNote(sub, dest string, waited time.Duration) string {
	return fmt.Sprintf("the repository of %s at %s is free after %s", sub, dest, waited.Round(time.Second))
}

func RepoWaitStoppedNote(sub, dest string) string {
	return fmt.Sprintf("stopped waiting for the repository of %s at %s: the run was interrupted", sub, dest)
}

// lockRepository takes the repository lock of sub's repository at the
// run's destination (DestinationFor), shared for a backup and exclusive
// otherwise, and returns its release. A config without jobs takes nothing
// and creates no file. A destination that cannot be resolved takes
// nothing either: the work that follows fails on it by itself. The wait's
// start and end are noted (e.Note). An error when the wait was stopped
// (ctx) or a lock file cannot be used: then nothing is held and the caller
// runs no restic.
func (e Env) lockRepository(ctx context.Context, sub inventory.Subscription, exclusive bool) (func(), error) {
	if len(e.Cfg.Jobs) == 0 {
		return func() {}, nil
	}
	_, dst, err := e.DestinationFor(sub)
	if err != nil {
		return func() {}, nil
	}
	dest := e.destinationName(sub)
	var started time.Time
	l, err := TakeRepoLock(ctx, e.Cfg.StateDir, dst.Repository, exclusive, func() {
		started = time.Now()
		e.note(RepoWaitNote(sub.Name, dest))
	})
	if err != nil {
		if ctx.Err() != nil {
			if !started.IsZero() {
				e.note(RepoWaitStoppedNote(sub.Name, dest))
			}
			return nil, errors.New(RepoWaitStoppedNote(sub.Name, dest))
		}
		return nil, fmt.Errorf("the repository lock of %s at %s: %w", sub.Name, dest, err)
	}
	if !started.IsZero() {
		e.note(RepoWaitEndNote(sub.Name, dest, time.Since(started)))
	}
	return l.Release, nil
}

func (e Env) note(s string) {
	if e.Note != nil {
		e.Note(s)
	}
}

// lockKey takes locks/key-<hash>.lock exclusively, where hash is the
// first 16 hex digits of the SHA-256 of sub's name, waiting as
// lockRepository does. The key and owner files are one pair per
// subscription name whatever the destination, so the lock is keyed by
// the name, not the repository: ensureKey and adopt hold it while they
// check, make or record them, and Runner while it reads them. The holder waits for nothing else while it
// holds it (it only reads and writes those two files), so it can never
// deadlock with the repository or init locks. A config without jobs
// takes nothing and creates no file: relical.lock keeps its runs apart.
func (e Env) lockKey(ctx context.Context, sub inventory.Subscription) (func(), error) {
	if len(e.Cfg.Jobs) == 0 {
		return func() {}, nil
	}
	dir := filepath.Join(e.Cfg.StateDir, "locks")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, err
	}
	sum := sha256.Sum256([]byte(sub.Name))
	f, err := os.OpenFile(filepath.Join(dir, "key-"+hex.EncodeToString(sum[:])[:16]+".lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := flockWait(ctx, f, syscall.LOCK_EX, func() {}); err != nil {
		f.Close()
		if ctx.Err() != nil {
			return nil, errors.New(RepoWaitStoppedNote(sub.Name, e.destinationName(sub)))
		}
		return nil, err
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}

// lockInit takes locks/repo-<hash>.init exclusively for sub's repository
// at the run's destination, waiting as lockRepository does, so that two
// backups that find no repository at the same time (two jobs' first runs
// side by side, each under the shared repository lock) never both run
// restic init: the second finds the repository the first made. The
// holder waits for nothing else while it holds it (only restic cat
// config and init run under it), so it can never deadlock with the
// repository lock. A config without jobs takes nothing and creates no
// file; done is then false, and the caller keeps the 0.3.0 path.
func (e Env) lockInit(ctx context.Context, sub inventory.Subscription) (release func(), done bool, err error) {
	if len(e.Cfg.Jobs) == 0 {
		return func() {}, false, nil
	}
	_, dst, err := e.DestinationFor(sub)
	if err != nil {
		return func() {}, false, nil
	}
	dir := filepath.Join(e.Cfg.StateDir, "locks")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, false, err
	}
	f, err := os.OpenFile(filepath.Join(dir, RepoLockBase(dst.Repository)+".init"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, false, err
	}
	if err := flockWait(ctx, f, syscall.LOCK_EX, func() {}); err != nil {
		f.Close()
		if ctx.Err() != nil {
			return nil, false, errors.New(RepoWaitStoppedNote(sub.Name, e.destinationName(sub)))
		}
		return nil, false, err
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, true, nil
}
