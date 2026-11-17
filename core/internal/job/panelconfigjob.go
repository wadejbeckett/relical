package job

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// A job's panel configuration part (contract "Plesk configuration in a
// job"). After the job's per-subscription loop (Mail, Website files,
// Databases), its configuration phase runs the inventory's
// server.subscription_config_command once per subscription the job
// covers. The command writes the subscription's configuration to a file
// of its own in the staging directory; the file is opened, set to mode
// 0600 and removed from the directory as soon as the command ends, and
// what was opened is backed up through restic's standard input into the
// subscription's own repository at the job's destination, under the
// subscription's own key, as /panel-config-<subscription>.tar, tagged
// panel-config, job:<id> and relical-job. The key is the command's
// PLESK_BACKUP_PASSWORD (in its environment only) and is *** in every
// error. The calls are few at once on the whole server (slots), started
// apart (stagger), each limited in time, and the phase starts no call
// once it, or the run, has used its budget. The variables are so that
// tests can shorten them.
var (
	// PanelConfigAtOnce is how many calls run at once on the whole
	// server, across every job: 4, since lab step S4-L0 (a) passed (four
	// calls 2 s apart on one domain, each in 61.5 to 62.0 s).
	PanelConfigAtOnce = 4
	// PanelConfigStagger is the least time between two starts of one
	// job's phase.
	PanelConfigStagger = 2 * time.Second
	// PanelConfigBudget: the phase starts no call once it is this old.
	PanelConfigBudget = 8 * time.Hour
	// PanelConfigRunBudget: the phase starts no call once the run
	// (Env.RunStarted) is this old.
	PanelConfigRunBudget = 16 * time.Hour
	// PanelConfigCallLimit limits one call: the command and the backup
	// of its file (not the wait for the repository lock before them).
	PanelConfigCallLimit = 15 * time.Minute
	// PanelConfigPoll is how often the phase looks for a free slot.
	PanelConfigPoll = time.Second
)

// panelConfigStopWait is how long the command's process group has to end
// after its SIGTERM (a stop or the limit) before its leader is killed;
// the whole group gets SIGKILL once the leader has ended in any case.
const panelConfigStopWait = 10 * time.Second

// panelConfigSlotLock is the name of slot n's lock in <state_dir>/locks
// (never job-*.lock, which the extension reads as a running job).
func panelConfigSlotLock(n int) string { return fmt.Sprintf("panel-config-%d.lock", n) }

// panelConfigJobStaged starts the name of every staging file of the
// phase. It does not start with stagingPrefix: the sweep of the 0.3.0
// runs (CleanStaging) runs under relical.lock, which a job does not
// take, and would otherwise remove the file of a call in progress.
const panelConfigJobStaged = "job-panel-config-slot"

// panelConfigStaged starts the name of the staging file of a call that
// holds slot n. Only the holder of slot n names such a file, so a file of
// slot n whose slot can be taken was left by a killed run: the holder
// removes its slot's before its call, and each phase removes those of
// every slot it can take when it starts (sweepPanelConfigStaging).
func panelConfigStaged(n int) string { return fmt.Sprintf("%s%d-", panelConfigJobStaged, n) }

// sweepPanelConfigStaging removes, from staging, the phase's files of
// every slot whose lock it can take now: a killed run left them. A slot
// another call holds keeps its file, and no other file is touched. What
// cannot be removed is noted; the holder of that slot tries again before
// its call.
func (e Env) sweepPanelConfigStaging(staging string) {
	old, err := filepath.Glob(filepath.Join(staging, panelConfigJobStaged+"*"))
	if err != nil {
		return
	}
	slots := map[int][]string{}
	for _, p := range old {
		rest := strings.TrimPrefix(filepath.Base(p), panelConfigJobStaged)
		i := strings.IndexByte(rest, '-')
		n, err := strconv.Atoi(rest[:max(i, 0)])
		if i <= 0 || err != nil || n < 1 || rest[:i] != strconv.Itoa(n) {
			continue
		}
		slots[n] = append(slots[n], p)
	}
	for n, files := range slots {
		release, ok, err := tryFlock(filepath.Join(e.Cfg.StateDir, "locks", panelConfigSlotLock(n)))
		if err != nil || !ok {
			continue
		}
		for _, p := range files {
			if err := os.Remove(p); err != nil && !errors.Is(err, fs.ErrNotExist) {
				e.note(fmt.Sprintf("job %s: removing a staging file left by an earlier run: %v", e.Job.ID, err))
			}
		}
		release()
	}
}

