package archive

import (
	"context"
	"errors"
	"os"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// listedA is an inventory listing example.test (guidA) in subscription 17
// of account 5, in the given state.
func listedA(state string) string {
	d := dom("17", guidA, "example.test")
	if state == StateFrozen {
		d = frozen(d)
	}
	return invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", d)})
}

// withoutA lists another domain only: example.test is absent.
func withoutA() string {
	return invJSON([]map[string]any{sub("17", "example.test", "5", "cust1"), sub("23", "shop.example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))})
}

func TestTransitionsTable(t *testing.T) {
	for _, c := range []struct {
		name                  string
		state, reason         string
		inv                   string
		wantState, wantReason string
		transition, modeReset bool
		note                  string
	}{
		{name: "active stays active", state: StateActive, inv: listedA(StateActive), wantState: StateActive},
		{name: "active to frozen", state: StateActive, inv: listedA(StateFrozen), wantState: StateFrozen, transition: true},
		{name: "frozen to active", state: StateFrozen, inv: listedA(StateActive), wantState: StateActive, transition: true},
		{name: "frozen stays frozen", state: StateFrozen, inv: listedA(StateFrozen), wantState: StateFrozen},
		{name: "held off resumes", state: StateHeld, reason: HeldOff, inv: listedA(StateActive), wantState: StateActive, transition: true, modeReset: true},
		{name: "held off resumes frozen", state: StateHeld, reason: HeldOff, inv: listedA(StateFrozen), wantState: StateFrozen, transition: true, modeReset: true},
		{name: "owner-changed is not resumed by a listing", state: StateHeld, reason: HeldOwnerChanged, inv: listedA(StateActive),
			wantState: StateHeld, wantReason: HeldOwnerChanged, note: NoteOwnerChanged},
		{name: "retired is not resumed", state: StateHeld, reason: HeldRetired, inv: listedA(StateActive), wantState: StateHeld, wantReason: HeldRetired},
		{name: "another account holds", state: StateActive,
			inv:       invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "example.test"))}),
			wantState: StateHeld, wantReason: HeldOwnerChanged, transition: true, note: NoteOwnerChanged},
		{name: "another account holds a frozen archive", state: StateFrozen,
			inv:       invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "example.test"))}),
			wantState: StateHeld, wantReason: HeldOwnerChanged, transition: true},
		{name: "held off under another account becomes owner-changed", state: StateHeld, reason: HeldOff,
			inv:       invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "example.test"))}),
			wantState: StateHeld, wantReason: HeldOwnerChanged, transition: true},
		{name: "retired is not changed by another account", state: StateHeld, reason: HeldRetired,
			inv:       invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "example.test"))}),
			wantState: StateHeld, wantReason: HeldRetired, note: "held: " + HeldRetired},
		{name: "purged stays purged", state: StatePurged, inv: listedA(StateActive), wantState: StatePurged},
	} {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			place(t, p, placed{aid: aid1, guid: guidA, state: c.state, reason: c.reason})
			before := meta(t, p, aid1)
			o := outcome(t, evaluate(t, p, c.inv, t0), aid1)
			m := meta(t, p, aid1)
			if m.State != c.wantState || m.HeldReason != c.wantReason || o.Transition != c.transition || o.To != c.wantState {
				t.Fatalf("state %s:%s transition %v, want %s:%s %v (%+v)", m.State, m.HeldReason, o.Transition, c.wantState, c.wantReason, c.transition, o)
			}
			if o.Err != nil {
				t.Errorf("error %v", o.Err)
			}
			if c.note != "" && !strings.Contains(o.Note, c.note) {
				t.Errorf("note %q", o.Note)
			}
			states := events(t, p, EventState)
			if c.transition != (len(states) == 1) {
				t.Errorf("ledger state lines %+v", states)
			}
			if c.transition {
				if states[0].AID != aid1 || states[0].Binding != guidA || states[0].To != stateName(m) || states[0].From != stateName(before) {
					t.Errorf("ledger %+v", states[0])
				}
				if m.StateSince != t0.Unix() {
					t.Errorf("state_since %d", m.StateSince)
				}
				s, err := index.ReadSummary(p.Summary(aid1))
				if err != nil || s.State != m.State {
					t.Errorf("summary.json not rewritten: %+v %v", s, err)
				}
			}
			if c.modeReset != (m.ModeSeen == "" && m.AgeSeen == 0) {
				t.Errorf("mode_seen %q age_seen %d", m.ModeSeen, m.AgeSeen)
			}
			if c.modeReset && (m.HeldSince != 0 || m.HeldReason != "") {
				t.Errorf("held_since %d held_reason %q after a resume", m.HeldSince, m.HeldReason)
			}
			if c.wantReason == HeldOwnerChanged && c.state != StateHeld && m.HeldSince != t0.Unix() {
				t.Errorf("held_since %d", m.HeldSince)
			}
			if c.state == StateHeld && c.wantState == StateHeld && m.HeldSince != before.HeldSince {
				t.Errorf("held_since moved from %d to %d", before.HeldSince, m.HeldSince)
			}
			if c.wantReason == HeldOwnerChanged {
				if own := owner(t, p, aid1); own.Account.ID != "5" || own.SubscriptionID != "17" {
					t.Errorf("an owner change rewrote the owner's account: %+v", own)
				}
			}
		})
	}
}

