package main

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"sync"
	"sync/atomic"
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

// The bounds of job runs (contract 0.4.0, "Jobs at once"). Variables so
// that tests can shorten them.
var (
	// dueTick is how often a backup --due pass looks at what is due
	// again while it lives; it also looks at once when one of its runs
	// ends.
	dueTick = time.Minute
	// dueCap is the pass's lifetime cap: once older, it ends at the
	// first moment none of its own runs is going.
	dueCap = 20 * time.Hour
	// jobLimit is the longest one job run may take, from the moment it
	// has its place; the units have no start timeout, so the core stops
	// a run past it.
	jobLimit = 20 * time.Hour
	// placePoll is how often a Run now that waits for a place looks
	// again; placeWaitLimit is how long it waits before it gives up.
	placePoll      = time.Minute
	placeWaitLimit = 20 * time.Hour
)

// dueNow is the present of the due rule, read again at each look so the
// pass sees time move: the test clock of 4.3 where it is set.
func dueNow() time.Time { return clock.Arithmetic()() }

// runDue is backup --due, the command of the jobs timer. It holds
// locks/backup-due.lock for the whole pass: a second pass does nothing,
// says so on stderr and exits 0. A config without jobs exits 0 and writes
// nothing; a pass with nothing due writes nothing either (no run log
// line, no jobs-due.json), so the state directory is unchanged once the
// lock file exists. The pass's own run log is opened (openLog) only when
// it has something to say; each job it starts writes its own run log
// lines (start, results, end).
//
// The pass lives while it has work: at once, every dueTick, and whenever
// one of its runs ends, it reads config.json and jobs-due.json again and
// goes through the due jobs in the order they fell due (job.DueOrder).
// Each start takes the job's lock, then one of the Jobs at once places,
// then loads the inventory and records the start in jobs-due.json, and
// runs the job beside the others; the first due job without a free place
// ends the look, so places go in the order the jobs fell due. While a Run
// now waits for a place the pass starts nothing, so the Run now has the
// next one. It ends when none of its runs is going and nothing is due,
// or, past dueCap, at the first moment none of its runs is going. Exit 1
// when a result failed; a stopped pass starts nothing more, its runs end
// as interrupted, and it exits 4 (run's deferred check). It prints each
// run's results as the run ends (resultStream), all in one list.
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
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		return fail(err)
	}
	out := &resultStream{w: stdout}
	p := &jobsPass{
		cfgPath: cfgPath, base: env, openLog: openLog, stderr: &syncWriter{w: stderr}, out: out,
		cfg: cfg, dues: dues,
		running: map[string]*passRun{}, waiting: map[string]time.Time{}, givenUp: map[string]time.Time{}, forgetWaits: map[string]time.Time{},
		done: make(chan runEnd),
	}
	p.run(ctx)
	out.end()
	if out.failed {
		return 1
	}
	return 0
}

// resultStream prints a pass's results as they come, as one list that is
// byte for byte what emitJSON prints for it, so the pass keeps none of
// them however long it lives: the journal has each run's results when the
// run ends. It remembers only whether one failed, for the exit code.
type resultStream struct {
	w      io.Writer
	n      int
	failed bool
}

func (s *resultStream) add(rs ...job.Result) {
	for _, r := range rs {
		if !r.OK {
			s.failed = true
		}
		b, err := json.MarshalIndent(r, "  ", "  ")
		if err != nil {
			// A Result is plain data and always marshals; keep the list
			// whole if it ever did not.
			b, _ = json.Marshal(map[string]string{"job": r.Job, "error": err.Error()})
			s.failed = true
		}
		sep := ",\n  "
		if s.n == 0 {
			sep = "[\n  "
		}
		s.w.Write(append([]byte(sep), b...))
		s.n++
	}
}

// end closes the list: "[]" when it is empty.
func (s *resultStream) end() {
	if s.n == 0 {
		io.WriteString(s.w, "[]\n")
		return
	}
	io.WriteString(s.w, "\n]\n")
}

// syncWriter lets the runs of one pass write to one stderr.
type syncWriter struct {
	mu sync.Mutex
	w  io.Writer
}

func (s *syncWriter) Write(b []byte) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.w.Write(b)
}

// jobsPass is one backup --due pass. Its maps and out belong to the
// goroutine of run; each started job runs in a goroutine of its own and
// hands its results back through done.
type jobsPass struct {
	cfgPath string
	base    job.Env
	openLog func() *job.Log
	stderr  io.Writer
	// cfg and dues are the last config.json and jobs-due.json read.
	cfg  *config.Config
	dues job.JobDues
	// running are the jobs this pass runs now, until it has taken their
	// end in; waiting, the due jobs that found no free place, by the slot
	// they wait for; givenUp, the jobs whose start failed, by the slot
	// this pass no longer tries (the next pass does).
	running map[string]*passRun
	waiting map[string]time.Time
	givenUp map[string]time.Time
	// forgetWaits are the due jobs whose forget --job runs, by the slot
	// whose note was written.
	forgetWaits map[string]time.Time
	yielding    bool
	done        chan runEnd
	// out prints the results as they come.
	out *resultStream
}

