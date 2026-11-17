//go:build integration

package restore

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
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

// TestRealPanelConfigRestoreByJob makes, with the real restic and job
// j1's configuration phase, two configuration copies of example.test
// from a stand-in for Plesk's command that writes known bytes, then
// restores them through restore --unit panel-config --job j1: latest
// holds exactly the second call's bytes, the first by its id the first
// call's, each in a file of mode 0600.
func TestRealPanelConfigRestoreByJob(t *testing.T) {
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
	e.Cfg.Jobs = []config.Job{{ID: "j1", Name: "Plesk configuration", Sources: []string{job.PanelConfigTag}, Destination: "d"}}
	e.Inv.Subscriptions[0].Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	content := filepath.Join(t.TempDir(), "content")
	standIn := testutil.FakeCommand(t, "plesk", `out=
while [ $# -gt 0 ]; do [ "$1" = -output-file ] && out=$2; shift; done
cat "`+content+`" > "$out"`)
	e.Inv.Server.SubscriptionConfigCommand = []string{standIn, "bin", "pleskbackup", "--domains-name", "{subscription}", "-output-file", "{output}"}
	jc, _ := e.Cfg.Job("j1")
	e.Job = &jc

	calls := []string{"first call\x00\x01\xff configuration\n", "second call\x00\x02\xfe configuration\n"}
	var ids []string
	for _, c := range calls {
		if err := os.WriteFile(content, []byte(c), 0o600); err != nil {
			t.Fatal(err)
		}
		rs := e.BackupJob(ctx)
		if len(rs) != 1 || !rs[0].OK || rs[0].Unit != job.PanelConfigTag || rs[0].Snapshot == "" {
			t.Fatalf("%+v", rs)
		}
		ids = append(ids, rs[0].Snapshot)
	}
	for _, c := range []struct{ snapshot, want, id string }{{"latest", calls[1], ids[1]}, {ids[0][:8], calls[0], ids[0]}} {
		res, err := RunPanelConfig(ctx, e, PanelConfigRequest{Subscription: "example.test", Snapshot: c.snapshot})
		if err != nil {
			t.Fatal(err)
		}
		if res.Snapshot != c.id || !strings.HasSuffix(res.RestoredTo, "-"+c.id[:8]+".tar") {
			t.Errorf("%s: %+v", c.snapshot, res)
		}
		b, err := os.ReadFile(res.RestoredTo)
		if err != nil || string(b) != c.want || res.Bytes != int64(len(c.want)) {
			t.Errorf("%s: file holds %q (%d bytes) %v, want %q", c.snapshot, b, res.Bytes, err, c.want)
		}
		if fi, err := os.Stat(res.RestoredTo); err != nil || fi.Mode().Perm() != 0o600 {
			t.Errorf("%s: %v %v", c.snapshot, fi, err)
		}
	}
	// Without the job the subscription's configuration is refused.
	e.Job = nil
	if _, err := RunPanelConfig(ctx, e, PanelConfigRequest{Subscription: "example.test", Snapshot: "latest"}); err == nil || !strings.Contains(err.Error(), "give --job") {
		t.Errorf("without --job: %v", err)
	}
}
