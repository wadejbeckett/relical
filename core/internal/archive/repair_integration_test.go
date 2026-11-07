//go:build integration

package archive

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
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

// Acceptance of plan task C16 with the real restic: a pack damaged in one
// archived message's blob fails the check; the repair dry run names both
// contents of the pack as still in the mailbox; the real run repairs the
// packs, restores and hashes both, loses only the damaged one and keeps
// the one restic salvaged; the next run archives the lost message again,
// and the repository then checks clean, every pack read.
func TestRealRepairOfACorruptedPack(t *testing.T) {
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
	ctx := context.Background()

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
	if err := repo.CheckSubset(ctx, 1, 1); err == nil {
		t.Fatal("the check reads the damaged pack without an error")
	}
	if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}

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
