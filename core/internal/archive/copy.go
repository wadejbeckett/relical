package archive

// copy.go is the archive copy of one archived domain (plan 5.1 steps 1-10
// and 12-15): open or create the archive, check its repository, reconcile,
// commit the run's start, then per mailbox list the folders, merge-join
// each changed folder's listing with the index, hash and stage what is new
// (stage.go, listing.go), and write the batches: manifest, restic backup,
// one index transaction per batch. Nothing is recorded as archived before
// restic returned a snapshot for it. Confirmation (5.2, confirm.go) and
// reconcile (5.6, reconcile.go) come in through Confirmer and Reconciler.

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Run is one archive run in progress under the archive's run.lock: what
// reconcile and confirmation (task C13) work with. RID and Rseq are empty
// while Reconcile runs, which comes before the run's start is committed
// (plan 5.1 steps 3 and 3a).
type Run struct {
	AID     string
	Binding string
	Paths   Paths
	Index   *index.Writer
	Repo    restic.ArchiveRepo
	Owner   keys.Owner
	// Stage is the stage directory every snapshot of the archive backs up.
	Stage string
	RID   string
	Rseq  uint32
	Now   func() time.Time
	// Created is set when this run created the archive.
	Created bool

	// readBack is the run's read-back of the repository through a fresh
	// cache (contract A10), opened by the first read that needs it and
	// closed when the run ends.
	readBack *restic.ReadBack
	hooks    *copyHooks
}

// ReadBack returns the run's read-back of the archive repository, opening
// it on first use: one per run, so the run downloads the repository's
// index once for every confirmation and recovery it makes.
func (r *Run) ReadBack() (*restic.ReadBack, error) {
	if r.readBack == nil {
		rb, err := r.Repo.ReadBack()
		if err != nil {
			return nil, err
		}
		r.readBack = rb
	}
	return r.readBack, nil
}

// closeReadBack closes the run's read-back, removing its cache.
func (r *Run) closeReadBack() error {
	if r.readBack == nil {
		return nil
	}
	err := r.readBack.Close()
	r.readBack = nil
	return err
}

// Reconciled is what reconcile found. Failures fail the run while copying
// goes on (a rollback, plan 5.6 step 5); Warnings and Alarms (the ids it
// raised) go into the result. CleanListing is set only when the
// repository's snapshot list was read completely (5.6 step 2): removal
// runs after a clean listing only. Confirmed counts the contents that
// reconcile read back and confirmed (step 4, pending batches of earlier
// runs). Stops end the run before anything is staged: a snapshot a
// stopped run of this index left could not be read, and copying on would
// archive its messages a second time.
type Reconciled struct {
	Warnings     []string
	Failures     []string
	Stops        []string
	Alarms       []string
	CleanListing bool
	Confirmed    int
}

// Reconciler is plan 5.6 steps 2-6 (RepositoryReconciler; step 7, the
// stage's clean-up, is the copy's own, right after it): it runs before
// anything is written, after the repository's identity was checked (step
// 1). An error stops the archive's run.
type Reconciler interface {
	Reconcile(ctx context.Context, r *Run) (Reconciled, error)
}

// Committed is a batch whose snapshot restic wrote and the index recorded
// (5.1 step 10), for its confirmation.
type Committed struct {
	Snapshot index.SnapID
	Number   uint32
	Kind     index.Kind
	// Contents is how many content lines the manifest has.
	Contents int
	// Manifest is the sum of the manifest.jsonl backed up; Checkpoint that
	// of checkpoint.jsonl for a checkpoint snapshot.
	Manifest   manifest.Sum
	Checkpoint *manifest.Sum
	// ErrorPaths are the stage paths (relative to the stage) restic named
	// in the error messages of an exit-3 backup.
	ErrorPaths []string
}

// Confirmed is what a confirmation found: how many contents it confirmed,
// and the alarms it raised and its warnings.
type Confirmed struct {
	Contents int
	Alarms   []string
	Warnings []string
}

// Confirmer is plan 5.2 (ReadBackConfirmer), called after each batch's
// commit and before its stage entries are unlinked. A read-back that
// fails is its own business (pend stays, the next run confirms); an error
// stops the run.
type Confirmer interface {
	Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error)
}

