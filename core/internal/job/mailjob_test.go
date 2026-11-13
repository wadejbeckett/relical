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

// mailRoot is the directory under which setup's mail domains live.
func mailRoot(e Env) string {
	return strings.TrimSuffix(e.Cfg.MailboxPattern, "/{domain}/{mailbox}/Maildir")
}

// mailJobEnv is jobEnv with j1 backing up Mail alone and a third mailbox,
// carol of shop.example.test, so example.test's two mail domains hold
// alice, bob and carol.
func mailJobEnv(t *testing.T) (Env, map[string]string, func() string) {
	t.Helper()
	e, env, log := jobEnv(t)
	if err := os.MkdirAll(filepath.Join(mailRoot(e), "shop.example.test", "carol", "Maildir", "cur"), 0o700); err != nil {
		t.Fatal(err)
	}
	e.Cfg.Jobs[0].Sources = []string{"mail"}
	j := e.Cfg.Jobs[0]
	e.Job = &j
	return e, env, log
}

// backupLines are the restic backup calls of the fake's log.
func backupLines(log string) []string {
	var out []string
	for _, l := range logLines(log) {
		if strings.HasPrefix(l, "backup ") {
			out = append(out, l)
		}
	}
	return out
}

// mailArgv is the restic backup argv of a mail snapshot of the Maildirs
// of boxes (mailbox paths, in order) with tags.
func mailArgv(boxes []string, tags ...string) string {
	args := []string{"backup --json --host host.example.test --one-file-system --group-by host,tags"}
	for _, t := range tags {
		args = append(args, "--tag "+t)
	}
	for _, x := range CommonExcludes {
		args = append(args, "--exclude "+x)
	}
	for _, b := range boxes {
		args = append(args, "--exclude "+b+"/tmp/*", "--exclude "+b+"/.*/tmp/*")
	}
	return strings.Join(append(args, boxes...), " ")
}

// A job's run with Mail backs up every mailbox of every mail domain of
// each covered subscription into one snapshot, tagged mail, job:j1 and
// relical-job, its parent chosen by host and tags, at the job's
// destination.
func TestJobMailBacksUpEveryMailboxIntoOneSnapshot(t *testing.T) {
	e, env, log := mailJobEnv(t)
	rs := e.BackupJob(context.Background())
	if len(rs) != 1 {
		t.Fatalf("%d results: %+v", len(rs), rs)
	}
	if r := rs[0]; !r.OK || r.Subscription != "example.test" || r.Unit != MailTag || r.Job != "j1" || r.Snapshot == "" || r.Mailboxes != 3 || r.Note != "" {
		t.Errorf("mail: %+v", r)
	}
	root := mailRoot(e)
	boxes := []string{
		filepath.Join(root, "example.test", "alice", "Maildir"),
		filepath.Join(root, "example.test", "bob", "Maildir"),
		filepath.Join(root, "shop.example.test", "carol", "Maildir"),
	}
	want := mailArgv(boxes, "mail", "job:j1", "relical-job")
	if b := backupLines(log()); len(b) != 1 || b[0] != want {
		t.Errorf("backups:\n%s\nwant\n%s", strings.Join(b, "\n"), want)
	}
	if !strings.Contains(log(), "--group-by host,tags --tag mail --tag job:j1 --tag relical-job") {
		t.Errorf("tags:\n%s", log())
	}
	repos := repoEnv(env)
	if !strings.Contains(repos, "RESTIC_REPOSITORY=/other/example.test\n") || strings.Contains(repos, "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not only at the job's destination:\n%s", repos)
	}
}

// A covered subscription the inventory lists only for its jobs (features
// []) still has its mail backed up by a job with Mail.
func TestJobMailBacksUpAJobOnlySubscription(t *testing.T) {
	e, _, log := mailJobEnv(t)
	e.Inv.Subscriptions[0].Features = []string{}
	rs := e.BackupJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Unit != MailTag || rs[0].Job != "j1" || rs[0].Mailboxes != 3 || rs[0].Snapshot == "" {
		t.Fatalf("%+v", rs)
	}
	if b := backupLines(log()); len(b) != 1 || !strings.Contains(b[0], "--tag mail --tag job:j1 --tag relical-job") {
		t.Errorf("backups:\n%s", log())
	}
}

