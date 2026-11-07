package archive

import (
	"bufio"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"os"
	"slices"
	"sort"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

// Scope is what a restore of archived mail selects from one archived
// mailbox (plan 5.5 step 2): everything, one folder by its GUID, or the
// mailbox as it was after one run; then optionally by received date.
type Scope struct {
	Mbx        uint32
	FolderGUID string // 32 hex digits; empty for every folder
	AsAt       string // a run id; empty for everything ever archived
	// Since and Before, unix seconds, keep the messages received at or
	// after Since and before Before; 0 is no bound.
	Since, Before int64
}

// item is one message of a selection: a content (by SHA-256), the
// snapshot that holds it, and the folder, received date and flags it is
// restored with.
type item struct {
	sha      index.SHA
	size     uint64
	snap     uint32 // the snapshot's number in the index (selection.snaps)
	lost     bool   // the content, or its snapshot, is lost
	folder   index.GUID
	received int64
	flags    uint8
}

// snapRef is a snapshot an item of the selection is held by.
type snapRef struct {
	id   index.SnapID
	lost bool
}

// selection is what selectItems copied out of the index: the archive's
// meta, the source mailbox's local parts (newest last), the current name
// of every folder an item is placed in, the snapshots that hold the
// items, how many items there are and their bytes. The items themselves
// are in the selection file (plan 3.4: a restore copies its whole
// selection list to a file in its stage), grouped by snapshot, so a
// restore holds one snapshot's items in memory at a time.
type selection struct {
	meta    index.Meta
	locals  []string
	folders map[index.GUID]string
	snaps   map[uint32]snapRef
	count   int
	bytes   uint64
	file    string
	// folderOf maps a record's folder number to the folder's GUID.
	folderOf []index.GUID
}

// errNothingSelected is the refusal of an empty selection.
var errNothingSelected = errors.New("nothing to restore")

// candidate is one instance while the selection is made: 32 bytes, so a
// mailbox of a million messages is selected in tens of megabytes.
type candidate struct {
	content  uint32
	added    uint32
	uid      uint32
	folder   uint32 // number in selection.folderOf
	snap     uint32 // the content's snapshot, once resolved
	received int64
	flags    uint8
	lost     bool // the content is lost
}

// selectItems reads the selection of scope from the index at path in one
// read-only transaction, writes it to the new file file and closes the
// index before it returns, so no restore holds the index while it
// downloads (plan 3.4):
//
//   - everything: every distinct content ever recorded for the mailbox,
//     once, in the folder of its newest instance;
//   - a folder: every distinct content ever in that folder (any of its
//     names, any UIDVALIDITY), once;
//   - as after run R: exactly the instances added in R or before and not
//     gone by R, each in its folder, so a content the mailbox held twice
//     comes back twice;
//
// then the received-date filter. The index keeps a message's last flags,
// not their history, so every mode restores the last flags recorded.
func selectItems(path string, sc Scope, file string) (*selection, error) {
	var sel *selection
	err := index.Read(path, func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		mb, ok, err := r.Mailbox(sc.Mbx)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("archive %s has no mailbox %d", m.AID, sc.Mbx)
		}
		s := &selection{meta: m, locals: append([]string{}, mb.Locals...), folders: map[index.GUID]string{},
			snaps: map[uint32]snapRef{}, file: file}
		folders := map[index.GUID]index.Folder{}
		if err := r.ForEachFolder(func(f index.Folder) error {
			if f.Mbx == sc.Mbx {
				folders[f.FGUID] = f
			}
			return nil
		}); err != nil {
			return err
		}
		if sc.FolderGUID != "" {
			g, err := index.ParseGUID(sc.FolderGUID)
			if err != nil {
				return fmt.Errorf("folder GUID: %v", err)
			}
			if _, ok := folders[g]; !ok {
				return fmt.Errorf("folder %s is not a folder of mailbox %d of archive %s", sc.FolderGUID, sc.Mbx, m.AID)
			}
			s.folderOf = []index.GUID{g}
		} else {
			for g := range folders {
				s.folderOf = append(s.folderOf, g)
			}
			sort.Slice(s.folderOf, func(i, j int) bool { return string(s.folderOf[i][:]) < string(s.folderOf[j][:]) })
		}
		var asAt uint32
		if sc.AsAt != "" {
			run, ok, err := r.RunByRID(sc.AsAt)
			if err != nil {
				return err
			}
			if !ok {
				return fmt.Errorf("run %s is not a run of archive %s", sc.AsAt, m.AID)
			}
			asAt = run.Rseq
		}

		// Counted first, so the candidates are one allocation of their
		// final size, never a slice grown by copying.
		total := 0
		for _, g := range s.folderOf {
			total += r.CountFolderInstances(g)
		}
		cands := make([]candidate, 0, total)
		for n, g := range s.folderOf {
			if err := r.ForEachFolderInstance(g, func(in index.Instance) error {
				if asAt > 0 && (in.AddedRseq > asAt || (in.GoneRseq != 0 && in.GoneRseq <= asAt)) {
					return nil
				}
				cands = append(cands, candidate{content: in.Content, added: in.AddedRseq, uid: in.UID, folder: uint32(n),
					received: in.Received, flags: in.Flags})
				return nil
			}); err != nil {
				return err
			}
		}
		if asAt == 0 {
			cands = newestPerContent(cands)
		}
		kept := cands[:0]
		for _, c := range cands {
			if (sc.Since > 0 && c.received < sc.Since) || (sc.Before > 0 && c.received >= sc.Before) {
				continue
			}
			kept = append(kept, c)
		}
		cands = kept
		// Each content's snapshot, then the items grouped by snapshot.
		for i := range cands {
			c, err := content(r, cands[i].content)
			if err != nil {
				return err
			}
			cands[i].snap, cands[i].lost = c.Snap, c.State == index.ContentLost
			if _, ok := s.snaps[c.Snap]; !ok {
				sn, ok, err := r.SnapshotN(c.Snap)
				if err != nil {
					return err
				}
				if !ok {
					return fmt.Errorf("archive index: content %s names snapshot %d, which it does not hold", c.SHA, c.Snap)
				}
				s.snaps[c.Snap] = snapRef{id: sn.ID, lost: sn.State == index.SnapLost}
			}
		}
		slices.SortFunc(cands, func(a, b candidate) int {
			switch {
			case a.snap != b.snap:
				return cmpU32(a.snap, b.snap)
			case a.content != b.content:
				return cmpU32(a.content, b.content)
			}
			return cmpU32(a.folder, b.folder)
		})
		w, err := createSelection(file)
		if err != nil {
			return err
		}
		for _, cd := range cands {
			c, err := content(r, cd.content)
			if err != nil {
				w.abort()
				return err
			}
			it := item{sha: c.SHA, size: c.Size, snap: cd.snap, lost: cd.lost || s.snaps[cd.snap].lost,
				folder: s.folderOf[cd.folder], received: cd.received, flags: cd.flags}
			if err := w.write(it, cd.folder); err != nil {
				w.abort()
				return err
			}
			s.count++
			s.bytes += it.size
			if _, ok := s.folders[it.folder]; !ok {
				f := folders[it.folder]
				s.folders[it.folder] = f.Name()
			}
		}
		if err := w.close(); err != nil {
			return err
		}
		sel = s
		return nil
	})
	if err != nil {
		return nil, err
	}
	return sel, nil
}

