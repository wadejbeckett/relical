package restore

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

func setup(t *testing.T) (job.Env, map[string]string, func() string) {
	t.Helper()
	root := t.TempDir()
	mail := filepath.Join(root, "mail")
	os.MkdirAll(filepath.Join(mail, "example.test", "alice", "Maildir", "cur"), 0o700)
	keysDir := filepath.Join(root, "keys")
	os.Mkdir(keysDir, 0o700)
	os.WriteFile(filepath.Join(keysDir, "example.test.key"), []byte("k\n"), 0o600)
	bin, env, log := testutil.FakeRestic(t)
	cfg := &config.Config{
		ServerID: "h", ResticBin: bin, DoveadmBin: testutil.FakeDoveadm(t),
		StateDir: filepath.Join(root, "state"), KeysDir: keysDir,
		MailboxPattern:     mail + "/{domain}/{mailbox}/Maildir",
		DefaultDestination: "d", Destinations: map[string]config.Destination{"d": {Repository: "/repo/{subscription}", Prune: "local"}},
	}
	inv := inventory.Inventory{Version: 2, Subscriptions: []inventory.Subscription{
		{Name: "example.test", SysUser: "exampleuser", UID: 10001, GID: 1004, Home: "/var/www/vhosts/example.test",
			Features: []string{"mail"}, MailDomains: []string{"example.test"}},
		{Name: "other.example.test", SysUser: "otheruser", UID: 10002, GID: 1004, Home: "/var/www/vhosts/other.example.test",
			Features: []string{"mail"}, MailDomains: []string{"other.example.test"}},
	}}
	e := job.Env{Cfg: cfg, Inv: inv, Locator: locator.Pattern(cfg.MailboxPattern), Now: time.Now, ExtraEnv: env}
	if err := e.Prepare(); err != nil {
		t.Fatal(err)
	}
	return e, env, log
}

func TestRestoreLatestWholeMailbox(t *testing.T) {
	e, _, log := setup(t)
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	if res.RestoredTo != "Restored 2026-10-15 fedcba98" || res.Messages != 2 {
		t.Errorf("%+v", res)
	}
	l := log()
	if !strings.Contains(l, "restore fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210 --target") {
		t.Errorf("restore args:\n%s", l)
	}
	if !strings.Contains(l, "import -s -u alice@example.test -- maildir:") || !strings.Contains(l, "/Maildir Restored 2026-10-15 fedcba98 all") || strings.Contains(l, "INDEX=") {
		t.Errorf("import args:\n%s", l)
	}
	if !strings.Contains(l, "1.host:2,S") {
		t.Errorf("staging was empty when doveadm ran:\n%s", l)
	}
	entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore"))
	if len(entries) != 0 {
		t.Errorf("staging not cleaned up: %v", entries)
	}
}

func TestRestoreOneFolderByShortID(t *testing.T) {
	e, _, log := setup(t)
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "01234567", Folder: "Sent"})
	if err != nil {
		t.Fatal(err)
	}
	if res.RestoredTo != "Restored 2026-10-14 01234567" {
		t.Errorf("%+v", res)
	}
	if !strings.Contains(log(), "Restored 2026-10-14 01234567 mailbox Sent") {
		t.Errorf("%s", log())
	}
}

func TestRestoreRefusesExistingTarget(t *testing.T) {
	e, env, log := setup(t)
	list := filepath.Join(t.TempDir(), "list")
	os.WriteFile(list, []byte("INBOX\nRestored 2026-10-15 fedcba98\nRestored 2026-10-15 fedcba98/Sent\n"), 0o600)
	env["FAKE_LIST"] = list
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), "already exists") {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(log(), "restore ") {
		t.Error("ran restic restore although the target exists")
	}
}

func TestRestoreCleansUpWhenImportFails(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_IMPORT_EXIT"] = "75"
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err == nil {
		t.Fatal("import failure not reported")
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test -- Restored 2026-10-15 fedcba98") {
		t.Errorf("partial folder not removed:\n%s", log())
	}
	entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore"))
	if len(entries) != 0 {
		t.Errorf("staging left behind: %v", entries)
	}
}

func TestRestoreCleansUpWhenContextCancelledDuringImport(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_IMPORT_SLEEP"] = "2"
	ctx, cancel := context.WithTimeout(context.Background(), 300*time.Millisecond)
	defer cancel()
	if _, err := Run(ctx, e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err == nil {
		t.Fatal("cancelled import not reported")
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test") {
		t.Errorf("partial folder not removed after cancellation:\n%s", log())
	}
	if !strings.Contains(log(), "import got SIGTERM") {
		t.Errorf("doveadm import was not sent SIGTERM on cancellation:\n%s", log())
	}
}

func TestRestoreRejectsBadInput(t *testing.T) {
	e, _, _ := setup(t)
	for _, r := range []Request{
		{Domain: "example.test", Mailbox: "alice", Snapshot: "nothex!"},
		{Domain: "example.test", Mailbox: "alice", Snapshot: "abc"},
		{Domain: "example.test", Mailbox: "../alice", Snapshot: "latest"},
		{Domain: "example.test", Mailbox: "alice", Snapshot: "99999999"},
		{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "bad\nname"},
	} {
		if _, err := Run(context.Background(), e, r); err == nil {
			t.Errorf("%+v accepted", r)
		}
	}
}

func stagingEntries(e job.Env) []os.DirEntry {
	entries, _ := os.ReadDir(filepath.Join(e.Cfg.StateDir, "restore"))
	return entries
}

func TestRestoreFailsWhenDoveadmLogsErrorDespiteExitZero(t *testing.T) {
	e, env, _ := setup(t)
	env["FAKE_IMPORT_STDERR_ERROR"] = "1"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), "Permission denied") || !strings.Contains(err.Error(), "import") {
		t.Fatalf("err = %v", err)
	}
	if n := stagingEntries(e); len(n) != 0 {
		t.Errorf("staging left behind: %v", n)
	}
}

// doveadm import exits 0 and nothing arrived: the restore fails, saying
// which folders are short, and the (empty) target is removed.
func TestRestoreFailsWhenNoRestoredFolderExists(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_STATUS_EMPTY"] = "1"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), `brought back fewer messages than snapshot fedcba98 holds: "INBOX" 0 of 1, "Sent" 0 of 1`) {
		t.Fatalf("err = %v", err)
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test -- Restored 2026-10-15 fedcba98") {
		t.Errorf("the target was not removed:\n%s", log())
	}
	if n := stagingEntries(e); len(n) != 0 {
		t.Errorf("staging left behind: %v", n)
	}
}

