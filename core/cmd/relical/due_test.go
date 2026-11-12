package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// day is 12 November 2026 in UTC, the zone of these tests (dueLocation).
func day(h, m int) time.Time { return time.Date(2026, 11, 12, h, m, 0, 0, time.UTC) }

func hourlyRuns(minute int) map[string]any {
	return map[string]any{"every": "hours", "hours": 1, "minute": minute, "at": "", "weekday": "", "month_day": ""}
}

func dailyAt(at string) map[string]any {
	return map[string]any{"every": "daily", "hours": 0, "minute": 0, "at": at, "weekday": "", "month_day": ""}
}

// dueJob is a job of the config: Website files of every subscription
// that names it, to destination jd. runs nil is runs null.
func dueJob(id string, runs map[string]any, since time.Time, on bool) map[string]any {
	j := map[string]any{
		"id": id, "name": "Job " + id, "sources": []string{"files"}, "leave_out_logs": true,
		"covers": map[string]any{"kind": "server", "items": []string{}}, "destination": "jd",
		"keep": map[string]any{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0}, "enabled": on,
	}
	if runs != nil {
		j["runs"] = runs
		j["runs_since"] = since.UTC().Format(time.RFC3339)
	}
	return j
}

// dueConfig writes a config with the jobs, whose subscription
// example.test names every one of them, and fixes the zone of the Runs
// to UTC.
func dueConfig(t *testing.T, jobs ...map[string]any) (cfgPath, stateDir string) {
	t.Helper()
	saved := dueLocation
	dueLocation = time.UTC
	t.Cleanup(func() { dueLocation = saved })
	cfgPath = cliSetupWith(t, map[string]any{
		"subscriptions": []any{dueSub("example.test", "17", jobs)},
		"destinations": map[string]any{
			"d":  map[string]any{"repository": "/repo/{subscription}", "prune": "local"},
			"jd": map[string]any{"repository": "/jobrepo/{subscription}", "prune": "local"},
		},
		"jobs": jobs,
	})
	return cfgPath, filepath.Join(filepath.Dir(cfgPath), "state")
}

// dueSub is a subscription with website files that names the jobs.
func dueSub(name, id string, jobs []map[string]any) map[string]any {
	var names []any
	for _, j := range jobs {
		names = append(names, map[string]any{"id": j["id"], "retention": nil})
	}
	return map[string]any{
		"id": id, "name": name, "sys_user": "u" + id, "uid": 10017, "gid": 1004,
		"home": "/var/www/vhosts/" + name, "features": []string{}, "mail_domains": []string{},
		"files": []string{"/var/www/vhosts/" + name}, "jobs": names,
	}
}

// editConfig rewrites the config through edit.
func editConfig(t *testing.T, cfgPath string, edit func(map[string]any)) {
	t.Helper()
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	cfg := map[string]any{}
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	edit(cfg)
	if b, err = json.Marshal(cfg); err != nil {
		t.Fatal(err)
	}
	tmp := cfgPath + ".new"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Rename(tmp, cfgPath); err != nil {
		t.Fatal(err)
	}
}

// oneAtATime sets Jobs at once to 1 in the config, so the pass runs its
// due jobs one after another, in the order they fell due.
func oneAtATime(t *testing.T, cfgPath string) {
	t.Helper()
	editConfig(t, cfgPath, func(c map[string]any) { c["jobs_at_once"] = 1 })
}

// duePass runs backup --due at now on the test clock.
func duePass(t *testing.T, cfgPath string, now time.Time) (int, []job.Result, string) {
	t.Helper()
	t.Setenv(clock.TestNowVar, fmt.Sprint(now.Unix()))
	code, out, errs := runCLIErr("-config", cfgPath, "backup", "--due")
	var rs []job.Result
	if err := json.Unmarshal([]byte(out), &rs); err != nil {
		t.Fatalf("exit %d, not a list of results: %s%s", code, out, errs)
	}
	return code, rs, errs
}

var jobTagRE = regexp.MustCompile(`--tag job:(j[a-z0-9-]+)`)

