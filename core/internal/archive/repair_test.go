package archive

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

func (f *copyFix) repairEnv() RepairEnv {
	return RepairEnv{Paths: f.p, Now: func() time.Time { return f.clock },
		Repo: func(o keys.Owner) (RepairRepo, error) { return f.env.RepoFor(o.AID, mustKey(f.t, f.p, o.AID)) }}
}

// damaged archives three messages in one run (one pack in the fake
// restic): alice's "one" and "three" stay in her mailbox, "two" is then
// deleted by her. The blobs of "one" and "two" are damaged in the pack,
// and a failed check's integrity alarm names the pack. It returns the
// pack and the alarm.
func (f *copyFix) damaged() (string, string) {
	f.t.Helper()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	two := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.dc.Deliver(alice, "INBOX.Work", testutil.Mail{Body: "three\n"})
	f.tick()
	f.dc.Delete(alice, "INBOX", two)
	f.tick()
	snap := f.snapshots()[0]
	var pack string
	for _, body := range []string{"one\n", "two\n"} {
		sha := shaOf(body)
		path := snap.Paths[0] + "/c/" + sha[:2] + "/" + sha
		pack = f.rs.PackOf(f.repo(), snap.ID, path)
		f.rs.CorruptBlob(f.repo(), f.rs.BlobOf(f.repo(), snap.ID, path))
	}
	sha3 := shaOf("three\n")
	if p := f.rs.PackOf(f.repo(), snap.ID, snap.Paths[0]+"/c/"+sha3[:2]+"/"+sha3); p != pack {
		f.t.Fatalf("the three contents are in packs %s and %s; the test needs one", pack, p)
	}
	id, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)})
	if err != nil {
		f.t.Fatal(err)
	}
	return pack, id
}

func (f *copyFix) ledgerEvents() []string {
	f.t.Helper()
	l, err := ReadLedger(f.p)
	if err != nil {
		f.t.Fatal(err)
	}
	var out []string
	for _, e := range l {
		if e.Event != EventCreate {
			out = append(out, e.Event)
		}
	}
	return out
}

// The dry run names the damaged pack's contents: two still in alice's
// mailbox, one she deleted, whose archived copy is the only one. It
// changes nothing and runs no repair.
func TestRepairDryRunNamesLiveAndLostContents(t *testing.T) {
	f := newCheckedFix(t)
	pack, alarm := f.damaged()
	want := indexDump(t, f.p.Index(f.aid()))
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), true, "")
	if err != nil {
		t.Fatal(err)
	}
	if !res.DryRun || res.Alarm != alarm || !reflect.DeepEqual(res.Packs, []string{pack}) || res.Contents != 3 || res.Repaired != nil {
		t.Fatalf("result %+v", res)
	}
	if len(res.Mailboxes) != 1 || res.Mailboxes[0].Login != alice || res.Mailboxes[0].Live != 2 || len(res.Mailboxes[0].Lost) != 1 {
		t.Fatalf("mailboxes %+v", res.Mailboxes)
	}
	lost := res.Mailboxes[0].Lost[0]
	if lost.SHA != shaOf("two\n") || lost.Folder != "INBOX" || lost.Cause != "deleted" || lost.Received == nil {
		t.Errorf("lost %+v", lost)
	}
	if res.Total != (RepairTotal{Live: 2, Lost: 1}) {
		t.Errorf("total %+v", res.Total)
	}
	// The manifest is in the pack too: named, not counted.
	if len(res.Warnings) != 1 || !strings.Contains(res.Warnings[0], "manifest.jsonl") {
		t.Errorf("warnings %q", res.Warnings)
	}
	if got := indexDump(t, f.p.Index(f.aid())); got != want {
		t.Errorf("the dry run changed the index")
	}
	if n := f.rs.CallsTo(f.repo(), "repair index") + f.rs.CallsTo(f.repo(), "repair packs"); n != 0 {
		t.Errorf("the dry run ran restic repair %d times", n)
	}
	if ev := f.ledgerEvents(); len(ev) != 0 {
		t.Errorf("ledger %v", ev)
	}
	b, err := json.Marshal(res)
	if err != nil || !strings.Contains(string(b), `"repaired":null`) || !strings.Contains(string(b), `"warnings":[`) {
		t.Errorf("json %s %v", b, err)
	}
}

