package destination

import (
	"fmt"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// Escrow builds the escrow Target of cfg: the destination escrow.destination
// names (the default destination when it is empty), for the role
// RoleEscrow and the server's server_id, so its transport directory is
// <base>/_escrow/<server_id>. The escrow pipeline receives this Target
// and never the destination itself.
func Escrow(cfg *config.Config) (Target, error) {
	name := cfg.Escrow.Destination
	if name == "" {
		name = cfg.DefaultDestination
	}
	d, ok := cfg.Destinations[name]
	if !ok {
		return Target{}, fmt.Errorf("escrow destination %q is not defined", name)
	}
	t, err := Build(d, RoleEscrow, cfg.ServerID)
	if err != nil {
		return Target{}, fmt.Errorf("escrow destination %q: %w", name, err)
	}
	return t, nil
}
