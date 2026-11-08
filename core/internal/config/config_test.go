package config

import (
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

const validJSON = `{
  "version": 2,
  "server_id": "host.example.test",
  "state_dir": "/var/lib/relical",
  "keys_dir": "/etc/relical/keys",
  "inventory_command": ["/usr/local/sbin/inventory", "--json"],
  "default_destination": "cloud",
  "destinations": {
    "cloud": {"repository": "rest:https://cloud.example.test:8000/host/{subscription}/", "env": {"RESTIC_REST_USERNAME": "host"}, "prune": "remote"},
    "sftp":  {"repository": "sftp:backup@box.example.test:/relical/{subscription}", "prune": "local"}
  }
}`

func write(t *testing.T, body string, mode os.FileMode) string {
	t.Helper()
	p := filepath.Join(t.TempDir(), "config.json")
	if err := os.WriteFile(p, []byte(body), mode); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(p, mode); err != nil {
		t.Fatal(err)
	}
	return p
}

func TestLoadAppliesDefaults(t *testing.T) {
	c, err := Load(write(t, validJSON, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if c.ResticBin != "restic" || c.DoveadmBin != "doveadm" || c.MysqldumpBin != "/usr/bin/mysqldump" {
		t.Errorf("binaries = %q, %q, %q", c.ResticBin, c.DoveadmBin, c.MysqldumpBin)
	}
	if c.Retention != (Retention{Daily: 14, Weekly: 8, Monthly: 12}) {
		t.Errorf("retention = %+v", c.Retention)
	}
	if strings.Join(c.Roots.Files, ",") != "/var/www/vhosts" || strings.Join(c.Roots.Mail, ",") != "/var/qmail/mailnames" {
		t.Errorf("roots = %+v", c.Roots)
	}
	if c.MailboxPattern != "/var/qmail/mailnames/{domain}/{mailbox}/Maildir" {
		t.Errorf("mailbox_pattern = %q", c.MailboxPattern)
	}
}

func TestLoadRefusesReadableByOthers(t *testing.T) {
	_, err := Load(write(t, validJSON, 0o640))
	if err == nil || !strings.Contains(err.Error(), "chmod 600") {
		t.Fatalf("err = %v", err)
	}
}

func TestLoadRefusesUnknownField(t *testing.T) {
	body := strings.Replace(validJSON, `"server_id"`, `"servr_id": "x", "server_id"`, 1)
	if _, err := Load(write(t, body, 0o600)); err == nil {
		t.Fatal("unknown field accepted")
	}
}

func TestLoadRefusesVersionOneFields(t *testing.T) {
	for _, f := range []string{`"domains": ["example.test"],`, `"domain_destinations": {},`} {
		body := strings.Replace(validJSON, `"server_id"`, f+` "server_id"`, 1)
		if _, err := Load(write(t, body, 0o600)); err == nil {
			t.Errorf("%s accepted", f)
		}
	}
}

func TestLoadRequiresVersion2(t *testing.T) {
	body := strings.Replace(validJSON, `"version": 2,`, ``, 1)
	if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), `"version": 2 is required`) {
		t.Errorf("missing version: %v", err)
	}
	body = strings.Replace(validJSON, `"version": 2,`, `"version": 3,`, 1)
	if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), "unsupported config version 3") {
		t.Errorf("version 3: %v", err)
	}
}

func TestConfigRefusesDomainPlaceholder(t *testing.T) {
	body := strings.Replace(validJSON, `/relical/{subscription}`, `/relical/{domain}`, 1)
	_, err := Load(write(t, body, 0o600))
	if err == nil || !strings.Contains(err.Error(), "replace {domain} with {subscription}") || !strings.Contains(err.Error(), "destination sftp") {
		t.Fatalf("err = %v", err)
	}
}

func TestLoadRejectsRepositoryWithoutSubscription(t *testing.T) {
	for _, repo := range []string{`/relical/all`, `/relical/{subscription}/{subscription}`} {
		body := strings.Replace(validJSON, `/relical/{subscription}`, repo, 1)
		if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), "{subscription} once") {
			t.Errorf("repository %s: %v", repo, err)
		}
	}
}

func TestConfigRefusesStaticAndCommand(t *testing.T) {
	both := strings.Replace(validJSON, `"default_destination"`, `"subscriptions": [], "default_destination"`, 1)
	if _, err := Load(write(t, both, 0o600)); err == nil || !strings.Contains(err.Error(), "not both") {
		t.Errorf("both: %v", err)
	}
	neither := strings.Replace(validJSON, `"inventory_command": ["/usr/local/sbin/inventory", "--json"],`, ``, 1)
	if _, err := Load(write(t, neither, 0o600)); err == nil || !strings.Contains(err.Error(), "give either") {
		t.Errorf("neither: %v", err)
	}
	null := strings.Replace(neither, `"default_destination"`, `"subscriptions": null, "default_destination"`, 1)
	if _, err := Load(write(t, null, 0o600)); err == nil {
		t.Error("subscriptions: null counted as a static inventory")
	}
	static := strings.Replace(neither, `"default_destination"`, `"subscriptions": [], "default_destination"`, 1)
	if _, err := Load(write(t, static, 0o600)); err != nil {
		t.Errorf("static only: %v", err)
	}
	relative := strings.Replace(validJSON, `"/usr/local/sbin/inventory"`, `"inventory"`, 1)
	if _, err := Load(write(t, relative, 0o600)); err == nil {
		t.Error("relative inventory_command accepted")
	}
}

