// Package s2c3 is the throwaway prototype of task S2-C3: how several
// jobs run at once under a "Jobs at once" limit (MODEL 4.1 and 1.2.4).
// It is kept as the record of the choice and is not part of make test
// (it lives under testdata); run it with an explicit path:
//
//	go test -mod=vendor -count=1 -v ./internal/job/testdata/s2c3/
//
// Two designs are measured, each in real processes (the test binary
// started again in a role) against the fake restic:
//
//   - A, one process with places: one long-lived backup --due pass runs
//     each due job in a goroutine as soon as one of the places is free,
//     looks at what is due again every minute while any of its jobs runs,
//     and exits when none of its jobs runs and nothing is due (or, after
//     its lifetime cap, at the first moment none of its jobs runs).
//   - B, one process per job: backup --due only decides and starts each
//     due job as a process of its own, then exits; each job process waits
//     for a free place itself.
//
// In both, a place is an exclusive flock on locks/place-<n>.lock (n from
// 1 to Jobs at once), taken by every job run, a Run now in its own
// process included, so the limit holds across processes; the extension's
// RunLocks reads only locks/job-*.lock and ignores them. Every start
// decision reads config.json and jobs-due.json again (the job present,
// on and due), and every job run loads the inventory when it starts. Job
// runs take their job lock (locks/job-<id>.lock) and a place, never
// relical.lock (task S2-C5 drops it from job runs). A Run now that waits
// for a place holds locks/runnow-wait-<id>.lock, and design A's pass
// starts nothing while one is held, so a Run now takes the next place
// that frees before the pass's waiting due jobs. The prototype leaves
// out CleanStaging (the panel configuration's staging, which slice 2
// leaves out).
//
// The tests emulate relical-jobs.service (Type=oneshot): the timer
// elapses every 15 simulated minutes and an elapse while the service is
// active is dropped; with KillMode=control-group every process left in
// the unit when its main process exits is stopped. systemd-check.sh
// checks those facts against a real service manager.
//
// The result (numbers in docs/build/v2/S2-C3.json outside the
// repository): both designs keep the limit across processes, never start
// a job twice, and write state-jobs.json, jobs-copied.json, jobs-due.json
// and relical.log whole. Design B's job processes are stopped by
// KillMode=control-group when backup --due exits, so it works only with
// KillMode=process, which systemd recommends against and which leaves the
// job runs outside the unit (no stop on shutdown or upgrade, no bound).
// Design A is chosen: its unit needs TimeoutStartSec=infinity, so the
// pass bounds each job run itself (Options.JobLimit), and it starts due
// jobs within a minute instead of within 15.
package s2c3

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
)

// Loc is the zone of the jobs' Runs in the prototype.
var Loc = time.UTC

// Environment variables that carry a role's settings to a process.
const (
	EnvRole     = "S2C3_ROLE"     // due-a, due-b, job-b or run-now
	EnvConfig   = "S2C3_CONFIG"   // config.json
	EnvEvents   = "S2C3_EVENTS"   // the events file
	EnvPlaces   = "S2C3_PLACES"   // Jobs at once
	EnvCap      = "S2C3_CAP"      // design A's lifetime cap, in simulated seconds
	EnvJobLimit = "S2C3_JOBLIMIT" // design A: the longest a job run may take, simulated seconds
	EnvJob      = "S2C3_JOB"      // the job of job-b and run-now
	EnvReal0    = "S2C3_REAL0"    // the simulated clock: real start (Unix ns)
	EnvSim0     = "S2C3_SIM0"     // the simulated time at real start (Unix s)
	EnvScale    = "S2C3_SCALE"    // simulated seconds per real second
)

// Sim is a clock shared by every process of a run: simulated time runs
// Scale times faster than real time from Real0, when it was Sim0.
type Sim struct {
	Real0 time.Time
	Sim0  time.Time
	Scale float64
}

// Now is the simulated time.
func (s Sim) Now() time.Time {
	return s.Sim0.Add(time.Duration(float64(time.Since(s.Real0)) * s.Scale))
}

// Real is the real duration of simulated duration d.
func (s Sim) Real(d time.Duration) time.Duration {
	return time.Duration(float64(d) / s.Scale)
}

