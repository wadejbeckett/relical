package archive

// remove.go is removal (plan 5.3): the removal of archived mail from the
// mailboxes of a copy-and-delete domain, right after the copy of its
// archive in the same process and under the same run.lock, so the
// listing it relies on is minutes old.
//
// Nothing is removed on the strength of stored state alone. A message is
// removed only when, in this job:
//   - the preconditions hold (R0): a fresh inventory lists the domain
//     active in copy-delete, no alarm is open, the archive key is in the
//     last verified escrow upload, the clock agrees with the
//     destination's, this run listed the mailbox whole, and no grace
//     period runs;
//   - the index holds it live, old enough, not flagged (with
//     keep_flagged), outside every restore folder, with its content
//     confirmed in a snapshot that a clean snapshot listing read now
//     shows (R1, R2);
//   - the content was restored from the destination through a fresh
//     cache and hashed to its name (R5, verify.go);
//   - under the mailbox's lock, its folder still has the same GUID and
//     UIDVALIDITY and is not a restore folder, a listing shows it with the
//     same GUID and received date and (with keep_flagged) unflagged, and
//     its live file hashes to the content read back (R6a-c).
//
// Then the pairs are written to the removal journal (R6d) and expunged by
// dovecot.Expunge, whose query Dovecot re-checks at the moment of removal
// (R6e); a second listing proves what went (R6f), and one transaction
// records it and clears the journal (R6g). Each removed message also gets
// a `removal` manifest line: it is spooled to disk before the index
// records it, and the events snapshot written at the end of the job
// carries it into the repository, as the next run does with a spool a
// stopped job left.

