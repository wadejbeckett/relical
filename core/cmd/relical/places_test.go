package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
)

// Jobs at once (contract 0.4.0, "Jobs at once"): every job run takes one
// of the config's places after its job lock, the pass's due runs and a
// Run now (backup --job, forget --job in a process of its own) alike.

const (
	childVar     = "RELICAL_TEST_CHILD"      // the arguments of runChild, as JSON
	childPollVar = "RELICAL_TEST_CHILD_POLL" // placePoll in the child
)

// runChild runs relical with the arguments in childVar, stopped by
// SIGTERM as under systemd.
func runChild() int {
	var args []string
	if err := json.Unmarshal([]byte(os.Getenv(childVar)), &args); err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 2
	}
	if d, err := time.ParseDuration(os.Getenv(childPollVar)); err == nil {
		placePoll = d
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	return run(ctx, args, os.Stdout, os.Stderr)
}

// child is relical started as a process of its own.
type child struct {
	cmd  *exec.Cmd
	out  bytes.Buffer
	errs bytes.Buffer
	done chan int
}

// startChild starts relical with args in a process of its own; a Run now
// looks for a free place every 50 ms.
func startChild(t *testing.T, args ...string) *child {
	t.Helper()
	b, _ := json.Marshal(args)
	c := &child{done: make(chan int, 1)}
	c.cmd = exec.Command(os.Args[0], "-test.run=^$")
	c.cmd.Env = append(os.Environ(), childVar+"="+string(b), childPollVar+"=50ms")
	c.cmd.Stdout, c.cmd.Stderr = &c.out, &c.errs
	if err := c.cmd.Start(); err != nil {
		t.Fatal(err)
	}
	go func() {
		c.cmd.Wait()
		c.done <- c.cmd.ProcessState.ExitCode()
	}()
	t.Cleanup(func() {
		c.cmd.Process.Kill()
	})
	return c
}

// wait waits for the child's exit and returns its code and output.
func (c *child) wait(t *testing.T) (int, string) {
	t.Helper()
	select {
	case code := <-c.done:
		return code, c.out.String() + c.errs.String()
	case <-time.After(60 * time.Second):
		t.Fatalf("the child did not end: %s%s", c.out.String(), c.errs.String())
	}
	return 0, ""
}

// gate stands in front of the config's restic and holds the backup of
// each job whose hold file exists until the test lets it go. Its events
// file gets "+<job>" when a job's backup reaches restic and "-<job>" when
// it ends.
type gate struct {
	t   *testing.T
	dir string
}

