// Package contract checks the core against the shared fixtures of the
// contract (docs/contract/0.4.0.md, fixtures in
// panels/plesk/tests/fixtures/contract/), which the extension's
// ContractFixturesTest reads as well. It runs in `make test`; the golden
// outputs of the commands are in core/cmd/relical (golden_test.go).
//
// Every fixture the core reads or prints is listed in coreFixtures with
// the strict decoding of the struct the core uses for it.
//
//	cd core && go test -count=1 -v ./internal/contract/
package contract

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/escrow"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
)

var fixtureDir = filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "contract")

type coreFixture struct {
	// decode decodes the fixture strictly into the struct the core uses
	// for it.
	decode func(t *testing.T, b []byte) error
}

// coreFixtures are the fixtures of the core's input and output. The api/
// fixtures and the two settings files are the extension's alone (the core
// never reads them) and are checked by ContractFixturesTest only.
var coreFixtures = map[string]coreFixture{
	"config.json":                      {decode: loadConfig},
	"config-jobs.json":                 {decode: loadConfigWithJobs},
	"config-jobs-runs.json":            {decode: loadConfigWithRuns},
	"config-folder.json":               {decode: loadConfig},
	"inventory.json":                   {decode: loadInventory},
	"report.json":                      {decode: decodeInto[job.Report]},
	"report-jobs.json":                 {decode: decodeInto[job.Report]},
	"report-jobs-runs.json":            {decode: decodeInto[job.Report]},
	"usage.json":                       {decode: decodeInto[job.Usage]},
	"escrow-record.json":               {decode: decodeInto[escrow.Record]},
	"cli/archive.json":                 {decode: decodeInto[[]job.Result]},
	"cli/archive-dry-run.json":         {decode: decodeInto[archive.DryRun]},
	"cli/archive-stopped.json":         {decode: decodeInto[[]job.Result]},
	"cli/archive-grace.json":           {decode: decodeInto[[]job.Result]},
	"cli/archive-status.json":          {decode: decodeInto[archive.Status]},
	"cli/archive-status-grace.json":    {decode: decodeInto[archive.Status]},
	"cli/archive-points.json":          {decode: decodeInto[archive.Points]},
	"cli/archive-restore.json":         {decode: decodeInto[archive.RestoreResult]},
	"cli/archive-restore-partial.json": {decode: decodeInto[archive.RestoreResult]},
	"cli/archive-restore-inbox.json":   {decode: decodeInto[archive.RestoreResult]},
	"cli/archive-list-held.json":       {decode: decodeInto[[]archive.ListEntry]},
	"cli/archive-cleanup-dry-run.json": {decode: decodeInto[archive.CleanupPlan]},
	"cli/archive-cleanup.json":         {decode: decodeInto[[]job.Result]},
	"cli/archive-purge-dry-run.json":   {decode: decodeInto[archive.PurgeCheck]},
	"cli/archive-rebuild-dry-run.json": {decode: decodeInto[archive.RebuildResult]},
	"cli/archive-repair-dry-run.json":  {decode: decodeInto[archive.RepairResult]},
	"cli/archive-repair.json":          {decode: decodeInto[archive.RepairResult]},
	"cli/escrow.json":                  {decode: decodeInto[[]job.Result]},
	"cli/status-job.json":              {decode: decodeInto[job.State]},
	"cli/next-runs.json":               {decode: decodeInto[job.NextRuns]},
	"cli/commands.json":                {decode: commandsAreTheCores},
}

// commandsDoc is what `relical commands` prints (core/cmd/relical,
// commandsDoc there; a main package cannot be imported).
type commandsDoc struct {
	Commands map[string]struct {
		Flags []string `json:"flags"`
		Bool  []string `json:"bool"`
	} `json:"commands"`
}

