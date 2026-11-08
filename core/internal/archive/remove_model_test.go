package archive

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"math/rand"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// The model-based property test U-M1 (plan 9.1): random sequences of
// deliveries, flag changes, moves, copies, deletions, folder renames,
// folder delete and re-create, uidlist loss, mailbox delete and
// re-create, archive runs with removal, kills at every point of
// removal, destination rollbacks, damaged packs, unreadable snapshot
// files (transient), clock jumps, a skewed destination clock, settings
// changes, a change of server_id, alarms acknowledged, restore
// folders (by generated name, and registered then renamed), and changes
// while removal runs, after a read-back or an expunge, with the
// inventory 11 minutes old: a freeze, an end, mode copy, a larger minimum age, keep_flagged
// switched on, an exempt file registered, a folder renamed to a restore
// folder's name, the mailbox lock taken by a restore, the Maildir moved.
// After every step:
//
//	I1 every message an expunge took has a copy in the repository whose
//	   bytes hash to its SHA-256 (no damage is made during a run);
//	I2 every expunge was preceded in the same job by a read-back of its
//	   content and a live hash of its pair;
//	I3 no message younger than the cut-off, flagged (with keep_flagged)
//	   or in a restore folder was ever removed;
//	I4 nothing outside an expunge's pairs disappeared during a run;
//	I5 after a kill, the next run leaves no journal, every message an
//	   expunge took is recorded gone in the index, and no removal is
//	   written twice to the repository;
//
// and no expunge runs while an alarm is not acknowledged, nor after a
// change while removal runs in what the change keeps (everything, the
// folder or the mailbox); at the end, I6: every message removed is returned by
// archive-restore of everything, unless the test damaged the repository
// copy of it, in which case the restore names it as not restored.
//
// Each seed's random steps are followed by each change while removal
// runs once more, in turn, at each point, on old mail ready to go. make test runs one
// fixed seed; RELICAL_UM1_SEEDS=N runs N random seeds more (each is
// logged) and RELICAL_UM1_STEPS the steps of each.
func TestRemovalModelUM1(t *testing.T) {
	seeds := []int64{20261106}
	if n, _ := strconv.Atoi(os.Getenv("RELICAL_UM1_SEEDS")); n > 0 {
		r := rand.New(rand.NewSource(time.Now().UnixNano()))
		for i := 0; i < n; i++ {
			seeds = append(seeds, r.Int63())
		}
	}
	steps := 80
	if n, _ := strconv.Atoi(os.Getenv("RELICAL_UM1_STEPS")); n > 0 {
		steps = n
	}
	for _, seed := range seeds {
		t.Run(strconv.FormatInt(seed, 10), func(t *testing.T) {
			t.Logf("seed %d", seed)
			newModel(t, seed).run(steps)
		})
	}
}

// liveMsg is one message Dovecot lists.
type liveMsg struct {
	login, folder, fguid string
	uid                  uint32
	guid                 string
	recv                 int64
	flagged              bool
}

type model struct {
	*rmFix
	rnd *rand.Rand
	dv  *dovecot.Client
	n   int
	// expunged are the messages expunges took, by folder GUID/uid.
	expunged map[string]liveMsg
	// damaged are the contents whose repository copy the test damaged
	// or dropped.
	damaged map[string]bool
	// unreadable is a snapshot file made unreadable for one step.
	unreadable string
	// afterKill is set after a killed run, until a run completes.
	afterKill bool
	// bobGone is set while bob's mailbox is deleted.
	bobGone bool
	// afterJob, when set, runs right after the job of a step, before
	// its checks.
	afterJob func()
	// changes counts the changes made while removal ran: each kind
	// comes in turn.
	changes int
	log     []string
}

func newModel(t *testing.T, seed int64) *model {
	x := newRmFix(t)
	// Expunge batches of two, so a folder's removal takes several, each
	// with its own second listing and transaction.
	x.env.Copy.Doveadm.ExpungeBatch = 2
	x.f.dc.AddUser(bob, -1)
	m := &model{rmFix: x, rnd: rand.New(rand.NewSource(seed)), dv: &dovecot.Client{Bin: x.f.dc.Bin, Env: x.f.dc.Env()},
		expunged: map[string]liveMsg{}, damaged: map[string]bool{}}
	for i := 0; i < 6; i++ {
		m.deliver()
	}
	x.ready()
	return m
}

