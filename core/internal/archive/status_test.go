package archive

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
	bolt "go.etcd.io/bbolt"
)

func TestArchivePointsListsFoldersAndRuns(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.run(rid(3), &manifest.Rename{FGUID: sentA, Name: "INBOX.Gesendet"})
	pts, err := ArchivePoints(g.p, aid1, 1)
	if err != nil {
		t.Fatal(err)
	}
	want := Points{Archive: aid1, Mbx: 1, Logins: []string{"alice@example.test"},
		Folders: []PointFolder{
			{GUID: inboxA, Names: []string{"INBOX"}, Messages: 1, Live: true},
			{GUID: sentA, Names: []string{"INBOX.Sent", "INBOX.Gesendet"}, Messages: 2, Live: true},
			{GUID: workA, Names: []string{"INBOX.Work"}, Messages: 2, Live: true},
		},
		// Run 3 only renamed a folder: no message changed.
		Runs: []PointRun{{Run: rid(2), Time: "2026-11-06T03:07:30Z"}, {Run: rid(1), Time: "2026-11-06T03:06:30Z"}},
	}
	if !reflect.DeepEqual(pts, want) {
		t.Errorf("%+v\nwant %+v", pts, want)
	}
	if _, err := ArchivePoints(g.p, aid1, 9); err == nil || !strings.Contains(err.Error(), "no mailbox 9") {
		t.Errorf("%v", err)
	}
}

// The newest PointsNewest runs, then the last run of each earlier month.
func TestPointRunsKeepsTheLastOfEachEarlierMonth(t *testing.T) {
	var runs []index.Run
	start := time.Date(2025, 1, 1, 0, 0, 0, 0, time.UTC)
	for i := 0; i < 1000; i++ {
		at := start.Add(time.Duration(i) * 12 * time.Hour)
		runs = append(runs, index.Run{Rseq: uint32(i + 1), RID: "r" + at.Format("20060102T150405Z") + "-000000", Start: at.Unix(), End: at.Unix()})
	}
	got := pointRuns(runs)
	if got[0].Run != runs[999].RID || got[PointsNewest-1].Run != runs[1000-PointsNewest].RID {
		t.Fatalf("newest %s, 400th %s", got[0].Run, got[PointsNewest-1].Run)
	}
	months := map[string]bool{}
	for _, r := range got[:PointsNewest] {
		months[r.Time[:7]] = true
	}
	older := got[PointsNewest:]
	for i, r := range older {
		m := r.Time[:7]
		if months[m] {
			t.Errorf("month %s listed twice (%s)", m, r.Run)
		}
		months[m] = true
		if i == len(older)-1 && r.Run != runs[61].RID {
			t.Errorf("the oldest month's last run is %s, want %s", r.Run, runs[61].RID)
		}
	}
	if got[len(got)-1].Time[:7] != "2025-01" {
		t.Errorf("the oldest month is missing: %s", got[len(got)-1].Time)
	}
}

