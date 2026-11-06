package base

import "github.com/wadejbeckett/relical/core/internal/config"

func Path(c *config.Config) string {
	b, _ := c.Base("")
	return b
}