// CopyEnv is what the copy needs from its process.
type CopyEnv struct {
	Paths Paths
	// Archive is the configuration's archive block (stage directory,
	// batch limits, budget, checkpoints).
	Archive          config.Archive
	ServerID         string
	MailFolderPrefix string
	// Version is the Relical version written into manifest headers.
	Version   string
	Doveadm   *dovecot.Client
	Mailboxes func(domain string) ([]locator.Mailbox, error)
	// RepoFor opens archive aid's repository with its key file, from the
	// archive's destination.Target.
	RepoFor    func(aid, keyFile string) (restic.ArchiveRepo, error)
	Reconciler Reconciler
	Confirmer  Confirmer
	Now        func() time.Time
	// Deadline is the process time limit: no new batch is started after
	// it. Zero is none.
	Deadline time.Time
	// FreeSpace is the free space of the file system holding path; nil
	// reads it with statfs.
	FreeSpace func(path string) (uint64, error)
	// LockWait is how long Copy waits for an existing archive's
	// run.lock: 0 (archive --due) tries once and skips a busy archive.
	LockWait time.Duration
	// After, when set, runs at the end of the archive's run while Copy
	// still holds its run.lock (the weekly check, the run's watch file;
	// removal's decision in the result), with the run's result to add
	// to.
	After func(ctx context.Context, lock *RunLock, res *CopyResult)
	// Remove, when set, is removal (plan 5.3): Copy calls it at the end of
	// a run that copied without a failure, before the run's end is
	// recorded, and keeps what it returns in CopyResult.Removal.
	Remove func(ctx context.Context, x *Removing) job.Removal
	// BudgetPlan, when set (a clean-up, plan 5.4: the plan's id), lifts
	// the run's budget of new bytes for the messages the plan names
	// (same folder GUID, UIDVALIDITY, UID and message GUID), so the
	// clean-up archives everything its plan may remove; all other mail,
	// of the plan's mailboxes or not, still stops at the budget and
	// waits for the next run.
	BudgetPlan string

	hooks *copyHooks
}

// copyHooks are points tests stop at.
type copyHooks struct {
	beforeRead   func(name string)
	afterHash    func(name string)
	beforeBackup func(stage string)
	afterBackup  func()
	retryDelay   time.Duration
	// scan is told how many GUIDs each scan of a folder looks for.
	scan func(guids int)
	// recoveryWrite is called after each durable write of the recovery
	// of a lost snapshot (5.6 step 6).
	recoveryWrite func()
	// importCommit, when set, records an imported orphan in place of the
	// index's CommitBatch (5.6 step 3).
	importCommit func(index.Batch) (uint32, error)
}

// CopyDomain is the archived domain to copy, from a validated inventory
// loaded in this process, with the destination its archive is written to.
type CopyDomain struct {
	Subscription     inventory.Subscription
	Domain           inventory.ArchiveDomain
	Destination      string
	DestinationOwner string
}

// CopyResult is the outcome of one archive's run.
type CopyResult struct {
	AID          string
	Domain       string
	Binding      string
	Subscription string
	RID          string
	// Created is set when the run created the archive.
	Created bool
	// KeyCreated is set when this process made the archive's key, also
	// when the creation then failed (its owner file and key are kept for
	// the next run), and when the run completed a creation an earlier
	// process stopped: the key escrow is due at the end of the process
	// (plan 5.8).
	KeyCreated bool
	// Skipped says why nothing was done (a precondition). Busy is set
	// when the archive's run.lock was held, Inactive when the domain or
	// the archive is not active: under `archive --due` only those two are
	// no failure.
	Skipped  string
	Busy     bool
	Inactive bool
	// Failures say why the run failed; Interrupted is set when it was
	// stopped (SIGTERM).
	Failures    []string
	Interrupted bool
	// Snapshot is the newest snapshot the run wrote.
	Snapshot    string
	Batches     int
	Added       int
	NewContents int
	NewBytes    uint64
	Confirmed   int
	Gone        int
	BehindBytes int64
	Warnings    []string
	Alarms      []string
	// Behind is set when the budget, the time limit or a full mail file
	// system left listed mail for the next run.
	Behind string
	// Removal is what removal did, when Copy ran it (CopyEnv.Remove);
	// ClockSkewSeconds is the skew its clock check measured.
	Removal          *job.Removal
	ClockSkewSeconds *int64
}

// OK reports whether the run did what it set out to.
func (r *CopyResult) OK() bool { return len(r.Failures) == 0 && !r.Interrupted }

func (r *CopyResult) fail(err error) { r.Failures = append(r.Failures, err.Error()) }

func (r *CopyResult) warn(format string, a ...any) {
	r.Warnings = append(r.Warnings, fmt.Sprintf(format, a...))
}

// minStateFree is the least free space on the state file system (5.1).
const minStateFree = 2 << 30

// fetchRetryDelay is the wait before a fetch that met vanished messages is
// repeated (5.1 step 6).
const fetchRetryDelay = 5 * time.Second

// checkpointMaxAge: a checkpoint at least once a week when anything
// changed (3.6).
const checkpointMaxAge = 7 * 24 * time.Hour

func (e *CopyEnv) now() time.Time {
	if e.Now != nil {
		return e.Now()
	}
	return time.Now()
}

func (e *CopyEnv) check() error {
	switch {
	case e.Doveadm == nil, e.Mailboxes == nil, e.RepoFor == nil:
		return errors.New("the archive copy needs doveadm, the mailbox locator and the repository")
	case e.Reconciler == nil, e.Confirmer == nil:
		return errors.New("the archive copy needs reconcile and confirmation")
	case e.ServerID == "", e.Version == "":
		return errors.New("the archive copy needs the server id and the version")
	case e.Archive.BatchMaxBytes <= 0, e.Archive.BatchMaxContents <= 0, e.Archive.RunBudgetBytes <= 0, e.Archive.CheckpointEveryBatches <= 0:
		return errors.New("the archive copy needs the batch limits, the run budget and the checkpoint interval")
	}
	return nil
}