type runEnd struct {
	id      string
	results []job.Result
}

// passRun is one run of the pass. Its job lock and place are let go only
// when the pass takes its end in (ended), never by the run's goroutine, so
// no look can start the job again while the pass still counts the first
// run as going. finished is set by the goroutine once the run's work is
// done (its forget and its run log's end line), before it hands its end
// over: a slot falling between the two is left due, not skipped.
type passRun struct {
	release  func()
	finished atomic.Bool
}

// look is what one look at the due jobs decided.
type look int

const (
	lookAgain     look = iota // look again at the next tick or run end
	lookEnd                   // none of its runs is going and nothing is to start: the pass ends
	lookStopStart             // config.json or jobs-due.json cannot be read: start nothing more
)

func (p *jobsPass) run(ctx context.Context) {
	born := time.Now()
	starting := true
	for {
		if ctx.Err() != nil {
			starting = false
		}
		if starting {
			switch p.look(ctx, time.Since(born) >= dueCap) {
			case lookEnd:
				return
			case lookStopStart:
				starting = false
			}
		}
		if !starting {
			if len(p.running) == 0 {
				return
			}
			p.ended(<-p.done)
			continue
		}
		select {
		case e := <-p.done:
			p.ended(e)
		case <-time.After(dueTick):
		case <-ctx.Done():
		}
	}
}

func (p *jobsPass) ended(e runEnd) {
	if r, ok := p.running[e.id]; ok {
		r.release()
		delete(p.running, e.id)
	}
	p.out.add(e.results...)
}

// failed gives job id a failed result with err, in the pass's run log.
func (p *jobsPass) failed(id string, err error) {
	if id != "" {
		p.openLog().Error(fmt.Errorf("job %s: %w", id, err))
	} else {
		p.openLog().Error(err)
	}
	p.out.add(job.Result{Job: id, Action: "backup", Time: p.base.Now().UTC(), Error: err.Error()})
}

// noted gives job id an OK result with note, in the pass's run log.
func (p *jobsPass) noted(id, note string) {
	p.openLog().Note(note)
	p.out.add(job.Result{Job: id, Action: "backup", Time: p.base.Now().UTC(), OK: true, Note: note})
}

// dueOrder is job.DueOrder without the jobs this pass gave up on for the
// slot they are due for.
func (p *jobsPass) dueOrder(cfg *config.Config, dues job.JobDues, now time.Time) []job.DueJob {
	var out []job.DueJob
	for _, d := range job.DueOrder(cfg.Jobs, dues, dueLocation, now) {
		if s, ok := p.givenUp[d.Job.ID]; ok && s.Equal(d.Slot) {
			continue
		}
		out = append(out, d)
	}
	return out
}

// served keeps the pass's copy of jobs-due.json as RecordDue left the
// file, so a look that can no longer read it names the right job.
func (p *jobsPass) served(id string, slot time.Time, started *time.Time) {
	e := p.dues[id]
	e.Since = slot
	if started != nil {
		e.Started = started
	}
	p.dues[id] = e
}

func slotText(s time.Time) string { return s.In(dueLocation).Format(time.RFC3339) }

// look is one look at what is due, in the order the jobs fell due.
func (p *jobsPass) look(ctx context.Context, capped bool) look {
	now := dueNow()
	cfg, err := config.Load(p.cfgPath)
	var dues job.JobDues
	if err == nil {
		dues, err = job.ReadJobDues(cfg.StateDir)
	}
	if err != nil {
		// The job that would have been started next fails with it.
		id := ""
		if o := p.dueOrder(p.cfg, p.dues, now); len(o) > 0 {
			id = o[0].Job.ID
		}
		p.failed(id, err)
		return lookStopStart
	}
	p.cfg, p.dues = cfg, dues
	order := p.dueOrder(cfg, dues, now)
	due := map[string]bool{}
	for _, d := range order {
		due[d.Job.ID] = true
	}
	// A job that waited for a place and is no longer due (turned off,
	// removed, its Runs moved) is not started.
	for id, slot := range p.waiting {
		if !due[id] {
			p.openLog().Note(fmt.Sprintf("job %s is no longer due; its run due at %s was not started", id, slotText(slot)))
			delete(p.waiting, id)
		}
	}
	if len(p.running) == 0 && (len(order) == 0 || capped) {
		if len(order) > 0 {
			p.openLog().Note(fmt.Sprintf("this pass has run for %s and none of its jobs is running: it ends, and the jobs still due wait for the next pass", dueCap))
		}
		return lookEnd
	}
	waiting, err := job.RunNowWaiting(cfg.StateDir)
	if err != nil {
		p.failed("", err)
		return lookStopStart
	}
	if waiting != p.yielding {
		p.yielding = waiting
		if waiting && len(order) > 0 {
			p.openLog().Note("a Run now waits for a free place: this pass starts no job until it has one")
		}
	}
	if waiting {
		return lookAgain
	}
	for _, d := range order {
		o := p.start(ctx, d.Job.ID, now)
		startDecided(d.Job.ID, o)
		switch o {
		case startNoPlace:
			// The places go in the order the jobs fell due: a place
			// that frees meanwhile is the earlier job's at the next look.
			return lookAgain
		case startStop:
			return lookStopStart
		}
	}
	return lookAgain
}

