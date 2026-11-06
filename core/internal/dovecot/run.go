// Package dovecot is the one place where Relical runs doveadm. Every call
// goes through Client: the argument vector is built here from typed
// values (so a query always carries a mailbox key and dates are unix
// seconds), standard output is streamed through a line reader with a
// 1 MiB line limit, "-f tab" answers are read by their header line (Dovecot
// prints its columns in its own order, not the order asked), each call has
// a deadline, and exit codes are mapped to the kinds of errors.go. The
// facts behind each rule are in the Dovecot lab of 6 November 2026
// (Dovecot 2.3.19.1 and 2.4.5, cited as "lab Qn").
package dovecot

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strings"
	"syscall"
	"time"
)

const (
	// DefaultTimeout is the deadline of one call when Client.Timeout is 0
	// (the default of doveadm_timeout_seconds). A held uidlist lock stalls
	// doveadm for about 244 s and then it carries on (lab Q10), so the
	// deadline sits well above that.
	DefaultTimeout = 600 * time.Second
	// DefaultExpungeBatch is the most uid/guid pairs one expunge takes
	// when Client.ExpungeBatch is 0 (the default of expunge_batch).
	DefaultExpungeBatch = 500
	// MaxExpungeBatch is the largest expunge_batch the configuration allows.
	MaxExpungeBatch = 2000
	// MaxLine is the longest line read from doveadm's standard output.
	MaxLine = 1 << 20
	// termGrace is how long doveadm has to stop after SIGTERM before it is killed.
	termGrace = 60 * time.Second
	// maxArg is the longest single argument Linux passes to a program
	// (MAX_ARG_STRLEN, 128 KiB with its NUL); maxArgv bounds the whole
	// argument vector well below Linux's 2 MiB (lab Q4: exit 126 above).
	maxArg  = 128*1024 - 1
	maxArgv = 1 << 20
	// maxStderr is how much of doveadm's stderr is kept.
	maxStderr = 1 << 20
)

// ErrLineTooLong is a line of doveadm's answer longer than MaxLine.
var ErrLineTooLong = fmt.Errorf("doveadm answered a line longer than %d bytes", MaxLine)

// Client runs doveadm.
type Client struct {
	Bin string // the doveadm binary; "doveadm" when empty
	// Env is added to the environment, which otherwise holds only PATH.
	Env map[string]string
	// Timeout is the deadline of each call; DefaultTimeout when 0.
	Timeout time.Duration
	// ExpungeBatch is the most pairs one Expunge takes; DefaultExpungeBatch when 0.
	ExpungeBatch int
}

func (c *Client) bin() string {
	if c.Bin == "" {
		return "doveadm"
	}
	return c.Bin
}

func (c *Client) timeout() time.Duration {
	if c.Timeout <= 0 {
		return DefaultTimeout
	}
	return c.Timeout
}

// stderrBuf keeps the first maxStderr bytes written to it.
type stderrBuf struct {
	b         bytes.Buffer
	truncated bool
}

func (s *stderrBuf) Write(p []byte) (int, error) {
	room := maxStderr - s.b.Len()
	if len(p) > room {
		s.truncated = true
		if room > 0 {
			s.b.Write(p[:room])
		}
		return len(p), nil
	}
	return s.b.Write(p)
}

// result is what a finished call wrote to stderr.
type result struct {
	stderr    []byte
	truncated bool // stderr was longer than maxStderr
}

// checkArgv refuses an argument vector Linux would not pass (lab Q4) or
// that holds a NUL byte, before anything runs.
func checkArgv(args []string) error {
	total := 0
	for _, a := range args {
		if len(a) > maxArg {
			return fmt.Errorf("one argument is %d bytes, more than the %d Linux passes", len(a), maxArg)
		}
		if strings.IndexByte(a, 0) >= 0 {
			return errors.New("an argument holds a NUL byte")
		}
		total += len(a) + 1
	}
	if total > maxArgv {
		return fmt.Errorf("the arguments are %d bytes, more than %d", total, maxArgv)
	}
	return nil
}

// run runs doveadm with args under the call's deadline. When stdout is
// not nil it reads doveadm's standard output while doveadm runs; when it
// returns an error, doveadm is stopped (SIGTERM, then killed after
// termGrace) and that error is returned. On cancellation or at the
// deadline doveadm is stopped the same way.
func (c *Client) run(ctx context.Context, args []string, stdout func(io.Reader) error) (result, error) {
	return c.runFor(ctx, c.timeout(), args, stdout)
}

// runFor is run with the deadline timeout; a negative timeout sets none
// (ctx alone bounds the call).
func (c *Client) runFor(ctx context.Context, timeout time.Duration, args []string, stdout func(io.Reader) error) (result, error) {
	if err := checkArgv(args); err != nil {
		return result{}, &Error{Args: args, Exit: exitNotExecd, Kind: ErrArgvTooLong, Err: err}
	}
	var dctx context.Context
	var cancel context.CancelFunc
	if timeout >= 0 {
		dctx, cancel = context.WithTimeout(ctx, timeout)
	} else {
		dctx, cancel = context.WithCancel(ctx)
	}
	defer cancel()
	cmd := exec.CommandContext(dctx, c.bin(), args...)
	cmd.Cancel = func() error { return cmd.Process.Signal(syscall.SIGTERM) }
	cmd.WaitDelay = termGrace
	cmd.Env = []string{"PATH=" + os.Getenv("PATH")}
	for k, v := range c.Env {
		cmd.Env = append(cmd.Env, k+"="+v)
	}
	var errOut stderrBuf
	cmd.Stderr = &errOut
	var pipe io.ReadCloser
	if stdout != nil {
		p, err := cmd.StdoutPipe()
		if err != nil {
			return result{}, &Error{Args: args, Exit: exitNotExecd, Kind: ErrFailed, Err: err}
		}
		pipe = p
	}
	if err := cmd.Start(); err != nil {
		return result{}, &Error{Args: args, Exit: exitNotExecd, Kind: ErrFailed, Err: err}
	}
	var readErr error
	if stdout != nil {
		readErr = stdout(pipe)
		if readErr != nil {
			cancel()
		} else {
			// The reader stopped at the end of the answer; anything after
			// it would block doveadm on a full pipe.
			_, _ = io.Copy(io.Discard, pipe)
		}
	}
	waitErr := cmd.Wait()
	res := result{stderr: errOut.b.Bytes(), truncated: errOut.truncated}
	if readErr != nil {
		return res, readErr
	}
	if waitErr == nil {
		return res, nil
	}
	e := &Error{Args: args, Exit: exitNotExecd, Kind: ErrFailed, Stderr: strings.TrimSpace(string(res.stderr)), Err: waitErr}
	var ee *exec.ExitError
	switch {
	case errors.Is(dctx.Err(), context.DeadlineExceeded) && ctx.Err() == nil:
		e.Kind = ErrTimeout
		e.Err = fmt.Errorf("no answer within %s (%v)", timeout, waitErr)
	case errors.As(waitErr, &ee) && ee.ExitCode() >= 0:
		e.Exit = ee.ExitCode()
		e.Kind = kindOf(e.Exit)
	}
	return res, e
}

// splitLF is bufio.ScanLines without dropping a carriage return: a folder
// name ending in one keeps it.
func splitLF(data []byte, atEOF bool) (int, []byte, error) {
	if i := bytes.IndexByte(data, '\n'); i >= 0 {
		return i + 1, data[:i], nil
	}
	if atEOF && len(data) > 0 {
		return len(data), data, nil
	}
	return 0, nil, nil
}
