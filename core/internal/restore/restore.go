// Package restore restores a mailbox (or one IMAP folder of it) from a
// snapshot into a new folder "Restored <date> <id>" (after the configured
// mail_folder_prefix) through doveadm import.
// It never overwrites existing mail.
package restore

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"
	"unicode/utf16"

	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

type Request struct {
	// Subscription owns the repository. When empty, it is the
	// subscription whose mail_domains include Domain.
	Subscription string
	Domain       string
	Mailbox      string
	Snapshot     string // "latest", or 8–64 hex characters
	Folder       string // IMAP folder name; empty restores the whole mailbox
}

type Result struct {
	Subscription string `json:"subscription"`
	Unit         string `json:"unit"`
	Domain       string `json:"domain"`
	Mailbox      string `json:"mailbox"`
	Snapshot     string `json:"snapshot"`
	RestoredTo   string `json:"restored_to"`
	Messages     int    `json:"messages"`
}

var snapshotRE = regexp.MustCompile(`^(latest|[0-9a-f]{8,64})$`)

func pick(snaps []restic.Snapshot, want string) (restic.Snapshot, error) {
	if len(snaps) == 0 {
		return restic.Snapshot{}, errors.New("no backup snapshots")
	}
	if want == "latest" {
		latest := snaps[0]
		for _, s := range snaps[1:] {
			if s.Time.After(latest.Time) {
				latest = s
			}
		}
		return latest, nil
	}
	var found []restic.Snapshot
	for _, s := range snaps {
		if strings.HasPrefix(s.ID, want) {
			found = append(found, s)
		}
	}
	switch len(found) {
	case 0:
		return restic.Snapshot{}, fmt.Errorf("snapshot %s not found", want)
	case 1:
		return found[0], nil
	}
	return restic.Snapshot{}, fmt.Errorf("snapshot id %s is ambiguous", want)
}

func doveadm(ctx context.Context, env job.Env, args ...string) ([]byte, error) {
	out, _, err := doveadmRun(ctx, env, args...)
	return out, err
}

// doveadmRun also returns stderr, for the callers that must read it.
func doveadmRun(ctx context.Context, env job.Env, args ...string) (out, stderr []byte, err error) {
	cmd := exec.CommandContext(ctx, env.Cfg.DoveadmBin, args...)
	// On cancellation ask doveadm to stop cleanly; kill it only if it has not exited a minute later.
	cmd.Cancel = func() error { return cmd.Process.Signal(syscall.SIGTERM) }
	cmd.WaitDelay = 60 * time.Second
	cmd.Env = []string{"PATH=" + os.Getenv("PATH")}
	for k, v := range env.ExtraEnv {
		cmd.Env = append(cmd.Env, k+"="+v)
	}
	var o, e bytes.Buffer
	cmd.Stdout, cmd.Stderr = &o, &e
	if err := cmd.Run(); err != nil {
		return nil, e.Bytes(), fmt.Errorf("doveadm %s: %w: %s", args[0], err, strings.TrimSpace(e.String()))
	}
	return o.Bytes(), e.Bytes(), nil
}

// doveadmErrorRE matches doveadm's error lines, which look like
// "doveadm(user@example.test)<pid><session>: Error: message" or "Error: message".
var doveadmErrorRE = regexp.MustCompile(`(^|: )Error: `)

// errorLinesMentioning returns the doveadm error lines in stderr that contain substr.
func errorLinesMentioning(stderr []byte, substr string) []string {
	var lines []string
	for _, l := range strings.Split(string(stderr), "\n") {
		if doveadmErrorRE.MatchString(l) && strings.Contains(l, substr) {
			lines = append(lines, strings.TrimSpace(l))
		}
	}
	return lines
}

// exitMailboxMissing is doveadm's exit code for a mailbox that does not exist.
const exitMailboxMissing = 68

func validFolder(f string) bool {
	for _, r := range f {
		if unicode.IsControl(r) {
			return false
		}
	}
	return len(f) <= 255
}

