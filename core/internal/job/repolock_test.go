package job

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// fastRepoLock shortens the repository lock's poll for a test.
func fastRepoLock(t *testing.T) {
	t.Helper()
	old := RepoLockPoll
	RepoLockPoll = 5 * time.Millisecond
	t.Cleanup(func() { RepoLockPoll = old })
}

// notes collects an Env's notes for the run log.
type notes struct {
	mu sync.Mutex
	l  []string
}

func (n *notes) add(s string) { n.mu.Lock(); n.l = append(n.l, s); n.mu.Unlock() }

func (n *notes) all() []string {
	n.mu.Lock()
	defer n.mu.Unlock()
	return append([]string{}, n.l...)
}

func (n *notes) has(prefix string) bool {
	for _, s := range n.all() {
		if strings.HasPrefix(s, prefix) {
			return true
		}
	}
	return false
}

// eventually waits up to five seconds for cond.
func eventually(t *testing.T, what string, cond func() bool) {
	t.Helper()
	for end := time.Now().Add(5 * time.Second); time.Now().Before(end); time.Sleep(5 * time.Millisecond) {
		if cond() {
			return
		}
	}
	t.Fatalf("timed out waiting for %s", what)
}

// hold takes the repository lock of repository as another run would.
func hold(t *testing.T, stateDir, repository string, exclusive bool) func() {
	t.Helper()
	l, err := TakeRepoLock(context.Background(), stateDir, repository, exclusive, nil)
	if err != nil {
		t.Fatal(err)
	}
	return l.Release
}

// free is whether the repository lock of repository could be taken
// exclusively right now (nothing holds it), tried without waiting.
func free(t *testing.T, stateDir, repository string) bool {
	t.Helper()
	f, err := os.OpenFile(filepath.Join(stateDir, "locks", RepoLockBase(repository)+".lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		return false
	}
	syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	return true
}

// lockFiles lists the state directory's locks/.
func lockFiles(t *testing.T, stateDir string) []string {
	t.Helper()
	es, err := os.ReadDir(filepath.Join(stateDir, "locks"))
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		t.Fatal(err)
	}
	var out []string
	for _, e := range es {
		out = append(out, e.Name())
	}
	sort.Strings(out)
	return out
}

// The lock files are repo-<the first 16 hex digits of the SHA-256 of the
// repository string, {subscription} filled in>.lock and .intent, never
// job-*.lock (the extension reads those as running jobs). Two destination
// names with the same repository share one lock; two subscriptions do
// not.
func TestRepoLockFilesAreKeyedByTheRepository(t *testing.T) {
	sum := sha256.Sum256([]byte("/other/example.test"))
	if got, want := RepoLockBase("/other/example.test"), "repo-"+hex.EncodeToString(sum[:])[:16]; got != want {
		t.Fatalf("%s, want %s", got, want)
	}
	if !regexp.MustCompile(`^repo-[0-9a-f]{16}$`).MatchString(RepoLockBase("sftp:u000000-sub1@sftp.example.test:relical/example.test")) {
		t.Fatal(RepoLockBase("sftp:u000000-sub1@sftp.example.test:relical/example.test"))
	}

	e, _, _ := jobEnv(t)
	e.Cfg.Destinations["alias"] = config.Destination{Repository: "/other/{subscription}", Prune: "local"}
	files := func(dest, sub string) []string {
		t.Helper()
		dir := t.TempDir()
		c := *e.Cfg
		c.StateDir = dir
		e := e
		e.Cfg = &c
		j := *e.Job
		j.Destination = dest
		e.Job = &j
		release, err := e.lockRepository(context.Background(), mustSub(t, e, sub), true)
		if err != nil {
			t.Fatal(err)
		}
		release()
		return lockFiles(t, dir)
	}
	got := files("other", "example.test")
	base := RepoLockBase("/other/example.test")
	if strings.Join(got, " ") != base+".intent "+base+".lock" {
		t.Fatalf("lock files %v, want %s.intent and %s.lock", got, base, base)
	}
	for _, f := range got {
		if strings.HasPrefix(f, "job-") {
			t.Errorf("%s reads as a running job", f)
		}
	}
	if alias := files("alias", "example.test"); strings.Join(alias, " ") != strings.Join(got, " ") {
		t.Errorf("two destination names with one repository: %v and %v", got, alias)
	}
	if other := files("other", "other.example.test"); strings.Join(other, " ") == strings.Join(got, " ") {
		t.Errorf("two subscriptions share a lock: %v", other)
	}
}

