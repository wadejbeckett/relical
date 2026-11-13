package main

import (
	"encoding/json"
	"os"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// mailJobConfig is jobConfig with j1 backing up sources and a fake
// doveadm, so a mail restore runs to its end.
func mailJobConfig(t *testing.T, sources ...string) (cfgPath, stateDir string) {
	t.Helper()
	cfgPath, stateDir = jobConfig(t)
	b, err := os.ReadFile(cfgPath)
	if err != nil {
		t.Fatal(err)
	}
	var cfg map[string]any
	if err := json.Unmarshal(b, &cfg); err != nil {
		t.Fatal(err)
	}
	cfg["jobs"].([]any)[0].(map[string]any)["sources"] = sources
	cfg["doveadm_bin"] = testutil.FakeDoveadm(t)
	if b, err = json.Marshal(cfg); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(cfgPath, b, 0o600); err != nil {
		t.Fatal(err)
	}
	return cfgPath, stateDir
}

// backup --job j1 with Mail among the sources prints a mail result of the
// job, backs alice's mailbox up at the job's destination tagged mail,
// job:j1 and relical-job, records it in state-jobs.json under the unit
// key mail, and the report lists that row among the job's.
func TestBackupJobWithMail(t *testing.T) {
	cfg, state := mailJobConfig(t, "mail", "files", "db")
	code, out := runCLI("-config", cfg, "backup", "--job", "j1")
	var rs []job.Result
	if code != 0 || json.Unmarshal([]byte(out), &rs) != nil || len(rs) != 4 {
		t.Fatalf("%d %s", code, out)
	}
	if r := rs[0]; !r.OK || r.Unit != "mail" || r.Job != "j1" || r.Subscription != "example.test" || r.Snapshot == "" || r.Mailboxes != 1 {
		t.Errorf("mail: %+v", r)
	}
	if rs[1].Unit != "files" || rs[2].Unit != "db" || rs[3].Action != "forget" {
		t.Errorf("not mail, files, db, then the forget: %s", out)
	}
	if !strings.Contains(fakeLog(), " --group-by host,tags --tag mail --tag job:j1 --tag relical-job --exclude ") {
		t.Errorf("no mail backup of the job:\n%s", fakeLog())
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if !strings.Contains(string(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") || strings.Contains(string(env), "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not at the job's destination:\n%s", env)
	}
	js, err := job.ReadJobState(state)
	if err != nil || !js["j1"]["example.test"]["mail"]["backup"].OK {
		t.Errorf("no mail row in state-jobs.json: %+v %v", js, err)
	}
	code, out = runCLI("-config", cfg, "report")
	var rep job.Report
	if code != 0 || json.Unmarshal([]byte(out), &rep) != nil || len(rep.Jobs) != 1 {
		t.Fatalf("report: %d %s", code, out)
	}
	var units []string
	for _, row := range rep.Jobs[0].Rows {
		units = append(units, row.Unit)
	}
	if strings.Join(units, ",") != "db:example_wp,files,mail" || !rep.Jobs[0].OK {
		t.Errorf("job rows %v: %s", units, out)
	}
}

// restore --domain --mailbox --job j1 asks restic for j1's mail copies
// at j1's destination and restores j1's newest one, though a newer 0.3.0
// copy and a newer copy of j2 exist.
func TestRestoreMailOfAJob(t *testing.T) {
	cfg, _ := mailJobConfig(t, "mail")
	writeTestKey(t, cfg, "example.test")
	snap := func(id, day, extra string) string {
		return `{"id":"` + strings.Repeat(id, 64) + `","time":"2026-10-` + day + `T02:00:00Z","paths":["/m"],"hostname":"h","tags":["mail"` + extra + `]}`
	}
	list := "[" + strings.Join([]string{
		snap("1", "20", ""),
		snap("2", "21", `,"job:j1","relical-job"`),
		snap("3", "22", ""),
		snap("4", "23", `,"job:j2","relical-job"`),
	}, ",") + "]"
	if err := os.WriteFile(os.Getenv("FAKE_SNAPSHOTS_OUT"), []byte(list), 0o600); err != nil {
		t.Fatal(err)
	}
	code, out := runCLI("-config", cfg, "restore", "--domain", "example.test", "--mailbox", "alice", "--job", "j1")
	if code != 0 {
		t.Fatalf("%d %s", code, out)
	}
	var res struct {
		Snapshot   string `json:"snapshot"`
		RestoredTo string `json:"restored_to"`
	}
	if err := json.Unmarshal([]byte(out), &res); err != nil || res.Snapshot != strings.Repeat("2", 64) || res.RestoredTo != "Restored 2026-10-21 22222222" {
		t.Errorf("%v %s", err, out)
	}
	log := fakeLog()
	if !strings.Contains(log, "snapshots --json --tag mail,job:j1\n") || !strings.Contains(log, "restore "+strings.Repeat("2", 64)+" --target") {
		t.Errorf("restic args:\n%s", log)
	}
	env, _ := os.ReadFile(os.Getenv("FAKE_LOG") + ".env")
	if !strings.Contains(string(env), "RESTIC_REPOSITORY=/jobrepo/example.test\n") || strings.Contains(string(env), "RESTIC_REPOSITORY=/repo/") {
		t.Errorf("not the job's destination:\n%s", env)
	}
}
