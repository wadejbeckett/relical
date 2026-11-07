//go:build integration

package archive

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// realRestic runs the pinned restic on the archive's repository and
// returns its standard output.
func (f *copyFix) realRestic(bin string, args ...string) []byte {
	f.t.Helper()
	cmd := exec.Command(bin, append([]string{"-r", f.repo(), "--password-file", mustKey(f.t, f.p, f.aid()), "--no-cache"}, args...)...)
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "HOME=" + f.t.TempDir()}
	out, err := cmd.Output()
	if err != nil {
		f.t.Fatalf("restic %v: %v", args, err)
	}
	return out
}

// blobAt finds the pack, offset and length of a blob in the repository's
// index files (restic cat index).
func (f *copyFix) blobAt(bin, blob string) (string, int64, int64) {
	f.t.Helper()
	for _, id := range strings.Fields(string(f.realRestic(bin, "list", "index"))) {
		var ix struct {
			Packs []struct {
				ID    string `json:"id"`
				Blobs []struct {
					ID     string `json:"id"`
					Offset int64  `json:"offset"`
					Length int64  `json:"length"`
				} `json:"blobs"`
			} `json:"packs"`
		}
		if err := json.Unmarshal(f.realRestic(bin, "cat", "index", id), &ix); err != nil {
			f.t.Fatal(err)
		}
		for _, p := range ix.Packs {
			for _, b := range p.Blobs {
				if b.ID == blob {
					return p.ID, b.Offset, b.Length
				}
			}
		}
	}
	f.t.Fatalf("no pack holds blob %s", blob)
	return "", 0, 0
}

// realDamaged archives two messages with the real restic into one pack
// and damages one byte inside the blob of the first; the check then
// fails, and an integrity alarm names the pack. It returns the fixture,
// the archive's repository, the pack and the two message bodies.
func realDamaged(t *testing.T) (*copyFix, restic.ArchiveRepo, string, string, string) {
	t.Helper()
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Fatal("RELICAL_RESTIC is not set: make integration sets it to the pinned restic")
	}
	f := newCheckedFix(t)
	dest := config.Destination{Repository: f.repoRoot + "/{subscription}", ArchiveRepository: f.repoRoot + "/_archive/{archive}", Prune: "local", Owner: config.OwnerProvider}
	cache := t.TempDir()
	f.env.RepoFor = func(aid, key string) (restic.ArchiveRepo, error) {
		tg, err := destination.Build(dest, destination.RoleArchive, aid)
		if err != nil {
			return restic.ArchiveRepo{}, err
		}
		return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: bin, PasswordFile: key, Host: f.env.ServerID, CacheDir: cache, TmpDir: f.tmp})
	}
	one := strings.Repeat("the first archived message\n", 40)
	two := strings.Repeat("the second archived message\n", 40)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: one})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: two})
	if r := f.ok(); r.Confirmed != 2 {
		t.Fatalf("first run %+v", r)
	}
	repo, err := f.env.RepoFor(f.aid(), mustKey(t, f.p, f.aid()))
	if err != nil {
		t.Fatal(err)
	}

	// Damage one byte inside the blob of the first message (restic names
	// a data blob by the SHA-256 of its bytes: the content's own name).
	pack, off, length := f.blobAt(bin, shaOf(one))
	if p2, _, _ := f.blobAt(bin, shaOf(two)); p2 != pack {
		t.Fatalf("the two messages are in packs %s and %s; the test needs one", pack, p2)
	}
	pf := filepath.Join(f.repo(), "data", pack[:2], pack)
	if err := os.Chmod(pf, 0o600); err != nil {
		t.Fatal(err)
	}
	b, err := os.ReadFile(pf)
	if err != nil {
		t.Fatal(err)
	}
	b[off+length/2] ^= 0xff
	if err := os.WriteFile(pf, b, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := repo.CheckSubset(context.Background(), 1, 1); err == nil {
		t.Fatal("the check reads the damaged pack without an error")
	}
	if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	return f, repo, pack, one, two
}

