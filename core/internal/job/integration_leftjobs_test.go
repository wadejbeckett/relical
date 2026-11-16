//go:build integration

package job

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// TestRealLeaverCopiesStayReadableAndUntouched proves with the real
// restic that a subscription listed for reads only (it left j1: features
// [], jobs [], left_jobs [j1], no archive) keeps every copy and that the
// copies stay readable. Its repository at j1's destination holds three
// j1 snapshots and its 0.3.0 repository two 0.3.0 snapshots. snapshots
// with --job j1 lists the three, and a file of the newest restores. Then
// forget --job j1 (Keep Last 1) and the 0.3.0 forget (Retention Last 1,
// on the inventory the 0.3.0 runs work on) run; they thin
// other.example.test, which j1 covers and the 0.3.0 scope holds, to one
// copy each, while every snapshot id in both of the leaver's
// repositories is the same before and after.
func TestRealLeaverCopiesStayReadableAndUntouched(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	// The 0.3.0 destination and j1's are separate repositories.
	base := t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: base + "/030/{subscription}", Prune: "local"}
	e.Cfg.Destinations["other"] = config.Destination{Repository: base + "/j1/{subscription}", Prune: "local"}
	e.Cfg.Jobs[0].Keep = config.Keep{Last: 1}
	e.Cfg.Retention = config.Retention{Last: 1}
	j1 := e.Cfg.Jobs[0]

	leaver := e.Inv.Subscriptions[0]
	leaver.Features = []string{}
	leaver.Jobs = []inventory.SubscriptionJob{}
	leaver.LeftJobs = []string{"j1"}
	other := e.Inv.Subscriptions[1]
	other.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	e.Inv.Subscriptions = []inventory.Subscription{leaver, other}

	src := t.TempDir()
	if err := os.WriteFile(filepath.Join(src, "index.html"), []byte("leaver copy\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	// open returns the runner of sub's repository in the run of j (nil:
	// a 0.3.0 run), making it.
	open := func(sub inventory.Subscription, j *config.Job) restic.Runner {
		t.Helper()
		e.Job = j
		r, err := e.openRepo(ctx, sub)
		if err != nil {
			t.Fatal(err)
		}
		return r
	}
	day := 0
	seed := func(r restic.Runner, n int, tags []string) {
		t.Helper()
		for i := 0; i < n; i++ {
			day++
			if _, err := r.Backup(ctx, []string{src}, tags, nil, "--time", fmt.Sprintf("2026-10-%02d 02:00:00", day)); err != nil {
				t.Fatal(err)
			}
		}
	}
	jobTags := []string{FilesTag, JobTagPrefix + "j1", JobTag}
	leaver030, leaverJ1 := open(leaver, nil), open(leaver, &j1)
	other030, otherJ1 := open(other, nil), open(other, &j1)
	seed(leaver030, 2, []string{FilesTag})
	seed(leaverJ1, 3, jobTags)
	seed(other030, 2, []string{FilesTag})
	seed(otherJ1, 2, jobTags)

	ids := func(r restic.Runner) string {
		t.Helper()
		snaps, err := r.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		var out []string
		for _, s := range snaps {
			out = append(out, s.ID)
		}
		sort.Strings(out)
		return strings.Join(out, " ")
	}
	before030, beforeJ1 := ids(leaver030), ids(leaverJ1)
	if n030, nJ1 := len(strings.Fields(before030)), len(strings.Fields(beforeJ1)); n030 != 2 || nJ1 != 3 {
		t.Fatalf("seeded %d 0.3.0 and %d j1 snapshots", n030, nJ1)
	}
	t.Logf("before: 0.3.0 repository: %s", before030)
	t.Logf("before: j1 repository: %s", beforeJ1)

	// snapshots --subscription example.test --job j1: found in the
	// inventory, read at j1's destination, the three copies.
	e.Job = &j1
	sub, err := e.Subscription("example.test")
	if err != nil {
		t.Fatal(err)
	}
	r, _, err := e.Runner(sub)
	if err != nil {
		t.Fatal(err)
	}
	snaps, err := e.Snapshots(ctx, r, "")
	if err != nil {
		t.Fatal(err)
	}
	if len(snaps) != 3 {
		t.Fatalf("snapshots --job j1: %d: %+v", len(snaps), snaps)
	}
	newest := snaps[0]
	for _, s := range snaps {
		if s.Time.After(newest.Time) {
			newest = s
		}
	}
	// A file of the newest copy restores.
	target := t.TempDir()
	if err := r.Restore(ctx, newest.ID, target, []string{filepath.Join(src, "index.html")}); err != nil {
		t.Fatal(err)
	}
	if b, err := os.ReadFile(filepath.Join(target, src, "index.html")); err != nil || string(b) != "leaver copy\n" {
		t.Fatalf("restored %q %v", b, err)
	}

	// forget --job j1 with Keep Last 1.
	e.Job = &j1
	rs := e.ForgetJob(ctx)
	if len(rs) != 1 || !rs[0].OK || rs[0].Subscription != "other.example.test" {
		t.Fatalf("forget --job j1: %+v", rs)
	}
	// The nightly 0.3.0 forget, Retention Last 1, on the 0.3.0 runs'
	// inventory, as relical forget --all runs it.
	e.Job = nil
	run030 := e
	run030.Inv = e.Inv.Without030JobOnly()
	rs = run030.ForgetAll(ctx, run030.Inv.Subscriptions)
	if len(rs) != 1 || !rs[0].OK || rs[0].Subscription != "other.example.test" {
		t.Fatalf("forget --all: %+v", rs)
	}

	// The forgets ran: other.example.test keeps one copy in each.
	if n := len(strings.Fields(ids(other030))); n != 1 {
		t.Errorf("other.example.test's 0.3.0 repository holds %d snapshots, want 1", n)
	}
	if n := len(strings.Fields(ids(otherJ1))); n != 1 {
		t.Errorf("other.example.test's j1 repository holds %d snapshots, want 1", n)
	}
	// The leaver's copies are all there.
	after030, afterJ1 := ids(leaver030), ids(leaverJ1)
	t.Logf("after: 0.3.0 repository: %s", after030)
	t.Logf("after: j1 repository: %s", afterJ1)
	if after030 != before030 {
		t.Errorf("0.3.0 repository changed:\nbefore %s\nafter  %s", before030, after030)
	}
	if afterJ1 != beforeJ1 {
		t.Errorf("j1 repository changed:\nbefore %s\nafter  %s", beforeJ1, afterJ1)
	}
}
