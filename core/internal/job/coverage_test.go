package job

import (
	"context"
	"os"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
)

// Example GUIDs of the panel form.
const (
	coverGUID  = "6f1c2d3e-0000-4000-8000-000000000001"
	exceptGUID = "6f1c2d3e-0000-4000-8000-000000000002"
)

// coverCase is one Covers and Except of job j1.
type coverCase struct {
	what   string
	covers config.Covers
	except []string
}

// coverCases are every kind a job may cover, each without and with an
// except that names a GUID (none with kind subscriptions, which refuses
// one).
func coverCases() []coverCase {
	var out []coverCase
	for _, c := range []config.Covers{
		{Kind: config.CoversServer},
		{Kind: config.CoversSwitchedOn},
		{Kind: config.CoversPlans, Items: []string{coverGUID}},
		{Kind: config.CoversClients, Items: []string{coverGUID}},
		{Kind: config.CoversSubscriptions, Items: []string{coverGUID}},
	} {
		out = append(out, coverCase{c.Kind, c, nil})
		if c.Kind != config.CoversSubscriptions {
			out = append(out, coverCase{c.Kind + " with except", c, []string{exceptGUID}})
		}
	}
	return out
}

// coverEnv is jobEnv with j1's Covers and Except set to c, in the config
// and on the run. That the config accepts each is config's test
// (TestCoversEveryKindLoads); jobEnv's config is not a whole one.
func coverEnv(t *testing.T, c coverCase) (Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := jobEnv(t)
	e.Cfg.Jobs[0].Covers, e.Cfg.Jobs[0].Except = c.covers, c.except
	j := e.Cfg.Jobs[0]
	e.Job = &j
	return e, env, log
}

// clearFakeLog empties what the fake restic logged so far.
func clearFakeLog(t *testing.T, env map[string]string) {
	t.Helper()
	for _, p := range []string{env["FAKE_LOG"], env["FAKE_LOG"] + ".env"} {
		if err := os.WriteFile(p, nil, 0o600); err != nil {
			t.Fatal(err)
		}
	}
}

// Whatever its kind and Except, a job's run backs up exactly the
// subscriptions whose inventory entry names it: example.test only, at the
// job's destination, as with the whole server.
func TestBackupJobTakesTheInventorysListWhateverTheKind(t *testing.T) {
	for _, c := range coverCases() {
		e, env, log := coverEnv(t, c)
		rs := e.BackupJob(context.Background())
		if len(rs) != 2 || !rs[0].OK || rs[0].Subscription != "example.test" || rs[0].Unit != FilesTag ||
			!rs[1].OK || rs[1].Subscription != "example.test" || rs[1].Unit != DBTag || rs[1].Database != "example_wp" {
			t.Errorf("%s: %+v", c.what, rs)
			continue
		}
		var backups []string
		for _, l := range logLines(log()) {
			if strings.HasPrefix(l, "backup ") {
				backups = append(backups, l)
			}
		}
		if len(backups) != 2 || !strings.HasSuffix(backups[0], "--tag files --tag job:j1 --tag relical-job"+
			" --exclude /var/www/vhosts/example.test/logs/** --exclude /var/www/vhosts/example.test/statistics/logs/**"+
			" --exclude /var/www/vhosts/example.test/tmp/** --exclude /var/www/vhosts/example.test/.cagefs/**"+
			" --exclude /var/www/vhosts/example.test/restored-* /var/www/vhosts/example.test") ||
			!strings.Contains(backups[1], "--tag db --tag db:example_wp --tag job:j1 --tag relical-job -- ") {
			t.Errorf("%s: backups:\n%s", c.what, strings.Join(backups, "\n"))
		}
		if strings.Contains(log(), "other.example.test") || strings.Contains(log(), "third.example.test") {
			t.Errorf("%s: ran more than the job's subscriptions:\n%s", c.what, log())
		}
		if repos := repoEnv(env); !strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") ||
			strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") || strings.Contains(repos, "other.example.test") || strings.Contains(repos, "third.example.test") {
			t.Errorf("%s: not only example.test at the job's destination:\n%s", c.what, repos)
		}
	}
}

// A subscription the inventory no longer lists under the job (a leaver)
// gets no backup and no forget from it, whatever the job's kind and
// Except: its copy stays recorded and nothing runs against its
// repository. Another subscription still listed is thinned alone.
func TestALeaverGetsNoBackupAndNoForget(t *testing.T) {
	for _, c := range coverCases() {
		e, env, log := coverEnv(t, c)
		rs := e.BackupJob(context.Background())
		if len(rs) != 2 || !rs[0].OK || !rs[1].OK {
			t.Fatalf("%s: %+v", c.what, rs)
		}
		if err := e.Record(rs); err != nil {
			t.Fatal(err)
		}
		copies, err := ReadJobCopies(e.Cfg.StateDir)
		if err != nil || copies["j1"]["example.test"].IsZero() {
			t.Fatalf("%s: jobs-copied.json: %+v %v", c.what, copies, err)
		}
		clearFakeLog(t, env)

		// example.test leaves the job.
		e.Inv.Subscriptions[0].Jobs = nil
		if rs := e.ForgetJob(context.Background()); len(rs) != 0 {
			t.Errorf("%s: forget of a leaver: %+v", c.what, rs)
		}
		if l := log(); l != "" {
			t.Errorf("%s: the forget of a leaver ran restic:\n%s", c.what, l)
		}
		if rs := e.BackupJob(context.Background()); len(rs) != 0 {
			t.Errorf("%s: backup of a leaver: %+v", c.what, rs)
		}
		if l := log(); l != "" {
			t.Errorf("%s: the backup of a leaver ran restic:\n%s", c.what, l)
		}
		if copies, err := ReadJobCopies(e.Cfg.StateDir); err != nil || copies["j1"]["example.test"].IsZero() {
			t.Errorf("%s: the leaver's copy is no longer recorded: %+v %v", c.what, copies, err)
		}

		// With j1 also on other.example.test, only it is backed up and
		// then thinned.
		e.Inv.Subscriptions[1].Jobs = append(e.Inv.Subscriptions[1].Jobs, inventory.SubscriptionJob{ID: "j1"})
		rs = e.BackupJob(context.Background())
		if len(rs) != 2 || rs[0].Subscription != "other.example.test" || rs[1].Subscription != "other.example.test" {
			t.Errorf("%s: backup: %+v", c.what, rs)
		}
		clearFakeLog(t, env)
		rs = e.ForgetJob(context.Background())
		if len(rs) != 1 || !rs[0].OK || rs[0].Note != "" || rs[0].Subscription != "other.example.test" || rs[0].Action != "forget" {
			t.Errorf("%s: forget: %+v", c.what, rs)
		}
		if !strings.Contains(log(), "forget ") {
			t.Errorf("%s: no forget ran:\n%s", c.what, log())
		}
		repos := repoEnv(env)
		if !strings.Contains(repos, "RESTIC_REPOSITORY=/other/other.example.test\n") ||
			strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") || strings.Contains(repos, "third.example.test") ||
			strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") {
			t.Errorf("%s: the forget reached more than other.example.test:\n%s", c.what, repos)
		}
		if strings.Contains(log(), "/var/www/vhosts/example.test") {
			t.Errorf("%s: the forget touched the leaver:\n%s", c.what, log())
		}
	}
}
