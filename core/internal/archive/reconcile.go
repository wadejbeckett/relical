package archive

// reconcile.go is plan 5.6 steps 2-6: before a run writes anything, the
// archive's index is compared with the snapshots the repository holds.
//
// Nothing is concluded from what a listing does not show unless the
// listing is clean: `restic list snapshots` (the snapshot files, none of
// them loaded) and `restic snapshots --json` (every snapshot restic could
// load, read through no cache) both answered, restic printed no load
// error, and the two name the same snapshots. Only a clean listing can
// make a snapshot lost; a failed one is counted, and its third time in a
// row raises an alarm. Snapshots the repository holds and the index does
// not are imported when a run of this index left them (a kill between
// restic's exit and the batch's commit), and otherwise raise an alarm
// that freezes removal. A host name only chooses between the two alarm
// texts: a snapshot the index knows is accepted whatever host wrote it.
//
// A snapshot that a run of this index may have left and that cannot be
// read this run (its manifest's dump failed, or it is a snapshot file
// the index does not know that a failed listing could not load) stops
// the copy before anything is staged: copying on would archive its
// messages again in a new snapshot, after which the orphan no longer fits
// the index and could only raise index-behind. The next run reads it
// again. Such stops are counted (meta unread_stops); the third in a row
// raises an integrity alarm naming the snapshots, and acknowledging it
// records them in ackedsnap, so the copy goes on without them and their
// messages are archived again (a change from plan 5.6 step 2, where
// copying always continues).

