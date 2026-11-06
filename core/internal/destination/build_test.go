package destination

import (
	"reflect"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
)

// The Storage Box destination as the extension renders it (4.1).
var storageBox = config.Destination{
	Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
	ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
	Env:               map[string]string{},
	SftpArgs:          "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
	Prune:             "local",
	Owner:             config.OwnerProvider,
}

const aid = "a0123456789abcdef"

// storageBoxArgs is the sftp -b - argv of the Storage Box transport.
var storageBoxArgs = []string{
	"-F", "/dev/null", "-b", "-", "-P", "23",
	"-i", "/etc/relical/ssh/id_ed25519",
	"-o", "IdentitiesOnly=yes",
	"-o", "UserKnownHostsFile=/etc/relical/ssh/known_hosts",
	"-o", "StrictHostKeyChecking=yes",
	"-o", "BatchMode=yes",
	"-o", "ConnectTimeout=30",
	"-o", "ServerAliveInterval=30",
	"-o", "ServerAliveCountMax=4",
	"u000000-sub1@u000000-sub1.your-storagebox.example",
}

type golden struct {
	repository, base, sftpArgs string
	env                        map[string]string
	kind                       string
	args                       []string
	tbase, dir                 string
	transportErr               string // a substring of Ready's error, "" for ready
}

func check(t *testing.T, got Target, want golden) {
	t.Helper()
	if got.Repository != want.repository {
		t.Errorf("Repository = %q, want %q", got.Repository, want.repository)
	}
	if got.Base != want.base {
		t.Errorf("Base = %q, want %q", got.Base, want.base)
	}
	if got.SftpArgs != want.sftpArgs {
		t.Errorf("SftpArgs = %q, want %q", got.SftpArgs, want.sftpArgs)
	}
	if len(got.Options) != 0 {
		t.Errorf("Options = %q, want none (sftp and local paths take no restic -o option beyond sftp.args)", got.Options)
	}
	wantEnv := want.env
	if wantEnv == nil {
		wantEnv = map[string]string{}
	}
	if !reflect.DeepEqual(got.Env, wantEnv) {
		t.Errorf("Env = %v, want %v", got.Env, wantEnv)
	}
	if got.Guarded {
		t.Error("Guarded = true for a provider destination")
	}
	if got.Owner != config.OwnerProvider {
		t.Errorf("Owner = %q, want provider", got.Owner)
	}
	tr := got.Transport
	if tr.Kind != want.kind {
		t.Errorf("Transport.Kind = %q, want %q", tr.Kind, want.kind)
	}
	if !reflect.DeepEqual(tr.Args, want.args) {
		t.Errorf("Transport.Args =\n  %q\nwant\n  %q", tr.Args, want.args)
	}
	if tr.Base != want.tbase {
		t.Errorf("Transport.Base = %q, want %q", tr.Base, want.tbase)
	}
	if tr.Dir != want.dir {
		t.Errorf("Transport.Dir = %q, want %q", tr.Dir, want.dir)
	}
	err := tr.Ready()
	switch {
	case want.transportErr == "" && err != nil:
		t.Errorf("Transport.Ready() = %v, want ready", err)
	case want.transportErr != "" && (err == nil || !strings.Contains(err.Error(), want.transportErr)):
		t.Errorf("Transport.Ready() = %v, want an error containing %q", err, want.transportErr)
	}
}

func TestBuildSFTPGoldens(t *testing.T) {
	cases := []struct {
		role Role
		name string
		want golden
	}{
		{RoleBackup, "example.test", golden{
			repository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/example.test",
			base:       "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical",
			sftpArgs:   storageBox.SftpArgs,
			kind:       TransportSFTP, args: storageBoxArgs, tbase: "relical",
		}},
		{RoleBackup, config.ServerName, golden{
			repository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_server",
			base:       "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical",
			sftpArgs:   storageBox.SftpArgs,
			kind:       TransportSFTP, args: storageBoxArgs, tbase: "relical",
		}},
		{RoleArchive, aid, golden{
			repository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/" + aid,
			base:       "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical",
			sftpArgs:   storageBox.SftpArgs,
			kind:       TransportSFTP, args: storageBoxArgs, tbase: "relical", dir: "relical/_archive/" + aid,
		}},
		{RoleEscrow, "host.example.test", golden{
			repository: "",
			base:       "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical",
			sftpArgs:   storageBox.SftpArgs,
			kind:       TransportSFTP, args: storageBoxArgs, tbase: "relical", dir: "relical/_escrow/host.example.test",
		}},
	}
	for _, c := range cases {
		t.Run(string(c.role)+"/"+c.name, func(t *testing.T) {
			got, err := Build(storageBox, c.role, c.name)
			if err != nil {
				t.Fatal(err)
			}
			check(t, got, c.want)
		})
	}
}

