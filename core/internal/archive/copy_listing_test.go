package archive

import (
	"fmt"
	"io"
	"os"
	"path/filepath"
	"reflect"
	"regexp"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
)

// instanceOf is the folder's instance (live or gone) of message guid
// under its current UIDVALIDITY.
func (f *copyFix) instanceOf(login, name, guid string) index.Instance {
	f.t.Helper()
	fo := f.folder(login, name)
	var out index.Instance
	found := false
	f.read(func(r *index.ReadTx) error {
		return r.ForEachInstance(fo.FGUID, fo.UIDValidity, func(in index.Instance) error {
			if in.GUID == guid {
				out, found = in, true
			}
			return nil
		})
	})
	if !found {
		f.t.Fatalf("no instance of %s in %s", guid, name)
	}
	return out
}

func (f *copyFix) alarmsOf(kind string) []index.Alarm {
	f.t.Helper()
	var out []index.Alarm
	f.read(func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Kind == kind {
				out = append(out, a)
			}
			return nil
		})
	})
	return out
}

func (f *copyFix) journal() *index.Journal {
	f.t.Helper()
	var j *index.Journal
	f.read(func(r *index.ReadTx) error {
		var err error
		j, err = r.Journal()
		return err
	})
	return j
}

// writeJournal writes a removal journal for the pairs of INBOX, as a
// removal that a crash stopped after R6d leaves it.
func (f *copyFix) writeJournal(guids ...string) index.Journal {
	f.t.Helper()
	return f.writeJournalIn(alice, "INBOX", guids...)
}

// writeJournalIn writes a removal journal for the pairs of one folder.
func (f *copyFix) writeJournalIn(login, name string, guids ...string) index.Journal {
	f.t.Helper()
	fo := f.folder(login, name)
	j := index.Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: login, FGUID: fo.FGUID, UIDValidity: fo.UIDValidity}
	for _, g := range guids {
		j.Pairs = append(j.Pairs, index.Pair{UID: f.instanceOf(login, name, g).UID, GUID: g})
	}
	if err := index.NewWriter(f.p.Index(f.aid())).JournalRemoval(j); err != nil {
		f.t.Fatal(err)
	}
	return j
}

// A listed UID that the index recorded gone under another message GUID
// (an older dovecot-uidlist restored into the Maildir gives new mail the
// UIDs of deleted messages) is a reused UID like one of a live instance:
// the uid-reused alarm, the folder skipped and nothing of it recorded, so
// the first pass cannot complete with the message left out.
func TestCopyUIDReusedOverAGoneInstanceRaisesAnAlarm(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.Delete(alice, "INBOX", m1)
	if r := f.ok(); r.Gone != 1 {
		t.Fatalf("the delete: %+v", r)
	}
	if err := index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error {
		m.FirstPassComplete = false
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	before := f.folder(alice, "INBOX")
	m2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1, Stdout: fetchHeader + "1\t" + m2 + "\t\t4\t1700000000\t" + m2 + "\n"})
	r := f.ok()
	a := f.alarmsOf(index.AlarmUIDReused)
	if len(a) != 1 || len(r.Alarms) != 1 || !strings.Contains(string(a[0].Detail), m1) || !strings.Contains(string(a[0].Detail), m2) {
		t.Fatalf("alarms %+v, result %+v", a, r)
	}
	if r.Batches != 0 || r.Added != 0 {
		t.Errorf("the folder was recorded: %+v", r)
	}
	if after := f.folder(alice, "INBOX"); after.UIDNext != before.UIDNext || after.ListedAt != before.ListedAt {
		t.Errorf("the folder's listing state was recorded: %+v", after)
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass completed with a listed message left out")
	}
}

