package inner

import "github.com/wadejbeckett/relical/core/internal/config"

func Env(ds map[string]config.Destination) int { return len(ds["x"].Env) }
