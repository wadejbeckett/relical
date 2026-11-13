package inventory

import (
	"bytes"
	"context"
	"encoding/json"
	"os"
	"path/filepath"
	"testing"

	"filippo.io/age"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
)

// sharedRules is panels/plesk/tests/fixtures/core-rules.json: the names the
// core and the Plesk extension's CoreRules must both accept or refuse. The
// extension's CoreRulesTest reads the same file, so the two copies of the
// rules cannot drift; the core is canonical.
type sharedRules struct {
	About             string            `json:"about"`
	SubscriptionNames acceptRefuse      `json:"subscription_names"`
	SysUsers          acceptRefuse      `json:"sys_users"`
	Databases         acceptRefuse      `json:"databases"`
	SftpHosts         aboutAcceptRefuse `json:"sftp_hosts"`
	SftpUsers         aboutAcceptRefuse `json:"sftp_users"`
	RepositoryPaths   aboutAcceptRefuse `json:"repository_paths"`
	SftpArgs          aboutAcceptRefuse `json:"sftp_args"`
	EscrowRecipients  aboutAcceptRefuse `json:"escrow_recipients"`
	Homes             struct {
		FilesRoots []string   `json:"files_roots"`
		Accept     []homeCase `json:"accept"`
		Refuse     []homeCase `json:"refuse"`
	} `json:"homes"`
	DomainGUIDs        aboutRule `json:"domain_guids"`
	PanelIDs           aboutRule `json:"panel_ids"`
	OwnerLogins        aboutRule `json:"owner_logins"`
	ArchiveDomainNames struct {
		About       string   `json:"about"`
		MailDomains []string `json:"mail_domains"`
		Accept      []string `json:"accept"`
		Refuse      []string `json:"refuse"`
	} `json:"archive_domain_names"`
	// Keep is a job's keep: config's TestSharedKeepRules checks its cases.
	Keep struct {
		About  string            `json:"about"`
		Accept []json.RawMessage `json:"accept"`
		Refuse []json.RawMessage `json:"refuse"`
	} `json:"keep"`
}

// aboutRule is an accept/refuse section with its explanation.
type aboutRule struct {
	About  string   `json:"about"`
	Accept []string `json:"accept"`
	Refuse []string `json:"refuse"`
}

type acceptRefuse struct {
	Accept []string `json:"accept"`
	Refuse []string `json:"refuse"`
}

type aboutAcceptRefuse struct {
	About  string   `json:"about"`
	Accept []string `json:"accept"`
	Refuse []string `json:"refuse"`
}

type homeCase struct {
	Name string `json:"name"`
	Home string `json:"home"`
}

func readSharedRules(t *testing.T) sharedRules {
	t.Helper()
	b, err := os.ReadFile(filepath.Join("..", "..", "..", "panels", "plesk", "tests", "fixtures", "core-rules.json"))
	if err != nil {
		t.Fatalf("shared rules fixture: %v", err)
	}
	var r sharedRules
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	if err := dec.Decode(&r); err != nil {
		t.Fatalf("shared rules fixture: %v", err)
	}
	if len(r.SubscriptionNames.Accept) == 0 || len(r.SysUsers.Accept) == 0 || len(r.Databases.Accept) == 0 || len(r.SftpHosts.Accept) == 0 || len(r.SftpHosts.Refuse) == 0 || len(r.SftpUsers.Accept) == 0 || len(r.SftpUsers.Refuse) == 0 || len(r.RepositoryPaths.Accept) == 0 || len(r.RepositoryPaths.Refuse) == 0 || len(r.EscrowRecipients.Accept) == 0 || len(r.EscrowRecipients.Refuse) == 0 || len(r.Homes.Accept) == 0 || len(r.Homes.FilesRoots) == 0 || len(r.Keep.Accept) == 0 || len(r.Keep.Refuse) == 0 {
		t.Fatal("shared rules fixture is missing a section")
	}
	return r
}

