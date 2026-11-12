//go:build integration

package job

import (
	"bytes"
	"context"
	"crypto/rand"
	"fmt"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"sync"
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

	// j1 with a subscription retention of 10000 of each (the extension's
	// Inventory::KEEP_EVERYTHING, with hourly too) removes nothing.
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

// TestRealKeepEverythingKeepsEveryCopy proves Keep everything (archive)
// with the real restic, in one repository shared by 0.3.0 snapshots, j1
// (Keep table Last 1), j3 (Keep everything) and the copies of a second
// host (0.3.0, j1 and j3). Three rounds each run backup --job j3 with its
// forget, then backup --job j1 with its forget and prune; each j1 round
// also stores a file only j1 has, so its prunes have data to remove. Then
// the 0.3.0 forget --all thins two 0.3.0 snapshots of this server that its
// retention does not keep (each the older of two on one day, holding a
// file of its own) and prunes their data. The repository's snapshot ids,
// listed by job and host with restic snapshots --json (not exit codes),
// are exactly what they were plus the new j3 ones and less those two
// 0.3.0 ones, j1 keeps its newest, the repository's data shrinks by the
// two files (so the 0.3.0 prune ran), and the first j3 copy, whose data
// j1's first copy also held until it was forgotten and pruned, restores
// byte for byte and the repository checks clean with all its data read.
func TestRealKeepEverythingKeepsEveryCopy(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repos := t.TempDir()
	for _, d := range []string{"d", "other"} {
		e.Cfg.Destinations[d] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	}
	// The 0.3.0 retention (grouped by tags, so across hosts) keeps the
	// newest 0.3.0 snapshot of each of the six days seeded below (and, as
	// restic does while a count is not used up, the oldest of all); only
	// the two older ones on 2 and 3 October go.
	e.Cfg.Retention = config.Retention{Daily: 14, Weekly: 8, Monthly: 12}
	j1 := e.Cfg.Jobs[0]
	j1.Sources, j1.Keep = []string{"files"}, config.Keep{Last: 1}
	j3 := j1
	j3.ID, j3.Name, j3.Keep = "j3", "Site archive", config.Keep{Everything: true}
	e.Cfg.Jobs = []config.Job{j1, j3}
	src := t.TempDir()
	sub := &e.Inv.Subscriptions[0]
	sub.Features, sub.Files, sub.FileExcludes = []string{"files"}, []string{src}, nil
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j3"}}
	e.Inv.Subscriptions = e.Inv.Subscriptions[:1]

	e.Job = nil
	run, err := e.openRepo(ctx, *sub)
	if err != nil {
		t.Fatal(err)
	}
	write := func(name string, b []byte) {
		t.Helper()
		if err := os.WriteFile(filepath.Join(src, name), b, 0o644); err != nil {
			t.Fatal(err)
		}
	}
	random := func(n int) []byte {
		t.Helper()
		b := make([]byte, n)
		if _, err := rand.Read(b); err != nil {
			t.Fatal(err)
		}
		return b
	}
	write("index.html", []byte("before the jobs"))
	other := run
	other.Host = "other-host.example.test"
	seeds := []struct {
		r    restic.Runner
		tags []string
	}{
		{run, []string{FilesTag}},
		{other, []string{FilesTag}},
		{other, []string{FilesTag, "job:j1", JobTag}},
		{other, []string{FilesTag, "job:j3", JobTag}},
	}
	for i, k := range seeds {
		for day := 1; day <= 3; day++ {
			at := fmt.Sprintf("2026-10-%02d 02:00:00", 3*i+day)
			if _, err := k.r.Backup(ctx, []string{src}, k.tags, nil, "--time", at); err != nil {
				t.Fatalf("seed %d %s: %v", i, at, err)
			}
		}
	}
	// ids lists the repository's snapshot ids by kind: the job (or
	// "0.3.0"), and " other host" for another server id.
	ids := func() map[string][]string {
		t.Helper()
		snaps, err := run.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		out := map[string][]string{}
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
			out[kind] = append(out[kind], s.ID)
		}
		for _, v := range out {
			sort.Strings(v)
		}
		return out
	}
	// Two 0.3.0 snapshots of this server that the 0.3.0 forget thins: each
	// is the older of two on its day (not the oldest of all, which restic
	// keeps) and alone holds a file of 1 MiB, so the 0.3.0 prune has their
	// data to remove.
	var doomed []string
	for day := 2; day <= 3; day++ {
		write("doomed.bin", random(1<<20))
		sum, err := run.Backup(ctx, []string{src}, []string{FilesTag}, nil, "--time", fmt.Sprintf("2026-10-%02d 01:00:00", day))
		if err != nil || sum.SnapshotID == "" {
			t.Fatalf("doomed seed %d: %v", day, err)
		}
		doomed = append(doomed, sum.SnapshotID)
	}
	if err := os.Remove(filepath.Join(src, "doomed.bin")); err != nil {
		t.Fatal(err)
	}
	isDoomed := func(id string) bool {
		for _, d := range doomed {
			if strings.HasPrefix(d, id) || strings.HasPrefix(id, d) {
				return true
			}
		}
		return false
	}
	before := ids()
	var kept030 []string
	for _, id := range before["0.3.0"] {
		if !isDoomed(id) {
			kept030 = append(kept030, id)
		}
	}
	if len(before["0.3.0"]) != 5 || len(kept030) != 3 {
		t.Fatalf("before: 0.3.0 %v, doomed %v", before["0.3.0"], doomed)
	}
	for _, k := range []string{"0.3.0 other host", "j1 other host", "j3 other host"} {
		if len(before[k]) != 3 {
			t.Fatalf("before: %s has %d snapshots: %v", k, len(before[k]), before)
		}
	}
	// dataSize is the size of the repository's data packs.
	dataSize := func() int64 {
		t.Helper()
		var n int64
		err := filepath.Walk(filepath.Join(repos, sub.Name, "data"), func(_ string, fi os.FileInfo, err error) error {
			if err != nil {
				return err
			}
			if fi.Mode().IsRegular() {
				n += fi.Size()
			}
			return nil
		})
		if err != nil {
			t.Fatal(err)
		}
		return n
	}
	if len(before["j1"])+len(before["j3"]) != 0 {
		t.Fatalf("before: %v", before)
	}

	backupAndForget := func(j *config.Job) string {
		t.Helper()
		e.Job = j
		rs := e.BackupJob(ctx)
		if len(rs) != 1 || !rs[0].OK || rs[0].Snapshot == "" {
			t.Fatalf("backup --job %s: %+v", j.ID, rs)
		}
		fs := e.ForgetJob(ctx)
		if len(fs) != 1 || !fs[0].OK || fs[0].Error != "" {
			t.Fatalf("forget --job %s: %+v", j.ID, fs)
		}
		if j.Keep.Everything != (fs[0].Note == KeepEverythingNote) {
			t.Fatalf("forget --job %s: note %q", j.ID, fs[0].Note)
		}
		return rs[0].Snapshot
	}
	var j3IDs []string
	var lastJ1 string
	var first map[string][]byte
	for round := 1; round <= 3; round++ {
		files := map[string][]byte{"index.html": []byte(fmt.Sprintf("round %d", round)), "data.bin": random(512 << 10)}
		for name, b := range files {
			write(name, b)
		}
		if round == 1 {
			first = files
		}
		j3IDs = append(j3IDs, backupAndForget(&j3))
		write("j1-only.bin", random(256<<10))
		lastJ1 = backupAndForget(&j1)
		if err := os.Remove(filepath.Join(src, "j1-only.bin")); err != nil {
			t.Fatal(err)
		}
		if got := ids(); len(got["j1"]) != 1 || len(got["j3"]) != round {
			t.Fatalf("round %d: %v", round, got)
		}
	}
	e.Job = nil
	sizeBefore := dataSize()
	if rs := e.ForgetAll(ctx, e.Inv.Subscriptions); len(rs) != 1 || !rs[0].OK {
		t.Fatalf("0.3.0 forget --all: %+v", rs)
	}
	if gone := sizeBefore - dataSize(); gone < 3<<19 {
		t.Errorf("the 0.3.0 prune removed %d bytes of data, want at least %d of the two doomed files' %d", gone, 3<<19, 2<<20)
	}

	after := ids()
	full := func(short []string) []string {
		t.Helper()
		var out []string
		for _, s := range short {
			for _, id := range after["j3"] {
				if strings.HasPrefix(id, s) {
					out = append(out, id)
				}
			}
		}
		sort.Strings(out)
		return out
	}
	wantJ3 := full(j3IDs)
	if len(wantJ3) != 3 || !reflect.DeepEqual(after["j3"], wantJ3) {
		t.Errorf("j3's snapshots are %v, want its three copies %v", after["j3"], j3IDs)
	}
	if !reflect.DeepEqual(after["0.3.0"], kept030) {
		t.Errorf("0.3.0: %v, want the kept %v (before %v, doomed %v)", after["0.3.0"], kept030, before["0.3.0"], doomed)
	}
	for _, k := range []string{"0.3.0 other host", "j1 other host", "j3 other host"} {
		if !reflect.DeepEqual(after[k], before[k]) {
			t.Errorf("%s: %v, before %v", k, after[k], before[k])
		}
	}
	if len(after["j1"]) != 1 || !strings.HasPrefix(after["j1"][0], lastJ1) {
		t.Errorf("j1 keeps %v, want its newest %s", after["j1"], lastJ1)
	}
	if len(after) != 6 {
		t.Errorf("kinds %v", after)
	}

	// The first j3 copy restores byte for byte: its data outlived j1's
	// prunes (which removed j1's first copy, holding the same data) and
	// the 0.3.0 one (which removed the doomed snapshots' data).
	firstJ3 := full(j3IDs[:1])
	if len(firstJ3) != 1 {
		t.Fatalf("j3's first copy %s is gone: %v", j3IDs[0], after["j3"])
	}
	target := t.TempDir()
	if err := run.Restore(ctx, firstJ3[0], target, nil); err != nil {
		t.Fatal(err)
	}
	for name, want := range first {
		got, err := os.ReadFile(filepath.Join(target, src, name))
		if err != nil || !bytes.Equal(got, want) {
			t.Errorf("%s restored from j3's first copy differs (%d bytes, want %d): %v", name, len(got), len(want), err)
		}
	}
	if _, err := os.Stat(filepath.Join(target, src, "j1-only.bin")); !os.IsNotExist(err) {
		t.Errorf("j3's first copy holds j1's file: %v", err)
	}
	if err := run.Check(ctx, "100%"); err != nil {
		t.Errorf("check: %v", err)
	}
}

