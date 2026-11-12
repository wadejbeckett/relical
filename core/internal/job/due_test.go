package job

import (
	"fmt"
	"strings"
	"testing"
	"time"

	// The zones of the daylight-saving tests come with the test binary,
	// so they need no zone files on the machine.
	_ "time/tzdata"

	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
)

// berlin is a zone with daylight saving: in 2026 its clocks go from 02:00
// to 03:00 on 29 March and from 03:00 back to 02:00 on 25 October.
func berlin(t *testing.T) *time.Location {
	t.Helper()
	l, err := time.LoadLocation("Europe/Berlin")
	if err != nil {
		t.Fatal(err)
	}
	return l
}

func hoursRuns(n, minute int) config.Runs {
	return config.Runs{Every: config.RunsHours, Hours: n, Minute: minute}
}

func dailyRuns(at string) config.Runs { return config.Runs{Every: config.RunsDaily, At: at} }

func weeklyRuns(day, at string) config.Runs {
	return config.Runs{Every: config.RunsWeekly, At: at, Weekday: day}
}

func monthlyRuns(day, at string) config.Runs {
	return config.Runs{Every: config.RunsMonthly, At: at, MonthDay: day}
}

// slotsBetween lists the slots s with from < s <= to by Next, as local
// clock times "2006-01-02 15:04 MST".
func slotsBetween(t *testing.T, r config.Runs, loc *time.Location, from, to time.Time) []string {
	t.Helper()
	var out []string
	for at := from; ; {
		s, ok := Next(r, loc, at)
		if !ok {
			t.Fatalf("%+v: no slot after %v", r, at)
		}
		if s.After(to) {
			return out
		}
		if !s.After(at) {
			t.Fatalf("%+v: Next(%v) = %v, not after it", r, at, s)
		}
		out = append(out, s.In(loc).Format("2006-01-02 15:04 MST"))
		at = s
		if len(out) > 1000 {
			t.Fatalf("%+v: too many slots", r)
		}
	}
}

// Every N hours counts from local midnight at the minute: every 6 hours
// at minute 15 is 00:15, 06:15, 12:15 and 18:15.
func TestNextEveryNHours(t *testing.T) {
	loc := time.UTC
	day := time.Date(2026, 11, 12, 0, 0, 0, 0, loc)
	for _, tc := range []struct {
		hours, minute int
		want          string
	}{
		{1, 0, "00:00 01:00 02:00 03:00 04:00 05:00 06:00 07:00 08:00 09:00 10:00 11:00 12:00 13:00 14:00 15:00 16:00 17:00 18:00 19:00 20:00 21:00 22:00 23:00"},
		{1, 15, "00:15 01:15 02:15 03:15 04:15 05:15 06:15 07:15 08:15 09:15 10:15 11:15 12:15 13:15 14:15 15:15 16:15 17:15 18:15 19:15 20:15 21:15 22:15 23:15"},
		{2, 30, "00:30 02:30 04:30 06:30 08:30 10:30 12:30 14:30 16:30 18:30 20:30 22:30"},
		{3, 0, "00:00 03:00 06:00 09:00 12:00 15:00 18:00 21:00"},
		{4, 45, "00:45 04:45 08:45 12:45 16:45 20:45"},
		{6, 15, "00:15 06:15 12:15 18:15"},
		{8, 59, "00:59 08:59 16:59"},
		{12, 5, "00:05 12:05"},
	} {
		r := hoursRuns(tc.hours, tc.minute)
		got := slotsBetween(t, r, loc, day.Add(-time.Nanosecond), day.Add(24*time.Hour-time.Nanosecond))
		var clocks []string
		for _, s := range got {
			if !strings.HasPrefix(s, "2026-11-12 ") {
				t.Errorf("%+v: slot %s is not on the day", r, s)
			}
			clocks = append(clocks, s[11:16])
		}
		if strings.Join(clocks, " ") != tc.want {
			t.Errorf("every %d hours at minute %d: %s, want %s", tc.hours, tc.minute, strings.Join(clocks, " "), tc.want)
		}
		// The first slot of the next day is at midnight and the minute.
		if s, _ := Next(r, loc, day.Add(24*time.Hour-time.Nanosecond)); !s.Equal(day.Add(24*time.Hour + time.Duration(tc.minute)*time.Minute)) {
			t.Errorf("%+v: next day starts at %v", r, s)
		}
	}
}