// accepted runs one subscription through Load and reports whether it was
// kept, with the reason when it was skipped.
func accepted(t *testing.T, roots []string, over map[string]any) (bool, string) {
	t.Helper()
	cfg := cfgWith(list(sub(over)))
	if roots != nil {
		cfg.Roots.Files = roots
	}
	inv, err := Load(context.Background(), cfg)
	if err != nil {
		t.Fatalf("Load: %v", err)
	}
	if len(inv.Subscriptions) == 1 {
		return true, ""
	}
	if len(inv.Skipped) == 1 {
		return false, inv.Skipped[0].Reason
	}
	t.Fatalf("Load kept %d and skipped %d subscriptions, want one of either", len(inv.Subscriptions), len(inv.Skipped))
	return false, ""
}

func TestSharedRulesFixture(t *testing.T) {
	r := readSharedRules(t)
	check := func(t *testing.T, what, value string, want bool, over map[string]any, roots []string) {
		t.Helper()
		got, why := accepted(t, roots, over)
		if got != want {
			if want {
				t.Errorf("%s %q: core refuses it (%s), fixture says accept", what, value, why)
			} else {
				t.Errorf("%s %q: core accepts it, fixture says refuse", what, value)
			}
		}
	}

	t.Run("subscription_names", func(t *testing.T) {
		// A mail-only subscription: no webspace, so only the name is tested.
		over := func(n string) map[string]any {
			return map[string]any{"name": n, "features": []string{"mail"}, "sys_user": "", "uid": 0, "gid": 0,
				"home": nil, "files": nil, "mail_domains": []string{}, "databases": nil}
		}
		for _, n := range r.SubscriptionNames.Accept {
			check(t, "subscription name", n, true, over(n), nil)
		}
		for _, n := range r.SubscriptionNames.Refuse {
			check(t, "subscription name", n, false, over(n), nil)
		}
	})

	t.Run("sys_users", func(t *testing.T) {
		for _, u := range r.SysUsers.Accept {
			check(t, "sys_user", u, true, map[string]any{"sys_user": u}, nil)
		}
		for _, u := range r.SysUsers.Refuse {
			check(t, "sys_user", u, false, map[string]any{"sys_user": u}, nil)
		}
	})

	t.Run("databases", func(t *testing.T) {
		over := func(d string) map[string]any {
			return map[string]any{"databases": []map[string]string{{"type": "mysql", "name": d}}}
		}
		for _, d := range r.Databases.Accept {
			check(t, "database", d, true, over(d), nil)
			if !ValidDatabaseName(d) {
				t.Errorf("database %q: ValidDatabaseName refuses it, fixture says accept", d)
			}
		}
		for _, d := range r.Databases.Refuse {
			check(t, "database", d, false, over(d), nil)
			if ValidDatabaseName(d) {
				t.Errorf("database %q: ValidDatabaseName accepts it, fixture says refuse", d)
			}
		}
	})

	t.Run("homes", func(t *testing.T) {
		// files needs a webspace; the files list is the home itself, so
		// only home decides.
		over := func(c homeCase) map[string]any {
			return map[string]any{"name": c.Name, "home": c.Home, "features": []string{"files"}, "files": []string{c.Home},
				"mail_domains": []string{}}
		}
		for _, c := range r.Homes.Accept {
			check(t, "home of "+c.Name, c.Home, true, over(c), r.Homes.FilesRoots)
		}
		for _, c := range r.Homes.Refuse {
			check(t, "home of "+c.Name, c.Home, false, over(c), r.Homes.FilesRoots)
		}
	})
}

