package archive

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
)

const (
	recv1 = int64(1700000000)
	recv2 = int64(1710000000)
	recv3 = int64(1720000000)
	recv4 = int64(1730000000)
)

// base archives alice (mailbox 1) in two runs. Run 1: INBOX m1, Sent m2,
// Work m3 (flagged) and m1 again (a copy, another GUID). Run 2 (events
// only): m1 moved by the user from INBOX to Sent, and m3's flag cleared.
func (g *rig) base() (m1, m2, m3 string) {
	m1, m2, m3 = g.body("message one\n"), g.body("message two\n"), g.body("message three\n")
	g.run(rid(1),
		mailboxLine(1, "alice", inboxA),
		folderLine(1, inboxA, "INBOX", 1), folderLine(1, sentA, "INBOX.Sent", 1), folderLine(1, workA, "INBOX.Work", 1),
		g.content(m1), g.content(m2), g.content(m3),
		g.add(inboxA, 1, m1, recv1, "S"), g.add(sentA, 1, m2, recv2, "S"), g.add(workA, 1, m3, recv3, "FS"), g.add(workA, 2, m1, recv1, ""),
	)
	g.run(rid(2),
		&manifest.Gone{FGUID: inboxA, UID: 1, Why: manifest.WhyMailbox}, g.add(sentA, 2, m1, recv1, "S"),
		&manifest.Flags{FGUID: workA, UID: 1, Flags: "S"},
	)
	return
}

func (g *rig) restore(req RestoreRequest) (*RestoreResult, error) {
	g.t.Helper()
	if req.Request == "" {
		req.Request = reqID
	}
	if req.Domain == "" && req.AID == "" {
		req.Domain = "example.test"
	}
	if req.Mbx == 0 {
		req.Mbx = 1
	}
	return Restore(context.Background(), g.env(), req)
}

const (
	sameTarget  = "INBOX.Restored archive 2026-11-06 4f2a9c1e"
	otherTarget = "INBOX.Restored archive of alice 2026-11-06 4f2a9c1e"
)

func folderCounts(res *RestoreResult) map[string][2]int {
	out := map[string][2]int{}
	for _, f := range res.Folders {
		out[f.Name] = [2]int{f.Staged, f.Imported}
	}
	return out
}

// Everything: every distinct content once, in the folder of its newest
// instance; the copy of m1 under another GUID comes back once.
func TestRestoreEverythingOnceInTheNewestFolder(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Error != "" || res.RestoredTo != sameTarget || res.Messages != 3 || len(res.NotRestored) != 0 || res.Snapshots != 1 {
		t.Fatalf("%+v", res)
	}
	want := map[string][2]int{sameTarget + ".Sent": {2, 2}, sameTarget + ".Work": {1, 1}}
	if got := folderCounts(res); !reflect.DeepEqual(got, want) {
		t.Errorf("folders %v, want %v", got, want)
	}
	if got := g.bodiesIn("alice@example.test", sameTarget+".Sent"); !reflect.DeepEqual(got, []string{"message one\n", "message two\n"}) {
		t.Errorf("Sent holds %q", got)
	}
	if got := g.bodiesIn("alice@example.test", sameTarget+".Work"); !reflect.DeepEqual(got, []string{"message three\n"}) {
		t.Errorf("Work holds %q", got)
	}
	if !reflect.DeepEqual(res.From, []string{"alice@example.test"}) || res.Domain != "example.test" || res.DomainTarget != "example.test" ||
		res.Mailbox != "alice" || res.Unit != "archive" || res.Archive != aid1 {
		t.Errorf("%+v", res)
	}
	if entries, _ := os.ReadDir(g.restoreDir); len(entries) != 0 {
		t.Errorf("the stage was left behind: %v", entries)
	}
}

// File names are generated, unique in the stage, carry the size and the
// last recorded flags, and the mtime is the received date. Dovecot keeps
// a stage file's name as the imported message's GUID and gives the file
// a name of its own (C18), so the GUID is checked.
func TestRestoreGeneratesUniqueFileNames(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{AsAt: rid(1)}}); err != nil {
		t.Fatal(err)
	}
	nameRE := regexp.MustCompile(`^([0-9]+)\.R([0-9]+)\.relical,S=([0-9]+)$`)
	seen := map[string]bool{}
	for _, folder := range []string{".INBOX", ".Sent", ".Work"} {
		for _, f := range g.dv.Files("alice@example.test", sameTarget+folder) {
			guid, err := dovecotmodel.GUIDOf(g.dv.Dir("alice@example.test", sameTarget+folder), f.Base)
			if err != nil {
				t.Fatal(err)
			}
			m := nameRE.FindStringSubmatch(guid)
			if m == nil {
				t.Fatalf("message GUID %q (file %q) is not a generated stage name", guid, f.Base)
			}
			if seen[m[2]] {
				t.Errorf("number %s used twice", m[2])
			}
			seen[m[2]] = true
			if m[1] != itoa(f.MTime) {
				t.Errorf("%s: mtime %d", f.Base, f.MTime)
			}
			if m[3] != itoa(f.Size) {
				t.Errorf("%s: size %d", f.Base, f.Size)
			}
		}
	}
	if len(seen) != 4 {
		t.Errorf("%d files", len(seen))
	}
	// Work's m3 had its flag cleared in run 2: the last flags are restored.
	for _, f := range g.dv.Files("alice@example.test", sameTarget+".Work") {
		if f.Size == int64(len("message three\n")) && f.Flags != "S" {
			t.Errorf("m3 has flags %q", f.Flags)
		}
	}
}

