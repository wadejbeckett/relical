package archive

import (
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"syscall"
	"testing"
	"time"

	"golang.org/x/sys/unix"
)

func newStage(t *testing.T) (*stage, string) {
	t.Helper()
	root := filepath.Join(t.TempDir(), ".relical-archive")
	s, err := openStage(root, aid1)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(s.close)
	return s, root
}

// The stage is made 0700 and refused when it is a symlink or open to
// others.
func TestStageDirectoryIsPrivate(t *testing.T) {
	s, root := newStage(t)
	for _, p := range []string{root, s.dir, s.path} {
		st, err := os.Lstat(p)
		if err != nil || !st.IsDir() || st.Mode().Perm() != 0o700 {
			t.Errorf("%s: %v %v", p, st.Mode(), err)
		}
	}
	other := filepath.Join(t.TempDir(), "elsewhere")
	os.Mkdir(other, 0o700)
	link := filepath.Join(t.TempDir(), ".relical-archive")
	if err := os.Symlink(other, link); err != nil {
		t.Fatal(err)
	}
	if _, err := openStage(link, aid1); err == nil {
		t.Error("a symlinked stage root was opened")
	}
	open := filepath.Join(t.TempDir(), ".open")
	os.Mkdir(open, 0o755)
	os.Chmod(open, 0o755)
	if _, err := openStage(open, aid1); err == nil || !strings.Contains(err.Error(), "0700") {
		t.Errorf("a stage root open to others: %v", err)
	}
	if _, err := openStage("relative/.stage", aid1); err == nil {
		t.Error("a relative stage root was opened")
	}
}

// A stage directory that belongs to another user than the one running
// Relical is refused (the stage root sits where the mail user can write).
func TestStageDirectoryOfAnotherOwnerIsRefused(t *testing.T) {
	root := filepath.Join(t.TempDir(), ".relical-archive")
	if err := os.MkdirAll(filepath.Join(root, aid1), 0o700); err != nil {
		t.Fatal(err)
	}
	stageOwner = func() int { return unix.Geteuid() + 1 }
	defer func() { stageOwner = unix.Geteuid }()
	if _, err := openStage(root, aid1); err == nil || !strings.Contains(err.Error(), "belongs to uid") {
		t.Errorf("a stage root of another owner: %v", err)
	}
	if _, err := openSpool(filepath.Join(t.TempDir(), "spool")); err == nil {
		t.Error("a spool directory of another owner was opened")
	}
}

