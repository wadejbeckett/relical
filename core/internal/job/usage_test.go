package job

import (
	"bytes"
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"
)

const contractUsagePath = "../../../panels/plesk/tests/fixtures/contract/usage.json"

// The contract's usage.json decodes strictly into Usage and encodes back
// to the same document, so the core prints exactly its keys.
func TestUsageFixtureRoundTrips(t *testing.T) {
	b, err := os.ReadFile(contractUsagePath)
	if err != nil {
		t.Fatal(err)
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	var u Usage
	if err := dec.Decode(&u); err != nil {
		t.Fatal(err)
	}
	out, err := json.Marshal(u)
	if err != nil {
		t.Fatal(err)
	}
	var want, got any
	json.Unmarshal(b, &want)
	json.Unmarshal(out, &got)
	if !reflect.DeepEqual(got, want) {
		t.Errorf("the core prints\n%s\nthe contract's usage.json is\n%s", out, b)
	}
}

// usage.json is written atomically under state.lock: while another
// process holds the lock past the wait nothing is written.
func TestWriteUsageTakesTheStateLock(t *testing.T) {
	dir := t.TempDir()
	u := Usage{Format: UsageFormat, Version: UsageVersion, Generated: "2026-11-06T04:00:00Z", Domains: []UsageDomain{},
		Subscriptions: []UsageSubscription{}, HeldArchives: []UsageHeld{}}
	unlock, err := LockState(dir, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	old := StateLockWait
	StateLockWait = 100 * time.Millisecond
	defer func() { StateLockWait = old }()
	if err := WriteUsage(dir, u); err == nil || !strings.Contains(err.Error(), "state.lock") {
		t.Fatalf("written while state.lock was held: %v", err)
	}
	if _, err := os.Stat(filepath.Join(dir, UsageName)); !os.IsNotExist(err) {
		t.Fatalf("usage.json: %v", err)
	}
	unlock()
	if err := WriteUsage(dir, u); err != nil {
		t.Fatal(err)
	}
	fi, err := os.Stat(filepath.Join(dir, UsageName))
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("usage.json: %v %v", fi, err)
	}
	b, _ := os.ReadFile(filepath.Join(dir, UsageName))
	if !strings.Contains(string(b), `"domains": []`) {
		t.Errorf("%s", b)
	}
	entries, _ := os.ReadDir(dir)
	for _, e := range entries {
		if strings.HasPrefix(e.Name(), ".usage-") {
			t.Errorf("a temporary file was left: %s", e.Name())
		}
	}
}

// Two archived domains of one subscription keep one state entry each,
// under archive:<domain>, beside the subscription's backup units.
func TestTwoArchivedDomainsKeepTwoStateEntries(t *testing.T) {
	e, _, _ := setup(t, "local")
	at := time.Date(2026, 11, 6, 3, 41, 12, 0, time.UTC)
	res := func(domain string) Result {
		return Result{Subscription: "example.test", Unit: ArchiveUnit, Action: "archive", Time: at, OK: true,
			Archive: &ArchiveFacts{ID: "a3f9c2e17b4d5a608", Domain: domain, Warnings: []string{}, Alarms: []string{}, Removal: Removal{State: RemovalSkipped, Reason: "mode is copy"}}}
	}
	mail := Result{Subscription: "example.test", Unit: MailTag, Action: "backup", Time: at, OK: true}
	if err := e.Record([]Result{res("example.test"), res("shop.example.test"), mail}); err != nil {
		t.Fatal(err)
	}
	st, err := ReadState(e.Cfg.StateDir)
	if err != nil {
		t.Fatal(err)
	}
	var keys []string
	for k := range st["example.test"] {
		keys = append(keys, k)
	}
	if want := []string{"archive:example.test", "archive:shop.example.test", "mail"}; !sameSet(keys, want) {
		t.Errorf("state keys %q, want %q", keys, want)
	}
	if r := st["example.test"]["archive:shop.example.test"]["archive"]; r.Archive == nil || r.Archive.Domain != "shop.example.test" {
		t.Errorf("%+v", r)
	}
	// The report has no backup row for an archive entry.
	rep := BuildReport(st, nil, nil, at)
	if len(rep.Rows) != 1 || rep.Rows[0].Unit != MailTag {
		t.Errorf("rows %+v", rep.Rows)
	}
}

func sameSet(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	m := map[string]bool{}
	for _, x := range a {
		m[x] = true
	}
	for _, x := range b {
		if !m[x] {
			return false
		}
	}
	return true
}

func TestStateKeyOfAnArchiveResult(t *testing.T) {
	for _, c := range []struct {
		r    Result
		want string
	}{
		{Result{Unit: ArchiveUnit, Archive: &ArchiveFacts{Domain: "shop.example.test"}}, "archive:shop.example.test"},
		{Result{Unit: ArchiveUnit}, "archive"},
		{Result{Unit: "escrow"}, "escrow"},
		{Result{Unit: DBTag, Database: "wp"}, "db:wp"},
		{Result{}, RepositoryKey},
	} {
		if got := c.r.StateKey(); got != c.want {
			t.Errorf("%+v: %q, want %q", c.r, got, c.want)
		}
	}
}
