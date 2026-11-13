package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
)

// forget --job j1 whose Keep is the years row alone: the config's keep
// with yearly loads, and restic's forget gets --keep-yearly after
// --keep-monthly; the same config with keep.yearly 1000 is refused and
// runs no restic.
func TestForgetJobWithAYearsRow(t *testing.T) {
	cfg, _ := jobConfig(t)
	var c map[string]any
	b, err := os.ReadFile(cfg)
	if err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(b, &c); err != nil {
		t.Fatal(err)
	}
	c["jobs"].([]any)[0].(map[string]any)["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 2, "last": 0, "everything": false}
	if b, err = json.Marshal(c); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfg, b, 0o600); err != nil {
		t.Fatal(err)
	}
	keys := c["keys_dir"].(string)
	os.MkdirAll(keys, 0o700)
	os.WriteFile(filepath.Join(keys, "example.test.key"), []byte("k\n"), 0o600)

	code, out := runCLI("-config", cfg, "forget", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 || !rs[0].OK || rs[0].Job != "j1" || rs[0].Subscription != "example.test" || rs[0].Note != "" {
		t.Fatalf("%d %s", code, out)
	}
	want := " forget --tag job:j1 --host h --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-yearly 2 --keep-tag archive --prune\n"
	if !strings.HasSuffix(fakeLog(), want) || strings.Count(fakeLog(), "forget") != 1 {
		t.Errorf("%s\nwant suffix%s", fakeLog(), want)
	}

	if err := os.Truncate(os.Getenv("FAKE_LOG"), 0); err != nil {
		t.Fatal(err)
	}
	c["jobs"].([]any)[0].(map[string]any)["keep"].(map[string]any)["yearly"] = 1000
	if b, err = json.Marshal(c); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfg, b, 0o600); err != nil {
		t.Fatal(err)
	}
	code, out = runCLI("-config", cfg, "forget", "--job", "j1")
	if code == 0 || !strings.Contains(out, "keep.yearly 1000 must be a whole number from 0 to 999") {
		t.Errorf("%d %s", code, out)
	}
	if l := fakeLog(); strings.Contains(l, "forget") || strings.Contains(l, "unlock") {
		t.Errorf("ran restic with a refused config:\n%s", l)
	}
}
