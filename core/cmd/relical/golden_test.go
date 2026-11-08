package main

import (
	"bytes"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
)

// The goldens run each command of 4.3 that prints a document against a
// server made of the stateful fakes (Dovecot over real Maildirs, restic
// over real repositories), reached through doveadm_bin and restic_bin as
// in production, and compare what it prints with the contract's fixture
// of that output. The fixtures' numbers, names and ids are a made-up
// server's, so the comparison is of the document, with the fixture's
// values normalised: every key at every level is the fixture's (no key
// the contract lacks, none it has left out), every value has the
// fixture's JSON type, a time is RFC 3339 UTC wherever the fixture has a
// time, and an id, a hash or a restore folder name has the form the
// fixture's has. A difference the scenario explains (a key the contract
// says appears only in another state) is named in allow, with the
// contract's reason.

func TestMain(m *testing.M) { os.Exit(testutil.MainWithFakes(m)) }

var cliFixtureDir = filepath.Join(repoRoot, "panels", "plesk", "tests", "fixtures", "contract")

// valueForms are the forms a fixture's string can have that the core's
// must keep: the first that matches the fixture's value must match the
// printed one.
var valueForms = []struct {
	name string
	re   *regexp.Regexp
}{
	{"time", regexp.MustCompile(`^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]+)?Z$`)},
	{"archive id", regexp.MustCompile(`^a[0-9a-f]{16}$`)},
	{"run id", regexp.MustCompile(`^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$`)},
	{"plan id", regexp.MustCompile(`^p[0-9a-f]{16}$`)},
	{"alarm id", regexp.MustCompile(`^al[0-9a-f]{12}$`)},
	{"sha-256", regexp.MustCompile(`^[0-9a-f]{64}$`)},
	{"folder GUID", regexp.MustCompile(`^[0-9a-f]{32}$`)},
	{"domain GUID", regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)},
	{"login", regexp.MustCompile(`^[a-z0-9][a-z0-9._+-]*@[a-z0-9.-]+$`)},
	// A restore into the source mailbox has no "of <local part>" (4.3,
	// plan 5.4 item 6); one into another mailbox names the source.
	{"restore folder of another mailbox", regexp.MustCompile(`^INBOX\.Restored archive of [^ ]+ [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9a-f]{8}(\..+)?$`)},
	{"restore folder of the same mailbox", regexp.MustCompile(`^INBOX\.Restored archive [0-9]{4}-[0-9]{2}-[0-9]{2} [0-9a-f]{8}(\..+)?$`)},
}

func formOf(s string) int {
	for i, f := range valueForms {
		if f.re.MatchString(s) {
			return i
		}
	}
	return -1
}

func decodeNumbers(t *testing.T, b []byte) any {
	t.Helper()
	var v any
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.UseNumber()
	if err := dec.Decode(&v); err != nil {
		t.Fatalf("%v: %s", err, b)
	}
	return v
}

