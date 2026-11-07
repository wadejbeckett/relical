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
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// stubRepo is a repository whose answers the test sets: its config id,
// its snapshot files and the snapshots restic loads. It has no read-back.
type stubRepo struct {
	id      string
	idErr   error
	files   []string
	listing restic.SnapshotListing
	calls   []string
}

func (s *stubRepo) ConfigID(context.Context) (string, error) {
	s.calls = append(s.calls, "cat config")
	return s.id, s.idErr
}

func (s *stubRepo) ListSnapshotFiles(context.Context) ([]string, error) {
	s.calls = append(s.calls, "list snapshots")
	return s.files, nil
}

func (s *stubRepo) SnapshotsJSON(context.Context) (restic.SnapshotListing, error) {
	s.calls = append(s.calls, "snapshots")
	return s.listing, nil
}

func (s *stubRepo) ReadBack() (*restic.ReadBack, error) {
	s.calls = append(s.calls, "read-back")
	return nil, errors.New("no read-back in this test")
}

// emptyRepo is the repository of a place()d archive with no snapshot.
func emptyRepo() *stubRepo {
	return &stubRepo{id: strings.Repeat("c", 64), files: []string{}, listing: restic.SnapshotListing{Snapshots: []restic.Snapshot{}}}
}

// withSnapshot adds a snapshot file that loads, with tags.
func (s *stubRepo) withSnapshot(id string, at time.Time, tags ...string) *stubRepo {
	s.files = append(s.files, id)
	s.listing.Snapshots = append(s.listing.Snapshots, restic.Snapshot{ID: id, Time: at, Paths: []string{"/stage"}, Tags: tags})
	return s
}

var snapX = strings.Repeat("ab", 32)

// adoptInv lists example.test (guidC, the re-created domain) of account
// (accountID, login) with archiving on.
func adoptInv(guid, accountID, login string) inventory.Inventory {
	return inventory.Inventory{DomainsOff: []inventory.DomainOff{}, Subscriptions: []inventory.Subscription{{
		ID: "41", Name: "example.test", Owner: &inventory.Owner{ID: accountID, Login: login, Type: "customer"},
		Archive: &inventory.Archive{Mode: "copy-delete", AgeDays: 365, IntervalHours: 24, Domains: []inventory.ArchiveDomain{
			{ID: "41", GUID: guid, Name: "example.test", State: StateActive, EnabledBy: []string{"plan"}, FrozenBy: []string{}},
		}}}}}
}

func adoptEnv(p Paths, inv inventory.Inventory, repos map[string]*stubRepo) AdoptEnv {
	return AdoptEnv{Paths: p, Inv: inv, Now: func() time.Time { return t0 },
		Repo: func(o keys.Owner) (AdoptRepo, error) {
			if r := repos[o.AID]; r != nil {
				return r, nil
			}
			return nil, errors.New("no repository in this test")
		}}
}

func adoptReq(aid string) AdoptRequest {
	return AdoptRequest{AID: aid, Domain: "example.test", Confirm: "example.test", Actor: "admin"}
}

