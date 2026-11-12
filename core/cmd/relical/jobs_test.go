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
	"strings"
	"testing"
	"time"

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

// keepEverything rewrites the config at cfgPath so its job j1 keeps
// everything (archive): the five counts 0.
func keepEverything(t *testing.T, cfgPath string) {
	t.Helper()
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	cfg["jobs"].([]any)[0].(map[string]any)["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 0, "everything": true}
	if b, err = json.Marshal(cfg); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
}

// A job with Keep everything (archive) thins nothing. backup --job runs
// its backups and then its forget, which runs no restic at all (no
// unlock, no forget, no prune) and is OK with KeepEverythingNote;
// forget --job runs no restic either. Both record the forget in
// state-jobs.json.
func TestKeepEverythingJobRunsNoForget(t *testing.T) {
	cfg, state := jobConfig(t)
	keepEverything(t, cfg)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 3 {
		t.Fatalf("%d %s", code, out)
	}
	if r := rs[2]; !r.OK || r.Job != "j1" || r.Subscription != "example.test" || r.Action != "forget" || r.Note != job.KeepEverythingNote || r.Error != "" {
		t.Errorf("forget: %+v", r)
	}
	var lines []string
	for _, l := range strings.Split(strings.TrimSpace(fakeLog()), "\n") {
		if l != "cat config" {
			lines = append(lines, l)
		}
	}
	if len(lines) != 2 || !strings.Contains(lines[0], " backup ") || !strings.Contains(lines[1], " backup ") {
		t.Errorf("not the two backups alone:\n%s", fakeLog())
	}
	for _, word := range []string{"unlock", "forget", "prune"} {
		if strings.Contains(fakeLog(), word) {
			t.Errorf("ran %s:\n%s", word, fakeLog())
		}
	}
	if err := os.Truncate(os.Getenv("FAKE_LOG"), 0); err != nil {
		t.Fatal(err)
	}
	code, out = runCLI("-config", cfg, "forget", "--job", "j1")
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 {
		t.Fatalf("%d %s", code, out)
	}
	if r := rs[0]; !r.OK || r.Job != "j1" || r.Subscription != "example.test" || r.Action != "forget" || r.Note != job.KeepEverythingNote {
		t.Errorf("forget --job: %+v", r)
	}
	if l := fakeLog(); l != "" {
		t.Errorf("forget --job ran restic:\n%s", l)
	}
	if js, _ := job.ReadJobState(state); js["j1"]["example.test"]["repository"]["forget"].Note != job.KeepEverythingNote {
		t.Errorf("the forget is not in state-jobs.json: %+v", js)
	}
}

func fakeLog() string {
	b, _ := os.ReadFile(os.Getenv("FAKE_LOG"))
	return string(b)
}

// backup --job j1 backs up the job's sources of the subscriptions it
// covers, at its destination, tagged files (or db), job:j1 and
// relical-job, then thins the job's copies to its Keep (forget --job),
// and records the results in state-jobs.json, not state.json.
func TestBackupJob(t *testing.T) {
	cfg, state := jobConfig(t)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 3 {
		t.Fatalf("%d %s", code, out)
	}
	for _, r := range rs[:2] {
		if !r.OK || r.Job != "j1" || r.Subscription != "example.test" || r.Snapshot == "" {
			t.Errorf("%+v", r)
		}
	}
	if rs[0].Unit != "files" || rs[1].Unit != "db" || rs[1].Database != "example_wp" {
		t.Errorf("%s", out)
	}
	if r := rs[2]; !r.OK || r.Job != "j1" || r.Subscription != "example.test" || r.Action != "forget" || r.Note != "" {
		t.Errorf("forget: %+v", r)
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
	if strings.Contains(log, "--tag mail") || strings.Contains(log, "other.example.test") {
		t.Errorf("ran more than the job's backups:\n%s", log)
	}
	var lines []string
	for _, l := range strings.Split(strings.TrimSpace(log), "\n") {
		if l != "cat config" {
			lines = append(lines, l)
		}
	}
	wantForget := "forget --tag job:j1 --host h --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune"
	if n := len(lines); n != 4 || !strings.Contains(lines[0], " backup ") || !strings.Contains(lines[1], " backup ") ||
		strings.TrimPrefix(lines[2], "--retry-lock 30m ") != "unlock" || !strings.HasSuffix(lines[3], " "+wantForget) {
		t.Errorf("not the backups, then the job's forget:\n%s", log)
	}
	if js, _ := job.ReadJobState(state); !js["j1"]["example.test"]["repository"]["forget"].OK {
		t.Errorf("the forget is not in state-jobs.json: %+v", js)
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
	if code, out := runCLI("-config", plain, "backup", "--job", "j1"); code != 1 || !strings.Contains(out, "backup --job: the configuration has no jobs") {
		t.Errorf("no jobs: %d %s", code, out)
	}
	if code, out := runCLI("-config", plain, "forget", "--job", "j1"); code != 1 || !strings.Contains(out, "forget --job: the configuration has no jobs") {
		t.Errorf("forget, no jobs: %d %s", code, out)
	}
	if fakeLog() != "" {
		t.Errorf("ran restic: %s", fakeLog())
	}
	cfg, _ := jobConfig(t)
	for _, cmd := range []string{"backup", "forget"} {
		if code, out := runCLI("-config", cfg, cmd, "--job", "j9"); code != 1 || !strings.Contains(out, "job j9 is not in the configuration") {
			t.Errorf("%s, unknown job: %d %s", cmd, code, out)
		}
	}
	for _, args := range [][]string{
		{"backup", "--job", "j1", "--all"},
		{"backup", "--job", "j1", "--subscription", "example.test"},
		{"backup", "--job", "j1", "--unit", "files"},
		{"backup", "--job", "j1", "--no-forget", "--all"},
		{"backup", "--job", "J1"},
		{"backup", "--job", "x1"},
		{"backup", "--job", ""},
		{"forget", "--job", "j1", "--all"},
		{"forget", "--job", "j1", "--subscription", "example.test"},
		{"forget", "--job", "J1"},
		{"check", "--job", "j1"},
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

// backup --job --no-forget backs up and forgets nothing.
func TestBackupJobNoForget(t *testing.T) {
	cfg, _ := jobConfig(t)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1", "--no-forget")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 2 || rs[0].Action != "backup" || rs[1].Action != "backup" {
		t.Fatalf("%d %s", code, out)
	}
	if strings.Contains(fakeLog(), "forget") || strings.Contains(fakeLog(), "unlock") {
		t.Errorf("forgot with --no-forget:\n%s", fakeLog())
	}
}

// A job's run stopped by SIGTERM exits 4 and forgets nothing afterwards.
func TestBackupJobInterruptedSkipsForget(t *testing.T) {
	cfg, _ := jobConfig(t)
	t.Setenv("FAKE_HANG", "1")
	ctx, cancel := context.WithCancel(context.Background())
	go func() { time.Sleep(300 * time.Millisecond); cancel() }()
	var out, errb bytes.Buffer
	if code := run(ctx, []string{"-config", cfg, "backup", "--job", "j1"}, &out, &errb); code != exitInterrupted {
		t.Fatalf("exit %d %s %s", code, out.String(), errb.String())
	}
	if strings.Contains(fakeLog(), "forget") || strings.Contains(fakeLog(), "unlock") {
		t.Errorf("forgot after an interrupted run:\n%s", fakeLog())
	}
}

// forget --job j1 on its own: the job's forget of every subscription it
// covers, with the subscription's own retention for j1 from the
// inventory, under the job's lock and relical.lock, recorded in
// state-jobs.json; the 0.3.0 forget --all of the same server keeps every
// job copy (--keep-tag relical-job) and filters nothing.
func TestForgetJob(t *testing.T) {
	cfg, state := jobConfig(t)
	var c map[string]any
	b, _ := os.ReadFile(cfg)
	json.Unmarshal(b, &c)
	c["subscriptions"].([]any)[0].(map[string]any)["jobs"] = []any{map[string]any{"id": "j1",
		"retention": map[string]any{"hourly": 10000, "daily": 10000, "weekly": 10000, "monthly": 10000, "last": 10000}}}
	b, _ = json.Marshal(c)
	os.WriteFile(cfg, b, 0o600)
	keys := c["keys_dir"].(string)
	os.MkdirAll(keys, 0o700)
	os.WriteFile(filepath.Join(keys, "example.test.key"), []byte("k\n"), 0o600)

	code, out := runCLI("-config", cfg, "forget", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 || !rs[0].OK || rs[0].Job != "j1" || rs[0].Subscription != "example.test" {
		t.Fatalf("%d %s", code, out)
	}
	want := " forget --tag job:j1 --host h --group-by tags --keep-hourly 10000 --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --prune\n"
	if !strings.HasSuffix(fakeLog(), want) || strings.Count(fakeLog(), "forget") != 1 {
		t.Errorf("%s", fakeLog())
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if strings.Contains(string(env), "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("a 0.3.0 repository was touched:\n%s", env)
	}
	if js, _ := job.ReadJobState(state); !js["j1"]["example.test"]["repository"]["forget"].OK {
		t.Errorf("%+v", js)
	}
	if _, err := os.Stat(filepath.Join(state, "state.json")); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("state.json written by a job's forget: %v", err)
	}
	b, _ = os.ReadFile(filepath.Join(state, "relical.log"))
	if !strings.Contains(string(b), `"forget"`) {
		t.Errorf("not in the run log:\n%s", b)
	}

	// relical.lock held: refused, nothing runs.
	before := fakeLog()
	unlock, err := job.Lock(state)
	if err != nil {
		t.Fatal(err)
	}
	if code, out := runCLI("-config", cfg, "forget", "--job", "j1"); code != 1 || !strings.Contains(out, "another relical run holds the lock") {
		t.Errorf("%d %s", code, out)
	}
	unlock()
	// The job running: skipped with a note.
	unlockJob, err := job.JobLock(state, "j1")
	if err != nil {
		t.Fatal(err)
	}
	code, out = runCLI("-config", cfg, "forget", "--job", "j1")
	unlockJob()
	if code != 0 || !strings.Contains(out, "job j1 is already running; this start was skipped") || !strings.Contains(out, `"action":"forget"`) && !strings.Contains(out, `"action": "forget"`) {
		t.Errorf("%d %s", code, out)
	}
	if fakeLog() != before {
		t.Errorf("ran restic:\n%s", strings.TrimPrefix(fakeLog(), before))
	}

	// The 0.3.0 forget --all keeps the job's copies and filters nothing.
	os.WriteFile(filepath.Join(keys, "other.example.test.key"), []byte("k\n"), 0o600)
	if code, out := runCLI("-config", cfg, "forget", "--all"); code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	after := strings.TrimPrefix(fakeLog(), before)
	if n := strings.Count(after, " forget "); n != 2 || strings.Count(after, " forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune\n") != 2 ||
		strings.Contains(after, "--tag job:") || strings.Contains(after, "--host") {
		t.Errorf("the 0.3.0 forget:\n%s", after)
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