func TestCleanupTreatsMissingMailboxAsClean(t *testing.T) {
	e, env, _ := setup(t)
	env["FAKE_IMPORT_EXIT"] = "75"
	env["FAKE_DELETE_EXIT"] = "68"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || strings.Contains(err.Error(), "also failed") {
		t.Fatalf("err = %v", err)
	}
	env["FAKE_DELETE_EXIT"] = "75"
	_, err = Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), "also failed") {
		t.Fatalf("other delete failures must still be reported: %v", err)
	}
}

func TestRestoreIgnoresUnrelatedDoveadmErrorLines(t *testing.T) {
	e, env, _ := setup(t)
	env["FAKE_IMPORT_STDERR_OTHER"] = "1"
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil || res.Messages != 2 {
		t.Fatalf("%+v %v", res, err)
	}
}

func TestErrorLinesMentioning(t *testing.T) {
	stderr := []byte("doveadm(alice@example.test)<3380><abc>: Error: opendir(/srv/src) failed: Permission denied\nError: bare /srv/src\nInfo: Error: /srv/src mid-line\nError: other\nnoise /srv/src\n")
	got := errorLinesMentioning(stderr, "/srv/src")
	if len(got) != 3 || !strings.HasPrefix(got[0], "doveadm(") || got[1] != "Error: bare /srv/src" {
		t.Errorf("%q", got)
	}
}

func TestRestoreFailsWhenMailboxIsNotInSnapshot(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_RESTORE_EMPTY"] = "1"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || err.Error() != "mailbox alice@example.test is not in snapshot fedcba98" {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("ran doveadm import with nothing restored:\n%s", log())
	}
}

func TestRestoreFailsClosedWhenFolderListUnreadable(t *testing.T) {
	e, env, log := setup(t)
	list := filepath.Join(t.TempDir(), "list")
	os.WriteFile(list, []byte(strings.Repeat("x", 70000)+"\nRestored 2026-10-15 fedcba98\n"), 0o600)
	env["FAKE_LIST"] = list
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err == nil {
		t.Fatal("an unreadable folder list was treated as \"target does not exist\"")
	}
	if strings.Contains(log(), "restore ") {
		t.Error("ran restic restore although the folder list could not be read")
	}
}

func TestRestoreFailsClosedWhenStatusUnreadable(t *testing.T) {
	e, env, _ := setup(t)
	env["FAKE_STATUS_LONG"] = "1"
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err == nil {
		t.Fatal("an unreadable mailbox status was accepted")
	}
}

func TestRestoreUsesTheSubscriptionRepository(t *testing.T) {
	e, env, log := setup(t)
	res, err := Run(context.Background(), e, Request{Subscription: "example.test", Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil || res.Subscription != "example.test" || res.Unit != "mail" {
		t.Fatalf("%+v %v", res, err)
	}
	if !strings.Contains(log(), "snapshots --json --tag mail") {
		t.Errorf("%s", log())
	}
	b, _ := os.ReadFile(env["FAKE_LOG"] + ".env")
	if !strings.Contains(string(b), "RESTIC_REPOSITORY=/repo/example.test") {
		t.Errorf("%s", b)
	}
}

func TestRestoreInfersSubscriptionFromMailDomain(t *testing.T) {
	e, _, _ := setup(t)
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil || res.Subscription != "example.test" {
		t.Fatalf("%+v %v", res, err)
	}
}

func TestRestoreRefusesDomainOfAnotherSubscription(t *testing.T) {
	e, _, log := setup(t)
	for _, req := range []Request{
		{Subscription: "other.example.test", Domain: "example.test", Mailbox: "alice", Snapshot: "latest"},
		{Subscription: "nope.example.test", Domain: "example.test", Mailbox: "alice", Snapshot: "latest"},
		{Domain: "nope.example.test", Mailbox: "alice", Snapshot: "latest"},
	} {
		if _, err := Run(context.Background(), e, req); err == nil {
			t.Errorf("%+v accepted", req)
		}
	}
	if log() != "" {
		t.Errorf("restic or doveadm ran:\n%s", log())
	}
}

func TestRestoreFromAnotherIdsRepositoryIsRefused(t *testing.T) {
	e, _, log := setup(t)
	os.WriteFile(filepath.Join(e.Cfg.KeysDir, "example.test.id"), []byte("17\n"), 0o600)
	e.Inv.Subscriptions[0].ID = "42"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), `id "17"`) || !strings.Contains(err.Error(), `id "42"`) {
		t.Fatalf("err = %v", err)
	}
	if log() != "" {
		t.Errorf("restic or doveadm ran:\n%s", log())
	}
}

func TestRestoreFolderTakesTheNamespacePrefix(t *testing.T) {
	e, _, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	if res.RestoredTo != "INBOX.Restored 2026-10-15 fedcba98" {
		t.Errorf("%+v", res)
	}
	if l := log(); !strings.Contains(l, "/Maildir INBOX.Restored 2026-10-15 fedcba98 all") {
		t.Errorf("import args:\n%s", l)
	}
}

func TestSourceFolderDropsTheLivePrefix(t *testing.T) {
	for _, c := range []struct{ folder, prefix, want string }{
		{"INBOX.Sent", "INBOX.", "Sent"},
		{"Sent", "INBOX.", "Sent"},
		{"INBOX", "INBOX.", "INBOX"},
		{"INBOX.", "INBOX.", "INBOX."},
		{"INBOX.Archive.2025", "INBOX.", "Archive.2025"},
		{"INBOX.Sent", "", "INBOX.Sent"},
	} {
		if got := sourceFolder(c.folder, c.prefix); got != c.want {
			t.Errorf("sourceFolder(%q, %q) = %q, want %q", c.folder, c.prefix, got, c.want)
		}
	}
}

