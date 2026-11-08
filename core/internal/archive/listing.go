package archive

// listing.go lists the domain's mailboxes and folders (plan 5.1 steps
// 4-7): the mailbox path check, the status-based skip, the fetch of a
// changed folder into a spool file (validated whole before anything of it
// is used), the merge-join of that listing with the index, and the
// hashing and staging of what the join queued.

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
	"unicode/utf8"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/locator"
)

// statusFields are the fields of the folder listing (5.1 step 5).
var statusFields = []string{"guid", "uidvalidity", "uidnext", "messages", "highestmodseq", "vsize"}

// fetchFields are the fields of a folder's fetch (5.1 step 6). date.saved
// is never used (lab Q1, Q6). storageid names the message's file: Dovecot
// keeps a message's GUID when it copies, moves or imports it under a new
// file name (C18), so the GUID alone cannot find the file.
var fetchFields = []string{"uid", "guid", "storageid", "flags", "size.physical", "date.received.unixtime"}

// imapFlags are the system flags Relical keeps, by their Maildir letters
// (keywords do not survive a file restore, lab Q6).
var imapFlags = map[string]byte{`\Draft`: 'D', `\Flagged`: 'F', `\Answered`: 'R', `\Seen`: 'S', `\Deleted`: 'T'}

func flagBits(flags []string) uint8 {
	var letters []byte
	for _, f := range flags {
		if l, ok := imapFlags[f]; ok {
			letters = append(letters, l)
		}
	}
	return index.FlagBits(string(letters))
}

// mailboxRow is a mailbox of the index, for matching the live ones.
type mailboxRow struct {
	index.Mailbox
	used bool // matched by a live mailbox this run
}

// mailboxes lists every mailbox of the domain and archives what changed
// (5.1 steps 4-7). Only a failure that stops the run is returned; a
// mailbox's own problems are warnings or failures of the result.
func (c *copier) mailboxes(ctx context.Context) error {
	live, err := c.env.Mailboxes(c.d.Domain.Name)
	if err != nil {
		c.complete = false
		c.res.fail(fmt.Errorf("the mailboxes of %s could not be listed: %w", c.d.Domain.Name, err))
		return nil
	}
	var known []*mailboxRow
	var maxMbx uint32
	if err := c.view(func(r *index.ReadTx) error {
		return r.ForEachMailbox(func(m index.Mailbox) error {
			known = append(known, &mailboxRow{Mailbox: m})
			if m.Mbx > maxMbx {
				maxMbx = m.Mbx
			}
			return nil
		})
	}); err != nil {
		return err
	}
	// Mailboxes under a local part the index knows are listed first, so a
	// Maildir copied from one of them with Dovecot's files (the same
	// INBOX GUID under a new local part) finds its GUID taken this run
	// and is never taken for a rename of the original.
	sort.SliceStable(live, func(a, b int) bool {
		return matchLocal(known, live[a].Name) != nil && matchLocal(known, live[b].Name) == nil
	})
	c.runFolders = map[index.GUID]uint32{}
	for _, mb := range live {
		c.liveLogins[mb.Login] = true
	}
	for _, mb := range live {
		if c.timeUp || c.pastDeadline() {
			c.timeUp, c.complete = true, false
			c.setStopped("the time limit of the run was reached")
			break
		}
		if err := ctx.Err(); err != nil {
			return err
		}
		if err := c.mailbox(ctx, mb, &known, &maxMbx); err != nil {
			return err
		}
	}
	if c.timeUp || c.mailboxSkipped {
		// A mailbox that could not be listed may be one of these under a
		// new local part: none is taken as gone this run.
		return nil
	}
	for _, k := range known {
		if k.Live && !k.used {
			var lines []manifest.Line
			job := ""
			if j := c.journal; j != nil {
				var err error
				if lines, job, err = c.journalGone(j.FGUID, k.Mbx, nil); err != nil {
					return err
				}
			}
			if err := c.emitAll(append(lines, &manifest.MailboxGone{Mbx: k.Mbx})); err != nil {
				return err
			}
			if job != "" {
				if err := c.resolveJournal(job); err != nil {
					return err
				}
			}
		}
	}
	return nil
}

// journalGone resolves the removal journal a crash left when its folder g
// leaves this run's listing (5.3, crash and restart): the folder is gone,
// its mailbox mbx is gone, or it is listed under a new UIDVALIDITY. Every
// pair of the journal still live in the index whose message GUID the new
// listing does not hold (listed, nil when nothing of the folder is listed)
// was removed: it is a gone line with the journal's why, to be written
// before the line that takes the rest of the folder gone with why folder
// or mailbox. It returns those lines and the journal's job, which is ""
// when the journal is not of folder g of mailbox mbx.
func (c *copier) journalGone(g index.GUID, mbx uint32, listed map[string]bool) ([]manifest.Line, string, error) {
	j := c.journal
	if j == nil || j.FGUID != g {
		return nil, "", nil
	}
	var lines []manifest.Line
	job := ""
	err := c.view(func(r *index.ReadTx) error {
		f, ok, err := r.Folder(g)
		if err != nil || !ok || f.Mbx != mbx {
			return err
		}
		job = j.Job
		if !f.Alive || f.UIDValidity != j.UIDValidity {
			return nil
		}
		for _, p := range j.Pairs {
			in, ok, err := r.Instance(g, p.UID)
			if err != nil {
				return err
			}
			if ok && in.Live() && in.GUID == p.GUID && !listed[p.GUID] {
				lines = append(lines, &manifest.Gone{FGUID: g.String(), UID: p.UID, Why: j.Why().String()})
			}
		}
		return nil
	})
	return lines, job, err
}

