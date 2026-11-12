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
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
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

// child is relical started as a process of its own. Its stdout goes to
// a file, so a test can read what it printed while it runs.
type child struct {
	cmd     *exec.Cmd
	outFile string
	errs    bytes.Buffer
	done    chan int
}

// stdout is what the child has printed so far.
func (c *child) stdout() string {
	b, _ := os.ReadFile(c.outFile)
	return string(b)
}

// startChild starts relical with args in a process of its own; a Run now
// looks for a free place every 50 ms.
func startChild(t *testing.T, args ...string) *child {
	t.Helper()
	b, _ := json.Marshal(args)
	c := &child{done: make(chan int, 1), outFile: filepath.Join(t.TempDir(), "stdout")}
	out, err := os.Create(c.outFile)
	if err != nil {
		t.Fatal(err)
	}
	defer out.Close()
	c.cmd = exec.Command(os.Args[0], "-test.run=^$")
	c.cmd.Env = append(os.Environ(), childVar+"="+string(b), childPollVar+"=50ms")
	c.cmd.Stdout, c.cmd.Stderr = out, &c.errs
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
		return code, c.stdout() + c.errs.String()
	case <-time.After(60 * time.Second):
		t.Fatalf("the child did not end: %s%s", c.stdout(), c.errs.String())
	}
	return 0, ""
}

// gate stands in front of the config's restic and holds the backup of
// each job whose hold file exists until the test lets it go, and the
// forget of job J while hold-forget-J exists. Its events file gets
// "+<job>" when a job's backup reaches restic and "-<job>" when it ends.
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
  *" forget "*)
    id=$(printf '%%s\n' "$*" | sed -n 's/.*--tag job:\([a-z0-9-]*\).*/\1/p')
    if [ -n "$id" ] && [ -e %[1]s/hold-forget-$id ]; then
      : > %[1]s/held-forget-$id
      while [ -e %[1]s/hold-forget-$id ]; do sleep 0.02; done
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
	// The next hour's slot too, once the 10:15 run has ended. "-jhour"
	// is written when that run's backup leaves restic; the run then
	// forgets, and the pass lets its job lock go only once it has taken
	// the run's end in. A slot that falls
	// before then falls while the job runs and is skipped by rule
	// (TestASlotThatFallsWhileItsOwnRunEndsIsSkipped), so the clock moves
	// only when the job lock is free: at 10:40 jhour is not due, so the
	// pass never looks at that lock while this test holds it.
	waitRunEnded(t, state, "jhour", day(10, 15))
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(11, 16).Unix()))
	if !eventually(func() bool { return strings.Count(strings.Join(g.events(), " "), "-jhour") == 2 }) {
		t.Fatalf("jhour's 11:15 run did not start: %v\n%s", g.events(), runLog(state))
	}
	settle()
	if lg := runLog(state); strings.Contains(lg, "was skipped") {
		t.Errorf("a slot was skipped although no run of its job was going:\n%s", lg)
	}
	g.release("jlong")
	o := waitPass(t, done)
	if o.code != 0 || g.reached("joff") {
		t.Fatalf("exit %d, events %v: %s", o.code, g.events(), o.out)
	}
	var jhour []string
	for _, r := range o.rs {
		if r.Job == "jhour" {
			jhour = append(jhour, r.Action)
		}
	}
	if strings.Join(jhour, " ") != "backup forget backup forget" {
		t.Errorf("jhour's results %v, want the backup and forget of both runs: %s", jhour, o.out)
	}
	if e := readDues(t, state)["jhour"]; !e.Since.Equal(day(11, 15)) {
		t.Errorf("jhour: %+v", e)
	}
	if _, ok := readDues(t, state)["joff"]; ok {
		t.Errorf("joff served: %+v", readDues(t, state))
	}
}

// waitRunEnded waits until job id's run of slot has ended in the pass:
// jobs-due.json has the start of slot and the job's lock is free (the
// pass lets it go only when it has taken the run's end in, after the
// run's forget and its run log's end line).
func waitRunEnded(t *testing.T, state, id string, slot time.Time) {
	t.Helper()
	if !eventually(func() bool {
		e, ok := readDues(t, state)[id]
		if !ok || !e.Since.Equal(slot) || e.Started == nil {
			return false
		}
		unlock, err := job.JobLock(state, id)
		if err != nil {
			return false
		}
		unlock()
		return true
	}) {
		t.Fatalf("job %s's run of %s did not end:\n%s", id, slot.Format(time.RFC3339), runLog(state))
	}
}

