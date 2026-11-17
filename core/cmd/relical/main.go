// Command relical backs up and restores hosting subscriptions with restic. Every command
// prints JSON on stdout; panel adapters call it and never run restic.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"sort"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/escrow"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restore"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// version is set by the Makefile (-X main.version).
var version = "0.4.0-dev"

const usage = `usage: relical [-config PATH] COMMAND [flags]
commands:
  version
  inventory
  mailboxes --subscription S
  backup    --subscription S | --all [--unit mail|files|db|panel-config] [--no-forget]
  backup    --job J [--no-forget]
  backup    --due
  forget    --subscription S | --all
  forget    --job J
  check     --subscription S | --all [--read-data-subset 5%]
  snapshots --subscription S [--unit mail|files|db|panel-config] [--job J]
  ls        --subscription S --snapshot ID [--path P] [--job J]
  restore   [--subscription S] [--unit mail] --domain D --mailbox M [--snapshot ID] [--folder F] [--job J]
  restore   --subscription S --unit files [--snapshot ID] [--path P] [--job J]
  restore   --subscription S --unit db --database D [--snapshot ID] [--job J]
  restore   --subscription _server --unit panel-config [--snapshot ID]
  restore   --subscription S --unit panel-config --job J [--snapshot ID]
  status    [--job J]
  report
  adopt     --subscription S
  commands
  archive          --due | --domain D | --archive A [--no-remove] [--dry-run]
  archive-status   --domain D | --archive A
  archive-list     [--held]
  archive-points   --domain D | --archive A  --from MBX
  archive-restore  --domain D | --archive A  --from MBX --into LOGIN [--folder-guid G | --as-at RUN]
                   [--since U] [--before U] [--request ID] [--ignore-quota]
                   [--other-account-ok --confirm-account LOGIN]
  archive-cleanup  --domain D [--mailbox LOCAL] (--before U --dry-run | --plan P --confirm DOMAIN)
  archive-rebuild  --domain D | --archive A [--dry-run]
  archive-repair   --archive A [--dry-run | --actor L]
  archive-ack      --archive A --alarm ID --actor L
  archive-adopt    --archive A --domain D --confirm DOMAIN --actor L [--other-account-ok --confirm-account LOGIN]
  archive-purge    --archive A (--dry-run | --confirm NAME --actor L [--live-name-ok]) | --due
  escrow           [--dry-run]
  escrow-keygen
  escrow-decrypt   --identity F --in F --out DIR
  usage            [--write]
  next-runs        --runs JSON [--keep JSON]`

// commandFlags lists the flags each command accepts: the whole table of
// the 0.3.0 contract (docs/contract/0.3.0.md, 4.3) and the flags 0.4.0
// adds (docs/contract/0.4.0.md, slice sections). `relical commands`
// prints it, and the extension's allow-list is built from that output
// (panels/plesk/tests/fixtures/core-commands.json).
var commandFlags = map[string][]string{
	"version":   {},
	"inventory": {},
	"status":    {"job"},
	"report":    {},
	"commands":  {},
	"mailboxes": {"subscription"},
	"backup":    {"subscription", "all", "unit", "no-forget", "job", "due"},
	"forget":    {"subscription", "all", "job"},
	"check":     {"subscription", "all", "read-data-subset"},
	"snapshots": {"subscription", "unit", "job"},
	"ls":        {"subscription", "snapshot", "path", "job"},
	"restore":   {"subscription", "unit", "domain", "mailbox", "snapshot", "folder", "path", "database", "job"},
	"adopt":     {"subscription"},

	"archive":         {"due", "domain", "archive", "no-remove", "dry-run"},
	"archive-status":  {"domain", "archive"},
	"archive-list":    {"held"},
	"archive-points":  {"domain", "archive", "from"},
	"archive-restore": {"domain", "archive", "from", "into", "folder-guid", "as-at", "since", "before", "request", "ignore-quota", "other-account-ok", "confirm-account"},
	"archive-cleanup": {"domain", "mailbox", "before", "dry-run", "plan", "confirm"},
	"archive-rebuild": {"domain", "archive", "dry-run"},
	"archive-repair":  {"archive", "dry-run", "actor"},
	"archive-ack":     {"archive", "alarm", "actor"},
	"archive-adopt":   {"archive", "domain", "confirm", "actor", "other-account-ok", "confirm-account"},
	"archive-purge":   {"archive", "dry-run", "confirm", "actor", "live-name-ok", "due"},
	"escrow":          {"dry-run"},
	"escrow-keygen":   {},
	"escrow-decrypt":  {"identity", "in", "out"},
	"usage":           {"write"},
	"next-runs":       {"runs", "keep"},
}

// noConfig are the commands that return before /etc/relical/config.json
// is loaded, so they run on a computer with no Relical configuration.
var noConfig = map[string]bool{"version": true, "commands": true, "escrow-keygen": true, "escrow-decrypt": true, "next-runs": true}

// noInventory are the commands that read only stored facts: they never run
// the panel's inventory command (and so never wait for it). report runs
// it itself and survives its failure.
var noInventory = map[string]bool{
	"version": true, "commands": true, "status": true, "report": true,
	"archive-status": true, "archive-list": true, "archive-points": true,
	"archive-rebuild": true, "archive-repair": true, "archive-ack": true,
	"escrow": true, "escrow-keygen": true, "escrow-decrypt": true, "usage": true,
	"next-runs": true,
}

