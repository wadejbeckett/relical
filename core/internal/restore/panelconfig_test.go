package restore

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
)

func TestRestorePanelConfig(t *testing.T) {
	e, env, log := webSetup(t)
	res, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "_server", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	want := filepath.Join(e.Cfg.StateDir, "restore", "panel-config-2026-10-22-cccccccc.tar")
	if res.RestoredTo != want || !strings.Contains(res.Note, "plesk bin pleskrestore") || !strings.Contains(res.Note, "PLESK_BACKUP_PASSWORD") {
		t.Errorf("%+v", res)
	}
	if fi, err := os.Stat(want); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("%v %v", fi, err)
	}
	if !strings.Contains(log(), "dump "+panelSnap+" "+filepath.Join(e.Cfg.StateDir, "staging", "panel-config-20261022T020000Z.tar")) {
		t.Errorf("%s", log())
	}
	if strings.Contains(log(), "pleskrestore") {
		t.Error("ran pleskrestore")
	}
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "_server", Snapshot: "latest"}); err == nil || !strings.Contains(err.Error(), "already exists") {
		t.Errorf("second restore: %v", err)
	}
	// A failed dump leaves no file.
	os.Remove(want)
	env["FAKE_DUMP_EXIT"] = "1"
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "_server", Snapshot: "latest"}); err == nil {
		t.Fatal("failed dump not reported")
	}
	if entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore")); len(entries) != 0 {
		t.Errorf("left behind: %v", entries)
	}
}

// The refusals, each before restic is asked anything: a subscription
// without a job, the server with a job, and a files snapshot as the
// server's configuration.
func TestRestorePanelConfigRefusals(t *testing.T) {
	e, _, log := webSetup(t)
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "example.test", Snapshot: "latest"}); err == nil ||
		err.Error() != "a subscription's Plesk configuration is restored from a job: give --job" {
		t.Errorf("a subscription without a job: %v", err)
	}
	if _, err := RunPanelConfig(context.Background(), withJobs(e), PanelConfigRequest{Subscription: "_server", Snapshot: "latest"}); err == nil ||
		err.Error() != "the server's panel configuration is not a job's: restore it without --job" {
		t.Errorf("the server with a job: %v", err)
	}
	if l := log(); l != "" {
		t.Errorf("restic asked:\n%s", l)
	}
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "_server", Snapshot: "aaaaaaaa"}); err == nil {
		t.Error("accepted a files snapshot")
	}
	if entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore")); len(entries) != 0 {
		t.Errorf("written: %v", entries)
	}
}

// panelJobPath is the one path of a job's configuration copy of
// example.test, as its call names it on restic's standard input.
const panelJobPath = "/panel-config-example.test.tar"

// panelJobSetup is webSetup as a run of j1, with the snapshot list
// holding, for example.test, copies of 0.3.0, of j1 and of j2, each
// holding path.
func panelJobSetup(t *testing.T, path string) (job.Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := webSetup(t)
	mixed(t, env, path, "panel-config")
	return withJobs(e), env, log
}