// TestMailStageChownNeverLeavesTheStage swaps a mail folder that the walk
// has not reached yet for a symlink to a directory outside the stage, as
// the mail user could once a directory is theirs. No owner change may
// land outside the stage, and the stage root must be changed last.
func TestMailStageChownNeverLeavesTheStage(t *testing.T) {
	stage := filepath.Join(t.TempDir(), "run-1")
	m := filepath.Join(stage, "mail", "example.test", "alice", "Maildir")
	for _, d := range []string{"cur", ".Sent/cur", ".ZZZ/cur", ".AAA/cur"} {
		os.MkdirAll(filepath.Join(m, d), 0o700)
	}
	for _, f := range []string{"cur/1", ".Sent/cur/2", ".ZZZ/cur/3", ".AAA/cur/4"} {
		os.WriteFile(filepath.Join(m, f), []byte("x"), 0o600)
	}
	outside := t.TempDir()
	os.WriteFile(filepath.Join(outside, "passwd"), []byte("root"), 0o644)

	var calls []string
	swapped := ""
	record := func(p string) {
		calls = append(calls, p)
		if swapped != "" {
			return
		}
		// Swap a folder the walk has not reached yet.
		for _, d := range []string{".ZZZ", ".AAA", ".Sent"} {
			if !strings.HasPrefix(p, filepath.Join(m, d)) {
				swapped = filepath.Join(m, d)
				os.Rename(swapped, swapped+".moved")
				os.Symlink(outside, swapped)
				return
			}
		}
	}
	fdPath := func(fd int) string { p, _ := os.Readlink(fmt.Sprintf("/proc/self/fd/%d", fd)); return p }
	oldAt, oldF := fchownat, fchown
	fchownat = func(dirfd int, name string, uid, gid, flags int) error {
		if flags != unix_AT_SYMLINK_NOFOLLOW {
			t.Errorf("fchownat %s without AT_SYMLINK_NOFOLLOW", name)
		}
		record(filepath.Join(fdPath(dirfd), name))
		return nil
	}
	fchown = func(fd, uid, gid int) error { record(fdPath(fd)); return nil }
	t.Cleanup(func() { fchownat, fchown = oldAt, oldF })

	if err := chownStage(stage, 2000, 2000); err != nil {
		t.Fatal(err)
	}
	if swapped == "" {
		t.Fatal("no folder was swapped")
	}
	sawLink := false
	for _, c := range calls {
		if c != stage && !strings.HasPrefix(c, stage+"/") {
			t.Errorf("chown outside the stage: %s", c)
		}
		sawLink = sawLink || c == swapped
	}
	if !sawLink {
		t.Errorf("the symlink %s itself was not changed: %q", swapped, calls)
	}
	if calls[len(calls)-1] != stage {
		t.Errorf("the stage root was not changed last: %q", calls)
	}
	// Children before parents.
	seen := map[string]bool{}
	for _, c := range calls {
		for d := filepath.Dir(c); strings.HasPrefix(d, stage); d = filepath.Dir(d) {
			if seen[d] {
				t.Errorf("%s changed before its child %s", d, c)
			}
		}
		seen[c] = true
	}
}

// fakeFileSystems puts each directory on its own file system (dev) with
// free bytes free, or with plenty when it is not listed.
func fakeFileSystems(t *testing.T, devs map[string]uint64, free map[string]uint64) {
	t.Helper()
	oldStat, oldStatfs := stat, statfs
	devOf := func(p string) uint64 {
		for d, n := range devs {
			if p == d || strings.HasPrefix(p, d+"/") {
				return n
			}
		}
		return 99
	}
	stat = func(p string, st *syscall.Stat_t) error { st.Dev = devOf(p); return nil }
	statfs = func(p string, st *syscall.Statfs_t) error {
		st.Bsize, st.Frsize, st.Bavail = 1, 1, 1<<50
		for d, n := range devs {
			if devOf(p) == n {
				if f, ok := free[d]; ok {
					st.Bavail = f
				}
			}
		}
		return nil
	}
	t.Cleanup(func() { stat, statfs = oldStat, oldStatfs })
}

// TestMailRestoreRefusesWithoutFreeSpace: a mail restore needs room for
// the mailbox in the staging file system (<state_dir>/restore) and in the
// mailbox's, twice when they are one file system; without it, nothing is
// restored or imported.
func TestMailRestoreRefusesWithoutFreeSpace(t *testing.T) {
	const mib = 1 << 20
	for name, c := range map[string]struct {
		sameFS     bool
		stageFree  uint64
		mailFree   uint64
		wantRefuse string
	}{
		"staging full":                  {stageFree: 100 * mib, mailFree: 1 << 40, wantRefuse: "restore"},
		"mailbox file system full":      {stageFree: 1 << 40, mailFree: 100 * mib, wantRefuse: "mail"},
		"one file system, room for two": {sameFS: true, stageFree: MinSpaceReserve + 12},
		"one file system, room for one": {sameFS: true, stageFree: MinSpaceReserve + 7, wantRefuse: "restore"},
		"room on both":                  {stageFree: 1 << 40, mailFree: 1 << 40},
	} {
		t.Run(name, func(t *testing.T) {
			e, _, log := setup(t)
			stage := filepath.Join(e.Cfg.StateDir, "restore")
			mail := filepath.Dir(filepath.Dir(filepath.Dir(string(e.Locator))))
			devs := map[string]uint64{stage: 1, mail: 2}
			if c.sameFS {
				devs[mail] = 1
				c.mailFree = c.stageFree
			}
			fakeFileSystems(t, devs, map[string]uint64{stage: c.stageFree, mail: c.mailFree})
			// The fake ls lists one 6-byte file under the mailbox.
			_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
			l := log()
			if c.wantRefuse == "" {
				if err != nil {
					t.Fatal(err)
				}
				return
			}
			want := "not enough free space for this restore in " + map[string]string{"restore": stage, "mail": filepath.Join(mail, "example.test", "alice", "Maildir")}[c.wantRefuse]
			if err == nil || !strings.Contains(err.Error(), want) {
				t.Fatalf("err = %v, want %q", err, want)
			}
			if !strings.Contains(l, "ls --json --recursive fedcba98") {
				t.Errorf("no size estimate:\n%s", l)
			}
			if strings.Contains(l, "restore fedcba98") || strings.Contains(l, "import ") {
				t.Errorf("restored or imported:\n%s", l)
			}
		})
	}
}

// A folder starting with - reaches doveadm after "--", as a name.
func TestRestoreFolderStartingWithDashIsLiteral(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_RESTORE_FOLDER"] = "-ubob@example.test"
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "-ubob@example.test"}); err != nil {
		t.Fatal(err)
	}
	l := log()
	if !strings.Contains(l, "import -s -u alice@example.test -- maildir:") || !strings.Contains(l, "Restored 2026-10-15 fedcba98 mailbox -ubob@example.test") {
		t.Errorf("import args:\n%s", l)
	}
	if !strings.Contains(l, "mailbox status -u alice@example.test -- messages") {
		t.Errorf("status args:\n%s", l)
	}
}

