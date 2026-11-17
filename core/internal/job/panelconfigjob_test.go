package job

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// pcFixture is a job's run with the configuration phase: jobEnv, with
// j1 taking sources, a stand-in subscription_config_command and a
// wrapper round the fake restic.
type pcFixture struct {
	e   Env
	env map[string]string
	log func() string
	dir string // the stand-in's and the wrapper's records
}

// standInArgs parses the stand-in's arguments: $sub and $out.
const standInArgs = `sub=; out=
while [ $# -gt 0 ]; do
  case "$1" in --domains-name) sub=$2; shift ;; -output-file) out=$2; shift ;; esac
  shift
done
`

// pcSetup is jobEnv with j1's sources set to sources (panel-config among
// them), the phase's waits short, and the server's
// subscription_config_command a stand-in whose body runs after
// standInArgs; every call appends its arguments to dir/argv and
// "<sub> <out>" to dir/calls.
// restic is a wrapper that records each call's environment, and for a
// backup through standard input the mode and link count of that input
// and what the staging directory holds, then runs the fake restic.
func pcSetup(t *testing.T, body string, sources ...string) *pcFixture {
	t.Helper()
	e, env, log := jobEnv(t)
	e.Job.Sources = sources
	e.Cfg.Jobs[0].Sources = sources
	dir := t.TempDir()
	setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 10*time.Millisecond)
	standIn := testutil.FakeCommand(t, "plesk", `echo "$*" >> `+dir+`/argv
`+standInArgs+`echo "$sub $out" >> `+dir+`/calls
`+body)
	e.Inv.Server = &inventory.Server{SubscriptionConfigCommand: []string{standIn, "bin", "pleskbackup", "--domains-name", "{subscription}",
		"-exclude-mail", "-output-file", "{output}"}}
	wrapper := testutil.FakeCommand(t, "restic", `env | sort > "`+dir+`/restic-env.$$"
case " $* " in *" --stdin "*)
  stat -L -c '%a %h' /dev/stdin >> "`+dir+`/stdin-mode"
  ls -A "`+e.StagingDir()+`" | tr '\n' ' ' >> "`+dir+`/staging-during"
  echo >> "`+dir+`/staging-during" ;;
esac
exec "`+e.Cfg.ResticBin+`" "$@"`)
	e.Cfg.ResticBin = wrapper
	return &pcFixture{e: e, env: env, log: log, dir: dir}
}

// setPanelConfigVars sets the phase's variables for one test.
func setPanelConfigVars(t *testing.T, atOnce int, stagger, budget, runBudget, limit, poll time.Duration) {
	t.Helper()
	a, s, b, rb, l, p := PanelConfigAtOnce, PanelConfigStagger, PanelConfigBudget, PanelConfigRunBudget, PanelConfigCallLimit, PanelConfigPoll
	t.Cleanup(func() {
		PanelConfigAtOnce, PanelConfigStagger, PanelConfigBudget, PanelConfigRunBudget, PanelConfigCallLimit, PanelConfigPoll = a, s, b, rb, l, p
	})
	PanelConfigAtOnce, PanelConfigStagger, PanelConfigBudget, PanelConfigRunBudget, PanelConfigCallLimit, PanelConfigPoll = atOnce, stagger, budget, runBudget, limit, poll
}

// writeCfg is the stand-in body that writes a small configuration.
const writeCfg = `printf 'cfg-%s\n' "$sub" > "$out"`

// read returns the content of one of f's records ("" when missing).
func (f *pcFixture) read(name string) string {
	b, _ := os.ReadFile(filepath.Join(f.dir, name))
	return string(b)
}

// calls are the subscriptions the stand-in ran for, in order.
func (f *pcFixture) calls() []string {
	var out []string
	for _, l := range strings.Split(strings.TrimSpace(f.read("calls")), "\n") {
		if l != "" {
			out = append(out, strings.Fields(l)[0])
		}
	}
	return out
}

// subsFor replaces the inventory with n subscriptions s1.example.test
// to s<n>.example.test, each with Website files and covered by jobs.
func subsFor(e *Env, n int, jobs ...string) {
	var subs []inventory.Subscription
	for i := 1; i <= n; i++ {
		name := fmt.Sprintf("s%d.example.test", i)
		s := inventory.Subscription{Name: name, SysUser: fmt.Sprintf("user%d", i), UID: 10100 + i, GID: 1004, Home: "/var/www/vhosts/" + name,
			Features: []string{"files"}, Files: []string{"/var/www/vhosts/" + name}, FileExcludes: inventory.DefaultFileExcludes}
		for _, j := range jobs {
			s.Jobs = append(s.Jobs, inventory.SubscriptionJob{ID: j})
		}
		subs = append(subs, s)
	}
	e.Inv.Subscriptions = subs
}

// panelResults are the panel-config results of rs.
func panelResults(rs []Result) []Result {
	var out []Result
	for _, r := range rs {
		if r.Unit == PanelConfigTag {
			out = append(out, r)
		}
	}
	return out
}

// jobStaged starts the name of a staging file of the phase: not
// stagingPrefix, so the sweep of the 0.3.0 runs never removes it.
const jobStaged = "job-panel-config-slot"

// phaseFiles lists the staging files of the phase.
func phaseFiles(t *testing.T, e Env) []string {
	t.Helper()
	m, err := filepath.Glob(filepath.Join(e.StagingDir(), jobStaged+"*"))
	if err != nil {
		t.Fatal(err)
	}
	return m
}

