package restore

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
)

// A repository holding, oldest first, a 0.3.0 copy, a copy of job j1,
// another 0.3.0 copy and a copy of job j2, of each unit. The fake restic
// lists them all whatever --tag it is given, so the tests see what the
// core itself keeps.
const (
	old1 = "1111111111111111111111111111111111111111111111111111111111111111"
	j1   = "2222222222222222222222222222222222222222222222222222222222222222"
	old2 = "3333333333333333333333333333333333333333333333333333333333333333"
	j2   = "4444444444444444444444444444444444444444444444444444444444444444"
)

// mixed writes the four copies of unit (with tags) to the fake restic's
// snapshot list, each holding path.
func mixed(t *testing.T, env map[string]string, path string, tags ...string) {
	t.Helper()
	tagList := `"` + strings.Join(tags, `","`) + `"`
	snap := func(id, day, extra string) string {
		return `{"id":"` + id + `","time":"2026-10-` + day + `T02:00:00Z","paths":["` + path + `"],"hostname":"h","tags":[` + tagList + extra + `]}`
	}
	b := "[" + strings.Join([]string{
		snap(old1, "20", ""),
		snap(j1, "21", `,"job:j1","relical-job"`),
		snap(old2, "22", ""),
		snap(j2, "23", `,"job:j2","relical-job"`),
	}, ",") + "]"
	if err := os.WriteFile(env["FAKE_SNAPSHOTS_OUT"], []byte(b), 0o600); err != nil {
		t.Fatal(err)
	}
}

// withJobs gives e the jobs j1 (at destination "jd") and j2, and returns
// e as a run of j1.
func withJobs(e job.Env) job.Env {
	e.Cfg.Destinations["jd"] = config.Destination{Repository: "/jobrepo/{subscription}", Prune: "local"}
	e.Cfg.Jobs = []config.Job{
		{ID: "j1", Name: "Website backup", Sources: []string{"files", "db"}, Destination: "jd"},
		{ID: "j2", Name: "Other", Sources: []string{"files"}, Destination: "d"},
	}
	j := e.Cfg.Jobs[0]
	e.Job = &j
	return e
}

func repository(env map[string]string) string {
	b, _ := os.ReadFile(env["FAKE_LOG"] + ".env")
	return string(b)
}

