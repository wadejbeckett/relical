package archive

// repair.go is archive-repair (plan 5.7): what to do with the packs a
// failed check found damaged, which its integrity alarm records under
// "packs".
//
// The dry run asks restic which archived files and directories use a
// blob of those packs (`restic find --pack`): a file's own contents, and
// for a directory's tree every content below it (all of the snapshot's
// for its stage, a directory above it or c, those of c/<h2> for that
// one), and all of a snapshot's when restic could not load one of its
// trees. It says, per mailbox, which affected contents are still in a
// mailbox (the next run archives them again) and which are no longer in
// any (their archived copy is the only one), changing nothing.
//
// The real run rebuilds restic's index from the packs (`restic repair
// index`), salvages the intact blobs of the damaged packs (`restic repair
// packs`), then restores every affected content from its snapshot
// through a fresh cache and hashes it: only a content that fails that
// restore and hash becomes lost, and the folders of its live instances
// dirty, so the next run archives it again; a salvaged one stays as it
// was. A ledger line records both counts. The alarm stays until an
// administrator acknowledges it.
//
// Once restic has removed the damaged packs, `find --pack` can no longer
// say which contents they held. So the real run writes what it found
// (repair-pending.json, beside the index) before restic changes the
// repository, with a repair-start ledger line, and a repair killed after
// that is finished from the file by the next archive-repair. restic's
// own step is made to resume: `repair packs` runs only on the damaged
// packs still at the destination (restic fails on a pack it already
// removed), and a copy an interrupted `repair packs` left of one of
// those is removed first (restic never overwrites one, and copies the
// pack again). The repair ledger line is written once the losses are in
// the index. A read-back that restic stops for a reason other than
// missing or damaged data proves nothing: the run stops, nothing is
// marked lost, and the record stays for the next archive-repair.

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Ledger events of archive-repair.
const (
	// EventRepairStart: a repair is about to change the repository; its
	// affected contents are in repair-pending.json.
	EventRepairStart = "repair-start"
	// EventRepair: a repair finished, with the counts of the contents it
	// salvaged and of those that became lost.
	EventRepair = "repair"
)

// RepairLost is an affected content no longer in any mailbox: its folder
// and received time, and whether Relical removed it (`removed`, by its
// removal or a clean-up) or the user or the panel did (`deleted`).
type RepairLost struct {
	SHA      string  `json:"sha"`
	Folder   string  `json:"folder"`
	Received *string `json:"received"`
	Cause    string  `json:"cause"`
}

// RepairMailbox is one mailbox of a repair's answer.
type RepairMailbox struct {
	Mbx   uint32       `json:"mbx"`
	Login string       `json:"login"`
	Live  int          `json:"live"`
	Lost  []RepairLost `json:"lost"`
}

// RepairTotal sums the mailboxes.
type RepairTotal struct {
	Live int `json:"live"`
	Lost int `json:"lost"`
}

// Repaired is what a real repair did: the affected contents that restored
// and hashed (salvaged) and those that did not and are now lost, and the
// directory holding restic's copies of the damaged packs.
type Repaired struct {
	Salvaged   int    `json:"salvaged"`
	Lost       int    `json:"lost"`
	PackCopies string `json:"pack_copies"`
}

// RepairResult is what archive-repair prints (contract 4.3). In a dry run
// Lost names the affected contents no longer in any mailbox; in a real
// run, those of them that failed the restore and hash and are lost.
// Repaired is null in a dry run.
type RepairResult struct {
	Archive   string          `json:"archive"`
	Domain    string          `json:"domain"`
	DryRun    bool            `json:"dry_run"`
	Alarm     string          `json:"alarm"`
	Packs     []string        `json:"packs"`
	Contents  int             `json:"contents"`
	Mailboxes []RepairMailbox `json:"mailboxes"`
	Total     RepairTotal     `json:"total"`
	Repaired  *Repaired       `json:"repaired"`
	Warnings  []string        `json:"warnings"`
}

// RepairRepo is what a repair needs of the archive repository
// (restic.ArchiveRepo).
type RepairRepo interface {
	ConfigID(ctx context.Context) (string, error)
	ListSnapshotFiles(ctx context.Context) ([]string, error)
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
	FindPacks(ctx context.Context, packs []string) (restic.PackFind, error)
	RepairIndex(ctx context.Context) error
	RepairPacks(ctx context.Context, packs []string, saveDir string) error
	ListPacks(ctx context.Context) ([]string, error)
}

