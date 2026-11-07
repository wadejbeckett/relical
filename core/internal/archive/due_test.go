package archive

import (
	"context"
	"errors"
	"fmt"
	"os"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
)

func run(start, end time.Time, r index.RunResult) index.Run {
	return index.Run{Start: start.Unix(), End: end.Unix(), Result: r}
}

func TestDueRule(t *testing.T) {
	now := t0
	active := index.Meta{State: StateActive, StateSince: now.Add(-48 * time.Hour).Unix()}
	ok := func(h float64, minutes int) index.Run {
		s := now.Add(-time.Duration(h * float64(time.Hour)))
		return run(s, s.Add(time.Duration(minutes)*time.Minute), index.RunOK)
	}
	failed := func(endAgo time.Duration) index.Run {
		return run(now.Add(-endAgo-10*time.Minute), now.Add(-endAgo), index.RunFailed)
	}
	behind := active
	behind.BehindBytes = 1 << 30
	frozen := active
	frozen.State = StateFrozen
	for _, c := range []struct {
		name     string
		m        index.Meta
		runs     []index.Run
		interval int
		due      bool
		behind   bool
		overdue  time.Duration
		estimate time.Duration
		why      string
	}{
		{name: "never ran", m: active, due: true, overdue: 48 * time.Hour},
		{name: "interval not passed", m: active, runs: []index.Run{ok(11, 5)}, interval: 12, why: "next due at 2026-11-06T03:35:00Z", estimate: 5 * time.Minute},
		{name: "due 30 minutes early", m: active, runs: []index.Run{ok(11.5, 5)}, interval: 12, due: true, estimate: 5 * time.Minute},
		{name: "overdue", m: active, runs: []index.Run{ok(14, 5)}, interval: 12, due: true, overdue: 150 * time.Minute, estimate: 5 * time.Minute},
		{name: "behind", m: behind, runs: []index.Run{ok(1, 50)}, interval: 12, due: true, behind: true, overdue: time.Hour, estimate: 50 * time.Minute},
		{name: "frozen", m: frozen, runs: []index.Run{ok(30, 5)}, interval: 12, why: "the archive is frozen"},
		{name: "one failure waits an hour", m: active, runs: []index.Run{ok(30, 5), failed(50 * time.Minute)}, interval: 12,
			why: "1 failed run(s) in a row: the next attempt is after 2026-11-06T03:15:00Z", estimate: 5 * time.Minute},
		{name: "one failure after an hour", m: active, runs: []index.Run{ok(30, 5), failed(61 * time.Minute)}, interval: 12, due: true,
			overdue: time.Minute, estimate: 5 * time.Minute},
		{name: "two failures wait two hours", m: active, runs: []index.Run{ok(30, 5), failed(5 * time.Hour), failed(119 * time.Minute)}, interval: 1,
			why: "2 failed run(s) in a row: the next attempt is after 2026-11-06T03:06:00Z", estimate: 5 * time.Minute},
		{name: "three failures wait four hours", m: active, runs: []index.Run{failed(9 * time.Hour), failed(8 * time.Hour), failed(3 * time.Hour)}, interval: 1,
			why: "3 failed run(s) in a row: the next attempt is after 2026-11-06T04:05:00Z"},
		{name: "six failures wait six hours", m: active, runs: []index.Run{failed(20 * time.Hour), failed(16 * time.Hour), failed(14 * time.Hour),
			failed(12 * time.Hour), failed(10 * time.Hour), failed(5 * time.Hour)}, interval: 1,
			why: "6 failed run(s) in a row: the next attempt is after 2026-11-06T04:05:00Z"},
		{name: "a dead process counts as failed", m: active, runs: []index.Run{ok(30, 5), {Start: now.Add(-30 * time.Minute).Unix(), Result: index.RunRunning}}, interval: 12,
			why: "1 failed run(s) in a row: the next attempt is after 2026-11-06T03:35:00Z", estimate: 5 * time.Minute},
		{name: "an interrupted run is no failure", m: active, runs: []index.Run{ok(30, 5), failed(20 * time.Minute), run(now.Add(-10*time.Minute), now.Add(-5*time.Minute), index.RunInterrupted)},
			interval: 12, due: true, overdue: 1110 * time.Minute, estimate: 5 * time.Minute},
		{name: "the estimate is the shortest recent run", m: active, runs: []index.Run{ok(100, 1), ok(90, 30), ok(80, 20), ok(70, 40), ok(60, 25),
			ok(50, 30), ok(40, 35), ok(30, 22), ok(20, 21), ok(13, 45)}, interval: 12, due: true, overdue: 90 * time.Minute, estimate: 20 * time.Minute},
	} {
		due, behind, overdue, estimate, why := DueRule(c.m, c.runs, c.interval, now)
		if due != c.due || behind != c.behind || overdue != c.overdue || estimate != c.estimate || why != c.why {
			t.Errorf("%s: due %v behind %v overdue %s estimate %s why %q", c.name, due, behind, overdue, estimate, why)
		}
	}
}

