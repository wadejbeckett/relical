package escrow

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strings"
	"testing"
	"time"

	"filippo.io/age"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

const (
	serverID = "host.example.test"
	aid      = "a0123456789abcdef"
)

// marker is in every key file, so a search for it finds plaintext.
const marker = "PLAINTEXT-KEY-MATERIAL"

// keyFiles are the files of the test's keys directory, relative to it.
var keyFiles = map[string]string{
	"example.test.key":                               marker + "-backup-key\n",
	"example.test.id":                                "17\n",
	"_server.key":                                    marker + "-server-key\n",
	"archive/" + aid + ".key":                        marker + "-archive-key\n",
	"archive/" + aid + ".owner":                      `{"format":"relical-archive-owner","version":1,"aid":"` + aid + `"}` + "\n",
	"archive/.purged/a1111111111111111.20261001.key": marker + "-purged-key\n",
}

// fixed is the clock of the tests.
var fixed = time.Date(2026, 11, 6, 5, 30, 12, 0, time.UTC)

type setup struct {
	o        Options
	ids      []*age.X25519Identity
	idFiles  []string
	root     string
	fake     *testutil.FakeSftp
	localDir string // the local transport's escrow directory
}

func writeKeys(t *testing.T, dir string) {
	t.Helper()
	for rel, body := range keyFiles {
		p := filepath.Join(dir, rel)
		if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
	}
}

