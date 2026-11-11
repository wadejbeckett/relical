//go:build integration

package restore

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
)

// TestRealRestoreByJob writes, with the real restic, four copies of a
// webspace into one repository (the 0.3.0 run's destination and the
// jobs' are the same): a 0.3.0 copy, one of job j1, a second 0.3.0 copy
// and one of job j2, each with its own index.html. A restore --job j1
// restores j1's copy, though two newer copies exist; a restore without a
// job restores the newest 0.3.0 copy, not j2's newer one; the listing of
// each sees only its own copies.
func TestRealRestoreByJob(t *testing.T) {
	bin := os.Getenv("RELICAL_RESTIC")
	if bin == "" {
		t.Skip("RELICAL_RESTIC not set (run make tools, then make integration)")
	}
	ctx := context.Background()
	e, _, _ := webSetup(t)
	e.Cfg.ResticBin = bin
	e.ExtraEnv = nil
	repo := t.TempDir()
	e.Cfg.Destinations["d"] = config.Destination{Repository: repo + "/{subscription}", Prune: "local"}
	e.Cfg.Jobs = []config.Job{
		{ID: "j1", Name: "Website backup", Sources: []string{"files"}, LeaveOutLogs: true, Destination: "d"},
		{ID: "j2", Name: "Other", Sources: []string{"files"}, LeaveOutLogs: true, Destination: "d"},
	}
	sub := e.Inv.Subscriptions[0]
	index := filepath.Join(home(e), "httpdocs", "index.html")
	snaps := map[string]string{}
	for _, c := range []struct{ name, job string }{{"old1", ""}, {"j1", "j1"}, {"old2", ""}, {"j2", "j2"}} {
		if err := os.WriteFile(index, []byte(c.name+"\n"), 0o640); err != nil {
			t.Fatal(err)
		}
		run := e
		if c.job != "" {
			j, _ := e.Cfg.Job(c.job)
			run.Job = &j
		}
		rs := run.BackupSubscription(ctx, sub, job.FilesTag)
		if len(rs) != 1 || !rs[0].OK || rs[0].Snapshot == "" {
			t.Fatalf("%s: %+v", c.name, rs)
		}
		snaps[c.name] = rs[0].Snapshot
	}
	os.Remove(index)

	j1 := e
	jc, _ := e.Cfg.Job("j1")
	j1.Job = &jc
	for _, c := range []struct {
		env  job.Env
		want string
		list string
	}{{j1, "j1", "j1"}, {e, "old2", "old1,old2"}} {
		r, _, err := c.env.Runner(sub)
		if err != nil {
			t.Fatal(err)
		}
		list, err := c.env.Snapshots(ctx, r, job.FilesTag)
		if err != nil {
			t.Fatal(err)
		}
		var names []string
		for _, s := range list {
			for n, id := range snaps {
				if s.ID == id {
					names = append(names, n)
				}
			}
		}
		if strings.Join(names, ",") != c.list {
			t.Errorf("listed %v, want %s", names, c.list)
		}
		res, err := RunFiles(ctx, c.env, FilesRequest{Subscription: sub.Name, Snapshot: "latest", Path: "httpdocs"})
		if err != nil {
			t.Fatal(err)
		}
		if res.Snapshot != snaps[c.want] {
			t.Errorf("restored %s, want %s (%s)", res.Snapshot, snaps[c.want], c.want)
		}
		b, err := os.ReadFile(filepath.Join(res.RestoredTo, "httpdocs", "index.html"))
		if err != nil || string(b) != c.want+"\n" {
			t.Errorf("restored index.html %q %v, want %s", b, err, c.want)
		}
		// A copy outside the run's own is not found by its id.
		other := snaps["old1"]
		if c.env.Job == nil {
			other = snaps["j2"]
		}
		if _, err := RunFiles(ctx, c.env, FilesRequest{Subscription: sub.Name, Snapshot: other[:8]}); err == nil || !strings.Contains(err.Error(), "not found") {
			t.Errorf("%s: %v", other[:8], err)
		}
	}
}