// Case 1: the domain moved to another account, so its own archive is
// held owner-changed. Without the flags, or with another login typed, it
// is refused; with them the owner file takes the new account, the
// archive resumes with a fresh grace, and the ledger has the three steps.
func TestAdoptOwnerChangedIntoItsOwnDomain(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOwnerChanged})
	env := adoptEnv(p, adoptInv(guidA, "6", "cust2"), nil)
	if _, err := Adopt(context.Background(), env, adoptReq(aid1)); err == nil || !strings.Contains(err.Error(), "--other-account-ok and --confirm-account cust1") {
		t.Fatalf("another account without the flags: %v", err)
	}
	req := adoptReq(aid1)
	req.OtherAccountOK, req.ConfirmAccount = true, "cust2"
	if _, err := Adopt(context.Background(), env, req); err == nil {
		t.Fatal("the new account's login was accepted as the confirmation of the archive's account")
	}
	if len(ledger(t, p)) != 0 || owner(t, p, aid1).Account.ID != "5" {
		t.Fatal("a refused adoption wrote something")
	}
	req.ConfirmAccount = "cust1"
	res, err := Adopt(context.Background(), env, req)
	if err != nil {
		t.Fatal(err)
	}
	if res.Case != AdoptOwnerChanged || res.State != StateActive || len(res.Retired) != 0 || res.Account.Login != "cust2" || res.PreviousAccount.Login != "cust1" {
		t.Errorf("result %+v", res)
	}
	o := owner(t, p, aid1)
	if o.Binding != guidA || o.Account.ID != "6" || o.SubscriptionID != "41" || o.DomainID != "41" {
		t.Errorf("owner %+v", o)
	}
	if h := o.History[len(o.History)-1]; h.Event != EventAdopt || h.Account == nil || h.Account.Login != "cust1" || h.SubscriptionID != "17" {
		t.Errorf("history %+v", h)
	}
	m := meta(t, p, aid1)
	if m.State != StateActive || m.HeldReason != "" || m.HeldSince != 0 || m.ModeSeen != "" || m.AgeSeen != 0 || m.SubscriptionID != "41" ||
		!strings.Contains(m.Account, `"cust2"`) {
		t.Errorf("meta %+v", m)
	}
	var evs []string
	for _, e := range ledger(t, p) {
		evs = append(evs, e.Event)
	}
	if strings.Join(evs, " ") != "adopt-start adopt adopt-done" {
		t.Errorf("ledger %q", evs)
	}
	if got, found, err := Locate(p, guidA); err != nil || !found || got.AID != aid1 {
		t.Errorf("Locate: %v %v %v", got.AID, found, err)
	}
}

// Case 2: a held archive is adopted into a re-created domain whose own
// archive is empty in its repository: that archive is retired, the held
// one takes the binding (its old one kept in history).
func TestAdoptHeldArchiveIntoAnEmptyTarget(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
	place(t, p, placed{aid: aid2, guid: guidC, domainID: "41", subID: "41"})
	e := emptyRepo()
	res, err := Adopt(context.Background(), adoptEnv(p, adoptInv(guidC, "5", "cust1"), map[string]*stubRepo{aid2: e}), adoptReq(aid1))
	if err != nil {
		t.Fatal(err)
	}
	if res.Case != AdoptHeld || strings.Join(res.Retired, ",") != aid2 {
		t.Errorf("result %+v", res)
	}
	if strings.Join(e.calls, ",") != "cat config,list snapshots,snapshots" {
		t.Errorf("the target's repository was read with %q", e.calls)
	}
	r := owner(t, p, aid2)
	if !r.IsRetired() || r.Retired.Into != aid1 || r.Binding != "" || r.History[len(r.History)-1].Binding != guidC {
		t.Errorf("retired owner %+v", r)
	}
	if m := meta(t, p, aid2); m.State != StateHeld || m.HeldReason != HeldRetired || m.HeldSince != t0.Unix() {
		t.Errorf("retired meta %+v", m)
	}
	a := owner(t, p, aid1)
	if a.Binding != guidC || a.History[len(a.History)-1].Binding != guidA {
		t.Errorf("adopting owner %+v", a)
	}
	if m := meta(t, p, aid1); m.Binding != guidC || m.State != StateActive {
		t.Errorf("adopting meta %+v", m)
	}
	if got, found, err := Locate(p, guidC); err != nil || !found || got.AID != aid1 {
		t.Errorf("Locate: %v %v %v", got.AID, found, err)
	}
	if rs := events(t, p, EventRetire); len(rs) != 1 || rs[0].AID != aid2 || rs[0].To != aid1 {
		t.Errorf("retire lines %+v", rs)
	}
}

