// Package job runs backup, forget and check for one subscription at a time
// and records the outcome in state.json. A subscription's units (mail,
// files, db) each have their own file; this one holds what they share:
// the environment, results, ordering, the run lock and the state file.
package job

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Units, which are also the snapshot tags. A database snapshot is tagged
// both DBTag and DBTag:<name>.
const (
	MailTag        = "mail"
	FilesTag       = "files"
	DBTag          = "db"
	PanelConfigTag = "panel-config"
)

// RepositoryKey is the state file's unit key for results that concern a
// whole repository rather than one unit: forget, check and stats.
const RepositoryKey = "repository"

// GroupBy groups snapshots for retention: each tag set (mail, files, and
// db,db:<name> per database) keeps its own daily, weekly and monthly
// snapshots.
const GroupBy = "tags"

type Env struct {
	Cfg      *config.Config
	Inv      inventory.Inventory
	Locator  locator.Pattern
	Now      func() time.Time
	ExtraEnv map[string]string // tests only
	// Breaker stops an --all run from trying a destination that has
	// failed to connect BreakerTrips times in a row; nil runs without one.
	Breaker *Breaker
	// Progress, when set, gets the results of each subscription (and of
	// the server, each stats call and each forget or check) as soon as
	// they are known, so that the caller can record them during the run.
	Progress func([]Result)
	// Job, when set, makes this a run of that job (backup --job): its
	// sources instead of each subscription's features, its destination,
	// its tags on every snapshot, and Job on every result, so the results
	// go to state-jobs.json. nil is the 0.3.0 run.
	Job *config.Job
	// Note, when set, gets the run's notes for the run log as they come,
	// such as a wait for a repository lock (lockRepository).
	Note func(string)
	// RunStarted is when the job's run started (runLockedJob), for the
	// configuration phase's run budget (PanelConfigRunBudget); zero, and
	// BackupJob takes its own start.
	RunStarted time.Time
}

func (e Env) progress(rs []Result) {
	if e.Progress != nil && len(rs) > 0 {
		e.Progress(rs)
	}
}

// BreakerTrips is how many subscriptions in a row may fail to reach a
// destination before the rest of an --all run stops trying it.
const BreakerTrips = 3

// Breaker counts, per destination, the subscriptions in a row whose
// repository could not be reached (restic.IsConnectionFailure). Once a
// destination has BreakerTrips of them, the remaining subscriptions on it
// fail at once with "destination unreachable; not tried", so that an
// unreachable Storage Box costs a few connection timeouts instead of
// several per subscription. Any subscription that reaches the destination
// resets its count.
type Breaker struct {
	fails map[string]int
	last  map[string]string
}

func NewBreaker() *Breaker {
	return &Breaker{fails: map[string]int{}, last: map[string]string{}}
}

// open returns the error for a destination that is no longer tried.
func (b *Breaker) open(dest string) (string, bool) {
	if b == nil || b.fails[dest] < BreakerTrips {
		return "", false
	}
	return fmt.Sprintf("destination %s unreachable; not tried (%d subscriptions in a row could not connect; the last: %s)",
		dest, b.fails[dest], b.last[dest]), true
}

// observe counts a subscription's results against its destination.
func (b *Breaker) observe(dest string, rs []Result) {
	if b == nil {
		return
	}
	reached, unreachable := false, ""
	for _, r := range rs {
		switch {
		case r.Snapshot != "" || (r.OK && r.Note == "" && (r.Action == "forget" || r.Action == "check")):
			reached = true
		case !r.OK && restic.IsConnectionFailure(r.Error):
			unreachable = r.Error
		}
	}
	switch {
	case reached:
		b.fails[dest] = 0
	case unreachable != "":
		b.fails[dest]++
		b.last[dest] = unreachable
	}
}

// destinationName is the name of the destination sub's repository is on:
// in a job's run, the job's.
func (e Env) destinationName(sub inventory.Subscription) string {
	if e.Job != nil {
		return e.Job.Destination
	}
	if sub.Destination != "" {
		return sub.Destination
	}
	return e.Cfg.DefaultDestination
}

// guarded runs fn for sub unless the breaker has given up on its
// destination, in which case notTried gives the results instead.
func (e Env) guarded(sub inventory.Subscription, fn func() []Result, notTried func(msg string) []Result) []Result {
	dest := e.destinationName(sub)
	if msg, open := e.Breaker.open(dest); open {
		return notTried(msg)
	}
	rs := fn()
	e.Breaker.observe(dest, rs)
	return rs
}

// plannedUnits lists the results a backup of sub (restricted to unit when
// not empty) would give, as unit and database, for "not tried" results.
func (e Env) plannedUnits(sub inventory.Subscription, unit string) [][2]string {
	if sub.Name == config.ServerName {
		return [][2]string{{PanelConfigTag, ""}}
	}
	var out [][2]string
	for _, u := range unitOrder {
		if (unit != "" && u != unit) || !e.has(sub, u) {
			continue
		}
		if u == DBTag && len(sub.Databases) > 0 {
			for _, d := range sub.Databases {
				out = append(out, [2]string{DBTag, d.Name})
			}
			continue
		}
		out = append(out, [2]string{u, ""})
	}
	return out
}

