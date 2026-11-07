package archive

// rebuild.go is archive-rebuild (plan 5.6, Rebuild): an archive's index
// built again from what its repository holds, the newest checkpoint whose
// trailer validates plus the manifests of the snapshots after it, under
// the archive's run.lock.
//
// Nothing is concluded from a listing that is not clean (5.6 step 2), so
// a rebuild refuses one. Every content a checkpoint or a manifest names is
// taken only if the snapshot holding it lists its file (`restic ls
// --json --recursive <snap> <stage>/c`, through a fresh cache): a
// manifest line alone proves nothing, and a content its snapshot lacks is
// recorded lost, so its live instances are archived again. Every content
// starts pending and is confirmed again by the normal runs (5.2); every
// folder starts dirty, `full_listing_needed` is set and `mode_seen` is
// absent, so removal waits for a full listing, a fresh read-back and, in
// copy and delete mode, a new grace. Every run id found gets its `runs`
// row, so snapshots written under any earlier server id are known and
// never alarm.
//
// The index it replaces is moved aside as index.db.<UTC>.bak, never
// deleted or overwritten. Its alarms (with their acknowledgements), the
// snapshots acknowledged alarms put into `ackedsnap` and a removal
// journal are carried into the rebuilt index: no repository holds them,
// and a rebuild must not lift a freeze on removal or forget an expunge in
// flight. A dry run builds the same file, keeps it beside the index as
// index.db.rebuild-<UTC> and compares the two per mailbox.