func TestBuildLocalGoldens(t *testing.T) {
	for _, prefix := range []string{"", "local:"} {
		d := config.Destination{
			Repository:        prefix + "/srv/relical/{subscription}",
			ArchiveRepository: prefix + "/srv/relical/_archive/{archive}",
			Env:               map[string]string{"TZ": "UTC"},
			Prune:             "local",
		}
		cases := []struct {
			role Role
			name string
			want golden
		}{
			{RoleBackup, "example.test", golden{
				repository: prefix + "/srv/relical/example.test", base: prefix + "/srv/relical",
				env: map[string]string{"TZ": "UTC"}, kind: TransportLocal, tbase: "/srv/relical",
			}},
			{RoleArchive, aid, golden{
				repository: prefix + "/srv/relical/_archive/" + aid, base: prefix + "/srv/relical",
				env: map[string]string{"TZ": "UTC"}, kind: TransportLocal, tbase: "/srv/relical", dir: "/srv/relical/_archive/" + aid,
			}},
			{RoleEscrow, "host.example.test", golden{
				base: prefix + "/srv/relical",
				env:  map[string]string{"TZ": "UTC"}, kind: TransportLocal, tbase: "/srv/relical", dir: "/srv/relical/_escrow/host.example.test",
			}},
		}
		for _, c := range cases {
			t.Run(prefix+string(c.role), func(t *testing.T) {
				got, err := Build(d, c.role, c.name)
				if err != nil {
					t.Fatal(err)
				}
				check(t, got, c.want)
			})
		}
	}
}

func TestBuildSFTPURLForm(t *testing.T) {
	d := config.Destination{
		Repository:        "sftp://backup@box.example.test:2222/relical/{subscription}",
		ArchiveRepository: "sftp://backup@box.example.test:2222//srv/relical/_archive/{archive}",
		SftpArgs:          "-i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		Prune:             "local",
	}
	got, err := Build(d, RoleArchive, aid)
	if err != nil {
		t.Fatal(err)
	}
	check(t, got, golden{
		repository: "sftp://backup@box.example.test:2222//srv/relical/_archive/" + aid,
		base:       "sftp://backup@box.example.test:2222//srv/relical",
		sftpArgs:   "-F /dev/null -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		kind:       TransportSFTP,
		args: []string{
			"-F", "/dev/null", "-b", "-", "-P", "2222",
			"-i", "/etc/relical/ssh/id_ed25519",
			"-o", "IdentitiesOnly=yes",
			"-o", "UserKnownHostsFile=/etc/relical/ssh/known_hosts",
			"-o", "StrictHostKeyChecking=yes",
			"-o", "BatchMode=yes",
			"-o", "ConnectTimeout=30",
			"-o", "ServerAliveInterval=30",
			"-o", "ServerAliveCountMax=4",
			"backup@box.example.test",
		},
		tbase: "/srv/relical",
		dir:   "/srv/relical/_archive/" + aid,
	})
}

