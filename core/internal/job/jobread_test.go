package job

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"

	// The zone of the next-run tests is read from the Go zone database,
	// so they do not depend on the machine's.
	_ "time/tzdata"
)

// mixedSnapshots are a repository's snapshots of a 0.3.0 run, of job j1
// and of job j2, the newest last. The fake restic prints them whatever
// --tag it is given, so the tests see what the core itself keeps.
const mixedSnapshots = `[` +
	`{"id":"1111111111111111111111111111111111111111111111111111111111111111","time":"2026-10-20T02:00:00Z","hostname":"h","tags":["files"]},` +
	`{"id":"2222222222222222222222222222222222222222222222222222222222222222","time":"2026-10-21T02:00:00Z","hostname":"h","tags":["files","job:j1","relical-job"]},` +
	`{"id":"3333333333333333333333333333333333333333333333333333333333333333","time":"2026-10-22T02:00:00Z","hostname":"h","tags":["files"]},` +
	`{"id":"4444444444444444444444444444444444444444444444444444444444444444","time":"2026-10-23T02:00:00Z","hostname":"h","tags":["files","job:j2","relical-job"]}]`

func ids(snaps []restic.Snapshot) string {
	var out []string
	for _, s := range snaps {
		out = append(out, s.ID[:1])
	}
	return strings.Join(out, ",")
}

// In a job's run, Snapshots asks restic for the unit's tag and the job's
// together, at the job's destination, and keeps only that job's copies.
func TestSnapshotsOfAJobAreOnlyItsOwn(t *testing.T) {
	e, env, log := jobEnv(t)
	os.WriteFile(env["FAKE_SNAPSHOTS_OUT"], []byte(mixedSnapshots), 0o600)
	writeKey(t, e, "example.test")
	r, _, err := e.Runner(mustSub(t, e, "example.test"))
	if err != nil {
		t.Fatal(err)
	}
	snaps, err := e.Snapshots(context.Background(), r, FilesTag)
	if err != nil || ids(snaps) != "2" {
		t.Fatalf("%v %v", ids(snaps), err)
	}
	if !strings.Contains(log(), "snapshots --json --tag files,job:j1\n") {
		t.Errorf("restic args:\n%s", log())
	}
	if !strings.Contains(repoEnv(env), "RESTIC_REPOSITORY=/other/example.test\n") {
		t.Errorf("not the job's destination:\n%s", repoEnv(env))
	}
	// Without a unit: the job's tag alone.
	if snaps, err := e.Snapshots(context.Background(), r, ""); err != nil || ids(snaps) != "2" {
		t.Fatalf("%v %v", ids(snaps), err)
	}
	if !strings.Contains(log(), "snapshots --json --tag job:j1\n") {
		t.Errorf("restic args:\n%s", log())
	}
}

// Without a job, Snapshots leaves out every job's copies, so a 0.3.0
// screen lists what it listed before jobs; restic gets the 0.3.0
// arguments.
func TestSnapshotsWithoutAJobLeaveOutJobCopies(t *testing.T) {
	e, env, log := setup(t, "local")
	os.WriteFile(env["FAKE_SNAPSHOTS_OUT"], []byte(mixedSnapshots), 0o600)
	writeKey(t, e, "example.test")
	r, _, err := e.Runner(mustSub(t, e, "example.test"))
	if err != nil {
		t.Fatal(err)
	}
	snaps, err := e.Snapshots(context.Background(), r, FilesTag)
	if err != nil || ids(snaps) != "1,3" {
		t.Fatalf("%v %v", ids(snaps), err)
	}
	if !strings.Contains(log(), "snapshots --json --tag files\n") {
		t.Errorf("restic args:\n%s", log())
	}
	os.WriteFile(env["FAKE_SNAPSHOTS_OUT"], []byte(`[]`), 0o600)
	snaps, err = e.Snapshots(context.Background(), r, "")
	if b, _ := json.Marshal(snaps); err != nil || string(b) != "[]" {
		t.Errorf("%s %v", b, err)
	}
}

func writeKey(t *testing.T, e Env, sub string) {
	t.Helper()
	if err := os.WriteFile(e.Cfg.KeysDir+"/"+sub+".key", []byte("k\n"), 0o600); err != nil {
		t.Fatal(err)
	}
}

