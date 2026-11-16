package job

import (
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// The next runs of a Runs that is not saved yet, and what a year of them
// keeps (contract 0.4.0, slice 3, "The next runs of a schedule:
// next-runs"). Both are pure, by the due rule of due.go: the zone and the
// present come from the caller, as for Next, so the job form and the
// timer cannot disagree.

// NextRuns is what relical next-runs prints. Slots are the next slots in
// RFC 3339 UTC; SlotsLocal the same instants in RFC 3339 in the server's
// zone, with its offset. Kept and OldestHours are the backups a year of
// the runs keeps, ending at the first slot, and the whole hours from the
// oldest of them to that slot; both are null without a Keep, or with
// Keep everything.
type NextRuns struct {
	Slots       []string `json:"slots"`
	SlotsLocal  []string `json:"slots_local"`
	Kept        *int     `json:"kept"`
	OldestHours *int     `json:"oldest_hours"`
}

// NextSlots returns the first n slots of r after now (never at it), each
// the next slot after the one before; fewer when r has no slot (a Runs
// that does not validate).
func NextSlots(r config.Runs, loc *time.Location, now time.Time, n int) []time.Time {
	out := []time.Time{}
	at := now
	for i := 0; i < n; i++ {
		s, ok := Next(r, loc, at)
		if !ok {
			break
		}
		out = append(out, s)
		at = s
	}
	return out
}

// KeptInAYear returns how many of the runs of one year that ends at end
// the Keep k keeps, and the oldest it keeps. The runs are the slots s of
// r with end.AddDate(-1, 0, 0) < s <= end: a run exactly a year before
// the end is left out. k is applied by restic's own rule (restic forget,
// grouped as one job's copies are): the runs newest first; for each row
// with a count left, a run is kept when its bucket (newest-N: the run
// itself; hours, days, ISO weeks, months, years of loc's wall clock)
// differs from the last that row kept, or when it is the oldest run of
// the year, and that row's count goes down by one; a run any row keeps
// stays. It returns 0 and the zero time when no run is kept.
func KeptInAYear(r config.Runs, k config.Keep, loc *time.Location, end time.Time) (int, time.Time) {
	start := end.AddDate(-1, 0, 0)
	first := localDay(start.In(loc)).AddDate(0, 0, -1)
	last := localDay(end.In(loc))
	days := 0
	for d := first; !d.After(last); d = d.AddDate(0, 0, 1) {
		days++
	}
	var runs []time.Time
	for _, s := range slotsOf(r, loc, first, days) {
		if s.After(start) && !s.After(end) {
			runs = append(runs, s)
		}
	}
	type row struct {
		count  int
		bucket func(t time.Time, nr int) int
		last   int
	}
	rows := []*row{
		{k.Last, func(_ time.Time, nr int) int { return nr }, -1},
		{k.Hourly, func(t time.Time, _ int) int { return t.Year()*1000000 + int(t.Month())*10000 + t.Day()*100 + t.Hour() }, -1},
		{k.Daily, func(t time.Time, _ int) int { return t.Year()*10000 + int(t.Month())*100 + t.Day() }, -1},
		{k.Weekly, func(t time.Time, _ int) int { y, w := t.ISOWeek(); return y*100 + w }, -1},
		{k.Monthly, func(t time.Time, _ int) int { return t.Year()*100 + int(t.Month()) }, -1},
		{k.Yearly, func(t time.Time, _ int) int { return t.Year() }, -1},
	}
	kept := 0
	var oldest time.Time
	for nr := 0; nr < len(runs); nr++ {
		s := runs[len(runs)-1-nr]
		local := s.In(loc)
		keep := false
		for _, rw := range rows {
			if rw.count <= 0 {
				continue
			}
			b := rw.bucket(local, nr)
			if b != rw.last || nr == len(runs)-1 {
				keep = true
				rw.last = b
				rw.count--
			}
		}
		if keep {
			kept++
			oldest = s
		}
	}
	return kept, oldest
}

// NextRunsOf is the output of relical next-runs for r at now in loc: the
// next three slots and, with a Keep k that is not Keep everything, what
// a year of the runs ending at the first slot keeps.
func NextRunsOf(r config.Runs, k *config.Keep, loc *time.Location, now time.Time) NextRuns {
	out := NextRuns{Slots: []string{}, SlotsLocal: []string{}}
	slots := NextSlots(r, loc, now, 3)
	for _, s := range slots {
		out.Slots = append(out.Slots, s.UTC().Format(time.RFC3339))
		out.SlotsLocal = append(out.SlotsLocal, s.In(loc).Format(time.RFC3339))
	}
	if k == nil || k.Everything || len(slots) == 0 {
		return out
	}
	end := slots[0]
	kept, oldest := KeptInAYear(r, *k, loc, end)
	hours := 0
	if kept > 0 {
		hours = int(end.Sub(oldest) / time.Hour)
	}
	out.Kept, out.OldestHours = &kept, &hours
	return out
}
