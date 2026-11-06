package manifest

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
)

// checkpoint.jsonl: a header, then the index in sections, each in its key
// order: `snap` (by number), `mbx` (by number), `folder` (by GUID),
// `content` (by SHA-256), `inst` (by folder GUID, UIDVALIDITY, UID), `run`
// (by run sequence number) and `exempt` (by folder GUID); then the trailer
// {"t":"end","lines":N,"through_rseq":R,"snapshots":[...]}, where N counts
// every line before it and `snapshots` repeats the ids of the `snap` lines
// in their order. Contents come before instances so that a reader can apply
// the file in one pass. Sorted output keeps successive checkpoints mostly
// identical, so restic uploads only the chunks that changed.

// CheckpointHeader is the first line of checkpoint.jsonl.
type CheckpointHeader struct {
	T       string `json:"t"`
	Format  string `json:"format"`
	Version int    `json:"version"`
	AID     string `json:"aid"`
	Created string `json:"created"`
}

// CkSnap is one index snapshot. State is "ok" or "lost".
type CkSnap struct {
	T               string `json:"t"`
	N               uint32 `json:"n"`
	ID              string `json:"id"`
	Time            int64  `json:"time"`
	RID             string `json:"rid"`
	Batch           int    `json:"batch"`
	Rseq            uint32 `json:"rseq"`
	Kind            string `json:"kind"`
	Contents        uint32 `json:"contents"`
	DataAddedPacked uint64 `json:"data_added_packed"`
	State           string `json:"state"`
}

// CkMailbox is one archive mailbox.
type CkMailbox struct {
	T         string   `json:"t"`
	Mbx       uint32   `json:"mbx"`
	Locals    []string `json:"locals"`
	InboxGUID string   `json:"inbox_guid"`
	FirstSeen int64    `json:"first_seen"`
	LastSeen  int64    `json:"last_seen"`
	Live      bool     `json:"live"`
}

// CkFolder is one folder; Names lists every name it had, newest last.
type CkFolder struct {
	T           string   `json:"t"`
	FGUID       string   `json:"fguid"`
	Mbx         uint32   `json:"mbx"`
	Names       []string `json:"names"`
	UIDValidity uint32   `json:"uidvalidity"`
	Alive       bool     `json:"alive"`
}

// CkContent is one content with the snapshot that holds it.
type CkContent struct {
	T        string `json:"t"`
	SHA      string `json:"sha"`
	Size     uint64 `json:"size"`
	Snapshot string `json:"snapshot"`
}

// CkInst is one message instance; Why is empty while it is live.
type CkInst struct {
	T           string `json:"t"`
	FGUID       string `json:"fguid"`
	UIDValidity uint32 `json:"uidvalidity"`
	UID         uint32 `json:"uid"`
	GUID        string `json:"guid"`
	SHA         string `json:"sha"`
	Size        uint64 `json:"size"`
	Recv        int64  `json:"recv"`
	Flags       string `json:"flags"`
	AddedRseq   uint32 `json:"added_rseq"`
	GoneRseq    uint32 `json:"gone_rseq"`
	Why         string `json:"why"`
}

// CkRun is one run. Result is running, ok, failed or interrupted.
type CkRun struct {
	T           string   `json:"t"`
	Rseq        uint32   `json:"rseq"`
	RID         string   `json:"rid"`
	Start       int64    `json:"start"`
	End         int64    `json:"end"`
	Result      string   `json:"result"`
	Snapshots   []string `json:"snapshots"`
	FullListing bool     `json:"full_listing"`
	Adds        uint32   `json:"adds"`
	Gones       uint32   `json:"gones"`
}

// CkExempt is one registered restore folder.
type CkExempt struct {
	T       string `json:"t"`
	FGUID   string `json:"fguid"`
	Restore string `json:"restore"`
}

