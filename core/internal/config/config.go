// Package config loads Relical's root-only JSON configuration.
package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"
	"unicode"

	"filippo.io/age"
)

// Version is the configuration format this build reads.
const Version = 2

// ServerName is the repository name reserved for the panel's own
// configuration; it is never a subscription name.
const ServerName = "_server"

// Retention is how many snapshots of a tag group to keep.
type Retention struct {
	// Hourly keeps the newest snapshot of each of the last Hourly hours
	// that have one (0: none beyond the others). It is new in 0.4.0 and
	// left out of the JSON when 0, so every document that carries a
	// 0.3.0 retention is written as before.
	Hourly  int `json:"hourly,omitempty"`
	Daily   int `json:"daily"`
	Weekly  int `json:"weekly"`
	Monthly int `json:"monthly"`
	// Yearly keeps the newest snapshot of each of the last Yearly years
	// that have one (0: none beyond the others). It is new in 0.4.0
	// slice 3 and, like Hourly, left out of the JSON when 0.
	Yearly int `json:"yearly,omitempty"`
	// Last keeps the newest Last snapshots whatever their age (0: none
	// beyond the daily, weekly and monthly ones).
	Last int `json:"last"`
}

// MaxRetentionLast bounds Retention.Last, Retention.Hourly and
// Retention.Yearly. The extension's Inventory::KEEP_EVERYTHING (10000 of
// daily, weekly, monthly and last) is the largest retention it writes.
const MaxRetentionLast = 10000

// Validate refuses a policy that would keep nothing.
func (r Retention) Validate() error {
	if r.Last < 0 || r.Last > MaxRetentionLast {
		return fmt.Errorf("retention.last %d must be 0-%d", r.Last, MaxRetentionLast)
	}
	if r.Hourly < 0 || r.Hourly > MaxRetentionLast {
		return fmt.Errorf("retention.hourly %d must be 0-%d", r.Hourly, MaxRetentionLast)
	}
	if r.Yearly < 0 || r.Yearly > MaxRetentionLast {
		return fmt.Errorf("retention.yearly %d must be 0-%d", r.Yearly, MaxRetentionLast)
	}
	if r.Daily < 0 || r.Weekly < 0 || r.Monthly < 0 || r.Hourly+r.Daily+r.Weekly+r.Monthly+r.Yearly+r.Last == 0 {
		return errors.New("retention must keep at least one snapshot")
	}
	return nil
}

// reservedEnv are the environment variables the core sets itself for
// restic (the repository, its key, the cache, the temporary directory,
// the search path) and RESTIC_HOST, which restic would also take as a
// host filter for snapshots, forget and every snapshot lookup, hiding the
// snapshots of an earlier server_id.
var reservedEnv = map[string]bool{
	"RESTIC_REPOSITORY": true, "RESTIC_REPOSITORY_FILE": true,
	"RESTIC_PASSWORD": true, "RESTIC_PASSWORD_FILE": true, "RESTIC_PASSWORD_COMMAND": true,
	"RESTIC_CACHE_DIR": true, "RESTIC_HOST": true, "TMPDIR": true, "PATH": true,
}

// ReservedEnv reports whether k is a variable no destination env may set.
func ReservedEnv(k string) bool { return reservedEnv[k] }

// Destination is a restic repository address ({subscription} is expanded)
// plus the environment restic needs to reach it.
type Destination struct {
	Repository string            `json:"repository"`
	Env        map[string]string `json:"env"`
	Prune      string            `json:"prune"` // "local" or "remote"
	// SftpArgs, for sftp: repositories only, is passed to restic as
	// -o sftp.args=<value> (for example the port, key and known_hosts).
	SftpArgs string `json:"sftp_args"`
	// ArchiveRepository, optional, is where the destination keeps mail
	// archives: it ends in /_archive/{archive} ({archive} is expanded to
	// an archive id), and the part before that is the destination's base
	// (see Base).
	ArchiveRepository string `json:"archive_repository"`
	// Owner is OwnerProvider (the default) for every destination of
	// config.json; OwnerClient exists only for a client's own destination
	// records.
	Owner string `json:"owner"`
}

// The owners of a destination.
const (
	OwnerProvider = "provider"
	OwnerClient   = "client"
)

