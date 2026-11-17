package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// recreatedConfig is jobConfig with its inventory given by an
// inventory_command that prints the file the returned function rewrites
// with example.test's panel id, j1 covering example.test only and
// keeping 14 days.
func recreatedConfig(t *testing.T) (cfgPath, stateDir string, setID func(id string)) {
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
	first := cfg["subscriptions"].([]any)[0].(map[string]any)
	invFile := filepath.Join(t.TempDir(), "inventory.json")
	setID = func(id string) {
		first["id"] = id
		inv, _ := json.Marshal(map[string]any{"version": 2, "subscriptions": []any{first}})
		if err := os.WriteFile(invFile, inv, 0o600); err != nil {
			t.Fatal(err)
		}
	}
	setID("17")
	delete(cfg, "subscriptions")
	cfg["inventory_command"] = []string{testutil.FakeInventoryScript(t, "exec cat '"+invFile+"'")}
	cfg["jobs"].([]any)[0].(map[string]any)["keep"] = map[string]any{"hourly": 0, "daily": 14, "weekly": 0, "monthly": 0, "last": 0}
	b, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	return cfgPath, stateDir, setID
}

// recreatedError reports whether s is the core's refusal of a repository
// recorded as id "17"'s when the inventory gives "42".
func recreatedError(s string) bool {
	return strings.Contains(s, `the repository for example.test belongs to subscription id "17"`) &&
		strings.Contains(s, `but the inventory gives id "42"`) && strings.Contains(s, "relical never deletes them")
}

// A subscription deleted and made again under the same name gets a new
// panel id: backup --job and forget --job then refuse it with the built
// message (exit 1), record the refusal in state-jobs.json, record no new
// copy and run no restic for it.
func TestBackupJobRefusesARecreatedSubscription(t *testing.T) {
	cfg, state, setID := recreatedConfig(t)
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1"); code != 0 {
		t.Fatalf("first run: %d %s", code, out)
	}
	owner, err := os.ReadFile(filepath.Join(filepath.Dir(cfg), "keys", "example.test.id"))
	if err != nil || string(owner) != "17\n" {
		t.Fatalf("owner file %q %v", owner, err)
	}
	copied, err := os.ReadFile(filepath.Join(state, job.JobCopiesFile))
	if err != nil {
		t.Fatal(err)
	}
	before := fakeLog()

	setID("42")
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil {
		t.Fatalf("%d %s", code, out)
	}
	var backups, forgets int
	for _, r := range rs {
		if r.Subscription != "example.test" || r.Job != "j1" || r.OK || !recreatedError(r.Error) {
			t.Errorf("%+v", r)
		}
		switch r.Action {
		case "backup":
			backups++
		case "forget":
			forgets++
		}
	}
	if backups != 2 || forgets != 1 {
		t.Errorf("want a failed files, db and forget row: %s", out)
	}
	js, err := job.ReadJobState(state)
	if err != nil {
		t.Fatal(err)
	}
	s := js["j1"]["example.test"]
	for _, k := range []string{"files", "db:example_wp"} {
		if r := s[k]["backup"]; r.OK || !recreatedError(r.Error) {
			t.Errorf("state-jobs.json %s: %+v", k, r)
		}
	}
	if r := s["repository"]["forget"]; r.OK || !recreatedError(r.Error) {
		t.Errorf("state-jobs.json forget: %+v", r)
	}
	if b, err := os.ReadFile(filepath.Join(state, job.JobCopiesFile)); err != nil || string(b) != string(copied) {
		t.Errorf("jobs-copied.json changed:\n%s\nwas\n%s", b, copied)
	}
	if after := strings.TrimPrefix(fakeLog(), before); after != "" {
		t.Errorf("restic ran for the earlier subscription's repository:\n%s", after)
	}

	code, out = runCLI("-config", cfg, "forget", "--job", "j1")
	rs = nil
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 {
		t.Fatalf("forget: %d %s", code, out)
	}
	if r := rs[0]; r.Subscription != "example.test" || r.Action != "forget" || r.OK || !recreatedError(r.Error) {
		t.Errorf("forget: %+v", r)
	}
	if after := strings.TrimPrefix(fakeLog(), before); after != "" {
		t.Errorf("restic ran on forget --job:\n%s", after)
	}
	if b, _ := os.ReadFile(filepath.Join(filepath.Dir(cfg), "keys", "example.test.id")); string(b) != "17\n" {
		t.Errorf("owner file changed: %q", b)
	}
}
