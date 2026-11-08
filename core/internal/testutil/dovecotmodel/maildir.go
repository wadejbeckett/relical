package dovecotmodel

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"
)

// Prefix and Sep are the namespace of Plesk's Dovecot.
const (
	Prefix = "INBOX."
	Sep    = '.'
)

// File is one message file on disk.
type File struct {
	// Base is the name before ":2,". It is the message GUID unless the
	// folder's uidlist gives the file's uid a G extension: a copy, move or
	// import keeps the GUID there under a new file name (C18).
	Base  string
	Flags string // the Maildir flag letters after ":2,", sorted
	Path  string
	New   bool // in new/
	MTime int64
	Size  int64
}

// Message is one message as the model's index holds it.
type Message struct {
	UID  uint32 `json:"-"`
	Base string `json:"base"`
	// GUID is the message GUID when it is not Base: the G extension of
	// its uidlist line (a copy, move or import, C18).
	GUID     string `json:"guid,omitempty"`
	Flags    string `json:"flags"`
	Received int64  `json:"received"` // the mtime when first indexed (lab Q1)
	Saved    int64  `json:"saved"`
	ModSeq   uint64 `json:"modseq"`
	Path     string `json:"-"`
	Size     int64  `json:"-"`
	VSize    int64  `json:"-"`
}

// MsgGUID is the message's GUID: its uidlist G extension, else its base.
func (m Message) MsgGUID() string {
	if m.GUID != "" {
		return m.GUID
	}
	return m.Base
}

// Folder is a synced folder.
type Folder struct {
	Name        string
	Dir         string
	GUID        string
	UIDValidity uint32
	UIDNext     uint32
	ModSeq      uint64
	Msgs        []Message // by uid
	// Stale: the uidlist was lost while the index was kept, and no
	// message has been read since (lab Q9): status answers from the
	// index, and fetch, search and expunge fail with exit 75.
	Stale bool
}

// index is the model's stand-in for dovecot.index*: what Dovecot keeps
// apart from the uidlist (flags, received dates, modseqs). Removing
// dovecot.index* removes it, as in the lab.
type index struct {
	GUID        string              `json:"guid"`
	UIDValidity uint32              `json:"uidvalidity"`
	UIDNext     uint32              `json:"uidnext"`
	ModSeq      uint64              `json:"modseq"`
	Renumbering bool                `json:"renumbering,omitempty"`
	Msgs        map[string]*Message `json:"msgs"`
}

type uidlist struct {
	V, N uint32
	G    string
	UIDs map[uint32]string // uid -> base
	// GUIDs holds the G extension of a line: the message GUID of a file
	// whose name is not its GUID (uid -> GUID).
	GUIDs map[uint32]string
}

const (
	uidlistName = "dovecot-uidlist"
	indexName   = "dovecot.index"
)

// FolderDir is the directory of folder name in maildir md, and false for
// a name outside the namespace ("-dash", "Sent": lab Q2).
func FolderDir(md, name string, utf8Store bool) (string, bool) {
	if strings.EqualFold(name, "INBOX") {
		return md, true
	}
	rest, ok := strings.CutPrefix(name, Prefix)
	if !ok || rest == "" {
		return "", false
	}
	if !utf8Store {
		rest = encodeMUTF7(rest)
	}
	return filepath.Join(md, "."+rest), true
}

// FolderRef is a folder found on disk.
type FolderRef struct{ Name, Dir string }

// ListFolders lists the folders of maildir md: INBOX, then every ".X"
// directory with a cur/ in it, by name. A directory whose name the store
// cannot read (invalid modified UTF-7 on 2.3, invalid UTF-8 on 2.4) is
// left out.
func ListFolders(md string, utf8Store bool) ([]FolderRef, error) {
	out := []FolderRef{{Name: "INBOX", Dir: md}}
	ents, err := os.ReadDir(md)
	if err != nil {
		return nil, err
	}
	var rest []FolderRef
	for _, e := range ents {
		n := e.Name()
		if !e.IsDir() || len(n) < 2 || n[0] != '.' || n == ".." {
			continue
		}
		if st, err := os.Stat(filepath.Join(md, n, "cur")); err != nil || !st.IsDir() {
			continue
		}
		name, ok := DirName(n[1:], utf8Store)
		if !ok {
			continue
		}
		rest = append(rest, FolderRef{Name: Prefix + name, Dir: filepath.Join(md, n)})
	}
	sort.Slice(rest, func(i, j int) bool { return rest[i].Name < rest[j].Name })
	return append(out, rest...), nil
}

