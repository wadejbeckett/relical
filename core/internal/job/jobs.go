package job

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"syscall"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// The tags of a job's snapshots, besides the unit's own: JobTagPrefix and
// the job's id (job:<id>, which the job's forget, snapshots and restore
// filter on), and JobTag on every job snapshot, which the 0.3.0 forget
// keeps (--keep-tag) so it never thins a job's copies.
const (
	JobTagPrefix = "job:"
	JobTag       = "relical-job"
)

// JobStateFile holds the results of job runs (JobState), beside
// state.json, which keeps its 0.3.0 shape and only results without a job.
const JobStateFile = "state-jobs.json"

// LogExcludes are the patterns of DefaultFileExcludes that leave out a
// subscription's log files: a job with Leave out log files unticked drops
// them, so its Website files include the logs.
var LogExcludes = []string{"logs/**", "statistics/logs/**"}

// ErrJobRunning is JobLock's error when another run of the same job holds
// its lock.
var ErrJobRunning = errors.New("the job is already running")

// tags returns the snapshot tags of a unit: the unit's own, then, in a
// job's run, job:<id> and relical-job.
func (e Env) tags(unit ...string) []string {
	if e.Job == nil {
		return unit
	}
	return append(append([]string{}, unit...), JobTagPrefix+e.Job.ID, JobTag)
}

// has reports whether the run backs up unit of sub: in a job's run, when
// the unit is among the job's sources (whatever the subscription's 0.3.0
// features say); otherwise when it is among the subscription's features.
func (e Env) has(sub inventory.Subscription, unit string) bool {
	if e.Job == nil {
		return sub.Has(unit)
	}
	if sub.Name == config.ServerName {
		return false
	}
	for _, s := range e.Job.Sources {
		if s == unit {
			return true
		}
	}
	return false
}

// hasAny reports whether the run backs up any unit of sub (hasUnits for a
// run that is not a job's).
func (e Env) hasAny(sub inventory.Subscription) bool {
	if e.Job == nil {
		return hasUnits(sub)
	}
	for _, u := range unitOrder {
		if e.has(sub, u) {
			return true
		}
	}
	return false
}

// fileExcludes are the restic --exclude patterns of sub's Website files:
// FileExcludes, less LogExcludes in a job's run that does not leave out
// log files.
func (e Env) fileExcludes(sub inventory.Subscription) []string {
	if e.Job != nil && !e.Job.LeaveOutLogs {
		var kept []string
		for _, x := range sub.FileExcludes {
			if !contains(LogExcludes, x) {
				kept = append(kept, x)
			}
		}
		sub.FileExcludes = kept
	}
	return FileExcludes(sub)
}

// JobSubscriptions are the subscriptions the run's job covers: those whose
// inventory entry names it, in inventory order.
func (e Env) JobSubscriptions() []inventory.Subscription {
	if e.Job == nil {
		return nil
	}
	return e.Inv.CoveredBy(e.Job.ID)
}

// BackupJob backs up, for every subscription the run's job covers (in
// inventory order), the job's sources, at the job's destination, each
// snapshot tagged with its unit, job:<id> and relical-job. A destination
// that keeps failing to connect is given up on (Breaker). It needs
// e.Job; without one it backs up nothing.
func (e Env) BackupJob(ctx context.Context) []Result {
	results := []Result{}
	for _, s := range e.JobSubscriptions() {
		if ctx.Err() != nil {
			break
		}
		rs := e.guarded(s, func() []Result { return e.BackupSubscription(ctx, s, "") }, e.notTried(s, ""))
		e.progress(rs)
		results = append(results, rs...)
	}
	return results
}

// JobLock takes locks/job-<id>.lock, exclusive and non-blocking, so that
// two runs of one job never overlap; ErrJobRunning when another run holds
// it. The state directory's locks/ must exist (Prepare).
func JobLock(stateDir, id string) (func(), error) {
	if !config.ValidJobID(id) {
		return nil, fmt.Errorf("%q is not a job id", id)
	}
	f, err := os.OpenFile(filepath.Join(stateDir, "locks", "job-"+id+".lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) {
			return nil, ErrJobRunning
		}
		return nil, fmt.Errorf("locks/job-%s.lock: %w", id, err)
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}

// JobState is state-jobs.json: job id -> subscription -> unit key (see
// Result.StateKey) -> action -> the last result.
type JobState map[string]State

// ReadJobState reads state-jobs.json; a missing file is an empty state.
func ReadJobState(stateDir string) (JobState, error) {
	js := JobState{}
	b, err := os.ReadFile(filepath.Join(stateDir, JobStateFile))
	if errors.Is(err, fs.ErrNotExist) {
		return js, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(b, &js); err != nil {
		return nil, fmt.Errorf("%s: %w", JobStateFile, err)
	}
	return js, nil
}

// merge puts results into st, each under its subscription, unit key and
// action.
func (st State) merge(results []Result) {
	for _, r := range results {
		k := r.StateKey()
		if st[r.Subscription] == nil {
			st[r.Subscription] = map[string]map[string]Result{}
		}
		if st[r.Subscription][k] == nil {
			st[r.Subscription][k] = map[string]Result{}
		}
		st[r.Subscription][k][r.Action] = r
	}
}

// writeAtomic writes v as indented JSON to stateDir/name, mode 0600,
// through a temporary file renamed over it.
func writeAtomic(stateDir, name string, v any) error {
	b, err := json.MarshalIndent(v, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(stateDir, "state-*.json")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(b); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	return os.Rename(tmp.Name(), filepath.Join(stateDir, name))
}

// recordJobs merges results of job runs into state-jobs.json. The caller
// holds state.lock.
func (e Env) recordJobs(results []Result) error {
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		return err
	}
	byJob := map[string][]Result{}
	for _, r := range results {
		byJob[r.Job] = append(byJob[r.Job], r)
	}
	for id, rs := range byJob {
		if js[id] == nil {
			js[id] = State{}
		}
		js[id].merge(rs)
	}
	return writeAtomic(e.Cfg.StateDir, JobStateFile, js)
}

func contains(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}