func (m *model) logf(format string, a ...any) { m.log = append(m.log, fmt.Sprintf(format, a...)) }

func (m *model) fail(format string, a ...any) {
	m.t.Helper()
	m.t.Fatalf("%s\nsteps:\n%s", fmt.Sprintf(format, a...), strings.Join(m.log, "\n"))
}

var modelFolders = []string{"INBOX", "INBOX.Work", "INBOX.Archive", "INBOX.Work.Old"}

func (m *model) users() []string {
	if m.bobGone {
		return []string{alice}
	}
	return []string{alice, bob}
}

func (m *model) pick(l []string) string { return l[m.rnd.Intn(len(l))] }

// mail lists every message of every user through doveadm.
func (m *model) mail() map[string]liveMsg {
	m.t.Helper()
	out := map[string]liveMsg{}
	ctx := context.Background()
	for _, login := range []string{alice, bob} {
		rows, err := m.dv.Status(ctx, login, []string{"guid", "uidvalidity"}, dovecot.Masks("INBOX.")...)
		if err != nil {
			continue
		}
		for _, f := range rows {
			// A folder whose uidlist was lost fails its first read, which
			// renumbers it (lab Q9), as the copy's first read would: the
			// oracle reads it again.
			var err error
			for try := 0; try < 3; try++ {
				got := map[string]liveMsg{}
				err = m.dv.Fetch(ctx, login, f.GUID, []string{"uid", "guid", "flags", "date.received.unixtime"}, func(msg dovecot.Message) error {
					got[f.GUID+"/"+strconv.Itoa(int(msg.UID))] = liveMsg{login: login, folder: f.Name, fguid: f.GUID, uid: msg.UID, guid: msg.GUID,
						recv: msg.Received, flagged: msg.Flagged()}
					return nil
				})
				if err == nil {
					for k, v := range got {
						out[k] = v
					}
					break
				}
			}
			if err != nil {
				m.fail("fetch %s %s: %v", login, f.Name, err)
			}
		}
	}
	return out
}

// files lists the message files of a user's folders, by folder.
func (m *model) files(login string) map[string][]string {
	out := map[string][]string{}
	md := m.f.dc.Maildir(login)
	filepath.WalkDir(md, func(p string, d os.DirEntry, err error) error {
		if err != nil || d.IsDir() {
			return nil
		}
		dir := filepath.Base(filepath.Dir(p))
		if dir != "cur" && dir != "new" {
			return nil
		}
		folder := "INBOX"
		if rel, _ := filepath.Rel(md, filepath.Dir(filepath.Dir(p))); rel != "." {
			folder = "INBOX" + rel
		}
		out[folder] = append(out[folder], filepath.Base(p))
		return nil
	})
	return out
}

func (m *model) deliver() {
	users := m.users()
	if len(users) == 0 {
		return
	}
	login, folder := m.pick(users), m.pick(modelFolders)
	m.n++
	age := time.Duration(1+m.rnd.Intn(20)) * 24 * time.Hour
	if m.rnd.Intn(3) > 0 {
		age = time.Duration(40+m.rnd.Intn(400)) * 24 * time.Hour
	}
	flags := []string{"S", "S", "FS", ""}[m.rnd.Intn(4)]
	body := fmt.Sprintf("message %d of %s\n%s\n", m.n, login, strings.Repeat("x", m.rnd.Intn(200)))
	m.f.dc.Deliver(login, folder, testutil.Mail{Body: body, Received: m.f.clock.Add(-age), Flags: flags})
	m.logf("deliver %s %s age %s flags %q", login, folder, age, flags)
}

// some picks a message file of a user: login, folder, base.
func (m *model) some() (string, string, string, bool) {
	users := m.users()
	if len(users) == 0 {
		return "", "", "", false
	}
	login := m.pick(users)
	var all [][2]string
	for folder := range m.files(login) {
		if _, err := os.Stat(m.f.dc.Dir(login, folder)); err != nil {
			continue
		}
		for _, b := range m.f.dc.Bases(login, folder) {
			all = append(all, [2]string{folder, b})
		}
	}
	sort.Slice(all, func(i, j int) bool { return all[i][0]+all[i][1] < all[j][0]+all[j][1] })
	if len(all) == 0 {
		return "", "", "", false
	}
	p := all[m.rnd.Intn(len(all))]
	return login, p[0], p[1], true
}

