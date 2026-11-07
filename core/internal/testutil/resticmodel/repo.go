package resticmodel

import (
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"
)

// Repo is one repository directory:
//
//	config                 {"version":2,"id":...,"chunker_polynomial":...}
//	keys/fake              the password's SHA-256
//	snapshots/<id>         a snapshot, with its tree of nodes
//	data/<pack id>         {"blobs": {"<blob id>": "<base64>"}}; the id is the SHA-256 of the file
//	index/fake             {"<blob id>": "<pack id>"}
//	locks/<id>             {"pid":..,"exclusive":..,"time":..}
//	fake-unreadable/<id>   marks snapshot <id> unreadable (as chmod 000 would)
//	fake-tree-gone/<id>    directories of snapshot <id> whose tree is gone, one a line
type Repo struct {
	Dir string
	// Name is RESTIC_REPOSITORY as given, for messages.
	Name string
}

// Config is the repository's config file.
type Config struct {
	Version           int    `json:"version"`
	ID                string `json:"id"`
	ChunkerPolynomial string `json:"chunker_polynomial"`
}

// Node is one file, directory or symlink of a snapshot, with its absolute path.
type Node struct {
	Path       string      `json:"path"`
	Type       string      `json:"type"` // file, dir, symlink
	Mode       os.FileMode `json:"mode"`
	MTime      time.Time   `json:"mtime"`
	Size       uint64      `json:"size,omitempty"`
	Blob       string      `json:"blob,omitempty"`
	LinkTarget string      `json:"linktarget,omitempty"`
	UID        int         `json:"uid"`
	GID        int         `json:"gid"`
	Inode      uint64      `json:"inode"`
}

// Snapshot is a snapshot file. ID is not stored: it is the file's name.
type Snapshot struct {
	Time           time.Time       `json:"time"`
	Parent         string          `json:"parent,omitempty"`
	Tree           string          `json:"tree"`
	Paths          []string        `json:"paths"`
	Hostname       string          `json:"hostname"`
	Username       string          `json:"username"`
	UID            int             `json:"uid"`
	GID            int             `json:"gid"`
	Tags           []string        `json:"tags,omitempty"`
	ProgramVersion string          `json:"program_version"`
	Summary        json.RawMessage `json:"summary,omitempty"`
	Nodes          []Node          `json:"nodes"`
	ID             string          `json:"-"`
}

// shortID is restic's short id: the first 8 hex digits.
func shortID(id string) string {
	if len(id) > 8 {
		return id[:8]
	}
	return id
}

func sum(b []byte) string {
	h := sha256.Sum256(b)
	return hex.EncodeToString(h[:])
}

func (r *Repo) p(parts ...string) string { return filepath.Join(append([]string{r.Dir}, parts...)...) }

// Exists reports whether the repository has a config.
func (r *Repo) Exists() bool { _, err := os.Stat(r.p("config")); return err == nil }

// ReadConfig reads the config.
func (r *Repo) ReadConfig() (*Config, error) {
	var c Config
	if err := readJSON(r.p("config"), &c); err != nil {
		return nil, err
	}
	return &c, nil
}

// Create makes the repository with password.
func (r *Repo) Create(password string, seq uint64) (*Config, error) {
	for _, d := range []string{"keys", "snapshots", "data", "index", "locks"} {
		if err := os.MkdirAll(r.p(d), 0o700); err != nil {
			return nil, err
		}
	}
	c := &Config{Version: 2, ID: sum([]byte(fmt.Sprintf("%s\x00%d\x00%d", r.Dir, seq, time.Now().UnixNano()))), ChunkerPolynomial: "3edf29a22fa6b1"}
	if err := writeJSON(r.p("index", "fake"), map[string]string{}); err != nil {
		return nil, err
	}
	if err := os.WriteFile(r.p("keys", "fake"), []byte(sum([]byte(password))), 0o600); err != nil {
		return nil, err
	}
	return c, writeJSON(r.p("config"), c)
}

// PasswordOK reports whether password opens the repository.
func (r *Repo) PasswordOK(password string) bool {
	b, err := os.ReadFile(r.p("keys", "fake"))
	return err == nil && string(b) == sum([]byte(password))
}

// SnapshotIDs lists the snapshot files, as "list snapshots" does: from
// the directory, without reading them.
func (r *Repo) SnapshotIDs() ([]string, error) {
	ents, err := os.ReadDir(r.p("snapshots"))
	if err != nil {
		return nil, err
	}
	var out []string
	for _, e := range ents {
		if !strings.HasPrefix(e.Name(), ".") && !strings.HasSuffix(e.Name(), ".fake-tmp") {
			out = append(out, e.Name())
		}
	}
	sort.Strings(out)
	return out, nil
}