// Shared holders run side by side; an exclusive taker waits for them, and
// a shared taker waits for an exclusive holder.
func TestRepoLockSharedAndExclusive(t *testing.T) {
	fastRepoLock(t)
	dir := t.TempDir()
	const repo = "/repo/example.test"
	try := func(exclusive bool) (bool, bool) {
		t.Helper()
		ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
		defer cancel()
		waited := false
		l, err := TakeRepoLock(ctx, dir, repo, exclusive, func() { waited = true })
		if err != nil {
			if !errors.Is(err, context.DeadlineExceeded) {
				t.Fatal(err)
			}
			return false, waited
		}
		l.Release()
		return true, waited
	}
	s1 := hold(t, dir, repo, false)
	if got, waited := try(false); !got || waited {
		t.Errorf("a second shared taker beside a shared holder: got %v, waited %v", got, waited)
	}
	if got, waited := try(true); got || !waited {
		t.Errorf("an exclusive taker beside a shared holder: got %v, waited %v", got, waited)
	}
	s1()
	x := hold(t, dir, repo, true)
	if got, waited := try(false); got || !waited {
		t.Errorf("a shared taker beside an exclusive holder: got %v, waited %v", got, waited)
	}
	if got, _ := try(true); got {
		t.Error("two exclusive holders")
	}
	x()
	if got, waited := try(true); !got || waited {
		t.Errorf("exclusive once free: got %v, waited %v", got, waited)
	}
	// Another repository is another lock.
	x = hold(t, dir, repo, true)
	defer x()
	if _, err := TakeRepoLock(context.Background(), dir, "/repo/other.example.test", true, nil); err != nil {
		t.Errorf("another repository: %v", err)
	}
}

// Writer preference: a forget waiting behind a stream of overlapping
// shared holders (each new one starting before the last ends, so the
// repository is never free of shared holders) gets the lock once the
// holders present when it began waiting have released it, and no shared
// holder that arrived after it starts before it. Without the intent lock
// flock would let the stream pass for ever.
func TestRepoLockWriterPreference(t *testing.T) {
	fastRepoLock(t)
	dir := t.TempDir()
	const repo = "/other/example.test"
	var mu sync.Mutex
	var events []string
	logEvent := func(s string) { mu.Lock(); events = append(events, s); mu.Unlock() }
	stop := make(chan struct{})
	var wg sync.WaitGroup
	wg.Add(1)
	go func() {
		defer wg.Done()
		for i := 0; ; i++ {
			select {
			case <-stop:
				return
			default:
			}
			wg.Add(1)
			go func(i int) {
				defer wg.Done()
				logEvent(fmt.Sprintf("S%d arrives", i))
				l, err := TakeRepoLock(context.Background(), dir, repo, false, nil)
				if err != nil {
					t.Error(err)
					return
				}
				logEvent(fmt.Sprintf("S%d starts", i))
				time.Sleep(60 * time.Millisecond)
				logEvent(fmt.Sprintf("S%d ends", i))
				l.Release()
			}(i)
			time.Sleep(25 * time.Millisecond)
		}
	}()
	time.Sleep(150 * time.Millisecond)
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	logEvent("X arrives")
	l, err := TakeRepoLock(ctx, dir, repo, true, func() { logEvent("X waits") })
	if err != nil {
		close(stop)
		wg.Wait()
		t.Fatalf("the forget never got the lock: %v", err)
	}
	logEvent("X starts")
	time.Sleep(50 * time.Millisecond)
	logEvent("X ends")
	l.Release()
	time.Sleep(100 * time.Millisecond)
	close(stop)
	wg.Wait()

	mu.Lock()
	defer mu.Unlock()
	at := map[string]int{}
	for i, ev := range events {
		at[ev] = i
	}
	if _, ok := at["X waits"]; !ok {
		t.Fatalf("the forget did not wait: %v", events)
	}
	var present, later int
	for i := 0; ; i++ {
		arr, ok := at[fmt.Sprintf("S%d arrives", i)]
		if !ok {
			break
		}
		st, started := at[fmt.Sprintf("S%d starts", i)]
		switch {
		case arr < at["X arrives"] && started && st < at["X waits"]:
			// Present when the forget began waiting: it ends first.
			present++
			if end := at[fmt.Sprintf("S%d ends", i)]; end > at["X starts"] {
				t.Errorf("S%d still held the lock when the forget started: %v", i, events)
			}
		case arr > at["X arrives"]:
			later++
			if !started || st < at["X ends"] {
				t.Errorf("S%d arrived after the forget and started before it ended: %v", i, events)
			}
		}
	}
	if present == 0 || later == 0 {
		t.Fatalf("no overlap to prove: %d present, %d later: %v", present, later, events)
	}
}

