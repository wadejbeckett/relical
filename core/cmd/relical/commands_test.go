package main

import (
	"bytes"
	"context"
	"encoding/json"
	"flag"
	"os"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"testing"
)

var (
	repoRoot        = filepath.Join("..", "..", "..")
	commandsFixture = filepath.Join(repoRoot, "panels", "plesk", "tests", "fixtures", "core-commands.json")
	contractDoc     = filepath.Join(repoRoot, "docs", "contract", "0.3.0.md")
	contractCLI     = filepath.Join(repoRoot, "panels", "plesk", "tests", "fixtures", "contract", "cli", "commands.json")
)

// commandsDoc is what `relical commands` prints, decoded strictly.
func decodeCommands(t *testing.T, b []byte) commandsDoc {
	t.Helper()
	var doc commandsDoc
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&doc); err != nil {
		t.Fatalf("%v: %s", err, b)
	}
	return doc
}

// The PHP allow-list reads core-commands.json; it is this core's own
// output. Regenerate it with
//
//	RELICAL_WRITE_COMMANDS=1 go test -run TestCommandsFixture ./cmd/relical/
func TestCommandsFixture(t *testing.T) {
	code, out := runCLI("-config", filepath.Join(t.TempDir(), "missing.json"), "commands")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	if os.Getenv("RELICAL_WRITE_COMMANDS") == "1" {
		if err := os.WriteFile(commandsFixture, []byte(out), 0o644); err != nil {
			t.Fatal(err)
		}
		return
	}
	want, err := os.ReadFile(commandsFixture)
	if err != nil {
		t.Fatal(err)
	}
	if string(want) != out {
		t.Fatalf("%s is not this core's `relical commands`; regenerate it with RELICAL_WRITE_COMMANDS=1 go test -run TestCommandsFixture ./cmd/relical/\ngot:\n%s", commandsFixture, out)
	}
}

// The fixture is the contract's: the same commands, flags and booleans as
// cli/commands.json, which the extension builds against.
func TestCommandsFixtureIsTheContracts(t *testing.T) {
	got, err := os.ReadFile(commandsFixture)
	if err != nil {
		t.Fatal(err)
	}
	want, err := os.ReadFile(contractCLI)
	if err != nil {
		t.Fatal(err)
	}
	if g, w := decodeCommands(t, got), decodeCommands(t, want); !reflect.DeepEqual(g, w) {
		t.Fatalf("core-commands.json:\n%s\ncontract cli/commands.json:\n%s", got, want)
	}
}

// contractSection returns section 4.3 of the contract document.
func contractSection(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile(contractDoc)
	if err != nil {
		t.Fatal(err)
	}
	doc := string(b)
	start := strings.Index(doc, "\n### 4.3 ")
	end := strings.Index(doc, "\n### 4.4 ")
	if start < 0 || end < start {
		t.Fatal("no section 4.3 in the contract document")
	}
	return doc[start:end]
}

// tableRow is one row of the command table of 4.3.
type tableRow struct {
	flags                  []string
	config, inventory, log string
}

// commandTable reads the command table of 4.3: the commands it adds, with
// the flags named in their Flags column. Rows marked "(changed)" keep
// their 0.2.x flags and are left out.
func commandTable(t *testing.T) map[string]tableRow {
	t.Helper()
	rows := map[string]tableRow{}
	cmdRe := regexp.MustCompile("^`([a-z-]+)`$")
	flagRe := regexp.MustCompile(`--([a-z][a-z-]*[a-z])`)
	ciRe := regexp.MustCompile(`^(yes|no) / (yes|no)\b`)
	for _, line := range strings.Split(contractSection(t), "\n") {
		if !strings.HasPrefix(line, "| `") {
			continue
		}
		cells := strings.Split(strings.Trim(line, "|"), " | ")
		if len(cells) != 5 {
			t.Fatalf("a table row without five columns: %s", line)
		}
		for i := range cells {
			cells[i] = strings.TrimSpace(cells[i])
		}
		if strings.HasSuffix(cells[0], "(changed)") {
			continue
		}
		m := cmdRe.FindStringSubmatch(cells[0])
		if m == nil {
			t.Fatalf("a command cell not understood: %q", cells[0])
		}
		ci := ciRe.FindStringSubmatch(cells[3])
		if ci == nil {
			t.Fatalf("%s: Config / Inventory not understood: %q", m[1], cells[3])
		}
		set := map[string]bool{}
		for _, f := range flagRe.FindAllStringSubmatch(cells[1], -1) {
			set[f[1]] = true
		}
		rows[m[1]] = tableRow{flags: sortedKeys(set), config: ci[1], inventory: ci[2], log: cells[4]}
	}
	if len(rows) == 0 {
		t.Fatal("no command table in section 4.3")
	}
	return rows
}

