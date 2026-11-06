// Package index keeps an archive's index (`index.db`, bbolt): what the
// archive repository holds, message by message, and the state of every
// content, snapshot, run, alarm and removal.
//
// Writes are typed transactions, each one bbolt transaction, so a crash at
// any point leaves the state before or after it, never between. A Writer
// opens the file for each transaction and closes it after (waiting at most
// two minutes for the lock), and never creates it: only Create does, and
// Replay fills a file Create made. Readers (Read) open read-only, wait at
// most five seconds, copy out what they need inside one read transaction
// and close before returning, so no reader holds the file while it runs an
// external command. Every iteration walks a cursor: no bucket is loaded
// into memory whole.
//
// The `content` bucket (SHA-256 to content number) is keyed by a hash, so
// a batch of new contents would touch nearly every page of it in one
// transaction and the heap would grow with the archive. A batch therefore
// records its new contents in the small `cnew` bucket, which lookups read
// beside `content`, and they are moved into `content` afterwards in
// transactions of a few thousand sorted keys. A content is in exactly one
// of the two at every commit, so a crash between those transactions loses
// nothing; the next CommitBatch finishes the move first.
//
// Keys and integers are big-endian. Message instances are keyed by folder
// GUID, UIDVALIDITY and UID, so the instances of a folder whose UIDVALIDITY
// changed stay beside the new ones instead of being overwritten.
package index

import (
	"encoding/binary"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"time"

	bolt "go.etcd.io/bbolt"
)

// Schema is the value of meta.schema this package writes and reads.
const Schema = 1

// Lock timeouts (3.4).
const (
	WriterTimeout = 2 * time.Minute
	ReaderTimeout = 5 * time.Second
)

var (
	bMeta      = []byte("meta")
	bSnap      = []byte("snap")
	bSnapID    = []byte("snapid")
	bContent   = []byte("content")
	bCnew      = []byte("cnew")
	bCnum      = []byte("cnum")
	bCref      = []byte("cref")
	bMbx       = []byte("mbx")
	bFolder    = []byte("folder")
	bInst      = []byte("inst")
	bRuns      = []byte("runs")
	bPend      = []byte("pend")
	bAlarms    = []byte("alarms")
	bAckedSnap = []byte("ackedsnap")
	bPlans     = []byte("plans")
	bPlanItem  = []byte("planitem")
	bGrace     = []byte("grace")
	bJournal   = []byte("journal")

	allBuckets = [][]byte{bMeta, bSnap, bSnapID, bContent, bCnew, bCnum, bCref, bMbx, bFolder, bInst,
		bRuns, bPend, bAlarms, bAckedSnap, bPlans, bPlanItem, bGrace, bJournal}

	keyGraceCurrent   = []byte("current")
	keyJournalRemoval = []byte("removal")
)

// Errors.
var (
	// ErrMissing: the index file does not exist. Nothing but Create makes it.
	ErrMissing = errors.New("archive index: index.db does not exist")
	// ErrBusy: the file lock was not had within the timeout. A reader falls
	// back to summary.json; a writer leaves the batch to the next reconcile.
	ErrBusy = errors.New("archive index: index.db is busy")
	// ErrNotIndex: the file is empty, or not an archive index of this schema.
	ErrNotIndex = errors.New("archive index: not an archive index of schema 1")
	// ErrNotFound: a record a transaction needs is not in the index.
	ErrNotFound = errors.New("archive index: not found")
	// ErrConflict: the transaction contradicts what the index holds.
	ErrConflict = errors.New("archive index: conflicts with the index")
)

func notFound(format string, a ...any) error {
	return fmt.Errorf("%w: %s", ErrNotFound, fmt.Sprintf(format, a...))
}

func conflict(format string, a ...any) error {
	return fmt.Errorf("%w: %s", ErrConflict, fmt.Sprintf(format, a...))
}

// SnapID is a restic snapshot id; SHA a content's SHA-256; GUID a Dovecot
// folder or INBOX GUID.
type (
	SnapID [32]byte
	SHA    [32]byte
	GUID   [16]byte
)

func (s SnapID) String() string { return hex.EncodeToString(s[:]) }
func (s SHA) String() string    { return hex.EncodeToString(s[:]) }
func (g GUID) String() string   { return hex.EncodeToString(g[:]) }

func parseHex(dst []byte, s string) error {
	if len(s) != 2*len(dst) {
		return fmt.Errorf("%q is not %d lower-case hex digits", s, 2*len(dst))
	}
	for _, c := range s {
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f') {
			return fmt.Errorf("%q is not %d lower-case hex digits", s, 2*len(dst))
		}
	}
	_, err := hex.Decode(dst, []byte(s))
	return err
}