import (
	"bufio"
	"bytes"
	"container/heap"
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
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/escrow"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Read-back groups (R5): at most this many bytes and files each, so the
// proof is minutes old when R6 uses it.
const (
	verifyGroupBytes = 2 << 30
	verifyGroupFiles = 10000
)

// readBackFaultAlarmAt is the count of read-back faults in a row for one
// snapshot that raises an integrity alarm (R5), as for the copy's
// confirmation (5.2 step 4).
const readBackFaultAlarmAt = 3

// removalFields are the fields of the listings L1 and L2 (R6b, R6f): the
// storage id with the GUID in the same fetch, so the live hash (R6c)
// finds the message's file (contract A11).
var removalFields = []string{"uid", "guid", "storageid", "flags", "size.physical", "date.received.unixtime"}

// RemovalOptions are what removal needs beyond the copy's run.
type RemovalOptions struct {
	// Inventory gives an inventory no older than 10 minutes (R0.1).
	Inventory *FreshInventory
	// Clock is the arithmetic clock (contract 4.3): the cut-off, the
	// grace and the spacing. The clock check reads the copy's real
	// clock.
	Clock func() time.Time
	// DestTime reads the destination's time now (R0.4).
	DestTime DestTime
	// NoRemove is --no-remove.
	NoRemove bool
	// NotBefore is when the 20-hour spacing of archive --due lets removal
	// run again (zero: no spacing).
	NotBefore time.Time
	// Plan is the clean-up plan to carry out (5.4), empty for scheduled
	// removal.
	Plan string

	hooks *removalHooks
}

// removalHooks are points tests stop at, and the order of the proofs
// and expunges.
type removalHooks struct {
	// point is called when the job starts ("start") and at the kill
	// points of 9.1: "after-readback", "after-journal", "after-expunge",
	// "before-record", and "after-spool" (the removal lines spooled, the
	// index not yet told).
	point func(name string)
	// event records each read-back, live hash and expunge in order.
	event func(e removalEvent)
}

// The kinds of removalEvent.
const (
	evReadBack = "read-back"
	evHash     = "live-hash"
	evExpunge  = "expunge-batch"
)

// removalEvent is one step of the proof of a removal.
type removalEvent struct {
	Kind  string // evReadBack, evHash, evExpunge
	Snap  string
	SHAs  []string
	FGUID string
	Pairs []dovecot.Pair
}

// Removing is the copy's run, handed to removal at its end (CopyEnv.Remove).
type Removing struct{ c *copier }

// AID is the archive's id.
func (x *Removing) AID() string { return x.c.aid }

// Remove runs removal (plan 5.3) on the archive whose copy just ended,
// and returns what it did. It never fails the copy: whatever stops it is
// its reason.
func (x *Removing) Remove(ctx context.Context, o RemovalOptions) job.Removal {
	rm := &remover{c: x.c, o: o}
	out := rm.run(ctx)
	if rm.cleanup {
		out.Mailboxes = rm.summary(out)
	}
	// The skew the clock check measured, also when it refused.
	x.c.res.ClockSkewSeconds = rm.skew
	return out
}

// remover is one removal job.
type remover struct {
	c   *copier
	o   RemovalOptions
	out job.Removal
	job string
	// The settings of this job: from the inventory, or the plan.
	cutoff      int64
	ageDays     int
	keepFlagged bool
	cleanup     bool
	planMailbox string
	// planBoxes are the plan's counts by mailbox; perBox what this job
	// did with each mailbox it came to, by login, and cur the login of
	// the mailbox it is in.
	planBoxes []index.PlanMailbox
	perBox    map[string]*boxState
	cur       string
	// listing is the clean snapshot listing read now (R2): id -> its
	// stage and time.
	listing map[string]restic.Snapshot
	// generated matches the names Relical gives restore folders.
	generated *regexp.Regexp
	stopped   string
	skew      *int64
	spool     string
	spooled   int
	rb        *restic.ReadBack
}

func (rm *remover) clock() time.Time {
	if rm.o.Clock != nil {
		return rm.o.Clock()
	}
	return time.Now()
}

func (rm *remover) point(name string) {
	if h := rm.o.hooks; h != nil && h.point != nil {
		h.point(name)
	}
}

func (rm *remover) event(e removalEvent) {
	if h := rm.o.hooks; h != nil && h.event != nil {
		h.event(e)
	}
}

func (rm *remover) skip(why string) job.Removal {
	rm.out.State, rm.out.Reason = job.RemovalSkipped, why
	return rm.out
}

// stop ends the job with why; what was removed stays removed.
func (rm *remover) stop(format string, a ...any) {
	if rm.stopped == "" {
		rm.stopped = fmt.Sprintf(format, a...)
	}
}

func (rm *remover) warn(format string, a ...any) { rm.c.res.warn("removal: "+format, a...) }

// boxWarn warns about mailbox login, or its folder when folder is not
// "", and in a clean-up keeps the first such warning as why the
// mailbox's planned messages were left.
func (rm *remover) boxWarn(login, folder, format string, a ...any) {
	msg := fmt.Sprintf(format, a...)
	if folder != "" {
		msg = fmt.Sprintf("folder %q: %s", folder, msg)
		rm.warn("mailbox %s, %s", login, msg)
	} else {
		rm.warn("mailbox %s: %s", login, msg)
	}
	if st := rm.perBox[login]; st != nil && st.why == "" {
		st.why = msg
	}
}

// groupWarn warns that a group of candidates of the mailbox removal is
// in waits (its read-back failed or could not run), and in a clean-up
// keeps the first such warning as why the mailbox's planned messages
// were left, so the clean-up fails instead of putting them down to the
// mailbox's user.
func (rm *remover) groupWarn(format string, a ...any) {
	msg := fmt.Sprintf(format, a...)
	rm.warn("%s", msg)
	if st := rm.perBox[rm.cur]; st != nil && st.why == "" {
		st.why = msg
	}
}

// nextRun is what takes up what this job leaves: the next run, or for a
// clean-up a new dry run (the next run does not carry the plan).
func (rm *remover) nextRun() string {
	if rm.cleanup {
		return "a new dry run and clean-up"
	}
	return "the next run"
}

// boxState is what a clean-up did with one mailbox: the R2 counts of its
// planned messages when the job came to it, how many went, how many R6
// dropped because the mailbox changed while removal ran (gone or changed
// in listing L1, flagged before the expunge), and the first warning or
// stop that left any of them.
type boxState struct {
	n       counts
	removed int
	dropped int
	why     string
}

// summary is the clean-up's result by mailbox (5.4 step 2): for each
// mailbox of the plan, what was planned, removed and left, and why.
func (rm *remover) summary(out job.Removal) []job.RemovalMailbox {
	listed := map[string]bool{}
	for _, mb := range rm.c.listedMbx {
		listed[mb.Login] = true
	}
	res := []job.RemovalMailbox{}
	for _, pm := range rm.planBoxes {
		e := job.RemovalMailbox{Login: pm.Login, Planned: int(pm.Items)}
		st := rm.perBox[pm.Login]
		if st != nil {
			e.Removed = st.removed
		}
		if e.Skipped = e.Planned - e.Removed; e.Skipped < 0 {
			e.Skipped = 0
		}
		if e.Skipped > 0 {
			e.Reason, e.Failed = rm.whyLeft(pm.Login, listed[pm.Login], st, e, out)
		}
		res = append(res, e)
	}
	return res
}

// whyLeft says why mailbox login's planned messages were not all
// removed, and whether that is a failure: removal skipped, the run did
// not list the mailbox whole, removal stopped or warned in it, or
// messages not archived are failures; messages flagged, deleted, moved
// or changed since the dry run, and a mailbox that no longer exists, are
// not.
func (rm *remover) whyLeft(login string, listed bool, st *boxState, e job.RemovalMailbox, out job.Removal) (string, bool) {
	switch {
	case out.State == job.RemovalSkipped:
		return "removal was skipped: " + out.Reason, true
	case !listed && rm.c.unlisted[login] != "":
		return "this run did not list the mailbox whole: " + rm.c.unlisted[login], true
	case !listed && rm.c.liveLogins[login]:
		why := rm.c.stopped
		if why == "" {
			why = "it was not listed whole"
		}
		return "this run did not list the mailbox whole: " + why, true
	case !listed:
		return "the mailbox no longer exists", false
	case st == nil:
		why := out.Reason
		if why == "" {
			why = rm.stopped
		}
		if why == "" {
			return "removal did not come to the mailbox", true
		}
		return "removal stopped before it came to the mailbox: " + why, true
	case st.why != "":
		return st.why, true
	}
	var parts []string
	failed := false
	n := st.n
	if n.notConfirmed > 0 {
		parts = append(parts, plural(n.notConfirmed, "message was", "messages were")+" not archived and confirmed")
		failed = true
	}
	if n.keptFlagged > 0 {
		parts = append(parts, plural(n.keptFlagged, "message was", "messages were")+" flagged since the dry run (keep_flagged)")
	}
	if gone := e.Planned - n.candidates - n.keptFlagged - n.notConfirmed; gone > 0 {
		parts = append(parts, plural(gone, "message was", "messages were")+" deleted, moved or changed since the dry run")
	}
	left := max(n.candidates-e.Removed, 0)
	if changed := min(left, st.dropped); changed > 0 {
		parts = append(parts, plural(changed, "message", "messages")+" changed while removal ran (deleted, flagged or changed by a mail client)")
		left -= changed
	}
	if left > 0 {
		// Candidates no warning, stop or change of the mailbox accounts
		// for: never put down to the mailbox's user.
		parts = append(parts, plural(left, "message was", "messages were")+" not read back and removed")
		failed = true
	}
	if len(parts) == 0 {
		return "it was not removed", true
	}
	return strings.Join(parts, "; "), failed
}

func (rm *remover) alarmed(id string) {
	if id != "" {
		rm.c.res.Alarms = append(rm.c.res.Alarms, id)
	}
}

func newJobID(now time.Time) (string, error) {
	b := make([]byte, 3)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "j" + now.UTC().Format("20060102T150405Z") + "-" + hex.EncodeToString(b), nil
}

// generatedNames matches the full names of the folders Relical's restores
// make below prefix, and everything below them (R2): never a broad
// prefix.
func generatedNames(prefix string) *regexp.Regexp {
	sep := "."
	if strings.HasSuffix(prefix, "/") {
		sep = "/"
	}
	return regexp.MustCompile(`^` + regexp.QuoteMeta(prefix) + `Restored (archive (of [a-z0-9._+-]{1,64} )?)?[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9a-f]{8}(` + regexp.QuoteMeta(sep) + `.*)?$`)
}

// run is R0 to R6.
func (rm *remover) run(ctx context.Context) job.Removal {
	c := rm.c
	rm.out = job.Removal{}
	rm.point("start")
	if rm.o.Inventory == nil {
		return rm.skip("removal has no inventory to check against")
	}
	if c.pastDeadline() {
		return rm.skip("the time limit of the run was reached")
	}
	// R0.1: a fresh inventory lists the domain active.
	inv, err := rm.o.Inventory.Get(ctx)
	if err != nil {
		return rm.skip(err.Error())
	}
	sub, dom, ok := inv.ArchivedDomain(c.d.Domain.GUID)
	if !ok {
		return rm.skip("the domain is not listed with archiving on in the inventory")
	}
	if dom.State != StateActive {
		return rm.skip("the domain is " + dom.State + " in the inventory")
	}
	a := sub.Archive
	now := rm.clock()
	m, err := observeSettings(c.w, a.Mode, a.AgeDays, now)
	if err != nil {
		return rm.skip("the settings could not be recorded: " + err.Error())
	}
	if rm.o.Plan == "" {
		switch {
		case rm.o.NoRemove:
			return rm.skip("--no-remove was given")
		case a.Mode != ModeCopyDelete:
			if err := clearGrace(c.w); err != nil {
				return rm.skip(err.Error())
			}
			return rm.skip("mode is copy")
		case !rm.o.NotBefore.IsZero() && now.Before(rm.o.NotBefore):
			return rm.skip("removal ran less than 20 hours ago; it runs again after " + stamp(rm.o.NotBefore))
		}
	}
	rm.keepFlagged = a.KeepFlagged
	rm.generated = generatedNames(c.env.MailFolderPrefix)
	if rm.o.Plan != "" {
		if why := rm.loadPlan(now); why != "" {
			return rm.skip(why)
		}
	} else {
		// R1: the cut-off, at least a day in the past.
		if a.AgeDays < 1 {
			return rm.skip(fmt.Sprintf("the minimum age %d is not a number of days", a.AgeDays))
		}
		rm.cutoff, rm.ageDays = now.Unix()-int64(a.AgeDays)*86400, a.AgeDays
	}
	if real := c.env.now().Unix() - 86400; rm.cutoff > real || rm.cutoff > now.Unix()-86400 {
		return rm.skip("the cut-off is less than a day in the past")
	}
	if rm.job, err = newJobID(c.env.now()); err != nil {
		return rm.skip(err.Error())
	}
	rm.spool = removalSpoolPath(c.env.Paths, c.aid)
	defer rm.flush(ctx)

	// R2 from the index; R0.6, the grace, counts from it. The grace is
	// told before the other preconditions, so the screens can say what
	// will go when it ends.
	boxes := rm.boxes()
	ru, err := rm.rules()
	if err != nil {
		return rm.skip(err.Error())
	}
	counts, err := rm.countAll(boxes, ru)
	if err != nil {
		return rm.skip("the index could not be read: " + err.Error())
	}
	total, bytes := 0, uint64(0)
	for _, n := range counts {
		total += n.candidates
		bytes += n.bytes
	}
	rm.out.Candidates = total
	if rm.o.Plan == "" {
		if due, in := graceDue(m, c.env.Archive.RemovalGraceHours, now); in {
			if err := setGrace(c.w, m, due, total, bytes); err != nil {
				return rm.skip(err.Error())
			}
			rm.out.State, rm.out.Due = job.RemovalGrace, stamp(due)
			return rm.out
		}
		if err := clearGrace(c.w); err != nil {
			return rm.skip(err.Error())
		}
	}
	// R0.2: no unacknowledged alarm.
	var journal *index.Journal
	open := false
	if err := c.view(func(r *index.ReadTx) error {
		var err error
		if open, err = r.Unacknowledged(); err != nil {
			return err
		}
		journal, err = r.Journal()
		return err
	}); err != nil {
		return rm.skip("the index could not be read: " + err.Error())
	}
	if open {
		return rm.skip("an alarm of the archive is not acknowledged")
	}
	if journal != nil {
		return rm.skip("the removal journal of job " + journal.Job + " is not resolved yet; the next run's listing resolves it")
	}
	// R0.3: the key is in the last verified escrow upload.
	if why := escrowed(c.env.Paths, c.aid); why != "" {
		return rm.skip(why)
	}
	// R0.5: the listing.
	if c.meta.FullListingNeeded && !(c.full && c.complete) {
		return rm.skip("the index was rebuilt and no run has listed every folder in full since")
	}
	if len(c.listedMbx) == 0 {
		return rm.skip("this run listed no mailbox whole")
	}
	// R0.7: who owns the destination.
	switch c.d.DestinationOwner {
	case config.OwnerProvider:
	case config.OwnerClient:
		if !a.SingleCopyAck {
			return rm.skip("the archive is on the client's own destination and the single copy was not acknowledged")
		}
	default:
		return rm.skip("the owner of the archive's destination is not known")
	}
	if total == 0 {
		// Nothing to remove: no restic call, no clock check. A clean-up
		// still tells each planned mailbox's counts, so its result says
		// why the planned messages were left.
		if rm.cleanup {
			for _, b := range boxes {
				rm.perBox[b.mb.Login] = &boxState{n: counts[b.mbx]}
			}
		}
		rm.out.State = job.RemovalDone
		return rm.out
	}
	// R2: a clean snapshot listing, read now.
	if why := rm.readListing(ctx); why != "" {
		return rm.skip(why)
	}
	// R0.4: the clock.
	if why := rm.checkClock(ctx); why != "" {
		return rm.skip(why)
	}
	rb, err := c.r.ReadBack()
	if err != nil {
		return rm.skip("the read-back could not be opened: " + err.Error())
	}
	rm.rb = rb
	rm.out.Candidates = 0
	for _, b := range boxes {
		if rm.stopped != "" || ctx.Err() != nil {
			break
		}
		rm.mailbox(ctx, b)
	}
	if ctx.Err() != nil {
		rm.stop("stopped by a signal")
	}
	if rm.stopped != "" {
		rm.out.State, rm.out.Reason = job.RemovalStopped, rm.stopped
		return rm.out
	}
	rm.out.State = job.RemovalDone
	return rm.out
}

// clearGrace clears a grace row: the grace ended, or the mode went back
// to copy (the cancel).
func clearGrace(w *index.Writer) error {
	var g *index.Grace
	if err := w.View(func(r *index.ReadTx) error {
		var err error
		g, err = r.Grace()
		return err
	}); err != nil || g == nil {
		return err
	}
	return w.SetGrace(nil)
}

// escrowed is R0.3: the archive's key file with its current SHA-256 is in
// escrow.json, the last verified escrow upload, so a lost server cannot
// take the only key to removed mail. It returns why not, or "".
func escrowed(p Paths, aid string) string {
	rec, ok, err := escrow.ReadRecord(p.State)
	if err != nil {
		return "the escrow record cannot be read: " + err.Error()
	}
	if !ok {
		return "the archive key was never escrowed"
	}
	key, err := keys.ArchiveKeyPath(p.Keys, aid)
	if err != nil {
		return err.Error()
	}
	b, err := os.ReadFile(key)
	if err != nil {
		return "the archive key cannot be read: " + err.Error()
	}
	sum := sha256.Sum256(b)
	if !rec.Holds("archive/"+aid+".key", hex.EncodeToString(sum[:])) {
		return "the archive key is not in the last verified escrow upload"
	}
	return ""
}

// loadPlan reads the clean-up plan: it must be in this archive's index,
// a clean-up plan and not expired. Its items are what may be removed;
// R2 looks each one up in the index (a plan can name every message of a
// mailbox, so its items are not loaded).
func (rm *remover) loadPlan(now time.Time) string {
	var p index.Plan
	found := false
	err := rm.c.view(func(r *index.ReadTx) error {
		var err error
		p, found, err = r.Plan(rm.o.Plan)
		return err
	})
	switch {
	case err != nil:
		return "the plan could not be read: " + err.Error()
	case !found:
		return "plan " + rm.o.Plan + " is not a plan of this archive"
	case p.Kind != "cleanup":
		return "plan " + rm.o.Plan + " is not a clean-up plan"
	case !now.Before(time.Unix(p.Expires, 0)):
		return "plan " + rm.o.Plan + " expired at " + stamp(time.Unix(p.Expires, 0))
	}
	rm.cleanup, rm.planMailbox, rm.cutoff, rm.planBoxes = true, p.Mailbox, p.Cutoff, p.Mailboxes
	rm.perBox = map[string]*boxState{}
	return ""
}

// box is a mailbox removal may act on: listed whole by this run.
type box struct {
	mbx uint32
	mb  locator.Mailbox
}

func (rm *remover) boxes() []box {
	var out []box
	for n, mb := range rm.c.listedMbx {
		if rm.planMailbox != "" && mb.Name != rm.planMailbox {
			continue
		}
		out = append(out, box{mbx: n, mb: mb})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].mbx < out[j].mbx })
	return out
}