// resolveJournal clears the removal journal of job once this run's lines
// resolve it: in the transaction of the open batch that carries them, or
// now when nothing is written.
func (c *copier) resolveJournal(job string) error {
	c.journal = nil
	if c.batch != nil {
		c.batch.clearJournal = job
		return nil
	}
	return c.w.ClearJournal(job)
}

// staleJournal clears a removal journal whose folder the index no longer
// holds alive under the journal's UIDVALIDITY: no listing can resolve it,
// and its pairs went with their folder or mailbox. Left, it would refuse
// every later removal.
func (c *copier) staleJournal() error {
	j := c.journal
	if j == nil {
		return nil
	}
	stale := false
	if err := c.view(func(r *index.ReadTx) error {
		f, ok, err := r.Folder(j.FGUID)
		stale = err == nil && (!ok || !f.Alive || f.UIDValidity != j.UIDValidity)
		return err
	}); err != nil || !stale {
		return err
	}
	c.journal = nil
	if err := c.w.ClearJournal(j.Job); err != nil {
		return err
	}
	c.res.warn("the removal journal of job %s names folder %s/%d, which the index no longer holds; its messages went with their folder or mailbox, and it is cleared", j.Job, j.FGUID, j.UIDValidity)
	return nil
}

func (c *copier) pastDeadline() bool {
	return !c.env.Deadline.IsZero() && !c.env.now().Before(c.env.Deadline)
}

func (c *copier) setStopped(why string) {
	if c.stopped == "" {
		c.stopped = why
		c.res.Behind = why
	}
}

// whyUnlisted is why mailbox login was not listed whole: the first
// failure or warning this run gave about it since it began (from the
// counts of each then), else why the run stopped.
func (c *copier) whyUnlisted(login string, warned, failed int) string {
	for _, l := range [][]string{c.res.Failures[failed:], c.res.Warnings[warned:]} {
		for _, w := range l {
			for _, p := range []string{"mailbox " + login + ": ", "mailbox " + login + ", "} {
				if rest, ok := strings.CutPrefix(w, p); ok {
					return rest
				}
			}
		}
	}
	if c.stopped != "" {
		return c.stopped
	}
	return "it was not listed whole"
}

// matchLocal marks the index mailbox with local part local used, so a
// mailbox that is there but could not be listed is never taken as gone.
func matchLocal(known []*mailboxRow, local string) *mailboxRow {
	for _, k := range known {
		if len(k.Locals) > 0 && k.Locals[len(k.Locals)-1] == local {
			return k
		}
	}
	return nil
}

// mailbox lists one mailbox and archives its changed folders.
func (c *copier) mailbox(ctx context.Context, mb locator.Mailbox, knownp *[]*mailboxRow, maxMbx *uint32) error {
	// Removal acts only on a mailbox this run listed whole (plan 5.3
	// R0.5): one whose every folder was fetched or validly skipped.
	was := c.complete
	c.complete, c.curMbx = true, 0
	warned, failed := len(c.res.Warnings), len(c.res.Failures)
	defer func() {
		if c.complete && c.curMbx != 0 {
			c.listedMbx[c.curMbx] = mb
		} else {
			c.unlisted[mb.Login] = c.whyUnlisted(mb.Login, warned, failed)
		}
		c.complete = c.complete && was
	}()
	known := *knownp
	skip := func(format string, a ...any) error {
		if k := matchLocal(known, mb.Name); k != nil {
			k.used = true
		}
		c.complete, c.mailboxSkipped = false, true
		c.res.warn("mailbox %s: %s", mb.Login, fmt.Sprintf(format, a...))
		return nil
	}
	if !localRE.MatchString(mb.Name) {
		return skip("its local part is not one Relical archives; skipped")
	}
	path, err := c.env.Doveadm.MailboxPath(ctx, mb.Login, "INBOX")
	if ctx.Err() != nil {
		return ctx.Err()
	}
	if errors.Is(err, dovecot.ErrNoUser) {
		return skip("the mail user does not exist; skipped, its archive is kept")
	}
	if err != nil {
		return skip("doveadm could not give its Maildir: %v; skipped", err)
	}
	if path != mb.Path {
		return skip("Dovecot keeps it in %s, not in %s, so the files hashed and the messages listed could differ; skipped", path, mb.Path)
	}
	rows, err := c.env.Doveadm.Status(ctx, mb.Login, statusFields, dovecot.Masks(c.env.MailFolderPrefix)...)
	if ctx.Err() != nil {
		return ctx.Err()
	}
	if err != nil {
		return skip("its folders could not be listed (%v); left unchanged this run", err)
	}
	var inbox *dovecot.Folder
	for i := range rows {
		if rows[i].Name == "INBOX" {
			inbox = &rows[i]
		}
	}
	if inbox == nil {
		return skip("Dovecot listed no INBOX; left unchanged this run")
	}
	ig, err := index.ParseGUID(inbox.GUID)
	if err != nil {
		return skip("its INBOX GUID %q: %v", inbox.GUID, err)
	}
	var row *mailboxRow
	for _, k := range known {
		if k.InboxGUID == ig {
			row = k
			break
		}
	}
	if row != nil && row.used {
		// Another mailbox of this run has the same INBOX GUID: one Maildir
		// was copied from the other with Dovecot's files, and the copy
		// cannot be archived under GUIDs that are the other's.
		return skip("its INBOX has GUID %s, as mailbox %s's (a Maildir copied with Dovecot's files); skipped until Dovecot gives it GUIDs of its own", ig, row.Locals[len(row.Locals)-1])
	}
	if row == nil {
		row = matchLocal(known, mb.Name)
	}
	if row != nil && row.used {
		return skip("another mailbox of this run has the same archive mailbox number %d; skipped", row.Mbx)
	}
	declare := false
	if row == nil {
		*maxMbx++
		row = &mailboxRow{Mailbox: index.Mailbox{Mbx: *maxMbx, Locals: []string{mb.Name}, InboxGUID: ig, Live: true}}
		*knownp = append(*knownp, row)
		declare = true
	} else if row.Locals[len(row.Locals)-1] != mb.Name || row.InboxGUID != ig || !row.Live {
		declare = true
	}
	row.used = true
	c.curMbx = row.Mbx
	if declare {
		if err := c.emit(&manifest.Mailbox{Mbx: row.Mbx, Local: mb.Name, InboxGUID: inbox.GUID}); err != nil {
			return err
		}
	}
	folders := map[index.GUID]index.Folder{}
	if err := c.view(func(r *index.ReadTx) error {
		return r.ForEachFolder(func(f index.Folder) error {
			if f.Mbx == row.Mbx {
				folders[f.FGUID] = f
			}
			return nil
		})
	}); err != nil {
		return err
	}
	m := &mbox{login: mb.Login, maildir: mb.Path, mbx: row.Mbx, folders: folders, seen: map[index.GUID]bool{}}
	for _, f := range rows {
		if c.timeUp || c.pastDeadline() {
			// Folders of this mailbox not reached are not gone.
			c.timeUp, c.complete = true, false
			c.setStopped("the time limit of the run was reached")
			return nil
		}
		if err := ctx.Err(); err != nil {
			return err
		}
		if err := c.folder(ctx, m, f); err != nil {
			return err
		}
		if m.failed != nil {
			c.complete = false
			c.res.fail(fmt.Errorf("mailbox %s: %w", mb.Login, m.failed))
			return nil
		}
	}
	var gone []string
	for g, f := range folders {
		if f.Alive && !m.seen[g] {
			gone = append(gone, g.String())
		}
	}
	sort.Strings(gone)
	for _, s := range gone {
		g, _ := index.ParseGUID(s)
		lines, job, err := c.journalGone(g, row.Mbx, nil)
		if err != nil {
			return err
		}
		if err := c.emitAll(append(lines, &manifest.FolderGone{FGUID: s})); err != nil {
			return err
		}
		if job != "" {
			if err := c.resolveJournal(job); err != nil {
				return err
			}
		}
	}
	return nil
}

