package index

import (
	"bytes"
	"encoding/binary"
	"errors"
	"fmt"

	bolt "go.etcd.io/bbolt"
)

// ReadTx reads inside one transaction. Every record it returns is a
// decoded copy, valid after the transaction ends; every ForEach walks a
// cursor and holds one record at a time.
type ReadTx struct {
	tx *bolt.Tx
}

func (r *ReadTx) b(name []byte) *bolt.Bucket { return r.tx.Bucket(name) }

// Meta returns the meta bucket.
func (r *ReadTx) Meta() (Meta, error) { return getMeta(r.b(bMeta)) }

// Snapshot returns the snapshot with the given id.
func (r *ReadTx) Snapshot(id SnapID) (Snapshot, bool, error) {
	v := r.b(bSnapID).Get(id[:])
	if v == nil {
		return Snapshot{}, false, nil
	}
	if len(v) != 4 {
		return Snapshot{}, false, fmt.Errorf("%w (snapid)", errCorrupt)
	}
	return r.SnapshotN(binary.BigEndian.Uint32(v))
}

// SnapshotN returns the snapshot with the given number.
func (r *ReadTx) SnapshotN(n uint32) (Snapshot, bool, error) {
	v := r.b(bSnap).Get(u32key(n))
	if v == nil {
		return Snapshot{}, false, nil
	}
	s, err := decodeSnapshot(n, v)
	return s, err == nil, err
}

// ForEachSnapshot walks the snapshots by number.
func (r *ReadTx) ForEachSnapshot(fn func(Snapshot) error) error {
	return r.b(bSnap).ForEach(func(k, v []byte) error {
		s, err := decodeSnapshot(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return err
		}
		return fn(s)
	})
}

// Content returns the content with the given SHA-256.
func (r *ReadTx) Content(sha SHA) (Content, bool, error) {
	v := r.b(bContent).Get(sha[:])
	if v == nil {
		v = r.b(bCnew).Get(sha[:])
	}
	if v == nil {
		return Content{}, false, nil
	}
	if len(v) != 4 {
		return Content{}, false, fmt.Errorf("%w (content)", errCorrupt)
	}
	return r.ContentN(binary.BigEndian.Uint32(v))
}

// ContentN returns the content with the given number.
func (r *ReadTx) ContentN(n uint32) (Content, bool, error) {
	v := r.b(bCnum).Get(u32key(n))
	if v == nil {
		return Content{}, false, nil
	}
	c, err := decodeContent(n, v)
	return c, err == nil, err
}

// ForEachContent walks the contents by number.
func (r *ReadTx) ForEachContent(fn func(Content) error) error {
	return r.b(bCnum).ForEach(func(k, v []byte) error {
		c, err := decodeContent(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return err
		}
		return fn(c)
	})
}

// ForEachContentBySHA walks the contents in SHA-256 order, merging the
// `content` and `cnew` buckets.
func (r *ReadTx) ForEachContentBySHA(fn func(Content) error) error {
	a, b := r.b(bContent).Cursor(), r.b(bCnew).Cursor()
	ka, va := a.First()
	kb, vb := b.First()
	for ka != nil || kb != nil {
		var k, v []byte
		if kb == nil || (ka != nil && bytes.Compare(ka, kb) < 0) {
			k, v = ka, va
			ka, va = a.Next()
		} else {
			k, v = kb, vb
			kb, vb = b.Next()
		}
		if len(v) != 4 {
			return fmt.Errorf("%w (content)", errCorrupt)
		}
		c, ok, err := r.ContentN(binary.BigEndian.Uint32(v))
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("%w (content %x has no cnum row)", errCorrupt, k)
		}
		if err := fn(c); err != nil {
			return err
		}
	}
	return nil
}

// Mailbox returns one mailbox.
func (r *ReadTx) Mailbox(n uint32) (Mailbox, bool, error) {
	v := r.b(bMbx).Get(u32key(n))
	if v == nil {
		return Mailbox{}, false, nil
	}
	m, err := decodeMailbox(n, v)
	return m, err == nil, err
}