// rmCand is a message R2 found removable, by its index row.
type rmCand struct {
	fguid index.GUID
	uidv  uint32
	uid   uint32
	guid  string
	sha   index.SHA
	size  uint64
	recv  int64
	snap  uint32
	name  string // the folder's name in the index
}

// counts are one mailbox's R2 counts (also the dry run's, R4).
type counts struct {
	candidates    int
	bytes         uint64
	keptFlagged   int
	notConfirmed  int
	exemptFolders int
	live          int
}

// rules are R2's rules for one job.
type rules struct {
	cutoff      int64
	ageDays     int
	keepFlagged bool
	exempt      map[string]bool // folder GUIDs named by the domain's exempt files, read now
	generated   *regexp.Regexp
	// plan is the clean-up plan whose items alone may go ("" for
	// scheduled removal).
	plan string
	// listed reports whether a snapshot is in the clean listing; nil
	// reads the index's state alone.
	listed func(index.Snapshot) bool
}

// exemptFolder reports whether folder f is a restore folder: registered
// in the index or by an exempt file, or named as Relical names them.
func (ru *rules) exemptFolder(f index.Folder, name string) bool {
	if f.Exempt != "" {
		return true
	}
	if _, ok := ru.exempt[f.FGUID.String()]; ok {
		return true
	}
	return ru.generated.MatchString(name)
}

