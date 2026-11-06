package resticmodel

import (
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
)

// backup stores the given paths as one snapshot (backup --json, the
// only form the runner uses). Each file's content is one blob, named by
// its SHA-256; the blobs new to the repository go into one new pack. A
// path that does not exist is skipped with restic's message; a file that
// cannot be read is reported as a JSON "error" item on stderr, the
// snapshot is still saved, and restic exits 3 with an "exit_error" item
// (run of 6 Nov). --dry-run prints a summary with "dry_run": true and
// saves nothing.
func (c *call) backup() error {
	if !c.json {
		return notModelled("restic backup without --json")
	}
	if len(c.pos) == 0 {
		return quit(exitFatal, "Fatal: nothing to backup, please specify source files/dirs")
	}
	var excludes []pattern
	for _, e := range c.all("--exclude", "-e") {
		if pt, ok := parsePattern(e); ok {
			excludes = append(excludes, pt)
		}
	}
	if err := c.lock(false); err != nil {
		return err
	}
	start := c.m.now()
	fmt.Fprintln(c.out, `{"message_type":"status","percent_done":0,"total_files":0,"files_done":0,"total_bytes":0,"bytes_done":0}`)
	var paths []string
	for _, p := range c.pos {
		abs, err := filepath.Abs(p)
		if err != nil {
			return err
		}
		if _, err := os.Lstat(abs); err != nil {
			fmt.Fprintf(c.errw, "%s does not exist, skipping\n", p)
			continue
		}
		paths = append(paths, abs)
	}
	if len(paths) == 0 {
		return quit(exitFatal, exitErrorJSON(exitFatal, "Fatal: all source directories/files do not exist"))
	}
	sort.Strings(paths)
	host := c.one("--host", "-H")
	if host == "" {
		host = c.m.Hostname
	}
	snaps, _, err := c.repo.LoadSnapshots()
	if err != nil {
		return err
	}
	var parent *Snapshot
	for _, s := range snaps {
		if s.Hostname == host && strings.Join(s.Paths, "\x00") == strings.Join(paths, "\x00") {
			parent = s
		}
	}
	old := map[string]Node{}
	if parent != nil {
		for _, n := range parent.Nodes {
			old[n.Path] = n
		}
	}
	nodes := map[string]Node{}
	newBlobs := map[string][]byte{}
	var readErrors int
	var filesProcessed, bytesProcessed uint64
	addDir := func(p string) {
		if _, ok := nodes[p]; ok {
			return
		}
		st, err := os.Lstat(p)
		if err != nil {
			return
		}
		nodes[p] = nodeOf(p, st, "dir")
	}
	for _, root := range paths {
		for d := path.Dir(root); ; d = path.Dir(d) {
			addDir(d)
			if d == "/" {
				break
			}
		}
		err := filepath.WalkDir(root, func(p string, e fs.DirEntry, err error) error {
			if err != nil {
				c.itemError(p, err)
				readErrors++
				if e != nil && e.IsDir() {
					return fs.SkipDir
				}
				return nil
			}
			for _, ex := range excludes {
				if ex.matches(p) {
					if e.IsDir() {
						return fs.SkipDir
					}
					return nil
				}
			}
			st, err := os.Lstat(p)
			if err != nil {
				c.itemError(p, err)
				readErrors++
				return nil
			}
			switch {
			case st.IsDir():
				nodes[p] = nodeOf(p, st, "dir")
			case st.Mode()&fs.ModeSymlink != 0:
				n := nodeOf(p, st, "symlink")
				n.LinkTarget, _ = os.Readlink(p)
				nodes[p] = n
			case st.Mode().IsRegular():
				b, err := os.ReadFile(p)
				if err != nil {
					c.itemError(p, err)
					readErrors++
					return nil
				}
				n := nodeOf(p, st, "file")
				n.Size = uint64(len(b))
				n.Blob = sum(b)
				if !c.repo.HasBlob(n.Blob) {
					newBlobs[n.Blob] = b
					// A file unchanged since the parent snapshot whose blob the
					// index lost (after "repair index"): restic reports it,
					// stores it again and exits 3 (run of 6 Nov).
					if o, ok := old[p]; ok && o.Type == "file" && o.Blob == n.Blob && o.MTime.Equal(n.MTime) && o.Inode == n.Inode {
						c.itemError(p, errors.New("parts of "+p+" not found in the repository index; storing the file again"))
						readErrors++
					}
				}
				nodes[p] = n
				filesProcessed++
				bytesProcessed += n.Size
			default:
				return nil // devices, sockets, fifos: not in Relical's trees
			}
			return nil
		})
		if err != nil {
			return err
		}
	}
	list := make([]Node, 0, len(nodes))
	for _, n := range nodes {
		list = append(list, n)
	}
	sort.Slice(list, func(i, j int) bool { return list[i].Path < list[j].Path })
	var tags []string
	for _, t := range c.all("--tag") {
		for _, part := range strings.Split(t, ",") {
			if part != "" {
				tags = append(tags, part)
			}
		}
	}
	var dataAdded uint64
	for _, b := range newBlobs {
		dataAdded += uint64(len(b))
	}
	sm := summary{DataBlobs: len(newBlobs), DataAdded: dataAdded, DataAddedPacked: dataAdded, TotalFilesProcessed: filesProcessed, TotalBytesProcessed: bytesProcessed}
	for _, n := range list {
		o, had := old[n.Path]
		switch {
		case n.Type == "dir" && !had:
			sm.DirsNew++
		case n.Type == "dir" && !o.MTime.Equal(n.MTime):
			sm.DirsChanged++
		case n.Type == "dir":
			sm.DirsUnmodified++
		case n.Type == "file" && !had:
			sm.FilesNew++
		case n.Type == "file" && (o.Blob != n.Blob || !o.MTime.Equal(n.MTime)):
			sm.FilesChanged++
		case n.Type == "file":
			sm.FilesUnmodified++
		}
	}
	end := c.m.now()
	if !end.After(start) {
		end = start.Add(time.Millisecond)
	}
	sm.BackupStart, sm.BackupEnd = start, end
	sm.TotalDuration = end.Sub(start).Seconds()
	u := currentUser()
	s := &Snapshot{Time: start, Paths: paths, Hostname: host, Username: u.name, UID: u.uid, GID: u.gid, Tags: tags, ProgramVersion: "restic 0.19.1", Nodes: list}
	if parent != nil {
		s.Parent = parent.ID
	}
	tb, _ := json.Marshal(list)
	s.Tree = sum(tb)
	inSnap, _ := json.Marshal(sm.snapshotPart())
	s.Summary = inSnap
	seq, err := nextSeq(c.root)
	if err != nil {
		return err
	}
	dry := c.has("--dry-run") || c.has("-n")
	var id string
	if dry {
		sb, _ := json.Marshal(s)
		id = sum(append(sb, []byte(fmt.Sprintf("\x00dry\x00%d", seq))...))
	} else {
		if _, err := c.repo.WritePack(newBlobs); err != nil {
			return err
		}
		if id, err = c.repo.SaveSnapshot(s, seq); err != nil {
			return err
		}
	}
	out := sm.output(id, dry)
	b, _ := json.Marshal(out)
	fmt.Fprintln(c.out, string(b))
	if readErrors > 0 {
		return quit(exitPartial, exitErrorJSON(exitPartial, "Warning: at least one source file could not be read"))
	}
	return nil
}

