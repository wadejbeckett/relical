package clean

import "github.com/wadejbeckett/relical/core/internal/restic"

// Copy runs only what an ArchiveRepo offers; words such as "forgotten"
// or "pruned" in text are fine.
func Copy(a restic.ArchiveRepo) string {
	_ = a.Unlock
	return "nothing forgotten, nothing pruned"
}