// A folder that is not in the restored copy is refused with a clear
// error before doveadm import runs.
func TestRestoreFolderNotInSnapshot(t *testing.T) {
	e, _, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "INBOX.Nope"})
	if err == nil || err.Error() != `folder "INBOX.Nope" is not in snapshot fedcba98 of alice@example.test` {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("doveadm import ran:\n%s", log())
	}
	for _, f := range []string{"INBOX.Sent", "Sent", "INBOX"} {
		if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "01234567", Folder: f}); err != nil && !strings.Contains(err.Error(), "already exists") {
			t.Errorf("%s: %v", f, err)
		}
	}
}

// The folder is the customer's free text and the lookup runs as root: it
// never leaves the staged Maildir and never follows a symlink, so it
// cannot tell the customer whether a directory exists elsewhere.
func TestStagedFolderStaysInTheMaildir(t *testing.T) {
	stage := t.TempDir()
	m := filepath.Join(stage, "box", "Maildir")
	os.MkdirAll(filepath.Join(m, ".Sent"), 0o700)
	os.Symlink("/etc", filepath.Join(m, ".Link"))
	os.Symlink(m, filepath.Join(stage, "alias"))
	for _, prefix := range []string{"INBOX.", "INBOX/", ""} {
		for _, folder := range []string{
			"../../../../etc", strings.Repeat("../", 30) + "etc", "./../../etc", "/etc", "..", ".", "Sent/../../..", "Link",
		} {
			if stagedFolderExists(stage, "box/Maildir", folder, prefix) {
				t.Errorf("prefix %q: folder %q found", prefix, folder)
			}
		}
		if !stagedFolderExists(stage, "box/Maildir", "Sent", prefix) {
			t.Errorf("prefix %q: Sent not found", prefix)
		}
		// A Maildir reached through a symlink is not looked into.
		if stagedFolderExists(stage, "alias", "Sent", prefix) {
			t.Errorf("prefix %q: Sent found through a symlinked Maildir", prefix)
		}
	}
}

// Probe: a restore asking for a folder that climbs out of the staged
// Maildir to a directory that exists gets the same "not in snapshot"
// error as any missing folder, and doveadm import never runs.
func TestRestoreFolderTraversalIsNotInSnapshot(t *testing.T) {
	e, _, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	for _, f := range []string{"../../../../etc", strings.Repeat("../", 30) + "etc"} {
		_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: f})
		if err == nil || !strings.Contains(err.Error(), "is not in snapshot fedcba98 of alice@example.test") {
			t.Errorf("%s: err = %v", f, err)
		}
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("doveadm import ran:\n%s", log())
	}
}

func TestStagedFolderNamesOnDisk(t *testing.T) {
	m := t.TempDir()
	for _, d := range []string{".Sent", ".Archive.2025", ".Entw&APw-rfe", ".A&-B"} {
		os.Mkdir(filepath.Join(m, d), 0o700)
	}
	for folder, want := range map[string]bool{"Sent": true, "INBOX": true, "inbox": true, "Archive.2025": true, "Entwürfe": true, "A&B": true, "Drafts": false} {
		if got := stagedFolderExists(m, "", folder, "INBOX."); got != want {
			t.Errorf("%s: %v", folder, got)
		}
	}
	if !stagedFolderExists(m, "", "Archive/2025", "INBOX/") {
		t.Error("a / separated folder")
	}
	for in, want := range map[string]string{"Entwürfe": "Entw&APw-rfe", "A&B": "A&-B", "日本語": "&ZeVnLIqe-", "plain": "plain"} {
		if got := encodeMUTF7(in); got != want {
			t.Errorf("encodeMUTF7(%q) = %q, want %q", in, got, want)
		}
	}
}

// A mailbox name with glob characters is escaped in restic's --include,
// so it matches only itself.
func TestRestoreMailboxWithGlobCharacters(t *testing.T) {
	e, _, log := setup(t)
	mail := filepath.Dir(filepath.Dir(filepath.Dir(string(e.Locator))))
	os.MkdirAll(filepath.Join(mail, "example.test", "a[b*", "Maildir", "cur"), 0o700)
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "a[b*", Snapshot: "latest"}); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(log(), "--include "+filepath.Join(mail, "example.test")+`/a\[b\*/Maildir`) {
		t.Errorf("include not escaped:\n%s", log())
	}
}

// maildirTree writes a Maildir for the fake restic to restore: each key is
// a folder directory ("" for INBOX, ".Sent" and so on) and each value the
// message file names in it ("new/" before a name puts it in new/).
func maildirTree(t *testing.T, folders map[string][]string) string {
	t.Helper()
	root := t.TempDir()
	for dir, files := range folders {
		for _, sub := range []string{"cur", "new", "tmp"} {
			if err := os.MkdirAll(filepath.Join(root, dir, sub), 0o700); err != nil {
				t.Fatal(err)
			}
		}
		for _, f := range files {
			sub := "cur"
			if n, ok := strings.CutPrefix(f, "new/"); ok {
				sub, f = "new", n
			}
			if err := os.WriteFile(filepath.Join(root, dir, sub, f), []byte("Subject: "+dir+" "+f+"\n\nx\n"), 0o600); err != nil {
				t.Fatal(err)
			}
		}
	}
	return root
}

// messages returns n message file names.
func messages(n int) []string {
	var out []string
	for i := 1; i <= n; i++ {
		out = append(out, fmt.Sprintf("17000000%02d.M%dP1.host,S=10:2,S", i, i))
	}
	return out
}

// utf8Mailbox is the mailbox of the production fault, as Dovecot 2.4 with
// mailbox_list_utf8 = yes stores it: folder directories in UTF-8.
func utf8Mailbox(t *testing.T) string {
	return maildirTree(t, map[string][]string{
		"":                    messages(2),
		".Sent":               messages(3),
		".Träger":             messages(4),
		".Projekte.Übersicht": messages(5),
		".Plain Folder":       messages(6),
		".R&D":                messages(2),
		".Trash":              nil,
	})
}