// mbox is the mailbox being listed.
type mbox struct {
	login, maildir string
	mbx            uint32
	folders        map[index.GUID]index.Folder
	seen           map[index.GUID]bool
	// failed stops the mailbox (a stage on another file system).
	failed error
}

// folder archives one folder of the status listing.
func (c *copier) folder(ctx context.Context, m *mbox, row dovecot.Folder) error {
	g, err := index.ParseGUID(row.GUID)
	if err != nil {
		c.complete = false
		c.res.warn("mailbox %s: folder %q has GUID %q; skipped", m.login, row.Name, row.GUID)
		return nil
	}
	warn := func(format string, a ...any) {
		c.complete = false
		c.res.warn("mailbox %s, folder %q: %s", m.login, row.Name, fmt.Sprintf(format, a...))
	}
	if m.seen[g] {
		// A folder copied on disk with its dovecot-uidlist carries the
		// original's GUID. It cannot be archived under that GUID, so the
		// run is not complete while it is there.
		warn("Dovecot lists folder GUID %s a second time; skipped", g)
		return nil
	}
	m.seen[g] = true
	if row.UIDValidity == 0 {
		warn("Dovecot gave it UIDVALIDITY 0; skipped")
		return nil
	}
	decl := &manifest.Folder{Mbx: m.mbx, FGUID: row.GUID, UIDValidity: row.UIDValidity, Name: row.Name}
	if err := manifest.Validate(decl); err != nil {
		warn("its name cannot be archived (%v); skipped", err)
		return nil
	}
	f, known := m.folders[g]
	if !known {
		other := false
		if err := c.view(func(r *index.ReadTx) error {
			_, ok, err := r.Folder(g)
			other = ok
			return err
		}); err != nil {
			return err
		}
		if other {
			warn("the index holds folder %s under another mailbox; skipped", g)
			return nil
		}
	}
	if mbx, ok := c.runFolders[g]; ok && mbx != m.mbx {
		warn("folder GUID %s is listed in another mailbox of this run too (a folder copied with Dovecot's files); skipped until Dovecot gives it a GUID of its own", g)
		return nil
	}
	c.runFolders[g] = m.mbx
	var pre []manifest.Line
	fresh := !known || f.UIDValidity != row.UIDValidity
	switch {
	case fresh || !f.Alive:
		pre = append(pre, decl)
	case f.Name() != row.Name:
		pre = append(pre, &manifest.Rename{FGUID: row.GUID, Name: row.Name})
	}
	if r := c.exempt[row.GUID]; r != "" && (fresh || f.Exempt != r) {
		pre = append(pre, &manifest.Exempt{FGUID: row.GUID, Restore: r})
	}
	// The folder of a removal journal a crash left is always fetched: its
	// listing resolves the journal (5.3, crash and restart).
	unchanged := known && !fresh && f.Alive && !f.Dirty && !c.forceFull && !c.journalNames(g, f.UIDValidity) &&
		f.UIDNext == row.UIDNext && f.Messages == uint32(row.Messages) && f.HighestModseq == row.HighestModseq
	if unchanged {
		c.full = false
		return c.emitAll(pre)
	}
	l, err := c.fetch(ctx, m, row, g)
	if err != nil {
		return err
	}
	if l == nil {
		c.complete = false
		return nil
	}
	defer c.spool.remove(l.name)
	if l.rows == 0 && row.Messages > 0 {
		warn("Dovecot listed %d messages but fetched none (the folder vanished); skipped this run", row.Messages)
		return nil
	}
	q, err := c.join(m, row, g, fresh, l)
	if err != nil {
		var reused *uidReused
		if errors.As(err, &reused) {
			c.alarm(index.AlarmUIDReused, map[string]any{"mailbox": m.login, "folder": row.Name, "fguid": row.GUID,
				"uid": reused.uid, "indexed_guid": reused.indexed, "listed_guid": reused.listed},
				func(a index.Alarm) bool { return strings.Contains(string(a.Detail), `"fguid":"`+row.GUID+`"`) })
			warn("UID %d holds message %s, the index has %s for it; the folder is skipped until an administrator looks at it", reused.uid, reused.listed, reused.indexed)
			return nil
		}
		return err
	}
	defer c.spool.remove(q.name)
	if fresh && known {
		// The old generation goes with why folder; a journal of it is
		// resolved first by what the new one lists.
		lines, job, err := c.journalFresh(g, m.mbx, l)
		if err != nil {
			return err
		}
		pre = append(lines, pre...)
		if job != "" {
			q.journal = job
		}
	}
	if err := c.emitAll(pre); err != nil {
		return err
	}
	if err := q.emitEvents(c); err != nil {
		return err
	}
	if q.journal != "" {
		// The journal's pairs gone from this listing are in the open
		// batch; the journal is cleared in that batch's transaction, or
		// now when the listing recorded nothing.
		if err := c.resolveJournal(q.journal); err != nil {
			return err
		}
	}
	if len(q.reappeared) > 0 {
		c.alarm(index.AlarmExpungeIneffective, map[string]any{"mailbox": m.login, "folder": row.Name, "fguid": row.GUID,
			"uidvalidity": row.UIDValidity, "messages": q.reappeared, "count": q.reappearedN},
			func(a index.Alarm) bool { return strings.Contains(string(a.Detail), `"fguid":"`+row.GUID+`"`) })
		warn("%d messages Relical recorded as removed are still listed, so an expunge did not take; removal stops for the archive until an administrator looks at it", q.reappearedN)
	}
	dirty := q.dirty
	if q.queued > 0 {
		left, unplanned, err := c.stage(ctx, m, row, q)
		if err != nil {
			return err
		}
		if left {
			c.complete = false
		}
		// Mail a clean-up's budget left (mail its plan does not name) makes
		// the folder dirty, so the next run lists it again, but the
		// listing was whole: removal may act on the mailbox.
		dirty = dirty || left || unplanned
	}
	if q.dirty {
		c.complete = false
	}
	return c.addState(index.FolderState{FGUID: g, UIDNext: row.UIDNext, Messages: uint32(row.Messages),
		HighestModseq: row.HighestModseq, ListedAt: c.env.now().Unix(), Dirty: dirty, Seen: q.seen})
}

