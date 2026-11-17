package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/restore"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// panelConfigJobConfig is jobConfig with j1 backing up sources and the
// server's subscription_config_command a stand-in that writes a small
// configuration to {output} and records its arguments in calls.
func panelConfigJobConfig(t *testing.T, sources ...string) (cfgPath, stateDir, calls string) {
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
	calls = filepath.Join(t.TempDir(), "calls")
	standIn := testutil.FakeCommand(t, "plesk", `echo "$*" >> "`+calls+`"
out=; while [ $# -gt 0 ]; do [ "$1" = -output-file ] && out=$2; shift; done
printf 'cfg\n' > "$out"`)
	cfg["jobs"].([]any)[0].(map[string]any)["sources"] = sources
	cfg["server"] = map[string]any{
		"features": []string{}, "config_command": []string{"/usr/sbin/plesk", "-output-file", "{output}"}, "config_ext": "tar",
		"subscription_config_command": []string{standIn, "--domains-name", "{subscription}", "-output-file", "{output}"},
	}
	if b, err = json.Marshal(cfg); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	return cfgPath, stateDir, calls
}

// (r) backup --job j1 with Plesk configuration among its sources prints
// the configuration's result after the other parts, before the forget,
// exits 0, and records it in state-jobs.json; the report shows the row.
func TestBackupJobWithPanelConfig(t *testing.T) {
	cfg, state, calls := panelConfigJobConfig(t, "files", "db", "panel-config")
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 4 {
		t.Fatalf("%d %s", code, out)
	}
	if rs[0].Unit != "files" || rs[1].Unit != "db" || rs[3].Action != "forget" {
		t.Errorf("not files, db, the configuration, then the forget: %s", out)
	}
	if r := rs[2]; !r.OK || r.Unit != job.PanelConfigTag || r.Job != "j1" || r.Subscription != "example.test" || r.Snapshot == "" {
		t.Errorf("configuration: %+v", r)
	}
	c, _ := os.ReadFile(calls)
	if !strings.HasPrefix(string(c), "--domains-name example.test -output-file "+filepath.Join(state, "staging", "job-panel-config-slot1-")) {
		t.Errorf("stand-in called with %q", c)
	}
	if !strings.Contains(fakeLog(), "backup --json --host h --stdin --stdin-filename panel-config-example.test.tar --tag panel-config --tag job:j1 --tag relical-job") {
		t.Errorf("no configuration backup of the job:\n%s", fakeLog())
	}
	js, err := job.ReadJobState(state)
	if err != nil || !js["j1"]["example.test"][job.PanelConfigTag]["backup"].OK {
		t.Errorf("no panel-config row in state-jobs.json: %+v %v", js, err)
	}
	left, _ := filepath.Glob(filepath.Join(state, "staging", "*"))
	if len(left) != 0 {
		t.Errorf("staging holds %v", left)
	}
	code, out = runCLI("-config", cfg, "report")
	var rep job.Report
	if code != 0 || json.Unmarshal([]byte(out), &rep) != nil || len(rep.Jobs) != 1 {
		t.Fatalf("report: %d %s", code, out)
	}
	var units []string
	for _, row := range rep.Jobs[0].Rows {
		units = append(units, row.Unit)
	}
	if strings.Join(units, ",") != "db:example_wp,files,panel-config" {
		t.Errorf("job rows %v: %s", units, out)
	}
}

// restore --subscription example.test --unit panel-config --job j1
// writes j1's newest configuration copy of example.test to a file and
// prints the result; snapshots with the same flags lists j1's copies
// only; restore of _server with --job is refused before restic is asked.
func TestRestorePanelConfigOfASubscriptionByJob(t *testing.T) {
	cfg, state := jobConfig(t)
	writeTestKey(t, cfg, "example.test")
	os.WriteFile(os.Getenv("FAKE_SNAPSHOTS_OUT"), []byte(`[`+
		`{"id":"1111111111111111111111111111111111111111111111111111111111111111","time":"2026-10-20T02:00:00Z","paths":["/panel-config-example.test.tar"],"hostname":"h","tags":["panel-config"]},`+
		`{"id":"2222222222222222222222222222222222222222222222222222222222222222","time":"2026-10-21T02:00:00Z","paths":["/panel-config-example.test.tar"],"hostname":"h","tags":["panel-config","job:j1","relical-job"]},`+
		`{"id":"3333333333333333333333333333333333333333333333333333333333333333","time":"2026-10-22T02:00:00Z","paths":["/panel-config-example.test.tar"],"hostname":"h","tags":["panel-config","job:j2","relical-job"]}]`), 0o600)

	code, out := runCLI("-config", cfg, "snapshots", "--subscription", "example.test", "--unit", "panel-config", "--job", "j1")
	var snaps []restic.Snapshot
	if code != 0 || json.Unmarshal([]byte(out), &snaps) != nil || len(snaps) != 1 || snaps[0].ID[:1] != "2" {
		t.Fatalf("snapshots: %d %s", code, out)
	}
	if !strings.Contains(fakeLog(), "snapshots --json --tag panel-config,job:j1\n") {
		t.Errorf("restic args:\n%s", fakeLog())
	}

	code, out = runCLI("-config", cfg, "restore", "--subscription", "example.test", "--unit", "panel-config", "--job", "j1")
	var res restore.PanelConfigResult
	if code != 0 || json.Unmarshal([]byte(out), &res) != nil {
		t.Fatalf("restore: %d %s", code, out)
	}
	want := filepath.Join(state, "restore", "panel-config-2026-10-21-22222222.tar")
	if res.RestoredTo != want || res.Snapshot[:1] != "2" || res.Subscription != "example.test" || res.Unit != "panel-config" ||
		!strings.Contains(res.Note, "plesk bin pleskrestore --restore "+want+" -level domains -filter list:example.test -configuration-only") {
		t.Errorf("%s", out)
	}
	if fi, err := os.Stat(want); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("%v %v", fi, err)
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if !strings.Contains(string(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") {
		t.Errorf("repository:\n%s", env)
	}

	os.Remove(os.Getenv("FAKE_LOG"))
	code, out = runCLI("-config", cfg, "restore", "--subscription", "_server", "--unit", "panel-config", "--job", "j1")
	if code != 1 || !strings.Contains(out, "the server's panel configuration is not a job's: restore it without --job") {
		t.Errorf("_server with --job: %d %s", code, out)
	}
	if strings.Contains(fakeLog(), "snapshots") {
		t.Errorf("restic asked:\n%s", fakeLog())
	}
}