// options are the values of every flag; one FlagSet defines them all, so
// each flag name has one type whatever the command.
type options struct {
	subscription, unit, domain, mailbox, snapshot, folder, subset, path, database, job *string
	all, noForget                                                                      *bool

	archive, from, folderGUID, asAt, since, before, into, request, actor, alarm *string
	plan, confirm, confirmAccount, identity, in, out                            *string
	runs, keep                                                                  *string
	due, dryRun, noRemove, held, ignoreQuota, liveNameOK, otherAccountOK, write *bool
}

// newFlagSet defines every flag of every command on one FlagSet.
func newFlagSet(cmd string, stderr io.Writer) (*flag.FlagSet, options) {
	fs := flag.NewFlagSet(cmd, flag.ContinueOnError)
	fs.SetOutput(stderr)
	o := options{
		subscription: fs.String("subscription", "", "subscription name (its main domain), or _server for the panel configuration"),
		all:          fs.Bool("all", false, "every subscription in the inventory"),
		unit:         fs.String("unit", "", "unit: mail, files, db or panel-config"),
		domain:       fs.String("domain", "", "mail domain (restore), or a live archived domain (archive commands)"),
		mailbox:      fs.String("mailbox", "", "mailbox local part"),
		snapshot:     fs.String("snapshot", "latest", "snapshot id or latest (restore)"),
		folder:       fs.String("folder", "", "IMAP folder to restore; default the whole mailbox"),
		subset:       fs.String("read-data-subset", "", "check: also read this share of the data, e.g. 5%"),
		path:         fs.String("path", "", "path relative to the webspace root (restore --unit files, ls)"),
		database:     fs.String("database", "", "database name (restore --unit db)"),
		noForget:     fs.Bool("no-forget", false, "backup --all and backup --job: do not apply retention afterwards"),
		job:          fs.String("job", "", "job id: backup and forget run the job; snapshots, ls, restore and status read only its copies and results"),

		archive:        fs.String("archive", "", "archive id"),
		from:           fs.String("from", "", "archive mailbox number"),
		folderGUID:     fs.String("folder-guid", "", "archived folder GUID"),
		asAt:           fs.String("as-at", "", "archive run id"),
		since:          fs.String("since", "", "unix seconds: messages from"),
		before:         fs.String("before", "", "unix seconds: messages before"),
		into:           fs.String("into", "", "target mailbox login local@domain"),
		request:        fs.String("request", "", "restore id"),
		actor:          fs.String("actor", "", "panel login of the person acting"),
		alarm:          fs.String("alarm", "", "alarm id"),
		plan:           fs.String("plan", "", "clean-up plan id"),
		confirm:        fs.String("confirm", "", "the name being acted on, typed again"),
		confirmAccount: fs.String("confirm-account", "", "the previous owner account's login"),
		identity:       fs.String("identity", "", "age identity file"),
		in:             fs.String("in", "", "input file"),
		out:            fs.String("out", "", "output directory"),
		due:            fs.Bool("due", false, "every archive (or purge, or backup job) that is due"),
		dryRun:         fs.Bool("dry-run", false, "show what would be done; change nothing"),
		noRemove:       fs.Bool("no-remove", false, "archive: copy only, remove nothing"),
		held:           fs.Bool("held", false, "archive-list: held and duplicate archives"),
		ignoreQuota:    fs.Bool("ignore-quota", false, "archive-restore: restore past the target's quota"),
		liveNameOK:     fs.Bool("live-name-ok", false, "archive-purge: a live domain has the archive's last name"),
		otherAccountOK: fs.Bool("other-account-ok", false, "the target belongs to another account"),
		write:          fs.Bool("write", false, "usage: also write /var/lib/relical/usage.json"),
		runs:           fs.String("runs", "", "next-runs: a job's runs, one JSON object"),
		keep:           fs.String("keep", "", "next-runs: a job's keep, one JSON object"),
	}
	return fs, o
}

// commandHelp prints the help of one command: only the flags it takes,
// in the layout of flag.PrintDefaults. The FlagSet defines every flag of
// every command, so its own PrintDefaults would list flags the command
// refuses.
func commandHelp(w io.Writer, fs *flag.FlagSet, cmd string, allowed []string) {
	take := map[string]bool{}
	for _, a := range allowed {
		take[a] = true
	}
	fmt.Fprintf(w, "Usage of %s:\n", cmd)
	sub := flag.NewFlagSet(cmd, flag.ContinueOnError)
	sub.SetOutput(w)
	fs.VisitAll(func(f *flag.Flag) {
		if take[f.Name] {
			sub.Var(f.Value, f.Name, f.Usage)
			// A flag parsed before -h has changed its value; the
			// help shows the default.
			sub.Lookup(f.Name).DefValue = f.DefValue
		}
	})
	sub.PrintDefaults()
}

// isBoolFlag says whether the flag name is a boolean on fs.
func isBoolFlag(fs *flag.FlagSet, name string) bool {
	f := fs.Lookup(name)
	if f == nil {
		return false
	}
	b, ok := f.Value.(interface{ IsBoolFlag() bool })
	return ok && b.IsBoolFlag()
}

// commandSpec is one command of `relical commands`: its flags and which
// of them are booleans, both sorted.
type commandSpec struct {
	Flags []string `json:"flags"`
	Bool  []string `json:"bool"`
}

