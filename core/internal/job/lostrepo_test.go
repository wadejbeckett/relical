package job

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// A job's run never makes a second repository where it has already
// copied: when a subscription's repository at the job's destination is
// missing (restic cat config exit 10) while the job's copy record shows
// an earlier copy, the backup fails, says nothing was created and runs no
// init. A first run, with no record, still makes the repository.
func TestJobRunDoesNotRecreateARepositoryItHasCopiedTo(t *testing.T) {
	e, env, log := jobEnv(t)
	env["FAKE_CAT_EXIT"] = "10"
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || !rs[0].OK || !rs[1].OK {
		t.Fatalf("first run: %+v", rs)
	}
	if !hasLine(log(), "init") {
		t.Fatalf("the first run made no repository:\n%s", log())
	}
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	if c, err := ReadJobCopies(e.Cfg.StateDir); err != nil || c["j1"]["example.test"].IsZero() {
		t.Fatalf("no copy recorded: %+v %v", c, err)
	}
	before := len(logLines(log()))
	rs = e.BackupJob(context.Background())
	if len(rs) != 2 {
		t.Fatalf("%+v", rs)
	}
	want := "the repository for example.test at other is missing although job j1 has copied there; nothing was created"
	for _, r := range rs {
		if r.OK || r.Snapshot != "" || !strings.Contains(r.Error, want) {
			t.Errorf("%+v", r)
		}
	}
	for _, l := range logLines(log())[before:] {
		if strings.HasPrefix(l, "init") || strings.HasPrefix(l, "backup") {
			t.Errorf("ran %q on a lost repository", l)
		}
	}

	// The record alone, without state-jobs.json, is enough.
	if err := os.Remove(filepath.Join(e.Cfg.StateDir, JobStateFile)); err != nil {
		t.Fatal(err)
	}
	if rs := e.BackupJob(context.Background()); len(rs) != 2 || rs[0].OK || !strings.Contains(rs[0].Error, want) {
		t.Errorf("record only: %+v", rs)
	}
}

// hasLine is whether a line of the fake restic's log starts with cmd.
func hasLine(log, cmd string) bool {
	for _, l := range logLines(log) {
		if strings.HasPrefix(l, cmd) {
			return true
		}
	}
	return false
}