// restic lists the restic calls of the fake log, each as "<command>
// <job>" for the job's backup and forget calls (by their job:<id> tag)
// and the subscription of a backup's path.
func resticCalls() []string {
	var out []string
	for _, l := range strings.Split(strings.TrimSpace(fakeLog()), "\n") {
		m := jobTagRE.FindStringSubmatch(l)
		if m == nil {
			continue
		}
		switch {
		case strings.Contains(l, " backup "):
			sub := l[strings.LastIndex(l, "/vhosts/")+len("/vhosts/"):]
			out = append(out, "backup "+m[1]+" "+sub)
		case strings.Contains(l, "forget "):
			out = append(out, "forget "+m[1])
		}
	}
	return out
}

func readDues(t *testing.T, state string) job.JobDues {
	t.Helper()
	d, err := job.ReadJobDues(state)
	if err != nil {
		t.Fatal(err)
	}
	return d
}

func writeDues(t *testing.T, state string, d job.JobDues) {
	t.Helper()
	os.MkdirAll(state, 0o711)
	b, _ := json.Marshal(d)
	if err := os.WriteFile(filepath.Join(state, job.JobDueFile), b, 0o600); err != nil {
		t.Fatal(err)
	}
}

// backup --due starts exactly the jobs that are on, have runs and are
// due, oldest slot first, then in the config's order, each as backup
// --job runs it (its backups, then its forget), and records each start
// in jobs-due.json; a missed run runs once. A second pass in the same
// hour starts nothing.
func TestBackupDueStartsTheDueJobsInOrder(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("j1", hourlyRuns(0), nov1, true),                          // due 10:00
		dueJob("j2", dailyAt("09:00"), nov1, true),                       // missed since 2 November; once, 09:00
		dueJob("j3", hourlyRuns(0), nov1, false),                         // off
		dueJob("j4", nil, nov1, true),                                    // runs null
		dueJob("j5", hourlyRuns(0), nov1, true),                          // ran for 10:00 already
		dueJob("j6", dailyAt("10:00"), nov1, true),                       // due 10:00, after j1 in the config
		dueJob("j7", dailyAt("10:30"), nov1.Add(-time.Hour*24*30), true), // last due yesterday, served
	)
	oneAtATime(t, cfg)
	started := day(10, 1)
	writeDues(t, state, job.JobDues{
		"j5": {Since: day(10, 0), Started: &started},
		"j7": {Since: day(10, 30).AddDate(0, 0, -1)},
		"j9": {Since: day(8, 0)}, // a job no longer in the config
	})
	code, rs, _ := duePass(t, cfg, day(10, 10))
	if code != 0 {
		t.Fatalf("exit %d: %+v", code, rs)
	}
	want := []string{
		"backup j2 example.test", "forget j2",
		"backup j1 example.test", "forget j1",
		"backup j6 example.test", "forget j6",
	}
	if got := resticCalls(); strings.Join(got, ", ") != strings.Join(want, ", ") {
		t.Fatalf("restic calls:\n%s\nwant\n%s\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"), fakeLog())
	}
	var order []string
	for _, r := range rs {
		if !r.OK || r.Subscription != "example.test" {
			t.Errorf("%+v", r)
		}
		order = append(order, r.Job+" "+r.Action)
	}
	if got := strings.Join(order, ", "); got != "j2 backup, j2 forget, j1 backup, j1 forget, j6 backup, j6 forget" {
		t.Errorf("results: %s", got)
	}
	d := readDues(t, state)
	for id, slot := range map[string]time.Time{"j1": day(10, 0), "j2": day(9, 0), "j6": day(10, 0)} {
		if e, ok := d[id]; !ok || !e.Since.Equal(slot) || e.Started == nil || time.Since(*e.Started) > time.Minute {
			t.Errorf("%s: %+v, want since %v and a start", id, e, slot)
		}
	}
	if e := d["j5"]; !e.Since.Equal(day(10, 0)) || e.Started == nil || !e.Started.Equal(started) {
		t.Errorf("j5 changed: %+v", e)
	}
	if e, ok := d["j9"]; !ok || !e.Since.Equal(day(8, 0)) {
		t.Errorf("the entry of a job no longer in the config was dropped: %+v", d)
	}
	for _, id := range []string{"j3", "j4"} {
		if _, ok := d[id]; ok {
			t.Errorf("%s has an entry: %+v", id, d[id])
		}
	}
	if len(d) != 6 {
		t.Errorf("%+v", d)
	}
	js, err := job.ReadJobState(state)
	if err != nil || !js["j1"]["example.test"]["files"]["backup"].OK || !js["j2"]["example.test"]["repository"]["forget"].OK {
		t.Errorf("state-jobs.json: %+v %v", js, err)
	}
	lg, _ := os.ReadFile(filepath.Join(state, job.LogName))
	for _, w := range []string{`"event":"start","command":"backup","args":["-config"`, `"--due"`, "job j2 started, due at 2026-11-12T09:00:00Z", `"event":"end","command":"backup","code":0`} {
		if !strings.Contains(string(lg), w) {
			t.Errorf("the run log has no %s:\n%s", w, lg)
		}
	}

	// The next pass in the same hour starts nothing and writes nothing.
	before := fakeLog()
	if code, rs, _ := duePass(t, cfg, day(10, 25)); code != 0 || len(rs) != 0 || fakeLog() != before {
		t.Errorf("second pass: %d %+v\n%s", code, rs, fakeLog())
	}
	if lg2, _ := os.ReadFile(filepath.Join(state, job.LogName)); string(lg2) != string(lg) {
		t.Errorf("the second pass wrote to the run log:\n%s", lg2)
	}
}

