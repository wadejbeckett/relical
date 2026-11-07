package testutil_test

import (
	"archive/tar"
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// An archive repository named as the core names one; the fake keeps it
// under its root.
const archiveRepo = "sftp:box:relical/_archive/a0123456789abcdef"

type fakeRepo struct {
	f     *testutil.Restic
	r     restic.Runner
	stage string // a directory to back up: c/ab/ab11, c/cd/cd22, manifest.jsonl
}

func newFakeRepo(t *testing.T) *fakeRepo {
	t.Helper()
	f := testutil.NewRestic(t)
	dir := t.TempDir()
	pw := filepath.Join(dir, "pw")
	os.WriteFile(pw, []byte("0123456789abcdef\n"), 0o600)
	r := restic.Runner{Bin: f.Bin, Repository: archiveRepo, PasswordFile: pw, Host: "srv1", CacheDir: filepath.Join(dir, "cache"), Env: f.Env()}
	if err := r.Init(bg); err != nil {
		t.Fatal(err)
	}
	stage := filepath.Join(dir, "stage")
	for name, body := range map[string]string{"c/ab/ab11": "one", "c/cd/cd22": "two", "manifest.jsonl": "{\"x\":1}\n"} {
		p := filepath.Join(stage, name)
		os.MkdirAll(filepath.Dir(p), 0o700)
		os.WriteFile(p, []byte(body), 0o600)
	}
	return &fakeRepo{f: f, r: r, stage: stage}
}

// run calls the fake restic directly with the runner's environment.
func (fr *fakeRepo) run(t *testing.T, args ...string) (string, string, int) {
	t.Helper()
	// repair packs saves its copies of the packs in the working directory.
	return fr.runIn(t, t.TempDir(), args...)
}

// runIn runs the fake restic in the working directory dir.
func (fr *fakeRepo) runIn(t *testing.T, dir string, args ...string) (string, string, int) {
	t.Helper()
	cmd := exec.Command(fr.f.Bin, args...)
	cmd.Dir = dir
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "RESTIC_REPOSITORY=" + fr.r.Repository, "RESTIC_PASSWORD_FILE=" + fr.r.PasswordFile, "FAKERESTIC_ROOT=" + fr.f.Root}
	var out, errb bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errb
	err := cmd.Run()
	code := 0
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		code = ee.ExitCode()
	} else if err != nil {
		t.Fatal(err)
	}
	return out.String(), errb.String(), code
}

func (fr *fakeRepo) backup(t *testing.T, tags ...string) string {
	t.Helper()
	s, err := fr.r.Backup(bg, []string{fr.stage}, tags, nil)
	if err != nil {
		t.Fatal(err)
	}
	return s.SnapshotID
}

func filesUnder(t *testing.T, dir string) []string {
	t.Helper()
	var out []string
	filepath.Walk(dir, func(p string, info os.FileInfo, err error) error {
		if err == nil && info.Mode().IsRegular() {
			rel, _ := filepath.Rel(dir, p)
			out = append(out, filepath.ToSlash(rel))
		}
		return nil
	})
	sort.Strings(out)
	return out
}

// restoreInclude restores <snap>:<stage> with an include file holding lines.
func (fr *fakeRepo) restoreInclude(t *testing.T, snap string, lines ...string) ([]string, string, string, int) {
	t.Helper()
	inc := filepath.Join(t.TempDir(), "include")
	os.WriteFile(inc, []byte(strings.Join(lines, "\n")+"\n"), 0o600)
	target := filepath.Join(t.TempDir(), "t")
	out, stderr, code := fr.run(t, "--retry-lock", "2m", "restore", snap+":"+strings.TrimPrefix(fr.stage, "/"), "--target", target, "--include-file", inc)
	return filesUnder(t, target), out, stderr, code
}

// target is the archive repository's destination target.
func (fr *fakeRepo) target(t *testing.T) destination.Target {
	t.Helper()
	tg, err := destination.Build(config.Destination{Repository: "sftp:box:relical/{subscription}", ArchiveRepository: "sftp:box:relical/_archive/{archive}"},
		destination.RoleArchive, strings.TrimPrefix(archiveRepo, "sftp:box:relical/_archive/"))
	if err != nil {
		t.Fatal(err)
	}
	if tg.Repository != archiveRepo {
		t.Fatalf("the target is %s, not %s", tg.Repository, archiveRepo)
	}
	return tg
}

