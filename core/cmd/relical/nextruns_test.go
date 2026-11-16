package main

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/job"
)

const (
	nrRuns = `{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}`
	nrKeep = `{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": false}`
)

// nextRunsClock sets the test clock to Thursday 12 November 2026 10:20
// UTC and the zone of the Runs to loc, as TestGoldenReportJobsRuns does.
func nextRunsClock(t *testing.T, loc *time.Location) {
	t.Helper()
	saved := dueLocation
	dueLocation = loc
	t.Cleanup(func() { dueLocation = saved })
	t.Setenv(clock.TestEnvVar, "1")
	t.Setenv(clock.TestNowVar, "1794478800")
}

func berlinZone(t *testing.T) *time.Location {
	t.Helper()
	l, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	return l
}

// next-runs at the contract's test clock, in a zone an hour ahead of
// UTC, prints the contract's next-runs.json: the golden, and every key
// and value by decoded value too (the golden compares only contract
// constants exactly). It reads no file: the config is missing, and
// restic is a path that does not exist.
func TestGoldenNextRuns(t *testing.T) {
	nextRunsClock(t, berlinZone(t))
	t.Setenv("PATH", t.TempDir())
	missing := filepath.Join(t.TempDir(), "missing.json")
	var outs []string
	for i := 0; i < 2; i++ {
		code, out, errs := runCLIErr("-config", missing, "next-runs", "--runs", nrRuns, "--keep", nrKeep)
		if code != 0 || errs != "" {
			t.Fatalf("exit %d: %s%s", code, out, errs)
		}
		outs = append(outs, out)
	}
	if outs[0] != outs[1] {
		t.Errorf("two runs differ:\n%s\n%s", outs[0], outs[1])
	}
	golden(t, "cli/next-runs.json", outs[0])
	b, err := os.ReadFile(filepath.Join(cliFixtureDir, "cli", "next-runs.json"))
	if err != nil {
		t.Fatal(err)
	}
	var got, want map[string]any
	if err := json.Unmarshal([]byte(outs[0]), &got); err != nil {
		t.Fatal(err)
	}
	if err := json.Unmarshal(b, &want); err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("printed\n%s\nthe fixture\n%s", outs[0], b)
	}
	if strings.Contains(outs[0], "missing.json") {
		t.Errorf("read the config: %s", outs[0])
	}
}

// Without --keep, and with Keep everything, the year's numbers are null:
// the page's line is then fixed text.
func TestNextRunsWithoutTheYearsNumbers(t *testing.T) {
	nextRunsClock(t, time.UTC)
	missing := filepath.Join(t.TempDir(), "missing.json")
	for _, extra := range [][]string{{}, {"--keep", `{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": true}`}} {
		args := append([]string{"-config", missing, "next-runs", "--runs", nrRuns}, extra...)
		code, out, errs := runCLIErr(args...)
		if code != 0 {
			t.Fatalf("%q: exit %d: %s%s", extra, code, out, errs)
		}
		var got map[string]any
		if err := json.Unmarshal([]byte(out), &got); err != nil {
			t.Fatal(err)
		}
		k, hasK := got["kept"]
		h, hasH := got["oldest_hours"]
		if !hasK || !hasH || k != nil || h != nil {
			t.Errorf("%q: %s", extra, out)
		}
		var nr job.NextRuns
		if err := json.Unmarshal([]byte(out), &nr); err != nil || strings.Join(nr.Slots, " ") != "2026-11-13T01:00:00Z 2026-11-14T01:00:00Z 2026-11-15T01:00:00Z" ||
			strings.Join(nr.SlotsLocal, " ") != strings.Join(nr.Slots, " ") {
			t.Errorf("%q: %v %s", extra, err, out)
		}
	}
}

// Every refusal of next-runs is a usage error (exit 2) naming its flag,
// with nothing on stdout.
func TestNextRunsRefusals(t *testing.T) {
	nextRunsClock(t, time.UTC)
	missing := filepath.Join(t.TempDir(), "missing.json")
	for _, c := range []struct {
		name string
		args []string
		flag string
	}{
		{"no --runs", []string{}, "--runs"},
		{"no --runs, with --keep", []string{"--keep", nrKeep}, "--runs"},
		{"runs not JSON", []string{"--runs", "daily"}, "--runs"},
		{"runs empty", []string{"--runs", ""}, "--runs"},
		{"runs null", []string{"--runs", "null"}, "--runs"},
		{"runs a list", []string{"--runs", "[" + nrRuns + "]"}, "--runs"},
		{"runs two objects", []string{"--runs", nrRuns + nrRuns}, "--runs"},
		{"runs and more", []string{"--runs", nrRuns + " 1"}, "--runs"},
		{"runs unknown key", []string{"--runs", `{"every": "daily", "at": "01:00", "zone": "UTC"}`}, "--runs"},
		{"runs yearly", []string{"--runs", `{"every": "yearly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}`}, "--runs"},
		{"runs hours 5", []string{"--runs", `{"every": "hours", "hours": 5, "minute": 0, "at": "", "weekday": "", "month_day": ""}`}, "--runs"},
		{"runs a key its form does not use", []string{"--runs", `{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "monday", "month_day": ""}`}, "--runs"},
		{"runs a string hours", []string{"--runs", `{"every": "hours", "hours": "6", "minute": 0}`}, "--runs"},
		{"keep nothing", []string{"--runs", nrRuns, "--keep", `{"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}`}, "--keep"},
		{"keep unknown key", []string{"--runs", nrRuns, "--keep", `{"daily": 7, "decades": 1}`}, "--keep"},
		{"keep 1000", []string{"--runs", nrRuns, "--keep", `{"hourly": 0, "daily": 1000, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}`}, "--keep"},
		{"keep null", []string{"--runs", nrRuns, "--keep", "null"}, "--keep"},
		{"keep everything with a count", []string{"--runs", nrRuns, "--keep", `{"daily": 7, "everything": true}`}, "--keep"},
	} {
		code, out, errs := runCLIErr(append([]string{"-config", missing, "next-runs"}, c.args...)...)
		// The usage text after the message names both flags, so the
		// flag is looked for in the message alone: the first line.
		msg, _, _ := strings.Cut(errs, "\n")
		names := strings.HasPrefix(msg, "next-runs "+c.flag+": ")
		if !hasArg(c.args, "--runs") {
			names = msg == "next-runs needs --runs"
		}
		if code != 2 || out != "" || !names || !strings.Contains(errs, "usage: relical") {
			t.Errorf("%s: exit %d, want 2 naming %s: %s%s", c.name, code, c.flag, out, errs)
		}
	}
}

// hasArg reports whether args holds the flag name.
func hasArg(args []string, name string) bool {
	for _, a := range args {
		if a == name {
			return true
		}
	}
	return false
}
