package index

import (
	"bytes"
	"crypto/sha256"
	"errors"
	"fmt"
	"io"
	"os"
	"sort"
	"time"

	bolt "go.etcd.io/bbolt"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// WriteCheckpoint writes checkpoint.jsonl at path from one read
// transaction (3.6): every snapshot, mailbox, folder, content (with the id
// of the snapshot holding it), instance, run and registered restore folder,
// each section in key order. It returns the file's sum and the run sequence
// number it covers. Call it inside Writer.View: it runs no external
// command.
func (r *ReadTx) WriteCheckpoint(path string, created time.Time) (manifest.Sum, uint32, error) {
	m, err := r.Meta()
	if err != nil {
		return manifest.Sum{}, 0, err
	}
	w, err := manifest.CreateCheckpoint(path, manifest.CheckpointHeader{
		Format: manifest.CheckpointFormat, Version: manifest.Version, AID: m.AID, Created: manifest.FormatTime(created),
	})
	if err != nil {
		return manifest.Sum{}, 0, err
	}
	if err := r.checkpointLines(w); err != nil {
		w.Abort()
		return manifest.Sum{}, 0, err
	}
	through := uint32(m.LastRseq)
	sum, err := w.Close(through)
	return sum, through, err
}

func (r *ReadTx) snapIDOf(n uint32) (string, error) {
	s, ok, err := r.SnapshotN(n)
	if err != nil {
		return "", err
	}
	if !ok {
		return "", fmt.Errorf("%w (snapshot %d is referenced but missing)", errCorrupt, n)
	}
	return s.ID.String(), nil
}

func (r *ReadTx) checkpointLines(w *manifest.CheckpointWriter) error {
	state := map[SnapState]string{SnapOK: "ok", SnapLost: "lost"}
	if err := r.ForEachSnapshot(func(s Snapshot) error {
		st, ok := state[s.State]
		if !ok {
			return fmt.Errorf("%w (snapshot %d state)", errCorrupt, s.N)
		}
		return w.Write(&manifest.CkSnap{
			N: s.N, ID: s.ID.String(), Time: s.Time, RID: s.RID, Batch: int(s.Batch), Rseq: s.Rseq,
			Kind: s.Kind.String(), Contents: s.Contents, DataAddedPacked: s.DataAddedPacked, State: st,
		})
	}); err != nil {
		return err
	}
	if err := r.ForEachMailbox(func(m Mailbox) error {
		return w.Write(&manifest.CkMailbox{
			Mbx: m.Mbx, Locals: m.Locals, InboxGUID: m.InboxGUID.String(),
			FirstSeen: m.FirstSeen, LastSeen: m.LastSeen, Live: m.Live,
		})
	}); err != nil {
		return err
	}
	if err := r.ForEachFolder(func(f Folder) error {
		return w.Write(&manifest.CkFolder{
			FGUID: f.FGUID.String(), Mbx: f.Mbx, Names: f.Names, UIDValidity: f.UIDValidity, Alive: f.Alive,
		})
	}); err != nil {
		return err
	}
	if err := r.ForEachContentBySHA(func(c Content) error {
		id, err := r.snapIDOf(c.Snap)
		if err != nil {
			return err
		}
		return w.Write(&manifest.CkContent{SHA: c.SHA.String(), Size: c.Size, Snapshot: id})
	}); err != nil {
		return err
	}
	if err := r.ForEachInstanceAll(func(in Instance) error {
		c, ok, err := r.ContentN(in.Content)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w (instance of a missing content %d)", errCorrupt, in.Content)
		}
		return w.Write(&manifest.CkInst{
			FGUID: in.FGUID.String(), UIDValidity: in.UIDValidity, UID: in.UID, GUID: in.GUID,
			SHA: c.SHA.String(), Size: uint64(in.Size), Recv: in.Received, Flags: FlagString(in.Flags),
			AddedRseq: in.AddedRseq, GoneRseq: in.GoneRseq, Why: in.GoneWhy.String(),
		})
	}); err != nil {
		return err
	}
	if err := r.ForEachRun(func(run Run) error {
		ids := make([]string, 0, len(run.Snapshots))
		for _, n := range run.Snapshots {
			id, err := r.snapIDOf(n)
			if err != nil {
				return err
			}
			ids = append(ids, id)
		}
		return w.Write(&manifest.CkRun{
			Rseq: run.Rseq, RID: run.RID, Start: run.Start, End: run.End, Result: run.Result.String(),
			Snapshots: ids, FullListing: run.FullListing, Adds: run.Adds, Gones: run.Gones,
		})
	}); err != nil {
		return err
	}
	return r.ForEachFolder(func(f Folder) error {
		if f.Exempt == "" {
			return nil
		}
		return w.Write(&manifest.CkExempt{FGUID: f.FGUID.String(), Restore: f.Exempt})
	})
}