// subscriptionFor resolves the subscription and checks that it owns the
// mail domain, so a restore can only read that subscription's repository.
func subscriptionFor(env job.Env, req Request) (inventory.Subscription, error) {
	if req.Subscription == "" {
		if s, ok := env.Inv.ByMailDomain(req.Domain); ok {
			return s, nil
		}
		return inventory.Subscription{}, fmt.Errorf("no subscription in the inventory has mail domain %q", req.Domain)
	}
	s, ok := env.Inv.Find(req.Subscription)
	if !ok {
		return inventory.Subscription{}, fmt.Errorf("subscription %s is not in the inventory", req.Subscription)
	}
	for _, d := range s.MailDomains {
		if d == req.Domain {
			return s, nil
		}
	}
	return inventory.Subscription{}, fmt.Errorf("mail domain %q is not one of subscription %s's mail domains", req.Domain, s.Name)
}

func Run(ctx context.Context, env job.Env, req Request) (Result, error) {
	res := Result{Subscription: req.Subscription, Unit: job.MailTag, Domain: req.Domain, Mailbox: req.Mailbox}
	// Best effort: a failure here never stops this restore.
	_ = CleanStale(env.Cfg, env.Now())
	if !snapshotRE.MatchString(req.Snapshot) {
		return res, fmt.Errorf("snapshot must be latest or 8-64 hex characters, got %q", req.Snapshot)
	}
	if !validFolder(req.Folder) {
		return res, errors.New("folder name contains control characters")
	}
	sub, err := subscriptionFor(env, req)
	if err != nil {
		return res, err
	}
	res.Subscription = sub.Name
	box, err := env.Locator.Find(req.Domain, req.Mailbox)
	if err != nil {
		return res, err
	}
	r, _, err := env.Runner(sub)
	if err != nil {
		return res, err
	}
	snaps, err := r.Snapshots(ctx, job.MailTag)
	if err != nil {
		return res, err
	}
	snap, err := pick(snaps, req.Snapshot)
	if err != nil {
		return res, err
	}
	res.Snapshot = snap.ID
	// The folder sits in the inbox namespace: Plesk's Dovecot refuses a
	// name without its "INBOX." prefix.
	target := env.Cfg.MailFolderPrefix + fmt.Sprintf("Restored %s %s", snap.Time.UTC().Format("2006-01-02"), snap.Short())
	res.RestoredTo = target

	list, err := doveadm(ctx, env, "mailbox", "list", "-u", box.Login)
	if err != nil {
		return res, err
	}
	sc := bufio.NewScanner(bytes.NewReader(list))
	for sc.Scan() {
		if strings.HasPrefix(sc.Text(), target) {
			return res, fmt.Errorf("folder %q already exists in %s (it may be from an earlier, possibly incomplete restore of this snapshot); delete or rename it to restore this snapshot again", target, box.Login)
		}
	}
	if err := sc.Err(); err != nil {
		// Fail closed: an unread line could name the target folder.
		return res, fmt.Errorf("reading doveadm mailbox list for %s: %w", box.Login, err)
	}
	utf8, err := utf8FolderNames(ctx, env)
	if err != nil {
		return res, err
	}

	// The mailbox is written twice: restored into staging under
	// <state_dir>/restore, then imported by doveadm next to the live mail.
	size, entries, err := r.RestoreSize(ctx, snap.ID, box.Path)
	if err != nil {
		return res, fmt.Errorf("estimating the size of the restore: %w", err)
	}
	if err := checkSpace(size, entries, filepath.Join(env.Cfg.StateDir, "restore"), box.Path); err != nil {
		return res, err
	}
	stage, done, err := newStage(filepath.Join(env.Cfg.StateDir, "restore"), "run-")
	if err != nil {
		return res, err
	}
	defer done()
	if err := r.Restore(ctx, snap.ID, stage, []string{job.GlobEscape(box.Path)}); err != nil {
		return res, err
	}
	// restic restore exits 0 when --include matches nothing in the snapshot.
	fi, err := os.Lstat(filepath.Join(stage, box.Path))
	if errors.Is(err, fs.ErrNotExist) {
		return res, fmt.Errorf("mailbox %s is not in snapshot %s", box.Login, snap.Short())
	} else if err != nil {
		return res, err
	}
	// The stage is read and pruned as root below: a Maildir that is a
	// symlink (or is reached through one) would take that outside the stage.
	if fi.Mode()&fs.ModeSymlink != 0 {
		return res, fmt.Errorf("mailbox %s in snapshot %s is not a directory but a symlink; nothing was restored", box.Login, snap.Short())
	}
	if !fi.IsDir() || !dirExistsNoFollow(stage, box.Path) {
		return res, fmt.Errorf("mailbox %s in snapshot %s is not a directory; nothing was restored", box.Login, snap.Short())
	}
	// Before the stage is handed to the mail user, while only root can
	// change it: one file per message, and the count of each folder.
	staged, err := prepareStage(filepath.Join(stage, box.Path), utf8)
	if err != nil {
		return res, err
	}
	// doveadm drops to the mail user, which must be able to read the staging copy.
	if err := chownStage(stage, box.UID, box.GID); err != nil {
		return res, err
	}
	var folder string
	var expect []stagedFolder
	twice := sameName(staged)
	if req.Folder != "" {
		folder = sourceFolder(req.Folder, env.Cfg.MailFolderPrefix)
		f, ok := selectFolder(staged, folder, env.Cfg.MailFolderPrefix)
		if !ok || !stagedFolderExists(stage, box.Path, folder, env.Cfg.MailFolderPrefix) {
			return res, fmt.Errorf("folder %q is not in snapshot %s of %s", req.Folder, snap.Short(), box.Login)
		}
		if dirs, ok := twice[f.key()]; ok {
			return res, twoFolders(snap.Short(), box.Login, f.key(), dirs)
		}
		if f.Messages == 0 {
			return res, fmt.Errorf("folder %q in snapshot %s of %s holds no messages; nothing to restore", req.Folder, snap.Short(), box.Login)
		}
		expect = []stagedFolder{f}
	} else {
		for _, f := range staged {
			if dirs, ok := twice[f.key()]; ok {
				return res, twoFolders(snap.Short(), box.Login, f.key(), dirs)
			}
			if f.Messages > 0 {
				expect = append(expect, f)
			}
		}
		if len(expect) == 0 {
			return res, fmt.Errorf("mailbox %s in snapshot %s holds no messages; nothing to restore", box.Login, snap.Short())
		}
	}
	// A plain mail_driver:mail_path location: Dovecot 2.4 (Plesk 18.0.81)
	// refuses parameters such as :INDEX=MEMORY in it. Dovecot then keeps
	// its index files in the staging copy, which is deleted afterwards.
	src := "maildir:" + filepath.Join(stage, box.Path)
	args := []string{"import", "-s", "-u", box.Login}
	if utf8 {
		// Dovecot 2.4 reads the stage's folder directories as modified
		// UTF-7 unless told otherwise, and then leaves every folder whose
		// UTF-8 name is not ASCII out of the import, exiting 0. -p applies
		// to the source only; Dovecot 2.3 has no -p (and no such setting).
		args = append(args, "-p", "mailbox_list_utf8=yes")
	}
	// "--" ends doveadm's options: the folder is the customer's, and one
	// starting with - must be read as a name, never as an option.
	args = append(args, "--", src, target)
	if req.Folder == "" {
		args = append(args, "all")
	} else {
		args = append(args, "mailbox", folder)
	}
	_, impErr, err := doveadmRun(ctx, env, args...)
	if err == nil {
		// doveadm import exits 0 when it cannot read the source and only logs an
		// error naming it. Other Error lines (for example Dovecot repairing a
		// corrupt cache in the live mailbox) do not mean the import failed.
		if lines := errorLinesMentioning(impErr, stage); len(lines) > 0 {
			err = fmt.Errorf("doveadm import reported errors reading the restored copy despite exit 0: %s", strings.Join(lines, "; "))
		}
	}
	if err == nil {
		// Exit 0 does not mean everything arrived (a folder Dovecot did not
		// recognise, a duplicate it renamed): count what did, folder by folder.
		res.Messages, err = verifyImport(ctx, env, box.Login, target, separator(env.Cfg.MailFolderPrefix), expect, snap.Short())
	}
	if err != nil {
		// The target did not exist before this run, so whatever is there now is ours to remove.
		// The import may have failed because ctx was cancelled, so clean up on a fresh, bounded context.
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		_, derr := doveadm(cctx, env, "mailbox", "delete", "-r", "-s", "-u", box.Login, "--", target)
		var ee *exec.ExitError
		if errors.As(derr, &ee) && ee.ExitCode() == exitMailboxMissing {
			derr = nil // the import failed before creating the folder: already clean
		}
		var short shortfall
		if errors.As(err, &short) {
			if derr != nil {
				return res, fmt.Errorf("%v; removing the incomplete folder %q also failed: %v", err, target, derr)
			}
			return res, fmt.Errorf("%v; the incomplete folder %q was removed, so nothing was restored", err, target)
		}
		if derr != nil {
			return res, fmt.Errorf("%v; removing the partial folder %s also failed: %v", err, target, derr)
		}
		return res, err
	}
	return res, nil
}