// DirName decodes a directory name (without its leading ".") as the store
// reads it.
func DirName(enc string, utf8Store bool) (string, bool) {
	if utf8Store {
		return enc, utf8.ValidString(enc) && !hasControl(enc)
	}
	s, err := decodeMUTF7(enc)
	return s, err == nil
}

func hasControl(s string) bool {
	for _, r := range s {
		if r < 0x20 || (r >= 0x7f && r < 0xa0) {
			return true
		}
	}
	return false
}

// ParseName splits a message file name into its base and sorted flags.
func ParseName(name string) (base, flags string) {
	i := strings.Index(name, ":2,")
	if i < 0 {
		return name, ""
	}
	return name[:i], SortFlags(name[i+3:])
}

// SortFlags sorts and de-duplicates Maildir flag letters.
func SortFlags(f string) string {
	b := []byte(f)
	sort.Slice(b, func(i, j int) bool { return b[i] < b[j] })
	out := b[:0]
	for i, c := range b {
		if i > 0 && c == b[i-1] {
			continue
		}
		out = append(out, c)
	}
	return string(out)
}

// FileName is a message file name for base and flags.
func FileName(base, flags string) string { return base + ":2," + SortFlags(flags) }

// ScanFiles lists the message files of folder directory dir. A second
// file with a base already seen is renamed to a new base, as Dovecot's
// "Fixed a duplicate" does (lab Q6), and left out of this scan; the
// warnings name each.
func ScanFiles(dir string, newBase func(size int64) string) (map[string]File, []string, error) {
	files := map[string]File{}
	var warnings []string
	for _, sub := range []string{"cur", "new"} {
		ents, err := os.ReadDir(filepath.Join(dir, sub))
		if errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err != nil {
			return nil, nil, err
		}
		for _, e := range ents {
			n := e.Name()
			if strings.HasPrefix(n, ".") || !e.Type().IsRegular() {
				continue
			}
			p := filepath.Join(dir, sub, n)
			st, err := os.Stat(p)
			if err != nil {
				continue // vanished meanwhile
			}
			base, flags := ParseName(n)
			if _, dup := files[base]; dup {
				nb := newBase(st.Size())
				np := filepath.Join(dir, sub, FileName(nb, flags))
				if err := os.Rename(p, np); err == nil {
					warnings = append(warnings, fmt.Sprintf("Fixed a duplicate: %s -> %s", p, nb))
				}
				continue
			}
			files[base] = File{Base: base, Flags: flags, Path: p, New: sub == "new", MTime: st.ModTime().Unix(), Size: st.Size()}
		}
	}
	return files, warnings, nil
}

// sizes are the physical and virtual sizes of a message: ",S=" and ",W="
// in its base when present (Dovecot trusts them), else the file's size
// and the size with every bare LF counted as CRLF.
func sizes(f File) (int64, int64) {
	phys, virt := int64(-1), int64(-1)
	for _, part := range strings.Split(f.Base, ",")[1:] {
		if v, ok := strings.CutPrefix(part, "S="); ok {
			if n, err := strconv.ParseInt(v, 10, 64); err == nil {
				phys = n
			}
		}
		if v, ok := strings.CutPrefix(part, "W="); ok {
			if n, err := strconv.ParseInt(v, 10, 64); err == nil {
				virt = n
			}
		}
	}
	if phys < 0 {
		phys = f.Size
	}
	if virt < 0 {
		b, err := os.ReadFile(f.Path)
		if err != nil {
			virt = phys
		} else {
			virt = int64(len(b)) + int64(bytes.Count(b, []byte("\n"))-bytes.Count(b, []byte("\r\n")))
		}
	}
	return phys, virt
}