// The runner's own calls work against the fake: init, exists, backup with
// tags and host, snapshots filtered by tag.
func TestFakeResticThroughTheRunner(t *testing.T) {
	fr := newFakeRepo(t)
	if ok, err := fr.r.Exists(bg); !ok || err != nil {
		t.Fatalf("exists: %v %v", ok, err)
	}
	other := fr.r
	other.Repository = "sftp:box:relical/_archive/a1111111111111111"
	if ok, err := other.Exists(bg); ok || err != nil {
		t.Fatalf("a missing repository: %v %v", ok, err)
	}
	if err := fr.r.Init(bg); restic.ExitCode(err) != 1 {
		t.Errorf("init twice: %v", err)
	}
	s1 := fr.backup(t, "archive", "aid:a0123456789abcdef", "kind:content")
	fr.r.Host = "srv2"
	s2 := fr.backup(t, "archive", "aid:a0123456789abcdef", "kind:events")
	all, err := fr.r.Snapshots(bg, "")
	if err != nil || len(all) != 2 || all[0].ID != s1 || all[1].ID != s2 || all[0].Hostname != "srv1" || all[1].Hostname != "srv2" {
		t.Fatalf("%+v %v", all, err)
	}
	if !reflect.DeepEqual(all[0].Paths, []string{fr.stage}) || !reflect.DeepEqual(all[0].Tags, []string{"archive", "aid:a0123456789abcdef", "kind:content"}) {
		t.Errorf("%+v", all[0])
	}
	ev, err := fr.r.Snapshots(bg, "kind:events")
	if err != nil || len(ev) != 1 || ev[0].ID != s2 {
		t.Errorf("by tag: %+v %v", ev, err)
	}
	// A comma list must all be present; two --tag flags are either.
	out, _, _ := fr.run(t, "snapshots", "--json", "--tag", "archive,kind:events")
	if strings.Count(out, `"id"`) != 1 {
		t.Errorf("--tag a,b: %s", out)
	}
	out, _, _ = fr.run(t, "snapshots", "--json", "--tag", "kind:events", "--tag", "kind:content", "--host", "srv1")
	if strings.Count(out, `"id"`) != 1 || !strings.Contains(out, s1) {
		t.Errorf("two --tag and --host: %s", out)
	}
	if n := fr.f.CallsTo(archiveRepo, "backup"); n != 2 {
		t.Errorf("%d backups logged", n)
	}
	for _, c := range fr.f.Calls() {
		if c.PasswordInEnv {
			t.Errorf("%q had RESTIC_PASSWORD", c.Argv)
		}
	}
}

// Plan C7 (3.2): include lines are matched relative to the restored
// subfolder; a line carrying the stage prefix restores nothing and exits
// 0 ("Restored 0 files/dirs").
func TestPrefixedIncludeLineRestoresNothing(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t, "archive")
	got, out, _, code := fr.restoreInclude(t, snap, fr.stage+"/c/ab/ab11")
	if code != 0 || len(got) != 0 || !strings.Contains(out, "Summary: Restored 0 files/dirs (0 B)") {
		t.Fatalf("exit %d, %v, %s", code, got, out)
	}
	got, out, _, code = fr.restoreInclude(t, snap, "/c/ab/ab11", "/c/cd/cd22")
	if code != 0 || !reflect.DeepEqual(got, []string{"c/ab/ab11", "c/cd/cd22"}) {
		t.Fatalf("exit %d, %v, %s", code, got, out)
	}
	for pat, want := range map[string][]string{
		"/c":           {"c/ab/ab11", "c/cd/cd22"},
		"ab11":         {"c/ab/ab11"},
		"c/ab":         {"c/ab/ab11"},
		`/c/a?/*`:      {"c/ab/ab11"},
		"/c/ab/ab1":    nil,
		"/c/ab/ab11/":  {"c/ab/ab11"},
		"**/cd22":      {"c/cd/cd22"},
		`/c/\a\b/ab11`: {"c/ab/ab11"},
	} {
		got, _, _, code := fr.restoreInclude(t, snap, pat)
		if code != 0 || !reflect.DeepEqual(got, want) {
			t.Errorf("%q: exit %d, %v, want %v", pat, code, got, want)
		}
	}
}