func TestNextDaily(t *testing.T) {
	loc := time.UTC
	r := dailyRuns("01:00")
	for _, tc := range []struct{ after, want time.Time }{
		{time.Date(2026, 11, 12, 0, 0, 0, 0, loc), time.Date(2026, 11, 12, 1, 0, 0, 0, loc)},
		{time.Date(2026, 11, 12, 0, 59, 59, 0, loc), time.Date(2026, 11, 12, 1, 0, 0, 0, loc)},
		// A slot is after "after", never at it.
		{time.Date(2026, 11, 12, 1, 0, 0, 0, loc), time.Date(2026, 11, 13, 1, 0, 0, 0, loc)},
		{time.Date(2026, 11, 12, 23, 0, 0, 0, loc), time.Date(2026, 11, 13, 1, 0, 0, 0, loc)},
		// Across the end of a month and of a year.
		{time.Date(2026, 11, 30, 2, 0, 0, 0, loc), time.Date(2026, 12, 1, 1, 0, 0, 0, loc)},
		{time.Date(2026, 12, 31, 2, 0, 0, 0, loc), time.Date(2027, 1, 1, 1, 0, 0, 0, loc)},
	} {
		if got, ok := Next(r, loc, tc.after); !ok || !got.Equal(tc.want) {
			t.Errorf("Next(daily 01:00, %v) = %v %v, want %v", tc.after, got, ok, tc.want)
		}
	}
	if got, _ := Next(dailyRuns("23:59"), loc, time.Date(2026, 11, 12, 0, 0, 0, 0, loc)); !got.Equal(time.Date(2026, 11, 12, 23, 59, 0, 0, loc)) {
		t.Errorf("daily 23:59: %v", got)
	}
	if got, _ := Next(dailyRuns("00:00"), loc, time.Date(2026, 11, 12, 0, 0, 0, 0, loc)); !got.Equal(time.Date(2026, 11, 13, 0, 0, 0, 0, loc)) {
		t.Errorf("daily 00:00: %v", got)
	}
}

// Weekly on each weekday: Thursday 12 November 2026 is the start, so
// each day of the week falls once in the seven days that follow.
func TestNextWeeklyOnEachWeekday(t *testing.T) {
	loc := time.UTC
	start := time.Date(2026, 11, 12, 4, 0, 0, 0, loc) // a Thursday, after 03:00
	for day, want := range map[string]time.Time{
		"monday":    time.Date(2026, 11, 16, 3, 0, 0, 0, loc),
		"tuesday":   time.Date(2026, 11, 17, 3, 0, 0, 0, loc),
		"wednesday": time.Date(2026, 11, 18, 3, 0, 0, 0, loc),
		"thursday":  time.Date(2026, 11, 19, 3, 0, 0, 0, loc),
		"friday":    time.Date(2026, 11, 13, 3, 0, 0, 0, loc),
		"saturday":  time.Date(2026, 11, 14, 3, 0, 0, 0, loc),
		"sunday":    time.Date(2026, 11, 15, 3, 0, 0, 0, loc),
	} {
		r := weeklyRuns(day, "03:00")
		got, ok := Next(r, loc, start)
		if !ok || !got.Equal(want) {
			t.Errorf("weekly on %s: %v %v, want %v", day, got, ok, want)
			continue
		}
		if strings.ToLower(got.Weekday().String()) != day {
			t.Errorf("weekly on %s falls on a %s", day, got.Weekday())
		}
		if again, _ := Next(r, loc, got); !again.Equal(got.AddDate(0, 0, 7)) {
			t.Errorf("weekly on %s: after %v comes %v", day, got, again)
		}
	}
	// On the day itself before the time, the slot is that day.
	if got, _ := Next(weeklyRuns("thursday", "03:00"), loc, time.Date(2026, 11, 12, 2, 0, 0, 0, loc)); !got.Equal(time.Date(2026, 11, 12, 3, 0, 0, 0, loc)) {
		t.Errorf("weekly on thursday before 03:00: %v", got)
	}
}