// The 0.2.x extension renders sftp_args without -F /dev/null (and with
// options only in the separate forms): Build prepends it, and the
// transport still finds the port, key and known hosts.
func TestBuildPrependsNoConfigToHandWrittenArgs(t *testing.T) {
	for _, args := range []string{
		"-p 23 -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
		"-p23 -i/etc/relical/ssh/id_ed25519 -oUserKnownHostsFile=/etc/relical/ssh/known_hosts",
		"-o Port=23 -o IdentityFile=/etc/relical/ssh/id_ed25519   -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
	} {
		d := storageBox
		d.SftpArgs = args
		got, err := Build(d, RoleArchive, aid)
		if err != nil {
			t.Fatalf("%q: %v", args, err)
		}
		if want := "-F /dev/null " + strings.Join(strings.Fields(args), " "); got.SftpArgs != want {
			t.Errorf("%q: SftpArgs = %q, want %q", args, got.SftpArgs, want)
		}
		if !reflect.DeepEqual(got.Transport.Args, storageBoxArgs) {
			t.Errorf("%q: Transport.Args = %q, want %q", args, got.Transport.Args, storageBoxArgs)
		}
	}
}

func TestBuildKeepsALeadingNoConfigOnce(t *testing.T) {
	for _, args := range []string{"-F /dev/null -p 23", "-F/dev/null -p 23", "  -F   /dev/null   -p 23 "} {
		d := storageBox
		d.SftpArgs = args
		got, err := Build(d, RoleBackup, "example.test")
		if err != nil {
			t.Fatalf("%q: %v", args, err)
		}
		if got.SftpArgs != "-F /dev/null -p 23" {
			t.Errorf("%q: SftpArgs = %q, want %q", args, got.SftpArgs, "-F /dev/null -p 23")
		}
	}
}

func TestBuildEmptySftpArgsGainNoConfig(t *testing.T) {
	d := storageBox
	d.SftpArgs = ""
	got, err := Build(d, RoleBackup, "example.test")
	if err != nil {
		t.Fatal(err)
	}
	if got.SftpArgs != "-F /dev/null" {
		t.Errorf("SftpArgs = %q, want -F /dev/null", got.SftpArgs)
	}
	// Without -i and known hosts, the transport cannot be built from fixed
	// parts, but the backup target still is.
	if err := got.Transport.Ready(); err == nil || !strings.Contains(err.Error(), "-i") {
		t.Errorf("Transport.Ready() = %v, want the missing identity named", err)
	}
	if got.Transport.Args != nil {
		t.Errorf("an unusable transport has Args %q", got.Transport.Args)
	}
}

// An -F anywhere else would replace /dev/null (ssh keeps the last -F) and
// bring root's or another ssh configuration back.
func TestBuildRefusesAnotherConfigFile(t *testing.T) {
	for _, args := range []string{
		"-F /root/.ssh/config",
		"-F /dev/null -p 23 -F /root/.ssh/config",
		"-F /dev/null -F/root/.ssh/config",
		"-qF /root/.ssh/config",
		"-p 23 -vvF/etc/ssh/ssh_config",
		"-F /dev/null -i /k -F",
		"-F",
		"-F /dev/null x -F /root/.ssh/config",
		"-F /dev/null 'x' -p 23",
		`-F /dev/null -i /k\ x`,
		`-F /dev/null -o "Port=23"`,
		"-F /dev/null\t-p\n23",
	} {
		d := storageBox
		d.SftpArgs = args
		for _, role := range []Role{RoleBackup, RoleArchive} {
			name := "example.test"
			if role == RoleArchive {
				name = aid
			}
			if got, err := Build(d, role, name); err == nil {
				t.Errorf("%q (%s): Build accepted it as %q", args, role, got.SftpArgs)
			}
		}
	}
	// An option argument that happens to contain F is not an -F.
	d := storageBox
	d.SftpArgs = "-i /etc/relical/ssh/F -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -c F"
	if _, err := Build(d, RoleBackup, "example.test"); err != nil {
		t.Errorf("an F inside an option argument: %v", err)
	}
}

