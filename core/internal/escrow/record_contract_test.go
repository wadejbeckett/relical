package escrow

import (
	"bytes"
	"context"
	"encoding/json"
	"os"
	"path"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/destination"
)

// recordName is the bundle name pattern the contract (4.4) gives for the
// record's name, the one the extension's Overview::parseEscrowRecord
// accepts.
var recordName = regexp.MustCompile(`^relical-keys-[A-Za-z0-9][A-Za-z0-9.-]{0,252}-[0-9]{8}T[0-9]{6}Z\.tar\.age$`)

var sha256Hex = regexp.MustCompile(`^[0-9a-f]{64}$`)

func contractRecord(t *testing.T) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "contract", "escrow-record.json"))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

// checkRecordForm checks a record against the forms of the contract:
// the name is the bundle name of serverID at the record's time, which is
// RFC 3339 in UTC, and every file maps to a lower-case SHA-256.
func checkRecordForm(t *testing.T, rec Record, serverID string) {
	t.Helper()
	at, err := time.Parse(time.RFC3339, rec.Time)
	if err != nil {
		t.Fatalf("time %q: %v", rec.Time, err)
	}
	if at.Location() != time.UTC || at.Format(time.RFC3339) != rec.Time {
		t.Errorf("time %q is not RFC 3339 in UTC with Z", rec.Time)
	}
	if want := Name(serverID, at); rec.Name != want {
		t.Errorf("name %q, the bundle name at its time is %q", rec.Name, want)
	}
	if !recordName.MatchString(rec.Name) {
		t.Errorf("name %q does not match the contract's pattern", rec.Name)
	}
	if len(rec.Recipients) == 0 || len(rec.Files) == 0 {
		t.Errorf("recipients %q, files %d", rec.Recipients, len(rec.Files))
	}
	for rel, sum := range rec.Files {
		if !sha256Hex.MatchString(sum) || !destination.PlainPath(rel) || path.Clean(rel) != rel || strings.HasPrefix(rel, "/") {
			t.Errorf("file %q: %q", rel, sum)
		}
	}
}

// The contract's escrow-record.json is a record the core reads back
// (strictly, as ReadRecord does) and of the forms 4.4 gives.
func TestTheContractRecordIsReadBack(t *testing.T) {
	b := contractRecord(t)
	dir := t.TempDir()
	if err := os.WriteFile(filepath.Join(dir, recordFile), b, 0o600); err != nil {
		t.Fatal(err)
	}
	rec, ok, err := ReadRecord(dir)
	if err != nil || !ok {
		t.Fatalf("%v %v", ok, err)
	}
	checkRecordForm(t, rec, serverID)
	if !rec.Holds("archive/a3f9c2e17b4d5a608.key", rec.Files["archive/a3f9c2e17b4d5a608.key"]) {
		t.Error("the fixture does not hold the key of archive a3f9c2e17b4d5a608")
	}
	// The fixture is what writeRecord writes for it, byte for byte.
	if err := writeRecord(dir, rec); err != nil {
		t.Fatal(err)
	}
	got, err := os.ReadFile(filepath.Join(dir, recordFile))
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.Equal(got, b) {
		t.Errorf("writeRecord wrote\n%s\nthe fixture is\n%s", got, b)
	}
}

// A real run writes a record of the contract's form, with the keys of the
// fixture.
func TestARunWritesARecordOfTheContractForm(t *testing.T) {
	s := newSetup(t, false)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	rec, ok, err := ReadRecord(s.o.StateDir)
	if err != nil || !ok {
		t.Fatalf("%v %v", ok, err)
	}
	checkRecordForm(t, rec, serverID)
	fi, err := os.Stat(filepath.Join(s.o.StateDir, recordFile))
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("%v %v", fi, err)
	}

	keys := func(b []byte) []string {
		var m map[string]json.RawMessage
		if err := json.Unmarshal(b, &m); err != nil {
			t.Fatal(err)
		}
		var k []string
		for n := range m {
			k = append(k, n)
		}
		sort.Strings(k)
		return k
	}
	written, err := os.ReadFile(filepath.Join(s.o.StateDir, recordFile))
	if err != nil {
		t.Fatal(err)
	}
	if got, want := keys(written), keys(contractRecord(t)); !reflect.DeepEqual(got, want) {
		t.Errorf("keys %q, the fixture's %q", got, want)
	}
}