func readUIDList(dir string) (*uidlist, error) {
	f, err := os.Open(filepath.Join(dir, uidlistName))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	sc := bufio.NewScanner(f)
	sc.Buffer(make([]byte, 64*1024), 1<<20)
	ul := &uidlist{UIDs: map[uint32]string{}, GUIDs: map[uint32]string{}}
	if !sc.Scan() {
		return nil, fmt.Errorf("%s: empty", filepath.Join(dir, uidlistName))
	}
	for _, tok := range strings.Fields(sc.Text())[1:] {
		if len(tok) < 2 {
			continue
		}
		switch tok[0] {
		case 'V':
			n, _ := strconv.ParseUint(tok[1:], 10, 32)
			ul.V = uint32(n)
		case 'N':
			n, _ := strconv.ParseUint(tok[1:], 10, 32)
			ul.N = uint32(n)
		case 'G':
			ul.G = tok[1:]
		}
	}
	for sc.Scan() {
		l := sc.Text()
		i := strings.Index(l, " :")
		if i < 0 {
			continue
		}
		fields := strings.Fields(l[:i])
		if len(fields) == 0 {
			continue
		}
		uid, err := strconv.ParseUint(fields[0], 10, 32)
		if err != nil {
			continue
		}
		ul.UIDs[uint32(uid)] = l[i+2:]
		for _, ext := range fields[1:] {
			if len(ext) > 1 && ext[0] == 'G' {
				ul.GUIDs[uint32(uid)] = ext[1:]
			}
		}
	}
	return ul, sc.Err()
}

func writeUIDList(dir string, ul *uidlist) error {
	var b strings.Builder
	fmt.Fprintf(&b, "3 V%d N%d G%s\n", ul.V, ul.N, ul.G)
	uids := make([]uint32, 0, len(ul.UIDs))
	for u := range ul.UIDs {
		uids = append(uids, u)
	}
	sort.Slice(uids, func(i, j int) bool { return uids[i] < uids[j] })
	for _, u := range uids {
		if g := ul.GUIDs[u]; g != "" {
			fmt.Fprintf(&b, "%d G%s :%s\n", u, g, ul.UIDs[u])
			continue
		}
		fmt.Fprintf(&b, "%d :%s\n", u, ul.UIDs[u])
	}
	return writeAtomic(filepath.Join(dir, uidlistName), []byte(b.String()))
}

func readIndex(dir string) (*index, error) {
	b, err := os.ReadFile(filepath.Join(dir, indexName))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var ix index
	if err := json.Unmarshal(b, &ix); err != nil {
		return nil, fmt.Errorf("%s: %w", filepath.Join(dir, indexName), err)
	}
	if ix.Msgs == nil {
		ix.Msgs = map[string]*Message{}
	}
	return &ix, nil
}

func writeIndex(dir string, ix *index) error {
	b, err := json.Marshal(ix)
	if err != nil {
		return err
	}
	return writeAtomic(filepath.Join(dir, indexName), b)
}

// SetReceived changes the received date the index of folder directory
// dir caches for the message whose file base is base, as an index
// rebuilt from the files or a client's APPEND with a date can.
func SetReceived(dir, base string, at int64) error {
	ix, err := readIndex(dir)
	if err != nil {
		return err
	}
	if ix != nil {
		for _, m := range ix.Msgs {
			if m.Base == base {
				m.Received = at
				return writeIndex(dir, ix)
			}
		}
	}
	return fmt.Errorf("the index of %s holds no message %s", dir, base)
}

func writeAtomic(p string, b []byte) error {
	tmp := p + ".fake-tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, p)
}

// CreateFolderDir makes a new folder directory with a new GUID and
// UIDVALIDITY (lab Q9: delete and re-create gives new ones).
func (s *Store) CreateFolderDir(dir string) error {
	for _, sub := range []string{"cur", "new", "tmp"} {
		if err := os.MkdirAll(filepath.Join(dir, sub), 0o700); err != nil {
			return err
		}
	}
	if err := os.WriteFile(filepath.Join(dir, "maildirfolder"), nil, 0o600); err != nil {
		return err
	}
	ul := &uidlist{V: s.NewValidity(), N: 1, G: s.NewGUID(), UIDs: map[uint32]string{}}
	return writeUIDList(dir, ul)
}

