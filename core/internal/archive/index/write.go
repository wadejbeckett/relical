package index

import (
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"os"
	"time"

	bolt "go.etcd.io/bbolt"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// store is where a transaction's writes go.
type store interface {
	put(bucket, k, v []byte) error
	del(bucket, k []byte) error
}

type plainStore struct{ tx *bolt.Tx }

func (s plainStore) put(b, k, v []byte) error { return s.tx.Bucket(b).Put(k, v) }
func (s plainStore) del(b, k []byte) error    { return s.tx.Bucket(b).Delete(k) }

// Writer writes one archive's index. It holds no open file between
// transactions: each method opens the file (waiting at most WriterTimeout),
// commits one transaction and closes it. Only a process holding the
// archive's run.lock may use one.
type Writer struct {
	path    string
	timeout time.Duration
	rand    io.Reader
	// hook, when set, is called after every write inside a transaction and
	// before its commit; a panic there aborts the transaction as a crash
	// would.
	hook func(point string)
}

// NewWriter returns a writer for the index at path. It opens nothing: every
// transaction opens the file, which must exist (ErrMissing otherwise).
func NewWriter(path string) *Writer {
	return &Writer{path: path, timeout: WriterTimeout, rand: rand.Reader}
}

// Path is the index file.
func (w *Writer) Path() string { return w.path }

// wtx is a write transaction.
type wtx struct {
	ReadTx
	hook func(string)
}

// appendBuckets have keys that mostly grow, so their pages are split full
// instead of half full.
var appendBuckets = [][]byte{bSnap, bCnum, bCref, bInst, bRuns, bPlanItem}

func newWtx(tx *bolt.Tx, hook func(string)) *wtx {
	for _, b := range appendBuckets {
		tx.Bucket(b).FillPercent = 0.9
	}
	return &wtx{ReadTx: ReadTx{tx: tx}, hook: hook}
}

// drainChunk is how many new contents one transaction moves from `cnew`
// into `content`: it bounds the pages of `content` one transaction touches.
const drainChunk = 4096

// drainNew moves up to drainChunk entries, in key order, from `cnew` into
// `content` and reports whether more are left.
func (t *wtx) drainNew() (bool, error) {
	c := t.b(bCnew).Cursor()
	var keys, vals [][]byte
	for k, v := c.First(); k != nil && len(keys) < drainChunk; k, v = c.Next() {
		keys = append(keys, append([]byte(nil), k...))
		vals = append(vals, append([]byte(nil), v...))
	}
	for i, k := range keys {
		if t.b(bContent).Get(k) != nil {
			return false, fmt.Errorf("%w (content %x is in content and cnew)", errCorrupt, k)
		}
		if err := t.put(bContent, k, vals[i]); err != nil {
			return false, err
		}
		if err := t.del(bCnew, k); err != nil {
			return false, err
		}
	}
	return len(keys) == drainChunk, nil
}

// drain empties `cnew` in bounded transactions, all within one open of
// the file.
func (w *Writer) drain() error {
	db, err := openDB(w.path, false, w.timeout)
	if err != nil {
		return err
	}
	defer db.Close()
	for {
		more := false
		if err := db.Update(func(tx *bolt.Tx) error {
			if err := checkSchema(tx); err != nil {
				return err
			}
			t := newWtx(tx, w.hook)
			var err error
			if more, err = t.drainNew(); err != nil {
				return err
			}
			t.point("commit")
			return nil
		}); err != nil {
			return err
		}
		if !more {
			return nil
		}
	}
}

func (t *wtx) point(name string) {
	if t.hook != nil {
		t.hook(name)
	}
}

func (t *wtx) put(b, k, v []byte) error {
	if err := t.tx.Bucket(b).Put(k, v); err != nil {
		return err
	}
	t.point("put " + string(b))
	return nil
}

func (t *wtx) del(b, k []byte) error {
	if err := t.tx.Bucket(b).Delete(k); err != nil {
		return err
	}
	t.point("delete " + string(b))
	return nil
}

func (w *Writer) update(fn func(t *wtx) error) error {
	db, err := openDB(w.path, false, w.timeout)
	if err != nil {
		return err
	}
	defer db.Close()
	return db.Update(func(tx *bolt.Tx) error {
		if err := checkSchema(tx); err != nil {
			return err
		}
		t := newWtx(tx, w.hook)
		if err := fn(t); err != nil {
			return err
		}
		t.point("commit")
		return nil
	})
}

// View reads the index inside one read-only transaction, waiting as long as
// a writer waits. It is for the writing process (under run.lock); other
// readers use Read.
func (w *Writer) View(fn func(*ReadTx) error) error {
	return readWith(w.path, w.timeout, fn)
}

func (w *Writer) randomID(prefix string, n int) (string, error) {
	b := make([]byte, n)
	if _, err := io.ReadFull(w.rand, b); err != nil {
		return "", err
	}
	return prefix + hex.EncodeToString(b), nil
}

func (t *wtx) meta() (Meta, error) { return getMeta(t.b(bMeta)) }

func (t *wtx) setMeta(fn func(*Meta)) error {
	old, err := t.meta()
	if err != nil {
		return err
	}
	m := old
	fn(&m)
	return putMeta(t, old, m)
}

func (t *wtx) putSnap(s *Snapshot) error { return t.put(bSnap, u32key(s.N), s.encode()) }
func (t *wtx) putContent(c *Content) error {
	return t.put(bCnum, u32key(c.N), c.encode())
}
func (t *wtx) putFolder(f *Folder) error { return t.put(bFolder, f.FGUID[:], f.encode()) }
func (t *wtx) putMbx(m *Mailbox) error   { return t.put(bMbx, u32key(m.Mbx), m.encode()) }
func (t *wtx) putRun(r *Run) error       { return t.put(bRuns, u32key(r.Rseq), r.encode()) }
func (t *wtx) putInst(in *Instance) error {
	return t.put(bInst, instKey(in.FGUID, in.UIDValidity, in.UID), in.encode())
}

func nextKey(b *bolt.Bucket) uint32 {
	k, _ := b.Cursor().Last()
	if k == nil {
		return 1
	}
	return binary.BigEndian.Uint32(k) + 1
}

func (t *wtx) mustRun(rseq uint32) (Run, error) {
	r, ok, err := t.Run(rseq)
	if err != nil {
		return Run{}, err
	}
	if !ok {
		return Run{}, notFound("run %d was not started", rseq)
	}
	return r, nil
}

// StartRun commits the run's `runs` row with result running and returns
// its sequence number. It comes before the run's first restic backup, so a
// snapshot left by a crash carries a run id this index started (5.1 step
// 3a).
func (w *Writer) StartRun(rid string, start int64) (uint32, error) {
	if !manifest.ValidRID(rid) {
		return 0, fmt.Errorf("archive index: run id %q", rid)
	}
	var rseq uint32
	err := w.update(func(t *wtx) error {
		if _, ok, err := t.RunByRID(rid); err != nil {
			return err
		} else if ok {
			return conflict("run %s was already started", rid)
		}
		m, err := t.meta()
		if err != nil {
			return err
		}
		rseq = uint32(m.LastRseq) + 1
		if k := nextKey(t.b(bRuns)); k > rseq {
			rseq = k
		}
		if err := t.putRun(&Run{Rseq: rseq, RID: rid, Start: start, Result: RunRunning}); err != nil {
			return err
		}
		return t.setMeta(func(m *Meta) {
			m.LastRseq = int64(rseq)
			m.LastRunStart = start
		})
	})
	return rseq, err
}

// EndRun records how a run ended. A full listing records its time as the
// last full listing.
func (w *Writer) EndRun(rseq uint32, end int64, result RunResult, fullListing bool) error {
	if result == RunRunning || result > RunInterrupted {
		return fmt.Errorf("archive index: end result %d", result)
	}
	return w.update(func(t *wtx) error {
		r, err := t.mustRun(rseq)
		if err != nil {
			return err
		}
		r.End, r.Result, r.FullListing = end, result, fullListing
		if err := t.putRun(&r); err != nil {
			return err
		}
		return t.setMeta(func(m *Meta) {
			m.LastRunEnd = end
			m.LastRunOK = result == RunOK
			if fullListing {
				m.LastFullListing = end
			}
		})
	})
}

// FolderState is what a listing learnt about a folder that the manifest
// does not carry.
type FolderState struct {
	FGUID         GUID
	UIDNext       uint32
	Messages      uint32
	HighestModseq uint64
	ListedAt      int64
	Dirty         bool
	// Seen is ReadTx.DirtySeq read in the transaction that joined the
	// listing with the index. A folder marked dirty after it (a
	// confirmation of an earlier batch of this run found a content bad)
	// stays dirty whatever the listing says, so the content is staged
	// again by the next run.
	Seen uint64
}

func (t *wtx) applyFolderStates(states []FolderState) error {
	for _, s := range states {
		f, ok, err := t.Folder(s.FGUID)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("folder %s", s.FGUID)
		}
		marked := f.Dirty && f.DirtySeq > s.Seen
		f.UIDNext, f.Messages, f.HighestModseq, f.ListedAt, f.Dirty = s.UIDNext, s.Messages, s.HighestModseq, s.ListedAt, s.Dirty || marked
		if err := t.putFolder(&f); err != nil {
			return err
		}
	}
	return nil
}