// newSetup is a server with two recipients and a local destination below
// the test's directory; sftp switches it to the Storage Box over the fake
// sftp.
func newSetup(t *testing.T, sftp bool) *setup {
	t.Helper()
	s := &setup{root: testutil.PlainTempDir(t)}
	keys := filepath.Join(s.root, "keys")
	state := filepath.Join(s.root, "state")
	if err := os.Mkdir(keys, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(state, 0o711); err != nil {
		t.Fatal(err)
	}
	writeKeys(t, keys)
	var recipients []string
	for i := 0; i < 2; i++ {
		id, err := age.GenerateX25519Identity()
		if err != nil {
			t.Fatal(err)
		}
		s.ids = append(s.ids, id)
		recipients = append(recipients, id.Recipient().String())
		f := filepath.Join(s.root, "identity"+string(rune('0'+i))+".txt")
		var b bytes.Buffer
		if err := writeIdentity(&b, fixed, id); err != nil {
			t.Fatal(err)
		}
		os.WriteFile(f, b.Bytes(), 0o600)
		s.idFiles = append(s.idFiles, f)
	}
	base := filepath.Join(s.root, "dest", "relical")
	os.MkdirAll(base, 0o700)
	dest := config.Destination{Repository: base + "/{subscription}", ArchiveRepository: base + "/_archive/{archive}"}
	if sftp {
		s.fake = testutil.NewFakeSftp(t)
		os.Mkdir(filepath.Join(s.fake.Root, "relical"), 0o700)
		dest = config.Destination{
			Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
			ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
			SftpArgs:          "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o BatchMode=yes",
		}
	}
	target, err := destination.Build(dest, destination.RoleEscrow, serverID)
	if err != nil {
		t.Fatal(err)
	}
	s.localDir = target.Transport.Dir
	if sftp {
		s.localDir = filepath.Join(s.fake.Root, target.Transport.Dir)
	}
	cfg := &config.Config{
		ServerID: serverID, KeysDir: keys, StateDir: state,
		Escrow: config.Escrow{Recipients: recipients, KeepDaily: 30, KeepMonthly: 12},
	}
	s.o = OptionsFrom(cfg, target, "0.3.0-test")
	s.o.Now = func() time.Time { return fixed }
	if sftp {
		s.o.Runner = sftpbatch.Runner{Bin: s.fake.Bin, Env: s.fake.Env}
	}
	return s
}

func bundleName(at time.Time) string {
	return "relical-keys-" + serverID + "-" + at.UTC().Format("20060102T150405Z") + ".tar.age"
}

func remoteNames(t *testing.T, dir string) []string {
	t.Helper()
	es, err := os.ReadDir(dir)
	if err != nil {
		t.Fatal(err)
	}
	var n []string
	for _, e := range es {
		n = append(n, e.Name())
	}
	sort.Strings(n)
	return n
}

func sum(s string) string {
	h := sha256.Sum256([]byte(s))
	return hex.EncodeToString(h[:])
}

// The bundle decrypts with each recipient's identity, through Decrypt
// and through plain age and tar (the restore procedure's other route),
// and holds every key file under keys/ after MANIFEST.json.
func TestBundleDecryptsWithEachRecipient(t *testing.T) {
	s := newSetup(t, false)
	res := Run(context.Background(), s.o)
	if !res.OK {
		t.Fatalf("%+v", res)
	}
	if res.Subscription != "_server" || res.Unit != "escrow" || res.Action != "escrow" || !res.Time.Equal(fixed) {
		t.Errorf("result %+v", res)
	}
	bundle := filepath.Join(s.localDir, bundleName(fixed))
	wantNote := bundle + ", 6 files, 2 recipients, verified; rotated 0"
	if res.Note != wantNote {
		t.Errorf("note %q, want %q", res.Note, wantNote)
	}
	fi, err := os.Stat(bundle)
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("bundle %v %v", fi, err)
	}
	raw, _ := os.ReadFile(bundle)
	if bytes.Contains(raw, []byte(marker)) {
		t.Fatal("the bundle holds key material in the clear")
	}

	for i, idFile := range s.idFiles {
		out := filepath.Join(s.root, "restore"+string(rune('0'+i)))
		got, err := Decrypt(idFile, bundle, out)
		if err != nil {
			t.Fatalf("identity %d: %v", i, err)
		}
		if got.Files != len(keyFiles) || got.ServerID != serverID || got.Created != "2026-11-06T05:30:12Z" || got.Relical != "0.3.0-test" {
			t.Errorf("identity %d: %+v", i, got)
		}
		for rel, body := range keyFiles {
			p := filepath.Join(out, "keys", rel)
			b, err := os.ReadFile(p)
			if err != nil || string(b) != body {
				t.Errorf("identity %d: %s = %q %v", i, rel, b, err)
			}
			if fi, err := os.Stat(p); err == nil && fi.Mode().Perm() != 0o600 {
				t.Errorf("%s mode %o", p, fi.Mode().Perm())
			}
		}
		if fi, err := os.Stat(filepath.Join(out, "keys", "archive")); err != nil || fi.Mode().Perm() != 0o700 {
			t.Errorf("keys/archive: %v %v", fi, err)
		}
	}

	// age -d -i key.txt bundle | tar -x: the first entry is MANIFEST.json.
	r, err := age.Decrypt(bytes.NewReader(raw), s.ids[1])
	if err != nil {
		t.Fatal(err)
	}
	tr := tar.NewReader(r)
	h, err := tr.Next()
	if err != nil || h.Name != "MANIFEST.json" {
		t.Fatalf("first entry %+v %v", h, err)
	}
	var m Manifest
	dec := json.NewDecoder(tr)
	dec.DisallowUnknownFields()
	if err := dec.Decode(&m); err != nil {
		t.Fatal(err)
	}
	if m.Format != "relical-escrow" || m.Version != 1 || m.ServerID != serverID || m.Created != "2026-11-06T05:30:12Z" ||
		!reflect.DeepEqual(m.Recipients, s.o.Recipients) || len(m.Files) != len(keyFiles) {
		t.Errorf("manifest %+v", m)
	}
	for _, f := range m.Files {
		body, ok := keyFiles[strings.TrimPrefix(f.Path, "keys/")]
		if !ok || f.SHA256 != sum(body) || f.Size != int64(len(body)) || f.Mode != "0600" {
			t.Errorf("manifest file %+v", f)
		}
	}
	// A third identity cannot open it.
	other, _ := age.GenerateX25519Identity()
	if _, err := age.Decrypt(bytes.NewReader(raw), other); err == nil {
		t.Error("an identity that is not a recipient decrypted the bundle")
	}
}