// ForEachMailbox walks the mailboxes by number.
func (r *ReadTx) ForEachMailbox(fn func(Mailbox) error) error {
	return r.b(bMbx).ForEach(func(k, v []byte) error {
		m, err := decodeMailbox(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return err
		}
		return fn(m)
	})
}

// Folder returns one folder.
func (r *ReadTx) Folder(g GUID) (Folder, bool, error) {
	v := r.b(bFolder).Get(g[:])
	if v == nil {
		return Folder{}, false, nil
	}
	f, err := decodeFolder(g[:], v)
	return f, err == nil, err
}

// DirtySeq is the sequence the last dirty mark of a bad or lost content
// was stamped with (Folder.DirtySeq); a listing records it as
// FolderState.Seen.
func (r *ReadTx) DirtySeq() uint64 { return r.b(bFolder).Sequence() }

// ForEachFolder walks the folders by GUID.
func (r *ReadTx) ForEachFolder(fn func(Folder) error) error {
	return r.b(bFolder).ForEach(func(k, v []byte) error {
		f, err := decodeFolder(k, v)
		if err != nil {
			return err
		}
		return fn(f)
	})
}

// Instance returns the instance with the given UID under the folder's
// current UIDVALIDITY.
func (r *ReadTx) Instance(g GUID, uid uint32) (Instance, bool, error) {
	f, ok, err := r.Folder(g)
	if err != nil || !ok {
		return Instance{}, false, err
	}
	return r.instance(g, f.UIDValidity, uid)
}

// InstanceAt returns the instance with the given UID under the
// UIDVALIDITY uidv, current or not.
func (r *ReadTx) InstanceAt(g GUID, uidv, uid uint32) (Instance, bool, error) {
	return r.instance(g, uidv, uid)
}

func (r *ReadTx) instance(g GUID, uidv, uid uint32) (Instance, bool, error) {
	k := instKey(g, uidv, uid)
	v := r.b(bInst).Get(k)
	if v == nil {
		return Instance{}, false, nil
	}
	in, err := decodeInstance(k, v)
	return in, err == nil, err
}

// ForEachInstance walks the instances of one folder and UIDVALIDITY in UID
// order.
func (r *ReadTx) ForEachInstance(g GUID, uidv uint32, fn func(Instance) error) error {
	p := folderPrefix(g, uidv)
	c := r.b(bInst).Cursor()
	for k, v := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, v = c.Next() {
		in, err := decodeInstance(k, v)
		if err != nil {
			return err
		}
		if err := fn(in); err != nil {
			return err
		}
	}
	return nil
}

// ForEachFolderInstance walks every instance of one folder, of every
// UIDVALIDITY it had, in key order.
func (r *ReadTx) ForEachFolderInstance(g GUID, fn func(Instance) error) error {
	p := g[:]
	c := r.b(bInst).Cursor()
	for k, v := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, v = c.Next() {
		in, err := decodeInstance(k, v)
		if err != nil {
			return err
		}
		if err := fn(in); err != nil {
			return err
		}
	}
	return nil
}

// CountFolderInstances counts the instances of one folder, of every
// UIDVALIDITY it had, without decoding them.
func (r *ReadTx) CountFolderInstances(g GUID) int {
	p := g[:]
	n := 0
	c := r.b(bInst).Cursor()
	for k, _ := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, _ = c.Next() {
		n++
	}
	return n
}

// ForEachInstanceAll walks every instance in key order.
func (r *ReadTx) ForEachInstanceAll(fn func(Instance) error) error {
	return r.b(bInst).ForEach(func(k, v []byte) error {
		in, err := decodeInstance(k, v)
		if err != nil {
			return err
		}
		return fn(in)
	})
}