// loadError is restic's failure to load one snapshot file, with the
// stderr lines restic printed for it (snapshots --json, run of 6 Nov).
type loadError struct {
	id    string
	lines []string
	cause string
}

func (e *loadError) Error() string { return e.cause }

// LoadSnapshot reads one snapshot file.
func (r *Repo) LoadSnapshot(id string) (*Snapshot, error) {
	p := r.p("snapshots", id)
	short := "<snapshot/" + id[:min(10, len(id))] + ">"
	_, marked := os.Stat(r.p("fake-unreadable", id))
	b, err := os.ReadFile(p)
	if marked == nil && err == nil {
		err = &os.PathError{Op: "open", Path: p, Err: os.ErrPermission}
	}
	if err != nil {
		msg := err.Error()
		var pe *os.PathError
		if errors.As(err, &pe) && errors.Is(err, os.ErrPermission) {
			msg = "open " + p + ": permission denied"
		}
		line := fmt.Sprintf("Load(%s, 0, 0) failed: %s", short, msg)
		return nil, &loadError{id: id, cause: msg, lines: []string{line, line}}
	}
	var s Snapshot
	if err := json.Unmarshal(b, &s); err != nil || s.Tree == "" {
		return nil, &loadError{id: id, cause: fmt.Sprintf("LoadRaw(%s): invalid data returned", short)}
	}
	s.ID = id
	return &s, nil
}

// LoadSnapshots reads every snapshot, leaving out the ones that cannot
// be loaded, with the stderr lines restic prints for each: two
// "Load(...) failed" lines for a file it cannot read, and an "Ignoring"
// line, and exit 0 (run of 6 Nov).
func (r *Repo) LoadSnapshots() ([]*Snapshot, []string, error) {
	ids, err := r.SnapshotIDs()
	if err != nil {
		return nil, nil, err
	}
	var out []*Snapshot
	var stderr []string
	for _, id := range ids {
		s, err := r.LoadSnapshot(id)
		var le *loadError
		if errors.As(err, &le) {
			stderr = append(stderr, le.lines...)
			stderr = append(stderr, fmt.Sprintf("Ignoring %q: failed to load snapshot %s: %s", id, shortID(id), le.cause))
			continue
		}
		if err != nil {
			return nil, nil, err
		}
		out = append(out, s)
	}
	sort.SliceStable(out, func(i, j int) bool { return out[i].Time.Before(out[j].Time) })
	return out, stderr, nil
}

// GoneTrees are the directories of snapshot id whose tree blob is no
// longer in the repository ("/" is the snapshot's root tree), as after a
// restic repair packs that could not salvage it, sorted.
func (r *Repo) GoneTrees(id string) ([]string, error) {
	b, err := os.ReadFile(r.p("fake-tree-gone", id))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []string
	for _, l := range strings.Split(string(b), "\n") {
		if l != "" {
			out = append(out, l)
		}
	}
	sort.Strings(out)
	return out, nil
}

// DropTree takes the tree blob of directory dir (absolute; "/" for the
// root) of snapshot id out of the repository.
func (r *Repo) DropTree(id, dir string) error {
	gone, err := r.GoneTrees(id)
	if err != nil {
		return err
	}
	if err := os.MkdirAll(r.p("fake-tree-gone"), 0o700); err != nil {
		return err
	}
	return os.WriteFile(r.p("fake-tree-gone", id), []byte(strings.Join(append(gone, path.Clean(dir)), "\n")+"\n"), 0o600)
}

// TreeID is the id of the tree of directory dir of s: the snapshot's own
// tree for the root, a stand-in for the others.
func (s *Snapshot) TreeID(dir string) string {
	if dir == "/" {
		return s.Tree
	}
	return sum([]byte(dir + "\x00" + s.ID))
}

// SaveSnapshot writes a snapshot and returns its id.
func (r *Repo) SaveSnapshot(s *Snapshot, seq uint64) (string, error) {
	b, err := json.Marshal(s)
	if err != nil {
		return "", err
	}
	id := sum(append(b, []byte(fmt.Sprintf("\x00%d", seq))...))
	return id, writeJSON(r.p("snapshots", id), s)
}

// Index is the blob-to-pack index.
func (r *Repo) Index() (map[string]string, error) {
	ix := map[string]string{}
	if err := readJSON(r.p("index", "fake"), &ix); err != nil {
		return nil, err
	}
	return ix, nil
}

func (r *Repo) writeIndex(ix map[string]string) error { return writeJSON(r.p("index", "fake"), ix) }

