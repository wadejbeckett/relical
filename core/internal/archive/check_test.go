package archive

import (
	"context"
	"errors"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

func TestCheckPartFollowsTheISOWeek(t *testing.T) {
	if k := CheckPart(t0, 12); k != 10 { // ISO week 45
		t.Errorf("part %d", k)
	}
	if k := CheckPart(time.Date(2027, 1, 4, 0, 0, 0, 0, time.UTC), 12); k != 2 { // week 1
		t.Errorf("part %d", k)
	}
	if k := CheckPart(t0, 1); k != 1 {
		t.Errorf("part %d", k)
	}
}

// One archive per process is checked, after its copy and under its
// run.lock (restic's check is exclusive, so it never runs beside a pass
// of the same archive); the check records its time and the raw size, and
// each archive is checked once a week.
func TestTheWeeklyCheckRunsUnderTheRunLockOncePerProcess(t *testing.T) {
	f := newDueFix(t)
	f.inv.Subscriptions[0].Archive.Domains = f.inv.Subscriptions[0].Archive.Domains[:2]
	place(t, f.p, placed{aid: aid1, guid: guidA})
	place(t, f.p, placed{aid: aid2, guid: guidB, domainID: "23", domain: "shop.example.test"})
	f.history(aid1, 14*time.Hour, time.Minute)
	f.history(aid2, 13*time.Hour, time.Minute)
	f.runDue()
	if want := []string{aid1 + " unlock", aid1 + " check 10/12", aid1 + " stats"}; !reflect.DeepEqual(f.checks.calls, want) {
		t.Fatalf("checks %q, want %q", f.checks.calls, want)
	}
	if f.checks.unlocked {
		t.Error("the run.lock was free during the check")
	}
	m := meta(t, f.p, aid1)
	if m.CheckLast != t0.Unix() || m.CheckNextPart != 11 || m.StoredRaw != 4096 || m.StoredRawAt != t0.Unix() {
		t.Errorf("meta after the check: %+v", m)
	}
	s, err := index.ReadSummary(f.p.Summary(aid1))
	if err != nil || s.StoredBytes != 4096 || s.StoredBytesMethod == nil || *s.StoredBytesMethod != "raw-data" {
		t.Errorf("summary %+v %v", s, err)
	}

	f.checks.calls = nil
	f.clock = f.clock.Add(13 * time.Hour)
	f.runDue()
	if len(f.checks.calls) != 3 || !strings.HasPrefix(f.checks.calls[0], aid2) {
		t.Errorf("the second process checked %q", f.checks.calls)
	}
	f.checks.calls = nil
	f.clock = f.clock.Add(13 * time.Hour)
	f.runDue()
	if len(f.checks.calls) != 0 {
		t.Errorf("a check within a week: %q", f.checks.calls)
	}
	f.clock = f.clock.Add(7 * 24 * time.Hour)
	f.runDue()
	if len(f.checks.calls) != 3 || !strings.HasPrefix(f.checks.calls[0], aid1) {
		t.Errorf("a week later %q", f.checks.calls)
	}
}

// A check that finds damage raises an integrity alarm and fails the run;
// one that cannot reach the repository fails the run, raises nothing and
// is made again by a later process.
func TestAFailedCheck(t *testing.T) {
	f := newDueFix(t)
	f.inv.Subscriptions[0].Archive.Domains = f.inv.Subscriptions[0].Archive.Domains[:1]
	place(t, f.p, placed{aid: aid1, guid: guidA})
	f.history(aid1, 14*time.Hour, time.Minute)
	f.checks.err = errors.New("restic check: exit 1: ssh: connect to host example.test port 23: connection refused")
	out := f.runDue()
	r := out.Results[0]
	if r.OK || !strings.Contains(r.Error, "could not reach the repository") || len(r.Archive.Alarms) != 0 {
		t.Errorf("%+v %+v", r, r.Archive)
	}
	if m := meta(t, f.p, aid1); m.CheckLast != 0 {
		t.Errorf("an unreached check was recorded: %+v", m)
	}

	f.checks.err = errors.New("restic check: exit 1: Fatal: repository contains errors")
	f.clock = f.clock.Add(2 * time.Hour)
	out = f.runDue()
	r = out.Results[0]
	if r.OK || !strings.Contains(r.Error, "found errors") || len(r.Archive.Alarms) != 1 {
		t.Fatalf("%+v %+v", r, r.Archive)
	}
	var alarms []index.Alarm
	if err := index.Read(f.p.Index(aid1), func(rt *index.ReadTx) error {
		return rt.ForEachAlarm(func(a index.Alarm) error { alarms = append(alarms, a); return nil })
	}); err != nil {
		t.Fatal(err)
	}
	if len(alarms) != 1 || alarms[0].Kind != index.AlarmIntegrity || alarms[0].ID != r.Archive.Alarms[0] || !strings.Contains(string(alarms[0].Detail), "part 10 of 12") {
		t.Errorf("alarms %+v", alarms)
	}
	if m := meta(t, f.p, aid1); m.CheckLast == 0 {
		t.Error("the check that found errors was not recorded")
	}
}

// --domain makes no check.
func TestRunOneMakesNoCheck(t *testing.T) {
	f := newDueFix(t)
	place(t, f.p, placed{aid: aid1, guid: guidA})
	if _, err := RunOne(context.Background(), f.env, f.inv, "example.test", "", false); err != nil {
		t.Fatal(err)
	}
	if len(f.checks.calls) != 0 {
		t.Errorf("checks %q", f.checks.calls)
	}
}

// A copy that ends at or past the time limit is followed by no check: the
// check reads a part of every pack, and started that late it would run
// into the unit's own timeout. A later process with time left makes it.
func TestNoCheckAfterTheTimeLimit(t *testing.T) {
	f := newDueFix(t)
	f.env.Cfg.Archive.MaxRunHours = 20
	f.inv.Subscriptions[0].Archive.Domains = f.inv.Subscriptions[0].Archive.Domains[:1]
	place(t, f.p, placed{aid: aid1, guid: guidA})
	f.history(aid1, 21*time.Hour, 20*time.Hour+10*time.Minute)
	f.behind(aid1)
	f.take["example.test"] = 20*time.Hour + 10*time.Minute
	out := f.runDue()
	if len(f.checks.calls) != 0 {
		t.Errorf("a check after the time limit: %q", f.checks.calls)
	}
	if len(out.Results) != 1 || !out.Results[0].OK {
		t.Errorf("results %+v", out.Results)
	}
	if m := meta(t, f.p, aid1); m.CheckLast != 0 {
		t.Errorf("a check was recorded: %+v", m)
	}
	f.take["example.test"] = time.Hour
	f.clock = f.clock.Add(time.Hour)
	f.runDue()
	if len(f.checks.calls) != 3 || !strings.HasPrefix(f.checks.calls[0], aid1) {
		t.Errorf("the next process checked %q", f.checks.calls)
	}
}