import (
	"bufio"
	"context"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// listingFailureAlarmAt is the count of failed listings in a row that
// raises an integrity alarm (5.6 step 2).
const listingFailureAlarmAt = 3

// unreadStopAlarmAt is the count of runs in a row stopped by an unread
// snapshot of this archive's runs that raises an integrity alarm naming
// it, as a third failed read-back does (5.2 step 4).
const unreadStopAlarmAt = 3

// RepositoryReconciler is plan 5.6 steps 2-6: the Reconciler of the
// archive copy. Step 1 (the repository's config id) is the copy's
// identity check before it, and step 7 (the stage's clean-up) the copy's
// own after it.
type RepositoryReconciler struct{}

// reconciler is one reconcile of one archive.
type reconciler struct {
	r     *Run
	out   *Reconciled
	files map[string]bool            // F: the snapshot files at the backend
	snaps map[string]restic.Snapshot // S: the snapshots restic loaded
	known map[index.SnapID]index.Snapshot
	clean bool
	// unread are the snapshots that stopped the copy this run: unknown to
	// the index, possibly left by a run of it, and not read.
	unread []string
}

// Reconcile compares the archive's index with its repository (5.6 steps
// 2-6). A restic listing command that fails stops the run; everything
// else is a result: warnings, failures (a rollback fails the run, while
// copying goes on) and the alarms raised.
func (RepositoryReconciler) Reconcile(ctx context.Context, r *Run) (Reconciled, error) {
	out := Reconciled{Warnings: []string{}, Failures: []string{}, Stops: []string{}, Alarms: []string{}}
	if r.Created {
		// The repository was initialised by this run: it holds nothing.
		out.CleanListing = true
		return out, nil
	}
	files, err := r.Repo.ListSnapshotFiles(ctx)
	if err != nil {
		return out, fmt.Errorf("restic list snapshots: %w", err)
	}
	listing, err := r.Repo.SnapshotsJSON(ctx)
	if err != nil {
		return out, fmt.Errorf("restic snapshots: %w", err)
	}
	rc := &reconciler{r: r, out: &out, files: map[string]bool{}, snaps: map[string]restic.Snapshot{},
		known: map[index.SnapID]index.Snapshot{}, clean: listing.Clean(files)}
	for _, f := range files {
		rc.files[f] = true
	}
	for _, s := range listing.Snapshots {
		rc.snaps[s.ID] = s
	}
	if err := rc.loadKnown(); err != nil {
		return out, err
	}
	if err := rc.listingState(files, listing); err != nil {
		return out, err
	}
	if err := rc.unloadedUnknown(files); err != nil {
		return out, err
	}
	importsDone, err := rc.unknown(ctx, listing.Snapshots)
	if err != nil {
		return out, err
	}
	if err := rc.unreadState(); err != nil {
		return out, err
	}
	if err := rc.endStaleRuns(); err != nil {
		return out, err
	}
	if err := rc.pending(ctx); err != nil {
		return out, err
	}
	if rc.clean {
		if err := rc.lost(); err != nil {
			return out, err
		}
		if err := rc.recover(ctx); err != nil {
			return out, err
		}
	}
	out.CleanListing = rc.clean && importsDone
	return out, nil
}

func (rc *reconciler) warn(format string, a ...any) {
	rc.out.Warnings = append(rc.out.Warnings, fmt.Sprintf(format, a...))
}

func (rc *reconciler) loadKnown() error {
	return rc.r.Index.View(func(t *index.ReadTx) error {
		return t.ForEachSnapshot(func(s index.Snapshot) error {
			rc.known[s.ID] = s
			return nil
		})
	})
}

// listingState counts a failed listing, or resets the count after a clean
// one (5.6 step 2).
func (rc *reconciler) listingState(files []string, listing restic.SnapshotListing) error {
	if rc.clean {
		return rc.r.Index.UpdateMeta(func(m *index.Meta) error {
			m.ListingFailures = 0
			return nil
		})
	}
	var unreadable []string
	for _, f := range files {
		if _, ok := rc.snaps[f]; !ok {
			unreadable = append(unreadable, f)
		}
	}
	var extra []string
	for id := range rc.snaps {
		if !rc.files[id] {
			extra = append(extra, id)
		}
	}
	sort.Strings(unreadable)
	sort.Strings(extra)
	var n int64
	if err := rc.r.Index.UpdateMeta(func(m *index.Meta) error {
		m.ListingFailures++
		n = m.ListingFailures
		return nil
	}); err != nil {
		return err
	}
	what := plural(len(unreadable), "snapshot file", "snapshot files") + " could not be loaded"
	if len(extra) > 0 {
		what += fmt.Sprintf(", and restic listed %s that is not among the snapshot files", plural(len(extra), "snapshot", "snapshots"))
	}
	if len(listing.LoadErrors) > 0 && len(unreadable) == 0 && len(extra) == 0 {
		what = "restic reported a snapshot it could not load"
	}
	rc.warn("the repository's snapshot list could not be read completely (%s); nothing is concluded from what is missing and removal is skipped this run (%d in a row)", what, n)
	if n != listingFailureAlarmAt {
		return nil
	}
	var ids []index.SnapID
	for _, f := range unreadable {
		if id, err := index.ParseSnapID(f); err == nil {
			ids = append(ids, id)
		}
	}
	errs := listing.LoadErrors
	if len(errs) > 20 {
		errs = errs[:20]
	}
	id, err := raiseAlarm(rc.r.Index, index.AlarmIntegrity, rc.r.Now(),
		fmt.Sprintf("the repository's snapshot list could not be read completely %d runs in a row: %s", n, what),
		map[string]any{"snapshot_files": nonNil(unreadable), "listed_not_files": nonNil(extra), "load_errors": nonNil(errs)}, ids)
	if err != nil {
		return err
	}
	rc.out.Alarms = append(rc.out.Alarms, id)
	return nil
}

// unloadedUnknown stops the copy when a failed listing could not load a
// snapshot file the index does not know (and no acknowledged
// foreign-snapshot alarm named): it may be a snapshot a stopped run of
// this index left, which must be imported before its messages are staged
// again.
func (rc *reconciler) unloadedUnknown(files []string) error {
	if rc.clean {
		return nil
	}
	var unknown []string
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		for _, f := range files {
			if _, ok := rc.snaps[f]; ok {
				continue
			}
			id, err := index.ParseSnapID(f)
			if err == nil {
				if _, ok := rc.known[id]; ok {
					continue
				}
				if _, ok := t.AckedSnapshot(id); ok {
					continue
				}
			}
			unknown = append(unknown, f)
		}
		return nil
	}); err != nil {
		return err
	}
	if len(unknown) == 0 {
		return nil
	}
	sort.Strings(unknown)
	rc.unread = append(rc.unread, unknown...)
	rc.out.Stops = append(rc.out.Stops, fmt.Sprintf("%s unknown to the index could not be loaded (%s); a stopped run of this archive may have written it, so nothing is copied until it can be read",
		plural(len(unknown), "snapshot file", "snapshot files"), strings.Join(unknown, ", ")))
	return nil
}