// RepairEnv is what archive-repair runs with: Repo opens the archive's
// repository.
type RepairEnv struct {
	Paths Paths
	Repo  func(o keys.Owner) (RepairRepo, error)
	Now   func() time.Time
}

// RepairLockWait is how long archive-repair waits for the archive's
// run.lock; a variable so that tests can shorten it.
var RepairLockWait = 2 * time.Minute

// pendingRepair is repair-pending.json: a real repair's findings, written
// before restic changes the repository.
type pendingRepair struct {
	Alarm         string   `json:"alarm"`
	Packs         []string `json:"packs"`
	Contents      []string `json:"contents"`
	Started       string   `json:"started"`
	Work          string   `json:"work"`
	PacksRepaired bool     `json:"packs_repaired"`
}

func pendingPath(p Paths, aid string) string { return filepath.Join(p.Dir(aid), "repair-pending.json") }

func readPending(p Paths, aid string) (*pendingRepair, error) {
	b, err := os.ReadFile(pendingPath(p, aid))
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var pr pendingRepair
	if err := json.Unmarshal(b, &pr); err != nil {
		return nil, fmt.Errorf("%s: %w", pendingPath(p, aid), err)
	}
	return &pr, nil
}

func writePending(p Paths, aid string, pr *pendingRepair) error {
	b, err := json.Marshal(pr)
	if err != nil {
		return err
	}
	return writeAtomic(pendingPath(p, aid), b)
}

// Repair runs archive-repair for archive aid: a dry run, or the real run
// for actor.
func Repair(ctx context.Context, env RepairEnv, aid string, dryRun bool, actor string) (RepairResult, error) {
	if !dryRun && !ValidActor(actor) {
		return RepairResult{}, fmt.Errorf("%q is not an actor", actor)
	}
	o, err := FindArchive(env.Paths, aid, "")
	if err != nil {
		return RepairResult{}, err
	}
	lock, err := LockRun(env.Paths, o.AID, RepairLockWait)
	if errors.Is(err, ErrBusy) {
		return RepairResult{}, fmt.Errorf("archive %s is busy: another relical process held its run.lock for more than %s; nothing was repaired, try again in a few minutes", o.AID, RepairLockWait)
	}
	if err != nil {
		return RepairResult{}, err
	}
	defer lock.Release()
	repo, err := env.Repo(o)
	if err != nil {
		return RepairResult{}, err
	}
	r := &repairer{ctx: ctx, p: env.Paths, o: o, repo: repo, now: env.Now(), actor: actor,
		w:   index.NewWriter(env.Paths.Index(o.AID)),
		res: &RepairResult{Archive: o.AID, Domain: o.DomainName, DryRun: dryRun, Packs: []string{}, Mailboxes: []RepairMailbox{}, Warnings: []string{}}}
	if err := r.run(dryRun); err != nil {
		return RepairResult{}, err
	}
	return *r.res, nil
}

// repairer is one repair of one archive, under its run.lock.
type repairer struct {
	ctx   context.Context
	p     Paths
	o     keys.Owner
	repo  RepairRepo
	now   time.Time
	actor string
	w     *index.Writer
	res   *RepairResult
	meta  index.Meta
	// affected are the contents the damaged packs hold that the index
	// knows, by SHA-256.
	affected map[index.SHA]index.Content
}

func (r *repairer) warn(format string, a ...any) {
	r.res.Warnings = append(r.res.Warnings, fmt.Sprintf(format, a...))
}