import (
	"archive/tar"
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// RebuildCounts are what one side of a rebuild's comparison holds for a
// mailbox, or in total: messages still in the mailbox, contents and
// messages removed by Relical (removal or clean-up).
type RebuildCounts struct {
	LiveMessages int `json:"live_messages"`
	Contents     int `json:"contents"`
	Removed      int `json:"removed"`
}

// RebuildMailbox is one archive mailbox of the comparison. A mailbox only
// one side knows has the other side's counts all 0.
type RebuildMailbox struct {
	Mbx     uint32        `json:"mbx"`
	Login   string        `json:"login"`
	Current RebuildCounts `json:"current"`
	Rebuilt RebuildCounts `json:"rebuilt"`
}

// RebuildTotal sums the comparison. Contents is every content the index
// holds (a content with no message instance included).
type RebuildTotal struct {
	Current RebuildCounts `json:"current"`
	Rebuilt RebuildCounts `json:"rebuilt"`
}

// RebuildResult is what archive-rebuild prints (contract 4.3). Checkpoint
// is the snapshot of the checkpoint used (null when none validated) and
// LaterSnapshots the manifests read after it. Kept is, for a dry run, the
// rebuilt file left beside the index; for a real run, the index it
// replaced, moved aside (null when there was none). Warnings say what the
// rebuild could not use.
type RebuildResult struct {
	Archive        string           `json:"archive"`
	Domain         string           `json:"domain"`
	DryRun         bool             `json:"dry_run"`
	Checkpoint     *string          `json:"checkpoint"`
	LaterSnapshots int              `json:"later_snapshots"`
	Kept           *string          `json:"kept"`
	Mailboxes      []RebuildMailbox `json:"mailboxes"`
	Total          RebuildTotal     `json:"total"`
	Warnings       []string         `json:"warnings"`
}

// RebuildRepo is what a rebuild needs of the archive repository
// (restic.ArchiveRepo).
type RebuildRepo interface {
	ConfigID(ctx context.Context) (string, error)
	ListSnapshotFiles(ctx context.Context) ([]string, error)
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
}

// RebuildEnv is what archive-rebuild runs with: Repo opens the archive's
// repository.
type RebuildEnv struct {
	Paths Paths
	Repo  func(o keys.Owner) (RebuildRepo, error)
	Now   func() time.Time
}

// RebuildLockWait is how long archive-rebuild waits for the archive's
// run.lock; a variable so that tests can shorten it.
var RebuildLockWait = 2 * time.Minute

// Rebuild runs archive-rebuild for the archive named by aid or domain.
func Rebuild(ctx context.Context, env RebuildEnv, aid, domain string, dryRun bool) (RebuildResult, error) {
	o, err := FindArchive(env.Paths, aid, domain)
	if err != nil {
		return RebuildResult{}, err
	}
	if _, err := keys.ArchiveKeyPath(env.Paths.Keys, o.AID); err != nil {
		return RebuildResult{}, err
	}
	lock, err := LockRun(env.Paths, o.AID, RebuildLockWait)
	if errors.Is(err, ErrBusy) {
		return RebuildResult{}, fmt.Errorf("archive %s is busy: another relical process held its run.lock for more than %s; nothing was rebuilt, try again in a few minutes", o.AID, RebuildLockWait)
	}
	if err != nil {
		return RebuildResult{}, err
	}
	defer lock.Release()
	repo, err := env.Repo(o)
	if err != nil {
		return RebuildResult{}, err
	}
	return rebuildLocked(ctx, env.Paths, o, lock, repo, env.Now(), dryRun)
}

// rebuildStamp is the UTC time in the names of a rebuild's files.
func rebuildStamp(t time.Time) string { return t.UTC().Format("20060102T150405Z") }

// rebuildSnap is one snapshot of this archive in a clean listing.
type rebuildSnap struct {
	id    index.SnapID
	s     restic.Snapshot
	stage string
	kind  string
	rid   string
	batch int
	// packed is what the snapshot's backup added to the repository, from
	// the summary restic stores in it (0 when it has none).
	packed uint64
}

// rebuilder is one rebuild of one archive.
type rebuilder struct {
	ctx  context.Context
	p    Paths
	o    keys.Owner
	repo RebuildRepo
	rb   *restic.ReadBack
	now  time.Time
	work string
	res  *RebuildResult
	held heldSet
}

func (b *rebuilder) warn(format string, a ...any) {
	b.res.Warnings = append(b.res.Warnings, fmt.Sprintf(format, a...))
}

// rebuildLocked rebuilds archive o's index under its run.lock l, which the
// caller holds (archive-rebuild, or a run that found index.db missing).
func rebuildLocked(ctx context.Context, p Paths, o keys.Owner, l *RunLock, repo RebuildRepo, now time.Time, dryRun bool) (RebuildResult, error) {
	res := RebuildResult{Archive: o.AID, Domain: o.DomainName, DryRun: dryRun, Mailboxes: []RebuildMailbox{}, Warnings: []string{}}
	if err := l.held(o.AID); err != nil {
		return res, err
	}
	b := &rebuilder{ctx: ctx, p: p, o: o, repo: repo, now: now, res: &res}
	cur, err := b.current()
	if err != nil {
		return res, err
	}
	repoID, err := repo.ConfigID(ctx)
	if err != nil {
		return res, fmt.Errorf("archive %s: restic cat config: %w; nothing was rebuilt", o.AID, err)
	}
	if cur.meta != nil && cur.meta.RepoID != "" && cur.meta.RepoID != repoID {
		return res, fmt.Errorf("archive %s: the repository at the destination (%s) is not the one its index records (%s); nothing was rebuilt", o.AID, repoID, cur.meta.RepoID)
	}
	var acked map[index.SnapID]string
	if cur.carried != nil {
		acked = cur.carried.Acked
	}
	snaps, err := b.listing(acked)
	if err != nil {
		return res, err
	}
	rb, err := repo.ReadBack()
	if err != nil {
		return res, err
	}
	defer rb.Close()
	b.rb = rb
	stamp := rebuildStamp(now)
	b.work = filepath.Join(p.Dir(o.AID), "rebuild-"+stamp+".work")
	if err := os.Mkdir(b.work, 0o700); err != nil {
		return res, fmt.Errorf("archive %s: the rebuild's work directory: %w", o.AID, err)
	}
	defer removeInState(p, o.AID, b.work)

	cp, through := b.checkpoint(snaps)
	later, err := b.later(snaps, cp, through)
	if err != nil {
		return res, err
	}
	if err := b.listContents(snaps); err != nil {
		return res, err
	}
	name := "index.db.rebuild-" + stamp
	path := filepath.Join(p.Dir(o.AID), name)
	if err := index.Create(path, b.meta(cur.meta, repoID)); err != nil {
		return res, fmt.Errorf("archive %s: the rebuilt index %s: %w; nothing was rebuilt", o.AID, name, err)
	}
	keep := false
	defer func() {
		if !keep {
			removeInState(p, o.AID, path)
		}
	}()
	rr, err := index.Replay(path, cp, later, index.ReplayOptions{Holds: b.held.holds, List: b.held.list, Now: now.Unix()})
	if err != nil {
		return res, fmt.Errorf("archive %s: rebuilding the index: %w; nothing was rebuilt", o.AID, err)
	}
	b.replayWarnings(rr)
	if cur.carried != nil {
		if err := index.NewWriter(path).Carry(*cur.carried); err != nil {
			return res, fmt.Errorf("archive %s: carrying the alarms into the rebuilt index: %w; nothing was rebuilt", o.AID, err)
		}
	}
	if cp != nil {
		id := cp.Snapshot.String()
		res.Checkpoint = &id
	}
	res.LaterSnapshots = len(later)
	var rebuilt map[uint32]mailboxCount
	var rebuiltTotal RebuildCounts
	if err := index.NewWriter(path).View(func(r *index.ReadTx) error {
		var err error
		rebuilt, rebuiltTotal, err = countIndex(r)
		return err
	}); err != nil {
		return res, err
	}
	res.Mailboxes, res.Total = compare(cur.counts, cur.total, rebuilt, rebuiltTotal)
	if dryRun {
		keep = true
		res.Kept = &name
		return res, syncDir(p.Dir(o.AID))
	}
	live := p.Index(o.AID)
	if cur.exists {
		bak := "index.db." + stamp + ".bak"
		// A link never replaces a file: a .bak of the same name stops the
		// rebuild, and the index is never without a file.
		if err := os.Link(live, filepath.Join(p.Dir(o.AID), bak)); err != nil {
			return res, fmt.Errorf("archive %s: moving the index aside as %s: %w; nothing was rebuilt", o.AID, bak, err)
		}
		res.Kept = &bak
	}
	if err := os.Rename(path, live); err != nil {
		return res, fmt.Errorf("archive %s: putting the rebuilt index in place: %w", o.AID, err)
	}
	keep = true
	// The rebuilt index is in place: what fails after this is said, and
	// the rebuild is reported as done.
	if err := syncDir(p.Dir(o.AID)); err != nil {
		b.warn("the rebuilt index is in place, but its directory could not be synced (%v)", err)
	}
	if err := writeSummary(p, o.AID); err != nil {
		b.warn("the rebuilt index is in place, but summary.json could not be written (%v); the next run writes it", err)
	}
	return res, nil
}

// currentIndex is what the index being replaced holds; meta is nil when
// there is no readable index.
type currentIndex struct {
	exists  bool
	meta    *index.Meta
	counts  map[uint32]mailboxCount
	total   RebuildCounts
	carried *index.Carried
}

// current reads the index being replaced. A file that cannot be read as
// an index is moved aside all the same, with a warning; its counts are
// then all 0.
func (b *rebuilder) current() (currentIndex, error) {
	var cur currentIndex
	path := b.p.Index(b.o.AID)
	if _, err := os.Lstat(path); errors.Is(err, fs.ErrNotExist) {
		b.warn("archive %s had no index.db; it is rebuilt from the repository alone", b.o.AID)
		return cur, nil
	} else if err != nil {
		return cur, err
	}
	cur.exists = true
	err := index.NewWriter(path).View(func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		if m.AID != b.o.AID {
			return fmt.Errorf("it is the index of archive %s", m.AID)
		}
		cur.meta = &m
		if cur.counts, cur.total, err = countIndex(r); err != nil {
			return err
		}
		c, err := r.Carry()
		cur.carried = &c
		return err
	})
	if errors.Is(err, index.ErrBusy) {
		return cur, fmt.Errorf("archive %s: its index is busy: %w; nothing was rebuilt", b.o.AID, err)
	}
	if err != nil {
		b.warn("the current index.db of archive %s cannot be read (%v); it is moved aside and its alarms are not carried over", b.o.AID, err)
		cur.meta, cur.counts, cur.total, cur.carried = nil, nil, RebuildCounts{}, nil
	}
	return cur, nil
}

