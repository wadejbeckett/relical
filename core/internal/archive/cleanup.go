package archive

// cleanup.go is clean-up by date (plan 5.4): an administrator removes the
// mail of one archived domain (optionally one mailbox) received before a
// date, whatever the subscription's mode, in two steps.
//
// The dry run (`archive-cleanup --before U --dry-run`) lists the live
// mailboxes as the copy does (5.1 steps 4-6: the Maildir check, the folder
// status, a full fetch of every folder, skipping what the copy skips)
// without staging or recording anything, applies R2 with the clean-up's
// cut-off (keep_flagged and the restore folders still apply) and stores
// the result as a plan, valid 24 hours: every message older than the date
// that removal may take, by folder GUID, UIDVALIDITY, UID and message
// GUID, with the count of each mailbox. The plan, and the deletion of the
// plans that expired (which every archive run makes too), are its only
// writes. A message is counted "remove
// now" when the index holds it archived and confirmed in a snapshot it
// holds as present, "archived first" otherwise.
//
// The run (`archive-cleanup --plan P --confirm D`) copies the archive
// first, the run's budget lifted for the messages the plan names, so what
// was to be archived first is, and then runs removal (5.3) with the plan:
// R0 without the mode, the grace and the cap, and R2 to R6 for the fresh
// candidates that the plan also names (an intersection: a message the
// plan does not name with the same message GUID is never a candidate, so
// mail that arrived after the dry run stays). Its result says, for each
// planned mailbox, what was planned, removed and left, and why.

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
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
	// Warnings name each mailbox and folder the dry run skipped, as the
	// copy skips it: nothing of it is planned.
	Warnings []string `json:"warnings"`
}