func itoa(v int64) string { return strconv.FormatInt(v, 10) }

// As after run 1: exactly the instances live after it, each in its
// folder, so m1 comes back twice (INBOX and Work), and the move of run 2
// is not seen.
func TestRestoreAsAfterARun(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	res, err := g.restore(RestoreRequest{Into: "bob@example.test", Scope: Scope{AsAt: rid(1)}})
	if err != nil {
		t.Fatal(err)
	}
	want := map[string][2]int{otherTarget + ".INBOX": {1, 1}, otherTarget + ".Sent": {1, 1}, otherTarget + ".Work": {2, 2}}
	if got := folderCounts(res); !reflect.DeepEqual(got, want) || res.Messages != 4 || res.RestoredTo != otherTarget {
		t.Errorf("folders %v, want %v (%+v)", got, want, res)
	}
	// After run 2: m1 in Sent (moved), not in INBOX.
	g.dv.DeleteFolder("bob@example.test", otherTarget)
	res, err = g.restore(RestoreRequest{Into: "bob@example.test", Scope: Scope{AsAt: rid(2)}})
	if err != nil {
		t.Fatal(err)
	}
	want = map[string][2]int{otherTarget + ".Sent": {2, 2}, otherTarget + ".Work": {2, 2}}
	if got := folderCounts(res); !reflect.DeepEqual(got, want) {
		t.Errorf("after run 2: folders %v, want %v", got, want)
	}
	if _, err := g.restore(RestoreRequest{Into: "bob@example.test", Scope: Scope{AsAt: "r20261106T235900Z-abcdef"}, Request: "20261106091300-000000000000000000000001"}); err == nil ||
		!strings.Contains(err.Error(), "is not a run of archive") {
		t.Errorf("an unknown run: %v", err)
	}
}

// A folder by GUID: every content ever in it, under any of its names and
// any UIDVALIDITY it had; the INBOX lands as <target>.INBOX (A5).
func TestRestoreFolderByGUIDAcrossRenames(t *testing.T) {
	g := newRig(t, "2.3")
	m1, m2, _ := g.base()
	m4, m5 := g.body("message four\n"), g.body("message five\n")
	g.run(rid(3),
		&manifest.Rename{FGUID: sentA, Name: "INBOX.Gesendet"}, g.content(m4), g.add(sentA, 3, m4, recv4, ""),
	)
	// The UIDVALIDITY changes: the old instances are gone, a new one added.
	g.run(rid(4), folderLine(1, sentA, "INBOX.Gesendet", 2), g.content(m5), g.add(sentA, 1, m5, recv4, ""))
	res, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{FolderGUID: sentA}})
	if err != nil {
		t.Fatal(err)
	}
	if got := folderCounts(res); !reflect.DeepEqual(got, map[string][2]int{sameTarget + ".Gesendet": {4, 4}}) {
		t.Errorf("folders %v", got)
	}
	want := []string{"message five\n", "message four\n", "message one\n", "message two\n"}
	if got := g.bodiesIn("alice@example.test", sameTarget+".Gesendet"); !reflect.DeepEqual(got, want) {
		t.Errorf("%q", got)
	}
	_, _ = m1, m2

	g.dv.DeleteFolder("alice@example.test", sameTarget)
	res, err = g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{FolderGUID: inboxA}})
	if err != nil {
		t.Fatal(err)
	}
	if got := folderCounts(res); !reflect.DeepEqual(got, map[string][2]int{sameTarget + ".INBOX": {1, 1}}) {
		t.Errorf("INBOX: folders %v", got)
	}
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test", Request: "20261106091300-000000000000000000000001",
		Scope: Scope{FolderGUID: inboxB}}); err == nil || !strings.Contains(err.Error(), "is not a folder of mailbox 1") {
		t.Errorf("another mailbox's folder: %v", err)
	}
}

// The received-date filter keeps since <= received < before.
func TestRestoreDateRange(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	res, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{Since: recv2, Before: recv3}})
	if err != nil {
		t.Fatal(err)
	}
	if got := folderCounts(res); !reflect.DeepEqual(got, map[string][2]int{sameTarget + ".Sent": {1, 1}}) {
		t.Errorf("folders %v", got)
	}
	if got := g.bodiesIn("alice@example.test", sameTarget+".Sent"); !reflect.DeepEqual(got, []string{"message two\n"}) {
		t.Errorf("%q", got)
	}
	_, err = g.restore(RestoreRequest{Into: "alice@example.test", Request: "20261106091300-000000000000000000000001", Scope: Scope{Since: recv4}})
	if !errors.Is(err, errNothingSelected) {
		t.Errorf("an empty selection: %v", err)
	}
}

