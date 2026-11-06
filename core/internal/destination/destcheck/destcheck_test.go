package destcheck

import (
	"path/filepath"
	"strings"
	"testing"
)

// Each directory under testdata/pkgs is a package that reaches a destination
// one way; only "clean" may pass.
func TestViolations(t *testing.T) {
	cases := []struct {
		dir  string
		want []string // substrings, one per expected violation
	}{
		{"clean", nil},
		{"field", []string{"config.Destination", "Repository"}},
		{"sftpargs", []string{"config.Destination", "SftpArgs"}},
		{"destinations", []string{"Destinations"}},
		{"base", []string{"Base"}},
		{"archivefor", []string{"ArchiveFor"}},
		{"value", []string{"config.Destination"}},
		{"nested", []string{"config.Destination"}},
		{"testonly", nil},
	}
	for _, c := range cases {
		t.Run(c.dir, func(t *testing.T) {
			got, err := Violations(filepath.Join("testdata", "pkgs", c.dir))
			if err != nil {
				t.Fatal(err)
			}
			if len(c.want) == 0 {
				if len(got) != 0 {
					t.Errorf("violations in a clean package:\n%s", strings.Join(got, "\n"))
				}
				return
			}
			if len(got) == 0 {
				t.Fatalf("no violation found, want %q", c.want)
			}
			all := strings.Join(got, "\n")
			for _, w := range c.want {
				if !strings.Contains(all, w) {
					t.Errorf("violations do not mention %q:\n%s", w, all)
				}
			}
		})
	}
}

// A package below the given directory is checked too.
func TestViolationsWalksSubdirectories(t *testing.T) {
	got, err := Violations(filepath.Join("testdata", "pkgs"))
	if err != nil {
		t.Fatal(err)
	}
	for _, d := range []string{"field", "sftpargs", "destinations", "base", "archivefor", "value", "nested"} {
		found := false
		for _, v := range got {
			if strings.Contains(v, filepath.Join("testdata", "pkgs", d)+string(filepath.Separator)) {
				found = true
			}
		}
		if !found {
			t.Errorf("walking testdata missed the package %s", d)
		}
	}
	for _, v := range got {
		if strings.Contains(v, "clean") || strings.Contains(v, "testonly") {
			t.Errorf("a clean package reported: %s", v)
		}
	}
}

func TestViolationsOfAMissingDirectory(t *testing.T) {
	if _, err := Violations(filepath.Join("testdata", "no-such-directory")); err == nil {
		t.Error("a missing directory passed")
	}
}

// A directory whose code does not type-check is an error, never a pass.
func TestViolationsOfBrokenCode(t *testing.T) {
	if _, err := Violations(filepath.Join("testdata", "broken")); err == nil {
		t.Error("code that does not type-check passed")
	}
}
