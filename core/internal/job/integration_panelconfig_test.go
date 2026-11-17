//go:build integration

package job

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// TestRealPanelConfigJob proves a job's Plesk configuration part with the
// real restic, in one local repository folder shared by the 0.3.0
// destination and the jobs' (repos/{subscription}). A job's call stores
// one snapshot, /panel-config-<subscription>.tar with the bytes the
// stand-in wrote, tagged panel-config, job:<id> and relical-job under this
// server's host, and leaves nothing in staging whatever the outcome (a
// good run, a failed command, a failed backup, a stop, the call limit).
// Then every forget is run over a repository seeded with configuration
// snapshots planted as the product writes them, among 0.3.0 snapshots,
// another job's, another host's and the job's own Website files: the
// 0.3.0 forget keeps every job snapshot; another job's forget touches
// none of j1's; j1's forget thins its configuration and its files as two
// groups (--group-by tags), never another host's; Keep everything runs no
// restic; a subscription the job no longer covers keeps every copy; a
// re-created subscription is refused by the phase before the panel is
// asked and by the forget. The 0.3.0 server dump in _server is the same
// snapshot set after every step. The call limit ends the command's whole
// process group, and the repository checks clean with no lock.
func TestRealPanelConfigJob(t *testing.T) {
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
	setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, 15*time.Minute, 10*time.Millisecond)
	e.Cfg.Retention = config.Retention{Last: 1}
	e.Cfg.Jobs[0].Sources = []string{PanelConfigTag}
	e.Cfg.Jobs[1].Sources = []string{PanelConfigTag}
	e.Cfg.Jobs = append(e.Cfg.Jobs, config.Job{ID: "j3", Name: "Archive", Sources: []string{PanelConfigTag}, LeaveOutLogs: true,
		Covers: config.Covers{Kind: config.CoversServer}, BackupType: config.BackupIncremental, Destination: "d",
		Keep: config.Keep{Everything: true}, Enabled: true})
	j1, j2, j3 := e.Cfg.Jobs[0], e.Cfg.Jobs[1], e.Cfg.Jobs[2]
	// example.test is covered by j1, j2 and j3; other.example.test and
	// third.example.test by no job until a step says so.
	e.Inv.Subscriptions[0].ID = "17"
	e.Inv.Subscriptions[0].Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}, {ID: "j3"}}
	e.Inv.Subscriptions[1].ID = "21"
	e.Inv.Subscriptions[1].Jobs = nil
	e.Inv.Subscriptions[2].ID = "22"
	e.Inv.Subscriptions[2].Jobs = nil
	example, other, third := &e.Inv.Subscriptions[0], &e.Inv.Subscriptions[1], &e.Inv.Subscriptions[2]

	// restic run directly, as the subscription's runner would (its
	// repository and key file), for planting and listing.
	direct := func(name string, stdin []byte, args ...string) []byte {
		t.Helper()
		cmd := exec.Command(bin, args...)
		cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "RESTIC_REPOSITORY=" + filepath.Join(repos, name),
			"RESTIC_PASSWORD_FILE=" + filepath.Join(e.Cfg.KeysDir, name+".key"), "RESTIC_CACHE_DIR=" + filepath.Join(e.Cfg.StateDir, "cache")}
		if stdin != nil {
			cmd.Stdin = bytes.NewReader(stdin)
		}
		var stderr bytes.Buffer
		cmd.Stderr = &stderr
		out, err := cmd.Output()
		if err != nil {
			t.Fatalf("restic %s: %v: %s", strings.Join(args, " "), err, stderr.String())
		}
		return out
	}
	snapshots := func(name string) []restic.Snapshot {
		t.Helper()
		var s []restic.Snapshot
		if err := json.Unmarshal(direct(name, nil, "snapshots", "--json"), &s); err != nil {
			t.Fatal(err)
		}
		return s
	}
	// plantConfig makes a configuration snapshot of name as the phase
	// does (restic backup --stdin, the same file name, tags and host),
	// dated 2026-10-<day>.
	plantConfig := func(name, job, host string, day int) {
		t.Helper()
		direct(name, []byte(fmt.Sprintf("cfg-%02d", day)), "backup", "--json", "--host", host,
			"--time", fmt.Sprintf("2026-10-%02d 02:00:00", day), "--stdin", "--stdin-filename", PanelConfigTag+"-"+name+".tar",
			"--tag", PanelConfigTag, "--tag", JobTagPrefix+job, "--tag", JobTag)
	}
	src := t.TempDir()
	if err := os.WriteFile(filepath.Join(src, "index.html"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	// plantFiles makes a Website files snapshot of sub through its
	// runner, dated 2026-10-<day>: a 0.3.0 one when job is "".
	plantFiles := func(sub inventory.Subscription, job string, day int) {
		t.Helper()
		r, _, err := e.Runner(sub)
		if err != nil {
			t.Fatal(err)
		}
		tags := []string{FilesTag}
		if job != "" {
			tags = append(tags, JobTagPrefix+job, JobTag)
		}
		if _, err := r.Backup(ctx, []string{src}, tags, nil, "--time", fmt.Sprintf("2026-10-%02d 02:00:00", day)); err != nil {
			t.Fatal(err)
		}
	}
	// counts are a repository's snapshots per kind: "<job> <unit>" (job
	// 0.3.0 for a snapshot of no job), with " other host" for a host
	// other than this server's.
	counts := func(name string) map[string]int {
		t.Helper()
		n := map[string]int{}
		for _, s := range snapshots(name) {
			job, unit := "0.3.0", "?"
			for _, tag := range s.Tags {
				switch {
				case strings.HasPrefix(tag, JobTagPrefix):
					job = strings.TrimPrefix(tag, JobTagPrefix)
				case tag == FilesTag || tag == PanelConfigTag:
					unit = tag
				}
			}
			kind := job + " " + unit
			if s.Hostname != e.Cfg.ServerID {
				kind += " other host"
			}
			n[kind]++
		}
		return n
	}
	exists := func(name string) bool {
		_, err := os.Stat(filepath.Join(repos, name, "config"))
		return err == nil
	}
	serverIDs := func() []string {
		t.Helper()
		var ids []string
		for _, s := range snapshots(config.ServerName) {
			ids = append(ids, s.ID)
		}
		sort.Strings(ids)
		return ids
	}
	var serverBefore []string
	// want checks each repository's counts exactly, logs them for the
	// record, and checks the _server snapshots are unchanged.
	want := func(step string, w map[string]map[string]int) {
		t.Helper()
		for _, name := range []string{example.Name, other.Name, third.Name} {
			got := map[string]int{}
			if exists(name) {
				got = counts(name)
			}
			if w[name] == nil {
				w[name] = map[string]int{}
			}
			t.Logf("%s: %s %v", step, name, got)
			if !reflect.DeepEqual(got, w[name]) {
				t.Errorf("%s: %s has %v, want %v", step, name, got, w[name])
			}
		}
		ids := serverIDs()
		t.Logf("%s: _server %v", step, ids)
		if !reflect.DeepEqual(ids, serverBefore) {
			t.Errorf("%s: _server snapshots %v, want %v", step, ids, serverBefore)
		}
	}
	forgetJob := func(step string, j config.Job, keep config.Keep) []Result {
		t.Helper()
		j.Keep = keep
		e.Job = &j
		return e.ForgetJob(ctx)
	}
	allOK := func(step string, rs []Result, n int) {
		t.Helper()
		if len(rs) != n {
			t.Fatalf("%s: %d results: %+v", step, len(rs), rs)
		}
		for _, r := range rs {
			if !r.OK || r.Note != "" {
				t.Fatalf("%s: %+v", step, r)
			}
		}
	}

	// (10) The 0.3.0 server dump in _server, before everything else.
	e.Job = nil
	withServer(t, &e, writeTar)
	if r := e.BackupPanelConfig(ctx); !r.OK || r.Snapshot == "" {
		t.Fatalf("0.3.0 server dump: %+v", r)
	}
	serverBefore = serverIDs()
	if len(serverBefore) != 1 {
		t.Fatalf("_server %v", serverBefore)
	}
	t.Logf("(10) _server before: %v", serverBefore)

	// The stand-in for the panel's command: it records each call in
	// marker, then runs body with $sub and $out.
	marker := filepath.Join(t.TempDir(), "calls")
	standIn := func(body string) {
		cmd := testutil.FakeCommand(t, "plesk", standInArgs+`echo "$sub" >> "`+marker+`"
`+body)
		e.Inv.Server = &inventory.Server{SubscriptionConfigCommand: []string{cmd, "bin", "pleskbackup", "--domains-name", "{subscription}",
			"-exclude-mail", "-exclude-files", "-exclude-databases", "-exclude-logs", "-output-file", "{output}"}}
	}
	const config1 = "ustar-like configuration of example.test\x00\x01\n"
	runJ1 := func() []Result {
		t.Helper()
		os.Remove(marker)
		j := j1
		e.Job = &j
		rs := e.BackupJob(ctx)
		stagingEmpty(t, e)
		return rs
	}

	// (1) One phase run of j1: one snapshot in example.test's repository,
	// exactly as the contract gives it, holding what the stand-in wrote.
	standIn(`printf 'ustar-like configuration of %s\000\001\n' "$sub" > "$out"`)
	rs := runJ1()
	if len(rs) != 1 || !rs[0].OK || rs[0].Unit != PanelConfigTag || rs[0].Subscription != example.Name || rs[0].Job != "j1" || rs[0].Snapshot == "" {
		t.Fatalf("(1) %+v", rs)
	}
	snaps := snapshots(example.Name)
	if len(snaps) != 1 {
		t.Fatalf("(1) %+v", snaps)
	}
	s := snaps[0]
	if !strings.HasPrefix(s.ID, rs[0].Snapshot) || !reflect.DeepEqual(s.Tags, []string{PanelConfigTag, "job:j1", JobTag}) ||
		s.Hostname != e.Cfg.ServerID || !reflect.DeepEqual(s.Paths, []string{"/panel-config-example.test.tar"}) {
		t.Errorf("(1) snapshot %+v, result %+v", s, rs[0])
	}
	if got := string(direct(example.Name, nil, "dump", s.ID, "/panel-config-example.test.tar")); got != config1 {
		t.Errorf("(1) dump %q, want %q", got, config1)
	}
	if got := readFile(marker); got != example.Name+"\n" {
		t.Errorf("(1) calls %q", got)
	}
	afterOne := map[string]map[string]int{example.Name: {"j1 panel-config": 1}}
	want("(1) after j1's phase", afterOne)

	// A failed command: no snapshot, nothing in staging.
	standIn(`printf 'partial\n' > "$out"; echo "dump failed" >&2; exit 3`)
	if rs := runJ1(); len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || !strings.Contains(rs[0].Error, "subscription_config_command: exit 3: dump failed") {
		t.Errorf("(1) failed command: %+v", rs)
	}
	want("(1) after a failed command", afterOne)

	// A failed backup: the real restic refuses a wrong key for the
	// --stdin backup only.
	standIn(`printf 'cfg\n' > "$out"`)
	wrong := filepath.Join(t.TempDir(), "wrong.key")
	if err := os.WriteFile(wrong, []byte("not the key\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	e.Cfg.ResticBin = testutil.FakeCommand(t, "restic", `case " $* " in *" --stdin "*) RESTIC_PASSWORD_FILE="`+wrong+`"; export RESTIC_PASSWORD_FILE ;; esac
exec "`+bin+`" "$@"`)
	if rs := runJ1(); len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || !strings.Contains(rs[0].Error, "restic backup") {
		t.Errorf("(1) failed backup: %+v", rs)
	}
	e.Cfg.ResticBin = bin
	want("(1) after a failed backup", afterOne)

	// A stop while the command runs: SIGTERM ends it and its child, no
	// snapshot, nothing in staging. The stop waits for a file only this
	// run's stand-in writes, once its child has started, so it never
	// lands before the command runs.
	stopPid := filepath.Join(t.TempDir(), "stop-pid")
	standIn(`printf 'partial\n' > "$out"; sleep 600 & echo $! > "` + stopPid + `"; wait`)
	stopCtx, cancel := context.WithCancel(ctx)
	started := make(chan bool, 1)
	go func() {
		ok := false
		for i := 0; i < 3000 && !ok; i++ {
			ok = strings.TrimSpace(readFile(stopPid)) != ""
			if !ok {
				time.Sleep(10 * time.Millisecond)
			}
		}
		started <- ok
		cancel()
	}()
	os.Remove(marker)
	j := j1
	e.Job = &j
	rs = e.BackupJob(stopCtx)
	cancel()
	if !<-started {
		t.Fatalf("(1) stop: the stand-in never started its child: %+v", rs)
	}
	stagingEmpty(t, e)
	if len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || !strings.Contains(rs[0].Error, "stopped (context canceled)") {
		t.Errorf("(1) stop: %+v", rs)
	}
	if got := readFile(marker); got != example.Name+"\n" {
		t.Errorf("(1) stop: calls %q", got)
	}
	childGone(t, "(1) stop", stopPid)
	want("(1) after a stop", afterOne)

	// (2) Seed example.test's repository, each kind on its own days.
	for day := 1; day <= 3; day++ {
		plantFiles(*example, "", day)
	}
	for day := 4; day <= 5; day++ {
		plantFiles(*example, "j1", day)
	}
	for day := 10; day <= 12; day++ {
		plantConfig(example.Name, "j1", e.Cfg.ServerID, day)
	}
	for day := 13; day <= 15; day++ {
		plantConfig(example.Name, "j2", e.Cfg.ServerID, day)
	}
	for day := 16; day <= 17; day++ {
		plantConfig(example.Name, "j1", "other-host.example.test", day)
	}
	for day := 18; day <= 19; day++ {
		plantConfig(example.Name, "j3", e.Cfg.ServerID, day)
	}
	seeded := map[string]int{"0.3.0 files": 3, "j1 files": 2, "j1 panel-config": 4, "j2 panel-config": 3,
		"j1 panel-config other host": 2, "j3 panel-config": 2}
	want("(2) seeded", map[string]map[string]int{example.Name: seeded})

	// (3) The 0.3.0 forget (Last 1): only the 0.3.0 files are thinned.
	e.Job = nil
	if r := e.Forget(ctx, *example); !r.OK {
		t.Fatalf("(3) %+v", r)
	}
	afterThree := map[string]int{"0.3.0 files": 1, "j1 files": 2, "j1 panel-config": 4, "j2 panel-config": 3,
		"j1 panel-config other host": 2, "j3 panel-config": 2}
	want("(3) after the 0.3.0 forget", map[string]map[string]int{example.Name: afterThree})

	// (4) j2's forget (Last 1): only j2's configuration is thinned.
	allOK("(4)", forgetJob("(4)", j2, config.Keep{Last: 1}), 1)
	afterFour := map[string]int{"0.3.0 files": 1, "j1 files": 2, "j1 panel-config": 4, "j2 panel-config": 1,
		"j1 panel-config other host": 2, "j3 panel-config": 2}
	want("(4) after j2's forget", map[string]map[string]int{example.Name: afterFour})

	// (5) j1's forget (Last 2): its configuration of this host goes to
	// its newest two, its files (older) stay two, the other host's stay.
	var newest []restic.Snapshot
	for _, s := range snapshots(example.Name) {
		if reflect.DeepEqual(s.Tags, []string{PanelConfigTag, "job:j1", JobTag}) && s.Hostname == e.Cfg.ServerID {
			newest = append(newest, s)
		}
	}
	sort.Slice(newest, func(i, j int) bool { return newest[i].Time.After(newest[j].Time) })
	keptIDs := []string{newest[0].ID, newest[1].ID}
	sort.Strings(keptIDs)
	allOK("(5)", forgetJob("(5)", j1, config.Keep{Last: 2}), 1)
	afterFive := map[string]int{"0.3.0 files": 1, "j1 files": 2, "j1 panel-config": 2, "j2 panel-config": 1,
		"j1 panel-config other host": 2, "j3 panel-config": 2}
	want("(5) after j1's forget", map[string]map[string]int{example.Name: afterFive})
	var gotIDs []string
	for _, s := range snapshots(example.Name) {
		if reflect.DeepEqual(s.Tags, []string{PanelConfigTag, "job:j1", JobTag}) && s.Hostname == e.Cfg.ServerID {
			gotIDs = append(gotIDs, s.ID)
		}
	}
	sort.Strings(gotIDs)
	if !reflect.DeepEqual(gotIDs, keptIDs) {
		t.Errorf("(5) kept %v, want the newest two %v", gotIDs, keptIDs)
	}

	// (6) The reverse, in other.example.test's repository: the
	// configuration is the older group, the files the newer.
	other.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	e.Job = nil
	if _, err := e.openRepo(ctx, *other); err != nil {
		t.Fatal(err)
	}
	for day := 1; day <= 2; day++ {
		plantConfig(other.Name, "j1", e.Cfg.ServerID, day)
	}
	for day := 3; day <= 5; day++ {
		plantFiles(*other, "j1", day)
	}
	want("(6) seeded", map[string]map[string]int{example.Name: afterFive, other.Name: {"j1 panel-config": 2, "j1 files": 3}})
	allOK("(6)", forgetJob("(6)", j1, config.Keep{Last: 2}), 2)
	afterSix := map[string]map[string]int{example.Name: afterFive, other.Name: {"j1 panel-config": 2, "j1 files": 2}}
	want("(6) after j1's forget", afterSix)
	other.Jobs = nil

	// (7) Keep everything: j3's forget runs no restic at all.
	calls := filepath.Join(t.TempDir(), "restic-calls")
	e.Cfg.ResticBin = testutil.FakeCommand(t, "restic", `echo "$*" >> "`+calls+`"
exec "`+bin+`" "$@"`)
	rs = forgetJob("(7)", j3, config.Keep{Everything: true})
	e.Cfg.ResticBin = bin
	if len(rs) != 1 || !rs[0].OK || rs[0].Note != KeepEverythingNote {
		t.Errorf("(7) %+v", rs)
	}
	if got := readFile(calls); got != "" {
		t.Errorf("(7) restic ran:\n%s", got)
	}
	want("(7) after j3's forget", afterSix)

	// (8) A leaver: third.example.test holds j1's configuration, and its
	// inventory entry no longer names j1, so j1's forget leaves it.
	e.Job = nil
	if _, err := e.openRepo(ctx, *third); err != nil {
		t.Fatal(err)
	}
	for day := 1; day <= 3; day++ {
		plantConfig(third.Name, "j1", e.Cfg.ServerID, day)
	}
	afterEight := map[string]map[string]int{example.Name: afterFive, other.Name: afterSix[other.Name], third.Name: {"j1 panel-config": 3}}
	want("(8) seeded", afterEight)
	allOK("(8)", forgetJob("(8)", j1, config.Keep{Last: 2}), 1)
	want("(8) after j1's forget", afterEight)

	// (9) Re-created: example.test's owner file records 17 and the
	// inventory now gives 18. The phase refuses it before the panel is
	// asked, and j1's forget fails for it: with Last 1 it would have
	// thinned j1's configuration copies and its files copies there to one each.
	example.ID = "18"
	owner := keys.CheckOwner(e.Cfg.KeysDir, example.Name, "18")
	if owner == nil {
		t.Fatal("(9) the owner check passes for 18")
	}
	standIn(`printf 'cfg\n' > "$out"`)
	rs = runJ1()
	if len(rs) != 1 || rs[0].OK || rs[0].Error != owner.Error() {
		t.Errorf("(9) backup: %+v, want %v", rs, owner)
	}
	if _, err := os.Lstat(marker); !os.IsNotExist(err) {
		t.Errorf("(9) the stand-in ran: %v", err)
	}
	rs = forgetJob("(9)", j1, config.Keep{Last: 1})
	if len(rs) != 1 || rs[0].OK || rs[0].Error != owner.Error() {
		t.Errorf("(9) forget: %+v, want %v", rs, owner)
	}
	want("(9) after the refusals", afterEight)
	example.ID = "17"

	// (11) The call limit with the real restic: the command and its
	// child are ended, no snapshot, no lock, the repository checks clean.
	setPanelConfigVars(t, 4, 0, 8*time.Hour, 16*time.Hour, 2*time.Second, 10*time.Millisecond)
	pidfile := filepath.Join(t.TempDir(), "pid")
	standIn(`sleep 600 & echo $! > "` + pidfile + `"; wait`)
	start := time.Now()
	rs = runJ1()
	took := time.Since(start)
	t.Logf("(11) stopped after %v: %+v", took, rs)
	if len(rs) != 1 || rs[0].OK || rs[0].Snapshot != "" || !strings.HasPrefix(rs[0].Error, "Plesk configuration: the backup ran longer than 2s and was stopped: ") {
		t.Errorf("(11) %+v", rs)
	}
	if took > 10*time.Second {
		t.Errorf("(11) took %v", took)
	}
	childGone(t, "(11)", pidfile)
	want("(11) after the limit", afterEight)
	if locks := strings.TrimSpace(string(direct(example.Name, nil, "list", "locks", "--no-lock"))); locks != "" {
		t.Errorf("(11) locks left: %s", locks)
	}
	e.Job = nil
	if r := e.Check(ctx, *example, ""); !r.OK {
		t.Fatalf("check: %+v", r)
	}
}

// childGone fails the test unless the process whose id the stand-in
// wrote to pidfile has ended. kill -0 fails once the child is gone and
// reaped (its parent, the stand-in's shell, was ended with it).
func childGone(t *testing.T, step, pidfile string) {
	t.Helper()
	b, err := os.ReadFile(pidfile)
	if err != nil {
		t.Fatalf("%s pidfile: %v", step, err)
	}
	pid, err := strconv.Atoi(strings.TrimSpace(string(b)))
	if err != nil {
		t.Fatalf("%s pidfile: %v", step, err)
	}
	for i := 0; i < 100; i++ {
		if syscall.Kill(pid, 0) != nil {
			return
		}
		time.Sleep(50 * time.Millisecond)
	}
	syscall.Kill(pid, syscall.SIGKILL)
	t.Errorf("%s the command's child %d outlived the call", step, pid)
}