// newFlagTypes reads the sentence of 4.3 that names every new flag and
// marks the boolean ones.
func newFlagTypes(t *testing.T) map[string]bool {
	t.Helper()
	sec := contractSection(t)
	i := strings.Index(sec, "New flags (string unless marked bool):")
	if i < 0 {
		t.Fatal("no list of new flags in section 4.3")
	}
	line := sec[i:]
	line = line[:strings.Index(line, "\n")]
	types := map[string]bool{}
	for _, m := range regexp.MustCompile("`--([a-z-]+)`(?: \\(([^)]*)\\))?").FindAllStringSubmatch(line, -1) {
		types[m[1]] = m[2] == "bool"
	}
	return types
}

func sortedKeys(m map[string]bool) []string {
	out := []string{}
	for k := range m {
		out = append(out, k)
	}
	sort.Strings(out)
	return out
}

// The fixture holds the whole command table of 4.3: every command it
// adds with exactly the flags its row names, every flag with its type
// from the list of new flags, and the 0.2.x commands unchanged.
func TestCommandsFixtureIsTheContractTable(t *testing.T) {
	b, err := os.ReadFile(commandsFixture)
	if err != nil {
		t.Fatal(err)
	}
	doc := decodeCommands(t, b)
	table := commandTable(t)
	for name, row := range table {
		got, ok := doc.Commands[name]
		if !ok {
			t.Errorf("%s is in the 4.3 table but not in the fixture", name)
			continue
		}
		if !reflect.DeepEqual(got.Flags, row.flags) {
			t.Errorf("%s: flags %q, the 4.3 table names %q", name, got.Flags, row.flags)
		}
	}
	old := map[string][]string{
		"version": {}, "inventory": {}, "status": {}, "report": {}, "mailboxes": {"subscription"},
		"backup": {"all", "no-forget", "subscription", "unit"}, "forget": {"all", "subscription"},
		"check": {"all", "read-data-subset", "subscription"}, "snapshots": {"subscription", "unit"},
		"ls": {"path", "snapshot", "subscription"}, "adopt": {"subscription"},
		"restore": {"database", "domain", "folder", "mailbox", "path", "snapshot", "subscription", "unit"},
	}
	oldBool := map[string]bool{"all": true, "no-forget": true}
	for name, flags := range old {
		if got := doc.Commands[name]; !reflect.DeepEqual(got.Flags, flags) {
			t.Errorf("0.2.x command %s: flags %q, want %q", name, got.Flags, flags)
		}
	}
	for name := range doc.Commands {
		if _, ok := table[name]; !ok && old[name] == nil {
			t.Errorf("%s is in the fixture but neither in the 4.3 table nor a 0.2.x command", name)
		}
	}
	types := newFlagTypes(t)
	for f, isBool := range oldBool {
		if _, ok := types[f]; ok {
			t.Errorf("--%s is listed as new", f)
		}
		types[f] = isBool
	}
	seen := map[string]bool{}
	for name, c := range doc.Commands {
		bools := map[string]bool{}
		for _, f := range c.Bool {
			bools[f] = true
		}
		for _, f := range c.Flags {
			seen[f] = true
			isBool, known := types[f]
			if !known {
				isBool = false // a 0.2.x string flag
				if !contains([]string{"subscription", "unit", "domain", "mailbox", "snapshot", "folder", "path", "database", "read-data-subset"}, f) {
					t.Errorf("%s: --%s is neither in the list of new flags nor a 0.2.x flag", name, f)
				}
			}
			if bools[f] != isBool {
				t.Errorf("%s: --%s boolean %v, want %v", name, f, bools[f], isBool)
			}
			delete(bools, f)
		}
		if len(bools) > 0 {
			t.Errorf("%s: booleans %q are not among its flags", name, sortedKeys(bools))
		}
	}
	for f := range types {
		if !seen[f] {
			t.Errorf("--%s is in the list of new flags but no command takes it", f)
		}
	}
}

// The core's sets say what the 4.3 table says: which commands load the
// configuration, which run the inventory and which are logged.
func TestCommandSetsAreTheContractTable(t *testing.T) {
	for name, row := range commandTable(t) {
		if got := !noConfig[name]; got != (row.config == "yes") {
			t.Errorf("%s: loads the config %v, the table says %s", name, got, row.config)
		}
		if got := !noInventory[name]; got != (row.inventory == "yes") {
			t.Errorf("%s: runs the inventory %v, the table says %s", name, got, row.inventory)
		}
		switch row.log {
		case "yes", "no":
			if got := isLogged(name, map[string]bool{}); got != (row.log == "yes") {
				t.Errorf("%s: logged %v, the table says %s", name, got, row.log)
			}
		case "`--write` only":
			if isLogged(name, map[string]bool{}) || !isLogged(name, map[string]bool{"write": true}) {
				t.Errorf("%s: not logged with --write only", name)
			}
		default:
			t.Errorf("%s: Logged not understood: %q", name, row.log)
		}
	}
	for _, name := range []string{"version", "commands"} {
		if !noConfig[name] {
			t.Errorf("%s loads the config", name)
		}
	}
}