// A covered subscription whose mail domains hold no mailbox is OK with
// the note "no mailboxes", and restic makes no backup.
func TestJobMailWithoutMailboxes(t *testing.T) {
	e, _, log := mailJobEnv(t)
	e.Inv.Subscriptions[0].MailDomains = []string{"empty.example.test"}
	rs := e.BackupJob(context.Background())
	if len(rs) != 1 || !rs[0].OK || rs[0].Unit != MailTag || rs[0].Job != "j1" || rs[0].Note != NoMailboxesNote || rs[0].Snapshot != "" || rs[0].Error != "" {
		t.Fatalf("%+v", rs)
	}
	if b := backupLines(log()); len(b) != 0 {
		t.Errorf("restic backed up:\n%s", strings.Join(b, "\n"))
	}
}

// A job without Mail runs no mail backup, though the subscription's
// 0.3.0 features say mail; BackupMail called in such a job's run backs up
// nothing and says why.
func TestAJobWithoutMailBacksUpNoMail(t *testing.T) {
	e, _, log := jobEnv(t)
	for _, r := range e.BackupJob(context.Background()) {
		if r.Unit == MailTag {
			t.Errorf("a mail result: %+v", r)
		}
	}
	if strings.Contains(log(), "--tag mail") {
		t.Errorf("a mail backup:\n%s", log())
	}
	if err := os.Truncate(log0(t, e), 0); err != nil {
		t.Fatal(err)
	}
	r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0])
	if !r.OK || r.Job != "j1" || r.Unit != MailTag || r.Note != "mail is not among the job's sources; nothing to back up" || r.Snapshot != "" {
		t.Errorf("%+v", r)
	}
	if log() != "" {
		t.Errorf("restic ran:\n%s", log())
	}
}

// log0 is the fake restic's log file of e.
func log0(t *testing.T, e Env) string {
	t.Helper()
	p, ok := e.ExtraEnv["FAKE_LOG"]
	if !ok {
		t.Fatal("no FAKE_LOG")
	}
	return p
}

// A domain the 0.3.0 email archive stores is left out of the 0.3.0 mail
// backup, as built, but never out of a job's: the job's run backs up
// alice and bob of example.test and carol of shop.example.test, with no
// note about the archive.
func TestJobMailDoesNotLeaveADomainToItsArchive(t *testing.T) {
	e, log := archivedSetup(t)
	placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
	sub := e.Inv.Subscriptions[0]
	r := e.BackupMail(context.Background(), sub)
	if !r.OK || r.Mailboxes != 1 || r.Note != "left to their email archive: example.test" || r.Job != "" {
		t.Fatalf("0.3.0: %+v", r)
	}
	if b := backupLines(log()); len(b) != 1 || strings.Contains(b[0], "/example.test/alice/") || !strings.Contains(b[0], " --tag mail --exclude ") {
		t.Fatalf("0.3.0 backup:\n%s", log())
	}

	e.Cfg.Jobs = []config.Job{{ID: "j1", Name: "Mail backup", Sources: []string{"mail"}, Covers: config.Covers{Kind: config.CoversServer},
		BackupType: config.BackupIncremental, Destination: "other", Keep: config.Keep{Daily: 14, Weekly: 8, Monthly: 12}, Enabled: true}}
	sub.Jobs = []inventory.SubscriptionJob{{ID: "j1"}}
	j := e.Cfg.Jobs[0]
	e.Job = &j
	r = e.BackupMail(context.Background(), sub)
	if !r.OK || r.Mailboxes != 3 || r.Note != "" || r.Job != "j1" || r.Snapshot == "" {
		t.Fatalf("job: %+v", r)
	}
	b := backupLines(log())
	if len(b) != 2 {
		t.Fatalf("backups:\n%s", log())
	}
	root := mailRoot(e)
	want := mailArgv([]string{
		filepath.Join(root, "example.test", "alice", "Maildir"),
		filepath.Join(root, "example.test", "bob", "Maildir"),
		filepath.Join(root, "shop.example.test", "carol", "Maildir"),
	}, "mail", "job:j1", "relical-job")
	if b[1] != want {
		t.Errorf("job backup:\n%s\nwant\n%s", b[1], want)
	}
	// The 0.3.0 run still leaves the domain to its archive afterwards.
	e.Job = nil
	if r := e.BackupMail(context.Background(), sub); !r.OK || r.Note != "left to their email archive: example.test" {
		t.Errorf("0.3.0 again: %+v", r)
	}
}
