package main

import (
	"encoding/json"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/archive/index"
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
