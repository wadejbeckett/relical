package index

import (
	"encoding/binary"
	"encoding/json"
	"fmt"
	"strings"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

// Kind is a snapshot's kind.
type Kind uint8

const (
	KindContent Kind = iota
	KindEvents
	KindCheckpoint
)

func (k Kind) String() string {
	switch k {
	case KindContent:
		return manifest.KindContent
	case KindEvents:
		return manifest.KindEvents
	case KindCheckpoint:
		return manifest.KindCheckpoint
	}
	return fmt.Sprintf("kind(%d)", uint8(k))
}

func kindOf(s string) (Kind, error) {
	switch s {
	case manifest.KindContent:
		return KindContent, nil
	case manifest.KindEvents:
		return KindEvents, nil
	case manifest.KindCheckpoint:
		return KindCheckpoint, nil
	}
	return 0, fmt.Errorf("archive index: snapshot kind %q", s)
}

// SnapState is a snapshot's state.
type SnapState uint8

const (
	SnapOK SnapState = iota
	SnapLost
)

// ContentState is a content's state.
type ContentState uint8

const (
	ContentPending ContentState = iota
	ContentConfirmed
	ContentBad
	ContentLost
)

func (s ContentState) String() string {
	switch s {
	case ContentPending:
		return "pending"
	case ContentConfirmed:
		return "confirmed"
	case ContentBad:
		return "bad"
	case ContentLost:
		return "lost"
	}
	return fmt.Sprintf("state(%d)", uint8(s))
}

// BadWhy says why a content is bad.
type BadWhy uint8

const (
	BadMismatch BadWhy = iota // mismatch or missing at the read-back
	BadPartial                // restic could not read the file at backup
)

// GoneWhy says why an instance is gone; 0 while it is live.
type GoneWhy uint8

const (
	Live GoneWhy = iota
	GoneMailbox
	GoneRemoved
	GoneCleanup
	GoneFolder
)

var goneNames = []string{"", manifest.WhyMailbox, manifest.WhyRemoved, manifest.WhyCleanup, manifest.WhyFolder}

func (w GoneWhy) String() string {
	if int(w) < len(goneNames) {
		return goneNames[w]
	}
	return fmt.Sprintf("why(%d)", uint8(w))
}

func goneOf(s string) (GoneWhy, error) {
	for i, n := range goneNames {
		if i > 0 && n == s {
			return GoneWhy(i), nil
		}
	}
	return 0, fmt.Errorf("archive index: gone why %q", s)
}

// RunResult is a run's result.
type RunResult uint8

const (
	RunRunning RunResult = iota
	RunOK
	RunFailed
	RunInterrupted
)

func (r RunResult) String() string {
	if int(r) < len(manifest.RunResults) {
		return manifest.RunResults[r]
	}
	return fmt.Sprintf("result(%d)", uint8(r))
}

// Flag bits of an instance: the system flags DFPRST.
const flagLetters = "DFPRST"

// FlagBits converts flag letters (validated by the manifest rules) to bits.
func FlagBits(s string) uint8 {
	var v uint8
	for i := 0; i < len(flagLetters); i++ {
		if strings.IndexByte(s, flagLetters[i]) >= 0 {
			v |= 1 << i
		}
	}
	return v
}

// FlagString converts bits to letters in the order DFPRST.
func FlagString(v uint8) string {
	var b []byte
	for i := 0; i < len(flagLetters); i++ {
		if v&(1<<i) != 0 {
			b = append(b, flagLetters[i])
		}
	}
	return string(b)
}

// Snapshot is a `snap` row.
type Snapshot struct {
	N               uint32
	ID              SnapID
	Time            int64
	RID             string
	Batch           uint16
	Rseq            uint32
	Kind            Kind
	Contents        uint32
	DataAddedPacked uint64
	State           SnapState
	ConfirmedAt     int64
	DumpFailures    uint8
}

func (s *Snapshot) encode() []byte {
	var e enc
	e.raw(s.ID[:])
	e.i64(s.Time)
	e.str(s.RID)
	e.u16(s.Batch)
	e.u32(s.Rseq)
	e.u8(uint8(s.Kind))
	e.u32(s.Contents)
	e.u64(s.DataAddedPacked)
	e.u8(uint8(s.State))
	e.i64(s.ConfirmedAt)
	e.u8(s.DumpFailures)
	return e.b
}

func decodeSnapshot(n uint32, v []byte) (Snapshot, error) {
	d := dec{b: v}
	s := Snapshot{N: n}
	d.fixed(s.ID[:])
	s.Time = d.i64()
	s.RID = d.str()
	s.Batch = d.u16()
	s.Rseq = d.u32()
	s.Kind = Kind(d.u8())
	s.Contents = d.u32()
	s.DataAddedPacked = d.u64()
	s.State = SnapState(d.u8())
	s.ConfirmedAt = d.i64()
	s.DumpFailures = d.u8()
	return s, d.done("snap")
}

// Content is a `cnum` row (with its SHA-256, so a content number leads back
// to the file name to re-stage or restore).
type Content struct {
	N           uint32
	SHA         SHA
	Size        uint64
	Snap        uint32 // the snapshot number that holds it
	State       ContentState
	BadWhy      BadWhy
	ConfirmedAt int64
}

func (c *Content) encode() []byte {
	e := enc{b: make([]byte, 0, 54)}
	e.raw(c.SHA[:])
	e.u64(c.Size)
	e.u32(c.Snap)
	e.u8(uint8(c.State))
	e.u8(uint8(c.BadWhy))
	e.i64(c.ConfirmedAt)
	return e.b
}

func decodeContent(n uint32, v []byte) (Content, error) {
	d := dec{b: v}
	c := Content{N: n}
	d.fixed(c.SHA[:])
	c.Size = d.u64()
	c.Snap = d.u32()
	c.State = ContentState(d.u8())
	c.BadWhy = BadWhy(d.u8())
	c.ConfirmedAt = d.i64()
	return c, d.done("cnum")
}

// Mailbox is an `mbx` row.
type Mailbox struct {
	Mbx       uint32
	Locals    []string // every local part it had, newest last
	InboxGUID GUID
	FirstSeen int64
	LastSeen  int64
	Live      bool
}

func (m *Mailbox) encode() []byte {
	var e enc
	e.strs(m.Locals)
	e.raw(m.InboxGUID[:])
	e.i64(m.FirstSeen)
	e.i64(m.LastSeen)
	e.bool(m.Live)
	return e.b
}

func decodeMailbox(n uint32, v []byte) (Mailbox, error) {
	d := dec{b: v}
	m := Mailbox{Mbx: n}
	m.Locals = d.strs()
	d.fixed(m.InboxGUID[:])
	m.FirstSeen = d.i64()
	m.LastSeen = d.i64()
	m.Live = d.bool()
	return m, d.done("mbx")
}

// Folder is a `folder` row. Exempt is the restore id that registered it as
// a restore folder (empty when it is not one).
type Folder struct {
	FGUID         GUID
	Mbx           uint32
	Names         []string // newest last
	UIDValidity   uint32
	UIDNext       uint32
	Messages      uint32
	HighestModseq uint64
	Alive         bool
	Dirty         bool
	Exempt        string
	ListedAt      int64
	// DirtySeq is the folder bucket's sequence when a content of the
	// folder was last marked bad or lost (dirtyHolders); a listing that
	// began before it never clears Dirty (applyFolderStates).
	DirtySeq uint64
}

// Name is the folder's current name.
func (f *Folder) Name() string {
	if len(f.Names) == 0 {
		return ""
	}
	return f.Names[len(f.Names)-1]
}

func (f *Folder) encode() []byte {
	var e enc
	e.u32(f.Mbx)
	e.strs(f.Names)
	e.u32(f.UIDValidity)
	e.u32(f.UIDNext)
	e.u32(f.Messages)
	e.u64(f.HighestModseq)
	e.bool(f.Alive)
	e.bool(f.Dirty)
	e.str(f.Exempt)
	e.i64(f.ListedAt)
	e.u64(f.DirtySeq)
	return e.b
}

func decodeFolder(k, v []byte) (Folder, error) {
	d := dec{b: v}
	var f Folder
	copy(f.FGUID[:], k)
	f.Mbx = d.u32()
	f.Names = d.strs()
	f.UIDValidity = d.u32()
	f.UIDNext = d.u32()
	f.Messages = d.u32()
	f.HighestModseq = d.u64()
	f.Alive = d.bool()
	f.Dirty = d.bool()
	f.Exempt = d.str()
	f.ListedAt = d.i64()
	f.DirtySeq = d.u64()
	return f, d.done("folder")
}

// Instance is an `inst` row: one message in one folder.
type Instance struct {
	FGUID       GUID
	UIDValidity uint32
	UID         uint32
	GUID        string // the Dovecot message GUID
	Content     uint32
	Size        uint32
	Received    int64
	Flags       uint8
	AddedRseq   uint32
	GoneRseq    uint32 // 0 while live
	GoneWhy     GoneWhy
}

// Live reports whether the instance is still in its folder.
func (in *Instance) Live() bool { return in.GoneRseq == 0 }

func instKey(g GUID, uidv, uid uint32) []byte {
	k := make([]byte, 0, 24)
	k = append(k, g[:]...)
	k = binary.BigEndian.AppendUint32(k, uidv)
	return binary.BigEndian.AppendUint32(k, uid)
}

func folderPrefix(g GUID, uidv uint32) []byte {
	return binary.BigEndian.AppendUint32(append([]byte(nil), g[:]...), uidv)
}

func (in *Instance) encode() []byte {
	e := enc{b: make([]byte, 0, 30+len(in.GUID))}
	e.str(in.GUID)
	e.u32(in.Content)
	e.u32(in.Size)
	e.i64(in.Received)
	e.u8(in.Flags)
	e.u32(in.AddedRseq)
	e.u32(in.GoneRseq)
	e.u8(uint8(in.GoneWhy))
	return e.b
}

func decodeInstance(k, v []byte) (Instance, error) {
	if len(k) != 24 {
		return Instance{}, fmt.Errorf("%w (inst key)", errCorrupt)
	}
	d := dec{b: v}
	var in Instance
	copy(in.FGUID[:], k[:16])
	in.UIDValidity = binary.BigEndian.Uint32(k[16:20])
	in.UID = binary.BigEndian.Uint32(k[20:24])
	in.GUID = d.str()
	in.Content = d.u32()
	in.Size = d.u32()
	in.Received = d.i64()
	in.Flags = d.u8()
	in.AddedRseq = d.u32()
	in.GoneRseq = d.u32()
	in.GoneWhy = GoneWhy(d.u8())
	return in, d.done("inst")
}

func crefKey(cnum uint32, g GUID, uidv, uid uint32) []byte {
	return append(u32key(cnum), instKey(g, uidv, uid)...)
}

// Run is a `runs` row.
type Run struct {
	Rseq        uint32
	RID         string
	Start       int64
	End         int64
	Result      RunResult
	Snapshots   []uint32
	FullListing bool
	Adds        uint32
	Gones       uint32
}

func (r *Run) encode() []byte {
	var e enc
	e.str(r.RID)
	e.i64(r.Start)
	e.i64(r.End)
	e.u8(uint8(r.Result))
	e.u32s(r.Snapshots)
	e.bool(r.FullListing)
	e.u32(r.Adds)
	e.u32(r.Gones)
	return e.b
}

func decodeRun(n uint32, v []byte) (Run, error) {
	d := dec{b: v}
	r := Run{Rseq: n}
	r.RID = d.str()
	r.Start = d.i64()
	r.End = d.i64()
	r.Result = RunResult(d.u8())
	r.Snapshots = d.u32s()
	r.FullListing = d.bool()
	r.Adds = d.u32()
	r.Gones = d.u32()
	return r, d.done("runs")
}

// Pending is a `pend` row: a batch recorded but not yet confirmed. It keeps
// the manifest's sum, so a confirmation after a restart can still compare
// the manifest it reads back (5.2 step 2), and the paths restic named in
// `error` messages of an exit-3 backup. Contents is the number of contents
// the index records in the snapshot, which its read-back must classify:
// every content of the batch, a lost one included (it reads back absent,
// so bad), in the live index and in a rebuilt one alike; a content staged
// again in a later snapshot leaves the count. A rebuild writes pend rows
// without a stage, and with ManifestSize 0 (the sum not known) for a
// snapshot it took from a checkpoint.
type Pending struct {
	Snap         SnapID
	Contents     uint32
	Stage        string
	ManifestSHA  [32]byte
	ManifestSize int64
	ErrorPaths   []string
}

func (p *Pending) encode() []byte {
	var e enc
	e.u32(p.Contents)
	e.str(p.Stage)
	e.raw(p.ManifestSHA[:])
	e.i64(p.ManifestSize)
	e.strs(p.ErrorPaths)
	return e.b
}

func decodePending(k, v []byte) (Pending, error) {
	d := dec{b: v}
	var p Pending
	copy(p.Snap[:], k)
	p.Contents = d.u32()
	p.Stage = d.str()
	d.fixed(p.ManifestSHA[:])
	p.ManifestSize = d.i64()
	p.ErrorPaths = d.strs()
	return p, d.done("pend")
}

// Alarm kinds; each freezes removal until acknowledged.
const (
	AlarmRollback           = "repository-rollback"
	AlarmReplaced           = "repository-replaced"
	AlarmForeignSnapshot    = "foreign-snapshot"
	AlarmIndexBehind        = "index-behind"
	AlarmIntegrity          = "integrity"
	AlarmExpungeIneffective = "expunge-ineffective"
	AlarmUIDReused          = "uid-reused"
	AlarmClock              = "clock"
)

var alarmKinds = []string{AlarmRollback, AlarmReplaced, AlarmForeignSnapshot, AlarmIndexBehind,
	AlarmIntegrity, AlarmExpungeIneffective, AlarmUIDReused, AlarmClock}

// Alarm is an `alarms` row. Snapshots are the snapshot ids a
// foreign-snapshot or index-behind alarm names; Detail is a JSON object.
type Alarm struct {
	ID        string
	Kind      string
	Raised    int64
	Detail    json.RawMessage
	Snapshots []SnapID
	Acked     int64
	AckedBy   string
}

func (a *Alarm) encode() []byte {
	var e enc
	e.str(a.Kind)
	e.i64(a.Raised)
	e.str(string(a.Detail))
	e.u32(uint32(len(a.Snapshots)))
	for _, s := range a.Snapshots {
		e.raw(s[:])
	}
	e.i64(a.Acked)
	e.str(a.AckedBy)
	return e.b
}

func decodeAlarm(k, v []byte) (Alarm, error) {
	d := dec{b: v}
	a := Alarm{ID: string(k)}
	a.Kind = d.str()
	a.Raised = d.i64()
	a.Detail = json.RawMessage(d.str())
	n := d.u32()
	if d.err == nil && uint64(n)*32 > uint64(len(d.b)) {
		d.err = errCorrupt
	}
	for i := uint32(0); i < n && d.err == nil; i++ {
		var s SnapID
		d.fixed(s[:])
		a.Snapshots = append(a.Snapshots, s)
	}
	a.Acked = d.i64()
	a.AckedBy = d.str()
	return a, d.done("alarms")
}

// Plan is a `plans` row: a clean-up dry run's result, valid until Expires.
type Plan struct {
	ID      string
	Kind    string // cleanup
	Cutoff  int64
	Mailbox string // local part filter; empty for every mailbox
	Created int64
	Expires int64
	Items   uint32
	Bytes   uint64
	// Mailboxes are the plan's items by mailbox login, in the dry run's
	// order; their Items sum to the plan's.
	Mailboxes []PlanMailbox
}

// PlanMailbox is how many of a plan's items are one mailbox's.
type PlanMailbox struct {
	Login string
	Items uint32
}

func (p *Plan) encode() []byte {
	var e enc
	e.str(p.Kind)
	e.i64(p.Cutoff)
	e.str(p.Mailbox)
	e.i64(p.Created)
	e.i64(p.Expires)
	e.u32(p.Items)
	e.u64(p.Bytes)
	e.u32(uint32(len(p.Mailboxes)))
	for _, m := range p.Mailboxes {
		e.str(m.Login)
		e.u32(m.Items)
	}
	return e.b
}

func decodePlan(k, v []byte) (Plan, error) {
	d := dec{b: v}
	p := Plan{ID: string(k)}
	p.Kind = d.str()
	p.Cutoff = d.i64()
	p.Mailbox = d.str()
	p.Created = d.i64()
	p.Expires = d.i64()
	p.Items = d.u32()
	p.Bytes = d.u64()
	n := d.u32()
	for i := uint32(0); i < n && d.err == nil; i++ {
		m := PlanMailbox{Login: d.str()}
		m.Items = d.u32()
		p.Mailboxes = append(p.Mailboxes, m)
	}
	return p, d.done("plans")
}

// PlanItem is one message of a plan.
type PlanItem struct {
	FGUID       GUID
	UIDValidity uint32
	UID         uint32
	GUID        string
}

// Grace is the `grace` row: a removal grace period and its counts.
type Grace struct {
	Created  int64
	Due      int64
	Messages uint32
	Bytes    uint64
}

func (g *Grace) encode() []byte {
	var e enc
	e.i64(g.Created)
	e.i64(g.Due)
	e.u32(g.Messages)
	e.u64(g.Bytes)
	return e.b
}

func decodeGrace(v []byte) (Grace, error) {
	d := dec{b: v}
	var g Grace
	g.Created = d.i64()
	g.Due = d.i64()
	g.Messages = d.u32()
	g.Bytes = d.u64()
	return g, d.done("grace")
}

// Pair is a message to expunge: UID and message GUID.
type Pair struct {
	UID  uint32
	GUID string
}

// Journal is the removal journal: the pairs in flight in one folder.
type Journal struct {
	Job         string
	Mailbox     string
	FGUID       GUID
	UIDValidity uint32
	Pairs       []Pair
	// Cleanup is set for a clean-up job's removal: a pair a later listing
	// finds gone is then gone with why `cleanup`, else `removed`.
	Cleanup bool
}

// Why is how a pair of the journal that a listing finds gone is recorded.
func (j *Journal) Why() GoneWhy {
	if j.Cleanup {
		return GoneCleanup
	}
	return GoneRemoved
}

func (j *Journal) encode() []byte {
	var e enc
	e.str(j.Job)
	e.str(j.Mailbox)
	e.raw(j.FGUID[:])
	e.u32(j.UIDValidity)
	e.u32(uint32(len(j.Pairs)))
	for _, p := range j.Pairs {
		e.u32(p.UID)
		e.str(p.GUID)
	}
	if j.Cleanup {
		e.u8(1)
	} else {
		e.u8(0)
	}
	return e.b
}

func decodeJournal(v []byte) (Journal, error) {
	d := dec{b: v}
	var j Journal
	j.Job = d.str()
	j.Mailbox = d.str()
	d.fixed(j.FGUID[:])
	j.UIDValidity = d.u32()
	n := d.u32()
	if d.err == nil && uint64(n)*8 > uint64(len(d.b)) {
		d.err = errCorrupt
	}
	for i := uint32(0); i < n && d.err == nil; i++ {
		j.Pairs = append(j.Pairs, Pair{UID: d.u32(), GUID: d.str()})
	}
	switch d.u8() {
	case 0:
	case 1:
		j.Cleanup = true
	default:
		if d.err == nil {
			d.err = errCorrupt
		}
	}
	return j, d.done("journal")
}