func TestOneAbsenceNeverHolds(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, listedA(StateActive), t0)
	o := outcome(t, evaluate(t, p, withoutA(), t0.Add(time.Hour)), aid1)
	m := meta(t, p, aid1)
	if m.State != StateActive || o.Transition || m.AbsentCount != 1 || m.AbsentFirst != t0.Add(time.Hour).Unix() {
		t.Fatalf("%+v %+v", m, o)
	}
	evaluate(t, p, listedA(StateActive), t0.Add(2*time.Hour))
	m = meta(t, p, aid1)
	if m.State != StateActive || m.AbsentCount != 0 || m.AbsentFirst != 0 {
		t.Fatalf("listing again did not reset the absence: %+v", m)
	}
	// Absent again much later: counting starts over, so still no hold.
	evaluate(t, p, withoutA(), t0.Add(5*time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentCount != 1 {
		t.Fatalf("%+v", m)
	}
}

func TestTwoAbsencesAnHourApartHold(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	o := outcome(t, evaluate(t, p, withoutA(), t0.Add(time.Hour)), aid1)
	m := meta(t, p, aid1)
	if m.State != StateHeld || m.HeldReason != HeldOff || !o.Transition || m.HeldSince != t0.Add(time.Hour).Unix() {
		t.Fatalf("%+v %+v", m, o)
	}
	if s := events(t, p, EventState); len(s) != 1 || s[0].To != "held:off" || s[0].From != "active" {
		t.Errorf("ledger %+v", s)
	}
	// A hold deletes nothing: the key and the owner file stay.
	if _, found, err := Locate(p, guidA); err != nil || !found {
		t.Errorf("%v %v", found, err)
	}
	// Another absent inventory changes nothing more.
	if o := outcome(t, evaluate(t, p, withoutA(), t0.Add(3*time.Hour)), aid1); o.Changed {
		t.Errorf("%+v", o)
	}
	if m2 := meta(t, p, aid1); m2.HeldSince != m.HeldSince {
		t.Errorf("held_since moved: %d", m2.HeldSince)
	}
}

func TestAbsencesLessThanAnHourApartDoNotHold(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateFrozen})
	evaluate(t, p, withoutA(), t0)
	evaluate(t, p, withoutA(), t0.Add(55*time.Minute))
	if m := meta(t, p, aid1); m.State != StateFrozen || m.AbsentCount != 2 || m.AbsentFirst != t0.Unix() {
		t.Fatalf("%+v", m)
	}
	evaluate(t, p, withoutA(), t0.Add(110*time.Minute))
	if m := meta(t, p, aid1); m.State != StateHeld || m.HeldReason != HeldOff {
		t.Fatalf("a frozen archive absent for 110 minutes is not held: %+v", m)
	}
}

