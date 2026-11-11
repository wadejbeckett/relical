package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// jobConfig writes a config with one job, j1 (Website files and
// Databases, at destination "jd"), and two subscriptions: example.test,
// whose jobs name j1 and whose 0.3.0 features are mail only, and
// other.example.test, which no job covers.
func jobConfig(t *testing.T) (cfgPath, stateDir string) {
	t.Helper()
	root := t.TempDir()
	cnf := filepath.Join(root, "mysql.cnf")
	os.WriteFile(cnf, []byte("[client]\n"), 0o600)
	first := map[string]any{}
	for k, v := range testSub {
		first[k] = v
	}
	first["databases"] = []any{map[string]any{"type": "mysql", "name": "example_wp"}}
	first["jobs"] = []any{map[string]any{"id": "j1", "retention": nil}}
	other := map[string]any{
		"id": "18", "name": "other.example.test", "sys_user": "otheruser", "uid": 10002, "gid": 1004,
		"home": "/var/www/vhosts/other.example.test", "features": []string{"files"}, "mail_domains": []string{},
		"files": []string{"/var/www/vhosts/other.example.test"},
	}
	cfgPath = cliSetupWith(t, map[string]any{
		"subscriptions": []any{first, other}, "mysql": map[string]any{"defaults_file": cnf}, "mysqldump_bin": testutil.FakeMysqldump(t),
		"destinations": map[string]any{
			"d":  map[string]any{"repository": "/repo/{subscription}", "prune": "local"},
			"jd": map[string]any{"repository": "/jobrepo/{subscription}", "prune": "local"},
		},
		"jobs": []any{map[string]any{
			"id": "j1", "name": "Website backup", "sources": []string{"files", "db"}, "leave_out_logs": true,
			"covers": map[string]any{"kind": "server", "items": []string{}}, "destination": "jd",
			"keep": map[string]any{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0}, "enabled": true,
		}},
	})
	return cfgPath, filepath.Join(filepath.Dir(cfgPath), "state")
}

func fakeLog() string {
	b, _ := os.ReadFile(os.Getenv("FAKE_LOG"))
	return string(b)
}

