package job

import (
	"context"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// jobEnv is setup's environment with two jobs, j1 (Website files and
// Databases, at destination "other") and j2, and three subscriptions:
// example.test covered by j1 (its 0.3.0 features say mail only),
// other.example.test covered by j2 only, and third.example.test by none.
// The run is j1's.
func jobEnv(t *testing.T) (Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := setup(t, "local")
	keep := config.Keep{Daily: 14, Weekly: 8, Monthly: 12}
	e.Cfg.Jobs = []config.Job{
		{ID: "j1", Name: "Website backup", Sources: []string{"files", "db"}, LeaveOutLogs: true, Covers: config.Covers{Kind: config.CoversServer},
			BackupType: config.BackupIncremental, Destination: "other", Keep: keep, Enabled: true},
		{ID: "j2", Name: "Other", Sources: []string{"files"}, LeaveOutLogs: true, Covers: config.Covers{Kind: config.CoversServer},
			BackupType: config.BackupIncremental, Destination: "d", Keep: keep, Enabled: true},
	}
	first := e.Inv.Subscriptions[0]
	first.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	other := inventory.Subscription{Name: "other.example.test", SysUser: "otheruser", UID: 10002, GID: 1004, Home: "/var/www/vhosts/other.example.test",
		Features: []string{"files", "db"}, Files: []string{"/var/www/vhosts/other.example.test"}, FileExcludes: inventory.DefaultFileExcludes,
		Databases: []inventory.Database{{Type: "mysql", Name: "other_db"}}, Jobs: []inventory.SubscriptionJob{{ID: "j2"}}}
	third := inventory.Subscription{Name: "third.example.test", SysUser: "thirduser", UID: 10003, GID: 1004, Home: "/var/www/vhosts/third.example.test",
		Features: []string{"files"}, Files: []string{"/var/www/vhosts/third.example.test"}, FileExcludes: inventory.DefaultFileExcludes}
	e.Inv.Subscriptions = []inventory.Subscription{first, other, third}
	j := e.Cfg.Jobs[0]
	e.Job = &j
	return e, env, log
}

// backup --job j1 backs up exactly the job's sources (not the
// subscription's 0.3.0 features) of every subscription whose jobs name
// j1, at the job's destination, each snapshot tagged with its unit,
// job:j1 and relical-job.
func TestBackupJobRunsOnlyItsSourcesAndSubscriptions(t *testing.T) {
	e, env, log := jobEnv(t)
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 {
		t.Fatalf("%d results: %+v", len(rs), rs)
	}
	if r := rs[0]; !r.OK || r.Subscription != "example.test" || r.Unit != FilesTag || r.Job != "j1" || r.Snapshot == "" {
		t.Errorf("files: %+v", r)
	}
	if r := rs[1]; !r.OK || r.Subscription != "example.test" || r.Unit != DBTag || r.Database != "example_wp" || r.Job != "j1" || r.Snapshot == "" {
		t.Errorf("db: %+v", r)
	}
	var backups []string
	for _, l := range logLines(log()) {
		if strings.HasPrefix(l, "backup ") {
			backups = append(backups, l)
		}
	}
	wantFiles := "backup --json --host host.example.test --one-file-system --exclude-caches --tag files --tag job:j1 --tag relical-job" +
		" --exclude /var/www/vhosts/example.test/logs/** --exclude /var/www/vhosts/example.test/statistics/logs/**" +
		" --exclude /var/www/vhosts/example.test/tmp/** --exclude /var/www/vhosts/example.test/.cagefs/**" +
		" --exclude /var/www/vhosts/example.test/restored-* /var/www/vhosts/example.test"
	wantDB := "backup --json --host host.example.test --stdin-from-command --stdin-filename example_wp.sql --tag db --tag db:example_wp --tag job:j1 --tag relical-job -- "
	if len(backups) != 2 || backups[0] != wantFiles || !strings.HasPrefix(backups[1], wantDB) {
		t.Errorf("backups:\n%s\nwant\n%s\n%s...", strings.Join(backups, "\n"), wantFiles, wantDB)
	}
	if strings.Contains(log(), "--tag mail") || strings.Contains(log(), "other.example.test") || strings.Contains(log(), "third.example.test") {
		t.Errorf("ran more than the job's sources and subscriptions:\n%s", log())
	}
	repos := repoEnv(env)
	if !strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") || strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not only at the job's destination:\n%s", repos)
	}
}