func TestLoadRejectsBadRootsAndPattern(t *testing.T) {
	for _, extra := range []string{
		`"roots": {"files": ["/"]},`,
		`"roots": {"mail": ["var/qmail"]},`,
		`"roots": {"files": ["/var/www/../etc"]},`,
		`"mailbox_pattern": "/srv/mail/{domain}/{mailbox}/Maildir",`,
		`"mailbox_pattern": "/var/qmail/mailnames/../x/{domain}/{mailbox}",`,
		`"mailbox_pattern": "/var/qmail/mailnames/{domain}/Maildir",`,
		`"mysql": {"defaults_file": "mysql.cnf"},`,
		`"mysqldump_bin": "mysqldump",`,
		`"restic_bin": "bin/restic",`,
		`"doveadm_bin": "/usr/bin/../bin/doveadm",`,
	} {
		body := strings.Replace(validJSON, `"server_id"`, extra+` "server_id"`, 1)
		if _, err := Load(write(t, body, 0o600)); err == nil {
			t.Errorf("%s accepted", extra)
		}
	}
	ok := strings.Replace(validJSON, `"server_id"`, `"roots": {"mail": ["/srv/mail"]}, "mailbox_pattern": "/srv/mail/{domain}/{mailbox}/Maildir", "server_id"`, 1)
	if _, err := Load(write(t, ok, 0o600)); err != nil {
		t.Errorf("pattern under a custom mail root: %v", err)
	}
}

func TestSftpArgs(t *testing.T) {
	ok := strings.Replace(validJSON, `"prune": "local"}`, `"prune": "local", "sftp_args": "-p 23 -i /etc/relical/ssh/id_ed25519"}`, 1)
	c, err := Load(write(t, ok, 0o600))
	if err != nil || c.Destinations["sftp"].SftpArgs != "-p 23 -i /etc/relical/ssh/id_ed25519" {
		t.Fatalf("%v", err)
	}
	notSftp := strings.Replace(validJSON, `"prune": "remote"}`, `"prune": "remote", "sftp_args": "-p 23"}`, 1)
	if _, err := Load(write(t, notSftp, 0o600)); err == nil || !strings.Contains(err.Error(), "only for sftp:") {
		t.Errorf("sftp_args on a rest: repository: %v", err)
	}
	quote := strings.Replace(validJSON, `"prune": "local"}`, `"prune": "local", "sftp_args": "-o ProxyCommand=\"x y\""}`, 1)
	if _, err := Load(write(t, quote, 0o600)); err == nil || !strings.Contains(err.Error(), "must not contain \"") {
		t.Errorf("quote: %v", err)
	}
	comma := strings.Replace(validJSON, `"prune": "local"}`, `"prune": "local", "sftp_args": "-p 23 -o Ciphers=aes128-ctr,aes256-ctr"}`, 1)
	if _, err := Load(write(t, comma, 0o600)); err != nil {
		t.Errorf("comma refused (the runner quotes it): %v", err)
	}
	for args, bad := range map[string]bool{"-p 23": true, "-p23": true, "-o Port=23": true, "-oPort=23": true, "-i /k -o StrictHostKeyChecking=yes": false} {
		body := strings.Replace(validJSON, `"sftp:backup@box.example.test:/relical/{subscription}", "prune": "local"}`,
			`"sftp://backup@box.example.test:2222//relical/{subscription}", "prune": "local", "sftp_args": "`+args+`"}`, 1)
		_, err := Load(write(t, body, 0o600))
		if bad != (err != nil) || (bad && !strings.Contains(err.Error(), "has a port")) {
			t.Errorf("URL with port, sftp_args %q: %v", args, err)
		}
	}
	// Without a port in the URL, -p is how the port is given.
	noPort := strings.Replace(validJSON, `"sftp:backup@box.example.test:/relical/{subscription}", "prune": "local"}`,
		`"sftp://backup@box.example.test//relical/{subscription}", "prune": "local", "sftp_args": "-p 23"}`, 1)
	if _, err := Load(write(t, noPort, 0o600)); err != nil {
		t.Errorf("sftp:// without port: %v", err)
	}
	newline := strings.Replace(validJSON, `"prune": "local"}`, `"prune": "local", "sftp_args": "-p 23\n-o ProxyCommand=x"}`, 1)
	if _, err := Load(write(t, newline, 0o600)); err == nil || !strings.Contains(err.Error(), "one line") {
		t.Errorf("newline: %v", err)
	}
}

func TestSubscriptionIsAWholeComponent(t *testing.T) {
	for repo, ok := range map[string]bool{
		`/relical/b.{subscription}`: false,
		`/relical/{subscription}.d`: false,
		`/relical/{subscription}/`:  true,
		`/relical/{subscription}/x`: true,
		`/relical/x/{subscription}`: true,
		`relical-{subscription}`:    false,
	} {
		body := strings.Replace(validJSON, `/relical/{subscription}`, repo, 1)
		_, err := Load(write(t, body, 0o600))
		if ok != (err == nil) {
			t.Errorf("repository %s: %v", repo, err)
		}
	}
	body := strings.Replace(validJSON, `sftp:backup@box.example.test:/relical/{subscription}`, `sftp:backup@box.example.test:{subscription}`, 1)
	if _, err := Load(write(t, body, 0o600)); err != nil {
		t.Errorf("after a colon: %v", err)
	}
}

func TestLoadRejectsBadPrune(t *testing.T) {
	body := strings.Replace(validJSON, `"prune": "local"`, `"prune": "sometimes"`, 1)
	if _, err := Load(write(t, body, 0o600)); err == nil {
		t.Fatal("bad prune accepted")
	}
}

// A destination's env passes options to restic's backend (credentials,
// a CA file); it may not set what the core sets itself or what would
// filter snapshots by host.
func TestDestinationEnvRefusesTheCoreVariables(t *testing.T) {
	for _, k := range []string{"RESTIC_REPOSITORY", "RESTIC_REPOSITORY_FILE", "RESTIC_PASSWORD", "RESTIC_PASSWORD_FILE",
		"RESTIC_PASSWORD_COMMAND", "RESTIC_CACHE_DIR", "RESTIC_HOST", "TMPDIR", "PATH"} {
		body := strings.Replace(validJSON, `"env": {"RESTIC_REST_USERNAME": "host"}`, `"env": {"RESTIC_REST_USERNAME": "host", "`+k+`": "/srv/x"}`, 1)
		if body == validJSON {
			t.Fatal("the test config has no env to extend")
		}
		if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), k) {
			t.Errorf("env %s: %v", k, err)
		}
		if !ReservedEnv(k) {
			t.Errorf("ReservedEnv(%q) = false", k)
		}
	}
	for _, k := range []string{"RESTIC_REST_USERNAME", "RESTIC_CACERT", "AWS_ACCESS_KEY_ID", "RESTIC_PACK_SIZE"} {
		if ReservedEnv(k) {
			t.Errorf("ReservedEnv(%q) = true", k)
		}
	}
	if _, err := Load(write(t, validJSON, 0o600)); err != nil {
		t.Errorf("RESTIC_REST_USERNAME: %v", err)
	}
}