// exempt reports whether folder (name, GUID) is a restore folder now.
func (m *model) exempt(name, fguid string) bool {
	if generatedNames("INBOX.").MatchString(name) {
		return true
	}
	ex := readExemptDir(m.f.p, guidA, "example.test", func(string, ...any) {})
	_, ok := ex[fguid]
	return ok
}

// expungePairs are the pairs of the expunges doveadm ran since call n.
func (m *model) expungePairs(n int) (map[string]bool, int) {
	calls := m.f.dc.Calls()
	out := map[string]bool{}
	for _, argv := range calls[n:] {
		if testutil.CommandOf(argv) != "expunge" {
			continue
		}
		g := ""
		for i := 0; i < len(argv)-1; i++ {
			switch argv[i] {
			case "mailbox-guid":
				g = argv[i+1]
			case "uid":
				out[g+"/"+argv[i+1]+"/"+argv[i+3]] = true
			}
		}
	}
	return out, len(calls)
}

// holds reports whether the repository holds a file whose bytes hash
// to sha.
func (m *model) holds(sha string) bool {
	repo := m.f.repo()
	r := m.f.rs.Repo(repo)
	for _, s := range m.f.rs.Snapshots(repo) {
		for _, n := range s.Nodes {
			if n.Type == "file" && strings.HasSuffix(n.Path, "/c/"+sha[:2]+"/"+sha) {
				b, err := r.ReadBlob(n.Blob)
				if err != nil {
					continue
				}
				h := sha256.Sum256(b)
				if hex.EncodeToString(h[:]) == sha {
					return true
				}
			}
		}
	}
	return false
}

// shaOfInstance is the content SHA-256 the index records for a message.
func (m *model) shaOfInstance(fguid string, uid uint32) string {
	g, _ := index.ParseGUID(fguid)
	sha := ""
	index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		return r.ForEachFolderInstance(g, func(in index.Instance) error {
			if in.UID == uid {
				if c, ok, _ := r.ContentN(in.Content); ok {
					sha = c.SHA.String()
				}
			}
			return nil
		})
	})
	return sha
}

// runStep runs archive --domain, killed at point when it is set, and
// checks I1 to I5.
func (m *model) runStep(point string) {
	m.t.Helper()
	before := m.mail()
	_, n0 := m.expungePairs(0)
	open := m.openAlarms()
	ev0 := len(m.events)
	m.f.clock = m.f.clock.Add(time.Hour)
	cutoff := m.f.clock.Unix() - int64(m.archive().AgeDays)*86400
	keep := m.archive().KeepFlagged
	m.f.clock = m.f.clock.Add(-time.Hour)
	if point != "" {
		died := m.oneKilled(point)
		m.logf("run killed at %s (died %v)", point, died)
		if died {
			m.afterKill = true
		}
	} else {
		r := m.one()
		m.logf("run: ok %v removal %+v alarms %v warnings %d", r.OK, r.Archive.Removal, r.Archive.Alarms, len(r.Archive.Warnings))
	}
	if m.afterJob != nil {
		m.afterJob()
		m.afterJob = nil
	}
	after := m.mail()
	pairs, _ := m.expungePairs(n0)
	if open > 0 && len(pairs) > 0 {
		m.fail("an expunge ran while %d alarms were not acknowledged", open)
	}
	// I4 and I3.
	for k, b := range before {
		if _, still := after[k]; still {
			continue
		}
		if !pairs[k+"/"+b.guid] {
			m.fail("I4: %s %s uid %d (%s) disappeared outside every expunge", b.login, b.folder, b.uid, b.guid)
		}
		if b.recv >= cutoff {
			m.fail("I3: %s %s uid %d was removed though received at %d, not before the cut-off %d", b.login, b.folder, b.uid, b.recv, cutoff)
		}
		if keep && b.flagged {
			m.fail("I3: flagged %s %s uid %d was removed", b.login, b.folder, b.uid)
		}
		if m.exempt(b.folder, b.fguid) {
			m.fail("I3: %s uid %d was removed from the restore folder %s", b.login, b.uid, b.folder)
		}
		// I1: the repository holds its bytes now.
		sha := m.shaOfInstance(b.fguid, b.uid)
		if sha == "" || !m.holds(sha) {
			m.fail("I1: %s %s uid %d was removed and the repository holds no good copy of its content %q", b.login, b.folder, b.uid, sha)
		}
		m.expunged[k] = b
	}
	// I2: in this job, each expunged pair was hashed live and its content
	// read back before the expunge.
	hashed := map[string]string{}
	read := map[string]bool{}
	for _, je := range m.events[ev0:] {
		e := je.e
		switch e.Kind {
		case evReadBack:
			for _, s := range e.SHAs {
				read[s] = true
			}
		case evHash:
			hashed[e.FGUID+"/"+strconv.Itoa(int(e.Pairs[0].UID))] = e.SHAs[0]
		case evExpunge:
			for _, p := range e.Pairs {
				sha, ok := hashed[e.FGUID+"/"+strconv.Itoa(int(p.UID))]
				if !ok || !read[sha] {
					m.fail("I2: uid %d of folder %s was expunged without a live hash (%v) and a read-back of %s (%v) before it", p.UID, e.FGUID, ok, sha, read[sha])
				}
			}
		}
	}
	if point == "" && m.afterKill {
		m.afterKill = false
		m.checkAfterKill()
	}
}

