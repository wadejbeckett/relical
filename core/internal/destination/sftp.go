package destination

import (
	"errors"
	"fmt"
	"strings"
	"unicode"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// noConfig is what every ssh and sftp argument list starts with.
const noConfig = "-F /dev/null"

// sftpArgs returns the destination's sftp_args, read with the config's
// rules (config.ParseSftpArgs, the same that config.Validate applies),
// with one -F /dev/null first and every other -F /dev/null left out (ssh
// keeps the last -F, and every one there names /dev/null).
func sftpArgs(args string) (string, config.SSHOptions, error) {
	opts, err := config.ParseSftpArgs(args)
	if err != nil {
		return "", opts, err
	}
	return strings.Join(append([]string{noConfig}, opts.Args...), " "), opts, nil
}

// sftpAddress is an sftp: repository string taken apart.
type sftpAddress struct {
	user, host, port, path string
}

// login is the sftp destination argument, [user@]host.
func (a sftpAddress) login() string {
	if a.user == "" {
		return a.host
	}
	return a.user + "@" + a.host
}

// parseSFTP takes apart sftp:[user@]host:path or
// sftp://[user@]host[:port]/path, with the core's host and user rules
// (contract 4.1) and no @, %, whitespace or control character elsewhere.
// The path is as an sftp batch names it: the URL form's single / after
// the host is a separator (so sftp://h/relical is relical, relative to
// the login directory, and sftp://h//srv/relical is /srv/relical).
func parseSFTP(repo string) (sftpAddress, error) {
	var a sftpAddress
	for _, r := range repo {
		if r == '%' || unicode.IsSpace(r) || unicode.IsControl(r) {
			return a, fmt.Errorf("sftp repository %q must not contain %%, whitespace or control characters", repo)
		}
	}
	var userHost string
	if rest, ok := strings.CutPrefix(repo, "sftp://"); ok {
		userHost, a.path, _ = strings.Cut(rest, "/")
		if i := strings.LastIndex(userHost, ":"); i >= 0 {
			userHost, a.port = userHost[:i], userHost[i+1:]
			if !validPort(a.port) {
				return a, fmt.Errorf("sftp repository %q: port %q must be 1-65535", repo, a.port)
			}
		}
	} else {
		userHost, a.path, _ = strings.Cut(strings.TrimPrefix(repo, "sftp:"), ":")
	}
	if a.path == "" {
		return a, fmt.Errorf("sftp repository %q needs a path after the host", repo)
	}
	if strings.Count(repo, "@") != strings.Count(userHost, "@") || strings.Count(userHost, "@") > 1 {
		return a, fmt.Errorf("sftp repository %q must not contain @ beyond the one after its user", repo)
	}
	a.host = userHost
	if u, h, ok := strings.Cut(userHost, "@"); ok {
		if !config.ValidSftpUser(u) {
			return a, fmt.Errorf("sftp repository %q: user %q is not a valid sftp user", repo, u)
		}
		a.user, a.host = u, h
	}
	if !config.ValidSftpHost(a.host) {
		return a, fmt.Errorf("sftp repository %q: host %q must be a lower-case host name or IPv4 address", repo, a.host)
	}
	return a, nil
}

func validPort(p string) bool {
	if p == "" || len(p) > 5 || p[0] == '0' {
		return false
	}
	n := 0
	for _, r := range p {
		if r < '0' || r > '9' {
			return false
		}
		n = n*10 + int(r-'0')
	}
	return n <= 65535
}

// buildSFTP sets the target's SftpArgs and its sftp transport. A
// transport that cannot be built from fixed parts (no base, no identity
// or known hosts in sftp_args, a base path that is not plain) leaves the
// target usable for restic and the transport not ready.
func buildSFTP(t *Target, dest config.Destination, dir string) error {
	repo, err := parseSFTP(dest.Repository)
	if err != nil {
		return err
	}
	args, opts, err := sftpArgs(dest.SftpArgs)
	if err != nil {
		return err
	}
	t.SftpArgs = args
	if strings.HasPrefix(t.Repository, "sftp:") {
		if _, err := parseSFTP(t.Repository); err != nil {
			return err
		}
	}
	if t.Base == "" {
		t.Transport = noTransport("the destination has no archive_repository, so no base")
		return nil
	}
	base, err := parseSFTP(t.Base + archiveSuffix)
	if err != nil {
		return fmt.Errorf("archive_repository: %w", err)
	}
	if base.user != repo.user || base.host != repo.host || base.port != repo.port {
		return fmt.Errorf("archive_repository must be on the same server as the repository (%s)", repo.login())
	}
	base.path = strings.TrimSuffix(base.path, archiveSuffix)

	port := base.port
	if port == "" {
		port = opts.Port
	} else if opts.Port != "" {
		return errors.New("the repository URL has a port, so sftp_args must not set one")
	}
	if port == "" {
		port = "22"
	}
	switch {
	case !validPort(port):
		t.Transport = noTransport("sftp_args port %q must be 1-65535", port)
		return nil
	case len(opts.Identities) == 0:
		t.Transport = noTransport("sftp_args name no identity file (-i), so a batch could only use ssh's default keys")
		return nil
	case opts.KnownHosts == "":
		t.Transport = noTransport("sftp_args name no known hosts file (-o UserKnownHostsFile=...)")
		return nil
	case !plainPath(base.path):
		t.Transport = noTransport("the base path %q must be made of plain components (letters, digits, ., _ and -, not starting with -)", base.path)
		return nil
	}
	for _, f := range append([]string{opts.KnownHosts}, opts.Identities...) {
		if !config.CleanAbs(f) {
			t.Transport = noTransport("the ssh file %q must be a clean absolute path", f)
			return nil
		}
	}

	a := []string{"-F", "/dev/null", "-b", "-", "-P", port}
	for _, id := range opts.Identities {
		a = append(a, "-i", id)
	}
	a = append(a,
		"-o", "IdentitiesOnly=yes",
		"-o", "UserKnownHostsFile="+opts.KnownHosts,
		"-o", "StrictHostKeyChecking=yes",
		"-o", "BatchMode=yes",
		"-o", "ConnectTimeout=30",
		"-o", "ServerAliveInterval=30",
		"-o", "ServerAliveCountMax=4",
		base.login(),
	)
	t.Transport = Transport{Kind: TransportSFTP, Args: a, Base: base.path}
	if dir != "" {
		t.Transport.Dir = base.path + "/" + dir
	}
	return nil
}