// The target must be empty in its repository, read now: a content
// snapshot, a listing that is not clean, another repository, an index
// that does not agree, a rebuilt index or none at all each refuse, and
// nothing is written. The index alone never decides: here it records no
// snapshot at all.
func TestAdoptOverContentIsRefused(t *testing.T) {
	cases := []struct {
		name  string
		repo  func() *stubRepo
		index func(t *testing.T, p Paths)
		want  string
	}{
		{"content snapshot", func() *stubRepo { return emptyRepo().withSnapshot(snapX, t0, "aid:"+aid2, "kind:content") }, nil, "holds mail in its repository"},
		{"index deleted while the repository holds content", func() *stubRepo { return emptyRepo().withSnapshot(snapX, t0, "aid:"+aid2, "kind:content") },
			func(t *testing.T, p Paths) {
				if err := os.Remove(p.Index(aid2)); err != nil {
					t.Fatal(err)
				}
			}, "has no index"},
		{"events snapshot whose manifest cannot be read", func() *stubRepo { return emptyRepo().withSnapshot(snapX, t0, "aid:"+aid2, "kind:events") }, nil,
			"manifests cannot be read"},
		{"unloadable snapshot file", func() *stubRepo {
			r := emptyRepo()
			r.files = []string{snapX}
			r.listing.LoadErrors = []string{"Ignoring snapshot " + snapX[:8]}
			return r
		}, nil, "listing is not clean"},
		{"another repository", func() *stubRepo { r := emptyRepo(); r.id = strings.Repeat("d", 64); return r }, nil, "not " + strings.Repeat("c", 64)},
		{"repository cannot be read", func() *stubRepo { r := emptyRepo(); r.idErr = exit(12); return r }, nil, "cannot be read"},
		{"a snapshot the index does not record", func() *stubRepo { return emptyRepo().withSnapshot(snapX, t0, "aid:"+aid2, "kind:checkpoint") }, nil,
			"does not agree"},
		{"rebuilt index", emptyRepo, func(t *testing.T, p Paths) {
			if err := index.NewWriter(p.Index(aid2)).UpdateMeta(func(m *index.Meta) error { m.RebuiltAt = t0.Unix(); return nil }); err != nil {
				t.Fatal(err)
			}
		}, "rebuilt since its last full listing"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
			place(t, p, placed{aid: aid2, guid: guidC, domainID: "41", subID: "41"})
			if c.index != nil {
				c.index(t, p)
			}
			_, err := Adopt(context.Background(), adoptEnv(p, adoptInv(guidC, "5", "cust1"), map[string]*stubRepo{aid2: c.repo()}), adoptReq(aid1))
			if err == nil || !strings.Contains(err.Error(), c.want) || !strings.Contains(err.Error(), adoptRefusal) {
				t.Fatalf("err = %v, want %q", err, c.want)
			}
			if len(ledger(t, p)) != 0 || owner(t, p, aid2).IsRetired() || owner(t, p, aid1).Binding != guidA {
				t.Error("a refused adoption wrote something")
			}
		})
	}
}

// Case 3: two archives carry one binding. The one named keeps it and the
// other is retired, although it holds mail (never purged: guard 1).
func TestAdoptResolvesADuplicateBinding(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidC, domainID: "41", subID: "41"})
	place(t, p, placed{aid: aid2, guid: guidC, domainID: "41", subID: "41"})
	if _, _, err := Locate(p, guidC); !errors.Is(err, ErrDuplicateBinding) {
		t.Fatalf("Locate before: %v", err)
	}
	full := emptyRepo().withSnapshot(snapX, t0, "aid:"+aid2, "kind:content")
	listRepo := func(o keys.Owner) (ListRepo, error) {
		if o.AID == aid2 {
			return &stubRepo{listing: full.listing}, nil
		}
		return emptyRepo(), nil
	}
	l, err := ArchiveList(context.Background(), p, true, purgeHoldDays, listRepo)
	if err != nil || len(l) != 2 || strings.Join(l[0].DuplicateOf, ",") != aid2 || strings.Join(l[1].DuplicateOf, ",") != aid1 ||
		l[0].HasContent || !l[1].HasContent {
		t.Fatalf("archive-list --held before: %+v %v", l, err)
	}
	res, err := Adopt(context.Background(), adoptEnv(p, adoptInv(guidC, "5", "cust1"), map[string]*stubRepo{aid2: full}), adoptReq(aid1))
	if err != nil {
		t.Fatal(err)
	}
	if res.Case != AdoptDuplicate || strings.Join(res.Retired, ",") != aid2 || len(full.calls) != 0 {
		t.Errorf("result %+v, repository calls %q", res, full.calls)
	}
	if got, found, err := Locate(p, guidC); err != nil || !found || got.AID != aid1 {
		t.Errorf("Locate after: %v %v %v", got.AID, found, err)
	}
	if !owner(t, p, aid2).IsRetired() {
		t.Error("the other carrier is not retired")
	}
	// archive-list --held now shows the retired carrier alone, held for
	// retirement, still holding mail; the kept one is active and listed
	// no more.
	l, err = ArchiveList(context.Background(), p, true, purgeHoldDays, listRepo)
	if err != nil || len(l) != 1 || l[0].Archive != aid2 || l[0].State != StateHeld || l[0].HeldReason == nil || *l[0].HeldReason != HeldRetired ||
		len(l[0].DuplicateOf) != 0 || !l[0].HasContent || l[0].PurgeDue == nil {
		t.Errorf("archive-list --held after: %+v %v", l, err)
	}
}