// checkAfterKill is I5.
func (m *model) checkAfterKill() {
	m.t.Helper()
	var j *index.Journal
	gone := map[string]bool{}
	if err := index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		var err error
		if j, err = r.Journal(); err != nil {
			return err
		}
		return r.ForEachInstanceAll(func(in index.Instance) error {
			if !in.Live() {
				gone[in.FGUID.String()+"/"+strconv.Itoa(int(in.UID))] = true
			}
			return nil
		})
	}); err != nil {
		m.fail("I5: %v", err)
	}
	if j != nil {
		m.fail("I5: the run after a kill left the journal of job %s", j.Job)
	}
	for k, b := range m.expunged {
		if !gone[k] && m.indexKnows(b.fguid) {
			m.fail("I5: %s %s uid %d, which an expunge took, is still live in the index", b.login, b.folder, b.uid)
		}
	}
	seen := map[string]int{}
	for _, ls := range m.removalLines() {
		for _, l := range ls {
			seen[l.FGUID+"/"+strconv.Itoa(int(l.UIDValidity))+"/"+strconv.Itoa(int(l.UID))]++
		}
	}
	for k, n := range seen {
		if n > 1 {
			m.fail("I5: the repository records the removal of %s %d times", k, n)
		}
	}
}

func (m *model) indexKnows(fguid string) bool {
	g, _ := index.ParseGUID(fguid)
	ok := false
	index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		_, ok, _ = r.Folder(g)
		return nil
	})
	return ok
}

// damageContent records the contents of a snapshot the test drops or
// damages.
func (m *model) damageSnapshot(s *resticmodel.Snapshot) {
	for _, n := range s.Nodes {
		if i := strings.Index(n.Path, "/c/"); n.Type == "file" && i >= 0 {
			m.damaged[filepath.Base(n.Path)] = true
		}
	}
}

func (m *model) openAlarms() int {
	n := 0
	index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				n++
			}
			return nil
		})
	})
	return n
}

func (m *model) ackAll() {
	var ids []string
	index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				ids = append(ids, a.ID)
			}
			return nil
		})
	})
	for _, id := range ids {
		if _, err := Acknowledge(m.f.p, m.f.aid(), id, "admin", m.f.clock); err != nil {
			m.fail("ack %s: %v", id, err)
		}
	}
	if len(ids) > 0 {
		m.logf("acknowledged %d alarms", len(ids))
	}
}

var killPoints = []string{"start", "after-readback", "after-journal", "after-expunge", "before-record"}

