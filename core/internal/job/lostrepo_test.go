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

// A snapshot in state-jobs.json is a recorded copy on its own, without an
// entry in jobs-copied.json (a state written before that file existed, or
// one damaged by hand): the backup makes no repository and the forget
// fails on the missing one.
func TestJobRunCountsASnapshotInTheJobStateAsACopy(t *testing.T) {
	e, env, log := jobEnv(t)
	copied := Result{Job: "j1", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{copied}); err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(filepath.Join(e.Cfg.StateDir, JobCopiesFile)); err != nil {
		t.Fatal(err)
	}
	if js, err := ReadJobState(e.Cfg.StateDir); err != nil || js["j1"]["example.test"][FilesTag]["backup"].Snapshot != "abc" {
		t.Fatalf("state-jobs.json: %+v %v", js, err)
	}
	env["FAKE_CAT_EXIT"] = "10"
	want := "the repository for example.test at other is missing although job j1 has copied there; nothing was created"
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || rs[0].OK || !strings.Contains(rs[0].Error, want) {
		t.Errorf("backup: %+v", rs)
	}
	if hasLine(log(), "init") || hasLine(log(), "backup") {
		t.Errorf("ran on a lost repository:\n%s", log())
	}
	writeKey(t, e, "example.test")
	env["FAKE_UNLOCK_EXIT"] = "10"
	if rs := e.ForgetJob(context.Background()); len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "restic unlock: exit 10") {
		t.Errorf("forget: %+v", rs)
	}
}

// A 0.3.0 run (backup --all) makes no new repository at a subscription's
// own destination where a job at that destination (by name or by
// repository) has recorded a copy: the loss of the job's copies is
// reported instead of hidden behind a new repository that the job's next
// run would then use. A subscription no job has copied still gets its
// repository, and a config whose jobs all write elsewhere is not held up
// even by an unreadable copy record.
func TestA030RunDoesNotRecreateARepositoryAJobCopiedTo(t *testing.T) {
	for _, dest := range []string{"d", "alias"} {
		t.Run(dest, func(t *testing.T) {
			e, env, log := jobEnv(t)
			e.Cfg.Destinations["alias"] = e.Cfg.Destinations["d"]
			e.Cfg.Jobs[0].Destination = dest
			copied := Result{Job: "j1", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
			if err := e.Record([]Result{copied}); err != nil {
				t.Fatal(err)
			}
			e.Job = nil
			env["FAKE_CAT_EXIT"] = "10"
			want := "the repository for example.test at d is missing although job j1 has copied there; nothing was created"
			rs := e.BackupSubscription(context.Background(), mustSub(t, e, "example.test"), "")
			if len(rs) == 0 {
				t.Fatal("no results")
			}
			for _, r := range rs {
				if r.OK || r.Snapshot != "" || !strings.Contains(r.Error, want) {
					t.Errorf("%+v", r)
				}
			}
			if hasLine(log(), "init") || hasLine(log(), "backup") {
				t.Errorf("ran on a lost repository:\n%s", log())
			}
			// A subscription no job has copied still gets its repository.
			if rs := e.BackupSubscription(context.Background(), mustSub(t, e, "third.example.test"), ""); len(rs) != 1 || !rs[0].OK || !hasLine(log(), "init") {
				t.Errorf("a subscription no job copied: %+v\n%s", rs, log())
			}
		})
	}

	// Jobs that write elsewhere do not hold up the 0.3.0 run.
	e, env, log := jobEnv(t)
	if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, JobCopiesFile), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	e.Cfg.Jobs = e.Cfg.Jobs[:1] // j1 writes to other; the 0.3.0 default is d
	e.Job = nil
	env["FAKE_CAT_EXIT"] = "10"
	sub := mustSub(t, e, "example.test")
	if rs := e.BackupSubscription(context.Background(), sub, MailTag); len(rs) != 1 || !rs[0].OK || !hasLine(log(), "init") {
		t.Errorf("jobs elsewhere: %+v\n%s", rs, log())
	}
}

// The other way round: a job's run at a subscription's 0.3.0 destination
// makes no new repository where state.json records a 0.3.0 backup with a
// snapshot, so the loss of the 0.3.0 copies is not hidden from the 0.3.0
// forget and check. At another repository the job still makes its own.
func TestJobRunDoesNotRecreateARepositoryA030BackupCopiedTo(t *testing.T) {
	e, env, log := jobEnv(t)
	e.Cfg.Jobs[0].Destination = "d"
	j := e.Cfg.Jobs[0]
	e.Job = &j
	old := Result{Subscription: "example.test", Unit: MailTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{old}); err != nil {
		t.Fatal(err)
	}
	env["FAKE_CAT_EXIT"] = "10"
	want := "the repository for example.test at d is missing although a 0.3.0 backup has copied there; nothing was created"
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || rs[0].OK || !strings.Contains(rs[0].Error, want) {
		t.Errorf("%+v", rs)
	}
	if hasLine(log(), "init") || hasLine(log(), "backup") {
		t.Errorf("ran on a lost repository:\n%s", log())
	}

	if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, "state.json"), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	if rs := e.BackupJob(context.Background()); len(rs) != 2 || rs[0].OK ||
		!strings.Contains(rs[0].Error, "the repository for example.test at d is missing and the record of 0.3.0 backups cannot be read") {
		t.Errorf("unreadable state.json: %+v", rs)
	}

	// At another repository the 0.3.0 copy says nothing about the job's.
	e2, env2, log2 := jobEnv(t)
	if err := e2.Record([]Result{old}); err != nil {
		t.Fatal(err)
	}
	env2["FAKE_CAT_EXIT"] = "10"
	if rs := e2.BackupJob(context.Background()); len(rs) != 2 || !rs[0].OK || !hasLine(log2(), "init") {
		t.Errorf("elsewhere: %+v\n%s", rs, log2())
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