// scanMailbox applies R2 to the live folders of mailbox mbx in the index,
// calling take with each candidate, and counts.
func scanMailbox(r *index.ReadTx, mbx uint32, ru *rules, take func(rmCand)) (counts, error) {
	var n counts
	var folders []index.Folder
	if err := r.ForEachFolder(func(f index.Folder) error {
		if f.Mbx == mbx && f.Alive {
			folders = append(folders, f)
		}
		return nil
	}); err != nil {
		return n, err
	}
	snaps := map[uint32]index.Snapshot{}
	snapOK := func(num uint32) (index.Snapshot, bool, error) {
		s, ok := snaps[num]
		if !ok {
			var found bool
			var err error
			if s, found, err = r.SnapshotN(num); err != nil || !found {
				return s, false, err
			}
			snaps[num] = s
		}
		if s.State != index.SnapOK {
			return s, false, nil
		}
		if ru.listed != nil && !ru.listed(s) {
			return s, false, nil
		}
		return s, true, nil
	}
	for _, f := range folders {
		exempt := ru.exemptFolder(f, f.Name())
		if exempt {
			n.exemptFolders++
		}
		err := r.ForEachInstance(f.FGUID, f.UIDValidity, func(in index.Instance) error {
			if !in.Live() {
				return nil
			}
			n.live++
			if exempt || in.Received >= ru.cutoff {
				return nil
			}
			if ru.plan != "" {
				if g, ok := r.PlanItem(ru.plan, f.FGUID, f.UIDValidity, in.UID); !ok || g != in.GUID {
					return nil
				}
			}
			if ru.keepFlagged && in.Flags&index.FlagBits("F") != 0 {
				n.keptFlagged++
				return nil
			}
			ct, ok, err := r.ContentN(in.Content)
			if err != nil {
				return err
			}
			if !ok || ct.State != index.ContentConfirmed {
				n.notConfirmed++
				return nil
			}
			if _, ok, err := snapOK(ct.Snap); err != nil {
				return err
			} else if !ok {
				n.notConfirmed++
				return nil
			}
			n.candidates++
			n.bytes += ct.Size
			if take != nil {
				take(rmCand{fguid: f.FGUID, uidv: f.UIDValidity, uid: in.UID, guid: in.GUID, sha: ct.SHA, size: ct.Size,
					recv: in.Received, snap: ct.Snap, name: f.Name()})
			}
			return nil
		})
		if err != nil {
			return n, err
		}
	}
	return n, nil
}

// exemptNames is what removal reads of the restore folders of a domain
// (R2, R6a): every name "<GUID>.json" in its exempt directory exempts
// that folder, whatever the file holds, so a file that cannot be opened
// or decoded still keeps its folder out of removal. A directory that
// cannot be read is an error, and removal does not run without it.
func exemptNames(p Paths, domainGUID, domain string) (map[string]bool, error) {
	out := map[string]bool{}
	entries, err := os.ReadDir(p.ExemptDir(domainGUID))
	if errors.Is(err, os.ErrNotExist) {
		return out, nil
	}
	if err != nil {
		return nil, fmt.Errorf("the restore folders of %s could not be read: %w", domain, err)
	}
	for _, e := range entries {
		if g, ok := strings.CutSuffix(e.Name(), ".json"); ok && manifest.ValidGUID(g) {
			out[g] = true
		}
	}
	return out, nil
}

func (rm *remover) rules() (*rules, error) {
	exempt, err := exemptNames(rm.c.env.Paths, rm.c.d.Domain.GUID, rm.c.d.Domain.Name)
	if err != nil {
		return nil, err
	}
	ru := &rules{cutoff: rm.cutoff, keepFlagged: rm.keepFlagged, exempt: exempt, generated: rm.generated, plan: rm.o.Plan}
	if rm.listing != nil {
		ru.listed = func(s index.Snapshot) bool {
			_, ok := rm.listing[s.ID.String()]
			return ok
		}
	}
	return ru, nil
}

// countAll counts R2's candidates of every mailbox from the index.
func (rm *remover) countAll(boxes []box, ru *rules) (map[uint32]counts, error) {
	out := map[uint32]counts{}
	for _, b := range boxes {
		var n counts
		if err := rm.c.view(func(r *index.ReadTx) error {
			var err error
			n, err = scanMailbox(r, b.mbx, ru, nil)
			return err
		}); err != nil {
			return nil, err
		}
		out[b.mbx] = n
	}
	return out, nil
}

// readListing reads the clean snapshot listing R2 needs now: restic list
// snapshots and snapshots --json must name the same snapshots with no
// load error (5.6 step 2). A failed listing means no removal this run.
func (rm *remover) readListing(ctx context.Context) string {
	files, err := rm.c.repo.ListSnapshotFiles(ctx)
	if err != nil {
		return "the snapshot listing failed: " + err.Error()
	}
	l, err := rm.c.repo.SnapshotsJSON(ctx)
	if err != nil {
		return "the snapshot listing failed: " + err.Error()
	}
	if !l.Clean(files) {
		return "the snapshot listing was not clean (a snapshot file could not be read)"
	}
	rm.listing = map[string]restic.Snapshot{}
	for _, s := range l.Snapshots {
		rm.listing[s.ID] = s
	}
	return ""
}

// checkClock is R0.4: the destination's time read now, and the newest
// snapshot of the clean listing.
func (rm *remover) checkClock(ctx context.Context) string {
	if rm.o.DestTime == nil {
		return "the destination's time cannot be read"
	}
	var newest restic.Snapshot
	for _, s := range rm.listing {
		if newest.ID == "" || s.Time.After(newest.Time) {
			newest = s
		}
	}
	if newest.ID == "" {
		return "the repository lists no snapshot"
	}
	dest, err := rm.o.DestTime(ctx, rm.c.aid)
	if err != nil {
		return "the destination's time could not be read: " + err.Error()
	}
	skew, err := clockSkew(rm.c.env.now(), dest, newest.Time, rm.c.env.Archive.MaxClockSkewSeconds)
	rm.skew = &skew
	if err != nil {
		return err.Error()
	}
	return ""
}

// cleanupChunk is the most candidates removal takes from a mailbox at a
// time, scheduled or clean-up: a cap or a plan can reach every message
// of a mailbox, and each candidate is held in memory until its group is
// done. A variable for tests.
var cleanupChunk = 50_000

// rmHeap keeps the first candidates of a mailbox by less, up to a limit:
// a heap whose root is the one that goes first when a better one comes.
type rmHeap struct {
	c    []rmCand
	less func(a, b rmCand) bool // a goes before b
}

func (h *rmHeap) Len() int           { return len(h.c) }
func (h *rmHeap) Less(i, j int) bool { return h.less(h.c[j], h.c[i]) }
func (h *rmHeap) Swap(i, j int)      { h.c[i], h.c[j] = h.c[j], h.c[i] }
func (h *rmHeap) Push(x any)         { h.c = append(h.c, x.(rmCand)) }
func (h *rmHeap) Pop() any {
	x := h.c[len(h.c)-1]
	h.c = h.c[:len(h.c)-1]
	return x
}

// keep offers cd to a heap of at most limit candidates.
func (h *rmHeap) keep(cd rmCand, limit int) {
	if len(h.c) < limit {
		heap.Push(h, cd)
		return
	}
	if h.less(cd, h.c[0]) {
		h.c[0] = cd
		heap.Fix(h, 0)
	}
}

// olderFirst orders candidates by received date (R3: the oldest go
// first), then by key, so the chunks of a scheduled run follow one
// another.
func olderFirst(a, b rmCand) bool {
	if a.recv != b.recv {
		return a.recv < b.recv
	}
	return keyFirst(a, b)
}