// compareDoc lists where got is not the fixture's document want. Paths
// are keys joined by "." with "[]" for an element; allow names the paths
// where got may lack the fixture's key, hold null for its value or hold
// no element where the fixture has some.
func compareDoc(path string, got, want any, allow map[string]bool) []string {
	at := path
	if at == "" {
		at = "(document)"
	}
	if got == nil && want != nil {
		if allow[path] {
			return nil
		}
		return []string{fmt.Sprintf("%s: null, the fixture has %v", at, want)}
	}
	switch w := want.(type) {
	case nil:
		// A key the fixture shows null may hold a value (held_since of
		// a held archive).
		return nil
	case map[string]any:
		g, ok := got.(map[string]any)
		if !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has an object", at, got)}
		}
		var errs []string
		keys := map[string]bool{}
		for k := range g {
			keys[k] = true
		}
		for k := range w {
			keys[k] = true
		}
		for _, k := range sortedKeys(keys) {
			p := k
			if path != "" {
				p = path + "." + k
			}
			gv, gok := g[k]
			wv, wok := w[k]
			switch {
			case !wok:
				errs = append(errs, fmt.Sprintf("%s: printed, but the contract has no such key", p))
			case !gok:
				if !allow[p] {
					errs = append(errs, fmt.Sprintf("%s: in the contract, but not printed", p))
				}
			default:
				errs = append(errs, compareDoc(p, gv, wv, allow)...)
			}
		}
		return errs
	case []any:
		g, ok := got.([]any)
		if !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has a list", at, got)}
		}
		p := path + "[]"
		if len(g) == 0 && len(w) > 0 && !allow[p] {
			return []string{fmt.Sprintf("%s: printed no element to compare with the fixture's %d", p, len(w))}
		}
		var errs []string
		for i, ge := range g {
			if len(w) == 0 {
				break
			}
			// Each element is one of the fixture's kinds of element (a
			// guard with or without detail).
			var best []string
			for j, we := range w {
				e := compareDoc(p, ge, we, allow)
				if len(e) == 0 {
					best = nil
					break
				}
				if j == 0 || len(e) < len(best) {
					best = e
				}
			}
			for _, e := range best {
				errs = append(errs, fmt.Sprintf("element %d: %s", i, e))
			}
		}
		return errs
	case string:
		g, ok := got.(string)
		if !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has a string", at, got)}
		}
		if f := formOf(w); f >= 0 && !valueForms[f].re.MatchString(g) {
			return []string{fmt.Sprintf("%s: %q is not a %s like the fixture's %q", at, g, valueForms[f].name, w)}
		}
		return nil
	case json.Number:
		g, ok := got.(json.Number)
		if !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has a number", at, got)}
		}
		if _, err := strconv.ParseInt(w.String(), 10, 64); err == nil {
			if _, err := strconv.ParseInt(g.String(), 10, 64); err != nil {
				return []string{fmt.Sprintf("%s: %s, the fixture has an integer", at, g)}
			}
		}
		return nil
	case bool:
		if _, ok := got.(bool); !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has a boolean", at, got)}
		}
		return nil
	}
	return []string{fmt.Sprintf("%s: the fixture's %T is not understood", at, want)}
}

// golden compares what a command printed with the fixture name.
func golden(t *testing.T, name, out string, allow ...string) {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(cliFixtureDir, name))
	if err != nil {
		t.Fatal(err)
	}
	al := map[string]bool{}
	for _, a := range allow {
		al[a] = true
	}
	if errs := compareDoc("", decodeNumbers(t, []byte(out)), decodeNumbers(t, b), al); len(errs) > 0 {
		t.Errorf("%s:\n  %s\nprinted:\n%s", name, strings.Join(errs, "\n  "), out)
	}
}

// goldenResults compares each result a command printed with the one
// result of its fixture, in order.
func goldenResults(t *testing.T, out string, fixtures []string, allow ...string) {
	t.Helper()
	var rs []json.RawMessage
	if err := json.Unmarshal([]byte(out), &rs); err != nil || len(rs) != len(fixtures) {
		t.Fatalf("%d results, want %d (%v): %s", len(rs), len(fixtures), err, out)
	}
	for i, r := range rs {
		golden(t, fixtures[i], "["+string(r)+"]", allow...)
	}
}

// world is a server for the goldens: the stateful fake Dovecot with
// alice and bob of example.test, the stateful fake restic, and an
// inventory that archives example.test in mode.
type world struct {
	t        *testing.T
	root     string
	cfg      string
	invFile  string
	dv       *testutil.Dovecot
	rs       *testutil.Restic
	mailRoot string
}

// wrap writes a script that runs bin with env set: the core gives its
// children only the environment it builds itself, as in production.
func wrap(t *testing.T, name, bin string, env map[string]string) string {
	t.Helper()
	var b strings.Builder
	b.WriteString("#!/bin/sh\n")
	names := map[string]bool{}
	for k := range env {
		names[k] = true
	}
	for _, k := range sortedKeys(names) {
		fmt.Fprintf(&b, "%s='%s'\nexport %s\n", k, env[k], k)
	}
	fmt.Fprintf(&b, "exec '%s' \"$@\"\n", bin)
	p := filepath.Join(t.TempDir(), name)
	if err := os.WriteFile(p, []byte(b.String()), 0o700); err != nil {
		t.Fatal(err)
	}
	return p
}