// commandsDoc is what `relical commands` prints.
type commandsDoc struct {
	Commands map[string]commandSpec `json:"commands"`
}

// commandsTable builds the `relical commands` document from commandFlags
// and the types of the flags on the FlagSet.
func commandsTable() commandsDoc {
	fs, _ := newFlagSet("commands", io.Discard)
	doc := commandsDoc{Commands: map[string]commandSpec{}}
	for name, flags := range commandFlags {
		spec := commandSpec{Flags: append([]string{}, flags...), Bool: []string{}}
		sort.Strings(spec.Flags)
		for _, f := range spec.Flags {
			if isBoolFlag(fs, f) {
				spec.Bool = append(spec.Bool, f)
			}
		}
		doc.Commands[name] = spec
	}
	return doc
}

// units are the snapshot units of the CLI contract; implemented says
// which ones this version can back up and which it can restore.
var (
	units       = map[string]bool{"mail": true, "files": true, "db": true, "panel-config": true}
	implemented = map[string]map[string]bool{
		"backup":  {"mail": true, "files": true, "db": true, "panel-config": true},
		"restore": {"mail": true, "files": true, "db": true, "panel-config": true},
	}
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	os.Exit(run(ctx, os.Args[1:], os.Stdout, os.Stderr))
}

func emitJSON(w io.Writer, v any, err error) int {
	enc := json.NewEncoder(w)
	enc.SetIndent("", "  ")
	if err != nil {
		enc.Encode(map[string]string{"error": err.Error()})
		return 1
	}
	enc.Encode(v)
	return 0
}

// decodeOne decodes s, which must be exactly one JSON object, strictly
// into v: no key v does not have, and nothing after the object. JSON
// null, which would leave v as it is, is refused with every other value
// that is not an object.
func decodeOne(s string, v any) error {
	if t := strings.TrimLeft(s, " \t\r\n"); !strings.HasPrefix(t, "{") {
		return errors.New("not one JSON object")
	}
	dec := json.NewDecoder(strings.NewReader(s))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return fmt.Errorf("not one JSON object of its keys: %v", err)
	}
	if _, err := dec.Token(); err != io.EOF {
		return errors.New("not one JSON object: something follows it")
	}
	return nil
}

// fakeEnvFromProcess passes FAKE_* variables to child processes when
// RELICAL_TEST_ENV=1. It exists only so the CLI tests can drive the fakes.
func fakeEnvFromProcess() map[string]string {
	if os.Getenv("RELICAL_TEST_ENV") != "1" {
		return nil
	}
	m := map[string]string{}
	for _, kv := range os.Environ() {
		if k, v, ok := strings.Cut(kv, "="); ok && strings.HasPrefix(k, "FAKE_") {
			m[k] = v
		}
	}
	return m
}

func usageError(stderr io.Writer, msg string) int {
	if msg != "" {
		fmt.Fprintln(stderr, msg)
	}
	fmt.Fprintln(stderr, usage)
	return 2
}