// GUIDOf is the message GUID of the file with base in folder directory
// dir: the G extension of its uidlist line, else the base itself.
func GUIDOf(dir, base string) (string, error) {
	ul, err := readUIDList(dir)
	if err != nil || ul == nil {
		return base, err
	}
	for uid, b := range ul.UIDs {
		if b == base {
			if g := ul.GUIDs[uid]; g != "" {
				return g, nil
			}
		}
	}
	return base, nil
}

// CopyRenamed is what Dovecot 2.3 does when it copies, moves or imports
// a message into a Maildir folder (observed by the e2e, task C18): the
// file f is hard-linked (link) or copied with its mtime into folder ref
// under the new base, with its flags, and its uidlist line, under the
// folder's next uid, keeps the message GUID guid as its G extension. So
// the message keeps its GUID while its file name is no longer that GUID.
func (s *Store) CopyRenamed(ref FolderRef, f File, base, guid string, link bool) error {
	if _, _, err := s.Sync(ref); err != nil {
		return err
	}
	ul, err := readUIDList(ref.Dir)
	if err != nil {
		return err
	}
	if ul == nil {
		return fmt.Errorf("%s has no uidlist after a sync", ref.Dir)
	}
	if ul.GUIDs == nil {
		ul.GUIDs = map[uint32]string{}
	}
	uid := ul.N
	ul.N++
	ul.UIDs[uid] = base
	if guid != base {
		ul.GUIDs[uid] = guid
	}
	dst := filepath.Join(ref.Dir, "cur", FileName(base, f.Flags))
	if link {
		err = os.Link(f.Path, dst)
	} else {
		err = copyFileAs(f, dst)
	}
	if err != nil {
		return err
	}
	return writeUIDList(ref.Dir, ul)
}

// copyFileAs copies the message file f to dst with f's mtime.
func copyFileAs(f File, dst string) error {
	b, err := os.ReadFile(f.Path)
	if err != nil {
		return err
	}
	if err := os.WriteFile(dst, b, 0o600); err != nil {
		return err
	}
	t := time.Unix(f.MTime, 0)
	return os.Chtimes(dst, t, t)
}

// waitLock waits on a held dovecot-uidlist.lock and then carries on, as
// Dovecot does after about 244 s (lab Q10).
func (s *Store) waitLock(dir string) {
	if _, err := os.Stat(filepath.Join(dir, uidlistName+".lock")); err == nil && s.M.LockWaitMS > 0 {
		time.Sleep(time.Duration(s.M.LockWaitMS) * time.Millisecond)
	}
}

// Header reads a folder's GUID and UIDVALIDITY without syncing it, as
// Dovecot finds a folder by GUID from its list index. ok is false when
// the folder has no uidlist yet.
func Header(dir string) (guid string, validity uint32, ok bool) {
	if ix, err := readIndex(dir); err == nil && ix != nil && ix.Renumbering && ix.Msgs[staleMark] == nil {
		// Stale (lab Q9): the folder still answers to the GUID status shows.
		return ix.GUID, ix.UIDValidity, true
	}
	ul, err := readUIDList(dir)
	if err != nil || ul == nil {
		return "", 0, false
	}
	return ul.G, ul.V, true
}