// archiveAccepted loads one subscription with an archive object changed by
// set and reports whether the archive part passed validation, with the
// reason when it did not. The backup part must pass either way.
func archiveAccepted(t *testing.T, mailDomains []string, set func(owner map[string]any, domain map[string]any)) (bool, string) {
	t.Helper()
	owner := map[string]any{"id": "5", "login": "cust1", "type": "customer"}
	domain := map[string]any{"id": "17", "guid": "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f", "name": mailDomains[0], "state": "active", "enabled_by": []string{"plan"}, "frozen_by": []string{}}
	set(owner, domain)
	a := archiveObj(map[string]any{"domains": []map[string]any{domain}})
	inv, err := Load(context.Background(), cfgWith(list(archived(a, map[string]any{"owner": owner, "mail_domains": mailDomains}))))
	if err != nil || len(inv.Subscriptions) != 1 {
		t.Fatalf("Load: %v %+v", err, inv.Skipped)
	}
	return inv.Subscriptions[0].ArchiveInvalid == "", inv.Subscriptions[0].ArchiveInvalid
}

// The archive rules the extension's CoreRules mirrors: each value is
// checked by the validator and by loading an archive object that uses it.
func TestSharedArchiveRules(t *testing.T) {
	r := readSharedRules(t)
	if len(r.DomainGUIDs.Refuse) == 0 || len(r.PanelIDs.Refuse) == 0 || len(r.OwnerLogins.Refuse) == 0 || len(r.ArchiveDomainNames.Refuse) == 0 {
		t.Fatal("shared rules fixture is missing an archive section")
	}
	mail := []string{"example.test", "shop.example.test"}
	check := func(what, v string, want, valid bool, set func(owner, domain map[string]any), mailDomains []string) {
		t.Helper()
		if valid != want {
			t.Errorf("%s %q: validator says %v, fixture says %v", what, v, valid, want)
		}
		if got, why := archiveAccepted(t, mailDomains, set); got != want {
			t.Errorf("%s %q: archive accepted %v (%s), fixture says %v", what, v, got, why, want)
		}
	}
	for want, values := range map[bool][]string{true: r.DomainGUIDs.Accept, false: r.DomainGUIDs.Refuse} {
		for _, g := range values {
			check("domain GUID", g, want, ValidGUID(g), func(_, d map[string]any) { d["guid"] = g }, mail)
		}
	}
	for want, values := range map[bool][]string{true: r.PanelIDs.Accept, false: r.PanelIDs.Refuse} {
		for _, id := range values {
			check("domain id", id, want, ValidPanelID(id), func(_, d map[string]any) { d["id"] = id }, mail)
			check("owner id", id, want, ValidPanelID(id), func(o, _ map[string]any) { o["id"] = id }, mail)
		}
	}
	for want, values := range map[bool][]string{true: r.OwnerLogins.Accept, false: r.OwnerLogins.Refuse} {
		for _, l := range values {
			check("owner login", l, want, ValidLogin(l), func(o, _ map[string]any) { o["login"] = l }, mail)
		}
	}
	n := r.ArchiveDomainNames
	for want, values := range map[bool][]string{true: n.Accept, false: n.Refuse} {
		for _, name := range values {
			ok, _ := archiveAccepted(t, n.MailDomains, func(_, d map[string]any) { d["name"] = name })
			if ok != want {
				t.Errorf("archive domain name %q with mail_domains %q: accepted %v, fixture says %v", name, n.MailDomains, ok, want)
			}
		}
	}
}

// sftpConfig is a configuration whose one destination is an sftp:
// repository and archive repository with the given user and host.
func sftpConfig(user, host string) string {
	at := user + "@" + host
	return `{"version": 2, "server_id": "host.example.test", "state_dir": "/var/lib/relical", "keys_dir": "/etc/relical/keys",
  "inventory_command": ["/usr/local/sbin/inventory"], "default_destination": "box",
  "destinations": {"box": {"repository": ` + quote("sftp:"+at+":relical/{subscription}") + `,
    "archive_repository": ` + quote("sftp:"+at+":relical/_archive/{archive}") + `, "prune": "local"}}}`
}

func quote(s string) string { b, _ := json.Marshal(s); return string(b) }

