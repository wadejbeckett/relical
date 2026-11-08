package archive

// cleanup.go is clean-up by date (plan 5.4): an administrator removes the
// mail of one archived domain (optionally one mailbox) received before a
// date, whatever the subscription's mode, in two steps.
//
// The dry run (`archive-cleanup --before U --dry-run`) lists the live
// mailboxes as the copy does (5.1 steps 4-6: the Maildir check, the folder
// status, a full fetch of every folder) without staging or recording
// anything, applies R2 with the clean-up's cut-off (keep_flagged and the
// restore folders still apply) and stores the result as a plan, valid 24
// hours: every message older than the date that removal may take, by
// folder GUID, UIDVALIDITY, UID and message GUID. The plan is its only
// write. A message is counted "remove now" when the index holds it
// archived and confirmed in a snapshot it holds as present, "archived
// first" otherwise.
//
// The run (`archive-cleanup --plan P --confirm D`) copies the archive
// first, the run's budget lifted for mail older than the cut-off, so what
// was to be archived first is, and then runs removal (5.3) with the plan:
// R0 without the mode, the grace and the cap, and R2 to R6 for the fresh
// candidates that the plan also names (an intersection: a message the
// plan does not name with the same message GUID is never a candidate, so
// mail that arrived after the dry run stays).

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
)

// PlanValidity is how long a clean-up plan may be carried out (5.4).
const PlanValidity = 24 * time.Hour

// CleanupPlan is the clean-up dry run's document (contract 4.3,
// cli/archive-cleanup-dry-run.json).
type CleanupPlan struct {
	Plan      string           `json:"plan"`
	Expires   string           `json:"expires"`
	Domain    string           `json:"domain"`
	Before    int64            `json:"before"`
	Mailboxes []CleanupMailbox `json:"mailboxes"`
	Total     DryRunTotal      `json:"total"`
}

// CleanupMailbox is one mailbox of a clean-up dry run: RemoveMessages
// and RemoveBytes would go now (archived and confirmed), the
// ArchiveFirst ones are older than the date but archived by the run
// before they go; KeptFlagged counts the old messages keep_flagged keeps,
// ExemptFolders the mailbox's restore folders. Every message counted in
// RemoveMessages or ArchiveFirstMessages is in the plan.
type CleanupMailbox struct {
	Login                string `json:"login"`
	RemoveMessages       int    `json:"remove_messages"`
	RemoveBytes          uint64 `json:"remove_bytes"`
	ArchiveFirstMessages int    `json:"archive_first_messages"`
	ArchiveFirstBytes    uint64 `json:"archive_first_bytes"`
	KeptFlagged          int    `json:"kept_flagged"`
	ExemptFolders        int    `json:"exempt_folders"`
}

// planFields are the fields of the dry run's fetch (5.1 step 6, without
// what only staging needs).
var planFields = []string{"uid", "guid", "flags", "size.physical", "date.received.unixtime"}

// cleanupTarget is the archived domain a clean-up names: listed active in
// the inventory, with an archive. done ends the refusals ("nothing was
// planned", "nothing was done").
func cleanupTarget(env *SchedEnv, inv inventory.Inventory, domain, done string) (target, error) {
	t, err := findTarget(env.Destinations, env.Copy.Paths, inv, domain, "")
	if err != nil {
		return t, fmt.Errorf("%s", strings.Replace(err.Error(), "; nothing was done", "; "+done, 1))
	}
	if t.d.Domain.State != StateActive {
		return t, fmt.Errorf("domain %s is %s in the inventory; %s", domain, t.d.Domain.State, done)
	}
	o, found, err := Locate(env.Copy.Paths, t.d.Domain.GUID)
	if err != nil {
		return t, fmt.Errorf("%w; %s", err, done)
	}
	if !found {
		return t, fmt.Errorf("domain %s has no archive yet; %s", domain, done)
	}
	t.aid = o.AID
	return t, nil
}