// The real run repairs the repository, restores and hashes each affected
// content: those whose blobs were damaged become lost (and the live one's
// folder dirty), the one restic salvaged stays confirmed. The next run
// archives the live message again, and the repository then checks clean.
func TestRepairLosesOnlyWhatFailsTheRestoreAndHash(t *testing.T) {
	f := newCheckedFix(t)
	_, alarm := f.damaged()
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil {
		t.Fatal(err)
	}
	if res.DryRun || res.Repaired == nil || res.Repaired.Salvaged != 1 || res.Repaired.Lost != 2 || !strings.HasPrefix(res.Repaired.PackCopies, f.p.Dir(f.aid())) {
		t.Fatalf("result %+v %+v", res, res.Repaired)
	}
	if len(res.Mailboxes) != 1 || res.Mailboxes[0].Live != 2 || len(res.Mailboxes[0].Lost) != 1 || res.Mailboxes[0].Lost[0].SHA != shaOf("two\n") {
		t.Errorf("mailboxes %+v", res.Mailboxes)
	}
	if i, p := f.rs.CallsTo(f.repo(), "repair index"), f.rs.CallsTo(f.repo(), "repair packs"); i != 1 || p != 1 {
		t.Errorf("restic repair index ran %d times and repair packs %d, want once each", i, p)
	}
	for body, want := range map[string]index.ContentState{"one\n": index.ContentLost, "two\n": index.ContentLost, "three\n": index.ContentConfirmed} {
		if c := f.content(body); c.State != want {
			t.Errorf("%q is %v, want %v", body, c.State, want)
		}
	}
	if !f.folder(alice, "INBOX").Dirty || f.folder(alice, "INBOX.Work").Dirty {
		t.Errorf("dirty: INBOX %v, Work %v", f.folder(alice, "INBOX").Dirty, f.folder(alice, "INBOX.Work").Dirty)
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart, EventRepair}) {
		t.Errorf("ledger %v", ev)
	}
	l, _ := ReadLedger(f.p)
	l = l[len(l)-2:]
	if d := l[1].Detail; d["salvaged"] != "1" || d["lost"] != "2" || d["alarm"] != alarm || l[1].By != "admin" {
		t.Errorf("ledger line %+v", l[1])
	}
	if _, err := os.Stat(pendingPath(f.p, f.aid())); !os.IsNotExist(err) {
		t.Errorf("repair-pending.json is left: %v", err)
	}
	if !f.unacknowledged() {
		t.Errorf("the repair acknowledged the alarm; the administrator does")
	}

	r := f.tick()
	if r.NewContents != 1 || len(r.Alarms) != 0 {
		t.Fatalf("the run after the repair %+v", r)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one was not archived again: %+v", c)
	}
	repo, err := f.env.RepoFor(f.aid(), mustKey(t, f.p, f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	// "two" is gone from the mailbox: its blob stays missing, which the
	// check reports; everything else reads back.
	if err := repo.CheckSubset(context.Background(), 1, 1); err == nil || !strings.Contains(err.Error(), "not found") {
		t.Errorf("check: %v", err)
	}
}

// Once the live messages are all there is, the repaired repository checks
// clean after the next run archives them again.
func TestRepairAndRestageLeaveACleanCheck(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	snap := f.snapshots()[0]
	sha := shaOf("one\n")
	path := snap.Paths[0] + "/c/" + sha[:2] + "/" + sha
	pack := f.rs.PackOf(f.repo(), snap.ID, path)
	f.rs.CorruptBlob(f.repo(), f.rs.BlobOf(f.repo(), snap.ID, path))
	if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired.Lost != 1 || res.Repaired.Salvaged != 1 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if r := f.tick(); r.NewContents != 1 || len(r.Alarms) != 0 {
		t.Fatalf("the run after the repair %+v", r)
	}
	repo, err := f.env.RepoFor(f.aid(), mustKey(t, f.p, f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	if err := repo.CheckSubset(context.Background(), 1, 1); err != nil {
		t.Errorf("check after repair and re-stage: %v", err)
	}
}

// A repair killed after restic repaired the packs is finished from
// repair-pending.json: restic can no longer say what the removed packs
// held, the record can.
func TestAnInterruptedRepairIsFinishedFromItsRecord(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	f.rs.Fault(resticmodel.Fault{Command: "snapshots", Times: 1, Exit: 1, Stderr: "Fatal: unable to open repository: connection lost"})
	if _, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin"); err == nil || !strings.Contains(err.Error(), "run archive-repair again") {
		t.Fatalf("the interrupted repair: %v", err)
	}
	pr, err := readPending(f.p, f.aid())
	if err != nil || pr == nil || !pr.PacksRepaired || len(pr.Contents) != 3 {
		t.Fatalf("record %+v: %v", pr, err)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one is %v before the repair finished", c.State)
	}
	dry, err := Repair(context.Background(), f.repairEnv(), f.aid(), true, "")
	if err != nil || dry.Contents != 3 || !strings.Contains(strings.Join(dry.Warnings, "\n"), "was interrupted") {
		t.Fatalf("dry run %+v: %v", dry, err)
	}
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 2 || res.Repaired.Salvaged != 1 {
		t.Fatalf("finished repair %+v: %v", res, err)
	}
	if i, p := f.rs.CallsTo(f.repo(), "repair index"), f.rs.CallsTo(f.repo(), "repair packs"); i != 2 || p != 1 {
		t.Errorf("restic repair index ran %d times and repair packs %d: want index, packs, then index again", i, p)
	}
	if c := f.content("one\n"); c.State != index.ContentLost {
		t.Errorf("one is %v", c.State)
	}
	if _, err := os.Stat(pendingPath(f.p, f.aid())); !os.IsNotExist(err) {
		t.Errorf("repair-pending.json is left: %v", err)
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart, EventRepair}) {
		t.Errorf("ledger %v", ev)
	}
}

// Refusals: no alarm naming packs, an acknowledged one, a real run with
// no actor, a missing index, a repository that is not the archive's.
func TestRepairRefusals(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	ctx := context.Background()
	w := index.NewWriter(f.p.Index(f.aid()))
	if _, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(), Detail: []byte(`{"detail":"1 content failed read-back"}`)}); err != nil {
		t.Fatal(err)
	}
	if _, err := Repair(ctx, f.repairEnv(), f.aid(), true, ""); err == nil || !strings.Contains(err.Error(), "no unacknowledged integrity alarm that names damaged packs") {
		t.Errorf("an alarm without packs: %v", err)
	}
	id, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(), Detail: []byte(`{"detail":"x","packs":["` + strings.Repeat("ab", 32) + `"]}`)})
	if err != nil {
		t.Fatal(err)
	}
	if err := w.Ack(id, "admin", f.clock.Unix()); err != nil {
		t.Fatal(err)
	}
	if _, err := Repair(ctx, f.repairEnv(), f.aid(), true, ""); err == nil || !strings.Contains(err.Error(), "no unacknowledged") {
		t.Errorf("an acknowledged alarm: %v", err)
	}
	if _, err := Repair(ctx, f.repairEnv(), f.aid(), false, ""); err == nil || !strings.Contains(err.Error(), "is not an actor") {
		t.Errorf("no actor: %v", err)
	}
	if _, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(), Detail: []byte(`{"detail":"x","packs":["` + strings.Repeat("cd", 32) + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	if err := w.UpdateMeta(func(m *index.Meta) error { m.RepoID = strings.Repeat("e", 64); return nil }); err != nil {
		t.Fatal(err)
	}
	if _, err := Repair(ctx, f.repairEnv(), f.aid(), true, ""); err == nil || !strings.Contains(err.Error(), "is not the one its index records") {
		t.Errorf("another repository: %v", err)
	}
	if err := os.Rename(f.p.Index(f.aid()), filepath.Join(f.p.Dir(f.aid()), "moved")); err != nil {
		t.Fatal(err)
	}
	if _, err := Repair(ctx, f.repairEnv(), f.aid(), true, ""); err == nil || !strings.Contains(err.Error(), "archive-rebuild rebuilds it first") {
		t.Errorf("no index: %v", err)
	}
}

