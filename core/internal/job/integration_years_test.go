//go:build integration

package job

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// TestRealYearsRow proves the years row of a job's Keep with the real
// restic, in one repository shared by 0.3.0 snapshots, j1, j2 and j1's
// copies made by another host, each with six copies half a year apart
// from March 2024 to September 2026. j1 keeping one a year for two years
// keeps exactly its two newest copies of this host, the September ones
// of 2026 and 2025, and touches nothing else. On a copy of the repository
// as it was, j1 keeping five years keeps the newest of each of its three
// years and then the oldest copy, March 2024, which restic keeps while a
// count is left.
func TestRealYearsRow(t *testing.T) {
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
	sub := &e.Inv.Subscriptions[0]
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}}
	e.Inv.Subscriptions = e.Inv.Subscriptions[:1]

	e.Job = nil
	run, err := e.openRepo(ctx, *sub)
	if err != nil {
		t.Fatal(err)
	}
	src := t.TempDir()
	if err := os.WriteFile(filepath.Join(src, "index.html"), []byte("x"), 0o644); err != nil {
		t.Fatal(err)
	}
	other := run
	other.Host = "other-host.example.test"
	kinds := []struct {
		name string
		r    restic.Runner
		tags []string
	}{
		{"0.3.0", run, []string{FilesTag}},
		{"j1", run, []string{FilesTag, "job:j1", JobTag}},
		{"j2", run, []string{FilesTag, "job:j2", JobTag}},
		{"j1 other host", other, []string{FilesTag, "job:j1", JobTag}},
	}
	dates := []string{"2024-03-01", "2024-09-01", "2025-03-01", "2025-09-01", "2026-03-01", "2026-09-01"}
	// made[kind][date] is the id restic gave the copy.
	made := map[string]map[string]string{}
	for i, k := range kinds {
		made[k.name] = map[string]string{}
		for _, d := range dates {
			day, err := time.ParseInLocation("2006-01-02", d, time.Local)
			if err != nil {
				t.Fatal(err)
			}
			at := day.Add(time.Hour + time.Duration(i)*time.Minute).Format("2006-01-02 15:04:05")
			s, err := k.r.Backup(ctx, []string{src}, k.tags, nil, "--time", at)
			if err != nil {
				t.Fatalf("%s %s: %v", k.name, at, err)
			}
			made[k.name][d] = s.SnapshotID
		}
	}

	// list is every snapshot of the repository by kind and local date,
	// read with restic snapshots, by full id.
	list := func(r restic.Runner) map[string]map[string]string {
		t.Helper()
		snaps, err := r.Snapshots(ctx, "")
		if err != nil {
			t.Fatal(err)
		}
		got := map[string]map[string]string{}
		for _, s := range snaps {
			kind := "0.3.0"
			for _, tag := range s.Tags {
				if strings.HasPrefix(tag, JobTagPrefix) {
					kind = strings.TrimPrefix(tag, JobTagPrefix)
				}
			}
			if s.Hostname != e.Cfg.ServerID {
				kind += " other host"
			}
			if got[kind] == nil {
				got[kind] = map[string]string{}
			}
			d := s.Time.Local().Format("2006-01-02")
			if prev, ok := got[kind][d]; ok {
				t.Fatalf("%s has two copies on %s: %s and %s", kind, d, prev, s.ID)
			}
			got[kind][d] = s.ID
		}
		return got
	}
	// want checks that kind holds exactly the copies made on dates, by id.
	want := func(step string, got map[string]map[string]string, kind string, dates []string) {
		t.Helper()
		w := map[string]string{}
		for _, d := range dates {
			w[d] = made[kind][d]
		}
		g := map[string]string{}
		for d, id := range got[kind] {
			g[d] = id
			if !strings.HasPrefix(id, made[kind][d]) || made[kind][d] == "" {
				t.Errorf("%s: %s on %s is %s, not the copy made then (%s)", step, kind, d, id, made[kind][d])
			}
		}
		gd, wd := sortedDates(g), sortedDates(w)
		if !reflect.DeepEqual(gd, wd) {
			t.Errorf("%s: %s keeps %v, want %v", step, kind, gd, wd)
		}
		t.Logf("%s: %s: %v", step, kind, g)
	}
	before := list(run)
	for _, k := range kinds {
		want("before", before, k.name, dates)
	}
	if n := len(before); n != len(kinds) {
		t.Fatalf("before: %d kinds %v", n, before)
	}

	// A copy of the repository as it is now, for the second Keep.
	fresh := t.TempDir()
	if out, err := exec.Command("cp", "-a", filepath.Join(repos, sub.Name), filepath.Join(fresh, sub.Name)).CombinedOutput(); err != nil {
		t.Fatalf("%s: %v", out, err)
	}

	j1 := e.Cfg.Jobs[0]
	j1.Keep = config.Keep{Yearly: 2}
	e.Job = &j1
	if rs := e.ForgetJob(ctx); len(rs) != 1 || !rs[0].OK || rs[0].Note != "" || rs[0].Error != "" {
		t.Fatalf("j1 Yearly 2: %+v", rs)
	}
	after := list(run)
	want("after j1 Yearly 2", after, "j1", []string{"2025-09-01", "2026-09-01"})
	for _, k := range []string{"0.3.0", "j2", "j1 other host"} {
		want("after j1 Yearly 2", after, k, dates)
	}
	if n := len(after); n != len(kinds) {
		t.Errorf("after j1 Yearly 2: %d kinds %v", n, after)
	}

	// Yearly 5 on the copy: three years have copies, so restic keeps the
	// newest of each and then the oldest copy of all while a count is
	// left.
	e.Cfg.Destinations["other"] = config.Destination{Repository: fresh + "/{subscription}", Prune: "local"}
	j1.Keep = config.Keep{Yearly: 5}
	if rs := e.ForgetJob(ctx); len(rs) != 1 || !rs[0].OK || rs[0].Note != "" || rs[0].Error != "" {
		t.Fatalf("j1 Yearly 5: %+v", rs)
	}
	freshRun, _, err := e.Runner(*sub)
	if err != nil {
		t.Fatal(err)
	}
	five := list(freshRun)
	want("after j1 Yearly 5", five, "j1", []string{"2024-03-01", "2024-09-01", "2025-09-01", "2026-09-01"})
	for _, k := range []string{"0.3.0", "j2", "j1 other host"} {
		want("after j1 Yearly 5", five, k, dates)
	}

	e.Job = nil
	if r := e.Check(ctx, *sub, ""); !r.OK {
		t.Fatalf("check: %+v", r)
	}
	e.Cfg.Destinations["d"] = config.Destination{Repository: fresh + "/{subscription}", Prune: "local"}
	if r := e.Check(ctx, *sub, ""); !r.OK {
		t.Fatalf("check of the copy: %+v", r)
	}
}

func sortedDates(m map[string]string) []string {
	out := make([]string, 0, len(m))
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}
