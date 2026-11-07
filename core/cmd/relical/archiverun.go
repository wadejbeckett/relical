package main

import (
	"context"
	"fmt"
	"io"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/clock"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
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

// runArchive runs `archive --due`, `--domain` or `--archive`. due is
// archive.lock, taken before the inventory was loaded (--due only). Each
// result reaches state.json and the run log as soon as it is known; a
// process that made an archive key runs the key escrow at its end; the
// usage document is written last.
func runArchive(ctx context.Context, env job.Env, o options, due *archive.DueLock, lg *job.Log, emit func(io.Writer, any, error) int, stdout, stderr io.Writer) int {
	saveWarned := false
	sched := archive.SchedEnv{Copy: copyEnv(env), Cfg: env.Cfg, Destinations: destinationsOf(env.Cfg), Clock: clock.Arithmetic(),
		Progress: func(r job.Result) {
			if err := env.Record([]job.Result{r}); err != nil && !saveWarned {
				saveWarned = true
				fmt.Fprintln(stderr, "warning: state not saved:", err)
			}
			if lg != nil {
				lg.Result(r)
			}
		}}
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
