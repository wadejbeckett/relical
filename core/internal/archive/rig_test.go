package archive

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/destination"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/locator"
	"github.com/wadejbeckett/relical/core/internal/restic"
	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// rig is an archive with a real repository in the stateful fake restic
// and live mailboxes in the stateful fake Dovecot: runs write their
// contents and manifest to the stage, back it up and commit the batch,
// as the copy pipeline does, so a restore reads back what a run wrote.
type rig struct {
	t          *testing.T
	p          Paths
	aid        string
	rs         *testutil.Restic
	dv         *testutil.Dovecot
	repo       restic.ArchiveRepo
	repoPath   string
	repoRoot   string
	stageDir   string // archive.stage_dir
	restoreDir string
	inv        inventory.Inventory
	bodies     map[string][]byte // sha -> the bytes a run stages for it
	snaps      []string          // snapshot ids, in run order
	minute     int
}

const (
	inboxA  = "c1a2b3c4d5e6f708192a3b4c5d6e7f80"
	sentA   = "d588773410aced6ade0d0000d23dd890"
	workA   = "e3b1c5d7f9a20416b8d0e2f4a6c8e0b2"
	subA    = "b4c6d8e0f2a41638b0d2e4f6a8c0e2d4"
	tragerA = "70ec6d1c11aced6a721000006811dde9"
	inboxB  = "a0a1a2a3a4a5a6a7a8a9aaabacadaeaf"
	reqID   = "20261106091200-4f2a9c1e0b3d5a7c9e1f2a4b"
)

func newRig(t *testing.T, version string) *rig {
	t.Helper()
	g := &rig{t: t, p: testPaths(t), aid: aid1, bodies: map[string][]byte{}}
	place(t, g.p, placed{aid: aid1, guid: guidA})
	g.rs = testutil.NewRestic(t)
	g.repoRoot = t.TempDir()
	g.repo, g.repoPath = g.newRepo(aid1)
	g.stageDir = filepath.Join(t.TempDir(), ".relical-archive")
	g.restoreDir = filepath.Join(g.p.State, "restore")
	if err := os.MkdirAll(g.restoreDir, 0o711); err != nil {
		t.Fatal(err)
	}
	g.dv = testutil.NewDovecot(t, version)
	for _, l := range []string{"alice@example.test", "bob@example.test", "carol@shop.example.test", "dave@other.example.test"} {
		g.dv.AddUser(l, -1)
	}
	g.inv = inventory.Inventory{Subscriptions: []inventory.Subscription{
		{ID: "17", Name: "example.test", MailDomains: []string{"example.test", "shop.example.test"}, PanelStatus: "active",
			Owner: &inventory.Owner{ID: "5", Login: "cust1", Type: "customer"},
			Archive: &inventory.Archive{Mode: "copy", AgeDays: 365, KeepFlagged: true, IntervalHours: 12, Domains: []inventory.ArchiveDomain{
				{ID: "17", GUID: guidA, Name: "example.test", State: "active", EnabledBy: []string{"plan"}, FrozenBy: []string{}},
				{ID: "23", GUID: guidB, Name: "shop.example.test", State: "active", EnabledBy: []string{"plan"}, FrozenBy: []string{}},
			}}},
		{ID: "40", Name: "other.example.test", MailDomains: []string{"other.example.test"}, PanelStatus: "active",
			Owner: &inventory.Owner{ID: "6", Login: "cust2", Type: "customer"}},
	}}
	checkSpace = func(uint64, uint64, ...string) error { return nil }
	t.Cleanup(func() {
		checkSpace = defaultCheckSpace
	})
	return g
}

// newRepo makes and initialises the repository of archive aid, whose key
// place made, at the rig's destination.
func (g *rig) newRepo(aid string) (restic.ArchiveRepo, string) {
	g.t.Helper()
	tg, err := destination.Build(config.Destination{Repository: g.repoRoot + "/{subscription}", ArchiveRepository: g.repoRoot + "/_archive/{archive}"},
		destination.RoleArchive, aid)
	if err != nil {
		g.t.Fatal(err)
	}
	key, err := keys.ArchiveKeyPath(g.p.Keys, aid)
	if err != nil {
		g.t.Fatal(err)
	}
	tmp := g.t.TempDir()
	repo, err := restic.NewArchiveRepo(tg, restic.ArchiveSettings{Bin: g.rs.Bin, PasswordFile: key, Host: "host.example.test",
		CacheDir: filepath.Join(tmp, "cache"), TmpDir: tmp, Env: g.rs.Env()})
	if err != nil {
		g.t.Fatal(err)
	}
	if err := repo.Init(context.Background()); err != nil {
		g.t.Fatal(err)
	}
	return repo, tg.Repository
}

// defaultCheckSpace is the real space check, put back after each test.
var defaultCheckSpace = checkSpace

// pattern is the locator pattern of the fake Dovecot's Maildirs.
func (g *rig) pattern() locator.Pattern {
	md := g.dv.Maildir("alice@example.test")
	return locator.Pattern(strings.Replace(md, "/example.test/alice/", "/{domain}/{mailbox}/", 1))
}

func (g *rig) env() RestoreEnv {
	return RestoreEnv{
		Paths: g.p, Inv: g.inv, Locator: g.pattern(), Dovecot: &dovecot.Client{Bin: g.dv.Bin, Env: g.dv.Env()}, Prefix: "INBOX.",
		StageDir: g.stageDir, RestoreDir: g.restoreDir,
		Repo: func(o keys.Owner) (RestoreRepo, error) { return g.repo, nil },
		Now:  func() time.Time { return t0.Add(6 * time.Hour) },
	}
}