func statfsFree(path string) (uint64, error) {
	var st unix.Statfs_t
	if err := unix.Statfs(path, &st); err != nil {
		return 0, err
	}
	return st.Bavail * uint64(st.Bsize), nil
}

// newRID is a run id: r, the UTC time, - and 6 random hex digits (3.2).
func newRID(now time.Time) (string, error) {
	b := make([]byte, 3)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "r" + now.UTC().Format("20060102T150405Z") + "-" + hex.EncodeToString(b), nil
}

// Copy runs the archive copy of one archived domain (plan 5.1). The domain
// must be listed active; the archive is found by its binding (the
// domain's GUID) or created, its run.lock taken without waiting (a busy
// archive is skipped), and it must be active. Lifecycle transitions are
// not evaluated here (Evaluate, under `archive --due`).
func Copy(ctx context.Context, env CopyEnv, d CopyDomain) CopyResult {
	res := CopyResult{Domain: d.Domain.Name, Binding: d.Domain.GUID, Subscription: d.Subscription.Name,
		Warnings: []string{}, Alarms: []string{}}
	if err := env.check(); err != nil {
		res.fail(err)
		return res
	}
	if d.Domain.State != "active" {
		res.Skipped, res.Inactive = "the domain is "+d.Domain.State+" in the inventory", true
		return res
	}
	now := env.now()
	owner, found, err := Locate(env.Paths, d.Domain.GUID)
	var dup *DuplicateBindingError
	if errors.As(err, &dup) {
		if _, lerr := RecordDuplicate(env.Paths, dup, now); lerr != nil {
			res.fail(lerr)
		}
		res.fail(err)
		return res
	}
	if err != nil {
		res.fail(err)
		return res
	}
	var lock *RunLock
	var createdID string
	if !found {
		repoFor := func(aid, key string) (Repo, error) {
			r, err := env.RepoFor(aid, key)
			if err != nil {
				return nil, err
			}
			return r, nil
		}
		cr, err := Create(ctx, env.Paths, SpecFor(d.Subscription, d.Domain, d.Destination, d.DestinationOwner, env.ServerID), repoFor, now)
		var kf *KeyMadeError
		if errors.As(err, &kf) {
			res.AID, res.KeyCreated = kf.AID, true
		}
		if err != nil {
			res.fail(err)
			return res
		}
		owner, lock, createdID, res.Created, res.KeyCreated = cr.Owner, cr.Lock, cr.RepoID, true, true
	} else {
		lock, err = LockRun(env.Paths, owner.AID, env.LockWait)
		if errors.Is(err, ErrBusy) {
			res.AID = owner.AID
			res.Skipped, res.Busy = "busy: another relical process holds the archive's run.lock", true
			return res
		}
		if err != nil {
			res.AID = owner.AID
			res.fail(err)
			return res
		}
	}
	defer lock.Release()
	res.AID = owner.AID
	c := &copier{env: &env, d: d, res: &res, aid: owner.AID, owner: owner, lock: lock, createdID: createdID,
		w: index.NewWriter(env.Paths.Index(owner.AID)), buf: make([]byte, 1<<20), listedMbx: map[uint32]locator.Mailbox{},
		unlisted: map[string]string{}, liveLogins: map[string]bool{}}
	c.run(ctx)
	if env.After != nil {
		env.After(ctx, lock, &res)
	}
	return res
}

// copier is one run of one archive.
type copier struct {
	env       *CopyEnv
	d         CopyDomain
	res       *CopyResult
	aid       string
	owner     keys.Owner
	lock      *RunLock
	createdID string
	w         *index.Writer
	repo      restic.ArchiveRepo
	r         *Run
	st        *stage
	meta      index.Meta
	spool     *spoolDir
	buf       []byte

	batch    *batch
	batchN   int
	lastSnap string
	runBytes uint64
	// stopped says why staging stopped before the queue was empty
	// (budget, time limit, full mail file system); empty while it goes on.
	stopped string
	// timeUp is set once the time limit passed: no further folder is
	// listed and no new batch begun.
	timeUp bool
	// complete is false once anything of the domain was not listed or
	// staged this run.
	complete bool
	// full is false once a folder was not fetched in full.
	full      bool
	forceFull bool
	// mailboxSkipped is set once a mailbox of the domain could not be
	// listed.
	mailboxSkipped bool
	behind         int64
	exempt         map[string]string // folder GUID -> restore id
	// journal is the removal journal a crash left, until a listing of its
	// folder resolves it.
	journal *index.Journal
	// runFolders is the mailbox number of each folder GUID listed this
	// run, so that a folder copied into another mailbox with Dovecot's
	// files is never declared twice.
	runFolders map[index.GUID]uint32
	// listedMbx are the mailboxes this run listed whole (every folder
	// fetched or validly skipped), by archive mailbox number, with the
	// login and Maildir the listing checked; curMbx is the mailbox being
	// listed. Removal acts on these only (plan 5.3 R0.5).
	listedMbx map[uint32]locator.Mailbox
	curMbx    uint32
	// unlisted says, by login, why a mailbox of the domain was not
	// listed whole this run; liveLogins are the logins of every mailbox
	// the domain has now, listed or not (a clean-up names its planned
	// mailboxes the run left out).
	unlisted   map[string]string
	liveLogins map[string]bool
	// removed counts the instances removal recorded gone this run, which
	// the run's gone count leaves out.
	removed int
}

