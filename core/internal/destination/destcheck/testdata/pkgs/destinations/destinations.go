package destinations

import "github.com/wadejbeckett/relical/core/internal/config"

func Count(c *config.Config) int { return len(c.Destinations) }