// Every argv Build makes starts with -F /dev/null.
func TestEveryArgvStartsWithNoConfig(t *testing.T) {
	dests := []config.Destination{storageBox}
	for _, args := range []string{"", "-p 23", "-i /k -o UserKnownHostsFile=/kh", "-F /dev/null -i /k -o UserKnownHostsFile=/kh -p 2"} {
		d := storageBox
		d.SftpArgs = args
		dests = append(dests, d)
	}
	for _, d := range dests {
		for _, rn := range []struct {
			role Role
			name string
		}{{RoleBackup, "example.test"}, {RoleArchive, aid}, {RoleEscrow, "host.example.test"}} {
			got, err := Build(d, rn.role, rn.name)
			if err != nil && rn.role == RoleEscrow && strings.Contains(err.Error(), "transport") {
				continue // escrow refuses sftp_args a transport cannot be built from
			}
			if err != nil {
				t.Fatalf("%q %s: %v", d.SftpArgs, rn.role, err)
			}
			if f := strings.Fields(got.SftpArgs); len(f) < 2 || f[0] != "-F" || f[1] != "/dev/null" {
				t.Errorf("%q %s: SftpArgs %q does not start with -F /dev/null", d.SftpArgs, rn.role, got.SftpArgs)
			}
			if a := got.Transport.Args; a != nil && (len(a) < 2 || a[0] != "-F" || a[1] != "/dev/null") {
				t.Errorf("%q %s: Transport.Args %q do not start with -F /dev/null", d.SftpArgs, rn.role, a)
			}
		}
	}
}

func TestBuildRefusesBadNames(t *testing.T) {
	for _, c := range []struct {
		role Role
		name string
	}{
		{RoleBackup, ""}, {RoleBackup, "../x"}, {RoleBackup, aid}, {RoleBackup, "Example.test"},
		{RoleArchive, ""}, {RoleArchive, "example.test"}, {RoleArchive, "a0123"}, {RoleArchive, aid + "/.."},
		{RoleEscrow, ""}, {RoleEscrow, ".."}, {RoleEscrow, "."}, {RoleEscrow, "a/b"}, {RoleEscrow, "host example"}, {RoleEscrow, "-x"},
		{Role("other"), "example.test"},
	} {
		if _, err := Build(storageBox, c.role, c.name); err == nil {
			t.Errorf("Build(%s, %q) accepted it", c.role, c.name)
		}
	}
}

func TestBuildArchiveAndEscrowNeedABase(t *testing.T) {
	d := storageBox
	d.ArchiveRepository = ""
	if _, err := Build(d, RoleArchive, aid); err == nil {
		t.Error("archive target without archive_repository")
	}
	if _, err := Build(d, RoleEscrow, "host.example.test"); err == nil {
		t.Error("escrow target without archive_repository")
	}
	got, err := Build(d, RoleBackup, "example.test")
	if err != nil {
		t.Fatal(err)
	}
	if got.Base != "" || got.Transport.Ready() == nil {
		t.Errorf("backup target without a base: Base %q, transport ready %v", got.Base, got.Transport.Ready())
	}
	d.ArchiveRepository = "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/archives/{archive}"
	if _, err := Build(d, RoleArchive, aid); err == nil {
		t.Error("an archive_repository not ending in /_archive/{archive}")
	}
}

func TestBuildRefusesClientAndUnknownOwners(t *testing.T) {
	for _, owner := range []string{config.OwnerClient, "someone"} {
		d := storageBox
		d.Owner = owner
		if _, err := Build(d, RoleBackup, "example.test"); err == nil {
			t.Errorf("owner %q accepted", owner)
		}
	}
	d := storageBox
	d.Owner = ""
	got, err := Build(d, RoleBackup, "example.test")
	if err != nil || got.Owner != config.OwnerProvider {
		t.Errorf("an empty owner: %v, %q", err, got.Owner)
	}
}

func TestBuildRefusesBadSftpRepositories(t *testing.T) {
	for _, repo := range []string{
		"sftp:-oProxyCommand=x@box.example.test:relical/{subscription}",
		"sftp:backup@-oProxyCommand=x:relical/{subscription}",
		"sftp:backup@box.example.test",
		"sftp:a@b@box.example.test:relical/{subscription}",
		"sftp:backup@Box.Example.test:relical/{subscription}",
		"sftp://backup@box.example.test:0/relical/{subscription}",
		"sftp://backup@box.example.test",
	} {
		d := storageBox
		d.Repository = repo
		d.ArchiveRepository = ""
		if _, err := Build(d, RoleBackup, "example.test"); err == nil {
			t.Errorf("%q accepted", repo)
		}
	}
	d := storageBox
	d.ArchiveRepository = "sftp:backup@-oProxyCommand=x:relical/_archive/{archive}"
	if _, err := Build(d, RoleArchive, aid); err == nil {
		t.Error("a bad archive_repository host accepted")
	}
}