func loadsSftp(t *testing.T, user, host string) error {
	t.Helper()
	p := filepath.Join(t.TempDir(), "config.json")
	if err := os.WriteFile(p, []byte(sftpConfig(user, host)), 0o600); err != nil {
		t.Fatal(err)
	}
	_, err := config.Load(p)
	return err
}

// The sftp host and user rules of the config (4.1), which the extension's
// ConfigWriter mirrors: each value is checked by the validator and by
// loading a configuration whose repository and archive repository use it.
func TestSharedSftpRules(t *testing.T) {
	r := readSharedRules(t)
	for _, h := range r.SftpHosts.Accept {
		if !config.ValidSftpHost(h) {
			t.Errorf("sftp host %q: core refuses it, fixture says accept", h)
		}
		if err := loadsSftp(t, "backup", h); err != nil {
			t.Errorf("sftp host %q: config refused: %v", h, err)
		}
	}
	for _, h := range r.SftpHosts.Refuse {
		if config.ValidSftpHost(h) {
			t.Errorf("sftp host %q: core accepts it, fixture says refuse", h)
		}
		if err := loadsSftp(t, "backup", h); err == nil {
			t.Errorf("sftp host %q: config accepted", h)
		}
	}
	for _, u := range r.SftpUsers.Accept {
		if !config.ValidSftpUser(u) {
			t.Errorf("sftp user %q: core refuses it, fixture says accept", u)
		}
		if err := loadsSftp(t, u, "box.example.test"); err != nil {
			t.Errorf("sftp user %q: config refused: %v", u, err)
		}
	}
	for _, u := range r.SftpUsers.Refuse {
		if config.ValidSftpUser(u) {
			t.Errorf("sftp user %q: core accepts it, fixture says refuse", u)
		}
		// An empty user is no user at all in the repository string
		// ("sftp:@host:..."), which the config refuses as well.
		if err := loadsSftp(t, u, "box.example.test"); err == nil {
			t.Errorf("sftp user %q: config accepted", u)
		}
	}
	// The research's injections are among the refusals.
	refused := map[string]bool{}
	for _, h := range r.SftpHosts.Refuse {
		refused[h] = true
	}
	for _, h := range []string{"-oProxyCommand=x", "-Fx", "a@b", "h%x", "box.example.test.", "box-.example.test"} {
		if !refused[h] {
			t.Errorf("the fixture's sftp_hosts.refuse lacks %q", h)
		}
	}
}

// The sftp_args rules of the config (4.1): config.Validate and
// destination.Build accept and refuse exactly the same arguments, so a
// config that loads never fails only when an archive, escrow or purge
// run builds its target.
func TestSharedSftpArgs(t *testing.T) {
	r := readSharedRules(t)
	if len(r.SftpArgs.Accept) == 0 || len(r.SftpArgs.Refuse) == 0 {
		t.Fatal("the fixture has no sftp_args cases")
	}
	for want, list := range map[bool][]string{true: r.SftpArgs.Accept, false: r.SftpArgs.Refuse} {
		for _, args := range list {
			body := `{"version": 2, "server_id": "host.example.test", "state_dir": "/var/lib/relical", "keys_dir": "/etc/relical/keys",
  "inventory_command": ["/usr/local/sbin/inventory"], "default_destination": "box",
  "destinations": {"box": {"repository": "sftp:backup@box.example.test:relical/{subscription}",
    "archive_repository": "sftp:backup@box.example.test:relical/_archive/{archive}", "prune": "local", "sftp_args": ` + quote(args) + `}}}`
			p := filepath.Join(t.TempDir(), "config.json")
			if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
				t.Fatal(err)
			}
			_, err := config.Load(p)
			if (err == nil) != want {
				t.Errorf("sftp_args %q: config.Load gives %v, fixture says accept %v", args, err, want)
			}
			d := config.Destination{
				Repository:        "sftp:backup@box.example.test:relical/{subscription}",
				ArchiveRepository: "sftp:backup@box.example.test:relical/_archive/{archive}",
				SftpArgs:          args,
				Prune:             "local",
			}
			for _, rn := range []struct {
				role destination.Role
				name string
			}{{destination.RoleBackup, "example.test"}, {destination.RoleArchive, "a0123456789abcdef"}} {
				if _, err := destination.Build(d, rn.role, rn.name); (err == nil) != want {
					t.Errorf("sftp_args %q: destination.Build(%s) gives %v, fixture says accept %v", args, rn.role, err, want)
				}
			}
		}
	}
}