// A job counts from its runs_since without an entry; a Turn on and a
// Runs change (runs_since moved) never run a slot from before them.
func TestBackupDueCountsFromRunsSince(t *testing.T) {
	cfg, state := dueConfig(t,
		// Saved at 09:58, two minutes before its slot.
		dueJob("j1", hourlyRuns(0), day(9, 58), true),
		// Last ran at 08:00, then off until the Turn on at 10:05.
		dueJob("j2", hourlyRuns(0), day(10, 5), true),
		// Last ran at 09:00 hourly; changed at 10:30 to daily at 10:00.
		dueJob("j3", dailyAt("10:00"), day(10, 30), true),
	)
	oneAtATime(t, cfg)
	writeDues(t, state, job.JobDues{"j2": {Since: day(8, 0)}, "j3": {Since: day(9, 0)}})
	// Ten minutes after its slot the first pass starts j1 only.
	if code, _, _ := duePass(t, cfg, day(10, 40)); code != 0 {
		t.Fatal(code)
	}
	if got := strings.Join(resticCalls(), ", "); got != "backup j1 example.test, forget j1" {
		t.Fatalf("at 10:40: %s", got)
	}
	os.Remove(os.Getenv("FAKE_LOG"))
	if code, _, _ := duePass(t, cfg, day(11, 5)); code != 0 {
		t.Fatal(code)
	}
	if got := strings.Join(resticCalls(), ", "); got != "backup j1 example.test, forget j1, backup j2 example.test, forget j2" {
		t.Fatalf("at 11:05: %s", got)
	}
	if d := readDues(t, state); !d["j3"].Since.Equal(day(9, 0)) || d["j3"].Started != nil {
		t.Errorf("j3 was served: %+v", d["j3"])
	}
}

// A second pass while one holds locks/backup-due.lock does nothing and
// exits 0 with a note.
func TestBackupDueSecondPassDoesNothing(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	unlock, err := job.LockDue(state)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	code, rs, errs := duePass(t, cfg, day(10, 10))
	if code != 0 || len(rs) != 0 || !strings.Contains(errs, "another backup --due run holds locks/backup-due.lock") || fakeLog() != "" {
		t.Fatalf("%d %+v %s\n%s", code, rs, errs, fakeLog())
	}
	for _, f := range []string{job.JobDueFile, job.LogName, job.JobStateFile} {
		if _, err := os.Stat(filepath.Join(state, f)); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s written: %v", f, err)
		}
	}
}

// A due job whose own lock is held (a Run now still going) is not
// started, and that due time counts as served.
func TestBackupDueSkipsAJobThatIsRunning(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", hourlyRuns(0), day(0, 0), true))
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	unlock, err := job.JobLock(state, "j1")
	if err != nil {
		t.Fatal(err)
	}
	code, rs, _ := duePass(t, cfg, day(10, 10))
	unlock()
	if code != 0 || len(rs) != 3 || rs[0].Job != "j1" || !rs[0].OK || !strings.Contains(rs[0].Note, "job j1 is already running; its run due at 2026-11-12T10:00:00Z was skipped") {
		t.Fatalf("%d %+v", code, rs)
	}
	if got := strings.Join(resticCalls(), ", "); got != "backup j2 example.test, forget j2" {
		t.Fatalf("%s", got)
	}
	if e := readDues(t, state)["j1"]; !e.Since.Equal(day(10, 0)) || e.Started != nil {
		t.Errorf("j1: %+v", e)
	}
	// Served: the next pass in the hour does not start it.
	if code, rs, _ := duePass(t, cfg, day(10, 25)); code != 0 || len(rs) != 0 {
		t.Errorf("%d %+v", code, rs)
	}
	if got := strings.Join(resticCalls(), ", "); got != "backup j2 example.test, forget j2" {
		t.Errorf("%s", got)
	}
}