// escrow.json records the verified bundle and the hash of every key file,
// which removal checks (5.3 R0.3).
func TestRecordAfterVerifiedUpload(t *testing.T) {
	s := newSetup(t, false)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	rec, ok, err := ReadRecord(s.o.StateDir)
	if err != nil || !ok {
		t.Fatalf("%v %v", ok, err)
	}
	if rec.Name != bundleName(fixed) || rec.Time != "2026-11-06T05:30:12Z" || !reflect.DeepEqual(rec.Recipients, s.o.Recipients) {
		t.Errorf("record %+v", rec)
	}
	want := map[string]string{}
	for rel, body := range keyFiles {
		want[rel] = sum(body)
	}
	if !reflect.DeepEqual(rec.Files, want) {
		t.Errorf("files %v, want %v", rec.Files, want)
	}
	if !rec.Holds("archive/"+aid+".key", sum(keyFiles["archive/"+aid+".key"])) {
		t.Error("Holds refused the escrowed archive key")
	}
	if rec.Holds("archive/"+aid+".key", sum("another key")) || rec.Holds("archive/a2222222222222222.key", sum(keyFiles["archive/"+aid+".key"])) {
		t.Error("Holds accepted a key that was not escrowed")
	}
	fi, _ := os.Stat(filepath.Join(s.o.StateDir, "escrow.json"))
	if fi == nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("escrow.json: %v", fi)
	}
	b, _ := os.ReadFile(filepath.Join(s.o.StateDir, "escrow.json"))
	if bytes.Contains(b, []byte(marker)) {
		t.Error("escrow.json holds key material")
	}
	if names := remoteNames(t, filepath.Join(s.o.StateDir, "tmp")); len(names) != 0 {
		t.Errorf("left in tmp: %q", names)
	}
}

// Over sftp: one batch uploads under .part- and renames, a second reads
// the bundle back and lists the directory; only the encrypted stream is
// ever in tmp, and no file there holds plaintext at any time.
func TestSFTPRunBatchesAndNoPlaintextInTmp(t *testing.T) {
	s := newSetup(t, true)
	tmp := filepath.Join(s.o.StateDir, "tmp")
	s.fake.Env["FAKE_SFTP_WATCH"] = tmp
	s.fake.Env["FAKE_SFTP_PLAIN"] = marker
	// An older bundle beyond keep_daily 1 and in this month (so not the
	// month's first): rotated.
	s.o.KeepDaily = 1
	os.MkdirAll(s.localDir, 0o700)
	old := bundleName(fixed.Add(-48 * time.Hour))
	first := bundleName(time.Date(2026, 11, 1, 0, 0, 0, 0, time.UTC))
	for _, n := range []string{old, first} {
		os.WriteFile(filepath.Join(s.localDir, n), []byte("x"), 0o600)
	}

	res := Run(context.Background(), s.o)
	if !res.OK {
		t.Fatalf("%+v\n%s", res, s.fake.Read("batch"))
	}
	name := bundleName(fixed)
	dir := "relical/_escrow/" + serverID
	if want := dir + "/" + name + ", 6 files, 2 recipients, verified; rotated 1"; res.Note != want {
		t.Errorf("note %q, want %q", res.Note, want)
	}
	local := filepath.Join(tmp, name)
	want := []string{
		"-mkdir relical/_escrow\n-mkdir " + dir + "\nput " + local + " " + dir + "/.part-" + name + "\nrename " + dir + "/.part-" + name + " " + dir + "/" + name + "\n",
		"get " + dir + "/" + name + " " + local + ".verify\nls -1a " + dir + "\n",
		"rm " + dir + "/" + old + "\n",
	}
	if got := s.fake.Batches(); !reflect.DeepEqual(got, want) {
		t.Errorf("batches:\n%q\nwant\n%q", got, want)
	}
	for i, argv := range s.fake.Argvs() {
		if len(argv) < 4 || argv[0] != "-F" || argv[1] != "/dev/null" || argv[2] != "-b" || argv[3] != "-" {
			t.Errorf("run %d argv %q", i, argv)
		}
	}
	if p := s.fake.Read("plain"); p != "" {
		t.Errorf("plaintext in tmp during the run:\n%s", p)
	}
	watch := s.fake.Read("watch")
	if !strings.Contains(watch, name+" age-encryption.org/v1\n") {
		t.Errorf("the encrypted bundle was not in tmp at upload:\n%s", watch)
	}
	for _, l := range strings.Split(strings.TrimSpace(watch), "\n") {
		if !strings.HasSuffix(l, " age-encryption.org/v1") {
			t.Errorf("a file in tmp that is not an age file: %q", l)
		}
	}
	if got := remoteNames(t, s.localDir); !reflect.DeepEqual(got, []string{first, name}) {
		t.Errorf("remote %q", got)
	}
	if names := remoteNames(t, tmp); len(names) != 0 {
		t.Errorf("left in tmp: %q", names)
	}
}