// due is a fixture of archives with run histories and an inventory,
// whose copies a stand-in records (and runs After under the archive's
// run.lock, as Copy does).
type dueFix struct {
	t      *testing.T
	p      Paths
	env    SchedEnv
	inv    inventory.Inventory
	clock  time.Time
	copied []string
	// take is how long each copy takes on the clock.
	take map[string]time.Duration
	// res, when set, gives the result of a domain's copy.
	res    map[string]func(r *CopyResult)
	checks *fakeCheck
}

// fakeCheck stands in for the archive repository in the weekly check: it
// records its calls and whether the archive's run.lock was held during
// the check.
type fakeCheck struct {
	p        Paths
	aid      string
	calls    []string
	err      error
	unlocked bool // the run.lock could be taken during the check
}

func (c *fakeCheck) Unlock(context.Context) error {
	c.calls = append(c.calls, c.aid+" unlock")
	return nil
}

func (c *fakeCheck) CheckSubset(_ context.Context, k, n int) error {
	c.calls = append(c.calls, fmt.Sprintf("%s check %d/%d", c.aid, k, n))
	if l, err := LockRun(c.p, c.aid, 0); err == nil {
		c.unlocked = true
		l.Release()
	}
	return c.err
}

func (c *fakeCheck) StatsRaw(context.Context) (uint64, error) {
	c.calls = append(c.calls, c.aid+" stats")
	return 4096, nil
}

const (
	guidD = "4d5e6f7a-8b9c-4d0e-9f1a-2b3c4d5e6f7a"
	guidE = "5e6f7a8b-9c0d-4e1f-8a2b-3c4d5e6f7a8b"
	aid3  = "a3333333333333333"
)

func newDueFix(t *testing.T) *dueFix {
	t.Helper()
	f := &dueFix{t: t, p: testPaths(t), clock: t0, take: map[string]time.Duration{}, res: map[string]func(*CopyResult){}}
	cfg := testConfig()
	cfg.Archive = config.DefaultArchive()
	f.env = SchedEnv{Copy: CopyEnv{Paths: f.p, Now: func() time.Time { return f.clock }}, Cfg: cfg, Destinations: testDestinations, Clock: func() time.Time { return f.clock }}
	f.env.copy = f.copy
	f.checks = &fakeCheck{p: f.p}
	f.env.checkRepo = func(aid string) checkRepo { f.checks.aid = aid; return f.checks }
	inv, err := loader(t, invJSON([]map[string]any{
		sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"), dom("23", guidB, "shop.example.test"),
			dom("30", guidC, "new.example.test"), dom("31", guidD, "quiet.example.test"), frozen(dom("32", guidE, "cold.example.test"))),
	}))(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	inv.Subscriptions[0].Archive.IntervalHours = 12
	f.inv = inv
	return f
}

func (f *dueFix) copy(ctx context.Context, env CopyEnv, d CopyDomain) CopyResult {
	f.copied = append(f.copied, d.Domain.Name)
	res := CopyResult{Domain: d.Domain.Name, Binding: d.Domain.GUID, Subscription: d.Subscription.Name, Warnings: []string{}, Alarms: []string{}}
	o, found, err := Locate(env.Paths, d.Domain.GUID)
	if err != nil {
		res.fail(err)
		return res
	}
	if found {
		res.AID = o.AID
		l, err := LockRun(env.Paths, o.AID, env.LockWait)
		if err != nil {
			res.Skipped, res.Busy = "busy: another relical process holds the archive's run.lock", true
			return res
		}
		defer l.Release()
		f.clock = f.clock.Add(f.take[d.Domain.Name])
		if fn := f.res[d.Domain.Name]; fn != nil {
			fn(&res)
		}
		if env.After != nil {
			env.After(ctx, l, &res)
		}
		return res
	}
	f.clock = f.clock.Add(f.take[d.Domain.Name])
	return res
}