// A message the index records as removed by Relical that the folder
// lists again under the same UID and GUID means the expunge did not take:
// expunge-ineffective (which freezes removal), the folder stays dirty and
// the first pass open.
func TestCopyRemovedMessageListedAgainRaisesExpungeIneffective(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.writeJournal(m1)
	uid := f.instanceOf(alice, "INBOX", m1).UID
	f.dc.Delete(alice, "INBOX", m1)
	f.ok()
	if in := f.instanceOf(alice, "INBOX", m1); in.Live() || in.GoneWhy != index.GoneRemoved {
		t.Fatalf("the journalled removal: %+v", in)
	}
	if err := index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error {
		m.FirstPassComplete = false
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	m3 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Times: 1,
		Stdout: fmt.Sprintf("%s%d\t%s\t\t4\t1700000000\t%s\n", fetchHeader, uid, m1, m1) + fmt.Sprintf("3\t%s\t\t6\t1700000000\t%s\n", m3, m3)})
	r := f.ok()
	a := f.alarmsOf(index.AlarmExpungeIneffective)
	if len(a) != 1 || !strings.Contains(string(a[0].Detail), m1) || !contains(r.Alarms, a[0].ID) {
		t.Fatalf("alarms %+v, result %+v", a, r)
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Error("the folder of a removed message listed again is not dirty")
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass completed")
	}
	if in := f.instanceOf(alice, "INBOX", m1); in.Live() {
		t.Errorf("the removed instance was brought back: %+v", in)
	}
}

// A removal journal a crash left is resolved by the next listing alone
// (5.3, crash and restart): a pair gone from the folder is recorded gone
// with why removed, a pair still listed returns to the candidate pool,
// the journal is cleared in the batch's transaction and the folder is
// not left dirty.
func TestCopyResolvesALeftoverRemovalJournal(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.ok()
	f.writeJournal(m1, m2)
	f.dc.Delete(alice, "INBOX", m1)
	r := f.ok()
	if r.Gone != 1 || r.Batches != 1 {
		t.Fatalf("result %+v", r)
	}
	ss := f.snapshots()
	_, lines := f.manifestOf(ss[len(ss)-1])
	if len(lines) != 1 {
		t.Fatalf("lines %+v", lines)
	}
	if g, ok := lines[0].(*manifest.Gone); !ok || g.Why != manifest.WhyRemoved {
		t.Errorf("line %+v", lines[0])
	}
	if in := f.instanceOf(alice, "INBOX", m1); in.Live() || in.GoneWhy != index.GoneRemoved {
		t.Errorf("the removed pair: %+v", in)
	}
	if in := f.instanceOf(alice, "INBOX", m2); !in.Live() {
		t.Errorf("the pair still listed: %+v", in)
	}
	if j := f.journal(); j != nil {
		t.Errorf("journal %+v after the listing", j)
	}
	if f.folder(alice, "INBOX").Dirty {
		t.Error("the folder is dirty after the journal was resolved")
	}
}

// A journal of a clean-up records its gone pairs with why cleanup; a
// journal whose folder did not change (the crash came before the
// expunge) still has its folder fetched, and is cleared with nothing
// recorded.
func TestCopyResolvesAJournalOfAnUnchangedFolder(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.writeJournal(m1)
	n := f.dc.CallsTo("fetch")
	r := f.ok()
	if f.dc.CallsTo("fetch") != n+1 {
		t.Errorf("the journal's folder was fetched %d times", f.dc.CallsTo("fetch")-n)
	}
	if in := f.instanceOf(alice, "INBOX", m1); r.Batches != 0 || f.journal() != nil || !in.Live() || f.folder(alice, "INBOX").Dirty {
		t.Errorf("result %+v, journal %+v", r, f.journal())
	}

	fo := f.folder(alice, "INBOX")
	if err := index.NewWriter(f.p.Index(f.aid())).JournalRemoval(index.Journal{Job: "j20261106T051000Z-cc22dd", Mailbox: alice,
		FGUID: fo.FGUID, UIDValidity: fo.UIDValidity, Pairs: []index.Pair{{UID: f.instanceOf(alice, "INBOX", m1).UID, GUID: m1}},
		Cleanup: true}); err != nil {
		t.Fatal(err)
	}
	f.dc.Delete(alice, "INBOX", m1)
	f.ok()
	if in := f.instanceOf(alice, "INBOX", m1); in.Live() || in.GoneWhy != index.GoneCleanup || f.journal() != nil {
		t.Errorf("the clean-up's pair: %+v, journal %+v", in, f.journal())
	}
}