// A job's run does not take relical.lock: while another run holds it
// (the 0.3.0 nightly run), backup --due starts the job that is due all
// the same, moves its since, and records its results.
func TestBackupDueStartsAJobWhileTheRunLockIsHeld(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	os.MkdirAll(state, 0o711)
	unlock, err := job.Lock(state)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	code, rs, _ := duePass(t, cfg, day(10, 10))
	if code != 0 || len(rs) != 2 || !rs[0].OK || !rs[1].OK || strings.Join(resticCalls(), ", ") != "backup j1 example.test, forget j1" {
		t.Fatalf("%d %+v\n%s", code, rs, fakeLog())
	}
	if _, ok := readDues(t, state)["j1"]; !ok {
		t.Fatalf("since not moved: %+v", readDues(t, state))
	}
	if lg, _ := os.ReadFile(filepath.Join(state, job.LogName)); strings.Contains(string(lg), "holds the lock") {
		t.Errorf("the run log speaks of relical.lock:\n%s", lg)
	}
}

// listState lists every file and directory under dir with its size,
// mode and modification time.
func listState(t *testing.T, dir string) string {
	t.Helper()
	var b strings.Builder
	err := filepath.Walk(dir, func(p string, fi os.FileInfo, err error) error {
		if err != nil {
			return err
		}
		fmt.Fprintf(&b, "%s %d %s %d\n", p, fi.Size(), fi.Mode(), fi.ModTime().UnixNano())
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	return b.String()
}

// With nothing due (every job off, runs null or not yet due) a pass exits
// 0 and changes nothing in the state directory once
// locks/backup-due.lock exists: no run log line, no jobs-due.json.
func TestBackupDueWithNothingDueChangesNothing(t *testing.T) {
	cfg, state := dueConfig(t,
		dueJob("j1", hourlyRuns(0), day(0, 0), false),
		dueJob("j2", nil, day(0, 0), true),
		dueJob("j3", dailyAt("11:00"), day(10, 30), true),
	)
	writeDues(t, state, job.JobDues{"j9": {Since: day(8, 0)}})
	if code, rs, _ := duePass(t, cfg, day(10, 40)); code != 0 || len(rs) != 0 {
		t.Fatalf("%d %+v", code, rs)
	}
	if _, err := os.Stat(filepath.Join(state, "locks", "backup-due.lock")); err != nil {
		t.Fatal(err)
	}
	before := listState(t, state)
	time.Sleep(20 * time.Millisecond)
	if code, rs, _ := duePass(t, cfg, day(10, 55)); code != 0 || len(rs) != 0 {
		t.Fatalf("%d %+v", code, rs)
	}
	if after := listState(t, state); after != before {
		t.Errorf("the state directory changed:\n%s\nafter:\n%s", before, after)
	}
	for _, f := range []string{job.LogName, "state.lock"} {
		if _, err := os.Stat(filepath.Join(state, f)); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s written: %v", f, err)
		}
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
}

// Without jobs, backup --due exits 0 and writes nothing at all.
func TestBackupDueWithoutJobs(t *testing.T) {
	cfg := cliSetup(t)
	code, out := runCLI("-config", cfg, "backup", "--due")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Fatalf("%d %s", code, out)
	}
	if _, err := os.Stat(filepath.Join(filepath.Dir(cfg), "state")); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the state directory was made: %v", err)
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
}

// A failed job run makes the exit code 1 (and its start is served); an
// interrupted pass exits 4 and starts nothing more.
func TestBackupDueExitCodes(t *testing.T) {
	t.Run("failed", func(t *testing.T) {
		cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
		t.Setenv("FAKE_BACKUP_EXIT", "1")
		code, rs, _ := duePass(t, cfg, day(10, 10))
		if code != 1 || len(rs) == 0 || rs[0].OK {
			t.Fatalf("%d %+v", code, rs)
		}
		if e := readDues(t, state)["j1"]; !e.Since.Equal(day(10, 0)) || e.Started == nil {
			t.Errorf("%+v", e)
		}
	})
	t.Run("interrupted", func(t *testing.T) {
		cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true), dueJob("j2", hourlyRuns(0), day(0, 0), true))
		oneAtATime(t, cfg)
		t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 10).Unix()))
		t.Setenv("FAKE_HANG", "1")
		ctx, cancel := context.WithCancel(context.Background())
		// Interrupt only once j1's backup has reached restic, so the pass
		// has started (and opened its run log) however loaded the machine.
		go func() {
			defer cancel()
			for i := 0; i < 600 && !strings.Contains(fakeLog(), "job:j1"); i++ {
				time.Sleep(50 * time.Millisecond)
			}
		}()
		var out, errb bytes.Buffer
		if code := run(ctx, []string{"-config", cfg, "backup", "--due"}, &out, &errb); code != exitInterrupted {
			t.Fatalf("exit %d %s %s", code, out.String(), errb.String())
		}
		if strings.Contains(fakeLog(), "forget") || strings.Contains(fakeLog(), "job:j2") {
			t.Errorf("went on after the interruption:\n%s", fakeLog())
		}
		if _, ok := readDues(t, state)["j2"]; ok {
			t.Errorf("j2 was started")
		}
		if lg, _ := os.ReadFile(filepath.Join(state, job.LogName)); !strings.Contains(string(lg), fmt.Sprintf(`"code":%d`, exitInterrupted)) {
			t.Errorf("the run log does not end with exit %d:\n%s", exitInterrupted, lg)
		}
	})
}