// The jobs part of the report: one entry per job in the configuration's
// order, from state-jobs.json, with the rows of the subscriptions and
// units the job covers now.
func TestBuildJobReport(t *testing.T) {
	now := time.Date(2026, 11, 11, 6, 0, 0, 0, time.UTC)
	at := func(h int) time.Time { return time.Date(2026, 11, 11, h, 0, 0, 0, time.UTC) }
	e, _, _ := jobEnv(t)
	jobs := append(e.Cfg.Jobs, config.Job{ID: "j3", Name: "Not run yet", Sources: []string{"files"}})
	js := JobState{
		"j1": {"example.test": {
			"files":         {"backup": {Subscription: "example.test", Unit: "files", Action: "backup", Time: at(2), OK: true, Job: "j1"}},
			"db:example_wp": {"backup": {Subscription: "example.test", Unit: "db", Database: "example_wp", Action: "backup", Time: at(3), Error: "mysqldump: exit 2", Job: "j1"}},
			// A database the subscription no longer has, and a forget
			// result: neither is a row.
			"db:gone":    {"backup": {Subscription: "example.test", Unit: "db", Database: "gone", Action: "backup", Time: at(1), Error: "x", Job: "j1"}},
			"repository": {"forget": {Subscription: "example.test", Action: "forget", Time: at(4), OK: true, Job: "j1"}},
		},
			// A subscription j1 no longer covers.
			"third.example.test": {"files": {"backup": {Subscription: "third.example.test", Unit: "files", Action: "backup", Time: at(2), Error: "x", Job: "j1"}}},
		},
		"j2": {"other.example.test": {"files": {"backup": {Subscription: "other.example.test", Unit: "files", Action: "backup", Time: at(2).Add(-72 * time.Hour), OK: true, Job: "j2"}}}},
	}
	inv := e.Inv
	got := BuildJobReport(jobs, js, nil, &inv, now, JobSchedule{Loc: time.UTC, Now: now})
	s := func(v string) *string { return &v }
	want := []ReportJob{
		{Job: "j1", Name: "Website backup", Enabled: true, OK: false, Subscriptions: 1, Failed: 1, LastRun: s("2026-11-11T03:00:00Z"), LastSuccess: s("2026-11-11T02:00:00Z"),
			Rows: []ReportJobRow{
				{Subscription: "example.test", Unit: "db:example_wp", OK: false, Time: "2026-11-11T03:00:00Z", Error: "mysqldump: exit 2"},
				{Subscription: "example.test", Unit: "files", OK: true, Time: "2026-11-11T02:00:00Z"},
			},
			Parts: []ReportJobPart{{Part: "files", OK: 1}, {Part: "db", Failed: 1}}},
		{Job: "j2", Name: "Other", Enabled: true, OK: true, Subscriptions: 1, LastRun: s("2026-11-08T02:00:00Z"), LastSuccess: s("2026-11-08T02:00:00Z"),
			Rows:    []ReportJobRow{{Subscription: "other.example.test", Unit: "files", OK: true, Time: "2026-11-08T02:00:00Z"}},
			Parts:   []ReportJobPart{{Part: "files", OK: 1}},
			Warning: "the newest good backup (2026-11-08T02:00:00Z) is older than 48 hours"},
		{Job: "j3", Name: "Not run yet", Rows: []ReportJobRow{}, Parts: []ReportJobPart{}, Warning: "never run"},
	}
	if !reflect.DeepEqual(got, want) {
		a, _ := json.MarshalIndent(got, "", " ")
		b, _ := json.MarshalIndent(want, "", " ")
		t.Errorf("got\n%s\nwant\n%s", a, b)
	}
	// Without an inventory every row of the state is reported.
	if got := BuildJobReport(jobs[:1], js, nil, nil, now, JobSchedule{Loc: time.UTC, Now: now}); len(got[0].Rows) != 4 || got[0].Subscriptions != 2 {
		t.Errorf("%+v", got)
	}
	// A job whose only rows failed has no good backup.
	failed := JobState{"j1": {"example.test": {"files": {"backup": {Time: at(2), Error: "x"}}}}}
	if got := BuildJobReport(jobs[:1], failed, nil, &inv, now, JobSchedule{Loc: time.UTC, Now: now}); got[0].Warning != "no good backup yet" || got[0].LastSuccess != nil || got[0].OK {
		t.Errorf("%+v", got)
	}
	// An unreadable state-jobs.json is each job's warning, never an error.
	got = BuildJobReport(jobs[:1], nil, errors.New("state-jobs.json: bad"), &inv, now, JobSchedule{Loc: time.UTC, Now: now})
	if len(got) != 1 || len(got[0].Rows) != 0 || got[0].Warning != "the results of job runs cannot be read: state-jobs.json: bad" {
		t.Errorf("%+v", got)
	}
}

