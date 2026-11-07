package archive

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"
	"unicode/utf8"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/restore"
)

// RestoreRequest is one restore of archived mail (plan 5.5). Exactly one
// of AID (an administrator's restore: a held archive, or one whose
// binding another archive carries too, into any live subscription) and
// Domain (a live archived domain, into a mailbox of its subscription) is
// set. Into is the target login local@domain. Request is the restore id
// (generated when empty). OtherAccountOK and ConfirmAccount (the login of
// the account the archive records) are needed when the target belongs to
// another account.
type RestoreRequest struct {
	AID, Domain string
	Scope
	Into           string
	Request        string
	IgnoreQuota    bool
	OtherAccountOK bool
	ConfirmAccount string
}

// RestoreRepo is what a restore needs of the archive repository
// (restic.ArchiveRepo): the snapshot listing and a read-back.
type RestoreRepo interface {
	ListSnapshotFiles(ctx context.Context) ([]string, error)
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
}

// RestoreEnv is what a restore runs with. Prefix is mail_folder_prefix;
// StageDir is archive.stage_dir, below which every archive's stage was
// backed up (the snapshot's own path is used when the listing gives it);
// RestoreDir is <state_dir>/restore, where the restore stages; Repo opens
// the archive's repository.
type RestoreEnv struct {
	Paths      Paths
	Inv        inventory.Inventory
	Locator    locator.Pattern
	Dovecot    *dovecot.Client
	Prefix     string
	StageDir   string
	RestoreDir string
	Repo       func(o keys.Owner) (RestoreRepo, error)
	Now        func() time.Time
}

// RestoredFolder is one folder of a restore's result: its name in the
// target mailbox, what was staged for it and what Dovecot then counted.
type RestoredFolder struct {
	Name     string `json:"name"`
	Staged   int    `json:"staged"`
	Imported int    `json:"imported"`
}

// NotRestored is a content a restore could not bring back, and why
// (NotRestored* reasons).
type NotRestored struct {
	SHA    string `json:"sha"`
	Reason string `json:"reason"`
}

// The reasons of a content that was not restored.
const (
	// The restored file's bytes do not hash to its name.
	NotRestoredMismatch = "read-back mismatch"
	// The snapshot was read and the file did not arrive.
	NotRestoredMissing = "missing from snapshot"
	// The repository does not list the snapshot.
	NotRestoredNoSnapshot = "snapshot not in the repository"
	// The snapshot's restore failed as a whole, or the content is lost and
	// the listing was not clean, so its snapshot is not read.
	NotRestoredUnreadable = "snapshot could not be read"
)

// RestoreResult is what archive-restore prints (contract 4.3). Error is
// set, and the command exits 1, when any content was not restored or any
// folder came back short; what did arrive stays in place.
type RestoreResult struct {
	Domain       string           `json:"domain"`
	Unit         string           `json:"unit"`
	Archive      string           `json:"archive"`
	From         []string         `json:"from"`
	DomainTarget string           `json:"domain_target"`
	Mailbox      string           `json:"mailbox"`
	RestoredTo   string           `json:"restored_to"`
	Messages     int              `json:"messages"`
	Bytes        uint64           `json:"bytes"`
	Snapshots    int              `json:"snapshots"`
	Folders      []RestoredFolder `json:"folders"`
	NotRestored  []NotRestored    `json:"not_restored"`
	Error        string           `json:"error,omitempty"`
}

// UnitArchive is the unit of every archive result.
const UnitArchive = "archive"

// EventRestoreOtherAccount is the ledger line of a restore into a mailbox
// of another account than the archive records.
const EventRestoreOtherAccount = "restore-other-account"

// The waits of a restore: the archive's use.lock (held exclusively only
// by a purge) and the target mailbox's lock.
var (
	UseLockWait     = 2 * time.Minute
	MailboxLockWait = 2 * time.Minute
)

// checkSpace is restore.CheckSpace; a variable so that tests stand in a
// full file system.
var checkSpace = restore.CheckSpace

var requestRE = regexp.MustCompile(`^([0-9]{8})[0-9]{6}-([0-9a-f]{24})$`)

// newRequestID is a restore id for now: UTC YYYYMMDDHHMMSS, "-", 24 hex.
func newRequestID(now time.Time) (string, error) {
	b := make([]byte, 12)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return now.UTC().Format("20060102150405") + "-" + hex.EncodeToString(b), nil
}

// UsePath is the archive's use.lock: restores share it, a purge takes it
// alone.
func (p Paths) UsePath(aid string) string { return filepath.Join(p.Dir(aid), "use.lock") }

// ExemptDir is where restores register the folders they created in the
// mailboxes of the domain with GUID guid (plan 5.5 step 9).
func (p Paths) ExemptDir(guid string) string { return filepath.Join(p.archiveState(), "exempt", guid) }