// history gives archive aid a successful run that started ago and took
// took, and marks its first pass complete.
func (f *dueFix) history(aid string, ago, took time.Duration) {
	f.t.Helper()
	w := index.NewWriter(f.p.Index(aid))
	start := f.clock.Add(-ago)
	rseq, err := w.StartRun("r"+start.UTC().Format("20060102T150405Z")+"-000000", start.Unix())
	if err != nil {
		f.t.Fatal(err)
	}
	if err := w.EndRun(rseq, start.Add(took).Unix(), index.RunOK, true); err != nil {
		f.t.Fatal(err)
	}
	if err := w.UpdateMeta(func(m *index.Meta) error { m.FirstPassComplete = true; return nil }); err != nil {
		f.t.Fatal(err)
	}
}

// behind gives archive aid behind bytes, as a run that stopped before
// it copied everything leaves them.
func (f *dueFix) behind(aid string) {
	f.t.Helper()
	if err := index.NewWriter(f.p.Index(aid)).UpdateMeta(func(m *index.Meta) error { m.BehindBytes = 5 << 30; return nil }); err != nil {
		f.t.Fatal(err)
	}
}

func (f *dueFix) runDue() ArchiveRun {
	f.t.Helper()
	due, err := LockDue(f.p)
	if err != nil {
		f.t.Fatal(err)
	}
	defer due.Release()
	return RunDue(context.Background(), due, f.env, f.inv, false)
}

// Due archives are copied punctual first, most overdue first, then the
// behind ones (a first run is the large one), even a behind archive more
// overdue than every punctual one; an archive that is not due, or
// frozen, is not copied.
func TestRunDueOrder(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
	place(t, f.p, placed{aid: aid3, guid: guidD, domainID: "31", domain: "quiet.example.test"})
	f.history(aid1, 30*time.Hour, 5*time.Minute)
	f.behind(aid1)
	f.history(aid2, 13*time.Hour, 5*time.Minute)
	f.history(aid3, time.Hour, 5*time.Minute)
	out := f.runDue()
	if want := []string{"shop.example.test", "example.test", "new.example.test"}; !reflect.DeepEqual(f.copied, want) {
		t.Errorf("copied %q, want %q", f.copied, want)
	}
	if len(out.Results) != 3 {
		t.Fatalf("results %+v", out.Results)
	}
	for _, r := range out.Results {
		if r.Unit != job.ArchiveUnit || r.Action != "archive" || r.Archive == nil || r.Archive.Removal.State != job.RemovalSkipped ||
			(r.Archive.ID != "" && r.Archive.Removal.Reason != "mode is copy") {
			t.Errorf("%+v %+v", r, r.Archive)
		}
	}
}

// The time limit uses each archive's measured runs: an archive whose
// shortest recent run is longer than the time left waits for the next
// process; one without history starts while any time is left.
func TestRunDueTimeLimitUsesMeasuredRuns(t *testing.T) {
	f := newDueFix(t)
	f.env.Cfg.Archive.MaxRunHours = 1
	place(t, f.p, placed{aid: aid1, guid: guidA})
	place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
	f.history(aid1, 20*time.Hour, 40*time.Minute)
	f.history(aid2, 14*time.Hour, 30*time.Minute)
	f.take["example.test"] = 40 * time.Minute
	f.take["shop.example.test"] = 30 * time.Minute
	out := f.runDue()
	if want := []string{"example.test", "new.example.test", "quiet.example.test"}; !reflect.DeepEqual(f.copied, want) {
		t.Errorf("copied %q, want %q", f.copied, want)
	}
	if len(out.Notes) != 1 || !strings.Contains(out.Notes[0], "archive of shop.example.test left for the next run: its runs take at least 30m0s, more than the 20m0s left") {
		t.Errorf("notes %q", out.Notes)
	}
}