// Monthly on day 1, day 28 and the last day, in a 30-day month, a
// 31-day month and February of a leap year and of a common year.
func TestNextMonthly(t *testing.T) {
	loc := time.UTC
	months := []struct {
		name  string
		first time.Time
		last  int
	}{
		{"April (30 days)", time.Date(2026, 4, 1, 0, 0, 0, 0, loc), 30},
		{"January (31 days)", time.Date(2026, 1, 1, 0, 0, 0, 0, loc), 31},
		{"February of a leap year", time.Date(2028, 2, 1, 0, 0, 0, 0, loc), 29},
		{"February of a common year", time.Date(2026, 2, 1, 0, 0, 0, 0, loc), 28},
	}
	for _, m := range months {
		y, mo := m.first.Year(), m.first.Month()
		monthEnd := m.first.AddDate(0, 1, 0).Add(-time.Nanosecond)
		for _, tc := range []struct {
			day  string
			want time.Time
		}{
			{"1", time.Date(y, mo, 1, 4, 0, 0, 0, loc)},
			{"28", time.Date(y, mo, 28, 4, 0, 0, 0, loc)},
			{"last", time.Date(y, mo, m.last, 4, 0, 0, 0, loc)},
		} {
			r := monthlyRuns(tc.day, "04:00")
			got := slotsBetween(t, r, loc, m.first.Add(-time.Nanosecond), monthEnd)
			if want := []string{tc.want.Format("2006-01-02 15:04 MST")}; strings.Join(got, ",") != strings.Join(want, ",") {
				t.Errorf("%s, monthly on %s: %v, want %v", m.name, tc.day, got, want)
			}
		}
	}
	// "last" after the last day of a month is the last day of the next.
	if got, _ := Next(monthlyRuns("last", "04:00"), loc, time.Date(2028, 1, 31, 5, 0, 0, 0, loc)); !got.Equal(time.Date(2028, 2, 29, 4, 0, 0, 0, loc)) {
		t.Errorf("last after 31 January 2028: %v", got)
	}
	if got, _ := Next(monthlyRuns("last", "04:00"), loc, time.Date(2026, 2, 28, 5, 0, 0, 0, loc)); !got.Equal(time.Date(2026, 3, 31, 4, 0, 0, 0, loc)) {
		t.Errorf("last after 28 February 2026: %v", got)
	}
	// Day 28 runs in February too; twelve slots in a year.
	if got := slotsBetween(t, monthlyRuns("28", "04:00"), loc, time.Date(2026, 1, 1, 0, 0, 0, 0, loc), time.Date(2027, 1, 1, 0, 0, 0, 0, loc)); len(got) != 12 {
		t.Errorf("day 28 in 2026: %v", got)
	}
}

// Slots are in the server's local time: daily at 01:00 in Berlin is
// 00:00 UTC in winter and 23:00 UTC the day before in summer.
func TestNextInServerLocalTime(t *testing.T) {
	loc := berlin(t)
	r := dailyRuns("01:00")
	if got, _ := Next(r, loc, time.Date(2026, 11, 12, 6, 0, 0, 0, time.UTC)); !got.Equal(time.Date(2026, 11, 13, 0, 0, 0, 0, time.UTC)) {
		t.Errorf("winter: %v", got.UTC())
	}
	if got, _ := Next(r, loc, time.Date(2026, 7, 12, 6, 0, 0, 0, time.UTC)); !got.Equal(time.Date(2026, 7, 12, 23, 0, 0, 0, time.UTC)) {
		t.Errorf("summer: %v", got.UTC())
	}
	// Every 6 hours counts from local midnight, not from midnight UTC.
	if got, _ := Next(hoursRuns(6, 15), loc, time.Date(2026, 11, 12, 0, 0, 0, 0, time.UTC)); !got.Equal(time.Date(2026, 11, 12, 5, 15, 0, 0, time.UTC)) {
		t.Errorf("every 6 hours: %v (%v)", got.UTC(), got)
	}
}

