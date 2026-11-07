package restic

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

// archiveFake stands in for restic for ArchiveRepo. It logs its argv to
// $FAKE_LOG, one line per call, and for the command named first after
// the global flags (each of which takes a value) prints $FAKE_DIR/<cmd>.out
// to stdout and $FAKE_DIR/<cmd>.err to stderr and exits with the number
// in $FAKE_DIR/<cmd>.exit (0 when absent); it writes its working
// directory to $FAKE_DIR/<cmd>.pwd. A restore also creates, below
// its --target, every path listed in $FAKE_DIR/restore.files.
const archiveFake = `#!/bin/sh
echo "$*" >> "$FAKE_LOG"
env | grep -E '^(RESTIC_|TMPDIR=|FAKE_EXTRA=)' | sort >> "$FAKE_LOG.env"
while [ "${1#-}" != "$1" ]; do shift 2; done
c="$1"
pwd > "$FAKE_DIR/$c.pwd"
if [ "$c" = restore ]; then
  while [ $# -gt 0 ]; do
    case "$1" in
      --target) t="$2"; shift ;;
      --include-file) cp "$2" "$FAKE_DIR/include.seen"; shift ;;
    esac
    shift
  done
  if [ -f "$FAKE_DIR/restore.files" ]; then
    while read -r f; do mkdir -p "$(dirname "$t/$f")"; printf 'x' > "$t/$f"; done < "$FAKE_DIR/restore.files"
  fi
fi
[ -f "$FAKE_DIR/$c.out" ] && cat "$FAKE_DIR/$c.out"
[ -f "$FAKE_DIR/$c.err" ] && cat "$FAKE_DIR/$c.err" >&2
exit "$(cat "$FAKE_DIR/$c.exit" 2>/dev/null || echo 0)"
`

const testAID = "a0123456789abcdef"

// The snapshot ids of the tests (restic's full 64-hex form).
const (
	snapA = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	snapB = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"
	shaA  = "ab00000000000000000000000000000000000000000000000000000000000001"
	shaB  = "cd00000000000000000000000000000000000000000000000000000000000002"
	shaC  = "ef00000000000000000000000000000000000000000000000000000000000003"
)

type fakeRepo struct {
	dir string
	t   *testing.T
}

func (f fakeRepo) set(cmd, out, errOut string, exit int) {
	f.t.Helper()
	os.WriteFile(filepath.Join(f.dir, cmd+".out"), []byte(out), 0o600)
	os.WriteFile(filepath.Join(f.dir, cmd+".err"), []byte(errOut), 0o600)
	os.WriteFile(filepath.Join(f.dir, cmd+".exit"), []byte(strconv.Itoa(exit)), 0o600)
}

func (f fakeRepo) log() string {
	b, _ := os.ReadFile(filepath.Join(f.dir, "log"))
	return string(b)
}

func (f fakeRepo) lines() []string {
	return strings.Split(strings.TrimSpace(f.log()), "\n")
}

// localTarget is the archive target of a local destination.
func localTarget(t *testing.T) destination.Target {
	t.Helper()
	tg, err := destination.Build(config.Destination{
		Repository:        "/srv/relical/{subscription}",
		ArchiveRepository: "/srv/relical/_archive/{archive}",
	}, destination.RoleArchive, testAID)
	if err != nil {
		t.Fatal(err)
	}
	return tg
}

func fakeArchive(t *testing.T) (ArchiveRepo, fakeRepo) {
	t.Helper()
	dir := t.TempDir()
	bin := filepath.Join(dir, "restic")
	if err := os.WriteFile(bin, []byte(archiveFake), 0o755); err != nil {
		t.Fatal(err)
	}
	a, err := NewArchiveRepo(localTarget(t), ArchiveSettings{
		Bin: bin, PasswordFile: "/keys/archive/" + testAID + ".key", Host: "host.example.test",
		CacheDir: "/cache", TmpDir: t.TempDir(), Env: map[string]string{"FAKE_LOG": filepath.Join(dir, "log"), "FAKE_DIR": dir},
	})
	if err != nil {
		t.Fatal(err)
	}
	return a, fakeRepo{dir: dir, t: t}
}

// readBack opens a's read-back and closes it when the test ends.
func readBack(t *testing.T, a ArchiveRepo) *ReadBack {
	t.Helper()
	b, err := a.ReadBack()
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := b.Close(); err != nil {
			t.Error(err)
		}
	})
	return b
}

// ArchiveRepo has no Forget or Prune, nor any method beyond the ones the
// archive needs: a new method fails this test and is reviewed here. The
// reads of a snapshot's trees and contents (dump, restore, ls) are not
// among them: they exist only on ReadBack, whose restic cache is its own,
// so no read-back can prove what an older cache holds instead of what
// the destination holds.
func TestArchiveRepoHasNoForgetOrPrune(t *testing.T) {
	for _, c := range []struct {
		types []reflect.Type
		want  []string
	}{
		{[]reflect.Type{reflect.TypeOf(ArchiveRepo{}), reflect.TypeOf(&ArchiveRepo{})}, []string{"BackupDir", "CheckSubset",
			"ConfigID", "Exists", "FindPacks", "Init", "ListPacks", "ListSnapshotFiles", "ReadBack", "RemoveCache", "RepairIndex", "RepairPacks",
			"SnapshotsJSON", "StatsRaw", "Unlock"}},
		{[]reflect.Type{reflect.TypeOf(&ReadBack{})}, []string{"Close", "DumpFile", "DumpTar", "LsFiles", "LsPath", "RestoreInclude"}},
	} {
		for _, typ := range c.types {
			var got []string
			for i := 0; i < typ.NumMethod(); i++ {
				name := typ.Method(i).Name
				l := strings.ToLower(name)
				if strings.Contains(l, "forget") || strings.Contains(l, "prune") {
					t.Errorf("%s has a method %s", typ, name)
				}
				got = append(got, name)
			}
			sort.Strings(got)
			if !reflect.DeepEqual(got, c.want) {
				t.Errorf("%s methods = %v, want exactly %v", typ, got, c.want)
			}
		}
	}
	if n := reflect.TypeOf(ReadBack{}).NumMethod(); n != 0 {
		t.Errorf("ReadBack has %d value methods: a copy must not outlive Close", n)
	}
	// Their fields are unexported: nothing outside this package can reach
	// a generic Runner through them.
	for _, typ := range []reflect.Type{reflect.TypeOf(ArchiveRepo{}), reflect.TypeOf(ReadBack{})} {
		for i := 0; i < typ.NumField(); i++ {
			if f := typ.Field(i); f.IsExported() || f.Anonymous {
				t.Errorf("%s field %s is exported or embedded", typ, f.Name)
			}
		}
	}
}

