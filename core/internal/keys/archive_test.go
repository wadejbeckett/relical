package keys

import (
	"encoding/json"
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"
)

const (
	aidOne   = "a3f9c2e17b4d5a601"
	aidTwo   = "a00000000000000b2"
	guidOne  = "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f"
	guidTwo  = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d"
	testWhen = "2026-11-06T03:05:12Z"
)

func sampleOwner(aid, guid string) Owner {
	return NewOwner(OwnerSpec{
		AID: aid, Binding: guid, DomainID: "17", DomainName: "example.test", SubscriptionID: "17",
		Account:     Account{ID: "5", Login: "cust1", Type: "customer"},
		Destination: "storagebox", DestinationOwner: "provider", ServerID: "host.example.test", By: "inventory",
	}, time.Date(2026, 11, 6, 3, 5, 12, 0, time.UTC))
}

// The owner file is the plan's sample, field for field and in its order.
func TestNewOwnerIsThePlansRecord(t *testing.T) {
	b, err := json.Marshal(sampleOwner(aidOne, guidOne))
	if err != nil {
		t.Fatal(err)
	}
	want := `{"format":"relical-archive-owner","version":1,"aid":"a3f9c2e17b4d5a601",` +
		`"binding":"6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f","domain_id":"17","domain_name":"example.test",` +
		`"subscription_id":"17","account":{"id":"5","login":"cust1","type":"customer"},` +
		`"created":"2026-11-06T03:05:12Z","destination":"storagebox","destination_owner":"provider",` +
		`"names":[{"name":"example.test","from":"2026-11-06T03:05:12Z"}],` +
		`"hosts":[{"server_id":"host.example.test","from":"2026-11-06T03:05:12Z"}],` +
		`"retired":null,` +
		`"history":[{"at":"2026-11-06T03:05:12Z","event":"create","by":"inventory"}]}`
	if string(b) != want {
		t.Errorf("owner file\n got %s\nwant %s", b, want)
	}
}

func TestArchiveKeyLivesInItsOwnDirectory(t *testing.T) {
	d := keyDir(t)
	p, created, err := EnsureArchiveKey(d, aidOne)
	if err != nil || !created {
		t.Fatalf("%v %v", created, err)
	}
	if p != filepath.Join(d, "archive", aidOne+".key") {
		t.Errorf("path %s", p)
	}
	st, err := os.Stat(filepath.Join(d, "archive"))
	if err != nil || st.Mode().Perm() != 0o700 {
		t.Fatalf("archive directory: %v %v", st, err)
	}
	fi, _ := os.Stat(p)
	if fi.Mode().Perm() != 0o600 || fi.Size() != 65 {
		t.Errorf("key mode %v size %d", fi.Mode().Perm(), fi.Size())
	}
	first, _ := os.ReadFile(p)
	_, created, err = EnsureArchiveKey(d, aidOne)
	second, _ := os.ReadFile(p)
	if err != nil || created || string(first) != string(second) {
		t.Fatalf("second call changed the key: %v %v", created, err)
	}
	if got, err := ArchiveKeyPath(d, aidOne); err != nil || got != p {
		t.Errorf("ArchiveKeyPath %s %v", got, err)
	}
}

func TestArchiveKeyRefusesBadIDsAndOpenDirectories(t *testing.T) {
	for _, aid := range []string{"", "a3f9", "example.test", "../a3f9c2e17b4d5a60", "A3F9C2E17B4D5A60"} {
		if _, _, err := EnsureArchiveKey(keyDir(t), aid); err == nil {
			t.Errorf("archive id %q accepted", aid)
		}
	}
	d := keyDir(t)
	if err := os.Mkdir(filepath.Join(d, "archive"), 0o755); err != nil {
		t.Fatal(err)
	}
	if _, _, err := EnsureArchiveKey(d, aidOne); err == nil {
		t.Error("an archive directory open to others was accepted")
	}
	if _, err := ArchiveKeyPath(keyDir(t), aidOne); !errors.Is(err, ErrNoKey) {
		t.Errorf("missing key: %v", err)
	}
}

func TestNewOwnerFileIsWrittenOnce(t *testing.T) {
	d := keyDir(t)
	o := sampleOwner(aidOne, guidOne)
	if err := WriteNewOwner(d, o); err != nil {
		t.Fatal(err)
	}
	p := filepath.Join(d, "archive", aidOne+".owner")
	if fi, err := os.Stat(p); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("%v %v", fi, err)
	}
	o.Binding = guidTwo
	if err := WriteNewOwner(d, o); !errors.Is(err, fs.ErrExist) {
		t.Errorf("a second owner file for one archive: %v", err)
	}
	got, err := ReadOwner(d, aidOne)
	if err != nil || got.Binding != guidOne {
		t.Errorf("%+v %v", got, err)
	}
}