// keyFirst orders candidates by folder GUID, UIDVALIDITY and UID: the
// order in which a clean-up takes them, chunk by chunk.
func keyFirst(a, b rmCand) bool {
	if c := bytes.Compare(a.fguid[:], b.fguid[:]); c != 0 {
		return c < 0
	}
	if a.uidv != b.uidv {
		return a.uidv < b.uidv
	}
	return a.uid < b.uid
}

// pick is R2 and R3 for one mailbox: the next chunk of candidates in
// order after the candidate after (nil: from the start), with the ids of
// their snapshots, and the counts of the whole mailbox. A scheduled run
// takes the oldest first, a clean-up in key order. limit gives the most
// this chunk may take, from the mailbox's counts.
func (rm *remover) pick(b box, ru *rules, after *rmCand, limit func(counts) int) (cands []rmCand, ids map[uint32]string, n counts, chunk int, err error) {
	ids = map[uint32]string{}
	h := &rmHeap{less: olderFirst}
	if rm.cleanup {
		h.less = keyFirst
	}
	err = rm.c.view(func(r *index.ReadTx) error {
		var err error
		n, err = scanMailbox(r, b.mbx, ru, nil)
		if err != nil {
			return err
		}
		if chunk = limit(n); chunk <= 0 {
			return nil
		}
		if _, err = scanMailbox(r, b.mbx, ru, func(cd rmCand) {
			if after == nil || h.less(*after, cd) {
				h.keep(cd, chunk)
			}
		}); err != nil {
			return err
		}
		for _, cd := range h.c {
			if _, ok := ids[cd.snap]; ok {
				continue
			}
			s, ok, err := r.SnapshotN(cd.snap)
			if err != nil {
				return err
			}
			if ok {
				ids[cd.snap] = s.ID.String()
			}
		}
		return nil
	})
	return h.c, ids, n, chunk, err
}

// mailbox is R2, R3, R5 and R6 for one mailbox, chunk by chunk: a
// scheduled run up to its cap (R3: max(removal_cap_messages,
// removal_cap_percent of the mailbox's live messages when the job came
// to it), a clean-up through every candidate of its plan.
func (rm *remover) mailbox(ctx context.Context, b box) {
	rm.cur = b.mb.Login
	var st *boxState
	if rm.cleanup {
		st = &boxState{}
		rm.perBox[b.mb.Login] = st
		defer func() {
			switch {
			case st.why != "":
			case rm.stopped != "":
				st.why = "removal stopped: " + rm.stopped
			case ctx.Err() != nil:
				st.why = "removal stopped: stopped by a signal"
			}
		}()
	}
	ru, err := rm.rules()
	if err != nil {
		rm.stop("%v", err)
		return
	}
	capAt, taken := -1, 0
	limit := func(n counts) int {
		if rm.cleanup {
			return cleanupChunk
		}
		if capAt < 0 {
			capAt = rm.c.env.Archive.RemovalCapMessages
			if p := n.live * rm.c.env.Archive.RemovalCapPercent / 100; p > capAt {
				capAt = p
			}
		}
		return min(cleanupChunk, capAt-taken)
	}
	order := olderFirst
	if rm.cleanup {
		order = keyFirst
	}
	var after *rmCand
	for pass := 0; ; pass++ {
		cands, ids, n, chunk, err := rm.pick(b, ru, after, limit)
		if err != nil {
			rm.stop("the index could not be read: %v", err)
			return
		}
		if pass == 0 {
			if st != nil {
				st.n = n
			}
			rm.out.Candidates += n.candidates
			if !rm.cleanup && n.candidates > capAt {
				rm.out.Capped += n.candidates - capAt
			}
			if len(cands) > 0 {
				// The mailbox lock is tried before anything is read
				// back, so a mailbox a restore is writing into costs
				// no read-back this run.
				release, err := job.LockMailbox(ctx, rm.c.env.Paths.State, b.mb.Login, 0)
				if err != nil {
					rm.boxWarn(b.mb.Login, "", "%v; skipped this run", err)
					return
				}
				release()
			}
		}
		if len(cands) == 0 || !rm.groups(ctx, b, cands, ids) || len(cands) < chunk {
			return
		}
		taken += len(cands)
		last := cands[0]
		for _, cd := range cands[1:] {
			if order(last, cd) {
				last = cd
			}
		}
		after = &last
	}
}

// groups reads back and removes the candidates cands, group by group. It
// reports whether the mailbox goes on.
func (rm *remover) groups(ctx context.Context, b box, cands []rmCand, ids map[uint32]string) bool {
	c := rm.c
	for _, g := range groupBySnapshot(cands) {
		if rm.stopped != "" || ctx.Err() != nil {
			return false
		}
		if c.pastDeadline() {
			rm.stop("the time limit of the run was reached")
			return false
		}
		g.id = ids[g.snap]
		// Between groups and folders the inventory is checked again: a
		// freeze or an end stops removal within minutes (R0.1).
		if why := rm.stillListed(ctx); why != "" {
			rm.stop("%s", why)
			return false
		}
		verified := rm.readBack(ctx, g)
		rm.point("after-readback")
		if rm.stopped != "" {
			return false
		}
		if len(verified) == 0 {
			continue
		}
		var ok []rmCand
		for _, cd := range g.cands {
			if verified[cd.sha] {
				ok = append(ok, cd)
			}
		}
		if !rm.underLock(ctx, b, g.id, ok) {
			return false
		}
	}
	return true
}

// stillListed checks the inventory again (reloaded when older than 10
// minutes): the domain must still be active and, for scheduled removal,
// in copy-delete with a minimum age no larger and keep_flagged not
// switched on since the job began: a change that keeps more mail stops
// the job, so it never removes what the new settings keep.
func (rm *remover) stillListed(ctx context.Context) string {
	inv, err := rm.o.Inventory.Get(ctx)
	if err != nil {
		return err.Error()
	}
	sub, dom, ok := inv.ArchivedDomain(rm.c.d.Domain.GUID)
	switch {
	case !ok:
		return "the domain is no longer listed with archiving on in the inventory"
	case dom.State != StateActive:
		return "the domain is now " + dom.State + " in the inventory"
	case sub.Archive.KeepFlagged && !rm.keepFlagged:
		return "keep_flagged was switched on"
	case rm.cleanup:
		return ""
	case sub.Archive.Mode != ModeCopyDelete:
		return "the mode is now copy"
	case sub.Archive.AgeDays > rm.ageDays:
		return fmt.Sprintf("the minimum age is now %d days, more than the %d this removal began with", sub.Archive.AgeDays, rm.ageDays)
	}
	return ""
}

// group is the candidates of one snapshot read back together (R5).
type group struct {
	snap  uint32
	id    string // the snapshot id
	cands []rmCand
	shas  []index.SHA
	bytes uint64
}

// groupBySnapshot groups candidates by the snapshot holding their
// content, in chunks of at most 2 GiB and 10,000 distinct contents.
func groupBySnapshot(cands []rmCand) []*group {
	by := map[uint32][]rmCand{}
	var nums []uint32
	for _, cd := range cands {
		if _, ok := by[cd.snap]; !ok {
			nums = append(nums, cd.snap)
		}
		by[cd.snap] = append(by[cd.snap], cd)
	}
	sort.Slice(nums, func(i, j int) bool { return nums[i] < nums[j] })
	var out []*group
	for _, num := range nums {
		cs := by[num]
		sort.Slice(cs, func(i, j int) bool {
			if cs[i].sha != cs[j].sha {
				return bytes.Compare(cs[i].sha[:], cs[j].sha[:]) < 0
			}
			if cs[i].fguid != cs[j].fguid {
				return bytes.Compare(cs[i].fguid[:], cs[j].fguid[:]) < 0
			}
			return cs[i].uid < cs[j].uid
		})
		var g *group
		seen := map[index.SHA]bool{}
		for _, cd := range cs {
			if !seen[cd.sha] {
				if g == nil || len(g.shas) >= verifyGroupFiles || g.bytes+cd.size > verifyGroupBytes && len(g.shas) > 0 {
					g = &group{snap: num}
					out = append(out, g)
					seen = map[index.SHA]bool{}
				}
				seen[cd.sha] = true
				g.shas = append(g.shas, cd.sha)
				g.bytes += cd.size
			}
			g.cands = append(g.cands, cd)
		}
	}
	return out
}