func (c *copier) emitAll(lines []manifest.Line) error {
	for _, l := range lines {
		if err := c.emit(l); err != nil {
			return err
		}
	}
	return nil
}

// listed is a folder's fetch, spooled to a file.
type listed struct {
	name, path string
	rows       int
}

// fetch lists every message of the folder into a spool file (5.1 step 6):
// in strictly ascending UID, each GUID without "/" or a control character
// (dovecot.Fetch refuses the rest) and valid UTF-8 of at most 255 bytes.
// Exit 75 with Error lines (messages vanished, lab Q9) is retried once
// after 5 s. A listing that fails is nil with a warning: nothing of the
// folder is recorded this run.
func (c *copier) fetch(ctx context.Context, m *mbox, row dovecot.Folder, g index.GUID) (*listed, error) {
	name := "fetch-" + g.String()
	for try := 0; ; try++ {
		l, err := c.fetchOnce(ctx, m, row, name)
		if ctx.Err() != nil {
			c.spool.remove(name)
			return nil, ctx.Err()
		}
		if err == nil {
			return l, nil
		}
		c.spool.remove(name)
		var de *dovecot.Error
		if try == 0 && errors.Is(err, dovecot.ErrFatal) && errors.As(err, &de) && len(dovecot.ErrorLines([]byte(de.Stderr))) > 0 {
			delay := fetchRetryDelay
			if h := c.env.hooks; h != nil {
				delay = h.retryDelay
			}
			select {
			case <-time.After(delay):
				continue
			case <-ctx.Done():
				return nil, ctx.Err()
			}
		}
		c.res.warn("mailbox %s, folder %q: its messages could not be listed (%v); nothing of it was recorded this run", m.login, row.Name, err)
		return nil, nil
	}
}

func (c *copier) fetchOnce(ctx context.Context, m *mbox, row dovecot.Folder, name string) (*listed, error) {
	path := c.spool.path(name)
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	bw := bufio.NewWriterSize(f, 64<<10)
	l := &listed{name: name, path: path}
	err = c.env.Doveadm.Fetch(ctx, m.login, row.GUID, fetchFields, func(msg dovecot.Message) error {
		if !utf8.ValidString(msg.GUID) || len(msg.GUID) > 255 {
			return fmt.Errorf("the answer has message GUID %q", msg.GUID)
		}
		if !utf8.ValidString(msg.StorageID) || len(msg.StorageID) > 255 || strings.Contains(msg.StorageID, ":2,") {
			return fmt.Errorf("the answer has storage id %q for message %s", msg.StorageID, msg.GUID)
		}
		if msg.Size > 1<<32-1 {
			return fmt.Errorf("message %s is %d bytes", msg.GUID, msg.Size)
		}
		l.rows++
		_, err := fmt.Fprintf(bw, "%d\t%s\t%d\t%d\t%d\t%s\n", msg.UID, msg.GUID, flagBits(msg.Flags), msg.Size, msg.Received, msg.StorageID)
		return err
	})
	if err != nil {
		return nil, err
	}
	if err := bw.Flush(); err != nil {
		return nil, err
	}
	return l, nil
}