// InvalidResults gives one failed result per invalid skipped entry
// (inventory.Skip with Invalid), so that an --all run of action reports
// them and exits 1. Most name a subscription the inventory left out; an
// adapter can also mark part of a subscription that is still listed (a
// hosted webspace whose website files cannot be backed up), and the
// reason then says the rest of it is in the run. They are not recorded in
// the state file: report shows them from the inventory, and they
// disappear once the entry is fixed.
func (e Env) InvalidResults(action string) []Result {
	var out []Result
	for _, s := range e.Inv.Invalid() {
		suffix := "left out of this run"
		if _, ok := e.Inv.Find(s.Name); ok {
			suffix = "the rest of the subscription is in this run"
		}
		out = append(out, failed(e.result(s.Name, "", action), fmt.Errorf("%s; %s", s.Reason, suffix)))
	}
	return out
}

// ForgetAll runs Forget for each of subs in order, with the breaker.
func (e Env) ForgetAll(ctx context.Context, subs []inventory.Subscription) []Result {
	return e.eachRepository(ctx, subs, "forget", func(s inventory.Subscription) Result { return e.Forget(ctx, s) })
}

// CheckAll runs Check for each of subs in order, with the breaker.
func (e Env) CheckAll(ctx context.Context, subs []inventory.Subscription, subset string) []Result {
	return e.eachRepository(ctx, subs, "check", func(s inventory.Subscription) Result { return e.Check(ctx, s, subset) })
}

func (e Env) eachRepository(ctx context.Context, subs []inventory.Subscription, action string, fn func(inventory.Subscription) Result) []Result {
	results := []Result{}
	for _, s := range subs {
		if ctx.Err() != nil {
			break
		}
		rs := e.guarded(s, func() []Result { return []Result{fn(s)} }, func(msg string) []Result {
			return []Result{failed(e.result(s.Name, "", action), errors.New(msg))}
		})
		e.progress(rs)
		results = append(results, rs...)
	}
	return results
}

type Result struct {
	Subscription string    `json:"subscription"`
	Unit         string    `json:"unit,omitempty"`
	Database     string    `json:"database,omitempty"`
	Action       string    `json:"action"`
	Time         time.Time `json:"time"`
	OK           bool      `json:"ok"`
	Snapshot     string    `json:"snapshot,omitempty"`
	Mailboxes    int       `json:"mailboxes,omitempty"`
	FilesNew     uint64    `json:"files_new,omitempty"`
	DataAdded    uint64    `json:"data_added,omitempty"`
	StoredBytes  uint64    `json:"stored_bytes,omitempty"`
	Seconds      float64   `json:"seconds,omitempty"`
	Note         string    `json:"note,omitempty"`
	Error        string    `json:"error,omitempty"`
	// Job is the id of the job whose run gave the result (new in 0.4.0;
	// left out of a 0.3.0 run's results). Record keeps such results in
	// state-jobs.json, never in state.json.
	Job string `json:"job,omitempty"`
	// Archive is the archive run's own facts (unit ArchiveUnit).
	Archive *ArchiveFacts `json:"archive,omitempty"`
}

// ArchiveUnit is the unit of the results of an archive run.
const ArchiveUnit = "archive"

// ArchiveFacts is the archive object of an archive result (contract
// 4.3): what one run did with one archive.
type ArchiveFacts struct {
	ID          string   `json:"id"`
	Domain      string   `json:"domain"`
	RID         string   `json:"rid"`
	Batches     int      `json:"batches"`
	Added       int      `json:"added"`
	NewContents int      `json:"new_contents"`
	NewBytes    uint64   `json:"new_bytes"`
	Confirmed   int      `json:"confirmed"`
	Gone        int      `json:"gone"`
	BehindBytes int64    `json:"behind_bytes"`
	Warnings    []string `json:"warnings"`
	Removal     Removal  `json:"removal"`
	Alarms      []string `json:"alarms"`
	// ClockSkewSeconds is measured by removal (its clock check); a run
	// that made no such check leaves it out.
	ClockSkewSeconds *int64 `json:"clock_skew_seconds,omitempty"`
}

// The states of Removal.
const (
	RemovalSkipped = "skipped"
	RemovalGrace   = "grace"
	RemovalDone    = "done"
	RemovalStopped = "stopped"
)

// Removal is what an archive run's removal did: Reason only with skipped
// and stopped, Due only with grace. A clean-up's (action cleanup) also
// names its Plan, how many messages the plan named (Planned) and, by
// mailbox, what was planned, removed and left (Mailboxes); an archive
// run's leaves them out.
type Removal struct {
	State        string `json:"state"`
	Reason       string `json:"reason,omitempty"`
	Due          string `json:"due,omitempty"`
	Plan         string `json:"plan,omitempty"`
	Planned      *int   `json:"planned,omitempty"`
	Candidates   int    `json:"candidates"`
	Removed      int    `json:"removed"`
	RemovedBytes uint64 `json:"removed_bytes"`
	Capped       int    `json:"capped"`
	// Mailboxes is set for a clean-up only, one per mailbox the plan
	// named messages of.
	Mailboxes []RemovalMailbox `json:"mailboxes,omitempty"`
}