// A slot that falls while the pass's own run of the job is still going
// (past its backup, in its forget) is not started beside it: it is
// served and skipped with a note (MODEL 1.2.4, contract 0.4.0 "Places"),
// and no second run of the job starts when the first ends.
func TestASlotThatFallsWhileItsOwnRunEndsIsSkipped(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("jlong", dailyAt("09:00"), nov1, true),
		dueJob("jhour", hourlyRuns(15), day(10, 0), true),
	)
	fastLooks(t)
	g := newGate(t, cfg)
	g.hold("jlong", "forget-jhour")
	done := startPass(t, cfg, day(10, 10))
	g.waitHeld("jlong")
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 40).Unix()))
	g.waitHeld("forget-jhour")
	if ev := strings.Join(g.events(), " "); ev != "+jlong +jhour -jhour" {
		t.Fatalf("events %s", ev)
	}
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(11, 16).Unix()))
	note := "job jhour is already running; its run due at 2026-11-12T11:15:00Z was skipped"
	if !eventually(func() bool { return strings.Contains(runLog(state), note) }) {
		t.Fatalf("no skip of the 11:15 slot:\n%s", runLog(state))
	}
	g.release("forget-jhour")
	waitRunEnded(t, state, "jhour", day(11, 15))
	settle()
	if n := strings.Count(strings.Join(g.events(), " "), "+jhour"); n != 1 {
		t.Errorf("jhour started %d times: %v", n, g.events())
	}
	g.release("jlong")
	if o := waitPass(t, done); o.code != 0 || !strings.Contains(o.out, note) {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
}

