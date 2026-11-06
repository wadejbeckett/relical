// Package escrow keeps an encrypted copy of every key Relical holds
// outside every repository (plan 7, ruling 008): a tar of
// /etc/relical/keys, preceded by MANIFEST.json, encrypted with age to the
// administrator's recipients and uploaded below the escrow destination's
// base, at <base>/_escrow/<server_id>/.
//
// The tar writer feeds age directly, so only the encrypted stream reaches
// a file (0600, in <state_dir>/tmp). The upload goes under a .part- name
// and is renamed, then read back and compared byte for byte; only then is
// escrow.json written and old bundles rotated. A run that writes holds
// <state_dir>/escrow.lock throughout, so two runs never overlap. The
// pipeline receives a destination.Target and reaches the destination
// only through its Transport (package sftpbatch); it never reads a
// destination's fields.
//
// escrow-keygen (Keygen) and escrow-decrypt (Decrypt) need no Relical
// configuration: they run on the administrator's own computer. Keygen
// prints a new identity once and stores nothing; no other code here ever
// sees a secret key.
package escrow

import (
	"archive/tar"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"hash"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"
	"time"

	"filippo.io/age"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/sftpbatch"
)

// Unit is the unit and action of an escrow result, recorded in
// state.json under config.ServerName.
const Unit = "escrow"

// ErrNotConfigured is the error of a run with no recipient.
const ErrNotConfigured = "key escrow is not configured"

// UnchangedFor is how long a bundle whose files and recipients equal the
// last verified one is not uploaded again.
const UnchangedFor = 7 * 24 * time.Hour

// partMaxAge is the age past which a .part- upload left by a failed run
// is removed.
const partMaxAge = 24 * time.Hour

// LockWait is how long a run waits for another escrow run to release
// escrow.lock; a variable so that tests can shorten it.
var LockWait = 2 * time.Minute

// maxKeyFile bounds one file of the keys directory.
const maxKeyFile = 1 << 20

// manifestName is the bundle's first entry.
const manifestName = "MANIFEST.json"

// keysPrefix is the tar directory of the keys: the restore procedure
// copies keys/ to /etc/relical/keys.
const keysPrefix = "keys"

// timeFormat is the UTC time in a bundle name.
const timeFormat = "20060102T150405Z"

// Options are what one escrow run needs.
type Options struct {
	ServerID    string
	KeysDir     string
	StateDir    string
	Relical     string // the version written into the manifest
	Recipients  []string
	KeepDaily   int
	KeepMonthly int
	// Target is the escrow destination's (destination.Escrow); its
	// transport directory is <base>/_escrow/<server_id>.
	Target destination.Target
	Runner sftpbatch.Runner
	Now    func() time.Time
	// DryRun reads and hashes the keys and says what would be uploaded;
	// it encrypts, writes and uploads nothing.
	DryRun bool
}

// OptionsFrom takes the escrow settings of cfg.
func OptionsFrom(cfg *config.Config, t destination.Target, version string) Options {
	return Options{
		ServerID:    cfg.ServerID,
		KeysDir:     cfg.KeysDir,
		StateDir:    cfg.StateDir,
		Relical:     version,
		Recipients:  append([]string{}, cfg.Escrow.Recipients...),
		KeepDaily:   cfg.Escrow.KeepDaily,
		KeepMonthly: cfg.Escrow.KeepMonthly,
		Target:      t,
		Now:         time.Now,
	}
}

// Manifest is MANIFEST.json, the bundle's first entry.
type Manifest struct {
	Format     string         `json:"format"`
	Version    int            `json:"version"`
	ServerID   string         `json:"server_id"`
	Created    string         `json:"created"`
	Relical    string         `json:"relical"`
	Recipients []string       `json:"recipients"`
	Files      []ManifestFile `json:"files"`
}

// ManifestFile is one key file: its path in the bundle (keys/...), size,
// mode (octal, as "0600") and SHA-256.
type ManifestFile struct {
	Path   string `json:"path"`
	Size   int64  `json:"size"`
	Mode   string `json:"mode"`
	SHA256 string `json:"sha256"`
}

const (
	manifestFormat  = "relical-escrow"
	manifestVersion = 1
)