func TestArchiveStatus(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	w := index.NewWriter(g.p.Index(aid1))
	if err := w.UpdateMeta(func(m *index.Meta) error { m.IntervalSeen, m.BehindBytes = 12, 1024; return nil }); err != nil {
		t.Fatal(err)
	}
	raised := t0.Add(time.Hour).Unix()
	id, err := w.Alarm(index.Alarm{Kind: index.AlarmIntegrity, Raised: raised, Detail: json.RawMessage(`{"detail":"3 contents failed read-back"}`)})
	if err != nil {
		t.Fatal(err)
	}
	if err := w.SetGrace(&index.Grace{Created: t0.Unix(), Due: t0.Add(24 * time.Hour).Unix(), Messages: 9, Bytes: 900}); err != nil {
		t.Fatal(err)
	}
	st, err := ArchiveStatus(g.p, aid1, 365)
	if err != nil {
		t.Fatal(err)
	}
	if st.Archive != aid1 || st.Domain != (DomainRef{ID: "17", Name: "example.test", GUID: guidA}) || st.Subscription != (SubscriptionRef{ID: "17", Name: "example.test"}) ||
		st.State != StateActive || st.Mode != "copy-delete" || st.HeldSince != nil || st.PurgeDue != nil {
		t.Errorf("%+v", st)
	}
	if st.Messages != 5 || st.Contents != 3 || st.PendingBatches != 0 || st.ConfirmedPercent != 0 || st.BehindBytes != 1024 {
		t.Errorf("counts %+v", st)
	}
	if st.IntervalHours == nil || *st.IntervalHours != 12 || st.NextDue == nil || *st.NextDue != "2026-11-06T14:37:00Z" {
		t.Errorf("interval %v next due %v", st.IntervalHours, st.NextDue)
	}
	if st.Grace == nil || *st.Grace != (StatusGrace{Due: "2026-11-07T03:05:00Z", Messages: 9, Bytes: 900}) {
		t.Errorf("grace %+v", st.Grace)
	}
	if !reflect.DeepEqual(st.Alarms, []StatusAlarm{{ID: id, Kind: "integrity", Raised: "2026-11-06T04:05:00Z", Detail: "3 contents failed read-back"}}) {
		t.Errorf("alarms %+v", st.Alarms)
	}
	wantMbx := StatusMailbox{Mbx: 1, Logins: []string{"alice@example.test"}, Live: true, Messages: 5, Bytes: 12*3 + 12 + 14,
		LiveMessages: 4, Removed: 0, Folders: 3, Oldest: unixPtr(recv1), Newest: unixPtr(recv3)}
	if !reflect.DeepEqual(st.Mailboxes, []StatusMailbox{wantMbx}) {
		t.Errorf("mailboxes %+v\nwant %+v", st.Mailboxes, wantMbx)
	}
	b, _ := json.Marshal(st)
	for _, k := range []string{`"grace":{`, `"alarms":[{`, `"held_reason":null`, `"purge_due":null`} {
		if !strings.Contains(string(b), k) {
			t.Errorf("%s not in %s", k, b)
		}
	}

	// A held archive: held since, reason and purge due; no next run.
	setState(g, StateHeld, HeldOff)
	st, err = ArchiveStatus(g.p, aid1, 30)
	if err != nil {
		t.Fatal(err)
	}
	if st.State != StateHeld || *st.HeldReason != HeldOff || *st.HeldSince != "2026-11-06T03:05:00Z" || *st.PurgeDue != "2026-12-06T03:05:00Z" || st.NextDue != nil {
		t.Errorf("held %+v", st)
	}
}

// The interval is the one the lifecycle evaluation of the last archive
// --due recorded from the inventory (meta interval_seen): unknown before
// any evaluation, then filled with next_due from the last successful
// run, and following a changed interval.
func TestArchiveStatusIntervalFromTheDueEvaluation(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	st, err := ArchiveStatus(g.p, aid1, 365)
	if err != nil {
		t.Fatal(err)
	}
	if st.IntervalHours != nil || st.NextDue != nil {
		t.Fatalf("before any evaluation: interval %v next due %v", st.IntervalHours, st.NextDue)
	}
	evaluate(t, g.p, listedA(StateActive), t0.Add(2*time.Hour))
	if st, err = ArchiveStatus(g.p, aid1, 365); err != nil {
		t.Fatal(err)
	}
	if st.IntervalHours == nil || *st.IntervalHours != 24 || st.NextDue == nil || *st.NextDue != "2026-11-07T02:37:00Z" {
		t.Errorf("after an evaluation: interval %v next due %v", st.IntervalHours, st.NextDue)
	}
	s := sub("17", "example.test", "5", "cust1", dom("17", guidA, "example.test"))
	s["archive"].(map[string]any)["interval_hours"] = 6
	evaluate(t, g.p, invJSON([]map[string]any{s}), t0.Add(3*time.Hour))
	if st, err = ArchiveStatus(g.p, aid1, 365); err != nil {
		t.Fatal(err)
	}
	if st.IntervalHours == nil || *st.IntervalHours != 6 || st.NextDue == nil || *st.NextDue != "2026-11-06T08:37:00Z" {
		t.Errorf("after the interval changed: interval %v next due %v", st.IntervalHours, st.NextDue)
	}
}

// A new archive: every list is [], never null, and the unknown interval
// and next run are null.
func TestArchiveStatusOfANewArchive(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	st, err := ArchiveStatus(p, aid1, 365)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := json.Marshal(st)
	for _, k := range []string{`"alarms":[]`, `"mailboxes":[]`, `"interval_hours":null`, `"next_due":null`, `"grace":null`, `"confirmed_percent":100`} {
		if !strings.Contains(string(b), k) {
			t.Errorf("%s not in %s", k, b)
		}
	}
}