// A content restic restores without an error but whose bytes are not its
// own fails the hash: it is lost, never taken as salvaged.
func TestRepairHashesWhatRestores(t *testing.T) {
	f := newCheckedFix(t)
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	f.tick()
	snap := f.snapshots()[0]
	sha := shaOf("one\n")
	path := snap.Paths[0] + "/c/" + sha[:2] + "/" + sha
	f.rs.ReplaceFile(f.repo(), snap.ID, path, []byte("not one\n"))
	pack := f.rs.PackOf(f.repo(), snap.ID, path)
	if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Contents != 1 || res.Repaired.Lost != 1 || res.Repaired.Salvaged != 0 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if c := f.content("one\n"); c.State != index.ContentLost {
		t.Errorf("one is %v", c.State)
	}
}

// jsonKeyPaths lists the keys of a JSON object and of the objects below it,
// with their paths (list items under "[]").
func jsonKeyPaths(t *testing.T, b []byte) []string {
	t.Helper()
	var v any
	if err := json.Unmarshal(b, &v); err != nil {
		t.Fatal(err)
	}
	seen := map[string]bool{}
	var walk func(prefix string, v any)
	walk = func(prefix string, v any) {
		switch x := v.(type) {
		case map[string]any:
			for k, c := range x {
				seen[prefix+k] = true
				walk(prefix+k+".", c)
			}
		case []any:
			for _, c := range x {
				walk(prefix+"[].", c)
			}
		}
	}
	walk("", v)
	var out []string
	for k := range seen {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// What archive-rebuild and archive-repair print has the keys of the
// contract's fixtures, no more and no fewer.
func TestRebuildAndRepairPrintTheContractsKeys(t *testing.T) {
	fixture := func(name string) []byte {
		b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "contract", "cli", name))
		if err != nil {
			t.Fatal(err)
		}
		return b
	}
	f := newCheckedFix(t)
	f.damaged()
	dry, err := Repair(context.Background(), f.repairEnv(), f.aid(), true, "")
	if err != nil {
		t.Fatal(err)
	}
	real, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil {
		t.Fatal(err)
	}
	reb := f.rebuild(true)
	for name, v := range map[string]any{"archive-repair-dry-run.json": dry, "archive-repair.json": real, "archive-rebuild-dry-run.json": reb} {
		b, err := json.Marshal(v)
		if err != nil {
			t.Fatal(err)
		}
		if got, want := jsonKeyPaths(t, b), jsonKeyPaths(t, fixture(name)); !reflect.DeepEqual(got, want) {
			t.Errorf("%s: keys\n%v\nwant\n%v", name, got, want)
		}
	}
}