// CkEnd is the trailer of checkpoint.jsonl.
type CkEnd struct {
	T           string   `json:"t"`
	Lines       int      `json:"lines"`
	ThroughRseq uint32   `json:"through_rseq"`
	Snapshots   []string `json:"snapshots"`
}

// CkLine is one section line of checkpoint.jsonl.
type CkLine interface {
	ckTag() string
	ckSet()
	ckCheck() error
	// ckKey orders lines: the section rank first, then the key.
	ckKey() string
}

func (*CkSnap) ckTag() string    { return "snap" }
func (*CkMailbox) ckTag() string { return "mbx" }
func (*CkFolder) ckTag() string  { return "folder" }
func (*CkContent) ckTag() string { return "content" }
func (*CkInst) ckTag() string    { return "inst" }
func (*CkRun) ckTag() string     { return "run" }
func (*CkExempt) ckTag() string  { return "exempt" }

func (l *CkSnap) ckSet()    { l.T = "snap" }
func (l *CkMailbox) ckSet() { l.T = "mbx" }
func (l *CkFolder) ckSet()  { l.T = "folder" }
func (l *CkContent) ckSet() { l.T = "content" }
func (l *CkInst) ckSet()    { l.T = "inst" }
func (l *CkRun) ckSet()     { l.T = "run" }
func (l *CkExempt) ckSet()  { l.T = "exempt" }

func (l *CkSnap) ckKey() string    { return fmt.Sprintf("1%010d", l.N) }
func (l *CkMailbox) ckKey() string { return fmt.Sprintf("2%010d", l.Mbx) }
func (l *CkFolder) ckKey() string  { return "3" + l.FGUID }
func (l *CkContent) ckKey() string { return "4" + l.SHA }
func (l *CkInst) ckKey() string {
	return fmt.Sprintf("5%s%010d%010d", l.FGUID, l.UIDValidity, l.UID)
}
func (l *CkRun) ckKey() string    { return fmt.Sprintf("6%010d", l.Rseq) }
func (l *CkExempt) ckKey() string { return "7" + l.FGUID }

// Run results as the files spell them.
var RunResults = []string{"running", "ok", "failed", "interrupted"}

func validResult(s string) bool {
	for _, r := range RunResults {
		if s == r {
			return true
		}
	}
	return false
}

func (l *CkSnap) ckCheck() error {
	switch {
	case l.N < 1:
		return invalid("snap number %d", l.N)
	case !ValidSHA(l.ID):
		return invalid("snap id %q", l.ID)
	case !ValidRID(l.RID):
		return invalid("snap rid %q", l.RID)
	case l.Batch < 1 || l.Batch > 65535:
		return invalid("snap batch %d", l.Batch)
	case l.Rseq < 1:
		return invalid("snap rseq %d", l.Rseq)
	case l.Kind != KindContent && l.Kind != KindEvents && l.Kind != KindCheckpoint:
		return invalid("snap kind %q", l.Kind)
	case l.State != "ok" && l.State != "lost":
		return invalid("snap state %q", l.State)
	}
	return nil
}

func (l *CkMailbox) ckCheck() error {
	if l.Mbx < 1 || len(l.Locals) == 0 || !ValidGUID(l.InboxGUID) {
		return invalid("mbx %d", l.Mbx)
	}
	for _, s := range l.Locals {
		if !reLocal.MatchString(s) {
			return invalid("mbx %d local part %q", l.Mbx, s)
		}
	}
	return nil
}

func (l *CkFolder) ckCheck() error {
	if !ValidGUID(l.FGUID) || l.Mbx < 1 || len(l.Names) == 0 || l.UIDValidity < 1 {
		return invalid("folder %q", l.FGUID)
	}
	for _, n := range l.Names {
		if !validName(n) {
			return invalid("folder %q name %q", l.FGUID, n)
		}
	}
	return nil
}

func (l *CkContent) ckCheck() error {
	if !ValidSHA(l.SHA) || !ValidSHA(l.Snapshot) {
		return invalid("content %q", l.SHA)
	}
	return nil
}

