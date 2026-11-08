package archive

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The hold period of the purge tests, and a time past it for archives
// place()d held (12 hours before t0).
const purgeHoldDays = 30

var purgeNow = t0.Add(31 * 24 * time.Hour)

// diskRepo is a repository laid out on disk as restic lays it out
// (config, keys/, data/00..ff/, index/, snapshots/, locks/), whose
// config id the test sets; once its config file is gone it answers as
// restic does for no repository (exit 10).
type diskRepo struct {
	dir     string
	cache   string
	id      string
	listing restic.SnapshotListing
	calls   []string
	// answers makes it answer with its id whatever is on disk, as a
	// repository restic opens somewhere else would.
	answers bool
	// answer, when set, is restic's answer whatever is on disk (a wrong
	// answer of the server, or of a destination changed meanwhile).
	answer error
}

func (d *diskRepo) ConfigID(context.Context) (string, error) {
	d.calls = append(d.calls, "cat config")
	if d.answers {
		return d.id, nil
	}
	if d.answer != nil {
		return "", d.answer
	}
	if _, err := os.Stat(filepath.Join(d.dir, "config")); err != nil {
		return "", exit(restic.ExitNoRepository)
	}
	if es, err := os.ReadDir(filepath.Join(d.dir, "keys")); err != nil || len(es) == 0 {
		return "", exit(restic.ExitWrongPassword)
	}
	return d.id, nil
}

func (d *diskRepo) SnapshotsJSON(context.Context) (restic.SnapshotListing, error) {
	d.calls = append(d.calls, "snapshots")
	return d.listing, nil
}

func (d *diskRepo) ReadBack() (*restic.ReadBack, error) {
	return nil, errors.New("no read-back in this test")
}

func (d *diskRepo) RemoveCache(id string) error {
	d.calls = append(d.calls, "remove cache "+id[:8])
	return os.RemoveAll(filepath.Join(d.cache, id))
}

func hex64(c byte, i int) string {
	return strings.Repeat(string(c), 62) + string("0123456789abcdef"[i/16]) + string("0123456789abcdef"[i%16])
}