func run(ctx context.Context, args []string, stdout, stderr io.Writer) (code int) {
	// lg is the run log of a logged command (see logged); emit records
	// in it what the command prints.
	var lg *job.Log
	emit := func(w io.Writer, v any, err error) int {
		if lg != nil {
			logOutput(lg, v, err)
		}
		return emitJSON(w, v, err)
	}
	global := flag.NewFlagSet("relical", flag.ContinueOnError)
	global.SetOutput(stderr)
	cfgPath := global.String("config", "/etc/relical/config.json", "configuration file")
	if err := global.Parse(args); err != nil {
		return 2
	}
	rest := global.Args()
	if len(rest) == 0 {
		return usageError(stderr, "")
	}
	cmd, cmdArgs := rest[0], rest[1:]
	allowed, ok := commandFlags[cmd]
	if !ok {
		return usageError(stderr, "unknown command "+cmd)
	}

	fs, o := newFlagSet(cmd, stderr)
	fs.Usage = func() { commandHelp(stderr, fs, cmd, allowed) }
	subName, all, unit, domain, mailbox := o.subscription, o.all, o.unit, o.domain, o.mailbox
	snapshot, folder, subset, path, database, noForget := o.snapshot, o.folder, o.subset, o.path, o.database, o.noForget
	if err := fs.Parse(cmdArgs); err != nil {
		return 2
	}
	if fs.NArg() > 0 {
		return usageError(stderr, fmt.Sprintf("%s: unexpected argument %q", cmd, fs.Arg(0)))
	}
	var bad []string
	set := map[string]bool{}
	fs.Visit(func(f *flag.Flag) {
		set[f.Name] = true
		for _, a := range allowed {
			if f.Name == a {
				return
			}
		}
		bad = append(bad, "--"+f.Name)
	})
	if len(bad) > 0 {
		return usageError(stderr, fmt.Sprintf("%s does not take %s", cmd, strings.Join(bad, ", ")))
	}
	if cmd == "backup" && !*o.due {
		// backup --due=false is the backup it would be without the flag.
		delete(set, "due")
	}
	if *unit != "" && !units[*unit] {
		return usageError(stderr, fmt.Sprintf("unknown unit %q", *unit))
	}
	if set["job"] && !config.ValidJobID(*o.job) {
		return usageError(stderr, fmt.Sprintf("--job %q is not a job id (j and 1 to 31 of a-z, 0-9 and -)", *o.job))
	}
	switch cmd {
	case "version":
		return emit(stdout, map[string]string{"version": version}, nil)
	case "commands":
		return emit(stdout, commandsTable(), nil)
	case "escrow-keygen":
		// Printed once and stored nowhere: not logged, no file written.
		if err := escrow.Keygen(stdout, time.Now()); err != nil {
			return emit(stdout, nil, err)
		}
		return 0
	case "escrow-decrypt":
		if *o.identity == "" || *o.in == "" || *o.out == "" {
			return usageError(stderr, "escrow-decrypt needs --identity, --in and --out")
		}
		d, err := escrow.Decrypt(*o.identity, *o.in, *o.out)
		return emit(stdout, d, err)
	case "next-runs":
		// Reads no file, writes nothing and runs no restic: not logged.
		if !set["runs"] {
			return usageError(stderr, "next-runs needs --runs")
		}
		var r config.Runs
		if err := decodeOne(*o.runs, &r); err != nil {
			return usageError(stderr, "next-runs --runs: "+err.Error())
		}
		if err := r.Check(); err != nil {
			return usageError(stderr, "next-runs --runs: "+err.Error())
		}
		var keep *config.Keep
		if set["keep"] {
			var k config.Keep
			if err := decodeOne(*o.keep, &k); err != nil {
				return usageError(stderr, "next-runs --keep: "+err.Error())
			}
			if err := k.Check(); err != nil {
				return usageError(stderr, "next-runs --keep: "+err.Error())
			}
			keep = &k
		}
		return emit(stdout, job.NextRunsOf(r, keep, dueLocation, clock.Arithmetic()()), nil)
	case "backup", "forget", "check":
		if *o.due {
			// backup --due: the jobs whose time has come, and no other
			// flag (forget and check do not take --due).
			for _, f := range []string{"subscription", "all", "unit", "job", "no-forget"} {
				if set[f] {
					return usageError(stderr, fmt.Sprintf("backup --due does not take --%s", f))
				}
			}
			break
		}
		if set["job"] {
			// backup --job J (with --no-forget or not) and forget --job J:
			// the job's run, on its own.
			for _, f := range []string{"subscription", "all", "unit"} {
				if set[f] {
					return usageError(stderr, fmt.Sprintf("%s --job does not take --%s", cmd, f))
				}
			}
			break
		}
		if (*subName == "") == !*all {
			return usageError(stderr, "give exactly one of --subscription or --all")
		}
		if set["no-forget"] && !*all {
			return usageError(stderr, "--no-forget is for backup --all")
		}
	case "mailboxes", "snapshots", "adopt":
		if *subName == "" {
			return usageError(stderr, cmd+" needs --subscription")
		}
	case "ls":
		if *subName == "" || !set["snapshot"] {
			return usageError(stderr, "ls needs --subscription and --snapshot")
		}
	case "restore":
		if *unit == "" {
			*unit = "mail"
		}
		// The flags each restore unit needs and takes, besides
		// --subscription, --unit and --snapshot.
		need := map[string][]string{"mail": {"domain", "mailbox"}, "files": {}, "db": {"database"}, "panel-config": {}}[*unit]
		takes := map[string][]string{"mail": {"folder"}, "files": {"path"}}[*unit]
		for _, f := range need {
			if !set[f] || fs.Lookup(f).Value.String() == "" {
				return usageError(stderr, fmt.Sprintf("restore --unit %s needs --%s", *unit, f))
			}
		}
		for _, f := range []string{"domain", "mailbox", "folder", "path", "database"} {
			if set[f] && !contains(need, f) && !contains(takes, f) {
				return usageError(stderr, fmt.Sprintf("restore --unit %s does not take --%s", *unit, f))
			}
		}
		if *subName == "" && *unit != "mail" {
			return usageError(stderr, fmt.Sprintf("restore --unit %s needs --subscription", *unit))
		}
	case "archive-status", "archive-list", "archive-points", "archive-restore", "archive-ack", "archive-rebuild", "archive-repair", "archive-adopt", "archive-purge":
		if msg := checkArchiveFlags(cmd, o, set); msg != "" {
			return usageError(stderr, msg)
		}
	case "archive":
		if msg := checkArchiveRunFlags(o, set); msg != "" {
			return usageError(stderr, msg)
		}
	case "archive-cleanup":
		if msg := checkCleanupFlags(o, set); msg != "" {
			return usageError(stderr, msg)
		}
	}
	if noConfig[cmd] {
		// Every command that needs no configuration has returned above.
		return emit(stdout, nil, fmt.Errorf("%s has no handler in this build", cmd))
	}

	cfg, err := config.Load(*cfgPath)
	if err != nil {
		return emit(stdout, nil, err)
	}
	var runJob *config.Job
	if set["job"] {
		if len(cfg.Jobs) == 0 {
			return emit(stdout, nil, fmt.Errorf("%s --job: the configuration has no jobs", cmd))
		}
		j, ok := cfg.Job(*o.job)
		if !ok {
			return emit(stdout, nil, fmt.Errorf("job %s is not in the configuration", *o.job))
		}
		runJob = &j
	}
	if impl, ok := implemented[cmd]; ok && *unit != "" && !impl[*unit] {
		return emit(stdout, nil, fmt.Errorf("unit %s is not supported by this version of relical", *unit))
	}
	env := job.Env{Cfg: cfg, Locator: locator.Pattern(cfg.MailboxPattern), Now: time.Now, ExtraEnv: fakeEnvFromProcess()}
	// The run log's end line, for a log opened here or later (backup
	// --due opens it only when it starts a job).
	defer func() {
		if lg == nil {
			return
		}
		lg.End(code)
		if lg.Err != nil {
			fmt.Fprintln(stderr, "warning: the run log could not be written:", lg.Err)
		}
	}()
	if isLogged(cmd, set) {
		// The state directory holds the log, so it is prepared first.
		if err := env.Prepare(); err != nil {
			return emit(stdout, nil, err)
		}
		lg = job.OpenLog(cfg, cmd, args, env.Now)
	}
	// A run stopped by SIGINT or SIGTERM (systemctl stop, a reboot) exits
	// with exitInterrupted, whatever it had done by then, so the units can
	// list it in SuccessExitStatus=. Registered after the run log's
	// deferred end, so the log records this code.
	defer func() {
		if ctx.Err() != nil {
			fmt.Fprintln(stderr, "interrupted")
			code = exitInterrupted
		}
	}()
	if cmd == "report" {
		return report(ctx, env, stdout)
	}
	if cmd == "backup" && *o.due {
		openLog := func() *job.Log {
			if lg == nil {
				lg = job.OpenLog(cfg, cmd, args, env.Now)
			}
			return lg
		}
		return runDue(ctx, *cfgPath, env, openLog, stdout, stderr)
	}
	// snapshots, ls and restore --job J read only J's copies, at J's
	// destination; without --job they leave out every job's copies.
	env.Job = runJob
	// archive --due holds archive.lock from before the inventory is
	// loaded: a second --due process does nothing and succeeds (4.3).
	var due *archive.DueLock
	if cmd == "archive" && *o.due {
		if err := env.Prepare(); err != nil {
			return emit(stdout, nil, err)
		}
		due, err = archive.LockDue(archive.PathsOf(cfg))
		if errors.Is(err, archive.ErrBusy) {
			if lg != nil {
				lg.Note("archive.lock is held by another archive --due run, so this run did nothing")
			}
			return emitJSON(stdout, []job.Result{}, nil)
		}
		if err != nil {
			return emit(stdout, nil, err)
		}
		defer due.Release()
	}
	var invAt time.Time
	// backup --job and forget --job load it once they have their place
	// (runJobCommand), so a run that waited starts on the present one.
	jobRun := runJob != nil && (cmd == "backup" || cmd == "forget")
	if !noInventory[cmd] && !jobRun {
		// Its age counts from when it was asked for.
		invAt = env.Now()
		if env.Inv, err = inventory.Load(ctx, cfg); err != nil {
			return emit(stdout, nil, err)
		}
	}
	if cmd == "inventory" {
		return emit(stdout, env.Inv, nil)
	}
	if lg != nil && *all && len(env.Inv.Skipped) > 0 {
		lg.Skipped(env.Inv.Skipped)
	}
	if err := env.Prepare(); err != nil {
		return emit(stdout, nil, err)
	}

	switch cmd {
	case "archive":
		return runArchive(ctx, env, invAt, o, due, lg, emit, stdout, stderr)
	case "usage":
		return runUsage(env, *o.write, emit, stdout)
	case "archive-status", "archive-list", "archive-points":
		return runArchiveRead(ctx, cmd, env, o, stdout)
	case "archive-restore":
		return runArchiveRestore(ctx, env, o, emit, stdout)
	case "archive-ack":
		return runArchiveAck(env, o, emit, stdout)
	case "archive-rebuild":
		return runArchiveRebuild(ctx, env, o, emit, stdout)
	case "archive-repair":
		return runArchiveRepair(ctx, env, o, emit, stdout)
	case "archive-adopt":
		return runArchiveAdopt(ctx, env, o, emit, stdout)
	case "archive-purge":
		return runArchivePurge(ctx, env, o, emit, stdout)
	case "archive-cleanup":
		return runArchiveCleanup(ctx, env, invAt, o, lg, emit, stdout, stderr)
	case "mailboxes":
		sub, err := env.Subscription(*subName)
		if err != nil {
			return emit(stdout, nil, err)
		}
		boxes, err := env.Mailboxes(sub)
		return emit(stdout, boxes, err)
	case "snapshots":
		sub, err := env.Subscription(*subName)
		if err != nil {
			return emit(stdout, nil, err)
		}
		r, _, err := env.Runner(sub)
		if err != nil {
			return emit(stdout, nil, err)
		}
		snaps, err := env.Snapshots(ctx, r, *unit)
		return emit(stdout, snaps, err)
	case "status":
		if runJob != nil {
			// The job's part of state-jobs.json: subscription, unit
			// key, action, as status prints state.json.
			js, err := job.ReadJobState(cfg.StateDir)
			if err != nil {
				return emit(stdout, nil, err)
			}
			st := js[runJob.ID]
			if st == nil {
				st = job.State{}
			}
			return emit(stdout, st, nil)
		}
		st, err := job.ReadState(cfg.StateDir)
		return emit(stdout, st, err)
	case "escrow":
		res := runEscrow(ctx, cfg, env.Now, *o.dryRun)
		if !*o.dryRun {
			if err := env.Record([]job.Result{res}); err != nil {
				fmt.Fprintln(stderr, "warning: state not saved:", err)
			}
		}
		code = emit(stdout, []job.Result{res}, nil)
		if !res.OK {
			code = 1
		}
		return code
	case "adopt":
		sub, err := env.Subscription(*subName)
		if err != nil {
			return emit(stdout, nil, err)
		}
		unlock, err := job.Lock(cfg.StateDir)
		if err != nil {
			return emit(stdout, nil, err)
		}
		defer unlock()
		if err := env.CleanStaging(); err != nil {
			return emit(stdout, nil, err)
		}
		res := env.Adopt(ctx, sub)
		if err := env.Record([]job.Result{res}); err != nil {
			fmt.Fprintln(stderr, "warning: state not saved:", err)
		}
		code = emit(stdout, []job.Result{res}, nil)
		if !res.OK {
			code = 1
		}
		return code
	case "ls":
		res, err := restore.Ls(ctx, env, restore.LsRequest{Subscription: *subName, Snapshot: *snapshot, Path: *path})
		return emit(stdout, res, err)
	case "restore":
		switch *unit {
		case "files":
			res, err := restore.RunFiles(ctx, env, restore.FilesRequest{Subscription: *subName, Snapshot: *snapshot, Path: *path})
			return emit(stdout, res, err)
		case "db":
			res, err := restore.RunDB(ctx, env, restore.DBRequest{Subscription: *subName, Database: *database, Snapshot: *snapshot})
			return emit(stdout, res, err)
		case "panel-config":
			res, err := restore.RunPanelConfig(ctx, env, restore.PanelConfigRequest{Subscription: *subName, Snapshot: *snapshot})
			return emit(stdout, res, err)
		}
		res, err := restore.Run(ctx, env, restore.Request{Subscription: *subName, Domain: *domain, Mailbox: *mailbox, Snapshot: *snapshot, Folder: *folder})
		return emit(stdout, res, err)
	}

	// backup --job and forget --job: the job's lock, then the job's run.
	if runJob != nil {
		return runJobCommand(ctx, cmd, env, runJob, *noForget, lg, stdout, stderr)
	}

	// backup, forget, check: the 0.3.0 runs. They leave out a subscription
	// listed only for its jobs, as 0.3.0 left it out of the inventory, so
	// its 0.3.0 copies are never thinned because a job now covers it, and
	// the skipped lines about it, which are the job's to report.
	env.Inv = env.Inv.Without030JobOnly()
	// forget and check --all also cover the panel configuration's
	// repository when the server backs it up.
	subs := env.Inv.Subscriptions
	if *all && env.Inv.Server.Has(job.PanelConfigTag) {
		subs = append(append([]inventory.Subscription{}, subs...), job.ServerSubscription())
	}
	if *subName != "" {
		sub, err := env.Subscription(*subName)
		if err != nil {
			return emit(stdout, nil, err)
		}
		subs = []inventory.Subscription{sub}
	}
	lock := job.Lock
	if cmd == "check" && *all {
		// The weekly check often starts while the nightly backup and its
		// retention are still running: it waits for them.
		lock = func(dir string) (func(), error) { return job.LockWait(ctx, dir, checkLockWait) }
	}
	unlock, err := lock(cfg.StateDir)
	if err != nil {
		return emit(stdout, nil, err)
	}
	defer unlock()
	// Under the lock no 0.3.0 panel configuration backup is running, so
	// whatever panel-config-* file is in staging was left by a killed run.
	// A job's configuration phase runs beside this, but names its files
	// job-panel-config-slot<n>-*, which this sweep never touches; the
	// phase removes those of a killed run itself.
	if err := env.CleanStaging(); err != nil {
		return emit(stdout, nil, err)
	}
	if cmd == "backup" && *all {
		if err := restore.CleanStale(cfg, env.Now()); err != nil {
			fmt.Fprintln(stderr, "warning:", err)
		}
	}
	if *all {
		// An unreachable destination is given up on after a few
		// subscriptions instead of costing timeouts for every one.
		env.Breaker = job.NewBreaker()
	}
	// Subscriptions whose inventory entry is invalid were left out: they
	// fail the run and are logged, but are not recorded in the state file.
	invalid := []job.Result{}
	if *all {
		invalid = env.InvalidResults(cmd)
	}
	for _, r := range invalid {
		if lg != nil {
			lg.Result(r)
		}
	}
	// Each subscription's results reach state.json and the run log as soon
	// as they are known, so a run that is killed or hangs still leaves the
	// evidence of what it did.
	saveWarned := false
	env.Progress = func(rs []job.Result) {
		if err := env.Record(rs); err != nil && !saveWarned {
			saveWarned = true
			fmt.Fprintln(stderr, "warning: state not saved:", err)
		}
		if lg != nil {
			for _, r := range rs {
				lg.Result(r)
			}
		}
	}
	if lg != nil {
		// With jobs in the config, a wait for a repository lock.
		env.Note = lg.Note
	}
	results := []job.Result{}
	switch {
	case cmd == "backup" && *all:
		results = env.BackupAll(ctx, *unit)
		// Retention runs in the same process, after the backups: never
		// after an interrupted run (a stop or a reboot must not start a
		// prune of every repository), and not for a run of one unit.
		if ctx.Err() == nil && *unit == "" && !*noForget {
			results = append(results, env.ForgetAll(ctx, subs)...)
		}
	case cmd == "backup":
		results = append(results, env.BackupSubscription(ctx, subs[0], *unit)...)
		env.Progress(results)
	case cmd == "forget":
		results = env.ForgetAll(ctx, subs)
	case cmd == "check":
		results = env.CheckAll(ctx, subs, *subset)
	}
	results = append(invalid, results...)
	if cmd == "backup" && *all {
		writeUsage(env, stderr)
	}
	code = emitJSON(stdout, results, nil) // already logged as they came
	for _, r := range results {
		if !r.OK {
			code = 1
		}
	}
	return code
}

