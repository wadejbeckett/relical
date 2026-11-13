package job

import (
	"context"
	"errors"
	"io/fs"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
)

// CommonExcludes are Dovecot's rebuildable index and cache files.
var CommonExcludes = []string{"**/dovecot.index*", "**/dovecot.list.index*"}

// Mailboxes lists the mailboxes of every mail domain of the subscription.
// A mail domain with no mail directory has no mailboxes.
func (e Env) Mailboxes(sub inventory.Subscription) ([]locator.Mailbox, error) {
	all := []locator.Mailbox{}
	for _, d := range sub.MailDomains {
		boxes, err := e.Locator.Mailboxes(d)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			return nil, err
		}
		all = append(all, boxes...)
	}
	return all, nil
}

// ArchivedByArchive returns the mail domains of sub that the mail unit
// leaves to their email archive (plan 5.8): a domain is left out only
// while exactly one archive that is not retired carries its GUID (the
// subscription's valid archive settings list it) and that archive's
// summary.json says it is active with its first pass complete, and the
// inventory this run loaded lists the domain active. Anything that cannot
// be read (an owner file included: it may be a second carrier of the same
// binding, and the archive copy refuses while one cannot be read), a
// duplicate binding, a frozen, held or purged archive, a domain the
// inventory lists frozen before the next lifecycle evaluation records it,
// a first pass still running, an open alarm of the archive (a replaced or
// rolled-back repository, damage found by the check: an administrator
// must resolve it) or no successful run for twice the interval keeps the
// domain in the mail backup, so neither switching archiving on or off
// nor an archive that has stopped copying opens a window without one.
func (e Env) ArchivedByArchive(sub inventory.Subscription) map[string]bool {
	out := map[string]bool{}
	if sub.Archive == nil || sub.ArchiveInvalid != "" || len(sub.Archive.Domains) == 0 {
		return out
	}
	owners, problems, err := keys.ArchiveOwners(e.Cfg.KeysDir)
	if err != nil || len(problems) > 0 {
		return out
	}
	carriers := map[string][]string{}
	for _, o := range owners {
		if !o.IsRetired() {
			carriers[o.Binding] = append(carriers[o.Binding], o.AID)
		}
	}
	for _, d := range sub.Archive.Domains {
		aids := carriers[d.GUID]
		if len(aids) != 1 || d.State != "active" || len(d.FrozenBy) > 0 {
			continue
		}
		s, err := index.ReadSummary(filepath.Join(e.Cfg.StateDir, "archive", aids[0], index.SummaryName))
		if err == nil && s.AID == aids[0] && s.State == "active" && s.FirstPassComplete && s.Alarms == 0 &&
			copiedRecently(s.LastSuccess, sub.Archive.IntervalHours, e.Now()) {
			out[d.Name] = true
		}
	}
	return out
}

// copiedRecently reports whether an archive's last successful run (its
// summary's last_success) is within twice its interval of now: an archive
// that has not copied for longer (its destination full or unreachable,
// a run of failures) keeps no new mail, so the mail unit keeps the
// domain. An interval the inventory does not give is 24 hours, the
// archive's default.
func copiedRecently(lastSuccess *string, intervalHours int, now time.Time) bool {
	if lastSuccess == nil {
		return false
	}
	t, err := time.Parse(time.RFC3339, *lastSuccess)
	if err != nil {
		return false
	}
	if intervalHours <= 0 {
		intervalHours = 24
	}
	return now.Sub(t) <= 2*time.Duration(intervalHours)*time.Hour
}

// backupMailboxes lists the mailboxes the 0.3.0 mail unit backs up:
// those of every mail domain the subscription's archives do not cover
// (ArchivedByArchive), and the archived domains it left out. A job's run
// never calls it: a job's mail leaves no domain to its archive.
func (e Env) backupMailboxes(sub inventory.Subscription) ([]locator.Mailbox, []string, error) {
	archived := e.ArchivedByArchive(sub)
	if len(archived) == 0 {
		boxes, err := e.Mailboxes(sub)
		return boxes, nil, err
	}
	rest := sub
	rest.MailDomains = nil
	var left []string
	for _, d := range sub.MailDomains {
		if archived[d] {
			left = append(left, d)
			continue
		}
		rest.MailDomains = append(rest.MailDomains, d)
	}
	sort.Strings(left)
	boxes, err := e.Mailboxes(rest)
	return boxes, left, err
}

// archivedNote says which mail domains the mail unit left to their
// archive.
func archivedNote(left []string) string {
	return "left to their email archive: " + strings.Join(left, ", ")
}

// NoMailboxesNote is the note of a mail backup of a subscription whose
// mail domains have no mailbox.
const NoMailboxesNote = "no mailboxes"

// BackupMail backs up the subscription's mail, across all its mail
// domains, into one snapshot tagged mail (and, in a job's run, job:<id>
// and relical-job) in the subscription's repository at the run's
// destination. The 0.3.0 run leaves out the domains their email archive
// stores (backupMailboxes); a job's run takes every mailbox of every mail
// domain (Mailboxes), reads no archive summary or owner file, and so
// never leaves a domain to its archive.
func (e Env) BackupMail(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, MailTag, "backup")
	if !e.has(sub, MailTag) {
		res.OK = true
		res.Note = "mail is not among the subscription's features; nothing to back up"
		if e.Job != nil {
			res.Note = "mail is not among the job's sources; nothing to back up"
		}
		return res
	}
	var boxes []locator.Mailbox
	var left []string
	var err error
	if e.Job != nil {
		boxes, err = e.Mailboxes(sub)
	} else {
		boxes, left, err = e.backupMailboxes(sub)
	}
	if err != nil {
		return failed(res, err)
	}
	if len(boxes) == 0 {
		// Panels switch the mail service on by default, so a website-only
		// subscription often has mail domains without a single mailbox.
		res.OK = true
		res.Note = NoMailboxesNote
		if len(left) > 0 {
			res.Note = archivedNote(left)
		}
		return res
	}
	r, err := e.openRepo(ctx, sub)
	if err != nil {
		return failed(res, err)
	}
	paths := []string{}
	excludes := append([]string{}, CommonExcludes...)
	for _, b := range boxes {
		paths = append(paths, b.Path)
		p := GlobEscape(b.Path)
		excludes = append(excludes, p+"/tmp/*", p+"/.*/tmp/*")
	}
	// The parent snapshot is the last mail snapshot of this host with the
	// same tags, whatever its paths: restic's default grouping (host and
	// paths) would read and hash all of the subscription's mail again
	// whenever a mailbox is added or removed. restic takes as parent any
	// snapshot that carries at least these tags. So a job's parent is its
	// own last mail snapshot, never a 0.3.0 one or another job's; but the
	// 0.3.0 run asks only for mail, and in a repository a job also writes
	// to its parent is the newest mail snapshot there, a job's included.
	// That changes nothing stored (a parent only spares re-reading files
	// whose metadata is unchanged, and prune keeps every blob a snapshot
	// holds); the 0.3.0 run's new and changed counts are then measured
	// against the job's copy. The 0.3.0 arguments stay as built.
	sum, err := r.Backup(ctx, paths, e.tags(MailTag), excludes, "--group-by", "host,tags")
	res = saved(res, sum, err)
	if res.OK {
		res.Mailboxes = len(boxes)
		if len(left) > 0 {
			if res.Note != "" {
				res.Note += "; "
			}
			res.Note += archivedNote(left)
		}
	}
	return res
}
