package index

import (
	"errors"
	"testing"
)

// A removal read-back that proved its whole group resets the snapshot's
// failed read-backs, so DumpFailed counts failures in a row (plan 5.3
// R5): the alarm comes at the third failure after the last success.
func TestReadBackOKResetsTheFailures(t *testing.T) {
	path := newScenario(t).run()
	w := testWriter(path, 900)
	id := snapID("b4")
	read := func() uint8 {
		var n uint8
		if err := Read(path, func(r *ReadTx) error {
			s, _, err := r.Snapshot(id)
			n = s.DumpFailures
			return err
		}); err != nil {
			t.Fatal(err)
		}
		return n
	}
	base := read()
	for i := 0; i < 2; i++ {
		if _, _, err := w.DumpFailed(id, 250, nil); err != nil {
			t.Fatal(err)
		}
	}
	if n := read(); n != base+2 {
		t.Fatalf("failures %d", n)
	}
	if err := w.ReadBackOK(id); err != nil {
		t.Fatal(err)
	}
	if n := read(); n != 0 {
		t.Errorf("failures after a good read-back: %d", n)
	}
	a := &Alarm{Kind: AlarmIntegrity, Raised: 1}
	for i := 1; i <= 3; i++ {
		n, aid, err := w.DumpFailed(id, 3, a)
		if err != nil || int(n) != i || (aid != "") != (i == 3) {
			t.Errorf("failure %d: count %d alarm %q %v", i, n, aid, err)
		}
	}
	if err := w.ReadBackOK(snapID("nowhere")); !errors.Is(err, ErrNotFound) {
		t.Errorf("unknown snapshot: %v", err)
	}
}
