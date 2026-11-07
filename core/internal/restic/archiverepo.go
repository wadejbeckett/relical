package restic

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

// ArchiveRepo is an archive repository (plan 3.1): the only way the
// archive pipelines reach restic. It is built only from an archive
// destination.Target, and it has no Forget or Prune method, so no code
// that holds one can thin or prune an archive (plan 5.7). Its runner is
// unexported, so the generic Runner, which can, is never reachable
// through it. It has no read of a snapshot's trees or contents either:
// those exist only on the ReadBack it opens.
type ArchiveRepo struct {
	r   Runner
	aid string
}

// ArchiveSettings are what an ArchiveRepo needs beyond its Target: the
// restic binary, the archive's key, the host name its backups are
// recorded under (the server_id), restic's cache and temporary
// directories (the temporary directory, which must exist, also holds
// every ReadBack's cache), and the upload limit and priority of the
// configuration.
// Env is added to the target's environment (tests pass their FAKE_*
// variables there).
type ArchiveSettings struct {
	Bin            string
	PasswordFile   string
	Host           string
	CacheDir       string
	TmpDir         string
	LimitUploadKiB int
	LowPriority    bool
	Env            map[string]string
}

// archiveRetriesLock are the --retry-lock values of the archive's
// commands (plan section 5): 30 minutes for the commands of a run, a
// restore and the check and repair an administrator starts, so a weekly
// archive check does not fail them; 2 minutes for the reads. init and
// unlock take no lock and get none.
var archiveRetriesLock = map[string]string{
	"backup": RetryLock, "restore": RetryLock, "check": RetryLock, "repair": RetryLock,
	"snapshots": ReadRetryLock, "dump": ReadRetryLock, "cat": ReadRetryLock, "find": ReadRetryLock,
	"stats": ReadRetryLock, "ls": ReadRetryLock, "list": ReadRetryLock,
}

// archiveRepoRE is the end of every archive repository: /_archive/<aid>.
var archiveRepoRE = regexp.MustCompile(`/_archive/(a[0-9a-f]{16})$`)

// NewArchiveRepo returns the archive repository of t, which must be an
// archive target (its repository ends in /_archive/<archive id>, which
// no backup repository can, contract 4.1). A guarded target (a client's
// destination) is refused: this build has no egress guard.
func NewArchiveRepo(t destination.Target, s ArchiveSettings) (ArchiveRepo, error) {
	m := archiveRepoRE.FindStringSubmatch(t.Repository)
	if m == nil || !config.ValidArchiveID(m[1]) {
		return ArchiveRepo{}, fmt.Errorf("repository %q is not an archive repository (it must end in /_archive/<archive id>)", t.Repository)
	}
	if t.Guarded {
		return ArchiveRepo{}, errors.New("the archive's destination needs the egress guard, which this build does not have")
	}
	for name, v := range map[string]string{"restic binary": s.Bin, "password file": s.PasswordFile, "host": s.Host,
		"cache directory": s.CacheDir, "temporary directory": s.TmpDir} {
		if v == "" {
			return ArchiveRepo{}, fmt.Errorf("an archive repository needs a %s", name)
		}
	}
	if err := checkDir("the temporary directory", s.TmpDir); err != nil {
		return ArchiveRepo{}, err
	}
	env := map[string]string{}
	for _, m := range []map[string]string{t.Env, s.Env} {
		for k, v := range m {
			if config.ReservedEnv(k) {
				return ArchiveRepo{}, fmt.Errorf("an archive repository's environment must not set %s", k)
			}
			env[k] = v
		}
	}
	return ArchiveRepo{r: Runner{
		Bin: s.Bin, Repository: t.Repository, PasswordFile: s.PasswordFile, Host: s.Host,
		CacheDir: s.CacheDir, TmpDir: s.TmpDir, Env: env, LimitUploadKiB: s.LimitUploadKiB,
		LowPriority: s.LowPriority, SftpArgs: t.SftpArgs, Options: append([]string(nil), t.Options...),
		retryLocks: archiveRetriesLock,
	}, aid: m[1]}, nil
}

