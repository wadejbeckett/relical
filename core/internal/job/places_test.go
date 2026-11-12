package job

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func placesDir(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	if err := os.Mkdir(filepath.Join(dir, "locks"), 0o700); err != nil {
		t.Fatal(err)
	}
	return dir
}

// Places are locks/place-1.lock to place-<n>.lock: the first free one is
// taken, none when every one is held, and a released one is free again.
// A place held by another open of the file (another process, or another
// run of this one) is held for every taker.
func TestTakePlace(t *testing.T) {
	dir := placesDir(t)
	p1, r1, err := TakePlace(dir, 2)
	if err != nil || p1 != 1 {
		t.Fatalf("%d %v", p1, err)
	}
	p2, r2, err := TakePlace(dir, 2)
	if err != nil || p2 != 2 {
		t.Fatalf("%d %v", p2, err)
	}
	if p, _, err := TakePlace(dir, 2); err != nil || p != 0 {
		t.Fatalf("a third place of 2: %d %v", p, err)
	}
	// With 3 places the third is free.
	p3, r3, err := TakePlace(dir, 3)
	if err != nil || p3 != 3 {
		t.Fatalf("%d %v", p3, err)
	}
	r3()
	r1()
	if p, r, err := TakePlace(dir, 2); err != nil || p != 1 {
		t.Fatalf("after a release: %d %v", p, err)
	} else {
		r()
	}
	r2()
	names, _ := filepath.Glob(filepath.Join(dir, "locks", "*"))
	for _, n := range names {
		if strings.HasPrefix(filepath.Base(n), "job-") {
			t.Errorf("%s: a place is read as a running job by the extension", n)
		}
		if fi, err := os.Stat(n); err != nil || fi.Mode().Perm() != 0o600 {
			t.Errorf("%s: %v %v", n, fi.Mode(), err)
		}
	}
	if _, _, err := TakePlace(dir, 0); err == nil {
		t.Error("0 places taken")
	}
}

// A Run now waiting for a place holds locks/runnow-wait-<id>.lock; the
// pass sees it as waiting while it is held, and not once it is let go.
func TestRunNowWaiting(t *testing.T) {
	dir := placesDir(t)
	if w, err := RunNowWaiting(dir); err != nil || w {
		t.Fatalf("%v %v", w, err)
	}
	release, ok, err := HoldRunNowWait(dir, "j1")
	if err != nil || !ok {
		t.Fatalf("%v %v", ok, err)
	}
	if w, err := RunNowWaiting(dir); err != nil || !w {
		t.Fatalf("held: %v %v", w, err)
	}
	if _, ok, err := HoldRunNowWait(dir, "j1"); err != nil || ok {
		t.Fatalf("held twice: %v %v", ok, err)
	}
	release()
	if w, err := RunNowWaiting(dir); err != nil || w {
		t.Fatalf("released: %v %v", w, err)
	}
	if _, _, err := HoldRunNowWait(dir, "../x"); err == nil {
		t.Error("not a job id: taken")
	}
}

// forget --job holds locks/forget-<id>.lock for its whole run; the pass
// reads it as a forget of that job going while it is held.
func TestHoldForget(t *testing.T) {
	dir := placesDir(t)
	if f, err := ForgetRunning(dir, "j1"); err != nil || f {
		t.Fatalf("%v %v", f, err)
	}
	release, ok, err := HoldForget(dir, "j1")
	if err != nil || !ok {
		t.Fatalf("%v %v", ok, err)
	}
	if f, err := ForgetRunning(dir, "j1"); err != nil || !f {
		t.Fatalf("held: %v %v", f, err)
	}
	if f, err := ForgetRunning(dir, "j2"); err != nil || f {
		t.Fatalf("another job: %v %v", f, err)
	}
	if _, ok, err := HoldForget(dir, "j1"); err != nil || ok {
		t.Fatalf("held twice: %v %v", ok, err)
	}
	release()
	if f, err := ForgetRunning(dir, "j1"); err != nil || f {
		t.Fatalf("released: %v %v", f, err)
	}
	if _, _, err := HoldForget(dir, "../x"); err == nil {
		t.Error("not a job id: taken")
	}
	if _, err := ForgetRunning(dir, "../x"); err == nil {
		t.Error("not a job id: read")
	}
	if _, err := os.Stat(filepath.Join(dir, "locks", "forget-j1.lock")); err != nil {
		t.Error(err)
	}
}