// restore --job j1 --unit files opens j1's destination and restores j1's
// newest copy, though newer copies of 0.3.0 and of j2 exist; a 0.3.0
// copy's id is not found.
func TestRestoreFilesOfAJob(t *testing.T) {
	e, env, log := webSetup(t)
	mixed(t, env, home(e), "files")
	e = withJobs(e)
	res, err := RunFiles(context.Background(), e, FilesRequest{Subscription: "example.test", Snapshot: "latest", Path: "httpdocs"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Snapshot != j1 || res.RestoredTo != filepath.Join(home(e), "restored-2026-10-21-22222222") {
		t.Errorf("%+v", res)
	}
	if !strings.Contains(log(), "snapshots --json --tag files,job:j1\n") {
		t.Errorf("restic args:\n%s", log())
	}
	if !strings.Contains(repository(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") || strings.Contains(repository(env), "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not the job's destination:\n%s", repository(env))
	}
	for _, id := range []string{old1[:8], old2, j2[:8]} {
		if _, err := RunFiles(context.Background(), e, FilesRequest{Subscription: "example.test", Snapshot: id}); err == nil || !strings.Contains(err.Error(), "not found") {
			t.Errorf("%s: %v", id, err)
		}
	}
}

// Without --job, restore leaves out every job's copies: latest is the
// newest 0.3.0 copy, and a job's copy is not found by its id.
func TestRestoreFilesWithoutAJobLeavesOutJobCopies(t *testing.T) {
	e, env, log := webSetup(t)
	mixed(t, env, home(e), "files")
	res, err := RunFiles(context.Background(), e, FilesRequest{Subscription: "example.test", Snapshot: "latest", Path: "httpdocs"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Snapshot != old2 {
		t.Errorf("%+v", res)
	}
	if !strings.Contains(log(), "snapshots --json --tag files\n") || strings.Contains(log(), "job:") {
		t.Errorf("restic args:\n%s", log())
	}
	for _, id := range []string{j1[:8], j2} {
		if _, err := RunFiles(context.Background(), e, FilesRequest{Subscription: "example.test", Snapshot: id}); err == nil || !strings.Contains(err.Error(), "not found") {
			t.Errorf("%s: %v", id, err)
		}
	}
}

// restore --job j1 --unit db writes the dump of j1's newest copy of the
// database; without --job, of the newest 0.3.0 copy.
func TestRestoreDatabaseOfAJob(t *testing.T) {
	for _, c := range []struct {
		job  bool
		want string
		args string
	}{{true, j1, "snapshots --json --tag db:example_wp,job:j1\n"}, {false, old2, "snapshots --json --tag db:example_wp\n"}} {
		e, env, log := webSetup(t)
		mixed(t, env, "/example_wp.sql", "db", "db:example_wp")
		if c.job {
			e = withJobs(e)
		}
		res, err := RunDB(context.Background(), e, DBRequest{Subscription: "example.test", Database: "example_wp", Snapshot: "latest"})
		if err != nil {
			t.Fatal(err)
		}
		if res.Snapshot != c.want || filepath.Base(filepath.Dir(res.RestoredTo)) != "restored-2026-10-"+map[string]string{j1: "21", old2: "22"}[c.want]+"-"+c.want[:8] {
			t.Errorf("job %v: %+v", c.job, res)
		}
		if !strings.Contains(log(), c.args) {
			t.Errorf("job %v: restic args:\n%s", c.job, log())
		}
	}
}

// ls --job j1 lists j1's copies only; without --job, a job's copy is not
// found.
func TestLsOfAJob(t *testing.T) {
	e, env, log := webSetup(t)
	mixed(t, env, home(e), "files")
	plain := e
	e = withJobs(e)
	res, err := Ls(context.Background(), e, LsRequest{Subscription: "example.test", Snapshot: j1[:8], Path: "httpdocs"})
	if err != nil || res.Snapshot != j1 {
		t.Fatalf("%+v %v", res, err)
	}
	if !strings.Contains(log(), "snapshots --json --tag job:j1\n") || !strings.Contains(repository(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") {
		t.Errorf("restic:\n%s\n%s", log(), repository(env))
	}
	if _, err := Ls(context.Background(), e, LsRequest{Subscription: "example.test", Snapshot: old2[:8]}); err == nil || !strings.Contains(err.Error(), "not found") {
		t.Errorf("a 0.3.0 copy by --job: %v", err)
	}
	if _, err := Ls(context.Background(), plain, LsRequest{Subscription: "example.test", Snapshot: j1[:8]}); err == nil || !strings.Contains(err.Error(), "not found") {
		t.Errorf("a job's copy without --job: %v", err)
	}
	if res, err := Ls(context.Background(), plain, LsRequest{Subscription: "example.test", Snapshot: old2[:8], Path: "httpdocs"}); err != nil || res.Snapshot != old2 {
		t.Errorf("a 0.3.0 copy: %+v %v", res, err)
	}
}

// A mail restore with a job takes that job's newest mail copy; without,
// the newest 0.3.0 one.
func TestRestoreMailOfAJob(t *testing.T) {
	for _, c := range []struct {
		job  bool
		want string
	}{{true, j1}, {false, old2}} {
		e, env, _ := setup(t)
		mixed(t, env, "/m", "mail")
		if c.job {
			e = withJobs(e)
		}
		res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
		if err != nil {
			t.Fatal(err)
		}
		if res.Snapshot != c.want {
			t.Errorf("job %v: %+v", c.job, res)
		}
	}
}