// ReadBack reads an archive's snapshots (their trees and contents)
// through a restic cache of its own: a new, empty directory that no
// earlier command filled. restic reads snapshot files and tree packs from
// its cache when it has them, so through the archive's own cache, which
// the backups wrote, a snapshot file or tree pack damaged or missing at
// the destination would stay hidden and a read-back would still succeed.
// Every read that proves what the destination holds now (the copy-time
// confirmation, plan 5.2; the removal's R5, plan 5.3; the restores and
// the repair's "lost" proof, plans 5.5 and 5.7) therefore runs through a
// ReadBack, and these reads exist on no other type. One job opens one
// ReadBack and closes it when done, so it downloads the index once for
// all its reads.
type ReadBack struct {
	r    Runner
	lock *os.File // flocked while the ReadBack is open; nil once closed
	dir  string
}

// readBackLockName is the file in a ReadBack's cache that its flock holds
// while it is open: a cache whose lock nobody holds was left by a job
// that died, and the archive's next ReadBack removes it.
const readBackLockName = "relical-read-back.lock"

// ReadBack opens a read-back of the archive with a fresh cache, a new
// directory fresh-cache-<archive id>-* below the temporary directory.
// It first removes every such directory of this archive that no open
// ReadBack holds (a job killed during a read-back leaves its cache
// behind: it holds the index and every tree pack it read). It takes
// fresh-cache-<archive id>.lock there while it sweeps and creates, so a
// cache is never swept between its creation and its lock. Several
// ReadBacks of one archive may be open at once (a restore beside a
// removal); each has its own cache.
func (a ArchiveRepo) ReadBack() (*ReadBack, error) {
	tmp, prefix := a.r.TmpDir, "fresh-cache-"+a.aid
	guard, err := os.OpenFile(filepath.Join(tmp, prefix+".lock"), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return nil, fmt.Errorf("a read-back's cache: %w", err)
	}
	defer guard.Close()
	if err := syscall.Flock(int(guard.Fd()), syscall.LOCK_EX); err != nil {
		return nil, fmt.Errorf("a read-back's cache: %w", err)
	}
	if err := sweepReadBackCaches(tmp, prefix+"-"); err != nil {
		return nil, fmt.Errorf("a read-back's cache: removing a stale one: %w", err)
	}
	dir, err := os.MkdirTemp(tmp, prefix+"-")
	if err != nil {
		return nil, fmt.Errorf("a read-back's cache: %w", err)
	}
	lock, err := os.OpenFile(filepath.Join(dir, readBackLockName), os.O_RDWR|os.O_CREATE|os.O_EXCL, 0o600)
	if err == nil {
		if err = syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
			lock.Close()
		}
	}
	if err != nil {
		os.RemoveAll(dir)
		return nil, fmt.Errorf("a read-back's cache: %w", err)
	}
	b := &ReadBack{r: a.r, lock: lock, dir: dir}
	b.r.CacheDir = dir
	return b, nil
}

// sweepReadBackCaches removes every directory prefix* in tmp whose lock
// no open ReadBack holds, or which has no lock (its job died before it
// made one: the caller holds the guard, so none is being made now).
func sweepReadBackCaches(tmp, prefix string) error {
	entries, err := os.ReadDir(tmp)
	if err != nil {
		return err
	}
	for _, e := range entries {
		if !e.IsDir() || !strings.HasPrefix(e.Name(), prefix) {
			continue
		}
		dir := filepath.Join(tmp, e.Name())
		f, err := os.OpenFile(filepath.Join(dir, readBackLockName), os.O_RDWR, 0)
		switch {
		case errors.Is(err, fs.ErrNotExist):
		case err != nil:
			return err
		default:
			err = syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
			if errors.Is(err, syscall.EWOULDBLOCK) {
				f.Close()
				continue // an open ReadBack's
			}
			if err != nil {
				f.Close()
				return err
			}
		}
		err = os.RemoveAll(dir)
		if f != nil {
			f.Close()
		}
		if err != nil {
			return err
		}
	}
	return nil
}

// Close removes the read-back's cache. A closed ReadBack runs nothing.
func (b *ReadBack) Close() error {
	if b.lock == nil {
		return nil
	}
	err := os.RemoveAll(b.dir)
	if cerr := b.lock.Close(); err == nil {
		err = cerr
	}
	b.lock = nil
	return err
}

// runner returns the read-back's runner, or an error once it is closed.
func (b *ReadBack) runner() (Runner, error) {
	if b == nil || b.lock == nil {
		return Runner{}, errors.New("the archive's read-back is closed")
	}
	return b.r, nil
}

// forgetGuard makes the compiler refuse a Forget or Prune method on
// ArchiveRepo: both are embedded at the same depth in noForget, so such a
// method would make the selectors below ambiguous.
type forgetGuard struct{}

func (forgetGuard) Forget() {}
func (forgetGuard) Prune()  {}

