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
// file. A last line that a crash cut short is ended first, so the new
// line is always whole on its own line.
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
	st, err := f.Stat()
	if err != nil {
		return err
	}
	line := append(b, '\n')
	if st.Size() > 0 {
		last := make([]byte, 1)
		if _, err := f.ReadAt(last, st.Size()-1); err != nil {
			return err
		}
		if last[0] != '\n' {
			line = append([]byte{'\n'}, line...)
		}
	}
	if _, err := f.Write(line); err != nil {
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