type startOutcome int

// startDecided is called after each start decision of a look, with the
// job and the outcome: a test's hook, which does nothing here.
var startDecided = func(id string, o startOutcome) {}

const (
	startDone    startOutcome = iota // started, skipped, not due or given up: go on to the next job
	startNoPlace                     // due, but every place is held
	startStop                        // config.json or jobs-due.json cannot be read
)

// start starts job id when config.json and jobs-due.json, read again now,
// still have it on and due: its lock, a place, the inventory, then its
// start recorded in jobs-due.json and the run in a goroutine. A job lock
// held by a backup still going (a Run now) serves and skips that due time
// (MODEL 1.2.4); one held by a forget --job, which makes no copy, leaves
// the job due, with a note once per slot. Without a free place nothing is
// recorded and the job stays due. The pass's own run of the job holds its
// lock until the pass has taken its end in: while that run goes the slot
// is served and skipped like a Run now's; once its work is done and only
// its end waits to be taken in, the job stays due, nothing recorded, and
// starts at the next look.
func (p *jobsPass) start(ctx context.Context, id string, now time.Time) startOutcome {
	cfg, err := config.Load(p.cfgPath)
	if err != nil {
		p.failed(id, err)
		return startStop
	}
	j, ok := cfg.Job(id)
	if !ok {
		return startDone
	}
	dues, err := job.ReadJobDues(cfg.StateDir)
	if err != nil {
		p.failed(id, err)
		return startStop
	}
	slot, ok := job.JobDue(j, dueLocation, dues[id].Since, now)
	if !ok {
		return startDone
	}
	giveUp := func(err error) startOutcome {
		p.givenUp[id] = slot
		delete(p.waiting, id)
		p.failed(id, err)
		return startDone
	}
	env := job.Env{Cfg: cfg, Locator: locator.Pattern(cfg.MailboxPattern), Now: p.base.Now, ExtraEnv: p.base.ExtraEnv}
	if err := env.Prepare(); err != nil {
		return giveUp(err)
	}
	unlockJob, err := job.JobLock(cfg.StateDir, id)
	if errors.Is(err, job.ErrJobRunning) {
		// A forget --job holds locks/forget-<id>.lock around the job's
		// lock. Read after the job's lock, so a forget that ended in
		// between is seen as gone and the job's lock is tried once more.
		forgetting, ferr := job.ForgetRunning(cfg.StateDir, id)
		switch {
		case ferr != nil:
			return giveUp(ferr)
		case forgetting:
			// A forget makes no copy: the job stays due and starts at a
			// look after the forget has ended.
			if w, ok := p.forgetWaits[id]; !ok || !w.Equal(slot) {
				p.forgetWaits[id] = slot
				p.openLog().Note(fmt.Sprintf("job %s is due at %s and waits for its forget --job run to end", id, slotText(slot)))
			}
			return startDone
		}
		unlockJob, err = job.JobLock(cfg.StateDir, id)
	}
	switch {
	case errors.Is(err, job.ErrJobRunning) && p.running[id] != nil && p.running[id].finished.Load():
		// The pass's own run of the job has ended and its end waits for
		// this look to be over: the job starts at the next look.
		return startDone
	case errors.Is(err, job.ErrJobRunning):
		// A backup of the job (a Run now, or the pass's own run) is
		// going, or waits for its place: it makes the copy of this due
		// time.
		delete(p.waiting, id)
		if err := job.RecordDue(cfg.StateDir, id, slot, nil); err != nil {
			return giveUp(err)
		}
		p.served(id, slot, nil)
		p.noted(id, fmt.Sprintf("job %s is already running; its run due at %s was skipped", id, slotText(slot)))
		return startDone
	case err != nil:
		return giveUp(err)
	}
	place, releasePlace, err := job.TakePlace(cfg.StateDir, cfg.Places())
	if err != nil {
		unlockJob()
		return giveUp(err)
	}
	if place == 0 {
		unlockJob()
		if w, ok := p.waiting[id]; !ok || !w.Equal(slot) {
			p.waiting[id] = slot
			p.openLog().Note(fmt.Sprintf("job %s is due at %s and waits for a free place (jobs at once: %d)", id, slotText(slot), cfg.Places()))
		}
		return startNoPlace
	}
	release := func() { releasePlace(); unlockJob() }
	// The inventory of this start; without it the job is left due for
	// the next pass.
	if env.Inv, err = inventory.Load(ctx, cfg); err != nil {
		release()
		return giveUp(err)
	}
	started := env.Now()
	if err := job.RecordDue(cfg.StateDir, id, slot, &started); err != nil {
		// Not started: a start that cannot be recorded would be started
		// again by every look.
		release()
		return giveUp(err)
	}
	p.served(id, slot, &started)
	delete(p.waiting, id)
	r := &passRun{release: release}
	p.running[id] = r
	p.openLog().Note(fmt.Sprintf("job %s started, due at %s", id, slotText(slot)))
	go func() {
		lg := job.OpenLog(cfg, "backup", []string{"--job", id}, env.Now)
		if len(env.Inv.Skipped) > 0 {
			lg.Skipped(env.Inv.Skipped)
		}
		rs, code := runJobLimited(ctx, "backup", env, &j, false, lg, p.stderr)
		lg.End(code)
		r.finished.Store(true)
		p.done <- runEnd{id: id, results: rs}
	}()
	return startDone
}