// batch is the open batch: its manifest is spooled beside the stage, its
// contents linked into the stage.
type batch struct {
	n        int
	w        *manifest.Writer
	created  time.Time
	lines    int
	contents int
	bytes    uint64
	shas     map[string]bool
	states   []index.FolderState
	// clearJournal is the job of the removal journal this batch's lines
	// resolve.
	clearJournal string
	// dropSpool is set when the batch carries the spooled removal lines:
	// the spool is removed once the batch is recorded.
	dropSpool bool
}

func (c *copier) failed() bool { return len(c.res.Failures) > 0 }

func (c *copier) run(ctx context.Context) {
	m, err := readMeta(c.w)
	if errors.Is(err, index.ErrMissing) {
		if !c.rebuildMissing(ctx) {
			return
		}
		m, err = readMeta(c.w)
	}
	if err != nil {
		c.res.fail(fmt.Errorf("archive %s: %w", c.aid, err))
		return
	}
	c.meta = m
	if m.Binding != c.d.Domain.GUID {
		c.res.fail(fmt.Errorf("archive %s: its index is bound to %s, not to the domain GUID %s", c.aid, m.Binding, c.d.Domain.GUID))
		return
	}
	if m.State != StateActive {
		c.res.Skipped, c.res.Inactive = "the archive is "+stateName(m), true
		return
	}
	free := c.env.FreeSpace
	if free == nil {
		free = statfsFree
	}
	need := uint64(minStateFree)
	if st, err := os.Stat(c.env.Paths.Index(c.aid)); err == nil && uint64(2*st.Size()) > need {
		need = uint64(2 * st.Size())
	}
	if n, err := free(c.env.Paths.Dir(c.aid)); err != nil {
		c.res.fail(fmt.Errorf("archive %s: the free space of the state file system: %w", c.aid, err))
		return
	} else if n < need {
		c.res.Skipped = fmt.Sprintf("the state file system has %d bytes free, the archive needs %d", n, need)
		return
	}
	key, err := keys.ArchiveKeyPath(c.env.Paths.Keys, c.aid)
	if err != nil {
		c.res.fail(err)
		return
	}
	if c.repo, err = c.env.RepoFor(c.aid, key); err != nil {
		c.res.fail(err)
		return
	}
	if !c.identity(ctx) {
		return
	}
	now := c.env.now()
	if _, err := NoteHost(c.env.Paths, c.lock, c.env.ServerID, now); err != nil {
		c.res.fail(err)
		return
	}
	if c.owner, err = keys.ReadOwner(c.env.Paths.Keys, c.aid); err != nil {
		c.res.fail(err)
		return
	}
	if err := c.repo.Unlock(ctx); err != nil {
		c.endEarly(ctx, fmt.Errorf("restic unlock: %w", err))
		return
	}
	if c.st, err = openStage(c.env.Archive.StageDir, c.aid); err != nil {
		c.res.fail(err)
		return
	}
	defer c.st.close()
	c.r = &Run{AID: c.aid, Binding: c.d.Domain.GUID, Paths: c.env.Paths, Index: c.w, Repo: c.repo, Owner: c.owner,
		Stage: c.st.path, Now: c.env.now, Created: c.res.Created, hooks: c.env.hooks}
	defer func() {
		if err := c.r.closeReadBack(); err != nil {
			c.res.warn("the read-back's cache could not be removed: %v", err)
		}
	}()
	rec, err := c.env.Reconciler.Reconcile(ctx, c.r)
	if err != nil {
		c.endEarly(ctx, fmt.Errorf("reconcile: %w", err))
		return
	}
	c.res.Warnings = append(c.res.Warnings, rec.Warnings...)
	c.res.Failures = append(c.res.Failures, rec.Failures...)
	c.res.Alarms = append(c.res.Alarms, rec.Alarms...)
	c.res.Confirmed += rec.Confirmed
	if len(rec.Stops) > 0 {
		c.endEarly(ctx, fmt.Errorf("reconcile: %s", strings.Join(rec.Stops, "; ")))
		return
	}
	if c.meta, err = readMeta(c.w); err != nil {
		c.res.fail(err)
		return
	}
	if err := c.st.clean(); err != nil {
		c.res.fail(err)
		return
	}
	if c.spool, err = openSpool(spoolPath(c.env.Paths, c.aid)); err != nil {
		c.res.fail(err)
		return
	}
	defer c.spool.close()
	start := c.env.now()
	rid, err := newRID(start)
	if err != nil {
		c.res.fail(err)
		return
	}
	// 5.1 step 3a: the run's row is committed before its first backup, so
	// a snapshot a kill leaves carries a run id this index started.
	rseq, err := c.w.StartRun(rid, start.Unix())
	if err != nil {
		c.res.fail(err)
		return
	}
	c.r.RID, c.r.Rseq, c.res.RID = rid, rseq, rid
	c.complete, c.full, c.forceFull = true, true, c.meta.FullListingNeeded
	err = c.view(func(r *index.ReadTx) error {
		var last uint32
		if err := r.ForEachSnapshot(func(s index.Snapshot) error {
			if s.N > last {
				last, c.lastSnap = s.N, s.ID.String()
			}
			return nil
		}); err != nil {
			return err
		}
		// Copy and removal run one after the other under run.lock, so a
		// journal seen here is one a crash left (5.3, crash and restart).
		j, err := r.Journal()
		c.journal = j
		return err
	})
	if err == nil {
		err = c.staleJournal()
	}
	if err == nil {
		// Removal lines a stopped removal left in its spool go into this
		// run's first batch.
		err = c.carrySpool()
	}
	if err == nil {
		c.exempt = c.readExempt()
		err = c.mailboxes(ctx)
	}
	if err == nil {
		err = c.closeBatch(ctx)
	}
	if err == nil {
		err = c.checkpoint(ctx)
	}
	if err == nil && c.env.Remove != nil && ctx.Err() == nil && !c.failed() {
		removal := c.env.Remove(ctx, &Removing{c: c})
		c.res.Removal = &removal
	}
	if err != nil {
		c.complete = false
		c.fatal(ctx, err)
	}
	if c.batch != nil {
		c.batch.w.Abort()
		c.batch = nil
	}
	if err := c.st.clean(); err != nil {
		c.res.fail(err)
	}
	c.end(rseq)
}

