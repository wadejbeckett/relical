//go:build integration

package archive

import (
	"bytes"
	"context"
	"os"
	"path/filepath"
	"sort"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// newRealRemovalFix is rmFix with the real restic on a local
// destination and the real clock check.
func newRealRemovalFix(t *testing.T) *rmFix {
	t.Helper()
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Fatal("RELICAL_RESTIC is not set: make integration sets it to the pinned restic")
	}
	x := newRmFix(t)
	// restic stamps snapshots and their files with the real clock, which
	// the clock check compares: the copy's clock is the real one, the
	// arithmetic clock (cut-off, grace) the fixture's.
	x.f.clock = time.Now().UTC().Truncate(time.Second)
	x.env.Copy.Now = time.Now
	dest := config.Destination{Repository: x.f.repoRoot + "/{subscription}", ArchiveRepository: x.f.repoRoot + "/_archive/{archive}", Prune: "local", Owner: config.OwnerProvider}
	tmp := filepath.Join(t.TempDir(), "tmp")
	os.Mkdir(tmp, 0o700)
	cache := t.TempDir()
	x.env.Copy.RepoFor = func(aid, key string) (restic.ArchiveRepo, error) {
		tg, err := destination.Build(dest, destination.RoleArchive, aid)
		if err != nil {
			return restic.ArchiveRepo{}, err
		}
		return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: bin, PasswordFile: key, Host: x.env.Copy.ServerID, CacheDir: cache, TmpDir: tmp})
	}
	x.env.DestTime = func(ctx context.Context, aid string) (time.Time, error) {
		tg, err := destination.Build(dest, destination.RoleArchive, aid)
		if err != nil {
			return time.Time{}, err
		}
		return ProbeTime(ctx, sftpbatch.Runner{}, tg.Transport, x.f.p, aid)
	}
	return x
}

// A run that writes no snapshot before removal (nothing changed since
// the last run, hours ago) still measures the clocks as they are now:
// the newest snapshot's age is no skew.
func TestRealRemovalAfterAQuietInterval(t *testing.T) {
	x := newRealRemovalFix(t)
	old := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	snaps := filepath.Join(x.f.repoRoot, "_archive", x.f.aid(), "snapshots")
	es, err := os.ReadDir(snaps)
	if err != nil || len(es) == 0 {
		t.Fatalf("snapshots %v %v", es, err)
	}
	then := time.Now().Add(-2 * time.Hour)
	for _, e := range es {
		if err := os.Chtimes(filepath.Join(snaps, e.Name()), then, then); err != nil {
			t.Fatal(err)
		}
	}
	r := x.one()
	rm := r.Archive.Removal
	if !r.OK || rm.State != job.RemovalDone || rm.Removed != 1 || x.has("INBOX", old) {
		t.Fatalf("removal %+v, warnings %q", rm, r.Archive.Warnings)
	}
	if s := r.Archive.ClockSkewSeconds; s == nil || *s < -5 || *s > 60 {
		t.Errorf("clock skew %v", s)
	}
	es, _ = os.ReadDir(filepath.Join(x.f.repoRoot, "_archive", x.f.aid()))
	for _, e := range es {
		if !among(append([]string{"config"}, repoDirs...), e.Name()) {
			t.Errorf("left in the archive's directory: %s", e.Name())
		}
	}
}

// Removal with the real restic 0.19.1 on a local destination: the
// read-back restores exactly the candidates' files with include lines
// relative to the stage, the clock check reads the time the destination
// gives a probe file, and the events snapshot of the run carries one
// removal line per message removed.
func TestRealRemoval(t *testing.T) {
	ctx := context.Background()
	x := newRealRemovalFix(t)
	var olds []string
	for i, folder := range []string{"INBOX", "INBOX", "INBOX.Work"} {
		olds = append(olds, x.deliver(folder, "old message "+string(rune('a'+i))+"\n", x.old(), "S"))
	}
	young := x.deliver("INBOX", "young message\n", x.young(), "S")
	flagged := x.deliver("INBOX.Work", "flagged message\n", x.old(), "FS")
	x.ready()
	r := x.one()
	rm := r.Archive.Removal
	if !r.OK || rm.State != job.RemovalDone || rm.Removed != 3 || rm.Candidates != 3 {
		t.Fatalf("removal %+v, warnings %q", rm, r.Archive.Warnings)
	}
	if r.Archive.ClockSkewSeconds == nil || *r.Archive.ClockSkewSeconds < -5 || *r.Archive.ClockSkewSeconds > 60 {
		t.Errorf("clock skew %v", r.Archive.ClockSkewSeconds)
	}
	for i, b := range olds {
		folder := "INBOX"
		if i == 2 {
			folder = "INBOX.Work"
		}
		if x.has(folder, b) {
			t.Errorf("%s was not removed", b)
		}
	}
	if !x.has("INBOX", young) || !x.has("INBOX.Work", flagged) {
		t.Error("a message that must stay was removed")
	}
	var kinds []string
	for _, e := range x.events {
		kinds = append(kinds, e.e.Kind)
	}
	if len(kinds) == 0 || kinds[0] != evReadBack {
		t.Errorf("events %q", kinds)
	}
	if g := x.gone(); g[index.GoneRemoved] != 3 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	// The newest snapshot is the run's events snapshot with the removal
	// lines.
	repo, err := x.env.Copy.RepoFor(x.f.aid(), mustKey(t, x.f.p, x.f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	list, err := repo.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatal(err)
	}
	sort.Slice(list.Snapshots, func(i, j int) bool { return list.Snapshots[i].Time.Before(list.Snapshots[j].Time) })
	last := list.Snapshots[len(list.Snapshots)-1]
	if !contains(last.Tags, "kind:events") {
		t.Fatalf("the newest snapshot is %v", last.Tags)
	}
	rb, err := repo.ReadBack()
	if err != nil {
		t.Fatal(err)
	}
	defer rb.Close()
	var b bytes.Buffer
	if err := rb.DumpFile(ctx, last.ID, last.Paths[0]+"/"+manifest.ManifestName, &b); err != nil {
		t.Fatal(err)
	}
	got := map[string]bool{}
	if _, _, err := manifest.Read(&b, func(l manifest.Line) error {
		if rl, ok := l.(*manifest.Removal); ok {
			got[rl.GUID] = true
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if len(got) != 3 || !got[olds[0]] || !got[olds[1]] || !got[olds[2]] {
		t.Errorf("removal lines %v", got)
	}
	if _, err := os.Stat(verifyDir(x.f.p, x.f.aid())); !os.IsNotExist(err) {
		t.Errorf("the verify directory is left: %v", err)
	}
}