// Environ is the clock as environment variables.
func (s Sim) Environ() []string {
	return []string{
		EnvReal0 + "=" + strconv.FormatInt(s.Real0.UnixNano(), 10),
		EnvSim0 + "=" + strconv.FormatInt(s.Sim0.Unix(), 10),
		EnvScale + "=" + strconv.FormatFloat(s.Scale, 'f', -1, 64),
	}
}

// SimFromEnv reads the clock from the environment.
func SimFromEnv() (Sim, error) {
	r, err1 := strconv.ParseInt(os.Getenv(EnvReal0), 10, 64)
	s, err2 := strconv.ParseInt(os.Getenv(EnvSim0), 10, 64)
	f, err3 := strconv.ParseFloat(os.Getenv(EnvScale), 64)
	if err := errors.Join(err1, err2, err3); err != nil {
		return Sim{}, fmt.Errorf("simulated clock: %w", err)
	}
	return Sim{Real0: time.Unix(0, r), Sim0: time.Unix(s, 0).UTC(), Scale: f}, nil
}

// Event is one line of the events file, the prototype's own record of
// what each process did (the product writes none of it).
type Event struct {
	Real  int64  `json:"real"` // Unix ns
	Sim   string `json:"sim"`
	PID   int    `json:"pid"`
	Role  string `json:"role"`
	Ev    string `json:"ev"` // proc-start, proc-exit, start, end, skip, wait, not-started, spawn, note
	Job   string `json:"job,omitempty"`
	Due   string `json:"due,omitempty"` // the due slot of a due start; empty for a Run now
	Place int    `json:"place,omitempty"`
	N     int    `json:"n,omitempty"`           // end: the run's results
	OK    bool   `json:"ok,omitempty"`          // end: every result OK
	Intr  bool   `json:"interrupted,omitempty"` // end: the run was stopped
	Note  string `json:"note,omitempty"`
}

// Recorder appends events, each in one write to a file opened O_APPEND.
type Recorder struct {
	Path string
	Role string
	Sim  Sim
}

// Emit writes e.
func (r Recorder) Emit(e Event) {
	e.Real = time.Now().UnixNano()
	e.Sim = r.Sim.Now().Format(time.RFC3339)
	e.PID = os.Getpid()
	e.Role = r.Role
	b, _ := json.Marshal(e)
	f, err := os.OpenFile(r.Path, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
	if err != nil {
		fmt.Fprintln(os.Stderr, "events:", err)
		return
	}
	defer f.Close()
	f.Write(append(b, '\n'))
}

// flockNB takes an exclusive, non-blocking flock on path; ok false when
// another open file holds it.
func flockNB(path string) (unlock func(), ok bool, err error) {
	f, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, false, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) {
			return nil, false, nil
		}
		return nil, false, err
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, true, nil
}

// TakePlace takes the first free place of n: locks/place-<i>.lock. It
// returns 0 when every place is held.
func TakePlace(stateDir string, n int) (int, func(), error) {
	for i := 1; i <= n; i++ {
		unlock, ok, err := flockNB(filepath.Join(stateDir, "locks", fmt.Sprintf("place-%d.lock", i)))
		if err != nil {
			return 0, nil, err
		}
		if ok {
			return i, unlock, nil
		}
	}
	return 0, nil, nil
}

// runNowWaitLock is the lock a Run now holds while it waits for a place:
// locks/runnow-wait-<id>.lock (RunLocks reads only locks/job-*.lock).
func runNowWaitLock(stateDir, id string) string {
	return filepath.Join(stateDir, "locks", "runnow-wait-"+id+".lock")
}

// RunNowWaiting is whether a Run now waits for a place: one of the
// locks/runnow-wait-*.lock files is held. A file nobody holds is left
// from a Run now that has its place or has ended.
func RunNowWaiting(stateDir string) (bool, error) {
	paths, err := filepath.Glob(filepath.Join(stateDir, "locks", "runnow-wait-*.lock"))
	if err != nil {
		return false, err
	}
	for _, p := range paths {
		unlock, free, err := flockNB(p)
		if err != nil {
			return false, err
		}
		if !free {
			return true, nil
		}
		unlock()
	}
	return false, nil
}

// FakeEnv is the FAKE_* environment of this process, which the fake
// restic reads (job.Env.ExtraEnv).
func FakeEnv() map[string]string {
	m := map[string]string{}
	for _, kv := range os.Environ() {
		if k, v, ok := strings.Cut(kv, "="); ok && strings.HasPrefix(k, "FAKE_") {
			m[k] = v
		}
	}
	return m
}