// Encoding by detection: Dovecot 2.3 (empty answer) gets modified UTF-7
// directory names and no -p; 2.4 ("yes") UTF-8 names and -p before "--";
// a config that cannot be read stops the restore before any download.
func TestRestoreEncodingByDetection(t *testing.T) {
	for _, version := range []string{"2.3", "2.4"} {
		t.Run(version, func(t *testing.T) {
			g := newRig(t, version)
			m := g.body("träger\n")
			g.run(rid(1), mailboxLine(1, "alice", inboxA), folderLine(1, inboxA, "INBOX", 1),
				folderLine(1, tragerA, "INBOX.Träger", 1), folderLine(1, workA, "INBOX.R&D.Projekte", 1),
				g.content(m), g.add(tragerA, 1, m, recv1, ""), g.add(workA, 1, m, recv2, ""))
			res, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{AsAt: rid(1)}})
			if err != nil {
				t.Fatal(err)
			}
			want := map[string][2]int{sameTarget + ".Träger": {1, 1}, sameTarget + ".R&D.Projekte": {1, 1}}
			if got := folderCounts(res); !reflect.DeepEqual(got, want) || res.Error != "" {
				t.Errorf("folders %v (%+v)", got, res)
			}
			var imp []string
			for _, c := range g.dv.Calls() {
				if testutil.CommandOf(c) == "import" {
					imp = c
				}
			}
			hasP := strings.Join(imp, " ")
			if version == "2.4" && !strings.Contains(hasP, "-p mailbox_list_utf8=yes --") {
				t.Errorf("2.4 import without -p before --: %q", imp)
			}
			if version == "2.3" && strings.Contains(hasP, "-p") {
				t.Errorf("2.3 import with -p: %q", imp)
			}
		})
	}
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.dv.ConfigFails(75)
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test"}); err == nil || !strings.Contains(err.Error(), "cannot tell whether Dovecot stores folder names in UTF-8") {
		t.Fatalf("config failing: %v", err)
	}
	if n := g.dv.CallsTo("import") + g.rs.CallsTo(g.repoPath, "restore"); n != 0 {
		t.Errorf("%d imports or restic restores after a failed detection", n)
	}
}

// Fixed vectors of the stage's directory names.
func TestStageDirNames(t *testing.T) {
	for _, c := range []struct {
		comps []string
		utf8  bool
		want  string
	}{
		{[]string{"Träger"}, false, ".Tr&AOQ-ger"},
		{[]string{"R&D"}, false, ".R&-D"},
		{[]string{"Projekte", "Übersicht"}, false, ".Projekte.&ANw-bersicht"},
		{[]string{"日本語"}, false, ".&ZeVnLIqe-"},
		{[]string{"Träger"}, true, ".Träger"},
		{[]string{"R&D", "Plain Folder"}, true, ".R&D.Plain Folder"},
		{nil, false, ""},
	} {
		if got := stageDir(c.comps, c.utf8); got != c.want {
			t.Errorf("%q utf8 %v: %q, want %q", c.comps, c.utf8, got, c.want)
		}
	}
}

// Folder names come from manifests: a name Dovecot refuses (D8), or one
// that would leave its directory, never reaches the stage.
func TestPlanFoldersRefusesBadNames(t *testing.T) {
	for _, name := range []string{"INBOX.a/b", "INBOX.a..b", "INBOX.~x", "INBOX..", "INBOX.x.", "Other.x", "INBOX.a\u0085b",
		"INBOX." + strings.Repeat("x", 256)} {
		sel := &selection{folders: map[index.GUID]string{{1}: name}}
		if _, err := planFolders(sel, "INBOX."); err == nil {
			t.Errorf("%q accepted", name)
		}
	}
	sel := &selection{folders: map[index.GUID]string{{1}: "INBOX", {2}: "INBOX.Work.Projects", {3}: "INBOX.Restored items", {4}: "INBOX.inbox"}}
	plan, err := planFolders(sel, "INBOX.")
	if err != nil {
		t.Fatal(err)
	}
	if plan[index.GUID{1}].key != "INBOX" || plan[index.GUID{2}].key != "Work.Projects" || plan[index.GUID{3}].key != "Restored items" ||
		plan[index.GUID{4}].key != "INBOX" {
		t.Errorf("%+v", plan)
	}
	// A namespace with separator "/": the levels are split on it.
	sel = &selection{folders: map[index.GUID]string{{1}: "Work/Projects", {2}: "Work.Old"}}
	if _, err := planFolders(sel, ""); err == nil {
		t.Error("a level with a dot accepted on a '.' namespace without a prefix")
	}
	plan, err = planFolders(&selection{folders: map[index.GUID]string{{1}: "INBOX/Work/Projects"}}, "INBOX/")
	if err != nil || plan[index.GUID{1}].key != "Work.Projects" {
		t.Errorf("%+v %v", plan, err)
	}
}