func (m *model) step() {
	m.t.Helper()
	if m.unreadable != "" {
		m.f.rs.MakeReadable(m.f.repo(), m.unreadable)
		m.logf("snapshot %s readable again", m.unreadable[:8])
		m.unreadable = ""
	}
	switch k := m.rnd.Intn(100); {
	case k < 22:
		for i := 1 + m.rnd.Intn(3); i > 0; i-- {
			m.deliver()
		}
	case k < 26:
		if login, folder, base, ok := m.some(); ok {
			f := []string{"S", "FS", ""}[m.rnd.Intn(3)]
			m.f.dc.SetFlags(login, folder, base, f)
			m.logf("flags %s %s %s %q", login, folder, base, f)
		}
	case k < 29:
		if login, folder, base, ok := m.some(); ok {
			to := m.pick(modelFolders)
			if to != folder {
				m.f.dc.CreateFolder(login, to)
				m.f.dc.Move(login, folder, to, base)
				m.logf("move %s %s -> %s", login, folder, to)
			}
		}
	case k < 31:
		if login, folder, base, ok := m.some(); ok {
			to := m.pick(modelFolders)
			if to != folder {
				m.f.dc.CreateFolder(login, to)
				m.f.dc.Copy(login, folder, to, base)
				m.logf("copy %s %s -> %s", login, folder, to)
			}
		}
	case k < 34:
		if login, folder, base, ok := m.some(); ok {
			m.f.dc.Delete(login, folder, base)
			m.logf("delete %s %s %s", login, folder, base)
		}
	case k < 36:
		login := m.pick(m.users())
		if _, err := os.Stat(m.f.dc.Dir(login, "INBOX.Work")); err == nil {
			m.n++
			to := "INBOX.Desk" + strconv.Itoa(m.n)
			m.f.dc.RenameFolder(login, "INBOX.Work", to)
			m.logf("rename %s INBOX.Work -> %s", login, to)
		}
	case k < 38:
		login := m.pick(m.users())
		if _, err := os.Stat(m.f.dc.Dir(login, "INBOX.Archive")); err == nil {
			m.f.dc.DeleteFolder(login, "INBOX.Archive")
			m.deliver()
			m.logf("delete and re-create %s INBOX.Archive", login)
		}
	case k < 39:
		login := m.pick(m.users())
		if _, err := os.Stat(filepath.Join(m.f.dc.Dir(login, "INBOX.Work"), "dovecot-uidlist")); err == nil {
			m.f.dc.LoseUIDList(login, "INBOX.Work")
			m.logf("uidlist of %s INBOX.Work lost", login)
		}
	case k < 40:
		if !m.bobGone {
			md := m.f.dc.Maildir(bob)
			m.f.dc.RemoveUser(bob)
			os.RemoveAll(filepath.Dir(md))
			m.bobGone = true
			m.logf("mailbox bob deleted")
		} else {
			m.f.dc.AddUser(bob, -1)
			m.bobGone = false
			m.logf("mailbox bob created again")
		}
	case k < 50:
		m.runStep("")
	case k < 62:
		m.runChanged(m.pick(changePoints))
	case k < 70:
		m.runStep(m.pick(killPoints))
	case k < 72:
		snaps := m.f.snapshots()
		if len(snaps) > 2 {
			s := snaps[len(snaps)-1]
			m.damageSnapshot(s)
			m.f.rs.DropSnapshot(m.f.repo(), s.ID)
			m.logf("rollback: snapshot %s dropped", s.ID[:8])
		}
	case k < 74:
		snaps := m.f.snapshots()
		s := snaps[m.rnd.Intn(len(snaps))]
		for _, n := range s.Nodes {
			if n.Type == "file" && strings.Contains(n.Path, "/c/") {
				m.f.rs.CorruptBlob(m.f.repo(), n.Blob)
				for _, s2 := range m.f.snapshots() {
					for _, n2 := range s2.Nodes {
						if n2.Blob == n.Blob {
							m.damaged[filepath.Base(n2.Path)] = true
						}
					}
				}
				m.logf("blob of %s damaged", filepath.Base(n.Path)[:8])
				break
			}
		}
	case k < 76:
		ids := m.f.rs.SnapshotIDs(m.f.repo())
		m.unreadable = ids[m.rnd.Intn(len(ids))]
		m.f.rs.MakeUnreadable(m.f.repo(), m.unreadable)
		m.logf("snapshot %s unreadable", m.unreadable[:8])
		m.runStep("")
	case k < 82:
		d := time.Duration(1+m.rnd.Intn(240)) * time.Hour
		m.f.clock = m.f.clock.Add(d)
		m.logf("clock +%s", d)
	case k < 84:
		m.deliver()
		m.skew = 3 * time.Hour
		m.logf("destination clock skewed")
		m.runStep("")
		m.skew = 0
	case k < 88:
		a := m.archive()
		switch m.rnd.Intn(3) {
		case 0:
			a.AgeDays = []int{30, 60, 365}[m.rnd.Intn(3)]
		case 1:
			a.KeepFlagged = !a.KeepFlagged
		case 2:
			if a.Mode == ModeCopyDelete && m.rnd.Intn(2) == 0 {
				a.Mode = "copy"
			} else {
				a.Mode = ModeCopyDelete
			}
		}
		m.logf("settings mode %s age %d keep_flagged %v", a.Mode, a.AgeDays, a.KeepFlagged)
	case k < 89:
		m.env.Copy.ServerID = "host" + strconv.Itoa(m.rnd.Intn(3)) + ".example.test"
		m.logf("server_id %s", m.env.Copy.ServerID)
	case k < 94:
		m.ackAll()
	case k < 97:
		name := fmt.Sprintf("INBOX.Restored 2026-%02d-%02d %08x", 1+m.rnd.Intn(12), 1+m.rnd.Intn(28), m.rnd.Uint32())
		m.f.dc.Deliver(alice, name, testutil.Mail{Body: "restored " + name + "\n", Received: m.f.clock.Add(-400 * 24 * time.Hour), Flags: "S"})
		m.logf("restore folder %s", name)
	default:
		name := fmt.Sprintf("INBOX.Restored archive of bob 2026-11-07 %08x", m.rnd.Uint32())
		m.f.dc.Deliver(alice, name, testutil.Mail{Body: "restored " + name + "\n", Received: m.f.clock.Add(-400 * 24 * time.Hour), Flags: "S"})
		if err := registerExempt(m.f.p, guidA, "alice", reqID, []string{m.f.dc.FolderGUID(alice, name)}, m.f.clock); err != nil {
			m.fail("%v", err)
		}
		to := "INBOX.Kept " + strconv.Itoa(m.n)
		m.f.dc.RenameFolder(alice, name, to)
		m.n++
		m.logf("restore folder registered and renamed to %s", to)
	}
}

