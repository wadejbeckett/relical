//go:build integration

package restic

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"io/fs"
	"math/rand"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

func realRunner(t *testing.T, repo string) Runner {
	t.Helper()
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	pw := filepath.Join(t.TempDir(), "pw")
	os.WriteFile(pw, []byte("integration-test-password\n"), 0o600)
	return Runner{Bin: bin, Repository: repo, PasswordFile: pw, Host: "itest", CacheDir: t.TempDir()}
}

func maildir(t *testing.T) string {
	t.Helper()
	m := filepath.Join(t.TempDir(), "alice", "Maildir")
	for _, d := range []string{"cur", "new", "tmp", ".Sent/cur", ".Sent/tmp"} {
		os.MkdirAll(filepath.Join(m, d), 0o700)
	}
	os.WriteFile(filepath.Join(m, "cur", "1.h:2,S"), []byte("Subject: one\n\nx\n"), 0o600)
	os.WriteFile(filepath.Join(m, ".Sent", "cur", "2.h:2,S"), []byte("Subject: two\n\nx\n"), 0o600)
	os.WriteFile(filepath.Join(m, "dovecot.index.cache"), []byte("cache"), 0o600)
	os.WriteFile(filepath.Join(m, ".Sent", "dovecot.index.log"), []byte("log"), 0o600)
	os.WriteFile(filepath.Join(m, "tmp", "inflight"), []byte("partial"), 0o600)
	os.WriteFile(filepath.Join(m, ".Sent", "tmp", "inflight"), []byte("partial"), 0o600)
	return m
}

func excludesFor(m string) []string {
	return []string{"**/dovecot.index*", "**/dovecot.list.index*", m + "/tmp/*", m + "/.*/tmp/*"}
}

func TestRealRepoRoundTrip(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if ok, err := r.Exists(ctx); ok || err != nil {
		t.Fatalf("before init: %v %v", ok, err)
	}
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	m := maildir(t)
	sum, err := r.Backup(ctx, []string{m}, []string{"backup"}, excludesFor(m))
	if err != nil || sum.SnapshotID == "" {
		t.Fatalf("%+v %v", sum, err)
	}
	target := t.TempDir()
	if err := r.Restore(ctx, sum.SnapshotID, target, []string{m}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"cur/1.h:2,S", ".Sent/cur/2.h:2,S"} {
		if _, err := os.Stat(filepath.Join(target, m, want)); err != nil {
			t.Errorf("missing %s", want)
		}
	}
	for _, gone := range []string{"dovecot.index.cache", ".Sent/dovecot.index.log", "tmp/inflight", ".Sent/tmp/inflight"} {
		if _, err := os.Stat(filepath.Join(target, m, gone)); err == nil {
			t.Errorf("excluded file %s was backed up", gone)
		}
	}
	if err := r.Check(ctx, "100%"); err != nil {
		t.Fatal(err)
	}
	bad := r
	bad.PasswordFile = filepath.Join(t.TempDir(), "wrong")
	os.WriteFile(bad.PasswordFile, []byte("wrong\n"), 0o600)
	if _, err := bad.Exists(ctx); ExitCode(err) != ExitWrongPassword {
		t.Fatalf("wrong password: %v", err)
	}
}

func freePort(t *testing.T) int {
	l, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer l.Close()
	return l.Addr().(*net.TCPAddr).Port
}

func TestAppendOnlyRefusesForget(t *testing.T) {
	srv := os.Getenv("RELICAL_REST_SERVER")
	if srv == "" {
		t.Skip("RELICAL_REST_SERVER not set")
	}
	port := freePort(t)
	cmd := exec.Command(srv, "--append-only", "--no-auth", "--path", t.TempDir(), "--listen", fmt.Sprintf("127.0.0.1:%d", port))
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { cmd.Process.Kill(); cmd.Wait() })
	for i := 0; i < 50; i++ {
		if c, err := net.Dial("tcp", fmt.Sprintf("127.0.0.1:%d", port)); err == nil {
			c.Close()
			break
		}
		time.Sleep(100 * time.Millisecond)
	}
	ctx := context.Background()
	r := realRunner(t, fmt.Sprintf("rest:http://127.0.0.1:%d/example.test/", port))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	m := maildir(t)
	for i := 0; i < 2; i++ {
		if _, err := r.Backup(ctx, []string{m}, []string{"backup"}, excludesFor(m)); err != nil {
			t.Fatal(err)
		}
		os.WriteFile(filepath.Join(m, "cur", fmt.Sprintf("x%d.h:2,S", i)), []byte("new"), 0o600)
	}
	err := r.Forget(ctx, "tags", config.Retention{Daily: 1}, true)
	if err == nil {
		t.Fatal("append-only server allowed forget --prune")
	}
	s, _ := r.Snapshots(ctx, "backup")
	if len(s) != 2 {
		t.Fatalf("snapshots after refused forget: %d", len(s))
	}
	if !strings.Contains(err.Error(), "exit") {
		t.Errorf("unexpected error shape: %v", err)
	}
}

