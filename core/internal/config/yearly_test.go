package config

import (
	"bytes"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func yearsKeep(yearly int) map[string]any {
	return map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": yearly, "last": 0, "everything": false}
}

// A job's Keep with the years row alone loads, and its retention carries
// the years to restic's forget.
func TestAJobKeepsYears(t *testing.T) {
	c, err := loadJobs(t, jobWith(func(j map[string]any) { j["keep"] = yearsKeep(2) }))
	if err != nil {
		t.Fatal(err)
	}
	if got, want := c.Jobs[0].Keep.Retention(), (Retention{Yearly: 2}); got != want {
		t.Errorf("retention %+v, want %+v", got, want)
	}
	c, err = loadJobs(t, jobWith(func(j map[string]any) {
		j["keep"] = map[string]any{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 3, "last": 2, "everything": false}
	}))
	if err != nil {
		t.Fatal(err)
	}
	if got, want := c.Jobs[0].Keep.Retention(), (Retention{Daily: 14, Weekly: 8, Monthly: 12, Yearly: 3, Last: 2}); got != want {
		t.Errorf("retention %+v, want %+v", got, want)
	}
}

// A keep without the key yearly, as releases 1 to 3 write it, loads with
// no years.
func TestAJobKeepWithoutYearsReadsZero(t *testing.T) {
	c, err := loadJobs(t, oneJob())
	if err != nil {
		t.Fatal(err)
	}
	if _, ok := oneJob()["keep"].(map[string]any)["yearly"]; ok {
		t.Fatal("the release 1 job carries yearly")
	}
	if c.Jobs[0].Keep.Yearly != 0 || c.Jobs[0].Keep.Retention() != (Retention{Daily: 14, Weekly: 8, Monthly: 12}) {
		t.Errorf("%+v", c.Jobs[0].Keep)
	}
}

// Keep.Yearly is left out of the JSON when 0, so a job of releases 1 to
// 3 encodes back to the keys it was read from.
func TestAJobKeepEncodesYearsOnlyAboveZero(t *testing.T) {
	b, err := json.Marshal(Keep{Daily: 14, Weekly: 8, Monthly: 12})
	if err != nil {
		t.Fatal(err)
	}
	if want := `{"hourly":0,"daily":14,"weekly":8,"monthly":12,"last":0,"everything":false}`; string(b) != want {
		t.Errorf("%s\nwant %s", b, want)
	}
	b, err = json.Marshal(Keep{Yearly: 2})
	if err != nil {
		t.Fatal(err)
	}
	if want := `{"hourly":0,"daily":0,"weekly":0,"monthly":0,"yearly":2,"last":0,"everything":false}`; string(b) != want {
		t.Errorf("%s\nwant %s", b, want)
	}
	b, err = json.Marshal(Retention{Daily: 14, Weekly: 8, Monthly: 12})
	if err != nil {
		t.Fatal(err)
	}
	if want := `{"daily":14,"weekly":8,"monthly":12,"last":0}`; string(b) != want {
		t.Errorf("%s\nwant %s", b, want)
	}
}

func TestAJobKeepYearsRefusals(t *testing.T) {
	for _, tc := range []struct {
		what string
		keep map[string]any
		want string
	}{
		{"yearly 1000", yearsKeep(1000), "job j1: keep.yearly 1000 must be a whole number from 0 to 999"},
		{"yearly -1", map[string]any{"hourly": 0, "daily": 14, "weekly": 0, "monthly": 0, "yearly": -1, "last": 0, "everything": false}, "job j1: keep.yearly -1 must be a whole number from 0 to 999"},
		{"everything with a year", map[string]any{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 1, "last": 0, "everything": true}, "job j1: keep.everything keeps every copy, so keep.yearly must be 0, not 1"},
		{"all six counts 0", yearsKeep(0), "job j1: keep: keep at least one copy: set one count above 0"},
	} {
		_, err := loadJobs(t, jobWith(func(j map[string]any) { j["keep"] = tc.keep }))
		if err == nil || !strings.Contains(err.Error(), tc.want) {
			t.Errorf("%s: err = %v, want %q", tc.what, err, tc.want)
		}
	}
	// Keep everything with every count 0, yearly included, still loads.
	everything := yearsKeep(0)
	everything["everything"] = true
	if _, err := loadJobs(t, jobWith(func(j map[string]any) { j["keep"] = everything })); err != nil {
		t.Errorf("keep everything: %v", err)
	}
}

// The top-level retention, a subscription's override and a subscription's
// retention for a job are a Retention: yearly 0 to MaxRetentionLast,
// counted in the keep-nothing sum.
func TestRetentionYearly(t *testing.T) {
	body := strings.Replace(validJSON, `"server_id"`, `"retention": {"yearly": 2}, "server_id"`, 1)
	c, err := Load(write(t, body, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if c.Retention != (Retention{Yearly: 2}) {
		t.Errorf("retention %+v", c.Retention)
	}
	for r, want := range map[Retention]string{
		{Yearly: 10000}:          "",
		{Yearly: 10001}:          "retention.yearly 10001 must be 0-10000",
		{Daily: 1, Yearly: -1}:   "retention.yearly -1 must be 0-10000",
		{Yearly: 0}:              "retention must keep at least one snapshot",
		{Yearly: 1}:              "",
		{Daily: 14, Yearly: 100}: "",
	} {
		err := r.Validate()
		if (want == "") != (err == nil) || (err != nil && err.Error() != want) {
			t.Errorf("%+v: %v, want %q", r, err, want)
		}
	}
	body = strings.Replace(validJSON, `"server_id"`, `"retention": {"daily": 1, "yearly": 10001}, "server_id"`, 1)
	if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), "retention.yearly 10001 must be 0-10000") {
		t.Errorf("err = %v", err)
	}
}

// keepRules is the keep section of panels/plesk/tests/fixtures/core-rules.json.
type keepRules struct {
	Keep struct {
		About  string            `json:"about"`
		Accept []json.RawMessage `json:"accept"`
		Refuse []json.RawMessage `json:"refuse"`
	} `json:"keep"`
}

// Every keep the shared rules accept loads as a job's keep, and every
// keep they refuse is refused, so the extension's mirror of the rules
// follows the core's.
func TestSharedKeepRules(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "core-rules.json"))
	if err != nil {
		t.Fatal(err)
	}
	var r keepRules
	if err := json.Unmarshal(b, &r); err != nil {
		t.Fatal(err)
	}
	if r.Keep.About == "" || len(r.Keep.Accept) == 0 || len(r.Keep.Refuse) == 0 {
		t.Fatal("core-rules.json has no keep section")
	}
	check := func(raw json.RawMessage) error {
		var keep map[string]any
		dec := json.NewDecoder(bytes.NewReader(raw))
		dec.UseNumber()
		if err := dec.Decode(&keep); err != nil {
			t.Fatalf("%s: %v", raw, err)
		}
		_, err := loadJobs(t, jobWith(func(j map[string]any) { j["keep"] = keep }))
		return err
	}
	for _, raw := range r.Keep.Accept {
		if err := check(raw); err != nil {
			t.Errorf("accept %s: %v", raw, err)
		}
	}
	for _, raw := range r.Keep.Refuse {
		if err := check(raw); err == nil || !strings.Contains(err.Error(), "keep") {
			t.Errorf("refuse %s: %v", raw, err)
		}
	}
}
