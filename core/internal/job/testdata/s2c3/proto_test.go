package s2c3

import (
	"bufio"
	"context"
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// TestMain runs a role when the test binary is started as one of the
// prototype's processes, and the tests otherwise.
func TestMain(m *testing.M) {
	if role := os.Getenv(EnvRole); role != "" {
		os.Exit(runRole(role))
	}
	os.Exit(m.Run())
}

func runRole(role string) int {
	sim, err := SimFromEnv()
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		return 1
	}
	places, _ := strconv.Atoi(os.Getenv(EnvPlaces))
	capSec, _ := strconv.Atoi(os.Getenv(EnvCap))
	limitSec, _ := strconv.Atoi(os.Getenv(EnvJobLimit))
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()
	id := os.Getenv(EnvJob)
	o := Options{
		CfgPath: os.Getenv(EnvConfig), Places: places, Cap: time.Duration(capSec) * time.Second,
		JobLimit: time.Duration(limitSec) * time.Second,
		Tick:     time.Minute, Sim: sim, Rec: Recorder{Path: os.Getenv(EnvEvents), Role: role, Sim: sim},
	}
	switch role {
	case "due-a":
		return RunA(ctx, o)
	case "due-b":
		return RunBParent(ctx, o, os.Args[0])
	case "job-b":
		return RunBJob(ctx, o, id)
	case "run-now":
		return RunNow(ctx, o, id)
	}
	fmt.Fprintln(os.Stderr, "unknown role", role)
	return 2
}

// scale: one simulated hour is three real seconds.
const scale = 1200

// sub is the one subscription; every job covers the whole server.
const sub = "example.test"

// spec is a job of a lab: its Runs (nil: none, Run now only), on or off,
// and how long its backup's restic call takes (simulated).
type spec struct {
	id    string
	runs  map[string]any
	on    bool
	takes time.Duration
}

func hourly(minute int) map[string]any {
	return map[string]any{"every": "hours", "hours": 1, "minute": minute, "at": "", "weekday": "", "month_day": ""}
}

func daily(at string) map[string]any {
	return map[string]any{"every": "daily", "hours": 0, "minute": 0, "at": at, "weekday": "", "month_day": ""}
}

// simDay is 12 November 2026 at h:m, UTC (Loc).
func simDay(h, m int) time.Time { return time.Date(2026, 11, 12, h, m, 0, 0, time.UTC) }

// lab is one run of one design: a state directory, a config, the fake
// restic behind a wrapper that makes each job's backup take its time,
// the jobs timer (every 15 simulated minutes), and systemd's handling of
// relical-jobs.service (Type=oneshot): an elapse while the service is
// active is dropped, and with KillMode=control-group every process left
// in the unit when its main process exits is stopped (here: the process
// group, which the job processes of design B stay in).
type lab struct {
	t        *testing.T
	design   string // "a" or "b"
	cgroup   bool   // KillMode=control-group; false is KillMode=process
	places   int
	cap      time.Duration
	jobLimit time.Duration // design A: the longest a job run may take
	cfgPath  string
	stateDir string
	events   string
	sim      Sim
	env      []string
	cfg      map[string]any

	mu      sync.Mutex
	active  bool
	elapses int
	dropped int
	procs   sync.WaitGroup
}