// The core asks Dovecot whether folder names are stored in UTF-8, and
// passes -p mailbox_list_utf8=yes to doveadm import, before "--", only
// when the answer is exactly yes. Dovecot 2.3 answers an empty line for a
// setting it does not know, and refuses -p.
func TestRestoreAsksDovecotWhetherFolderNamesAreUTF8(t *testing.T) {
	for answer, want := range map[string]bool{"yes": true, "no": false, "": false, "YES": false, "yes please": false} {
		t.Run(fmt.Sprintf("%q", answer), func(t *testing.T) {
			e, env, log := setup(t)
			env["FAKE_CONFIG_UTF8"] = answer
			if !want {
				env["FAKE_NO_P"] = "1"
			}
			if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err != nil {
				t.Fatal(err)
			}
			l := log()
			if !strings.Contains(l, "config -h mailbox_list_utf8\n") {
				t.Errorf("Dovecot was not asked:\n%s", l)
			}
			passed := strings.Contains(l, "import -s -u alice@example.test -p mailbox_list_utf8=yes -- maildir:")
			if passed != want || (!want && strings.Contains(l, "-p ")) {
				t.Errorf("answer %q: option passed %v, want %v:\n%s", answer, passed, want, l)
			}
		})
	}
}

// When Dovecot cannot be asked, the restore fails plainly before anything
// is restored or imported: guessing wrong loses folders or names them wrongly.
func TestRestoreFailsWhenDovecotCannotBeAsked(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_CONFIG_EXIT"] = "89"
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), "cannot tell whether Dovecot stores folder names in UTF-8") || !strings.Contains(err.Error(), "nothing was restored") {
		t.Fatalf("err = %v", err)
	}
	if l := log(); strings.Contains(l, "restore fedcba98") || strings.Contains(l, "import ") {
		t.Errorf("restored or imported without the answer:\n%s", l)
	}
}

// The production fault: Dovecot 2.4 with mailbox_list_utf8 = yes. With
// the option every folder arrives, under its exact name.
func TestRestoreBringsBackNonASCIIFoldersOnDovecot24(t *testing.T) {
	e, env, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	env["FAKE_DOVECOT24"] = "1"
	env["FAKE_CONFIG_UTF8"] = "yes"
	env["FAKE_RESTORE_TREE"] = utf8Mailbox(t)
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Messages != 22 || res.RestoredTo != "INBOX.Restored 2026-10-15 fedcba98" {
		t.Errorf("%+v", res)
	}
	if l := log(); !strings.Contains(l, "-f tab mailbox status -u alice@example.test -- messages INBOX.Restored 2026-10-15 fedcba98*\n") {
		t.Errorf("status args:\n%s", l)
	}
}

// Without the option Dovecot 2.4 leaves the UTF-8 folders out and exits
// 0, as on the production server. The check after the import catches
// it: the restore fails naming each short folder and its counts, and the
// incomplete target is removed.
func TestRestoreFailsWhenFoldersAreLeftOut(t *testing.T) {
	e, env, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	env["FAKE_DOVECOT24"] = "1"
	env["FAKE_RESTORE_TREE"] = utf8Mailbox(t)
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil {
		t.Fatal("a restore that left folders out succeeded")
	}
	for _, want := range []string{
		`the restore of alice@example.test brought back fewer messages than snapshot fedcba98 holds: `,
		`"Projekte.Übersicht" 0 of 5`, `"Träger" 0 of 4`,
		`the incomplete folder "INBOX.Restored 2026-10-15 fedcba98" was removed`,
	} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("err = %v\nwant %s", err, want)
		}
	}
	if strings.Contains(err.Error(), `"Sent"`) || strings.Contains(err.Error(), `"Trash"`) {
		t.Errorf("a folder that arrived, or an empty one, is named: %v", err)
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test -- INBOX.Restored 2026-10-15 fedcba98") {
		t.Errorf("the incomplete target was not removed:\n%s", log())
	}
	if n := stagingEntries(e); len(n) != 0 {
		t.Errorf("staging left behind: %v", n)
	}
}

// Folders are compared one by one: a total that matches can hide one
// folder's loss behind another's surplus.
func TestRestoreShortFolderFailsEvenWhenTheTotalMatches(t *testing.T) {
	e, env, log := setup(t)
	out := filepath.Join(t.TempDir(), "status")
	os.WriteFile(out, []byte("mailbox\tmessages\nRestored 2026-10-15 fedcba98\t0\nRestored 2026-10-15 fedcba98.INBOX\t2\n"), 0o600)
	env["FAKE_STATUS_OUT"] = out
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || !strings.Contains(err.Error(), `holds: "Sent" 0 of 1;`) {
		t.Fatalf("err = %v", err)
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test -- Restored 2026-10-15 fedcba98") {
		t.Errorf("the incomplete target was not removed:\n%s", log())
	}
}

// An unexpected status answer is not read as success.
func TestRestoreRefusesAStatusWithoutItsHeader(t *testing.T) {
	e, env, log := setup(t)
	out := filepath.Join(t.TempDir(), "status")
	os.WriteFile(out, []byte("Restored 2026-10-15 fedcba98.INBOX messages=1\nRestored 2026-10-15 fedcba98.Sent messages=1\n"), 0o600)
	env["FAKE_STATUS_OUT"] = out
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err == nil || !strings.Contains(err.Error(), "mailbox status") {
		t.Fatalf("err = %v", err)
	}
	if !strings.Contains(log(), "mailbox delete -r -s -u alice@example.test") {
		t.Errorf("the unverified target was not removed:\n%s", log())
	}
}

// Two files with one base name in a folder are one message whose flags
// changed while the backup ran. Dovecot would rename one in the stage and
// leave it out of the import; the core keeps one of them (in cur/, with
// the most flags) before the import, so the count it checks is the
// number of messages.
func TestRestoreKeepsOneFilePerMessageInTheStage(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_RESTORE_TREE"] = maildirTree(t, map[string][]string{
		"":      {"1700000001.M1P1.host,S=10:2,S", "1700000001.M1P1.host,S=10:2,FS", "1700000002.M2P1.host,S=10:2,S", "new/1700000003.M3P1.host,S=10", "new/1700000002.M2P1.host,S=10"},
		".Sent": {"1700000004.M4P1.host,S=10:2,S", ".hidden"},
	})
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Messages != 4 {
		t.Errorf("%+v", res)
	}
	l := log()
	if !strings.Contains(l, "1700000001.M1P1.host,S=10:2,FS") || strings.Contains(l, "1700000001.M1P1.host,S=10:2,S\n") {
		t.Errorf("the file with the most flags was not the one kept:\n%s", l)
	}
	if !strings.Contains(l, "1700000002.M2P1.host,S=10:2,S") || strings.Contains(l, "\n1700000002.M2P1.host,S=10\n") {
		t.Errorf("the file in cur/ was not the one kept:\n%s", l)
	}
	if !strings.Contains(l, "1700000003.M3P1.host,S=10") {
		t.Errorf("a message in new/ was dropped:\n%s", l)
	}
}

