package testonly

import (
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
)

func TestBuildsADestination(t *testing.T) {
	d := config.Destination{Repository: "/srv/relical/{subscription}"}
	_ = d.Repository
}
