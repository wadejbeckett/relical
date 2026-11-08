package archive

// due.go is `relical archive` (plan 5.8): `--due`, which evaluates the
// lifecycle under archive.lock and then copies every archive that is due,
// most overdue first, within the process time limit; and `--domain` /
// `--archive`, which copy one archive now. Each copy runs under its
// archive's run.lock (Copy); the weekly check slice and the run's watch
// file are written while Copy still holds it (CopyEnv.After). Nothing
// here takes relical.lock, the backup's run lock.

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// Back-off of an archive whose runs failed: 1, 2, 4, then 6 hours after
// the end of the last failed run (5.8).
var backoff = []time.Duration{time.Hour, 2 * time.Hour, 4 * time.Hour, 6 * time.Hour}

// estimateRuns is how many of an archive's latest successful runs give
// its time estimate: the shortest of them is what one more run costs at
// least, restic's round trips included (finding P2).
const estimateRuns = 8

// OneLockWait is how long `archive --domain` and `--archive` wait for the
// archive's run.lock (4.3).
var OneLockWait = 2 * time.Minute

// SchedEnv is what `relical archive` needs: the copy's environment (its
// Deadline, LockWait and After are set here), the configuration, and two
// clocks. Clock is the arithmetic clock of 4.3 (the due rule, the hold
// debounce and hold periods; clock.Arithmetic); Copy.Now stays the real
// clock of every recorded time.
type SchedEnv struct {
	Copy         CopyEnv
	Cfg          *config.Config
	Destinations Destinations
	Clock        func() time.Time
	// Progress, when set, gets each archive's result as soon as it is
	// known, so a run that is killed still leaves its evidence.
	Progress func(job.Result)
	// LoadInventory loads the inventory again for removal, which acts on
	// one no older than 10 minutes (plan 5.3 R0.1); InventoryAt is when
	// the process loaded the one it was given (zero: when it started).
	// Without LoadInventory, removal stops once that one is too old.
	LoadInventory func(context.Context) (inventory.Inventory, error)
	InventoryAt   time.Time
	// DestTime reads the destination's time for removal's clock check
	// (R0.4).
	DestTime DestTime

	// copy is Copy; tests replace it.
	copy func(ctx context.Context, env CopyEnv, d CopyDomain) CopyResult
	// checkRepo, when set, is the repository the weekly check uses;
	// tests replace it.
	checkRepo func(aid string) checkRepo
	// removalHooks are removal's test hooks.
	removalHooks *removalHooks
}

func (e *SchedEnv) clock() time.Time {
	if e.Clock != nil {
		return e.Clock()
	}
	return time.Now()
}

func (e *SchedEnv) run(ctx context.Context, env CopyEnv, d CopyDomain) CopyResult {
	if e.copy != nil {
		return e.copy(ctx, env, d)
	}
	return Copy(ctx, env, d)
}

func (e *SchedEnv) progress(r job.Result) {
	if e.Progress != nil {
		e.Progress(r)
	}
}

// Outcome of a whole `archive` process.
type ArchiveRun struct {
	// Results are one per archive the process ran or whose lifecycle it
	// changed or could not tell, in the order they were made.
	Results []job.Result
	// Notes are what the run log records beside the results: holds
	// blocked for the whole inventory, archives left for the next run.
	Notes []string
	// KeyCreated is set when the process made an archive key, so the key
	// escrow runs at its end (5.8).
	KeyCreated bool
	// Transitions is set when an archive changed lifecycle state.
	Transitions bool
}

// target is one archived domain of the inventory with what the due rule
// read about its archive.
type target struct {
	d        CopyDomain
	aid      string
	mode     string
	due      bool
	behind   bool
	overdue  time.Duration
	estimate time.Duration
	why      string
}

// Destinations resolves a destination name as an inventory gives it ("":
// the default destination) to the configured name and who owns it. This
// package never reads a destination itself (TestNoFileReadsConfigDestination);
// the command builds this from the configuration.
type Destinations func(name string) (resolved, owner string)

