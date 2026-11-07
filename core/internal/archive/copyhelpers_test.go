package archive

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

const (
	alice = "alice@example.test"
	bob   = "bob@example.test"
)

// copyFix is one domain with a fake Dovecot over real Maildirs, a fake
// restic holding real repositories, and the copy's environment.
type copyFix struct {
	t        *testing.T
	p        Paths
	dc       *testutil.Dovecot
	rs       *testutil.Restic
	env      CopyEnv
	cd       CopyDomain
	repoRoot string
	mailRoot string
	// tmp is the repositories' temporary directory, where read-backs
	// make their fresh caches.
	tmp   string
	conf  *testConfirmer
	rec   *testReconciler
	clock time.Time
	// written are the snapshot ids of the runs record saw, in order.
	written []string
}

// testReconciler stands in for task C13's reconcile: it records its calls.
type testReconciler struct {
	calls int
	out   Reconciled
	err   error
	rids  []string // the run id each call saw
}

func (r *testReconciler) Reconcile(ctx context.Context, run *Run) (Reconciled, error) {
	r.calls++
	r.rids = append(r.rids, run.RID)
	return r.out, r.err
}

// testConfirmer stands in for task C13's confirmation: it records the
// batches and, with all set, confirms every content of each snapshot.
type testConfirmer struct {
	batches []Committed
	all     bool
	stages  [][]string // the stage's files when each confirmation began
}

func (c *testConfirmer) Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error) {
	c.batches = append(c.batches, b)
	c.stages = append(c.stages, stageFiles(r.Stage))
	if !c.all {
		return Confirmed{}, nil
	}
	var good []index.SHA
	if err := r.Index.View(func(rt *index.ReadTx) error {
		return rt.ForEachContent(func(ct index.Content) error {
			if ct.Snap == b.Number && ct.State == index.ContentPending {
				good = append(good, ct.SHA)
			}
			return nil
		})
	}); err != nil {
		return Confirmed{}, err
	}
	if _, err := r.Index.Confirm(index.Confirmation{Snapshot: b.Snapshot, At: r.Now().Unix(), Good: good}); err != nil {
		return Confirmed{}, err
	}
	return Confirmed{Contents: len(good)}, nil
}

func stageFiles(dir string) []string {
	var out []string
	filepath.Walk(dir, func(p string, fi os.FileInfo, err error) error {
		if err == nil && !fi.IsDir() {
			rel, _ := filepath.Rel(dir, p)
			out = append(out, rel)
		}
		return nil
	})
	sort.Strings(out)
	return out
}

