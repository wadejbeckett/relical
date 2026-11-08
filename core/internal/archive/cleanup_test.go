package archive

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

// cleanupDry runs archive-cleanup --dry-run a minute after the last step.
func (x *rmFix) cleanupDry(mailbox string, before time.Time) (CleanupPlan, error) {
	x.t.Helper()
	x.f.clock = x.f.clock.Add(time.Minute)
	return CleanupDryRun(context.Background(), x.env, x.inv, "example.test", mailbox, before.Unix())
}

// cleanupRun runs archive-cleanup --plan an hour after the last step.
func (x *rmFix) cleanupRun(mailbox, plan, confirm string) (ArchiveRun, error) {
	x.t.Helper()
	x.f.clock = x.f.clock.Add(time.Hour)
	x.f.rs.SetNow(x.f.clock)
	x.runs++
	return RunCleanup(context.Background(), x.env, x.inv, "example.test", mailbox, plan, confirm)
}

// cleanupOne runs the clean-up of plan and returns its one result.
func (x *rmFix) cleanupOne(plan string) job.Result {
	x.t.Helper()
	out, err := x.cleanupRun("", plan, "example.test")
	if err != nil {
		x.t.Fatal(err)
	}
	if len(out.Results) != 1 || out.Results[0].Archive == nil {
		x.t.Fatalf("results %+v", out.Results)
	}
	return out.Results[0]
}

// noSpool fails the test when the dry run left a file in the archive's
// state or spool directory.
func (x *rmFix) noSpool() {
	x.t.Helper()
	for _, dir := range []string{x.f.p.Dir(x.f.aid()), spoolPath(x.f.p, x.f.aid())} {
		ents, err := os.ReadDir(dir)
		if err != nil && !os.IsNotExist(err) {
			x.t.Fatal(err)
		}
		for _, e := range ents {
			if strings.Contains(e.Name(), "plan") || dir != x.f.p.Dir(x.f.aid()) {
				x.t.Errorf("the dry run left %s in %s", e.Name(), dir)
			}
		}
	}
}

// plans are the ids of the plans the index holds.
func (x *rmFix) plans() []string {
	x.t.Helper()
	var ids []string
	x.f.read(func(r *index.ReadTx) error {
		return r.ForEachPlan(func(p index.Plan) error { ids = append(ids, p.ID); return nil })
	})
	return ids
}

// runsOf counts the runs the index recorded.
func (x *rmFix) runsOf() int {
	x.t.Helper()
	n := 0
	x.f.read(func(r *index.ReadTx) error {
		return r.ForEachRun(func(index.Run) error { n++; return nil })
	})
	return n
}

// planOf is the stored plan id with its items.
func (x *rmFix) planOf(id string) (index.Plan, []index.PlanItem) {
	x.t.Helper()
	var p index.Plan
	var items []index.PlanItem
	x.f.read(func(r *index.ReadTx) error {
		var ok bool
		var err error
		if p, ok, err = r.Plan(id); err != nil || !ok {
			x.t.Fatalf("plan %s: %v %v", id, ok, err)
		}
		return r.ForEachPlanItem(id, func(it index.PlanItem) error {
			items = append(items, it)
			return nil
		})
	})
	return p, items
}

var planIDRE = regexp.MustCompile(`^p[0-9a-f]{16}$`)