// domainOf builds the copy's view of an archived domain: the archive's
// destination (the subscription's archive destination, else the
// default) and who owns it.
func domainOf(dests Destinations, s inventory.Subscription, d inventory.ArchiveDomain) CopyDomain {
	name, owner := dests(s.Archive.Destination)
	return CopyDomain{Subscription: s, Domain: d, Destination: name, DestinationOwner: owner}
}

// targets lists every archived domain of the inventory's valid archive
// objects, in inventory order.
func targets(dests Destinations, inv inventory.Inventory) []target {
	var out []target
	for _, s := range inv.Subscriptions {
		if s.Archive == nil || s.ArchiveInvalid != "" {
			continue
		}
		for _, d := range s.Archive.Domains {
			out = append(out, target{d: domainOf(dests, s, d), mode: s.Archive.Mode})
		}
	}
	return out
}

// DueRule decides whether an archive is due (5.8): when its last runs
// failed, once the back-off after the last of them has passed; else when
// it is behind; else when now is at least its last successful run's start
// plus the interval less DueSlack. An archive that never succeeded is
// due. overdue orders the due archives (most overdue first); estimate is
// the shortest of its latest successful runs, the least one more run
// costs.
func DueRule(m index.Meta, runs []index.Run, intervalHours int, now time.Time) (due, behind bool, overdue, estimate time.Duration, why string) {
	if m.State != StateActive {
		return false, false, 0, 0, "the archive is " + m.State
	}
	var lastOK int64
	failed := 0
	var failedEnd int64
	var durations []time.Duration
	for _, r := range runs {
		switch r.Result {
		case index.RunOK:
			lastOK, failed = r.Start, 0
			if r.End >= r.Start {
				durations = append(durations, time.Duration(r.End-r.Start)*time.Second)
			}
		case index.RunFailed, index.RunRunning:
			// A run row still "running" is a process that died: it
			// counts as failed.
			failed++
			failedEnd = r.End
			if failedEnd < r.Start {
				failedEnd = r.Start
			}
		case index.RunInterrupted:
			failed = 0
		}
	}
	if n := len(durations); n > 0 {
		if n > estimateRuns {
			durations = durations[n-estimateRuns:]
		}
		estimate = durations[0]
		for _, d := range durations[1:] {
			if d < estimate {
				estimate = d
			}
		}
	}
	at := time.Unix
	if failed > 0 {
		wait := backoff[len(backoff)-1]
		if failed <= len(backoff) {
			wait = backoff[failed-1]
		}
		ready := at(failedEnd, 0).Add(wait)
		if now.Before(ready) {
			return false, false, 0, estimate, fmt.Sprintf("%d failed run(s) in a row: the next attempt is after %s", failed, stamp(ready))
		}
		return true, m.BehindBytes > 0, now.Sub(ready), estimate, ""
	}
	if m.BehindBytes > 0 {
		var since time.Duration
		if lastOK > 0 {
			since = now.Sub(at(lastOK, 0))
		}
		return true, true, since, estimate, ""
	}
	if lastOK == 0 {
		return true, false, now.Sub(at(m.StateSince, 0)), estimate, ""
	}
	if intervalHours <= 0 {
		intervalHours = int(m.IntervalSeen)
	}
	if intervalHours <= 0 {
		intervalHours = 24
	}
	dueAt := at(lastOK, 0).Add(time.Duration(intervalHours)*time.Hour - DueSlack)
	if now.Before(dueAt) {
		return false, false, 0, estimate, "next due at " + stamp(dueAt)
	}
	return true, false, now.Sub(dueAt), estimate, ""
}

// readDue reads an archive's meta and runs, read-only.
func readDue(p Paths, aid string) (index.Meta, []index.Run, error) {
	var m index.Meta
	var runs []index.Run
	err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		var err error
		if m, err = r.Meta(); err != nil {
			return err
		}
		return r.ForEachRun(func(run index.Run) error { runs = append(runs, run); return nil })
	})
	return m, runs, err
}