// (d) One call per covered subscription: the stand-in gets the
// subscription's name and a file of its own in the staging directory,
// and restic backs that file up through its standard input under the
// name panel-config-<subscription>.tar, with the host and the job's
// tags, in the job's repository of that subscription; nothing runs for
// the subscriptions j1 does not cover.
func TestPanelConfigJobArgv(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "db", "panel-config")
	rs := f.e.BackupJob(context.Background())
	pc := panelResults(rs)
	if len(rs) != 3 || len(pc) != 1 {
		t.Fatalf("%+v", rs)
	}
	if r := pc[0]; !r.OK || r.Subscription != "example.test" || r.Job != "j1" || r.Action != "backup" || r.Snapshot == "" || r.DataAdded != 1024 || r.Seconds != 1.5 {
		t.Errorf("result %+v", r)
	}
	calls := strings.Split(strings.TrimSpace(f.read("calls")), "\n")
	if len(calls) != 1 {
		t.Fatalf("calls %q", calls)
	}
	c := strings.Fields(calls[0])
	staging := f.e.StagingDir() + "/" + jobStaged + "1-"
	if c[0] != "example.test" || !strings.HasPrefix(c[1], staging) || !strings.HasSuffix(c[1], ".tar") ||
		strings.TrimSpace(f.read("argv")) != "bin pleskbackup --domains-name example.test -exclude-mail -output-file "+c[1] {
		t.Errorf("stand-in %q, argv %q", c, f.read("argv"))
	}
	var backups []string
	for _, l := range logLines(f.log()) {
		if strings.HasPrefix(l, "backup ") && strings.Contains(l, "--stdin ") {
			backups = append(backups, l)
		}
	}
	want := "backup --json --host host.example.test --stdin --stdin-filename panel-config-example.test.tar --tag panel-config --tag job:j1 --tag relical-job"
	if len(backups) != 1 || backups[0] != want {
		t.Errorf("restic:\n%s\nwant\n%s", strings.Join(backups, "\n"), want)
	}
	if got := readFile(f.env["FAKE_LOG"] + ".stdin"); !strings.Contains(got, "cfg-example.test\n") {
		t.Errorf("stored %q", got)
	}
	if strings.Contains(f.log(), "other.example.test") || strings.Contains(f.log(), "third.example.test") || strings.Contains(f.read("calls"), "other.example.test") {
		t.Errorf("ran for a subscription j1 does not cover:\n%s", f.log())
	}
	if repos := repoEnv(f.env); strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") || !strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") {
		t.Errorf("not the job's destination:\n%s", repos)
	}
}

func readFile(p string) string {
	b, _ := os.ReadFile(p)
	return string(b)
}

// (e) The key: the command gets the subscription's key as
// PLESK_BACKUP_PASSWORD; no restic call of the run, and so no mysqldump
// it starts, ever has it in its environment.
func TestPanelConfigJobKey(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "db", "panel-config")
	keySeen := filepath.Join(f.dir, "key-seen")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", standInArgs+
		`printf '%s' "$PLESK_BACKUP_PASSWORD" > "`+keySeen+`"
`+writeCfg)
	dump := f.e.Cfg.MysqldumpBin
	f.e.Cfg.MysqldumpBin = testutil.FakeCommand(t, "mysqldump", `env >> "`+f.dir+`/mysqldump-env"
exec "`+dump+`" "$@"`)
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 3 || !rs[0].OK || !rs[1].OK || !rs[2].OK || rs[2].Unit != PanelConfigTag {
		t.Fatalf("%+v", rs)
	}
	key, err := os.ReadFile(filepath.Join(f.e.Cfg.KeysDir, "example.test.key"))
	if err != nil {
		t.Fatal(err)
	}
	if got := f.read("key-seen"); got == "" || got != strings.TrimSpace(string(key)) {
		t.Errorf("the command saw %q, the key is %q", got, key)
	}
	if f.read("mysqldump-env") == "" {
		t.Fatal("the mysqldump stand-in did not run")
	}
	envs, _ := filepath.Glob(filepath.Join(f.dir, "restic-env.*"))
	if len(envs) < 4 {
		t.Fatalf("restic ran %d times", len(envs))
	}
	all := f.read("mysqldump-env")
	for _, p := range envs {
		all += readFile(p)
	}
	if strings.Contains(all, "PLESK_BACKUP_PASSWORD") || strings.Contains(all, strings.TrimSpace(string(key))) {
		t.Errorf("restic or mysqldump saw the key:\n%s", all)
	}
}

