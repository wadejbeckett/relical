// Package manifest reads and writes the two JSON-lines files an archive
// snapshot carries: manifest.jsonl, which every snapshot holds (the batch's
// header, its new contents and its events, then a trailer), and
// checkpoint.jsonl, which only checkpoint snapshots hold (the whole index in
// key order, then a trailer).
//
// A file is valid only when its trailer is present, is the last line and
// matches what came before it. A file cut short anywhere, even between two
// complete lines, reads as ErrTruncated, so its events are never applied as
// if they were the whole batch. Readers stream: they hold one line at a time
// (at most MaxLine bytes), never the whole file.
//
// The trailer of manifest.jsonl counts: `lines`, every line before the
// trailer including the header; `contents`, the `content` lines; `adds`, the
// `add` lines; `events`, every other line except `mailbox` and `folder`
// (which declare what the events refer to): `mailbox-gone`, `rename`,
// `folder-gone`, `flags`, `gone`, `exempt` and `removal`.
package manifest

import (
	"errors"
	"fmt"
	"regexp"
	"strings"
	"time"
	"unicode/utf8"
)

// File names inside an archive stage.
const (
	ManifestName   = "manifest.jsonl"
	CheckpointName = "checkpoint.jsonl"
)

// Format names and the version of both files.
const (
	ManifestFormat   = "relical-archive-manifest"
	CheckpointFormat = "relical-archive-checkpoint"
	Version          = 1
)

// MaxLine is the longest line a reader accepts, newline excluded.
const MaxLine = 1 << 20

// Snapshot kinds (the `kind:` tag and the header's `kind`).
const (
	KindContent    = "content"
	KindEvents     = "events"
	KindCheckpoint = "checkpoint"
)

// Why a message instance is gone.
const (
	WhyMailbox = "mailbox"
	WhyRemoved = "removed"
	WhyCleanup = "cleanup"
	WhyFolder  = "folder"
)

// Why Relical removed a message.
const (
	ReasonAge     = "age"
	ReasonCleanup = "cleanup"
)

// ErrTruncated means the file has no trailer, has lines after it, or has a
// trailer whose counts do not match the lines before it.
var ErrTruncated = errors.New("truncated: the trailer is missing or does not match")

// ErrInvalid wraps every other format error (a malformed line, a field out
// of range, a line of the wrong kind or in the wrong place).
var ErrInvalid = errors.New("invalid")

func invalid(format string, a ...any) error {
	return fmt.Errorf("%w: %s", ErrInvalid, fmt.Sprintf(format, a...))
}

var (
	reAID     = regexp.MustCompile(`^a[0-9a-f]{16}$`)
	reRID     = regexp.MustCompile(`^r[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$`)
	reID      = regexp.MustCompile(`^[1-9][0-9]{0,9}$`)
	reBinding = regexp.MustCompile(`^[0-9a-f][0-9a-f-]{7,63}$`)
	reLocal   = regexp.MustCompile(`^[a-z0-9][a-z0-9._+-]{0,63}$`)
	reRestore = regexp.MustCompile(`^[0-9]{14}-[0-9a-f]{24}$`)
	reJob     = regexp.MustCompile(`^j[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}$`)
	reFlags   = regexp.MustCompile(`^D?F?P?R?S?T?$`)
)

// ValidAID reports whether s is an archive id.
func ValidAID(s string) bool { return reAID.MatchString(s) }

// ValidRID reports whether s is a run id.
func ValidRID(s string) bool { return reRID.MatchString(s) }

// ValidSHA reports whether s is a lower-case SHA-256 or restic id.
func ValidSHA(s string) bool { return lowerHex(s, 64) }

// ValidGUID reports whether s is a Dovecot folder or INBOX GUID.
func ValidGUID(s string) bool { return lowerHex(s, 32) }

// lowerHex reports whether s is n lower-case hex digits. It is a loop, not
// a regular expression: every line of a manifest or checkpoint names one or
// two of them, and a rebuild reads millions of lines.
func lowerHex(s string, n int) bool {
	if len(s) != n {
		return false
	}
	for i := 0; i < len(s); i++ {
		if c := s[i]; !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f') {
			return false
		}
	}
	return true
}

// ValidFlags reports whether s holds only system flag letters, each once,
// in the order DFPRST.
func ValidFlags(s string) bool { return reFlags.MatchString(s) }

