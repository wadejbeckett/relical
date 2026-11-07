package archive

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

func TestLocateFindsOnlyByTheGUID(t *testing.T) {
	p := testPaths(t)
	if _, found, err := Locate(p, guidA); err != nil || found {
		t.Fatalf("empty: %v %v", found, err)
	}
	place(t, p, placed{aid: aid1, guid: guidA})
	o, found, err := Locate(p, guidA)
	if err != nil || !found || o.AID != aid1 {
		t.Fatalf("%+v %v %v", o, found, err)
	}
	// A domain re-created under the old name, with the old domain id and
	// subscription, is a new GUID: it never binds the old archive.
	if _, found, err := Locate(p, guidC); err != nil || found {
		t.Errorf("a binding was taken from the name: %v %v", found, err)
	}
	if _, _, err := Locate(p, "example.test"); err == nil {
		t.Error("a name was accepted as a GUID")
	}
}

func TestLocateIgnoresRetiredOwnerFiles(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	place(t, p, placed{aid: aid2, guid: guidA})
	o := owner(t, p, aid1)
	if err := o.Retire(t0, "admin", aid2); err != nil {
		t.Fatal(err)
	}
	if err := keys.RewriteOwner(p.Keys, o); err != nil {
		t.Fatal(err)
	}
	got, found, err := Locate(p, guidA)
	if err != nil || !found || got.AID != aid2 {
		t.Fatalf("%+v %v %v", got, found, err)
	}
}

func TestLocateRefusesADuplicateBinding(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid2, guid: guidA})
	place(t, p, placed{aid: aid1, guid: guidA})
	_, found, err := Locate(p, guidA)
	var d *DuplicateBindingError
	if found || !errors.As(err, &d) || !errors.Is(err, ErrDuplicateBinding) {
		t.Fatalf("%v %v", found, err)
	}
	if strings.Join(d.AIDs, ",") != aid1+","+aid2 || d.Binding != guidA || !strings.Contains(err.Error(), aid1) || !strings.Contains(err.Error(), aid2) {
		t.Errorf("%+v %v", d, err)
	}
}

func TestLocateRefusesWhileAnAdoptionIsUnfinished(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	if err := AppendLedger(p, Entry{Event: EventAdoptStart, AID: aid2, Binding: guidA, AIDs: []string{aid1}}, t0); err != nil {
		t.Fatal(err)
	}
	if _, _, err := Locate(p, guidA); !errors.Is(err, ErrAdoptionInProgress) {
		t.Fatalf("%v", err)
	}
	if _, err := Create(context.Background(), p, spec(guidA), (&fakeRepo{}).repoFor, t0); !errors.Is(err, ErrAdoptionInProgress) {
		t.Errorf("create during an adoption: %v", err)
	}
	if _, found, err := Locate(p, guidB); err != nil || found {
		t.Errorf("another binding: %v %v", found, err)
	}
	if err := AppendLedger(p, Entry{Event: EventAdoptDone, AID: aid2, Binding: guidA}, t0); err != nil {
		t.Fatal(err)
	}
	if _, found, err := Locate(p, guidA); err != nil || !found {
		t.Errorf("after adopt-done: %v %v", found, err)
	}
}

func TestLocateRefusesWhenAnOwnerFileCannotBeRead(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidB})
	if err := os.WriteFile(filepath.Join(keys.ArchiveDir(p.Keys), aid2+".owner"), []byte(`{"binding":`), 0o600); err != nil {
		t.Fatal(err)
	}
	if _, _, err := Locate(p, guidA); !errors.Is(err, ErrOwnerFiles) {
		t.Fatalf("%v", err)
	}
	f := &fakeRepo{}
	if _, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0); !errors.Is(err, ErrOwnerFiles) || len(f.calls) > 0 {
		t.Errorf("created beside an unreadable owner file: %v %v", err, f.calls)
	}
}

