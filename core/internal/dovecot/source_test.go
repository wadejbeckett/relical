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

// Only expunge.go builds an expunge argument vector: no other source file
// of the core passes "expunge" to doveadm, so every removal goes through
// Expunge with its guarded query (plan 5.3 R6e). The fakes under testutil
// model doveadm and are not the core.
func TestNoOtherFileBuildsAnExpunge(t *testing.T) {
	root := filepath.Join("..", "..")
	err := filepath.WalkDir(root, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if d.IsDir() && (d.Name() == "testutil" || d.Name() == "vendor") {
			return filepath.SkipDir
		}
		if d.IsDir() || !strings.HasSuffix(p, ".go") || strings.HasSuffix(p, "_test.go") {
			return nil
		}
		if filepath.Base(p) == "expunge.go" && filepath.Base(filepath.Dir(p)) == "dovecot" {
			return nil
		}
		b, err := os.ReadFile(p)
		if err != nil {
			return err
		}
		if strings.Contains(string(b), `"expunge"`) {
			t.Errorf("%s builds an expunge", p)
		}
		return nil
	})
	if err != nil {
		t.Fatal(err)
	}
}