// ReplaySource is one snapshot to rebuild from, with its files already
// fetched to local paths (one restic call per snapshot, made by the
// caller).
type ReplaySource struct {
	Snapshot        SnapID
	Time            int64
	DataAddedPacked uint64
	Manifest        string // the snapshot's manifest.jsonl
	Checkpoint      string // checkpoint.jsonl, for the checkpoint source only
}

// ReplayOptions are the repository facts a rebuild checks against.
type ReplayOptions struct {
	// Holds reports whether a snapshot lists a content's file (restic ls).
	// A content it does not hold is recorded as lost, so its instances keep
	// their history and their folders are re-staged. Nil takes every
	// content the files name.
	Holds func(snap SnapID, sha SHA) (bool, error)
	// List streams the contents a snapshot holds, for a snapshot whose
	// manifest is truncated. Nil takes the content lines read before the
	// cut.
	List func(snap SnapID, fn func(sha SHA, size uint64) error) error
	// Now is recorded as rebuilt_at.
	Now int64

	chunk int
}

// ReplayResult says what a rebuild used.
type ReplayResult struct {
	Snapshots int
	// Truncated: manifests without a valid trailer; their events were not
	// applied, their contents were.
	Truncated []SnapID
	// Unreadable: manifests whose header could not be read; nothing of
	// them is in the index, so reconcile still sees them.
	Unreadable []SnapID
	// Foreign: manifests of another archive (their header's aid is not the
	// index's); nothing of them is in the index, so reconcile still sees
	// them.
	Foreign []SnapID
	// Skipped: lines that contradicted what came before (lenient replay).
	Skipped int
	// Lost: contents named by the files that their snapshot does not hold.
	Lost int
}

// ErrNotFresh: Replay was given an index that already holds records (one
// that records snapshots, or the file of a rebuild that failed).
var ErrNotFresh = errors.New("archive index: replay needs a freshly created index")

// ErrForeign: Replay was given a checkpoint of another archive.
var ErrForeign = errors.New("archive index: the checkpoint is of another archive")

// replayChunk is how many records one rebuild transaction writes. A
// rebuild writes `cref` and `content` entries at random places in their
// buckets, so nearly every record can dirty a page of its own; the chunk
// bounds the pages, and so the heap, of one transaction. A rebuild that
// fails is discarded, so its transactions need not be atomic per snapshot.
const replayChunk = 2000