// A single-folder restore of a non-ASCII folder on Dovecot 2.4: the
// option is passed, the folder is selected by its name without the
// namespace prefix, and its messages are checked.
func TestRestoreOneNonASCIIFolder(t *testing.T) {
	for _, folder := range []string{"INBOX.Träger", "INBOX.Projekte.Übersicht", "INBOX.R&D"} {
		t.Run(folder, func(t *testing.T) {
			e, env, log := setup(t)
			e.Cfg.MailFolderPrefix = "INBOX."
			env["FAKE_DOVECOT24"] = "1"
			env["FAKE_CONFIG_UTF8"] = "yes"
			env["FAKE_RESTORE_TREE"] = utf8Mailbox(t)
			res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: folder})
			if err != nil {
				t.Fatal(err)
			}
			want := map[string]int{"INBOX.Träger": 4, "INBOX.Projekte.Übersicht": 5, "INBOX.R&D": 2}[folder]
			if res.Messages != want {
				t.Errorf("%+v, want %d messages", res, want)
			}
			if l := log(); !strings.Contains(l, "-p mailbox_list_utf8=yes -- maildir:") || !strings.Contains(l, "INBOX.Restored 2026-10-15 fedcba98 mailbox "+strings.TrimPrefix(folder, "INBOX.")+"\n") {
				t.Errorf("import args:\n%s", l)
			}
		})
	}
}

// The same folder without the option is left out by Dovecot 2.4; the
// restore says so instead of "no folder exists".
func TestRestoreOneFolderLeftOutSaysWhich(t *testing.T) {
	e, env, _ := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	env["FAKE_DOVECOT24"] = "1"
	env["FAKE_RESTORE_TREE"] = utf8Mailbox(t)
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "INBOX.Träger"})
	if err == nil || !strings.Contains(err.Error(), `holds: "Träger" 0 of 4;`) {
		t.Fatalf("err = %v", err)
	}
}

// A folder that is in the snapshot but holds no messages is refused
// plainly before the import, as is a mailbox without any.
func TestRestoreOfAnEmptyFolderSaysSo(t *testing.T) {
	e, env, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	env["FAKE_RESTORE_TREE"] = utf8Mailbox(t)
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "INBOX.Trash"})
	if err == nil || err.Error() != `folder "INBOX.Trash" in snapshot fedcba98 of alice@example.test holds no messages; nothing to restore` {
		t.Fatalf("err = %v", err)
	}
	env["FAKE_RESTORE_TREE"] = maildirTree(t, map[string][]string{"": nil, ".Sent": nil})
	_, err = Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || err.Error() != `mailbox alice@example.test in snapshot fedcba98 holds no messages; nothing to restore` {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("doveadm import ran:\n%s", log())
	}
}

// On a store with modified UTF-7 directory names (Dovecot 2.3's default)
// the folder Dovecot restores is the decoded name; on a UTF-8 store the
// directory name is the folder name, "&" and all.
func TestStagedFolderNames(t *testing.T) {
	m := maildirTree(t, map[string][]string{
		"": messages(1), ".Tr&AOQ-ger": messages(2), ".R&-D": messages(3), ".Projekte.&ANw-bersicht": messages(4), ".Bad&Zm9v": messages(1),
	})
	os.Symlink(filepath.Join(m, ".Tr&AOQ-ger"), filepath.Join(m, ".Link"))
	os.WriteFile(filepath.Join(m, ".file"), []byte("x"), 0o600)
	for _, c := range []struct {
		utf8 bool
		sep  string
		want map[string]int
	}{
		{false, ".", map[string]int{"INBOX": 1, "Träger": 2, "R&D": 3, "Projekte.Übersicht": 4, "Bad&Zm9v": 1}},
		{true, ".", map[string]int{"INBOX": 1, "Tr&AOQ-ger": 2, "R&-D": 3, "Projekte.&ANw-bersicht": 4, "Bad&Zm9v": 1}},
		{false, "/", map[string]int{"INBOX": 1, "Träger": 2, "R&D": 3, "Projekte/Übersicht": 4, "Bad&Zm9v": 1}},
	} {
		folders, err := prepareStage(m, c.utf8)
		if err != nil {
			t.Fatal(err)
		}
		got := map[string]int{}
		for _, f := range folders {
			got[f.name(c.sep)] = f.Messages
		}
		if fmt.Sprint(got) != fmt.Sprint(c.want) {
			t.Errorf("utf8 %v sep %q: %v, want %v", c.utf8, c.sep, got, c.want)
		}
	}
	for in, want := range map[string]string{"Entw&APw-rfe": "Entwürfe", "A&-B": "A&B", "&ZeVnLIqe-": "日本語", "plain": "plain"} {
		if got, ok := decodeMUTF7(in); !ok || got != want {
			t.Errorf("decodeMUTF7(%q) = %q, %v, want %q", in, got, ok, want)
		}
	}
	for _, bad := range []string{"&", "&AOQ", "Tr&AOQ", "&Zm9v-", "&-x&"} {
		if got, ok := decodeMUTF7(bad); ok {
			t.Errorf("decodeMUTF7(%q) = %q, accepted", bad, got)
		}
	}
}