// RemovalMailbox is one mailbox of a clean-up: the messages its plan
// named, those removed, and those left (Skipped = Planned - Removed)
// with why (Reason, only when Skipped is not 0). Failed, which is not
// printed, is set when they were left because something failed rather
// than because the mailbox changed since the dry run.
type RemovalMailbox struct {
	Login   string `json:"login"`
	Planned int    `json:"planned"`
	Removed int    `json:"removed"`
	Skipped int    `json:"skipped"`
	Reason  string `json:"reason,omitempty"`
	Failed  bool   `json:"-"`
}

// ArchiveStatePrefix starts the state key of an archive result.
const ArchiveStatePrefix = "archive:"

// StateKey is the result's unit key in state.json: the unit, db:<name>
// for a database, archive:<domain> for an archive run (so the archived
// domains of one subscription keep one entry each), or RepositoryKey for
// forget, check and stats.
func (r Result) StateKey() string {
	switch {
	case r.Unit == "":
		return RepositoryKey
	case r.Unit == DBTag && r.Database != "":
		return DBTag + ":" + r.Database
	case r.Unit == ArchiveUnit && r.Archive != nil && r.Archive.Domain != "":
		return ArchiveStatePrefix + r.Archive.Domain
	}
	return r.Unit
}

// Prepare creates the state directories. state_dir and restore/ are 0711
// so that doveadm, running as the mail user, can reach its own staging
// directory; cache/, tmp/ (restic's TMPDIR) and staging/ (the panel
// configuration) are 0700. As
// root, it also creates the restore staging directory in each files root
// (see RestoreStagingName).
func (e Env) Prepare() error {
	for _, d := range []struct {
		p string
		m os.FileMode
	}{
		{e.Cfg.StateDir, 0o711},
		{filepath.Join(e.Cfg.StateDir, "cache"), 0o700},
		{filepath.Join(e.Cfg.StateDir, "tmp"), 0o700},
		{filepath.Join(e.Cfg.StateDir, "restore"), 0o711},
		{e.StagingDir(), 0o700},
		{filepath.Join(e.Cfg.StateDir, "locks"), 0o700},
	} {
		if err := os.MkdirAll(d.p, d.m); err != nil {
			return err
		}
		if err := os.Chmod(d.p, d.m); err != nil {
			return err
		}
	}
	return e.prepareRestoreStaging()
}

// Subscription returns the inventory entry for name. config.ServerName
// stands for the panel configuration's repository, on the default
// destination.
func (e Env) Subscription(name string) (inventory.Subscription, error) {
	if name == config.ServerName {
		return ServerSubscription(), nil
	}
	if s, ok := e.Inv.Find(name); ok {
		return s, nil
	}
	for _, s := range e.Inv.Skipped {
		if s.Name == name && s.Reason != "" {
			return inventory.Subscription{}, fmt.Errorf("subscription %s is not in the inventory: it was left out (%s)", name, s.Reason)
		}
	}
	return inventory.Subscription{}, fmt.Errorf("subscription %s is not in the inventory", name)
}

// DestinationFor returns the subscription's destination (its own when set,
// else the default; in a job's run, the job's) with the repository named
// after the subscription. The key is the subscription's at every
// destination.
func (e Env) DestinationFor(sub inventory.Subscription) (string, config.Destination, error) {
	return e.Cfg.DestinationFor(e.destinationName(sub), sub.Name)
}

// RetentionFor returns the subscription's retention, else the default.
func (e Env) RetentionFor(sub inventory.Subscription) config.Retention {
	if sub.Retention != nil {
		return *sub.Retention
	}
	return e.Cfg.Retention
}

func (e Env) runnerWithKey(sub inventory.Subscription, keyPath string) (restic.Runner, config.Destination, error) {
	_, dst, err := e.DestinationFor(sub)
	if err != nil {
		return restic.Runner{}, dst, err
	}
	env := map[string]string{}
	for k, v := range dst.Env {
		env[k] = v
	}
	for k, v := range e.ExtraEnv {
		env[k] = v
	}
	return restic.Runner{
		Bin: e.Cfg.ResticBin, Repository: dst.Repository, PasswordFile: keyPath, Env: env,
		Host: e.Cfg.ServerID, CacheDir: filepath.Join(e.Cfg.StateDir, "cache"),
		LimitUploadKiB: e.Cfg.LimitUploadKiB, LowPriority: e.Cfg.LowPriority, SftpArgs: dst.SftpArgs,
		TmpDir: filepath.Join(e.Cfg.StateDir, "tmp"),
	}, dst, nil
}