// Each job also gets a destination of its own, so the jobs of these tests
// share no repository and never wait for each other's repository lock
// (a forget waits for every backup of its repository, contract 0.4.0,
// "The repository lock"): only the places keep them apart.
func newGate(t *testing.T, cfgPath string) gate {
	t.Helper()
	g := gate{t: t, dir: t.TempDir()}
	var real string
	editConfig(t, cfgPath, func(c map[string]any) {
		real = c["restic_bin"].(string)
		c["restic_bin"] = filepath.Join(g.dir, "restic")
		dests := c["destinations"].(map[string]any)
		for _, j := range c["jobs"].([]any) {
			j := j.(map[string]any)
			name := "jd-" + j["id"].(string)
			dests[name] = map[string]any{"repository": "/jobrepo-" + j["id"].(string) + "/{subscription}", "prune": "local"}
			j["destination"] = name
		}
	})
	script := fmt.Sprintf(`#!/bin/sh
case " $* " in
  *" backup "*)
    id=$(printf '%%s\n' "$*" | sed -n 's/.*--tag job:\([a-z0-9-]*\).*/\1/p')
    if [ -n "$id" ]; then
      echo "+$id" >> %[1]s/events
      if [ -e %[1]s/hold-$id ]; then
        : > %[1]s/held-$id
        while [ -e %[1]s/hold-$id ]; do sleep 0.02; done
      fi
      %[2]s "$@"
      rc=$?
      echo "-$id" >> %[1]s/events
      exit $rc
    fi ;;
esac
exec %[2]s "$@"
`, g.dir, real)
	if err := os.WriteFile(filepath.Join(g.dir, "restic"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	return g
}

func (g gate) hold(ids ...string) {
	for _, id := range ids {
		os.WriteFile(filepath.Join(g.dir, "hold-"+id), nil, 0o600)
	}
}

func (g gate) release(ids ...string) {
	for _, id := range ids {
		os.Remove(filepath.Join(g.dir, "hold-"+id))
	}
}

// waitHeld waits until the backup of each job is held.
func (g gate) waitHeld(ids ...string) {
	g.t.Helper()
	for _, id := range ids {
		if !eventually(func() bool {
			_, err := os.Stat(filepath.Join(g.dir, "held-"+id))
			return err == nil
		}) {
			g.t.Fatalf("job %s's backup never reached restic; events %v\n%s", id, g.events(), fakeLog())
		}
	}
}

func (g gate) events() []string {
	b, _ := os.ReadFile(filepath.Join(g.dir, "events"))
	return strings.Fields(string(b))
}

func (g gate) reached(id string) bool {
	for _, e := range g.events() {
		if e == "+"+id {
			return true
		}
	}
	return false
}

// mostAtOnce is the most job backups that were in restic at once.
func (g gate) mostAtOnce() int {
	n, most := 0, 0
	for _, e := range g.events() {
		if e[0] == '+' {
			n++
		} else {
			n--
		}
		if n > most {
			most = n
		}
	}
	return most
}

// eventually polls cond for up to 30 seconds.
func eventually(cond func() bool) bool {
	for i := 0; i < 1500; i++ {
		if cond() {
			return true
		}
		time.Sleep(20 * time.Millisecond)
	}
	return false
}

// settle gives the pass and the children time to do what they would
// wrongly do: several of their looks, and more than the second after
// which a wait for a lock another run held for a moment (the key lock of
// a subscription's first copy) is tried again.
func settle() { time.Sleep(1500 * time.Millisecond) }

// runLog reads relical.log.
func runLog(state string) string {
	b, _ := os.ReadFile(filepath.Join(state, job.LogName))
	return string(b)
}

// fastLooks makes the pass look again every 20 ms.
func fastLooks(t *testing.T) {
	saved := dueTick
	dueTick = 20 * time.Millisecond
	t.Cleanup(func() { dueTick = saved })
}

type passOutcome struct {
	code int
	rs   []job.Result
	out  string
}

// startPass runs backup --due in this process at now on the test clock.
func startPass(t *testing.T, cfgPath string, now time.Time) <-chan passOutcome {
	t.Helper()
	t.Setenv(clock.TestNowVar, fmt.Sprint(now.Unix()))
	done := make(chan passOutcome, 1)
	go func() {
		code, out, errs := runCLIErr("-config", cfgPath, "backup", "--due")
		var rs []job.Result
		json.Unmarshal([]byte(out), &rs)
		done <- passOutcome{code, rs, out + errs}
	}()
	return done
}

func waitPass(t *testing.T, done <-chan passOutcome) passOutcome {
	t.Helper()
	select {
	case o := <-done:
		return o
	case <-time.After(60 * time.Second):
		t.Fatalf("the pass did not end:\n%s", fakeLog())
	}
	return passOutcome{}
}

// Three due jobs with the default of 2 places: the two that fell due
// first run at once, the third waits (a note in the run log) and starts
// when one of them ends, while the other still runs.
func TestJobsAtOnceRunsTwoThenTheThird(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	// In the config's order j3, j2, j1; they fell due j1, j2, j3.
	cfg, state := dueConfig(t,
		dueJob("j3", hourlyRuns(0), nov1, true),    // 10:00
		dueJob("j2", dailyAt("09:30"), nov1, true), // 09:30
		dueJob("j1", dailyAt("09:00"), nov1, true), // 09:00
	)
	g := newGate(t, cfg)
	g.hold("j1", "j2", "j3")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("j1", "j2")
	settle()
	if g.reached("j3") {
		t.Fatalf("a third job started with 2 places: %v", g.events())
	}
	if lg := runLog(state); !strings.Contains(lg, "job j3 is due at 2026-11-12T10:00:00Z and waits for a free place (jobs at once: 2)") {
		t.Errorf("no note of the wait:\n%s", lg)
	}
	if _, ok := readDues(t, state)["j3"]; ok {
		t.Errorf("j3's start recorded while it waits: %+v", readDues(t, state))
	}
	g.release("j2")
	g.waitHeld("j3")
	if _, err := os.Stat(filepath.Join(g.dir, "held-j1")); err != nil {
		t.Errorf("j1 ended before j3 started")
	}
	g.release("j1", "j3")
	o := waitPass(t, done)
	if o.code != 0 || len(o.rs) != 6 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	if g.mostAtOnce() != 2 {
		t.Errorf("most at once %d: %v", g.mostAtOnce(), g.events())
	}
	// j3 reached restic only after j2's backup ended.
	ev := strings.Join(g.events(), " ")
	if strings.Index(ev, "-j2") > strings.Index(ev, "+j3") {
		t.Errorf("j3 started before j2 ended: %s", ev)
	}
	for _, id := range []string{"j1", "j2", "j3"} {
		if e := readDues(t, state)[id]; e.Started == nil {
			t.Errorf("%s: %+v", id, e)
		}
	}
	// Each run writes its own lines: a start line with --job and an end
	// line; every line is whole JSON.
	lg := runLog(state)
	for _, id := range []string{"j1", "j2", "j3"} {
		if !strings.Contains(lg, `"args":["--job","`+id+`"]`) {
			t.Errorf("no start line of %s's run:\n%s", id, lg)
		}
	}
	ends := 0
	for _, l := range strings.Split(strings.TrimSpace(lg), "\n") {
		var line job.LogLine
		if err := json.Unmarshal([]byte(l), &line); err != nil {
			t.Errorf("not a whole line: %q", l)
		}
		if line.Event == "end" {
			ends++
		}
	}
	if ends != 4 {
		t.Errorf("%d end lines, want the pass's and three runs':\n%s", ends, lg)
	}
}

// With jobs_at_once 1 the due runs go one by one.
func TestJobsAtOnceOne(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", hourlyRuns(0), day(0, 0), true))
	oneAtATime(t, cfg)
	g := newGate(t, cfg)
	g.hold("j1")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("j1")
	settle()
	if g.reached("j2") {
		t.Fatalf("a second job started with 1 place: %v", g.events())
	}
	if e := readDues(t, state)["j2"]; e.Started != nil {
		t.Fatalf("j2 started with 1 place: %+v", e)
	}
	if lg := runLog(state); !strings.Contains(lg, "job j2 is due at 2026-11-12T10:00:00Z and waits for a free place (jobs at once: 1)") {
		t.Errorf("no note of the wait:\n%s", lg)
	}
	g.release("j1")
	if o := waitPass(t, done); o.code != 0 || g.mostAtOnce() != 1 || strings.Join(g.events(), " ") != "+j1 -j1 +j2 -j2" {
		t.Fatalf("exit %d, events %v: %s", o.code, g.events(), o.out)
	}
}

// A Run now (backup --job in a process of its own) while two due jobs
// hold both places waits for a free place with a note in its run log,
// holding its job lock, so a second Run now of it is skipped; a Run now
// of a job the pass runs is skipped. The next place that frees goes to
// the waiting Run now, before a due job that waits in the pass.
func TestARunNowWaitsForAPlace(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("j1", dailyAt("09:00"), nov1, true),
		dueJob("j2", dailyAt("09:30"), nov1, true),
		dueJob("j4", hourlyRuns(0), nov1, true),
		dueJob("j3", nil, nov1, true), // Run now only
	)
	fastLooks(t)
	g := newGate(t, cfg)
	g.hold("j1", "j2", "j3")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("j1", "j2")
	runNow := startChild(t, "-config", cfg, "backup", "--job", "j3")
	if !eventually(func() bool {
		return strings.Contains(runLog(state), "job j3 waits for a free place (jobs at once: 2)")
	}) {
		t.Fatalf("no note of the Run now's wait:\n%s", runLog(state))
	}
	settle()
	if g.reached("j3") || g.reached("j4") {
		t.Fatalf("started without a free place: %v", g.events())
	}
	if _, err := job.JobLock(state, "j3"); !errors.Is(err, job.ErrJobRunning) {
		t.Errorf("the waiting Run now does not hold its job lock: %v", err)
	}
	if code, out := runCLI("-config", cfg, "backup", "--job", "j3"); code != 0 || !strings.Contains(out, "job j3 is already running; this start was skipped") {
		t.Errorf("a second Run now of j3: %d %s", code, out)
	}
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1"); code != 0 || !strings.Contains(out, "job j1 is already running; this start was skipped") {
		t.Errorf("a Run now of j1, which the pass runs: %d %s", code, out)
	}
	g.release("j1")
	g.waitHeld("j3")
	settle()
	if g.reached("j4") {
		t.Fatalf("the due job took a place before the waiting Run now: %v", g.events())
	}
	g.release("j3")
	if code, out := runNow.wait(t); code != 0 {
		t.Fatalf("Run now: exit %d %s", code, out)
	}
	g.release("j2")
	o := waitPass(t, done)
	if o.code != 0 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	ev := strings.Join(g.events(), " ")
	if strings.Index(ev, "+j3") > strings.Index(ev, "+j4") || g.mostAtOnce() != 2 {
		t.Errorf("events %s, most at once %d", ev, g.mostAtOnce())
	}
	lg := runLog(state)
	for _, w := range []string{"job j3 has a free place after ", "a Run now waits for a free place: this pass starts no job until it has one"} {
		if !strings.Contains(lg, w) {
			t.Errorf("the run log has no %q:\n%s", w, lg)
		}
	}
	if strings.Contains(lg, "waiting for the repository") {
		t.Errorf("a wait for a place written as a wait for the repository:\n%s", lg)
	}
	if e := readDues(t, state)["j3"]; e.Started != nil {
		t.Errorf("a Run now moved the schedule: %+v", e)
	}
}

