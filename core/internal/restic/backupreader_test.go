package restic

import (
	"context"
	"os"
	"strings"
	"testing"
)

// BackupReader saves what it reads as the single file filename through
// restic's standard input (backup --stdin), with the host and the tags,
// and fails as restic fails.
func TestBackupReaderArgsAndStdin(t *testing.T) {
	r, env, log := fake(t)
	sum, err := r.BackupReader(context.Background(), strings.NewReader("cfg-1\nsecond line\n"), "panel-config-example.test.tar",
		[]string{"panel-config", "job:j1", "relical-job"})
	if err != nil || sum.SnapshotID == "" {
		t.Fatalf("%+v %v", sum, err)
	}
	want := "--retry-lock 30m backup --json --host host.example.test --stdin --stdin-filename panel-config-example.test.tar" +
		" --tag panel-config --tag job:j1 --tag relical-job"
	if got := strings.TrimSpace(log()); got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
	if b, _ := os.ReadFile(env["FAKE_LOG"] + ".stdin"); string(b) != "cfg-1\nsecond line\n" {
		t.Errorf("stdin = %q", b)
	}
	env["FAKE_BACKUP_EXIT"] = "1"
	if _, err := r.BackupReader(context.Background(), strings.NewReader("x"), "panel-config-example.test.tar", nil); ExitCode(err) != 1 {
		t.Errorf("a failed backup: %v", err)
	}
	if _, err := r.BackupReader(context.Background(), nil, "panel-config-example.test.tar", nil); err == nil {
		t.Error("no input accepted")
	}
}