// RunJob is one run of job j as backup --job runs it once its locks are
// held (cmd/relical runLockedJob, without relical.lock and the panel
// staging): the inventory is loaded now, each result reaches
// state-jobs.json (Record, under state.lock) and the job's own run log
// lines as it comes, then the job's forget unless the run was stopped.
func RunJob(ctx context.Context, cfg *config.Config, j config.Job, now func() time.Time) (results []job.Result, code int) {
	lg := job.OpenLog(cfg, "backup", []string{"--job", j.ID}, now)
	defer func() { lg.End(code) }()
	inv, err := inventory.Load(ctx, cfg)
	if err != nil {
		lg.Error(err)
		return nil, 1
	}
	env := job.Env{Cfg: cfg, Inv: inv, Locator: locator.Pattern(cfg.MailboxPattern), Now: now, ExtraEnv: FakeEnv()}
	env.Job = &j
	env.Breaker = job.NewBreaker()
	env.Progress = func(rs []job.Result) {
		if err := env.Record(rs); err != nil {
			fmt.Fprintln(os.Stderr, "warning: state not saved:", err)
		}
		for _, r := range rs {
			lg.Result(r)
		}
	}
	results = env.BackupJob(ctx)
	if ctx.Err() == nil {
		results = append(results, env.ForgetJob(ctx)...)
	}
	switch {
	case ctx.Err() != nil:
		code = 4
	default:
		for _, r := range results {
			if !r.OK {
				code = 1
			}
		}
	}
	return results, code
}

// Outcome is what a start decision found.
type Outcome int

const (
	Started Outcome = iota
	NotDue          // gone from the config, off, or no longer due
	NoPlace         // due, but every place is held
	Skipped         // due, but its job lock is held: that due time is served
	Failed          // the config or jobs-due.json could not be read
)

// Start is a job ready to run: its config, its due slot, its place, and
// the release of the place and the job lock.
type Start struct {
	Cfg     *config.Config
	Job     config.Job
	Slot    time.Time
	Place   int
	Release func()
}

// TryStart is one start decision for job id of a due pass: it reads
// config.json and jobs-due.json again, and starts nothing unless the job
// is still there, on and due now. A held job lock is a run still going:
// that due time is served (MODEL 1.2.4). Without a free place nothing is
// recorded and the job stays due. A start is recorded in jobs-due.json
// before it runs.
func TryStart(cfgPath, id string, places int, now time.Time) (Outcome, Start, error) {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return Failed, Start{}, err
	}
	j, ok := cfg.Job(id)
	if !ok {
		return NotDue, Start{}, nil
	}
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		return Failed, Start{}, err
	}
	slot, ok := job.JobDue(j, Loc, dues[id].Since, now)
	if !ok {
		return NotDue, Start{}, nil
	}
	unlockJob, err := job.JobLock(cfg.StateDir, id)
	if errors.Is(err, job.ErrJobRunning) {
		return Skipped, Start{Slot: slot}, job.RecordDue(cfg.StateDir, id, slot, nil)
	}
	if err != nil {
		return Failed, Start{}, err
	}
	place, unlockPlace, err := TakePlace(cfg.StateDir, places)
	if err != nil || place == 0 {
		unlockJob()
		return NoPlace, Start{Slot: slot}, err
	}
	release := func() { unlockPlace(); unlockJob() }
	started := now
	if err := job.RecordDue(cfg.StateDir, id, slot, &started); err != nil {
		release()
		return Failed, Start{}, err
	}
	return Started, Start{Cfg: cfg, Job: j, Slot: slot, Place: place, Release: release}, nil
}

// Options are a role's settings.
type Options struct {
	CfgPath string
	Places  int
	Cap     time.Duration // design A: simulated lifetime cap
	// JobLimit is design A's bound on one job run (simulated): its
	// unit has no TimeoutStartSec, so the pass stops a run that takes
	// longer, as the 20-hour TimeoutStartSec of relical-backup.service
	// and of a Run now's unit stops theirs. 0 is none.
	JobLimit time.Duration
	Tick     time.Duration // simulated: how often a waiting process looks again
	Sim      Sim
	Rec      Recorder
	// AfterNoPlace, when set, is called by design A's pass after each
	// start decision that found no free place (a test's seam).
	AfterNoPlace func(id string)
}

