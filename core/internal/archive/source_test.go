package archive

import (
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/destination/destcheck"
)

// No file of this package or below it reaches a destination's repository
// string, sftp_args or any other config.Destination field: every
// pipeline here receives a destination.Target (plan 7a.1), so milestone 2
// adds destination types without touching it.
func TestNoFileReadsConfigDestination(t *testing.T) {
	v, err := destcheck.Violations(".")
	if err != nil {
		t.Fatal(err)
	}
	if len(v) > 0 {
		t.Errorf("build a destination.Target with destination.Build outside this package and pass it in:\n%s", strings.Join(v, "\n"))
	}
}