func TestCreateWritesTheOwnerFileBeforeTheRepository(t *testing.T) {
	p := testPaths(t)
	f := &fakeRepo{ids: []error{exit(restic.ExitNoRepository)}, id: strings.Repeat("ab", 32)}
	var aid string
	f.check = func(call string) {
		owners, _, err := keys.ArchiveOwners(p.Keys)
		if err != nil || len(owners) != 1 || owners[0].Binding != guidA {
			t.Errorf("restic %s ran before the owner file was written: %v %v", call, owners, err)
			return
		}
		aid = owners[0].AID
		if _, err := keys.ArchiveKeyPath(p.Keys, aid); err != nil {
			t.Errorf("restic %s ran before the key was written: %v", call, err)
		}
	}
	c, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0)
	if err != nil {
		t.Fatal(err)
	}
	defer c.Lock.Release()
	if strings.Join(f.calls, ",") != "cat config,init,cat config" {
		t.Errorf("restic calls %v", f.calls)
	}
	if !config.ValidArchiveID(c.Owner.AID) || c.Owner.AID != aid || c.RepoID != f.id {
		t.Errorf("%+v", c)
	}
	m := meta(t, p, c.Owner.AID)
	if m.RepoID != f.id || m.Binding != guidA || m.State != StateActive || m.DomainName != "example.test" || m.ModeSeen != "" {
		t.Errorf("meta %+v", m)
	}
	o := owner(t, p, c.Owner.AID)
	if o.Binding != guidA || o.Account.ID != "5" || len(o.Hosts) != 1 || o.Hosts[0].ServerID != "host.example.test" || o.History[0].Event != "create" {
		t.Errorf("owner %+v", o)
	}
	s, err := index.ReadSummary(p.Summary(c.Owner.AID))
	if err != nil || s.State != StateActive || s.AID != c.Owner.AID {
		t.Errorf("summary %+v %v", s, err)
	}
	if cr := events(t, p, EventCreate); len(cr) != 1 || cr[0].AID != c.Owner.AID || cr[0].Binding != guidA {
		t.Errorf("ledger %+v", cr)
	}
	if _, err := LockRun(p, c.Owner.AID, 0); !errors.Is(err, ErrBusy) {
		t.Errorf("the new archive's run.lock is not held: %v", err)
	}
	// A second creation for the same domain finds the first.
	if _, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0); !errors.Is(err, ErrExists) {
		t.Errorf("second create: %v", err)
	}
}

func TestCreateNeverInitsOverAnotherKey(t *testing.T) {
	for _, code := range []int{restic.ExitWrongPassword, 1} {
		p := testPaths(t)
		f := &fakeRepo{ids: []error{exit(code)}}
		if _, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0); err == nil || !strings.Contains(err.Error(), "another key") {
			t.Fatalf("exit %d: %v", code, err)
		}
		if strings.Join(f.calls, ",") != "cat config" {
			t.Errorf("exit %d: restic calls %v", code, f.calls)
		}
		// Nothing is deleted: the key and the owner file stay, so the next
		// run finds the archive and fails again instead of making another.
		o, found, err := Locate(p, guidA)
		if err != nil || !found {
			t.Fatalf("exit %d: %v %v", code, found, err)
		}
		if _, err := keys.ArchiveKeyPath(p.Keys, o.AID); err != nil {
			t.Errorf("exit %d: the key is gone: %v", code, err)
		}
		if m := meta(t, p, o.AID); m.RepoID != "" {
			t.Errorf("exit %d: repo_id %q recorded", code, m.RepoID)
		}
		l, err := LockRun(p, o.AID, 0)
		if err != nil {
			t.Fatalf("exit %d: the run.lock was kept after the failure: %v", code, err)
		}
		f2 := &fakeRepo{ids: []error{exit(code)}}
		if _, err := FinishCreate(context.Background(), p, l, f2.repoFor); err == nil || strings.Join(f2.calls, ",") != "cat config" {
			t.Errorf("exit %d: finish: %v %v", code, err, f2.calls)
		}
		l.Release()
	}
}