// rowReader reads a spool of listing rows.
type rowReader struct {
	f  *os.File
	sc *bufio.Scanner
}

func openRows(path string) (*rowReader, error) {
	f, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	return &rowReader{f: f, sc: sc}, nil
}

func (r *rowReader) close() { r.f.Close() }

// next returns the next row of a fetch spool.
func (r *rowReader) next() (index.Listed, bool, error) {
	if !r.sc.Scan() {
		return index.Listed{}, false, r.sc.Err()
	}
	p := strings.Split(r.sc.Text(), "\t")
	if len(p) != 6 {
		return index.Listed{}, false, fmt.Errorf("listing spool line %q", r.sc.Text())
	}
	uid, e1 := strconv.ParseUint(p[0], 10, 32)
	fl, e2 := strconv.ParseUint(p[2], 10, 8)
	size, e3 := strconv.ParseUint(p[3], 10, 32)
	recv, e4 := strconv.ParseInt(p[4], 10, 64)
	if err := errors.Join(e1, e2, e3, e4); err != nil {
		return index.Listed{}, false, fmt.Errorf("listing spool line %q: %w", r.sc.Text(), err)
	}
	return index.Listed{UID: uint32(uid), GUID: p[1], Flags: uint8(fl), Size: uint32(size), Received: recv, StorageID: p[5]}, true, nil
}

// uidReused is one UID that holds another message than the index records
// under the same UIDVALIDITY, which Dovecot never does.
type uidReused struct {
	uid             uint32
	indexed, listed string
}

func (e *uidReused) Error() string { return fmt.Sprintf("uid %d reused", e.uid) }

// queued is what the join of one folder produced: its events (in a spool
// of manifest lines) and the messages to hash and stage (in a queue
// spool), and whether anything was left for a later listing.
type queued struct {
	name, path     string // the queue
	evName, evPath string // the events
	fguid          string
	queued         int
	dirty          bool
	// seen is the index's dirty sequence when the join read it: a dirty
	// mark set after it (a confirmation during this folder's staging)
	// survives the folder's listing state.
	seen uint64
	// journal is the job of the removal journal this listing resolved.
	journal string
	// reappeared are messages (at most maxReappeared of reappearedN) the
	// index records as removed by Relical that the folder lists again.
	reappeared  []string
	reappearedN int
}

// maxReappeared bounds the messages an expunge-ineffective alarm names.
const maxReappeared = 20

// journalNames reports whether the removal journal names folder g of
// UIDVALIDITY uidv.
func (c *copier) journalNames(g index.GUID, uidv uint32) bool {
	return c.journal != nil && c.journal.FGUID == g && c.journal.UIDValidity == uidv
}

// journalFresh is journalGone for folder g listed under a new UIDVALIDITY:
// a journalled message whose GUID the new listing l holds was not removed.
func (c *copier) journalFresh(g index.GUID, mbx uint32, l *listed) ([]manifest.Line, string, error) {
	j := c.journal
	if j == nil || j.FGUID != g {
		return nil, "", nil
	}
	want := map[string]bool{}
	for _, p := range j.Pairs {
		want[p.GUID] = true
	}
	listedGUIDs := map[string]bool{}
	rr, err := openRows(l.path)
	if err != nil {
		return nil, "", err
	}
	defer rr.close()
	for {
		li, ok, err := rr.next()
		if err != nil {
			return nil, "", err
		}
		if !ok {
			break
		}
		if want[li.GUID] {
			listedGUIDs[li.GUID] = true
		}
	}
	return c.journalGone(g, mbx, listedGUIDs)
}

// The kinds of a queued message: a new instance, a live instance of a
// content that is neither confirmed nor pending (repair, 5.1 step 6), or
// an instance the index recorded gone with its mailbox or folder that is
// listed again (revive: its add brings it back live).
const (
	queueNew    = 'N'
	queueRepair = 'R'
	queueRevive = 'V'
)

