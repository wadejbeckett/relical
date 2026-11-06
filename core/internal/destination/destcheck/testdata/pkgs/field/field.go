package field

import "github.com/wadejbeckett/relical/core/internal/config"

type holder struct{ d config.Destination }

func Read(h holder) string { return h.d.Repository }
