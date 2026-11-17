package job

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// The tags of a job's snapshots, besides the unit's own: JobTagPrefix and
// the job's id (job:<id>, which the job's forget, snapshots and restore
// filter on), and JobTag on every job snapshot, which the 0.3.0 forget
// keeps (--keep-tag) so it never thins a job's copies.
const (
	JobTagPrefix = restic.JobTagPrefix
	JobTag       = restic.JobTag
)

// JobStateFile holds the results of job runs (JobState), beside
// state.json, which keeps its 0.3.0 shape and only results without a job.
const JobStateFile = "state-jobs.json"

// JobCopiesFile records, per job and subscription, the time of the last
// copy the job recorded (JobCopies). state-jobs.json keeps only the last
// result of each action, so a failed backup overwrites the one that held
// a snapshot; this record is never cleared, so a job's forget can tell a
// repository that was never made from one that is lost.
const JobCopiesFile = "jobs-copied.json"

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
// that keeps failing to connect is given up on (Breaker). When the
// job's sources hold panel-config, its configuration phase
// (backupPanelConfigs) runs after every subscription's other parts,
// unless the run was stopped; a subscription whose only part in the job
// is panel-config gets no result before it. It needs e.Job; without one
// it backs up nothing.
func (e Env) BackupJob(ctx context.Context) []Result {
	results := []Result{}
	if e.Job == nil {
		return results
	}
	runStarted := e.RunStarted
	if runStarted.IsZero() {
		runStarted = e.Now()
	}
	subs := e.JobSubscriptions()
	for _, s := range subs {
		if ctx.Err() != nil {
			break
		}
		if !e.hasAny(s) && e.has(s, PanelConfigTag) {
			continue
		}
		rs := e.guarded(s, func() []Result { return e.BackupSubscription(ctx, s, "") }, e.notTried(s, ""))
		e.progress(rs)
		results = append(results, rs...)
	}
	if ctx.Err() == nil && contains(e.Job.Sources, PanelConfigTag) && len(subs) > 0 {
		results = append(results, e.backupPanelConfigs(ctx, subs, runStarted)...)
	}
	return results
}

// JobRetentionFor is what the run's job keeps of sub, and whether its
// forget thins at all. A job with Keep everything (archive) never thins:
// thins is false and the retention empty, whatever the inventory gives
// for sub. Otherwise it is the subscription's own retention for the job
// when the inventory gives one (the extension's Inventory::KEEP_EVERYTHING
// among them), else the job's Keep table. It needs e.Job.
func (e Env) JobRetentionFor(sub inventory.Subscription) (keep config.Retention, thins bool) {
	if e.Job.Keep.Everything {
		return config.Retention{}, false
	}
	if sj, ok := sub.Job(e.Job.ID); ok && sj.Retention != nil {
		return *sj.Retention, true
	}
	return e.Job.Keep.Retention(), true
}

// KeepEverythingNote is the note of a forget of a job with Keep
// everything (archive), which runs no restic: no unlock, no forget and no
// prune.
const KeepEverythingNote = "the job keeps everything (archive); nothing was forgotten or pruned"

// ForgetJob runs forgetJob for every subscription the run's job covers
// (in inventory order), with the breaker. Without e.Job it forgets
// nothing. A job with Keep everything (archive) contacts no destination,
// so it goes round the breaker: each subscription gets its
// KeepEverythingNote result even when the breaker has given up on the
// job's destination, and the breaker counts none of them.
func (e Env) ForgetJob(ctx context.Context) []Result {
	if e.Job == nil {
		return []Result{}
	}
	if e.Job.Keep.Everything {
		results := []Result{}
		for _, s := range e.JobSubscriptions() {
			if ctx.Err() != nil {
				break
			}
			rs := []Result{e.forgetJob(ctx, s)}
			e.progress(rs)
			results = append(results, rs...)
		}
		return results
	}
	return e.eachRepository(ctx, e.JobSubscriptions(), "forget", func(s inventory.Subscription) Result { return e.forgetJob(ctx, s) })
}

// forgetJob thins the job's copies of sub in its repository at the job's
// destination to JobRetentionFor. A job with Keep everything (archive)
// thins nothing: its result is OK with KeepEverythingNote, given before
// any key, repository or restic, so no unlock, forget or prune runs.
// Otherwise it runs restic forget --tag job:<id> --host <server_id>
// (restic.ForgetJobArgs), so no snapshot of the 0.3.0 runs, of another
// job or of another host is ever considered, and prunes. A
// subscription without a key has nothing stored anywhere (a note). Its
// key may be the 0.3.0 one, so restic's exit 10 on the unlock (no
// repository at the job's destination) is the note NoRepositoryNote
// while no job at that repository has recorded a copy of sub
// (jobHasCopied), and fails once one has.
func (e Env) forgetJob(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, "", "forget")
	keep, thins := e.JobRetentionFor(sub)
	if !thins {
		res.OK = true
		res.Note = KeepEverythingNote
		return res
	}
	tag := JobTagPrefix + e.Job.ID
	args, err := restic.ForgetJobArgs(GroupBy, tag, e.Cfg.ServerID, keep, true)
	if err != nil {
		return failed(res, err)
	}
	r, dst, err := e.Runner(sub)
	if err != nil {
		return e.noRepository(res, sub, err)
	}
	if dst.Prune == "remote" {
		res.OK = true
		repo, _ := config.RedactRepository(dst.Repository)
		res.Note = fmt.Sprintf("pruning runs on the destination host (prune: remote); it must run, for the repository %s: restic %s",
			repo, strings.Join(args, " "))
		return res
	}
	// Exclusive: no other job's backup writes to the repository while
	// this one prunes it.
	release, err := e.lockRepository(ctx, sub, true)
	if err != nil {
		return failed(res, err)
	}
	defer release()
	if err := r.Unlock(ctx); err != nil {
		if restic.ExitCode(err) == restic.ExitNoRepository && !e.jobHasCopied(sub) {
			res.OK = true
			res.Note = NoRepositoryNote
			return res
		}
		return failed(res, err)
	}
	if err := r.ForgetJob(ctx, GroupBy, tag, keep, true); err != nil {
		return failed(res, err)
	}
	res.OK = true
	return res
}