// Archive is the configuration of email archiving. A key left out of the
// config takes its default (DefaultArchive); StageDir defaults to
// .relical-archive directly below the first mail root.
type Archive struct {
	StageDir               string `json:"stage_dir"`
	BatchMaxBytes          int64  `json:"batch_max_bytes"`
	BatchMaxContents       int    `json:"batch_max_contents"`
	RunBudgetBytes         int64  `json:"run_budget_bytes"`
	MaxRunHours            int    `json:"max_run_hours"`
	HoldDays               int    `json:"hold_days"`
	AutoPurge              bool   `json:"auto_purge"`
	CheckParts             int    `json:"check_parts"`
	CheckpointEveryBatches int    `json:"checkpoint_every_batches"`
	ExpungeBatch           int    `json:"expunge_batch"`
	RemovalCapMessages     int    `json:"removal_cap_messages"`
	RemovalCapPercent      int    `json:"removal_cap_percent"`
	RemovalGraceHours      int    `json:"removal_grace_hours"`
	MaxClockSkewSeconds    int    `json:"max_clock_skew_seconds"`
	DoveadmTimeoutSeconds  int    `json:"doveadm_timeout_seconds"`
}

// DefaultArchive is the archive configuration of an absent block, but for
// StageDir, which depends on the mail roots.
func DefaultArchive() Archive {
	return Archive{
		BatchMaxBytes:          8 << 30,
		BatchMaxContents:       50000,
		RunBudgetBytes:         32 << 30,
		MaxRunHours:            20,
		HoldDays:               365,
		CheckParts:             12,
		CheckpointEveryBatches: 20,
		ExpungeBatch:           500,
		RemovalCapMessages:     5000,
		RemovalCapPercent:      10,
		RemovalGraceHours:      24,
		MaxClockSkewSeconds:    3600,
		DoveadmTimeoutSeconds:  600,
	}
}

// DefaultStageName is the last component of the default archive stage.
const DefaultStageName = ".relical-archive"

// Escrow is where the archive keys are escrowed: encrypted to Recipients
// (age X25519 public keys) and written below the base of Destination ("":
// the default destination).
type Escrow struct {
	Recipients  []string `json:"recipients"`
	Destination string   `json:"destination"`
	KeepDaily   int      `json:"keep_daily"`
	KeepMonthly int      `json:"keep_monthly"`
}

// DefaultEscrow is the escrow configuration of an absent block.
func DefaultEscrow() Escrow { return Escrow{Recipients: []string{}, KeepDaily: 30, KeepMonthly: 12} }

// Roots are the directories inventory paths must sit under.
type Roots struct {
	Files []string `json:"files"`
	Mail  []string `json:"mail"`
}

type MySQL struct {
	DefaultsFile string `json:"defaults_file"`
}

type Config struct {
	Version        int    `json:"version"`
	ServerID       string `json:"server_id"`
	ResticBin      string `json:"restic_bin"`
	DoveadmBin     string `json:"doveadm_bin"`
	MysqldumpBin   string `json:"mysqldump_bin"`
	StateDir       string `json:"state_dir"`
	KeysDir        string `json:"keys_dir"`
	MailboxPattern string `json:"mailbox_pattern"`
	// MailFolderPrefix is the prefix of Dovecot's inbox namespace, put in
	// front of the "Restored <date> <id>" folder a mail restore creates:
	// "INBOX." on Plesk (namespace inbox { prefix = INBOX. separator = . }),
	// empty for Dovecot's default namespace.
	MailFolderPrefix   string                 `json:"mail_folder_prefix"`
	Roots              Roots                  `json:"roots"`
	MySQL              MySQL                  `json:"mysql"`
	DefaultDestination string                 `json:"default_destination"`
	Destinations       map[string]Destination `json:"destinations"`
	Retention          Retention              `json:"retention"`
	LimitUploadKiB     int                    `json:"limit_upload_kib"`
	LowPriority        bool                   `json:"low_priority"`
	Archive            Archive                `json:"archive"`
	Escrow             Escrow                 `json:"escrow"`
	// Jobs are the backup jobs (jobs.go), new in 0.4.0. A config without
	// jobs (absent, null or []) runs exactly as 0.3.0.
	Jobs []Job `json:"jobs"`
	// JobsAtOnce is "Jobs at once" (MODEL 1.2.4, the Settings of MODEL
	// 4.1): how many job runs go at the same time, each in one place
	// (job.TakePlace). Absent or 0 is DefaultJobsAtOnce; 1 to
	// MaxJobsAtOnce is taken as it is; Places gives the number in force.
	JobsAtOnce int `json:"jobs_at_once,omitempty"`

	// The inventory: either static (subscriptions, and optionally server)
	// or produced by inventory_command. Package inventory parses and
	// validates it.
	Subscriptions    json.RawMessage `json:"subscriptions"`
	Server           json.RawMessage `json:"server"`
	InventoryCommand []string        `json:"inventory_command"`
}

var domainRE = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)

// ValidDomain accepts lower-case (punycode) domain names only, so a domain
// can be used safely inside paths and repository names.
func ValidDomain(d string) bool { return len(d) <= 253 && domainRE.MatchString(d) }

// ValidRepoName accepts a subscription name or the reserved server name.
func ValidRepoName(n string) bool { return n == ServerName || ValidDomain(n) }