// (e) The command's environment is built from scratch: it starts with
// PATH and PLESK_BACKUP_PASSWORD and nothing else, whatever relical's own
// environment holds. /proc/$$/environ is what the command was started
// with, before its shell adds anything.
func TestPanelConfigJobCommandEnvironment(t *testing.T) {
	t.Setenv("RELICAL_TEST_OUTER", "must-not-reach-the-panel")
	f := pcSetup(t, writeCfg, "panel-config")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", `tr '\0' '\n' < /proc/$$/environ > "`+f.dir+`/command-env"
`+standInArgs+writeCfg)
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	var names []string
	for _, l := range strings.Split(strings.TrimSpace(f.read("command-env")), "\n") {
		names = append(names, strings.SplitN(l, "=", 2)[0])
	}
	sort.Strings(names)
	if strings.Join(names, " ") != "PATH PLESK_BACKUP_PASSWORD" {
		t.Errorf("the command started with %v", names)
	}
	if !strings.Contains(f.read("command-env"), "PATH="+os.Getenv("PATH")+"\n") {
		t.Errorf("PATH is not relical's own:\n%s", f.read("command-env"))
	}
}

// (l) A stop before the phase: once the run's context has ended no
// panel-config result is written, even with no usable command (which
// would otherwise fail every subscription at once).
func TestPanelConfigJobNoPhaseAfterAStop(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "panel-config")
	f.e.Inv.Server = nil
	subsFor(&f.e, 3, "j1")
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	f.e.Progress = func([]Result) { cancel() }
	rs := f.e.BackupJob(ctx)
	if len(rs) == 0 || len(panelResults(rs)) != 0 {
		t.Fatalf("%+v", rs)
	}
}

// (e) A command that prints the key and fails: the result's error, the
// state file and the run log hold *** and never the key; no snapshot.
func TestPanelConfigJobKeyRedacted(t *testing.T) {
	f := pcSetup(t, `echo "pleskbackup: bad password $PLESK_BACKUP_PASSWORD here" >&2; exit 1`, "panel-config")
	lg := OpenLog(f.e.Cfg, "backup", []string{"--job", "j1"}, f.e.Now)
	f.e.Progress = func(rs []Result) {
		if err := f.e.Record(rs); err != nil {
			t.Error(err)
		}
		for _, r := range rs {
			lg.Result(r)
		}
	}
	rs := f.e.BackupJob(context.Background())
	key := strings.TrimSpace(readFile(filepath.Join(f.e.Cfg.KeysDir, "example.test.key")))
	if len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || key == "" {
		t.Fatalf("%+v", rs)
	}
	if e := rs[0].Error; strings.Contains(e, key) || !strings.Contains(e, "bad password *** here") || !strings.Contains(e, "exit 1") {
		t.Errorf("error %q", e)
	}
	st := readFile(filepath.Join(f.e.Cfg.StateDir, JobStateFile))
	runLog := readFile(filepath.Join(f.e.Cfg.StateDir, LogName))
	for name, s := range map[string]string{"state-jobs.json": st, "run log": runLog} {
		if strings.Contains(s, key) || !strings.Contains(s, "bad password *** here") {
			t.Errorf("%s:\n%s", name, s)
		}
	}
	if strings.Contains(f.log(), "--stdin ") {
		t.Errorf("a backup ran:\n%s", f.log())
	}
	js, _ := ReadJobState(f.e.Cfg.StateDir)
	if _, ok := NewestGood(js, "j1", "example.test", PanelConfigTag); ok {
		t.Error("a good backup recorded")
	}
}

// (f) Order: every result of Mail, Website files and Databases comes
// before the phase's; within the phase the subscriptions without a
// newest good backup start first in inventory order, then the oldest
// newest good first.
func TestPanelConfigJobOrder(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "panel-config")
	setPanelConfigVars(t, 1, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 5*time.Millisecond)
	subsFor(&f.e, 6, "j1")
	good := func(sub string, day int) Result {
		return Result{Subscription: sub, Unit: PanelConfigTag, Action: "backup", Job: "j1", OK: true, Snapshot: "abc",
			Time: time.Date(2026, 10, day, 2, 0, 0, 0, time.UTC)}
	}
	bad := Result{Subscription: "s4.example.test", Unit: PanelConfigTag, Action: "backup", Job: "j1", Error: "x",
		Time: time.Date(2026, 10, 14, 2, 0, 0, 0, time.UTC)}
	for _, rs := range [][]Result{{good("s2.example.test", 10), good("s4.example.test", 5), good("s5.example.test", 12)}, {bad}} {
		if err := f.e.Record(rs); err != nil {
			t.Fatal(err)
		}
	}
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 12 {
		t.Fatalf("%d results: %+v", len(rs), rs)
	}
	for i, r := range rs {
		if (i < 6) != (r.Unit == FilesTag) {
			t.Errorf("result %d is %s: the parts do not come before the configuration", i, r.Unit)
		}
	}
	want := "s1.example.test s3.example.test s6.example.test s4.example.test s2.example.test s5.example.test"
	if got := strings.Join(f.calls(), " "); got != want {
		t.Errorf("calls %s\nwant  %s", got, want)
	}
	var order []string
	for _, r := range panelResults(rs) {
		order = append(order, r.Subscription)
	}
	if strings.Join(order, " ") != want {
		t.Errorf("results %v", order)
	}
}

// When state-jobs.json cannot be read, the phase runs in inventory order
// and says so once.
func TestPanelConfigJobOrderWithoutState(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	setPanelConfigVars(t, 1, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 5*time.Millisecond)
	subsFor(&f.e, 3, "j1")
	if err := os.WriteFile(filepath.Join(f.e.Cfg.StateDir, JobStateFile), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	var notes []string
	f.e.Note = func(n string) { notes = append(notes, n) }
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 3 || strings.Join(f.calls(), " ") != "s1.example.test s2.example.test s3.example.test" {
		t.Fatalf("%+v %v", rs, f.calls())
	}
	if len(notes) != 1 || !strings.Contains(notes[0], "inventory order") {
		t.Errorf("notes %q", notes)
	}
}

// (g) A job whose only source is panel-config gives no loop result (no
// noUnits note) and one panel-config result per subscription.
func TestPanelConfigJobOnlySource(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	subsFor(&f.e, 3, "j1")
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 3 {
		t.Fatalf("%+v", rs)
	}
	for _, r := range rs {
		if r.Unit != PanelConfigTag || !r.OK || r.Note != "" {
			t.Errorf("%+v", r)
		}
	}
	if strings.Contains(f.log(), "--one-file-system") {
		t.Errorf("a files backup ran:\n%s", f.log())
	}
}

// interval is one call of the stand-in, from its start to its end.
type interval struct{ start, end int64 }

// intervals reads the "<start> <end>" lines a timing stand-in wrote.
func intervals(t *testing.T, s string) []interval {
	t.Helper()
	var out []interval
	for _, l := range strings.Split(strings.TrimSpace(s), "\n") {
		f := strings.Fields(l)
		if len(f) != 2 {
			t.Fatalf("timing line %q", l)
		}
		a, _ := strconv.ParseInt(f[0], 10, 64)
		b, _ := strconv.ParseInt(f[1], 10, 64)
		out = append(out, interval{a, b})
	}
	return out
}

// maxOverlap is the most intervals running at one moment.
func maxOverlap(iv []interval) int {
	type ev struct {
		t int64
		d int
	}
	var evs []ev
	for _, i := range iv {
		evs = append(evs, ev{i.start, 1}, ev{i.end, -1})
	}
	sort.Slice(evs, func(a, b int) bool {
		if evs[a].t != evs[b].t {
			return evs[a].t < evs[b].t
		}
		return evs[a].d < evs[b].d
	})
	n, max := 0, 0
	for _, e := range evs {
		n += e.d
		if n > max {
			max = n
		}
	}
	return max
}

// (h) Slots: two jobs run at the same time over six subscriptions each,
// with two slots: never more than two calls at once across both, through
// locks/panel-config-1.lock and -2.lock, and no job-*.lock.
func TestPanelConfigJobSlots(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	times := filepath.Join(f.dir, "times")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", standInArgs+
		`s=$(date +%s%N); sleep 0.3; `+writeCfg+`; echo "$s $(date +%s%N)" >> "`+times+`"`)
	setPanelConfigVars(t, 2, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 10*time.Millisecond)
	f.e.Cfg.Jobs[1].Sources = []string{"panel-config"}
	subsFor(&f.e, 6, "j1", "j2")
	e2 := f.e
	j2 := f.e.Cfg.Jobs[1]
	e2.Job = &j2
	var wg sync.WaitGroup
	var r1, r2 []Result
	wg.Add(2)
	go func() { defer wg.Done(); r1 = f.e.BackupJob(context.Background()) }()
	go func() { defer wg.Done(); r2 = e2.BackupJob(context.Background()) }()
	wg.Wait()
	if len(r1) != 6 || len(r2) != 6 {
		t.Fatalf("%+v\n%+v", r1, r2)
	}
	for _, r := range append(r1, r2...) {
		if !r.OK || r.Unit != PanelConfigTag {
			t.Errorf("%+v", r)
		}
	}
	iv := intervals(t, readFile(times))
	if len(iv) != 12 {
		t.Fatalf("%d calls", len(iv))
	}
	if n := maxOverlap(iv); n != 2 {
		t.Errorf("at most %d calls at once, want 2", n)
	}
	first, last := iv[0].start, iv[0].end
	for _, i := range iv {
		if i.start < first {
			first = i.start
		}
		if i.end > last {
			last = i.end
		}
	}
	t.Logf("12 calls of 300 ms on 2 slots took %v (overlap at most %d)", time.Duration(last-first), maxOverlap(iv))
	locks, _ := filepath.Glob(filepath.Join(f.e.Cfg.StateDir, "locks", "*"))
	var names []string
	for _, l := range locks {
		names = append(names, filepath.Base(l))
	}
	have := strings.Join(names, " ")
	if !strings.Contains(have, "panel-config-1.lock") || !strings.Contains(have, "panel-config-2.lock") || strings.Contains(have, "panel-config-3.lock") {
		t.Errorf("locks: %s", have)
	}
	for _, n := range names {
		if strings.HasPrefix(n, "job-") {
			t.Errorf("the phase made %s", n)
		}
	}
}

// (i) Stagger: two starts of one job's phase are never closer than
// PanelConfigStagger, with four slots free.
func TestPanelConfigJobStagger(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	setPanelConfigVars(t, 4, 200*time.Millisecond, 8*time.Hour, 16*time.Hour, 15*time.Minute, 10*time.Millisecond)
	subsFor(&f.e, 5, "j1")
	f.e.Now = time.Now
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 5 {
		t.Fatalf("%+v", rs)
	}
	var starts []time.Time
	for _, r := range rs {
		starts = append(starts, r.Time)
	}
	sort.Slice(starts, func(a, b int) bool { return starts[a].Before(starts[b]) })
	least := time.Hour
	for i := 1; i < len(starts); i++ {
		if d := starts[i].Sub(starts[i-1]); d < least {
			least = d
		}
	}
	if least < 200*time.Millisecond {
		t.Errorf("two starts %v apart", least)
	}
	t.Logf("closest starts %v apart", least)
}

// countingClock is a test clock that advances by step for every call
// the stand-in has made (one line in calls).
func countingClock(f *pcFixture, base time.Time, step time.Duration) func() time.Time {
	return func() time.Time {
		return base.Add(time.Duration(len(f.calls())) * step)
	}
}

// (j) The budget, on the test clock (3 h per call): with 8 h the phase
// starts the calls before 8 h and gives every other subscription a
// failed result PanelConfigNotTriedTime, with no restic; with the run
// started 15 h before, the 16-h run budget stops it after one call.
func TestPanelConfigJobBudget(t *testing.T) {
	base := time.Date(2026, 10, 15, 2, 0, 0, 0, time.UTC)
	for _, c := range []struct {
		name       string
		runStarted time.Time
		calls      int
	}{
		{"phase budget", time.Time{}, 3},
		{"run budget", base.Add(-15 * time.Hour), 1},
	} {
		t.Run(c.name, func(t *testing.T) {
			f := pcSetup(t, writeCfg, "panel-config")
			setPanelConfigVars(t, 1, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 5*time.Millisecond)
			subsFor(&f.e, 6, "j1")
			f.e.Now = countingClock(f, base, 3*time.Hour)
			f.e.RunStarted = c.runStarted
			rs := f.e.BackupJob(context.Background())
			if len(rs) != 6 || len(f.calls()) != c.calls {
				t.Fatalf("%d calls: %+v", len(f.calls()), rs)
			}
			called := map[string]bool{}
			for _, s := range f.calls() {
				called[s] = true
			}
			for _, r := range rs {
				switch {
				case called[r.Subscription] && (!r.OK || r.Snapshot == ""):
					t.Errorf("call: %+v", r)
				case !called[r.Subscription] && (r.OK || r.Error != PanelConfigNotTriedTime || r.Unit != PanelConfigTag || r.Action != "backup" || r.Job != "j1"):
					t.Errorf("not tried: %+v", r)
				}
			}
			want := []string{"s1.example.test", "s2.example.test", "s3.example.test"}[:c.calls]
			if got := f.calls(); strings.Join(got, " ") != strings.Join(want, " ") {
				t.Errorf("calls %v, want %v", got, want)
			}
			if n := strings.Count(f.log(), "--stdin "); n != c.calls {
				t.Errorf("%d backups", n)
			}
		})
	}
}

// processGone is whether pid has ended (gone, or a zombie not yet reaped).
func processGone(pid int) bool {
	if syscall.Kill(pid, 0) != nil {
		return true
	}
	b, err := os.ReadFile(fmt.Sprintf("/proc/%d/stat", pid))
	if err != nil {
		return true
	}
	s := string(b)
	i := strings.LastIndex(s, ")")
	return i > 0 && len(s) > i+2 && s[i+2] == 'Z'
}

// waitGone waits up to five seconds for pid to end.
func waitGone(pid int) bool {
	for i := 0; i < 100; i++ {
		if processGone(pid) {
			return true
		}
		time.Sleep(50 * time.Millisecond)
	}
	return false
}

// (k) The call limit: a command that does not end is stopped, its whole
// group with it, and the result says so; nothing is backed up and no
// staging file is left.
func TestPanelConfigJobCallLimit(t *testing.T) {
	f := pcSetup(t, "", "panel-config")
	pid := filepath.Join(f.dir, "pid")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", standInArgs+
		`echo "$sub" >> "`+f.dir+`/calls"; sleep 600 & echo $! > "`+pid+`"; wait`)
	setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, time.Second, 10*time.Millisecond)
	start := time.Now()
	rs := f.e.BackupJob(context.Background())
	took := time.Since(start)
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "Plesk configuration: the backup ran longer than 1s and was stopped: ") {
		t.Fatalf("%+v", rs)
	}
	if took > 8*time.Second {
		t.Errorf("took %v", took)
	}
	t.Logf("stopped after %v: %s", took, rs[0].Error)
	n, err := strconv.Atoi(strings.TrimSpace(readFile(pid)))
	if err != nil {
		t.Fatal(err)
	}
	if !waitGone(n) {
		syscall.Kill(n, syscall.SIGKILL)
		t.Errorf("the command's child %d outlived the call", n)
	}
	if strings.Contains(f.log(), "--stdin ") || len(phaseFiles(t, f.e)) != 0 {
		t.Errorf("backed up or left a file:\n%s\n%v", f.log(), phaseFiles(t, f.e))
	}
}

// (k) The limit covers the backup of the file as well as the command: a
// restic that hangs on its --stdin backup after the command has finished
// is stopped once the call has run PanelConfigCallLimit, with the
// limit's message, no snapshot and no staging file left. The run's own
// context ends far later, so only the limit can stop it in time.
func TestPanelConfigJobCallLimitCoversTheBackup(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	real := f.e.Cfg.ResticBin
	f.e.Cfg.ResticBin = testutil.FakeCommand(t, "restic", `case " $* " in *" --stdin "*)
  echo started > "`+f.dir+`/backup-started"; exec sleep 600 ;;
