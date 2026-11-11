package job

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"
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
	got := BuildJobReport(jobs, js, nil, &inv, now)
	s := func(v string) *string { return &v }
	want := []ReportJob{
		{Job: "j1", Name: "Website backup", OK: false, Subscriptions: 1, Failed: 1, LastRun: s("2026-11-11T03:00:00Z"), LastSuccess: s("2026-11-11T02:00:00Z"),
			Rows: []ReportJobRow{
				{Subscription: "example.test", Unit: "db:example_wp", OK: false, Time: "2026-11-11T03:00:00Z", Error: "mysqldump: exit 2"},
				{Subscription: "example.test", Unit: "files", OK: true, Time: "2026-11-11T02:00:00Z"},
			}},
		{Job: "j2", Name: "Other", OK: true, Subscriptions: 1, LastRun: s("2026-11-08T02:00:00Z"), LastSuccess: s("2026-11-08T02:00:00Z"),
			Rows:    []ReportJobRow{{Subscription: "other.example.test", Unit: "files", OK: true, Time: "2026-11-08T02:00:00Z"}},
			Warning: "the newest good backup (2026-11-08T02:00:00Z) is older than 48 hours"},
		{Job: "j3", Name: "Not run yet", Rows: []ReportJobRow{}, Warning: "never run"},
	}
	if !reflect.DeepEqual(got, want) {
		a, _ := json.MarshalIndent(got, "", " ")
		b, _ := json.MarshalIndent(want, "", " ")
		t.Errorf("got\n%s\nwant\n%s", a, b)
	}
	// Without an inventory every row of the state is reported.
	if got := BuildJobReport(jobs[:1], js, nil, nil, now); len(got[0].Rows) != 4 || got[0].Subscriptions != 2 {
		t.Errorf("%+v", got)
	}
	// A job whose only rows failed has no good backup.
	failed := JobState{"j1": {"example.test": {"files": {"backup": {Time: at(2), Error: "x"}}}}}
	if got := BuildJobReport(jobs[:1], failed, nil, &inv, now); got[0].Warning != "no good backup yet" || got[0].LastSuccess != nil || got[0].OK {
		t.Errorf("%+v", got)
	}
	// An unreadable state-jobs.json is each job's warning, never an error.
	got = BuildJobReport(jobs[:1], nil, errors.New("state-jobs.json: bad"), &inv, now)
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
