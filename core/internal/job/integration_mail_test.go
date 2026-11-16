//go:build integration

package job

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// TestRealJobMailIsKeptApart proves with the real restic, in one
// repository shared by the 0.3.0 mail backup and the mail of jobs j1 and
// j2, that each forget thins only its own mail snapshots: forget --job j1
// leaves the 0.3.0 snapshots and j2's, the 0.3.0 forget --all leaves
// both jobs', and forget --job j2 leaves the others. The snapshots are
// made by BackupMail itself, three rounds of each kind, and sorted by
// their exact tag sets. Then, with a healthy email archive for
// example.test, the 0.3.0 mail backup leaves that domain to its archive
// while j1's mail backs up every mailbox of both mail domains.
//
// It also pins which parent restic takes. A job's mail takes its own
// last mail snapshot. The 0.3.0 mail backup asks for a parent tagged
// mail, and restic takes any snapshot carrying at least that tag, so
// in a repository a job also writes to, its parent is the newest mail
// snapshot there, a job's included. That stores nothing differently
// (a parent only spares restic re-reading files whose metadata is
// unchanged; prune keeps every blob a snapshot holds), but the 0.3.0
// run's new and changed file counts are measured against that copy.
func TestRealJobMailIsKeptApart(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repos := t.TempDir()
	for _, d := range []string{"d", "other"} {
		e.Cfg.Destinations[d] = config.Destination{Repository: repos + "/{subscription}", Prune: "local"}
	}
	keepLast := config.Keep{Last: 1}
	e.Cfg.Jobs[0].Sources, e.Cfg.Jobs[1].Sources = []string{"mail"}, []string{"mail"}
	e.Cfg.Jobs[0].Keep, e.Cfg.Jobs[1].Keep = keepLast, keepLast
	e.Cfg.Retention = config.Retention{Last: 1}
	sub := e.Inv.Subscriptions[0]
	sub.Features = []string{"mail"}
	sub.MailDomains = []string{"example.test", "shop.example.test"}
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}}
	e.Inv.Subscriptions = []inventory.Subscription{sub}
	root := mailRoot(e)
	alice := filepath.Join(root, "example.test", "alice", "Maildir")
	bob := filepath.Join(root, "example.test", "bob", "Maildir")
	if err := os.WriteFile(filepath.Join(alice, "cur", "1.host:2,S"), []byte("Subject: one\n\nx\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	j1, j2 := e.Cfg.Jobs[0], e.Cfg.Jobs[1]

	made := map[string][]string{}
	backup := func(step string, j *config.Job) {
		t.Helper()
		e.Job = j
		r := e.BackupMail(ctx, sub)
		if !r.OK || r.Snapshot == "" || r.Note != "" || r.Mailboxes != 2 {
			t.Fatalf("%s: %+v", step, r)
		}
		made[step] = append(made[step], r.Snapshot)
	}
	for round := 1; round <= 3; round++ {
		backup("0.3.0", nil)
		backup("j1", &j1)
		backup("j2", &j2)
	}

	e.Job = nil
	run, err := e.openRepo(ctx, sub)
	if err != nil {
		t.Fatal(err)
	}
	kinds := map[string][]string{
		"0.3.0": {"mail"},
		"j1":    {"job:j1", "mail", "relical-job"},
		"j2":    {"job:j2", "mail", "relical-job"},
	}
	// ids lists the repository's snapshots by kind, each kind's ids
	// sorted; a snapshot of any other tag set, other paths or another
	// host fails the test.
	ids := func(step string) map[string][]string {
		t.Helper()
		snaps, err := run.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		out := map[string][]string{}
		for _, s := range snaps {
			tags := append([]string{}, s.Tags...)
			sort.Strings(tags)
			kind := ""
			for k, want := range kinds {
				if reflect.DeepEqual(tags, want) {
					kind = k
				}
			}
			if kind == "" {
				t.Fatalf("%s: snapshot %s has the tags %v", step, s.ID, s.Tags)
			}
			paths := append([]string{}, s.Paths...)
			sort.Strings(paths)
			if !reflect.DeepEqual(paths, []string{alice, bob}) || s.Hostname != e.Cfg.ServerID {
				t.Errorf("%s: snapshot %s: paths %v host %s", step, s.ID, s.Paths, s.Hostname)
			}
			out[kind] = append(out[kind], s.ID)
		}
		for k := range out {
			sort.Strings(out[k])
		}
		t.Logf("%s: 0.3.0 %v; j1 %v; j2 %v", step, out["0.3.0"], out["j1"], out["j2"])
		return out
	}
	newest := func(kind string) string {
		t.Helper()
		snaps, err := run.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		var id string
		var at = snaps[0].Time
		first := true
		for _, s := range snaps {
			tags := append([]string{}, s.Tags...)
			sort.Strings(tags)
			if reflect.DeepEqual(tags, kinds[kind]) && (first || s.Time.After(at)) {
				id, at, first = s.ID, s.Time, false
			}
		}
		return id
	}
	same := func(step, kind string, got, want []string) {
		t.Helper()
		if !reflect.DeepEqual(got, want) {
			t.Errorf("%s: %s is %v, want %v", step, kind, got, want)
		}
	}

	// The parent of each snapshot, as restic recorded it.
	parents := map[string]string{}
	cmd := exec.Command(bin, "snapshots", "--json")
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "RESTIC_REPOSITORY=" + run.Repository,
		"RESTIC_PASSWORD_FILE=" + run.PasswordFile, "RESTIC_CACHE_DIR=" + run.CacheDir}
	out, err := cmd.Output()
	if err != nil {
		t.Fatalf("restic snapshots: %v", err)
	}
	var raw []struct {
		ID     string `json:"id"`
		Parent string `json:"parent"`
	}
	if err := json.Unmarshal(out, &raw); err != nil {
		t.Fatal(err)
	}
	for _, s := range raw {
		parents[s.ID] = s.Parent
	}
	for round := 0; round < 3; round++ {
		// A job's parent is its own previous mail snapshot (none in the
		// first round, though the 0.3.0 snapshot of that round exists).
		// The 0.3.0 parent is the newest mail snapshot before it: j2's
		// of the round before.
		want := map[string]string{"0.3.0": "", "j1": "", "j2": ""}
		if round > 0 {
			want = map[string]string{"0.3.0": made["j2"][round-1], "j1": made["j1"][round-1], "j2": made["j2"][round-1]}
		}
		for kind, parent := range want {
			id := made[kind][round]
			if got, ok := parents[id]; !ok || got != parent {
				t.Errorf("round %d: the %s snapshot %s has the parent %q, want %q", round+1, kind, id, got, parent)
			}
		}
	}
	t.Logf("made: 0.3.0 %v; j1 %v; j2 %v", made["0.3.0"], made["j1"], made["j2"])

	before := ids("before")
	for k := range kinds {
		if len(before[k]) != 3 {
			t.Fatalf("before: %s has %d snapshots, want 3", k, len(before[k]))
		}
	}
	forgetJob := func(step string, j *config.Job) {
		t.Helper()
		e.Job = j
		if rs := e.ForgetJob(ctx); len(rs) != 1 || !rs[0].OK || rs[0].Note != "" {
			t.Fatalf("%s: %+v", step, rs)
		}
	}

	// forget --job j1 thins only j1's mail.
	j1Newest := newest("j1")
	forgetJob("forget --job j1", &j1)
	got := ids("after forget --job j1")
	same("after forget --job j1", "0.3.0", got["0.3.0"], before["0.3.0"])
	same("after forget --job j1", "j1", got["j1"], []string{j1Newest})
	same("after forget --job j1", "j2", got["j2"], before["j2"])

	// The 0.3.0 forget --all thins only the 0.3.0 mail.
	oldNewest := newest("0.3.0")
	e.Job = nil
	for _, r := range e.ForgetAll(ctx, e.Inv.Subscriptions) {
		if !r.OK {
			t.Fatalf("0.3.0 forget --all: %+v", r)
		}
	}
	got = ids("after the 0.3.0 forget --all")
	same("after the 0.3.0 forget --all", "0.3.0", got["0.3.0"], []string{oldNewest})
	same("after the 0.3.0 forget --all", "j1", got["j1"], []string{j1Newest})
	same("after the 0.3.0 forget --all", "j2", got["j2"], before["j2"])

	// forget --job j2 thins only j2's mail.
	j2Newest := newest("j2")
	forgetJob("forget --job j2", &j2)
	got = ids("after forget --job j2")
	same("after forget --job j2", "0.3.0", got["0.3.0"], []string{oldNewest})
	same("after forget --job j2", "j1", got["j1"], []string{j1Newest})
	same("after forget --job j2", "j2", got["j2"], []string{j2Newest})

	// The archive: the 0.3.0 mail backup leaves example.test to its
	// healthy archive; j1's mail backs it up with shop.example.test.
	a, _ := archivedSetup(t)
	placeSummary(t, a, "a3f9c2e17b4d5a608", skipGUIDA, copying())
	a.Cfg.ResticBin = bin
	a.ExtraEnv = nil
	archRepos := t.TempDir()
	for _, d := range []string{"d", "other"} {
		a.Cfg.Destinations[d] = config.Destination{Repository: archRepos + "/{subscription}", Prune: "local"}
	}
	a.Cfg.Jobs = []config.Job{{ID: "j1", Name: "Mail backup", Sources: []string{"mail"}, Covers: config.Covers{Kind: config.CoversServer},
		BackupType: config.BackupIncremental, Destination: "other", Keep: keepLast, Enabled: true}}
	asub := a.Inv.Subscriptions[0]
	asub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	a.Inv.Subscriptions[0] = asub
	a.Job = nil
	if r := a.BackupMail(ctx, asub); !r.OK || r.Note != "left to their email archive: example.test" || r.Mailboxes != 1 {
		t.Fatalf("0.3.0 with the archive: %+v", r)
	}
	aj := a.Cfg.Jobs[0]
	a.Job = &aj
	r := a.BackupMail(ctx, asub)
	if !r.OK || r.Note != "" || r.Mailboxes != 3 || r.Snapshot == "" {
		t.Fatalf("j1 with the archive: %+v", r)
	}
	arun, err := a.openRepo(ctx, asub)
	if err != nil {
		t.Fatal(err)
	}
	snaps, err := arun.Snapshots(ctx, "job:j1")
	if err != nil || len(snaps) != 1 {
		t.Fatalf("j1's snapshots: %+v %v", snaps, err)
	}
	aroot := mailRoot(a)
	wantPaths := []string{
		filepath.Join(aroot, "example.test", "alice", "Maildir"),
		filepath.Join(aroot, "example.test", "bob", "Maildir"),
		filepath.Join(aroot, "shop.example.test", "carol", "Maildir"),
	}
	paths := append([]string{}, snaps[0].Paths...)
	sort.Strings(paths)
	if !reflect.DeepEqual(paths, wantPaths) || !strings.HasPrefix(snaps[0].ID, r.Snapshot[:8]) {
		t.Errorf("j1's snapshot %s holds %v, want %v", snaps[0].ID, snaps[0].Paths, wantPaths)
	}

	e.Job = nil
	if r := e.Check(ctx, sub, ""); !r.OK {
		t.Fatalf("check: %+v", r)
	}
}