// commandsAreTheCores decodes the fixture strictly and compares it with
// core-commands.json, which TestCommandsFixture (core/cmd/relical) pins
// byte for byte to the output of `relical commands`.
func commandsAreTheCores(t *testing.T, b []byte) error {
	var want, got commandsDoc
	if err := strict(b, &want); err != nil {
		return err
	}
	core, err := os.ReadFile(filepath.Join(fixtureDir, "..", "core-commands.json"))
	if err != nil {
		return err
	}
	if err := strict(core, &got); err != nil {
		return err
	}
	if g, w := encode(t, got), encode(t, want); !bytes.Equal(g, w) {
		return fmt.Errorf("core-commands.json:\n%s\nis not the contract's:\n%s", g, w)
	}
	return nil
}

// extensionFixtures are read by the extension only.
var extensionFixtures = map[string]bool{
	"subscription-settings.json": true,
	"domain-settings.json":       true,
	"record-recovery.json":       true,
	"record-settings.json":       true,
	"record-held.json":           true,
	"record-own-schedule.json":   true,
	"record-run.json":            true,
}

func read(t *testing.T, name string) []byte {
	t.Helper()
	b, err := os.ReadFile(filepath.Join(fixtureDir, name))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

// strict decodes b into v, refusing unknown fields and trailing data, as
// the core decodes its configuration and inventory.
func strict(b []byte, v any) error {
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return err
	}
	if _, err := dec.Token(); err != io.EOF {
		return errors.New("unexpected data after the JSON value")
	}
	return nil
}

func decodeInto[T any](_ *testing.T, b []byte) error {
	var v T
	return strict(b, &v)
}

// loadConfig loads b as /etc/relical/config.json through config.Load.
func loadConfig(t *testing.T, b []byte) error {
	_, err := loadConfigFile(t, b)
	return err
}

// loadConfigWithJobs loads b through config.Load and requires its jobs:
// the config of a server with one destination record and one job, which
// the extension renders exactly (S1-E2).
func loadConfigWithJobs(t *testing.T, b []byte) error {
	cfg, err := loadConfigFile(t, b)
	if err != nil {
		return err
	}
	if len(cfg.Jobs) == 0 {
		return errors.New("the config has no jobs")
	}
	return nil
}

// loadConfigWithRuns loads b through config.Load and requires jobs on
// their own Runs, each with its runs_since: the config of a server with
// several jobs (slice 2, "Runs in the configuration").
func loadConfigWithRuns(t *testing.T, b []byte) error {
	cfg, err := loadConfigFile(t, b)
	if err != nil {
		return err
	}
	if len(cfg.Jobs) < 2 {
		return errors.New("the config has fewer than two jobs")
	}
	for _, j := range cfg.Jobs {
		if j.Runs == nil {
			return fmt.Errorf("job %s has no runs", j.ID)
		}
		if _, ok := j.RunsSinceTime(); !ok {
			return fmt.Errorf("job %s has no runs_since", j.ID)
		}
	}
	return nil
}

// The jobs of the two job configs decode strictly into config.Job and
// encode back to exactly the fixture's jobs: config.Job carries every key
// the extension writes and no other, runs_since included where it is set.
func TestConfigJobsRoundTrip(t *testing.T) {
	for _, name := range []string{"config-jobs.json", "config-jobs-runs.json"} {
		var doc struct {
			Jobs json.RawMessage `json:"jobs"`
		}
		if err := json.Unmarshal(read(t, name), &doc); err != nil {
			t.Fatal(err)
		}
		out, err := roundTrip[[]config.Job](doc.Jobs)
		if err != nil {
			t.Errorf("%s: %v", name, err)
			continue
		}
		var want, got any
		if err := json.Unmarshal(doc.Jobs, &want); err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(out, &got); err != nil {
			t.Fatal(err)
		}
		if !reflect.DeepEqual(got, want) {
			t.Errorf("%s: config.Job encodes the jobs as\n%s\nthe fixture's jobs are\n%s", name, out, doc.Jobs)
		}
	}
}