// Leave out log files unticked backs up the subscription's logs: the log
// patterns go, the other excludes stay.
func TestBackupJobKeepsLogsWhenNotLeftOut(t *testing.T) {
	e, _, log := jobEnv(t)
	e.Job.LeaveOutLogs = false
	e.Job.Sources = []string{"files"}
	rs := e.BackupJob(context.Background())
	if len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	l := log()
	if strings.Contains(l, "logs/**") || !strings.Contains(l, "--exclude /var/www/vhosts/example.test/tmp/**") || !strings.Contains(l, "restored-*") {
		t.Errorf("%s", l)
	}
}

// A covered subscription without web hosting has no website files to
// back up: a note, not a failure; its databases still run.
func TestBackupJobSubscriptionWithoutWebHosting(t *testing.T) {
	e, _, _ := jobEnv(t)
	s := &e.Inv.Subscriptions[0]
	s.SysUser, s.UID, s.GID, s.Home, s.Files = "", 0, 0, "", nil
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || !rs[0].OK || rs[0].Unit != FilesTag || rs[0].Snapshot != "" || !strings.Contains(rs[0].Note, "no website files") ||
		!rs[1].OK || rs[1].Snapshot == "" {
		t.Fatalf("%+v", rs)
	}
}

// A job that covers no subscription runs nothing and says so.
func TestBackupJobWithoutSubscriptions(t *testing.T) {
	e, _, log := jobEnv(t)
	e.Inv.Subscriptions[0].Jobs = nil
	rs := e.BackupJob(context.Background())
	if len(rs) != 0 || log() != "" {
		t.Fatalf("%+v\n%s", rs, log())
	}
}

// A 0.3.0 run (no job) keeps its tags, its destination and its units.
func TestBackupWithoutJobIsUnchanged(t *testing.T) {
	e, env, log := jobEnv(t)
	e.Job = nil
	sub := mustSub(t, e, "other.example.test")
	rs := e.BackupSubscription(context.Background(), sub, "")
	if len(rs) != 2 || rs[0].Job != "" || rs[1].Job != "" {
		t.Fatalf("%+v", rs)
	}
	if strings.Contains(log(), "job:") || strings.Contains(log(), "relical-job") || !strings.Contains(repoEnv(env), "RESTIC_REPOSITORY=/repo/other.example.test\n") {
		t.Errorf("%s\n%s", log(), repoEnv(env))
	}
}

// The breaker of a job run counts against the job's destination.
func TestBackupJobBreakerUsesTheJobsDestination(t *testing.T) {
	e, _, _ := jobEnv(t)
	if got := e.destinationName(e.Inv.Subscriptions[0]); got != "other" {
		t.Errorf("destination %q, want the job's", got)
	}
	if name, d, err := e.DestinationFor(e.Inv.Subscriptions[0]); err != nil || name != "other" || d.Repository != "/other/example.test" {
		t.Errorf("%s %+v %v", name, d, err)
	}
	units := e.plannedUnits(e.Inv.Subscriptions[0], "")
	if len(units) != 2 || units[0] != [2]string{FilesTag, ""} || units[1] != [2]string{DBTag, "example_wp"} {
		t.Errorf("planned %v", units)
	}
}