// join merge-joins the folder's listing with its live instances in the
// index (5.1 step 6), in two passes inside one read transaction: the first
// finds a UID that holds another message (uid-reused: nothing of the
// folder is recorded), the second writes the events and the queue. A
// fresh folder (new, or of a new UIDVALIDITY) has no instances to join:
// everything listed is new.
func (c *copier) join(m *mbox, row dovecot.Folder, g index.GUID, fresh bool, l *listed) (*queued, error) {
	q := &queued{name: "queue-" + g.String(), evName: "events-" + g.String(), fguid: row.GUID}
	q.path, q.evPath = c.spool.path(q.name), c.spool.path(q.evName)
	qf, err := os.OpenFile(q.path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return nil, err
	}
	defer qf.Close()
	qw := bufio.NewWriterSize(qf, 64<<10)
	ev, err := newEventSpool(q.evPath)
	if err != nil {
		return nil, err
	}
	defer ev.close()
	enqueue := func(kind byte, uid uint32, guid, sid string, flags uint8, size uint64, recv int64, sha string) error {
		q.queued++
		_, err := fmt.Fprintf(qw, "%c\t%d\t%s\t%d\t%d\t%d\t%s\t%s\n", kind, uid, guid, flags, size, recv, sha, sid)
		return err
	}
	err = c.view(func(r *index.ReadTx) error {
		q.seen = r.DirtySeq()
		if fresh {
			rr, err := openRows(l.path)
			if err != nil {
				return err
			}
			defer rr.close()
			for {
				li, ok, err := rr.next()
				if err != nil || !ok {
					return err
				}
				if err := enqueue(queueNew, li.UID, li.GUID, li.StorageID, li.Flags, uint64(li.Size), li.Received, "-"); err != nil {
					return err
				}
			}
		}
		pass := func(fn func(l *index.Listed, in *index.Instance) error) error {
			rr, err := openRows(l.path)
			if err != nil {
				return err
			}
			defer rr.close()
			return r.JoinFolder(g, rr.next, fn)
		}
		if err := pass(func(l *index.Listed, in *index.Instance) error {
			if l == nil {
				return nil
			}
			if in == nil {
				// A UID the index recorded gone holds the same message
				// or none: Dovecot never gives a UID to another message
				// within one UIDVALIDITY.
				old, exists, err := r.Instance(g, l.UID)
				if err != nil || !exists {
					return err
				}
				in = &old
			}
			if l.GUID != in.GUID {
				return &uidReused{uid: l.UID, indexed: in.GUID, listed: l.GUID}
			}
			return nil
		}); err != nil {
			return err
		}
		j, err := r.Journal()
		if err != nil {
			return err
		}
		f, _, err := r.Folder(g)
		if err != nil {
			return err
		}
		var pairs map[index.Pair]bool
		if j != nil && j.FGUID == g && j.UIDValidity == f.UIDValidity {
			// This complete listing resolves the journal: a pair it lacks
			// was removed, a pair it lists returns to the candidate pool.
			q.journal = j.Job
			pairs = map[index.Pair]bool{}
			for _, p := range j.Pairs {
				pairs[p] = true
			}
		}
		err = pass(func(l *index.Listed, in *index.Instance) error {
			switch {
			case l != nil && in != nil:
				if l.Flags != in.Flags {
					if err := ev.write(&manifest.Flags{FGUID: row.GUID, UID: l.UID, Flags: index.FlagString(l.Flags)}); err != nil {
						return err
					}
				}
				ct, ok, err := r.ContentN(in.Content)
				if err != nil {
					return err
				}
				if !ok {
					return fmt.Errorf("instance %s/%d names content %d, which the index lacks", g, in.UID, in.Content)
				}
				if ct.State != index.ContentConfirmed && ct.State != index.ContentPending {
					return enqueue(queueRepair, in.UID, in.GUID, l.StorageID, in.Flags, ct.Size, in.Received, ct.SHA.String())
				}
			case l != nil:
				old, exists, err := r.Instance(g, l.UID)
				if err != nil {
					return err
				}
				if exists {
					// The index recorded this UID gone, and the first pass
					// proved it holds the same message. One gone because a
					// listing left out its mailbox or folder (or the
					// message) is still there: its add brings it back. One
					// Relical removed is still there because the expunge
					// did not take (expunge-ineffective).
					if old.GoneWhy == index.GoneRemoved || old.GoneWhy == index.GoneCleanup {
						q.dirty = true
						if q.reappearedN++; len(q.reappeared) < maxReappeared {
							q.reappeared = append(q.reappeared, fmt.Sprintf("%d %s", l.UID, l.GUID))
						}
						return nil
					}
					ct, ok, err := r.ContentN(old.Content)
					if err != nil {
						return err
					}
					if !ok {
						return fmt.Errorf("instance %s/%d names content %d, which the index lacks", g, old.UID, old.Content)
					}
					return enqueue(queueRevive, l.UID, l.GUID, l.StorageID, l.Flags, uint64(l.Size), l.Received, ct.SHA.String())
				}
				return enqueue(queueNew, l.UID, l.GUID, l.StorageID, l.Flags, uint64(l.Size), l.Received, "-")
			default:
				why := manifest.WhyMailbox
				if pairs[index.Pair{UID: in.UID, GUID: in.GUID}] {
					why = j.Why().String()
				}
				return ev.write(&manifest.Gone{FGUID: row.GUID, UID: in.UID, Why: why})
			}
			return nil
		})
		return err
	})
	if err != nil {
		c.spool.remove(q.name)
		c.spool.remove(q.evName)
		return nil, err
	}
	if err := qw.Flush(); err != nil {
		return nil, err
	}
	return q, ev.flush()
}

// eventSpool keeps a folder's events in a file until the join has
// finished, so that nothing of a folder that fails the join is written.
type eventSpool struct {
	f *os.File
	w *bufio.Writer
}

func newEventSpool(path string) (*eventSpool, error) {
	f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return nil, err
	}
	return &eventSpool{f: f, w: bufio.NewWriterSize(f, 64<<10)}, nil
}

// write keeps one flags or gone line: "<t>\t<uid>\t<value>".
func (s *eventSpool) write(l manifest.Line) error {
	var err error
	switch v := l.(type) {
	case *manifest.Flags:
		_, err = fmt.Fprintf(s.w, "f\t%d\t%s\n", v.UID, v.Flags)
	case *manifest.Gone:
		_, err = fmt.Fprintf(s.w, "g\t%d\t%s\n", v.UID, v.Why)
	default:
		err = fmt.Errorf("event spool: a %T line", l)
	}
	return err
}

func (s *eventSpool) flush() error { return s.w.Flush() }
func (s *eventSpool) close()       { s.f.Close() }