// unreadState counts the runs in a row that an unread snapshot of this
// archive's runs stopped, or resets the count. From the third, an
// integrity alarm names the snapshots that stopped this run, unless an
// unacknowledged integrity alarm names each of them already (the failed
// listing's, say). Acknowledging it records them in ackedsnap: reconcile
// then leaves them alone and the copy goes on, archiving their messages
// again.
func (rc *reconciler) unreadState() error {
	var n int64
	if err := rc.r.Index.UpdateMeta(func(m *index.Meta) error {
		if len(rc.unread) == 0 {
			m.UnreadStops = 0
		} else {
			m.UnreadStops++
		}
		n = m.UnreadStops
		return nil
	}); err != nil || n < unreadStopAlarmAt {
		return err
	}
	named := map[string]bool{}
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		return t.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 && a.Kind == index.AlarmIntegrity {
				for _, s := range a.Snapshots {
					named[s.String()] = true
				}
			}
			return nil
		})
	}); err != nil {
		return err
	}
	var ids []index.SnapID
	var names []string
	covered := true
	for _, f := range rc.unread {
		if id, err := index.ParseSnapID(f); err == nil {
			ids = append(ids, id)
		}
		names = append(names, f)
		covered = covered && named[f]
	}
	if covered {
		return nil
	}
	sort.Strings(names)
	id, err := raiseAlarm(rc.r.Index, index.AlarmIntegrity, rc.r.Now(),
		fmt.Sprintf("%s that a stopped run of this archive may have written could not be read %d runs in a row, and nothing has been copied since; archive-repair can examine the repository, and acknowledging this alarm lets copying go on without %s (%s messages are then archived again)",
			plural(len(names), "snapshot", "snapshots"), n, pronoun(len(names), "it", "them"), pronoun(len(names), "its", "their")),
		map[string]any{"snapshots": names}, ids)
	if err != nil {
		return err
	}
	rc.out.Alarms = append(rc.out.Alarms, id)
	return nil
}

// pronoun is one for a single thing, many otherwise.
func pronoun(n int, one, many string) string {
	if n == 1 {
		return one
	}
	return many
}

// orphan is a snapshot unknown to the index that carries this
// archive's id and the id of a run this index started.
type orphan struct {
	s     restic.Snapshot
	id    index.SnapID
	rid   string
	batch int
	rseq  uint32
}

// tagValue returns the values of the tags with prefix.
func tagValues(tags []string, prefix string) []string {
	var out []string
	for _, t := range tags {
		if v, ok := strings.CutPrefix(t, prefix); ok {
			out = append(out, v)
		}
	}
	return out
}

// runTag parses the one rid:<run id>.<batch> tag.
func runTag(tags []string) (string, int, bool) {
	v := tagValues(tags, "rid:")
	if len(v) != 1 {
		return "", 0, false
	}
	i := strings.LastIndexByte(v[0], '.')
	if i < 0 {
		return "", 0, false
	}
	rid, n := v[0][:i], v[0][i+1:]
	b, err := strconv.Atoi(n)
	if err != nil || b < 1 || strconv.Itoa(b) != n || !manifest.ValidRID(rid) {
		return "", 0, false
	}
	return rid, b, true
}

func (rc *reconciler) ourHost(host string) bool {
	for _, h := range rc.r.Owner.Hosts {
		if h.ServerID == host {
			return true
		}
	}
	return false
}

