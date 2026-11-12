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
	"github.com/wadejbeckett/relical/core/internal/restic"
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
// key, but its 0.3.0 repository was never made: the 0.3.0 forget then
// reports JobDestinationNote instead of failing, its check has no unit
// to check, and neither creates anything there; the job's repository
// keeps its snapshot.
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
	// Check of a subscription without units runs nothing. Once 0.3.0
	// covers it (a unit), its missing 0.3.0 repository is the 0.3.0
	// failure again: restic finds no repository and creates none.
	sub.Features = []string{"db"}
	if r := e.Check(ctx, sub, ""); r.OK || !strings.Contains(r.Error, "restic unlock: exit 10") || r.Note != "" {
		t.Errorf("check: %+v", r)
	}
	if r := e.Forget(ctx, sub); r.OK || !strings.Contains(r.Error, "restic unlock: exit 10") || r.Note != "" {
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

// TestRealJobRunRefusesToRecreateALostRepository proves with the real
// restic that a job's run whose repository at the job's destination has
// gone (the directory removed) after the job recorded a copy fails with
// "nothing was created" and leaves the place empty, instead of making a
// new repository there.
func TestRealJobRunRefusesToRecreateALostRepository(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = map[string]string{"FAKE_LOG": filepath.Join(t.TempDir(), "log")}
	jobs := t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: t.TempDir() + "/{subscription}", Prune: "local"}
	e.Cfg.Destinations["other"] = config.Destination{Repository: jobs + "/{subscription}", Prune: "local"}
	e.Job.Sources = []string{"db"}
	rs := e.BackupJob(ctx)
	if len(rs) != 1 || !rs[0].OK || rs[0].Snapshot == "" {
		t.Fatalf("first run: %+v", rs)
	}
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	repo := filepath.Join(jobs, "example.test")
	if err := os.RemoveAll(repo); err != nil {
		t.Fatal(err)
	}
	rs = e.BackupJob(ctx)
	if len(rs) != 1 || rs[0].OK || !strings.Contains(rs[0].Error, "nothing was created") {
		t.Fatalf("lost repository: %+v", rs)
	}
	if _, err := os.Stat(repo); !os.IsNotExist(err) {
		t.Errorf("a new repository was made: %v", err)
	}
}