func TestDestinationFor(t *testing.T) {
	c, err := Load(write(t, validJSON, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	name, d, err := c.DestinationFor("", "example.test")
	if err != nil || name != "cloud" || d.Repository != "rest:https://cloud.example.test:8000/host/example.test/" || d.Prune != "remote" {
		t.Errorf("default: %s %+v %v", name, d, err)
	}
	name, d, _ = c.DestinationFor("sftp", "other.example.test")
	if name != "sftp" || d.Repository != "sftp:backup@box.example.test:/relical/other.example.test" {
		t.Errorf("override: %s %+v", name, d)
	}
	if _, d, err := c.DestinationFor("", ServerName); err != nil || d.Repository != "rest:https://cloud.example.test:8000/host/_server/" {
		t.Errorf("server: %+v %v", d, err)
	}
	if _, _, err := c.DestinationFor("", "../x"); err == nil {
		t.Error("invalid name accepted")
	}
	if _, _, err := c.DestinationFor("nope", "example.test"); err == nil {
		t.Error("undefined destination accepted")
	}
}

func TestExamplePackagingConfigLoads(t *testing.T) {
	b, err := os.ReadFile("../../../packaging/config.example.json")
	if err != nil {
		t.Fatal(err)
	}
	c, err := Load(write(t, string(b), 0o600))
	if err != nil {
		t.Fatalf("packaging/config.example.json does not load: %v", err)
	}
	if c.DefaultDestination != "storagebox" || !c.HasStaticInventory() || !c.HasServer() {
		t.Errorf("%+v", c)
	}
	// "archive" now names email archiving, so no example destination
	// carries that name, and the default one can hold archives: a copy of
	// the example archives without any destination named.
	if _, ok := c.Destinations["archive"]; ok {
		t.Error("the example still names a destination \"archive\"")
	}
	if _, ok := c.Destinations["restserver"]; !ok {
		t.Error("the example lacks the append-only rest-server destination \"restserver\"")
	}
	if name, _, err := c.ArchiveFor("", "a0123456789abcdef"); err != nil || name != "storagebox" {
		t.Errorf("the default destination cannot hold archives: %q %v", name, err)
	}
	// The Storage Box example bounds a connection that never answers and a
	// session that stalls, and never waits for a prompt.
	args := c.Destinations["storagebox"].SftpArgs
	for _, o := range []string{"-o ConnectTimeout=30", "-o ServerAliveInterval=30", "-o ServerAliveCountMax=4", "-o BatchMode=yes", "-o IdentitiesOnly=yes"} {
		if !strings.Contains(args, o) {
			t.Errorf("the storagebox sftp_args lack %s: %s", o, args)
		}
	}
	// Root's ssh configuration is never read: -F /dev/null comes first.
	if !strings.HasPrefix(args, "-F /dev/null ") {
		t.Errorf("the storagebox sftp_args do not start with -F /dev/null: %s", args)
	}
	if _, d, err := c.ArchiveFor("storagebox", "a0123456789abcdef"); err != nil || d.Repository != "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/a0123456789abcdef" {
		t.Errorf("the storagebox archive: %q %v", d.Repository, err)
	}
	if c.Archive != func() Archive { a := DefaultArchive(); a.StageDir = "/var/qmail/mailnames/.relical-archive"; return a }() {
		t.Errorf("the example takes the archive defaults: %+v", c.Archive)
	}
}

func TestRedactRepository(t *testing.T) {
	for in, want := range map[string]string{
		"rest:https://u:secret@h:8000/x/":  "rest:https://***@h:8000/x/",
		"s3:https://key:secret@s3.h/b/x":   "s3:https://***@s3.h/b/x",
		"rest:https://u:se%zzcret@h/x":     "rest:https://***@h/x",
		"rest:https://u:123#secret@h/x":    "rest:https://***@h/x",
		"rest:https://u:123/secret@h/x":    "rest:https://***@h/x",
		"rest:https://u:1?secret@h/x":      "rest:https://***@h/x",
		"rest:https://u:a@b@h/x":           "rest:https://***@h/x",
		"rest:https://secrettoken@h/x":     "rest:https://***@h/x",
		"rest:https://h/x":                 "rest:https://h/x",
		"sftp:u1@box.example:relical/x":    "sftp:u1@box.example:relical/x",
		"sftp://u:secret@box.example:23/x": "sftp://***@box.example:23/x",
		"/srv/restic/x":                    "/srv/restic/x",
	} {
		if got, ok := RedactRepository(in); got != want || !ok {
			t.Errorf("%s: %s %v, want %s", in, got, ok, want)
		}
	}
}

func TestMailFolderPrefix(t *testing.T) {
	for _, p := range []string{"", "INBOX.", "INBOX/", "Mail."} {
		body := strings.Replace(validJSON, `"version": 2,`, `"version": 2, "mail_folder_prefix": "`+p+`",`, 1)
		c, err := Load(write(t, body, 0o600))
		if err != nil || c.MailFolderPrefix != p {
			t.Errorf("%q: %v", p, err)
		}
	}
	for _, p := range []string{"INBOX", ".", "IN BOX.", "INBOX..", "../", "INBOX.\n"} {
		body := strings.Replace(validJSON, `"version": 2,`, `"version": 2, "mail_folder_prefix": `+strconvQuote(p)+`,`, 1)
		if _, err := Load(write(t, body, 0o600)); err == nil || !strings.Contains(err.Error(), "mail_folder_prefix") {
			t.Errorf("%q: err = %v", p, err)
		}
	}
}

func strconvQuote(s string) string { b, _ := json.Marshal(s); return string(b) }

// As root, config.json must be root's: its owner chooses the commands
// relical runs as root.
func TestLoadRefusesAConfigNotOwnedByRoot(t *testing.T) {
	b, err := os.ReadFile("../../../packaging/config.example.json")
	if err != nil {
		t.Fatal(err)
	}
	p := write(t, string(b), 0o600)
	old := asRoot
	asRoot = func() bool { return true }
	t.Cleanup(func() { asRoot = old })
	_, err = Load(p)
	if os.Getuid() != 0 && (err == nil || !strings.Contains(err.Error(), "is not owned by root")) {
		t.Fatalf("err = %v", err)
	}
	asRoot = func() bool { return false }
	if _, err := Load(p); err != nil {
		t.Fatal(err)
	}
}

// loadWith loads validJSON after mutate has changed its decoded form.
func loadWith(t *testing.T, mutate func(m map[string]any)) (*Config, error) {
	t.Helper()
	var m map[string]any
	if err := json.Unmarshal([]byte(validJSON), &m); err != nil {
		t.Fatal(err)
	}
	mutate(m)
	b, err := json.Marshal(m)
	if err != nil {
		t.Fatal(err)
	}
	return Load(write(t, string(b), 0o600))
}

func dest(m map[string]any, name string) map[string]any {
	return m["destinations"].(map[string]any)[name].(map[string]any)
}

const sftpArchive = "sftp:backup@box.example.test:/relical/_archive/{archive}"

func withSftpArchive(m map[string]any) { dest(m, "sftp")["archive_repository"] = sftpArchive }

func TestRetentionLast(t *testing.T) {
	for r, want := range map[string]bool{
		`{"daily": 14, "weekly": 8, "monthly": 12, "last": 0}`:       true,
		`{"daily": 0, "weekly": 0, "monthly": 0, "last": 1}`:         true,
		`{"daily": 0, "weekly": 0, "monthly": 0, "last": 10000}`:     true,
		`{"daily": 1, "weekly": 0, "monthly": 0, "last": 10001}`:     false,
		`{"daily": 1, "weekly": 0, "monthly": 0, "last": -1}`:        false,
		`{"daily": 0, "weekly": 0, "monthly": 0, "last": 0}`:         true, // all zero: the default applies
		`{"daily": 0, "weekly": 0, "monthly": -1, "last": 1}`:        false,
		`{"daily": 14, "weekly": 8, "monthly": 12, "lastly": 1}`:     false,
		`{"daily": 14, "weekly": 8, "monthly": 12}`:                  true,
		`{"daily": 0, "weekly": 0, "monthly": 0, "last": 3, "x": 1}`: false,
	} {
		body := strings.Replace(validJSON, `"server_id"`, `"retention": `+r+`, "server_id"`, 1)
		c, err := Load(write(t, body, 0o600))
		if want != (err == nil) {
			t.Errorf("retention %s: %v", r, err)
		}
		if err == nil && strings.Contains(r, `"last": 1}`) && c.Retention != (Retention{Last: 1}) {
			t.Errorf("retention %s read as %+v", r, c.Retention)
		}
	}
	if err := (Retention{Last: 2}).Validate(); err != nil {
		t.Errorf("only last: %v", err)
	}
	if err := (Retention{}).Validate(); err == nil {
		t.Error("an empty policy validates")
	}
	if err := (Retention{Daily: 1, Last: 10001}).Validate(); err == nil || !strings.Contains(err.Error(), "10000") {
		t.Errorf("last 10001: %v", err)
	}
}

func TestArchiveRepositoryRules(t *testing.T) {
	for archive, want := range map[string]string{
		sftpArchive: "",
		"sftp:backup@box.example.test:relical/_archive/{archive}":               "", // relative or absolute is the path, not the authority
		"sftp:backup@box.example.test:/relical/archive/{archive}":               "end in /_archive/{archive}",
		"sftp:backup@box.example.test:/relical/_archive/{archive}/":             "end in /_archive/{archive}",
		"sftp:backup@box.example.test:/relical/_archive/x{archive}":             "end in /_archive/{archive}",
		"sftp:backup@box.example.test:/relical/{archive}/_archive/{archive}":    "{archive} once",
		"sftp:backup@box.example.test:/relical/_archive":                        "{archive} once",
		"sftp:backup@box.example.test:/{subscription}/_archive/{archive}":       "{subscription}",
		"sftp:backup@box.example.test:/{domain}/_archive/{archive}":             "no other placeholder",
		"sftp:other@box.example.test:/relical/_archive/{archive}":               "same scheme and authority",
		"sftp:backup@box2.example.test:/relical/_archive/{archive}":             "same scheme and authority",
		"sftp://backup@box.example.test//relical/_archive/{archive}":            "", // the URL form of the same server
		"sftp://backup@box.example.test:23//relical/_archive/{archive}":         "same scheme and authority",
		"rest:https://box.example.test/relical/_archive/{archive}":              "same scheme and authority",
		"/srv/relical/_archive/{archive}":                                       "same scheme and authority",
		"sftp:backup@box.example.test:/_archive/{archive}":                      "",
		"sftp:backup@box.example.test:/relical/example.test/_archive/{archive}": "inside the backup repository",
		"sftp:backup@box.example.test:/relical/_server/x/_archive/{archive}":    "inside the backup repository",
		"sftp:backup@box.example.test:/relical/archives/_archive/{archive}":     "",
		// . and .. would let a base walk into a backup repository past the
		// component comparison; an empty component is refused with them.
		"sftp:backup@box.example.test:/relical/../relical/example.test/_archive/{archive}": "path component",
		"sftp:backup@box.example.test:/relical/./example.test/_archive/{archive}":          "path component",
		"sftp:backup@box.example.test:/relical//example.test/_archive/{archive}":           "path component",
		"sftp:backup@box.example.test:/../_archive/{archive}":                              "path component",
		"sftp:backup@box.example.test:./_archive/{archive}":                                "path component",
		"sftp:backup@box.example.test:/relical/.hidden/_archive/{archive}":                 "",
		// The sftp rules apply to the archive repository's path too.
		"sftp:backup@box.example.test:/relical/a b/_archive/{archive}":   "whitespace",
		"sftp:backup@box.example.test:/relical/a%20/_archive/{archive}":  "whitespace",
		"sftp:backup@box.example.test:/relical/a\x01/_archive/{archive}": "control characters",
		"sftp:backup@box.example.test:/relical/a\t/_archive/{archive}":   "whitespace",
		"sftp:backup@box.example.test:/relical/a@b/_archive/{archive}":   "@ beyond",
	} {
		c, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["archive_repository"] = archive })
		switch {
		case want == "" && err != nil:
			t.Errorf("%s refused: %v", archive, err)
		case want != "" && (err == nil || !strings.Contains(err.Error(), want)):
			t.Errorf("%s: err = %v, want one saying %q", archive, err, want)
		case want == "" && c.Destinations["sftp"].ArchiveRepository != archive:
			t.Errorf("%s read as %q", archive, c.Destinations["sftp"].ArchiveRepository)
		}
	}
	// A local path has an empty authority on both sides; its base must not
	// be empty.
	for archive, want := range map[string]string{
		"/srv/archive/_archive/{archive}":                 "",
		"/_archive/{archive}":                             "base",
		"/srv/restic/x.test/_archive/{archive}":           "inside the backup repository",
		"/srv/restic/../restic/x.test/_archive/{archive}": "path component",
		"/srv/./restic/x.test/_archive/{archive}":         "path component",
		"//srv/archive/_archive/{archive}":                "",
	} {
		_, err := loadWith(t, func(m map[string]any) {
			dest(m, "sftp")["repository"] = "/srv/restic/{subscription}"
			dest(m, "sftp")["archive_repository"] = archive
		})
		if want == "" && err != nil || want != "" && (err == nil || !strings.Contains(err.Error(), want)) {
			t.Errorf("local %s: %v", archive, err)
		}
	}
	// A rest server: the user information is part of the authority.
	_, err := loadWith(t, func(m map[string]any) {
		dest(m, "cloud")["archive_repository"] = "rest:https://cloud.example.test:8000/host/_archive/{archive}"
	})
	if err != nil {
		t.Errorf("rest archive: %v", err)
	}
	_, err = loadWith(t, func(m map[string]any) {
		dest(m, "cloud")["archive_repository"] = "rest:https://cloud.example.test:8001/host/_archive/{archive}"
	})
	if err == nil || !strings.Contains(err.Error(), "same scheme and authority") {
		t.Errorf("rest archive on another port: %v", err)
	}
}