func newCopyFix(t *testing.T) *copyFix {
	t.Helper()
	f := &copyFix{t: t, p: testPaths(t), dc: testutil.NewDovecot(t, "2.3"), rs: testutil.NewRestic(t),
		conf: &testConfirmer{}, rec: &testReconciler{}, clock: t0}
	f.repoRoot = filepath.Join(t.TempDir(), "repo")
	md := f.dc.AddUser(alice, -1)
	f.mailRoot = filepath.Dir(filepath.Dir(filepath.Dir(md)))
	dest := config.Destination{Repository: f.repoRoot + "/{subscription}", ArchiveRepository: f.repoRoot + "/_archive/{archive}", Prune: "local", Owner: config.OwnerProvider}
	tmp := filepath.Join(t.TempDir(), "tmp")
	if err := os.Mkdir(tmp, 0o700); err != nil {
		t.Fatal(err)
	}
	f.tmp = tmp
	cache := filepath.Join(t.TempDir(), "cache")
	a := config.DefaultArchive()
	a.StageDir = filepath.Join(f.mailRoot, ".relical-archive")
	pattern := locator.Pattern(f.mailRoot + "/{domain}/{mailbox}/Maildir")
	f.env = CopyEnv{
		Paths: f.p, Archive: a, ServerID: "host.example.test", MailFolderPrefix: "INBOX.", Version: "0.3.0-test",
		Doveadm:   &dovecot.Client{Bin: f.dc.Bin, Env: f.dc.Env()},
		Mailboxes: pattern.Mailboxes,
		RepoFor: func(aid, key string) (restic.ArchiveRepo, error) {
			tg, err := destination.Build(dest, destination.RoleArchive, aid)
			if err != nil {
				return restic.ArchiveRepo{}, err
			}
			return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: f.rs.Bin, PasswordFile: key, Host: f.env.ServerID,
				CacheDir: cache, TmpDir: tmp, Env: f.rs.Env()})
		},
		Reconciler: f.rec, Confirmer: f.conf,
		Now:       func() time.Time { return f.clock },
		FreeSpace: func(string) (uint64, error) { return 1 << 40, nil },
		hooks:     &copyHooks{retryDelay: time.Millisecond},
	}
	f.cd = CopyDomain{
		Subscription: inventory.Subscription{ID: "17", Name: "example.test", Owner: &inventory.Owner{ID: "5", Login: "cust1", Type: "customer"}},
		Domain:       inventory.ArchiveDomain{ID: "17", GUID: guidA, Name: "example.test", State: "active", EnabledBy: []string{"plan"}, FrozenBy: []string{}},
		Destination:  "d", DestinationOwner: config.OwnerProvider,
	}
	return f
}

// copy runs the copy once, an hour after the last.
func (f *copyFix) copy() CopyResult {
	f.t.Helper()
	f.clock = f.clock.Add(time.Hour)
	return Copy(context.Background(), f.env, f.cd)
}

// ok runs the copy and fails the test when the run failed.
func (f *copyFix) ok() CopyResult {
	f.t.Helper()
	r := f.copy()
	if !r.OK() || r.Skipped != "" {
		f.t.Fatalf("the run did not succeed: %+v", r)
	}
	return r
}

func (f *copyFix) aid() string {
	f.t.Helper()
	o, found, err := Locate(f.p, guidA)
	if err != nil || !found {
		f.t.Fatalf("no archive for %s: %v", guidA, err)
	}
	return o.AID
}

func (f *copyFix) repo() string { return f.repoRoot + "/_archive/" + f.aid() }

func (f *copyFix) stage() string { return filepath.Join(f.env.Archive.StageDir, f.aid(), "stage") }

// read runs fn in a read transaction of the archive's index.
func (f *copyFix) read(fn func(r *index.ReadTx) error) {
	f.t.Helper()
	if err := index.Read(f.p.Index(f.aid()), fn); err != nil {
		f.t.Fatal(err)
	}
}

func (f *copyFix) folder(login, name string) index.Folder {
	f.t.Helper()
	g, err := index.ParseGUID(f.dc.FolderGUID(login, name))
	if err != nil {
		f.t.Fatal(err)
	}
	var fo index.Folder
	f.read(func(r *index.ReadTx) error {
		var ok bool
		var err error
		fo, ok, err = r.Folder(g)
		if err == nil && !ok {
			f.t.Fatalf("folder %s of %s is not in the index", name, login)
		}
		return err
	})
	return fo
}

func (f *copyFix) known(login, name string) bool {
	f.t.Helper()
	g, err := index.ParseGUID(f.dc.FolderGUID(login, name))
	if err != nil {
		f.t.Fatal(err)
	}
	ok := false
	f.read(func(r *index.ReadTx) error {
		var err error
		_, ok, err = r.Folder(g)
		return err
	})
	return ok
}

// live is the message GUIDs of the folder's live instances in the index.
func (f *copyFix) live(login, name string) []string {
	f.t.Helper()
	fo := f.folder(login, name)
	var out []string
	f.read(func(r *index.ReadTx) error {
		return r.ForEachInstance(fo.FGUID, fo.UIDValidity, func(in index.Instance) error {
			if in.Live() {
				out = append(out, in.GUID)
			}
			return nil
		})
	})
	sort.Strings(out)
	return out
}