// A run of the pass has ended (its forget done, its run log's end line
// written) but the pass has not yet taken its end in, because a look is
// going: the slot of that job falling meanwhile is neither started beside
// it nor skipped. The job stays due and starts once the pass has taken
// the end in, so the pass tracks the second run, waits for it and prints
// its results.
func TestASlotThatFallsBeforeThePassTakesARunsEndIn(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("jlong", dailyAt("09:00"), nov1, true),
		dueJob("jx", hourlyRuns(0), day(10, 0), true),
		dueJob("jhour", hourlyRuns(15), day(10, 0), true),
	)
	editConfig(t, cfg, func(c map[string]any) { c["jobs_at_once"] = 3 })
	fastLooks(t)
	g := newGate(t, cfg)
	g.hold("jlong", "jx", "forget-jhour")
	// jhour's first run is in its forget, held.
	done := startPass(t, cfg, day(10, 20))
	g.waitHeld("jlong", "forget-jhour")
	if ev := strings.Join(g.events(), " "); len(g.events()) != 3 || !strings.Contains(ev, "+jlong") || !strings.Contains(ev, "+jhour -jhour") {
		t.Fatalf("events %s", ev)
	}
	// In the look at 11:16, right after jx (due 11:00) has started and
	// before jhour (due 11:15) is looked at, jhour's first run ends: its
	// forget goes, its end line is written and, were its lock let go
	// before the pass takes the end in, the lock is free. Then the gate
	// holds jhour's next forget.
	ends := func() int {
		n := 0
		for _, l := range strings.Split(runLog(state), "\n") {
			var line job.LogLine
			if json.Unmarshal([]byte(l), &line) == nil && line.Event == "end" {
				n++
			}
		}
		return n
	}
	var once sync.Once
	saved := startDecided
	startDecided = func(id string, o startOutcome) {
		if id != "jx" || o != startDone {
			return
		}
		once.Do(func() {
			g.release("forget-jhour")
			if !eventually(func() bool { return ends() == 1 }) {
				t.Errorf("jhour's first run did not end:\n%s", runLog(state))
			}
			for i := 0; i < 50; i++ {
				if unlock, err := job.JobLock(state, "jhour"); err == nil {
					unlock()
					break
				}
				time.Sleep(20 * time.Millisecond)
			}
			g.hold("forget-jhour")
		})
	}
	t.Cleanup(func() { startDecided = saved })
	os.Remove(filepath.Join(g.dir, "held-forget-jhour"))
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(11, 16).Unix()))
	g.waitHeld("forget-jhour")
	if n := strings.Count(strings.Join(g.events(), " "), "+jhour"); n != 2 {
		t.Fatalf("jhour started %d times: %v", n, g.events())
	}
	// jlong and jx end; the pass waits for jhour's second run.
	g.release("jlong", "jx")
	if !eventually(func() bool {
		ev := strings.Join(g.events(), " ")
		return strings.Contains(ev, "-jlong") && strings.Contains(ev, "-jx")
	}) {
		t.Fatalf("jlong and jx did not end: %v", g.events())
	}
	settle()
	select {
	case o := <-done:
		g.release("forget-jhour")
		t.Fatalf("the pass ended while jhour's second run was going: exit %d, events %v\n%s", o.code, g.events(), o.out)
	default:
	}
	g.release("forget-jhour")
	o := waitPass(t, done)
	if o.code != 0 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	var got []string
	for _, r := range o.rs {
		if r.Job == "jhour" {
			got = append(got, r.Action)
		}
	}
	if strings.Join(got, " ") != "backup forget backup forget" {
		t.Errorf("jhour's results %v, want the backup and forget of both runs: %s", got, o.out)
	}
	if lg := runLog(state); strings.Contains(lg, "was skipped") {
		t.Errorf("a slot was skipped although its run had ended:\n%s", lg)
	}
	if e := readDues(t, state)["jhour"]; !e.Since.Equal(day(11, 15)) || e.Started == nil {
		t.Errorf("jhour: %+v", e)
	}
	if ev := strings.Join(g.events(), " "); strings.Count(ev, "+jhour") != 2 || strings.Index(ev, "-jhour") > strings.LastIndex(ev, "+jhour") {
		t.Errorf("events %s", ev)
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
		"`locks/place-<n>.lock`", "`locks/runnow-wait-J.lock`", "`forget --job J`", "`locks/forget-J.lock`",
		"job J is due at <slot> and waits for its forget --job run to end", "The results are printed as they come",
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

// The first due job without a free place ends the look: a place that
// frees between two start decisions of one look goes to the job that
// fell due first (at the next look), never to a later job of that look.
func TestAPlaceThatFreesInALookGoesToTheEarlierJob(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	// In the config's order jb, ja; they fell due ja (09:00), jb (10:00).
	cfg, state := dueConfig(t, dueJob("jb", hourlyRuns(0), nov1, true), dueJob("ja", dailyAt("09:00"), nov1, true))
	oneAtATime(t, cfg)
	fastLooks(t)
	g := newGate(t, cfg)
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	_, releasePlace, err := job.TakePlace(state, 1)
	if err != nil {
		t.Fatal(err)
	}
	var once sync.Once
	saved := startDecided
	// The place frees right after ja found none, before jb is looked at.
	startDecided = func(id string, o startOutcome) {
		if id == "ja" && o == startNoPlace {
			once.Do(releasePlace)
		}
	}
	t.Cleanup(func() {
		startDecided = saved
		once.Do(releasePlace)
	})
	o := waitPass(t, startPass(t, cfg, day(10, 10)))
	if o.code != 0 || len(o.rs) != 4 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	if ev := strings.Join(g.events(), " "); ev != "+ja -ja +jb -jb" {
		t.Errorf("events %s: the place that freed went to a job that fell due later", ev)
	}
}

// A Run now that waited for a place backs up the inventory as it is once
// it has its place: a subscription that came while it waited is backed
// up too.
func TestARunNowThatWaitedWorksOnThePresentInventory(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", nil, day(0, 0), true))
	oneAtATime(t, cfg)
	invFile := filepath.Join(t.TempDir(), "inventory.json")
	writeInv := func(subs []any) {
		b, _ := json.Marshal(map[string]any{"version": 2, "subscriptions": subs})
		if err := os.WriteFile(invFile+".new", b, 0o600); err != nil {
			t.Fatal(err)
		}
		if err := os.Rename(invFile+".new", invFile); err != nil {
			t.Fatal(err)
		}
	}
	var subs []any
	editConfig(t, cfg, func(c map[string]any) {
		subs = c["subscriptions"].([]any)
		delete(c, "subscriptions")
		c["inventory_command"] = []string{testutil.FakeInventoryScript(t, "cat '"+invFile+"'")}
	})
	writeInv(subs)
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	_, releasePlace, err := job.TakePlace(state, 1)
	if err != nil {
		t.Fatal(err)
	}
	var once sync.Once
	t.Cleanup(func() { once.Do(releasePlace) })
	runNow := startChild(t, "-config", cfg, "backup", "--job", "j1")
	if !eventually(func() bool { return strings.Contains(runLog(state), "job j1 waits for a free place") }) {
		t.Fatalf("no wait:\n%s", runLog(state))
	}
	writeInv(append(subs, dueSub("new.example.test", "19", []map[string]any{{"id": "j1"}})))
	once.Do(releasePlace)
	if code, out := runNow.wait(t); code != 0 {
		t.Fatalf("exit %d: %s", code, out)
	}
	if got, want := strings.Join(resticCalls(), ", "), "backup j1 example.test, backup j1 new.example.test, forget j1, forget j1"; got != want {
		t.Errorf("restic calls %s, want %s", got, want)
	}
}

// The pass prints each run's results as the run ends, while its other
// runs go on, so the journal has them at once and the pass keeps no
// list of them; what it prints in all is one list, as before.
func TestThePassPrintsEachRunsResultsAsItEnds(t *testing.T) {
	cfg, _ := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", hourlyRuns(0), day(0, 0), true))
	g := newGate(t, cfg)
	g.hold("j2")
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 10).Unix()))
	pass := startChild(t, "-config", cfg, "backup", "--due")
	g.waitHeld("j2")
	if !eventually(func() bool { return strings.Count(pass.stdout(), `"job": "j1"`) == 2 }) {
		g.release("j2")
		t.Fatalf("j1's results were not printed while j2 ran: %q", pass.stdout())
	}
	g.release("j2")
	code, _ := pass.wait(t)
	var rs []job.Result
	if err := json.Unmarshal([]byte(pass.stdout()), &rs); code != 0 || err != nil || len(rs) != 4 {
		t.Fatalf("exit %d, %v: %s", code, err, pass.stdout())
	}
	if rs[0].Job != "j1" || rs[2].Job != "j2" {
		t.Errorf("not in the order the runs ended: %+v", rs)
	}
}