// Refusals before any download: frozen, held through --domain, quota,
// space; none runs restic or imports.
func TestRestoreRefusesBeforeAnyDownload(t *testing.T) {
	cases := map[string]struct {
		setup func(g *rig)
		req   RestoreRequest
		want  string
	}{
		"frozen archive": {func(g *rig) { setState(g, StateFrozen, "") }, RestoreRequest{Into: "alice@example.test"}, "is frozen"},
		"frozen in the inventory": {func(g *rig) { g.inv.Subscriptions[0].Archive.Domains[0].State = "frozen" }, RestoreRequest{Into: "alice@example.test"},
			"is frozen"},
		"frozen, by archive id": {func(g *rig) { setState(g, StateFrozen, "") }, RestoreRequest{AID: aid1, Into: "alice@example.test"}, "is frozen"},
		"frozen in the inventory, by archive id": {func(g *rig) { g.inv.Subscriptions[0].Archive.Domains[0].State = "frozen" },
			RestoreRequest{AID: aid1, Into: "alice@example.test"}, "is frozen"},
		"held, by domain": {func(g *rig) { setState(g, StateHeld, HeldOff) }, RestoreRequest{Into: "alice@example.test"}, "is held"},
		"quota": {func(g *rig) { g.dv.SetUser("alice@example.test", func(u *dovecotmodel.User) { u.QuotaKiB = 0 }) },
			RestoreRequest{Into: "alice@example.test"}, "would exceed the mailbox's quota"},
		"quota unreadable": {func(g *rig) {
			g.dv.SetUser("alice@example.test", func(u *dovecotmodel.User) { u.NoQuotaPlugin = true })
		},
			RestoreRequest{Into: "alice@example.test"}, "quota of alice@example.test cannot be read"},
		"space": {func(g *rig) {
			checkSpace = func(uint64, uint64, ...string) error { return errors.New("not enough free space for this restore") }
		}, RestoreRequest{Into: "alice@example.test"}, "not enough free space"},
		"not a mailbox of the subscription": {nil, RestoreRequest{Into: "dave@other.example.test"}, "is not a mailbox of subscription"},
		"no such mailbox":                   {nil, RestoreRequest{Into: "nobody@example.test"}, "is not a live mailbox"},
		"another account, no flags": {func(g *rig) { setState(g, StateHeld, HeldOff) }, RestoreRequest{AID: aid1, Into: "dave@other.example.test"},
			"--other-account-ok and --confirm-account cust1"},
		"another account, wrong login": {func(g *rig) { setState(g, StateHeld, HeldOff) },
			RestoreRequest{AID: aid1, Into: "dave@other.example.test", OtherAccountOK: true, ConfirmAccount: "cust2"}, "--confirm-account cust1"},
		"an active archive by id, outside its subscription": {nil,
			RestoreRequest{AID: aid1, Into: "dave@other.example.test", OtherAccountOK: true, ConfirmAccount: "cust1"}, "is not a mailbox of subscription example.test"},
		"not archived": {nil, RestoreRequest{Domain: "other.example.test", Into: "dave@other.example.test"}, "is not an archived domain"},
		"existing target": {func(g *rig) { g.dv.CreateFolder("alice@example.test", sameTarget+".Work") },
			RestoreRequest{Into: "alice@example.test"}, "already exists"},
		"retired into another archive, by archive id": {func(g *rig) {
			o, err := keys.ReadOwner(g.p.Keys, aid1)
			if err != nil {
				g.t.Fatal(err)
			}
			if err := o.Retire(t0, "admin", aid2); err != nil {
				g.t.Fatal(err)
			}
			if err := keys.RewriteOwner(g.p.Keys, o); err != nil {
				g.t.Fatal(err)
			}
		}, RestoreRequest{AID: aid1, Into: "alice@example.test"}, "archive " + aid1 + " was retired into " + aid2 + ": restore from that archive"},
	}
	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			g := newRig(t, "2.3")
			_, _, _ = g.base()
			before := g.rs.Calls()
			if c.setup != nil {
				c.setup(g)
			}
			res, err := g.restore(c.req)
			if err == nil || !strings.Contains(err.Error(), c.want) || res != nil {
				t.Fatalf("%v %+v, want %q", err, res, c.want)
			}
			if after := g.rs.Calls(); len(after) != len(before) {
				t.Errorf("restic ran: %v", after[len(before):])
			}
			if n := g.dv.CallsTo("import"); n != 0 {
				t.Errorf("%d imports", n)
			}
		})
	}
	// --ignore-quota restores past the quota.
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.dv.SetUser("alice@example.test", func(u *dovecotmodel.User) { u.QuotaKiB = 0 })
	if res, err := g.restore(RestoreRequest{Into: "alice@example.test", IgnoreQuota: true}); err != nil || res.Messages != 3 {
		t.Errorf("--ignore-quota: %v %+v", err, res)
	}
}

func setState(g *rig, state, reason string) {
	g.t.Helper()
	if err := index.NewWriter(g.p.Index(g.aid)).UpdateMeta(func(m *index.Meta) error {
		m.State, m.HeldReason = state, reason
		if state == StateHeld {
			m.HeldSince = t0.Unix()
		}
		return nil
	}); err != nil {
		g.t.Fatal(err)
	}
}