// restic 0.19 stops a whole restore at a blob that repair packs removed
// (the integration test sees it): a group restore that fails outright is
// repeated one content at a time, so only the damaged contents are lost.
func TestRepairRestoresOneByOneWhenTheGroupRestoreFails(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	// What restic 0.19.1 prints there (its stack trace left out).
	f.rs.Fault(resticmodel.Fault{Command: "restore", Times: 1, Exit: 1, Stderr: "Unknown blob " + shaOf("one\n")})
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired.Lost != 2 || res.Repaired.Salvaged != 1 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if n := f.rs.CallsTo(f.repo(), "restore"); n != 4 {
		t.Errorf("restic restore ran %d times: the group, then each of three", n)
	}
	if c := f.content("three\n"); c.State != index.ContentConfirmed {
		t.Errorf("the salvaged content is %v", c.State)
	}
}

// finishes checks a repair finished by a later archive-repair: the two
// damaged contents lost, the salvaged one confirmed, the record gone, and
// one repair-start and one repair ledger line.
func (f *copyFix) finishes() RepairResult {
	f.t.Helper()
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 2 || res.Repaired.Salvaged != 1 || res.Contents != 3 {
		f.t.Fatalf("the repair that finishes %+v: %v", res, err)
	}
	for body, want := range map[string]index.ContentState{"one\n": index.ContentLost, "two\n": index.ContentLost, "three\n": index.ContentConfirmed} {
		if c := f.content(body); c.State != want {
			f.t.Errorf("%q is %v, want %v", body, c.State, want)
		}
	}
	if !f.folder(alice, "INBOX").Dirty {
		f.t.Error("the folder of the lost live message is not dirty")
	}
	if _, err := os.Stat(pendingPath(f.p, f.aid())); !os.IsNotExist(err) {
		f.t.Errorf("repair-pending.json is left: %v", err)
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart, EventRepair}) {
		f.t.Errorf("ledger %v", ev)
	}
	return res
}