// The consecutive inventories are the server's, not the archive's: when
// the archive was busy during an inventory that listed it, its absence
// starts over.
func TestAnInventoryMissedWhileBusyBreaksTheAbsence(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	l, err := LockRun(p, aid1, 0)
	if err != nil {
		t.Fatal(err)
	}
	if o := outcome(t, evaluate(t, p, listedA(StateFrozen), t0.Add(time.Hour)), aid1); !o.Busy || o.Changed || o.Note != NoteBusy {
		t.Fatalf("a busy archive was evaluated: %+v", o)
	}
	if m := meta(t, p, aid1); m.State != StateActive {
		t.Fatalf("busy archive changed: %+v", m)
	}
	l.Release()
	evaluate(t, p, withoutA(), t0.Add(2*time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentFirst != t0.Add(2*time.Hour).Unix() || m.AbsentCount != 1 {
		t.Fatalf("held across an inventory that listed it: %+v", m)
	}
}

func TestAMissingOrBrokenInventoryLastDelaysTheHold(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	if err := os.WriteFile(p.InventoryLast(), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	evaluate(t, p, withoutA(), t0.Add(time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentFirst != t0.Add(time.Hour).Unix() {
		t.Fatalf("%+v", m)
	}
	evaluate(t, p, withoutA(), t0.Add(2*time.Hour))
	if m := meta(t, p, aid1); m.State != StateHeld {
		t.Fatalf("%+v", m)
	}
}

func TestAFailedInventoryChangesNothing(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	before := meta(t, p, aid1)
	last, _ := os.ReadFile(p.InventoryLast())
	cfg := testConfig(testutil.FakeInventoryFailing(t))
	due, err := LockDue(p)
	if err != nil {
		t.Fatal(err)
	}
	defer due.Release()
	_, err = Evaluate(context.Background(), due, p, func(ctx context.Context) (inventory.Inventory, error) { return inventory.Load(ctx, cfg) }, t0.Add(2*time.Hour))
	if err == nil || !strings.Contains(err.Error(), "no archive changed state") {
		t.Fatalf("%v", err)
	}
	if m := meta(t, p, aid1); m != before {
		t.Errorf("meta changed: %+v", m)
	}
	if now, _ := os.ReadFile(p.InventoryLast()); string(now) != string(last) {
		t.Error("inventory-last.json was written from a failed inventory")
	}
}

func TestEvaluateRunsOnlyUnderArchiveLock(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	called := false
	load := func(context.Context) (inventory.Inventory, error) { called = true; return inventory.Inventory{}, nil }
	if _, err := Evaluate(context.Background(), nil, p, load, t0); err == nil || called {
		t.Errorf("evaluated without archive.lock: %v %v", err, called)
	}
	due, err := LockDue(p)
	if err != nil {
		t.Fatal(err)
	}
	defer due.Release()
	if _, err := LockDue(p); !errors.Is(err, ErrBusy) {
		t.Errorf("a second archive --due took archive.lock: %v", err)
	}
	released := &DueLock{l: &flock{}}
	if _, err := Evaluate(context.Background(), released, p, load, t0); err == nil || called {
		t.Errorf("evaluated with a released lock: %v", err)
	}
}

// Never a transition from what the inventory does not know: a binding
// named by a skipped or invalid entry, an invalid archive object, an
// invalid entry for the archive's subscription, or an invalid entry that
// does not say which domains it is about. Each is evaluated three times,
// hours apart.
func TestUnknownStateNeverHolds(t *testing.T) {
	other := sub("23", "shop.example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))
	bogus := sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"))
	bogus["archive"].(map[string]any)["mode"] = "bogus"
	for _, c := range []struct {
		name    string
		inv     string
		failed  bool
		blocked bool
	}{
		{name: "invalid entry names the GUID", failed: true, inv: invJSON([]map[string]any{other},
			map[string]any{"name": "example.test", "reason": "Plesk could not report it", "invalid": true, "id": "17", "guids": []string{guidA}})},
		{name: "adapter note names the GUID", inv: invJSON([]map[string]any{other},
			map[string]any{"name": "example.test", "reason": "left out by the adapter", "guids": []string{guidA}})},
		{name: "invalid archive settings", failed: true, inv: invJSON([]map[string]any{bogus})},
		{name: "invalid entry names the subscription id", failed: true, blocked: true, inv: invJSON([]map[string]any{other},
			map[string]any{"name": "example.test", "reason": "unreadable", "invalid": true, "id": "17"})},
		{name: "invalid entry without identity", blocked: true, inv: invJSON([]map[string]any{other},
			map[string]any{"name": "lost.example.test", "reason": "Plesk could not report its id or name", "invalid": true})},
		{name: "invalid entry with malformed guids", blocked: true, inv: invJSON([]map[string]any{other},
			map[string]any{"name": "other.example.test", "reason": "x", "invalid": true, "guids": "not a list"})},
	} {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			place(t, p, placed{aid: aid1, guid: guidA})
			var ev Evaluation
			for i := 0; i < 3; i++ {
				ev = evaluate(t, p, c.inv, t0.Add(time.Duration(i)*2*time.Hour))
			}
			o := outcome(t, ev, aid1)
			m := meta(t, p, aid1)
			if m.State != StateActive || m.AbsentCount != 0 || o.Changed || o.Failed != c.failed || !strings.HasPrefix(o.Note, "state unknown") {
				t.Fatalf("%+v %+v", m, o)
			}
			if (ev.HoldsBlocked != "") != c.blocked {
				t.Errorf("holds blocked %q", ev.HoldsBlocked)
			}
			if s := events(t, p, EventState); len(s) != 0 {
				t.Errorf("ledger %+v", s)
			}
		})
	}
}

// An invalid archive object of the archive's own subscription that does
// not give a readable, valid GUID for every domain says nothing about
// which domains are archived: no hold starts from it (contract 4.2), it
// blocks every hold of the run, and inventory-last.json records it as
// incomplete. Each is evaluated three times, hours apart.
func TestAnUnreadableArchiveObjectNeverHolds(t *testing.T) {
	other := sub("23", "shop.example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))
	mk := func(f func(s map[string]any)) string {
		s := sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"))
		f(s)
		return invJSON([]map[string]any{s, other})
	}
	domain := func(s map[string]any) map[string]any {
		return s["archive"].(map[string]any)["domains"].([]map[string]any)[0]
	}
	for _, c := range []struct{ name, inv string }{
		{"domains an object", mk(func(s map[string]any) { s["archive"].(map[string]any)["domains"] = map[string]any{} })},
		{"guid a number", mk(func(s map[string]any) { domain(s)["guid"] = 5 })},
		{"archive not an object", mk(func(s map[string]any) { s["archive"] = "x" })},
		{"guid in upper case", mk(func(s map[string]any) { domain(s)["guid"] = strings.ToUpper(guidA) })},
	} {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			place(t, p, placed{aid: aid1, guid: guidA})
			var ev Evaluation
			for i := 0; i < 3; i++ {
				ev = evaluateAny(t, p, c.inv, t0.Add(time.Duration(i)*2*time.Hour))
				if ev.HoldsBlocked == "" || !strings.Contains(ev.HoldsBlocked, "example.test") {
					t.Errorf("run %d: holds blocked %q", i, ev.HoldsBlocked)
				}
				if l := readLast(p); l == nil || l.Complete {
					t.Errorf("run %d: inventory-last %+v", i, l)
				}
			}
			o := outcome(t, ev, aid1)
			m := meta(t, p, aid1)
			if m.State != StateActive || m.AbsentCount != 0 || o.Changed || !o.Failed || !strings.HasPrefix(o.Note, "state unknown") {
				t.Fatalf("%+v %+v", m, o)
			}
			if s := events(t, p, EventState); len(s) != 0 {
				t.Errorf("ledger %+v", s)
			}
			// The other subscription's archive is still evaluated.
			if ev.Outcomes[0].AID != aid1 || len(ev.Outcomes) != 1 {
				t.Errorf("%+v", ev.Outcomes)
			}
		})
	}
}

// The previous inventory must have been read in full: an archive that
// was busy during an inventory that blocked every hold is not held by the
// next absent one.
func TestABusyArchiveDuringABlockedInventoryIsNotHeld(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	l, err := LockRun(p, aid1, 0)
	if err != nil {
		t.Fatal(err)
	}
	blocked := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1")},
		map[string]any{"name": "lost.example.test", "reason": "unreadable", "invalid": true})
	if o := outcome(t, evaluate(t, p, blocked, t0.Add(time.Hour)), aid1); !o.Busy {
		t.Fatalf("%+v", o)
	}
	l.Release()
	evaluate(t, p, withoutA(), t0.Add(2*time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentCount != 1 || m.AbsentFirst != t0.Add(2*time.Hour).Unix() {
		t.Fatalf("held across a blocked inventory: %+v", m)
	}
}

// An unknown state resets the archive's own absence count, whatever the
// previous inventory recorded: here inventory-last.json says, after the
// unknown run, that a complete inventory missed the binding, and still
// the next absence starts a new count.
func TestAnUnknownStateResetsTheAbsenceCount(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	unknown := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1")},
		map[string]any{"name": "example.test", "reason": "Plesk could not report it", "invalid": true, "id": "17", "guids": []string{guidA}})
	o := outcome(t, evaluate(t, p, unknown, t0.Add(time.Hour)), aid1)
	if m := meta(t, p, aid1); m.AbsentCount != 0 || m.AbsentFirst != 0 || !o.Changed || !o.Failed {
		t.Fatalf("the unknown run kept the count: %+v %+v", m, o)
	}
	l := lastInventory{Format: lastFormat, Version: 1, Loaded: stamp(t0.Add(time.Hour)), Complete: true,
		Listed: []string{}, Unknown: []string{}, UnknownSubscriptions: []string{}}
	if err := writeLast(p, l); err != nil {
		t.Fatal(err)
	}
	evaluate(t, p, withoutA(), t0.Add(2*time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentCount != 1 || m.AbsentFirst != t0.Add(2*time.Hour).Unix() {
		t.Fatalf("%+v", m)
	}
}

// Ruling 1 for absence: an invalid entry for a listed subscription's
// website files (by id, without GUIDs) leaves that subscription's archive
// object to say which of its domains are archived, so an archive of the
// subscription that the object no longer lists is absent and is held in
// time.
func TestAnInvalidEntryForWebsiteFilesDoesNotStopTheAbsence(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))},
		map[string]any{"name": "example.test", "reason": "website files unreadable", "invalid": true, "id": "17"})
	ev := evaluate(t, p, inv, t0)
	if o := outcome(t, ev, aid1); o.Failed || ev.HoldsBlocked != "" || o.To != StateActive {
		t.Fatalf("%+v %q", o, ev.HoldsBlocked)
	}
	evaluate(t, p, inv, t0.Add(time.Hour))
	if m := meta(t, p, aid1); m.State != StateHeld || m.HeldReason != HeldOff {
		t.Fatalf("%+v", m)
	}
}

// An unknown inventory between two absent ones breaks the absence.
func TestAnUnknownInventoryBreaksTheAbsence(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	evaluate(t, p, withoutA(), t0)
	unknown := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1")},
		map[string]any{"name": "lost.example.test", "reason": "unreadable", "invalid": true})
	evaluate(t, p, unknown, t0.Add(time.Hour))
	evaluate(t, p, withoutA(), t0.Add(2*time.Hour))
	if m := meta(t, p, aid1); m.State != StateActive || m.AbsentCount != 1 || m.AbsentFirst != t0.Add(2*time.Hour).Unix() {
		t.Fatalf("%+v", m)
	}
}

