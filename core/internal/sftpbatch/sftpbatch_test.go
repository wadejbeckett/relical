package sftpbatch

import (
	"context"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/destination/destcheck"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// storageBox is the destination as the extension renders it (4.1).
var storageBox = config.Destination{
	Repository:        "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/{subscription}",
	ArchiveRepository: "sftp:u000000-sub1@u000000-sub1.your-storagebox.example:relical/_archive/{archive}",
	SftpArgs:          "-F /dev/null -p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4 -o BatchMode=yes",
	Prune:             "local",
}

func escrowTransport(t *testing.T) destination.Transport {
	t.Helper()
	tg, err := destination.Build(storageBox, destination.RoleEscrow, "host.example.test")
	if err != nil {
		t.Fatal(err)
	}
	return tg.Transport
}

// The argv is the transport's, which starts with -F /dev/null -b -, and
// the batch is written to sftp's stdin exactly as built.
func TestSFTPBatchTextAndArgv(t *testing.T) {
	fake := testutil.NewFakeSftp(t)
	tr := escrowTransport(t)
	local := filepath.Join(testutil.PlainTempDir(t), "bundle")
	if err := os.WriteFile(local, []byte("sealed"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Mkdir(filepath.Join(fake.Root, "relical"), 0o700); err != nil {
		t.Fatal(err)
	}
	dir := tr.Dir
	b := New(tr)
	b.Mkdir("relical/_escrow")
	b.Mkdir(dir)
	b.Put(local, dir+"/.part-x.tar.age")
	b.Rename(dir+"/.part-x.tar.age", dir+"/x.tar.age")
	r := Runner{Bin: fake.Bin, Env: fake.Env}
	if _, err := r.Run(context.Background(), b); err != nil {
		t.Fatal(err)
	}
	wantArgv := []string{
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
	if got := fake.Argvs(); len(got) != 1 || !reflect.DeepEqual(got[0], wantArgv) {
		t.Errorf("argv:\n%q\nwant\n%q", got, wantArgv)
	}
	wantBatch := "-mkdir relical/_escrow\n" +
		"-mkdir relical/_escrow/host.example.test\n" +
		"put " + local + " relical/_escrow/host.example.test/.part-x.tar.age\n" +
		"rename relical/_escrow/host.example.test/.part-x.tar.age relical/_escrow/host.example.test/x.tar.age\n"
	if got := fake.Batches(); len(got) != 1 || got[0] != wantBatch {
		t.Errorf("batch:\n%q\nwant\n%q", got, wantBatch)
	}
	if b, err := os.ReadFile(filepath.Join(fake.Root, dir, "x.tar.age")); err != nil || string(b) != "sealed" {
		t.Errorf("uploaded file: %q %v", b, err)
	}

	// A listing, the last operation, returns the names without . and ..
	l := New(tr)
	l.List(dir)
	names, err := r.Run(context.Background(), l)
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(names, []string{"x.tar.age"}) {
		t.Errorf("listing %q", names)
	}
	if got := fake.Batches(); got[1] != "ls -1a "+dir+"\n" {
		t.Errorf("listing batch %q", got[1])
	}
}

// A path from unvalidated text never reaches a batch: nothing runs.
func TestPathsOutsideTheBaseOrNotPlainAreRefused(t *testing.T) {
	fake := testutil.NewFakeSftp(t)
	tr := escrowTransport(t)
	r := Runner{Bin: fake.Bin, Env: fake.Env}
	ok := filepath.Join(t.TempDir(), "f")
	for _, remote := range []string{
		"relical", // the base itself
		"relicalx/_escrow",
		"/relical/_escrow",
		"relical/../etc",
		"relical/./x",
		"relical//x",
		"relical/_escrow/a b",
		"relical/_escrow/x*",
		"relical/_escrow/x?",
		"relical/_escrow/[x]",
		"relical/_escrow/-x",
		"relical/_escrow/\"x\"",
		"relical/_escrow/x\nrm relical/y",
		"relical/_escrow/x;y",
		"relical/_escrow/x\\y",
		"relical/_escrow/#x",
		"/etc/passwd",
	} {
		for name, add := range map[string]func(*Batch){
			"mkdir":  func(b *Batch) { b.Mkdir(remote) },
			"put":    func(b *Batch) { b.Put(ok, remote) },
			"get":    func(b *Batch) { b.Get(remote, ok) },
			"rename": func(b *Batch) { b.Rename("relical/_escrow/a", remote) },
			"rm":     func(b *Batch) { b.Remove(remote) },
			"ls":     func(b *Batch) { b.List(remote) },
		} {
			b := New(tr)
			add(b)
			if _, err := b.Text(); err == nil {
				t.Errorf("%s %q: batch built", name, remote)
			}
			if _, err := r.Run(context.Background(), b); err == nil {
				t.Errorf("%s %q: ran", name, remote)
			}
		}
	}
	for _, local := range []string{"rel/x", "/tmp/a b", "/tmp/../etc/x", "/tmp/x*", "/tmp//x", "/tmp/-x"} {
		b := New(tr)
		b.Put(local, "relical/_escrow/x")
		if _, err := r.Run(context.Background(), b); err == nil {
			t.Errorf("put from %q ran", local)
		}
		b = New(tr)
		b.Get("relical/_escrow/x", local)
		if _, err := r.Run(context.Background(), b); err == nil {
			t.Errorf("get to %q ran", local)
		}
	}
	if fake.Read("argv") != "" {
		t.Errorf("sftp ran:\n%s", fake.Read("argv"))
	}
}

func TestTransportNotReadyIsRefused(t *testing.T) {
	b := New(destination.Transport{})
	b.Mkdir("relical/x")
	if _, err := (Runner{Bin: "/bin/false"}).Run(context.Background(), b); err == nil {
		t.Error("a transport that is not ready ran a batch")
	}
}

func TestListMustBeLast(t *testing.T) {
	b := New(escrowTransport(t))
	b.List("relical/_escrow")
	b.Remove("relical/_escrow/x")
	if _, err := b.Text(); err == nil {
		t.Error("an operation after a listing was accepted")
	}
}

// A failing command fails the run with sftp's message.
func TestFailingCommandFailsTheRun(t *testing.T) {
	fake := testutil.NewFakeSftp(t)
	fake.Env["FAKE_SFTP_FAIL"] = "rename"
	b := New(escrowTransport(t))
	b.Rename("relical/_escrow/a", "relical/_escrow/b")
	_, err := Runner{Bin: fake.Bin, Env: fake.Env}.Run(context.Background(), b)
	if err == nil || !strings.Contains(err.Error(), "rename relical/_escrow/a: failure") {
		t.Errorf("err = %v", err)
	}
}

func TestParseListing(t *testing.T) {
	out := "sftp> ls -1a relical/_escrow/h\nrelical/_escrow/h/.\nrelical/_escrow/h/..\nrelical/_escrow/h/b.tar.age\r\n/abs/relical/_escrow/h/.part-c\n\n"
	if got := parseListing(out); !reflect.DeepEqual(got, []string{"b.tar.age", ".part-c"}) {
		t.Errorf("%q", got)
	}
}

// The local transport does the same operations on a directory.
func TestLocalTransport(t *testing.T) {
	root := testutil.PlainTempDir(t)
	base := filepath.Join(root, "relical")
	if err := os.Mkdir(base, 0o700); err != nil {
		t.Fatal(err)
	}
	tg, err := destination.Build(config.Destination{Repository: base + "/{subscription}", ArchiveRepository: base + "/_archive/{archive}"}, destination.RoleEscrow, "host.example.test")
	if err != nil {
		t.Fatal(err)
	}
	tr := tg.Transport
	src := filepath.Join(root, "bundle")
	os.WriteFile(src, []byte("sealed"), 0o600)
	back := filepath.Join(root, "bundle.verify")
	var r Runner

	b := New(tr)
	b.Mkdir(base + "/_escrow")
	b.Mkdir(tr.Dir)
	b.Mkdir(tr.Dir) // exists: not an error
	b.Put(src, tr.Dir+"/.part-x")
	b.Rename(tr.Dir+"/.part-x", tr.Dir+"/x")
	b.Get(tr.Dir+"/x", back)
	if _, err := r.Run(context.Background(), b); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(back); string(got) != "sealed" {
		t.Errorf("read back %q", got)
	}
	fi, err := os.Stat(tr.Dir + "/x")
	if err != nil || fi.Mode().Perm() != 0o600 {
		t.Errorf("uploaded file: %v %v", fi, err)
	}
	os.WriteFile(tr.Dir+"/.part-y", nil, 0o600)
	l := New(tr)
	l.List(tr.Dir)
	names, err := r.Run(context.Background(), l)
	sort.Strings(names)
	if err != nil || !reflect.DeepEqual(names, []string{".part-y", "x"}) {
		t.Errorf("listing %q %v", names, err)
	}
	rm := New(tr)
	rm.Remove(tr.Dir + "/.part-y")
	if _, err := r.Run(context.Background(), rm); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(tr.Dir + "/.part-y"); !os.IsNotExist(err) {
		t.Errorf(".part-y still there: %v", err)
	}
	// get never overwrites a local file.
	g := New(tr)
	g.Get(tr.Dir+"/x", back)
	if _, err := r.Run(context.Background(), g); err == nil {
		t.Error("get overwrote a local file")
	}
}

// No file of this package reaches a destination's fields: it receives
// the Transport of a destination.Target.
func TestNoFileReadsConfigDestination(t *testing.T) {
	v, err := destcheck.Violations(".")
	if err != nil {
		t.Fatal(err)
	}
	if len(v) > 0 {
		t.Errorf("use the Transport of a destination.Target:\n%s", strings.Join(v, "\n"))
	}
}