// pending reads repair-pending.json, which must be there.
func (f *copyFix) pending() *pendingRepair {
	f.t.Helper()
	pr, err := readPending(f.p, f.aid())
	if err != nil || pr == nil {
		f.t.Fatalf("repair-pending.json: %+v %v", pr, err)
	}
	return pr
}

// restic repair packs killed after it saved its copy of the damaged pack
// (the first thing it does, before the long salvage) leaves that copy;
// restic never overwrites one, so the next archive-repair removes it (the
// pack is still at the destination, and restic copies it again) and
// finishes the repair.
func TestARepairKilledAfterResticSavedItsCopyIsFinished(t *testing.T) {
	f := newCheckedFix(t)
	pack, _ := f.damaged()
	f.rs.Fault(resticmodel.Fault{Command: "repair", Sub: "packs", Times: 1, Exit: 130, Stderr: "signal terminated"})
	if _, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin"); err == nil || !strings.Contains(err.Error(), "run archive-repair again") {
		t.Fatalf("the killed repair: %v", err)
	}
	pr := f.pending()
	if pr.PacksRepaired || len(pr.Contents) != 3 {
		t.Fatalf("record %+v", pr)
	}
	copyPath := filepath.Join(pr.Work, "packs", "pack-"+pack)
	if err := os.WriteFile(copyPath, []byte("the start of a copy"), 0o600); err != nil {
		t.Fatal(err)
	}
	res := f.finishes()
	if res.Repaired.PackCopies != filepath.Join(pr.Work, "packs") {
		t.Errorf("pack copies in %s, want %s", res.Repaired.PackCopies, filepath.Join(pr.Work, "packs"))
	}
	if b, err := os.ReadFile(copyPath); err != nil || string(b) == "the start of a copy" {
		t.Errorf("the copy of the pack is not restic's new one: %q %v", b, err)
	}
	if n := f.rs.CallsTo(f.repo(), "repair packs"); n != 2 {
		t.Errorf("restic repair packs ran %d times, want the killed run and the one that finished", n)
	}
}

// restic repair packs killed after it removed the damaged pack, before
// the record says so (or the record could not be written): the next
// archive-repair finds the pack gone, so restic is not run on it again,
// and the read-back decides what it held.
func TestARepairKilledAfterResticRemovedThePackIsFinished(t *testing.T) {
	f := newCheckedFix(t)
	pack, _ := f.damaged()
	f.rs.Fault(resticmodel.Fault{Command: "repair", Sub: "packs", Times: 1, Run: true, Exit: 130, Stderr: "signal terminated"})
	if _, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin"); err == nil || !strings.Contains(err.Error(), "run archive-repair again") {
		t.Fatalf("the killed repair: %v", err)
	}
	if pr := f.pending(); pr.PacksRepaired {
		t.Fatalf("record %+v", pr)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one is %v before the repair finished", c.State)
	}
	repo, err := f.env.RepoFor(f.aid(), mustKey(t, f.p, f.aid()))
	if err != nil {
		t.Fatal(err)
	}
	packs, err := repo.ListPacks(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	for _, p := range packs {
		if p == pack {
			t.Fatal("the killed restic did not remove the damaged pack; the test needs it removed")
		}
	}
	f.finishes()
	if n := f.rs.CallsTo(f.repo(), "repair packs"); n != 1 {
		t.Errorf("restic repair packs ran %d times; the pack was gone, so only the killed run", n)
	}
}