// An administrator restores a held archive by its id, into a mailbox of
// another account with both flags; the ledger records both accounts.
func TestRestoreHeldArchiveIntoAnotherAccount(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	setState(g, StateHeld, HeldOff)
	res, err := g.restore(RestoreRequest{AID: aid1, Into: "dave@other.example.test", OtherAccountOK: true, ConfirmAccount: "cust1"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Messages != 3 || res.RestoredTo != "INBOX.Restored archive of alice 2026-11-06 4f2a9c1e" || res.DomainTarget != "other.example.test" {
		t.Errorf("%+v", res)
	}
	var found bool
	for _, e := range ledger(t, g.p) {
		if e.Event == EventRestoreOtherAccount && e.AID == aid1 && e.From == "cust1" && e.To == "cust2" && e.Detail["request"] == reqID {
			found = true
		}
	}
	if !found {
		t.Errorf("no ledger line: %+v", ledger(t, g.p))
	}
}

// A damaged member: one content's bytes do not hash to its name, one
// cannot be read (restic exits 1 for it): both are named, the rest
// arrives, and the result is an error.
func TestRestoreDamagedMembersRestoreTheRest(t *testing.T) {
	g := newRig(t, "2.3")
	m1, m2, m3 := g.body("message one\n"), g.body("message two\n"), g.body("message three\n")
	good := g.body("message good\n")
	g.bodies[m2] = []byte("tampered\n")
	snap := g.run(rid(1), mailboxLine(1, "alice", inboxA), folderLine(1, workA, "INBOX.Work", 1),
		g.content(m1), g.content(m2), g.content(m3), g.content(good),
		&manifest.Add{FGUID: workA, UID: 1, GUID: "g1", SHA: m1, Size: 12, Recv: recv1},
		&manifest.Add{FGUID: workA, UID: 2, GUID: "g2", SHA: m2, Size: 9, Recv: recv1},
		&manifest.Add{FGUID: workA, UID: 3, GUID: "g3", SHA: m3, Size: 14, Recv: recv1},
		&manifest.Add{FGUID: workA, UID: 4, GUID: "g4", SHA: good, Size: 13, Recv: recv1})
	stage := filepath.Join(g.stageDir, aid1, "stage")
	g.rs.CorruptBlob(g.repoPath, g.rs.BlobOf(g.repoPath, snap, stage+"/c/"+m3[:2]+"/"+m3))
	res, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{FolderGUID: workA}})
	if err != nil {
		t.Fatal(err)
	}
	want := []NotRestored{{SHA: m2, Reason: NotRestoredMismatch}, {SHA: m3, Reason: NotRestoredMissing}}
	sort.Slice(want, func(i, j int) bool { return want[i].SHA < want[j].SHA })
	if !reflect.DeepEqual(res.NotRestored, want) {
		t.Errorf("not restored %+v, want %+v", res.NotRestored, want)
	}
	if got := folderCounts(res); !reflect.DeepEqual(got, map[string][2]int{sameTarget + ".Work": {2, 2}}) || res.Messages != 2 {
		t.Errorf("folders %v", got)
	}
	if !strings.HasPrefix(res.Error, "2 of 4 messages were not restored: ") || !strings.HasSuffix(res.Error, "; the other 2 are in "+sameTarget) {
		t.Errorf("error %q", res.Error)
	}
	if got := g.bodiesIn("alice@example.test", sameTarget+".Work"); !reflect.DeepEqual(got, []string{"message good\n", "message one\n"}) {
		t.Errorf("%q", got)
	}
}

// A folder that comes back short fails the restore and keeps what
// arrived: the target is not removed (unlike the backup restore).
func TestRestoreShortfallKeepsWhatArrived(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.dv.Fault(dovecotmodel.Fault{Command: "import", Exit: 0})
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(res.Error, "the import brought back fewer messages than were staged: \""+sameTarget+".Sent\" 0 of 2, \""+sameTarget+".Work\" 0 of 1") {
		t.Errorf("error %q", res.Error)
	}
	if n := g.dv.CallsTo("mailbox delete"); n != 0 {
		t.Errorf("the target was removed (%d deletes)", n)
	}
}

// Every restic restore reads one snapshot with include lines relative to
// the stage, through a fresh cache; the restore writes no index.
func TestRestoreReadsBackRelativeAndWritesNoIndex(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	m4 := g.body("message four\n")
	g.run(rid(3), g.content(m4), g.add(sentA, 3, m4, recv4, ""))
	idx := g.p.Index(aid1)
	before := fileSum(t, idx)
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil || res.Messages != 4 || res.Snapshots != 2 {
		t.Fatalf("%v %+v", err, res)
	}
	stage := strings.TrimPrefix(filepath.Join(g.stageDir, aid1, "stage"), "/")
	n := 0
	for _, c := range g.rs.Calls() {
		if testutil.ResticCommand(c.Argv) != "restore" {
			continue
		}
		n++
		joined := strings.Join(c.Argv, " ")
		if !strings.Contains(joined, ":"+stage+" --target ") || !strings.Contains(joined, "--include-file") {
			t.Errorf("restore argv %q", c.Argv)
		}
		if strings.Contains(joined, "--cache-dir "+filepath.Join(t.TempDir(), "cache")) {
			t.Errorf("restore through the archive's cache: %q", c.Argv)
		}
	}
	if n != 2 {
		t.Errorf("%d restic restores, want one per snapshot", n)
	}
	if after := fileSum(t, idx); after != before {
		t.Error("the restore changed the index")
	}
	// Restic calls of one restore: list snapshots, snapshots, and one
	// restore per snapshot.
	if l, s := g.rs.CallsTo(g.repoPath, "list snapshots"), g.rs.CallsTo(g.repoPath, "snapshots"); l != 1 || s != 1 {
		t.Errorf("list snapshots %d, snapshots %d", l, s)
	}
}