// Ruling 1: an invalid entry for a listed subscription's website files
// does not stop its archive's lifecycle: a suspension still freezes it.
func TestAnInvalidEntryForWebsiteFilesStillFreezes(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	s := sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"))
	s["panel_status"] = "suspended"
	d := s["archive"].(map[string]any)["domains"].([]map[string]any)[0]
	d["state"], d["frozen_by"] = "frozen", []string{"panel"}
	inv := invJSON([]map[string]any{s}, map[string]any{"name": "example.test", "reason": "website files unreadable", "invalid": true, "id": "17"})
	o := outcome(t, evaluate(t, p, inv, t0), aid1)
	if m := meta(t, p, aid1); m.State != StateFrozen || !o.Transition || o.Failed {
		t.Fatalf("%+v %+v", m, o)
	}
}

func TestARenameKeepsTheArchive(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	inv := invJSON([]map[string]any{sub("17", "renamed.example.test", "5", "cust1", dom("17", guidA, "renamed.example.test"))})
	o := outcome(t, evaluate(t, p, inv, t0), aid1)
	if o.Transition || !o.Changed || o.Domain != "renamed.example.test" {
		t.Fatalf("%+v", o)
	}
	own := owner(t, p, aid1)
	if own.Binding != guidA || own.DomainName != "renamed.example.test" || len(own.Names) != 2 || own.Names[0].Name != "example.test" {
		t.Errorf("%+v", own)
	}
	if m := meta(t, p, aid1); m.DomainName != "renamed.example.test" || m.SubscriptionName != "renamed.example.test" || m.State != StateActive {
		t.Errorf("%+v", m)
	}
	if r := events(t, p, EventRenamed); len(r) != 1 || r[0].From != "example.test" || r[0].To != "renamed.example.test" {
		t.Errorf("%+v", r)
	}
	if o := outcome(t, evaluate(t, p, inv, t0.Add(time.Hour)), aid1); o.Changed {
		t.Errorf("the rename was recorded again: %+v", o)
	}
}