// pass15 runs the due check every 15 minutes from from to to, as the
// jobs timer will, and returns the slots that were due, in local clock
// time. since starts at from.
func pass15(t *testing.T, r config.Runs, loc *time.Location, from, to time.Time) []string {
	t.Helper()
	var ran []string
	since := from
	for now := from; !now.After(to); now = now.Add(15 * time.Minute) {
		s, ok := Due(r, loc, since, now)
		if !ok {
			continue
		}
		if !s.After(since) || s.After(now) {
			t.Fatalf("Due(%v, %v) = %v, outside (since, now]", since, now, s)
		}
		ran = append(ran, s.In(loc).Format("15:04 MST"))
		since = s
	}
	return ran
}

// On the spring day a local time that does not exist runs once, at the
// time the clocks normalise it to; on the autumn day a local time that
// occurs twice runs once.
func TestDueAcrossDaylightSaving(t *testing.T) {
	loc := berlin(t)
	springFrom := time.Date(2026, 3, 28, 22, 0, 0, 0, time.UTC)  // 23:00 CET on 28 March
	springTo := springFrom.Add(23 * time.Hour)                   // 23:00 CEST on 29 March: a day of 23 hours
	autumnFrom := time.Date(2026, 10, 24, 21, 0, 0, 0, time.UTC) // 23:00 CEST on 24 October
	autumnTo := autumnFrom.Add(25 * time.Hour)
	for _, tc := range []struct {
		what     string
		r        config.Runs
		from, to time.Time
		want     string
	}{
		{"daily 02:30 on the spring day", dailyRuns("02:30"), springFrom, springTo, "03:30 CEST"},
		{"daily 02:00 on the spring day", dailyRuns("02:00"), springFrom, springTo, "03:00 CEST"},
		{"daily 03:00 on the spring day", dailyRuns("03:00"), springFrom, springTo, "03:00 CEST"},
		{"daily 02:30 on the autumn day", dailyRuns("02:30"), autumnFrom, autumnTo, "02:30 CET"},
		{"daily 01:00 on the autumn day", dailyRuns("01:00"), autumnFrom, autumnTo, "01:00 CEST"},
		{"every hour at minute 30 on the spring day", hoursRuns(1, 30), springFrom, springTo,
			"23:30 CET 00:30 CET 01:30 CET 03:30 CEST 04:30 CEST 05:30 CEST 06:30 CEST 07:30 CEST 08:30 CEST 09:30 CEST 10:30 CEST 11:30 CEST 12:30 CEST 13:30 CEST 14:30 CEST 15:30 CEST 16:30 CEST 17:30 CEST 18:30 CEST 19:30 CEST 20:30 CEST 21:30 CEST 22:30 CEST"},
		{"every hour at minute 30 on the autumn day", hoursRuns(1, 30), autumnFrom, autumnTo,
			"23:30 CEST 00:30 CEST 01:30 CEST 02:30 CET 03:30 CET 04:30 CET 05:30 CET 06:30 CET 07:30 CET 08:30 CET 09:30 CET 10:30 CET 11:30 CET 12:30 CET 13:30 CET 14:30 CET 15:30 CET 16:30 CET 17:30 CET 18:30 CET 19:30 CET 20:30 CET 21:30 CET 22:30 CET"},
	} {
		got := strings.Join(pass15(t, tc.r, loc, tc.from, tc.to), " ")
		if got != tc.want {
			t.Errorf("%s: ran %s, want %s", tc.what, got, tc.want)
		}
		// Next gives the same slots as the passes.
		var next []string
		for _, s := range slotsBetween(t, tc.r, loc, tc.from, tc.to) {
			next = append(next, s[11:])
		}
		if strings.Join(next, " ") != got {
			t.Errorf("%s: Next gives %s", tc.what, strings.Join(next, " "))
		}
	}
	// The repeated hour: once the first pass after 02:30 CET has run the
	// slot, no later pass of that night runs it again.
	r := dailyRuns("02:30")
	s, ok := Due(r, loc, autumnFrom, time.Date(2026, 10, 25, 1, 45, 0, 0, time.UTC))
	if !ok || s.In(loc).Format("15:04 MST") != "02:30 CET" {
		t.Fatalf("Due = %v %v", s, ok)
	}
	for now := s; now.Before(s.Add(3 * time.Hour)); now = now.Add(5 * time.Minute) {
		if again, ok := Due(r, loc, s, now); ok {
			t.Errorf("at %v the slot %v is due again", now.In(loc), again.In(loc))
		}
	}
}

