package archive

import (
	"go/ast"
	"go/parser"
	"go/token"
	"io/fs"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

// thinWords are the restic commands that drop snapshots or data.
var thinWords = []string{"forget", "prune"}

// thinViolations parses every non-test Go file at or below dir (testdata,
// vendor and hidden directories skipped) and returns one line per place
// that could pass forget or prune to restic, or reach restic other than
// through an ArchiveRepo: a string literal with a word forget or prune
// (any case, leading dashes ignored), a selector whose name contains
// either, and any selector named Runner (restic.Runner, or a function
// handing out the generic runner, such as job.Env.Runner).
func thinViolations(dir string) ([]string, error) {
	fset := token.NewFileSet()
	var out []string
	err := filepath.WalkDir(dir, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if d.IsDir() {
			n := d.Name()
			if path != dir && (n == "testdata" || n == "vendor" || strings.HasPrefix(n, ".") || strings.HasPrefix(n, "_")) {
				return filepath.SkipDir
			}
			return nil
		}
		if !strings.HasSuffix(path, ".go") || strings.HasSuffix(path, "_test.go") {
			return nil
		}
		f, err := parser.ParseFile(fset, path, nil, parser.SkipObjectResolution)
		if err != nil {
			return err
		}
		ast.Inspect(f, func(n ast.Node) bool {
			switch x := n.(type) {
			case *ast.BasicLit:
				if x.Kind != token.STRING {
					return true
				}
				s, err := strconv.Unquote(x.Value)
				if err != nil {
					s = x.Value
				}
				for _, w := range strings.Fields(s) {
					w = strings.ToLower(strings.TrimLeft(w, "-"))
					for _, bad := range thinWords {
						if w == bad {
							out = append(out, fset.Position(x.Pos()).String()+": the string "+x.Value+" names restic "+bad)
						}
					}
				}
			case *ast.SelectorExpr:
				name := strings.ToLower(x.Sel.Name)
				for _, bad := range thinWords {
					if strings.Contains(name, bad) {
						out = append(out, fset.Position(x.Pos()).String()+": "+x.Sel.Name+" can "+bad+" a repository")
					}
				}
				if x.Sel.Name == "Runner" {
					out = append(out, fset.Position(x.Pos()).String()+": the generic restic runner (use restic.ArchiveRepo)")
				}
			}
			return true
		})
		return nil
	})
	return out, err
}

// No file of this package or below it passes forget or prune to restic
// or holds the generic runner, which could (plan 5.7): archive
// repositories are reached only through restic.ArchiveRepo, which has
// neither method.
func TestNoFileThinsAnArchive(t *testing.T) {
	v, err := thinViolations(".")
	if err != nil {
		t.Fatal(err)
	}
	if len(v) > 0 {
		t.Errorf("an archive is never forgotten or pruned:\n%s", strings.Join(v, "\n"))
	}
}

// The check itself finds each way in testdata/forget, and passes only the
// clean package and a package whose only violation is in a test file.
func TestThinViolationsFindsEachWay(t *testing.T) {
	for dir, want := range map[string]string{
		"clean":    "",
		"testonly": "",
		"literal":  `names restic forget`,
		"flag":     `names restic prune`,
		"runner":   "generic restic runner",
		"method":   "ForgetAll can forget",
		"nested":   `"PRUNE" names restic prune`,
	} {
		got, err := thinViolations(filepath.Join("testdata", "forget", dir))
		if err != nil {
			t.Fatalf("%s: %v", dir, err)
		}
		if want == "" {
			if len(got) != 0 {
				t.Errorf("%s: %q", dir, got)
			}
			continue
		}
		if len(got) != 1 || !strings.Contains(got[0], want) {
			t.Errorf("%s: %q, want one violation with %q", dir, got, want)
		}
	}
}