// expungeTarget is the login and folder GUID of a doveadm expunge.
func expungeTarget(argv []string) (login, fguid string) {
	for i := 0; i < len(argv)-1; i++ {
		switch argv[i] {
		case "-u":
			login = argv[i+1]
		case "mailbox-guid":
			fguid = argv[i+1]
		}
	}
	return login, fguid
}

// changePoints are where runChanged makes its change: after a read-back,
// before R6 of its group, or after an expunge, before the next folder or
// group.
var changePoints = []string{"after-readback", "before-record"}

// runChanged runs a step's job with a change at point (its first),
// the inventory then 11 minutes old, and checks that no expunge after the
// change touches what it keeps, and that a change that keeps everything
// stops the job before its next read-back: anything (a freeze, an end,
// mode copy, a larger minimum age, keep_flagged switched on), the folder (an exempt
// file registered, a rename to a restore folder's name) or the mailbox
// (its lock held by a restore, its Maildir moved).
func (m *model) runChanged(point string) {
	m.t.Helper()
	kind := m.changes % 9
	if kind >= 5 {
		// R6a and the Maildir are checked under the mailbox lock once a
		// group, before its folders' batches; a restore registers its
		// folders and imports under that lock, so these changes come
		// between a read-back and R6 (at before-record removal holds
		// the lock).
		point = "after-readback"
	}
	login := m.pick(m.users())
	at, ev := -1, 0
	keeps, what := "", ""
	var undo func()
	m.at = func(p string) {
		if p != point || at >= 0 {
			return
		}
		at, ev = len(m.f.dc.Calls()), len(m.events)
		m.changes++
		m.f.clock = m.f.clock.Add(11 * time.Minute)
		a := m.archive()
		switch kind {
		case 0:
			d := &a.Domains[0]
			d.State, d.FrozenBy = "frozen", []string{"panel"}
			keeps, what = "all", "frozen"
			undo = func() { d.State, d.FrozenBy = StateActive, nil }
		case 1:
			ds := a.Domains
			a.Domains = nil
			keeps, what = "all", "ended"
			undo = func() { a.Domains = ds }
		case 2:
			a.Mode = "copy"
			keeps, what = "all", "mode copy"
		case 3:
			a.AgeDays += 30
			keeps, what = "all", fmt.Sprintf("age %d", a.AgeDays)
		case 4:
			if !a.KeepFlagged {
				a.KeepFlagged = true
				keeps = "all"
			}
			what = "keep_flagged on"
		case 5:
			folder := m.pick(modelFolders)
			if _, err := os.Stat(filepath.Join(m.f.dc.Dir(login, folder), "dovecot-uidlist")); err != nil {
				what = "nothing: " + login + " has no " + folder
				return
			}
			g := m.f.dc.FolderGUID(login, folder)
			if err := registerExempt(m.f.p, guidA, "alice", reqID, []string{g}, m.f.clock); err != nil {
				m.fail("%v", err)
			}
			keeps, what = "folder "+g, "exempt file for "+login+" "+folder
		case 6:
			if _, err := os.Stat(filepath.Join(m.f.dc.Dir(login, "INBOX.Work"), "dovecot-uidlist")); err != nil {
				what = "nothing: " + login + " has no INBOX.Work"
				return
			}
			g := m.f.dc.FolderGUID(login, "INBOX.Work")
			to := fmt.Sprintf("INBOX.Restored 2026-11-07 %08x", m.rnd.Uint32())
			m.f.dc.RenameFolder(login, "INBOX.Work", to)
			keeps, what = "folder "+g, "rename "+login+" INBOX.Work -> "+to
		case 7:
			release, err := job.LockMailbox(context.Background(), m.f.p.State, login, 0)
			if err != nil {
				m.fail("%v", err)
			}
			keeps, what = "login "+login, "lock of "+login
			undo = release
		case 8:
			m.f.dc.SetUser(login, func(u *dovecotmodel.User) { u.Maildir += "-moved" })
			keeps, what = "login "+login, "Maildir of "+login+" moved"
			undo = func() {
				m.f.dc.SetUser(login, func(u *dovecotmodel.User) { u.Maildir = strings.TrimSuffix(u.Maildir, "-moved") })
			}
		}
	}
	m.afterJob = func() {
		m.at = nil
		if undo != nil {
			undo()
		}
		if at < 0 {
			m.logf("no read-back: no change while removal ran")
			return
		}
		m.logf("changed while removal ran, at %s: %s", point, what)
		// At before-record the folder being removed from ends its
		// batches: the inventory is checked again before each folder
		// and group, not between one folder's batches.
		curL, curG := "", ""
		if point == "before-record" {
			for _, argv := range m.f.dc.Calls()[:at] {
				if testutil.CommandOf(argv) == "expunge" {
					curL, curG = expungeTarget(argv)
				}
			}
		}
		for _, je := range m.events[ev:] {
			if keeps == "all" && je.e.Kind == evReadBack {
				m.fail("a read-back ran after the change (%s)", what)
			}
		}
		for _, argv := range m.f.dc.Calls()[at:] {
			if testutil.CommandOf(argv) != "expunge" {
				continue
			}
			l, g := expungeTarget(argv)
			if l == curL && g == curG {
				continue
			}
			if keeps == "all" || keeps == "folder "+g || keeps == "login "+l {
				m.fail("an expunge in %s of %s ran after the change (%s): %q", g, l, what, argv)
			}
		}
	}
	m.runStep("")
}