var archiveIDRE = regexp.MustCompile(`^a[0-9a-f]{16}$`)

// ValidArchiveID accepts an archive id (a and 16 lower-case hex digits).
// It is never a subscription name, so ValidRepoName refuses it.
func ValidArchiveID(id string) bool { return archiveIDRE.MatchString(id) }

var (
	sftpHostRE = regexp.MustCompile(`^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$`)
	sftpUserRE = regexp.MustCompile(`^[a-z0-9_][a-z0-9_.-]{0,63}$`)
)

// ValidSftpHost accepts the host of an sftp: repository: lower-case
// labels of letters, digits and inner hyphens, which also covers an IPv4
// literal. Nothing ssh could read as an option or as a user, port or
// token gets through: no leading -, and no @, %, : or whitespace.
func ValidSftpHost(h string) bool { return sftpHostRE.MatchString(h) }

// ValidSftpUser accepts the user of an sftp: repository.
func ValidSftpUser(u string) bool { return sftpUserRE.MatchString(u) }

// present reports whether a raw JSON value was given (and is not null).
func present(raw json.RawMessage) bool {
	s := strings.TrimSpace(string(raw))
	return s != "" && s != "null"
}

// HasStaticInventory reports whether the config lists subscriptions itself.
func (c *Config) HasStaticInventory() bool { return present(c.Subscriptions) }

// DefaultJobsAtOnce is Jobs at once when the config does not set it;
// MaxJobsAtOnce is the most it may be.
const (
	DefaultJobsAtOnce = 2
	MaxJobsAtOnce     = 16
)

// Places is Jobs at once in force: JobsAtOnce, or DefaultJobsAtOnce when
// it is absent or 0.
func (c *Config) Places() int {
	if c.JobsAtOnce == 0 {
		return DefaultJobsAtOnce
	}
	return c.JobsAtOnce
}

// HasServer reports whether the config has a server section.
func (c *Config) HasServer() bool { return present(c.Server) }

// asRoot reports whether relical runs as root; a variable so that tests
// can check the owner rule without root.
var asRoot = func() bool { return os.Geteuid() == 0 }

func Load(path string) (*Config, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return nil, err
	}
	if st.Mode().Perm()&0o077 != 0 {
		return nil, fmt.Errorf("%s: mode %04o is readable by others; chmod 600", path, st.Mode().Perm())
	}
	// Whoever owns the file chooses inventory_command and config_command,
	// which run as root.
	if asRoot() {
		if sys, ok := st.Sys().(*syscall.Stat_t); !ok || sys.Uid != 0 {
			return nil, fmt.Errorf("%s is not owned by root; chown root %s", path, path)
		}
	}
	dec := json.NewDecoder(f)
	dec.DisallowUnknownFields()
	// Decoding onto the defaults keeps them for every archive and escrow
	// key the file leaves out, while a key given as 0 stays 0 and is
	// validated as such.
	c := Config{Archive: DefaultArchive(), Escrow: DefaultEscrow()}
	if err := dec.Decode(&c); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	if c.Version != Version {
		if c.Version == 0 {
			return nil, fmt.Errorf(`%s: "version": %d is required (this is a version 1 configuration or has no version; see the README for the version 2 format)`, path, Version)
		}
		return nil, fmt.Errorf("%s: unsupported config version %d (this build reads version %d)", path, c.Version, Version)
	}
	// A configured binary must be an absolute path: relical runs them as
	// root (mysqldump with the administrator's credentials), so a PATH
	// lookup must not choose them. restic and doveadm keep their PATH
	// defaults; mysqldump defaults to /usr/bin/mysqldump.
	var binErrs []error
	for _, b := range []struct{ field, v string }{{"restic_bin", c.ResticBin}, {"doveadm_bin", c.DoveadmBin}, {"mysqldump_bin", c.MysqldumpBin}} {
		if b.v != "" && !CleanAbs(b.v) {
			binErrs = append(binErrs, fmt.Errorf("%s %q must be a clean absolute path", b.field, b.v))
		}
	}
	if err := errors.Join(binErrs...); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	c.applyDefaults()
	if err := c.Validate(); err != nil {
		return nil, fmt.Errorf("%s: %w", path, err)
	}
	return &c, nil
}