func newWorld(t *testing.T, mode string, escrowTo []string) *world {
	t.Helper()
	w := &world{t: t, dv: testutil.NewDovecot(t, "2.3"), rs: testutil.NewRestic(t), root: t.TempDir()}
	md := w.dv.AddUser("alice@example.test", -1)
	w.dv.AddUser("bob@example.test", -1)
	w.mailRoot = filepath.Dir(filepath.Dir(filepath.Dir(md)))
	if err := os.Mkdir(filepath.Join(w.root, "keys"), 0o700); err != nil {
		t.Fatal(err)
	}
	w.invFile = filepath.Join(w.root, "inventory.json")
	w.setMode(mode)
	cat := testutil.FakeInventoryScript(t, "cat '"+w.invFile+"'")
	repo := filepath.Join(w.root, "repo")
	if err := os.Mkdir(repo, 0o700); err != nil {
		t.Fatal(err)
	}
	cfg := map[string]any{
		"version": 2, "server_id": "host.example.test", "mail_folder_prefix": "INBOX.",
		"state_dir": filepath.Join(w.root, "state"), "keys_dir": filepath.Join(w.root, "keys"),
		"restic_bin":          wrap(t, "restic", w.rs.Bin, w.rs.Env()),
		"doveadm_bin":         wrap(t, "doveadm", w.dv.Bin, w.dv.Env()),
		"roots":               map[string]any{"mail": []string{w.mailRoot}},
		"mailbox_pattern":     w.mailRoot + "/{domain}/{mailbox}/Maildir",
		"inventory_command":   []string{cat},
		"default_destination": "d",
		"destinations": map[string]any{"d": map[string]any{"repository": repo + "/{subscription}",
			"archive_repository": repo + "/_archive/{archive}", "prune": "local"}},
	}
	if escrowTo != nil {
		cfg["escrow"] = map[string]any{"recipients": escrowTo}
	}
	b, _ := json.Marshal(cfg)
	w.cfg = filepath.Join(w.root, "config.json")
	if err := os.WriteFile(w.cfg, b, 0o600); err != nil {
		t.Fatal(err)
	}
	t.Setenv("RELICAL_TEST_ENV", "1")
	return w
}

// setMode makes the inventory archive example.test in mode.
func (w *world) setMode(mode string) {
	w.t.Helper()
	sub := archivedSub()
	sub["features"] = []string{"mail"}
	sub["archive"].(map[string]any)["mode"] = mode
	b, _ := json.Marshal(map[string]any{"version": 2, "subscriptions": []any{sub}})
	if err := os.WriteFile(w.invFile, b, 0o600); err != nil {
		w.t.Fatal(err)
	}
}

func (w *world) run(args ...string) (int, string) {
	return runCLI(append([]string{"-config", w.cfg}, args...)...)
}

// want runs a command and fails the test unless it exits with code.
func (w *world) want(code int, args ...string) string {
	w.t.Helper()
	c, out := w.run(args...)
	if c != code {
		w.t.Fatalf("%q: exit %d, want %d: %s", args, c, code, out)
	}
	return out
}

func (w *world) aid() string {
	w.t.Helper()
	ms, _ := filepath.Glob(filepath.Join(w.root, "keys", "archive", "*.key"))
	if len(ms) != 1 {
		w.t.Fatalf("archive keys %v", ms)
	}
	return strings.TrimSuffix(filepath.Base(ms[0]), ".key")
}

func (w *world) paths() archive.Paths {
	return archive.Paths{Keys: filepath.Join(w.root, "keys"), State: filepath.Join(w.root, "state")}
}

func (w *world) repo() string { return filepath.Join(w.root, "repo", "_archive", w.aid()) }

// contentPath is where a run's stage holds the content of body in the
// snapshot snap.
func contentPath(snapPath, body string) string {
	h := sha256.Sum256([]byte(body))
	sha := hex.EncodeToString(h[:])
	return snapPath + "/c/" + sha[:2] + "/" + sha
}

// removalOf is the removal of the first result a command printed.
func removalOf(t *testing.T, out string) job.Removal {
	t.Helper()
	var rs []job.Result
	if err := json.Unmarshal([]byte(out), &rs); err != nil || len(rs) == 0 || rs[0].Archive == nil {
		t.Fatalf("no archive result (%v): %s", err, out)
	}
	return rs[0].Archive.Removal
}