func TestFinishCreateCompletesAnInterruptedCreate(t *testing.T) {
	p := testPaths(t)
	f := &fakeRepo{ids: []error{errors.New("connection reset")}}
	if _, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0); err == nil {
		t.Fatal("a failed cat config created the archive")
	}
	o, found, err := Locate(p, guidA)
	if err != nil || !found {
		t.Fatalf("%v %v", found, err)
	}
	if _, err := FinishCreate(context.Background(), p, &RunLock{aid: o.AID}, f.repoFor); err == nil {
		t.Error("finished without the run.lock")
	}
	l, err := LockRun(p, o.AID, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Release()
	f = &fakeRepo{ids: []error{exit(restic.ExitNoRepository)}, id: strings.Repeat("cd", 32)}
	id, err := FinishCreate(context.Background(), p, l, f.repoFor)
	if err != nil || id != f.id || meta(t, p, o.AID).RepoID != f.id {
		t.Fatalf("%s %v", id, err)
	}
	// Once the index has its repo_id, nothing is created again.
	f2 := &fakeRepo{ids: []error{exit(restic.ExitNoRepository)}}
	if id, err := FinishCreate(context.Background(), p, l, f2.repoFor); err != nil || id != f.id || len(f2.calls) != 0 {
		t.Errorf("%s %v %v", id, err, f2.calls)
	}
	// A repository the archive's own key opens (a Create stopped after
	// init) is taken as it is.
	p2 := testPaths(t)
	f3 := &fakeRepo{id: strings.Repeat("ef", 32)}
	c, err := Create(context.Background(), p2, spec(guidA), f3.repoFor, t0)
	if err != nil || c.RepoID != f3.id || strings.Join(f3.calls, ",") != "cat config" {
		t.Fatalf("%+v %v %v", c, err, f3.calls)
	}
	c.Lock.Release()
}

// A Create stopped before its owner file (the index or the owner file
// could not be written: a kill, a full disk) leaves no owner file without
// an index: Locate finds nothing, and the next Create makes the archive.
// One stopped after the owner file (its ledger line failed) leaves an
// index, and FinishCreate completes it.
func TestAnInterruptedCreateNeverLeavesAnOwnerFileWithoutAnIndex(t *testing.T) {
	broken := errors.New("injected write failure")
	for _, c := range []struct {
		name string
		fail func()
	}{
		{"the index", func() { createIndex = func(string, index.Meta) error { return broken } }},
		{"the owner file", func() { writeNewOwner = func(string, keys.Owner) error { return broken } }},
	} {
		t.Run(c.name, func(t *testing.T) {
			p := testPaths(t)
			c.fail()
			f := &fakeRepo{ids: []error{exit(restic.ExitNoRepository)}, id: strings.Repeat("ab", 32)}
			_, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0)
			createIndex, writeNewOwner = index.Create, keys.WriteNewOwner
			if !errors.Is(err, broken) || len(f.calls) != 0 {
				t.Fatalf("%v %v", err, f.calls)
			}
			if _, found, err := Locate(p, guidA); err != nil || found {
				t.Fatalf("an owner file was left: %v %v", found, err)
			}
			if cr := events(t, p, EventCreate); len(cr) != 0 {
				t.Errorf("ledger %+v", cr)
			}
			cr, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0)
			if err != nil {
				t.Fatalf("the next create: %v", err)
			}
			defer cr.Lock.Release()
			if m := meta(t, p, cr.Owner.AID); m.RepoID != f.id || m.Binding != guidA {
				t.Errorf("%+v", m)
			}
		})
	}
	p := testPaths(t)
	appendLedger = func(Paths, Entry, time.Time) error { return broken }
	f := &fakeRepo{ids: []error{exit(restic.ExitNoRepository)}, id: strings.Repeat("ab", 32)}
	_, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0)
	appendLedger = AppendLedger
	if !errors.Is(err, broken) {
		t.Fatalf("%v", err)
	}
	o, found, err := Locate(p, guidA)
	if err != nil || !found {
		t.Fatalf("%v %v", found, err)
	}
	if m := meta(t, p, o.AID); m.Binding != guidA || m.State != StateActive || m.RepoID != "" {
		t.Errorf("%+v", m)
	}
	l, err := LockRun(p, o.AID, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Release()
	if id, err := FinishCreate(context.Background(), p, l, f.repoFor); err != nil || id != f.id {
		t.Errorf("%s %v", id, err)
	}
}

func TestDuplicateOwnerFilesCreateNothing(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	place(t, p, placed{aid: aid2, guid: guidA})
	f := &fakeRepo{}
	_, err := Create(context.Background(), p, spec(guidA), f.repoFor, t0)
	if !errors.Is(err, ErrDuplicateBinding) || len(f.calls) != 0 {
		t.Fatalf("%v %v", err, f.calls)
	}
	owners, _, _ := keys.ArchiveOwners(p.Keys)
	ents, _ := os.ReadDir(p.archiveState())
	if len(owners) != 2 || len(ents) != 3 { // the two archives and create.lock
		var names []string
		for _, e := range ents {
			names = append(names, e.Name())
		}
		t.Errorf("owners %d, state %v", len(owners), names)
	}
}