// The repository path rules of the config (4.1), which the extension's
// ConfigWriter::path() must mirror: each path is loaded in the repository
// form the extension renders, sftp:<user>@<host>:<path>/{subscription}.
func TestSharedRepositoryPaths(t *testing.T) {
	r := readSharedRules(t)
	loads := func(path, archive string) error {
		t.Helper()
		extra := ""
		if archive != "" {
			extra = `, "archive_repository": ` + quote(archive)
		}
		body := `{"version": 2, "server_id": "host.example.test", "state_dir": "/var/lib/relical", "keys_dir": "/etc/relical/keys",
  "inventory_command": ["/usr/local/sbin/inventory"], "default_destination": "box",
  "destinations": {"box": {"repository": ` + quote("sftp:backup@box.example.test:"+path+"/{subscription}") + extra + `, "prune": "local"}}}`
		p := filepath.Join(t.TempDir(), "config.json")
		if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
		_, err := config.Load(p)
		return err
	}
	for _, path := range r.RepositoryPaths.Accept {
		if err := loads(path, ""); err != nil {
			t.Errorf("repository path %q: config refused: %v", path, err)
		}
		// The extension renders the archive repository from the same path.
		if err := loads(path, "sftp:backup@box.example.test:"+path+"/_archive/{archive}"); err != nil {
			t.Errorf("repository path %q with its archive repository: config refused: %v", path, err)
		}
	}
	for _, path := range r.RepositoryPaths.Refuse {
		if err := loads(path, ""); err == nil {
			t.Errorf("repository path %q: config accepted", path)
		}
	}
}

// The escrow recipient rule of the config (4.1), which the extension's
// CoreRules::validAgeRecipient() mirrors: each line is parsed as age does
// and loaded as the only recipient of a configuration that can hold one.
func TestSharedEscrowRecipients(t *testing.T) {
	r := readSharedRules(t)
	loads := func(recipient string) error {
		t.Helper()
		body := `{"version": 2, "server_id": "host.example.test", "state_dir": "/var/lib/relical", "keys_dir": "/etc/relical/keys",
  "inventory_command": ["/usr/local/sbin/inventory"], "default_destination": "box",
  "destinations": {"box": {"repository": "sftp:backup@box.example.test:relical/{subscription}",
    "archive_repository": "sftp:backup@box.example.test:relical/_archive/{archive}", "prune": "local"}},
  "escrow": {"recipients": [` + quote(recipient) + `]}}`
		p := filepath.Join(t.TempDir(), "config.json")
		if err := os.WriteFile(p, []byte(body), 0o600); err != nil {
			t.Fatal(err)
		}
		_, err := config.Load(p)
		return err
	}
	for _, rc := range r.EscrowRecipients.Accept {
		if _, err := age.ParseX25519Recipient(rc); err != nil {
			t.Errorf("escrow recipient %q: age refuses it (%v), fixture says accept", rc, err)
		}
		if err := loads(rc); err != nil {
			t.Errorf("escrow recipient %q: config refused: %v", rc, err)
		}
	}
	for _, rc := range r.EscrowRecipients.Refuse {
		if _, err := age.ParseX25519Recipient(rc); err == nil {
			t.Errorf("escrow recipient %q: age accepts it, fixture says refuse", rc)
		}
		if err := loads(rc); err == nil {
			t.Errorf("escrow recipient %q: config accepted", rc)
		}
	}
}