func TestRewriteOwnerIsAtomic(t *testing.T) {
	d := keyDir(t)
	o := sampleOwner(aidOne, guidOne)
	if err := RewriteOwner(d, o); !errors.Is(err, fs.ErrNotExist) {
		t.Errorf("a rewrite made a missing owner file: %v", err)
	}
	if err := WriteNewOwner(d, o); err != nil {
		t.Fatal(err)
	}
	if !o.AddHost("new.example.test", time.Date(2026, 11, 7, 0, 0, 0, 0, time.UTC)) {
		t.Fatal("a new server id was not appended")
	}
	if o.AddHost("new.example.test", time.Now()) {
		t.Error("the last server id was appended again")
	}
	if err := RewriteOwner(d, o); err != nil {
		t.Fatal(err)
	}
	got, err := ReadOwner(d, aidOne)
	if err != nil || len(got.Hosts) != 2 || got.Hosts[1].ServerID != "new.example.test" {
		t.Fatalf("%+v %v", got.Hosts, err)
	}
	ents, _ := os.ReadDir(filepath.Join(d, "archive"))
	if len(ents) != 1 {
		t.Errorf("files left beside the owner file: %v", ents)
	}
	if fi, _ := os.Stat(filepath.Join(d, "archive", aidOne+".owner")); fi.Mode().Perm() != 0o600 {
		t.Errorf("mode after rewrite %v", fi.Mode().Perm())
	}
	bad := o
	bad.AID = aidTwo
	if err := RewriteOwner(d, bad); err == nil {
		t.Error("a rewrite of another archive's file was accepted")
	}
}

func TestReadOwnerRefusesWhatIsNotAnOwnerFile(t *testing.T) {
	d := keyDir(t)
	if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
		t.Fatal(err)
	}
	p := filepath.Join(d, "archive", aidOne+".owner")
	good, _ := os.ReadFile(p)
	for name, body := range map[string]string{
		"unknown key":   strings.Replace(string(good), `"retired":null`, `"retired":null,"extra":1`, 1),
		"other aid":     strings.Replace(string(good), aidOne, aidTwo, 1),
		"format":        strings.Replace(string(good), "relical-archive-owner", "other", 1),
		"version":       strings.Replace(string(good), `"version":1`, `"version":2`, 1),
		"bad binding":   strings.Replace(string(good), guidOne, "example.test", 1),
		"empty binding": strings.Replace(string(good), guidOne, "", 1),
		"bad account":   strings.Replace(string(good), `"id":"5"`, `"id":"x"`, 1),
		"truncated":     string(good[:len(good)/2]),
		"empty":         "",
	} {
		if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
		if _, err := ReadOwner(d, aidOne); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	if err := os.WriteFile(p, good, 0o644); err != nil {
		t.Fatal(err)
	}
	os.Chmod(p, 0o644)
	if _, err := ReadOwner(d, aidOne); err == nil {
		t.Error("an owner file readable by others was accepted")
	}
}

func TestRetireMovesTheBindingIntoHistory(t *testing.T) {
	o := sampleOwner(aidOne, guidOne)
	at := time.Date(2026, 11, 8, 0, 0, 0, 0, time.UTC)
	if err := o.Retire(at, "admin", aidTwo); err != nil {
		t.Fatal(err)
	}
	if o.Binding != "" || o.Retired == nil || o.Retired.Into != aidTwo || o.Retired.By != "admin" || !o.IsRetired() {
		t.Fatalf("%+v", o)
	}
	last := o.History[len(o.History)-1]
	if last.Event != "retire" || last.Binding != guidOne {
		t.Errorf("history %+v", last)
	}
	if err := o.Validate(); err != nil {
		t.Errorf("a retired owner file does not validate: %v", err)
	}
	if err := o.Retire(at, "admin", aidTwo); err == nil {
		t.Error("retired twice")
	}
	d := keyDir(t)
	if err := WriteNewOwner(d, o); err != nil {
		t.Fatal(err)
	}
	if got, err := ReadOwner(d, aidOne); err != nil || !got.IsRetired() {
		t.Errorf("%+v %v", got, err)
	}
}

func TestRenameKeepsTheNameHistory(t *testing.T) {
	o := sampleOwner(aidOne, guidOne)
	if o.Rename("example.test", time.Now()) {
		t.Error("the same name was recorded as a rename")
	}
	at := time.Date(2026, 11, 9, 0, 0, 0, 0, time.UTC)
	if !o.Rename("renamed.example.test", at) {
		t.Fatal("rename not recorded")
	}
	if o.DomainName != "renamed.example.test" || len(o.Names) != 2 || o.Names[1].From != at.Format(time.RFC3339) || o.Binding != guidOne {
		t.Errorf("%+v", o)
	}
}