// UpdateFolders records listing state for folders the index knows.
func (w *Writer) UpdateFolders(states []FolderState) error {
	return w.update(func(t *wtx) error { return t.applyFolderStates(states) })
}

// Batch is one snapshot restic has written: its manifest and what restic
// reported. The manifest is either the file written to the stage (Manifest,
// streamed, so a batch of any size costs one line of memory; its trailer
// must validate) or the header and lines it was written from.
type Batch struct {
	Snapshot        SnapID
	Time            int64
	DataAddedPacked uint64
	Manifest        string
	Header          manifest.Header
	Lines           []manifest.Line
	// Pending is the batch journal; nil for a snapshot that needs no
	// confirmation. Its Snap and Contents are filled in here.
	Pending *Pending
	// Folders is listing state recorded in the same transaction.
	Folders []FolderState
	// ClearJournal, when set, is the job of the removal journal a listing
	// of this batch resolved (5.3, crash and restart): the journal is
	// cleared in the same transaction as the batch's gone lines.
	ClearJournal string
}

// CommitBatch records a snapshot and everything its manifest says in one
// transaction (5.1 step 10): snap, snapid, pend, new contents as pending,
// cref, inst, folder and mailbox rows, and the snapshot in its run's row.
// It returns the snapshot's number. The new contents' lookup entries are
// then moved from `cnew` into `content` in bounded transactions (see the
// package comment); a move a crash interrupted is finished first. Once the
// batch's transaction has committed, CommitBatch returns its number and no
// error: a failure of that move afterwards leaves every content readable
// (lookups read `cnew` beside `content`), and the next CommitBatch finishes
// it.
func (w *Writer) CommitBatch(b Batch) (uint32, error) {
	if (b.Manifest != "") == (b.Header.Format != "" || b.Lines != nil) {
		return 0, fmt.Errorf("archive index: a batch has either a manifest file or a header and lines")
	}
	if err := w.drain(); err != nil {
		return 0, err
	}
	var n uint32
	err := w.update(func(t *wtx) error {
		var a *applier
		begin := func(h *manifest.Header) error {
			var err error
			a, err = t.beginSnapshot(b.Snapshot, b.Time, b.DataAddedPacked, h, true)
			return err
		}
		var sum manifest.Sum
		if b.Manifest != "" {
			f, err := os.Open(b.Manifest)
			if err != nil {
				return err
			}
			defer f.Close()
			hs := sha256.New()
			cr := &countingReader{r: io.TeeReader(f, hs)}
			if _, _, err := manifest.Read(cr, func(l manifest.Line) error {
				if h, ok := l.(*manifest.Header); ok {
					return begin(h)
				}
				return a.line(l)
			}); err != nil {
				return fmt.Errorf("manifest %s: %w", b.Manifest, err)
			}
			copy(sum.SHA256[:], hs.Sum(nil))
			sum.Size = cr.n
		} else {
			if err := begin(&b.Header); err != nil {
				return err
			}
			for _, l := range b.Lines {
				if err := a.line(l); err != nil {
					return err
				}
			}
		}
		if err := a.finish(); err != nil {
			return err
		}
		if b.Pending != nil {
			p := *b.Pending
			p.Snap, p.Contents = b.Snapshot, a.contents
			if b.Manifest != "" {
				if p.ManifestSize == 0 {
					p.ManifestSHA, p.ManifestSize = sum.SHA256, sum.Size
				} else if p.ManifestSHA != sum.SHA256 || p.ManifestSize != sum.Size {
					return conflict("manifest %s is not the one written", b.Manifest)
				}
			}
			if err := t.put(bPend, p.Snap[:], p.encode()); err != nil {
				return err
			}
		}
		n = a.snap.N
		if b.ClearJournal != "" {
			if err := t.clearJournal(b.ClearJournal); err != nil {
				return err
			}
		}
		return t.applyFolderStates(b.Folders)
	})
	if err != nil {
		return 0, err
	}
	// The batch is recorded: what is left of the move waits for the next
	// CommitBatch, whose first step it is.
	_ = w.drain()
	return n, nil
}