// meta is the rebuilt index's meta: the identity and lifecycle state of
// the index it replaces, or, without one, of the owner file (the state
// from the last summary.json; held with held_since now, so a purge is
// never brought forward). Run, listing, removal, check and size keys
// start absent: the rebuilt index earns them again.
func (b *rebuilder) meta(cur *index.Meta, repoID string) index.Meta {
	if cur != nil {
		return index.Meta{
			AID: cur.AID, Binding: cur.Binding, DomainID: cur.DomainID, DomainName: cur.DomainName,
			SubscriptionID: cur.SubscriptionID, SubscriptionName: cur.SubscriptionName, Account: cur.Account,
			RepoID: repoID, Destination: cur.Destination, DestinationOwner: cur.DestinationOwner,
			State: cur.State, StateSince: cur.StateSince, HeldSince: cur.HeldSince, HeldReason: cur.HeldReason,
			AbsentFirst: cur.AbsentFirst, AbsentCount: cur.AbsentCount, IntervalSeen: cur.IntervalSeen,
		}
	}
	o := b.o
	m := index.Meta{
		AID: o.AID, Binding: o.Binding, DomainID: o.DomainID, DomainName: o.DomainName,
		SubscriptionID: o.SubscriptionID, Account: accountJSON(o.Account), RepoID: repoID,
		Destination: o.Destination, DestinationOwner: o.DestinationOwner, State: StateActive, StateSince: b.now.Unix(),
	}
	if o.IsRetired() {
		m.Binding = ""
		if n := len(o.History); n > 0 {
			for i := n - 1; i >= 0; i-- {
				if o.History[i].Binding != "" {
					m.Binding = o.History[i].Binding
					break
				}
			}
		}
		m.State, m.HeldReason, m.HeldSince = StateHeld, HeldRetired, b.now.Unix()
		return m
	}
	if s, err := index.ReadSummary(b.p.Summary(o.AID)); err == nil {
		switch s.State {
		case StateFrozen:
			m.State = StateFrozen
		case StateHeld:
			m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, b.now.Unix()
		}
	}
	return m
}