// Runner returns a runner for a subscription that already has a key, and
// refuses a repository recorded as another subscription id's (see
// checkOwner). With jobs in the config it reads the key and the owner
// file under the key lock (lockKey), so a run that makes sub's first key
// at the same time (ensureKey) is never seen half done: a key without
// its owner file yet, or either file still empty. The key lock's holder
// only reads and writes those two files, so the wait is short and is not
// cut by a stop.
func (e Env) Runner(sub inventory.Subscription) (restic.Runner, config.Destination, error) {
	release, err := e.lockKey(context.Background(), sub)
	if err != nil {
		return restic.Runner{}, config.Destination{}, err
	}
	defer release()
	kp, err := keys.Path(e.Cfg.KeysDir, sub.Name)
	if err != nil {
		return restic.Runner{}, config.Destination{}, err
	}
	if err := e.checkOwner(sub); err != nil {
		return restic.Runner{}, config.Destination{}, err
	}
	return e.runnerWithKey(sub, kp)
}

// checkOwner refuses a repository recorded as another id's. When the
// inventory comes from inventory_command, it also refuses an existing
// key without an owner file (from a static inventory without ids, or an
// earlier build): the repository may be an earlier subscription's of the
// same name, so the administrator adopts it once with relical adopt.
// A static inventory keeps the earlier behaviour: the first id to use
// such a repository is recorded as its owner.
func (e Env) checkOwner(sub inventory.Subscription) error {
	dir := e.Cfg.KeysDir
	if err := keys.CheckOwner(dir, sub.Name, sub.ID); err != nil {
		return err
	}
	if len(e.Cfg.InventoryCommand) == 0 || sub.ID == "" {
		return nil
	}
	has, err := keys.HasOwner(dir, sub.Name)
	if err != nil || has {
		return err
	}
	kp, err := keys.Path(dir, sub.Name)
	if errors.Is(err, keys.ErrNoKey) {
		return nil
	}
	if err != nil {
		return err
	}
	return fmt.Errorf("the repository for %s has a key (%s) but no owner file, so it may belong to an earlier subscription of the same name: "+
		"if it is this subscription's (id %q), run relical adopt --subscription %s once to record the id", sub.Name, kp, sub.ID, sub.Name)
}

// openRepo returns a runner for the subscription's repository, creating
// the key and the repository on first use and recording the subscription's
// id as the repository's owner. A missing repository where a copy is
// recorded is refused instead of made again (refuseLostRepository). A
// repository recorded as another id's is refused (see checkOwner). A
// wrong password is an error, never a reason to init.
func (e Env) openRepo(ctx context.Context, sub inventory.Subscription) (restic.Runner, error) {
	kp, err := e.ensureKey(ctx, sub)
	if err != nil {
		return restic.Runner{}, err
	}
	r, _, err := e.runnerWithKey(sub, kp)
	if err != nil {
		return restic.Runner{}, err
	}
	exists, err := r.Exists(ctx)
	if err != nil {
		return restic.Runner{}, err
	}
	if !exists {
		// With jobs, another backup of this repository may be making it
		// right now: one at a time, and look again under the lock.
		release, locked, err := e.lockInit(ctx, sub)
		if err != nil {
			return restic.Runner{}, err
		}
		defer release()
		if locked {
			if exists, err = r.Exists(ctx); err != nil {
				return restic.Runner{}, err
			}
		}
	}
	if !exists {
		if err := e.refuseLostRepository(sub); err != nil {
			return restic.Runner{}, err
		}
		if err := r.Init(ctx); err != nil {
			return restic.Runner{}, err
		}
	}
	return r, nil
}

// ensureKey checks sub's owner (checkOwner), creates its key if it has
// none and records sub's id as the owner, all under the key lock
// (lockKey) when jobs are in the config: runs that back up sub at the
// same time, at one destination or several, then never see the key or
// the owner file half made. The owner is recorded before init, so that a
// failed init does not leave a key without an owner, which checkOwner
// would then refuse.
func (e Env) ensureKey(ctx context.Context, sub inventory.Subscription) (string, error) {
	release, err := e.lockKey(ctx, sub)
	if err != nil {
		return "", err
	}
	defer release()
	if err := e.checkOwner(sub); err != nil {
		return "", err
	}
	kp, _, err := keys.Ensure(e.Cfg.KeysDir, sub.Name)
	if err != nil {
		return "", err
	}
	if err := keys.RecordOwner(e.Cfg.KeysDir, sub.Name, sub.ID); err != nil {
		return "", err
	}
	return kp, nil
}

// refuseLostRepository is openRepo's guard against a missing
// repository at the destination of this run (destinationName): when a
// copy of sub is recorded there, the repository was made and is now lost
// or unreachable (a box emptied, a destination record pointed
// elsewhere), so a new one is not made in its place, which would hide the
// loss. Two records count: any job at that repository that has copied sub
// (jobsCopiedAt), in a job's run and in a 0.3.0 run alike, and, in a job's
// run at sub's 0.3.0 destination, a 0.3.0 backup with a snapshot in
// state.json (copied030At). A record that cannot be read counts as a copy.
// A config without jobs keeps the 0.3.0 path: nothing is consulted.
func (e Env) refuseLostRepository(sub inventory.Subscription) error {
	dest := e.destinationName(sub)
	ids, err := e.jobsCopiedAt(sub, dest)
	if err != nil {
		return fmt.Errorf("the repository for %s at %s is missing and the record of job copies cannot be read (%v), so a job may have copied there; nothing was created",
			sub.Name, dest, err)
	}
	switch len(ids) {
	case 0:
	case 1:
		return fmt.Errorf("the repository for %s at %s is missing although job %s has copied there; nothing was created",
			sub.Name, dest, ids[0])
	default:
		return fmt.Errorf("the repository for %s at %s is missing although jobs %s and %s have copied there; nothing was created",
			sub.Name, dest, strings.Join(ids[:len(ids)-1], ", "), ids[len(ids)-1])
	}
	copied, err := e.copied030At(sub, dest)
	if err != nil {
		return fmt.Errorf("the repository for %s at %s is missing and the record of 0.3.0 backups cannot be read (%v), so a 0.3.0 backup may have copied there; nothing was created",
			sub.Name, dest, err)
	}
	if copied {
		return fmt.Errorf("the repository for %s at %s is missing although a 0.3.0 backup has copied there; nothing was created",
			sub.Name, dest)
	}
	return nil
}