// A config.json that can no longer be read before a start gives that job
// a failed result with the error and ends the pass: the job is not
// started and its entry in jobs-due.json does not move.
func TestBackupDueEndsThePassWhenTheConfigCannotBeRead(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	cfg, state := dueConfig(t,
		dueJob("j1", dailyAt("09:00"), nov1, true),
		dueJob("j2", hourlyRuns(0), nov1, true),
		dueJob("j3", hourlyRuns(0), nov1, true),
	)
	oneAtATime(t, cfg)
	writeDues(t, state, job.JobDues{"j2": {Since: day(9, 0)}})
	held, release := gateRestic(t, cfg)
	type outcome struct {
		code int
		rs   []job.Result
		out  string
	}
	done := make(chan outcome, 1)
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 10).Unix()))
	go func() {
		code, out, errs := runCLIErr("-config", cfg, "backup", "--due")
		var rs []job.Result
		json.Unmarshal([]byte(out), &rs)
		done <- outcome{code, rs, out + errs}
	}()
	select {
	case <-held:
	case <-time.After(30 * time.Second):
		release()
		t.Fatalf("the first job never reached restic:\n%s", fakeLog())
	}
	if err := os.WriteFile(cfg, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	_, loadErr := config.Load(cfg)
	if loadErr == nil {
		t.Fatal("the broken config loads")
	}
	release()
	o := <-done
	if o.code != 1 {
		t.Fatalf("exit %d: %s", o.code, o.out)
	}
	var j2 []job.Result
	for _, r := range o.rs {
		if r.Job == "j2" {
			j2 = append(j2, r)
		}
		if r.Job == "j3" {
			t.Errorf("the pass went on to j3: %+v", r)
		}
	}
	if len(j2) != 1 || j2[0].OK || j2[0].Error != loadErr.Error() || j2[0].Subscription != "" {
		t.Fatalf("j2's results %+v, want one failure with %q", j2, loadErr)
	}
	if got := strings.Join(resticCalls(), ", "); got != "backup j1 example.test, forget j1" {
		t.Errorf("restic calls: %s", got)
	}
	d := readDues(t, state)
	if e := d["j2"]; !e.Since.Equal(day(9, 0)) || e.Started != nil {
		t.Errorf("j2's entry moved: %+v", e)
	}
	if _, ok := d["j3"]; ok {
		t.Errorf("j3 has an entry: %+v", d["j3"])
	}
	lg, _ := os.ReadFile(filepath.Join(state, job.LogName))
	for _, w := range []string{"job j2: " + loadErr.Error(), `"event":"end","command":"backup","code":1`} {
		if !strings.Contains(string(lg), w) {
			t.Errorf("the run log has no %s:\n%s", w, lg)
		}
	}
}