// TestRealHourlyOnDailyRuns proves with the real restic what a Keep table
// with Hourly does on a job that runs daily (design R11, G13: "With Runs
// daily, Hourly keeps that many of the newest copies."). 40 copies tagged
// job:j1, one a day at 01:00 local time on 40 days, are thinned by
// forget --job j1. restic walks the snapshots from the newest and keeps
// one when its period (hour, day, ...) differs from the last kept for a
// rule whose count is not used up, every rule counting at once; each
// daily copy is in an hour and a day of its own. So:
//   - Hourly 24, the rest 0: the 24 newest each fill an hour; 24 stay.
//   - Hourly 5, Daily 7: the 5 newest count for Hourly and for Daily
//     (Daily 7 then has 2 left), the 6th and 7th for Daily alone; the 7
//     newest stay, not 12.
func TestRealHourlyOnDailyRuns(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	template := t.TempDir()
	var made []string
	for _, c := range []struct {
		name string
		keep config.Keep
		want int
	}{
		{"Hourly 24", config.Keep{Hourly: 24}, 24},
		{"Hourly 5, Daily 7", config.Keep{Hourly: 5, Daily: 7}, 7},
	} {
		e, _, _ := jobEnv(t)
		e.Cfg.ResticBin = bin
		e.ExtraEnv = nil
		e.Cfg.KeysDir = filepath.Join(template, "keys")
		repos := t.TempDir()
		e.Cfg.Destinations["other"] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
		e.Job.Keep = c.keep
		sub := e.Inv.Subscriptions[0]
		e.Inv.Subscriptions = e.Inv.Subscriptions[:1]
		if made == nil {
			// The 40 daily copies, made once in the template repository.
			if err := os.MkdirAll(e.Cfg.KeysDir, 0o700); err != nil {
				t.Fatal(err)
			}
			e.Cfg.Destinations["other"] = config.Destination{Repository: template + "/{subscription}", Prune: "local"}
			run, err := e.openRepo(ctx, sub)
			if err != nil {
				t.Fatal(err)
			}
			src := t.TempDir()
			day := time.Date(2026, 9, 1, 1, 0, 0, 0, time.Local)
			for i := 0; i < 40; i++ {
				if err := os.WriteFile(filepath.Join(src, "index.html"), []byte(fmt.Sprintf("day %d", i)), 0o644); err != nil {
					t.Fatal(err)
				}
				at := day.AddDate(0, 0, i).Format("2006-01-02 15:04:05")
				s, err := run.Backup(ctx, []string{src}, []string{FilesTag, "job:j1", JobTag}, nil, "--time", at)
				if err != nil {
					t.Fatalf("%s: %v", at, err)
				}
				made = append(made, s.SnapshotID)
			}
			e.Cfg.Destinations["other"] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
		}
		if out, err := exec.Command("cp", "-a", filepath.Join(template, sub.Name), filepath.Join(repos, sub.Name)).CombinedOutput(); err != nil {
			t.Fatalf("%s: %v", out, err)
		}
		run, _, err := e.Runner(sub)
		if err != nil {
			t.Fatal(err)
		}
		snaps, err := run.Snapshots(ctx, "job:j1")
		if err != nil || len(snaps) != 40 {
			t.Fatalf("%s: %d snapshots before, %v", c.name, len(snaps), err)
		}
		// Every copy at 01:00 local time on a day of its own.
		days := map[string]bool{}
		for _, s := range snaps {
			l := s.Time.Local()
			if l.Hour() != 1 || l.Minute() != 0 {
				t.Fatalf("%s: a copy at %v", c.name, l)
			}
			days[l.Format("2006-01-02")] = true
		}
		if len(days) != 40 {
			t.Fatalf("%s: %d days", c.name, len(days))
		}
		if rs := e.ForgetJob(ctx); len(rs) != 1 || !rs[0].OK || rs[0].Note != "" {
			t.Fatalf("%s: %+v", c.name, rs)
		}
		snaps, err = run.Snapshots(ctx, "job:j1")
		if err != nil {
			t.Fatal(err)
		}
		var kept []string
		for _, s := range snaps {
			kept = append(kept, s.ID)
		}
		sort.Strings(kept)
		var newest []string
		for _, id := range made[40-c.want:] {
			for _, s := range snaps {
				if strings.HasPrefix(s.ID, id) {
					newest = append(newest, s.ID)
				}
			}
		}
		sort.Strings(newest)
		if len(kept) != c.want || !reflect.DeepEqual(kept, newest) {
			t.Errorf("%s keeps %d copies %v, want the %d newest %v", c.name, len(kept), kept, c.want, made[40-c.want:])
		}
	}
}

