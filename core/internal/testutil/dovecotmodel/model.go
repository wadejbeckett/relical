// Package dovecotmodel is a stateful model of Dovecot's doveadm over real
// Maildirs in a test's temporary directory, in Plesk's layout (namespace
// prefix "INBOX.", separator ".", Maildir++). It is the body of the fake
// doveadm (testutil/cmd/fakedoveadm) and is driven from tests through
// testutil.Dovecot.
//
// Every behaviour follows what Dovecot 2.3.19.1 and 2.4.5 did in the
// Dovecot lab of 6 November 2026 (docs/research/2026-11-06-dovecot-lab,
// cited "lab Qn") and in the pinned forms of task I2
// (docs/contract/0.3.0-pinned-dovecot.md, cited "I2 n"). What the model
// does not know it refuses loudly with exit 99 ("not modelled"), never
// with a silent exit 0.
package dovecotmodel

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"syscall"
	"time"
)

// ExitNotModelled is the exit code of a form the model does not know.
const ExitNotModelled = 99

// Model is the state of the fake Dovecot that lives outside the
// Maildirs: its version, users, configuration answers, faults and
// counters. It is model.json in the root directory.
type Model struct {
	// Version is "2.3" or "2.4". It decides the store's directory
	// encoding (2.4: UTF-8, mailbox_list_utf8 = yes; 2.3: modified
	// UTF-7), the config answer, the -p option of import, the exit code
	// for a missing folder name and the "cmd <name>: " prefix of errors.
	Version string           `json:"version"`
	Users   map[string]*User `json:"users"`
	// ConfigAnswer replaces the answer of "config -h mailbox_list_utf8"
	// when set; ConfigExit makes that command fail with this exit code.
	ConfigAnswer *string `json:"config_answer,omitempty"`
	ConfigExit   int     `json:"config_exit,omitempty"`
	Faults       []Fault `json:"faults,omitempty"`
	// LockWaitMS is how long a command waits on a held
	// dovecot-uidlist.lock before carrying on (Dovecot: about 244 s,
	// lab Q10).
	LockWaitMS int `json:"lock_wait_ms,omitempty"`
	// Now, unix seconds, replaces the clock for relative search dates
	// and new UIDVALIDITY values when not 0.
	Now int64 `json:"now,omitempty"`
	// Seq numbers every new mailbox GUID and UIDVALIDITY.
	Seq            uint64 `json:"seq"`
	LastValidity   uint32 `json:"last_validity"`
	GUIDNamespace  string `json:"guid_namespace"`
	CallCount      int    `json:"call_count"`
	ExpungeRemoved int    `json:"expunge_removed"`
}

// User is one mailbox.
type User struct {
	Maildir string `json:"maildir"`
	// QuotaKiB is the STORAGE limit in KiB; -1 is no limit.
	QuotaKiB int64 `json:"quota_kib"`
	// NoQuotaPlugin makes "quota" fail as Dovecot 2.3 does without the
	// quota plugin (exit 75, I2 10).
	NoQuotaPlugin bool `json:"no_quota_plugin,omitempty"`
}

// Fault makes the next matching calls fail or report errors.
type Fault struct {
	// Command is the command it applies to: "expunge", "fetch", "search",
	// "import", "mailbox status", "mailbox delete", "quota get", ...
	Command string `json:"command"`
	// Login limits the fault to one user when set.
	Login string `json:"login,omitempty"`
	// Exit is the exit code the call ends with.
	Exit int `json:"exit"`
	// Stderr is written to stderr (a line such as
	// "doveadm(alice@example.test): Error: ...").
	Stderr string `json:"stderr,omitempty"`
	// Run makes the command do its work before it ends with Exit and
	// Stderr; without it the command changes nothing (an expunge that
	// removes nothing and exits 0, when Exit is 0).
	Run bool `json:"run,omitempty"`
	// Stdout, without Run, is written to standard output as the whole
	// answer (a fetch whose rows come out of order, a vanished folder's
	// header-only answer).
	Stdout string `json:"stdout,omitempty"`
	// SleepMS delays the call, which stops on SIGTERM with exit 130.
	SleepMS int `json:"sleep_ms,omitempty"`
	// Times is how many calls the fault applies to; 0 is every call.
	Times int `json:"times,omitempty"`
	Used  int `json:"used,omitempty"`
}