func (m *model) run(steps int) {
	m.t.Helper()
	for i := 0; i < steps; i++ {
		m.step()
	}
	// Every change while removal runs, each kind in turn, on old mail
	// ready to go.
	for i := 0; i < 18; i++ {
		kind := i / 2
		if kind >= 5 && i%2 == 1 {
			continue
		}
		a := m.archive()
		a.Mode, a.AgeDays, a.KeepFlagged = ModeCopyDelete, 30, kind != 4
		m.ackAll()
		for _, login := range m.users() {
			for _, folder := range modelFolders {
				m.n++
				m.f.dc.Deliver(login, folder, testutil.Mail{Body: fmt.Sprintf("message %d of %s\n", m.n, login), Received: m.f.clock.Add(-90 * 24 * time.Hour), Flags: "S"})
			}
		}
		// Copied (a run that finds damage raises an alarm, acknowledged
		// here, and the next copies again), without removal.
		for try := 0; ; try++ {
			m.f.clock = m.f.clock.Add(time.Hour)
			out, err := RunOne(context.Background(), m.env, m.inv, "example.test", "", true)
			if err != nil {
				m.fail("%v", err)
			}
			r := out.Results[0]
			m.logf("run without removal: ok %v %s", r.OK, r.Error)
			m.ackAll()
			if r.OK {
				break
			}
			if try == 3 {
				m.fail("change %d: no run without removal succeeded: %s", kind, r.Error)
			}
		}
		// Past the grace a smaller minimum age or copy-delete started.
		var meta index.Meta
		if err := index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error { var err error; meta, err = r.Meta(); return err }); err != nil {
			m.fail("%v", err)
		}
		m.f.clock = m.f.clock.Add(time.Hour)
		if due, in := graceDue(meta, m.env.Copy.Archive.RemovalGraceHours, m.f.clock); in {
			m.f.clock = due.Add(time.Hour)
		}
		m.changes = kind
		m.runChanged(changePoints[i%2])
		if m.changes == kind {
			m.fail("change %d at %s: the job never got there", kind, changePoints[i%2])
		}
	}
	// Let everything settle: copy-delete, alarms acknowledged, the grace
	// passed, a few runs.
	m.archive().Mode = ModeCopyDelete
	for i := 0; i < 3; i++ {
		m.runStep("")
		m.ackAll()
		m.f.clock = m.f.clock.Add(48 * time.Hour)
	}
	m.runStep("")
	removed := 0
	for range m.expunged {
		removed++
	}
	m.logf("%d messages removed in all", removed)
	m.t.Logf("%d steps, %d messages removed, %d contents damaged by the test", steps, removed, len(m.damaged))
	if os.Getenv("RELICAL_UM1_LOG") != "" {
		m.t.Log(strings.Join(m.log, "\n"))
	}
	m.checkRestore()
}

