package archive

// verify.go is the read-back of removal (plan 5.3 R5). Each group of
// candidates (one snapshot, at most 2 GiB and 10,000 files) is restored
// from the destination through the job's fresh cache (contract A10) with
// include lines relative to the stage, /c/<h2>/<sha>, and every file is
// hashed against its name, right before R6 uses the proof.
//
// Fewer files than asked for is first a fault of the command: nothing of
// the group is removed and nothing changes state, and the third fault in
// a row for one snapshot raises an integrity alarm. A content becomes
// lost only when `restic ls` of its path in the same job shows the
// snapshot without it. A file that arrives and does not hash to its name
// makes its content bad, raises an integrity alarm and stops removal
// from the archive.

import (
	"context"
	"fmt"
	"path/filepath"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
)

// verifyDir is the read-back's target below the archive's state
// directory (3.5), emptied after each group.
func verifyDir(p Paths, aid string) string { return filepath.Join(p.Dir(aid), "verify") }

// readBack is R5 for group g: the contents it proved, nil when none.
func (rm *remover) readBack(ctx context.Context, g *group) map[index.SHA]bool {
	c := rm.c
	s, ok := rm.listing[g.id]
	if !ok || len(s.Paths) != 1 || !config.CleanAbs(s.Paths[0]) {
		rm.groupWarn("the read-back of snapshot %s cannot run: it is not in the snapshot listing read now with one stage path; its %s wait", g.id, plural(len(g.shas), "content", "contents"))
		return nil
	}
	stage := s.Paths[0]
	free := c.env.FreeSpace
	if free == nil {
		free = statfsFree
	}
	need := g.bytes + g.bytes/10 + minStateFree
	if n, err := free(c.env.Paths.Dir(c.aid)); err != nil || n < need {
		rm.groupWarn("the read-back of snapshot %s cannot run: the state file system has too little space to read back %s (%v); they wait", g.id, humanBytes(g.bytes), err)
		return nil
	}
	target := verifyDir(c.env.Paths, c.aid)
	if err := removeInState(c.env.Paths, c.aid, target); err != nil {
		rm.stop("the read-back directory could not be emptied: %v", err)
		return nil
	}
	defer removeInState(c.env.Paths, c.aid, target)
	ask := make([]string, len(g.shas))
	for i, sha := range g.shas {
		ask[i] = sha.String()
	}
	id, err := index.ParseSnapID(g.id)
	if err != nil {
		rm.stop("snapshot id %q: %v", g.id, err)
		return nil
	}
	got, err := rm.rb.RestoreInclude(ctx, g.id, stage, target, ask)
	if ctx.Err() != nil {
		return nil
	}
	if err != nil {
		rm.fault(id, fmt.Sprintf("restic restore failed: %v", err))
		return nil
	}
	if len(got.Found) < got.Requested {
		rm.fault(id, fmt.Sprintf("%d of %d files arrived", len(got.Found), got.Requested))
		var lost []index.SHA
		for _, sha := range got.Missing {
			present, err := rm.rb.LsPath(ctx, g.id, stage+"/"+stagedPath(mustSHA(sha)))
			if err != nil {
				rm.warn("restic ls of content %s in snapshot %s failed (%v); it is not marked lost", sha, g.id, err)
				continue
			}
			if !present {
				lost = append(lost, mustSHA(sha))
			}
		}
		if len(lost) > 0 {
			a, err := newAlarm(index.AlarmIntegrity, c.env.now(),
				fmt.Sprintf("snapshot %s exists but lacks %s the index recorded in it", g.id, plural(len(lost), "content", "contents")),
				map[string]any{"snapshot": g.id, "lost": shaStrings(lost)}, nil)
			if err == nil {
				var aid string
				aid, err = c.w.MarkLost(nil, lost, &a)
				rm.alarmed(aid)
			}
			if err != nil {
				rm.stop("contents absent from snapshot %s could not be recorded lost: %v", g.id, err)
			}
		}
		return nil
	}
	verified := map[index.SHA]bool{}
	var bad []index.SHA
	for _, sha := range g.shas {
		s := sha.String()
		ok, err := hashes(filepath.Join(target, stagedPath(sha)), s)
		if err != nil {
			rm.stop("the read-back of content %s could not be hashed: %v", s, err)
			return nil
		}
		if !ok {
			bad = append(bad, sha)
			continue
		}
		verified[sha] = true
	}
	if len(bad) > 0 {
		a, err := newAlarm(index.AlarmIntegrity, c.env.now(),
			fmt.Sprintf("%s read back from snapshot %s for removal did not hash to %s", plural(len(bad), "content", "contents"), g.id, pronoun(len(bad), "its name", "their names")),
			map[string]any{"snapshot": g.id, "bad": shaStrings(bad)}, nil)
		if err == nil {
			var aid string
			aid, err = c.w.MarkBad(bad, index.BadMismatch, &a)
			rm.alarmed(aid)
		}
		if err != nil {
			rm.warn("the bad read-back could not be recorded: %v", err)
		}
		rm.stop("the read-back of snapshot %s did not match what was archived; removal stops until the alarm is acknowledged", g.id)
		return nil
	}
	if err := c.w.ReadBackOK(id); err != nil {
		rm.warn("snapshot %s: %v", g.id, err)
	}
	rm.event(removalEvent{Kind: evReadBack, Snap: g.id, SHAs: ask})
	return verified
}

// fault counts a read-back of snapshot id that failed or brought back
// fewer files than asked for: nothing of the group is removed this run,
// and the third in a row raises an integrity alarm.
func (rm *remover) fault(id index.SnapID, what string) {
	c := rm.c
	a, err := newAlarm(index.AlarmIntegrity, c.env.now(),
		fmt.Sprintf("the removal read-back of snapshot %s failed %d times in a row; archive-repair can examine the repository", id, readBackFaultAlarmAt),
		map[string]any{"snapshot": id.String(), "error": what}, nil)
	if err != nil {
		rm.groupWarn("the read-back of snapshot %s: %s; nothing of it is removed this run (an alarm could not be made: %v)", id, what, err)
		return
	}
	n, aid, err := c.w.DumpFailed(id, readBackFaultAlarmAt, &a)
	if err != nil {
		rm.stop("the failed read-back of snapshot %s could not be recorded: %v", id, err)
		return
	}
	rm.alarmed(aid)
	rm.groupWarn("the read-back of snapshot %s: %s (%d in a row); nothing of it is removed this run", id, what, n)
}

func shaStrings(shas []index.SHA) []string {
	out := make([]string, len(shas))
	for i, s := range shas {
		out[i] = s.String()
	}
	return out
}

func mustSHA(s string) index.SHA {
	h, _ := index.ParseSHA(s)
	return h
}