// runJobCommand runs backup --job and forget --job, recorded in
// state-jobs.json. backup --job backs up the job's sources of every
// subscription the job covers, at its destination, then, unless the run
// was interrupted or noForget is set, thins the job's copies to its Keep
// as forget --job does (job.Env.ForgetJob: only snapshots tagged
// job:<id> made by this server).
//
// It takes the job's lock (job.JobLock): a second start of a job that is
// running is skipped with a note (exit 0); forget --job first holds
// locks/forget-<id>.lock (job.HoldForget) until after the job's lock is
// let go, and is skipped the same way when another forget holds it. Then one of the Jobs at once
// places, waiting for one with a note in the run log (waitForPlace) and
// holding the job's lock meanwhile, so the job shows as running and
// nothing starts it twice; then it loads the inventory and runs, stopped
// after jobLimit. It does not take relical.lock, so it runs beside the
// 0.3.0 runs and other jobs; each repository it works on is kept apart
// from them by the repository lock (job's lockRepository), which it
// waits for as long as it takes.
func runJobCommand(ctx context.Context, cmd string, env job.Env, j *config.Job, noForget bool, lg *job.Log, stdout, stderr io.Writer) int {
	skipped := func() int {
		note := fmt.Sprintf("job %s is already running; this start was skipped", j.ID)
		if lg != nil {
			lg.Note(note)
		}
		return emitJSON(stdout, []job.Result{{Job: j.ID, Action: cmd, Time: env.Now().UTC(), OK: true, Note: note}}, nil)
	}
	if cmd == "forget" {
		// Held around the job's lock, so the jobs pass knows a forget
		// holds it and leaves the job due instead of skipping its due
		// time (a forget makes no copy). Let go after the job's lock.
		releaseForget, ok, err := job.HoldForget(env.Cfg.StateDir, j.ID)
		if err != nil {
			return emitJSON(stdout, nil, logError(lg, err))
		}
		if !ok {
			return skipped()
		}
		defer releaseForget()
	}
	unlock, err := job.JobLock(env.Cfg.StateDir, j.ID)
	if errors.Is(err, job.ErrJobRunning) {
		return skipped()
	}
	if err != nil {
		return emitJSON(stdout, nil, logError(lg, err))
	}
	defer unlock()
	release, err := waitForPlace(ctx, env.Cfg.StateDir, j.ID, env.Cfg.Places(), lg)
	if err != nil && ctx.Err() != nil {
		// Stopped while waiting: nothing ran (exit 4, run's deferred
		// check).
		return emitJSON(stdout, []job.Result{}, nil)
	}
	if err != nil {
		return emitJSON(stdout, nil, logError(lg, err))
	}
	defer release()
	if env.Inv, err = inventory.Load(ctx, env.Cfg); err != nil {
		return emitJSON(stdout, nil, logError(lg, err))
	}
	if lg != nil && cmd == "backup" && len(env.Inv.Skipped) > 0 {
		lg.Skipped(env.Inv.Skipped)
	}
	results, code := runJobLimited(ctx, cmd, env, j, noForget, lg, stderr)
	emitJSON(stdout, results, nil) // already logged as they came
	return code
}

