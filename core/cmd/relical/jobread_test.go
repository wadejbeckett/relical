package main

import (
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/restic"

	// The zone of the next-run golden comes from the Go zone database,
	// so it does not depend on the machine's.
	_ "time/tzdata"
)

// jobReadConfig is jobConfig on a server without 0.3.0 settings: no
// subscription has a 0.3.0 feature, so the only copies and results are
// the job's.
func jobReadConfig(t *testing.T) (cfgPath, stateDir string) {
	t.Helper()
	cfgPath, stateDir = jobConfig(t)
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	for _, s := range cfg["subscriptions"].([]any) {
		s.(map[string]any)["features"] = []string{}
	}
	b, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	return cfgPath, stateDir
}

// status --job and the jobs of report after a run of j1 are the
// contract's documents (cli/status-job.json, report-jobs.json).
func TestGoldenJobStatusAndReport(t *testing.T) {
	cfg, _ := jobReadConfig(t)
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1"); code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	code, out := runCLI("-config", cfg, "status", "--job", "j1")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	golden(t, "cli/status-job.json", out)
	code, out = runCLI("-config", cfg, "report")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	golden(t, "report-jobs.json", out)
	var rep job.Report
	if err := json.Unmarshal([]byte(out), &rep); err != nil || len(rep.Jobs) != 1 || !rep.Jobs[0].OK || len(rep.Jobs[0].Rows) != 2 || len(rep.Rows) != 0 {
		t.Errorf("%v %s", err, out)
	}
	// j1 is on and has no Runs: no next run.
	if j := rep.Jobs[0]; !j.Enabled || j.NextRun != nil || j.NextRunLocal != nil {
		t.Errorf("on without Runs: %s", out)
	}
	// status without --job is state.json: the job's run wrote none.
	if code, out := runCLI("-config", cfg, "status"); code != 0 || strings.TrimSpace(out) != "{}" {
		t.Errorf("status: %d %s", code, out)
	}
}

// A configuration without jobs reports no jobs key at all, so report
// prints what 0.3.0 printed; status --job is refused.
func TestReadingByJobWithoutJobs(t *testing.T) {
	cfg := cliSetup(t)
	code, out := runCLI("-config", cfg, "report")
	if code != 0 || strings.Contains(out, `"jobs"`) {
		t.Errorf("report: %d %s", code, out)
	}
	for _, args := range [][]string{
		{"status", "--job", "j1"},
		{"snapshots", "--subscription", "example.test", "--job", "j1"},
		{"ls", "--subscription", "example.test", "--snapshot", "0123abcd", "--job", "j1"},
		{"restore", "--subscription", "example.test", "--unit", "files", "--job", "j1"},
	} {
		code, out := runCLI(append([]string{"-config", cfg}, args...)...)
		if code != 1 || !strings.Contains(out, args[0]+" --job: the configuration has no jobs") {
			t.Errorf("%q: %d %s", args, code, out)
		}
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
}

// status --job of a job that has not run prints an empty object; of a job
// not in the configuration, an error; with a value that is not a job id,
// a usage error on every command that takes --job.
func TestStatusJobRefusals(t *testing.T) {
	cfg, _ := jobReadConfig(t)
	if code, out := runCLI("-config", cfg, "status", "--job", "j1"); code != 0 || strings.TrimSpace(out) != "{}" {
		t.Errorf("not run: %d %s", code, out)
	}
	if code, out := runCLI("-config", cfg, "status", "--job", "j9"); code != 1 || !strings.Contains(out, "job j9 is not in the configuration") {
		t.Errorf("unknown: %d %s", code, out)
	}
	for _, args := range [][]string{
		{"status", "--job", "J1"},
		{"snapshots", "--subscription", "example.test", "--job", "x1"},
		{"ls", "--subscription", "example.test", "--snapshot", "0123abcd", "--job", "j"},
		{"restore", "--subscription", "example.test", "--unit", "files", "--job", ""},
	} {
		code, _, errs := runCLIErr(append([]string{"-config", cfg}, args...)...)
		if code != 2 || !strings.Contains(errs, "is not a job id") {
			t.Errorf("%q: exit %d: %s", args, code, errs)
		}
	}
}

// snapshots --job j1 asks restic for the unit and j1's tag together at
// j1's destination and prints only j1's copies; without --job it prints
// every copy but a job's, from the subscription's own destination.
func TestSnapshotsByJob(t *testing.T) {
	cfg, _ := jobReadConfig(t)
	os.WriteFile(os.Getenv("FAKE_SNAPSHOTS_OUT"), []byte(`[`+
		`{"id":"1111111111111111111111111111111111111111111111111111111111111111","time":"2026-10-20T02:00:00Z","hostname":"h","tags":["files"]},`+
		`{"id":"2222222222222222222222222222222222222222222222222222222222222222","time":"2026-10-21T02:00:00Z","hostname":"h","tags":["files","job:j1","relical-job"]},`+
		`{"id":"3333333333333333333333333333333333333333333333333333333333333333","time":"2026-10-22T02:00:00Z","hostname":"h","tags":["files","job:j2","relical-job"]}]`), 0o600)
	writeTestKey(t, cfg, "example.test")
	for _, c := range []struct {
		args       []string
		want, tag  string
		repository string
	}{
		{[]string{"--job", "j1", "--unit", "files"}, "2", "--tag files,job:j1", "/jobrepo/example.test"},
		{[]string{"--job", "j1"}, "2", "--tag job:j1", "/jobrepo/example.test"},
		{[]string{"--unit", "files"}, "1", "--tag files", "/repo/example.test"},
	} {
		os.Remove(os.Getenv("FAKE_LOG"))
		os.Remove(os.Getenv("FAKE_LOG") + ".env")
		code, out := runCLI(append([]string{"-config", cfg, "snapshots", "--subscription", "example.test"}, c.args...)...)
		var snaps []restic.Snapshot
		if code != 0 || json.Unmarshal([]byte(out), &snaps) != nil {
			t.Fatalf("%q: %d %s", c.args, code, out)
		}
		var got []string
		for _, s := range snaps {
			got = append(got, s.ID[:1])
		}
		if strings.Join(got, ",") != c.want {
			t.Errorf("%q: %v", c.args, got)
		}
		if !strings.Contains(fakeLog(), "snapshots --json "+c.tag+"\n") {
			t.Errorf("%q: restic args:\n%s", c.args, fakeLog())
		}
		env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
		if !strings.Contains(string(env), "RESTIC_REPOSITORY="+c.repository+"\n") {
			t.Errorf("%q: repository:\n%s", c.args, env)
		}
	}
}

// writeTestKey gives sub a repository key in the keys directory of the
// configuration at cfgPath.
func writeTestKey(t *testing.T, cfgPath, sub string) {
	t.Helper()
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg struct {
		KeysDir string `json:"keys_dir"`
	}
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfg.KeysDir+"/"+sub+".key", []byte("k\n"), 0o600); err != nil {
		t.Fatal(err)
	}
}