// validMessageGUID is the Dovecot message GUID rule of the fetch reader:
// no slash, no control character, valid UTF-8, at most 255 bytes.
func validMessageGUID(s string) bool {
	if s == "" || len(s) > 255 || !utf8.ValidString(s) || strings.ContainsRune(s, '/') {
		return false
	}
	return !hasControl(s)
}

func hasControl(s string) bool {
	for _, r := range s {
		if r < 0x20 || r == 0x7f || (r >= 0x80 && r < 0xa0) {
			return true
		}
	}
	return false
}

func validName(s string) bool {
	return s != "" && len(s) <= 4096 && utf8.ValidString(s) && !hasControl(s)
}

func validTime(s string) bool {
	t, err := time.Parse(time.RFC3339, s)
	return err == nil && strings.HasSuffix(s, "Z") && t.UTC().Format(time.RFC3339) == s
}

// Line is one line of manifest.jsonl other than the trailer.
//
// The writers set the `t` field; a caller leaves it empty.
type Line interface {
	tag() string
	check() error
	setT()
}

// Header is the first line.
type Header struct {
	T              string `json:"t"`
	Format         string `json:"format"`
	Version        int    `json:"version"`
	AID            string `json:"aid"`
	Binding        string `json:"binding"`
	Domain         string `json:"domain"`
	DomainID       string `json:"domain_id"`
	SubscriptionID string `json:"subscription_id"`
	RID            string `json:"rid"`
	Batch          int    `json:"batch"`
	Rseq           uint32 `json:"rseq"`
	Kind           string `json:"kind"`
	Prev           string `json:"prev"`
	Created        string `json:"created"`
	ServerID       string `json:"server_id"`
	Relical        string `json:"relical"`
}

// Mailbox declares an archive mailbox number with its current local part.
type Mailbox struct {
	T         string `json:"t"`
	Mbx       uint32 `json:"mbx"`
	Local     string `json:"local"`
	InboxGUID string `json:"inbox_guid"`
}

// MailboxGone says the mailbox is no longer found: its folders are gone and
// its live instances gone with why `mailbox`.
type MailboxGone struct {
	T   string `json:"t"`
	Mbx uint32 `json:"mbx"`
}

// Folder declares a folder with its current name and UIDVALIDITY. For a
// known folder another name is a rename and another UIDVALIDITY makes every
// live instance of the old one gone with why `folder`.
type Folder struct {
	T           string `json:"t"`
	Mbx         uint32 `json:"mbx"`
	FGUID       string `json:"fguid"`
	UIDValidity uint32 `json:"uidvalidity"`
	Name        string `json:"name"`
}

// Rename gives a folder a new name.
type Rename struct {
	T     string `json:"t"`
	FGUID string `json:"fguid"`
	Name  string `json:"name"`
}

// FolderGone says the folder is gone: its live instances are gone with why
// `folder`.
type FolderGone struct {
	T     string `json:"t"`
	FGUID string `json:"fguid"`
}

// Content is a content new to the archive, held by this snapshot as
// c/<sha[:2]>/<sha>.
type Content struct {
	T    string `json:"t"`
	SHA  string `json:"sha"`
	Size uint64 `json:"size"`
}

// Add is a new message instance.
type Add struct {
	T     string `json:"t"`
	FGUID string `json:"fguid"`
	UID   uint32 `json:"uid"`
	GUID  string `json:"guid"`
	SHA   string `json:"sha"`
	Size  uint64 `json:"size"`
	Recv  int64  `json:"recv"`
	Flags string `json:"flags"`
}

// Flags is a change of an instance's system flags.
type Flags struct {
	T     string `json:"t"`
	FGUID string `json:"fguid"`
	UID   uint32 `json:"uid"`
	Flags string `json:"flags"`
}

// Gone says an instance left its folder.
type Gone struct {
	T     string `json:"t"`
	FGUID string `json:"fguid"`
	UID   uint32 `json:"uid"`
	Why   string `json:"why"`
}

// Exempt registers a restore folder that removal never empties.
type Exempt struct {
	T       string `json:"t"`
	FGUID   string `json:"fguid"`
	Restore string `json:"restore"`
}

// Removal records a message Relical removed from the mailbox. It names the
// folder's UIDVALIDITY at the expunge (from the removal journal), because
// the line can be written after the folder got a new one: a `folder` line
// of the same manifest, or a listing after a crash, may already have made
// that generation gone.
type Removal struct {
	T                string `json:"t"`
	FGUID            string `json:"fguid"`
	UIDValidity      uint32 `json:"uidvalidity"`
	UID              uint32 `json:"uid"`
	GUID             string `json:"guid"`
	SHA              string `json:"sha"`
	Job              string `json:"job"`
	Removed          string `json:"removed"`
	VerifiedSnapshot string `json:"verified_snapshot"`
	Reason           string `json:"reason"`
}

