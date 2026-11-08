package archive

// clock.go is the clock check of removal (plan 5.3 R0.4). The cut-off
// is the run's start less the minimum age, so a server clock that jumped
// forward would make younger mail look old enough. Before anything is
// removed, the destination's own time is read now: a small probe file is
// written to the archive's directory, its modification time (which the
// destination sets from its own clock) is read back, and the probe is
// removed, all in one batch. That time must be within
// max_clock_skew_seconds of the server's real clock, and the server's
// clock must not be earlier than the newest snapshot's time. Neither is
// the arithmetic clock of RELICAL_TEST_NOW (contract 4.3): the check
// always reads the real clock. The time of an existing snapshot file is
// not used: it is as old as the last run that wrote one, which says
// nothing about the clocks.

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"time"

	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// DestTime reads the destination's time now for archive aid: the
// modification time the destination gives a file written to the
// archive's directory now (ProbeTime).
type DestTime func(ctx context.Context, aid string) (time.Time, error)

// BatchRunner runs plain-file batches on a destination's transport
// (sftpbatch.Runner).
type BatchRunner interface {
	Run(ctx context.Context, b *sftpbatch.Batch) ([]string, error)
}

// clockProbeRE matches the name of a clock probe in an archive's
// directory: purge deletes one a stopped check left.
var clockProbeRE = regexp.MustCompile(`^clock-[0-9a-f]{12}$`)

// ProbeTime reads the destination's time now for archive aid, whose
// transport is tr: in one batch it uploads a probe file
// clock-<12 hex digits> to the archive's directory (the destination sets
// its modification time from its own clock), downloads it with its times
// ("get -p") into a new directory of the archive's state directory, and
// removes it. The local directory is removed again. On a local transport
// the same operations run on the local file system.
func ProbeTime(ctx context.Context, files BatchRunner, tr destination.Transport, p Paths, aid string) (time.Time, error) {
	b := make([]byte, 6)
	if _, err := rand.Read(b); err != nil {
		return time.Time{}, err
	}
	name := "clock-" + hex.EncodeToString(b)
	remote, err := tr.Path(name)
	if err != nil {
		return time.Time{}, err
	}
	dir := filepath.Join(p.Dir(aid), name)
	if err := os.Mkdir(dir, 0o700); err != nil {
		return time.Time{}, err
	}
	defer removeInState(p, aid, dir)
	probe, back := filepath.Join(dir, "probe"), filepath.Join(dir, "back")
	if err := os.WriteFile(probe, []byte("relical clock probe\n"), 0o600); err != nil {
		return time.Time{}, err
	}
	batch := sftpbatch.New(tr)
	batch.Put(probe, remote)
	batch.GetTimes(remote, back)
	batch.Remove(remote)
	if _, err := files.Run(ctx, batch); err != nil {
		return time.Time{}, err
	}
	fi, err := os.Lstat(back)
	if err != nil {
		return time.Time{}, err
	}
	return fi.ModTime(), nil
}

// clockSkew checks the server's real clock now against dest, the
// destination's time read just before (ProbeTime), and against
// newest, the time of the newest snapshot: it returns the skew in
// seconds (now less dest), or why removal must not run.
func clockSkew(now, dest, newest time.Time, maxSkew int) (int64, error) {
	if dest.IsZero() {
		return 0, errors.New("the destination gave no time")
	}
	skew := int64(now.Sub(dest) / time.Second)
	abs := skew
	if abs < 0 {
		abs = -abs
	}
	if abs > int64(maxSkew) {
		return skew, fmt.Errorf("the server clock and the destination's differ by %d seconds, more than max_clock_skew_seconds (%d)", skew, maxSkew)
	}
	if now.Before(newest) {
		return skew, fmt.Errorf("the server clock (%s) is earlier than the newest snapshot (%s)", stamp(now), stamp(newest))
	}
	return skew, nil
}
