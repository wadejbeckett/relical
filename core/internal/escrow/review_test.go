package escrow

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"filippo.io/age"
)

// holdLock takes <state>/escrow.lock as another escrow process would and
// returns its release.
func holdLock(t *testing.T, stateDir string) func() {
	t.Helper()
	f, err := os.OpenFile(filepath.Join(stateDir, "escrow.lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		t.Fatal(err)
	}
	released := false
	release := func() {
		if !released {
			released = true
			syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
			f.Close()
		}
	}
	t.Cleanup(release)
	return release
}

func shortLockWait(t *testing.T, d time.Duration) {
	t.Helper()
	old := LockWait
	LockWait = d
	t.Cleanup(func() { LockWait = old })
}

// While another escrow run holds escrow.lock, a second run touches
// nothing: not the other run's temporary bundle in tmp, not the
// destination, not escrow.json; after the wait it fails with a message
// that names the other run.
func TestOverlappingRunTouchesNothing(t *testing.T) {
	s := newSetup(t, false)
	shortLockWait(t, 300*time.Millisecond)
	release := holdLock(t, s.o.StateDir)
	tmp := filepath.Join(s.o.StateDir, "tmp")
	os.MkdirAll(tmp, 0o700)
	live := filepath.Join(tmp, bundleName(fixed.Add(-5*time.Second)))
	os.WriteFile(live, []byte("the other run's bundle"), 0o600)
	os.WriteFile(live+".verify", []byte("the other run's read-back"), 0o600)

	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "another escrow run is in progress") {
		t.Fatalf("%+v", res)
	}
	for _, p := range []string{live, live + ".verify"} {
		if _, err := os.Stat(p); err != nil {
			t.Errorf("the other run's %s was touched: %v", filepath.Base(p), err)
		}
	}
	if _, err := os.Stat(s.localDir); err == nil {
		t.Error("the destination was written while another run held the lock")
	}
	if _, ok, _ := ReadRecord(s.o.StateDir); ok {
		t.Error("escrow.json written while another run held the lock")
	}

	// Released while the second run waits: it runs.
	shortLockWait(t, 5*time.Second)
	go func() {
		time.Sleep(200 * time.Millisecond)
		release()
	}()
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "verified") {
		t.Errorf("after the release: %+v", res)
	}
}

// The waiting run stops when its context is cancelled.
func TestLockWaitStopsOnCancel(t *testing.T) {
	s := newSetup(t, false)
	shortLockWait(t, time.Minute)
	holdLock(t, s.o.StateDir)
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	start := time.Now()
	res := Run(ctx, s.o)
	if res.OK || !strings.Contains(res.Error, "another escrow run is in progress") || time.Since(start) > 10*time.Second {
		t.Errorf("%+v after %s", res, time.Since(start))
	}
}

// A dry run writes nothing, so it does not wait for the lock.
func TestDryRunTakesNoLock(t *testing.T) {
	s := newSetup(t, false)
	shortLockWait(t, 100*time.Millisecond)
	holdLock(t, s.o.StateDir)
	s.o.DryRun = true
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "dry run") {
		t.Errorf("%+v", res)
	}
}

// A key file that no longer matches the size or SHA-256 that went into
// the manifest when the bundle is written fails writeBundle, and no
// bundle is left behind.
func TestKeyChangedWhileBundleIsWrittenFails(t *testing.T) {
	for name, change := range map[string]func(k *keyFile){
		"sum":  func(k *keyFile) { k.sum = sum("another key") },
		"size": func(k *keyFile) { k.size-- },
	} {
		t.Run(name, func(t *testing.T) {
			s := newSetup(t, false)
			entries, _, err := readKeys(s.o.KeysDir)
			if err != nil {
				t.Fatal(err)
			}
			var target *keyFile
			for _, e := range entries {
				if e.file != nil && e.rel == "archive/"+aid+".key" {
					target = e.file
				}
			}
			if target == nil {
				t.Fatal("no archive key entry")
			}
			change(target)
			out := filepath.Join(s.root, "bundle.tar.age")
			err = writeBundle(out, recipientsOf(t, s), Manifest{Files: []ManifestFile{}}, entries, fixed)
			if err == nil || !strings.Contains(err.Error(), "changed while the bundle was written") {
				t.Fatalf("err %v", err)
			}
			if _, err := os.Stat(out); err == nil {
				t.Error("a bundle was left behind")
			}
		})
	}
}

// hashFile refuses a file whose length is not the size it was given.
func TestHashFileChecksTheSize(t *testing.T) {
	p := filepath.Join(t.TempDir(), "k")
	os.WriteFile(p, []byte("12345"), 0o600)
	if got, err := hashFile(p, 5); err != nil || got != sum("12345") {
		t.Fatalf("%q %v", got, err)
	}
	for _, size := range []int64{4, 6} {
		if _, err := hashFile(p, size); err == nil || !strings.Contains(err.Error(), "changed while it was read") {
			t.Errorf("size %d: %v", size, err)
		}
	}
}

// An empty key file (one keys.Ensure has created but not yet written)
// fails the run: nothing is uploaded and nothing recorded.
func TestEmptyKeyFileFails(t *testing.T) {
	s := newSetup(t, false)
	os.WriteFile(filepath.Join(s.o.KeysDir, "archive", "a5555555555555555.key"), nil, 0o600)
	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "a5555555555555555.key is empty") {
		t.Fatalf("%+v", res)
	}
	if _, err := os.Stat(s.localDir); err == nil {
		t.Error("something was uploaded")
	}
	if _, ok, _ := ReadRecord(s.o.StateDir); ok {
		t.Error("escrow.json written")
	}
}

// A clock that runs behind the last record's time uploads again, even
// with unchanged keys and recipients: the seven days are not counted
// from a time in the future.
func TestClockBehindTheRecordUploads(t *testing.T) {
	s := newSetup(t, false)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	earlier := fixed.Add(-time.Hour)
	s.o.Now = func() time.Time { return earlier }
	res := Run(context.Background(), s.o)
	if !res.OK || strings.Contains(res.Note, "unchanged") || !strings.Contains(res.Note, bundleName(earlier)+", 6 files, 2 recipients, verified") {
		t.Errorf("%+v", res)
	}
}

// A file larger than maxKeyFile is not a key file: the run fails.
func TestOversizedKeyFileFails(t *testing.T) {
	s := newSetup(t, false)
	os.WriteFile(filepath.Join(s.o.KeysDir, "archive", "a6666666666666666.key"), make([]byte, maxKeyFile+1), 0o600)
	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "a6666666666666666.key is larger than") {
		t.Fatalf("%+v", res)
	}
	if _, err := os.Stat(s.localDir); err == nil {
		t.Error("something was uploaded")
	}
	// A file of exactly maxKeyFile bytes is escrowed.
	os.WriteFile(filepath.Join(s.o.KeysDir, "archive", "a6666666666666666.key"), make([]byte, maxKeyFile), 0o600)
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "7 files") {
		t.Errorf("%+v", res)
	}
}

func recipientsOf(t *testing.T, s *setup) []age.Recipient {
	t.Helper()
	var rs []age.Recipient
	for _, id := range s.ids {
		rs = append(rs, id.Recipient())
	}
	return rs
}