type noForget struct {
	ArchiveRepo
	forgetGuard
}

var (
	_ = noForget{}.Forget
	_ = noForget{}.Prune
	_ = (&noForget{}).Forget
	_ = (&noForget{}).Prune
)

var hex64RE = regexp.MustCompile(`^[0-9a-f]{64}$`)

func checkID(what, id string) error {
	if !hex64RE.MatchString(id) {
		return fmt.Errorf("%s %q is not a full restic id (64 lower-case hex digits)", what, id)
	}
	return nil
}

// checkDir refuses anything but a clean absolute path below /.
func checkDir(what, p string) error {
	if !config.CleanAbs(p) || p == "/" {
		return fmt.Errorf("%s %q must be a clean absolute path below /", what, p)
	}
	return nil
}

// subfolder is restic's <snapshot>:<path without leading slash> form.
func subfolder(snapshot, dir string) string {
	return snapshot + ":" + strings.TrimPrefix(dir, "/")
}

// runOut runs args and returns stdout and stderr whatever the exit.
func (r Runner) runOut(ctx context.Context, args ...string) (stdout, stderr []byte, err error) {
	cmd := r.command(ctx, args...)
	var o, e bytes.Buffer
	cmd.Stdout, cmd.Stderr = &o, &e
	if err := cmd.Run(); err != nil {
		return o.Bytes(), e.Bytes(), r.exitError(ctx, args[0], err, e.String())
	}
	return o.Bytes(), e.Bytes(), nil
}

// Exists reports whether the repository exists; a wrong key is an error,
// never "does not exist" (Runner.Exists).
func (a ArchiveRepo) Exists(ctx context.Context) (bool, error) { return a.r.Exists(ctx) }

// Init creates the repository (version 2).
func (a ArchiveRepo) Init(ctx context.Context) error { return a.r.Init(ctx) }

// RemoveCache removes restic's cache of the repository whose config id is
// id (the directory <cache>/<id>) from the archive's cache directory:
// what a purge leaves on this server of a repository it deleted.
func (a ArchiveRepo) RemoveCache(id string) error {
	if err := checkID("the repository id", id); err != nil {
		return err
	}
	return os.RemoveAll(filepath.Join(a.r.CacheDir, id))
}

// Unlock removes stale locks only, never --remove-all.
func (a ArchiveRepo) Unlock(ctx context.Context) error { return a.r.Unlock(ctx) }

// ConfigID returns the repository's config id (restic cat config), which
// identifies the repository: a different id means it was replaced.
// restic's exit code stays in the error (10: no repository; 12: the key
// does not open it).
func (a ArchiveRepo) ConfigID(ctx context.Context) (string, error) {
	out, err := a.r.run(ctx, "cat", "config")
	if err != nil {
		return "", err
	}
	var c struct {
		ID string `json:"id"`
	}
	if err := json.Unmarshal(out, &c); err != nil {
		return "", fmt.Errorf("restic cat config: %w", err)
	}
	if err := checkID("restic cat config: the id", c.ID); err != nil {
		return "", err
	}
	return c.ID, nil
}

// BackupError is one item restic could not read during a backup (a
// --json message of type error).
type BackupError struct {
	Item    string
	Message string
}

// ArchiveBackup is the outcome of a backup that saved a snapshot. Partial
// is set for restic's exit 3: the snapshot exists, but restic could not
// read the items in Errors.
type ArchiveBackup struct {
	Summary BackupSummary
	Partial bool
	Errors  []BackupError
}

// tagRE is one tag: restic splits --tag on commas, and a tag never starts
// with "-".
var tagRE = regexp.MustCompile(`^[A-Za-z0-9_.:+=@][A-Za-z0-9_.:+=@-]*$`)

