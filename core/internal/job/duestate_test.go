package job

import (
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// The jobs in config order with their due slots: oldest slot first, then
// config order; a job that is off, has runs null or is not due is left
// out; each counts from its own entry in jobs-due.json.
func TestDueOrder(t *testing.T) {
	loc := time.UTC
	at := func(h, m int) time.Time { return time.Date(2026, 11, 12, h, m, 0, 0, loc) }
	hourly := hoursRuns(1, 0)
	daily9 := dailyRuns("09:00")
	daily10 := dailyRuns("10:00")
	job := func(id string, r *config.Runs, on bool) config.Job {
		j := runsJob(r, "2026-11-01T00:00:00Z", on)
		j.ID = id
		return j
	}
	jobs := []config.Job{
		job("j1", &hourly, true),  // due 10:00
		job("j2", &daily9, true),  // due 09:00
		job("j3", &daily10, true), // due 10:00, after j1 in the config
		job("j4", &hourly, false), // off
		job("j5", nil, true),      // runs null
		job("j6", &hourly, true),  // ran for 10:00 already
		job("j7", &daily9, true),  // missed since 7 November: once, at 09:00
	}
	dues := JobDues{
		"j6": {Since: at(10, 0)},
		"j7": {Since: time.Date(2026, 11, 7, 9, 0, 0, 0, loc)},
		"j9": {Since: at(10, 0)}, // not in the config
	}
	got := DueOrder(jobs, dues, loc, at(10, 10))
	var ids []string
	for _, d := range got {
		ids = append(ids, d.Job.ID+"@"+d.Slot.Format("15:04"))
	}
	if want := "j2@09:00 j7@09:00 j1@10:00 j3@10:00"; strings.Join(ids, " ") != want {
		t.Errorf("%s, want %s", strings.Join(ids, " "), want)
	}
	if got := DueOrder(jobs[3:6], dues, loc, at(10, 10)); len(got) != 0 {
		t.Errorf("off, runs null or served: %+v", got)
	}
}

func TestJobDuesRoundTrip(t *testing.T) {
	dir := t.TempDir()
	if d, err := ReadJobDues(dir); err != nil || len(d) != 0 {
		t.Fatalf("missing file: %+v %v", d, err)
	}
	since := time.Date(2026, 11, 12, 10, 0, 0, 0, time.UTC)
	started := since.Add(10 * time.Minute)
	if err := RecordDue(dir, "j1", since, &started); err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(filepath.Join(dir, JobDueFile))
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("%v %v", fi, err)
	}
	b, _ := os.ReadFile(filepath.Join(dir, JobDueFile))
	if want := `"j1": {
    "since": "2026-11-12T10:00:00Z",
    "started": "2026-11-12T10:10:00Z"
  }`; !strings.Contains(string(b), want) {
		t.Errorf("%s", b)
	}
	// A skipped due time moves since and keeps the last start.
	if err := RecordDue(dir, "j1", since.Add(time.Hour), nil); err != nil {
		t.Fatal(err)
	}
	// Another job's entry is added beside it; none is ever removed.
	if err := RecordDue(dir, "j2", since, nil); err != nil {
		t.Fatal(err)
	}
	d, err := ReadJobDues(dir)
	if err != nil || len(d) != 2 || !d["j1"].Since.Equal(since.Add(time.Hour)) || d["j1"].Started == nil ||
		!d["j1"].Started.Equal(started) || !d["j2"].Since.Equal(since) || d["j2"].Started != nil {
		t.Fatalf("%+v %v", d, err)
	}
	// since never moves back.
	if err := RecordDue(dir, "j1", since, nil); err != nil {
		t.Fatal(err)
	}
	if d, _ := ReadJobDues(dir); !d["j1"].Since.Equal(since.Add(time.Hour)) {
		t.Errorf("since moved back: %+v", d["j1"])
	}
	os.WriteFile(filepath.Join(dir, JobDueFile), []byte("{"), 0o600)
	if _, err := ReadJobDues(dir); err == nil || !strings.Contains(err.Error(), JobDueFile) {
		t.Errorf("a broken file: %v", err)
	}
	if err := RecordDue(dir, "j1", since, nil); err == nil {
		t.Errorf("a broken file was overwritten")
	}
}

// RecordDue writes nothing while another process holds state.lock beyond
// the wait.
func TestRecordDueTakesTheStateLock(t *testing.T) {
	dir := t.TempDir()
	saved := StateLockWait
	StateLockWait = 100 * time.Millisecond
	t.Cleanup(func() { StateLockWait = saved })
	unlock, err := LockState(dir, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	err = RecordDue(dir, "j1", time.Now(), nil)
	unlock()
	if err == nil || !strings.Contains(err.Error(), "state.lock") {
		t.Fatalf("RecordDue did not wait for state.lock: %v", err)
	}
	if _, err := os.Stat(filepath.Join(dir, JobDueFile)); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("written without the lock: %v", err)
	}
}

// LockDue is exclusive and never waits: a second pass gets ErrDueRunning.
func TestLockDue(t *testing.T) {
	dir := t.TempDir()
	os.Mkdir(filepath.Join(dir, "locks"), 0o700)
	unlock, err := LockDue(dir)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := LockDue(dir); !errors.Is(err, ErrDueRunning) {
		t.Fatalf("a held lock was taken: %v", err)
	}
	unlock()
	u2, err := LockDue(dir)
	if err != nil {
		t.Fatalf("not taken after release: %v", err)
	}
	u2()
	if _, err := os.Stat(filepath.Join(dir, "locks", "backup-due.lock")); err != nil {
		t.Error(err)
	}
}
