package job

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// Jobs at once (MODEL 1.2.4): every job run, due or started by hand,
// backup --job and forget --job alike, holds one of the config's places
// (config.Config.Places, default 2) for as long as it runs, after its
// own job lock. A place is an exclusive flock on locks/place-<n>.lock, n
// from 1 to the number of places, so the limit holds across processes:
// the jobs pass (backup --due) and each Run now in its own unit. None of
// these files is named job-*.lock, which the extension reads as running
// jobs, and none is ever removed.

// tryFlock takes an exclusive, non-blocking flock on path; ok false when
// another open file holds it.
func tryFlock(path string) (release func(), ok bool, err error) {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, false, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) {
			return nil, false, nil
		}
		return nil, false, fmt.Errorf("locks/%s: %w", filepath.Base(path), err)
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, true, nil
}

// TakePlace takes the first free place of n (locks/place-<i>.lock, never
// waited for) and returns its number and its release; place 0 when every
// one is held. The state directory's locks/ must exist (Prepare).
func TakePlace(stateDir string, n int) (place int, release func(), err error) {
	if n < 1 {
		return 0, nil, fmt.Errorf("%d places: jobs at once must be at least 1", n)
	}
	for i := 1; i <= n; i++ {
		release, ok, err := tryFlock(filepath.Join(stateDir, "locks", fmt.Sprintf("place-%d.lock", i)))
		if err != nil {
			return 0, nil, err
		}
		if ok {
			return i, release, nil
		}
	}
	return 0, nil, nil
}

// HoldRunNowWait takes locks/runnow-wait-<id>.lock, exclusive and
// non-blocking, which a Run now (backup --job, forget --job) holds while
// it waits for a place; ok false when it is held (by the pass's look at
// it for a moment, so the Run now tries again at its next look).
func HoldRunNowWait(stateDir, id string) (release func(), ok bool, err error) {
	if !config.ValidJobID(id) {
		return nil, false, fmt.Errorf("%q is not a job id", id)
	}
	return tryFlock(filepath.Join(stateDir, "locks", "runnow-wait-"+id+".lock"))
}

// RunNowWaiting is whether a Run now waits for a place: one of the
// locks/runnow-wait-*.lock files is held. A file nobody holds is left by
// a Run now that has its place or has ended. While one is held the pass
// starts nothing, so the next place that frees goes to the Run now.
func RunNowWaiting(stateDir string) (bool, error) {
	paths, err := filepath.Glob(filepath.Join(stateDir, "locks", "runnow-wait-*.lock"))
	if err != nil {
		return false, err
	}
	for _, p := range paths {
		release, free, err := tryFlock(p)
		if err != nil {
			return false, err
		}
		if !free {
			return true, nil
		}
		release()
	}
	return false, nil
}

// HoldForget takes locks/forget-<id>.lock, exclusive and non-blocking,
// which forget --job holds from before it takes the job's lock until
// after it lets it go; ok false when another forget --job of the job
// holds it. The jobs pass reads it (ForgetRunning) to tell a held job
// lock of a forget, which makes no copy, from that of a backup.
func HoldForget(stateDir, id string) (release func(), ok bool, err error) {
	if !config.ValidJobID(id) {
		return nil, false, fmt.Errorf("%q is not a job id", id)
	}
	return tryFlock(filepath.Join(stateDir, "locks", "forget-"+id+".lock"))
}

// ForgetRunning is whether a forget --job of job id holds
// locks/forget-<id>.lock.
func ForgetRunning(stateDir, id string) (bool, error) {
	release, free, err := HoldForget(stateDir, id)
	if err != nil {
		return false, err
	}
	if !free {
		return true, nil
	}
	release()
	return false, nil
}