func (c *Config) applyDefaults() {
	if c.ResticBin == "" {
		c.ResticBin = "restic"
	}
	if c.DoveadmBin == "" {
		c.DoveadmBin = "doveadm"
	}
	if c.MysqldumpBin == "" {
		c.MysqldumpBin = "/usr/bin/mysqldump"
	}
	if c.Retention == (Retention{}) {
		c.Retention = Retention{Daily: 14, Weekly: 8, Monthly: 12}
	}
	if len(c.Roots.Files) == 0 {
		c.Roots.Files = []string{"/var/www/vhosts"}
	}
	if len(c.Roots.Mail) == 0 {
		c.Roots.Mail = []string{"/var/qmail/mailnames"}
	}
	if c.MailboxPattern == "" {
		c.MailboxPattern = "/var/qmail/mailnames/{domain}/{mailbox}/Maildir"
	}
	if c.Archive.StageDir == "" {
		c.Archive.StageDir = c.Roots.Mail[0] + "/" + DefaultStageName
	}
	if c.Escrow.Recipients == nil {
		c.Escrow.Recipients = []string{}
	}
	for name, d := range c.Destinations {
		if d.Owner == "" {
			d.Owner = OwnerProvider
			c.Destinations[name] = d
		}
	}
	for i := range c.Jobs {
		if c.Jobs[i].BackupType == "" {
			c.Jobs[i].BackupType = BackupIncremental
		}
	}
}

var folderPrefixRE = regexp.MustCompile(`^([A-Za-z0-9_-]{1,63}[./])?$`)

// validFolderPrefix accepts "" or a short namespace prefix such as "INBOX.".
func validFolderPrefix(p string) bool { return folderPrefixRE.MatchString(p) }

// CleanAbs reports whether p is absolute, already clean and free of "..".
func CleanAbs(p string) bool {
	if !filepath.IsAbs(p) || filepath.Clean(p) != p {
		return false
	}
	for _, part := range strings.Split(p, "/") {
		if part == ".." {
			return false
		}
	}
	return true
}

// Under reports whether p lies strictly inside one of roots.
func Under(p string, roots []string) bool {
	for _, r := range roots {
		if strings.HasPrefix(p, r+"/") {
			return true
		}
	}
	return false
}

func validRoots(field string, roots []string) []error {
	var errs []error
	for i, r := range roots {
		if !CleanAbs(r) || r == "/" {
			errs = append(errs, fmt.Errorf("roots.%s[%d] %q must be a clean absolute directory other than /", field, i, r))
		}
	}
	return errs
}

func (c *Config) Validate() error {
	var errs []error
	if c.ServerID == "" {
		errs = append(errs, errors.New("server_id is required"))
	}
	if !strings.HasPrefix(c.StateDir, "/") {
		errs = append(errs, errors.New("state_dir must be an absolute path"))
	}
	if !strings.HasPrefix(c.KeysDir, "/") {
		errs = append(errs, errors.New("keys_dir must be an absolute path"))
	}
	errs = append(errs, validRoots("files", c.Roots.Files)...)
	errs = append(errs, validRoots("mail", c.Roots.Mail)...)
	if strings.Count(c.MailboxPattern, "{domain}") != 1 || strings.Count(c.MailboxPattern, "{mailbox}") != 1 {
		errs = append(errs, errors.New("mailbox_pattern must contain {domain} and {mailbox} once each"))
	} else if !CleanAbs(c.MailboxPattern) || !Under(c.MailboxPattern, c.Roots.Mail) {
		errs = append(errs, fmt.Errorf("mailbox_pattern %q must be a clean absolute path under a mail root (%s)", c.MailboxPattern, strings.Join(c.Roots.Mail, ", ")))
	}
	if !validFolderPrefix(c.MailFolderPrefix) {
		errs = append(errs, fmt.Errorf("mail_folder_prefix %q must be empty or a namespace prefix ending in its separator (\".\" or \"/\"), such as \"INBOX.\"", c.MailFolderPrefix))
	}
	if c.MySQL.DefaultsFile != "" && !CleanAbs(c.MySQL.DefaultsFile) {
		errs = append(errs, errors.New("mysql.defaults_file must be a clean absolute path"))
	}
	switch static, cmd := c.HasStaticInventory(), len(c.InventoryCommand) > 0; {
	case static && cmd:
		errs = append(errs, errors.New("give either subscriptions (a static inventory) or inventory_command, not both"))
	case !static && !cmd:
		errs = append(errs, errors.New("give either subscriptions (a static inventory) or inventory_command"))
	case cmd && !CleanAbs(c.InventoryCommand[0]):
		errs = append(errs, errors.New("inventory_command[0] must be a clean absolute path"))
	}
	if _, ok := c.Destinations[c.DefaultDestination]; !ok {
		errs = append(errs, fmt.Errorf("default_destination %q is not in destinations", c.DefaultDestination))
	}
	for name, dst := range c.Destinations {
		if strings.Contains(dst.Repository, "{domain}") {
			errs = append(errs, fmt.Errorf("destination %s: repository uses {domain}; config version 2 keeps one repository per subscription, so replace {domain} with {subscription}", name))
		} else if strings.Count(dst.Repository, "{subscription}") != 1 {
			errs = append(errs, fmt.Errorf("destination %s: repository must contain {subscription} once", name))
		} else if !wholeComponent(dst.Repository, "{subscription}") {
			// Otherwise /srv/b.{subscription} for a.test and /srv/{subscription}
			// for b.a.test would be the same repository.
			errs = append(errs, fmt.Errorf("destination %s: {subscription} must be a whole path component of the repository (after / or :, followed by / or the end)", name))
		}
		if dst.SftpArgs != "" && !strings.HasPrefix(dst.Repository, "sftp:") {
			errs = append(errs, fmt.Errorf("destination %s: sftp_args is only for sftp: repositories", name))
		}
		if opts, err := ParseSftpArgs(dst.SftpArgs); err != nil {
			errs = append(errs, fmt.Errorf("destination %s: %w", name, err))
		} else if sftpURLPort(dst.Repository) && opts.Port != "" {
			errs = append(errs, fmt.Errorf("destination %s: the repository URL has a port, so sftp_args must not set one (-p or -o Port)", name))
		}
		for _, k := range sortedKeys(dst.Env) {
			if ReservedEnv(k) {
				errs = append(errs, fmt.Errorf("destination %s: env must not set %s, which the core sets itself or which would filter snapshots by host", name, k))
			}
		}
		if dst.Prune != "local" && dst.Prune != "remote" {
			errs = append(errs, fmt.Errorf(`destination %s: prune must be "local" or "remote"`, name))
		}
		switch dst.Owner {
		case OwnerProvider:
		case OwnerClient:
			errs = append(errs, fmt.Errorf(`destination %s: owner "client" is only for a client's own destination, never in config.json`, name))
		default:
			errs = append(errs, fmt.Errorf(`destination %s: owner must be "provider"`, name))
		}
		errs = append(errs, validRepositories(name, dst, c.Destinations)...)
	}
	if err := c.Retention.Validate(); err != nil {
		errs = append(errs, err)
	}
	errs = append(errs, c.validArchive()...)
	errs = append(errs, c.validEscrow()...)
	errs = append(errs, c.validJobs()...)
	if c.JobsAtOnce < 0 || c.JobsAtOnce > MaxJobsAtOnce {
		errs = append(errs, fmt.Errorf("jobs_at_once %d must be a whole number from 1 to %d (absent or 0 is %d)", c.JobsAtOnce, MaxJobsAtOnce, DefaultJobsAtOnce))
	}
	return errors.Join(errs...)
}

