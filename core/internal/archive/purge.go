package archive

// purge.go is archive-purge (plan 6.4): the permanent deletion of a held
// archive's repository at the provider's destination, after every guard
// has passed. Nothing is deleted unless the guards pass twice: when the
// purge starts, and again, with the inventory loaded once more, right
// before the first delete batch. That batch removes the repository's keys
// and config, after which nobody can open it, so from there on the purge
// always runs to the end, and a purge that stopped after it is completed
// by the next call. Every remote path is built from the destination's
// Transport and validated parts only: the archive's own directory
// <base>/_archive/<aid>, its fixed subdirectories, and names that restic
// gives its files (64 hex digits). A name that is anything else is never
// deleted; before the first delete batch it stops the purge.

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// The guards of a purge, as --dry-run prints them (contract 4.3); guard
// 7 (the typed name) and 8 (auto-purge) are the request's own.
const (
	GuardHeld        = "held-past-hold"
	GuardInventory   = "not-in-inventory"
	GuardProvider    = "provider-destination"
	GuardRepoID      = "repo-id"
	GuardNoSnapshot  = "no-snapshot-after-hold"
	GuardLiveMatches = "no-live-name-or-account-match"
)

// AutoPurgeActor is the actor of the purges archive-purge --due makes.
const AutoPurgeActor = "auto-purge"

// The limits of auto-purge (plan 6.4 guard 8): at most AutoPurgePerDay
// archives a day, and none of the archives that fell due on a day on
// which more than AutoPurgeDuePercent of all archives fell due.
const (
	AutoPurgePerDay     = 5
	AutoPurgeDuePercent = 10
)

// PurgeLockWait is how long a purge waits for the archive's run.lock and
// for its use.lock (which restores share).
var PurgeLockWait = 2 * time.Minute

// purgeBatchOps is how many removals one delete batch holds.
var purgeBatchOps = 500

// PurgeListingMax bounds the output of the purge's listing batch: about
// a million file names. A longer listing fails, never cut short.
var PurgeListingMax = 128 << 20

// PurgeRepo is what a purge reads of the repository: its config id, its
// snapshots, and a read-back of their manifests; and the removal of its
// local cache once it is deleted (restic.ArchiveRepo).
type PurgeRepo interface {
	ConfigID(ctx context.Context) (string, error)
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
	RemoveCache(id string) error
}

// PlainFiles runs the plain-file batches of a purge
// (sftpbatch's runner): its listing, then its deletions.
type PlainFiles interface {
	Run(ctx context.Context, b *sftpbatch.Batch) ([]string, error)
	Lists(ctx context.Context, b *sftpbatch.Batch) (map[string][]string, error)
}

// PurgeEnv is what a purge needs. Inv is the inventory this process
// loaded; Load loads it again right before the first delete batch.
// Target builds the archive's destination.Target, Repo opens its
// repository; Files runs the plain-file batches, and must keep a listing
// of PurgeListingMax bytes.
type PurgeEnv struct {
	Paths     Paths
	HoldDays  int
	AutoPurge bool
	Inv       inventory.Inventory
	Load      func(context.Context) (inventory.Inventory, error)
	Target    func(o keys.Owner) (destination.Target, error)
	Repo      func(o keys.Owner) (PurgeRepo, error)
	Files     PlainFiles
	Now       func() time.Time
}

// PurgeRequest is archive-purge --archive's flags.
type PurgeRequest struct {
	AID        string
	Confirm    string // the archive's last domain name, typed again
	Actor      string
	LiveNameOK bool
	auto       bool // from PurgeDue: auto-purge replaces the typed name
}

// Guard is one guard of a purge: whether it passed, and why not.
type Guard struct {
	Guard  string `json:"guard"`
	OK     bool   `json:"ok"`
	Detail string `json:"detail,omitempty"`
}

// PurgeCheck is what archive-purge --dry-run prints.
type PurgeCheck struct {
	Archive     string  `json:"archive"`
	LastName    string  `json:"last_name"`
	HeldSince   *string `json:"held_since"`
	PurgeDue    *string `json:"purge_due"`
	Snapshots   int     `json:"snapshots"`
	StoredBytes uint64  `json:"stored_bytes"`
	Guards      []Guard `json:"guards"`
	WouldPurge  bool    `json:"would_purge"`
}

// PurgeResult is what a purge that was made prints. Kept are the key
// and owner file kept under the keys directory's .purged/.
type PurgeResult struct {
	Archive     string   `json:"archive"`
	LastName    string   `json:"last_name"`
	Purged      bool     `json:"purged"`
	Resumed     bool     `json:"resumed"`
	Snapshots   int      `json:"snapshots"`
	StoredBytes uint64   `json:"stored_bytes"`
	Deleted     int      `json:"deleted_files"`
	LiveNameOK  bool     `json:"live_name_ok"`
	By          string   `json:"by"`
	Kept        []string `json:"kept"`
}