type countingReader struct {
	r io.Reader
	n int64
}

func (c *countingReader) Read(p []byte) (int, error) {
	n, err := c.r.Read(p)
	c.n += int64(n)
	return n, err
}

// BadContent is one content the read-back found bad.
type BadContent struct {
	SHA SHA
	Why BadWhy
}

// Confirmation is the result of reading one snapshot back (5.2 step 3).
type Confirmation struct {
	Snapshot SnapID
	At       int64
	Good     []SHA
	Bad      []BadContent
	// Alarm, when set, is raised in the same transaction.
	Alarm *Alarm
}

// Confirm records a read-back of a pending snapshot: good contents
// confirmed, bad ones bad with every folder holding a live instance of them
// dirty, the snapshot confirmed, its pend row deleted. Good and Bad
// together name every content the index records in the snapshot, each
// once (the pend row's count), a lost one included (it reads back absent,
// so it is named bad): a read-back that left one unclassified is refused,
// so no content stays pending without a pend row to confirm it. The rule
// is the same on a live and on a rebuilt index.
// It returns the alarm id, if one was raised.
func (w *Writer) Confirm(c Confirmation) (string, error) {
	var id string
	err := w.update(func(t *wtx) error {
		s, ok, err := t.Snapshot(c.Snapshot)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("snapshot %s", c.Snapshot)
		}
		p, ok, err := t.Pending(c.Snapshot)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("snapshot %s is not pending", c.Snapshot)
		}
		named := map[SHA]bool{}
		held := func(sha SHA) (Content, error) {
			if named[sha] {
				return Content{}, conflict("content %s is named twice", sha)
			}
			named[sha] = true
			ct, err := t.contentOf(sha)
			if err != nil {
				return Content{}, err
			}
			if ct.Snap != s.N {
				return Content{}, conflict("content %s is held by another snapshot", sha)
			}
			return ct, nil
		}
		for _, sha := range c.Good {
			ct, err := held(sha)
			if err != nil {
				return err
			}
			ct.State, ct.ConfirmedAt = ContentConfirmed, c.At
			if err := t.putContent(&ct); err != nil {
				return err
			}
		}
		for _, bad := range c.Bad {
			if _, err := held(bad.SHA); err != nil {
				return err
			}
			if err := t.markBad(bad.SHA, bad.Why); err != nil {
				return err
			}
		}
		if len(named) != int(p.Contents) {
			return conflict("the read-back of snapshot %s names %d contents, the snapshot holds %d", c.Snapshot, len(named), p.Contents)
		}
		s.ConfirmedAt, s.DumpFailures = c.At, 0
		if err := t.putSnap(&s); err != nil {
			return err
		}
		if err := t.del(bPend, c.Snapshot[:]); err != nil {
			return err
		}
		if c.Alarm != nil {
			id, err = t.alarm(w, *c.Alarm)
		}
		return err
	})
	return id, err
}

