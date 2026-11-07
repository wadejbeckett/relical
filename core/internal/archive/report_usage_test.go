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
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
)

const (
	contractDir = "../../../panels/plesk/tests/fixtures/contract"
	aidExample  = "a3f9c2e17b4d5a608"
	aidShop     = "a5d07c3e9b1f24861"
	aidTwin1    = "a0c1d2e3f4a5b6c7d"
	aidTwin2    = "a0c2d3e4f5a6b7c8e"
	aidHeld     = "a1b2c3d4e5f607189"
	guidHeld    = "9f0a1b2c-3d4e-4f5a-8b6c-7d8e9f0a1b2c"
)

// sampleNow is the time of the contract's report.
var sampleNow = time.Date(2026, 11, 6, 6, 0, 0, 0, time.UTC)

// sample puts part of the contract's sample server in place: example.test
// (active, with an integrity alarm), shop.example.test (frozen),
// twin.example.test (two archives carry its binding) and the held archive
// of an earlier old.example.test, with the inventory those come from as
// inventory-last.json.
func sample(t *testing.T) (Paths, *config.Config, inventory.Inventory) {
	t.Helper()
	p := testPaths(t)
	cfg := testConfig()
	cfg.ServerID, cfg.StateDir, cfg.KeysDir = "host.example.test", p.State, p.Keys
	cfg.Archive = config.DefaultArchive()
	cfg.Retention = config.Retention{Daily: 14, Weekly: 8, Monthly: 12}
	place(t, p, placed{aid: aidExample, guid: guidA})
	place(t, p, placed{aid: aidShop, guid: guidB, domainID: "23", domain: "shop.example.test", state: StateFrozen})
	place(t, p, placed{aid: aidTwin1, guid: guidD, domainID: "34", domain: "twin.example.test", subID: "34", accountID: "6", login: "cust2"})
	place(t, p, placed{aid: aidTwin2, guid: guidD, domainID: "34", domain: "twin.example.test", subID: "34", accountID: "6", login: "cust2"})
	place(t, p, placed{aid: aidHeld, guid: guidHeld, domainID: "9", domain: "old.example.test", subID: "9", accountID: "3", login: "cust0",
		state: StateHeld, reason: HeldOff})
	for _, aid := range []string{aidExample, aidShop, aidTwin1, aidTwin2} {
		if err := writeSummary(p, aid); err != nil {
			t.Fatal(err)
		}
	}
	w := index.NewWriter(p.Index(aidExample))
	if _, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: time.Date(2026, 11, 6, 4, 0, 0, 0, time.UTC).Unix(),
		Detail: json.RawMessage(`{"detail":"3 contents failed read-back"}`)}); err != nil {
		t.Fatal(err)
	}
	if err := writeSummary(p, aidExample); err != nil {
		t.Fatal(err)
	}
	held := index.Summary{AID: aidHeld, State: StateHeld, ArchivedBytes: 1300000000, StoredBytes: 1073741824,
		LastRun: strp("2025-10-19T02:14:07Z"), LastSuccess: strp("2025-10-19T02:14:07Z"), HeldSince: strp("2025-10-20T02:00:00Z"),
		HeldReason: HeldOff, SubscriptionName: "old.example.test", DestinationOwner: "provider"}
	if err := index.WriteSummary(p.Summary(aidHeld), held); err != nil {
		t.Fatal(err)
	}
	inv, err := loader(t, invJSON([]map[string]any{
		sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"), frozen(dom("23", guidB, "shop.example.test"))),
		sub("34", "twin.example.test", "6", "cust2", dom("34", guidD, "twin.example.test")),
	}))(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if err := writeLast(p, lastOf(inv, sampleNow.Add(-time.Hour))); err != nil {
		t.Fatal(err)
	}
	return p, cfg, inv
}

func strp(s string) *string { return &s }

// contractPart decodes the part of a contract fixture at path (keys
// separated by dots, list items chosen by match).
func contractDoc(t *testing.T, name string) map[string]any {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(contractDir, name))
	if err != nil {
		t.Fatal(err)
	}
	var m map[string]any
	if err := json.Unmarshal(b, &m); err != nil {
		t.Fatal(err)
	}
	return m
}

func asAny(t *testing.T, v any) any {
	t.Helper()
	b, err := json.Marshal(v)
	if err != nil {
		t.Fatal(err)
	}
	var out any
	json.Unmarshal(b, &out)
	return out
}

func findIn(list any, key, value string) map[string]any {
	for _, e := range list.([]any) {
		m := e.(map[string]any)
		switch v := m[key].(type) {
		case string:
			if v == value {
				return m
			}
		case map[string]any:
			if v["name"] == value {
				return m
			}
		}
	}
	return nil
}

