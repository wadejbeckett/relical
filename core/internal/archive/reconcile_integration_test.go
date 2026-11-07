//go:build integration

package archive

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The confirmation and reconcile with the real restic: every batch is
// read back and confirmed; an unreadable snapshot file is a failed
// listing that changes nothing; a snapshot file deleted at the
// destination is lost, with an alarm, and its live message archived
// again; a snapshot a kill left before its commit is imported with no
// alarm.
func TestRealConfirmAndReconcile(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Fatal("this test makes a snapshot file unreadable, which root reads all the same: run it as another user")
	}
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
	snapFiles := func() []string {
		ents, err := os.ReadDir(filepath.Join(f.repo(), "snapshots"))
		if err != nil {
			t.Fatal(err)
		}
		var out []string
		for _, e := range ents {
			out = append(out, e.Name())
		}
		return out
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	if r := f.ok(); r.Confirmed != 2 || len(r.Alarms) != 0 {
		t.Fatalf("first run %+v", r)
	}
	first := snapFiles()[0]
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	if r := f.ok(); r.Confirmed != 1 || len(r.Alarms) != 0 {
		t.Fatalf("second run %+v", r)
	}
	for _, c := range f.contents() {
		if c.State != index.ContentConfirmed {
			t.Errorf("content %+v", c)
		}
	}
	var second string
	for _, s := range snapFiles() {
		if s != first {
			second = s
		}
	}

	// An unreadable snapshot file: a failed listing, nothing changes.
	p := filepath.Join(f.repo(), "snapshots", first)
	if err := os.Chmod(p, 0); err != nil {
		t.Fatal(err)
	}
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "four\n"})
	r := f.ok()
	if len(r.Alarms) != 0 || r.NewContents != 1 || !strings.Contains(strings.Join(r.Warnings, "\n"), "could not be read completely") {
		t.Fatalf("the failed listing %+v", r)
	}
	if s := f.snapshotRow(first); s.State != index.SnapOK {
		t.Errorf("snapshot %+v", s)
	}
	if err := os.Chmod(p, 0o600); err != nil {
		t.Fatal(err)
	}

	// A snapshot file deleted at the destination: lost, alarm, the live
	// message archived again and read back.
	if err := os.Remove(filepath.Join(f.repo(), "snapshots", second)); err != nil {
		t.Fatal(err)
	}
	r = f.copy()
	if r.OK() || len(r.Alarms) != 1 || r.NewContents != 1 || f.alarms()[0].Kind != index.AlarmRollback {
		t.Fatalf("the rollback %+v", r)
	}
	if s := f.snapshotRow(second); s.State != index.SnapLost {
		t.Errorf("snapshot %+v", s)
	}
	if c := f.content("three\n"); c.State != index.ContentConfirmed || c.Snap == f.snapshotRow(second).N {
		t.Errorf("the live message's content %+v", c)
	}

	// A kill between restic's exit and the commit: imported, no alarm.
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "five\n"})
	f.env.hooks.afterBackup = func() { panic(killed{}) }
	f.copyKilled()
	f.env.hooks.afterBackup = nil
	r = f.ok()
	if len(r.Alarms) != 0 || r.NewContents != 0 || f.content("five\n").State != index.ContentConfirmed {
		t.Errorf("the import %+v, content %+v", r, f.content("five\n"))
	}
	left, _ := filepath.Glob(filepath.Join(f.tmp, "fresh-cache-"+f.aid()+"-*"))
	if len(left) != 0 {
		t.Errorf("read-back caches left: %v", left)
	}
}