// fatal records an error that stops the run: a cancelled context makes
// the run interrupted, anything else failed.
func (c *copier) fatal(ctx context.Context, err error) {
	if ctx.Err() != nil {
		c.res.Interrupted = true
		c.res.warn("stopped: %v", err)
		return
	}
	c.res.fail(err)
}

// endEarly records a failure before the run started: there is no run row
// to end, and the summary is rewritten.
func (c *copier) endEarly(ctx context.Context, err error) {
	c.fatal(ctx, err)
	if serr := writeSummary(c.env.Paths, c.aid); serr != nil {
		c.res.fail(serr)
	}
}

// rebuildMissing rebuilds the index of an archive whose key and owner
// file exist but whose index.db does not (plan 5.6, Rebuild), under the
// run.lock this run holds, and reports whether the run can go on.
func (c *copier) rebuildMissing(ctx context.Context) bool {
	key, err := keys.ArchiveKeyPath(c.env.Paths.Keys, c.aid)
	if err != nil {
		c.res.fail(err)
		return false
	}
	repo, err := c.env.RepoFor(c.aid, key)
	if err != nil {
		c.res.fail(err)
		return false
	}
	rr, err := rebuildLocked(ctx, c.env.Paths, c.owner, c.lock, repo, c.env.now(), false)
	if err != nil {
		c.res.fail(fmt.Errorf("archive %s: index.db is missing and could not be rebuilt from the repository: %w", c.aid, err))
		return false
	}
	from := "the manifests alone"
	if rr.Checkpoint != nil {
		from = "checkpoint " + *rr.Checkpoint
	}
	c.res.warn("archive %s: index.db was missing; it was rebuilt from the repository (%s and %s)", c.aid, from, plural(rr.LaterSnapshots, "later snapshot", "later snapshots"))
	for _, w := range rr.Warnings {
		c.res.warn("%s", w)
	}
	return true
}

// identity checks the archive's repository (5.1 step 1): a new archive's
// was made by Create; an archive whose creation stopped before its
// repository existed is completed; an existing one must have the config
// id the index recorded, or the archive stops with repository-replaced
// (never an init).
func (c *copier) identity(ctx context.Context) bool {
	if c.createdID != "" {
		return true
	}
	if c.meta.RepoID == "" {
		id, err := FinishCreate(ctx, c.env.Paths, c.lock, func(aid, key string) (Repo, error) { return c.repo, nil })
		if err != nil {
			c.res.fail(err)
			return false
		}
		// The process that made the key may have stopped before its
		// escrow: this one escrows it.
		c.meta.RepoID, c.res.KeyCreated = id, true
		return true
	}
	id, err := c.repo.ConfigID(ctx)
	if err != nil && restic.ExitCode(err) != restic.ExitNoRepository {
		c.endEarly(ctx, fmt.Errorf("archive %s: restic cat config: %w", c.aid, err))
		return false
	}
	if err == nil && id == c.meta.RepoID {
		return true
	}
	found := "no repository"
	if err == nil {
		found = "repository " + id
	}
	detail := map[string]any{"expected": c.meta.RepoID, "found": found}
	c.alarm(index.AlarmReplaced, detail, func(a index.Alarm) bool { return true })
	c.endEarly(ctx, fmt.Errorf("archive %s: the repository is not the one this archive created (index: %s, destination: %s); it was not initialised, and nothing is archived until an administrator resolves it",
		c.aid, c.meta.RepoID, found))
	return false
}

// alarm raises an alarm unless an unacknowledged one of its kind for
// which same is true exists already.
func (c *copier) alarm(kind string, detail map[string]any, same func(index.Alarm) bool) {
	exists := false
	if err := c.view(func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Kind == kind && a.Acked == 0 && same(a) {
				exists = true
			}
			return nil
		})
	}); err != nil {
		c.res.fail(err)
		return
	}
	if exists {
		return
	}
	b, err := json.Marshal(detail)
	if err != nil {
		c.res.fail(err)
		return
	}
	id, err := c.w.Alarm(index.Alarm{Kind: kind, Raised: c.env.now().Unix(), Detail: b})
	if err != nil {
		c.res.fail(err)
		return
	}
	c.res.Alarms = append(c.res.Alarms, id)
}