// CleanupDryRun is `archive-cleanup --domain D [--mailbox LOCAL] --before
// U --dry-run` (5.4 step 1). It holds the archive's run.lock (waiting
// OneLockWait), lists the domain's mailboxes, and stores and prints the
// plan.
func CleanupDryRun(ctx context.Context, env SchedEnv, inv inventory.Inventory, domain, mailbox string, before int64) (CleanupPlan, error) {
	const done = "nothing was planned"
	t, err := cleanupTarget(&env, inv, domain, done)
	if err != nil {
		return CleanupPlan{}, err
	}
	now := env.clock()
	if before > now.Unix()-86400 || before > env.Copy.now().Unix()-86400 {
		return CleanupPlan{}, fmt.Errorf("the date %d is less than a day in the past; %s", before, done)
	}
	p := env.Copy.Paths
	lock, err := LockRun(p, t.aid, OneLockWait)
	if errors.Is(err, ErrBusy) {
		return CleanupPlan{}, fmt.Errorf("archive %s: %w (another relical process holds its run.lock); %s", t.aid, err, done)
	}
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	defer lock.Release()
	w := index.NewWriter(p.Index(t.aid))
	m, err := readMeta(w)
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("archive %s: %w; %s", t.aid, err, done)
	}
	switch {
	case m.Binding != t.d.Domain.GUID:
		return CleanupPlan{}, fmt.Errorf("archive %s: its index is bound to %s, not to the domain GUID %s; %s", t.aid, m.Binding, t.d.Domain.GUID, done)
	case m.State != StateActive:
		return CleanupPlan{}, fmt.Errorf("archive %s is %s; %s", t.aid, stateName(m), done)
	}
	exempt, err := exemptNames(p, t.d.Domain.GUID, t.d.Domain.Name)
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	live, err := env.Copy.Mailboxes(t.d.Domain.Name)
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("the mailboxes of %s could not be listed: %w; %s", t.d.Domain.Name, err, done)
	}
	var boxes []locator.Mailbox
	for _, mb := range live {
		if mailbox == "" || mb.Name == mailbox {
			boxes = append(boxes, mb)
		}
	}
	if mailbox != "" && len(boxes) == 0 {
		return CleanupPlan{}, fmt.Errorf("%s has no mailbox %s; %s", t.d.Domain.Name, mailbox, done)
	}
	sort.Slice(boxes, func(i, j int) bool { return boxes[i].Login < boxes[j].Login })
	items, err := os.CreateTemp(p.Dir(t.aid), ".plan-*")
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	defer removeInState(p, t.aid, items.Name())
	defer items.Close()
	pl := &planner{env: &env, w: w, aid: t.aid, items: bufio.NewWriter(items),
		ru: &rules{cutoff: before, keepFlagged: t.d.Subscription.Archive.KeepFlagged, exempt: exempt,
			generated: generatedNames(env.Copy.MailFolderPrefix)}}
	out := CleanupPlan{Domain: t.d.Domain.Name, Before: before, Mailboxes: []CleanupMailbox{}}
	var bytes uint64
	for _, mb := range boxes {
		if err := ctx.Err(); err != nil {
			return CleanupPlan{}, err
		}
		cm, ok, err := pl.mailbox(ctx, mb)
		if err != nil {
			return CleanupPlan{}, fmt.Errorf("mailbox %s: %w; %s", mb.Login, err, done)
		}
		if !ok {
			continue
		}
		out.Mailboxes = append(out.Mailboxes, cm)
		out.Total.RemoveMessages += cm.RemoveMessages
		out.Total.RemoveBytes += cm.RemoveBytes
		bytes += cm.RemoveBytes + cm.ArchiveFirstBytes
	}
	if err := pl.items.Flush(); err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	if _, err := items.Seek(0, 0); err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	expires := now.Add(PlanValidity)
	id, err := w.Plan(index.Plan{Kind: "cleanup", Cutoff: before, Mailbox: mailbox, Created: now.Unix(), Expires: expires.Unix(), Bytes: bytes},
		func(add func(index.PlanItem) error) error {
			sc := bufio.NewScanner(items)
			sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
			for sc.Scan() {
				it, err := parsePlanItem(sc.Text())
				if err != nil {
					return err
				}
				if err := add(it); err != nil {
					return err
				}
			}
			return sc.Err()
		})
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("the plan could not be stored: %w; %s", err, done)
	}
	out.Plan, out.Expires = id, stamp(expires)
	return out, nil
}

