package job

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// A subscription deleted and made again under the same name shares the
// earlier one's key, owner file and repository, which are named after
// the subscription, not its id. Only the owner file tells the two apart:
// these tests pin the built owner check (checkOwner) on a job's backup and
// a job's forget, so a job never backs up into, or thins, an earlier
// subscription's backups.

// recreatedEnv is jobEnv under inventory_command, with example.test's
// panel id "17" and, when other is true, j1 also covering
// other.example.test with id "18".
func recreatedEnv(t *testing.T, other bool) (Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := jobEnv(t)
	e.Cfg.InventoryCommand = []string{"/usr/local/bin/inventory"}
	e.Inv.Subscriptions[0].ID = "17"
	if other {
		e.Inv.Subscriptions[1].ID = "18"
		e.Inv.Subscriptions[1].Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	}
	return e, env, log
}

// ownerFiles returns the key and the owner file of sub, byte for byte.
func ownerFiles(t *testing.T, e Env, sub string) (key, owner string) {
	t.Helper()
	k, err := os.ReadFile(filepath.Join(e.Cfg.KeysDir, sub+".key"))
	if err != nil {
		t.Fatal(err)
	}
	o, err := os.ReadFile(filepath.Join(e.Cfg.KeysDir, sub+".id"))
	if err != nil {
		t.Fatal(err)
	}
	return string(k), string(o)
}

// refusedAsRecreated reports whether err is the built refusal of a
// repository recorded as id "17"'s when the inventory gives "42".
func refusedAsRecreated(err string) bool {
	return strings.Contains(err, `belongs to subscription id "17"`) &&
		strings.Contains(err, `the inventory gives id "42"`) &&
		strings.Contains(err, "relical never deletes them")
}

// backupAs17 runs j1's backup with example.test's id "17", which makes
// its key and records "17" as the owner.
func backupAs17(t *testing.T, e Env) {
	t.Helper()
	for _, r := range e.BackupJob(context.Background()) {
		if !r.OK {
			t.Fatalf("first run: %+v", r)
		}
	}
	if _, owner := ownerFiles(t, e, "example.test"); owner != "17\n" {
		t.Fatalf("owner file %q", owner)
	}
}

// A job's backup of a subscription whose repository is recorded as
// another id's fails every unit with the built message and runs no
// restic: nothing is written to the earlier owner's repository, and the
// key and the owner file stay as they were.
func TestJobBackupRefusesARecreatedSubscription(t *testing.T) {
	e, env, log := recreatedEnv(t, false)
	backupAs17(t, e)
	key, owner := ownerFiles(t, e, "example.test")
	before, beforeEnv := log(), repoEnv(env)

	e.Inv.Subscriptions[0].ID = "42"
	rs := e.BackupJob(context.Background())
	if len(rs) != 2 || rs[0].Unit != FilesTag || rs[1].Unit != DBTag {
		t.Fatalf("%+v", rs)
	}
	for _, r := range rs {
		if r.OK || r.Subscription != "example.test" || r.Job != "j1" || r.Snapshot != "" || !refusedAsRecreated(r.Error) {
			t.Errorf("%+v", r)
		}
	}
	if after := strings.TrimPrefix(log(), before); after != "" {
		t.Errorf("restic ran for the earlier subscription's repository:\n%s", after)
	}
	if after := strings.TrimPrefix(repoEnv(env), beforeEnv); strings.Contains(after, "/other/example.test") {
		t.Errorf("restic opened /other/example.test:\n%s", after)
	}
	if k, o := ownerFiles(t, e, "example.test"); k != key || o != owner {
		t.Errorf("key or owner file changed: %q %q", k, o)
	}
}

// A job's forget of a re-created subscription fails with the built
// message before any unlock, forget or prune: the earlier owner's
// backups are not thinned.
func TestJobForgetRefusesARecreatedSubscription(t *testing.T) {
	e, _, log := recreatedEnv(t, false)
	backupAs17(t, e)
	key, owner := ownerFiles(t, e, "example.test")
	e.Job.Keep = config.Keep{Last: 1}
	before := log()

	e.Inv.Subscriptions[0].ID = "42"
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 {
		t.Fatalf("%+v", rs)
	}
	if r := rs[0]; r.OK || r.Subscription != "example.test" || r.Action != "forget" || r.Job != "j1" || !refusedAsRecreated(r.Error) {
		t.Errorf("%+v", r)
	}
	for _, l := range logLines(strings.TrimPrefix(log(), before)) {
		if strings.HasPrefix(l, "unlock") || strings.HasPrefix(l, "forget") || strings.HasPrefix(l, "prune") {
			t.Errorf("restic %s ran for the earlier subscription's repository", l)
		}
	}
	if after := strings.TrimPrefix(log(), before); after != "" {
		t.Errorf("restic ran:\n%s", after)
	}
	if k, o := ownerFiles(t, e, "example.test"); k != key || o != owner {
		t.Errorf("key or owner file changed: %q %q", k, o)
	}
}