// A kill between the retirement and the adopting archive's own write
// leaves an adopt-start without adopt-done: Locate and Create refuse the
// domain's GUID, Evaluate leaves both archives alone, and repeating the
// same command completes the adoption.
func TestAdoptKilledBetweenTheTwoWritesIsCompletedByRepeating(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
	place(t, p, placed{aid: aid2, guid: guidC, domainID: "41", subID: "41"})
	inv := adoptInv(guidC, "5", "cust1")
	env := adoptEnv(p, inv, map[string]*stubRepo{aid2: emptyRepo()})
	afterRetirements = func() error { return errors.New("killed") }
	_, err := Adopt(context.Background(), env, adoptReq(aid1))
	afterRetirements = func() error { return nil }
	if err == nil {
		t.Fatal("the adoption did not stop")
	}
	if !owner(t, p, aid2).IsRetired() || owner(t, p, aid1).Binding != guidA {
		t.Fatal("the kill did not fall between the two writes")
	}
	if _, _, err := Locate(p, guidC); !errors.Is(err, ErrAdoptionInProgress) {
		t.Errorf("Locate: %v", err)
	}
	if _, err := Create(context.Background(), p, spec(guidC), (&fakeRepo{}).repoFor, t0); !errors.Is(err, ErrAdoptionInProgress) {
		t.Errorf("Create: %v", err)
	}
	ev := evaluate(t, p, invJSON([]map[string]any{sub("41", "example.test", "5", "cust1", dom("41", guidC, "example.test"))}), t0.Add(time.Hour))
	for _, o := range ev.Outcomes {
		if o.Changed || o.Transition {
			t.Errorf("Evaluate moved %s during the adoption: %+v", o.AID, o)
		}
	}
	// Another adoption of the domain, or of the same archive elsewhere, is
	// refused while this one is open.
	place(t, p, placed{aid: "a3333333333333333", guid: guidB, state: StateHeld, reason: HeldOff})
	if _, err := Adopt(context.Background(), env, adoptReq("a3333333333333333")); err == nil || !strings.Contains(err.Error(), "in progress") {
		t.Errorf("a second adoption of the domain: %v", err)
	}
	res, err := Adopt(context.Background(), env, adoptReq(aid1))
	if err != nil {
		t.Fatal(err)
	}
	if !res.Resumed || res.Case != AdoptHeld || strings.Join(res.Retired, ",") != aid2 {
		t.Errorf("result %+v", res)
	}
	if got, found, err := Locate(p, guidC); err != nil || !found || got.AID != aid1 {
		t.Errorf("Locate after: %v %v %v", got.AID, found, err)
	}
	if len(events(t, p, EventAdoptStart)) != 1 || len(events(t, p, EventAdoptDone)) != 1 {
		t.Errorf("ledger %+v", ledger(t, p))
	}
}

// Another account is refused without the flags in case 2 too; the
// flags with the archive's login allow it, and the ledger names both
// accounts.
func TestAdoptIntoAnotherAccountNeedsTheFlags(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
	env := adoptEnv(p, adoptInv(guidC, "6", "cust2"), nil)
	if _, err := Adopt(context.Background(), env, adoptReq(aid1)); err == nil || !strings.Contains(err.Error(), "--other-account-ok") {
		t.Fatalf("without the flags: %v", err)
	}
	req := adoptReq(aid1)
	req.OtherAccountOK, req.ConfirmAccount = true, "cust1"
	res, err := Adopt(context.Background(), env, req)
	if err != nil {
		t.Fatal(err)
	}
	if res.Case != AdoptHeld || len(res.Retired) != 0 {
		t.Errorf("result %+v", res)
	}
	st := events(t, p, EventAdoptStart)
	if len(st) != 1 || st[0].Detail["account_from"] != "cust1" || st[0].Detail["account_to"] != "cust2" || st[0].By != "admin" {
		t.Errorf("adopt-start %+v", st)
	}
}