// assess applies the due rule to a target. A domain without an archive is
// due (its first run creates it); one whose archive cannot be found or
// read is due as well, so its copy reports why.
func (e *SchedEnv) assess(t *target, now time.Time) {
	if t.d.Domain.State != StateActive {
		t.why = "the domain is " + t.d.Domain.State + " in the inventory"
		return
	}
	o, found, err := Locate(e.Copy.Paths, t.d.Domain.GUID)
	if err != nil || !found {
		t.due, t.behind = true, err == nil
		return
	}
	t.aid = o.AID
	m, runs, err := readDue(e.Copy.Paths, o.AID)
	if err != nil {
		t.due = true
		return
	}
	interval := 0
	if a := t.d.Subscription.Archive; a != nil {
		interval = a.IntervalHours
	}
	t.due, t.behind, t.overdue, t.estimate, t.why = DueRule(m, runs, interval, now)
	if !m.FirstPassComplete && m.State == StateActive {
		// A first pass is the large run: it goes after the punctual
		// archives, so it never starves them.
		t.behind = t.behind || t.due
	}
}

// orderDue sorts the due targets: punctual archives before behind ones,
// each most overdue first.
func orderDue(ts []target) {
	sort.SliceStable(ts, func(i, j int) bool {
		a, b := ts[i], ts[j]
		if a.behind != b.behind {
			return !a.behind
		}
		if a.overdue != b.overdue {
			return a.overdue > b.overdue
		}
		return a.d.Domain.Name < b.d.Domain.Name
	})
}

// RunDue is `archive --due` (5.8), under archive.lock (due): the
// lifecycle is evaluated (and inventory-last.json written) from inv, the
// validated inventory this process loaded; then every archive that is
// due is copied, punctual ones first, each under its run.lock taken
// without waiting, until the time limit. A punctual archive whose
// measured runs take longer than the time left is left for the next run
// (leaveForNextRun). At most one archive gets its weekly check, after its
// copy.
func RunDue(ctx context.Context, due *DueLock, env SchedEnv, inv inventory.Inventory, noRemove bool) ArchiveRun {
	var out ArchiveRun
	start := env.Copy.now()
	deadline := start.Add(time.Duration(env.Cfg.Archive.MaxRunHours) * time.Hour)
	ev, err := Evaluate(ctx, due, env.Copy.Paths, func(context.Context) (inventory.Inventory, error) { return inv, nil }, env.clock())
	if err != nil {
		// The failure is in the output, the run log and the exit code,
		// not in state.json: no result records a successful evaluation
		// there, so a failed one would stay its last word for good.
		out.Results = append(out.Results, lifecycleFailure(env.Copy.now(), err))
		out.Notes = append(out.Notes, "the lifecycle could not be evaluated: "+err.Error())
	}
	if ev.HoldsBlocked != "" {
		out.Notes = append(out.Notes, ev.HoldsBlocked)
	}
	for _, pr := range ev.Problems {
		out.Notes = append(out.Notes, "an owner file could not be read: "+pr)
	}
	out.Transitions = ev.Transitions()
	lifecycle := map[string]Outcome{}
	for _, o := range ev.Outcomes {
		lifecycle[o.AID] = o
	}

	now := env.clock()
	ts := targets(env.Destinations, inv)
	var dueTs []target
	for i := range ts {
		env.assess(&ts[i], now)
		if ts[i].due {
			dueTs = append(dueTs, ts[i])
		}
	}
	orderDue(dueTs)
	copied := map[string]bool{}
	limit := time.Duration(env.Cfg.Archive.MaxRunHours) * time.Hour
	s := &scheduler{env: &env, due: true, noRemove: noRemove, deadline: deadline, fresh: env.fresh(inv, start)}
	for i, t := range dueTs {
		if ctx.Err() != nil {
			break
		}
		left := deadline.Sub(env.Copy.now())
		if left <= 0 {
			out.Notes = append(out.Notes, fmt.Sprintf("the time limit of %d hours was reached: %d due archives wait for the next run", env.Cfg.Archive.MaxRunHours, len(dueTs)-i))
			break
		}
		if leaveForNextRun(t, left, limit, i == 0) {
			out.Notes = append(out.Notes, fmt.Sprintf("archive of %s left for the next run: its runs take at least %s, more than the %s left of the time limit",
				t.d.Domain.Name, t.estimate.Round(time.Second), left.Round(time.Second)))
			continue
		}
		cenv := env.Copy
		cenv.Deadline, cenv.LockWait, cenv.After, cenv.Remove = deadline, 0, s.after(t), s.remover()
		res := env.run(ctx, cenv, t.d)
		if res.KeyCreated {
			out.KeyCreated = true
		}
		r := s.result(res, t, lifecycle[res.AID])
		copied[res.AID] = true
		out.Results = append(out.Results, r)
		env.progress(r)
	}
	// Archives the lifecycle moved, or whose domain state it could not
	// tell, and that were not copied, get a result of their own.
	for _, o := range ev.Outcomes {
		if copied[o.AID] || !(o.Transition || o.Failed || o.Err != nil) {
			continue
		}
		r := lifecycleResult(env.Copy.Paths, inv, o, env.Copy.now())
		out.Results = append(out.Results, r)
		env.progress(r)
	}
	return out
}