func TestBuildRefusesSftpArgsOnOtherSchemes(t *testing.T) {
	d := config.Destination{Repository: "/srv/relical/{subscription}", SftpArgs: "-p 23"}
	if _, err := Build(d, RoleBackup, "example.test"); err == nil {
		t.Error("sftp_args on a local repository accepted")
	}
}

// Other schemes (rest:, s3: and so on) build backup and archive targets
// for restic, but have no plain-file transport in milestone 1, so escrow
// refuses them.
func TestBuildOtherSchemes(t *testing.T) {
	d := config.Destination{
		Repository:        "rest:https://cloud.example.test:8000/host/{subscription}/",
		ArchiveRepository: "rest:https://cloud.example.test:8000/host/_archive/{archive}",
		Env:               map[string]string{"RESTIC_REST_USERNAME": "host"},
	}
	got, err := Build(d, RoleArchive, aid)
	if err != nil {
		t.Fatal(err)
	}
	check(t, got, golden{
		repository:   "rest:https://cloud.example.test:8000/host/_archive/" + aid,
		base:         "rest:https://cloud.example.test:8000/host",
		env:          map[string]string{"RESTIC_REST_USERNAME": "host"},
		transportErr: "plain-file transport",
	})
	if _, err := Build(d, RoleEscrow, "host.example.test"); err == nil {
		t.Error("escrow on a destination without a plain-file transport")
	}
}

func TestBuildCopiesEnv(t *testing.T) {
	d := storageBox
	d.Env = map[string]string{"A": "1"}
	got, err := Build(d, RoleBackup, "example.test")
	if err != nil {
		t.Fatal(err)
	}
	got.Env["A"] = "2"
	if d.Env["A"] != "1" {
		t.Error("the target's Env is the destination's map")
	}
}

func TestTransportBasePaths(t *testing.T) {
	for _, c := range []struct {
		archive string
		ready   bool
	}{
		{"sftp:backup@box.example.test:relical/_archive/{archive}", true},
		{"sftp:backup@box.example.test:/srv/relical-1/a_b.c/_archive/{archive}", true},
		{"sftp:backup@box.example.test:~/relical/_archive/{archive}", false},
		{"sftp:backup@box.example.test:rel*ical/_archive/{archive}", false},
		{"sftp:backup@box.example.test:rel#ical/_archive/{archive}", false},
		{"sftp:backup@box.example.test:-relical/_archive/{archive}", false},
		{"sftp:backup@box.example.test:a/../b/_archive/{archive}", false},
	} {
		d := storageBox
		d.Repository = "sftp:backup@box.example.test:relical/{subscription}"
		d.ArchiveRepository = c.archive
		got, err := Build(d, RoleArchive, aid)
		if err != nil {
			t.Fatalf("%q: %v", c.archive, err)
		}
		if err := got.Transport.Ready(); (err == nil) != c.ready {
			t.Errorf("%q: Ready() = %v, want ready %v", c.archive, err, c.ready)
		}
	}
	for _, c := range []struct {
		archive string
		ready   bool
	}{
		{"/srv/relical/_archive/{archive}", true},
		{"relical/_archive/{archive}", false},
		{"/srv/rel ical/_archive/{archive}", false},
		{"/srv//relical/_archive/{archive}", false},
	} {
		d := config.Destination{Repository: "/srv/relical/{subscription}", ArchiveRepository: c.archive}
		got, err := Build(d, RoleArchive, aid)
		if err != nil {
			t.Fatalf("%q: %v", c.archive, err)
		}
		if err := got.Transport.Ready(); (err == nil) != c.ready {
			t.Errorf("%q: Ready() = %v, want ready %v", c.archive, err, c.ready)
		}
	}
}

