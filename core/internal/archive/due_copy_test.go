package archive

import (
	"context"
	"os"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// dueWithCopy runs `archive --due` over the copy fixture with the real
// copy, reconcile and confirmation.
type dueWithCopy struct {
	f   *copyFix
	env SchedEnv
	inv inventory.Inventory
}

func newDueWithCopy(t *testing.T) *dueWithCopy {
	f := newCopyFix(t)
	f.env.Reconciler, f.env.Confirmer = RepositoryReconciler{}, ReadBackConfirmer{}
	cfg := testConfig()
	cfg.Archive = f.env.Archive
	s := f.cd.Subscription
	s.MailDomains, s.PanelStatus = []string{"example.test"}, "active"
	s.Archive = &inventory.Archive{Mode: "copy", IntervalHours: 12, Domains: []inventory.ArchiveDomain{f.cd.Domain}}
	return &dueWithCopy{f: f, inv: inventory.Inventory{Version: 2, Subscriptions: []inventory.Subscription{s}},
		env: SchedEnv{Copy: f.env, Cfg: cfg, Destinations: testDestinations, Clock: func() time.Time { return f.clock }}}
}

// run runs archive --due after advancing the clock and returns the
// restic calls it made, by command.
func (d *dueWithCopy) run(after time.Duration) (ArchiveRun, map[string]int) {
	d.f.t.Helper()
	d.f.clock = d.f.clock.Add(after)
	before := d.f.resticCalls()
	due, err := LockDue(d.f.p)
	if err != nil {
		d.f.t.Fatal(err)
	}
	out := RunDue(context.Background(), due, d.env, d.inv, false)
	due.Release()
	diff := map[string]int{}
	for k, v := range d.f.resticCalls() {
		if n := v - before[k]; n != 0 {
			diff[k] = n
		}
	}
	return out, diff
}

// Finding P2: restic calls are counted per run. An archive that is not
// due makes none; an unchanged archive's run makes four (the copy's
// config id and unlock, reconcile's snapshot list and snapshot files);
// new mail in one folder adds its backup and the confirmation's
// read-back. The first run also makes the week's check.
func TestRunDueResticCallsPerArchive(t *testing.T) {
	d := newDueWithCopy(t)
	d.f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	d.f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "two\n"})
	out, first := d.run(time.Hour)
	if len(out.Results) != 1 || !out.Results[0].OK || !out.KeyCreated {
		t.Fatalf("first run %+v", out)
	}
	if first["check"] != 1 || first["stats"] != 1 {
		t.Errorf("the first run made no check: %v", first)
	}
	if _, err := os.Stat(d.f.p.watchPath(d.f.aid())); err != nil {
		t.Errorf("no watch file: %v", err)
	}
	t.Logf("first run (creates, copies, checks): %v", first)

	out, calls := d.run(time.Hour)
	if len(out.Results) != 0 || len(calls) != 0 {
		t.Errorf("an archive that is not due ran (%+v) or called restic %v", out.Results, calls)
	}

	out, calls = d.run(12 * time.Hour)
	want := map[string]int{"cat config": 1, "unlock": 1, "snapshots": 1, "list snapshots": 1}
	if len(out.Results) != 1 || !out.Results[0].OK || !reflect.DeepEqual(calls, want) {
		t.Errorf("an unchanged archive's run: %+v, restic calls %v, want %v", out.Results, calls, want)
	}

	d.f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "three\n"})
	out, calls = d.run(12 * time.Hour)
	if len(out.Results) != 1 || !out.Results[0].OK || out.Results[0].Archive.Added != 1 {
		t.Fatalf("a run with new mail: %+v", out.Results)
	}
	t.Logf("a run with one new message in one folder: %v", calls)
	if want := map[string]int{"cat config": 1, "unlock": 1, "snapshots": 1, "list snapshots": 1, "backup": 1, "dump": 1}; !reflect.DeepEqual(calls, want) {
		t.Errorf("a run with one new message made restic calls %v, want %v", calls, want)
	}
}

// The real copy marks why it skipped an archive, and under --due only a
// busy archive (its run.lock held by archive --domain, a clean-up or a
// purge) or an inactive one is no failure (4.3); a copy refused for
// another precondition (a full state file system) fails the unit.
func TestRunDueSkipsOfTheRealCopy(t *testing.T) {
	d := newDueWithCopy(t)
	d.f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	d.f.ok()
	aid := d.f.aid()
	s := &scheduler{env: &d.env, due: true}
	target := target{d: d.f.cd, mode: "copy"}

	l, err := LockRun(d.f.p, aid, 0)
	if err != nil {
		t.Fatal(err)
	}
	res := d.f.copy()
	l.Release()
	if !res.Busy || res.Inactive || res.Skipped == "" {
		t.Errorf("busy archive: %+v", res)
	}
	if r := s.result(res, target, Outcome{}); !r.OK || r.Error != "" || !strings.HasPrefix(r.Note, "busy") {
		t.Errorf("busy archive under --due: %+v", r)
	}

	if err := index.NewWriter(d.f.p.Index(aid)).UpdateMeta(func(m *index.Meta) error { m.State = StateFrozen; return nil }); err != nil {
		t.Fatal(err)
	}
	res = d.f.copy()
	if !res.Inactive || res.Busy || !strings.Contains(res.Skipped, "frozen") {
		t.Errorf("frozen archive: %+v", res)
	}
	if r := s.result(res, target, Outcome{}); !r.OK || r.Error != "" || !strings.Contains(r.Note, "frozen") {
		t.Errorf("frozen archive under --due: %+v", r)
	}

	if err := index.NewWriter(d.f.p.Index(aid)).UpdateMeta(func(m *index.Meta) error { m.State = StateActive; return nil }); err != nil {
		t.Fatal(err)
	}
	d.f.env.FreeSpace = func(string) (uint64, error) { return 1 << 20, nil }
	res = d.f.copy()
	if res.Busy || res.Inactive || !strings.Contains(res.Skipped, "bytes free") {
		t.Errorf("full state file system: %+v", res)
	}
	if r := s.result(res, target, Outcome{}); r.OK || !strings.HasSuffix(r.Error, "; nothing was done") {
		t.Errorf("full state file system under --due: %+v", r)
	}
}
