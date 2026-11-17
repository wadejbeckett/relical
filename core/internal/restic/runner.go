// Package restic runs the restic binary and parses its JSON output.
package restic

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// restic exit codes (restic 0.19 scripting docs).
const (
	ExitPartial       = 3  // backup saved a snapshot but could not read some files
	ExitNoRepository  = 10 // repository does not exist
	ExitLocked        = 11
	ExitWrongPassword = 12
)

type ExitError struct {
	Command   string
	Code      int
	Stderr    string
	Cancelled error // the context error when the run was cancelled
}

func (e *ExitError) Error() string {
	lines := strings.Split(strings.TrimSpace(e.Stderr), "\n")
	if len(lines) > 5 {
		lines = lines[len(lines)-5:]
	}
	if e.Code == ExitLocked && e.Cancelled == nil {
		return fmt.Sprintf("restic %s: %s (exit %d: %s)", e.Command, LockedMessage, e.Code, strings.Join(lines, " | "))
	}
	if e.Cancelled != nil {
		return fmt.Sprintf("restic %s: cancelled (%v): exit %d: %s", e.Command, e.Cancelled, e.Code, strings.Join(lines, " | "))
	}
	return fmt.Sprintf("restic %s: exit %d: %s", e.Command, e.Code, strings.Join(lines, " | "))
}

// ExitCode returns restic's exit code from err, or -1.
func ExitCode(err error) int {
	var ee *ExitError
	if errors.As(err, &ee) {
		return ee.Code
	}
	return -1
}

type Runner struct {
	Bin          string
	Repository   string
	PasswordFile string
	// Host is the host name backups are recorded under (backup --host).
	// It is never a filter: snapshots, ls, restore, forget and stats see
	// every snapshot in the repository, whichever host made it.
	Host           string
	CacheDir       string
	Env            map[string]string
	LimitUploadKiB int
	LowPriority    bool
	SftpArgs       string // passed as -o sftp.args=... when set
	// Options are further restic -o key=value options (a destination
	// type's, such as s3.region), each passed CSV-quoted as sftp.args is.
	Options []string
	// TmpDir is restic's TMPDIR (check without --with-cache builds a
	// temporary cache there), when set.
	TmpDir string
	// OwnProcessGroup starts restic in a process group of its own, with
	// the command it runs for --stdin-from-command: a stop sends SIGTERM
	// to the whole group, and the group gets SIGKILL once restic has
	// exited, so no child of that command outlives the call. A job's
	// Plesk configuration call sets it; every other call leaves it off.
	OwnProcessGroup bool

	// retryLocks replaces retriesLock when set: ArchiveRepo's waits
	// differ from the backup runner's.
	retryLocks map[string]string
}

type BackupSummary struct {
	FilesNew            uint64  `json:"files_new"`
	FilesChanged        uint64  `json:"files_changed"`
	FilesUnmodified     uint64  `json:"files_unmodified"`
	DataAdded           uint64  `json:"data_added"`
	DataAddedPacked     uint64  `json:"data_added_packed"`
	TotalFilesProcessed uint64  `json:"total_files_processed"`
	TotalBytesProcessed uint64  `json:"total_bytes_processed"`
	TotalDuration       float64 `json:"total_duration"`
	SnapshotID          string  `json:"snapshot_id"`
	// DryRun is set on the summary of backup --dry-run, which names a
	// snapshot id that restic never saved.
	DryRun bool `json:"dry_run"`
}

type Snapshot struct {
	ID       string    `json:"id"`
	Time     time.Time `json:"time"`
	Paths    []string  `json:"paths"`
	Hostname string    `json:"hostname"`
	Tags     []string  `json:"tags"`
}

// Short is the 8-character form (restic's short_id field is deprecated).
func (s Snapshot) Short() string {
	if len(s.ID) < 8 {
		return s.ID
	}
	return s.ID[:8]
}