// BackupDir backs up dir (the archive's stage) as one snapshot tagged
// archive (always, first) and tags, recorded under the settings' host.
// Exit 0 and exit 3 with a summary are results; exit 3 returns the
// unreadable items as data. Anything else is an error with no result: any
// other exit, no summary with a snapshot id, or a dry-run summary (whose
// snapshot id restic never saved).
func (a ArchiveRepo) BackupDir(ctx context.Context, dir string, tags []string) (ArchiveBackup, error) {
	if err := checkDir("the directory to back up", dir); err != nil {
		return ArchiveBackup{}, err
	}
	args := []string{"backup", "--json", "--host", a.r.Host, "--one-file-system", "--tag", ArchiveTag}
	for _, t := range tags {
		if !tagRE.MatchString(t) {
			return ArchiveBackup{}, fmt.Errorf("tag %q is not one restic tag", t)
		}
		if t != ArchiveTag {
			args = append(args, "--tag", t)
		}
	}
	args = append(args, dir)
	out, stderr, err := a.r.runOut(ctx, args...)
	partial := false
	if err != nil {
		if ExitCode(err) != ExitPartial {
			return ArchiveBackup{}, err
		}
		partial = true
	}
	sum, perr := parseSummary(out)
	if perr != nil {
		if err != nil {
			return ArchiveBackup{}, fmt.Errorf("%v (%v)", err, perr)
		}
		return ArchiveBackup{}, perr
	}
	if sum.DryRun {
		return ArchiveBackup{}, errors.New("restic backup: the summary is a dry run's, so no snapshot was saved")
	}
	res := ArchiveBackup{Summary: sum, Partial: partial}
	if partial {
		res.Errors = backupErrors(append(append([]byte{}, stderr...), out...))
	}
	return res, nil
}

// backupErrors returns the error messages of restic backup --json (on
// stderr in restic 0.19).
func backupErrors(b []byte) []BackupError {
	var out []BackupError
	sc := bufio.NewScanner(bytes.NewReader(b))
	sc.Buffer(make([]byte, 0, 64*1024), 16*1024*1024)
	for sc.Scan() {
		var m struct {
			MessageType string `json:"message_type"`
			Error       struct {
				Message string `json:"message"`
			} `json:"error"`
			Item string `json:"item"`
		}
		if json.Unmarshal(sc.Bytes(), &m) != nil || m.MessageType != "error" {
			continue
		}
		out = append(out, BackupError{Item: m.Item, Message: m.Error.Message})
	}
	return out
}

// DumpTar streams the directory dir of snapshot as a tar archive to w
// (restic dump --archive tar <snapshot>:<dir> /), its entries relative to
// dir.
func (b *ReadBack) DumpTar(ctx context.Context, snapshot, dir string, w io.Writer) error {
	r, err := b.runner()
	if err != nil {
		return err
	}
	if err := checkID("snapshot", snapshot); err != nil {
		return err
	}
	if err := checkDir("the directory to dump", dir); err != nil {
		return err
	}
	cmd := r.command(ctx, "dump", "--archive", "tar", subfolder(snapshot, dir), "/")
	var stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = w, &stderr
	if err := cmd.Run(); err != nil {
		return r.exitError(ctx, "dump", err, stderr.String())
	}
	return nil
}

// DumpFile streams the file path of snapshot to w (restic dump <snapshot>
// <path>), such as a batch's manifest, without the rest of the snapshot.
func (b *ReadBack) DumpFile(ctx context.Context, snapshot, path string, w io.Writer) error {
	r, err := b.runner()
	if err != nil {
		return err
	}
	if err := checkID("snapshot", snapshot); err != nil {
		return err
	}
	if err := checkDir("the file to dump", path); err != nil {
		return err
	}
	cmd := r.command(ctx, "dump", snapshot, path)
	var stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = w, &stderr
	if err := cmd.Run(); err != nil {
		return r.exitError(ctx, "dump", err, stderr.String())
	}
	return nil
}

// IncludeRestore says what a RestoreInclude brought back: Requested
// distinct contents, those whose file arrived (Found) and those whose file
// did not (Missing), both in the order asked, and every other file below
// the target (Extra, relative paths, sorted).
type IncludeRestore struct {
	Requested int
	Found     []string
	Missing   []string
	Extra     []string
}

// contentPath is a content's path relative to the stage: c/<h2>/<sha>.
func contentPath(sha string) string { return "c/" + sha[:2] + "/" + sha }