// TestRealForgetKeepsEachOthersCopies proves the two forget guards and
// the host filter with the real restic, in one repository that holds
// 0.3.0 snapshots, j1's and j2's snapshots of this server, and j1's
// snapshots made under another server id: the 0.3.0 forget removes no
// job snapshot (--keep-tag relical-job), and forget --job removes none
// of the 0.3.0 snapshots, none of the other job's and none of the other
// host's (--tag job:<id> --host <server_id>). The job forgets run both
// before the 0.3.0 forget (this host's three 0.3.0 snapshots there) and
// after it (its newest one left), and each time this host's 0.3.0
// snapshots are counted unchanged. The 0.3.0 forget still considers
// every host's 0.3.0 snapshots, as it always has.
func TestRealForgetKeepsEachOthersCopies(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	// One repository for every run: the 0.3.0 destination and both jobs'.
	repos := t.TempDir()
	for _, d := range []string{"d", "other"} {
		e.Cfg.Destinations[d] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	}
	keepLast := config.Keep{Last: 1}
	e.Cfg.Jobs[0].Keep, e.Cfg.Jobs[1].Keep = keepLast, keepLast
	e.Cfg.Retention = config.Retention{Last: 1}
	sub := &e.Inv.Subscriptions[0]
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}}
	e.Inv.Subscriptions = e.Inv.Subscriptions[:1]

	e.Job = nil
	run, err := e.openRepo(ctx, *sub)
	if err != nil {
		t.Fatal(err)
	}
	src := t.TempDir()
	if err := os.WriteFile(filepath.Join(src, "index.html"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	other := run
	other.Host = "other-host.example.test"
	kinds := []struct {
		name string
		r    restic.Runner
		tags []string
	}{
		{"0.3.0 other host", other, []string{FilesTag}},
		{"0.3.0", run, []string{FilesTag}},
		{"j1", run, []string{FilesTag, "job:j1", JobTag}},
		{"j2", run, []string{FilesTag, "job:j2", JobTag}},
		{"j1 other host", other, []string{FilesTag, "job:j1", JobTag}},
	}
	// Each kind on its own days, so the newest of a group is never a tie:
	// this host's 0.3.0 snapshots are the newest 0.3.0 ones, so the 0.3.0
	// forget (Last 1, every host) leaves one of them, and j1's of the
	// other host are newer than j1's of this one.
	for i, k := range kinds {
		for day := 1; day <= 3; day++ {
			at := fmt.Sprintf("2026-10-%02d 02:00:00", 3*i+day)
			if _, err := k.r.Backup(ctx, []string{src}, k.tags, nil, "--time", at); err != nil {
				t.Fatalf("%s %s: %v", k.name, at, err)
			}
		}
	}
	count := func() map[string]int {
		t.Helper()
		snaps, err := run.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		n := map[string]int{}
		for _, s := range snaps {
			kind := "0.3.0"
			for _, tag := range s.Tags {
				if strings.HasPrefix(tag, JobTagPrefix) {
					kind = strings.TrimPrefix(tag, JobTagPrefix)
				}
			}
			if s.Hostname != e.Cfg.ServerID {
				kind += " other host"
			}
			n[kind]++
		}
		return n
	}
	want := func(step string, w map[string]int) {
		t.Helper()
		got := count()
		for _, k := range []string{"0.3.0", "0.3.0 other host", "j1", "j2", "j1 other host"} {
			if got[k] != w[k] {
				t.Errorf("%s: %s has %d snapshots, want %d (%v)", step, k, got[k], w[k], got)
			}
		}
	}
	want("before", map[string]int{"0.3.0": 3, "0.3.0 other host": 3, "j1": 3, "j2": 3, "j1 other host": 3})

	j1, j2 := e.Cfg.Jobs[0], e.Cfg.Jobs[1]
	forgetJob := func(step string, j *config.Job) {
		t.Helper()
		e.Job = j
		if rs := e.ForgetJob(ctx); len(rs) != 1 || !rs[0].OK || rs[0].Note != "" {
			t.Fatalf("%s: %+v", step, rs)
		}
	}

	// j1 with a subscription retention of Inventory::KEEP_EVERYTHING
	// removes nothing.
	everything := config.Retention{Hourly: 10000, Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	sub.Jobs[0].Retention = &everything
	forgetJob("j1 keep everything", &j1)
	want("after j1 with keep everything", map[string]int{"0.3.0": 3, "0.3.0 other host": 3, "j1": 3, "j2": 3, "j1 other host": 3})

	// j1 with its Keep (Last 1) thins only its own snapshots of this
	// host: all three of this host's 0.3.0 snapshots stay.
	sub.Jobs[0].Retention = nil
	forgetJob("j1", &j1)
	want("after j1's forget", map[string]int{"0.3.0": 3, "0.3.0 other host": 3, "j1": 1, "j2": 3, "j1 other host": 3})

	// j2 likewise; j1's remaining copy, the 0.3.0 ones and the other
	// host's stay.
	forgetJob("j2", &j2)
	want("after j2's forget", map[string]int{"0.3.0": 3, "0.3.0 other host": 3, "j1": 1, "j2": 1, "j1 other host": 3})

	// The nightly 0.3.0 forget (Last 1, every host, grouped by tags)
	// thins its own group to this host's newest and keeps every job
	// snapshot.
	e.Job = nil
	if r := e.Forget(ctx, *sub); !r.OK {
		t.Fatalf("0.3.0 forget: %+v", r)
	}
	afterNightly := map[string]int{"0.3.0": 1, "0.3.0 other host": 0, "j1": 1, "j2": 1, "j1 other host": 3}
	want("after the 0.3.0 forget", afterNightly)

	// The job forgets again: this host's last 0.3.0 snapshot stays.
	forgetJob("j1 again", &j1)
	forgetJob("j2 again", &j2)
	want("after the second job forgets", afterNightly)

	// The 0.3.0 forget again: still no job snapshot goes.
	e.Job = nil
	if r := e.Forget(ctx, *sub); !r.OK {
		t.Fatalf("0.3.0 forget: %+v", r)
	}
	want("after the second 0.3.0 forget", afterNightly)
	if r := e.Check(ctx, *sub, ""); !r.OK {
		t.Fatalf("check: %+v", r)
	}
}