// PurgeOutcome is one archive of archive-purge --due.
type PurgeOutcome struct {
	Archive  string `json:"archive"`
	LastName string `json:"last_name"`
	Purged   bool   `json:"purged"`
	Note     string `json:"note,omitempty"`
	Error    string `json:"error,omitempty"`
}

// PurgeRefused is a purge that its guards or the typed name refused:
// nothing was deleted.
type PurgeRefused struct{ Reason string }

func (e *PurgeRefused) Error() string { return e.Reason }

// purgeState is what the ledger says of an archive's purges: the
// purge-start of a purge that has not ended, and whether its first delete
// batch may have run (purge-delete); done once a purge-done was written.
type purgeState struct {
	start    *Entry
	deleting bool
	done     bool
}

func purgeOf(entries []Entry, aid string) purgeState { return purgeStates(entries)[aid] }

// purgeStates is purgeOf of every archive the ledger names, in one pass.
func purgeStates(entries []Entry) map[string]purgeState {
	all := map[string]purgeState{}
	for i := range entries {
		e := &entries[i]
		s := all[e.AID]
		switch e.Event {
		case EventPurgeStart:
			s.start, s.deleting = e, false
		case EventPurgeDelete:
			if s.start != nil {
				s.deleting = true
			}
		case EventPurgeAborted:
			s.start, s.deleting = nil, false
		case EventPurgeDone:
			s.start, s.deleting, s.done = nil, false, true
		default:
			continue
		}
		all[e.AID] = s
	}
	return all
}

// purgeFacts are what the guards read of one archive.
type purgeFacts struct {
	o         keys.Owner
	m         index.Meta
	t         destination.Target
	tErr      error
	repo      PurgeRepo
	repoErr   error
	snapshots int
	stored    uint64
	// content is guard 1's answer for a retired archive (whether its
	// repository holds mail), kept for the re-check.
	content    bool
	contentErr error
}

// gather reads the archive's owner file, index, Target and repository.
func (e *PurgeEnv) gather(aid string) (*purgeFacts, error) {
	p := e.Paths
	o, err := keys.ReadOwner(p.Keys, aid)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, fmt.Errorf("no archive %s", aid)
	}
	if err != nil {
		return nil, err
	}
	f := &purgeFacts{o: o}
	if err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		var err error
		if f.m, err = r.Meta(); err != nil {
			return err
		}
		f.stored, _, _, err = r.StoredBytes()
		return err
	}); err != nil {
		return nil, fmt.Errorf("archive %s: its index cannot be read (%v), so its state is not known; rebuild it first", aid, err)
	}
	if o.DestinationOwner != config.OwnerProvider {
		f.tErr = fmt.Errorf("the archive is on a %s destination", o.DestinationOwner)
	} else {
		f.t, f.tErr = e.Target(o)
	}
	if f.tErr == nil {
		f.repo, f.repoErr = e.Repo(o)
	} else {
		f.repoErr = f.tErr
	}
	return f, nil
}

// heldSince and purgeDue are the archive's hold start and purge date.
func (f *purgeFacts) heldSince() *string { return unixPtr(f.m.HeldSince) }

// guards checks guards 1 to 6 (plan 6.4) against inv at now.
func (e *PurgeEnv) guards(ctx context.Context, f *purgeFacts, inv inventory.Inventory, now time.Time) []Guard {
	if f.o.IsRetired() && f.m.State == StateHeld && f.m.HeldReason == HeldRetired {
		if f.repoErr != nil {
			f.contentErr = f.repoErr
		} else {
			f.content, f.contentErr = repositoryHasContent(ctx, f.repo)
		}
	}
	gs := []Guard{e.guardHeld(f, now), guardInventory(f, inv), guardProvider(f), e.guardRepoID(ctx, f)}
	g5, n := guardNoSnapshot(ctx, f)
	f.snapshots = n
	return append(gs, g5, guardLiveMatches(f, inv))
}

func ok(name string) Guard { return Guard{Guard: name, OK: true} }

func failed(name, format string, a ...any) Guard {
	return Guard{Guard: name, Detail: fmt.Sprintf(format, a...)}
}

