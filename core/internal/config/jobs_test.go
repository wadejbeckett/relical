package config

import (
	"encoding/json"
	"os"
	"strings"
	"testing"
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
		{"mail", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"mail"} })}, `job j1: sources: "mail" is not built in this version`},
		{"panel-config", []map[string]any{jobWith(func(j map[string]any) { j["sources"] = []any{"files", "panel-config"} })}, `job j1: sources: "panel-config" is not built in this version`},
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
		{"keep everything", []map[string]any{jobWith(func(j map[string]any) {
			j["keep"] = map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 0, "everything": true}
		})}, "job j1: keep.everything is not built in this version"},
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
		})}, `job j1: covers.kind "subscriptions" is not built in this version`},
		{"covers unknown", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "everything", "items": []any{}}
		})}, `job j1: covers.kind "everything" is not a kind of covers`},
		{"covers left out", []map[string]any{jobWith(func(j map[string]any) { delete(j, "covers") })}, `job j1: covers.kind "" is not a kind of covers`},
		{"whole server with items", []map[string]any{jobWith(func(j map[string]any) {
			j["covers"] = map[string]any{"kind": "server", "items": []any{"17"}}
		})}, "job j1: covers.items must be empty when the job covers the whole server"},
		{"except", []map[string]any{jobWith(func(j map[string]any) { j["except"] = []any{"17"} })}, "job j1: except is not built in this version"},
		{"backup type full", []map[string]any{jobWith(func(j map[string]any) { j["backup_type"] = "full" })}, `job j1: backup_type "full" is not built in this version (only "incremental")`},
		{"runs", []map[string]any{jobWith(func(j map[string]any) {
			j["runs"] = map[string]any{"every": "day", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}
		})}, "job j1: runs is not built in this version (a job runs only when Run now is pressed)"},
		{"warn hours", []map[string]any{jobWith(func(j map[string]any) { j["warn_hours"] = 48 })}, "job j1: warn_hours is not built in this version"},
		{"customers may restore", []map[string]any{jobWith(func(j map[string]any) { j["customers_may_restore"] = true })}, "job j1: customers_may_restore is not built in this version"},
		{"notify", []map[string]any{jobWith(func(j map[string]any) { j["notify"] = "admin@example.test" })}, "job j1: notify is not built in this version"},
		{"turned off", []map[string]any{jobWith(func(j map[string]any) { j["enabled"] = false })}, "job j1: enabled false (a job turned off) is not built in this version"},
	} {
		_, err := loadJobs(t, tc.jobs...)
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", tc.what, err, tc.want)
		}
	}
}

// An unknown key in a job, its covers or its keep is refused like any
// other unknown key of the config.
func TestJobUnknownKeysAreRefused(t *testing.T) {
	for _, change := range []func(j map[string]any){
		func(j map[string]any) { j["type"] = "restore-points" },
		func(j map[string]any) { j["covers"].(map[string]any)["plans"] = []any{} },
		func(j map[string]any) { j["keep"].(map[string]any)["yearly"] = 1 },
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