// End is the trailer of manifest.jsonl.
type End struct {
	T        string `json:"t"`
	Lines    int    `json:"lines"`
	Contents int    `json:"contents"`
	Adds     int    `json:"adds"`
	Events   int    `json:"events"`
}

func (*Header) tag() string      { return "header" }
func (*Mailbox) tag() string     { return "mailbox" }
func (*MailboxGone) tag() string { return "mailbox-gone" }
func (*Folder) tag() string      { return "folder" }
func (*Rename) tag() string      { return "rename" }
func (*FolderGone) tag() string  { return "folder-gone" }
func (*Content) tag() string     { return "content" }
func (*Add) tag() string         { return "add" }
func (*Flags) tag() string       { return "flags" }
func (*Gone) tag() string        { return "gone" }
func (*Exempt) tag() string      { return "exempt" }
func (*Removal) tag() string     { return "removal" }

func (l *Header) setT()      { l.T = "header" }
func (l *Mailbox) setT()     { l.T = "mailbox" }
func (l *MailboxGone) setT() { l.T = "mailbox-gone" }
func (l *Folder) setT()      { l.T = "folder" }
func (l *Rename) setT()      { l.T = "rename" }
func (l *FolderGone) setT()  { l.T = "folder-gone" }
func (l *Content) setT()     { l.T = "content" }
func (l *Add) setT()         { l.T = "add" }
func (l *Flags) setT()       { l.T = "flags" }
func (l *Gone) setT()        { l.T = "gone" }
func (l *Exempt) setT()      { l.T = "exempt" }
func (l *Removal) setT()     { l.T = "removal" }

func (h *Header) check() error {
	switch {
	case h.Format != ManifestFormat:
		return invalid("header format %q", h.Format)
	case h.Version != Version:
		return invalid("header version %d", h.Version)
	case !ValidAID(h.AID):
		return invalid("header aid %q", h.AID)
	case !reBinding.MatchString(h.Binding):
		return invalid("header binding %q", h.Binding)
	case !validName(h.Domain):
		return invalid("header domain %q", h.Domain)
	case !reID.MatchString(h.DomainID):
		return invalid("header domain_id %q", h.DomainID)
	case !reID.MatchString(h.SubscriptionID):
		return invalid("header subscription_id %q", h.SubscriptionID)
	case !ValidRID(h.RID):
		return invalid("header rid %q", h.RID)
	case h.Batch < 1 || h.Batch > 65535:
		return invalid("header batch %d", h.Batch)
	case h.Rseq < 1:
		return invalid("header rseq %d", h.Rseq)
	case h.Kind != KindContent && h.Kind != KindEvents && h.Kind != KindCheckpoint:
		return invalid("header kind %q", h.Kind)
	case h.Prev != "" && !ValidSHA(h.Prev):
		return invalid("header prev %q", h.Prev)
	case !validTime(h.Created):
		return invalid("header created %q", h.Created)
	case !validName(h.ServerID):
		return invalid("header server_id %q", h.ServerID)
	case !validName(h.Relical):
		return invalid("header relical %q", h.Relical)
	}
	return nil
}

func (l *Mailbox) check() error {
	switch {
	case l.Mbx < 1:
		return invalid("mailbox number %d", l.Mbx)
	case !reLocal.MatchString(l.Local):
		return invalid("mailbox local part %q", l.Local)
	case !ValidGUID(l.InboxGUID):
		return invalid("mailbox inbox_guid %q", l.InboxGUID)
	}
	return nil
}

func (l *MailboxGone) check() error {
	if l.Mbx < 1 {
		return invalid("mailbox-gone number %d", l.Mbx)
	}
	return nil
}

func (l *Folder) check() error {
	switch {
	case l.Mbx < 1:
		return invalid("folder mailbox number %d", l.Mbx)
	case !ValidGUID(l.FGUID):
		return invalid("folder fguid %q", l.FGUID)
	case l.UIDValidity < 1:
		return invalid("folder uidvalidity %d", l.UIDValidity)
	case !validName(l.Name):
		return invalid("folder name %q", l.Name)
	}
	return nil
}