// Replay fills a freshly created index (Create, at the rebuild's own path)
// from the newest valid checkpoint and the manifests of the snapshots after
// it (5.6 rebuild). Manifests are applied in rseq, batch and prev order;
// snapshots the checkpoint lists already are skipped, and so are manifests
// of another archive (ReplayResult.Foreign). Every run id found gets its
// `runs` row. Every content starts pending (or lost when its snapshot does
// not hold it), and every snapshot holding contents gets its pend row with
// their count, lost ones included as in the live index (and the manifest's
// sum when its manifest was read), so the normal runs confirm them again:
// a lost content reads back absent and is classified bad. Every folder starts dirty, and
// meta records full_listing_needed and rebuilt_at without mode_seen or
// age_seen, so a copy-and-delete archive starts a grace.
//
// A checkpoint whose trailer does not validate, or that is of another
// archive, is refused before anything is written (manifest.ErrTruncated,
// manifest.ErrInvalid or ErrForeign), so the caller can try an older one.
// Any other failure leaves a partial file: the caller discards the rebuild
// file and keeps the old index.
func Replay(path string, cp *ReplaySource, later []ReplaySource, opt ReplayOptions) (ReplayResult, error) {
	var res ReplayResult
	if opt.chunk <= 0 {
		opt.chunk = replayChunk
	}
	db, err := openDB(path, false, WriterTimeout)
	if err != nil {
		return res, err
	}
	defer db.Close()
	// A failed rebuild is discarded, so its commits are synced once, at
	// the end, instead of one by one.
	db.NoSync = true
	var aid string
	if err := db.View(func(tx *bolt.Tx) error {
		if err := checkSchema(tx); err != nil {
			return err
		}
		// Any record but meta means a used file: a rebuild that failed
		// commits rows chunk by chunk before its first snapshot row.
		for _, b := range allBuckets {
			if bytes.Equal(b, bMeta) {
				continue
			}
			if k, _ := tx.Bucket(b).Cursor().First(); k != nil {
				return ErrNotFresh
			}
		}
		m, err := getMeta(tx.Bucket(bMeta))
		aid = m.AID
		return err
	}); err != nil {
		return res, err
	}
	if cp != nil {
		if err := validateCheckpoint(cp.Checkpoint, aid); err != nil {
			return res, err
		}
		if err := replayCheckpoint(db, cp, opt); err != nil {
			return res, err
		}
		later = append([]ReplaySource{*cp}, later...)
	}
	srcs, err := orderSources(db, aid, later, &res)
	if err != nil {
		return res, err
	}
	for _, s := range srcs {
		if err := replayManifest(db, s, opt, &res); err != nil {
			return res, err
		}
	}
	err = db.Update(func(tx *bolt.Tx) error {
		t := newWtx(tx, nil)
		if err := t.setMeta(func(m *Meta) {
			m.FullListingNeeded, m.RebuiltAt = true, opt.Now
			m.ModeSeen, m.AgeSeen = "", 0
		}); err != nil {
			return err
		}
		c := tx.Bucket(bFolder).Cursor()
		for k, v := c.First(); k != nil; k, v = c.Next() {
			f, err := decodeFolder(k, v)
			if err != nil {
				return err
			}
			if f.Dirty {
				continue
			}
			kk := append([]byte(nil), k...)
			f.Dirty = true
			if err := t.putFolder(&f); err != nil {
				return err
			}
			c.Seek(kk)
		}
		return nil
	})
	if err != nil {
		return res, err
	}
	return res, db.Sync()
}

func validateCheckpoint(path, aid string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer f.Close()
	h, _, err := manifest.ReadCheckpoint(f, nil)
	if err != nil {
		return err
	}
	if h.AID != aid {
		return fmt.Errorf("%w (%s is of archive %s, the index of %s)", ErrForeign, path, h.AID, aid)
	}
	return nil
}

// chunkTx commits a long write every n records, so a rebuild of a large
// archive never holds more than one chunk of dirty pages.
type chunkTx struct {
	db *bolt.DB
	tx *bolt.Tx
	t  *wtx
	n  int
	at int
}

func (c *chunkTx) begin() error {
	tx, err := c.db.Begin(true)
	if err != nil {
		return err
	}
	c.tx, c.t, c.at = tx, newWtx(tx, nil), 0
	return nil
}

func (c *chunkTx) step() error {
	c.at++
	if c.at < c.n {
		return nil
	}
	if err := c.tx.Commit(); err != nil {
		return err
	}
	return c.begin()
}

