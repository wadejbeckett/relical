package job

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// A server with 0.3.0 settings and copies that then gets a job: in slice
// 1 every job covers the whole server, so every subscription carries the
// job, at another destination. A 0.3.0 repository missing behind its key
// is then still the 0.3.0 failure ("restic unlock: exit 10", no note)
// whenever 0.3.0 covers the subscription now (features or archive) or
// state.json holds any entry for it: its 0.3.0 copies are lost or
// unreachable, and the job's destination does not hold them. An
// unreadable state.json counts as holding entries.
func TestMissing030RepositoryFailsAlthoughAJobCoversIt(t *testing.T) {
	old := time.Date(2026, 10, 1, 2, 0, 0, 0, time.UTC)
	for _, c := range []struct {
		name     string
		features []string
		archive  bool
		state    []Result
		badState bool
		check    bool // whether check reaches the unlock (the subscription has units)
	}{
		{name: "archive only, an old 0.3.0 mail snapshot", archive: true,
			state: []Result{{Subscription: "third.example.test", Unit: MailTag, Action: "backup", Time: old, OK: true, Snapshot: "aaaa"}}},
		{name: "files, only a failed 0.3.0 result", features: []string{FilesTag}, check: true,
			state: []Result{{Subscription: "third.example.test", Unit: FilesTag, Action: "backup", Time: old, Error: "restic backup: exit 1"}}},
		{name: "files, nothing recorded", features: []string{FilesTag}, check: true},
		{name: "archive only, nothing recorded", archive: true},
		{name: "job only, an old 0.3.0 check", state: []Result{{Subscription: "third.example.test", Unit: RepositoryKey, Action: "check", Time: old, OK: true}}},
		{name: "job only, state.json unreadable", badState: true},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, env, _ := jobEnv(t)
			e.Job = nil
			third := &e.Inv.Subscriptions[2]
			third.Features = c.features
			if c.archive {
				third.Archive = &inventory.Archive{}
			}
			third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
			writeKey(t, e, third.Name)
			if len(c.state) > 0 {
				if err := e.Record(c.state); err != nil {
					t.Fatal(err)
				}
			}
			if c.badState {
				if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, "state.json"), []byte("{"), 0o600); err != nil {
					t.Fatal(err)
				}
			}
			env["FAKE_UNLOCK_EXIT"] = "10"
			rs := []Result{e.Forget(context.Background(), *third)}
			if c.check {
				rs = append(rs, e.Check(context.Background(), *third, ""))
			}
			for _, r := range rs {
				if r.OK || !strings.Contains(r.Error, "restic unlock: exit 10") || strings.Contains(r.Note, JobDestinationNote) {
					t.Errorf("%s: %+v", r.Action, r)
				}
			}
		})
	}
}