func (l *CkInst) ckCheck() error {
	switch {
	case !ValidGUID(l.FGUID) || l.UIDValidity < 1 || l.UID < 1:
		return invalid("inst %q/%d/%d", l.FGUID, l.UIDValidity, l.UID)
	case !validMessageGUID(l.GUID) || !ValidSHA(l.SHA) || !ValidFlags(l.Flags):
		return invalid("inst %q/%d", l.FGUID, l.UID)
	case l.Size > 1<<32-1 || l.Recv < 0 || l.AddedRseq < 1:
		return invalid("inst %q/%d", l.FGUID, l.UID)
	case (l.GoneRseq == 0) != (l.Why == ""):
		return invalid("inst %q/%d gone %d why %q", l.FGUID, l.UID, l.GoneRseq, l.Why)
	case l.Why != "" && l.Why != WhyMailbox && l.Why != WhyRemoved && l.Why != WhyCleanup && l.Why != WhyFolder:
		return invalid("inst %q/%d why %q", l.FGUID, l.UID, l.Why)
	}
	return nil
}

func (l *CkRun) ckCheck() error {
	if l.Rseq < 1 || !ValidRID(l.RID) || !validResult(l.Result) {
		return invalid("run %d", l.Rseq)
	}
	for _, s := range l.Snapshots {
		if !ValidSHA(s) {
			return invalid("run %d snapshot %q", l.Rseq, s)
		}
	}
	return nil
}

func (l *CkExempt) ckCheck() error {
	if !ValidGUID(l.FGUID) || !reRestore.MatchString(l.Restore) {
		return invalid("exempt %q", l.FGUID)
	}
	return nil
}

func newCkLine(t string) CkLine {
	switch t {
	case "snap":
		return &CkSnap{}
	case "mbx":
		return &CkMailbox{}
	case "folder":
		return &CkFolder{}
	case "content":
		return &CkContent{}
	case "inst":
		return &CkInst{}
	case "run":
		return &CkRun{}
	case "exempt":
		return &CkExempt{}
	}
	return nil
}

func (h *CheckpointHeader) check() error {
	if h.Format != CheckpointFormat || h.Version != Version || !ValidAID(h.AID) || !validTime(h.Created) {
		return invalid("checkpoint header")
	}
	return nil
}

// CheckpointWriter writes checkpoint.jsonl and refuses a line out of key
// order, so the file is sorted by construction.
type CheckpointWriter struct {
	fw      *fileWriter
	lines   int
	lastKey string
	snaps   []string
	maxRseq uint32
}

// CreateCheckpoint creates path (which must not exist) and writes the
// header.
func CreateCheckpoint(path string, h CheckpointHeader) (*CheckpointWriter, error) {
	h.T = "checkpoint"
	if err := h.check(); err != nil {
		return nil, err
	}
	b, err := json.Marshal(&h)
	if err != nil {
		return nil, err
	}
	fw, err := create(path)
	if err != nil {
		return nil, err
	}
	if err := fw.write(append(b, '\n')); err != nil {
		fw.abort()
		return nil, err
	}
	return &CheckpointWriter{fw: fw, lines: 1}, nil
}

// Write appends one line, which must sort after the previous one.
func (w *CheckpointWriter) Write(l CkLine) error {
	l.ckSet()
	if err := l.ckCheck(); err != nil {
		return err
	}
	k := l.ckKey()
	if k <= w.lastKey {
		return invalid("checkpoint line %s out of key order", l.ckTag())
	}
	b, err := json.Marshal(l)
	if err != nil {
		return err
	}
	if len(b) > MaxLine {
		return invalid("checkpoint %s line of %d bytes", l.ckTag(), len(b))
	}
	if err := w.fw.write(append(b, '\n')); err != nil {
		return err
	}
	w.lastKey = k
	w.lines++
	noteRseq(l, &w.maxRseq)
	if s, ok := l.(*CkSnap); ok {
		w.snaps = append(w.snaps, s.ID)
	}
	return nil
}

