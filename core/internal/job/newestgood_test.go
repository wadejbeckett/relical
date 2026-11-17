package job

import (
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

const (
	snapA = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
	snapB = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
	snapC = "cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc"
)

// at17 is hour h of 17 November 2026, UTC.
func at17(h int) time.Time { return time.Date(2026, 11, 17, h, 0, 0, 0, time.UTC) }

// jobBackup is a backup result of job j for sub's unit (db:<name> for a
// database) at hour h: good with snap, failed with errText when snap is
// empty and errText is not.
func jobBackup(j, sub, unit string, h int, snap, errText string) Result {
	r := Result{Subscription: sub, Unit: unit, Action: "backup", Time: at17(h), Job: j, Snapshot: snap, OK: errText == "", Error: errText}
	if strings.HasPrefix(unit, DBTag+":") {
		r.Unit, r.Database = DBTag, strings.TrimPrefix(unit, DBTag+":")
	}
	return r
}

func record(t *testing.T, e Env, rs ...Result) JobState {
	t.Helper()
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		t.Fatal(err)
	}
	return js
}

// (a) A failure after a good backup takes "backup"; the good one stays
// under "good", and NewestGood gives it.
func TestNewestGoodSurvivesAFailure(t *testing.T) {
	e, _, _ := setup(t, "local")
	record(t, e, jobBackup("j1", "example.test", FilesTag, 2, snapA, ""))
	js := record(t, e, jobBackup("j1", "example.test", FilesTag, 3, "", "restic: exit 1"))
	acts := js["j1"]["example.test"][FilesTag]
	if b := acts["backup"]; b.OK || !b.Time.Equal(at17(3)) {
		t.Errorf("backup: %+v", b)
	}
	if g := acts[GoodAction]; !g.OK || g.Snapshot != snapA || !g.Time.Equal(at17(2)) {
		t.Errorf("good: %+v", g)
	}
	if g, ok := NewestGood(js, "j1", "example.test", FilesTag); !ok || g.Snapshot != snapA {
		t.Errorf("NewestGood: %+v %v", g, ok)
	}
}

// (b) A newer good backup replaces "good"; a good one recorded later with
// an older time does not.
func TestNewestGoodOnlyANewerOneReplaces(t *testing.T) {
	e, _, _ := setup(t, "local")
	record(t, e, jobBackup("j1", "example.test", FilesTag, 2, snapA, ""))
	js := record(t, e, jobBackup("j1", "example.test", FilesTag, 4, snapB, ""))
	if g := js["j1"]["example.test"][FilesTag][GoodAction]; g.Snapshot != snapB {
		t.Errorf("after 04:00: %+v", g)
	}
	js = record(t, e, jobBackup("j1", "example.test", FilesTag, 1, snapC, ""))
	if g := js["j1"]["example.test"][FilesTag][GoodAction]; g.Snapshot != snapB || !g.Time.Equal(at17(4)) {
		t.Errorf("after an older one: %+v", g)
	}
	// "backup" is the last result recorded, as before.
	if b := js["j1"]["example.test"][FilesTag]["backup"]; b.Snapshot != snapC {
		t.Errorf("backup: %+v", b)
	}
	if g, ok := NewestGood(js, "j1", "example.test", FilesTag); !ok || g.Snapshot != snapB {
		t.Errorf("NewestGood: %+v %v", g, ok)
	}
}

// (c) A panel-config result not tried for time keeps the good one under
// "good", and the report counts it as not tried, not as failed, in the
// part (the top-level failed still counts it).
func TestPanelConfigNotTriedTime(t *testing.T) {
	e, _, _ := setup(t, "local")
	record(t, e, jobBackup("j1", "example.test", PanelConfigTag, 2, snapA, ""))
	js := record(t, e, jobBackup("j1", "example.test", PanelConfigTag, 3, "", PanelConfigNotTriedTime))
	if g := js["j1"]["example.test"][PanelConfigTag][GoodAction]; g.Snapshot != snapA {
		t.Errorf("good: %+v", g)
	}
	if b := js["j1"]["example.test"][PanelConfigTag]["backup"]; b.OK || b.Error != PanelConfigNotTriedTime {
		t.Errorf("backup: %+v", b)
	}
	jobs := []config.Job{{ID: "j1", Name: "Website backup"}}
	now := at17(6)
	got := BuildJobReport(jobs, js, nil, nil, now, JobSchedule{Loc: time.UTC, Now: now})
	want := []ReportJobPart{{Part: PanelConfigTag, NotTriedTime: 1}}
	if !reflect.DeepEqual(got[0].Parts, want) || got[0].Failed != 1 || got[0].OK {
		t.Errorf("%+v", got[0])
	}
	if PanelConfigNotTriedTime != "Plesk configuration not tried in this run: its time ran out. It goes first in the next run." {
		t.Errorf("%q", PanelConfigNotTriedTime)
	}
}