// sleep waits simulated d, or until ctx ends.
func (o Options) sleep(ctx context.Context, d time.Duration) {
	select {
	case <-ctx.Done():
	case <-time.After(o.Sim.Real(d)):
	}
}

func fmtSlot(t time.Time) string { return t.In(Loc).Format(time.RFC3339) }

// RunA is design A's backup --due: one process for the whole pass. It
// holds locks/backup-due.lock throughout (a second pass does nothing).
// Each tick it reads the config and jobs-due.json again and goes through
// the due jobs in the order they fell due: each is started in a goroutine
// when a place is free; the first without a place stops the tick, so a
// place that frees during the tick (one of its own runs ending between
// two start decisions) goes to the earlier job at the next tick, not to
// a later one. While a Run now waits for a place (its
// locks/runnow-wait-<id>.lock held) the pass starts nothing: the Run now
// takes the next place that frees, within its own poll, so the pass
// cannot take back every place it frees before a Run now looks. It exits when
// none of its jobs runs and nothing is due, and, once older than its cap,
// at the first moment none of its jobs runs; it never stops a running
// job, and before the cap it never stops starting due jobs.
func RunA(ctx context.Context, o Options) int {
	o.Rec.Emit(Event{Ev: "proc-start"})
	defer o.Rec.Emit(Event{Ev: "proc-exit"})
	cfg, err := config.Load(o.CfgPath)
	if err != nil {
		o.Rec.Emit(Event{Ev: "note", Note: err.Error()})
		return 1
	}
	if err := (job.Env{Cfg: cfg}).Prepare(); err != nil {
		o.Rec.Emit(Event{Ev: "note", Note: err.Error()})
		return 1
	}
	unlockDue, err := job.LockDue(cfg.StateDir)
	if errors.Is(err, job.ErrDueRunning) {
		o.Rec.Emit(Event{Ev: "note", Note: "backup-due.lock held"})
		return 0
	}
	if err != nil {
		o.Rec.Emit(Event{Ev: "note", Note: err.Error()})
		return 1
	}
	defer unlockDue()
	born := o.Sim.Now()
	running := map[string]bool{}
	waiting := map[string]time.Time{} // job -> the slot it waits a place for
	yielding := false                 // a Run now waited at the last look
	done := make(chan string, 64)
	code := 0
	finished := 0
	for ctx.Err() == nil {
		now := o.Sim.Now()
		cfg, err := config.Load(o.CfgPath)
		if err != nil {
			o.Rec.Emit(Event{Ev: "note", Note: "config: " + err.Error()})
			code = 1
			break
		}
		dues, err := job.ReadJobDues(cfg.StateDir)
		if err != nil {
			o.Rec.Emit(Event{Ev: "note", Note: "jobs-due.json: " + err.Error()})
			code = 1
			break
		}
		order := job.DueOrder(cfg.Jobs, dues, Loc, now)
		capped := now.Sub(born) >= o.Cap
		if len(running) == 0 && (capped || len(order) == 0) {
			if capped && len(order) > 0 {
				o.Rec.Emit(Event{Ev: "note", Note: "past its cap with none of its jobs running: exits, due jobs left to the next pass"})
			}
			break
		}
		// A job waiting for a place and no longer due (turned off,
		// removed, its Runs moved) is not started.
		dueNow := map[string]bool{}
		for _, d := range order {
			dueNow[d.Job.ID] = true
		}
		for id, slot := range waiting {
			if !dueNow[id] {
				o.Rec.Emit(Event{Ev: "not-started", Job: id, Due: fmtSlot(slot), Note: "no longer due when looked at again"})
				delete(waiting, id)
			}
		}
		runNow, err := RunNowWaiting(cfg.StateDir)
		if err != nil {
			o.Rec.Emit(Event{Ev: "note", Note: "locks: " + err.Error()})
			code = 1
			break
		}
		if runNow != yielding {
			yielding = runNow
			if runNow {
				o.Rec.Emit(Event{Ev: "yield", Note: "a Run now waits for a place: it goes first"})
			}
		}
		if runNow {
			order = nil
		}
		for _, d := range order {
			out, s, err := TryStart(o.CfgPath, d.Job.ID, o.Places, now)
			if err != nil {
				o.Rec.Emit(Event{Ev: "note", Job: d.Job.ID, Note: err.Error()})
			}
			stop := false
			switch out {
			case Started:
				delete(waiting, d.Job.ID)
				running[d.Job.ID] = true
				o.Rec.Emit(Event{Ev: "start", Job: s.Job.ID, Due: fmtSlot(s.Slot), Place: s.Place})
				go func(s Start) {
					jctx, cancel := ctx, context.CancelFunc(func() {})
					if o.JobLimit > 0 {
						jctx, cancel = context.WithTimeout(ctx, o.Sim.Real(o.JobLimit))
					}
					defer cancel()
					rs, c := RunJob(jctx, s.Cfg, s.Job, o.Sim.Now)
					o.Rec.Emit(Event{Ev: "end", Job: s.Job.ID, Due: fmtSlot(s.Slot), Place: s.Place, N: len(rs), OK: c == 0, Intr: c == 4})
					s.Release()
					done <- s.Job.ID
				}(s)
			case NoPlace:
				if w, ok := waiting[d.Job.ID]; !ok || !w.Equal(s.Slot) {
					waiting[d.Job.ID] = s.Slot
					o.Rec.Emit(Event{Ev: "wait", Job: d.Job.ID, Due: fmtSlot(s.Slot)})
				}
				if o.AfterNoPlace != nil {
					o.AfterNoPlace(d.Job.ID)
				}
				stop = true // keep the order the jobs fell due
			case Skipped:
				o.Rec.Emit(Event{Ev: "skip", Job: d.Job.ID, Due: fmtSlot(s.Slot), Note: "already running; this due time was skipped"})
			case Failed:
				code = 1
			}
			if stop {
				break
			}
		}
		select {
		case id := <-done:
			delete(running, id)
			finished++
		case <-time.After(o.Sim.Real(o.Tick)):
		case <-ctx.Done():
		}
	}
	for len(running) > 0 {
		delete(running, <-done)
		finished++
	}
	o.Rec.Emit(Event{Ev: "note", N: finished, Note: fmt.Sprintf("lived %s (simulated)", o.Sim.Now().Sub(born).Round(time.Minute))})
	return code
}