// A bundle that does not read back byte for byte fails the run: no
// escrow.json, no rotation.
func TestReadBackMismatchFails(t *testing.T) {
	s := newSetup(t, true)
	s.fake.Env["FAKE_SFTP_CORRUPT_GET"] = "1"
	s.o.KeepDaily = 1
	os.MkdirAll(s.localDir, 0o700)
	old := bundleName(fixed.Add(-48 * time.Hour))
	os.WriteFile(filepath.Join(s.localDir, old), []byte("x"), 0o600)
	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "does not match") {
		t.Fatalf("%+v", res)
	}
	if _, ok, _ := ReadRecord(s.o.StateDir); ok {
		t.Error("escrow.json written for an unverified bundle")
	}
	if _, err := os.Stat(filepath.Join(s.localDir, old)); err != nil {
		t.Error("rotation ran after a failed verification")
	}
	if len(s.fake.Batches()) != 2 {
		t.Errorf("batches %q", s.fake.Batches())
	}
	if names := remoteNames(t, filepath.Join(s.o.StateDir, "tmp")); len(names) != 0 {
		t.Errorf("left in tmp: %q", names)
	}
}

func TestUploadFailureFails(t *testing.T) {
	s := newSetup(t, true)
	s.fake.Env["FAKE_SFTP_FAIL"] = "put"
	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "put") {
		t.Fatalf("%+v", res)
	}
	if _, ok, _ := ReadRecord(s.o.StateDir); ok {
		t.Error("escrow.json written after a failed upload")
	}
}

