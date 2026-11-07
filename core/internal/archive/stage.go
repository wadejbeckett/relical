package archive

import (
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"path/filepath"
	"strconv"
	"strings"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// The stage of an archive (plan 3.2) is <stage root>/<aid>/stage: the one
// directory every snapshot of the archive backs up. It sits on the mail
// file system, so a staged content is a hard link of the live Maildir
// file and costs no space. Every operation on it goes through directory
// descriptors opened with O_NOFOLLOW, never through a path that a symlink
// could redirect, and the clean-up refuses anything but regular files and
// directories.

// linkat is unix.Linkat; tests replace it to make a link fail.
var linkat = unix.Linkat

// stageOwner is the uid every directory of the stage and the spool must
// belong to: the effective uid (root in production). Tests replace it.
var stageOwner = unix.Geteuid

// stageNames are the names inside <stage root>/<aid>.
const (
	stageSub  = "stage"
	spoolName = "manifest.spool"
)

// stage is an archive's open stage.
type stage struct {
	path string // <stage root>/<aid>/stage
	dir  string // <stage root>/<aid>
	fd   int    // the stage directory
	dfd  int    // <stage root>/<aid>
	cfd  int    // c/, or -1 until the first link
	h2   map[string]int
}

// privateDirFd opens name in parent (or the absolute path name when
// parent is -1), making it with mode 0700 when it is missing, and refuses
// a symlink, anything but a directory, and a directory open to others.
func privateDirFd(parent int, name string) (int, error) {
	mk := func() error {
		if parent < 0 {
			return unix.Mkdir(name, 0o700)
		}
		return unix.Mkdirat(parent, name, 0o700)
	}
	if err := mk(); err != nil && !errors.Is(err, unix.EEXIST) {
		return -1, fmt.Errorf("%s: %w", name, err)
	}
	flags := unix.O_RDONLY | unix.O_DIRECTORY | unix.O_NOFOLLOW | unix.O_CLOEXEC
	var fd int
	var err error
	if parent < 0 {
		fd, err = unix.Open(name, flags, 0)
	} else {
		fd, err = unix.Openat(parent, name, flags, 0)
	}
	if err != nil {
		return -1, fmt.Errorf("%s is not a directory Relical can open without following a symlink: %w", name, err)
	}
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		unix.Close(fd)
		return -1, err
	}
	if st.Mode&unix.S_IFMT != unix.S_IFDIR || st.Mode&0o077 != 0 {
		unix.Close(fd)
		return -1, fmt.Errorf("%s must be a directory with mode 0700", name)
	}
	if uid := stageOwner(); int(st.Uid) != uid {
		// A directory another user made (the stage root sits where the
		// mail user can write) could be swapped under the paths root
		// works below it by.
		unix.Close(fd)
		return -1, fmt.Errorf("%s belongs to uid %d, not to uid %d that runs Relical", name, st.Uid, uid)
	}
	return fd, nil
}

// openStage opens (making it when missing) the stage of archive aid under
// root, the configured archive.stage_dir.
func openStage(root, aid string) (*stage, error) {
	if !filepath.IsAbs(root) || filepath.Clean(root) != root || root == "/" {
		return nil, fmt.Errorf("the archive stage directory %q is not a clean absolute path", root)
	}
	rfd, err := privateDirFd(-1, root)
	if err != nil {
		return nil, fmt.Errorf("the archive stage: %w", err)
	}
	defer unix.Close(rfd)
	dfd, err := privateDirFd(rfd, aid)
	if err != nil {
		return nil, fmt.Errorf("the archive stage: %w", err)
	}
	fd, err := privateDirFd(dfd, stageSub)
	if err != nil {
		unix.Close(dfd)
		return nil, fmt.Errorf("the archive stage: %w", err)
	}
	dir := filepath.Join(root, aid)
	return &stage{path: filepath.Join(dir, stageSub), dir: dir, fd: fd, dfd: dfd, cfd: -1, h2: map[string]int{}}, nil
}

