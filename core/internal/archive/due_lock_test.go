package archive

import (
	"os"
	"testing"
	"time"
)

// The state directory is 0711 on a server (job.Env.Prepare: doveadm, as
// the mail user, reaches its restore stage below it). archive.lock and
// inventory-last.json live directly in it, so both work there; a state
// directory others can write is refused.
func TestArchiveLockAndInventoryLastInThePreparedStateDirectory(t *testing.T) {
	p := testPaths(t)
	if err := os.MkdirAll(p.State, 0o711); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(p.State, 0o711); err != nil {
		t.Fatal(err)
	}
	due, err := LockDue(p)
	if err != nil {
		t.Fatalf("archive.lock in a 0711 state directory: %v", err)
	}
	due.Release()
	if err := writeLast(p, lastInventory{Format: lastFormat, Version: 1, Loaded: stamp(time.Now()), Complete: true,
		Listed: []string{}, Unknown: []string{}, UnknownSubscriptions: []string{}}); err != nil {
		t.Fatalf("inventory-last.json in a 0711 state directory: %v", err)
	}
	if err := os.Chmod(p.State, 0o733); err != nil {
		t.Fatal(err)
	}
	if _, err := LockDue(p); err == nil {
		t.Error("archive.lock was taken in a state directory others can write")
	}
}