func TestNewArchiveRepoTakesOnlyAnArchiveTarget(t *testing.T) {
	s := ArchiveSettings{Bin: "/bin/restic", PasswordFile: "/k", Host: "h", CacheDir: "/c", TmpDir: "/state/tmp"}
	backup, err := destination.Build(config.Destination{Repository: "/srv/relical/{subscription}",
		ArchiveRepository: "/srv/relical/_archive/{archive}"}, destination.RoleBackup, "example.test")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := NewArchiveRepo(backup, s); err == nil {
		t.Error("a backup target was accepted")
	}
	if _, err := NewArchiveRepo(destination.Target{}, s); err == nil {
		t.Error("the zero Target was accepted")
	}
	g := localTarget(t)
	g.Guarded = true
	if _, err := NewArchiveRepo(g, s); err == nil {
		t.Error("a guarded target was accepted without the egress guard")
	}
	bad := localTarget(t)
	bad.Repository = "/srv/relical/_archive/not-an-id"
	if _, err := NewArchiveRepo(bad, s); err == nil {
		t.Error("a repository without an archive id was accepted")
	}
	for _, miss := range []func(*ArchiveSettings){
		func(s *ArchiveSettings) { s.Bin = "" },
		func(s *ArchiveSettings) { s.PasswordFile = "" },
		func(s *ArchiveSettings) { s.Host = "" },
		func(s *ArchiveSettings) { s.CacheDir = "" },
		func(s *ArchiveSettings) { s.TmpDir = "" },
		func(s *ArchiveSettings) { s.TmpDir = "state/tmp" },
		func(s *ArchiveSettings) { s.TmpDir = "/state/../tmp" },
	} {
		c := s
		miss(&c)
		if _, err := NewArchiveRepo(localTarget(t), c); err == nil {
			t.Errorf("settings %+v accepted", c)
		}
	}
	if _, err := NewArchiveRepo(localTarget(t), s); err != nil {
		t.Errorf("an archive target: %v", err)
	}
	// No environment variable may replace what NewArchiveRepo checked or
	// set (the repository, the key, the cache, the temporary directory,
	// the binary's search path) or turn the host into a snapshot filter.
	for _, k := range []string{"RESTIC_REPOSITORY", "RESTIC_REPOSITORY_FILE", "RESTIC_PASSWORD", "RESTIC_PASSWORD_FILE",
		"RESTIC_PASSWORD_COMMAND", "RESTIC_CACHE_DIR", "RESTIC_HOST", "TMPDIR", "PATH"} {
		tg := localTarget(t)
		tg.Env = map[string]string{k: "/srv/relical/example.test"}
		if _, err := NewArchiveRepo(tg, s); err == nil {
			t.Errorf("target env %s accepted", k)
		}
		c := s
		c.Env = map[string]string{k: "/srv/relical/example.test"}
		if _, err := NewArchiveRepo(localTarget(t), c); err == nil {
			t.Errorf("settings env %s accepted", k)
		}
	}
}

// The variables a Runner sets itself win over its Env, so an Env entry
// can never point it at another repository, key or cache.
func TestRunnerEnvCannotReplaceTheFixedVariables(t *testing.T) {
	dir := t.TempDir()
	bin := filepath.Join(dir, "restic")
	os.WriteFile(bin, []byte(archiveFake), 0o755)
	r := Runner{Bin: bin, Repository: "/srv/relical/_archive/" + testAID, PasswordFile: "/keys/a.key", CacheDir: "/cache", TmpDir: "/state/tmp",
		Env: map[string]string{"FAKE_LOG": filepath.Join(dir, "log"), "FAKE_DIR": dir, "RESTIC_REPOSITORY": "/srv/relical/example.test",
			"RESTIC_PASSWORD_FILE": "/keys/other.key", "RESTIC_CACHE_DIR": "/other", "TMPDIR": "/other/tmp"}}
	if err := r.Unlock(context.Background()); err != nil {
		t.Fatal(err)
	}
	env, _ := os.ReadFile(filepath.Join(dir, "log.env"))
	want := "RESTIC_CACHE_DIR=/cache\nRESTIC_PASSWORD_FILE=/keys/a.key\nRESTIC_REPOSITORY=/srv/relical/_archive/" + testAID + "\nTMPDIR=/state/tmp\n"
	if string(env) != want {
		t.Errorf("env\n%s\nwant\n%s", env, want)
	}
}

// The target's repository, sftp arguments, options and environment, and
// the settings, reach restic; nothing of the caller's environment does.
func TestArchiveRepoRunsTheTarget(t *testing.T) {
	t.Setenv("RESTIC_PASSWORD", "must-not-leak")
	dir := t.TempDir()
	bin := filepath.Join(dir, "restic")
	os.WriteFile(bin, []byte(archiveFake), 0o755)
	tg, err := destination.Build(config.Destination{
		Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
		ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
		SftpArgs:          "-p 23 -i /etc/relical/ssh/id_ed25519",
		Env:               map[string]string{"FAKE_EXTRA": "from-target"},
	}, destination.RoleArchive, testAID)
	if err != nil {
		t.Fatal(err)
	}
	tg.Options = []string{"s3.region=x"}
	a, err := NewArchiveRepo(tg, ArchiveSettings{Bin: bin, PasswordFile: "/keys/a.key", Host: "h", CacheDir: "/cache",
		TmpDir: "/state/tmp", LimitUploadKiB: 5120, Env: map[string]string{"FAKE_LOG": filepath.Join(dir, "log"), "FAKE_DIR": dir}})
	if err != nil {
		t.Fatal(err)
	}
	if err := a.Unlock(context.Background()); err != nil {
		t.Fatal(err)
	}
	f := fakeRepo{dir: dir, t: t}
	want := `-o "sftp.args=-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes" -o "s3.region=x" --limit-upload 5120 unlock`
	if got := strings.TrimSpace(f.log()); got != want {
		t.Errorf("argv\n got %s\nwant %s", got, want)
	}
	env, _ := os.ReadFile(filepath.Join(dir, "log.env"))
	for _, w := range []string{"RESTIC_REPOSITORY=sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/" + testAID,
		"RESTIC_PASSWORD_FILE=/keys/a.key", "RESTIC_CACHE_DIR=/cache", "TMPDIR=/state/tmp", "FAKE_EXTRA=from-target"} {
		if !strings.Contains(string(env), w+"\n") {
			t.Errorf("env lacks %s:\n%s", w, env)
		}
	}
	if strings.Contains(string(env), "RESTIC_PASSWORD=") || strings.Contains(string(env), "RESTIC_HOST") {
		t.Errorf("env:\n%s", env)
	}
}