// RestoreInclude restores the contents shas (SHA-256, 64 lower-case hex)
// of the stage dir of snapshot into target (restic restore
// <snapshot>:<dir> --target T --include-file F), and counts the regular
// files that arrived against those asked for. The include lines are
// /c/<h2>/<sha>, relative to the restored subfolder (plan 3.2: a line
// with the stage's own path matches nothing, and restic still exits 0).
// target must not exist, or be an empty directory, so everything found
// there came from this restore. A file that did not arrive is reported,
// never taken alone as proof that the snapshot lacks it. It runs through
// the ReadBack's fresh cache, so what it restores proves what the
// destination holds now (the removal's R5 reads back only this way).
//
// restic restores what it can read and exits 1 ("There were N errors")
// when some files could not be read (a damaged blob): then, and only
// then (restic's fatal errors exit 1 too), the counts
// are filled all the same and the error is returned beside them, so a
// caller can keep what did arrive (an archive restore, plan 5.5 step 4)
// or, as every read-back that proves something must, take the error
// alone. Any other failure returns no counts.
func (b *ReadBack) RestoreInclude(ctx context.Context, snapshot, dir, target string, shas []string) (IncludeRestore, error) {
	r, err := b.runner()
	if err != nil {
		return IncludeRestore{}, err
	}
	if err := checkID("snapshot", snapshot); err != nil {
		return IncludeRestore{}, err
	}
	if err := checkDir("the directory to restore from", dir); err != nil {
		return IncludeRestore{}, err
	}
	if err := checkDir("the restore target", target); err != nil {
		return IncludeRestore{}, err
	}
	var want []string
	seen := map[string]bool{}
	for _, s := range shas {
		if err := checkID("content", s); err != nil {
			return IncludeRestore{}, err
		}
		if !seen[s] {
			seen[s] = true
			want = append(want, s)
		}
	}
	if len(want) == 0 {
		return IncludeRestore{}, errors.New("restic restore: no content to restore")
	}
	switch entries, err := os.ReadDir(target); {
	case errors.Is(err, fs.ErrNotExist):
	case err != nil:
		return IncludeRestore{}, err
	case len(entries) > 0:
		return IncludeRestore{}, fmt.Errorf("the restore target %s is not empty", target)
	}

	f, err := os.CreateTemp(filepath.Dir(target), ".include-*")
	if err != nil {
		return IncludeRestore{}, err
	}
	defer os.Remove(f.Name())
	var lines strings.Builder
	for _, s := range want {
		lines.WriteString("/" + GlobEscape(contentPath(s)) + "\n")
	}
	if _, err := f.WriteString(lines.String()); err != nil {
		f.Close()
		return IncludeRestore{}, err
	}
	if err := f.Close(); err != nil {
		return IncludeRestore{}, err
	}
	_, runErr := r.run(ctx, "restore", subfolder(snapshot, dir), "--target", target, "--include-file", f.Name())
	if runErr != nil && !partialRestore(runErr) {
		return IncludeRestore{}, runErr
	}

	res := IncludeRestore{Requested: len(want)}
	arrived := map[string]bool{}
	err = filepath.WalkDir(target, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			if p == target && errors.Is(err, fs.ErrNotExist) {
				return filepath.SkipDir
			}
			return err
		}
		if d.IsDir() {
			return nil
		}
		rel, err := filepath.Rel(target, p)
		if err != nil {
			return err
		}
		if base := filepath.Base(rel); d.Type().IsRegular() && seen[base] && rel == contentPath(base) {
			arrived[base] = true
			return nil
		}
		res.Extra = append(res.Extra, rel)
		return nil
	})
	if err != nil {
		return IncludeRestore{}, err
	}
	for _, s := range want {
		if arrived[s] {
			res.Found = append(res.Found, s)
		} else {
			res.Missing = append(res.Missing, s)
		}
	}
	sort.Strings(res.Extra)
	return res, runErr
}

// partialRestore reports whether err is a restore that ran to its end
// and could not read some files: exit 1, not cancelled, ending with
// restic's "Fatal: There were N errors". Restic exits 1 for fatal errors
// too (a snapshot it cannot find or load, a subfolder the snapshot lacks:
// checked with restic 0.19.1); those read no file, so they are no partial
// restore.
func partialRestore(err error) bool {
	var ee *ExitError
	return errors.As(err, &ee) && ee.Code == 1 && ee.Cancelled == nil && restoreErrorsRE.MatchString(ee.Stderr)
}

// restoreErrorsRE is the last line of a restore that skipped files it
// could not read.
var restoreErrorsRE = regexp.MustCompile(`(?m)^Fatal: There were [0-9]+ errors\s*$`)

// ListSnapshotFiles returns the names of the snapshot files at the
// backend (restic list snapshots), none of them loaded, so a file restic
// cannot read is still named.
func (a ArchiveRepo) ListSnapshotFiles(ctx context.Context) ([]string, error) {
	out, err := a.r.run(ctx, "list", "snapshots")
	if err != nil {
		return nil, err
	}
	ids := []string{}
	for _, l := range strings.Split(string(out), "\n") {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		if err := checkID("restic list snapshots: the line", l); err != nil {
			return nil, err
		}
		ids = append(ids, l)
	}
	return ids, nil
}