// hold takes an flock on the repository's directory sub until the
// returned function is called. Fake processes that change the same files
// at once (two backups writing the index, two lockers checking the locks)
// take it around each read-modify-write, so neither loses the other's
// change.
func (r *Repo) hold(sub string) (func(), error) {
	f, err := os.Open(r.p(sub))
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		f.Close()
		return nil, err
	}
	return func() { f.Close() }, nil
}

type pack struct {
	Blobs map[string]string `json:"blobs"`
}

// PackIDs lists the pack files.
func (r *Repo) PackIDs() ([]string, error) {
	ents, err := os.ReadDir(r.p("data"))
	if err != nil {
		return nil, err
	}
	var out []string
	for _, e := range ents {
		if !strings.HasSuffix(e.Name(), ".fake-tmp") {
			out = append(out, e.Name())
		}
	}
	sort.Strings(out)
	return out, nil
}

func (r *Repo) readPack(id string) (*pack, []byte, error) {
	b, err := os.ReadFile(r.p("data", id))
	if err != nil {
		return nil, nil, err
	}
	var pk pack
	if err := json.Unmarshal(b, &pk); err != nil {
		return nil, b, fmt.Errorf("pack %s: invalid pack header", id)
	}
	return &pk, b, nil
}

// WritePack stores blobs as one new pack and adds them to the index.
func (r *Repo) WritePack(blobs map[string][]byte) (string, error) {
	if len(blobs) == 0 {
		return "", nil
	}
	pk := pack{Blobs: map[string]string{}}
	for id, b := range blobs {
		pk.Blobs[id] = base64.StdEncoding.EncodeToString(b)
	}
	b, err := json.Marshal(pk)
	if err != nil {
		return "", err
	}
	id := sum(b)
	if err := os.WriteFile(r.p("data", id), b, 0o600); err != nil {
		return "", err
	}
	release, err := r.hold("index")
	if err != nil {
		return "", err
	}
	defer release()
	ix, err := r.Index()
	if err != nil {
		return "", err
	}
	for blob := range blobs {
		ix[blob] = id
	}
	return id, r.writeIndex(ix)
}

// blobError is a blob restic could not read, in restic's words.
type blobError struct {
	pack    string
	missing bool // the pack file is gone
	path    string
	lines   []string // the "Load(...)" lines restic prints first
	msg     string
}

func (e *blobError) Error() string { return e.msg }

// ReadBlob reads a blob through the index and checks its hash.
func (r *Repo) ReadBlob(id string) ([]byte, error) {
	ix, err := r.Index()
	if err != nil {
		return nil, err
	}
	pid, ok := ix[id]
	if !ok {
		return nil, &blobError{msg: fmt.Sprintf("blob %s not found in index", id)}
	}
	pk, _, err := r.readPack(pid)
	short := "<data/" + pid[:10] + ">"
	if errors.Is(err, os.ErrNotExist) {
		p := r.p("data", pid)
		cause := "open " + p + ": no such file or directory"
		line := fmt.Sprintf("Load(%s, 0, 0) failed: %s", short, cause)
		return nil, &blobError{pack: pid, missing: true, path: p, lines: []string{line, line}, msg: fmt.Sprintf("ReadFull(%s): %s", short, cause)}
	}
	if err != nil {
		return nil, &blobError{pack: pid, msg: err.Error()}
	}
	enc, ok := pk.Blobs[id]
	b, derr := base64.StdEncoding.DecodeString(enc)
	if !ok || derr != nil || sum(b) != id {
		return nil, &blobError{pack: pid, msg: fmt.Sprintf("decrypting blob <data/%s> from pack %s failed: ciphertext verification failed", id[:8], pid)}
	}
	return b, nil
}

// HasBlob reports whether the index has the blob.
func (r *Repo) HasBlob(id string) bool {
	ix, err := r.Index()
	if err != nil {
		return false
	}
	_, ok := ix[id]
	return ok
}

// RebuildIndex rebuilds the index from the pack files, as "repair index"
// does, and returns the packs the old index named that no longer exist.
func (r *Repo) RebuildIndex() ([]string, error) {
	release, err := r.hold("index")
	if err != nil {
		return nil, err
	}
	defer release()
	old, err := r.Index()
	if err != nil {
		return nil, err
	}
	ids, err := r.PackIDs()
	if err != nil {
		return nil, err
	}
	present := map[string]bool{}
	ix := map[string]string{}
	for _, id := range ids {
		present[id] = true
		pk, _, err := r.readPack(id)
		if err != nil {
			continue
		}
		for blob := range pk.Blobs {
			ix[blob] = id
		}
	}
	gone := map[string]bool{}
	for _, pid := range old {
		if !present[pid] {
			gone[pid] = true
		}
	}
	var out []string
	for pid := range gone {
		out = append(out, pid)
	}
	sort.Strings(out)
	return out, r.writeIndex(ix)
}