func (c *copier) view(fn func(*index.ReadTx) error) error { return c.w.View(fn) }

// spoolDir holds a run's listing spools (fetch, queue, events) in the
// archive's state directory. Its files are removed by name through the
// directory's descriptor, so nothing outside it can be reached.
type spoolDir struct {
	dir string
	fd  int
}

// openSpool opens (making it when missing) and empties the spool
// directory.
func openSpool(dir string) (*spoolDir, error) {
	fd, err := privateDirFd(-1, dir)
	if err != nil {
		return nil, err
	}
	if err := emptyDir(fd, dir); err != nil {
		unix.Close(fd)
		return nil, err
	}
	return &spoolDir{dir: dir, fd: fd}, nil
}

func (s *spoolDir) path(name string) string { return filepath.Join(s.dir, name) }

// remove removes the spool file name, if it is there.
func (s *spoolDir) remove(name string) {
	unix.Unlinkat(s.fd, name, 0)
}

// close empties the spool and closes it.
func (s *spoolDir) close() {
	emptyDir(s.fd, s.dir)
	unix.Close(s.fd)
}

// readExempt reads the exempt files of the domain: the restore folders
// that removal never empties, which this run applies to the index.
func (c *copier) readExempt() map[string]string {
	return readExemptDir(c.env.Paths, c.d.Domain.GUID, c.d.Domain.Name, c.res.warn)
}

// readExemptDir reads the exempt files under the domain GUID (plan 5.5
// step 9): folder GUID -> restore id. A file that cannot be read or is
// not valid is named in a warning and left out.
func readExemptDir(p Paths, domainGUID, domain string, warn func(string, ...any)) map[string]string {
	out := map[string]string{}
	dir := p.ExemptDir(domainGUID)
	entries, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return out
	}
	if err != nil {
		warn("the restore folders of %s could not be read: %v", domain, err)
		return out
	}
	for _, e := range entries {
		name := e.Name()
		fguid, ok := strings.CutSuffix(name, ".json")
		if !ok || !manifest.ValidGUID(fguid) {
			continue
		}
		f, err := os.OpenFile(filepath.Join(dir, name), os.O_RDONLY|unix.O_NOFOLLOW, 0)
		if err != nil {
			warn("restore folder file %s: %v", name, err)
			continue
		}
		var x exemptFile
		dec := json.NewDecoder(io.LimitReader(f, 64<<10))
		dec.DisallowUnknownFields()
		err = dec.Decode(&x)
		f.Close()
		if err == nil && x.FGUID != fguid {
			err = fmt.Errorf("it names folder %s", x.FGUID)
		}
		if err == nil {
			err = manifest.Validate(&manifest.Exempt{FGUID: x.FGUID, Restore: x.Restore})
		}
		if err != nil {
			warn("restore folder file %s is not valid: %v", name, err)
			continue
		}
		out[fguid] = x.Restore
	}
	return out
}

// emit writes one line into the open batch, opening one when none is.
func (c *copier) emit(l manifest.Line) error {
	if c.batch == nil {
		c.batchN++
		now := c.env.now()
		h := manifest.Header{
			Format: manifest.ManifestFormat, Version: manifest.Version, AID: c.aid, Binding: c.d.Domain.GUID,
			Domain: c.d.Domain.Name, DomainID: c.d.Domain.ID, SubscriptionID: c.d.Subscription.ID,
			RID: c.r.RID, Batch: c.batchN, Rseq: c.r.Rseq, Kind: manifest.KindContent, Prev: c.lastSnap,
			Created: manifest.FormatTime(now), ServerID: c.env.ServerID, Relical: c.env.Version,
		}
		w, err := manifest.Create(c.st.spoolPath(), h)
		if err != nil {
			return fmt.Errorf("the batch manifest: %w", err)
		}
		c.batch = &batch{n: c.batchN, w: w, created: now, shas: map[string]bool{}}
	}
	if err := c.batch.w.Write(l); err != nil {
		return fmt.Errorf("the batch manifest: %w", err)
	}
	c.batch.lines++
	return nil
}

// addState records listing state for a folder with the open batch, or on
// its own when no batch is open.
func (c *copier) addState(s index.FolderState) error {
	if c.batch == nil {
		return c.w.UpdateFolders([]index.FolderState{s})
	}
	c.batch.states = append(c.batch.states, s)
	return nil
}

// batchFull reports whether the open batch reached a limit (5.1 step 8).
func (c *copier) batchFull() bool {
	b := c.batch
	return b != nil && (b.contents >= c.env.Archive.BatchMaxContents || b.bytes >= uint64(c.env.Archive.BatchMaxBytes))
}