// SnapshotListing is restic snapshots --json with the lines of its
// stderr that say a snapshot file could not be loaded (restic leaves such
// a snapshot out and still exits 0).
type SnapshotListing struct {
	Snapshots  []Snapshot
	LoadErrors []string
	// packed is, by snapshot id, the data_added_packed of the summary
	// restic stores in a snapshot (restic 0.17 and later). It is kept
	// here, not in Snapshot, so that `relical snapshots` prints its
	// snapshots as release 0.2.1 did.
	packed map[string]uint64
}

// DataAddedPacked is what the backup of snapshot id added to the
// repository after compression, from the summary restic stores in the
// snapshot; 0 when it has none.
func (l SnapshotListing) DataAddedPacked(id string) uint64 { return l.packed[id] }

// loadErrorMarks are what restic 0.19 prints for a snapshot file it
// cannot load (plan 3.2).
var loadErrorMarks = []string{"Ignoring", "failed to load snapshot", "Load("}

// Clean reports whether the listing is clean against files (from
// ListSnapshotFiles): no load error, and exactly the same snapshot ids
// (plan 5.6 step 2).
func (l SnapshotListing) Clean(files []string) bool {
	if len(l.LoadErrors) > 0 {
		return false
	}
	f := map[string]bool{}
	for _, id := range files {
		f[id] = true
	}
	s := map[string]bool{}
	for _, sn := range l.Snapshots {
		if !f[sn.ID] {
			return false
		}
		s[sn.ID] = true
	}
	return len(s) == len(f)
}

// SnapshotsJSON returns every snapshot restic could load, whichever host
// made it, with the load errors restic printed. It runs with --no-cache:
// restic takes a snapshot file from its cache when it has one, so a file
// unreadable or corrupt at the destination would still be listed, with no
// load error, by the cache that wrote it (plan 5.6 step 2, F30). Without
// the cache restic reads every snapshot file from the destination (a few
// hundred bytes each) and loads no index.
func (a ArchiveRepo) SnapshotsJSON(ctx context.Context) (SnapshotListing, error) {
	out, stderr, err := a.r.runOut(ctx, "snapshots", "--no-cache", "--json")
	if err != nil {
		return SnapshotListing{}, err
	}
	var listed []struct {
		Snapshot
		Summary *struct {
			DataAddedPacked uint64 `json:"data_added_packed"`
		} `json:"summary"`
	}
	if err := json.Unmarshal(out, &listed); err != nil {
		return SnapshotListing{}, fmt.Errorf("restic snapshots: %w", err)
	}
	l := SnapshotListing{Snapshots: make([]Snapshot, 0, len(listed)), packed: map[string]uint64{}}
	for _, s := range listed {
		l.Snapshots = append(l.Snapshots, s.Snapshot)
		if s.Summary != nil {
			l.packed[s.ID] = s.Summary.DataAddedPacked
		}
	}
	for _, line := range strings.Split(string(stderr), "\n") {
		for _, m := range loadErrorMarks {
			if strings.Contains(line, m) {
				l.LoadErrors = append(l.LoadErrors, strings.TrimSpace(line))
				break
			}
		}
	}
	return l, nil
}

// streamNodes runs args (an ls --json of snapshot) and calls fn for each
// node. An error from fn stops restic and is returned. restic prints the
// snapshot's own line first: exit 0 without that line, naming snapshot,
// is an error, never an empty listing.
func (r Runner) streamNodes(ctx context.Context, snapshot string, fn func(Node) error, args ...string) error {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	cmd := r.command(ctx, args...)
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	out, err := cmd.StdoutPipe()
	if err != nil {
		return err
	}
	if err := cmd.Start(); err != nil {
		return err
	}
	sc := bufio.NewScanner(out)
	sc.Buffer(make([]byte, 0, 64*1024), 16*1024*1024)
	var stop error
	seen := false
	for sc.Scan() {
		var m struct {
			MessageType string `json:"message_type"`
			ID          string `json:"id"`
		}
		if json.Unmarshal(sc.Bytes(), &m) != nil {
			continue
		}
		if m.MessageType == "snapshot" && m.ID == snapshot {
			seen = true
		}
		if m.MessageType != "node" {
			continue
		}
		var n Node
		if err := json.Unmarshal(sc.Bytes(), &n); err != nil {
			stop = fmt.Errorf("restic ls: %w", err)
			break
		}
		if stop = fn(n); stop != nil {
			break
		}
	}
	if stop == nil {
		if err := sc.Err(); err != nil {
			stop = fmt.Errorf("restic ls: %w", err)
		}
	}
	if stop != nil {
		cancel() // stop restic; its exit status no longer matters
		io.Copy(io.Discard, out)
		cmd.Wait()
		return stop
	}
	if err := cmd.Wait(); err != nil {
		return r.exitError(ctx, "ls", err, stderr.String())
	}
	if !seen {
		return fmt.Errorf("restic ls: exit 0 without the line of snapshot %s, so the listing proves nothing", snapshot)
	}
	return nil
}