func cmpU32(a, b uint32) int {
	switch {
	case a < b:
		return -1
	case a > b:
		return 1
	}
	return 0
}

// content reads content n, which an instance names.
func content(r *index.ReadTx, n uint32) (index.Content, error) {
	c, ok, err := r.ContentN(n)
	if err != nil {
		return index.Content{}, err
	}
	if !ok {
		return index.Content{}, fmt.Errorf("archive index: an instance names content %d, which it does not hold", n)
	}
	return c, nil
}

// newestPerContent keeps one candidate per content: its newest instance,
// by the run that added it, then by its received date, then by its UID;
// the first folder walked on a tie. It sorts in place.
func newestPerContent(cands []candidate) []candidate {
	slices.SortFunc(cands, func(a, b candidate) int {
		switch {
		case a.content != b.content:
			return cmpU32(a.content, b.content)
		case a.added != b.added:
			return cmpU32(b.added, a.added)
		case a.received != b.received:
			if a.received > b.received {
				return -1
			}
			return 1
		case a.uid != b.uid:
			return cmpU32(b.uid, a.uid)
		}
		return cmpU32(a.folder, b.folder)
	})
	out := cands[:0]
	for i, c := range cands {
		if i == 0 || c.content != cands[i-1].content {
			out = append(out, c)
		}
	}
	return out
}

