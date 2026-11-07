//go:build integration

package archive

import (
	"context"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The purge of a local repository made by the real restic: the guards
// pass against restic's own answers, every file restic wrote is deleted
// by the file-by-file rule (no name of the real layout is refused), the
// directory goes, restic then finds no repository (exit 10), and the
// neighbouring archive is untouched.
func TestRealPurgeOfALocalRepository(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Fatal("RELICAL_RESTIC is not set: make integration sets it to the pinned restic")
	}
	ctx := context.Background()
	p := testPaths(t)
	root := testutil.PlainTempDir(t)
	base := filepath.Join(root, "relical")
	dest := config.Destination{Repository: base + "/{subscription}", ArchiveRepository: base + "/_archive/{archive}", Prune: "local", Owner: config.OwnerProvider}
	cache, tmp := filepath.Join(root, "cache"), t.TempDir()
	repoOf := func(o keys.Owner) (restic.ArchiveRepo, error) {
		tg, err := destination.Build(dest, destination.RoleArchive, o.AID)
		if err != nil {
			return restic.ArchiveRepo{}, err
		}
		key, err := keys.ArchiveKeyPath(p.Keys, o.AID)
		if err != nil {
			return restic.ArchiveRepo{}, err
		}
		return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: bin, PasswordFile: key, Host: "host.example.test", CacheDir: cache, TmpDir: tmp})
	}
	held := time.Now().Add(time.Minute).Truncate(time.Second)
	var ids []string
	for _, aid := range []string{aid1, aid2} {
		place(t, p, placed{aid: aid, guid: map[string]string{aid1: guidA, aid2: guidB}[aid], domain: map[string]string{aid1: "example.test", aid2: "shop.example.test"}[aid],
			state: StateHeld, reason: HeldOff})
		repo, err := repoOf(owner(t, p, aid))
		if err != nil {
			t.Fatal(err)
		}
		if err := repo.Init(ctx); err != nil {
			t.Fatal(err)
		}
		stage := t.TempDir()
		for i, body := range []string{"one\n", "two\n", strings.Repeat("three\n", 4096)} {
			if err := os.WriteFile(filepath.Join(stage, "m"+string(rune('0'+i))), []byte(body), 0o600); err != nil {
				t.Fatal(err)
			}
			if _, err := repo.BackupDir(ctx, stage, []string{"aid:" + aid, "kind:content"}); err != nil {
				t.Fatal(err)
			}
		}
		id, err := repo.ConfigID(ctx)
		if err != nil {
			t.Fatal(err)
		}
		ids = append(ids, id)
		if err := index.NewWriter(p.Index(aid)).UpdateMeta(func(m *index.Meta) error {
			m.RepoID, m.HeldSince = id, held.Unix()
			return nil
		}); err != nil {
			t.Fatal(err)
		}
	}
	dir := filepath.Join(base, "_archive", aid1)
	before := 0
	filepath.Walk(dir, func(string, os.FileInfo, error) error { before++; return nil })
	env := PurgeEnv{Paths: p, HoldDays: 30, Inv: inventory.Inventory{DomainsOff: []inventory.DomainOff{}}, Files: sftpbatch.Runner{},
		Now: func() time.Time { return held.Add(31 * 24 * time.Hour) },
		Load: func(context.Context) (inventory.Inventory, error) {
			return inventory.Inventory{DomainsOff: []inventory.DomainOff{}}, nil
		},
		Target: func(o keys.Owner) (destination.Target, error) {
			return destination.Build(dest, destination.RoleArchive, o.AID)
		},
		Repo: func(o keys.Owner) (PurgeRepo, error) { return repoOf(o) },
	}
	c, err := PurgeDryRun(ctx, env, aid1)
	if err != nil || !c.WouldPurge || c.Snapshots != 3 {
		t.Fatalf("dry run %+v %v", c, err)
	}
	res, err := Purge(ctx, env, PurgeRequest{AID: aid1, Confirm: "example.test", Actor: "admin"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Deleted < 8 || res.Snapshots != 3 {
		t.Errorf("result %+v (%d paths before)", res, before)
	}
	if _, err := os.Stat(dir); !os.IsNotExist(err) {
		t.Errorf("the archive's directory is still there: %v", err)
	}
	var left []string
	filepath.Walk(base, func(path string, _ os.FileInfo, _ error) error {
		left = append(left, strings.TrimPrefix(path, base))
		return nil
	})
	sort.Strings(left)
	for _, l := range left {
		if l != "" && l != "/_archive" && !strings.HasPrefix(l, "/_archive/"+aid2) {
			t.Errorf("left at the destination: %s", l)
		}
	}
	if _, err := os.Stat(filepath.Join(cache, ids[0])); !os.IsNotExist(err) {
		t.Errorf("the purged repository's cache is still there: %v", err)
	}
	// Its key is kept under .purged; restic, given it, finds no
	// repository; the other archive still opens.
	kept := filepath.Join(keys.ArchiveDir(p.Keys), ".purged", aid1+"."+held.Add(31*24*time.Hour).UTC().Format("20060102")+".key")
	tg, err := destination.Build(dest, destination.RoleArchive, aid1)
	if err != nil {
		t.Fatal(err)
	}
	gone, err := restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: bin, PasswordFile: kept, Host: "host.example.test", CacheDir: cache, TmpDir: tmp})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := gone.ConfigID(ctx); restic.ExitCode(err) != restic.ExitNoRepository {
		t.Errorf("restic cat config after the purge: %v", err)
	}
	other, err := repoOf(owner(t, p, aid2))
	if err != nil {
		t.Fatal(err)
	}
	if id, err := other.ConfigID(ctx); err != nil || id != ids[1] {
		t.Errorf("the other archive: %s %v", id, err)
	}
}
