// Package restore restores a mailbox (or one IMAP folder of it) from a
// snapshot into a new folder "Restored <date> <id>" (after the configured
// mail_folder_prefix) through doveadm import.
// It never overwrites existing mail.
package restore

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
	"unicode"

	"github.com/wadejbeckett/relical/core/internal/dovecot"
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

// MailboxLockWait is how long a mail restore waits for the target
// mailbox's lock (job.LockMailbox) before it refuses as busy; a variable
// so that tests can shorten it.
var MailboxLockWait = 2 * time.Minute

var snapshotRE = regexp.MustCompile(`^(latest|[0-9a-f]{8,64})$`)

// pick chooses want among snaps, which are the run's own copies
// (job.Env.Snapshots: a job's only with --job, none of a job's without),
// so "latest" is the newest of them and an id outside them is not found.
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

// mail is the doveadm client of a restore.
func mail(env job.Env) *dovecot.Client {
	return &dovecot.Client{Bin: env.Cfg.DoveadmBin, Env: env.ExtraEnv}
}

// The modified UTF-7 and error-line helpers are dovecot's.
var (
	encodeMUTF7          = dovecot.EncodeMUTF7
	decodeMUTF7          = dovecot.DecodeMUTF7
	errorLinesMentioning = dovecot.ErrorLinesMentioning
)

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
	snaps, err := env.Snapshots(ctx, r, job.MailTag)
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

	// The target mailbox's lock, from before the check that the target is
	// new until the import is checked (and, on failure, removed): two
	// restores into one mailbox would otherwise both find the target new
	// and import into one folder, and the failing one would remove the
	// other's mail; the removal of archived mail stays out meanwhile.
	unlock, err := job.LockMailbox(ctx, env.Cfg.StateDir, box.Login, MailboxLockWait)
	if err != nil {
		if errors.Is(err, job.ErrMailboxBusy) {
			return res, fmt.Errorf("%w; nothing was restored, try again in a few minutes", err)
		}
		return res, err
	}
	defer unlock()

	dv := mail(env)
	// Fail closed: an unread line could name the target folder, so any
	// error of the listing stops the restore.
	if err := dv.List(ctx, box.Login, func(name string) error {
		if strings.HasPrefix(name, target) {
			return fmt.Errorf("folder %q already exists in %s (it may be from an earlier, possibly incomplete restore of this snapshot); delete or rename it to restore this snapshot again", target, box.Login)
		}
		return nil
	}); err != nil {
		return res, err
	}
	utf8, err := utf8FolderNames(ctx, dv)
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
	// With utf8, -p mailbox_list_utf8=yes goes before "--": Dovecot 2.4
	// reads the stage's folder directories as modified UTF-7 unless told
	// otherwise, and then leaves every folder whose UTF-8 name is not ASCII
	// out of the import, exiting 0. -p applies to the source only.
	// The import has no deadline of its own, as before: it takes as long
	// as the mailbox it copies, and the restore's job bounds it.
	im := dovecot.Import{Login: box.Login, Source: filepath.Join(stage, box.Path), Target: target, UTF8: utf8, ErrorScope: stage, Deadline: -1}
	if req.Folder != "" {
		im.Folder = folder
	}
	err = dv.Import(ctx, im)
	if err == nil {
		// Exit 0 does not mean everything arrived (a folder Dovecot did not
		// recognise, a duplicate it renamed): count what did, folder by folder.
		res.Messages, err = verifyImport(ctx, dv, box.Login, target, separator(env.Cfg.MailFolderPrefix), expect, snap.Short())
	}
	if err != nil {
		// The target did not exist before this run, so whatever is there now is ours to remove.
		// The import may have failed because ctx was cancelled, so clean up on a fresh, bounded context.
		cctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), 30*time.Second)
		defer cancel()
		derr := dv.MailboxDelete(cctx, box.Login, target)
		if errors.Is(derr, dovecot.ErrNoMailbox) {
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

// utf8FolderNames asks Dovecot, once per restore, whether it stores
// folder names in UTF-8 (dovecot.ListUTF8), which the staged copy, taken
// from those directories, then needs too. When Dovecot cannot be asked,
// the restore stops: a wrong guess loses folders or restores them under
// other names.
func utf8FolderNames(ctx context.Context, dv *dovecot.Client) (bool, error) {
	yes, err := dv.ListUTF8(ctx)
	if err != nil {
		return false, fmt.Errorf("cannot tell whether Dovecot stores folder names in UTF-8 (doveadm config -h mailbox_list_utf8): %v; nothing was restored", err)
	}
	return yes, nil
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
func verifyImport(ctx context.Context, dv *dovecot.Client, login, target, sep string, expect []stagedFolder, short string) (int, error) {
	status, err := dv.Status(ctx, login, []string{"messages"}, target+"*")
	if err != nil {
		return 0, err
	}
	got := map[string]int{}
	total := 0
	seen := false
	for _, st := range status {
		if st.Name == target {
			total += st.Messages
			continue
		}
		s, rest, ok := dovecot.Below(target, st.Name)
		if !ok {
			continue
		}
		if !seen {
			sep, seen = s, true
		}
		// The staged name has "." between levels.
		f := stagedFolder{Source: strings.ReplaceAll(rest, s, ".")}
		got[f.key()] += st.Messages
		total += st.Messages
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