// RetryLock is how long backup, check and forget wait for a repository
// lock held by another live restic process before giving up; ReadRetryLock
// is the same for the reads a customer waits on (snapshots, ls, restore,
// dump, stats), which a weekly check or a nightly prune holds up.
const (
	RetryLock     = "30m"
	ReadRetryLock = "2m"
)

// retriesLock gives the --retry-lock of each command that gets one.
var retriesLock = map[string]string{
	"backup": RetryLock, "check": RetryLock, "forget": RetryLock,
	"snapshots": ReadRetryLock, "ls": ReadRetryLock, "restore": ReadRetryLock, "dump": ReadRetryLock, "stats": ReadRetryLock,
}

// LockedMessage explains restic's exit 11 (the repository is locked).
const LockedMessage = "the backup is being checked or pruned, try again in a few minutes"

// SSHDefaults are the ssh options every sftp: repository gets unless its
// sftp_args set them: without a connect timeout and keepalives, a
// destination that accepts the connection and never answers (or a session
// that stalls) hangs restic for good, and with it the whole nightly run.
// BatchMode stops ssh from ever waiting for a password or a host key
// prompt. A variable so that tests can shorten the timeouts.
var SSHDefaults = []string{"ConnectTimeout=30", "ServerAliveInterval=30", "ServerAliveCountMax=4", "BatchMode=yes"}

// sshArgs returns args with one -F /dev/null first (every other
// "-F /dev/null" left out) and each of SSHDefaults appended as
// -o Key=Value when args do not set that option already (as -o Key=...,
// -oKey=... or -o Key ...), compared without regard to case as ssh does.
// -F /dev/null keeps root's ~/.ssh/config and /etc/ssh/ssh_config out of
// every connection (contract 4.1): OpenSSH reads them whatever $HOME says,
// so an IdentityFile, ProxyCommand or ProxyJump there would otherwise be
// used. config.ParseSftpArgs allows -F only as "-F /dev/null".
func sshArgs(args string) string {
	all := strings.Fields(args)
	f := []string{"-F", "/dev/null"}
	for i := 0; i < len(all); i++ {
		if all[i] == "-F" && i+1 < len(all) && all[i+1] == "/dev/null" {
			i++
			continue
		}
		f = append(f, all[i])
	}
	set := map[string]bool{}
	for i, a := range f {
		var opt string
		switch {
		case a == "-o" && i+1 < len(f):
			opt = f[i+1]
		case strings.HasPrefix(a, "-o") && len(a) > 2:
			opt = a[2:]
		default:
			continue
		}
		k, _, _ := strings.Cut(opt, "=")
		set[strings.ToLower(k)] = true
	}
	out := strings.Join(f, " ")
	for _, d := range SSHDefaults {
		k, _, _ := strings.Cut(d, "=")
		if set[strings.ToLower(k)] {
			continue
		}
		out += " -o " + d
	}
	return out
}

// connectionFailures are what restic and ssh print when the destination
// cannot be reached at all (as opposed to a problem with one repository).
var connectionFailures = []string{
	"unable to start the sftp session",
	"ssh: connect to host",
	"connection timed out",
	"timed out during banner exchange",
	"connection refused",
	"connection reset",
	"no route to host",
	"network is unreachable",
	"could not resolve hostname",
	"no such host",
	"dial tcp",
	"i/o timeout",
}

// IsConnectionFailure reports whether a restic error message says that the
// destination could not be reached.
func IsConnectionFailure(msg string) bool {
	m := strings.ToLower(msg)
	for _, s := range connectionFailures {
		if strings.Contains(m, s) {
			return true
		}
	}
	return false
}

