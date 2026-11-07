package index

import (
	"encoding/binary"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"time"
)

// SummaryName is the file beside index.db that screens and the usage
// document read, so they never need the index (3.5).
const SummaryName = "summary.json"

// SummaryGrace is the grace part of summary.json.
type SummaryGrace struct {
	Created  string `json:"created"`
	Due      string `json:"due"`
	Messages uint32 `json:"messages"`
	Bytes    uint64 `json:"bytes"`
}

// Summary is summary.json. Messages counts every message instance the
// archive recorded (live or gone from the mailbox); Contents and
// ArchivedBytes count distinct contents; Oldest and Newest are received
// dates; StoredBytes is the weekly `restic stats --mode raw-data` figure
// when there is one newer than the last packed sum, else the sum of
// restic's data_added_packed over the snapshots. Times are RFC 3339 UTC or
// null.
type Summary struct {
	AID               string        `json:"aid"`
	State             string        `json:"state"`
	Mailboxes         int           `json:"mailboxes"`
	Messages          uint64        `json:"messages"`
	RemovedEver       uint64        `json:"removed_ever"`
	Contents          uint64        `json:"contents"`
	ArchivedBytes     uint64        `json:"archived_bytes"`
	StoredBytes       uint64        `json:"stored_bytes"`
	StoredBytesAt     *string       `json:"stored_bytes_at"`
	StoredBytesMethod *string       `json:"stored_bytes_method"`
	Oldest            *string       `json:"oldest"`
	Newest            *string       `json:"newest"`
	LastRun           *string       `json:"last_run"`
	LastSuccess       *string       `json:"last_success"`
	BehindBytes       int64         `json:"behind_bytes"`
	Alarms            int           `json:"alarms"`
	Grace             *SummaryGrace `json:"grace"`
	FirstPassComplete bool          `json:"first_pass_complete"`
	// What the report and the usage document read beside the counts,
	// so that neither opens an index: when the state began, a hold's
	// time and reason, the subscription's name and who owns the
	// destination.
	StateSince       *string `json:"state_since"`
	HeldSince        *string `json:"held_since"`
	HeldReason       string  `json:"held_reason"`
	SubscriptionName string  `json:"subscription_name"`
	DestinationOwner string  `json:"destination_owner"`
}

func unixTime(v int64) *string {
	if v <= 0 {
		return nil
	}
	s := time.Unix(v, 0).UTC().Format(time.RFC3339)
	return &s
}

func strp(s string) *string { return &s }

// StoredBytes is what the archive's repository stores, as summary.json
// gives it: the last raw-data figure when no snapshot is newer, else the
// sum of the snapshots' packed additions; with when and how it was had.
// It walks the snapshots only, not the instances.
func (r *ReadTx) StoredBytes() (uint64, *string, *string, error) {
	m, err := r.Meta()
	if err != nil {
		return 0, nil, nil, err
	}
	return r.storedBytes(m)
}

func (r *ReadTx) storedBytes(m Meta) (uint64, *string, *string, error) {
	var packed uint64
	var packedAt int64
	if err := r.ForEachSnapshot(func(sn Snapshot) error {
		packed += sn.DataAddedPacked
		if sn.Time > packedAt {
			packedAt = sn.Time
		}
		return nil
	}); err != nil {
		return 0, nil, nil, err
	}
	if m.StoredRawAt > 0 && m.StoredRawAt >= packedAt {
		return uint64(m.StoredRaw), unixTime(m.StoredRawAt), strp("raw-data"), nil
	}
	if packedAt > 0 {
		return packed, unixTime(packedAt), strp("packed-sum"), nil
	}
	return 0, nil, nil, nil
}

// Summarize computes summary.json from one read transaction, walking each
// bucket with a cursor.
func (r *ReadTx) Summarize() (Summary, error) {
	m, err := r.Meta()
	if err != nil {
		return Summary{}, err
	}
	s := Summary{AID: m.AID, State: m.State, BehindBytes: m.BehindBytes, FirstPassComplete: m.FirstPassComplete,
		StateSince: unixTime(m.StateSince), SubscriptionName: m.SubscriptionName, DestinationOwner: m.DestinationOwner}
	if m.State == "held" {
		s.HeldSince, s.HeldReason = unixTime(m.HeldSince), m.HeldReason
	}
	if err := r.ForEachMailbox(func(Mailbox) error { s.Mailboxes++; return nil }); err != nil {
		return Summary{}, err
	}
	var oldest, newest int64
	if err := r.ForEachInstanceAll(func(in Instance) error {
		s.Messages++
		if in.GoneWhy == GoneRemoved || in.GoneWhy == GoneCleanup {
			s.RemovedEver++
		}
		if oldest == 0 || in.Received < oldest {
			oldest = in.Received
		}
		if in.Received > newest {
			newest = in.Received
		}
		return nil
	}); err != nil {
		return Summary{}, err
	}
	s.Oldest, s.Newest = unixTime(oldest), unixTime(newest)
	if err := r.ForEachContent(func(c Content) error {
		s.Contents++
		s.ArchivedBytes += c.Size
		return nil
	}); err != nil {
		return Summary{}, err
	}
	if s.StoredBytes, s.StoredBytesAt, s.StoredBytesMethod, err = r.storedBytes(m); err != nil {
		return Summary{}, err
	}
	s.LastRun = unixTime(m.LastRunEnd)
	c := r.b(bRuns).Cursor()
	for k, v := c.Last(); k != nil; k, v = c.Prev() {
		run, err := decodeRun(binary.BigEndian.Uint32(k), v)
		if err != nil {
			return Summary{}, err
		}
		if run.Result == RunOK {
			s.LastSuccess = unixTime(run.End)
			break
		}
	}
	if err := r.ForEachAlarm(func(a Alarm) error {
		if a.Acked == 0 {
			s.Alarms++
		}
		return nil
	}); err != nil {
		return Summary{}, err
	}
	g, err := r.Grace()
	if err != nil {
		return Summary{}, err
	}
	if g != nil {
		sg := SummaryGrace{Messages: g.Messages, Bytes: g.Bytes}
		if p := unixTime(g.Created); p != nil {
			sg.Created = *p
		}
		if p := unixTime(g.Due); p != nil {
			sg.Due = *p
		}
		s.Grace = &sg
	}
	return s, nil
}

// WriteSummary writes summary.json atomically: a temporary file, fsync,
// rename, directory fsync.
func WriteSummary(path string, s Summary) error {
	b, err := json.Marshal(&s)
	if err != nil {
		return err
	}
	dir := filepath.Dir(path)
	f, err := os.CreateTemp(dir, ".summary-*.tmp")
	if err != nil {
		return err
	}
	tmp := f.Name()
	ok := false
	defer func() {
		if !ok {
			os.Remove(tmp)
		}
	}()
	if err := f.Chmod(0o600); err != nil {
		f.Close()
		return err
	}
	if _, err := f.Write(append(b, '\n')); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		return err
	}
	ok = true
	return syncParent(path)
}

// ReadSummary reads summary.json, the fallback of a reader whose open
// timed out.
func ReadSummary(path string) (Summary, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return Summary{}, err
	}
	var s Summary
	if err := json.Unmarshal(b, &s); err != nil {
		return Summary{}, fmt.Errorf("%s: %w", path, err)
	}
	return s, nil
}