// forget --job is a job run: it takes a place and waits for one like a
// backup, with the place note, not the repository note.
func TestAForgetJobTakesAPlace(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", nil, day(0, 0), true))
	oneAtATime(t, cfg)
	g := newGate(t, cfg)
	g.hold("j1")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("j1")
	forget := startChild(t, "-config", cfg, "forget", "--job", "j2")
	if !eventually(func() bool {
		return strings.Contains(runLog(state), "job j2 waits for a free place (jobs at once: 1)")
	}) {
		t.Fatalf("no note of the forget's wait:\n%s", runLog(state))
	}
	settle()
	if strings.Contains(fakeLog(), "job:j2") {
		t.Fatalf("forget --job ran without a place:\n%s", fakeLog())
	}
	g.release("j1")
	if code, out := forget.wait(t); code != 0 || !strings.Contains(out, `"forget"`) {
		t.Fatalf("forget --job: exit %d %s", code, out)
	}
	if !strings.Contains(fakeLog(), "forget --tag job:j2") {
		t.Errorf("forget --job did not run:\n%s", fakeLog())
	}
	if o := waitPass(t, done); o.code != 0 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	if lg := runLog(state); strings.Contains(lg, "waiting for the repository") || !strings.Contains(lg, "job j2 has a free place after ") {
		t.Errorf("the run log:\n%s", lg)
	}
}