func (l *Rename) check() error {
	if !ValidGUID(l.FGUID) {
		return invalid("rename fguid %q", l.FGUID)
	}
	if !validName(l.Name) {
		return invalid("rename name %q", l.Name)
	}
	return nil
}

func (l *FolderGone) check() error {
	if !ValidGUID(l.FGUID) {
		return invalid("folder-gone fguid %q", l.FGUID)
	}
	return nil
}

func (l *Content) check() error {
	if !ValidSHA(l.SHA) {
		return invalid("content sha %q", l.SHA)
	}
	return nil
}

func (l *Add) check() error {
	switch {
	case !ValidGUID(l.FGUID):
		return invalid("add fguid %q", l.FGUID)
	case l.UID < 1:
		return invalid("add uid %d", l.UID)
	case !validMessageGUID(l.GUID):
		return invalid("add guid %q", l.GUID)
	case !ValidSHA(l.SHA):
		return invalid("add sha %q", l.SHA)
	case l.Size > 1<<32-1:
		return invalid("add size %d", l.Size)
	case l.Recv < 0:
		return invalid("add recv %d", l.Recv)
	case !ValidFlags(l.Flags):
		return invalid("add flags %q", l.Flags)
	}
	return nil
}

func (l *Flags) check() error {
	switch {
	case !ValidGUID(l.FGUID):
		return invalid("flags fguid %q", l.FGUID)
	case l.UID < 1:
		return invalid("flags uid %d", l.UID)
	case !ValidFlags(l.Flags):
		return invalid("flags flags %q", l.Flags)
	}
	return nil
}

func (l *Gone) check() error {
	switch {
	case !ValidGUID(l.FGUID):
		return invalid("gone fguid %q", l.FGUID)
	case l.UID < 1:
		return invalid("gone uid %d", l.UID)
	case l.Why != WhyMailbox && l.Why != WhyRemoved && l.Why != WhyCleanup && l.Why != WhyFolder:
		return invalid("gone why %q", l.Why)
	}
	return nil
}

func (l *Exempt) check() error {
	if !ValidGUID(l.FGUID) {
		return invalid("exempt fguid %q", l.FGUID)
	}
	if !reRestore.MatchString(l.Restore) {
		return invalid("exempt restore %q", l.Restore)
	}
	return nil
}

func (l *Removal) check() error {
	switch {
	case !ValidGUID(l.FGUID):
		return invalid("removal fguid %q", l.FGUID)
	case l.UIDValidity < 1:
		return invalid("removal uidvalidity %d", l.UIDValidity)
	case l.UID < 1:
		return invalid("removal uid %d", l.UID)
	case !validMessageGUID(l.GUID):
		return invalid("removal guid %q", l.GUID)
	case !ValidSHA(l.SHA):
		return invalid("removal sha %q", l.SHA)
	case !reJob.MatchString(l.Job):
		return invalid("removal job %q", l.Job)
	case !validTime(l.Removed):
		return invalid("removal removed %q", l.Removed)
	case !ValidSHA(l.VerifiedSnapshot):
		return invalid("removal verified_snapshot %q", l.VerifiedSnapshot)
	case l.Reason != ReasonAge && l.Reason != ReasonCleanup:
		return invalid("removal reason %q", l.Reason)
	}
	return nil
}

// Validate checks one line against the format rules the writer and the
// reader apply.
func Validate(l Line) error { return l.check() }

// newLine returns an empty line of the given `t`, or nil.
func newLine(t string) Line {
	switch t {
	case "header":
		return &Header{}
	case "mailbox":
		return &Mailbox{}
	case "mailbox-gone":
		return &MailboxGone{}
	case "folder":
		return &Folder{}
	case "rename":
		return &Rename{}
	case "folder-gone":
		return &FolderGone{}
	case "content":
		return &Content{}
	case "add":
		return &Add{}
	case "flags":
		return &Flags{}
	case "gone":
		return &Gone{}
	case "exempt":
		return &Exempt{}
	case "removal":
		return &Removal{}
	}
	return nil
}

// isEvent reports whether a line counts as an event in the trailer.
func isEvent(l Line) bool {
	switch l.(type) {
	case *Header, *Mailbox, *Folder, *Content, *Add:
		return false
	}
	return true
}

// FormatTime renders t as the RFC 3339 UTC second form the files use.
func FormatTime(t time.Time) string { return t.UTC().Truncate(time.Second).Format(time.RFC3339) }
