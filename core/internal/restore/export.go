package restore

// The staging helpers of the mail restore, for the restore of archived
// mail (package archive), which stages and imports the same way.

// CheckSpace refuses a restore of size bytes in entries entries unless
// every file system that receives one of dirs' copies has room for it
// (see checkSpace).
func CheckSpace(size, entries uint64, dirs ...string) error {
	return checkSpace(size, entries, dirs...)
}

// ChownStage hands a staged tree to the mail user without following a
// symlink (see chownStage).
func ChownStage(stage string, uid, gid int) error { return chownStage(stage, uid, gid) }

// NewStage makes a staging directory below parent, locked for as long as
// the restore runs, and returns its removal (see newStage). Stale ones
// left by a killed restore are removed by CleanStale when their name
// starts with ArchiveStagePrefix.
func NewStage(parent, pattern string) (dir string, done func(), err error) {
	return newStage(parent, pattern)
}

// ArchiveStagePrefix starts the name of an archive restore's staging
// directory in <state_dir>/restore.
const ArchiveStagePrefix = "archive-"