// unknown handles the snapshots the repository holds and the index does
// not (5.6 step 3), in run order then batch order (the order of their
// prev links): a run of this index left it, so it is imported from its
// manifest as pending, with no alarm; otherwise it raises index-behind
// (a host of this archive wrote it) or foreign-snapshot. Snapshots named
// by an acknowledged foreign-snapshot alarm are left alone. It reports
// false when a snapshot of this index's runs could not be read this run.
func (rc *reconciler) unknown(ctx context.Context, listed []restic.Snapshot) (bool, error) {
	var orphans []orphan
	var foreign, behind []restic.Snapshot
	acked := map[string]bool{}
	alarmed := map[string]bool{}
	runs := map[string]uint32{}
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		for _, s := range listed {
			id, err := index.ParseSnapID(s.ID)
			if err != nil {
				return fmt.Errorf("restic snapshots: snapshot id %q", s.ID)
			}
			if _, ok := t.AckedSnapshot(id); ok {
				acked[s.ID] = true
			}
		}
		if err := t.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 && (a.Kind == index.AlarmForeignSnapshot || a.Kind == index.AlarmIndexBehind) {
				for _, s := range a.Snapshots {
					alarmed[s.String()] = true
				}
			}
			return nil
		}); err != nil {
			return err
		}
		return t.ForEachRun(func(run index.Run) error {
			runs[run.RID] = run.Rseq
			return nil
		})
	}); err != nil {
		return false, err
	}
	for _, s := range listed {
		id, _ := index.ParseSnapID(s.ID)
		if _, ok := rc.known[id]; ok || acked[s.ID] {
			continue
		}
		aids := tagValues(s.Tags, "aid:")
		if len(aids) != 1 || aids[0] != rc.r.AID {
			foreign = append(foreign, s)
			continue
		}
		if rid, b, ok := runTag(s.Tags); ok {
			if rseq, ok := runs[rid]; ok {
				orphans = append(orphans, orphan{s: s, id: id, rid: rid, batch: b, rseq: rseq})
				continue
			}
		}
		if rc.ourHost(s.Hostname) {
			behind = append(behind, s)
		} else {
			foreign = append(foreign, s)
		}
	}
	sort.Slice(orphans, func(i, j int) bool {
		if orphans[i].rseq != orphans[j].rseq {
			return orphans[i].rseq < orphans[j].rseq
		}
		return orphans[i].batch < orphans[j].batch
	})
	complete := true
	for i, c := range orphans {
		res, why, err := rc.importSnapshot(ctx, c)
		if err != nil {
			return false, err
		}
		switch res {
		case imported:
			rc.warn("snapshot %s, batch %d of run %s, was written before that run stopped and is now recorded from its manifest", c.s.ID, c.batch, c.rid)
		case unread:
			// The orphans after it may continue it (their prev): they are
			// left for the run that reads it, with no alarm.
			complete = false
			rc.out.Stops = append(rc.out.Stops, fmt.Sprintf("snapshot %s of run %s could not be read (%s); it holds messages this archive has not recorded yet, so nothing is copied until it is read and recorded",
				c.s.ID, c.rid, why))
			for _, o := range orphans[i:] {
				rc.unread = append(rc.unread, o.s.ID)
			}
			if left := len(orphans) - i - 1; left > 0 {
				rc.warn("%s of this archive's stopped runs %s left for the run that reads snapshot %s", plural(left, "snapshot", "snapshots"), verbOf(left), c.s.ID)
			}
		case notOurs:
			rc.warn("snapshot %s carries run %s of this archive, but %s", c.s.ID, c.rid, why)
			if rc.ourHost(c.s.Hostname) {
				behind = append(behind, c.s)
			} else {
				foreign = append(foreign, c.s)
			}
		}
		if res == unread {
			break
		}
	}
	if err := rc.alarmUnknown(index.AlarmForeignSnapshot, foreign, alarmed,
		"%s in the repository %s not written by this archive's runs (a copied server or another program writing there)"); err != nil {
		return false, err
	}
	if err := rc.alarmUnknown(index.AlarmIndexBehind, behind, alarmed,
		"%s written by this archive's own hosts %s unknown to its index (an index older than the repository); archive-rebuild rebuilds the index from the repository"); err != nil {
		return false, err
	}
	return complete, nil
}

// alarmUnknown raises one alarm of kind naming the snapshots no
// unacknowledged alarm names yet.
func (rc *reconciler) alarmUnknown(kind string, snaps []restic.Snapshot, alarmed map[string]bool, text string) error {
	var ids []index.SnapID
	var names []string
	hosts := map[string]bool{}
	for _, s := range snaps {
		if alarmed[s.ID] {
			continue
		}
		id, _ := index.ParseSnapID(s.ID)
		ids = append(ids, id)
		names = append(names, s.ID)
		hosts[s.Hostname] = true
	}
	if len(ids) == 0 {
		return nil
	}
	sort.Strings(names)
	hl := make([]string, 0, len(hosts))
	for h := range hosts {
		hl = append(hl, h)
	}
	sort.Strings(hl)
	id, err := raiseAlarm(rc.r.Index, kind, rc.r.Now(), fmt.Sprintf(text, plural(len(ids), "snapshot", "snapshots"), verbOf(len(ids))),
		map[string]any{"snapshots": names, "hosts": hl}, ids)
	if err != nil {
		return err
	}
	rc.out.Alarms = append(rc.out.Alarms, id)
	rc.warn("%s: %s; removal stops until alarm %s is acknowledged, copying goes on", kind, strings.Join(names, ", "), id)
	return nil
}

// verbOf is "is" for one, "are" otherwise.
func verbOf(n int) string {
	if n == 1 {
		return "is"
	}
	return "are"
}

type importResult int

const (
	imported importResult = iota
	unread                // the manifest could not be read this run
	notOurs               // it does not continue this index's runs
)