// The argv of every call, with the retry-lock values of plan section 5:
// 30 minutes for backup, restore, check and repair; 2 minutes for the
// reads; none for init and unlock, which take no lock.
func TestArchiveRepoArgvGoldens(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	stage := "/var/qmail/mailnames/.relical-archive/" + testAID + "/stage"
	f.set("backup", `{"message_type":"summary","files_new":1,"data_added_packed":10,"snapshot_id":"`+snapA+`"}`+"\n", "", 0)
	f.set("cat", `{"version":2,"id":"8d253f8197057a02314cf002c305d7240bf9cce2e8bc815bf907dd632d03c0c5","chunker_polynomial":"3dd0217c18524f"}`, "", 0)
	f.set("snapshots", "[]", "", 0)
	f.set("ls", `{"id":"`+snapA+`","message_type":"snapshot"}`+"\n", "", 0)
	f.set("stats", `{"total_size":4096}`, "", 0)
	f.set("find", "[]", "", 0)
	steps := []struct {
		run  func() error
		want string
	}{
		{func() error { _, err := a.Exists(ctx); return err }, "--retry-lock 2m cat config"},
		{func() error { return a.Init(ctx) }, "init --repository-version 2"},
		{func() error { _, err := a.ConfigID(ctx); return err }, "--retry-lock 2m cat config"},
		{func() error { return a.Unlock(ctx) }, "unlock"},
		{func() error {
			_, err := a.BackupDir(ctx, stage, []string{"aid:" + testAID, "rid:r20261107T080000Z-abcdef.1", "kind:content"})
			return err
		}, "--retry-lock 30m backup --json --host host.example.test --one-file-system --tag archive --tag aid:" + testAID +
			" --tag rid:r20261107T080000Z-abcdef.1 --tag kind:content " + stage},
		{func() error { return rb.DumpTar(ctx, snapA, stage, io.Discard) },
			"--retry-lock 2m dump --archive tar " + snapA + ":" + strings.TrimPrefix(stage, "/") + " /"},
		{func() error { return rb.DumpFile(ctx, snapA, stage+"/manifest.jsonl", io.Discard) },
			"--retry-lock 2m dump " + snapA + " " + stage + "/manifest.jsonl"},
		{func() error {
			_, err := rb.RestoreInclude(ctx, snapA, stage, filepath.Join(t.TempDir(), "verify"), []string{shaA})
			return err
		}, "--retry-lock 30m restore " + snapA + ":" + strings.TrimPrefix(stage, "/") + " --target "},
		{func() error { _, err := a.ListSnapshotFiles(ctx); return err }, "--retry-lock 2m list snapshots"},
		{func() error { _, err := a.SnapshotsJSON(ctx); return err }, "--retry-lock 2m snapshots --no-cache --json"},
		{func() error { return rb.LsFiles(ctx, snapA, stage+"/c", func(Node) error { return nil }) },
			"--retry-lock 2m ls --json --recursive " + snapA + " " + stage + "/c"},
		{func() error { _, err := rb.LsPath(ctx, snapA, stage+"/c/ab/"+shaA); return err },
			"--retry-lock 2m ls --json " + snapA + " " + stage + "/c/ab/" + shaA},
		{func() error { _, err := a.FindPacks(ctx, []string{snapA, snapB}); return err },
			"--retry-lock 2m find --json --pack " + snapA + " " + snapB},
		{func() error { return a.RepairIndex(ctx) }, "--retry-lock 30m repair index"},
		{func() error { return a.RepairPacks(ctx, []string{snapA}, t.TempDir()) }, "--retry-lock 30m repair packs " + snapA},
		{func() error { return a.CheckSubset(ctx, 3, 12) }, "--retry-lock 30m check --read-data-subset 3/12"},
		{func() error { _, err := a.StatsRaw(ctx); return err }, "--retry-lock 2m stats --mode raw-data --json"},
	}
	for i, s := range steps {
		if err := s.run(); err != nil {
			t.Errorf("step %d (%s): %v", i, s.want, err)
		}
		lines := f.lines()
		if len(lines) != i+1 {
			t.Fatalf("step %d made %d calls in all, want %d:\n%s", i, len(lines), i+1, f.log())
		}
		if got := lines[i]; !strings.HasPrefix(got, s.want) {
			t.Errorf("step %d argv\n got %s\nwant %s", i, got, s.want)
		}
	}
}

// Every command ArchiveRepo runs that takes a repository lock waits for
// one: a call without --retry-lock fails this test.
func TestEveryArchiveLockWaits(t *testing.T) {
	for cmd, want := range map[string]string{"backup": "30m", "restore": "30m", "check": "30m", "repair": "30m",
		"snapshots": "2m", "dump": "2m", "cat": "2m", "find": "2m", "stats": "2m", "ls": "2m", "list": "2m"} {
		if got := archiveRetriesLock[cmd]; got != want {
			t.Errorf("%s: --retry-lock %q, want %q", cmd, got, want)
		}
	}
	for _, cmd := range []string{"init", "unlock"} {
		if got, ok := archiveRetriesLock[cmd]; ok {
			t.Errorf("%s takes no lock but gets --retry-lock %q", cmd, got)
		}
	}
	if len(archiveRetriesLock) != 11 {
		t.Errorf("archiveRetriesLock has %d entries: %v", len(archiveRetriesLock), archiveRetriesLock)
	}
}

func TestArchiveBackupAddsTheArchiveTagOnce(t *testing.T) {
	a, f := fakeArchive(t)
	f.set("backup", `{"message_type":"summary","snapshot_id":"`+snapA+`"}`, "", 0)
	if _, err := a.BackupDir(context.Background(), "/stage", []string{"archive", "aid:" + testAID}); err != nil {
		t.Fatal(err)
	}
	if got := f.log(); strings.Count(got, "--tag archive") != 1 || !strings.Contains(got, "--tag archive --tag aid:") {
		t.Errorf("%s", got)
	}
}

func TestArchiveBackupRefusesBadInput(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	for _, c := range []struct {
		dir  string
		tags []string
	}{
		{"stage", nil},
		{"/a/../stage", nil},
		{"", nil},
		{"/stage", []string{"a,b"}},
		{"/stage", []string{""}},
		{"/stage", []string{"a b"}},
		{"/stage", []string{"-x"}},
	} {
		if _, err := a.BackupDir(ctx, c.dir, c.tags); err == nil {
			t.Errorf("BackupDir(%q, %q) accepted", c.dir, c.tags)
		}
	}
	if f.log() != "" {
		t.Errorf("restic ran:\n%s", f.log())
	}
}

// Exit 3 with a summary is data: the snapshot exists, and the items
// restic could not read come back with it.
func TestArchiveBackupExit3IsData(t *testing.T) {
	a, f := fakeArchive(t)
	f.set("backup", `{"message_type":"status","percent_done":1}`+"\n"+
		`{"message_type":"summary","files_new":2,"snapshot_id":"`+snapA+`"}`+"\n",
		`{"message_type":"error","error":{"message":"open /stage/c/cd/x: permission denied"},"during":"archival","item":"/stage/c/cd/x"}`+"\n"+
			`{"message_type":"exit_error","code":3,"message":"Warning: at least one source file could not be read"}`+"\n", 3)
	res, err := a.BackupDir(context.Background(), "/stage", nil)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Partial || res.Summary.SnapshotID != snapA || res.Summary.FilesNew != 2 {
		t.Errorf("%+v", res)
	}
	if len(res.Errors) != 1 || res.Errors[0].Item != "/stage/c/cd/x" || !strings.Contains(res.Errors[0].Message, "permission denied") {
		t.Errorf("errors = %+v", res.Errors)
	}
}

func TestArchiveBackupFailures(t *testing.T) {
	ctx := context.Background()
	sum := `{"message_type":"summary","snapshot_id":"` + snapA + `"}`
	for name, c := range map[string]struct {
		out  string
		exit int
		want string
	}{
		"exit 3 without a summary": {"", 3, "exit 3"},
		"exit 1 with a summary":    {sum, 1, "exit 1"},
		"exit 0 without a summary": {`{"message_type":"status"}`, 0, "no summary"},
		"a dry run":                {`{"message_type":"summary","snapshot_id":"` + snapA + `","dry_run":true}`, 0, "dry run"},
		"a dry run with exit 3":    {`{"message_type":"summary","snapshot_id":"` + snapA + `","dry_run":true}`, 3, "dry run"},
		"a summary without an id":  {`{"message_type":"summary","files_new":1}`, 0, "no summary"},
	} {
		a, f := fakeArchive(t)
		f.set("backup", c.out, "Fatal: something\n", c.exit)
		res, err := a.BackupDir(ctx, "/stage", nil)
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: err = %v, want %q", name, err, c.want)
		}
		if res.Summary.SnapshotID != "" || res.Partial {
			t.Errorf("%s: result %+v returned with the error", name, res)
		}
	}
}