// CleanupMailbox is one mailbox of a clean-up dry run: RemoveMessages
// and RemoveBytes would go now (archived and confirmed), the
// ArchiveFirst ones are older than the date but archived by the run
// before they go; KeptFlagged counts the old messages keep_flagged keeps,
// ExemptFolders the mailbox's restore folders, SkippedFolders the
// folders the copy skips (named in the plan's warnings). Every message
// counted in RemoveMessages or ArchiveFirstMessages is in the plan.
type CleanupMailbox struct {
	Login                string `json:"login"`
	RemoveMessages       int    `json:"remove_messages"`
	RemoveBytes          uint64 `json:"remove_bytes"`
	ArchiveFirstMessages int    `json:"archive_first_messages"`
	ArchiveFirstBytes    uint64 `json:"archive_first_bytes"`
	KeptFlagged          int    `json:"kept_flagged"`
	ExemptFolders        int    `json:"exempt_folders"`
	SkippedFolders       int    `json:"skipped_folders"`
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
// OneLockWait), deletes the expired plans, lists the domain's mailboxes,
// and stores and prints the plan.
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
	// Plans live 24 hours: each dry run, and each archive run, deletes
	// those that expired.
	if _, err := w.DropPlans(now.Unix()); err != nil {
		return CleanupPlan{}, fmt.Errorf("archive %s: the expired plans could not be deleted: %w; %s", t.aid, err, done)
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
	var known []*mailboxRow
	if err := w.View(func(r *index.ReadTx) error {
		return r.ForEachMailbox(func(m index.Mailbox) error {
			known = append(known, &mailboxRow{Mailbox: m})
			return nil
		})
	}); err != nil {
		return CleanupPlan{}, fmt.Errorf("archive %s: %w; %s", t.aid, err, done)
	}
	// In the copy's order (mailboxes under a local part the index knows
	// first), so a mailbox the copy would skip is skipped here too.
	sort.SliceStable(boxes, func(a, b int) bool {
		return matchLocal(known, boxes[a].Name) != nil && matchLocal(known, boxes[b].Name) == nil
	})
	// The listings and the plan's items are spooled in the archive's
	// spool directory, which this run and every copy (both under
	// run.lock) empty when they open and close it, so a dry run that is
	// killed leaves nothing for good.
	sp, err := openSpool(spoolPath(p, t.aid))
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	defer sp.close()
	items, err := os.OpenFile(sp.path(planSpool), os.O_RDWR|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	defer items.Close()
	pl := &planner{env: &env, w: w, spool: sp, items: bufio.NewWriter(items), known: known, folders: map[index.GUID]string{},
		ru: &rules{cutoff: before, keepFlagged: t.d.Subscription.Archive.KeepFlagged, exempt: exempt,
			generated: generatedNames(env.Copy.MailFolderPrefix)}}
	out := CleanupPlan{Domain: t.d.Domain.Name, Before: before, Mailboxes: []CleanupMailbox{}}
	var bytes uint64
	var planBoxes []index.PlanMailbox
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
		if n := cm.RemoveMessages + cm.ArchiveFirstMessages; n > 0 {
			planBoxes = append(planBoxes, index.PlanMailbox{Login: mb.Login, Items: uint32(n)})
		}
	}
	sort.Slice(out.Mailboxes, func(i, j int) bool { return out.Mailboxes[i].Login < out.Mailboxes[j].Login })
	sort.Slice(planBoxes, func(i, j int) bool { return planBoxes[i].Login < planBoxes[j].Login })
	out.Warnings = orEmpty(pl.warnings)
	if err := pl.items.Flush(); err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	if _, err := items.Seek(0, 0); err != nil {
		return CleanupPlan{}, fmt.Errorf("%w; %s", err, done)
	}
	expires := now.Add(PlanValidity)
	id, err := w.Plan(index.Plan{Kind: "cleanup", Cutoff: before, Mailbox: mailbox, Created: now.Unix(), Expires: expires.Unix(), Bytes: bytes, Mailboxes: planBoxes},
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

// planSpool is the name of the plan's item spool in the spool directory.
const planSpool = "plan-items"

// spoolPath is the archive's spool directory.
func spoolPath(p Paths, aid string) string { return filepath.Join(p.Dir(aid), "spool") }

// planner is one clean-up dry run: its rules, the index's mailboxes, and
// the plan's items as they are found, spooled to a file (a plan can name
// every message of a domain) and stored at the end.
type planner struct {
	env   *SchedEnv
	w     *index.Writer
	spool *spoolDir
	ru    *rules
	items *bufio.Writer
	// known are the index's mailboxes, used as the copy uses them to
	// match a live mailbox; folders the folder GUIDs listed so far, with
	// the login of their mailbox.
	known   []*mailboxRow
	folders map[index.GUID]string
	// warnings name what the dry run skipped, as the copy skips it.
	warnings []string
}

func (pl *planner) warn(format string, a ...any) {
	pl.warnings = append(pl.warnings, fmt.Sprintf(format, a...))
}

// mailbox lists one mailbox (5.1 steps 4-6) and plans its old messages.
// It applies the copy's rules (listing.go): a mailbox or folder the copy
// skips (a local part Relical does not archive, no INBOX, an INBOX GUID
// another mailbox has, a folder without a GUID or UIDVALIDITY, a name
// that cannot be archived, a folder GUID listed twice or held under
// another mailbox) is skipped with a warning and never planned, since
// the run would neither archive nor remove its mail. A mailbox whose mail
// user no longer exists holds no mail: it is left out (false). A command
// that fails keeps the listing from being whole and fails the dry run,
// so a plan never covers less than it says.
func (pl *planner) mailbox(ctx context.Context, mb locator.Mailbox) (CleanupMailbox, bool, error) {
	out := CleanupMailbox{Login: mb.Login}
	dv := pl.env.Copy.Doveadm
	skip := func(format string, a ...any) (CleanupMailbox, bool, error) {
		if k := matchLocal(pl.known, mb.Name); k != nil {
			k.used = true
		}
		pl.warn("mailbox %s: %s; skipped, nothing of it was planned", mb.Login, fmt.Sprintf(format, a...))
		return out, false, nil
	}
	if !localRE.MatchString(mb.Name) {
		return skip("its local part is not one Relical archives")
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
	var inbox *dovecot.Folder
	listed := map[string]int{}
	for i := range rows {
		if rows[i].Name == "INBOX" {
			inbox = &rows[i]
		}
		listed[rows[i].GUID]++
	}
	if inbox == nil {
		return skip("Dovecot listed no INBOX")
	}
	ig, err := index.ParseGUID(inbox.GUID)
	if err != nil {
		return skip("its INBOX GUID %q: %v", inbox.GUID, err)
	}
	var row *mailboxRow
	for _, k := range pl.known {
		if k.InboxGUID == ig {
			row = k
			break
		}
	}
	if row != nil && row.used {
		return skip("its INBOX has GUID %s, as another mailbox's (a Maildir copied with Dovecot's files)", ig)
	}
	if row == nil {
		row = matchLocal(pl.known, mb.Name)
	}
	if row != nil && row.used {
		return skip("another mailbox has the same archive mailbox number %d", row.Mbx)
	}
	var mbx uint32 // 0: a mailbox the index does not hold yet
	if row != nil {
		row.used = true
		mbx = row.Mbx
	}
	for _, f := range rows {
		if err := pl.folder(ctx, mb, mbx, f, listed[f.GUID], &out); err != nil {
			return out, false, fmt.Errorf("folder %q: %w", f.Name, err)
		}
	}
	return out, true, nil
}

// folder plans one folder: a folder the copy skips is skipped, a restore
// folder is counted and left alone; every other folder is fetched in
// full into a spool file, which is then read against the index in one
// read transaction (no transaction is open while doveadm runs). times
// is how often the status listing named the folder's GUID.
func (pl *planner) folder(ctx context.Context, mb locator.Mailbox, mbx uint32, row dovecot.Folder, times int, out *CleanupMailbox) error {
	skip := func(format string, a ...any) error {
		out.SkippedFolders++
		pl.warn("mailbox %s, folder %q: %s; skipped, nothing of it was planned", mb.Login, row.Name, fmt.Sprintf(format, a...))
		return nil
	}
	g, err := index.ParseGUID(row.GUID)
	if err != nil {
		return skip("it has GUID %q", row.GUID)
	}
	if times > 1 {
		// A folder copied on disk with its dovecot-uidlist carries the
		// original's GUID; neither can be archived under it.
		return skip("Dovecot lists folder GUID %s %d times", g, times)
	}
	if row.UIDValidity == 0 {
		return skip("Dovecot gave it UIDVALIDITY 0")
	}
	if err := manifest.Validate(&manifest.Folder{Mbx: max(mbx, 1), FGUID: row.GUID, UIDValidity: row.UIDValidity, Name: row.Name}); err != nil {
		return skip("its name cannot be archived (%v)", err)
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
	if known && f.Mbx != mbx {
		return skip("the index holds folder %s under another mailbox", g)
	}
	if other, ok := pl.folders[g]; ok && other != mb.Login {
		return skip("folder GUID %s is listed in mailbox %s too (a folder copied with Dovecot's files)", g, other)
	}
	pl.folders[g] = mb.Login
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
	defer pl.spool.remove(spool)
	sf, err := os.Open(pl.spool.path(spool))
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

// fetch lists every message of folder fguid into a file of the spool
// directory and returns its name. Exit 75 with Error lines (messages
// vanished, lab Q9) is retried once after 5 s, as the copy does.
func (pl *planner) fetch(ctx context.Context, login, fguid string) (string, error) {
	for try := 0; ; try++ {
		name, err := pl.fetchOnce(ctx, login, fguid)
		if err == nil {
			return name, nil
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
	name := "plan-fetch-" + fguid
	f, err := os.OpenFile(pl.spool.path(name), os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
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
		pl.spool.remove(name)
		return "", err
	}
	return name, nil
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
// with the budget lifted for the messages the plan names, and
// removal with the plan. The result has action cleanup and, in removal,
// what was planned, removed and left of each mailbox, with why. A
// clean-up fails when its removal was skipped (nothing it was asked to
// remove went) or stopped, or when a planned mailbox's messages were
// left because something failed; the next run does not carry the plan,
// so the error asks for a new dry run.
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
	cenv.BudgetPlan = plan
	res := env.run(ctx, cenv, t.d)
	out.KeyCreated = res.KeyCreated
	r := s.result(res, t, Outcome{})
	r.Action = "cleanup"
	planned := int(p.Items)
	rm := &r.Archive.Removal
	rm.Plan, rm.Planned = plan, &planned
	if rm.Mailboxes == nil {
		// Removal did not run (the copy failed or was refused): every
		// planned message of every mailbox was left.
		rm.Mailboxes = []job.RemovalMailbox{}
		for _, m := range p.Mailboxes {
			rm.Mailboxes = append(rm.Mailboxes, job.RemovalMailbox{Login: m.Login, Planned: int(m.Items), Skipped: int(m.Items),
				Reason: "removal was skipped: " + rm.Reason, Failed: true})
		}
	}
	fail := func(msg string) {
		r.OK = false
		r.Error = joinNotes(r.Error, msg)
	}
	switch {
	case res.Skipped != "":
		r.OK, r.Error, r.Note = false, res.Skipped+"; nothing was done", ""
	case rm.State == job.RemovalSkipped && r.OK:
		fail(fmt.Sprintf("plan %s: nothing was removed: %s", plan, rm.Reason))
	case rm.State == job.RemovalStopped:
		fail(fmt.Sprintf("plan %s: removal stopped after %d of %d planned messages: %s; run a new dry run to continue", plan, rm.Removed, planned, rm.Reason))
	case rm.State == job.RemovalDone:
		r.Note = joinNotes(fmt.Sprintf("plan %s: %d of %d planned messages removed", plan, rm.Removed, planned), r.Note)
		var left []string
		for _, m := range rm.Mailboxes {
			if m.Failed {
				left = append(left, fmt.Sprintf("%s: %s left: %s", m.Login, plural(m.Skipped, "planned message", "planned messages"), m.Reason))
			}
		}
		if len(left) > 0 {
			fail(fmt.Sprintf("plan %s: %d of %d planned messages removed; %s; run a new dry run to continue", plan, rm.Removed, planned, strings.Join(left, "; ")))
		}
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