// Plan C7 (3.2, 5.6): an unreadable or corrupt snapshot file is named by
// "list snapshots" and left out of "snapshots --json", which prints
// restic's "Ignoring" line and still exits 0.
func TestUnreadableSnapshotIsListedButNotLoaded(t *testing.T) {
	fr := newFakeRepo(t)
	s1 := fr.backup(t, "archive")
	s2 := fr.backup(t, "archive")
	fr.f.MakeUnreadable(archiveRepo, s1)
	out, stderr, code := fr.run(t, "snapshots", "--json")
	if got := snapshotIDs(t, out); code != 0 || !reflect.DeepEqual(got, []string{s2}) {
		t.Fatalf("exit %d: %v", code, got)
	}
	if !strings.Contains(stderr, `Ignoring "`+s1+`": failed to load snapshot `+s1[:8]+": open ") || strings.Count(stderr, "Load(<snapshot/"+s1[:10]+">, 0, 0) failed") != 2 {
		t.Errorf("stderr: %s", stderr)
	}
	list, _, code := fr.run(t, "list", "snapshots")
	if code != 0 || !strings.Contains(list, s1) || !strings.Contains(list, s2) {
		t.Errorf("list snapshots: exit %d, %s", code, list)
	}
	fr.f.MakeReadable(archiveRepo, s1)
	fr.f.CorruptSnapshot(archiveRepo, s2)
	out, stderr, code = fr.run(t, "snapshots", "--json")
	if got := snapshotIDs(t, out); code != 0 || !reflect.DeepEqual(got, []string{s1}) || !strings.Contains(stderr, "LoadRaw(<snapshot/"+s2[:10]+">): invalid data returned") {
		t.Errorf("corrupt: exit %d, %v, %s", code, got, stderr)
	}
}

func snapshotIDs(t *testing.T, out string) []string {
	t.Helper()
	var list []struct {
		ID string `json:"id"`
	}
	if err := json.Unmarshal([]byte(out), &list); err != nil {
		t.Fatalf("%v: %s", err, out)
	}
	var ids []string
	for _, s := range list {
		ids = append(ids, s.ID)
	}
	return ids
}

// ls --json: a node line for a present path, only the snapshot line for
// an absent one, exit 0 both; a directory lists itself and its children.
func TestLsPresentAndAbsent(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	nodes, _, err := fr.r.Ls(bg, snap, fr.stage+"/c/ab/ab11", 10)
	if err != nil || len(nodes) != 1 || nodes[0].Type != "file" || nodes[0].Size != 3 {
		t.Fatalf("%+v %v", nodes, err)
	}
	nodes, _, err = fr.r.Ls(bg, snap, fr.stage+"/c/ab/zz", 10)
	if err != nil || len(nodes) != 0 {
		t.Fatalf("absent: %+v %v", nodes, err)
	}
	out, _, code := fr.run(t, "ls", "--json", snap, fr.stage+"/c/ab/zz")
	if code != 0 || strings.Count(out, "\n") != 1 || !strings.Contains(out, `"message_type":"snapshot"`) {
		t.Errorf("absent: exit %d, %s", code, out)
	}
	nodes, _, err = fr.r.Ls(bg, snap, fr.stage+"/c", 10)
	var paths []string
	for _, n := range nodes {
		paths = append(paths, strings.TrimPrefix(n.Path, fr.stage))
	}
	if err != nil || !reflect.DeepEqual(paths, []string{"/c", "/c/ab", "/c/cd"}) {
		t.Errorf("dir: %v %v", paths, err)
	}
}

func tarNames(t *testing.T, b []byte) ([]string, error) {
	t.Helper()
	var names []string
	tr := tar.NewReader(bytes.NewReader(b))
	for {
		h, err := tr.Next()
		if err == io.EOF {
			return names, nil
		}
		if err != nil {
			return names, err
		}
		names = append(names, h.Name)
	}
}