// ManifestPath is the stage's manifest.jsonl.
func (s *stage) manifestPath() string { return filepath.Join(s.path, manifest.ManifestName) }

// checkpointPath is the stage's checkpoint.jsonl.
func (s *stage) checkpointPath() string { return filepath.Join(s.path, manifest.CheckpointName) }

// spoolPath is where a batch's manifest is written while the batch is
// open: beside the stage (so the stage never holds a half manifest) and
// on its file system (so the manifest moves into it by a rename).
func (s *stage) spoolPath() string { return filepath.Join(s.dir, spoolName) }

func (s *stage) closeLinks() {
	for k, fd := range s.h2 {
		unix.Close(fd)
		delete(s.h2, k)
	}
	if s.cfd >= 0 {
		unix.Close(s.cfd)
		s.cfd = -1
	}
}

func (s *stage) close() {
	s.closeLinks()
	unix.Close(s.fd)
	unix.Close(s.dfd)
}

// clean empties the stage and removes a manifest spool left beside it.
// It walks by descriptor: regular files are unlinked, directories
// emptied and removed; a symlink, a device or anything else stops it
// with an error, so nothing is ever followed out of the stage.
func (s *stage) clean() error {
	s.closeLinks()
	if err := emptyDir(s.fd, s.path); err != nil {
		return err
	}
	if err := unix.Unlinkat(s.dfd, spoolName, 0); err != nil && !errors.Is(err, unix.ENOENT) {
		return fmt.Errorf("the archive stage: %s: %w", s.spoolPath(), err)
	}
	return nil
}

// dirNames lists the entries of the directory fd (without . and ..).
func dirNames(fd int) ([]string, error) {
	var names []string
	err := eachDirName(fd, func(name string) { names = append(names, name) })
	return names, err
}

// eachDirName calls fn with each entry of the directory fd (without . and
// ..), one getdents buffer at a time, so a directory of any size costs
// one buffer.
func eachDirName(fd int, fn func(name string)) error {
	if _, err := unix.Seek(fd, 0, io.SeekStart); err != nil {
		return err
	}
	buf := make([]byte, 32<<10)
	var names []string
	for {
		n, err := unix.Getdents(fd, buf)
		if errors.Is(err, unix.EINTR) {
			continue
		}
		if err != nil {
			return err
		}
		if n <= 0 {
			return nil
		}
		_, _, names = unix.ParseDirent(buf[:n], -1, names[:0])
		for _, name := range names {
			fn(name)
		}
	}
}

