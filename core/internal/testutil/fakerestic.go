package testutil

import (
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// Restic is the stateful fake restic (plan 9.1): repositories that really
// hold what was backed up, so that dump, restore, ls and find read it back
// and a test can damage a repository the ways a destination fails. The
// shell fake of FakeRestic stays for the tests that steer restic's
// answers through FAKE_* variables.
type Restic struct {
	t testing.TB
	// Root holds model.json, calls.jsonl and the repositories named by a
	// RESTIC_REPOSITORY that is not an absolute path.
	Root string
	Bin  string
}

// NewRestic is a fake restic with no repositories.
func NewRestic(t testing.TB) *Restic {
	t.Helper()
	bin := fakeBin(t, "restic")
	root := filepath.Join(t.TempDir(), "restic")
	if err := resticmodel.Init(root); err != nil {
		t.Fatal(err)
	}
	return &Restic{t: t, Root: root, Bin: bin}
}

// Env is the environment the fake needs; put it into the runner's Env.
func (r *Restic) Env() map[string]string { return map[string]string{"FAKERESTIC_ROOT": r.Root} }

// Repo is the repository RESTIC_REPOSITORY=name names.
func (r *Restic) Repo(name string) *resticmodel.Repo {
	dir := name
	if !filepath.IsAbs(dir) {
		dir = filepath.Join(r.Root, "repos", url.PathEscape(name))
	}
	return &resticmodel.Repo{Dir: dir, Name: name}
}

func (r *Restic) edit(fn func(m *resticmodel.Model)) {
	r.t.Helper()
	if err := resticmodel.Edit(r.Root, fn); err != nil {
		r.t.Fatal(err)
	}
}

// Snapshots reads the repository's loadable snapshots, oldest first.
func (r *Restic) Snapshots(repo string) []*resticmodel.Snapshot {
	r.t.Helper()
	snaps, _, err := r.Repo(repo).LoadSnapshots()
	if err != nil {
		r.t.Fatal(err)
	}
	return snaps
}

// SnapshotIDs lists the snapshot files, readable or not.
func (r *Restic) SnapshotIDs(repo string) []string {
	r.t.Helper()
	ids, err := r.Repo(repo).SnapshotIDs()
	if err != nil {
		r.t.Fatal(err)
	}
	return ids
}

// MakeUnreadable makes a snapshot file unreadable (restic: "permission
// denied"); MakeReadable undoes it.
func (r *Restic) MakeUnreadable(repo, id string) {
	r.t.Helper()
	dir := filepath.Join(r.Repo(repo).Dir, "fake-unreadable")
	if err := os.MkdirAll(dir, 0o700); err != nil {
		r.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, id), nil, 0o600); err != nil {
		r.t.Fatal(err)
	}
}

// MakeReadable undoes MakeUnreadable.
func (r *Restic) MakeReadable(repo, id string) {
	r.t.Helper()
	if err := os.Remove(filepath.Join(r.Repo(repo).Dir, "fake-unreadable", id)); err != nil {
		r.t.Fatal(err)
	}
}

// DropTree takes the tree blob of directory dir (absolute; "/" for the
// root) of a snapshot out of the repository, as restic repair packs does
// with a tree it cannot salvage: restic then stops wherever it needs that
// tree with "id <tree> not found in repository".
func (r *Restic) DropTree(repo, snapshot, dir string) {
	r.t.Helper()
	if err := r.Repo(repo).DropTree(snapshot, dir); err != nil {
		r.t.Fatal(err)
	}
}

// CorruptSnapshot overwrites a snapshot file with bytes restic cannot decode.
func (r *Restic) CorruptSnapshot(repo, id string) {
	r.t.Helper()
	if err := os.WriteFile(filepath.Join(r.Repo(repo).Dir, "snapshots", id), []byte("garbage"), 0o600); err != nil {
		r.t.Fatal(err)
	}
}

// DropSnapshot removes a snapshot file, as a destination rolled back to
// an older state would.
func (r *Restic) DropSnapshot(repo, id string) {
	r.t.Helper()
	if err := os.Remove(filepath.Join(r.Repo(repo).Dir, "snapshots", id)); err != nil {
		r.t.Fatal(err)
	}
}