// lay writes the repository's files below dir: a key, the config, a
// pack in data/00 and in data/ff, an index file, two snapshot files.
func lay(t *testing.T, dir string) {
	t.Helper()
	files := []string{"config", "keys/" + hex64('a', 1), "data/00/" + hex64('b', 2), "data/ff/" + hex64('b', 3),
		"index/" + hex64('c', 4), "snapshots/" + hex64('d', 5), "snapshots/" + hex64('d', 6)}
	for _, d := range []string{"locks", "data/01"} {
		if err := os.MkdirAll(filepath.Join(dir, d), 0o700); err != nil {
			t.Fatal(err)
		}
	}
	for _, f := range files {
		if err := os.MkdirAll(filepath.Dir(filepath.Join(dir, f)), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(dir, f), []byte("x"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
}

// purgeRig is a held archive aid1 whose hold is over, with its
// repository laid out at a local destination, an inventory that knows
// its domain is not live, and a cache directory for it.
type purgeRig struct {
	t     *testing.T
	p     Paths
	base  string // the destination's base
	dir   string // <base>/_archive/aid1
	repos map[string]*diskRepo
	inv   inventory.Inventory
	load  []inventory.Inventory // what Load returns in turn (then inv)
	cache string
	dest  config.Destination
	r     sftpbatch.Runner
	disk  string // where the transport's paths are on this computer ("" for local)
	tweak func(*destination.Target)
}

func newPurgeRig(t *testing.T) *purgeRig {
	t.Helper()
	root := testutil.PlainTempDir(t)
	g := &purgeRig{t: t, p: testPaths(t), base: filepath.Join(root, "relical"), repos: map[string]*diskRepo{}, cache: filepath.Join(root, "cache")}
	g.dest = config.Destination{Repository: g.base + "/{subscription}", ArchiveRepository: g.base + "/_archive/{archive}", Owner: config.OwnerProvider}
	g.inv = inventory.Inventory{DomainsOff: []inventory.DomainOff{}, Subscriptions: []inventory.Subscription{}}
	g.dir = g.add(placed{aid: aid1, guid: guidA, state: StateHeld, reason: HeldOff})
	// A neighbour that must stay: another archive's directory and a file
	// beside _archive.
	if err := os.MkdirAll(filepath.Join(g.base, "_archive", aid2, "data"), 0o700); err != nil {
		t.Fatal(err)
	}
	os.WriteFile(filepath.Join(g.base, "example.test"), []byte("backup"), 0o600)
	return g
}

// add places an archive and lays out its repository; it returns the
// repository's directory as the transport names it.
func (g *purgeRig) add(a placed) string {
	g.t.Helper()
	place(g.t, g.p, a)
	dir := g.base + "/_archive/" + a.aid
	lay(g.t, g.disk+dir)
	id := strings.Repeat("c", 64)
	g.repos[a.aid] = &diskRepo{dir: g.disk + dir, cache: g.cache, id: id, listing: restic.SnapshotListing{Snapshots: []restic.Snapshot{
		{ID: hex64('d', 5), Time: t0.Add(-50 * 24 * time.Hour), Tags: []string{"aid:" + a.aid, "kind:content"}},
		{ID: hex64('d', 6), Time: t0.Add(-40 * 24 * time.Hour), Tags: []string{"aid:" + a.aid, "kind:events"}},
	}}}
	if err := os.MkdirAll(filepath.Join(g.cache, id), 0o700); err != nil {
		g.t.Fatal(err)
	}
	return dir
}

func (g *purgeRig) env() PurgeEnv {
	return PurgeEnv{Paths: g.p, HoldDays: purgeHoldDays, Inv: g.inv, Files: g.r,
		Now: func() time.Time { return purgeNow },
		Load: func(context.Context) (inventory.Inventory, error) {
			if len(g.load) > 0 {
				inv := g.load[0]
				g.load = g.load[1:]
				return inv, nil
			}
			return g.inv, nil
		},
		Target: func(o keys.Owner) (destination.Target, error) {
			t, err := destination.Build(g.dest, destination.RoleArchive, o.AID)
			if err == nil && g.tweak != nil {
				g.tweak(&t)
			}
			return t, err
		},
		Repo: func(o keys.Owner) (PurgeRepo, error) {
			if r := g.repos[o.AID]; r != nil {
				return r, nil
			}
			return nil, errors.New("no repository in this test")
		},
	}
}

func purgeReq(aid string) PurgeRequest {
	return PurgeRequest{AID: aid, Confirm: "example.test", Actor: "admin"}
}

// files lists every file and directory below the destination's base.
func (g *purgeRig) files() []string {
	g.t.Helper()
	var out []string
	root := g.disk + g.base
	filepath.Walk(root, func(path string, info os.FileInfo, err error) error {
		if err == nil && path != root {
			out = append(out, strings.TrimPrefix(path, root+"/"))
		}
		return nil
	})
	sort.Strings(out)
	return out
}

func (g *purgeRig) intact() {
	g.t.Helper()
	if _, err := os.Stat(filepath.Join(g.disk+g.dir, "config")); err != nil {
		g.t.Errorf("the repository was touched: %v\n%s", err, strings.Join(g.files(), "\n"))
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); err != nil {
		g.t.Errorf("the owner file moved: %v", err)
	}
}

// liveSub is a subscription of account (id, login) archiving domain name
// with GUID guid.
func liveSub(guid, name, accountID, login string) inventory.Subscription {
	return inventory.Subscription{ID: "41", Name: name, Owner: &inventory.Owner{ID: accountID, Login: login, Type: "customer"},
		Archive: &inventory.Archive{Mode: "copy", AgeDays: 365, IntervalHours: 24, Domains: []inventory.ArchiveDomain{
			{ID: "41", GUID: guid, Name: name, State: StateActive, EnabledBy: []string{"plan"}, FrozenBy: []string{}}}}}
}

// The dry run shows every guard and changes nothing; with them all
// passed it would purge.
func TestPurgeDryRunShowsEveryGuard(t *testing.T) {
	g := newPurgeRig(t)
	c, err := PurgeDryRun(context.Background(), g.env(), aid1)
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, x := range c.Guards {
		names = append(names, x.Guard)
		if !x.OK || x.Detail != "" {
			t.Errorf("guard %+v", x)
		}
	}
	if strings.Join(names, ",") != "held-past-hold,not-in-inventory,provider-destination,repo-id,no-snapshot-after-hold,no-live-name-or-account-match" {
		t.Errorf("guards %q", names)
	}
	if !c.WouldPurge || c.Archive != aid1 || c.LastName != "example.test" || c.Snapshots != 2 || c.HeldSince == nil ||
		*c.HeldSince != "2026-11-05T15:05:00Z" || c.PurgeDue == nil || *c.PurgeDue != "2026-12-05T15:05:00Z" {
		t.Errorf("dry run %+v", c)
	}
	g.intact()
	if len(ledger(t, g.p)) != 0 {
		t.Error("the dry run wrote the ledger")
	}
}

// Each guard refuses on its own, in the dry run and in the purge, and the
// refused purge deletes nothing and writes no ledger line.
func TestPurgeGuardsRefuse(t *testing.T) {
	cases := []struct {
		name  string
		guard string
		set   func(g *purgeRig, req *PurgeRequest)
	}{
		{"not held", GuardHeld, func(g *purgeRig, _ *PurgeRequest) {
			setMeta(g, func(m *index.Meta) { m.State, m.HeldReason = StateActive, "" })
		}},
		{"hold period not over", GuardHeld, func(g *purgeRig, _ *PurgeRequest) {
			setMeta(g, func(m *index.Meta) { m.HeldSince = purgeNow.Add(-29 * 24 * time.Hour).Unix() })
		}},
		{"owner changed", GuardHeld, func(g *purgeRig, _ *PurgeRequest) {
			setMeta(g, func(m *index.Meta) { m.HeldReason = HeldOwnerChanged })
		}},
		{"retired with content", GuardHeld, func(g *purgeRig, _ *PurgeRequest) { retire(g) }},
		{"listed with archiving on", GuardInventory, func(g *purgeRig, _ *PurgeRequest) {
			g.inv.Subscriptions = []inventory.Subscription{liveSub(guidA, "renamed.example.test", "9", "cust9")}
		}},
		{"live and switched off by no one", GuardInventory, func(g *purgeRig, _ *PurgeRequest) {
			g.inv.DomainsOff = []inventory.DomainOff{{GUID: guidA, Name: "example.test", OffBy: []string{}}}
		}},
		{"live domains not given", GuardInventory, func(g *purgeRig, _ *PurgeRequest) { g.inv.DomainsOff = nil }},
		{"named by a skipped entry", GuardInventory, func(g *purgeRig, _ *PurgeRequest) {
			g.inv.Skipped = []inventory.Skip{{Name: "example.test", Reason: "unreadable", Invalid: true, ID: "17", GUIDs: inventory.NewGUIDList([]string{guidA})}}
		}},
		{"a client's destination", GuardProvider, func(g *purgeRig, _ *PurgeRequest) {
			o := owner(g.t, g.p, aid1)
			o.DestinationOwner = config.OwnerClient
			if err := keys.RewriteOwner(g.p.Keys, o); err != nil {
				g.t.Fatal(err)
			}
		}},
		{"a Target that is not the provider's", GuardProvider, func(g *purgeRig, _ *PurgeRequest) {
			g.tweak = func(t *destination.Target) { t.Owner = config.OwnerClient }
		}},
		{"a guarded Target", GuardProvider, func(g *purgeRig, _ *PurgeRequest) {
			g.tweak = func(t *destination.Target) { t.Guarded = true }
		}},
		{"another repository", GuardRepoID, func(g *purgeRig, _ *PurgeRequest) { g.repos[aid1].id = strings.Repeat("e", 64) }},
		{"a directory outside <base>/_archive/<aid>", GuardRepoID, func(g *purgeRig, _ *PurgeRequest) {
			g.tweak = func(t *destination.Target) { t.Transport.Dir = t.Transport.Base + "/_archive/" + aid2 }
		}},
		{"a repository outside <base>/_archive/<aid>", GuardRepoID, func(g *purgeRig, _ *PurgeRequest) {
			g.tweak = func(t *destination.Target) { t.Repository = t.Base + "/" + aid1 }
		}},
		{"a snapshot after the hold began", GuardNoSnapshot, func(g *purgeRig, _ *PurgeRequest) {
			g.repos[aid1].listing.Snapshots[1].Time = t0.Add(-time.Hour)
		}},
		{"a snapshot that does not load", GuardNoSnapshot, func(g *purgeRig, _ *PurgeRequest) {
			g.repos[aid1].listing.LoadErrors = []string{"Ignoring snapshot dddddddd"}
		}},
		{"a live domain of the same name", GuardLiveMatches, func(g *purgeRig, _ *PurgeRequest) {
			g.inv.Subscriptions = []inventory.Subscription{liveSub(guidC, "example.test", "9", "cust9")}
		}},
		{"a live archived domain of the same account", GuardLiveMatches, func(g *purgeRig, _ *PurgeRequest) {
			g.inv.Subscriptions = []inventory.Subscription{liveSub(guidC, "other.example.test", "5", "cust1")}
		}},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			g := newPurgeRig(t)
			req := purgeReq(aid1)
			c.set(g, &req)
			d, err := PurgeDryRun(context.Background(), g.env(), aid1)
			if err != nil {
				t.Fatal(err)
			}
			for _, x := range d.Guards {
				if x.OK == (x.Guard == c.guard) && !(c.guard == GuardProvider && (x.Guard == GuardRepoID || x.Guard == GuardNoSnapshot)) {
					t.Errorf("guard %+v", x)
				}
				if !x.OK && x.Detail == "" {
					t.Errorf("guard %s failed without a detail", x.Guard)
				}
			}
			if d.WouldPurge {
				t.Error("the dry run would purge")
			}
			_, err = Purge(context.Background(), g.env(), req)
			var refused *PurgeRefused
			if !errors.As(err, &refused) || !strings.Contains(err.Error(), c.guard+": ") || !strings.Contains(err.Error(), "nothing was deleted") {
				t.Fatalf("purge: %v", err)
			}
			g.intact()
			if len(ledger(t, g.p)) != 0 {
				t.Errorf("a refused purge wrote the ledger: %+v", ledger(t, g.p))
			}
		})
	}
}

func setMeta(g *purgeRig, fn func(*index.Meta)) {
	g.t.Helper()
	if err := index.NewWriter(g.p.Index(aid1)).UpdateMeta(func(m *index.Meta) error { fn(m); return nil }); err != nil {
		g.t.Fatal(err)
	}
}

// retire makes aid1 an archive adoption retired into aid2 (its
// repository holds a content snapshot).
func retire(g *purgeRig) {
	g.t.Helper()
	o := owner(g.t, g.p, aid1)
	if err := o.Retire(t0.Add(-12*time.Hour), "admin", aid2); err != nil {
		g.t.Fatal(err)
	}
	if err := keys.RewriteOwner(g.p.Keys, o); err != nil {
		g.t.Fatal(err)
	}
	setMeta(g, func(m *index.Meta) { m.HeldReason = HeldRetired })
}

// A retired archive whose repository holds no mail is purged, although
// the domain it carried is live (another archive carries its binding);
// one whose repository cannot be read is not.
func TestPurgeOfARetiredArchive(t *testing.T) {
	g := newPurgeRig(t)
	retire(g)
	g.inv.Subscriptions = []inventory.Subscription{liveSub(guidA, "renamed.example.test", "9", "cust9")}
	g.repos[aid1].listing.Snapshots = g.repos[aid1].listing.Snapshots[:0]
	if _, err := Purge(context.Background(), g.env(), purgeReq(aid1)); err != nil {
		t.Fatal(err)
	}
	g2 := newPurgeRig(t)
	retire(g2)
	delete(g2.repos, aid1)
	if _, err := Purge(context.Background(), g2.env(), purgeReq(aid1)); err == nil || !strings.Contains(err.Error(), "whether its repository holds mail cannot be read") {
		t.Errorf("unreadable: %v", err)
	}
}

// The name typed must be the archive's last domain name; --live-name-ok
// passes guard 6 only.
func TestPurgeTypedNameAndLiveNameOK(t *testing.T) {
	g := newPurgeRig(t)
	req := purgeReq(aid1)
	req.Confirm = "other.example.test"
	if _, err := Purge(context.Background(), g.env(), req); err == nil || !strings.Contains(err.Error(), "typed to confirm") {
		t.Errorf("wrong name: %v", err)
	}
	g.intact()
	g.inv.Subscriptions = []inventory.Subscription{liveSub(guidC, "example.test", "9", "cust9")}
	req = purgeReq(aid1)
	req.LiveNameOK = true
	res, err := Purge(context.Background(), g.env(), req)
	if err != nil {
		t.Fatal(err)
	}
	if !res.LiveNameOK || !res.Purged {
		t.Errorf("result %+v", res)
	}
}

// A purge of a local repository: every file of the archive's directory
// and the directory itself are deleted, nothing beside it; the
// repository's cache is removed; the key and owner file are kept under
// .purged; the index says purged; the ledger has the four steps.
func TestPurgeDeletesTheArchiveOnly(t *testing.T) {
	g := newPurgeRig(t)
	res, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	if err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(g.files(), " "); got != "_archive _archive/"+aid2+" _archive/"+aid2+"/data example.test" {
		t.Errorf("left at the destination: %s", got)
	}
	if res.Deleted != 7 || res.Snapshots != 2 || res.Resumed || res.By != "admin" || len(res.Kept) != 2 {
		t.Errorf("result %+v", res)
	}
	day := purgeNow.Format("20060102")
	for _, ext := range []string{".key", ".owner"} {
		if _, err := os.Stat(filepath.Join(keys.ArchiveDir(g.p.Keys), ".purged", aid1+"."+day+ext)); err != nil {
			t.Errorf("kept %s: %v", ext, err)
		}
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); !errors.Is(err, os.ErrNotExist) {
		t.Errorf("owner file still there: %v", err)
	}
	if m := meta(t, g.p, aid1); m.State != StatePurged {
		t.Errorf("meta %+v", m)
	}
	if _, err := os.Stat(filepath.Join(g.cache, strings.Repeat("c", 64))); !os.IsNotExist(err) {
		t.Errorf("the repository's cache is still there: %v", err)
	}
	var evs []string
	for _, e := range ledger(t, g.p) {
		evs = append(evs, e.Event)
	}
	if strings.Join(evs, " ") != "purge-start purge-delete purge-done" {
		t.Errorf("ledger %q", evs)
	}
	if _, err := Purge(context.Background(), g.env(), purgeReq(aid1)); err == nil || !strings.Contains(err.Error(), "purged already") {
		t.Errorf("a second purge: %v", err)
	}
	// The list leaves it out; Locate finds no archive for its domain.
	if _, found, err := Locate(g.p, guidA); err != nil || found {
		t.Errorf("Locate: %v %v", found, err)
	}
}

// A clock probe a stopped removal left in the archive's directory
// (clock.go) is Relical's own file: purge deletes it with the rest.
// A name that only looks like one is still refused.
func TestPurgeDeletesALeftClockProbe(t *testing.T) {
	g := newPurgeRig(t)
	if err := os.WriteFile(filepath.Join(g.dir, "clock-0123456789ab"), []byte("relical clock probe\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	res, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	if err != nil {
		t.Fatal(err)
	}
	if res.Deleted != 8 {
		t.Errorf("result %+v", res)
	}
	if _, err := os.Stat(g.dir); !os.IsNotExist(err) {
		t.Errorf("the archive's directory is still there: %v", err)
	}

	h := newPurgeRig(t)
	if err := os.WriteFile(filepath.Join(h.dir, "clock-0123456789AB"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if _, err := Purge(context.Background(), h.env(), purgeReq(aid1)); err == nil || !strings.Contains(err.Error(), "names Relical does not delete: clock-0123456789AB") {
		t.Errorf("err = %v", err)
	}
	h.intact()
}

// Over SFTP every batch goes through the destination's argv, which starts
// with -F /dev/null, and holds only the fixed commands with paths below
// <base>/_archive/<aid> made of validated names. The first delete batch
// removes keys/ and config.
func TestPurgeSFTPBatches(t *testing.T) {
	g := newPurgeRig(t)
	fake := testutil.NewFakeSftp(t)
	g.disk = fake.Root + "/"
	g.dest = config.Destination{
		Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
		ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
		SftpArgs:          "-p 23 -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		Owner:             config.OwnerProvider,
	}
	g.base = "relical"
	g.r = sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}
	lay(t, fake.Root+"/relical/_archive/"+aid1)
	g.dir = g.add(placed{aid: "a3333333333333333", guid: guidB, domain: "shop.example.test"})
	if err := index.NewWriter(g.p.Index("a3333333333333333")).UpdateMeta(func(m *index.Meta) error {
		m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, t0.Add(-12*time.Hour).Unix()
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	purgeBatchOps = 3
	defer func() { purgeBatchOps = 500 }()
	if _, err := Purge(context.Background(), g.env(), PurgeRequest{AID: "a3333333333333333", Confirm: "shop.example.test", Actor: "admin"}); err != nil {
		t.Fatal(err)
	}
	for _, argv := range fake.Argvs() {
		if len(argv) < 2 || argv[0] != "-F" || argv[1] != "/dev/null" {
			t.Errorf("argv %q", argv)
		}
	}
	batches := fake.Batches()
	if len(batches) < 3 {
		t.Fatalf("batches %q", batches)
	}
	dir := "relical/_archive/a3333333333333333"
	if want := "rm " + dir + "/keys/" + hex64('a', 1) + "\nrm " + dir + "/config\nrmdir " + dir + "/keys\n"; batches[1] != want {
		t.Errorf("first delete batch %q, want %q", batches[1], want)
	}
	line := regexp.MustCompile(`^(-ls -1a relical/_archive(/a3333333333333333(/(data(/[0-9a-f]{2})?|index|snapshots|keys|locks))?)?` +
		`|rm ` + dir + `/(config|(keys|index|snapshots|locks|data/[0-9a-f]{2})/[0-9a-f]{64})` +
		`|rmdir ` + dir + `(/(keys|data(/[0-9a-f]{2})?|index|snapshots|locks))?)$`)
	for _, b := range batches {
		for _, l := range strings.Split(strings.TrimSuffix(b, "\n"), "\n") {
			if !line.MatchString(l) {
				t.Errorf("batch line %q", l)
			}
		}
	}
	if !strings.HasPrefix(batches[0], "-ls -1a relical/_archive\n-ls -1a "+dir+"\n-ls -1a "+dir+"/data\n-ls -1a "+dir+"/data/00\n") ||
		strings.Count(batches[0], "\n") != 3+256+4 {
		t.Errorf("listing batch starts %q", batches[0][:200])
	}
	if _, err := os.Stat(fake.Root + "/" + dir); !os.IsNotExist(err) {
		t.Errorf("the archive's directory is still there: %v", err)
	}
	if _, err := os.Stat(fake.Root + "/relical/_archive/" + aid1 + "/config"); err != nil {
		t.Errorf("another archive was touched: %v", err)
	}
}

// A name that is not one of restic's is never deleted: before the first
// delete batch it stops the purge with nothing deleted.
func TestPurgeStopsOnANameItDoesNotDelete(t *testing.T) {
	for odd, file := range map[string]string{"data/00/notes.txt": "", "data/zz": "data/zz/" + hex64('b', 9), "extra": "",
		"keys/" + hex64('a', 1) + ".tmp": ""} {
		if file == "" {
			file = odd
		}
		t.Run(odd, func(t *testing.T) {
			g := newPurgeRig(t)
			p := filepath.Join(g.dir, file)
			os.MkdirAll(filepath.Dir(p), 0o700)
			if err := os.WriteFile(p, nil, 0o600); err != nil {
				t.Fatal(err)
			}
			_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
			if err == nil || !strings.Contains(err.Error(), "names Relical does not delete: "+odd) || !strings.Contains(err.Error(), "nothing was deleted") {
				t.Fatalf("err = %v", err)
			}
			g.intact()
			if a := events(t, g.p, EventPurgeAborted); len(a) != 1 || len(events(t, g.p, EventPurgeDelete)) != 0 {
				t.Errorf("ledger %+v", ledger(t, g.p))
			}
		})
	}
}

// A billing system switches the domain on again while the listing runs:
// the inventory loaded before the first delete batch lists it, so the
// purge stops with purge-aborted and nothing deleted. A live match that
// appears then stops it as well.
func TestPurgeReEnabledBeforeTheFirstDeleteStops(t *testing.T) {
	for name, inv := range map[string]inventory.Inventory{
		"listed again": {DomainsOff: []inventory.DomainOff{}, Subscriptions: []inventory.Subscription{liveSub(guidA, "example.test", "5", "cust1")}},
		"live match":   {DomainsOff: []inventory.DomainOff{}, Subscriptions: []inventory.Subscription{liveSub(guidC, "example.test", "9", "cust9")}},
		"unknown":      {Subscriptions: []inventory.Subscription{}},
	} {
		t.Run(name, func(t *testing.T) {
			g := newPurgeRig(t)
			g.load = []inventory.Inventory{inv}
			_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
			var refused *PurgeRefused
			if !errors.As(err, &refused) || !strings.Contains(err.Error(), "checked again before the first delete") || !strings.Contains(err.Error(), "nothing was deleted") {
				t.Fatalf("err = %v", err)
			}
			g.intact()
			var evs []string
			for _, e := range ledger(t, g.p) {
				evs = append(evs, e.Event)
			}
			if strings.Join(evs, " ") != "purge-start purge-aborted" {
				t.Errorf("ledger %q", evs)
			}
			if m := meta(t, g.p, aid1); m.State != StateHeld {
				t.Errorf("meta %+v", m)
			}
		})
	}
}

// A purge that stops after its first delete batch (the connection lost)
// is completed by the next call, which takes guards 4 and 5 from its
// purge-start line and checks no guard again, even though the domain is
// listed by then.
func TestPurgeInterruptedIsResumed(t *testing.T) {
	g := newPurgeRig(t)
	fake := testutil.NewFakeSftp(t)
	g.disk = fake.Root + "/"
	g.dest = config.Destination{
		Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
		ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
		SftpArgs:          "-p 23 -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		Owner:             config.OwnerProvider,
	}
	g.base = "relical"
	g.r = sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}
	const aid = "a3333333333333333"
	g.dir = g.add(placed{aid: aid, guid: guidB, domain: "shop.example.test"})
	if err := index.NewWriter(g.p.Index(aid)).UpdateMeta(func(m *index.Meta) error {
		m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, t0.Add(-12*time.Hour).Unix()
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	purgeBatchOps = 2
	defer func() { purgeBatchOps = 500 }()
	// The second batch (the first delete batch, after the listing) stops
	// after its first command, as a lost connection would.
	env := g.env()
	failing := sftpbatch.Runner{Bin: fake.Bin, Env: map[string]string{"FAKE_SFTP_FAIL_AFTER_BATCH": "2", "FAKE_SFTP_FAIL_AFTER": "1"}}
	for k, v := range fake.Env {
		failing.Env[k] = v
	}
	env.Files = failing
	req := PurgeRequest{AID: aid, Confirm: "shop.example.test", Actor: "admin"}
	_, err := Purge(context.Background(), env, req)
	if err == nil || !strings.Contains(err.Error(), "repeat archive-purge to complete it") {
		t.Fatalf("interrupted purge: %v", err)
	}
	if _, err := os.Stat(fake.Root + "/" + g.dir + "/keys/" + hex64('a', 1)); !os.IsNotExist(err) {
		t.Fatalf("the first delete did not run: %v", err)
	}
	if _, err := os.Stat(fake.Root + "/" + g.dir + "/config"); err != nil {
		t.Fatalf("the interruption fell after the config's removal: %v", err)
	}
	st := purgeOf(ledger(t, g.p), aid)
	if st.start == nil || !st.deleting || st.start.Detail[GuardRepoID] != "ok" || st.start.Detail[GuardNoSnapshot] != "ok" {
		t.Fatalf("ledger %+v", ledger(t, g.p))
	}
	// By now the domain is listed again and the repository cannot be
	// opened: neither stops the completion.
	g.inv = inventory.Inventory{DomainsOff: []inventory.DomainOff{}, Subscriptions: []inventory.Subscription{liveSub(guidB, "shop.example.test", "5", "cust1")}}
	g.repos[aid].calls = nil
	res, err := Purge(context.Background(), g.env(), PurgeRequest{AID: aid, Actor: "admin"})
	if err != nil {
		t.Fatal(err)
	}
	if !res.Resumed || res.Snapshots != 2 || res.LastName != "shop.example.test" {
		t.Errorf("result %+v", res)
	}
	if strings.Join(g.repos[aid].calls, ",") != "cat config,remove cache cccccccc,cat config" {
		t.Errorf("the resumed purge asked the repository %q (only whether its first delete took effect, the cache's removal and the verification are wanted)", g.repos[aid].calls)
	}
	if _, err := os.Stat(fake.Root + "/" + g.dir); !os.IsNotExist(err) {
		t.Errorf("the archive's directory is still there: %v", err)
	}
	if len(events(t, g.p, EventPurgeDone)) != 1 {
		t.Errorf("ledger %+v", ledger(t, g.p))
	}
}

// A purge that stopped after its key and owner file were moved to
// .purged is completed by the next call: its index and ledger.
func TestPurgeStoppedAfterTheKeysMovedIsCompleted(t *testing.T) {
	g := newPurgeRig(t)
	if err := AppendLedger(g.p, Entry{Event: EventPurgeStart, AID: aid1, Binding: guidA, By: "admin", Detail: map[string]string{
		"last_name": "example.test", "repo_id": strings.Repeat("c", 64), "path": g.dir, "endpoint": "local", GuardRepoID: "ok", GuardNoSnapshot: "ok", "snapshots": "2"}}, purgeNow); err != nil {
		t.Fatal(err)
	}
	if err := AppendLedger(g.p, Entry{Event: EventPurgeDelete, AID: aid1, Binding: guidA, By: "admin"}, purgeNow); err != nil {
		t.Fatal(err)
	}
	if err := os.RemoveAll(g.dir); err != nil {
		t.Fatal(err)
	}
	if err := keys.MovePurged(g.p.Keys, aid1, purgeNow); err != nil {
		t.Fatal(err)
	}
	res, err := Purge(context.Background(), g.env(), PurgeRequest{AID: aid1, Actor: "admin"})
	if err != nil {
		t.Fatal(err)
	}
	if !res.Resumed || len(res.Kept) != 2 || meta(t, g.p, aid1).State != StatePurged || len(events(t, g.p, EventPurgeDone)) != 1 {
		t.Errorf("result %+v, ledger %+v", res, ledger(t, g.p))
	}
}

// auto_purge off: --due purges nothing. On: at most five a day, and none
// of a day on which more than 10 % of all archives fell due; a purge its
// guards refuse is a note.
func TestPurgeDue(t *testing.T) {
	g := newPurgeRig(t)
	env := g.env()
	if out, err := PurgeDue(context.Background(), env); err != nil || len(out) != 0 {
		t.Fatalf("auto_purge off: %+v %v", out, err)
	}
	g.intact()
	// Twelve archives in all: aid1 and eight more held, each due on a day
	// of its own, two due on one day, and an active one.
	var aids []string
	for i := 0; i < 11; i++ {
		aid := "a" + strings.Repeat(string("3456789abcd"[i]), 16)
		g.add(placed{aid: aid, guid: "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c" + string("0123456789a"[i]) + "0", domain: "d" + string("0123456789a"[i]) + ".example.test",
			accountID: string("123456789"[i%9]) + "0", login: "c" + string("0123456789a"[i])})
		aids = append(aids, aid)
	}
	held := func(aid string, since time.Time) {
		if err := index.NewWriter(g.p.Index(aid)).UpdateMeta(func(m *index.Meta) error {
			m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, since.Unix()
			return nil
		}); err != nil {
			t.Fatal(err)
		}
	}
	for i, aid := range aids[:8] {
		held(aid, t0.Add(-time.Duration(i+2)*24*time.Hour))
	}
	held(aids[8], t0.Add(-20*24*time.Hour))
	held(aids[9], t0.Add(-20*24*time.Hour+time.Hour))
	// aid1 is due too, on its own day (held 12 hours before t0); aids[10]
	// stays active. The domain of aids[0] is live and off by no one.
	g.inv.DomainsOff = []inventory.DomainOff{{GUID: "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c00", Name: "d0.example.test", OffBy: []string{}}}
	env = g.env()
	env.AutoPurge = true
	out, err := PurgeDue(context.Background(), env)
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]PurgeOutcome{}
	purged := 0
	for _, o := range out {
		got[o.Archive] = o
		if o.Purged {
			purged++
		}
		if o.Error != "" {
			t.Errorf("%s: %s", o.Archive, o.Error)
		}
	}
	if purged != AutoPurgePerDay {
		t.Errorf("%d purged, want %d: %+v", purged, AutoPurgePerDay, out)
	}
	if o := got[aids[0]]; o.Purged || !strings.Contains(o.Note, GuardInventory) {
		t.Errorf("refused by its guard: %+v", o)
	}
	for _, aid := range aids[8:10] {
		if o := got[aid]; o.Purged || !strings.Contains(o.Note, "2 of 12 archives fell due on") {
			t.Errorf("a day with two of twelve: %+v", o)
		}
	}
	if _, ok := got[aids[10]]; ok {
		t.Errorf("the active archive was considered")
	}
	limited := 0
	for _, o := range out {
		if strings.Contains(o.Note, "at most 5 archives a day") {
			limited++
		}
	}
	if limited != 3 {
		t.Errorf("%d held back by the daily limit, want 3: %+v", limited, out)
	}
	for _, e := range events(t, g.p, EventPurgeDone) {
		if e.By != AutoPurgeActor {
			t.Errorf("purge-done by %q", e.By)
		}
	}
	// The same day again: the limit is used up.
	out, err = PurgeDue(context.Background(), env)
	if err != nil {
		t.Fatal(err)
	}
	for _, o := range out {
		if o.Purged {
			t.Errorf("a sixth purge the same day: %+v", o)
		}
	}
}

// stopPurge writes the ledger of a purge of aid1 that stopped after its
// purge-delete line, its repository at path on the rig's (local)
// destination.
func stopPurge(g *purgeRig, path string) { stopPurgeWith(g, path, nil) }

// stopPurgeWith is stopPurge with its purge-start's detail changed by
// edit.
func stopPurgeWith(g *purgeRig, path string, edit func(map[string]string)) {
	g.t.Helper()
	d := map[string]string{"last_name": "example.test", "repo_id": strings.Repeat("c", 64), "path": path, "endpoint": "local",
		GuardRepoID: "ok", GuardNoSnapshot: "ok", "snapshots": "2", "stored_bytes": "0", "live_name_ok": "false"}
	if edit != nil {
		edit(d)
	}
	if err := AppendLedger(g.p, Entry{Event: EventPurgeStart, AID: aid1, Binding: guidA, By: "admin", Detail: d}, purgeNow); err != nil {
		g.t.Fatal(err)
	}
	if err := AppendLedger(g.p, Entry{Event: EventPurgeDelete, AID: aid1, Binding: guidA, By: "admin"}, purgeNow); err != nil {
		g.t.Fatal(err)
	}
}

func eventNames(t *testing.T, p Paths) string {
	t.Helper()
	var evs []string
	for _, e := range ledger(t, p) {
		evs = append(evs, e.Event)
	}
	return strings.Join(evs, " ")
}

// refusedFiles runs listings with r (blind: every listing comes back
// empty, as a failing -ls leaves it) and fails every other batch before
// any of its commands runs, as a refused connection does.
type refusedFiles struct {
	r     sftpbatch.Runner
	blind bool
}

func (f refusedFiles) Run(context.Context, *sftpbatch.Batch) ([]string, error) {
	return nil, errors.New("sftp: exit status 255: connect to host: Connection refused")
}

func (f refusedFiles) Lists(ctx context.Context, b *sftpbatch.Batch) (map[string][]string, error) {
	got, err := f.r.Lists(ctx, b)
	if err == nil && f.blind {
		for d := range got {
			got[d] = []string{}
		}
	}
	return got, err
}

// A purge whose first delete batch never ran deleted nothing, and the
// archive stays usable: such a purge is never completed. A batch that
// fails at once ends the purge there; one stopped by a kill after
// purge-delete keeps the archive held (Evaluate leaves it alone, and
// archive-adopt refuses it), and the next archive-purge, by hand or by
// auto-purge, finds the repository still opening with its keys and
// config listed, ends the purge with purge-aborted and deletes nothing,
// whatever happened to the archive meanwhile.
func TestPurgeWhoseFirstDeleteNeverRanIsNeverCompleted(t *testing.T) {
	t.Run("the batch fails", func(t *testing.T) {
		g := newPurgeRig(t)
		env := g.env()
		env.Files = refusedFiles{r: g.r}
		_, err := Purge(context.Background(), env, purgeReq(aid1))
		if err == nil || !strings.Contains(err.Error(), "nothing was deleted") || strings.Contains(err.Error(), "can no longer be opened") {
			t.Fatalf("err = %v", err)
		}
		g.intact()
		if got := eventNames(t, g.p); got != "purge-start purge-delete purge-aborted" {
			t.Errorf("ledger %q", got)
		}
	})
	t.Run("listed again", func(t *testing.T) {
		g := newPurgeRig(t)
		stopPurge(g, g.dir)
		ev := evaluate(t, g.p, invJSON([]map[string]any{sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"))}), purgeNow)
		for _, o := range ev.Outcomes {
			if o.AID == aid1 && (o.Changed || o.Transition || !strings.Contains(o.Note, "unfinished purge")) {
				t.Errorf("Evaluate during an unfinished purge: %+v", o)
			}
		}
		if m := meta(t, g.p, aid1); m.State != StateHeld {
			t.Fatalf("meta %+v", m)
		}
		// However it came about: the archive active again, with a content
		// snapshot written after its hold began.
		setMeta(g, func(m *index.Meta) { m.State, m.HeldReason = StateActive, "" })
		g.repos[aid1].listing.Snapshots = append(g.repos[aid1].listing.Snapshots,
			restic.Snapshot{ID: hex64('d', 7), Time: purgeNow.Add(-time.Hour), Tags: []string{"aid:" + aid1, "kind:content"}})
		g.inv.Subscriptions = []inventory.Subscription{liveSub(guidA, "example.test", "5", "cust1")}
		req := purgeReq(aid1)
		req.Confirm = "other.example.test"
		_, err := Purge(context.Background(), g.env(), req)
		var refused *PurgeRefused
		if !errors.As(err, &refused) || !strings.Contains(err.Error(), "nothing was deleted") {
			t.Fatalf("err = %v", err)
		}
		g.intact()
		if got := eventNames(t, g.p); got != "purge-start purge-delete purge-aborted" {
			t.Errorf("ledger %q", got)
		}
		_, err = Purge(context.Background(), g.env(), purgeReq(aid1))
		if !errors.As(err, &refused) || !strings.Contains(err.Error(), GuardHeld+": ") || !strings.Contains(err.Error(), GuardNoSnapshot+": ") {
			t.Fatalf("a new purge: %v", err)
		}
		g.intact()
	})
	t.Run("auto-purge", func(t *testing.T) {
		g := newPurgeRig(t)
		stopPurge(g, g.dir)
		setMeta(g, func(m *index.Meta) { m.State, m.HeldReason = StateActive, "" })
		env := g.env()
		env.AutoPurge = true
		out, err := PurgeDue(context.Background(), env)
		if err != nil {
			t.Fatal(err)
		}
		if len(out) != 1 || out[0].Purged || out[0].Error != "" || !strings.Contains(out[0].Note, "nothing was deleted") {
			t.Errorf("outcomes %+v", out)
		}
		g.intact()
		if st := purgeOf(ledger(t, g.p), aid1); st.start != nil || st.deleting {
			t.Errorf("the purge is still open: %+v", ledger(t, g.p))
		}
	})
	t.Run("adopted", func(t *testing.T) {
		g := newPurgeRig(t)
		stopPurge(g, g.dir)
		_, err := Adopt(context.Background(), adoptEnv(g.p, adoptInv(guidC, "5", "cust1"), nil), adoptReq(aid1))
		if err == nil || !strings.Contains(err.Error(), "unfinished purge") {
			t.Fatalf("adopt: %v", err)
		}
		if m := meta(t, g.p, aid1); m.State != StateHeld || owner(t, g.p, aid1).Binding != guidA {
			t.Errorf("meta %+v", m)
		}
	})
}

// A resumed purge whose listing does not show the archive's directory
// completes only once a listing that cannot fail silently shows the
// directory gone: an empty listing of <base>/_archive is no proof.
func TestPurgeResumedNeedsTheDirectoryKnownGone(t *testing.T) {
	g := newPurgeRig(t)
	stopPurge(g, g.dir)
	// The first delete batch ran: keys/ and config are gone.
	if err := os.RemoveAll(filepath.Join(g.dir, "keys")); err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(filepath.Join(g.dir, "config")); err != nil {
		t.Fatal(err)
	}
	env := g.env()
	env.Files = refusedFiles{r: g.r, blind: true}
	if _, err := Purge(context.Background(), env, purgeReq(aid1)); err == nil {
		t.Fatal("a resume with an empty listing completed")
	}
	if _, err := os.Stat(filepath.Join(g.dir, "data", "00", hex64('b', 2))); err != nil {
		t.Errorf("a pack is gone: %v", err)
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); err != nil || len(events(t, g.p, EventPurgeDone)) != 0 {
		t.Fatalf("the purge was completed: %v %+v", err, ledger(t, g.p))
	}
	if _, err := Purge(context.Background(), g.env(), purgeReq(aid1)); err != nil {
		t.Fatal(err)
	}
	if got := strings.Join(g.files(), " "); got != "_archive _archive/"+aid2+" _archive/"+aid2+"/data example.test" {
		t.Errorf("left at the destination: %s", got)
	}
	// A directory that is truly gone (its owner file still in place).
	g2 := newPurgeRig(t)
	stopPurge(g2, g2.dir)
	if err := os.RemoveAll(g2.dir); err != nil {
		t.Fatal(err)
	}
	if res, err := Purge(context.Background(), g2.env(), purgeReq(aid1)); err != nil || !res.Resumed || res.Deleted != 0 {
		t.Fatalf("%+v %v", res, err)
	}
}

// An archive that an adoption in progress names (the adopting archive,
// or one it retires) is never purged: the dry run shows guard 1 failed.
func TestPurgeRefusesAnArchiveOfAnOpenAdoption(t *testing.T) {
	for name, e := range map[string]Entry{
		"the adopting archive": {Event: EventAdoptStart, AID: aid1, Binding: guidC, By: "admin", Detail: map[string]string{"case": AdoptHeld}},
		"an archive it retires": {Event: EventAdoptStart, AID: aid2, Binding: guidB, AIDs: []string{aid1}, By: "admin",
			Detail: map[string]string{"case": AdoptHeld}},
	} {
		t.Run(name, func(t *testing.T) {
			g := newPurgeRig(t)
			if err := AppendLedger(g.p, e, purgeNow); err != nil {
				t.Fatal(err)
			}
			d, err := PurgeDryRun(context.Background(), g.env(), aid1)
			if err != nil {
				t.Fatal(err)
			}
			if d.WouldPurge || d.Guards[0].OK || !strings.Contains(d.Guards[0].Detail, "repeat archive-adopt") {
				t.Errorf("dry run %+v", d)
			}
			_, err = Purge(context.Background(), g.env(), purgeReq(aid1))
			var refused *PurgeRefused
			if !errors.As(err, &refused) || !strings.Contains(err.Error(), "repeat archive-adopt") {
				t.Fatalf("err = %v", err)
			}
			g.intact()
			if got := eventNames(t, g.p); got != "adopt-start" {
				t.Errorf("ledger %q", got)
			}
		})
	}
}

// A repository that still answers after every file was deleted keeps
// its key and owner file where they are, and the purge is not done.
func TestPurgeKeepsTheKeyWhileTheRepositoryAnswers(t *testing.T) {
	g := newPurgeRig(t)
	g.repos[aid1].answers = true
	_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	if err == nil || !strings.Contains(err.Error(), "still answers") {
		t.Fatalf("err = %v", err)
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); err != nil {
		t.Errorf("the owner file moved: %v", err)
	}
	if _, err := Purge(context.Background(), g.env(), purgeReq(aid1)); err == nil {
		t.Error("the repeated purge completed")
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); err != nil || len(events(t, g.p, EventPurgeDone)) != 0 || meta(t, g.p, aid1).State != StateHeld {
		t.Errorf("the purge was completed: %v %+v", err, ledger(t, g.p))
	}
}

// A purge that stopped is completed only at the directory where it
// started.
func TestPurgeResumedAtAnotherDirectoryIsRefused(t *testing.T) {
	g := newPurgeRig(t)
	stopPurge(g, g.base+"/_archive/"+aid2)
	_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	if err == nil || !strings.Contains(err.Error(), "but its purge started at") {
		t.Fatalf("err = %v", err)
	}
	g.intact()
	if _, err := os.Stat(filepath.Join(g.base, "_archive", aid2, "data")); err != nil {
		t.Errorf("the other directory was touched: %v", err)
	}
}

// Guard 1 is checked again before the first delete batch on the index
// and owner file read again: an archive made active during the listing
// is not purged.
func TestPurgeRecheckReadsTheIndexAgain(t *testing.T) {
	g := newPurgeRig(t)
	env := g.env()
	load := env.Load
	env.Load = func(ctx context.Context) (inventory.Inventory, error) {
		setMeta(g, func(m *index.Meta) { m.State, m.HeldReason = StateActive, "" })
		return load(ctx)
	}
	_, err := Purge(context.Background(), env, purgeReq(aid1))
	var refused *PurgeRefused
	if !errors.As(err, &refused) || !strings.Contains(err.Error(), "checked again before the first delete") || !strings.Contains(err.Error(), GuardHeld+": ") {
		t.Fatalf("err = %v", err)
	}
	g.intact()
	if got := eventNames(t, g.p); got != "purge-start purge-aborted" {
		t.Errorf("ledger %q", got)
	}
}

// blindFiles runs listings with r but every listing comes back empty, as
// a failing -ls leaves it; every other batch runs with r.
type blindFiles struct{ r sftpbatch.Runner }

func (f blindFiles) Run(ctx context.Context, b *sftpbatch.Batch) ([]string, error) {
	return f.r.Run(ctx, b)
}

func (f blindFiles) Lists(ctx context.Context, b *sftpbatch.Batch) (map[string][]string, error) {
	return refusedFiles{r: f.r, blind: true}.Lists(ctx, b)
}

// firstBatchRan deletes, below the rig's archive directory, what the
// first delete batch deletes: keys/ and config.
func firstBatchRan(g *purgeRig) {
	g.t.Helper()
	if err := os.RemoveAll(filepath.Join(g.disk+g.dir, "keys")); err != nil {
		g.t.Fatal(err)
	}
	if err := os.Remove(filepath.Join(g.disk+g.dir, "config")); err != nil {
		g.t.Fatal(err)
	}
}

// notCompleted fails the test when the stopped purge of aid1 was
// completed or more of its repository deleted.
func notCompleted(g *purgeRig) {
	g.t.Helper()
	if _, err := os.Stat(filepath.Join(g.disk+g.dir, "data", "00", hex64('b', 2))); err != nil {
		g.t.Errorf("a pack is gone: %v", err)
	}
	if _, err := keys.ReadOwner(g.p.Keys, aid1); err != nil || len(events(g.t, g.p, EventPurgeDone)) != 0 || meta(g.t, g.p, aid1).State != StateHeld {
		g.t.Errorf("the purge was completed: %v %+v", err, ledger(g.t, g.p))
	}
}

// restic's "no repository" (exit 10) shows the first delete batch took
// effect only when the listing agrees: a listing that shows the config
// in place makes the answer wrong, and the stopped purge is not
// completed. When the listing shows the config gone, it is.
func TestPurgeResumedTrustsNoRepositoryOnlyWithTheListing(t *testing.T) {
	g := newPurgeRig(t)
	stopPurge(g, g.dir)
	g.repos[aid1].answer = exit(restic.ExitNoRepository)
	_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	var refused *PurgeRefused
	if err == nil || errors.As(err, &refused) || !strings.Contains(err.Error(), "is not known") {
		t.Fatalf("err = %v", err)
	}
	g.intact()
	if got := eventNames(t, g.p); got != "purge-start purge-delete" {
		t.Errorf("ledger %q", got)
	}
	notCompleted(g)
	// The config gone (the keys still listed): restic's answer agrees.
	g.repos[aid1].answer = nil
	if err := os.Remove(filepath.Join(g.dir, "config")); err != nil {
		t.Fatal(err)
	}
	if res, err := Purge(context.Background(), g.env(), purgeReq(aid1)); err != nil || !res.Resumed {
		t.Fatalf("%+v %v", res, err)
	}
}

// restic's "no key opens it" (exit 12) shows the first delete batch
// took effect only when the listing shows keys/ without a key.
func TestPurgeResumedTrustsNoKeyOnlyWithTheListing(t *testing.T) {
	g := newPurgeRig(t)
	stopPurge(g, g.dir)
	g.repos[aid1].answer = exit(restic.ExitWrongPassword)
	_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
	if err == nil || !strings.Contains(err.Error(), "is not known") {
		t.Fatalf("err = %v", err)
	}
	g.intact()
	notCompleted(g)
	if got := eventNames(t, g.p); got != "purge-start purge-delete" {
		t.Errorf("ledger %q", got)
	}
}

// A stopped purge is completed only on the server where it started: the
// purge-start line records the transport's user, host and port, and a
// destination changed meanwhile is refused, its files left alone.
func TestPurgeResumedOnAnotherServerIsRefused(t *testing.T) {
	g := newPurgeRig(t)
	fake := testutil.NewFakeSftp(t)
	g.disk = fake.Root + "/"
	dest := func(login, port string) config.Destination {
		return config.Destination{
			Repository:        "sftp:" + login + ":relical/{subscription}",
			ArchiveRepository: "sftp:" + login + ":relical/_archive/{archive}",
			SftpArgs:          "-p " + port + " -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
			Owner:             config.OwnerProvider,
		}
	}
	g.dest = dest("u000000-sub1@u000000-sub1.your-storagebox.example", "23")
	g.base = "relical"
	g.r = sftpbatch.Runner{Bin: fake.Bin, Env: fake.Env}
	const aid = "a3333333333333333"
	g.dir = g.add(placed{aid: aid, guid: guidB, domain: "shop.example.test"})
	if err := index.NewWriter(g.p.Index(aid)).UpdateMeta(func(m *index.Meta) error {
		m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, t0.Add(-12*time.Hour).Unix()
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	env := g.env()
	failing := sftpbatch.Runner{Bin: fake.Bin, Env: map[string]string{"FAKE_SFTP_FAIL_AFTER_BATCH": "2", "FAKE_SFTP_FAIL_AFTER": "1"}}
	for k, v := range fake.Env {
		failing.Env[k] = v
	}
	env.Files = failing
	if _, err := Purge(context.Background(), env, PurgeRequest{AID: aid, Confirm: "shop.example.test", Actor: "admin"}); err == nil {
		t.Fatal("the interrupted purge completed")
	}
	st := purgeOf(ledger(t, g.p), aid)
	if st.start == nil || !st.deleting || st.start.Detail["endpoint"] != "sftp u000000-sub1@u000000-sub1.your-storagebox.example port 23" {
		t.Fatalf("ledger %+v", ledger(t, g.p))
	}
	pack := fake.Root + "/" + g.dir + "/data/00/" + hex64('b', 2)
	for name, d := range map[string]config.Destination{
		"another host": dest("u000000-sub1@u000000-sub2.your-storagebox.example", "23"),
		"another user": dest("u000000-sub2@u000000-sub1.your-storagebox.example", "23"),
		"another port": dest("u000000-sub1@u000000-sub1.your-storagebox.example", "22"),
	} {
		g.dest = d
		_, err := Purge(context.Background(), g.env(), PurgeRequest{AID: aid, Actor: "admin"})
		if err == nil || !strings.Contains(err.Error(), "but its purge started on") {
			t.Fatalf("%s: err = %v", name, err)
		}
		if _, err := os.Stat(pack); err != nil {
			t.Fatalf("%s: a pack is gone: %v", name, err)
		}
		if len(events(t, g.p, EventPurgeDone)) != 0 {
			t.Fatalf("%s: ledger %+v", name, ledger(t, g.p))
		}
	}
	g.dest = dest("u000000-sub1@u000000-sub1.your-storagebox.example", "23")
	if res, err := Purge(context.Background(), g.env(), PurgeRequest{AID: aid, Actor: "admin"}); err != nil || !res.Resumed {
		t.Fatalf("%+v %v", res, err)
	}
}

// A stopped purge is completed only from a purge-start line that records
// guards 4 and 5 passed and the destination it started on, and only of
// an archive whose owner file names the provider's destination.
func TestPurgeResumedRefusals(t *testing.T) {
	for name, c := range map[string]struct {
		edit   func(map[string]string)
		client bool
		want   string
	}{
		"guard 4 not recorded":    {edit: func(d map[string]string) { delete(d, GuardRepoID) }, want: "does not record guards 4 and 5"},
		"guard 5 not passed":      {edit: func(d map[string]string) { d[GuardNoSnapshot] = "failed" }, want: "does not record guards 4 and 5"},
		"no destination recorded": {edit: func(d map[string]string) { delete(d, "endpoint") }, want: "but its purge started on"},
		"a client's destination":  {client: true, want: "which Relical never deletes"},
	} {
		t.Run(name, func(t *testing.T) {
			g := newPurgeRig(t)
			stopPurgeWith(g, g.dir, c.edit)
			firstBatchRan(g)
			if c.client {
				o := owner(t, g.p, aid1)
				o.DestinationOwner = config.OwnerClient
				if err := keys.RewriteOwner(g.p.Keys, o); err != nil {
					t.Fatal(err)
				}
			}
			_, err := Purge(context.Background(), g.env(), purgeReq(aid1))
			if err == nil || !strings.Contains(err.Error(), c.want) {
				t.Fatalf("err = %v", err)
			}
			notCompleted(g)
		})
	}
}

// The archive's repository id, last name or server changing during the
// listing stops the purge before its first delete batch.
func TestPurgeIdentityChangedDuringTheListingStops(t *testing.T) {
	for name, change := range map[string]func(g *purgeRig){
		"server": func(g *purgeRig) {
			g.tweak = func(t *destination.Target) {
				t.Transport.Kind = destination.TransportSFTP
				t.Transport.Args = []string{"-F", "/dev/null", "-b", "-", "-P", "23", "u000000-sub1@u000000-sub1.your-storagebox.example"}
			}
		},
		"repository id": func(g *purgeRig) { setMeta(g, func(m *index.Meta) { m.RepoID = strings.Repeat("e", 64) }) },
		"last name": func(g *purgeRig) {
			o := owner(g.t, g.p, aid1)
			o.DomainName = "other.example.test"
			if err := keys.RewriteOwner(g.p.Keys, o); err != nil {
				g.t.Fatal(err)
			}
		},
	} {
		t.Run(name, func(t *testing.T) {
			g := newPurgeRig(t)
			env := g.env()
			load := env.Load
			env.Load = func(ctx context.Context) (inventory.Inventory, error) {
				change(g)
				return load(ctx)
			}
			_, err := Purge(context.Background(), env, purgeReq(aid1))
			var refused *PurgeRefused
			if !errors.As(err, &refused) || !strings.Contains(err.Error(), "changed during the listing") {
				t.Fatalf("err = %v", err)
			}
			g.intact()
			if got := eventNames(t, g.p); got != "purge-start purge-aborted" {
				t.Errorf("ledger %q", got)
			}
		})
	}
}

// A resumed purge whose own listing does not show the archive's
// directory, while the listing of its parent does, is not completed.
func TestPurgeResumedRefusesADirectoryItsParentShows(t *testing.T) {
	g := newPurgeRig(t)
	stopPurge(g, g.dir)
	firstBatchRan(g)
	env := g.env()
	env.Files = blindFiles{r: g.r}
	_, err := Purge(context.Background(), env, purgeReq(aid1))
	if err == nil || !strings.Contains(err.Error(), "which the first listing did not show") {
		t.Fatalf("err = %v", err)
	}
	notCompleted(g)
}

// A purge that stopped inside the move of its key and owner file to
// .purged (the verification made before the move) is completed by the
// next call, which needs neither the key nor the repository: the key
// may be gone from its old name already.
func TestPurgeStoppedInsideTheKeysMoveIsCompleted(t *testing.T) {
	for name, gone := range map[string][]string{
		"key moved, owner file linked": {".key"},
		"both linked, neither removed": nil,
	} {
		t.Run(name, func(t *testing.T) {
			g := newPurgeRig(t)
			stopPurge(g, g.dir)
			if err := os.RemoveAll(g.dir); err != nil {
				t.Fatal(err)
			}
			ad := keys.ArchiveDir(g.p.Keys)
			pd := filepath.Join(ad, ".purged")
			if err := os.Mkdir(pd, 0o700); err != nil {
				t.Fatal(err)
			}
			date := purgeNow.UTC().Format("20060102")
			for _, ext := range []string{".key", ".owner"} {
				if err := os.Link(filepath.Join(ad, aid1+ext), filepath.Join(pd, aid1+"."+date+ext)); err != nil {
					t.Fatal(err)
				}
			}
			for _, ext := range gone {
				if err := os.Remove(filepath.Join(ad, aid1+ext)); err != nil {
					t.Fatal(err)
				}
			}
			env := g.env()
			repo := env.Repo
			env.Repo = func(o keys.Owner) (PurgeRepo, error) {
				if _, err := keys.ArchiveKeyPath(g.p.Keys, o.AID); err != nil {
					return nil, err
				}
				return repo(o)
			}
			res, err := Purge(context.Background(), env, PurgeRequest{AID: aid1, Actor: "admin"})
			if err != nil {
				t.Fatal(err)
			}
			if !res.Resumed || len(res.Kept) != 2 || meta(t, g.p, aid1).State != StatePurged || len(events(t, g.p, EventPurgeDone)) != 1 {
				t.Errorf("result %+v, ledger %+v", res, ledger(t, g.p))
			}
			for _, ext := range []string{".key", ".owner"} {
				if _, err := os.Lstat(filepath.Join(ad, aid1+ext)); !os.IsNotExist(err) {
					t.Errorf("%s still in place: %v", ext, err)
				}
			}
		})
	}
}