// itemError prints restic's JSON error item for a file it could not read.
func (c *call) itemError(p string, err error) {
	msg := err.Error()
	if errors.Is(err, fs.ErrPermission) {
		msg = "open " + p + ": permission denied"
	}
	type errMsg struct {
		Message string `json:"message"`
	}
	b, _ := json.Marshal(struct {
		MessageType string `json:"message_type"`
		Error       errMsg `json:"error"`
		During      string `json:"during"`
		Item        string `json:"item"`
	}{"error", errMsg{msg}, "archival", p})
	fmt.Fprintln(c.errw, string(b))
}

func nodeOf(p string, st fs.FileInfo, typ string) Node {
	n := Node{Path: p, Type: typ, Mode: st.Mode(), MTime: st.ModTime()}
	if sys, ok := st.Sys().(*syscall.Stat_t); ok {
		n.UID, n.GID, n.Inode = int(sys.Uid), int(sys.Gid), sys.Ino
	}
	return n
}

type summary struct {
	FilesNew, FilesChanged, FilesUnmodified  int
	DirsNew, DirsChanged, DirsUnmodified     int
	DataBlobs                                int
	DataAdded, DataAddedPacked               uint64
	TotalFilesProcessed, TotalBytesProcessed uint64
	TotalDuration                            float64
	BackupStart, BackupEnd                   time.Time
}

func (s summary) snapshotPart() map[string]any {
	return map[string]any{
		"backup_start": s.BackupStart, "backup_end": s.BackupEnd, "files_new": s.FilesNew, "files_changed": s.FilesChanged,
		"files_unmodified": s.FilesUnmodified, "dirs_new": s.DirsNew, "dirs_changed": s.DirsChanged, "dirs_unmodified": s.DirsUnmodified,
		"data_blobs": s.DataBlobs, "tree_blobs": 0, "data_added": s.DataAdded, "data_added_packed": s.DataAddedPacked,
		"total_files_processed": s.TotalFilesProcessed, "total_bytes_processed": s.TotalBytesProcessed,
	}
}

func (s summary) output(id string, dry bool) map[string]any {
	m := s.snapshotPart()
	m["message_type"] = "summary"
	m["total_duration"] = s.TotalDuration
	m["snapshot_id"] = id
	if dry {
		m["dry_run"] = true
	}
	return m
}