// A missed run is due once, at the newest slot, not once per slot; and
// nothing is due before the first slot after since.
func TestDueMissedRunsOnceAndNothingEarly(t *testing.T) {
	loc := time.UTC
	r := hoursRuns(1, 0)
	since := time.Date(2026, 11, 12, 9, 0, 0, 0, loc)
	now := time.Date(2026, 11, 12, 12, 5, 0, 0, loc) // slots 10:00, 11:00 and 12:00 missed
	s, ok := Due(r, loc, since, now)
	if !ok || !s.Equal(time.Date(2026, 11, 12, 12, 0, 0, 0, loc)) {
		t.Fatalf("missed: %v %v, want 12:00", s, ok)
	}
	if again, ok := Due(r, loc, s, now); ok {
		t.Errorf("after the run of 12:00, %v is due", again)
	}
	if again, ok := Due(r, loc, s, now.Add(50*time.Minute)); ok {
		t.Errorf("before 13:00, %v is due", again)
	}
	if next, ok := Due(r, loc, s, time.Date(2026, 11, 12, 13, 0, 0, 0, loc)); !ok || !next.Equal(time.Date(2026, 11, 12, 13, 0, 0, 0, loc)) {
		t.Errorf("at 13:00: %v %v", next, ok)
	}
	// A server down for three days with a daily job runs it once.
	d := dailyRuns("01:00")
	s, ok = Due(d, loc, time.Date(2026, 11, 9, 1, 0, 0, 0, loc), time.Date(2026, 11, 12, 8, 0, 0, 0, loc))
	if !ok || !s.Equal(time.Date(2026, 11, 12, 1, 0, 0, 0, loc)) {
		t.Errorf("daily after three days: %v %v", s, ok)
	}
	// Nothing is due between since and the first slot after it.
	for _, tc := range []struct {
		r          config.Runs
		since, now time.Time
	}{
		{d, time.Date(2026, 11, 12, 1, 0, 0, 0, loc), time.Date(2026, 11, 13, 0, 59, 59, 0, loc)},
		{d, time.Date(2026, 11, 12, 0, 50, 0, 0, loc), time.Date(2026, 11, 12, 0, 59, 0, 0, loc)},
		{weeklyRuns("sunday", "03:00"), time.Date(2026, 11, 12, 0, 0, 0, 0, loc), time.Date(2026, 11, 15, 2, 59, 0, 0, loc)},
		{monthlyRuns("last", "04:00"), time.Date(2026, 11, 1, 0, 0, 0, 0, loc), time.Date(2026, 11, 30, 3, 59, 0, 0, loc)},
		{hoursRuns(12, 5), time.Date(2026, 11, 12, 0, 5, 0, 0, loc), time.Date(2026, 11, 12, 12, 4, 0, 0, loc)},
		// now before since: never due.
		{d, time.Date(2026, 11, 12, 6, 0, 0, 0, loc), time.Date(2026, 11, 11, 6, 0, 0, 0, loc)},
	} {
		if s, ok := Due(tc.r, loc, tc.since, tc.now); ok {
			t.Errorf("%+v since %v now %v: %v is due", tc.r, tc.since, tc.now, s)
		}
	}
	// A slot exactly at now is due; one exactly at since is not.
	if s, ok := Due(d, loc, time.Date(2026, 11, 11, 1, 0, 0, 0, loc), time.Date(2026, 11, 12, 1, 0, 0, 0, loc)); !ok || !s.Equal(time.Date(2026, 11, 12, 1, 0, 0, 0, loc)) {
		t.Errorf("slot at now: %v %v", s, ok)
	}
}