// DumpFailed counts a failed read-back of a snapshot and returns the count.
// When the count reaches alarmAt and alarm is set, the alarm is raised in
// the same transaction and its id returned.
func (w *Writer) DumpFailed(id SnapID, alarmAt uint8, alarm *Alarm) (uint8, string, error) {
	var count uint8
	var aid string
	err := w.update(func(t *wtx) error {
		s, ok, err := t.Snapshot(id)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("snapshot %s", id)
		}
		if s.DumpFailures < 255 {
			s.DumpFailures++
		}
		count = s.DumpFailures
		if err := t.putSnap(&s); err != nil {
			return err
		}
		if alarm != nil && count == alarmAt {
			aid, err = t.alarm(w, *alarm)
		}
		return err
	})
	return count, aid, err
}

// ReadBackOK resets the failed read-backs of snapshot id after a removal
// read-back (5.3 R5) that brought back every file asked for, matching:
// DumpFailed counts failures in a row.
func (w *Writer) ReadBackOK(id SnapID) error {
	return w.update(func(t *wtx) error {
		s, ok, err := t.Snapshot(id)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("snapshot %s", id)
		}
		if s.DumpFailures == 0 {
			return nil
		}
		s.DumpFailures = 0
		return t.putSnap(&s)
	})
}

func (t *wtx) contentOf(sha SHA) (Content, error) {
	c, ok, err := t.Content(sha)
	if err != nil {
		return Content{}, err
	}
	if !ok {
		return Content{}, notFound("content %s", sha)
	}
	return c, nil
}

// dirtyHolders marks dirty every folder holding a live instance of the
// content, so the next run re-stages it, and stamps each with a new
// sequence of the folder bucket, so a listing that began earlier cannot
// clear the mark (FolderState.Seen).
func (t *wtx) dirtyHolders(cnum uint32) error {
	seq, err := t.b(bFolder).NextSequence()
	if err != nil {
		return err
	}
	p := u32key(cnum)
	c := t.b(bCref).Cursor()
	for k, _ := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, _ = c.Next() {
		ik := k[4:]
		v := t.b(bInst).Get(ik)
		if v == nil {
			return fmt.Errorf("%w (cref names a missing instance)", errCorrupt)
		}
		in, err := decodeInstance(ik, v)
		if err != nil {
			return err
		}
		if !in.Live() {
			continue
		}
		f, ok, err := t.Folder(in.FGUID)
		if err != nil {
			return err
		}
		if ok && (!f.Dirty || f.DirtySeq != seq) {
			f.Dirty, f.DirtySeq = true, seq
			if err := t.putFolder(&f); err != nil {
				return err
			}
		}
	}
	return nil
}