// A Run now stopped while it waits for a place runs nothing and exits 4,
// with a note; one that waits placeWaitLimit gives up, exit 1, with an
// error in the run log.
func TestARunNowWaitEnds(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", nil, day(0, 0), true))
	oneAtATime(t, cfg)
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	_, release, err := job.TakePlace(state, 1)
	if err != nil {
		t.Fatal(err)
	}
	defer release()
	runNow := startChild(t, "-config", cfg, "backup", "--job", "j1")
	if !eventually(func() bool { return strings.Contains(runLog(state), "job j1 waits for a free place") }) {
		t.Fatalf("no wait:\n%s", runLog(state))
	}
	runNow.cmd.Process.Signal(syscall.SIGTERM)
	if code, out := runNow.wait(t); code != exitInterrupted || strings.TrimSpace(strings.Split(out, "\n")[0]) != "[]" {
		t.Fatalf("exit %d: %s", code, out)
	}
	if !strings.Contains(runLog(state), "job j1 stopped waiting for a free place: the run was interrupted") || fakeLog() != "" {
		t.Errorf("%s\n%s", runLog(state), fakeLog())
	}
	saved, savedPoll := placeWaitLimit, placePoll
	placeWaitLimit, placePoll = 200*time.Millisecond, 20*time.Millisecond
	t.Cleanup(func() { placeWaitLimit, placePoll = saved, savedPoll })
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	if code != 1 || !strings.Contains(out, "job j1 did not start: no place became free in 200ms") || fakeLog() != "" {
		t.Fatalf("exit %d: %s", code, out)
	}
	if !strings.Contains(runLog(state), "job j1 did not start: no place became free in 200ms") {
		t.Errorf("%s", runLog(state))
	}
	if _, err := job.JobLock(state, "j1"); err != nil {
		t.Errorf("the job lock was kept: %v", err)
	}
}

