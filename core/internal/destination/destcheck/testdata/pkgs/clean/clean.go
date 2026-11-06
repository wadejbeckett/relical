// Package clean receives a Target and reads only the config's archive
// settings.
package clean

import (
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

func Use(t destination.Target, c *config.Config) string {
	return t.Repository + t.SftpArgs + t.Base + c.Archive.StageDir + c.ServerID
}