func (t *wtx) markBad(sha SHA, why BadWhy) error {
	ct, err := t.contentOf(sha)
	if err != nil {
		return err
	}
	ct.State, ct.BadWhy, ct.ConfirmedAt = ContentBad, why, 0
	if err := t.putContent(&ct); err != nil {
		return err
	}
	return t.dirtyHolders(ct.N)
}

// MarkBad marks contents bad (a read-back at removal time that did not
// match) and the folders holding their live instances dirty, raising alarm
// in the same transaction when set.
func (w *Writer) MarkBad(shas []SHA, why BadWhy, alarm *Alarm) (string, error) {
	var id string
	err := w.update(func(t *wtx) error {
		for _, sha := range shas {
			if err := t.markBad(sha, why); err != nil {
				return err
			}
		}
		var err error
		if alarm != nil {
			id, err = t.alarm(w, *alarm)
		}
		return err
	})
	return id, err
}

// MarkLost marks snapshots lost (absent from a clean listing) with every
// content they hold, and single contents lost (a snapshot that exists but
// lacks the file), and dirties the folders holding their live instances; an
// alarm, when set, is raised in the same transaction.
func (w *Writer) MarkLost(snaps []SnapID, contents []SHA, alarm *Alarm) (string, error) {
	var id string
	err := w.update(func(t *wtx) error {
		lost := map[uint32]bool{}
		for _, sid := range snaps {
			s, ok, err := t.Snapshot(sid)
			if err != nil {
				return err
			}
			if !ok {
				return notFound("snapshot %s", sid)
			}
			s.State = SnapLost
			if err := t.putSnap(&s); err != nil {
				return err
			}
			lost[s.N] = true
		}
		if len(lost) > 0 {
			c := t.b(bCnum).Cursor()
			for k, v := c.First(); k != nil; k, v = c.Next() {
				ct, err := decodeContent(binary.BigEndian.Uint32(k), v)
				if err != nil {
					return err
				}
				if lost[ct.Snap] && ct.State != ContentLost {
					// A write moves the cursor's nodes: seek back to the key.
					kk := append([]byte(nil), k...)
					if err := t.loseContent(&ct); err != nil {
						return err
					}
					c.Seek(kk)
				}
			}
		}
		for _, sha := range contents {
			ct, err := t.contentOf(sha)
			if err != nil {
				return err
			}
			if err := t.loseContent(&ct); err != nil {
				return err
			}
		}
		var err error
		if alarm != nil {
			id, err = t.alarm(w, *alarm)
		}
		return err
	})
	return id, err
}

func (t *wtx) loseContent(ct *Content) error {
	ct.State, ct.ConfirmedAt = ContentLost, 0
	if err := t.putContent(ct); err != nil {
		return err
	}
	return t.dirtyHolders(ct.N)
}

// Unlose returns a lost snapshot to ok, and those of its contents that its
// read-back matched to confirmed (5.6 step 6). A content staged again in
// another snapshot since is that snapshot's now: it is left as it is and
// returned. An alarm, when set, is raised in the same transaction (the
// damage the read-back found), and its id returned.
func (w *Writer) Unlose(id SnapID, confirmed []SHA, at int64, alarm *Alarm) ([]SHA, string, error) {
	var skipped []SHA
	var aid string
	err := w.update(func(t *wtx) error {
		skipped, aid = nil, ""
		s, ok, err := t.Snapshot(id)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("snapshot %s", id)
		}
		s.State = SnapOK
		if err := t.putSnap(&s); err != nil {
			return err
		}
		for _, sha := range confirmed {
			ct, err := t.contentOf(sha)
			if err != nil {
				return err
			}
			if ct.Snap != s.N {
				skipped = append(skipped, sha)
				continue
			}
			ct.State, ct.ConfirmedAt = ContentConfirmed, at
			if err := t.putContent(&ct); err != nil {
				return err
			}
		}
		if alarm != nil {
			aid, err = t.alarm(w, *alarm)
		}
		return err
	})
	if err != nil {
		return nil, "", err
	}
	return skipped, aid, nil
}

// JournalRemoval writes the removal journal before an expunge (5.3 R6d):
// every pair of the folder the expunge batches will take. A journal not
// yet resolved by RecordRemoval is never replaced (ErrConflict), so no
// pair in flight is forgotten.
func (w *Writer) JournalRemoval(j Journal) error {
	return w.update(func(t *wtx) error {
		if old, err := t.Journal(); err != nil {
			return err
		} else if old != nil {
			return conflict("the removal journal of job %s is not resolved", old.Job)
		}
		return t.put(bJournal, keyJournalRemoval, j.encode())
	})
}