// command builds the exec.Cmd. The environment is built from scratch so
// that RESTIC_* variables from the caller never leak in. Cancelling ctx
// sends SIGTERM, on which restic removes its own lock; restic is killed
// only if it has not exited 60 seconds later. With OwnProcessGroup the
// SIGTERM goes to restic's own process group instead.
func (r Runner) command(ctx context.Context, args ...string) *exec.Cmd {
	full := []string{}
	sftp := r.SftpArgs
	if strings.HasPrefix(r.Repository, "sftp:") {
		sftp = sshArgs(sftp)
	}
	if sftp != "" {
		full = append(full, "-o", csvQuote("sftp.args="+sftp))
	}
	for _, o := range r.Options {
		full = append(full, "-o", csvQuote(o))
	}
	if r.LimitUploadKiB > 0 {
		full = append(full, "--limit-upload", strconv.Itoa(r.LimitUploadKiB))
	}
	locks := retriesLock
	if r.retryLocks != nil {
		locks = r.retryLocks
	}
	if len(args) > 0 && locks[args[0]] != "" {
		full = append(full, "--retry-lock", locks[args[0]])
	}
	full = append(full, args...)
	name := r.Bin
	if r.LowPriority {
		full = append([]string{"-n", "19", "ionice", "-c", "3", r.Bin}, full...)
		name = "nice"
	}
	cmd := exec.CommandContext(ctx, name, full...)
	cmd.Cancel = func() error { return cmd.Process.Signal(syscall.SIGTERM) }
	if r.OwnProcessGroup {
		// SIGTERM to the group: restic removes its lock, and the
		// command it started for --stdin-from-command ends too.
		cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
		cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM) }
	}
	cmd.WaitDelay = 60 * time.Second
	// r.Env first: exec keeps the last value of a variable, so the ones
	// set here always win over an Env entry of the same name.
	cmd.Env = []string{}
	for k, v := range r.Env {
		cmd.Env = append(cmd.Env, k+"="+v)
	}
	cmd.Env = append(cmd.Env,
		"PATH="+os.Getenv("PATH"),
		"RESTIC_REPOSITORY="+r.Repository,
		"RESTIC_PASSWORD_FILE="+r.PasswordFile,
		"RESTIC_CACHE_DIR="+r.CacheDir,
	)
	if r.TmpDir != "" {
		cmd.Env = append(cmd.Env, "TMPDIR="+r.TmpDir)
	}
	return cmd
}

// csvQuote quotes an -o value as restic reads it (CSV), so a comma in it
// (such as -o Ciphers=a,b) is kept instead of cutting it off.
func csvQuote(v string) string {
	return `"` + strings.ReplaceAll(v, `"`, `""`) + `"`
}

