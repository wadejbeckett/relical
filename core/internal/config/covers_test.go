package config

import (
	"encoding/json"
	"os"
	"reflect"
	"strings"
	"testing"
)

// Example GUIDs of the panel form.
const (
	guid1 = "6f1c2d3e-0000-4000-8000-000000000001"
	guid2 = "6f1c2d3e-0000-4000-8000-000000000002"
	guid3 = "6f1c2d3e-0000-4000-8000-000000000003"
)

// coversJob is oneJob with covers {kind, items} and except. A nil items
// or except is written as JSON null.
func coversJob(kind string, items, except []any) map[string]any {
	return jobWith(func(j map[string]any) {
		var it any = items
		if items == nil {
			it = nil
		}
		var ex any = except
		if except == nil {
			ex = nil
		}
		j["covers"] = map[string]any{"kind": kind, "items": it}
		j["except"] = ex
	})
}

func strs(v []any) []string {
	out := []string{}
	for _, s := range v {
		out = append(out, s.(string))
	}
	return out
}

// Every kind the screens offer loads with its items and its Except, and
// keeps them on the job as written.
func TestCoversEveryKindLoads(t *testing.T) {
	for _, tc := range []struct {
		what   string
		kind   string
		items  []any
		except []any
	}{
		{"server", CoversServer, []any{}, []any{}},
		{"server with except", CoversServer, []any{}, []any{guid1}},
		{"switched on", CoversSwitchedOn, []any{}, []any{}},
		{"switched on with except", CoversSwitchedOn, []any{}, []any{guid1, guid2}},
		{"one plan", CoversPlans, []any{guid1}, []any{}},
		{"three plans", CoversPlans, []any{guid1, guid2, guid3}, []any{}},
		{"one plan with except", CoversPlans, []any{guid1}, []any{guid2}},
		{"three plans with except", CoversPlans, []any{guid1, guid2, guid3}, []any{guid1}},
		{"one client with except", CoversClients, []any{guid1}, []any{guid2}},
		{"two subscriptions", CoversSubscriptions, []any{guid1, guid2}, []any{}},
	} {
		c, err := loadJobs(t, coversJob(tc.kind, tc.items, tc.except))
		if err != nil {
			t.Errorf("%s: %v", tc.what, err)
			continue
		}
		j := c.Jobs[0]
		if j.Covers.Kind != tc.kind || !reflect.DeepEqual(j.Covers.Items, strs(tc.items)) || !reflect.DeepEqual(j.Except, strs(tc.except)) {
			t.Errorf("%s: covers %+v except %q", tc.what, j.Covers, j.Except)
		}
	}
}

// coversRefusals are the lines of err about covers and except, each
// without what comes before "job j1: ".
func coversRefusals(err error) []string {
	var out []string
	if err == nil {
		return out
	}
	for _, l := range strings.Split(err.Error(), "\n") {
		i := strings.Index(l, "job j1: ")
		if i < 0 {
			continue
		}
		l = l[i+len("job j1: "):]
		if strings.HasPrefix(l, "covers") || strings.HasPrefix(l, "except") {
			out = append(out, l)
		}
	}
	return out
}