// A stop (SIGTERM cancels the run's context) ends the wait with the
// context's error and leaves nothing held.
func TestRepoLockStopWhileWaiting(t *testing.T) {
	fastRepoLock(t)
	dir := t.TempDir()
	const repo = "/repo/example.test"
	release := hold(t, dir, repo, false)
	ctx, cancel := context.WithCancel(context.Background())
	go func() { time.Sleep(50 * time.Millisecond); cancel() }()
	if _, err := TakeRepoLock(ctx, dir, repo, true, nil); !errors.Is(err, context.Canceled) {
		t.Fatalf("%v", err)
	}
	release()
	if !free(t, dir, repo) {
		t.Fatal("the stopped taker holds the lock")
	}
	// Nor is the intent lock held: a shared taker gets in at once.
	l, err := TakeRepoLock(context.Background(), dir, repo, false, func() { t.Error("waited") })
	if err != nil {
		t.Fatal(err)
	}
	l.Release()
}

// A job's backup takes its repository's lock shared: it runs beside
// another backup, and waits (with the run log's notes) while a forget
// holds it, running no restic until it is free.
func TestBackupTakesTheRepositoryLockShared(t *testing.T) {
	fastRepoLock(t)
	e, _, log := jobEnv(t)
	var n notes
	e.Note = n.add
	const repo = "/other/example.test"
	release := hold(t, e.Cfg.StateDir, repo, false)
	if rs := e.BackupJob(context.Background()); len(rs) != 2 || !rs[0].OK || !rs[1].OK {
		t.Fatalf("beside a shared holder: %+v", rs)
	}
	release()
	if len(n.all()) != 0 {
		t.Errorf("notes without a wait: %v", n.all())
	}

	before := log()
	release = hold(t, e.Cfg.StateDir, repo, true)
	done := make(chan []Result)
	go func() { done <- e.BackupJob(context.Background()) }()
	eventually(t, "the wait note", func() bool { return n.has(RepoWaitNote("example.test", "other")) })
	time.Sleep(50 * time.Millisecond)
	if strings.TrimPrefix(log(), before) != "" {
		t.Fatalf("restic ran while a forget held the repository:\n%s", strings.TrimPrefix(log(), before))
	}
	release()
	rs := <-done
	if len(rs) != 2 || !rs[0].OK || !rs[1].OK {
		t.Fatalf("after the wait: %+v", rs)
	}
	got := n.all()
	if len(got) != 2 || got[0] != "waiting for the repository of example.test at other" ||
		!regexp.MustCompile(`^the repository of example\.test at other is free after [0-9]+s$`).MatchString(got[1]) {
		t.Errorf("notes %q", got)
	}
}

// Forget (the job's and 0.3.0's), check and adopt take the repository
// lock exclusive: each waits while a backup holds it shared, runs no
// restic meanwhile (not even the unlock), and goes on once it is free.
func TestForgetCheckAndAdoptTakeTheRepositoryLockExclusive(t *testing.T) {
	fastRepoLock(t)
	for _, c := range []struct {
		name, repo, dest string
		run              func(e Env) Result
	}{
		{"forget --job", "/other/example.test", "other", func(e Env) Result { return e.ForgetJob(context.Background())[0] }},
		{"0.3.0 forget", "/repo/example.test", "d", func(e Env) Result {
			e.Job = nil
			return e.Forget(context.Background(), mustSub(t, e, "example.test"))
		}},
		{"check", "/repo/example.test", "d", func(e Env) Result {
			e.Job = nil
			return e.Check(context.Background(), mustSub(t, e, "example.test"), "")
		}},
		{"adopt", "/repo/example.test", "d", func(e Env) Result {
			e.Job = nil
			e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
			sub := mustSub(t, e, "example.test")
			sub.ID = "17"
			return e.Adopt(context.Background(), sub)
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, _, log := jobEnv(t)
			keysEnsure(t, e)
			var n notes
			e.Note = n.add
			release := hold(t, e.Cfg.StateDir, c.repo, false)
			done := make(chan Result)
			go func() { done <- c.run(e) }()
			eventually(t, "the wait note", func() bool { return n.has(RepoWaitNote("example.test", c.dest)) })
			time.Sleep(50 * time.Millisecond)
			if log() != "" {
				t.Fatalf("restic ran while a backup held the repository:\n%s", log())
			}
			release()
			if r := <-done; !r.OK {
				t.Fatalf("%+v", r)
			}
			if log() == "" {
				t.Fatal("no restic ran once the repository was free")
			}
			if got := n.all(); len(got) != 2 || !strings.HasPrefix(got[1], "the repository of example.test at "+c.dest+" is free after ") {
				t.Errorf("notes %q", got)
			}
		})
	}
}