// emitEvents writes the folder's spooled events into the batch.
func (q *queued) emitEvents(c *copier) error {
	defer c.spool.remove(q.evName)
	f, err := os.Open(q.evPath)
	if err != nil {
		return err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	fguid := q.fguid
	for sc.Scan() {
		p := strings.Split(sc.Text(), "\t")
		if len(p) != 3 {
			return fmt.Errorf("event spool line %q", sc.Text())
		}
		uid, err := strconv.ParseUint(p[1], 10, 32)
		if err != nil {
			return err
		}
		var l manifest.Line
		switch p[0] {
		case "f":
			l = &manifest.Flags{FGUID: fguid, UID: uint32(uid), Flags: p[2]}
		case "g":
			l = &manifest.Gone{FGUID: fguid, UID: uint32(uid), Why: p[2]}
		default:
			return fmt.Errorf("event spool line %q", sc.Text())
		}
		if err := c.emit(l); err != nil {
			return err
		}
	}
	return sc.Err()
}

// queueItem is one queued message.
type queueItem struct {
	kind  byte
	uid   uint32
	guid  string
	sid   string // the storage id: the base name of the message's file
	flags uint8
	size  uint64
	recv  int64
	sha   string // the content's SHA-256 for a repair
}

func parseItem(s string) (queueItem, error) {
	p := strings.Split(s, "\t")
	if len(p) != 8 || len(p[0]) != 1 {
		return queueItem{}, fmt.Errorf("queue line %q", s)
	}
	uid, e1 := strconv.ParseUint(p[1], 10, 32)
	fl, e2 := strconv.ParseUint(p[3], 10, 8)
	size, e3 := strconv.ParseUint(p[4], 10, 64)
	recv, e4 := strconv.ParseInt(p[5], 10, 64)
	if err := errors.Join(e1, e2, e3, e4); err != nil {
		return queueItem{}, fmt.Errorf("queue line %q: %w", s, err)
	}
	return queueItem{kind: p[0][0], uid: uint32(uid), guid: p[2], sid: p[7], flags: uint8(fl), size: size, recv: recv, sha: p[6]}, nil
}

// stageChunk is how many queued messages are found and staged per scan of
// a folder's cur/ and new/.
var stageChunk = 50000

// stage finds, hashes and stages the folder's queued messages (5.1 step
// 7), closing batches as they fill. The queue is read in chunks of
// stageChunk messages, and cur/ and new/ are scanned once per chunk for
// that chunk's GUIDs only, so memory stays bounded by the chunk whatever
// the folder's size. Once staging stopped (budget, time limit, a failed
// mailbox) the rest of the queue is only counted as behind, without a
// scan. It reports whether anything was left out (the folder is then
// dirty, so the next run lists it again), and apart from that whether a
// clean-up's budget left mail its plan does not name (unplanned: the
// folder is dirty too).
func (c *copier) stage(ctx context.Context, m *mbox, row dovecot.Folder, q *queued) (left, unplanned bool, err error) {
	var behind int64
	leave := func(it queueItem) {
		left = true
		behind += int64(it.size)
	}
	leaveUnplanned := func(it queueItem) {
		unplanned = true
		behind += int64(it.size)
	}
	defer func() { c.behind += behind }()
	dir, err := c.env.Doveadm.MailboxPath(ctx, m.login, row.Name)
	if ctx.Err() != nil {
		return true, unplanned, ctx.Err()
	}
	if err == nil && dir != m.maildir && !strings.HasPrefix(dir, m.maildir+"/") {
		err = fmt.Errorf("its directory %s is not below the Maildir %s", dir, m.maildir)
	}
	if err != nil {
		c.res.warn("mailbox %s, folder %q: %v; its new messages wait for the next run", m.login, row.Name, err)
		return true, unplanned, nil
	}
	fd, err := openFolderDir(m.maildir, dir)
	if err != nil {
		c.res.warn("mailbox %s, folder %q: %v; its new messages wait for the next run", m.login, row.Name, err)
		return true, unplanned, nil
	}
	defer unix.Close(fd)
	qf, err := os.Open(q.path)
	if err != nil {
		return true, unplanned, err
	}
	defer qf.Close()
	sc := bufio.NewScanner(qf)
	sc.Buffer(make([]byte, 0, 64<<10), 1<<20)
	changedCount := 0
	scanFailed := false
	chunk := make([]queueItem, 0, min(stageChunk, q.queued))
	for {
		if err := ctx.Err(); err != nil {
			return true, unplanned, err
		}
		chunk = chunk[:0]
		for len(chunk) < stageChunk && sc.Scan() {
			it, err := parseItem(sc.Text())
			if err != nil {
				return true, unplanned, err
			}
			chunk = append(chunk, it)
		}
		if err := sc.Err(); err != nil {
			return true, unplanned, err
		}
		if len(chunk) == 0 {
			break
		}
		if scanFailed || c.stagingStopped(m) {
			for _, it := range chunk {
				leave(it)
			}
			continue
		}
		want := make(map[string]bool, len(chunk))
		for _, it := range chunk {
			want[it.sid] = true
		}
		if h := c.env.hooks; h != nil && h.scan != nil {
			h.scan(len(want))
		}
		ff, err := scanFolder(fd, want)
		want = nil
		if err != nil {
			c.res.warn("mailbox %s, folder %q: %v; its new messages wait for the next run", m.login, row.Name, err)
			scanFailed = true
			for _, it := range chunk {
				leave(it)
			}
			continue
		}
		n, err := c.stageItems(ctx, m, row, ff, chunk, leave, leaveUnplanned)
		ff.close()
		changedCount += n.changed
		left = left || n.left
		if err != nil {
			return true, unplanned, err
		}
	}
	if changedCount > 0 {
		c.res.warn("mailbox %s, folder %q: %d messages changed during the run; they are archived by the next run", m.login, row.Name, changedCount)
	}
	return left, unplanned, nil
}

// stagingStopped reports whether no further message is staged this run:
// the mailbox failed, staging stopped, or the time limit or the run's
// budget was reached (which then stops it).
func (c *copier) stagingStopped(m *mbox) bool {
	switch {
	case m.failed != nil || c.stopped != "":
		return true
	case c.pastDeadline():
		c.timeUp = true
		c.setStopped("the time limit of the run was reached")
		return true
	case c.env.BudgetPlan == "" && c.runBytes >= uint64(c.env.Archive.RunBudgetBytes):
		c.setStopped("the run's budget of new bytes was spent")
		return true
	}
	return false
}

// overBudget is the budget of a clean-up's copy (CopyEnv.BudgetPlan):
// once it is spent, only the messages the plan names are staged. g and
// uidv are the folder's GUID and UIDVALIDITY.
func (c *copier) overBudget(r *index.ReadTx, g index.GUID, uidv uint32, it queueItem) bool {
	if c.env.BudgetPlan == "" || c.runBytes < uint64(c.env.Archive.RunBudgetBytes) {
		return false
	}
	if guid, ok := r.PlanItem(c.env.BudgetPlan, g, uidv, it.uid); ok && guid == it.guid {
		return false
	}
	if c.res.Behind == "" {
		c.res.Behind = "the run's budget of new bytes was spent"
	}
	return true
}

// chunkResult is what staging one chunk left out.
type chunkResult struct {
	changed int
	left    bool
}

// stageItems stages one chunk of the queue from the folder's scan ff,
// closing the open batch whenever it is full.
// leaveUnplanned is given what a clean-up's budget leaves (overBudget).
func (c *copier) stageItems(ctx context.Context, m *mbox, row dovecot.Folder, ff *folderFiles, chunk []queueItem, leave, leaveUnplanned func(queueItem)) (chunkResult, error) {
	var res chunkResult
	g, err := index.ParseGUID(row.GUID)
	if err != nil {
		return res, err
	}
	i := 0
	for i < len(chunk) {
		if err := ctx.Err(); err != nil {
			return res, err
		}
		full := false
		err := c.view(func(r *index.ReadTx) error {
			for ; i < len(chunk); i++ {
				it := chunk[i]
				if c.stagingStopped(m) {
					leave(it)
					continue
				}
				if c.overBudget(r, g, row.UIDValidity, it) {
					leaveUnplanned(it)
					continue
				}
				if c.batchFull() {
					full = true
					return nil
				}
				ok, err := c.stageOne(r, m, row, ff, it)
				var ch *errChanged
				switch {
				case errors.As(err, &ch):
					res.changed++
					res.left = true
				case errors.Is(err, ErrCrossDevice):
					m.failed = err
					leave(it)
				case errors.Is(err, ErrStageFull):
					c.setStopped("the mail file system has no room for the archive stage")
					c.res.warn("%v; the rest waits for the next run", err)
					leave(it)
				case err != nil:
					return err
				case !ok:
					res.left = true
				}
			}
			return nil
		})
		if err != nil {
			return res, err
		}
		if full {
			if err := c.closeBatch(ctx); err != nil {
				return res, err
			}
		}
	}
	return res, nil
}

// stageOne hashes one queued message and records it in the open batch:
// its content (linked into the stage) when the archive does not hold it
// confirmed or pending, and its instance. It reports false when the
// message was left out.
func (c *copier) stageOne(r *index.ReadTx, m *mbox, row dovecot.Folder, ff *folderFiles, it queueItem) (bool, error) {
	h, err := openAndHash(ff, it.sid, it.guid, it.size, c.buf, c.env.hooks)
	if err != nil {
		return false, err
	}
	defer unix.Close(h.fd)
	if (it.kind == queueRepair || it.kind == queueRevive) && h.sha != it.sha {
		return false, changed("message %s hashes to %s, its archived content is %s", it.guid, h.sha, it.sha)
	}
	add := &manifest.Add{FGUID: row.GUID, UID: it.uid, GUID: it.guid, SHA: h.sha, Size: it.size, Recv: it.recv, Flags: index.FlagString(it.flags)}
	if it.kind != queueRepair {
		if err := manifest.Validate(add); err != nil {
			c.res.warn("mailbox %s, folder %q: message %s cannot be archived (%v)", m.login, row.Name, it.guid, err)
			return false, nil
		}
	}
	need := !c.batchHas(h.sha)
	if need {
		sha, _ := index.ParseSHA(h.sha)
		ct, ok, err := r.Content(sha)
		if err != nil {
			return false, err
		}
		if ok && ct.Size != it.size {
			return false, changed("message %s hashes to content %s of %d bytes, but is %d bytes", it.guid, h.sha, ct.Size, it.size)
		}
		need = !ok || (ct.State != index.ContentConfirmed && ct.State != index.ContentPending)
	}
	if need {
		linked, err := c.st.link(h.fd, h.sha)
		if err != nil {
			return false, err
		}
		if !linked {
			return false, fmt.Errorf("content %s is in the archive stage already, but no batch line names it", h.sha)
		}
		if err := c.emit(&manifest.Content{SHA: h.sha, Size: it.size}); err != nil {
			return false, err
		}
		c.batch.contents++
		c.batch.bytes += it.size
		c.batch.shas[h.sha] = true
		c.runBytes += it.size
	}
	if it.kind != queueRepair {
		if err := c.emit(add); err != nil {
			return false, err
		}
	}
	return true, nil
}

func (c *copier) batchHas(sha string) bool { return c.batch != nil && c.batch.shas[sha] }
