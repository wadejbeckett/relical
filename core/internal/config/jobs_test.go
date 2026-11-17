package config

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strconv"
	"strings"
	"testing"
	"time"
)

// oneJob is a job of slice 1 as the extension renders it: Website files
// and Databases, the whole server, the sftp destination, the default Keep
// table and Run now only.
func oneJob() map[string]any {
	return map[string]any{
		"id":                    "j1",
		"name":                  "Website backup",
		"sources":               []any{"files", "db"},
		"leave_out_logs":        true,
		"leave_out":             []any{},
		"extra_folders":         []any{},
		"mailbox_cleanup":       nil,
		"covers":                map[string]any{"kind": "server", "items": []any{}},
		"except":                []any{},
		"backup_type":           "incremental",
		"destination":           "sftp",
		"runs":                  nil,
		"keep":                  map[string]any{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0, "everything": false},
		"warn_hours":            0,
		"customers_may_restore": false,
		"notify":                "",
		"enabled":               true,
	}
}

// loadJobs loads validJSON with the given jobs.
func loadJobs(t *testing.T, jobs ...map[string]any) (*Config, error) {
	t.Helper()
	return loadWith(t, func(m map[string]any) {
		list := make([]any, len(jobs))
		for i, j := range jobs {
			list[i] = j
		}
		m["jobs"] = list
	})
}

func jobWith(change func(j map[string]any)) map[string]any {
	j := oneJob()
	change(j)
	return j
}

