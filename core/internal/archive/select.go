package archive

import (
	"errors"
	"fmt"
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
	snap     index.SnapID
	lost     bool // the content, or its snapshot, is lost
	folder   index.GUID
	received int64
	flags    uint8
}

// selection is what selectItems copied out of the index: the archive's
// meta, the source mailbox's local parts (newest last), the current name
// of every folder an item is placed in, and the items.
type selection struct {
	meta    index.Meta
	locals  []string
	folders map[index.GUID]string
	items   []item
}

// errNothingSelected is the refusal of an empty selection.
var errNothingSelected = errors.New("nothing to restore")

// selectItems reads the selection of scope from the index at path in one
// read-only transaction and closes the index before it returns, so no
// restore holds the index while it downloads (plan 3.4):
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
func selectItems(path string, sc Scope) (*selection, error) {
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
		s := &selection{meta: m, locals: append([]string{}, mb.Locals...), folders: map[index.GUID]string{}}
		folders := map[index.GUID]index.Folder{}
		if err := r.ForEachFolder(func(f index.Folder) error {
			if f.Mbx == sc.Mbx {
				folders[f.FGUID] = f
			}
			return nil
		}); err != nil {
			return err
		}
		var walk []index.GUID
		if sc.FolderGUID != "" {
			g, err := index.ParseGUID(sc.FolderGUID)
			if err != nil {
				return fmt.Errorf("folder GUID: %v", err)
			}
			if _, ok := folders[g]; !ok {
				return fmt.Errorf("folder %s is not a folder of mailbox %d of archive %s", sc.FolderGUID, sc.Mbx, m.AID)
			}
			walk = []index.GUID{g}
		} else {
			for g := range folders {
				walk = append(walk, g)
			}
			sort.Slice(walk, func(i, j int) bool { return string(walk[i][:]) < string(walk[j][:]) })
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

		var chosen []index.Instance
		newest := map[uint32]int{} // content number -> index in chosen
		for _, g := range walk {
			if err := r.ForEachFolderInstance(g, func(in index.Instance) error {
				if asAt > 0 {
					if in.AddedRseq <= asAt && (in.GoneRseq == 0 || in.GoneRseq > asAt) {
						chosen = append(chosen, in)
					}
					return nil
				}
				i, seen := newest[in.Content]
				if !seen {
					newest[in.Content] = len(chosen)
					chosen = append(chosen, in)
					return nil
				}
				if newer(in, chosen[i]) {
					chosen[i] = in
				}
				return nil
			}); err != nil {
				return err
			}
		}
		for _, in := range chosen {
			if (sc.Since > 0 && in.Received < sc.Since) || (sc.Before > 0 && in.Received >= sc.Before) {
				continue
			}
			c, ok, err := r.ContentN(in.Content)
			if err != nil {
				return err
			}
			if !ok {
				return fmt.Errorf("archive index: UID %d of folder %s names content %d, which it does not hold", in.UID, in.FGUID, in.Content)
			}
			sn, ok, err := r.SnapshotN(c.Snap)
			if err != nil {
				return err
			}
			if !ok {
				return fmt.Errorf("archive index: content %s names snapshot %d, which it does not hold", c.SHA, c.Snap)
			}
			s.items = append(s.items, item{
				sha: c.SHA, size: c.Size, snap: sn.ID, lost: c.State == index.ContentLost || sn.State == index.SnapLost,
				folder: in.FGUID, received: in.Received, flags: in.Flags,
			})
			f := folders[in.FGUID]
			s.folders[in.FGUID] = f.Name()
		}
		sel = s
		return nil
	})
	if err != nil {
		return nil, err
	}
	return sel, nil
}

// newer reports whether instance a was recorded after b: by the run that
// added it, then by its received date, then by its UID.
func newer(a, b index.Instance) bool {
	if a.AddedRseq != b.AddedRseq {
		return a.AddedRseq > b.AddedRseq
	}
	if a.Received != b.Received {
		return a.Received > b.Received
	}
	return a.UID > b.UID
}