// runJobLimited is one run of job j under its lock and place (backup with
// its forget unless noForget, or forget alone: runLockedJob), stopped
// when it has taken jobLimit. A run past the limit ends as an
// interrupted run (no forget follows a stopped backup) and fails: a
// result with the error, in the run log. It returns the results and the
// run's exit code: 4 when ctx was stopped, 1 when a result failed.
func runJobLimited(ctx context.Context, cmd string, env job.Env, j *config.Job, noForget bool, lg *job.Log, stderr io.Writer) ([]job.Result, int) {
	jctx, cancel := context.WithTimeout(ctx, jobLimit)
	defer cancel()
	results, err := runLockedJob(jctx, cmd, env, j, noForget, lg, stderr)
	if err != nil {
		logError(lg, err)
		results = append(results, job.Result{Job: j.ID, Action: cmd, Time: env.Now().UTC(), Error: err.Error()})
	}
	if ctx.Err() == nil && jctx.Err() != nil {
		err := fmt.Errorf("job %s ran longer than the job limit of %s and was stopped", j.ID, jobLimit)
		logError(lg, err)
		results = append(results, job.Result{Job: j.ID, Action: cmd, Time: env.Now().UTC(), Error: err.Error()})
	}
	code := 0
	for _, r := range results {
		if !r.OK {
			code = 1
		}
	}
	if ctx.Err() != nil {
		code = exitInterrupted
	}
	return results, code
}

// errNoPlace is a Run now that waited placeWaitLimit for a place.
var errNoPlace = errors.New("no place became free")

// waitForPlace takes one of the Jobs at once places for a Run now of job
// id (backup --job, forget --job), which already holds the job's lock.
// When every place is held it holds locks/runnow-wait-<id>.lock, so the
// jobs pass leaves it the next place that frees, notes the wait in the
// run log, and looks again every placePoll. It gives up after
// placeWaitLimit (an error) and when ctx is stopped (ctx's error).
func waitForPlace(ctx context.Context, stateDir, id string, n int, lg *job.Log) (release func(), err error) {
	note := func(s string) {
		if lg != nil {
			lg.Note(s)
		}
	}
	start := time.Now()
	waited, holding := false, false
	releaseWait := func() {}
	defer func() { releaseWait() }()
	for {
		place, release, err := job.TakePlace(stateDir, n)
		if err != nil {
			return nil, err
		}
		if place > 0 {
			if waited {
				note(fmt.Sprintf("job %s has a free place after %s", id, time.Since(start).Round(time.Second)))
			}
			return release, nil
		}
		if !waited {
			waited = true
			note(fmt.Sprintf("job %s waits for a free place (jobs at once: %d)", id, n))
		}
		if !holding {
			// Held for a moment by the pass's look: tried again next time.
			waiting, ok, err := job.HoldRunNowWait(stateDir, id)
			if err != nil {
				return nil, err
			}
			if ok {
				holding, releaseWait = true, waiting
			}
		}
		left := placeWaitLimit - time.Since(start)
		if left <= 0 {
			return nil, fmt.Errorf("job %s did not start: %w in %s", id, errNoPlace, placeWaitLimit)
		}
		if left > placePoll {
			left = placePoll
		}
		select {
		case <-ctx.Done():
			note(fmt.Sprintf("job %s stopped waiting for a free place: the run was interrupted", id))
			return nil, ctx.Err()
		case <-time.After(left):
		}
	}
}
