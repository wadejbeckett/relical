// Package inventory resolves which subscriptions Relical covers: a static
// list in the config, or the JSON printed by inventory_command (a panel
// adapter). The adapter is trusted to run as root, but everything it says
// is validated before any path or name is used.
package inventory

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"regexp"
	"sort"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

type Database struct {
	Type string `json:"type"`
	Name string `json:"name"`
}

type Subscription struct {
	ID           string            `json:"id"`
	Name         string            `json:"name"`
	RenamedFrom  string            `json:"renamed_from"`
	SysUser      string            `json:"sys_user"`
	UID          int               `json:"uid"`
	GID          int               `json:"gid"`
	Home         string            `json:"home"`
	Features     []string          `json:"features"`
	MailDomains  []string          `json:"mail_domains"`
	Files        []string          `json:"files"`
	FileExcludes []string          `json:"file_excludes"`
	Databases    []Database        `json:"databases"`
	Destination  string            `json:"destination"`
	Retention    *config.Retention `json:"retention"`
	// PanelStatus is PanelActive or PanelSuspended (the panel suspended or
	// disabled the subscription); Owner is the panel account it belongs
	// to. Both are required when Archive is set.
	PanelStatus Text   `json:"panel_status"`
	Owner       *Owner `json:"owner"`
	// Archive is the email archiving of the subscription's domains (nil:
	// no archived domain).
	Archive *Archive `json:"archive"`
	// ArchiveInvalid, when not empty, is why the archive object (or a
	// field it depends on: panel_status, owner, id) failed validation.
	// Only the archive part fails: the subscription stays in the inventory
	// and its backups run, but none of its domains counts as archived (see
	// ArchivedDomain) and the state of each GUID it names is unknown (see
	// LiveDomain). It is the core's finding, never the adapter's, so it is
	// not part of the JSON.
	ArchiveInvalid string `json:"-"`
	// Jobs are the config's jobs that cover this subscription, as the
	// adapter resolved Covers and Except, each with this subscription's
	// own retention for it (new in 0.4.0; absent or empty: no job covers
	// it). An id the config does not list covers nothing.
	Jobs []SubscriptionJob `json:"jobs"`
	// LeftJobs are the ids of the config's jobs whose copies the
	// subscription still holds but which no longer cover it (new in
	// slice 4; absent or empty: none). They only keep the subscription
	// listed, so that snapshots, ls and restore with --job can read
	// those copies: no backup or forget reads them (Job, CoveredBy and
	// JobOnly see to that). An id the config does not list means
	// nothing.
	LeftJobs []string `json:"left_jobs,omitempty"`
}

// SubscriptionJob is one job that covers a subscription. Retention, when
// set, is what that job keeps of this subscription instead of the job's
// Keep table. It is a Retention, not a job's Keep, so it accepts the
// extension's KEEP_EVERYTHING (10000 of each count), the retention of a
// subscription whose settings cannot be read.
type SubscriptionJob struct {
	ID        string            `json:"id"`
	Retention *config.Retention `json:"retention"`
}

// Job returns the entry of the job with id, when it covers s.
func (s Subscription) Job(id string) (SubscriptionJob, bool) {
	for _, j := range s.Jobs {
		if j.ID == id {
			return j, true
		}
	}
	return SubscriptionJob{}, false
}

// The panel statuses of a subscription.
const (
	PanelActive    = "active"
	PanelSuspended = "suspended"
)

// Text is a string the adapter gives for the archive part only. A value
// that is not a JSON string is kept as its JSON text, which no rule
// accepts, so the archive part fails instead of the whole inventory.
type Text string

func (t *Text) UnmarshalJSON(b []byte) error {
	var s string
	if json.Unmarshal(b, &s) == nil {
		*t = Text(s)
		return nil
	}
	*t = Text(bytes.TrimSpace(b))
	return nil
}

// Owner is the panel account a subscription belongs to.
type Owner struct {
	ID    string `json:"id"`
	Login string `json:"login"`
	Type  string `json:"type"` // admin, reseller or customer
	// problems are the keys whose value could not be read (see fields).
	problems problems
}

// UnmarshalJSON refuses unknown keys, like the rest of the inventory, and
// records a value of the wrong type for validation, which fails only the
// archive part (the owner matters only to an archive).
func (o *Owner) UnmarshalJSON(b []byte) error {
	*o = Owner{}
	var err error
	o.problems, _, err = fields(b, map[string]any{"id": &o.ID, "login": &o.Login, "type": &o.Type})
	return err
}

// Archive is a subscription's archive settings as the adapter resolved
// them, with the domains whose archiving is on.
type Archive struct {
	Mode          string          `json:"mode"` // copy or copy-delete
	AgeDays       int             `json:"age_days"`
	KeepFlagged   bool            `json:"keep_flagged"`
	IntervalHours int             `json:"interval_hours"`
	Destination   string          `json:"destination"`
	SingleCopyAck bool            `json:"single_copy_ack"`
	Domains       []ArchiveDomain `json:"domains"`
	// problems are the keys whose value could not be read (see fields) or
	// that the adapter left out or gave as null. A left-out or null bool
	// would read as false, and keep_flagged false lets flagged mail be
	// removed, so every key is required.
	problems problems
}

// archiveKeys are the keys every archive object carries.
var archiveKeys = []string{"mode", "age_days", "keep_flagged", "interval_hours", "destination", "single_copy_ack", "domains"}

// UnmarshalJSON refuses unknown keys, as the rest of the inventory does,
// and records for validation the keys that are missing, null or of the
// wrong type: those fail only the archive part, an unknown key the whole
// inventory. A missing or null domains reads as no domain, which the
// count rule refuses.
func (a *Archive) UnmarshalJSON(b []byte) error {
	*a = Archive{}
	p, given, err := fields(b, map[string]any{
		"mode": &a.Mode, "age_days": &a.AgeDays, "keep_flagged": &a.KeepFlagged, "interval_hours": &a.IntervalHours,
		"destination": &a.Destination, "single_copy_ack": &a.SingleCopyAck, "domains": &a.Domains,
	})
	if err != nil {
		return err
	}
	if _, notObject := p[""]; !notObject {
		for _, k := range archiveKeys {
			if !given[k] && k != "domains" {
				p[k] = "is required"
			}
		}
	}
	a.problems = p
	return nil
}

// problems maps a key of a JSON object to why its value cannot be used;
// the key "" stands for the object itself (it is not an object).
type problems map[string]string

// list returns the problems in the order of keys, each as "<prefix>.<key>:
// <why>", or only "<prefix>: <why>" when the value is not an object.
func (p problems) list(prefix string, keys []string) []string {
	if why, ok := p[""]; ok {
		return []string{prefix + ": " + why}
	}
	var out []string
	for _, k := range keys {
		if why, ok := p[k]; ok {
			out = append(out, prefix+"."+k+": "+why)
		}
	}
	return out
}

// has reports whether the value of key cannot be used, so no rule is
// checked on it: it has a problem, or the whole value is not an object.
func (p problems) has(key string) bool {
	_, notObject := p[""]
	_, ok := p[key]
	return notObject || ok
}

