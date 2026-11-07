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
	// opGetTimes is a download that keeps the remote file's times
	// ("get -p").
	opGetTimes opKind = "get -p"
	opRemove   opKind = "rm"
	opRmdir    opKind = "rmdir"
	opList     opKind = "ls"
	// opListEach is one listing of a batch of listings: "-ls", whose
	// failure (a directory that does not exist) does not stop the batch.
	opListEach opKind = "-ls"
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
	each bool // a batch of listings (ListEach)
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
	switch {
	case b.list:
		b.err = errors.New("a listing must be the last operation of a batch")
		return
	case b.each != (o.kind == opListEach) && len(b.ops) > 0:
		b.err = errors.New("a batch of listings (ListEach) holds listings only")
		return
	}
	b.each = o.kind == opListEach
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

// GetTimes downloads the remote file to the local path, which must not
// exist, keeping the remote file's modification time ("get -p"): the
// clock check of removal reads the destination's time from it (plan 5.3
// R0.4) in seconds and in no time zone, where `ls -l` prints minutes in
// the local zone.
func (b *Batch) GetTimes(remote, local string) {
	if b.remote(remote) && b.local(local) {
		b.add(op{kind: opGetTimes, a: remote, b: local})
	}
}

// Remove removes a remote file.
func (b *Batch) Remove(remote string) {
	if b.remote(remote) {
		b.add(op{kind: opRemove, a: remote})
	}
}

// Rmdir removes the remote directory dir, which must be empty.
func (b *Batch) Rmdir(dir string) {
	if b.remote(dir) {
		b.add(op{kind: opRmdir, a: dir})
	}
}

// ListEach lists each of the remote directories dirs in one batch, which
// holds nothing else; Runner.Lists returns the names by directory. A
// directory that cannot be listed (one that does not exist) lists as
// nothing and does not stop the batch, so whether a directory exists is
// read from its parent's listing, never from its own.
func (b *Batch) ListEach(dirs ...string) {
	for _, d := range dirs {
		if !b.remote(d) {
			return
		}
		b.add(op{kind: opListEach, a: d})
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
		case opListEach:
			fmt.Fprintf(&s, "-ls -1a %s\n", o.a)
		case opRemove, opRmdir:
			fmt.Fprintf(&s, "%s %s\n", o.kind, o.a)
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
	// MaxOutput bounds what is kept of sftp's stdout and stderr;
	// DefaultMaxOutput when zero. A listing whose output is longer fails:
	// it is never cut short.
	MaxOutput int
}

// DefaultTimeout bounds one batch.
const DefaultTimeout = 30 * time.Minute

// DefaultMaxOutput bounds what is kept of sftp's stdout and stderr.
const DefaultMaxOutput = 4 << 20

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
	if b.each {
		return nil, errors.New("a batch of listings runs with Lists")
	}
	switch b.t.Kind {
	case destination.TransportSFTP:
		out, err := r.runSFTP(ctx, b)
		if err != nil || !b.list {
			return nil, err
		}
		return parseListing(out), nil
	case destination.TransportLocal:
		return runLocal(b)
	}
	return nil, fmt.Errorf("unknown transport kind %q", b.t.Kind)
}

// Lists runs a batch of listings (ListEach) and returns the names each
// directory holds ("." and ".." left out), by directory as ListEach was
// given it. A directory that could not be listed holds no name.
func (r Runner) Lists(ctx context.Context, b *Batch) (map[string][]string, error) {
	if b.err != nil {
		return nil, b.err
	}
	if !b.each || len(b.ops) == 0 {
		return nil, errors.New("Lists runs a batch of listings (ListEach) only")
	}
	switch b.t.Kind {
	case destination.TransportSFTP:
		out, err := r.runSFTP(ctx, b)
		if err != nil {
			return nil, err
		}
		return parseListings(out, b.ops)
	case destination.TransportLocal:
		return listLocal(b.ops), nil
	}
	return nil, fmt.Errorf("unknown transport kind %q", b.t.Kind)
}

