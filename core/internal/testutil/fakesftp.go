package testutil

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// fakeSftp stands in for `sftp -b -`. It appends its argv (one argument
// per line, then a line "--") to $FAKE_SFTP_LOG.argv and its batch text
// to $FAKE_SFTP_LOG.batch, then runs the batch against the directory
// $FAKE_SFTP_ROOT, which plays the server's login directory (a relative
// remote path is below it, an absolute one is taken below it too). Like
// sftp it echoes each command as "sftp> ...", stops at the first failing
// command not prefixed with "-", lists with "ls -1a DIR" as DIR/NAME,
// removes only regular files with rm and only empty directories with
// rmdir, and keeps the remote file's times with "get -p".
//
// Before the batch runs it records, for every file in $FAKE_SFTP_WATCH
// (a local directory), the name and first line in $FAKE_SFTP_LOG.watch,
// and every file there holding $FAKE_SFTP_PLAIN in $FAKE_SFTP_LOG.plain.
// FAKE_SFTP_PUT_MTIME=<seconds since the epoch> gives every file put
// that modification time, as a server whose clock reads it would;
// FAKE_SFTP_CORRUPT_GET=1 makes get deliver one changed byte;
// FAKE_SFTP_FAIL=<command> makes that command fail;
// FAKE_SFTP_FAIL_AFTER=<n> makes every command after the n-th fail (a
// connection lost part way), in every batch, or with
// FAKE_SFTP_FAIL_AFTER_BATCH=<m> in the m-th batch the fake runs only.
const fakeSftp = `#!/bin/sh
log="$FAKE_SFTP_LOG"
root="$FAKE_SFTP_ROOT"
for a in "$@"; do printf '%s\n' "$a"; done >> "$log.argv"
echo -- >> "$log.argv"
if [ -n "$FAKE_SFTP_WATCH" ]; then
  for f in "$FAKE_SFTP_WATCH"/* "$FAKE_SFTP_WATCH"/.[!.]*; do
    [ -f "$f" ] || continue
    printf '%s %s\n' "${f##*/}" "$(head -n 1 "$f")" >> "$log.watch"
    if [ -n "$FAKE_SFTP_PLAIN" ] && grep -qF "$FAKE_SFTP_PLAIN" "$f"; then echo "$f" >> "$log.plain"; fi
  done
fi
batch=$(cat)
printf '%s\n' "$batch" >> "$log.batch"
echo "=== end of batch" >> "$log.batch"
this=$(grep -c '^=== end of batch$' "$log.batch")
after="$FAKE_SFTP_FAIL_AFTER"
if [ -n "$FAKE_SFTP_FAIL_AFTER_BATCH" ] && [ "$this" != "$FAKE_SFTP_FAIL_AFTER_BATCH" ]; then after=; fi
r() { case "$1" in /*) echo "$root$1" ;; *) echo "$root/$1" ;; esac; }
n=0
printf '%s\n' "$batch" | while read -r cmd a b c; do
  [ -z "$cmd" ] && continue
  keep=
  if [ "$cmd" = get ] && [ "$a" = -p ]; then keep=1; a=$b; b=$c; fi
  n=$((n+1))
  if [ -n "$after" ] && [ "$n" -gt "$after" ]; then
    echo "Connection closed" >&2; exit 1
  fi
  if [ -n "$keep" ]; then echo "sftp> get -p $a $b"; elif [ -n "$b" ]; then echo "sftp> $cmd $a $b"; else echo "sftp> $cmd $a"; fi
  ign=
  case "$cmd" in -*) ign=1; cmd=${cmd#-} ;; esac
  ok=0
  if [ "$cmd" = "$FAKE_SFTP_FAIL" ]; then
    ok=1
  else
    case "$cmd" in
      mkdir) mkdir "$(r "$a")" 2>/dev/null || ok=1 ;;
      put)
        cp "$a" "$(r "$b")" || ok=1
        if [ "$ok" = 0 ] && [ -n "$FAKE_SFTP_PUT_MTIME" ]; then touch -m -d "@$FAKE_SFTP_PUT_MTIME" "$(r "$b")" || ok=1; fi ;;
      rename) [ -e "$(r "$a")" ] && mv "$(r "$a")" "$(r "$b")" || ok=1 ;;
      get)
        if [ -n "$keep" ]; then cp -p "$(r "$a")" "$b" || ok=1; else cp "$(r "$a")" "$b" || ok=1; fi
        if [ "$ok" = 0 ] && [ -n "$FAKE_SFTP_CORRUPT_GET" ]; then printf 'x' >> "$b"; fi ;;
      rm) [ -f "$(r "$a")" ] && rm "$(r "$a")" || ok=1 ;;
      rmdir) rmdir "$(r "$a")" 2>/dev/null || ok=1 ;;
      ls)
        d=$(r "$b")
        [ -d "$d" ] || ok=1
        if [ "$ok" = 0 ]; then
          echo "$b/."; echo "$b/.."
          for f in "$d"/* "$d"/.[!.]*; do [ -e "$f" ] && echo "$b/${f##*/}"; done
        fi ;;
      *) ok=1 ;;
    esac
  fi
  if [ "$ok" != 0 ]; then
    echo "$cmd $a: failure" >&2
    [ -n "$ign" ] || exit 1
  fi
done
`