// GlobEscape escapes s for a restic --include or --exclude pattern, so that
// a literal \, *, ? or [ in a path matches itself.
func GlobEscape(s string) string {
	r := strings.NewReplacer(`\`, `\\`, `*`, `\*`, `?`, `\?`, `[`, `\[`)
	return r.Replace(s)
}

func (r Runner) run(ctx context.Context, args ...string) ([]byte, error) {
	return r.runInput(ctx, nil, args...)
}

// runInput is run with in, when not nil, as restic's standard input.
func (r Runner) runInput(ctx context.Context, in io.Reader, args ...string) ([]byte, error) {
	cmd := r.command(ctx, args...)
	cmd.Stdin = in
	var stdout, stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = &stdout, &stderr
	err := cmd.Run()
	if r.OwnProcessGroup && cmd.Process != nil {
		// Also after a normal exit: nothing the command started may
		// outlive the call (as runConfigCommand does for 0.3.0's dump).
		syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
	if err != nil {
		var xe *exec.ExitError
		if errors.As(err, &xe) {
			return stdout.Bytes(), &ExitError{Command: args[0], Code: xe.ExitCode(), Stderr: stderr.String(), Cancelled: ctx.Err()}
		}
		return stdout.Bytes(), err
	}
	return stdout.Bytes(), nil
}

// Exists reports whether the repository exists. A wrong password is an
// error, never "does not exist": a lost key must not lead to a new init.
func (r Runner) Exists(ctx context.Context) (bool, error) {
	_, err := r.run(ctx, "cat", "config")
	if err == nil {
		return true, nil
	}
	if ExitCode(err) == ExitNoRepository {
		return false, nil
	}
	return false, err
}

func (r Runner) Init(ctx context.Context) error {
	_, err := r.run(ctx, "init", "--repository-version", "2")
	return err
}

// Backup returns the summary. On exit 3 (partial) it returns the summary
// and the ExitError together, because the snapshot was saved. extra are
// further backup flags, such as --exclude-caches.
func (r Runner) Backup(ctx context.Context, paths, tags, excludes []string, extra ...string) (BackupSummary, error) {
	args := append([]string{"backup", "--json"}, r.hostArgs()...)
	args = append(args, "--one-file-system")
	args = append(args, extra...)
	for _, t := range tags {
		args = append(args, "--tag", t)
	}
	for _, e := range excludes {
		args = append(args, "--exclude", e)
	}
	args = append(args, paths...)
	out, err := r.run(ctx, args...)
	sum, perr := parseSummary(out)
	if err != nil {
		if ExitCode(err) == ExitPartial && perr == nil {
			return sum, err
		}
		return BackupSummary{}, err
	}
	return sum, perr
}

// BackupStdin runs command and saves its standard output as the single
// file filename (restic backup --stdin-from-command), so the data never
// touches the disk unencrypted. restic 0.19 fails, and saves no
// snapshot, when the command exits non-zero; the command's stderr is
// part of restic's and so of the ExitError.
func (r Runner) BackupStdin(ctx context.Context, command []string, filename string, tags []string) (BackupSummary, error) {
	if len(command) == 0 {
		return BackupSummary{}, errors.New("restic backup: no command for --stdin-from-command")
	}
	args := append([]string{"backup", "--json"}, r.hostArgs()...)
	args = append(args, "--stdin-from-command", "--stdin-filename", filename)
	for _, t := range tags {
		args = append(args, "--tag", t)
	}
	args = append(args, "--")
	args = append(args, command...)
	out, err := r.run(ctx, args...)
	if err != nil {
		return BackupSummary{}, err
	}
	return parseSummary(out)
}

// BackupReader saves what it reads from in as the single file filename
// (restic backup --stdin), with the runner's host and tags. A job's
// panel configuration part gives it the file the panel's command wrote,
// already removed from the staging directory, so the file's name in the
// snapshot is filename whatever the staging file was called.
func (r Runner) BackupReader(ctx context.Context, in io.Reader, filename string, tags []string) (BackupSummary, error) {
	if in == nil {
		return BackupSummary{}, errors.New("restic backup: no input for --stdin")
	}
	args := append([]string{"backup", "--json"}, r.hostArgs()...)
	args = append(args, "--stdin", "--stdin-filename", filename)
	for _, t := range tags {
		args = append(args, "--tag", t)
	}
	out, err := r.runInput(ctx, in, args...)
	if err != nil {
		return BackupSummary{}, err
	}
	return parseSummary(out)
}

// hostArgs is --host for backup. The host is passed on backup only, never
// as RESTIC_HOST: since restic 0.17 that variable is also the default
// host filter of snapshots, forget and every snapshot lookup, which would
// hide (and never prune) the snapshots made under an earlier server_id.
func (r Runner) hostArgs() []string {
	if r.Host == "" {
		return nil
	}
	return []string{"--host", r.Host}
}

func parseSummary(out []byte) (BackupSummary, error) {
	var s BackupSummary
	found := false
	sc := bufio.NewScanner(bytes.NewReader(out))
	sc.Buffer(make([]byte, 0, 64*1024), 16*1024*1024)
	for sc.Scan() {
		var m struct {
			MessageType string `json:"message_type"`
		}
		line := sc.Bytes()
		if json.Unmarshal(line, &m) != nil || m.MessageType != "summary" {
			continue
		}
		if err := json.Unmarshal(line, &s); err != nil {
			return s, err
		}
		found = true
	}
	if err := sc.Err(); err != nil {
		return s, err
	}
	if !found || s.SnapshotID == "" {
		return s, errors.New("restic backup: no summary with a snapshot id in the output")
	}
	return s, nil
}

func (r Runner) Snapshots(ctx context.Context, tag string) ([]Snapshot, error) {
	args := []string{"snapshots", "--json"}
	if tag != "" {
		args = append(args, "--tag", tag)
	}
	out, err := r.run(ctx, args...)
	if err != nil {
		return nil, err
	}
	var s []Snapshot
	if err := json.Unmarshal(out, &s); err != nil {
		return nil, fmt.Errorf("restic snapshots: %w", err)
	}
	return s, nil
}

// ArchiveTag is the tag of every archive snapshot. Backup retention
// always keeps snapshots that carry it (--keep-tag), so even an archive
// snapshot written into a backup repository by mistake is never pruned.
const ArchiveTag = "archive"

// JobTag is on every snapshot of a job's run (new in 0.4.0). The 0.3.0
// forget keeps every snapshot that carries it (--keep-tag), so it never
// thins a job's copies; a job thins its own with ForgetJob.
//
// JobTagPrefix and the job's id form the other tag of a job's snapshot,
// job:<id>, which a job's forget filters on.
const (
	JobTag       = "relical-job"
	JobTagPrefix = "job:"
)

// ForgetArgs is the restic forget command line (without the global
// flags the runner adds) that Forget runs: keep applied to every group
// of snapshots, --keep-hourly only when keep.Hourly is above 0 and
// --keep-yearly (after --keep-monthly) only when keep.Yearly is above 0
// (so a retention without them gives the arguments of 0.3.0), --keep-last
// only when keep.Last is above 0, --keep-tag archive and --keep-tag
// relical-job always, and --prune when prune is set. The note for a
// destination that prunes on its own host prints the same arguments.
func ForgetArgs(groupBy string, keep config.Retention, prune bool) []string {
	args := []string{"forget", "--group-by", groupBy}
	args = append(args, keepArgs(keep)...)
	args = append(args, "--keep-tag", ArchiveTag, "--keep-tag", JobTag)
	if prune {
		args = append(args, "--prune")
	}
	return args
}

// keepArgs are the keep counts of ForgetArgs and ForgetJobArgs.
func keepArgs(keep config.Retention) []string {
	var args []string
	if keep.Hourly > 0 {
		args = append(args, "--keep-hourly", strconv.Itoa(keep.Hourly))
	}
	args = append(args,
		"--keep-daily", strconv.Itoa(keep.Daily),
		"--keep-weekly", strconv.Itoa(keep.Weekly),
		"--keep-monthly", strconv.Itoa(keep.Monthly))
	if keep.Yearly > 0 {
		args = append(args, "--keep-yearly", strconv.Itoa(keep.Yearly))
	}
	if keep.Last > 0 {
		args = append(args, "--keep-last", strconv.Itoa(keep.Last))
	}
	return args
}

// ForgetJobArgs is the restic forget command line of one job's forget:
// only the snapshots tagged jobTag (job:<id>) that host made (--tag and
// --host, which restic applies before grouping), then the group and keep
// arguments of ForgetArgs (--keep-hourly and --keep-yearly only when
// above 0) less --keep-tag relical-job, which every such snapshot
// carries. Its guards: it refuses a jobTag that is not one job:<id> tag,
// an empty host and a keep that would keep nothing or has a count out of
// range (config.Retention.Validate), so a job's forget never runs
// without its filters.
func ForgetJobArgs(groupBy, jobTag, host string, keep config.Retention, prune bool) ([]string, error) {
	id := strings.TrimPrefix(jobTag, JobTagPrefix)
	if id == jobTag || !config.ValidJobID(id) {
		return nil, fmt.Errorf("restic forget: %q is not a job's tag; nothing was forgotten", jobTag)
	}
	if host == "" {
		return nil, errors.New("restic forget: a job's forget needs the server's host; nothing was forgotten")
	}
	if err := keep.Validate(); err != nil {
		return nil, fmt.Errorf("restic forget: %w; nothing was forgotten", err)
	}
	args := []string{"forget", "--tag", jobTag, "--host", host, "--group-by", groupBy}
	args = append(args, keepArgs(keep)...)
	args = append(args, "--keep-tag", ArchiveTag)
	if prune {
		args = append(args, "--prune")
	}
	return args, nil
}

// Forget applies keep to every group of snapshots (groupBy, for example
// "tags", so mail, files and each database are kept apart) and prunes
// when prune is set (ForgetArgs). It considers every snapshot in the
// repository, whichever host made it: the runner sets no RESTIC_HOST,
// which restic would take as a host filter. Job snapshots are kept.
func (r Runner) Forget(ctx context.Context, groupBy string, keep config.Retention, prune bool) error {
	_, err := r.run(ctx, ForgetArgs(groupBy, keep, prune)...)
	return err
}

// ForgetJob applies keep to the snapshots of one job (jobTag, job:<id>)
// that this runner's host made, and prunes when prune is set
// (ForgetJobArgs, whose refusals run no restic).
func (r Runner) ForgetJob(ctx context.Context, groupBy, jobTag string, keep config.Retention, prune bool) error {
	args, err := ForgetJobArgs(groupBy, jobTag, r.Host, keep, prune)
	if err != nil {
		return err
	}
	_, err = r.run(ctx, args...)
	return err
}

// Stats returns the bytes the repository stores (restic stats --mode
// raw-data, total_size: after deduplication and compression).
func (r Runner) Stats(ctx context.Context) (uint64, error) {
	out, err := r.run(ctx, "stats", "--mode", "raw-data", "--json")
	if err != nil {
		return 0, err
	}
	var s struct {
		TotalSize *uint64 `json:"total_size"`
	}
	if err := json.Unmarshal(out, &s); err != nil {
		return 0, fmt.Errorf("restic stats: %w", err)
	}
	if s.TotalSize == nil {
		return 0, errors.New("restic stats: no total_size in the output")
	}
	return *s.TotalSize, nil
}

// RestoreSize estimates the bytes a restore of snapshotID would write,
// and the entries (files, directories and the rest; each takes an inode):
// for the whole snapshot, restic stats --mode restore-size; for a path
// (restic stats has no subtree filter: its --path selects snapshots), the
// file sizes and nodes restic ls --recursive lists under it.
func (r Runner) RestoreSize(ctx context.Context, snapshotID, path string) (bytes, entries uint64, err error) {
	if path == "" {
		out, err := r.run(ctx, "stats", "--mode", "restore-size", "--json", snapshotID)
		if err != nil {
			return 0, 0, err
		}
		var s struct {
			TotalSize      *uint64 `json:"total_size"`
			TotalFileCount uint64  `json:"total_file_count"`
		}
		if err := json.Unmarshal(out, &s); err != nil || s.TotalSize == nil {
			return 0, 0, fmt.Errorf("restic stats: no total_size in the output (%v)", err)
		}
		return *s.TotalSize, s.TotalFileCount, nil
	}
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	cmd := r.command(ctx, "ls", "--json", "--recursive", snapshotID, path)
	var stderr strings.Builder
	cmd.Stderr = &stderr
	out, err := cmd.StdoutPipe()
	if err != nil {
		return 0, 0, err
	}
	if err := cmd.Start(); err != nil {
		return 0, 0, err
	}
	sc := bufio.NewScanner(out)
	sc.Buffer(make([]byte, 0, 64*1024), 16*1024*1024)
	for sc.Scan() {
		var n struct {
			MessageType string `json:"message_type"`
			Type        string `json:"type"`
			Size        uint64 `json:"size"`
		}
		if json.Unmarshal(sc.Bytes(), &n) == nil && n.MessageType == "node" {
			entries++
			if n.Type == "file" {
				bytes += n.Size
			}
		}
	}
	serr := sc.Err()
	if serr != nil {
		cancel()
		io.Copy(io.Discard, out)
	}
	if err := cmd.Wait(); err != nil && serr == nil {
		return 0, 0, r.exitError(ctx, "ls", err, stderr.String())
	}
	if serr != nil {
		return 0, 0, fmt.Errorf("restic ls: %w", serr)
	}
	return bytes, entries, nil
}

func (r Runner) Check(ctx context.Context, readDataSubset string) error {
	args := []string{"check"}
	if readDataSubset != "" {
		args = append(args, "--read-data-subset", readDataSubset)
	}
	_, err := r.run(ctx, args...)
	return err
}

// Restore restores snapshotID under target, limited to the include
// patterns when any are given. restic exits 0 when the patterns match
// nothing, so callers check what was restored (or use Ls first).
func (r Runner) Restore(ctx context.Context, snapshotID, target string, include []string) error {
	args := []string{"restore", snapshotID, "--target", target}
	for _, i := range include {
		args = append(args, "--include", i)
	}
	_, err := r.run(ctx, args...)
	return err
}

// Node is one entry of restic ls --json (restic 0.19: one JSON object per
// line, the snapshot first, then message_type "node" per entry).
type Node struct {
	Name  string    `json:"name"`
	Type  string    `json:"type"` // file, dir, symlink, dev, chardev, fifo, socket
	Path  string    `json:"path"`
	Size  uint64    `json:"size"`
	MTime time.Time `json:"mtime"`
}

// Ls lists path in snapshotID: for a directory, the directory itself and
// its direct children (restic ls without --recursive); for a file, the
// file. A path not in the snapshot gives no nodes and no error. At most
// max nodes are returned; truncated is true when there were more, and
// restic is then stopped without reading the rest.
func (r Runner) Ls(ctx context.Context, snapshotID, path string, max int) (nodes []Node, truncated bool, err error) {
	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	cmd := r.command(ctx, "ls", "--json", snapshotID, path)
	var stderr bytes.Buffer
	cmd.Stderr = &stderr
	out, err := cmd.StdoutPipe()
	if err != nil {
		return nil, false, err
	}
	if err := cmd.Start(); err != nil {
		return nil, false, err
	}
	sc := bufio.NewScanner(out)
	sc.Buffer(make([]byte, 0, 64*1024), 16*1024*1024)
	var perr error
	for sc.Scan() {
		var m struct {
			MessageType string `json:"message_type"`
		}
		if json.Unmarshal(sc.Bytes(), &m) != nil || m.MessageType != "node" {
			continue
		}
		if len(nodes) == max {
			truncated = true
			break
		}
		var n Node
		if perr = json.Unmarshal(sc.Bytes(), &n); perr != nil {
			perr = fmt.Errorf("restic ls: %w", perr)
			break
		}
		nodes = append(nodes, n)
	}
	if perr == nil && !truncated {
		perr = sc.Err()
	}
	if truncated || perr != nil {
		cancel() // stop restic; its exit status no longer matters
		io.Copy(io.Discard, out)
		cmd.Wait()
		if perr != nil {
			return nil, false, perr
		}
		return nodes, true, nil
	}
	if err := cmd.Wait(); err != nil {
		return nil, false, r.exitError(ctx, "ls", err, stderr.String())
	}
	return nodes, false, nil
}

// Dump writes the file path of snapshotID to w as restic reads it, so it
// is never staged anywhere else on disk.
func (r Runner) Dump(ctx context.Context, snapshotID, path string, w io.Writer) error {
	cmd := r.command(ctx, "dump", snapshotID, path)
	var stderr bytes.Buffer
	cmd.Stdout, cmd.Stderr = w, &stderr
	if err := cmd.Run(); err != nil {
		return r.exitError(ctx, "dump", err, stderr.String())
	}
	return nil
}

func (r Runner) exitError(ctx context.Context, command string, err error, stderr string) error {
	var xe *exec.ExitError
	if errors.As(err, &xe) {
		return &ExitError{Command: command, Code: xe.ExitCode(), Stderr: stderr, Cancelled: ctx.Err()}
	}
	return err
}

// Unlock removes stale locks only (never --remove-all), such as those
// left by a restic process that was killed before it could clean up.
func (r Runner) Unlock(ctx context.Context) error {
	_, err := r.run(ctx, "unlock")
	return err
}