// A job turned off before its slot, while another job of the pass runs,
// does not start when its slot comes; one that falls due while a long
// job holds a place starts at the pass's next look, beside the long job.
func TestThePassLooksAgainWhileItsJobsRun(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("jlong", dailyAt("09:00"), nov1, true),
		dueJob("jhour", hourlyRuns(15), day(10, 0), true),
		dueJob("joff", dailyAt("10:30"), day(10, 0), true),
	)
	fastLooks(t)
	g := newGate(t, cfg)
	g.hold("jlong")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("jlong")
	editConfig(t, cfg, func(c map[string]any) { c["jobs"].([]any)[2].(map[string]any)["enabled"] = false })
	// The clock moves: jhour falls due at 10:15, joff (off) at 10:30.
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 40).Unix()))
	if !eventually(func() bool { return strings.Contains(strings.Join(g.events(), " "), "-jhour") }) {
		t.Fatalf("jhour did not start beside jlong: %v", g.events())
	}
	if _, err := os.Stat(filepath.Join(g.dir, "held-jlong")); err != nil {
		t.Fatal("jlong ended first")
	}
	// The next hour's slot too.
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(11, 16).Unix()))
	if !eventually(func() bool { return strings.Count(strings.Join(g.events(), " "), "-jhour") == 2 }) {
		t.Fatalf("jhour's 11:15 run did not start: %v", g.events())
	}
	settle()
	g.release("jlong")
	o := waitPass(t, done)
	if o.code != 0 || g.reached("joff") {
		t.Fatalf("exit %d, events %v: %s", o.code, g.events(), o.out)
	}
	if e := readDues(t, state)["jhour"]; !e.Since.Equal(day(11, 15)) {
		t.Errorf("jhour: %+v", e)
	}
	if _, ok := readDues(t, state)["joff"]; ok {
		t.Errorf("joff served: %+v", readDues(t, state))
	}
}

// Past its cap the pass ends at the first moment none of its runs is
// going, even with a due job waiting for a place held by a Run now; the
// cap never stops a running job nor starts beside it.
func TestTheCapEndsAPass(t *testing.T) {
	saved := dueCap
	dueCap = 300 * time.Millisecond
	t.Cleanup(func() { dueCap = saved })
	fastLooks(t)
	t.Run("a due job waits behind a Run now", func(t *testing.T) {
		cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j9", nil, day(0, 0), true))
		oneAtATime(t, cfg)
		g := newGate(t, cfg)
		g.hold("j9")
		runNow := startChild(t, "-config", cfg, "backup", "--job", "j9")
		g.waitHeld("j9")
		o := waitPass(t, startPass(t, cfg, day(10, 10)))
		if o.code != 0 || len(o.rs) != 0 || g.reached("j1") {
			t.Fatalf("exit %d, events %v: %s", o.code, g.events(), o.out)
		}
		if _, ok := readDues(t, state)["j1"]; ok {
			t.Errorf("j1 served: %+v", readDues(t, state))
		}
		if lg := runLog(state); !strings.Contains(lg, "this pass has run for 300ms and none of its jobs is running: it ends, and the jobs still due wait for the next pass") {
			t.Errorf("%s", lg)
		}
		g.release("j9")
		runNow.wait(t)
		// The next pass starts it.
		if o := waitPass(t, startPass(t, cfg, day(10, 25))); o.code != 0 || !g.reached("j1") {
			t.Errorf("exit %d: %s", o.code, o.out)
		}
	})
	t.Run("its own run outlives the cap", func(t *testing.T) {
		nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
		cfg, _ := dueConfig(t, dueJob("jlong", dailyAt("09:00"), nov1, true), dueJob("jhour", hourlyRuns(15), day(10, 0), true))
		g := newGate(t, cfg)
		g.hold("jlong")
		done := startPass(t, cfg, day(10, 10))
		g.waitHeld("jlong")
		time.Sleep(2 * dueCap)
		t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 20).Unix()))
		if !eventually(func() bool { return g.reached("jhour") }) {
			t.Fatalf("the capped pass stopped starting beside its running job: %v", g.events())
		}
		g.release("jlong")
		if o := waitPass(t, done); o.code != 0 || len(o.rs) != 4 {
			t.Fatalf("exit %d: %s", o.code, o.out)
		}
	})
}

