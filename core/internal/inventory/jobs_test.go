package inventory

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// keepEverything is the extension's Inventory::KEEP_EVERYTHING: the
// retention of a subscription whose settings file cannot be read.
var keepEverything = map[string]int{"daily": 10000, "weekly": 10000, "monthly": 10000, "last": 10000}

// A subscription may list the jobs that cover it, each with its own
// retention for this subscription or null for the job's Keep.
func TestSubscriptionJobs(t *testing.T) {
	inv, err := load(context.Background(), cfgWith(list(
		sub(map[string]any{"jobs": []map[string]any{{"id": "j1", "retention": nil}}}),
		sub(map[string]any{"id": "18", "name": "other.example.test", "mail_domains": []string{"other.example.test"},
			"databases": []map[string]string{}, "jobs": []map[string]any{{"id": "j1", "retention": keepEverything}, {"id": "j-two", "retention": map[string]int{"hourly": 3, "daily": 0, "weekly": 0, "monthly": 0, "last": 0}}}}),
		sub(map[string]any{"id": "19", "name": "third.example.test", "mail_domains": []string{"third.example.test"}, "databases": []map[string]string{}}),
	)))
	if err != nil {
		t.Fatal(err)
	}
	first, _ := inv.Find("example.test")
	if len(first.Jobs) != 1 || first.Jobs[0].ID != "j1" || first.Jobs[0].Retention != nil {
		t.Errorf("%+v", first.Jobs)
	}
	other, _ := inv.Find("other.example.test")
	if len(other.Jobs) != 2 || other.Jobs[0].Retention == nil ||
		*other.Jobs[0].Retention != (config.Retention{Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}) ||
		*other.Jobs[1].Retention != (config.Retention{Hourly: 3}) {
		t.Errorf("%+v", other.Jobs)
	}
	if third, _ := inv.Find("third.example.test"); third.Jobs != nil {
		t.Errorf("%+v", third.Jobs)
	}
	if j, ok := other.Job("j-two"); !ok || j.ID != "j-two" {
		t.Errorf("Job(j-two) = %+v %v", j, ok)
	}
	if _, ok := first.Job("j-two"); ok {
		t.Error("Job(j-two) found in a subscription that does not list it")
	}
}

// KEEP_EVERYTHING is accepted for a job although a job's own Keep is 0
// to 999 per count: the extension writes it when a subscription's
// settings cannot be read, so nothing is forgotten until they can.
func TestSubscriptionJobRetentionAcceptsKeepEverything(t *testing.T) {
	_, err := load(context.Background(), cfgWith(list(sub(map[string]any{"jobs": []map[string]any{{"id": "j1", "retention": keepEverything}}}))))
	if err != nil {
		t.Fatal(err)
	}
}

func TestSubscriptionJobRefusals(t *testing.T) {
	for name, tc := range map[string]struct {
		jobs any
		want string
	}{
		"bad id":          {[]map[string]any{{"id": "x1", "retention": nil}}, `jobs[0].id: "x1" must match ^j[a-z0-9-]{1,31}$`},
		"empty id":        {[]map[string]any{{"id": "", "retention": nil}}, `jobs[0].id: "" must match`},
		"listed twice":    {[]map[string]any{{"id": "j1", "retention": nil}, {"id": "j1", "retention": nil}}, `jobs[1].id: "j1" is listed twice`},
		"keeps nothing":   {[]map[string]any{{"id": "j1", "retention": map[string]int{"daily": 0}}}, "jobs[0].retention: retention must keep at least one snapshot"},
		"last too large":  {[]map[string]any{{"id": "j1", "retention": map[string]int{"daily": 1, "last": 10001}}}, "jobs[0].retention: retention.last 10001 must be 0-10000"},
		"hourly negative": {[]map[string]any{{"id": "j1", "retention": map[string]int{"daily": 1, "hourly": -1}}}, "jobs[0].retention:"},
	} {
		_, err := load(context.Background(), cfgWith(list(sub(map[string]any{"jobs": tc.jobs}))))
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", name, err, tc.want)
		}
	}
	// An unknown key in an entry fails the inventory's strict decoding.
	_, err := load(context.Background(), cfgWith(list(sub(map[string]any{"jobs": []map[string]any{{"id": "j1", "retention": nil, "keep": 1}}}))))
	if err == nil || !strings.Contains(err.Error(), "unknown field") {
		t.Errorf("unknown key: %v", err)
	}
}

// CoveredBy lists, in inventory order, the subscriptions whose jobs name
// the job; none for a job no entry names.
func TestCoveredBy(t *testing.T) {
	inv, err := load(context.Background(), cfgWith(list(
		sub(map[string]any{"jobs": []map[string]any{{"id": "j1", "retention": nil}}}),
		sub(map[string]any{"id": "18", "name": "other.example.test", "mail_domains": []string{"other.example.test"},
			"databases": []map[string]string{}, "jobs": []map[string]any{{"id": "j2", "retention": nil}}}),
		sub(map[string]any{"id": "19", "name": "third.example.test", "mail_domains": []string{"third.example.test"},
			"databases": []map[string]string{}, "jobs": []map[string]any{{"id": "j2", "retention": nil}, {"id": "j1", "retention": nil}}}),
	)))
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, s := range inv.CoveredBy("j1") {
		names = append(names, s.Name)
	}
	if strings.Join(names, " ") != "example.test third.example.test" {
		t.Errorf("j1 covers %q", names)
	}
	if got := inv.CoveredBy("j9"); len(got) != 0 {
		t.Errorf("j9 covers %+v", got)
	}
}