// LsFiles calls fn for every node below path in snapshot, recursively
// (restic ls --json --recursive), as restic streams them.
func (b *ReadBack) LsFiles(ctx context.Context, snapshot, path string, fn func(Node) error) error {
	r, err := b.runner()
	if err != nil {
		return err
	}
	if err := checkID("snapshot", snapshot); err != nil {
		return err
	}
	if err := checkDir("the path to list", path); err != nil {
		return err
	}
	return r.streamNodes(ctx, snapshot, fn, "ls", "--json", "--recursive", snapshot, path)
}

// LsPath reports whether snapshot holds path: restic ls --json prints a
// node for a present path and only the snapshot for an absent one, exit 0
// in both cases (plan 3.2). Absent needs that snapshot line: exit 0
// without it is an error. Through the ReadBack's fresh cache, "absent"
// is what the destination's trees say now.
func (b *ReadBack) LsPath(ctx context.Context, snapshot, path string) (bool, error) {
	r, err := b.runner()
	if err != nil {
		return false, err
	}
	if err := checkID("snapshot", snapshot); err != nil {
		return false, err
	}
	if err := checkDir("the path to list", path); err != nil {
		return false, err
	}
	found := false
	err = r.streamNodes(ctx, snapshot, func(n Node) error {
		if n.Path == path {
			found = true
		}
		return nil
	}, "ls", "--json", snapshot, path)
	if err != nil {
		return false, err
	}
	return found, nil
}

// PackBlob is one blob that restic find --pack found in a snapshot: its
// kind (Type: "blob" for a file's data, "tree" for a directory), the file
// or directory it belongs to (Path) and the snapshot.
type PackBlob struct {
	Type     string `json:"object_type"`
	BlobID   string `json:"id"`
	Path     string `json:"path"`
	Snapshot string `json:"snapshot"`
}

// UnloadedTree is a tree restic find could not load while it walked a
// snapshot: nothing below it was searched.
type UnloadedTree struct {
	Tree     string
	Snapshot string
}

// PackFind is what restic find --pack found: the blobs, and the trees it
// could not load (whose snapshots it could therefore not search whole).
type PackFind struct {
	Blobs    []PackBlob
	Unloaded []UnloadedTree
}

func checkPacks(packs []string) error {
	if len(packs) == 0 {
		return errors.New("no pack id given")
	}
	for _, p := range packs {
		if err := checkID("pack", p); err != nil {
			return err
		}
	}
	return nil
}

// FindPacks returns the files and directories of every snapshot that use
// a blob of one of packs (restic find --json --pack), and the trees it
// could not load. restic 0.19.1 reports such a tree on standard output,
// inside the JSON array, as "Unable to load tree <id>" and " ... which
// belongs to snapshot <id>", skips everything below it and exits 0: so a
// snapshot named there may use the packs in files find did not name.
func (a ArchiveRepo) FindPacks(ctx context.Context, packs []string) (PackFind, error) {
	if err := checkPacks(packs); err != nil {
		return PackFind{}, err
	}
	out, err := a.r.run(ctx, append([]string{"find", "--json", "--pack"}, packs...)...)
	if err != nil {
		return PackFind{}, err
	}
	res := PackFind{Blobs: []PackBlob{}, Unloaded: []UnloadedTree{}}
	for _, m := range unloadedTreeRE.FindAllSubmatch(out, -1) {
		res.Unloaded = append(res.Unloaded, UnloadedTree{Tree: string(m[1]), Snapshot: string(m[2])})
	}
	out = unloadedTreeRE.ReplaceAll(out, nil)
	if len(bytes.TrimSpace(out)) == 0 {
		return res, nil
	}
	if err := json.Unmarshal(out, &res.Blobs); err != nil {
		return PackFind{}, fmt.Errorf("restic find: %w", err)
	}
	return res, nil
}