// guardHeld is guard 1: held, the hold period over, not held for a change
// of owner, and a retired archive holds no mail in its repository.
func (e *PurgeEnv) guardHeld(f *purgeFacts, now time.Time) Guard {
	m := f.m
	switch {
	case m.State != StateHeld:
		return failed(GuardHeld, "the archive is %s, not held", m.State)
	case m.HeldReason == HeldOwnerChanged:
		return failed(GuardHeld, "held because its domain changed owner: it is adopted into its domain, never purged")
	case m.HeldSince <= 0:
		return failed(GuardHeld, "when its hold began is not recorded")
	case m.HeldSince+int64(e.HoldDays)*86400 > now.Unix():
		return failed(GuardHeld, "its hold period ends at %s", *unixPtr(m.HeldSince + int64(e.HoldDays)*86400))
	case f.o.IsRetired() != (m.HeldReason == HeldRetired):
		return failed(GuardHeld, "its owner file and its index disagree about whether it is retired")
	case m.HeldReason == HeldRetired && f.contentErr != nil:
		return failed(GuardHeld, "retired, and whether its repository holds mail cannot be read: %v", f.contentErr)
	case m.HeldReason == HeldRetired && f.content:
		return failed(GuardHeld, "retired, and its repository holds mail: a retired archive that holds mail is never purged; restore its mail into a mailbox")
	}
	return ok(GuardHeld)
}

// guardInventory is guard 2: the inventory does not list the binding in
// any archive object, and the binding is no live domain, or one whose
// archiving a source switched off explicitly. A retired archive carries
// no binding.
func guardInventory(f *purgeFacts, inv inventory.Inventory) Guard {
	if f.o.IsRetired() {
		return ok(GuardInventory)
	}
	listed, offBy, known := inv.LiveDomain(f.o.Binding)
	switch {
	case listed:
		return failed(GuardInventory, "the inventory lists its domain (GUID %s) with archiving on", f.o.Binding)
	case !known:
		return failed(GuardInventory, "the inventory cannot tell whether its domain (GUID %s) is live and archived: the inventory does not list live domains, or an entry for it or one that names no domains is invalid", f.o.Binding)
	case offBy != nil && len(offBy) == 0:
		return failed(GuardInventory, "its domain (GUID %s) is live and its archiving was not switched off by anyone: switch it Off first", f.o.Binding)
	}
	return ok(GuardInventory)
}

// guardProvider is guard 3: the archive is on the provider's destination.
func guardProvider(f *purgeFacts) Guard {
	switch {
	case f.o.DestinationOwner != config.OwnerProvider:
		return failed(GuardProvider, "the archive is on a %s destination, which Relical never deletes", f.o.DestinationOwner)
	case f.tErr != nil:
		return failed(GuardProvider, "its destination cannot be used: %v", f.tErr)
	case f.t.Owner != config.OwnerProvider || f.t.Guarded:
		return failed(GuardProvider, "its destination is not the provider's")
	}
	return ok(GuardProvider)
}

// purgeDir checks the path rule of guard 4: the repository is exactly
// <base>/_archive/<aid> of the destination, and so is the transport's
// directory, below its base.
func purgeDir(t destination.Target, aid string) (string, error) {
	tr := t.Transport
	if err := tr.Ready(); err != nil {
		return "", err
	}
	if t.Base == "" || t.Repository != t.Base+"/_archive/"+aid {
		return "", fmt.Errorf("its repository is %s, not %s/_archive/%s", t.Repository, t.Base, aid)
	}
	if tr.Dir != tr.Base+"/_archive/"+aid || !destination.PlainPath(tr.Dir) || !destination.PlainPath(tr.Base) {
		return "", fmt.Errorf("its directory is %s, not %s/_archive/%s", tr.Dir, tr.Base, aid)
	}
	return tr.Dir, nil
}

// guardRepoID is guard 4: the path rule, and `restic cat config` names
// the repository the index records.
func (e *PurgeEnv) guardRepoID(ctx context.Context, f *purgeFacts) Guard {
	if f.tErr != nil {
		return failed(GuardRepoID, "not checked: its destination cannot be used")
	}
	if _, err := purgeDir(f.t, f.o.AID); err != nil {
		return failed(GuardRepoID, "%v", err)
	}
	if f.repoErr != nil {
		return failed(GuardRepoID, "its repository cannot be opened: %v", f.repoErr)
	}
	if f.m.RepoID == "" {
		return failed(GuardRepoID, "its index records no repository")
	}
	id, err := f.repo.ConfigID(ctx)
	if err != nil {
		return failed(GuardRepoID, "restic cat config: %v", err)
	}
	if id != f.m.RepoID {
		return failed(GuardRepoID, "the destination holds repository %s, not %s, the one its index records", id, f.m.RepoID)
	}
	return ok(GuardRepoID)
}

// guardNoSnapshot is guard 5: restic lists every snapshot, and none is
// newer than the start of the hold. It returns the number of snapshots.
func guardNoSnapshot(ctx context.Context, f *purgeFacts) (Guard, int) {
	if f.repoErr != nil {
		return failed(GuardNoSnapshot, "not checked: its repository cannot be opened"), 0
	}
	l, err := f.repo.SnapshotsJSON(ctx)
	if err != nil {
		return failed(GuardNoSnapshot, "restic snapshots: %v", err), 0
	}
	if len(l.LoadErrors) > 0 {
		return failed(GuardNoSnapshot, "restic could not load every snapshot: %s", strings.Join(l.LoadErrors, "; ")), len(l.Snapshots)
	}
	for _, s := range l.Snapshots {
		if f.m.HeldSince <= 0 || s.Time.Unix() > f.m.HeldSince {
			return failed(GuardNoSnapshot, "snapshot %s was written at %s, after its hold began", s.Short(), s.Time.UTC().Format(time.RFC3339)), len(l.Snapshots)
		}
	}
	return ok(GuardNoSnapshot), len(l.Snapshots)
}