// The keep set: the newest keep_daily bundles, the first bundle of each
// of the last keep_monthly months, always the one just uploaded; .part-
// files older than a day; nothing that does not match the exact pattern.
func TestRotationSet(t *testing.T) {
	now := time.Date(2026, 11, 6, 5, 0, 0, 0, time.UTC)
	n := func(y int, m time.Month, d, h int) string {
		return bundleName(time.Date(y, m, d, h, 0, 0, 0, time.UTC))
	}
	names := []string{
		n(2026, 11, 6, 5), // just uploaded
		n(2026, 11, 5, 5),
		n(2026, 11, 4, 5),
		n(2026, 11, 1, 5), // first of November
		n(2026, 10, 3, 5), // first of October
		n(2026, 10, 9, 5),
		n(2026, 9, 2, 5),             // first of September
		n(2026, 8, 15, 5),            // first of August, beyond keep_monthly 3
		n(2025, 11, 1, 5),            // a year ago
		".part-" + n(2026, 11, 6, 4), // under a day old
		".part-" + n(2026, 11, 4, 5), // older than a day
		"relical-keys-other.example.test-20261001T000000Z.tar.age",
		"relical-keys-" + serverID + "-20261001T000000Z.tar.age.bak",
		"notes.txt",
		".part-notes",
	}
	got := rotation(names, serverID, n(2026, 11, 6, 5), now, 2, 3)
	sort.Strings(got)
	want := []string{
		".part-" + n(2026, 11, 4, 5),
		n(2025, 11, 1, 5),
		n(2026, 10, 9, 5),
		n(2026, 11, 4, 5),
		n(2026, 8, 15, 5),
	}
	sort.Strings(want)
	if !reflect.DeepEqual(got, want) {
		t.Errorf("removed\n%q\nwant\n%q", got, want)
	}
	// keep_daily 1 and keep_monthly 0 still keep the bundle just
	// uploaded, even when the clock makes another look newer.
	if got := rotation([]string{n(2026, 11, 6, 5), n(2026, 12, 1, 0)}, serverID, n(2026, 11, 6, 5), now, 1, 0); len(got) != 0 {
		t.Errorf("removed %q", got)
	}
	if got := rotation([]string{n(2026, 11, 6, 5), n(2026, 11, 5, 0)}, serverID, n(2026, 11, 6, 5), now, 1, 0); !reflect.DeepEqual(got, []string{n(2026, 11, 5, 0)}) {
		t.Errorf("removed %q", got)
	}
}

// A bundle whose files and recipients equal the last verified one is not
// uploaded again until 7 days have passed; a changed key or recipient is
// uploaded at once.
func TestUnchangedBundleIsNotUploadedAgainForSevenDays(t *testing.T) {
	s := newSetup(t, false)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	later := fixed.Add(6 * 24 * time.Hour)
	s.o.Now = func() time.Time { return later }
	res := Run(context.Background(), s.o)
	if !res.OK || !strings.Contains(res.Note, "unchanged since "+bundleName(fixed)) {
		t.Errorf("%+v", res)
	}
	if got := remoteNames(t, s.localDir); len(got) != 1 {
		t.Errorf("uploaded again: %q", got)
	}

	// A recipient added.
	id, _ := age.GenerateX25519Identity()
	s.o.Recipients = append(append([]string{}, s.o.Recipients...), id.Recipient().String())
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "3 recipients, verified") {
		t.Errorf("new recipient: %+v", res)
	}
	// A new key.
	later = later.Add(time.Hour)
	os.WriteFile(filepath.Join(s.o.KeysDir, "archive", "a3333333333333333.key"), []byte(marker+"-new\n"), 0o600)
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "7 files") {
		t.Errorf("new key: %+v", res)
	}
	// Seven days after the last verified upload, the same bundle again.
	later = later.Add(7 * 24 * time.Hour)
	if res := Run(context.Background(), s.o); !res.OK || !strings.Contains(res.Note, "verified") || strings.Contains(res.Note, "unchanged") {
		t.Errorf("after 7 days: %+v", res)
	}
	if got := remoteNames(t, s.localDir); len(got) != 4 {
		t.Errorf("bundles %q", got)
	}
}

func TestNotConfigured(t *testing.T) {
	s := newSetup(t, false)
	s.o.Recipients = nil
	res := Run(context.Background(), s.o)
	if res.OK || res.Error != "key escrow is not configured" || res.Subscription != "_server" || res.Unit != "escrow" {
		t.Errorf("%+v", res)
	}
	if _, err := os.Stat(s.localDir); err == nil {
		t.Error("something was uploaded")
	}
}

// A dry run uploads nothing, writes no temporary file and no record.
func TestDryRun(t *testing.T) {
	s := newSetup(t, true)
	s.o.DryRun = true
	res := Run(context.Background(), s.o)
	if !res.OK || !strings.Contains(res.Note, "dry run") || !strings.Contains(res.Note, "relical/_escrow/"+serverID+"/"+bundleName(fixed)) || !strings.Contains(res.Note, "6 files") {
		t.Errorf("%+v", res)
	}
	if s.fake.Read("argv") != "" {
		t.Error("sftp ran in a dry run")
	}
	if _, ok, _ := ReadRecord(s.o.StateDir); ok {
		t.Error("escrow.json written by a dry run")
	}
	if es, _ := os.ReadDir(filepath.Join(s.o.StateDir, "tmp")); len(es) != 0 {
		t.Error("a temporary file was written by a dry run")
	}
}