// ClearJournal clears the removal journal of job, which a listing resolved
// without recording anything (every pair of it was still listed, so each
// returns to the candidate pool; 5.3, crash and restart). A journal of
// another job is a conflict; none is nothing to do.
func (w *Writer) ClearJournal(job string) error {
	return w.update(func(t *wtx) error { return t.clearJournal(job) })
}

func (t *wtx) clearJournal(job string) error {
	j, err := t.Journal()
	if err != nil || j == nil {
		return err
	}
	if j.Job != job {
		return conflict("the removal journal is job %s's, not %s's", j.Job, job)
	}
	return t.del(bJournal, keyJournalRemoval)
}

// Removal is the outcome of one expunge batch: the pairs now gone from
// the folder generation UIDValidity names (the journal's).
type Removal struct {
	Rseq        uint32
	Why         GoneWhy // GoneRemoved or GoneCleanup
	FGUID       GUID
	UIDValidity uint32
	Pairs       []Pair
	// Last ends the folder's removal: the journal's pairs this removal
	// does not name were not removed (the guard left them, or a crash came
	// before their expunge) and return to the candidate pool.
	Last bool
}

// RecordRemoval marks the removed instances gone and takes them out of the
// journal in one transaction (5.3 R6g), once per expunge batch. The journal
// must name the removal's folder, its UIDVALIDITY and every pair
// (ErrConflict otherwise). It is cleared when no pair is left in it, or by
// the Last record, which returns the pairs it leaves to the candidate
// pool. The instances are found under the removal's own UIDVALIDITY. One that a listing has meanwhile recorded gone with why
// `folder` or `mailbox` (the folder was recreated, or the mailbox went,
// between the expunge and this record) is recorded as removed, since
// Relical removed it.
func (w *Writer) RecordRemoval(r Removal) error {
	if r.Why != GoneRemoved && r.Why != GoneCleanup {
		return fmt.Errorf("archive index: removal why %s", r.Why)
	}
	return w.update(func(t *wtx) error {
		run, err := t.mustRun(r.Rseq)
		if err != nil {
			return err
		}
		if _, ok, err := t.Folder(r.FGUID); err != nil {
			return err
		} else if !ok {
			return notFound("folder %s", r.FGUID)
		}
		for _, p := range r.Pairs {
			in, ok, err := t.instance(r.FGUID, r.UIDValidity, p.UID)
			if err != nil {
				return err
			}
			if !ok || in.GUID != p.GUID {
				return notFound("instance %s/%d/%d with GUID %s", r.FGUID, r.UIDValidity, p.UID, p.GUID)
			}
			switch {
			case in.Live():
				run.Gones++
			case in.GoneWhy == GoneFolder || in.GoneWhy == GoneMailbox:
				// Counted gone already, by the run whose listing saw it go.
			default:
				return conflict("instance %s/%d/%d is already gone as %s", r.FGUID, r.UIDValidity, p.UID, in.GoneWhy)
			}
			in.GoneRseq, in.GoneWhy = r.Rseq, r.Why
			if err := t.putInst(&in); err != nil {
				return err
			}
		}
		j, err := t.Journal()
		if err != nil {
			return err
		}
		if j == nil {
			return conflict("no removal journal names folder %s", r.FGUID)
		}
		if j.FGUID != r.FGUID || j.UIDValidity != r.UIDValidity {
			return conflict("the removal journal names folder %s/%d, not %s/%d", j.FGUID, j.UIDValidity, r.FGUID, r.UIDValidity)
		}
		left := map[Pair]bool{}
		for _, p := range j.Pairs {
			left[p] = true
		}
		for _, p := range r.Pairs {
			if !left[p] {
				return conflict("the removal journal does not name UID %d with GUID %s, or names it once", p.UID, p.GUID)
			}
			delete(left, p)
		}
		if err := t.putRun(&run); err != nil {
			return err
		}
		if r.Last || len(left) == 0 {
			return t.del(bJournal, keyJournalRemoval)
		}
		kept := j.Pairs[:0:0]
		for _, p := range j.Pairs {
			if left[p] {
				kept = append(kept, p)
			}
		}
		j.Pairs = kept
		return t.put(bJournal, keyJournalRemoval, j.encode())
	})
}

func validAlarmKind(k string) bool {
	for _, a := range alarmKinds {
		if a == k {
			return true
		}
	}
	return false
}