// What the pass prints as its runs end is, byte for byte, what emitJSON
// prints for the same list.
func TestThePassPrintsItsResultsAsEmitJSONDoes(t *testing.T) {
	rs := []job.Result{
		{Job: "j1", Action: "backup", Subscription: "example.test", Unit: "files", OK: true, Snapshot: "abc"},
		{Job: "j2", Action: "forget", Error: "a <b> & c"},
		{Job: "j3", Action: "backup", OK: true, Note: "job j3 is already running"},
	}
	for n := 0; n <= len(rs); n++ {
		var want, got bytes.Buffer
		emitJSON(&want, rs[:n], nil)
		s := &resultStream{w: &got}
		for _, r := range rs[:n] {
			s.add(r)
		}
		s.end()
		if got.String() != want.String() {
			t.Errorf("%d results:\n%s\nwant\n%s", n, got.String(), want.String())
		}
		if s.failed != (n >= 2) {
			t.Errorf("%d results: failed %v", n, s.failed)
		}
	}
}

// A due job whose forget --job runs (a Run now's prune, which makes no
// copy) is not skipped for it: it stays due, with a note, and starts
// once the forget has ended. A second forget --job of it meanwhile is
// skipped.
func TestADueJobWaitsForItsForget(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	fastLooks(t)
	g := newGate(t, cfg)
	// A Run now first, so the job has copies to thin.
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1"); code != 0 {
		t.Fatalf("Run now: %d %s", code, out)
	}
	g.hold("forget-j1")
	forget := startChild(t, "-config", cfg, "forget", "--job", "j1")
	g.waitHeld("forget-j1")
	if code, out := runCLI("-config", cfg, "forget", "--job", "j1"); code != 0 || !strings.Contains(out, "job j1 is already running; this start was skipped") {
		t.Errorf("a second forget --job: %d %s", code, out)
	}
	done := startPass(t, cfg, day(10, 10))
	if !eventually(func() bool {
		return strings.Contains(runLog(state), "job j1 is due at 2026-11-12T10:00:00Z and waits for its forget --job run to end")
	}) {
		g.release("forget-j1")
		t.Fatalf("no note of the wait for the forget:\n%s", runLog(state))
	}
	settle()
	if n := strings.Count(strings.Join(g.events(), " "), "+j1"); n != 1 {
		t.Fatalf("j1 backed up beside its forget: %v", g.events())
	}
	if _, ok := readDues(t, state)["j1"]; ok {
		t.Fatalf("j1's slot served while its forget ran: %+v", readDues(t, state))
	}
	if strings.Count(runLog(state), "waits for its forget --job run to end") != 1 {
		t.Errorf("the note more than once per slot:\n%s", runLog(state))
	}
	g.release("forget-j1")
	if code, out := forget.wait(t); code != 0 {
		t.Fatalf("forget --job: exit %d %s", code, out)
	}
	o := waitPass(t, done)
	if o.code != 0 || strings.Count(strings.Join(g.events(), " "), "+j1") != 2 || len(o.rs) != 2 {
		t.Fatalf("exit %d, events %v: %s", o.code, g.events(), o.out)
	}
	if strings.Contains(runLog(state), "was skipped") && !strings.Contains(runLog(state), "this start was skipped") {
		t.Errorf("a due run was skipped:\n%s", runLog(state))
	}
	if e := readDues(t, state)["j1"]; e.Started == nil || !e.Since.Equal(day(10, 0)) {
		t.Errorf("j1: %+v", e)
	}
}