func (f *copyFix) contents() []index.Content {
	f.t.Helper()
	var out []index.Content
	f.read(func(r *index.ReadTx) error {
		return r.ForEachContent(func(c index.Content) error { out = append(out, c); return nil })
	})
	return out
}

func (f *copyFix) snapshots() []*resticmodel.Snapshot {
	f.t.Helper()
	return f.rs.Snapshots(f.repo())
}

// lines reads the manifest of a snapshot from the repository's nodes:
// the fake keeps the blob of each file, named by its SHA-256.
func (f *copyFix) manifestOf(s *resticmodel.Snapshot) (*manifest.Header, []manifest.Line) {
	f.t.Helper()
	b := f.fileOf(s, manifest.ManifestName)
	var lines []manifest.Line
	h, _, err := manifest.Read(bytes.NewReader(b), func(l manifest.Line) error {
		if _, ok := l.(*manifest.Header); !ok {
			lines = append(lines, l)
		}
		return nil
	})
	if err != nil {
		f.t.Fatalf("manifest of %s: %v", s.ID, err)
	}
	return h, lines
}

// fileOf is the bytes of the file at rel below the stage in snapshot s.
func (f *copyFix) fileOf(s *resticmodel.Snapshot, rel string) []byte {
	f.t.Helper()
	want := filepath.Join(s.Paths[0], rel)
	for _, n := range s.Nodes {
		if n.Path == want {
			b, err := f.rs.Repo(f.repo()).ReadBlob(n.Blob)
			if err != nil {
				f.t.Fatal(err)
			}
			return b
		}
	}
	f.t.Fatalf("snapshot %s has no %s", s.ID, rel)
	return nil
}

// stagedContents are the c/<h2>/<sha> files of snapshot s.
func stagedContents(t *testing.T, s *resticmodel.Snapshot) map[string]string {
	t.Helper()
	out := map[string]string{}
	prefix := s.Paths[0] + "/c/"
	for _, n := range s.Nodes {
		if n.Type == "file" && strings.HasPrefix(n.Path, prefix) {
			out[strings.TrimPrefix(n.Path, prefix)] = n.Blob
		}
	}
	return out
}

func kindsOf(ls []manifest.Line) map[string]int {
	out := map[string]int{}
	for _, l := range ls {
		switch l.(type) {
		case *manifest.Mailbox:
			out["mailbox"]++
		case *manifest.MailboxGone:
			out["mailbox-gone"]++
		case *manifest.Folder:
			out["folder"]++
		case *manifest.Rename:
			out["rename"]++
		case *manifest.FolderGone:
			out["folder-gone"]++
		case *manifest.Content:
			out["content"]++
		case *manifest.Add:
			out["add"]++
		case *manifest.Flags:
			out["flags"]++
		case *manifest.Gone:
			out["gone"]++
		case *manifest.Exempt:
			out["exempt"]++
		}
	}
	return out
}

func shaOf(s string) string {
	h := sha256.Sum256([]byte(s))
	return hex.EncodeToString(h[:])
}

func hasTag(s *resticmodel.Snapshot, tag string) bool {
	for _, t := range s.Tags {
		if t == tag {
			return true
		}
	}
	return false
}

// resticCalls counts the restic commands run against the archive.
func (f *copyFix) resticCalls() map[string]int {
	out := map[string]int{}
	for _, c := range f.rs.Calls() {
		out[testutil.ResticCommand(c.Argv)]++
	}
	return out
}

func sum(m map[string]int) int {
	n := 0
	for _, v := range m {
		n += v
	}
	return n
}

func mustKey(t *testing.T, p Paths, aid string) string {
	t.Helper()
	k, err := keys.ArchiveKeyPath(p.Keys, aid)
	if err != nil {
		t.Fatal(err)
	}
	return k
}