func newLab(t *testing.T, design string, cgroup bool, start time.Time, jobs ...spec) *lab {
	t.Helper()
	root := t.TempDir()
	os.MkdirAll(filepath.Join(root, "mail", sub), 0o700)
	keysDir := filepath.Join(root, "keys")
	os.Mkdir(keysDir, 0o700)
	// The key and its owner exist, as after the subscription's first
	// copy: two jobs starting together on a new subscription race in
	// keys.Ensure (O_EXCL) and openRepo's init, which this prototype
	// does not measure.
	if _, _, err := keys.Ensure(keysDir, sub); err != nil {
		t.Fatal(err)
	}
	if err := keys.RecordOwner(keysDir, sub, "17"); err != nil {
		t.Fatal(err)
	}
	bin, fake, _ := testutil.FakeRestic(t)
	wrapper := filepath.Join(root, "restic")
	// The job's backup sleeps FAKE_SLEEP_<job> real seconds, then the fake
	// restic answers; a SIGTERM stops it as restic stops.
	script := `#!/bin/sh
case " $* " in *" backup "*)
  id=$(printf '%s\n' "$*" | sed -n 's/.*--tag job:\([a-z0-9]*\).*/\1/p')
  if [ -n "$id" ]; then
    eval "s=\${FAKE_SLEEP_$id:-}"
    if [ -n "$s" ]; then
      trap 'kill $! 2>/dev/null; exit 143' TERM
      sleep "$s" >/dev/null 2>&1 &
      wait $!
    fi
  fi ;;
esac
exec "$FAKE_RESTIC_REAL" "$@"
`
	if err := os.WriteFile(wrapper, []byte(script), 0o700); err != nil {
		t.Fatal(err)
	}
	l := &lab{t: t, design: design, cgroup: cgroup, places: 2, cap: 2 * time.Hour, jobLimit: 20 * time.Hour,
		cfgPath: filepath.Join(root, "config.json"), stateDir: filepath.Join(root, "state"), events: filepath.Join(root, "events.jsonl"),
		sim: Sim{Real0: time.Now(), Sim0: start, Scale: scale}}
	for k, v := range fake {
		l.env = append(l.env, k+"="+v)
	}
	l.env = append(l.env, "FAKE_RESTIC_REAL="+bin)
	var js []any
	for _, j := range jobs {
		js = append(js, l.jobJSON(j, start.Add(-time.Minute)))
		if j.takes > 0 {
			l.env = append(l.env, fmt.Sprintf("FAKE_SLEEP_%s=%.3f", j.id, l.sim.Real(j.takes).Seconds()))
		}
	}
	l.cfg = map[string]any{
		"version": 2, "server_id": "host.example.test", "restic_bin": wrapper, "state_dir": l.stateDir, "keys_dir": keysDir,
		"roots":               map[string]any{"mail": []string{filepath.Join(root, "mail")}},
		"mailbox_pattern":     filepath.Join(root, "mail") + "/{domain}/{mailbox}/Maildir",
		"default_destination": "d",
		"destinations": map[string]any{
			"d":  map[string]any{"repository": "/repo/{subscription}", "prune": "local"},
			"jd": map[string]any{"repository": "/jobrepo/{subscription}", "prune": "local"},
		},
		"jobs": js,
	}
	l.writeConfig()
	return l
}

func (l *lab) jobJSON(s spec, since time.Time) map[string]any {
	j := map[string]any{
		"id": s.id, "name": "Job " + s.id, "sources": []string{"files"}, "leave_out_logs": true,
		"covers": map[string]any{"kind": "server", "items": []string{}}, "destination": "jd",
		"keep": map[string]any{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0}, "enabled": s.on,
	}
	if s.runs != nil {
		j["runs"] = s.runs
		j["runs_since"] = since.UTC().Format(time.RFC3339)
	}
	return j
}

// writeConfig writes the config as the extension does: a whole new file
// renamed into place. The subscription names every job.
func (l *lab) writeConfig() {
	l.t.Helper()
	var names []any
	for _, j := range l.cfg["jobs"].([]any) {
		names = append(names, map[string]any{"id": j.(map[string]any)["id"], "retention": nil})
	}
	l.cfg["subscriptions"] = []any{map[string]any{
		"id": "17", "name": sub, "sys_user": "u17", "uid": 10017, "gid": 1004,
		"home": "/var/www/vhosts/" + sub, "features": []string{}, "mail_domains": []string{},
		"files": []string{"/var/www/vhosts/" + sub}, "jobs": names,
	}}
	b, err := json.Marshal(l.cfg)
	if err != nil {
		l.t.Fatal(err)
	}
	if err := os.WriteFile(l.cfgPath+".new", b, 0o600); err != nil {
		l.t.Fatal(err)
	}
	if err := os.Rename(l.cfgPath+".new", l.cfgPath); err != nil {
		l.t.Fatal(err)
	}
}

// editJob changes job id in the config; addJob adds one.
func (l *lab) editJob(id string, edit func(map[string]any)) {
	for _, j := range l.cfg["jobs"].([]any) {
		if m := j.(map[string]any); m["id"] == id {
			edit(m)
		}
	}
	l.writeConfig()
}

// takes sets how long job id's backup takes in processes started from
// now on (for a job added later).
func (l *lab) takes(id string, d time.Duration) {
	l.env = append(l.env, fmt.Sprintf("FAKE_SLEEP_%s=%.3f", id, l.sim.Real(d).Seconds()))
}

func (l *lab) addJob(s spec, since time.Time) {
	l.cfg["jobs"] = append(l.cfg["jobs"].([]any), l.jobJSON(s, since))
	l.writeConfig()
}

// command is the test binary started in role.
func (l *lab) command(role, id string) *exec.Cmd {
	cmd := exec.Command(os.Args[0], "-test.run=^$")
	cmd.Env = append(append(os.Environ(), l.env...), l.sim.Environ()...)
	cmd.Env = append(cmd.Env, EnvRole+"="+role, EnvConfig+"="+l.cfgPath, EnvEvents+"="+l.events,
		EnvPlaces+"="+strconv.Itoa(l.places), EnvCap+"="+strconv.Itoa(int(l.cap.Seconds())),
		EnvJobLimit+"="+strconv.Itoa(int(l.jobLimit.Seconds())), EnvJob+"="+id)
	cmd.Stdout, cmd.Stderr = os.Stderr, os.Stderr
	// Its own group: a unit of its own (relical-jobs.service, or the
	// transient relical-job-<id>.service of a Run now).
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	return cmd
}