// takePanelConfigSlot takes the first free slot of PanelConfigAtOnce, an
// exclusive flock on locks/panel-config-<n>.lock, never waited for; 0
// when every slot is held.
func (e Env) takePanelConfigSlot() (int, func(), error) {
	for n := 1; n <= PanelConfigAtOnce; n++ {
		release, ok, err := tryFlock(filepath.Join(e.Cfg.StateDir, "locks", panelConfigSlotLock(n)))
		if err != nil {
			return 0, nil, err
		}
		if ok {
			return n, release, nil
		}
	}
	return 0, nil, nil
}

// subscriptionConfigUnusable says why the inventory gives no command a
// call can run, or "" when it gives one.
func (e Env) subscriptionConfigUnusable() string {
	srv := e.Inv.Server
	switch {
	case srv != nil && srv.SubscriptionConfigError != "":
		return "the inventory's subscription_config_command is invalid: " + srv.SubscriptionConfigError
	case srv == nil || len(srv.SubscriptionConfigCommand) == 0:
		return "the inventory gives no subscription_config_command"
	}
	return ""
}

// panelConfigOrder orders subs for the phase: those without a newest
// good panel-config backup of the job (NewestGood) first, in inventory
// order, then the oldest newest good first. When state-jobs.json cannot
// be read, inventory order, with a note.
func (e Env) panelConfigOrder(subs []inventory.Subscription) []inventory.Subscription {
	out := append([]inventory.Subscription{}, subs...)
	js, err := ReadJobState(e.Cfg.StateDir)
	if err != nil {
		if e.Note != nil {
			e.Note(fmt.Sprintf("job %s: the Plesk configuration runs in inventory order: %v", e.Job.ID, err))
		}
		return out
	}
	type when struct {
		good bool
		t    time.Time
	}
	at := map[string]when{}
	for _, s := range out {
		if g, ok := NewestGood(js, e.Job.ID, s.Name, PanelConfigTag); ok {
			at[s.Name] = when{true, g.Time}
		}
	}
	sort.SliceStable(out, func(i, j int) bool {
		a, b := at[out[i].Name], at[out[j].Name]
		if a.good != b.good {
			return !a.good
		}
		return a.t.Before(b.t)
	})
	return out
}

// panelConfigOutOfTime is whether the phase may start no more calls: it
// is PanelConfigBudget old, or the run PanelConfigRunBudget old.
func (e Env) panelConfigOutOfTime(phaseStart, runStarted time.Time) bool {
	now := e.Now()
	return now.Sub(phaseStart) >= PanelConfigBudget || now.Sub(runStarted) >= PanelConfigRunBudget
}