// jobHasCopied is whether a copy of sub is recorded at the repository
// the run's job writes to (jobsCopiedAt): by this job or by any other
// job of the config at the same repository. An unreadable record counts
// as a copy, so a missing repository then fails.
func (e Env) jobHasCopied(sub inventory.Subscription) bool {
	ids, err := e.jobsCopiedAt(sub, e.Job.Destination)
	return err != nil || len(ids) > 0
}

// jobsCopiedAt lists, in the config's order, the jobs that write to the
// same repository as destination dest (sameRepository) and have recorded
// a copy of sub: an entry in jobs-copied.json (JobCopies), which a failed
// backup never clears, or a snapshot in state-jobs.json. Several jobs can
// share one subscription's repository (a duplicated job keeps its
// destination, and a 0.3.0 destination can be a job's), so a copy by any
// of them means the repository was made there. When no job of the config
// writes there and this is no job's run, nothing is read, so a config
// without jobs, or with jobs only elsewhere, keeps the 0.3.0 path. An
// error when either file cannot be read.
func (e Env) jobsCopiedAt(sub inventory.Subscription, dest string) ([]string, error) {
	var here []string
	for _, j := range e.Cfg.Jobs {
		if e.sameRepository(j.Destination, dest) {
			here = append(here, j.ID)
		}
	}
	if len(here) == 0 && e.Job == nil {
		return nil, nil
	}
	copies, err := ReadJobCopies(e.Cfg.StateDir)
	if err != nil {
		return nil, err
	}
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		return nil, err
	}
	var ids []string
	for _, id := range here {
		if _, ok := copies[id][sub.Name]; ok || hasSnapshot(js[id][sub.Name]) {
			ids = append(ids, id)
		}
	}
	return ids, nil
}

// hasSnapshot is whether a subscription's job results hold a backup with
// a snapshot.
func hasSnapshot(units map[string]map[string]Result) bool {
	for _, actions := range units {
		if r, ok := actions["backup"]; ok && r.Snapshot != "" {
			return true
		}
	}
	return false
}

// sameRepository is whether destinations a and b put a subscription's
// repository in one place: the same name, or the same repository (as
// coveredElsewhere compares them).
func (e Env) sameRepository(a, b string) bool {
	if a == b {
		return true
	}
	ra, rb := e.Cfg.Destinations[a].Repository, e.Cfg.Destinations[b].Repository
	return ra != "" && ra == rb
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

// JobCopies is jobs-copied.json: job id -> subscription -> the time of
// the last recorded backup of the job that made a snapshot.
type JobCopies map[string]map[string]time.Time

// ReadJobCopies reads jobs-copied.json; a missing file is no copies.
func ReadJobCopies(stateDir string) (JobCopies, error) {
	c := JobCopies{}
	b, err := os.ReadFile(filepath.Join(stateDir, JobCopiesFile))
	if errors.Is(err, fs.ErrNotExist) {
		return c, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(b, &c); err != nil {
		return nil, fmt.Errorf("%s: %w", JobCopiesFile, err)
	}
	return c, nil
}

// recordJobs merges results of job runs into state-jobs.json, keeping
// the newest good backup of each subscription and unit key under
// GoodAction (keepGood), and adds every backup that made a snapshot to
// jobs-copied.json first (written only when it changes). The caller
// holds state.lock.
func (e Env) recordJobs(results []Result) error {
	copies, err := ReadJobCopies(e.Cfg.StateDir)
	if err != nil {
		return err
	}
	changed := false
	for _, r := range results {
		if r.Action != "backup" || r.Snapshot == "" {
			continue
		}
		if copies[r.Job] == nil {
			copies[r.Job] = map[string]time.Time{}
		}
		if t, ok := copies[r.Job][r.Subscription]; !ok || r.Time.After(t) {
			copies[r.Job][r.Subscription] = r.Time
			changed = true
		}
	}
	if changed {
		if err := writeAtomic(e.Cfg.StateDir, JobCopiesFile, copies); err != nil {
			return err
		}
	}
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
	keepGood(js, results)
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