// A run holds one repository lock at a time: while a job's forget waits
// for its second subscription's repository, the first one's is free.
func TestRepositoryLocksAreNeverNested(t *testing.T) {
	fastRepoLock(t)
	e, _, _ := jobEnv(t)
	keysEnsure(t, e)
	os.WriteFile(filepath.Join(e.Cfg.KeysDir, "other.example.test.key"), []byte("k\n"), 0o600)
	e.Inv.Subscriptions[1].Jobs = []inventory.SubscriptionJob{{ID: "j1"}, {ID: "j2"}}
	var n notes
	e.Note = n.add
	release := hold(t, e.Cfg.StateDir, "/other/other.example.test", false)
	done := make(chan []Result)
	go func() { done <- e.ForgetJob(context.Background()) }()
	eventually(t, "the wait note", func() bool { return n.has(RepoWaitNote("other.example.test", "other")) })
	if !free(t, e.Cfg.StateDir, "/other/example.test") {
		t.Error("the first subscription's repository is still locked while the run waits for the second's")
	}
	release()
	if rs := <-done; len(rs) != 2 || !rs[0].OK || !rs[1].OK {
		t.Fatalf("%+v", rs)
	}
	if !free(t, e.Cfg.StateDir, "/other/example.test") || !free(t, e.Cfg.StateDir, "/other/other.example.test") {
		t.Error("a lock outlived the run")
	}
}

// A stop while waiting for the repository: the forget runs no restic and
// fails with the stopped note; the backup gives one failed result per
// unit it would have run, and runs no restic.
func TestStopWhileWaitingForTheRepository(t *testing.T) {
	fastRepoLock(t)
	e, _, log := jobEnv(t)
	keysEnsure(t, e)
	release := hold(t, e.Cfg.StateDir, "/other/example.test", true)
	defer release()
	stopped := RepoWaitStoppedNote("example.test", "other")
	for _, forget := range []bool{true, false} {
		n := &notes{}
		e.Note = n.add
		run := e.BackupJob
		if forget {
			run = e.ForgetJob
		}
		ctx, cancel := context.WithCancel(context.Background())
		go func() {
			for !n.has(RepoWaitNote("example.test", "other")) {
				time.Sleep(5 * time.Millisecond)
			}
			cancel()
		}()
		rs := run(ctx)
		cancel()
		if len(rs) == 0 {
			t.Fatal("no result")
		}
		for _, r := range rs {
			if r.OK || r.Error != stopped {
				t.Errorf("%+v", r)
			}
		}
		if got := n.all(); len(got) != 2 || got[1] != stopped {
			t.Errorf("notes %q", got)
		}
	}
	if log() != "" {
		t.Errorf("restic ran:\n%s", log())
	}
}

// A config without jobs takes no repository lock and creates no lock
// file: backup, forget, check and adopt run exactly as in 0.3.0, even
// while a lock file of the repository is held.
func TestNoJobsTakesNoRepositoryLock(t *testing.T) {
	fastRepoLock(t)
	e, _, _ := setup(t, "local")
	allFeatures(e)
	keysEnsure(t, e)
	e.Note = func(s string) { t.Errorf("note %q", s) }
	ctx := context.Background()
	if rs := e.BackupAll(ctx, ""); len(rs) == 0 {
		t.Fatal("no results")
	}
	if rs := e.ForgetAll(ctx, e.Inv.Subscriptions); len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if rs := e.CheckAll(ctx, e.Inv.Subscriptions, ""); len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
	sub := mustSub(t, e, "example.test")
	sub.ID = "17"
	if r := e.Adopt(ctx, sub); !r.OK {
		t.Fatalf("adopt: %+v", r)
	}
	if got := lockFiles(t, e.Cfg.StateDir); len(got) != 0 {
		t.Fatalf("lock files without jobs: %v", got)
	}
}

