package inventory

import (
	"context"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// A subscription's retention for a job and its own override accept the
// years row, bounded as every other count of a Retention.
func TestSubscriptionRetentionYearly(t *testing.T) {
	inv, err := load(context.Background(), cfgWith(list(sub(map[string]any{
		"retention": map[string]int{"daily": 14, "weekly": 8, "monthly": 12, "yearly": 3, "last": 0},
		"jobs":      []map[string]any{{"id": "j1", "retention": map[string]int{"daily": 0, "weekly": 0, "monthly": 0, "yearly": 2, "last": 0}}},
	}))))
	if err != nil {
		t.Fatal(err)
	}
	s, _ := inv.Find("example.test")
	if len(s.Jobs) != 1 || s.Jobs[0].Retention == nil || *s.Jobs[0].Retention != (config.Retention{Yearly: 2}) {
		t.Errorf("%+v", s.Jobs)
	}
	if s.Retention == nil || *s.Retention != (config.Retention{Daily: 14, Weekly: 8, Monthly: 12, Yearly: 3}) {
		t.Errorf("%+v", s.Retention)
	}
	_, err = load(context.Background(), cfgWith(list(sub(map[string]any{
		"jobs": []map[string]any{{"id": "j1", "retention": map[string]int{"daily": 1, "yearly": 10001}}},
	}))))
	if err == nil || !strings.Contains(err.Error(), "jobs[0].retention: retention.yearly 10001 must be 0-10000") {
		t.Errorf("err = %v", err)
	}
}