// No expansion of repository can ever be an archive repository, its base
// or its escrow: those names are reserved as path components.
func TestRepositoryRefusesTheReservedComponents(t *testing.T) {
	for _, repo := range []string{
		"sftp:backup@box.example.test:/relical/{subscription}/_archive/a0123456789abcdef",
		"sftp:backup@box.example.test:/relical/_archive/{subscription}",
		"sftp:backup@box.example.test:/_escrow/{subscription}",
	} {
		_, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = repo })
		if err == nil || !strings.Contains(err.Error(), "reserved") {
			t.Errorf("%s: %v", repo, err)
		}
	}
	_, err := loadWith(t, func(m map[string]any) {
		dest(m, "sftp")["repository"] = "sftp:backup@box.example.test:/relical/{subscription}/_archived"
	})
	if err != nil {
		t.Errorf("a component that only starts with _archive: %v", err)
	}
}

// A repository with a ., .. or empty path component would put its
// expansions where the component comparison of the archive base does not
// look.
func TestRepositoryRefusesDotAndEmptyComponents(t *testing.T) {
	for repo, want := range map[string]bool{
		"sftp:backup@box.example.test:/relical/../x/{subscription}":   false,
		"sftp:backup@box.example.test:/relical/./{subscription}":      false,
		"sftp:backup@box.example.test:/relical//{subscription}":       false,
		"sftp:backup@box.example.test:../{subscription}":              false,
		"sftp:backup@box.example.test:/relical/{subscription}/..":     false,
		"/srv/../srv/{subscription}":                                  false,
		"local:/srv/./{subscription}":                                 false,
		"sftp://backup@box.example.test//relical/{subscription}":      true, // the URL form of an absolute path
		"sftp://backup@box.example.test/relical/{subscription}":       true,
		"sftp:backup@box.example.test:relical/{subscription}":         true,
		"sftp:backup@box.example.test:/relical/{subscription}/":       true, // one trailing /
		"sftp:backup@box.example.test:/relical/.x/{subscription}":     true,
		"sftp:backup@box.example.test:/relical/x../{subscription}":    true,
		"rest:https://cloud.example.test:8000/host/../{subscription}": false,
	} {
		_, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = repo })
		switch {
		case want && err != nil:
			t.Errorf("%s refused: %v", repo, err)
		case !want && (err == nil || !strings.Contains(err.Error(), "path component")):
			t.Errorf("%s: err = %v, want one naming the path component", repo, err)
		}
	}
}