func TestASameAccountMoveUpdatesTheSubscription(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidB, domainID: "23", domain: "shop.example.test"})
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1"), sub("18", "second.example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))})
	o := outcome(t, evaluate(t, p, inv, t0), aid1)
	if o.Transition || !o.Changed {
		t.Fatalf("%+v", o)
	}
	own := owner(t, p, aid1)
	last := own.History[len(own.History)-1]
	if own.SubscriptionID != "18" || own.Account.ID != "5" || last.Event != EventSubscriptionMove || last.SubscriptionID != "17" {
		t.Errorf("%+v", own)
	}
	if m := meta(t, p, aid1); m.SubscriptionID != "18" || m.SubscriptionName != "second.example.test" || m.State != StateActive {
		t.Errorf("%+v", m)
	}
	if mv := events(t, p, EventSubscriptionMove); len(mv) != 1 || mv[0].From != "17" || mv[0].To != "18" {
		t.Errorf("%+v", mv)
	}
}

// The account is compared by id: a new login of the same account is not
// an owner change.
func TestANewLoginOfTheSameAccountIsNoOwnerChange(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1-renamed", dom("17", guidA, "example.test"))})
	o := outcome(t, evaluate(t, p, inv, t0), aid1)
	if m := meta(t, p, aid1); m.State != StateActive || o.Transition || !strings.Contains(m.Account, "cust1-renamed") {
		t.Fatalf("%+v %+v", m, o)
	}
	if own := owner(t, p, aid1); own.Account.Login != "cust1-renamed" || own.History[len(own.History)-1].Account.Login != "cust1" {
		t.Errorf("%+v", own)
	}
}