func (r *repairer) run(dryRun bool) error {
	var alarm index.Alarm
	if err := r.w.View(func(t *index.ReadTx) error {
		var err error
		if r.meta, err = t.Meta(); err != nil {
			return err
		}
		alarm, err = damagedPacksAlarm(t)
		return err
	}); err != nil {
		if errors.Is(err, index.ErrMissing) {
			return fmt.Errorf("archive %s: index.db is missing; archive-rebuild rebuilds it first", r.o.AID)
		}
		return err
	}
	pending, err := readPending(r.p, r.o.AID)
	if err != nil {
		return err
	}
	if pending == nil && alarm.ID == "" {
		return fmt.Errorf("archive %s has no unacknowledged integrity alarm that names damaged packs; nothing was examined or repaired", r.o.AID)
	}
	id, err := r.repo.ConfigID(r.ctx)
	if err != nil {
		return fmt.Errorf("archive %s: restic cat config: %w; nothing was repaired", r.o.AID, err)
	}
	if id != r.meta.RepoID {
		return fmt.Errorf("archive %s: the repository at the destination (%s) is not the one its index records (%s); nothing was repaired", r.o.AID, id, r.meta.RepoID)
	}
	if pending != nil {
		r.res.Alarm, r.res.Packs = pending.Alarm, pending.Packs
		r.warn("a repair started %s was interrupted after it had recorded its contents; %s", pending.Started,
			map[bool]string{true: "the real run finishes it", false: "this run finishes it"}[dryRun])
		if err := r.load(pending.Contents); err != nil {
			return err
		}
	} else {
		r.res.Alarm, r.res.Packs = alarm.ID, packsOf(alarm)
		if err := r.find(); err != nil {
			return err
		}
	}
	if err := r.classify(nil); err != nil {
		return err
	}
	if dryRun {
		return nil
	}
	return r.repair(pending)
}

// damagedPacksAlarm is the newest unacknowledged integrity alarm whose
// detail names damaged packs (a zero Alarm when there is none).
func damagedPacksAlarm(t *index.ReadTx) (index.Alarm, error) {
	var best index.Alarm
	err := t.ForEachAlarm(func(a index.Alarm) error {
		if a.Kind != index.AlarmIntegrity || a.Acked != 0 || len(packsOf(a)) == 0 {
			return nil
		}
		if best.ID == "" || a.Raised > best.Raised || (a.Raised == best.Raised && a.ID > best.ID) {
			best = a
		}
		return nil
	})
	return best, err
}

// packsOf are the valid pack ids an alarm's detail names under "packs",
// sorted, each once.
func packsOf(a index.Alarm) []string {
	var d struct {
		Packs []string `json:"packs"`
	}
	if json.Unmarshal(a.Detail, &d) != nil {
		return nil
	}
	seen := map[string]bool{}
	var out []string
	for _, p := range d.Packs {
		if _, err := index.ParseSHA(p); err != nil || seen[p] {
			continue
		}
		seen[p] = true
		out = append(out, p)
	}
	sort.Strings(out)
	return out
}

// find asks restic which files and directories use a blob of the damaged
// packs and keeps the contents the index knows. A directory's tree in a
// damaged pack holds every content below it, which find does not name
// (their data is in other packs): the stage, a directory above it and its
// c hold every content of their snapshot, c/<h2> those whose names start
// with h2. A tree find could not load hides what is below it, so every
// content of its snapshot counts too. Those contents are read back after
// the repair, which keeps the ones that come back whole.
func (r *repairer) find() error {
	found, err := r.repo.FindPacks(r.ctx, r.res.Packs)
	if err != nil {
		return fmt.Errorf("archive %s: restic find --pack: %w; nothing was repaired", r.o.AID, err)
	}
	var shas []string
	other := map[string]bool{}
	whole := map[string]bool{}           // restic snapshot ids
	dirs := map[string]map[string]bool{} // restic snapshot id: h2 of its damaged c/<h2>
	for _, u := range found.Unloaded {
		whole[u.Snapshot] = true
	}
	var trees []restic.PackBlob
	for _, b := range found.Blobs {
		if b.Type == "tree" {
			trees = append(trees, b)
			continue
		}
		i := strings.LastIndex(b.Path, "/c/")
		var sha index.SHA
		ok := false
		if i >= 0 {
			sha, ok = contentMember(b.Path[i+1:])
		}
		if !ok {
			other[b.Path] = true
			continue
		}
		shas = append(shas, sha.String())
	}
	if len(trees) > 0 {
		stages, err := r.stages()
		if err != nil {
			return err
		}
		for _, b := range trees {
			stage, known := stages[b.Snapshot]
			h2, below := strings.CutPrefix(b.Path, stage+"/c/")
			switch {
			case !known:
				// A snapshot restic does not list: what its trees hold is
				// unknown, so all of it.
				whole[b.Snapshot] = true
			case b.Path == "/" || b.Path == stage || b.Path == stage+"/c" || strings.HasPrefix(stage, b.Path+"/"):
				whole[b.Snapshot] = true
			case below && isH2(h2):
				if dirs[b.Snapshot] == nil {
					dirs[b.Snapshot] = map[string]bool{}
				}
				dirs[b.Snapshot][h2] = true
			default:
				other[b.Path] = true
			}
		}
	}
	if len(other) > 0 {
		names := make([]string, 0, len(other))
		for n := range other {
			names = append(names, n)
		}
		sort.Strings(names)
		r.warn("the damaged packs also hold data of %s that %s not an archived message (%s); the real run salvages what it can of %s", plural(len(names), "file", "files"), pronoun(len(names), "is", "are"), strings.Join(names, ", "), pronoun(len(names), "it", "them"))
	}
	if len(whole)+len(dirs) > 0 {
		below, err := r.below(whole, dirs)
		if err != nil {
			return err
		}
		shas = append(shas, below...)
	}
	return r.load(shas)
}