// RunBParent is design B's backup --due: it decides what is due, starts
// each due job as its own process (role job-b) and exits at once. A job
// whose process already waits for a place (its wait lock held) is not
// started again.
func RunBParent(ctx context.Context, o Options, self string) int {
	o.Rec.Emit(Event{Ev: "proc-start"})
	defer o.Rec.Emit(Event{Ev: "proc-exit"})
	cfg, err := config.Load(o.CfgPath)
	if err != nil {
		return 1
	}
	if err := (job.Env{Cfg: cfg}).Prepare(); err != nil {
		return 1
	}
	unlockDue, err := job.LockDue(cfg.StateDir)
	if errors.Is(err, job.ErrDueRunning) {
		return 0
	}
	if err != nil {
		return 1
	}
	defer unlockDue()
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		return 1
	}
	for _, d := range job.DueOrder(cfg.Jobs, dues, Loc, o.Sim.Now()) {
		unlock, free, err := flockNB(waitLock(cfg.StateDir, d.Job.ID))
		if err != nil {
			return 1
		}
		if !free {
			continue // its process waits for a place already
		}
		unlock()
		cmd := exec.Command(self, os.Args[1:]...)
		cmd.Env = append(os.Environ(), EnvRole+"=job-b", EnvJob+"="+d.Job.ID)
		cmd.Stdout, cmd.Stderr = os.Stdout, os.Stderr
		// Not Setsid: the child stays in this process's group, as it
		// stays in relical-jobs.service's cgroup under systemd.
		if err := cmd.Start(); err != nil {
			o.Rec.Emit(Event{Ev: "note", Job: d.Job.ID, Note: err.Error()})
			continue
		}
		o.Rec.Emit(Event{Ev: "spawn", Job: d.Job.ID, Due: fmtSlot(d.Slot), Note: strconv.Itoa(cmd.Process.Pid)})
		cmd.Process.Release()
	}
	return 0
}

func waitLock(stateDir, id string) string {
	return filepath.Join(stateDir, "locks", "wait-"+id+".lock")
}