// recordSize is one item in the selection file: sha 32, size 8, snapshot
// number 4, folder number 4, received 8, flags 1, lost 1, padding 6.
const recordSize = 64

type selectionWriter struct {
	f   *os.File
	b   *bufio.Writer
	buf [recordSize]byte
}

func createSelection(file string) (*selectionWriter, error) {
	f, err := os.OpenFile(file, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return nil, err
	}
	return &selectionWriter{f: f, b: bufio.NewWriterSize(f, 1<<16)}, nil
}

func (w *selectionWriter) write(it item, folder uint32) error {
	b := w.buf[:]
	copy(b[0:32], it.sha[:])
	binary.BigEndian.PutUint64(b[32:40], it.size)
	binary.BigEndian.PutUint32(b[40:44], it.snap)
	binary.BigEndian.PutUint32(b[44:48], folder)
	binary.BigEndian.PutUint64(b[48:56], uint64(it.received))
	b[56] = it.flags
	b[57] = 0
	if it.lost {
		b[57] = 1
	}
	_, err := w.b.Write(b)
	return err
}

func (w *selectionWriter) close() error {
	if err := w.b.Flush(); err != nil {
		w.f.Close()
		return err
	}
	return w.f.Close()
}

func (w *selectionWriter) abort() { w.f.Close() }

// eachGroup reads the selection file back one snapshot at a time: fn gets
// the snapshot's number and its items, in the order written, with the
// position of the group's first item in the file.
func (s *selection) eachGroup(fn func(snap uint32, first int, items []item) error) error {
	f, err := os.Open(s.file)
	if err != nil {
		return err
	}
	defer f.Close()
	rd := bufio.NewReaderSize(f, 1<<16)
	var buf [recordSize]byte
	var group []item
	first, n := 0, 0
	for {
		if _, err := io.ReadFull(rd, buf[:]); err != nil {
			if errors.Is(err, io.EOF) {
				break
			}
			return fmt.Errorf("the selection file: %w", err)
		}
		b := buf[:]
		fn32 := binary.BigEndian.Uint32(b[44:48])
		if int(fn32) >= len(s.folderOf) {
			return fmt.Errorf("the selection file: item %d names folder %d of %d", n, fn32, len(s.folderOf))
		}
		var it item
		copy(it.sha[:], b[0:32])
		it.size = binary.BigEndian.Uint64(b[32:40])
		it.snap = binary.BigEndian.Uint32(b[40:44])
		it.folder = s.folderOf[fn32]
		it.received = int64(binary.BigEndian.Uint64(b[48:56]))
		it.flags = b[56]
		it.lost = b[57] == 1
		if len(group) > 0 && group[0].snap != it.snap {
			if err := fn(group[0].snap, first, group); err != nil {
				return err
			}
			first, group = n, group[:0]
		}
		group = append(group, it)
		n++
	}
	if n != s.count {
		return fmt.Errorf("the selection file holds %d items, not %d", n, s.count)
	}
	if len(group) > 0 {
		return fn(group[0].snap, first, group)
	}
	return nil
}
