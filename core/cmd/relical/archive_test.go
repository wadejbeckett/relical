package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

const cliAID = "a3f9c2e17b4d5a608"

// placeArchive puts an archive of example.test in place (key, owner
// file, index) under the config's directories.
func placeArchive(t *testing.T, cfgPath string) {
	t.Helper()
	root := filepath.Dir(cfgPath)
	kd, sd := filepath.Join(root, "keys"), filepath.Join(root, "state")
	created := time.Date(2026, 10, 30, 3, 5, 12, 0, time.UTC)
	acct := keys.Account{ID: "5", Login: "cust1", Type: "customer"}
	o := keys.NewOwner(keys.OwnerSpec{AID: cliAID, Binding: "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f", DomainID: "17", DomainName: "example.test",
		SubscriptionID: "17", Account: acct, Destination: "d", DestinationOwner: "provider", ServerID: "h", By: "inventory"},
		created)
	if _, _, err := keys.EnsureArchiveKey(kd, cliAID); err != nil {
		t.Fatal(err)
	}
	if err := keys.WriteNewOwner(kd, o); err != nil {
		t.Fatal(err)
	}
	p := archive.Paths{Keys: kd, State: sd}
	if err := index.Create(p.Index(cliAID), index.Meta{AID: cliAID, Binding: o.Binding, DomainID: "17", DomainName: "example.test",
		SubscriptionID: "17", SubscriptionName: "example.test", Account: `{"id":"5","login":"cust1","type":"customer"}`,
		Destination: "d", DestinationOwner: "provider", State: "active", StateSince: created.Unix()}); err != nil {
		t.Fatal(err)
	}
}

func TestArchiveCommandsUsageErrors(t *testing.T) {
	cfg := cliSetup(t)
	for _, args := range [][]string{
		{"archive-status"},
		{"archive-status", "--domain", "example.test", "--archive", cliAID},
		{"archive-status", "--archive", "a123"},
		{"archive-status", "--domain", "-x"},
		{"archive-points", "--domain", "example.test"},
		{"archive-points", "--domain", "example.test", "--from", "0"},
		{"archive-points", "--domain", "example.test", "--from", "x1"},
		{"archive-restore", "--domain", "example.test", "--from", "4"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--folder-guid", "d588773410aced6ade0d0000d23dd890", "--as-at", "r20261106T030500Z-3fa8c2"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--folder-guid", "D588773410ACED6ADE0D0000D23DD890"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--as-at", "r1"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--since", "17908128"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--since", "1790812800", "--before", "1790812800"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--request", "20261106091200-4F2A9C1E0B3D5A7C9E1F2A4B"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--other-account-ok"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--confirm-account", "cust1"},
		{"archive-restore", "--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--other-account-ok", "--confirm-account", "-cust1"},
		{"archive-list", "--domain", "example.test"},
		{"archive-ack", "--archive", cliAID, "--actor", "admin"},
		{"archive-ack", "--alarm", "al3f9c2e17b4d5", "--actor", "admin"},
		{"archive-ack", "--archive", cliAID, "--alarm", "al3f9c2e17b4d5"},
		{"archive-ack", "--archive", cliAID, "--alarm", "al3f9c2e17b4d", "--actor", "admin"},
		{"archive-ack", "--archive", cliAID, "--alarm", "al3f9c2e17b4d5", "--actor", "-admin"},
		{"archive-ack", "--archive", "a123", "--alarm", "al3f9c2e17b4d5", "--actor", "admin"},
		{"archive-ack", "--domain", "example.test", "--alarm", "al3f9c2e17b4d5", "--actor", "admin"},
		{"archive-rebuild"},
		{"archive-rebuild", "--dry-run"},
		{"archive-rebuild", "--domain", "example.test", "--archive", cliAID},
		{"archive-rebuild", "--archive", "a123"},
		{"archive-rebuild", "--domain", "example.test", "--actor", "admin"},
		{"archive-repair", "--domain", "example.test", "--dry-run"},
		{"archive-repair", "--archive", cliAID},
		{"archive-repair", "--archive", cliAID, "--dry-run", "--actor", "admin"},
		{"archive-repair", "--archive", cliAID, "--actor", "-admin"},
		{"archive-repair", "--archive", cliAID, "--actor", "adminé"},
		{"archive-repair", "--archive", cliAID, "--actor", strings.Repeat("a", 101)},
		{"archive-repair", "--archive", "a123", "--dry-run"},
	} {
		if code, out := runCLI(append([]string{"-config", cfg}, args...)...); code != 2 {
			t.Errorf("%q: exit %d, want 2 (%s)", args, code, out)
		}
	}
}