// Record is escrow.json: the last verified upload. Files maps each key
// file's path relative to the keys directory (archive/<aid>.key) to its
// SHA-256; removal requires the archive key's hash there (plan 5.3 R0.3).
type Record struct {
	Name       string            `json:"name"`
	Time       string            `json:"time"`
	Recipients []string          `json:"recipients"`
	Files      map[string]string `json:"files"`
}

// recordFile is escrow.json in the state directory.
const recordFile = "escrow.json"

// ReadRecord reads escrow.json; ok is false when there is none yet.
func ReadRecord(stateDir string) (rec Record, ok bool, err error) {
	b, err := os.ReadFile(filepath.Join(stateDir, recordFile))
	if errors.Is(err, fs.ErrNotExist) {
		return Record{}, false, nil
	}
	if err != nil {
		return Record{}, false, err
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&rec); err != nil {
		return Record{}, false, fmt.Errorf("%s: %w", recordFile, err)
	}
	return rec, true, nil
}

// Holds reports whether the last verified bundle holds the key file rel
// (relative to the keys directory) with the SHA-256 sum.
func (r Record) Holds(rel, sum string) bool {
	got, ok := r.Files[rel]
	return ok && sum != "" && got == sum
}

// keyFile is one file of the keys directory.
type keyFile struct {
	rel  string // relative to the keys directory, with /
	abs  string
	size int64
	mode fs.FileMode
	sum  string
}

// keyEntry is a directory or a file of the keys directory, in walk order.
type keyEntry struct {
	rel  string
	dir  bool
	file *keyFile
}

// readKeys walks the keys directory: every directory and regular file
// below it, each name a plain path component. Anything else (a symbolic
// link, a device, a name a restore could not write back) fails the run.
// A keys directory that does not exist yet holds nothing.
func readKeys(dir string) ([]keyEntry, []*keyFile, error) {
	if _, err := os.Lstat(dir); errors.Is(err, fs.ErrNotExist) {
		return nil, nil, nil
	}
	var entries []keyEntry
	var files []*keyFile
	err := filepath.WalkDir(dir, func(p string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if p == dir {
			if !d.IsDir() {
				return fmt.Errorf("%s is not a directory", dir)
			}
			return nil
		}
		rel, err := filepath.Rel(dir, p)
		if err != nil {
			return err
		}
		rel = filepath.ToSlash(rel)
		if !destination.PlainComponent(d.Name()) {
			return fmt.Errorf("%s: the name is not a plain path component, so it cannot be escrowed and restored", p)
		}
		switch {
		case d.IsDir():
			entries = append(entries, keyEntry{rel: rel, dir: true})
		case d.Type().IsRegular():
			fi, err := d.Info()
			if err != nil {
				return err
			}
			if fi.Size() == 0 {
				return fmt.Errorf("%s is empty (being written?); run escrow again", p)
			}
			if fi.Size() > maxKeyFile {
				return fmt.Errorf("%s is larger than %d bytes; it is not a key file", p, maxKeyFile)
			}
			sum, err := hashFile(p, fi.Size())
			if err != nil {
				return err
			}
			f := &keyFile{rel: rel, abs: p, size: fi.Size(), mode: fi.Mode().Perm(), sum: sum}
			entries = append(entries, keyEntry{rel: rel, file: f})
			files = append(files, f)
		default:
			return fmt.Errorf("%s is not a regular file or a directory (%s); nothing was escrowed", p, d.Type())
		}
		return nil
	})
	if err != nil {
		return nil, nil, fmt.Errorf("reading the keys: %w", err)
	}
	return entries, files, nil
}

func hashFile(p string, size int64) (string, error) {
	f, err := os.Open(p)
	if err != nil {
		return "", err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, io.LimitReader(f, maxKeyFile+1))
	if err != nil {
		return "", err
	}
	if n != size {
		return "", fmt.Errorf("%s changed while it was read", p)
	}
	return hex.EncodeToString(h.Sum(nil)), nil
}

// Name is the bundle name of serverID at t.
func Name(serverID string, t time.Time) string {
	return "relical-keys-" + serverID + "-" + t.UTC().Format(timeFormat) + ".tar.age"
}

// Run makes, uploads, verifies and records one bundle, then rotates the
// old ones. Every failure is a failed result.
func Run(ctx context.Context, o Options) job.Result {
	now := o.Now().UTC().Truncate(time.Second)
	res := job.Result{Subscription: config.ServerName, Unit: Unit, Action: Unit, Time: now}
	note, err := run(ctx, o, now)
	if err != nil {
		res.Error = err.Error()
		return res
	}
	res.OK, res.Note = true, note
	return res
}

