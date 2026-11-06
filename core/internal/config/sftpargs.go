package config

import (
	"errors"
	"fmt"
	"strings"
	"unicode"
)

// SSHOptions is a destination's sftp_args as ParseSftpArgs reads them.
type SSHOptions struct {
	// Args are the arguments, split as restic splits them, with every
	// -F /dev/null left out.
	Args []string
	// Port is the first -p or -o Port (ssh keeps the first), "" for none.
	Port string
	// Identities are every -i and -o IdentityFile, in order.
	Identities []string
	// KnownHosts is the first -o UserKnownHostsFile (ssh keeps the first).
	KnownHosts string
}

// The ssh option letters (OpenSSH's getopt string
// "1246ab:c:e:fgi:kl:m:no:p:qstvxAB:CD:E:F:GI:J:KL:MNO:P:Q:R:S:TVw:W:XYy"):
// sshArgLetters take an argument, sshFlagLetters take none. Of them
// sftp_args may use only the allowed ones; the others are refused, because
// they change which server or account ssh reaches (-J, -l, -S, -W), run or
// load a program (-I), forward connections or the agent (-A, -D, -L, -R),
// or end ssh before the sftp subsystem starts (-G, -N, -V).
const (
	sshArgLetters  = "bceilmopBDEFIJLOPQRSwW"
	sshFlagLetters = "1246afgknqstvxACGKMNTVXYy"

	allowedArgLetters  = "cimopF"
	allowedFlagLetters = "46Cqv"
)

// allowedSSHOptions are the -o keys sftp_args may set, in lower case (ssh
// compares keys without regard to case). Every key that could change
// which server or account ssh reaches, or where it looks up the host key
// (HostName, ProxyCommand, ProxyJump, HostKeyAlias, User, ControlPath,
// KnownHostsCommand, GlobalKnownHostsFile and so on), or that runs or
// loads a program, is left out, so restic and the plain-file transport
// that Relical builds from the port, identities and known hosts always
// reach the same account and check the same host key.
var allowedSSHOptions = map[string]bool{
	"port":                         true,
	"identityfile":                 true,
	"identitiesonly":               true,
	"userknownhostsfile":           true,
	"stricthostkeychecking":        true,
	"batchmode":                    true,
	"connecttimeout":               true,
	"connectionattempts":           true,
	"serveraliveinterval":          true,
	"serveralivecountmax":          true,
	"tcpkeepalive":                 true,
	"compression":                  true,
	"ciphers":                      true,
	"macs":                         true,
	"kexalgorithms":                true,
	"hostkeyalgorithms":            true,
	"pubkeyacceptedalgorithms":     true,
	"pubkeyacceptedkeytypes":       true,
	"addressfamily":                true,
	"ipqos":                        true,
	"rekeylimit":                   true,
	"loglevel":                     true,
	"checkhostip":                  true,
	"preferredauthentications":     true,
	"pubkeyauthentication":         true,
	"passwordauthentication":       true,
	"kbdinteractiveauthentication": true,
}

// ParseSftpArgs reads a destination's sftp_args with the rules of the
// config (contract 4.1), which config.Validate and destination.Build both
// apply:
//   - no quote, backslash or control character other than a tab: restic
//     splits sftp.args on whitespace and backslashes and groups quoted
//     text, so with none of them the arguments here are those ssh gets;
//   - only options, no bare word (ssh would take one as the remote
//     command), and of those only the allowed letters and -o keys, each
//     -o as Key=Value;
//   - -F only as -F /dev/null (ssh keeps the last -F, so any other would
//     bring a configuration file back), wherever it stands; it is left
//     out of Args, and Build puts one -F /dev/null first.
func ParseSftpArgs(args string) (SSHOptions, error) {
	var o SSHOptions
	for _, r := range args {
		if r == '\n' || r == '\r' || (unicode.IsControl(r) && r != '\t') {
			return o, errors.New("sftp_args must be one line, with no control character other than a tab")
		}
		if r == '"' || r == '\'' || r == '\\' {
			return o, errors.New(`sftp_args must not contain ", ' or \ (restic reads quotes as grouping and a backslash as a separator, so the arguments checked here would not be the ones ssh gets)`)
		}
	}
	f := strings.Fields(args)
	for i := 0; i < len(f); i++ {
		a := f[i]
		if len(a) < 2 || a[0] != '-' || a == "--" {
			return o, fmt.Errorf("sftp_args: %q is not an ssh option (ssh would read a bare word as the command to run on the server)", a)
		}
		start, drop := i, false
		for j := 1; j < len(a); j++ {
			c := a[j]
			if strings.IndexByte(sshFlagLetters, c) >= 0 {
				if strings.IndexByte(allowedFlagLetters, c) < 0 {
					return o, fmt.Errorf("sftp_args: ssh option -%c is not allowed (allowed: -%s and, with a value, -%s)", c, allowedFlagLetters, allowedArgLetters)
				}
				continue
			}
			if strings.IndexByte(sshArgLetters, c) < 0 {
				return o, fmt.Errorf("sftp_args: unknown ssh option -%c in %q", c, a)
			}
			if strings.IndexByte(allowedArgLetters, c) < 0 {
				return o, fmt.Errorf("sftp_args: ssh option -%c is not allowed (it could change which server or account is reached, or run a program)", c)
			}
			val := a[j+1:]
			if val == "" {
				if i+1 >= len(f) {
					return o, fmt.Errorf("sftp_args: ssh option -%c needs a value", c)
				}
				i++
				val = f[i]
			}
			switch c {
			case 'F':
				if val != "/dev/null" {
					return o, errors.New("sftp_args may name a configuration file only as -F /dev/null (ssh would read another one instead)")
				}
				if j != 1 {
					return o, errors.New("sftp_args: write -F /dev/null on its own, not joined to other options")
				}
				drop = true
			case 'p':
				if o.Port == "" {
					o.Port = val
				}
			case 'i':
				o.Identities = append(o.Identities, val)
			case 'o':
				k, v, ok := strings.Cut(val, "=")
				if !ok || k == "" {
					return o, fmt.Errorf("sftp_args: write -o %q as -o Key=Value", val)
				}
				lk := strings.ToLower(k)
				if !allowedSSHOptions[lk] {
					return o, fmt.Errorf("sftp_args: ssh option -o %s is not allowed (it could change which server or account is reached, where the host key is looked up, or run a program)", k)
				}
				switch lk {
				case "port":
					if o.Port == "" {
						o.Port = v
					}
				case "identityfile":
					o.Identities = append(o.Identities, v)
				case "userknownhostsfile":
					if o.KnownHosts == "" {
						o.KnownHosts = v
					}
				}
			}
			break // the rest of the word, or the next one, was this option's value
		}
		if !drop {
			o.Args = append(o.Args, f[start:i+1]...)
		}
	}
	return o, nil
}