// The archive part of the report: an entry per active, frozen and held
// archive and a blocked one per duplicate binding, the critical lines and
// the held archive's warnings, worded as the contract's report.json.
func TestArchiveReportOfTheSampleServer(t *testing.T) {
	p, cfg, inv := sample(t)
	st := job.State{}
	rep := ArchiveReportOf(p, cfg, st, &inv, sampleNow)
	var got []string
	for _, a := range rep.Archives {
		id := "null"
		if a.Archive != nil {
			id = *a.Archive
		}
		got = append(got, a.Domain+" "+id+" "+a.State)
	}
	want := []string{"example.test " + aidExample + " active", "shop.example.test " + aidShop + " frozen",
		"twin.example.test null blocked", "old.example.test " + aidHeld + " held"}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("archives %q, want %q", got, want)
	}
	doc := contractDoc(t, "report.json")
	if g, w := asAny(t, rep.Archives[2]), findIn(doc["archives"], "domain", "twin.example.test"); !reflect.DeepEqual(g, any(w)) {
		t.Errorf("blocked entry\n%v\nthe contract's\n%v", g, w)
	}
	var heldWant map[string]any
	for _, e := range doc["archives"].([]any) {
		if m := e.(map[string]any); m["state"] == "held" {
			heldWant = m
		}
	}
	if rep.Archives[3].Warning != heldWant["warning"] {
		t.Errorf("held warning %q, the contract's %q", rep.Archives[3].Warning, heldWant["warning"])
	}
	var warnings []string
	for _, w := range doc["warnings"].([]any) {
		warnings = append(warnings, w.(string))
	}
	if !reflect.DeepEqual(rep.Warnings, append(warnings, "the archive keys have no verified escrow upload yet")) {
		t.Errorf("warnings %q", rep.Warnings)
	}
	critical := doc["critical"].([]any)
	if len(rep.Critical) != 2 || !strings.HasPrefix(rep.Critical[0], "example.test: integrity alarm al") ||
		!strings.HasSuffix(rep.Critical[0], " raised 2026-11-06T04:00:00Z: 3 contents failed read-back") || rep.Critical[1] != critical[1] {
		t.Errorf("critical %q", rep.Critical)
	}
	for _, a := range rep.Archives {
		if !reflect.DeepEqual(keysOf(asAny(t, a).(map[string]any)), keysOf(doc["archives"].([]any)[0].(map[string]any))) {
			t.Errorf("keys of %+v", a)
		}
	}
}

// An open alarm reaches the critical lines whatever else keeps its
// archive out of the entries: an archive whose binding another archive
// also carries, and one whose summary cannot be read (its index is read
// for the alarms, read-only).
func TestArchiveReportCriticalHasEveryOpenAlarm(t *testing.T) {
	p, cfg, inv := sample(t)
	for _, aid := range []string{aidTwin1, aidShop} {
		if _, err := index.NewWriter(p.Index(aid)).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: time.Date(2026, 11, 6, 4, 0, 0, 0, time.UTC).Unix(),
			Detail: json.RawMessage(`{"detail":"1 content failed read-back"}`)}); err != nil {
			t.Fatal(err)
		}
		if err := writeSummary(p, aid); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(p.Summary(aidShop), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	rep := ArchiveReportOf(p, cfg, job.State{}, &inv, sampleNow)
	joined := strings.Join(rep.Critical, "\n")
	for _, want := range []string{"twin.example.test: integrity alarm al", "shop.example.test: integrity alarm al", "example.test: integrity alarm al",
		"twin.example.test: archives " + aidTwin1 + " and " + aidTwin2 + " carry the same binding"} {
		if !strings.Contains(joined, want) {
			t.Errorf("no critical line %q in\n%s", want, joined)
		}
	}
	if len(rep.Critical) != 4 {
		t.Errorf("critical %q", rep.Critical)
	}
	if !strings.Contains(strings.Join(rep.Warnings, "\n"), "archive "+aidShop+" (shop.example.test): its summary could not be read") {
		t.Errorf("warnings %q", rep.Warnings)
	}
}