func run(ctx context.Context, o Options, now time.Time) (string, error) {
	if len(o.Recipients) == 0 {
		return "", errors.New(ErrNotConfigured)
	}
	var recipients []age.Recipient
	for _, r := range o.Recipients {
		rc, err := age.ParseX25519Recipient(r)
		if err != nil {
			return "", fmt.Errorf("escrow recipient %q: %v", r, err)
		}
		recipients = append(recipients, rc)
	}
	tr := o.Target.Transport
	dir, err := tr.Path()
	if err != nil {
		return "", fmt.Errorf("the escrow destination: %w", err)
	}
	if !o.DryRun {
		unlock, err := lock(ctx, o.StateDir)
		if err != nil {
			return "", err
		}
		defer unlock()
	}
	entries, files, err := readKeys(o.KeysDir)
	if err != nil {
		return "", err
	}
	name := Name(o.ServerID, now)
	remote, err := tr.Path(name)
	if err != nil {
		return "", err
	}
	part, err := tr.Path(".part-" + name)
	if err != nil {
		return "", err
	}
	sums := map[string]string{}
	for _, f := range files {
		sums[f.rel] = f.sum
	}
	counts := fmt.Sprintf("%d files, %d recipients", len(files), len(o.Recipients))

	rec, have, err := ReadRecord(o.StateDir)
	if err != nil {
		return "", err
	}
	if have && sameSet(rec.Recipients, o.Recipients) && sameMap(rec.Files, sums) {
		if at, err := time.Parse(time.RFC3339, rec.Time); err == nil && now.Before(at.Add(UnchangedFor)) && !now.Before(at) {
			return fmt.Sprintf("unchanged since %s (verified %s); not uploaded again before %s",
				rec.Name, rec.Time, at.Add(UnchangedFor).UTC().Format(time.RFC3339)), nil
		}
	}
	if o.DryRun {
		return fmt.Sprintf("dry run: would upload %s, %s", remote, counts), nil
	}

	tmpDir := filepath.Join(o.StateDir, "tmp")
	if err := os.MkdirAll(tmpDir, 0o700); err != nil {
		return "", err
	}
	if err := os.Chmod(tmpDir, 0o700); err != nil {
		return "", err
	}
	removeStale(tmpDir, o.ServerID)
	tmp := filepath.Join(tmpDir, name)
	verify := tmp + ".verify"
	defer os.Remove(tmp)
	defer os.Remove(verify)
	m := Manifest{
		Format: manifestFormat, Version: manifestVersion, ServerID: o.ServerID,
		Created: now.Format(time.RFC3339), Relical: o.Relical,
		Recipients: append([]string{}, o.Recipients...), Files: []ManifestFile{},
	}
	for _, f := range files {
		m.Files = append(m.Files, ManifestFile{Path: keysPrefix + "/" + f.rel, Size: f.size, Mode: fmt.Sprintf("%04o", f.mode), SHA256: f.sum})
	}
	if err := writeBundle(tmp, recipients, m, entries, now); err != nil {
		return "", err
	}

	up := sftpbatch.New(tr)
	up.Mkdir(path.Dir(dir))
	up.Mkdir(dir)
	up.Put(tmp, part)
	up.Rename(part, remote)
	if _, err := o.Runner.Run(ctx, up); err != nil {
		return "", fmt.Errorf("uploading %s: %w", remote, err)
	}
	back := sftpbatch.New(tr)
	back.Get(remote, verify)
	back.List(dir)
	names, err := o.Runner.Run(ctx, back)
	if err != nil {
		return "", fmt.Errorf("reading %s back: %w", remote, err)
	}
	same, err := sameFile(tmp, verify)
	if err != nil {
		return "", fmt.Errorf("comparing %s with what was uploaded: %w", remote, err)
	}
	if !same {
		return "", fmt.Errorf("%s as read back does not match what was uploaded; it is not recorded as escrowed", remote)
	}
	if err := writeRecord(o.StateDir, Record{Name: name, Time: m.Created, Recipients: m.Recipients, Files: sums}); err != nil {
		return "", fmt.Errorf("%s was verified, but %s could not be written: %w", remote, recordFile, err)
	}
	note := fmt.Sprintf("%s, %s, verified", remote, counts)

	drop := rotation(names, o.ServerID, name, now, o.KeepDaily, o.KeepMonthly)
	if len(drop) > 0 {
		rm := sftpbatch.New(tr)
		for _, n := range drop {
			p, err := tr.Path(n)
			if err != nil {
				return "", err
			}
			rm.Remove(p)
		}
		if _, err := o.Runner.Run(ctx, rm); err != nil {
			return "", fmt.Errorf("%s; rotating the old bundles failed: %w", note, err)
		}
	}
	return fmt.Sprintf("%s; rotated %d", note, len(drop)), nil
}