// TestRealRepositoryLockLetsJobsOverlap proves the repository lock with
// the real restic on one subscription's repository, shared by the 0.3.0
// runs, three jobs and a second host:
//
//   - The backups of j1 (Website files and Databases) and j2 (Databases)
//     overlap: each is held inside its database dump, with restic's own
//     lock on the repository, until both have started. Meanwhile j3's
//     forget with prune is started: it waits for them (the wait is a note)
//     instead of meeting restic's lock and failing after --retry-lock,
//     runs once they have finished, and none of the three fails.
//   - The 0.3.0 forget --all with prune holds the repository (held at the
//     start of its restic forget); j2's backup started meanwhile waits,
//     then succeeds.
//
// After all of it the repository's snapshot ids, listed with restic
// snapshots --json, are exactly those before for the 0.3.0 runs, for the
// second host and for j1 and j2 (plus the copies their backups made),
// j3's forget has thinned only j3's own copies of this host to its
// newest, and the oldest copy of every kind restores byte for byte.
func TestRealRepositoryLockLetsJobsOverlap(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	old := RepoLockPoll
	RepoLockPoll = 20 * time.Millisecond
	t.Cleanup(func() { RepoLockPoll = old })
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repos := t.TempDir()
	for _, d := range []string{"d", "other"} {
		e.Cfg.Destinations[d] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	}
	// Every 0.3.0 snapshot below is on a day of its own, so this
	// retention keeps them all: the 0.3.0 forget removes nothing, and
	// the test proves it waits and others wait for it.
	e.Cfg.Retention = config.Retention{Daily: 14, Weekly: 8, Monthly: 12}
	j1 := e.Cfg.Jobs[0]
	j1.Sources, j1.Keep = []string{"files", "db"}, config.Keep{Last: 1}
	j2 := j1
	j2.ID, j2.Name, j2.Sources = "j2", "Databases", []string{"db"}
	j3 := j1
	j3.ID, j3.Name, j3.Sources = "j3", "Site files", []string{"files"}
	e.Cfg.Jobs = []config.Job{j1, j2, j3}
	src := t.TempDir()
	sub := &e.Inv.Subscriptions[0]
	sub.Features, sub.Files, sub.FileExcludes = []string{"files"}, []string{src}, nil
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}, {ID: "j3"}}
	e.Inv.Subscriptions = e.Inv.Subscriptions[:1]

	// The database dump waits in gate until gate/open exists, after
	// writing gate/started.<pid>, so the test can hold a backup inside
	// restic with restic's lock taken. A test that fails leaves no dump
	// waiting: the scripts stop waiting once gate is removed.
	gate := t.TempDir()
	dump := filepath.Join(t.TempDir(), "mysqldump")
	if err := os.WriteFile(dump, []byte("#!/bin/sh\nfor a in \"$@\"; do db=\"$a\"; done\ntouch '"+gate+"'/started.$$\n"+
		"while [ -d '"+gate+"' ] && [ ! -e '"+gate+"/open' ]; do sleep 0.05; done\nprintf -- '-- dump of %s\\n' \"$db\"\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	e.Cfg.MysqldumpBin = dump
	started := func() int {
		m, _ := filepath.Glob(filepath.Join(gate, "started.*"))
		return len(m)
	}
	waitFor := func(what string, cond func() bool) {
		t.Helper()
		for end := time.Now().Add(2 * time.Minute); !cond(); time.Sleep(20 * time.Millisecond) {
			if time.Now().After(end) {
				t.Fatalf("timed out waiting for %s", what)
			}
		}
	}

	e.Job = nil
	run, err := e.openRepo(ctx, *sub)
	if err != nil {
		t.Fatal(err)
	}
	other := run
	other.Host = "other-host.example.test"
	seeds := []struct {
		kind string
		r    restic.Runner
		tags []string
	}{
		{"0.3.0", run, []string{FilesTag}},
		{"0.3.0 other host", other, []string{FilesTag}},
		{"j1", run, []string{FilesTag, "job:j1", JobTag}},
		{"j2", run, []string{FilesTag, "job:j2", JobTag}},
		{"j3", run, []string{FilesTag, "job:j3", JobTag}},
		{"j3 other host", other, []string{FilesTag, "job:j3", JobTag}},
	}
	// Each kind's copies hold a file of their own, so a restore shows
	// that the oldest copy of each kind kept its data.
	oldest, newestSeed := map[string]string{}, map[string]string{}
	content := map[string][]byte{}
	for i, k := range seeds {
		b := make([]byte, 256<<10)
		if _, err := rand.Read(b); err != nil {
			t.Fatal(err)
		}
		content[k.kind] = b
		if err := os.WriteFile(filepath.Join(src, "data.bin"), b, 0o644); err != nil {
			t.Fatal(err)
		}
		for day := 1; day <= 3; day++ {
			sum, err := k.r.Backup(ctx, []string{src}, k.tags, nil, "--time", fmt.Sprintf("2026-10-%02d 02:00:00", 3*i+day))
			if err != nil {
				t.Fatalf("seed %s: %v", k.kind, err)
			}
			if day == 1 {
				oldest[k.kind] = sum.SnapshotID
			}
			newestSeed[k.kind] = sum.SnapshotID
		}
	}
	ids := func() map[string][]string {
		t.Helper()
		snaps, err := run.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		out := map[string][]string{}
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
			out[kind] = append(out[kind], s.ID)
		}
		for _, v := range out {
			sort.Strings(v)
		}
		return out
	}
	before := ids()
	for _, k := range seeds {
		if len(before[k.kind]) != 3 {
			t.Fatalf("before: %v", before)
		}
	}

	type outcome struct {
		rs    []Result
		notes []string
	}
	start := func(j *config.Job, do func(Env) []Result) chan outcome {
		ch := make(chan outcome, 1)
		env := e
		env.Job = j
		var mu sync.Mutex
		var notes []string
		env.Note = func(s string) { mu.Lock(); notes = append(notes, s); mu.Unlock() }
		go func() {
			rs := do(env)
			mu.Lock()
			defer mu.Unlock()
			ch <- outcome{rs, append([]string{}, notes...)}
		}()
		return ch
	}
	backup := func(env Env) []Result { return env.BackupJob(ctx) }
	var made []string
	backedUp := func(name string, o outcome, n int) {
		t.Helper()
		if len(o.rs) != n {
			t.Fatalf("%s: %+v", name, o.rs)
		}
		for _, r := range o.rs {
			if !r.OK || r.Error != "" || r.Snapshot == "" {
				t.Fatalf("%s: %+v", name, o.rs)
			}
			made = append(made, r.Snapshot)
		}
	}

	// Two backups overlap, and a forget with prune waits for both.
	b1 := start(&j1, backup)
	waitFor("j1's dump", func() bool { return started() == 1 })
	b2 := start(&j2, backup)
	waitFor("j2's dump", func() bool { return started() == 2 })
	var forgetNotes []string
	var mu sync.Mutex
	f3env := e
	f3env.Job = &j3
	f3env.Note = func(s string) { mu.Lock(); forgetNotes = append(forgetNotes, s); mu.Unlock() }
	f3 := make(chan []Result, 1)
	go func() { f3 <- f3env.ForgetJob(ctx) }()
	waitFor("j3's forget to wait", func() bool {
		mu.Lock()
		defer mu.Unlock()
		return len(forgetNotes) == 1 && forgetNotes[0] == "waiting for the repository of example.test at other"
	})
	time.Sleep(200 * time.Millisecond)
	select {
	case rs := <-f3:
		t.Fatalf("j3's forget ran beside the backups: %+v", rs)
	default:
	}
	if err := os.WriteFile(filepath.Join(gate, "open"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	backedUp("j1", <-b1, 2)
	backedUp("j2", <-b2, 1)
	if rs := <-f3; len(rs) != 1 || !rs[0].OK || rs[0].Error != "" || rs[0].Note != "" {
		t.Fatalf("j3's forget: %+v", rs)
	}
	mu.Lock()
	if len(forgetNotes) != 2 || !strings.HasPrefix(forgetNotes[1], "the repository of example.test at other is free after ") {
		t.Errorf("j3's notes %q", forgetNotes)
	}
	mu.Unlock()

	// j3's forget holds the repository while its restic forget --prune
	// runs, not only before it starts: the forget is held inside restic's
	// call (at gate/forget-j3 until gate/open-j3), and a j1 backup
	// started meanwhile waits, then succeeds.
	wrapJ3 := filepath.Join(t.TempDir(), "restic")
	if err := os.WriteFile(wrapJ3, []byte("#!/bin/sh\ncase \" $* \" in *\" forget \"*) touch '"+gate+"/forget-j3'\n"+
		"  while [ -d '"+gate+"' ] && [ ! -e '"+gate+"/open-j3' ]; do sleep 0.05; done ;; esac\nexec '"+bin+"' \"$@\"\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	cfgJ3 := *e.Cfg
	cfgJ3.ResticBin = wrapJ3
	f3env = e
	f3env.Cfg = &cfgJ3
	f3env.Job = &j3
	f3 = make(chan []Result, 1)
	go func() { f3 <- f3env.ForgetJob(ctx) }()
	waitFor("j3's restic forget", func() bool { _, err := os.Stat(filepath.Join(gate, "forget-j3")); return err == nil })
	dumps := started()
	var j1Notes []string
	j1env := e
	j1env.Job = &j1
	j1env.Note = func(s string) { mu.Lock(); j1Notes = append(j1Notes, s); mu.Unlock() }
	b1rs := make(chan []Result, 1)
	go func() { b1rs <- j1env.BackupJob(ctx) }()
	time.Sleep(300 * time.Millisecond)
	if started() != dumps {
		t.Fatal("j1's backup ran while j3's restic forget --prune ran")
	}
	select {
	case rs := <-b1rs:
		t.Fatalf("j1's backup ended while j3's restic forget --prune ran: %+v", rs)
	default:
	}
	mu.Lock()
	if len(j1Notes) != 1 || j1Notes[0] != "waiting for the repository of example.test at other" {
		t.Errorf("j1's backup did not wait for j3's forget: notes %q", j1Notes)
	}
	mu.Unlock()
	if err := os.WriteFile(filepath.Join(gate, "open-j3"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if rs := <-f3; len(rs) != 1 || !rs[0].OK || rs[0].Error != "" || rs[0].Note != "" {
		t.Fatalf("j3's second forget: %+v", rs)
	}
	backedUp("j1 after j3's forget", outcome{rs: <-b1rs}, 2)
	mu.Lock()
	if len(j1Notes) != 2 || !strings.HasPrefix(j1Notes[1], "the repository of example.test at other is free after ") {
		t.Errorf("j1's notes %q", j1Notes)
	}
	mu.Unlock()

	// The 0.3.0 forget --all with prune holds the repository (its restic
	// forget waits at the start for gate/open-030); a job's backup
	// started meanwhile waits, then succeeds.
	wrapper := filepath.Join(t.TempDir(), "restic")
	if err := os.WriteFile(wrapper, []byte("#!/bin/sh\ncase \" $* \" in *\" forget \"*) touch '"+gate+"/forget-030'\n"+
		"  while [ -d '"+gate+"' ] && [ ! -e '"+gate+"/open-030' ]; do sleep 0.05; done ;; esac\nexec '"+bin+"' \"$@\"\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	cfg030 := *e.Cfg
	cfg030.ResticBin = wrapper
	env030 := e
	env030.Cfg = &cfg030
	nightly := make(chan []Result, 1)
	go func() { nightly <- env030.ForgetAll(ctx, env030.Inv.Subscriptions) }()
	waitFor("the 0.3.0 forget", func() bool { _, err := os.Stat(filepath.Join(gate, "forget-030")); return err == nil })
	dumps = started()
	b2 = start(&j2, backup)
	time.Sleep(300 * time.Millisecond)
	if started() != dumps {
		t.Fatal("j2's backup ran while the 0.3.0 forget held the repository")
	}
	select {
	case o := <-b2:
		t.Fatalf("j2's backup ended while the 0.3.0 forget held the repository: %+v", o.rs)
	default:
	}
	if err := os.WriteFile(filepath.Join(gate, "open-030"), nil, 0o644); err != nil {
		t.Fatal(err)
	}
	if rs := <-nightly; len(rs) != 1 || !rs[0].OK || rs[0].Error != "" {
		t.Fatalf("the 0.3.0 forget: %+v", rs)
	}
	o := <-b2
	backedUp("j2 after the 0.3.0 forget", o, 1)
	if len(o.notes) != 2 || o.notes[0] != "waiting for the repository of example.test at other" ||
		!strings.HasPrefix(o.notes[1], "the repository of example.test at other is free after ") {
		t.Errorf("j2's notes %q", o.notes)
	}

	after := ids()
	for _, k := range []string{"0.3.0", "0.3.0 other host", "j3 other host"} {
		if !reflect.DeepEqual(after[k], before[k]) {
			t.Errorf("%s: %v, before %v", k, after[k], before[k])
		}
	}
	newOf := func(kind string) []string {
		var out []string
		for _, id := range after[kind] {
			if !contains(before[kind], id) {
				out = append(out, id)
			}
		}
		return out
	}
	for _, k := range []string{"j1", "j2"} {
		for _, id := range before[k] {
			if !contains(after[k], id) {
				t.Errorf("%s lost %s: %v", k, id, after[k])
			}
		}
	}
	var got []string
	for _, k := range []string{"j1", "j2"} {
		got = append(got, newOf(k)...)
	}
	sort.Strings(got)
	sort.Strings(made)
	if !reflect.DeepEqual(got, made) {
		t.Errorf("new copies %v, the backups made %v", got, made)
	}
	if len(after["j3"]) != 1 || after["j3"][0] != newestSeed["j3"] {
		t.Errorf("j3 keeps %v of %v, want its newest %s", after["j3"], before["j3"], newestSeed["j3"])
	}
	if len(after) != len(seeds) {
		t.Errorf("kinds %v", after)
	}

	// The oldest copy of every kind restores byte for byte (j3's oldest
	// is forgotten: its newest does).
	for _, k := range seeds {
		id := oldest[k.kind]
		if k.kind == "j3" {
			id = after["j3"][0]
		}
		target := t.TempDir()
		if err := run.Restore(ctx, id, target, nil); err != nil {
			t.Fatalf("%s: %v", k.kind, err)
		}
		if b, err := os.ReadFile(filepath.Join(target, src, "data.bin")); err != nil || !bytes.Equal(b, content[k.kind]) {
			t.Errorf("%s's copy %s restores %d bytes, want its own %d: %v", k.kind, id, len(b), len(content[k.kind]), err)
		}
	}
	if err := run.Check(ctx, "100%"); err != nil {
		t.Errorf("check: %v", err)
	}
}