// The configs with jobs take the inventory from inventory_command, never
// from a static subscriptions list: only under inventory_command does the
// core refuse a key without an owner file, so a job never backs up into,
// or thins, the repository of an earlier subscription of the same name
// ("A re-created subscription in a job").
func TestJobConfigsTakeTheInventoryFromTheCommand(t *testing.T) {
	for _, name := range []string{"config-jobs.json", "config-jobs-runs.json"} {
		doc := object(t, read(t, name))
		if _, ok := doc["subscriptions"]; ok {
			t.Errorf("%s has a subscriptions key", name)
		}
		cmd, ok := doc["inventory_command"].([]any)
		if !ok || len(cmd) == 0 {
			t.Errorf("%s: inventory_command %v", name, doc["inventory_command"])
		}
		cfg, err := loadConfigFile(t, read(t, name))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		if len(cfg.InventoryCommand) == 0 || cfg.HasStaticInventory() || len(cfg.Jobs) == 0 {
			t.Errorf("%s: inventory_command %q, static inventory %v, %d jobs", name, cfg.InventoryCommand, cfg.HasStaticInventory(), len(cfg.Jobs))
		}
	}
}

func loadConfigFile(t *testing.T, b []byte) (*config.Config, error) {
	t.Helper()
	p := filepath.Join(t.TempDir(), "config.json")
	if err := os.WriteFile(p, b, 0o600); err != nil {
		t.Fatal(err)
	}
	return config.Load(p)
}

// loadInventory runs inventory.Load with an inventory_command that prints
// b, under the contract config without its 0.3.0 keys.
func loadInventory(t *testing.T, b []byte) error {
	_, err := loadInventoryDoc(t, b)
	return err
}

func loadInventoryDoc(t *testing.T, b []byte) (inventory.Inventory, error) {
	t.Helper()
	cat, err := exec.LookPath("cat")
	if err != nil || !config.CleanAbs(cat) {
		t.Fatalf("cat: %q %v", cat, err)
	}
	out := filepath.Join(t.TempDir(), "inventory.json")
	if err := os.WriteFile(out, b, 0o600); err != nil {
		t.Fatal(err)
	}
	doc := object(t, read(t, "config.json"))
	stripConfig(doc)
	doc["inventory_command"] = []string{cat, out}
	cfg, err := loadConfigFile(t, encode(t, doc))
	if err != nil {
		t.Fatalf("the contract config without its 0.3.0 keys: %v", err)
	}
	return inventory.Load(context.Background(), cfg)
}

func object(t *testing.T, b []byte) map[string]any {
	t.Helper()
	var m map[string]any
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.UseNumber()
	if err := dec.Decode(&m); err != nil {
		t.Fatal(err)
	}
	return m
}

func encode(t *testing.T, v any) []byte {
	t.Helper()
	b, err := json.Marshal(v)
	if err != nil {
		t.Fatal(err)
	}
	return b
}

func sub(m map[string]any, key string) map[string]any {
	v, _ := m[key].(map[string]any)
	return v
}

// stripConfig removes the keys 4.1 adds, leaving a 0.2.x configuration.
func stripConfig(doc map[string]any) {
	delete(doc, "archive")
	delete(doc, "escrow")
	delete(sub(doc, "retention"), "last")
	for _, d := range sub(doc, "destinations") {
		if d, ok := d.(map[string]any); ok {
			delete(d, "archive_repository")
			delete(d, "owner")
		}
	}
}

// stripInventory removes the keys 4.2 adds, leaving a 0.2.1 inventory. A
// retention override keeping only "last" (new in 0.3.0) keeps nothing
// without it, so it goes as a whole.
func stripInventory(doc map[string]any) {
	delete(doc, "domains_off")
	subs, _ := doc["subscriptions"].([]any)
	for _, s := range subs {
		s, _ := s.(map[string]any)
		delete(s, "panel_status")
		delete(s, "owner")
		delete(s, "archive")
		if r := sub(s, "retention"); r != nil {
			if _, ok := r["last"]; ok {
				delete(s, "retention")
			}
		}
	}
}

