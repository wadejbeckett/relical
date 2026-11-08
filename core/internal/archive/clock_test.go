package archive

import (
	"context"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/job"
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

// ProbeTime reads the destination's time now: one batch puts a probe
// into the archive's directory, reads it back with its times ("get -p")
// into a directory of the archive's state directory, and removes it;
// nothing is left at either end. The time is the one the destination
// gave the probe, whatever the age of the snapshot files.
func TestProbeTime(t *testing.T) {
	p := Paths{Keys: t.TempDir(), State: testutil.PlainTempDir(t)}
	if err := os.MkdirAll(p.Dir(aid1), 0o700); err != nil {
		t.Fatal(err)
	}
	old := time.Now().Add(-5 * time.Hour)
	near := func(got time.Time) bool { d := time.Since(got); return d > -5*time.Second && d < time.Minute }

	root := testutil.PlainTempDir(t)
	tg, err := destination.Build(config.Destination{Repository: root + "/{subscription}", ArchiveRepository: root + "/_archive/{archive}"}, destination.RoleArchive, aid1)
	if err != nil {
		t.Fatal(err)
	}
	snaps := filepath.Join(tg.Transport.Dir, "snapshots")
	os.MkdirAll(snaps, 0o700)
	f := filepath.Join(snaps, strings.Repeat("ab", 32))
	os.WriteFile(f, []byte("{}"), 0o600)
	os.Chtimes(f, old, old)
	got, err := ProbeTime(context.Background(), sftpbatch.Runner{}, tg.Transport, p, aid1)
	if err != nil || !near(got) {
		t.Errorf("local: %s %v", got, err)
	}
	if es, _ := os.ReadDir(tg.Transport.Dir); len(es) != 1 || es[0].Name() != "snapshots" {
		t.Errorf("left in the archive's directory: %v", es)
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
	rdir := filepath.Join(fake.Root, sg.Transport.Dir)
	os.MkdirAll(filepath.Join(rdir, "snapshots"), 0o700)
	rf := filepath.Join(rdir, "snapshots", strings.Repeat("ab", 32))
	os.WriteFile(rf, []byte("{}"), 0o600)
	os.Chtimes(rf, old, old)
	got, err = ProbeTime(context.Background(), sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}, sg.Transport, p, aid1)
	if err != nil || !near(got) {
		t.Errorf("sftp: %s %v", got, err)
	}
	b := fake.Batches()
	if len(b) != 1 {
		t.Fatalf("batches %q", b)
	}
	d, s := regexp.QuoteMeta(sg.Transport.Dir), regexp.QuoteMeta(p.Dir(aid1))
	want := regexp.MustCompile(`^put ` + s + `/(clock-[0-9a-f]{12})/probe ` + d + `/(clock-[0-9a-f]{12})\n` +
		`get -p ` + d + `/clock-[0-9a-f]{12} ` + s + `/clock-[0-9a-f]{12}/back\nrm ` + d + `/clock-[0-9a-f]{12}\n$`)
	if m := want.FindStringSubmatch(b[0]); m == nil || m[1] != m[2] || strings.Count(b[0], m[1]) != 5 {
		t.Errorf("batch %q", b[0])
	}
	if es, _ := os.ReadDir(rdir); len(es) != 1 {
		t.Errorf("left at the destination: %v", es)
	}
	if es, _ := os.ReadDir(p.Dir(aid1)); len(es) != 0 {
		t.Errorf("left in the state directory: %v", es)
	}

	// The time is the one the destination gave the probe it received,
	// not the local probe's nor the local clock's.
	given := time.Date(2020, 1, 2, 3, 4, 5, 0, time.UTC)
	fake.Env["FAKE_SFTP_PUT_MTIME"] = strconv.FormatInt(given.Unix(), 10)
	got, err = ProbeTime(context.Background(), sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}, sg.Transport, p, aid1)
	if err != nil || !got.Equal(given) {
		t.Errorf("sftp, a server clock of %s: %s %v", given, got, err)
	}
	delete(fake.Env, "FAKE_SFTP_PUT_MTIME")

	// A batch that fails gives no time and leaves nothing in the state
	// directory.
	fake.Env["FAKE_SFTP_FAIL"] = "get"
	if _, err := ProbeTime(context.Background(), sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}, sg.Transport, p, aid1); err == nil {
		t.Error("a failed batch gave a time")
	}
	if es, _ := os.ReadDir(p.Dir(aid1)); len(es) != 0 {
		t.Errorf("left in the state directory: %v", es)
	}
}

// Removal measures the skew through ProbeTime against the server's
// clock: a destination whose clock reads two hours ahead of the server's
// stops removal, one that agrees lets it run.
func TestRemovalClockThroughTheProbe(t *testing.T) {
	for _, c := range []struct {
		name  string
		ahead time.Duration
		state string
	}{
		{"destination two hours ahead", 2 * time.Hour, job.RemovalSkipped},
		{"destination agrees", 0, job.RemovalDone},
	} {
		t.Run(c.name, func(t *testing.T) {
			x := newRmFix(t)
			m := x.deliver("INBOX", "old message\n", x.old(), "S")
			x.ready()
			fake := testutil.NewFakeSftp(t)
			x.env.DestTime = func(ctx context.Context, aid string) (time.Time, error) {
				sg, err := destination.Build(config.Destination{
					Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
					ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
					SftpArgs:          "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o BatchMode=yes",
					Prune:             "local"}, destination.RoleArchive, aid)
				if err != nil {
					return time.Time{}, err
				}
				if err := os.MkdirAll(filepath.Join(fake.Root, sg.Transport.Dir), 0o700); err != nil {
					return time.Time{}, err
				}
				fake.Env["FAKE_SFTP_PUT_MTIME"] = strconv.FormatInt(x.f.clock.Add(c.ahead).Unix(), 10)
				return ProbeTime(ctx, sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}, sg.Transport, x.f.p, aid)
			}
			r := x.one()
			rm := r.Archive.Removal
			if rm.State != c.state || r.Archive.ClockSkewSeconds == nil || *r.Archive.ClockSkewSeconds != int64(-c.ahead/time.Second) {
				t.Fatalf("removal %+v, skew %v", rm, r.Archive.ClockSkewSeconds)
			}
			if c.ahead != 0 && (rm.Reason != "the server clock and the destination's differ by -7200 seconds, more than max_clock_skew_seconds (3600)" || !x.has("INBOX", m)) {
				t.Errorf("removal %+v", rm)
			}
			if c.ahead == 0 && (rm.Removed != 1 || x.has("INBOX", m)) {
				t.Errorf("removal %+v", rm)
			}
			if len(fake.Batches()) != 1 {
				t.Errorf("batches %q", fake.Batches())
			}
		})
	}
}
