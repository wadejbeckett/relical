package testutil

import (
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
)

// Dovecot is a stateful fake Dovecot over real Maildirs in the test's
// temporary directory (plan 9.1): its doveadm keeps uidlists, flags,
// modseqs and quota, and an expunge removes real files. The methods below
// act on the Maildirs as a mail client or the MTA would (deliver, flag,
// move, delete), outside doveadm, so that the next doveadm call sees the
// change the way Dovecot does.
type Dovecot struct {
	t testing.TB
	// Root holds model.json and calls.jsonl.
	Root string
	// Bin is the fake doveadm; PathDir holds doveadm and dovecot, for a
	// script that finds them on PATH.
	Bin, PathDir string
	mail         string
}

// Mail is one message to deliver.
type Mail struct {
	Body     string
	Received time.Time // the file's mtime: Dovecot's received date (lab Q1)
	Flags    string    // Maildir flag letters, e.g. "S", "FS"
	Base     string    // the base file name (the message GUID); made up when empty
	New      bool      // into new/ rather than cur/
}

// NewDovecot is a fake Dovecot of version "2.3" or "2.4".
func NewDovecot(t testing.TB, version string) *Dovecot {
	t.Helper()
	bin := fakeBin(t, "doveadm")
	root := t.TempDir()
	if err := dovecotmodel.Init(filepath.Join(root, "model"), version); err != nil {
		t.Fatal(err)
	}
	d := &Dovecot{t: t, Root: filepath.Join(root, "model"), Bin: bin, PathDir: filepath.Dir(bin), mail: filepath.Join(root, "mail")}
	return d
}

// Env is the environment the fake needs; put it into the doveadm client's Env.
func (d *Dovecot) Env() map[string]string {
	return map[string]string{"FAKEDOVECOT_ROOT": d.Root}
}

func (d *Dovecot) edit(fn func(s *dovecotmodel.Store)) {
	d.t.Helper()
	s, err := dovecotmodel.Open(d.Root)
	if err != nil {
		d.t.Fatal(err)
	}
	fn(s)
	s.Changed()
	if err := s.Close(); err != nil {
		d.t.Fatal(err)
	}
}

// AddUser adds a mailbox with an empty INBOX and returns its Maildir.
// quotaKiB is its STORAGE limit, -1 for none.
func (d *Dovecot) AddUser(login string, quotaKiB int64) string {
	d.t.Helper()
	local, domain, ok := strings.Cut(login, "@")
	if !ok {
		d.t.Fatalf("login %q has no domain", login)
	}
	md := filepath.Join(d.mail, domain, local, "Maildir")
	d.edit(func(s *dovecotmodel.Store) {
		if err := s.CreateFolderDir(md); err != nil {
			d.t.Fatal(err)
		}
		os.Remove(filepath.Join(md, "maildirfolder")) // the root is no Maildir++ subfolder
		s.M.Users[login] = &dovecotmodel.User{Maildir: md, QuotaKiB: quotaKiB}
	})
	return md
}

// SetUser changes a user's record (quota, quota plugin).
func (d *Dovecot) SetUser(login string, fn func(u *dovecotmodel.User)) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) {
		u, ok := s.M.Users[login]
		if !ok {
			d.t.Fatalf("no user %s", login)
		}
		fn(u)
	})
}

// RemoveUser removes the user from the userdb (doveadm then exits 67),
// leaving the Maildir.
func (d *Dovecot) RemoveUser(login string) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { delete(s.M.Users, login) })
}

func (d *Dovecot) model() *dovecotmodel.Model {
	d.t.Helper()
	s, err := dovecotmodel.Open(d.Root)
	if err != nil {
		d.t.Fatal(err)
	}
	defer s.Close()
	return s.M
}

// Maildir is the user's Maildir.
func (d *Dovecot) Maildir(login string) string {
	d.t.Helper()
	u, ok := d.model().Users[login]
	if !ok {
		d.t.Fatalf("no user %s", login)
	}
	return u.Maildir
}

// Dir is the directory of folder ("INBOX", "INBOX.Sent") in the store's
// encoding.
func (d *Dovecot) Dir(login, folder string) string {
	d.t.Helper()
	dir, ok := dovecotmodel.FolderDir(d.Maildir(login), folder, d.model().UTF8Store())
	if !ok {
		d.t.Fatalf("folder %q is outside the INBOX. namespace", folder)
	}
	return dir
}

// CreateFolder makes a folder with a new GUID and UIDVALIDITY, as
// "doveadm mailbox create" or a mail client does.
func (d *Dovecot) CreateFolder(login, folder string) {
	d.t.Helper()
	dir := d.Dir(login, folder)
	d.edit(func(s *dovecotmodel.Store) {
		if err := s.CreateFolderDir(dir); err != nil {
			d.t.Fatal(err)
		}
	})
}

