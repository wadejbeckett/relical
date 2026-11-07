package keys

// Archive keys and owner files (plan 3.5): <keys>/archive/<aid>.key, the
// archive repository's password, and <keys>/archive/<aid>.owner, the
// binding record that ties the archive to one panel domain (its GUID).
// The owner file is escrowed with the key, so the mapping from domains to
// archives survives the loss of the state directory. Purged archives keep
// both files under <keys>/archive/.purged/. Nothing in this file deletes a
// key: a purge moves it.

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// The owner file's format and version.
const (
	OwnerFormat  = "relical-archive-owner"
	OwnerVersion = 1
)

const (
	archiveSub = "archive"
	purgedSub  = ".purged"
)

var ownerNameRE = regexp.MustCompile(`^(a[0-9a-f]{16})\.owner$`)

// ArchiveDir is the directory of the archive keys and owner files.
func ArchiveDir(dir string) string { return filepath.Join(dir, archiveSub) }

// archiveDir checks the keys directory and returns its archive
// subdirectory, made with mode 0700 when create is set and it is missing.
// Both must be directories with mode 0700.
func archiveDir(dir string, create bool) (string, error) {
	if err := checkDir(dir); err != nil {
		return "", err
	}
	ad := ArchiveDir(dir)
	if create {
		if err := os.Mkdir(ad, 0o700); err == nil {
			if err := syncDir(dir); err != nil {
				return "", err
			}
		} else if !errors.Is(err, fs.ErrExist) {
			return "", err
		}
	}
	if err := checkDir(ad); err != nil {
		return "", err
	}
	return ad, nil
}

func archivePath(dir, aid, ext string, create bool) (string, error) {
	if !config.ValidArchiveID(aid) {
		return "", fmt.Errorf("invalid archive id %q", aid)
	}
	ad, err := archiveDir(dir, create)
	if err != nil {
		return "", err
	}
	return filepath.Join(ad, aid+ext), nil
}

func syncDir(dir string) error {
	d, err := os.Open(dir)
	if err != nil {
		return err
	}
	err = d.Sync()
	if cerr := d.Close(); err == nil {
		err = cerr
	}
	return err
}

// ArchiveKeyPath returns the existing key file of archive aid.
func ArchiveKeyPath(dir, aid string) (string, error) {
	p, err := archivePath(dir, aid, ".key", false)
	if errors.Is(err, fs.ErrNotExist) {
		return "", fmt.Errorf("no key for archive %s: %w (%s)", aid, ErrNoKey, ArchiveDir(dir))
	}
	if err != nil {
		return "", err
	}
	fi, err := os.Lstat(p)
	if errors.Is(err, fs.ErrNotExist) {
		return "", fmt.Errorf("no key for archive %s: %w (%s)", aid, ErrNoKey, p)
	}
	if err != nil {
		return "", err
	}
	if !fi.Mode().IsRegular() {
		return "", fmt.Errorf("%s is not a regular file", p)
	}
	return p, checkFile(p, fi)
}

// EnsureArchiveKey returns the key file of archive aid, creating a new
// random key (O_EXCL, fsync, then the directory's fsync) if none exists,
// as Ensure does for a subscription. It never replaces an existing key.
func EnsureArchiveKey(dir, aid string) (string, bool, error) {
	p, err := archivePath(dir, aid, ".key", true)
	if err != nil {
		return "", false, err
	}
	if fi, err := os.Lstat(p); err == nil {
		if !fi.Mode().IsRegular() {
			return "", false, fmt.Errorf("%s is not a regular file", p)
		}
		return p, false, checkFile(p, fi)
	} else if !errors.Is(err, fs.ErrNotExist) {
		return "", false, err
	}
	key, err := randomHex(32)
	if err != nil {
		return "", false, err
	}
	if err := writeExcl(p, []byte(key+"\n")); err != nil {
		return "", false, err
	}
	return p, true, nil
}

func randomHex(n int) (string, error) {
	buf := make([]byte, n)
	if _, err := rand.Read(buf); err != nil {
		return "", err
	}
	return hex.EncodeToString(buf), nil
}