// Call is one line of calls.jsonl.
type Call struct {
	Argv []string `json:"argv"`
	Exit int      `json:"exit"`
}

// Store is an open model: the root directory and its model, read under
// an exclusive flock that Close releases.
type Store struct {
	Root  string
	M     *Model
	lock  *os.File
	dirty bool
}

func modelPath(root string) string { return filepath.Join(root, "model.json") }

// Init writes a new model for version into root.
func Init(root, version string) error {
	if version != "2.3" && version != "2.4" {
		return fmt.Errorf("dovecot model version %q is neither 2.3 nor 2.4", version)
	}
	if err := os.MkdirAll(root, 0o700); err != nil {
		return err
	}
	m := &Model{Version: version, Users: map[string]*User{}, GUIDNamespace: root}
	b, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(modelPath(root), b, 0o600)
}

// Open locks root and reads its model.
func Open(root string) (*Store, error) {
	if root == "" {
		return nil, errors.New("FAKEDOVECOT_ROOT is not set")
	}
	f, err := os.OpenFile(filepath.Join(root, "lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		f.Close()
		return nil, err
	}
	b, err := os.ReadFile(modelPath(root))
	if err != nil {
		f.Close()
		return nil, err
	}
	var m Model
	if err := json.Unmarshal(b, &m); err != nil {
		f.Close()
		return nil, fmt.Errorf("model.json: %w", err)
	}
	if m.Users == nil {
		m.Users = map[string]*User{}
	}
	return &Store{Root: root, M: &m, lock: f}, nil
}

// Changed marks the model for writing on Close.
func (s *Store) Changed() { s.dirty = true }

// Close writes the model when it changed and releases the lock.
func (s *Store) Close() error {
	defer s.lock.Close()
	if !s.dirty {
		return nil
	}
	return s.Save()
}

// Save writes the model now, keeping the lock: a call that its caller
// stops with SIGTERM (a reader that refused the answer) still counts the
// fault it used.
func (s *Store) Save() error {
	b, err := json.MarshalIndent(s.M, "", "  ")
	if err != nil {
		return err
	}
	tmp := modelPath(s.Root) + ".tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, modelPath(s.Root))
}

// Now is the model's clock.
func (s *Store) Now() time.Time {
	if s.M.Now != 0 {
		return time.Unix(s.M.Now, 0)
	}
	return time.Now()
}

// NewGUID is a new mailbox GUID: 32 lower-case hex digits.
func (s *Store) NewGUID() string {
	s.M.Seq++
	s.Changed()
	h := sha256.Sum256([]byte(s.M.GUIDNamespace + "\x00" + strconv.FormatUint(s.M.Seq, 10)))
	return hex.EncodeToString(h[:16])
}

// NewValidity is a new UIDVALIDITY: the clock, and always above the last.
func (s *Store) NewValidity() uint32 {
	v := uint32(s.Now().Unix())
	if v <= s.M.LastValidity {
		v = s.M.LastValidity + 1
	}
	s.M.LastValidity = v
	s.Changed()
	return v
}

// LogCall appends one call to calls.jsonl.
func LogCall(root string, argv []string, exit int) error {
	f, err := os.OpenFile(filepath.Join(root, "calls.jsonl"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer f.Close()
	b, err := json.Marshal(Call{Argv: argv, Exit: exit})
	if err != nil {
		return err
	}
	_, err = f.Write(append(b, '\n'))
	return err
}

// ReadCalls reads calls.jsonl.
func ReadCalls(root string) ([]Call, error) {
	b, err := os.ReadFile(filepath.Join(root, "calls.jsonl"))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var out []Call
	for _, l := range splitLines(string(b)) {
		var c Call
		if err := json.Unmarshal([]byte(l), &c); err != nil {
			return nil, err
		}
		out = append(out, c)
	}
	return out, nil
}

func splitLines(s string) []string {
	var out []string
	start := 0
	for i := 0; i < len(s); i++ {
		if s[i] == '\n' {
			if i > start {
				out = append(out, s[start:i])
			}
			start = i + 1
		}
	}
	if start < len(s) {
		out = append(out, s[start:])
	}
	return out
}

// UTF8Store reports whether the store keeps folder directory names in
// UTF-8 (2.4) rather than modified UTF-7 (2.3).
func (m *Model) UTF8Store() bool { return m.Version == "2.4" }
