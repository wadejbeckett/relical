// Command fakedoveadm is the fake doveadm of the unit tests: a stateful
// model of Dovecot over real Maildirs (see package dovecotmodel). Tests
// build it in TestMain with testutil.BuildFakes and drive it through
// testutil.Dovecot. Installed under the name "dovecot" it answers
// "dovecot --version".
package main

import (
	"os"

	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
)

func main() {
	os.Exit(dovecotmodel.Main(os.Args, os.Stdout, os.Stderr, os.Getenv))
}