// archiveSuffix ends every archive repository; what comes before it is
// the destination's base.
const archiveSuffix = "/_archive/{archive}"

// reservedComponents are the path components below a base that only
// Relical writes: archive repositories and escrow. No backup repository
// may use them, so no expansion of a repository can ever be an archive
// repository, a base's escrow or anything inside them.
var reservedComponents = []string{"_archive", "_escrow"}

// validRepositories checks the repository and archive_repository of a
// destination beyond the {subscription} rules: the sftp host and user,
// the path components, the reserved components, and the archive
// repository's form, which keeps it apart from every expansion of the
// repository of every destination on the same server (all).
func validRepositories(name string, d Destination, all map[string]Destination) []error {
	var errs []error
	if strings.HasPrefix(d.Repository, "sftp:") {
		if err := validSftp(d.Repository); err != nil {
			errs = append(errs, fmt.Errorf("destination %s: repository: %w", name, err))
		}
	}
	_, _, repoPath := splitRepository(d.Repository)
	if err := plainComponents(repoPath); err != nil {
		errs = append(errs, fmt.Errorf("destination %s: repository: %w", name, err))
	}
	for _, part := range strings.Split(repoPath, "/") {
		for _, r := range reservedComponents {
			if part == r {
				errs = append(errs, fmt.Errorf("destination %s: repository must not use the reserved path component %s (it is where archives and escrow live)", name, r))
			}
		}
	}
	a := d.ArchiveRepository
	if a == "" {
		return errs
	}
	fail := func(format string, args ...any) []error {
		return append(errs, fmt.Errorf("destination %s: archive_repository %q "+format, append([]any{name, a}, args...)...))
	}
	switch {
	case strings.Count(a, "{archive}") != 1:
		return fail("must contain {archive} once")
	case strings.Contains(a, "{subscription}"):
		return fail("must not contain {subscription}: archives are not kept per subscription")
	case strings.ContainsAny(strings.Replace(a, "{archive}", "", 1), "{}"):
		return fail("must contain no other placeholder than {archive}")
	case !strings.HasSuffix(a, archiveSuffix):
		return fail("must end in %s", archiveSuffix)
	}
	base := strings.TrimSuffix(a, archiveSuffix)
	rs, ra, _ := splitRepository(d.Repository)
	as, aa, basePath := splitRepository(base)
	if rs != as || ra != aa {
		return fail("must have the same scheme and authority as the repository (%s %s)", schemeName(rs), authorityName(ra))
	}
	if base == "" {
		return fail("needs a base: a directory before %s", archiveSuffix)
	}
	if err := plainComponents(basePath); err != nil {
		return append(errs, fmt.Errorf("destination %s: archive_repository: %w", name, err))
	}
	if strings.HasPrefix(a, "sftp:") {
		if err := validSftp(a); err != nil {
			return append(errs, fmt.Errorf("destination %s: archive_repository: %w", name, err))
		}
	}
	// Every destination on the same server, this one first: a base inside
	// another destination's backup repository is as bad as one inside its
	// own.
	names := make([]string, 0, len(all))
	for n := range all {
		if n != name {
			names = append(names, n)
		}
	}
	sort.Strings(names)
	for _, n := range append([]string{name}, names...) {
		other := d
		if n != name {
			other = all[n]
		}
		otherScheme, otherAuthority, otherPath := splitRepository(other.Repository)
		if otherScheme != as || otherAuthority != aa {
			continue
		}
		if insideAnExpansion(basePath, otherPath) {
			if n == name {
				return fail("must not lie inside the backup repository of a subscription (an expansion of %q)", other.Repository)
			}
			return fail("must not lie inside the backup repository of a subscription (an expansion of %q, the repository of destination %s on the same server)", other.Repository, n)
		}
	}
	return errs
}