// listing reads the repository's snapshot list and refuses one that is not
// clean (5.6 step 2). It returns this archive's snapshots: tagged with its
// id, backing up one stage directory, and not in acked (the snapshots an
// acknowledged alarm named, which are never imported, 5.6 step 3).
func (b *rebuilder) listing(acked map[index.SnapID]string) ([]rebuildSnap, error) {
	files, err := b.repo.ListSnapshotFiles(b.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic list snapshots: %w; nothing was rebuilt", b.o.AID, err)
	}
	l, err := b.repo.SnapshotsJSON(b.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic snapshots: %w; nothing was rebuilt", b.o.AID, err)
	}
	if !l.Clean(files) {
		return nil, fmt.Errorf("archive %s: the repository's snapshot list could not be read completely (%d snapshot files, %d loaded); nothing was rebuilt, and a rebuild needs a clean listing", b.o.AID, len(files), len(l.Snapshots))
	}
	var out []rebuildSnap
	others, skipped := 0, 0
	for _, s := range l.Snapshots {
		id, err := index.ParseSnapID(s.ID)
		if _, ok := acked[id]; ok && err == nil {
			skipped++
			continue
		}
		aids := tagValues(s.Tags, "aid:")
		kinds := tagValues(s.Tags, "kind:")
		if err != nil || len(aids) != 1 || aids[0] != b.o.AID || len(kinds) != 1 || len(s.Paths) != 1 || !config.CleanAbs(s.Paths[0]) {
			others++
			continue
		}
		rid, batch, ok := runTag(s.Tags)
		if !ok {
			others++
			continue
		}
		out = append(out, rebuildSnap{id: id, s: s, stage: s.Paths[0], kind: kinds[0], rid: rid, batch: batch, packed: l.DataAddedPacked(s.ID)})
	}
	if others > 0 {
		b.warn("%s in the repository %s not this archive's (another archive's id, no id or run tag, or not one stage directory); %s not read, and reconcile names %s", plural(others, "snapshot", "snapshots"), verbOf(others), pronoun(others, "it was", "they were"), pronoun(others, "it", "them"))
	}
	if skipped > 0 {
		b.warn("%s in the repository %s named by an acknowledged alarm; %s never imported", plural(skipped, "snapshot", "snapshots"), verbOf(skipped), pronoun(skipped, "it is", "they are"))
	}
	// In the order they were written: by time, and within a time by run
	// id (which begins with the run's start) and batch.
	sort.Slice(out, func(i, j int) bool {
		a, c := out[i], out[j]
		switch {
		case !a.s.Time.Equal(c.s.Time):
			return a.s.Time.Before(c.s.Time)
		case a.rid != c.rid:
			return a.rid < c.rid
		case a.batch != c.batch:
			return a.batch < c.batch
		}
		return a.s.ID < c.s.ID
	})
	return out, nil
}

