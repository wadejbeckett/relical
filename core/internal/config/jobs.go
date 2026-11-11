package config

import (
	"fmt"
	"regexp"
	"strings"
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
// version builds (validJobs): Website files and Databases, the whole
// server, Incremental, a destination that prunes locally, a Keep table,
// no schedule (a job runs only when Run now is pressed) and none of the
// later options.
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
	// Except are the ids of subscriptions left out although Covers takes
	// them (field 3a).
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

// BuiltJobSources are the data sources this version backs up in a job.
var BuiltJobSources = []string{SourceFiles, SourceDB}

// Covers is which part of the server a job backs up. Kind is one of
// Covers*; Items are the plan item (one), service plans, clients or
// subscriptions it names, and empty for CoversServer.
type Covers struct {
	Kind  string   `json:"kind"`
	Items []string `json:"items"`
}

// The kinds of Covers (field 3).
const (
	CoversServer        = "server"
	CoversPlanItem      = "plan_item"
	CoversPlans         = "plans"
	CoversClients       = "clients"
	CoversSubscriptions = "subscriptions"
)

var coversKinds = []string{CoversServer, CoversPlanItem, CoversPlans, CoversClients, CoversSubscriptions}

// BackupIncremental is the one backup type (field 4).
const BackupIncremental = "incremental"

// Runs is a job's schedule (field 6): every Hours hours at Minute, or
// daily, weekly on Weekday, or monthly on MonthDay ("1" to "28" or
// "last"), at At (HH:MM, server time). Every names which.
type Runs struct {
	Every    string `json:"every"`
	Hours    int    `json:"hours"`
	Minute   int    `json:"minute"`
	At       string `json:"at"`
	Weekday  string `json:"weekday"`
	MonthDay string `json:"month_day"`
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
type Keep struct {
	Hourly     int  `json:"hourly"`
	Daily      int  `json:"daily"`
	Weekly     int  `json:"weekly"`
	Monthly    int  `json:"monthly"`
	Last       int  `json:"last"`
	Everything bool `json:"everything"`
}

// Retention is the Keep table as the retention restic's forget applies.
func (k Keep) Retention() Retention {
	return Retention{Hourly: k.Hourly, Daily: k.Daily, Weekly: k.Weekly, Monthly: k.Monthly, Last: k.Last}
}

// MaxKeepCount bounds each count of a job's Keep table (the design's 0 to
// 999). A subscription's retention for a job in the inventory is a
// Retention and may go up to MaxRetentionLast.
const MaxKeepCount = 999

// MaxJobName bounds a job's name, in characters.
const MaxJobName = 100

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
		switch {
		case !contains(coversKinds, j.Covers.Kind):
			add("covers.kind %q is not a kind of covers (%s)", j.Covers.Kind, strings.Join(coversKinds, ", "))
		case j.Covers.Kind != CoversServer:
			add("covers.kind %q %s (only %q, the whole server)", j.Covers.Kind, notBuilt, CoversServer)
		case len(j.Covers.Items) > 0:
			add("covers.items must be empty when the job covers the whole server")
		}
		if len(j.Except) > 0 {
			add("except " + notBuilt)
		}
		if j.BackupType != BackupIncremental {
			add("backup_type %q %s (only %q)", j.BackupType, notBuilt, BackupIncremental)
		}
		if d, ok := c.Destinations[j.Destination]; !ok {
			add("destination %q is not in destinations", j.Destination)
		} else if d.Prune != "local" {
			add("destination %q prunes on its own host (prune %q); a job may write only to a destination that prunes locally", j.Destination, d.Prune)
		}
		if j.Runs != nil {
			add("runs %s (a job runs only when Run now is pressed)", notBuilt)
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
		if !j.Enabled {
			add("enabled false (a job turned off) " + notBuilt)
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

// jobKeep checks a job's Keep: Keep everything is not built yet; each
// count of the table is 0 to MaxKeepCount and one is above 0.
func jobKeep(where string, k Keep) []error {
	if k.Everything {
		return []error{fmt.Errorf("%s: keep.everything %s", where, notBuilt)}
	}
	var errs []error
	for _, n := range []struct {
		key string
		v   int
	}{{"hourly", k.Hourly}, {"daily", k.Daily}, {"weekly", k.Weekly}, {"monthly", k.Monthly}, {"last", k.Last}} {
		if n.v < 0 || n.v > MaxKeepCount {
			errs = append(errs, fmt.Errorf("%s: keep.%s %d must be a whole number from 0 to %d", where, n.key, n.v, MaxKeepCount))
		}
	}
	if len(errs) == 0 && k.Hourly+k.Daily+k.Weekly+k.Monthly+k.Last == 0 {
		errs = append(errs, fmt.Errorf("%s: keep: keep at least one copy: set one count above 0", where))
	}
	return errs
}