// (d) A result that is OK with no snapshot (a subscription without
// website files, a forget) never becomes "good".
func TestNewestGoodNeedsASnapshot(t *testing.T) {
	e, _, _ := setup(t, "local")
	noFiles := jobBackup("j1", "example.test", FilesTag, 2, "", "")
	noFiles.Note = NoWebsiteFilesNote
	forget := Result{Subscription: "example.test", Action: "forget", Time: at17(3), OK: true, Job: "j1"}
	js := record(t, e, noFiles, forget)
	for _, k := range []string{FilesTag, RepositoryKey} {
		if _, ok := js["j1"]["example.test"][k][GoodAction]; ok {
			t.Errorf("%s has good: %+v", k, js["j1"]["example.test"][k])
		}
		if g, ok := NewestGood(js, "j1", "example.test", k); ok {
			t.Errorf("%s: NewestGood %+v", k, g)
		}
	}
	// A forget with a snapshot set is still no backup.
	forget.Snapshot = snapA
	js = record(t, e, forget)
	if _, ok := js["j1"]["example.test"][RepositoryKey][GoodAction]; ok {
		t.Errorf("forget became good: %+v", js["j1"]["example.test"][RepositoryKey])
	}
}

// (e) A state-jobs.json as release 4 wrote it (no "good") reads, and
// NewestGood falls back to its "backup" result when that one is good.
func TestNewestGoodReadsARelease4File(t *testing.T) {
	e, _, _ := setup(t, "local")
	old := `{"j1": {"example.test": {
    "db:example_wp": {
      "backup": {"subscription": "example.test", "unit": "db", "database": "example_wp", "action": "backup", "time": "2026-11-11T02:00:04Z", "ok": true,
        "snapshot": "5e8f0c2d4b6a19377e1c3f5a7b9d0e2f4c6a8b0d1e3f5a7c9b1d3e5f7a9c0b2d", "data_added": 2048, "seconds": 0.8, "job": "j1"}
    },
    "files": {
      "backup": {"subscription": "example.test", "unit": "files", "action": "backup", "time": "2026-11-11T02:00:00Z", "ok": false,
        "error": "restic: exit 1", "job": "j1"}
    },
    "repository": {
      "forget": {"subscription": "example.test", "action": "forget", "time": "2026-11-11T02:00:05Z", "ok": true, "job": "j1"}
    }
  }}}`
	if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, JobStateFile), []byte(old), 0o600); err != nil {
		t.Fatal(err)
	}
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		t.Fatal(err)
	}
	g, ok := NewestGood(js, "j1", "example.test", "db:example_wp")
	if !ok || g.Snapshot != "5e8f0c2d4b6a19377e1c3f5a7b9d0e2f4c6a8b0d1e3f5a7c9b1d3e5f7a9c0b2d" || !g.Time.Equal(time.Date(2026, 11, 11, 2, 0, 4, 0, time.UTC)) {
		t.Errorf("db: %+v %v", g, ok)
	}
	if g, ok := NewestGood(js, "j1", "example.test", FilesTag); ok {
		t.Errorf("failed files: %+v", g)
	}
	if g, ok := NewestGood(js, "j1", "example.test", RepositoryKey); ok {
		t.Errorf("repository: %+v", g)
	}
	// The next Record keeps the old file's results and adds "good" from
	// its own results only: the old failure stays the files' "backup".
	js = record(t, e, jobBackup("j1", "example.test", "db:example_wp", 3, snapB, ""))
	if g := js["j1"]["example.test"]["db:example_wp"][GoodAction]; g.Snapshot != snapB {
		t.Errorf("good after Record: %+v", g)
	}
	if b := js["j1"]["example.test"][FilesTag]["backup"]; b.Error != "restic: exit 1" {
		t.Errorf("files: %+v", b)
	}
	if _, ok := js["j1"]["example.test"][FilesTag][GoodAction]; ok {
		t.Errorf("files gained good")
	}
	// An older "good" than a good "backup": NewestGood gives the newer.
	js["j1"]["example.test"][FilesTag] = map[string]Result{
		"backup":   jobBackup("j1", "example.test", FilesTag, 5, snapC, ""),
		GoodAction: jobBackup("j1", "example.test", FilesTag, 2, snapA, ""),
	}
	if g, ok := NewestGood(js, "j1", "example.test", FilesTag); !ok || g.Snapshot != snapC {
		t.Errorf("newer backup: %+v %v", g, ok)
	}
}