// TestStaleLockIsRemovedByUnlock leaves the stale lock that a SIGKILLed
// backup leaves behind, shows check cannot get past it, and shows that
// Unlock (as run before every forget and check) clears it.
func TestStaleLockIsRemovedByUnlock(t *testing.T) {
	ctx := context.Background()
	repo := filepath.Join(t.TempDir(), "repo")
	r := realRunner(t, repo)
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	src := t.TempDir()
	big := make([]byte, 8<<20) // incompressible, so the upload limit really slows the backup
	rand.New(rand.NewSource(1)).Read(big)
	if err := os.WriteFile(filepath.Join(src, "big"), big, 0o600); err != nil {
		t.Fatal(err)
	}
	slow := r
	slow.LimitUploadKiB = 64 // keeps the backup running long enough to be killed mid-run
	cmd := slow.command(ctx, "backup", src)
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	locked := false
	for i := 0; i < 300 && !locked; i++ {
		if e, _ := os.ReadDir(filepath.Join(repo, "locks")); len(e) > 0 {
			locked = true
			break
		}
		time.Sleep(20 * time.Millisecond)
	}
	// Let restic finish writing the lock file and get into the upload, as
	// a backup killed by the OOM killer or a power loss would be.
	time.Sleep(time.Second)
	cmd.Process.Kill()
	t.Logf("killed backup: %v", cmd.Wait())
	if !locked {
		t.Fatal("backup never took a lock")
	}
	if e, _ := os.ReadDir(filepath.Join(repo, "locks")); len(e) == 0 {
		t.Fatal("SIGKILLed backup left no lock behind")
	}

	blocked, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	err := r.Check(blocked, "")
	if err == nil {
		t.Fatal("check succeeded despite the stale lock")
	}
	if !strings.Contains(err.Error(), "cancelled") {
		t.Errorf("check before unlock: %v", err)
	}
	t.Logf("check before unlock: %v", err)

	if err := r.Unlock(ctx); err != nil {
		t.Fatal(err)
	}
	if e, _ := os.ReadDir(filepath.Join(repo, "locks")); len(e) != 0 {
		t.Errorf("locks left after unlock: %d", len(e))
	}
	if err := r.Check(ctx, ""); err != nil {
		t.Fatalf("check after unlock: %v", err)
	}
}

// TestForgetGroupsByTags shows that --group-by tags keeps each tag set
// apart: with keep-daily 1, the newest snapshot of each group survives.
func TestForgetGroupsByTags(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	src := t.TempDir()
	newest := map[string]string{}
	for i := 0; i < 2; i++ {
		os.WriteFile(filepath.Join(src, "f"), []byte(fmt.Sprint(i)), 0o600)
		sum, err := r.Backup(ctx, []string{src}, []string{"files"}, nil)
		if err != nil {
			t.Fatal(err)
		}
		newest["files"] = sum.SnapshotID
		sum, err = r.BackupStdin(ctx, []string{"echo", fmt.Sprint("dump ", i)}, "db1.sql", []string{"db", "db:db1"})
		if err != nil {
			t.Fatal(err)
		}
		newest["db,db:db1"] = sum.SnapshotID
	}
	if err := r.Forget(ctx, "tags", config.Retention{Daily: 1}, true); err != nil {
		t.Fatal(err)
	}
	snaps, err := r.Snapshots(ctx, "")
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]string{}
	for _, s := range snaps {
		got[strings.Join(s.Tags, ",")] = s.ID
	}
	if len(snaps) != 2 || got["files"] != newest["files"] || got["db,db:db1"] != newest["db,db:db1"] {
		t.Fatalf("kept %+v, want the newest of each group %v", snaps, newest)
	}
}

// TestForgetKeepsArchiveTagged shows that backup retention never removes
// a snapshot tagged archive: with keep-daily 1 and prune, every
// archive-tagged snapshot survives (also in a group of its own tag set
// where only one would otherwise be kept), and the files group keeps only
// its newest. It also pins --keep-last: with keep-daily 0 and keep-last 2
// the two newest snapshots of a group survive.
func TestForgetKeepsArchiveTagged(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	src := t.TempDir()
	archived := map[string]bool{}
	var files []string
	for i := 0; i < 3; i++ {
		os.WriteFile(filepath.Join(src, "f"), []byte(fmt.Sprint(i)), 0o600)
		sum, err := r.Backup(ctx, []string{src}, []string{"files"}, nil)
		if err != nil {
			t.Fatal(err)
		}
		files = append(files, sum.SnapshotID)
		for _, tags := range [][]string{{ArchiveTag, "aid:a1", "kind:content"}, {ArchiveTag, "aid:a1", fmt.Sprint("rid:r", i)}} {
			sum, err := r.Backup(ctx, []string{src}, tags, nil)
			if err != nil {
				t.Fatal(err)
			}
			archived[sum.SnapshotID] = true
		}
	}
	if err := r.Forget(ctx, "tags", config.Retention{Daily: 1}, true); err != nil {
		t.Fatal(err)
	}
	snaps, err := r.Snapshots(ctx, "")
	if err != nil {
		t.Fatal(err)
	}
	kept := map[string]bool{}
	for _, s := range snaps {
		kept[s.ID] = true
	}
	for id := range archived {
		if !kept[id] {
			t.Errorf("archive snapshot %s was forgotten", id)
		}
	}
	if len(snaps) != len(archived)+1 || !kept[files[2]] {
		t.Fatalf("kept %d snapshots, want the %d archive ones and the newest files one", len(snaps), len(archived))
	}
	if err := r.Check(ctx, ""); err != nil {
		t.Fatalf("check after prune: %v", err)
	}

	// keep-last 2 with no other keep: the two newest of the files group.
	for i := 3; i < 5; i++ {
		os.WriteFile(filepath.Join(src, "f"), []byte(fmt.Sprint(i)), 0o600)
		sum, err := r.Backup(ctx, []string{src}, []string{"files"}, nil)
		if err != nil {
			t.Fatal(err)
		}
		files = append(files, sum.SnapshotID)
	}
	if err := r.Forget(ctx, "tags", config.Retention{Last: 2}, true); err != nil {
		t.Fatal(err)
	}
	if snaps, err = r.Snapshots(ctx, ""); err != nil {
		t.Fatal(err)
	}
	kept = map[string]bool{}
	for _, s := range snaps {
		kept[s.ID] = true
	}
	if len(snaps) != len(archived)+2 || !kept[files[3]] || !kept[files[4]] {
		t.Fatalf("keep-last 2 kept %d snapshots", len(snaps))
	}
}