// checkpoint fetches the newest checkpoint whose files are whole and of
// this archive, trying older ones in turn; it returns nil when none is.
// through is the set of snapshots the checkpoint lists.
func (b *rebuilder) checkpoint(snaps []rebuildSnap) (*index.ReplaySource, map[string]bool) {
	for i := len(snaps) - 1; i >= 0; i-- {
		s := snaps[i]
		if s.kind != manifest.KindCheckpoint {
			continue
		}
		src, through, err := b.fetchCheckpoint(s)
		if err != nil {
			if b.ctx.Err() != nil {
				return nil, nil
			}
			b.warn("checkpoint %s cannot be used (%v); an older one is tried", s.id, err)
			continue
		}
		return src, through
	}
	return nil, nil
}

func (b *rebuilder) fetchCheckpoint(s rebuildSnap) (*index.ReplaySource, map[string]bool, error) {
	man := filepath.Join(b.work, "cp-"+s.s.ID+"-"+manifest.ManifestName)
	ck := filepath.Join(b.work, "cp-"+s.s.ID+"-"+manifest.CheckpointName)
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := b.rb.DumpTar(b.ctx, s.s.ID, s.stage, pw)
		pw.CloseWithError(err)
		done <- err
	}()
	got, terr := extractFiles(pr, map[string]string{manifest.ManifestName: man, manifest.CheckpointName: ck})
	io.Copy(io.Discard, pr)
	if err := <-done; err != nil {
		return nil, nil, fmt.Errorf("restic dump: %w", err)
	}
	if terr != nil {
		return nil, nil, terr
	}
	for _, n := range []string{manifest.ManifestName, manifest.CheckpointName} {
		if !got[n] {
			return nil, nil, fmt.Errorf("it holds no %s", n)
		}
	}
	f, err := os.Open(ck)
	if err != nil {
		return nil, nil, err
	}
	defer f.Close()
	h, end, err := manifest.ReadCheckpoint(f, nil)
	if err != nil {
		return nil, nil, err
	}
	if h.AID != b.o.AID {
		return nil, nil, fmt.Errorf("it is of archive %s", h.AID)
	}
	through := map[string]bool{}
	for _, id := range end.Snapshots {
		through[id] = true
	}
	return &index.ReplaySource{Snapshot: s.id, Time: s.s.Time.Unix(), DataAddedPacked: s.packed, Manifest: man, Checkpoint: ck}, through, nil
}

// extractFiles writes the regular members of a tar stream named in want
// (member name -> file) and reports which it wrote.
func extractFiles(r io.Reader, want map[string]string) (map[string]bool, error) {
	got := map[string]bool{}
	tr := tar.NewReader(r)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return got, nil
		}
		if err != nil {
			return got, err
		}
		name := strings.TrimPrefix(strings.TrimPrefix(h.Name, "./"), "/")
		dst, ok := want[name]
		if !ok || h.Typeflag != tar.TypeReg {
			continue
		}
		f, err := os.OpenFile(dst, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return got, err
		}
		_, err = io.Copy(f, tr)
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			return got, err
		}
		got[name] = true
	}
}

// later fetches the manifest of every snapshot of this archive that the
// checkpoint does not list (all of them without a checkpoint). A
// manifest restic cannot dump is replayed as unreadable: nothing of it
// enters the index, so the next reconcile names its snapshot.
func (b *rebuilder) later(snaps []rebuildSnap, cp *index.ReplaySource, through map[string]bool) ([]index.ReplaySource, error) {
	var out []index.ReplaySource
	for _, s := range snaps {
		if through[s.s.ID] || (cp != nil && cp.Snapshot == s.id) {
			continue
		}
		path := filepath.Join(b.work, s.s.ID+"-"+manifest.ManifestName)
		f, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
		if err != nil {
			return nil, err
		}
		err = b.rb.DumpFile(b.ctx, s.s.ID, s.stage+"/"+manifest.ManifestName, f)
		if cerr := f.Close(); err == nil && cerr != nil {
			return nil, cerr
		}
		if b.ctx.Err() != nil {
			return nil, b.ctx.Err()
		}
		if err != nil {
			b.warn("the manifest of snapshot %s could not be read (%v); nothing of it is in the rebuilt index, and reconcile names it", s.id, err)
			if err := os.Truncate(path, 0); err != nil {
				return nil, err
			}
		}
		out = append(out, index.ReplaySource{Snapshot: s.id, Time: s.s.Time.Unix(), DataAddedPacked: s.packed, Manifest: path})
	}
	return out, nil
}