// A subscription is job-only when it has no 0.3.0 feature, no archive
// and a job; the 0.3.0 runs' inventory leaves exactly those out and
// keeps the rest in order.
func TestWithout030JobOnly(t *testing.T) {
	j1 := []SubscriptionJob{{ID: "j1"}}
	inv := Inventory{Subscriptions: []Subscription{
		{Name: "a.example.test", Features: []string{"mail"}, Jobs: j1},
		{Name: "b.example.test", Jobs: j1},
		{Name: "c.example.test", Archive: &Archive{}, Jobs: j1},
		{Name: "d.example.test"},
		{Name: "e.example.test", Features: []string{"files"}},
	}}
	var names []string
	for _, s := range inv.Without030JobOnly().Subscriptions {
		names = append(names, s.Name)
	}
	if strings.Join(names, " ") != "a.example.test c.example.test d.example.test e.example.test" {
		t.Errorf("kept %q", names)
	}
	if len(inv.Subscriptions) != 5 {
		t.Errorf("the inventory itself changed: %d", len(inv.Subscriptions))
	}
}

// The skipped lines about a job-only subscription go with it, invalid or
// not; a line with an empty name, about a subscription that is not
// listed, or about one the 0.3.0 runs keep, stays.
func TestWithout030JobOnlyDropsItsSkippedLines(t *testing.T) {
	j1 := []SubscriptionJob{{ID: "j1"}}
	inv := Inventory{
		Subscriptions: []Subscription{
			{Name: "a.example.test", Features: []string{"mail"}, Jobs: j1},
			{Name: "b.example.test", Jobs: j1},
		},
		Skipped: []Skip{
			{Name: "b.example.test", Reason: "website files: not backed up: x", Invalid: true},
			{Name: "", Reason: "backup jobs: the job records cannot be read: x", Invalid: true},
			{Name: "b.example.test", Reason: "database b_pg: postgresql databases are not supported"},
			{Name: "gone.example.test", Reason: "invalid inventory entry: x", Invalid: true},
			{Name: "a.example.test", Reason: "website files: not backed up: y", Invalid: true},
		},
	}
	var got []string
	for _, s := range inv.Without030JobOnly().Skipped {
		got = append(got, s.Name+": "+s.Reason)
	}
	want := ": backup jobs: the job records cannot be read: x|gone.example.test: invalid inventory entry: x|a.example.test: website files: not backed up: y"
	if strings.Join(got, "|") != want {
		t.Errorf("kept %q", got)
	}
	if len(inv.Skipped) != 5 {
		t.Errorf("the inventory itself changed: %d", len(inv.Skipped))
	}
}

// A line marked jobs_only (what only the subscription's jobs back up,
// such as Website files a job ticks while the 0.3.0 scope does not) is
// no part of the 0.3.0 view when it names a listed subscription that
// carries jobs. A mark on a line with an empty name, about a subscription
// that is not listed, or about one without jobs is not honoured: the
// line stays a 0.3.0 line. The inventory itself keeps every line.
func TestWithout030JobOnlyDropsJobsOnlyLines(t *testing.T) {
	j1 := []SubscriptionJob{{ID: "j1"}}
	inv := Inventory{
		Subscriptions: []Subscription{
			{Name: "a.example.test", Features: []string{"db"}, Jobs: j1},
			{Name: "c.example.test", Features: []string{"db"}},
			{Name: "m.example.test", Archive: &Archive{}, Jobs: j1},
		},
		Skipped: []Skip{
			{Name: "a.example.test", Reason: "website files: not backed up: x", Invalid: true, JobsOnly: true},
			{Name: "a.example.test", Reason: "website files: not backed up: y", Invalid: true},
			{Name: "", Reason: "z", Invalid: true, JobsOnly: true},
			{Name: "gone.example.test", Reason: "w", Invalid: true, JobsOnly: true},
			{Name: "c.example.test", Reason: "v", Invalid: true, JobsOnly: true},
			{Name: "m.example.test", Reason: "website files: not backed up: u", Invalid: true, JobsOnly: true},
		},
	}
	var got []string
	for _, s := range inv.Without030JobOnly().Skipped {
		got = append(got, s.Name+": "+s.Reason)
	}
	want := "a.example.test: website files: not backed up: y|: z|gone.example.test: w|c.example.test: v"
	if strings.Join(got, "|") != want {
		t.Errorf("kept %q", got)
	}
	if len(inv.Skipped) != 6 {
		t.Errorf("the inventory itself changed: %d", len(inv.Skipped))
	}
}

// Only a JSON true marks a line jobs_only, as for invalid.
func TestSkipJobsOnlyIsOnlyAJSONTrue(t *testing.T) {
	for in, want := range map[string]bool{
		`{"name": "a.example.test", "reason": "r", "jobs_only": true}`:   true,
		`{"name": "a.example.test", "reason": "r", "jobs_only": "true"}`: false,
		`{"name": "a.example.test", "reason": "r", "jobs_only": 1}`:      false,
		`{"name": "a.example.test", "reason": "r"}`:                      false,
	} {
		var s Skip
		if err := json.Unmarshal([]byte(in), &s); err != nil || s.JobsOnly != want {
			t.Errorf("%s: %+v %v", in, s, err)
		}
	}
}