// importSnapshot records a snapshot a run of this index left before its
// batch commit (5.6 step 3, second case): its manifest, read from the
// repository, must name this archive, the run and batch its tags carry
// and, as prev, a snapshot the index knows (or none while the index knows
// none); it is then recorded as pending exactly as the batch commit would
// have recorded it, and confirmed by step 4.
func (rc *reconciler) importSnapshot(ctx context.Context, c orphan) (importResult, string, error) {
	if len(c.s.Paths) != 1 || !config.CleanAbs(c.s.Paths[0]) {
		return notOurs, "it does not back up one stage directory", nil
	}
	stage := c.s.Paths[0]
	rb, err := rc.r.ReadBack()
	if err != nil {
		return unread, "", err
	}
	tmp := filepath.Join(rc.r.Paths.Dir(rc.r.AID), "reconcile-manifest.jsonl")
	f, err := os.OpenFile(tmp, os.O_RDWR|os.O_CREATE|os.O_TRUNC|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0o600)
	if err != nil {
		return unread, "", err
	}
	defer os.Remove(tmp)
	defer f.Close()
	if err := rb.DumpFile(ctx, c.s.ID, stage+"/"+manifest.ManifestName, f); err != nil {
		if ctx.Err() != nil {
			return unread, "", ctx.Err()
		}
		return unread, "its manifest could not be read: " + err.Error(), nil
	}
	if _, err := f.Seek(0, 0); err != nil {
		return unread, "", err
	}
	h, err := manifest.ReadHeader(f)
	if err != nil {
		if !misfit(err) {
			return unread, "", err
		}
		return notOurs, "its manifest cannot be read: " + err.Error(), nil
	}
	kinds := tagValues(c.s.Tags, "kind:")
	switch {
	case h.Format != manifest.ManifestFormat || h.AID != rc.r.AID || h.Binding != rc.r.Binding:
		return notOurs, "its manifest is of another archive", nil
	case h.RID != c.rid || h.Rseq != c.rseq || h.Batch != c.batch:
		return notOurs, fmt.Sprintf("its manifest names run %s (%d) batch %d", h.RID, h.Rseq, h.Batch), nil
	case len(kinds) != 1 || kinds[0] != h.Kind:
		return notOurs, "its kind tag is not its manifest's kind", nil
	}
	if h.Prev == "" {
		if len(rc.known) > 0 {
			return notOurs, "its manifest names no previous snapshot while the index records some", nil
		}
	} else if prev, err := index.ParseSnapID(h.Prev); err != nil {
		return notOurs, "its manifest names no valid previous snapshot", nil
	} else if _, ok := rc.known[prev]; !ok {
		return notOurs, "its manifest's previous snapshot " + h.Prev + " is unknown to the index", nil
	}
	commit := rc.r.Index.CommitBatch
	if h := rc.r.hooks; h != nil && h.importCommit != nil {
		commit = h.importCommit
	}
	_, err = commit(index.Batch{Snapshot: c.id, Time: c.s.Time.Unix(), Manifest: tmp,
		Pending: &index.Pending{Stage: stage}})
	if err != nil {
		if !misfit(err) {
			return unread, "", err
		}
		return notOurs, "its manifest does not fit the index: " + err.Error(), nil
	}
	if err := rc.loadKnown(); err != nil {
		return imported, "", err
	}
	return imported, "", nil
}

// misfit reports whether err says that a manifest does not fit the index
// (a conflict with what it records, a record it names that the index
// lacks, a manifest of the wrong form), as opposed to a failure to read
// or write it here, which stops the run instead.
func misfit(err error) bool {
	return errors.Is(err, index.ErrConflict) || errors.Is(err, index.ErrNotFound) ||
		errors.Is(err, manifest.ErrInvalid) || errors.Is(err, manifest.ErrTruncated)
}

// endStaleRuns ends as interrupted every run still recorded as running:
// under run.lock no run is, so each was stopped before its end was
// recorded.
func (rc *reconciler) endStaleRuns() error {
	var stale []index.Run
	end := map[uint32]int64{}
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		return t.ForEachRun(func(run index.Run) error {
			if run.Result == index.RunRunning {
				stale = append(stale, run)
			}
			return nil
		})
	}); err != nil {
		return err
	}
	for _, run := range stale {
		end[run.Rseq] = run.Start
		for _, s := range rc.known {
			if s.Rseq == run.Rseq && s.Time > end[run.Rseq] {
				end[run.Rseq] = s.Time
			}
		}
		if err := rc.r.Index.EndRun(run.Rseq, end[run.Rseq], index.RunInterrupted, false); err != nil {
			return err
		}
	}
	return nil
}

