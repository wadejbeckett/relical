package archive

// watch.go keeps, per archive, what the report needs across runs and the
// index does not hold (plan 4.4's warnings): since when the archive is
// behind, since when removal is skipped and why, when removal was last
// attempted, what removal removed in the last 24 hours, and on how many
// runs in a row each mailbox had a problem. It is written only under the
// archive's run.lock, at the end of each run (CopyEnv.After), and read by
// `relical report` without a lock.

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/job"
)

const (
	watchName    = "watch.json"
	watchFormat  = "relical-archive-watch"
	watchVersion = 1
)

// watch is watch.json. Times are RFC 3339 UTC, "" when unset.
type watch struct {
	Format               string         `json:"format"`
	Version              int            `json:"version"`
	BehindSince          string         `json:"behind_since"`
	RemovalSkippedSince  string         `json:"removal_skipped_since"`
	RemovalSkippedReason string         `json:"removal_skipped_reason"`
	RemovalAttempted     string         `json:"removal_attempted"`
	Removals             []watchRemoval `json:"removals"`
	MailboxProblems      map[string]int `json:"mailbox_problems"`
}

// watchRemoval is what one run removed.
type watchRemoval struct {
	At      string `json:"at"`
	Removed int    `json:"removed"`
}

func newWatch() *watch {
	return &watch{Format: watchFormat, Version: watchVersion, Removals: []watchRemoval{}, MailboxProblems: map[string]int{}}
}

func (p Paths) watchPath(aid string) string { return filepath.Join(p.Dir(aid), watchName) }

// readWatch reads an archive's watch file; a missing one is a new watch.
func readWatch(p Paths, aid string) (*watch, error) {
	b, err := os.ReadFile(p.watchPath(aid))
	if errors.Is(err, fs.ErrNotExist) {
		return newWatch(), nil
	}
	if err != nil {
		return nil, err
	}
	w := newWatch()
	if err := json.Unmarshal(b, w); err != nil {
		return nil, err
	}
	if w.Format != watchFormat || w.Version != watchVersion {
		return nil, errors.New("not a watch file of this version")
	}
	if w.MailboxProblems == nil {
		w.MailboxProblems = map[string]int{}
	}
	if w.Removals == nil {
		w.Removals = []watchRemoval{}
	}
	return w, nil
}

func parseStamp(s string) (time.Time, bool) {
	if s == "" {
		return time.Time{}, false
	}
	t, err := time.Parse(time.RFC3339, s)
	return t, err == nil
}

func (w *watch) removalAttempted() (time.Time, bool) { return parseStamp(w.RemovalAttempted) }

// mailboxOf is the login a mailbox-level warning of the copy names
// ("mailbox LOGIN: ..." or "mailbox LOGIN, folder ..."), or "".
func mailboxOf(warning string) string {
	rest, ok := strings.CutPrefix(warning, "mailbox ")
	if !ok {
		return ""
	}
	if i := strings.IndexAny(rest, ":,"); i > 0 {
		return rest[:i]
	}
	return ""
}

// update records one run of the archive at now. A run that did not
// complete leaves the mailbox counts as they were, since it did not list
// every mailbox.
func (w *watch) update(res *CopyResult, removal job.Removal, mode string, now time.Time) {
	at := stamp(now)
	if res.BehindBytes > 0 {
		if w.BehindSince == "" {
			w.BehindSince = at
		}
	} else if res.OK() {
		w.BehindSince = ""
	}
	if mode == "copy-delete" && removal.State == job.RemovalSkipped {
		if w.RemovalSkippedSince == "" {
			w.RemovalSkippedSince = at
		}
		w.RemovalSkippedReason = removal.Reason
	} else {
		w.RemovalSkippedSince, w.RemovalSkippedReason = "", ""
	}
	if removal.State == job.RemovalDone || removal.State == job.RemovalStopped {
		w.RemovalAttempted = at
	}
	if removal.Removed > 0 {
		w.Removals = append(w.Removals, watchRemoval{At: at, Removed: removal.Removed})
	}
	kept := w.Removals[:0]
	for _, r := range w.Removals {
		if t, ok := parseStamp(r.At); ok && now.Sub(t) < 24*time.Hour {
			kept = append(kept, r)
		}
	}
	w.Removals = kept
	if res.OK() && res.Skipped == "" && res.Behind == "" {
		seen := map[string]bool{}
		for _, warn := range res.Warnings {
			if l := mailboxOf(warn); l != "" {
				seen[l] = true
			}
		}
		next := map[string]int{}
		for l := range seen {
			next[l] = w.MailboxProblems[l] + 1
		}
		w.MailboxProblems = next
	}
}

// removed24h is what removal removed in the 24 hours before now.
func (w *watch) removed24h(now time.Time) int {
	n := 0
	for _, r := range w.Removals {
		if t, ok := parseStamp(r.At); ok && now.Sub(t) < 24*time.Hour && !t.After(now) {
			n += r.Removed
		}
	}
	return n
}

// problemMailboxes are the mailboxes with a problem on at least runs runs
// in a row, sorted.
func (w *watch) problemMailboxes(runs int) []string {
	var out []string
	for l, n := range w.MailboxProblems {
		if n >= runs {
			out = append(out, l)
		}
	}
	sort.Strings(out)
	return out
}

// writeWatch writes the watch file atomically under the archive's
// run.lock.
func writeWatch(p Paths, lock *RunLock, w *watch) error {
	if err := lock.held(lock.AID()); err != nil {
		return err
	}
	b, err := json.Marshal(w)
	if err != nil {
		return err
	}
	dir := p.Dir(lock.AID())
	f, err := os.CreateTemp(dir, ".watch-*.tmp")
	if err != nil {
		return err
	}
	tmp := f.Name()
	ok := false
	defer func() {
		if !ok {
			os.Remove(tmp)
		}
	}()
	if _, err := f.Write(append(b, '\n')); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp, p.watchPath(lock.AID())); err != nil {
		return err
	}
	ok = true
	return nil
}