// A run that reached the time limit took the whole limit or more (the
// batch in progress at the deadline finishes after it), so it says
// nothing about what one more run needs: a behind archive, or the first
// archive of the process, is copied whatever its measured runs took.
func TestRunDueTimeLimitNeverStarvesALongArchive(t *testing.T) {
	t.Run("behind", func(t *testing.T) {
		f := newDueFix(t)
		f.env.Cfg.Archive.MaxRunHours = 20
		place(t, f.p, placed{aid: aid1, guid: guidA})
		place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
		f.history(aid1, 21*time.Hour, 20*time.Hour+10*time.Minute)
		f.behind(aid1)
		f.history(aid2, 13*time.Hour, time.Hour)
		f.take["shop.example.test"] = time.Hour
		out := f.runDue()
		if len(f.copied) < 2 || f.copied[0] != "shop.example.test" || f.copied[1] != "example.test" {
			t.Errorf("copied %q, notes %q", f.copied, out.Notes)
		}
	})
	t.Run("punctual after a run of the whole limit", func(t *testing.T) {
		// The run that finished catching up took the whole limit; the
		// archive is punctual now and not the first of the process.
		f := newDueFix(t)
		f.env.Cfg.Archive.MaxRunHours = 20
		place(t, f.p, placed{aid: aid1, guid: guidA})
		place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
		f.history(aid1, 21*time.Hour, 20*time.Hour+10*time.Minute)
		f.history(aid2, 40*time.Hour, time.Hour)
		f.take["shop.example.test"] = time.Hour
		out := f.runDue()
		if len(f.copied) < 2 || f.copied[0] != "shop.example.test" || f.copied[1] != "example.test" {
			t.Errorf("copied %q, notes %q", f.copied, out.Notes)
		}
	})
	t.Run("the first of the process", func(t *testing.T) {
		f := newDueFix(t)
		f.env.Cfg.Archive.MaxRunHours = 20
		place(t, f.p, placed{aid: aid1, guid: guidA})
		f.history(aid1, 21*time.Hour, 20*time.Hour+10*time.Minute)
		out := f.runDue()
		if len(f.copied) == 0 || f.copied[0] != "example.test" {
			t.Errorf("copied %q, notes %q", f.copied, out.Notes)
		}
	})
}

// Under --due only a busy archive, or one that is not active, is skipped
// without failing; a copy refused for any other precondition (a full
// state file system) is a failure, so the unit's failure notice fires.
func TestRunDueFailsARefusedCopy(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
	f.res["example.test"] = func(r *CopyResult) {
		r.Skipped = "the state file system has 1073741824 bytes free, the archive needs 2147483648"
	}
	f.res["shop.example.test"] = func(r *CopyResult) { r.Skipped, r.Inactive = "the archive is frozen", true }
	out := f.runDue()
	byDomain := map[string]job.Result{}
	for _, r := range out.Results {
		byDomain[r.Archive.Domain] = r
	}
	if r := byDomain["example.test"]; r.OK || r.Error != "the state file system has 1073741824 bytes free, the archive needs 2147483648; nothing was done" {
		t.Errorf("refused copy: %+v", r)
	}
	if r := byDomain["shop.example.test"]; !r.OK || r.Error != "" || r.Note != "the archive is frozen" {
		t.Errorf("inactive archive: %+v", r)
	}
}

// A lifecycle evaluation that fails is in the output and the run log, and
// the process fails, but it is not recorded in state.json, where nothing
// would ever record its success.
func TestRunDueLifecycleFailureStaysOutOfState(t *testing.T) {
	f := newDueFix(t)
	if err := os.MkdirAll(f.p.Ledger(), 0o700); err != nil {
		t.Fatal(err)
	}
	var recorded []job.Result
	f.env.Progress = func(r job.Result) { recorded = append(recorded, r) }
	out := f.runDue()
	var failed []job.Result
	for _, r := range out.Results {
		if r.Action == "lifecycle" {
			failed = append(failed, r)
		}
	}
	if len(failed) != 1 || failed[0].OK || !strings.Contains(failed[0].Error, "no archive changed state") {
		t.Fatalf("results %+v", out.Results)
	}
	for _, r := range recorded {
		if r.Action == "lifecycle" {
			t.Errorf("recorded %+v", r)
		}
	}
	if len(out.Notes) == 0 || !strings.HasPrefix(out.Notes[0], "the lifecycle could not be evaluated: no archive changed state") {
		t.Errorf("notes %q", out.Notes)
	}
}