// underLock is R6 for the verified candidates of one group, under the
// mailbox's lock (non-blocking: a restore holding it means the mailbox
// waits for the next run). It reports whether the mailbox goes on.
func (rm *remover) underLock(ctx context.Context, b box, snap string, cands []rmCand) bool {
	c := rm.c
	if len(cands) == 0 {
		return true
	}
	release, err := job.LockMailbox(ctx, c.env.Paths.State, b.mb.Login, 0)
	if err != nil {
		rm.boxWarn(b.mb.Login, "", "%v; the rest of it waits for %s", err, rm.nextRun())
		return false
	}
	defer release()
	// The Maildir is the one the listing checked, so the files hashed
	// are the ones Dovecot removes.
	path, err := c.env.Doveadm.MailboxPath(ctx, b.mb.Login, "INBOX")
	if err != nil || path != b.mb.Path {
		rm.boxWarn(b.mb.Login, "", "Dovecot keeps it in %q now (%v), not in %s; skipped this run", path, err, b.mb.Path)
		return false
	}
	// R6a: each folder still has its GUID and UIDVALIDITY and is not a
	// restore folder (the exempt files read again now).
	rows, err := c.env.Doveadm.Status(ctx, b.mb.Login, []string{"guid", "uidvalidity"}, dovecot.Masks(c.env.MailFolderPrefix)...)
	if err != nil {
		rm.boxWarn(b.mb.Login, "", "its folders could not be listed (%v); skipped this run", err)
		return false
	}
	live := map[string]dovecot.Folder{}
	for _, f := range rows {
		live[f.GUID] = f
	}
	ru, err := rm.rules()
	if err != nil {
		rm.stop("%v", err)
		return false
	}
	byFolder := map[index.GUID][]rmCand{}
	var order []index.GUID
	for _, cd := range cands {
		if _, ok := byFolder[cd.fguid]; !ok {
			order = append(order, cd.fguid)
		}
		byFolder[cd.fguid] = append(byFolder[cd.fguid], cd)
	}
	for _, g := range order {
		if rm.stopped != "" || ctx.Err() != nil {
			return false
		}
		if why := rm.stillListed(ctx); why != "" {
			rm.stop("%s", why)
			return false
		}
		fc := byFolder[g]
		row, ok := live[g.String()]
		var f index.Folder
		if ok {
			if err := c.view(func(r *index.ReadTx) error {
				var err error
				f, ok, err = r.Folder(g)
				return err
			}); err != nil {
				rm.stop("the index could not be read: %v", err)
				return false
			}
		}
		if !ok || row.UIDValidity != fc[0].uidv || !f.Alive || f.UIDValidity != fc[0].uidv || ru.exemptFolder(f, row.Name) {
			rm.boxWarn(b.mb.Login, fc[0].name, "the folder changed since it was listed; its %s wait", plural(len(fc), "message", "messages"))
			continue
		}
		if !rm.folder(ctx, b, row, snap, fc) {
			return false
		}
	}
	return true
}

// folderListing is a listing of one folder (L1, L2). It keeps in full
// only the messages it was asked about, and of every message its UID, so
// a folder of a million messages costs a few megabytes.
type folderListing struct {
	rows map[uint32]dovecot.Message // the messages asked about that are there
	uids []uint32                   // every message's UID, ascending
}

// listFolder lists folder g of login, keeping in full the messages whose
// UID is in want.
func listFolder(ctx context.Context, dv *dovecot.Client, login string, g index.GUID, want map[uint32]bool) (*folderListing, error) {
	fl := &folderListing{rows: map[uint32]dovecot.Message{}}
	err := dv.Fetch(ctx, login, g.String(), removalFields, func(m dovecot.Message) error {
		// Fetch gives the rows in strictly ascending UID.
		fl.uids = append(fl.uids, m.UID)
		if want[m.UID] {
			fl.rows[m.UID] = m
		}
		return nil
	})
	return fl, err
}

// vanished counts the UIDs of before that are not in after and not in
// skip (both lists ascending): the messages that went outside an expunge
// (R6f).
func vanished(before, after []uint32, skip map[uint32]bool) int {
	n, j := 0, 0
	for _, u := range before {
		for j < len(after) && after[j] < u {
			j++
		}
		if (j == len(after) || after[j] != u) && !skip[u] {
			n++
		}
	}
	return n
}

// folder is R6b to R6g for one folder's candidates. It reports whether
// the mailbox goes on.
func (rm *remover) folder(ctx context.Context, b box, row dovecot.Folder, snap string, fc []rmCand) bool {
	c := rm.c
	login := b.mb.Login
	g := fc[0].fguid
	// R6b: listing L1.
	want := make(map[uint32]bool, len(fc))
	for _, cd := range fc {
		want[cd.uid] = true
	}
	l1, err := listFolder(ctx, c.env.Doveadm, login, g, want)
	if err != nil {
		rm.boxWarn(login, row.Name, "it could not be listed (%v); its messages wait", err)
		return true
	}
	var alive []rmCand
	for _, cd := range fc {
		m, ok := l1.rows[cd.uid]
		if !ok || m.GUID != cd.guid || m.Received != cd.recv || (rm.keepFlagged && m.Flagged()) {
			continue
		}
		alive = append(alive, cd)
	}
	rm.dropped(len(fc) - len(alive))
	if len(alive) == 0 {
		return true
	}
	// R6c: the live file of each survivor hashes to the content read back.
	alive = rm.hashLive(ctx, b, row, l1.rows, alive)
	if len(alive) == 0 {
		return true
	}
	pairs := make([]dovecot.Pair, len(alive))
	cand := map[uint32]rmCand{}
	jp := make([]index.Pair, len(alive))
	for i, cd := range alive {
		pairs[i] = dovecot.Pair{UID: cd.uid, GUID: cd.guid}
		jp[i] = index.Pair{UID: cd.uid, GUID: cd.guid}
		cand[cd.uid] = cd
	}
	batches, err := c.env.Doveadm.ExpungeBatches(login, g.String(), pairs)
	if err != nil {
		rm.stop("the expunge of folder %q of %s could not be built: %v", row.Name, login, err)
		return false
	}
	// R6d: the journal, in one transaction.
	if err := c.w.JournalRemoval(index.Journal{Job: rm.job, Mailbox: login, FGUID: g, UIDValidity: fc[0].uidv, Pairs: jp, Cleanup: rm.cleanup}); err != nil {
		rm.stop("the removal journal could not be written: %v", err)
		return false
	}
	rm.point("after-journal")
	why := index.GoneRemoved
	reason := manifest.ReasonAge
	if rm.cleanup {
		why, reason = index.GoneCleanup, manifest.ReasonCleanup
	}
	for i, batch := range batches {
		last := i == len(batches)-1
		// R6e: the guarded expunge, on a context a stop cannot cancel.
		rm.event(removalEvent{Kind: evExpunge, FGUID: g.String(), Pairs: batch})
		eerr := c.env.Doveadm.Expunge(ctx, login, g.String(), batch, rm.keepFlagged, rm.cutoff)
		rm.point("after-expunge")
		if eerr != nil {
			// What the expunge did is not known: the journal stays, and
			// the next run's listing resolves it.
			rm.stop("doveadm expunge in folder %q of %s failed: %v", row.Name, login, eerr)
			return false
		}
		// R6f: listing L2.
		inBatch := make(map[uint32]bool, len(batch))
		for _, p := range batch {
			inBatch[p.UID] = true
		}
		l2, err := listFolder(context.WithoutCancel(ctx), c.env.Doveadm, login, g, inBatch)
		if err != nil {
			rm.stop("folder %q of %s could not be listed after the expunge (%v); the next run's listing resolves the journal", row.Name, login, err)
			return false
		}
		var gone []rmCand
		ineffective := 0
		for _, p := range batch {
			m, still := l2.rows[p.UID]
			switch {
			case !still || m.GUID != p.GUID:
				gone = append(gone, cand[p.UID])
			case rm.keepFlagged && m.Flagged():
				// Flagged since L1: the guard left it.
				rm.dropped(1)
			default:
				ineffective++
			}
		}
		outside := vanished(l1.uids, l2.uids, inBatch)
		stopMailbox := outside > 0
		if ineffective > 0 {
			rm.raise(index.AlarmExpungeIneffective, fmt.Sprintf("an expunge in folder %q of %s left %s that it named and that still qualified", row.Name, login, plural(ineffective, "message", "messages")),
				map[string]any{"mailbox": login, "folder": g.String(), "left": ineffective})
			rm.stop("an expunge in folder %q of %s did not remove %s it named; removal stops until the alarm is acknowledged", row.Name, login, plural(ineffective, "message", "messages"))
		}
		rm.point("before-record")
		// R6g: one transaction records what went and resolves the
		// journal; the removal lines are spooled first.
		if err := rm.record(why, reason, g, fc[0].uidv, snap, gone, last || stopMailbox || rm.stopped != ""); err != nil {
			rm.stop("the removal could not be recorded: %v", err)
			return false
		}
		if rm.stopped != "" {
			return false
		}
		if stopMailbox {
			rm.boxWarn(login, row.Name, "%s outside the expunge went while it ran (a mail client); the mailbox waits for %s", plural(outside, "message", "messages"), rm.nextRun())
			return false
		}
		l1 = l2
	}
	return true
}