// body registers a message's bytes and returns their SHA-256.
func (g *rig) body(text string) string {
	b := []byte(text)
	h := sha256.Sum256(b)
	s := hex.EncodeToString(h[:])
	g.bodies[s] = b
	return s
}

// content is the content line of a registered body.
func (g *rig) content(sha string) *manifest.Content {
	return &manifest.Content{SHA: sha, Size: uint64(len(g.bodies[sha]))}
}

// add is the add line of a registered body.
func (g *rig) add(fguid string, uid uint32, sha string, recv int64, flags string) *manifest.Add {
	return &manifest.Add{FGUID: fguid, UID: uid, GUID: fmt.Sprintf("%s.%d.%s.fake", fguid[:6], uid, sha[:8]), SHA: sha, Size: uint64(len(g.bodies[sha])), Recv: recv, Flags: flags}
}

func mailboxLine(mbx uint32, local, inbox string) *manifest.Mailbox {
	return &manifest.Mailbox{Mbx: mbx, Local: local, InboxGUID: inbox}
}

func folderLine(mbx uint32, fguid, name string, uidv uint32) *manifest.Folder {
	return &manifest.Folder{Mbx: mbx, FGUID: fguid, UIDValidity: uidv, Name: name}
}

// run is one archive run of one batch: the contents its content lines
// name are staged (with the bytes registered for them), the manifest
// written, the stage backed up and the batch committed. It returns the
// snapshot id.
func (g *rig) run(rid string, lines ...manifest.Line) string {
	g.t.Helper()
	ctx := context.Background()
	w := index.NewWriter(g.p.Index(g.aid))
	g.minute++
	start := t0.Add(time.Duration(g.minute) * time.Minute)
	rseq, err := w.StartRun(rid, start.Unix())
	if err != nil {
		g.t.Fatal(err)
	}
	stage := filepath.Join(g.stageDir, g.aid, "stage")
	os.RemoveAll(stage)
	if err := os.MkdirAll(stage, 0o700); err != nil {
		g.t.Fatal(err)
	}
	kind := manifest.KindEvents
	for _, l := range lines {
		if c, ok := l.(*manifest.Content); ok {
			kind = manifest.KindContent
			p := filepath.Join(stage, "c", c.SHA[:2], c.SHA)
			os.MkdirAll(filepath.Dir(p), 0o700)
			if err := os.WriteFile(p, g.bodies[c.SHA], 0o600); err != nil {
				g.t.Fatal(err)
			}
		}
	}
	prev := ""
	if len(g.snaps) > 0 {
		prev = g.snaps[len(g.snaps)-1]
	}
	h := manifest.Header{Format: manifest.ManifestFormat, Version: manifest.Version, AID: g.aid, Binding: guidA, Domain: "example.test",
		DomainID: "17", SubscriptionID: "17", RID: rid, Batch: 1, Rseq: rseq, Kind: kind, Prev: prev,
		Created: start.UTC().Format(time.RFC3339), ServerID: "host.example.test", Relical: "0.3.0"}
	mf := filepath.Join(stage, manifest.ManifestName)
	mw, err := manifest.Create(mf, h)
	if err != nil {
		g.t.Fatal(err)
	}
	for _, l := range lines {
		if err := mw.Write(l); err != nil {
			g.t.Fatal(err)
		}
	}
	if _, err := mw.Close(); err != nil {
		g.t.Fatal(err)
	}
	b, err := g.repo.BackupDir(ctx, stage, []string{"aid:" + g.aid, "rid:" + rid + ".1", "kind:" + kind})
	if err != nil {
		g.t.Fatal(err)
	}
	id, err := index.ParseSnapID(b.Summary.SnapshotID)
	if err != nil {
		g.t.Fatal(err)
	}
	if _, err := w.CommitBatch(index.Batch{Snapshot: id, Time: start.Unix(), Manifest: mf}); err != nil {
		g.t.Fatal(err)
	}
	if err := w.EndRun(rseq, start.Add(30*time.Second).Unix(), index.RunOK, true); err != nil {
		g.t.Fatal(err)
	}
	g.snaps = append(g.snaps, b.Summary.SnapshotID)
	return b.Summary.SnapshotID
}

// rid is the run id of run n.
func rid(n int) string { return "r20261106T03" + twoDigits(n) + "00Z-00000" + string(rune('0'+n%10)) }

func twoDigits(n int) string {
	return string(rune('0'+n/10%10)) + string(rune('0'+n%10))
}

// targetFiles lists the message files below the target folder of login,
// by folder name below INBOX: name -> base names, sorted.
func (g *rig) targetFiles(login, folder string) []string {
	g.t.Helper()
	var out []string
	for _, f := range g.dv.Files(login, folder) {
		out = append(out, f.Base+":"+f.Flags)
	}
	sort.Strings(out)
	return out
}

// bodiesIn returns the bodies of the files in folder, sorted.
func (g *rig) bodiesIn(login, folder string) []string {
	g.t.Helper()
	var out []string
	for _, f := range g.dv.Files(login, folder) {
		b, err := os.ReadFile(f.Path)
		if err != nil {
			g.t.Fatal(err)
		}
		out = append(out, string(b))
	}
	sort.Strings(out)
	return out
}
