package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// jobOnlyInventoryConfig is jobOnlyConfig with its inventory given by
// inventory_command instead, with skipped as the adapter's skipped lines,
// and without keys (so that the inventory's ids own the repositories made
// in the test). keepJobOnly false leaves other.example.test out of the
// inventory, as 0.3.0's inventory did.
func jobOnlyInventoryConfig(t *testing.T, skipped []any, keepJobOnly bool) (cfgPath, stateDir string) {
	t.Helper()
	return jobOnlyInventoryConfigWith(t, skipped, keepJobOnly, nil)
}

// jobOnlyInventoryConfigWith is jobOnlyInventoryConfig with other, the
// entry of other.example.test, changed by edit first when edit is not nil.
func jobOnlyInventoryConfigWith(t *testing.T, skipped []any, keepJobOnly bool, edit func(other map[string]any)) (cfgPath, stateDir string) {
	t.Helper()
	cfgPath, stateDir = jobOnlyConfig(t)
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	subs := cfg["subscriptions"].([]any)
	if edit != nil {
		edit(subs[1].(map[string]any))
	}
	if !keepJobOnly {
		subs = subs[:1]
	}
	inv, _ := json.Marshal(map[string]any{"version": 2, "subscriptions": subs, "skipped": skipped})
	delete(cfg, "subscriptions")
	cfg["inventory_command"] = []string{testutil.FakeInventory(t, string(inv))}
	b, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"example.test", "other.example.test"} {
		os.Remove(filepath.Join(filepath.Dir(cfgPath), "keys", name+".key"))
	}
	return cfgPath, stateDir
}

// jobOnlyFilesLine is the failure line the adapter gives a hosted
// webspace whose website files cannot be backed up when only a job ticks
// Website files.
var jobOnlyFilesLine = map[string]any{"name": "other.example.test", "reason": "website files: not backed up: the home directory is outside the vhosts directory", "invalid": true}

// Adding the first job adds no failure to the 0.3.0 runs: an invalid
// skipped line about a subscription listed only for its jobs is no part
// of backup --all, forget --all or check --all (they exit 0), while
// backup --job still reports it. A line with an empty name, or about a
// subscription that is not listed, stays a 0.3.0 failure.
func TestJobOnlyInvalidLineIsNoPartOfThe030Runs(t *testing.T) {
	for _, args := range [][]string{{"backup", "--all"}, {"forget", "--all"}, {"check", "--all"}} {
		t.Run(strings.Join(args, " "), func(t *testing.T) {
			cfg, _ := jobOnlyInventoryConfig(t, []any{jobOnlyFilesLine,
				map[string]any{"name": "other.example.test", "reason": "database other_pg: postgresql databases are not supported"}}, true)
			code, out := runCLI(append([]string{"-config", cfg}, args...)...)
			if code != 0 || strings.Contains(out, "other.example.test") {
				t.Fatalf("%d %s", code, out)
			}

			cfg, _ = jobOnlyInventoryConfig(t, []any{jobOnlyFilesLine,
				map[string]any{"name": "", "reason": "backup jobs: the job records cannot be read: x", "invalid": true},
				map[string]any{"name": "gone.example.test", "reason": "invalid inventory entry: bad home", "invalid": true}}, true)
			code, out = runCLI(append([]string{"-config", cfg}, args...)...)
			var rs []job.Result
			if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) < 2 ||
				rs[0].OK || !strings.Contains(rs[0].Error, "the job records cannot be read") ||
				rs[1].OK || rs[1].Subscription != "gone.example.test" || strings.Contains(out, "other.example.test") {
				t.Fatalf("0.3.0 failures: %d %s", code, out)
			}
		})
	}
	cfg, _ := jobOnlyInventoryConfig(t, []any{jobOnlyFilesLine}, true)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) == 0 || rs[0].OK ||
		rs[0].Subscription != "other.example.test" || !strings.Contains(rs[0].Error, "website files: not backed up") {
		t.Fatalf("backup --job: %d %s", code, out)
	}
}