func (t *wtx) alarm(w *Writer, a Alarm) (string, error) {
	if !validAlarmKind(a.Kind) {
		return "", fmt.Errorf("archive index: alarm kind %q", a.Kind)
	}
	if len(a.Detail) == 0 {
		a.Detail = json.RawMessage("{}")
	}
	var obj map[string]json.RawMessage
	if err := json.Unmarshal(a.Detail, &obj); err != nil || obj == nil {
		return "", fmt.Errorf("archive index: alarm detail is not a JSON object")
	}
	if (a.Kind == AlarmForeignSnapshot || a.Kind == AlarmIndexBehind) && len(a.Snapshots) == 0 {
		return "", fmt.Errorf("archive index: a %s alarm names its snapshots", a.Kind)
	}
	for {
		id, err := w.randomID("al", 6)
		if err != nil {
			return "", err
		}
		if t.b(bAlarms).Get([]byte(id)) != nil {
			continue
		}
		a.ID, a.Acked, a.AckedBy = id, 0, ""
		return id, t.put(bAlarms, []byte(id), a.encode())
	}
}

// Alarm raises an alarm and returns its id (`al` + 12 hex).
func (w *Writer) Alarm(a Alarm) (string, error) {
	var id string
	err := w.update(func(t *wtx) error {
		var err error
		id, err = t.alarm(w, a)
		return err
	})
	return id, err
}

// Ack acknowledges an alarm. Acknowledging a foreign-snapshot alarm records
// the snapshots it names in `ackedsnap`, so they are never imported and
// never raise it again. Acknowledging an integrity alarm records there the
// snapshots it names that the index does not know (snapshot files a failed
// listing could not load, or snapshots of stopped runs whose manifest
// could not be read): reconcile then leaves them alone, so a snapshot
// that never becomes readable stops the copy only until the administrator
// acknowledges the alarm naming it.
func (w *Writer) Ack(id, by string, at int64) error {
	if by == "" || at <= 0 {
		return fmt.Errorf("archive index: an acknowledgement names who and when")
	}
	return w.update(func(t *wtx) error {
		a, ok, err := t.Alarm(id)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("alarm %s", id)
		}
		if a.Acked != 0 {
			return conflict("alarm %s was acknowledged already", id)
		}
		a.Acked, a.AckedBy = at, by
		if err := t.put(bAlarms, []byte(id), a.encode()); err != nil {
			return err
		}
		for _, s := range a.Snapshots {
			switch a.Kind {
			case AlarmForeignSnapshot:
			case AlarmIntegrity:
				if _, known, err := t.Snapshot(s); err != nil {
					return err
				} else if known {
					continue
				}
			default:
				continue
			}
			if err := t.put(bAckedSnap, s[:], []byte(id)); err != nil {
				return err
			}
		}
		return nil
	})
}

// planChunk is the most plan items one transaction writes or deletes, so
// a plan of every message of a domain never needs one transaction of its
// size. A variable for tests.
var planChunk = 50_000

// planIDLen is the length of a plan id: `p` and 16 hex digits.
const planIDLen = 17

// Plan stores a clean-up plan with its items, which items streams through
// add, and returns its id (`p` + 16 hex). The items are written in
// transactions of at most planChunk, the plan row last with the item
// count, so a plan is only there once all its items are; items a failure
// leaves without their row are deleted, and DropPlans deletes any a
// crash leaves. p.Mailboxes must count every item.
func (w *Writer) Plan(p Plan, items func(add func(PlanItem) error) error) (string, error) {
	if p.Kind != "cleanup" || p.Expires <= p.Created || p.Cutoff <= 0 {
		return "", fmt.Errorf("archive index: plan %q expires %d created %d cutoff %d", p.Kind, p.Expires, p.Created, p.Cutoff)
	}
	var want uint64
	for _, m := range p.Mailboxes {
		want += uint64(m.Items)
	}
	var id string
	if err := w.View(func(r *ReadTx) error {
		for {
			var err error
			if id, err = w.randomID("p", 8); err != nil {
				return err
			}
			if r.b(bPlans).Get([]byte(id)) != nil {
				continue
			}
			if k, _ := r.b(bPlanItem).Cursor().Seek([]byte(id)); k != nil && bytes.HasPrefix(k, []byte(id)) {
				continue
			}
			return nil
		}
	}); err != nil {
		return "", err
	}
	p.ID, p.Items = id, 0
	var buf []PlanItem
	flush := func() error {
		if len(buf) == 0 {
			return nil
		}
		err := w.update(func(t *wtx) error {
			for _, it := range buf {
				if err := t.put(bPlanItem, append([]byte(id), instKey(it.FGUID, it.UIDValidity, it.UID)...), []byte(it.GUID)); err != nil {
					return err
				}
			}
			return nil
		})
		buf = buf[:0]
		return err
	}
	err := items(func(it PlanItem) error {
		if p.Items == 1<<32-1 {
			return fmt.Errorf("archive index: plan %s has too many items", id)
		}
		buf = append(buf, it)
		p.Items++
		if len(buf) >= planChunk {
			return flush()
		}
		return nil
	})
	if err == nil {
		err = flush()
	}
	if err == nil && want != uint64(p.Items) {
		err = fmt.Errorf("archive index: plan %s has %d items, its mailboxes count %d", id, p.Items, want)
	}
	if err == nil {
		err = w.update(func(t *wtx) error { return t.put(bPlans, []byte(id), p.encode()) })
	}
	if err != nil {
		w.dropPlanItems(func(pid []byte, _ *Plan) bool { return string(pid) == id })
		return "", err
	}
	return id, nil
}