// isH2 reports whether s is a c/<h2> directory's name: two lower-case hex
// digits.
func isH2(s string) bool {
	if len(s) != 2 {
		return false
	}
	for _, c := range s {
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f') {
			return false
		}
	}
	return true
}

// stages are the stage directories of the repository's snapshots, by
// restic snapshot id.
func (r *repairer) stages() (map[string]string, error) {
	l, err := r.repo.SnapshotsJSON(r.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic snapshots: %w; nothing was repaired", r.o.AID, err)
	}
	stages := map[string]string{}
	for _, s := range l.Snapshots {
		if len(s.Paths) == 1 && config.CleanAbs(s.Paths[0]) {
			stages[s.ID] = s.Paths[0]
		}
	}
	return stages, nil
}

// below are the contents the index holds in the snapshots whole, and in
// the c/<h2> directories dirs of a snapshot (restic ids), SHA-256 hex. A
// warning names each snapshot read whole.
func (r *repairer) below(whole map[string]bool, dirs map[string]map[string]bool) ([]string, error) {
	var shas []string
	nums := map[uint32]string{}
	err := r.w.View(func(t *index.ReadTx) error {
		if err := t.ForEachSnapshot(func(s index.Snapshot) error {
			if id := s.ID.String(); whole[id] || dirs[id] != nil {
				nums[s.N] = id
			}
			return nil
		}); err != nil {
			return err
		}
		if len(nums) == 0 {
			return nil
		}
		return t.ForEachContent(func(c index.Content) error {
			id, ok := nums[c.Snap]
			if !ok {
				return nil
			}
			if s := c.SHA.String(); whole[id] || dirs[id][s[:2]] {
				shas = append(shas, s)
			}
			return nil
		})
	})
	if err != nil {
		return nil, err
	}
	ids := make([]string, 0, len(whole))
	for id := range whole {
		ids = append(ids, id)
	}
	sort.Strings(ids)
	for _, id := range ids {
		r.warn("the damaged packs hold a directory of snapshot %s above its contents, or restic could not read one: every content of the snapshot counts as affected, and the real run keeps those that read back whole", id)
	}
	return shas, nil
}

// load takes the contents named (SHA-256 hex) that the index knows.
func (r *repairer) load(shas []string) error {
	r.affected = map[index.SHA]index.Content{}
	unknown := 0
	err := r.w.View(func(t *index.ReadTx) error {
		for _, s := range shas {
			sha, err := index.ParseSHA(s)
			if err != nil {
				return fmt.Errorf("content %q: %w", s, err)
			}
			if _, ok := r.affected[sha]; ok {
				continue
			}
			c, ok, err := t.Content(sha)
			if err != nil {
				return err
			}
			if !ok {
				unknown++
				continue
			}
			r.affected[sha] = c
		}
		return nil
	})
	if unknown > 0 {
		r.warn("%s in the damaged packs %s unknown to the index and %s left as %s", plural(unknown, "content", "contents"), verbOf(unknown), pronoun(unknown, "is", "are"), pronoun(unknown, "it is", "they are"))
	}
	r.res.Contents = len(r.affected)
	return err
}

