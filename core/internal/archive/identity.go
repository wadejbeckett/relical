// Package archive holds the email archive's pipelines. This file finds an
// archive by its binding (the panel domain's GUID) and creates a new one
// safely; lifecycle.go moves archives through their states from the
// inventory; ledger.go keeps the server-wide ledger.
package archive

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// Paths are where an archive's files live: Keys is the keys directory
// (keys_dir), State the state directory (state_dir).
type Paths struct {
	Keys  string
	State string
}

// PathsOf returns the paths of the configuration.
func PathsOf(cfg *config.Config) Paths { return Paths{Keys: cfg.KeysDir, State: cfg.StateDir} }

func (p Paths) archiveState() string { return filepath.Join(p.State, "archive") }

// Dir is the archive's state directory, <state>/archive/<aid>.
func (p Paths) Dir(aid string) string { return filepath.Join(p.archiveState(), aid) }

// Index is the archive's index.db.
func (p Paths) Index(aid string) string { return filepath.Join(p.Dir(aid), "index.db") }

// Summary is the archive's summary.json.
func (p Paths) Summary(aid string) string { return filepath.Join(p.Dir(aid), index.SummaryName) }

// RunLockPath is the archive's run.lock.
func (p Paths) RunLockPath(aid string) string { return filepath.Join(p.Dir(aid), "run.lock") }

// Ledger is the server-wide ledger.jsonl.
func (p Paths) Ledger() string { return filepath.Join(p.archiveState(), "ledger.jsonl") }

// InventoryLast is inventory-last.json, the last validated inventory's
// archive bindings, which only Evaluate writes (under archive.lock).
func (p Paths) InventoryLast() string { return filepath.Join(p.State, "inventory-last.json") }

// DueLockPath is archive.lock, held by the one `archive --due` process.
func (p Paths) DueLockPath() string { return filepath.Join(p.State, "archive.lock") }

// createLockPath serialises the creation of archives server-wide, so two
// processes can never both find no archive for a domain and both make one.
func (p Paths) createLockPath() string { return filepath.Join(p.archiveState(), "create.lock") }

// ErrBusy is the error of a lock that another process holds.
var ErrBusy = errors.New("busy")

const lockPoll = 50 * time.Millisecond

// CreateLockWait is how long Create waits for another creation.
var CreateLockWait = 2 * time.Minute

type flock struct{ f *os.File }

func (l *flock) release() {
	if l != nil && l.f != nil {
		syscall.Flock(int(l.f.Fd()), syscall.LOCK_UN)
		l.f.Close()
		l.f = nil
	}
}

func privateDir(dir string) error {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	st, err := os.Stat(dir)
	if err != nil {
		return err
	}
	if !st.IsDir() || st.Mode().Perm()&0o077 != 0 {
		return fmt.Errorf("%s must be a directory with mode 0700", dir)
	}
	return nil
}

// stateDir checks the state directory itself, where archive.lock and
// inventory-last.json live: a directory nobody but its owner can write.
// It is 0711 on a server (job.Env.Prepare), so that doveadm reaches its
// restore stage below it; files in it are 0600.
func stateDir(dir string) error {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	st, err := os.Stat(dir)
	if err != nil {
		return err
	}
	if !st.IsDir() || st.Mode().Perm()&0o022 != 0 {
		return fmt.Errorf("%s must be a directory only its owner can write", dir)
	}
	return nil
}