// setUIDValidity gives the folder a new UIDVALIDITY, keeping its GUID and
// its UIDs, as a rebuilt dovecot-uidlist can.
func (f *copyFix) setUIDValidity(login, name string, v uint32) {
	f.t.Helper()
	p := filepath.Join(f.dc.Dir(login, name), "dovecot-uidlist")
	b, err := os.ReadFile(p)
	if err != nil {
		f.t.Fatal(err)
	}
	first, rest, _ := strings.Cut(string(b), "\n")
	first = regexp.MustCompile(` V[0-9]+ `).ReplaceAllString(first, fmt.Sprintf(" V%d ", v))
	if err := os.WriteFile(p, []byte(first+"\n"+rest), 0o600); err != nil {
		f.t.Fatal(err)
	}
}

// The same folder GUID with another UIDVALIDITY (5.1 step 5): every old
// instance is gone with why folder and everything is listed again under
// the new UIDVALIDITY.
func TestCopyNewUIDValidityListsEverythingAgain(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	m3 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
	f.ok()
	old := f.folder(alice, "INBOX")
	f.setUIDValidity(alice, "INBOX", old.UIDValidity+7)
	r := f.ok()
	now := f.folder(alice, "INBOX")
	if now.FGUID != old.FGUID || now.UIDValidity != old.UIDValidity+7 {
		t.Fatalf("folder %+v", now)
	}
	if r.Gone != 3 || r.Added != 3 || r.NewContents != 0 {
		t.Errorf("result %+v", r)
	}
	if got := f.live(alice, "INBOX"); len(got) != 3 || !contains(got, m1) || !contains(got, m2) || !contains(got, m3) {
		t.Errorf("live %v", got)
	}
	gone := 0
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachInstance(old.FGUID, old.UIDValidity, func(in index.Instance) error {
			if !in.Live() && in.GoneWhy == index.GoneFolder {
				gone++
			}
			return nil
		})
	})
	if gone != 3 {
		t.Errorf("%d instances of the old UIDVALIDITY are gone with why folder", gone)
	}
}

// A status answer in which only uidnext changed (a message delivered and
// deleted between two runs) is a change: the folder is fetched.
func TestCopyNewUIDNextAloneIsFetched(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	fo := f.folder(alice, "INBOX")
	f.dc.Fault(dovecotmodel.Fault{Command: "mailbox status", Times: 1, Stdout: fmt.Sprintf(
		"mailbox\tguid\tuidvalidity\tuidnext\tmessages\thighestmodseq\tvsize\nINBOX\t%s\t%d\t%d\t%d\t%d\t4\n",
		fo.FGUID, fo.UIDValidity, fo.UIDNext+1, fo.Messages, fo.HighestModseq)})
	n := f.dc.CallsTo("fetch")
	f.ok()
	if f.dc.CallsTo("fetch") != n+1 {
		t.Errorf("a new uidnext alone was fetched %d times", f.dc.CallsTo("fetch")-n)
	}
}

// A mailbox that is skipped under a local part the index does not know
// (its Maildir is not the one Dovecot gives) may be a known mailbox under
// a new name: no mailbox is taken as gone that run.
func TestCopySkippedMailboxUnderANewLocalPartIsNotGone(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.env.Mailboxes = func(d string) ([]locator.Mailbox, error) {
		ms, err := locator.Pattern(f.mailRoot + "/{domain}/{mailbox}/Maildir").Mailboxes(d)
		for i := range ms {
			ms[i].Name = "alicia"
			ms[i].Path += "/"
		}
		return ms, err
	}
	r := f.ok()
	if !strings.Contains(strings.Join(r.Warnings, ""), "Dovecot keeps it in") || r.Batches != 0 || !f.mailboxLive(t, "alice") {
		t.Errorf("result %+v, alice live %v", r, f.mailboxLive(t, "alice"))
	}
}