// utf8FolderNames asks Dovecot whether it stores folder names in UTF-8
// (mailbox_list_utf8 = yes, as Plesk's Dovecot 2.4 does), which the
// staged copy, taken from those directories, then needs too. Both 2.3
// and 2.4 exit 0 for a setting they do not know, with an empty line, so
// only the answer "yes" counts. `doveadm config` is doveconf, so no second
// binary is configured. When Dovecot cannot be asked, the restore stops:
// a wrong guess loses folders or restores them under other names.
func utf8FolderNames(ctx context.Context, env job.Env) (bool, error) {
	out, err := doveadm(ctx, env, "config", "-h", "mailbox_list_utf8")
	if err != nil {
		return false, fmt.Errorf("cannot tell whether Dovecot stores folder names in UTF-8 (doveadm config -h mailbox_list_utf8): %v; nothing was restored", err)
	}
	return strings.TrimSpace(string(out)) == "yes", nil
}

// separator is the live namespace's hierarchy separator as the configured
// prefix shows it: "/" when it ends in "/", else Maildir++'s ".". An empty
// prefix does not show it, so verifyImport takes the separator from
// Dovecot's answer and uses this only to name folders when nothing arrived.
func separator(prefix string) string {
	if strings.HasSuffix(prefix, "/") {
		return "/"
	}
	return "."
}