// runsJob is a config.Job on Runs r, counted from runsSince, on or off.
func runsJob(r *config.Runs, runsSince string, on bool) config.Job {
	return config.Job{ID: "j1", Name: "Hourly sites", Sources: []string{"files"}, Runs: r, RunsSince: runsSince, Enabled: on}
}

// A job that is off, or whose runs is null, is never due and has no next
// run.
func TestJobDueOffOrWithoutRuns(t *testing.T) {
	loc := time.UTC
	r := hoursRuns(1, 0)
	now := time.Date(2026, 11, 12, 12, 5, 0, 0, loc)
	for what, j := range map[string]config.Job{
		"off":                   runsJob(&r, "2026-11-01T00:00:00Z", false),
		"runs null":             runsJob(nil, "", true),
		"runs null with since":  runsJob(nil, "2026-11-01T00:00:00Z", true),
		"off without runs":      runsJob(nil, "", false),
		"runs without its time": runsJob(&r, "", true),
	} {
		for _, since := range []time.Time{{}, time.Date(2026, 11, 1, 0, 0, 0, 0, loc)} {
			if s, ok := JobDue(j, loc, since, now); ok || !s.IsZero() {
				t.Errorf("%s since %v: due at %v", what, since, s)
			}
			if s, ok := JobNext(j, loc, since, now); ok || !s.IsZero() {
				t.Errorf("%s since %v: next %v", what, since, s)
			}
		}
	}
	// The same job, on, is due and has a next run.
	j := runsJob(&r, "2026-11-01T00:00:00Z", true)
	if s, ok := JobDue(j, loc, time.Time{}, now); !ok || !s.Equal(time.Date(2026, 11, 12, 12, 0, 0, 0, loc)) {
		t.Errorf("on: %v %v", s, ok)
	}
	if s, ok := JobNext(j, loc, time.Time{}, now); !ok || !s.Equal(time.Date(2026, 11, 12, 13, 0, 0, 0, loc)) {
		t.Errorf("on: next %v %v", s, ok)
	}
}