func TestAConfigWithoutJobsHasNone(t *testing.T) {
	c, err := Load(write(t, validJSON, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if c.Jobs != nil || len(c.Jobs) != 0 {
		t.Errorf("jobs = %+v", c.Jobs)
	}
	for _, body := range []string{`"jobs": [],`, `"jobs": null,`} {
		c, err := Load(write(t, strings.Replace(validJSON, `"server_id"`, body+` "server_id"`, 1), 0o600))
		if err != nil || len(c.Jobs) != 0 {
			t.Errorf("%s: %+v %v", body, c, err)
		}
	}
}

// The 0.3.0 example config and the contract's 0.3.0 config load as
// before, without jobs.
func TestTheExampleConfigsHaveNoJobs(t *testing.T) {
	contract, err := os.ReadFile("../../../panels/plesk/tests/fixtures/contract/config.json")
	if err != nil {
		t.Fatal(err)
	}
	for _, body := range []string{mustReadExample(t), string(contract)} {
		c, err := Load(write(t, body, 0o600))
		if err != nil {
			t.Fatal(err)
		}
		if len(c.Jobs) != 0 {
			t.Errorf("jobs = %+v", c.Jobs)
		}
	}
}

func TestAConfigWithOneJobLoads(t *testing.T) {
	c, err := loadJobs(t, oneJob())
	if err != nil {
		t.Fatal(err)
	}
	if len(c.Jobs) != 1 {
		t.Fatalf("jobs = %+v", c.Jobs)
	}
	j := c.Jobs[0]
	if j.ID != "j1" || j.Name != "Website backup" || strings.Join(j.Sources, ",") != "files,db" || !j.LeaveOutLogs ||
		j.Covers.Kind != CoversServer || j.BackupType != BackupIncremental || j.Destination != "sftp" ||
		j.Runs != nil || j.MailboxCleanup != nil || !j.Enabled {
		t.Errorf("%+v", j)
	}
	if want := (Retention{Daily: 14, Weekly: 8, Monthly: 12}); j.Keep.Retention() != want {
		t.Errorf("keep %+v, want %+v", j.Keep.Retention(), want)
	}
	if got, ok := c.Job("j1"); !ok || got.ID != "j1" {
		t.Errorf("Job(j1) = %+v %v", got, ok)
	}
	if _, ok := c.Job("j2"); ok {
		t.Error("Job(j2) found")
	}
	// The top-level retention and the default destination are untouched.
	if c.Retention != (Retention{Daily: 14, Weekly: 8, Monthly: 12}) || c.DefaultDestination != "cloud" {
		t.Errorf("%+v %q", c.Retention, c.DefaultDestination)
	}
}

func TestAJobLeftOutBackupTypeIsIncremental(t *testing.T) {
	c, err := loadJobs(t, jobWith(func(j map[string]any) { delete(j, "backup_type") }))
	if err != nil {
		t.Fatal(err)
	}
	if c.Jobs[0].BackupType != BackupIncremental {
		t.Errorf("backup_type %q", c.Jobs[0].BackupType)
	}
}

func TestAJobWithEveryKeepCount(t *testing.T) {
	for _, keep := range []map[string]any{
		{"hourly": 1, "daily": 0, "weekly": 0, "monthly": 0, "last": 0},
		{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 1},
		{"hourly": 999, "daily": 999, "weekly": 999, "monthly": 999, "last": 999},
		{"hourly": 24, "daily": 14, "weekly": 8, "monthly": 12, "last": 0},
	} {
		c, err := loadJobs(t, jobWith(func(j map[string]any) { j["keep"] = keep }))
		if err != nil {
			t.Errorf("keep %v: %v", keep, err)
			continue
		}
		r := c.Jobs[0].Keep.Retention()
		if float64(r.Hourly) != toFloat(keep["hourly"]) || float64(r.Last) != toFloat(keep["last"]) {
			t.Errorf("keep %v read as %+v", keep, r)
		}
	}
}

func toFloat(v any) float64 {
	switch n := v.(type) {
	case int:
		return float64(n)
	case float64:
		return n
	}
	return -1
}

// Each refusal of slice 1, with the words of its message.
func TestJobRefusals(t *testing.T) {
	for _, tc := range []struct {
		what string
		jobs []map[string]any
		want string
	}{
		{"empty name", []map[string]any{jobWith(func(j map[string]any) { j["name"] = "" })}, "job j1: name is required"},
		{"blank name", []map[string]any{jobWith(func(j map[string]any) { j["name"] = "   " })}, "job j1: name is required"},
		{"name with a control character", []map[string]any{jobWith(func(j map[string]any) { j["name"] = "a\nb" })}, "job j1: name must have no control characters"},
		{"name too long", []map[string]any{jobWith(func(j map[string]any) { j["name"] = strings.Repeat("n", 101) })}, "job j1: name must be at most 100 characters"},
		{"no source", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{} })}, "job j1: sources: tick at least one data source"},
		{"sources left out", []map[string]any{jobWith(func(j map[string]any) { delete(j, "sources") })}, "job j1: sources: tick at least one data source"},
		{"unknown source", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"files", "photos"} })}, `job j1: sources: "photos" is not a data source`},
		{"source twice", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"files", "files"} })}, `job j1: sources: "files" is listed twice`},
		{"server-settings", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"server-settings"} })}, `job j1: sources: "server-settings" is not built in this version`},
		{"extra-folders", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"extra-folders"} })}, `job j1: sources: "extra-folders" is not built in this version`},
		{"no destination", []map[string]any{jobWith(func(j map[string]any) { j["destination"] = "" })}, `job j1: destination "" is not in destinations`},
		{"unknown destination", []map[string]any{jobWith(func(j map[string]any) { j["destination"] = "elsewhere" })}, `job j1: destination "elsewhere" is not in destinations`},
		{"prune remote", []map[string]any{jobWith(func(j map[string]any) { j["destination"] = "cloud" })}, `job j1: destination "cloud" prunes on its own host (prune "remote")`},
		{"duplicate id", []map[string]any{oneJob(), jobWith(func(j map[string]any) { j["name"] = "Second" })}, `job j1: id "j1" is used by more than one job`},
		{"id without j", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "x1" })}, `jobs[0]: id "x1" must match ^j[a-z0-9-]{1,31}$`},
		{"id upper case", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "J1" })}, `jobs[0]: id "J1" must match ^j[a-z0-9-]{1,31}$`},
		{"id j alone", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "j" })}, `jobs[0]: id "j" must match ^j[a-z0-9-]{1,31}$`},
		{"id too long", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "j" + strings.Repeat("a", 32) })}, `must match ^j[a-z0-9-]{1,31}$`},
		{"id with a colon", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "j1:x" })}, `jobs[0]: id "j1:x" must match`},
		{"id empty", []map[string]any{jobWith(func(j map[string]any) { j["id"] = "" })}, `jobs[0]: id "" must match`},
		{"keep all zero", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 0}
		})}, "job j1: keep: keep at least one copy: set one count above 0"},
		{"keep left out", []map[string]any{jobWith(func(j map[string]any) { delete(j, "keep") })}, "job j1: keep: keep at least one copy: set one count above 0"},
		{"keep 1000", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 0, "daily": 1000, "weekly": 0, "monthly": 0, "last": 0}
		})}, "job j1: keep.daily 1000 must be a whole number from 0 to 999"},
		{"keep negative", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": -1, "daily": 14, "weekly": 0, "monthly": 0, "last": 0}
		})}, "job j1: keep.hourly -1 must be a whole number from 0 to 999"},
		{"keep everything with a daily count", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 0, "daily": 14, "weekly": 0, "monthly": 0, "last": 0, "everything": true}
		})}, "job j1: keep.everything keeps every copy, so keep.daily must be 0, not 14"},
		{"keep everything with an hourly count", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 1, "daily": 0, "weekly": 0, "monthly": 0, "last": 0, "everything": true}
		})}, "job j1: keep.everything keeps every copy, so keep.hourly must be 0, not 1"},
		{"keep everything with a negative count", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": -1, "everything": true}
		})}, "job j1: keep.everything keeps every copy, so keep.last must be 0, not -1"},
		{"leave out patterns", []map[string]any{jobWith(func(j map[string]any) { j["leave_out"] = []any{"cache/**"} })}, "job j1: leave_out is not built in this version"},
		{"extra folders", []map[string]any{jobWith(func(j map[string]any) { j["extra_folders"] = []any{"/srv/data"} })}, "job j1: extra_folders is not built in this version"},
		{"mailbox clean-up", []map[string]any{jobWith(func(j map[string]any) {
			j["mailbox_cleanup"] = map[string]any{"remove": false, "older_than_days": 365, "keep_flagged": true, "customers_may_choose": true, "customers_min_days": 90}
		})}, "job j1: mailbox_cleanup is not built in this version"},
		{"covers a plan item", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "plan_item", "items": []any{"relical-backup"}}
		})}, `job j1: covers.kind "plan_item" is not built in this version`},
		{"covers these subscriptions", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "subscriptions", "items": []any{"17"}}
		})}, `job j1: covers.items[0] "17" is not a GUID (^[0-9a-f][0-9a-f-]{7,63}$)`},
		{"covers unknown", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "everything", "items": []any{}}
		})}, `job j1: covers.kind "everything" is not a kind of covers`},
		{"covers left out", []map[string]any{jobWith(func(j map[string]any) { delete(j, "covers") })}, `job j1: covers.kind "" is not a kind of covers`},
		{"whole server with items", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "server", "items": []any{"17"}}
		})}, "job j1: covers.items must be empty when the job covers the whole server"},
		{"except", []map[string]any{jobWith(func(j map[string]any) { j["except"] = []any{"17"} })}, `job j1: except[0] "17" is not a GUID (^[0-9a-f][0-9a-f-]{7,63}$)`},
		{"backup type full", []map[string]any{jobWith(func(j map[string]any) { j["backup_type"] = "full" })}, `job j1: backup_type "full" is not built in this version (only "incremental")`},
		{"warn hours", []map[string]any{jobWith(func(j map[string]any) { j["warn_hours"] = 48 })}, "job j1: warn_hours is not built in this version"},
		{"customers may restore", []map[string]any{jobWith(func(j map[string]any) { j["customers_may_restore"] = true })}, "job j1: customers_may_restore is not built in this version"},
		{"notify", []map[string]any{jobWith(func(j map[string]any) { j["notify"] = "admin@example.test" })}, "job j1: notify is not built in this version"},
		{"name with <", []map[string]any{jobWith(func(j map[string]any) { j["name"] = "Sites <b>" })}, `job j1: name: Use at most 100 characters, without control characters, "<" or ">".`},
		{"name with >", []map[string]any{jobWith(func(j map[string]any) { j["name"] = "a > b" })}, `job j1: name: Use at most 100 characters, without control characters, "<" or ">".`},
	} {
		_, err := loadJobs(t, tc.jobs...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", tc.what, err, tc.want)
		}
	}
}