func TestOwnerChangedIsNeverResumedByAListing(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	moved := invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "example.test"))})
	evaluate(t, p, moved, t0)
	for i, inv := range []string{listedA(StateActive), moved, withoutA(), withoutA(), listedA(StateActive)} {
		o := outcome(t, evaluate(t, p, inv, t0.Add(time.Duration(i+1)*2*time.Hour)), aid1)
		m := meta(t, p, aid1)
		if m.State != StateHeld || m.HeldReason != HeldOwnerChanged || o.Transition {
			t.Fatalf("step %d: %+v %+v", i, m, o)
		}
		if i == 0 && o.Note != NoteOwnerChanged {
			t.Errorf("note %q", o.Note)
		}
	}
}

// A domain whose GUID changed in a move is a new domain: the old archive
// is absent (and held in time), nothing binds the new GUID to it, and it
// is counted once.
func TestADomainWithANewGUIDIsANewDomain(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("17", guidC, "example.test"))})
	ev := evaluate(t, p, inv, t0)
	evaluate(t, p, inv, t0.Add(time.Hour))
	if len(ev.Outcomes) != 1 {
		t.Errorf("outcomes %+v", ev.Outcomes)
	}
	if m := meta(t, p, aid1); m.State != StateHeld || m.HeldReason != HeldOff {
		t.Fatalf("%+v", m)
	}
	if own := owner(t, p, aid1); own.Binding != guidA {
		t.Errorf("binding changed: %+v", own)
	}
	if _, found, err := Locate(p, guidC); err != nil || found {
		t.Errorf("the new GUID found the old archive: %v %v", found, err)
	}
}

func TestDuplicateBindingsAreNotEvaluated(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	place(t, p, placed{aid: aid2, guid: guidA})
	for i := 0; i < 2; i++ {
		ev := evaluate(t, p, listedA(StateFrozen), t0.Add(time.Duration(i)*time.Hour))
		if len(ev.Duplicates) != 1 || strings.Join(ev.Duplicates[0].AIDs, ",") != aid1+","+aid2 {
			t.Fatalf("%+v", ev.Duplicates)
		}
		for _, aid := range []string{aid1, aid2} {
			if o := outcome(t, ev, aid); o.Changed || !strings.Contains(o.Note, "duplicate-binding") {
				t.Errorf("%+v", o)
			}
			if m := meta(t, p, aid); m.State != StateActive {
				t.Errorf("%s: %+v", aid, m)
			}
		}
	}
	if d := events(t, p, EventDuplicateBinding); len(d) != 1 || d[0].Binding != guidA {
		t.Errorf("ledger lines for the duplicate: %+v", d)
	}
}

func TestAnUnfinishedAdoptionIsNotEvaluated(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidB, state: StateHeld, reason: HeldOff})
	place(t, p, placed{aid: aid2, guid: guidA})
	if err := AppendLedger(p, Entry{Event: EventAdoptStart, AID: aid1, Binding: guidA, AIDs: []string{aid2}}, t0); err != nil {
		t.Fatal(err)
	}
	ev := evaluate(t, p, invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("23", guidB, "shop.example.test"))}), t0)
	for _, aid := range []string{aid1, aid2} {
		if o := outcome(t, ev, aid); o.Changed || o.Note != ErrAdoptionInProgress.Error() {
			t.Errorf("%s: %+v", aid, o)
		}
	}
	if m := meta(t, p, aid1); m.State != StateHeld {
		t.Errorf("the adopting archive resumed during the adoption: %+v", m)
	}
}