// copied030At is whether, in a job's run whose destination dest is sub's
// own 0.3.0 destination (by name or by repository), state.json records a
// 0.3.0 backup of sub with a snapshot. Outside a job's run, or at another
// repository, it is false without reading state.json. An error when
// state.json cannot be read.
func (e Env) copied030At(sub inventory.Subscription, dest string) (bool, error) {
	if e.Job == nil {
		return false, nil
	}
	own := e.Cfg.DefaultDestination
	if sub.Destination != "" {
		own = sub.Destination
	}
	if !e.sameRepository(dest, own) {
		return false, nil
	}
	st, err := ReadState(e.Cfg.StateDir)
	if err != nil {
		return false, err
	}
	return hasSnapshot(st[sub.Name]), nil
}

// Adopt records the subscription's id as the owner of its existing
// repository, after confirming that the repository opens with the key.
// It is for a key without an owner file, which checkOwner refuses when
// the inventory comes from inventory_command. It never creates a key or
// a repository, and never replaces a recorded owner.
func (e Env) Adopt(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, "", "adopt")
	if sub.ID == "" {
		return failed(res, fmt.Errorf("the inventory gives no id for %s; there is nothing to record", sub.Name))
	}
	kp, err := keys.Path(e.Cfg.KeysDir, sub.Name)
	if err != nil {
		return failed(res, err)
	}
	if err := keys.CheckOwner(e.Cfg.KeysDir, sub.Name, sub.ID); err != nil {
		return failed(res, err)
	}
	if has, err := keys.HasOwner(e.Cfg.KeysDir, sub.Name); err != nil {
		return failed(res, err)
	} else if has {
		res.OK = true
		res.Note = fmt.Sprintf("the repository is already recorded as id %q's", sub.ID)
		return res
	}
	r, _, err := e.runnerWithKey(sub, kp)
	if err != nil {
		return failed(res, err)
	}
	release, err := e.lockRepository(ctx, sub, true)
	if err != nil {
		return failed(res, err)
	}
	defer release()
	exists, err := r.Exists(ctx)
	if err != nil {
		return failed(res, err)
	}
	if !exists {
		return failed(res, fmt.Errorf("the key for %s exists but its repository does not; nothing was recorded", sub.Name))
	}
	releaseKey, err := e.lockKey(ctx, sub)
	if err != nil {
		return failed(res, err)
	}
	defer releaseKey()
	if err := keys.RecordOwner(e.Cfg.KeysDir, sub.Name, sub.ID); err != nil {
		return failed(res, err)
	}
	res.OK = true
	res.Note = fmt.Sprintf("recorded id %q as the repository's owner", sub.ID)
	return res
}

func (e Env) result(sub, unit, action string) Result {
	r := Result{Subscription: sub, Unit: unit, Action: action, Time: e.Now().UTC()}
	if e.Job != nil {
		r.Job = e.Job.ID
	}
	return r
}

func failed(r Result, err error) Result {
	r.Error = err.Error()
	return r
}

// saved fills res from a path backup's outcome. A partial backup (restic
// exit 3: some files could not be read, but the snapshot was saved) is
// OK with a note.
func saved(res Result, sum restic.BackupSummary, err error) Result {
	if err != nil && (restic.ExitCode(err) != restic.ExitPartial || sum.SnapshotID == "") {
		return failed(res, err)
	}
	if err != nil {
		res.Note = "restic could not read some files (they may have changed, vanished or be unreadable); the snapshot was saved: " + err.Error()
	}
	res.OK = true
	res.Snapshot = sum.SnapshotID
	res.FilesNew = sum.FilesNew
	res.DataAdded = sum.DataAddedPacked
	res.Seconds = sum.TotalDuration
	return res
}

// GlobEscape escapes s for a restic --include or --exclude pattern, so that
// a literal \, *, ? or [ in a path matches itself (restic.GlobEscape, which
// the archive's include files use too).
func GlobEscape(s string) string { return restic.GlobEscape(s) }

// unitOrder is the order in which a subscription's units run.
var unitOrder = []string{MailTag, FilesTag, DBTag}

// hasUnits reports whether the subscription has any unit to back up.
// The panel configuration's repository always has.
func hasUnits(sub inventory.Subscription) bool {
	if sub.Name == config.ServerName {
		return true
	}
	for _, u := range unitOrder {
		if sub.Has(u) {
			return true
		}
	}
	return false
}