// restore --subscription example.test --unit panel-config --job j1 reads
// example.test's repository at j1's destination, asks for j1's copies
// only and writes the newest to a file, mode 0600, with a note naming
// Plesk's own tool and the subscription's key; nothing is applied.
func TestRestorePanelConfigOfASubscriptionFromAJob(t *testing.T) {
	e, env, log := panelJobSetup(t, panelJobPath)
	res, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "example.test", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	want := filepath.Join(e.Cfg.StateDir, "restore", "panel-config-2026-10-21-22222222.tar")
	if res.RestoredTo != want || res.Snapshot != j1 || res.Subscription != "example.test" || res.Unit != "panel-config" || res.Bytes == 0 {
		t.Errorf("%+v", res)
	}
	if fi, err := os.Stat(want); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("%v %v", fi, err)
	}
	b, _ := os.ReadFile(want)
	if string(b) != "-- dump of "+panelJobPath+"\nCREATE TABLE t (id int);\n" {
		t.Errorf("file holds %q", b)
	}
	note := "Relical does not apply the Plesk configuration. Restore it with Plesk's own tool: plesk bin pleskrestore --restore " + want +
		" -level domains -filter list:example.test -configuration-only, and delete this file afterwards: it holds the subscription's settings and, " +
		"encrypted, its passwords. Its password (PLESK_BACKUP_PASSWORD) is the content of " + filepath.Join(e.Cfg.KeysDir, "example.test.key") + "."
	if res.Note != note {
		t.Errorf("note:\n%s\nwant:\n%s", res.Note, note)
	}
	l := log()
	if !strings.Contains(l, "snapshots --json --tag panel-config,job:j1\n") || !strings.Contains(l, "dump "+j1+" "+panelJobPath+"\n") {
		t.Errorf("restic args:\n%s", l)
	}
	if strings.Contains(l, "pleskrestore") {
		t.Error("ran pleskrestore")
	}
	if !strings.Contains(repository(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") {
		t.Errorf("not j1's destination:\n%s", repository(env))
	}
	// The same copy again: refused, the file kept.
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "example.test", Snapshot: "22222222"}); err == nil || !strings.Contains(err.Error(), "already exists") {
		t.Errorf("second restore: %v", err)
	}
	// A failed dump leaves no file.
	os.Remove(want)
	env["FAKE_DUMP_EXIT"] = "1"
	if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "example.test", Snapshot: "latest"}); err == nil {
		t.Fatal("failed dump not reported")
	}
	if entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore")); len(entries) != 0 {
		t.Errorf("left behind: %v", entries)
	}
}

// A copy of j2, or of 0.3.0, is not among j1's: its id is not found.
func TestRestorePanelConfigOfAnotherJobNotFound(t *testing.T) {
	for _, id := range []string{j2[:8], old2[:8]} {
		e, _, log := panelJobSetup(t, panelJobPath)
		if _, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: "example.test", Snapshot: id}); err == nil || !strings.Contains(err.Error(), "not found") {
			t.Errorf("%s: %v", id, err)
		}
		if strings.Contains(log(), "dump ") {
			t.Errorf("%s dumped:\n%s", id, log())
		}
	}
}

// Refused before any file is written: a subscription not in the
// inventory, a repository recorded as another subscription id's (asked
// nothing of restic), and a copy whose one path is not exactly
// example.test's.
func TestRestorePanelConfigOfASubscriptionRefusals(t *testing.T) {
	cases := map[string]struct {
		path, sub, want string
		owner, noRestic bool
	}{
		"not in the inventory": {panelJobPath, "other.example.test", "subscription other.example.test is not in the inventory", false, true},
		"re-created":           {panelJobPath, "example.test", `the repository for example.test belongs to subscription id "99"`, true, true},
		"another name":         {"/panel-config-other.example.test.tar", "example.test", "is not example.test's Plesk configuration", false, false},
		"the server's name":    {"/panel-config-20261021T020000Z.tar", "example.test", "is not example.test's Plesk configuration", false, false},
		"a folder below":       {"/x/panel-config-example.test.tar", "example.test", "is not example.test's Plesk configuration", false, false},
		"no leading slash":     {"panel-config-example.test.tar", "example.test", "is not example.test's Plesk configuration", false, false},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			e, _, log := panelJobSetup(t, c.path)
			if c.owner {
				os.WriteFile(filepath.Join(e.Cfg.KeysDir, "example.test.id"), []byte("99\n"), 0o600)
			}
			_, err := RunPanelConfig(context.Background(), e, PanelConfigRequest{Subscription: c.sub, Snapshot: "latest"})
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Errorf("%v, want %q", err, c.want)
			}
			if l := log(); c.noRestic && l != "" || strings.Contains(l, "dump ") {
				t.Errorf("restic asked:\n%s", l)
			}
			if entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore")); len(entries) != 0 {
				t.Errorf("written: %v", entries)
			}
		})
	}
}
