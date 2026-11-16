package main

import (
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
)

// rewriteConfig decodes the config at cfgPath, lets change edit it and
// writes it back.
func rewriteConfig(t *testing.T, cfgPath string, change func(cfg map[string]any)) {
	t.Helper()
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	change(cfg)
	if b, err = json.Marshal(cfg); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
}

// plansJobConfig is jobConfig with j1 covering one service plan, except
// one subscription.
func plansJobConfig(t *testing.T) (cfgPath, stateDir string) {
	t.Helper()
	cfgPath, stateDir = jobConfig(t)
	rewriteConfig(t, cfgPath, func(cfg map[string]any) {
		j := cfg["jobs"].([]any)[0].(map[string]any)
		j["covers"] = map[string]any{"kind": "plans", "items": []string{"6f1c2d3e-0000-4000-8000-000000000001"}}
		j["except"] = []string{"6f1c2d3e-0000-4000-8000-000000000002"}
	})
	return cfgPath, stateDir
}

// A job that covers service plans, with an except, loads and runs as a
// whole-server job does: backup --job backs up the subscriptions whose
// entry names it. Once the subscription's entry no longer names the job,
// forget --job forgets nothing and runs no restic at all: the core takes
// the inventory's list, never the kind.
func TestPlansJobTakesTheInventorysList(t *testing.T) {
	cfg, _ := plansJobConfig(t)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 3 {
		t.Fatalf("%d %s", code, out)
	}
	for _, r := range rs {
		if !r.OK || r.Job != "j1" || r.Subscription != "example.test" {
			t.Errorf("%+v", r)
		}
	}
	if strings.Contains(fakeLog(), "other.example.test") {
		t.Errorf("backed up a subscription the job does not name:\n%s", fakeLog())
	}

	rewriteConfig(t, cfg, func(cfg map[string]any) {
		delete(cfg["subscriptions"].([]any)[0].(map[string]any), "jobs")
	})
	if err := os.Truncate(os.Getenv("FAKE_LOG"), 0); err != nil {
		t.Fatal(err)
	}
	code, out = runCLI("-config", cfg, "forget", "--job", "j1")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Fatalf("forget of a leaver: %d %s", code, out)
	}
	if l := fakeLog(); l != "" {
		t.Errorf("forget of a leaver ran restic:\n%s", l)
	}
	// backup --job of a job that covers no subscription prints [] too
	// (the contract's "J covers no subscription"), never null.
	code, out = runCLI("-config", cfg, "backup", "--job", "j1")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Fatalf("backup of a leaver: %d %s", code, out)
	}
	if l := fakeLog(); l != "" {
		t.Errorf("backup of a leaver ran restic:\n%s", l)
	}
}

// An invalid inventory entry still fails the run of a job that covers
// service plans, as it fails a whole-server job: the entry carries no
// jobs list, so the core cannot tell whether the job would take it.
func TestInvalidEntryFailsAPlansJob(t *testing.T) {
	cfg, _ := plansJobConfig(t)
	rewriteConfig(t, cfg, func(cfg map[string]any) {
		cfg["subscriptions"].([]any)[1].(map[string]any)["sys_user"] = "Bad User"
	})
	code, out := runCLI("-config", cfg, "backup", "--job", "j1", "--no-forget")
	var rs []job.Result
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 3 {
		t.Fatalf("%d %s", code, out)
	}
	if r := rs[0]; r.OK || r.Subscription != "other.example.test" || !strings.Contains(r.Error, "left out of this run") {
		t.Errorf("the invalid entry: %+v", r)
	}
	for _, r := range rs[1:] {
		if !r.OK || r.Subscription != "example.test" {
			t.Errorf("%+v", r)
		}
	}
}
