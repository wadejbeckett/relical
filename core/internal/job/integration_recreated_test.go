//go:build integration

package job

import (
	"context"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// TestRealRecreatedSubscriptionIsRefused proves with the real restic
// that a subscription deleted and made again under the same name (a new
// panel id) is refused by a job's backup and forget: its earlier owner's
// snapshots, snapshot files, key and owner file stay exactly as they were
// and no lock is left, while the run goes on for the other subscription.
// The control forget under the old id shows the refusal is what kept the
// snapshots. Moving the key, the owner file and the repository aside does
// not let the job back the name up again where it has copied before.
func TestRealRecreatedSubscriptionIsRefused(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := jobEnv(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = map[string]string{"FAKE_LOG": filepath.Join(t.TempDir(), "log")}
	jobs := t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: t.TempDir() + "/{subscription}", Prune: "local"}
	e.Cfg.Destinations["other"] = config.Destination{Repository: jobs + "/{subscription}", Prune: "local"}
	e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
	e.Job.Sources = []string{"db"}
	e.Job.Keep = config.Keep{Last: 1}
	e.Inv.Subscriptions[0].ID = "17"
	e.Inv.Subscriptions[1].ID = "18"
	e.Inv.Subscriptions[1].Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	repo := filepath.Join(jobs, "example.test")
	keyFile := filepath.Join(e.Cfg.KeysDir, "example.test.key")
	idFile := filepath.Join(e.Cfg.KeysDir, "example.test.id")

	snapshotIDs := func(id string) []string {
		t.Helper()
		sub := mustSub(t, e, "example.test")
		sub.ID = id
		r, _, err := e.runnerWithKey(sub, keyFile)
		if err != nil {
			t.Fatal(err)
		}
		snaps, err := r.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		var ids []string
		for _, s := range snaps {
			ids = append(ids, s.ID)
		}
		sort.Strings(ids)
		return ids
	}
	dirNames := func(dir string) []string {
		t.Helper()
		entries, err := os.ReadDir(dir)
		if err != nil {
			t.Fatal(err)
		}
		var names []string
		for _, en := range entries {
			names = append(names, en.Name())
		}
		return names
	}
	read := func(p string) string {
		t.Helper()
		b, err := os.ReadFile(p)
		if err != nil {
			t.Fatal(err)
		}
		return string(b)
	}

	// (1) Three runs under id "17": three j1 snapshots of example.test.
	for i := 0; i < 3; i++ {
		rs := e.BackupJob(ctx)
		for _, r := range rs {
			if !r.OK || r.Snapshot == "" {
				t.Fatalf("run %d: %+v", i+1, r)
			}
		}
		if len(rs) != 2 {
			t.Fatalf("run %d: %+v", i+1, rs)
		}
		if err := e.Record(rs); err != nil {
			t.Fatal(err)
		}
	}
	// (2) What is stored for "17".
	ids := snapshotIDs("17")
	if len(ids) != 3 {
		t.Fatalf("step 1: %d snapshots of example.test, want 3: %q", len(ids), ids)
	}
	t.Logf("step 1: %d snapshots of example.test", len(ids))
	files := dirNames(filepath.Join(repo, "snapshots"))
	key, owner := read(keyFile), read(idFile)
	if owner != "17\n" {
		t.Fatalf("owner file %q", owner)
	}

	// (3) The name now belongs to a new subscription.
	e.Inv.Subscriptions[0].ID = "42"
	rs := e.BackupJob(ctx)
	if len(rs) != 2 {
		t.Fatalf("step 3 backup: %+v", rs)
	}
	for _, r := range rs {
		switch r.Subscription {
		case "example.test":
			if r.OK || !refusedAsRecreated(r.Error) {
				t.Errorf("step 3 backup: %+v", r)
			}
		case "other.example.test":
			if !r.OK || r.Snapshot == "" {
				t.Errorf("step 3 backup: %+v", r)
			}
		}
	}
	if err := e.Record(rs); err != nil {
		t.Fatal(err)
	}
	t.Logf("step 3: backup of example.test refused: %s", rs[0].Error)
	rs = e.ForgetJob(ctx)
	if len(rs) != 2 {
		t.Fatalf("step 3 forget: %+v", rs)
	}
	for _, r := range rs {
		switch r.Subscription {
		case "example.test":
			if r.OK || !refusedAsRecreated(r.Error) {
				t.Errorf("step 3 forget: %+v", r)
			}
		case "other.example.test":
			if !r.OK || r.Error != "" {
				t.Errorf("step 3 forget: %+v", r)
			}
		}
	}

	// (4) Nothing of the earlier owner's changed.
	if got := snapshotIDs("17"); !reflect.DeepEqual(got, ids) {
		t.Errorf("step 4: snapshots %q, were %q", got, ids)
	} else {
		t.Logf("step 4: %d snapshots of example.test, unchanged", len(got))
	}
	if got := dirNames(filepath.Join(repo, "snapshots")); !reflect.DeepEqual(got, files) {
		t.Errorf("step 4: snapshot files %q, were %q", got, files)
	}
	if locks := dirNames(filepath.Join(repo, "locks")); len(locks) != 0 {
		t.Errorf("step 4: locks left: %q", locks)
	}
	if k, o := read(keyFile), read(idFile); k != key || o != owner {
		t.Errorf("step 4: key or owner file changed (owner %q)", o)
	}

	// (5) Control: under "17" the same forget thins to one snapshot, so
	// the refusal is what kept the other two.
	e.Inv.Subscriptions[0].ID = "17"
	for _, r := range e.ForgetJob(ctx) {
		if !r.OK {
			t.Fatalf("step 5: %+v", r)
		}
	}
	if got := snapshotIDs("17"); len(got) != 1 {
		t.Errorf("step 5: %d snapshots after the control forget, want 1", len(got))
	} else {
		t.Logf("step 5: %d snapshot of example.test after the control forget under id \"17\"", len(got))
	}

	t.Run("moving the files aside does not make a new repository where the job has copied", func(t *testing.T) {
		// (6) The remedy the message names. jobs-copied.json is never
		// cleared and holds j1's copy of example.test at "other", so the
		// lost-repository guard refuses to make a repository there. The key
		// and the owner file "42" are written first, by ensureKey. Slice 8's
		// held item subscription-recreated changes this on purpose.
		aside := t.TempDir()
		for _, p := range []string{keyFile, idFile, repo} {
			if err := os.Rename(p, filepath.Join(aside, filepath.Base(p))); err != nil {
				t.Fatal(err)
			}
		}
		e.Inv.Subscriptions[0].ID = "42"
		rs := e.BackupJob(ctx)
		want := "the repository for example.test at other is missing although job j1 has copied there; nothing was created"
		if len(rs) != 2 || rs[0].Subscription != "example.test" || rs[0].OK || rs[0].Error != want {
			t.Fatalf("%+v", rs)
		}
		t.Logf("step 6: %s", rs[0].Error)
		if _, err := os.Stat(repo); !os.IsNotExist(err) {
			t.Errorf("a repository was made: %v", err)
		}
		if _, err := keys.Path(e.Cfg.KeysDir, "example.test"); err != nil {
			t.Errorf("no new key: %v", err)
		}
		if o := read(idFile); o != "42\n" {
			t.Errorf("owner file %q", o)
		}
		if rs[1].Subscription != "other.example.test" || !rs[1].OK {
			t.Errorf("other.example.test: %+v", rs[1])
		}
	})
}