const noUnits = "the subscription has none of the features mail, files or db; nothing to do"

// BackupSubscription backs up the subscription's units in order (mail,
// files, db), each only when it is among the subscription's features (in
// a job's run, among the job's sources). unit, when not empty, restricts
// the run to that unit.
//
// config.ServerName backs up the server's units instead (BackupServer).
func (e Env) BackupSubscription(ctx context.Context, sub inventory.Subscription, unit string) []Result {
	if sub.Name == config.ServerName {
		return e.BackupServer(ctx, unit)
	}
	if unit != "" && !e.has(sub, unit) {
		res := e.result(sub.Name, unit, "backup")
		res.OK = true
		res.Note = unit + " is not among the subscription's features; nothing to back up"
		return []Result{res}
	}
	if unit == "" && !e.hasAny(sub) {
		res := e.result(sub.Name, "", "backup")
		res.OK = true
		res.Note = noUnits
		return []Result{res}
	}
	// Shared: the backups of other jobs (and the 0.3.0 run) of this
	// repository go on beside it; a forget, prune or check waits.
	release, err := e.lockRepository(ctx, sub, false)
	if err != nil {
		return e.notTried(sub, unit)(err.Error())
	}
	defer release()
	var out []Result
	for _, u := range unitOrder {
		if (unit != "" && u != unit) || !e.has(sub, u) {
			continue
		}
		if ctx.Err() != nil {
			break
		}
		switch u {
		case MailTag:
			out = append(out, e.BackupMail(ctx, sub))
		case FilesTag:
			out = append(out, e.BackupFiles(ctx, sub))
		case DBTag:
			out = append(out, e.BackupDatabases(ctx, sub)...)
		}
	}
	return out
}

// BackupAll backs up every subscription in inventory order, then the
// server (the panel configuration, last), then records the stored size of
// every repository that received a snapshot. unit, when not empty,
// restricts the run to that unit.
func (e Env) BackupAll(ctx context.Context, unit string) []Result {
	results := []Result{}
	var touched []inventory.Subscription
	for _, s := range e.Inv.Subscriptions {
		if ctx.Err() != nil {
			return results
		}
		if unit == PanelConfigTag {
			break
		}
		rs := e.guarded(s, func() []Result { return e.BackupSubscription(ctx, s, unit) }, e.notTried(s, unit))
		e.progress(rs)
		results = append(results, rs...)
		for _, r := range rs {
			if r.Snapshot != "" {
				touched = append(touched, s)
				break
			}
		}
	}
	if ctx.Err() != nil {
		return results
	}
	var rs []Result
	if (unit == "" || unit == PanelConfigTag) && e.Inv.Server.Has(PanelConfigTag) {
		rs = e.guarded(ServerSubscription(), func() []Result { return e.runServer(ctx, unit) }, e.notTried(ServerSubscription(), PanelConfigTag))
	} else {
		rs = e.runServer(ctx, unit)
	}
	e.progress(rs)
	results = append(results, rs...)
	for _, r := range rs {
		if r.Snapshot != "" {
			touched = append(touched, ServerSubscription())
			break
		}
	}
	for _, s := range touched {
		if ctx.Err() != nil {
			break
		}
		st := e.Stats(ctx, s)
		e.progress([]Result{st})
		results = append(results, st)
	}
	return results
}

// notTried gives sub's backup results when the breaker has given up on
// its destination: one failed result per unit the backup would have run.
func (e Env) notTried(sub inventory.Subscription, unit string) func(msg string) []Result {
	return func(msg string) []Result {
		var out []Result
		for _, u := range e.plannedUnits(sub, unit) {
			r := e.result(sub.Name, u[0], "backup")
			r.Database = u[1]
			out = append(out, failed(r, errors.New(msg)))
		}
		return out
	}
}

// runServer runs the server's own units after every subscription in
// BackupAll: panel-config, when the inventory's server lists it. When
// --unit panel-config was asked for and the server does not list it, the
// result says so.
func (e Env) runServer(ctx context.Context, unit string) []Result {
	switch {
	case unit != "" && unit != PanelConfigTag:
		return nil
	case unit == "" && !e.Inv.Server.Has(PanelConfigTag):
		return nil
	}
	return e.BackupServer(ctx, PanelConfigTag)
}

// Stats records the bytes the subscription's repository stores. A failed
// stats call is a note, never a failure: the result is OK and keeps the
// size from the last successful call, if any.
func (e Env) Stats(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, "", "stats")
	res.OK = true
	r, _, err := e.Runner(sub)
	var n uint64
	if err == nil {
		n, err = r.Stats(ctx)
	}
	if err == nil {
		res.StoredBytes = n
		return res
	}
	res.Note = "repository size not updated: " + err.Error()
	if st, rerr := ReadState(e.Cfg.StateDir); rerr == nil {
		if prev, ok := st[sub.Name][RepositoryKey]["stats"]; ok && prev.StoredBytes > 0 {
			res.StoredBytes = prev.StoredBytes
			res.Note += "; stored_bytes is from " + prev.Time.Format(time.RFC3339)
		}
	}
	return res
}