// TestBackupStdinFailingCommandSavesNothing shows restic 0.19 fails, and
// saves no snapshot, when the --stdin-from-command command exits non-zero
// after writing part of its output.
func TestBackupStdinFailingCommandSavesNothing(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	_, err := r.BackupStdin(ctx, []string{"sh", "-c", "echo 'CREATE TABLE t;'; echo 'mysqldump: Got error: 2013' >&2; exit 2"}, "db1.sql", []string{"db", "db:db1"})
	if err == nil {
		t.Fatal("failing command accepted")
	}
	if !strings.Contains(err.Error(), "exit status 2") || !strings.Contains(err.Error(), "Got error: 2013") {
		t.Errorf("error does not carry the command's failure: %v", err)
	}
	if s, err := r.Snapshots(ctx, ""); err != nil || len(s) != 0 {
		t.Fatalf("snapshots after a failed dump: %+v %v", s, err)
	}
	sum, err := r.BackupStdin(ctx, []string{"echo", "CREATE TABLE t;"}, "db1.sql", []string{"db", "db:db1"})
	if err != nil || sum.SnapshotID == "" {
		t.Fatalf("%+v %v", sum, err)
	}
	s, _ := r.Snapshots(ctx, "db:db1")
	if len(s) != 1 || len(s[0].Paths) != 1 || s[0].Paths[0] != "/db1.sql" {
		t.Fatalf("%+v", s)
	}
	n, err := r.Stats(ctx)
	if err != nil || n == 0 {
		t.Fatalf("stats: %d %v", n, err)
	}
}

// TestFilesExcludesAndCaches backs up a webspace with anchored excludes
// and a CACHEDIR.TAG directory, as the files unit does.
func TestFilesExcludesAndCaches(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	home := filepath.Join(t.TempDir(), "odd[1]")
	for _, d := range []string{"httpdocs/logs", "logs", "tmp", "cache"} {
		os.MkdirAll(filepath.Join(home, d), 0o700)
	}
	for _, f := range []string{"httpdocs/index.php", "httpdocs/logs/keep.txt", "logs/access_log", "tmp/sess", "cache/blob"} {
		os.WriteFile(filepath.Join(home, f), []byte("x"), 0o600)
	}
	os.WriteFile(filepath.Join(home, "cache", "CACHEDIR.TAG"), []byte("Signature: 8a477f597d28d172789f06886806bc55\n"), 0o600)
	esc := strings.NewReplacer("[", `\[`).Replace(home)
	sum, err := r.Backup(ctx, []string{home}, []string{"files"}, []string{esc + "/logs/**", esc + "/tmp/**"}, "--exclude-caches")
	if err != nil {
		t.Fatal(err)
	}
	target := t.TempDir()
	if err := r.Restore(ctx, sum.SnapshotID, target, []string{esc}); err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"httpdocs/index.php", "httpdocs/logs/keep.txt", "cache/CACHEDIR.TAG"} {
		if _, err := os.Stat(filepath.Join(target, home, want)); err != nil {
			t.Errorf("missing %s", want)
		}
	}
	for _, gone := range []string{"logs/access_log", "tmp/sess", "cache/blob"} {
		if _, err := os.Stat(filepath.Join(target, home, gone)); err == nil {
			t.Errorf("excluded %s was backed up", gone)
		}
	}
}

// TestSftpArgsReachSshIntact runs the real restic against a fake ssh on
// PATH: a comma in sftp_args must reach ssh, not cut the value off, and
// -F /dev/null comes first although sftp_args leave it out.
func TestSftpArgsReachSshIntact(t *testing.T) {
	r := realRunner(t, "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test")
	dir := t.TempDir()
	argv := filepath.Join(dir, "argv")
	if err := os.WriteFile(filepath.Join(dir, "ssh"), []byte("#!/bin/sh\nfor a in \"$@\"; do echo \"[$a]\"; done > '"+argv+"'\nexit 1\n"), 0o755); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", dir+":"+os.Getenv("PATH"))
	r.SftpArgs = "-p 23 -o Ciphers=aes128-ctr,aes256-ctr -i /etc/relical/ssh/id_ed25519"
	if _, err := r.Exists(context.Background()); err == nil {
		t.Fatal("fake ssh connected")
	}
	b, err := os.ReadFile(argv)
	if err != nil {
		t.Fatal(err)
	}
	got := strings.ReplaceAll(strings.TrimSpace(string(b)), "\n", " ")
	if !strings.Contains(got, "[-F] [/dev/null] [-p] [23] [-o] [Ciphers=aes128-ctr,aes256-ctr] [-i] [/etc/relical/ssh/id_ed25519]") {
		t.Errorf("ssh argv: %s", got)
	}
}

// webspace makes a small vhost-shaped tree and backs it up.
func webspace(t *testing.T, ctx context.Context, r Runner) (home, snapshot string) {
	t.Helper()
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	home = filepath.Join(t.TempDir(), "example.test")
	for _, d := range []string{"httpdocs/sub", "logs"} {
		os.MkdirAll(filepath.Join(home, d), 0o750)
	}
	os.WriteFile(filepath.Join(home, "httpdocs", "index.html"), []byte("hello\n"), 0o640)
	os.WriteFile(filepath.Join(home, "httpdocs", "sub", "deep.txt"), []byte("deep\n"), 0o600)
	os.WriteFile(filepath.Join(home, "logs", "access.log"), []byte("log\n"), 0o600)
	sum, err := r.Backup(ctx, []string{home}, []string{"files"}, nil)
	if err != nil {
		t.Fatal(err)
	}
	return home, sum.SnapshotID
}