// hashLive is R6c: each candidate's file, found by the storage id L1 gave
// with its GUID (contract A11), is opened and hashed; one that does not
// hash to its content is left.
func (rm *remover) hashLive(ctx context.Context, b box, row dovecot.Folder, l1 map[uint32]dovecot.Message, cands []rmCand) []rmCand {
	c := rm.c
	dir, err := c.env.Doveadm.MailboxPath(ctx, b.mb.Login, row.Name)
	if err == nil && dir != b.mb.Path && !strings.HasPrefix(dir, b.mb.Path+"/") {
		err = fmt.Errorf("its directory %s is not below the Maildir %s", dir, b.mb.Path)
	}
	if err != nil {
		rm.boxWarn(b.mb.Login, row.Name, "%v; its messages wait", err)
		return nil
	}
	fd, err := openFolderDir(b.mb.Path, dir)
	if err != nil {
		rm.boxWarn(b.mb.Login, row.Name, "%v; its messages wait", err)
		return nil
	}
	defer unix.Close(fd)
	want := map[string]bool{}
	for _, cd := range cands {
		want[l1[cd.uid].StorageID] = true
	}
	ff, err := scanFolder(fd, want)
	if err != nil {
		rm.boxWarn(b.mb.Login, row.Name, "%v; its messages wait", err)
		return nil
	}
	defer ff.close()
	var out []rmCand
	changedN := 0
	for _, cd := range cands {
		m := l1[cd.uid]
		h, err := openAndHash(ff, m.StorageID, m.GUID, m.Size, c.buf, nil)
		if err != nil {
			changedN++
			continue
		}
		unix.Close(h.fd)
		rm.event(removalEvent{Kind: evHash, FGUID: cd.fguid.String(), SHAs: []string{h.sha}, Pairs: []dovecot.Pair{{UID: cd.uid, GUID: cd.guid}}})
		if h.sha != cd.sha.String() {
			changedN++
			continue
		}
		out = append(out, cd)
	}
	if changedN > 0 {
		rm.boxWarn(b.mb.Login, row.Name, "%s did not hash to what was archived (changed since); they wait", plural(changedN, "message", "messages"))
	}
	return out
}

// record spools the removal lines of what went, then records it in the
// index with the journal (R6g).
func (rm *remover) record(why index.GoneWhy, reason string, g index.GUID, uidv uint32, snap string, gone []rmCand, last bool) error {
	at := manifest.FormatTime(rm.c.env.now())
	lines := make([]*manifest.Removal, len(gone))
	pairs := make([]index.Pair, len(gone))
	for i, cd := range gone {
		lines[i] = &manifest.Removal{FGUID: g.String(), UIDValidity: uidv, UID: cd.uid, GUID: cd.guid, SHA: cd.sha.String(),
			Job: rm.job, Removed: at, VerifiedSnapshot: snap, Reason: reason}
		pairs[i] = index.Pair{UID: cd.uid, GUID: cd.guid}
	}
	if len(lines) > 0 {
		if err := appendSpool(rm.spool, lines); err != nil {
			return err
		}
		rm.spooled += len(lines)
		rm.point("after-spool")
	}
	if err := rm.c.w.RecordRemoval(index.Removal{Rseq: rm.c.r.Rseq, Why: why, FGUID: g, UIDValidity: uidv, Pairs: pairs, Last: last}); err != nil {
		return err
	}
	for _, cd := range gone {
		rm.out.Removed++
		rm.out.RemovedBytes += cd.size
	}
	if st := rm.perBox[rm.cur]; st != nil {
		st.removed += len(gone)
	}
	rm.c.removed += len(gone)
	return nil
}

// dropped counts n candidates of the mailbox removal is in that R6 left
// because the mailbox changed while removal ran.
func (rm *remover) dropped(n int) {
	if st := rm.perBox[rm.cur]; st != nil {
		st.dropped += n
	}
}

// raise raises an alarm, which freezes removal until acknowledged.
func (rm *remover) raise(kind, text string, fields map[string]any) {
	a, err := newAlarm(kind, rm.c.env.now(), text, fields, nil)
	if err != nil {
		rm.warn("an alarm could not be made: %v", err)
		return
	}
	id, err := rm.c.w.Alarm(a)
	if err != nil {
		rm.warn("an alarm could not be raised: %v", err)
		return
	}
	rm.alarmed(id)
}

// flush writes the removal lines this job spooled into an events snapshot
// of the run (R6g), so the repository records every message Relical
// removed. A failure leaves the spool for the next run.
func (rm *remover) flush(ctx context.Context) {
	if rm.spooled == 0 {
		return
	}
	if err := rm.c.carrySpool(); err != nil {
		rm.warn("the removal lines could not be written to the repository (%v); the next run writes them", err)
		return
	}
	if err := rm.c.closeBatch(context.WithoutCancel(ctx)); err != nil {
		rm.warn("the removal lines could not be written to the repository (%v); the next run writes them", err)
	}
}

// removalSpoolPath is the archive's spool of removal lines not yet in the
// repository.
func removalSpoolPath(p Paths, aid string) string {
	return filepath.Join(p.Dir(aid), "removal-spool.jsonl")
}

