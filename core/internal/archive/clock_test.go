package archive

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The clock check (R0.4): the server's real clock within
// max_clock_skew_seconds of the destination's time, either way, and not
// earlier than the newest snapshot.
func TestClockSkew(t *testing.T) {
	now := t0
	for _, c := range []struct {
		name         string
		dest, newest time.Time
		skew         int64
		bad          string
	}{
		{"agrees", now.Add(-30 * time.Second), now.Add(-time.Minute), 30, ""},
		{"at the limit", now.Add(-time.Hour), now.Add(-2 * time.Hour), 3600, ""},
		{"server ahead", now.Add(-time.Hour - time.Second), now.Add(-2 * time.Hour), 3601, "differ by 3601 seconds"},
		{"server behind", now.Add(time.Hour + time.Second), now.Add(-2 * time.Hour), -3601, "differ by -3601 seconds"},
		{"behind the newest snapshot", now, now.Add(time.Second), 0, "is earlier than the newest snapshot"},
		{"no time", time.Time{}, now, 0, "gave no time"},
	} {
		skew, err := clockSkew(now, c.dest, c.newest, 3600)
		if c.bad == "" && (err != nil || skew != c.skew) || c.bad != "" && (err == nil || !strings.Contains(err.Error(), c.bad)) {
			t.Errorf("%s: %d %v", c.name, skew, err)
		}
		if c.bad != "" && !c.dest.IsZero() && skew != c.skew {
			t.Errorf("%s: skew %d, want %d", c.name, skew, c.skew)
		}
	}
}

// SnapshotFileTime reads the destination's time of a snapshot file: by
// stat on a local destination, by "get -p" over sftp into a directory of
// the archive's state directory that it removes again.
func TestSnapshotFileTime(t *testing.T) {
	id := strings.Repeat("ab", 32)
	when := time.Date(2026, 11, 6, 3, 41, 12, 0, time.UTC)
	p := Paths{Keys: t.TempDir(), State: testutil.PlainTempDir(t)}
	if err := os.MkdirAll(p.Dir(aid1), 0o700); err != nil {
		t.Fatal(err)
	}

	root := testutil.PlainTempDir(t)
	tg, err := destination.Build(config.Destination{Repository: root + "/{subscription}", ArchiveRepository: root + "/_archive/{archive}"}, destination.RoleArchive, aid1)
	if err != nil {
		t.Fatal(err)
	}
	os.MkdirAll(filepath.Join(tg.Transport.Dir, "snapshots"), 0o700)
	f := filepath.Join(tg.Transport.Dir, "snapshots", id)
	os.WriteFile(f, []byte("{}"), 0o600)
	os.Chtimes(f, when, when)
	got, err := SnapshotFileTime(context.Background(), sftpbatch.Runner{}, tg.Transport, p, aid1, id)
	if err != nil || !got.Equal(when) {
		t.Errorf("local: %s %v", got, err)
	}
	if _, err := SnapshotFileTime(context.Background(), sftpbatch.Runner{}, tg.Transport, p, aid1, strings.Repeat("cd", 32)); err == nil {
		t.Error("a missing snapshot file gave a time")
	}
	if _, err := SnapshotFileTime(context.Background(), sftpbatch.Runner{}, tg.Transport, p, aid1, "../x"); err == nil {
		t.Error("a snapshot id that is not one was used")
	}

	fake := testutil.NewFakeSftp(t)
	sg, err := destination.Build(config.Destination{
		Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
		ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
		SftpArgs:          "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o BatchMode=yes",
		Prune:             "local"}, destination.RoleArchive, aid1)
	if err != nil {
		t.Fatal(err)
	}
	rf := filepath.Join(fake.Root, sg.Transport.Dir, "snapshots", id)
	os.MkdirAll(filepath.Dir(rf), 0o700)
	os.WriteFile(rf, []byte("{}"), 0o600)
	os.Chtimes(rf, when, when)
	got, err = SnapshotFileTime(context.Background(), sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}, sg.Transport, p, aid1, id)
	if err != nil || !got.Equal(when) {
		t.Errorf("sftp: %s %v", got, err)
	}
	if b := fake.Batches(); len(b) != 1 || !strings.HasPrefix(b[0], "get -p "+sg.Transport.Dir+"/snapshots/"+id+" "+p.Dir(aid1)+"/clock-") {
		t.Errorf("batch %q", b)
	}
	if es, _ := os.ReadDir(p.Dir(aid1)); len(es) != 0 {
		t.Errorf("left in the state directory: %v", es)
	}
}