// plainComponents refuses a path with an empty, "." or ".." component.
// Leading slashes (an absolute path, or the URL form's //) and one
// trailing slash are allowed. Without this rule a base such as
// relical/../relical/example.test would get past the whole-component
// comparison with the repository and land inside a backup repository.
func plainComponents(path string) error {
	p := strings.TrimSuffix(strings.TrimLeft(path, "/"), "/")
	if p == "" {
		return nil
	}
	for _, c := range strings.Split(p, "/") {
		if c == "" || c == "." || c == ".." {
			return fmt.Errorf("the path %q must not have an empty, \".\" or \"..\" path component", path)
		}
	}
	return nil
}

func schemeName(s string) string {
	if s == "" {
		return "a local path"
	}
	return s
}

func authorityName(a string) string {
	if a == "" {
		return "without a host"
	}
	return "on " + a
}

// splitRepository splits a restic repository string into its scheme
// ("" for a local path, "rest:https" or "sftp" for URL forms), its
// authority (the user and host, or the bucket or remote) and its path.
func splitRepository(repo string) (scheme, authority, path string) {
	if strings.HasPrefix(repo, "/") {
		return "", "", repo
	}
	if rest, ok := strings.CutPrefix(repo, "local:"); ok {
		return "", "", rest
	}
	if i := strings.Index(repo, "://"); i >= 0 && !strings.ContainsAny(repo[:i], "/@") {
		rest := repo[i+len("://"):]
		authority, path, _ = strings.Cut(rest, "/")
		return repo[:i], authority, "/" + path
	}
	scheme, rest, ok := strings.Cut(repo, ":")
	if !ok || strings.Contains(scheme, "/") {
		return "", "", repo
	}
	if i := strings.IndexAny(rest, ":/"); i >= 0 {
		return scheme, rest[:i], rest[i+1:]
	}
	return scheme, rest, ""
}

// insideAnExpansion reports whether a base path lies at or below the
// directory of some expansion of a repository path, comparing whole
// components (and ignoring a leading /, so a relative and an absolute
// path that might meet count as meeting).
func insideAnExpansion(base, repo string) bool {
	parts := func(p string) []string {
		var out []string
		for _, c := range strings.Split(p, "/") {
			if c != "" {
				out = append(out, c)
			}
		}
		return out
	}
	b, r := parts(base), parts(repo)
	k := -1
	for i, c := range r {
		if c == "{subscription}" {
			k = i
		}
	}
	if k < 0 || len(b) < len(r) {
		return false
	}
	for i := range r {
		switch {
		case i == k:
			if !ValidRepoName(b[i]) {
				return false
			}
		case b[i] != r[i]:
			return false
		}
	}
	return true
}

