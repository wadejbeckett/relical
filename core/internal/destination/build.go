package destination

import (
	"fmt"
	"regexp"
	"strings"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// archiveSuffix ends every archive repository (contract 4.1).
const archiveSuffix = "/_archive/{archive}"

// serverIDRE is the server id as an escrow directory name: one plain
// path component.
var serverIDRE = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,252}$`)

// Build turns dest into the Target of role for name: a subscription name
// (or config.ServerName) for a backup, an archive id for an archive, the
// server id for escrow. dest is a destination as configured, with its
// placeholders unexpanded, and is expected to have passed
// config.Validate; Build still re-checks everything that reaches a
// command line (names, sftp hosts and users, sftp_args, paths).
//
// An archive or escrow target needs the destination's base, so its
// archive_repository. A destination whose files Relical cannot reach
// outside restic (milestone 1: anything but sftp and a local path) still
// builds a backup or archive target, with a Transport that is not ready;
// escrow, which needs nothing but the transport, refuses it.
func Build(dest config.Destination, role Role, name string) (Target, error) {
	owner := dest.Owner
	switch owner {
	case "":
		owner = config.OwnerProvider
	case config.OwnerProvider:
	case config.OwnerClient:
		return Target{}, fmt.Errorf("a client's own destination needs the egress guard, which this build does not have")
	default:
		return Target{}, fmt.Errorf("destination owner %q must be %q", owner, config.OwnerProvider)
	}

	base := ""
	if a := dest.ArchiveRepository; a != "" {
		if strings.Count(a, "{archive}") != 1 || !strings.HasSuffix(a, archiveSuffix) {
			return Target{}, fmt.Errorf("archive_repository %q must end in %s and contain {archive} once", a, archiveSuffix)
		}
		if schemeOf(a) != schemeOf(dest.Repository) {
			// The transport, and the checks on what reaches a command line,
			// follow the repository's scheme; an archive_repository of
			// another one (an sftp: one beside a local repository) would
			// pass through unchecked and without -F /dev/null.
			return Target{}, fmt.Errorf("archive_repository %q must have the same scheme as repository %q", a, dest.Repository)
		}
		base = strings.TrimSuffix(a, archiveSuffix)
	}

	t := Target{Base: base, Env: map[string]string{}, Owner: owner}
	for k, v := range dest.Env {
		t.Env[k] = v
	}
	var dir string
	switch role {
	case RoleBackup:
		if !config.ValidRepoName(name) {
			return Target{}, fmt.Errorf("invalid subscription name %q", name)
		}
		if strings.Count(dest.Repository, "{subscription}") != 1 {
			return Target{}, fmt.Errorf("repository %q must contain {subscription} once", dest.Repository)
		}
		t.Repository = strings.Replace(dest.Repository, "{subscription}", name, 1)
	case RoleArchive:
		if !config.ValidArchiveID(name) {
			return Target{}, fmt.Errorf("invalid archive id %q", name)
		}
		if base == "" {
			return Target{}, fmt.Errorf("the destination has no archive_repository, so it cannot hold archives")
		}
		t.Repository = strings.Replace(dest.ArchiveRepository, "{archive}", name, 1)
		dir = "_archive/" + name
	case RoleEscrow:
		if !serverIDRE.MatchString(name) {
			return Target{}, fmt.Errorf("server id %q cannot name an escrow directory (it must match %s)", name, serverIDRE)
		}
		if base == "" {
			return Target{}, fmt.Errorf("escrow is written below the destination's base, and the destination has no archive_repository")
		}
		dir = "_escrow/" + name
	default:
		return Target{}, fmt.Errorf("unknown destination role %q", role)
	}

	switch kindOf(dest.Repository) {
	case TransportSFTP:
		if err := buildSFTP(&t, dest, dir); err != nil {
			return Target{}, err
		}
	case TransportLocal:
		if dest.SftpArgs != "" {
			return Target{}, fmt.Errorf("sftp_args is only for sftp: repositories")
		}
		buildLocal(&t, dir)
	default:
		if dest.SftpArgs != "" {
			return Target{}, fmt.Errorf("sftp_args is only for sftp: repositories")
		}
		t.Transport = Transport{err: fmt.Errorf("%w: a plain-file transport exists for sftp: and local repositories only", errNoTransport)}
	}
	if role == RoleEscrow {
		if err := t.Transport.Ready(); err != nil {
			return Target{}, fmt.Errorf("escrow needs the destination's plain-file transport: %w", err)
		}
	}
	return t, nil
}

// kindOf returns the transport kind a repository string calls for, or ""
// for a scheme without one.
func kindOf(repo string) string {
	switch {
	case strings.HasPrefix(repo, "sftp:"):
		return TransportSFTP
	case strings.HasPrefix(repo, "/"), strings.HasPrefix(repo, "local:"):
		return TransportLocal
	}
	return ""
}

// schemeOf returns a repository string's scheme as config.Validate reads
// it: TransportSFTP, TransportLocal (for a path, absolute or relative,
// with or without local:) or the text before the first colon (rest, s3
// and so on).
func schemeOf(repo string) string {
	if k := kindOf(repo); k != "" {
		return k
	}
	s, _, ok := strings.Cut(repo, ":")
	if !ok || strings.Contains(s, "/") {
		return TransportLocal
	}
	return s
}

// noTransport records why t's transport cannot be used.
func noTransport(format string, args ...any) Transport {
	return Transport{err: fmt.Errorf("%w: "+format, append([]any{errNoTransport}, args...)...)}
}
