package archive

// check.go is the weekly check slice of an archive (plan 5.7): inside the
// archive process, after the archive's copy and still under its run.lock
// (restic's check takes an exclusive lock, so it must never run beside a
// pass of the same archive), `restic unlock` and then `restic check
// --read-data-subset k/check_parts` with k = (ISO week mod check_parts) +
// 1, so every pack is read every check_parts weeks; then `restic stats
// --mode raw-data` for the archive's stored size. At most one archive is
// checked per process (scheduler.checked).

import (
	"context"
	"encoding/json"
	"fmt"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// CheckEvery is how often each archive is checked.
const CheckEvery = 7 * 24 * time.Hour

// CheckPart is the part of the packs the check at now reads: (ISO week
// mod parts) + 1.
func CheckPart(now time.Time, parts int) int {
	if parts < 1 {
		parts = 1
	}
	_, week := now.UTC().ISOWeek()
	return week%parts + 1
}

// checkRepo is what the check needs of the archive's repository.
type checkRepo interface {
	Unlock(ctx context.Context) error
	CheckSubset(ctx context.Context, k, n int) error
	StatsRaw(ctx context.Context) (uint64, error)
}

// check runs the archive's weekly check when it is due, under lock (the
// archive's run.lock, which Copy holds). It reports whether it ran a
// check, so the process checks no other archive. A check that finds
// damage raises an integrity alarm (removal stops until it is
// acknowledged) and fails the run; one that cannot reach the repository
// fails the run and is tried again by a later process.
func (s *scheduler) check(ctx context.Context, lock *RunLock, res *CopyResult) bool {
	aid := res.AID
	if lock.held(aid) != nil {
		return false
	}
	p := s.env.Copy.Paths
	w := index.NewWriter(p.Index(aid))
	m, err := readMeta(w)
	if err != nil {
		res.warn("the weekly check was not made: the index could not be read: %v", err)
		return false
	}
	now := s.env.Copy.now()
	if m.CheckLast > 0 && now.Sub(time.Unix(m.CheckLast, 0)) < CheckEvery {
		return false
	}
	var repo checkRepo
	switch {
	case s.env.checkRepo != nil:
		repo = s.env.checkRepo(aid)
	case s.env.Copy.RepoFor == nil:
		res.fail(fmt.Errorf("the weekly check needs the repository"))
		return true
	default:
		key, err := keys.ArchiveKeyPath(p.Keys, aid)
		if err != nil {
			res.fail(fmt.Errorf("the weekly check: %w", err))
			return true
		}
		r, err := s.env.Copy.RepoFor(aid, key)
		if err != nil {
			res.fail(fmt.Errorf("the weekly check: %w", err))
			return true
		}
		repo = r
	}
	parts := s.env.Cfg.Archive.CheckParts
	if parts < 1 {
		parts = 1
	}
	k := CheckPart(now, parts)
	if err := repo.Unlock(ctx); err != nil && ctx.Err() == nil {
		res.fail(fmt.Errorf("the weekly check: restic unlock: %w", err))
		return true
	}
	err = repo.CheckSubset(ctx, k, parts)
	if ctx.Err() != nil {
		return true
	}
	if err != nil {
		if restic.IsConnectionFailure(err.Error()) {
			res.fail(fmt.Errorf("the weekly check of part %d of %d could not reach the repository; it is made again by a later run: %w", k, parts, err))
			return true
		}
		detail, _ := json.Marshal(map[string]any{"detail": fmt.Sprintf("restic check of part %d of %d found errors: %v", k, parts, err), "part": k, "parts": parts})
		id, aerr := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: now.Unix(), Detail: detail})
		if aerr != nil {
			res.fail(fmt.Errorf("the weekly check found errors and its alarm could not be recorded: %v (%w)", err, aerr))
			return true
		}
		res.Alarms = append(res.Alarms, id)
		res.fail(fmt.Errorf("the weekly check of part %d of %d found errors (alarm %s; removal stops until it is acknowledged): %w", k, parts, id, err))
	}
	raw, serr := repo.StatsRaw(ctx)
	if serr != nil && ctx.Err() == nil {
		res.warn("the stored size could not be measured (restic stats): %v", serr)
	}
	if err := w.UpdateMeta(func(m *index.Meta) error {
		m.CheckLast = now.Unix()
		m.CheckNextPart = int64(k%parts + 1)
		if serr == nil {
			m.StoredRaw, m.StoredRawAt = int64(raw), now.Unix()
		}
		return nil
	}); err != nil {
		res.fail(fmt.Errorf("the weekly check: %w", err))
	}
	if err := writeSummary(p, aid); err != nil {
		res.fail(err)
	}
	return true
}