// validSftp checks an sftp: repository string: sftp:[user@]host:path or
// sftp://[user@]host[:port]/path, with the host and user rules and no @,
// %, whitespace or control character anywhere else, so neither can carry
// an ssh option, a second user or an escape.
func validSftp(repo string) error {
	for _, r := range repo {
		if r == '%' || unicode.IsSpace(r) || unicode.IsControl(r) {
			return fmt.Errorf("an sftp: repository must not contain %%, whitespace or control characters")
		}
	}
	var userHost, port string
	if rest, ok := strings.CutPrefix(repo, "sftp://"); ok {
		var path string
		userHost, path, _ = strings.Cut(rest, "/")
		if path == "" {
			return errors.New("an sftp:// repository needs a path after the host")
		}
		if i := strings.LastIndex(userHost, ":"); i >= 0 {
			userHost, port = userHost[:i], userHost[i+1:]
			if !validPort(port) {
				return fmt.Errorf("port %q must be 1-65535", port)
			}
		}
	} else {
		rest := strings.TrimPrefix(repo, "sftp:")
		var path string
		var ok bool
		userHost, path, ok = strings.Cut(rest, ":")
		if !ok || path == "" {
			return errors.New("an sftp: repository is sftp:user@host:path and needs a path after the host")
		}
	}
	if strings.Count(repo, "@") != strings.Count(userHost, "@") {
		return errors.New("an sftp: repository must not contain @ beyond the one after its user")
	}
	host := userHost
	if user, h, ok := strings.Cut(userHost, "@"); ok {
		if !ValidSftpUser(user) {
			return fmt.Errorf("sftp user %q must match %s", user, sftpUserRE)
		}
		host = h
	}
	if !ValidSftpHost(host) {
		return fmt.Errorf("sftp host %q must be a lower-case host name or IPv4 address (%s)", host, sftpHostRE)
	}
	return nil
}

func validPort(p string) bool {
	if p == "" || len(p) > 5 || p[0] == '0' {
		return false
	}
	n := 0
	for _, r := range p {
		if r < '0' || r > '9' {
			return false
		}
		n = n*10 + int(r-'0')
	}
	return n <= 65535
}

var stageNameRE = regexp.MustCompile(`^\.[a-z0-9-]{1,32}$`)

func (c *Config) validArchive() []error {
	a := c.Archive
	var errs []error
	if !CleanAbs(a.StageDir) || !stageNameRE.MatchString(filepath.Base(a.StageDir)) || !contains(c.Roots.Mail, filepath.Dir(a.StageDir)) {
		errs = append(errs, fmt.Errorf("archive.stage_dir %q must be a clean absolute directory directly below a mail root (%s) whose name matches %s", a.StageDir, strings.Join(c.Roots.Mail, ", "), stageNameRE))
	}
	for _, r := range []struct {
		key      string
		v        int64
		min, max int64
	}{
		{"batch_max_bytes", a.BatchMaxBytes, 256 << 20, 64 << 30},
		{"batch_max_contents", int64(a.BatchMaxContents), 1000, 200000},
		{"max_run_hours", int64(a.MaxRunHours), 1, 23},
		{"hold_days", int64(a.HoldDays), 30, 3650},
		{"check_parts", int64(a.CheckParts), 1, 52},
		{"checkpoint_every_batches", int64(a.CheckpointEveryBatches), 1, 1000},
		{"expunge_batch", int64(a.ExpungeBatch), 1, 2000},
		{"removal_cap_messages", int64(a.RemovalCapMessages), 1, 1000000},
		{"removal_cap_percent", int64(a.RemovalCapPercent), 1, 100},
		{"removal_grace_hours", int64(a.RemovalGraceHours), 1, 720},
		{"max_clock_skew_seconds", int64(a.MaxClockSkewSeconds), 60, 86400},
		{"doveadm_timeout_seconds", int64(a.DoveadmTimeoutSeconds), 300, 3600},
	} {
		if r.v < r.min || r.v > r.max {
			errs = append(errs, fmt.Errorf("archive.%s %d must be %d-%d", r.key, r.v, r.min, r.max))
		}
	}
	if a.RunBudgetBytes < a.BatchMaxBytes {
		errs = append(errs, fmt.Errorf("archive.run_budget_bytes %d must be at least archive.batch_max_bytes (%d)", a.RunBudgetBytes, a.BatchMaxBytes))
	}
	return errs
}

// MaxEscrowRecipients bounds escrow.recipients.
const MaxEscrowRecipients = 10

func (c *Config) validEscrow() []error {
	e := c.Escrow
	var errs []error
	if len(e.Recipients) > MaxEscrowRecipients {
		errs = append(errs, fmt.Errorf("escrow.recipients: at most %d, not %d", MaxEscrowRecipients, len(e.Recipients)))
	}
	for i, r := range e.Recipients {
		if _, err := age.ParseX25519Recipient(r); err != nil {
			errs = append(errs, fmt.Errorf("escrow.recipients[%d] is not an age X25519 recipient (age1...): %v", i, err))
		}
	}
	if e.Destination != "" {
		if _, ok := c.Destinations[e.Destination]; !ok {
			errs = append(errs, fmt.Errorf("escrow.destination %q is not in destinations", e.Destination))
		}
	}
	if len(e.Recipients) > 0 {
		if _, err := c.Base(e.Destination); err != nil && !strings.Contains(err.Error(), "not defined") {
			errs = append(errs, fmt.Errorf("escrow is written below the base of its destination: %w", err))
		}
	}
	if e.KeepDaily < 1 || e.KeepDaily > 365 {
		errs = append(errs, fmt.Errorf("escrow.keep_daily %d must be 1-365", e.KeepDaily))
	}
	if e.KeepMonthly < 0 || e.KeepMonthly > 120 {
		errs = append(errs, fmt.Errorf("escrow.keep_monthly %d must be 0-120", e.KeepMonthly))
	}
	return errs
}