// runLockedJob is one run of job j (backup, with its forget unless
// noForget or the run was interrupted, or forget alone) on env.Inv, under
// the job's lock. Its results reach state-jobs.json, jobs-copied.json and
// the run log as they come, with the notes of its waits for a repository
// lock; it returns them all. It does not clean the panel configuration's
// staging (CleanStaging): that is safe only under relical.lock, which a
// job's run does not take. A job's configuration phase removes each
// staging file of its own as its call ends, and the files of its own name
// that a killed run left in a slot no call holds (job.Env.BackupJob).
func runLockedJob(ctx context.Context, cmd string, env job.Env, j *config.Job, noForget bool, lg *job.Log, stderr io.Writer) ([]job.Result, error) {
	env.Job = j
	env.Breaker = job.NewBreaker()
	if lg != nil {
		env.Note = lg.Note
	}
	// Invalid inventory entries were left out of the inventory, so they
	// carry no jobs list and the core cannot tell whether this job would
	// take them, whatever its kind of covers: failing its run is the safe
	// side, as they fail backup --all. They are logged but not recorded.
	invalid := env.InvalidResults(cmd)
	for _, r := range invalid {
		if lg != nil {
			lg.Result(r)
		}
	}
	saveWarned := false
	env.Progress = func(rs []job.Result) {
		if err := env.Record(rs); err != nil && !saveWarned {
			saveWarned = true
			fmt.Fprintln(stderr, "warning: state not saved:", err)
		}
		if lg != nil {
			for _, r := range rs {
				lg.Result(r)
			}
		}
	}
	var results []job.Result
	if cmd == "backup" {
		// The configuration phase's run budget counts from here.
		env.RunStarted = env.Now()
		results = env.BackupJob(ctx)
		if len(results) == 0 && lg != nil {
			lg.Note(fmt.Sprintf("job %s covers no subscription in the inventory; nothing was backed up", j.ID))
		}
		// As after backup --all: never after an interrupted run (a stop
		// or a reboot must not start a prune).
		if ctx.Err() == nil && !noForget {
			results = append(results, env.ForgetJob(ctx)...)
		}
	} else {
		results = env.ForgetJob(ctx)
		if len(results) == 0 && lg != nil {
			lg.Note(fmt.Sprintf("job %s covers no subscription in the inventory; nothing was forgotten", j.ID))
		}
	}
	// Never nil: a job that covers no subscription prints [], not null.
	return append(append([]job.Result{}, invalid...), results...), nil
}