// guardLiveMatches is guard 6: no live domain with archiving on has the
// archive's last name, and no live archived domain belongs to the
// archive's account.
func guardLiveMatches(f *purgeFacts, inv inventory.Inventory) Guard {
	var why []string
	for _, s := range inv.Subscriptions {
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			switch {
			case strings.EqualFold(d.Name, f.o.DomainName):
				why = append(why, fmt.Sprintf("live domain %s (id %s) has archiving on", d.Name, d.ID))
			case s.Owner != nil && s.Owner.ID == f.o.Account.ID:
				why = append(why, fmt.Sprintf("live archived domain %s (id %s) belongs to the archive's account %s", d.Name, d.ID, f.o.Account.Login))
			}
		}
	}
	if len(why) > 0 {
		return failed(GuardLiveMatches, "%s", strings.Join(why, "; "))
	}
	return ok(GuardLiveMatches)
}

// passed reports whether every guard passed; liveNameOK passes guard 6.
func passed(gs []Guard, liveNameOK bool) (bool, string) {
	var why []string
	for _, g := range gs {
		if !g.OK && !(g.Guard == GuardLiveMatches && liveNameOK) {
			why = append(why, g.Guard+": "+g.Detail)
		}
	}
	return len(why) == 0, strings.Join(why, "; ")
}

// PurgeDryRun checks every guard of the purge of archive aid and changes
// nothing. It takes no lock: it only reads.
func PurgeDryRun(ctx context.Context, env PurgeEnv, aid string) (*PurgeCheck, error) {
	if !config.ValidArchiveID(aid) {
		return nil, fmt.Errorf("invalid archive id %q", aid)
	}
	f, err := env.gather(aid)
	if err != nil {
		return nil, err
	}
	gs := env.guards(ctx, f, env.Inv, env.Now())
	would, _ := passed(gs, false)
	return &PurgeCheck{Archive: aid, LastName: f.o.DomainName, HeldSince: f.heldSince(), PurgeDue: purgeDue(f.m, env.HoldDays),
		Snapshots: f.snapshots, StoredBytes: f.stored, Guards: gs, WouldPurge: would}, nil
}