func replayCheckpoint(db *bolt.DB, cp *ReplaySource, opt ReplayOptions) error {
	f, err := os.Open(cp.Checkpoint)
	if err != nil {
		return err
	}
	defer f.Close()
	c := &chunkTx{db: db, n: opt.chunk}
	if err := c.begin(); err != nil {
		return err
	}
	pending := map[uint32]uint32{}
	_, _, err = manifest.ReadCheckpoint(f, func(l manifest.CkLine) error {
		if err := applyCkLine(c.t, l, opt, pending); err != nil {
			return err
		}
		return c.step()
	})
	if err == nil {
		err = putPending(c.t, pending)
	}
	if err != nil {
		_ = c.tx.Rollback()
		return err
	}
	return c.tx.Commit()
}

// putPending writes the pend rows of the snapshots a checkpoint listed:
// the count of the contents they hold (pending or lost), the manifest's
// sum unknown.
func putPending(t *wtx, pending map[uint32]uint32) error {
	ns := make([]uint32, 0, len(pending))
	for n := range pending {
		ns = append(ns, n)
	}
	sort.Slice(ns, func(i, j int) bool { return ns[i] < ns[j] })
	for _, n := range ns {
		s, ok, err := t.SnapshotN(n)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w (snapshot %d is referenced but missing)", errCorrupt, n)
		}
		p := Pending{Snap: s.ID, Contents: pending[n]}
		if err := t.put(bPend, s.ID[:], p.encode()); err != nil {
			return err
		}
	}
	return nil
}

func applyCkLine(t *wtx, l manifest.CkLine, opt ReplayOptions, pending map[uint32]uint32) error {
	switch v := l.(type) {
	case *manifest.CkSnap:
		id, _ := ParseSnapID(v.ID)
		kind, err := kindOf(v.Kind)
		if err != nil {
			return err
		}
		s := Snapshot{N: v.N, ID: id, Time: v.Time, RID: v.RID, Batch: uint16(v.Batch), Rseq: v.Rseq,
			Kind: kind, Contents: v.Contents, DataAddedPacked: v.DataAddedPacked}
		if v.State == "lost" {
			s.State = SnapLost
		}
		if err := t.putSnap(&s); err != nil {
			return err
		}
		if err := t.setMeta(func(m *Meta) {
			if int64(s.Rseq) > m.LastRseq {
				m.LastRseq = int64(s.Rseq)
			}
			if s.Kind == KindCheckpoint && int64(s.Rseq) > m.LastCheckpointRseq {
				m.LastCheckpointRseq = int64(s.Rseq)
			}
		}); err != nil {
			return err
		}
		return t.put(bSnapID, id[:], u32key(s.N))
	case *manifest.CkMailbox:
		m := Mailbox{Mbx: v.Mbx, Locals: v.Locals, InboxGUID: mustGUID(v.InboxGUID),
			FirstSeen: v.FirstSeen, LastSeen: v.LastSeen, Live: v.Live}
		return t.putMbx(&m)
	case *manifest.CkFolder:
		if _, ok, err := t.Mailbox(v.Mbx); err != nil {
			return err
		} else if !ok {
			return fmt.Errorf("%w: checkpoint folder %s of a missing mailbox %d", manifest.ErrInvalid, v.FGUID, v.Mbx)
		}
		f := Folder{FGUID: mustGUID(v.FGUID), Mbx: v.Mbx, Names: v.Names, UIDValidity: v.UIDValidity,
			Alive: v.Alive, Dirty: true}
		return t.putFolder(&f)
	case *manifest.CkContent:
		sid, _ := ParseSnapID(v.Snapshot)
		s, ok, err := t.Snapshot(sid)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w: checkpoint content %s of an unlisted snapshot", manifest.ErrInvalid, v.SHA)
		}
		sha := mustSHA(v.SHA)
		c := Content{N: nextKey(t.b(bCnum)), SHA: sha, Size: v.Size, Snap: s.N, State: ContentPending}
		if opt.Holds != nil {
			held, err := opt.Holds(sid, sha)
			if err != nil {
				return err
			}
			if !held {
				c.State = ContentLost
			}
		}
		if err := t.put(bContent, sha[:], u32key(c.N)); err != nil {
			return err
		}
		pending[c.Snap]++
		return t.putContent(&c)
	case *manifest.CkInst:
		c, ok, err := t.Content(mustSHA(v.SHA))
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w: checkpoint instance of an unlisted content %s", manifest.ErrInvalid, v.SHA)
		}
		why := Live
		if v.Why != "" {
			if why, err = goneOf(v.Why); err != nil {
				return err
			}
		}
		in := Instance{FGUID: mustGUID(v.FGUID), UIDValidity: v.UIDValidity, UID: v.UID, GUID: v.GUID,
			Content: c.N, Size: uint32(v.Size), Received: v.Recv, Flags: FlagBits(v.Flags),
			AddedRseq: v.AddedRseq, GoneRseq: v.GoneRseq, GoneWhy: why}
		if err := t.putInst(&in); err != nil {
			return err
		}
		return t.put(bCref, crefKey(c.N, in.FGUID, in.UIDValidity, in.UID), []byte{})
	case *manifest.CkRun:
		run := Run{Rseq: v.Rseq, RID: v.RID, Start: v.Start, End: v.End, FullListing: v.FullListing,
			Adds: v.Adds, Gones: v.Gones}
		for i, name := range manifest.RunResults {
			if name == v.Result {
				run.Result = RunResult(i)
			}
		}
		for _, sidHex := range v.Snapshots {
			sid, _ := ParseSnapID(sidHex)
			s, ok, err := t.Snapshot(sid)
			if err != nil {
				return err
			}
			if !ok {
				return fmt.Errorf("%w: checkpoint run %d names an unlisted snapshot", manifest.ErrInvalid, v.Rseq)
			}
			run.Snapshots = append(run.Snapshots, s.N)
		}
		return t.putRun(&run)
	case *manifest.CkExempt:
		f, ok, err := t.Folder(mustGUID(v.FGUID))
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w: checkpoint exempt folder %s is not listed", manifest.ErrInvalid, v.FGUID)
		}
		f.Exempt = v.Restore
		return t.putFolder(&f)
	}
	return fmt.Errorf("archive index: checkpoint line %T", l)
}

