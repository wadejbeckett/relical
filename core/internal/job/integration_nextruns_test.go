//go:build integration

package job

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"sync"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// TestRealKeptInAYearIsResticsForget proves KeptInAYear against restic
// itself: a year of a Runs' runs is made as job j1's snapshots, one
// restic backup --time per run, and for each Keep restic forget --dry-run
// with the job's own forget arguments says what it would keep. The number
// it keeps must be KeptInAYear's, and the sheet's (SCREENS-3 6g), and its
// oldest kept snapshot must be KeptInAYear's oldest. A dry run removes
// nothing, so one repository serves every Keep of its Runs.
//
// Restic runs with TZ=UTC, so the times of --time and the hours, days,
// weeks, months and years it groups by are read in UTC, the zone the
// sheet's examples are given in, whatever the zone of this computer.
func TestRealKeptInAYearIsResticsForget(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	for _, c := range []struct {
		name  string
		r     config.Runs
		end   time.Time
		cases []keepCase
	}{
		{"daily 01:00", nrDaily("01:00"), utc(2026, 11, 13, 1, 0), []keepCase{
			{keepOf(0, 14, 8, 12, 0, 0), 29, 7608},
			{keepOf(0, 14, 8, 0, 0, 0), 19, 1128},
			{keepOf(0, 7, 0, 0, 0, 0), 7, 144},
			{keepOf(0, 0, 0, 0, 3, 0), 3, 8736},
			{keepOf(0, 0, 0, 0, 1, 0), 1, 0},
			{keepOf(0, 0, 0, 0, 0, 10), 10, 216},
			{keepOf(0, 7, 8, 12, 0, 0), 24, 7608},
		}},
		{"every 6 hours at 0", nrHours(6, 0), utc(2026, 11, 12, 12, 0), []keepCase{
			{keepOf(24, 14, 8, 12, 0, 0), 46, 7578},
			{keepOf(0, 14, 8, 12, 0, 0), 29, 7578},
		}},
		{"weekly sunday 01:00", nrWeekly("sunday", "01:00"), utc(2026, 11, 15, 1, 0), []keepCase{
			{keepOf(0, 14, 8, 12, 0, 0), 22, 7728},
		}},
		{"monthly 1 01:00", nrMonthly("1", "01:00"), utc(2026, 12, 1, 1, 0), []keepCase{
			{keepOf(0, 14, 8, 12, 0, 0), 12, 8016},
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			run, host := yearOfRuns(t, bin, c.r, time.UTC, c.end, c.end.AddDate(-1, 0, 0))
			checkKeptInAYear(t, run, host, c.r, time.UTC, c.end, c.cases)
		})
	}
}

// The hourly runs of the sheet's demo-2 shape (every hour at minute 0,
// Keep 24 hours and 7 days) against restic. A year of them is 8,760
// snapshots, which takes restic too long for make integration on a
// loaded computer, so restic gets the runs of the last ten days only:
// the Keep's counts are all used up within the last eight, so restic
// keeps the same runs of these as of the whole year, and its count and
// oldest must be KeptInAYear's of the whole year.
// TestRealKeptInAYearOfHourlyRuns gives restic the whole year.
func TestRealKeptInAYearIsResticsForgetHourly(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	r, end := nrHours(1, 0), utc(2026, 11, 12, 11, 0)
	run, host := yearOfRuns(t, bin, r, time.UTC, end, end.AddDate(0, 0, -10))
	checkKeptInAYear(t, run, host, r, time.UTC, end, []keepCase{{keepOf(24, 7, 0, 0, 0, 0), 29, 132}, {keepOf(24, 0, 0, 0, 0, 0), 24, 23}})
}