// stagedFolder is one folder of a staged Maildir: its name as Dovecot
// will name it below the restore's target and as doveadm import selects
// it in the stage (INBOX, Sent, Work.Projects: always "." between levels
// here; see name), its directory, and how many messages it holds.
type stagedFolder struct {
	Source   string
	Dir      string // the directory in the staged Maildir: "" for INBOX, else "." + its name on disk
	Messages int
}

// name is the folder's name below the target with sep between levels.
func (f stagedFolder) name(sep string) string { return strings.ReplaceAll(f.Source, ".", sep) }

// key is the folder's name as Dovecot tells folders apart: INBOX in any
// case is INBOX.
func (f stagedFolder) key() string {
	if strings.EqualFold(f.Source, "INBOX") {
		return "INBOX"
	}
	return f.Source
}

// sameName returns, for each folder name that more than one staged
// directory maps to, those directories in byte order. Dovecot brings back
// at most one of them under that name (a raw UTF-8 ".Träger" beside
// ".Tr&AOQ-ger" on a store that is not UTF-8, a ".INBOX" beside the
// Maildir's own INBOX), so the count of what arrived could not tell one
// from the other: such a restore is refused before the import.
func sameName(staged []stagedFolder) map[string][]string {
	dirs := map[string][]string{}
	for _, f := range staged {
		dirs[f.key()] = append(dirs[f.key()], f.Dir)
	}
	out := map[string][]string{}
	for k, d := range dirs {
		if len(d) > 1 {
			sort.Strings(d)
			out[k] = d
		}
	}
	return out
}

