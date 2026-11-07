package main

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/job"
)

func stateDirOf(t *testing.T, cfgPath string) string {
	t.Helper()
	var c map[string]any
	b, _ := os.ReadFile(cfgPath)
	json.Unmarshal(b, &c)
	return c["state_dir"].(string)
}

func logEvents(t *testing.T, stateDir string) []job.LogLine {
	t.Helper()
	raw, err := os.ReadFile(filepath.Join(stateDir, job.LogName))
	if err != nil {
		t.Fatal(err)
	}
	var out []job.LogLine
	for _, ln := range strings.Split(strings.TrimSpace(string(raw)), "\n") {
		var l job.LogLine
		if err := json.Unmarshal([]byte(ln), &l); err != nil {
			t.Fatalf("%v: %s", err, ln)
		}
		out = append(out, l)
	}
	return out
}

func TestArchiveRunUsageErrors(t *testing.T) {
	cfg := cliSetup(t)
	for _, args := range [][]string{
		{"archive"},
		{"archive", "--due", "--domain", "example.test"},
		{"archive", "--domain", "example.test", "--archive", cliAID},
		{"archive", "--due=false"},
		{"archive", "--due", "--dry-run"},
		{"archive", "--archive", "a123"},
		{"archive", "--domain", "-x"},
		{"archive", "--no-remove"},
		{"usage", "--due"},
	} {
		if code, out := runCLI(append([]string{"-config", cfg}, args...)...); code != 2 {
			t.Errorf("%q: exit %d, want 2 (%s)", args, code, out)
		}
	}
}

// A second archive --due finds archive.lock held: it does nothing, exits 0
// with [] and says so in the run log.
func TestArchiveDueWithTheLockHeldDoesNothing(t *testing.T) {
	cfg := cliSetup(t)
	sd := stateDirOf(t, cfg)
	if err := os.MkdirAll(sd, 0o711); err != nil {
		t.Fatal(err)
	}
	due, err := archive.LockDue(archive.Paths{Keys: filepath.Join(filepath.Dir(cfg), "keys"), State: sd})
	if err != nil {
		t.Fatal(err)
	}
	defer due.Release()
	code, out := runCLI("-config", cfg, "archive", "--due")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Fatalf("exit %d: %s", code, out)
	}
	var notes []string
	for _, l := range logEvents(t, sd) {
		if l.Event == "note" {
			notes = append(notes, l.Result.(string))
		}
	}
	if len(notes) != 1 || !strings.Contains(notes[0], "archive.lock is held") {
		t.Errorf("notes %q", notes)
	}
}

// archive --due with nothing archived succeeds, takes no backup lock and
// writes usage.json.
func TestArchiveDueWithoutArchives(t *testing.T) {
	cfg := cliSetup(t)
	sd := stateDirOf(t, cfg)
	code, out := runCLI("-config", cfg, "archive", "--due")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Fatalf("exit %d: %s", code, out)
	}
	b, err := os.ReadFile(filepath.Join(sd, job.UsageName))
	if err != nil || !strings.Contains(string(b), `"format": "relical-usage"`) {
		t.Fatalf("usage.json: %v %s", err, b)
	}
	// The backup's run lock was never taken: a backup could hold it.
	if _, err := os.Stat(filepath.Join(sd, "relical.lock")); !os.IsNotExist(err) {
		t.Errorf("relical.lock: %v", err)
	}
	if _, err := os.Stat(filepath.Join(sd, "inventory-last.json")); err != nil {
		t.Errorf("the lifecycle evaluation wrote no inventory-last.json: %v", err)
	}
}

// --domain names a live archived domain: one the inventory does not list
// with archiving on is an error.
func TestArchiveDomainNotArchived(t *testing.T) {
	cfg := cliSetup(t)
	code, out := runCLI("-config", cfg, "archive", "--domain", "example.test")
	if code != 1 || !strings.Contains(out, "not listed with archiving on") {
		t.Errorf("exit %d: %s", code, out)
	}
}

// SIGTERM (a cancelled context) makes archive --due exit 4.
func TestArchiveDueInterruptedExitsFour(t *testing.T) {
	cfg := cliSetup(t)
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	var out, errb strings.Builder
	if code := run(ctx, []string{"-config", cfg, "archive", "--due"}, &out, &errb); code != exitInterrupted {
		t.Errorf("exit %d, want %d: %s %s", code, exitInterrupted, out.String(), errb.String())
	}
}

// usage prints the document; --write also writes usage.json, and only
// --write is logged.
func TestUsageCommand(t *testing.T) {
	cfg := cliSetup(t)
	sd := stateDirOf(t, cfg)
	code, out := runCLI("-config", cfg, "usage")
	var u job.Usage
	if code != 0 || json.Unmarshal([]byte(out), &u) != nil || u.Format != job.UsageFormat || u.ServerID != "h" || u.Domains == nil {
		t.Fatalf("exit %d: %s", code, out)
	}
	if _, err := os.Stat(filepath.Join(sd, job.UsageName)); !os.IsNotExist(err) {
		t.Errorf("usage without --write wrote usage.json: %v", err)
	}
	if _, err := os.Stat(filepath.Join(sd, job.LogName)); !os.IsNotExist(err) {
		t.Errorf("usage without --write was logged: %v", err)
	}
	if code, out := runCLI("-config", cfg, "usage", "--write"); code != 0 {
		t.Fatalf("exit %d: %s", code, out)
	}
	if _, err := os.Stat(filepath.Join(sd, job.UsageName)); err != nil {
		t.Errorf("usage --write: %v", err)
	}
	if ev := logEvents(t, sd); len(ev) == 0 || ev[0].Command != "usage" {
		t.Errorf("usage --write was not logged: %+v", ev)
	}
}

// report prints the archive part, empty when nothing is archived.
func TestReportHasTheArchivePart(t *testing.T) {
	cfg := cliSetup(t)
	code, out := runCLI("-config", cfg, "report")
	if code != 0 || !strings.Contains(out, `"archives": []`) || !strings.Contains(out, `"critical": []`) {
		t.Errorf("exit %d: %s", code, out)
	}
}