func TestTransportPath(t *testing.T) {
	got, err := Build(storageBox, RoleEscrow, "host.example.test")
	if err != nil {
		t.Fatal(err)
	}
	p, err := got.Transport.Path("relical-keys-host.example.test-20261107T080000Z.tar.age")
	if err != nil || p != "relical/_escrow/host.example.test/relical-keys-host.example.test-20261107T080000Z.tar.age" {
		t.Errorf("Path = %q, %v", p, err)
	}
	if p, err := got.Transport.Path(".part-x.tar.age"); err != nil || p != "relical/_escrow/host.example.test/.part-x.tar.age" {
		t.Errorf("Path(.part-...) = %q, %v", p, err)
	}
	if p, err := got.Transport.Path(); err != nil || p != "relical/_escrow/host.example.test" {
		t.Errorf("Path() = %q, %v", p, err)
	}
	for _, bad := range [][]string{{".."}, {"."}, {""}, {"a/b"}, {"a b"}, {"*"}, {`"x"`}, {"-x"}, {"x", ".."}, {"a\nb"}} {
		if p, err := got.Transport.Path(bad...); err == nil {
			t.Errorf("Path(%q) = %q, accepted", bad, p)
		}
	}
	ar, err := Build(storageBox, RoleArchive, aid)
	if err != nil {
		t.Fatal(err)
	}
	if p, err := ar.Transport.Path("data", "0a", "0a1b"); err != nil || p != "relical/_archive/"+aid+"/data/0a/0a1b" {
		t.Errorf("archive Path = %q, %v", p, err)
	}
	bk, err := Build(storageBox, RoleBackup, "example.test")
	if err != nil {
		t.Fatal(err)
	}
	if p, err := bk.Transport.Path("x"); err == nil {
		t.Errorf("a backup target's transport has no directory of its own, but Path gave %q", p)
	}
	var none Transport
	if _, err := none.Path("x"); err == nil {
		t.Error("the zero Transport gave a path")
	}
	if none.Ready() == nil {
		t.Error("the zero Transport is ready")
	}
}

// A -F /dev/null that is not first (config.Validate accepts it) is moved
// first rather than refused, and a tab separates arguments for restic as
// it does here, so both load and build alike.
func TestBuildAcceptsWhatValidateAccepts(t *testing.T) {
	for args, want := range map[string]string{
		"-p 23 -F /dev/null":              "-F /dev/null -p 23",
		"-p 23 -F/dev/null -q":            "-F /dev/null -p 23 -q",
		"-F /dev/null -p 23 -F /dev/null": "-F /dev/null -p 23",
		"-p 23\t-i /k":                    "-F /dev/null -p 23 -i /k",
	} {
		d := storageBox
		d.SftpArgs = args
		got, err := Build(d, RoleBackup, "example.test")
		if err != nil {
			t.Errorf("%q: %v", args, err)
			continue
		}
		if got.SftpArgs != want {
			t.Errorf("%q: SftpArgs = %q, want %q", args, got.SftpArgs, want)
		}
	}
}

// sftp_args options that would make restic reach another server, account
// or host key than the plain-file transport (which is built from the
// port, identities and known hosts only), or run a program.
func TestBuildRefusesRedirectingSSHOptions(t *testing.T) {
	const ok = " -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts"
	for _, opt := range []string{
		"-o ProxyCommand=nc", "-oProxyCommand=nc", "-o HostName=other.example.test", "-o hostname=other.example.test",
		"-o ProxyJump=jump.example.test", "-J jump.example.test", "-Jjump.example.test", "-W other.example.test:22",
		"-o HostKeyAlias=other.example.test", "-o User=other", "-l other", "-lother",
		"-o ControlPath=/tmp/c", "-o ControlMaster=auto", "-S /tmp/c", "-o KnownHostsCommand=/bin/true",
		"-o GlobalKnownHostsFile=/kh", "-o LocalCommand=id", "-o PermitLocalCommand=yes",
		"-o PKCS11Provider=/lib/x.so", "-I /lib/x.so", "-A", "-L 1:h:2", "-R 1:h:2", "-D 1080", "-G",
		"-o CanonicalizeHostname=yes", "-o Include=/etc/x", "-o Match=all",
	} {
		for _, args := range []string{opt + ok, "-F /dev/null -p 23" + ok + " " + opt} {
			d := storageBox
			d.SftpArgs = args
			for _, rn := range []struct {
				role Role
				name string
			}{{RoleBackup, "example.test"}, {RoleArchive, aid}, {RoleEscrow, "host.example.test"}} {
				if got, err := Build(d, rn.role, rn.name); err == nil {
					t.Errorf("%q (%s): Build accepted it, transport %q", args, rn.role, got.Transport.Args)
				}
			}
		}
	}
}

