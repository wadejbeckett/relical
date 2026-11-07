package archive

// clock.go is the clock check of removal (plan 5.3 R0.4). The cut-off
// is the run's start less the minimum age, so a server clock that jumped
// forward would make younger mail look old enough. Before anything is
// removed, the destination's own time is read from the modification time
// of a snapshot file it holds: the snapshot this run wrote, else the
// newest one. It must be within max_clock_skew_seconds of the server's
// real clock, and the server's clock must not be earlier than the newest
// snapshot's time. Neither is the arithmetic clock of RELICAL_TEST_NOW
// (contract 4.3): the check always reads the real clock.

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// DestTime reads the modification time, at the destination, of the
// file of snapshot id of archive aid (<archive>/snapshots/<id>).
type DestTime func(ctx context.Context, aid, snapshot string) (time.Time, error)

// BatchRunner runs plain-file batches on a destination's transport
// (sftpbatch.Runner).
type BatchRunner interface {
	Run(ctx context.Context, b *sftpbatch.Batch) ([]string, error)
}

// SnapshotFileTime reads the modification time of the snapshot file id
// of archive aid, whose transport is tr: on a local transport by stat,
// over sftp by downloading the file with its times ("get -p", about a
// kilobyte) into a new directory of the archive's state directory, which
// is removed again.
func SnapshotFileTime(ctx context.Context, files BatchRunner, tr destination.Transport, p Paths, aid, id string) (time.Time, error) {
	if _, err := index.ParseSnapID(id); err != nil {
		return time.Time{}, fmt.Errorf("snapshot id %q is not 64 hex digits", id)
	}
	remote, err := tr.Path("snapshots", id)
	if err != nil {
		return time.Time{}, err
	}
	if tr.Kind == destination.TransportLocal {
		fi, err := os.Lstat(remote)
		if err != nil {
			return time.Time{}, err
		}
		if !fi.Mode().IsRegular() {
			return time.Time{}, fmt.Errorf("%s is not a regular file", remote)
		}
		return fi.ModTime(), nil
	}
	b := make([]byte, 6)
	if _, err := rand.Read(b); err != nil {
		return time.Time{}, err
	}
	dir := filepath.Join(p.Dir(aid), "clock-"+hex.EncodeToString(b))
	if err := os.Mkdir(dir, 0o700); err != nil {
		return time.Time{}, err
	}
	defer removeInState(p, aid, dir)
	local := filepath.Join(dir, id)
	batch := sftpbatch.New(tr)
	batch.GetTimes(remote, local)
	if _, err := files.Run(ctx, batch); err != nil {
		return time.Time{}, err
	}
	fi, err := os.Lstat(local)
	if err != nil {
		return time.Time{}, err
	}
	return fi.ModTime(), nil
}

// clockSkew checks the server's real clock now against dest, the
// destination's modification time of the snapshot probe, and against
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
