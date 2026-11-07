package archive

import (
	"fmt"
	"sort"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

// PointFolder is one folder of an archived mailbox: its GUID (what the
// panel sends back), every name it had (newest last, UTF-8), the distinct
// messages a restore of it brings back, and whether it still exists.
type PointFolder struct {
	GUID     string   `json:"guid"`
	Names    []string `json:"names"`
	Messages int      `json:"messages"`
	Live     bool     `json:"live"`
}

// PointRun is a run a restore can go back to (--as-at).
type PointRun struct {
	Run  string `json:"run"`
	Time string `json:"time"`
}

// Points is what archive-points prints: what a restore of one archived
// mailbox can select (contract 4.3).
type Points struct {
	Archive string        `json:"archive"`
	Mbx     uint32        `json:"mbx"`
	Logins  []string      `json:"logins"`
	Folders []PointFolder `json:"folders"`
	Runs    []PointRun    `json:"runs"`
}

// The runs archive-points lists: the newest PointsNewest that changed the
// mailbox, then the last of each earlier month.
const PointsNewest = 400

// ArchivePoints lists the folders and the runs of mailbox mbx of archive
// aid, from the index read-only.
func ArchivePoints(p Paths, aid string, mbx uint32) (Points, error) {
	out := Points{Archive: aid, Mbx: mbx, Logins: []string{}, Folders: []PointFolder{}, Runs: []PointRun{}}
	err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		mb, ok, err := r.Mailbox(mbx)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("archive %s has no mailbox %d", aid, mbx)
		}
		for _, l := range mb.Locals {
			out.Logins = append(out.Logins, l+"@"+m.DomainName)
		}
		changed := map[uint32]bool{}
		if err := r.ForEachFolder(func(f index.Folder) error {
			if f.Mbx != mbx {
				return nil
			}
			contents := map[uint32]bool{}
			if err := r.ForEachFolderInstance(f.FGUID, func(in index.Instance) error {
				contents[in.Content] = true
				changed[in.AddedRseq] = true
				if in.GoneRseq != 0 {
					changed[in.GoneRseq] = true
				}
				return nil
			}); err != nil {
				return err
			}
			out.Folders = append(out.Folders, PointFolder{GUID: f.FGUID.String(), Names: append([]string{}, f.Names...),
				Messages: len(contents), Live: f.Alive})
			return nil
		}); err != nil {
			return err
		}
		var runs []index.Run
		if err := r.ForEachRun(func(run index.Run) error {
			if changed[run.Rseq] {
				runs = append(runs, run)
			}
			return nil
		}); err != nil {
			return err
		}
		out.Runs = pointRuns(runs)
		return nil
	})
	if err != nil {
		return Points{}, err
	}
	sort.Slice(out.Folders, func(i, j int) bool {
		a, b := out.Folders[i], out.Folders[j]
		if an, bn := lastName(a.Names), lastName(b.Names); an != bn {
			return an < bn
		}
		return a.GUID < b.GUID
	})
	return out, nil
}

// pointRuns keeps, newest first, the newest PointsNewest runs and then the
// last run of each earlier month. runs are in sequence order.
func pointRuns(runs []index.Run) []PointRun {
	out := []PointRun{}
	month := ""
	for i := len(runs) - 1; i >= 0; i-- {
		run := runs[i]
		at := run.End
		if at == 0 {
			at = run.Start
		}
		t := time.Unix(at, 0).UTC()
		if len(out) >= PointsNewest {
			if m := t.Format("2006-01"); m == month {
				continue
			} else {
				month = m
			}
		} else {
			month = t.Format("2006-01")
		}
		out = append(out, PointRun{Run: run.RID, Time: t.Format(time.RFC3339)})
	}
	return out
}

func lastName(names []string) string {
	if len(names) == 0 {
		return ""
	}
	return names[len(names)-1]
}