// Two staged directories that Dovecot gives one folder name (a raw UTF-8
// ".Träger" beside its modified UTF-7 form on a store that is not UTF-8,
// or a ".INBOX" beside the Maildir's own INBOX) cannot both arrive under
// that name, and one count would hide the other's loss. The restore is
// refused before the import, naming the folder and both directories.
func TestRestoreRefusesTwoFoldersWithOneName(t *testing.T) {
	for _, c := range []struct {
		name string
		tree map[string][]string
		want string
	}{
		{"utf7 and utf8", map[string][]string{"": messages(1), ".Träger": messages(2), ".Tr&AOQ-ger": messages(3)},
			`snapshot fedcba98 of alice@example.test holds two folders that Dovecot names "Träger" (directories ".Tr&AOQ-ger" and ".Träger"); nothing was restored`},
		{"inbox", map[string][]string{"": messages(1), ".INBOX": messages(2)},
			`snapshot fedcba98 of alice@example.test holds two folders that Dovecot names "INBOX" (directories "" and ".INBOX"); nothing was restored`},
		{"inbox case", map[string][]string{"": messages(1), ".inbox": messages(2)},
			`snapshot fedcba98 of alice@example.test holds two folders that Dovecot names "INBOX" (directories "" and ".inbox"); nothing was restored`},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, env, log := setup(t)
			env["FAKE_RESTORE_TREE"] = maildirTree(t, c.tree)
			_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
			if err == nil || err.Error() != c.want {
				t.Fatalf("err = %v\nwant %s", err, c.want)
			}
			if strings.Contains(log(), "import ") {
				t.Errorf("doveadm import ran:\n%s", log())
			}
			if n := stagingEntries(e); len(n) != 0 {
				t.Errorf("staging left behind: %v", n)
			}
		})
	}
}

// A single-folder restore is refused only when the chosen folder is the
// one with two directories; another folder of that mailbox still restores.
func TestRestoreOneFolderBesideTwoWithOneName(t *testing.T) {
	e, env, log := setup(t)
	e.Cfg.MailFolderPrefix = "INBOX."
	tree := maildirTree(t, map[string][]string{"": messages(1), ".Sent": messages(2), ".Träger": messages(2), ".Tr&AOQ-ger": messages(3)})
	env["FAKE_RESTORE_TREE"] = tree
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "INBOX.Träger"})
	if err == nil || !strings.Contains(err.Error(), `holds two folders that Dovecot names "Träger"`) {
		t.Fatalf("err = %v", err)
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("doveadm import ran:\n%s", log())
	}
	res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "INBOX.Sent"})
	if err != nil || res.Messages != 2 {
		t.Fatalf("%+v, %v", res, err)
	}
}

// Modified UTF-7 never encodes a printable ASCII character (RFC 3501
// 5.1.3) and never puts two base64 runs side by side. Dovecot 2.3.19
// does not decode such a name (doveadm import of a stage holding ".&AGE-"
// and ".&ANw-&APw-" says "Mailbox doesn't exist" for each and exits 68).
func TestDecodeMUTF7RefusesEncodedASCII(t *testing.T) {
	for _, bad := range []string{"&AGE-", "&AEEAQg-", "x&ACA-y", "&AOQAYQ-", "&ANw-&APw-"} {
		if got, ok := decodeMUTF7(bad); ok {
			t.Errorf("decodeMUTF7(%q) = %q, accepted", bad, got)
		}
	}
	for in, want := range map[string]string{"&ANwA,A-": "Üü", "&AOQA5A-": "ää", "&AB8-": "\x1f", "&ANw-&-": "Ü&", "&-&ANw-": "&Ü"} {
		if got, ok := decodeMUTF7(in); !ok || got != want {
			t.Errorf("decodeMUTF7(%q) = %q, %v, want %q", in, got, ok, want)
		}
	}
}

// The stage is prepared as root, removing extra copies of a message, so
// a snapshot that holds the Maildir itself as a symlink (to the live
// Maildir, say) is refused: nothing outside the stage is read or removed.
func TestRestoreRefusesASymlinkedMaildir(t *testing.T) {
	e, env, log := setup(t)
	outside := maildirTree(t, map[string][]string{"": {"1.h:2,S", "1.h:2,FS"}, ".X": {"2.h:2,S", "2.h:2,FS"}})
	env["FAKE_RESTORE_LINK"] = outside
	_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if err == nil || err.Error() != "mailbox alice@example.test in snapshot fedcba98 is not a directory but a symlink; nothing was restored" {
		t.Fatalf("err = %v", err)
	}
	for _, f := range []string{"cur/1.h:2,S", "cur/1.h:2,FS", ".X/cur/2.h:2,S", ".X/cur/2.h:2,FS"} {
		if _, err := os.Lstat(filepath.Join(outside, f)); err != nil {
			t.Errorf("a file outside the stage was touched: %v", err)
		}
	}
	if strings.Contains(log(), "import ") {
		t.Errorf("doveadm import ran:\n%s", log())
	}
	if n := stagingEntries(e); len(n) != 0 {
		t.Errorf("staging left behind: %v", n)
	}
}

// The hierarchy separator comes from Dovecot's own answer, not from the
// configured prefix: with an empty prefix the namespace may still use
// "/" (separator = /), and what arrived is still found and checked.
func TestRestoreReadsTheSeparatorFromDovecot(t *testing.T) {
	status := func(t *testing.T, lines ...string) string {
		out := filepath.Join(t.TempDir(), "status")
		os.WriteFile(out, []byte("mailbox\tmessages\n"+strings.Join(lines, "\n")+"\n"), 0o600)
		return out
	}
	tree := map[string][]string{"": messages(1), ".Sent": messages(2), ".Projekte.Übersicht": messages(5)}
	t.Run("all arrived", func(t *testing.T) {
		e, env, log := setup(t)
		env["FAKE_CONFIG_UTF8"] = "yes"
		env["FAKE_RESTORE_TREE"] = maildirTree(t, tree)
		env["FAKE_STATUS_OUT"] = status(t, "Restored 2026-10-15 fedcba98\t0", "Restored 2026-10-15 fedcba98/INBOX\t1",
			"Restored 2026-10-15 fedcba98/Sent\t2", "Restored 2026-10-15 fedcba98/Projekte\t0", "Restored 2026-10-15 fedcba98/Projekte/Übersicht\t5")
		res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
		if err != nil || res.Messages != 8 {
			t.Fatalf("%+v, %v", res, err)
		}
		if l := log(); !strings.Contains(l, "-f tab mailbox status -u alice@example.test -- messages Restored 2026-10-15 fedcba98*\n") {
			t.Errorf("status args:\n%s", l)
		}
	})
	t.Run("one short", func(t *testing.T) {
		e, env, _ := setup(t)
		env["FAKE_CONFIG_UTF8"] = "yes"
		env["FAKE_RESTORE_TREE"] = maildirTree(t, tree)
		env["FAKE_STATUS_OUT"] = status(t, "Restored 2026-10-15 fedcba98\t0", "Restored 2026-10-15 fedcba98/INBOX\t1",
			"Restored 2026-10-15 fedcba98/Sent\t2", "Restored 2026-10-15 fedcba98/Projekte/Übersicht\t4")
		_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
		if err == nil || !strings.Contains(err.Error(), `holds: "Projekte/Übersicht" 4 of 5;`) {
			t.Fatalf("err = %v", err)
		}
	})
	t.Run("single folder", func(t *testing.T) {
		e, env, _ := setup(t)
		env["FAKE_CONFIG_UTF8"] = "yes"
		env["FAKE_RESTORE_TREE"] = maildirTree(t, tree)
		env["FAKE_STATUS_OUT"] = status(t, "Restored 2026-10-15 fedcba98\t0", "Restored 2026-10-15 fedcba98/Projekte\t0", "Restored 2026-10-15 fedcba98/Projekte/Übersicht\t5")
		res, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest", Folder: "Projekte.Übersicht"})
		if err != nil || res.Messages != 5 {
			t.Fatalf("%+v, %v", res, err)
		}
	})
}