// Deliver writes a message into folder (made when missing) and returns
// its base name, the GUID Dovecot will give it.
func (d *Dovecot) Deliver(login, folder string, m Mail) string {
	d.t.Helper()
	dir := d.Dir(login, folder)
	if _, err := os.Stat(filepath.Join(dir, "cur")); err != nil {
		d.CreateFolder(login, folder)
	}
	if m.Received.IsZero() {
		m.Received = time.Now()
	}
	if m.Base == "" {
		d.edit(func(s *dovecotmodel.Store) {
			s.M.Seq++
			m.Base = fmt.Sprintf("%d.M%dP1.fake.example.test,S=%d", m.Received.Unix(), s.M.Seq, len(m.Body))
		})
	}
	p := filepath.Join(dir, "cur", dovecotmodel.FileName(m.Base, m.Flags))
	if m.New {
		p = filepath.Join(dir, "new", m.Base)
		if m.Flags != "" {
			p = filepath.Join(dir, "new", dovecotmodel.FileName(m.Base, m.Flags))
		}
	}
	if err := os.WriteFile(p, []byte(m.Body), 0o600); err != nil {
		d.t.Fatal(err)
	}
	if err := os.Chtimes(p, m.Received, m.Received); err != nil {
		d.t.Fatal(err)
	}
	return m.Base
}

// File is the file of the message with base in folder, and false when there is none.
func (d *Dovecot) File(login, folder, base string) (dovecotmodel.File, bool) {
	d.t.Helper()
	for _, f := range d.Files(login, folder) {
		if f.Base == base {
			return f, true
		}
	}
	return dovecotmodel.File{}, false
}

func (d *Dovecot) mustFile(login, folder, base string) dovecotmodel.File {
	d.t.Helper()
	f, ok := d.File(login, folder, base)
	if !ok {
		d.t.Fatalf("no message %s in %s of %s", base, folder, login)
	}
	return f
}

// Files lists the message files of folder on disk, by base name, as they
// are, without doveadm.
func (d *Dovecot) Files(login, folder string) []dovecotmodel.File {
	d.t.Helper()
	files, _, err := dovecotmodel.ScanFiles(d.Dir(login, folder), func(int64) string {
		d.t.Fatalf("%s of %s holds two files of one message", folder, login)
		return ""
	})
	if err != nil {
		d.t.Fatal(err)
	}
	out := make([]dovecotmodel.File, 0, len(files))
	for _, f := range files {
		out = append(out, f)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Base < out[j].Base })
	return out
}

// Bases lists the base names (message GUIDs) in folder on disk.
func (d *Dovecot) Bases(login, folder string) []string {
	d.t.Helper()
	var out []string
	for _, f := range d.Files(login, folder) {
		out = append(out, f.Base)
	}
	return out
}

// SetFlags renames the message's file to carry flags, as a client's flag
// change does (the GUID and uid stay, lab Q1).
func (d *Dovecot) SetFlags(login, folder, base, flags string) {
	d.t.Helper()
	f := d.mustFile(login, folder, base)
	if err := os.Rename(f.Path, filepath.Join(filepath.Dir(f.Path), dovecotmodel.FileName(base, flags))); err != nil {
		d.t.Fatal(err)
	}
}

// SetReceived changes the message's received date (date.received), as
// an index rebuilt from the files or a client's APPEND with a date can.
func (d *Dovecot) SetReceived(login, folder, base string, at time.Time) {
	d.t.Helper()
	if err := dovecotmodel.SetReceived(d.Dir(login, folder), base, at.Unix()); err != nil {
		d.t.Fatal(err)
	}
}

// Delete removes the message, as a client's expunge does.
func (d *Dovecot) Delete(login, folder, base string) {
	d.t.Helper()
	if err := os.Remove(d.mustFile(login, folder, base).Path); err != nil {
		d.t.Fatal(err)
	}
}

// Copy copies the message into folder to as Dovecot 2.3 does (task C18):
// a hard link under a new base, with the message's GUID kept as the G
// extension of its new uidlist line, so the same GUID under a new uid and
// a file name that is not the GUID. It returns the new base.
func (d *Dovecot) Copy(login, from, to, base string) string {
	d.t.Helper()
	f := d.mustFile(login, from, base)
	guid, err := dovecotmodel.GUIDOf(d.Dir(login, from), base)
	if err != nil {
		d.t.Fatal(err)
	}
	dir := d.Dir(login, to)
	if _, err := os.Stat(filepath.Join(dir, "cur")); err != nil {
		d.CreateFolder(login, to)
	}
	var nb string
	d.edit(func(s *dovecotmodel.Store) {
		s.M.Seq++
		nb = fmt.Sprintf("%d.M%dP1.copy.example.test,S=%d", f.MTime, s.M.Seq, f.Size)
		if err := s.CopyRenamed(dovecotmodel.FolderRef{Name: to, Dir: dir}, f, nb, guid, true); err != nil {
			d.t.Fatal(err)
		}
	})
	return nb
}