// A subscription the job covers that has no databases gives its db row
// under db, as a 0.3.0 run's does.
func TestJobUnitsWithoutDatabases(t *testing.T) {
	j := config.Job{ID: "j1", Sources: []string{"files", "db"}}
	inv := &inventory.Inventory{Subscriptions: []inventory.Subscription{{Name: "example.test", Jobs: []inventory.SubscriptionJob{{ID: "j1"}}}, {Name: "other.example.test"}}}
	want := map[string]map[string]bool{"example.test": {"repository": true, "files": true, "db": true}}
	if got := jobUnits(j, inv); !reflect.DeepEqual(got, want) {
		t.Errorf("%v", got)
	}
}

// scheduledJob is a job on Runs r counting from since, on or off.
func scheduledJob(id string, r config.Runs, since time.Time, on bool) config.Job {
	return config.Job{ID: id, Name: "Job " + id, Sources: []string{"files"}, Runs: &r, RunsSince: since.UTC().Format(time.RFC3339), Enabled: on}
}

// nextOf is a job's enabled, next_run and next_run_local in the report,
// as one string ("on 2026-...Z 2026-...+01:00", "off - -").
func nextOf(r ReportJob) string {
	str := func(p *string) string {
		if p == nil {
			return "-"
		}
		return *p
	}
	on := "off"
	if r.Enabled {
		on = "on"
	}
	return fmt.Sprintf("%s %s %s", on, str(r.NextRun), str(r.NextRunLocal))
}

// Each job of the report says whether it is on and when it runs next:
// the slot backup --due starts it for (a slot due and not yet started),
// else the first slot after the later of its since in jobs-due.json,
// its runs_since and the present; nothing for a job that is off or has
// no Runs. next_run is in UTC, next_run_local the same instant in the
// zone of the Runs with its offset. It reads only the config and
// jobs-due.json.
func TestJobReportNextRun(t *testing.T) {
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	utc := func(d, h, m int) time.Time { return time.Date(2026, 11, d, h, m, 0, 0, time.UTC) }
	hourly := config.Runs{Every: config.RunsHours, Hours: 1, Minute: 15}
	daily := config.Runs{Every: config.RunsDaily, At: "01:00"}
	now := utc(12, 10, 20)
	noRuns := config.Job{ID: "j9", Name: "No runs", Sources: []string{"files"}, Enabled: true}
	for _, c := range []struct {
		name string
		job  config.Job
		dues JobDues
		loc  *time.Location
		now  time.Time
		want string
	}{
		{"off", scheduledJob("j1", hourly, utc(1, 0, 0), false), nil, time.UTC, now, "off - -"},
		{"on without Runs", noRuns, nil, time.UTC, now, "on - -"},
		{"served: the next slot", scheduledJob("j1", hourly, utc(1, 0, 0), true), JobDues{"j1": {Since: utc(12, 10, 15)}}, time.UTC, now,
			"on 2026-11-12T11:15:00Z 2026-11-12T11:15:00Z"},
		{"fell due and not started: that slot", scheduledJob("j1", hourly, utc(1, 0, 0), true), JobDues{"j1": {Since: utc(12, 9, 15)}}, time.UTC, now,
			"on 2026-11-12T10:15:00Z 2026-11-12T10:15:00Z"},
		{"missed several slots: the one backup --due starts", scheduledJob("j1", hourly, utc(1, 0, 0), true), JobDues{"j1": {Since: utc(12, 6, 15)}}, time.UTC, now,
			"on 2026-11-12T10:15:00Z 2026-11-12T10:15:00Z"},
		{"no entry: counts from runs_since", scheduledJob("j1", hourly, utc(12, 10, 16), true), nil, time.UTC, now,
			"on 2026-11-12T11:15:00Z 2026-11-12T11:15:00Z"},
		{"saved two minutes before its slot: that slot", scheduledJob("j1", hourly, utc(12, 11, 13), true), JobDues{"j1": {Since: utc(12, 10, 15)}}, time.UTC, utc(12, 11, 13),
			"on 2026-11-12T11:15:00Z 2026-11-12T11:15:00Z"},
		{"runs_since later than its since", scheduledJob("j1", hourly, utc(12, 10, 18), true), JobDues{"j1": {Since: utc(12, 8, 15)}}, time.UTC, now,
			"on 2026-11-12T11:15:00Z 2026-11-12T11:15:00Z"},
		{"another job's entry is not its own", scheduledJob("j1", hourly, utc(12, 10, 16), true), JobDues{"j2": {Since: utc(12, 6, 15)}}, time.UTC, now,
			"on 2026-11-12T11:15:00Z 2026-11-12T11:15:00Z"},
		// In a zone other than UTC, next_run_local is the slot's wall
		// time with the zone's offset; next_run the same instant in UTC.
		{"daily at 01:00 in Berlin, served", scheduledJob("j3", daily, utc(1, 0, 0), true), JobDues{"j3": {Since: utc(12, 0, 0)}}, berlin, now,
			"on 2026-11-13T00:00:00Z 2026-11-13T01:00:00+01:00"},
		{"daily at 01:00 in Berlin, due", scheduledJob("j3", daily, utc(1, 0, 0), true), JobDues{"j3": {Since: utc(11, 0, 0)}}, berlin, now,
			"on 2026-11-12T00:00:00Z 2026-11-12T01:00:00+01:00"},
		{"daily at 01:00 in Berlin, in summer time", scheduledJob("j3", daily, time.Date(2026, 7, 1, 0, 0, 0, 0, time.UTC), true), nil, berlin, time.Date(2026, 7, 1, 12, 0, 0, 0, time.UTC),
			"on 2026-07-01T23:00:00Z 2026-07-02T01:00:00+02:00"},
	} {
		got := BuildJobReport([]config.Job{c.job}, JobState{}, nil, nil, c.now, JobSchedule{Dues: c.dues, Loc: c.loc, Now: c.now})
		if len(got) != 1 || nextOf(got[0]) != c.want {
			t.Errorf("%s: got %q, want %q (%+v)", c.name, nextOf(got[0]), c.want, got)
		}
		if got[0].Warning != "never run" {
			t.Errorf("%s: warning %q", c.name, got[0].Warning)
		}
	}
}