// A restore that fails for a reason other than missing or damaged data (a
// lost connection) proves nothing: the read-back stops, nothing is marked
// lost, the record stays, and the next archive-repair reads back again.
func TestARepairReadBackStoppedByAConnectionLossLosesNothing(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	f.rs.Fault(resticmodel.Fault{Command: "restore", Exit: 1, Stderr: "Fatal: unable to open repository at sftp:box:archive: unable to start the sftp session, error: unexpected EOF"})
	_, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err == nil || !strings.Contains(err.Error(), "run archive-repair again") || !strings.Contains(err.Error(), "nothing was marked lost") {
		t.Fatalf("the repair: %v", err)
	}
	if pr := f.pending(); !pr.PacksRepaired {
		t.Errorf("record %+v", pr)
	}
	for _, body := range []string{"one\n", "two\n", "three\n"} {
		if c := f.content(body); c.State != index.ContentConfirmed {
			t.Errorf("%q is %v", body, c.State)
		}
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart}) {
		t.Errorf("ledger %v", ev)
	}
	f.rs.ClearFaults()
	f.finishes()
}

// The read-back needs a clean listing too: one that is not clean stops it
// with nothing marked lost, and the next archive-repair finishes.
func TestARepairReadBackNeedsACleanListing(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	id := f.snapshots()[0].ID
	f.rs.Fault(resticmodel.Fault{Command: "snapshots", Times: 1, Run: true, Stderr: "Ignoring \"" + id + "\": failed to load snapshot " + id[:8] + ": unexpected EOF"})
	if _, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin"); err == nil || !strings.Contains(err.Error(), "could not be read completely") {
		t.Fatalf("the repair: %v", err)
	}
	if pr := f.pending(); !pr.PacksRepaired {
		t.Errorf("record %+v", pr)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one is %v", c.State)
	}
	f.finishes()
}

// A repair whose contents are recorded lost is reported as done even when
// summary.json cannot be written after that: a warning says what failed.
func TestARepairDoneBeforeAFailureAfterItIsReportedDone(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	// summary.json cannot be replaced by a file while a directory with a
	// file in it holds its name.
	if err := os.Remove(f.p.Summary(f.aid())); err != nil && !os.IsNotExist(err) {
		t.Fatal(err)
	}
	if err := os.MkdirAll(filepath.Join(f.p.Summary(f.aid()), "x"), 0o700); err != nil {
		t.Fatal(err)
	}
	res := f.finishes()
	if !strings.Contains(strings.Join(res.Warnings, "\n"), "summary.json could not be written") {
		t.Errorf("warnings %q", res.Warnings)
	}
}

// treeGone archives "one" and "two" in one run (one snapshot, one pack in
// the fake restic), then alice deletes "two", so its archived copy is the
// only one. The tree of directory dir of the snapshot (given its stage) is
// then gone from the repository, as after a restic repair packs that
// could not salvage it, and a failed check's integrity alarm names the
// pack of the contents. It returns the snapshot.
func (f *copyFix) treeGone(dir func(stage string) string) *resticmodel.Snapshot {
	f.t.Helper()
	f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
	two := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
	f.tick()
	f.dc.Delete(alice, "INBOX", two)
	f.tick()
	snap := f.snapshots()[0]
	stage := snap.Paths[0]
	pack := f.rs.PackOf(f.repo(), snap.ID, stage+"/c/"+shaOf("one\n")[:2]+"/"+shaOf("one\n"))
	if shaOf("one\n")[:2] == shaOf("two\n")[:2] {
		f.t.Fatal("the test needs the two contents in different c/<h2> directories")
	}
	f.rs.DropTree(f.repo(), snap.ID, dir(stage))
	if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		f.t.Fatal(err)
	}
	return snap
}