// elapse is one elapse of relical-jobs.timer.
func (l *lab) elapse() {
	l.mu.Lock()
	defer l.mu.Unlock()
	l.elapses++
	if l.active {
		l.dropped++ // the oneshot service is still active
		return
	}
	cmd := l.command("due-"+l.design, "")
	if err := cmd.Start(); err != nil {
		l.t.Fatal(err)
	}
	l.active = true
	l.procs.Add(1)
	go func() {
		defer l.procs.Done()
		cmd.Wait()
		if l.cgroup {
			// KillMode=control-group: the main process has exited, so
			// systemd stops what is left in the unit's cgroup.
			syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM)
		}
		l.mu.Lock()
		l.active = false
		l.mu.Unlock()
	}()
}

// runNow starts a Run now in its own process, as job-run.php does in a
// transient unit of its own.
func (l *lab) runNow(id string) {
	cmd := l.command("run-now", id)
	if err := cmd.Start(); err != nil {
		l.t.Fatal(err)
	}
	l.procs.Add(1)
	go func() { defer l.procs.Done(); cmd.Wait() }()
}

type action struct {
	at time.Time
	do func()
}

// run elapses the timer every 15 simulated minutes from the first
// quarter hour at or after the start, does each action at its time, and
// stops elapsing at until; then it waits for every process.
func (l *lab) run(until time.Time, actions ...action) {
	l.t.Helper()
	first := l.sim.Sim0.Truncate(15 * time.Minute)
	if first.Before(l.sim.Sim0) {
		first = first.Add(15 * time.Minute)
	}
	for t := first; !t.After(until); t = t.Add(15 * time.Minute) {
		actions = append(actions, action{t, l.elapse})
	}
	sort.SliceStable(actions, func(a, b int) bool { return actions[a].at.Before(actions[b].at) })
	for _, a := range actions {
		if d := a.at.Sub(l.sim.Now()); d > 0 {
			time.Sleep(l.sim.Real(d))
		}
		a.do()
	}
	l.procs.Wait()
	// Design B's job processes are not this lab's children: wait until
	// every one started (its pid in the spawn event) is gone.
	deadline := time.Now().Add(2 * time.Minute)
	for {
		open := 0
		for _, e := range l.read() {
			if e.Ev != "spawn" {
				continue
			}
			pid, err := strconv.Atoi(e.Note)
			if err != nil {
				l.t.Fatalf("spawn event %+v", e)
			}
			if syscall.Kill(pid, 0) == nil {
				open++
			}
		}
		if open == 0 {
			return
		}
		if time.Now().After(deadline) {
			l.t.Fatalf("%d job processes still running", open)
		}
		time.Sleep(100 * time.Millisecond)
	}
}

func (l *lab) read() []Event {
	f, err := os.Open(l.events)
	if err != nil {
		return nil
	}
	defer f.Close()
	var out []Event
	sc := bufio.NewScanner(f)
	for sc.Scan() {
		var e Event
		if err := json.Unmarshal(sc.Bytes(), &e); err != nil {
			l.t.Fatalf("events line %q: %v", sc.Text(), err)
		}
		out = append(out, e)
	}
	return out
}

// runRec is one job run seen in the events.
type runRec struct {
	job, due  string // due empty: a Run now
	pid       int
	place     int
	start     time.Time // simulated
	end       time.Time // zero: no end line (killed)
	realStart int64
	realEnd   int64
	n         int
	ok, intr  bool
}

func simTime(s string) time.Time { t, _ := time.Parse(time.RFC3339, s); return t }

func runs(events []Event) []runRec {
	var out []runRec
	for i, e := range events {
		if e.Ev != "start" {
			continue
		}
		r := runRec{job: e.Job, due: e.Due, pid: e.PID, place: e.Place, start: simTime(e.Sim), realStart: e.Real}
		for _, f := range events[i+1:] {
			if f.Ev == "end" && f.PID == e.PID && f.Job == e.Job {
				r.end, r.realEnd, r.n, r.ok, r.intr = simTime(f.Sim), f.Real, f.N, f.OK, f.Intr
				break
			}
		}
		out = append(out, r)
	}
	return out
}

// maxAtOnce is the most runs going at one moment (real time).
func maxAtOnce(rs []runRec) int {
	type edge struct {
		at int64
		d  int
	}
	var es []edge
	for _, r := range rs {
		end := r.realEnd
		if end == 0 {
			end = 1 << 62
		}
		es = append(es, edge{r.realStart, 1}, edge{end, -1})
	}
	sort.Slice(es, func(a, b int) bool {
		if es[a].at != es[b].at {
			return es[a].at < es[b].at
		}
		return es[a].d < es[b].d
	})
	n, max := 0, 0
	for _, e := range es {
		n += e.d
		if n > max {
			max = n
		}
	}
	return max
}

