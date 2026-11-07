package archive

import (
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

// The ledger (`<state>/archive/ledger.jsonl`, plan 3.5) is the server-wide
// record of the events no single archive index owns: creation, hosts,
// owner and state changes, adoption steps, retirement, duplicate
// bindings, acknowledgements, repairs and purges. Each line is one JSON
// object appended with O_APPEND and synced before the call returns.

// Ledger events.
const (
	EventCreate           = "create"
	EventHostAdded        = "host-added"
	EventState            = "state"
	EventSubscriptionMove = "subscription-moved"
	EventRenamed          = "renamed"
	EventDomainID         = "domain-id-changed"
	EventAccountLogin     = "account-login-changed"
	EventDuplicateBinding = "duplicate-binding"
	EventAdoptStart       = "adopt-start"
	EventAdoptDone        = "adopt-done"
	// EventAck: an administrator acknowledged an alarm (archive-ack).
	EventAck = "ack"
	// EventLostRecovered: a snapshot reconcile had marked lost is in the
	// repository again and was read back (plan 5.6 step 6).
	EventLostRecovered = "lost-recovered"
	// EventRetire: adoption retired an archive (AID) into the adopting
	// one (To); Binding is the domain GUID it carried until then.
	EventRetire = "retire"
	// EventAdopt: an archive (AID) took the binding of the domain it was
	// adopted into (Binding; From is the binding it had before).
	EventAdopt = "adopt"
	// The steps of a purge (plan 6.4): purge-start records guards 4 and
	// 5; purge-delete is written right before the first delete batch,
	// after the last re-check of guards 1, 2 and 6, so a purge that
	// stops after it is always completed and never checked again;
	// purge-aborted ends one that stopped before it with nothing
	// deleted; purge-done ends a completed one.
	EventPurgeStart   = "purge-start"
	EventPurgeDelete  = "purge-delete"
	EventPurgeAborted = "purge-aborted"
	EventPurgeDone    = "purge-done"
)

// Entry is one ledger line. AIDs are the carriers of a duplicate binding,
// or the archives an adoption retires; Binding the domain GUID the event
// is about.
type Entry struct {
	At       string            `json:"at"`
	Event    string            `json:"event"`
	AID      string            `json:"aid,omitempty"`
	Binding  string            `json:"binding,omitempty"`
	AIDs     []string          `json:"aids,omitempty"`
	By       string            `json:"by,omitempty"`
	From     string            `json:"from,omitempty"`
	To       string            `json:"to,omitempty"`
	Reason   string            `json:"reason,omitempty"`
	ServerID string            `json:"server_id,omitempty"`
	Detail   map[string]string `json:"detail,omitempty"`
}

func stamp(t time.Time) string { return t.UTC().Format(time.RFC3339) }

// AppendLedger appends e (its At set from now when empty) and syncs the
// file. A last line without its newline is a write a crash cut short: its
// writer never got past that write and its sync, so nothing relied on it,
// and it is cut off (and the cut synced) before the new line is written.
// The ledger stays readable, and a broken line in the middle of it is
// always a completed write. Appenders hold an exclusive lock on the file
// for the whole append, so a cut never takes another writer's line.
func AppendLedger(p Paths, e Entry, now time.Time) error {
	if e.Event == "" {
		return errors.New("ledger: an entry needs an event")
	}
	if e.At == "" {
		e.At = stamp(now)
	}
	b, err := json.Marshal(e)
	if err != nil {
		return err
	}
	if err := ensureStateDir(p); err != nil {
		return err
	}
	f, err := os.OpenFile(p.Ledger(), os.O_RDWR|os.O_APPEND|os.O_CREATE, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		return fmt.Errorf("ledger: lock %s: %w", p.Ledger(), err)
	}
	defer syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	if err := dropCutShort(f); err != nil {
		return fmt.Errorf("ledger: drop the cut-short last line of %s: %w", p.Ledger(), err)
	}
	if _, err := f.Write(append(b, '\n')); err != nil {
		return err
	}
	return f.Sync()
}

// dropCutShort truncates f to just after its last newline, when it does
// not already end with one, and syncs the truncation.
func dropCutShort(f *os.File) error {
	st, err := f.Stat()
	if err != nil {
		return err
	}
	size := st.Size()
	if size == 0 {
		return nil
	}
	end := size
	buf := make([]byte, 64*1024)
	for end > 0 {
		n := int64(len(buf))
		if n > end {
			n = end
		}
		chunk := buf[:n]
		if _, err := f.ReadAt(chunk, end-n); err != nil {
			return err
		}
		if i := bytes.LastIndexByte(chunk, '\n'); i >= 0 {
			end = end - n + int64(i) + 1
			break
		}
		end -= n
	}
	if end == size {
		return nil
	}
	if err := f.Truncate(end); err != nil {
		return err
	}
	return f.Sync()
}

// ReadLedger reads every line. A last line without its newline is a write
// a crash cut short: it never completed, so it is left out. Any other line
// that is not an entry fails the read, since it may be an adoption step.
func ReadLedger(p Paths) ([]Entry, error) {
	f, err := os.Open(p.Ledger())
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	var out []Entry
	r := bufio.NewReader(f)
	for n := 1; ; n++ {
		line, err := r.ReadBytes('\n')
		if errors.Is(err, io.EOF) {
			return out, nil // a cut-short last line or nothing
		}
		if err != nil {
			return nil, err
		}
		line = bytes.TrimSuffix(line, []byte{'\n'})
		if len(bytes.TrimSpace(line)) == 0 {
			continue
		}
		var e Entry
		if err := json.Unmarshal(line, &e); err != nil || e.Event == "" {
			return nil, fmt.Errorf("%s line %d is not a ledger entry: %q", p.Ledger(), n, line)
		}
		out = append(out, e)
	}
}

// adoptions are the adoptions whose adopt-start has no adopt-done yet.
type adoptions struct {
	bindings map[string]bool // the domain GUIDs being adopted
	aids     map[string]bool // the adopting archive and the ones it retires
}

func pendingAdoptions(entries []Entry) adoptions {
	open := map[string]Entry{}
	for _, e := range entries {
		switch e.Event {
		case EventAdoptStart:
			open[e.Binding] = e
		case EventAdoptDone:
			delete(open, e.Binding)
		}
	}
	a := adoptions{bindings: map[string]bool{}, aids: map[string]bool{}}
	for b, e := range open {
		a.bindings[b] = true
		if e.AID != "" {
			a.aids[e.AID] = true
		}
		for _, x := range e.AIDs {
			a.aids[x] = true
		}
	}
	return a
}

// RecordDuplicate writes a duplicate-binding line the first time a set of
// carriers is seen for a binding: again only when the carriers change or
// an adoption of the binding finished since. It reports whether it wrote.
func RecordDuplicate(p Paths, d *DuplicateBindingError, now time.Time) (bool, error) {
	entries, err := ReadLedger(p)
	if err != nil {
		return false, err
	}
	var last *Entry
	for i := range entries {
		e := &entries[i]
		if e.Binding != d.Binding {
			continue
		}
		switch e.Event {
		case EventDuplicateBinding:
			last = e
		case EventAdoptDone:
			last = nil
		}
	}
	if last != nil && sameSet(last.AIDs, d.AIDs) {
		return false, nil
	}
	return true, AppendLedger(p, Entry{Event: EventDuplicateBinding, Binding: d.Binding, AIDs: d.AIDs}, now)
}

func sameSet(a, b []string) bool {
	if len(a) != len(b) {
		return false
	}
	m := map[string]int{}
	for _, x := range a {
		m[x]++
	}
	for _, x := range b {
		if m[x] == 0 {
			return false
		}
		m[x]--
	}
	return true
}

func ensureStateDir(p Paths) error {
	dir := filepath.Dir(p.Ledger())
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