// dump --archive tar of <snap>:<stage> / streams the stage's members at
// the archive root; a dropped pack cuts the stream with restic's error.
func TestDumpTarAndADroppedPack(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	sub := snap + ":" + strings.TrimPrefix(fr.stage, "/")
	out, _, code := fr.run(t, "dump", "--archive", "tar", sub, "/")
	names, err := tarNames(t, []byte(out))
	if code != 0 || err != nil || !reflect.DeepEqual(names, []string{"c/", "c/ab/", "c/ab/ab11", "c/cd/", "c/cd/cd22", "manifest.jsonl"}) {
		t.Fatalf("exit %d, %v, %v", code, names, err)
	}
	fr.f.DropPack(archiveRepo, fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/ab/ab11"))
	out, stderr, code := fr.run(t, "dump", "--archive", "tar", sub, "/")
	names, err = tarNames(t, []byte(out))
	if code != 1 || err == nil || !strings.Contains(stderr, "Fatal: cannot dump file: ReadFull(<data/") || !reflect.DeepEqual(names, []string{"c/", "c/ab/", "c/ab/ab11"}) {
		t.Errorf("dropped pack: exit %d, %v, %v, %s", code, names, err, stderr)
	}
}

// A file ReplaceFile changed reads back with its new bytes and exit 0, as
// a member damaged without restic noticing would: only its hash shows it.
func TestReplaceFileChangesWhatADumpReads(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	fr.f.ReplaceFile(archiveRepo, snap, fr.stage+"/c/ab/ab11", []byte("other bytes"))
	sub := snap + ":" + strings.TrimPrefix(fr.stage, "/")
	out, _, code := fr.run(t, "dump", "--archive", "tar", sub, "/")
	tr := tar.NewReader(bytes.NewReader([]byte(out)))
	got := map[string]string{}
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			t.Fatal(err)
		}
		b, _ := io.ReadAll(tr)
		got[h.Name] = string(b)
	}
	if code != 0 || got["c/ab/ab11"] != "other bytes" || got["c/cd/cd22"] == "" {
		t.Errorf("exit %d, %v", code, got)
	}
}

// A restore whose blob is missing or damaged restores the rest, names the
// file and exits 1.
func TestRestoreWithAMissingOrDamagedBlob(t *testing.T) {
	fr := newFakeRepo(t)
	os.WriteFile(filepath.Join(fr.stage, "c/cd/cd22"), []byte("two, alone"), 0o600)
	snap1 := fr.backup(t)
	os.WriteFile(filepath.Join(fr.stage, "c/ab/ab11"), []byte("one, later"), 0o600)
	snap2 := fr.backup(t)
	// ab11 of snap2 is in the second backup's pack; cd22 in the first.
	fr.f.CorruptBlob(archiveRepo, fr.f.BlobOf(archiveRepo, snap2, fr.stage+"/c/ab/ab11"))
	got, _, stderr, code := fr.restoreInclude(t, snap2, "/c/ab/ab11", "/c/cd/cd22")
	if code != 1 || !reflect.DeepEqual(got, []string{"c/cd/cd22"}) || !strings.Contains(stderr, "ignoring error for /c/ab/ab11: decrypting blob") || !strings.Contains(stderr, "Fatal: There were 2 errors") {
		t.Fatalf("damaged: exit %d, %v, %s", code, got, stderr)
	}
	fr.f.DropPack(archiveRepo, fr.f.PackOf(archiveRepo, snap1, fr.stage+"/c/cd/cd22"))
	got, _, stderr, code = fr.restoreInclude(t, snap1, "/c/cd/cd22")
	if code != 1 || len(got) != 0 || !strings.Contains(stderr, "ignoring error for /c/cd/cd22: ReadFull(<data/") {
		t.Errorf("dropped: exit %d, %v, %s", code, got, stderr)
	}
}

// A backup with an unreadable file saves the snapshot, prints restic's
// JSON error item and exit_error on stderr and exits 3; a missing path
// is skipped; nothing but missing paths is exit 1; dry-run saves nothing.
func TestBackupExit3(t *testing.T) {
	if os.Getuid() == 0 {
		t.Skip("root reads a file whatever its mode")
	}
	fr := newFakeRepo(t)
	bad := filepath.Join(fr.stage, "c/ab/ab11")
	os.Chmod(bad, 0)
	defer os.Chmod(bad, 0o600)
	s, err := fr.r.Backup(bg, []string{fr.stage, fr.stage + "-nope"}, []string{"archive"}, nil)
	var ee *restic.ExitError
	if !errors.As(err, &ee) || ee.Code != 3 || s.SnapshotID == "" {
		t.Fatalf("%+v %v", s, err)
	}
	var item struct {
		MessageType string `json:"message_type"`
		Error       struct {
			Message string `json:"message"`
		} `json:"error"`
		Item string `json:"item"`
	}
	lines := strings.Split(strings.TrimSpace(ee.Stderr), "\n")
	if len(lines) != 3 || !strings.HasSuffix(lines[0], "-nope does not exist, skipping") || json.Unmarshal([]byte(lines[1]), &item) != nil ||
		item.MessageType != "error" || item.Item != bad || item.Error.Message != "open "+bad+": permission denied" ||
		!strings.Contains(lines[2], `{"message_type":"exit_error","code":3,`) {
		t.Errorf("stderr: %q (%+v)", lines, item)
	}
	if ids := fr.f.SnapshotIDs(archiveRepo); len(ids) != 1 || ids[0] != s.SnapshotID {
		t.Errorf("snapshots %v", ids)
	}
	if _, err := fr.r.Backup(bg, []string{fr.stage + "-nope"}, nil, nil); restic.ExitCode(err) != 1 {
		t.Errorf("only missing paths: %v", err)
	}
	os.Chmod(bad, 0o600)
	out, _, code := fr.run(t, "backup", "--json", "--dry-run", fr.stage)
	if code != 0 || !strings.Contains(out, `"dry_run":true`) || len(fr.f.SnapshotIDs(archiveRepo)) != 1 {
		t.Errorf("dry run: exit %d, %s", code, out)
	}
}