// checkNeverTwice fails when two runs of one job overlap or one due time
// of a job was started twice.
func checkNeverTwice(t *testing.T, rs []runRec) {
	t.Helper()
	seen := map[string]bool{}
	for i, a := range rs {
		if a.due != "" {
			k := a.job + " " + a.due
			if seen[k] {
				t.Errorf("job %s started twice for its run due at %s", a.job, a.due)
			}
			seen[k] = true
		}
		for _, b := range rs[i+1:] {
			if a.job == b.job && b.realStart < a.realEnd {
				t.Errorf("two runs of job %s overlap: %+v and %+v", a.job, a, b)
			}
		}
	}
}

func (l *lab) starts(rs []runRec, id string) []runRec {
	var out []runRec
	for _, r := range rs {
		if r.job == id {
			out = append(out, r)
		}
	}
	return out
}

// checkFiles reads what the runs wrote and fails on a lost or broken
// record: every line of relical.log is a whole JSON line; each run has
// its start line (backup --job <id>) and end line and exactly the result
// lines it returned; each job whose run ended OK has its backup in
// state-jobs.json and its copy in jobs-copied.json; each due start is in
// jobs-due.json.
func (l *lab) checkFiles(rs []runRec) {
	t := l.t
	t.Helper()
	b, err := os.ReadFile(filepath.Join(l.stateDir, job.LogName))
	if err != nil {
		t.Fatal(err)
	}
	starts, ends := map[string]int{}, 0
	results := map[string]int{}
	for i, line := range strings.Split(strings.TrimSuffix(string(b), "\n"), "\n") {
		var ll struct {
			Event  string          `json:"event"`
			Args   []string        `json:"args"`
			Result json.RawMessage `json:"result"`
			Error  string          `json:"error"`
		}
		if err := json.Unmarshal([]byte(line), &ll); err != nil {
			t.Fatalf("relical.log line %d is not whole: %q (%v)", i+1, line, err)
		}
		switch ll.Event {
		case "start":
			if len(ll.Args) == 2 && ll.Args[0] == "--job" {
				starts[ll.Args[1]]++
			}
		case "end":
			ends++
		case "result":
			var r job.Result
			if err := json.Unmarshal(ll.Result, &r); err != nil || r.Job == "" {
				t.Errorf("relical.log line %d: a result without its job: %s %s", i+1, line, ll.Error)
				continue
			}
			results[r.Job]++
		}
	}
	want, wantN, ran := map[string]int{}, map[string]int{}, 0
	for _, r := range rs {
		if r.end.IsZero() {
			continue // killed before its end line
		}
		want[r.job]++
		wantN[r.job] += r.n
		ran++
	}
	for id, n := range want {
		if starts[id] != n || results[id] != wantN[id] {
			t.Errorf("relical.log, job %s: %d start lines and %d results, want %d and %d", id, starts[id], results[id], n, wantN[id])
		}
	}
	if ends != ran {
		t.Errorf("relical.log: %d end lines, want %d", ends, ran)
	}
	js, err := job.ReadJobState(l.stateDir)
	if err != nil {
		t.Fatal(err)
	}
	copies, err := job.ReadJobCopies(l.stateDir)
	if err != nil {
		t.Fatal(err)
	}
	dues, err := job.ReadJobDues(l.stateDir)
	if err != nil {
		t.Fatal(err)
	}
	for _, r := range rs {
		if r.ok {
			last, ok := js[r.job][sub]
			if !ok || len(last) == 0 {
				t.Errorf("state-jobs.json has no result of job %s", r.job)
			}
			if _, ok := copies[r.job][sub]; !ok {
				t.Errorf("jobs-copied.json has no copy of job %s", r.job)
			}
		}
		if r.due != "" {
			d, ok := dues[r.job]
			if !ok || d.Started == nil || d.Since.Before(simTime(r.due)) {
				t.Errorf("jobs-due.json, job %s: %+v, want its start due at %s", r.job, d, r.due)
			}
		}
	}
}

