package main

import (
	"context"
	"fmt"
	"io"
	"path/filepath"
	"regexp"
	"strconv"

	"github.com/wadejbeckett/relical/core/internal/archive"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/restore"
)

// The validators of the archive commands' values (contract 4.3).
var (
	mbxRE     = regexp.MustCompile(`^[1-9][0-9]{0,8}$`)
	guidRE    = regexp.MustCompile(`^[0-9a-f]{32}$`)
	runRE     = regexp.MustCompile(`^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$`)
	unixRE    = regexp.MustCompile(`^[0-9]{9,11}$`)
	requestRE = regexp.MustCompile(`^[0-9]{14}-[0-9a-f]{24}$`)
	accountRE = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$`)
)

// checkArchiveFlags is the usage check of archive-status, archive-list,
// archive-points, archive-restore, archive-ack, archive-rebuild and
// archive-repair: "" when the flags are well formed,
// else what is wrong.
func checkArchiveFlags(cmd string, o options, set map[string]bool) string {
	one := func() string {
		if (*o.domain == "") == (*o.archive == "") {
			return cmd + " needs exactly one of --domain and --archive"
		}
		if *o.archive != "" && !config.ValidArchiveID(*o.archive) {
			return fmt.Sprintf("--archive %q is not an archive id", *o.archive)
		}
		if *o.domain != "" && !config.ValidDomain(*o.domain) {
			return fmt.Sprintf("--domain %q is not a domain", *o.domain)
		}
		return ""
	}
	switch cmd {
	case "archive-status", "archive-rebuild":
		return one()
	case "archive-repair":
		switch {
		case !config.ValidArchiveID(*o.archive):
			return "archive-repair needs --archive, an archive id"
		case *o.dryRun && set["actor"]:
			return "archive-repair takes --actor only without --dry-run"
		case !*o.dryRun && !accountRE.MatchString(*o.actor):
			return "archive-repair needs --dry-run, or --actor, the panel login that repairs"
		}
		return ""
	case "archive-ack":
		switch {
		case !config.ValidArchiveID(*o.archive):
			return "archive-ack needs --archive, an archive id"
		case !archive.ValidAlarmID(*o.alarm):
			return "archive-ack needs --alarm, an alarm id"
		case !accountRE.MatchString(*o.actor):
			return "archive-ack needs --actor, the panel login that acknowledges"
		}
		return ""
	case "archive-points", "archive-restore":
		if msg := one(); msg != "" {
			return msg
		}
		if !mbxRE.MatchString(*o.from) {
			return fmt.Sprintf("%s needs --from, an archive mailbox number", cmd)
		}
	}
	if cmd != "archive-restore" {
		return ""
	}
	if !archive.ValidMailLogin(*o.into) {
		return "archive-restore needs --into, the target login local@domain"
	}
	if set["folder-guid"] && set["as-at"] {
		return "give at most one of --folder-guid and --as-at"
	}
	if set["folder-guid"] && !guidRE.MatchString(*o.folderGUID) {
		return fmt.Sprintf("--folder-guid %q is not a folder GUID", *o.folderGUID)
	}
	if set["as-at"] && !runRE.MatchString(*o.asAt) {
		return fmt.Sprintf("--as-at %q is not a run id", *o.asAt)
	}
	for _, f := range []struct {
		name string
		v    *string
	}{{"since", o.since}, {"before", o.before}} {
		if set[f.name] && !unixRE.MatchString(*f.v) {
			return fmt.Sprintf("--%s %q is not unix seconds", f.name, *f.v)
		}
	}
	if set["since"] && set["before"] {
		s, _ := strconv.ParseInt(*o.since, 10, 64)
		b, _ := strconv.ParseInt(*o.before, 10, 64)
		if s >= b {
			return "--since must be before --before"
		}
	}
	if set["request"] && !requestRE.MatchString(*o.request) {
		return fmt.Sprintf("--request %q is not a restore id", *o.request)
	}
	if *o.otherAccountOK != set["confirm-account"] {
		return "--other-account-ok and --confirm-account go together"
	}
	if set["confirm-account"] && !accountRE.MatchString(*o.confirmAccount) {
		return fmt.Sprintf("--confirm-account %q is not an account login", *o.confirmAccount)
	}
	return ""
}

// archiveRepo opens the repository of the archive o on its destination
// (the default one when the owner file names none), with the archive's
// key, through restic.ArchiveRepo only.
func archiveRepo(env job.Env, o keys.Owner) (restic.ArchiveRepo, error) {
	cfg := env.Cfg
	name := o.Destination
	if name == "" {
		name = cfg.DefaultDestination
	}
	d, ok := cfg.Destinations[name]
	if !ok {
		return restic.ArchiveRepo{}, fmt.Errorf("archive %s is on destination %q, which the configuration does not define", o.AID, name)
	}
	t, err := destination.Build(d, destination.RoleArchive, o.AID)
	if err != nil {
		return restic.ArchiveRepo{}, err
	}
	key, err := keys.ArchiveKeyPath(cfg.KeysDir, o.AID)
	if err != nil {
		return restic.ArchiveRepo{}, err
	}
	return restic.NewArchiveRepo(t, restic.ArchiveSettings{
		Bin: cfg.ResticBin, PasswordFile: key, Host: cfg.ServerID,
		CacheDir: filepath.Join(cfg.StateDir, "cache"), TmpDir: filepath.Join(cfg.StateDir, "tmp"),
		LimitUploadKiB: cfg.LimitUploadKiB, LowPriority: cfg.LowPriority, Env: env.ExtraEnv,
	})
}

// runArchiveRead runs archive-status, archive-list and archive-points,
// which read stored facts only.
func runArchiveRead(ctx context.Context, cmd string, env job.Env, o options, stdout io.Writer) int {
	p := archive.PathsOf(env.Cfg)
	switch cmd {
	case "archive-list":
		l, err := archive.ArchiveList(ctx, p, *o.held, env.Cfg.Archive.HoldDays, func(ow keys.Owner) (archive.ListRepo, error) {
			return archiveRepo(env, ow)
		})
		return emitJSON(stdout, l, err)
	}
	ow, err := archive.FindArchive(p, *o.archive, *o.domain)
	if err != nil {
		return emitJSON(stdout, nil, err)
	}
	if cmd == "archive-status" {
		st, err := archive.ArchiveStatus(p, ow.AID, env.Cfg.Archive.HoldDays)
		return emitJSON(stdout, st, err)
	}
	mbx, _ := strconv.ParseUint(*o.from, 10, 32)
	pts, err := archive.ArchivePoints(p, ow.AID, uint32(mbx))
	return emitJSON(stdout, pts, err)
}

// runArchiveRestore runs archive-restore: a document with "error" when
// anything did not arrive (exit 1), or {"error"} when nothing was
// restored.
func runArchiveRestore(ctx context.Context, env job.Env, o options, emit func(io.Writer, any, error) int, stdout io.Writer) int {
	// Best effort: a failure here never stops this restore.
	_ = restore.CleanStale(env.Cfg, env.Now())
	mbx, _ := strconv.ParseUint(*o.from, 10, 32)
	since, _ := strconv.ParseInt(*o.since, 10, 64)
	before, _ := strconv.ParseInt(*o.before, 10, 64)
	req := archive.RestoreRequest{
		AID: *o.archive, Domain: *o.domain,
		Scope: archive.Scope{Mbx: uint32(mbx), FolderGUID: *o.folderGUID, AsAt: *o.asAt, Since: since, Before: before},
		Into:  *o.into, Request: *o.request, IgnoreQuota: *o.ignoreQuota,
		OtherAccountOK: *o.otherAccountOK, ConfirmAccount: *o.confirmAccount,
	}
	renv := archive.RestoreEnv{
		Paths: archive.PathsOf(env.Cfg), Inv: env.Inv, Locator: env.Locator,
		Dovecot: &dovecot.Client{Bin: env.Cfg.DoveadmBin, Env: env.ExtraEnv}, Prefix: env.Cfg.MailFolderPrefix,
		StageDir: env.Cfg.Archive.StageDir, RestoreDir: filepath.Join(env.Cfg.StateDir, "restore"),
		Repo: func(ow keys.Owner) (archive.RestoreRepo, error) { return archiveRepo(env, ow) },
		Now:  env.Now,
	}
	res, err := archive.Restore(ctx, renv, req)
	if err != nil {
		return emit(stdout, nil, err)
	}
	code := emit(stdout, res, nil)
	if res.Error != "" {
		code = 1
	}
	return code
}

// runArchiveAck runs archive-ack: the alarm as it now stands, or {"error"}
// when nothing was acknowledged.
func runArchiveAck(env job.Env, o options, emit func(io.Writer, any, error) int, stdout io.Writer) int {
	res, err := archive.Acknowledge(archive.PathsOf(env.Cfg), *o.archive, *o.alarm, *o.actor, env.Now())
	if err != nil {
		return emit(stdout, nil, err)
	}
	return emit(stdout, res, nil)
}

// runArchiveRebuild runs archive-rebuild: the comparison of the current
// and the rebuilt index, or {"error"} when nothing was rebuilt.
func runArchiveRebuild(ctx context.Context, env job.Env, o options, emit func(io.Writer, any, error) int, stdout io.Writer) int {
	renv := archive.RebuildEnv{
		Paths: archive.PathsOf(env.Cfg),
		Repo:  func(ow keys.Owner) (archive.RebuildRepo, error) { return archiveRepo(env, ow) },
		Now:   env.Now,
	}
	res, err := archive.Rebuild(ctx, renv, *o.archive, *o.domain, *o.dryRun)
	if err != nil {
		return emit(stdout, nil, err)
	}
	return emit(stdout, res, nil)
}

// runArchiveRepair runs archive-repair: the affected contents, and for the
// real run what it salvaged and what is lost, or {"error"} when nothing
// was repaired.
func runArchiveRepair(ctx context.Context, env job.Env, o options, emit func(io.Writer, any, error) int, stdout io.Writer) int {
	renv := archive.RepairEnv{
		Paths: archive.PathsOf(env.Cfg),
		Repo:  func(ow keys.Owner) (archive.RepairRepo, error) { return archiveRepo(env, ow) },
		Now:   env.Now,
	}
	res, err := archive.Repair(ctx, renv, *o.archive, *o.dryRun, *o.actor)
	if err != nil {
		return emit(stdout, nil, err)
	}
	return emit(stdout, res, nil)
}
