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
// fixture's has. A value that is a constant of the contract (a unit, an
// action, a state, a guard, a reason, a cause) must be the fixture's;
// see contractConstants. A difference the scenario explains (a key the
// contract says appears only in another state, or another value of a
// constant's enum) is named in the golden's options, with the contract's
// reason.

func TestMain(m *testing.M) {
	if os.Getenv(childVar) != "" {
		// The test binary started again as relical in a process of its
		// own (startChild).
		os.Exit(runChild())
	}
	os.Exit(testutil.MainWithFakes(m))
}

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

// match says where a document may differ from its fixture. Paths are
// keys joined by "." with "[]" for an element. allow names the paths
// where the document may lack the fixture's key, hold null for its value
// or hold no element where the fixture has some. exact names the paths
// whose string is a contract constant: the document's must be the
// fixture's value or one of the alternatives listed with the path.
type match struct {
	allow map[string]bool
	exact map[string][]string
}

// compareDoc lists where got is not the fixture's document want.
func compareDoc(path string, got, want any, m match) []string {
	at := path
	if at == "" {
		at = "(document)"
	}
	if got == nil && want != nil {
		if m.allow[path] {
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
				if !m.allow[p] {
					errs = append(errs, fmt.Sprintf("%s: in the contract, but not printed", p))
				}
			default:
				errs = append(errs, compareDoc(p, gv, wv, m)...)
			}
		}
		return errs
	case []any:
		g, ok := got.([]any)
		if !ok {
			return []string{fmt.Sprintf("%s: %T, the fixture has a list", at, got)}
		}
		p := path + "[]"
		if len(g) == 0 && len(w) > 0 && !m.allow[p] {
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
				e := compareDoc(p, ge, we, m)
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
		if alts, ok := m.exact[path]; ok {
			if g == w {
				return nil
			}
			for _, a := range alts {
				if g == a {
					return nil
				}
			}
			msg := fmt.Sprintf("%s: %q, the contract has %q", at, g, w)
			for _, a := range alts {
				if a != w {
					msg += fmt.Sprintf(" or %q", a)
				}
			}
			return []string{msg}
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

// contractConstants are the paths, in the documents the goldens
// compare, whose fixture value is a constant of the contract (a unit, an
// action, a state, a guard, a reason or a cause of 4.3 and 4.4) rather
// than a value of the sample server: the printed value must be the
// fixture's, or an alternative of the contract's enum that the golden
// names with the scenario's reason.
var contractConstants = []string{
	"[].unit", "[].action", "[].archive.removal.state",
	"[].state", "[].held_reason", "[].destination_owner", "[].account.type",
	"unit", "state", "mode", "stored_bytes_method", "alarms[].kind",
	"guards[].guard", "not_restored[].reason", "mailboxes[].lost[].cause",
	"format", "domains[].account.type", "domains[].archive.state", "domains[].archive.mode",
	"domains[].archive.stored_bytes_method", "domains[].archive.destination_owner",
	"domains[].archive.blocked_reason", "domains[].archive.enabled_by[]", "domains[].archive.frozen_by[]",
	"held_archives[].state", "held_archives[].held_reason", "held_archives[].destination_owner",
	"held_archives[].last_account.type", "subscriptions[].account.type", "subscriptions[].panel_status",
	"subscriptions[].backup.destination_owner", "subscriptions[].backup.units[]", "archives[].state",
}

// golden compares what a command printed with the fixture name. Each of
// opts is either a path the document may lack (see match.allow) or
// "path=value", an alternative value of a contract constant at path.
func golden(t *testing.T, name, out string, opts ...string) {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(cliFixtureDir, name))
	if err != nil {
		t.Fatal(err)
	}
	m := match{allow: map[string]bool{}, exact: map[string][]string{}}
	for _, c := range contractConstants {
		m.exact[c] = nil
	}
	for _, o := range opts {
		if p, v, ok := strings.Cut(o, "="); ok {
			if _, ok := m.exact[p]; !ok {
				t.Fatalf("%s: an alternative for %s, which is not a contract constant", name, p)
			}
			m.exact[p] = append(m.exact[p], v)
			continue
		}
		m.allow[o] = true
	}
	if errs := compareDoc("", decodeNumbers(t, []byte(out)), decodeNumbers(t, b), m); len(errs) > 0 {
		t.Errorf("%s:\n  %s\nprinted:\n%s", name, strings.Join(errs, "\n  "), out)
	}
}

// goldenResults compares each result a command printed with the one
// result of its fixture, in order.
func goldenResults(t *testing.T, out string, fixtures []string, opts ...string) {
	t.Helper()
	var rs []json.RawMessage
	if err := json.Unmarshal([]byte(out), &rs); err != nil || len(rs) != len(fixtures) {
		t.Fatalf("%d results, want %d (%v): %s", len(rs), len(fixtures), err, out)
	}
	for i, r := range rs {
		golden(t, fixtures[i], "["+string(r)+"]", opts...)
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
	// The archive's first run makes its weekly check, so its stored
	// size is restic's raw-data statistic (4.4), not the packed sum.
	const rawData = "stored_bytes_method=raw-data"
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
		"alarms[]", rawData)
	golden(t, "cli/archive-points.json", w.want(0, "archive-points", "--archive", aid, "--from", "1"))
	// Every archive, not only the held ones: a held archive is made by
	// the hold debounce of days; its entry is the same document. No
	// other archive carries this binding.
	golden(t, "cli/archive-list-held.json", w.want(0, "archive-list"), "[].duplicate_of[]")
	restoredTo := func(out string) string {
		var r archive.RestoreResult
		if err := json.Unmarshal([]byte(out), &r); err != nil || r.RestoredTo == "" {
			t.Fatalf("no restore folder (%v): %s", err, out)
		}
		return r.RestoredTo
	}
	out = w.want(0, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "bob@example.test",
		"--request", "20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b")
	golden(t, "cli/archive-restore.json", out)
	toBob := restoredTo(out)
	inbox := w.dv.FolderGUID("alice@example.test", "INBOX")
	out = w.want(0, "archive-restore", "--domain", "example.test", "--from", "1", "--into", "alice@example.test",
		"--folder-guid", inbox, "--since", strconv.FormatInt(old.Add(-time.Hour).Unix(), 10))
	golden(t, "cli/archive-restore-inbox.json", out)
	toAlice := restoredTo(out)
	// One run wrote no checkpoint (every checkpoint_every_batches
	// batches): checkpoint is null (4.3).
	golden(t, "cli/archive-rebuild-dry-run.json", w.want(0, "archive-rebuild", "--domain", "example.test", "--dry-run"), "checkpoint")
	// The archive is active: held_since and purge_due are null, and
	// the guards that need a held archive past its hold fail, each with
	// its detail (the fixture's only failed guard is
	// no-live-name-or-account-match).
	golden(t, "cli/archive-purge-dry-run.json", w.want(0, "archive-purge", "--archive", aid, "--dry-run"), "held_since", "purge_due",
		"guards[].guard=held-past-hold", "guards[].guard=not-in-inventory", "guards[].guard=no-snapshot-after-hold")
	// No archive is held.
	golden(t, "usage.json", w.want(0, "usage"), "held_archives[]", "domains[].archive.stored_bytes_method=raw-data")

	// alice deletes "two", and both mailboxes delete their restore
	// folders, which hold the restored copies of it: its archived copy
	// becomes the only one.
	w.dv.Delete("alice@example.test", "INBOX", base["two\n"])
	w.dv.DeleteFolder("bob@example.test", toBob)
	w.dv.DeleteFolder("alice@example.test", toAlice)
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
	// The fake restic leaves a damaged file out of a restore, so the
	// reason is the contract's "missing from snapshot".
	golden(t, "cli/archive-restore-partial.json", out, "not_restored[].reason=missing from snapshot")
	var partial archive.RestoreResult
	if err := json.Unmarshal([]byte(out), &partial); err != nil || len(partial.NotRestored) != 2 || partial.Messages != 1 ||
		partial.NotRestored[0].Reason != "missing from snapshot" || !strings.HasPrefix(partial.Error, "2 of 3 messages were not restored") {
		t.Errorf("not the partial restore of the two damaged contents (%v): %s", err, out)
	}
	if _, err := index.NewWriter(w.paths().Index(aid)).Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: time.Now().Unix(),
		Detail: []byte(`{"detail":"the check found 1 damaged pack","packs":["` + pack + `"]}`)}); err != nil {
		t.Fatal(err)
	}
	golden(t, "cli/archive-status.json", w.want(0, "archive-status", "--archive", aid), rawData)
	// A backup gives the report its rows; the next archive run counts
	// the open alarm in summary.json, and the report names it critical.
	// No subscription is skipped.
	w.want(0, "backup", "--all")
	w.want(0, "archive", "--domain", "example.test")
	golden(t, "report.json", w.want(0, "report"), "skipped[]")
	// "two" has no live message left, so it is alice's one lost content
	// (cause "deleted": she deleted it); bob's mailbox has no lost one.
	for _, c := range []struct {
		fixture string
		mode    []string
	}{
		{"cli/archive-repair-dry-run.json", []string{"--dry-run"}},
		{"cli/archive-repair.json", []string{"--actor", "admin"}},
	} {
		out := w.want(0, append([]string{"archive-repair", "--archive", aid}, c.mode...)...)
		golden(t, c.fixture, out, "mailboxes[].lost[]")
		var rep archive.RepairResult
		if err := json.Unmarshal([]byte(out), &rep); err != nil || rep.Total.Lost != 1 || len(rep.Mailboxes) != 2 ||
			len(rep.Mailboxes[0].Lost) != 1 || rep.Mailboxes[0].Lost[0].Cause != "deleted" {
			t.Errorf("not alice's deleted content as the one lost (%v): %s", err, out)
		}
	}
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
	golden(t, "cli/archive-dry-run.json", w.want(0, "archive", "--domain", "example.test", "--dry-run"))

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
		exact map[string][]string
		diff  string
	}{
		{want, nil, nil, ""},
		{`{"archive": "a0123456789abcdef", "time": "2026-11-08T13:25:40.682066412Z", "n": 7, "pct": 98.5, "ok": false, "held": "2026-01-01T00:00:00Z",
			"restored_to": "INBOX.Restored archive 2027-01-02 0a1b2c3d", "list": [{"guard": "a", "ok": true}, {"guard": "b", "ok": true, "detail": "e"}], "empty": ["w"]}`, nil, nil, ""},
		{`{"archive": "a0123456789abcdef", "time": "2026-11-06T03:41:12Z", "n": 4, "pct": 100, "ok": true, "held": null,
			"restored_to": "INBOX.Restored archive 2026-11-06 9c3e5a7b", "list": [], "empty": []}`, []string{"list[]"}, nil, ""},
		{strings.Replace(want, `"n": 4,`, `"n": 4, "extra": 1,`, 1), nil, nil, "extra: printed, but the contract has no such key"},
		{strings.Replace(want, `"n": 4,`, ``, 1), nil, nil, "n: in the contract, but not printed"},
		{strings.Replace(want, `"n": 4,`, ``, 1), []string{"n"}, nil, ""},
		{strings.Replace(want, `"n": 4,`, `"n": "4",`, 1), nil, nil, "n: string, the fixture has a number"},
		{strings.Replace(want, `"n": 4,`, `"n": 4.5,`, 1), nil, nil, "n: 4.5, the fixture has an integer"},
		{strings.Replace(want, `"2026-11-06T03:41:12Z"`, `"2026-11-06 03:41:12"`, 1), nil, nil, `time: "2026-11-06 03:41:12" is not a time`},
		{strings.Replace(want, `"a3f9c2e17b4d5a608"`, `"a123"`, 1), nil, nil, `archive: "a123" is not a archive id`},
		{strings.Replace(want, `Restored archive 2026`, `Restored archive of alice 2026`, 1), nil, nil, "restored_to: \"INBOX.Restored archive of alice 2026-11-06 9c3e5a7b\" is not a restore folder of the same mailbox"},
		{strings.Replace(want, `"ok": true, "held"`, `"ok": null, "held"`, 1), nil, nil, "ok: null, the fixture has true"},
		{strings.Replace(want, `{"guard": "repo-id", "ok": true}`, `{"guard": "repo-id", "ok": true, "why": 1}`, 1), nil, nil, "list[].why: printed, but the contract has no such key"},
		{strings.Replace(want, `"list": [{"guard": "repo-id", "ok": true}, {"guard": "x", "ok": false, "detail": "d"}]`, `"list": []`, 1), nil, nil, "list[]: printed no element"},
		{strings.Replace(want, `"empty": []`, `"empty": null`, 1), nil, nil, "empty: null, the fixture has []"},
		// A contract constant must be the fixture's value or a named
		// alternative of its enum.
		{strings.Replace(want, `"repo-id"`, `"repo-identity"`, 1), nil, map[string][]string{"list[].guard": nil}, `list[].guard: "repo-identity", the contract has "repo-id"`},
		{strings.Replace(want, `{"guard": "repo-id", "ok": true}, {"guard": "x", "ok": false, "detail": "d"}`, `{"guard": "x", "ok": false, "detail": "d"}, {"guard": "repo-id", "ok": true}`, 1),
			nil, map[string][]string{"list[].guard": nil}, ""},
		{strings.Replace(want, `"repo-id"`, `"not-in-inventory"`, 1), nil, map[string][]string{"list[].guard": {"not-in-inventory"}}, ""},
		{strings.Replace(want, `"repo-id"`, `"held-past-hold"`, 1), nil, map[string][]string{"list[].guard": {"not-in-inventory"}}, `list[].guard: "held-past-hold", the contract has "repo-id"`},
	} {
		al := map[string]bool{}
		for _, a := range c.allow {
			al[a] = true
		}
		errs := strings.Join(compareDoc("", decodeNumbers(t, []byte(c.got)), decodeNumbers(t, []byte(want)), match{allow: al, exact: c.exact}), "\n")
		if (c.diff == "") != (errs == "") || !strings.Contains(errs, c.diff) {
			t.Errorf("%s\nallow %q: found %q, want %q", c.got, c.allow, errs, c.diff)
		}
	}
}
