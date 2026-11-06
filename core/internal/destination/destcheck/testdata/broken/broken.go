package broken

import "github.com/wadejbeckett/relical/core/internal/config"

func Read(d config.Destination) string { return d.NoSuchField }