// classify fills the answer's mailboxes: an affected content with a live
// instance counts as live in the lowest-numbered mailbox holding one; one
// without is named, once, in the mailbox of its instance that went last.
// With lost set (the real run), only the contents in it are named.
func (r *repairer) classify(lost map[index.SHA]bool) error {
	boxes := map[uint32]*RepairMailbox{}
	box := func(t *index.ReadTx, n uint32) (*RepairMailbox, error) {
		if b, ok := boxes[n]; ok {
			return b, nil
		}
		m, _, err := t.Mailbox(n)
		if err != nil {
			return nil, err
		}
		login := strconv.FormatUint(uint64(n), 10)
		if k := len(m.Locals); k > 0 {
			login = m.Locals[k-1] + "@" + r.meta.DomainName
		}
		b := &RepairMailbox{Mbx: n, Login: login, Lost: []RepairLost{}}
		boxes[n] = b
		return b, nil
	}
	none := 0
	r.res.Total = RepairTotal{}
	err := r.w.View(func(t *index.ReadTx) error {
		folders := map[index.GUID]index.Folder{}
		folder := func(g index.GUID) (index.Folder, error) {
			if f, ok := folders[g]; ok {
				return f, nil
			}
			f, _, err := t.Folder(g)
			folders[g] = f
			return f, err
		}
		for sha, c := range r.affected {
			var live *index.Instance
			var liveMbx uint32
			var last *index.Instance
			if err := t.ForEachInstanceOf(c.N, func(in index.Instance) error {
				f, err := folder(in.FGUID)
				if err != nil {
					return err
				}
				if in.Live() {
					if live == nil || f.Mbx < liveMbx {
						live, liveMbx = &in, f.Mbx
					}
					return nil
				}
				if last == nil || in.GoneRseq > last.GoneRseq {
					last = &in
				}
				return nil
			}); err != nil {
				return err
			}
			switch {
			case live != nil:
				b, err := box(t, liveMbx)
				if err != nil {
					return err
				}
				b.Live++
				r.res.Total.Live++
			case last != nil:
				if lost != nil && !lost[sha] {
					continue
				}
				f, err := folder(last.FGUID)
				if err != nil {
					return err
				}
				b, err := box(t, f.Mbx)
				if err != nil {
					return err
				}
				cause := "deleted"
				if last.GoneWhy == index.GoneRemoved || last.GoneWhy == index.GoneCleanup {
					cause = "removed"
				}
				b.Lost = append(b.Lost, RepairLost{SHA: sha.String(), Folder: f.Name(), Received: unixPtr(last.Received), Cause: cause})
				r.res.Total.Lost++
			default:
				none++
			}
		}
		return nil
	})
	if err != nil {
		return err
	}
	if none > 0 {
		r.warn("%s in the damaged packs %s no message in the index", plural(none, "content", "contents"), pronoun(none, "has", "have"))
	}
	r.res.Mailboxes = []RepairMailbox{}
	for _, b := range boxes {
		sort.Slice(b.Lost, func(i, j int) bool {
			x, y := b.Lost[i], b.Lost[j]
			if a, c := deref(x.Received), deref(y.Received); a != c {
				return a < c
			}
			return x.SHA < y.SHA
		})
		r.res.Mailboxes = append(r.res.Mailboxes, *b)
	}
	sort.Slice(r.res.Mailboxes, func(i, j int) bool { return r.res.Mailboxes[i].Mbx < r.res.Mailboxes[j].Mbx })
	return nil
}

func deref(s *string) string {
	if s == nil {
		return ""
	}
	return *s
}