// NoUnitsRetentionNote is the note of a forget for a subscription that
// has no unit left but whose repository has a key: its existing
// snapshots are still thinned to its retention.
const NoUnitsRetentionNote = "no backup unit; retention still applies to existing snapshots"

// Forget applies the subscription's retention to every tag group of its
// repository (one call per repository) and prunes when prune is local.
// A subscription without units is forgotten too once its key exists and
// its repository does (a subscription that became archive-only keeps old
// mail snapshots, which are thinned to its retention); without a key, or
// without a repository at its destination while a job covers it at
// another and only a job's run can have given it its key
// (missingRepository), there is nothing to forget. The keep-daily, keep-weekly and keep-monthly rules count the
// last days, weeks and months that have a snapshot, not time back from
// now, so once no new snapshots arrive the newest of them are kept and
// never age out entirely.
func (e Env) Forget(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, "", "forget")
	note := ""
	if !hasUnits(sub) {
		if _, err := keys.Path(e.Cfg.KeysDir, sub.Name); errors.Is(err, keys.ErrNoKey) {
			res.OK = true
			res.Note = noUnits
			return res
		}
		note = NoUnitsRetentionNote
	}
	r, dst, err := e.Runner(sub)
	if err != nil {
		return e.noRepository(res, sub, err)
	}
	if dst.Prune == "remote" {
		// The destination host must group and keep exactly as a local
		// forget would; restic's default grouping (host, paths) differs.
		res.OK = true
		repo, _ := config.RedactRepository(dst.Repository)
		res.Note = fmt.Sprintf("pruning runs on the destination host (prune: remote); it must run, for the repository %s: restic %s",
			repo, strings.Join(restic.ForgetArgs(GroupBy, e.RetentionFor(sub), true), " "))
		if note != "" {
			res.Note = note + "; " + res.Note
		}
		return res
	}
	// Exclusive: no backup of a job writes to the repository meanwhile.
	release, err := e.lockRepository(ctx, sub, true)
	if err != nil {
		return failed(res, err)
	}
	defer release()
	// A restic killed mid-run (SIGKILL, OOM, power loss) leaves a stale lock
	// that would make forget --prune and check fail until it is removed.
	if err := r.Unlock(ctx); err != nil {
		return e.missingRepository(res, sub, err)
	}
	if err := r.Forget(ctx, GroupBy, e.RetentionFor(sub), true); err != nil {
		return failed(res, err)
	}
	res.OK = true
	res.Note = note
	return res
}

// noRepository turns Runner's error for forget and check into the result:
// a repository without a key has never been backed up into (a db-only
// subscription without databases, or one not yet backed up), which is a
// note. Any other error, such as a key readable by others or a repository
// recorded as another id's, fails.
func (e Env) noRepository(res Result, sub inventory.Subscription, err error) Result {
	if !errors.Is(err, keys.ErrNoKey) {
		return failed(res, err)
	}
	if oerr := keys.CheckOwner(e.Cfg.KeysDir, sub.Name, sub.ID); oerr != nil {
		return failed(res, oerr)
	}
	// An owner file is written before the repository is created, so with
	// one the repository may exist and its key is what is missing.
	if has, oerr := keys.HasOwner(e.Cfg.KeysDir, sub.Name); oerr != nil || has {
		if oerr == nil {
			oerr = fmt.Errorf("the key for %s is missing but its owner file exists, so its repository may exist and cannot be opened: %w", sub.Name, err)
		}
		return failed(res, oerr)
	}
	res.OK = true
	res.Note = NoRepositoryNote
	return res
}

// missingRepository turns the error of the unlock that starts forget and
// check into the result. Any error fails, as in 0.3.0, with one
// exception: restic's exit 10 (the repository does not exist) for a
// subscription that only a job's run can have given a key
// (onlyAJobGaveItsKey) is the note JobDestinationNote. A job's run gives
// a key to every subscription it covers, also one outside the 0.3.0
// scope, while its repository is made only at the job's destination, so
// for that subscription a key does not mean a repository at its own
// destination. restic creates nothing on that exit. A config without
// jobs, and every other subscription, keeps the 0.3.0 failure: a
// repository missing behind its key is lost or unreachable.
func (e Env) missingRepository(res Result, sub inventory.Subscription, err error) Result {
	if restic.ExitCode(err) != restic.ExitNoRepository || !e.onlyAJobGaveItsKey(sub) {
		return failed(res, err)
	}
	res.OK = true
	res.Note = JobDestinationNote
	return res
}

// onlyAJobGaveItsKey is whether sub's key can only have come from a
// job's run: a job of the config covers it at another destination
// (coveredElsewhere), 0.3.0 does not cover it now (no feature, no
// archive) and state.json holds no entry at all for it (any unit, any
// action: a later failed result overwrites one that held a snapshot). An
// unreadable state.json counts as holding entries.
func (e Env) onlyAJobGaveItsKey(sub inventory.Subscription) bool {
	if len(sub.Features) > 0 || sub.Archive != nil || !e.coveredElsewhere(sub) {
		return false
	}
	st, err := ReadState(e.Cfg.StateDir)
	if err != nil {
		return false
	}
	return len(st[sub.Name]) == 0
}

