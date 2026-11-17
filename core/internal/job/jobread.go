package job

import (
	"context"
	"fmt"
	"sort"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Snapshots lists the snapshots of repository r that this run reads, of
// tag when it is not empty. In a job's run (Job set) they are that job's
// copies only: restic is asked for tag and job:<id> together (one --tag
// value, which restic takes as "all of"), so "latest" among them is the
// newest copy of that job. Otherwise they are every copy that is not a
// job's (no relical-job tag), so what a 0.3.0 screen lists and restores
// is what it was before jobs. The list is never nil.
func (e Env) Snapshots(ctx context.Context, r restic.Runner, tag string) ([]restic.Snapshot, error) {
	want := tag
	jobTag := ""
	if e.Job != nil {
		jobTag = JobTagPrefix + e.Job.ID
		if want == "" {
			want = jobTag
		} else {
			want += "," + jobTag
		}
	}
	snaps, err := r.Snapshots(ctx, want)
	if err != nil {
		return nil, err
	}
	out := []restic.Snapshot{}
	for _, s := range snaps {
		if e.Job != nil && hasTag(s, jobTag) || e.Job == nil && !hasTag(s, JobTag) {
			out = append(out, s)
		}
	}
	return out, nil
}

func hasTag(s restic.Snapshot, tag string) bool {
	for _, t := range s.Tags {
		if t == tag {
			return true
		}
	}
	return false
}

// ReportJob is one job in the report (jobs, present only when the
// configuration has jobs): whether it is on and when it runs next, its
// rows from state-jobs.json, what they add up to and a warning. A job
// with no run yet has no rows, ok false and last_run and last_success
// null.
type ReportJob struct {
	Job  string `json:"job"`
	Name string `json:"name"`
	// Enabled is the job's enabled in the config (On or Off).
	Enabled bool `json:"enabled"`
	// NextRun is the job's next run (NextRunOf) in RFC 3339 UTC, and
	// NextRunLocal the same instant in RFC 3339 in the zone of the Runs
	// (the server's local time) with its offset; both null for a job
	// that is off or has no Runs, or when jobs-due.json cannot be read.
	NextRun      *string `json:"next_run"`
	NextRunLocal *string `json:"next_run_local"`
	// OK is true when the job has rows and none of them failed.
	OK bool `json:"ok"`
	// Subscriptions counts the subscriptions with a row.
	Subscriptions int `json:"subscriptions"`
	// Failed counts the rows that failed.
	Failed int `json:"failed"`
	// LastRun is the time of the newest row; LastSuccess that of the
	// newest row that is OK.
	LastRun     *string        `json:"last_run"`
	LastSuccess *string        `json:"last_success"`
	Rows        []ReportJobRow `json:"rows"`
	// Parts counts the rows per part (PartOf their unit), in the order
	// panel-config, mail, files, db, only parts with a row; never nil.
	// A repository row is in no part.
	Parts   []ReportJobPart `json:"parts"`
	Warning string          `json:"warning"`
}

// ReportJobPart is what a job's rows of one part add up to: OK rows,
// rows that failed and rows not tried for time (a failed row whose
// error is PanelConfigNotTriedTime, which Failed leaves out; the job's
// own Failed counts it).
type ReportJobPart struct {
	Part         string `json:"part"`
	OK           int    `json:"ok"`
	Failed       int    `json:"failed"`
	NotTriedTime int    `json:"not_tried_time"`
}

// ReportJobRow is the last backup of one subscription's unit by a job
// (the unit keys of state-jobs.json: files, db:<name>, db, repository).
type ReportJobRow struct {
	Subscription string `json:"subscription"`
	Unit         string `json:"unit"`
	OK           bool   `json:"ok"`
	Time         string `json:"time"`
	Error        string `json:"error"`
}

// jobUnits gives, per subscription the job covers, the state keys of the
// units a run of the job gives rows for: its sources (files; db:<name>
// per database, or db when the subscription has none) and repository
// (a failure before any unit).
func jobUnits(j config.Job, inv *inventory.Inventory) map[string]map[string]bool {
	exp := map[string]map[string]bool{}
	for _, s := range inv.CoveredBy(j.ID) {
		units := map[string]bool{RepositoryKey: true}
		for _, src := range j.Sources {
			switch {
			case src == DBTag && len(s.Databases) > 0:
				for _, d := range s.Databases {
					units[DBTag+":"+d.Name] = true
				}
			default:
				units[src] = true
			}
		}
		exp[s.Name] = units
	}
	return exp
}

// JobSchedule is what the report works a job's next run out from:
// jobs-due.json (Dues, or DuesErr when it cannot be read), the zone of
// the Runs (the server's local time) and the present of the due rule
// (the test clock of the contract where it is set).
type JobSchedule struct {
	Dues    JobDues
	DuesErr error
	Loc     *time.Location
	Now     time.Time
}

// NextRunOf is a job's next run as the report shows it, by the rule
// backup --due uses: the slot the job is due for and not yet started
// for (JobDue), so a job that fell due shows the slot backup --due will
// start it for; else the first slot after the later of its since in
// dues, its runs_since and now (JobNext). False for a job that is off
// or has no Runs.
func NextRunOf(j config.Job, dues JobDues, loc *time.Location, now time.Time) (time.Time, bool) {
	since := dues[j.ID].Since
	if s, ok := JobDue(j, loc, since, now); ok {
		return s, true
	}
	return JobNext(j, loc, since, now)
}

// BuildJobReport is the jobs part of the report: one entry per job of
// the configuration, in its order, from js (state-jobs.json). jsErr, when
// that file cannot be read, is each job's warning, and the jobs have no
// rows. With an inventory (inv not nil), only the rows of subscriptions
// the job covers now and of units it backs up now are reported, as the
// 0.3.0 rows are. The warning is "never run" before a job's first row,
// else when its newest good row is older than BackupStale. It never runs
// restic. Each job's on or off and next run come from the config and
// sched alone (jobs-due.json, never restic or the inventory); when
// jobs-due.json cannot be read, a job that is on with Runs has no next
// run and its warning says so after the one it has anyway.
func BuildJobReport(jobs []config.Job, js JobState, jsErr error, inv *inventory.Inventory, now time.Time, sched JobSchedule) []ReportJob {
	out := []ReportJob{}
	for _, j := range jobs {
		rj := jobResults(j, js, jsErr, inv, now)
		rj.Enabled = j.Enabled
		switch {
		case !j.Enabled || j.Runs == nil:
		case sched.DuesErr != nil:
			w := fmt.Sprintf("the next run cannot be worked out: %v", sched.DuesErr)
			if rj.Warning != "" {
				w = rj.Warning + "; " + w
			}
			rj.Warning = w
		default:
			if next, ok := NextRunOf(j, sched.Dues, sched.Loc, sched.Now); ok {
				u := next.UTC().Format(time.RFC3339)
				l := next.In(sched.Loc).Format(time.RFC3339)
				rj.NextRun, rj.NextRunLocal = &u, &l
			}
		}
		out = append(out, rj)
	}
	return out
}

// jobResults is a job's entry of the report from state-jobs.json: its
// rows, what they add up to and its warning.
func jobResults(j config.Job, js JobState, jsErr error, inv *inventory.Inventory, now time.Time) ReportJob {
	ts := func(t time.Time) *string { s := t.UTC().Format(time.RFC3339); return &s }
	rj := ReportJob{Job: j.ID, Name: j.Name, Rows: []ReportJobRow{}, Parts: []ReportJobPart{}}
	if jsErr != nil {
		rj.Warning = fmt.Sprintf("the results of job runs cannot be read: %v", jsErr)
		return rj
	}
	var exp map[string]map[string]bool
	if inv != nil {
		exp = jobUnits(j, inv)
	}
	st := js[j.ID]
	subs := make([]string, 0, len(st))
	for s := range st {
		subs = append(subs, s)
	}
	sort.Strings(subs)
	var last, good time.Time
	parts := map[string]*ReportJobPart{}
	for _, sub := range subs {
		keys := make([]string, 0, len(st[sub]))
		for k := range st[sub] {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		hasRow := false
		for _, k := range keys {
			r, ok := st[sub][k]["backup"]
			if !ok || exp != nil && !exp[sub][k] {
				continue
			}
			hasRow = true
			rj.Rows = append(rj.Rows, ReportJobRow{Subscription: sub, Unit: k, OK: r.OK, Time: *ts(r.Time), Error: r.Error})
			if p := PartOf(k); p != "" {
				if parts[p] == nil {
					parts[p] = &ReportJobPart{Part: p}
				}
				switch {
				case r.OK:
					parts[p].OK++
				case r.Error == PanelConfigNotTriedTime:
					parts[p].NotTriedTime++
				default:
					parts[p].Failed++
				}
			}
			if r.Time.After(last) {
				last = r.Time
			}
			if !r.OK {
				rj.Failed++
			} else if r.Time.After(good) {
				good = r.Time
			}
		}
		if hasRow {
			rj.Subscriptions++
		}
	}
	for _, p := range partOrder {
		if parts[p] != nil {
			rj.Parts = append(rj.Parts, *parts[p])
		}
	}
	rj.OK = len(rj.Rows) > 0 && rj.Failed == 0
	if !last.IsZero() {
		rj.LastRun = ts(last)
	}
	if !good.IsZero() {
		rj.LastSuccess = ts(good)
	}
	switch {
	case len(rj.Rows) == 0:
		rj.Warning = "never run"
	case good.IsZero():
		rj.Warning = "no good backup yet"
	case now.Sub(good) > BackupStale:
		rj.Warning = fmt.Sprintf("the newest good backup (%s) is older than 48 hours", *rj.LastSuccess)
	}
	return rj
}
