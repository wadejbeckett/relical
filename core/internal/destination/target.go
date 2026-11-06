// Package destination turns a configured destination into a Target: the
// one value every archive pipeline (copy, confirm, remove, restore,
// check, purge, escrow, clock check) receives instead of the destination
// itself (plan 7a.1). A pipeline never looks at the destination's type or
// at config.Destination fields, so a new destination type is a new
// builder here and changes no pipeline.
//
// Milestone 1 builds SFTP and local-path targets. Every ssh and sftp
// argument list a Target carries starts with -F /dev/null, so neither
// root's ~/.ssh/config (which OpenSSH reads from the passwd home whatever
// $HOME says) nor /etc/ssh/ssh_config can add an IdentityFile,
// ProxyCommand or ProxyJump to a connection (contract 4.1).
package destination

import (
	"errors"
	"fmt"
	"regexp"
	"strings"
)

// Role is what a Target is for. It decides the path the core appends to
// the destination: backup /<subscription name>, archive /_archive/<aid>,
// escrow /_escrow/<server_id>.
type Role string

// The roles of a Target.
const (
	RoleBackup  Role = "backup"
	RoleArchive Role = "archive"
	RoleEscrow  Role = "escrow"
)

// Target is a destination prepared for one role and one name.
type Target struct {
	// Repository is the restic repository of the role: the backup
	// repository of a subscription, or the archive repository of an
	// archive. It is empty for escrow, which is not a restic repository.
	Repository string
	// Base is the destination's base (the archive_repository without
	// /_archive/{archive}, contract 4.1), in the repository's own form;
	// empty when the destination has no archive_repository (backup only).
	Base string
	// Options are restic -o key=value options beyond sftp.args. SFTP and
	// local paths take none; milestone 2 types (s3.region and so on) do.
	Options []string
	// Env is the environment restic needs for the destination, a copy
	// the caller may change.
	Env map[string]string
	// SftpArgs, for an sftp: repository only, are the ssh arguments
	// restic passes as -o sftp.args=...; they always start with
	// -F /dev/null.
	SftpArgs string
	// Guarded is true when every process for the target must run under
	// the egress guard (a client's destination, milestone 2).
	Guarded bool
	// Owner is config.OwnerProvider or config.OwnerClient.
	Owner string
	// Transport reaches the destination's plain files (escrow, purge and
	// the clock check), below Base only.
	Transport Transport
}

// The kinds of a Transport.
const (
	TransportSFTP  = "sftp"  // sftp -b - batches
	TransportLocal = "local" // a local directory
)

// Transport reaches a destination's plain files outside restic.
//
// For TransportSFTP, Args are the arguments of an `sftp -b -` run, built
// from fixed parts only (never passing through the destination's other
// ssh options): -F /dev/null -b - -P <port> -i <identity>... -o
// IdentitiesOnly=yes -o UserKnownHostsFile=<file> -o
// StrictHostKeyChecking=yes -o BatchMode=yes and the timeouts, then
// [user@]host. Base and Dir are paths on the server, as an sftp batch
// names them (relative to the login directory unless they start with /).
//
// For TransportLocal, Args are nil and Base and Dir are clean absolute
// local paths.
//
// Every path component of Base and Dir is plain (letters, digits, ".",
// "_" and "-", not starting with "-", never "." or ".."), so a path can
// be written into an sftp batch line as it is, without quoting, globbing
// or being read as a flag.
type Transport struct {
	Kind string
	Args []string
	// Base is the destination's base directory.
	Base string
	// Dir is the role's own directory below Base: <Base>/_archive/<aid>
	// for an archive, <Base>/_escrow/<server_id> for escrow, empty for a
	// backup.
	Dir string

	// err says why the transport cannot be used; Ready returns it.
	err error
}

var errNoTransport = errors.New("the destination has no plain-file transport")

// Ready returns nil when the transport can be used, else why not. The
// zero Transport is not ready.
func (t Transport) Ready() error {
	if t.err != nil {
		return t.err
	}
	if t.Kind == "" {
		return errNoTransport
	}
	return nil
}

// componentRE is a plain path component (see Transport).
var componentRE = regexp.MustCompile(`^[A-Za-z0-9._][A-Za-z0-9._-]{0,254}$`)

func plainComponent(c string) bool {
	return c != "." && c != ".." && componentRE.MatchString(c)
}

// plainPath reports whether every component of p is plain, allowing one
// leading / (an absolute path).
func plainPath(p string) bool {
	rest := strings.TrimPrefix(p, "/")
	if rest == "" {
		return false
	}
	for _, c := range strings.Split(rest, "/") {
		if !plainComponent(c) {
			return false
		}
	}
	return true
}

// Path returns Dir joined with elems, each of which must be one plain
// path component. With no elems it returns Dir. It refuses a transport
// that is not ready or has no directory of its own (a backup target's).
func (t Transport) Path(elems ...string) (string, error) {
	if err := t.Ready(); err != nil {
		return "", err
	}
	if t.Dir == "" {
		return "", errors.New("the transport has no directory of its own (a backup target)")
	}
	p := t.Dir
	for _, e := range elems {
		if !plainComponent(e) {
			return "", fmt.Errorf("%q is not a plain path component (letters, digits, ., _ and -, not starting with -)", e)
		}
		p += "/" + e
	}
	return p, nil
}

// PlainComponent reports whether c is one plain path component (see
// Transport): what every remote and local path of a plain-file batch is
// made of, so it can be written into an sftp batch line as it is.
func PlainComponent(c string) bool { return plainComponent(c) }

// PlainPath reports whether every component of p is plain, allowing one
// leading / (an absolute path).
func PlainPath(p string) bool { return plainPath(p) }