// leaveForNextRun decides whether a due archive waits for the next
// process because its measured runs take longer than the time left. Only
// a punctual archive waits, and only behind another archive of this
// process: a behind archive or one on its first pass copies what fits
// and continues next run (Copy stops at the deadline), and an estimate of
// the whole limit or more comes from a run that reached the limit, which
// says nothing about what one more run needs. So no archive is starved
// by its own long runs.
func leaveForNextRun(t target, left, limit time.Duration, first bool) bool {
	if first || t.behind || t.estimate >= limit {
		return false
	}
	return t.estimate > left
}

// RunOne is `archive --domain D` or `archive --archive A`: one archive
// copied now, waiting up to OneLockWait for its run.lock, whatever the
// due rule says. No lifecycle transition is evaluated.
func RunOne(ctx context.Context, env SchedEnv, inv inventory.Inventory, domain, aid string, noRemove bool) (ArchiveRun, error) {
	var out ArchiveRun
	t, err := findTarget(env.Destinations, env.Copy.Paths, inv, domain, aid)
	if err != nil {
		return out, err
	}
	start := env.Copy.now()
	s := &scheduler{env: &env, noRemove: noRemove, fresh: env.fresh(inv, start)}
	cenv := env.Copy
	cenv.Deadline = start.Add(time.Duration(env.Cfg.Archive.MaxRunHours) * time.Hour)
	cenv.LockWait, cenv.After, cenv.Remove = OneLockWait, s.after(t), s.remover()
	res := env.run(ctx, cenv, t.d)
	out.KeyCreated = res.KeyCreated
	r := s.result(res, t, Outcome{})
	if res.Skipped != "" {
		// Asked for by name, an archive that was not copied is a
		// failure: busy past the wait, or not active.
		r.OK, r.Error = false, res.Skipped+"; nothing was done"
		r.Note = ""
	}
	out.Results = append(out.Results, r)
	env.progress(r)
	return out, nil
}

// findTarget resolves --domain (a live archived domain of the inventory)
// or --archive (an archive whose binding the inventory lists).
func findTarget(dests Destinations, p Paths, inv inventory.Inventory, domain, aid string) (target, error) {
	if aid != "" {
		o, err := keys.ReadOwner(p.Keys, aid)
		if errors.Is(err, fs.ErrNotExist) {
			return target{}, fmt.Errorf("no archive %s", aid)
		}
		if err != nil {
			return target{}, err
		}
		if o.IsRetired() {
			return target{}, fmt.Errorf("archive %s was retired into %s; nothing was done", aid, o.Retired.Into)
		}
		s, d, ok := inv.ArchivedDomain(o.Binding)
		if !ok {
			return target{}, fmt.Errorf("the domain of archive %s (%s) is not listed with archiving on in the inventory; nothing was done", aid, o.DomainName)
		}
		return target{d: domainOf(dests, s, d), mode: s.Archive.Mode, aid: aid}, nil
	}
	for _, t := range targets(dests, inv) {
		if t.d.Domain.Name == domain {
			return t, nil
		}
	}
	return target{}, fmt.Errorf("domain %s is not listed with archiving on in the inventory; nothing was done", domain)
}

