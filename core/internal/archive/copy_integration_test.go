//go:build integration

package archive

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"math/rand"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// readBackConfirmer reads each batch back from the repository through a
// fresh cache (restic dump --archive tar of the stage) and confirms the
// contents whose bytes hash to their names, as plan 5.2 does; it fails the
// test on anything else, so the copy's snapshots are proved to hold what
// the index records.
type readBackConfirmer struct {
	t     *testing.T
	shas  map[string]bool // every content read back
	dumps int
}

func (c *readBackConfirmer) Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error) {
	rb, err := r.Repo.ReadBack()
	if err != nil {
		return Confirmed{}, err
	}
	defer rb.Close()
	var tarball bytes.Buffer
	if err := rb.DumpTar(ctx, b.Snapshot.String(), r.Stage, &tarball); err != nil {
		return Confirmed{}, err
	}
	c.dumps++
	tr := tar.NewReader(&tarball)
	var good []index.SHA
	var man []byte
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return Confirmed{}, err
		}
		if h.Typeflag != tar.TypeReg {
			continue
		}
		name := strings.TrimPrefix(h.Name, "/")
		body, err := io.ReadAll(tr)
		if err != nil {
			return Confirmed{}, err
		}
		switch {
		case name == manifest.ManifestName:
			man = body
		case name == manifest.CheckpointName:
		case strings.HasPrefix(name, "c/"):
			sum := sha256.Sum256(body)
			sha := hex.EncodeToString(sum[:])
			if name != "c/"+sha[:2]+"/"+sha {
				c.t.Errorf("snapshot %s: member %s hashes to %s", b.Snapshot, name, sha)
				continue
			}
			s, _ := index.ParseSHA(sha)
			good = append(good, s)
			c.shas[sha] = true
		default:
			c.t.Errorf("snapshot %s: unexpected member %s", b.Snapshot, name)
		}
	}
	ms := sha256.Sum256(man)
	if ms != b.Manifest.SHA256 || int64(len(man)) != b.Manifest.Size {
		c.t.Errorf("snapshot %s: the manifest read back is not the one written", b.Snapshot)
	}
	if len(good) != b.Contents {
		c.t.Errorf("snapshot %s: %d contents read back, the batch had %d", b.Snapshot, len(good), b.Contents)
	}
	if _, err := r.Index.Confirm(index.Confirmation{Snapshot: b.Snapshot, At: r.Now().Unix(), Good: good}); err != nil {
		return Confirmed{}, err
	}
	return Confirmed{Contents: len(good)}, nil
}

// The copy over a generated Maildir with the real restic: several
// batches, every content read back by its hash, snapshots of the stage
// alone with the archive's tags; a second run writes nothing, a flag
// change one events snapshot.
func TestRealCopyOverAGeneratedMaildir(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Fatal("RELICAL_RESTIC is not set: make integration sets it to the pinned restic")
	}
	ctx := context.Background()
	f := newCopyFix(t)
	conf := &readBackConfirmer{t: t, shas: map[string]bool{}}
	f.env.Confirmer = conf
	dest := config.Destination{Repository: f.repoRoot + "/{subscription}", ArchiveRepository: f.repoRoot + "/_archive/{archive}", Prune: "local", Owner: config.OwnerProvider}
	tmp := filepath.Join(t.TempDir(), "tmp")
	os.Mkdir(tmp, 0o700)
	cache := t.TempDir()
	f.env.RepoFor = func(aid, key string) (restic.ArchiveRepo, error) {
		tg, err := destination.Build(dest, destination.RoleArchive, aid)
		if err != nil {
			return restic.ArchiveRepo{}, err
		}
		return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: bin, PasswordFile: key, Host: f.env.ServerID, CacheDir: cache, TmpDir: tmp})
	}
	f.env.Archive.BatchMaxContents = 8
	rng := rand.New(rand.NewSource(7))
	bodies := map[string]bool{}
	deliver := func(folder string, body string, m testutil.Mail) string {
		m.Body = body
		bodies[body] = true
		return f.dc.Deliver(alice, folder, m)
	}
	var first string
	for i := 0; i < 20; i++ {
		b := deliver("INBOX", fmt.Sprintf("Subject: %d\n\n%x\n", i, rng.Int63()), testutil.Mail{Flags: "S", New: i == 3})
		if i == 0 {
			first = b
		}
	}
	big := make([]byte, 1<<20)
	rng.Read(big)
	deliver("INBOX.Sent", "Subject: big\n\n"+hex.EncodeToString(big)+"\n", testutil.Mail{})
	for i := 0; i < 4; i++ {
		deliver("INBOX.Sent", fmt.Sprintf("Subject: sent %d\n\n", i), testutil.Mail{})
	}
	// The same content in a second folder is one content.
	f.dc.CreateFolder(alice, "INBOX.Copies")
	f.dc.Copy(alice, "INBOX", "INBOX.Copies", first)

	r := f.ok()
	if r.Batches != 4 || r.NewContents != len(bodies) || r.Added != 26 || r.Confirmed != len(bodies) {
		t.Fatalf("result %+v (%d distinct contents)", r, len(bodies))
	}
	repo, err := f.env.RepoFor(f.aid(), mustKey(t, f.p, f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	list, err := repo.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(list.Snapshots) != 4 {
		t.Fatalf("%d snapshots", len(list.Snapshots))
	}
	for i, s := range list.Snapshots {
		if !reflect.DeepEqual(s.Paths, []string{f.stage()}) || s.Hostname != "host.example.test" {
			t.Errorf("snapshot %d: paths %v host %s", i, s.Paths, s.Hostname)
		}
		tags := append([]string(nil), s.Tags...)
		sort.Strings(tags)
		want := []string{"aid:" + f.aid(), "archive", "kind:content", fmt.Sprintf("rid:%s.%d", r.RID, i+1)}
		sort.Strings(want)
		if !reflect.DeepEqual(tags, want) {
			t.Errorf("snapshot %d tags %v, want %v", i, tags, want)
		}
	}
	for body := range bodies {
		sum := sha256.Sum256([]byte(body))
		if !conf.shas[hex.EncodeToString(sum[:])] {
			t.Errorf("a content was not read back from the repository")
		}
	}
	for _, c := range f.contents() {
		if c.State != index.ContentConfirmed {
			t.Errorf("content %s is %s", c.SHA, c.State)
		}
	}
	if len(stageFiles(f.stage())) != 0 {
		t.Errorf("the stage was left with %v", stageFiles(f.stage()))
	}

	dumps := conf.dumps
	r = f.ok()
	if r.Batches != 0 || conf.dumps != dumps {
		t.Errorf("a second run wrote %d batches", r.Batches)
	}
	f.dc.SetFlags(alice, "INBOX", first, "FS")
	r = f.ok()
	list, err = repo.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if r.Batches != 1 || r.NewContents != 0 || len(list.Snapshots) != 5 || !contains(list.Snapshots[4].Tags, "kind:events") {
		t.Errorf("a flag change: %+v", r)
	}
}

func mustKey(t *testing.T, p Paths, aid string) string {
	t.Helper()
	k, err := keys.ArchiveKeyPath(p.Keys, aid)
	if err != nil {
		t.Fatal(err)
	}
	return k
}