// report logs the runs and returns them as lines for the record.
func (l *lab) report(name string, rs []runRec) {
	t := l.t
	t.Helper()
	var lines []string
	for _, r := range rs {
		due := "Run now"
		delay := ""
		if r.due != "" {
			due = simTime(r.due).Format("15:04")
			delay = fmt.Sprintf(" (+%s)", r.start.Sub(simTime(r.due)).Round(time.Minute))
		}
		end := "no end line (killed)"
		if !r.end.IsZero() {
			end = r.end.Format("15:04") + fmt.Sprintf(" ok=%v interrupted=%v results=%d", r.ok, r.intr, r.n)
		}
		lines = append(lines, fmt.Sprintf("%-6s due %-7s started %s%s place %d pid %d, ended %s", r.job, due, r.start.Format("15:04"), delay, r.place, r.pid, end))
	}
	l.mu.Lock()
	el, dr := l.elapses, l.dropped
	l.mu.Unlock()
	lines = append(lines, fmt.Sprintf("timer: %d elapses, %d dropped while relical-jobs.service was active; most runs at once: %d", el, dr, maxAtOnce(rs)))
	for _, e := range l.read() {
		switch e.Ev {
		case "skip", "not-started", "wait", "spawn", "yield":
			lines = append(lines, fmt.Sprintf("%s %s %s %s %s", e.Sim[11:16], e.Role, e.Ev, e.Job, e.Note))
		case "note":
			if e.Role == "due-a" && strings.HasPrefix(e.Note, "lived") {
				lines = append(lines, fmt.Sprintf("%s design A pass pid %d ran %d jobs and %s", e.Sim[11:16], e.PID, e.N, e.Note))
			} else if e.Note != "backup-due.lock held" {
				lines = append(lines, fmt.Sprintf("%s %s note %s %s", e.Sim[11:16], e.Role, e.Job, e.Note))
			}
		}
	}
	for _, s := range lines {
		t.Log(s)
	}
	if out := os.Getenv("S2C3_OUT"); out != "" {
		b, _ := json.Marshal(map[string]any{"scenario": name, "lines": lines})
		f, err := os.OpenFile(out, os.O_CREATE|os.O_WRONLY|os.O_APPEND, 0o600)
		if err == nil {
			f.Write(append(b, '\n'))
			f.Close()
		}
	}
}

func eachDesign(t *testing.T, f func(t *testing.T, design string, cgroup bool)) {
	// Design A runs under KillMode=control-group, its unit's setting.
	// Design B survives only under KillMode=process (see
	// TestBUnderControlGroup), so it is measured there.
	t.Run("A", func(t *testing.T) { f(t, "a", true) })
	t.Run("B", func(t *testing.T) { f(t, "b", false) })
}

// Two three-hour jobs overlap from 01:00; a third falls due at 01:30
// while both run, and a Run now of a fourth starts in its own process at
// 01:40: both wait for a free place, as Jobs at once is 2. A Run now of
// a running job at 02:00 is skipped.
func TestOverlapAndLimit(t *testing.T) {
	eachDesign(t, func(t *testing.T, design string, cgroup bool) {
		l := newLab(t, design, cgroup, simDay(0, 50),
			spec{id: "ja", runs: daily("01:00"), on: true, takes: 3 * time.Hour},
			spec{id: "jb", runs: daily("01:00"), on: true, takes: 3 * time.Hour},
			spec{id: "jc", runs: daily("01:30"), on: true, takes: 20 * time.Minute},
			spec{id: "jd", on: true, takes: 20 * time.Minute},
		)
		l.run(simDay(4, 45),
			action{simDay(1, 40), func() { l.runNow("jd") }},
			action{simDay(2, 0), func() { l.runNow("ja") }},
		)
		events := l.read()
		rs := runs(events)
		l.report("overlap-and-limit/"+design, rs)
		if n := maxAtOnce(rs); n != 2 {
			t.Errorf("most runs at once: %d, want 2", n)
		}
		checkNeverTwice(t, rs)
		for _, id := range []string{"ja", "jb", "jc", "jd"} {
			s := l.starts(rs, id)
			if len(s) != 1 || !s[0].ok {
				t.Errorf("job %s: runs %+v, want one that ends OK", id, s)
			}
		}
		for _, id := range []string{"jc", "jd"} {
			if s := l.starts(rs, id); len(s) == 1 && s[0].start.Before(simDay(3, 59)) {
				t.Errorf("job %s started at %s, before a place was free", id, s[0].start.Format("15:04"))
			}
		}
		skipped := false
		for _, e := range events {
			if e.Ev == "skip" && e.Job == "ja" && e.Role == "run-now" {
				skipped = true
			}
		}
		if !skipped {
			t.Error("the Run now of the running job ja was not skipped")
		}
		l.checkFiles(rs)
	})
}

// An hourly job (at minute 35, ten minutes) beside a six-hour daily one:
// every hourly run starts within the 15-minute check, and the long run
// ends OK. Design A's pass outlives its two-hour cap without stopping a
// job.
func TestLongBesideHourly(t *testing.T) {
	eachDesign(t, func(t *testing.T, design string, cgroup bool) {
		l := newLab(t, design, cgroup, simDay(0, 50),
			spec{id: "jlong", runs: daily("01:00"), on: true, takes: 6 * time.Hour},
			spec{id: "jhour", runs: hourly(35), on: true, takes: 10 * time.Minute},
		)
		l.run(simDay(7, 50))
		events := l.read()
		rs := runs(events)
		l.report("long-beside-hourly/"+design, rs)
		checkNeverTwice(t, rs)
		long := l.starts(rs, "jlong")
		if len(long) != 1 || !long[0].ok || long[0].intr {
			t.Errorf("the long job: %+v, want one run that ends OK", long)
		}
		hour := l.starts(rs, "jhour")
		if len(hour) != 7 {
			t.Errorf("hourly job: %d runs, want 7 (01:35 to 07:35)", len(hour))
		}
		for _, r := range hour {
			if d := r.start.Sub(simTime(r.due)); d > 15*time.Minute || !r.ok {
				t.Errorf("hourly run due at %s started %s late, ok=%v", r.due, d, r.ok)
			}
		}
		if design == "a" {
			outlived := false
			for _, e := range events {
				if e.Role == "due-a" && strings.HasPrefix(e.Note, "lived") {
					lived, err := time.ParseDuration(strings.Fields(e.Note)[1])
					if err == nil && lived > l.cap {
						outlived = true
					}
				}
			}
			if !outlived {
				t.Error("no design A pass lived past its cap")
			}
		}
		l.checkFiles(rs)
	})
}