// planner is one clean-up dry run: its rules, and the plan's items as
// they are found, spooled to a file (a plan can name every message of a
// domain) and stored in one transaction at the end.
type planner struct {
	env   *SchedEnv
	w     *index.Writer
	aid   string
	ru    *rules
	items *bufio.Writer
}

// mailbox lists one mailbox (5.1 steps 4-6) and plans its old messages.
// A mailbox whose mail user no longer exists holds no mail: it is left
// out (false). Anything else that keeps the listing from being whole
// fails the dry run, so a plan never covers less than it says.
func (pl *planner) mailbox(ctx context.Context, mb locator.Mailbox) (CleanupMailbox, bool, error) {
	out := CleanupMailbox{Login: mb.Login}
	dv := pl.env.Copy.Doveadm
	if !localRE.MatchString(mb.Name) {
		return out, false, errors.New("its local part is not one Relical archives")
	}
	path, err := dv.MailboxPath(ctx, mb.Login, "INBOX")
	if errors.Is(err, dovecot.ErrNoUser) {
		return out, false, nil
	}
	if err != nil {
		return out, false, fmt.Errorf("doveadm could not give its Maildir: %w", err)
	}
	if path != mb.Path {
		return out, false, fmt.Errorf("Dovecot keeps it in %s, not in %s", path, mb.Path)
	}
	rows, err := dv.Status(ctx, mb.Login, []string{"guid", "uidvalidity"}, dovecot.Masks(pl.env.Copy.MailFolderPrefix)...)
	if err != nil {
		return out, false, fmt.Errorf("its folders could not be listed: %w", err)
	}
	for _, row := range rows {
		if err := pl.folder(ctx, mb, row, &out); err != nil {
			return out, false, fmt.Errorf("folder %q: %w", row.Name, err)
		}
	}
	return out, true, nil
}

// folder plans one folder: a restore folder is counted and left alone;
// every other folder is fetched in full into a spool file, which is then
// read against the index in one read transaction (no transaction is
// open while doveadm runs).
func (pl *planner) folder(ctx context.Context, mb locator.Mailbox, row dovecot.Folder, out *CleanupMailbox) error {
	g, err := index.ParseGUID(row.GUID)
	if err != nil {
		return err
	}
	var f index.Folder
	known := false
	if err := pl.w.View(func(r *index.ReadTx) error {
		var err error
		f, known, err = r.Folder(g)
		return err
	}); err != nil {
		return err
	}
	if !known {
		f = index.Folder{FGUID: g}
	}
	if pl.ru.exemptFolder(f, row.Name) {
		out.ExemptFolders++
		return nil
	}
	spool, err := pl.fetch(ctx, mb.Login, row.GUID)
	if err != nil {
		return err
	}
	defer removeInState(pl.env.Copy.Paths, pl.aid, spool)
	sf, err := os.Open(spool)
	if err != nil {
		return err
	}
	defer sf.Close()
	archived := known && f.UIDValidity == row.UIDValidity
	return pl.w.View(func(r *index.ReadTx) error {
		sc := bufio.NewScanner(sf)
		sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
		for sc.Scan() {
			m, err := parsePlanRow(sc.Text())
			if err != nil {
				return err
			}
			if m.Received >= pl.ru.cutoff {
				continue
			}
			if pl.ru.keepFlagged && m.Flagged() {
				out.KeptFlagged++
				continue
			}
			size, now := uint64(0), false
			if archived {
				if size, now, err = removableNow(r, g, row.UIDValidity, m); err != nil {
					return err
				}
			}
			if now {
				out.RemoveMessages++
				out.RemoveBytes += size
			} else {
				out.ArchiveFirstMessages++
				out.ArchiveFirstBytes += m.Size
			}
			if _, err := fmt.Fprintf(pl.items, "%s\t%d\t%d\t%s\n", row.GUID, row.UIDValidity, m.UID, m.GUID); err != nil {
				return err
			}
		}
		return sc.Err()
	})
}