// A copy-mode archive of example.test, from its first run to a damaged
// pack's repair: what archive, archive-status, archive-points,
// archive-list, archive-restore (into another mailbox, into the same
// one, and short of three contents), archive-rebuild --dry-run,
// archive-purge --dry-run, archive-repair (dry run and run), report and
// usage print is the contract's document.
func TestGoldenCopyArchive(t *testing.T) {
	w := newWorld(t, "copy", nil)
	old := time.Now().Add(-60 * 24 * time.Hour).Truncate(time.Second)
	base := map[string]string{}
	for _, m := range []struct{ login, folder, body, flags string }{
		{"alice@example.test", "INBOX", "one\n", ""},
		{"alice@example.test", "INBOX", "two\n", "S"},
		{"alice@example.test", "INBOX", "five\n", "S"},
		{"alice@example.test", "INBOX.Sent", "three\n", "S"},
		{"bob@example.test", "INBOX", "four\n", ""},
	} {
		base[m.body] = w.dv.Deliver(m.login, m.folder, testutil.Mail{Body: m.body, Received: old, Flags: m.flags})
	}

	// archive --due: the lifecycle evaluation records the interval, so
	// archive-status has interval_hours and next_due.
	out := w.want(0, "archive", "--due")
	// No clock check in copy mode (4.3: "a run that made no clock check
	// leaves the key out"); the note is printed only when there is one.
	goldenResults(t, out, []string{"cli/archive.json"}, "[].note", "[].archive.clock_skew_seconds")
	if rm := removalOf(t, out); rm.State != "skipped" || rm.Reason != "mode is copy" {
		t.Errorf("removal in copy mode: %+v", rm)
	}
	aid := w.aid()
	// The archive made by that run is recorded by the next evaluation;
	// it is not due again, so nothing is copied.
	if out := w.want(0, "archive", "--due"); strings.TrimSpace(out) != "[]" {
		t.Fatalf("a second archive --due copied: %s", out)
	}

	golden(t, "cli/archive-status.json", w.want(0, "archive-status", "--domain", "example.test"),
		// No alarm is open (the fixture's is the integrity alarm).
		"alarms[]")
	golden(t, "cli/archive-points.json", w.want(0, "archive-points", "--archive", aid, "--from", "1"))
	// Every archive, not only the held ones: a held archive is made by
	// the hold debounce of days; its entry is the same document. No
	// other archive carries this binding.
	golden(t, "cli/archive-list-held.json", w.want(0, "archive-list"), "[].duplicate_of[]")
	golden(t, "cli/archive-restore.json", w.want(0, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "bob@example.test",
		"--request", "20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b"))
	inbox := w.dv.FolderGUID("alice@example.test", "INBOX")
	golden(t, "cli/archive-restore-inbox.json", w.want(0, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "alice@example.test",
		"--folder-guid", inbox, "--since", strconv.FormatInt(old.Add(-time.Hour).Unix(), 10)))
	// One run wrote no checkpoint (every checkpoint_every_batches
	// batches): checkpoint is null (4.3).
	golden(t, "cli/archive-rebuild-dry-run.json", w.want(0, "archive-rebuild", "--domain", "example.test", "--dry-run"), "checkpoint")
	// The archive is active: held_since and purge_due are null, and the
	// first guard refuses.
	golden(t, "cli/archive-purge-dry-run.json", w.want(0, "archive-purge", "--archive", aid, "--dry-run"), "held_since", "purge_due")
	// No archive is held.
	golden(t, "usage.json", w.want(0, "usage"), "held_archives[]")

	// alice deletes "two": its archived copy becomes the only one.
	w.dv.Delete("alice@example.test", "INBOX", base["two\n"])
	w.want(0, "archive", "--domain", "example.test")

	// Damage the blobs of "one" and "two" (one pack): a restore of
	// alice's INBOX is short of them (exit 1, the document and the
	// error; the fake restic leaves a damaged file out of a restore, so
	// they are missing from the snapshot); an integrity alarm that names
	// the pack is repaired.
	snap := w.rs.Snapshots(w.repo())[0]
	var pack string
	for _, body := range []string{"one\n", "two\n"} {
		p := contentPath(snap.Paths[0], body)
		pack = w.rs.PackOf(w.repo(), snap.ID, p)
		w.rs.CorruptBlob(w.repo(), w.rs.BlobOf(w.repo(), snap.ID, p))
	}
	out = w.want(1, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "alice@example.test", "--folder-guid", inbox)
	golden(t, "cli/archive-restore-partial.json", out)
	var partial archive.RestoreResult
	if err := json.Unmarshal([]byte(out), &partial); err != nil || len(partial.NotRestored) != 2 || partial.Messages != 1 ||
		partial.NotRestored[0].Reason != "missing from snapshot" || !strings.HasPrefix(partial.Error, "2 of 3 messages were not restored") {
		t.Errorf("not the partial restore of the two damaged contents (%v): %s", err, out)
	}
	if _, err := index.NewWriter(w.paths().Index(aid)).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: time.Now().Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	golden(t, "cli/archive-status.json", w.want(0, "archive-status", "--archive", aid))
	// A backup gives the report its rows; the next archive run counts
	// the open alarm in summary.json, and the report names it critical.
	// No subscription is skipped.
	w.want(0, "backup", "--all")
	w.want(0, "archive", "--domain", "example.test")
	golden(t, "report.json", w.want(0, "report"), "skipped[]")
	// bob's mailbox has no damaged content, so no lost one.
	golden(t, "cli/archive-repair-dry-run.json", w.want(0, "archive-repair", "--archive", aid, "--dry-run"), "mailboxes[].lost[]")
	golden(t, "cli/archive-repair.json", w.want(0, "archive-repair", "--archive", aid, "--actor", "admin"), "mailboxes[].lost[]")
}