// closeBatch writes the open batch (5.1 steps 8-11): its manifest into
// the stage, a restic backup of the stage, one index transaction, the
// confirmation, then an empty stage. A batch with no line writes nothing
// (its listing state is recorded alone). Any failure of restic records
// nothing and fails the run; an orphan snapshot is the next reconcile's.
func (c *copier) closeBatch(ctx context.Context) error {
	b := c.batch
	if b == nil {
		return nil
	}
	c.batch = nil
	if b.lines == 0 {
		b.w.Abort()
		if b.clearJournal != "" {
			if err := c.w.ClearJournal(b.clearJournal); err != nil {
				return err
			}
		}
		if len(b.states) > 0 {
			return c.w.UpdateFolders(b.states)
		}
		return nil
	}
	sum, err := b.w.Close()
	if err != nil {
		return err
	}
	kind := index.KindContent
	if b.contents == 0 {
		kind = index.KindEvents
		if sum, err = c.rewriteAs(manifest.KindEvents); err != nil {
			return err
		}
	} else {
		if err := os.Rename(c.st.spoolPath(), c.st.manifestPath()); err != nil {
			return err
		}
		if err := c.st.sync(); err != nil {
			return err
		}
	}
	if err := c.write(ctx, b.n, kind, sum, nil, b.states, b.clearJournal, b.contents, b.bytes); err != nil {
		return err
	}
	if b.dropSpool {
		if err := removeInState(c.env.Paths, c.aid, removalSpoolPath(c.env.Paths, c.aid)); err != nil {
			c.res.warn("the spool of removal lines could not be removed: %v", err)
		}
	}
	return nil
}

// rewriteAs writes the spooled manifest into the stage with another kind
// in its header, line by line, and removes the spool.
func (c *copier) rewriteAs(kind string) (manifest.Sum, error) {
	f, err := os.Open(c.st.spoolPath())
	if err != nil {
		return manifest.Sum{}, err
	}
	defer f.Close()
	var w *manifest.Writer
	_, _, err = manifest.Read(f, func(l manifest.Line) error {
		if h, ok := l.(*manifest.Header); ok {
			nh := *h
			nh.Kind = kind
			var err error
			w, err = manifest.Create(c.st.manifestPath(), nh)
			return err
		}
		return w.Write(l)
	})
	if err != nil {
		if w != nil {
			w.Abort()
		}
		return manifest.Sum{}, fmt.Errorf("the batch manifest: %w", err)
	}
	sum, err := w.Close()
	if err != nil {
		return manifest.Sum{}, err
	}
	return sum, unix.Unlinkat(c.st.dfd, spoolName, 0)
}

// write backs up the stage as batch n of the run and records it.
func (c *copier) write(ctx context.Context, n int, kind index.Kind, sum manifest.Sum, ck *manifest.Sum, states []index.FolderState, clearJournal string, contents int, bytes uint64) error {
	if h := c.env.hooks; h != nil && h.beforeBackup != nil {
		h.beforeBackup(c.st.path)
	}
	tags := []string{"aid:" + c.aid, fmt.Sprintf("rid:%s.%d", c.r.RID, n), "kind:" + kind.String()}
	bk, err := c.repo.BackupDir(ctx, c.st.path, tags)
	if h := c.env.hooks; h != nil && h.afterBackup != nil {
		h.afterBackup()
	}
	if err != nil {
		return fmt.Errorf("restic backup of batch %d: %w; nothing of it was recorded", n, err)
	}
	id, err := index.ParseSnapID(bk.Summary.SnapshotID)
	if err != nil {
		return fmt.Errorf("restic backup of batch %d: snapshot id: %w", n, err)
	}
	var errPaths []string
	for _, e := range bk.Errors {
		p := e.Item
		if rel, ok := strings.CutPrefix(p, c.st.path+"/"); ok {
			p = rel
		}
		errPaths = append(errPaths, p)
	}
	if bk.Partial {
		c.res.warn("restic could not read %d file(s) of batch %d; they are archived again by a later run", len(bk.Errors), n)
	}
	num, err := c.w.CommitBatch(index.Batch{
		Snapshot: id, Time: c.env.now().Unix(), DataAddedPacked: bk.Summary.DataAddedPacked,
		Manifest: c.st.manifestPath(),
		Pending:  &index.Pending{Stage: c.st.path, ManifestSHA: sum.SHA256, ManifestSize: sum.Size, ErrorPaths: errPaths},
		Folders:  states, ClearJournal: clearJournal,
	})
	if err != nil {
		return fmt.Errorf("recording batch %d (snapshot %s): %w", n, id, err)
	}
	c.lastSnap = id.String()
	c.res.Snapshot = c.lastSnap
	c.res.Batches++
	c.res.NewContents += contents
	c.res.NewBytes += bytes
	conf, err := c.env.Confirmer.Confirm(ctx, c.r, Committed{Snapshot: id, Number: num, Kind: kind, Contents: contents,
		Manifest: sum, Checkpoint: ck, ErrorPaths: errPaths})
	if err != nil {
		return fmt.Errorf("confirming batch %d (snapshot %s): %w", n, id, err)
	}
	c.res.Confirmed += conf.Contents
	c.res.Alarms = append(c.res.Alarms, conf.Alarms...)
	c.res.Warnings = append(c.res.Warnings, conf.Warnings...)
	return c.st.clean()
}