// Sync brings folder ref's uidlist and index up to date with its files,
// as every doveadm command that opens a folder does (lab Q8), and
// returns the folder:
//   - a file not in the uidlist gets the next uid, in name order;
//   - a uid whose file is gone is dropped (uids are never reused);
//   - a changed flag set bumps the message's modseq;
//   - the received date is the mtime when the message is first indexed,
//     and stays cached (lab Q1);
//   - uidlist lost, index kept: same UIDVALIDITY, a new GUID, and, once
//     a read has failed on the stale index, new uids for every message;
//   - uidlist and index lost: a new UIDVALIDITY and GUID, uids from 1
//     (lab Q9).
func (s *Store) Sync(ref FolderRef) (*Folder, []string, error) {
	s.waitLock(ref.Dir)
	ul, err := readUIDList(ref.Dir)
	if err != nil {
		return nil, nil, err
	}
	ix, err := readIndex(ref.Dir)
	if err != nil {
		return nil, nil, err
	}
	now := s.Now().Unix()
	newBase := func(size int64) string {
		s.M.Seq++
		s.Changed()
		return fmt.Sprintf("%d.M%dP%d.fake.example.test,S=%d", now, s.M.Seq, os.Getpid(), size)
	}
	files, warnings, err := ScanFiles(ref.Dir, newBase)
	if err != nil {
		return nil, nil, err
	}
	if ul == nil && ix != nil && len(ix.Msgs) > 0 && !ix.Renumbering {
		// Lab Q9, access 1 after the uidlist was lost: a new uidlist with
		// the old UIDVALIDITY and uidnext and a new GUID; the answers still
		// come from the index until a read fails on it.
		ul = &uidlist{V: ix.UIDValidity, N: ix.UIDNext, G: s.NewGUID(), UIDs: map[uint32]string{}}
		if err := writeUIDList(ref.Dir, ul); err != nil {
			return nil, nil, err
		}
		ix.Renumbering = true
		if err := writeIndex(ref.Dir, ix); err != nil {
			return nil, nil, err
		}
		return staleFolder(ref, ix, files), warnings, nil
	}
	if ix != nil && ix.Renumbering {
		if ul == nil {
			ul = &uidlist{V: ix.UIDValidity, N: ix.UIDNext, G: s.NewGUID(), UIDs: map[uint32]string{}}
		}
		if ix.Msgs[staleMark] == nil {
			// Still stale: no read has failed on it yet.
			return staleFolder(ref, ix, files), warnings, nil
		}
		ix = &index{GUID: ul.G, UIDValidity: ul.V, UIDNext: ul.N, ModSeq: ix.ModSeq + 1, Msgs: map[string]*Message{}}
	}
	if ul == nil {
		v := s.NewValidity()
		if ix != nil && len(ix.Msgs) == 0 {
			v = ix.UIDValidity
		}
		ul = &uidlist{V: v, N: 1, G: s.NewGUID(), UIDs: map[uint32]string{}}
		ix = nil
	}
	if ix == nil || ix.UIDValidity != ul.V {
		ix = &index{UIDValidity: ul.V, UIDNext: ul.N, ModSeq: 1, Msgs: map[string]*Message{}}
	}
	ix.GUID, ix.UIDValidity = ul.G, ul.V
	changed := false
	byBase := map[string]uint32{}
	for uid, base := range ul.UIDs {
		if _, ok := files[base]; !ok {
			delete(ul.UIDs, uid)
			delete(ul.GUIDs, uid)
			delete(ix.Msgs, key(uid))
			ix.ModSeq++
			changed = true
			continue
		}
		byBase[base] = uid
	}
	for k := range ix.Msgs {
		u, err := strconv.ParseUint(k, 10, 32)
		if err != nil || ul.UIDs[uint32(u)] == "" {
			delete(ix.Msgs, k)
			changed = true
		}
	}
	var fresh []string
	for base := range files {
		if _, ok := byBase[base]; !ok {
			fresh = append(fresh, base)
		}
	}
	sort.Strings(fresh)
	for _, base := range fresh {
		uid := ul.N
		ul.N++
		ul.UIDs[uid] = base
		byBase[base] = uid
		changed = true
	}
	for base, uid := range byBase {
		f := files[base]
		m := ix.Msgs[key(uid)]
		if m == nil {
			ix.ModSeq++
			ix.Msgs[key(uid)] = &Message{Base: base, GUID: ul.GUIDs[uid], Flags: f.Flags, Received: f.MTime, Saved: now, ModSeq: ix.ModSeq}
			changed = true
			continue
		}
		if m.Flags != f.Flags {
			ix.ModSeq++
			m.Flags, m.ModSeq = f.Flags, ix.ModSeq
			changed = true
		}
	}
	ix.UIDNext = ul.N
	if changed || !fileExists(filepath.Join(ref.Dir, uidlistName)) || !fileExists(filepath.Join(ref.Dir, indexName)) {
		if err := writeUIDList(ref.Dir, ul); err != nil {
			return nil, nil, err
		}
		if err := writeIndex(ref.Dir, ix); err != nil {
			return nil, nil, err
		}
	}
	f := folderOf(ref, ix, ul.G, false)
	for i := range f.Msgs {
		file := files[f.Msgs[i].Base]
		f.Msgs[i].Path = file.Path
		f.Msgs[i].Size, f.Msgs[i].VSize = sizes(file)
	}
	return f, warnings, nil
}