// backupPanelConfigs is the configuration phase of a job's run over subs
// (the job's subscriptions): one call per subscription in
// panelConfigOrder, each in a worker of its own once a slot is free and
// PanelConfigStagger has passed since the last start. It runs on the
// run's goroutine, which alone checks the breaker, counts each result
// against it and hands it to Progress. A stop starts no further call and
// records nothing for the subscriptions not started; the calls running
// are stopped and give their results. Out of time, each subscription not
// started gets a failed result PanelConfigNotTriedTime; once the breaker
// has given up on the job's destination, a failed result with its
// message. Without a usable command, or with an unusable staging
// directory, each subscription gets a failed result and nothing runs.
func (e Env) backupPanelConfigs(ctx context.Context, subs []inventory.Subscription, runStarted time.Time) []Result {
	results := []Result{}
	add := func(r Result) {
		e.progress([]Result{r})
		results = append(results, r)
	}
	fail := func(s inventory.Subscription, err error) {
		add(failed(e.result(s.Name, PanelConfigTag, "backup"), err))
	}
	order := e.panelConfigOrder(subs)
	unusable := e.subscriptionConfigUnusable()
	if unusable == "" {
		if staging, err := e.stagingDirChecked(); err != nil {
			unusable = err.Error()
		} else {
			e.sweepPanelConfigStaging(staging)
		}
	}
	if unusable != "" {
		for _, s := range order {
			fail(s, errors.New(unusable))
		}
		return results
	}
	phaseStart := e.Now()
	dest := e.Job.Destination
	done := make(chan Result)
	running := 0
	collect := func(r Result) {
		running--
		e.Breaker.observe(dest, []Result{r})
		add(r)
	}
	// pause waits d, or until a call ends (its result is collected) or
	// the run is stopped.
	pause := func(d time.Duration) {
		t := time.NewTimer(d)
		defer t.Stop()
		select {
		case r := <-done:
			collect(r)
		case <-t.C:
		case <-ctx.Done():
		}
	}
	var lastStart time.Time
	for i := 0; i < len(order); {
		for more := true; more; {
			select {
			case r := <-done:
				collect(r)
			default:
				more = false
			}
		}
		if ctx.Err() != nil {
			break
		}
		if e.panelConfigOutOfTime(phaseStart, runStarted) {
			for _, s := range order[i:] {
				fail(s, errors.New(PanelConfigNotTriedTime))
			}
			break
		}
		s := order[i]
		if msg, open := e.Breaker.open(dest); open {
			fail(s, errors.New(msg))
			i++
			continue
		}
		if wait := PanelConfigStagger - time.Since(lastStart); !lastStart.IsZero() && wait > 0 {
			pause(wait)
			continue
		}
		slot, release, err := e.takePanelConfigSlot()
		if err != nil {
			fail(s, err)
			i++
			continue
		}
		if slot == 0 {
			pause(PanelConfigPoll)
			continue
		}
		lastStart = time.Now()
		running++
		i++
		go func(s inventory.Subscription) {
			r := e.backupPanelConfigOf(ctx, s, slot)
			release()
			done <- r
		}(s)
	}
	for running > 0 {
		collect(<-done)
	}
	return results
}

// backupPanelConfigOf is one call, for sub, by the holder of slot: the
// repository lock (shared, as every backup), the repository (the owner
// check first, so a re-created subscription is refused before the panel
// is asked), the command with {subscription} and {output} replaced and
// the key as PLESK_BACKUP_PASSWORD, then the backup of the file it
// wrote. The file never outlives the call: removed as soon as it is
// opened, and in every other outcome when the call ends.
func (e Env) backupPanelConfigOf(ctx context.Context, sub inventory.Subscription, slot int) Result {
	res := e.result(sub.Name, PanelConfigTag, "backup")
	// The panel's command would read a leading - as an option.
	if strings.HasPrefix(sub.Name, "-") {
		return failed(res, fmt.Errorf("subscription name %q starts with -; refused", sub.Name))
	}
	staging, err := e.stagingDirChecked()
	if err != nil {
		return failed(res, err)
	}
	release, err := e.lockRepository(ctx, sub, false)
	if err != nil {
		return failed(res, err)
	}
	defer release()
	r, err := e.openRepo(ctx, sub)
	if err != nil {
		return failed(res, err)
	}
	kp, err := keys.Path(e.Cfg.KeysDir, sub.Name)
	if err != nil {
		return failed(res, err)
	}
	b, err := os.ReadFile(kp)
	if err != nil {
		return failed(res, err)
	}
	secret := strings.TrimSpace(string(b))
	if secret == "" {
		return failed(res, fmt.Errorf("the key %s is empty", kp))
	}
	redact := func(err error) error { return errors.New(strings.ReplaceAll(err.Error(), secret, "***")) }
	// A file a killed holder of this slot left: no one else names a file
	// of this slot while the slot is held.
	if old, err := filepath.Glob(filepath.Join(staging, panelConfigStaged(slot)+"*")); err == nil {
		for _, p := range old {
			if err := os.Remove(p); err != nil && !errors.Is(err, fs.ErrNotExist) {
				return failed(res, fmt.Errorf("removing a staging file left by an earlier run: %w", err))
			}
		}
	}
	rnd := make([]byte, 8)
	if _, err := rand.Read(rnd); err != nil {
		return failed(res, err)
	}
	out := filepath.Join(staging, panelConfigStaged(slot)+hex.EncodeToString(rnd)+".tar")
	defer os.Remove(out)
	cmd := e.Inv.Server.SubscriptionConfigCommand
	argv := make([]string, len(cmd))
	for i, a := range cmd {
		switch a {
		case "{subscription}":
			argv[i] = sub.Name
		case "{output}":
			argv[i] = out
		default:
			argv[i] = a
		}
	}
	callCtx, cancel := context.WithTimeout(ctx, PanelConfigCallLimit)
	defer cancel()
	stopped := func(err error) Result {
		if callCtx.Err() == context.DeadlineExceeded && ctx.Err() == nil {
			err = fmt.Errorf("Plesk configuration: the backup ran longer than %s and was stopped: %w", PanelConfigCallLimit, err)
		}
		return failed(res, redact(err))
	}
	env := []string{"PATH=" + os.Getenv("PATH"), "PLESK_BACKUP_PASSWORD=" + secret}
	if err := runSubscriptionConfigCommand(callCtx, argv, env, secret); err != nil {
		return stopped(err)
	}
	f, err := openStaged(out)
	// Out of the directory before the backup starts: what is open is all
	// that is left of it.
	os.Remove(out)
	if err != nil {
		return failed(res, redact(err))
	}
	defer f.Close()
	sum, err := r.BackupReader(callCtx, f, PanelConfigTag+"-"+sub.Name+".tar", e.tags(PanelConfigTag))
	if err != nil {
		return stopped(err)
	}
	res.OK = true
	res.Snapshot = sum.SnapshotID
	res.DataAdded = sum.DataAddedPacked
	res.Seconds = sum.TotalDuration
	return res
}

