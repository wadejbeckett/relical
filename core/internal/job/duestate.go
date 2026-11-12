package job

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// JobDueFile records, per job, the slot backup --due last served (Since)
// and when it last started the job (Started). It is kept apart from
// state-jobs.json, whose readers take every key under a job for a
// subscription. Only backup --due writes it: a Run now never moves the
// schedule, and a Turn on or a Runs change moves the job's runs_since in
// the config instead.
const JobDueFile = "jobs-due.json"

// ErrDueRunning is LockDue's error when another backup --due pass holds
// locks/backup-due.lock.
var ErrDueRunning = errors.New("another backup --due run is going")

// DueEntry is one job's entry in jobs-due.json.
type DueEntry struct {
	// Since is the newest slot the job was served for: started, or
	// skipped because the job was still running (MODEL 1.2.4).
	Since time.Time `json:"since"`
	// Started is when backup --due last started the job; nil until it
	// has.
	Started *time.Time `json:"started,omitempty"`
}

// JobDues is jobs-due.json: job id -> its entry.
type JobDues map[string]DueEntry

// ReadJobDues reads jobs-due.json; a missing file is no entries.
func ReadJobDues(stateDir string) (JobDues, error) {
	d := JobDues{}
	b, err := os.ReadFile(filepath.Join(stateDir, JobDueFile))
	if errors.Is(err, fs.ErrNotExist) {
		return d, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(b, &d); err != nil {
		return nil, fmt.Errorf("%s: %w", JobDueFile, err)
	}
	return d, nil
}

// RecordDue sets job id's entry in jobs-due.json under state.lock: Since
// moves to since (never back), and Started to started when it is not
// nil. Every other entry is kept, also one of a job no longer in the
// config, so the file never shrinks.
func RecordDue(stateDir, id string, since time.Time, started *time.Time) error {
	unlock, err := LockState(stateDir, StateLockWait)
	if err != nil {
		return err
	}
	defer unlock()
	d, err := ReadJobDues(stateDir)
	if err != nil {
		return err
	}
	e := d[id]
	if since.After(e.Since) {
		e.Since = since.UTC()
	}
	if started != nil {
		s := started.UTC()
		e.Started = &s
	}
	d[id] = e
	return writeAtomic(stateDir, JobDueFile, d)
}

// DueJob is a job that is due, and the slot it is due for.
type DueJob struct {
	Job  config.Job
	Slot time.Time
}

// DueOrder lists the jobs that are due at now (JobDue, each counted from
// its entry in dues), in the order they fell due: the oldest slot first,
// then the config's order.
func DueOrder(jobs []config.Job, dues JobDues, loc *time.Location, now time.Time) []DueJob {
	var out []DueJob
	for _, j := range jobs {
		if s, ok := JobDue(j, loc, dues[j.ID].Since, now); ok {
			out = append(out, DueJob{Job: j, Slot: s})
		}
	}
	sort.SliceStable(out, func(a, b int) bool { return out[a].Slot.Before(out[b].Slot) })
	return out
}

// LockDue takes locks/backup-due.lock, exclusive and non-blocking, so
// that two backup --due passes never overlap; ErrDueRunning when another
// pass holds it. The state directory's locks/ must exist (Prepare).
func LockDue(stateDir string) (func(), error) {
	f, err := os.OpenFile(filepath.Join(stateDir, "locks", "backup-due.lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) {
			return nil, ErrDueRunning
		}
		return nil, fmt.Errorf("locks/backup-due.lock: %w", err)
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}