// writeBundle writes MANIFEST.json and the keys as a tar straight into
// age, and age into the new file tmp (0600): no plaintext reaches a file.
// Each key file is read again while it is written and must still match
// the manifest.
func writeBundle(tmp string, recipients []age.Recipient, m Manifest, entries []keyEntry, now time.Time) (err error) {
	f, err := os.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	defer func() {
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			os.Remove(tmp)
		}
	}()
	aw, err := age.Encrypt(f, recipients...)
	if err != nil {
		return err
	}
	tw := tar.NewWriter(aw)
	mb, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		return err
	}
	mb = append(mb, '\n')
	if err := tw.WriteHeader(header(manifestName, tar.TypeReg, 0o600, int64(len(mb)), now)); err != nil {
		return err
	}
	if _, err := tw.Write(mb); err != nil {
		return err
	}
	if err := tw.WriteHeader(header(keysPrefix+"/", tar.TypeDir, 0o700, 0, now)); err != nil {
		return err
	}
	for _, e := range entries {
		if e.dir {
			if err := tw.WriteHeader(header(keysPrefix+"/"+e.rel+"/", tar.TypeDir, 0o700, 0, now)); err != nil {
				return err
			}
			continue
		}
		if err := writeKey(tw, e.file, now); err != nil {
			return err
		}
	}
	if err := tw.Close(); err != nil {
		return err
	}
	if err := aw.Close(); err != nil {
		return err
	}
	return f.Sync()
}

func header(name string, typ byte, mode int64, size int64, now time.Time) *tar.Header {
	return &tar.Header{Name: name, Typeflag: typ, Mode: mode, Size: size, ModTime: now, Format: tar.FormatPAX}
}

func writeKey(tw *tar.Writer, k *keyFile, now time.Time) error {
	f, err := os.Open(k.abs)
	if err != nil {
		return err
	}
	defer f.Close()
	if err := tw.WriteHeader(header(keysPrefix+"/"+k.rel, tar.TypeReg, int64(k.mode), k.size, now)); err != nil {
		return err
	}
	h := sha256.New()
	n, err := io.Copy(io.MultiWriter(tw, h), io.LimitReader(f, k.size))
	if err != nil {
		return err
	}
	if n != k.size || hex.EncodeToString(h.Sum(nil)) != k.sum {
		return fmt.Errorf("%s changed while the bundle was written; run escrow again", k.abs)
	}
	return nil
}

// lockPoll is how often lock tries escrow.lock again.
const lockPoll = 100 * time.Millisecond