// A job counts from the later of its last since (jobs-due.json) and its
// runs_since: there is no "first seen" rule.
func TestJobDueCountsFromRunsSince(t *testing.T) {
	loc := berlin(t)
	at := func(day, h, m int) time.Time { return time.Date(2026, 11, day, h, m, 0, 0, loc) }
	daily := dailyRuns("01:00")

	// Saved two minutes before its slot, with no jobs-due entry: the pass
	// ten minutes after the save runs that slot.
	saved := at(12, 0, 58)
	j := runsJob(&daily, saved.UTC().Format(time.RFC3339), true)
	if s, ok := JobDue(j, loc, time.Time{}, saved.Add(10*time.Minute)); !ok || !s.Equal(at(12, 1, 0)) {
		t.Errorf("saved at 00:58: %v %v, want 01:00", s, ok)
	}
	// Before the slot nothing is due, and the next run is that slot.
	if s, ok := JobDue(j, loc, time.Time{}, saved.Add(time.Minute)); ok {
		t.Errorf("saved at 00:58, at 00:59: %v is due", s)
	}
	if s, ok := JobNext(j, loc, time.Time{}, saved.Add(time.Minute)); !ok || !s.Equal(at(12, 1, 0)) {
		t.Errorf("saved at 00:58: next %v %v", s, ok)
	}

	// A Runs change on an active job: it last ran at 01:00 (since) and
	// was changed at 12:30 to every 6 hours. The 06:00 and 12:00 slots of
	// the new Runs fell before the change and are never due.
	six := hoursRuns(6, 0)
	changed := at(12, 12, 30)
	j = runsJob(&six, changed.UTC().Format(time.RFC3339), true)
	since := at(12, 1, 0)
	for now := changed; now.Before(at(12, 18, 0)); now = now.Add(15 * time.Minute) {
		if s, ok := JobDue(j, loc, since, now); ok {
			t.Errorf("after the change, at %v: %v is due", now, s)
		}
	}
	if s, ok := JobDue(j, loc, since, at(12, 18, 5)); !ok || !s.Equal(at(12, 18, 0)) {
		t.Errorf("after the change: %v %v, want 18:00", s, ok)
	}
	if s, ok := JobNext(j, loc, since, changed); !ok || !s.Equal(at(12, 18, 0)) {
		t.Errorf("after the change: next %v %v, want 18:00", s, ok)
	}

	// A Turn on: the job last ran on 8 November and was off until 12:30
	// on 12 November. The 01:00 slots that fell while it was off are
	// never due; the first is the one of 13 November.
	turnedOn := at(12, 12, 30)
	j = runsJob(&daily, turnedOn.UTC().Format(time.RFC3339), true)
	since = at(8, 1, 0)
	for now := turnedOn; now.Before(at(13, 1, 0)); now = now.Add(15 * time.Minute) {
		if s, ok := JobDue(j, loc, since, now); ok {
			t.Errorf("after the Turn on, at %v: %v is due", now, s)
		}
	}
	if s, ok := JobDue(j, loc, since, at(13, 1, 10)); !ok || !s.Equal(at(13, 1, 0)) {
		t.Errorf("after the Turn on: %v %v", s, ok)
	}
	if s, ok := JobNext(j, loc, since, turnedOn); !ok || !s.Equal(at(13, 1, 0)) {
		t.Errorf("after the Turn on: next %v %v", s, ok)
	}

	// A since newer than runs_since counts: the job ran 01:00 and is not
	// due again before the next slot.
	j = runsJob(&daily, at(1, 0, 0).UTC().Format(time.RFC3339), true)
	if s, ok := JobDue(j, loc, at(12, 1, 0), at(12, 23, 0)); ok {
		t.Errorf("since 01:00: %v is due", s)
	}

	// Next counts from the same max: with runs_since after now (a clock
	// that is behind the save), the next run is after runs_since.
	hourly := hoursRuns(1, 15)
	j = runsJob(&hourly, at(12, 12, 30).UTC().Format(time.RFC3339), true)
	if s, ok := JobNext(j, loc, time.Time{}, at(12, 12, 0)); !ok || !s.Equal(at(12, 13, 15)) {
		t.Errorf("runs_since after now: next %v %v, want 13:15", s, ok)
	}
	if s, ok := JobDue(j, loc, time.Time{}, at(12, 12, 20)); ok {
		t.Errorf("runs_since after now: %v is due", s)
	}
	// And from since when that is the later one.
	j = runsJob(&hourly, at(1, 0, 0).UTC().Format(time.RFC3339), true)
	if s, ok := JobNext(j, loc, at(12, 14, 15), at(12, 14, 0)); !ok || !s.Equal(at(12, 15, 15)) {
		t.Errorf("since after now: next %v %v, want 15:15", s, ok)
	}
}

func TestRunsFrom(t *testing.T) {
	rs := time.Date(2026, 11, 12, 10, 0, 0, 0, time.UTC)
	r := dailyRuns("01:00")
	j := runsJob(&r, "2026-11-12T10:00:00Z", true)
	for since, want := range map[time.Time]time.Time{
		{}:                 rs,
		rs.Add(-time.Hour): rs,
		rs.Add(time.Hour):  rs.Add(time.Hour),
	} {
		if got := RunsFrom(j, since); !got.Equal(want) {
			t.Errorf("RunsFrom(%v) = %v, want %v", since, got, want)
		}
	}
	if got := RunsFrom(runsJob(&r, "", true), rs); !got.Equal(rs) {
		t.Errorf("without runs_since: %v", got)
	}
}

// The present comes from the caller; with the test clock it is
// RELICAL_TEST_NOW, as the CLI will pass it.
func TestDueOnTheTestClock(t *testing.T) {
	now := time.Date(2026, 11, 12, 1, 10, 0, 0, time.UTC)
	env := map[string]string{clock.TestEnvVar: "1", clock.TestNowVar: fmt.Sprint(now.Unix())}
	clk := clock.Policy(func(k string) string { return env[k] })
	r := dailyRuns("01:00")
	j := runsJob(&r, "2026-11-12T00:58:00Z", true)
	if s, ok := JobDue(j, time.UTC, time.Time{}, clk()); !ok || !s.Equal(time.Date(2026, 11, 12, 1, 0, 0, 0, time.UTC)) {
		t.Errorf("%v %v", s, ok)
	}
}