// A job's results go to state-jobs.json (job, subscription, unit key,
// action) and never to state.json; a run without jobs writes state.json
// exactly as 0.3.0 did and no state-jobs.json.
func TestRecordJobResultsInTheirOwnFile(t *testing.T) {
	e, _, _ := jobEnv(t)
	dir := e.Cfg.StateDir
	rs := e.BackupJob(context.Background())
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, "state.json")); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("a job run wrote state.json: %v", err)
	}
	js, err := ReadJobState(dir)
	if err != nil {
		t.Fatal(err)
	}
	if r := js["j1"]["example.test"]["files"]["backup"]; !r.OK || r.Job != "j1" || r.Snapshot == "" {
		t.Errorf("files: %+v", r)
	}
	if r := js["j1"]["example.test"]["db:example_wp"]["backup"]; !r.OK {
		t.Errorf("db: %+v", r)
	}
	if fi, err := os.Stat(filepath.Join(dir, JobStateFile)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("state-jobs.json: %v %v", fi, err)
	}
	copies, err := ReadJobCopies(dir)
	if err != nil || len(copies) != 1 || !copies["j1"]["example.test"].Equal(e.Now()) || len(copies["j1"]) != 1 {
		t.Errorf("jobs-copied.json: %+v %v", copies, err)
	}
	if fi, err := os.Stat(filepath.Join(dir, JobCopiesFile)); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("jobs-copied.json: %v %v", fi, err)
	}

	// A later 0.3.0 result goes to state.json only, byte for byte as 0.3.0
	// wrote it, and leaves state-jobs.json as it was.
	before, _ := os.ReadFile(filepath.Join(dir, JobStateFile))
	r := Result{Subscription: "example.test", Unit: "mail", Action: "backup", Time: e.Now().UTC(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{r}); err != nil {
		t.Fatal(err)
	}
	want := `{
  "example.test": {
    "mail": {
      "backup": {
        "subscription": "example.test",
        "unit": "mail",
        "action": "backup",
        "time": "2026-10-15T02:00:00Z",
        "ok": true,
        "snapshot": "abc"
      }
    }
  }
}`
	if b, _ := os.ReadFile(filepath.Join(dir, "state.json")); string(b) != want {
		t.Errorf("state.json:\n%s\nwant\n%s", b, want)
	}
	if after, _ := os.ReadFile(filepath.Join(dir, JobStateFile)); string(after) != string(before) {
		t.Errorf("a 0.3.0 result changed state-jobs.json")
	}
}

// A config without jobs never creates state-jobs.json or jobs-copied.json.
func TestRecordWithoutJobsWritesNoJobState(t *testing.T) {
	e, _, _ := setup(t, "local")
	rs := e.BackupSubscription(context.Background(), mustSub(t, e, "example.test"), "")
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(e.Cfg.StateDir, JobStateFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("state-jobs.json written without jobs: %v", err)
	}
	if _, err := os.Stat(filepath.Join(e.Cfg.StateDir, JobCopiesFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("jobs-copied.json written without jobs: %v", err)
	}
	if b, _ := os.ReadFile(filepath.Join(e.Cfg.StateDir, "state.json")); strings.Contains(string(b), `"job"`) {
		t.Errorf("%s", b)
	}
}

// state-jobs.json is written under state.lock: while another process
// holds it beyond the wait, nothing is written.
func TestRecordJobResultsTakesTheStateLock(t *testing.T) {
	e, _, _ := jobEnv(t)
	saved := StateLockWait
	StateLockWait = 50 * time.Millisecond
	t.Cleanup(func() { StateLockWait = saved })
	unlock, err := LockState(e.Cfg.StateDir, StateLockWait)
	if err != nil {
		t.Fatal(err)
	}
	err = e.Record([]Result{{Job: "j1", Subscription: "example.test", Unit: "files", Action: "backup", OK: true}})
	unlock()
	if err == nil || !strings.Contains(err.Error(), "state.lock") {
		t.Fatalf("Record did not wait for state.lock: %v", err)
	}
	if _, err := os.Stat(filepath.Join(e.Cfg.StateDir, JobStateFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Fatalf("state-jobs.json written without the lock: %v", err)
	}
}

func TestReadJobStateMissingAndBroken(t *testing.T) {
	dir := t.TempDir()
	if js, err := ReadJobState(dir); err != nil || len(js) != 0 {
		t.Fatalf("%+v %v", js, err)
	}
	os.WriteFile(filepath.Join(dir, JobStateFile), []byte("{"), 0o600)
	if _, err := ReadJobState(dir); err == nil || !strings.Contains(err.Error(), JobStateFile) {
		t.Fatalf("%v", err)
	}
	if c, err := ReadJobCopies(dir); err != nil || len(c) != 0 {
		t.Fatalf("%+v %v", c, err)
	}
	os.WriteFile(filepath.Join(dir, JobCopiesFile), []byte("{"), 0o600)
	if _, err := ReadJobCopies(dir); err == nil || !strings.Contains(err.Error(), JobCopiesFile) {
		t.Fatalf("%v", err)
	}
}

// A jobs-copied.json that cannot be read counts as a recorded copy, so a
// missing repository fails rather than passing as never made.
func TestForgetJobMissingRepositoryWithABrokenCopyRecord(t *testing.T) {
	e, env, _ := jobEnv(t)
	writeKey(t, e, "example.test")
	env["FAKE_UNLOCK_EXIT"] = "10"
	os.WriteFile(filepath.Join(e.Cfg.StateDir, JobCopiesFile), []byte("{"), 0o600)
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "restic unlock: exit 10") {
		t.Fatalf("%+v", rs)
	}
}

// The job lock is per job and never waits: a second start of the same
// job finds it held, another job does not.
func TestJobLock(t *testing.T) {
	e, _, _ := jobEnv(t)
	dir := e.Cfg.StateDir
	unlock, err := JobLock(dir, "j1")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(dir, "locks", "job-j1.lock")); err != nil {
		t.Fatal(err)
	}
	if _, err := JobLock(dir, "j1"); !errors.Is(err, ErrJobRunning) {
		t.Fatalf("second take: %v", err)
	}
	u2, err := JobLock(dir, "j2")
	if err != nil {
		t.Fatalf("another job: %v", err)
	}
	u2()
	unlock()
	u3, err := JobLock(dir, "j1")
	if err != nil {
		t.Fatalf("after release: %v", err)
	}
	u3()
	if _, err := JobLock(dir, "../x"); err == nil {
		t.Fatal("a job id that is not one was taken")
	}
}