// checkRestore is I6: archive-restore of everything of each mailbox
// returns every removed message, or names it as not restored when the
// test damaged its repository copy.
func (m *model) checkRestore() {
	m.t.Helper()
	m.f.dc.AddUser("carol@example.test", -1)
	want := map[string]bool{}
	for _, b := range m.expunged {
		want[m.shaOfInstance(b.fguid, b.uid)] = true
	}
	mbxs := map[uint32]bool{}
	index.Read(m.f.p.Index(m.f.aid()), func(r *index.ReadTx) error {
		return r.ForEachMailbox(func(mb index.Mailbox) error { mbxs[mb.Mbx] = true; return nil })
	})
	got := map[string]bool{}
	notRestored := map[string]bool{}
	md := m.f.dc.Maildir(alice)
	env := RestoreEnv{Paths: m.f.p, Inv: m.inv, Locator: locator.Pattern(strings.Replace(md, "/example.test/alice/", "/{domain}/{mailbox}/", 1)),
		Dovecot: m.dv, Prefix: "INBOX.", StageDir: m.env.Copy.Archive.StageDir, RestoreDir: filepath.Join(m.f.p.State, "restore"),
		Repo: func(o keys.Owner) (RestoreRepo, error) {
			key := mustKey(m.t, m.f.p, o.AID)
			return m.env.Copy.RepoFor(o.AID, key)
		},
		Now: func() time.Time { return m.f.clock }}
	if err := os.MkdirAll(env.RestoreDir, 0o711); err != nil {
		m.fail("%v", err)
	}
	i := 0
	for mbx := range mbxs {
		i++
		req := RestoreRequest{Domain: "example.test", Scope: Scope{Mbx: mbx}, Into: "carol@example.test", IgnoreQuota: true,
			Request: fmt.Sprintf("20261106091200-4f2a9c1e0b3d5a7c9e1f2a%02x", i)}
		res, err := Restore(context.Background(), env, req)
		if err != nil && res == nil {
			m.fail("I6: archive-restore of mailbox %d: %v", mbx, err)
		}
		for _, nr := range res.NotRestored {
			notRestored[nr.SHA] = true
		}
	}
	for folder, names := range m.files("carol@example.test") {
		for _, n := range names {
			b, err := os.ReadFile(filepath.Join(m.f.dc.Dir("carol@example.test", folder), "cur", n))
			if err != nil {
				b, err = os.ReadFile(filepath.Join(m.f.dc.Dir("carol@example.test", folder), "new", n))
			}
			if err == nil {
				h := sha256.Sum256(b)
				got[hex.EncodeToString(h[:])] = true
			}
		}
	}
	for sha := range want {
		switch {
		case got[sha]:
		case notRestored[sha] && m.damaged[sha]:
		default:
			m.fail("I6: removed content %s is not returned by archive-restore (named not restored: %v; damaged by the test: %v)", sha, notRestored[sha], m.damaged[sha])
		}
	}
}
