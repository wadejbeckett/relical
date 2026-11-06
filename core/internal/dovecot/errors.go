package dovecot

import (
	"errors"
	"fmt"
	"regexp"
	"strings"
)

// The kinds of doveadm failure, by exit code as Dovecot 2.3 and 2.4 give
// them (lab Q10). Test one with errors.Is(err, dovecot.ErrNoUser).
var (
	// ErrUsage: exit 64, an unknown option, command or status field.
	ErrUsage = errors.New("doveadm usage error")
	// ErrExists: exit 65, the folder to create exists already.
	ErrExists = errors.New("the folder exists")
	// ErrNoUser: exit 67, the mail user no longer exists.
	ErrNoUser = errors.New("the mail user does not exist")
	// ErrNoMailbox: exit 68, a folder named that does not exist. Dovecot
	// 2.4 gives it only from mailbox status, delete and rename; search,
	// fetch, expunge and import report a missing folder with exit 0.
	ErrNoMailbox = errors.New("the folder does not exist")
	// ErrFatal: exit 75, a malformed command (query, field) or a fetch that
	// met messages which vanished while it ran. Not a temporary failure:
	// retrying the same command gives the same answer unless the mailbox
	// changed.
	ErrFatal = errors.New("doveadm stopped with a fatal error")
	// ErrArgvTooLong: exit 126 from the shell, or refused before doveadm
	// runs: the arguments exceed what Linux passes to a program.
	ErrArgvTooLong = errors.New("the argument list is too long")
	// ErrTimeout: no answer within the deadline of the call.
	ErrTimeout = errors.New("doveadm did not answer in time")
	// ErrFailed: any other failure (another exit code, a signal, doveadm
	// could not be started).
	ErrFailed = errors.New("doveadm failed")
)

// Exit codes doveadm (and the shell, for 126) uses.
const (
	exitUsage    = 64
	exitExists   = 65
	exitNoUser   = 67
	exitNoBox    = 68
	exitFatal    = 75
	exitArgv     = 126
	exitNotExecd = -1
)

func kindOf(code int) error {
	switch code {
	case exitUsage:
		return ErrUsage
	case exitExists:
		return ErrExists
	case exitNoUser:
		return ErrNoUser
	case exitNoBox:
		return ErrNoMailbox
	case exitFatal:
		return ErrFatal
	case exitArgv:
		return ErrArgvTooLong
	}
	return ErrFailed
}

// Error is a doveadm call that failed. Its text keeps the 0.2 form
// "doveadm <first argument>: <cause>: <stderr>", which the extension's
// restore records already show.
type Error struct {
	Args   []string // the arguments doveadm was given
	Exit   int      // the exit code; -1 when doveadm did not exit by itself
	Kind   error    // one of the Err* values above
	Stderr string   // what doveadm wrote to stderr, trimmed
	Err    error    // the underlying error (an *exec.ExitError, a start failure)
}

func (e *Error) Error() string {
	name := "doveadm"
	if len(e.Args) > 0 {
		name += " " + e.Args[0]
	}
	cause := ""
	switch {
	case e.Err != nil:
		cause = e.Err.Error()
	case e.Kind != nil:
		cause = e.Kind.Error()
	}
	return fmt.Sprintf("%s: %s: %s", name, cause, e.Stderr)
}

// Is makes errors.Is(err, ErrNoUser) and the like true for an Error of that kind.
func (e *Error) Is(target error) bool { return target == e.Kind }

// Unwrap gives the underlying error, so errors.As still finds an *exec.ExitError.
func (e *Error) Unwrap() error { return e.Err }

// ExitCode is doveadm's exit code in err, or -1 when err is not a doveadm
// exit (nil, a timeout, a start failure, a parse error).
func ExitCode(err error) int {
	var e *Error
	if errors.As(err, &e) {
		return e.Exit
	}
	return exitNotExecd
}

// errorRE matches doveadm's error lines, which look like
// "doveadm(user@example.test)<pid><session>: Error: message" or "Error: message".
var errorRE = regexp.MustCompile(`(^|: )Error: `)

// ErrorLines returns every doveadm error line in stderr.
func ErrorLines(stderr []byte) []string { return ErrorLinesMentioning(stderr, "") }

// ErrorLinesMentioning returns the doveadm error lines in stderr that contain substr.
func ErrorLinesMentioning(stderr []byte, substr string) []string {
	var lines []string
	for _, l := range strings.Split(string(stderr), "\n") {
		if errorRE.MatchString(l) && strings.Contains(l, substr) {
			lines = append(lines, strings.TrimSpace(l))
		}
	}
	return lines
}