esac
exec "`+real+`" "$@"`)
	setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, time.Second, 10*time.Millisecond)
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	start := time.Now()
	rs := f.e.BackupJob(ctx)
	took := time.Since(start)
	if f.read("backup-started") == "" {
		t.Fatalf("the backup never started: %+v", rs)
	}
	if len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || !strings.HasPrefix(rs[0].Error, "Plesk configuration: the backup ran longer than 1s and was stopped: ") {
		t.Fatalf("%+v", rs)
	}
	if took > 15*time.Second {
		t.Errorf("took %v", took)
	}
	if len(phaseFiles(t, f.e)) != 0 {
		t.Errorf("left %v", phaseFiles(t, f.e))
	}
}

// (l) A stop during the phase: SIGTERM reaches the call, no further call
// starts, and the subscriptions not started get no result.
func TestPanelConfigJobStop(t *testing.T) {
	f := pcSetup(t, "", "panel-config")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", standInArgs+
		`trap 'echo TERM >> "`+f.dir+`/term"; exit 143' TERM
echo "$sub $out" >> "`+f.dir+`/calls"; sleep 30 & wait`)
	setPanelConfigVars(t, 1, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 10*time.Millisecond)
	subsFor(&f.e, 4, "j1")
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go func() {
		for i := 0; i < 500 && f.read("calls") == ""; i++ {
			time.Sleep(10 * time.Millisecond)
		}
		time.Sleep(100 * time.Millisecond)
		cancel()
	}()
	rs := f.e.BackupJob(ctx)
	if len(rs) != 1 || rs[0].OK || rs[0].Subscription != "s1.example.test" || !strings.Contains(rs[0].Error, "stopped (context canceled)") {
		t.Fatalf("%+v", rs)
	}
	if got := f.calls(); len(got) != 1 {
		t.Errorf("calls %v", got)
	}
	if !strings.Contains(f.read("term"), "TERM") {
		t.Error("the call got no SIGTERM")
	}
	if len(phaseFiles(t, f.e)) != 0 {
		t.Errorf("left %v", phaseFiles(t, f.e))
	}
}

// (m) The breaker: with the destination unreachable the phase gives up
// after three subscriptions, as guarded does, and the rest get failed
// results with the breaker's message, the panel never asked.
func TestPanelConfigJobBreaker(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	setPanelConfigVars(t, 1, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 5*time.Millisecond)
	subsFor(&f.e, 6, "j1")
	f.e.Breaker = NewBreaker()
	f.env["FAKE_CONNECT_FAIL"] = "1"
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 6 || len(f.calls()) != 0 {
		t.Fatalf("%v %+v", f.calls(), rs)
	}
	for i, r := range rs {
		unreachable := strings.Contains(r.Error, "destination other unreachable; not tried")
		if r.OK || r.Unit != PanelConfigTag || (i < 3) == unreachable || !strings.Contains(r.Error, "unable to start the sftp session") {
			t.Errorf("%d: %+v", i, r)
		}
	}
}

// (n) Without a usable subscription_config_command each covered
// subscription gets a failed result, no command and no restic for it,
// and Mail, Website files and Databases run.
func TestPanelConfigJobNoCommand(t *testing.T) {
	for name, c := range map[string]struct {
		server *inventory.Server
		want   string
	}{
		"no server":  {nil, "the inventory gives no subscription_config_command"},
		"no command": {&inventory.Server{}, "the inventory gives no subscription_config_command"},
		"invalid": {&inventory.Server{SubscriptionConfigError: "subscription_config_command must not be empty"},
			"the inventory's subscription_config_command is invalid: subscription_config_command must not be empty"},
	} {
		t.Run(name, func(t *testing.T) {
			f := pcSetup(t, writeCfg, "mail", "files", "db", "panel-config")
			f.e.Inv.Server = c.server
			rs := f.e.BackupJob(context.Background())
			var units []string
			for _, r := range rs {
				units = append(units, r.Unit)
			}
			if strings.Join(units, " ") != "mail files db panel-config" || !rs[0].OK || !rs[1].OK || !rs[2].OK {
				t.Fatalf("%+v", rs)
			}
			if r := rs[3]; r.OK || r.Error != c.want || r.Subscription != "example.test" {
				t.Errorf("%+v", r)
			}
			if f.read("calls") != "" || strings.Contains(f.log(), "--stdin ") {
				t.Errorf("ran:\n%s", f.log())
			}
		})
	}
}

// (o) Nothing of the phase stays in the staging directory, whatever the
// outcome: the file the command writes is gone before restic reads it
// (restic gets it, mode 0600 and with no name left, on its standard
// input), and after a good call, a failed command, a failed backup, a
// stop and the limit. Files put there by hand stay: a job never cleans
// the staging directory.
func TestPanelConfigJobStaging(t *testing.T) {
	for _, c := range []struct {
		name, body string
		set        func(f *pcFixture)
		stop       bool
		ok         bool
	}{
		{name: "good", body: writeCfg, ok: true},
		{name: "failed command", body: writeCfg + "; exit 1"},
		{name: "failed backup", body: writeCfg, set: func(f *pcFixture) { f.env["FAKE_BACKUP_EXIT"] = "1" }},
		{name: "stop", body: writeCfg + `; sleep 30 & wait`, stop: true},
		{name: "limit", body: writeCfg + `; sleep 30 & wait`, set: func(f *pcFixture) {
			setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, time.Second, 10*time.Millisecond)
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			f := pcSetup(t, c.body, "panel-config")
			if c.set != nil {
				c.set(f)
			}
			hand := []string{stagingPrefix + "20261014T020000Z.tar", "notes.txt"}
			for _, h := range hand {
				if err := os.WriteFile(filepath.Join(f.e.StagingDir(), h), []byte("by hand"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			if c.stop {
				go func() {
					for i := 0; i < 500 && f.read("calls") == ""; i++ {
						time.Sleep(10 * time.Millisecond)
					}
					time.Sleep(100 * time.Millisecond)
					cancel()
				}()
			}
			rs := f.e.BackupJob(ctx)
			if len(rs) != 1 || rs[0].OK != c.ok {
				t.Fatalf("%+v", rs)
			}
			if got := phaseFiles(t, f.e); len(got) != 0 {
				t.Errorf("left %v", got)
			}
			left, _ := os.ReadDir(f.e.StagingDir())
			if len(left) != 2 || left[0].Name() != "notes.txt" || left[1].Name() != hand[0] {
				t.Errorf("staging holds %v", left)
			}
			if c.name == "good" || c.name == "failed backup" {
				if got := strings.TrimSpace(f.read("stdin-mode")); got != "600 0" {
					t.Errorf("restic's input: mode and links %q, want 600 0", got)
				}
				if got := strings.TrimSpace(f.read("staging-during")); got != "notes.txt panel-config-20261014T020000Z.tar" {
					t.Errorf("staging during the backup: %q", got)
				}
			}
		})
	}
}

// The staging directory must be root's own, mode 0700: otherwise no
// call runs and each subscription's part fails.
func TestPanelConfigJobStagingMode(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	if err := os.Chmod(f.e.StagingDir(), 0o755); err != nil {
		t.Fatal(err)
	}
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "must be a directory with mode 0700") || f.read("calls") != "" {
		t.Fatalf("%+v", rs)
	}
}

// A staging file a killed holder of the slot left is removed by the next
// holder of that slot before its call.
func TestPanelConfigJobRemovesItsSlotsLeftover(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	left := filepath.Join(f.e.StagingDir(), jobStaged+"1-0011223344556677.tar")
	if err := os.WriteFile(left, []byte("left"), 0o644); err != nil {
		t.Fatal(err)
	}
	if rs := f.e.BackupJob(context.Background()); len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if _, err := os.Lstat(left); !os.IsNotExist(err) {
		t.Errorf("%s: %v", left, err)
	}
}

// When the phase starts it removes what killed runs left in every slot
// it can take at that moment (slot 3 here, which its one call never
// uses), and nothing of a slot another run holds (slot 2), nor any file
// that is not the phase's.
func TestPanelConfigJobRemovesFreeSlotsLeftovers(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	free := filepath.Join(f.e.StagingDir(), jobStaged+"3-0011223344556677.tar")
	held := filepath.Join(f.e.StagingDir(), jobStaged+"2-8899aabbccddeeff.tar")
	other := filepath.Join(f.e.StagingDir(), "panel-config-20261014T020000Z.tar")
	for _, p := range []string{free, held, other} {
		if err := os.WriteFile(p, []byte("left"), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	release, ok, err := tryFlock(filepath.Join(f.e.Cfg.StateDir, "locks", panelConfigSlotLock(2)))
	if err != nil || !ok {
		t.Fatal(ok, err)
	}
	defer release()
	if rs := f.e.BackupJob(context.Background()); len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if _, err := os.Lstat(free); !os.IsNotExist(err) {
		t.Errorf("kept the free slot's %s: %v", free, err)
	}
	for _, p := range []string{held, other} {
		if _, err := os.Lstat(p); err != nil {
			t.Errorf("removed %s: %v", p, err)
		}
	}
}

// The sweep of the 0.3.0 runs (CleanStaging, under relical.lock, which a
// job does not take) can run while a call is writing its file: it leaves
// the phase's file alone, and the call backs it up.
func TestPanelConfigJobSurvivesTheSweep(t *testing.T) {
	written, goOn := filepath.Join(t.TempDir(), "written"), filepath.Join(t.TempDir(), "go")
	f := pcSetup(t, writeCfg+`