func keysOf(m map[string]any) []string {
	var out []string
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// The report takes each archive's ok and error from its own last result,
// and warns about an archive behind for more than three days, a
// copy-and-delete archive whose removal was skipped for three days, a
// mailbox with a problem on three runs in a row and old escrow; it sums
// what removal removed in the last 24 hours.
func TestArchiveReportWarnings(t *testing.T) {
	p, cfg, inv := sample(t)
	if err := index.NewWriter(p.Index(aidExample)).UpdateMeta(func(m *index.Meta) error { m.BehindBytes = 5 << 30; return nil }); err != nil {
		t.Fatal(err)
	}
	if err := writeSummary(p, aidExample); err != nil {
		t.Fatal(err)
	}
	w := newWatch()
	w.BehindSince = stamp(sampleNow.Add(-73 * time.Hour))
	w.RemovalSkippedSince, w.RemovalSkippedReason = stamp(sampleNow.Add(-80*time.Hour)), removalReasonAlarm
	w.MailboxProblems = map[string]int{"alice@example.test": 3, "bob@example.test": 2}
	w.Removals = []watchRemoval{{At: stamp(sampleNow.Add(-25 * time.Hour)), Removed: 7}, {At: stamp(sampleNow.Add(-2 * time.Hour)), Removed: 412}}
	l, err := LockRun(p, aidExample, 0)
	if err != nil {
		t.Fatal(err)
	}
	if err := writeWatch(p, l, w); err != nil {
		t.Fatal(err)
	}
	l.Release()
	if err := os.WriteFile(filepath.Join(p.State, "escrow.json"), []byte(`{"name":"relical-keys-host.example.test-20261103T053012Z.tar.age","time":"2026-11-03T05:30:12Z","recipients":[],"files":{}}`), 0o600); err != nil {
		t.Fatal(err)
	}
	st := job.State{"example.test": {"archive:example.test": {"archive": {Subscription: "example.test", Unit: "archive", Action: "archive", OK: false,
		Error: "destination unreachable", Archive: &job.ArchiveFacts{ID: aidExample, Domain: "example.test"}}}}}
	rep := ArchiveReportOf(p, cfg, st, &inv, sampleNow)
	e := rep.Archives[0]
	if e.OK || e.Error != "destination unreachable" || e.Removed24h != 412 || e.BehindBytes != 5<<30 {
		t.Errorf("%+v", e)
	}
	wantWarning := "behind since 2026-11-03T05:00:00Z (5.0 GiB left); removal skipped since 2026-11-02T22:00:00Z: " + removalReasonAlarm +
		"; mailbox alice@example.test had a problem on 3 runs in a row"
	if e.Warning != wantWarning {
		t.Errorf("warning %q\nwant %q", e.Warning, wantWarning)
	}
	joined := strings.Join(rep.Warnings, "\n")
	for _, s := range []string{"archive " + aidExample + " (example.test): behind since", "archive " + aidExample + " (example.test): mailbox alice@example.test",
		"the archive keys have no verified escrow upload for 48 hours (the last: 2026-11-03T05:30:12Z)"} {
		if !strings.Contains(joined, s) {
			t.Errorf("no warning %q in\n%s", s, joined)
		}
	}
	if strings.Contains(joined, "bob@example.test") {
		t.Errorf("a mailbox with two problem runs was warned about:\n%s", joined)
	}
}

// The usage document from stored facts: the active and frozen domains,
// the blocked binding (exactly the contract's entry), the held archive
// (exactly the contract's), and every subscription of the last
// inventory with its backup.
func TestBuildUsageOfTheSampleServer(t *testing.T) {
	p, cfg, _ := sample(t)
	st := job.State{"twin.example.test": {}}
	u, err := BuildUsage(p, cfg, testDestinations, st, "0.3.0", sampleNow)
	if err != nil {
		t.Fatal(err)
	}
	doc := contractDoc(t, "usage.json")
	var names []string
	for _, d := range u.Domains {
		names = append(names, d.Domain.Name+" "+d.Archive.State)
	}
	if want := []string{"example.test active", "shop.example.test frozen", "twin.example.test blocked"}; !reflect.DeepEqual(names, want) {
		t.Fatalf("domains %q", names)
	}
	if g, w := asAny(t, u.Domains[2]), findIn(doc["domains"], "domain", "twin.example.test"); !reflect.DeepEqual(g, any(w)) {
		t.Errorf("blocked domain\n%v\nthe contract's\n%v", g, w)
	}
	if g, w := asAny(t, u.HeldArchives), doc["held_archives"]; !reflect.DeepEqual(g, w) {
		t.Errorf("held archives\n%v\nthe contract's\n%v", g, w)
	}
	if g, w := asAny(t, u.Subscriptions[1]), findIn(doc["subscriptions"], "name", "twin.example.test"); !reflect.DeepEqual(g, any(w)) {
		t.Errorf("subscription\n%v\nthe contract's\n%v", g, w)
	}
	ex := u.Domains[0].Archive
	if ex.ID == nil || *ex.ID != aidExample || ex.Mode != "copy" || !reflect.DeepEqual(ex.EnabledBy, []string{"plan"}) || ex.ActiveSince == nil ||
		*ex.ActiveSince != stamp(t0.Add(-24*time.Hour)) || ex.FrozenSince != nil {
		t.Errorf("example.test %+v", ex)
	}
	shop := u.Domains[1].Archive
	if shop.FrozenSince == nil || !reflect.DeepEqual(shop.FrozenBy, []string{"admin"}) {
		t.Errorf("shop.example.test %+v", shop)
	}
	if !reflect.DeepEqual(u.Subscriptions[0].ArchivedDomains, []string{"example.test", "shop.example.test"}) {
		t.Errorf("archived domains %q", u.Subscriptions[0].ArchivedDomains)
	}
}

// usage reads summaries, never an index: with every index.db gone it
// still reports every archive, and creates no index.
func TestBuildUsageOpensNoIndex(t *testing.T) {
	p, cfg, _ := sample(t)
	for _, aid := range []string{aidExample, aidShop, aidTwin1, aidTwin2, aidHeld} {
		if err := os.Remove(p.Index(aid)); err != nil {
			t.Fatal(err)
		}
	}
	u, err := BuildUsage(p, cfg, testDestinations, job.State{}, "0.3.0", sampleNow)
	if err != nil || len(u.Domains) != 3 || len(u.HeldArchives) != 1 {
		t.Fatalf("%+v %v", u, err)
	}
	for _, aid := range []string{aidExample, aidShop, aidTwin1, aidTwin2, aidHeld} {
		if _, err := os.Stat(p.Index(aid)); !os.IsNotExist(err) {
			t.Errorf("%s: an index appeared: %v", aid, err)
		}
	}
}

// A run that resumes a held archive moves its active_since.
func TestUsageActiveSinceIsTheLastResume(t *testing.T) {
	p, cfg, _ := sample(t)
	if err := AppendLedger(p, Entry{Event: EventState, AID: aidExample, From: "held:off", To: StateActive, By: "inventory"}, sampleNow.Add(-time.Hour)); err != nil {
		t.Fatal(err)
	}
	if err := AppendLedger(p, Entry{Event: EventState, AID: aidExample, From: StateActive, To: StateFrozen, By: "inventory"}, sampleNow); err != nil {
		t.Fatal(err)
	}
	u, err := BuildUsage(p, cfg, testDestinations, job.State{}, "0.3.0", sampleNow)
	if err != nil {
		t.Fatal(err)
	}
	if a := u.Domains[0].Archive.ActiveSince; a == nil || *a != stamp(sampleNow.Add(-time.Hour)) {
		t.Errorf("active_since %v", a)
	}
}

// An owner file that cannot be read stops every copy on the server
// (Locate refuses while any owner file is unreadable), so the report says
// so as a critical line and keeps the archive's open alarms, read from
// its index read-only; the usage document keeps every listed domain that
// no readable archive carries, blocked, instead of dropping it.
func TestAnUnreadableOwnerFileIsNeverSilent(t *testing.T) {
	p, cfg, inv := sample(t)
	if err := os.WriteFile(filepath.Join(keysArchiveDir(p), aidExample+".owner"), []byte("garbage"), 0o600); err != nil {
		t.Fatal(err)
	}
	rep := ArchiveReportOf(p, cfg, job.State{}, &inv, sampleNow)
	joined := strings.Join(rep.Critical, "\n")
	for _, want := range []string{
		"example.test: the owner file of archive " + aidExample + " cannot be read (",
		"; no archive on this server is copied until it is repaired",
		"example.test: integrity alarm al",
	} {
		if !strings.Contains(joined, want) {
			t.Errorf("no critical line with %q in\n%s", want, joined)
		}
	}

	u, err := BuildUsage(p, cfg, testDestinations, job.State{}, "0.3.0", sampleNow)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, d := range u.Domains {
		names = append(names, d.Domain.Name+" "+d.Archive.State+" "+d.Archive.BlockedReason)
	}
	if want := []string{"example.test blocked owner-file-unreadable", "shop.example.test frozen ", "twin.example.test blocked duplicate-binding"}; !reflect.DeepEqual(names, want) {
		t.Fatalf("domains %q, want %q", names, want)
	}
	ex := u.Domains[0]
	if ex.Domain.GUID != guidA || ex.Subscription.Name != "example.test" || ex.Account.Login != "cust1" || ex.Archive.ID != nil ||
		!reflect.DeepEqual(ex.Archive.EnabledBy, []string{"plan"}) || ex.Archive.DestinationOwner != "provider" {
		t.Errorf("blocked example.test %+v", ex)
	}
}

func keysArchiveDir(p Paths) string { return filepath.Join(p.Keys, "archive") }