// A job covers subscriptions outside the 0.3.0 scope (features []) and
// gives them a key, at the job's destination. The 0.3.0 forget then finds
// a key but no repository at the subscription's 0.3.0 destination: for a
// subscription that 0.3.0 does not cover and never recorded in
// state.json, that is the note JobDestinationNote, with no forget or
// prune run there (only the unlock, which finds no repository), never a
// failure. Its check has no unit to check and runs nothing. A
// subscription 0.3.0 covers keeps the 0.3.0 failure
// (TestMissing030RepositoryFailsAlthoughAJobCoversIt).
func TestJobRunLeavesThe030ForgetAndCheckAlone(t *testing.T) {
	e, env, log := jobEnv(t)
	third := &e.Inv.Subscriptions[2]
	third.Features = []string{}
	third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	rs := e.BackupJob(context.Background())
	if len(rs) != 4 || rs[2].Subscription != "third.example.test" || rs[2].Snapshot == "" {
		t.Fatalf("%+v", rs)
	}
	// Only the job's repositories (at "other") exist; every 0.3.0
	// repository (at "d") is missing, which restic's unlock answers with
	// exit 10 (the repository does not exist).
	env["FAKE_UNLOCK_EXIT"] = "10"
	before := len(logLines(log()))
	e.Job = nil
	rs = e.ForgetAll(context.Background(), []inventory.Subscription{e.Inv.Subscriptions[2]})
	if len(rs) != 1 || !rs[0].OK || rs[0].Error != "" || rs[0].Note != JobDestinationNote {
		t.Fatalf("forget: %+v", rs)
	}
	c := e.Check(context.Background(), e.Inv.Subscriptions[2], "")
	if !c.OK || c.Error != "" || c.Note != noUnits {
		t.Fatalf("check: %+v", c)
	}
	for _, l := range logLines(log())[before:] {
		if l != "unlock" {
			t.Errorf("ran %q on a missing 0.3.0 repository", l)
		}
	}
	if repos := repoEnv(env); !strings.Contains(repos, "RESTIC_REPOSITORY=/repo/third.example.test\n") {
		t.Errorf("the 0.3.0 repository was not looked at:\n%s", repos)
	}
}