func TestArchiveOwnersListsOnlyOwnerFiles(t *testing.T) {
	d := keyDir(t)
	if got, problems, err := ArchiveOwners(d); err != nil || len(got) != 0 || len(problems) != 0 {
		t.Fatalf("no archive directory: %v %v %v", got, problems, err)
	}
	for _, aid := range []string{aidOne, aidTwo} {
		if err := WriteNewOwner(d, sampleOwner(aid, guidOne)); err != nil {
			t.Fatal(err)
		}
	}
	dir := filepath.Join(d, "archive")
	os.WriteFile(filepath.Join(dir, "."+aidOne+".owner.tmp-1"), []byte("{"), 0o600)
	os.WriteFile(filepath.Join(dir, aidOne+".key"), []byte("x\n"), 0o600)
	os.MkdirAll(filepath.Join(dir, ".purged"), 0o700)
	os.WriteFile(filepath.Join(dir, ".purged", "a1111111111111111.20261101.owner"), []byte("{"), 0o600)
	got, problems, err := ArchiveOwners(d)
	if err != nil || len(problems) != 0 {
		t.Fatalf("%v %v", problems, err)
	}
	var aids []string
	for _, o := range got {
		aids = append(aids, o.AID)
	}
	sort.Strings(aids)
	if strings.Join(aids, ",") != aidTwo+","+aidOne {
		t.Errorf("listed %v", aids)
	}
	// A broken owner file is a problem, never silently left out: it may
	// carry any binding.
	os.WriteFile(filepath.Join(dir, "a2222222222222222.owner"), []byte("{"), 0o600)
	if err := os.Symlink(filepath.Join(dir, aidOne+".owner"), filepath.Join(dir, "a4444444444444444.owner")); err != nil {
		t.Fatal(err)
	}
	if _, problems, err := ArchiveOwners(d); err != nil || len(problems) != 2 {
		t.Errorf("problems %v %v", problems, err)
	}
}

func TestMovePurgedKeepsKeyAndOwner(t *testing.T) {
	d := keyDir(t)
	key, _, err := EnsureArchiveKey(d, aidOne)
	if err != nil {
		t.Fatal(err)
	}
	keyBytes, _ := os.ReadFile(key)
	if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
		t.Fatal(err)
	}
	day := time.Date(2027, 11, 6, 23, 0, 0, 0, time.UTC)
	if err := MovePurged(d, aidOne, day); err != nil {
		t.Fatal(err)
	}
	purged := filepath.Join(d, "archive", ".purged")
	if st, err := os.Stat(purged); err != nil || st.Mode().Perm() != 0o700 {
		t.Fatalf("%v %v", st, err)
	}
	got, err := os.ReadFile(filepath.Join(purged, aidOne+".20271106.key"))
	if err != nil || string(got) != string(keyBytes) {
		t.Fatalf("purged key %q %v", got, err)
	}
	if _, err := os.Stat(filepath.Join(purged, aidOne+".20271106.owner")); err != nil {
		t.Fatal(err)
	}
	for _, n := range []string{aidOne + ".key", aidOne + ".owner"} {
		if _, err := os.Lstat(filepath.Join(d, "archive", n)); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s still in place: %v", n, err)
		}
	}
	// A second archive purged the same day under the same id (impossible
	// in practice) never replaces the kept files.
	if _, _, err := EnsureArchiveKey(d, aidOne); err != nil {
		t.Fatal(err)
	}
	if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
		t.Fatal(err)
	}
	if err := MovePurged(d, aidOne, day); err == nil {
		t.Error("a purged key was replaced")
	}
	if got, _ := os.ReadFile(filepath.Join(purged, aidOne+".20271106.key")); string(got) != string(keyBytes) {
		t.Error("the kept key changed")
	}
	if _, err := os.Stat(filepath.Join(d, "archive", aidOne+".key")); err != nil {
		t.Errorf("the live key was lost when the move was refused: %v", err)
	}
	if err := MovePurged(keyDir(t), aidOne, day); err == nil {
		t.Error("moving a key that does not exist succeeded")
	}
}