// TestRealKeptInAYearOfHourlyRuns is the hourly case with the whole year
// of 8,760 snapshots. It runs only by its own name with
// RELICAL_YEAR_OF_HOURLY=1 (an hour or more on a loaded computer):
//
//	RELICAL_YEAR_OF_HOURLY=1 RELICAL_RESTIC=... go test -tags integration ./internal/job/ -run TestRealKeptInAYearOfHourlyRuns -timeout 4h
func TestRealKeptInAYearOfHourlyRuns(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" || os.Getenv("RELICAL_YEAR_OF_HOURLY") != "1" {
		t.Skip("RELICAL_RESTIC and RELICAL_YEAR_OF_HOURLY=1 not set: run by its own name")
	}
	r, end := nrHours(1, 0), utc(2026, 11, 12, 11, 0)
	run, host := yearOfRuns(t, bin, r, time.UTC, end, end.AddDate(-1, 0, 0))
	checkKeptInAYear(t, run, host, r, time.UTC, end, []keepCase{{keepOf(24, 7, 0, 0, 0, 0), 29, 132}, {keepOf(24, 0, 0, 0, 0, 0), 24, 23}})
}

// The hourly runs in a zone that is not UTC, across a clock change:
// restic runs with TZ=Europe/Berlin, so --time is read in Berlin and
// each snapshot keeps the offset it was made with, and its hours and
// days are Berlin's, as KeptInAYear's are with loc Berlin. The runs of
// the last ten days before 30 October 2026 11:00 UTC cross the change
// of 25 October, when 02:00 comes twice and runs once (at 01:00 UTC,
// which is what restic reads "2026-10-25 02:00:00" as). The Keeps'
// counts are used up within those ten days. In UTC the same Keeps
// would keep their oldest at 132 and 180 hours.
func TestRealKeptInAYearInTheServersZone(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	r, end := nrHours(1, 0), utc(2026, 10, 30, 11, 0)
	run, host := yearOfRuns(t, bin, r, berlin, end, end.AddDate(0, 0, -10))
	checkKeptInAYear(t, run, host, r, berlin, end, []keepCase{{keepOf(24, 7, 0, 0, 0, 0), 29, 134}, {keepOf(0, 9, 0, 0, 0, 0), 9, 182}})
}

type keepCase struct {
	keep   config.Keep
	kept   int
	oldest int
}

// checkKeptInAYear compares, for each Keep, what restic's forget would
// keep of run's snapshots with KeptInAYear of r's year ending at end in
// loc and with the sheet's numbers.
func checkKeptInAYear(t *testing.T, run restic.Runner, host string, r config.Runs, loc *time.Location, end time.Time, cases []keepCase) {
	t.Helper()
	for _, k := range cases {
		kept, oldest := KeptInAYear(r, k.keep, loc, end)
		hours := int(end.Sub(oldest) / time.Hour)
		if kept != k.kept || hours != k.oldest {
			t.Errorf("%+v: KeptInAYear keeps %d, the oldest %d hours old; want %d, %d", k.keep, kept, hours, k.kept, k.oldest)
		}
		times := resticWouldKeep(t, run, host, loc, k.keep)
		if len(times) != k.kept || len(times) != kept {
			t.Errorf("%+v: restic keeps %d, KeptInAYear %d, want %d", k.keep, len(times), kept, k.kept)
			continue
		}
		first := times[0]
		for _, tm := range times {
			if tm.Before(first) {
				first = tm
			}
		}
		if !first.Equal(oldest) {
			t.Errorf("%+v: restic's oldest kept is %v, KeptInAYear's %v", k.keep, first, oldest)
		}
		t.Logf("%+v: restic keeps %d, the oldest %v (%d hours before the end)", k.keep, len(times), first.UTC(), int(end.Sub(first)/time.Hour))
	}
}