func copyTree(t *testing.T, from, to string) {
	t.Helper()
	err := filepath.Walk(from, func(p string, fi os.FileInfo, err error) error {
		if err != nil {
			return err
		}
		rel, _ := filepath.Rel(from, p)
		dst := filepath.Join(to, rel)
		if fi.IsDir() {
			return os.MkdirAll(dst, fi.Mode().Perm())
		}
		src, err := os.Open(p)
		if err != nil {
			return err
		}
		defer src.Close()
		out, err := os.OpenFile(dst, os.O_WRONLY|os.O_CREATE|os.O_EXCL, fi.Mode().Perm())
		if err != nil {
			return err
		}
		if _, err := io.Copy(out, src); err != nil {
			out.Close()
			return err
		}
		if err := out.Close(); err != nil {
			return err
		}
		return os.Chtimes(dst, fi.ModTime(), fi.ModTime())
	})
	if err != nil {
		t.Fatal(err)
	}
}

// A folder copied on disk with its dovecot-uidlist carries the GUID of
// the original, so Dovecot lists one GUID twice. The second is skipped,
// and that leaves the run incomplete: the first pass does not complete
// while a folder was not archived.
func TestCopyFolderListedTwiceLeavesTheFirstPassOpen(t *testing.T) {
	f := newCopyFix(t)
	f.conf.all = true
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work\n"})
	f.ok()
	if err := index.NewWriter(f.p.Index(f.aid())).UpdateMeta(func(m *index.Meta) error {
		m.FirstPassComplete = false
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	// Work is unchanged, so it is skipped by its status; the copy is
	// listed after it.
	copyTree(t, f.dc.Dir(alice, "INBOX.Work"), f.dc.Dir(alice, "INBOX.Zcopy"))
	f.dc.Deliver(alice, "INBOX.Zcopy", testutil.Mail{Body: "only in the copy\n"})
	n := f.dc.CallsTo("fetch")
	r := f.ok()
	if f.dc.CallsTo("fetch") != n {
		t.Fatalf("a folder was fetched")
	}
	if !strings.Contains(strings.Join(r.Warnings, ""), "a second time") {
		t.Fatalf("warnings %q", r.Warnings)
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass completed with a folder listed twice")
	}
}

// The queue of a folder is found and staged in chunks of stageChunk
// GUIDs, so the memory of a scan is bounded by the chunk and not by the
// folder; every message is still archived.
func TestCopyStagesTheQueueInChunks(t *testing.T) {
	old := stageChunk
	stageChunk = 2
	t.Cleanup(func() { stageChunk = old })
	f := newCopyFix(t)
	var scans []int
	f.env.hooks.scan = func(n int) { scans = append(scans, n) }
	var want []string
	for i := 0; i < 5; i++ {
		want = append(want, f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: fmt.Sprintf("message %d\n", i)}))
	}
	r := f.ok()
	if r.Added != 5 || r.NewContents != 5 {
		t.Errorf("result %+v", r)
	}
	if got := f.live(alice, "INBOX"); !reflect.DeepEqual(got, sortedOf(want...)) {
		t.Errorf("live %v", got)
	}
	if fmt.Sprint(scans) != "[2 2 1]" {
		t.Errorf("scans of %v GUIDs", scans)
	}
}

// instanceIn is the instance of message guid in one folder generation,
// read by GUID and UIDVALIDITY so that it works once the folder is gone.
func (f *copyFix) instanceIn(g index.GUID, uidv uint32, guid string) index.Instance {
	f.t.Helper()
	var out index.Instance
	found := false
	f.read(func(r *index.ReadTx) error {
		return r.ForEachInstance(g, uidv, func(in index.Instance) error {
			if in.GUID == guid {
				out, found = in, true
			}
			return nil
		})
	})
	if !found {
		f.t.Fatalf("no instance of %s in folder %s/%d", guid, g, uidv)
	}
	return out
}