func twoFolders(short, login, name string, dirs []string) error {
	q := make([]string, len(dirs))
	for i, d := range dirs {
		q[i] = strconv.Quote(d)
	}
	n := strconv.Itoa(len(dirs))
	if len(dirs) == 2 {
		n = "two"
	}
	return fmt.Errorf("snapshot %s of %s holds %s folders that Dovecot names %q (directories %s); nothing was restored",
		short, login, n, name, strings.Join(q[:len(q)-1], ", ")+" and "+q[len(q)-1])
}

// prepareStage lists the folders of the staged Maildir at maildir (the
// Maildir itself for INBOX, and every directory "." + name; symlinks are
// not followed) and counts the messages in cur/ and new/ of each: regular
// files not starting with ".", as Dovecot reads them. It also leaves one
// file per message. A message is its base name (the part of the file
// name before ":"); a backup taken while Dovecot renamed a file (a flag
// change, or the move from new/ to cur/) can hold it twice, and Dovecot
// would then rename one copy in the stage and leave it out of the import,
// exiting 0. The file kept is the one in cur/ with the most flags (then
// the last name); the others are removed from the stage, so the count is
// the number of messages and the same number must arrive.
//
// utf8 says the directory names are the folder names (mailbox_list_utf8);
// otherwise they are modified UTF-7 and decoded, as Dovecot decodes them.
// It runs as root on the stage before it is handed to the mail user;
// Run has checked that maildir is a directory reached without a symlink.
func prepareStage(maildir string, utf8 bool) ([]stagedFolder, error) {
	entries, err := os.ReadDir(maildir)
	if err != nil {
		return nil, fmt.Errorf("reading the restored copy: %w", err)
	}
	dirs := []string{""}
	for _, e := range entries {
		n := e.Name()
		if strings.HasPrefix(n, ".") && n != "." && n != ".." && e.Type().IsDir() {
			dirs = append(dirs, n)
		}
	}
	var out []stagedFolder
	for _, d := range dirs {
		n, err := dedupeFolder(filepath.Join(maildir, d))
		if err != nil {
			return nil, err
		}
		f := stagedFolder{Source: "INBOX", Dir: d, Messages: n}
		if d != "" {
			f.Source = d[1:]
			if !utf8 {
				if dec, ok := decodeMUTF7(f.Source); ok {
					f.Source = dec
				}
			}
		}
		out = append(out, f)
	}
	return out, nil
}

// dedupeFolder counts the messages of one staged folder and removes the
// extra files of a message held twice (see prepareStage).
func dedupeFolder(dir string) (int, error) {
	type file struct{ sub, name string }
	keep := map[string]file{}
	var extra []file
	better := func(a, b file) bool { // a is better than b
		if a.sub != b.sub {
			return a.sub == "cur"
		}
		fa, fb := flagsOf(a.name), flagsOf(b.name)
		if len(fa) != len(fb) {
			return len(fa) > len(fb)
		}
		return a.name > b.name
	}
	for _, sub := range []string{"cur", "new"} {
		p := filepath.Join(dir, sub)
		if fi, err := os.Lstat(p); err != nil || !fi.IsDir() {
			continue
		}
		entries, err := os.ReadDir(p)
		if err != nil {
			return 0, fmt.Errorf("reading the restored copy: %w", err)
		}
		for _, e := range entries {
			if !e.Type().IsRegular() || strings.HasPrefix(e.Name(), ".") {
				continue
			}
			f := file{sub, e.Name()}
			base, _, _ := strings.Cut(f.name, ":")
			old, seen := keep[base]
			switch {
			case !seen:
				keep[base] = f
			case better(f, old):
				keep[base] = f
				extra = append(extra, old)
			default:
				extra = append(extra, f)
			}
		}
	}
	for _, f := range extra {
		if err := os.Remove(filepath.Join(dir, f.sub, f.name)); err != nil {
			return 0, fmt.Errorf("removing a second copy of a message from the restored copy: %w", err)
		}
	}
	return len(keep), nil
}