// spoolSyncDir syncs the spool's directory after the spool is created.
// A variable for tests.
var spoolSyncDir = syncDir

// appendSpool appends lines to the spool and syncs it; a spool it creates
// also has its directory synced, so its entry is on disk before the index
// records the removal its lines carry.
func appendSpool(path string, lines []*manifest.Removal) error {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_APPEND|unix.O_NOFOLLOW, 0)
	created := false
	if errors.Is(err, os.ErrNotExist) {
		f, err = os.OpenFile(path, os.O_WRONLY|os.O_APPEND|os.O_CREATE|os.O_EXCL|unix.O_NOFOLLOW, 0o600)
		created = true
	}
	if err != nil {
		return err
	}
	var buf bytes.Buffer
	for _, l := range lines {
		l.T = "removal"
		b, err := json.Marshal(l)
		if err != nil {
			f.Close()
			return err
		}
		buf.Write(b)
		buf.WriteByte('\n')
	}
	if _, err := f.Write(buf.Bytes()); err != nil {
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
	if created {
		return spoolSyncDir(filepath.Dir(path))
	}
	return nil
}

// readSpool reads the spool's lines; a last line a crash cut short is
// left out (its index transaction never ran).
func readSpool(path string) ([]*manifest.Removal, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|unix.O_NOFOLLOW, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	var out []*manifest.Removal
	r := bufio.NewReader(f)
	for {
		line, err := r.ReadBytes('\n')
		if len(line) > 0 && line[len(line)-1] == '\n' {
			var l manifest.Removal
			if jerr := json.Unmarshal(line, &l); jerr == nil && manifest.Validate(&l) == nil {
				out = append(out, &l)
			}
		}
		if err == io.EOF {
			return out, nil
		}
		if err != nil {
			return nil, err
		}
	}
}

// carrySpool writes the spooled removal lines whose removal the index
// recorded into the open batch, which removes the spool once committed.
// A line whose instance is not recorded removed (a crash between the
// spool and the index) is dropped: the listing records that pair from the
// journal.
func (c *copier) carrySpool() error {
	path := removalSpoolPath(c.env.Paths, c.aid)
	lines, err := readSpool(path)
	if err != nil {
		return err
	}
	var keep []manifest.Line
	if err := c.view(func(r *index.ReadTx) error {
		for _, l := range lines {
			g, err := index.ParseGUID(l.FGUID)
			if err != nil {
				continue
			}
			in, ok, err := r.InstanceAt(g, l.UIDValidity, l.UID)
			if err != nil {
				return err
			}
			if !ok || in.GUID != l.GUID || (in.GoneWhy != index.GoneRemoved && in.GoneWhy != index.GoneCleanup) {
				continue
			}
			keep = append(keep, l)
		}
		return nil
	}); err != nil {
		return err
	}
	if len(keep) == 0 {
		return removeInState(c.env.Paths, c.aid, path)
	}
	if err := c.emitAll(keep); err != nil {
		return err
	}
	c.batch.dropSpool = true
	return nil
}

// DryRun is the removal dry run (R4, contract 4.3): what removal would
// take from each mailbox now, by the index alone. It copies nothing,
// removes nothing, opens the index read-only and runs no command.
type DryRun struct {
	Domain    string          `json:"domain"`
	Archive   string          `json:"archive"`
	Cutoff    int64           `json:"cutoff"`
	Mailboxes []DryRunMailbox `json:"mailboxes"`
	Total     DryRunTotal     `json:"total"`
}

// DryRunMailbox is one mailbox of a dry run. RemoveMessages counts every
// message removal would take (it takes at most CappedAt of them per
// run); KeptFlagged the old messages keep_flagged keeps, NotConfirmed the
// old ones whose archived copy is not confirmed yet, ExemptFolders the
// restore folders removal leaves alone.
type DryRunMailbox struct {
	Mbx            uint32 `json:"mbx"`
	Login          string `json:"login"`
	RemoveMessages int    `json:"remove_messages"`
	RemoveBytes    uint64 `json:"remove_bytes"`
	CappedAt       int    `json:"capped_at"`
	KeptFlagged    int    `json:"kept_flagged"`
	NotConfirmed   int    `json:"not_confirmed"`
	ExemptFolders  int    `json:"exempt_folders"`
}

// DryRunTotal sums the mailboxes.
type DryRunTotal struct {
	RemoveMessages int    `json:"remove_messages"`
	RemoveBytes    uint64 `json:"remove_bytes"`
}

// DryRunEnv is what the dry run reads.
type DryRunEnv struct {
	Paths            Paths
	Archive          config.Archive
	MailFolderPrefix string
	Destinations     Destinations
	// Clock is the arithmetic clock of the cut-off.
	Clock func() time.Time
}

// RemovalDryRun is `archive --domain D --dry-run` or `--archive A
// --dry-run`: R1 to R3 with the inventory's settings, from the index
// opened read-only, whatever the mode.
func RemovalDryRun(env DryRunEnv, inv inventory.Inventory, domain, aid string) (DryRun, error) {
	t, err := findTarget(env.Destinations, env.Paths, inv, domain, aid)
	if err != nil {
		return DryRun{}, err
	}
	if t.aid == "" {
		o, found, err := Locate(env.Paths, t.d.Domain.GUID)
		if err != nil {
			return DryRun{}, err
		}
		if !found {
			return DryRun{}, fmt.Errorf("domain %s has no archive yet; nothing was examined", t.d.Domain.Name)
		}
		t.aid = o.AID
	}
	a := t.d.Subscription.Archive
	if a.AgeDays < 1 {
		return DryRun{}, fmt.Errorf("the subscription's minimum age %d is not a number of days", a.AgeDays)
	}
	now := time.Now()
	if env.Clock != nil {
		now = env.Clock()
	}
	out := DryRun{Domain: t.d.Domain.Name, Archive: t.aid, Cutoff: now.Unix() - int64(a.AgeDays)*86400, Mailboxes: []DryRunMailbox{}}
	exempt, err := exemptNames(env.Paths, t.d.Domain.GUID, t.d.Domain.Name)
	if err != nil {
		return DryRun{}, err
	}
	ru := &rules{cutoff: out.Cutoff, keepFlagged: a.KeepFlagged, generated: generatedNames(env.MailFolderPrefix), exempt: exempt}
	err = index.Read(env.Paths.Index(t.aid), func(r *index.ReadTx) error {
		var boxes []index.Mailbox
		if err := r.ForEachMailbox(func(m index.Mailbox) error {
			if m.Live && len(m.Locals) > 0 {
				boxes = append(boxes, m)
			}
			return nil
		}); err != nil {
			return err
		}
		for _, m := range boxes {
			n, err := scanMailbox(r, m.Mbx, ru, nil)
			if err != nil {
				return err
			}
			capAt := env.Archive.RemovalCapMessages
			if p := n.live * env.Archive.RemovalCapPercent / 100; p > capAt {
				capAt = p
			}
			out.Mailboxes = append(out.Mailboxes, DryRunMailbox{Mbx: m.Mbx, Login: m.Locals[len(m.Locals)-1] + "@" + t.d.Domain.Name,
				RemoveMessages: n.candidates, RemoveBytes: n.bytes, CappedAt: capAt, KeptFlagged: n.keptFlagged,
				NotConfirmed: n.notConfirmed, ExemptFolders: n.exemptFolders})
			out.Total.RemoveMessages += n.candidates
			out.Total.RemoveBytes += n.bytes
		}
		return nil
	})
	if err != nil {
		return DryRun{}, err
	}
	return out, nil
}