// A copy-and-delete archive of example.test: its first run waits for the
// grace period and escrows the new key, then removal stops at a failed
// expunge, and a clean-up plans and removes the rest. What archive (and
// its escrow result), archive-status, archive --dry-run and
// archive-cleanup (dry run and run) print is the contract's document.
func TestGoldenCopyDeleteArchive(t *testing.T) {
	root := testutil.PlainTempDir(t)
	rcpt, _ := identity(t, root)
	w := newWorld(t, "copy-delete", []string{rcpt})
	now := time.Now()
	old := now.Add(-60 * 24 * time.Hour).Truncate(time.Second)
	for _, m := range []struct{ login, folder, body, flags string }{
		{"alice@example.test", "INBOX", "one\n", "S"},
		{"alice@example.test", "INBOX", "two\n", "FS"},
		{"alice@example.test", "INBOX.Sent", "three\n", "S"},
		{"bob@example.test", "INBOX", "four\n", "S"},
		{"bob@example.test", "INBOX", "five\n", "S"},
	} {
		w.dv.Deliver(m.login, m.folder, testutil.Mail{Body: m.body, Received: old, Flags: m.flags})
	}
	t.Setenv("RELICAL_TEST_NOW", strconv.FormatInt(now.Unix(), 10))

	out := w.want(0, "archive", "--domain", "example.test")
	goldenResults(t, out, []string{"cli/archive-grace.json", "cli/escrow.json"})
	if rm := removalOf(t, out); rm.State != "grace" || rm.Candidates == 0 {
		t.Errorf("the first run does not wait for its grace: %+v", rm)
	}
	golden(t, "cli/archive-status-grace.json", w.want(0, "archive-status", "--domain", "example.test"),
		// archive --domain runs no lifecycle evaluation, which records
		// the interval (4.3); no alarm is open.
		"interval_hours", "next_due", "alarms[]")
	golden(t, "cli/archive-dry-run.json", w.want(0, "archive", "--domain", "example.test", "--dry-run"),
		// capped_at appears only when the removal cap applies.
		"mailboxes[].capped_at")

	// The grace has passed; bob's expunge fails, which stops removal.
	t.Setenv("RELICAL_TEST_NOW", strconv.FormatInt(now.Add(25*time.Hour).Unix(), 10))
	w.dv.Fault(dovecotmodel.Fault{Command: "expunge", Login: "bob@example.test", Exit: 75,
		Stderr: "doveadm(bob@example.test): Error: Mailbox INBOX: Timed out", Times: 1})
	out = w.want(0, "archive", "--domain", "example.test")
	goldenResults(t, out, []string{"cli/archive-stopped.json"})
	if rm := removalOf(t, out); rm.State != "stopped" || rm.Removed == 0 || !strings.Contains(rm.Reason, "bob@example.test") {
		t.Errorf("not the stop at bob's expunge: %+v", rm)
	}

	before := strconv.FormatInt(now.Add(-2*24*time.Hour).Unix(), 10)
	out = w.want(0, "archive-cleanup", "--domain", "example.test", "--before", before, "--dry-run")
	golden(t, "cli/archive-cleanup-dry-run.json", out)
	var plan struct {
		Plan string `json:"plan"`
	}
	if err := json.Unmarshal([]byte(out), &plan); err != nil {
		t.Fatal(err)
	}
	out = w.want(0, "archive-cleanup", "--domain", "example.test", "--plan", plan.Plan, "--confirm", "example.test")
	goldenResults(t, out, []string{"cli/archive-cleanup.json"})
	if rm := removalOf(t, out); rm.State != "done" || rm.Plan != plan.Plan || rm.Removed == 0 {
		t.Errorf("not the clean-up's removal: %+v", rm)
	}
}