// The dry run lists the mailboxes (doveadm, no restic), counts what
// would go now and what is older than the date but kept (flagged with
// keep_flagged, in a restore folder), stores only the plan, valid 24
// hours, and prints its id; the run then removes exactly what the dry
// run counted, with action cleanup, no cap and no grace, whatever the
// mode.
func TestCleanupDryRunCountsEqualRunCounts(t *testing.T) {
	x := newRmFix(t)
	x.archive().Mode = "copy"
	x.env.Copy.Archive.RemovalCapMessages, x.env.Copy.Archive.RemovalCapPercent = 1, 1
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	b := x.deliver("INBOX.Work", "old two\n", x.old(), "S")
	fl := x.deliver("INBOX", "flagged\n", x.old(), "FS")
	y := x.deliver("INBOX", "young\n", x.young(), "S")
	rf := x.deliver("INBOX.Restored 2026-01-02 0a1b2c3d", "restored\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	runs, restic, expunges := x.runsOf(), len(x.f.rs.Calls()), len(x.expunges())
	before := x.f.clock.Add(-7 * 24 * time.Hour)
	p, err := x.cleanupDry("", before)
	if err != nil {
		t.Fatal(err)
	}
	if !planIDRE.MatchString(p.Plan) {
		t.Errorf("plan id %q", p.Plan)
	}
	removable := uint64(len("old one\nold two\n"))
	want := CleanupPlan{Plan: p.Plan, Expires: stamp(x.f.clock.Add(24 * time.Hour)), Domain: "example.test", Before: before.Unix(),
		Mailboxes: []CleanupMailbox{{Login: alice, RemoveMessages: 2, RemoveBytes: removable, KeptFlagged: 1, ExemptFolders: 1}},
		Total:     DryRunTotal{RemoveMessages: 2, RemoveBytes: removable}, Warnings: []string{}}
	if jsonOf(p) != jsonOf(want) {
		t.Errorf("dry run\n%s\nwant\n%s", jsonOf(p), jsonOf(want))
	}
	if x.runsOf() != runs || len(x.f.rs.Calls()) != restic || len(x.expunges()) != expunges {
		t.Error("the dry run copied, called restic or expunged")
	}
	x.noSpool()
	stored, items := x.planOf(p.Plan)
	if stored.Kind != "cleanup" || stored.Cutoff != before.Unix() || stored.Mailbox != "" || stored.Items != 2 ||
		len(stored.Mailboxes) != 1 || stored.Mailboxes[0] != (index.PlanMailbox{Login: alice, Items: 2}) ||
		stored.Created != x.f.clock.Unix() || stored.Expires != x.f.clock.Add(24*time.Hour).Unix() || stored.Bytes != removable {
		t.Errorf("stored plan %+v", stored)
	}
	var guids []string
	for _, it := range items {
		guids = append(guids, it.GUID)
	}
	sort.Strings(guids)
	if w := sortedCopy([]string{a, b}); strings.Join(guids, ",") != strings.Join(w, ",") {
		t.Errorf("plan items %q, want %q", guids, w)
	}

	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if !r.OK || r.Action != "cleanup" || rm.State != job.RemovalDone || rm.Plan != p.Plan || rm.Planned == nil || *rm.Planned != 2 ||
		rm.Candidates != 2 || rm.Removed != p.Total.RemoveMessages || rm.RemovedBytes != p.Total.RemoveBytes || rm.Capped != 0 {
		t.Errorf("clean-up %+v %+v", r, rm)
	}
	if r.Note != "plan "+p.Plan+": 2 of 2 planned messages removed" {
		t.Errorf("note %q", r.Note)
	}
	if x.has("INBOX", a) || x.has("INBOX.Work", b) || !x.has("INBOX", fl) || !x.has("INBOX", y) || !x.has("INBOX.Restored 2026-01-02 0a1b2c3d", rf) {
		t.Error("the clean-up did not remove exactly what the dry run counted")
	}
	if g := x.gone(); g[index.GoneCleanup] != 2 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	// R5 and R6 ran in the clean-up's job: each removed content was read
	// back from the destination and its live file hashed before the
	// expunge of its folder.
	read, hashed, expunged := map[string]bool{}, map[string]bool{}, 0
	for _, je := range x.events {
		if je.run != x.runs {
			continue
		}
		switch je.e.Kind {
		case evReadBack:
			for _, sha := range je.e.SHAs {
				read[sha] = true
			}
		case evHash:
			for _, sha := range je.e.SHAs {
				if !read[sha] {
					t.Errorf("content %s hashed live before it was read back", sha)
				}
				hashed[sha] = true
			}
		case evExpunge:
			expunged += len(je.e.Pairs)
		}
	}
	for _, body := range []string{"old one\n", "old two\n"} {
		if sha := shaOf(body); !read[sha] || !hashed[sha] {
			t.Errorf("%q removed without its read-back (%v) or live hash (%v)", body, read[sha], hashed[sha])
		}
	}
	if expunged != 2 {
		t.Errorf("%d pairs expunged", expunged)
	}
	// The result has the contract's keys (cli/archive-cleanup.json).
	var doc map[string]any
	json.Unmarshal([]byte(jsonOf(r.Archive.Removal)), &doc)
	var keys []string
	for k := range doc {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	if strings.Join(keys, ",") != "candidates,capped,mailboxes,plan,planned,removed,removed_bytes,state" {
		t.Errorf("removal keys %q", keys)
	}
	if got := jsonOf(rm.Mailboxes); got != `[{"login":"alice@example.test","planned":2,"removed":2,"skipped":0}]` {
		t.Errorf("mailboxes %s", got)
	}
}

func sortedCopy(s []string) []string {
	c := append([]string(nil), s...)
	sort.Strings(c)
	return c
}

// Mail older than the date that is not archived yet is planned as
// "archived first": the run archives it first, past the run's budget,
// which holds only for younger mail, and removes it with the rest; the
// younger mail the budget left waits for the next run, and the mailbox
// still counts as listed whole.
func TestCleanupArchivesFirstPastTheBudget(t *testing.T) {
	x := newRmFix(t)
	x.archive().Mode = "copy"
	a := x.deliver("INBOX", "archived\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	y1 := x.deliver("INBOX", "young one\n", x.young(), "S")
	b := x.deliver("INBOX", "late old one\n", x.old(), "S")
	y2 := x.deliver("INBOX.Work", "young two\n", x.young(), "S")
	c := x.deliver("INBOX.Work", "late old two\n", x.old(), "S")
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	first := uint64(len("late old one\nlate old two\n"))
	if m := p.Mailboxes; len(m) != 1 || m[0].RemoveMessages != 1 || m[0].RemoveBytes != uint64(len("archived\n")) ||
		m[0].ArchiveFirstMessages != 2 || m[0].ArchiveFirstBytes != first || p.Total.RemoveMessages != 1 {
		t.Fatalf("dry run %s", jsonOf(p))
	}
	x.env.Copy.Archive.RunBudgetBytes = 1
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if !r.OK || rm.State != job.RemovalDone || *rm.Planned != 3 || rm.Removed != 3 || r.Archive.Added != 2 {
		t.Errorf("clean-up %+v %+v", r, rm)
	}
	if !strings.Contains(r.Note, "plan "+p.Plan+": 3 of 3 planned messages removed") || !strings.Contains(r.Note, "behind") {
		t.Errorf("note %q", r.Note)
	}
	if x.has("INBOX", a) || x.has("INBOX", b) || x.has("INBOX.Work", c) || !x.has("INBOX", y1) || !x.has("INBOX.Work", y2) {
		t.Error("the clean-up did not archive and remove exactly the old mail")
	}
	if l := x.f.live(alice, "INBOX"); len(l) != 0 {
		t.Errorf("the budget did not hold for young mail: %q", l)
	}
	// The next scheduled run archives the young mail.
	x.env.Copy.Archive.RunBudgetBytes = 1 << 30
	if r := x.one(); !r.OK || r.Archive.Added != 2 {
		t.Errorf("next run %+v", r.Archive)
	}
}

// A clean-up is refused, with nothing copied, read back or removed, when
// --confirm differs from the domain, the plan is not one of the
// archive's, it was made for another mailbox, or it expired.
func TestCleanupRefusesPlans(t *testing.T) {
	x := newRmFix(t)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	all, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	one, err := x.cleanupDry("alice", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	runs, restic := x.runsOf(), len(x.f.rs.Calls())
	for _, c := range []struct{ mailbox, plan, confirm, want string }{
		{"", all.Plan, "other.example.test", `--confirm "other.example.test" is not the domain example.test`},
		{"", all.Plan, "EXAMPLE.TEST", `--confirm "EXAMPLE.TEST" is not the domain example.test`},
		{"", "p0123456789abcdef", "example.test", "plan p0123456789abcdef is not a plan of the archive of example.test"},
		{"bob", all.Plan, "example.test", "plan " + all.Plan + " was made for every mailbox of example.test, not for bob"},
		{"bob", one.Plan, "example.test", "plan " + one.Plan + " was made for mailbox alice, not for bob"},
	} {
		out, err := x.cleanupRun(c.mailbox, c.plan, c.confirm)
		if err == nil || !strings.Contains(err.Error(), c.want) || !strings.HasSuffix(err.Error(), "; nothing was done") || len(out.Results) != 0 {
			t.Errorf("%+v: %v %+v", c, err, out)
		}
	}
	x.f.clock = x.f.clock.Add(24 * time.Hour)
	out, err := x.cleanupRun("", all.Plan, "example.test")
	if err == nil || !strings.Contains(err.Error(), "plan "+all.Plan+" expired at ") || len(out.Results) != 0 {
		t.Errorf("expired plan: %v %+v", err, out)
	}
	if x.runsOf() != runs || len(x.f.rs.Calls()) != restic || len(x.expunges()) != 0 || !x.has("INBOX", a) {
		t.Error("a refused clean-up did something")
	}
	// A plan of another domain's archive is not in this archive's index.
	other := newRmFix(t)
	other.deliver("INBOX", "old one\n", other.old(), "S")
	other.one()
	op, err := other.cleanupDry("", other.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := x.cleanupRun("", op.Plan, "example.test"); err == nil || !strings.Contains(err.Error(), "is not a plan of the archive of example.test") {
		t.Errorf("another archive's plan: %v", err)
	}
}

// A message that arrives after the dry run, however old its date, is not
// in the plan and stays; the run archives it.
func TestCleanupLeavesMailAddedAfterTheDryRun(t *testing.T) {
	x := newRmFix(t)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	b := x.deliver("INBOX.Work", "old two\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 2 {
		t.Fatalf("%+v %v", p, err)
	}
	c := x.deliver("INBOX", "arrived later\n", x.old(), "S")
	d := x.deliver("INBOX.Work", "arrived later too\n", x.old().Add(-time.Hour), "S")
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if !r.OK || rm.State != job.RemovalDone || rm.Removed != 2 || rm.Candidates != 2 || *rm.Planned != 2 || r.Archive.Added != 2 {
		t.Errorf("clean-up %+v %+v", r, rm)
	}
	if x.has("INBOX", a) || x.has("INBOX.Work", b) || !x.has("INBOX", c) || !x.has("INBOX.Work", d) {
		t.Error("a message added after the dry run was removed, or a planned one stayed")
	}
}

// One mailbox: the plan names that mailbox's messages only, and the run
// removes from it alone.
func TestCleanupOfOneMailbox(t *testing.T) {
	x := newRmFix(t)
	x.f.dc.AddUser(bob, -1)
	a := x.deliver("INBOX", "alice's\n", x.old(), "S")
	b := x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's\n", Received: x.old(), Flags: "S"})
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	p, err := x.cleanupDry("alice", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || len(p.Mailboxes) != 1 || p.Mailboxes[0].Login != alice || p.Total.RemoveMessages != 1 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	if st, _ := x.planOf(p.Plan); st.Mailbox != "alice" {
		t.Errorf("plan mailbox %q", st.Mailbox)
	}
	both, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || len(both.Mailboxes) != 2 || both.Mailboxes[0].Login != alice || both.Mailboxes[1].Login != bob || both.Total.RemoveMessages != 2 {
		t.Fatalf("%s %v", jsonOf(both), err)
	}
	out, err := x.cleanupRun("alice", p.Plan, "example.test")
	if err != nil || len(out.Results) != 1 || out.Results[0].Archive.Removal.Removed != 1 {
		t.Fatalf("%+v %v", out, err)
	}
	if x.has("INBOX", a) {
		t.Error("alice's message stayed")
	}
	if _, ok := x.f.dc.File(bob, "INBOX", b); !ok {
		t.Error("bob's message was removed by a clean-up of alice")
	}
	if _, err := x.cleanupDry("carol", x.f.clock.Add(-7*24*time.Hour)); err == nil || err.Error() != "example.test has no mailbox carol; nothing was planned" {
		t.Errorf("unknown mailbox: %v", err)
	}
}

// The dry run is refused with nothing planned for a date less than a day
// before either clock, a domain that is not active or has no archive,
// and an archive whose run.lock stays held.
func TestCleanupDryRunRefusals(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	if _, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour)); err == nil || err.Error() != "domain example.test has no archive yet; nothing was planned" {
		t.Errorf("no archive: %v", err)
	}
	x.one()
	if _, err := x.cleanupDry("", x.f.clock.Add(-23*time.Hour)); err == nil || !strings.Contains(err.Error(), "is less than a day in the past; nothing was planned") {
		t.Errorf("recent date: %v", err)
	}
	real := x.f.clock
	x.env.Clock = func() time.Time { return real.Add(-10 * 24 * time.Hour) }
	if _, err := x.cleanupDry("", real.Add(-5*24*time.Hour)); err == nil || !strings.Contains(err.Error(), "is less than a day in the past") {
		t.Errorf("date after the arithmetic clock: %v", err)
	}
	x.env.Clock = func() time.Time { return x.f.clock }
	x.domain().State = "frozen"
	if _, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour)); err == nil || err.Error() != "domain example.test is frozen in the inventory; nothing was planned" {
		t.Errorf("frozen: %v", err)
	}
	x.domain().State = "active"
	defer func(d time.Duration) { OneLockWait = d }(OneLockWait)
	OneLockWait = 10 * time.Millisecond
	l, err := LockRun(x.f.p, x.f.aid(), 0)
	if err != nil {
		t.Fatal(err)
	}
	_, err = x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	l.Release()
	if err == nil || !errors.Is(err, ErrBusy) || !strings.HasSuffix(err.Error(), "; nothing was planned") {
		t.Errorf("busy: %v", err)
	}
}

// A clean-up whose removal stopped (here an expunge that removed nothing
// it named) fails: the next run does not carry the plan, so the error
// says how far it got and asks for a new dry run, and nothing says the
// next run goes on with it.
func TestCleanupWhoseRemovalStoppedFails(t *testing.T) {
	x := newRmFix(t)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 1 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	x.f.dc.Fault(dovecotmodel.Fault{Command: "expunge", Exit: 0})
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	stop := `an expunge in folder "INBOX" of alice@example.test did not remove 1 message it named; removal stops until the alarm is acknowledged`
	if r.OK || rm.State != job.RemovalStopped || rm.Reason != stop {
		t.Fatalf("clean-up %+v %+v", r, rm)
	}
	if want := "plan " + p.Plan + ": removal stopped after 0 of 1 planned messages: " + stop + "; run a new dry run to continue"; r.Error != want {
		t.Errorf("error %q\nwant  %q", r.Error, want)
	}
	if strings.Contains(r.Note+r.Error, "next run") {
		t.Errorf("a clean-up's result says the next run goes on: %q %q", r.Note, r.Error)
	}
	if got := jsonOf(rm.Mailboxes); got != `[{"login":"alice@example.test","planned":1,"removed":0,"skipped":1,"reason":"removal stopped: `+strings.ReplaceAll(stop, `"`, `\"`)+`"}]` {
		t.Errorf("mailboxes %s", got)
	}
	if !x.has("INBOX", a) {
		t.Error("the message the expunge did not take is gone")
	}
}

// A clean-up whose removal was skipped (here: the archive key was never
// escrowed) removed nothing and fails, with the plan and the reason.
func TestCleanupWhoseRemovalWasSkippedFails(t *testing.T) {
	x := newRmFix(t)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 1 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if r.OK || rm.State != job.RemovalSkipped || rm.Reason != "the archive key was never escrowed" || rm.Removed != 0 {
		t.Fatalf("clean-up %+v %+v", r, rm)
	}
	if want := "plan " + p.Plan + ": nothing was removed: the archive key was never escrowed"; r.Error != want {
		t.Errorf("error %q, want %q", r.Error, want)
	}
	if got := jsonOf(rm.Mailboxes); got != `[{"login":"alice@example.test","planned":1,"removed":0,"skipped":1,"reason":"removal was skipped: the archive key was never escrowed"}]` {
		t.Errorf("mailboxes %s", got)
	}
	if !x.has("INBOX", a) || len(x.expunges()) != 0 {
		t.Error("a skipped clean-up removed mail")
	}
}

// The result says, by mailbox, what was planned, removed and left, and
// why. Messages the user deleted or flagged since the dry run are left
// without a failure.
func TestCleanupReportsEachMailbox(t *testing.T) {
	x := newRmFix(t)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	b := x.deliver("INBOX", "old two\n", x.old(), "S")
	c := x.deliver("INBOX.Work", "old three\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 3 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	x.f.dc.Delete(alice, "INBOX", b)
	x.f.dc.SetFlags(alice, "INBOX.Work", c, "FS")
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if !r.OK || r.Error != "" || rm.State != job.RemovalDone || rm.Removed != 1 || r.Note != "plan "+p.Plan+": 1 of 3 planned messages removed" {
		t.Fatalf("clean-up %+v %+v", r, rm)
	}
	want := `[{"login":"alice@example.test","planned":3,"removed":1,"skipped":2,"reason":"1 message was flagged since the dry run (keep_flagged); 1 message was deleted, moved or changed since the dry run"}]`
	if got := jsonOf(rm.Mailboxes); got != want {
		t.Errorf("mailboxes %s\nwant      %s", got, want)
	}
	if x.has("INBOX", a) || !x.has("INBOX.Work", c) {
		t.Error("the clean-up removed the wrong messages")
	}
}

// A planned mailbox that the run could not list whole (its fetch fails)
// is not passed over: its entry names why, and the clean-up fails while
// the other mailbox is cleaned up.
func TestCleanupFailsForAPlannedMailboxLeftOut(t *testing.T) {
	x := newRmFix(t)
	x.f.dc.AddUser(bob, -1)
	a := x.deliver("INBOX", "alice's\n", x.old(), "S")
	b := x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's\n", Received: x.old(), Flags: "S"})
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 2 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	// bob's INBOX changed, so the run fetches it, and the fetch fails.
	x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "new\n", Received: x.young(), Flags: "S"})
	x.f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Login: bob, Exit: 1, Stderr: "doveadm(bob@example.test): Error: boom"})
	r := x.cleanupOne(p.Plan)
	rm := r.Archive.Removal
	if r.OK || rm.State != job.RemovalDone || rm.Removed != 1 {
		t.Fatalf("clean-up %+v %+v", r, rm)
	}
	ms := rm.Mailboxes
	if len(ms) != 2 || ms[0] != (job.RemovalMailbox{Login: alice, Planned: 1, Removed: 1}) ||
		ms[1].Login != bob || ms[1].Planned != 1 || ms[1].Removed != 0 || ms[1].Skipped != 1 || !ms[1].Failed ||
		!strings.HasPrefix(ms[1].Reason, `this run did not list the mailbox whole: folder "INBOX": its messages could not be listed (`) {
		t.Fatalf("mailboxes %s", jsonOf(ms))
	}
	if want := "plan " + p.Plan + ": 1 of 2 planned messages removed; bob@example.test: 1 planned message left: " + ms[1].Reason + "; run a new dry run to continue"; r.Error != want {
		t.Errorf("error %q\nwant  %q", r.Error, want)
	}
	if x.has("INBOX", a) {
		t.Error("alice's message stayed")
	}
	if _, ok := x.f.dc.File(bob, "INBOX", b); !ok {
		t.Error("bob's message went although his mailbox was not listed whole")
	}
}

