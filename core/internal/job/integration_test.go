//go:build integration

package job

import (
	"context"
	"fmt"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// TestRealPanelConfigRoundTrip backs up the panel configuration with the
// real restic into a local _server repository, then checks that the
// snapshot holds the file, the staging file is gone, the command got the
// repository key as PLESK_BACKUP_PASSWORD, and forget and check pass.
func TestRealPanelConfigRoundTrip(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := setup(t, "local")
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repos := t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	// The tar's content is the password it was given, so the test can
	// compare it with the key after a restic dump.
	withServer(t, &e, `printf 'password=%s\n' "$PLESK_BACKUP_PASSWORD" > "$2"`)
	r := e.BackupPanelConfig(ctx)
	if !r.OK || r.Snapshot == "" {
		t.Fatalf("%+v", r)
	}
	stagingEmpty(t, e)
	run, _, err := e.Runner(ServerSubscription())
	if err != nil {
		t.Fatal(err)
	}
	snaps, err := run.Snapshots(ctx, PanelConfigTag)
	if err != nil || len(snaps) != 1 || snaps[0].ID != r.Snapshot {
		t.Fatalf("%+v %v", snaps, err)
	}
	out := filepath.Join(e.StagingDir(), "panel-config-20261015T020000Z.tar")
	if len(snaps[0].Paths) != 1 || snaps[0].Paths[0] != out {
		t.Errorf("paths %q", snaps[0].Paths)
	}
	key, _ := os.ReadFile(filepath.Join(e.Cfg.KeysDir, "_server.key"))
	cmd := exec.Command(bin, "dump", r.Snapshot, out)
	cmd.Env = []string{"RESTIC_REPOSITORY=" + repos + "/_server", "RESTIC_PASSWORD_FILE=" + filepath.Join(e.Cfg.KeysDir, "_server.key"), "RESTIC_CACHE_DIR=" + t.TempDir()}
	got, err := cmd.Output()
	if err != nil || string(got) != "password="+strings.TrimSpace(string(key))+"\n" {
		t.Fatalf("dump %q %v", got, err)
	}
	if r := e.Forget(ctx, ServerSubscription()); !r.OK {
		t.Fatalf("%+v", r)
	}
	if r := e.Check(ctx, ServerSubscription(), ""); !r.OK {
		t.Fatalf("%+v", r)
	}
	// A failing command leaves no snapshot and no staging file.
	withServer(t, &e, `printf 'partial\n' > "$2"; exit 1`)
	if r := e.BackupPanelConfig(ctx); r.OK {
		t.Fatalf("%+v", r)
	}
	stagingEmpty(t, e)
	if snaps, err := run.Snapshots(ctx, PanelConfigTag); err != nil || len(snaps) != 1 {
		t.Fatalf("%+v %v", snaps, err)
	}
}

// TestRealUnreachableDestinationIsGivenUp runs the real restic and ssh
// against a TCP listener that accepts connections and never answers, as a
// stalled Storage Box would. Each of the first three subscriptions fails
// on ssh's ConnectTimeout, and the rest are not tried, so the run ends
// within a bound instead of hanging.
func TestRealUnreachableDestinationIsGivenUp(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	if _, err := exec.LookPath("ssh"); err != nil {
		t.Skip("no ssh on PATH")
	}
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	var held []net.Conn
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			held = append(held, c) // accepted, never answered
		}
	}()
	e, _, _ := setup(t, "local")
	sftpSubs(t, &e)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	d := e.Cfg.Destinations["d"]
	d.Repository = "sftp:relical@127.0.0.1:relical/{subscription}"
	d.SftpArgs = fmt.Sprintf("-p %d -o ConnectTimeout=2 -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null", ln.Addr().(*net.TCPAddr).Port)
	e.Cfg.Destinations["d"] = d
	e.Breaker = NewBreaker()
	start := time.Now()
	rs := e.BackupAll(context.Background(), "")
	if took := time.Since(start); took > 45*time.Second {
		t.Errorf("the run took %s", took)
	}
	if len(rs) != 5 {
		t.Fatalf("%+v", rs)
	}
	for i, r := range rs {
		if r.OK {
			t.Errorf("%d: %+v", i, r)
		}
		if notTried := strings.Contains(r.Error, "unreachable; not tried"); notTried != (i >= BreakerTrips) {
			t.Errorf("%d: %s", i, r.Error)
		}
	}
	if !strings.Contains(rs[0].Error, "timed out") {
		t.Errorf("first error: %s", rs[0].Error)
	}
}

// TestRealJobRunLeavesThe030ForgetAndCheckAlone runs a job with the real
// restic over a subscription outside the 0.3.0 scope (features []), at a
// destination other than the default. The job gives the subscription a
// key, but its 0.3.0 repository was never made: the nightly forget and
// the weekly check then report JobDestinationNote instead of failing,
// and create nothing there; the job's repository keeps its snapshot.
func TestRealJobRunLeavesThe030ForgetAndCheckAlone(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	// The fake mysqldump still logs, so its log stays in a temporary
	// directory; the real restic ignores FAKE_LOG.
	e.ExtraEnv = map[string]string{"FAKE_LOG": filepath.Join(t.TempDir(), "log")}
	old, jobs := t.TempDir(), t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: old + "/{subscription}", Prune: "local"}
	e.Cfg.Destinations["other"] = config.Destination{Repository: jobs + "/{subscription}", Prune: "local"}
	e.Job.Sources = []string{"db"}
	third := &e.Inv.Subscriptions[2]
	third.Features = []string{}
	third.Databases = []inventory.Database{{Type: "mysql", Name: "third_db"}}
	third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	e.Inv.Subscriptions[0].Jobs = nil
	rs := e.BackupJob(ctx)
	if len(rs) != 1 || !rs[0].OK || rs[0].Snapshot == "" {
		t.Fatalf("%+v", rs)
	}
	e.Job = nil
	sub := e.Inv.Subscriptions[2]
	for _, r := range append(e.ForgetAll(ctx, []inventory.Subscription{sub}), e.Check(ctx, sub, "")) {
		if !r.OK || r.Error != "" {
			t.Errorf("%+v", r)
		}
	}
	// Check of a subscription without units runs nothing; with a unit it
	// reaches restic, which finds no repository.
	sub.Features = []string{"db"}
	if r := e.Check(ctx, sub, ""); !r.OK || r.Note != JobDestinationNote {
		t.Errorf("check: %+v", r)
	}
	if r := e.Forget(ctx, sub); !r.OK || r.Note != JobDestinationNote {
		t.Errorf("forget with units: %+v", r)
	}
	if _, err := os.Stat(filepath.Join(old, "third.example.test")); !os.IsNotExist(err) {
		t.Errorf("a 0.3.0 repository was made: %v", err)
	}
	e.Job = &e.Cfg.Jobs[0]
	run, _, err := e.Runner(e.Inv.Subscriptions[2])
	if err != nil {
		t.Fatal(err)
	}
	if snaps, err := run.Snapshots(ctx, DBTag); err != nil || len(snaps) != 1 || snaps[0].ID != rs[0].Snapshot {
		t.Fatalf("job snapshots %+v %v", snaps, err)
	}
}
