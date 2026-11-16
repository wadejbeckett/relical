package restic

import (
	"context"
	"io"
	"os"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

func fake(t *testing.T) (Runner, map[string]string, func() string) {
	bin, env, log := testutil.FakeRestic(t)
	return Runner{Bin: bin, Repository: "/repo/example.test", PasswordFile: "/keys/example.test.key",
		Host: "host.example.test", CacheDir: "/cache", Env: env}, env, log
}

func TestBackupParsesSummaryAndBuildsArgs(t *testing.T) {
	t.Setenv("RESTIC_PASSWORD", "must-not-leak")
	r, env, log := fake(t)
	sum, err := r.Backup(context.Background(), []string{"/m/a/Maildir", "/m/b/Maildir"}, []string{"backup"}, []string{"**/dovecot.index*"})
	if err != nil {
		t.Fatal(err)
	}
	if sum.SnapshotID[:8] != "01234567" || sum.FilesNew != 3 || sum.DataAddedPacked != 1024 || sum.TotalDuration != 1.5 {
		t.Errorf("summary = %+v", sum)
	}
	got := log()
	want := "--retry-lock 30m backup --json --host host.example.test --one-file-system --tag backup --exclude **/dovecot.index* /m/a/Maildir /m/b/Maildir"
	if !strings.Contains(got, want) {
		t.Errorf("args:\n%s\nwant %s", got, want)
	}
	if strings.Contains(got, "LEAKED") {
		t.Error("parent RESTIC_PASSWORD leaked into restic's environment")
	}
	envLog, _ := os.ReadFile(env["FAKE_LOG"] + ".env")
	for _, w := range []string{"RESTIC_REPOSITORY=/repo/example.test", "RESTIC_PASSWORD_FILE=/keys/example.test.key", "RESTIC_CACHE_DIR=/cache"} {
		if !strings.Contains(string(envLog), w) {
			t.Errorf("env missing %s:\n%s", w, envLog)
		}
	}
	// The host is backup's --host, never RESTIC_HOST, which restic would
	// also take as a filter for snapshots, forget and restores.
	if strings.Contains(string(envLog), "RESTIC_HOST") {
		t.Errorf("RESTIC_HOST is set:\n%s", envLog)
	}
}

func TestBackupPartialReturnsSummaryAndExit3(t *testing.T) {
	r, env, _ := fake(t)
	env["FAKE_BACKUP_EXIT"] = "3"
	sum, err := r.Backup(context.Background(), []string{"/m"}, nil, nil)
	if ExitCode(err) != ExitPartial || sum.SnapshotID == "" {
		t.Fatalf("sum=%+v err=%v", sum, err)
	}
}

func TestBackupWithoutSummaryFails(t *testing.T) {
	r, env, _ := fake(t)
	os.WriteFile(env["FAKE_BACKUP_OUT"], []byte(`{"message_type":"status"}`+"\n"), 0o600)
	if _, err := r.Backup(context.Background(), []string{"/m"}, nil, nil); err == nil {
		t.Fatal("missing summary accepted")
	}
}

func TestExistsMapsExitCodes(t *testing.T) {
	r, env, _ := fake(t)
	if ok, err := r.Exists(context.Background()); !ok || err != nil {
		t.Errorf("exit 0: %v %v", ok, err)
	}
	env["FAKE_CAT_EXIT"] = "10"
	if ok, err := r.Exists(context.Background()); ok || err != nil {
		t.Errorf("exit 10: %v %v", ok, err)
	}
	env["FAKE_CAT_EXIT"] = "12"
	if _, err := r.Exists(context.Background()); ExitCode(err) != ExitWrongPassword {
		t.Errorf("exit 12: %v", err)
	}
}

func TestSnapshotsAndShortID(t *testing.T) {
	r, _, log := fake(t)
	s, err := r.Snapshots(context.Background(), "backup")
	if err != nil || len(s) != 2 || s[1].Short() != "fedcba98" || s[0].Time.Day() != 14 {
		t.Fatalf("%+v %v", s, err)
	}
	if !strings.Contains(log(), "snapshots --json --tag backup") {
		t.Error(log())
	}
}

func TestForgetArgs(t *testing.T) {
	r, _, log := fake(t)
	if err := r.Forget(context.Background(), "tags", config.Retention{Daily: 14, Weekly: 8, Monthly: 12}, true); err != nil {
		t.Fatal(err)
	}
	want := "--retry-lock 30m forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune\n"
	if !strings.HasSuffix(log(), want) {
		t.Errorf("%s\nwant %s", log(), want)
	}
	// keep-last only when it is above 0; keep-tag archive and
	// relical-job always, also without prune.
	if err := r.Forget(context.Background(), "tags", config.Retention{Last: 40}, false); err != nil {
		t.Fatal(err)
	}
	want = "--retry-lock 30m forget --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-last 40 --keep-tag archive --keep-tag relical-job\n"
	if !strings.HasSuffix(log(), want) {
		t.Errorf("%s\nwant %s", log(), want)
	}
}

// --keep-hourly only when hourly is above 0, so a retention without it
// (every 0.3.0 one) gives exactly the 0.3.0 arguments.
func TestForgetArgsKeepHourly(t *testing.T) {
	got := strings.Join(ForgetArgs("tags", config.Retention{Hourly: 24, Daily: 14, Weekly: 8, Monthly: 12}, true), " ")
	if want := "forget --group-by tags --keep-hourly 24 --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
	got = strings.Join(ForgetArgs("tags", config.Retention{Hourly: 0, Daily: 14, Weekly: 8, Monthly: 12, Last: 2}, false), " ")
	if want := "forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-last 2 --keep-tag archive --keep-tag relical-job"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
}

// A job's forget considers only that job's snapshots made by this server:
// --tag job:<id> and --host, before the group and keep arguments, which
// are the 0.3.0 ones less --keep-tag relical-job (every snapshot it sees
// carries that tag, so keeping it would keep everything).
func TestForgetJobArgs(t *testing.T) {
	r, _, log := fake(t)
	if err := r.ForgetJob(context.Background(), "tags", "job:j1", config.Retention{Daily: 14, Weekly: 8, Monthly: 12}, true); err != nil {
		t.Fatal(err)
	}
	want := "--retry-lock 30m forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune\n"
	if !strings.HasSuffix(log(), want) {
		t.Errorf("%s\nwant %s", log(), want)
	}
	// The extension's Inventory::KEEP_EVERYTHING (10000 each of daily,
	// weekly, monthly and last, no hourly) passes as it is, without
	// --keep-hourly.
	ext := config.Retention{Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	args, err := ForgetJobArgs("tags", "job:j2", "host.example.test", ext, false)
	if err != nil {
		t.Fatal(err)
	}
	if got, want := strings.Join(args, " "), "forget --tag job:j2 --host host.example.test --group-by tags --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
	// A retention of 10000 of each passes as it is, hourly included.
	all := config.Retention{Hourly: 10000, Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000}
	args, err = ForgetJobArgs("tags", "job:j2", "host.example.test", all, false)
	if err != nil {
		t.Fatal(err)
	}
	if got, want := strings.Join(args, " "), "forget --tag job:j2 --host host.example.test --group-by tags --keep-hourly 10000 --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
}

// The guards of a job's forget: without its job tag or its host, or with
// a retention that keeps nothing, no restic runs at all.
func TestForgetJobRefusesWithoutItsFilters(t *testing.T) {
	keep := config.Retention{Daily: 14}
	for name, c := range map[string]struct {
		tag, host string
		keep      config.Retention
	}{
		"no tag":           {"", "host.example.test", keep},
		"not a job tag":    {"files", "host.example.test", keep},
		"the prefix only":  {"job:", "host.example.test", keep},
		"two tags":         {"job:j1,files", "host.example.test", keep},
		"the shared tag":   {"relical-job", "host.example.test", keep},
		"no host":          {"job:j1", "", keep},
		"keeps nothing":    {"job:j1", "host.example.test", config.Retention{}},
		"a negative count": {"job:j1", "host.example.test", config.Retention{Daily: 3, Weekly: -1}},
	} {
		if args, err := ForgetJobArgs("tags", c.tag, c.host, c.keep, true); err == nil {
			t.Errorf("%s: %q", name, args)
		}
		r, _, log := fake(t)
		r.Host = c.host
		if err := r.ForgetJob(context.Background(), "tags", c.tag, c.keep, true); err == nil || log() != "" {
			t.Errorf("%s: %v ran:\n%s", name, err, log())
		}
	}
}

func TestForgetArgsMatchTheRun(t *testing.T) {
	for _, k := range []config.Retention{{Daily: 14, Weekly: 8, Monthly: 12}, {Daily: 1, Last: 3}, {Last: 10000}, {Hourly: 5, Daily: 1}, {Yearly: 2}, {Daily: 14, Weekly: 8, Monthly: 12, Yearly: 3, Last: 2}} {
		for _, prune := range []bool{true, false} {
			r, _, log := fake(t)
			if err := r.Forget(context.Background(), "tags", k, prune); err != nil {
				t.Fatal(err)
			}
			args := ForgetArgs("tags", k, prune)
			if args[0] != "forget" || !strings.HasSuffix(log(), " "+strings.Join(args, " ")+"\n") {
				t.Errorf("%+v %v: ran\n%s\nForgetArgs %q", k, prune, log(), args)
			}
			var kept []string
			for i, a := range args {
				if a == "--keep-tag" && i+1 < len(args) {
					kept = append(kept, args[i+1])
				}
				if a == "--tag" || a == "--host" {
					t.Errorf("%q: the 0.3.0 forget filters snapshots", args)
				}
			}
			if strings.Join(kept, " ") != "archive relical-job" || ArchiveTag != "archive" || JobTag != "relical-job" {
				t.Errorf("%q: --keep-tag %q", args, kept)
			}
			if got := strings.Contains(strings.Join(args, " "), "--keep-last"); got != (k.Last > 0) {
				t.Errorf("%q: --keep-last present %v with last %d", args, got, k.Last)
			}
			if got := strings.Contains(strings.Join(args, " "), "--keep-hourly"); got != (k.Hourly > 0) {
				t.Errorf("%q: --keep-hourly present %v with hourly %d", args, got, k.Hourly)
			}
			if got := strings.Contains(strings.Join(args, " "), "--keep-yearly"); got != (k.Yearly > 0) {
				t.Errorf("%q: --keep-yearly present %v with yearly %d", args, got, k.Yearly)
			}
		}
	}
}

func TestBackupExtraFlags(t *testing.T) {
	r, _, log := fake(t)
	if _, err := r.Backup(context.Background(), []string{"/w"}, []string{"files"}, []string{"/w/tmp/**"}, "--exclude-caches"); err != nil {
		t.Fatal(err)
	}
	want := "--retry-lock 30m backup --json --host host.example.test --one-file-system --exclude-caches --tag files --exclude /w/tmp/** /w"
	if got := strings.TrimSpace(log()); got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
}

func TestBackupStdinArgsAndFailure(t *testing.T) {
	r, env, log := fake(t)
	sum, err := r.BackupStdin(context.Background(), []string{"/bin/echo", "-- dump"}, "db1.sql", []string{"db", "db:db1"})
	if err != nil || sum.SnapshotID == "" {
		t.Fatalf("%+v %v", sum, err)
	}
	want := "--retry-lock 30m backup --json --host host.example.test --stdin-from-command --stdin-filename db1.sql --tag db --tag db:db1 -- /bin/echo -- dump"
	if got := strings.TrimSpace(log()); got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
	if b, _ := os.ReadFile(env["FAKE_LOG"] + ".stdin"); string(b) != "-- dump\n" {
		t.Errorf("stdin = %q", b)
	}
	if _, err := r.BackupStdin(context.Background(), []string{"/bin/false"}, "db1.sql", nil); ExitCode(err) != 1 || !strings.Contains(err.Error(), "command failed") {
		t.Errorf("failing command: %v", err)
	}
	if _, err := r.BackupStdin(context.Background(), nil, "db1.sql", nil); err == nil {
		t.Error("empty command accepted")
	}
}

func TestStats(t *testing.T) {
	r, env, log := fake(t)
	env["FAKE_STATS_SIZE"] = "123456"
	n, err := r.Stats(context.Background())
	if err != nil || n != 123456 {
		t.Fatalf("%d %v", n, err)
	}
	if got := strings.TrimSpace(log()); got != "--retry-lock 2m stats --mode raw-data --json" {
		t.Errorf("args = %q", got)
	}
	env["FAKE_STATS_EXIT"] = "1"
	if _, err := r.Stats(context.Background()); ExitCode(err) != 1 {
		t.Errorf("failure: %v", err)
	}
}

func TestGlobalFlagsAndLowPriority(t *testing.T) {
	r, _, _ := fake(t)
	r.LimitUploadKiB = 5120
	r.LowPriority = true
	cmd := r.command(context.Background(), "check")
	got := strings.Join(cmd.Args, " ")
	want := "nice -n 19 ionice -c 3 " + r.Bin + " --limit-upload 5120 --retry-lock 30m check"
	if got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
}

func TestSftpArgsOption(t *testing.T) {
	r, _, log := fake(t)
	r.SftpArgs = "-p 23 -i /etc/relical/ssh/id_ed25519"
	if err := r.Check(context.Background(), ""); err != nil {
		t.Fatal(err)
	}
	if got, want := strings.TrimSpace(log()), `-o "sftp.args=-p 23 -i /etc/relical/ssh/id_ed25519" --retry-lock 30m check`; got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
	cmd := r.command(context.Background(), "snapshots")
	if a := cmd.Args; len(a) < 3 || a[1] != "-o" || a[2] != `"sftp.args=-p 23 -i /etc/relical/ssh/id_ed25519"` {
		t.Errorf("args = %q (the value must be one argument)", a)
	}
	r.SftpArgs = `-o Ciphers=aes128-ctr,aes256-ctr -o X="y"`
	if a := r.command(context.Background(), "snapshots").Args; a[2] != `"sftp.args=-o Ciphers=aes128-ctr,aes256-ctr -o X=""y"""` {
		t.Errorf("not CSV-quoted: %q", a[2])
	}
}

func TestCheckArgsRetryLock(t *testing.T) {
	r, _, log := fake(t)
	if err := r.Check(context.Background(), "5%"); err != nil {
		t.Fatal(err)
	}
	if got, want := strings.TrimSpace(log()), "--retry-lock 30m check --read-data-subset 5%"; got != want {
		t.Errorf("got  %s\nwant %s", got, want)
	}
}

func TestUnlockRemovesOnlyStaleLocks(t *testing.T) {
	r, env, log := fake(t)
	if err := r.Unlock(context.Background()); err != nil {
		t.Fatal(err)
	}
	if got := strings.TrimSpace(log()); got != "unlock" {
		t.Errorf("args = %q, want plain unlock (never --remove-all)", got)
	}
	env["FAKE_UNLOCK_EXIT"] = "1"
	if err := r.Unlock(context.Background()); ExitCode(err) != 1 {
		t.Errorf("unlock failure not reported: %v", err)
	}
}

func TestCommandCancelsGracefully(t *testing.T) {
	r, _, _ := fake(t)
	cmd := r.command(context.Background(), "check")
	if cmd.WaitDelay != 60*time.Second {
		t.Errorf("WaitDelay = %v, want 60s", cmd.WaitDelay)
	}
}

func TestCancelledRunSendsSIGTERMAndSaysCancelled(t *testing.T) {
	r, env, log := fake(t)
	env["FAKE_HANG"] = "1"
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
	defer cancel()
	err := r.Check(ctx, "")
	if err == nil {
		t.Fatal("cancelled run reported success")
	}
	if !strings.Contains(err.Error(), "cancelled") || !strings.Contains(err.Error(), context.DeadlineExceeded.Error()) {
		t.Errorf("error does not say the run was cancelled: %v", err)
	}
	if !strings.Contains(log(), "got SIGTERM") {
		t.Errorf("restic was not sent SIGTERM:\n%s", log())
	}
}

// Every ssh argument list starts with -F /dev/null (contract 4.1), so
// root's ~/.ssh/config can add no IdentityFile or ProxyCommand to a
// backup connection either, whatever sftp_args say; the C18 e2e checks
// the result with ssh -G.
func TestSftpRepositoriesGetSSHDefaults(t *testing.T) {
	for _, c := range []struct{ args, want string }{
		{"", "-F /dev/null -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes"},
		{"-p 23 -o connecttimeout=5 -oServerAliveInterval=10 -o BatchMode=no",
			"-F /dev/null -p 23 -o connecttimeout=5 -oServerAliveInterval=10 -o BatchMode=no -o ServerAliveCountMax=4"},
		{"-p 23 -F /dev/null -i /etc/relical/ssh/id_ed25519 -F /dev/null",
			"-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes"},
		{"-F /dev/null -p 23 -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
			"-F /dev/null -p 23 -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes"},
	} {
		if got := sshArgs(c.args); got != c.want {
			t.Errorf("sshArgs(%q) = %q, want %q", c.args, got, c.want)
		}
	}
	r, _, log := fake(t)
	r.Repository = "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test"
	r.Exists(context.Background())
	if !strings.HasPrefix(log(), `-o "sftp.args=-F /dev/null -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes" cat config`) {
		t.Errorf("%s", log())
	}
	// Other repositories get no sftp.args.
	r, _, log = fake(t)
	r.Exists(context.Background())
	if strings.Contains(log(), "sftp.args") {
		t.Errorf("%s", log())
	}
}

func TestIsConnectionFailure(t *testing.T) {
	for msg, want := range map[string]bool{
		"subprocess ssh: Connection timed out during banner exchange":                                    true,
		"Fatal: unable to open repository at sftp:x: unable to start the sftp session, error: EOF":       true,
		"subprocess ssh: ssh: connect to host 127.0.0.1 port 1: Connection refused":                      true,
		`Head "http://h/x/config": dial tcp 127.0.0.1:1: connect: connection refused`:                    true,
		"Fatal: wrong password or no key found":                                                          false,
		"Fatal: repository does not exist: unable to open config file: stat /srv/x/config: no such file": false,
	} {
		if got := IsConnectionFailure(msg); got != want {
			t.Errorf("IsConnectionFailure(%q) = %v", msg, got)
		}
	}
}

// The reads a customer waits on wait 2 minutes for a lock held by a check
// or a prune; backup, check and forget wait 30.
func TestReadsRetryTheLock(t *testing.T) {
	r, _, log := fake(t)
	ctx := context.Background()
	r.Snapshots(ctx, "")
	r.Ls(ctx, "fedcba98", "/x", 10)
	r.Restore(ctx, "fedcba98", t.TempDir(), []string{"/x"})
	r.Dump(ctx, "fedcba98", "/x.sql", io.Discard)
	r.RestoreSize(ctx, "fedcba98", "")
	r.RestoreSize(ctx, "fedcba98", "/x")
	r.Check(ctx, "")
	r.Unlock(ctx)
	for _, want := range []string{"--retry-lock 2m snapshots ", "--retry-lock 2m ls --json fedcba98", "--retry-lock 2m restore fedcba98",
		"--retry-lock 2m dump fedcba98", "--retry-lock 2m stats --mode restore-size", "--retry-lock 2m ls --json --recursive",
		"--retry-lock 30m check", "\nunlock"} {
		if !strings.Contains("\n"+log(), want) {
			t.Errorf("missing %q:\n%s", want, log())
		}
	}
}

// Exit 11 (the repository is locked) says what is going on.
func TestLockedExplains(t *testing.T) {
	err := &ExitError{Command: "restore", Code: ExitLocked, Stderr: "Fatal: unable to create lock in backend: repository is already locked exclusively by PID 1"}
	if !strings.Contains(err.Error(), "restic restore: the backup is being checked or pruned, try again in a few minutes (exit 11: Fatal: unable") {
		t.Errorf("%s", err)
	}
}

// The forget arguments of every retention releases 1 to 3 write, byte for
// byte as those releases print them: the 0.3.0 default, a newest-N only
// keep, a daily keep with newest N, a job with hours (the lab's j1), and
// the extension's Inventory::KEEP_EVERYTHING with and without hours. The
// years row must never change one of them.
func TestForgetArgsOfEarlierReleasesAreUnchanged(t *testing.T) {
	for _, c := range []struct {
		keep      config.Retention
		all, mine string
	}{
		{config.Retention{Daily: 14, Weekly: 8, Monthly: 12},
			"forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune"},
		{config.Retention{Last: 1},
			"forget --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-last 1 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-last 1 --keep-tag archive --prune"},
		{config.Retention{Daily: 1, Last: 3},
			"forget --group-by tags --keep-daily 1 --keep-weekly 0 --keep-monthly 0 --keep-last 3 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-daily 1 --keep-weekly 0 --keep-monthly 0 --keep-last 3 --keep-tag archive --prune"},
		{config.Retention{Hourly: 24, Daily: 7},
			"forget --group-by tags --keep-hourly 24 --keep-daily 7 --keep-weekly 0 --keep-monthly 0 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-hourly 24 --keep-daily 7 --keep-weekly 0 --keep-monthly 0 --keep-tag archive --prune"},
		{config.Retention{Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000},
			"forget --group-by tags --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --prune"},
		{config.Retention{Hourly: 10000, Daily: 10000, Weekly: 10000, Monthly: 10000, Last: 10000},
			"forget --group-by tags --keep-hourly 10000 --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --keep-tag relical-job --prune",
			"forget --tag job:j1 --host h --group-by tags --keep-hourly 10000 --keep-daily 10000 --keep-weekly 10000 --keep-monthly 10000 --keep-last 10000 --keep-tag archive --prune"},
	} {
		if got := strings.Join(ForgetArgs("tags", c.keep, true), " "); got != c.all {
			t.Errorf("ForgetArgs %+v:\n%s\nwant %s", c.keep, got, c.all)
		}
		args, err := ForgetJobArgs("tags", "job:j1", "h", c.keep, true)
		if err != nil {
			t.Fatalf("ForgetJobArgs %+v: %v", c.keep, err)
		}
		if got := strings.Join(args, " "); got != c.mine {
			t.Errorf("ForgetJobArgs %+v:\n%s\nwant %s", c.keep, got, c.mine)
		}
	}
}

// The years row: --keep-yearly N after --keep-monthly and before
// --keep-last, only when yearly is above 0.
func TestForgetArgsKeepYearly(t *testing.T) {
	args, err := ForgetJobArgs("tags", "job:j1", "h", config.Retention{Yearly: 2}, true)
	if err != nil {
		t.Fatal(err)
	}
	if got, want := strings.Join(args, " "), "forget --tag job:j1 --host h --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-yearly 2 --keep-tag archive --prune"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
	keep := config.Retention{Daily: 14, Weekly: 8, Monthly: 12, Yearly: 3, Last: 2}
	args, err = ForgetJobArgs("tags", "job:j1", "h", keep, true)
	if err != nil {
		t.Fatal(err)
	}
	if got, want := strings.Join(args, " "), "forget --tag job:j1 --host h --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-yearly 3 --keep-last 2 --keep-tag archive --prune"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
	if got, want := strings.Join(ForgetArgs("tags", keep, false), " "), "forget --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-yearly 3 --keep-last 2 --keep-tag archive --keep-tag relical-job"; got != want {
		t.Errorf("%s\nwant %s", got, want)
	}
	// A count out of range is refused before restic runs.
	for _, y := range []int{-1, config.MaxRetentionLast + 1} {
		if args, err := ForgetJobArgs("tags", "job:j1", "h", config.Retention{Daily: 1, Yearly: y}, true); err == nil {
			t.Errorf("yearly %d: %q", y, args)
		}
	}
}

// OwnProcessGroup (a job's Plesk configuration call): restic and the
// command it starts share a process group of their own, so a stop
// reaches the command's children too, and whatever is left in the group
// when restic has exited is killed. Without it nothing changes: a stop
// signals restic alone. The stand-in restic plays restic starting the
// configuration command, which leaves a child behind.
func TestOwnProcessGroupStopsTheWholeGroup(t *testing.T) {
	alive := func(pid int) bool { return syscall.Kill(pid, 0) == nil }
	gone := func(pid int) bool {
		for end := time.Now().Add(5 * time.Second); time.Now().Before(end); time.Sleep(20 * time.Millisecond) {
			if !alive(pid) {
				return true
			}
		}
		return false
	}
	summary := `{"message_type":"summary","files_new":1,"data_added":10,"total_duration":0.1,"snapshot_id":"0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"}`
	for _, c := range []struct {
		name, script string
		group, stop  bool
		wantGone     bool
	}{
		// The check's case: a child that waits, stopped by the context.
		{"stopped", `sleep 600 & echo $! > "$PIDFILE"; wait`, true, true, true},
		// A child that ignores SIGTERM and holds no pipe of ours: the
		// group's SIGKILL after restic exits ends it.
		{"stopped, child ignores SIGTERM", `(trap '' TERM; exec sleep 600) >/dev/null 2>&1 & echo $! > "$PIDFILE"; wait`, true, true, true},
		{"finished, child left behind", `(trap '' TERM; exec sleep 600) >/dev/null 2>&1 & echo $! > "$PIDFILE"; echo '` + summary + `'`, true, false, true},
		// Without OwnProcessGroup the built behaviour: only restic is
		// signalled, and the child lives on (this test then kills it).
		{"stopped, no own group", `sleep 600 >/dev/null 2>&1 & echo $! > "$PIDFILE"; wait`, false, true, false},
	} {
		t.Run(c.name, func(t *testing.T) {
			dir := t.TempDir()
			bin := dir + "/restic"
			pidfile := dir + "/child.pid"
			if err := os.WriteFile(bin, []byte("#!/bin/sh\n"+c.script+"\n"), 0o700); err != nil {
				t.Fatal(err)
			}
			r := Runner{Bin: bin, Repository: dir + "/repo", PasswordFile: dir + "/key", CacheDir: dir + "/cache",
				Env: map[string]string{"PIDFILE": pidfile}, OwnProcessGroup: c.group}
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			var pid int
			go func() {
				for end := time.Now().Add(10 * time.Second); time.Now().Before(end); time.Sleep(20 * time.Millisecond) {
					if b, err := os.ReadFile(pidfile); err == nil && strings.HasSuffix(string(b), "\n") {
						if c.stop {
							cancel()
						}
						return
					}
				}
			}()
			start := time.Now()
			_, err := r.BackupStdin(ctx, []string{"/bin/true"}, "panel-config-example.test.tar", []string{"panel-config"})
			if took := time.Since(start); took > 20*time.Second {
				t.Errorf("the call took %s", took)
			}
			if c.stop && (err == nil || !strings.Contains(err.Error(), "cancelled")) {
				t.Errorf("a stopped call gave %v", err)
			}
			if !c.stop && err != nil {
				t.Errorf("a finished call gave %v", err)
			}
			b, rerr := os.ReadFile(pidfile)
			if rerr != nil {
				t.Fatal(rerr)
			}
			pid, _ = strconv.Atoi(strings.TrimSpace(string(b)))
			if pid <= 0 {
				t.Fatalf("pid file %q", b)
			}
			if c.wantGone {
				if !gone(pid) {
					syscall.Kill(pid, syscall.SIGKILL)
					t.Errorf("the child %d outlived the call", pid)
				}
				return
			}
			if !alive(pid) {
				t.Errorf("without OwnProcessGroup the child %d was stopped too: the built behaviour changed", pid)
			}
			syscall.Kill(pid, syscall.SIGKILL)
		})
	}
}