// journalResolved checks that the removal journal is cleared and that a
// later removal can journal again.
func (f *copyFix) journalResolved() {
	f.t.Helper()
	if j := f.journal(); j != nil {
		f.t.Fatalf("journal %+v is still there", j)
	}
	fo := f.folder(alice, "INBOX")
	if err := index.NewWriter(f.p.Index(f.aid())).JournalRemoval(index.Journal{Job: "j20261107T041000Z-ee33ff", Mailbox: alice,
		FGUID: fo.FGUID, UIDValidity: fo.UIDValidity}); err != nil {
		f.t.Fatalf("a later removal could not journal: %v", err)
	}
}

// A journal whose folder is deleted is resolved by the listing that finds
// the folder gone: the journalled pair is gone with why removed, the rest
// of the folder with why folder.
func TestCopyResolvesAJournalOfADeletedFolder(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m1 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work one\n"})
	m2 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work two\n"})
	f.ok()
	fo := f.folder(alice, "INBOX.Work")
	f.writeJournalIn(alice, "INBOX.Work", m1)
	f.dc.DeleteFolder(alice, "INBOX.Work")
	f.ok()
	if in := f.instanceIn(fo.FGUID, fo.UIDValidity, m1); in.Live() || in.GoneWhy != index.GoneRemoved {
		t.Errorf("the journalled pair: %+v", in)
	}
	if in := f.instanceIn(fo.FGUID, fo.UIDValidity, m2); in.Live() || in.GoneWhy != index.GoneFolder {
		t.Errorf("the pair not journalled: %+v", in)
	}
	f.journalResolved()
}

// A journal of a mailbox that is gone is resolved by the listing that
// finds the mailbox gone.
func TestCopyResolvesAJournalOfAGoneMailbox(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.AddUser(bob, -1)
	m1 := f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob one\n"})
	m2 := f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob two\n"})
	f.ok()
	fo := f.folder(bob, "INBOX")
	f.writeJournalIn(bob, "INBOX", m1)
	os.RemoveAll(filepath.Dir(f.dc.Maildir(bob)))
	f.ok()
	if f.mailboxLive(t, "bob") {
		t.Fatal("bob's mailbox is live")
	}
	if in := f.instanceIn(fo.FGUID, fo.UIDValidity, m1); in.Live() || in.GoneWhy != index.GoneRemoved {
		t.Errorf("the journalled pair: %+v", in)
	}
	if in := f.instanceIn(fo.FGUID, fo.UIDValidity, m2); in.Live() || in.GoneWhy != index.GoneMailbox {
		t.Errorf("the pair not journalled: %+v", in)
	}
	f.journalResolved()
}

// A journal of a folder listed under a new UIDVALIDITY is resolved by
// that listing: a journalled message it no longer lists is gone with why
// removed, one it still lists returns to the candidate pool (gone with its
// old generation, live in the new one).
func TestCopyResolvesAJournalOfANewUIDValidity(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m2 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.ok()
	old := f.folder(alice, "INBOX")
	f.writeJournal(m1, m2)
	f.dc.Delete(alice, "INBOX", m1)
	f.setUIDValidity(alice, "INBOX", old.UIDValidity+7)
	f.ok()
	if in := f.instanceIn(old.FGUID, old.UIDValidity, m1); in.Live() || in.GoneWhy != index.GoneRemoved {
		t.Errorf("the removed pair: %+v", in)
	}
	if in := f.instanceIn(old.FGUID, old.UIDValidity, m2); in.Live() || in.GoneWhy != index.GoneFolder {
		t.Errorf("the pair still listed, in its old generation: %+v", in)
	}
	if got := f.live(alice, "INBOX"); len(got) != 1 || got[0] != m2 {
		t.Errorf("live %v", got)
	}
	f.journalResolved()
}

// A journal whose folder the index no longer holds alive under the
// journal's UIDVALIDITY can never be resolved by a listing; the run
// clears it with a warning, so removal is not blocked for good.
func TestCopyClearsAJournalNoListingCanResolve(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	fo := f.folder(alice, "INBOX")
	if err := index.NewWriter(f.p.Index(f.aid())).JournalRemoval(index.Journal{Job: "j20261106T041000Z-aa11bb", Mailbox: alice,
		FGUID: fo.FGUID, UIDValidity: fo.UIDValidity + 1, Pairs: []index.Pair{{UID: 1, GUID: "x"}}}); err != nil {
		t.Fatal(err)
	}
	r := f.ok()
	if !strings.Contains(strings.Join(r.Warnings, ""), "j20261106T041000Z-aa11bb") {
		t.Errorf("warnings %q", r.Warnings)
	}
	f.journalResolved()
}

