package job

import (
	"fmt"
	"math"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

func nrDaily(at string) config.Runs { return config.Runs{Every: config.RunsDaily, At: at} }

func nrHours(n, minute int) config.Runs {
	return config.Runs{Every: config.RunsHours, Hours: n, Minute: minute}
}

func nrWeekly(day, at string) config.Runs {
	return config.Runs{Every: config.RunsWeekly, Weekday: day, At: at}
}

func nrMonthly(day, at string) config.Runs {
	return config.Runs{Every: config.RunsMonthly, MonthDay: day, At: at}
}

func utc(y int, m time.Month, d, h, mi int) time.Time {
	return time.Date(y, m, d, h, mi, 0, 0, time.UTC)
}

func fmtSlots(ts []time.Time) string {
	s := ""
	for i, t := range ts {
		if i > 0 {
			s += " "
		}
		s += t.Format(time.RFC3339)
	}
	return s
}

// The next three slots of each form, from Thursday 12 November 2026
// 10:20 UTC: the examples of the Next runs line (SCREENS-3 6e).
func TestNextSlots(t *testing.T) {
	now := utc(2026, 11, 12, 10, 20)
	for _, c := range []struct {
		name string
		r    config.Runs
		want []time.Time
	}{
		{"daily 01:00", nrDaily("01:00"), []time.Time{utc(2026, 11, 13, 1, 0), utc(2026, 11, 14, 1, 0), utc(2026, 11, 15, 1, 0)}},
		{"every 6 hours at 0", nrHours(6, 0), []time.Time{utc(2026, 11, 12, 12, 0), utc(2026, 11, 12, 18, 0), utc(2026, 11, 13, 0, 0)}},
		{"weekly sunday 01:00", nrWeekly("sunday", "01:00"), []time.Time{utc(2026, 11, 15, 1, 0), utc(2026, 11, 22, 1, 0), utc(2026, 11, 29, 1, 0)}},
		{"monthly 1 01:00", nrMonthly("1", "01:00"), []time.Time{utc(2026, 12, 1, 1, 0), utc(2027, 1, 1, 1, 0), utc(2027, 2, 1, 1, 0)}},
		{"monthly last 01:00", nrMonthly("last", "01:00"), []time.Time{utc(2026, 11, 30, 1, 0), utc(2026, 12, 31, 1, 0), utc(2027, 1, 31, 1, 0)}},
	} {
		got := NextSlots(c.r, time.UTC, now, 3)
		if fmtSlots(got) != fmtSlots(c.want) {
			t.Errorf("%s: %s, want %s", c.name, fmtSlots(got), fmtSlots(c.want))
		}
	}
}

// A present exactly on a slot gives the next one first: Next never
// returns its own instant.
func TestNextSlotsFromASlot(t *testing.T) {
	got := NextSlots(nrDaily("01:00"), time.UTC, utc(2026, 11, 13, 1, 0), 3)
	want := []time.Time{utc(2026, 11, 14, 1, 0), utc(2026, 11, 15, 1, 0), utc(2026, 11, 16, 1, 0)}
	if fmtSlots(got) != fmtSlots(want) {
		t.Errorf("%s, want %s", fmtSlots(got), fmtSlots(want))
	}
	got = NextSlots(nrHours(6, 0), time.UTC, utc(2026, 11, 12, 12, 0), 1)
	if fmtSlots(got) != utc(2026, 11, 12, 18, 0).Format(time.RFC3339) {
		t.Errorf("every 6 hours from 12:00: %s", fmtSlots(got))
	}
}

// Across the March change in Europe/Berlin the slots of a daily 02:30
// are what Next gives, one after the other: the timer's rule. 02:30 on
// 29 March 2026 does not exist, and time.Date makes it 03:30 summer
// time.
func TestNextSlotsAcrossTheMarchChange(t *testing.T) {
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	r := nrDaily("02:30")
	now := time.Date(2026, 3, 27, 12, 0, 0, 0, berlin)
	got := NextSlots(r, berlin, now, 4)
	var want []time.Time
	at := now
	for i := 0; i < 4; i++ {
		s, ok := Next(r, berlin, at)
		if !ok {
			t.Fatal("no next slot")
		}
		want = append(want, s)
		at = s
	}
	if fmtSlots(got) != fmtSlots(want) {
		t.Errorf("%s, want %s", fmtSlots(got), fmtSlots(want))
	}
	wantUTC := []time.Time{utc(2026, 3, 28, 1, 30), utc(2026, 3, 29, 1, 30), utc(2026, 3, 30, 0, 30), utc(2026, 3, 31, 0, 30)}
	if fmtSlots(utcAll(got)) != fmtSlots(wantUTC) {
		t.Errorf("in UTC %s, want %s", fmtSlots(utcAll(got)), fmtSlots(wantUTC))
	}
}

func utcAll(ts []time.Time) []time.Time {
	out := make([]time.Time, len(ts))
	for i, t := range ts {
		out[i] = t.UTC()
	}
	return out
}

func keepOf(hours, days, weeks, months, years, newest int) config.Keep {
	return config.Keep{Hourly: hours, Daily: days, Weekly: weeks, Monthly: months, Yearly: years, Last: newest}
}

// keptCases are the worked examples of the Keep result line
// (SCREENS-3 6g) and step 17 of its check list, each with the end of
// its year, in UTC.
var keptCases = []struct {
	name   string
	r      config.Runs
	keep   config.Keep
	end    time.Time
	kept   int
	oldest int
	words  string
}{
	{"daily 14,8,12", nrDaily("01:00"), keepOf(0, 14, 8, 12, 0, 0), utc(2026, 11, 13, 1, 0), 29, 7608, "about 10 months old"},
	{"daily 14,8", nrDaily("01:00"), keepOf(0, 14, 8, 0, 0, 0), utc(2026, 11, 13, 1, 0), 19, 1128, "47 days old"},
	{"daily 7", nrDaily("01:00"), keepOf(0, 7, 0, 0, 0, 0), utc(2026, 11, 13, 1, 0), 7, 144, "6 days old"},
	{"daily years 3", nrDaily("01:00"), keepOf(0, 0, 0, 0, 3, 0), utc(2026, 11, 13, 1, 0), 3, 8736, "about a year old"},
	{"daily years 1", nrDaily("01:00"), keepOf(0, 0, 0, 0, 1, 0), utc(2026, 11, 13, 1, 0), 1, 0, ""},
	{"daily newest 10", nrDaily("01:00"), keepOf(0, 0, 0, 0, 0, 10), utc(2026, 11, 13, 1, 0), 10, 216, "9 days old"},
	{"daily 7,8,12", nrDaily("01:00"), keepOf(0, 7, 8, 12, 0, 0), utc(2026, 11, 13, 1, 0), 24, 7608, "about 10 months old"},
	{"6 hours 24,14,8,12", nrHours(6, 0), keepOf(24, 14, 8, 12, 0, 0), utc(2026, 11, 12, 12, 0), 46, 7578, "about 10 months old"},
	{"6 hours 14,8,12", nrHours(6, 0), keepOf(0, 14, 8, 12, 0, 0), utc(2026, 11, 12, 12, 0), 29, 7578, "about 10 months old"},
	{"hourly 24,7", nrHours(1, 0), keepOf(24, 7, 0, 0, 0, 0), utc(2026, 11, 12, 11, 0), 29, 132, "5 days old"},
	{"hourly 24", nrHours(1, 0), keepOf(24, 0, 0, 0, 0, 0), utc(2026, 11, 12, 11, 0), 24, 23, "23 hours old"},
	{"weekly 14,8,12", nrWeekly("sunday", "01:00"), keepOf(0, 14, 8, 12, 0, 0), utc(2026, 11, 15, 1, 0), 22, 7728, "about 11 months old"},
	{"monthly 14,8,12", nrMonthly("1", "01:00"), keepOf(0, 14, 8, 12, 0, 0), utc(2026, 12, 1, 1, 0), 12, 8016, "about 11 months old"},
}

// What a year of each worked example keeps, by restic's rule: the count
// and the whole hours from the oldest kept run to the end of the year.
func TestKeptInAYear(t *testing.T) {
	for _, c := range keptCases {
		kept, oldest := KeptInAYear(c.r, c.keep, time.UTC, c.end)
		hours := int(c.end.Sub(oldest) / time.Hour)
		if kept != c.kept || hours != c.oldest {
			t.Errorf("%s: keeps %d, the oldest %d hours old (%v); want %d, %d", c.name, kept, hours, oldest, c.kept, c.oldest)
		}
	}
}

// ageWords words hours by the sheet's {age} rule (SCREENS-3 6g): under
// 2 days in hours, 2 to 60 days in days, else in months of 30.4 days,
// rounded, and "about a year" from 12.
func ageWords(hours int) string {
	days := hours / 24
	switch {
	case days < 2:
		if hours == 1 {
			return "1 hour old"
		}
		return fmt.Sprintf("%d hours old", hours)
	case days <= 60:
		return fmt.Sprintf("%d days old", days)
	}
	m := int(math.Round(float64(days) / 30.4))
	if m >= 12 {
		return "about a year old"
	}
	return fmt.Sprintf("about %d months old", m)
}

// The hours each case gives are worded as the sheet words its line.
func TestKeptInAYearInTheSheetsWords(t *testing.T) {
	for _, c := range keptCases {
		if c.kept == 1 {
			continue // "1 backup: the newest", with no age
		}
		kept, oldest := KeptInAYear(c.r, c.keep, time.UTC, c.end)
		if got := ageWords(int(c.end.Sub(oldest) / time.Hour)); got != c.words || kept < 2 {
			t.Errorf("%s: %q (%d kept), the sheet says %q", c.name, got, kept, c.words)
		}
	}
}

// KeptInAYear reads the hours, days and weeks of the server's zone, as
// restic reads each snapshot's time in the offset it was made with.
// Every run here is hourly at minute 0 in Europe/Berlin (UTC+1 in
// winter, UTC+2 in summer until 25 October 2026 03:00), and each answer
// differs from the one read in UTC:
//   - ending Thursday 12 November 11:00 UTC, Keep 24 hours and 7 days:
//     the last run of each Berlin day is 22:00 UTC, so the oldest kept
//     is 6 November 22:00 UTC, 133 hours before (UTC: 23:00, 132);
//   - ending 30 October 11:00 UTC, the same Keep, across the change:
//     the last run of Saturday 24 October is 23:00 CEST, 21:00 UTC,
//     134 hours before (UTC: 132).
//
// The second case was checked against restic 0.19.1 run with
// TZ=Europe/Berlin in the review of this task (13 November 2026).
func TestKeptInAYearInTheServersZone(t *testing.T) {
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	for _, c := range []struct {
		name         string
		keep         config.Keep
		end          time.Time
		kept, oldest int
	}{
		{"November, 24 hours and 7 days", keepOf(24, 7, 0, 0, 0, 0), utc(2026, 11, 12, 11, 0), 29, 133},
		{"across the change, 24 hours and 7 days", keepOf(24, 7, 0, 0, 0, 0), utc(2026, 10, 30, 11, 0), 29, 134},
	} {
		kept, oldest := KeptInAYear(nrHours(1, 0), c.keep, berlin, c.end)
		hours := int(c.end.Sub(oldest) / time.Hour)
		if kept != c.kept || hours != c.oldest {
			t.Errorf("%s: keeps %d, the oldest %d hours old (%v); want %d, %d", c.name, kept, hours, oldest, c.kept, c.oldest)
		}
	}
}

// A run exactly one year before the end is not of the year: a monthly
// year of 1 December ends with 12 runs, not 13.
func TestKeptInAYearLeavesOutTheRunAYearBefore(t *testing.T) {
	kept, oldest := KeptInAYear(nrMonthly("1", "01:00"), keepOf(0, 0, 0, 99, 0, 0), time.UTC, utc(2026, 12, 1, 1, 0))
	if kept != 12 || !oldest.Equal(utc(2026, 1, 1, 1, 0)) {
		t.Errorf("keeps %d, oldest %v", kept, oldest)
	}
}

// The output of next-runs: three slots in UTC and in the zone, and the
// year's numbers only with a Keep that is not Keep everything.
func TestNextRunsOf(t *testing.T) {
	berlin, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	k := keepOf(0, 14, 8, 12, 0, 0)
	got := NextRunsOf(nrDaily("01:00"), &k, berlin, utc(2026, 11, 12, 10, 20))
	want := "2026-11-13T00:00:00Z 2026-11-14T00:00:00Z 2026-11-15T00:00:00Z|2026-11-13T01:00:00+01:00 2026-11-14T01:00:00+01:00 2026-11-15T01:00:00+01:00"
	if s := fmt.Sprint(join(got.Slots), "|", join(got.SlotsLocal)); s != want {
		t.Errorf("%s, want %s", s, want)
	}
	if got.Kept == nil || *got.Kept != 29 || got.OldestHours == nil || *got.OldestHours != 7608 {
		t.Errorf("kept %v, oldest_hours %v", got.Kept, got.OldestHours)
	}
	for _, k := range []*config.Keep{nil, {Everything: true}} {
		got := NextRunsOf(nrDaily("01:00"), k, berlin, utc(2026, 11, 12, 10, 20))
		if got.Kept != nil || got.OldestHours != nil || len(got.Slots) != 3 {
			t.Errorf("%+v: %+v", k, got)
		}
	}
	one := keepOf(0, 0, 0, 0, 1, 0)
	if got := NextRunsOf(nrDaily("01:00"), &one, time.UTC, utc(2026, 11, 12, 10, 20)); got.Kept == nil || *got.Kept != 1 || *got.OldestHours != 0 {
		t.Errorf("one a year: %+v", got)
	}
}

func join(ss []string) string {
	s := ""
	for i, x := range ss {
		if i > 0 {
			s += " "
		}
		s += x
	}
	return s
}