// Two backups that find no repository at once never both run restic
// init: under the init lock the second looks again. Without jobs there is
// no second look (0.3.0 runs restic cat config once).
func TestInitIsTakenInTurn(t *testing.T) {
	fastRepoLock(t)
	e, env, log := jobEnv(t)
	env["FAKE_CAT_EXIT"] = "10"
	j := *e.Job
	j.Sources = []string{"files"}
	e.Job = &j
	f, err := os.OpenFile(filepath.Join(e.Cfg.StateDir, "locks", RepoLockBase("/other/example.test")+".init"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		t.Fatal(err)
	}
	done := make(chan []Result)
	go func() { done <- e.BackupJob(context.Background()) }()
	eventually(t, "the first look", func() bool { return strings.Count(log(), "cat config") == 1 })
	time.Sleep(50 * time.Millisecond)
	if strings.Contains(log(), "init") || strings.Count(log(), "cat config") != 1 {
		t.Fatalf("went on while another backup was making the repository:\n%s", log())
	}
	syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	f.Close()
	if rs := <-done; len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}
	if got := regexp.MustCompile(`(?m)^.*(cat config|init).*$`).FindAllString(log(), -1); len(got) != 3 ||
		!strings.Contains(got[0], "cat config") || !strings.Contains(got[1], "cat config") || !strings.Contains(got[2], "init") {
		t.Errorf("%q", got)
	}

	e, env, log = setup(t, "local")
	env["FAKE_CAT_EXIT"] = "10"
	allFeatures(e)
	if r := e.BackupFiles(context.Background(), mustSub(t, e, "example.test")); !r.OK {
		t.Fatalf("%+v", r)
	}
	if strings.Count(log(), "cat config") != 1 || strings.Count(log(), "init --repository-version") != 1 {
		t.Errorf("without jobs:\n%s", log())
	}
}

// The panel configuration's backup takes the _server repository's lock
// shared, as every backup does: it runs beside a shared holder, and while
// a forget holds the lock exclusive it waits, with the run log's notes,
// and neither runs config_command nor restic until the lock is free.
func TestPanelConfigBackupTakesTheRepositoryLockShared(t *testing.T) {
	fastRepoLock(t)
	e, _, log := jobEnv(t)
	e.Job = nil // the 0.3.0 run of a config with jobs: destination d
	ran := filepath.Join(t.TempDir(), "ran")
	withServer(t, &e, `echo x >> `+ran+`; `+writeTar)
	var n notes
	e.Note = n.add
	const repo = "/repo/_server"
	release := hold(t, e.Cfg.StateDir, repo, false)
	if r := e.BackupPanelConfig(context.Background()); !r.OK {
		t.Fatalf("beside a shared holder: %+v", r)
	}
	release()
	if len(n.all()) != 0 {
		t.Errorf("notes without a wait: %v", n.all())
	}

	before := log()
	os.Remove(ran)
	release = hold(t, e.Cfg.StateDir, repo, true)
	done := make(chan Result)
	go func() { done <- e.BackupPanelConfig(context.Background()) }()
	eventually(t, "the wait note", func() bool { return n.has(RepoWaitNote("_server", "d")) })
	time.Sleep(50 * time.Millisecond)
	if strings.TrimPrefix(log(), before) != "" {
		t.Fatalf("restic ran while a forget held the repository:\n%s", strings.TrimPrefix(log(), before))
	}
	if _, err := os.Stat(ran); err == nil {
		t.Fatal("config_command ran while a forget held the repository")
	}
	release()
	if r := <-done; !r.OK || r.Snapshot == "" {
		t.Fatalf("after the wait: %+v", r)
	}
	if got := n.all(); len(got) != 2 || got[0] != "waiting for the repository of _server at d" ||
		!strings.HasPrefix(got[1], "the repository of _server at d is free after ") {
		t.Errorf("notes %q", got)
	}
}