// (f) A 0.3.0 Record (no job) writes state.json exactly as before, with
// no "good" anywhere, and NewestGood never reads it.
func TestNewestGoodLeavesStateJSONAlone(t *testing.T) {
	e, _, _ := setup(t, "local")
	server := Result{Subscription: config.ServerName, Unit: PanelConfigTag, Action: "backup", Time: at17(2), OK: true, Snapshot: snapA}
	files := Result{Subscription: "example.test", Unit: FilesTag, Action: "backup", Time: at17(2), OK: true, Snapshot: snapB}
	if err := e.Record([]Result{server, files}); err != nil {
		t.Fatal(err)
	}
	got, err := os.ReadFile(filepath.Join(e.Cfg.StateDir, "state.json"))
	if err != nil {
		t.Fatal(err)
	}
	st := State{}
	st.merge([]Result{server, files})
	want, _ := json.MarshalIndent(st, "", "  ")
	if string(got) != string(want) {
		t.Errorf("state.json:\n%s\nwant\n%s", got, want)
	}
	if strings.Contains(string(got), `"`+GoodAction+`"`) {
		t.Errorf("state.json has good:\n%s", got)
	}
	if _, err := os.Stat(filepath.Join(e.Cfg.StateDir, JobStateFile)); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("state-jobs.json written: %v", err)
	}
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		t.Fatal(err)
	}
	for _, j := range []string{"", "j1"} {
		for _, c := range [][2]string{{config.ServerName, PanelConfigTag}, {"example.test", FilesTag}, {"example.test", PanelConfigTag}} {
			if g, ok := NewestGood(js, j, c[0], c[1]); ok {
				t.Errorf("%q %v: %+v", j, c, g)
			}
		}
	}
}

// (g) Two results of one subscription and part in one Record call: the
// newer good one is "good" whatever their order.
func TestNewestGoodInOneRecord(t *testing.T) {
	for _, newerFirst := range []bool{true, false} {
		e, _, _ := setup(t, "local")
		older, newer := jobBackup("j1", "example.test", FilesTag, 2, snapA, ""), jobBackup("j1", "example.test", FilesTag, 4, snapB, "")
		rs := []Result{older, newer}
		if newerFirst {
			rs = []Result{newer, older}
		}
		js := record(t, e, rs...)
		if g := js["j1"]["example.test"][FilesTag][GoodAction]; g.Snapshot != snapB {
			t.Errorf("newer first %v: %+v", newerFirst, g)
		}
	}
}

// (h) "good" is kept per unit key, so each database has its own.
func TestNewestGoodPerDatabase(t *testing.T) {
	e, _, _ := setup(t, "local")
	js := record(t, e,
		jobBackup("j1", "example.test", "db:example_wp", 2, snapA, ""),
		jobBackup("j1", "example.test", "db:other", 3, snapB, ""))
	js = record(t, e, jobBackup("j1", "example.test", "db:other", 4, "", "mysqldump: exit 2"))
	if g, ok := NewestGood(js, "j1", "example.test", "db:example_wp"); !ok || g.Snapshot != snapA {
		t.Errorf("example_wp: %+v %v", g, ok)
	}
	if g, ok := NewestGood(js, "j1", "example.test", "db:other"); !ok || g.Snapshot != snapB || g.Database != "other" {
		t.Errorf("other: %+v %v", g, ok)
	}
	if _, ok := js["j1"]["example.test"][DBTag]; ok {
		t.Errorf("a db key: %+v", js["j1"]["example.test"])
	}
}