// Acceptance of plan task C16 with the real restic: a pack damaged in one
// archived message's blob fails the check; the repair dry run names both
// contents of the pack as still in the mailbox; the real run repairs the
// packs, restores and hashes both, loses only the damaged one and keeps
// the one restic salvaged; the next run archives the lost message again,
// and the repository then checks clean, every pack read.
func TestRealRepairOfACorruptedPack(t *testing.T) {
	f, repo, _, one, two := realDamaged(t)
	ctx := context.Background()

	dry, err := Repair(ctx, f.repairEnv(), f.aid(), true, "")
	if err != nil || dry.Contents != 2 || dry.Total != (RepairTotal{Live: 2}) {
		t.Fatalf("dry run %+v: %v", dry, err)
	}
	res, err := Repair(ctx, f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 1 || res.Repaired.Salvaged != 1 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if c := f.content(one); c.State != index.ContentLost {
		t.Errorf("the damaged message's content is %v", c.State)
	}
	if c := f.content(two); c.State != index.ContentConfirmed {
		t.Errorf("the salvaged message's content is %v", c.State)
	}

	// The re-stage: the lost message is archived again; restic uploads
	// the blob its index no longer has, and the old snapshot reads again.
	r := f.ok()
	if r.NewContents != 1 || r.Confirmed != 1 || len(r.Alarms) != 0 {
		t.Fatalf("the run after the repair %+v", r)
	}
	if c := f.content(one); c.State != index.ContentConfirmed {
		t.Errorf("after the re-stage the content is %v", c.State)
	}
	if err := repo.CheckSubset(ctx, 1, 1); err != nil {
		t.Errorf("check after the repair and the re-stage: %v", err)
	}
	left, _ := filepath.Glob(filepath.Join(f.tmp, "fresh-cache-"+f.aid()+"-*"))
	if len(left) != 0 {
		t.Errorf("read-back caches left: %v", left)
	}
}

// killedRepo is the archive's repository whose restic repair packs is
// killed: kill does what restic did before it was, and the repair packs
// returns an error.
type killedRepo struct {
	RepairRepo
	kill func(ctx context.Context, packs []string, saveDir string) error
}

func (k killedRepo) RepairPacks(ctx context.Context, packs []string, saveDir string) error {
	if err := k.kill(ctx, packs, saveDir); err != nil {
		return err
	}
	return errors.New("restic repair: killed")
}

// realFinish runs the repair once with repair packs killed as kill says
// (given the fixture and the real repository), then once more with the
// real restic, which must finish it: the damaged content lost, the
// salvaged one confirmed, and after the re-stage a clean check.
func realFinish(t *testing.T, kill func(f *copyFix, repo restic.ArchiveRepo, ctx context.Context, packs []string, saveDir string) error) {
	f, repo, _, one, two := realDamaged(t)
	ctx := context.Background()
	env := f.repairEnv()
	env.Repo = func(o keys.Owner) (RepairRepo, error) {
		return killedRepo{RepairRepo: repo, kill: func(ctx context.Context, packs []string, dir string) error {
			return kill(f, repo, ctx, packs, dir)
		}}, nil
	}
	if _, err := Repair(ctx, env, f.aid(), false, "admin"); err == nil || !strings.Contains(err.Error(), "run archive-repair again") {
		t.Fatalf("the killed repair: %v", err)
	}
	if pr, err := readPending(f.p, f.aid()); err != nil || pr == nil || pr.PacksRepaired {
		t.Fatalf("record %+v: %v", pr, err)
	}
	res, err := Repair(ctx, f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 1 || res.Repaired.Salvaged != 1 {
		t.Fatalf("the repair that finishes %+v: %v", res, err)
	}
	if c := f.content(one); c.State != index.ContentLost {
		t.Errorf("the damaged message's content is %v", c.State)
	}
	if c := f.content(two); c.State != index.ContentConfirmed {
		t.Errorf("the salvaged message's content is %v", c.State)
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Error("the folder of the lost message is not dirty")
	}
	if r := f.ok(); r.NewContents != 1 || len(r.Alarms) != 0 {
		t.Fatalf("the run after the repair %+v", r)
	}
	if err := repo.CheckSubset(ctx, 1, 1); err != nil {
		t.Errorf("check after the repair and the re-stage: %v", err)
	}
}

// restic repair packs killed after it saved its copy of the damaged pack
// (pack-<id> in its working directory, the first thing it does): restic
// 0.19.1 never overwrites that copy, and the next archive-repair still
// finishes the repair.
func TestRealRepairKilledAfterResticSavedItsCopy(t *testing.T) {
	realFinish(t, func(f *copyFix, _ restic.ArchiveRepo, _ context.Context, packs []string, dir string) error {
		for _, p := range packs {
			b, err := os.ReadFile(filepath.Join(f.repo(), "data", p[:2], p))
			if err != nil {
				return err
			}
			if err := os.WriteFile(filepath.Join(dir, "pack-"+p), b, 0o600); err != nil {
				return err
			}
		}
		return nil
	})
}

// restic repair packs killed after it removed the damaged pack, before
// the record says so (or with the record not written): restic 0.19.1
// fails on a pack that is gone, and the next archive-repair still
// finishes the repair.
func TestRealRepairKilledAfterResticRemovedThePack(t *testing.T) {
	realFinish(t, func(_ *copyFix, repo restic.ArchiveRepo, ctx context.Context, packs []string, dir string) error {
		return repo.RepairPacks(ctx, packs, dir)
	})
}