// writeExcl creates p (it must not exist) with mode 0600, writes b, syncs
// it and its directory. A failed write leaves no file.
func writeExcl(p string, b []byte) error {
	f, err := os.OpenFile(p, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	if _, err := f.Write(b); err != nil {
		f.Close()
		os.Remove(p)
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		os.Remove(p)
		return err
	}
	if err := f.Close(); err != nil {
		os.Remove(p)
		return err
	}
	return syncDir(filepath.Dir(p))
}

// Account is a panel account: the owner of a subscription.
type Account struct {
	ID    string `json:"id"`
	Login string `json:"login"`
	Type  string `json:"type"`
}

// OwnerName is one name the archived domain had, from a time on.
type OwnerName struct {
	Name string `json:"name"`
	From string `json:"from"`
}

// OwnerHost is one server_id that wrote the archive, from a time on.
type OwnerHost struct {
	ServerID string `json:"server_id"`
	From     string `json:"from"`
}

// Retired says that adoption retired the archive (plan 6.3): when, by
// whom, and into which archive.
type Retired struct {
	At   string `json:"at"`
	By   string `json:"by"`
	Into string `json:"into"`
}

// HistoryEvent is one change of the owner file. The fields beyond at,
// event and by keep the value the change replaced: the binding a
// retirement or an adoption took away, the subscription id a move left,
// the account an adoption replaced, the domain id the domain had.
type HistoryEvent struct {
	At             string   `json:"at"`
	Event          string   `json:"event"`
	By             string   `json:"by"`
	Binding        string   `json:"binding,omitempty"`
	SubscriptionID string   `json:"subscription_id,omitempty"`
	DomainID       string   `json:"domain_id,omitempty"`
	Account        *Account `json:"account,omitempty"`
}

// Owner is an archive's owner file (plan 3.5).
type Owner struct {
	Format           string         `json:"format"`
	Version          int            `json:"version"`
	AID              string         `json:"aid"`
	Binding          string         `json:"binding"`
	DomainID         string         `json:"domain_id"`
	DomainName       string         `json:"domain_name"`
	SubscriptionID   string         `json:"subscription_id"`
	Account          Account        `json:"account"`
	Created          string         `json:"created"`
	Destination      string         `json:"destination"`
	DestinationOwner string         `json:"destination_owner"`
	Names            []OwnerName    `json:"names"`
	Hosts            []OwnerHost    `json:"hosts"`
	Retired          *Retired       `json:"retired"`
	History          []HistoryEvent `json:"history"`
}

// OwnerSpec is what a new archive's owner file records.
type OwnerSpec struct {
	AID, Binding, DomainID, DomainName, SubscriptionID string
	Account                                            Account
	Destination, DestinationOwner                      string
	ServerID                                           string
	By                                                 string
}

func stamp(t time.Time) string { return t.UTC().Format(time.RFC3339) }

// NewOwner returns the owner file of a new archive created at now.
func NewOwner(s OwnerSpec, now time.Time) Owner {
	at := stamp(now)
	return Owner{
		Format: OwnerFormat, Version: OwnerVersion, AID: s.AID, Binding: s.Binding,
		DomainID: s.DomainID, DomainName: s.DomainName, SubscriptionID: s.SubscriptionID, Account: s.Account,
		Created: at, Destination: s.Destination, DestinationOwner: s.DestinationOwner,
		Names:   []OwnerName{{Name: s.DomainName, From: at}},
		Hosts:   []OwnerHost{{ServerID: s.ServerID, From: at}},
		History: []HistoryEvent{{At: at, Event: "create", By: s.By}},
	}
}

// IsRetired reports whether adoption retired the archive; Locate ignores
// retired owner files.
func (o Owner) IsRetired() bool { return o.Retired != nil }

// AddHost appends serverID to hosts when it is not the last entry and
// reports whether it did.
func (o *Owner) AddHost(serverID string, now time.Time) bool {
	if n := len(o.Hosts); n > 0 && o.Hosts[n-1].ServerID == serverID {
		return false
	}
	o.Hosts = append(o.Hosts, OwnerHost{ServerID: serverID, From: stamp(now)})
	return true
}

// Rename records a new name of the domain (the binding stays) and reports
// whether the name changed.
func (o *Owner) Rename(name string, now time.Time) bool {
	if name == o.DomainName {
		return false
	}
	o.DomainName = name
	o.Names = append(o.Names, OwnerName{Name: name, From: stamp(now)})
	return true
}

// Retire marks the archive retired into archive into: the binding moves
// into history and becomes "".
func (o *Owner) Retire(now time.Time, by, into string) error {
	if o.IsRetired() {
		return fmt.Errorf("archive %s is already retired", o.AID)
	}
	at := stamp(now)
	o.History = append(o.History, HistoryEvent{At: at, Event: "retire", By: by, Binding: o.Binding})
	o.Binding = ""
	o.Retired = &Retired{At: at, By: by, Into: into}
	return nil
}

func validStamp(s string) bool {
	_, err := time.Parse(time.RFC3339, s)
	return err == nil
}

// Validate checks the owner file's shape: its format and version, an
// archive id, a domain GUID as binding (empty only when retired), the
// account and the times.
func (o Owner) Validate() error {
	var errs []string
	add := func(f string, a ...any) { errs = append(errs, fmt.Sprintf(f, a...)) }
	if o.Format != OwnerFormat || o.Version != OwnerVersion {
		add("format %q version %d is not %s version %d", o.Format, o.Version, OwnerFormat, OwnerVersion)
	}
	if !config.ValidArchiveID(o.AID) {
		add("aid %q is not an archive id", o.AID)
	}
	switch {
	case o.IsRetired() && o.Binding != "":
		add("a retired archive carries the binding %q", o.Binding)
	case !o.IsRetired() && !inventory.ValidGUID(o.Binding):
		add("binding %q is not a domain GUID", o.Binding)
	}
	if o.IsRetired() && (!validStamp(o.Retired.At) || !config.ValidArchiveID(o.Retired.Into)) {
		add("retired %+v", *o.Retired)
	}
	if !inventory.ValidPanelID(o.DomainID) {
		add("domain_id %q", o.DomainID)
	}
	if !config.ValidDomain(o.DomainName) {
		add("domain_name %q", o.DomainName)
	}
	if !inventory.ValidPanelID(o.SubscriptionID) {
		add("subscription_id %q", o.SubscriptionID)
	}
	if !inventory.ValidPanelID(o.Account.ID) || !inventory.ValidLogin(o.Account.Login) || !validOwnerType(o.Account.Type) {
		add("account %+v", o.Account)
	}
	if !validStamp(o.Created) {
		add("created %q", o.Created)
	}
	if len(o.Names) == 0 || len(o.Hosts) == 0 {
		add("names and hosts must not be empty")
	}
	for _, h := range o.Hosts {
		if h.ServerID == "" || !validStamp(h.From) {
			add("hosts entry %+v", h)
		}
	}
	for _, n := range o.Names {
		if !config.ValidDomain(n.Name) || !validStamp(n.From) {
			add("names entry %+v", n)
		}
	}
	if len(errs) > 0 {
		return fmt.Errorf("owner file of archive %s: %s", o.AID, strings.Join(errs, "; "))
	}
	return nil
}

func validOwnerType(t string) bool {
	for _, k := range inventory.OwnerTypes {
		if t == k {
			return true
		}
	}
	return false
}

func encodeOwner(o Owner) ([]byte, error) {
	if err := o.Validate(); err != nil {
		return nil, err
	}
	if o.Names == nil || o.Hosts == nil || o.History == nil {
		return nil, fmt.Errorf("owner file of archive %s: names, hosts and history must be lists", o.AID)
	}
	b, err := json.Marshal(o)
	if err != nil {
		return nil, err
	}
	return append(b, '\n'), nil
}

// WriteNewOwner writes the owner file of a new archive: it must not exist
// (O_EXCL), and the file and its directory are synced before it returns.
// A new archive's owner file is written before its repository is made.
func WriteNewOwner(dir string, o Owner) error {
	b, err := encodeOwner(o)
	if err != nil {
		return err
	}
	p, err := archivePath(dir, o.AID, ".owner", true)
	if err != nil {
		return err
	}
	return writeExcl(p, b)
}

// RewriteOwner replaces an existing owner file: a temporary file in the
// same directory, fsync, rename over the old one, directory fsync, so a
// crash leaves the old file or the new one, never a mixture. The caller
// holds the archive's run.lock.
func RewriteOwner(dir string, o Owner) error {
	b, err := encodeOwner(o)
	if err != nil {
		return err
	}
	p, err := archivePath(dir, o.AID, ".owner", false)
	if err != nil {
		return err
	}
	if _, err := ReadOwner(dir, o.AID); err != nil {
		return err
	}
	f, err := os.CreateTemp(filepath.Dir(p), "."+o.AID+".owner.tmp-*")
	if err != nil {
		return err
	}
	tmp := f.Name()
	done := false
	defer func() {
		if !done {
			os.Remove(tmp)
		}
	}()
	if err := f.Chmod(0o600); err != nil {
		f.Close()
		return err
	}
	if _, err := f.Write(b); err != nil {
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
	if err := os.Rename(tmp, p); err != nil {
		return err
	}
	done = true
	return syncDir(filepath.Dir(p))
}

// ReadOwner reads and validates the owner file of archive aid. Unknown
// keys are refused, and so is a file whose aid is not its name's.
func ReadOwner(dir, aid string) (Owner, error) {
	p, err := archivePath(dir, aid, ".owner", false)
	if err != nil {
		return Owner{}, err
	}
	return readOwnerFile(p, aid)
}

func readOwnerFile(p, aid string) (Owner, error) {
	fi, err := os.Lstat(p)
	if err != nil {
		return Owner{}, err
	}
	if !fi.Mode().IsRegular() {
		return Owner{}, fmt.Errorf("%s is not a regular file", p)
	}
	if err := checkFile(p, fi); err != nil {
		return Owner{}, err
	}
	b, err := os.ReadFile(p)
	if err != nil {
		return Owner{}, err
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	var o Owner
	if err := dec.Decode(&o); err != nil {
		return Owner{}, fmt.Errorf("%s: %w", p, err)
	}
	if dec.More() {
		return Owner{}, fmt.Errorf("%s: more than one JSON value", p)
	}
	if err := o.Validate(); err != nil {
		return Owner{}, fmt.Errorf("%s: %w", p, err)
	}
	if o.AID != aid {
		return Owner{}, fmt.Errorf("%s records archive %s", p, o.AID)
	}
	return o, nil
}

// OwnerFileError is an owner file ArchiveOwners could not read: the
// archive id comes from the file's name, so its index can still be found.
type OwnerFileError struct {
	AID string
	Err error
}

func (e *OwnerFileError) Error() string { return e.Err.Error() }

func (e *OwnerFileError) Unwrap() error { return e.Err }

// ArchiveOwners reads every owner file <keys>/archive/<aid>.owner (the
// purged ones in .purged are not listed), in archive id order. A file
// that cannot be read or does not validate is returned among problems
// (an *OwnerFileError), never left out silently, because it may carry
// any binding. A keys
// directory without an archive subdirectory holds no owner file.
func ArchiveOwners(dir string) (owners []Owner, problems []error, err error) {
	if err := checkDir(dir); err != nil {
		return nil, nil, err
	}
	ad := ArchiveDir(dir)
	ents, err := os.ReadDir(ad)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil, nil
	}
	if err != nil {
		return nil, nil, err
	}
	if err := checkDir(ad); err != nil {
		return nil, nil, err
	}
	names := make([]string, 0, len(ents))
	for _, e := range ents {
		names = append(names, e.Name())
	}
	sort.Strings(names)
	for _, n := range names {
		m := ownerNameRE.FindStringSubmatch(n)
		if m == nil {
			continue
		}
		o, err := readOwnerFile(filepath.Join(ad, n), m[1])
		if err != nil {
			problems = append(problems, &OwnerFileError{AID: m[1], Err: err})
			continue
		}
		owners = append(owners, o)
	}
	return owners, problems, nil
}

// MovePurged moves the key and owner file of archive aid to
// <keys>/archive/.purged/<aid>.<YYYYMMDD>.key and .owner (day in UTC),
// where they are kept. A kept file is never replaced: when one of that
// name exists and is not the same file, nothing moves. Each file is first
// linked under its new name and then unlinked from the old one, so a
// crash leaves it under one name or both, never none; repeating the call
// completes the move, on any later day: a file already kept under
// .purged (gone from its old name, or the same file as the one there)
// gives the date the move started with, and the rest is moved under it.
func MovePurged(dir, aid string, day time.Time) error {
	ad, err := archiveDir(dir, false)
	if err != nil {
		return err
	}
	if !config.ValidArchiveID(aid) {
		return fmt.Errorf("invalid archive id %q", aid)
	}
	pd := filepath.Join(ad, purgedSub)
	if err := os.Mkdir(pd, 0o700); err != nil && !errors.Is(err, fs.ErrExist) {
		return err
	}
	if err := checkDir(pd); err != nil {
		return err
	}
	date, err := startedPurge(ad, pd, aid)
	if err != nil {
		return err
	}
	if date == "" {
		date = day.UTC().Format("20060102")
	}
	type move struct{ from, to string }
	var moves []move
	for _, ext := range []string{".key", ".owner"} {
		m := move{filepath.Join(ad, aid+ext), filepath.Join(pd, aid+"."+date+ext)}
		src, err := os.Lstat(m.from)
		if err != nil {
			if dst, derr := os.Lstat(m.to); errors.Is(err, fs.ErrNotExist) && derr == nil && dst.Mode().IsRegular() {
				continue // moved by an earlier call
			}
			return fmt.Errorf("archive %s: %w", aid, err)
		}
		if !src.Mode().IsRegular() {
			return fmt.Errorf("%s is not a regular file", m.from)
		}
		if dst, err := os.Lstat(m.to); err == nil && !os.SameFile(src, dst) {
			return fmt.Errorf("%s already exists; the purged archive's files are kept where they are", m.to)
		} else if err != nil && !errors.Is(err, fs.ErrNotExist) {
			return err
		}
		moves = append(moves, m)
	}
	for _, m := range moves {
		if err := os.Link(m.from, m.to); err != nil && !errors.Is(err, fs.ErrExist) {
			return err
		}
	}
	if err := syncDir(pd); err != nil {
		return err
	}
	for _, m := range moves {
		if err := os.Remove(m.from); err != nil {
			return err
		}
	}
	return syncDir(ad)
}

// PurgeStarted reports whether a MovePurged of archive aid started and
// has not finished: a file of it is kept under .purged while its owner
// file, or its key, is still under its old name (or both are, linked
// under both names). A finished move reads false, its old names gone.
func PurgeStarted(dir, aid string) (bool, error) {
	ad, err := archiveDir(dir, false)
	if err != nil {
		return false, err
	}
	if !config.ValidArchiveID(aid) {
		return false, fmt.Errorf("invalid archive id %q", aid)
	}
	pd := filepath.Join(ad, purgedSub)
	if _, err := os.Lstat(pd); errors.Is(err, fs.ErrNotExist) {
		return false, nil
	}
	if err := checkDir(pd); err != nil {
		return false, err
	}
	date, err := startedPurge(ad, pd, aid)
	if err != nil || date == "" {
		return false, err
	}
	for _, ext := range []string{".key", ".owner"} {
		if _, err := os.Lstat(filepath.Join(ad, aid+ext)); err == nil {
			return true, nil
		} else if !errors.Is(err, fs.ErrNotExist) {
			return false, err
		}
	}
	return false, nil
}

// startedPurge returns the date of a move of archive aid into .purged that
// an earlier MovePurged started, or "" when none did: the date of a kept
// file whose old name is gone, or that is the same file as the one still
// under its old name. Two such dates refuse the move.
func startedPurge(ad, pd, aid string) (string, error) {
	ents, err := os.ReadDir(pd)
	if err != nil {
		return "", err
	}
	dates := map[string]bool{}
	for _, e := range ents {
		for _, ext := range []string{".key", ".owner"} {
			date, ok := strings.CutSuffix(e.Name(), ext)
			if !ok {
				continue
			}
			date, ok = strings.CutPrefix(date, aid+".")
			if !ok || !purgeDate(date) {
				continue
			}
			kept, err := os.Lstat(filepath.Join(pd, e.Name()))
			if err != nil {
				return "", err
			}
			if !kept.Mode().IsRegular() {
				continue
			}
			src, err := os.Lstat(filepath.Join(ad, aid+ext))
			switch {
			case errors.Is(err, fs.ErrNotExist):
				dates[date] = true
			case err != nil:
				return "", err
			case os.SameFile(src, kept):
				dates[date] = true
			}
		}
	}
	if len(dates) > 1 {
		var list []string
		for d := range dates {
			list = append(list, d)
		}
		sort.Strings(list)
		return "", fmt.Errorf("archive %s: %s holds files of moves started on %s; the purged archive's files are kept where they are", aid, pd, strings.Join(list, " and "))
	}
	for d := range dates {
		return d, nil
	}
	return "", nil
}

func purgeDate(s string) bool {
	if len(s) != 8 {
		return false
	}
	_, err := time.Parse("20060102", s)
	return err == nil
}