// A run that takes longer than the job limit is stopped as an
// interrupted run (no forget) and fails, while the other jobs go on;
// the same for a Run now.
func TestTheJobLimitStopsARun(t *testing.T) {
	saved := jobLimit
	// Long enough for j2's run, whose waits for a lock another run holds
	// for a moment are tried again every second.
	jobLimit = 3 * time.Second
	t.Cleanup(func() { jobLimit = saved })
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", hourlyRuns(0), day(0, 0), true))
	g := newGate(t, cfg)
	g.hold("j1")
	o := waitPass(t, startPass(t, cfg, day(10, 10)))
	if o.code != 1 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	limit := "job j1 ran longer than the job limit of 3s and was stopped"
	var j1Failed, j2OK int
	for _, r := range o.rs {
		switch {
		case r.Job == "j1" && r.Error == limit:
			j1Failed++
		case r.Job == "j2" && r.OK:
			j2OK++
		}
	}
	if j1Failed != 1 || j2OK != 2 {
		t.Errorf("results %+v", o.rs)
	}
	if strings.Contains(fakeLog(), "forget --tag job:j1") || !strings.Contains(fakeLog(), "forget --tag job:j2") {
		t.Errorf("forgets:\n%s", fakeLog())
	}
	if lg := runLog(state); !strings.Contains(lg, limit) {
		t.Errorf("%s", lg)
	}
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	if code != 1 || !strings.Contains(out, limit) {
		t.Errorf("Run now: exit %d %s", code, out)
	}
	g.release("j1")
}

// The bounds in the code are the ones the contract's "Jobs at once"
// gives, and its jobs unit has exactly the [Service] lines the pass
// needs: no start timeout, every run inside the unit.
func TestJobsAtOnceMatchesTheContract(t *testing.T) {
	b, err := os.ReadFile(filepath.Join(repoRoot, "docs", "contract", "0.4.0.md"))
	if err != nil {
		t.Fatal(err)
	}
	doc := string(b)
	start := strings.Index(doc, "\n### Jobs at once\n")
	if start < 0 {
		t.Fatal("no Jobs at once subsection")
	}
	sec := doc[start+1:]
	sec = sec[:strings.Index(sec, "\n### The repository lock\n")]
	if dueTick != time.Minute || placePoll != time.Minute || dueCap != 20*time.Hour || jobLimit != 20*time.Hour || placeWaitLimit != 20*time.Hour ||
		config.DefaultJobsAtOnce != 2 || config.MaxJobsAtOnce != 16 {
		t.Fatalf("bounds %s %s %s %s %s %d %d", dueTick, placePoll, dueCap, jobLimit, placeWaitLimit, config.DefaultJobsAtOnce, config.MaxJobsAtOnce)
	}
	for _, w := range []string{
		"absent or `0` is 2", "from 1 to 16", "jobs_at_once <n> must be a whole number from 1 to 16 (absent or 0 is 2)",
		"once it has run 20 hours", fmt.Sprintf("job J ran longer than the job limit of %s and was stopped", jobLimit),
		fmt.Sprintf("no place became free in %s", placeWaitLimit), "looks for a place every minute",
		"It looks at what is due at once, every minute", "Its lifetime cap is 20 hours",
		"job J waits for a free place (jobs at once: <n>)", "job J has a free place after <duration>",
		"job J stopped waiting for a free place: the run was interrupted",
		"job J is due at <slot> and waits for a free place (jobs at once: <n>)",
		"job J is no longer due; its run due at <slot> was not started",
		"a Run now waits for a free place: this pass starts no job until it has one",
		"`locks/place-<n>.lock`", "`locks/runnow-wait-J.lock`", "`forget --job J`",
		"`ConditionPathExists=/etc/relical/config.json`", "`OnFailure=relical-notify@%n.service`",
		"with `TimeoutStartSec=infinity` instead of `TimeoutStartSec=20h`",
	} {
		if !strings.Contains(sec, w) {
			t.Errorf("the subsection has no %q", w)
		}
	}
	unit := "```ini\n[Service]\nType=oneshot\nExecStart=/usr/local/lib/relical/relical -config /etc/relical/config.json backup --due\n" +
		"KillMode=control-group\nTimeoutStartSec=infinity\nTimeoutStopSec=15min\nSuccessExitStatus=4\nNice=19\nIOSchedulingClass=idle\n```\n"
	if strings.Count(sec, "```ini\n") != 1 || !strings.Contains(sec, unit) {
		t.Errorf("the jobs unit's [Service] lines are not\n%s", unit)
	}
}