// staleMark is the index entry that records a failed read on a stale
// index; the next sync then renumbers.
const staleMark = "read-failed"

// MarkStaleRead records that a read failed on folder dir's stale index.
func MarkStaleRead(dir string) error {
	ix, err := readIndex(dir)
	if err != nil || ix == nil {
		return err
	}
	ix.Msgs[staleMark] = &Message{}
	return writeIndex(dir, ix)
}

// staleFolder answers from the index, with the sizes of the files that
// are still there.
func staleFolder(ref FolderRef, ix *index, files map[string]File) *Folder {
	f := folderOf(ref, ix, ix.GUID, true)
	for i := range f.Msgs {
		if file, ok := files[f.Msgs[i].Base]; ok {
			f.Msgs[i].Path = file.Path
			f.Msgs[i].Size, f.Msgs[i].VSize = sizes(file)
		}
	}
	return f
}

func key(uid uint32) string { return strconv.FormatUint(uint64(uid), 10) }

func fileExists(p string) bool { _, err := os.Stat(p); return err == nil }

func folderOf(ref FolderRef, ix *index, guid string, stale bool) *Folder {
	f := &Folder{Name: ref.Name, Dir: ref.Dir, GUID: guid, UIDValidity: ix.UIDValidity, UIDNext: ix.UIDNext, ModSeq: ix.ModSeq, Stale: stale}
	for k, m := range ix.Msgs {
		u, err := strconv.ParseUint(k, 10, 32)
		if err != nil {
			continue
		}
		mm := *m
		mm.UID = uint32(u)
		f.Msgs = append(f.Msgs, mm)
	}
	sort.Slice(f.Msgs, func(i, j int) bool { return f.Msgs[i].UID < f.Msgs[j].UID })
	return f
}

// Quota usage, as Dovecot's Maildir++ quota keeps it in maildirsize: a
// sum of lines "<bytes> <messages>", recalculated from the files only when
// the file is missing or on "quota recalc". Files written straight into
// the Maildir are not counted until then (I2 6).

const maildirsize = "maildirsize"

// QuotaUsage is the bytes and messages maildirsize counts in maildir md.
func (s *Store) QuotaUsage(md string, limitKiB int64) (int64, int64, error) {
	b, err := os.ReadFile(filepath.Join(md, maildirsize))
	if errors.Is(err, os.ErrNotExist) {
		if err := s.QuotaRecalc(md, limitKiB); err != nil {
			return 0, 0, err
		}
		b, err = os.ReadFile(filepath.Join(md, maildirsize))
	}
	if err != nil {
		return 0, 0, err
	}
	var bytesUsed, count int64
	for i, l := range splitLines(string(b)) {
		if i == 0 {
			continue
		}
		f := strings.Fields(l)
		if len(f) != 2 {
			continue
		}
		a, _ := strconv.ParseInt(f[0], 10, 64)
		c, _ := strconv.ParseInt(f[1], 10, 64)
		bytesUsed += a
		count += c
	}
	return bytesUsed, count, nil
}

// QuotaRecalc rewrites maildirsize from the files of every folder.
func (s *Store) QuotaRecalc(md string, limitKiB int64) error {
	folders, err := ListFolders(md, s.M.UTF8Store())
	if err != nil {
		return err
	}
	var total, count int64
	for _, f := range folders {
		files, _, err := ScanFiles(f.Dir, func(int64) string { return "" })
		if err != nil {
			return err
		}
		for _, file := range files {
			p, _ := sizes(file)
			total += p
			count++
		}
	}
	limit := int64(0)
	if limitKiB > 0 {
		limit = limitKiB * 1024
	}
	return writeAtomic(filepath.Join(md, maildirsize), []byte(fmt.Sprintf("%dS\n%d %d\n", limit, total, count)))
}

// QuotaAdd appends a change to maildirsize, as an expunge or a save does.
func (s *Store) QuotaAdd(md string, limitKiB int64, bytesDelta, countDelta int64) error {
	if _, _, err := s.QuotaUsage(md, limitKiB); err != nil {
		return err
	}
	f, err := os.OpenFile(filepath.Join(md, maildirsize), os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	_, err = fmt.Fprintf(f, "%d %d\n", bytesDelta, countDelta)
	return err
}