func noteRseq(l CkLine, max *uint32) {
	var r uint32
	switch v := l.(type) {
	case *CkSnap:
		r = v.Rseq
	case *CkRun:
		r = v.Rseq
	}
	if r > *max {
		*max = r
	}
}

// Close writes the trailer and fsyncs. throughRseq is the newest run
// sequence number the checkpoint covers; it may not be older than any run
// or snapshot it holds.
func (w *CheckpointWriter) Close(throughRseq uint32) (Sum, error) {
	if throughRseq < w.maxRseq {
		w.fw.abort()
		return Sum{}, invalid("through_rseq %d is older than run %d in the checkpoint", throughRseq, w.maxRseq)
	}
	snaps := w.snaps
	if snaps == nil {
		snaps = []string{}
	}
	b, err := json.Marshal(&CkEnd{T: "end", Lines: w.lines, ThroughRseq: throughRseq, Snapshots: snaps})
	if err != nil {
		w.fw.abort()
		return Sum{}, err
	}
	s, err := w.fw.close(append(b, '\n'))
	if err != nil {
		w.fw.abort()
		return Sum{}, fmt.Errorf("checkpoint: %w", err)
	}
	return s, nil
}

// Abort closes and removes an unfinished checkpoint.
func (w *CheckpointWriter) Abort() { w.fw.abort() }

// ReadCheckpoint streams checkpoint.jsonl. fn sees each section line in
// order; only a nil return means the order, the counts and the trailer were
// all checked, so a caller applying lines as they come discards its work on
// an error. A file cut short returns ErrTruncated.
func ReadCheckpoint(r io.Reader, fn func(CkLine) error) (*CheckpointHeader, *CkEnd, error) {
	lr := newLineReader(r)
	b, err := lr.next()
	if errors.Is(err, io.EOF) {
		return nil, nil, ErrTruncated
	}
	if err != nil {
		return nil, nil, err
	}
	var h CheckpointHeader
	if t, err := peekTag(b); err != nil || t != "checkpoint" {
		return nil, nil, invalid("the first line is not a checkpoint header")
	}
	if err := decodeStrict(b, &h); err != nil {
		return nil, nil, err
	}
	if err := h.check(); err != nil {
		return nil, nil, err
	}
	lines := 1
	last := ""
	var snaps []string
	var maxRseq uint32
	for {
		b, err := lr.next()
		if errors.Is(err, io.EOF) {
			return &h, nil, ErrTruncated
		}
		if err != nil {
			return &h, nil, err
		}
		t, err := peekTag(b)
		if err != nil {
			return &h, nil, err
		}
		if t == "end" {
			var e CkEnd
			if err := decodeStrict(b, &e); err != nil {
				return &h, nil, err
			}
			if e.Lines != lines || e.ThroughRseq < maxRseq || !sameStrings(e.Snapshots, snaps) {
				return &h, nil, ErrTruncated
			}
			if _, err := lr.next(); !errors.Is(err, io.EOF) {
				return &h, nil, ErrTruncated
			}
			return &h, &e, nil
		}
		l := newCkLine(t)
		if l == nil {
			return &h, nil, invalid("unknown checkpoint line type %q", t)
		}
		if err := decodeStrict(b, l); err != nil {
			return &h, nil, err
		}
		if err := l.ckCheck(); err != nil {
			return &h, nil, err
		}
		k := l.ckKey()
		if k <= last {
			return &h, nil, invalid("checkpoint line %d out of key order", lr.n)
		}
		last = k
		lines++
		noteRseq(l, &maxRseq)
		if s, ok := l.(*CkSnap); ok {
			snaps = append(snaps, s.ID)
		}
		if fn != nil {
			if err := fn(l); err != nil {
				return &h, nil, err
			}
		}
	}
}

func sameStrings(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	for i := range a {
		if a[i] != b[i] {
			return false
		}
	}
	return true
}