func TestArchiveReadCommands(t *testing.T) {
	cfg := cliSetup(t)
	code, out := runCLI("-config", cfg, "archive-list")
	if code != 0 || strings.TrimSpace(out) != "[]" {
		t.Errorf("archive-list with no archive: %d %s", code, out)
	}
	if code, out := runCLI("-config", cfg, "archive-status", "--domain", "example.test"); code != 1 || !strings.Contains(out, "no archive of domain example.test") {
		t.Errorf("archive-status of no archive: %d %s", code, out)
	}
	placeArchive(t, cfg)
	code, out = runCLI("-config", cfg, "archive-status", "--domain", "example.test")
	var st archive.Status
	if code != 0 || json.Unmarshal([]byte(out), &st) != nil || st.Archive != cliAID || st.State != "active" || st.StateSince == nil ||
		*st.StateSince != "2026-10-30T03:05:12Z" || st.Mode != "copy" {
		t.Errorf("archive-status: %d %s", code, out)
	}
	if code, out := runCLI("-config", cfg, "archive-points", "--archive", cliAID, "--from", "4"); code != 1 || !strings.Contains(out, "has no mailbox 4") {
		t.Errorf("archive-points: %d %s", code, out)
	}
	// archive-status reads stored facts only: no inventory runs.
	if code, out := runCLI("-config", cfg, "archive-status", "--archive", cliAID); code != 0 {
		t.Errorf("by archive id: %d %s", code, out)
	}
}

// A refused restore prints the error and exits 1; it is logged.
func TestArchiveRestoreRefusal(t *testing.T) {
	cfg := cliSetup(t)
	placeArchive(t, cfg)
	code, out := runCLI("-config", cfg, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "alice@example.test")
	var v map[string]string
	if code != 1 || json.Unmarshal([]byte(out), &v) != nil || !strings.Contains(v["error"], "is not an archived domain of the inventory") {
		t.Errorf("%d %s", code, out)
	}
}

// archive-ack acknowledges the alarm (exit 0, the alarm as it now
// stands), runs no inventory, is logged, and refuses an alarm it was given
// already (exit 1, nothing changed).
func TestArchiveAck(t *testing.T) {
	cfg := cliSetup(t)
	placeArchive(t, cfg)
	root := filepath.Dir(cfg)
	p := archive.Paths{Keys: filepath.Join(root, "keys"), State: filepath.Join(root, "state")}
	id, err := index.NewWriter(p.Index(cliAID)).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: 1794459600,
		Detail: []byte(`{"detail":"3 contents failed read-back"}`)})
	if err != nil {
		t.Fatal(err)
	}
	code, out := runCLI("-config", cfg, "archive-ack", "--archive", cliAID, "--alarm", id, "--actor", "admin")
	var res archive.AckResult
	if code != 0 || json.Unmarshal([]byte(out), &res) != nil || res.Archive != cliAID || res.Alarm != id || res.By != "admin" ||
		res.Kind != "integrity" || res.Detail != "3 contents failed read-back" || res.Snapshots == nil {
		t.Fatalf("archive-ack: %d %s", code, out)
	}
	led, err := archive.ReadLedger(p)
	if err != nil || len(led) != 1 || led[0].Event != archive.EventAck || led[0].By != "admin" {
		t.Errorf("ledger %+v: %v", led, err)
	}
	code, out = runCLI("-config", cfg, "archive-ack", "--archive", cliAID, "--alarm", id, "--actor", "admin")
	var v map[string]string
	if code != 1 || json.Unmarshal([]byte(out), &v) != nil || !strings.Contains(v["error"], "acknowledged already") {
		t.Errorf("a second archive-ack: %d %s", code, out)
	}
	raw, err := os.ReadFile(filepath.Join(root, "state", job.LogName))
	if err != nil || strings.Count(string(raw), "archive-ack") < 2 {
		t.Errorf("archive-ack is not in the run log: %v\n%s", err, raw)
	}
}

// archive-rebuild and archive-repair run no inventory, are logged and
// print {"error"} with exit 1 when nothing was done: a rebuild whose
// repository cannot be read, a repair with no alarm naming damaged packs
// (refused before restic is asked).
func TestArchiveRebuildAndRepairRefusals(t *testing.T) {
	cfg := cliSetupWith(t, map[string]any{"subscriptions": []any{testSub},
		"destinations": map[string]any{"d": map[string]any{"repository": "/repo/{subscription}", "archive_repository": "/repo/_archive/{archive}", "prune": "local"}}})
	placeArchive(t, cfg)
	for _, c := range []struct {
		args []string
		want string
	}{
		{[]string{"archive-rebuild", "--domain", "example.test", "--dry-run"}, "nothing was rebuilt"},
		{[]string{"archive-rebuild", "--archive", cliAID}, "nothing was rebuilt"},
		{[]string{"archive-repair", "--archive", cliAID, "--dry-run"}, "no unacknowledged integrity alarm that names damaged packs"},
		{[]string{"archive-repair", "--archive", cliAID, "--actor", "admin"}, "no unacknowledged integrity alarm that names damaged packs"},
	} {
		code, out := runCLI(append([]string{"-config", cfg}, c.args...)...)
		var v map[string]string
		if code != 1 || json.Unmarshal([]byte(out), &v) != nil || len(v) != 1 || !strings.Contains(v["error"], c.want) {
			t.Errorf("%q: %d %s", c.args, code, out)
		}
	}
	raw, err := os.ReadFile(filepath.Join(filepath.Dir(cfg), "state", job.LogName))
	if err != nil || strings.Count(string(raw), "archive-rebuild") < 2 || strings.Count(string(raw), "archive-repair") < 2 {
		t.Errorf("the run log: %v\n%s", err, raw)
	}
	root := filepath.Dir(cfg)
	if left, _ := filepath.Glob(filepath.Join(root, "state", "archive", cliAID, "index.db.*")); len(left) != 0 {
		t.Errorf("files left beside the index: %v", left)
	}
}