// lockUse takes the archive's use.lock shared, waiting up to wait for a
// purge that holds it.
func lockUse(p Paths, aid string, wait time.Duration) (func(), error) {
	if err := privateDir(p.Dir(aid)); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(p.UsePath(aid), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	deadline := time.Now().Add(wait)
	for {
		err := syscall.Flock(int(f.Fd()), syscall.LOCK_SH|syscall.LOCK_NB)
		if err == nil {
			return func() { syscall.Flock(int(f.Fd()), syscall.LOCK_UN); f.Close() }, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, fmt.Errorf("use.lock of archive %s: %w", aid, err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			return nil, fmt.Errorf("archive %s is %w: a purge holds its use.lock; nothing was restored", aid, ErrBusy)
		}
		time.Sleep(lockPoll)
	}
}

// localRE is the core's local-part rule (contract 4.3), which the copy
// also applies to the mailboxes it lists (plan 5.1 step 4).
var localRE = regexp.MustCompile(`^[a-z0-9][a-z0-9._+-]{0,63}$`)

// ValidMailLogin accepts a target login local@domain (contract 4.3): a
// local part of lower-case letters, digits and ._+- not starting with
// one of those signs, and a valid domain.
func ValidMailLogin(s string) bool {
	local, domain, ok := strings.Cut(s, "@")
	return ok && localRE.MatchString(local) && config.ValidDomain(domain)
}

// refuse is a refusal before anything was restored.
func refuse(format string, a ...any) error {
	return fmt.Errorf(format+"; nothing was restored", a...)
}

// Restore restores archived mail into a new folder of a live mailbox
// (plan 5.5). It never writes an index: it reads the selection in one
// read-only transaction and closes the index before any download. The
// result is nil when the restore was refused or failed before anything
// arrived; otherwise it names what arrived, and its Error what did not.
func Restore(ctx context.Context, env RestoreEnv, req RestoreRequest) (*RestoreResult, error) {
	now := env.Now()
	if req.Request == "" {
		id, err := newRequestID(now)
		if err != nil {
			return nil, err
		}
		req.Request = id
	}
	rm := requestRE.FindStringSubmatch(req.Request)
	if rm == nil {
		return nil, fmt.Errorf("restore id %q must be YYYYMMDDHHMMSS-<24 hex>", req.Request)
	}
	day, err := time.Parse("20060102", rm[1])
	if err != nil {
		return nil, fmt.Errorf("restore id %q: %v", req.Request, err)
	}

	// 1. Refusals, before any external command.
	o, err := restoreArchive(env, req)
	if err != nil {
		return nil, err
	}
	aid := o.AID
	var m index.Meta
	if err := index.Read(env.Paths.Index(aid), func(r *index.ReadTx) error {
		var err error
		m, err = r.Meta()
		return err
	}); err != nil {
		return nil, fmt.Errorf("archive %s: %w", aid, err)
	}
	switch m.State {
	case StateActive:
	case StateHeld:
		if req.AID == "" {
			return nil, refuse("the archive of %s is held (%s): an administrator restores it by its archive id", req.Domain, m.HeldReason)
		}
	case StateFrozen:
		return nil, refuse("archive %s is frozen: no restore runs while it is frozen", aid)
	default:
		return nil, refuse("archive %s is %s", aid, m.State)
	}
	local, tdom, ok := strings.Cut(req.Into, "@")
	if !ok || !ValidMailLogin(req.Into) {
		return nil, fmt.Errorf("target %q is not a mail login local@domain", req.Into)
	}
	// An administrator restores a held archive, or one whose binding
	// another archive carries too, into any live subscription; every
	// other restore stays in the subscription that holds the domain.
	anywhere := false
	if req.AID != "" {
		_, _, lerr := Locate(env.Paths, o.Binding)
		anywhere = m.State == StateHeld || errors.Is(lerr, ErrDuplicateBinding)
	}
	sub, err := targetSubscription(env.Inv, o, req, tdom, anywhere)
	if err != nil {
		return nil, err
	}
	box, err := env.Locator.Find(tdom, local)
	if err != nil {
		return nil, refuse("%s is not a live mailbox: %v", req.Into, err)
	}
	other := sub.Owner == nil || sub.Owner.ID != o.Account.ID
	if other {
		if !req.OtherAccountOK || req.ConfirmAccount != o.Account.Login {
			return nil, refuse("%s belongs to another account than the one archive %s records (%s); restoring into it needs --other-account-ok and --confirm-account %s",
				req.Into, aid, o.Account.Login, o.Account.Login)
		}
	}

	releaseUse, err := lockUse(env.Paths, aid, UseLockWait)
	if err != nil {
		return nil, err
	}
	defer releaseUse()
	unlock, err := job.LockMailbox(ctx, env.Paths.State, box.Login, MailboxLockWait)
	if err != nil {
		if errors.Is(err, job.ErrMailboxBusy) {
			return nil, fmt.Errorf("%w; nothing was restored, try again in a few minutes", err)
		}
		return nil, err
	}
	defer unlock()

	// 2. Select, from the index read-only, closed before anything else,
	// into a file in the restore's stage (plan 3.4).
	stage, done, err := restore.NewStage(env.RestoreDir, restore.ArchiveStagePrefix+req.Request+"-")
	if err != nil {
		return nil, err
	}
	defer done()
	sel, err := selectItems(env.Paths.Index(aid), req.Scope, filepath.Join(stage, "selection"))
	if err != nil {
		return nil, refuse("%v", err)
	}
	if sel.count == 0 {
		return nil, fmt.Errorf("%w: the selection of mailbox %d of archive %s holds no message", errNothingSelected, req.Mbx, aid)
	}
	plan, err := planFolders(sel, env.Prefix)
	if err != nil {
		return nil, refuse("%v", err)
	}

	res := &RestoreResult{
		Domain: m.DomainName, Unit: UnitArchive, Archive: aid, DomainTarget: tdom, Mailbox: local,
		Folders: []RestoredFolder{}, NotRestored: []NotRestored{},
	}
	for _, l := range sel.locals {
		res.From = append(res.From, l+"@"+m.DomainName)
	}
	srcLocal := sel.locals[len(sel.locals)-1]
	if tdom == m.DomainName && local == srcLocal {
		res.RestoredTo = env.Prefix + fmt.Sprintf("Restored archive %s %s", day.Format("2006-01-02"), rm[2][:8])
	} else {
		res.RestoredTo = env.Prefix + fmt.Sprintf("Restored archive of %s %s %s", strings.ReplaceAll(srcLocal, ".", "-"), day.Format("2006-01-02"), rm[2][:8])
	}
	target := res.RestoredTo
	res.Bytes = sel.bytes

	dv := env.Dovecot
	yes, err := dv.ListUTF8(ctx)
	if err != nil {
		return nil, fmt.Errorf("cannot tell whether Dovecot stores folder names in UTF-8 (doveadm config -h mailbox_list_utf8): %v; nothing was restored", err)
	}
	for k, f := range plan {
		f.dir = stageDir(f.comps, yes)
		plan[k] = f
	}
	// 6. The target folder must be new: never into an existing folder.
	if err := dv.List(ctx, box.Login, func(name string) error {
		if strings.HasPrefix(name, target) {
			return fmt.Errorf("folder %q already exists in %s (it may be from an earlier, possibly incomplete restore with this id); delete or rename it, or restore with another id", target, box.Login)
		}
		return nil
	}); err != nil {
		return nil, err
	}
	// 3. Quota and space.
	if err := checkQuota(ctx, dv, box.Login, res.Bytes, req.IgnoreQuota); err != nil {
		return nil, err
	}
	if err := checkSpace(res.Bytes, uint64(sel.count+2*len(plan)+8), env.RestoreDir, box.Path); err != nil {
		return nil, refuse("%v", err)
	}

	// 4. Fetch, grouped by snapshot, through a fresh cache.
	repo, err := env.Repo(o)
	if err != nil {
		return nil, err
	}
	files, err := repo.ListSnapshotFiles(ctx)
	if err != nil {
		return nil, fmt.Errorf("listing the snapshots of archive %s: %w; nothing was restored", aid, err)
	}
	listing, err := repo.SnapshotsJSON(ctx)
	if err != nil {
		return nil, fmt.Errorf("listing the snapshots of archive %s: %w; nothing was restored", aid, err)
	}
	clean := listing.Clean(files)
	listed := map[string]bool{}
	for _, id := range files {
		listed[id] = true
	}
	paths := map[string]string{}
	for _, s := range listing.Snapshots {
		if len(s.Paths) == 1 {
			paths[s.ID] = s.Paths[0]
		}
	}

	if other {
		if err := AppendLedger(env.Paths, Entry{Event: EventRestoreOtherAccount, AID: aid, Binding: m.Binding,
			From: o.Account.Login, To: ownerLogin(sub), Detail: map[string]string{"request": req.Request, "into": req.Into}}, now); err != nil {
			return nil, err
		}
	}
	rb, err := repo.ReadBack()
	if err != nil {
		return nil, err
	}
	defer rb.Close()
	// 4 and 5. Fetch, one snapshot group of the selection file at a time,
	// and build the Maildir from what arrived.
	maildir := filepath.Join(stage, "Maildir")
	fr, err := fetchAndBuild(ctx, rb, sel, stage, maildir, plan, func(id string) (string, string) {
		if !listed[id] {
			return "", NotRestoredNoSnapshot
		}
		dir := paths[id]
		if dir == "" {
			dir = filepath.Join(env.StageDir, aid, "stage")
		}
		return dir, ""
	}, clean)
	if err != nil {
		return nil, err
	}
	res.Snapshots = fr.groups
	staged, failed := fr.staged, fr.failed
	sort.Slice(failed, func(i, j int) bool { return failed[i].SHA < failed[j].SHA })
	res.NotRestored = append(res.NotRestored, failed...)
	var notes []string
	if fr.lost > 0 {
		notes = append(notes, fmt.Sprintf("%d of %d messages were not restored: %s", fr.lost, sel.count, reasons(fr.lostBy)))
	}
	total := 0
	for _, n := range staged {
		total += n
	}
	if total == 0 {
		res.Error = strings.Join(notes, "; ") + "; nothing was imported"
		return res, nil
	}
	if err := restore.ChownStage(stage, box.UID, box.GID); err != nil {
		return nil, err
	}

	// 7. Import.
	im := dovecot.Import{Login: box.Login, Source: maildir, Target: target, UTF8: yes, ErrorScope: stage, Deadline: -1}
	if err := dv.Import(ctx, im); err != nil {
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		derr := removeTarget(cctx, dv, box.Login, target)
		if errors.Is(err, dovecot.ErrUsage) {
			err = fmt.Errorf("Dovecot refused the folder %q or a folder below it (%v)", target, err)
		}
		if derr != nil {
			return nil, fmt.Errorf("%v; removing the partial folder %q also failed: %v", err, target, derr)
		}
		return nil, fmt.Errorf("%v; the partial folder %q was removed, so nothing was restored", err, target)
	}

	// 8. Verify per folder; what arrived stays. The folders' GUIDs are what
	// step 9 registers, so a failed status is read once more, on a fresh
	// context, before the restore gives up on counting and registering.
	guid := domainGUID(env.Inv, sub, tdom)
	fields := []string{"messages", "guid"}
	status, err := dv.Status(ctx, box.Login, fields, target+"*")
	if err != nil {
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		status, err = dv.Status(cctx, box.Login, fields, target+"*")
		cancel()
	}
	if err != nil {
		msg := fmt.Sprintf("the import ran, but its folders could not be counted: %v", err)
		if guid != "" {
			msg += fmt.Sprintf("; the restored folders in %s are not registered as exempt from removal", target)
		}
		res.Error = strings.Join(append(notes, msg), "; ")
		return res, nil
	}
	got := map[string]int{}
	sep := separator(env.Prefix)
	seenSep := false
	var created []string
	for _, st := range status {
		if st.Name == target {
			created = append(created, st.GUID)
			continue
		}
		s, rest, ok := dovecot.Below(target, st.Name)
		if !ok {
			continue
		}
		if !seenSep {
			sep, seenSep = s, true
		}
		created = append(created, st.GUID)
		got[foldKey(strings.ReplaceAll(rest, s, "."))] += st.Messages
	}
	order := make([]string, 0, len(staged))
	for k := range staged {
		order = append(order, k)
	}
	sort.Strings(order)
	var short []string
	for _, k := range order {
		name := target + sep + strings.ReplaceAll(k, ".", sep)
		n := got[foldKey(k)]
		res.Folders = append(res.Folders, RestoredFolder{Name: name, Staged: staged[k], Imported: n})
		res.Messages += n
		if n < staged[k] {
			short = append(short, fmt.Sprintf("%q %d of %d", name, n, staged[k]))
		}
	}
	if len(short) > 0 {
		notes = append(notes, "the import brought back fewer messages than were staged: "+strings.Join(short, ", "))
	}

	// 9. Register the folders as exempt from removal for the target domain.
	if guid != "" {
		if err := registerExempt(env.Paths, guid, local, req.Request, created, now); err != nil {
			notes = append(notes, fmt.Sprintf("the restored folders could not all be registered as exempt from removal: %v", err))
		}
	}
	switch {
	case len(notes) == 0:
	case fr.lost > 0:
		res.Error = strings.Join(notes, "; ") + fmt.Sprintf("; the other %d are in %s", res.Messages, target)
	default:
		res.Error = strings.Join(notes, "; ") + fmt.Sprintf("; %d messages are in %s", res.Messages, target)
	}
	return res, nil
}

// restoreArchive finds the archive a request names. By domain: the live
// archived domain's GUID in the inventory, located among the owner files
// (a binding two archives carry is refused: only an administrator, by
// archive id, restores one of them). By archive id: its owner file.
func restoreArchive(env RestoreEnv, req RestoreRequest) (keys.Owner, error) {
	if (req.AID == "") == (req.Domain == "") {
		return keys.Owner{}, errors.New("a restore names exactly one of an archive id and a domain")
	}
	if req.AID != "" {
		o, err := keys.ReadOwner(env.Paths.Keys, req.AID)
		if err != nil {
			return keys.Owner{}, err
		}
		if o.IsRetired() {
			return keys.Owner{}, refuse("archive %s was retired into %s: restore from that archive", o.AID, o.Retired.Into)
		}
		// Frozen is refused for everyone (ruling 020): the inventory says so
		// before the next run commits it to the index's meta.
		if _, d, ok := env.Inv.ArchivedDomain(o.Binding); ok && d.State == StateFrozen {
			return keys.Owner{}, refuse("archiving of %s is frozen: no restore runs while it is frozen", d.Name)
		}
		return o, nil
	}
	var guid string
	for _, s := range env.Inv.Subscriptions {
		if s.Archive == nil || s.ArchiveInvalid != "" {
			continue
		}
		for _, d := range s.Archive.Domains {
			if d.Name == req.Domain {
				if d.State == StateFrozen {
					return keys.Owner{}, refuse("archiving of %s is frozen: no restore runs while it is frozen", req.Domain)
				}
				guid = d.GUID
			}
		}
	}
	if guid == "" {
		return keys.Owner{}, refuse("%s is not an archived domain of the inventory; an administrator restores its archive by its archive id", req.Domain)
	}
	o, found, err := Locate(env.Paths, guid)
	var dup *DuplicateBindingError
	switch {
	case errors.As(err, &dup):
		return keys.Owner{}, refuse("the archives %s all carry domain %s: an administrator restores one of them by its archive id", strings.Join(dup.AIDs, ", "), req.Domain)
	case err != nil:
		return keys.Owner{}, err
	case !found:
		return keys.Owner{}, refuse("%s has no archive yet", req.Domain)
	}
	return o, nil
}

// removeTarget removes the target folder of a failed import and every
// folder below it. doveadm import creates only the folders below the
// target (<target>.INBOX, <target>.Sent, ...), so the target itself may not
// exist; the folders are listed and removed deepest first, each one that
// is already gone (a removal of its parent took it) is no error.
func removeTarget(ctx context.Context, dv *dovecot.Client, login, target string) error {
	var names []string
	if err := dv.List(ctx, login, func(name string) error {
		if _, _, below := dovecot.Below(target, name); below || name == target {
			names = append(names, name)
		}
		return nil
	}); err != nil {
		return err
	}
	sort.Slice(names, func(i, j int) bool { return len(names[i]) > len(names[j]) })
	var errs []error
	for _, n := range names {
		if err := dv.MailboxDelete(ctx, login, n); err != nil && !errors.Is(err, dovecot.ErrNoMailbox) {
			errs = append(errs, fmt.Errorf("%q: %w", n, err))
		}
	}
	return errors.Join(errs...)
}

// targetSubscription is the live subscription that receives the mail:
// the subscription that now holds the archived domain, and the target
// must be one of its mail domains; anywhere (an administrator's restore
// of a held archive or of a duplicated binding), the subscription of the
// target's mail domain, whichever it is.
func targetSubscription(inv inventory.Inventory, o keys.Owner, req RestoreRequest, tdom string, anywhere bool) (inventory.Subscription, error) {
	if anywhere {
		s, ok := inv.ByMailDomain(tdom)
		if !ok {
			return inventory.Subscription{}, refuse("no subscription in the inventory has mail domain %s", tdom)
		}
		return s, nil
	}
	s, _, ok := inv.ArchivedDomain(o.Binding)
	if !ok {
		return inventory.Subscription{}, refuse("the domain of archive %s (%s) is not an archived domain of the inventory", o.AID, o.DomainName)
	}
	for _, d := range s.MailDomains {
		if d == tdom {
			return s, nil
		}
	}
	return inventory.Subscription{}, refuse("%s is not a mailbox of subscription %s, which holds %s", req.Into, s.Name, o.DomainName)
}

func ownerLogin(s inventory.Subscription) string {
	if s.Owner == nil {
		return ""
	}
	return s.Owner.Login
}

// domainGUID is the GUID of the target's mail domain when the inventory
// gives one: the archive object of its subscription names it, archived
// or frozen; for a domain whose archiving is off, domains_off names it
// (plan 5.5 step 9: the exempt directory exists whether or not the
// domain is archived). When neither does (an adapter that gives no names
// in domains_off, or a list that cannot be used), its restore folders are
// protected by their generated names only (plan 5.3 R2).
func domainGUID(inv inventory.Inventory, sub inventory.Subscription, tdom string) string {
	if sub.Archive != nil && sub.ArchiveInvalid == "" {
		for _, d := range sub.Archive.Domains {
			if d.Name == tdom {
				return d.GUID
			}
		}
	}
	return inv.DomainOffGUID(tdom)
}

// checkQuota refuses a restore larger than the room left under the
// target's STORAGE quota (doveadm quota get, KiB). A quota that cannot be
// read is never taken as no limit: the restore is refused, unless
// ignore (an administrator's --ignore-quota).
func checkQuota(ctx context.Context, dv *dovecot.Client, login string, size uint64, ignore bool) error {
	if ignore {
		return nil
	}
	q, err := dv.QuotaGet(ctx, login)
	if err != nil {
		return refuse("the quota of %s cannot be read (%v), so the restore could exceed it; an administrator can restore with --ignore-quota", login, err)
	}
	left, limited := dovecot.StorageLeft(q)
	if !limited || uint64(left) >= size {
		return nil
	}
	var limit int64 = -1
	for _, r := range q {
		if r.Type == "STORAGE" && r.Limit >= 0 && (limit < 0 || r.Limit < limit) {
			limit = r.Limit
		}
	}
	return refuse("the restore would exceed the mailbox's quota of %s (%s needed, %s free)",
		humanBytes(uint64(limit)*1024), humanBytes(size), humanBytes(uint64(left)))
}

// humanBytes formats n in binary units, for messages.
func humanBytes(n uint64) string {
	const unit = 1024
	if n < unit {
		return fmt.Sprintf("%d B", n)
	}
	div, exp := uint64(unit), 0
	for m := n / unit; m >= unit; m /= unit {
		div *= unit
		exp++
	}
	return fmt.Sprintf("%.1f %ciB", float64(n)/float64(div), "KMGTPE"[exp])
}

// separator is the live namespace's hierarchy separator as the prefix
// shows it: "/" when it ends in "/", else Maildir++'s ".".
func separator(prefix string) string {
	if strings.HasSuffix(prefix, "/") {
		return "/"
	}
	return "."
}

// stagedFolder is where the items of one archived folder go in the
// stage: key is its name below the target as Dovecot reports it, with "."
// between levels ("INBOX" for the source INBOX, which Dovecot imports as
// <target>.INBOX, amendment A5); comps are its validated components (none
// for INBOX); dir is its directory in the staged Maildir ("" for INBOX).
type stagedFolder struct {
	key   string
	comps []string
	dir   string
}

// foldKey is the key Dovecot tells folders apart by: INBOX in any case is
// INBOX.
func foldKey(k string) string {
	if strings.EqualFold(k, "INBOX") {
		return "INBOX"
	}
	return k
}

// planFolders maps every folder of the selection to its place in the
// stage. Folder names come from manifests, so each component is checked
// again before it becomes a directory name: not empty, not "." or "..",
// no "/" and no "." (a component boundary in the stage), no leading "~"
// and no control character, valid UTF-8, at most 255 bytes encoded
// (Dovecot refuses the others, D8). Two folders of one name share it.
func planFolders(sel *selection, prefix string) (map[index.GUID]stagedFolder, error) {
	sep := separator(prefix)
	out := map[index.GUID]stagedFolder{}
	for g, name := range sel.folders {
		rest := name
		if !strings.EqualFold(name, "INBOX") {
			if prefix != "" {
				r, ok := strings.CutPrefix(name, prefix)
				if !ok {
					return nil, fmt.Errorf("archived folder %q is outside the namespace %q", name, prefix)
				}
				rest = r
			}
		}
		if strings.EqualFold(rest, "INBOX") {
			out[g] = stagedFolder{key: "INBOX"}
			continue
		}
		comps := strings.Split(rest, sep)
		for _, c := range comps {
			if err := checkComponent(c); err != nil {
				return nil, fmt.Errorf("archived folder %q cannot be restored under that name: %v", name, err)
			}
		}
		out[g] = stagedFolder{key: strings.Join(comps, "."), comps: comps}
	}
	return out, nil
}

func checkComponent(c string) error {
	switch {
	case c == "":
		return errors.New("an empty level")
	case c == "." || c == "..":
		return fmt.Errorf("a level %q", c)
	case strings.ContainsAny(c, "/."):
		return fmt.Errorf("a level %q holding / or .", c)
	case strings.HasPrefix(c, "~"):
		return fmt.Errorf("a level %q starting with ~", c)
	case !utf8.ValidString(c):
		return fmt.Errorf("a level %q that is not UTF-8", c)
	case len(dovecot.EncodeMUTF7(c)) > 255 || len(c) > 255:
		return errors.New("a level longer than 255 bytes")
	}
	for _, r := range c {
		if unicode.IsControl(r) {
			return fmt.Errorf("a level %q holding a control character", c)
		}
	}
	return nil
}

// stageDir is the folder's directory in the staged Maildir++, in the
// store's encoding: UTF-8 when Dovecot said so, modified UTF-7 otherwise.
func stageDir(comps []string, utf8Store bool) string {
	if len(comps) == 0 {
		return ""
	}
	enc := make([]string, len(comps))
	for i, c := range comps {
		enc[i] = c
		if !utf8Store {
			enc[i] = dovecot.EncodeMUTF7(c)
		}
	}
	return "." + strings.Join(enc, ".")
}

// fetched is what fetchAndBuild brought back: the messages staged per
// folder key, each content that was not restored with its reason, how
// many messages were not restored (lost) and why (lostBy), and how many
// snapshots were read.
type fetched struct {
	staged map[string]int
	failed []NotRestored
	lost   int
	lostBy map[string]int
	groups int
}

// fetchAndBuild reads the selection file back one snapshot group at a
// time. Each group's contents are restored with one restic restore
// (include lines /c/<h2>/<sha>, relative to the stage, through the
// read-back's fresh cache) into <stage>/raw/<n>, every file that arrived
// is hashed, and the group's items are built into the staged Maildir
// before the next group is read, so only one group is held in memory.
// where gives a snapshot's stage directory, or the reason it is not read.
// A lost content is attempted only when the listing is clean.
func fetchAndBuild(ctx context.Context, rb *restic.ReadBack, sel *selection, stage, maildir string, plan map[index.GUID]stagedFolder, where func(id string) (string, string), clean bool) (fetched, error) {
	out := fetched{staged: map[string]int{}, lostBy: map[string]int{}}
	made := map[string]bool{}
	err := sel.eachGroup(func(snap uint32, first int, items []item) error {
		failed := map[index.SHA]string{}
		var ask []string
		seen := map[index.SHA]bool{}
		dir, why := where(sel.snaps[snap].id.String())
		for _, it := range items {
			if seen[it.sha] {
				continue
			}
			seen[it.sha] = true
			switch {
			case why != "":
				failed[it.sha] = why
			case it.lost && !clean:
				failed[it.sha] = NotRestoredUnreadable
			default:
				ask = append(ask, it.sha.String())
			}
		}
		got := map[index.SHA]string{}
		if len(ask) > 0 {
			out.groups++
			if err := os.MkdirAll(filepath.Join(stage, "raw"), 0o700); err != nil {
				return err
			}
			raw := filepath.Join(stage, "raw", strconv.FormatUint(uint64(snap), 10))
			if err := fetchGroup(ctx, rb, sel.snaps[snap].id.String(), dir, raw, ask, got, failed); err != nil {
				return err
			}
		}
		for sha, why := range failed {
			out.failed = append(out.failed, NotRestored{SHA: sha.String(), Reason: why})
		}
		for _, it := range items {
			if why, ok := failed[it.sha]; ok {
				out.lost++
				out.lostBy[why]++
			}
		}
		return build(maildir, items, first, plan, got, made, out.staged)
	})
	return out, err
}

// fetchGroup restores the contents ask of snapshot id (its stage
// directory dir) into raw: each content whose file arrived and hashes to
// its name goes into got, each other one into failed with its reason. A
// restore that failed as a whole (restic's fatal errors: nothing was
// read) fails every content as "snapshot could not be read"; one that
// ran past files it could not read fails those as "missing from
// snapshot".
func fetchGroup(ctx context.Context, rb *restic.ReadBack, id, dir, raw string, ask []string, got, failed map[index.SHA]string) error {
	res, err := rb.RestoreInclude(ctx, id, dir, raw, ask)
	if ctx.Err() != nil {
		return ctx.Err()
	}
	var ee *restic.ExitError
	if err != nil && !errors.As(err, &ee) {
		return err
	}
	if err != nil && res.Requested == 0 {
		for _, s := range ask {
			sha, _ := index.ParseSHA(s)
			failed[sha] = NotRestoredUnreadable
		}
		return nil
	}
	for _, s := range res.Missing {
		sha, _ := index.ParseSHA(s)
		failed[sha] = NotRestoredMissing
	}
	for _, s := range res.Found {
		sha, _ := index.ParseSHA(s)
		p := filepath.Join(raw, "c", s[:2], s)
		ok, err := hashes(p, s)
		if err != nil {
			return err
		}
		if !ok {
			failed[sha] = NotRestoredMismatch
			continue
		}
		got[sha] = p
	}
	return nil
}

// hashes reports whether the regular file p (never followed through a
// symlink) hashes to sha.
func hashes(p, sha string) (bool, error) {
	f, err := os.OpenFile(p, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		if errors.Is(err, syscall.ELOOP) {
			return false, nil
		}
		return false, err
	}
	defer f.Close()
	st, err := f.Stat()
	if err != nil {
		return false, err
	}
	if !st.Mode().IsRegular() {
		return false, nil
	}
	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return false, err
	}
	return hex.EncodeToString(h.Sum(nil)) == sha, nil
}

// build adds the items of one snapshot group (first is the position of
// its first item in the selection) to the staged Maildir++ at maildir:
// each fetched item a file <received>.R<n>.relical,S=<size>:2,<flags> in
// cur/ of its folder (n its position in the selection, so the name is
// unique in the stage and no file is renamed by Dovecot and left out), a
// hard link of its fetched file, or a copy when that file is used already
// (two instances of one content keep their own received dates; a content
// is held by one snapshot, so by one group), with its mtime the received
// date. made records the folders created, staged counts the items staged
// per folder key.
func build(maildir string, items []item, first int, plan map[index.GUID]stagedFolder, fetched map[index.SHA]string, made map[string]bool, staged map[string]int) error {
	used := map[index.SHA]bool{}
	for i, it := range items {
		src, ok := fetched[it.sha]
		if !ok {
			continue
		}
		f := plan[it.folder]
		dir := filepath.Join(maildir, f.dir)
		if !made[dir] {
			for _, sub := range []string{"cur", "new", "tmp"} {
				if err := os.MkdirAll(filepath.Join(dir, sub), 0o700); err != nil {
					return err
				}
			}
			if f.dir != "" {
				if err := os.WriteFile(filepath.Join(dir, "maildirfolder"), nil, 0o600); err != nil {
					return err
				}
			}
			made[dir] = true
		}
		recv := it.received
		if recv < 0 {
			recv = 0
		}
		name := fmt.Sprintf("%d.R%d.relical,S=%d:2,%s", recv, first+i+1, it.size, index.FlagString(it.flags))
		dst := filepath.Join(dir, "cur", name)
		if used[it.sha] {
			if err := copyFile(src, dst); err != nil {
				return err
			}
		} else if err := os.Link(src, dst); err != nil {
			return err
		}
		used[it.sha] = true
		t := time.Unix(recv, 0)
		if err := os.Chtimes(dst, t, t); err != nil {
			return err
		}
		staged[f.key]++
	}
	return nil
}

func copyFile(src, dst string) error {
	in, err := os.Open(src)
	if err != nil {
		return err
	}
	defer in.Close()
	out, err := os.OpenFile(dst, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		return err
	}
	return out.Close()
}

// reasons sums up why contents were not restored, for the result's error.
func reasons(n map[string]int) string {
	words := map[string]string{
		NotRestoredMismatch:   "their archived copies failed read-back",
		NotRestoredMissing:    "their snapshots no longer hold them",
		NotRestoredNoSnapshot: "their snapshots are not in the repository",
		NotRestoredUnreadable: "their snapshots could not be read",
	}
	var out []string
	for _, r := range []string{NotRestoredMismatch, NotRestoredMissing, NotRestoredNoSnapshot, NotRestoredUnreadable} {
		if n[r] > 0 {
			out = append(out, words[r])
		}
	}
	return strings.Join(out, ", ")
}

// exemptFile is one restore folder registered as exempt from removal.
type exemptFile struct {
	FGUID   string `json:"fguid"`
	Mailbox string `json:"mailbox"`
	Restore string `json:"restore"`
	Created string `json:"created"`
}

// registerExempt writes one file per created folder under the target
// domain's GUID (plan 5.5 step 9): temporary file, fsync, rename,
// directory fsync. The domain's own runs apply them to its index under
// its run.lock, and removal reads them directly, so a restore folder is
// protected from the moment it exists, whatever the user renames it to.
func registerExempt(p Paths, domainGUID, mailbox, request string, fguids []string, now time.Time) error {
	dir := p.ExemptDir(domainGUID)
	if err := privateDir(dir); err != nil {
		return err
	}
	var errs []error
	for _, g := range fguids {
		if !manifest.ValidGUID(g) {
			errs = append(errs, fmt.Errorf("folder GUID %q from Dovecot", g))
			continue
		}
		b, err := json.Marshal(exemptFile{FGUID: g, Mailbox: mailbox, Restore: request, Created: stamp(now)})
		if err != nil {
			return err
		}
		if err := writeAtomic(filepath.Join(dir, g+".json"), append(b, '\n')); err != nil {
			errs = append(errs, err)
		}
	}
	return errors.Join(errs...)
}

// writeAtomic writes path through a temporary file in its directory:
// fsync, rename, directory fsync.
func writeAtomic(path string, b []byte) error {
	dir := filepath.Dir(path)
	f, err := os.CreateTemp(dir, "."+filepath.Base(path)+".tmp-*")
	if err != nil {
		return err
	}
	tmp := f.Name()
	ok := false
	defer func() {
		if !ok {
			os.Remove(tmp)
		}
	}()
	if _, err := f.Write(b); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		return err
	}
	ok = true
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}