// ParseSnapID parses 64 lower-case hex digits.
func ParseSnapID(s string) (SnapID, error) {
	var v SnapID
	return v, parseHex(v[:], s)
}

// ParseSHA parses 64 lower-case hex digits.
func ParseSHA(s string) (SHA, error) {
	var v SHA
	return v, parseHex(v[:], s)
}

// ParseGUID parses 32 lower-case hex digits.
func ParseGUID(s string) (GUID, error) {
	var v GUID
	return v, parseHex(v[:], s)
}

// openFile is bbolt's file opener for every open but Create's: it never
// creates the file and refuses an empty one, which bbolt would otherwise
// initialise as a fresh database.
func openFile(name string, flag int, perm os.FileMode) (*os.File, error) {
	f, err := os.OpenFile(name, flag&^os.O_CREATE, perm)
	if err != nil {
		if errors.Is(err, os.ErrNotExist) {
			return nil, fmt.Errorf("%w (%s)", ErrMissing, name)
		}
		return nil, err
	}
	st, err := f.Stat()
	if err != nil {
		f.Close()
		return nil, err
	}
	if !st.Mode().IsRegular() || st.Size() == 0 {
		f.Close()
		return nil, fmt.Errorf("%w (%s is empty or not a regular file)", ErrNotIndex, name)
	}
	return f, nil
}

// createFile is Create's opener: the file must not exist.
func createFile(name string, flag int, perm os.FileMode) (*os.File, error) {
	return os.OpenFile(name, flag|os.O_CREATE|os.O_EXCL, 0o600)
}

func openDB(path string, readOnly bool, timeout time.Duration) (*bolt.DB, error) {
	db, err := bolt.Open(path, 0o600, &bolt.Options{
		Timeout:      timeout,
		ReadOnly:     readOnly,
		OpenFile:     openFile,
		FreelistType: bolt.FreelistMapType,
	})
	if err != nil {
		if errors.Is(err, bolt.ErrTimeout) {
			return nil, fmt.Errorf("%w (%s)", ErrBusy, path)
		}
		if errors.Is(err, bolt.ErrInvalid) || errors.Is(err, bolt.ErrVersionMismatch) || errors.Is(err, bolt.ErrChecksum) {
			return nil, fmt.Errorf("%w (%s: %v)", ErrNotIndex, path, err)
		}
		return nil, err
	}
	return db, nil
}

// checkSchema refuses a database that is not an archive index of this
// schema: every bucket present, meta.schema 1 and an archive id.
func checkSchema(tx *bolt.Tx) error {
	for _, b := range allBuckets {
		if tx.Bucket(b) == nil {
			return fmt.Errorf("%w (no bucket %s)", ErrNotIndex, b)
		}
	}
	m := tx.Bucket(bMeta)
	s := m.Get([]byte("schema"))
	if len(s) != 8 || binary.BigEndian.Uint64(s) != Schema {
		return ErrNotIndex
	}
	if len(m.Get([]byte("aid"))) == 0 {
		return fmt.Errorf("%w (no archive id)", ErrNotIndex)
	}
	return nil
}

// Read opens the index read-only (waiting at most ReaderTimeout), runs fn
// in one read transaction and closes the file before it returns. fn must
// copy out whatever it keeps; the records it is given are copies already.
func Read(path string, fn func(*ReadTx) error) error {
	return readWith(path, ReaderTimeout, fn)
}

func readWith(path string, timeout time.Duration, fn func(*ReadTx) error) error {
	db, err := openDB(path, true, timeout)
	if err != nil {
		return err
	}
	defer db.Close()
	return db.View(func(tx *bolt.Tx) error {
		if err := checkSchema(tx); err != nil {
			return err
		}
		return fn(&ReadTx{tx: tx})
	})
}

// Create makes a new index at path with the archive's identity in meta, all
// buckets and schema 1. The file must not exist; its directory is made with
// mode 0700 when missing and must not be open to others. A crash inside
// Create leaves a file that every open refuses as ErrNotIndex.
func Create(path string, m Meta) error {
	if !validAID(m.AID) {
		return fmt.Errorf("archive index: archive id %q", m.AID)
	}
	if err := ensureDir(path); err != nil {
		return err
	}
	db, err := bolt.Open(path, 0o600, &bolt.Options{Timeout: WriterTimeout, OpenFile: createFile, FreelistType: bolt.FreelistMapType})
	if err != nil {
		return err
	}
	m.Schema = Schema
	err = db.Update(func(tx *bolt.Tx) error {
		for _, b := range allBuckets {
			if _, err := tx.CreateBucket(b); err != nil {
				return err
			}
		}
		return putMeta(plainStore{tx}, Meta{}, m)
	})
	if cerr := db.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		os.Remove(path)
		return err
	}
	return syncParent(path)
}