// flagsOf is the flag letters of a Maildir file name ("FS" in "x:2,FS").
func flagsOf(name string) string {
	_, info, ok := strings.Cut(name, ":")
	if !ok {
		return ""
	}
	_, flags, _ := strings.Cut(info, ",")
	return flags
}

// selectFolder finds folder (a name in the stage's namespace, see
// sourceFolder) among the staged folders.
func selectFolder(staged []stagedFolder, folder, prefix string) (stagedFolder, bool) {
	if strings.HasSuffix(prefix, "/") {
		folder = strings.ReplaceAll(folder, "/", ".")
	}
	for _, f := range staged {
		if f.Source == folder || (f.Source == "INBOX" && strings.EqualFold(folder, "INBOX")) {
			return f, true
		}
	}
	return stagedFolder{}, false
}

// shortfall is the error of an import that brought in fewer messages than
// were staged.
type shortfall struct{ msg string }

func (s shortfall) Error() string { return s.msg }

// verifyImport compares, folder by folder, what arrived under target
// with what was staged, and returns the number of messages under target.
// Any folder with fewer messages than staged fails the restore, naming
// each such folder and its counts.
//
// It asks for target* and takes the hierarchy separator from the answer:
// the character after target in a folder below it ("." on Plesk, "/" for
// a namespace with separator = /, which an empty prefix does not show).
// Run refused a target that already existed, so every folder named
// target, then "." or "/", then more is this restore's; another name
// starting with target is not, and is not counted. sep names the
// folders when nothing arrived below target.
func verifyImport(ctx context.Context, env job.Env, login, target, sep string, expect []stagedFolder, short string) (int, error) {
	status, err := doveadm(ctx, env, "-f", "tab", "mailbox", "status", "-u", login, "--", "messages", target+"*")
	if err != nil {
		return 0, err
	}
	got := map[string]int{}
	total := 0
	seen := false
	sc := bufio.NewScanner(bytes.NewReader(status))
	nameCol, countCol := -1, -1
	for first := true; sc.Scan(); first = false {
		cols := strings.Split(sc.Text(), "\t")
		if first {
			for i, c := range cols {
				switch c {
				case "mailbox":
					nameCol = i
				case "messages":
					countCol = i
				}
			}
			if nameCol < 0 || countCol < 0 {
				return 0, fmt.Errorf("doveadm mailbox status for %s did not answer with a mailbox and messages header: %q", login, sc.Text())
			}
			continue
		}
		if len(cols) <= nameCol || len(cols) <= countCol {
			return 0, fmt.Errorf("doveadm mailbox status for %s answered a line without its columns: %q", login, sc.Text())
		}
		n, err := strconv.Atoi(cols[countCol])
		if err != nil {
			return 0, fmt.Errorf("doveadm mailbox status for %s answered %q for messages", login, cols[countCol])
		}
		rest, ok := strings.CutPrefix(cols[nameCol], target)
		switch {
		case !ok:
			continue
		case rest == "":
			total += n
			continue
		case len(rest) < 2 || (rest[0] != '.' && rest[0] != '/'):
			continue
		}
		if !seen {
			sep, seen = rest[:1], true
		}
		// The staged name has "." between levels.
		f := stagedFolder{Source: strings.ReplaceAll(rest[1:], rest[:1], ".")}
		got[f.key()] += n
		total += n
	}
	if err := sc.Err(); err != nil {
		return 0, fmt.Errorf("reading doveadm mailbox status for %s: %w", login, err)
	}
	var missing []string
	for _, f := range expect {
		if n := got[f.key()]; n < f.Messages {
			missing = append(missing, fmt.Sprintf("%q %d of %d", f.name(sep), n, f.Messages))
		}
	}
	if len(missing) > 0 {
		return 0, shortfall{fmt.Sprintf("the restore of %s brought back fewer messages than snapshot %s holds: %s", login, short, strings.Join(missing, ", "))}
	}
	return total, nil
}