// An archive base must not lie inside the backup repository of any
// destination on the same server, not only its own.
func TestArchiveBaseOutsideEveryRepositoryOnTheServer(t *testing.T) {
	for archive, want := range map[string]string{
		"sftp:backup@box.example.test:/relical/example.test/_archive/{archive}":   "inside the backup repository",
		"sftp://backup@box.example.test//relical/example.test/_archive/{archive}": "inside the backup repository",
		"sftp:backup@box.example.test:/other/example.test/_archive/{archive}":     "inside the backup repository",
		"sftp:backup@box.example.test:/relical/_archive/{archive}":                "",
		"sftp:backup@box.example.test:/archives/_archive/{archive}":               "",
	} {
		_, err := loadWith(t, func(m map[string]any) {
			m["destinations"].(map[string]any)["other"] = map[string]any{
				"repository":         "sftp:backup@box.example.test:/other/{subscription}",
				"archive_repository": archive,
				"prune":              "local",
			}
		})
		switch {
		case want == "" && err != nil:
			t.Errorf("%s refused: %v", archive, err)
		case want != "" && (err == nil || !strings.Contains(err.Error(), want)):
			t.Errorf("%s: err = %v, want one saying %q", archive, err, want)
		}
	}
	// Another server's repositories do not matter: a base at the same path
	// on a different host or user is apart from them.
	for _, repo := range []string{
		"sftp:backup@box2.example.test:/other/{subscription}",
		"sftp:other@box.example.test:/other/{subscription}",
	} {
		_, err := loadWith(t, func(m map[string]any) {
			at := strings.TrimSuffix(strings.TrimPrefix(repo, "sftp:"), ":/other/{subscription}")
			m["destinations"].(map[string]any)["other"] = map[string]any{
				"repository":         repo,
				"archive_repository": "sftp:" + at + ":/relical/example.test/_archive/{archive}",
				"prune":              "local",
			}
		})
		if err != nil {
			t.Errorf("a base beside another server's repository (%s): %v", repo, err)
		}
	}
}

