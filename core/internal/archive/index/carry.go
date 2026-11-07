package index

import (
	"fmt"
	"regexp"
)

// alarmIDRE is an alarm id: `al` + 12 hex.
var alarmIDRE = regexp.MustCompile(`^al[0-9a-f]{12}$`)

// Carried is what a rebuild takes over from the index it replaces: the
// rows no repository holds. Alarms keep their ids and their
// acknowledgements, so a rebuild never lifts the freeze an unacknowledged
// alarm puts on removal; Acked are the snapshots acknowledged alarms put
// into `ackedsnap`, so reconcile still leaves them alone; Journal is a
// removal journal a crash left (5.3), which the next listing resolves.
type Carried struct {
	Alarms  []Alarm
	Acked   map[SnapID]string
	Journal *Journal
}

// ForEachAckedSnapshot walks `ackedsnap`: each snapshot with the alarm
// whose acknowledgement put it there.
func (r *ReadTx) ForEachAckedSnapshot(fn func(SnapID, string) error) error {
	return r.b(bAckedSnap).ForEach(func(k, v []byte) error {
		var id SnapID
		if len(k) != len(id) {
			return fmt.Errorf("%w (ackedsnap key of %d bytes)", errCorrupt, len(k))
		}
		copy(id[:], k)
		return fn(id, string(v))
	})
}

// Carry reads from an index what a rebuild takes over (Carried).
func (r *ReadTx) Carry() (Carried, error) {
	c := Carried{Acked: map[SnapID]string{}}
	if err := r.ForEachAlarm(func(a Alarm) error {
		c.Alarms = append(c.Alarms, a)
		return nil
	}); err != nil {
		return c, err
	}
	if err := r.ForEachAckedSnapshot(func(id SnapID, alarm string) error {
		c.Acked[id] = alarm
		return nil
	}); err != nil {
		return c, err
	}
	j, err := r.Journal()
	c.Journal = j
	return c, err
}

// Carry writes into a rebuilt index (after Replay) what it takes over from
// the index it replaces, in one transaction. An alarm id the index holds
// already is a conflict: nothing is overwritten.
func (w *Writer) Carry(c Carried) error {
	return w.update(func(t *wtx) error {
		for _, a := range c.Alarms {
			if !validAlarmKind(a.Kind) || !alarmIDRE.MatchString(a.ID) {
				return fmt.Errorf("archive index: carried alarm %q of kind %q", a.ID, a.Kind)
			}
			if t.b(bAlarms).Get([]byte(a.ID)) != nil {
				return conflict("alarm %s exists already", a.ID)
			}
			if err := t.put(bAlarms, []byte(a.ID), a.encode()); err != nil {
				return err
			}
		}
		for id, alarm := range c.Acked {
			id := id
			if err := t.put(bAckedSnap, id[:], []byte(alarm)); err != nil {
				return err
			}
		}
		if c.Journal != nil {
			if old, err := t.Journal(); err != nil {
				return err
			} else if old != nil {
				return conflict("the removal journal of job %s is not resolved", old.Job)
			}
			return t.put(bJournal, keyJournalRemoval, c.Journal.encode())
		}
		return nil
	})
}