// The refusal is per subscription: in the same run, other.example.test,
// with its own key and owner file, is backed up and forgotten as usual.
func TestRecreatedSubscriptionIsRefusedOnlyForItself(t *testing.T) {
	e, env, log := recreatedEnv(t, true)
	if rs := e.BackupJob(context.Background()); len(rs) != 4 {
		t.Fatalf("first run: %+v", rs)
	}
	if _, owner := ownerFiles(t, e, "other.example.test"); owner != "18\n" {
		t.Fatalf("other's owner file %q", owner)
	}
	e.Job.Keep = config.Keep{Last: 1}
	before, beforeEnv := log(), repoEnv(env)

	e.Inv.Subscriptions[0].ID = "42"
	rs := append(e.BackupJob(context.Background()), e.ForgetJob(context.Background())...)
	if len(rs) != 6 {
		t.Fatalf("%+v", rs)
	}
	var otherOK int
	for _, r := range rs {
		switch r.Subscription {
		case "example.test":
			if r.OK || !refusedAsRecreated(r.Error) {
				t.Errorf("example.test: %+v", r)
			}
		case "other.example.test":
			if !r.OK || r.Error != "" {
				t.Errorf("other.example.test: %+v", r)
			}
			otherOK++
		}
	}
	if otherOK != 3 {
		t.Errorf("other.example.test: %d results OK, want its files, db and forget: %+v", otherOK, rs)
	}
	after := logLines(strings.TrimPrefix(log(), before))
	var backups, forgets int
	for _, l := range after {
		switch {
		case strings.HasPrefix(l, "backup "):
			backups++
		case strings.HasPrefix(l, "forget "):
			forgets++
		}
	}
	if backups != 2 || forgets != 1 {
		t.Errorf("other.example.test's backups and forget did not run:\n%s", strings.Join(after, "\n"))
	}
	afterEnv := strings.TrimPrefix(repoEnv(env), beforeEnv)
	if strings.Contains(afterEnv, "RESTIC_REPOSITORY=/other/example.test\n") || !strings.Contains(afterEnv, "RESTIC_REPOSITORY=/other/other.example.test\n") {
		t.Errorf("repositories opened:\n%s", afterEnv)
	}
}

// Under inventory_command a key without an owner file may be an earlier
// subscription's of the same name: a job's backup and forget refuse it
// with the built message, which names relical adopt, and run no restic.
func TestJobRefusesAKeyWithoutOwnerUnderInventoryCommand(t *testing.T) {
	e, _, log := recreatedEnv(t, false)
	writeKey(t, e, "example.test")
	e.Job.Keep = config.Keep{Last: 1}
	rs := append(e.BackupJob(context.Background()), e.ForgetJob(context.Background())...)
	if len(rs) != 3 {
		t.Fatalf("%+v", rs)
	}
	for _, r := range rs {
		if r.OK || !strings.Contains(r.Error, "but no owner file, so it may belong to an earlier subscription of the same name") ||
			!strings.Contains(r.Error, "relical adopt --subscription example.test") {
			t.Errorf("%+v", r)
		}
	}
	if log() != "" {
		t.Errorf("restic ran:\n%s", log())
	}
	if _, err := os.Stat(filepath.Join(e.Cfg.KeysDir, "example.test.id")); err == nil {
		t.Error("an owner was recorded without adopt")
	}
}

// A job that keeps everything thins nothing and runs no restic, so its
// forget of a re-created subscription is its note as for any other.
func TestKeepEverythingForgetOfARecreatedSubscriptionIsItsNote(t *testing.T) {
	e, _, log := recreatedEnv(t, false)
	backupAs17(t, e)
	e.Job.Keep = config.Keep{Everything: true}
	before := log()

	e.Inv.Subscriptions[0].ID = "42"
	rs := e.ForgetJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Note != KeepEverythingNote || rs[0].Error != "" {
		t.Fatalf("%+v", rs)
	}
	if after := strings.TrimPrefix(log(), before); after != "" {
		t.Errorf("restic ran:\n%s", after)
	}
}

// Snapshots, ls and every restore by job open the repository through
// Runner, which refuses a re-created subscription with the same message;
// adopt never replaces the recorded owner.
func TestRunnerAndAdoptRefuseARecreatedSubscription(t *testing.T) {
	e, _, log := recreatedEnv(t, false)
	backupAs17(t, e)
	before := log()

	e.Inv.Subscriptions[0].ID = "42"
	sub := mustSub(t, e, "example.test")
	if _, _, err := e.Runner(sub); err == nil || !refusedAsRecreated(err.Error()) {
		t.Errorf("Runner: %v", err)
	}
	if r := e.Adopt(context.Background(), sub); r.OK || !refusedAsRecreated(r.Error) {
		t.Errorf("adopt: %+v", r)
	}
	if _, owner := ownerFiles(t, e, "example.test"); owner != "17\n" {
		t.Errorf("owner file %q", owner)
	}
	if after := strings.TrimPrefix(log(), before); after != "" {
		t.Errorf("restic ran:\n%s", after)
	}
}