// A cancelled run (SIGTERM) starts no further archive.
func TestRunDueStopsWhenInterrupted(t *testing.T) {
	f := newDueFix(t)
	ctx, cancel := context.WithCancel(context.Background())
	f.res["example.test"] = func(r *CopyResult) { cancel(); r.Interrupted = true }
	place(t, f.p, placed{aid: aid1, guid: guidA})
	due, err := LockDue(f.p)
	if err != nil {
		t.Fatal(err)
	}
	defer due.Release()
	out := RunDue(ctx, due, f.env, f.inv, false)
	if len(f.copied) != 1 || len(out.Results) != 1 || out.Results[0].OK || !strings.Contains(out.Results[0].Error, "stopped by a signal") {
		t.Errorf("copied %q, results %+v", f.copied, out.Results)
	}
}

// A busy archive (its run.lock held) is skipped by --due without failing.
func TestRunDueSkipsABusyArchive(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	l, err := LockRun(f.p, aid1, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Release()
	out := f.runDue()
	r := out.Results[0]
	if r.Archive.Domain != "example.test" || !r.OK || !strings.HasPrefix(r.Note, "busy") {
		t.Errorf("%+v", r)
	}
}

// Lifecycle transitions are evaluated by --due only, from its inventory:
// an archive absent from two inventories an hour apart is held, and gets
// a result of its own; --domain evaluates nothing.
func TestOnlyDueEvaluatesTheLifecycle(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid2, guid: guidC, domainID: "40", domain: "gone.example.test"})
	missing := func() {
		inv := f.inv
		inv.Subscriptions = append([]inventory.Subscription{}, f.inv.Subscriptions...)
		s := inv.Subscriptions[0]
		a := *s.Archive
		a.Domains = nil
		for _, d := range s.Archive.Domains {
			if d.GUID != guidC {
				a.Domains = append(a.Domains, d)
			}
		}
		s.Archive = &a
		inv.Subscriptions[0] = s
		f.inv = inv
	}
	missing()
	if _, err := RunOne(context.Background(), f.env, f.inv, "example.test", "", false); err != nil {
		t.Fatal(err)
	}
	if m := meta(t, f.p, aid2); m.AbsentCount != 0 {
		t.Fatalf("--domain evaluated the lifecycle: %+v", m)
	}
	f.runDue()
	f.clock = f.clock.Add(2 * time.Hour)
	out := f.runDue()
	if m := meta(t, f.p, aid2); m.State != StateHeld {
		t.Fatalf("not held: %+v", m)
	}
	var held *job.Result
	for i, r := range out.Results {
		if r.Archive != nil && r.Archive.ID == aid2 {
			held = &out.Results[i]
		}
	}
	if held == nil || !held.OK || !strings.Contains(held.Note, "held") || !out.Transitions {
		t.Errorf("no result for the held archive: %+v", out.Results)
	}
}

// Ruling 2: an archive whose domain state is unknown because of an
// invalid entry gets a failed result saying nothing was done for it; a
// website-files problem of a listed subscription fails nothing.
func TestRunDueFailsOnlyArchivesWhoseStateIsUnknown(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid2, guid: guidC, domainID: "40", domain: "gone.example.test", subID: "40"})
	f.inv.Subscriptions[0].Archive.Domains = f.inv.Subscriptions[0].Archive.Domains[:2]
	f.inv.Skipped = []inventory.Skip{
		{Name: "example.test", Reason: "website files: the panel did not answer", Invalid: true, ID: "17"},
		{Name: "gone.example.test", Reason: "Plesk could not report it", Invalid: true, ID: "40", GUIDs: inventory.NewGUIDList([]string{guidC})},
	}
	out := f.runDue()
	var failed []string
	for _, r := range out.Results {
		if !r.OK {
			failed = append(failed, r.Archive.ID+": "+r.Error)
		}
	}
	if len(failed) != 1 || !strings.HasPrefix(failed[0], aid2+": ") || !strings.HasSuffix(failed[0], "nothing was done for this archive") {
		t.Errorf("failed results %q", failed)
	}
}