// pending confirms every pending snapshot that the listing loaded (5.6
// step 4); one the listing did not load waits for a listing that does.
func (rc *reconciler) pending(ctx context.Context) error {
	var ids []index.SnapID
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		return t.ForEachPending(func(p index.Pending) error {
			ids = append(ids, p.Snap)
			return nil
		})
	}); err != nil {
		return err
	}
	for _, id := range ids {
		s, listed := rc.snaps[id.String()]
		if !listed || rc.known[id].State != index.SnapOK {
			continue
		}
		stage := ""
		if len(s.Paths) == 1 && config.CleanAbs(s.Paths[0]) {
			stage = s.Paths[0]
		}
		c, _, err := confirmSnapshot(ctx, rc.r, id, stage, nil)
		if err != nil {
			return err
		}
		rc.out.Confirmed += c.Contents
		rc.out.Alarms = append(rc.out.Alarms, c.Alarms...)
		rc.out.Warnings = append(rc.out.Warnings, c.Warnings...)
	}
	return nil
}

// removedMessage is a message Relical removed whose archived copy was in a
// snapshot the repository no longer holds.
type removedMessage struct {
	Folder   string `json:"folder"`
	GUID     string `json:"message_guid"`
	UID      uint32 `json:"uid"`
	Received string `json:"received"`
	Content  string `json:"content"`
}

// rollbackSample is how many removed messages a repository-rollback alarm
// names itself; the alarm counts them all per mailbox, and the whole list
// is in a file beside the index that it names.
var rollbackSample = 1000

// removedList collects the removed messages of a rollback: each one is
// written as a JSON line to a file in dir as it comes, so neither memory
// nor the alarm grows with their number.
type removedList struct {
	dir     string
	now     time.Time
	f       *os.File
	w       *bufio.Writer
	counts  map[string]int
	sample  map[string][]removedMessage
	sampled int
	path    string
}

type removedLine struct {
	Mailbox string `json:"mailbox"`
	removedMessage
}

func (l *removedList) add(mailbox string, m removedMessage) error {
	if l.f == nil {
		var b [3]byte
		if _, err := rand.Read(b[:]); err != nil {
			return err
		}
		l.path = filepath.Join(l.dir, fmt.Sprintf("rollback-%s-%x.jsonl", l.now.UTC().Format("20060102T150405Z"), b))
		f, err := os.OpenFile(l.path+".tmp", os.O_WRONLY|os.O_CREATE|os.O_EXCL|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0o600)
		if err != nil {
			return err
		}
		l.f, l.w = f, bufio.NewWriterSize(f, 64<<10)
		l.counts, l.sample = map[string]int{}, map[string][]removedMessage{}
	}
	b, err := json.Marshal(removedLine{Mailbox: mailbox, removedMessage: m})
	if err != nil {
		return err
	}
	if _, err := l.w.Write(append(b, '\n')); err != nil {
		return err
	}
	l.counts[mailbox]++
	if l.sampled < rollbackSample {
		l.sample[mailbox] = append(l.sample[mailbox], m)
		l.sampled++
	}
	return nil
}

// total is how many messages were added.
func (l *removedList) total() int {
	n := 0
	for _, c := range l.counts {
		n += c
	}
	return n
}

// finish makes the list durable under its name (fsync, rename, directory
// fsync) and returns the alarm's fields: the sample per mailbox, the
// count per mailbox, and the list's path when there is one.
func (l *removedList) finish() (map[string]any, error) {
	fields := map[string]any{"removed": map[string][]removedMessage{}, "removed_counts": map[string]int{}}
	if l.f == nil {
		return fields, nil
	}
	err := l.w.Flush()
	if err == nil {
		err = l.f.Sync()
	}
	if cerr := l.f.Close(); err == nil {
		err = cerr
	}
	l.f = nil
	if err == nil {
		err = os.Rename(l.path+".tmp", l.path)
	}
	if err == nil {
		err = syncDir(l.dir)
	}
	if err != nil {
		l.removeTmp()
		return nil, err
	}
	fields["removed"], fields["removed_counts"], fields["removed_list"] = l.sample, l.counts, l.path
	return fields, nil
}

// abandon removes a list not yet finished, after a failure. A finished
// list stays: it is a record, and the next rollback writes its own.
func (l *removedList) abandon() {
	if l.f != nil {
		l.f.Close()
		l.f = nil
		l.removeTmp()
	}
}

