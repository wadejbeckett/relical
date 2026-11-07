package index

import (
	"bytes"
	"fmt"
	"sort"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// applier applies one manifest to the index. CommitBatch and Replay both
// use it, so an index rebuilt from the manifests holds what the live index
// recorded from the same lines. Strict (CommitBatch) refuses a line that
// contradicts the index; lenient (Replay) skips it and counts it, because a
// rebuild must use what the repository still has.
type applier struct {
	t       *wtx
	snap    Snapshot
	run     Run
	created int64
	strict  bool
	holds   func(SHA) (bool, error)
	// step, when set, is called after every line (Replay commits there in
	// chunks).
	step func() error
	// fresh holds the batch's new contents until finish writes their
	// lookup entries to `cnew` in key order: random keys inserted one by
	// one into one bbolt node would cost quadratic time.
	fresh    map[SHA]uint32
	contents uint32 // the content lines applied
	// pending counts the contents now recorded in this snapshot that its
	// read-back must classify: pending ones and lost ones (which read back
	// absent), as the live index counts every content of a batch.
	pending uint32
	skipped int
	lost    int
}

func (a *applier) fail(err error) error {
	if a.strict {
		return err
	}
	a.skipped++
	return nil
}

// beginSnapshot starts applying the manifest of snapshot id.
func (t *wtx) beginSnapshot(id SnapID, at int64, dataAdded uint64, h *manifest.Header, strict bool) (*applier, error) {
	if err := manifest.Validate(h); err != nil {
		return nil, err
	}
	m, err := t.meta()
	if err != nil {
		return nil, err
	}
	if h.AID != m.AID {
		return nil, conflict("the manifest of snapshot %s is of archive %s, the index of %s", id, h.AID, m.AID)
	}
	if v := t.b(bSnapID).Get(id[:]); v != nil {
		return nil, conflict("snapshot %s is already recorded", id)
	}
	kind, err := kindOf(h.Kind)
	if err != nil {
		return nil, err
	}
	created, err := time.Parse(time.RFC3339, h.Created)
	if err != nil {
		return nil, err
	}
	run, ok, err := t.Run(h.Rseq)
	if err != nil {
		return nil, err
	}
	switch {
	case ok && run.RID != h.RID:
		return nil, conflict("run %d is %s, snapshot %s says %s", h.Rseq, run.RID, id, h.RID)
	case !ok && strict:
		return nil, notFound("run %d was not started", h.Rseq)
	case !ok:
		run = Run{Rseq: h.Rseq, RID: h.RID, Start: created.Unix(), End: created.Unix(), Result: RunOK}
	}
	a := &applier{
		t: t,
		snap: Snapshot{
			N: nextKey(t.b(bSnap)), ID: id, Time: at, RID: h.RID, Batch: uint16(h.Batch),
			Rseq: h.Rseq, Kind: kind, DataAddedPacked: dataAdded, State: SnapOK,
		},
		run:     run,
		created: created.Unix(),
		strict:  strict,
		fresh:   map[SHA]uint32{},
	}
	if !strict && a.created > a.run.End {
		a.run.End = a.created
	}
	return a, nil
}

// lookup finds a content by SHA-256 among the index's and the batch's.
func (a *applier) lookup(sha SHA) (Content, bool, error) {
	if n, ok := a.fresh[sha]; ok {
		return a.t.ContentN(n)
	}
	return a.t.Content(sha)
}

// finish writes the new contents' lookup entries, the snapshot, its id, its
// run and meta.
func (a *applier) finish() error {
	t := a.t
	fresh := make([]SHA, 0, len(a.fresh))
	for sha := range a.fresh {
		fresh = append(fresh, sha)
	}
	sort.Slice(fresh, func(i, j int) bool { return bytes.Compare(fresh[i][:], fresh[j][:]) < 0 })
	for _, sha := range fresh {
		if err := t.put(bCnew, sha[:], u32key(a.fresh[sha])); err != nil {
			return err
		}
	}
	a.snap.Contents = a.contents
	if err := t.putSnap(&a.snap); err != nil {
		return err
	}
	if err := t.put(bSnapID, a.snap.ID[:], u32key(a.snap.N)); err != nil {
		return err
	}
	a.run.Snapshots = append(a.run.Snapshots, a.snap.N)
	if err := t.putRun(&a.run); err != nil {
		return err
	}
	return t.setMeta(func(m *Meta) {
		if int64(a.snap.Rseq) > m.LastRseq {
			m.LastRseq = int64(a.snap.Rseq)
		}
		if a.snap.Kind == KindCheckpoint && int64(a.snap.Rseq) > m.LastCheckpointRseq {
			m.LastCheckpointRseq = int64(a.snap.Rseq)
		}
	})
}

func (a *applier) line(l manifest.Line) error {
	if err := a.apply(l); err != nil {
		return err
	}
	if a.step != nil {
		return a.step()
	}
	return nil
}

func (a *applier) apply(l manifest.Line) error {
	if err := manifest.Validate(l); err != nil {
		return err
	}
	switch v := l.(type) {
	case *manifest.Header:
		return conflict("a second header")
	case *manifest.Mailbox:
		return a.mailbox(v)
	case *manifest.MailboxGone:
		return a.mailboxGone(v)
	case *manifest.Folder:
		return a.folder(v)
	case *manifest.Rename:
		return a.rename(v)
	case *manifest.FolderGone:
		return a.folderGone(v)
	case *manifest.Content:
		return a.content(v)
	case *manifest.Add:
		return a.add(v)
	case *manifest.Flags:
		return a.flags(v)
	case *manifest.Gone:
		return a.gone(v)
	case *manifest.Exempt:
		return a.exempt(v)
	case *manifest.Removal:
		return a.removal(v)
	}
	return fmt.Errorf("archive index: %w: a %T line in a batch", manifest.ErrInvalid, l)
}

func mustGUID(s string) GUID { g, _ := ParseGUID(s); return g }
func mustSHA(s string) SHA   { h, _ := ParseSHA(s); return h }

func (a *applier) mailbox(l *manifest.Mailbox) error {
	t := a.t
	m, ok, err := t.Mailbox(l.Mbx)
	if err != nil {
		return err
	}
	if !ok {
		m = Mailbox{Mbx: l.Mbx, Locals: []string{l.Local}, FirstSeen: a.created}
	} else if m.Locals[len(m.Locals)-1] != l.Local {
		kept := m.Locals[:0:0]
		for _, s := range m.Locals {
			if s != l.Local {
				kept = append(kept, s)
			}
		}
		m.Locals = append(kept, l.Local)
	}
	m.InboxGUID = mustGUID(l.InboxGUID)
	m.LastSeen, m.Live = a.created, true
	return t.putMbx(&m)
}

func (a *applier) mailboxGone(l *manifest.MailboxGone) error {
	t := a.t
	m, ok, err := t.Mailbox(l.Mbx)
	if err != nil {
		return err
	}
	if !ok {
		return a.fail(notFound("mailbox %d", l.Mbx))
	}
	m.Live = false
	if err := t.putMbx(&m); err != nil {
		return err
	}
	c := t.b(bFolder).Cursor()
	for k, v := c.First(); k != nil; k, v = c.Next() {
		f, err := decodeFolder(k, v)
		if err != nil {
			return err
		}
		if f.Mbx != l.Mbx || !f.Alive {
			continue
		}
		kk := append([]byte(nil), k...)
		if err := a.goneAll(f.FGUID, f.UIDValidity, GoneMailbox); err != nil {
			return err
		}
		f.Alive = false
		if err := t.putFolder(&f); err != nil {
			return err
		}
		c.Seek(kk)
	}
	return nil
}

// goneAll marks every live instance of one folder generation gone.
func (a *applier) goneAll(g GUID, uidv uint32, why GoneWhy) error {
	t := a.t
	p := folderPrefix(g, uidv)
	c := t.b(bInst).Cursor()
	for k, v := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, v = c.Next() {
		in, err := decodeInstance(k, v)
		if err != nil {
			return err
		}
		if !in.Live() {
			continue
		}
		kk := append([]byte(nil), k...)
		in.GoneRseq, in.GoneWhy = a.snap.Rseq, why
		if err := t.putInst(&in); err != nil {
			return err
		}
		a.run.Gones++
		c.Seek(kk)
	}
	return nil
}

func appendName(names []string, name string) []string {
	if len(names) > 0 && names[len(names)-1] == name {
		return names
	}
	return append(names, name)
}

func (a *applier) folder(l *manifest.Folder) error {
	t := a.t
	g := mustGUID(l.FGUID)
	f, ok, err := t.Folder(g)
	if err != nil {
		return err
	}
	if !ok {
		if _, mok, err := t.Mailbox(l.Mbx); err != nil {
			return err
		} else if !mok {
			return a.fail(notFound("mailbox %d of folder %s", l.Mbx, g))
		}
		f = Folder{FGUID: g, Mbx: l.Mbx, Names: []string{l.Name}, UIDValidity: l.UIDValidity, Alive: true}
		return t.putFolder(&f)
	}
	if f.Mbx != l.Mbx {
		return a.fail(conflict("folder %s belongs to mailbox %d, not %d", g, f.Mbx, l.Mbx))
	}
	if f.UIDValidity != l.UIDValidity {
		if err := a.goneAll(g, f.UIDValidity, GoneFolder); err != nil {
			return err
		}
		f.UIDValidity = l.UIDValidity
	}
	f.Names = appendName(f.Names, l.Name)
	f.Alive = true
	return t.putFolder(&f)
}

func (a *applier) knownFolder(s string) (Folder, bool, error) {
	f, ok, err := a.t.Folder(mustGUID(s))
	if err != nil {
		return Folder{}, false, err
	}
	if !ok {
		return Folder{}, false, a.fail(notFound("folder %s", s))
	}
	return f, true, nil
}

func (a *applier) rename(l *manifest.Rename) error {
	f, ok, err := a.knownFolder(l.FGUID)
	if !ok {
		return err
	}
	f.Names = appendName(f.Names, l.Name)
	return a.t.putFolder(&f)
}

func (a *applier) folderGone(l *manifest.FolderGone) error {
	f, ok, err := a.knownFolder(l.FGUID)
	if !ok {
		return err
	}
	if err := a.goneAll(f.FGUID, f.UIDValidity, GoneFolder); err != nil {
		return err
	}
	f.Alive = false
	return a.t.putFolder(&f)
}

func (a *applier) content(l *manifest.Content) error {
	t := a.t
	sha := mustSHA(l.SHA)
	c, ok, err := a.lookup(sha)
	if err != nil {
		return err
	}
	if ok && c.Snap == a.snap.N {
		return a.fail(conflict("content %s is named twice", sha))
	}
	a.contents++
	state := ContentPending
	if a.holds != nil {
		held, err := a.holds(sha)
		if err != nil {
			return err
		}
		if !held {
			if ok {
				return nil
			}
			a.lost++
			state = ContentLost
		}
	}
	if !ok {
		c = Content{N: nextKey(t.b(bCnum)), SHA: sha, Size: l.Size, Snap: a.snap.N, State: state}
		a.fresh[sha] = c.N
		a.pending++
		return t.putContent(&c)
	}
	if c.State == ContentConfirmed {
		return a.fail(conflict("content %s is archived and confirmed already", sha))
	}
	if c.Size != l.Size {
		return a.fail(conflict("content %s has size %d, the manifest says %d", sha, c.Size, l.Size))
	}
	if err := a.leave(c.Snap); err != nil {
		return err
	}
	c.Snap, c.State, c.BadWhy, c.ConfirmedAt = a.snap.N, ContentPending, 0, 0
	a.pending++
	return t.putContent(&c)
}

// leave takes a content staged again out of the pend count of the snapshot
// that held it, so that snapshot's read-back covers what it still holds.
func (a *applier) leave(n uint32) error {
	s, ok, err := a.t.SnapshotN(n)
	if err != nil || !ok {
		return err
	}
	p, ok, err := a.t.Pending(s.ID)
	if err != nil || !ok {
		return err
	}
	if p.Contents > 0 {
		p.Contents--
	}
	return a.t.put(bPend, s.ID[:], p.encode())
}

func (a *applier) add(l *manifest.Add) error {
	t := a.t
	f, ok, err := a.knownFolder(l.FGUID)
	if !ok {
		return err
	}
	if !f.Alive {
		return a.fail(conflict("folder %s is gone", f.FGUID))
	}
	old, exists, err := t.instance(f.FGUID, f.UIDValidity, l.UID)
	if err != nil {
		return err
	}
	c, cok, err := a.lookup(mustSHA(l.SHA))
	if err != nil {
		return err
	}
	if !cok {
		return a.fail(notFound("content %s of UID %d", l.SHA, l.UID))
	}
	if c.Size != l.Size {
		return a.fail(conflict("UID %d has size %d, its content %d", l.UID, l.Size, c.Size))
	}
	in := Instance{
		FGUID: f.FGUID, UIDValidity: f.UIDValidity, UID: l.UID, GUID: l.GUID, Content: c.N,
		Size: uint32(l.Size), Received: l.Recv, Flags: FlagBits(l.Flags), AddedRseq: a.snap.Rseq,
	}
	if exists {
		// An add for a UID recorded gone with its mailbox or folder (or as
		// gone from the mailbox), for the same message and content, brings
		// the instance back: a listing left it out, and Dovecot never
		// gives its UID to another message. It keeps the run that first
		// added it. Anything else under a recorded UID is refused.
		if old.Live() || old.GUID != l.GUID || old.Content != c.N || (old.GoneWhy != GoneMailbox && old.GoneWhy != GoneFolder) {
			return a.fail(conflict("UID %d of folder %s is recorded already", l.UID, f.FGUID))
		}
		in.AddedRseq = old.AddedRseq
	}
	if err := t.putInst(&in); err != nil {
		return err
	}
	if err := t.put(bCref, crefKey(c.N, in.FGUID, in.UIDValidity, in.UID), []byte{}); err != nil {
		return err
	}
	a.run.Adds++
	return nil
}

func (a *applier) liveInstance(fguid string, uid uint32) (Instance, bool, error) {
	f, ok, err := a.knownFolder(fguid)
	if !ok {
		return Instance{}, false, err
	}
	in, ok, err := a.t.instance(f.FGUID, f.UIDValidity, uid)
	if err != nil {
		return Instance{}, false, err
	}
	if !ok || !in.Live() {
		return Instance{}, false, a.fail(notFound("live UID %d of folder %s", uid, fguid))
	}
	return in, true, nil
}

func (a *applier) flags(l *manifest.Flags) error {
	in, ok, err := a.liveInstance(l.FGUID, l.UID)
	if !ok {
		return err
	}
	in.Flags = FlagBits(l.Flags)
	return a.t.putInst(&in)
}

func (a *applier) gone(l *manifest.Gone) error {
	in, ok, err := a.liveInstance(l.FGUID, l.UID)
	if !ok {
		return err
	}
	why, err := goneOf(l.Why)
	if err != nil {
		return err
	}
	in.GoneRseq, in.GoneWhy = a.snap.Rseq, why
	a.run.Gones++
	return a.t.putInst(&in)
}

func (a *applier) exempt(l *manifest.Exempt) error {
	f, ok, err := a.knownFolder(l.FGUID)
	if !ok {
		return err
	}
	if f.Exempt == l.Restore {
		return nil
	}
	f.Exempt = l.Restore
	return a.t.putFolder(&f)
}

// removal applies a `removal` line, finding the instance under the line's
// own UIDVALIDITY. In the live index RecordRemoval marked the instance gone
// already, so the line changes nothing there; replayed onto a rebuilt index
// it marks the instance gone, and as removed even when an earlier line
// (a `folder` line of a new UIDVALIDITY, a `mailbox-gone`) made it gone
// with why `folder` or `mailbox`, as RecordRemoval does.
func (a *applier) removal(l *manifest.Removal) error {
	t := a.t
	f, ok, err := a.knownFolder(l.FGUID)
	if !ok {
		return err
	}
	in, ok, err := t.instance(f.FGUID, l.UIDValidity, l.UID)
	if err != nil {
		return err
	}
	if !ok || in.GUID != l.GUID {
		return a.fail(notFound("removed UID %d/%d of folder %s with GUID %s", l.UIDValidity, l.UID, f.FGUID, l.GUID))
	}
	c, cok, err := t.ContentN(in.Content)
	if err != nil {
		return err
	}
	if !cok || c.SHA.String() != l.SHA {
		return a.fail(conflict("removed UID %d of folder %s has another content", l.UID, f.FGUID))
	}
	why := GoneRemoved
	if l.Reason == manifest.ReasonCleanup {
		why = GoneCleanup
	}
	switch {
	case in.Live():
		a.run.Gones++
	case in.GoneWhy == why:
		return nil
	case in.GoneWhy == GoneFolder || in.GoneWhy == GoneMailbox:
		// Counted gone already by the line that made it gone.
	default:
		return a.fail(conflict("removed UID %d/%d of folder %s went as %s", l.UIDValidity, l.UID, f.FGUID, in.GoneWhy))
	}
	in.GoneRseq, in.GoneWhy = a.snap.Rseq, why
	return t.putInst(&in)
}