// copyMaildir replaces login's Maildir by a copy of from's, Dovecot's
// files included, as "cp -a" of one mailbox to set up another does.
func (f *copyFix) copyMaildir(from, login string) {
	f.t.Helper()
	src, dst := f.dc.Maildir(from), f.dc.Maildir(login)
	if err := os.RemoveAll(dst); err != nil {
		f.t.Fatal(err)
	}
	copyTree(f.t, src, dst)
}

// A mailbox copied from another with its Dovecot files has the same
// INBOX and folder GUIDs. On the first run, both new, the second is
// skipped with a warning and the run is incomplete; the first is archived
// and no commit fails.
func TestCopyCopiedMaildirOnTheFirstRun(t *testing.T) {
	f := newCopyFix(t)
	m1 := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m2 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work\n"})
	f.dc.AddUser(bob, -1)
	f.copyMaildir(alice, bob)
	for i := 0; i < 2; i++ {
		r := f.ok()
		if !strings.Contains(strings.Join(r.Warnings, ""), "copied") {
			t.Fatalf("run %d: warnings %q", i, r.Warnings)
		}
	}
	if got := f.live(alice, "INBOX"); len(got) != 1 || got[0] != m1 {
		t.Errorf("INBOX live %v", got)
	}
	if got := f.live(alice, "INBOX.Work"); len(got) != 1 || got[0] != m2 {
		t.Errorf("Work live %v", got)
	}
	n := 0
	f.read(func(r *index.ReadTx) error {
		return r.ForEachMailbox(func(index.Mailbox) error { n++; return nil })
	})
	if n != 1 {
		t.Errorf("%d mailboxes in the index", n)
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass completed with a mailbox skipped")
	}
}

// The copy appearing after the first mailbox is archived is skipped with
// the same warning, whichever is listed first.
func TestCopyCopiedMaildirOfAnArchivedMailbox(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.ok()
	f.dc.AddUser("aaron@example.test", -1)
	f.copyMaildir(alice, "aaron@example.test")
	r := f.ok()
	if !strings.Contains(strings.Join(r.Warnings, ""), "copied") || !f.mailboxLive(t, "alice") {
		t.Fatalf("warnings %q", r.Warnings)
	}
	f.read(func(rt *index.ReadTx) error {
		return rt.ForEachMailbox(func(m index.Mailbox) error {
			if !reflect.DeepEqual(m.Locals, []string{"alice"}) {
				t.Errorf("mailbox %+v", m)
			}
			return nil
		})
	})
}

// A folder copied from another mailbox with its Dovecot files has the
// other's folder GUID. On the first run, both new, the copy is skipped
// with a warning and no commit fails.
func TestCopyFolderCopiedFromAnotherMailboxOnTheFirstRun(t *testing.T) {
	f := newCopyFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	m2 := f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "work\n"})
	f.dc.AddUser(bob, -1)
	f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob\n"})
	copyTree(t, f.dc.Dir(alice, "INBOX.Work"), f.dc.Dir(bob, "INBOX.Work"))
	r := f.ok()
	if !strings.Contains(strings.Join(r.Warnings, ""), "copied") {
		t.Fatalf("warnings %q", r.Warnings)
	}
	if got := f.live(alice, "INBOX.Work"); len(got) != 1 || got[0] != m2 {
		t.Errorf("Work live %v", got)
	}
	if !f.mailboxLive(t, "bob") || len(f.live(bob, "INBOX")) != 1 {
		t.Error("bob's INBOX was not archived")
	}
	if meta(t, f.p, f.aid()).FirstPassComplete {
		t.Error("the first pass completed with a folder skipped")
	}
}