func TestRealRestoreInclude(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	home, snap := webspace(t, ctx, r)
	target := t.TempDir()
	if err := r.Restore(ctx, snap, target, []string{home + "/httpdocs"}); err != nil {
		t.Fatal(err)
	}
	b, err := os.ReadFile(filepath.Join(target, home, "httpdocs", "sub", "deep.txt"))
	if err != nil || string(b) != "deep\n" {
		t.Fatalf("%q %v", b, err)
	}
	if fi, err := os.Stat(filepath.Join(target, home, "httpdocs", "index.html")); err != nil || fi.Mode().Perm() != 0o640 {
		t.Errorf("mode not kept: %v %v", fi, err)
	}
	if _, err := os.Stat(filepath.Join(target, home, "logs")); err == nil {
		t.Error("restored logs although only httpdocs was included")
	}
	// An include that matches nothing: exit 0 and nothing restored.
	empty := t.TempDir()
	if err := r.Restore(ctx, snap, empty, []string{home + "/nope"}); err != nil {
		t.Fatalf("restic restore with an unmatched include: %v", err)
	}
	if entries, _ := os.ReadDir(empty); len(entries) != 0 {
		t.Errorf("unmatched include restored %v", entries)
	}
}

func TestRealLsOneLevel(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	home, snap := webspace(t, ctx, r)
	nodes, truncated, err := r.Ls(ctx, snap, home, 100)
	if err != nil || truncated {
		t.Fatal(err, truncated)
	}
	got := []string{}
	for _, n := range nodes {
		got = append(got, n.Type+" "+n.Path)
	}
	// The directory itself, then its direct children only.
	want := []string{"dir " + home, "dir " + home + "/httpdocs", "dir " + home + "/logs"}
	if strings.Join(got, "\n") != strings.Join(want, "\n") {
		t.Fatalf("got\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
	if nodes[1].Name != "httpdocs" || nodes[1].MTime.IsZero() {
		t.Errorf("%+v", nodes[1])
	}
	file, _, err := r.Ls(ctx, snap, home+"/httpdocs/index.html", 100)
	if err != nil || len(file) != 1 || file[0].Type != "file" || file[0].Size != 6 || file[0].Name != "index.html" {
		t.Fatalf("file: %+v %v", file, err)
	}
	missing, _, err := r.Ls(ctx, snap, home+"/nope", 100)
	if err != nil || len(missing) != 0 {
		t.Fatalf("missing path: %+v %v", missing, err)
	}
	capped, truncated, err := r.Ls(ctx, snap, home, 2)
	if err != nil || !truncated || len(capped) != 2 {
		t.Fatalf("cap: %d %v %v", len(capped), truncated, err)
	}
}

func TestRealDumpStreams(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	sum, err := r.BackupStdin(ctx, []string{"printf", "CREATE TABLE t (id int);\n"}, "example_wp.sql", []string{"db", "db:example_wp"})
	if err != nil {
		t.Fatal(err)
	}
	var b strings.Builder
	if err := r.Dump(ctx, sum.SnapshotID, "/example_wp.sql", &b); err != nil {
		t.Fatal(err)
	}
	if b.String() != "CREATE TABLE t (id int);\n" {
		t.Fatalf("%q", b.String())
	}
	nodes, _, err := r.Ls(ctx, sum.SnapshotID, "/", 10)
	if err != nil || len(nodes) != 1 || nodes[0].Path != "/example_wp.sql" {
		t.Fatalf("ls /: %+v %v", nodes, err)
	}
	err = r.Dump(ctx, sum.SnapshotID, "/other.sql", io.Discard)
	if ExitCode(err) != 1 || !strings.Contains(err.Error(), "not found") {
		t.Fatalf("dump of a missing file: %v", err)
	}
}

// TestRealRestoreIncludeSiblingsAndEscapes pins what restore's include
// patterns rely on: a directory include leaves a sibling with the same
// prefix alone, and an escaped [ matches itself (job.GlobEscape).
func TestRealRestoreIncludeSiblingsAndEscapes(t *testing.T) {
	ctx := context.Background()
	r := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	if err := r.Init(ctx); err != nil {
		t.Fatal(err)
	}
	home := filepath.Join(t.TempDir(), "example.test")
	for _, d := range []string{"httpdocs", "httpdocs2", "a[b]", "ab"} {
		os.MkdirAll(filepath.Join(home, d), 0o750)
		os.WriteFile(filepath.Join(home, d, "f"), []byte(d), 0o600)
	}
	sum, err := r.Backup(ctx, []string{home}, []string{"files"}, nil)
	if err != nil {
		t.Fatal(err)
	}
	for include, want := range map[string]string{
		home + "/httpdocs": "httpdocs",
		home + `/a\[b]`:    "a[b]",
	} {
		target := t.TempDir()
		if err := r.Restore(ctx, sum.SnapshotID, target, []string{include}); err != nil {
			t.Fatal(err)
		}
		entries, _ := os.ReadDir(filepath.Join(target, home))
		if len(entries) != 1 || entries[0].Name() != want {
			t.Errorf("include %s restored %v, want only %s", include, entries, want)
		}
	}
	// The restore size of the whole snapshot and of one path.
	if n, files, err := r.RestoreSize(ctx, sum.SnapshotID, ""); err != nil || n < 8 || files < 2 {
		t.Errorf("whole snapshot: %d %d %v", n, files, err)
	}
	if n, files, err := r.RestoreSize(ctx, sum.SnapshotID, home+"/httpdocs2"); err != nil || n != uint64(len("httpdocs2")) || files == 0 {
		t.Errorf("httpdocs2: %d %d %v", n, files, err)
	}
}

// TestEveryHostIsSeen: a repository holding snapshots from two hosts (a
// changed server_id, or a subscription moved to another server on the
// same destination). snapshots lists both and forget, grouped by tags,
// keeps by retention across them, because the runner passes the host on
// backup only and never sets RESTIC_HOST.
func TestEveryHostIsSeen(t *testing.T) {
	ctx := context.Background()
	old := realRunner(t, filepath.Join(t.TempDir(), "repo"))
	old.Host = "oldhost"
	if err := old.Init(ctx); err != nil {
		t.Fatal(err)
	}
	m := maildir(t)
	if _, err := old.Backup(ctx, []string{m}, []string{"mail"}, nil); err != nil {
		t.Fatal(err)
	}
	cur := old
	cur.Host = "newhost"
	if _, err := cur.Backup(ctx, []string{m}, []string{"mail"}, nil); err != nil {
		t.Fatal(err)
	}
	snaps, err := cur.Snapshots(ctx, "mail")
	if err != nil || len(snaps) != 2 {
		t.Fatalf("%+v %v", snaps, err)
	}
	hosts := map[string]bool{}
	for _, s := range snaps {
		hosts[s.Hostname] = true
	}
	if !hosts["oldhost"] || !hosts["newhost"] {
		t.Errorf("hosts %v", hosts)
	}
	if err := cur.Forget(ctx, "tags", config.Retention{Daily: 1}, true); err != nil {
		t.Fatal(err)
	}
	snaps, err = cur.Snapshots(ctx, "")
	if err != nil || len(snaps) != 1 || snaps[0].Hostname != "newhost" {
		t.Fatalf("after forget: %+v %v", snaps, err)
	}
}

// realArchive is an ArchiveRepo on a fresh local archive repository under
// root, built from its destination.Target as the archive pipelines get it.
func realArchive(t *testing.T, root string) ArchiveRepo {
	t.Helper()
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	tg, err := destination.Build(config.Destination{
		Repository:        root + "/{subscription}",
		ArchiveRepository: root + "/_archive/{archive}",
	}, destination.RoleArchive, "a0123456789abcdef")
	if err != nil {
		t.Fatal(err)
	}
	pw := filepath.Join(t.TempDir(), "pw")
	os.WriteFile(pw, []byte("archive-test-password\n"), 0o600)
	a, err := NewArchiveRepo(tg, ArchiveSettings{Bin: bin, PasswordFile: pw, Host: "itest", CacheDir: t.TempDir(), TmpDir: t.TempDir()})
	if err != nil {
		t.Fatal(err)
	}
	return a
}

// stageContents puts each body into stage as c/<h2>/<sha> (removing what
// an earlier batch left there) with a manifest, and returns the shas.
func stageContents(t *testing.T, stage string, bodies ...string) []string {
	t.Helper()
	os.RemoveAll(filepath.Join(stage, "c"))
	var shas []string
	for _, b := range bodies {
		sum := sha256.Sum256([]byte(b))
		sha := hex.EncodeToString(sum[:])
		p := filepath.Join(stage, contentPath(sha))
		if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(b), 0o600); err != nil {
			t.Fatal(err)
		}
		shas = append(shas, sha)
	}
	if err := os.WriteFile(filepath.Join(stage, "manifest.jsonl"), []byte(`{"t":"batch","n":`+strconv.Itoa(len(bodies))+"}\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	return shas
}

func archiveRepoDir(root string) string { return filepath.Join(root, "_archive", "a0123456789abcdef") }

// The archive's restic calls against restic 0.19.1 (plan 3.2): a backup
// of the stage records one path; dump names its members relative to it;
// include lines relative to the subfolder restore exactly what they name,
// while a line with the stage's own path restores nothing with exit 0;
// ls tells a present file from an absent one.
func TestRealArchiveStageRoundTrip(t *testing.T) {
	ctx := context.Background()
	root := t.TempDir()
	a := realArchive(t, root)
	rb := readBack(t, a)
	if ok, err := a.Exists(ctx); ok || err != nil {
		t.Fatalf("before init: %v %v", ok, err)
	}
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	id, err := a.ConfigID(ctx)
	if err != nil {
		t.Fatal(err)
	}
	cfg, _ := os.ReadFile(filepath.Join(archiveRepoDir(root), "config"))
	if len(cfg) == 0 {
		t.Fatal("no config file in the archive repository's directory")
	}
	stage := filepath.Join(t.TempDir(), "a0123456789abcdef", "stage")
	tags := []string{"aid:a0123456789abcdef", "rid:r20261107T080000Z-abcdef.1", "kind:content"}

	first := stageContents(t, stage, "Subject: one\n\n1\n", "Subject: two\n\n2\n")
	b1, err := a.BackupDir(ctx, stage, tags)
	if err != nil || b1.Partial || b1.Summary.SnapshotID == "" {
		t.Fatalf("%+v %v", b1, err)
	}
	second := stageContents(t, stage, "Subject: three\n\n3\n", "Subject: four\n\n4\n")
	tags[1] = "rid:r20261107T080000Z-abcdef.2"
	b2, err := a.BackupDir(ctx, stage, tags)
	if err != nil {
		t.Fatal(err)
	}

	l, err := a.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatal(err)
	}
	files, err := a.ListSnapshotFiles(ctx)
	if err != nil || len(files) != 2 || !l.Clean(files) {
		t.Fatalf("files %v listing %+v: %v", files, l, err)
	}
	for _, s := range l.Snapshots {
		if !reflect.DeepEqual(s.Paths, []string{stage}) || s.Hostname != "itest" || s.Tags[0] != ArchiveTag {
			t.Errorf("snapshot %+v", s)
		}
	}
	if again, err := a.ConfigID(ctx); err != nil || again != id {
		t.Errorf("config id %q then %q (%v)", id, again, err)
	}

	// dump: the members are relative to the stage.
	var tarball bytes.Buffer
	if err := rb.DumpTar(ctx, b1.Summary.SnapshotID, stage, &tarball); err != nil {
		t.Fatal(err)
	}
	var names []string
	tr := tar.NewReader(&tarball)
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		if h.Typeflag == tar.TypeReg {
			names = append(names, strings.TrimPrefix(h.Name, "/"))
		}
	}
	sort.Strings(names)
	want := []string{contentPath(first[0]), contentPath(first[1]), "manifest.jsonl"}
	sort.Strings(want)
	if !reflect.DeepEqual(names, want) {
		t.Errorf("dump names %q, want %q", names, want)
	}
	// dump of one file: the manifest of each snapshot, as it was staged.
	for i, b := range []ArchiveBackup{b1, b2} {
		var m bytes.Buffer
		if err := rb.DumpFile(ctx, b.Summary.SnapshotID, stage+"/manifest.jsonl", &m); err != nil {
			t.Fatal(err)
		}
		if m.String() != `{"t":"batch","n":2}`+"\n" {
			t.Errorf("manifest of snapshot %d: %q", i+1, m.String())
		}
	}
	if err := rb.DumpFile(ctx, b1.Summary.SnapshotID, stage+"/absent.jsonl", io.Discard); err == nil {
		t.Error("dump of an absent file succeeded")
	}

	// A line carrying the stage's own path matches nothing: 0 files, exit 0.
	prefixed := filepath.Join(t.TempDir(), "include")
	os.WriteFile(prefixed, []byte(GlobEscape(stage+"/"+contentPath(first[0]))+"\n"), 0o600)
	none := filepath.Join(t.TempDir(), "none")
	if _, err := a.r.run(ctx, "restore", subfolder(b1.Summary.SnapshotID, stage), "--target", none, "--include-file", prefixed); err != nil {
		t.Fatalf("restore with a prefixed line: %v", err)
	}
	n := 0
	filepath.WalkDir(none, func(p string, d fs.DirEntry, err error) error {
		if err == nil && d.Type().IsRegular() {
			n++
		}
		return nil
	})
	if n != 0 {
		t.Errorf("a prefixed include line restored %d files", n)
	}

	// The relative form restores exactly the set asked for, from each of
	// several snapshots; a content of another snapshot is reported missing.
	for _, c := range []struct {
		snap          string
		ask, got, not []string
	}{
		{b1.Summary.SnapshotID, []string{first[1]}, []string{first[1]}, nil},
		{b1.Summary.SnapshotID, first, first, nil},
		{b2.Summary.SnapshotID, []string{second[0], first[0]}, []string{second[0]}, []string{first[0]}},
	} {
		target := filepath.Join(t.TempDir(), "verify")
		res, err := rb.RestoreInclude(ctx, c.snap, stage, target, c.ask)
		if err != nil {
			t.Fatal(err)
		}
		if res.Requested != len(c.ask) || !reflect.DeepEqual(res.Found, c.got) || !reflect.DeepEqual(res.Missing, c.not) || len(res.Extra) != 0 {
			t.Errorf("asked %q: %+v", c.ask, res)
		}
		for _, sha := range res.Found {
			b, _ := os.ReadFile(filepath.Join(target, contentPath(sha)))
			if sum := sha256.Sum256(b); hex.EncodeToString(sum[:]) != sha {
				t.Errorf("restored %s does not hash to its name", sha)
			}
		}
	}

	// ls: a present path gives a node, an absent one none; both exit 0.
	if ok, err := rb.LsPath(ctx, b1.Summary.SnapshotID, stage+"/"+contentPath(first[0])); !ok || err != nil {
		t.Errorf("present: %v %v", ok, err)
	}
	if ok, err := rb.LsPath(ctx, b1.Summary.SnapshotID, stage+"/"+contentPath(second[0])); ok || err != nil {
		t.Errorf("absent: %v %v", ok, err)
	}
	var listed []string
	if err := rb.LsFiles(ctx, b2.Summary.SnapshotID, stage+"/c", func(n Node) error {
		if n.Type == "file" {
			listed = append(listed, n.Path)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if len(listed) != 2 {
		t.Errorf("ls --recursive of c: %q", listed)
	}

	// Sizes, packs, check and repair on a healthy repository.
	if n, err := a.StatsRaw(ctx); err != nil || n == 0 {
		t.Errorf("stats: %d %v", n, err)
	}
	packs, _ := os.ReadDir(filepath.Join(archiveRepoDir(root), "data"))
	var ids []string
	filepath.WalkDir(filepath.Join(archiveRepoDir(root), "data"), func(p string, d fs.DirEntry, err error) error {
		if err == nil && d.Type().IsRegular() {
			ids = append(ids, d.Name())
		}
		return nil
	})
	if len(packs) == 0 || len(ids) == 0 {
		t.Fatal("no packs")
	}
	fp, err := a.FindPacks(ctx, ids)
	found := fp.Blobs
	if err != nil || len(found) == 0 {
		t.Fatalf("find --pack: %+v %v", found, err)
	}
	paths := map[string]bool{}
	for _, f := range found {
		paths[f.Path] = true
		if f.Snapshot != b1.Summary.SnapshotID && f.Snapshot != b2.Summary.SnapshotID {
			t.Errorf("find names snapshot %q", f.Snapshot)
		}
	}
	for _, sha := range append(append([]string{}, first...), second...) {
		if !paths[stage+"/"+contentPath(sha)] {
			t.Errorf("find --pack over every pack does not name %s:\n%v", sha, paths)
		}
	}
	if err := a.CheckSubset(ctx, 1, 1); err != nil {
		t.Fatal(err)
	}
	if err := a.RepairIndex(ctx); err != nil {
		t.Fatal(err)
	}
	// repair packs removes the pack from the repository after saving a
	// copy of it in the directory given, never in the working directory.
	save := t.TempDir()
	cwd, _ := os.Getwd()
	before, _ := os.ReadDir(cwd)
	if err := a.RepairPacks(ctx, ids[:1], save); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(save, "pack-"+ids[0])); err != nil {
		t.Errorf("no copy of the repaired pack in the save directory: %v", err)
	}
	if after, _ := os.ReadDir(cwd); len(after) != len(before) {
		t.Errorf("repair packs wrote into the working directory %s", cwd)
	}
	if err := a.CheckSubset(ctx, 1, 1); err != nil {
		t.Fatalf("check after repair: %v", err)
	}
	if err := a.Unlock(ctx); err != nil {
		t.Fatal(err)
	}
}

// A file restic cannot read gives exit 3, a snapshot and the item.
func TestRealArchiveBackupExit3(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root reads a mode 000 file")
	}
	ctx := context.Background()
	a := realArchive(t, t.TempDir())
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(t.TempDir(), "stage")
	shas := stageContents(t, stage, "readable\n", "unreadable\n")
	bad := filepath.Join(stage, contentPath(shas[1]))
	os.Chmod(bad, 0)
	t.Cleanup(func() { os.Chmod(bad, 0o600) })
	res, err := a.BackupDir(ctx, stage, []string{"aid:a0123456789abcdef"})
	if err != nil {
		t.Fatal(err)
	}
	if !res.Partial || res.Summary.SnapshotID == "" || len(res.Errors) != 1 || res.Errors[0].Item != bad ||
		!strings.Contains(res.Errors[0].Message, "permission denied") {
		t.Fatalf("%+v", res)
	}
	target := filepath.Join(t.TempDir(), "verify")
	got, err := readBack(t, a).RestoreInclude(ctx, res.Summary.SnapshotID, stage, target, shas)
	if err != nil || !reflect.DeepEqual(got.Found, shas[:1]) || !reflect.DeepEqual(got.Missing, shas[1:]) {
		t.Errorf("%+v %v", got, err)
	}
}

// A snapshot file restic cannot load (mode 000, or corrupted) is left out
// of snapshots --json with exit 0 and a load error on stderr, and still
// named by list snapshots, so the listing is not clean (plan 5.6 step 2).
// The listing is read through the same ArchiveRepo that wrote the
// snapshots, whose cache holds a good copy of every snapshot file: the
// listing must read the destination, not that cache.
func TestRealArchiveUnreadableSnapshotFiles(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root reads a mode 000 file")
	}
	ctx := context.Background()
	root := t.TempDir()
	a := realArchive(t, root)
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(t.TempDir(), "stage")
	var snaps []string
	for i := 0; i < 3; i++ {
		stageContents(t, stage, "message "+strconv.Itoa(i)+"\n")
		res, err := a.BackupDir(ctx, stage, nil)
		if err != nil {
			t.Fatal(err)
		}
		snaps = append(snaps, res.Summary.SnapshotID)
	}
	dir := filepath.Join(archiveRepoDir(root), "snapshots")
	locked := filepath.Join(dir, snaps[0])
	os.Chmod(locked, 0)
	t.Cleanup(func() { os.Chmod(locked, 0o600) })
	corrupt := filepath.Join(dir, snaps[1])
	os.Chmod(corrupt, 0o600)
	b, err := os.ReadFile(corrupt)
	if err != nil {
		t.Fatal(err)
	}
	for i := 20; i < 40 && i < len(b); i++ {
		b[i] ^= 0xff
	}
	if err := os.WriteFile(corrupt, b, 0o600); err != nil {
		t.Fatal(err)
	}

	l, err := a.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatalf("snapshots: %v", err)
	}
	if len(l.Snapshots) != 1 || l.Snapshots[0].ID != snaps[2] {
		t.Errorf("snapshots --json loaded %+v, want only %s", l.Snapshots, snaps[2])
	}
	joined := strings.Join(l.LoadErrors, "\n")
	for _, s := range snaps[:2] {
		if !strings.Contains(joined, "Ignoring \""+s+"\"") {
			t.Errorf("no Ignoring line for %s:\n%s", s, joined)
		}
	}
	files, err := a.ListSnapshotFiles(ctx)
	sort.Strings(files)
	want := append([]string{}, snaps...)
	sort.Strings(want)
	if err != nil || !reflect.DeepEqual(files, want) {
		t.Errorf("list snapshots: %v %v, want %v", files, err, want)
	}
	if l.Clean(files) {
		t.Error("a listing that could not load two snapshot files is clean")
	}
}