// ssh takes the first -p or -o Port and the first UserKnownHostsFile; the
// transport must use the same ones as restic.
func TestBuildTakesTheFirstPortAndKnownHosts(t *testing.T) {
	d := storageBox
	d.SftpArgs = "-p 23 -o Port=24 -i /k -o UserKnownHostsFile=/kh1 -o UserKnownHostsFile=/kh2 -p 25"
	got, err := Build(d, RoleArchive, aid)
	if err != nil {
		t.Fatal(err)
	}
	a := strings.Join(got.Transport.Args, " ")
	if !strings.Contains(a, "-P 23 ") || !strings.Contains(a, "UserKnownHostsFile=/kh1 ") || strings.Contains(a, "/kh2") {
		t.Errorf("Transport.Args = %q, want -P 23 and UserKnownHostsFile=/kh1 only", got.Transport.Args)
	}
	d.SftpArgs = "-o Port=24 -p 23 -i /k -o UserKnownHostsFile=/kh"
	if got, err = Build(d, RoleArchive, aid); err != nil {
		t.Fatal(err)
	}
	if a := strings.Join(got.Transport.Args, " "); !strings.Contains(a, "-P 24 ") {
		t.Errorf("Transport.Args = %q, want -P 24", got.Transport.Args)
	}
}

func TestBuildRefusesUnknownSSHOptions(t *testing.T) {
	for _, args := range []string{"-Z", "-qZ", "-p 23 -Z", "-i /k -o UserKnownHostsFile=/kh -%"} {
		d := storageBox
		d.SftpArgs = args
		if _, err := Build(d, RoleBackup, "example.test"); err == nil {
			t.Errorf("%q accepted", args)
		}
	}
}

// An identity or known hosts file that is not a clean absolute path
// leaves the transport not ready (an sftp batch would resolve it against
// the working directory).
func TestBuildTransportNeedsCleanAbsoluteSSHFiles(t *testing.T) {
	for _, args := range []string{
		"-i relative/key -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		"-i /etc/relical/ssh/id_ed25519 -i ../key -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		"-i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=../kh",
		"-i /etc/relical/ssh/../id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
		"-i ~/.ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts",
	} {
		d := storageBox
		d.SftpArgs = args
		got, err := Build(d, RoleArchive, aid)
		if err != nil {
			t.Fatalf("%q: %v", args, err)
		}
		if err := got.Transport.Ready(); err == nil || !strings.Contains(err.Error(), "clean absolute path") {
			t.Errorf("%q: Transport.Ready() = %v, want a clean absolute path asked for", args, err)
		}
		if got.Transport.Args != nil {
			t.Errorf("%q: an unusable transport has Args %q", args, got.Transport.Args)
		}
	}
}

// The base, which escrow and purge write below, must be on the account
// restic reaches through the repository.
func TestBuildRefusesAnArchiveRepositoryOnAnotherAccount(t *testing.T) {
	for _, c := range []struct{ repo, archive string }{
		{"sftp:backup@box.example.test:relical/{subscription}", "sftp:other@box.example.test:relical/_archive/{archive}"},
		{"sftp:backup@box.example.test:relical/{subscription}", "sftp:box.example.test:relical/_archive/{archive}"},
		{"sftp:backup@box.example.test:relical/{subscription}", "sftp:backup@other.example.test:relical/_archive/{archive}"},
		{"sftp://backup@box.example.test:2222/relical/{subscription}", "sftp://backup@box.example.test:2223/relical/_archive/{archive}"},
		{"sftp://backup@box.example.test:2222/relical/{subscription}", "sftp://backup@box.example.test/relical/_archive/{archive}"},
	} {
		d := storageBox
		d.Repository, d.ArchiveRepository = c.repo, c.archive
		d.SftpArgs = "-i /k -o UserKnownHostsFile=/kh"
		for _, rn := range []struct {
			role Role
			name string
		}{{RoleBackup, "example.test"}, {RoleArchive, aid}, {RoleEscrow, "host.example.test"}} {
			if _, err := Build(d, rn.role, rn.name); err == nil {
				t.Errorf("repository %q, archive_repository %q (%s): accepted", c.repo, c.archive, rn.role)
			}
		}
	}
	// The short and the URL form of one account are the same server.
	d := storageBox
	d.Repository = "sftp:backup@box.example.test:relical/{subscription}"
	d.ArchiveRepository = "sftp://backup@box.example.test/relical/_archive/{archive}"
	d.SftpArgs = "-i /k -o UserKnownHostsFile=/kh"
	if _, err := Build(d, RoleArchive, aid); err != nil {
		t.Errorf("short and URL form of one account: %v", err)
	}
}

