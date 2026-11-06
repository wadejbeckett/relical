package dovecot

import (
	"context"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

// fakeDoveadm records its arguments (NUL-separated) in $FAKE_ARGS, prints
// $FAKE_OUT to stdout and $FAKE_ERR and the file $FAKE_ERRFILE to stderr, sleeps $FAKE_SLEEP seconds
// (recording a SIGTERM in $FAKE_ARGS.term), and exits $FAKE_EXIT.
const fakeDoveadm = `#!/bin/sh
trap 'echo term > "$FAKE_ARGS.term"; kill $! 2>/dev/null; exit 143' TERM
printf '%s\0' "$@" > "$FAKE_ARGS"
[ -n "$FAKE_OUT" ] && cat "$FAKE_OUT"
[ -n "$FAKE_ERR" ] && printf '%s\n' "$FAKE_ERR" >&2
[ -n "$FAKE_ERRFILE" ] && cat "$FAKE_ERRFILE" >&2
if [ -n "$FAKE_SLEEP" ]; then
  sleep "$FAKE_SLEEP" >/dev/null 2>&1 &
  wait
fi
exit "${FAKE_EXIT:-0}"
`

type fake struct {
	t    *testing.T
	dir  string
	c    *Client
	args string
}

func newFake(t *testing.T) *fake {
	t.Helper()
	dir := t.TempDir()
	bin := filepath.Join(dir, "doveadm")
	if err := os.WriteFile(bin, []byte(fakeDoveadm), 0o755); err != nil {
		t.Fatal(err)
	}
	f := &fake{t: t, dir: dir, args: filepath.Join(dir, "args")}
	f.c = &Client{Bin: bin, Env: map[string]string{"FAKE_ARGS": f.args}}
	return f
}

// out makes the fake print s, or the testdata file name when s names one.
func (f *fake) out(s string) {
	f.t.Helper()
	if b, err := os.ReadFile(filepath.Join("testdata", s)); err == nil {
		s = string(b)
	}
	p := filepath.Join(f.dir, "out")
	if err := os.WriteFile(p, []byte(s), 0o600); err != nil {
		f.t.Fatal(err)
	}
	f.c.Env["FAKE_OUT"] = p
}

// errFile makes the fake write s to stderr.
func (f *fake) errFile(s string) {
	f.t.Helper()
	p := filepath.Join(f.dir, "err")
	if err := os.WriteFile(p, []byte(s), 0o600); err != nil {
		f.t.Fatal(err)
	}
	f.c.Env["FAKE_ERRFILE"] = p
}

// argv is what the fake was last given.
func (f *fake) argv() []string {
	f.t.Helper()
	b, err := os.ReadFile(f.args)
	if err != nil {
		f.t.Fatalf("doveadm did not run: %v", err)
	}
	return strings.Split(strings.TrimSuffix(string(b), "\x00"), "\x00")
}

func (f *fake) ran() bool {
	_, err := os.Stat(f.args)
	return err == nil
}

func sameArgv(t *testing.T, got []string, want ...string) {
	t.Helper()
	if strings.Join(got, "\x00") != strings.Join(want, "\x00") {
		t.Errorf("argv\n got %q\nwant %q", got, want)
	}
}

// Every exit code of the lab table maps to its kind, and ExitCode gives it back.
func TestExitCodesAreClassified(t *testing.T) {
	for code, kind := range map[string]error{
		"64": ErrUsage, "65": ErrExists, "67": ErrNoUser, "68": ErrNoMailbox, "75": ErrFatal, "126": ErrArgvTooLong, "1": ErrFailed, "89": ErrFailed,
	} {
		f := newFake(t)
		f.c.Env["FAKE_EXIT"] = code
		f.c.Env["FAKE_ERR"] = "doveadm(alice@example.test): Error: cmd mailbox delete: something"
		err := f.c.MailboxDelete(context.Background(), "alice@example.test", "INBOX.X")
		if !errors.Is(err, kind) {
			t.Errorf("exit %s: %v is not %v", code, err, kind)
		}
		for _, other := range []error{ErrUsage, ErrExists, ErrNoUser, ErrNoMailbox, ErrFatal, ErrArgvTooLong, ErrTimeout, ErrFailed} {
			if other != kind && errors.Is(err, other) {
				t.Errorf("exit %s is also %v", code, other)
			}
		}
		if got := ExitCode(err); strconv.Itoa(got) != code || !strings.Contains(err.Error(), "exit status "+code+": ") {
			t.Errorf("exit %s: ExitCode %d, text %q", code, got, err)
		}
		var ee *exec.ExitError
		if !errors.As(err, &ee) {
			t.Errorf("exit %s: the exec error is not reachable: %v", code, err)
		}
	}
	if ExitCode(nil) != -1 || ExitCode(errors.New("x")) != -1 {
		t.Error("ExitCode of a non-doveadm error")
	}
}

// The text keeps the 0.2 form the extension's restore records show.
func TestErrorTextKeepsTheOldForm(t *testing.T) {
	f := newFake(t)
	f.c.Env["FAKE_EXIT"] = "89"
	f.c.Env["FAKE_ERR"] = "doveconf: Fatal: x"
	_, err := f.c.ListUTF8(context.Background())
	if err == nil || err.Error() != "doveadm config: exit status 89: doveconf: Fatal: x" {
		t.Fatalf("err = %v", err)
	}
}

// A call that does not answer within the deadline is stopped with SIGTERM
// and reported as a timeout.
func TestDeadlineStopsTheCall(t *testing.T) {
	f := newFake(t)
	f.c.Timeout = 300 * time.Millisecond
	f.c.Env["FAKE_SLEEP"] = "30"
	start := time.Now()
	err := f.c.MailboxDelete(context.Background(), "alice@example.test", "INBOX.X")
	if !errors.Is(err, ErrTimeout) || !strings.Contains(err.Error(), "no answer within 300ms") {
		t.Fatalf("err = %v", err)
	}
	if d := time.Since(start); d > 10*time.Second {
		t.Errorf("took %s", d)
	}
	if _, err := os.Stat(f.args + ".term"); err != nil {
		t.Error("doveadm was not sent SIGTERM")
	}
}

// Cancellation also sends SIGTERM, and is not a timeout.
func TestCancellationIsNotATimeout(t *testing.T) {
	f := newFake(t)
	f.c.Env["FAKE_SLEEP"] = "30"
	ctx, cancel := context.WithCancel(context.Background())
	time.AfterFunc(300*time.Millisecond, cancel)
	err := f.c.MailboxDelete(ctx, "alice@example.test", "INBOX.X")
	if err == nil || errors.Is(err, ErrTimeout) || !errors.Is(err, ErrFailed) {
		t.Fatalf("err = %v", err)
	}
	if _, err := os.Stat(f.args + ".term"); err != nil {
		t.Error("doveadm was not sent SIGTERM")
	}
}

// The environment holds PATH and the client's own variables only.
func TestEnvironmentIsPathOnly(t *testing.T) {
	t.Setenv("RELICAL_SECRET_TEST", "leak")
	f := newFake(t)
	bin := f.c.Bin
	script := "#!/bin/sh\nprintf '%s\\0' \"$@\" > \"$FAKE_ARGS\"\nenv | sort\n"
	if err := os.WriteFile(bin, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	var names []string
	if err := f.c.List(context.Background(), "alice@example.test", func(l string) error {
		names = append(names, strings.SplitN(l, "=", 2)[0])
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	for _, n := range names {
		switch n {
		case "PATH", "FAKE_ARGS", "PWD", "SHLVL", "_":
		default:
			t.Errorf("doveadm saw %s", n)
		}
	}
}

// An argument vector Linux would refuse is refused before doveadm runs.
func TestArgvLimitsAreCheckedFirst(t *testing.T) {
	f := newFake(t)
	err := f.c.MailboxDelete(context.Background(), "alice@example.test", "INBOX."+strings.Repeat("x", maxArg))
	if !errors.Is(err, ErrArgvTooLong) || f.ran() {
		t.Fatalf("err = %v, ran %v", err, f.ran())
	}
	if err := checkArgv(make([]string, 0)); err != nil {
		t.Error(err)
	}
	many := make([]string, 20)
	for i := range many {
		many[i] = strings.Repeat("y", 60*1024)
	}
	if err := checkArgv(many); err == nil {
		t.Error("1.2 MB of arguments accepted")
	}
	if err := checkArgv([]string{"a\x00b"}); err == nil {
		t.Error("a NUL byte accepted")
	}
}

// A line longer than 1 MiB fails the read; one just under it is read.
func TestLineLimit(t *testing.T) {
	f := newFake(t)
	f.out("mailbox\n" + strings.Repeat("x", MaxLine+1) + "\n")
	err := f.c.List(context.Background(), "alice@example.test", func(string) error { return nil })
	if !errors.Is(err, ErrLineTooLong) || !strings.Contains(err.Error(), "mailbox list for alice@example.test") {
		t.Fatalf("err = %v", err)
	}
	f.out(strings.Repeat("x", MaxLine-1) + "\nINBOX\r\n")
	var got []string
	if err := f.c.List(context.Background(), "alice@example.test", func(l string) error {
		got = append(got, l)
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if len(got) != 2 || len(got[0]) != MaxLine-1 || got[1] != "INBOX\r" {
		t.Errorf("lines %d, last %q", len(got), got[len(got)-1])
	}
}

// Reading stops at the caller's error, and doveadm is stopped then,
// without waiting for it to finish: the answer is streamed, not buffered.
func TestAnswerIsStreamed(t *testing.T) {
	f := newFake(t)
	f.out("fetch-23-inbox.tab")
	f.c.Env["FAKE_SLEEP"] = "30"
	stop := errors.New("enough")
	var uids []uint32
	start := time.Now()
	err := f.c.Fetch(context.Background(), "alice@example.test", "d588773410aced6ade0d0000d23dd890", []string{"uid", "guid"}, func(m Message) error {
		uids = append(uids, m.UID)
		if m.UID == 2 {
			return stop
		}
		return nil
	})
	if err != stop {
		t.Fatalf("err = %v", err)
	}
	if len(uids) != 2 {
		t.Errorf("uids %v", uids)
	}
	if d := time.Since(start); d > 10*time.Second {
		t.Errorf("the call waited for doveadm to finish: %s", d)
	}
	if _, err := os.Stat(f.args + ".term"); err != nil {
		t.Error("doveadm was not stopped with SIGTERM")
	}

	// And rows reach the caller while doveadm is still running.
	f = newFake(t)
	f.out("fetch-23-inbox.tab")
	f.c.Env["FAKE_SLEEP"] = "3"
	var first time.Duration
	start = time.Now()
	if err := f.c.Fetch(context.Background(), "alice@example.test", "d588773410aced6ade0d0000d23dd890", []string{"uid"}, func(m Message) error {
		if first == 0 {
			first = time.Since(start)
		}
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	if total := time.Since(start); first == 0 || total-first < 2*time.Second {
		t.Errorf("first row after %s of %s: the answer was buffered", first, total)
	}
}

// A doveadm that cannot be started is ErrFailed, with no exit code.
func TestMissingBinary(t *testing.T) {
	c := &Client{Bin: filepath.Join(t.TempDir(), "nope")}
	err := c.MailboxDelete(context.Background(), "alice@example.test", "INBOX.X")
	if !errors.Is(err, ErrFailed) || ExitCode(err) != -1 {
		t.Fatalf("err = %v", err)
	}
}

func TestErrorLines(t *testing.T) {
	stderr := []byte("doveadm(alice@example.test)<3380><abc>: Error: opendir(/srv/src) failed: Permission denied\nError: bare /srv/src\nInfo: Error: /srv/src mid-line\nError: other\nnoise /srv/src\nWarning: Fixed a duplicate\n")
	got := ErrorLinesMentioning(stderr, "/srv/src")
	if len(got) != 3 || !strings.HasPrefix(got[0], "doveadm(") || got[1] != "Error: bare /srv/src" {
		t.Errorf("%q", got)
	}
	if all := ErrorLines(stderr); len(all) != 4 {
		t.Errorf("%q", all)
	}
}