// cat config gives the repository id; a missing repository is exit 10,
// a wrong password 12; an unknown command is exit 1 and a real command
// the fake does not model is 99.
func TestConfigPasswordAndCommands(t *testing.T) {
	fr := newFakeRepo(t)
	out, _, code := fr.run(t, "cat", "config")
	var cfg struct {
		Version int    `json:"version"`
		ID      string `json:"id"`
	}
	if code != 0 || json.Unmarshal([]byte(out), &cfg) != nil || cfg.Version != 2 || len(cfg.ID) != 64 {
		t.Fatalf("exit %d: %s", code, out)
	}
	out2, _, _ := fr.run(t, "cat", "config")
	if out2 != out {
		t.Errorf("the id changed: %s %s", out, out2)
	}
	for _, args := range [][]string{{"forget", "--prune"}, {"backup", "--json", "--exclude-caches", fr.stage}, {"snapshots"}, {"restore", "latest", "--target", "x", "--exclude", "y"}} {
		if _, stderr, code := fr.run(t, args...); code != resticmodel.ExitNotModelled || !strings.Contains(stderr, "not modelled") {
			t.Errorf("%q: exit %d, %s", args, code, stderr)
		}
	}
	if _, _, code := fr.run(t, "frobnicate"); code != 1 {
		t.Errorf("unknown command: exit %d", code)
	}
	os.WriteFile(fr.r.PasswordFile, []byte("wrong\n"), 0o600)
	if _, stderr, code := fr.run(t, "snapshots", "--json"); code != 12 || !strings.Contains(stderr, "wrong password") {
		t.Errorf("wrong password: exit %d, %s", code, stderr)
	}
	cmd := exec.Command(fr.f.Bin, "cat", "config")
	cmd.Env = []string{"RESTIC_REPOSITORY=sftp:box:relical/nope", "RESTIC_PASSWORD_FILE=" + fr.r.PasswordFile, "FAKERESTIC_ROOT=" + fr.f.Root}
	out3, _ := cmd.CombinedOutput()
	if cmd.ProcessState.ExitCode() != 10 || !strings.Contains(string(out3), "Fatal: repository does not exist") {
		t.Errorf("missing: exit %d, %s", cmd.ProcessState.ExitCode(), out3)
	}
}

// find --pack lists the files whose blobs are in the pack; repair index
// drops a missing pack from the index; repair packs salvages the intact
// blobs of a damaged pack, and the damaged one is gone after it.
func TestFindAndRepair(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	pack := fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/ab/ab11")
	out, _, code := fr.run(t, "find", "--pack", pack, "--json")
	var objs []struct {
		ObjectType string `json:"object_type"`
		Path       string `json:"path"`
		Snapshot   string `json:"snapshot"`
	}
	if code != 0 || json.Unmarshal([]byte(out), &objs) != nil || len(objs) != 3 || objs[0].Snapshot != snap || objs[0].ObjectType != "blob" {
		t.Fatalf("exit %d: %s", code, out)
	}
	fr.f.CorruptBlob(archiveRepo, fr.f.BlobOf(archiveRepo, snap, fr.stage+"/c/ab/ab11"))
	if _, stderr, code := fr.run(t, "check", "--read-data"); code != 1 || !strings.Contains(stderr, "pack "+pack+" contains") || !strings.Contains(stderr, "Fatal: repository contains errors") {
		t.Errorf("check of a damaged pack: exit %d, %s", code, stderr)
	}
	if _, _, code := fr.run(t, "check"); code != 0 {
		t.Errorf("check without reading data: exit %d", code)
	}
	if _, stderr, code := fr.run(t, "repair", "packs", pack); code != 0 || !strings.Contains(stderr, "failed to load blob") {
		t.Fatalf("repair packs: exit %d, %s", code, stderr)
	}
	got, _, _, code := fr.restoreInclude(t, snap, "/c")
	if code != 1 || !reflect.DeepEqual(got, []string{"c/cd/cd22"}) {
		t.Errorf("after repair packs: exit %d, %v", code, got)
	}
	pack2 := fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/cd/cd22")
	fr.f.DropPack(archiveRepo, pack2)
	if _, stderr, code := fr.run(t, "check"); code != 1 || !strings.Contains(stderr, "pack "+pack2+": does not exist") {
		t.Errorf("check of a missing pack: exit %d, %s", code, stderr)
	}
	_, stderr, code := fr.run(t, "repair", "index")
	if code != 0 || !strings.Contains(stderr, "removing not found pack file "+pack2) {
		t.Errorf("repair index: exit %d, %s", code, stderr)
	}
	// The next backup of the unchanged stage stores the lost blobs again
	// (ab11's, gone with repair packs, and the two of the dropped pack),
	// names each file and exits 3, as restic does.
	_, err := fr.r.Backup(bg, []string{fr.stage}, nil, nil)
	var ee *restic.ExitError
	if !errors.As(err, &ee) || ee.Code != 3 || strings.Count(ee.Stderr, "not found in the repository index; storing the file again") != 3 {
		t.Errorf("backup after repair index: %v", err)
	}

}