// FakeSftp is a fake sftp (see fakeSftp) over a fresh server directory.
type FakeSftp struct {
	Bin  string
	Root string // the server's login directory
	Log  string
	Env  map[string]string
}

// NewFakeSftp writes the fake and returns it with its FAKE_* environment.
func NewFakeSftp(t *testing.T) *FakeSftp {
	t.Helper()
	dir := t.TempDir()
	f := &FakeSftp{
		Bin:  write(t, "sftp", fakeSftp),
		Root: filepath.Join(dir, "server"),
		Log:  filepath.Join(dir, "log"),
	}
	if err := os.Mkdir(f.Root, 0o700); err != nil {
		t.Fatal(err)
	}
	f.Env = map[string]string{"FAKE_SFTP_LOG": f.Log, "FAKE_SFTP_ROOT": f.Root}
	return f
}

// Read returns one of the fake's logs ("argv", "batch", "watch",
// "plain"), "" when it was never written.
func (f *FakeSftp) Read(which string) string {
	b, _ := os.ReadFile(f.Log + "." + which)
	return string(b)
}

// Argvs returns the argv of each run.
func (f *FakeSftp) Argvs() [][]string {
	var out [][]string
	var cur []string
	for _, l := range strings.Split(f.Read("argv"), "\n") {
		switch l {
		case "--":
			out = append(out, cur)
			cur = nil
		case "":
		default:
			cur = append(cur, l)
		}
	}
	return out
}

// Batches returns the batch text of each run.
func (f *FakeSftp) Batches() []string {
	parts := strings.Split(f.Read("batch"), "=== end of batch\n")
	return parts[:len(parts)-1]
}

// PlainTempDir is a temporary directory whose path is made of plain
// components (letters, digits, ".", "_" and "-", none starting with "-"),
// as every local path of a plain-file batch must be: t.TempDir() when it
// is, else a directory below /tmp, removed when the test ends.
func PlainTempDir(t *testing.T) string {
	t.Helper()
	dir := t.TempDir()
	if plainPath(dir) {
		return dir
	}
	dir, err := os.MkdirTemp("/tmp", "relical-test-")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { os.RemoveAll(dir) })
	if !plainPath(dir) {
		t.Fatalf("no plain temporary directory: %s", dir)
	}
	return dir
}

func plainPath(p string) bool {
	for _, c := range strings.Split(strings.TrimPrefix(p, "/"), "/") {
		if c == "" || c == "." || c == ".." || c[0] == '-' {
			return false
		}
		for _, r := range c {
			if !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '.' || r == '_' || r == '-') {
				return false
			}
		}
	}
	return true
}