// When the 0.3.0 repository exists, the 0.3.0 forget of a subscription
// without units still thins it, and check still checks it.
func TestJobRunKeepsThe030ForgetWhenItsRepositoryExists(t *testing.T) {
	e, _, log := jobEnv(t)
	third := &e.Inv.Subscriptions[2]
	third.Features = []string{}
	third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	e.BackupJob(context.Background())
	before := len(logLines(log()))
	e.Job = nil
	r := e.Forget(context.Background(), e.Inv.Subscriptions[2])
	if !r.OK || r.Note != NoUnitsRetentionNote {
		t.Fatalf("forget: %+v", r)
	}
	c := e.Check(context.Background(), e.Inv.Subscriptions[0], "")
	if !c.OK || c.Note != "" {
		t.Fatalf("check: %+v", c)
	}
	got := strings.Join(logLines(log())[before:], "\n")
	if !strings.Contains(got, "unlock\nforget --group-by tags") || !strings.Contains(got, "\ncheck") {
		t.Errorf("%s", got)
	}
}

// On a server with jobs, a missing repository is a note only for a
// subscription whose copies are at a job's other destination. One that no
// job covers (third.example.test), or whose job writes to its own
// destination (other.example.test, j2 at "d"), keeps 0.3.0: restic's exit
// 10 on the unlock fails forget and check.
func TestMissingRepositoryFailsWithoutAJobElsewhere(t *testing.T) {
	e, env, _ := jobEnv(t)
	e.Job = nil
	env["FAKE_UNLOCK_EXIT"] = "10"
	for _, name := range []string{"other.example.test", "third.example.test"} {
		sub := mustSub(t, e, name)
		if err := os.WriteFile(filepath.Join(e.Cfg.KeysDir, sub.Name+".key"), []byte("k\n"), 0o600); err != nil {
			t.Fatal(err)
		}
		for _, r := range []Result{e.Forget(context.Background(), sub), e.Check(context.Background(), sub, "")} {
			if r.OK || !strings.Contains(r.Error, "restic unlock: exit 10") || r.Note != "" {
				t.Errorf("%s: %+v", name, r)
			}
		}
	}
	// A job naming an id that is not in the config does not count.
	sub := mustSub(t, e, "third.example.test")
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j9"}}
	if r := e.Forget(context.Background(), sub); r.OK {
		t.Errorf("unknown job: %+v", r)
	}
}

// forget --job j1 thins only j1's copies made by this server, in each
// subscription's repository at the job's destination: --tag job:j1 and
// --host, with the subscription's own retention for j1 when the
// inventory gives one (10000 of each included), else the job's Keep. A
// subscription j1 does not cover is not touched.
func TestForgetJobUsesItsFiltersAndEachSubscriptionsKeep(t *testing.T) {
	e, env, log := jobEnv(t)
	e.Job.Keep = config.Keep{Hourly: 6, Daily: 7, Weekly: 4, Monthly: 3, Last: 1}
	everything := config.Retention{Hourly: 10000, Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	e.Inv.Subscriptions[1].Jobs = append(e.Inv.Subscriptions[1].Jobs, inventory.SubscriptionJob{ID: "j1", Retention: &config.Retention{Daily: 3}})
	e.Inv.Subscriptions[2].Jobs = []inventory.SubscriptionJob{{ID: "j1", Retention: &everything}}
	for _, s := range []string{"example.test", "other.example.test", "third.example.test"} {
		writeKey(t, e, s)
	}
	rs := e.ForgetJob(context.Background())
	if len(rs) != 3 {
		t.Fatalf("%+v", rs)
	}
	for i, name := range []string{"example.test", "other.example.test", "third.example.test"} {
		if r := rs[i]; !r.OK || r.Error != "" || r.Note != "" || r.Subscription != name || r.Action != "forget" || r.Job != "j1" || r.Unit != "" {
			t.Errorf("%d: %+v", i, r)
		}
	}
	got := strings.Join(logLines(log()), "\n")
	want := strings.Join([]string{
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-hourly 6 --keep-daily 7 --keep-weekly 4 --keep-monthly 3 --keep-last 1 --keep-tag archive --prune",
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 3 --keep-weekly 0 --keep-monthly 0 --keep-tag archive --prune",
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-hourly 10000 --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --prune",
	}, "\n")
	if got != want {
		t.Errorf("ran\n%s\nwant\n%s", got, want)
	}
	repos := repoEnv(env)
	for _, s := range []string{"example.test", "other.example.test", "third.example.test"} {
		if !strings.Contains(repos, "RESTIC_REPOSITORY=/other/"+s+"\n") {
			t.Errorf("%s not at the job's destination:\n%s", s, repos)
		}
	}
	if strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("a 0.3.0 repository was touched:\n%s", repos)
	}
	if strings.Contains(log(), "relical-job") {
		t.Errorf("a job's forget keeps relical-job, so it would keep everything:\n%s", log())
	}
}

