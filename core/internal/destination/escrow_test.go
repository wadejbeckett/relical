package destination

import (
	"reflect"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// Escrow builds the target of escrow.destination, or of the default
// destination when it is empty, for the server's server_id.
func TestEscrowTargetOfTheConfig(t *testing.T) {
	local := config.Destination{Repository: "/srv/relical/{subscription}", ArchiveRepository: "/srv/relical/_archive/{archive}"}
	cfg := &config.Config{
		ServerID:           "host.example.test",
		DefaultDestination: "storagebox",
		Destinations:       map[string]config.Destination{"storagebox": storageBox, "disk": local},
	}
	got, err := Escrow(cfg)
	if err != nil {
		t.Fatal(err)
	}
	if got.Transport.Kind != TransportSFTP || got.Transport.Dir != "relical/_escrow/host.example.test" || !reflect.DeepEqual(got.Transport.Args, storageBoxArgs) {
		t.Errorf("default destination: %+v", got.Transport)
	}

	cfg.Escrow.Destination = "disk"
	got, err = Escrow(cfg)
	if err != nil {
		t.Fatal(err)
	}
	if got.Transport.Kind != TransportLocal || got.Transport.Dir != "/srv/relical/_escrow/host.example.test" {
		t.Errorf("named destination: %+v", got.Transport)
	}

	cfg.Escrow.Destination = "missing"
	if _, err := Escrow(cfg); err == nil || !strings.Contains(err.Error(), `"missing"`) {
		t.Errorf("undefined destination: %v", err)
	}
	cfg.Escrow.Destination = ""
	cfg.ServerID = "-oProxyCommand=x"
	if _, err := Escrow(cfg); err == nil {
		t.Error("a server id that is not one plain component built an escrow target")
	}
}

func TestPlainPathHelpers(t *testing.T) {
	for _, c := range []string{"relical", "_escrow", ".part-x.tar.age", "a-b_c.d"} {
		if !PlainComponent(c) {
			t.Errorf("PlainComponent(%q) = false", c)
		}
	}
	for _, c := range []string{"", ".", "..", "-x", "a b", "a*", "a/b", "a\"b", "#x"} {
		if PlainComponent(c) {
			t.Errorf("PlainComponent(%q) = true", c)
		}
	}
	if !PlainPath("/var/lib/relical/tmp") || !PlainPath("relical/_escrow") {
		t.Error("PlainPath refused a plain path")
	}
	for _, p := range []string{"", "/", "relical//x", "relical/../x", "/a b"} {
		if PlainPath(p) {
			t.Errorf("PlainPath(%q) = true", p)
		}
	}
}