// Two backups of a subscription that has no key yet, started together
// (two jobs at two destinations, and the 0.3.0 run beside them), make one
// key between them and record one owner: none fails on the other's half
// written key or owner file.
func TestFirstBackupsMakeOneKeyInTurn(t *testing.T) {
	fastRepoLock(t)
	for round := 0; round < 25; round++ {
		e, _, _ := jobEnv(t)
		e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
		sub := mustSub(t, e, "example.test")
		sub.ID = "17"
		var wg sync.WaitGroup
		errs := make(chan error, 6)
		for i := 0; i < 6; i++ {
			e := e
			switch i % 3 {
			case 0:
				j := e.Cfg.Jobs[0] // destination other
				e.Job = &j
			case 1:
				j := e.Cfg.Jobs[1] // destination d
				e.Job = &j
			default:
				e.Job = nil // the 0.3.0 run, destination d
			}
			wg.Add(1)
			go func() {
				defer wg.Done()
				_, err := e.openRepo(context.Background(), sub)
				errs <- err
			}()
		}
		wg.Wait()
		close(errs)
		for err := range errs {
			if err != nil {
				t.Fatalf("round %d: %v", round, err)
			}
		}
		if b, err := os.ReadFile(filepath.Join(e.Cfg.KeysDir, "example.test.id")); err != nil || string(b) != "17\n" {
			t.Fatalf("round %d: owner %q %v", round, b, err)
		}
	}
}

// While another run makes the subscription's key, a backup waits for it
// and touches neither the key nor restic; the key lock is
// locks/key-<16 hex digits>.lock, never job-*.lock, and without jobs no
// such file is made.
func TestKeyIsMadeUnderTheKeyLock(t *testing.T) {
	fastRepoLock(t)
	e, _, log := jobEnv(t)
	j := *e.Job
	j.Sources = []string{"files"}
	e.Job = &j
	sum := sha256.Sum256([]byte("example.test"))
	name := "key-" + hex.EncodeToString(sum[:])[:16] + ".lock"
	f, err := os.OpenFile(filepath.Join(e.Cfg.StateDir, "locks", name), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX); err != nil {
		t.Fatal(err)
	}
	done := make(chan []Result)
	go func() { done <- e.BackupJob(context.Background()) }()
	time.Sleep(100 * time.Millisecond)
	if _, err := os.Stat(filepath.Join(e.Cfg.KeysDir, "example.test.key")); err == nil || log() != "" {
		t.Fatalf("went on while another run held the key lock (key: %v):\n%s", err, log())
	}
	syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	f.Close()
	if rs := <-done; len(rs) != 1 || !rs[0].OK {
		t.Fatalf("%+v", rs)
	}

	e, _, _ = setup(t, "local")
	allFeatures(e)
	if r := e.BackupFiles(context.Background(), mustSub(t, e, "example.test")); !r.OK {
		t.Fatalf("%+v", r)
	}
	if got := lockFiles(t, e.Cfg.StateDir); len(got) != 0 {
		t.Fatalf("lock files without jobs: %v", got)
	}
}

// heldAs is how the repository lock of repository is held right now,
// tried without waiting: "free", "shared" or "exclusive".
func heldAs(t *testing.T, stateDir, repository string) string {
	t.Helper()
	if free(t, stateDir, repository) {
		return "free"
	}
	f, err := os.OpenFile(filepath.Join(stateDir, "locks", RepoLockBase(repository)+".lock"), os.O_RDWR, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Close()
	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_SH|syscall.LOCK_NB); err != nil {
		return "exclusive"
	}
	syscall.Flock(int(f.Fd()), syscall.LOCK_UN)
	return "shared"
}

// gateRestic puts a wrapper in front of the run's restic: the first call
// whose arguments hold verb writes gate/entered and waits until
// gate/open exists (or gate is removed), then runs restic. It returns
// the gate's entered and open functions.
func gateRestic(t *testing.T, e Env, verb string) (entered func() bool, open func()) {
	t.Helper()
	gate := t.TempDir()
	wrapper := filepath.Join(t.TempDir(), "restic")
	script := "#!/bin/sh\ncase \" $* \" in *\" " + verb + " \"*) touch '" + gate + "/entered'\n" +
		"  while [ -d '" + gate + "' ] && [ ! -e '" + gate + "/open' ]; do sleep 0.01; done ;; esac\n" +
		"exec '" + e.Cfg.ResticBin + "' \"$@\"\n"
	if err := os.WriteFile(wrapper, []byte(script), 0o755); err != nil {
		t.Fatal(err)
	}
	e.Cfg.ResticBin = wrapper
	opened := false
	open = func() {
		if !opened {
			opened = true
			os.WriteFile(filepath.Join(gate, "open"), nil, 0o644)
		}
	}
	t.Cleanup(open)
	return func() bool { _, err := os.Stat(filepath.Join(gate, "entered")); return err == nil }, open
}