// ForEachInstanceOf walks the instances that hold one content (`cref`).
func (r *ReadTx) ForEachInstanceOf(cnum uint32, fn func(Instance) error) error {
	p := u32key(cnum)
	c := r.b(bCref).Cursor()
	for k, _ := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, _ = c.Next() {
		if len(k) != 28 {
			return fmt.Errorf("%w (cref key)", errCorrupt)
		}
		ik := k[4:]
		v := r.b(bInst).Get(ik)
		if v == nil {
			return fmt.Errorf("%w (cref names a missing instance)", errCorrupt)
		}
		in, err := decodeInstance(ik, v)
		if err != nil {
			return err
		}
		if err := fn(in); err != nil {
			return err
		}
	}
	return nil
}

// Listed is one row of a folder listing for JoinFolder.
type Listed struct {
	UID      uint32
	GUID     string
	Flags    uint8
	Size     uint32
	Received int64
	// StorageID is the base name of the message's file, which the GUID
	// is not after a copy, move or import (C18); the join ignores it.
	StorageID string
}

// ErrNotAscending: a listing given to JoinFolder did not come in strictly
// ascending UID order.
var ErrNotAscending = errors.New("archive index: the listing is not in strictly ascending UID order")

// JoinFolder merge-joins a streamed listing (next returns ok false at its
// end) with the live instances of the folder's current UIDVALIDITY, both in
// UID order. fn is called once per UID: with both when the UID is in the
// listing and the index, with in nil for a UID only in the listing, and with
// l nil for one only in the index. Memory stays at one row of each.
func (r *ReadTx) JoinFolder(g GUID, next func() (Listed, bool, error), fn func(l *Listed, in *Instance) error) error {
	f, ok, err := r.Folder(g)
	if err != nil {
		return err
	}
	if !ok {
		return notFound("folder %s", g)
	}
	p := folderPrefix(g, f.UIDValidity)
	c := r.b(bInst).Cursor()
	advance := func(k, v []byte) (*Instance, error) {
		for ; k != nil && bytes.HasPrefix(k, p); k, v = c.Next() {
			in, err := decodeInstance(k, v)
			if err != nil {
				return nil, err
			}
			if in.Live() {
				return &in, nil
			}
		}
		return nil, nil
	}
	in, err := advance(c.Seek(p))
	if err != nil {
		return err
	}
	var last uint32
	first := true
	l, lok, err := next()
	if err != nil {
		return err
	}
	for lok || in != nil {
		if lok && !first && l.UID <= last {
			return ErrNotAscending
		}
		switch {
		case lok && (in == nil || l.UID < in.UID):
			cur := l
			if err := fn(&cur, nil); err != nil {
				return err
			}
		case !lok || in.UID < l.UID:
			if err := fn(nil, in); err != nil {
				return err
			}
			if in, err = advance(c.Next()); err != nil {
				return err
			}
			continue
		default:
			cur := l
			if err := fn(&cur, in); err != nil {
				return err
			}
			if in, err = advance(c.Next()); err != nil {
				return err
			}
		}
		last, first = l.UID, false
		if l, lok, err = next(); err != nil {
			return err
		}
	}
	return nil
}

// Run returns one run.
func (r *ReadTx) Run(rseq uint32) (Run, bool, error) {
	v := r.b(bRuns).Get(u32key(rseq))
	if v == nil {
		return Run{}, false, nil
	}
	run, err := decodeRun(rseq, v)
	return run, err == nil, err
}

// RunByRID returns the run with the given run id, walking the runs from the
// newest.
func (r *ReadTx) RunByRID(rid string) (Run, bool, error) {
	c := r.b(bRuns).Cursor()
	for k, v := c.Last(); k != nil; k, v = c.Prev() {
		run, err := decodeRun(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return Run{}, false, err
		}
		if run.RID == rid {
			return run, true, nil
		}
	}
	return Run{}, false, nil
}

// ForEachRun walks the runs by sequence number.
func (r *ReadTx) ForEachRun(fn func(Run) error) error {
	return r.b(bRuns).ForEach(func(k, v []byte) error {
		run, err := decodeRun(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return err
		}
		return fn(run)
	})
}

// Pending returns the batch journal of one snapshot.
func (r *ReadTx) Pending(id SnapID) (Pending, bool, error) {
	v := r.b(bPend).Get(id[:])
	if v == nil {
		return Pending{}, false, nil
	}
	p, err := decodePending(id[:], v)
	return p, err == nil, err
}