// A job with Keep everything (archive) thins nothing: its forget runs no
// restic at all (no unlock, no forget, no prune) for any subscription it
// covers, with or without a key, and each result is OK with the note
// KeepEverythingNote. A subscription's own retention for the job in the
// inventory never makes it thin: not the extension's
// Inventory::KEEP_EVERYTHING (10000 of daily, weekly, monthly and last),
// not 10000 of each with hourly, not a retention that would thin.
func TestForgetJobKeepEverythingRunsNoRestic(t *testing.T) {
	e, env, log := jobEnv(t)
	e.Job.Keep = config.Keep{Everything: true}
	extension := config.Retention{Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	all := config.Retention{Hourly: 10000, Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	e.Inv.Subscriptions[1].Jobs = append(e.Inv.Subscriptions[1].Jobs, inventory.SubscriptionJob{ID: "j1", Retention: &extension})
	e.Inv.Subscriptions[2].Jobs = []inventory.SubscriptionJob{{ID: "j1", Retention: &all}}
	fourth := e.Inv.Subscriptions[2]
	fourth.Name = "fourth.example.test"
	fourth.Jobs = []inventory.SubscriptionJob{{ID: "j1", Retention: &config.Retention{Last: 1}}}
	e.Inv.Subscriptions = append(e.Inv.Subscriptions, fourth)
	// Keys for all but third.example.test; a missing repository would
	// otherwise show as an unlock.
	for _, s := range []string{"example.test", "other.example.test", "fourth.example.test"} {
		writeKey(t, e, s)
	}
	env["FAKE_UNLOCK_EXIT"] = "10"
	names := []string{"example.test", "other.example.test", "third.example.test", "fourth.example.test"}
	for _, s := range e.JobSubscriptions() {
		if keep, thins := e.JobRetentionFor(s); thins || keep != (config.Retention{}) {
			t.Errorf("%s: JobRetentionFor = %+v, %v", s.Name, keep, thins)
		}
	}
	rs := e.ForgetJob(context.Background())
	if len(rs) != len(names) {
		t.Fatalf("%+v", rs)
	}
	for i, name := range names {
		if r := rs[i]; !r.OK || r.Error != "" || r.Note != KeepEverythingNote || r.Subscription != name || r.Action != "forget" || r.Job != "j1" || r.Unit != "" {
			t.Errorf("%d: %+v", i, r)
		}
	}
	if log() != "" {
		t.Errorf("a Keep everything job ran restic:\n%s", log())
	}
	if repos := repoEnv(env); repos != "" {
		t.Errorf("a repository was opened:\n%s", repos)
	}
}

// The forget of a Keep everything job contacts no destination, so a
// breaker that has given up on the job's destination does not turn it
// into a failure: every covered subscription still gets its OK result
// with KeepEverythingNote, each one passed to Progress (which records
// it), and the breaker is left as it was.
func TestForgetJobKeepEverythingWithTheBreakerOpen(t *testing.T) {
	e, _, log := jobEnv(t)
	e.Job.Keep = config.Keep{Everything: true}
	e.Breaker = NewBreaker()
	e.Breaker.fails[e.Job.Destination] = BreakerTrips
	e.Breaker.last[e.Job.Destination] = "connection refused"
	var progressed []Result
	e.Progress = func(rs []Result) { progressed = append(progressed, rs...) }
	subs := e.JobSubscriptions()
	if len(subs) == 0 {
		t.Fatal("the job covers no subscription")
	}
	rs := e.ForgetJob(context.Background())
	if len(rs) != len(subs) {
		t.Fatalf("%+v", rs)
	}
	for i, s := range subs {
		if r := rs[i]; !r.OK || r.Error != "" || r.Note != KeepEverythingNote || r.Subscription != s.Name || r.Action != "forget" || r.Job != e.Job.ID {
			t.Errorf("%d: %+v", i, r)
		}
	}
	if len(progressed) != len(rs) {
		t.Errorf("Progress got %d results, want %d: %+v", len(progressed), len(rs), progressed)
	}
	if _, open := e.Breaker.open(e.Job.Destination); !open || e.Breaker.fails[e.Job.Destination] != BreakerTrips {
		t.Errorf("the breaker changed: %+v", e.Breaker)
	}
	if log() != "" {
		t.Errorf("a Keep everything job ran restic:\n%s", log())
	}
}

// JobRetentionFor of a job with a Keep table thins: to the
// subscription's own retention for the job when the inventory gives one,
// else to the job's Keep table.
func TestJobRetentionForAKeepTable(t *testing.T) {
	e, _, _ := jobEnv(t)
	e.Job.Keep = config.Keep{Hourly: 24, Daily: 7}
	sub := mustSub(t, e, "example.test")
	if keep, thins := e.JobRetentionFor(sub); !thins || keep != (config.Retention{Hourly: 24, Daily: 7}) {
		t.Errorf("%+v %v", keep, thins)
	}
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1", Retention: &config.Retention{Daily: 3}}}
	if keep, thins := e.JobRetentionFor(sub); !thins || keep != (config.Retention{Daily: 3}) {
		t.Errorf("%+v %v", keep, thins)
	}
}

// On a server with a Keep everything job, the 0.3.0 forget runs exactly
// the 0.3.0 arguments (with --keep-tag relical-job, as since S1-C3), so
// it never thins that job's copies either.
func TestThe030ForgetBesideAKeepEverythingJob(t *testing.T) {
	e, _, log := jobEnv(t)
	e.Cfg.Jobs[0].Keep = config.Keep{Everything: true}
	e.Job = nil
	sub := mustSub(t, e, "other.example.test")
	writeKey(t, e, sub.Name)
	if r := e.Forget(context.Background(), sub); !r.OK {
		t.Fatalf("%+v", r)
	}
	if got := strings.Join(logLines(log()), "\n"); got != "unlock\nforget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune" {
		t.Errorf("%s", got)
	}
}

// j2's forget filters on job:j2 and touches only the subscription j2
// covers, at j2's destination.
func TestForgetJobOfAnotherJob(t *testing.T) {
	e, env, log := jobEnv(t)
	j2 := e.Cfg.Jobs[1]
	e.Job = &j2
	writeKey(t, e, "example.test")
	writeKey(t, e, "other.example.test")
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Subscription != "other.example.test" || rs[0].Job != "j2" {
		t.Fatalf("%+v", rs)
	}
	if got := strings.Join(logLines(log()), "\n"); got != "unlock\nforget --tag job:j2 --host host.example.test --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune" {
		t.Errorf("%s", got)
	}
	if repos := repoEnv(env); !strings.Contains(repos, "RESTIC_REPOSITORY=/repo/other.example.test\n") || strings.Contains(repos, "/other/") || strings.Contains(repos, "/repo/example.test") {
		t.Errorf("%s", repos)
	}
}

// A covered subscription without a key was never backed up by anything:
// a note, and no restic. A run without a job forgets nothing.
func TestForgetJobWithoutAKey(t *testing.T) {
	e, _, log := jobEnv(t)
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Note != NoRepositoryNote || log() != "" {
		t.Fatalf("%+v\n%s", rs, log())
	}
	e.Job = nil
	if rs := e.ForgetJob(context.Background()); len(rs) != 0 || log() != "" {
		t.Fatalf("%+v", rs)
	}
}

// The subscription's key may be its 0.3.0 one, so a key alone does not
// mean a repository at the job's destination. restic's exit 10 on the
// unlock (no repository there) is the note NoRepositoryNote while the
// job has never recorded a copy of the subscription, and fails once it
// has: then the job's repository is lost or unreachable.
func TestForgetJobMissingRepository(t *testing.T) {
	e, env, log := jobEnv(t)
	writeKey(t, e, "example.test")
	env["FAKE_UNLOCK_EXIT"] = "10"
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Note != NoRepositoryNote || rs[0].Error != "" {
		t.Fatalf("%+v", rs)
	}
	if got := strings.Join(logLines(log()), "\n"); got != "unlock" {
		t.Errorf("ran %s", got)
	}
	// Another job's copy, or a failed backup, does not count.
	failedRun := Result{Job: "j1", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), Error: "x"}
	j2copy := Result{Job: "j2", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{failedRun, j2copy}); err != nil {
		t.Fatal(err)
	}
	if rs := e.ForgetJob(context.Background()); len(rs) != 1 || !rs[0].OK || rs[0].Note != NoRepositoryNote {
		t.Fatalf("%+v", rs)
	}
	copied := Result{Job: "j1", Subscription: "example.test", Unit: DBTag, Database: "example_wp", Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{copied}); err != nil {
		t.Fatal(err)
	}
	rs = e.ForgetJob(context.Background())
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "restic unlock: exit 10") {
		t.Fatalf("%+v", rs)
	}
	// Any other unlock error fails, and forget is never reached.
	env["FAKE_UNLOCK_EXIT"] = "1"
	if rs := e.ForgetJob(context.Background()); len(rs) != 1 || rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if strings.Contains(log(), "forget") {
		t.Errorf("%s", log())
	}
}