// The repository lock is held while restic runs, not only before it
// starts: exclusive through a forget's (the job's and 0.3.0's) unlock and
// forget --prune, a check's unlock and check, and adopt's look at the
// repository; shared through a backup's restic backup. Each restic call
// is held at a gate while the test looks at the lock.
func TestRepositoryLockIsHeldWhileResticRuns(t *testing.T) {
	fastRepoLock(t)
	for _, c := range []struct {
		name, repo, verb, want string
		run                    func(e Env) bool
	}{
		{"forget --job unlock", "/other/example.test", "unlock", "exclusive", func(e Env) bool { return e.ForgetJob(context.Background())[0].OK }},
		{"forget --job forget", "/other/example.test", "forget", "exclusive", func(e Env) bool { return e.ForgetJob(context.Background())[0].OK }},
		{"0.3.0 forget unlock", "/repo/example.test", "unlock", "exclusive", func(e Env) bool {
			e.Job = nil
			return e.Forget(context.Background(), mustSub(t, e, "example.test")).OK
		}},
		{"0.3.0 forget forget", "/repo/example.test", "forget", "exclusive", func(e Env) bool {
			e.Job = nil
			return e.Forget(context.Background(), mustSub(t, e, "example.test")).OK
		}},
		{"check unlock", "/repo/example.test", "unlock", "exclusive", func(e Env) bool {
			e.Job = nil
			return e.Check(context.Background(), mustSub(t, e, "example.test"), "").OK
		}},
		{"check check", "/repo/example.test", "check", "exclusive", func(e Env) bool {
			e.Job = nil
			return e.Check(context.Background(), mustSub(t, e, "example.test"), "").OK
		}},
		{"adopt", "/repo/example.test", "cat", "exclusive", func(e Env) bool {
			e.Job = nil
			e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
			sub := mustSub(t, e, "example.test")
			sub.ID = "17"
			return e.Adopt(context.Background(), sub).OK
		}},
		{"backup --job", "/other/example.test", "backup", "shared", func(e Env) bool {
			rs := e.BackupJob(context.Background())
			return len(rs) == 2 && rs[0].OK && rs[1].OK
		}},
		{"0.3.0 backup", "/repo/example.test", "backup", "shared", func(e Env) bool {
			e.Job = nil
			rs := e.BackupSubscription(context.Background(), mustSub(t, e, "example.test"), "")
			return len(rs) == 1 && rs[0].OK
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			e, _, _ := jobEnv(t)
			keysEnsure(t, e)
			cfg := *e.Cfg
			e.Cfg = &cfg
			entered, open := gateRestic(t, e, c.verb)
			done := make(chan bool, 1)
			go func() { done <- c.run(e) }()
			eventually(t, "restic "+c.verb, entered)
			if got := heldAs(t, e.Cfg.StateDir, c.repo); got != c.want {
				t.Errorf("while restic %s runs the repository lock is %s, want %s", c.verb, got, c.want)
			}
			open()
			if !<-done {
				t.Fatal("the run failed")
			}
			if got := heldAs(t, e.Cfg.StateDir, c.repo); got != "free" {
				t.Errorf("after the run the repository lock is %s", got)
			}
		})
	}
}

// A forget, check or reader that opens a subscription's repository
// (Runner) while another run makes its first key never sees the key
// without its owner file, or either file half written: with jobs, Runner
// reads them under the key lock. It finds no key (nothing to do yet) or
// the key with its owner, and never refuses with "no owner file".
func TestRunnerBesideAFirstKeyNeverSeesItHalfMade(t *testing.T) {
	fastRepoLock(t)
	for round := 0; round < 100; round++ {
		e, _, _ := jobEnv(t)
		e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
		sub := mustSub(t, e, "example.test")
		sub.ID = "17"
		made := make(chan error, 1)
		go func() {
			_, err := e.ensureKey(context.Background(), sub)
			made <- err
		}()
		for done := false; !done; {
			select {
			case err := <-made:
				if err != nil {
					t.Fatal(err)
				}
				done = true
			default:
			}
			if _, _, err := e.Runner(sub); err != nil && !errors.Is(err, keys.ErrNoKey) {
				t.Fatalf("round %d: %v", round, err)
			}
		}
		if _, _, err := e.Runner(sub); err != nil {
			t.Fatalf("round %d, once made: %v", round, err)
		}
	}
}