// unloadedTreeRE is restic find's report of a tree it could not load.
var unloadedTreeRE = regexp.MustCompile(`Unable to load tree ([0-9a-f]{64})\r?\n \.\.\. which belongs to snapshot ([0-9a-f]{64})\r?\n`)

// ListPacks returns the ids of the pack files at the backend (restic list
// packs).
func (a ArchiveRepo) ListPacks(ctx context.Context) ([]string, error) {
	out, err := a.r.run(ctx, "list", "packs")
	if err != nil {
		return nil, err
	}
	ids := []string{}
	for _, l := range strings.Split(string(out), "\n") {
		l = strings.TrimSpace(l)
		if l == "" {
			continue
		}
		if err := checkID("restic list packs: the line", l); err != nil {
			return nil, err
		}
		ids = append(ids, l)
	}
	return ids, nil
}

// dataDamageMarks are what restic 0.19.1 prints for repository data it
// cannot find or decrypt: a blob its index no longer has (after repair
// packs) and a blob that fails decryption. treeGoneRE is how it reports a
// tree its index no longer has (repair packs could not salvage it, or
// repair index ran without its pack file), from ls, restore and dump
// alike. packGoneMarks, on a line that names a pack file (below data/),
// say that the pack file is gone (the local and REST backends, then
// SFTP).
var (
	dataDamageMarks = []string{"Unknown blob", "not found in index", "ciphertext verification failed"}
	treeGoneRE      = regexp.MustCompile(`\bid [0-9a-f]{64} not found in repository`)
	packGoneMarks   = []string{"no such file or directory", "file does not exist"}
)

// DataDamage reports whether err is restic (exit 1, not cancelled)
// reporting repository data it cannot find or decrypt, and not a failure
// to reach the destination: only such an error shows that the data is
// missing or damaged. Anything else (a lost connection, a lock, a
// cancelled run) may pass, and proves nothing about the data.
func DataDamage(err error) bool {
	var ee *ExitError
	if !errors.As(err, &ee) || ee.Code != 1 || ee.Cancelled != nil || IsConnectionFailure(ee.Stderr) {
		return false
	}
	for _, line := range strings.Split(ee.Stderr, "\n") {
		for _, m := range dataDamageMarks {
			if strings.Contains(line, m) {
				return true
			}
		}
		if treeGoneRE.MatchString(line) {
			return true
		}
		if !strings.Contains(line, "data/") {
			continue
		}
		for _, m := range packGoneMarks {
			if strings.Contains(line, m) {
				return true
			}
		}
	}
	return false
}

// RepairIndex rebuilds the repository's index from its packs (restic
// repair index).
func (a ArchiveRepo) RepairIndex(ctx context.Context) error {
	_, err := a.r.run(ctx, "repair", "index")
	return err
}

// RepairPacks salvages the intact blobs of the damaged packs into new
// packs, rebuilds the index and removes the damaged pack files from the
// repository (restic repair packs). restic first saves a copy of each
// damaged pack, as pack-<id>, in its working directory: that is saveDir,
// an existing directory, so the copies never land wherever the process
// happens to run.
func (a ArchiveRepo) RepairPacks(ctx context.Context, packs []string, saveDir string) error {
	if err := checkPacks(packs); err != nil {
		return err
	}
	if err := checkDir("the directory for the damaged packs' copies", saveDir); err != nil {
		return err
	}
	if fi, err := os.Stat(saveDir); err != nil || !fi.IsDir() {
		return fmt.Errorf("the directory for the damaged packs' copies %s is not a directory (%v)", saveDir, err)
	}
	cmd := a.r.command(ctx, append([]string{"repair", "packs"}, packs...)...)
	cmd.Dir = saveDir
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	if err := cmd.Run(); err != nil {
		return a.r.exitError(ctx, "repair", err, stderr.String())
	}
	return nil
}

// CheckSubset checks the repository and reads part k of n of its packs
// (restic check --read-data-subset k/n). restic's check takes an
// exclusive lock: every other command waits or exits 11 meanwhile.
func (a ArchiveRepo) CheckSubset(ctx context.Context, k, n int) error {
	if n < 1 || k < 1 || k > n {
		return fmt.Errorf("check part %d of %d: the part must be from 1 to the number of parts", k, n)
	}
	return a.r.Check(ctx, strconv.Itoa(k)+"/"+strconv.Itoa(n))
}

// StatsRaw returns the bytes the repository stores (restic stats --mode
// raw-data, total_size).
func (a ArchiveRepo) StatsRaw(ctx context.Context) (uint64, error) { return a.r.Stats(ctx) }