// Each dry run deletes the plans that expired, with their items, so the
// index never holds more than a day's plans.
func TestCleanupDryRunDeletesExpiredPlans(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	first, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	second, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	if got := x.plans(); len(got) != 2 {
		t.Fatalf("plans %q: a valid plan was deleted", got)
	}
	x.f.clock = x.f.clock.Add(25 * time.Hour)
	third, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	if got := x.plans(); len(got) != 1 || got[0] != third.Plan {
		t.Errorf("plans %q, want only %s", got, third.Plan)
	}
	x.f.read(func(r *index.ReadTx) error {
		for _, id := range []string{first.Plan, second.Plan} {
			r.ForEachPlanItem(id, func(index.PlanItem) error {
				t.Errorf("plan %s left items", id)
				return nil
			})
		}
		return nil
	})
}

// The dry run spools in the archive's spool directory, which it empties
// when it begins and ends: what a killed dry run left there goes.
func TestCleanupDryRunEmptiesTheSpool(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	dir := spoolPath(x.f.p, x.f.aid())
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	for _, n := range []string{planSpool, "plan-fetch-0123456789abcdef0123456789abcdef"} {
		if err := os.WriteFile(filepath.Join(dir, n), []byte("left by a killed dry run\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || p.Total.RemoveMessages != 1 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	x.noSpool()
}

// The dry run skips, with a warning and nothing planned, what the copy
// skips: a mailbox whose local part Relical does not archive, a folder
// GUID Dovecot lists twice (a folder copied with its dovecot-uidlist), a
// folder with UIDVALIDITY 0 and a folder the index holds under another
// mailbox. The rest of the domain is planned.
func TestCleanupDryRunSkipsWhatTheCopySkips(t *testing.T) {
	x := newRmFix(t)
	x.f.dc.AddUser(bob, -1)
	a := x.deliver("INBOX", "old one\n", x.old(), "S")
	x.deliver("INBOX.Work", "old work\n", x.old(), "S")
	x.deliver("INBOX.Lists", "old list\n", x.old(), "S")
	x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's\n", Received: x.old(), Flags: "S"})
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	copyTree(t, x.f.dc.Dir(alice, "INBOX.Work"), x.f.dc.Dir(alice, "INBOX.Zcopy"))
	copyTree(t, x.f.dc.Dir(alice, "INBOX.Lists"), x.f.dc.Dir(bob, "INBOX.Lists"))
	mailboxes := x.env.Copy.Mailboxes
	x.env.Copy.Mailboxes = func(d string) ([]locator.Mailbox, error) {
		ms, err := mailboxes(d)
		return append(ms, locator.Mailbox{Name: "-odd", Login: "-odd@example.test", Path: "/nonexistent/-odd/Maildir"}), err
	}
	p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	if len(p.Mailboxes) != 2 || p.Mailboxes[0].Login != alice || p.Mailboxes[0].RemoveMessages != 2 || p.Mailboxes[0].SkippedFolders != 2 ||
		p.Mailboxes[1].Login != bob || p.Mailboxes[1].RemoveMessages != 1 || p.Mailboxes[1].SkippedFolders != 1 || p.Total.RemoveMessages != 3 {
		t.Errorf("dry run %s", jsonOf(p))
	}
	w := strings.Join(p.Warnings, "\n")
	for _, s := range []string{
		"mailbox -odd@example.test: its local part is not one Relical archives; skipped, nothing of it was planned",
		`mailbox alice@example.test, folder "INBOX.Work": Dovecot lists folder GUID`,
		`mailbox alice@example.test, folder "INBOX.Zcopy": Dovecot lists folder GUID`,
		`mailbox bob@example.test, folder "INBOX.Lists": the index holds folder`,
	} {
		if !strings.Contains(w, s) {
			t.Errorf("no warning %q in\n%s", s, w)
		}
	}
	_, items := x.planOf(p.Plan)
	var guids []string
	for _, it := range items {
		guids = append(guids, it.GUID)
	}
	if len(items) != 3 || !strings.Contains(strings.Join(guids, ","), a) {
		t.Errorf("plan items %q", guids)
	}

	// A folder with UIDVALIDITY 0 is skipped too.
	inbox := x.f.folder(alice, "INBOX")
	x.env.Copy.Mailboxes = mailboxes
	x.f.dc.Fault(dovecotmodel.Fault{Command: "mailbox status", Login: alice, Times: 1, Stdout: fmt.Sprintf(
		"mailbox\tguid\tuidvalidity\nINBOX\t%s\t%d\nINBOX.Work\t%s\t0\n", inbox.FGUID, inbox.UIDValidity, x.f.folder(alice, "INBOX.Work").FGUID)})
	p, err = x.cleanupDry("alice", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || len(p.Mailboxes) != 1 || p.Mailboxes[0].RemoveMessages != 1 || p.Mailboxes[0].SkippedFolders != 1 ||
		!strings.Contains(strings.Join(p.Warnings, ""), `folder "INBOX.Work": Dovecot gave it UIDVALIDITY 0; skipped`) {
		t.Errorf("UIDVALIDITY 0: %s %v", jsonOf(p), err)
	}
}

// The date must be a day before the real clock too: an arithmetic clock
// ahead of it does not let a date less than a day before the real clock
// through, and nothing is planned.
func TestCleanupDryRunChecksTheRealClock(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	real := x.f.clock
	x.env.Clock = func() time.Time { return real.Add(10 * 24 * time.Hour) }
	before := real.Add(-5 * time.Hour)
	if _, err := x.cleanupDry("", before); err == nil || err.Error() != fmt.Sprintf("the date %d is less than a day in the past; nothing was planned", before.Unix()) {
		t.Errorf("date after the real clock: %v", err)
	}
	if got := x.plans(); len(got) != 0 {
		t.Errorf("plans %q", got)
	}
}

// A clean-up whose read-back of a group fails (restic restore exits
// non-zero, or fewer files arrive than were asked for) removes nothing
// of the group and fails, naming the read-back as why the mailbox's
// planned messages were left: the failure is never put down to the
// mailbox's user.
func TestCleanupFailsWhenTheReadBackFails(t *testing.T) {
	for name, fault := range map[string]resticmodel.Fault{
		"restore fails":   {Command: "restore", Times: 1, Exit: 1, Stderr: "Fatal: unable to open repository: connection lost"},
		"no file arrives": {Command: "restore", Times: 1, Exit: 0, Stdout: ""},
	} {
		t.Run(name, func(t *testing.T) {
			x := newRmFix(t)
			a := x.deliver("INBOX", "old one\n", x.old(), "S")
			if r := x.one(); !r.OK {
				t.Fatalf("%+v", r)
			}
			x.escrow()
			p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
			if err != nil || p.Total.RemoveMessages != 1 {
				t.Fatalf("%s %v", jsonOf(p), err)
			}
			x.f.rs.Fault(fault)
			r := x.cleanupOne(p.Plan)
			rm := r.Archive.Removal
			ms := rm.Mailboxes
			if r.OK || rm.Removed != 0 || len(ms) != 1 || !ms[0].Failed || ms[0].Skipped != 1 ||
				!strings.HasPrefix(ms[0].Reason, "the read-back of snapshot ") || strings.Contains(ms[0].Reason, "mail client") {
				t.Fatalf("clean-up %+v\nmailboxes %s", r, jsonOf(ms))
			}
			if want := "plan " + p.Plan + ": 0 of 1 planned messages removed; " + alice + ": 1 planned message left: " + ms[0].Reason + "; run a new dry run to continue"; r.Error != want {
				t.Errorf("error %q\nwant  %q", r.Error, want)
			}
			if !x.has("INBOX", a) {
				t.Error("the message went although its read-back failed")
			}
		})
	}
}

// A clean-up whose planned messages were all deleted, or all flagged,
// by the mailbox's user since the dry run has nothing to remove; it
// succeeds and says so, mailbox by mailbox.
func TestCleanupOfMailTheUserChangedSinceTheDryRun(t *testing.T) {
	for name, tc := range map[string]struct {
		change func(x *rmFix, guid string)
		reason string
	}{
		"deleted": {func(x *rmFix, g string) { x.f.dc.Delete(alice, "INBOX", g) }, "1 message was deleted, moved or changed since the dry run"},
		"flagged": {func(x *rmFix, g string) { x.f.dc.SetFlags(alice, "INBOX", g, "FS") }, "1 message was flagged since the dry run (keep_flagged)"},
	} {
		t.Run(name, func(t *testing.T) {
			x := newRmFix(t)
			a := x.deliver("INBOX", "old one\n", x.old(), "S")
			if r := x.one(); !r.OK {
				t.Fatalf("%+v", r)
			}
			x.escrow()
			p, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
			if err != nil || p.Total.RemoveMessages != 1 {
				t.Fatalf("%s %v", jsonOf(p), err)
			}
			tc.change(x, a)
			r := x.cleanupOne(p.Plan)
			rm := r.Archive.Removal
			if !r.OK || r.Error != "" || rm.State != job.RemovalDone || rm.Removed != 0 || r.Note != "plan "+p.Plan+": 0 of 1 planned messages removed" {
				t.Fatalf("clean-up %+v %+v", r, rm)
			}
			want := `[{"login":"alice@example.test","planned":1,"removed":0,"skipped":1,"reason":"` + tc.reason + `"}]`
			if got := jsonOf(rm.Mailboxes); got != want {
				t.Errorf("mailboxes %s\nwant      %s", got, want)
			}
		})
	}
}

// A clean-up's budget is lifted only for the messages its plan names: a
// clean-up of one mailbox does not archive the old mail of another
// mailbox past the run's budget, which waits for the next run.
func TestCleanupLiftsTheBudgetOnlyForItsPlan(t *testing.T) {
	x := newRmFix(t)
	x.f.dc.AddUser(bob, -1)
	x.deliver("INBOX", "alice's\n", x.old(), "S")
	x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's\n", Received: x.old(), Flags: "S"})
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	late := x.deliver("INBOX", "alice's late old one\n", x.old(), "S")
	for i := 0; i < 5; i++ {
		x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: fmt.Sprintf("bob's old %d\n", i), Received: x.old(), Flags: "S"})
	}
	p, err := x.cleanupDry("alice", x.f.clock.Add(-7*24*time.Hour))
	if err != nil || len(p.Mailboxes) != 1 || p.Mailboxes[0].ArchiveFirstMessages != 1 {
		t.Fatalf("%s %v", jsonOf(p), err)
	}
	x.env.Copy.Archive.RunBudgetBytes = 1
	out, err := x.cleanupRun("alice", p.Plan, "example.test")
	if err != nil || len(out.Results) != 1 {
		t.Fatalf("%+v %v", out, err)
	}
	r := out.Results[0]
	if rm := r.Archive.Removal; !r.OK || rm.Removed != 2 {
		t.Fatalf("clean-up %+v %+v", r, rm)
	}
	// Under the run's budget of 1 byte at most one of bob's messages is
	// staged before the budget is spent; alice's planned one is staged
	// past it.
	if r.Archive.Added > 2 {
		t.Errorf("the clean-up archived %d messages: bob's old mail went past the budget", r.Archive.Added)
	}
	if x.has("INBOX", late) {
		t.Error("alice's planned message stayed")
	}
}

// Every archive run deletes the plans that expired, so a plan never
// outlives its day by more than the time to the next run.
func TestArchiveRunDeletesExpiredPlans(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	old, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	x.f.clock = x.f.clock.Add(13 * time.Hour)
	young, err := x.cleanupDry("", x.f.clock.Add(-7*24*time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	x.f.clock = x.f.clock.Add(10 * time.Hour)
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	if got := x.plans(); len(got) != 1 || got[0] != young.Plan {
		t.Errorf("plans %q, want only %s (%s expired)", got, young.Plan, old.Plan)
	}
}