// state-jobs.json keeps only the last result of each action, so a failed
// backup overwrites the result that held the job's copy. The copy still
// counts: once the job has recorded a copy of the subscription, exit 10
// on the unlock fails, however its later backups went, and a 0.3.0
// result or another job's failure does not clear it.
func TestForgetJobMissingRepositoryAfterAFailedBackup(t *testing.T) {
	e, env, _ := jobEnv(t)
	writeKey(t, e, "example.test")
	env["FAKE_UNLOCK_EXIT"] = "10"
	copied := Result{Job: "j1", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), OK: true, Snapshot: "abc"}
	if err := e.Record([]Result{copied}); err != nil {
		t.Fatal(err)
	}
	failedRun := Result{Job: "j1", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), Error: "restic backup: exit 1"}
	plain := Result{Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), Error: "x"}
	other := Result{Job: "j2", Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: e.Now(), Error: "x"}
	if err := e.Record([]Result{failedRun, plain, other}); err != nil {
		t.Fatal(err)
	}
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil || js["j1"]["example.test"][FilesTag]["backup"].Snapshot != "" {
		t.Fatalf("the failed backup is not the last result: %+v %v", js, err)
	}
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || rs[0].OK || rs[0].Note != "" || !strings.Contains(rs[0].Error, "restic unlock: exit 10") {
		t.Fatalf("a lost repository was reported as: %+v", rs)
	}
	// The record of the copy is the job's and the subscription's own.
	if !e.jobHasCopied(inventory.Subscription{Name: "example.test"}) || e.jobHasCopied(inventory.Subscription{Name: "other.example.test"}) {
		t.Errorf("jobHasCopied is not per subscription")
	}
	j2 := e.Cfg.Jobs[1]
	e.Job = &j2
	if e.jobHasCopied(inventory.Subscription{Name: "example.test"}) {
		t.Errorf("j1's copy counts for j2")
	}
}