// Keep everything (archive) loads with the five counts 0, and never as a
// retention: Keep.Retention of such a Keep keeps nothing, so a forget
// that used it by mistake would be refused by its guard, not thin.
// Plesk configuration is built from slice 4: a job with it alone, or
// with every other built source, loads; server-settings and
// extra-folders stay refused (TestJobRefusals).
func TestPanelConfigSourceLoads(t *testing.T) {
	for _, sources := range [][]any{{"panel-config"}, {"files", "db", "mail", "panel-config"}} {
		cfg, err := loadJobs(t, jobWith(func(j map[string]any) { j["sources"] = sources }))
		if err != nil {
			t.Fatalf("%v: %v", sources, err)
		}
		if got := cfg.Jobs[0].Sources; len(got) != len(sources) || got[len(got)-1] != SourcePanelConfig {
			t.Errorf("%v: sources %q", sources, got)
		}
	}
}

func TestKeepEverythingLoads(t *testing.T) {
	c, err := loadJobs(t, jobWith(func(j map[string]any) {
		j["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 0, "everything": true}
	}))
	if err != nil {
		t.Fatal(err)
	}
	if k := c.Jobs[0].Keep; !k.Everything || k.Retention() != (Retention{}) {
		t.Errorf("%+v", k)
	}
	// Every count above 0 beside it is refused, each by name, so a record
	// can never mean both a Keep table and Keep everything.
	_, err = loadJobs(t, jobWith(func(j map[string]any) {
		j["keep"] = map[string]any{"hourly": 24, "daily": 14, "weekly": 8, "monthly": 12, "last": 3, "everything": true}
	}))
	for _, k := range []string{"hourly must be 0, not 24", "daily must be 0, not 14", "weekly must be 0, not 8", "monthly must be 0, not 12", "last must be 0, not 3"} {
		if err == nil || !strings.Contains(err.Error(), "keep.everything keeps every copy, so keep."+k) {
			t.Errorf("%s: %v", k, err)
		}
	}
	// "Keep at least one copy" is a rule of the Keep table alone.
	if err != nil && strings.Contains(err.Error(), "keep at least one copy") {
		t.Errorf("%v", err)
	}
}

// An unknown key in a job, its covers or its keep is refused like any
// other unknown key of the config.
func TestJobUnknownKeysAreRefused(t *testing.T) {
	for _, change := range []func(j map[string]any){
		func(j map[string]any) { j["type"] = "restore-points" },
		func(j map[string]any) { j["covers"].(map[string]any)["plans"] = []any{} },
		func(j map[string]any) { j["keep"].(map[string]any)["quarterly"] = 1 },
	} {
		if _, err := loadJobs(t, jobWith(change)); err == nil || !strings.Contains(err.Error(), "unknown field") {
			t.Errorf("err = %v", err)
		}
	}
}

// A destination with prune "remote" stays valid for the 0.3.0 path; only
// a job may not write to it.
func TestPruneRemoteIsRefusedOnlyForAJob(t *testing.T) {
	c, err := loadWith(t, func(m map[string]any) {})
	if err != nil || c.Destinations["cloud"].Prune != "remote" {
		t.Fatalf("%v", err)
	}
}

func TestValidJobID(t *testing.T) {
	for id, want := range map[string]bool{
		"j1": true, "jabc": true, "j-1": true, "j" + strings.Repeat("a", 31): true,
		"j": false, "j" + strings.Repeat("a", 32): false, "J1": false, "1": false, "j_1": false, "j1 ": false, "j.1": false, "": false,
	} {
		if ValidJobID(id) != want {
			t.Errorf("ValidJobID(%q) = %v", id, !want)
		}
	}
}

// The Keep table converts to the Retention the forget uses, hourly
// included.
func TestKeepRetention(t *testing.T) {
	k := Keep{Hourly: 1, Daily: 2, Weekly: 3, Monthly: 4, Last: 5}
	if k.Retention() != (Retention{Hourly: 1, Daily: 2, Weekly: 3, Monthly: 4, Last: 5}) {
		t.Errorf("%+v", k.Retention())
	}
}

func TestRetentionHourly(t *testing.T) {
	for r, want := range map[string]bool{
		`{"hourly": 5, "daily": 0, "weekly": 0, "monthly": 0, "last": 0}`:     true,
		`{"hourly": 10000, "daily": 0, "weekly": 0, "monthly": 0, "last": 0}`: true,
		`{"hourly": 10001, "daily": 1, "weekly": 0, "monthly": 0, "last": 0}`: false,
		`{"hourly": -1, "daily": 1, "weekly": 0, "monthly": 0, "last": 0}`:    false,
	} {
		body := strings.Replace(validJSON, `"server_id"`, `"retention": `+r+`, "server_id"`, 1)
		c, err := Load(write(t, body, 0o600))
		if want != (err == nil) {
			t.Errorf("retention %s: %v", r, err)
		}
		if err == nil && c.Retention.Hourly == 0 {
			t.Errorf("retention %s read as %+v", r, c.Retention)
		}
	}
	// Hourly is left out of the JSON when 0, so every document that
	// carries a 0.3.0 retention is written as before.
	b, err := json.Marshal(Retention{Daily: 14, Weekly: 8, Monthly: 12})
	if err != nil || string(b) != `{"daily":14,"weekly":8,"monthly":12,"last":0}` {
		t.Errorf("%s %v", b, err)
	}
}

// The contract's config with one job loads and is the job of oneJob at
// the contract's destination.
func TestContractConfigJobsFixtureLoads(t *testing.T) {
	b, err := os.ReadFile("../../../panels/plesk/tests/fixtures/contract/config-jobs.json")
	if err != nil {
		t.Fatal(err)
	}
	c, err := Load(write(t, string(b), 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if len(c.Jobs) != 1 || c.Jobs[0].Destination != c.DefaultDestination || c.Jobs[0].Keep.Retention() != (Retention{Daily: 14, Weekly: 8, Monthly: 12}) {
		t.Errorf("%+v", c.Jobs)
	}
}

// runsJob is oneJob with runs set and its runs_since.
func runsJob(runs map[string]any) map[string]any {
	return jobWith(func(j map[string]any) {
		j["runs"] = runs
		j["runs_since"] = "2026-11-01T00:00:00Z"
	})
}

// runsOf is a runs value with every field at its zero value but those
// given.
func runsOf(fields map[string]any) map[string]any {
	r := map[string]any{"every": "", "hours": 0, "minute": 0, "at": "", "weekday": "", "month_day": ""}
	for k, v := range fields {
		r[k] = v
	}
	return r
}

// Every valid value of runs loads, and reads as written.
func TestRunsEveryValidValueLoads(t *testing.T) {
	var valid []map[string]any
	for _, h := range []int{1, 2, 3, 4, 6, 8, 12} {
		for _, m := range []int{0, 15, 59} {
			valid = append(valid, runsOf(map[string]any{"every": "hours", "hours": h, "minute": m}))
		}
	}
	for _, at := range []string{"00:00", "01:00", "09:05", "12:30", "23:59"} {
		valid = append(valid, runsOf(map[string]any{"every": "daily", "at": at}))
	}
	for _, d := range []string{"monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"} {
		valid = append(valid, runsOf(map[string]any{"every": "weekly", "at": "03:00", "weekday": d}))
	}
	for d := 1; d <= 28; d++ {
		valid = append(valid, runsOf(map[string]any{"every": "monthly", "at": "04:00", "month_day": strconv.Itoa(d)}))
	}
	valid = append(valid, runsOf(map[string]any{"every": "monthly", "at": "04:00", "month_day": "last"}))
	for _, r := range valid {
		c, err := loadJobs(t, runsJob(r))
		if err != nil {
			t.Errorf("runs %v: %v", r, err)
			continue
		}
		got := c.Jobs[0].Runs
		want := Runs{Every: r["every"].(string), Hours: r["hours"].(int), Minute: r["minute"].(int), At: r["at"].(string), Weekday: r["weekday"].(string), MonthDay: r["month_day"].(string)}
		if got == nil || *got != want {
			t.Errorf("runs %v read as %+v", r, got)
		}
		if since, ok := c.Jobs[0].RunsSinceTime(); !ok || !since.Equal(time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)) {
			t.Errorf("runs_since read as %v %v", since, ok)
		}
	}
}

// Each refusal of a runs value, with the words of its message.
func TestRunsRefusals(t *testing.T) {
	hours := func(f map[string]any) map[string]any {
		f["every"] = "hours"
		if _, ok := f["hours"]; !ok {
			f["hours"] = 6
		}
		return runsOf(f)
	}
	at := func(every string, f map[string]any) map[string]any {
		f["every"] = every
		if _, ok := f["at"]; !ok {
			f["at"] = "01:00"
		}
		return runsOf(f)
	}
	for _, tc := range []struct {
		what string
		runs map[string]any
		want string
	}{
		{"every empty", runsOf(map[string]any{}), `job j1: runs.every "" is not a form of runs (hours, daily, weekly, monthly)`},
		{"every day", runsOf(map[string]any{"every": "day", "at": "01:00"}), `job j1: runs.every "day" is not a form of runs (hours, daily, weekly, monthly)`},
		{"every yearly", runsOf(map[string]any{"every": "yearly", "at": "01:00"}), `job j1: runs.every "yearly" is not a form of runs`},
		{"every in capitals", runsOf(map[string]any{"every": "Daily", "at": "01:00"}), `job j1: runs.every "Daily" is not a form of runs`},
		{"hours 0", hours(map[string]any{"hours": 0}), "job j1: runs.hours 0 must be one of 1, 2, 3, 4, 6, 8, 12"},
		{"hours 5", hours(map[string]any{"hours": 5}), "job j1: runs.hours 5 must be one of 1, 2, 3, 4, 6, 8, 12"},
		{"hours 24", hours(map[string]any{"hours": 24}), "job j1: runs.hours 24 must be one of 1, 2, 3, 4, 6, 8, 12"},
		{"hours -1", hours(map[string]any{"hours": -1}), "job j1: runs.hours -1 must be one of 1, 2, 3, 4, 6, 8, 12"},
		{"minute 60", hours(map[string]any{"minute": 60}), "job j1: runs.minute 60 must be a whole number from 0 to 59"},
		{"minute -1", hours(map[string]any{"minute": -1}), "job j1: runs.minute -1 must be a whole number from 0 to 59"},
		{"at 24:00", at("daily", map[string]any{"at": "24:00"}), `job j1: runs.at "24:00" must be a time HH:MM from 00:00 to 23:59`},
		{"at 1:00", at("daily", map[string]any{"at": "1:00"}), `job j1: runs.at "1:00" must be a time HH:MM from 00:00 to 23:59`},
		{"at 01:60", at("daily", map[string]any{"at": "01:60"}), `job j1: runs.at "01:60" must be a time HH:MM from 00:00 to 23:59`},
		{"at with seconds", at("daily", map[string]any{"at": "01:00:00"}), `job j1: runs.at "01:00:00" must be a time HH:MM from 00:00 to 23:59`},
		{"at empty", at("daily", map[string]any{"at": ""}), `job j1: runs.at "" must be a time HH:MM from 00:00 to 23:59`},
		{"at weekly", at("weekly", map[string]any{"at": "3am", "weekday": "sunday"}), `job j1: runs.at "3am" must be a time HH:MM from 00:00 to 23:59`},
		{"at monthly", at("monthly", map[string]any{"at": "", "month_day": "1"}), `job j1: runs.at "" must be a time HH:MM from 00:00 to 23:59`},
		{"weekday empty", at("weekly", map[string]any{}), `job j1: runs.weekday "" must be a day from monday to sunday`},
		{"weekday in capitals", at("weekly", map[string]any{"weekday": "Sunday"}), `job j1: runs.weekday "Sunday" must be a day from monday to sunday`},
		{"weekday short", at("weekly", map[string]any{"weekday": "sun"}), `job j1: runs.weekday "sun" must be a day from monday to sunday`},
		{"month_day empty", at("monthly", map[string]any{}), `job j1: runs.month_day "" must be a day from 1 to 28 or last`},
		{"month_day 0", at("monthly", map[string]any{"month_day": "0"}), `job j1: runs.month_day "0" must be a day from 1 to 28 or last`},
		{"month_day 29", at("monthly", map[string]any{"month_day": "29"}), `job j1: runs.month_day "29" must be a day from 1 to 28 or last`},
		{"month_day 31", at("monthly", map[string]any{"month_day": "31"}), `job j1: runs.month_day "31" must be a day from 1 to 28 or last`},
		{"month_day 01", at("monthly", map[string]any{"month_day": "01"}), `job j1: runs.month_day "01" must be a day from 1 to 28 or last`},
		{"month_day Last", at("monthly", map[string]any{"month_day": "Last"}), `job j1: runs.month_day "Last" must be a day from 1 to 28 or last`},
		// A field the chosen form does not use keeps its zero value.
		{"hours with at", hours(map[string]any{"at": "01:00"}), `job j1: runs.at must be "" when runs.every is "hours"`},
		{"hours with weekday", hours(map[string]any{"weekday": "monday"}), `job j1: runs.weekday must be "" when runs.every is "hours"`},
		{"hours with month_day", hours(map[string]any{"month_day": "1"}), `job j1: runs.month_day must be "" when runs.every is "hours"`},
		{"daily with hours", at("daily", map[string]any{"hours": 6}), `job j1: runs.hours must be 0 when runs.every is "daily"`},
		{"daily with minute", at("daily", map[string]any{"minute": 15}), `job j1: runs.minute must be 0 when runs.every is "daily"`},
		{"daily with weekday", at("daily", map[string]any{"weekday": "monday"}), `job j1: runs.weekday must be "" when runs.every is "daily"`},
		{"daily with month_day", at("daily", map[string]any{"month_day": "1"}), `job j1: runs.month_day must be "" when runs.every is "daily"`},
		{"weekly with hours", at("weekly", map[string]any{"weekday": "monday", "hours": 1}), `job j1: runs.hours must be 0 when runs.every is "weekly"`},
		{"weekly with minute", at("weekly", map[string]any{"weekday": "monday", "minute": 1}), `job j1: runs.minute must be 0 when runs.every is "weekly"`},
		{"weekly with month_day", at("weekly", map[string]any{"weekday": "monday", "month_day": "last"}), `job j1: runs.month_day must be "" when runs.every is "weekly"`},
		{"monthly with hours", at("monthly", map[string]any{"month_day": "1", "hours": 12}), `job j1: runs.hours must be 0 when runs.every is "monthly"`},
		{"monthly with minute", at("monthly", map[string]any{"month_day": "1", "minute": 30}), `job j1: runs.minute must be 0 when runs.every is "monthly"`},
		{"monthly with weekday", at("monthly", map[string]any{"month_day": "1", "weekday": "friday"}), `job j1: runs.weekday must be "" when runs.every is "monthly"`},
	} {
		_, err := loadJobs(t, runsJob(tc.runs))
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", tc.what, err, tc.want)
		}
	}
}

// runs_since is required when runs is set, may be left out or given when
// runs is null (a job of slice 1), and must parse.
func TestRunsSince(t *testing.T) {
	daily := runsOf(map[string]any{"every": "daily", "at": "01:00"})
	for _, tc := range []struct {
		what string
		job  map[string]any
		want string
	}{
		{"runs without runs_since", jobWith(func(j map[string]any) { j["runs"] = daily }), "job j1: runs needs runs_since"},
		{"runs with an empty runs_since", jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = "" }), "job j1: runs needs runs_since"},
		{"runs with a null runs_since", jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = nil }), "job j1: runs needs runs_since"},
		{"a date only", jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = "2026-11-01" }), `job j1: runs_since "2026-11-01" is not a time in RFC 3339 form (2026-11-01T00:00:00Z)`},
		{"no zone", jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = "2026-11-01T00:00:00" }), `job j1: runs_since "2026-11-01T00:00:00" is not a time in RFC 3339 form`},
		{"not a time", jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = "yesterday" }), `job j1: runs_since "yesterday" is not a time in RFC 3339 form`},
		{"null runs with a bad runs_since", jobWith(func(j map[string]any) { j["runs_since"] = "soon" }), `job j1: runs_since "soon" is not a time in RFC 3339 form`},
	} {
		_, err := loadJobs(t, tc.job)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", tc.what, err, tc.want)
		}
	}
	if _, err := loadJobs(t, jobWith(func(j map[string]any) { j["runs_since"] = 5 })); err == nil {
		t.Error("a runs_since that is not a string loads")
	}

	// runs null loads with and without runs_since.
	for _, j := range []map[string]any{oneJob(), jobWith(func(j map[string]any) { j["runs_since"] = "2026-11-01T00:00:00Z" })} {
		c, err := loadJobs(t, j)
		if err != nil {
			t.Errorf("%v: %v", j, err)
			continue
		}
		if c.Jobs[0].Runs != nil {
			t.Errorf("runs %+v", c.Jobs[0].Runs)
		}
	}
	if c, err := loadJobs(t, oneJob()); err != nil {
		t.Fatal(err)
	} else if s, ok := c.Jobs[0].RunsSinceTime(); ok || !s.IsZero() {
		t.Errorf("runs_since left out reads as %v %v", s, ok)
	}

	// A runs_since with an offset or a fraction of a second is RFC 3339
	// and reads as the instant it names.
	for v, want := range map[string]time.Time{
		"2026-11-01T02:00:00+02:00":   time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC),
		"2026-11-01T00:00:00.5Z":      time.Date(2026, 11, 1, 0, 0, 0, 500000000, time.UTC),
		"2026-11-12T10:42:07Z":        time.Date(2026, 11, 12, 10, 42, 7, 0, time.UTC),
		"2026-03-29T01:30:00-05:00":   time.Date(2026, 3, 29, 6, 30, 0, 0, time.UTC),
		"2026-11-01T00:00:00.000000Z": time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC),
	} {
		c, err := loadJobs(t, jobWith(func(j map[string]any) { j["runs"] = daily; j["runs_since"] = v }))
		if err != nil {
			t.Errorf("%s: %v", v, err)
			continue
		}
		if s, ok := c.Jobs[0].RunsSinceTime(); !ok || !s.Equal(want) {
			t.Errorf("%s reads as %v %v", v, s, ok)
		}
	}
}

