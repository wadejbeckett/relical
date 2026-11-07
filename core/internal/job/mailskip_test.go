package job

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

const (
	skipGUIDA = "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f"
	skipGUIDB = "0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d"
)

// archivedSetup gives example.test (two mailboxes) and shop.example.test
// (one mailbox) archive settings for both domains.
func archivedSetup(t *testing.T) (Env, func() string) {
	t.Helper()
	e, _, log := setup(t, "local")
	mail := filepath.Dir(filepath.Dir(strings.TrimSuffix(e.Cfg.MailboxPattern, "/{mailbox}/Maildir")))
	if err := os.MkdirAll(filepath.Join(mail, "mail", "shop.example.test", "carol", "Maildir", "cur"), 0o700); err != nil {
		t.Fatal(err)
	}
	s := &e.Inv.Subscriptions[0]
	s.ID = "17"
	s.Archive = &inventory.Archive{Mode: "copy", IntervalHours: 12, Domains: []inventory.ArchiveDomain{
		{ID: "17", GUID: skipGUIDA, Name: "example.test", State: "active", EnabledBy: []string{"plan"}, FrozenBy: []string{}},
		{ID: "23", GUID: skipGUIDB, Name: "shop.example.test", State: "active", EnabledBy: []string{"plan"}, FrozenBy: []string{}},
	}}
	return e, log
}

// placeSummary writes an owner file carrying binding and the archive's
// summary.json.
func placeSummary(t *testing.T, e Env, aid, binding string, s index.Summary) {
	t.Helper()
	o := keys.NewOwner(keys.OwnerSpec{AID: aid, Binding: binding, DomainID: "17", DomainName: "example.test", SubscriptionID: "17",
		Account: keys.Account{ID: "5", Login: "cust1", Type: "customer"}, Destination: "d", DestinationOwner: "provider",
		ServerID: "host.example.test", By: "inventory"}, time.Date(2026, 10, 1, 0, 0, 0, 0, time.UTC))
	if _, _, err := keys.EnsureArchiveKey(e.Cfg.KeysDir, aid); err != nil {
		t.Fatal(err)
	}
	if err := keys.WriteNewOwner(e.Cfg.KeysDir, o); err != nil {
		t.Fatal(err)
	}
	dir := filepath.Join(e.Cfg.StateDir, "archive", aid)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	s.AID = aid
	if err := index.WriteSummary(filepath.Join(dir, index.SummaryName), s); err != nil {
		t.Fatal(err)
	}
}

// copying is the summary of an archive that has its first pass and
// copies on time: its last successful run an hour before the setup's
// clock, no open alarm.
func copying() index.Summary {
	last := "2026-10-15T01:00:00Z"
	return index.Summary{State: "active", FirstPassComplete: true, LastSuccess: &last}
}

func TestMailUnitLeavesAnActiveArchiveAfterItsFirstPassToIt(t *testing.T) {
	e, log := archivedSetup(t)
	placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
	r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0])
	if !r.OK || r.Mailboxes != 1 || r.Note != "left to their email archive: example.test" {
		t.Fatalf("%+v", r)
	}
	l := log()
	if strings.Contains(l, "/example.test/alice/") || !strings.Contains(l, "/shop.example.test/carol/") {
		t.Errorf("the backup did not leave out only the archived domain:\n%s", l)
	}
	// mailboxes and the 0.2.x restore still see every mailbox.
	boxes, err := e.Mailboxes(e.Inv.Subscriptions[0])
	if err != nil || len(boxes) != 3 {
		t.Errorf("Mailboxes: %d %v", len(boxes), err)
	}
}

// An archive whose last successful run is within twice its interval
// still takes the domain.
func TestMailUnitLeavesAnArchiveWithinTwiceItsInterval(t *testing.T) {
	e, _ := archivedSetup(t)
	s := copying()
	last := "2026-10-14T02:00:00Z"
	s.LastSuccess = &last
	placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, s)
	if r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0]); !r.OK || r.Note != "left to their email archive: example.test" {
		t.Fatalf("%+v", r)
	}
}