func TestRetiredArchivesAreNotEvaluated(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldRetired})
	o := owner(t, p, aid1)
	if err := o.Retire(t0, "admin", aid2); err != nil {
		t.Fatal(err)
	}
	if err := keys.RewriteOwner(p.Keys, o); err != nil {
		t.Fatal(err)
	}
	ev := evaluate(t, p, listedA(StateActive), t0)
	if len(ev.Outcomes) != 0 {
		t.Errorf("%+v", ev.Outcomes)
	}
}

func TestAnUnreadableOwnerFileIsReportedAndTheRestEvaluated(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	if err := os.WriteFile(p.Keys+"/archive/"+aid2+".owner", []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}
	ev := evaluate(t, p, listedA(StateFrozen), t0)
	if len(ev.Problems) != 1 || !strings.Contains(ev.Problems[0], aid2) {
		t.Errorf("%+v", ev.Problems)
	}
	if m := meta(t, p, aid1); m.State != StateFrozen {
		t.Errorf("%+v", m)
	}
}

func TestInventoryLastRecordsWhatTheInventoryKnew(t *testing.T) {
	p := testPaths(t)
	bogus := sub("30", "mailonly.example.test", "6", "cust2", dom("30", guidC, "mailonly.example.test"))
	bogus["archive"].(map[string]any)["mode"] = "bogus"
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test")), bogus},
		map[string]any{"name": "shop.example.test", "reason": "x", "invalid": true, "id": "33", "guids": []string{guidB}})
	evaluate(t, p, inv, t0)
	l := readLast(p)
	if l == nil || !l.Complete || strings.Join(l.Listed, ",") != guidA || strings.Join(l.Unknown, ",") != guidB+","+guidC ||
		strings.Join(l.UnknownSubscriptions, ",") != "33" || l.Loaded != stamp(t0) {
		t.Fatalf("%+v", l)
	}
	for _, c := range []struct {
		guid, sub string
		at        time.Time
		want      bool
	}{
		{guidA, "17", t0.Add(time.Hour), false},
		{guidB, "17", t0.Add(time.Hour), false},
		{guidC, "17", t0.Add(time.Hour), false},
		{"9a9a9a9a-0000-4000-8000-000000000000", "33", t0.Add(time.Hour), false},
		{"9a9a9a9a-0000-4000-8000-000000000000", "17", t0.Add(time.Hour), true},
		{"9a9a9a9a-0000-4000-8000-000000000000", "17", t0, false},
		{"9a9a9a9a-0000-4000-8000-000000000000", "17", t0.Add(-time.Hour), false},
	} {
		if got := l.absent(c.guid, c.sub, c.at); got != c.want {
			t.Errorf("absent(%s, %s, %s) = %v", c.guid, c.sub, c.at, got)
		}
	}
	if fi, err := os.Stat(p.InventoryLast()); err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("%v %v", fi, err)
	}
}

// The domain id never binds, but a new one is recorded: the owner file
// and the meta take it, the old one goes into the history, and the ledger
// says so.
func TestANewDomainIDIsRecorded(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("31", guidA, "example.test"))})
	o := outcome(t, evaluate(t, p, inv, t0), aid1)
	if o.Transition || !o.Changed || o.Err != nil {
		t.Fatalf("%+v", o)
	}
	own := owner(t, p, aid1)
	last := own.History[len(own.History)-1]
	if own.Binding != guidA || own.DomainID != "31" || last.Event != EventDomainID || last.DomainID != "17" || last.At != stamp(t0) {
		t.Errorf("%+v", own)
	}
	if m := meta(t, p, aid1); m.DomainID != "31" || m.State != StateActive {
		t.Errorf("%+v", m)
	}
	if d := events(t, p, EventDomainID); len(d) != 1 || d[0].AID != aid1 || d[0].Binding != guidA || d[0].From != "17" || d[0].To != "31" {
		t.Errorf("%+v", d)
	}
	if o := outcome(t, evaluate(t, p, inv, t0.Add(time.Hour)), aid1); o.Changed {
		t.Errorf("the domain id was recorded again: %+v", o)
	}
}

