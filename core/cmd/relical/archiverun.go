package main

import (
	"context"
	"fmt"
	"io"
	"strconv"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// checkArchiveRunFlags is the usage check of `archive` (4.3): exactly one
// of --due, --domain and --archive; --dry-run only with --domain or
// --archive.
func checkArchiveRunFlags(o options, set map[string]bool) string {
	n := 0
	for _, f := range []string{"due", "domain", "archive"} {
		if set[f] {
			n++
		}
	}
	switch {
	case n != 1 || (set["due"] && !*o.due):
		return "archive needs exactly one of --due, --domain and --archive"
	case set["archive"] && !config.ValidArchiveID(*o.archive):
		return fmt.Sprintf("--archive %q is not an archive id", *o.archive)
	case set["domain"] && !config.ValidDomain(*o.domain):
		return fmt.Sprintf("--domain %q is not a domain", *o.domain)
	case *o.dryRun && *o.due:
		return "--dry-run is for archive --domain or --archive"
	}
	return ""
}

// destinationsOf resolves an inventory's destination name ("": the
// default) to the configured one and who owns it.
func destinationsOf(cfg *config.Config) archive.Destinations {
	return func(name string) (string, string) {
		if name == "" {
			name = cfg.DefaultDestination
		}
		owner := config.OwnerProvider
		if d, ok := cfg.Destinations[name]; ok && d.Owner != "" {
			owner = d.Owner
		}
		return name, owner
	}
}

// copyEnv is the archive copy's environment of this process.
func copyEnv(env job.Env) archive.CopyEnv {
	cfg := env.Cfg
	return archive.CopyEnv{
		Paths: archive.PathsOf(cfg), Archive: cfg.Archive, ServerID: cfg.ServerID, MailFolderPrefix: cfg.MailFolderPrefix,
		Version: version,
		Doveadm: &dovecot.Client{Bin: cfg.DoveadmBin, Env: env.ExtraEnv,
			Timeout: time.Duration(cfg.Archive.DoveadmTimeoutSeconds) * time.Second, ExpungeBatch: cfg.Archive.ExpungeBatch},
		Mailboxes: env.Locator.Mailboxes,
		// The archive's owner file names its destination; Create writes it
		// before it opens the repository.
		RepoFor: func(aid, _ string) (restic.ArchiveRepo, error) {
			o, err := keys.ReadOwner(cfg.KeysDir, aid)
			if err != nil {
				return restic.ArchiveRepo{}, err
			}
			return archiveRepo(env, o)
		},
		Reconciler: archive.RepositoryReconciler{}, Confirmer: archive.ReadBackConfirmer{},
		Now: time.Now,
	}
}

// runArchive runs `archive --due`, `--domain` or `--archive`, or the
// removal dry run. due is archive.lock, taken before the inventory was
// loaded (--due only), at invAt: removal loads it again when it is more
// than 10 minutes old. Each
// result reaches state.json and the run log as soon as it is known; a
// process that made an archive key runs the key escrow at its end; the
// usage document is written last.
func runArchive(ctx context.Context, env job.Env, invAt time.Time, o options, due *archive.DueLock, lg *job.Log, emit func(io.Writer, any, error) int, stdout, stderr io.Writer) int {
	if *o.dryRun {
		// The removal dry run (plan 5.3 R4): the index read-only, no
		// copy, no command.
		d, err := archive.RemovalDryRun(archive.DryRunEnv{Paths: archive.PathsOf(env.Cfg), Archive: env.Cfg.Archive,
			MailFolderPrefix: env.Cfg.MailFolderPrefix, Destinations: destinationsOf(env.Cfg), Clock: clock.Arithmetic()},
			env.Inv, *o.domain, *o.archive)
		return emit(stdout, d, err)
	}
	sched := schedEnv(env, invAt, lg, stderr)
	var out archive.ArchiveRun
	if *o.due {
		out = archive.RunDue(ctx, due, sched, env.Inv, *o.noRemove)
	} else {
		var err error
		if out, err = archive.RunOne(ctx, sched, env.Inv, *o.domain, *o.archive, *o.noRemove); err != nil {
			return emit(stdout, nil, err)
		}
	}
	if lg != nil {
		for _, n := range out.Notes {
			lg.Note(n)
		}
	}
	results := append([]job.Result{}, out.Results...)
	if out.KeyCreated && len(env.Cfg.Escrow.Recipients) > 0 && ctx.Err() == nil {
		// The key made here is escrowed before the process ends (5.8).
		res := runEscrow(ctx, env.Cfg, env.Now, false)
		sched.Progress(res)
		results = append(results, res)
	}
	writeUsage(env, stderr)
	code := emitJSON(stdout, results, nil)
	for _, r := range results {
		if !r.OK {
			code = 1
		}
	}
	return code
}

// schedEnv is the environment of `archive` and `archive-cleanup` in this
// process: the copy, the inventory loaded at invAt (removal loads it
// again when it is more than 10 minutes old), the destination's time for
// removal's clock check, and each result recorded in state.json and the
// run log as soon as it is known.
func schedEnv(env job.Env, invAt time.Time, lg *job.Log, stderr io.Writer) archive.SchedEnv {
	saveWarned := false
	paths := archive.PathsOf(env.Cfg)
	return archive.SchedEnv{Copy: copyEnv(env), Cfg: env.Cfg, Destinations: destinationsOf(env.Cfg), Clock: clock.Arithmetic(),
		LoadInventory: func(ctx context.Context) (inventory.Inventory, error) { return inventory.Load(ctx, env.Cfg) },
		InventoryAt:   invAt,
		DestTime: func(ctx context.Context, aid string) (time.Time, error) {
			o, err := keys.ReadOwner(env.Cfg.KeysDir, aid)
			if err != nil {
				return time.Time{}, err
			}
			t, err := archiveTarget(env.Cfg, o)
			if err != nil {
				return time.Time{}, err
			}
			return archive.ProbeTime(ctx, sftpbatch.Runner{Env: fakeEnvFromProcess(), Timeout: 5 * time.Minute}, t.Transport, paths, aid)
		},
		Progress: func(r job.Result) {
			if err := env.Record([]job.Result{r}); err != nil && !saveWarned {
				saveWarned = true
				fmt.Fprintln(stderr, "warning: state not saved:", err)
			}
			if lg != nil {
				lg.Result(r)
			}
		}}
}

// checkCleanupFlags is the usage check of `archive-cleanup` (4.3):
// --domain, optional --mailbox, then either --before U --dry-run or
// --plan P --confirm DOMAIN.
func checkCleanupFlags(o options, set map[string]bool) string {
	dry := set["before"] || set["dry-run"]
	run := set["plan"] || set["confirm"]
	switch {
	case !config.ValidDomain(*o.domain):
		return "archive-cleanup needs --domain, the archived domain to clean up"
	case set["mailbox"] && !localRE.MatchString(*o.mailbox):
		return fmt.Sprintf("--mailbox %q is not a mailbox local part", *o.mailbox)
	case dry == run:
		return "archive-cleanup needs either --before and --dry-run, or --plan and --confirm"
	case dry && !*o.dryRun:
		return "archive-cleanup --before needs --dry-run: the dry run makes the plan, which --plan carries out"
	case dry && !unixRE.MatchString(*o.before):
		return "archive-cleanup --dry-run needs --before, unix seconds"
	case run && !planRE.MatchString(*o.plan):
		return fmt.Sprintf("--plan %q is not a plan id", *o.plan)
	case run && !config.ValidDomain(*o.confirm):
		return "archive-cleanup --plan needs --confirm, the domain's name typed again"
	}
	return ""
}

// runArchiveCleanup runs the clean-up dry run, which prints the plan, or
// carries a plan out, which prints its result (action cleanup) and exits
// 1 when it failed.
func runArchiveCleanup(ctx context.Context, env job.Env, invAt time.Time, o options, lg *job.Log, emit func(io.Writer, any, error) int, stdout, stderr io.Writer) int {
	sched := schedEnv(env, invAt, lg, stderr)
	if *o.dryRun {
		before, _ := strconv.ParseInt(*o.before, 10, 64)
		p, err := archive.CleanupDryRun(ctx, sched, env.Inv, *o.domain, *o.mailbox, before)
		return emit(stdout, p, err)
	}
	out, err := archive.RunCleanup(ctx, sched, env.Inv, *o.domain, *o.mailbox, *o.plan, *o.confirm)
	if err != nil {
		return emit(stdout, nil, err)
	}
	writeUsage(env, stderr)
	code := emitJSON(stdout, out.Results, nil)
	for _, r := range out.Results {
		if !r.OK {
			code = 1
		}
	}
	return code
}

// buildUsage is the usage document of this server now.
func buildUsage(env job.Env) (job.Usage, error) {
	st, err := job.ReadState(env.Cfg.StateDir)
	if err != nil {
		return job.Usage{}, err
	}
	return archive.BuildUsage(archive.PathsOf(env.Cfg), env.Cfg, destinationsOf(env.Cfg), st, version, env.Now())
}

// writeUsage rewrites usage.json after an archive or backup run; a
// failure is a warning, never a failed run.
func writeUsage(env job.Env, stderr io.Writer) {
	u, err := buildUsage(env)
	if err == nil {
		err = job.WriteUsage(env.Cfg.StateDir, u)
	}
	if err != nil {
		fmt.Fprintln(stderr, "warning: usage.json not written:", err)
	}
}

// runUsage prints the usage document, and with --write also writes it to
// usage.json (under state.lock). It reads stored facts only.
func runUsage(env job.Env, write bool, emit func(io.Writer, any, error) int, stdout io.Writer) int {
	u, err := buildUsage(env)
	if err != nil {
		return emit(stdout, nil, err)
	}
	if write {
		if err := job.WriteUsage(env.Cfg.StateDir, u); err != nil {
			return emit(stdout, nil, err)
		}
	}
	return emit(stdout, u, nil)
}
