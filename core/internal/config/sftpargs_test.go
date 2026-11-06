package config

import (
	"reflect"
	"strings"
	"testing"
)

// loadSftpArgs loads validJSON with the sftp destination's sftp_args set
// to args.
func loadSftpArgs(t *testing.T, args string) error {
	t.Helper()
	body := strings.Replace(validJSON, `"prune": "local"}`, `"prune": "local", "sftp_args": `+jsonString(args)+`}`, 1)
	_, err := Load(write(t, body, 0o600))
	return err
}

func jsonString(s string) string {
	var b strings.Builder
	b.WriteByte('"')
	for _, r := range s {
		switch {
		case r == '"' || r == '\\':
			b.WriteByte('\\')
			b.WriteRune(r)
		case r < 0x20:
			b.WriteString(`\u00`)
			b.WriteByte("0123456789abcdef"[r>>4])
			b.WriteByte("0123456789abcdef"[r&15])
		default:
			b.WriteRune(r)
		}
	}
	b.WriteByte('"')
	return b.String()
}

// sftp_args that config.Validate and destination.Build both accept.
var goodSftpArgs = []string{
	"",
	"-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
	"-p 23 -i /etc/relical/ssh/id_ed25519 -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
	"-p 23 -F /dev/null",
	"-F/dev/null -p23 -i/k -oUserKnownHostsFile=/kh",
	"-p 23\t-i /k",
	"-4 -C -qv -o Ciphers=aes128-ctr,aes256-ctr -c aes256-ctr -m hmac-sha2-256",
	"-o port=23 -o IDENTITYFILE=/k",
}

// sftp_args that both refuse: options that would take restic and the
// plain-file transport to different servers, accounts or host keys, run
// a program, bring a configuration file back, or be split differently
// by restic than by the check.
var badSftpArgs = []string{
	"-o ProxyCommand=nc",
	"-o HostName=other.example.test",
	"-oHostname=other.example.test",
	"-o ProxyJump=jump.example.test",
	"-J jump.example.test",
	"-W other.example.test:22",
	"-o HostKeyAlias=other.example.test",
	"-o User=other",
	"-l other",
	"-o ControlPath=/tmp/c",
	"-S /tmp/c",
	"-o KnownHostsCommand=/bin/true",
	"-o GlobalKnownHostsFile=/kh",
	"-o LocalCommand=id",
	"-o PKCS11Provider=/lib/x.so",
	"-I /lib/x.so",
	"-A",
	"-L 1:h:2",
	"-G",
	"-Z",
	"-qZ",
	"-o Port",
	"-o =23",
	"-F /root/.ssh/config",
	"-F /dev/null -F /root/.ssh/config",
	"-qF /dev/null",
	"-F",
	"-p",
	"x",
	"-p 23 x",
	"-",
	"--",
	"-o 'Port=23'",
	`-o "Port=23"`,
	`-i /k\ x`,
	"-p 23\n-i /k",
	"-p 23\x01",
}

func TestValidateAppliesTheSftpArgsRules(t *testing.T) {
	for _, a := range goodSftpArgs {
		if err := loadSftpArgs(t, a); err != nil {
			t.Errorf("%q refused: %v", a, err)
		}
	}
	for _, a := range badSftpArgs {
		if err := loadSftpArgs(t, a); err == nil {
			t.Errorf("%q accepted", a)
		}
	}
}

func TestParseSftpArgs(t *testing.T) {
	for _, c := range []struct {
		args string
		want SSHOptions
	}{
		{"-F /dev/null -p 23 -i /k -o UserKnownHostsFile=/kh", SSHOptions{Args: []string{"-p", "23", "-i", "/k", "-o", "UserKnownHostsFile=/kh"}, Port: "23", Identities: []string{"/k"}, KnownHosts: "/kh"}},
		{"-p 23 -F /dev/null -q", SSHOptions{Args: []string{"-p", "23", "-q"}, Port: "23"}},
		{"-F/dev/null -p23", SSHOptions{Args: []string{"-p23"}, Port: "23"}},
		// ssh keeps the first port and the first known hosts file.
		{"-p 23 -o Port=24 -p25", SSHOptions{Args: []string{"-p", "23", "-o", "Port=24", "-p25"}, Port: "23"}},
		{"-o Port=24 -p 23", SSHOptions{Args: []string{"-o", "Port=24", "-p", "23"}, Port: "24"}},
		{"-o UserKnownHostsFile=/a -o userknownhostsfile=/b", SSHOptions{Args: []string{"-o", "UserKnownHostsFile=/a", "-o", "userknownhostsfile=/b"}, KnownHosts: "/a"}},
		{"-i /a -o IdentityFile=/b -i/c", SSHOptions{Args: []string{"-i", "/a", "-o", "IdentityFile=/b", "-i/c"}, Identities: []string{"/a", "/b", "/c"}}},
		{"-qvi /k", SSHOptions{Args: []string{"-qvi", "/k"}, Identities: []string{"/k"}}},
	} {
		got, err := ParseSftpArgs(c.args)
		if err != nil {
			t.Errorf("%q: %v", c.args, err)
			continue
		}
		if !reflect.DeepEqual(got, c.want) {
			t.Errorf("%q:\n got %+v\nwant %+v", c.args, got, c.want)
		}
	}
	for _, a := range badSftpArgs {
		if _, err := ParseSftpArgs(a); err == nil {
			t.Errorf("%q accepted", a)
		}
	}
}