// A move a crash cut short is completed by a later call on another day:
// the files keep the date the move started with.
func TestMovePurgedResumesOnALaterDay(t *testing.T) {
	started := time.Date(2027, 11, 6, 23, 59, 0, 0, time.UTC)
	later := started.Add(2 * time.Hour)
	for _, c := range []struct {
		name   string
		linked []string // linked under the start date before the crash
		gone   []string // unlinked from the old name before the crash
	}{
		{name: "key moved, owner in place", linked: []string{".key"}, gone: []string{".key"}},
		{name: "both linked, neither unlinked", linked: []string{".key", ".owner"}},
		{name: "both linked, key unlinked", linked: []string{".key", ".owner"}, gone: []string{".key"}},
	} {
		t.Run(c.name, func(t *testing.T) {
			d := keyDir(t)
			key, _, err := EnsureArchiveKey(d, aidOne)
			if err != nil {
				t.Fatal(err)
			}
			keyBytes, _ := os.ReadFile(key)
			if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
				t.Fatal(err)
			}
			ad := filepath.Join(d, "archive")
			purged := filepath.Join(ad, ".purged")
			if err := os.Mkdir(purged, 0o700); err != nil {
				t.Fatal(err)
			}
			for _, ext := range c.linked {
				if err := os.Link(filepath.Join(ad, aidOne+ext), filepath.Join(purged, aidOne+".20271106"+ext)); err != nil {
					t.Fatal(err)
				}
			}
			for _, ext := range c.gone {
				if err := os.Remove(filepath.Join(ad, aidOne+ext)); err != nil {
					t.Fatal(err)
				}
			}
			if err := MovePurged(d, aidOne, later); err != nil {
				t.Fatalf("the resumed move failed: %v", err)
			}
			if err := MovePurged(d, aidOne, later.Add(24*time.Hour)); err != nil {
				t.Errorf("a repeat after the move failed: %v", err)
			}
			ents, err := os.ReadDir(purged)
			if err != nil {
				t.Fatal(err)
			}
			var names []string
			for _, e := range ents {
				names = append(names, e.Name())
			}
			if strings.Join(names, ",") != aidOne+".20271106.key,"+aidOne+".20271106.owner" {
				t.Errorf("purged files %v", names)
			}
			if got, _ := os.ReadFile(filepath.Join(purged, aidOne+".20271106.key")); string(got) != string(keyBytes) {
				t.Error("the kept key changed")
			}
			for _, ext := range []string{".key", ".owner"} {
				if _, err := os.Lstat(filepath.Join(ad, aidOne+ext)); !errors.Is(err, fs.ErrNotExist) {
					t.Errorf("%s still in place: %v", ext, err)
				}
			}
		})
	}
}

// Kept files of moves started on two days are never guessed between.
func TestMovePurgedRefusesTwoStartedMoves(t *testing.T) {
	d := keyDir(t)
	if _, _, err := EnsureArchiveKey(d, aidOne); err != nil {
		t.Fatal(err)
	}
	if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
		t.Fatal(err)
	}
	ad := filepath.Join(d, "archive")
	purged := filepath.Join(ad, ".purged")
	if err := os.Mkdir(purged, 0o700); err != nil {
		t.Fatal(err)
	}
	for ext, date := range map[string]string{".key": "20271106", ".owner": "20271107"} {
		if err := os.Rename(filepath.Join(ad, aidOne+ext), filepath.Join(purged, aidOne+"."+date+ext)); err != nil {
			t.Fatal(err)
		}
	}
	err := MovePurged(d, aidOne, time.Date(2027, 11, 8, 0, 0, 0, 0, time.UTC))
	if err == nil || !strings.Contains(err.Error(), "20271106 and 20271107") {
		t.Errorf("%v", err)
	}
}

// PurgeStarted reads a move cut short, and neither an archive never
// moved nor one whose move finished.
func TestPurgeStarted(t *testing.T) {
	d := keyDir(t)
	if _, _, err := EnsureArchiveKey(d, aidOne); err != nil {
		t.Fatal(err)
	}
	if err := WriteNewOwner(d, sampleOwner(aidOne, guidOne)); err != nil {
		t.Fatal(err)
	}
	if got, err := PurgeStarted(d, aidOne); err != nil || got {
		t.Fatalf("never moved: %v %v", got, err)
	}
	ad := filepath.Join(d, "archive")
	purged := filepath.Join(ad, ".purged")
	if err := os.Mkdir(purged, 0o700); err != nil {
		t.Fatal(err)
	}
	if got, err := PurgeStarted(d, aidOne); err != nil || got {
		t.Fatalf("nothing kept: %v %v", got, err)
	}
	if err := os.Link(filepath.Join(ad, aidOne+".key"), filepath.Join(purged, aidOne+".20271106.key")); err != nil {
		t.Fatal(err)
	}
	if got, err := PurgeStarted(d, aidOne); err != nil || !got {
		t.Fatalf("key linked: %v %v", got, err)
	}
	if err := os.Remove(filepath.Join(ad, aidOne+".key")); err != nil {
		t.Fatal(err)
	}
	if got, err := PurgeStarted(d, aidOne); err != nil || !got {
		t.Fatalf("key moved, owner file in place: %v %v", got, err)
	}
	if err := MovePurged(d, aidOne, time.Date(2027, 11, 7, 0, 0, 0, 0, time.UTC)); err != nil {
		t.Fatal(err)
	}
	if got, err := PurgeStarted(d, aidOne); err != nil || got {
		t.Fatalf("moved: %v %v", got, err)
	}
}