// node is the node of path in a snapshot.
func (r *Restic) node(repo, snapshot, path string) resticmodel.Node {
	r.t.Helper()
	s, err := r.Repo(repo).LoadSnapshot(snapshot)
	if err != nil {
		r.t.Fatal(err)
	}
	for _, n := range s.Nodes {
		if n.Path == path {
			return n
		}
	}
	r.t.Fatalf("snapshot %s has no %s", snapshot, path)
	return resticmodel.Node{}
}

// BlobOf is the blob holding the file at path in a snapshot.
func (r *Restic) BlobOf(repo, snapshot, path string) string {
	r.t.Helper()
	n := r.node(repo, snapshot, path)
	if n.Blob == "" {
		r.t.Fatalf("%s in snapshot %s is not a file with content", path, snapshot)
	}
	return n.Blob
}

// PackOf is the pack holding the file at path in a snapshot.
func (r *Restic) PackOf(repo, snapshot, path string) string {
	r.t.Helper()
	ix, err := r.Repo(repo).Index()
	if err != nil {
		r.t.Fatal(err)
	}
	p, ok := ix[r.BlobOf(repo, snapshot, path)]
	if !ok {
		r.t.Fatalf("the index has no pack for %s of snapshot %s", path, snapshot)
	}
	return p
}

// DropPack deletes a pack file; the index still names it.
func (r *Restic) DropPack(repo, pack string) {
	r.t.Helper()
	if err := os.Remove(filepath.Join(r.Repo(repo).Dir, "data", pack)); err != nil {
		r.t.Fatal(err)
	}
}

// CorruptBlob damages one blob inside its pack: reading it fails as a
// failed decryption does, and the pack's other blobs stay intact (repair
// packs salvages them).
func (r *Restic) CorruptBlob(repo, blob string) {
	r.t.Helper()
	ix, err := r.Repo(repo).Index()
	if err != nil {
		r.t.Fatal(err)
	}
	p := filepath.Join(r.Repo(repo).Dir, "data", ix[blob])
	b, err := os.ReadFile(p)
	if err != nil {
		r.t.Fatal(err)
	}
	var pk struct {
		Blobs map[string]string `json:"blobs"`
	}
	if err := json.Unmarshal(b, &pk); err != nil {
		r.t.Fatal(err)
	}
	raw, err := base64.StdEncoding.DecodeString(pk.Blobs[blob])
	if err != nil {
		r.t.Fatal(err)
	}
	pk.Blobs[blob] = base64.StdEncoding.EncodeToString(append(raw, 'X'))
	out, err := json.Marshal(pk)
	if err != nil {
		r.t.Fatal(err)
	}
	if err := os.WriteFile(p, out, 0o600); err != nil {
		r.t.Fatal(err)
	}
}

// ReplaceFile makes the file at path of a snapshot hold content instead
// of what was backed up: restic still reads it without an error, so only
// a read-back that hashes the bytes sees the change.
func (r *Restic) ReplaceFile(repo, snapshot, path string, content []byte) {
	r.t.Helper()
	rp := r.Repo(repo)
	s, err := rp.LoadSnapshot(snapshot)
	if err != nil {
		r.t.Fatal(err)
	}
	h := sha256.Sum256(content)
	blob := hex.EncodeToString(h[:])
	if _, err := rp.WritePack(map[string][]byte{blob: content}); err != nil {
		r.t.Fatal(err)
	}
	found := false
	for i := range s.Nodes {
		if s.Nodes[i].Path == path && s.Nodes[i].Type == "file" {
			s.Nodes[i].Blob, s.Nodes[i].Size, found = blob, uint64(len(content)), true
		}
	}
	if !found {
		r.t.Fatalf("snapshot %s has no file %s", snapshot, path)
	}
	b, err := json.Marshal(s)
	if err != nil {
		r.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(rp.Dir, "snapshots", snapshot), b, 0o600); err != nil {
		r.t.Fatal(err)
	}
}