// logError writes err to the run log, when there is one, and returns it.
func logError(lg *job.Log, err error) error {
	if lg != nil {
		lg.Error(err)
	}
	return err
}

// runEscrow runs one key escrow: to the escrow destination's Target,
// built here so the escrow pipeline never sees the destination itself.
func runEscrow(ctx context.Context, cfg *config.Config, now func() time.Time, dryRun bool) job.Result {
	var t destination.Target
	if len(cfg.Escrow.Recipients) > 0 {
		var err error
		if t, err = destination.Escrow(cfg); err != nil {
			return escrow.Failed(now(), err)
		}
	}
	o := escrow.OptionsFrom(cfg, t, version)
	o.Now, o.DryRun = now, dryRun
	o.Runner = sftpbatch.Runner{Env: fakeEnvFromProcess()}
	return escrow.Run(ctx, o)
}

// exitInterrupted is the exit code of a run stopped by SIGINT or SIGTERM.
const exitInterrupted = 4

// checkLockWait is how long check --all waits for the run lock; a
// variable so that tests can shorten it.
var checkLockWait = 2 * time.Hour

// logged are the commands whose runs are written to the run log.
var logged = map[string]bool{
	"backup": true, "forget": true, "check": true, "adopt": true, "restore": true,
	"archive": true, "archive-restore": true, "archive-cleanup": true, "archive-rebuild": true,
	"archive-repair": true, "archive-ack": true, "archive-adopt": true, "archive-purge": true, "escrow": true,
}