// report of the jobs of config-jobs-runs.json (j1 every hour at minute
// 15, on; j2 weekly, off; j3 daily at 01:00 with Keep everything, on) at
// 10:20 UTC on 12 November 2026, in a zone an hour ahead of UTC, is the
// contract's report-jobs-runs.json: j1 served at 10:15 runs next at
// 11:15; j3, served for yesterday's 01:00 and due for today's, shows
// today's 01:00 until backup --due starts it; j2 is off and has none.
// Nothing has run, so nothing reads restic.
func TestGoldenReportJobsRuns(t *testing.T) {
	b, err := os.ReadFile(filepath.Join(cliFixtureDir, "config-jobs-runs.json"))
	if err != nil {
		t.Fatal(err)
	}
	var fixture struct {
		Jobs []map[string]any `json:"jobs"`
	}
	if err := json.Unmarshal(b, &fixture); err != nil || len(fixture.Jobs) != 3 {
		t.Fatalf("%v %d", err, len(fixture.Jobs))
	}
	for _, j := range fixture.Jobs {
		j["destination"] = "jd"
	}
	cfg, state := dueConfig(t, fixture.Jobs...)
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	dueLocation = berlin
	t.Setenv(clock.TestNowVar, fmt.Sprint(day(10, 20).Unix()))
	writeDues(t, state, job.JobDues{"j1": {Since: day(10, 15)}, "j3": {Since: day(0, 0).AddDate(0, 0, -1)}})
	code, out := runCLI("-config", cfg, "report")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	golden(t, "report-jobs-runs.json", out)
	var rep job.Report
	if err := json.Unmarshal([]byte(out), &rep); err != nil || len(rep.Jobs) != 3 {
		t.Fatalf("%v %s", err, out)
	}
	var got []string
	for _, j := range rep.Jobs {
		got = append(got, fmt.Sprintf("%s %v %s %s %s", j.Job, j.Enabled, deref(j.NextRun), deref(j.NextRunLocal), j.Warning))
	}
	want := []string{
		"j1 true 2026-11-12T11:15:00Z 2026-11-12T12:15:00+01:00 never run",
		"j2 false - - never run",
		"j3 true 2026-11-12T00:00:00Z 2026-11-12T01:00:00+01:00 never run",
	}
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Errorf("got\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
	// A jobs-due.json that cannot be read is no error of the report:
	// the jobs that are on have no next run and their warning names it.
	if err := os.WriteFile(filepath.Join(state, job.JobDueFile), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	code, out = runCLI("-config", cfg, "report")
	rep = job.Report{}
	if err := json.Unmarshal([]byte(out), &rep); code != 0 || err != nil || len(rep.Jobs) != 3 {
		t.Fatalf("%d %v %s", code, err, out)
	}
	for _, j := range rep.Jobs {
		named := strings.Contains(j.Warning, "the next run cannot be worked out: "+job.JobDueFile)
		if j.NextRun != nil || j.NextRunLocal != nil || named != j.Enabled {
			t.Errorf("unreadable jobs-due.json: %s: %s", j.Job, out)
		}
	}
}

func deref(p *string) string {
	if p == nil {
		return "-"
	}
	return *p
}