func TestDumpTarStreamsAndRefusesBadInput(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	f.set("dump", "tar bytes", "", 0)
	var b bytes.Buffer
	if err := rb.DumpTar(ctx, snapA, "/stage", &b); err != nil || b.String() != "tar bytes" {
		t.Fatalf("%q %v", b.String(), err)
	}
	for _, c := range [][2]string{{"0123", "/stage"}, {"-x", "/stage"}, {snapA, "stage"}, {snapA, "/"}, {snapA, "/a/../b"}} {
		if err := rb.DumpTar(ctx, c[0], c[1], io.Discard); err == nil {
			t.Errorf("DumpTar(%q, %q) accepted", c[0], c[1])
		}
	}
	f.set("dump", "", "Fatal: no such snapshot\n", 1)
	if err := rb.DumpTar(ctx, snapA, "/stage", io.Discard); ExitCode(err) != 1 {
		t.Errorf("failure: %v", err)
	}
	if n := len(f.lines()); n != 2 {
		t.Errorf("%d calls:\n%s", n, f.log())
	}
}

func TestDumpFileStreamsAndRefusesBadInput(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	f.set("dump", `{"t":"batch"}`+"\n", "", 0)
	var b bytes.Buffer
	if err := rb.DumpFile(ctx, snapA, "/stage/manifest.jsonl", &b); err != nil || b.String() != `{"t":"batch"}`+"\n" {
		t.Fatalf("%q %v", b.String(), err)
	}
	for _, c := range [][2]string{{"0123", "/stage/manifest.jsonl"}, {"-x", "/stage/m"}, {snapA, "stage/manifest.jsonl"},
		{snapA, "/"}, {snapA, "/a/../b"}, {snapA, ""}, {snapA, "-/x"}} {
		if err := rb.DumpFile(ctx, c[0], c[1], io.Discard); err == nil {
			t.Errorf("DumpFile(%q, %q) accepted", c[0], c[1])
		}
	}
	f.set("dump", "", "Fatal: cannot dump file: path \"/stage/manifest.jsonl\" not found in snapshot\n", 1)
	if err := rb.DumpFile(ctx, snapA, "/stage/manifest.jsonl", io.Discard); ExitCode(err) != 1 || !strings.Contains(err.Error(), "not found") {
		t.Errorf("failure: %v", err)
	}
	if n := len(f.lines()); n != 2 {
		t.Errorf("%d calls:\n%s", n, f.log())
	}
}

// readBackCache runs one call through b and returns the cache restic was
// given.
func readBackCache(t *testing.T, b *ReadBack, dir string) string {
	t.Helper()
	os.Remove(filepath.Join(dir, "log.env"))
	os.WriteFile(filepath.Join(dir, "ls.out"), []byte(`{"id":"`+snapA+`","message_type":"snapshot"}`+"\n"), 0o600)
	if _, err := b.LsPath(context.Background(), snapA, "/stage/x"); err != nil {
		t.Fatal(err)
	}
	env, _ := os.ReadFile(filepath.Join(dir, "log.env"))
	for _, l := range strings.Split(string(env), "\n") {
		if strings.HasPrefix(l, "RESTIC_CACHE_DIR=") {
			return strings.TrimPrefix(l, "RESTIC_CACHE_DIR=")
		}
	}
	t.Fatalf("no RESTIC_CACHE_DIR in\n%s", env)
	return ""
}