touch "`+written+`"
i=0; while [ ! -e "`+goOn+`" ] && [ $i -lt 1000 ]; do sleep 0.01; i=$((i+1)); done`, "panel-config")
	swept := make(chan error, 1)
	go func() {
		for i := 0; i < 1000; i++ {
			if _, err := os.Lstat(written); err == nil {
				break
			}
			time.Sleep(10 * time.Millisecond)
		}
		err := f.e.CleanStaging()
		os.WriteFile(goOn, nil, 0o600)
		swept <- err
	}()
	rs := f.e.BackupJob(context.Background())
	if err := <-swept; err != nil {
		t.Fatal(err)
	}
	if len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if got := readFile(f.env["FAKE_LOG"] + ".stdin"); !strings.Contains(got, "cfg-example.test\n") {
		t.Errorf("stored %q", got)
	}
}

// The call waits for the repository lock, shared: while a prune or a
// forget of another job holds it exclusive, the panel is not asked; once
// it is released the call runs.
func TestPanelConfigJobWaitsForTheRepositoryLock(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	old := RepoLockPoll
	RepoLockPoll = 10 * time.Millisecond
	t.Cleanup(func() { RepoLockPoll = old })
	l, err := TakeRepoLock(context.Background(), f.e.Cfg.StateDir, "/other/example.test", true, nil)
	if err != nil {
		t.Fatal(err)
	}
	done := make(chan []Result, 1)
	go func() { done <- f.e.BackupJob(context.Background()) }()
	time.Sleep(500 * time.Millisecond)
	if c := f.read("calls"); c != "" {
		t.Errorf("the panel was asked while the repository was locked: %q", c)
	}
	select {
	case rs := <-done:
		l.Release()
		t.Fatalf("the phase ended while the repository was locked: %+v", rs)
	default:
	}
	l.Release()
	rs := <-done
	if len(rs) != 1 || !rs[0].OK || len(f.calls()) != 1 {
		t.Fatalf("%v %+v", f.calls(), rs)
	}
}

// A child the command leaves running when it exits 0 is ended with the
// call: nothing it started outlives it.
func TestPanelConfigJobEndsWhatTheCommandLeft(t *testing.T) {
	f := pcSetup(t, "", "panel-config")
	pid := filepath.Join(f.dir, "pid")
	f.e.Inv.Server.SubscriptionConfigCommand[0] = testutil.FakeCommand(t, "plesk", standInArgs+
		`sleep 600 >/dev/null 2>&1 & echo $! > "`+pid+`"