func TestCreateRefusesABadSpec(t *testing.T) {
	p := testPaths(t)
	for name, change := range map[string]func(*Spec){
		"guid":     func(s *Spec) { s.Binding = "example.test" },
		"account":  func(s *Spec) { s.Account.ID = "" },
		"server":   func(s *Spec) { s.ServerID = "" },
		"dest":     func(s *Spec) { s.DestinationOwner = "" },
		"domain":   func(s *Spec) { s.DomainName = "Example.Test" },
		"sub id":   func(s *Spec) { s.SubscriptionID = "" },
		"by":       func(s *Spec) { s.By = "" },
		"dom name": func(s *Spec) { s.Destination = "" },
	} {
		s := spec(guidA)
		change(&s)
		f := &fakeRepo{}
		if _, err := Create(context.Background(), p, s, f.repoFor, t0); err == nil || len(f.calls) > 0 {
			t.Errorf("%s: %v %v", name, err, f.calls)
		}
	}
	if owners, _, _ := keys.ArchiveOwners(p.Keys); len(owners) != 0 {
		t.Errorf("owner files written: %v", owners)
	}
}

// Create through the archive repository and the stateful fake restic:
// exit 10 inits and the stored repo_id is the repository's own; a
// repository made there with another key exits 12 and is never inited.
func TestCreateWithResticRepository(t *testing.T) {
	r := testutil.NewRestic(t)
	root := t.TempDir()
	tmp := t.TempDir()
	var repoPath string
	repoFor := func(otherKey bool) RepoFor {
		return func(aid, key string) (Repo, error) {
			tg, err := destination.Build(config.Destination{Repository: root + "/{subscription}", ArchiveRepository: root + "/_archive/{archive}"},
				destination.RoleArchive, aid)
			if err != nil {
				return nil, err
			}
			repoPath = tg.Repository
			if otherKey {
				if _, err := r.Repo(repoPath).Create("another key", 1); err != nil {
					return nil, err
				}
			}
			return restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: r.Bin, PasswordFile: key, Host: "host.example.test",
				CacheDir: filepath.Join(tmp, "cache"), TmpDir: tmp, Env: r.Env()})
		}
	}
	p := testPaths(t)
	c, err := Create(context.Background(), p, spec(guidA), repoFor(false), t0)
	if err != nil {
		t.Fatal(err)
	}
	c.Lock.Release()
	cfg, err := r.Repo(repoPath).ReadConfig()
	if err != nil {
		t.Fatal(err)
	}
	if c.RepoID != cfg.ID || meta(t, p, c.Owner.AID).RepoID != cfg.ID || r.CallsTo(repoPath, "init") != 1 {
		t.Errorf("repo id %s, repository %s, inits %d", c.RepoID, cfg.ID, r.CallsTo(repoPath, "init"))
	}
	p2 := testPaths(t)
	if _, err := Create(context.Background(), p2, spec(guidA), repoFor(true), t0); err == nil || !strings.Contains(err.Error(), "another key") || !strings.Contains(err.Error(), "exit 12") {
		t.Fatalf("another key: %v", err)
	}
	if n := r.CallsTo(repoPath, "init"); n != 0 {
		t.Errorf("init ran %d times over a repository with another key", n)
	}
}