func TestMailUnitBacksUpAnArchivedDomainUntilItsArchiveTakesIt(t *testing.T) {
	for name, s := range map[string]index.Summary{
		"first pass running": {State: "active", FirstPassComplete: false},
		"frozen":             {State: "frozen", FirstPassComplete: true},
		"held":               {State: "held", FirstPassComplete: true},
		"purged":             {State: "purged", FirstPassComplete: true},
	} {
		t.Run(name, func(t *testing.T) {
			e, log := archivedSetup(t)
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, s)
			r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0])
			if !r.OK || r.Mailboxes != 3 || r.Note != "" || !strings.Contains(log(), "/example.test/alice/") {
				t.Fatalf("%+v", r)
			}
		})
	}
}

func TestMailUnitBacksUpWhatItCannotTellIsArchived(t *testing.T) {
	cases := map[string]func(t *testing.T, e Env){
		"duplicate binding": func(t *testing.T, e Env) {
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			placeSummary(t, e, "a0c1d2e3f4a5b6c7d", skipGUIDA, copying())
		},
		"unreadable summary": func(t *testing.T, e Env) {
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			if err := os.WriteFile(filepath.Join(e.Cfg.StateDir, "archive", "a3f9c2e17b4d5a608", index.SummaryName), []byte("{"), 0o600); err != nil {
				t.Fatal(err)
			}
		},
		"summary of another archive": func(t *testing.T, e Env) {
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			b, _ := os.ReadFile(filepath.Join(e.Cfg.StateDir, "archive", "a3f9c2e17b4d5a608", index.SummaryName))
			b = []byte(strings.Replace(string(b), "a3f9c2e17b4d5a608", "a0c1d2e3f4a5b6c7d", 1))
			os.WriteFile(filepath.Join(e.Cfg.StateDir, "archive", "a3f9c2e17b4d5a608", index.SummaryName), b, 0o600)
		},
		"an owner file that cannot be read": func(t *testing.T, e Env) {
			// It may be a second carrier of the same binding, so no archive
			// can be told to be the only one.
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			if err := os.WriteFile(filepath.Join(keys.ArchiveDir(e.Cfg.KeysDir), "a0c1d2e3f4a5b6c7d.owner"), []byte("garbage"), 0o600); err != nil {
				t.Fatal(err)
			}
		},
		"frozen in the inventory before the archive's summary says so": func(t *testing.T, e Env) {
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			d := &e.Inv.Subscriptions[0].Archive.Domains[0]
			d.State, d.FrozenBy = "frozen", []string{"panel"}
		},
		// An archive that has stopped copying keeps no new mail, so the
		// mail backup keeps the domain until an administrator resolves it.
		"an open alarm": func(t *testing.T, e Env) {
			s := copying()
			s.Alarms = 1
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, s)
		},
		"no successful run for twice the interval": func(t *testing.T, e Env) {
			s := copying()
			last := "2026-10-14T01:59:59Z"
			s.LastSuccess = &last
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, s)
		},
		"no successful run": func(t *testing.T, e Env) {
			s := copying()
			s.LastSuccess = nil
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, s)
		},
		"invalid archive settings": func(t *testing.T, e Env) {
			placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
			e.Inv.Subscriptions[0].ArchiveInvalid = "archive.mode: \"x\" is not copy or copy-delete"
		},
	}
	for name, prep := range cases {
		t.Run(name, func(t *testing.T) {
			e, _ := archivedSetup(t)
			prep(t, e)
			r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0])
			if !r.OK || r.Mailboxes != 3 || r.Note != "" {
				t.Fatalf("%+v", r)
			}
		})
	}
}

func TestMailUnitWithEveryDomainArchivedRunsNoRestic(t *testing.T) {
	e, log := archivedSetup(t)
	placeSummary(t, e, "a3f9c2e17b4d5a608", skipGUIDA, copying())
	placeSummary(t, e, "a5d07c3e9b1f24861", skipGUIDB, copying())
	r := e.BackupMail(context.Background(), e.Inv.Subscriptions[0])
	if !r.OK || r.Mailboxes != 0 || r.Snapshot != "" || r.Note != "left to their email archive: example.test, shop.example.test" {
		t.Fatalf("%+v", r)
	}
	if log() != "" {
		t.Errorf("restic ran:\n%s", log())
	}
}