// isLogged says whether a run of cmd with the flags set is written to the
// run log from its start: usage only when it writes usage.json, and
// backup --due not at all, since it opens the log itself only when it
// starts a job (a pass every 15 minutes with nothing due writes nothing).
func isLogged(cmd string, set map[string]bool) bool {
	if cmd == "backup" && set["due"] {
		return false
	}
	return logged[cmd] || cmd == "usage" && set["write"]
}

// logOutput writes what a command prints to its run log: one line per
// result, or the error.
func logOutput(lg *job.Log, v any, err error) {
	if err != nil {
		lg.Error(err)
		return
	}
	if rs, ok := v.([]job.Result); ok {
		for _, r := range rs {
			lg.Result(r)
		}
		return
	}
	lg.Result(v)
}

func contains(list []string, s string) bool {
	for _, v := range list {
		if v == s {
			return true
		}
	}
	return false
}

// report prints the summary of the state file. It never fails on the
// inventory: an inventory that cannot be loaded becomes a warning in the
// report. Only an unreadable state file is an error.
func report(ctx context.Context, env job.Env, stdout io.Writer) int {
	st, err := job.ReadState(env.Cfg.StateDir)
	if err != nil {
		return emitJSON(stdout, nil, err)
	}
	var inv *inventory.Inventory
	loaded, invErr := inventory.Load(ctx, env.Cfg)
	if invErr == nil {
		inv = &loaded
	}
	inv030 := inventoryOf030(inv)
	rep := job.BuildReport(st, inv030, invErr, env.Now())
	rep.AddArchives(archive.ArchiveReportOf(archive.PathsOf(env.Cfg), env.Cfg, st, inv030, env.Now()))
	if len(env.Cfg.Jobs) > 0 {
		// The jobs, from state-jobs.json, and their next runs from
		// jobs-due.json beside it, by the due rule of backup --due (its
		// zone, its clock); a file that cannot be read is each job's
		// warning, so the 0.3.0 report still renders.
		js, jsErr := job.ReadJobState(env.Cfg.StateDir)
		dues, duesErr := job.ReadJobDues(env.Cfg.StateDir)
		sched := job.JobSchedule{Dues: dues, DuesErr: duesErr, Loc: dueLocation, Now: clock.Arithmetic()()}
		rep.Jobs = job.BuildJobReport(env.Cfg.Jobs, js, jsErr, inv, env.Now(), sched)
	}
	return emitJSON(stdout, rep, nil)
}

// inventoryOf030 is the inventory the 0.3.0 part of the report is built
// from: the one the 0.3.0 runs work on (Without030JobOnly), so a
// subscription listed only for its jobs, which those runs never back up
// or check, gets no row, warning or skipped line there, as under 0.3.0.
// The jobs part keeps the full inventory. nil stays nil.
func inventoryOf030(inv *inventory.Inventory) *inventory.Inventory {
	if inv == nil {
		return nil
	}
	f := inv.Without030JobOnly()
	return &f
}
