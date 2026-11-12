package job

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/inventory"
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

// Several jobs can write to one subscription's repository at one
// destination (a duplicated job keeps its destination). When any of them
// has recorded a copy of the subscription there, a missing repository is
// lost for all of them: another job's run that comes first after the
// loss makes no new repository (which would hide the loss from the job
// that copied), fails naming the job that copied, and its forget fails
// too. A job at another repository, or one whose copy is elsewhere, still
// makes its repository on first use.
func TestJobRunDoesNotRecreateARepositoryAnotherJobCopiedTo(t *testing.T) {
	e, env, log := jobEnv(t)
	e.Cfg.Destinations["alias"] = e.Cfg.Destinations["other"] // another name, the same repository
	dup := e.Cfg.Jobs[0]
	dup.ID, dup.Name = "j3", "Website backup (copy)"
	alias := dup
	alias.ID, alias.Name, alias.Destination = "j4", "Website backup (alias)", "alias"
	e.Cfg.Jobs = append(e.Cfg.Jobs, dup, alias)
	e.Inv.Subscriptions[0].Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}, {ID: "j3"}, {ID: "j4"}}
	env["FAKE_CAT_EXIT"] = "10"

	// j2 writes to another repository; its copy does not stop j1's first run.
	j2copy := Result{Job: "j2", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{j2copy}); err != nil {
		t.Fatal(err)
	}
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || !rs[0].OK || !rs[1].OK || !hasLine(log(), "init") {
		t.Fatalf("j1's first run: %+v\n%s", rs, log())
	}
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}

	for _, id := range []string{"j3", "j4"} {
		j, _ := e.Cfg.Job(id)
		e.Job = &j
		before := len(logLines(log()))
		rs := e.BackupJob(context.Background())
		want := "the repository for example.test at " + j.Destination + " is missing although job j1 has copied there; nothing was created"
		if len(rs) != 2 {
			t.Fatalf("%s: %+v", id, rs)
		}
		for _, r := range rs {
			if r.OK || r.Snapshot != "" || !strings.Contains(r.Error, want) {
				t.Errorf("%s: %+v", id, r)
			}
		}
		for _, l := range logLines(log())[before:] {
			if strings.HasPrefix(l, "init") || strings.HasPrefix(l, "backup") {
				t.Errorf("%s ran %q on a lost repository", id, l)
			}
		}
		writeKey(t, e, "example.test")
		env["FAKE_UNLOCK_EXIT"] = "10"
		if rs := e.ForgetJob(context.Background()); len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "restic unlock: exit 10") {
			t.Errorf("%s forget: %+v", id, rs)
		}
		delete(env, "FAKE_UNLOCK_EXIT")
	}

	// Two jobs that copied are both named.
	j3copy := Result{Job: "j3", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "def"}
	if err := e.Record([]Result{j3copy}); err != nil {
		t.Fatal(err)
	}
	j4, _ := e.Cfg.Job("j4")
	e.Job = &j4
	want := "the repository for example.test at alias is missing although jobs j1 and j3 have copied there; nothing was created"
	if rs := e.BackupJob(context.Background()); len(rs) != 2 || rs[0].OK || !strings.Contains(rs[0].Error, want) {
		t.Errorf("two jobs: %+v", rs)
	}
}

// A record of copies that cannot be read counts as a copy by every job:
// the run makes no repository and says why.
func TestJobRunDoesNotMakeARepositoryWhenTheCopyRecordIsUnreadable(t *testing.T) {
	e, env, log := jobEnv(t)
	env["FAKE_CAT_EXIT"] = "10"
	if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, JobCopiesFile), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || rs[0].OK || !strings.Contains(rs[0].Error, "the repository for example.test at other is missing and the record of job copies cannot be read") ||
		!strings.Contains(rs[0].Error, "nothing was created") {
		t.Fatalf("%+v", rs)
	}
	if hasLine(log(), "init") {
		t.Errorf("made a repository:\n%s", log())
	}
}