// lock takes <state_dir>/escrow.lock exclusively, waiting up to LockWait
// for another escrow run (the daily timer, or the escrow that follows an
// archive run which created a key) to release it, or until ctx is
// cancelled. Everything a run writes (tmp, the destination, escrow.json)
// happens under it, so one run never removes or verifies another's
// temporary bundle, and a run that waited sees the other's record.
func lock(ctx context.Context, stateDir string) (func(), error) {
	f, err := os.OpenFile(filepath.Join(stateDir, "escrow.lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	deadline := time.Now().Add(LockWait)
	for {
		err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
		if err == nil {
			return func() {
				syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
				f.Close()
			}, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, fmt.Errorf("escrow.lock: %w", err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			return nil, fmt.Errorf("another escrow run is in progress (escrow.lock held for more than %s); nothing was escrowed", LockWait)
		}
		select {
		case <-ctx.Done():
			f.Close()
			return nil, fmt.Errorf("another escrow run is in progress; stopped waiting for escrow.lock: %v", ctx.Err())
		case <-time.After(lockPoll):
		}
	}
}

// removeStale removes the temporary bundles of a run that was killed;
// they hold only ciphertext, but nothing else would remove them. It runs
// under escrow.lock, so no other run's bundle is in tmp.
func removeStale(tmpDir, serverID string) {
	re := bundleRE(serverID, `(\.verify)?`)
	es, err := os.ReadDir(tmpDir)
	if err != nil {
		return
	}
	for _, e := range es {
		if e.Type().IsRegular() && re.MatchString(e.Name()) {
			os.Remove(filepath.Join(tmpDir, e.Name()))
		}
	}
}

// bundleRE matches the bundle names of serverID, with suffix after them;
// its first group is the time.
func bundleRE(serverID, suffix string) *regexp.Regexp {
	return regexp.MustCompile(`^relical-keys-` + regexp.QuoteMeta(serverID) + `-([0-9]{8}T[0-9]{6}Z)\.tar\.age` + suffix + `$`)
}

// rotation returns the names to remove from a listing of the escrow
// directory: of the bundles of serverID (only names matching the exact
// pattern count), all but the newest keepDaily, the first of each of the
// last keepMonthly calendar months (this one included) and just, the
// bundle just uploaded; and every .part- upload of such a name older than
// a day.
func rotation(names []string, serverID, just string, now time.Time, keepDaily, keepMonthly int) []string {
	re := bundleRE(serverID, "")
	type bundle struct {
		name string
		at   time.Time
	}
	var bundles []bundle
	var drop []string
	for _, n := range names {
		bare, part := strings.CutPrefix(n, ".part-")
		sm := re.FindStringSubmatch(bare)
		if sm == nil {
			continue
		}
		at, err := time.Parse(timeFormat, sm[1])
		if err != nil {
			continue
		}
		if part {
			if now.Sub(at) > partMaxAge {
				drop = append(drop, n)
			}
			continue
		}
		bundles = append(bundles, bundle{n, at})
	}
	sort.Slice(bundles, func(i, j int) bool { return bundles[i].at.After(bundles[j].at) })
	keep := map[string]bool{just: true}
	for i := 0; i < len(bundles) && i < keepDaily; i++ {
		keep[bundles[i].name] = true
	}
	first := map[string]bundle{}
	for _, b := range bundles {
		k := b.at.Format("200601")
		if f, ok := first[k]; !ok || b.at.Before(f.at) {
			first[k] = b
		}
	}
	y, m, _ := now.UTC().Date()
	for i := 0; i < keepMonthly; i++ {
		k := time.Date(y, m-time.Month(i), 1, 0, 0, 0, 0, time.UTC).Format("200601")
		if f, ok := first[k]; ok {
			keep[f.name] = true
		}
	}
	for _, b := range bundles {
		if !keep[b.name] {
			drop = append(drop, b.name)
		}
	}
	return drop
}

// writeRecord writes escrow.json atomically: a temporary file, fsync,
// rename, directory fsync.
func writeRecord(stateDir string, rec Record) error {
	b, err := json.MarshalIndent(rec, "", "  ")
	if err != nil {
		return err
	}
	tmp, err := os.CreateTemp(stateDir, ".escrow-*.json")
	if err != nil {
		return err
	}
	defer os.Remove(tmp.Name())
	if _, err := tmp.Write(append(b, '\n')); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Chmod(0o600); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Sync(); err != nil {
		tmp.Close()
		return err
	}
	if err := tmp.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp.Name(), filepath.Join(stateDir, recordFile)); err != nil {
		return err
	}
	d, err := os.Open(stateDir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}

// sameFile compares two files byte for byte.
func sameFile(a, b string) (bool, error) {
	fa, err := os.Open(a)
	if err != nil {
		return false, err
	}
	defer fa.Close()
	fb, err := os.Open(b)
	if err != nil {
		return false, err
	}
	defer fb.Close()
	ha, hb := sha256.New(), sha256.New()
	na, err := io.Copy(ha, fa)
	if err != nil {
		return false, err
	}
	nb, err := io.Copy(hb, fb)
	if err != nil {
		return false, err
	}
	return na == nb && bytes.Equal(ha.Sum(nil), hb.Sum(nil)), nil
}

func sameSet(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	x, y := append([]string{}, a...), append([]string{}, b...)
	sort.Strings(x)
	sort.Strings(y)
	for i := range x {
		if x[i] != y[i] {
			return false
		}
	}
	return true
}

func sameMap(a, b map[string]string) bool {
	if len(a) != len(b) {
		return false
	}
	for k, v := range a {
		if w, ok := b[k]; !ok || w != v {
			return false
		}
	}
	return true
}

// Keygen prints a new X25519 identity in the format of age-keygen (two
// comment lines with the creation time and the public key, then the
// identity), which the standard age tool reads. It stores nothing.
func Keygen(w io.Writer, now time.Time) error {
	id, err := age.GenerateX25519Identity()
	if err != nil {
		return err
	}
	return writeIdentity(w, now, id)
}

func writeIdentity(w io.Writer, now time.Time, id *age.X25519Identity) error {
	_, err := fmt.Fprintf(w, "# created: %s\n# public key: %s\n%s\n", now.UTC().Format(time.RFC3339), id.Recipient(), id)
	return err
}

// Decrypted is what escrow-decrypt prints.
type Decrypted struct {
	Out      string `json:"out"`
	ServerID string `json:"server_id"`
	Created  string `json:"created"`
	Relical  string `json:"relical"`
	Files    int    `json:"files"`
}

// maxManifest bounds MANIFEST.json.
const maxManifest = 16 << 20

// Decrypt decrypts the bundle in with the identities in identityFile and
// writes MANIFEST.json and keys/ into out, which must be empty or not
// exist yet. Every file must be in the manifest once, with its size and
// SHA-256, and every file of the manifest must be there; files are
// written 0600 and directories 0700. On any failure nothing it wrote is
// left in out.
func Decrypt(identityFile, in, out string) (d Decrypted, err error) {
	created, err := prepareOut(out)
	if err != nil {
		return d, err
	}
	defer func() {
		if err != nil {
			clearOut(out, created)
		}
	}()
	ib, err := os.ReadFile(identityFile)
	if err != nil {
		return d, err
	}
	ids, err := age.ParseIdentities(bytes.NewReader(ib))
	if err != nil {
		return d, fmt.Errorf("%s: %v", identityFile, err)
	}
	f, err := os.Open(in)
	if err != nil {
		return d, err
	}
	defer f.Close()
	r, err := age.Decrypt(f, ids...)
	if err != nil {
		return d, fmt.Errorf("%s: %v", in, err)
	}
	tr := tar.NewReader(r)
	h, err := tr.Next()
	if err != nil {
		return d, fmt.Errorf("%s: not a bundle: %v", in, err)
	}
	if h.Name != manifestName || h.Typeflag != tar.TypeReg || h.Size > maxManifest {
		return d, fmt.Errorf("%s: the first entry is %q, not %s", in, h.Name, manifestName)
	}
	mb, err := io.ReadAll(io.LimitReader(tr, maxManifest))
	if err != nil {
		return d, err
	}
	m, err := parseManifest(mb)
	if err != nil {
		return d, err
	}
	want := map[string]ManifestFile{}
	for _, mf := range m.Files {
		want[mf.Path] = mf
	}
	if err := writeNew(filepath.Join(out, manifestName), bytes.NewReader(mb), int64(len(mb)), nil); err != nil {
		return d, err
	}
	seen := map[string]bool{}
	for {
		h, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return d, fmt.Errorf("%s: %v", in, err)
		}
		name := strings.TrimSuffix(h.Name, "/")
		if !validEntry(name) {
			return d, fmt.Errorf("bundle entry %q is not a path below %s/ of plain components", h.Name, keysPrefix)
		}
		dst := filepath.Join(out, filepath.FromSlash(name))
		switch h.Typeflag {
		case tar.TypeDir:
			if err := os.MkdirAll(dst, 0o700); err != nil {
				return d, err
			}
		case tar.TypeReg:
			mf, ok := want[name]
			if !ok {
				return d, fmt.Errorf("bundle entry %s is not in the manifest", name)
			}
			if seen[name] {
				return d, fmt.Errorf("bundle entry %s is there twice", name)
			}
			seen[name] = true
			if h.Size != mf.Size {
				return d, fmt.Errorf("%s does not match the manifest (size %d, manifest %d)", name, h.Size, mf.Size)
			}
			if err := os.MkdirAll(filepath.Dir(dst), 0o700); err != nil {
				return d, err
			}
			sum := sha256.New()
			if err := writeNew(dst, tr, h.Size, sum); err != nil {
				return d, err
			}
			if hex.EncodeToString(sum.Sum(nil)) != mf.SHA256 {
				return d, fmt.Errorf("%s does not match the manifest (SHA-256)", name)
			}
		default:
			return d, fmt.Errorf("bundle entry %s is not a regular file or a directory", name)
		}
	}
	var missing []string
	for _, mf := range m.Files {
		if !seen[mf.Path] {
			missing = append(missing, mf.Path)
		}
	}
	if len(missing) > 0 {
		return d, fmt.Errorf("missing from the bundle, though in its manifest: %s", strings.Join(missing, ", "))
	}
	return Decrypted{Out: out, ServerID: m.ServerID, Created: m.Created, Relical: m.Relical, Files: len(m.Files)}, nil
}

func parseManifest(b []byte) (Manifest, error) {
	var m Manifest
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&m); err != nil {
		return m, fmt.Errorf("%s: %v", manifestName, err)
	}
	if m.Format != manifestFormat || m.Version != manifestVersion {
		return m, fmt.Errorf("%s: format %q version %d is not a manifest this build reads (%s version %d)", manifestName, m.Format, m.Version, manifestFormat, manifestVersion)
	}
	seen := map[string]bool{}
	for _, f := range m.Files {
		if !validEntry(f.Path) || f.Path == keysPrefix {
			return m, fmt.Errorf("%s: path %q is not a path below %s/ of plain components", manifestName, f.Path, keysPrefix)
		}
		if seen[f.Path] {
			return m, fmt.Errorf("%s: %s is listed twice", manifestName, f.Path)
		}
		seen[f.Path] = true
		if f.Size < 0 || f.Size > maxKeyFile || len(f.SHA256) != 64 {
			return m, fmt.Errorf("%s: %s has an impossible size or hash", manifestName, f.Path)
		}
	}
	return m, nil
}

// validEntry accepts keys and paths below it whose every component is
// plain: never absolute, never "..", never anything a shell or tar would
// read differently.
func validEntry(p string) bool {
	if p != keysPrefix && !strings.HasPrefix(p, keysPrefix+"/") {
		return false
	}
	return path.Clean(p) == p && destination.PlainPath(p) && !strings.HasPrefix(p, "/")
}

// writeNew writes exactly size bytes of r into the new file p (0600),
// feeding h when it is not nil.
func writeNew(p string, r io.Reader, size int64, h hash.Hash) (err error) {
	f, err := os.OpenFile(p, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return err
	}
	defer func() {
		if cerr := f.Close(); err == nil {
			err = cerr
		}
	}()
	var w io.Writer = f
	if h != nil {
		w = io.MultiWriter(f, h)
	}
	n, err := io.Copy(w, io.LimitReader(r, size))
	if err != nil {
		return err
	}
	if n != size {
		return fmt.Errorf("%s: the bundle ends inside it", p)
	}
	return f.Sync()
}

// prepareOut refuses an out that exists and is not an empty directory,
// and creates it (0700) when it does not exist; created says so.
func prepareOut(out string) (created bool, err error) {
	if out == "" {
		return false, errors.New("--out is empty")
	}
	fi, err := os.Lstat(out)
	if errors.Is(err, fs.ErrNotExist) {
		if err := os.Mkdir(out, 0o700); err != nil {
			return false, err
		}
		return true, nil
	}
	if err != nil {
		return false, err
	}
	if !fi.IsDir() {
		return false, fmt.Errorf("--out %s is not a directory", out)
	}
	es, err := os.ReadDir(out)
	if err != nil {
		return false, err
	}
	if len(es) > 0 {
		return false, fmt.Errorf("--out %s is not empty; give a new or empty directory", out)
	}
	return false, nil
}

// clearOut removes what a failed Decrypt wrote: out was empty before.
func clearOut(out string, created bool) {
	if created {
		os.RemoveAll(out)
		return
	}
	es, _ := os.ReadDir(out)
	for _, e := range es {
		os.RemoveAll(filepath.Join(out, e.Name()))
	}
}

// Failed is the failed escrow result of err, for a run that could not
// start (its destination could not be built).
func Failed(now time.Time, err error) job.Result {
	return job.Result{Subscription: config.ServerName, Unit: Unit, Action: Unit, Time: now.UTC().Truncate(time.Second), Error: err.Error()}
}