// checkpoint writes a checkpoint snapshot when one is due (3.6): after
// checkpoint_every_batches content or events snapshots since the last
// checkpoint, or a week after it (after the first snapshot, when there is
// none) when anything changed since.
func (c *copier) checkpoint(ctx context.Context) error {
	if c.timeUp {
		return nil
	}
	var since int
	var ref int64
	if err := c.view(func(r *index.ReadTx) error {
		return r.ForEachSnapshot(func(s index.Snapshot) error {
			switch {
			case s.Kind == index.KindCheckpoint:
				since, ref = 0, s.Time
			default:
				if since == 0 && ref == 0 {
					ref = s.Time
				}
				since++
			}
			return nil
		})
	}); err != nil {
		return err
	}
	now := c.env.now()
	if since == 0 || (since < c.env.Archive.CheckpointEveryBatches && now.Sub(time.Unix(ref, 0)) < checkpointMaxAge) {
		return nil
	}
	if err := c.st.clean(); err != nil {
		return err
	}
	c.batchN++
	var ck manifest.Sum
	if err := c.view(func(r *index.ReadTx) error {
		var err error
		ck, _, err = r.WriteCheckpoint(c.st.checkpointPath(), now)
		return err
	}); err != nil {
		return err
	}
	w, err := manifest.Create(c.st.manifestPath(), manifest.Header{
		Format: manifest.ManifestFormat, Version: manifest.Version, AID: c.aid, Binding: c.d.Domain.GUID,
		Domain: c.d.Domain.Name, DomainID: c.d.Domain.ID, SubscriptionID: c.d.Subscription.ID,
		RID: c.r.RID, Batch: c.batchN, Rseq: c.r.Rseq, Kind: manifest.KindCheckpoint, Prev: c.lastSnap,
		Created: manifest.FormatTime(now), ServerID: c.env.ServerID, Relical: c.env.Version,
	})
	if err != nil {
		return err
	}
	sum, err := w.Close()
	if err != nil {
		return err
	}
	return c.write(ctx, c.batchN, index.KindCheckpoint, sum, &ck, nil, "", 0, 0)
}

// allConfirmed reports whether everything archived so far was read back
// (5.9 item 2): no snapshot waits for its confirmation and every content
// of run rseq's snapshots is confirmed. Only then is the first pass
// complete, which stops the mail backup unit covering the domain (5.8).
func (c *copier) allConfirmed(rseq uint32) (bool, error) {
	ok := true
	err := c.view(func(r *index.ReadTx) error {
		if err := r.ForEachPending(func(index.Pending) error {
			ok = false
			return errStopWalk
		}); err != nil && !errors.Is(err, errStopWalk) {
			return err
		}
		if !ok {
			return nil
		}
		run, found, err := r.Run(rseq)
		if err != nil || !found {
			ok = false
			return err
		}
		snaps := map[uint32]bool{}
		for _, n := range run.Snapshots {
			snaps[n] = true
		}
		err = r.ForEachContent(func(ct index.Content) error {
			if snaps[ct.Snap] && ct.State != index.ContentConfirmed {
				ok = false
				return errStopWalk
			}
			return nil
		})
		if errors.Is(err, errStopWalk) {
			err = nil
		}
		return err
	})
	return ok, err
}

// errStopWalk ends a ForEach walk early.
var errStopWalk = errors.New("stop")

// end records how the run ended, the archive's behind bytes and first
// pass, and rewrites summary.json (5.1 steps 12 and 15).
func (c *copier) end(rseq uint32) {
	result := index.RunOK
	switch {
	case c.res.Interrupted:
		result = index.RunInterrupted
	case c.failed():
		result = index.RunFailed
	}
	full := c.full && c.complete && result == index.RunOK
	if err := c.w.EndRun(rseq, c.env.now().Unix(), result, full); err != nil {
		c.res.fail(err)
	}
	if err := c.view(func(r *index.ReadTx) error {
		run, ok, err := r.Run(rseq)
		if err != nil || !ok {
			return err
		}
		// What removal took is its own count, not the listing's.
		c.res.Added, c.res.Gone = int(run.Adds), max(int(run.Gones)-c.removed, 0)
		return nil
	}); err != nil {
		c.res.fail(err)
	}
	c.res.BehindBytes = c.behind
	firstPass := false
	if result == index.RunOK && c.complete && c.behind == 0 && !c.meta.FirstPassComplete {
		ok, err := c.allConfirmed(rseq)
		if err != nil {
			c.res.fail(err)
		}
		firstPass = ok && err == nil
	}
	if err := c.w.UpdateMeta(func(m *index.Meta) error {
		// A run that reached the time limit did not list everything, so
		// what it counted can only raise the archive's behind bytes.
		if (result == index.RunOK && !c.timeUp) || c.behind > m.BehindBytes {
			m.BehindBytes = c.behind
		}
		c.res.BehindBytes = m.BehindBytes
		if firstPass {
			m.FirstPassComplete = true
		}
		if full {
			m.FullListingNeeded = false
		}
		return nil
	}); err != nil {
		c.res.fail(err)
	}
	if err := writeSummary(c.env.Paths, c.aid); err != nil {
		c.res.fail(err)
	}
	sort.Strings(c.res.Alarms)
}