// takeLock takes the exclusive flock of path, trying once when wait is 0
// and otherwise until wait has passed; then it fails with ErrBusy. Its
// directory must pass checkDir.
func takeLock(path string, wait time.Duration, what string, checkDir func(string) error) (*flock, error) {
	if err := checkDir(filepath.Dir(path)); err != nil {
		return nil, err
	}
	f, err := os.OpenFile(path, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	deadline := time.Now().Add(wait)
	for {
		err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
		if err == nil {
			return &flock{f: f}, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, fmt.Errorf("%s: %w", what, err)
		}
		if !time.Now().Before(deadline) {
			f.Close()
			return nil, fmt.Errorf("%s is %w: another relical process holds it", what, ErrBusy)
		}
		time.Sleep(lockPoll)
	}
}

// RunLock is an archive's run.lock, held by every command that writes the
// archive (its index, its owner file, its repository).
type RunLock struct {
	l   *flock
	aid string
}

// AID is the archive the lock is for.
func (r *RunLock) AID() string { return r.aid }

// Release lets the lock go; a second call does nothing.
func (r *RunLock) Release() {
	if r != nil {
		r.l.release()
	}
}

func (r *RunLock) held(aid string) error {
	if r == nil || r.l == nil || r.l.f == nil || r.aid != aid {
		return fmt.Errorf("archive %s: its run.lock is not held", aid)
	}
	return nil
}

// LockRun takes archive aid's run.lock, trying once when wait is 0 (as
// `archive --due` does: a busy archive is left to its own next run).
func LockRun(p Paths, aid string, wait time.Duration) (*RunLock, error) {
	if !config.ValidArchiveID(aid) {
		return nil, fmt.Errorf("invalid archive id %q", aid)
	}
	l, err := takeLock(p.RunLockPath(aid), wait, "the run.lock of archive "+aid, privateDir)
	if err != nil {
		return nil, err
	}
	return &RunLock{l: l, aid: aid}, nil
}

// DueLock is archive.lock: the one `archive --due` process holds it, and
// only its holder evaluates lifecycle transitions (Evaluate).
type DueLock struct{ l *flock }

// Release lets the lock go.
func (d *DueLock) Release() {
	if d != nil {
		d.l.release()
	}
}

// LockDue takes archive.lock without waiting.
func LockDue(p Paths) (*DueLock, error) {
	l, err := takeLock(p.DueLockPath(), 0, "archive.lock", stateDir)
	if err != nil {
		return nil, err
	}
	return &DueLock{l: l}, nil
}

// ErrDuplicateBinding: two or more archives carry one domain GUID.
var ErrDuplicateBinding = errors.New("duplicate-binding")

// DuplicateBindingError names the binding and every archive that carries
// it. Nothing is created, copied or removed for that domain until
// archive-adopt resolves it (plan 6.3).
type DuplicateBindingError struct {
	Binding string
	AIDs    []string
}

func (e *DuplicateBindingError) Error() string {
	return fmt.Sprintf("duplicate-binding: archives %s all carry the domain GUID %s, so nothing was created, copied or removed for this domain; archive-adopt names the one that keeps it",
		strings.Join(e.AIDs, ", "), e.Binding)
}

func (e *DuplicateBindingError) Is(target error) bool { return target == ErrDuplicateBinding }

// ErrAdoptionInProgress: an adopt-start for the binding has no adopt-done.
var ErrAdoptionInProgress = errors.New("adoption in progress: repeat archive-adopt")

// ErrExists: Create was asked for a binding an archive already carries.
var ErrExists = errors.New("an archive already carries this domain GUID")

// ErrOwnerFiles: an owner file could not be read, so no binding can be
// known to be free.
var ErrOwnerFiles = errors.New("an archive owner file cannot be read")

func ownerProblems(problems []error) error {
	if len(problems) == 0 {
		return nil
	}
	var s []string
	for _, e := range problems {
		s = append(s, e.Error())
	}
	return fmt.Errorf("%w (%s): it may carry any domain's binding, so no archive is found or created until it is repaired",
		ErrOwnerFiles, strings.Join(s, "; "))
}

// Locate finds the archive whose owner file carries guid as its binding.
// Only the GUID binds: never the domain's name or id. Retired owner files
// are ignored. found is false when none carries it. It fails with a
// DuplicateBindingError when two or more do, with ErrAdoptionInProgress
// while an adopt-start for guid has no adopt-done, and with ErrOwnerFiles
// when any owner file cannot be read.
func Locate(p Paths, guid string) (owner keys.Owner, found bool, err error) {
	if !inventory.ValidGUID(guid) {
		return keys.Owner{}, false, fmt.Errorf("%q is not a domain GUID", guid)
	}
	entries, err := ReadLedger(p)
	if err != nil {
		return keys.Owner{}, false, err
	}
	if pendingAdoptions(entries).bindings[guid] {
		return keys.Owner{}, false, fmt.Errorf("domain GUID %s: %w", guid, ErrAdoptionInProgress)
	}
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if err != nil {
		return keys.Owner{}, false, err
	}
	if err := ownerProblems(problems); err != nil {
		return keys.Owner{}, false, err
	}
	var match []keys.Owner
	for _, o := range owners {
		if !o.IsRetired() && o.Binding == guid {
			match = append(match, o)
		}
	}
	switch len(match) {
	case 0:
		return keys.Owner{}, false, nil
	case 1:
		return match[0], true, nil
	}
	d := &DuplicateBindingError{Binding: guid}
	for _, o := range match {
		d.AIDs = append(d.AIDs, o.AID)
	}
	sort.Strings(d.AIDs)
	return keys.Owner{}, false, d
}

// Repo is what Create needs of the archive repository
// (restic.ArchiveRepo).
type Repo interface {
	ConfigID(ctx context.Context) (string, error)
	Init(ctx context.Context) error
}

// RepoFor opens the repository of archive aid with its key file. The
// caller builds it from the archive's destination.Target.
type RepoFor func(aid, keyFile string) (Repo, error)

// Spec is what a new archive records about its domain.
type Spec struct {
	Binding, DomainID, DomainName string
	SubscriptionID                string
	SubscriptionName              string
	Account                       keys.Account
	Destination, DestinationOwner string
	ServerID                      string
	By                            string // inventory, or the actor
}

// SpecFor is the Spec of an archived domain of the inventory.
func SpecFor(sub inventory.Subscription, dom inventory.ArchiveDomain, destination, destinationOwner, serverID string) Spec {
	s := Spec{
		Binding: dom.GUID, DomainID: dom.ID, DomainName: dom.Name, SubscriptionID: sub.ID, SubscriptionName: sub.Name,
		Destination: destination, DestinationOwner: destinationOwner, ServerID: serverID, By: "inventory",
	}
	if sub.Owner != nil {
		s.Account = keys.Account{ID: sub.Owner.ID, Login: sub.Owner.Login, Type: sub.Owner.Type}
	}
	return s
}

func (s Spec) ownerSpec(aid string) keys.OwnerSpec {
	return keys.OwnerSpec{
		AID: aid, Binding: s.Binding, DomainID: s.DomainID, DomainName: s.DomainName, SubscriptionID: s.SubscriptionID,
		Account: s.Account, Destination: s.Destination, DestinationOwner: s.DestinationOwner, ServerID: s.ServerID, By: s.By,
	}
}

func accountJSON(a keys.Account) string {
	b, _ := json.Marshal(a)
	return string(b)
}

// Created is a new archive. Its run.lock is held: the caller continues
// the archive's first run under it and releases it.
type Created struct {
	Owner  keys.Owner
	RepoID string
	Lock   *RunLock
}

// newAID returns a fresh archive id: a and 16 hex digits from 8 random
// bytes (plan 3.1).
func newAID() (string, error) {
	b := make([]byte, 8)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "a" + hex.EncodeToString(b), nil
}

// aidTaken reports whether anything of archive aid exists already: its
// owner file, its state directory, or files kept from a purge.
func aidTaken(p Paths, aid string) (bool, error) {
	for _, q := range []string{filepath.Join(keys.ArchiveDir(p.Keys), aid+".owner"), filepath.Join(keys.ArchiveDir(p.Keys), aid+".key"), p.Dir(aid)} {
		if _, err := os.Lstat(q); err == nil {
			return true, nil
		} else if !errors.Is(err, fs.ErrNotExist) {
			return false, err
		}
	}
	kept, err := filepath.Glob(filepath.Join(keys.ArchiveDir(p.Keys), ".purged", aid+".*"))
	return len(kept) > 0, err
}

// The owner file and index writes of Create, replaced in tests to make
// them fail.
var (
	writeNewOwner = keys.WriteNewOwner
	createIndex   = index.Create
)

// rand ids are 64 bits, so a second try is already unheard of.
const aidTries = 8

// Create makes a new archive for the domain of s (plan 5.1 step 1): a
// fresh archive id, its key (keys.EnsureArchiveKey), its index with the
// archive's identity, its owner file (written before the repository is
// made, and with its ledger line `create`), then the repository:
// `restic cat config` exit 10 inits it; any other failure (exit 12, a key
// that does not open what is there) stops and never inits. The
// repository's config id is stored as meta.repo_id. The whole is
// serialised server-wide, and Locate is repeated inside, so no two
// processes can both create an archive for one domain; a binding already
// carried fails with ErrExists, a duplicate binding or an unfinished
// adoption with Locate's errors. On success the new archive's run.lock is
// held (Created.Lock).
//
// A failure before the owner file was written leaves nothing the next
// run finds, which then creates the archive under a new id. A failure
// after it leaves the archive in place (key, owner file, index without
// repo_id): the next run finds it by its binding, and FinishCreate
// completes it under its run.lock.
func Create(ctx context.Context, p Paths, s Spec, repoFor RepoFor, now time.Time) (*Created, error) {
	if err := s.validate(); err != nil {
		return nil, err
	}
	cl, err := takeLock(p.createLockPath(), CreateLockWait, "the archive create.lock", privateDir)
	if err != nil {
		return nil, err
	}
	created := false
	var rl *RunLock
	defer func() {
		cl.release()
		if !created {
			rl.Release()
		}
	}()
	if o, found, err := Locate(p, s.Binding); err != nil {
		return nil, err
	} else if found {
		return nil, fmt.Errorf("domain GUID %s: %w (%s)", s.Binding, ErrExists, o.AID)
	}
	var aid string
	for i := 0; ; i++ {
		if i == aidTries {
			return nil, errors.New("no free archive id was found")
		}
		if aid, err = newAID(); err != nil {
			return nil, err
		}
		taken, err := aidTaken(p, aid)
		if err != nil {
			return nil, err
		}
		if !taken {
			break
		}
	}
	if rl, err = LockRun(p, aid, 0); err != nil {
		return nil, err
	}
	if _, fresh, err := keys.EnsureArchiveKey(p.Keys, aid); err != nil {
		return nil, err
	} else if !fresh {
		return nil, fmt.Errorf("archive %s: a key appeared while the archive was being created", aid)
	}
	c, err := create(ctx, p, s, repoFor, now, aid, cl, rl)
	if err != nil {
		return nil, &KeyMadeError{AID: aid, Err: err}
	}
	created = true
	return c, nil
}

// KeyMadeError is a Create that failed after it made the archive's key:
// the key's escrow is due all the same (plan 5.8).
type KeyMadeError struct {
	AID string
	Err error
}

func (e *KeyMadeError) Error() string { return e.Err.Error() }
func (e *KeyMadeError) Unwrap() error { return e.Err }

// create is Create after the key was made, with create.lock (cl, released
// once the owner file exists) and archive aid's run.lock held.
func create(ctx context.Context, p Paths, s Spec, repoFor RepoFor, now time.Time, aid string, cl *flock, rl *RunLock) (*Created, error) {
	// The index comes before the owner file: until the owner file exists
	// nothing finds the archive (an orphan key or state directory only
	// keeps its id from being drawn again), and once it exists the index
	// does too, so FinishCreate can complete it.
	m := index.Meta{
		AID: aid, Binding: s.Binding, DomainID: s.DomainID, DomainName: s.DomainName,
		SubscriptionID: s.SubscriptionID, SubscriptionName: s.SubscriptionName, Account: accountJSON(s.Account),
		Destination: s.Destination, DestinationOwner: s.DestinationOwner, State: StateActive, StateSince: now.Unix(),
	}
	if err := createIndex(p.Index(aid), m); err != nil {
		return nil, err
	}
	if err := writeSummary(p, aid); err != nil {
		return nil, err
	}
	owner := keys.NewOwner(s.ownerSpec(aid), now)
	if err := writeNewOwner(p.Keys, owner); err != nil {
		return nil, err
	}
	if err := appendLedger(p, Entry{Event: EventCreate, AID: aid, Binding: s.Binding, By: s.By, ServerID: s.ServerID,
		Detail: map[string]string{"domain": s.DomainName, "domain_id": s.DomainID, "subscription_id": s.SubscriptionID, "account": s.Account.Login}}, now); err != nil {
		return nil, err
	}
	// Other processes may find the archive from here on; its run.lock
	// keeps them out until the repository exists.
	cl.release()
	id, err := FinishCreate(ctx, p, rl, repoFor)
	if err != nil {
		return nil, err
	}
	return &Created{Owner: owner, RepoID: id, Lock: rl}, nil
}

func (s Spec) validate() error {
	o := keys.NewOwner(s.ownerSpec("a0000000000000000"), time.Unix(0, 0))
	if err := o.Validate(); err != nil {
		return fmt.Errorf("archive of %s: %w", s.DomainName, err)
	}
	if s.ServerID == "" || s.By == "" || s.Destination == "" ||
		(s.DestinationOwner != config.OwnerProvider && s.DestinationOwner != config.OwnerClient) {
		return fmt.Errorf("archive of %s: the server id, the actor, the destination and its owner are required", s.DomainName)
	}
	return nil
}

// FinishCreate makes the repository of an archive whose index has no
// repo_id yet (Create's last step, or the completion of a Create that
// stopped before it), under the archive's run.lock, and returns the
// repository's config id. `restic cat config`: exit 10 inits the
// repository; success means a repository that this archive's own key
// opens (only an interrupted Create can have made one, since the key is
// random and new), whose id is taken; any other failure (12: the key does
// not open what is there) stops, and nothing is initialised over it. An
// index that already has a repo_id is returned as it is, with no restic
// call: comparing it with the repository is the run's own check.
func FinishCreate(ctx context.Context, p Paths, l *RunLock, repoFor RepoFor) (string, error) {
	aid := l.AID()
	if err := l.held(aid); err != nil {
		return "", err
	}
	w := index.NewWriter(p.Index(aid))
	m, err := readMeta(w)
	if err != nil {
		return "", err
	}
	if m.RepoID != "" {
		return m.RepoID, nil
	}
	key, err := keys.ArchiveKeyPath(p.Keys, aid)
	if err != nil {
		return "", err
	}
	repo, err := repoFor(aid, key)
	if err != nil {
		return "", err
	}
	id, err := repo.ConfigID(ctx)
	if restic.ExitCode(err) == restic.ExitNoRepository {
		if err := repo.Init(ctx); err != nil {
			return "", fmt.Errorf("archive %s: the repository could not be made: %w", aid, err)
		}
		id, err = repo.ConfigID(ctx)
	}
	if err != nil {
		return "", fmt.Errorf("archive %s: a repository with another key exists there, or it cannot be read, so it was not initialised: %w", aid, err)
	}
	if err := w.UpdateMeta(func(cur *index.Meta) error {
		if cur.RepoID != "" && cur.RepoID != id {
			return fmt.Errorf("archive %s: the index records repository %s", aid, cur.RepoID)
		}
		cur.RepoID = id
		return nil
	}); err != nil {
		return "", err
	}
	return id, nil
}

// NoteHost appends serverID to the archive's hosts when it is not the
// last entry (a changed host name never stops anything, plan 5.1 step 1),
// with a host-added ledger line, under the archive's run.lock. It reports
// whether it appended.
func NoteHost(p Paths, l *RunLock, serverID string, now time.Time) (bool, error) {
	aid := l.AID()
	if err := l.held(aid); err != nil {
		return false, err
	}
	if serverID == "" {
		return false, errors.New("no server id")
	}
	o, err := keys.ReadOwner(p.Keys, aid)
	if err != nil {
		return false, err
	}
	prev := o.Hosts[len(o.Hosts)-1].ServerID
	if !o.AddHost(serverID, now) {
		return false, nil
	}
	if err := keys.RewriteOwner(p.Keys, o); err != nil {
		return false, err
	}
	return true, AppendLedger(p, Entry{Event: EventHostAdded, AID: aid, Binding: o.Binding, From: prev, To: serverID, ServerID: serverID}, now)
}

func readMeta(w *index.Writer) (index.Meta, error) {
	var m index.Meta
	err := w.View(func(r *index.ReadTx) error {
		var err error
		m, err = r.Meta()
		return err
	})
	return m, err
}

func writeSummary(p Paths, aid string) error {
	var s index.Summary
	if err := index.NewWriter(p.Index(aid)).View(func(r *index.ReadTx) error {
		var err error
		s, err = r.Summarize()
		return err
	}); err != nil {
		return err
	}
	return index.WriteSummary(p.Summary(aid), s)
}