// RemoveFile takes the file at path out of a snapshot, as a destination
// that lost it would: restic lists and dumps the snapshot without it and
// names no error.
func (r *Restic) RemoveFile(repo, snapshot, path string) {
	r.t.Helper()
	rp := r.Repo(repo)
	s, err := rp.LoadSnapshot(snapshot)
	if err != nil {
		r.t.Fatal(err)
	}
	kept := s.Nodes[:0]
	found := false
	for _, n := range s.Nodes {
		if n.Path == path && n.Type == "file" {
			found = true
			continue
		}
		kept = append(kept, n)
	}
	if !found {
		r.t.Fatalf("snapshot %s has no file %s", snapshot, path)
	}
	s.Nodes = kept
	b, err := json.Marshal(s)
	if err != nil {
		r.t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(rp.Dir, "snapshots", snapshot), b, 0o600); err != nil {
		r.t.Fatal(err)
	}
}

// HoldLock takes a lock on the repository as another restic process
// would, until release is called (or the test ends).
func (r *Restic) HoldLock(repo string, exclusive bool) (release func()) {
	r.t.Helper()
	rp := r.Repo(repo)
	id, err := rp.AddLock(resticmodel.Lock{PID: os.Getpid(), Exclusive: exclusive, Time: time.Now(), Hostname: "otherhost", Username: "root"}, uint64(time.Now().UnixNano()))
	if err != nil {
		r.t.Fatal(err)
	}
	done := false
	release = func() {
		if !done {
			rp.RemoveLock(id)
			done = true
		}
	}
	r.t.Cleanup(release)
	return release
}

// Locks counts the lock files of the repository.
func (r *Restic) Locks(repo string) int {
	r.t.Helper()
	l, err := r.Repo(repo).Locks()
	if err != nil {
		r.t.Fatal(err)
	}
	return len(l)
}

// Fault adds a fault (see resticmodel.Fault).
func (r *Restic) Fault(f resticmodel.Fault) {
	r.t.Helper()
	r.edit(func(m *resticmodel.Model) { m.Faults = append(m.Faults, f) })
}

// ClearFaults removes every fault, used or not.
func (r *Restic) ClearFaults() {
	r.t.Helper()
	r.edit(func(m *resticmodel.Model) { m.Faults = nil })
}

// SetCheckDelay keeps "check" running, holding its exclusive lock, for d.
func (r *Restic) SetCheckDelay(d time.Duration) {
	r.t.Helper()
	r.edit(func(m *resticmodel.Model) { m.CheckDelayMS = int(d / time.Millisecond) })
}

// SetRetryLockCap bounds how long --retry-lock waits.
func (r *Restic) SetRetryLockCap(d time.Duration) {
	r.t.Helper()
	r.edit(func(m *resticmodel.Model) { m.RetryLockCapMS = int(d / time.Millisecond) })
}

// SetNow fixes the time recorded in new snapshots.
func (r *Restic) SetNow(t time.Time) {
	r.t.Helper()
	r.edit(func(m *resticmodel.Model) { m.Now = t.Unix() })
}

// Calls are the calls made, in order.
func (r *Restic) Calls() []resticmodel.Call {
	r.t.Helper()
	c, err := resticmodel.ReadCalls(r.Root)
	if err != nil {
		r.t.Fatal(err)
	}
	return c
}

// CallsTo counts the calls of command ("backup", "list snapshots",
// "repair packs"), on repo when it is not empty.
func (r *Restic) CallsTo(repo, command string) int {
	r.t.Helper()
	n := 0
	for _, c := range r.Calls() {
		if (repo == "" || c.Repo == repo) && ResticCommand(c.Argv) == command {
			n++
		}
	}
	return n
}

// resticValueFlags are the global flags that take a value.
var resticValueFlags = map[string]bool{"-o": true, "--option": true, "--limit-upload": true, "--limit-download": true,
	"--retry-lock": true, "-r": true, "--repo": true, "--password-file": true, "-p": true, "--cache-dir": true}

// ResticCommand is the command of a restic argument vector, with the
// subcommand of list, cat and repair ("list snapshots").
func ResticCommand(argv []string) string {
	var words []string
	for i := 0; i < len(argv) && len(words) < 2; i++ {
		a := argv[i]
		if a == "--" {
			break
		}
		if strings.HasPrefix(a, "-") {
			if resticValueFlags[a] && len(words) == 0 {
				i++
			}
			continue
		}
		words = append(words, a)
	}
	if len(words) == 0 {
		return ""
	}
	switch words[0] {
	case "list", "cat", "repair":
		if len(words) == 2 {
			return words[0] + " " + words[1]
		}
	}
	return words[0]
}