// A jobs-due.json that cannot be read stops the pass before any start:
// exit 1 with an error object naming the file, written to the run log,
// and the file left as it was.
func TestBackupDueRefusesAnUnreadableJobsDue(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	os.MkdirAll(state, 0o711)
	dues := filepath.Join(state, job.JobDueFile)
	if err := os.WriteFile(dues, []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	before := listState(t, dues)
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 10).Unix()))
	code, out, errs := runCLIErr("-config", cfg, "backup", "--due")
	var obj map[string]string
	if err := json.Unmarshal([]byte(out), &obj); code != 1 || err != nil || !strings.HasPrefix(obj["error"], job.JobDueFile+": ") {
		t.Fatalf("exit %d, want 1 and an error naming %s: %s%s", code, job.JobDueFile, out, errs)
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
	if b, _ := os.ReadFile(dues); string(b) != "{" || listState(t, dues) != before {
		t.Errorf("%s changed: %q", job.JobDueFile, b)
	}
	lg, _ := os.ReadFile(filepath.Join(state, job.LogName))
	for _, w := range []string{obj["error"], `"event":"end","command":"backup","code":1`} {
		if !strings.Contains(string(lg), w) {
			t.Errorf("the run log has no %s:\n%s", w, lg)
		}
	}
}

// backup --due takes no other flag.
func TestBackupDueRefusals(t *testing.T) {
	cfg, _ := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	for _, args := range [][]string{
		{"--due", "--subscription", "example.test"},
		{"--due", "--all"},
		{"--due", "--unit", "files"},
		{"--due", "--job", "j1"},
		{"--due", "--no-forget"},
		{"--all", "--due", "--no-forget"},
	} {
		code, out, errs := runCLIErr(append([]string{"-config", cfg, "backup"}, args...)...)
		if code != 2 || out != "" || !strings.Contains(errs, "backup --due does not take --") {
			t.Errorf("%q: exit %d %s%s", args, code, out, errs)
		}
	}
	for _, cmd := range []string{"forget", "check"} {
		if code, _, _ := runCLIErr("-config", cfg, cmd, "--due"); code != 2 {
			t.Errorf("%s --due: exit %d", cmd, code)
		}
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
}

// jobs-due.json is written under state.lock: while another process holds
// it beyond the wait, the job is not started.
func TestBackupDueRecordsUnderTheStateLock(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	saved := job.StateLockWait
	job.StateLockWait = 100 * time.Millisecond
	t.Cleanup(func() { job.StateLockWait = saved })
	os.MkdirAll(state, 0o711)
	unlock, err := job.LockState(state, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	code, rs, _ := duePass(t, cfg, day(10, 10))
	unlock()
	if code != 1 || len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "state.lock") || fakeLog() != "" {
		t.Fatalf("%d %+v\n%s", code, rs, fakeLog())
	}
	if _, err := os.Stat(filepath.Join(state, job.JobDueFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("written without the lock: %v", err)
	}
}

// gateRestic puts a wrapper in front of the config's restic that holds
// the first backup call until the test releases it. It returns a channel
// closed once the call is held, and the release.
func gateRestic(t *testing.T, cfgPath string) (held <-chan struct{}, release func()) {
	t.Helper()
	dir := t.TempDir()
	var real string
	editConfig(t, cfgPath, func(c map[string]any) {
		real = c["restic_bin"].(string)
		c["restic_bin"] = filepath.Join(dir, "restic")
	})
	os.WriteFile(filepath.Join(dir, "armed"), nil, 0o600)
	script := fmt.Sprintf(`#!/bin/sh
case " $* " in
  *" backup "*)
    if [ -e %[1]s/armed ]; then
      rm %[1]s/armed
      : > %[1]s/held
      while [ ! -e %[1]s/release ]; do sleep 0.05; done
    fi ;;
esac
exec %[2]s "$@"
`, dir, real)
	if err := os.WriteFile(filepath.Join(dir, "restic"), []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	ch := make(chan struct{})
	go func() {
		for i := 0; i < 600; i++ {
			if _, err := os.Stat(filepath.Join(dir, "held")); err == nil {
				close(ch)
				return
			}
			time.Sleep(50 * time.Millisecond)
		}
	}()
	return ch, func() { os.WriteFile(filepath.Join(dir, "release"), nil, 0o600) }
}

// The config is read again before each start, and the inventory loaded
// for each job: while the first due job runs, the second is turned off,
// removed or moved to a later slot (not started), or given a new
// subscription (started, and backs that one up too).
func TestBackupDueRereadsTheConfigBeforeEachStart(t *testing.T) {
	nov1 := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	for _, tc := range []struct {
		name string
		edit func(c map[string]any)
		want string
	}{
		{"off", func(c map[string]any) { c["jobs"].([]any)[1].(map[string]any)["enabled"] = false }, ""},
		{"removed", func(c map[string]any) {
			c["jobs"] = c["jobs"].([]any)[:1]
			sub := c["subscriptions"].([]any)[0].(map[string]any)
			sub["jobs"] = sub["jobs"].([]any)[:1]
		}, ""},
		{"moved to a later slot", func(c map[string]any) {
			j := c["jobs"].([]any)[1].(map[string]any)
			j["runs"] = dailyAt("11:00")
			j["runs_since"] = day(10, 11).Format(time.RFC3339)
		}, ""},
		{"a new subscription", func(c map[string]any) {
			c["subscriptions"] = append(c["subscriptions"].([]any),
				dueSub("new.example.test", "19", []map[string]any{{"id": "j2"}}))
		}, ", backup j2 example.test, backup j2 new.example.test, forget j2, forget j2"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			cfg, state := dueConfig(t, dueJob("j1", dailyAt("09:00"), nov1, true), dueJob("j2", hourlyRuns(0), nov1, true))
			oneAtATime(t, cfg)
			held, release := gateRestic(t, cfg)
			type outcome struct {
				code int
				rs   []job.Result
			}
			done := make(chan outcome, 1)
			t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 10).Unix()))
			go func() {
				code, out, _ := runCLIErr("-config", cfg, "backup", "--due")
				var rs []job.Result
				json.Unmarshal([]byte(out), &rs)
				done <- outcome{code, rs}
			}()
			select {
			case <-held:
			case <-time.After(30 * time.Second):
				release()
				t.Fatalf("the first job never reached restic:\n%s", fakeLog())
			}
			if _, err := job.JobLock(state, "j1"); !errors.Is(err, job.ErrJobRunning) {
				t.Errorf("j1 runs without its job lock: %v", err)
			}
			editConfig(t, cfg, tc.edit)
			release()
			o := <-done
			if o.code != 0 {
				t.Fatalf("exit %d %+v", o.code, o.rs)
			}
			if got, want := strings.Join(resticCalls(), ", "), "backup j1 example.test, forget j1"+tc.want; got != want {
				t.Errorf("restic calls %s, want %s", got, want)
			}
			if _, ok := readDues(t, state)["j2"]; ok != (tc.want != "") {
				t.Errorf("j2's entry: %+v", readDues(t, state))
			}
		})
	}
}