func TestFindArchive(t *testing.T) {
	p := testPaths(t)
	place(t, p, placed{aid: aid1, guid: guidA})
	if o, err := FindArchive(p, "", "example.test"); err != nil || o.AID != aid1 {
		t.Fatalf("%v %v", o.AID, err)
	}
	if o, err := FindArchive(p, aid1, ""); err != nil || o.AID != aid1 {
		t.Fatalf("%v %v", o.AID, err)
	}
	if _, err := FindArchive(p, aid2, ""); err == nil || !strings.Contains(err.Error(), "no archive "+aid2) {
		t.Errorf("%v", err)
	}
	if _, err := FindArchive(p, "", "shop.example.test"); err == nil || !strings.Contains(err.Error(), "no archive of domain") {
		t.Errorf("%v", err)
	}
	// Another archive under the same name (a domain re-created): the
	// last validated inventory's binding decides; without it, the
	// archives are named.
	place(t, p, placed{aid: aid2, guid: guidC})
	if _, err := FindArchive(p, "", "example.test"); err == nil || !strings.Contains(err.Error(), aid1+", "+aid2) {
		t.Errorf("%v", err)
	}
	if err := writeLast(p, lastInventory{Format: lastFormat, Version: 1, Loaded: stamp(t0), Complete: true, Listed: []string{guidC},
		Unknown: []string{}, UnknownSubscriptions: []string{}}); err != nil {
		t.Fatal(err)
	}
	if o, err := FindArchive(p, "", "example.test"); err != nil || o.AID != aid2 {
		t.Errorf("%v %v", o.AID, err)
	}
}

// archive-list: has_content from the repository when the index shows
// none (a twin with an empty index, an archive whose index is gone),
// duplicate_of for a binding two archives carry, --held.
func TestArchiveList(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	place(t, g.p, placed{aid: aid2, guid: guidA})
	repo2, _ := g.newRepo(aid2)
	const aid3 = "a3333333333333333"
	place(t, g.p, placed{aid: aid3, guid: guidB, domain: "shop.example.test", domainID: "23", state: StateHeld, reason: HeldOff})
	repo3, _ := g.newRepo(aid3)
	// aid3's repository holds only an events snapshot with a removal line,
	// and its index is gone.
	g.backupOnly(repo3, aid3, manifest.KindEvents, &manifest.Removal{FGUID: inboxA, UIDValidity: 1, UID: 1, GUID: "g1",
		SHA: strings.Repeat("a", 64), Job: "j20261106T041000Z-aa11bb", Removed: "2026-11-06T04:10:22Z",
		VerifiedSnapshot: strings.Repeat("b", 64), Reason: manifest.ReasonAge})
	if err := writeSummary(g.p, aid3); err != nil {
		t.Fatal(err)
	}
	if err := os.Remove(g.p.Index(aid3)); err != nil {
		t.Fatal(err)
	}
	repos := map[string]ListRepo{aid1: g.repo, aid2: repo2, aid3: repo3}
	asked := map[string]int{}
	repoFor := func(o keys.Owner) (ListRepo, error) { asked[o.AID]++; return repos[o.AID], nil }

	all, err := ArchiveList(context.Background(), g.p, false, 365, repoFor)
	if err != nil {
		t.Fatal(err)
	}
	if len(all) != 3 {
		t.Fatalf("%+v", all)
	}
	byID := map[string]ListEntry{}
	for _, e := range all {
		byID[e.Archive] = e
	}
	if e := byID[aid1]; !e.HasContent || !reflect.DeepEqual(e.DuplicateOf, []string{aid2}) || e.Messages != 5 || e.State != StateActive ||
		e.Account != (keys.Account{ID: "5", Login: "cust1", Type: "customer"}) || e.Subscription.Name != "example.test" {
		t.Errorf("aid1 %+v", e)
	}
	if e := byID[aid2]; e.HasContent || !reflect.DeepEqual(e.DuplicateOf, []string{aid1}) || e.Messages != 0 {
		t.Errorf("aid2 %+v", e)
	}
	if e := byID[aid3]; !e.HasContent || len(e.DuplicateOf) != 0 || e.Domain.Name != "shop.example.test" {
		t.Errorf("aid3 %+v", e)
	}
	if asked[aid1] != 0 || asked[aid2] != 1 || asked[aid3] != 1 {
		t.Errorf("repositories asked %v: only those whose index shows no content", asked)
	}
	b, _ := json.Marshal(all)
	if strings.Contains(string(b), "null,\"held_since\":null,\"purge_due\":null,\"destination_owner\":\"\"") || strings.Contains(string(b), `"duplicate_of":null`) {
		t.Errorf("%s", b)
	}

	// --held: the held archive and both archives of the duplicated binding.
	setState(g, StateHeld, HeldOwnerChanged)
	held, err := ArchiveList(context.Background(), g.p, true, 30, repoFor)
	if err != nil {
		t.Fatal(err)
	}
	if len(held) != 3 || held[0].Archive != aid1 || *held[0].HeldReason != HeldOwnerChanged || *held[0].PurgeDue != "2026-12-06T03:05:00Z" {
		t.Errorf("%+v", held)
	}
	// Without the duplicate, only the held archives are listed.
	if err := os.Remove(filepath.Join(keys.ArchiveDir(g.p.Keys), aid2+".owner")); err != nil {
		t.Fatal(err)
	}
	setState(g, StateActive, "")
	held, err = ArchiveList(context.Background(), g.p, true, 30, repoFor)
	if err != nil || len(held) != 1 || held[0].Archive != aid3 {
		t.Errorf("%v %+v", err, held)
	}
}