// A snapshot whose root tree is gone: restic find can search none of it
// ("Unable to load tree", exit 0) and no restore reads from it. Every
// content the index holds in that snapshot is affected: the dry run names
// the deleted message, whose archived copy was the only one; the real run
// loses both, names the deleted one, and the next run archives the live
// one again.
func TestRepairOfASnapshotWithoutItsRootTree(t *testing.T) {
	f := newCheckedFix(t)
	f.treeGone(func(string) string { return "/" })
	dry, err := Repair(context.Background(), f.repairEnv(), f.aid(), true, "")
	if err != nil || dry.Contents != 2 || dry.Total != (RepairTotal{Live: 1, Lost: 1}) {
		t.Fatalf("dry run %+v: %v", dry, err)
	}
	if l := dry.Mailboxes[0].Lost; len(l) != 1 || l[0].SHA != shaOf("two\n") || l[0].Cause != "deleted" {
		t.Errorf("dry run lost %+v", l)
	}
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 2 || res.Repaired.Salvaged != 0 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if l := res.Mailboxes[0].Lost; len(l) != 1 || l[0].SHA != shaOf("two\n") {
		t.Errorf("lost %+v", l)
	}
	for _, body := range []string{"one\n", "two\n"} {
		if c := f.content(body); c.State != index.ContentLost {
			t.Errorf("%q is %v", body, c.State)
		}
	}
	if !f.folder(alice, "INBOX").Dirty {
		t.Error("the folder of the lost live message is not dirty")
	}
	if _, err := os.Stat(pendingPath(f.p, f.aid())); !os.IsNotExist(err) {
		t.Errorf("repair-pending.json is left: %v", err)
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart, EventRepair}) {
		t.Errorf("ledger %v", ev)
	}
	if r := f.tick(); r.NewContents != 1 {
		t.Fatalf("the run after the repair %+v", r)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one was not archived again: %+v", c)
	}
}

// A snapshot without the tree of the c/<h2> directory of the deleted
// message: find cannot search below it, so the whole snapshot is read
// back; the live message restores and hashes and stays, the deleted one
// is lost and named.
func TestRepairOfASnapshotWithoutTheTreeOfOneDirectory(t *testing.T) {
	f := newCheckedFix(t)
	f.treeGone(func(stage string) string { return stage + "/c/" + shaOf("two\n")[:2] })
	dry, err := Repair(context.Background(), f.repairEnv(), f.aid(), true, "")
	if err != nil || dry.Contents != 2 || dry.Total != (RepairTotal{Live: 1, Lost: 1}) {
		t.Fatalf("dry run %+v: %v", dry, err)
	}
	res, err := Repair(context.Background(), f.repairEnv(), f.aid(), false, "admin")
	if err != nil || res.Repaired == nil || res.Repaired.Lost != 1 || res.Repaired.Salvaged != 1 {
		t.Fatalf("repair %+v: %v", res, err)
	}
	if l := res.Mailboxes[0].Lost; len(l) != 1 || l[0].SHA != shaOf("two\n") {
		t.Errorf("lost %+v", l)
	}
	if c := f.content("one\n"); c.State != index.ContentConfirmed {
		t.Errorf("one is %v", c.State)
	}
	if c := f.content("two\n"); c.State != index.ContentLost {
		t.Errorf("two is %v", c.State)
	}
}

// treeFind is the archive's repository whose restic find --pack names
// the given trees of the snapshot as in the damaged packs.
type treeFind struct {
	RepairRepo
	trees func() []restic.PackBlob
}

func (r treeFind) FindPacks(ctx context.Context, packs []string) (restic.PackFind, error) {
	found, err := r.RepairRepo.FindPacks(ctx, packs)
	found.Blobs = append(found.Blobs, r.trees()...)
	return found, err
}