// Each refusal of a job's covers and except, with the exact words of its
// message; a job with several faults reports every one.
func TestCoversRefusals(t *testing.T) {
	long := strings.Repeat("a", 65)
	kinds := "(server, switched_on, plan_item, plans, clients, subscriptions)"
	pattern := "(^[0-9a-f][0-9a-f-]{7,63}$)"
	for _, tc := range []struct {
		what string
		job  map[string]any
		want []string
	}{
		{"plan item with items", coversJob("plan_item", []any{"relical-backup"}, []any{}), []string{`covers.kind "plan_item" is not built in this version`}},
		{"plan item without items", coversJob("plan_item", []any{}, []any{}), []string{`covers.kind "plan_item" is not built in this version`}},
		{"switched on with an item", coversJob("switched_on", []any{guid1}, []any{}), []string{"covers.items must be empty when the job covers the subscriptions that have Relical switched on"}},
		{"server with an item", coversJob("server", []any{guid1}, []any{}), []string{"covers.items must be empty when the job covers the whole server"}},
		{"plans with no item", coversJob("plans", []any{}, []any{}), []string{`covers.items must name at least one service plan when covers.kind is "plans"`}},
		{"plans with items null", coversJob("plans", nil, []any{}), []string{`covers.items must name at least one service plan when covers.kind is "plans"`}},
		{"clients with no item", coversJob("clients", []any{}, []any{}), []string{`covers.items must name at least one customer or reseller when covers.kind is "clients"`}},
		{"clients with items null", coversJob("clients", nil, []any{}), []string{`covers.items must name at least one customer or reseller when covers.kind is "clients"`}},
		{"subscriptions with no item", coversJob("subscriptions", []any{}, []any{}), []string{`covers.items must name at least one subscription when covers.kind is "subscriptions"`}},
		{"subscriptions with items null", coversJob("subscriptions", nil, []any{}), []string{`covers.items must name at least one subscription when covers.kind is "subscriptions"`}},
		{"a panel id", coversJob("subscriptions", []any{"17"}, []any{}), []string{`covers.items[0] "17" is not a GUID ` + pattern}},
		{"upper case", coversJob("plans", []any{guid1, "6F1C2D3E-0000-4000-8000-000000000002"}, []any{}), []string{`covers.items[1] "6F1C2D3E-0000-4000-8000-000000000002" is not a GUID ` + pattern}},
		{"65 characters", coversJob("clients", []any{long}, []any{}), []string{`covers.items[0] "` + long + `" is not a GUID ` + pattern}},
		{"an item twice", coversJob("plans", []any{guid1, guid2, guid1}, []any{}), []string{`covers.items[2] "` + guid1 + `" is listed twice`}},
		{"except a panel id", coversJob("server", []any{}, []any{"17"}), []string{`except[0] "17" is not a GUID ` + pattern}},
		{"except a GUID twice", coversJob("plans", []any{guid1}, []any{guid2, guid2}), []string{`except[1] "` + guid2 + `" is listed twice`}},
		{"subscriptions with except", coversJob("subscriptions", []any{guid1}, []any{guid2}), []string{`except must be empty when covers.kind is "subscriptions" (only these subscriptions)`}},
		{"unknown kind", coversJob("everything", []any{}, []any{}), []string{`covers.kind "everything" is not a kind of covers ` + kinds}},
		{"covers left out", jobWith(func(j map[string]any) { delete(j, "covers") }), []string{`covers.kind "" is not a kind of covers ` + kinds}},
		{"two faults", coversJob("plans", []any{"17"}, []any{guid1, "x"}), []string{
			`covers.items[0] "17" is not a GUID ` + pattern,
			`except[1] "x" is not a GUID ` + pattern,
		}},
		{"three faults", coversJob("subscriptions", []any{}, []any{guid1, guid1}), []string{
			`covers.items must name at least one subscription when covers.kind is "subscriptions"`,
			`except[1] "` + guid1 + `" is listed twice`,
			`except must be empty when covers.kind is "subscriptions" (only these subscriptions)`,
		}},
	} {
		_, err := loadJobs(t, tc.job)
		if got := coversRefusals(err); !reflect.DeepEqual(got, tc.want) {
			t.Errorf("%s:\n got %q\nwant %q\n(err %v)", tc.what, got, tc.want, err)
		}
	}
}

// A job of a plans kind with an except decodes strictly into Job and
// encodes back to the same JSON.
func TestCoversRoundTrip(t *testing.T) {
	src := coversJob("plans", []any{guid1, guid2}, []any{guid3})
	if _, err := loadJobs(t, src); err != nil {
		t.Fatal(err)
	}
	b, err := json.Marshal(src)
	if err != nil {
		t.Fatal(err)
	}
	dec := json.NewDecoder(strings.NewReader(string(b)))
	dec.DisallowUnknownFields()
	var j Job
	if err := dec.Decode(&j); err != nil {
		t.Fatal(err)
	}
	out, err := json.Marshal(j)
	if err != nil {
		t.Fatal(err)
	}
	var want, got any
	json.Unmarshal(b, &want)
	json.Unmarshal(out, &got)
	if !reflect.DeepEqual(got, want) {
		t.Errorf("Job encodes the job as\n%s\nit was\n%s", out, b)
	}
}

// ValidGUID is the shared rule of a panel GUID (core-rules.json,
// domain_guids), the one the extension's CoreRules::GUID applies.
func TestValidGUIDSharedRule(t *testing.T) {
	b, err := os.ReadFile("../../../panels/plesk/tests/fixtures/core-rules.json")
	if err != nil {
		t.Fatal(err)
	}
	var r struct {
		DomainGUIDs struct {
			Accept []string `json:"accept"`
			Refuse []string `json:"refuse"`
		} `json:"domain_guids"`
	}
	if err := json.Unmarshal(b, &r); err != nil {
		t.Fatal(err)
	}
	if len(r.DomainGUIDs.Accept) == 0 || len(r.DomainGUIDs.Refuse) == 0 {
		t.Fatal("core-rules.json has no domain_guids")
	}
	for _, g := range r.DomainGUIDs.Accept {
		if !ValidGUID(g) {
			t.Errorf("refused %q", g)
		}
	}
	for _, g := range r.DomainGUIDs.Refuse {
		if ValidGUID(g) {
			t.Errorf("accepted %q", g)
		}
	}
}