// What is refused before anything is read or written.
func TestAdoptRefusals(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	place(t, p, placed{aid: aid2, guid: guidB, state: StateHeld, reason: HeldOff})
	env := adoptEnv(p, adoptInv(guidC, "5", "cust1"), nil)
	for name, c := range map[string]struct {
		req  AdoptRequest
		want string
	}{
		"an active archive":        {adoptReq(aid1), "only a held archive"},
		"a name typed wrong":       {AdoptRequest{AID: aid2, Domain: "example.test", Confirm: "example.tes", Actor: "admin"}, "typed to confirm"},
		"a domain not archived":    {AdoptRequest{AID: aid2, Domain: "shop.example.test", Confirm: "shop.example.test", Actor: "admin"}, "not an archived domain"},
		"no such archive":          {adoptReq("a9999999999999999"), "no archive"},
		"its own domain, held off": {AdoptRequest{AID: aid1, Domain: "example.test", Confirm: "example.test", Actor: "admin"}, "only a held archive"},
	} {
		if _, err := Adopt(context.Background(), env, c.req); err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%s: %v, want %q", name, err, c.want)
		}
	}
	envA := adoptEnv(p, adoptInv(guidB, "5", "cust1"), nil)
	if _, err := Adopt(context.Background(), envA, adoptReq(aid2)); err == nil || !strings.Contains(err.Error(), "not held because its domain changed owner") {
		t.Errorf("its own domain, held off: %v", err)
	}
	if len(ledger(t, p)) != 0 {
		t.Error("a refusal wrote the ledger")
	}
	// A retired archive is adopted nowhere.
	place(t, p, placed{aid: "a3333333333333333", guid: guidC, domainID: "41", subID: "41"})
	place(t, p, placed{aid: "a4444444444444444", guid: guidC, domainID: "41", subID: "41"})
	if _, err := Adopt(context.Background(), env, adoptReq("a3333333333333333")); err != nil {
		t.Fatal(err)
	}
	if _, err := Adopt(context.Background(), env, adoptReq("a4444444444444444")); err == nil || !strings.Contains(err.Error(), "was retired into archive a3333333333333333") {
		t.Errorf("a retired archive: %v", err)
	}
}

// A repeated adoption into another account, whose owner file carries
// the new account already (the crash fell after the adopting archive's
// write), still needs the flags with the account its adopt-start
// recorded.
func TestAdoptRepeatedIntoAnotherAccountStillNeedsTheFlags(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
	env := adoptEnv(p, adoptInv(guidC, "6", "cust2"), nil)
	req := adoptReq(aid1)
	req.OtherAccountOK, req.ConfirmAccount = true, "cust1"
	if _, err := Adopt(context.Background(), env, req); err != nil {
		t.Fatal(err)
	}
	// The crash: the ledger without its last line, adopt-done.
	raw, err := os.ReadFile(p.Ledger())
	if err != nil {
		t.Fatal(err)
	}
	lines := strings.SplitAfter(string(raw), "\n")
	if !strings.Contains(lines[len(lines)-2], EventAdoptDone) {
		t.Fatalf("last line %q", lines[len(lines)-2])
	}
	if err := os.WriteFile(p.Ledger(), []byte(strings.Join(lines[:len(lines)-2], "")), 0o600); err != nil {
		t.Fatal(err)
	}
	if owner(t, p, aid1).Account.ID != "6" {
		t.Fatal("the owner file does not carry the new account")
	}
	if _, err := Adopt(context.Background(), env, adoptReq(aid1)); err == nil || !strings.Contains(err.Error(), "--other-account-ok and --confirm-account cust1") {
		t.Fatalf("repeated without the flags: %v", err)
	}
	res, err := Adopt(context.Background(), env, req)
	if err != nil {
		t.Fatal(err)
	}
	if !res.Resumed || res.PreviousAccount.Login != "cust1" || len(events(t, p, EventAdoptDone)) != 1 {
		t.Errorf("result %+v", res)
	}
}
