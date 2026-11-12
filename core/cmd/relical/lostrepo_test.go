package main

import (
	"encoding/json"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
)

// backup --job never makes a second repository where the job has copied
// before: with the repository missing at the job's destination (restic
// cat config exit 10) and jobs-copied.json showing an earlier copy, every
// backup fails with "nothing was created", exit 1, and no init runs. The
// first run, with no record, makes the repository.
func TestBackupJobRefusesToRecreateALostRepository(t *testing.T) {
	cfg, state := jobConfig(t)
	t.Setenv("FAKE_CAT_EXIT", "10")
	if code, out := runCLI("-config", cfg, "backup", "--job", "j1", "--no-forget"); code != 0 || !strings.Contains(fakeLog(), "init --repository-version") {
		t.Fatalf("first run: %d %s\n%s", code, out, fakeLog())
	}
	if c, err := job.ReadJobCopies(state); err != nil || c["j1"]["example.test"].IsZero() {
		t.Fatalf("no copy recorded: %+v %v", c, err)
	}
	before := fakeLog()
	code, out := runCLI("-config", cfg, "backup", "--job", "j1", "--no-forget")
	var rs []job.Result
	if code != 1 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 2 {
		t.Fatalf("%d %s", code, out)
	}
	for _, r := range rs {
		if r.OK || !strings.Contains(r.Error, "the repository for example.test at jd is missing although job j1 has copied there; nothing was created") {
			t.Errorf("%+v", r)
		}
	}
	if after := strings.TrimPrefix(fakeLog(), before); strings.Contains(after, "init --repository-version") || strings.Contains(after, " backup ") {
		t.Errorf("ran on a lost repository:\n%s", after)
	}
}
