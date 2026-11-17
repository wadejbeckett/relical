package config

import (
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// A Job is one backup rule of the server: what it backs up (Sources and
// their options), for which part of the server (Covers, Except), where
// (Destination), when (Runs) and what it keeps (Keep). There is no job
// type: every job has the same fields (the generic job of the v2 design,
// section 1, fields 1 to 10 and On or off).
//
// Every field of the design is declared, so the strict decoding of the
// config knows each key, but Validate accepts only the values this
// version builds (validJobs): Mail, Website files and Databases, Covers of
// every kind but plan_item with an Except list (jobCovers), Incremental, a
// destination that prunes locally, a Keep table, Runs or none (a job run
// only when Run now is pressed), on or off, and none of the later options.
type Job struct {
	// ID is the job's stable id, ^j[a-z0-9-]{1,31}$ (ValidJobID). It
	// names the job in the inventory, on the command line and in the
	// snapshot tag job:<id>.
	ID string `json:"id"`
	// Name is the job's name in every list (field 1).
	Name string `json:"name"`
	// Sources are the data sources the job backs up (field 2): Source*.
	Sources []string `json:"sources"`
	// LeaveOutLogs skips the subscriptions' log files under Website files
	// (field 2a).
	LeaveOutLogs bool `json:"leave_out_logs"`
	// LeaveOut are patterns, relative to the subscription, that Website
	// files skips (field 2b).
	LeaveOut []string `json:"leave_out"`
	// ExtraFolders are the full paths the source extra-folders copies
	// (field 2c).
	ExtraFolders []string `json:"extra_folders"`
	// MailboxCleanup is whether stored mail is removed from the mailboxes
	// (field 2d); nil: mail is left in the mailboxes.
	MailboxCleanup *MailboxCleanup `json:"mailbox_cleanup"`
	// Covers is which part of the server the job backs up (field 3).
	Covers Covers `json:"covers"`
	// Except are the GUIDs of subscriptions left out although Covers takes
	// them (field 3a); empty when Covers.Kind is CoversSubscriptions. Like
	// Covers it is only validated: the core never resolves it.
	Except []string `json:"except"`
	// BackupType is how each run stores data (field 4): only
	// BackupIncremental; left out, it is BackupIncremental.
	BackupType string `json:"backup_type"`
	// Destination is the name of the destination the job writes to
	// (field 5), a key of Config.Destinations.
	Destination string `json:"destination"`
	// Runs is when the job runs (field 6); nil: only when Run now is
	// pressed.
	Runs *Runs `json:"runs"`
	// RunsSince is the time, in RFC 3339, from which the job's Runs
	// count (RunsSinceTime): the extension sets it to the present when a
	// job is added, turned on, or its Runs changed, so no slot from before
	// that is ever due. Required when Runs is set; "" or left out
	// otherwise is allowed.
	RunsSince string `json:"runs_since,omitempty"`
	// Keep is which copies stay (field 7).
	Keep Keep `json:"keep"`
	// WarnHours is the age of the newest good copy that raises a warning
	// (field 8); 0: twice the interval of Runs.
	WarnHours int `json:"warn_hours"`
	// CustomersMayRestore is whether customers see and restore this job's
	// copies (field 9).
	CustomersMayRestore bool `json:"customers_may_restore"`
	// Notify is the mail address told of failures (field 10); "": the
	// server's address.
	Notify string `json:"notify"`
	// Enabled is whether the job runs (On or off).
	Enabled bool `json:"enabled"`
}

// The data sources of a job (field 2). The first three are taken for each
// covered subscription and named like the inventory's features; the last
// two are taken from the server.
const (
	SourceFiles          = "files"
	SourceDB             = "db"
	SourceMail           = "mail"
	SourcePanelConfig    = "panel-config"
	SourceServerSettings = "server-settings"
	SourceExtraFolders   = "extra-folders"
)

// JobSources are every data source of the design, in the order of the
// form.
var JobSources = []string{SourceFiles, SourceDB, SourceMail, SourcePanelConfig, SourceServerSettings, SourceExtraFolders}

// BuiltJobSources are the data sources this version backs up in a job:
// Website files, Databases and Mail, the parts taken for each covered
// subscription, and the subscription's panel configuration, which a
// job's run takes in a phase of its own after the other parts. The
// order of a job's sources does not matter to its run.
var BuiltJobSources = []string{SourceFiles, SourceDB, SourceMail, SourcePanelConfig}

// Covers is which part of the server a job backs up. Kind is one of
// Covers*. Items are GUIDs: of service plans for CoversPlans, of
// customers or resellers for CoversClients, of subscriptions for
// CoversSubscriptions; there are none for CoversServer and
// CoversSwitchedOn. CoversPlanItem is declared but refused.
//
// The core never resolves a kind, its items or a job's Except: a run
// backs up, and a forget thins, exactly the subscriptions whose inventory
// entry names the job (inventory.Inventory.CoveredBy). The extension
// works out which subscriptions those are.
type Covers struct {
	Kind  string   `json:"kind"`
	Items []string `json:"items"`
}

// The kinds of Covers (field 3).
const (
	CoversServer        = "server"
	CoversSwitchedOn    = "switched_on"
	CoversPlanItem      = "plan_item"
	CoversPlans         = "plans"
	CoversClients       = "clients"
	CoversSubscriptions = "subscriptions"
)

var coversKinds = []string{CoversServer, CoversSwitchedOn, CoversPlanItem, CoversPlans, CoversClients, CoversSubscriptions}

// GUIDPattern is the rule of a panel GUID as the inventory gives it
// (lower case); the extension's CoreRules::GUID is the same rule.
const GUIDPattern = `^[0-9a-f][0-9a-f-]{7,63}$`

var guidRE = regexp.MustCompile(GUIDPattern)

// ValidGUID reports whether g is a panel GUID (GUIDPattern).
func ValidGUID(g string) bool { return guidRE.MatchString(g) }

// BackupIncremental is the one backup type (field 4).
const BackupIncremental = "incremental"

// Runs is a job's schedule (field 6): every Hours hours at Minute, or
// daily, weekly on Weekday, or monthly on MonthDay ("1" to "28" or
// "last"), at At (HH:MM, server time). Every names which (Runs*); every
// field the form does not use is at its zero value.
type Runs struct {
	Every    string `json:"every"`
	Hours    int    `json:"hours"`
	Minute   int    `json:"minute"`
	At       string `json:"at"`
	Weekday  string `json:"weekday"`
	MonthDay string `json:"month_day"`
}

// The forms of Runs (Runs.Every).
const (
	RunsHours   = "hours"
	RunsDaily   = "daily"
	RunsWeekly  = "weekly"
	RunsMonthly = "monthly"
)

var runsForms = []string{RunsHours, RunsDaily, RunsWeekly, RunsMonthly}

// RunsEveryHours are the values of Runs.Hours: each divides a day.
var RunsEveryHours = []int{1, 2, 3, 4, 6, 8, 12}

// Weekdays are the values of Runs.Weekday, Monday first.
var Weekdays = []string{"monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"}

// RunsLastDay is the Runs.MonthDay of the last day of each month.
const RunsLastDay = "last"

// MaxRunsMonthDay is the highest numbered Runs.MonthDay: every month has
// it.
const MaxRunsMonthDay = 28

var runsAtRE = regexp.MustCompile(`^([01][0-9]|2[0-3]):[0-5][0-9]$`)

// Clock returns the hour and minute of At, and false when At is not
// HH:MM from 00:00 to 23:59.
func (r Runs) Clock() (hour, minute int, ok bool) {
	if !runsAtRE.MatchString(r.At) {
		return 0, 0, false
	}
	h, _ := strconv.Atoi(r.At[:2])
	m, _ := strconv.Atoi(r.At[3:])
	return h, m, true
}

// RunsSinceTime returns RunsSince as a time, and false when it is left
// out (or does not parse, which Validate refuses).
func (j Job) RunsSinceTime() (time.Time, bool) {
	if j.RunsSince == "" {
		return time.Time{}, false
	}
	t, err := time.Parse(time.RFC3339, j.RunsSince)
	if err != nil {
		return time.Time{}, false
	}
	return t, true
}

// MailboxCleanup is a job's mailbox clean-up (field 2d).
type MailboxCleanup struct {
	Remove             bool `json:"remove"`
	OlderThanDays      int  `json:"older_than_days"`
	KeepFlagged        bool `json:"keep_flagged"`
	CustomersMayChoose bool `json:"customers_may_choose"`
	CustomersMinDays   int  `json:"customers_min_days"`
}

// Keep is a job's Keep (field 7): the Keep table, or Everything (Keep
// everything (archive)), which never thins anything the job stored.
// Yearly (one a year for the last N years) is new in 0.4.0 slice 3: a
// keep saved by releases 1 to 3 has no key yearly and reads 0, and it is
// left out of the JSON when 0, so such a job encodes to the keys it was
// read from.
type Keep struct {
	Hourly     int  `json:"hourly"`
	Daily      int  `json:"daily"`
	Weekly     int  `json:"weekly"`
	Monthly    int  `json:"monthly"`
	Yearly     int  `json:"yearly,omitempty"`
	Last       int  `json:"last"`
	Everything bool `json:"everything"`
}

// Retention is the Keep table as the retention restic's forget applies.
func (k Keep) Retention() Retention {
	return Retention{Hourly: k.Hourly, Daily: k.Daily, Weekly: k.Weekly, Monthly: k.Monthly, Yearly: k.Yearly, Last: k.Last}
}

// MaxKeepCount bounds each count of a job's Keep table (the design's 0 to
// 999). A subscription's retention for a job in the inventory is a
// Retention and may go up to MaxRetentionLast.
const MaxKeepCount = 999

// MaxJobName bounds a job's name, in characters.
const MaxJobName = 100

// JobNameBad is the sentence of a job name with "<" or ">", the same as
// the extension's: a job name reaches Plesk's page titles and messages.
const JobNameBad = `Use at most 100 characters, without control characters, "<" or ">".`

var jobIDRE = regexp.MustCompile(`^j[a-z0-9-]{1,31}$`)

// ValidJobID accepts a job id: j and 1 to 31 lower-case letters, digits
// or hyphens. It never holds a comma or a colon, so job:<id> is one
// restic tag.
func ValidJobID(id string) bool { return jobIDRE.MatchString(id) }

// Job returns the job with id.
func (c *Config) Job(id string) (Job, bool) {
	for _, j := range c.Jobs {
		if j.ID == id {
			return j, true
		}
	}
	return Job{}, false
}

// notBuilt is the message of a value this version does not build.
const notBuilt = "is not built in this version"

// validJobs checks every job: its id (well formed, used once), its name,
// its sources, its destination (defined, and pruned locally: a
// destination with prune "remote" would only print a forget with no tag
// filter, which an operator might run over every job's copies), its Keep
// table, and that every field this version does not build keeps the value
// that means "not used".
func (c *Config) validJobs() []error {
	var errs []error
	ids := map[string]int{}
	for _, j := range c.Jobs {
		ids[j.ID]++
	}
	for i, j := range c.Jobs {
		where := fmt.Sprintf("jobs[%d]", i)
		if ValidJobID(j.ID) {
			where = "job " + j.ID
		}
		add := func(format string, args ...any) {
			errs = append(errs, fmt.Errorf(where+": "+format, args...))
		}
		switch {
		case !ValidJobID(j.ID):
			add("id %q must match %s", j.ID, jobIDRE)
		case ids[j.ID] > 1:
			add("id %q is used by more than one job", j.ID)
		}
		switch {
		case strings.TrimSpace(j.Name) == "":
			add("name is required")
		case strings.IndexFunc(j.Name, unicode.IsControl) >= 0:
			add("name must have no control characters")
		case utf8.RuneCountInString(j.Name) > MaxJobName:
			add("name must be at most %d characters", MaxJobName)
		case strings.ContainsAny(j.Name, "<>"):
			add("name: %s", JobNameBad)
		}
		errs = append(errs, jobSources(where, j.Sources)...)
		if len(j.LeaveOut) > 0 {
			add("leave_out " + notBuilt)
		}
		if len(j.ExtraFolders) > 0 {
			add("extra_folders " + notBuilt)
		}
		if j.MailboxCleanup != nil {
			add("mailbox_cleanup " + notBuilt)
		}
		errs = append(errs, jobCovers(where, j.Covers, j.Except)...)
		if j.BackupType != BackupIncremental {
			add("backup_type %q %s (only %q)", j.BackupType, notBuilt, BackupIncremental)
		}
		if d, ok := c.Destinations[j.Destination]; !ok {
			add("destination %q is not in destinations", j.Destination)
		} else if d.Prune != "local" {
			add("destination %q prunes on its own host (prune %q); a job may write only to a destination that prunes locally", j.Destination, d.Prune)
		}
		if j.Runs != nil {
			errs = append(errs, jobRuns(where, *j.Runs)...)
			if j.RunsSince == "" {
				add("runs needs runs_since")
			}
		}
		if j.RunsSince != "" {
			if _, err := time.Parse(time.RFC3339, j.RunsSince); err != nil {
				add("runs_since %q is not a time in RFC 3339 form (2026-11-01T00:00:00Z)", j.RunsSince)
			}
		}
		errs = append(errs, jobKeep(where, j.Keep)...)
		if j.WarnHours != 0 {
			add("warn_hours " + notBuilt)
		}
		if j.CustomersMayRestore {
			add("customers_may_restore " + notBuilt)
		}
		if j.Notify != "" {
			add("notify " + notBuilt)
		}
	}
	return errs
}

// jobSources checks a job's data sources: at least one, each a data
// source, each once, and each one this version builds.
func jobSources(where string, sources []string) []error {
	if len(sources) == 0 {
		return []error{fmt.Errorf("%s: sources: tick at least one data source", where)}
	}
	var errs []error
	seen := map[string]bool{}
	for _, s := range sources {
		switch {
		case !contains(JobSources, s):
			errs = append(errs, fmt.Errorf("%s: sources: %q is not a data source (%s)", where, s, strings.Join(JobSources, ", ")))
		case seen[s]:
			errs = append(errs, fmt.Errorf("%s: sources: %q is listed twice", where, s))
		case !contains(BuiltJobSources, s):
			errs = append(errs, fmt.Errorf("%s: sources: %q %s", where, s, notBuilt))
		}
		seen[s] = true
	}
	return errs
}

// coversItemsNamed is what the items of each kind that names items must
// name at least one of.
var coversItemsNamed = map[string]string{
	CoversPlans:         "service plan",
	CoversClients:       "customer or reseller",
	CoversSubscriptions: "subscription",
}

// jobCovers checks a job's Covers and Except: a kind of covers, not
// plan_item; no items for server and switched_on, at least one for
// plans, clients and subscriptions, each a GUID listed once; every
// Except entry a GUID listed once, and no Except when the kind is
// subscriptions. Items are not checked against the inventory, which is
// loaded after the config. Every fault is reported.
func jobCovers(where string, covers Covers, except []string) []error {
	var errs []error
	add := func(format string, args ...any) {
		errs = append(errs, fmt.Errorf(where+": "+format, args...))
	}
	switch k := covers.Kind; {
	case !contains(coversKinds, k):
		add("covers.kind %q is not a kind of covers (%s)", k, strings.Join(coversKinds, ", "))
	case k == CoversPlanItem:
		add("covers.kind %q %s", k, notBuilt)
	case k == CoversServer && len(covers.Items) > 0:
		add("covers.items must be empty when the job covers the whole server")
	case k == CoversSwitchedOn && len(covers.Items) > 0:
		add("covers.items must be empty when the job covers the subscriptions that have Relical switched on")
	case coversItemsNamed[k] != "" && len(covers.Items) == 0:
		add("covers.items must name at least one %s when covers.kind is %q", coversItemsNamed[k], k)
	case coversItemsNamed[k] != "":
		errs = append(errs, guidList(where, "covers.items", covers.Items)...)
	}
	errs = append(errs, guidList(where, "except", except)...)
	if covers.Kind == CoversSubscriptions && len(except) > 0 {
		add("except must be empty when covers.kind is %q (only these subscriptions)", CoversSubscriptions)
	}
	return errs
}

// guidList refuses each entry of list (named field) that is not a GUID
// or is listed twice.
func guidList(where, field string, list []string) []error {
	var errs []error
	seen := map[string]bool{}
	for i, g := range list {
		switch {
		case !ValidGUID(g):
			errs = append(errs, fmt.Errorf("%s: %s[%d] %q is not a GUID (%s)", where, field, i, g, GUIDPattern))
		case seen[g]:
			errs = append(errs, fmt.Errorf("%s: %s[%d] %q is listed twice", where, field, i, g))
		}
		seen[g] = true
	}
	return errs
}

// Check is the config's rule for a job's Runs (the one Validate applies),
// for a Runs that is not part of a configuration: nil, or every refusal,
// each "runs: <reason>".
func (r Runs) Check() error { return errors.Join(jobRuns("runs", r)...) }

// Check is the config's rule for a job's Keep (the one Validate applies),
// for a Keep that is not part of a configuration: nil, or every refusal,
// each "keep: <reason>".
func (k Keep) Check() error { return errors.Join(jobKeep("keep", k)...) }

// jobRuns checks a job's Runs: a form, its own fields in range, and
// every field the form does not use at its zero value.
func jobRuns(where string, r Runs) []error {
	var errs []error
	add := func(format string, args ...any) {
		errs = append(errs, fmt.Errorf(where+": "+format, args...))
	}
	if !contains(runsForms, r.Every) {
		add("runs.every %q is not a form of runs (%s)", r.Every, strings.Join(runsForms, ", "))
		return errs
	}
	uses := map[string]bool{
		"hours":     r.Every == RunsHours,
		"minute":    r.Every == RunsHours,
		"at":        r.Every != RunsHours,
		"weekday":   r.Every == RunsWeekly,
		"month_day": r.Every == RunsMonthly,
	}
	if uses["hours"] && !containsInt(RunsEveryHours, r.Hours) {
		add("runs.hours %d must be one of 1, 2, 3, 4, 6, 8, 12", r.Hours)
	}
	if uses["minute"] && (r.Minute < 0 || r.Minute > 59) {
		add("runs.minute %d must be a whole number from 0 to 59", r.Minute)
	}
	if uses["at"] && !runsAtRE.MatchString(r.At) {
		add("runs.at %q must be a time HH:MM from 00:00 to 23:59", r.At)
	}
	if uses["weekday"] && !contains(Weekdays, r.Weekday) {
		add("runs.weekday %q must be a day from monday to sunday", r.Weekday)
	}
	if uses["month_day"] && !validMonthDay(r.MonthDay) {
		add("runs.month_day %q must be a day from 1 to %d or %s", r.MonthDay, MaxRunsMonthDay, RunsLastDay)
	}
	for _, f := range []struct {
		key  string
		zero bool
		as   string
	}{
		{"hours", r.Hours == 0, "0"},
		{"minute", r.Minute == 0, "0"},
		{"at", r.At == "", `""`},
		{"weekday", r.Weekday == "", `""`},
		{"month_day", r.MonthDay == "", `""`},
	} {
		if !uses[f.key] && !f.zero {
			add("runs.%s must be %s when runs.every is %q", f.key, f.as, r.Every)
		}
	}
	return errs
}

// validMonthDay accepts "1" to "28", without a leading zero, or "last".
func validMonthDay(d string) bool {
	if d == RunsLastDay {
		return true
	}
	n, err := strconv.Atoi(d)
	return err == nil && n >= 1 && n <= MaxRunsMonthDay && strconv.Itoa(n) == d
}

// MonthDayNumber returns the day of a numbered MonthDay, or 0 for
// RunsLastDay.
func (r Runs) MonthDayNumber() int {
	n, _ := strconv.Atoi(r.MonthDay)
	return n
}

func containsInt(list []int, v int) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

// jobKeep checks a job's Keep. Keep everything has every count of the
// table at 0, so a record never means both; otherwise each count of the
// table is 0 to MaxKeepCount and one is above 0 (keep at least one copy,
// a rule of the table alone).
func jobKeep(where string, k Keep) []error {
	counts := []struct {
		key string
		v   int
	}{{"hourly", k.Hourly}, {"daily", k.Daily}, {"weekly", k.Weekly}, {"monthly", k.Monthly}, {"yearly", k.Yearly}, {"last", k.Last}}
	var errs []error
	if k.Everything {
		for _, n := range counts {
			if n.v != 0 {
				errs = append(errs, fmt.Errorf("%s: keep.everything keeps every copy, so keep.%s must be 0, not %d", where, n.key, n.v))
			}
		}
		return errs
	}
	for _, n := range counts {
		if n.v < 0 || n.v > MaxKeepCount {
			errs = append(errs, fmt.Errorf("%s: keep.%s %d must be a whole number from 0 to %d", where, n.key, n.v, MaxKeepCount))
		}
	}
	if len(errs) == 0 && k.Hourly+k.Daily+k.Weekly+k.Monthly+k.Yearly+k.Last == 0 {
		errs = append(errs, fmt.Errorf("%s: keep: keep at least one copy: set one count above 0", where))
	}
	return errs
}