func TestPartOf(t *testing.T) {
	for k, want := range map[string]string{
		"db": "db", "db:example_wp": "db", "files": "files", "mail": "mail", "panel-config": "panel-config",
		"repository": "", "archive:example.test": "", "": "", "dbx": "",
	} {
		if got := PartOf(k); got != want {
			t.Errorf("%q: %q, want %q", k, got, want)
		}
	}
}

// (i) The report's parts: per part, the rows it reports counted as ok,
// failed or not tried for time, in Plesk's order, only parts with rows;
// repository rows in none; the rest of the entry as before.
func TestBuildJobReportParts(t *testing.T) {
	now := at17(6)
	jobs := []config.Job{{ID: "j1", Name: "Website backup"}, {ID: "j2", Name: "Not run yet"}}
	js := JobState{"j1": {
		"example.test": {
			FilesTag:        {"backup": jobBackup("j1", "example.test", FilesTag, 2, snapA, "")},
			"db:example_wp": {"backup": jobBackup("j1", "example.test", "db:example_wp", 3, "", "mysqldump: exit 2")},
			"db:other":      {"backup": jobBackup("j1", "example.test", "db:other", 3, snapB, "")},
			PanelConfigTag: {"backup": jobBackup("j1", "example.test", PanelConfigTag, 3, "", PanelConfigNotTriedTime),
				GoodAction: jobBackup("j1", "example.test", PanelConfigTag, 1, snapC, "")},
			RepositoryKey: {"backup": {Subscription: "example.test", Action: "backup", Time: at17(4), Error: "no key", Job: "j1"}},
		},
		"other.example.test": {
			MailTag:        {"backup": jobBackup("j1", "other.example.test", MailTag, 2, snapA, "")},
			DBTag:          {"backup": jobBackup("j1", "other.example.test", DBTag, 2, "", "x")},
			PanelConfigTag: {"backup": jobBackup("j1", "other.example.test", PanelConfigTag, 2, "", "pleskbackup: exit 1")},
		},
	}}
	got := BuildJobReport(jobs, js, nil, nil, now, JobSchedule{Loc: time.UTC, Now: now})
	want := []ReportJobPart{
		{Part: PanelConfigTag, Failed: 1, NotTriedTime: 1},
		{Part: MailTag, OK: 1},
		{Part: FilesTag, OK: 1},
		{Part: DBTag, OK: 1, Failed: 2},
	}
	if !reflect.DeepEqual(got[0].Parts, want) {
		a, _ := json.Marshal(got[0].Parts)
		t.Errorf("parts %s", a)
	}
	// The top-level counts are over every row, the repository one and
	// the not-tried one included.
	j := got[0]
	if len(j.Rows) != 8 || j.Failed != 5 || j.OK || j.Subscriptions != 2 || *j.LastRun != "2026-11-17T04:00:00Z" || *j.LastSuccess != "2026-11-17T03:00:00Z" {
		t.Errorf("%+v", j)
	}
	// No rows, or an unreadable state-jobs.json: [] (never null).
	if b, _ := json.Marshal(got[1].Parts); string(b) != "[]" {
		t.Errorf("no rows: %s", b)
	}
	got = BuildJobReport(jobs[:1], nil, errors.New("state-jobs.json: bad"), nil, now, JobSchedule{Loc: time.UTC, Now: now})
	if b, _ := json.Marshal(got[0].Parts); string(b) != "[]" {
		t.Errorf("unreadable: %s", b)
	}
	// Only parts with rows: a job with one good files row.
	only := JobState{"j1": {"example.test": {FilesTag: {"backup": jobBackup("j1", "example.test", FilesTag, 2, snapA, "")}}}}
	got = BuildJobReport(jobs[:1], only, nil, nil, now, JobSchedule{Loc: time.UTC, Now: now})
	if !reflect.DeepEqual(got[0].Parts, []ReportJobPart{{Part: FilesTag, OK: 1}}) {
		t.Errorf("%+v", got[0].Parts)
	}
}
