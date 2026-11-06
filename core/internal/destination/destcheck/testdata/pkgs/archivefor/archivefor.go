package archivefor

import "github.com/wadejbeckett/relical/core/internal/config"

func Repo(c *config.Config) error {
	_, _, err := c.ArchiveFor("", "a0123456789abcdef")
	return err
}