// repair packs saves a copy of each pack in its working directory first,
// and, as restic 0.19.1 does, stops at a copy already there and at a pack
// no longer in the repository, changing nothing.
func TestRepairPacksSavesCopiesAndStopsAsResticDoes(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	pack := fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/ab/ab11")
	fr.f.CorruptBlob(archiveRepo, fr.f.BlobOf(archiveRepo, snap, fr.stage+"/c/ab/ab11"))
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, "pack-"+pack), []byte("left over"), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, stderr, code := fr.runIn(t, dir, "repair", "packs", pack); code != 1 || !strings.Contains(stderr, "open pack-"+pack+": file exists") {
		t.Fatalf("repair packs over a copy: exit %d, %s", code, stderr)
	}
	if fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/ab/ab11") != pack {
		t.Fatal("repair packs that stopped changed the repository")
	}
	if err := os.Remove(filepath.Join(dir, "pack-"+pack)); err != nil {
		t.Fatal(err)
	}
	if _, stderr, code := fr.runIn(t, dir, "repair", "packs", pack); code != 0 {
		t.Fatalf("repair packs: exit %d, %s", code, stderr)
	}
	b, err := os.ReadFile(filepath.Join(dir, "pack-"+pack))
	if err != nil || len(b) == 0 {
		t.Errorf("the copy of the pack: %d bytes, %v", len(b), err)
	}
	if _, stderr, code := fr.run(t, "repair", "packs", pack); code != 1 || !strings.Contains(stderr, "Load(<data/"+pack[:10]+">, 0, 0) failed") || !strings.Contains(stderr, "no such file or directory") {
		t.Errorf("repair packs of a removed pack: exit %d, %s", code, stderr)
	}
}

// A fault limited to a subcommand leaves the others alone.
func TestAFaultLimitedToASubcommand(t *testing.T) {
	fr := newFakeRepo(t)
	fr.backup(t)
	fr.f.Fault(resticmodel.Fault{Command: "repair", Sub: "packs", Exit: 1, Stderr: "Fatal: x"})
	if _, stderr, code := fr.run(t, "repair", "index"); code != 0 {
		t.Errorf("repair index: exit %d, %s", code, stderr)
	}
	if _, stderr, code := fr.run(t, "repair", "packs", strings.Repeat("ab", 32)); code != 1 || !strings.Contains(stderr, "Fatal: x") {
		t.Errorf("repair packs: exit %d, %s", code, stderr)
	}
}