func TestEveryCoreFixtureIsListed(t *testing.T) {
	var found []string
	for _, dir := range []string{"", "cli"} {
		entries, err := os.ReadDir(filepath.Join(fixtureDir, dir))
		if err != nil {
			t.Fatal(err)
		}
		for _, e := range entries {
			if e.IsDir() || !strings.HasSuffix(e.Name(), ".json") {
				continue
			}
			found = append(found, filepath.ToSlash(filepath.Join(dir, e.Name())))
		}
	}
	var want []string
	for name := range coreFixtures {
		want = append(want, name)
	}
	for name := range extensionFixtures {
		want = append(want, name)
	}
	sort.Strings(found)
	sort.Strings(want)
	if strings.Join(found, "\n") != strings.Join(want, "\n") {
		t.Fatalf("fixtures on disk:\n%s\nlisted here:\n%s", strings.Join(found, "\n"), strings.Join(want, "\n"))
	}
}

func TestFixturesDecodeIntoTheCoreStructs(t *testing.T) {
	names := make([]string, 0, len(coreFixtures))
	for name := range coreFixtures {
		names = append(names, name)
	}
	sort.Strings(names)
	for _, name := range names {
		f := coreFixtures[name]
		b := read(t, name)
		if !json.Valid(b) {
			t.Errorf("%s is not valid JSON", name)
			continue
		}
		if f.decode == nil {
			t.Errorf("%s has no decode", name)
			continue
		}
		if err := f.decode(t, b); err != nil {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// The 0.2.x part of the config fixture must already load, so the
// fixture is a configuration the core accepts and not only a shape.
func TestConfigFixtureLoadsWithoutTheNewKeys(t *testing.T) {
	doc := object(t, read(t, "config.json"))
	stripConfig(doc)
	cfg, err := loadConfigFile(t, encode(t, doc))
	if err != nil {
		t.Fatal(err)
	}
	for name, d := range cfg.Destinations {
		if !strings.HasPrefix(d.SftpArgs, "-F /dev/null ") {
			t.Errorf("destination %s: sftp_args %q does not start with -F /dev/null", name, d.SftpArgs)
		}
	}
}

// The 0.2.1 part of the inventory fixture must pass the core's
// validation: every subscription is kept, and the only invalid entry is
// the adapter's own.
func TestInventoryFixtureValidatesWithoutTheNewKeys(t *testing.T) {
	doc := object(t, read(t, "inventory.json"))
	want := len(doc["subscriptions"].([]any))
	stripInventory(doc)
	inv, err := loadInventoryDoc(t, encode(t, doc))
	if err != nil {
		t.Fatal(err)
	}
	if len(inv.Subscriptions) != want {
		t.Errorf("%d of %d subscriptions kept; skipped: %+v", len(inv.Subscriptions), want, inv.Skipped)
	}
	invalid := inv.Invalid()
	if len(invalid) != 1 || invalid[0].Name != "broken.example.test" {
		t.Errorf("invalid entries: %+v, want only the adapter's", invalid)
	}
}

// The whole inventory fixture passes the core's validation: every
// subscription is kept with a valid archive object, the only invalid entry
// is the adapter's (which names its domain's GUID, so nothing blocks the
// holds of the others), and domains_off is usable.
func TestInventoryFixtureValidatesWithItsArchives(t *testing.T) {
	doc := object(t, read(t, "inventory.json"))
	want := len(doc["subscriptions"].([]any))
	inv, err := loadInventoryDoc(t, read(t, "inventory.json"))
	if err != nil {
		t.Fatal(err)
	}
	if len(inv.Subscriptions) != want {
		t.Fatalf("%d of %d subscriptions kept; skipped: %+v", len(inv.Subscriptions), want, inv.Skipped)
	}
	archives := 0
	for _, s := range inv.Subscriptions {
		if s.ArchiveInvalid != "" {
			t.Errorf("%s: %s", s.Name, s.ArchiveInvalid)
		}
		if s.Archive != nil {
			archives++
		}
	}
	if archives != want-1 {
		t.Errorf("%d archive objects, want %d", archives, want-1)
	}
	invalid := inv.Invalid()
	if len(invalid) != 1 || invalid[0].Name != "broken.example.test" || invalid[0].GUIDs == "" || len(inv.HoldsBlocked()) != 0 {
		t.Errorf("invalid entries: %+v, holds blocked by %+v", invalid, inv.HoldsBlocked())
	}
	if inv.DomainsOff == nil || inv.DomainsOffInvalid != "" {
		t.Errorf("domains_off: %+v %q", inv.DomainsOff, inv.DomainsOffInvalid)
	}
}

// The 0.2.x keys of the report fixture decode into today's Report.
func TestReportFixtureWithoutTheNewKeysDecodes(t *testing.T) {
	doc := object(t, read(t, "report.json"))
	for _, k := range []string{"archives", "critical"} {
		if _, ok := doc[k]; !ok {
			t.Errorf("report.json has no %s", k)
		}
		delete(doc, k)
	}
	var r job.Report
	if err := strict(encode(t, doc), &r); err != nil {
		t.Fatal(err)
	}
	if len(r.Rows) == 0 {
		t.Fatal("report.json has no rows")
	}
}

// The 0.2.x part of the report fixture is what 0.2.1's BuildReport makes
// of the sample server: the inventory fixture without its 0.3.0 keys and
// a state holding exactly the fixture's backup rows and repository sizes.
// Only archives, critical and the archive warnings (all new in 0.3.0) are
// left out of the comparison, so C14 can regenerate the core's report
// fixture without changing what 0.2.1 reports about backups.
func TestReportFixtureIsWhatBuildReportMakesOfTheSampleServer(t *testing.T) {
	doc := object(t, read(t, "report.json"))
	delete(doc, "archives")
	delete(doc, "critical")
	var warnings []any
	for _, w := range doc["warnings"].([]any) {
		if !strings.HasPrefix(w.(string), "archive ") {
			warnings = append(warnings, w)
		}
	}
	doc["warnings"] = append([]any{}, warnings...)
	var want job.Report
	if err := strict(encode(t, doc), &want); err != nil {
		t.Fatal(err)
	}
	now, err := time.Parse(time.RFC3339, want.Generated)
	if err != nil {
		t.Fatal(err)
	}

	st := job.State{}
	for _, r := range want.Rows {
		if r.Unit == job.InventoryUnit {
			continue
		}
		at, err := time.Parse(time.RFC3339, r.Time)
		if err != nil {
			t.Fatal(err)
		}
		if st[r.Subscription] == nil {
			st[r.Subscription] = map[string]map[string]job.Result{}
		}
		st[r.Subscription][r.Unit] = map[string]job.Result{
			"backup": {Subscription: r.Subscription, Unit: r.Unit, Action: "backup", Time: at, OK: r.OK, Error: r.Error},
		}
		st[r.Subscription][job.RepositoryKey] = map[string]job.Result{
			"stats": {Subscription: r.Subscription, Action: "stats", Time: at, OK: true, StoredBytes: r.StoredBytes},
		}
	}

	invDoc := object(t, read(t, "inventory.json"))
	stripInventory(invDoc)
	inv, err := loadInventoryDoc(t, encode(t, invDoc))
	if err != nil {
		t.Fatal(err)
	}
	got := object(t, encode(t, job.BuildReport(st, &inv, nil, now)))
	for _, k := range []string{"archives", "critical"} {
		if string(encode(t, got[k])) != "[]" {
			t.Errorf("BuildReport without the archive part has %s %s", k, encode(t, got[k]))
		}
		delete(got, k)
	}
	wantDoc := object(t, encode(t, want))
	delete(wantDoc, "archives")
	delete(wantDoc, "critical")
	g, w := encode(t, got), encode(t, wantDoc)
	if !bytes.Equal(g, w) {
		t.Errorf("BuildReport of the sample server:\n%s\nreport.json without its 0.3.0 keys:\n%s", g, w)
	}
}

// escrow-keygen prints what age-keygen prints: two comment lines and the
// identity.
func TestEscrowKeygenFixtureMatchesItsPattern(t *testing.T) {
	lines := strings.Split(strings.TrimSuffix(string(read(t, "cli/escrow-keygen.txt")), "\n"), "\n")
	pattern := []*regexp.Regexp{
		regexp.MustCompile(`^# created: [0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$`),
		regexp.MustCompile(`^# public key: age1[02-9ac-hj-np-z]{58}$`),
		regexp.MustCompile(`^AGE-SECRET-KEY-1[02-9AC-HJ-NP-Z]{58}$`),
	}
	if len(lines) != len(pattern) {
		t.Fatalf("%d lines, want %d: %q", len(lines), len(pattern), lines)
	}
	for i, re := range pattern {
		if !re.MatchString(lines[i]) {
			t.Errorf("line %d %q does not match %s", i+1, lines[i], re)
		}
	}
}

// The documents of archive-status, archive-points, archive-restore,
// archive-list, archive-purge --dry-run, archive-cleanup (dry run and
// run), archive, report (with and without jobs), status --job and usage
// print
// exactly the fixture's keys: each fixture decoded into
// the core's struct and encoded again is the fixture, so the core prints
// no key the contract lacks.
func TestArchiveReadAndRestoreDocumentsRoundTrip(t *testing.T) {
	for name, enc := range map[string]func([]byte) ([]byte, error){
		"cli/archive-status.json":          roundTrip[archive.Status],
		"cli/archive-status-grace.json":    roundTrip[archive.Status],
		"cli/archive-points.json":          roundTrip[archive.Points],
		"cli/archive-restore.json":         roundTrip[archive.RestoreResult],
		"cli/archive-restore-partial.json": roundTrip[archive.RestoreResult],
		"cli/archive-restore-inbox.json":   roundTrip[archive.RestoreResult],
		"cli/archive-list-held.json":       roundTrip[[]archive.ListEntry],
		"cli/archive-purge-dry-run.json":   roundTrip[archive.PurgeCheck],
		"cli/archive-dry-run.json":         roundTrip[archive.DryRun],
		"cli/archive-cleanup-dry-run.json": roundTrip[archive.CleanupPlan],
		"cli/archive-cleanup.json":         roundTrip[[]job.Result],
		"cli/archive.json":                 roundTrip[[]job.Result],
		"cli/archive-stopped.json":         roundTrip[[]job.Result],
		"cli/archive-grace.json":           roundTrip[[]job.Result],
		"report.json":                      roundTrip[job.Report],
		"report-jobs.json":                 roundTrip[job.Report],
		"report-jobs-runs.json":            roundTrip[job.Report],
		"cli/status-job.json":              roundTrip[job.State],
		"usage.json":                       roundTrip[job.Usage],
	} {
		b := read(t, name)
		out, err := enc(b)
		if err != nil {
			t.Errorf("%s: %v", name, err)
			continue
		}
		var want, got any
		if err := json.Unmarshal(b, &want); err != nil {
			t.Fatal(err)
		}
		if err := json.Unmarshal(out, &got); err != nil {
			t.Fatal(err)
		}
		if !reflect.DeepEqual(got, want) {
			t.Errorf("%s: the core prints\n%s\nthe fixture is\n%s", name, out, b)
		}
	}
}

func roundTrip[T any](b []byte) ([]byte, error) {
	var v T
	if err := strict(b, &v); err != nil {
		return nil, err
	}
	return json.Marshal(v)
}
