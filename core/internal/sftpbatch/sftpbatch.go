// Package sftpbatch runs plain-file operations over a destination.Target's
// Transport: one `sftp -b -` run per batch for an sftp destination, the
// same operations on the local file system for a local path. Escrow,
// purge and the clock check use it; none of them builds an sftp command
// line or a batch line itself.
//
// Every remote path a batch names must lie below the transport's Base
// (the destination's base, contract 4.1) and be made of plain components
// (destination.PlainComponent); every local path must be a clean absolute
// path of plain components. Paths are checked when the operation is
// added, so a batch holding a path built from unvalidated text never
// reaches sftp: the batch text is never quoted, and a plain component
// holds no whitespace, quote, backslash, glob character or leading "-"
// that sftp would read as something else.
package sftpbatch

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/destination"
)

// opKind is one plain-file operation.
type opKind string

const (
	opMkdir  opKind = "mkdir"
	opPut    opKind = "put"
	opRename opKind = "rename"
	opGet    opKind = "get"
	opRemove opKind = "rm"
	opList   opKind = "ls"
)

type op struct {
	kind opKind
	a, b string
}

// Batch is a list of operations on one transport. The first invalid path
// added makes the batch unusable: Run then returns that error and runs
// nothing.
type Batch struct {
	t    destination.Transport
	ops  []op
	err  error
	list bool
}

// New starts a batch on t, which must be ready.
func New(t destination.Transport) *Batch {
	b := &Batch{t: t}
	if err := t.Ready(); err != nil {
		b.err = err
	}
	if b.err == nil && !destination.PlainPath(t.Base) {
		b.err = fmt.Errorf("the transport's base %q is not a plain path", t.Base)
	}
	return b
}

// remote checks that p is the base or below it, with plain components.
func (b *Batch) remote(p string) bool {
	if b.err != nil {
		return false
	}
	rest, ok := strings.CutPrefix(p, b.t.Base+"/")
	if !ok || rest == "" {
		b.err = fmt.Errorf("remote path %q is not below the destination's base %q", p, b.t.Base)
		return false
	}
	for _, c := range strings.Split(rest, "/") {
		if !destination.PlainComponent(c) {
			b.err = fmt.Errorf("remote path %q: %q is not a plain path component", p, c)
			return false
		}
	}
	return true
}

// local checks that p is a clean absolute local path of plain components.
func (b *Batch) local(p string) bool {
	if b.err != nil {
		return false
	}
	if !filepath.IsAbs(p) || filepath.Clean(p) != p || !destination.PlainPath(p) {
		b.err = fmt.Errorf("local path %q must be a clean absolute path of plain components", p)
		return false
	}
	return true
}

func (b *Batch) add(o op) {
	if b.list {
		b.err = errors.New("a listing must be the last operation of a batch")
		return
	}
	b.ops = append(b.ops, o)
}

// Mkdir creates the remote directory dir; one that exists already is not
// an error (sftp's "-mkdir").
func (b *Batch) Mkdir(dir string) {
	if b.remote(dir) {
		b.add(op{kind: opMkdir, a: dir})
	}
}

// Put uploads the local file to the remote path.
func (b *Batch) Put(local, remote string) {
	if b.local(local) && b.remote(remote) {
		b.add(op{kind: opPut, a: local, b: remote})
	}
}

// Rename renames a remote file.
func (b *Batch) Rename(from, to string) {
	if b.remote(from) && b.remote(to) {
		b.add(op{kind: opRename, a: from, b: to})
	}
}

// Get downloads the remote file to the local path, which must not exist.
func (b *Batch) Get(remote, local string) {
	if b.remote(remote) && b.local(local) {
		b.add(op{kind: opGet, a: remote, b: local})
	}
}

// Remove removes a remote file.
func (b *Batch) Remove(remote string) {
	if b.remote(remote) {
		b.add(op{kind: opRemove, a: remote})
	}
}

// List lists the names in the remote directory dir. It must be the last
// operation of the batch; Run returns the names.
func (b *Batch) List(dir string) {
	if b.remote(dir) {
		b.add(op{kind: opList, a: dir})
		b.list = true
	}
}

// Text is the sftp batch of b, one command per line.
func (b *Batch) Text() (string, error) {
	if b.err != nil {
		return "", b.err
	}
	var s strings.Builder
	for _, o := range b.ops {
		switch o.kind {
		case opMkdir:
			fmt.Fprintf(&s, "-mkdir %s\n", o.a)
		case opList:
			fmt.Fprintf(&s, "ls -1a %s\n", o.a)
		case opRemove:
			fmt.Fprintf(&s, "rm %s\n", o.a)
		default:
			fmt.Fprintf(&s, "%s %s %s\n", o.kind, o.a, o.b)
		}
	}
	return s.String(), nil
}

// Runner runs batches.
type Runner struct {
	// Bin is the sftp program; "sftp" (looked up in PATH) when empty.
	Bin string
	// Env is added to the environment of sftp, which otherwise gets only
	// PATH.
	Env map[string]string
	// Timeout bounds one batch; DefaultTimeout when zero.
	Timeout time.Duration
}