// A symbolic link or other non-regular file in the keys directory fails
// the run: nothing is escrowed through it.
func TestNonRegularKeyFileFails(t *testing.T) {
	s := newSetup(t, false)
	os.Symlink("/etc/passwd", filepath.Join(s.o.KeysDir, "archive", "a4444444444444444.key"))
	res := Run(context.Background(), s.o)
	if res.OK || !strings.Contains(res.Error, "a4444444444444444.key is not a regular file or a directory") {
		t.Errorf("%+v", res)
	}
	if _, err := os.Stat(s.localDir); err == nil {
		if names := remoteNames(t, s.localDir); len(names) != 0 {
			t.Errorf("uploaded %q", names)
		}
	}
}

// Leftover temporary bundles of a killed run are removed; nothing else
// in tmp is touched.
func TestStaleTemporaryBundlesAreRemoved(t *testing.T) {
	s := newSetup(t, false)
	tmp := filepath.Join(s.o.StateDir, "tmp")
	os.MkdirAll(tmp, 0o700)
	stale := filepath.Join(tmp, bundleName(fixed.Add(-time.Hour)))
	os.WriteFile(stale, []byte("x"), 0o600)
	os.WriteFile(stale+".verify", []byte("x"), 0o600)
	other := filepath.Join(tmp, "restic-123")
	os.WriteFile(other, []byte("x"), 0o600)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	if got := remoteNames(t, tmp); !reflect.DeepEqual(got, []string{"restic-123"}) {
		t.Errorf("tmp %q", got)
	}
}

// Keygen prints what age-keygen prints, and the identity it prints
// decrypts what is encrypted to the public key it prints.
func TestKeygenFormat(t *testing.T) {
	var b bytes.Buffer
	if err := Keygen(&b, fixed); err != nil {
		t.Fatal(err)
	}
	lines := strings.Split(strings.TrimSuffix(b.String(), "\n"), "\n")
	pattern := []*regexp.Regexp{
		regexp.MustCompile(`^# created: 2026-11-06T05:30:12Z$`),
		regexp.MustCompile(`^# public key: age1[02-9ac-hj-np-z]{58}$`),
		regexp.MustCompile(`^AGE-SECRET-KEY-1[02-9AC-HJ-NP-Z]{58}$`),
	}
	if len(lines) != 3 {
		t.Fatalf("%q", lines)
	}
	for i, re := range pattern {
		if !re.MatchString(lines[i]) {
			t.Errorf("line %d %q", i+1, lines[i])
		}
	}
	ids, err := age.ParseIdentities(strings.NewReader(b.String()))
	if err != nil || len(ids) != 1 {
		t.Fatalf("%v %v", ids, err)
	}
	if got := ids[0].(*age.X25519Identity).Recipient().String(); "# public key: "+got != lines[1] {
		t.Errorf("public key line %q, identity's %q", lines[1], got)
	}
	var again bytes.Buffer
	Keygen(&again, fixed)
	if again.String() == b.String() {
		t.Error("two runs printed the same identity")
	}
}

// writeTestBundle encrypts a tar of entries to id: a hand-made bundle for
// the decrypt tests.
type entry struct {
	name, body string
	typ        byte
}