`+writeCfg+`; exit 0`)
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	n, err := strconv.Atoi(strings.TrimSpace(readFile(pid)))
	if err != nil {
		t.Fatal(err)
	}
	if !waitGone(n) {
		syscall.Kill(n, syscall.SIGKILL)
		t.Errorf("the command's child %d outlived the call", n)
	}
}

// A subscription whose name starts with - is refused: the panel's
// command would read it as an option.
func TestPanelConfigJobRefusesADashName(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	f.e.Inv.Subscriptions[0].Name = "-x.example.test"
	f.e.Inv.Subscriptions[0].Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	f.e.Inv.Subscriptions = f.e.Inv.Subscriptions[:1]
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, `subscription name "-x.example.test" starts with -; refused`) {
		t.Fatalf("%+v", rs)
	}
	if f.read("calls") != "" || strings.Contains(f.log(), "--stdin ") {
		t.Errorf("ran: %q\n%s", f.read("calls"), f.log())
	}
}

// What the command leaves in place of its file must be a regular file
// that is not empty, reached without following a link; otherwise the
// part fails and nothing is backed up.
func TestPanelConfigJobRefusesWhatIsNotAFile(t *testing.T) {
	target := filepath.Join(t.TempDir(), "elsewhere.tar")
	if err := os.WriteFile(target, []byte("not the subscription's"), 0o600); err != nil {
		t.Fatal(err)
	}
	for name, c := range map[string]struct{ body, want string }{
		"link":  {`ln -s "` + target + `" "$out"`, "wrote no "},
		"empty": {`: > "$out"`, " is empty"},
		"dir":   {`mkdir "$out"`, " is not a regular file"},
	} {
		t.Run(name, func(t *testing.T) {
			f := pcSetup(t, c.body, "panel-config")
			rs := f.e.BackupJob(context.Background())
			if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, c.want) {
				t.Fatalf("%+v", rs)
			}
			if strings.Contains(f.log(), "--stdin ") {
				t.Errorf("backed up:\n%s", f.log())
			}
		})
	}
}

// The command's output is kept as a tail with the key replaced as it
// arrives: a key that straddles the start of the tail leaves no part of
// itself in the error.
func TestPanelConfigJobKeyAtTheTailsStart(t *testing.T) {
	f := pcSetup(t, `printf '%s' "$PLESK_BACKUP_PASSWORD" >&2; head -c `+strconv.Itoa(maxCommandStderr-8)+` /dev/zero | tr '\0' x >&2; exit 1`, "panel-config")
	rs := f.e.BackupJob(context.Background())
	key := strings.TrimSpace(readFile(filepath.Join(f.e.Cfg.KeysDir, "example.test.key")))
	if len(rs) != 1 || rs[0].OK || len(key) < 12 {
		t.Fatalf("%+v", rs)
	}
	if e := rs[0].Error; strings.Contains(e, key[len(key)-8:]) {
		t.Errorf("the error holds the end of the key: %q...", e[:min(len(e), 120)])
	}
}

// (p) A re-created subscription: the repository is recorded as id 17's
// and the inventory gives 18: the part fails with the owner check's
// message and the panel is never asked.
func TestPanelConfigJobRecreated(t *testing.T) {
	f := pcSetup(t, writeCfg, "panel-config")
	if _, _, err := keys.Ensure(f.e.Cfg.KeysDir, "example.test"); err != nil {
		t.Fatal(err)
	}
	if err := keys.RecordOwner(f.e.Cfg.KeysDir, "example.test", "17"); err != nil {
		t.Fatal(err)
	}
	f.e.Inv.Subscriptions[0].ID = "18"
	want := keys.CheckOwner(f.e.Cfg.KeysDir, "example.test", "18")
	rs := f.e.BackupJob(context.Background())
	if want == nil || len(rs) != 1 || rs[0].OK || rs[0].Error != want.Error() {
		t.Fatalf("%v\n%+v", want, rs)
	}
	if _, err := os.Lstat(filepath.Join(f.dir, "calls")); !os.IsNotExist(err) {
		t.Errorf("the stand-in ran: %v", err)
	}
	if f.log() != "" {
		t.Errorf("restic ran:\n%s", f.log())
	}
}

// (q) state-jobs.json after a run: the result under j1, example.test,
// panel-config, backup, with "good"; jobs-copied.json has j1 and
// example.test; the report counts the part.
func TestPanelConfigJobState(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "panel-config")
	f.e.Progress = func(rs []Result) {
		if err := f.e.Record(rs); err != nil {
			t.Error(err)
		}
	}
	rs := f.e.BackupJob(context.Background())
	if len(rs) != 2 || !rs[1].OK {
		t.Fatalf("%+v", rs)
	}
	js, err := ReadJobState(f.e.Cfg.StateDir)
	if err != nil {
		t.Fatal(err)
	}
	acts := js["j1"]["example.test"][PanelConfigTag]
	if b := acts["backup"]; !b.OK || b.Snapshot != rs[1].Snapshot || b.Unit != PanelConfigTag || b.Job != "j1" {
		t.Errorf("backup %+v", b)
	}
	if g, ok := acts[GoodAction]; !ok || g.Snapshot != rs[1].Snapshot {
		t.Errorf("good %+v", acts)
	}
	copies, err := ReadJobCopies(f.e.Cfg.StateDir)
	if _, ok := copies["j1"]["example.test"]; err != nil || !ok {
		t.Errorf("jobs-copied.json %v %v", copies, err)
	}
	rep := BuildJobReport(f.e.Cfg.Jobs, js, nil, &f.e.Inv, f.e.Now(), JobSchedule{Loc: time.UTC, Now: f.e.Now()})
	b, _ := json.Marshal(rep[0].Parts)
	if !strings.Contains(string(b), `"part":"panel-config"`) {
		t.Errorf("report parts %s", b)
	}
	var units []string
	for _, row := range rep[0].Rows {
		units = append(units, row.Unit)
	}
	if strings.Join(units, ",") != "files,panel-config" {
		t.Errorf("report rows %v", units)
	}
}

// A job without panel-config never runs the phase, and the 0.3.0 run
// never does.
func TestPanelConfigJobOnlyWhenTaken(t *testing.T) {
	f := pcSetup(t, writeCfg, "files", "db")
	if rs := f.e.BackupJob(context.Background()); len(panelResults(rs)) != 0 || f.read("calls") != "" {
		t.Fatalf("%+v", rs)
	}
	f.e.Job = nil
	f.e.Inv.Server.Features = nil
	if rs := f.e.BackupAll(context.Background(), ""); len(panelResults(rs)) != 0 || f.read("calls") != "" {
		t.Fatalf("%+v", rs)
	}
}