func TestBase(t *testing.T) {
	c, err := loadWith(t, func(m map[string]any) {
		// {subscription} in a middle component: the base comes from
		// archive_repository alone.
		dest(m, "sftp")["repository"] = "sftp:backup@box.example.test:/relical/{subscription}/restic"
		withSftpArchive(m)
		m["default_destination"] = "sftp"
	})
	if err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"sftp", ""} {
		if b, err := c.Base(name); err != nil || b != "sftp:backup@box.example.test:/relical" {
			t.Errorf("Base(%q) = %q, %v", name, b, err)
		}
	}
	if _, err := c.Base("cloud"); err == nil || !strings.Contains(err.Error(), "no archive_repository") {
		t.Errorf("a destination without archive_repository: %v", err)
	}
	if _, err := c.Base("nope"); err == nil || !strings.Contains(err.Error(), "not defined") {
		t.Errorf("an undefined destination: %v", err)
	}
	c2, err := Load(write(t, mustReadExample(t), 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if b, err := c2.Base(""); err != nil || b != "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical" {
		t.Errorf("example Base = %q, %v", b, err)
	}
}

func TestArchiveFor(t *testing.T) {
	c, err := loadWith(t, withSftpArchive)
	if err != nil {
		t.Fatal(err)
	}
	name, d, err := c.ArchiveFor("sftp", "a0123456789abcdef")
	if err != nil || name != "sftp" || d.Repository != "sftp:backup@box.example.test:/relical/_archive/a0123456789abcdef" || d.Prune != "local" {
		t.Errorf("ArchiveFor: %s %+v %v", name, d, err)
	}
	if _, _, err := c.ArchiveFor("", "a0123456789abcdef"); err == nil || !strings.Contains(err.Error(), "no archive_repository") {
		t.Errorf("default destination without archive_repository: %v", err)
	}
	if _, _, err := c.ArchiveFor("nope", "a0123456789abcdef"); err == nil {
		t.Error("undefined destination accepted")
	}
	for _, aid := range []string{"", "a0123456789abcde", "a0123456789abcdef0", "A0123456789abcdef", "a0123456789ABCDEF", "b0123456789abcdef",
		"-0123456789abcdef", "a0123456789abcde/", "../../../../../x", "example.test", "_server", "a0123456789abcdeg"} {
		if ValidArchiveID(aid) {
			t.Errorf("ValidArchiveID(%q) = true", aid)
		}
		if _, _, err := c.ArchiveFor("sftp", aid); err == nil {
			t.Errorf("ArchiveFor(%q) accepted", aid)
		}
	}
	if !ValidArchiveID("a0123456789abcdef") {
		t.Error("ValidArchiveID refuses a valid id")
	}
	// The archive id is its own validator: subscription names are not
	// widened to take it.
	if ValidRepoName("a0123456789abcdef") {
		t.Error("ValidRepoName accepts an archive id")
	}
	if _, _, err := c.DestinationFor("sftp", "a0123456789abcdef"); err == nil {
		t.Error("DestinationFor accepts an archive id as a subscription")
	}
}

func TestSftpHostAndUser(t *testing.T) {
	repo := func(user, host string) string {
		if user == "" {
			return "sftp:" + host + ":/relical/{subscription}"
		}
		return "sftp:" + user + "@" + host + ":/relical/{subscription}"
	}
	for _, host := range []string{"-oProxyCommand=x", "-Fx", "a@b", "h%x", "box.example.test.", "box-.example.test", "-box.example.test",
		"Box.example.test", "box..example.test", ".box", "box example", "box\texample", "[::1]", "box_1.example.test", ""} {
		if ValidSftpHost(host) {
			t.Errorf("ValidSftpHost(%q) = true", host)
		}
		for _, field := range []string{"repository", "archive_repository"} {
			_, err := loadWith(t, func(m map[string]any) {
				withSftpArchive(m)
				r := repo("backup", host)
				if field == "archive_repository" {
					r = strings.Replace(sftpArchive, "box.example.test", host, 1)
				}
				dest(m, "sftp")[field] = r
			})
			if err == nil {
				t.Errorf("%s with host %q accepted", field, host)
			}
		}
	}
	for _, host := range []string{"box.example.test", "u000000-sub1.your-storagebox.example", "localhost", "192.0.2.10", "1-2.example.test", "a"} {
		if !ValidSftpHost(host) {
			t.Errorf("ValidSftpHost(%q) = false", host)
		}
		if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = repo("backup", host) }); err != nil {
			t.Errorf("host %q: %v", host, err)
		}
	}
	for _, user := range []string{"-oProxyCommand=x", "Backup", "a%b", "a b", ".u", "-u", "u:x", strings.Repeat("u", 65)} {
		if ValidSftpUser(user) {
			t.Errorf("ValidSftpUser(%q) = true", user)
		}
		if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = repo(user, "box.example.test") }); err == nil {
			t.Errorf("user %q accepted", user)
		}
	}
	for _, user := range []string{"backup", "u000000-sub1", "_svc", "john.smith", strings.Repeat("u", 64)} {
		if !ValidSftpUser(user) {
			t.Errorf("ValidSftpUser(%q) = false", user)
		}
		if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = repo(user, "box.example.test") }); err != nil {
			t.Errorf("user %q: %v", user, err)
		}
	}
	// No @, %, whitespace or control character anywhere else.
	for _, r := range []string{
		"sftp:backup@box.example.test:/relical/a@b/{subscription}",
		"sftp:backup@box.example.test:/relical/a%20b/{subscription}",
		"sftp:backup@box.example.test:/relical/a b/{subscription}",
		"sftp:backup@box.example.test:/relical/a\x7fb/{subscription}",
		"sftp:backup@box.example.test",
		"sftp://backup@box.example.test:0//relical/{subscription}",
		"sftp://backup@box.example.test:65536//relical/{subscription}",
		"sftp://backup@box.example.test:2x//relical/{subscription}",
		"sftp://backup@-oProxyCommand=x//relical/{subscription}",
		"sftp://-oProxyCommand=x@box.example.test//relical/{subscription}",
	} {
		if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = r }); err == nil {
			t.Errorf("%q accepted", r)
		}
	}
	for _, r := range []string{
		"sftp:box.example.test:/relical/{subscription}",
		"sftp://backup@box.example.test:2222//relical/{subscription}",
		"sftp://box.example.test//relical/{subscription}",
	} {
		if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["repository"] = r }); err != nil {
			t.Errorf("%q: %v", r, err)
		}
	}
}