// The 0.3.0 report of a server where a subscription listed only for its
// jobs once had 0.3.0 copies (an old check) and has skipped lines (a
// job's failure line, a plain note) is the report of the same server
// whose inventory leaves that subscription out, as 0.3.0's did: no stale
// check warning nothing can clear, no failed row, no skipped line. The
// jobs part still lists the subscription's job copies.
func TestReportLeavesJobOnlySubscriptionsOutOfThe030Part(t *testing.T) {
	now := time.Now().UTC()
	old := time.Date(2026, 1, 1, 2, 0, 0, 0, time.UTC)
	reportOf := func(keepJobOnly bool) job.Report {
		t.Helper()
		skipped := []any{}
		if keepJobOnly {
			skipped = []any{jobOnlyFilesLine,
				map[string]any{"name": "other.example.test", "reason": "database other_pg: postgresql databases are not supported"}}
		}
		cfg, state := jobOnlyInventoryConfig(t, skipped, keepJobOnly)
		if err := os.MkdirAll(state, 0o711); err != nil {
			t.Fatal(err)
		}
		st := map[string]any{
			"example.test": map[string]any{
				"mail":       map[string]any{"backup": job.Result{Subscription: "example.test", Unit: "mail", Action: "backup", Time: now, OK: true, Snapshot: "aaaa"}},
				"repository": map[string]any{"check": job.Result{Subscription: "example.test", Action: "check", Time: now, OK: true}},
			},
			"other.example.test": map[string]any{
				"files":      map[string]any{"backup": job.Result{Subscription: "other.example.test", Unit: "files", Action: "backup", Time: old, OK: true, Snapshot: "bbbb"}},
				"repository": map[string]any{"check": job.Result{Subscription: "other.example.test", Action: "check", Time: old, OK: true}},
			},
		}
		js := map[string]any{"j1": map[string]any{"other.example.test": map[string]any{
			"files": map[string]any{"backup": job.Result{Subscription: "other.example.test", Unit: "files", Action: "backup", Time: now, OK: true, Snapshot: "cccc", Job: "j1"}},
		}}}
		for name, v := range map[string]any{"state.json": st, job.JobStateFile: js} {
			b, _ := json.Marshal(v)
			if err := os.WriteFile(filepath.Join(state, name), b, 0o600); err != nil {
				t.Fatal(err)
			}
		}
		code, out := runCLI("-config", cfg, "report")
		var rep job.Report
		if code != 0 || json.Unmarshal([]byte(out), &rep) != nil {
			t.Fatalf("%d %s", code, out)
		}
		return rep
	}
	with, without := reportOf(true), reportOf(false)
	listed := false
	for _, j := range with.Jobs {
		for _, r := range j.Rows {
			listed = listed || (j.Job == "j1" && r.Subscription == "other.example.test" && r.Unit == "files")
		}
	}
	if !listed {
		t.Errorf("the jobs part does not list the job-only subscription: %+v", with.Jobs)
	}
	with.Jobs, without.Jobs = nil, nil
	with.Generated, without.Generated = "", ""
	if !reflect.DeepEqual(with, without) {
		t.Errorf("the 0.3.0 report differs:\nwith    %+v\nwithout %+v", with, without)
	}
	for _, w := range with.Warnings {
		if strings.Contains(w, "other.example.test") {
			t.Errorf("warning about the job-only subscription: %q", w)
		}
	}
}

// A subscription the 0.3.0 scope covers without Website files (here for
// databases only; in Plesk one covered for its email archive only), whose
// hosted webspace has a website problem, got no files failure under
// 0.3.0. Once
// a job that ticks Website files covers it, the adapter gives the job's
// failure line "jobs_only": true. The 0.3.0 runs ignore that line (they
// exit 0 and still back up the databases), backup --job still fails on
// it, and the same line without the mark (the 0.3.0 scope wants the
// files) stays a 0.3.0 failure.
func TestJobsOnlyLineIsNoPartOfThe030Runs(t *testing.T) {
	dbOnly := func(other map[string]any) {
		other["features"] = []string{"db"}
		other["files"] = []string{}
		other["sys_user"], other["uid"], other["gid"], other["home"] = "", 0, 0, ""
		other["databases"] = []any{map[string]any{"type": "mysql", "name": "other_db"}}
	}
	marked := map[string]any{"name": "other.example.test", "reason": "website files: not backed up: the home directory is outside the vhosts directory",
		"invalid": true, "jobs_only": true}
	for _, args := range [][]string{{"backup", "--all"}, {"forget", "--all"}, {"check", "--all"}} {
		t.Run(strings.Join(args, " "), func(t *testing.T) {
			cfg, _ := jobOnlyInventoryConfigWith(t, []any{marked}, true, dbOnly)
			code, out := runCLI(append([]string{"-config", cfg}, args...)...)
			if code != 0 || strings.Contains(out, "website files") || !strings.Contains(out, "other.example.test") {
				t.Fatalf("%d %s", code, out)
			}
			if args[0] == "backup" && !strings.Contains(out, "other_db") {
				t.Errorf("the 0.3.0 run left out the databases: %s", out)
			}

			cfg, _ = jobOnlyInventoryConfigWith(t, []any{jobOnlyFilesLine}, true, dbOnly)
			code, out = runCLI(append([]string{"-config", cfg}, args...)...)
			if code != 1 || !strings.Contains(out, "website files: not backed up") {
				t.Fatalf("a 0.3.0 failure line was dropped: %d %s", code, out)
			}
		})
	}
	cfg, _ := jobOnlyInventoryConfigWith(t, []any{marked}, true, dbOnly)
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	if code != 1 || !strings.Contains(out, "website files: not backed up") {
		t.Fatalf("backup --job: %d %s", code, out)
	}
}