// lifecycleFailure is the result of an evaluation that could not run.
func lifecycleFailure(now time.Time, err error) job.Result {
	return job.Result{Subscription: config.ServerName, Unit: job.ArchiveUnit, Action: "lifecycle", Time: now.UTC(), Error: err.Error()}
}

// lifecycleResult is the result of an archive the lifecycle evaluation
// moved, or whose domain state it could not tell (ruling 2: a failed
// result saying nothing was done for it), when no copy ran for it.
func lifecycleResult(p Paths, inv inventory.Inventory, o Outcome, now time.Time) job.Result {
	sub := ""
	if s, _, ok := inv.ArchivedDomain(o.Binding); ok {
		sub = s.Name
	} else if sm, err := index.ReadSummary(p.Summary(o.AID)); err == nil {
		sub = sm.SubscriptionName
	}
	r := job.Result{Subscription: sub, Unit: job.ArchiveUnit, Action: "archive", Time: now.UTC(), OK: true, Note: o.Note,
		Archive: &job.ArchiveFacts{ID: o.AID, Domain: o.Domain, Warnings: []string{}, Alarms: []string{},
			Removal: job.Removal{State: job.RemovalSkipped, Reason: "nothing was copied for this archive in this run"}}}
	switch {
	case o.Err != nil:
		r.OK, r.Error = false, o.Err.Error()
	case o.Failed:
		r.OK, r.Error = false, o.Note+"; nothing was done for this archive"
	}
	return r
}

// scheduler holds what one `archive` process carries from one archive to
// the next.
type scheduler struct {
	env      *SchedEnv
	due      bool
	noRemove bool
	// checked is set once the process made its one archive check.
	checked bool
	// deadline is the time limit of a --due process: no check starts
	// at or after it (the check reads a part of every pack, and the
	// unit's timeout follows the limit closely).
	deadline time.Time
	// removal is what removal decided for the archive whose run.lock the
	// after hook holds; result reads it.
	removal job.Removal
	// fresh is the inventory removal checks against (R0.1).
	fresh *FreshInventory
	// plan is the clean-up plan removal carries out (archive-cleanup,
	// 5.4); "" for an archive run.
	plan string
}

// fresh keeps inv, which the process loaded (at InventoryAt, else at
// start), no older than 10 minutes for removal.
func (e *SchedEnv) fresh(inv inventory.Inventory, start time.Time) *FreshInventory {
	at := e.InventoryAt
	if at.IsZero() {
		at = start
	}
	load := e.LoadInventory
	if load == nil {
		load = func(context.Context) (inventory.Inventory, error) {
			return inventory.Inventory{}, errors.New("this process cannot load the inventory again")
		}
	}
	return NewFreshInventory(inv, at, load, e.Copy.now)
}

// remover is the removal hook of each copy (CopyEnv.Remove): --no-remove,
// and under --due the 20-hour spacing from the archive's last attempt
// (4.3), go to removal, which decides the rest.
func (s *scheduler) remover() func(ctx context.Context, x *Removing) job.Removal {
	return func(ctx context.Context, x *Removing) job.Removal {
		o := RemovalOptions{Inventory: s.fresh, Clock: s.env.clock, DestTime: s.env.DestTime, NoRemove: s.noRemove, Plan: s.plan, hooks: s.env.removalHooks}
		if s.due {
			if w, err := readWatch(s.env.Copy.Paths, x.AID()); err == nil {
				if last, ok := w.removalAttempted(); ok {
					o.NotBefore = last.Add(RemovalSpacing)
				}
			}
		}
		return x.Remove(ctx, o)
	}
}

