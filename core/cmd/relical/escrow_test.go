package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"testing"

	"filippo.io/age"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// escrowSetup writes a config whose default destination is a local path
// with an archive_repository, escrow to recipients, and a keys directory
// with one key. It returns the config and the test's root.
func escrowSetup(t *testing.T, recipients []string) (cfgPath, root string) {
	t.Helper()
	root = testutil.PlainTempDir(t)
	keys := filepath.Join(root, "keys")
	os.MkdirAll(filepath.Join(keys, "archive"), 0o700)
	os.WriteFile(filepath.Join(keys, "example.test.key"), []byte("backup-key\n"), 0o600)
	os.WriteFile(filepath.Join(keys, "archive", "a0123456789abcdef.key"), []byte("archive-key\n"), 0o600)
	base := filepath.Join(root, "dest", "relical")
	os.MkdirAll(base, 0o700)
	mail := filepath.Join(root, "mail")
	os.MkdirAll(mail, 0o700)
	t.Setenv("RELICAL_TEST_ENV", "1")
	cfg := map[string]any{
		"version": 2, "server_id": "host.example.test", "state_dir": filepath.Join(root, "state"), "keys_dir": keys,
		"roots":               map[string]any{"mail": []string{mail}},
		"mailbox_pattern":     mail + "/{domain}/{mailbox}/Maildir",
		"default_destination": "d",
		"destinations": map[string]any{"d": map[string]any{
			"repository": base + "/{subscription}", "archive_repository": base + "/_archive/{archive}", "prune": "local",
		}},
		"escrow":        map[string]any{"recipients": recipients},
		"subscriptions": []any{testSub},
	}
	b, _ := json.Marshal(cfg)
	cfgPath = filepath.Join(root, "config.json")
	os.WriteFile(cfgPath, b, 0o600)
	return cfgPath, root
}

func identity(t *testing.T, root string) (recipient, file string) {
	t.Helper()
	missing := filepath.Join(root, "no-config.json")
	code, out := runCLI("-config", missing, "escrow-keygen")
	if code != 0 {
		t.Fatalf("escrow-keygen: %d %s", code, out)
	}
	ids, err := age.ParseIdentities(strings.NewReader(out))
	if err != nil {
		t.Fatal(err)
	}
	file = filepath.Join(root, "key.txt")
	os.WriteFile(file, []byte(out), 0o600)
	return ids[0].(*age.X25519Identity).Recipient().String(), file
}

// escrow-keygen prints the age-keygen format on a computer with no
// Relical configuration and writes no file.
func TestEscrowKeygenCommand(t *testing.T) {
	dir := t.TempDir()
	wd, _ := os.Getwd()
	os.Chdir(dir)
	defer os.Chdir(wd)
	code, out := runCLI("-config", filepath.Join(dir, "missing.json"), "escrow-keygen")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	re := regexp.MustCompile(`^# created: [0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\n# public key: age1[02-9ac-hj-np-z]{58}\nAGE-SECRET-KEY-1[02-9AC-HJ-NP-Z]{58}\n$`)
	if !re.MatchString(out) {
		t.Errorf("output %q", out)
	}
	if es, _ := os.ReadDir(dir); len(es) != 0 {
		t.Errorf("escrow-keygen wrote %d files", len(es))
	}
	if code, _ := runCLI("escrow-keygen", "--out", dir); code != 2 {
		t.Errorf("escrow-keygen --out: exit %d, want 2", code)
	}
}

// relical escrow uploads a verified bundle, records the result under
// _server, and escrow-decrypt restores the keys with no configuration.
func TestEscrowCommandAndDecrypt(t *testing.T) {
	root := testutil.PlainTempDir(t)
	rcpt, idFile := identity(t, root)
	cfg, root := escrowSetup(t, []string{rcpt})

	code, out := runCLI("-config", cfg, "escrow", "--dry-run")
	if code != 0 || !strings.Contains(out, "dry run") {
		t.Fatalf("dry run: %d %s", code, out)
	}
	code, out = runCLI("-config", cfg, "escrow")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 || !rs[0].OK {
		t.Fatalf("escrow: %d %s", code, out)
	}
	if !regexp.MustCompile(`^` + regexp.QuoteMeta(filepath.Join(root, "dest", "relical", "_escrow", "host.example.test")) +
		`/relical-keys-host\.example\.test-[0-9]{8}T[0-9]{6}Z\.tar\.age, 2 files, 1 recipients, verified; rotated 0$`).MatchString(rs[0].Note) {
		t.Errorf("note %q", rs[0].Note)
	}
	st, err := job.ReadState(filepath.Join(root, "state"))
	if err != nil {
		t.Fatal(err)
	}
	if got := st["_server"]["escrow"]["escrow"]; !got.OK || got.Note != rs[0].Note {
		t.Errorf("state %+v", st)
	}
	if lb, _ := os.ReadFile(filepath.Join(root, "state", job.LogName)); !strings.Contains(string(lb), `"command":"escrow"`) || !strings.Contains(string(lb), "verified") {
		t.Errorf("run log:\n%s", lb)
	}

	bundle := strings.SplitN(rs[0].Note, ",", 2)[0]
	missing := filepath.Join(root, "no-config.json")
	outDir := filepath.Join(root, "restore")
	code, out = runCLI("-config", missing, "escrow-decrypt", "--identity", idFile, "--in", bundle, "--out", outDir)
	var d struct {
		Files    int    `json:"files"`
		ServerID string `json:"server_id"`
	}
	if code != 0 || json.Unmarshal([]byte(out), &d) != nil || d.Files != 2 || d.ServerID != "host.example.test" {
		t.Fatalf("escrow-decrypt: %d %s", code, out)
	}
	if b, _ := os.ReadFile(filepath.Join(outDir, "keys", "archive", "a0123456789abcdef.key")); string(b) != "archive-key\n" {
		t.Errorf("restored %q", b)
	}
	// A non-empty --out is refused.
	code, out = runCLI("-config", missing, "escrow-decrypt", "--identity", idFile, "--in", bundle, "--out", outDir)
	if code != 1 || !strings.Contains(out, "not empty") {
		t.Errorf("non-empty --out: %d %s", code, out)
	}
	// Every flag is needed.
	if code, _ := runCLI("escrow-decrypt", "--identity", idFile, "--in", bundle); code != 2 {
		t.Errorf("without --out: exit %d, want 2", code)
	}
}

// With no recipient configured, escrow fails once with the contract's
// error and records it.
func TestEscrowNotConfigured(t *testing.T) {
	cfg, root := escrowSetup(t, []string{})
	code, out := runCLI("-config", cfg, "escrow")
	var rs []job.Result
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 1 || rs[0].OK || rs[0].Error != "key escrow is not configured" {
		t.Fatalf("%d %s", code, out)
	}
	st, _ := job.ReadState(filepath.Join(root, "state"))
	if got := st["_server"]["escrow"]["escrow"]; got.OK || got.Error != "key escrow is not configured" {
		t.Errorf("state %+v", st)
	}
}
