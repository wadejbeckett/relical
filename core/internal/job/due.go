package job

import (
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// The due arithmetic of a job's Runs (design MODEL 1.2.4, "How the Runs
// line behaves"). It is pure: the present and the zone come from the
// caller, which passes the server's local time (time.Local) and
// clock.Arithmetic(), so the test clock of the contract reaches it.
//
// A slot is an instant at which a Runs falls, read in the zone's wall
// clock:
//   - every N hours at minute M: N divides the day, and the slots are
//     0:M, N:M, 2N:M, ... counted from local midnight;
//   - daily at HH:MM; weekly on a weekday at HH:MM; monthly on day 1 to
//     28, or on the last day of the month, at HH:MM.
//
// A wall-clock time that a daylight-saving change skips is the one
// instant time.Date normalises it to; one that a change repeats is one
// instant as well (time.Date picks one of the two), so either runs once.
// Two slots that land on the same instant are one slot.

// Due returns the newest slot s of r with since < s <= now, and false
// when there is none. A run missed for several slots is due once, at the
// newest of them.
func Due(r config.Runs, loc *time.Location, since, now time.Time) (time.Time, bool) {
	if !now.After(since) {
		return time.Time{}, false
	}
	s, ok := prevSlot(r, loc, now)
	if !ok || !s.After(since) {
		return time.Time{}, false
	}
	return s, true
}

// Next returns the first slot of r after after (never at it), and false
// when r has no slot (a Runs that does not validate).
func Next(r config.Runs, loc *time.Location, after time.Time) (time.Time, bool) {
	day := localDay(after.In(loc))
	for _, s := range slotsOf(r, loc, day.AddDate(0, 0, -1), windowDays(r)+2) {
		if s.After(after) {
			return s, true
		}
	}
	return time.Time{}, false
}

// RunsFrom is the time a job's Runs count from: the later of since, the
// newest slot the job last ran for (its entry in jobs-due.json; zero
// without one), and its runs_since. A job without an entry counts from
// its runs_since: there is no rule of a job "first seen" by a pass.
func RunsFrom(j config.Job, since time.Time) time.Time {
	if rs, ok := j.RunsSinceTime(); ok && rs.After(since) {
		return rs
	}
	return since
}

// JobDue returns the slot a job is due for at now, counted from
// RunsFrom(j, since), and false when none is. A job that is off, or
// whose Runs is null, is never due; nor is one without its runs_since,
// which the config refuses.
func JobDue(j config.Job, loc *time.Location, since, now time.Time) (time.Time, bool) {
	if !scheduled(j) {
		return time.Time{}, false
	}
	return Due(*j.Runs, loc, RunsFrom(j, since), now)
}

// JobNext returns a job's next run: the first slot after the later of
// RunsFrom(j, since) and now. A slot due but not yet started is not a
// next run; JobDue gives it. A job that is off, or whose Runs is null,
// has no next run.
func JobNext(j config.Job, loc *time.Location, since, now time.Time) (time.Time, bool) {
	if !scheduled(j) {
		return time.Time{}, false
	}
	from := RunsFrom(j, since)
	if now.After(from) {
		from = now
	}
	return Next(*j.Runs, loc, from)
}

// scheduled is whether a job runs by its Runs: on, with Runs and the
// runs_since they count from.
func scheduled(j config.Job) bool {
	if !j.Enabled || j.Runs == nil {
		return false
	}
	_, ok := j.RunsSinceTime()
	return ok
}

// prevSlot returns the newest slot of r at or before t.
func prevSlot(r config.Runs, loc *time.Location, t time.Time) (time.Time, bool) {
	n := windowDays(r) + 2
	day := localDay(t.In(loc)).AddDate(0, 0, -(n - 2))
	slots := slotsOf(r, loc, day, n)
	for i := len(slots) - 1; i >= 0; i-- {
		if !slots[i].After(t) {
			return slots[i], true
		}
	}
	return time.Time{}, false
}

// windowDays is a number of days that holds at least one slot of r
// wherever it starts.
func windowDays(r config.Runs) int {
	switch r.Every {
	case config.RunsWeekly:
		return 8
	case config.RunsMonthly:
		return 63
	}
	return 2
}

// localDay is midnight of t's date in t's zone, as a date to count from.
func localDay(t time.Time) time.Time {
	return time.Date(t.Year(), t.Month(), t.Day(), 0, 0, 0, 0, t.Location())
}

// slotsOf lists the slots of r on n local dates from day, sorted, each
// instant once.
func slotsOf(r config.Runs, loc *time.Location, day time.Time, n int) []time.Time {
	var out []time.Time
	for i := 0; i < n; i++ {
		y, m, d := day.AddDate(0, 0, i).Date()
		out = append(out, slotsOn(r, loc, y, m, d)...)
	}
	sort.Slice(out, func(a, b int) bool { return out[a].Before(out[b]) })
	k := 0
	for i, s := range out {
		if i > 0 && s.Equal(out[k-1]) {
			continue
		}
		out[k] = s
		k++
	}
	return out[:k]
}

// slotsOn lists the slots of r on the local date y-m-d.
func slotsOn(r config.Runs, loc *time.Location, y int, m time.Month, d int) []time.Time {
	at := func(hour, minute int) time.Time { return time.Date(y, m, d, hour, minute, 0, 0, loc) }
	daily := func() []time.Time {
		h, mi, ok := r.Clock()
		if !ok {
			return nil
		}
		return []time.Time{at(h, mi)}
	}
	switch r.Every {
	case config.RunsHours:
		if r.Hours <= 0 || r.Hours > 24 || r.Minute < 0 || r.Minute > 59 {
			return nil
		}
		var out []time.Time
		for h := 0; h < 24; h += r.Hours {
			out = append(out, at(h, r.Minute))
		}
		return out
	case config.RunsDaily:
		return daily()
	case config.RunsWeekly:
		if strings.ToLower(time.Date(y, m, d, 12, 0, 0, 0, time.UTC).Weekday().String()) != r.Weekday {
			return nil
		}
		return daily()
	case config.RunsMonthly:
		want := r.MonthDayNumber()
		if r.MonthDay == config.RunsLastDay {
			want = time.Date(y, m+1, 0, 12, 0, 0, 0, time.UTC).Day()
		}
		if want == 0 || d != want {
			return nil
		}
		return daily()
	}
	return nil
}
