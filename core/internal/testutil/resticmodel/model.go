// Package resticmodel is a stateful model of a restic 0.19.1 repository
// on local disk: the body of the fake restic (testutil/cmd/fakerestic),
// driven from tests through testutil.Restic.
//
// A backup really stores the files it is given: content-addressed blobs
// in packs (one pack per backup), snapshots with their tags and host
// names, and an index from blob to pack. dump, restore, ls and find read
// them back, so a test can drop a pack, damage one blob, or make a
// snapshot file unreadable and see restic's own failure. The output forms
// are the ones restic 0.19.1 printed in the runs recorded in the fake's
// tests (testutil/fakerestic_integration_test.go compares them with the
// real binary). A form the model does not know is refused with exit 99
// ("not modelled"), never answered with a silent exit 0.
package resticmodel

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

// ExitNotModelled is the exit code of a form the model does not know.
const ExitNotModelled = 99

// restic's exit codes.
const (
	exitFatal    = 1
	exitPartial  = 3
	exitNoRepo   = 10
	exitLocked   = 11
	exitPassword = 12
	exitSignal   = 130
)

// Model is the fake's state outside the repositories (model.json in the
// root directory).
type Model struct {
	Faults []Fault `json:"faults,omitempty"`
	// RetryLockCapMS bounds how long --retry-lock waits, so that a test
	// of a held lock does not wait the runner's 30 minutes. Default 200.
	RetryLockCapMS int `json:"retry_lock_cap_ms,omitempty"`
	// CheckDelayMS keeps "check" running, holding its exclusive lock.
	CheckDelayMS int `json:"check_delay_ms,omitempty"`
	// Now, unix seconds, replaces the clock for snapshot times when not 0.
	Now int64 `json:"now,omitempty"`
	// Hostname is the host recorded when backup has no --host.
	Hostname string `json:"hostname"`
	Seq      uint64 `json:"seq"`
}

// Fault makes matching calls fail.
type Fault struct {
	// Command: "backup", "dump", "restore", "snapshots", "list", "ls",
	// "check", "find", "repair", "cat", "init", "stats", "unlock", or "*"
	// for every command.
	Command string `json:"command"`
	// Sub limits the fault to one subcommand, the command's first
	// argument ("packs" of "repair packs").
	Sub string `json:"sub,omitempty"`
	// Repo limits the fault to one repository (its RESTIC_REPOSITORY).
	Repo   string `json:"repo,omitempty"`
	Exit   int    `json:"exit"`
	Stderr string `json:"stderr,omitempty"`
	// Run makes the command do its work before ending with Exit and Stderr.
	Run bool `json:"run,omitempty"`
	// Stdout, without Run, is the command's whole standard output (a
	// backup summary of a dry run, say).
	Stdout string `json:"stdout,omitempty"`
	// SleepMS delays the call (holding no lock); SIGTERM ends it with 130.
	SleepMS int `json:"sleep_ms,omitempty"`
	Times   int `json:"times,omitempty"` // 0: every call
	Used    int `json:"used,omitempty"`
}

// Call is one line of calls.jsonl.
type Call struct {
	Argv []string `json:"argv"`
	Repo string   `json:"repo"`
	Exit int      `json:"exit"`
	// PasswordInEnv: RESTIC_PASSWORD was set (the runner must pass a file).
	PasswordInEnv bool `json:"password_in_env,omitempty"`
}

// Init writes a new model into root.
func Init(root string) error {
	if err := os.MkdirAll(filepath.Join(root, "repos"), 0o700); err != nil {
		return err
	}
	return writeJSON(filepath.Join(root, "model.json"), &Model{Hostname: "fakehost", RetryLockCapMS: 200})
}

// Edit changes the model under its flock.
func Edit(root string, fn func(m *Model)) error {
	f, err := lockFile(filepath.Join(root, "lock"))
	if err != nil {
		return err
	}
	defer f.Close()
	var m Model
	if err := readJSON(filepath.Join(root, "model.json"), &m); err != nil {
		return err
	}
	fn(&m)
	return writeJSON(filepath.Join(root, "model.json"), &m)
}

// Read reads the model.
func Read(root string) (*Model, error) {
	var m Model
	err := Edit(root, func(mm *Model) { m = *mm })
	return &m, err
}

func lockFile(p string) (*os.File, error) {
	f, err := os.OpenFile(p, os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		f.Close()
		return nil, err
	}
	return f, nil
}

func readJSON(p string, v any) error {
	b, err := os.ReadFile(p)
	if err != nil {
		return err
	}
	if err := json.Unmarshal(b, v); err != nil {
		return fmt.Errorf("%s: %w", p, err)
	}
	return nil
}

func writeJSON(p string, v any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	tmp := p + ".fake-tmp"
	if err := os.WriteFile(tmp, b, 0o600); err != nil {
		return err
	}
	return os.Rename(tmp, p)
}

// LogCall appends a call to calls.jsonl.
func LogCall(root string, c Call) error {
	f, err := lockFile(filepath.Join(root, "lock"))
	if err != nil {
		return err
	}
	defer f.Close()
	log, err := os.OpenFile(filepath.Join(root, "calls.jsonl"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		return err
	}
	defer log.Close()
	b, err := json.Marshal(c)
	if err != nil {
		return err
	}
	_, err = log.Write(append(b, '\n'))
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
	dec := json.NewDecoder(bytesReader(b))
	for dec.More() {
		var c Call
		if err := dec.Decode(&c); err != nil {
			return nil, err
		}
		out = append(out, c)
	}
	return out, nil
}

// takeFault takes the first fault for command (with its first argument
// sub) on repo, and the clock and counters the call needs, in one locked
// step.
func takeFault(root, command, sub, repo string) (*Fault, *Model, error) {
	var hit *Fault
	var snap Model
	err := Edit(root, func(m *Model) {
		for i := range m.Faults {
			f := &m.Faults[i]
			if (f.Command != command && f.Command != "*") || (f.Sub != "" && f.Sub != sub) || (f.Repo != "" && f.Repo != repo) || (f.Times > 0 && f.Used >= f.Times) {
				continue
			}
			f.Used++
			c := *f
			hit = &c
			break
		}
		snap = *m
	})
	return hit, &snap, err
}

// nextSeq takes a number from the model's counter.
func nextSeq(root string) (uint64, error) {
	var n uint64
	err := Edit(root, func(m *Model) { m.Seq++; n = m.Seq })
	return n, err
}

func (m *Model) now() time.Time {
	if m.Now != 0 {
		return time.Unix(m.Now, 0)
	}
	return time.Now()
}