func contains(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}

// wholeComponent reports whether ph is preceded by / or : and followed by
// / or the end of s.
func wholeComponent(s, ph string) bool {
	i := strings.Index(s, ph)
	if i <= 0 || (s[i-1] != '/' && s[i-1] != ':') {
		return false
	}
	rest := s[i+len(ph):]
	return rest == "" || rest[0] == '/'
}

// sftpURLPort reports whether an sftp://host:port/... repository names a port.
func sftpURLPort(repo string) bool {
	rest, ok := strings.CutPrefix(repo, "sftp://")
	if !ok {
		return false
	}
	host, _, _ := strings.Cut(rest, "/")
	if i := strings.LastIndex(host, "@"); i >= 0 {
		host = host[i+1:]
	}
	if strings.HasPrefix(host, "[") { // [ipv6]:port
		_, p, _ := strings.Cut(host, "]")
		return strings.HasPrefix(p, ":") && len(p) > 1
	}
	_, p, ok := strings.Cut(host, ":")
	return ok && p != ""
}

// DestinationFor returns the named destination (the default when name is
// empty) with {subscription} expanded to repo, a subscription name or
// ServerName.
func (c *Config) DestinationFor(name, repo string) (string, Destination, error) {
	if !ValidRepoName(repo) {
		return "", Destination{}, fmt.Errorf("invalid subscription name %q", repo)
	}
	name, d, err := c.destination(name)
	if err != nil {
		return "", Destination{}, err
	}
	d.Repository = strings.ReplaceAll(d.Repository, "{subscription}", repo)
	return name, d, nil
}

// destination returns the named destination (the default when name is
// empty) with its name.
func (c *Config) destination(name string) (string, Destination, error) {
	if name == "" {
		name = c.DefaultDestination
	}
	d, ok := c.Destinations[name]
	if !ok {
		return "", Destination{}, fmt.Errorf("destination %q is not defined", name)
	}
	return name, d, nil
}

// ArchiveFor returns the named destination (the default when name is
// empty) for archive aid: its Repository is the destination's
// archive_repository with {archive} expanded.
func (c *Config) ArchiveFor(name, aid string) (string, Destination, error) {
	if !ValidArchiveID(aid) {
		return "", Destination{}, fmt.Errorf("invalid archive id %q", aid)
	}
	name, d, err := c.destination(name)
	if err != nil {
		return "", Destination{}, err
	}
	if d.ArchiveRepository == "" {
		return "", Destination{}, fmt.Errorf("destination %q has no archive_repository, so it cannot hold archives", name)
	}
	d.Repository = strings.Replace(d.ArchiveRepository, "{archive}", aid, 1)
	return name, d, nil
}

// Base returns the base of the named destination (the default when name
// is empty): its archive_repository without the trailing
// /_archive/{archive}. Escrow, purge and the clock check build their
// paths from the base only, never from repository.
func (c *Config) Base(name string) (string, error) {
	name, d, err := c.destination(name)
	if err != nil {
		return "", err
	}
	if d.ArchiveRepository == "" {
		return "", fmt.Errorf("destination %q has no archive_repository, so it has no base", name)
	}
	return strings.TrimSuffix(d.ArchiveRepository, archiveSuffix), nil
}

// RedactRepository returns repo with the whole user information of a
// URL repository (rest:https://user:password@host/..., s3:https://...)
// replaced by ***, for output, state, logs and reports. It is deliberately
// blunt: everything between "://" and the last "@" goes, so a password
// holding #, ? or / (which a URL parser reads as the end of the
// authority) or a token given as the user name is never printed. A
// repository without "://" (a path, or sftp:user@host:path, where SSH
// takes no password) is returned as it is. ok is always true; it remains
// for callers that name the repository some other way when it is false.
func RedactRepository(repo string) (redacted string, ok bool) {
	i := strings.Index(repo, "://")
	if i < 0 {
		return repo, true
	}
	start := i + len("://")
	at := strings.LastIndex(repo, "@")
	if at < start {
		return repo, true
	}
	return repo[:start] + "***" + repo[at:], true
}

func sortedKeys(m map[string]string) []string {
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	return keys
}