// heldSet is every content file the content snapshots list: one entry per
// snapshot and content, sorted by snapshot then SHA-256, so a lookup is a
// binary search and a snapshot's contents are one run of entries.
type heldSet struct {
	snaps map[index.SnapID]uint32
	files []heldFile
}

type heldFile struct {
	snap uint32
	sha  index.SHA
	size uint64
}

func (h *heldSet) find(n uint32, sha index.SHA) int {
	return sort.Search(len(h.files), func(i int) bool {
		f := h.files[i]
		if f.snap != n {
			return f.snap > n
		}
		return string(f.sha[:]) >= string(sha[:])
	})
}

// holds reports whether the snapshot lists the content's file.
func (h *heldSet) holds(snap index.SnapID, sha index.SHA) (bool, error) {
	n, ok := h.snaps[snap]
	if !ok {
		return false, nil
	}
	i := h.find(n, sha)
	return i < len(h.files) && h.files[i].snap == n && h.files[i].sha == sha, nil
}

// list streams the contents a snapshot lists, for a manifest cut short.
func (h *heldSet) list(snap index.SnapID, fn func(index.SHA, uint64) error) error {
	n, ok := h.snaps[snap]
	if !ok {
		return nil
	}
	for i := h.find(n, index.SHA{}); i < len(h.files) && h.files[i].snap == n; i++ {
		if err := fn(h.files[i].sha, h.files[i].size); err != nil {
			return err
		}
	}
	return nil
}

// listContents lists the content files of every content snapshot of the
// archive through the fresh cache. A snapshot whose listing restic stops
// at missing or damaged data is taken to hold nothing: its contents are
// recorded lost, so their live instances are archived again, and the
// warning names it. Any other failure (a lost connection, say) proves
// nothing about the snapshot: the listing is tried once more, and a
// second such failure stops the rebuild with nothing changed.
func (b *rebuilder) listContents(snaps []rebuildSnap) error {
	b.held = heldSet{snaps: map[index.SnapID]uint32{}}
	for _, s := range snaps {
		if s.kind != manifest.KindContent {
			continue
		}
		n := uint32(len(b.held.snaps))
		b.held.snaps[s.id] = n
		prefix := s.stage + "/c/"
		start := len(b.held.files)
		var err error
		for try := 0; try < 2; try++ {
			b.held.files = b.held.files[:start]
			err = b.rb.LsFiles(b.ctx, s.s.ID, s.stage+"/c", func(nd restic.Node) error {
				rel, ok := strings.CutPrefix(nd.Path, prefix)
				if !ok || nd.Type != "file" {
					return nil
				}
				sha, ok := contentMember("c/" + rel)
				if !ok {
					return nil
				}
				b.held.files = append(b.held.files, heldFile{snap: n, sha: sha, size: nd.Size})
				return nil
			})
			if b.ctx.Err() != nil {
				return b.ctx.Err()
			}
			if err == nil || restic.DataDamage(err) {
				break
			}
		}
		if err != nil && !restic.DataDamage(err) {
			return fmt.Errorf("archive %s: listing the contents of snapshot %s: %w; nothing was rebuilt, run archive-rebuild again", b.o.AID, s.id, err)
		}
		if err != nil {
			b.held.files = b.held.files[:start]
			b.warn("the contents of snapshot %s could not be listed (%v); they are recorded lost, and those still in a mailbox are archived again", s.id, err)
		}
	}
	sort.Slice(b.held.files, func(i, j int) bool {
		a, c := b.held.files[i], b.held.files[j]
		if a.snap != c.snap {
			return a.snap < c.snap
		}
		return string(a.sha[:]) < string(c.sha[:])
	})
	return nil
}