type orderedSource struct {
	src ReplaySource
	h   *manifest.Header
}

// orderSources reads each manifest's header, drops the snapshots the index
// already has (those the checkpoint lists), repeats and manifests of
// another archive, and orders the rest by rseq, batch and prev.
func orderSources(db *bolt.DB, aid string, srcs []ReplaySource, res *ReplayResult) ([]orderedSource, error) {
	var out []orderedSource
	seen := map[SnapID]bool{}
	err := db.View(func(tx *bolt.Tx) error {
		for _, s := range srcs {
			if seen[s.Snapshot] || tx.Bucket(bSnapID).Get(s.Snapshot[:]) != nil {
				continue
			}
			seen[s.Snapshot] = true
			f, err := os.Open(s.Manifest)
			if err != nil {
				return err
			}
			h, err := manifest.ReadHeader(f)
			f.Close()
			if err != nil {
				res.Unreadable = append(res.Unreadable, s.Snapshot)
				continue
			}
			if h.AID != aid {
				res.Foreign = append(res.Foreign, s.Snapshot)
				continue
			}
			out = append(out, orderedSource{src: s, h: h})
		}
		return nil
	})
	sort.SliceStable(out, func(i, j int) bool {
		a, b := out[i], out[j]
		if a.h.Rseq != b.h.Rseq {
			return a.h.Rseq < b.h.Rseq
		}
		if a.h.Batch != b.h.Batch {
			return a.h.Batch < b.h.Batch
		}
		if b.h.Prev == a.src.Snapshot.String() {
			return true
		}
		if a.h.Prev == b.src.Snapshot.String() {
			return false
		}
		return a.src.Time < b.src.Time
	})
	return out, err
}