// removableNow reports whether the index holds message m of folder g
// live, with the same message GUID, its content confirmed in a snapshot
// it holds as present (R2), and the content's size.
func removableNow(r *index.ReadTx, g index.GUID, uidv uint32, m dovecot.Message) (uint64, bool, error) {
	in, ok, err := r.InstanceAt(g, uidv, m.UID)
	if err != nil || !ok || !in.Live() || in.GUID != m.GUID {
		return 0, false, err
	}
	ct, ok, err := r.ContentN(in.Content)
	if err != nil || !ok || ct.State != index.ContentConfirmed {
		return 0, false, err
	}
	s, ok, err := r.SnapshotN(ct.Snap)
	if err != nil || !ok || s.State != index.SnapOK {
		return 0, false, err
	}
	return ct.Size, true, nil
}

// fetch lists every message of folder fguid into a spool file beside the
// index and returns its path. Exit 75 with Error lines (messages
// vanished, lab Q9) is retried once after 5 s, as the copy does.
func (pl *planner) fetch(ctx context.Context, login, fguid string) (string, error) {
	for try := 0; ; try++ {
		path, err := pl.fetchOnce(ctx, login, fguid)
		if err == nil {
			return path, nil
		}
		var de *dovecot.Error
		if try > 0 || ctx.Err() != nil || !errors.Is(err, dovecot.ErrFatal) || !errors.As(err, &de) || len(dovecot.ErrorLines([]byte(de.Stderr))) == 0 {
			return "", fmt.Errorf("its messages could not be listed: %w", err)
		}
		delay := fetchRetryDelay
		if h := pl.env.Copy.hooks; h != nil {
			delay = h.retryDelay
		}
		select {
		case <-time.After(delay):
		case <-ctx.Done():
			return "", ctx.Err()
		}
	}
}

func (pl *planner) fetchOnce(ctx context.Context, login, fguid string) (string, error) {
	f, err := os.CreateTemp(pl.env.Copy.Paths.Dir(pl.aid), ".plan-fetch-*")
	if err != nil {
		return "", err
	}
	defer f.Close()
	bw := bufio.NewWriterSize(f, 64<<10)
	err = pl.env.Copy.Doveadm.Fetch(ctx, login, fguid, planFields, func(m dovecot.Message) error {
		if strings.ContainsAny(m.GUID, "\t\n") || len(m.GUID) > 255 {
			return fmt.Errorf("the answer has message GUID %q", m.GUID)
		}
		flagged := 0
		if m.Flagged() {
			flagged = 1
		}
		_, err := fmt.Fprintf(bw, "%d\t%s\t%d\t%d\t%d\n", m.UID, m.GUID, flagged, m.Size, m.Received)
		return err
	})
	if err == nil {
		err = bw.Flush()
	}
	if err != nil {
		removeInState(pl.env.Copy.Paths, pl.aid, f.Name())
		return "", err
	}
	return f.Name(), nil
}

// parsePlanRow reads a line of fetchOnce's spool.
func parsePlanRow(s string) (dovecot.Message, error) {
	p := strings.Split(s, "\t")
	if len(p) != 5 {
		return dovecot.Message{}, fmt.Errorf("listing line %q", s)
	}
	uid, e1 := strconv.ParseUint(p[0], 10, 32)
	size, e2 := strconv.ParseUint(p[3], 10, 64)
	recv, e3 := strconv.ParseInt(p[4], 10, 64)
	if err := errors.Join(e1, e2, e3); err != nil {
		return dovecot.Message{}, fmt.Errorf("listing line %q: %w", s, err)
	}
	m := dovecot.Message{UID: uint32(uid), GUID: p[1], Size: size, Received: recv}
	if p[2] == "1" {
		m.Flags = []string{`\Flagged`}
	}
	return m, nil
}

