package archive

// grace.go is the removal grace of plan 5.3 R0.6: removal waits
// removal_grace_hours after the settings widen it, that is after the mode
// became copy-delete or the minimum age became smaller. The index keeps
// what it last saw (meta mode_seen and age_seen) and when the settings
// last widened (widened_at). An absent mode_seen reads copy and an absent
// age_seen reads unbounded (3.4), so a new archive, a rebuilt one and an
// adopted or resumed one (all three start without them) in a
// copy-and-delete subscription start a grace of their own.

import (
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

// widens reports whether the settings mode and ageDays remove more than
// what the index last saw: copy-delete after copy, or a smaller age (any
// age after an unbounded one).
func widens(m index.Meta, mode string, ageDays int) bool {
	if mode != ModeCopyDelete {
		return false
	}
	if m.Mode() != ModeCopyDelete {
		return true
	}
	seen, bounded := m.Age()
	return !bounded || int64(ageDays) < seen
}

// ModeCopyDelete is the archive mode that removes archived mail from the
// mailboxes (4.2).
const ModeCopyDelete = "copy-delete"

// observeSettings records the inventory's removal settings in meta
// (mode_seen, age_seen), and widened_at = now when they widen removal.
// It returns the meta after the change; nothing is written when nothing
// changed. now is the arithmetic clock (contract 4.3), as for the grace.
func observeSettings(w *index.Writer, mode string, ageDays int, now time.Time) (index.Meta, error) {
	var out index.Meta
	err := w.UpdateMeta(func(m *index.Meta) error {
		if widens(*m, mode, ageDays) {
			m.WidenedAt = now.Unix()
		}
		m.ModeSeen, m.AgeSeen = mode, int64(ageDays)
		out = *m
		return nil
	})
	return out, err
}

// graceDue is when the grace of meta m ends; ok is false when removal is
// not in a grace period at now (the settings never widened, or the grace
// has passed).
func graceDue(m index.Meta, graceHours int, now time.Time) (due time.Time, ok bool) {
	if m.WidenedAt <= 0 {
		return time.Time{}, false
	}
	due = time.Unix(m.WidenedAt, 0).Add(time.Duration(graceHours) * time.Hour)
	return due, now.Before(due)
}

// setGrace stores the grace row: the counts removal would remove when the
// grace ends, which the screens show; nil clears it.
func setGrace(w *index.Writer, m index.Meta, due time.Time, messages int, bytes uint64) error {
	return w.SetGrace(&index.Grace{Created: m.WidenedAt, Due: due.Unix(), Messages: uint32(messages), Bytes: bytes})
}