// replayManifest applies one manifest in chunked transactions: its events
// and contents when the whole file validates, else only its contents.
func replayManifest(db *bolt.DB, s orderedSource, opt ReplayOptions, res *ReplayResult) error {
	readFile := func(fn func(manifest.Line) error) (manifest.Sum, error) {
		var sum manifest.Sum
		f, err := os.Open(s.src.Manifest)
		if err != nil {
			return sum, err
		}
		defer f.Close()
		hs := sha256.New()
		cr := &countingReader{r: io.TeeReader(f, hs)}
		if _, _, err := manifest.Read(cr, fn); err != nil {
			return sum, err
		}
		copy(sum.SHA256[:], hs.Sum(nil))
		sum.Size = cr.n
		return sum, nil
	}
	// The whole file is checked first, so no chunk of a manifest that
	// turns out to be cut short is committed.
	sum, err := readFile(nil)
	if err == nil {
		return applyManifest(db, s, opt, res, sum, func(a *applier) error {
			_, err := readFile(func(l manifest.Line) error {
				if _, ok := l.(*manifest.Header); ok {
					return nil
				}
				return a.line(l)
			})
			return err
		})
	}
	if !errors.Is(err, manifest.ErrTruncated) && !errors.Is(err, manifest.ErrInvalid) {
		return err
	}
	// Not a whole manifest: its events are not applied, its contents are.
	res.Truncated = append(res.Truncated, s.src.Snapshot)
	return applyManifest(db, s, opt, res, manifest.Sum{}, func(a *applier) error {
		content := func(c *manifest.Content) error {
			if err := a.content(c); err != nil {
				return err
			}
			return a.step()
		}
		if opt.List != nil {
			a.holds = nil
			return opt.List(s.src.Snapshot, func(sha SHA, size uint64) error {
				return content(&manifest.Content{SHA: sha.String(), Size: size})
			})
		}
		_, err := readFile(func(l manifest.Line) error {
			if c, ok := l.(*manifest.Content); ok {
				return content(c)
			}
			return nil
		})
		if err != nil && !errors.Is(err, manifest.ErrTruncated) && !errors.Is(err, manifest.ErrInvalid) {
			return err
		}
		return nil
	})
}

// applyManifest records one snapshot from fn's lines, committing every
// opt.chunk lines, then its pend row and its run, then moves its new
// contents into `content`.
func applyManifest(db *bolt.DB, s orderedSource, opt ReplayOptions, res *ReplayResult, sum manifest.Sum, fn func(a *applier) error) error {
	c := &chunkTx{db: db, n: opt.chunk}
	if err := c.begin(); err != nil {
		return err
	}
	a, err := c.t.beginSnapshot(s.src.Snapshot, s.src.Time, s.src.DataAddedPacked, s.h, false)
	if err == nil {
		if opt.Holds != nil {
			sid := s.src.Snapshot
			a.holds = func(sha SHA) (bool, error) { return opt.Holds(sid, sha) }
		}
		a.step = func() error {
			if err := c.step(); err != nil {
				return err
			}
			a.t = c.t
			return nil
		}
		err = fn(a)
	}
	if err == nil {
		err = a.finish()
	}
	if err == nil && a.pending > 0 {
		p := Pending{Snap: a.snap.ID, Contents: a.pending, ManifestSHA: sum.SHA256, ManifestSize: sum.Size}
		err = a.t.put(bPend, p.Snap[:], p.encode())
	}
	if err != nil {
		_ = c.tx.Rollback()
		return err
	}
	if err := c.tx.Commit(); err != nil {
		return err
	}
	res.Snapshots++
	res.Skipped += a.skipped
	res.Lost += a.lost
	return drainDB(db)
}

// drainDB empties `cnew` in bounded transactions on an open database.
func drainDB(db *bolt.DB) error {
	for {
		more := false
		if err := db.Update(func(tx *bolt.Tx) error {
			var err error
			more, err = newWtx(tx, nil).drainNew()
			return err
		}); err != nil {
			return err
		}
		if !more {
			return nil
		}
	}
}