// Plan C7: while check holds its exclusive lock, a backup and a dump
// exit 11 (the backup with restic's JSON exit_error); afterwards they run.
// A shared lock held elsewhere stops check; unlock leaves a live lock.
func TestExclusiveCheckLocksOutBackupAndDump(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	fr.f.SetCheckDelay(1500 * time.Millisecond)
	done := make(chan error, 1)
	go func() { done <- fr.r.Check(bg, "1/12") }()
	deadline := time.Now().Add(5 * time.Second)
	for fr.f.Locks(archiveRepo) == 0 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	_, err := fr.r.Backup(bg, []string{fr.stage}, nil, nil)
	var ee *restic.ExitError
	if !errors.As(err, &ee) || ee.Code != 11 || !strings.Contains(ee.Stderr, `"message_type":"exit_error","code":11`) || !strings.Contains(ee.Stderr, "locked exclusively by PID") {
		t.Errorf("backup during check: %v", err)
	}
	if err := fr.r.Dump(bg, snap, fr.stage+"/manifest.jsonl", io.Discard); restic.ExitCode(err) != 11 {
		t.Errorf("dump during check: %v", err)
	}
	if err := <-done; err != nil {
		t.Fatal(err)
	}
	var buf bytes.Buffer
	if err := fr.r.Dump(bg, snap, fr.stage+"/manifest.jsonl", &buf); err != nil || buf.String() != "{\"x\":1}\n" {
		t.Errorf("dump after check: %q %v", buf.String(), err)
	}
	fr.f.SetCheckDelay(0)
	release := fr.f.HoldLock(archiveRepo, false)
	if err := fr.r.Check(bg, ""); restic.ExitCode(err) != 11 {
		t.Errorf("check beside a shared lock: %v", err)
	}
	if err := fr.r.Unlock(bg); err != nil || fr.f.Locks(archiveRepo) != 1 {
		t.Errorf("unlock removed a live lock: %v", err)
	}
	release()
	if err := fr.r.Check(bg, ""); err != nil {
		t.Errorf("check: %v", err)
	}
	if n := fr.f.Locks(archiveRepo); n != 0 {
		t.Errorf("%d locks left", n)
	}
}

// SIGTERM stops a running restic, which removes its own lock (as the
// runner relies on) and exits 130.
func TestSIGTERMRemovesTheLock(t *testing.T) {
	fr := newFakeRepo(t)
	fr.f.SetCheckDelay(10 * time.Second)
	cmd := exec.Command(fr.f.Bin, "check")
	cmd.Env = []string{"RESTIC_REPOSITORY=" + archiveRepo, "RESTIC_PASSWORD_FILE=" + fr.r.PasswordFile, "FAKERESTIC_ROOT=" + fr.f.Root}
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	deadline := time.Now().Add(5 * time.Second)
	for fr.f.Locks(archiveRepo) == 0 && time.Now().Before(deadline) {
		time.Sleep(10 * time.Millisecond)
	}
	cmd.Process.Signal(syscall.SIGTERM)
	cmd.Wait()
	if code := cmd.ProcessState.ExitCode(); code != 130 || fr.f.Locks(archiveRepo) != 0 {
		t.Errorf("exit %d, %d locks", code, fr.f.Locks(archiveRepo))
	}
}

// Faults: a connection failure on every command of one repository.
func TestResticFaults(t *testing.T) {
	fr := newFakeRepo(t)
	fr.f.Fault(resticmodel.Fault{Command: "*", Repo: archiveRepo, Exit: 1, Stderr: "Fatal: unable to open repository at " + archiveRepo + ": unable to start the sftp session, error: unexpected EOF"})
	_, err := fr.r.Snapshots(bg, "")
	if restic.ExitCode(err) != 1 || !restic.IsConnectionFailure(err.Error()) {
		t.Errorf("%v", err)
	}
	fr2 := newFakeRepo(t)
	fr2.f.Fault(resticmodel.Fault{Command: "snapshots", Times: 1, Stdout: "[]\n"})
	out, _, code := fr2.run(t, "snapshots", "--json")
	if code != 0 || out != "[]\n" {
		t.Errorf("a fault's stdout: %d %q", code, out)
	}
}