// clean removes regular files and directories at any depth and the
// manifest spool, and stops at a symlink or a FIFO without following it.
func TestStageCleanRefusesSymlinksAndDevices(t *testing.T) {
	s, _ := newStage(t)
	outside := filepath.Join(t.TempDir(), "outside")
	os.Mkdir(outside, 0o700)
	os.WriteFile(filepath.Join(outside, "keep"), []byte("x"), 0o600)
	os.MkdirAll(filepath.Join(s.path, "c", "ab"), 0o700)
	os.WriteFile(filepath.Join(s.path, "c", "ab", "abcd"), []byte("x"), 0o600)
	os.WriteFile(filepath.Join(s.path, "manifest.jsonl"), []byte("x"), 0o600)
	os.WriteFile(s.spoolPath(), []byte("x"), 0o600)
	if err := s.clean(); err != nil {
		t.Fatal(err)
	}
	if got := stageFiles(s.path); len(got) != 0 {
		t.Errorf("left %v", got)
	}
	if _, err := os.Stat(s.spoolPath()); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("the spool is still there")
	}
	os.MkdirAll(filepath.Join(s.path, "c"), 0o700)
	if err := os.Symlink(outside, filepath.Join(s.path, "c", "ab")); err != nil {
		t.Fatal(err)
	}
	if err := s.clean(); err == nil || !strings.Contains(err.Error(), "neither a regular file nor a directory") {
		t.Errorf("a symlink: %v", err)
	}
	if _, err := os.Stat(filepath.Join(outside, "keep")); err != nil {
		t.Errorf("the clean-up followed the symlink: %v", err)
	}
	os.Remove(filepath.Join(s.path, "c", "ab"))
	if err := syscall.Mkfifo(filepath.Join(s.path, "fifo"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := s.clean(); err == nil {
		t.Error("a FIFO was not refused")
	}
}

// link links the descriptor under c/<h2>/<sha>, reports a second link of
// the same content as already there, and leaves no temporary name.
func TestStageLink(t *testing.T) {
	s, root := newStage(t)
	src := filepath.Join(filepath.Dir(root), "msg")
	os.WriteFile(src, []byte("body\n"), 0o600)
	fd, err := unix.Open(src, unix.O_RDONLY, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unix.Close(fd)
	sha := shaOf("body\n")
	if ok, err := s.link(fd, sha); !ok || err != nil {
		t.Fatalf("link: %v %v", ok, err)
	}
	if ok, err := s.link(fd, sha); ok || err != nil {
		t.Errorf("a second link: %v %v", ok, err)
	}
	if got := stageFiles(s.path); !reflect.DeepEqual(got, []string{"c/" + sha[:2] + "/" + sha}) {
		t.Errorf("stage %v", got)
	}
	var a, b syscall.Stat_t
	syscall.Stat(src, &a)
	syscall.Stat(filepath.Join(s.path, "c", sha[:2], sha), &b)
	if a.Ino != b.Ino {
		t.Error("the staged file is not a link of the source")
	}
	if _, err := s.link(fd, "not-a-sha"); err == nil {
		t.Error("a bad name was linked")
	}
	linkat = func(int, string, int, string, int) error { return unix.ENOSPC }
	defer func() { linkat = unix.Linkat }()
	if _, err := s.link(fd, shaOf("other")); !errors.Is(err, ErrStageFull) {
		t.Errorf("ENOSPC: %v", err)
	}
}

// Names carry a message GUID whole or before ":2,", never as a bare
// prefix; a GUID with two files is counted, and ,S= is read from the base.
func TestFolderScan(t *testing.T) {
	for name, want := range map[string]string{
		"1.M1P1.h,S=5:2,S": "1.M1P1.h,S=5", "1.M1P1.h": "1.M1P1.h", "1.M1P1.h:2,": "1.M1P1.h", "1.M1P1.hx:2,FS": "1.M1P1.hx",
	} {
		if got := baseOf(name); got != want {
			t.Errorf("baseOf(%q) = %q", name, got)
		}
	}
	if n, ok := sizeInName("1.M1P1.h,S=42,W=44"); !ok || n != 42 {
		t.Errorf("sizeInName %d %v", n, ok)
	}
	if _, ok := sizeInName("1.M1P1.h"); ok {
		t.Error("a size without ,S=")
	}
	dir := t.TempDir()
	for _, p := range []string{"cur/a:2,S", "new/a", "cur/b:2,", "cur/bc:2,", "new/.tmpfile"} {
		os.MkdirAll(filepath.Join(dir, filepath.Dir(p)), 0o700)
		os.WriteFile(filepath.Join(dir, p), []byte("12345"), 0o600)
	}
	fd, err := unix.Open(dir, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unix.Close(fd)
	ff, err := scanFolder(fd, map[string]bool{"a": true, "b": true, "missing": true})
	if err != nil {
		t.Fatal(err)
	}
	defer ff.close()
	if _, ok := ff.files["bc"]; ok || len(ff.files) != 2 {
		t.Errorf("the scan kept %v, not only the queued GUIDs", ff.files)
	}
	buf := make([]byte, 64)
	var ch *errChanged
	if _, err := openAndHash(ff, "a", "a", 5, buf, nil); !errors.As(err, &ch) {
		t.Errorf("a GUID with two files: %v", err)
	}
	h, err := openAndHash(ff, "b", "b", 5, buf, nil)
	if err != nil || h.sha != shaOf("12345") {
		t.Fatalf("b: %+v %v", h, err)
	}
	unix.Close(h.fd)
	if _, err := openAndHash(ff, "b", "b", 6, buf, nil); !errors.As(err, &ch) {
		t.Errorf("a size that disagrees with the listing: %v", err)
	}
	if _, err := openAndHash(ff, "missing", "missing", 5, buf, nil); !errors.As(err, &ch) {
		t.Errorf("a message with no file: %v", err)
	}
}

// openFolderDir walks below the Maildir without following a symlink.
func TestOpenFolderDirRefusesSymlinks(t *testing.T) {
	md := filepath.Join(t.TempDir(), "Maildir")
	os.MkdirAll(filepath.Join(md, ".Work", "cur"), 0o700)
	other := t.TempDir()
	os.Symlink(other, filepath.Join(md, ".Linked"))
	if fd, err := openFolderDir(md, filepath.Join(md, ".Work")); err != nil {
		t.Error(err)
	} else {
		unix.Close(fd)
	}
	if fd, err := openFolderDir(md, md); err != nil {
		t.Error(err)
	} else {
		unix.Close(fd)
	}
	if _, err := openFolderDir(md, filepath.Join(md, ".Linked")); err == nil {
		t.Error("a symlinked folder was opened")
	}
	if _, err := openFolderDir(md, filepath.Dir(md)); err == nil {
		t.Error("a directory above the Maildir was opened")
	}
}

// scanFolderOf scans the folder directory dir for the GUIDs want.
func scanFolderOf(t *testing.T, dir string, want ...string) *folderFiles {
	t.Helper()
	fd, err := unix.Open(dir, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unix.Close(fd)
	set := map[string]bool{}
	for _, g := range want {
		set[g] = true
	}
	ff, err := scanFolder(fd, set)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(ff.close)
	return ff
}

// A message file that is a symlink, a FIFO or a directory is left out as
// changed: nothing is read through it, and the open of a FIFO does not
// block.
func TestOpenAndHashRefusesWhatIsNotARegularFile(t *testing.T) {
	dir := t.TempDir()
	os.MkdirAll(filepath.Join(dir, "cur"), 0o700)
	secret := filepath.Join(t.TempDir(), "secret")
	os.WriteFile(secret, []byte("12345"), 0o600)
	if err := os.Symlink(secret, filepath.Join(dir, "cur", "link:2,S")); err != nil {
		t.Fatal(err)
	}
	if err := syscall.Mkfifo(filepath.Join(dir, "cur", "fifo:2,"), 0o600); err != nil {
		t.Fatal(err)
	}
	os.Mkdir(filepath.Join(dir, "cur", "dir:2,"), 0o700)
	ff := scanFolderOf(t, dir, "link", "fifo", "dir")
	buf := make([]byte, 64)
	// The FIFO is also tried as a message of 0 bytes: its size agrees then,
	// and a read of it ends at once.
	for _, c := range []struct {
		g    string
		size uint64
	}{{"link", 5}, {"fifo", 5}, {"fifo", 0}, {"dir", 5}} {
		g := c.g
		done := make(chan error, 1)
		go func() {
			h, err := openAndHash(ff, g, g, c.size, buf, nil)
			if err == nil {
				unix.Close(h.fd)
			}
			done <- err
		}()
		select {
		case err := <-done:
			var ch *errChanged
			if !errors.As(err, &ch) {
				t.Errorf("%s: %v", g, err)
			}
		case <-time.After(5 * time.Second):
			t.Fatalf("opening %s blocked", g)
		}
	}
}

// A file rewritten (same size, new mtime), truncated or grown between its
// open and the end of its read is left out as changed.
func TestOpenAndHashLeavesOutAFileChangedDuringTheRead(t *testing.T) {
	for name, change := range map[string]func(path string){
		"rewritten": func(p string) {
			os.WriteFile(p, []byte("54321"), 0o600)
			later := time.Now().Add(time.Hour)
			os.Chtimes(p, later, later)
		},
		"truncated": func(p string) { os.Truncate(p, 2) },
		"grown":     func(p string) { os.WriteFile(p, []byte("1234567"), 0o600) },
	} {
		dir := t.TempDir()
		os.MkdirAll(filepath.Join(dir, "cur"), 0o700)
		path := filepath.Join(dir, "cur", "m:2,S")
		os.WriteFile(path, []byte("12345"), 0o600)
		ff := scanFolderOf(t, dir, "m")
		hooks := &copyHooks{beforeRead: func(string) { change(path) }}
		h, err := openAndHash(ff, "m", "m", 5, make([]byte, 64), hooks)
		var ch *errChanged
		if !errors.As(err, &ch) {
			t.Errorf("%s: %+v %v", name, h, err)
		}
	}
}