// fields decodes the JSON object b into dst, one pointer per key, and
// returns the keys given a value other than null. A key not in dst fails,
// as an unknown key does anywhere in the inventory (an adapter's typo
// fails loudly), and so does an unknown key nested in a value. A value of
// the wrong type, or b not being an object, is returned as a problem
// instead, for the caller to fail only its own part. A null value leaves
// the zero value.
func fields(b []byte, dst map[string]any) (problems, map[string]bool, error) {
	p, given := problems{}, map[string]bool{}
	var raw map[string]json.RawMessage
	if json.Unmarshal(b, &raw) != nil || raw == nil {
		p[""] = "is not a JSON object"
		return p, given, nil
	}
	keys := make([]string, 0, len(raw))
	for k := range raw {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	for _, k := range keys {
		if _, ok := dst[k]; !ok {
			return nil, nil, fmt.Errorf("json: unknown field %q", k)
		}
	}
	for _, k := range keys {
		if !isSet(raw[k]) {
			continue
		}
		given[k] = true
		err := json.Unmarshal(raw[k], dst[k])
		var te *json.UnmarshalTypeError
		switch {
		case errors.As(err, &te):
			p[k] = fmt.Sprintf("has the wrong type (a JSON %s where %s is expected)", te.Value, te.Type)
		case err != nil:
			return nil, nil, err
		}
	}
	return p, given, nil
}

// ArchiveDomain is one domain of a subscription whose archiving is on.
// GUID is the panel's stable identity of the domain: an archive is bound
// to it, never to the name.
type ArchiveDomain struct {
	ID        string   `json:"id"`
	GUID      string   `json:"guid"`
	Name      string   `json:"name"`
	State     string   `json:"state"`      // active or frozen
	EnabledBy []string `json:"enabled_by"` // plan, admin, api
	FrozenBy  []string `json:"frozen_by"`  // panel, admin, api; non-empty exactly when frozen
	// problems are the keys whose value could not be read (see fields).
	problems problems
}

// archiveDomainKeys are the keys of an archive domain, in their order.
var archiveDomainKeys = []string{"id", "guid", "name", "state", "enabled_by", "frozen_by"}

// UnmarshalJSON refuses unknown keys and records a value of the wrong
// type, which fails only the archive part.
func (d *ArchiveDomain) UnmarshalJSON(b []byte) error {
	*d = ArchiveDomain{}
	var err error
	d.problems, _, err = fields(b, map[string]any{
		"id": &d.ID, "guid": &d.GUID, "name": &d.Name, "state": &d.State, "enabled_by": &d.EnabledBy, "frozen_by": &d.FrozenBy,
	})
	return err
}

// DomainOff is a live domain of the panel that is in no archive object,
// with the sources that switched its archiving off explicitly (admin,
// api, client; empty when none did).
type DomainOff struct {
	GUID string `json:"guid"`
	// Name is the domain's name; restores read it to register their
	// folders under the GUID of a target domain whose archiving is off.
	Name  string   `json:"name"`
	OffBy []string `json:"off_by"`
	// problems are the keys whose value could not be read (see fields).
	problems problems
}

// UnmarshalJSON refuses unknown keys and records a value of the wrong
// type, which makes only domains_off unusable (DomainsOffInvalid).
func (d *DomainOff) UnmarshalJSON(b []byte) error {
	*d = DomainOff{}
	var err error
	d.problems, _, err = fields(b, map[string]any{"guid": &d.GUID, "name": &d.Name, "off_by": &d.OffBy})
	return err
}

// DomainOffGUID is the GUID of the live domain name whose archiving is
// off, from domains_off: "" when the list cannot be used or its entries
// with that name (a valid domain name and GUID) do not give exactly one
// GUID. A name that is not a domain name only hides its own entry from
// this lookup; purge reads the GUIDs alone.
func (inv Inventory) DomainOffGUID(name string) string {
	if inv.DomainsOffInvalid != "" {
		return ""
	}
	guid := ""
	for _, d := range inv.DomainsOff {
		if !config.ValidDomain(d.Name) || !ValidGUID(d.GUID) || !strings.EqualFold(d.Name, name) {
			continue
		}
		if guid != "" && guid != d.GUID {
			return ""
		}
		guid = d.GUID
	}
	return guid
}

// The values of the archive fields.
var (
	ArchiveModes     = []string{"copy", "copy-delete"}
	ArchiveStates    = []string{"active", "frozen"}
	EnabledSources   = []string{"plan", "admin", "api"}
	FrozenSources    = []string{"panel", "admin", "api"}
	OffSources       = []string{"admin", "api", "client"}
	OwnerTypes       = []string{"admin", "reseller", "customer"}
	ArchiveIntervals = []int{6, 12, 24}
)

// Limits of an archive object.
const (
	MinArchiveAgeDays  = 30
	MaxArchiveAgeDays  = 36500
	MaxArchiveDomains  = 1000
	clientDestinations = "client:"
)

// Has reports whether feature is among the subscription's features.
func (s Subscription) Has(feature string) bool {
	for _, f := range s.Features {
		if f == feature {
			return true
		}
	}
	return false
}

type Server struct {
	Features      []string `json:"features"`
	ConfigCommand []string `json:"config_command"`
	ConfigExt     string   `json:"config_ext"`
	// EncryptWithRepoKey (default true) gives config_command the _server
	// repository's key as PLESK_BACKUP_PASSWORD, so that the passwords
	// inside the panel's backup are encrypted with it.
	EncryptWithRepoKey *bool `json:"encrypt_with_repo_key"`
	// SubscriptionConfigCommand writes one subscription's panel
	// configuration to a file; a job's configuration part backs the file
	// up into that subscription's repository. The argument that is
	// exactly {subscription} is replaced by the subscription's name, and
	// the one that is exactly {output} by a file in the staging directory.
	// Optional: only jobs use it, so Load clears an invalid value and
	// keeps the reason in SubscriptionConfigError instead of failing.
	SubscriptionConfigCommand []string `json:"subscription_config_command,omitempty"`
	// SubscriptionConfigError says why Load cleared an invalid
	// SubscriptionConfigCommand; empty when it was valid or absent.
	SubscriptionConfigError string `json:"-"`
}

// Has reports whether feature is among the server's features.
func (s *Server) Has(feature string) bool {
	if s == nil {
		return false
	}
	for _, f := range s.Features {
		if f == feature {
			return true
		}
	}
	return false
}

// Encrypt reports whether encrypt_with_repo_key is on (the default).
func (s *Server) Encrypt() bool { return s.EncryptWithRepoKey == nil || *s.EncryptWithRepoKey }

// Rename is a subscription whose panel name changed. Its backups go to a
// new repository under the new name; the old repository is left as it is.
type Rename struct {
	Subscription string `json:"subscription"`
	RenamedFrom  string `json:"renamed_from"`
	Note         string `json:"note"`
}

// Skip is something left out of the inventory, with its reason. An
// adapter's entry is informational (a mail-only customer has no website)
// unless it is marked "invalid": true, which an adapter uses when the
// panel failed to describe a subscription it knows of. Validation marks
// every entry it refuses Invalid. An Invalid entry is a failure: the
// subscription, or part of it, is not backed up, so an --all run gives it
// a failed result and exits 1, and report shows a failed row.
//
// ID is the subscription's id and GUIDs the domain GUIDs the adapter knows
// for a skipped subscription or a dropped domain. A domain an entry names
// is live but its archiving state is unknown, so it is never held,
// emptied or purged because of this inventory (see NamedBySkip and
// LiveDomain); an invalid entry that names no GUID blocks every hold (see
// HoldsBlocked).
//
// JobsOnly marks an entry about what only the subscription's jobs back
// up, such as Website files a job ticks while the 0.3.0 scope does not:
// the 0.3.0 runs and report leave it out (jobOnlySkipsDropped), a job's
// run reports it.
type Skip struct {
	Name     string   `json:"name"`
	Reason   string   `json:"reason"`
	Invalid  bool     `json:"invalid,omitempty"`
	ID       string   `json:"id,omitempty"`
	GUIDs    GUIDList `json:"guids,omitempty"`
	JobsOnly bool     `json:"jobs_only,omitempty"`
	// identity is set by validation on the entry of a subscription it
	// refused (see refused), and on an adapter's entry whose id or guids
	// could not be read; any other adapter's entry is known by its GUIDs.
	identity identity
}

type identity int8

const (
	identityByGUIDs identity = iota // known when GUIDs is not empty
	identityNone                    // known: the entry names no archived domain
	identityPartial                 // unknown: its id or some of its GUIDs could not be read
)

// What an adapter's entry says when its id or guids cannot be read.
const (
	skipIDUnread    = "its id is not a subscription id, so the subscription it names is unknown"
	skipGUIDsUnread = "its guids are not a list of domain GUIDs, so the domains it names are unknown"
)

// UnmarshalJSON accepts a bare string (the name), an object with name,
// reason, invalid and jobs_only (only a JSON true counts), id and guids, or anything
// else (kept as its JSON text); it never fails. An id or guids that is
// present but malformed is never dropped silently: the entry becomes a
// failure (Invalid) that names no domain, so it blocks every hold.
func (s *Skip) UnmarshalJSON(b []byte) error {
	var name string
	if json.Unmarshal(b, &name) == nil {
		*s = Skip{Name: name}
		return nil
	}
	var o struct {
		Name     any             `json:"name"`
		Reason   any             `json:"reason"`
		Invalid  any             `json:"invalid"`
		JobsOnly any             `json:"jobs_only"`
		ID       any             `json:"id"`
		GUIDs    json.RawMessage `json:"guids"`
	}
	if json.Unmarshal(b, &o) == nil {
		*s = Skip{Name: text(o.Name), Reason: text(o.Reason), Invalid: o.Invalid == true, JobsOnly: o.JobsOnly == true}
		var unread []string
		if o.ID != nil {
			if id, ok := o.ID.(string); ok && idRE.MatchString(id) {
				s.ID = id
			} else {
				unread = append(unread, skipIDUnread)
			}
		}
		if isSet(o.GUIDs) {
			var g []string
			if json.Unmarshal(o.GUIDs, &g) != nil || !validGUIDs(g) {
				unread = append(unread, skipGUIDsUnread)
			} else {
				s.GUIDs = NewGUIDList(g)
			}
		}
		if len(unread) > 0 {
			s.Reason = strings.Join(append([]string{s.Reason}, unread...), "; ")
			s.Invalid, s.GUIDs, s.identity = true, "", identityPartial
		}
		return nil
	}
	*s = Skip{Name: string(b)}
	return nil
}

// identityKnown reports whether the entry says which domains it is about.
func (s Skip) identityKnown() bool {
	switch s.identity {
	case identityNone:
		return true
	case identityPartial:
		return false
	}
	return s.GUIDs != ""
}

// GUIDList is a list of domain GUIDs. It is held as one string, the GUIDs
// joined by commas (which a GUID never contains), so that a Skip stays
// comparable with ==; it prints as a JSON list.
type GUIDList string

// NewGUIDList returns the list of guids without repeats, in their order.
func NewGUIDList(guids []string) GUIDList { return GUIDList(strings.Join(dedupe(guids), ",")) }

// List returns the GUIDs.
func (l GUIDList) List() []string {
	if l == "" {
		return nil
	}
	return strings.Split(string(l), ",")
}

// Has reports whether guid is in the list.
func (l GUIDList) Has(guid string) bool {
	for _, g := range l.List() {
		if g == guid {
			return true
		}
	}
	return false
}

func (l GUIDList) MarshalJSON() ([]byte, error) { return json.Marshal(orEmpty(l.List())) }

func validGUIDs(g []string) bool {
	for _, x := range g {
		if !ValidGUID(x) {
			return false
		}
	}
	return true
}

func text(v any) string {
	switch v := v.(type) {
	case nil:
		return ""
	case string:
		return v
	}
	b, _ := json.Marshal(v)
	return string(b)
}

type Inventory struct {
	Version       int            `json:"version"`
	Subscriptions []Subscription `json:"subscriptions"`
	Server        *Server        `json:"server"`
	Renamed       []Rename       `json:"renamed"`
	Skipped       []Skip         `json:"skipped"`
	// DomainsOff is every live domain of the panel that is in no archive
	// object. nil means the adapter did not give the list, and then
	// nothing outside the archives is known (see LiveDomain).
	DomainsOff []DomainOff `json:"domains_off"`
	// DomainsOffInvalid, when not empty, is why DomainsOff cannot be used:
	// an entry whose GUID breaks the rule cannot say which domain it
	// means, so the list answers nothing. Only purge reads the list, so
	// nothing else fails.
	DomainsOffInvalid string `json:"-"`
}

// Find returns the subscription called name.
func (inv Inventory) Find(name string) (Subscription, bool) {
	for _, s := range inv.Subscriptions {
		if s.Name == name {
			return s, true
		}
	}
	return Subscription{}, false
}

// CoveredBy returns, in inventory order, the subscriptions whose jobs
// name the job id: those the adapter resolved its Covers and Except to.
func (inv Inventory) CoveredBy(id string) []Subscription {
	var out []Subscription
	for _, s := range inv.Subscriptions {
		if _, ok := s.Job(id); ok {
			out = append(out, s)
		}
	}
	return out
}

// JobOnly is whether s is listed only for its jobs: it has no 0.3.0
// feature and no archive, and a job covers it or it holds the copies of
// a job it left (LeftJobs: listed for reads only). 0.3.0 never listed
// such a subscription (it was outside the scope), so the 0.3.0 runs
// leave it out (Without030JobOnly).
func (s Subscription) JobOnly() bool {
	return len(s.Features) == 0 && s.Archive == nil && (len(s.Jobs) > 0 || len(s.LeftJobs) > 0)
}

// Without030JobOnly returns the inventory the 0.3.0 runs (backup, forget
// and check, with --all or --subscription) and the 0.3.0 report work on:
// inv without the subscriptions listed only for their jobs, and without
// the skipped lines about them (jobOnlySkipsDropped). A subscription that
// left the 0.3.0 scope may still have a key and a repository at its 0.3.0
// destination; 0.3.0 kept those copies untouched, and a job that covers
// it must not make the 0.3.0 retention thin them.
func (inv Inventory) Without030JobOnly() Inventory {
	out := inv
	out.Subscriptions = nil
	for _, s := range inv.Subscriptions {
		if !s.JobOnly() {
			out.Subscriptions = append(out.Subscriptions, s)
		}
	}
	out.Skipped = inv.jobOnlySkipsDropped()
	return out
}

// jobOnlySkipsDropped returns inv.Skipped without the lines that are the
// jobs' to report: those whose name is a subscription listed only for its
// jobs or only for reads (a job's Website files that cannot be backed up,
// a database a job cannot dump), and those marked JobsOnly about a listed
// subscription that carries jobs (a subscription 0.3.0 covers for
// databases only, whose website files a job ticks). 0.3.0 never listed either. A line
// with an empty name, about a subscription that is not listed, or marked
// JobsOnly about one without jobs, stays as in 0.3.0.
func (inv Inventory) jobOnlySkipsDropped() []Skip {
	jobOnly, withJobs := map[string]bool{}, map[string]bool{}
	for _, s := range inv.Subscriptions {
		if s.JobOnly() {
			jobOnly[s.Name] = true
		}
		if len(s.Jobs) > 0 {
			withJobs[s.Name] = true
		}
	}
	if len(jobOnly) == 0 && len(withJobs) == 0 {
		return inv.Skipped
	}
	var out []Skip
	for _, s := range inv.Skipped {
		if s.Name == "" || !(jobOnly[s.Name] || s.JobsOnly && withJobs[s.Name]) {
			out = append(out, s)
		}
	}
	return out
}

// ByMailDomain returns the subscription that owns mail domain d.
func (inv Inventory) ByMailDomain(d string) (Subscription, bool) {
	for _, s := range inv.Subscriptions {
		for _, m := range s.MailDomains {
			if m == d {
				return s, true
			}
		}
	}
	return Subscription{}, false
}

// DefaultFileExcludes apply when a subscription lists none.
// restored-* are the folders file and database restores create in home:
// copies of earlier backups, which the customer copies back from.
var DefaultFileExcludes = []string{"logs/**", "statistics/logs/**", "tmp/**", ".cagefs/**", "restored-*"}

// Units a subscription may back up, and the server's.
var (
	SubscriptionFeatures = []string{"mail", "files", "db"}
	ServerFeatures       = []string{"panel-config"}
)

// Limits on inventory_command; variables so tests can shorten them.
var (
	CommandTimeout       = 60 * time.Second
	MaxOutput      int64 = 16 << 20
	maxStderr            = 64 << 10
)

var (
	sysUserRE  = regexp.MustCompile(`^[a-z_][a-z0-9_.-]{0,31}$`) // Plesk allows john.smith
	panelIDRE  = regexp.MustCompile(`^[1-9][0-9]{0,9}$`)
	loginRE    = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$`)
	dbNameRE   = regexp.MustCompile(`^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$`) // never a leading - (mysqldump would read an option)
	dbTypeRE   = regexp.MustCompile(`^[a-z0-9]{1,16}$`)
	idRE       = regexp.MustCompile(`^[A-Za-z0-9_-]{1,64}$`)
	configExRE = regexp.MustCompile(`^[a-z0-9]{1,8}$`)
)

// Load returns the validated inventory: the config's static one, or the
// output of its inventory_command.
func Load(ctx context.Context, cfg *config.Config) (Inventory, error) {
	var (
		subs       []Subscription
		server     *Server
		skipped    []Skip
		domainsOff []DomainOff
		offErr     string
	)
	if len(cfg.InventoryCommand) > 0 {
		out, err := runCommand(ctx, cfg.InventoryCommand)
		if err != nil {
			return Inventory{}, err
		}
		var w struct {
			Version       int             `json:"version"`
			Subscriptions json.RawMessage `json:"subscriptions"`
			Server        json.RawMessage `json:"server"`
			Skipped       json.RawMessage `json:"skipped"`
			DomainsOff    json.RawMessage `json:"domains_off"`
		}
		if err := decodeStrict(out, &w); err != nil {
			return Inventory{}, fmt.Errorf("inventory_command output: %w", err)
		}
		if w.Version != config.Version {
			return Inventory{}, fmt.Errorf("inventory_command output: version must be %d, got %d", config.Version, w.Version)
		}
		if !isSet(w.Subscriptions) {
			return Inventory{}, errors.New("inventory_command output has no subscriptions list")
		}
		if err := decodeStrict(w.Subscriptions, &subs); err != nil {
			return Inventory{}, fmt.Errorf("inventory_command output: subscriptions: %w", err)
		}
		if isSet(w.Server) && cfg.HasServer() {
			return Inventory{}, errors.New("server is set both in the config and by inventory_command; keep one")
		}
		raw := cfg.Server
		if isSet(w.Server) {
			raw = w.Server
		}
		if server, err = decodeServer(raw); err != nil {
			return Inventory{}, err
		}
		skipped = decodeSkipped(w.Skipped)
		if isSet(w.DomainsOff) {
			// Only purge reads domains_off: a list of the wrong type
			// answers nothing (DomainsOffInvalid), and an unknown key in an
			// entry still fails the inventory.
			err := decodeStrict(w.DomainsOff, &domainsOff)
			var te *json.UnmarshalTypeError
			switch {
			case errors.As(err, &te):
				domainsOff = nil
				offErr = fmt.Sprintf("domains_off: has the wrong type (a JSON %s where a list is expected)", te.Value)
			case err != nil:
				return Inventory{}, fmt.Errorf("inventory_command output: domains_off: %w", err)
			}
			domainsOff = orEmpty(domainsOff)
		}
	} else {
		if err := decodeStrict(cfg.Subscriptions, &subs); err != nil {
			return Inventory{}, fmt.Errorf("subscriptions: %w", err)
		}
		var err error
		if server, err = decodeServer(cfg.Server); err != nil {
			return Inventory{}, err
		}
	}
	// A panel always has a stable id; it ties each repository to its owner
	// (see keys.CheckOwner), so the adapter must give it.
	inv, err := validate(cfg, subs, server, len(cfg.InventoryCommand) > 0)
	if err != nil {
		return inv, err
	}
	inv.Skipped = append(inv.Skipped, skipped...)
	inv.DomainsOff = domainsOff
	validateArchives(cfg, &inv, subs, offErr)
	return inv, nil
}

// decodeSkipped reads the informational skipped list; a list that is not
// an array is kept as one entry rather than failing the inventory.
func decodeSkipped(raw json.RawMessage) []Skip {
	if !isSet(raw) {
		return nil
	}
	var s []Skip
	if json.Unmarshal(raw, &s) != nil {
		return []Skip{{Name: string(raw), Reason: "skipped is not a JSON array"}}
	}
	return s
}

func isSet(raw json.RawMessage) bool {
	s := strings.TrimSpace(string(raw))
	return s != "" && s != "null"
}

func decodeServer(raw json.RawMessage) (*Server, error) {
	if !isSet(raw) {
		return nil, nil
	}
	// subscription_config_command is read on its own: only jobs use it,
	// so a value of the wrong JSON type must not fail the strict decode
	// of the server block (and with it the 0.3.0 run). The outer field
	// shadows the embedded one of the same JSON name.
	type plain Server
	var s Server
	w := struct {
		*plain
		SubscriptionConfigCommand json.RawMessage `json:"subscription_config_command"`
	}{plain: (*plain)(&s)}
	if err := decodeStrict(raw, &w); err != nil {
		return nil, fmt.Errorf("server: %w", err)
	}
	if isSet(w.SubscriptionConfigCommand) {
		// Pointers, because encoding/json loads a null element of a
		// []string as "" without an error.
		var argv []*string
		err := json.Unmarshal(w.SubscriptionConfigCommand, &argv)
		var te *json.UnmarshalTypeError
		switch {
		case errors.As(err, &te):
			// validate leaves a nil command with this reason as it is.
			s.SubscriptionConfigError = fmt.Sprintf("subscription_config_command has the wrong type (a JSON %s where a list of strings is expected)", te.Value)
		case err != nil:
			return nil, fmt.Errorf("server: subscription_config_command: %w", err)
		default:
			s.SubscriptionConfigCommand = make([]string, 0, len(argv))
			for _, a := range argv {
				if a == nil {
					s.SubscriptionConfigCommand = nil
					s.SubscriptionConfigError = "subscription_config_command has the wrong type (a JSON null where a list of strings is expected)"
					break
				}
				s.SubscriptionConfigCommand = append(s.SubscriptionConfigCommand, *a)
			}
		}
	}
	return &s, nil
}

// decodeStrict refuses unknown fields and trailing data.
func decodeStrict(b []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return err
	}
	// dec.More would miss a stray ] or } after the value.
	if _, err := dec.Token(); err != io.EOF {
		return errors.New("unexpected data after the JSON value")
	}
	return nil
}

// cappedWriter fails once more than max bytes are written, which makes
// exec close the pipe and the command's next write fail.
type cappedWriter struct {
	buf bytes.Buffer
	max int64
	hit bool
}

func (w *cappedWriter) Write(p []byte) (int, error) {
	if int64(w.buf.Len()+len(p)) > w.max {
		w.hit = true
		return 0, fmt.Errorf("output exceeds %d bytes", w.max)
	}
	return w.buf.Write(p)
}

// truncWriter keeps the first max bytes and silently drops the rest.
type truncWriter struct {
	buf bytes.Buffer
	max int
}

func (w *truncWriter) Write(p []byte) (int, error) {
	if room := w.max - w.buf.Len(); room > 0 {
		if len(p) > room {
			w.buf.Write(p[:room])
		} else {
			w.buf.Write(p)
		}
	}
	return len(p), nil
}

func runCommand(ctx context.Context, argv []string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, CommandTimeout)
	defer cancel()
	cmd := exec.CommandContext(ctx, argv[0], argv[1:]...)
	// The command runs in its own process group, so that a timeout or an
	// interrupted run also kills its children (plesk runs PHP).
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL) }
	cmd.WaitDelay = 5 * time.Second
	cmd.Env = []string{"PATH=" + os.Getenv("PATH")}
	stdout := &cappedWriter{max: MaxOutput}
	stderr := &truncWriter{max: maxStderr}
	cmd.Stdout, cmd.Stderr = stdout, stderr
	err := cmd.Run()
	msg := strings.TrimSpace(stderr.buf.String())
	switch {
	case stdout.hit:
		return nil, fmt.Errorf("inventory_command: output exceeds %d bytes", MaxOutput)
	case ctx.Err() == context.DeadlineExceeded:
		return nil, fmt.Errorf("inventory_command: timed out after %s: %s", CommandTimeout, msg)
	case ctx.Err() != nil:
		return nil, fmt.Errorf("inventory_command: interrupted (%v): %s", ctx.Err(), msg)
	case err != nil:
		var ee *exec.ExitError
		if errors.As(err, &ee) {
			return nil, fmt.Errorf("inventory_command: exit %d: %s", ee.ExitCode(), msg)
		}
		return nil, fmt.Errorf("inventory_command: %w", err)
	}
	return stdout.buf.Bytes(), nil
}

func subset(have, allowed []string) error {
	seen := map[string]bool{}
	for _, f := range have {
		ok := false
		for _, a := range allowed {
			ok = ok || f == a
		}
		if !ok {
			return fmt.Errorf("unknown feature %q (allowed: %s)", f, strings.Join(allowed, ", "))
		}
		if seen[f] {
			return fmt.Errorf("feature %q listed twice", f)
		}
		seen[f] = true
	}
	return nil
}

// checkPath validates a backed-up or restore path against the roots.
func checkPath(p string, roots []string) error {
	if !config.CleanAbs(p) {
		return fmt.Errorf("%q must be a clean absolute path without ..", p)
	}
	if !config.Under(p, roots) {
		return fmt.Errorf("%q is not under a files root (%s)", p, strings.Join(roots, ", "))
	}
	return nil
}

func validExclude(x string) bool {
	if x == "" || strings.HasPrefix(x, "/") {
		return false
	}
	for _, r := range x {
		if r < 0x20 || r == 0x7f {
			return false
		}
	}
	for _, part := range strings.Split(x, "/") {
		if part == ".." {
			return false
		}
	}
	return true
}

func validateSubscription(cfg *config.Config, s *Subscription, requireID bool) []error {
	var errs []error
	add := func(field string, err error) { errs = append(errs, fmt.Errorf("%s: %w", field, err)) }
	if s.ID == "" && requireID {
		add("id", errors.New("is required in inventory_command output"))
	}
	if s.ID != "" && !idRE.MatchString(s.ID) {
		add("id", fmt.Errorf("%q must be 1-64 letters, digits, _ or -", s.ID))
	}
	if s.RenamedFrom != "" {
		if !config.ValidDomain(s.RenamedFrom) {
			add("renamed_from", fmt.Errorf("%q is not a valid lower-case domain name", s.RenamedFrom))
		} else if s.RenamedFrom == s.Name {
			add("renamed_from", errors.New("is the subscription's own name"))
		}
	}
	// files backs up home, so it needs the system user and home. mail and
	// db need neither to back up (a dump is streamed into restic with the
	// administrator's credentials), so a subscription without web hosting
	// that still has databases is backed up for them; a mail restore runs
	// as the mailbox owner, and a db restore, which writes into home as
	// the system user, refuses when there is none.
	webspace := s.Has("files")
	why := " (required when features include files)"
	switch {
	case s.SysUser == "" && webspace:
		add("sys_user", errors.New("is empty"+why))
	case s.SysUser != "" && !sysUserRE.MatchString(s.SysUser):
		add("sys_user", fmt.Errorf("%q is not a valid system user name", s.SysUser))
	}
	if s.UID < 0 || (s.UID == 0 && webspace) {
		add("uid", fmt.Errorf("%d must be greater than 0%s", s.UID, why))
	}
	if s.GID < 0 || (s.GID == 0 && webspace) {
		add("gid", fmt.Errorf("%d must be greater than 0%s", s.GID, why))
	}
	if s.Home != "" || webspace {
		if err := checkPath(s.Home, cfg.Roots.Files); err != nil {
			add("home", err)
		} else if !isWebspaceOf(s.Home, s.Name, cfg.Roots.Files) {
			// Panels name the webspace directory after the subscription;
			// this also keeps Plesk's own trees (system, chroot, ...) out.
			add("home", fmt.Errorf("%q must be <files root>/%s", s.Home, s.Name))
		}
	}
	if len(s.Files) == 0 && s.Has("files") {
		add("files", errors.New("is empty (required when features include files)"))
	}
	if err := subset(s.Features, SubscriptionFeatures); err != nil {
		add("features", err)
	}
	for i, d := range s.MailDomains {
		if !config.ValidDomain(d) {
			add(fmt.Sprintf("mail_domains[%d]", i), fmt.Errorf("%q is not a valid lower-case domain name", d))
		}
	}
	for i, p := range s.Files {
		if err := checkPath(p, cfg.Roots.Files); err != nil {
			add(fmt.Sprintf("files[%d]", i), err)
		} else if s.Home == "" || !within(p, s.Home) {
			add(fmt.Sprintf("files[%d]", i), fmt.Errorf("%q must be the subscription's home or lie under it", p))
		}
	}
	for i, x := range s.FileExcludes {
		if !validExclude(x) {
			add(fmt.Sprintf("file_excludes[%d]", i), fmt.Errorf("%q must be a relative pattern without .. or control characters", x))
		}
	}
	dbs := map[string]bool{}
	for i, d := range s.Databases {
		if !dbTypeRE.MatchString(d.Type) {
			add(fmt.Sprintf("databases[%d].type", i), fmt.Errorf("%q is not a valid database type", d.Type))
		}
		if !dbNameRE.MatchString(d.Name) {
			add(fmt.Sprintf("databases[%d].name", i), fmt.Errorf("%q must be 1-64 of A-Z a-z 0-9 _ $ -, starting with a letter, digit or _", d.Name))
		} else if reservedDB(d.Name) {
			add(fmt.Sprintf("databases[%d].name", i), fmt.Errorf("%q is a server or panel database and never belongs to a subscription", d.Name))
		} else if dbs[d.Type+"/"+d.Name] {
			add(fmt.Sprintf("databases[%d].name", i), fmt.Errorf("%q is listed twice", d.Name))
		}
		dbs[d.Type+"/"+d.Name] = true
	}
	if s.Destination != "" {
		if _, ok := cfg.Destinations[s.Destination]; !ok {
			add("destination", fmt.Errorf("%q is not in destinations", s.Destination))
		}
	}
	if s.Retention != nil {
		if err := s.Retention.Validate(); err != nil {
			add("retention", err)
		}
	}
	jobs := map[string]bool{}
	for i, j := range s.Jobs {
		switch {
		case !config.ValidJobID(j.ID):
			add(fmt.Sprintf("jobs[%d].id", i), fmt.Errorf("%q must match ^j[a-z0-9-]{1,31}$", j.ID))
		case jobs[j.ID]:
			add(fmt.Sprintf("jobs[%d].id", i), fmt.Errorf("%q is listed twice", j.ID))
		}
		jobs[j.ID] = true
		if j.Retention != nil {
			if err := j.Retention.Validate(); err != nil {
				add(fmt.Sprintf("jobs[%d].retention", i), err)
			}
		}
	}
	left := map[string]bool{}
	for i, id := range s.LeftJobs {
		switch {
		case !config.ValidJobID(id):
			add(fmt.Sprintf("left_jobs[%d]", i), fmt.Errorf("%q must match ^j[a-z0-9-]{1,31}$", id))
		case left[id]:
			add(fmt.Sprintf("left_jobs[%d]", i), fmt.Errorf("%q is listed twice", id))
		case jobs[id]:
			add(fmt.Sprintf("left_jobs[%d]", i), fmt.Errorf("%q is also in jobs", id))
		}
		left[id] = true
	}
	return errs
}

func validateServer(s *Server) []error {
	var errs []error
	add := func(field string, err error) { errs = append(errs, fmt.Errorf("server: %s: %w", field, err)) }
	if err := subset(s.Features, ServerFeatures); err != nil {
		add("features", err)
	}
	if len(s.ConfigCommand) == 0 {
		add("config_command", errors.New("is required"))
	} else {
		if !config.CleanAbs(s.ConfigCommand[0]) {
			add("config_command[0]", fmt.Errorf("%q must be a clean absolute path", s.ConfigCommand[0]))
		}
		n := 0
		for _, a := range s.ConfigCommand {
			n += strings.Count(a, "{output}")
		}
		if n != 1 {
			add("config_command", fmt.Errorf("must contain {output} exactly once, found %d", n))
		}
	}
	if !configExRE.MatchString(s.ConfigExt) {
		add("config_ext", fmt.Errorf("%q must be 1-8 lower-case letters or digits", s.ConfigExt))
	}
	return errs
}

// checkSubscriptionConfigCommand returns why argv is not a usable
// subscription_config_command, or "" when it is. A nil argv (the key is
// absent) is allowed; an explicit empty list is not. The arguments that
// are exactly {subscription} and exactly {output} each appear once, and
// neither placeholder appears inside a longer argument.
func checkSubscriptionConfigCommand(argv []string) string {
	if argv == nil {
		return ""
	}
	if len(argv) == 0 {
		return "subscription_config_command must not be empty"
	}
	if !config.CleanAbs(argv[0]) {
		return fmt.Sprintf("subscription_config_command[0] %q must be a clean absolute path", argv[0])
	}
	for _, p := range []string{"{subscription}", "{output}"} {
		whole := 0
		for _, a := range argv {
			if a == p {
				whole++
			}
		}
		if whole != 1 {
			return fmt.Sprintf("subscription_config_command must have an argument that is exactly %s exactly once, found %d", p, whole)
		}
		for i, a := range argv {
			if a != p && strings.Contains(a, p) {
				return fmt.Sprintf("subscription_config_command[%d] %q has %s inside a longer argument", i, a, p)
			}
		}
	}
	return ""
}

// reservedDatabases are MySQL's and Plesk's own databases. The dump runs
// with the administrator's credentials, so a subscription listing one of
// them would get a copy of every customer's data.
var reservedDatabases = map[string]bool{
	"mysql": true, "information_schema": true, "performance_schema": true, "sys": true,
	"psa": true, "apsc": true, "horde": true, "roundcubemail": true, "atmail": true, "sitebuilder5": true,
}

// reservedDB reports whether name is a reserved database (compared
// case-insensitively, as MySQL does on case-insensitive file systems).
func reservedDB(name string) bool {
	n := strings.ToLower(name)
	return reservedDatabases[n] || strings.HasPrefix(n, "phpmyadmin")
}

// within reports whether p is dir or lies under it.
func within(p, dir string) bool { return p == dir || strings.HasPrefix(p, dir+"/") }

func isWebspaceOf(home, name string, roots []string) bool {
	for _, r := range roots {
		if home == r+"/"+name {
			return true
		}
	}
	return false
}

func orEmpty[T any](v []T) []T {
	if v == nil {
		return []T{}
	}
	return v
}

// validate checks every subscription and the server. A subscription's own
// errors, and a conflict between two subscriptions (a shared name, id,
// mail domain or database, nested homes, the same renamed_from), skip the
// subscriptions involved: each becomes a Skip with Invalid set and the
// reasons, and the rest of the inventory still loads, so one bad entry
// never stops every other subscription's backups and restores. Only
// errors that belong to no subscription (the server's) are fatal.
func validate(cfg *config.Config, subs []Subscription, server *Server, requireID bool) (Inventory, error) {
	inv := Inventory{Version: config.Version, Subscriptions: []Subscription{}, Server: server, Renamed: []Rename{}, Skipped: []Skip{}}
	errs := make([][]error, len(subs))
	add := func(i int, err error) { errs[i] = append(errs[i], err) }
	// conflict records err for every entry in idx when there are two or more.
	conflict := func(idx []int, err func(i int) error) {
		if len(idx) < 2 {
			return
		}
		for _, i := range idx {
			add(i, err(i))
		}
	}
	others := func(subs []Subscription, idx []int, self int) string {
		var n []string
		for _, i := range idx {
			if i != self {
				n = append(n, subs[i].Name)
			}
		}
		return strings.Join(n, ", ")
	}
	byName := map[string][]int{}
	for i := range subs {
		s := &subs[i]
		switch {
		case s.Name == config.ServerName:
			add(i, fmt.Errorf("name %s is reserved for the panel configuration", config.ServerName))
			continue
		case !config.ValidDomain(s.Name):
			add(i, fmt.Errorf("name %q is not a valid lower-case domain name", s.Name))
			continue
		}
		byName[s.Name] = append(byName[s.Name], i)
		errs[i] = append(errs[i], validateSubscription(cfg, s, requireID)...)
	}
	// Cross-subscription checks, over the entries with a valid name and
	// only the values that are valid on their own: no subscription may
	// cover another's webspace, mail or databases.
	ids, mailOwner, dbOwner, renamedFrom := map[string][]int{}, map[string][]int{}, map[string][]int{}, map[string][]int{}
	var homes []int
	for _, name := range sortedKeys(byName) {
		idx := byName[name]
		conflict(idx, func(int) error { return errors.New("listed twice") })
	}
	for i := range subs {
		s := subs[i]
		if len(byName[s.Name]) == 0 {
			continue // an invalid or reserved name
		}
		if s.ID != "" && idRE.MatchString(s.ID) {
			ids[s.ID] = append(ids[s.ID], i)
		}
		for _, d := range dedupe(s.MailDomains) {
			if config.ValidDomain(d) {
				mailOwner[d] = append(mailOwner[d], i)
				if d != s.Name && len(byName[d]) > 0 {
					add(i, fmt.Errorf("mail domain %s is another subscription's name", d))
					for _, o := range byName[d] {
						add(o, fmt.Errorf("its name is a mail domain of %s", s.Name))
					}
				}
			}
		}
		seen := map[string]bool{}
		for _, d := range s.Databases {
			k := d.Type + "/" + d.Name
			if dbTypeRE.MatchString(d.Type) && dbNameRE.MatchString(d.Name) && !seen[k] {
				seen[k] = true
				dbOwner[k] = append(dbOwner[k], i)
			}
		}
		if checkPath(s.Home, cfg.Roots.Files) == nil && isWebspaceOf(s.Home, s.Name, cfg.Roots.Files) {
			homes = append(homes, i)
		}
		if s.RenamedFrom != "" && config.ValidDomain(s.RenamedFrom) && s.RenamedFrom != s.Name {
			renamedFrom[s.RenamedFrom] = append(renamedFrom[s.RenamedFrom], i)
			if len(byName[s.RenamedFrom]) > 0 {
				add(i, fmt.Errorf("renamed_from %s is still a subscription in this inventory", s.RenamedFrom))
			}
		}
	}
	for _, id := range sortedKeys(ids) {
		idx := ids[id]
		conflict(idx, func(i int) error { return fmt.Errorf("id %q is also used by %s", id, others(subs, idx, i)) })
	}
	for _, d := range sortedKeys(mailOwner) {
		idx := mailOwner[d]
		conflict(idx, func(i int) error { return fmt.Errorf("mail domain %s is also listed by %s", d, others(subs, idx, i)) })
	}
	for _, k := range sortedKeys(dbOwner) {
		idx := dbOwner[k]
		typ, name, _ := strings.Cut(k, "/")
		conflict(idx, func(i int) error {
			return fmt.Errorf("database %s (%s) is also listed by %s", name, typ, others(subs, idx, i))
		})
	}
	for _, from := range sortedKeys(renamedFrom) {
		idx := renamedFrom[from]
		conflict(idx, func(i int) error {
			return fmt.Errorf("renamed_from %s is also given by %s", from, others(subs, idx, i))
		})
	}
	for a, i := range homes {
		for _, j := range homes[a+1:] {
			if within(subs[i].Home, subs[j].Home) || within(subs[j].Home, subs[i].Home) {
				add(i, fmt.Errorf("home %s and the home %s of %s are equal or nested", subs[i].Home, subs[j].Home, subs[j].Name))
				add(j, fmt.Errorf("home %s and the home %s of %s are equal or nested", subs[j].Home, subs[i].Home, subs[i].Name))
			}
		}
	}
	for i := range subs {
		s := subs[i]
		if len(errs[i]) > 0 {
			reasons := make([]string, len(errs[i]))
			for k, err := range errs[i] {
				reasons[k] = err.Error()
			}
			inv.Skipped = append(inv.Skipped, refused(s, "invalid inventory entry: "+strings.Join(reasons, "; ")))
			continue
		}
		s.Features = orEmpty(s.Features)
		s.MailDomains = orEmpty(s.MailDomains)
		s.Files = orEmpty(s.Files)
		s.Databases = orEmpty(s.Databases)
		if len(s.FileExcludes) == 0 {
			s.FileExcludes = append([]string{}, DefaultFileExcludes...)
		}
		inv.Subscriptions = append(inv.Subscriptions, s)
		if s.RenamedFrom != "" {
			inv.Renamed = append(inv.Renamed, Rename{
				Subscription: s.Name, RenamedFrom: s.RenamedFrom,
				Note: fmt.Sprintf("renamed from %s: backups now go to a new repository for %s; the repository for %s is kept as it is and is no longer backed up, pruned or checked", s.RenamedFrom, s.Name, s.RenamedFrom),
			})
		}
	}
	var fatal []error
	if server != nil {
		server.Features = orEmpty(server.Features)
		if server.EncryptWithRepoKey == nil {
			on := true
			server.EncryptWithRepoKey = &on
		}
		fatal = append(fatal, validateServer(server)...)
		// Only a job's configuration part uses this command, so an
		// invalid one must not stop the 0.3.0 run: clear it and keep
		// the reason for that part's failed result.
		if reason := checkSubscriptionConfigCommand(server.SubscriptionConfigCommand); reason != "" {
			server.SubscriptionConfigCommand = nil
			server.SubscriptionConfigError = reason
		}
	}
	if err := errors.Join(fatal...); err != nil {
		return Inventory{}, fmt.Errorf("inventory: %w", err)
	}
	return inv, nil
}

// Invalid returns the entries that are failures: those validation left
// out (see validate) and those the adapter marked invalid.
func (inv Inventory) Invalid() []Skip {
	var out []Skip
	for _, s := range inv.Skipped {
		if s.Invalid {
			out = append(out, s)
		}
	}
	return out
}

func sortedKeys(m map[string][]int) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}

func dedupe(v []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, s := range v {
		if !seen[s] {
			seen[s] = true
			out = append(out, s)
		}
	}
	return out
}

// ValidDatabaseName reports whether name passes the inventory's database
// name rule and is not a server or panel database.
func ValidDatabaseName(name string) bool { return dbNameRE.MatchString(name) && !reservedDB(name) }

// ValidGUID reports whether g is a panel GUID as the inventory gives it
// (lower case): the config's rule (config.ValidGUID), which a job's
// covers and except follow too.
func ValidGUID(g string) bool { return config.ValidGUID(g) }

// ValidPanelID reports whether id is a panel object id (an account or a
// domain): 1-10 digits without a leading 0.
func ValidPanelID(id string) bool { return panelIDRE.MatchString(id) }

// ValidLogin reports whether login is a panel account login.
func ValidLogin(login string) bool { return loginRE.MatchString(login) }

func in[T comparable](v T, allowed []T) bool {
	for _, a := range allowed {
		if v == a {
			return true
		}
	}
	return false
}

// sources checks a list of on, off or freeze sources: each allowed, none
// twice.
func sources(have, allowed []string) error {
	seen := map[string]bool{}
	for _, f := range have {
		if !in(f, allowed) {
			return fmt.Errorf("unknown source %q (allowed: %s)", f, strings.Join(allowed, ", "))
		}
		if seen[f] {
			return fmt.Errorf("source %q listed twice", f)
		}
		seen[f] = true
	}
	return nil
}

// refused is the invalid entry of a subscription validation left out. It
// keeps the subscription's id and the GUIDs its archive object named, so
// none of those domains is held, emptied or purged while the entry is
// invalid. Without an archive object it names no archived domain; when
// some of the archive's GUIDs cannot be read, the domains it is about are
// unknown and every hold waits (HoldsBlocked).
func refused(s Subscription, reason string) Skip {
	k := Skip{Name: s.Name, Reason: reason, Invalid: true, identity: identityNone}
	if idRE.MatchString(s.ID) {
		k.ID = s.ID
	}
	if s.Archive == nil {
		return k
	}
	var guids []string
	for _, d := range s.Archive.Domains {
		if ValidGUID(d.GUID) {
			guids = append(guids, d.GUID)
		} else {
			k.identity = identityPartial
		}
	}
	k.GUIDs = NewGUIDList(guids)
	if k.identity == identityNone && k.GUIDs != "" {
		k.identity = identityByGUIDs
	}
	return k
}

// archiveErrors checks the archive object of s and the fields it depends
// on (4.2 of the contract).
func archiveErrors(cfg *config.Config, s *Subscription) []string {
	a := s.Archive
	var errs []string
	add := func(format string, args ...any) { errs = append(errs, fmt.Sprintf(format, args...)) }
	if s.ID == "" {
		add("id: is required for archiving (the archive records the subscription's id)")
	}
	statusOK := s.PanelStatus == PanelActive || s.PanelStatus == PanelSuspended
	if !statusOK {
		add("panel_status: %q must be active or suspended", s.PanelStatus)
	}
	if o := s.Owner; o == nil {
		add("owner: is required")
	} else {
		errs = append(errs, o.problems.list("owner", []string{"id", "login", "type"})...)
		if !o.problems.has("id") && !ValidPanelID(o.ID) {
			add("owner.id: %q must be a panel id (1-10 digits, no leading 0)", o.ID)
		}
		if !o.problems.has("login") && !ValidLogin(o.Login) {
			add("owner.login: %q must be 1-100 of A-Z a-z 0-9 . _ @ + -, starting with a letter or digit", o.Login)
		}
		if !o.problems.has("type") && !in(o.Type, OwnerTypes) {
			add("owner.type: %q must be admin, reseller or customer", o.Type)
		}
	}
	if why, ok := a.problems[""]; ok {
		// Not an object: none of its rules can be checked.
		return append(errs, "archive: "+why)
	}
	for _, k := range archiveKeys {
		if why, ok := a.problems[k]; ok {
			add("%s: %s", k, why)
		}
	}
	if !a.problems.has("mode") && !in(a.Mode, ArchiveModes) {
		add("mode: %q must be copy or copy-delete", a.Mode)
	}
	if !a.problems.has("age_days") && (a.AgeDays < MinArchiveAgeDays || a.AgeDays > MaxArchiveAgeDays) {
		add("age_days: %d must be %d-%d", a.AgeDays, MinArchiveAgeDays, MaxArchiveAgeDays)
	}
	if !a.problems.has("interval_hours") && !in(a.IntervalHours, ArchiveIntervals) {
		add("interval_hours: %d must be 6, 12 or 24", a.IntervalHours)
	}
	switch {
	case a.problems.has("destination"):
	case strings.HasPrefix(a.Destination, clientDestinations):
		add("destination: %q: a client's own destination is not available in this version", a.Destination)
	case a.Destination != "":
		if _, ok := cfg.Destinations[a.Destination]; !ok {
			add("destination: %q is not in destinations", a.Destination)
		}
	}
	if n := len(a.Domains); !a.problems.has("domains") && (n < 1 || n > MaxArchiveDomains) {
		add("domains: must list 1-%d domains, got %d", MaxArchiveDomains, n)
	}
	mail := map[string]bool{}
	for _, m := range s.MailDomains {
		mail[m] = true
	}
	guids, ids, names := map[string]int{}, map[string]int{}, map[string]int{}
	for i, d := range a.Domains {
		f := fmt.Sprintf("domains[%d]", i)
		bad := d.problems.has
		errs = append(errs, d.problems.list(f, archiveDomainKeys)...)
		if _, notObject := d.problems[""]; notObject {
			continue
		}
		if !bad("id") && !ValidPanelID(d.ID) {
			add("%s.id: %q must be a panel id (1-10 digits, no leading 0)", f, d.ID)
		}
		if !bad("guid") && !ValidGUID(d.GUID) {
			add("%s.guid: %q must be a panel GUID (lower-case hex digits and -, 8-64 characters)", f, d.GUID)
		}
		if !bad("name") && !mail[d.Name] {
			add("%s.name: %s is not one of this subscription's mail_domains", f, d.Name)
		}
		if !bad("state") && !in(d.State, ArchiveStates) {
			add("%s.state: %q must be active or frozen", f, d.State)
		}
		switch {
		case bad("enabled_by"):
		case len(d.EnabledBy) == 0:
			add("%s.enabled_by: is empty (archiving is on only when a source switched it on)", f)
		default:
			if err := sources(d.EnabledBy, EnabledSources); err != nil {
				add("%s.enabled_by: %v", f, err)
			}
		}
		if !bad("frozen_by") {
			if err := sources(d.FrozenBy, FrozenSources); err != nil {
				add("%s.frozen_by: %v", f, err)
			}
			switch {
			case bad("state"):
			case d.State == "frozen" && len(d.FrozenBy) == 0:
				add("%s.frozen_by: is empty but the state is frozen (a freeze needs its reason)", f)
			case d.State == "active" && len(d.FrozenBy) > 0:
				add("%s.frozen_by: is not empty but the state is active", f)
			}
			if statusOK {
				byPanel := in("panel", d.FrozenBy)
				if byPanel && s.PanelStatus != PanelSuspended {
					add("%s.frozen_by: contains panel but panel_status is %s", f, s.PanelStatus)
				}
				if !byPanel && s.PanelStatus == PanelSuspended {
					add("%s.frozen_by: lacks panel but panel_status is suspended", f)
				}
			}
		}
		guids[d.GUID]++
		ids[d.ID]++
		names[d.Name]++
	}
	for _, g := range sortedCounts(guids) {
		add("domain GUID %s is listed twice", g)
	}
	for _, id := range sortedCounts(ids) {
		add("domain id %q is listed twice", id)
	}
	for _, n := range sortedCounts(names) {
		add("domain %s is listed twice", n)
	}
	return errs
}

// sortedCounts returns the keys of m counted more than once.
func sortedCounts(m map[string]int) []string {
	var out []string
	for k, n := range m {
		if n > 1 {
			out = append(out, k)
		}
	}
	sort.Strings(out)
	return out
}

// validateArchives checks every listed subscription's archive object, and
// the GUIDs and domain ids across the whole inventory, and domains_off.
// A failure marks only the archive (ArchiveInvalid), never the backup
// part. subs are all subscriptions the adapter gave, the refused ones
// too: a GUID one of them also lists is a duplicate all the same. offErr
// is why domains_off as a whole could not be read, if it could not.
func validateArchives(cfg *config.Config, inv *Inventory, subs []Subscription, offErr string) {
	guidBy, idBy := map[string][]string{}, map[string][]string{}
	for _, s := range subs {
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			guidBy[d.GUID] = append(guidBy[d.GUID], s.Name)
			idBy[d.ID] = append(idBy[d.ID], s.Name)
		}
	}
	off := map[string]bool{}
	var offErrs []string
	if offErr != "" {
		offErrs = append(offErrs, offErr)
	}
	for i, d := range inv.DomainsOff {
		if p := d.problems.list(fmt.Sprintf("domains_off[%d]", i), []string{"guid", "name", "off_by"}); len(p) > 0 {
			offErrs = append(offErrs, p...)
			if d.problems.has("guid") {
				continue
			}
		}
		if !ValidGUID(d.GUID) {
			offErrs = append(offErrs, fmt.Sprintf("domains_off[%d].guid: %q must be a panel GUID", i, d.GUID))
			continue
		}
		off[d.GUID] = true
	}
	if len(offErrs) > 0 {
		inv.DomainsOffInvalid = "domains_off cannot be used: " + strings.Join(offErrs, "; ")
	}
	others := func(names []string, self string) string {
		var o []string
		for _, n := range dedupe(names) {
			if n != self {
				o = append(o, n)
			}
		}
		return strings.Join(o, ", ")
	}
	for i := range inv.Subscriptions {
		s := &inv.Subscriptions[i]
		s.ArchiveInvalid = ""
		if s.Archive == nil {
			continue
		}
		errs := archiveErrors(cfg, s)
		seenG, seenI := map[string]bool{}, map[string]bool{}
		for _, d := range s.Archive.Domains {
			if o := others(guidBy[d.GUID], s.Name); o != "" && !seenG[d.GUID] {
				errs = append(errs, fmt.Sprintf("domain GUID %s is also listed by %s", d.GUID, o))
			}
			if o := others(idBy[d.ID], s.Name); o != "" && !seenI[d.ID] {
				errs = append(errs, fmt.Sprintf("domain id %q is also listed by %s", d.ID, o))
			}
			if off[d.GUID] && !seenG[d.GUID] {
				errs = append(errs, fmt.Sprintf("domain GUID %s is also in domains_off", d.GUID))
			}
			seenG[d.GUID], seenI[d.ID] = true, true
		}
		if len(errs) > 0 {
			s.ArchiveInvalid = "archive settings invalid: " + strings.Join(errs, "; ")
		}
	}
}

// ArchivedDomain returns the subscription whose archive object lists guid
// and that domain, when the object passed validation: the domain's
// archiving is on, and its state (active or frozen) is the one given.
func (inv Inventory) ArchivedDomain(guid string) (Subscription, ArchiveDomain, bool) {
	for _, s := range inv.Subscriptions {
		if s.Archive == nil || s.ArchiveInvalid != "" {
			continue
		}
		for _, d := range s.Archive.Domains {
			if d.GUID == guid {
				return s, d, true
			}
		}
	}
	return Subscription{}, ArchiveDomain{}, false
}

// NamedBySkip returns the first skipped entry whose guids hold guid: the
// domain is live, but this inventory does not say whether its archiving
// is on, so nothing may be concluded about it. A domain that a valid
// archive object lists is known from that object even when an entry also
// names it (an adapter can mark part of a listed subscription, such as
// its website files), so callers ask ArchivedDomain first, as LiveDomain
// does.
func (inv Inventory) NamedBySkip(guid string) (Skip, bool) {
	for _, s := range inv.Skipped {
		if s.GUIDs.Has(guid) {
			return s, true
		}
	}
	return Skip{}, false
}

// HoldsBlocked returns the invalid entries that do not say which domains
// they are about (no GUIDs, or an id or GUIDs that could not be read).
// An entry that never carried GUIDs for part of a subscription the
// inventory still lists (by name or id), such as its website files, is
// not one: that subscription's archive object gives its domains. An entry
// whose id or GUIDs could not be read is one even when it matches a
// listed subscription, because an adapter's line for a dropped domain of
// that subscription carries its id. While there is one, the panel was not
// read in full, so no archive may be declared missing from this
// inventory: every "absent, so held" conclusion waits.
//
// A listed subscription whose archive object failed validation without
// giving a readable, valid GUID for every domain (ArchiveDomainsUnknown)
// is one too, returned as an invalid entry of its name, id and
// ArchiveInvalid: its domains are in no valid archive object and no entry
// names them, so nothing else would keep them from reading as absent.
func (inv Inventory) HoldsBlocked() []Skip {
	var out []Skip
	for _, s := range inv.Skipped {
		if !s.Invalid || s.identityKnown() || (s.identity != identityPartial && inv.lists(s)) {
			continue
		}
		out = append(out, s)
	}
	for _, s := range inv.Subscriptions {
		if !s.ArchiveDomainsUnknown() {
			continue
		}
		k := Skip{Name: s.Name, Reason: s.ArchiveInvalid + "; " + archiveDomainsUnread, Invalid: true, identity: identityPartial}
		if idRE.MatchString(s.ID) {
			k.ID = s.ID
		}
		out = append(out, k)
	}
	return out
}

// archiveDomainsUnread is what HoldsBlocked adds to the reason of an
// archive object whose domains cannot be read.
const archiveDomainsUnread = "the domains it names cannot be read"

// ArchiveDomainsUnknown reports whether the subscription's archive object
// failed validation without saying which domains it is about: it is not
// an object, its domains are missing, null, not a list or empty, or a
// domain is not an object or has a guid that cannot be read or breaks the
// GUID rule. A valid object, or an invalid one whose every domain has a
// valid GUID, names its domains.
func (s Subscription) ArchiveDomainsUnknown() bool {
	a := s.Archive
	if a == nil || s.ArchiveInvalid == "" {
		return false
	}
	if a.problems.has("domains") || len(a.Domains) == 0 {
		return true
	}
	for _, d := range a.Domains {
		if d.problems.has("guid") || !ValidGUID(d.GUID) {
			return true
		}
	}
	return false
}

// lists reports whether the entry is about a subscription the inventory
// lists: the same name, or the same id.
func (inv Inventory) lists(k Skip) bool {
	for _, s := range inv.Subscriptions {
		if s.Name == k.Name || (k.ID != "" && s.ID == k.ID) {
			return true
		}
	}
	return false
}

// LiveDomain answers, for purge, what this inventory says about the
// domain with GUID guid. listed: an archive object lists it. offBy: the
// sources that switched its archiving off, when domains_off lists it (an
// empty, non-nil list when none did). known is false when the inventory
// cannot tell the domain's state: the archive object that lists it is
// invalid; a skipped entry names it; domains_off is absent or cannot be
// used; domains_off lists it twice or with an off_by that breaks the
// rule; or, for a domain no archive object lists, an invalid entry or an
// archive object whose domains cannot be read blocks every hold (see
// HoldsBlocked), since the part of the panel that could not be read may
// hold it. A purge needs known, not listed, and either no
// offBy (not a live domain) or a non-empty one.
func (inv Inventory) LiveDomain(guid string) (listed bool, offBy []string, known bool) {
	for _, s := range inv.Subscriptions {
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			if d.GUID == guid {
				_, _, ok := inv.ArchivedDomain(guid)
				return true, nil, ok
			}
		}
	}
	if _, ok := inv.NamedBySkip(guid); ok {
		return false, nil, false
	}
	// A webspace that could not be read may hold this domain, and a list
	// that could not be read cannot say it is not live.
	if inv.DomainsOff == nil || inv.DomainsOffInvalid != "" || len(inv.HoldsBlocked()) > 0 {
		return false, nil, false
	}
	var found []DomainOff
	for _, d := range inv.DomainsOff {
		if !ValidGUID(d.GUID) {
			return false, nil, false
		}
		if d.GUID == guid {
			found = append(found, d)
		}
	}
	switch {
	case len(found) == 0:
		return false, nil, true
	case len(found) > 1, found[0].OffBy == nil, sources(found[0].OffBy, OffSources) != nil:
		return false, nil, false
	}
	return false, append([]string{}, found[0].OffBy...), true
}