// The transport kind comes from the repository, so an archive_repository
// of another scheme would reach a command line unchecked.
func TestBuildRefusesMixedSchemes(t *testing.T) {
	for _, c := range []struct{ repo, archive string }{
		{"/srv/a/{subscription}", "sftp:-oProxyCommand=id:relical/_archive/{archive}"},
		{"/srv/a/{subscription}", "sftp:backup@box.example.test:relical/_archive/{archive}"},
		{"local:/srv/a/{subscription}", "sftp://backup@box.example.test/relical/_archive/{archive}"},
		{"rest:https://cloud.example.test/h/{subscription}", "sftp:-oProxyCommand=id:relical/_archive/{archive}"},
		{"rest:https://cloud.example.test/h/{subscription}", "/srv/a/_archive/{archive}"},
		{"rest:https://cloud.example.test/h/{subscription}", "s3:s3.example.test/b/_archive/{archive}"},
		{"sftp:backup@box.example.test:relical/{subscription}", "/srv/a/_archive/{archive}"},
		{"sftp:backup@box.example.test:relical/{subscription}", "rest:https://cloud.example.test/h/_archive/{archive}"},
	} {
		d := config.Destination{Repository: c.repo, ArchiveRepository: c.archive}
		for _, rn := range []struct {
			role Role
			name string
		}{{RoleBackup, "example.test"}, {RoleArchive, aid}, {RoleEscrow, "host.example.test"}} {
			if got, err := Build(d, rn.role, rn.name); err == nil {
				t.Errorf("repository %q, archive_repository %q (%s): accepted as %q with sftp args %q", c.repo, c.archive, rn.role, got.Repository, got.SftpArgs)
			}
		}
	}
	// Local paths with and without local: are one scheme.
	d := config.Destination{Repository: "/srv/a/{subscription}", ArchiveRepository: "local:/srv/a/_archive/{archive}"}
	if _, err := Build(d, RoleArchive, aid); err != nil {
		t.Errorf("a path and a local: path: %v", err)
	}
}

// Whatever the destination, an sftp: repository Build returns comes with
// sftp args that start with -F /dev/null.
func TestEverySftpRepositoryHasNoConfigArgs(t *testing.T) {
	repos := []string{"/srv/a/{subscription}", "local:/srv/a/{subscription}", "rest:https://cloud.example.test/h/{subscription}", storageBox.Repository}
	archives := []string{"", "/srv/a/_archive/{archive}", "sftp:-oProxyCommand=id:relical/_archive/{archive}", "rest:https://cloud.example.test/h/_archive/{archive}", storageBox.ArchiveRepository}
	for _, r := range repos {
		for _, a := range archives {
			d := config.Destination{Repository: r, ArchiveRepository: a}
			for _, rn := range []struct {
				role Role
				name string
			}{{RoleBackup, "example.test"}, {RoleArchive, aid}} {
				got, err := Build(d, rn.role, rn.name)
				if err != nil {
					continue
				}
				if strings.HasPrefix(got.Repository, "sftp:") && !strings.HasPrefix(got.SftpArgs, "-F /dev/null") {
					t.Errorf("repository %q, archive_repository %q (%s): %q with sftp args %q", r, a, rn.role, got.Repository, got.SftpArgs)
				}
			}
		}
	}
}