// lockUseExclusive takes the archive's use.lock alone, waiting up to wait
// for the restores that share it.
func lockUseExclusive(p Paths, aid string, wait time.Duration) (func(), error) {
	if err := privateDir(p.Dir(aid)); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(p.UsePath(aid), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	deadline := time.Now().Add(wait)
	for {
		err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
		if err == nil {
			return func() { syscall.Flock(int(f.Fd()), syscall.LOCK_UN); f.Close() }, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, fmt.Errorf("use.lock of archive %s: %w", aid, err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			return nil, fmt.Errorf("archive %s is %w: a restore from it holds its use.lock; nothing was deleted", aid, ErrBusy)
		}
		time.Sleep(lockPoll)
	}
}

// Purge purges archive req.AID (plan 6.4), or completes a purge of it
// that stopped after its first delete batch.
func Purge(ctx context.Context, env PurgeEnv, req PurgeRequest) (*PurgeResult, error) {
	if !config.ValidArchiveID(req.AID) {
		return nil, fmt.Errorf("invalid archive id %q", req.AID)
	}
	if req.Actor == "" {
		return nil, errors.New("a purge needs the actor")
	}
	p := env.Paths
	rl, err := LockRun(p, req.AID, PurgeLockWait)
	if err != nil {
		return nil, err
	}
	defer rl.Release()
	releaseUse, err := lockUseExclusive(p, req.AID, PurgeLockWait)
	if err != nil {
		return nil, err
	}
	defer releaseUse()

	entries, err := ReadLedger(p)
	if err != nil {
		return nil, err
	}
	st := purgeOf(entries, req.AID)
	if st.done {
		return nil, fmt.Errorf("archive %s is purged already", req.AID)
	}
	if st.deleting {
		return env.resume(ctx, req, st.start)
	}
	f, err := env.gather(req.AID)
	if err != nil {
		return nil, err
	}
	if !req.auto && req.Confirm != f.o.DomainName {
		return nil, &PurgeRefused{fmt.Sprintf("the name typed to confirm (%q) is not %s, the archive's last domain name, so nothing was deleted", req.Confirm, f.o.DomainName)}
	}
	now := env.Now()
	gs := env.guards(ctx, f, env.Inv, now)
	if okay, why := passed(gs, req.LiveNameOK); !okay {
		return nil, &PurgeRefused{fmt.Sprintf("archive %s is not purged, nothing was deleted: %s", req.AID, why)}
	}
	dir, _ := purgeDir(f.t, req.AID)
	start := Entry{Event: EventPurgeStart, AID: req.AID, Binding: f.m.Binding, By: req.Actor, Detail: map[string]string{
		"last_name": f.o.DomainName, "repo_id": f.m.RepoID, "path": dir, "held_since": *unixPtr(f.m.HeldSince),
		GuardRepoID: "ok", GuardNoSnapshot: "ok", "snapshots": strconv.Itoa(f.snapshots),
		"stored_bytes": strconv.FormatUint(f.stored, 10), "live_name_ok": strconv.FormatBool(req.LiveNameOK)}}
	if err := AppendLedger(p, start, now); err != nil {
		return nil, err
	}
	abort := func(reason string) error {
		if err := AppendLedger(p, Entry{Event: EventPurgeAborted, AID: req.AID, Binding: f.m.Binding, By: req.Actor, Reason: reason}, env.Now()); err != nil {
			return fmt.Errorf("archive %s is not purged, nothing was deleted: %s (and the ledger line purge-aborted could not be written: %v)", req.AID, reason, err)
		}
		return fmt.Errorf("archive %s is not purged, nothing was deleted: %s", req.AID, reason)
	}
	ls, err := env.list(ctx, f.t.Transport, dir)
	if err != nil {
		return nil, abort(err.Error())
	}
	if !ls.exists {
		return nil, abort(fmt.Sprintf("the listing shows no directory %s at the destination", dir))
	}
	if len(ls.unexpected) > 0 {
		return nil, abort(fmt.Sprintf("the archive's directory holds names Relical does not delete: %s", strings.Join(ls.unexpected, ", ")))
	}
	// Immediately before the first delete batch: the inventory loaded
	// again, and guards 1, 2 and 6 checked again (a billing system may
	// have switched the domain back on during the listing).
	inv, err := env.Load(ctx)
	if err != nil {
		return nil, abort(fmt.Sprintf("the inventory could not be loaded again before the first delete: %v", err))
	}
	re := []Guard{env.guardHeld(f, env.Now()), guardInventory(f, inv), guardLiveMatches(f, inv)}
	if okay, why := passed(re, req.LiveNameOK); !okay {
		return nil, &PurgeRefused{abort("checked again before the first delete: " + why).Error()}
	}
	if err := AppendLedger(p, Entry{Event: EventPurgeDelete, AID: req.AID, Binding: f.m.Binding, By: req.Actor}, env.Now()); err != nil {
		return nil, abort(fmt.Sprintf("the ledger line purge-delete could not be written: %v", err))
	}
	deleted, err := env.deleteAll(ctx, f.t.Transport, ls)
	if err != nil {
		return nil, fmt.Errorf("the purge of archive %s stopped after deleting %d files: %w; its repository can no longer be opened, so repeat archive-purge to complete it", req.AID, deleted, err)
	}
	res := &PurgeResult{Archive: req.AID, LastName: f.o.DomainName, Purged: true, Snapshots: f.snapshots, StoredBytes: f.stored,
		Deleted: deleted, LiveNameOK: req.LiveNameOK, By: req.Actor}
	return env.finish(ctx, req.AID, f.o, f.m.RepoID, f.m.Binding, res)
}

// resume completes a purge whose first delete batch may have run: guards
// 4 and 5 are taken from its purge-start line (the repository may no
// longer open), the path rule is checked again, and every name left that
// a purge deletes is deleted.
func (e *PurgeEnv) resume(ctx context.Context, req PurgeRequest, start *Entry) (*PurgeResult, error) {
	p := e.Paths
	d := start.Detail
	if d[GuardRepoID] != "ok" || d[GuardNoSnapshot] != "ok" {
		return nil, fmt.Errorf("the unfinished purge of archive %s does not record guards 4 and 5 as passed", req.AID)
	}
	snaps, _ := strconv.Atoi(d["snapshots"])
	stored, _ := strconv.ParseUint(d["stored_bytes"], 10, 64)
	res := &PurgeResult{Archive: req.AID, LastName: d["last_name"], Purged: true, Resumed: true, Snapshots: snaps, StoredBytes: stored,
		LiveNameOK: d["live_name_ok"] == "true", By: req.Actor}
	o, err := keys.ReadOwner(p.Keys, req.AID)
	if errors.Is(err, fs.ErrNotExist) {
		// Moved to .purged by the purge before it stopped: its deletion
		// and verification are done.
		return e.finish(ctx, req.AID, keys.Owner{}, d["repo_id"], start.Binding, res)
	}
	if err != nil {
		return nil, err
	}
	if o.DestinationOwner != config.OwnerProvider {
		return nil, fmt.Errorf("archive %s is on a %s destination, which Relical never deletes", req.AID, o.DestinationOwner)
	}
	t, err := e.Target(o)
	if err != nil {
		return nil, err
	}
	dir, err := purgeDir(t, req.AID)
	if err != nil {
		return nil, fmt.Errorf("archive %s: %w; nothing was deleted", req.AID, err)
	}
	if dir != d["path"] {
		return nil, fmt.Errorf("archive %s is now at %s, but its purge started at %s; nothing was deleted", req.AID, dir, d["path"])
	}
	ls, err := e.list(ctx, t.Transport, dir)
	if err != nil {
		return nil, err
	}
	deleted, err := e.deleteAll(ctx, t.Transport, ls)
	if err != nil {
		return nil, fmt.Errorf("the purge of archive %s stopped after deleting %d more files: %w; repeat archive-purge to complete it", req.AID, deleted, err)
	}
	res.Deleted = deleted
	if len(ls.unexpected) > 0 {
		return nil, fmt.Errorf("the purge of archive %s deleted every file it deletes, but %s holds names Relical does not delete: %s; remove them and repeat archive-purge",
			req.AID, dir, strings.Join(ls.unexpected, ", "))
	}
	return e.finish(ctx, req.AID, o, d["repo_id"], start.Binding, res)
}

// finish ends a purge whose files are deleted: restic's local cache of
// the repository removed, the repository verified gone (`restic cat config`
// exits 10), the key and owner file moved to .purged, the index set to
// purged, and the ledger's purge-done. o is the zero Owner when the key
// and owner file were moved already (and the verification was made
// before that move).
func (e *PurgeEnv) finish(ctx context.Context, aid string, o keys.Owner, repoID, binding string, res *PurgeResult) (*PurgeResult, error) {
	p := e.Paths
	if o.AID != "" {
		repo, err := e.Repo(o)
		if err != nil {
			return nil, err
		}
		if err := repo.RemoveCache(repoID); err != nil {
			return nil, fmt.Errorf("archive %s: its repository is deleted, but its local cache could not be removed: %w; repeat archive-purge", aid, err)
		}
		if _, err := repo.ConfigID(ctx); restic.ExitCode(err) != restic.ExitNoRepository {
			return nil, fmt.Errorf("archive %s: after the deletion its repository still answers (restic cat config: %v), so its key is kept where it is; repeat archive-purge", aid, err)
		}
		if err := keys.MovePurged(p.Keys, aid, e.Now()); err != nil {
			return nil, fmt.Errorf("archive %s: its repository is deleted, but its key and owner file could not be moved to .purged: %w; repeat archive-purge", aid, err)
		}
	}
	kept, err := filepath.Glob(filepath.Join(keys.ArchiveDir(p.Keys), ".purged", aid+".*"))
	if err != nil {
		return nil, err
	}
	if len(kept) == 0 {
		return nil, fmt.Errorf("archive %s: neither its owner file nor its kept files under .purged exist", aid)
	}
	sort.Strings(kept)
	res.Kept = kept
	now := e.Now()
	err = index.NewWriter(p.Index(aid)).UpdateMeta(func(m *index.Meta) error {
		m.State, m.StateSince = StatePurged, now.Unix()
		return nil
	})
	switch {
	case errors.Is(err, index.ErrMissing):
	case err != nil:
		return nil, fmt.Errorf("archive %s is purged, but its index could not be set to purged: %w; repeat archive-purge", aid, err)
	default:
		if err := writeSummary(p, aid); err != nil {
			return nil, err
		}
	}
	if err := AppendLedger(p, Entry{Event: EventPurgeDone, AID: aid, Binding: binding, By: res.By, Detail: map[string]string{
		"snapshots": strconv.Itoa(res.Snapshots), "stored_bytes": strconv.FormatUint(res.StoredBytes, 10),
		"deleted_files": strconv.Itoa(res.Deleted), "live_name_ok": strconv.FormatBool(res.LiveNameOK)}}, now); err != nil {
		return nil, fmt.Errorf("archive %s is purged, but the ledger line purge-done could not be written: %w; repeat archive-purge", aid, err)
	}
	return res, nil
}

// The parts of a restic repository a purge deletes: the directories
// below the archive's own, the data directories below data/, and the
// names of restic's files.
var (
	repoDirs  = []string{"keys", "data", "index", "snapshots", "locks"}
	dataDirRE = regexp.MustCompile(`^[0-9a-f]{2}$`)
	fileRE    = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// purgeListing is what the listing batch found: whether the archive's
// directory exists, which of its parts exist, the files of each, and the
// names that are none of these (never deleted).
type purgeListing struct {
	dir        string
	exists     bool
	config     bool
	dirs       map[string]bool     // keys, data, index, snapshots, locks
	dataDirs   []string            // the data/xx that exist
	files      map[string][]string // directory (relative: keys, data/00) -> file names
	unexpected []string
}

// list runs the one listing batch of a purge: the archive's parent
// directory, its own, data/ and every data/00 ... data/ff, index,
// snapshots, keys and locks. Whether a directory exists is read from its
// parent's listing (a directory that does not exist lists as nothing).
func (e *PurgeEnv) list(ctx context.Context, tr destination.Transport, dir string) (*purgeListing, error) {
	parent := tr.Base + "/_archive"
	aid := filepath.Base(dir)
	all := []string{parent, dir, dir + "/data"}
	for i := 0; i < 256; i++ {
		all = append(all, fmt.Sprintf("%s/data/%02x", dir, i))
	}
	for _, d := range []string{"index", "snapshots", "keys", "locks"} {
		all = append(all, dir+"/"+d)
	}
	b := sftpbatch.New(tr)
	b.ListEach(all...)
	got, err := e.Files.Lists(ctx, b)
	if err != nil {
		return nil, fmt.Errorf("the listing of %s failed: %w", dir, err)
	}
	ls := &purgeListing{dir: dir, dirs: map[string]bool{}, files: map[string][]string{}}
	for _, n := range got[parent] {
		if n == aid {
			ls.exists = true
		}
	}
	if !ls.exists {
		return ls, nil
	}
	odd := func(rel, n string) { ls.unexpected = append(ls.unexpected, rel+n) }
	for _, n := range got[dir] {
		switch {
		case n == "config":
			ls.config = true
		case among(repoDirs, n):
			ls.dirs[n] = true
		default:
			odd("", n)
		}
	}
	if ls.dirs["data"] {
		for _, n := range got[dir+"/data"] {
			if dataDirRE.MatchString(n) {
				ls.dataDirs = append(ls.dataDirs, "data/"+n)
			} else {
				odd("data/", n)
			}
		}
		sort.Strings(ls.dataDirs)
	}
	var fileDirs []string
	for _, d := range []string{"keys", "index", "snapshots", "locks"} {
		if ls.dirs[d] {
			fileDirs = append(fileDirs, d)
		}
	}
	for _, rel := range append(fileDirs, ls.dataDirs...) {
		for _, n := range got[dir+"/"+rel] {
			if fileRE.MatchString(n) {
				ls.files[rel] = append(ls.files[rel], n)
			} else {
				odd(rel+"/", n)
			}
		}
		sort.Strings(ls.files[rel])
	}
	sort.Strings(ls.unexpected)
	return ls, nil
}

func among(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}

// deleteAll deletes what the listing found, in batches built from fixed
// templates and the validated names only: first keys/ and config (after
// which no one can open the repository), then the files of data/, index/,
// snapshots/ and locks/, then each emptied directory and the archive's
// own. A directory that held a name Relical does not delete is left in
// place, and so is the archive's directory. It returns the number of
// files deleted.
func (e *PurgeEnv) deleteAll(ctx context.Context, tr destination.Transport, ls *purgeListing) (int, error) {
	if !ls.exists {
		return 0, nil
	}
	deleted := 0
	dirty := map[string]bool{}
	for _, u := range ls.unexpected {
		if i := strings.LastIndex(u, "/"); i >= 0 {
			dirty[u[:i]] = true
		}
		dirty[""] = true
	}
	var ops []func(b *sftpbatch.Batch)
	pending := 0
	flush := func() error {
		if len(ops) == 0 {
			return nil
		}
		b := sftpbatch.New(tr)
		for _, op := range ops {
			op(b)
		}
		if _, err := e.Files.Run(ctx, b); err != nil {
			return err
		}
		deleted += pending
		ops, pending = nil, 0
		return nil
	}
	rm := func(rel, name string) error {
		path := ls.dir + "/" + rel + "/" + name
		if rel == "" {
			path = ls.dir + "/" + name
		}
		ops = append(ops, func(b *sftpbatch.Batch) { b.Remove(path) })
		pending++
		if len(ops) >= purgeBatchOps {
			return flush()
		}
		return nil
	}
	rmdir := func(rel string) {
		path := ls.dir
		if rel != "" {
			path += "/" + rel
		}
		ops = append(ops, func(b *sftpbatch.Batch) { b.Rmdir(path) })
	}
	// The first batch: keys/ and config.
	for _, n := range ls.files["keys"] {
		ops = append(ops, func(b *sftpbatch.Batch) { b.Remove(ls.dir + "/keys/" + n) })
		pending++
	}
	if ls.config {
		ops = append(ops, func(b *sftpbatch.Batch) { b.Remove(ls.dir + "/config") })
		pending++
	}
	if ls.dirs["keys"] && !dirty["keys"] {
		rmdir("keys")
	}
	if err := flush(); err != nil {
		return deleted, err
	}
	for _, rel := range append(append([]string{}, ls.dataDirs...), "index", "snapshots", "locks") {
		for _, n := range ls.files[rel] {
			if err := rm(rel, n); err != nil {
				return deleted, err
			}
		}
	}
	if err := flush(); err != nil {
		return deleted, err
	}
	for _, rel := range ls.dataDirs {
		if !dirty[rel] {
			rmdir(rel)
		}
	}
	dataEmpty := len(ls.unexpected) == 0 || !anyPrefix(ls.unexpected, "data/")
	if ls.dirs["data"] && dataEmpty {
		rmdir("data")
	}
	for _, rel := range []string{"index", "snapshots", "locks"} {
		if ls.dirs[rel] && !dirty[rel] {
			rmdir(rel)
		}
	}
	if len(ls.unexpected) == 0 {
		rmdir("")
	}
	return deleted, flush()
}

func anyPrefix(list []string, prefix string) bool {
	for _, s := range list {
		if strings.HasPrefix(s, prefix) {
			return true
		}
	}
	return false
}

// PurgeDue runs the purges archive-purge --due makes: none unless
// archive.auto_purge is on. Then, first, every purge that stopped after
// its first delete batch is completed; then every held archive whose
// hold period is over is purged, within auto-purge's limits (plan 6.4
// guard 8): at most AutoPurgePerDay purges a day (UTC), and none of the
// archives due on a day on which more than AutoPurgeDuePercent of all
// archives fell due. A purge its guards refuse is noted; nothing else
// stops the others.
func PurgeDue(ctx context.Context, env PurgeEnv) ([]PurgeOutcome, error) {
	out := []PurgeOutcome{}
	if !env.AutoPurge {
		return out, nil
	}
	p := env.Paths
	entries, err := ReadLedger(p)
	if err != nil {
		return nil, err
	}
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if err != nil {
		return nil, err
	}
	if err := ownerProblems(problems); err != nil {
		return nil, fmt.Errorf("no archive was purged: %w", err)
	}
	now := env.Now()
	today := now.UTC().Format("2006-01-02")
	doneToday := 0
	for _, e := range entries {
		if e.Event == EventPurgeDone && e.By == AutoPurgeActor && strings.HasPrefix(e.At, today) {
			doneToday++
		}
	}
	states := purgeStates(entries)
	resumable := map[string]bool{}
	var resume []string
	for aid, st := range states {
		if st.deleting && config.ValidArchiveID(aid) {
			resumable[aid] = true
			resume = append(resume, aid)
		}
	}
	sort.Strings(resume)
	for _, aid := range resume {
		o := PurgeOutcome{Archive: aid, LastName: states[aid].start.Detail["last_name"]}
		if _, err := Purge(ctx, env, PurgeRequest{AID: aid, Actor: AutoPurgeActor, auto: true}); err != nil {
			o.Error = err.Error()
		} else {
			o.Purged, o.Note = true, "an unfinished purge was completed"
		}
		out = append(out, o)
	}

	type due struct {
		o   keys.Owner
		day string
	}
	var candidates []due
	perDay := map[string]int{}
	for _, o := range owners {
		if resumable[o.AID] {
			continue
		}
		m, err := readMeta(index.NewWriter(p.Index(o.AID)))
		if err != nil || m.State != StateHeld || m.HeldSince <= 0 {
			continue
		}
		at := m.HeldSince + int64(env.HoldDays)*86400
		day := time.Unix(at, 0).UTC().Format("2006-01-02")
		perDay[day]++
		if at <= now.Unix() && m.HeldReason != HeldOwnerChanged {
			candidates = append(candidates, due{o: o, day: day})
		}
	}
	for _, c := range candidates {
		o := PurgeOutcome{Archive: c.o.AID, LastName: c.o.DomainName}
		switch {
		case perDay[c.day]*100 > AutoPurgeDuePercent*len(owners):
			o.Note = fmt.Sprintf("not purged automatically: %d of %d archives fell due on %s, more than %d%%; an administrator purges them", perDay[c.day], len(owners), c.day, AutoPurgeDuePercent)
		case doneToday >= AutoPurgePerDay:
			o.Note = fmt.Sprintf("not purged today: auto-purge purges at most %d archives a day", AutoPurgePerDay)
		default:
			_, err := Purge(ctx, env, PurgeRequest{AID: c.o.AID, Actor: AutoPurgeActor, auto: true})
			var refused *PurgeRefused
			switch {
			case errors.As(err, &refused):
				o.Note = "not purged: " + refused.Reason
			case err != nil:
				o.Error = err.Error()
			default:
				o.Purged = true
				doneToday++
			}
		}
		out = append(out, o)
	}
	return out, nil
}