// A job that is off loads, with and without runs.
func TestRunsJobTurnedOffLoads(t *testing.T) {
	for _, j := range []map[string]any{
		jobWith(func(j map[string]any) { j["enabled"] = false }),
		func() map[string]any {
			j := runsJob(runsOf(map[string]any{"every": "weekly", "at": "03:00", "weekday": "sunday"}))
			j["enabled"] = false
			return j
		}(),
	} {
		c, err := loadJobs(t, j)
		if err != nil {
			t.Errorf("%v: %v", j, err)
			continue
		}
		if c.Jobs[0].Enabled {
			t.Errorf("%+v", c.Jobs[0])
		}
	}
}

// The contract's config with three jobs on their own Runs loads: j1 every
// hour at minute 15 and on, j2 weekly on Sunday at 03:00 and off, j3
// daily at 01:00 with Keep everything (archive) and on.
func TestRunsContractFixtureLoads(t *testing.T) {
	b, err := os.ReadFile("../../../panels/plesk/tests/fixtures/contract/config-jobs-runs.json")
	if err != nil {
		t.Fatal(err)
	}
	c, err := Load(write(t, string(b), 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if len(c.Jobs) != 3 {
		t.Fatalf("%+v", c.Jobs)
	}
	j1, j2, j3 := c.Jobs[0], c.Jobs[1], c.Jobs[2]
	since := time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC)
	if j1.ID != "j1" || j1.Name != "Hourly sites" || strings.Join(j1.Sources, ",") != "files,db" || !j1.Enabled ||
		j1.Runs == nil || *j1.Runs != (Runs{Every: RunsHours, Hours: 1, Minute: 15}) ||
		j1.Keep.Retention() != (Retention{Hourly: 24, Daily: 7}) {
		t.Errorf("j1 %+v", j1)
	}
	if j2.ID != "j2" || j2.Name != "Weekly sites" || strings.Join(j2.Sources, ",") != "files" || j2.Enabled ||
		j2.Runs == nil || *j2.Runs != (Runs{Every: RunsWeekly, At: "03:00", Weekday: "sunday"}) ||
		j2.Keep.Retention() != (Retention{Daily: 14, Weekly: 8, Monthly: 12}) {
		t.Errorf("j2 %+v", j2)
	}
	if j3.ID != "j3" || j3.Name != "Site archive" || strings.Join(j3.Sources, ",") != "files,db" || !j3.Enabled ||
		j3.Runs == nil || *j3.Runs != (Runs{Every: RunsDaily, At: "01:00"}) ||
		j3.Keep != (Keep{Everything: true}) || j3.Destination != "d1" {
		t.Errorf("j3 %+v", j3)
	}
	for _, j := range c.Jobs {
		if s, ok := j.RunsSinceTime(); !ok || !s.Equal(since) {
			t.Errorf("%s runs_since %v %v", j.ID, s, ok)
		}
	}
	// It is config-jobs.json with other jobs: everything but jobs is the
	// same.
	slice1, err := os.ReadFile("../../../panels/plesk/tests/fixtures/contract/config-jobs.json")
	if err != nil {
		t.Fatal(err)
	}
	var a, z map[string]any
	if err := json.Unmarshal(b, &a); err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(slice1, &z); err != nil {
		t.Fatal(err)
	}
	delete(a, "jobs")
	delete(z, "jobs")
	if !reflect.DeepEqual(a, z) {
		t.Error("config-jobs-runs.json differs from config-jobs.json outside jobs")
	}
}

// Jobs at once (MODEL 1.2.4, the Settings of MODEL 4.1): an optional
// top-level jobs_at_once; absent or 0 is the default 2, 1 to 16 is taken
// as it is, anything else is refused with a message.
func TestJobsAtOnce(t *testing.T) {
	c, err := loadJobs(t, oneJob())
	if err != nil || c.JobsAtOnce != 0 || c.Places() != DefaultJobsAtOnce || DefaultJobsAtOnce != 2 {
		t.Fatalf("absent: %+v %v", c, err)
	}
	for _, n := range []int{0, 1, 2, 7, 16} {
		c, err := loadWith(t, func(m map[string]any) { m["jobs_at_once"] = n })
		want := n
		if n == 0 {
			want = 2
		}
		if err != nil || c.Places() != want {
			t.Errorf("%d: %v places %d", n, err, c.Places())
		}
	}
	for _, n := range []int{-1, 17, 100} {
		_, err := loadWith(t, func(m map[string]any) { m["jobs_at_once"] = n })
		want := "jobs_at_once " + strconv.Itoa(n) + " must be a whole number from 1 to 16 (absent or 0 is 2)"
		if err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%d: %v, want %q", n, err, want)
		}
	}
	for _, v := range []any{"2", 2.5, true} {
		if _, err := loadWith(t, func(m map[string]any) { m["jobs_at_once"] = v }); err == nil {
			t.Errorf("%v loads", v)
		}
	}
}

// Every config fixture loads unchanged and none carries jobs_at_once:
// the extension does not write it in this slice (the Settings tab is
// slice 7), so every server runs with the default 2.
func TestNoConfigFixtureHasJobsAtOnce(t *testing.T) {
	paths := []string{"../../../packaging/config.example.json", "../../../panels/plesk/tests/fixtures/config-written-by-0.3.0.json"}
	more, err := filepath.Glob("../../../panels/plesk/tests/fixtures/contract/config*.json")
	if err != nil || len(more) < 3 {
		t.Fatalf("%v %v", more, err)
	}
	for _, p := range append(paths, more...) {
		b, err := os.ReadFile(p)
		if err != nil {
			t.Fatal(err)
		}
		if strings.Contains(string(b), "jobs_at_once") {
			t.Errorf("%s names jobs_at_once", p)
		}
		c, err := Load(write(t, string(b), 0o600))
		if err != nil {
			t.Errorf("%s: %v", p, err)
			continue
		}
		if c.Places() != 2 {
			t.Errorf("%s: %d places", p, c.Places())
		}
	}
}