// openStaged opens the file the command wrote, without following a
// link, and sets its mode to 0600; it refuses anything but a regular
// file that is not empty.
func openStaged(out string) (*os.File, error) {
	f, err := os.OpenFile(out, os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, fmt.Errorf("subscription_config_command exited 0 but wrote no %s: %w", out, err)
	}
	fi, err := f.Stat()
	switch {
	case err != nil:
	case !fi.Mode().IsRegular():
		err = fmt.Errorf("subscription_config_command exited 0 but %s is not a regular file", out)
	case fi.Size() == 0:
		err = fmt.Errorf("subscription_config_command exited 0 but %s is empty", out)
	default:
		err = f.Chmod(0o600)
	}
	if err != nil {
		f.Close()
		return nil, err
	}
	return f, nil
}

// runSubscriptionConfigCommand runs argv with env only, as
// runConfigCommand runs config_command: in its own process group, its
// output kept as a tail with secret replaced by ***. A stop or the end
// of ctx sends SIGTERM to the group; the group gets SIGKILL once the
// command has ended, so nothing it started outlives the call.
func runSubscriptionConfigCommand(ctx context.Context, argv, env []string, secret string) error {
	cmd := exec.CommandContext(ctx, argv[0], argv[1:]...)
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error { return syscall.Kill(-cmd.Process.Pid, syscall.SIGTERM) }
	cmd.WaitDelay = panelConfigStopWait
	cmd.Env = env
	tail := &tailBuffer{max: maxCommandStderr, secret: []byte(secret)}
	cmd.Stdout, cmd.Stderr = tail, tail
	err := cmd.Run()
	if cmd.Process != nil {
		syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
	msg := strings.TrimSpace(tail.String())
	switch {
	case ctx.Err() != nil:
		return fmt.Errorf("subscription_config_command: stopped (%v): %s", ctx.Err(), msg)
	case err != nil:
		var ee *exec.ExitError
		if errors.As(err, &ee) {
			return fmt.Errorf("subscription_config_command: exit %d: %s", ee.ExitCode(), msg)
		}
		return fmt.Errorf("subscription_config_command: %w", err)
	}
	return nil
}
