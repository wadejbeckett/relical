package index

import (
	"errors"
	"reflect"
	"testing"
)

// What a rebuild takes over from the index it replaces arrives whole:
// alarms with their ids and acknowledgements, ackedsnap and the removal
// journal. An alarm id the target holds already is refused, and so is a
// second journal; nothing of a refused carry is written.
func TestCarryTakesAlarmsAckedSnapshotsAndTheJournal(t *testing.T) {
	from := newIndex(t)
	w := testWriter(from, 1)
	open, err := w.Alarm(Alarm{Kind: AlarmIntegrity, Raised: 10, Detail: []byte(`{"detail":"x","packs":["ab"]}`)})
	if err != nil {
		t.Fatal(err)
	}
	foreign, err := w.Alarm(Alarm{Kind: AlarmForeignSnapshot, Raised: 11, Detail: []byte(`{"detail":"y"}`), Snapshots: []SnapID{snapID("f")}})
	if err != nil {
		t.Fatal(err)
	}
	if err := w.Ack(foreign, "admin", 12); err != nil {
		t.Fatal(err)
	}
	j := Journal{Job: "j1", Mailbox: "alice", FGUID: guidOf("inbox"), UIDValidity: 7, Pairs: []Pair{{UID: 3, GUID: "g3"}}}
	if err := w.JournalRemoval(j); err != nil {
		t.Fatal(err)
	}
	var c Carried
	if err := Read(from, func(r *ReadTx) error {
		var err error
		c, err = r.Carry()
		return err
	}); err != nil {
		t.Fatal(err)
	}
	if len(c.Alarms) != 2 || c.Acked[snapID("f")] != foreign || c.Journal == nil || c.Journal.Job != "j1" {
		t.Fatalf("carried %+v", c)
	}

	to := newIndex(t)
	tw := NewWriter(to)
	if err := tw.Carry(c); err != nil {
		t.Fatal(err)
	}
	var got Carried
	if err := Read(to, func(r *ReadTx) error {
		var err error
		got, err = r.Carry()
		return err
	}); err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(got, c) {
		t.Fatalf("got %+v\nwant %+v", got, c)
	}
	if err := Read(to, func(r *ReadTx) error {
		a, ok, err := r.Alarm(open)
		if err != nil || !ok || a.Acked != 0 {
			t.Errorf("alarm %s: %+v %v %v", open, a, ok, err)
		}
		u, err := r.Unacknowledged()
		if !u {
			t.Error("the carried open alarm does not freeze removal")
		}
		return err
	}); err != nil {
		t.Fatal(err)
	}
	if err := tw.Carry(Carried{Alarms: c.Alarms[:1]}); !errors.Is(err, ErrConflict) {
		t.Errorf("an alarm carried twice: %v", err)
	}
	if err := tw.Carry(Carried{Journal: c.Journal}); !errors.Is(err, ErrConflict) {
		t.Errorf("a second journal: %v", err)
	}
	if err := tw.Carry(Carried{Alarms: []Alarm{{ID: "nope", Kind: AlarmIntegrity}}}); err == nil {
		t.Error("an alarm without a valid id was carried")
	}
}
