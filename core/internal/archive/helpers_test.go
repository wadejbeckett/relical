package archive

import (
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

func TestMain(m *testing.M) { os.Exit(testutil.MainWithFakes(m)) }

const (
	guidA = "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f" // example.test
	guidB = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d" // shop.example.test
	guidC = "3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f" // a domain re-created under the old name
	aid1  = "a1111111111111111"
	aid2  = "a2222222222222222"
)

var t0 = time.Date(2026, 11, 6, 3, 5, 0, 0, time.UTC)

func testPaths(t *testing.T) Paths {
	t.Helper()
	root := t.TempDir()
	p := Paths{Keys: filepath.Join(root, "keys"), State: filepath.Join(root, "state")}
	for _, d := range []string{p.Keys, p.State} {
		if err := os.Mkdir(d, 0o700); err != nil {
			t.Fatal(err)
		}
	}
	return p
}

// placed is an archive put in place directly (an owner file and an
// index), for the lifecycle tests.
type placed struct {
	aid, guid, domainID, domain, subID, accountID, login string
	state, reason                                        string
}

func place(t *testing.T, p Paths, a placed) {
	t.Helper()
	if a.domainID == "" {
		a.domainID = "17"
	}
	if a.domain == "" {
		a.domain = "example.test"
	}
	if a.subID == "" {
		a.subID = "17"
	}
	if a.accountID == "" {
		a.accountID, a.login = "5", "cust1"
	}
	if a.state == "" {
		a.state = StateActive
	}
	acct := keys.Account{ID: a.accountID, Login: a.login, Type: "customer"}
	o := keys.NewOwner(keys.OwnerSpec{AID: a.aid, Binding: a.guid, DomainID: a.domainID, DomainName: a.domain, SubscriptionID: a.subID,
		Account: acct, Destination: "d", DestinationOwner: "provider", ServerID: "host.example.test", By: "inventory"}, t0.Add(-24*time.Hour))
	if _, _, err := keys.EnsureArchiveKey(p.Keys, a.aid); err != nil {
		t.Fatal(err)
	}
	if err := keys.WriteNewOwner(p.Keys, o); err != nil {
		t.Fatal(err)
	}
	m := index.Meta{AID: a.aid, Binding: a.guid, DomainID: a.domainID, DomainName: a.domain, SubscriptionID: a.subID,
		SubscriptionName: a.domain, Account: accountJSON(acct), RepoID: strings.Repeat("c", 64), Destination: "d",
		DestinationOwner: "provider", State: a.state, StateSince: t0.Add(-24 * time.Hour).Unix(), ModeSeen: "copy-delete", AgeSeen: 365}
	if a.state == StateHeld {
		m.HeldReason, m.HeldSince = a.reason, t0.Add(-12*time.Hour).Unix()
	}
	if err := index.Create(p.Index(a.aid), m); err != nil {
		t.Fatal(err)
	}
}

func meta(t *testing.T, p Paths, aid string) index.Meta {
	t.Helper()
	m, err := readMeta(index.NewWriter(p.Index(aid)))
	if err != nil {
		t.Fatal(err)
	}
	return m
}

func owner(t *testing.T, p Paths, aid string) keys.Owner {
	t.Helper()
	o, err := keys.ReadOwner(p.Keys, aid)
	if err != nil {
		t.Fatal(err)
	}
	return o
}

func ledger(t *testing.T, p Paths) []Entry {
	t.Helper()
	e, err := ReadLedger(p)
	if err != nil {
		t.Fatal(err)
	}
	return e
}

func events(t *testing.T, p Paths, event string) []Entry {
	t.Helper()
	var out []Entry
	for _, e := range ledger(t, p) {
		if e.Event == event {
			out = append(out, e)
		}
	}
	return out
}

// The inventory: subscriptions as JSON objects, built by sub and dom.

func dom(id, guid, name string) map[string]any {
	return map[string]any{"id": id, "guid": guid, "name": name, "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}
}

func frozen(d map[string]any) map[string]any {
	d["state"], d["frozen_by"] = "frozen", []string{"admin"}
	return d
}

// sub is an archive-only subscription of account (id, login); with no
// domains it has no archive object.
func sub(id, name, accountID, login string, doms ...map[string]any) map[string]any {
	mail := []string{name}
	for _, d := range doms {
		if n := d["name"].(string); n != name {
			mail = append(mail, n)
		}
	}
	s := map[string]any{
		"id": id, "name": name, "renamed_from": "", "sys_user": "", "uid": 0, "gid": 0, "home": "",
		"features": []string{"mail"}, "mail_domains": mail, "files": []string{}, "file_excludes": []string{},
		"databases": []any{}, "destination": "", "retention": nil, "panel_status": "active",
		"owner": map[string]any{"id": accountID, "login": login, "type": "customer"}, "archive": nil,
	}
	if len(doms) > 0 {
		s["features"] = []string{}
		s["archive"] = map[string]any{"mode": "copy", "age_days": 365, "keep_flagged": true, "interval_hours": 24,
			"destination": "", "single_copy_ack": false, "domains": doms}
	}
	return s
}

func invJSON(subs []map[string]any, skipped ...map[string]any) string {
	o := map[string]any{"version": 2, "subscriptions": subs, "domains_off": []any{}}
	if len(skipped) > 0 {
		o["skipped"] = skipped
	}
	b, _ := json.Marshal(o)
	return string(b)
}

func testConfig(argv ...string) *config.Config {
	return &config.Config{
		Version:            2,
		Roots:              config.Roots{Files: []string{"/var/www/vhosts"}, Mail: []string{"/var/qmail/mailnames"}},
		DefaultDestination: "d",
		Destinations: map[string]config.Destination{"d": {Repository: "/repo/{subscription}", Prune: "local",
			ArchiveRepository: "/repo/_archive/{archive}", Owner: config.OwnerProvider}},
		InventoryCommand: argv,
	}
}

func loader(t *testing.T, out string) func(context.Context) (inventory.Inventory, error) {
	cfg := testConfig(testutil.FakeInventory(t, out))
	return func(ctx context.Context) (inventory.Inventory, error) { return inventory.Load(ctx, cfg) }
}

// evaluate runs Evaluate under archive.lock with the inventory out at now.
func evaluate(t *testing.T, p Paths, out string, now time.Time) Evaluation {
	t.Helper()
	inv, err := loader(t, out)(context.Background())
	if err != nil {
		t.Fatalf("the test inventory does not load: %v", err)
	}
	for _, s := range inv.Subscriptions {
		if s.ArchiveInvalid != "" && !strings.Contains(out, `"mode":"bogus"`) {
			t.Fatalf("the test inventory's archive of %s is invalid: %s", s.Name, s.ArchiveInvalid)
		}
	}
	return evaluateAny(t, p, out, now)
}

// evaluateAny is evaluate for an inventory whose archive objects may be
// invalid in any way.
func evaluateAny(t *testing.T, p Paths, out string, now time.Time) Evaluation {
	t.Helper()
	due, err := LockDue(p)
	if err != nil {
		t.Fatal(err)
	}
	defer due.Release()
	ev, err := Evaluate(context.Background(), due, p, loader(t, out), now)
	if err != nil {
		t.Fatal(err)
	}
	return ev
}

func outcome(t *testing.T, ev Evaluation, aid string) Outcome {
	t.Helper()
	for _, o := range ev.Outcomes {
		if o.AID == aid {
			return o
		}
	}
	t.Fatalf("no outcome for %s in %+v", aid, ev)
	return Outcome{}
}

// fakeRepo is a Repo whose answers the test sets; before each call it
// runs check, which sees what is on disk at that moment.
type fakeRepo struct {
	ids   []error // the ConfigID answers in turn; nil answers id
	id    string
	calls []string
	check func(call string)
}

func (f *fakeRepo) ConfigID(context.Context) (string, error) {
	f.calls = append(f.calls, "cat config")
	if f.check != nil {
		f.check("cat config")
	}
	var err error
	if len(f.ids) > 0 {
		err, f.ids = f.ids[0], f.ids[1:]
	}
	if err != nil {
		return "", err
	}
	return f.id, nil
}

func (f *fakeRepo) Init(context.Context) error {
	f.calls = append(f.calls, "init")
	if f.check != nil {
		f.check("init")
	}
	return nil
}

func exit(code int) error { return &restic.ExitError{Command: "cat", Code: code, Stderr: "fake"} }

func (f *fakeRepo) repoFor(aid, key string) (Repo, error) { return f, nil }

func spec(guid string) Spec {
	return Spec{Binding: guid, DomainID: "17", DomainName: "example.test", SubscriptionID: "17", SubscriptionName: "example.test",
		Account: keys.Account{ID: "5", Login: "cust1", Type: "customer"}, Destination: "d", DestinationOwner: "provider",
		ServerID: "host.example.test", By: "inventory"}
}

// testDestinations resolves every destination to d, owned by the
// provider.
func testDestinations(name string) (string, string) {
	if name == "" {
		name = "d"
	}
	return name, config.OwnerProvider
}