// sourceFolder is the name of folder in the staged copy. doveadm import
// opens that copy with Dovecot's default namespace, so its folders carry no
// prefix ("Sent", where the live mailbox on Plesk says "INBOX.Sent"); a
// folder given with the live prefix loses it. "INBOX" stays "INBOX".
func sourceFolder(folder, prefix string) string {
	if prefix != "" && strings.HasPrefix(folder, prefix) && len(folder) > len(prefix) {
		return folder[len(prefix):]
	}
	return folder
}

// fchownat and fchown change owners in chownStage; variables so that a
// test can record each call (and act between calls) without root.
var (
	fchownat = syscall.Fchownat
	fchown   = syscall.Fchown
)

// chownStage hands the mail staging tree at stage to uid:gid, so that
// doveadm, running as the mail user, can read it. Once a directory is the
// mail user's, they can rename entries in it and put symlinks in their
// place. So the walk works through directory descriptors (openat with
// O_DIRECTORY|O_NOFOLLOW, then fchownat with AT_SYMLINK_NOFOLLOW for
// what is not a directory) and changes children before their parent, the
// stage root last: until the walk is done, every directory above the one
// being changed is still root's mode 0700 staging, which the mail user
// cannot enter. A directory swapped for a symlink is never followed; the
// symlink itself is changed.
func chownStage(stage string, uid, gid int) error {
	fd, err := syscall.Open(stage, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return fmt.Errorf("mail staging %s: %w", stage, err)
	}
	defer syscall.Close(fd)
	if err := chownChildren(fd, stage, uid, gid); err != nil {
		return err
	}
	if err := fchown(fd, uid, gid); err != nil {
		return fmt.Errorf("chown %s: %w", stage, err)
	}
	return nil
}