// Constraint (6): a job turned off while it waits for a place does not
// start; a job added, and a job whose Runs changed, while a long pass
// runs are started at their new times.
func TestFreshness(t *testing.T) {
	eachDesign(t, func(t *testing.T, design string, cgroup bool) {
		l := newLab(t, design, cgroup, simDay(0, 50),
			spec{id: "ja", runs: daily("01:00"), on: true, takes: 3 * time.Hour},
			spec{id: "jb", runs: daily("01:00"), on: true, takes: 5 * time.Hour},
			spec{id: "joff", runs: daily("01:10"), on: true, takes: 20 * time.Minute},
			spec{id: "jmove", runs: daily("23:00"), on: true, takes: 10 * time.Minute},
		)
		// jnew's backup takes ten minutes in every process started from
		// now on, its pass included.
		l.takes("jnew", 10*time.Minute)
		l.run(simDay(5, 15),
			action{simDay(1, 30), func() { l.editJob("joff", func(j map[string]any) { j["enabled"] = false }) }},
			action{simDay(2, 0), func() {
				l.editJob("jmove", func(j map[string]any) {
					j["runs"] = daily("04:40")
					j["runs_since"] = simDay(2, 0).Format(time.RFC3339)
				})
			}},
			action{simDay(2, 30), func() {
				l.addJob(spec{id: "jnew", runs: daily("04:20"), on: true, takes: 10 * time.Minute}, simDay(2, 30))
			}},
		)
		events := l.read()
		rs := runs(events)
		l.report("freshness/"+design, rs)
		checkNeverTwice(t, rs)
		waited := false
		for _, e := range events {
			if e.Job == "joff" && e.Ev == "wait" {
				waited = true
			}
		}
		if !waited {
			t.Error("joff never waited for a place")
		}
		if s := l.starts(rs, "joff"); len(s) != 0 {
			t.Errorf("joff, turned off while it waited, started: %+v", s)
		}
		for id, at := range map[string]time.Time{"jnew": simDay(4, 20), "jmove": simDay(4, 40)} {
			s := l.starts(rs, id)
			if len(s) != 1 || s[0].start.Before(at) || s[0].start.Sub(at) > 15*time.Minute || !s[0].ok {
				t.Errorf("job %s: %+v, want one run started within 15 minutes of %s", id, s, at.Format("15:04"))
			}
		}
		if design == "a" {
			// Seen by the pass that was already running, not a new one.
			pid := 0
			for _, r := range rs {
				if r.job == "jb" {
					pid = r.pid
				}
			}
			for _, r := range l.starts(rs, "jnew") {
				if r.pid != pid {
					t.Errorf("jnew was started by pass %d, not by the pass %d that ran since 01:00", r.pid, pid)
				}
			}
		}
		l.checkFiles(rs)
	})
}

// What systemd's default KillMode=control-group does to each design:
// design B's job process is stopped when backup --due exits, before it
// records a start, so jobs-due.json is untouched, the job stays due and
// every elapse spawns it again, and no run of it ever starts or
// finishes; design A's run ends OK.
func TestBUnderControlGroup(t *testing.T) {
	for _, design := range []string{"a", "b"} {
		t.Run(strings.ToUpper(design), func(t *testing.T) {
			l := newLab(t, design, true, simDay(0, 50),
				spec{id: "ja", runs: daily("01:00"), on: true, takes: time.Hour},
			)
			l.run(simDay(2, 30))
			rs := runs(l.read())
			l.report("control-group/"+design, rs)
			okRuns := 0
			for _, r := range rs {
				if r.ok {
					okRuns++
				}
			}
			js, err := job.ReadJobState(l.stateDir)
			if err != nil {
				t.Fatal(err)
			}
			okState := false
			for _, units := range js["ja"] {
				for _, acts := range units {
					if acts["backup"].OK {
						okState = true
					}
				}
			}
			switch design {
			case "a":
				if len(rs) != 1 || okRuns != 1 || !okState {
					t.Errorf("design A: runs %+v, OK in state-jobs.json %v; want one OK run", rs, okState)
				}
				l.checkFiles(rs)
			case "b":
				// The job process is stopped wherever it is: before its
				// start (no run), or inside the backup (an interrupted run).
				if okRuns != 0 || okState {
					t.Errorf("design B under KillMode=control-group: runs %+v, OK in state %v; want no run to finish", rs, okState)
				}
				dues, _ := job.ReadJobDues(l.stateDir)
				t.Logf("jobs-due.json after the pass: %+v", dues)
			}
		})
	}
}