// DefaultTimeout bounds one batch.
const DefaultTimeout = 30 * time.Minute

// maxOutput bounds what is kept of sftp's stdout and stderr.
const maxOutput = 4 << 20

// Run runs the batch and returns the names its listing found ("." and
// ".." left out), or nil when it has no listing. A failed operation fails
// the run (except a Mkdir of a directory that exists).
func (r Runner) Run(ctx context.Context, b *Batch) ([]string, error) {
	if b.err != nil {
		return nil, b.err
	}
	if len(b.ops) == 0 {
		return nil, errors.New("an empty batch")
	}
	switch b.t.Kind {
	case destination.TransportSFTP:
		return r.runSFTP(ctx, b)
	case destination.TransportLocal:
		return runLocal(b)
	}
	return nil, fmt.Errorf("unknown transport kind %q", b.t.Kind)
}

// limited keeps the first maxOutput bytes written to it.
type limited struct{ bytes.Buffer }

func (l *limited) Write(p []byte) (int, error) {
	if room := maxOutput - l.Len(); room > 0 {
		if len(p) > room {
			l.Buffer.Write(p[:room])
		} else {
			l.Buffer.Write(p)
		}
	}
	return len(p), nil
}

func (r Runner) runSFTP(ctx context.Context, b *Batch) ([]string, error) {
	text, err := b.Text()
	if err != nil {
		return nil, err
	}
	timeout := r.Timeout
	if timeout == 0 {
		timeout = DefaultTimeout
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	bin := r.Bin
	if bin == "" {
		bin = "sftp"
	}
	cmd := exec.CommandContext(ctx, bin, b.t.Args...)
	cmd.Cancel = func() error { return cmd.Process.Signal(syscall.SIGTERM) }
	cmd.WaitDelay = 30 * time.Second
	cmd.Env = []string{"PATH=" + os.Getenv("PATH")}
	for k, v := range r.Env {
		cmd.Env = append(cmd.Env, k+"="+v)
	}
	cmd.Stdin = strings.NewReader(text)
	var stdout, stderr limited
	cmd.Stdout, cmd.Stderr = &stdout, &stderr
	if err := cmd.Run(); err != nil {
		msg := strings.TrimSpace(stderr.String())
		if ctx.Err() != nil {
			return nil, fmt.Errorf("sftp stopped after %s or on a signal: %v: %s", timeout, err, msg)
		}
		return nil, fmt.Errorf("sftp: %v: %s", err, msg)
	}
	if !b.list {
		return nil, nil
	}
	return parseListing(stdout.String()), nil
}

// parseListing reads the names of an `ls -1a DIR` from sftp's batch
// output: every line but the echoed commands ("sftp> ..."), each the
// listed path, of which the last component is the name.
func parseListing(out string) []string {
	names := []string{}
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimRight(l, "\r")
		if l == "" || strings.HasPrefix(l, "sftp>") {
			continue
		}
		n := path.Base(l)
		if n == "." || n == ".." || n == "/" {
			continue
		}
		names = append(names, n)
	}
	return names
}

// runLocal performs the operations on the local file system, stopping at
// the first failure.
func runLocal(b *Batch) ([]string, error) {
	for _, o := range b.ops {
		var err error
		switch o.kind {
		case opMkdir:
			err = os.Mkdir(o.a, 0o700)
			if errors.Is(err, os.ErrExist) {
				var fi os.FileInfo
				if fi, err = os.Lstat(o.a); err == nil && !fi.IsDir() {
					err = fmt.Errorf("%s exists and is not a directory", o.a)
				}
			}
		case opPut, opGet:
			err = copyFile(o.a, o.b)
		case opRename:
			if err = os.Rename(o.a, o.b); err == nil {
				err = syncDir(filepath.Dir(o.b))
			}
		case opRemove:
			err = os.Remove(o.a)
		case opList:
			var es []os.DirEntry
			if es, err = os.ReadDir(o.a); err == nil {
				names := []string{}
				for _, e := range es {
					names = append(names, e.Name())
				}
				return names, nil
			}
		}
		if err != nil {
			return nil, fmt.Errorf("%s: %w", o.kind, err)
		}
	}
	return nil, nil
}

// copyFile copies the regular file from to the new file to (0600, which
// must not exist), and syncs it.
func copyFile(from, to string) (err error) {
	in, err := os.Open(from)
	if err != nil {
		return err
	}
	defer in.Close()
	if fi, err := in.Stat(); err != nil {
		return err
	} else if !fi.Mode().IsRegular() {
		return fmt.Errorf("%s is not a regular file", from)
	}
	out, err := os.OpenFile(to, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	defer func() {
		if cerr := out.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			os.Remove(to)
		}
	}()
	if _, err := io.Copy(out, in); err != nil {
		return err
	}
	return out.Sync()
}

func syncDir(dir string) error {
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}