// backup --job j1 backs up the job's sources of the subscriptions it
// covers, at its destination, tagged files (or db), job:j1 and
// relical-job, and records the results in state-jobs.json, not
// state.json.
func TestBackupJob(t *testing.T) {
	cfg, state := jobConfig(t)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 2 {
		t.Fatalf("%d %s", code, out)
	}
	for _, r := range rs {
		if !r.OK || r.Job != "j1" || r.Subscription != "example.test" || r.Snapshot == "" {
			t.Errorf("%+v", r)
		}
	}
	if rs[0].Unit != "files" || rs[1].Unit != "db" || rs[1].Database != "example_wp" {
		t.Errorf("%s", out)
	}
	log := fakeLog()
	for _, want := range []string{
		" --tag files --tag job:j1 --tag relical-job ",
		" --tag db --tag db:example_wp --tag job:j1 --tag relical-job ",
	} {
		if !strings.Contains(log, want) {
			t.Errorf("no backup with%s:\n%s", want, log)
		}
	}
	if strings.Contains(log, "--tag mail") || strings.Contains(log, "other.example.test") || strings.Contains(log, "forget") {
		t.Errorf("ran more than the job's backups:\n%s", log)
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if !strings.Contains(string(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") || strings.Contains(string(env), "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not at the job's destination:\n%s", env)
	}
	if _, err := os.Stat(filepath.Join(state, "state.json")); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("state.json written by a job run: %v", err)
	}
	js, err := job.ReadJobState(state)
	if err != nil || !js["j1"]["example.test"]["files"]["backup"].OK || !js["j1"]["example.test"]["db:example_wp"]["backup"].OK {
		t.Errorf("state-jobs.json: %+v %v", js, err)
	}
}

func TestBackupJobRefusals(t *testing.T) {
	plain := cliSetup(t)
	if code, out := runCLI("-config", plain, "backup", "--job", "j1"); code != 1 || !strings.Contains(out, "the configuration has no jobs") {
		t.Errorf("no jobs: %d %s", code, out)
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
	cfg, _ := jobConfig(t)
	if code, out := runCLI("-config", cfg, "backup", "--job", "j9"); code != 1 || !strings.Contains(out, "job j9 is not in the configuration") {
		t.Errorf("unknown job: %d %s", code, out)
	}
	for _, args := range [][]string{
		{"backup", "--job", "j1", "--all"},
		{"backup", "--job", "j1", "--subscription", "example.test"},
		{"backup", "--job", "j1", "--unit", "files"},
		{"backup", "--job", "j1", "--no-forget"},
		{"backup", "--job", "J1"},
		{"backup", "--job", "x1"},
		{"backup", "--job", ""},
		{"forget", "--job", "j1"},
	} {
		if code, _, _ := runCLIErr(append([]string{"-config", cfg}, args...)...); code != 2 {
			t.Errorf("%q: exit %d, want 2", args, code)
		}
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
}

// A job run takes relical.lock, so it never overlaps a 0.3.0 run (the
// nightly forget --prune among them).
func TestBackupJobTakesTheRunLock(t *testing.T) {
	cfg, state := jobConfig(t)
	os.MkdirAll(state, 0o711)
	unlock, err := job.Lock(state)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	if code != 1 || !strings.Contains(out, "another relical run holds the lock") || fakeLog() != "" {
		t.Fatalf("%d %s\n%s", code, out, fakeLog())
	}
}

// A second start of a running job is skipped with a note: nothing runs,
// nothing is recorded, and it exits 0. A running job holds relical.lock
// as well as its own lock, so the second start must look at the job lock
// first: taking relical.lock first would fail it with "another relical
// run holds the lock" instead. The job lock alone (a job that has not yet
// reached relical.lock) is skipped the same way.
func TestBackupJobSecondStartIsSkipped(t *testing.T) {
	for _, both := range []bool{true, false} {
		t.Run(fmt.Sprintf("relical.lock held %v", both), func(t *testing.T) { secondStartIsSkipped(t, both) })
	}
}

func secondStartIsSkipped(t *testing.T, both bool) {
	cfg, state := jobConfig(t)
	os.MkdirAll(filepath.Join(state, "locks"), 0o700)
	unlock, err := job.JobLock(state, "j1")
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	if both {
		u, err := job.Lock(state)
		if err != nil {
			t.Fatal(err)
		}
		defer u()
	}
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 || !rs[0].OK || rs[0].Job != "j1" ||
		!strings.Contains(rs[0].Note, "job j1 is already running") || fakeLog() != "" {
		t.Fatalf("%d %s\n%s", code, out, fakeLog())
	}
	if _, err := os.Stat(filepath.Join(state, job.JobStateFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("the skipped start was recorded: %v", err)
	}
	b, _ := os.ReadFile(filepath.Join(state, "relical.log"))
	if !strings.Contains(string(b), "job j1 is already running") {
		t.Errorf("the run log does not say why:\n%s", b)
	}
}

// The nightly backup --all of a server with jobs leaves the job's copies
// to the job: it backs up each subscription's 0.3.0 features, records in
// state.json and writes no state-jobs.json.
func TestBackupAllWithJobsIsTheNightlyRun(t *testing.T) {
	cfg, state := jobConfig(t)
	code, out := runCLI("-config", cfg, "backup", "--all", "--no-forget")
	if code != 0 || strings.Contains(out, `"job"`) {
		t.Fatalf("%d %s", code, out)
	}
	if strings.Contains(fakeLog(), "job:") || strings.Contains(fakeLog(), "relical-job") {
		t.Errorf("%s", fakeLog())
	}
	if _, err := os.Stat(filepath.Join(state, job.JobStateFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("state-jobs.json written by backup --all: %v", err)
	}
	if st, err := job.ReadState(state); err != nil || !st["example.test"]["mail"]["backup"].OK {
		t.Errorf("%+v %v", st, err)
	}
}

// jobOnlyConfig is jobConfig with a second subscription that is listed
// only for j1: features [], no archive, jobs [j1]. Its key exists, as it
// does for a subscription that left the 0.3.0 scope after it was backed
// up there, so its 0.3.0 repository may still hold copies.
func jobOnlyConfig(t *testing.T) (cfgPath, stateDir string) {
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
	subs := cfg["subscriptions"].([]any)
	other := subs[1].(map[string]any)
	other["features"] = []string{}
	other["jobs"] = []any{map[string]any{"id": "j1", "retention": nil}}
	b, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"example.test", "other.example.test"} {
		key := filepath.Join(filepath.Dir(cfgPath), "keys", name+".key")
		if err := os.WriteFile(key, []byte("k\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return cfgPath, stateDir
}

// A subscription listed only for its jobs is no part of a 0.3.0 run:
// backup --all, forget --all and check --all leave it out, as 0.3.0 did
// while it was outside the scope. Its old 0.3.0 copies are never thinned
// by the 0.3.0 retention just because a job now covers it.
func TestJobOnlySubscriptionIsLeftOutOfThe030Runs(t *testing.T) {
	for _, args := range [][]string{
		{"forget", "--all"},
		{"backup", "--all"},
		{"check", "--all"},
	} {
		t.Run(strings.Join(args, " "), func(t *testing.T) {
			cfg, state := jobOnlyConfig(t)
			code, out := runCLI(append([]string{"-config", cfg}, args...)...)
			if code != 0 || strings.Contains(out, "other.example.test") {
				t.Fatalf("%d %s", code, out)
			}
			env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
			if strings.Contains(fakeLog(), "other.example.test") || strings.Contains(string(env), "other.example.test") {
				t.Errorf("restic ran for the job-only subscription:\n%s\n%s", fakeLog(), env)
			}
			if !strings.Contains(string(env), "RESTIC_REPOSITORY=/repo/example.test\n") {
				t.Errorf("the 0.3.0 run did not run for example.test:\n%s", env)
			}
			if args[0] != "check" && !strings.Contains(fakeLog(), "forget") {
				t.Errorf("no forget for example.test:\n%s", fakeLog())
			}
			if st, err := job.ReadState(state); err == nil {
				if _, ok := st["other.example.test"]; ok {
					t.Errorf("recorded in state.json: %+v", st["other.example.test"])
				}
			}
		})
	}
	// The job's own run still covers it.
	cfg, _ := jobOnlyConfig(t)
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1"); code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if !strings.Contains(string(env), "RESTIC_REPOSITORY=/jobrepo/other.example.test\n") {
		t.Errorf("the job left out other.example.test:\n%s", env)
	}
}