// chownChildren changes the owner of everything in the directory open at
// dirfd (path is for messages only), deepest first.
func chownChildren(dirfd int, path string, uid, gid int) error {
	dup, err := syscall.Dup(dirfd)
	if err != nil {
		return err
	}
	d := os.NewFile(uintptr(dup), path)
	names, err := d.Readdirnames(-1)
	d.Close()
	if err != nil {
		return fmt.Errorf("reading %s: %w", path, err)
	}
	for _, name := range names {
		p := filepath.Join(path, name)
		cfd, err := syscall.Openat(dirfd, name, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
		switch {
		case err == nil:
			err = chownChildren(cfd, p, uid, gid)
			if err == nil {
				err = fchown(cfd, uid, gid)
			}
			syscall.Close(cfd)
		case errors.Is(err, syscall.ENOTDIR) || errors.Is(err, syscall.ELOOP):
			// Not a directory, or a symlink: change the entry itself.
			err = fchownat(dirfd, name, uid, gid, unix_AT_SYMLINK_NOFOLLOW)
		}
		if err != nil {
			return fmt.Errorf("chown %s: %w", p, err)
		}
	}
	return nil
}

// stagedFolderExists reports whether folder (a name in the staged copy's
// default namespace, see sourceFolder) is in the restored Maildir at
// maildir, a path below stage. In the Maildir++ layout INBOX is the
// Maildir itself and every other folder is a directory "." + its name,
// with "." between levels and non-ASCII names in modified UTF-7 (RFC
// 3501); a prefix ending in "/" means the live namespace separates levels
// with "/".
//
// The folder is the customer's free text, and the lookup runs as root, so
// it never leaves the staged Maildir: a name that would not be one
// directory entry in it ("/" left after the mapping, or ".." or "." as the
// entry) is not there, and the walk from stage down to the folder opens
// each directory with O_NOFOLLOW, so no symlink is followed.
func stagedFolderExists(stage, maildir, folder, prefix string) bool {
	if strings.EqualFold(folder, "INBOX") {
		return true
	}
	names := []string{folder}
	if strings.HasSuffix(prefix, "/") {
		names = append(names, strings.ReplaceAll(folder, "/", "."))
	}
	for _, n := range names {
		for _, enc := range []string{n, encodeMUTF7(n)} {
			entry := "." + enc
			if strings.ContainsRune(entry, '/') || entry == ".." {
				continue
			}
			if dirExistsNoFollow(stage, filepath.Join(maildir, entry)) {
				return true
			}
		}
	}
	return false
}

// dirExistsNoFollow reports whether rel, a path below root, is a directory
// reached without following any symlink and without leaving root: each
// component is opened with openat(O_DIRECTORY|O_NOFOLLOW) from the one
// before, and "." and ".." components are refused.
func dirExistsNoFollow(root, rel string) bool {
	fd, err := syscall.Open(root, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return false
	}
	for _, c := range strings.Split(rel, "/") {
		if c == "" {
			continue
		}
		if c == "." || c == ".." {
			syscall.Close(fd)
			return false
		}
		next, err := syscall.Openat(fd, c, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
		syscall.Close(fd)
		if err != nil {
			return false
		}
		fd = next
	}
	syscall.Close(fd)
	return true
}

// encodeMUTF7 encodes s as IMAP modified UTF-7 (RFC 3501 5.1.3), as
// Dovecot names non-ASCII folders on disk: printable ASCII stays, "&"
// becomes "&-", anything else is UTF-16BE in modified base64 between "&"
// and "-".
func encodeMUTF7(s string) string {
	const b64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+,"
	var out strings.Builder
	var run []rune
	flush := func() {
		if len(run) == 0 {
			return
		}
		var b []byte
		for _, u := range utf16.Encode(run) {
			b = append(b, byte(u>>8), byte(u))
		}
		out.WriteByte('&')
		for i := 0; i < len(b); i += 3 {
			var n uint32
			k := len(b) - i
			if k > 3 {
				k = 3
			}
			for j := 0; j < 3; j++ {
				n <<= 8
				if j < k {
					n |= uint32(b[i+j])
				}
			}
			for j := 0; j < k+1; j++ {
				out.WriteByte(b64[(n>>(18-6*j))&63])
			}
		}
		out.WriteByte('-')
		run = nil
	}
	for _, r := range s {
		switch {
		case r == '&':
			flush()
			out.WriteString("&-")
		case r >= 0x20 && r <= 0x7e:
			flush()
			out.WriteRune(r)
		default:
			run = append(run, r)
		}
	}
	flush()
	return out.String()
}

// decodeMUTF7 decodes IMAP modified UTF-7 (RFC 3501 5.1.3), the reverse
// of encodeMUTF7. It reports false for a string that is not valid
// modified UTF-7, including a base64 run that encodes printable ASCII or
// follows another run directly, which Dovecot does not decode either.
func decodeMUTF7(s string) (string, bool) {
	const b64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+,"
	var out strings.Builder
	runEnd := -1 // the index just after the last base64 run
	for i := 0; i < len(s); i++ {
		c := s[i]
		if c < 0x20 || c > 0x7e {
			return "", false
		}
		if c != '&' {
			out.WriteByte(c)
			continue
		}
		end := strings.IndexByte(s[i+1:], '-')
		if end < 0 {
			return "", false
		}
		run := s[i+1 : i+1+end]
		start := i
		i += end + 1
		if run == "" {
			out.WriteByte('&')
			continue
		}
		if start == runEnd {
			return "", false // two runs side by side are one run
		}
		runEnd = i + 1
		var bits, n uint32
		var b []byte
		for j := 0; j < len(run); j++ {
			v := strings.IndexByte(b64, run[j])
			if v < 0 {
				return "", false
			}
			bits = bits<<6 | uint32(v)
			n += 6
			if n >= 8 {
				n -= 8
				b = append(b, byte(bits>>n))
				bits &= 1<<n - 1
			}
		}
		if bits != 0 || len(b) == 0 || len(b)%2 != 0 {
			return "", false
		}
		u := make([]uint16, len(b)/2)
		for j := range u {
			u[j] = uint16(b[2*j])<<8 | uint16(b[2*j+1])
		}
		for _, r := range utf16.Decode(u) {
			// RFC 3501 5.1.3: a printable ASCII character always stands
			// for itself, and Dovecot refuses a name that encodes one.
			if r == unicode.ReplacementChar || (r >= 0x20 && r <= 0x7e) {
				return "", false
			}
			out.WriteRune(r)
		}
	}
	return out.String(), true
}