// restic keeps the tree packs it wrote in its cache and reads them from
// there, so a tree pack damaged at the destination is seen only through a
// fresh cache: a restore through the archive's own cache still brings the
// file back, while every read-back, which runs through a ReadBack's own
// cache, fails.
func TestRealArchiveReadBackSeesDamagedTrees(t *testing.T) {
	ctx := context.Background()
	root := t.TempDir()
	a := realArchive(t, root)
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(t.TempDir(), "stage")
	shas := stageContents(t, stage, "Subject: one\n\n1\n")
	res, err := a.BackupDir(ctx, stage, nil)
	if err != nil {
		t.Fatal(err)
	}
	snap, file := res.Summary.SnapshotID, stage+"/"+contentPath(shas[0])

	// The packs in the cache are the tree packs: damage every byte of each
	// at the destination.
	var damaged int
	filepath.WalkDir(a.r.CacheDir, func(p string, d fs.DirEntry, err error) error {
		if err != nil || !d.Type().IsRegular() || filepath.Base(filepath.Dir(filepath.Dir(p))) != "data" {
			return nil
		}
		dst := filepath.Join(archiveRepoDir(root), "data", filepath.Base(filepath.Dir(p)), d.Name())
		os.Chmod(dst, 0o600)
		b, rerr := os.ReadFile(dst)
		if rerr != nil {
			t.Fatal(rerr)
		}
		for i := range b {
			b[i] ^= 0xff
		}
		if werr := os.WriteFile(dst, b, 0o600); werr != nil {
			t.Fatal(werr)
		}
		damaged++
		return nil
	})
	if damaged == 0 {
		t.Fatal("no tree pack in the cache")
	}

	cached := filepath.Join(t.TempDir(), "cached")
	if _, err := a.r.run(ctx, "restore", subfolder(snap, stage), "--target", cached); err != nil {
		t.Fatalf("through the archive's cache (restic's behaviour this test relies on): %v", err)
	}
	if _, err := os.Stat(filepath.Join(cached, contentPath(shas[0]))); err != nil {
		t.Fatalf("through the archive's cache (restic's behaviour this test relies on): %v", err)
	}
	rb := readBack(t, a)
	if rb.r.CacheDir == a.r.CacheDir {
		t.Fatal("the read-back uses the archive's cache")
	}
	if got, err := rb.RestoreInclude(ctx, snap, stage, filepath.Join(t.TempDir(), "fresh"), shas); err == nil && len(got.Found) != 0 {
		t.Errorf("a read-back restored from a damaged tree: %+v", got)
	}
	if ok, err := rb.LsPath(ctx, snap, file); err == nil {
		t.Errorf("a read-back's ls of a damaged tree: %v, no error", ok)
	}
	if err := rb.DumpTar(ctx, snap, stage, io.Discard); err == nil {
		t.Error("a read-back's dump of a damaged tree: no error")
	}
	if err := rb.DumpFile(ctx, snap, stage+"/manifest.jsonl", io.Discard); err == nil {
		t.Error("a read-back's dump of a file below a damaged tree: no error")
	}
}