// The next run is worked out also when state-jobs.json cannot be read,
// and a jobs-due.json that cannot be read leaves every next run null and
// is named in the warning of each job that is on with Runs, after the
// warning it has anyway; a job that is off or has no Runs needs no
// jobs-due.json and keeps its own warning.
func TestJobReportNextRunWhenAFileCannotBeRead(t *testing.T) {
	now := time.Date(2026, 11, 12, 10, 20, 0, 0, time.UTC)
	hourly := config.Runs{Every: config.RunsHours, Hours: 1, Minute: 15}
	on := scheduledJob("j1", hourly, now.Add(-time.Hour), true)
	off := scheduledJob("j2", hourly, now.Add(-time.Hour), false)
	got := BuildJobReport([]config.Job{on}, nil, errors.New("state-jobs.json: bad"), nil, now, JobSchedule{Loc: time.UTC, Now: now})
	if nextOf(got[0]) != "on 2026-11-12T10:15:00Z 2026-11-12T10:15:00Z" || got[0].Warning != "the results of job runs cannot be read: state-jobs.json: bad" {
		t.Errorf("state-jobs.json unreadable: %q %+v", nextOf(got[0]), got[0])
	}
	dir := t.TempDir()
	os.Mkdir(dir+"/"+JobDueFile, 0o700)
	_, readErr := ReadJobDues(dir)
	os.Remove(dir + "/" + JobDueFile)
	os.WriteFile(dir+"/"+JobDueFile, []byte("{"), 0o600)
	_, parseErr := ReadJobDues(dir)
	if readErr == nil || parseErr == nil {
		t.Fatalf("%v %v", readErr, parseErr)
	}
	for _, err := range []error{readErr, parseErr} {
		got := BuildJobReport([]config.Job{on, off}, JobState{}, nil, nil, now, JobSchedule{DuesErr: err, Loc: time.UTC, Now: now})
		if nextOf(got[0]) != "on - -" || got[0].Warning != "never run; the next run cannot be worked out: "+err.Error() || !strings.Contains(got[0].Warning, JobDueFile) {
			t.Errorf("%v: %q %q", err, nextOf(got[0]), got[0].Warning)
		}
		if nextOf(got[1]) != "off - -" || got[1].Warning != "never run" {
			t.Errorf("%v: off job: %q %q", err, nextOf(got[1]), got[1].Warning)
		}
	}
}