// Design A's unit has no TimeoutStartSec (its pass may outlive any
// bound while jobs keep falling due), so the pass bounds each job run
// itself: a run that hangs past the limit (two hours here, 20 in the
// product) is stopped as an interrupted run, and the hourly job beside it
// goes on starting on time.
func TestAJobLimit(t *testing.T) {
	l := newLab(t, "a", true, simDay(0, 50),
		spec{id: "jhang", runs: daily("01:00"), on: true, takes: 4 * time.Hour},
		spec{id: "jhour", runs: hourly(35), on: true, takes: 10 * time.Minute},
	)
	l.jobLimit = 2 * time.Hour
	l.run(simDay(4, 0))
	rs := runs(l.read())
	l.report("job-limit/a", rs)
	hang := l.starts(rs, "jhang")
	if len(hang) != 1 || !hang[0].intr || hang[0].end.Sub(hang[0].start) > 2*time.Hour+5*time.Minute {
		t.Errorf("the hung job: %+v, want one run stopped after two hours", hang)
	}
	hour := l.starts(rs, "jhour")
	if len(hour) != 3 {
		t.Errorf("hourly job: %d runs, want 3", len(hour))
	}
	for _, r := range hour {
		if d := r.start.Sub(simTime(r.due)); d > 15*time.Minute || !r.ok {
			t.Errorf("hourly run due at %s started %s late, ok=%v", r.due, d, r.ok)
		}
	}
	checkNeverTwice(t, rs)
	l.checkFiles(rs)
}