func (b *rebuilder) replayWarnings(r index.ReplayResult) {
	for _, id := range r.Truncated {
		b.warn("the manifest of snapshot %s is cut short: its contents were taken, its events were not", id)
	}
	for _, id := range r.Unreadable {
		b.warn("the manifest of snapshot %s cannot be read: nothing of it is in the rebuilt index", id)
	}
	for _, id := range r.Foreign {
		b.warn("snapshot %s carries this archive's id but its manifest is of another archive: nothing of it is in the rebuilt index", id)
	}
	if r.Lost > 0 {
		b.warn("%s named by the manifests %s not in %s snapshot: recorded lost; those still in a mailbox are archived again", plural(r.Lost, "content", "contents"), verbOf(r.Lost), pronoun(r.Lost, "its", "their"))
	}
	if r.Skipped > 0 {
		b.warn("%s of the manifests contradicted what came before and %s skipped", plural(r.Skipped, "line", "lines"), pronoun(r.Skipped, "was", "were"))
	}
}

// mailboxCount is one mailbox's counts in one index.
type mailboxCount struct {
	login  string
	counts RebuildCounts
}

// countIndex counts each mailbox's live messages, distinct contents and
// messages removed by Relical, and the index's totals.
func countIndex(r *index.ReadTx) (map[uint32]mailboxCount, RebuildCounts, error) {
	var total RebuildCounts
	m, err := r.Meta()
	if err != nil {
		return nil, total, err
	}
	out := map[uint32]mailboxCount{}
	if err := r.ForEachMailbox(func(mb index.Mailbox) error {
		login := fmt.Sprint(mb.Mbx)
		if n := len(mb.Locals); n > 0 {
			login = mb.Locals[n-1] + "@" + m.DomainName
		}
		out[mb.Mbx] = mailboxCount{login: login}
		return nil
	}); err != nil {
		return nil, total, err
	}
	folders := map[index.GUID]uint32{}
	if err := r.ForEachFolder(func(f index.Folder) error {
		folders[f.FGUID] = f.Mbx
		return nil
	}); err != nil {
		return nil, total, err
	}
	seen := map[uint32]map[uint32]bool{}
	if err := r.ForEachInstanceAll(func(in index.Instance) error {
		mbx, ok := folders[in.FGUID]
		if !ok {
			return nil
		}
		c := out[mbx]
		switch {
		case in.Live():
			c.counts.LiveMessages++
			total.LiveMessages++
		case in.GoneWhy == index.GoneRemoved || in.GoneWhy == index.GoneCleanup:
			c.counts.Removed++
			total.Removed++
		}
		if seen[mbx] == nil {
			seen[mbx] = map[uint32]bool{}
		}
		if !seen[mbx][in.Content] {
			seen[mbx][in.Content] = true
			c.counts.Contents++
		}
		out[mbx] = c
		return nil
	}); err != nil {
		return nil, total, err
	}
	err = r.ForEachContent(func(index.Content) error {
		total.Contents++
		return nil
	})
	return out, total, err
}

// compare lists every mailbox either index knows, by number.
func compare(cur map[uint32]mailboxCount, curTotal RebuildCounts, reb map[uint32]mailboxCount, rebTotal RebuildCounts) ([]RebuildMailbox, RebuildTotal) {
	nums := map[uint32]bool{}
	for n := range cur {
		nums[n] = true
	}
	for n := range reb {
		nums[n] = true
	}
	out := []RebuildMailbox{}
	for n := range nums {
		c, r := cur[n], reb[n]
		login := r.login
		if login == "" {
			login = c.login
		}
		out = append(out, RebuildMailbox{Mbx: n, Login: login, Current: c.counts, Rebuilt: r.counts})
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Mbx < out[j].Mbx })
	return out, RebuildTotal{Current: curTotal, Rebuilt: rebTotal}
}

// removeInState removes path, a file or directory a rebuild or a repair
// made in the archive's state directory, and refuses any other: keys and
// owner files live elsewhere, so nothing here can remove them.
func removeInState(p Paths, aid, path string) error {
	rel, err := filepath.Rel(p.Dir(aid), path)
	if err != nil || rel == "." || strings.HasPrefix(rel, "..") || rel == "index.db" || filepath.Clean(path) != path {
		return fmt.Errorf("%s is not a work file of archive %s", path, aid)
	}
	return os.RemoveAll(path)
}
