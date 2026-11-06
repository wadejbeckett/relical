package destination

import (
	"strings"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// buildLocal sets the transport of a local-path destination: its base
// directory, which must be a clean absolute path of plain components.
func buildLocal(t *Target, dir string) {
	if t.Base == "" {
		t.Transport = noTransport("the destination has no archive_repository, so no base")
		return
	}
	p := strings.TrimPrefix(t.Base, "local:")
	if !config.CleanAbs(p) || !plainPath(p) {
		t.Transport = noTransport("the local base %q must be a clean absolute path of plain components (letters, digits, ., _ and -)", p)
		return
	}
	t.Transport = Transport{Kind: TransportLocal, Base: p}
	if dir != "" {
		t.Transport.Dir = p + "/" + dir
	}
}