// A directory in a damaged pack holds every content below it: the stage,
// a directory above it and c hold the whole snapshot, c/<h2> the contents
// whose names start with h2. Any other directory holds none.
func TestRepairCountsTheContentsBelowADamagedTree(t *testing.T) {
	two := shaOf("two\n")
	for name, c := range map[string]struct {
		dir      func(stage string) string
		contents int
		live     int
		other    bool
	}{
		"root":       {func(string) string { return "/" }, 2, 1, false},
		"above":      {func(stage string) string { return filepath.Dir(stage) }, 2, 1, false},
		"stage":      {func(stage string) string { return stage }, 2, 1, false},
		"c":          {func(stage string) string { return stage + "/c" }, 2, 1, false},
		"c/h2":       {func(stage string) string { return stage + "/c/" + two[:2] }, 1, 0, false},
		"elsewhere":  {func(stage string) string { return stage + "/x" }, 0, 0, true},
		"other root": {func(stage string) string { return "/srv" }, 0, 0, true},
	} {
		t.Run(name, func(t *testing.T) {
			f := newCheckedFix(t)
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "one\n"})
			id := f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "two\n"})
			f.tick()
			f.dc.Delete(alice, "INBOX", id)
			f.tick()
			snap := f.snapshots()[0]
			// A pack of another snapshot: its blobs are none of these contents.
			f.dc.Deliver(alice, "INBOX", testutil.Mail{Body: "three\n"})
			f.tick()
			var later *resticmodel.Snapshot
			for _, s := range f.snapshots() {
				for _, n := range s.Nodes {
					if strings.HasSuffix(n.Path, "/"+shaOf("three\n")) {
						later = s
					}
				}
			}
			pack := f.rs.PackOf(f.repo(), later.ID, later.Paths[0]+"/c/"+shaOf("three\n")[:2]+"/"+shaOf("three\n"))
			if _, err := index.NewWriter(f.p.Index(f.aid())).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: f.clock.Unix(),
				Detail: []byte(`{"packs":["` + pack + `"]}`)}); err != nil {
				t.Fatal(err)
			}
			env := f.repairEnv()
			env.Repo = func(o keys.Owner) (RepairRepo, error) {
				repo, err := f.env.RepoFor(o.AID, mustKey(t, f.p, o.AID))
				return treeFind{RepairRepo: repo, trees: func() []restic.PackBlob {
					return []restic.PackBlob{{Type: "tree", BlobID: strings.Repeat("7", 64), Path: c.dir(snap.Paths[0]), Snapshot: snap.ID}}
				}}, err
			}
			res, err := Repair(context.Background(), env, f.aid(), true, "")
			// "three" is in the pack itself, and live.
			if err != nil || res.Contents != c.contents+1 || res.Total.Live != c.live+1 || res.Total.Lost != c.contents-c.live {
				t.Fatalf("dry run %+v: %v", res, err)
			}
			// Only a directory that holds no content is named as data that
			// is not an archived message.
			w, d := strings.Join(res.Warnings, "\n"), c.dir(snap.Paths[0])
			if named := strings.Contains(w, d+",") || strings.Contains(w, d+")"); named != c.other {
				t.Errorf("warnings %q", res.Warnings)
			}
		})
	}
}

// indexReadOnly is the archive's repository that makes the index file
// read-only when the read-back starts: the read-back still reads the
// index, and recording the losses then fails.
type indexReadOnly struct {
	RepairRepo
	path string
}

func (r indexReadOnly) ReadBack() (*restic.ReadBack, error) {
	if err := os.Chmod(r.path, 0o400); err != nil {
		return nil, err
	}
	return r.RepairRepo.ReadBack()
}

// The repair ledger line is written only once the losses are in the
// index: a repair that cannot record them fails with its record kept and
// no repair line, and the next archive-repair writes the one line.
func TestARepairThatCannotRecordItsLossesWritesNoRepairLine(t *testing.T) {
	f := newCheckedFix(t)
	f.damaged()
	env := f.repairEnv()
	env.Repo = func(o keys.Owner) (RepairRepo, error) {
		repo, err := f.env.RepoFor(o.AID, mustKey(t, f.p, o.AID))
		return indexReadOnly{RepairRepo: repo, path: f.p.Index(o.AID)}, err
	}
	if _, err := Repair(context.Background(), env, f.aid(), false, "admin"); err == nil {
		t.Fatal("a repair whose losses could not be recorded succeeded")
	}
	if ev := f.ledgerEvents(); !reflect.DeepEqual(ev, []string{EventRepairStart}) {
		t.Errorf("ledger %v", ev)
	}
	f.pending()
	if err := os.Chmod(f.p.Index(f.aid()), 0o600); err != nil {
		t.Fatal(err)
	}
	f.finishes()
}
