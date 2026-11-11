package job

import (
	"context"
	"errors"

	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// FileExcludes turns the subscription's file_excludes, which are relative
// to each backed-up path, into restic --exclude patterns anchored to that
// path (the path glob-escaped, so a literal * or [ in it matches itself).
func FileExcludes(sub inventory.Subscription) []string {
	excludes := []string{}
	for _, p := range sub.Files {
		ep := GlobEscape(p)
		for _, x := range sub.FileExcludes {
			excludes = append(excludes, ep+"/"+x)
		}
	}
	return excludes
}

// BackupFiles backs up the subscription's files paths into one snapshot
// tagged files (and, in a job's run, job:<id> and relical-job). It stays
// on each path's file system and skips directories marked with a
// CACHEDIR.TAG.
func (e Env) BackupFiles(ctx context.Context, sub inventory.Subscription) Result {
	res := e.result(sub.Name, FilesTag, "backup")
	if !e.has(sub, FilesTag) {
		res.OK = true
		res.Note = "files is not among the subscription's features; nothing to back up"
		if e.Job != nil {
			res.Note = "files is not among the job's sources; nothing to back up"
		}
		return res
	}
	if len(sub.Files) == 0 {
		if e.Job != nil {
			// A job covers every subscription, with or without web
			// hosting; the inventory requires files paths only when
			// the 0.3.0 features include files.
			res.OK = true
			res.Note = NoWebsiteFilesNote
			return res
		}
		return failed(res, errors.New("the subscription has no files paths"))
	}
	r, err := e.openRepo(ctx, sub)
	if err != nil {
		return failed(res, err)
	}
	sum, err := r.Backup(ctx, sub.Files, e.tags(FilesTag), e.fileExcludes(sub), "--exclude-caches")
	return saved(res, sum, err)
}

// NoWebsiteFilesNote is the note of a job's Website files for a covered
// subscription without web hosting.
const NoWebsiteFilesNote = "the subscription has no website files (no web hosting); nothing to back up"