// parsePlanItem reads a line of the plan's item spool.
func parsePlanItem(s string) (index.PlanItem, error) {
	p := strings.Split(s, "\t")
	if len(p) != 4 {
		return index.PlanItem{}, fmt.Errorf("plan line %q", s)
	}
	g, err := index.ParseGUID(p[0])
	uidv, e1 := strconv.ParseUint(p[1], 10, 32)
	uid, e2 := strconv.ParseUint(p[2], 10, 32)
	if err := errors.Join(err, e1, e2); err != nil {
		return index.PlanItem{}, fmt.Errorf("plan line %q: %w", s, err)
	}
	return index.PlanItem{FGUID: g, UIDValidity: uint32(uidv), UID: uint32(uid), GUID: p[3]}, nil
}

// RunCleanup is `archive-cleanup --domain D [--mailbox LOCAL] --plan P
// --confirm D` (5.4 step 2). It refuses, with nothing done, a --confirm
// that differs from the domain, a plan that is not the archive's, not a
// clean-up plan or expired, and a --mailbox the plan was not made for.
// Then it runs the archive's copy (waiting OneLockWait for its run.lock)
// with the budget lifted for mail older than the plan's cut-off, and
// removal with the plan. The result has action cleanup; a clean-up whose
// removal was skipped removed nothing it was asked to and fails.
func RunCleanup(ctx context.Context, env SchedEnv, inv inventory.Inventory, domain, mailbox, plan, confirm string) (ArchiveRun, error) {
	const done = "nothing was done"
	var out ArchiveRun
	if confirm != domain {
		return out, fmt.Errorf("--confirm %q is not the domain %s; %s", confirm, domain, done)
	}
	t, err := cleanupTarget(&env, inv, domain, done)
	if err != nil {
		return out, err
	}
	var p index.Plan
	found := false
	if err := index.Read(env.Copy.Paths.Index(t.aid), func(r *index.ReadTx) error {
		var err error
		p, found, err = r.Plan(plan)
		return err
	}); err != nil {
		return out, fmt.Errorf("archive %s: %w; %s", t.aid, err, done)
	}
	switch {
	case !found:
		return out, fmt.Errorf("plan %s is not a plan of the archive of %s; %s", plan, domain, done)
	case p.Kind != "cleanup":
		return out, fmt.Errorf("plan %s is not a clean-up plan; %s", plan, done)
	case !env.clock().Before(time.Unix(p.Expires, 0)):
		return out, fmt.Errorf("plan %s expired at %s; %s", plan, stamp(time.Unix(p.Expires, 0)), done)
	case mailbox != "" && p.Mailbox == "":
		return out, fmt.Errorf("plan %s was made for every mailbox of %s, not for %s; %s", plan, domain, mailbox, done)
	case mailbox != "" && mailbox != p.Mailbox:
		return out, fmt.Errorf("plan %s was made for mailbox %s, not for %s; %s", plan, p.Mailbox, mailbox, done)
	}
	start := env.Copy.now()
	s := &scheduler{env: &env, fresh: env.fresh(inv, start), plan: plan}
	cenv := env.Copy
	cenv.Deadline = start.Add(time.Duration(env.Cfg.Archive.MaxRunHours) * time.Hour)
	cenv.LockWait, cenv.After, cenv.Remove = OneLockWait, s.after(t), s.remover()
	cenv.BudgetExemptBefore = p.Cutoff
	res := env.run(ctx, cenv, t.d)
	out.KeyCreated = res.KeyCreated
	r := s.result(res, t, Outcome{})
	r.Action = "cleanup"
	planned := int(p.Items)
	rm := &r.Archive.Removal
	rm.Plan, rm.Planned = plan, &planned
	switch {
	case res.Skipped != "":
		r.OK, r.Error, r.Note = false, res.Skipped+"; nothing was done", ""
	case rm.State == job.RemovalDone:
		r.Note = joinNotes(fmt.Sprintf("plan %s: %d of %d planned messages removed", plan, rm.Removed, planned), r.Note)
	case rm.State == job.RemovalSkipped && r.OK:
		r.OK, r.Error = false, fmt.Sprintf("plan %s: nothing was removed: %s", plan, rm.Reason)
	}
	out.Results = append(out.Results, r)
	env.progress(r)
	return out, nil
}

func joinNotes(notes ...string) string {
	var out []string
	for _, n := range notes {
		if n != "" {
			out = append(out, n)
		}
	}
	return strings.Join(out, "; ")
}
