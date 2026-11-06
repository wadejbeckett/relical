package job

import (
	"fmt"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// The test binary, re-executed with recordHelperDir set, is a second
// relical process that records results into that state directory.
const (
	recordHelperDir    = "RELICAL_TEST_RECORD_DIR"
	recordHelperPrefix = "RELICAL_TEST_RECORD_PREFIX"
	recordHelperCount  = "RELICAL_TEST_RECORD_COUNT"
)

func TestMain(m *testing.M) {
	if dir := os.Getenv(recordHelperDir); dir != "" {
		os.Exit(recordHelper(dir, os.Getenv(recordHelperPrefix), os.Getenv(recordHelperCount)))
	}
	os.Exit(m.Run())
}

// recordHelper records count results, one Record call each, under unit
// keys <prefix><i>.
func recordHelper(dir, prefix, count string) int {
	n, err := strconv.Atoi(count)
	if err != nil {
		fmt.Fprintln(os.Stderr, "count:", err)
		return 1
	}
	e := Env{Cfg: &config.Config{StateDir: dir}}
	for i := 0; i < n; i++ {
		r := Result{Subscription: "example.test", Unit: fmt.Sprintf("%s%d", prefix, i), Action: "backup", OK: true}
		if err := e.Record([]Result{r}); err != nil {
			fmt.Fprintln(os.Stderr, err)
			return 1
		}
	}
	return 0
}

// Two processes recording different keys at the same time lose none of
// them: each read-merge-write of state.json runs under state.lock.
func TestRecordFromTwoProcessesLosesNothing(t *testing.T) {
	dir := t.TempDir()
	const n = 200
	var wg sync.WaitGroup
	errs := make([]error, 2)
	outs := make([][]byte, 2)
	for i, prefix := range []string{"p1-", "p2-"} {
		wg.Add(1)
		go func(i int, prefix string) {
			defer wg.Done()
			cmd := exec.Command(os.Args[0], "-test.run=^$")
			cmd.Env = append(os.Environ(), recordHelperDir+"="+dir, recordHelperPrefix+"="+prefix, recordHelperCount+"="+strconv.Itoa(n))
			outs[i], errs[i] = cmd.CombinedOutput()
		}(i, prefix)
	}
	wg.Wait()
	for i := range errs {
		if errs[i] != nil {
			t.Fatalf("process %d: %v: %s", i+1, errs[i], outs[i])
		}
	}
	st, err := ReadState(dir)
	if err != nil {
		t.Fatal(err)
	}
	var lost []string
	for _, prefix := range []string{"p1-", "p2-"} {
		for i := 0; i < n; i++ {
			if k := fmt.Sprintf("%s%d", prefix, i); !st["example.test"][k]["backup"].OK {
				lost = append(lost, k)
			}
		}
	}
	if len(lost) > 0 || len(st["example.test"]) != 2*n {
		t.Fatalf("%d keys in state.json, want %d; lost %d: %s", len(st["example.test"]), 2*n, len(lost), strings.Join(lost, " "))
	}
}

func TestLockStateWaitsForTheHolder(t *testing.T) {
	dir := t.TempDir()
	unlock, err := LockState(dir, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	start := time.Now()
	if _, err := LockState(dir, 100*time.Millisecond); err == nil || !strings.Contains(err.Error(), "state.lock") {
		t.Fatalf("a held lock was taken: %v", err)
	}
	if d := time.Since(start); d < 100*time.Millisecond {
		t.Errorf("gave up after %s, before its wait", d)
	}
	go func() {
		time.Sleep(100 * time.Millisecond)
		unlock()
	}()
	u2, err := LockState(dir, 5*time.Second)
	if err != nil {
		t.Fatalf("not taken after the holder released it: %v", err)
	}
	u2()
}

// Record writes nothing while another process holds state.lock beyond the
// wait, and says why.
func TestRecordTakesTheStateLock(t *testing.T) {
	e, _, _ := setup(t, "local")
	saved := StateLockWait
	StateLockWait = 100 * time.Millisecond
	t.Cleanup(func() { StateLockWait = saved })
	unlock, err := LockState(e.Cfg.StateDir, time.Second)
	if err != nil {
		t.Fatal(err)
	}
	err = e.Record([]Result{{Subscription: "example.test", Unit: "mail", Action: "backup", OK: true}})
	unlock()
	if err == nil || !strings.Contains(err.Error(), "state.lock") {
		t.Fatalf("Record did not wait for state.lock: %v", err)
	}
	if st, err := ReadState(e.Cfg.StateDir); err != nil || len(st) != 0 {
		t.Fatalf("state written without the lock: %+v %v", st, err)
	}
	if err := e.Record([]Result{{Subscription: "example.test", Unit: "mail", Action: "backup", OK: true}}); err != nil {
		t.Fatal(err)
	}
}