// yearOfRuns makes, in a fresh repository, one snapshot of job j1 for
// each run of r in loc with from < run <= end (from a year before end:
// the runs KeptInAYear counts), each with restic backup --time at the
// run, restic running in loc's zone, and returns the repository's
// runner and the host the snapshots were made under.
func yearOfRuns(t *testing.T, bin string, r config.Runs, loc *time.Location, end, from time.Time) (restic.Runner, string) {
	t.Helper()
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repos := t.TempDir()
	e.Cfg.Destinations["other"] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	sub := e.Inv.Subscriptions[0]
	e.Inv.Subscriptions = e.Inv.Subscriptions[:1]
	run, err := e.openRepo(ctx, sub)
	if err != nil {
		t.Fatal(err)
	}
	env := map[string]string{"TZ": loc.String()}
	for k, v := range run.Env {
		env[k] = v
	}
	run.Env = env
	src := t.TempDir()
	if err := os.WriteFile(filepath.Join(src, "index.html"), []byte("a year of runs"), 0o644); err != nil {
		t.Fatal(err)
	}
	start := from
	var runs []time.Time
	for _, s := range slotsOf(r, loc, localDay(start.In(loc)).AddDate(0, 0, -1), 368) {
		if s.After(start) && !s.After(end) {
			runs = append(runs, s)
		}
	}
	began := time.Now()
	tags := []string{FilesTag, "job:j1", JobTag}
	first, err := run.Backup(ctx, []string{src}, tags, nil, "--time", runs[0].In(loc).Format("2006-01-02 15:04:05"))
	if err != nil {
		t.Fatal(err)
	}
	// The other runs reuse the first as their parent, so none lists the
	// snapshots, and run a few at a time: restic's backup takes a shared
	// lock.
	work := make(chan time.Time)
	errs := make(chan error, len(runs))
	var wg sync.WaitGroup
	for w := 0; w < 6; w++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for s := range work {
				if _, err := run.Backup(ctx, []string{src}, tags, nil, "--time", s.In(loc).Format("2006-01-02 15:04:05"), "--parent", first.SnapshotID); err != nil {
					errs <- err
				}
			}
		}()
	}
	for _, s := range runs[1:] {
		work <- s
	}
	close(work)
	wg.Wait()
	close(errs)
	for err := range errs {
		t.Fatal(err)
	}
	snaps, err := run.Snapshots(ctx, "job:j1")
	if err != nil || len(snaps) != len(runs) {
		t.Fatalf("%d snapshots of %d runs: %v", len(snaps), len(runs), err)
	}
	t.Logf("%d snapshots made in %v", len(runs), time.Since(began).Round(time.Second))
	return run, e.Cfg.ServerID
}

// resticWouldKeep runs restic forget with the job's own arguments for
// keep, as a dry run in loc's zone, and returns the times of the
// snapshots it would keep, which must be of one group.
func resticWouldKeep(t *testing.T, run restic.Runner, host string, loc *time.Location, keep config.Keep) []time.Time {
	t.Helper()
	args, err := restic.ForgetJobArgs(GroupBy, "job:j1", host, keep.Retention(), false)
	if err != nil {
		t.Fatal(err)
	}
	args = append(args, "--dry-run", "--json")
	cmd := exec.Command(run.Bin, args...)
	cmd.Env = []string{
		"PATH=" + os.Getenv("PATH"),
		"TZ=" + loc.String(),
		"RESTIC_REPOSITORY=" + run.Repository,
		"RESTIC_PASSWORD_FILE=" + run.PasswordFile,
		"RESTIC_CACHE_DIR=" + run.CacheDir,
	}
	out, err := cmd.Output()
	if err != nil {
		t.Fatalf("restic %v: %v: %s", args, err, out)
	}
	var groups []struct {
		Keep []struct {
			Time time.Time `json:"time"`
		} `json:"keep"`
	}
	if err := json.Unmarshal(out, &groups); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	if len(groups) != 1 {
		t.Fatalf("%d groups: %s", len(groups), out)
	}
	var times []time.Time
	for _, s := range groups[0].Keep {
		times = append(times, s.Time)
	}
	return times
}