func fileSum(t *testing.T, p string) [32]byte {
	t.Helper()
	b, err := os.ReadFile(p)
	if err != nil {
		t.Fatal(err)
	}
	return sha256.Sum256(b)
}

// A lost content is restored when its snapshot is in a clean listing; a
// content whose snapshot the repository no longer lists is named.
func TestRestoreLostAndMissingSnapshots(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	first, err := index.ParseSnapID(g.snaps[0])
	if err != nil {
		t.Fatal(err)
	}
	if _, err := index.NewWriter(g.p.Index(aid1)).MarkLost([]index.SnapID{first}, nil, nil); err != nil {
		t.Fatal(err)
	}
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil || res.Messages != 3 || res.Error != "" {
		t.Fatalf("a lost content in a clean listing: %v %+v", err, res)
	}

	// The listing is not clean (a snapshot file cannot be read): a lost
	// content is not read.
	m4 := g.body("message four\n")
	g.run(rid(3), g.content(m4), g.add(sentA, 3, m4, recv4, ""))
	g.rs.MakeUnreadable(g.repoPath, g.snaps[1])
	g.dv.DeleteFolder("alice@example.test", sameTarget)
	res, err = g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.NotRestored) != 3 || res.NotRestored[0].Reason != NotRestoredUnreadable || res.Messages != 1 {
		t.Errorf("an unclean listing: %+v", res)
	}
	g.rs.MakeReadable(g.repoPath, g.snaps[1])

	// The snapshot is gone from the repository.
	g.rs.DropSnapshot(g.repoPath, g.snaps[0])
	g.dv.DeleteFolder("alice@example.test", sameTarget)
	res, err = g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.NotRestored) != 3 || res.NotRestored[0].Reason != NotRestoredNoSnapshot || res.Messages != 1 ||
		!strings.Contains(res.Error, "their snapshots are not in the repository") {
		t.Errorf("a dropped snapshot: %+v", res)
	}
	// Nothing at all can be fetched: nothing is imported.
	g.rs.DropSnapshot(g.repoPath, g.snaps[2])
	g.dv.DeleteFolder("alice@example.test", sameTarget)
	imports := g.dv.CallsTo("import")
	res, err = g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil || !strings.HasSuffix(res.Error, "; nothing was imported") || g.dv.CallsTo("import") != imports {
		t.Errorf("nothing fetched: %v %+v", err, res)
	}
}

// A snapshot that "list snapshots" names but "snapshots --json" leaves
// out (its file cannot be read) is restored from the archive's stage
// directory; restic cannot load it and exits 1 with a fatal error, so its
// contents were never read: "snapshot could not be read", never "missing
// from snapshot". The other snapshots' mail arrives.
func TestRestoreOfASnapshotTheListingLeavesOutIsUnreadable(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	m4 := g.body("message four\n")
	g.run(rid(3), g.content(m4), g.add(sentA, 3, m4, recv4, ""))
	g.rs.MakeUnreadable(g.repoPath, g.snaps[2])
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if want := []NotRestored{{SHA: m4, Reason: NotRestoredUnreadable}}; !reflect.DeepEqual(res.NotRestored, want) {
		t.Errorf("not restored %+v, want %+v", res.NotRestored, want)
	}
	if res.Messages != 3 || !strings.Contains(res.Error, "1 of 4 messages were not restored: their snapshots could not be read") {
		t.Errorf("%+v", res)
	}
}

// A snapshot that goes between the listing and its restore: restic exits
// 1 with a fatal error, and every content of that snapshot is "snapshot
// could not be read".
func TestRestoreFatalExit1IsUnreadableNotMissing(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.rs.Fault(resticmodel.Fault{Command: "restore", Exit: 1, Stderr: "Fatal: failed to find snapshot: no matching ID found for prefix \"" + g.snaps[0][:8] + "\"", Times: 1})
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if len(res.NotRestored) != 3 || res.Messages != 0 {
		t.Fatalf("%+v", res)
	}
	for _, n := range res.NotRestored {
		if n.Reason != NotRestoredUnreadable {
			t.Errorf("%+v, want %q", n, NotRestoredUnreadable)
		}
	}
	if !strings.HasSuffix(res.Error, "their snapshots could not be read; nothing was imported") {
		t.Errorf("error %q", res.Error)
	}
}