// repair is the real run: the repository repaired, every affected content
// restored and hashed, the failures lost, the ledger written.
func (r *repairer) repair(pending *pendingRepair) error {
	if pending == nil {
		pending = &pendingRepair{Alarm: r.res.Alarm, Packs: r.res.Packs, Contents: []string{}, Started: stamp(r.now),
			Work: filepath.Join(r.p.Dir(r.o.AID), "repair-"+rebuildStamp(r.now))}
		for sha := range r.affected {
			pending.Contents = append(pending.Contents, sha.String())
		}
		sort.Strings(pending.Contents)
		if err := os.Mkdir(pending.Work, 0o700); err != nil {
			return fmt.Errorf("archive %s: the repair's work directory: %w; nothing was repaired", r.o.AID, err)
		}
		if err := writePending(r.p, r.o.AID, pending); err != nil {
			return fmt.Errorf("archive %s: recording the repair's contents: %w; nothing was repaired", r.o.AID, err)
		}
		if err := AppendLedger(r.p, Entry{Event: EventRepairStart, AID: r.o.AID, Binding: r.meta.Binding, By: r.actor,
			Detail: map[string]string{"alarm": pending.Alarm, "packs": strings.Join(pending.Packs, ","),
				"contents": strconv.Itoa(len(pending.Contents)), "record": pendingPath(r.p, r.o.AID)}}, r.now); err != nil {
			return err
		}
	}
	packsDir := filepath.Join(pending.Work, "packs")
	if err := os.MkdirAll(packsDir, 0o700); err != nil {
		return err
	}
	if err := r.repo.RepairIndex(r.ctx); err != nil {
		return fmt.Errorf("archive %s: restic repair index: %w; run archive-repair again", r.o.AID, err)
	}
	if !pending.PacksRepaired {
		left, err := r.packsLeft(pending.Packs)
		if err != nil {
			return err
		}
		for _, p := range left {
			// A copy an interrupted repair packs left: the pack is still
			// at the destination, and restic copies it again.
			if err := removeInState(r.p, r.o.AID, filepath.Join(packsDir, "pack-"+p)); err != nil {
				return err
			}
		}
		if len(left) > 0 {
			if err := r.repo.RepairPacks(r.ctx, left, packsDir); err != nil {
				return fmt.Errorf("archive %s: restic repair packs: %w; run archive-repair again", r.o.AID, err)
			}
		}
		pending.PacksRepaired = true
		if err := writePending(r.p, r.o.AID, pending); err != nil {
			return err
		}
	}
	lost, err := r.readBack(pending.Work)
	if err != nil {
		return err
	}
	var shas []index.SHA
	lostSet := map[index.SHA]bool{}
	for _, sha := range lost {
		lostSet[sha] = true
		if r.affected[sha].State != index.ContentLost {
			shas = append(shas, sha)
		}
	}
	salvaged := len(r.affected) - len(lost)
	if len(shas) > 0 {
		if _, err := r.w.MarkLost(nil, shas, nil); err != nil {
			return fmt.Errorf("archive %s: recording the lost contents: %w; run archive-repair again", r.o.AID, err)
		}
	}
	// The repair is done once its losses are in the index: what fails
	// after this is said, and the repair is reported as done.
	if err := AppendLedger(r.p, Entry{Event: EventRepair, AID: r.o.AID, Binding: r.meta.Binding, By: r.actor,
		Detail: map[string]string{"alarm": pending.Alarm, "packs": strings.Join(pending.Packs, ","),
			"salvaged": strconv.Itoa(salvaged), "lost": strconv.Itoa(len(lost)), "pack_copies": packsDir}}, r.now); err != nil {
		r.warn("the repair is done and its contents are recorded, but its ledger line could not be written (%v)", err)
	}
	if err := removeInState(r.p, r.o.AID, pendingPath(r.p, r.o.AID)); err != nil {
		r.warn("the repair is done and its contents are recorded, but repair-pending.json could not be removed (%v); until it is, archive-repair reads the contents back again", err)
	}
	if err := writeSummary(r.p, r.o.AID); err != nil {
		r.warn("the repair is done, but summary.json could not be written (%v); the next run writes it", err)
	}
	r.res.Repaired = &Repaired{Salvaged: salvaged, Lost: len(lost), PackCopies: packsDir}
	return r.classify(lostSet)
}

// packsLeft are the packs of packs still at the destination (restic list
// packs), in their order.
func (r *repairer) packsLeft(packs []string) ([]string, error) {
	ids, err := r.repo.ListPacks(r.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic list packs: %w; run archive-repair again", r.o.AID, err)
	}
	at := map[string]bool{}
	for _, id := range ids {
		at[id] = true
	}
	var left []string
	for _, p := range packs {
		if at[p] {
			left = append(left, p)
		}
	}
	if n := len(packs) - len(left); n > 0 {
		r.warn("%s of the alarm %s no longer in the repository (an earlier restic repair packs removed %s); the read-back decides what %s held", plural(n, "damaged pack", "damaged packs"), verbOf(n), pronoun(n, "it", "them"), pronoun(n, "it", "they"))
	}
	return left, nil
}