// emptyDir removes everything inside the directory fd (path names it in
// errors).
func emptyDir(fd int, path string) error {
	names, err := dirNames(fd)
	if err != nil {
		return fmt.Errorf("the archive stage: %s: %w", path, err)
	}
	for _, name := range names {
		var st unix.Stat_t
		if err := unix.Fstatat(fd, name, &st, unix.AT_SYMLINK_NOFOLLOW); err != nil {
			if errors.Is(err, unix.ENOENT) {
				continue
			}
			return fmt.Errorf("the archive stage: %s: %w", filepath.Join(path, name), err)
		}
		switch st.Mode & unix.S_IFMT {
		case unix.S_IFREG:
			if err := unix.Unlinkat(fd, name, 0); err != nil && !errors.Is(err, unix.ENOENT) {
				return fmt.Errorf("the archive stage: %s: %w", filepath.Join(path, name), err)
			}
		case unix.S_IFDIR:
			sub, err := unix.Openat(fd, name, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
			if err != nil {
				return fmt.Errorf("the archive stage: %s: %w", filepath.Join(path, name), err)
			}
			err = emptyDir(sub, filepath.Join(path, name))
			unix.Close(sub)
			if err != nil {
				return err
			}
			if err := unix.Unlinkat(fd, name, unix.AT_REMOVEDIR); err != nil && !errors.Is(err, unix.ENOENT) {
				return fmt.Errorf("the archive stage: %s: %w", filepath.Join(path, name), err)
			}
		default:
			return fmt.Errorf("the archive stage holds %s, which is neither a regular file nor a directory; it was not followed or removed, and nothing is archived until an administrator removes it",
				filepath.Join(path, name))
		}
	}
	return nil
}

// ErrCrossDevice is a link refused because the stage is on another file
// system than the Maildir (EXDEV). There is no copy fallback.
var ErrCrossDevice = errors.New("the archive stage is on another file system than the Maildir, so its files cannot be hard-linked; set archive.stage_dir on the mail file system")

// ErrStageFull is a link refused for want of space or inodes on the mail
// file system (ENOSPC, EDQUOT).
var ErrStageFull = errors.New("the mail file system has no room for another link in the archive stage")

func (s *stage) h2fd(h2 string) (int, error) {
	if fd, ok := s.h2[h2]; ok {
		return fd, nil
	}
	if s.cfd < 0 {
		fd, err := privateDirFd(s.fd, "c")
		if err != nil {
			return -1, err
		}
		s.cfd = fd
	}
	fd, err := privateDirFd(s.cfd, h2)
	if err != nil {
		return -1, err
	}
	s.h2[h2] = fd
	return fd, nil
}

// link links the open file fd into the stage as c/<h2>/<sha>: the
// descriptor itself through /proc/self/fd, so the staged inode is exactly
// the one that was hashed, whatever happened to the file's name since. It
// reports false when the name is already there (the same content, staged
// earlier in the batch), and an errChanged when the file was removed
// after it was opened. The staged link is never written to.
func (s *stage) link(fd int, sha string) (bool, error) {
	if !manifest.ValidSHA(sha) {
		return false, fmt.Errorf("content name %q", sha)
	}
	dir, err := s.h2fd(sha[:2])
	if err != nil {
		return false, err
	}
	tmp := "." + sha + ".tmp"
	src := "/proc/self/fd/" + strconv.Itoa(fd)
	for try := 0; ; try++ {
		err = linkat(unix.AT_FDCWD, src, dir, tmp, unix.AT_SYMLINK_FOLLOW)
		if errors.Is(err, unix.EEXIST) && try == 0 {
			if uerr := unix.Unlinkat(dir, tmp, 0); uerr != nil && !errors.Is(uerr, unix.ENOENT) {
				return false, uerr
			}
			continue
		}
		break
	}
	switch {
	case err == nil:
	case errors.Is(err, unix.EXDEV):
		return false, ErrCrossDevice
	case errors.Is(err, unix.ENOSPC), errors.Is(err, unix.EDQUOT):
		return false, ErrStageFull
	case errors.Is(err, unix.ENOENT):
		// The hashed inode has no name left (expunged since it was
		// opened): the next run lists the folder again.
		return false, changed("content %s was removed after it was hashed", sha)
	default:
		return false, fmt.Errorf("linking content %s into the archive stage: %w", sha, err)
	}
	err = unix.Renameat2(dir, tmp, dir, sha, unix.RENAME_NOREPLACE)
	if errors.Is(err, unix.EINVAL) || errors.Is(err, unix.ENOSYS) {
		var st unix.Stat_t
		if serr := unix.Fstatat(dir, sha, &st, unix.AT_SYMLINK_NOFOLLOW); serr == nil {
			err = unix.EEXIST
		} else {
			err = unix.Renameat(dir, tmp, dir, sha)
		}
	}
	if errors.Is(err, unix.EEXIST) {
		return false, unix.Unlinkat(dir, tmp, 0)
	}
	if err != nil {
		unix.Unlinkat(dir, tmp, 0)
		return false, fmt.Errorf("naming content %s in the archive stage: %w", sha, err)
	}
	return true, nil
}

// syncStage fsyncs the stage directory.
func (s *stage) sync() error { return unix.Fsync(s.fd) }

// openDirAt opens the directory name in parent without following a
// symlink.
func openDirAt(parent int, name string) (int, error) {
	return unix.Openat(parent, name, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
}

// openFolderDir opens folder, a directory below maildir (or maildir
// itself), component by component without following a symlink.
func openFolderDir(maildir, folder string) (int, error) {
	rel, err := filepath.Rel(maildir, folder)
	if err != nil || rel == ".." || strings.HasPrefix(rel, "../") || filepath.IsAbs(rel) {
		return -1, fmt.Errorf("folder directory %s is not below the Maildir %s", folder, maildir)
	}
	fd, err := unix.Open(maildir, unix.O_RDONLY|unix.O_DIRECTORY|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		return -1, fmt.Errorf("the Maildir %s: %w", maildir, err)
	}
	if rel == "." {
		return fd, nil
	}
	for _, c := range strings.Split(rel, "/") {
		next, err := openDirAt(fd, c)
		unix.Close(fd)
		if err != nil {
			return -1, fmt.Errorf("folder directory %s: %w", folder, err)
		}
		fd = next
	}
	return fd, nil
}

// msgFile is where a message's file was found in a folder: in cur/ (0)
// or new/ (1), its name, and how many names carry its storage id.
type msgFile struct {
	sub   uint8
	name  string
	count int
}

// baseOf is the base name of a Maildir file name: the whole name, or what
// comes before ":2," (plan 5.1 step 7; never a bare prefix). It is the
// storage id Dovecot's fetch answers for the message; the message GUID
// equals it only until Dovecot copies, moves or imports the message
// (C18).
func baseOf(name string) string {
	if i := strings.Index(name, ":2,"); i >= 0 {
		return name[:i]
	}
	return name
}

// folderFiles are the message files of one folder, by storage id.
type folderFiles struct {
	fds   [2]int // cur/, new/; -1 when missing
	files map[string]msgFile
}

func (f *folderFiles) close() {
	for _, fd := range f.fds {
		if fd >= 0 {
			unix.Close(fd)
		}
	}
}

// scanFolder reads the names in cur/ and new/ of the folder directory fd
// (streaming getdents) and keeps, for each storage id in want (the
// folder's queue), the one name that carries it, counting matches so that
// a storage id with two files is left out. Names of messages not queued are
// never held, so a folder of a million messages with one new one costs
// one entry.
func scanFolder(fd int, want map[string]bool) (*folderFiles, error) {
	ff := &folderFiles{fds: [2]int{-1, -1}, files: map[string]msgFile{}}
	for i, sub := range []string{"cur", "new"} {
		sfd, err := openDirAt(fd, sub)
		if errors.Is(err, unix.ENOENT) {
			continue
		}
		if err != nil {
			ff.close()
			return nil, fmt.Errorf("%s/: %w", sub, err)
		}
		ff.fds[i] = sfd
		if err := eachDirName(sfd, func(n string) {
			if strings.HasPrefix(n, ".") {
				return
			}
			b := baseOf(n)
			if !want[b] {
				return
			}
			e := ff.files[b]
			e.count++
			if e.count == 1 {
				e.sub, e.name = uint8(i), n
			}
			ff.files[b] = e
		}); err != nil {
			ff.close()
			return nil, fmt.Errorf("%s/: %w", sub, err)
		}
	}
	return ff, nil
}

// sizeInName is the ,S=<size> value of a Maildir base name, if any.
func sizeInName(base string) (uint64, bool) {
	for _, part := range strings.Split(base, ",")[1:] {
		if v, ok := strings.CutPrefix(part, "S="); ok {
			n, err := strconv.ParseUint(v, 10, 64)
			return n, err == nil
		}
	}
	return 0, false
}

// errChanged is a message left out of this run because its file is not
// the one the listing described any more (renamed, removed, rewritten,
// two files with one GUID, a size that does not agree).
type errChanged struct{ why string }

func (e *errChanged) Error() string { return "changed during the run: " + e.why }

func changed(format string, a ...any) error { return &errChanged{why: fmt.Sprintf(format, a...)} }

// hashed is a message file opened and hashed.
type hashed struct {
	fd   int
	sha  string
	size uint64
}

// openAndHash finds the file of the message with GUID guid by its storage
// id sid (the file's base name) in ff, opens it
// (O_NOFOLLOW, O_NOATIME, and O_NONBLOCK so that a FIFO never blocks the
// open), checks it is a regular file of size (and of its ,S= value when
// present), streams it through SHA-256 (with buf) and checks that its size
// and mtime did not change meanwhile. The caller closes fd. The hooks of
// h (tests; h may be nil) run before the read (beforeRead) and between the
// hash and the return (afterHash).
func openAndHash(ff *folderFiles, sid, guid string, size uint64, buf []byte, h *copyHooks) (*hashed, error) {
	e, ok := ff.files[sid]
	if !ok {
		return nil, changed("no file %s of message %s in cur/ or new/", sid, guid)
	}
	if e.count != 1 {
		return nil, changed("%d files carry message %s (%s)", e.count, guid, sid)
	}
	dir := ff.fds[e.sub]
	flags := unix.O_RDONLY | unix.O_NOFOLLOW | unix.O_NONBLOCK | unix.O_CLOEXEC
	fd, err := unix.Openat(dir, e.name, flags|unix.O_NOATIME, 0)
	if errors.Is(err, unix.EPERM) {
		// O_NOATIME needs the file's owner or CAP_FOWNER.
		fd, err = unix.Openat(dir, e.name, flags, 0)
	}
	if errors.Is(err, unix.ENOENT) {
		return nil, changed("message %s was renamed or removed before it was opened", guid)
	}
	if errors.Is(err, unix.ELOOP) {
		return nil, changed("the file of message %s is a symlink", guid)
	}
	if err != nil {
		return nil, fmt.Errorf("opening message %s: %w", guid, err)
	}
	ok = false
	defer func() {
		if !ok {
			unix.Close(fd)
		}
	}()
	var st unix.Stat_t
	if err := unix.Fstat(fd, &st); err != nil {
		return nil, err
	}
	if st.Mode&unix.S_IFMT != unix.S_IFREG {
		return nil, changed("message %s is not a regular file", guid)
	}
	if uint64(st.Size) != size {
		return nil, changed("message %s is %d bytes, the listing said %d", guid, st.Size, size)
	}
	if s, has := sizeInName(sid); has && s != size {
		return nil, changed("message %s is %d bytes, its name says %d", guid, size, s)
	}
	if h != nil && h.beforeRead != nil {
		h.beforeRead(e.name)
	}
	sh := sha256.New()
	n, err := io.CopyBuffer(sh, &fdReader{fd: fd}, buf)
	if err != nil {
		return nil, fmt.Errorf("reading message %s: %w", guid, err)
	}
	var st2 unix.Stat_t
	if err := unix.Fstat(fd, &st2); err != nil {
		return nil, err
	}
	if uint64(n) != size || st2.Size != st.Size || st2.Mtim != st.Mtim {
		return nil, changed("message %s changed while it was read", guid)
	}
	sha := hex.EncodeToString(sh.Sum(nil))
	if h != nil && h.afterHash != nil {
		h.afterHash(e.name)
	}
	ok = true
	return &hashed{fd: fd, sha: sha, size: size}, nil
}

// fdReader reads a raw descriptor without taking ownership of it.
type fdReader struct{ fd int }

func (r *fdReader) Read(p []byte) (int, error) {
	for {
		n, err := unix.Read(r.fd, p)
		if errors.Is(err, unix.EINTR) {
			continue
		}
		if err != nil {
			return 0, err
		}
		if n == 0 {
			return 0, io.EOF
		}
		return n, nil
	}
}
