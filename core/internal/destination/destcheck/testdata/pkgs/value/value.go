// Package value holds a destination without ever naming its type or a
// field, and hands it on.
package value

import (
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

func Hand(c *config.Config) (destination.Target, error) {
	_, d, err := c.DestinationFor("", "example.test")
	if err != nil {
		return destination.Target{}, err
	}
	return destination.Build(d, destination.RoleBackup, "example.test")
}