// ForEachPending walks the unconfirmed batches.
func (r *ReadTx) ForEachPending(fn func(Pending) error) error {
	return r.b(bPend).ForEach(func(k, v []byte) error {
		p, err := decodePending(k, v)
		if err != nil {
			return err
		}
		return fn(p)
	})
}

// Alarm returns one alarm.
func (r *ReadTx) Alarm(id string) (Alarm, bool, error) {
	v := r.b(bAlarms).Get([]byte(id))
	if v == nil {
		return Alarm{}, false, nil
	}
	a, err := decodeAlarm([]byte(id), v)
	return a, err == nil, err
}

// ForEachAlarm walks the alarms by id.
func (r *ReadTx) ForEachAlarm(fn func(Alarm) error) error {
	return r.b(bAlarms).ForEach(func(k, v []byte) error {
		a, err := decodeAlarm(k, v)
		if err != nil {
			return err
		}
		return fn(a)
	})
}

// Unacknowledged reports whether any alarm is not acknowledged.
func (r *ReadTx) Unacknowledged() (bool, error) {
	found := false
	err := r.ForEachAlarm(func(a Alarm) error {
		if a.Acked == 0 {
			found = true
		}
		return nil
	})
	return found, err
}

// AckedSnapshot returns the acknowledged alarm (foreign-snapshot, or
// integrity for a snapshot the index does not know) that put the snapshot
// into ackedsnap, if any.
func (r *ReadTx) AckedSnapshot(id SnapID) (string, bool) {
	v := r.b(bAckedSnap).Get(id[:])
	return string(v), v != nil
}

// Plan returns one clean-up plan.
func (r *ReadTx) Plan(id string) (Plan, bool, error) {
	v := r.b(bPlans).Get([]byte(id))
	if v == nil {
		return Plan{}, false, nil
	}
	p, err := decodePlan([]byte(id), v)
	return p, err == nil, err
}

// ForEachPlan walks the plans in id order.
func (r *ReadTx) ForEachPlan(fn func(Plan) error) error {
	return r.b(bPlans).ForEach(func(k, v []byte) error {
		p, err := decodePlan(k, v)
		if err != nil {
			return err
		}
		return fn(p)
	})
}

// ForEachPlanItem walks a plan's items in key order.
func (r *ReadTx) ForEachPlanItem(id string, fn func(PlanItem) error) error {
	p := []byte(id)
	c := r.b(bPlanItem).Cursor()
	for k, v := c.Seek(p); k != nil && bytes.HasPrefix(k, p); k, v = c.Next() {
		if len(k) != len(p)+24 {
			continue
		}
		ik := k[len(p):]
		var it PlanItem
		copy(it.FGUID[:], ik[:16])
		it.UIDValidity = binary.BigEndian.Uint32(ik[16:20])
		it.UID = binary.BigEndian.Uint32(ik[20:24])
		it.GUID = string(v)
		if err := fn(it); err != nil {
			return err
		}
	}
	return nil
}

// PlanItem returns the message GUID plan id holds for the instance
// (fguid, uidv, uid), and false when the plan does not hold it.
func (r *ReadTx) PlanItem(id string, fguid GUID, uidv, uid uint32) (string, bool) {
	v := r.b(bPlanItem).Get(append([]byte(id), instKey(fguid, uidv, uid)...))
	return string(v), v != nil
}

// Grace returns the grace row, or nil.
func (r *ReadTx) Grace() (*Grace, error) {
	v := r.b(bGrace).Get(keyGraceCurrent)
	if v == nil {
		return nil, nil
	}
	g, err := decodeGrace(v)
	if err != nil {
		return nil, err
	}
	return &g, nil
}

// Journal returns the removal journal, or nil.
func (r *ReadTx) Journal() (*Journal, error) {
	v := r.b(bJournal).Get(keyJournalRemoval)
	if v == nil {
		return nil, nil
	}
	j, err := decodeJournal(v)
	if err != nil {
		return nil, err
	}
	return &j, nil
}