// A restore that meets a damaged data pack restores the other files,
// reports the damaged one missing and returns restic's exit 1 beside the
// counts (the archive restore keeps what arrived, plan 5.5 step 4).
func TestRealRestoreIncludeKeepsWhatArrivedPastADamagedPack(t *testing.T) {
	ctx := context.Background()
	root := t.TempDir()
	a := realArchive(t, root)
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	packs := func() map[string]bool {
		out := map[string]bool{}
		filepath.WalkDir(filepath.Join(archiveRepoDir(root), "data"), func(p string, d fs.DirEntry, err error) error {
			if err == nil && d.Type().IsRegular() {
				out[p] = true
			}
			return nil
		})
		return out
	}
	stage := filepath.Join(t.TempDir(), "stage")
	first := stageContents(t, stage, "Subject: kept\n\nkept\n")
	if _, err := a.BackupDir(ctx, stage, nil); err != nil {
		t.Fatal(err)
	}
	before := packs()
	shas := stageContents(t, stage, "Subject: kept\n\nkept\n", "Subject: damaged\n\ndamaged\n")
	res, err := a.BackupDir(ctx, stage, nil)
	if err != nil {
		t.Fatal(err)
	}
	cached := map[string]bool{}
	filepath.WalkDir(a.r.CacheDir, func(p string, d fs.DirEntry, err error) error {
		if err == nil && d.Type().IsRegular() {
			cached[d.Name()] = true
		}
		return nil
	})
	damaged := 0
	for p := range packs() {
		if before[p] || cached[filepath.Base(p)] {
			continue
		}
		os.Chmod(p, 0o600)
		b, err := os.ReadFile(p)
		if err != nil {
			t.Fatal(err)
		}
		for i := range b {
			b[i] ^= 0xff
		}
		if err := os.WriteFile(p, b, 0o600); err != nil {
			t.Fatal(err)
		}
		damaged++
	}
	if damaged == 0 {
		t.Fatal("the second backup wrote no data pack")
	}
	got, err := readBack(t, a).RestoreInclude(ctx, res.Summary.SnapshotID, stage, filepath.Join(t.TempDir(), "v"), shas)
	if ExitCode(err) != 1 {
		t.Fatalf("restic restore past a damaged pack: %v (the counts are kept only for exit 1)", err)
	}
	if !reflect.DeepEqual(got.Found, first) || !reflect.DeepEqual(got.Missing, shas[1:]) {
		t.Errorf("%+v", got)
	}
}

