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
	contractDoc     = filepath.Join(repoRoot, "docs", "contract", "0.4.0.md")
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

// addedFlags reads the flags 0.4.0 adds to commands of 0.3.0 and
// earlier: every line of the contract document that starts "Flags added
// in 0.4.0" names them as `command --flag`, marked " (bool)" when
// boolean. It returns the flags of each command and the type of each
// flag.
func addedFlags(t *testing.T) (map[string][]string, map[string]bool) {
	t.Helper()
	b, err := os.ReadFile(contractDoc)
	if err != nil {
		t.Fatal(err)
	}
	flags := map[string][]string{}
	types := map[string]bool{}
	re := regexp.MustCompile("`([a-z-]+) --([a-z-]+)`( \\(bool\\))?")
	for _, line := range strings.Split(string(b), "\n") {
		if !strings.HasPrefix(line, "Flags added in 0.4.0") {
			continue
		}
		for _, m := range re.FindAllStringSubmatch(line, -1) {
			flags[m[1]] = append(flags[m[1]], m[2])
			types[m[2]] = m[3] != ""
		}
	}
	if len(flags) == 0 {
		t.Fatal("no line \"Flags added in 0.4.0\" in the contract document")
	}
	return flags, types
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
	added, addedTypes := addedFlags(t)
	for name, flags := range added {
		if old[name] == nil {
			t.Errorf("0.4.0 adds flags to %s, which is not a 0.2.x command", name)
		}
		old[name] = append(old[name], flags...)
		sort.Strings(old[name])
	}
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
	for f, isBool := range addedTypes {
		// A flag new in 0.3.0 may be added to another command in 0.4.0
		// (backup --due, after archive --due), with the same type.
		if was, ok := types[f]; ok && was != isBool {
			t.Errorf("--%s is listed as new in 0.3.0 and as added in 0.4.0 with another type", f)
		}
		types[f] = isBool
	}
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

// commands, escrow-keygen, escrow-decrypt and next-runs run on a
// computer with no Relical configuration: they return before the config
// is loaded.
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
	for _, args := range [][]string{{"escrow-keygen"}, {"escrow-decrypt", "--identity", "id.txt", "--in", "b.tar.age", "--out", "x"},
		{"next-runs", "--runs", `{"every": "hours", "hours": 6, "minute": 0, "at": "", "weekday": "", "month_day": ""}`}} {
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

// validInvocations are accepted invocations of every command (no usage
// error): between them they give each command every flag it takes, so
// the usage errors below start from each.
func validInvocations() map[string][][]string {
	const (
		aid  = cliAID
		guid = "d588773410aced6ade0d0000d23dd890"
		rid  = "r20261106T030500Z-3fa8c2"
		req  = "20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b"
		plan = "p7c2e91a0b3d4f5e6"
	)
	return map[string][][]string{
		"version": {{}}, "inventory": {{}}, "status": {{}, {"--job", "j1"}}, "report": {{}}, "commands": {{}},
		"mailboxes": {{"--subscription", "example.test"}},
		"backup":    {{"--subscription", "example.test"}, {"--all", "--unit", "mail", "--no-forget"}, {"--job", "j1"}, {"--job", "j1", "--no-forget"}, {"--due"}},
		"forget":    {{"--all"}, {"--subscription", "example.test"}, {"--job", "j1"}},
		"check":     {{"--subscription", "example.test", "--read-data-subset", "5%"}, {"--all"}},
		"snapshots": {{"--subscription", "example.test", "--unit", "mail"}, {"--subscription", "example.test", "--job", "j1"}},
		"ls":        {{"--subscription", "example.test", "--snapshot", "latest", "--path", "httpdocs"}, {"--subscription", "example.test", "--snapshot", "0123abcd", "--job", "j1"}},
		"restore": {{"--domain", "example.test", "--mailbox", "alice", "--folder", "INBOX", "--snapshot", "latest"},
			{"--subscription", "example.test", "--unit", "files", "--path", "httpdocs"},
			{"--subscription", "example.test", "--unit", "db", "--database", "exampledb"},
			{"--subscription", "example.test", "--unit", "files", "--job", "j1"}},
		"adopt":          {{"--subscription", "example.test"}},
		"archive":        {{"--due"}, {"--domain", "example.test", "--no-remove"}, {"--archive", aid, "--dry-run"}},
		"archive-status": {{"--domain", "example.test"}, {"--archive", aid}},
		"archive-list":   {{"--held"}},
		"archive-points": {{"--domain", "example.test", "--from", "4"}, {"--archive", aid, "--from", "4"}},
		"archive-restore": {{"--domain", "example.test", "--from", "4", "--into", "bob@example.test", "--folder-guid", guid, "--since", "1790812800",
			"--before", "1793491200", "--request", req, "--ignore-quota", "--other-account-ok", "--confirm-account", "cust1"},
			{"--archive", aid, "--from", "4", "--into", "bob@example.test", "--as-at", rid}},
		"archive-cleanup": {{"--domain", "example.test", "--mailbox", "alice", "--before", "1730851200", "--dry-run"},
			{"--domain", "example.test", "--plan", plan, "--confirm", "example.test"}},
		"archive-rebuild": {{"--domain", "example.test", "--dry-run"}, {"--archive", aid}},
		"archive-repair":  {{"--archive", aid, "--dry-run"}, {"--archive", aid, "--actor", "admin"}},
		"archive-ack":     {{"--archive", aid, "--alarm", "al3f9c2e17b4d5", "--actor", "admin"}},
		"archive-adopt": {{"--archive", aid, "--domain", "example.test", "--confirm", "example.test", "--actor", "admin",
			"--other-account-ok", "--confirm-account", "cust1"}},
		"archive-purge":  {{"--archive", aid, "--dry-run"}, {"--archive", aid, "--confirm", "example.test", "--actor", "admin", "--live-name-ok"}, {"--due"}},
		"escrow":         {{"--dry-run"}, {}},
		"escrow-keygen":  {{}},
		"escrow-decrypt": {{"--identity", "id.txt", "--in", "bundle.tar.age", "--out", "out"}},
		"usage":          {{"--write"}, {}},
		"next-runs": {{"--runs", `{"every": "daily", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}`,
			"--keep", `{"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "yearly": 0, "last": 0, "everything": false}`}},
	}
}

// badValues are values each validated flag of 4.3 refuses (a usage error
// on every command of the 4.3 table that takes the flag).
var badValues = map[string]string{
	"archive": "a123", "domain": "-example.test", "from": "0", "folder-guid": "D588773410ACED6ADE0D0000D23DD890",
	"as-at": "r20261106T030500Z", "since": "17908128", "before": "179349120000", "into": "bob",
	"request": "20261106091200-4F2A9C1E0B3D5A7C9E1F2A4B", "actor": "-admin", "alarm": "al3f9c2e17b4d", "plan": "p7c2e91a0b3d4f5e",
	"confirm": "-example.test", "confirm-account": "-cust1", "mailbox": "Alice", "identity": "", "in": "", "out": "",
	"runs": `{"every": "yearly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "", "month_day": ""}`,
	"keep": `{"hourly": 0, "daily": 1000, "weekly": 0, "monthly": 0, "yearly": 0, "last": 0, "everything": false}`,
}

func runCLIErr(args ...string) (int, string, string) {
	var out, errb bytes.Buffer
	code := run(context.Background(), args, &out, &errb)
	return code, out.String(), errb.String()
}

// Every command of the table is implemented: each valid invocation is
// accepted (no usage error) and none answers that it is not implemented
// or has no handler.
func TestEveryCommandIsImplemented(t *testing.T) {
	cfg := cliSetup(t)
	missing := filepath.Join(t.TempDir(), "missing.json")
	inv := validInvocations()
	for name := range commandFlags {
		if len(inv[name]) == 0 {
			t.Errorf("%s has no valid invocation here", name)
		}
	}
	for name, list := range inv {
		if _, ok := commandFlags[name]; !ok {
			t.Errorf("%s is not a command", name)
		}
		for _, args := range list {
			c := cfg
			if noConfig[name] {
				c = missing
			}
			code, out, errs := runCLIErr(append([]string{"-config", c, name}, args...)...)
			if code == 2 || strings.Contains(out+errs, "not implemented") || strings.Contains(out+errs, "no handler") {
				t.Errorf("%s %q: exit %d: %s%s", name, args, code, out, errs)
			}
		}
	}
}

// The usage errors of every command and every flag exit 2 with the
// usage (or, for a flag the parser refuses, the command's own help) on
// stderr and nothing on stdout: a flag the command does not
// take (named), a string flag without its value, a boolean given a value
// that is not one, an argument after the flags, and, on every command of
// the 4.3 table, a value its validator refuses (named).
func TestUsageErrorsOfEveryCommandAndFlag(t *testing.T) {
	cfg := cliSetup(t)
	fs, _ := newFlagSet("test", os.Stderr)
	var every []string
	fs.VisitAll(func(f *flag.Flag) { every = append(every, f.Name) })
	table := commandTable(t)
	inv := validInvocations()
	usageErr := func(want string, args ...string) {
		t.Helper()
		code, out, errs := runCLIErr(append([]string{"-config", cfg}, args...)...)
		usage := strings.Contains(errs, "usage: relical") || strings.Contains(errs, "Usage of "+args[0]+":")
		if code != 2 || out != "" || !usage || !strings.Contains(errs, want) {
			t.Errorf("%q: exit %d, want 2 with %q on stderr: %s%s", args, code, want, out, errs)
		}
	}
	for name, flags := range commandFlags {
		base := append([]string{name}, inv[name][0]...)
		takes := map[string]bool{}
		covered := map[string]bool{}
		for _, f := range flags {
			takes[f] = true
		}
		for _, args := range inv[name] {
			for _, a := range args {
				if strings.HasPrefix(a, "--") {
					covered[strings.TrimPrefix(a, "--")] = true
				}
			}
		}
		if !reflect.DeepEqual(sortedKeys(covered), sortedKeys(takes)) {
			t.Errorf("%s: the valid invocations give %q, the command takes %q", name, sortedKeys(covered), sortedKeys(takes))
		}
		for _, f := range every {
			arg := []string{"--" + f}
			if !isBoolFlag(fs, f) {
				arg = append(arg, "x")
			}
			if !takes[f] {
				usageErr(name+" does not take --"+f, append(append([]string{}, base...), arg...)...)
				continue
			}
			if isBoolFlag(fs, f) {
				usageErr("invalid boolean value", append(append([]string{}, base...), "--"+f+"=maybe")...)
			} else {
				usageErr("flag needs an argument", append(append([]string{}, base...), "--"+f)...)
			}
		}
		usageErr("unexpected argument", append(append([]string{}, base...), "extra")...)
		if _, new := table[name]; !new {
			continue
		}
		for _, args := range inv[name] {
			for i := 0; i+1 < len(args); i++ {
				f := strings.TrimPrefix(args[i], "--")
				bad, ok := badValues[f]
				if !ok || isBoolFlag(fs, f) {
					continue
				}
				a := append([]string{name}, args...)
				a[i+2] = bad
				usageErr(f, a...)
			}
		}
	}
	for f := range badValues {
		if fs.Lookup(f) == nil {
			t.Errorf("--%s is not a flag", f)
		}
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
	for _, f := range []string{"archive", "from", "folder-guid", "as-at", "since", "before", "into", "request", "actor", "alarm", "confirm", "confirm-account", "plan", "identity", "in", "out", "domain", "mailbox", "job", "runs", "keep"} {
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
	for _, f := range []string{"archive", "dry-run", "actor", "identity"} {
		if strings.Contains(errb.String(), "-"+f) {
			t.Errorf("backup -h names --%s:\n%s", f, errb.String())
		}
	}
}