func TestNoteHostAppendsANewServerID(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	l, err := LockRun(p, aid1, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer l.Release()
	if added, err := NoteHost(p, l, "host.example.test", t0); err != nil || added {
		t.Errorf("same host: %v %v", added, err)
	}
	if added, err := NoteHost(p, l, "new.example.test", t0); err != nil || !added {
		t.Fatalf("new host: %v %v", added, err)
	}
	o := owner(t, p, aid1)
	if len(o.Hosts) != 2 || o.Hosts[1].ServerID != "new.example.test" {
		t.Errorf("hosts %+v", o.Hosts)
	}
	if h := events(t, p, EventHostAdded); len(h) != 1 || h[0].From != "host.example.test" || h[0].To != "new.example.test" {
		t.Errorf("ledger %+v", h)
	}
	// Back on the first name: appended again, since it is not the last.
	if added, _ := NoteHost(p, l, "host.example.test", t0); !added {
		t.Error("a return to an earlier server id was not appended")
	}
	other, err := LockRun(p, aid2, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer other.Release()
	if _, err := NoteHost(p, other, "x.example.test", t0); err == nil {
		t.Error("NoteHost ran under another archive's lock")
	}
}

func TestLedgerSurvivesACutShortLine(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	if err := AppendLedger(p, Entry{Event: EventCreate, AID: aid1}, t0); err != nil {
		t.Fatal(err)
	}
	f, err := os.OpenFile(p.Ledger(), os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	f.WriteString(`{"at":"2026-11-06T03:05:00Z","event":"adopt-st`)
	f.Close()
	if e := ledger(t, p); len(e) != 1 {
		t.Fatalf("%+v", e)
	}
	// The next append drops the fragment its writer never finished, so the
	// ledger stays readable and nothing that reads it stops.
	if err := AppendLedger(p, Entry{Event: EventHostAdded, AID: aid1}, t0.Add(time.Minute)); err != nil {
		t.Fatal(err)
	}
	e, err := ReadLedger(p)
	if err != nil {
		t.Fatalf("the ledger cannot be read after an append: %v", err)
	}
	if len(e) != 2 || e[0].Event != EventCreate || e[1].Event != EventHostAdded {
		t.Errorf("entries %+v", e)
	}
	b, _ := os.ReadFile(p.Ledger())
	if strings.Contains(string(b), "adopt-st") || strings.Count(string(b), "\n") != 2 || !strings.HasSuffix(string(b), "\n") {
		t.Errorf("ledger %q", b)
	}
	if _, found, err := Locate(p, guidA); err != nil || !found {
		t.Errorf("locate after the append: %v %v", found, err)
	}
	if fi, _ := os.Stat(p.Ledger()); fi.Mode().Perm() != 0o600 {
		t.Errorf("mode %v", fi.Mode().Perm())
	}
	// A fragment with nothing before it is dropped as well.
	q := testPaths(t)
	if err := ensureStateDir(q); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(q.Ledger(), []byte(`{"at":"2026-11-06T03:05:00Z","ev`), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := AppendLedger(q, Entry{Event: EventCreate, AID: aid2}, t0); err != nil {
		t.Fatal(err)
	}
	if e := ledger(t, q); len(e) != 1 || e[0].AID != aid2 {
		t.Errorf("entries %+v", e)
	}
}

func TestLedgerFailsOnACompletedLineThatIsNotAnEntry(t *testing.T) {
	p := testPaths(t)
	if err := AppendLedger(p, Entry{Event: EventCreate, AID: aid1}, t0); err != nil {
		t.Fatal(err)
	}
	f, err := os.OpenFile(p.Ledger(), os.O_APPEND|os.O_WRONLY, 0o600)
	if err != nil {
		t.Fatal(err)
	}
	f.WriteString("{\"at\":\"2026-11-06T03:05:00Z\",\"event\":\"adopt-st\n")
	f.Close()
	if err := AppendLedger(p, Entry{Event: EventHostAdded, AID: aid1}, t0.Add(time.Minute)); err != nil {
		t.Fatal(err)
	}
	if _, err := ReadLedger(p); err == nil {
		t.Error("a completed line that is not an entry was read past")
	}
}

func TestNothingHereDeletesAKey(t *testing.T) {
	ents, err := os.ReadDir(".")
	if err != nil {
		t.Fatal(err)
	}
	for _, e := range ents {
		n := e.Name()
		if e.IsDir() || !strings.HasSuffix(n, ".go") || strings.HasSuffix(n, "_test.go") {
			continue
		}
		b, err := os.ReadFile(n)
		if err != nil {
			t.Fatal(err)
		}
		// removeInState removes only work files beside an index, never
		// a key or an owner file.
		inHelper := false
		for i, line := range strings.Split(string(b), "\n") {
			switch {
			case strings.HasPrefix(line, "func removeInState("):
				inHelper = true
			case inHelper && line == "}":
				inHelper = false
			}
			if !inHelper && strings.Contains(line, "os.Remove") && !strings.Contains(line, "os.Remove(tmp)") {
				t.Errorf("%s:%d removes a file: %s", n, i+1, strings.TrimSpace(line))
			}
		}
	}
}
