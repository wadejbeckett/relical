package job

import (
	"testing"

	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// A subscription listed only for its jobs, with an invalid skipped line
// (a hosted webspace whose website files cannot be backed up, failed
// only because a job ticks Website files): the 0.3.0 runs' inventory
// drops the line, so it adds no failure to them; the full inventory, a
// job's run, still reports it. A line with an empty name, or for a
// subscription that is not listed, stays a 0.3.0 failure.
func TestInvalidLineOfAJobOnlySubscriptionIsNoPartOfThe030Runs(t *testing.T) {
	e, _, _ := jobEnv(t)
	e.Job = nil
	third := &e.Inv.Subscriptions[2]
	third.Features = []string{}
	third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	jobOnly := inventory.Skip{Name: "third.example.test", Reason: "website files: not backed up: the home directory is outside the vhosts directory", Invalid: true}
	e.Inv.Skipped = []inventory.Skip{jobOnly}
	full := e
	if rs := full.InvalidResults("backup"); len(rs) != 1 || rs[0].OK || rs[0].Subscription != "third.example.test" {
		t.Fatalf("full inventory: %+v", rs)
	}
	e.Inv = e.Inv.Without030JobOnly()
	for _, action := range []string{"backup", "forget", "check"} {
		if rs := e.InvalidResults(action); len(rs) != 0 {
			t.Errorf("%s: %+v", action, rs)
		}
	}

	e2, _, _ := jobEnv(t)
	e2.Job = nil
	third = &e2.Inv.Subscriptions[2]
	third.Features = []string{}
	third.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	e2.Inv.Skipped = []inventory.Skip{
		{Name: "", Reason: "backup jobs: the job records cannot be read: x", Invalid: true},
		{Name: "gone.example.test", Reason: "invalid inventory entry: bad home", Invalid: true},
		jobOnly,
	}
	e2.Inv = e2.Inv.Without030JobOnly()
	rs := e2.InvalidResults("backup")
	if len(rs) != 2 || rs[0].Subscription != "" || rs[1].Subscription != "gone.example.test" || rs[0].OK || rs[1].OK {
		t.Errorf("%+v", rs)
	}
}