// removalFor is what removal did with target t's archive after its
// copy: what the removal hook returned, else why it did not run.
func (s *scheduler) removalFor(t target, res *CopyResult) job.Removal {
	skip := func(why string) job.Removal { return job.Removal{State: job.RemovalSkipped, Reason: why} }
	switch {
	case res.Removal != nil:
		return *res.Removal
	case res.Skipped != "":
		return skip(res.Skipped)
	case !res.OK():
		return skip("the copy did not complete")
	case t.mode != ModeCopyDelete:
		return skip("mode is copy")
	}
	return skip("removal did not run")
}

// RemovalSpacing is the least time between two removal attempts on one
// archive under `archive --due` (5.3, 4.3).
const RemovalSpacing = 20 * time.Hour

// RemovalSpaced reports whether a removal attempt at now keeps the
// spacing from the last attempt; now is the arithmetic clock.
func RemovalSpaced(last, now time.Time) bool { return !now.Before(last.Add(RemovalSpacing)) }

// after returns the hook Copy runs while it still holds the archive's
// run.lock: removal's decision, the watch file, and (under --due) the
// weekly check of one archive per process, started only before the time
// limit; past it, a later process makes it.
func (s *scheduler) after(t target) func(ctx context.Context, lock *RunLock, res *CopyResult) {
	return func(ctx context.Context, lock *RunLock, res *CopyResult) {
		if res.AID == "" || lock.held(res.AID) != nil {
			s.removal = job.Removal{State: job.RemovalSkipped, Reason: "the copy did not complete"}
			return
		}
		p := s.env.Copy.Paths
		if res.Skipped == "" {
			s.dropPlans(p, res)
		}
		w, err := readWatch(p, res.AID)
		if err != nil {
			res.warn("the archive's watch file could not be read, so it starts again: %v", err)
			w = newWatch()
		}
		s.removal = s.removalFor(t, res)
		if s.due && !s.checked && res.OK() && res.Skipped == "" && ctx.Err() == nil && s.env.Copy.now().Before(s.deadline) {
			if s.check(ctx, lock, res) {
				s.checked = true
			}
		}
		if res.Skipped == "" {
			w.update(res, s.removal, t.mode, s.env.Copy.now())
			if err := writeWatch(p, lock, w); err != nil {
				res.warn("the archive's watch file could not be written: %v", err)
			}
		}
	}
}

// dropPlans deletes the clean-up plans of the archive that expired by
// the arithmetic clock, under the run's run.lock, so a plan, used or
// not, outlives its day by no more than the time to the archive's next
// run. An archive with no index yet has none.
func (s *scheduler) dropPlans(p Paths, res *CopyResult) {
	path := p.Index(res.AID)
	if _, err := os.Stat(path); errors.Is(err, fs.ErrNotExist) {
		return
	}
	if _, err := index.NewWriter(path).DropPlans(s.env.clock().Unix()); err != nil {
		res.warn("the expired clean-up plans could not be deleted: %v", err)
	}
}

