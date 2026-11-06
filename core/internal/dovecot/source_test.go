package dovecot

import (
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// This package is the one place that runs doveadm: no other source file
// of the core that knows the doveadm binary starts a program itself.
func TestNoOtherFileRunsDoveadm(t *testing.T) {
	root := filepath.Join("..", "..")
	found := false
	err := filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if d.IsDir() || !strings.HasSuffix(p, ".go") || strings.HasSuffix(p, "_test.go") {
			return nil
		}
		b, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		src := string(b)
		if !strings.Contains(src, "DoveadmBin") {
			return nil
		}
		found = true
		if strings.Contains(src, `"os/exec"`) || strings.Contains(src, "syscall.Exec") || strings.Contains(src, "os.StartProcess") {
			t.Errorf("%s knows the doveadm binary and starts programs itself", p)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
	if !found {
		t.Fatal("no source file names DoveadmBin: the walk did not reach the core")
	}
}
