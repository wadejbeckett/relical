package archive

// confirm.go is the confirmation at copy time (plan 5.2): a snapshot that
// restic wrote and the index recorded as pending is read back from the
// destination (restic dump --archive tar of the stage, through the run's
// fresh-cache read-back, contract A10) and every content is judged by its
// own bytes. Good contents become confirmed; a member that is absent or
// does not hash to its name makes its content bad and the folders holding
// it dirty, so the next run stages it again. Only a member whose stage
// path restic itself named as unreadable in an exit-3 backup is bad
// without an alarm: that is a file restic could not read here, not damage
// at the destination. A read-back that fails as a whole changes no
// content and is counted; the third failure in a row raises an alarm.

import (
	"archive/tar"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"sort"
	"strings"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// dumpFailureAlarmAt is the count of read-back failures in a row of one
// snapshot that raises an integrity alarm (5.2 step 4).
const dumpFailureAlarmAt = 3

// ReadBackConfirmer is plan 5.2: the Confirmer of the archive copy.
type ReadBackConfirmer struct{}

// Confirm reads batch b back and records what it found (5.2).
func (ReadBackConfirmer) Confirm(ctx context.Context, r *Run, b Committed) (Confirmed, error) {
	c, _, err := confirmSnapshot(ctx, r, b.Snapshot, r.Stage, b.Checkpoint)
	return c, err
}

// member is what the read-back found for one expected content: present,
// and good when its bytes hash to its name and have its size.
type member struct {
	good bool
}

// readBack is one read-back of a snapshot's stage.
type readBack struct {
	// members are the expected contents present in the snapshot.
	members map[index.SHA]member
	// manifest and checkpoint are the sums of those members, when present.
	manifest, checkpoint *manifest.Sum
}

// dumpError is a read-back that failed as a whole: restic's dump failed
// or its tar stream could not be read.
type dumpError struct{ err error }

func (e *dumpError) Error() string { return e.err.Error() }
func (e *dumpError) Unwrap() error { return e.err }

// readBackSnapshot streams `restic dump --archive tar <snap>:<stage> /`
// and hashes the members it is asked about (expected: SHA-256 to size)
// and the manifest and checkpoint files. Members it is not asked about
// are skipped unread. Memory is bounded by the expected set: no member is
// held. The stream is drained to its end whatever happens, so restic
// never blocks on a full pipe.
func readBackSnapshot(ctx context.Context, rb *restic.ReadBack, snap, stage string, expected map[index.SHA]uint64) (readBack, error) {
	pr, pw := io.Pipe()
	done := make(chan error, 1)
	go func() {
		err := rb.DumpTar(ctx, snap, stage, pw)
		pw.CloseWithError(err)
		done <- err
	}()
	res, perr := readTar(pr, expected)
	io.Copy(io.Discard, pr)
	derr := <-done
	if ctx.Err() != nil {
		return res, ctx.Err()
	}
	if derr != nil {
		return res, &dumpError{err: fmt.Errorf("restic dump of snapshot %s: %w", snap, derr)}
	}
	if perr != nil {
		return res, &dumpError{err: fmt.Errorf("the read-back of snapshot %s: %w", snap, perr)}
	}
	return res, nil
}

// contentMember parses a member name c/<h2>/<sha>.
func contentMember(name string) (index.SHA, bool) {
	parts := strings.Split(name, "/")
	if len(parts) != 3 || parts[0] != "c" || !manifest.ValidSHA(parts[2]) || parts[1] != parts[2][:2] {
		return index.SHA{}, false
	}
	sha, err := index.ParseSHA(parts[2])
	return sha, err == nil
}

func readTar(r io.Reader, expected map[index.SHA]uint64) (readBack, error) {
	res := readBack{members: map[index.SHA]member{}}
	tr := tar.NewReader(r)
	buf := make([]byte, 1<<20)
	for {
		h, err := tr.Next()
		if errors.Is(err, io.EOF) {
			return res, nil
		}
		if err != nil {
			return res, err
		}
		if h.Typeflag != tar.TypeReg {
			continue
		}
		name := strings.TrimPrefix(strings.TrimPrefix(h.Name, "./"), "/")
		switch name {
		case manifest.ManifestName, manifest.CheckpointName:
			hs := sha256.New()
			n, err := io.CopyBuffer(hs, tr, buf)
			if err != nil {
				return res, err
			}
			s := &manifest.Sum{Size: n}
			copy(s.SHA256[:], hs.Sum(nil))
			if name == manifest.ManifestName {
				res.manifest = s
			} else {
				res.checkpoint = s
			}
			continue
		}
		sha, ok := contentMember(name)
		if !ok {
			continue
		}
		size, want := expected[sha]
		if _, seen := res.members[sha]; !want || seen {
			continue
		}
		hs := sha256.New()
		n, err := io.CopyBuffer(hs, tr, buf)
		if err != nil {
			return res, err
		}
		good := hex.EncodeToString(hs.Sum(nil)) == sha.String() && uint64(n) == size && uint64(h.Size) == size
		res.members[sha] = member{good: good}
	}
}

// judged is the classification of a read-back against the contents the
// index records in the snapshot (5.2 steps 2 and 3).
type judged struct {
	good []index.SHA
	bad  []index.BadContent
	// mismatch are present members that do not hash to their name or
	// have another size; missing are absent members restic did not name
	// as unreadable; partial are absent members it did name.
	mismatch, missing, partial []string
}

// judge classifies every expected content. errorPaths are the stage paths
// restic named in the error messages of an exit-3 backup.
func judge(expected map[index.SHA]uint64, rb readBack, errorPaths []string) judged {
	named := map[string]bool{}
	for _, p := range errorPaths {
		named[strings.TrimPrefix(p, "/")] = true
	}
	var j judged
	for sha := range expected {
		m, present := rb.members[sha]
		switch {
		case present && m.good:
			j.good = append(j.good, sha)
		case present:
			j.bad = append(j.bad, index.BadContent{SHA: sha, Why: index.BadMismatch})
			j.mismatch = append(j.mismatch, sha.String())
		case named[stagedPath(sha)]:
			j.bad = append(j.bad, index.BadContent{SHA: sha, Why: index.BadPartial})
			j.partial = append(j.partial, sha.String())
		default:
			j.bad = append(j.bad, index.BadContent{SHA: sha, Why: index.BadMismatch})
			j.missing = append(j.missing, sha.String())
		}
	}
	sortStrings(j.mismatch, j.missing, j.partial)
	return j
}

// pendingSnapshot is a pending snapshot with the contents the index
// records in it (every one of them, whatever its state: the pend row
// counts them all).
type pendingSnapshot struct {
	snap     index.Snapshot
	pend     index.Pending
	pending  bool
	expected map[index.SHA]uint64
	// state is each expected content's state.
	state map[index.SHA]index.ContentState
}

func loadSnapshot(w *index.Writer, id index.SnapID) (pendingSnapshot, bool, error) {
	ps := pendingSnapshot{expected: map[index.SHA]uint64{}, state: map[index.SHA]index.ContentState{}}
	found := false
	err := w.View(func(r *index.ReadTx) error {
		var err error
		if ps.snap, found, err = r.Snapshot(id); err != nil || !found {
			return err
		}
		if ps.pend, ps.pending, err = r.Pending(id); err != nil {
			return err
		}
		return r.ForEachContent(func(c index.Content) error {
			if c.Snap == ps.snap.N {
				ps.expected[c.SHA], ps.state[c.SHA] = c.Size, c.State
			}
			return nil
		})
	})
	return ps, found, err
}

// confirmSnapshot reads pending snapshot id back from stage and records
// the result in one transaction (5.2 step 3). It reports whether the
// snapshot was confirmed; a read-back that failed as a whole is counted
// (5.2 step 4) and leaves it pending. A snapshot with no pend row has
// nothing to confirm. ck, when set, is the sum of the checkpoint.jsonl
// the batch backed up.
func confirmSnapshot(ctx context.Context, r *Run, id index.SnapID, stage string, ck *manifest.Sum) (Confirmed, bool, error) {
	out := Confirmed{Alarms: []string{}, Warnings: []string{}}
	ps, found, err := loadSnapshot(r.Index, id)
	if err != nil {
		return out, false, err
	}
	if !found || !ps.pending {
		return out, false, nil
	}
	if stage == "" {
		stage = ps.pend.Stage
	}
	if stage == "" {
		return out, false, fmt.Errorf("snapshot %s: the stage it backed up is not known", id)
	}
	rb, err := r.ReadBack()
	if err != nil {
		return out, false, err
	}
	res, err := readBackSnapshot(ctx, rb, id.String(), stage, ps.expected)
	var de *dumpError
	if errors.As(err, &de) {
		return dumpFailed(r, id, de, out)
	}
	if err != nil {
		return out, false, err
	}
	j := judge(ps.expected, res, ps.pend.ErrorPaths)
	var problems []string
	fields := map[string]any{"snapshot": id.String()}
	if n := len(j.mismatch) + len(j.missing); n > 0 {
		problems = append(problems, plural(n, "content", "contents")+" failed read-back")
		fields["mismatch"], fields["missing"] = nonNil(j.mismatch), nonNil(j.missing)
	}
	if ps.pend.ManifestSize != 0 && (res.manifest == nil || res.manifest.SHA256 != ps.pend.ManifestSHA || res.manifest.Size != ps.pend.ManifestSize) {
		problems = append(problems, "the manifest read back is not the one written")
		fields["manifest"] = "differs"
	}
	if ck != nil && (res.checkpoint == nil || *res.checkpoint != *ck) {
		problems = append(problems, "the checkpoint read back is not the one written")
		fields["checkpoint"] = "differs"
	}
	conf := index.Confirmation{Snapshot: id, At: r.Now().Unix(), Good: j.good, Bad: j.bad}
	if len(problems) > 0 {
		a, err := newAlarm(index.AlarmIntegrity, r.Now(), strings.Join(problems, "; ")+" (snapshot "+id.String()+")", fields, nil)
		if err != nil {
			return out, false, err
		}
		conf.Alarm = &a
	}
	aid, err := r.Index.Confirm(conf)
	if err != nil {
		return out, false, fmt.Errorf("recording the read-back of snapshot %s: %w", id, err)
	}
	out.Contents = len(j.good)
	if aid != "" {
		out.Alarms = append(out.Alarms, aid)
		out.Warnings = append(out.Warnings, fmt.Sprintf("snapshot %s: %s; the contents are archived again by the next run, and removal stops until alarm %s is acknowledged",
			id, strings.Join(problems, "; "), aid))
	}
	if len(j.partial) > 0 {
		out.Warnings = append(out.Warnings, fmt.Sprintf("snapshot %s lacks %s restic could not read when it was backed up; the next run archives them again",
			id, plural(len(j.partial), "content", "contents")))
	}
	return out, true, nil
}

// dumpFailed counts a failed read-back of snapshot id (5.2 step 4): the
// snapshot stays pending, the next run reads it again, and the third
// failure in a row raises an integrity alarm naming it.
func dumpFailed(r *Run, id index.SnapID, de *dumpError, out Confirmed) (Confirmed, bool, error) {
	a, err := newAlarm(index.AlarmIntegrity, r.Now(),
		fmt.Sprintf("snapshot %s could not be read back from the repository %d times in a row; archive-repair can examine the repository", id, dumpFailureAlarmAt),
		map[string]any{"snapshot": id.String(), "error": de.Error()}, nil)
	if err != nil {
		return out, false, err
	}
	n, aid, err := r.Index.DumpFailed(id, dumpFailureAlarmAt, &a)
	if err != nil {
		return out, false, err
	}
	out.Warnings = append(out.Warnings, fmt.Sprintf("snapshot %s could not be read back (%d in a row): %v; it stays unconfirmed and is read back again by the next run", id, n, de))
	if aid != "" {
		out.Alarms = append(out.Alarms, aid)
	}
	return out, false, nil
}

// stagedPath is a content's path below the stage, c/<h2>/<sha>.
func stagedPath(sha index.SHA) string {
	s := sha.String()
	return "c/" + s[:2] + "/" + s
}

func sortStrings(lists ...[]string) {
	for _, l := range lists {
		sort.Strings(l)
	}
}

func nonNil(s []string) []string {
	if s == nil {
		return []string{}
	}
	return s
}