// A tree gone from the repository (repair packs could not salvage it):
// restic 0.19.1 stops ls, dump and restore where they need it with "id
// <tree> not found in repository", restores the rest, and find names the
// snapshot it could not walk whole.
func TestATreeGoneFromTheRepository(t *testing.T) {
	fr := newFakeRepo(t)
	snap := fr.backup(t)
	stage := strings.TrimPrefix(fr.stage, "/")
	gone := regexp.MustCompile(`id [0-9a-f]{64} not found in repository`)
	notGone := func(what, stderr string, code int) {
		t.Helper()
		if code != 1 || !gone.MatchString(stderr) {
			t.Errorf("%s: exit %d, %s", what, code, stderr)
		}
	}

	fr.f.DropTree(archiveRepo, snap, fr.stage+"/c/ab")
	_, stderr, code := fr.run(t, "ls", "--json", "--recursive", snap, fr.stage+"/c")
	notGone("ls of c", stderr, code)
	if !strings.Contains(stderr, `"message_type":"exit_error"`) {
		t.Errorf("ls --json does not end with an exit_error item: %s", stderr)
	}
	if out, _, code := fr.run(t, "ls", "--json", snap, fr.stage+"/c"); code != 0 || !strings.Contains(out, "/c/ab\"") {
		t.Errorf("ls of c, not recursive, needs no tree of c/ab: exit %d, %s", code, out)
	}
	got, _, stderr, code := fr.restoreInclude(t, snap, "/c/ab/ab11", "/c/cd/cd22")
	notGone("restore", stderr, code)
	if !reflect.DeepEqual(got, []string{"c/cd/cd22"}) || !strings.Contains(stderr, "ignoring error for /c/ab: id ") || !strings.Contains(stderr, "Fatal: There were 2 errors") {
		t.Errorf("restore: %v, %s", got, stderr)
	}
	if got, _, stderr, code := fr.restoreInclude(t, snap, "/c/cd/cd22"); code != 0 || !reflect.DeepEqual(got, []string{"c/cd/cd22"}) {
		t.Errorf("a restore that needs no tree of c/ab: exit %d, %v, %s", code, got, stderr)
	}
	_, stderr, code = fr.run(t, "dump", snap, fr.stage+"/c/ab/ab11")
	notGone("dump of a file", stderr, code)
	if !strings.Contains(stderr, `Fatal: cannot dump file: cannot load subtree for "`+fr.stage+`/c/ab"`) {
		t.Errorf("dump of a file: %s", stderr)
	}
	out, stderr, code := fr.run(t, "dump", "--archive", "tar", snap+":"+stage, "/")
	notGone("dump of the stage", stderr, code)
	if names, _ := tarNames(t, []byte(out)); !reflect.DeepEqual(names, []string{"c/"}) {
		t.Errorf("dump of the stage wrote %v before the tree it lacks", names)
	}
	fout, _, code := fr.run(t, "find", "--json", "--pack", fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/cd/cd22"))
	if code != 0 || !strings.Contains(fout, "Unable to load tree ") || !strings.Contains(fout, "\n ... which belongs to snapshot "+snap+"\n") || strings.Contains(fout, "/c/ab/ab11") {
		t.Errorf("find: exit %d, %s", code, fout)
	}
	ar, err := restic.NewArchiveRepo(fr.target(t), restic.ArchiveSettings{Bin: fr.f.Bin, PasswordFile: fr.r.PasswordFile, Host: "srv1", CacheDir: t.TempDir(), TmpDir: t.TempDir(), Env: fr.f.Env()})
	if err != nil {
		t.Fatal(err)
	}
	pf, err := ar.FindPacks(bg, []string{fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/cd/cd22")})
	if err != nil || len(pf.Unloaded) != 1 || pf.Unloaded[0].Snapshot != snap || len(pf.Blobs) != 2 {
		t.Errorf("FindPacks: %+v %v", pf, err)
	}

	// The stage's own tree, then one above it, then the root.
	fr.f.DropTree(archiveRepo, snap, fr.stage)
	got, _, stderr, code = fr.restoreInclude(t, snap, "/c/cd/cd22")
	notGone("restore without the stage's tree", stderr, code)
	if len(got) != 0 || !strings.Contains(stderr, "ignoring error for /: id ") || !strings.Contains(stderr, "Fatal: There were 2 errors") {
		t.Errorf("restore without the stage's tree: %v, %s", got, stderr)
	}
	fr.f.DropTree(archiveRepo, snap, filepath.Dir(fr.stage))
	_, _, stderr, code = fr.restoreInclude(t, snap, "/c/cd/cd22")
	notGone("restore without a tree above the stage", stderr, code)
	if !strings.HasPrefix(stderr, "path "+stage+": id ") || strings.Contains(stderr, "There were") {
		t.Errorf("restore without a tree above the stage: %s", stderr)
	}
	fr.f.DropTree(archiveRepo, snap, "/")
	_, stderr, code = fr.run(t, "dump", snap, fr.stage+"/manifest.jsonl")
	notGone("dump without the root tree", stderr, code)
	if !strings.Contains(stderr, `Fatal: loading tree for snapshot "`+snap+`" failed: id `) {
		t.Errorf("dump without the root tree: %s", stderr)
	}
	_, stderr, code = fr.run(t, "ls", "--json", snap, fr.stage)
	notGone("ls without the root tree", stderr, code)
	fout, _, code = fr.run(t, "find", "--json", "--pack", fr.f.PackOf(archiveRepo, snap, fr.stage+"/c/cd/cd22"))
	if code != 0 || !strings.HasPrefix(fout, "Unable to load tree ") || !strings.HasSuffix(fout, snap+"\n[]\n") {
		t.Errorf("find without the root tree: exit %d, %q", code, fout)
	}
}
