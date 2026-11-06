// Command fakerestic is the stateful fake restic of the unit tests (see
// package resticmodel). Tests build it in TestMain with
// testutil.MainWithFakes and drive it through testutil.Restic.
package main

import (
	"os"

	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

func main() {
	os.Exit(resticmodel.Main(os.Args, os.Stdout, os.Stderr, os.Getenv))
}