func TestAdoptAndPurgeUsageErrors(t *testing.T) {
	cfg := cliSetup(t)
	adopt := []string{"archive-adopt", "--archive", cliAID, "--domain", "example.test", "--confirm", "example.test", "--actor", "admin"}
	for _, args := range [][]string{
		{"archive-adopt"},
		adopt[:7],
		append(append([]string{}, adopt[:2]...), adopt[4:]...),
		{"archive-adopt", "--archive", "a123", "--domain", "example.test", "--confirm", "example.test", "--actor", "admin"},
		{"archive-adopt", "--archive", cliAID, "--domain", "-example.test", "--confirm", "example.test", "--actor", "admin"},
		{"archive-adopt", "--archive", cliAID, "--domain", "example.test", "--confirm", "", "--actor", "admin"},
		{"archive-adopt", "--archive", cliAID, "--domain", "example.test", "--confirm", "example.test", "--actor", "-admin"},
		append(append([]string{}, adopt...), "--other-account-ok"),
		append(append([]string{}, adopt...), "--confirm-account", "cust1"),
		append(append([]string{}, adopt...), "--other-account-ok", "--confirm-account", "-cust1"),
		append(append([]string{}, adopt...), "--live-name-ok"),
		{"archive-purge"},
		{"archive-purge", "--archive", "a123", "--dry-run"},
		{"archive-purge", "--archive", cliAID},
		{"archive-purge", "--archive", cliAID, "--confirm", "example.test"},
		{"archive-purge", "--archive", cliAID, "--actor", "admin"},
		{"archive-purge", "--archive", cliAID, "--confirm", "example.test", "--actor", "-admin"},
		{"archive-purge", "--archive", cliAID, "--dry-run", "--confirm", "example.test"},
		{"archive-purge", "--archive", cliAID, "--dry-run", "--live-name-ok"},
		{"archive-purge", "--due", "--archive", cliAID},
		{"archive-purge", "--due", "--dry-run"},
		{"archive-purge", "--due", "--live-name-ok"},
		{"archive-purge", "--domain", "example.test", "--dry-run"},
		{"archive-purge", "--archive", cliAID, "--dry-run", "--other-account-ok"},
	} {
		if code, out := runCLI(append([]string{"-config", cfg}, args...)...); code != 2 {
			t.Errorf("%q: exit %d, want 2 (%s)", args, code, out)
		}
	}
}

// The purge dry run prints its guards and exits 0 whatever they say; a
// purge they refuse exits 1 with the guard named, and is logged; --due
// with auto_purge off purges nothing; an adoption into a domain that is
// not archived is refused.
func TestAdoptAndPurgeCommands(t *testing.T) {
	cfg := cliSetup(t)
	placeArchive(t, cfg)
	code, out := runCLI("-config", cfg, "archive-purge", "--archive", cliAID, "--dry-run")
	var c archive.PurgeCheck
	if code != 0 || json.Unmarshal([]byte(out), &c) != nil || c.Archive != cliAID || c.WouldPurge || len(c.Guards) != 6 ||
		c.Guards[0].Guard != archive.GuardHeld || c.Guards[0].OK || c.Guards[0].Detail != "the archive is active, not held" {
		t.Errorf("dry run: %d %s", code, out)
	}
	code, out = runCLI("-config", cfg, "archive-purge", "--archive", cliAID, "--confirm", "example.test", "--actor", "admin")
	var v map[string]string
	if code != 1 || json.Unmarshal([]byte(out), &v) != nil || !strings.Contains(v["error"], "held-past-hold: the archive is active") {
		t.Errorf("purge: %d %s", code, out)
	}
	if code, out := runCLI("-config", cfg, "archive-purge", "--due"); code != 0 || strings.TrimSpace(out) != "[]" {
		t.Errorf("--due: %d %s", code, out)
	}
	code, out = runCLI("-config", cfg, "archive-adopt", "--archive", cliAID, "--domain", "example.test", "--confirm", "example.test", "--actor", "admin")
	if code != 1 || json.Unmarshal([]byte(out), &v) != nil || !strings.Contains(v["error"], "is not an archived domain of the inventory") {
		t.Errorf("adopt: %d %s", code, out)
	}
	raw, err := os.ReadFile(filepath.Join(filepath.Dir(cfg), "state", job.LogName))
	if err != nil || !strings.Contains(string(raw), "archive-purge") || !strings.Contains(string(raw), "archive-adopt") {
		t.Errorf("the run log: %v\n%s", err, raw)
	}
}