// Resolve finds a snapshot by id, unique id prefix or "latest" (after
// the host, tag and path filters).
func (r *Repo) Resolve(sel string, f Filter) (*Snapshot, error) {
	if sel == "latest" {
		snaps, _, err := r.LoadSnapshots()
		if err != nil {
			return nil, err
		}
		var last *Snapshot
		for _, s := range snaps {
			if f.Match(s) {
				last = s
			}
		}
		if last == nil {
			return nil, errors.New("no snapshot found")
		}
		return last, nil
	}
	ids, err := r.SnapshotIDs()
	if err != nil {
		return nil, err
	}
	var hit []string
	for _, id := range ids {
		if strings.HasPrefix(id, sel) {
			hit = append(hit, id)
		}
	}
	if len(hit) != 1 || len(sel) < 4 {
		return nil, fmt.Errorf("invalid id %q: no matching ID found for prefix %q", sel, sel)
	}
	return r.LoadSnapshot(hit[0])
}

// Filter is restic's snapshot filter: --host (any of), --tag (any of
// the lists, each list a comma-separated set that must all be present)
// and --path (all of).
type Filter struct {
	Hosts []string
	Tags  [][]string
	Paths []string
}

// Match reports whether s passes the filter.
func (f Filter) Match(s *Snapshot) bool {
	if len(f.Hosts) > 0 {
		ok := false
		for _, h := range f.Hosts {
			ok = ok || h == s.Hostname
		}
		if !ok {
			return false
		}
	}
	if len(f.Tags) > 0 {
		ok := false
		for _, set := range f.Tags {
			all := true
			for _, t := range set {
				has := false
				for _, st := range s.Tags {
					has = has || st == t
				}
				all = all && has
			}
			ok = ok || all
		}
		if !ok {
			return false
		}
	}
	for _, p := range f.Paths {
		has := false
		for _, sp := range s.Paths {
			has = has || path.Clean(p) == sp
		}
		if !has {
			return false
		}
	}
	return true
}

// Lock is a lock file.
type Lock struct {
	PID       int       `json:"pid"`
	Exclusive bool      `json:"exclusive"`
	Time      time.Time `json:"time"`
	Hostname  string    `json:"hostname"`
	Username  string    `json:"username"`
	UID       int       `json:"uid"`
	GID       int       `json:"gid"`
}

// Locks lists the lock files by id.
func (r *Repo) Locks() (map[string]Lock, error) {
	ents, err := os.ReadDir(r.p("locks"))
	if err != nil {
		return nil, err
	}
	out := map[string]Lock{}
	for _, e := range ents {
		var l Lock
		if readJSON(r.p("locks", e.Name()), &l) == nil {
			out[e.Name()] = l
		}
	}
	return out, nil
}

// TryLock adds l as a lock unless a lock in its way is there (any lock
// for an exclusive one, an exclusive one for any), which it returns with
// its id instead, as restic's lock does. The check and the add are one
// step under the flock of locks/, as restic's create-then-check is.
func (r *Repo) TryLock(l Lock, seq uint64) (string, *Lock, string, error) {
	release, err := r.hold("locks")
	if err != nil {
		return "", nil, "", err
	}
	defer release()
	locks, err := r.Locks()
	if err != nil {
		return "", nil, "", err
	}
	ids := make([]string, 0, len(locks))
	for id := range locks {
		ids = append(ids, id)
	}
	sort.Strings(ids)
	for _, id := range ids {
		if b := locks[id]; b.Exclusive || l.Exclusive {
			return "", &b, id, nil
		}
	}
	id, err := r.AddLock(l, seq)
	return id, nil, "", err
}

// AddLock writes a lock whatever else holds the repository, and returns
// its id.
func (r *Repo) AddLock(l Lock, seq uint64) (string, error) {
	id := sum([]byte(fmt.Sprintf("%d\x00%d\x00%d", l.PID, seq, time.Now().UnixNano())))
	return id, writeJSON(r.p("locks", id), l)
}

// RemoveLock removes a lock.
func (r *Repo) RemoveLock(id string) { os.Remove(r.p("locks", id)) }

// Stale reports whether restic's unlock removes the lock: its process is
// gone, or it is older than 30 minutes.
func (l Lock) Stale() bool {
	if time.Since(l.Time) > 30*time.Minute {
		return true
	}
	p, err := os.FindProcess(l.PID)
	if err != nil {
		return true
	}
	return p.Signal(syscallZero) != nil
}