// An inventory that cannot be loaded fails the job's start and leaves it
// due: its since does not move, and the next pass starts it.
func TestBackupDueLeavesAJobDueWhenTheInventoryFails(t *testing.T) {
	cfg, state := dueConfig(t, dueJob("j1", hourlyRuns(0), day(0, 0), true))
	var subs any
	editConfig(t, cfg, func(c map[string]any) {
		subs = c["subscriptions"]
		delete(c, "subscriptions")
		c["inventory_command"] = []string{testutil.FakeInventoryFailing(t)}
	})
	code, rs, _ := duePass(t, cfg, day(10, 10))
	if code != 1 || len(rs) != 1 || rs[0].OK || rs[0].Job != "j1" || !strings.Contains(rs[0].Error, "panel database unreachable") || fakeLog() != "" {
		t.Fatalf("%d %+v\n%s", code, rs, fakeLog())
	}
	if _, ok := readDues(t, state)["j1"]; ok {
		t.Fatalf("since moved: %+v", readDues(t, state))
	}
	editConfig(t, cfg, func(c map[string]any) {
		delete(c, "inventory_command")
		c["subscriptions"] = subs
	})
	if code, _, _ := duePass(t, cfg, day(10, 25)); code != 0 || strings.Join(resticCalls(), ", ") != "backup j1 example.test, forget j1" {
		t.Errorf("not run once the inventory loaded: %d %s", code, fakeLog())
	}
}