// The guards hold in the job's forget: a retention that keeps nothing,
// or no server id to filter on, fails without running restic.
func TestForgetJobGuards(t *testing.T) {
	e, _, log := jobEnv(t)
	writeKey(t, e, "example.test")
	e.Job.Keep = config.Keep{}
	if rs := e.ForgetJob(context.Background()); len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "keep at least one") {
		t.Fatalf("%+v", rs)
	}
	e.Job.Keep = config.Keep{Daily: 1}
	e.Cfg.ServerID = ""
	if rs := e.ForgetJob(context.Background()); len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "host") {
		t.Fatalf("%+v", rs)
	}
	if strings.Contains(log(), "forget") {
		t.Errorf("forget ran:\n%s", log())
	}
}

// A destination that prunes on its own host gets the note with the
// job's forget, as for the 0.3.0 forget, and nothing runs here.
func TestForgetJobRemotePrune(t *testing.T) {
	e, _, log := jobEnv(t)
	writeKey(t, e, "example.test")
	e.Cfg.Destinations["other"] = config.Destination{Repository: "/other/{subscription}", Prune: "remote"}
	rs := e.ForgetJob(context.Background())
	want := "pruning runs on the destination host (prune: remote); it must run, for the repository /other/example.test: restic forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune"
	if len(rs) != 1 || !rs[0].OK || rs[0].Note != want || log() != "" {
		t.Fatalf("%+v\n%s", rs, log())
	}
}