// The created folders are registered as exempt files under the target
// domain's GUID, whichever archive the mail came from.
func TestRestoreRegistersExemptFoldersOfTheTargetDomain(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	res, err := g.restore(RestoreRequest{Into: "carol@shop.example.test"})
	if err != nil {
		t.Fatal(err)
	}
	dir := g.p.ExemptDir(guidB)
	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatal(err)
	}
	var want []string
	for _, f := range res.Folders {
		want = append(want, g.dv.FolderGUID("carol@shop.example.test", f.Name)+".json")
	}
	sort.Strings(want)
	var got []string
	for _, e := range entries {
		got = append(got, e.Name())
		b, err := os.ReadFile(filepath.Join(dir, e.Name()))
		if err != nil {
			t.Fatal(err)
		}
		var ex exemptFile
		dec := json.NewDecoder(strings.NewReader(string(b)))
		dec.DisallowUnknownFields()
		if err := dec.Decode(&ex); err != nil || ex.FGUID+".json" != e.Name() || ex.Mailbox != "carol" || ex.Restore != reqID || ex.Created == "" {
			t.Errorf("%s: %s %v", e.Name(), b, err)
		}
	}
	if !reflect.DeepEqual(got, want) || len(got) != 2 {
		t.Errorf("exempt files %v, want %v", got, want)
	}
	if _, err := os.Stat(g.p.ExemptDir(guidA)); !os.IsNotExist(err) {
		t.Errorf("an exempt directory for the source domain: %v", err)
	}
}

// The target mailbox's lock: held by another restore or a removal, the
// restore waits and then refuses before anything is read.
func TestRestoreWaitsForTheMailboxLock(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	old := MailboxLockWait
	MailboxLockWait = 200 * time.Millisecond
	t.Cleanup(func() { MailboxLockWait = old })
	unlock, err := job.LockMailbox(context.Background(), g.p.State, "alice@example.test", 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unlock()
	before := len(g.rs.Calls())
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test"}); !errors.Is(err, job.ErrMailboxBusy) {
		t.Fatalf("%v", err)
	}
	if len(g.rs.Calls()) != before || g.dv.CallsTo("import") != 0 {
		t.Error("the restore went on")
	}
}

// A purge holds use.lock alone: a restore waits, then refuses.
func TestRestoreWaitsForAPurge(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	old := UseLockWait
	UseLockWait = 200 * time.Millisecond
	t.Cleanup(func() { UseLockWait = old })
	l, err := takeLock(g.p.UsePath(aid1), 0, "use.lock", privateDir)
	if err != nil {
		t.Fatal(err)
	}
	defer l.release()
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test"}); !errors.Is(err, ErrBusy) {
		t.Fatalf("%v", err)
	}
}

// A binding two archives carry: by domain refused, by archive id allowed.
func TestRestoreOfADuplicatedBinding(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	place(t, g.p, placed{aid: aid2, guid: guidA})
	if _, err := g.restore(RestoreRequest{Into: "alice@example.test"}); err == nil || !strings.Contains(err.Error(), "all carry domain example.test") {
		t.Fatalf("%v", err)
	}
	if res, err := g.restore(RestoreRequest{AID: aid1, Into: "alice@example.test"}); err != nil || res.Messages != 3 {
		t.Errorf("by archive id: %v %+v", err, res)
	}
}

func TestValidMailLogin(t *testing.T) {
	for s, want := range map[string]bool{
		"alice@example.test": true, "a.b+c-d_e@shop.example.test": true, "bob": false, "@example.test": false,
		"-x@example.test": false, "Alice@example.test": false, "alice@": false, "alice@-x": false, "al ice@example.test": false,
	} {
		if got := ValidMailLogin(s); got != want {
			t.Errorf("%q: %v", s, got)
		}
	}
}

// A restore into a mailbox of a domain whose archiving is off registers
// its folders as exempt under that domain's GUID, which the inventory's
// domains_off gives by name (plan 5.5 step 9: the directory exists
// whether or not the target domain is archived), so the folders stay
// protected when archiving is switched on later, whatever they are
// renamed to.
func TestRestoreIntoADomainWithArchivingOffRegistersExempt(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	setState(g, StateHeld, HeldOff)
	g.inv.DomainsOff = []inventory.DomainOff{{GUID: guidC, Name: "other.example.test", OffBy: []string{}},
		{GUID: "6a7b8c9d-0e1f-4a2b-8c3d-4e5f6a7b8c9d", Name: "unrelated.example.test", OffBy: []string{"admin"}}}
	res, err := g.restore(RestoreRequest{AID: aid1, Into: "dave@other.example.test", OtherAccountOK: true, ConfirmAccount: "cust1"})
	if err != nil || res.Error != "" || res.Messages != 3 {
		t.Fatalf("%v %+v", err, res)
	}
	entries, err := os.ReadDir(g.p.ExemptDir(guidC))
	if err != nil || len(entries) != 2 {
		t.Fatalf("exempt files %v %v, want one per created folder", entries, err)
	}
	var e exemptFile
	b, err := os.ReadFile(filepath.Join(g.p.ExemptDir(guidC), entries[0].Name()))
	if err != nil || json.Unmarshal(b, &e) != nil || e.Mailbox != "dave" || e.Restore != reqID {
		t.Errorf("%s %v", b, err)
	}
	// A domains_off that cannot be used names no GUID: nothing is
	// registered, and the folders keep their generated names' protection.
	g.dv.DeleteFolder("dave@other.example.test", otherTarget)
	if err := os.RemoveAll(g.p.ExemptDir(guidC)); err != nil {
		t.Fatal(err)
	}
	g.inv.DomainsOffInvalid = "domains_off cannot be used: domains_off[0].off_by: not a list"
	if res, err := g.restore(RestoreRequest{AID: aid1, Into: "dave@other.example.test", OtherAccountOK: true, ConfirmAccount: "cust1"}); err != nil || res.Messages != 3 {
		t.Fatalf("%v %+v", err, res)
	}
	if _, err := os.Stat(g.p.ExemptDir(guidC)); !os.IsNotExist(err) {
		t.Errorf("registered from an unusable domains_off: %v", err)
	}
}