// coveredElsewhere is whether a job of the config covers sub and writes
// to a destination other than sub's own (by name and by repository).
func (e Env) coveredElsewhere(sub inventory.Subscription) bool {
	own := e.Cfg.DefaultDestination
	if sub.Destination != "" {
		own = sub.Destination
	}
	for _, j := range e.Cfg.Jobs {
		if _, ok := sub.Job(j.ID); !ok || j.Destination == own {
			continue
		}
		if e.Cfg.Destinations[j.Destination].Repository != e.Cfg.Destinations[own].Repository {
			return true
		}
	}
	return false
}

// JobDestinationNote is the note of the 0.3.0 forget and check for a
// subscription whose repository is missing at its own destination while
// a job covers it at another, and which 0.3.0 neither covers nor has
// recorded (onlyAJobGaveItsKey).
const JobDestinationNote = "no repository at this destination; this subscription's copies are at its job's destination"

const NoRepositoryNote = "no repository yet (nothing has been backed up)"

func (e Env) Check(ctx context.Context, sub inventory.Subscription, subset string) Result {
	res := e.result(sub.Name, "", "check")
	if !hasUnits(sub) {
		res.OK = true
		res.Note = noUnits
		return res
	}
	r, _, err := e.Runner(sub)
	if err != nil {
		return e.noRepository(res, sub, err)
	}
	// Exclusive, as restic's check locks the repository.
	release, err := e.lockRepository(ctx, sub, true)
	if err != nil {
		return failed(res, err)
	}
	defer release()
	if err := r.Unlock(ctx); err != nil {
		return e.missingRepository(res, sub, err)
	}
	if err := r.Check(ctx, subset); err != nil {
		return failed(res, err)
	}
	res.OK = true
	return res
}

// ErrLocked is Lock's error when another run holds relical.lock.
var ErrLocked = errors.New("another relical run holds the lock")

// Lock takes an exclusive, non-blocking lock so that runs never overlap.
func Lock(stateDir string) (func(), error) {
	f, err := os.OpenFile(filepath.Join(stateDir, "relical.lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		f.Close()
		return nil, ErrLocked
	}
	return func() {
		syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
		f.Close()
	}, nil
}

// LockPoll is how often LockWait tries the run lock again; a variable so
// that tests can shorten it.
var LockPoll = 10 * time.Second

// LockWait takes the run lock like Lock, waiting up to max for another run
// to release it, or until ctx is cancelled.
func LockWait(ctx context.Context, stateDir string, max time.Duration) (func(), error) {
	deadline := time.Now().Add(max)
	for {
		unlock, err := Lock(stateDir)
		if err == nil || time.Now().Add(LockPoll).After(deadline) {
			if err != nil {
				err = fmt.Errorf("%w (waited %s)", err, max)
			}
			return unlock, err
		}
		select {
		case <-ctx.Done():
			return nil, fmt.Errorf("%w (stopped waiting: %v)", err, ctx.Err())
		case <-time.After(LockPoll):
		}
	}
}

// State is state.json: subscription -> unit key (see Result.StateKey) ->
// action -> the last result.
type State map[string]map[string]map[string]Result

// ReadState reads state.json. Entries in an older shape (subscription ->
// action -> result, from before units) are dropped.
func ReadState(stateDir string) (State, error) {
	st := State{}
	b, err := os.ReadFile(filepath.Join(stateDir, "state.json"))
	if errors.Is(err, fs.ErrNotExist) {
		return st, nil
	}
	if err != nil {
		return nil, err
	}
	var raw map[string]map[string]json.RawMessage
	if err := json.Unmarshal(b, &raw); err != nil {
		return nil, fmt.Errorf("state.json: %w", err)
	}
	for sub, units := range raw {
		for unit, v := range units {
			var actions map[string]Result
			if json.Unmarshal(v, &actions) != nil {
				continue
			}
			if st[sub] == nil {
				st[sub] = map[string]map[string]Result{}
			}
			st[sub][unit] = actions
		}
	}
	return st, nil
}

// Record merges results into state.json, written atomically: results of
// a job's run (Job set) into state-jobs.json instead (JobState), so
// state.json keeps its 0.3.0 shape and a run without jobs writes it
// exactly as 0.3.0 did. The reads, the merges and the writes run under
// state.lock (LockState), so two processes recording at the same time
// never drop each other's results. Record is the only writer of both
// files.
func (e Env) Record(results []Result) error {
	unlock, err := LockState(e.Cfg.StateDir, StateLockWait)
	if err != nil {
		return err
	}
	defer unlock()
	var plain, jobs []Result
	for _, r := range results {
		if r.Job != "" {
			jobs = append(jobs, r)
		} else {
			plain = append(plain, r)
		}
	}
	if len(jobs) > 0 {
		if err := e.recordJobs(jobs); err != nil {
			return err
		}
		if len(plain) == 0 {
			return nil
		}
	}
	st, err := ReadState(e.Cfg.StateDir)
	if err != nil {
		return err
	}
	st.merge(plain)
	return writeAtomic(e.Cfg.StateDir, "state.json", st)
}