// removeTmp removes the list's temporary file.
func (l *removedList) removeTmp() {
	tmp := l.path + ".tmp"
	os.Remove(tmp)
}

// syncDir fsyncs a directory, so a rename in it is durable.
func syncDir(dir string) error {
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}

// lost marks lost every snapshot the index records as ok that a clean
// listing does not name, with every content it holds; the folders holding
// their live instances become dirty, so this run archives them again
// (5.6 step 5). One repository-rollback alarm names, per mailbox, the
// messages Relical removed whose copy was in those snapshots (a count per
// mailbox and a sample of rollbackSample; the whole list is written to a
// file beside the index, which the alarm names), and the run fails.
// Nothing else is changed: no repository is initialised and no record is
// dropped.
func (rc *reconciler) lost() error {
	var ids []index.SnapID
	nums := map[uint32]bool{}
	for id, s := range rc.known {
		if s.State == index.SnapOK && !rc.files[id.String()] {
			ids = append(ids, id)
			nums[s.N] = true
		}
	}
	if len(ids) == 0 {
		return nil
	}
	sort.Slice(ids, func(i, j int) bool { return rc.known[ids[i]].N < rc.known[ids[j]].N })
	list := &removedList{dir: rc.r.Paths.Dir(rc.r.AID), now: rc.r.Now()}
	contents := 0
	if err := rc.r.Index.View(func(t *index.ReadTx) error {
		held := map[uint32]index.SHA{}
		if err := t.ForEachContent(func(c index.Content) error {
			if nums[c.Snap] {
				held[c.N] = c.SHA
			}
			return nil
		}); err != nil {
			return err
		}
		contents = len(held)
		folders := map[index.GUID]index.Folder{}
		locals := map[uint32]string{}
		return t.ForEachInstanceAll(func(in index.Instance) error {
			sha, ok := held[in.Content]
			if !ok || (in.GoneWhy != index.GoneRemoved && in.GoneWhy != index.GoneCleanup) {
				return nil
			}
			f, ok := folders[in.FGUID]
			if !ok {
				var err error
				if f, _, err = t.Folder(in.FGUID); err != nil {
					return err
				}
				folders[in.FGUID] = f
			}
			local, ok := locals[f.Mbx]
			if !ok {
				m, _, err := t.Mailbox(f.Mbx)
				if err != nil {
					return err
				}
				if n := len(m.Locals); n > 0 {
					local = m.Locals[n-1]
				} else {
					local = strconv.FormatUint(uint64(f.Mbx), 10)
				}
				locals[f.Mbx] = local
			}
			name := ""
			if n := len(f.Names); n > 0 {
				name = f.Names[n-1]
			}
			return list.add(local, removedMessage{Folder: name, GUID: in.GUID, UID: in.UID,
				Received: *orEmptyTime(in.Received), Content: sha.String()})
		})
	}); err != nil {
		list.abandon()
		return err
	}
	count := list.total()
	fields, err := list.finish()
	if err != nil {
		list.abandon()
		return err
	}
	text := fmt.Sprintf("the repository no longer holds %s the index records (the destination was rolled back or lost files): %s lost",
		plural(len(ids), "snapshot", "snapshots"), plural(contents, "content is", "contents are"))
	if count > 0 {
		text += fmt.Sprintf("; %s that Relical removed may no longer exist anywhere (listed in %s)", plural(count, "message", "messages"), list.path)
	}
	fields["snapshots"] = snapStrings(ids)
	a, err := newAlarm(index.AlarmRollback, rc.r.Now(), text, fields, nil)
	if err != nil {
		list.abandon()
		return err
	}
	aid, err := rc.r.Index.MarkLost(ids, nil, &a)
	if err != nil {
		list.abandon()
		return err
	}
	for _, id := range ids {
		s := rc.known[id]
		s.State = index.SnapLost
		rc.known[id] = s
	}
	rc.out.Alarms = append(rc.out.Alarms, aid)
	rc.out.Failures = append(rc.out.Failures, fmt.Sprintf("%s; the messages still in their mailboxes are archived again by this run, and removal stops until alarm %s is acknowledged", text, aid))
	return nil
}

