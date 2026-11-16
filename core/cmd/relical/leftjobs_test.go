package main

import (
	"encoding/json"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// The copies of the leaver: a 0.3.0 one and j1's newest, oldest first.
const (
	leaver030 = "1111111111111111111111111111111111111111111111111111111111111111"
	leaverJ1  = "2222222222222222222222222222222222222222222222222222222222222222"
)

// leaverConfig writes a config with job j1 (Website files and Databases,
// at destination "jd") and two subscriptions: example.test, listed for
// reads only (it left j1: features [], jobs [], left_jobs [j1], no
// archive), whose webspace is owned by the test's own user so that a
// files restore can run; and other.example.test, which j1 covers and
// whose 0.3.0 feature is files. Both have keys, so a run that reached
// example.test's repositories would call restic there.
func leaverConfig(t *testing.T) (cfgPath, stateDir, home string) {
	t.Helper()
	u, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	uid, _ := strconv.Atoi(u.Uid)
	gid, _ := strconv.Atoi(u.Gid)
	if uid == 0 {
		t.Fatal("run as a user other than root: a webspace's user is never root")
	}
	vhosts := filepath.Join(t.TempDir(), "vhosts")
	home = filepath.Join(vhosts, "example.test")
	otherHome := filepath.Join(vhosts, "other.example.test")
	for _, d := range []string{filepath.Join(home, "httpdocs"), otherHome} {
		if err := os.MkdirAll(d, 0o750); err != nil {
			t.Fatal(err)
		}
	}
	cnf := filepath.Join(t.TempDir(), "mysql.cnf")
	os.WriteFile(cnf, []byte("[client]\n"), 0o600)
	leaver := map[string]any{
		"id": "17", "name": "example.test", "sys_user": u.Username, "uid": uid, "gid": gid, "home": home,
		"features": []string{}, "mail_domains": []string{}, "files": []string{}, "databases": []any{},
		"jobs": []any{}, "left_jobs": []string{"j1"},
	}
	other := map[string]any{
		"id": "18", "name": "other.example.test", "sys_user": u.Username, "uid": uid, "gid": gid, "home": otherHome,
		"features": []string{"files"}, "mail_domains": []string{}, "files": []string{otherHome},
		"jobs": []any{map[string]any{"id": "j1", "retention": nil}},
	}
	cfgPath = cliSetupWith(t, map[string]any{
		"subscriptions": []any{leaver, other}, "mysql": map[string]any{"defaults_file": cnf}, "mysqldump_bin": "/bin/false",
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
	b, _ := os.ReadFile(cfgPath)
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	roots := cfg["roots"].(map[string]any)
	roots["files"] = []string{vhosts}
	b, _ = json.Marshal(cfg)
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"example.test", "other.example.test"} {
		writeTestKey(t, cfgPath, name)
	}
	t.Setenv("FAKE_RESTORE_KIND", "files")
	os.WriteFile(os.Getenv("FAKE_SNAPSHOTS_OUT"), []byte(`[`+
		`{"id":"`+leaver030+`","time":"2026-10-20T02:00:00Z","paths":["`+home+`"],"hostname":"h","tags":["files"]},`+
		`{"id":"`+leaverJ1+`","time":"2026-10-21T02:00:00Z","paths":["`+home+`"],"hostname":"h","tags":["files","job:j1","relical-job"]}]`), 0o600)
	return cfgPath, filepath.Join(filepath.Dir(cfgPath), "state"), home
}

func resetFakeLog() {
	os.Remove(os.Getenv("FAKE_LOG"))
	os.Remove(os.Getenv("FAKE_LOG") + ".env")
}

func fakeEnvLog() string {
	b, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	return string(b)
}

// The leaver's repositories, as the fake restic records them.
var leaverRepos = []string{"RESTIC_REPOSITORY=/repo/example.test\n", "RESTIC_REPOSITORY=/jobrepo/example.test\n"}

// snapshots, ls and restore --subscription example.test --job j1 read
// the copies of a job the subscription left, at j1's destination.
func TestReadsByJobOfASubscriptionThatLeftIt(t *testing.T) {
	cfg, _, home := leaverConfig(t)
	code, out := runCLI("-config", cfg, "snapshots", "--subscription", "example.test", "--job", "j1")
	var snaps []restic.Snapshot
	if code != 0 || json.Unmarshal([]byte(out), &snaps) != nil || len(snaps) != 1 || snaps[0].ID != leaverJ1 {
		t.Fatalf("snapshots: %d %s", code, out)
	}
	if !strings.Contains(fakeLog(), "snapshots --json --tag job:j1\n") || !strings.Contains(fakeEnvLog(), leaverRepos[1]) {
		t.Errorf("snapshots: restic:\n%s\n%s", fakeLog(), fakeEnvLog())
	}

	resetFakeLog()
	code, out = runCLI("-config", cfg, "ls", "--subscription", "example.test", "--snapshot", leaverJ1[:8], "--path", "httpdocs", "--job", "j1")
	var ls struct {
		Snapshot string `json:"snapshot"`
		Entries  []struct {
			Name string `json:"name"`
		} `json:"entries"`
	}
	if code != 0 || json.Unmarshal([]byte(out), &ls) != nil || ls.Snapshot != leaverJ1 || len(ls.Entries) != 1 || ls.Entries[0].Name != "index.html" {
		t.Fatalf("ls: %d %s", code, out)
	}
	if !strings.Contains(fakeEnvLog(), leaverRepos[1]) || strings.Contains(fakeEnvLog(), leaverRepos[0]) {
		t.Errorf("ls: not j1's destination:\n%s", fakeEnvLog())
	}

	resetFakeLog()
	code, out = runCLI("-config", cfg, "restore", "--subscription", "example.test", "--unit", "files", "--path", "httpdocs", "--job", "j1")
	want := filepath.Join(home, "restored-2026-10-21-"+leaverJ1[:8])
	var res struct {
		Snapshot   string `json:"snapshot"`
		RestoredTo string `json:"restored_to"`
	}
	if code != 0 || json.Unmarshal([]byte(out), &res) != nil || res.Snapshot != leaverJ1 || res.RestoredTo != want {
		t.Fatalf("restore: %d %s", code, out)
	}
	if b, err := os.ReadFile(filepath.Join(want, "httpdocs", "index.html")); err != nil || string(b) != "hello\n" {
		t.Errorf("restored file: %q %v", b, err)
	}
	if !strings.Contains(fakeEnvLog(), leaverRepos[1]) || strings.Contains(fakeEnvLog(), leaverRepos[0]) {
		t.Errorf("restore: not j1's destination:\n%s", fakeEnvLog())
	}
}

// backup --job j1 and forget --job j1 never walk a subscription j1 left,
// and the 0.3.0 backup --all, forget --all and check --all leave out a
// subscription listed only for reads: none calls restic on example.test's
// repositories or records it, while each runs for other.example.test.
func TestRunsLeaveOutASubscriptionListedForReads(t *testing.T) {
	for _, c := range []struct {
		args []string
		repo string
	}{
		{[]string{"backup", "--job", "j1"}, "RESTIC_REPOSITORY=/jobrepo/other.example.test\n"},
		{[]string{"forget", "--job", "j1"}, "RESTIC_REPOSITORY=/jobrepo/other.example.test\n"},
		{[]string{"backup", "--all"}, "RESTIC_REPOSITORY=/repo/other.example.test\n"},
		{[]string{"forget", "--all"}, "RESTIC_REPOSITORY=/repo/other.example.test\n"},
		{[]string{"check", "--all"}, "RESTIC_REPOSITORY=/repo/other.example.test\n"},
	} {
		t.Run(strings.Join(c.args, " "), func(t *testing.T) {
			cfg, state, _ := leaverConfig(t)
			resetFakeLog()
			code, out := runCLI(append([]string{"-config", cfg}, c.args...)...)
			if code != 0 || strings.Contains(out, `"subscription": "example.test"`) {
				t.Fatalf("%d %s", code, out)
			}
			for _, r := range leaverRepos {
				if strings.Contains(fakeEnvLog(), r) {
					t.Errorf("restic ran on %s%s", r, fakeLog())
				}
			}
			for _, l := range strings.Split(fakeLog(), "\n") {
				if strings.Contains(l, "/example.test") {
					t.Errorf("restic line for example.test: %s", l)
				}
			}
			if !strings.Contains(fakeEnvLog(), c.repo) {
				t.Errorf("did not run for other.example.test:\n%s", fakeEnvLog())
			}
			if st, err := job.ReadState(state); err == nil {
				if _, ok := st["example.test"]; ok {
					t.Errorf("recorded in state.json: %+v", st["example.test"])
				}
			}
			if js, err := job.ReadJobState(state); err == nil {
				if _, ok := js["j1"]["example.test"]; ok {
					t.Errorf("recorded in state-jobs.json: %+v", js["j1"]["example.test"])
				}
			}
		})
	}
}

// The 0.3.0 backup, forget and check with --subscription example.test
// refuse a subscription listed only for reads, as they refuse one that is
// not listed: exit 1, no restic call on its repositories, and nothing
// recorded for it. Without this, forget --subscription would thin the
// leaver's 0.3.0 copies with the 0.3.0 retention.
func TestThe030RunsBySubscriptionRefuseAListingForReads(t *testing.T) {
	for _, cmd := range []string{"backup", "forget", "check"} {
		t.Run(cmd, func(t *testing.T) {
			cfg, state, _ := leaverConfig(t)
			resetFakeLog()
			code, out := runCLI("-config", cfg, cmd, "--subscription", "example.test")
			if code != 1 || !strings.Contains(out, "subscription example.test is not in the inventory") {
				t.Fatalf("%d %s", code, out)
			}
			for _, r := range leaverRepos {
				if strings.Contains(fakeEnvLog(), r) {
					t.Errorf("restic ran on %s%s", r, fakeLog())
				}
			}
			if l := fakeLog(); l != "" {
				t.Errorf("restic was called:\n%s", l)
			}
			if st, err := job.ReadState(state); err == nil {
				if _, ok := st["example.test"]; ok {
					t.Errorf("recorded in state.json: %+v", st["example.test"])
				}
			}
		})
	}
}