// A failed import removes the partial folder and restores nothing; the
// folders below the target are deleted deepest first.
func TestRestoreFailedImportRemovesThePartialFolder(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	m5 := g.body("message five\n")
	g.run(rid(3), folderLine(1, subA, "INBOX.Work.Sub", 1), g.content(m5), g.add(subA, 1, m5, recv4, ""))
	g.dv.Fault(dovecotmodel.Fault{Command: "import", Exit: 75, Run: true, Stderr: "doveadm(alice@example.test): Error: temporary failure"})
	res, err := g.restore(RestoreRequest{Into: "alice@example.test"})
	if err == nil || res != nil || !strings.Contains(err.Error(), "the partial folder \""+sameTarget+"\" was removed, so nothing was restored") {
		t.Fatalf("%v %+v", err, res)
	}
	// doveadm import creates only the folders below the target: each is
	// removed.
	var deleted []string
	for _, argv := range g.dv.Calls() {
		if testutil.CommandOf(argv) == "mailbox delete" {
			deleted = append(deleted, argv[len(argv)-1])
		}
	}
	if len(deleted) != 3 || deleted[0] != sameTarget+".Work.Sub" {
		t.Errorf("mailbox deletes %q, want one per created folder, %q first", deleted, sameTarget+".Work.Sub")
	}
	for _, f := range []string{sameTarget, sameTarget + ".Sent", sameTarget + ".Work", sameTarget + ".Work.Sub"} {
		if _, err := os.Stat(g.dv.Dir("alice@example.test", f)); !os.IsNotExist(err) {
			t.Errorf("%s is left behind: %v", f, err)
		}
	}
	if entries, _ := os.ReadDir(g.restoreDir); len(entries) != 0 {
		t.Errorf("the stage was left behind: %v", entries)
	}
}

// As at a run, one content held twice under different received dates
// comes back twice, each file with its own received date as its mtime.
func TestRestoreAsAtKeepsEachInstancesReceivedDate(t *testing.T) {
	g := newRig(t, "2.3")
	m := g.body("message twice\n")
	g.run(rid(1), mailboxLine(1, "alice", inboxA), folderLine(1, inboxA, "INBOX", 1), folderLine(1, workA, "INBOX.Work", 1),
		g.content(m), g.add(inboxA, 1, m, recv1, ""), g.add(workA, 1, m, recv2, ""))
	res, err := g.restore(RestoreRequest{Into: "alice@example.test", Scope: Scope{AsAt: rid(1)}})
	if err != nil || res.Error != "" || res.Messages != 2 {
		t.Fatalf("%v %+v", err, res)
	}
	for folder, want := range map[string]int64{sameTarget + ".INBOX": recv1, sameTarget + ".Work": recv2} {
		files := g.dv.Files("alice@example.test", folder)
		if len(files) != 1 || files[0].MTime != want {
			t.Errorf("%s: %+v, want one file with mtime %d", folder, files, want)
		}
	}
}

// The folders' status fails once after the import: it is read again, and
// the restored folders are registered as exempt.
func TestRestoreStatusFailingOnceStillRegistersExempt(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.dv.Fault(dovecotmodel.Fault{Command: "mailbox status", Login: "carol@shop.example.test", Exit: 75, Times: 1})
	res, err := g.restore(RestoreRequest{Into: "carol@shop.example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if res.Error != "" || res.Messages != 3 || len(res.Folders) != 2 {
		t.Fatalf("%+v", res)
	}
	entries, err := os.ReadDir(g.p.ExemptDir(guidB))
	if err != nil || len(entries) != 2 {
		t.Errorf("exempt files %v %v, want 2", entries, err)
	}
}

// The folders' status cannot be read at all after the import: the mail
// stays, and the error says the folders are not registered as exempt.
func TestRestoreStatusFailingSaysTheFoldersAreNotExempt(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.dv.Fault(dovecotmodel.Fault{Command: "mailbox status", Login: "carol@shop.example.test", Exit: 75})
	res, err := g.restore(RestoreRequest{Into: "carol@shop.example.test"})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(res.Error, "the import ran, but its folders could not be counted") ||
		!strings.Contains(res.Error, "the restored folders in "+otherTarget+" are not registered as exempt from removal") {
		t.Errorf("error %q", res.Error)
	}
	if got := g.bodiesIn("carol@shop.example.test", otherTarget+".Sent"); len(got) != 2 {
		t.Errorf("Sent holds %q", got)
	}
	if _, err := os.Stat(g.p.ExemptDir(guidB)); !os.IsNotExist(err) {
		t.Errorf("an exempt directory: %v", err)
	}
}
