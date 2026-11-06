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

// sshArgOptions are the ssh options that take an argument (OpenSSH's
// getopt string "1246ab:c:e:fgi:kl:m:no:p:qstvxAB:CD:E:F:GI:J:KL:MNO:P:Q:R:S:TVw:W:XYy");
// sshFlags are those that take none.
const (
	sshArgOptions = "bceilmopBDEFIJLOPQRSwW"
	sshFlags      = "1246afgknqstvxACGKMNTVXYy"
)

// sshOptions is what the transport needs from a destination's sftp_args.
type sshOptions struct {
	port       string   // the first -p or -o Port
	identities []string // every -i and -o IdentityFile, in order
	knownHosts string   // the first -o UserKnownHostsFile
}

// sftpArgs returns the destination's sftp_args with -F /dev/null first:
// kept when the arguments already start with it (as -F /dev/null or
// -F/dev/null), prepended otherwise. Any other -F is refused, because ssh
// uses the last -F it is given, so a later one would bring a
// configuration file back. Quotes, backslashes and control characters are
// refused as well: restic splits sftp.args like a shell would, and the
// scan here must see the same arguments as ssh.
func sftpArgs(args string) (string, sshOptions, error) {
	var opts sshOptions
	for _, r := range args {
		if r == '"' || r == '\'' || r == '\\' || (unicode.IsControl(r) && r != ' ') {
			return "", opts, errors.New("sftp_args must not contain quotes, backslashes or control characters")
		}
	}
	f := strings.Fields(args)
	switch {
	case len(f) >= 2 && f[0] == "-F" && f[1] == "/dev/null":
		f = f[2:]
	case len(f) >= 1 && f[0] == "-F/dev/null":
		f = f[1:]
	}
	for i := 0; i < len(f); i++ {
		a := f[i]
		if len(a) < 2 || a[0] != '-' {
			continue // not an option; scanned past, so no -F hides behind it
		}
		for j := 1; j < len(a); j++ {
			c := a[j]
			if strings.IndexByte(sshFlags, c) >= 0 {
				continue
			}
			if strings.IndexByte(sshArgOptions, c) < 0 {
				return "", opts, fmt.Errorf("sftp_args: unknown ssh option -%c in %q", c, a)
			}
			val := a[j+1:]
			if val == "" {
				if i+1 >= len(f) {
					return "", opts, fmt.Errorf("sftp_args: ssh option -%c needs a value", c)
				}
				i++
				val = f[i]
			}
			switch c {
			case 'F':
				return "", opts, errors.New("sftp_args may name a configuration file only as a leading -F /dev/null (ssh would read another one instead)")
			case 'p':
				if opts.port == "" {
					opts.port = val
				}
			case 'i':
				opts.identities = append(opts.identities, val)
			case 'o':
				k, v, _ := strings.Cut(val, "=")
				switch strings.ToLower(k) {
				case "port":
					if opts.port == "" {
						opts.port = v
					}
				case "identityfile":
					opts.identities = append(opts.identities, v)
				case "userknownhostsfile":
					if opts.knownHosts == "" {
						opts.knownHosts = v
					}
				}
			}
			break // the rest of a was this option's value
		}
	}
	return strings.Join(append([]string{noConfig}, f...), " "), opts, nil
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
		port = opts.port
	} else if opts.port != "" {
		return errors.New("the repository URL has a port, so sftp_args must not set one")
	}
	if port == "" {
		port = "22"
	}
	switch {
	case !validPort(port):
		t.Transport = noTransport("sftp_args port %q must be 1-65535", port)
		return nil
	case len(opts.identities) == 0:
		t.Transport = noTransport("sftp_args name no identity file (-i), so a batch could only use ssh's default keys")
		return nil
	case opts.knownHosts == "":
		t.Transport = noTransport("sftp_args name no known hosts file (-o UserKnownHostsFile=...)")
		return nil
	case !plainPath(base.path):
		t.Transport = noTransport("the base path %q must be made of plain components (letters, digits, ., _ and -, not starting with -)", base.path)
		return nil
	}
	for _, f := range append([]string{opts.knownHosts}, opts.identities...) {
		if !config.CleanAbs(f) {
			t.Transport = noTransport("the ssh file %q must be a clean absolute path", f)
			return nil
		}
	}

	a := []string{"-F", "/dev/null", "-b", "-", "-P", port}
	for _, id := range opts.identities {
		a = append(a, "-i", id)
	}
	a = append(a,
		"-o", "IdentitiesOnly=yes",
		"-o", "UserKnownHostsFile="+opts.knownHosts,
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