// result is the job.Result of one archive's run (contract 4.3).
func (s *scheduler) result(res CopyResult, t target, lc Outcome) job.Result {
	r := job.Result{Subscription: res.Subscription, Unit: job.ArchiveUnit, Action: "archive", Time: s.env.Copy.now().UTC(),
		OK: res.OK(), Snapshot: res.Snapshot}
	if r.Subscription == "" {
		r.Subscription = t.d.Subscription.Name
	}
	removal := s.removal
	s.removal = job.Removal{}
	if removal.State == "" {
		removal = job.Removal{State: job.RemovalSkipped, Reason: "the copy did not complete"}
		if res.Skipped != "" {
			removal.Reason = res.Skipped
		}
	}
	aid := res.AID
	if aid == "" {
		aid = t.aid
	}
	r.Archive = &job.ArchiveFacts{ID: aid, Domain: res.Domain, RID: res.RID, Batches: res.Batches, Added: res.Added,
		NewContents: res.NewContents, NewBytes: res.NewBytes, Confirmed: res.Confirmed, Gone: res.Gone,
		BehindBytes: res.BehindBytes, Warnings: orEmpty(res.Warnings), Removal: removal, Alarms: orEmpty(res.Alarms),
		ClockSkewSeconds: res.ClockSkewSeconds}
	if r.Archive.Domain == "" {
		r.Archive.Domain = t.d.Domain.Name
	}
	var notes []string
	if lc.Note != "" && (lc.Transition || lc.Changed) {
		notes = append(notes, lc.Note)
	}
	switch {
	case res.Skipped != "" && s.due && !res.Busy && !res.Inactive:
		// Under --due only a busy or inactive archive is no failure (4.3):
		// a copy refused for another precondition (a full state file
		// system) fails, so the unit's failure notice reaches someone.
		r.OK, r.Error = false, res.Skipped+"; nothing was done"
	case res.Skipped != "":
		notes = append(notes, res.Skipped)
	case res.Interrupted:
		r.OK = false
		r.Error = "stopped by a signal; what was confirmed stays archived and the rest is copied by the next run"
	case len(res.Failures) > 0:
		r.Error = strings.Join(res.Failures, "; ")
	}
	switch {
	case removal.State == job.RemovalGrace:
		notes = append(notes, "removal waits for its grace period until "+removal.Due)
	case removal.State == job.RemovalStopped && s.plan == "":
		// A clean-up's stop is its error (RunCleanup): the next run
		// does not carry its plan.
		notes = append(notes, fmt.Sprintf("removal stopped after %d of %d messages; the rest waits for the next run", removal.Removed, removal.Candidates))
	case removal.State == job.RemovalDone && removal.Capped > 0:
		notes = append(notes, fmt.Sprintf("removal capped: %s wait for the next run", plural(removal.Capped, "message", "messages")))
	}
	if r.OK && (res.BehindBytes > 0 || res.Behind != "") {
		if res.BehindBytes > 0 {
			notes = append(notes, "behind: "+humanBytes(uint64(res.BehindBytes))+" left; continues next run")
		} else {
			notes = append(notes, "behind: "+res.Behind+"; continues next run")
		}
	}
	r.Note = strings.Join(notes, "; ")
	return r
}

func orEmpty(s []string) []string {
	if s == nil {
		return []string{}
	}
	return s
}

// InventoryMaxAge is how old the inventory removal acts on may be (5.3
// step 1): older, it is loaded again first.
const InventoryMaxAge = 10 * time.Minute

// FreshInventory keeps the inventory of a long run no older than
// InventoryMaxAge, for removal (plan 5.3 R0.1): Get reloads it when it is
// older, so a freeze or an end stops removal within minutes. A reload
// that fails returns the error and forgets the old inventory, so removal
// never acts on one that is too old.
type FreshInventory struct {
	load func(context.Context) (inventory.Inventory, error)
	now  func() time.Time
	inv  inventory.Inventory
	at   time.Time
	ok   bool
}

// NewFreshInventory starts from inv, loaded at at; load loads it again
// and now is the real clock.
func NewFreshInventory(inv inventory.Inventory, at time.Time, load func(context.Context) (inventory.Inventory, error), now func() time.Time) *FreshInventory {
	return &FreshInventory{load: load, now: now, inv: inv, at: at, ok: true}
}

// Get returns an inventory loaded within InventoryMaxAge, loading it
// again when needed.
func (f *FreshInventory) Get(ctx context.Context) (inventory.Inventory, error) {
	if f.ok && f.now().Sub(f.at) < InventoryMaxAge && !f.now().Before(f.at) {
		return f.inv, nil
	}
	f.ok = false
	inv, err := f.load(ctx)
	if err != nil {
		return inventory.Inventory{}, fmt.Errorf("the inventory could not be loaded again: %w", err)
	}
	f.inv, f.at, f.ok = inv, f.now(), true
	return inv, nil
}