func writeTestBundle(t *testing.T, path string, id *age.X25519Identity, entries []entry) {
	t.Helper()
	f, err := os.Create(path)
	if err != nil {
		t.Fatal(err)
	}
	w, err := age.Encrypt(f, id.Recipient())
	if err != nil {
		t.Fatal(err)
	}
	tw := tar.NewWriter(w)
	for _, e := range entries {
		typ := e.typ
		if typ == 0 {
			typ = tar.TypeReg
		}
		h := &tar.Header{Name: e.name, Typeflag: typ, Mode: 0o600, Size: int64(len(e.body))}
		if typ == tar.TypeDir {
			h.Mode, h.Size = 0o700, 0
		}
		if typ == tar.TypeSymlink {
			h.Linkname, h.Size = "/etc/passwd", 0
		}
		if err := tw.WriteHeader(h); err != nil {
			t.Fatal(err)
		}
		if typ == tar.TypeReg {
			tw.Write([]byte(e.body))
		}
	}
	tw.Close()
	w.Close()
	f.Close()
}

func manifestFor(files map[string]string) string {
	m := Manifest{Format: "relical-escrow", Version: 1, ServerID: serverID, Created: "2026-11-06T05:30:12Z", Relical: "0.3.0", Recipients: []string{}}
	var names []string
	for n := range files {
		names = append(names, n)
	}
	sort.Strings(names)
	for _, n := range names {
		m.Files = append(m.Files, ManifestFile{Path: n, Size: int64(len(files[n])), Mode: "0600", SHA256: sum(files[n])})
	}
	b, _ := json.Marshal(m)
	return string(b)
}

func TestDecryptChecksTheManifest(t *testing.T) {
	root := t.TempDir()
	id, _ := age.GenerateX25519Identity()
	idFile := filepath.Join(root, "key.txt")
	var kb bytes.Buffer
	writeIdentity(&kb, fixed, id)
	os.WriteFile(idFile, kb.Bytes(), 0o600)
	good := map[string]string{"keys/example.test.key": "k1\n", "keys/archive/" + aid + ".key": "k2\n"}
	man := manifestFor(good)
	dirs := []entry{{name: "keys/", typ: tar.TypeDir}, {name: "keys/archive/", typ: tar.TypeDir}}

	cases := map[string]struct {
		entries []entry
		err     string
	}{
		"good": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", body: "k1\n"}, entry{name: "keys/archive/" + aid + ".key", body: "k2\n"}), ""},
		"changed file": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", body: "k9\n"}, entry{name: "keys/archive/" + aid + ".key", body: "k2\n"}), "does not match"},
		"missing file": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", body: "k1\n"}), "missing"},
		"extra file": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", body: "k1\n"}, entry{name: "keys/archive/" + aid + ".key", body: "k2\n"}, entry{name: "keys/x.key", body: "x"}), "not in the manifest"},
		"twice": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", body: "k1\n"}, entry{name: "keys/example.test.key", body: "k1\n"}), "twice"},
		"no manifest first": {append(dirs, entry{name: "MANIFEST.json", body: man}), "MANIFEST.json"},
		"traversal": {append([]entry{{name: "MANIFEST.json", body: manifestFor(map[string]string{"keys/../x": "x"})}},
			entry{name: "keys/../x", body: "x"}), "path"},
		"absolute": {append([]entry{{name: "MANIFEST.json", body: manifestFor(map[string]string{"/etc/x": "x"})}},
			entry{name: "/etc/x", body: "x"}), "path"},
		"symlink": {append(append([]entry{{name: "MANIFEST.json", body: man}}, dirs...),
			entry{name: "keys/example.test.key", typ: tar.TypeSymlink}), "regular"},
		"bad manifest": {[]entry{{name: "MANIFEST.json", body: `{"format":"something-else","version":1}`}}, "manifest"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			bundle := filepath.Join(root, strings.ReplaceAll(name, " ", "-")+".tar.age")
			writeTestBundle(t, bundle, id, c.entries)
			out := filepath.Join(root, "out-"+strings.ReplaceAll(name, " ", "-"))
			got, err := Decrypt(idFile, bundle, out)
			if c.err == "" {
				if err != nil {
					t.Fatal(err)
				}
				if got.Files != 2 {
					t.Errorf("%+v", got)
				}
				if b, _ := os.ReadFile(filepath.Join(out, "keys", "archive", aid+".key")); string(b) != "k2\n" {
					t.Errorf("restored %q", b)
				}
				if _, err := os.Stat(filepath.Join(out, "MANIFEST.json")); err != nil {
					t.Error("MANIFEST.json not written")
				}
				return
			}
			if err == nil || !strings.Contains(err.Error(), c.err) {
				t.Fatalf("err = %v, want one containing %q", err, c.err)
			}
			// Nothing of a refused bundle is left in --out.
			if es, _ := os.ReadDir(out); len(es) != 0 {
				var n []string
				for _, e := range es {
					n = append(n, e.Name())
				}
				t.Errorf("left in --out: %q", n)
			}
			if _, err := os.Stat(filepath.Join(root, "x")); err == nil {
				t.Error("a file was written outside --out")
			}
		})
	}
}