// A restore takes the target mailbox's lock before it looks at the
// mailbox and holds it until the import is checked; another holder (a
// restore into the same mailbox, or the removal of archived mail from it)
// makes it wait, and after the wait it refuses as busy before anything is
// read from the backup or imported.
func TestRestoreWaitsForTheMailboxLockThenRefuses(t *testing.T) {
	e, _, log := setup(t)
	saved := MailboxLockWait
	MailboxLockWait = 200 * time.Millisecond
	t.Cleanup(func() { MailboxLockWait = saved })
	unlock, err := job.LockMailbox(context.Background(), e.Cfg.StateDir, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	start := time.Now()
	_, err = Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
	if !errors.Is(err, job.ErrMailboxBusy) || !strings.Contains(err.Error(), "mailbox alice@example.test is busy") || !strings.Contains(err.Error(), "nothing was restored") {
		t.Fatalf("err = %v", err)
	}
	if d := time.Since(start); d < 200*time.Millisecond {
		t.Errorf("refused after %s, before its wait", d)
	}
	if l := log(); strings.Contains(l, "mailbox list") || strings.Contains(l, "restore ") || strings.Contains(l, "import ") {
		t.Errorf("worked on the mailbox without its lock:\n%s", l)
	}
	if entries := stagingEntries(e); len(entries) != 0 {
		t.Errorf("staged without the lock: %v", entries)
	}
	unlock()
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err != nil {
		t.Fatalf("refused after the lock was released: %v", err)
	}
	// The lock is released when the restore ends.
	u2, err := job.LockMailbox(context.Background(), e.Cfg.StateDir, "alice@example.test", 0)
	if err != nil {
		t.Fatalf("the restore kept the mailbox lock: %v", err)
	}
	u2()
}

// Two restores into one mailbox run one after the other: the second
// starts its import only once the first has imported and been checked.
func TestTwoRestoresIntoOneMailboxRunOneAfterTheOther(t *testing.T) {
	e, env, log := setup(t)
	env["FAKE_IMPORT_SLEEP"] = "1"
	errs := make(chan error, 2)
	for _, snap := range []string{"latest", "01234567"} {
		go func(snap string) {
			_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: snap})
			errs <- err
		}(snap)
	}
	for i := 0; i < 2; i++ {
		if err := <-errs; err != nil {
			t.Fatal(err)
		}
	}
	var order []string
	for _, l := range strings.Split(log(), "\n") {
		switch {
		case strings.HasPrefix(l, "import "):
			order = append(order, "import")
		case strings.HasPrefix(l, "-f tab mailbox status "):
			order = append(order, "status")
		}
	}
	if strings.Join(order, " ") != "import status import status" {
		t.Errorf("the two restores overlapped: %v\n%s", order, log())
	}
}

// The lock is still held while the import is checked (mailbox status)
// and, when the check fails, while the incomplete folder is removed
// (mailbox delete): the fake doveadm stops in that step until the test
// has tried the lock, and the try must find the mailbox busy.
func TestRestoreHoldsTheMailboxLockThroughCheckAndRemoval(t *testing.T) {
	for _, c := range []struct {
		name, holdVar string
		env           map[string]string
		wantErr       bool
	}{
		{"while the import is checked", "FAKE_STATUS_HOLD", nil, false},
		{"while the incomplete folder is removed", "FAKE_DELETE_HOLD", map[string]string{"FAKE_IMPORT_DROP": "Sent"}, true},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, env, log := setup(t)
			hold := filepath.Join(t.TempDir(), "hold")
			env[c.holdVar] = hold
			for k, v := range c.env {
				env[k] = v
			}
			errs := make(chan error, 1)
			go func() {
				_, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"})
				errs <- err
			}()
			deadline := time.Now().Add(10 * time.Second)
			for {
				if _, err := os.Stat(hold + ".started"); err == nil {
					break
				}
				if time.Now().After(deadline) {
					os.WriteFile(hold+".release", nil, 0o600)
					t.Fatalf("the step never ran: %v\n%s", <-errs, log())
				}
				time.Sleep(10 * time.Millisecond)
			}
			u, lerr := job.LockMailbox(context.Background(), e.Cfg.StateDir, "alice@example.test", 0)
			if lerr == nil {
				u()
			}
			os.WriteFile(hold+".release", nil, 0o600)
			err := <-errs
			if !errors.Is(lerr, job.ErrMailboxBusy) {
				t.Errorf("the mailbox lock was free during the step: %v", lerr)
			}
			if (err != nil) != c.wantErr {
				t.Fatalf("err = %v", err)
			}
			u2, err := job.LockMailbox(context.Background(), e.Cfg.StateDir, "alice@example.test", 0)
			if err != nil {
				t.Fatalf("the restore kept the mailbox lock: %v", err)
			}
			u2()
		})
	}
}

// A lock on another mailbox does not hold up this one.
func TestRestoreIsNotHeldUpByAnotherMailboxLock(t *testing.T) {
	e, _, _ := setup(t)
	saved := MailboxLockWait
	MailboxLockWait = 100 * time.Millisecond
	t.Cleanup(func() { MailboxLockWait = saved })
	unlock, err := job.LockMailbox(context.Background(), e.Cfg.StateDir, "bob@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	if _, err := Run(context.Background(), e, Request{Domain: "example.test", Mailbox: "alice", Snapshot: "latest"}); err != nil {
		t.Fatal(err)
	}
}