// Move moves the message into folder to, keeping its GUID under a new
// file name (Copy), and returns the new base.
func (d *Dovecot) Move(login, from, to, base string) string {
	d.t.Helper()
	nb := d.Copy(login, from, to, base)
	d.Delete(login, from, base)
	return nb
}

// RenameFolder renames folder and the folders below it; the GUID and
// UIDVALIDITY move with them (lab Q9).
func (d *Dovecot) RenameFolder(login, from, to string) {
	d.t.Helper()
	md := d.Maildir(login)
	refs, err := dovecotmodel.ListFolders(md, d.model().UTF8Store())
	if err != nil {
		d.t.Fatal(err)
	}
	for _, r := range refs {
		if r.Name != from && !strings.HasPrefix(r.Name, from+".") {
			continue
		}
		if err := os.Rename(r.Dir, d.Dir(login, to+strings.TrimPrefix(r.Name, from))); err != nil {
			d.t.Fatal(err)
		}
	}
}

// DeleteFolder removes folder and the folders below it.
func (d *Dovecot) DeleteFolder(login, folder string) {
	d.t.Helper()
	refs, err := dovecotmodel.ListFolders(d.Maildir(login), d.model().UTF8Store())
	if err != nil {
		d.t.Fatal(err)
	}
	for _, r := range refs {
		if r.Name == folder || strings.HasPrefix(r.Name, folder+".") {
			if err := os.RemoveAll(r.Dir); err != nil {
				d.t.Fatal(err)
			}
		}
	}
}

// LoseUIDList removes the folder's dovecot-uidlist (lab Q9).
func (d *Dovecot) LoseUIDList(login, folder string) {
	d.t.Helper()
	if err := os.Remove(filepath.Join(d.Dir(login, folder), "dovecot-uidlist")); err != nil {
		d.t.Fatal(err)
	}
}

// LoseIndex removes the folder's dovecot.index* (lab Q9).
func (d *Dovecot) LoseIndex(login, folder string) {
	d.t.Helper()
	matches, _ := filepath.Glob(filepath.Join(d.Dir(login, folder), "dovecot.index*"))
	for _, m := range matches {
		if err := os.Remove(m); err != nil {
			d.t.Fatal(err)
		}
	}
}

// FolderGUID is the folder's mailbox GUID from its uidlist.
func (d *Dovecot) FolderGUID(login, folder string) string {
	d.t.Helper()
	g, _, ok := dovecotmodel.Header(d.Dir(login, folder))
	if !ok {
		d.t.Fatalf("%s of %s has no uidlist", folder, login)
	}
	return g
}

// Fault adds a fault (see dovecotmodel.Fault).
func (d *Dovecot) Fault(f dovecotmodel.Fault) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { s.M.Faults = append(s.M.Faults, f) })
}

// ConfigAnswer sets the answer of "config -h mailbox_list_utf8".
func (d *Dovecot) ConfigAnswer(answer string) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { s.M.ConfigAnswer = &answer })
}

// ConfigFails makes "doveadm config" exit with code.
func (d *Dovecot) ConfigFails(code int) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { s.M.ConfigExit = code })
}

// SetNow fixes the fake's clock (relative search dates, new UIDVALIDITY).
func (d *Dovecot) SetNow(now time.Time) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { s.M.Now = now.Unix() })
}

// SetLockWait sets how long a call waits on a held dovecot-uidlist.lock.
func (d *Dovecot) SetLockWait(wait time.Duration) {
	d.t.Helper()
	d.edit(func(s *dovecotmodel.Store) { s.M.LockWaitMS = int(wait / time.Millisecond) })
}

// Calls are the argument vectors doveadm was called with, in order.
func (d *Dovecot) Calls() [][]string {
	d.t.Helper()
	calls, err := dovecotmodel.ReadCalls(d.Root)
	if err != nil {
		d.t.Fatal(err)
	}
	out := make([][]string, len(calls))
	for i, c := range calls {
		out[i] = c.Argv
	}
	return out
}

// CallsTo counts the calls whose command is cmd ("expunge", "mailbox status").
func (d *Dovecot) CallsTo(cmd string) int {
	d.t.Helper()
	n := 0
	for _, argv := range d.Calls() {
		if CommandOf(argv) == cmd {
			n++
		}
	}
	return n
}

// CommandOf is the doveadm command of an argument vector: "fetch",
// "mailbox status", "quota get", after any "-f FORMAT".
func CommandOf(argv []string) string {
	for len(argv) >= 2 && argv[0] == "-f" {
		argv = argv[2:]
	}
	if len(argv) == 0 {
		return ""
	}
	if (argv[0] == "mailbox" || argv[0] == "quota") && len(argv) > 1 {
		return argv[0] + " " + argv[1]
	}
	return argv[0]
}