// readBack restores every affected content from its snapshot, grouped by
// snapshot, through a fresh cache opened after restic's repair, and
// hashes each: it returns the contents that did not come back whole. A
// content lost already is not read again and stays lost.
func (r *repairer) readBack(work string) ([]index.SHA, error) {
	files, err := r.repo.ListSnapshotFiles(r.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic list snapshots: %w; run archive-repair again", r.o.AID, err)
	}
	l, err := r.repo.SnapshotsJSON(r.ctx)
	if err != nil {
		return nil, fmt.Errorf("archive %s: restic snapshots: %w; run archive-repair again", r.o.AID, err)
	}
	if !l.Clean(files) {
		return nil, fmt.Errorf("archive %s: the repository's snapshot list could not be read completely; nothing was marked lost, run archive-repair again", r.o.AID)
	}
	stages := map[string]string{}
	for _, s := range l.Snapshots {
		if len(s.Paths) == 1 && config.CleanAbs(s.Paths[0]) {
			stages[s.ID] = s.Paths[0]
		}
	}
	groups := map[uint32][]index.SHA{}
	var lost []index.SHA
	for sha, c := range r.affected {
		if c.State == index.ContentLost {
			lost = append(lost, sha)
			continue
		}
		groups[c.Snap] = append(groups[c.Snap], sha)
	}
	nums := make([]uint32, 0, len(groups))
	for n := range groups {
		nums = append(nums, n)
	}
	sort.Slice(nums, func(i, j int) bool { return nums[i] < nums[j] })
	rb, err := r.repo.ReadBack()
	if err != nil {
		return nil, err
	}
	defer rb.Close()
	for i, n := range nums {
		shas := groups[n]
		sort.Slice(shas, func(a, b int) bool { return string(shas[a][:]) < string(shas[b][:]) })
		var snap index.Snapshot
		if err := r.w.View(func(t *index.ReadTx) error {
			var err error
			snap, _, err = t.SnapshotN(n)
			return err
		}); err != nil {
			return nil, err
		}
		stage, ok := stages[snap.ID.String()]
		if !ok {
			r.warn("snapshot %s, which holds %s, is not in the repository: %s lost", snap.ID, plural(len(shas), "affected content", "affected contents"), pronoun(len(shas), "it is", "they are"))
			lost = append(lost, shas...)
			continue
		}
		bad, err := r.restoreGroup(rb, snap.ID.String(), stage, filepath.Join(work, "restore-"+strconv.Itoa(i+1)), shas)
		if err != nil {
			return nil, err
		}
		lost = append(lost, bad...)
	}
	sort.Slice(lost, func(a, b int) bool { return string(lost[a][:]) < string(lost[b][:]) })
	return lost, nil
}

// restoreGroup restores the contents of one snapshot into target and
// returns those that did not arrive or do not hash to their names. When
// restic stops the restore of the group at missing or damaged data, each
// content is restored on its own, and one restic cannot restore for that
// reason fails, named in a warning. A restore restic stops or cuts short
// for any other reason (a lost connection) proves nothing about the
// data: it is an error, and nothing is marked lost.
func (r *repairer) restoreGroup(rb *restic.ReadBack, snap, stage, target string, shas []index.SHA) ([]index.SHA, error) {
	defer removeInState(r.p, r.o.AID, target)
	ask := make([]string, len(shas))
	for i, s := range shas {
		ask[i] = s.String()
	}
	got, err := rb.RestoreInclude(r.ctx, snap, stage, target, ask)
	if r.ctx.Err() != nil {
		return nil, r.ctx.Err()
	}
	if err != nil && !restic.DataDamage(err) {
		return nil, fmt.Errorf("archive %s: restic restore from snapshot %s: %w; nothing was marked lost, run archive-repair again", r.o.AID, snap, err)
	}
	if err != nil && got.Requested == 0 {
		if len(shas) > 1 {
			// restic stops the whole restore at a blob its index no longer
			// has (one repair packs could not salvage): each content is
			// restored on its own, so one lost blob loses only its content.
			var bad []index.SHA
			for i, sha := range shas {
				b, err := r.restoreGroup(rb, snap, stage, target+"-"+strconv.Itoa(i+1), []index.SHA{sha})
				if err != nil {
					return nil, err
				}
				bad = append(bad, b...)
			}
			return bad, nil
		}
		r.warn("restic could not restore content %s from snapshot %s (%v): it failed the read-back", shas[0], snap, err)
		return shas, nil
	}
	found := map[string]bool{}
	for _, s := range got.Found {
		found[s] = true
	}
	var bad []index.SHA
	for _, sha := range shas {
		s := sha.String()
		if !found[s] {
			bad = append(bad, sha)
			continue
		}
		ok, err := hashes(filepath.Join(target, "c", s[:2], s), s)
		if err != nil {
			return nil, err
		}
		if !ok {
			bad = append(bad, sha)
		}
	}
	return bad, nil
}
