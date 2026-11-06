package resticmodel

import (
	"crypto/rand"
	"encoding/hex"
	"os"
	"path/filepath"
	"sync"
	"testing"
	"time"
)

// newRepo is an initialised repository in a temporary directory.
func newRepo(t *testing.T) *Repo {
	t.Helper()
	r := &Repo{Dir: filepath.Join(t.TempDir(), "repo"), Name: "repo"}
	if _, err := r.Create("secret", 1); err != nil {
		t.Fatal(err)
	}
	return r
}

// together runs fn n times at once, each from its own goroutine, all
// released at the same moment.
func together(n int, fn func(i int)) {
	var start, done sync.WaitGroup
	start.Add(1)
	for i := 0; i < n; i++ {
		done.Add(1)
		go func(i int) {
			defer done.Done()
			start.Wait()
			fn(i)
		}(i)
	}
	start.Done()
	done.Wait()
}

// Restic creates its lock and then checks for others, so of exclusive
// lockers that start together exactly one gets the repository and every
// other one sees a lock in its way; a shared locker that starts with an
// exclusive one never holds the repository beside it.
func TestTryLockAdmitsOneExclusiveLocker(t *testing.T) {
	for round := 0; round < 20; round++ {
		r := newRepo(t)
		const n = 16
		ids := make([]string, n)
		blocked := make([]bool, n)
		together(n, func(i int) {
			id, block, _, err := r.TryLock(Lock{PID: os.Getpid(), Exclusive: i%2 == 0, Time: time.Now()}, uint64(i))
			if err != nil {
				t.Error(err)
				return
			}
			ids[i], blocked[i] = id, block != nil
		})
		locks, err := r.Locks()
		if err != nil {
			t.Fatal(err)
		}
		exclusive := 0
		for _, l := range locks {
			if l.Exclusive {
				exclusive++
			}
		}
		if exclusive > 1 || (exclusive == 1 && len(locks) != 1) {
			t.Fatalf("round %d: %d locks held together, %d of them exclusive", round, len(locks), exclusive)
		}
		for i := range ids {
			if (ids[i] == "") != blocked[i] {
				t.Fatalf("round %d: locker %d got id %q, blocked %v", round, i, ids[i], blocked[i])
			}
		}
	}
}

// Backups that write packs at the same moment, as shared locks allow,
// each keep their blobs in the index.
func TestConcurrentWritePacksKeepEveryIndexEntry(t *testing.T) {
	r := newRepo(t)
	const n = 32
	blobs := make([]string, n)
	together(n, func(i int) {
		b := make([]byte, 16)
		if _, err := rand.Read(b); err != nil {
			t.Error(err)
			return
		}
		blobs[i] = sum(b)
		if _, err := r.WritePack(map[string][]byte{blobs[i]: b}); err != nil {
			t.Error(err)
		}
	})
	for i, id := range blobs {
		if !r.HasBlob(id) {
			t.Errorf("blob %d (%s) is not in the index", i, id[:8])
		}
	}
}

// An index rebuilt while a backup writes a pack keeps that pack's blobs.
func TestRebuildIndexBesideWritePackKeepsTheNewBlobs(t *testing.T) {
	for round := 0; round < 20; round++ {
		r := newRepo(t)
		const n = 8
		blobs := make([]string, n)
		together(2*n, func(i int) {
			if i >= n {
				if _, err := r.RebuildIndex(); err != nil {
					t.Error(err)
				}
				return
			}
			b := []byte(hex.EncodeToString([]byte{byte(round), byte(i)}))
			blobs[i] = sum(b)
			if _, err := r.WritePack(map[string][]byte{blobs[i]: b}); err != nil {
				t.Error(err)
			}
		})
		for i, id := range blobs {
			if !r.HasBlob(id) {
				t.Fatalf("round %d: blob %d is not in the index", round, i)
			}
		}
	}
}