// Design A keeps the order the jobs fell due when a place frees during a
// round: jc (due 01:30) and jd (due 01:40) both wait while the test holds
// both places, and the place the test frees right after jc's first try
// (as one of the pass's own runs ending between two start decisions of
// one round would) goes to jc in the next round, not to jd later in the
// same round. The pass runs in this process so that the place can be
// freed at exactly that moment (Options.AfterNoPlace).
func TestAOrderWhenAPlaceFreesInARound(t *testing.T) {
	l := newLab(t, "a", true, simDay(1, 20),
		spec{id: "jc", runs: daily("01:30"), on: true, takes: time.Hour},
		spec{id: "jd", runs: daily("01:40"), on: true, takes: time.Hour},
	)
	for _, kv := range l.env {
		k, v, _ := strings.Cut(kv, "=")
		t.Setenv(k, v)
	}
	cfg, err := config.Load(l.cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	if err := (job.Env{Cfg: cfg}).Prepare(); err != nil {
		t.Fatal(err)
	}
	var held []func()
	for i := 1; i <= l.places; i++ {
		unlock, ok, err := flockNB(filepath.Join(l.stateDir, "locks", fmt.Sprintf("place-%d.lock", i)))
		if err != nil || !ok {
			t.Fatalf("place %d: ok=%v %v", i, ok, err)
		}
		held = append(held, unlock)
	}
	defer func() {
		for _, u := range held {
			if u != nil {
				u()
			}
		}
	}()
	sim := Sim{Real0: time.Now(), Sim0: simDay(1, 45), Scale: scale}
	var tried []string
	o := Options{
		CfgPath: l.cfgPath, Places: l.places, Cap: 2 * time.Hour, JobLimit: 20 * time.Hour, Tick: time.Minute,
		Sim: sim, Rec: Recorder{Path: l.events, Role: "due-a", Sim: sim},
		AfterNoPlace: func(id string) {
			tried = append(tried, id)
			if len(tried) == 1 {
				held[0]()
				held[0] = nil
			}
		},
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	ret := make(chan int, 1)
	go func() { ret <- RunA(ctx, o) }()
	var first runRec
	for deadline := time.Now().Add(20 * time.Second); ; {
		if rs := runs(l.read()); len(rs) > 0 {
			first = rs[0]
			break
		}
		if time.Now().After(deadline) {
			t.Fatal("no job started within 20 seconds")
		}
		time.Sleep(10 * time.Millisecond)
	}
	cancel()
	<-ret
	l.report("order-when-a-place-frees/a", runs(l.read()))
	if first.job != "jc" || first.place != 1 {
		t.Errorf("the place freed during the round went to %s (place %d), want jc, which fell due first", first.job, first.place)
	}
	if len(tried) == 0 || tried[0] != "jc" {
		t.Errorf("first start decisions without a place: %v, want jc first", tried)
	}
}

// Design A's lifetime cap ends a pass: once past its cap (one hour here)
// with none of its own runs going, the pass exits although jb is due and
// waits for the one place, which a Run now holds; the next elapse starts
// a fresh pass, which starts jb when the Run now ends.
func TestACapEndsAPass(t *testing.T) {
	l := newLab(t, "a", true, simDay(0, 50),
		spec{id: "ja", runs: daily("01:00"), on: true, takes: 90 * time.Minute},
		spec{id: "jb", runs: daily("02:10"), on: true, takes: 10 * time.Minute},
		spec{id: "jr", on: true, takes: time.Hour},
	)
	l.places = 1
	l.cap = time.Hour
	l.run(simDay(4, 0), action{simDay(2, 5), func() { l.runNow("jr") }})
	events := l.read()
	rs := runs(events)
	l.report("cap-ends-a-pass/a", rs)
	checkNeverTwice(t, rs)
	ja, jb, jr := l.starts(rs, "ja"), l.starts(rs, "jb"), l.starts(rs, "jr")
	if len(ja) != 1 || len(jb) != 1 || len(jr) != 1 || !ja[0].ok || !jb[0].ok || !jr[0].ok {
		t.Fatalf("runs: ja %+v, jb %+v, jr %+v; want one OK run each", ja, jb, jr)
	}
	capExit, exited := false, false
	for _, e := range events {
		if e.PID != ja[0].pid || e.Role != "due-a" {
			continue
		}
		if e.Ev == "note" && strings.HasPrefix(e.Note, "past its cap") {
			capExit = true
		}
		if e.Ev == "proc-exit" && e.Real < jb[0].realStart {
			exited = true
		}
	}
	if !capExit || !exited {
		t.Errorf("the pass that ran ja (pid %d): cap note %v, exited before jb started %v; want both", ja[0].pid, capExit, exited)
	}
	if jb[0].pid == ja[0].pid {
		t.Errorf("jb was started by the capped pass %d, want a fresh pass", jb[0].pid)
	}
	if jb[0].realStart < jr[0].realEnd {
		t.Errorf("jb started at %s, before the Run now that held the place ended", jb[0].start.Format("15:04"))
	}
	l.checkFiles(rs)
}

// A Run now is not starved by the pass: jlong holds one place, four
// half-hour jobs due from 01:05 to 01:20 queue for the other, and a Run
// now pressed at 01:40 takes the next place that frees (02:05), before
// the due jobs still waiting, instead of waiting until the queue is
// empty because the pass takes back each place it frees at once.
func TestARunNowNotStarved(t *testing.T) {
	l := newLab(t, "a", true, simDay(0, 50),
		spec{id: "jlong", runs: daily("01:00"), on: true, takes: 4 * time.Hour},
		spec{id: "jd1", runs: daily("01:05"), on: true, takes: 30 * time.Minute},
		spec{id: "jd2", runs: daily("01:10"), on: true, takes: 30 * time.Minute},
		spec{id: "jd3", runs: daily("01:15"), on: true, takes: 30 * time.Minute},
		spec{id: "jd4", runs: daily("01:20"), on: true, takes: 30 * time.Minute},
		spec{id: "jr", on: true, takes: 20 * time.Minute},
	)
	l.run(simDay(5, 15), action{simDay(1, 40), func() { l.runNow("jr") }})
	rs := runs(l.read())
	l.report("run-now-not-starved/a", rs)
	checkNeverTwice(t, rs)
	if n := maxAtOnce(rs); n != 2 {
		t.Errorf("most runs at once: %d, want 2", n)
	}
	jr := l.starts(rs, "jr")
	if len(jr) != 1 || !jr[0].ok {
		t.Fatalf("the Run now: %+v, want one run that ends OK", jr)
	}
	// The first place to free after 01:40 is jd2's (due at 02:05; later
	// when the machine is loaded): the Run now takes it within its poll.
	jd2 := l.starts(rs, "jd2")
	if len(jd2) != 1 || jd2[0].end.IsZero() {
		t.Fatalf("jd2: %+v, want one run that ended", jd2)
	}
	if d := jr[0].start.Sub(jd2[0].end); d > 15*time.Minute {
		t.Errorf("the Run now pressed at 01:40 started at %s, %s after the place jd2 freed at %s; want it in that place", jr[0].start.Format("15:04"), d, jd2[0].end.Format("15:04"))
	}
	for _, id := range []string{"jd3", "jd4"} {
		s := l.starts(rs, id)
		if len(s) != 1 || !s[0].ok {
			t.Errorf("job %s: %+v, want one run that ends OK", id, s)
		} else if s[0].realStart < jr[0].realStart {
			t.Errorf("job %s started at %s, before the Run now that waited since 01:40", id, s[0].start.Format("15:04"))
		}
	}
	l.checkFiles(rs)
}
