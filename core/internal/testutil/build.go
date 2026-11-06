package testutil

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"testing"
)

// The Go fakes (fake doveadm, fake restic) are programs, built once per
// test binary by MainWithFakes in the package's TestMain:
//
//	func TestMain(m *testing.M) { os.Exit(testutil.MainWithFakes(m)) }
//
// The shell fakes of fakes.go need no build and stay for the tests that
// use them.

const modulePath = "github.com/wadejbeckett/relical/core"

var fakes struct {
	dir string // holds doveadm, dovecot and restic
	err error
}

// MainWithFakes builds the Go fakes into a temporary directory, runs the
// tests and removes the directory. A failed build fails every test that
// asks for a fake, with the build's output.
func MainWithFakes(m *testing.M) int {
	dir, err := os.MkdirTemp("", "relical-fakes-")
	if err != nil {
		fmt.Fprintln(os.Stderr, "testutil: cannot make a directory for the fakes:", err)
		return 1
	}
	defer os.RemoveAll(dir)
	fakes.dir, fakes.err = dir, buildFakes(dir)
	return m.Run()
}

func goBin() string {
	p := filepath.Join(runtime.GOROOT(), "bin", "go")
	if _, err := os.Stat(p); err == nil {
		return p
	}
	return "go"
}

func buildFakes(dir string) error {
	cmd := exec.Command(goBin(), "build", "-mod=vendor", "-o", dir,
		modulePath+"/internal/testutil/cmd/fakedoveadm",
		modulePath+"/internal/testutil/cmd/fakerestic")
	cmd.Env = append(os.Environ(), "CGO_ENABLED=0")
	if out, err := cmd.CombinedOutput(); err != nil {
		return fmt.Errorf("building the Go fakes: %v\n%s", err, out)
	}
	for name, target := range map[string]string{"doveadm": "fakedoveadm", "dovecot": "fakedoveadm", "restic": "fakerestic"} {
		if err := os.Symlink(target, filepath.Join(dir, name)); err != nil {
			return err
		}
	}
	return nil
}

// fakeBin is the path of a built fake; the test fails when the package
// did not build them in TestMain.
func fakeBin(t testing.TB, name string) string {
	t.Helper()
	if fakes.dir == "" {
		t.Fatal("the Go fakes are not built: the package's TestMain must call testutil.MainWithFakes")
	}
	if fakes.err != nil {
		t.Fatal(fakes.err)
	}
	return filepath.Join(fakes.dir, name)
}