// compareDoc finds each kind of difference the goldens rely on, and
// passes the fixture itself and a document that differs only in values.
func TestCompareDocFindsEachDifference(t *testing.T) {
	want := `{"archive": "a3f9c2e17b4d5a608", "time": "2026-11-06T03:41:12Z", "n": 4, "pct": 100.0, "ok": true, "held": null,
		"restored_to": "INBOX.Restored archive 2026-11-06 9c3e5a7b",
		"list": [{"guard": "repo-id", "ok": true}, {"guard": "x", "ok": false, "detail": "d"}], "empty": []}`
	for _, c := range []struct {
		got   string
		allow []string
		diff  string
	}{
		{want, nil, ""},
		{`{"archive": "a0123456789abcdef", "time": "2026-11-08T13:25:40.682066412Z", "n": 7, "pct": 98.5, "ok": false, "held": "2026-01-01T00:00:00Z",
			"restored_to": "INBOX.Restored archive 2027-01-02 0a1b2c3d", "list": [{"guard": "a", "ok": true}, {"guard": "b", "ok": true, "detail": "e"}], "empty": ["w"]}`, nil, ""},
		{`{"archive": "a0123456789abcdef", "time": "2026-11-06T03:41:12Z", "n": 4, "pct": 100, "ok": true, "held": null,
			"restored_to": "INBOX.Restored archive 2026-11-06 9c3e5a7b", "list": [], "empty": []}`, []string{"list[]"}, ""},
		{strings.Replace(want, `"n": 4,`, `"n": 4, "extra": 1,`, 1), nil, "extra: printed, but the contract has no such key"},
		{strings.Replace(want, `"n": 4,`, ``, 1), nil, "n: in the contract, but not printed"},
		{strings.Replace(want, `"n": 4,`, ``, 1), []string{"n"}, ""},
		{strings.Replace(want, `"n": 4,`, `"n": "4",`, 1), nil, "n: string, the fixture has a number"},
		{strings.Replace(want, `"n": 4,`, `"n": 4.5,`, 1), nil, "n: 4.5, the fixture has an integer"},
		{strings.Replace(want, `"2026-11-06T03:41:12Z"`, `"2026-11-06 03:41:12"`, 1), nil, `time: "2026-11-06 03:41:12" is not a time`},
		{strings.Replace(want, `"a3f9c2e17b4d5a608"`, `"a123"`, 1), nil, `archive: "a123" is not a archive id`},
		{strings.Replace(want, `Restored archive 2026`, `Restored archive of alice 2026`, 1), nil, "restored_to: \"INBOX.Restored archive of alice 2026-11-06 9c3e5a7b\" is not a restore folder of the same mailbox"},
		{strings.Replace(want, `"ok": true, "held"`, `"ok": null, "held"`, 1), nil, "ok: null, the fixture has true"},
		{strings.Replace(want, `{"guard": "repo-id", "ok": true}`, `{"guard": "repo-id", "ok": true, "why": 1}`, 1), nil, "list[].why: printed, but the contract has no such key"},
		{strings.Replace(want, `"list": [{"guard": "repo-id", "ok": true}, {"guard": "x", "ok": false, "detail": "d"}]`, `"list": []`, 1), nil, "list[]: printed no element"},
		{strings.Replace(want, `"empty": []`, `"empty": null`, 1), nil, "empty: null, the fixture has []"},
	} {
		al := map[string]bool{}
		for _, a := range c.allow {
			al[a] = true
		}
		errs := strings.Join(compareDoc("", decodeNumbers(t, []byte(c.got)), decodeNumbers(t, []byte(want)), al), "\n")
		if (c.diff == "") != (errs == "") || !strings.Contains(errs, c.diff) {
			t.Errorf("%s\nallow %q: found %q, want %q", c.got, c.allow, errs, c.diff)
		}
	}
}