// DropPlans deletes every plan that expired at or before now, with its
// items, and items no plan row holds (a dry run that died while it wrote
// them). It returns how many plan rows it deleted. Items go first, each
// transaction deleting at most planChunk, then the rows, so a crash
// between leaves nothing the next call does not delete.
func (w *Writer) DropPlans(now int64) (int, error) {
	if err := w.dropPlanItems(func(_ []byte, p *Plan) bool { return p == nil || p.Expires <= now }); err != nil {
		return 0, err
	}
	n := 0
	err := w.update(func(t *wtx) error {
		var ids [][]byte
		if err := t.b(bPlans).ForEach(func(k, v []byte) error {
			p, err := decodePlan(k, v)
			if err != nil {
				return err
			}
			if p.Expires <= now {
				ids = append(ids, append([]byte(nil), k...))
			}
			return nil
		}); err != nil {
			return err
		}
		for _, k := range ids {
			if err := t.del(bPlans, k); err != nil {
				return err
			}
		}
		n = len(ids)
		return nil
	})
	return n, err
}

// dropPlanItems deletes the items of every plan id for which drop is
// true (p is nil when no plan row holds the id), at most planChunk in
// each transaction.
func (w *Writer) dropPlanItems(drop func(id []byte, p *Plan) bool) error {
	for {
		more := false
		err := w.update(func(t *wtx) error {
			var del [][]byte
			c := t.b(bPlanItem).Cursor()
			k, _ := c.First()
			for k != nil && len(del) < planChunk {
				if len(k) < planIDLen {
					del = append(del, append([]byte(nil), k...))
					k, _ = c.Next()
					continue
				}
				id := k[:planIDLen]
				var p *Plan
				if v := t.b(bPlans).Get(id); v != nil {
					d, err := decodePlan(id, v)
					if err != nil {
						return err
					}
					p = &d
				}
				if !drop(id, p) {
					// Past this plan's items: an id is ASCII, so the id
					// with its last byte one higher sorts after them all.
					next := append([]byte(nil), id...)
					next[len(next)-1]++
					k, _ = c.Seek(next)
					continue
				}
				for ; k != nil && bytes.HasPrefix(k, id) && len(del) < planChunk; k, _ = c.Next() {
					del = append(del, append([]byte(nil), k...))
				}
			}
			more = len(del) >= planChunk
			for _, d := range del {
				if err := t.del(bPlanItem, d); err != nil {
					return err
				}
			}
			return nil
		})
		if err != nil || !more {
			return err
		}
	}
}

// ApplyExempt registers a known folder as a restore folder, which removal
// never empties.
func (w *Writer) ApplyExempt(g GUID, restore string) error {
	if err := manifest.Validate(&manifest.Exempt{FGUID: g.String(), Restore: restore}); err != nil {
		return err
	}
	return w.update(func(t *wtx) error {
		f, ok, err := t.Folder(g)
		if err != nil {
			return err
		}
		if !ok {
			return notFound("folder %s", g)
		}
		if f.Exempt == restore {
			return nil
		}
		f.Exempt = restore
		return t.putFolder(&f)
	})
}

// SetGrace stores the removal grace; nil clears it.
func (w *Writer) SetGrace(g *Grace) error {
	return w.update(func(t *wtx) error {
		if g == nil {
			return t.del(bGrace, keyGraceCurrent)
		}
		return t.put(bGrace, keyGraceCurrent, g.encode())
	})
}

// UpdateMeta changes meta in one transaction. The schema and the archive id
// cannot change.
func (w *Writer) UpdateMeta(fn func(*Meta) error) error {
	return w.update(func(t *wtx) error {
		old, err := t.meta()
		if err != nil {
			return err
		}
		m := old
		if err := fn(&m); err != nil {
			return err
		}
		if m.Schema != old.Schema || m.AID != old.AID {
			return conflict("the schema and the archive id cannot change")
		}
		return putMeta(t, old, m)
	})
}