// backupOnly backs up a stage holding only a manifest of lines into repo,
// without recording it in any index.
func (g *rig) backupOnly(repo restic.ArchiveRepo, aid, kind string, lines ...manifest.Line) {
	g.t.Helper()
	stage := filepath.Join(g.t.TempDir(), aid, "stage")
	if err := os.MkdirAll(stage, 0o700); err != nil {
		g.t.Fatal(err)
	}
	rid := "r20261106T041000Z-aa11bb"
	h := manifest.Header{Format: manifest.ManifestFormat, Version: manifest.Version, AID: aid, Binding: guidB, Domain: "shop.example.test",
		DomainID: "23", SubscriptionID: "17", RID: rid, Batch: 1, Rseq: 1, Kind: kind,
		Created: "2026-11-06T04:10:22Z", ServerID: "host.example.test", Relical: "0.3.0"}
	mw, err := manifest.Create(filepath.Join(stage, manifest.ManifestName), h)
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
	if _, err := repo.BackupDir(context.Background(), stage, []string{"aid:" + aid, "rid:" + rid + ".1", "kind:" + kind}); err != nil {
		g.t.Fatal(err)
	}
}

// archive-list --held reads only the meta of an archive it does not list:
// an active archive whose instances cannot be decoded is skipped by the
// held listing, and named on its own entry by the full one.
func TestArchiveListHeldReadsOnlyTheMetaOfOthers(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	const aid3 = "a3333333333333333"
	place(t, g.p, placed{aid: aid3, guid: guidB, domain: "shop.example.test", domainID: "23", state: StateHeld, reason: HeldOff})
	repo3, _ := g.newRepo(aid3)
	db, err := bolt.Open(g.p.Index(aid1), 0o600, nil)
	if err != nil {
		t.Fatal(err)
	}
	if err := db.Update(func(tx *bolt.Tx) error { return tx.Bucket([]byte("inst")).Put([]byte("x"), []byte("not an instance")) }); err != nil {
		t.Fatal(err)
	}
	if err := db.Close(); err != nil {
		t.Fatal(err)
	}
	repoFor := func(o keys.Owner) (ListRepo, error) { return repo3, nil }
	held, err := ArchiveList(context.Background(), g.p, true, 30, repoFor)
	if err != nil || len(held) != 1 || held[0].Archive != aid3 {
		t.Errorf("--held: %v %+v", err, held)
	}
	// The full listing names the archive whose index cannot be read, and
	// still lists the others.
	all, err := ArchiveList(context.Background(), g.p, false, 30, repoFor)
	if err != nil || len(all) != 2 {
		t.Fatalf("the full listing: %v %+v", err, all)
	}
	if e := all[0]; e.Archive != aid1 || e.ReadError == nil || !strings.Contains(*e.ReadError, "its index cannot be read") {
		t.Errorf("the archive whose index cannot be read: %+v", e)
	}
	if e := all[1]; e.Archive != aid3 || e.ReadError != nil {
		t.Errorf("the other archive: %+v", e)
	}
}