// restic check is exclusive: while it runs, the archive's backup and dump
// exit 11 once their (here shortened) --retry-lock has passed.
func TestRealArchiveCheckIsExclusive(t *testing.T) {
	ctx := context.Background()
	root := t.TempDir()
	a := realArchive(t, root)
	if err := a.Init(ctx); err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(t.TempDir(), "stage")
	big := make([]byte, 4<<20)
	rand.New(rand.NewSource(2)).Read(big)
	stageContents(t, stage, string(big))
	res, err := a.BackupDir(ctx, stage, nil)
	if err != nil {
		t.Fatal(err)
	}

	// The check, throttled (4 MiB at 64 KiB/s) so it holds its lock for
	// about a minute.
	cmd := a.r.command(ctx, "check", "--read-data")
	cmd.Args = append(cmd.Args[:1], append([]string{"--limit-download", "64"}, cmd.Args[1:]...)...)
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() { done <- cmd.Wait() }()
	locked := false
	for i := 0; i < 500 && !locked; i++ {
		entries, _ := os.ReadDir(filepath.Join(archiveRepoDir(root), "locks"))
		locked = len(entries) > 0
		time.Sleep(20 * time.Millisecond)
	}
	if !locked {
		t.Fatal("the check never took its lock")
	}
	time.Sleep(500 * time.Millisecond)

	quick := a
	quick.r.retryLocks = map[string]string{}
	for k, v := range archiveRetriesLock {
		quick.r.retryLocks[k] = v
	}
	quick.r.retryLocks["backup"] = "0s"
	quick.r.retryLocks["dump"] = "0s"
	if _, err := quick.BackupDir(ctx, stage, nil); ExitCode(err) != ExitLocked {
		t.Errorf("backup during the check: %v", err)
	}
	if err := readBack(t, quick).DumpTar(ctx, res.Summary.SnapshotID, stage, io.Discard); ExitCode(err) != ExitLocked {
		t.Errorf("dump during the check: %v", err)
	}
	select {
	case err := <-done:
		t.Fatalf("the check ended before the backup and dump were tried (%v): slow it down further", err)
	default:
	}
	cmd.Process.Kill()
	<-done
	// The killed check's lock is stale (its process is gone), so unlock
	// removes it and the repository is usable again.
	if err := a.Unlock(ctx); err != nil {
		t.Fatal(err)
	}
	if _, err := a.BackupDir(ctx, stage, nil); err != nil {
		t.Fatal(err)
	}
}
