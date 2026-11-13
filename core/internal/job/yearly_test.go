package job

import (
	"context"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// forget --job j1 with a years row: the job's Keep gives --keep-yearly
// after --keep-monthly, and a subscription's own retention for the job
// gives it too; a retention without years gives no --keep-yearly.
func TestForgetJobKeepsYears(t *testing.T) {
	e, _, log := jobEnv(t)
	e.Job.Keep = config.Keep{Yearly: 2}
	e.Inv.Subscriptions[1].Jobs = append(e.Inv.Subscriptions[1].Jobs, inventory.SubscriptionJob{ID: "j1", Retention: &config.Retention{Daily: 14, Weekly: 8, Monthly: 12, Yearly: 3, Last: 2}})
	e.Inv.Subscriptions[2].Jobs = []inventory.SubscriptionJob{{ID: "j1", Retention: &config.Retention{Daily: 14, Weekly: 8, Monthly: 12}}}
	for _, s := range []string{"example.test", "other.example.test", "third.example.test"} {
		writeKey(t, e, s)
	}
	rs := e.ForgetJob(context.Background())
	if len(rs) != 3 {
		t.Fatalf("%+v", rs)
	}
	for i, r := range rs {
		if !r.OK || r.Error != "" || r.Note != "" || r.Job != "j1" {
			t.Errorf("%d: %+v", i, r)
		}
	}
	got := strings.Join(logLines(log()), "\n")
	want := strings.Join([]string{
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-yearly 2 --keep-tag archive --prune",
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-yearly 3 --keep-last 2 --keep-tag archive --prune",
		"unlock",
		"forget --tag job:j1 --host host.example.test --group-by tags --keep-daily 14 --keep-weekly 8 --keep-monthly 12 --keep-tag archive --prune",
	}, "\n")
	if got != want {
		t.Errorf("ran\n%s\nwant\n%s", got, want)
	}
}