// limited keeps the first max bytes written to it and notes whether more
// came. Its buffer is a field, not embedded: an embedded bytes.Buffer
// would give it a ReadFrom, through which io.Copy (and so os/exec) would
// fill the buffer without any limit.
type limited struct {
	buf  bytes.Buffer
	max  int
	over bool
}

func (l *limited) Write(p []byte) (int, error) {
	room := l.max - l.buf.Len()
	if len(p) > room {
		l.over = true
	}
	if room > 0 {
		if len(p) > room {
			l.buf.Write(p[:room])
		} else {
			l.buf.Write(p)
		}
	}
	return len(p), nil
}

func (l *limited) String() string { return l.buf.String() }

// runSFTP runs the batch and returns sftp's stdout; a batch with a
// listing fails when its output was longer than the runner keeps.
func (r Runner) runSFTP(ctx context.Context, b *Batch) (string, error) {
	text, err := b.Text()
	if err != nil {
		return "", err
	}
	max := r.MaxOutput
	if max <= 0 {
		max = DefaultMaxOutput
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
	stdout, stderr := &limited{max: max}, &limited{max: max}
	cmd.Stdout, cmd.Stderr = stdout, stderr
	if err := cmd.Run(); err != nil {
		msg := strings.TrimSpace(stderr.String())
		if ctx.Err() != nil {
			return "", fmt.Errorf("sftp stopped after %s or on a signal: %v: %s", timeout, err, msg)
		}
		return "", fmt.Errorf("sftp: %v: %s", err, msg)
	}
	if (b.list || b.each) && stdout.over {
		return "", fmt.Errorf("sftp: the listing is longer than %d bytes, so it was not read", max)
	}
	return stdout.String(), nil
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

// parseListings reads the output of a batch of listings: each echoed
// "sftp> -ls -1a DIR" starts the names of DIR, each a line DIR/NAME (DIR
// as given, or an absolute path ending in it). Any other line, or an echo
// of a command the batch did not hold, fails the read: a name holding a
// newline can never pass for another directory's entry.
func parseListings(out string, ops []op) (map[string][]string, error) {
	res := map[string][]string{}
	for _, o := range ops {
		res[o.a] = []string{}
	}
	cur := ""
	for _, l := range strings.Split(out, "\n") {
		l = strings.TrimRight(l, "\r")
		if l == "" {
			continue
		}
		if strings.HasPrefix(l, "sftp>") {
			f := strings.Fields(l)
			if len(f) != 4 || f[1] != string(opListEach) || f[2] != "-1a" {
				return nil, fmt.Errorf("sftp: unexpected command echo %q in a batch of listings", l)
			}
			if _, ok := res[f[3]]; !ok {
				return nil, fmt.Errorf("sftp: the listing of %q was not asked for", f[3])
			}
			cur = f[3]
			continue
		}
		dir := path.Dir(l)
		if cur == "" || (dir != cur && !strings.HasSuffix(dir, "/"+cur)) {
			return nil, fmt.Errorf("sftp: the line %q is not an entry of the directory being listed", l)
		}
		n := path.Base(l)
		if n == "." || n == ".." {
			continue
		}
		res[cur] = append(res[cur], n)
	}
	return res, nil
}

// listLocal lists each directory of a batch of listings; one that cannot
// be read holds no name, as with sftp.
func listLocal(ops []op) map[string][]string {
	res := map[string][]string{}
	for _, o := range ops {
		names := []string{}
		if es, err := os.ReadDir(o.a); err == nil {
			for _, e := range es {
				names = append(names, e.Name())
			}
		}
		res[o.a] = names
	}
	return res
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
		case opGetTimes:
			if err = copyFile(o.a, o.b); err == nil {
				var fi os.FileInfo
				if fi, err = os.Stat(o.a); err == nil {
					err = os.Chtimes(o.b, fi.ModTime(), fi.ModTime())
				}
			}
		case opRename:
			if err = os.Rename(o.a, o.b); err == nil {
				err = syncDir(filepath.Dir(o.b))
			}
		case opRemove:
			err = syscall.Unlink(o.a)
		case opRmdir:
			err = syscall.Rmdir(o.a)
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
			return nil, fmt.Errorf("%s %s: %w", o.kind, o.a, err)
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