// A read-back runs restic with a new, empty cache of its own below the
// temporary directory, never the archive's cache; Close removes it, and a
// read-back after Close is refused.
func TestReadBackHasItsOwnCache(t *testing.T) {
	a, f := fakeArchive(t)
	tmp := a.r.TmpDir
	b, err := a.ReadBack()
	if err != nil {
		t.Fatal(err)
	}
	cache := readBackCache(t, b, f.dir)
	if filepath.Dir(cache) != tmp || !strings.HasPrefix(filepath.Base(cache), "fresh-cache-"+testAID+"-") {
		t.Fatalf("cache %s, want fresh-cache-%s-* below %s", cache, testAID, tmp)
	}
	if entries, err := os.ReadDir(cache); err != nil || len(entries) != 1 || entries[0].Name() != readBackLockName {
		t.Errorf("fresh cache %s holds %v (%v), want only its lock", cache, entries, err)
	}
	if err := a.Unlock(context.Background()); err != nil {
		t.Fatal(err)
	}
	env, _ := os.ReadFile(filepath.Join(f.dir, "log.env"))
	if !strings.Contains(string(env), "RESTIC_CACHE_DIR=/cache\n") {
		t.Errorf("the archive's own calls left its cache:\n%s", env)
	}
	os.WriteFile(filepath.Join(cache, "x"), nil, 0o600)
	if err := b.Close(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(cache); !os.IsNotExist(err) {
		t.Errorf("fresh cache left behind: %v", err)
	}
	if err := b.Close(); err != nil {
		t.Errorf("a second Close: %v", err)
	}
	ran := f.log()
	if _, err := b.LsPath(context.Background(), snapA, "/stage/x"); err == nil {
		t.Error("a read-back after Close ran")
	}
	if _, err := b.RestoreInclude(context.Background(), snapA, "/stage", filepath.Join(t.TempDir(), "v"), []string{shaA}); err == nil {
		t.Error("a restore after Close ran")
	}
	if f.log() != ran {
		t.Errorf("restic ran after Close:\n%s", f.log())
	}
	if entries, _ := os.ReadDir(tmp); len(entries) != 1 || entries[0].Name() != "fresh-cache-"+testAID+".lock" {
		t.Errorf("left in the temporary directory: %v", entries)
	}
}

// A fresh cache that a killed job left behind is removed by the archive's
// next read-back; one in use by a read-back that is still open (another
// job of the same archive, such as a restore beside a removal) is kept,
// and so is the cache of another archive.
func TestReadBackSweepsOnlyStaleCaches(t *testing.T) {
	a, f := fakeArchive(t)
	tmp := a.r.TmpDir
	// Left by a job killed after it locked its cache.
	stale := filepath.Join(tmp, "fresh-cache-"+testAID+"-123")
	os.MkdirAll(filepath.Join(stale, "0123", "data"), 0o700)
	os.WriteFile(filepath.Join(stale, readBackLockName), nil, 0o600)
	os.WriteFile(filepath.Join(stale, "0123", "data", "pack"), []byte("tree"), 0o600)
	// Left by a job killed before it created its lock.
	nolock := filepath.Join(tmp, "fresh-cache-"+testAID+"-456")
	os.MkdirAll(nolock, 0o700)
	// Another archive's cache, and something else entirely.
	other := filepath.Join(tmp, "fresh-cache-a00000000000000ff-789")
	os.MkdirAll(other, 0o700)
	unrelated := filepath.Join(tmp, "restore-x")
	os.MkdirAll(unrelated, 0o700)

	live := readBack(t, a)
	liveCache := readBackCache(t, live, f.dir)
	for _, p := range []string{stale, nolock} {
		if _, err := os.Stat(p); !os.IsNotExist(err) {
			t.Errorf("stale cache %s kept: %v", p, err)
		}
	}
	second := readBack(t, a)
	secondCache := readBackCache(t, second, f.dir)
	if secondCache == liveCache {
		t.Fatalf("two open read-backs share the cache %s", liveCache)
	}
	for _, p := range []string{liveCache, secondCache, other, unrelated} {
		if _, err := os.Stat(p); err != nil {
			t.Errorf("%s removed: %v", p, err)
		}
	}
	// Both still work after the other's sweep.
	readBackCache(t, live, f.dir)
	if err := second.Close(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(liveCache); err != nil {
		t.Errorf("closing one read-back removed the other's cache: %v", err)
	}
}

// A read-back whose temporary directory is missing fails, and leaves
// nothing anywhere.
func TestReadBackNeedsItsTemporaryDirectory(t *testing.T) {
	a, _ := fakeArchive(t)
	a.r.TmpDir = filepath.Join(t.TempDir(), "absent")
	if b, err := a.ReadBack(); err == nil {
		b.Close()
		t.Fatal("a read-back without its temporary directory opened")
	}
	if _, err := os.Stat(a.r.TmpDir); !os.IsNotExist(err) {
		t.Errorf("the temporary directory was created: %v", err)
	}
}

// RestoreInclude writes /c/<h2>/<sha> lines (relative to the subfolder)
// and counts what arrived against what it asked for.
func TestRestoreIncludeCountsAgainstTheRequest(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	os.WriteFile(filepath.Join(f.dir, "restore.files"), []byte("c/ab/"+shaA+"\nc/cd/"+shaB+"\nc/zz/stray\n"), 0o600)
	target := filepath.Join(t.TempDir(), "verify")
	res, err := rb.RestoreInclude(context.Background(), snapA, "/stage", target, []string{shaA, shaB, shaC, shaA})
	if err != nil {
		t.Fatal(err)
	}
	inc, _ := os.ReadFile(filepath.Join(f.dir, "include.seen"))
	if got, want := string(inc), "/c/ab/"+shaA+"\n/c/cd/"+shaB+"\n/c/ef/"+shaC+"\n"; got != want {
		t.Errorf("include file\n%s\nwant\n%s", got, want)
	}
	if res.Requested != 3 || !reflect.DeepEqual(res.Found, []string{shaA, shaB}) || !reflect.DeepEqual(res.Missing, []string{shaC}) ||
		!reflect.DeepEqual(res.Extra, []string{"c/zz/stray"}) {
		t.Errorf("%+v", res)
	}
	// The include file is gone afterwards, and nothing is left beside the target.
	entries, _ := os.ReadDir(filepath.Dir(target))
	if len(entries) != 1 || entries[0].Name() != "verify" {
		t.Errorf("left beside the target: %v", entries)
	}

	// A file named after a requested content that arrives at another path
	// is not that content: it is Missing, and the file is Extra.
	a, f = fakeArchive(t)
	rb = readBack(t, a)
	os.WriteFile(filepath.Join(f.dir, "restore.files"), []byte("c/zz/"+shaA+"\n"+shaB+"\n"), 0o600)
	res, err = rb.RestoreInclude(context.Background(), snapA, "/stage", filepath.Join(t.TempDir(), "verify"), []string{shaA, shaB})
	if err != nil {
		t.Fatal(err)
	}
	if res.Requested != 2 || len(res.Found) != 0 || !reflect.DeepEqual(res.Missing, []string{shaA, shaB}) ||
		!reflect.DeepEqual(res.Extra, []string{"c/zz/" + shaA, shaB}) {
		t.Errorf("misplaced: %+v", res)
	}
}

func TestRestoreIncludeRefusesBadInput(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	full := t.TempDir()
	os.WriteFile(filepath.Join(full, "x"), nil, 0o600)
	fresh := filepath.Join(t.TempDir(), "verify")
	for name, c := range map[string]struct {
		snap, sub, target string
		shas              []string
	}{
		"short snapshot id":  {"01234567", "/stage", fresh, []string{shaA}},
		"relative subfolder": {snapA, "stage", fresh, []string{shaA}},
		"relative target":    {snapA, "/stage", "verify", []string{shaA}},
		"a target in use":    {snapA, "/stage", full, []string{shaA}},
		"nothing requested":  {snapA, "/stage", fresh, nil},
		"not a sha":          {snapA, "/stage", fresh, []string{"ab*"}},
		"upper case":         {snapA, "/stage", fresh, []string{strings.ToUpper(shaA)}},
	} {
		if _, err := rb.RestoreInclude(ctx, c.snap, c.sub, c.target, c.shas); err == nil {
			t.Errorf("%s accepted", name)
		}
	}
	if f.log() != "" {
		t.Errorf("restic ran:\n%s", f.log())
	}
	// An empty existing directory is a fine target.
	if _, err := rb.RestoreInclude(ctx, snapA, "/stage", t.TempDir(), []string{shaA}); err != nil {
		t.Error(err)
	}
}

func TestRestoreIncludeFailure(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	f.set("restore", "", "Fatal: unable to create lock in backend: repository is already locked exclusively\n", 11)
	res, err := rb.RestoreInclude(context.Background(), snapA, "/stage", filepath.Join(t.TempDir(), "v"), []string{shaA})
	if ExitCode(err) != ExitLocked || res.Requested != 0 || res.Found != nil {
		t.Errorf("%v %+v", err, res)
	}
}

// A restore that exits 1 having restored part of the files (restic's
// "There were N errors" for a damaged blob) still counts what arrived
// and returns the error beside the counts.
func TestRestoreIncludePartial(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	os.WriteFile(filepath.Join(f.dir, "restore.files"), []byte("c/ab/"+shaA+"\n"), 0o600)
	f.set("restore", "", "ignoring error for /c/cd/"+shaB+": decrypting blob failed\nFatal: There were 1 errors\n", 1)
	res, err := rb.RestoreInclude(context.Background(), snapA, "/stage", filepath.Join(t.TempDir(), "v"), []string{shaA, shaB})
	if ExitCode(err) != 1 {
		t.Fatalf("the exit error is not returned: %v", err)
	}
	if res.Requested != 2 || !reflect.DeepEqual(res.Found, []string{shaA}) || !reflect.DeepEqual(res.Missing, []string{shaB}) {
		t.Errorf("%+v", res)
	}
}

// Restic exits 1 for fatal errors too (a snapshot it cannot find or
// load, a subfolder the snapshot lacks; checked with restic 0.19.1): no
// file was read, so no counts come back, only the error.
func TestRestoreIncludeFatalExit1ReturnsNoCounts(t *testing.T) {
	for name, stderr := range map[string]string{
		"no such snapshot": "Fatal: failed to find snapshot: no matching ID found for prefix \"" + snapA[:8] + "\"\n",
		"no such path":     "path stage: not found\n",
		"unloadable":       "Fatal: failed to load snapshot " + snapA[:8] + ": permission denied\n",
	} {
		a, f := fakeArchive(t)
		rb := readBack(t, a)
		f.set("restore", "", stderr, 1)
		res, err := rb.RestoreInclude(context.Background(), snapA, "/stage", filepath.Join(t.TempDir(), "v"), []string{shaA, shaB})
		if ExitCode(err) != 1 || res.Requested != 0 || res.Found != nil || res.Missing != nil {
			t.Errorf("%s: %v %+v", name, err, res)
		}
	}
}

func TestGlobEscape(t *testing.T) {
	if got := GlobEscape(`a\b*c?d[e]`); got != `a\\b\*c\?d\[e]` {
		t.Errorf("%s", got)
	}
}

func TestListSnapshotFiles(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	f.set("list", snapA+"\n"+snapB+"\n", "", 0)
	got, err := a.ListSnapshotFiles(ctx)
	if err != nil || !reflect.DeepEqual(got, []string{snapA, snapB}) {
		t.Errorf("%v %v", got, err)
	}
	f.set("list", "", "", 0)
	if got, err := a.ListSnapshotFiles(ctx); err != nil || got == nil || len(got) != 0 {
		t.Errorf("empty: %#v %v", got, err)
	}
	f.set("list", snapA+"\nnot-an-id\n", "", 0)
	if _, err := a.ListSnapshotFiles(ctx); err == nil {
		t.Error("a line that is no snapshot id was accepted")
	}
	f.set("list", "", "Fatal: x\n", 1)
	if _, err := a.ListSnapshotFiles(ctx); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
}

// SnapshotsJSON returns restic's load errors with the list, and a listing
// is clean only without them and when it names exactly the files listed.
func TestSnapshotsJSONAndCleanListing(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	list := `[{"id":"` + snapA + `","time":"2026-11-07T08:00:00Z","paths":["/stage"],"hostname":"h","tags":["archive","aid:` + testAID + `"]}]`
	f.set("snapshots", list, "", 0)
	l, err := a.SnapshotsJSON(ctx)
	if err != nil || len(l.Snapshots) != 1 || l.Snapshots[0].ID != snapA || len(l.LoadErrors) != 0 {
		t.Fatalf("%+v %v", l, err)
	}
	if !l.Clean([]string{snapA}) {
		t.Error("a listing equal to the files is not clean")
	}
	if l.Clean([]string{snapA, snapB}) {
		t.Error("a listing missing a snapshot file is clean")
	}
	if l.Clean(nil) {
		t.Error("a listing with a snapshot that has no file is clean")
	}
	f.set("snapshots", list,
		"repository 8d253f81 opened (version 2, compression level auto)\n"+
			"Load(<snapshot/"+snapB[:10]+">, 0, 0) returned error, retrying after 720ms: open: permission denied\n"+
			"Ignoring \""+snapB+"\": failed to load snapshot "+snapB[:8]+": permission denied\n", 0)
	l, err = a.SnapshotsJSON(ctx)
	if err != nil {
		t.Fatal(err)
	}
	if len(l.LoadErrors) != 2 || !strings.HasPrefix(l.LoadErrors[0], "Load(") || !strings.HasPrefix(l.LoadErrors[1], "Ignoring") {
		t.Errorf("load errors = %q", l.LoadErrors)
	}
	if l.Clean([]string{snapA}) {
		t.Error("a listing with load errors is clean")
	}
	if l.Snapshots == nil {
		t.Error("snapshots nil")
	}
	f.set("snapshots", "[]", "", 0)
	if l, err := a.SnapshotsJSON(ctx); err != nil || !l.Clean([]string{}) || l.Snapshots == nil {
		t.Errorf("empty: %+v %v", l, err)
	}
	f.set("snapshots", "[", "", 0)
	if _, err := a.SnapshotsJSON(ctx); err == nil {
		t.Error("bad JSON accepted")
	}
	f.set("snapshots", "", "Fatal: x\n", 1)
	if _, err := a.SnapshotsJSON(ctx); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
}

func TestConfigIDAndExists(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	f.set("cat", `{"version":2,"id":"8d253f8197057a02314cf002c305d7240bf9cce2e8bc815bf907dd632d03c0c5"}`, "", 0)
	if id, err := a.ConfigID(ctx); err != nil || id != "8d253f8197057a02314cf002c305d7240bf9cce2e8bc815bf907dd632d03c0c5" {
		t.Errorf("%q %v", id, err)
	}
	if ok, err := a.Exists(ctx); !ok || err != nil {
		t.Errorf("%v %v", ok, err)
	}
	f.set("cat", `{"version":2}`, "", 0)
	if _, err := a.ConfigID(ctx); err == nil {
		t.Error("a config without an id accepted")
	}
	f.set("cat", "", "Fatal: repository does not exist\n", ExitNoRepository)
	if _, err := a.ConfigID(ctx); ExitCode(err) != ExitNoRepository {
		t.Errorf("%v", err)
	}
	if ok, err := a.Exists(ctx); ok || err != nil {
		t.Errorf("no repository: %v %v", ok, err)
	}
	f.set("cat", "", "Fatal: wrong password or no key found\n", ExitWrongPassword)
	if ok, err := a.Exists(ctx); ok || ExitCode(err) != ExitWrongPassword {
		t.Errorf("wrong key: %v %v", ok, err)
	}
}

func TestLsPathPresentAndAbsent(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	p := "/stage/c/ab/" + shaA
	snap := `{"time":"2026-11-07T08:00:00Z","paths":["/stage"],"id":"` + snapA + `","message_type":"snapshot","struct_type":"snapshot"}` + "\n"
	f.set("ls", snap+`{"name":"`+shaA+`","type":"file","path":"`+p+`","size":4,"message_type":"node","struct_type":"node"}`+"\n", "", 0)
	if ok, err := rb.LsPath(ctx, snapA, p); !ok || err != nil {
		t.Errorf("present: %v %v", ok, err)
	}
	f.set("ls", snap, "", 0)
	if ok, err := rb.LsPath(ctx, snapA, p); ok || err != nil {
		t.Errorf("absent: %v %v", ok, err)
	}
	// A node for another path (restic lists what it matched) is not the file.
	f.set("ls", snap+`{"name":"x","type":"file","path":"/stage/c/ab/x","message_type":"node"}`+"\n", "", 0)
	if ok, err := rb.LsPath(ctx, snapA, p); ok || err != nil {
		t.Errorf("other node: %v %v", ok, err)
	}
	// Exit 0 without the line of the snapshot asked for proves nothing.
	for name, out := range map[string]string{
		"nothing":          "",
		"a node only":      `{"name":"` + shaA + `","type":"file","path":"` + p + `","message_type":"node"}` + "\n",
		"another snapshot": `{"id":"` + snapB + `","message_type":"snapshot"}` + "\n",
		"a truncated line": `{"id":"` + snapA,
	} {
		f.set("ls", out, "", 0)
		if ok, err := rb.LsPath(ctx, snapA, p); ok || err == nil {
			t.Errorf("%s: %v %v", name, ok, err)
		}
	}
	f.set("ls", "", "Fatal: no snapshot\n", 1)
	if _, err := rb.LsPath(ctx, snapA, p); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
	if _, err := rb.LsPath(ctx, snapA, "c/ab"); err == nil {
		t.Error("relative path accepted")
	}
}

func TestLsFilesStreamsAndStops(t *testing.T) {
	a, f := fakeArchive(t)
	rb := readBack(t, a)
	ctx := context.Background()
	var out strings.Builder
	out.WriteString(`{"id":"` + snapA + `","message_type":"snapshot"}` + "\n")
	for _, n := range []string{"/stage/c", "/stage/c/ab", "/stage/c/ab/" + shaA} {
		typ := "dir"
		if strings.HasSuffix(n, shaA) {
			typ = "file"
		}
		out.WriteString(`{"name":"` + filepath.Base(n) + `","type":"` + typ + `","path":"` + n + `","size":4,"message_type":"node"}` + "\n")
	}
	f.set("ls", out.String(), "", 0)
	var got []string
	if err := rb.LsFiles(ctx, snapA, "/stage/c", func(n Node) error { got = append(got, n.Type+" "+n.Path); return nil }); err != nil {
		t.Fatal(err)
	}
	if want := []string{"dir /stage/c", "dir /stage/c/ab", "file /stage/c/ab/" + shaA}; !reflect.DeepEqual(got, want) {
		t.Errorf("%q", got)
	}
	stop := io.ErrUnexpectedEOF
	n := 0
	if err := rb.LsFiles(ctx, snapA, "/stage/c", func(Node) error { n++; return stop }); err != stop || n != 1 {
		t.Errorf("%v after %d", err, n)
	}
	// Nodes without the snapshot's own line, or none at all, are an error.
	for _, o := range []string{"", strings.SplitN(out.String(), "\n", 2)[1]} {
		f.set("ls", o, "", 0)
		if err := rb.LsFiles(ctx, snapA, "/stage/c", func(Node) error { return nil }); err == nil {
			t.Errorf("ls output %q accepted", o)
		}
	}
	f.set("ls", "", "Fatal: x\n", 1)
	if err := rb.LsFiles(ctx, snapA, "/stage/c", func(Node) error { return nil }); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
}

func TestFindPacks(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	f.set("find", `[{"object_type":"blob","id":"2c8b","path":"/stage/c/ab/`+shaA+`","parent_tree":"25","snapshot":"`+snapA+`","time":"2026-11-07T08:00:00Z"}]`, "", 0)
	got, err := a.FindPacks(ctx, []string{snapB})
	if err != nil || len(got.Blobs) != 1 || got.Blobs[0].Path != "/stage/c/ab/"+shaA || got.Blobs[0].Snapshot != snapA || got.Blobs[0].BlobID != "2c8b" || got.Blobs[0].Type != "blob" {
		t.Errorf("%+v %v", got, err)
	}
	f.set("find", "", "", 0)
	if got, err := a.FindPacks(ctx, []string{snapB}); err != nil || len(got.Blobs)+len(got.Unloaded) != 0 {
		t.Errorf("nothing found: %+v %v", got, err)
	}
	// A tree restic cannot load: restic 0.19.1 writes two lines of text
	// into the JSON array on standard output, and exits 0.
	tree := func(id, dir string) string {
		return `{"object_type":"tree","id":"` + id + `","path":"` + dir + `","snapshot":"` + snapA + `","time":"2026-11-07T08:00:00Z"}`
	}
	unable := "Unable to load tree " + shaB + "\n ... which belongs to snapshot " + snapA + "\n"
	f.set("find", `[`+tree(shaA, "/")+`,`+tree(shaB, "/stage/c")+unable+`,`+tree(shaC, "/stage/c/cd")+`]`, "", 0)
	got, err = a.FindPacks(ctx, []string{snapB})
	if err != nil || len(got.Blobs) != 3 || got.Blobs[1].Type != "tree" || got.Blobs[2].Path != "/stage/c/cd" ||
		!reflect.DeepEqual(got.Unloaded, []UnloadedTree{{Tree: shaB, Snapshot: snapA}}) {
		t.Errorf("a tree it cannot load: %+v %v", got, err)
	}
	// A snapshot's root tree: the lines, then an empty array.
	f.set("find", unable+"[]\n", "", 0)
	got, err = a.FindPacks(ctx, []string{snapB})
	if err != nil || len(got.Blobs) != 0 || !reflect.DeepEqual(got.Unloaded, []UnloadedTree{{Tree: shaB, Snapshot: snapA}}) {
		t.Errorf("a root tree it cannot load: %+v %v", got, err)
	}
	// Any other text is not what restic prints: refused.
	f.set("find", "["+tree(shaA, "/")+"Something else\n]", "", 0)
	if got, err := a.FindPacks(ctx, []string{snapB}); err == nil {
		t.Errorf("other text accepted: %+v", got)
	}
	ran := f.log()
	for _, ids := range [][]string{nil, {"x"}, {"-a"}} {
		if _, err := a.FindPacks(ctx, ids); err == nil {
			t.Errorf("%q accepted", ids)
		}
		if err := a.RepairPacks(ctx, ids, t.TempDir()); err == nil {
			t.Errorf("repair packs %q accepted", ids)
		}
	}
	for _, dir := range []string{"", "rel", filepath.Join(t.TempDir(), "absent")} {
		if err := a.RepairPacks(ctx, []string{snapA}, dir); err == nil {
			t.Errorf("repair packs saving into %q accepted", dir)
		}
	}
	if f.log() != ran {
		t.Errorf("restic ran:\n%s", strings.TrimPrefix(f.log(), ran))
	}
	// restic runs in the save directory, where it writes its copies.
	save := t.TempDir()
	if err := a.RepairPacks(ctx, []string{snapA}, save); err != nil {
		t.Fatal(err)
	}
	if b, _ := os.ReadFile(filepath.Join(f.dir, "repair.pwd")); strings.TrimSpace(string(b)) != save {
		t.Errorf("repair packs ran in %q, want %q", b, save)
	}
	f.set("repair", "", "Fatal: pack not found\n", 1)
	if err := a.RepairPacks(ctx, []string{snapA}, save); ExitCode(err) != 1 || !strings.Contains(err.Error(), "pack not found") {
		t.Errorf("%v", err)
	}
}

func TestCheckSubsetRefusesBadParts(t *testing.T) {
	a, f := fakeArchive(t)
	for _, c := range [][2]int{{0, 12}, {13, 12}, {1, 0}, {-1, 3}} {
		if err := a.CheckSubset(context.Background(), c[0], c[1]); err == nil {
			t.Errorf("%v accepted", c)
		}
	}
	if f.log() != "" {
		t.Errorf("restic ran:\n%s", f.log())
	}
	f.set("check", "", "Fatal: repository contains errors\n", 1)
	if err := a.CheckSubset(context.Background(), 1, 12); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
}

// ListPacks names the pack files at the backend (restic list packs).
func TestListPacks(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	f.set("list", snapA+"\n"+snapB+"\n", "", 0)
	got, err := a.ListPacks(ctx)
	if err != nil || !reflect.DeepEqual(got, []string{snapA, snapB}) {
		t.Errorf("%v %v", got, err)
	}
	if !strings.Contains(f.log(), "list packs") {
		t.Errorf("log %s", f.log())
	}
	f.set("list", "", "", 0)
	if got, err := a.ListPacks(ctx); err != nil || got == nil || len(got) != 0 {
		t.Errorf("empty: %#v %v", got, err)
	}
	f.set("list", "nope\n", "", 0)
	if _, err := a.ListPacks(ctx); err == nil {
		t.Error("a line that is no pack id was accepted")
	}
	f.set("list", "", "Fatal: x\n", 1)
	if _, err := a.ListPacks(ctx); ExitCode(err) != 1 {
		t.Errorf("%v", err)
	}
}

// DataDamage tells restic reporting data it cannot find or decrypt (the
// messages restic 0.19.1 prints) from a failure to reach or use the
// repository.
func TestDataDamage(t *testing.T) {
	ee := func(code int, stderr string) error { return &ExitError{Command: "x", Code: code, Stderr: stderr} }
	for name, c := range map[string]struct {
		err  error
		want bool
	}{
		"unknown blob":     {ee(1, "Unknown blob "+shaA+"\ngithub.com/restic/restic/internal/restorer.(*fileRestorer).forEachBlob\n"), true},
		"decryption":       {ee(1, `{"message_type":"exit_error","code":1,"message":"decrypting blob <tree/fceb599e> from pack `+snapA+` failed: ciphertext verification failed"}`), true},
		"pack gone":        {ee(1, "Load(<data/0123456789>, 255, 0) failed: open /srv/repo/data/01/"+snapA+": no such file or directory\n"), true},
		"pack gone, sftp":  {ee(1, "Load(<data/0123456789>, 0, 0) failed: file does not exist\n"), true},
		"not in the index": {ee(1, "ignoring error for /c/ab/x: blob "+shaA+" not found in index\nFatal: There were 2 errors\n"), true},
		// A tree gone from the index (repair packs could not salvage it,
		// or repair index ran without its pack file): restic 0.19.1's
		// words in ls --json, restore and dump.
		"tree gone, ls":        {ee(1, `{"message_type":"exit_error","code":1,"message":"id `+shaA+` not found in repository\ngithub.com/restic/restic/internal/repository.(*Repository).LoadBlob\n"}`), true},
		"tree gone, restore":   {ee(1, "ignoring error for /c/ab: id "+shaA+" not found in repository\nFatal: There were 2 errors\n"), true},
		"tree gone, dump":      {ee(1, "Fatal: cannot dump file: cannot load subtree for \"/stage/c/ab\": id "+shaA+" not found in repository\n"), true},
		"root tree gone":       {ee(1, "path stage: id "+shaA+" not found in repository\n"), true},
		"short id not found":   {ee(1, "id 0123abcd not found in repository\n"), false},
		"tree gone, lost link": {ee(1, "id "+shaA+" not found in repository\nconnection reset by peer\n"), false},
		"connection lost":      {ee(1, "Load(<data/0123456789>, 0, 0) failed: connection reset by peer\nciphertext verification failed\n"), false},
		"sftp session":         {ee(1, "Fatal: unable to open repository at sftp:x: unable to start the sftp session, error: EOF\n"), false},
		"locked":               {ee(11, "unable to create lock in backend: repository is already locked\n"), false},
		"other exit":           {ee(3, "Unknown blob "+shaA+"\n"), false},
		"cancelled":            {&ExitError{Command: "x", Code: 1, Stderr: "Unknown blob " + shaA, Cancelled: context.Canceled}, false},
		"no restic exit":       {errors.New("Unknown blob"), false},
		"no error":             {nil, false},
		"a fatal of another":   {ee(1, "Fatal: wrong password or no key found\n"), false},
		"no password file":     {ee(1, "Fatal: Resolving password failed: open /keys/archive/x.key: no such file or directory\n"), false},
	} {
		if got := DataDamage(c.err); got != c.want {
			t.Errorf("%s: %v, want %v", name, got, c.want)
		}
	}
}

// The summary restic stores in a snapshot reaches the archive listing,
// never the snapshots of `relical snapshots`, which print as in 0.2.1.
func TestSnapshotSummaryOnlyInTheArchiveListing(t *testing.T) {
	a, f := fakeArchive(t)
	ctx := context.Background()
	list := `[{"id":"` + snapA + `","time":"2026-11-07T08:00:00Z","paths":["/stage"],"hostname":"h","tags":["archive"],"summary":{"data_added":200,"data_added_packed":123}},` +
		`{"id":"` + snapB + `","time":"2026-11-07T09:00:00Z","paths":["/stage"],"hostname":"h","tags":["archive"]}]`
	f.set("snapshots", list, "", 0)
	l, err := a.SnapshotsJSON(ctx)
	if err != nil || len(l.Snapshots) != 2 {
		t.Fatalf("%+v %v", l, err)
	}
	if got := l.DataAddedPacked(snapA); got != 123 {
		t.Errorf("data_added_packed of A: %d", got)
	}
	if got := l.DataAddedPacked(snapB); got != 0 {
		t.Errorf("data_added_packed of B, which has no summary: %d", got)
	}
	snaps, err := a.r.Snapshots(ctx, "")
	if err != nil || len(snaps) != 2 {
		t.Fatalf("%+v %v", snaps, err)
	}
	b, err := json.Marshal(snaps)
	if err != nil {
		t.Fatal(err)
	}
	var objs []map[string]json.RawMessage
	if err := json.Unmarshal(b, &objs); err != nil {
		t.Fatal(err)
	}
	for _, o := range objs {
		keys := make([]string, 0, len(o))
		for k := range o {
			keys = append(keys, k)
		}
		sort.Strings(keys)
		if want := []string{"hostname", "id", "paths", "tags", "time"}; !reflect.DeepEqual(keys, want) {
			t.Errorf("relical snapshots prints the keys %v, want those of 0.2.1 %v", keys, want)
		}
	}
}

// RemoveCache removes the cache of the one repository named by a full id
// and nothing beside it; anything but a full id is refused.
func TestRemoveCache(t *testing.T) {
	cache := t.TempDir()
	a, err := NewArchiveRepo(localTarget(t), ArchiveSettings{Bin: "/bin/false", PasswordFile: "/keys/archive/" + testAID + ".key",
		Host: "host.example.test", CacheDir: cache, TmpDir: t.TempDir()})
	if err != nil {
		t.Fatal(err)
	}
	gone, kept := strings.Repeat("a", 64), strings.Repeat("b", 64)
	for _, id := range []string{gone, kept} {
		if err := os.MkdirAll(filepath.Join(cache, id, "index"), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	for _, bad := range []string{"", "..", "../" + gone, strings.Repeat("A", 64), gone[:63]} {
		if err := a.RemoveCache(bad); err == nil {
			t.Errorf("RemoveCache(%q) was accepted", bad)
		}
	}
	if err := a.RemoveCache(gone); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(cache, gone)); !os.IsNotExist(err) {
		t.Errorf("the cache is still there: %v", err)
	}
	if _, err := os.Stat(filepath.Join(cache, kept, "index")); err != nil {
		t.Errorf("another repository's cache went: %v", err)
	}
	if err := a.RemoveCache(gone); err != nil {
		t.Errorf("a cache that is gone already: %v", err)
	}
}