// failingRepo is a repository that cannot be listed.
type failingRepo struct{}

func (failingRepo) SnapshotsJSON(context.Context) (restic.SnapshotListing, error) {
	return restic.SnapshotListing{}, errors.New("restic snapshots: exit 1: Fatal: unable to open config file: no such file")
}
func (failingRepo) ReadBack() (*restic.ReadBack, error) { return nil, errors.New("not reached") }

// A repository that cannot be opened or listed is named on its own entry,
// which is taken to hold mail (never shown as empty); the other archives
// are listed as usual.
func TestArchiveListNamesAnUnreadableRepositoryOnItsEntry(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	const aid3, aid4 = "a3333333333333333", "a4444444444444444"
	place(t, g.p, placed{aid: aid3, guid: guidB, domain: "shop.example.test", domainID: "23"})
	place(t, g.p, placed{aid: aid4, guid: guidC, domain: "other.example.test", domainID: "29"})
	repoFor := func(o keys.Owner) (ListRepo, error) {
		switch o.AID {
		case aid3:
			return failingRepo{}, nil
		case aid4:
			return nil, errors.New("archive a4444444444444444 is on destination \"gone\", which the configuration does not define")
		}
		return g.repo, nil
	}
	all, err := ArchiveList(context.Background(), g.p, false, 30, repoFor)
	if err != nil || len(all) != 3 {
		t.Fatalf("%v %+v", err, all)
	}
	if e := all[0]; e.Archive != aid1 || e.ReadError != nil || !e.HasContent || e.Messages != 5 {
		t.Errorf("aid1 %+v", e)
	}
	for _, e := range all[1:] {
		if !e.HasContent || e.ReadError == nil || !strings.Contains(*e.ReadError, "whether its repository holds mail cannot be read") {
			t.Errorf("%s: %+v", e.Archive, e)
		}
	}
	b, _ := json.Marshal(all[0])
	if !strings.Contains(string(b), `"read_error":null`) {
		t.Errorf("%s", b)
	}
}

// archive-list takes the counts from summary.json, rewritten after every
// commit, and walks no instance: an instance that cannot be decoded does
// not stop it.
func TestArchiveListTakesTheCountsFromTheSummary(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.run(rid(3), &manifest.Gone{FGUID: workA, UID: 2, Why: manifest.WhyRemoved})
	if err := writeSummary(g.p, aid1); err != nil {
		t.Fatal(err)
	}
	db, err := bolt.Open(g.p.Index(aid1), 0o600, nil)
	if err != nil {
		t.Fatal(err)
	}
	if err := db.Update(func(tx *bolt.Tx) error { return tx.Bucket([]byte("inst")).Put([]byte("x"), []byte("not an instance")) }); err != nil {
		t.Fatal(err)
	}
	if err := db.Close(); err != nil {
		t.Fatal(err)
	}
	all, err := ArchiveList(context.Background(), g.p, false, 30, func(keys.Owner) (ListRepo, error) { return g.repo, nil })
	if err != nil || len(all) != 1 || all[0].Messages != 5 || all[0].RemovedEver != 1 || !all[0].HasContent || all[0].ReadError != nil {
		t.Errorf("%v %+v", err, all)
	}
}

// archive-list counts every message instance and those Relical removed.
func TestArchiveListCountsRemovedEver(t *testing.T) {
	g := newRig(t, "2.3")
	_, _, _ = g.base()
	g.run(rid(3), &manifest.Gone{FGUID: workA, UID: 2, Why: manifest.WhyRemoved})
	all, err := ArchiveList(context.Background(), g.p, false, 30, func(keys.Owner) (ListRepo, error) { return g.repo, nil })
	if err != nil || len(all) != 1 || all[0].Messages != 5 || all[0].RemovedEver != 1 || !all[0].HasContent {
		t.Errorf("%v %+v", err, all)
	}
}
