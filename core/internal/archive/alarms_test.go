package archive

import (
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

func placeWithAlarm(t *testing.T, p Paths, kind string, snaps ...string) string {
	t.Helper()
	place(t, p, placed{aid: aid1, guid: guidA})
	var ids []index.SnapID
	for _, s := range snaps {
		id, err := index.ParseSnapID(s)
		if err != nil {
			t.Fatal(err)
		}
		ids = append(ids, id)
	}
	id, err := raiseAlarm(index.NewWriter(p.Index(aid1)), kind, t0, "3 contents failed read-back", map[string]any{"snapshots": snaps}, ids)
	if err != nil {
		t.Fatal(err)
	}
	return id
}

// archive-ack records who acknowledged the alarm and when, in the index
// and in the ledger (written first), and the alarm no longer freezes
// removal.
func TestAcknowledgeRecordsTheActorAndTheLedger(t *testing.T) {
	p := testPaths(t)
	id := placeWithAlarm(t, p, index.AlarmIntegrity)
	at := t0.Add(time.Hour)
	res, err := Acknowledge(p, aid1, id, "admin", at)
	if err != nil {
		t.Fatal(err)
	}
	want := AckResult{Archive: aid1, Domain: "example.test", Alarm: id, Kind: index.AlarmIntegrity, Raised: "2026-11-06T03:05:00Z",
		Detail: "3 contents failed read-back", Acknowledged: "2026-11-06T04:05:00Z", By: "admin", Snapshots: []string{}}
	if !reflect.DeepEqual(res, want) {
		t.Errorf("result %+v\nwant %+v", res, want)
	}
	err = index.Read(p.Index(aid1), func(r *index.ReadTx) error {
		a, _, err := r.Alarm(id)
		if a.Acked != at.Unix() || a.AckedBy != "admin" {
			t.Errorf("alarm %+v", a)
		}
		if u, _ := r.Unacknowledged(); u {
			t.Error("an acknowledged alarm still freezes removal")
		}
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	led, err := ReadLedger(p)
	if err != nil {
		t.Fatal(err)
	}
	if len(led) != 1 || led[0].Event != EventAck || led[0].AID != aid1 || led[0].By != "admin" || led[0].Binding != guidA ||
		led[0].Detail["alarm"] != id || led[0].Detail["kind"] != index.AlarmIntegrity || led[0].At != "2026-11-06T04:05:00Z" {
		t.Errorf("ledger %+v", led)
	}
	sum, err := index.ReadSummary(p.Summary(aid1))
	if err != nil || sum.Alarms != 0 {
		t.Errorf("summary %+v: %v", sum, err)
	}
}

// A foreign-snapshot acknowledgement records the snapshots it named, in
// the index's ackedsnap and in the ledger line.
func TestAcknowledgeForeignSnapshotRecordsItsSnapshots(t *testing.T) {
	p := testPaths(t)
	s1, s2 := strings.Repeat("ab", 32), strings.Repeat("cd", 32)
	id := placeWithAlarm(t, p, index.AlarmForeignSnapshot, s2, s1)
	res, err := Acknowledge(p, aid1, id, "admin", t0.Add(time.Hour))
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(res.Snapshots, []string{s1, s2}) {
		t.Errorf("snapshots %v", res.Snapshots)
	}
	if err := index.Read(p.Index(aid1), func(r *index.ReadTx) error {
		for _, s := range []string{s1, s2} {
			sid, _ := index.ParseSnapID(s)
			if a, ok := r.AckedSnapshot(sid); !ok || a != id {
				t.Errorf("snapshot %s is not recorded as acknowledged", s)
			}
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	led, _ := ReadLedger(p)
	if len(led) != 1 || led[0].Detail["snapshots"] != s1+","+s2 {
		t.Errorf("ledger %+v", led)
	}
}

// An alarm acknowledged already, an alarm the archive does not have, an
// invalid id or actor, and an archive whose run.lock stays held are
// refused, and nothing is written.
func TestAcknowledgeRefusals(t *testing.T) {
	p := testPaths(t)
	id := placeWithAlarm(t, p, index.AlarmIntegrity)
	if _, err := Acknowledge(p, aid1, id, "admin", t0.Add(time.Hour)); err != nil {
		t.Fatal(err)
	}
	saved := AckLockWait
	AckLockWait = 50 * time.Millisecond
	defer func() { AckLockWait = saved }()
	other := placeWithAlarmOn(t, p)
	for _, c := range []struct {
		aid, alarm, actor, want string
	}{
		{aid1, id, "admin", "acknowledged already, on 2026-11-06T04:05:00Z by admin"},
		{aid1, "al000000000000", "admin", "has no alarm al000000000000"},
		{aid1, "al00000000000", "admin", "is not an alarm id"},
		{aid1, id, "-admin", "is not an actor"},
		{"a3333333333333333", id, "admin", "no archive a3333333333333333"},
	} {
		_, err := Acknowledge(p, c.aid, c.alarm, c.actor, t0.Add(2*time.Hour))
		if err == nil || !strings.Contains(err.Error(), c.want) {
			t.Errorf("%+v: %v", c, err)
		}
	}
	l, err := LockRun(p, aid2, 0)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Acknowledge(p, aid2, other, "admin", t0.Add(2*time.Hour)); err == nil || !strings.Contains(err.Error(), "is busy") {
		t.Errorf("a held run.lock: %v", err)
	}
	l.Release()
	led, _ := ReadLedger(p)
	if len(led) != 1 {
		t.Errorf("a refusal wrote the ledger: %+v", led)
	}
	if _, err := Acknowledge(p, aid2, other, "admin", t0.Add(2*time.Hour)); err != nil {
		t.Errorf("after the lock was released: %v", err)
	}
}

func placeWithAlarmOn(t *testing.T, p Paths) string {
	t.Helper()
	place(t, p, placed{aid: aid2, guid: guidB, domain: "shop.example.test", domainID: "18"})
	id, err := raiseAlarm(index.NewWriter(p.Index(aid2)), index.AlarmClock, t0, "the clock is behind the newest snapshot", nil, nil)
	if err != nil {
		t.Fatal(err)
	}
	return id
}