// --domain and --archive copy one archive whatever the due rule says; a
// domain that is not listed, or an archive whose domain is not, is an
// error; an archive that is not active fails.
func TestRunOne(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	f.history(aid1, time.Hour, time.Minute)
	if out, err := RunOne(context.Background(), f.env, f.inv, "", aid1, false); err != nil || len(out.Results) != 1 || !out.Results[0].OK {
		t.Fatalf("%+v %v", out, err)
	}
	if !reflect.DeepEqual(f.copied, []string{"example.test"}) {
		t.Errorf("copied %q", f.copied)
	}
	if _, err := RunOne(context.Background(), f.env, f.inv, "other.example.test", "", false); err == nil || !strings.Contains(err.Error(), "not listed with archiving on") {
		t.Errorf("%v", err)
	}
	place(t, f.p, placed{aid: aid2, guid: guidE, domainID: "32", domain: "cold.example.test"})
	f.res["cold.example.test"] = func(r *CopyResult) { r.Skipped = "the domain is frozen in the inventory" }
	out, err := RunOne(context.Background(), f.env, f.inv, "cold.example.test", "", false)
	if err != nil || out.Results[0].OK || out.Results[0].Error != "the domain is frozen in the inventory; nothing was done" {
		t.Errorf("%+v %v", out.Results, err)
	}
}

func TestRemovalDecision(t *testing.T) {
	now := t0
	w := newWatch()
	ok := &CopyResult{}
	del := target{mode: "copy-delete"}
	for _, c := range []struct {
		name string
		s    scheduler
		t    target
		res  *CopyResult
		at   string
		want string
	}{
		{"copy mode", scheduler{due: true}, target{mode: "copy"}, ok, "", "mode is copy"},
		{"no remove", scheduler{noRemove: true}, del, ok, "", "--no-remove was given"},
		{"failed copy", scheduler{}, del, &CopyResult{Failures: []string{"x"}}, "", "the copy did not complete"},
		{"busy", scheduler{due: true}, del, &CopyResult{Skipped: "busy: x"}, "", "busy: x"},
		{"due within 20 hours", scheduler{due: true}, del, ok, stamp(now.Add(-19 * time.Hour)), "removal ran less than 20 hours ago; it runs again after 2026-11-06T04:05:00Z"},
		{"due after 20 hours", scheduler{due: true}, del, ok, stamp(now.Add(-20 * time.Hour)), RemovalNotBuilt},
		{"--domain within 20 hours", scheduler{}, del, ok, stamp(now.Add(-time.Hour)), RemovalNotBuilt},
	} {
		w.RemovalAttempted = c.at
		got := c.s.removalFor(c.t, c.res, w, now)
		if got.State != job.RemovalSkipped || got.Reason != c.want {
			t.Errorf("%s: %+v", c.name, got)
		}
	}
}

func TestFreshInventory(t *testing.T) {
	now := t0
	loads := 0
	var fail error
	f := NewFreshInventory(inventory.Inventory{Version: 1}, now, func(context.Context) (inventory.Inventory, error) {
		loads++
		return inventory.Inventory{Version: 2}, fail
	}, func() time.Time { return now })
	if inv, err := f.Get(context.Background()); err != nil || inv.Version != 1 || loads != 0 {
		t.Fatalf("%+v %v %d", inv, err, loads)
	}
	now = now.Add(InventoryMaxAge)
	if inv, err := f.Get(context.Background()); err != nil || inv.Version != 2 || loads != 1 {
		t.Fatalf("%+v %v %d", inv, err, loads)
	}
	now = now.Add(InventoryMaxAge)
	fail = errors.New("the panel did not answer")
	if _, err := f.Get(context.Background()); err == nil {
		t.Fatal("a failed reload gave an inventory")
	}
	fail = nil
	now = now.Add(time.Minute)
	if inv, err := f.Get(context.Background()); err != nil || inv.Version != 2 || loads != 3 {
		t.Fatalf("after a failed reload: %+v %v %d", inv, err, loads)
	}
}