func TestDecryptRefusesANonEmptyOut(t *testing.T) {
	s := newSetup(t, false)
	if res := Run(context.Background(), s.o); !res.OK {
		t.Fatalf("%+v", res)
	}
	bundle := filepath.Join(s.localDir, bundleName(fixed))
	out := filepath.Join(s.root, "out")
	os.Mkdir(out, 0o700)
	os.WriteFile(filepath.Join(out, "keep.txt"), []byte("mine"), 0o600)
	if _, err := Decrypt(s.idFiles[0], bundle, out); err == nil || !strings.Contains(err.Error(), "not empty") {
		t.Fatalf("err = %v", err)
	}
	if b, _ := os.ReadFile(filepath.Join(out, "keep.txt")); string(b) != "mine" {
		t.Error("the existing file was changed")
	}
	// An empty existing directory is used.
	empty := filepath.Join(s.root, "empty")
	os.Mkdir(empty, 0o700)
	if _, err := Decrypt(s.idFiles[0], bundle, empty); err != nil {
		t.Fatal(err)
	}
	// A wrong identity is refused.
	other := filepath.Join(s.root, "other.txt")
	var b bytes.Buffer
	Keygen(&b, fixed)
	os.WriteFile(other, b.Bytes(), 0o600)
	if _, err := Decrypt(other, bundle, filepath.Join(s.root, "out2")); err == nil {
		t.Error("a wrong identity decrypted the bundle")
	}
}

// The result of a run has the shape of the contract's fixture
// cli/escrow.json: the same keys, and a note of the same form.
func TestResultHasTheContractShape(t *testing.T) {
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "contract", "cli", "escrow.json"))
	if err != nil {
		t.Fatal(err)
	}
	var want []map[string]any
	if err := json.Unmarshal(b, &want); err != nil || len(want) != 1 {
		t.Fatalf("%v %v", want, err)
	}
	note := regexp.MustCompile(`^relical/_escrow/host\.example\.test/relical-keys-host\.example\.test-[0-9]{8}T[0-9]{6}Z\.tar\.age, [0-9]+ files, [0-9]+ recipients, verified; rotated [0-9]+$`)
	if !note.MatchString(want[0]["note"].(string)) {
		t.Fatalf("the fixture's note %q", want[0]["note"])
	}
	s := newSetup(t, true)
	res := Run(context.Background(), s.o)
	if !res.OK || !note.MatchString(res.Note) {
		t.Fatalf("%+v", res)
	}
	var got map[string]any
	rb, _ := json.Marshal(res)
	json.Unmarshal(rb, &got)
	keys := func(m map[string]any) []string {
		var k []string
		for n := range m {
			k = append(k, n)
		}
		sort.Strings(k)
		return k
	}
	if !reflect.DeepEqual(keys(got), keys(want[0])) {
		t.Errorf("keys %q, fixture %q", keys(got), keys(want[0]))
	}
	for _, k := range []string{"subscription", "unit", "action", "ok"} {
		if got[k] != want[0][k] {
			t.Errorf("%s = %v, fixture %v", k, got[k], want[0][k])
		}
	}
}