// recover reads back every snapshot the index records as lost that a
// clean listing names again (5.6 step 6): its contents whose bytes match
// return to confirmed and the snapshot to ok, and the ledger records it.
// A content archived again in another snapshot since stays there.
func (rc *reconciler) recover(ctx context.Context) error {
	var ids []index.SnapID
	for id, s := range rc.known {
		if s.State == index.SnapLost && rc.files[id.String()] {
			ids = append(ids, id)
		}
	}
	sort.Slice(ids, func(i, j int) bool { return rc.known[ids[i]].N < rc.known[ids[j]].N })
	for _, id := range ids {
		if err := rc.recoverOne(ctx, id); err != nil {
			return err
		}
	}
	return nil
}

func (rc *reconciler) recoverOne(ctx context.Context, id index.SnapID) error {
	s := rc.snaps[id.String()]
	if len(s.Paths) != 1 || !config.CleanAbs(s.Paths[0]) {
		rc.warn("snapshot %s is in the repository again but does not back up one stage directory; it stays lost", id)
		return nil
	}
	ps, found, err := loadSnapshot(rc.r.Index, id)
	if err != nil || !found {
		return err
	}
	// Every write below leaves the recovery restartable: the snapshot
	// stays lost, so the next run reads it again, until the one
	// transaction that returns it to ok with its confirmed contents and
	// raises the alarm for the damage found. The ledger line comes before
	// that transaction (a kill between them repeats the line, never loses
	// it).
	at := rc.r.Now()
	var good []index.SHA
	var alarm *index.Alarm
	contents := 0
	if ps.pending {
		c, done, err := confirmSnapshot(ctx, rc.r, id, s.Paths[0], nil)
		if err != nil {
			return err
		}
		rc.out.Alarms = append(rc.out.Alarms, c.Alarms...)
		rc.out.Warnings = append(rc.out.Warnings, c.Warnings...)
		if !done {
			return nil
		}
		rc.afterWrite()
		contents = c.Contents
		rc.out.Confirmed += c.Contents
	} else {
		rb, err := rc.r.ReadBack()
		if err != nil {
			return err
		}
		lostOnes := map[index.SHA]uint64{}
		for sha, size := range ps.expected {
			if ps.state[sha] == index.ContentLost {
				lostOnes[sha] = size
			}
		}
		res, err := readBackSnapshot(ctx, rb, id.String(), s.Paths[0], lostOnes)
		var de *dumpError
		if errors.As(err, &de) {
			rc.warn("snapshot %s is in the repository again but could not be read back (%v); it stays lost and is read again by the next run", id, de)
			return nil
		}
		if err != nil {
			return err
		}
		// A member absent without a restic error is damage, as at
		// confirmation (5.2 step 3): it stays lost and is named.
		var mismatch, missing []string
		for sha := range lostOnes {
			m, present := res.members[sha]
			switch {
			case present && m.good:
				good = append(good, sha)
			case present:
				mismatch = append(mismatch, sha.String())
			default:
				missing = append(missing, sha.String())
			}
		}
		if n := len(mismatch) + len(missing); n > 0 {
			sortStrings(mismatch, missing)
			a, err := newAlarm(index.AlarmIntegrity, at,
				fmt.Sprintf("%s failed read-back (snapshot %s, in the repository again)", plural(n, "content", "contents"), id),
				map[string]any{"snapshot": id.String(), "mismatch": nonNil(mismatch), "missing": nonNil(missing)}, nil)
			if err != nil {
				return err
			}
			alarm = &a
		}
		// Every content in lostOnes is still this snapshot's (loadSnapshot
		// reads only those, under run.lock), so each good one is confirmed.
		contents = len(good)
	}
	if err := AppendLedger(rc.r.Paths, Entry{Event: EventLostRecovered, AID: rc.r.AID, Binding: rc.r.Binding,
		Detail: map[string]string{"snapshot": id.String(), "contents": strconv.Itoa(contents)}}, at); err != nil {
		return err
	}
	rc.afterWrite()
	skipped, aid, err := rc.r.Index.Unlose(id, good, at.Unix(), alarm)
	if err != nil {
		return err
	}
	rc.afterWrite()
	if !ps.pending {
		contents -= len(skipped)
		rc.out.Confirmed += contents
	}
	if aid != "" {
		rc.out.Alarms = append(rc.out.Alarms, aid)
	}
	k := rc.known[id]
	k.State = index.SnapOK
	rc.known[id] = k
	rc.warn("snapshot %s is in the repository again: %s read back and confirmed", id, plural(contents, "content", "contents"))
	return nil
}

// afterWrite is a test's stopping point after a durable write of a
// recovery.
func (rc *reconciler) afterWrite() {
	if h := rc.r.hooks; h != nil && h.recoveryWrite != nil {
		h.recoveryWrite()
	}
}