// A failed owner-file update does not keep back the state change the same
// inventory lists, and it is reported as the archive's error.
func TestAFailedOwnerRewriteStillCommitsTheState(t *testing.T) {
	for _, c := range []struct {
		name, inv             string
		at                    placed
		wantState, wantReason string
	}{
		{name: "another account and a new name hold",
			inv:       invJSON([]map[string]any{sub("40", "other.example.test", "9", "cust9", dom("17", guidA, "renamed.example.test"))}),
			wantState: StateHeld, wantReason: HeldOwnerChanged},
		{name: "a new name and a freeze freeze",
			inv:       invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", frozen(dom("17", guidA, "renamed.example.test")))}),
			wantState: StateFrozen},
		{name: "a same-account move and a freeze freeze",
			at:        placed{aid: aid1, guid: guidB, domainID: "23", domain: "shop.example.test"},
			inv:       invJSON([]map[string]any{sub("17", "example.test", "5", "cust1"), sub("18", "second.example.test", "5", "cust1", frozen(dom("23", guidB, "shop.example.test")))}),
			wantState: StateFrozen},
	} {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			if c.at.aid == "" {
				c.at = placed{aid: aid1, guid: guidA}
			}
			place(t, p, c.at)
			before, beforeMeta := owner(t, p, aid1), meta(t, p, aid1)
			broken := errors.New("injected owner rewrite failure")
			rewriteOwner = func(string, keys.Owner) error { return broken }
			defer func() { rewriteOwner = keys.RewriteOwner }()
			o := outcome(t, evaluate(t, p, c.inv, t0), aid1)
			if !errors.Is(o.Err, broken) || o.Failed || !o.Transition {
				t.Fatalf("%+v", o)
			}
			m := meta(t, p, aid1)
			if m.State != c.wantState || m.HeldReason != c.wantReason || o.To != c.wantState {
				t.Errorf("state %s:%s, want %s:%s", m.State, m.HeldReason, c.wantState, c.wantReason)
			}
			// The meta keeps what the owner file still says.
			if m.DomainName != beforeMeta.DomainName || m.SubscriptionID != beforeMeta.SubscriptionID ||
				m.SubscriptionName != beforeMeta.SubscriptionName || m.Account != beforeMeta.Account {
				t.Errorf("the meta took an owner change the owner file did not: %+v", m)
			}
			if s := events(t, p, EventState); len(s) != 1 || s[0].To != stateName(m) {
				t.Errorf("%+v", s)
			}
			if len(events(t, p, EventRenamed))+len(events(t, p, EventSubscriptionMove)) != 0 {
				t.Errorf("an owner change that was not written is in the ledger: %+v", ledger(t, p))
			}
			if own := owner(t, p, aid1); own.DomainName != before.DomainName || own.SubscriptionID != before.SubscriptionID {
				t.Errorf("%+v", own)
			}
		})
	}
}

// A ledger line that cannot be written after the index commit leaves the
// transition standing and makes it the archive's error.
func TestALedgerFailureAfterACommitIsAnError(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	broken := errors.New("injected ledger failure")
	appendLedger = func(p Paths, e Entry, now time.Time) error {
		if e.Event == EventState {
			return broken
		}
		return AppendLedger(p, e, now)
	}
	defer func() { appendLedger = AppendLedger }()
	o := outcome(t, evaluate(t, p, listedA(StateFrozen), t0), aid1)
	if !errors.Is(o.Err, broken) || !o.Transition || o.Failed || o.Busy {
		t.Fatalf("%+v", o)
	}
	if m := meta(t, p, aid1); m.State != StateFrozen {
		t.Errorf("%+v", m)
	}
}

// An index that cannot be read and a run.lock that fails for another
// reason than busy are errors of the archive, not notes.
func TestInternalFailuresAreErrors(t *testing.T) {
	const aid3 = "a3333333333333333"
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	place(t, p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
	place(t, p, placed{aid: aid3, guid: guidC, domainID: "29", domain: "third.example.test"})
	if err := os.Truncate(p.Index(aid1), 3); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(p.RunLockPath(aid3), 0o700); err != nil {
		t.Fatal(err)
	}
	inv := invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"), dom("23", guidB, "shop.example.test"),
		dom("29", guidC, "third.example.test"))})
	ev := evaluate(t, p, inv, t0)
	if o := outcome(t, ev, aid1); o.Err == nil || o.Changed || o.Failed {
		t.Errorf("unreadable index: %+v", o)
	}
	if o := outcome(t, ev, aid3); o.Err == nil || o.Busy || o.Failed {
		t.Errorf("a run.lock that cannot be taken: %+v", o)
	}
	if o := outcome(t, ev, aid2); o.Err != nil || o.Note != "" {
		t.Errorf("a readable archive: %+v", o)
	}
}