// commands, escrow-keygen and escrow-decrypt run on a computer with no
// Relical configuration: they return before the config is loaded.
func TestCommandsWithoutConfig(t *testing.T) {
	missing := filepath.Join(t.TempDir(), "missing.json")
	code, out := runCLI("-config", missing, "commands")
	if code != 0 {
		t.Fatalf("commands: %d %s", code, out)
	}
	doc := decodeCommands(t, []byte(out))
	if len(doc.Commands) != len(commandFlags) {
		t.Errorf("%d commands printed, %d known", len(doc.Commands), len(commandFlags))
	}
	for _, args := range [][]string{{"escrow-keygen"}, {"escrow-decrypt", "--identity", "id.txt", "--in", "b.tar.age", "--out", "x"}} {
		code, out := runCLI(append([]string{"-config", missing}, args...)...)
		if strings.Contains(out, "missing.json") || strings.Contains(out, "config") {
			t.Errorf("%s loaded the config: %d %s", args[0], code, out)
		}
		if code == 2 {
			t.Errorf("%s: usage error: %s", args[0], out)
		}
	}
	if code, _ := runCLI("-config", missing, "commands", "--all"); code != 2 {
		t.Errorf("commands --all: exit %d, want 2", code)
	}
}

// Every command whose task has not landed exits 1 with the contract's
// error, whatever valid flags it is given, and before it waits for a
// panel or a lock.
func TestNotImplementedCommandsSaySo(t *testing.T) {
	cfg := cliSetup(t)
	for name := range notImplemented {
		if _, ok := commandFlags[name]; !ok {
			t.Errorf("%s is not a command", name)
		}
		code, out := runCLI("-config", cfg, name)
		var v map[string]string
		if code != 1 || json.Unmarshal([]byte(out), &v) != nil || len(v) != 1 || v["error"] != "not implemented in this build" {
			t.Errorf("%s: %d %s", name, code, out)
		}
	}
	code, out := runCLI("-config", cfg, "archive", "--domain", "example.test", "--dry-run")
	if code != 1 || !strings.Contains(out, `"not implemented in this build"`) {
		t.Errorf("archive --domain --dry-run: %d %s", code, out)
	}
	// A flag the command does not take is still a usage error.
	if code, _ := runCLI("-config", cfg, "archive", "--subscription", "example.test"); code != 2 {
		t.Errorf("archive --subscription: exit %d, want 2", code)
	}
	// A string flag given without its value is a usage error too.
	if code, _ := runCLI("-config", cfg, "archive-status", "--archive"); code != 2 {
		t.Errorf("archive-status --archive without a value: exit %d, want 2", code)
	}
}

// Every flag of the table is defined once, with one type; the booleans
// printed by `commands` are those the parser treats as booleans.
func TestEveryTableFlagIsDefined(t *testing.T) {
	fs, _ := newFlagSet("test", os.Stderr)
	for name, flags := range commandFlags {
		for _, f := range flags {
			if fs.Lookup(f) == nil {
				t.Errorf("%s: --%s is not defined", name, f)
			}
		}
	}
	for _, f := range []string{"due", "dry-run", "no-remove", "held", "ignore-quota", "live-name-ok", "other-account-ok", "write", "all", "no-forget"} {
		if !isBoolFlag(fs, f) {
			t.Errorf("--%s is not a boolean", f)
		}
	}
	for _, f := range []string{"archive", "from", "folder-guid", "as-at", "since", "before", "into", "request", "actor", "alarm", "confirm", "confirm-account", "plan", "identity", "in", "out", "domain", "mailbox"} {
		if isBoolFlag(fs, f) {
			t.Errorf("--%s is a boolean", f)
		}
	}
}

// `<command> -h` lists only the flags that command takes: the help of
// backup names no archive flag, and every command's help names each of
// its own flags and none of the others.
func TestCommandHelpListsOnlyItsFlags(t *testing.T) {
	fs, _ := newFlagSet("test", os.Stderr)
	var every []string
	fs.VisitAll(func(f *flag.Flag) { every = append(every, f.Name) })
	for name, flags := range commandFlags {
		var out, errb bytes.Buffer
		if code := run(context.Background(), []string{name, "-h"}, &out, &errb); code != 2 {
			t.Errorf("%s -h: exit %d, want 2", name, code)
		}
		help := errb.String()
		own := map[string]bool{}
		for _, f := range flags {
			own[f] = true
			if !strings.Contains(help, "-"+f+" ") && !strings.Contains(help, "-"+f+"\n") {
				t.Errorf("%s -h does not name --%s:\n%s", name, f, help)
			}
		}
		for _, f := range every {
			if !own[f] && regexp.MustCompile(`(?m)^  -`+regexp.QuoteMeta(f)+`( |$)`).MatchString(help) {
				t.Errorf("%s -h names --%s, which it does not take:\n%s", name, f, help)
			}
		}
	}
	var out, errb bytes.Buffer
	run(context.Background(), []string{"backup", "-h"}, &out, &errb)
	for _, f := range []string{"archive", "due", "dry-run", "actor", "identity"} {
		if strings.Contains(errb.String(), "-"+f) {
			t.Errorf("backup -h names --%s:\n%s", f, errb.String())
		}
	}
}