func TestOwner(t *testing.T) {
	c, err := Load(write(t, validJSON, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	for name, d := range c.Destinations {
		if d.Owner != "provider" {
			t.Errorf("destination %s: owner %q, want the default provider", name, d.Owner)
		}
	}
	if _, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["owner"] = "provider" }); err != nil {
		t.Errorf("provider: %v", err)
	}
	for _, o := range []string{"client", "Provider", "x"} {
		_, err := loadWith(t, func(m map[string]any) { dest(m, "sftp")["owner"] = o })
		if err == nil || !strings.Contains(err.Error(), "owner") {
			t.Errorf("owner %q: %v", o, err)
		}
	}
}

func TestArchiveDefaults(t *testing.T) {
	c, err := Load(write(t, validJSON, 0o600))
	if err != nil {
		t.Fatal(err)
	}
	want := Archive{
		StageDir:               "/var/qmail/mailnames/.relical-archive",
		BatchMaxBytes:          8589934592,
		BatchMaxContents:       50000,
		RunBudgetBytes:         34359738368,
		MaxRunHours:            20,
		HoldDays:               365,
		AutoPurge:              false,
		CheckParts:             12,
		CheckpointEveryBatches: 20,
		ExpungeBatch:           500,
		RemovalCapMessages:     5000,
		RemovalCapPercent:      10,
		RemovalGraceHours:      24,
		MaxClockSkewSeconds:    3600,
		DoveadmTimeoutSeconds:  600,
	}
	if c.Archive != want {
		t.Errorf("archive defaults = %+v", c.Archive)
	}
	if len(c.Escrow.Recipients) != 0 || c.Escrow.Destination != "" || c.Escrow.KeepDaily != 30 || c.Escrow.KeepMonthly != 12 {
		t.Errorf("escrow defaults = %+v", c.Escrow)
	}
	// The stage follows a custom mail root.
	body := strings.Replace(validJSON, `"server_id"`, `"roots": {"mail": ["/srv/mail"]}, "mailbox_pattern": "/srv/mail/{domain}/{mailbox}/Maildir", "server_id"`, 1)
	if c, err := Load(write(t, body, 0o600)); err != nil || c.Archive.StageDir != "/srv/mail/.relical-archive" {
		t.Errorf("stage under a custom mail root: %q %v", c.Archive.StageDir, err)
	}
	// A key left out of a given block keeps its default; a null block is
	// an absent one.
	c, err = loadWith(t, func(m map[string]any) {
		m["archive"] = map[string]any{"hold_days": 90, "auto_purge": true}
		m["escrow"] = map[string]any{"keep_monthly": 0}
	})
	if err != nil {
		t.Fatal(err)
	}
	want.HoldDays, want.AutoPurge = 90, true
	if c.Archive != want || c.Escrow.KeepMonthly != 0 || c.Escrow.KeepDaily != 30 {
		t.Errorf("partial blocks: %+v %+v", c.Archive, c.Escrow)
	}
	c, err = loadWith(t, func(m map[string]any) { m["archive"] = nil; m["escrow"] = nil })
	if err != nil || c.Archive.HoldDays != 365 || c.Escrow.KeepDaily != 30 {
		t.Errorf("null blocks: %+v %+v %v", c.Archive, c.Escrow, err)
	}
	// An explicit zero is not a default: it is refused.
	if _, err := loadWith(t, func(m map[string]any) { m["archive"] = map[string]any{"removal_cap_messages": 0} }); err == nil {
		t.Error("removal_cap_messages 0 accepted")
	}
	for _, block := range []string{"archive", "escrow"} {
		if _, err := loadWith(t, func(m map[string]any) { m[block] = map[string]any{"unknown": 1} }); err == nil || !strings.Contains(err.Error(), "unknown field") {
			t.Errorf("%s with an unknown key: %v", block, err)
		}
	}
}

func TestArchiveRanges(t *testing.T) {
	const gib = 1 << 30
	for key, r := range map[string][2]int64{
		"batch_max_bytes":          {256 << 20, 64 * gib},
		"batch_max_contents":       {1000, 200000},
		"max_run_hours":            {1, 23},
		"hold_days":                {30, 3650},
		"check_parts":              {1, 52},
		"checkpoint_every_batches": {1, 1000},
		"expunge_batch":            {1, 2000},
		"removal_cap_messages":     {1, 1000000},
		"removal_cap_percent":      {1, 100},
		"removal_grace_hours":      {1, 720},
		"max_clock_skew_seconds":   {60, 86400},
		"doveadm_timeout_seconds":  {300, 3600},
	} {
		for v, want := range map[int64]bool{r[0] - 1: false, r[0]: true, r[1]: true, r[1] + 1: false} {
			_, err := loadWith(t, func(m map[string]any) {
				a := map[string]any{key: v}
				if key == "batch_max_bytes" {
					a["run_budget_bytes"] = 64 * gib * 2
				}
				m["archive"] = a
			})
			if want != (err == nil) || (!want && !strings.Contains(err.Error(), key)) {
				t.Errorf("archive.%s %d: %v", key, v, err)
			}
		}
	}
	_, err := loadWith(t, func(m map[string]any) {
		m["archive"] = map[string]any{"batch_max_bytes": gib, "run_budget_bytes": gib - 1}
	})
	if err == nil || !strings.Contains(err.Error(), "run_budget_bytes") {
		t.Errorf("run budget below one batch: %v", err)
	}
	if _, err := loadWith(t, func(m map[string]any) {
		m["archive"] = map[string]any{"batch_max_bytes": gib, "run_budget_bytes": gib}
	}); err != nil {
		t.Errorf("run budget of one batch: %v", err)
	}
}

