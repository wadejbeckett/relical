package main

import (
	"context"
	"errors"
	"fmt"
	"io"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
)

// dueLocation is the zone of the jobs' Runs: the server's local time. A
// variable so that tests can fix it.
var dueLocation = time.Local

// runDue is backup --due, the command of the jobs timer: it starts every
// job whose time has come (job.DueOrder: on, with Runs, and due counted
// from its entry in jobs-due.json and its runs_since), in the order they
// fell due, one after another, each as backup --job runs it.
//
// It holds locks/backup-due.lock for the whole pass: a second pass does
// nothing, says so on stderr and exits 0. A config without jobs exits 0
// and writes nothing; a pass with nothing due writes nothing either (no
// run log line, no jobs-due.json), so the state directory is unchanged
// once the lock file exists. The run log is opened (openLog) only when
// the pass has something to say: a job started or skipped, or an error.
//
// Before each start the config is read again and the job started only if
// it is still there, on and due, so a job turned off, removed or moved
// to a later slot while an earlier job ran is not started; the inventory
// is loaded for each job when it starts (one that cannot be loaded fails
// the job and leaves it due). Its due slot is written to
// jobs-due.json (job.RecordDue, under state.lock) just before the job
// runs, and also when the job's own lock is held (a Run now still going:
// that due time is skipped, MODEL 1.2.4). A job not started because
// another run holds relical.lock stays due, with a note. Exit 1 when a
// job's run failed; an interrupted pass starts nothing more and exits 4
// (run's deferred check).
func runDue(ctx context.Context, cfgPath string, env job.Env, openLog func() *job.Log, stdout, stderr io.Writer) int {
	cfg := env.Cfg
	if len(cfg.Jobs) == 0 {
		return emitJSON(stdout, []job.Result{}, nil)
	}
	fail := func(err error) int { return emitJSON(stdout, nil, logError(openLog(), err)) }
	if err := env.Prepare(); err != nil {
		return fail(err)
	}
	unlock, err := job.LockDue(cfg.StateDir)
	if errors.Is(err, job.ErrDueRunning) {
		fmt.Fprintln(stderr, "note: another backup --due run holds locks/backup-due.lock, so this run did nothing")
		return emitJSON(stdout, []job.Result{}, nil)
	}
	if err != nil {
		return fail(err)
	}
	defer unlock()
	now := clock.Arithmetic()
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		return fail(err)
	}
	results := []job.Result{}
	for _, d := range job.DueOrder(cfg.Jobs, dues, dueLocation, now()) {
		if ctx.Err() != nil {
			break
		}
		rs, stop := startDueJob(ctx, cfgPath, d.Job.ID, env, now, openLog, stderr)
		results = append(results, rs...)
		if stop {
			break
		}
	}
	code := emitJSON(stdout, results, nil) // already logged as they came
	for _, r := range results {
		if !r.OK {
			code = 1
		}
	}
	return code
}

// startDueJob starts job id of backup --due when the config, read again
// now, still has it on and due. It returns the job's results (none when
// it is no longer due), and stop when the pass cannot go on (the config
// or jobs-due.json can no longer be read).
func startDueJob(ctx context.Context, cfgPath, id string, base job.Env, now func() time.Time, openLog func() *job.Log, stderr io.Writer) (results []job.Result, stop bool) {
	failed := func(err error) []job.Result {
		openLog().Error(fmt.Errorf("job %s: %w", id, err))
		return []job.Result{{Job: id, Action: "backup", Time: base.Now().UTC(), Error: err.Error()}}
	}
	noted := func(note string) []job.Result {
		openLog().Note(note)
		return []job.Result{{Job: id, Action: "backup", Time: base.Now().UTC(), OK: true, Note: note}}
	}
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return failed(err), true
	}
	j, ok := cfg.Job(id)
	if !ok {
		return nil, false
	}
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		return failed(err), true
	}
	slot, ok := job.JobDue(j, dueLocation, dues[id].Since, now())
	if !ok {
		return nil, false
	}
	env := job.Env{Cfg: cfg, Locator: locator.Pattern(cfg.MailboxPattern), Now: base.Now, ExtraEnv: base.ExtraEnv}
	if err := env.Prepare(); err != nil {
		return failed(err), false
	}
	at := slot.In(dueLocation).Format(time.RFC3339)
	unlock, err := lockJob(cfg.StateDir, id)
	switch {
	case errors.Is(err, job.ErrJobRunning):
		// Its previous run (a Run now) is still going: this due time is
		// skipped, and counts as served.
		if err := job.RecordDue(cfg.StateDir, id, slot, nil); err != nil {
			return failed(err), false
		}
		return noted(fmt.Sprintf("job %s is already running; its run due at %s was skipped", id, at)), false
	case errors.Is(err, job.ErrLocked):
		return noted(fmt.Sprintf("job %s was not started: another relical run holds the lock; it stays due for %s", id, at)), false
	case err != nil:
		return failed(err), false
	}
	defer unlock()
	// The inventory of this start; without it the job stays due, so the
	// next pass tries again.
	if env.Inv, err = inventory.Load(ctx, cfg); err != nil {
		return failed(err), false
	}
	started := env.Now()
	if err := job.RecordDue(cfg.StateDir, id, slot, &started); err != nil {
		// Not started: a start that cannot be recorded would be started
		// again by every pass.
		return failed(err), false
	}
	lg := openLog()
	lg.Note(fmt.Sprintf("job %s started, due at %s", id, at))
	if len(env.Inv.Skipped) > 0 {
		lg.Skipped(env.Inv.Skipped)
	}
	rs, err := runLockedJob(ctx, "backup", env, &j, false, lg, stderr)
	if err != nil {
		return failed(err), false
	}
	return rs, false
}
