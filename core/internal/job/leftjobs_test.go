package job

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// leaverEnv is jobEnv with example.test listed for reads only: it left
// j1 (left_jobs [j1]), no job covers it (jobs []), it has no 0.3.0
// feature and no archive. third.example.test is covered by j1 instead,
// so j1's runs have a subscription to work on. Every subscription has a
// key, so a run that reached example.test's repositories would call
// restic there.
func leaverEnv(t *testing.T) (Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := jobEnv(t)
	leaver := &e.Inv.Subscriptions[0]
	leaver.Features = []string{}
	leaver.Jobs = []inventory.SubscriptionJob{}
	leaver.LeftJobs = []string{"j1"}
	e.Inv.Subscriptions[2].Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	for _, s := range []string{"example.test", "other.example.test", "third.example.test"} {
		writeKey(t, e, s)
	}
	return e, env, log
}

// leaverRepositories are example.test's repositories: its 0.3.0 one and
// j1's, as the fake restic records RESTIC_REPOSITORY.
var leaverRepositories = []string{"RESTIC_REPOSITORY=/repo/example.test\n", "RESTIC_REPOSITORY=/other/example.test\n"}

func noLeaverCall(t *testing.T, step string, env map[string]string, log func() string) {
	t.Helper()
	repos := repoEnv(env)
	for _, r := range leaverRepositories {
		if strings.Contains(repos, r) {
			t.Errorf("%s: restic ran on %s%s", step, r, log())
		}
	}
	for _, l := range strings.Split(log(), "\n") {
		if strings.Contains(l, "/example.test") {
			t.Errorf("%s: restic line for example.test: %s", step, l)
		}
	}
}

func resetFake(env map[string]string) {
	os.Remove(env["FAKE_LOG"])
	os.Remove(env["FAKE_LOG"] + ".env")
}

// backup --job j1 and forget --job j1 never walk a subscription j1 left:
// they give no result for it and call no restic on its repositories,
// while they still run for the subscription j1 covers.
func TestJobRunsLeaveOutASubscriptionThatLeftTheJob(t *testing.T) {
	e, env, log := leaverEnv(t)
	ctx := context.Background()
	for _, step := range []struct {
		name string
		run  func() []Result
	}{
		{"backup --job j1", func() []Result { return e.BackupJob(ctx) }},
		{"forget --job j1", func() []Result { return e.ForgetJob(ctx) }},
	} {
		resetFake(env)
		rs := step.run()
		if len(rs) == 0 {
			t.Fatalf("%s: no result at all", step.name)
		}
		for _, r := range rs {
			if r.Subscription == "example.test" {
				t.Errorf("%s: a result for the leaver: %+v", step.name, r)
			}
			if r.Subscription != "third.example.test" || !r.OK {
				t.Errorf("%s: %+v", step.name, r)
			}
		}
		noLeaverCall(t, step.name, env, log)
		if !strings.Contains(repoEnv(env), "RESTIC_REPOSITORY=/other/third.example.test\n") {
			t.Errorf("%s: did not run for third.example.test:\n%s", step.name, repoEnv(env))
		}
	}
}

// The 0.3.0 runs, on the inventory they work on (Without030JobOnly),
// never walk a subscription listed only for reads: backup, forget and
// check of every subscription leave it out and call no restic on its
// 0.3.0 repository, which may hold its copies from before it left the
// 0.3.0 scope.
func TestThe030RunsLeaveOutASubscriptionListedForReads(t *testing.T) {
	e, env, log := leaverEnv(t)
	ctx := context.Background()
	e.Job = nil
	e.Inv = e.Inv.Without030JobOnly()
	if _, ok := e.Inv.Find("example.test"); ok {
		t.Fatal("the 0.3.0 runs' inventory lists the leaver")
	}
	for _, step := range []struct {
		name string
		run  func() []Result
	}{
		{"backup --all", func() []Result { return e.BackupAll(ctx, "") }},
		{"forget --all", func() []Result { return e.ForgetAll(ctx, e.Inv.Subscriptions) }},
		{"check --all", func() []Result { return e.CheckAll(ctx, e.Inv.Subscriptions, "") }},
	} {
		resetFake(env)
		rs := step.run()
		for _, r := range rs {
			if r.Subscription == "example.test" {
				t.Errorf("%s: a result for the leaver: %+v", step.name, r)
			}
		}
		noLeaverCall(t, step.name, env, log)
		if !strings.Contains(repoEnv(env), "RESTIC_REPOSITORY=/repo/other.example.test\n") {
			t.Errorf("%s: did not run for other.example.test:\n%s", step.name, repoEnv(env))
		}
	}
}

// A subscription listed for reads only is found as any listed one is,
// and snapshots with --job j1 ask restic for j1's copies at j1's
// destination.
func TestReadsFindASubscriptionThatLeftTheJob(t *testing.T) {
	e, env, log := leaverEnv(t)
	sub, err := e.Subscription("example.test")
	if err != nil {
		t.Fatal(err)
	}
	if strings.Join(sub.LeftJobs, " ") != "j1" {
		t.Errorf("%+v", sub)
	}
	resetFake(env)
	r, _, err := e.Runner(sub)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := e.Snapshots(context.Background(), r, ""); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(log(), "snapshots --json --tag job:j1\n") {
		t.Errorf("restic args:\n%s", log())
	}
	if repos := repoEnv(env); !strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") || strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not j1's destination:\n%s", repos)
	}
}