// RunBJob is design B's job process: it holds its wait lock while it
// waits for a place, decides again (TryStart) each tick, and runs the job
// when it starts.
func RunBJob(ctx context.Context, o Options, id string) int {
	o.Rec.Emit(Event{Ev: "proc-start", Job: id})
	defer o.Rec.Emit(Event{Ev: "proc-exit", Job: id})
	cfg, err := config.Load(o.CfgPath)
	if err != nil {
		return 1
	}
	unlockWait, free, err := flockNB(waitLock(cfg.StateDir, id))
	if err != nil || !free {
		return 0
	}
	waited := time.Time{}
	for ctx.Err() == nil {
		out, s, err := TryStart(o.CfgPath, id, o.Places, o.Sim.Now())
		switch out {
		case Started:
			unlockWait()
			o.Rec.Emit(Event{Ev: "start", Job: id, Due: fmtSlot(s.Slot), Place: s.Place})
			rs, c := RunJob(ctx, s.Cfg, s.Job, o.Sim.Now)
			o.Rec.Emit(Event{Ev: "end", Job: id, Due: fmtSlot(s.Slot), Place: s.Place, N: len(rs), OK: c == 0, Intr: c == 4})
			s.Release()
			return c
		case NoPlace:
			if !waited.Equal(s.Slot) {
				waited = s.Slot
				o.Rec.Emit(Event{Ev: "wait", Job: id, Due: fmtSlot(s.Slot)})
			}
		case NotDue:
			if !waited.IsZero() {
				o.Rec.Emit(Event{Ev: "not-started", Job: id, Due: fmtSlot(waited), Note: "no longer due when looked at again"})
			}
			unlockWait()
			return 0
		case Skipped:
			unlockWait()
			o.Rec.Emit(Event{Ev: "skip", Job: id, Due: fmtSlot(s.Slot), Note: "already running; this due time was skipped"})
			return 0
		case Failed:
			unlockWait()
			o.Rec.Emit(Event{Ev: "note", Job: id, Note: fmt.Sprint(err)})
			return 1
		}
		o.sleep(ctx, o.Tick)
	}
	unlockWait()
	return 4
}

// RunNow is Run now (job-run.php's backup --job in its own transient
// unit): the job lock first (a run going: this start is skipped), then a
// place. While it waits for one it holds locks/runnow-wait-<id>.lock, so
// design A's pass leaves the next place that frees to it.
func RunNow(ctx context.Context, o Options, id string) int {
	o.Rec.Emit(Event{Ev: "proc-start", Job: id})
	defer o.Rec.Emit(Event{Ev: "proc-exit", Job: id})
	cfg, err := config.Load(o.CfgPath)
	if err != nil {
		return 1
	}
	j, ok := cfg.Job(id)
	if !ok {
		return 2
	}
	if err := (job.Env{Cfg: cfg}).Prepare(); err != nil {
		return 1
	}
	unlockJob, err := job.JobLock(cfg.StateDir, id)
	if errors.Is(err, job.ErrJobRunning) {
		o.Rec.Emit(Event{Ev: "skip", Job: id, Note: "Run now: already running; this start was skipped"})
		return 0
	}
	if err != nil {
		return 1
	}
	defer unlockJob()
	waited := false
	unlockWait := func() {}
	defer func() { unlockWait() }()
	for {
		place, unlockPlace, err := TakePlace(cfg.StateDir, o.Places)
		if err != nil {
			return 1
		}
		if place > 0 {
			unlockWait()
			unlockWait = func() {}
			o.Rec.Emit(Event{Ev: "start", Job: id, Place: place, Note: "Run now"})
			rs, c := RunJob(ctx, cfg, j, o.Sim.Now)
			o.Rec.Emit(Event{Ev: "end", Job: id, Place: place, N: len(rs), OK: c == 0, Intr: c == 4, Note: "Run now"})
			unlockPlace()
			return c
		}
		if !waited {
			waited = true
			unlock, ok, err := flockNB(runNowWaitLock(cfg.StateDir, id))
			if err != nil {
				return 1
			}
			if ok {
				unlockWait = unlock
			}
			o.Rec.Emit(Event{Ev: "wait", Job: id, Note: "Run now"})
		}
		o.sleep(ctx, o.Tick)
		if ctx.Err() != nil {
			return 4
		}
	}
}