func TestStageDir(t *testing.T) {
	for dir, want := range map[string]bool{
		"/var/qmail/mailnames/.relical-archive":            true,
		"/var/qmail/mailnames/.x":                          true,
		"/var/qmail/mailnames/." + strings.Repeat("a", 32): true,
		"/var/qmail/mailnames/." + strings.Repeat("a", 33): false,
		"/var/qmail/mailnames/relical-archive":             false,
		"/var/qmail/mailnames/.Relical":                    false,
		"/var/qmail/mailnames/.relical_archive":            false,
		"/var/qmail/mailnames/.":                           false,
		"/var/qmail/mailnames/..":                          false,
		"/var/qmail/mailnames/example.test/.stage":         false,
		"/var/qmail/.relical-archive":                      false,
		"/tmp/.relical-archive":                            false,
		"var/qmail/mailnames/.relical-archive":             false,
		"/var/qmail/mailnames/.relical-archive/":           false,
		"/var/qmail/mailnames/x/../.relical":               false,
	} {
		_, err := loadWith(t, func(m map[string]any) { m["archive"] = map[string]any{"stage_dir": dir} })
		if want != (err == nil) || (!want && !strings.Contains(err.Error(), "stage_dir")) {
			t.Errorf("stage_dir %q: %v", dir, err)
		}
	}
}

const (
	recipient1 = "age1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqs3290gq"
	recipient2 = "age1g7apd8qgl6d74hu449egryzhlexa042ru6pk3agas24kvz24epjq8tk7kj"
)

func TestEscrow(t *testing.T) {
	escrow := func(e map[string]any) func(m map[string]any) {
		return func(m map[string]any) {
			withSftpArchive(m)
			m["default_destination"] = "sftp"
			m["escrow"] = e
		}
	}
	c, err := loadWith(t, escrow(map[string]any{"recipients": []string{recipient1, recipient2}, "destination": "sftp", "keep_daily": 365, "keep_monthly": 120}))
	if err != nil || len(c.Escrow.Recipients) != 2 || c.Escrow.Destination != "sftp" {
		t.Fatalf("%+v %v", c.Escrow, err)
	}
	eleven := make([]string, 11)
	for i := range eleven {
		eleven[i] = recipient1
	}
	for what, e := range map[string]map[string]any{
		"recipients":    {"recipients": []string{recipient1, "age1notarecipient"}},
		"recipients ":   {"recipients": []string{"AGE-SECRET-KEY-1QQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQ"}},
		"recipients  ":  {"recipients": []string{"ssh-ed25519 AAAA"}},
		"at most 10":    {"recipients": eleven},
		"destination":   {"destination": "nope"},
		"keep_daily":    {"keep_daily": 0},
		"keep_daily ":   {"keep_daily": 366},
		"keep_monthly":  {"keep_monthly": 121},
		"keep_monthly ": {"keep_monthly": -1},
	} {
		_, err := loadWith(t, escrow(e))
		if err == nil || !strings.Contains(err.Error(), strings.TrimSpace(what)) {
			t.Errorf("escrow %v: %v", e, err)
		}
	}
	// Escrow is written below the destination's base, so the destination
	// that receives it needs an archive_repository.
	_, err = loadWith(t, escrow(map[string]any{"recipients": []string{recipient1}, "destination": "cloud"}))
	if err == nil || !strings.Contains(err.Error(), "no archive_repository") {
		t.Errorf("escrow to a destination without a base: %v", err)
	}
	_, err = loadWith(t, func(m map[string]any) { m["escrow"] = map[string]any{"recipients": []string{recipient1}} })
	if err == nil || !strings.Contains(err.Error(), "no archive_repository") {
		t.Errorf("escrow to a default destination without a base: %v", err)
	}
	// Without recipients nothing is escrowed, so no base is needed.
	if _, err := loadWith(t, func(m map[string]any) { m["escrow"] = map[string]any{"destination": "cloud"} }); err != nil {
		t.Errorf("no recipients: %v", err)
	}
}

func mustReadExample(t *testing.T) string {
	t.Helper()
	b, err := os.ReadFile("../../../packaging/config.example.json")
	if err != nil {
		t.Fatal(err)
	}
	return string(b)
}

// The contract's rendered config loads with every 0.3.0 key.
func TestContractConfigFixtureLoads(t *testing.T) {
	b, err := os.ReadFile("../../../panels/plesk/tests/fixtures/contract/config.json")
	if err != nil {
		t.Fatal(err)
	}
	c, err := Load(write(t, string(b), 0o600))
	if err != nil {
		t.Fatal(err)
	}
	if c.Retention != (Retention{Daily: 14, Weekly: 8, Monthly: 12, Last: 0}) || c.Archive.HoldDays != 365 || len(c.Escrow.Recipients) != 2 {
		t.Errorf("%+v %+v %+v", c.Retention, c.Archive, c.Escrow)
	}
	d := c.Destinations["storagebox"]
	if d.Owner != "provider" || !strings.HasPrefix(d.SftpArgs, "-F /dev/null ") {
		t.Errorf("%+v", d)
	}
	if b, err := c.Base(""); err != nil || b != "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical" {
		t.Errorf("Base = %q, %v", b, err)
	}
}
