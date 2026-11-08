package archive

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/testutil"
	"github.com/wadejbeckett/relical/core/internal/testutil/dovecotmodel"
	"github.com/wadejbeckett/relical/core/internal/testutil/resticmodel"
	bolt "go.etcd.io/bbolt"
)

// rmFix is one copy-and-delete domain over the stateful fakes, run by
// the real scheduler, copy, reconcile, confirmation and removal. Mail
// older than 30 days is removable; keep_flagged is on.
type rmFix struct {
	*dueWithCopy
	t *testing.T
	// skew is added to the clock for the destination's time (R0.4).
	skew time.Duration
	// loadErr, when set, is what a reload of the inventory returns.
	loadErr error
	// events are removal's proofs and expunges in order, with the
	// job each belongs to (the run number).
	events []jobEvent
	runs   int
	// at, when set, is called at removal's kill points and at its start.
	at func(point string)
}

type jobEvent struct {
	run int
	e   removalEvent
}

func newRmFix(t *testing.T) *rmFix {
	t.Helper()
	d := newDueWithCopy(t)
	a := d.inv.Subscriptions[0].Archive
	a.Mode, a.AgeDays, a.KeepFlagged = ModeCopyDelete, 30, true
	x := &rmFix{dueWithCopy: d, t: t}
	d.env.LoadInventory = func(context.Context) (inventory.Inventory, error) {
		if x.loadErr != nil {
			return inventory.Inventory{}, x.loadErr
		}
		return x.inv, nil
	}
	d.env.DestTime = func(ctx context.Context, aid string) (time.Time, error) { return x.f.clock.Add(x.skew), nil }
	d.env.removalHooks = &removalHooks{
		point: func(name string) {
			if x.at != nil {
				x.at(name)
			}
		},
		event: func(e removalEvent) { x.events = append(x.events, jobEvent{run: x.runs, e: e}) },
	}
	return x
}

// archive is the inventory's archive object of the domain.
func (x *rmFix) archive() *inventory.Archive { return x.inv.Subscriptions[0].Archive }

// domain is the inventory's entry of the domain.
func (x *rmFix) domain() *inventory.ArchiveDomain { return &x.inv.Subscriptions[0].Archive.Domains[0] }

// one runs archive --domain an hour after the last run.
func (x *rmFix) one() job.Result {
	x.t.Helper()
	return x.oneAfter(time.Hour)
}

func (x *rmFix) oneAfter(after time.Duration) job.Result {
	x.t.Helper()
	x.f.clock = x.f.clock.Add(after)
	x.f.rs.SetNow(x.f.clock)
	x.runs++
	out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", false)
	if err != nil {
		x.t.Fatal(err)
	}
	if len(out.Results) != 1 || out.Results[0].Archive == nil {
		x.t.Fatalf("results %+v", out.Results)
	}
	return out.Results[0]
}

// removal runs archive --domain and returns what removal did.
func (x *rmFix) removal() job.Removal {
	x.t.Helper()
	r := x.one()
	if !r.OK {
		x.t.Fatalf("the run failed: %+v %+v", r, r.Archive)
	}
	return r.Archive.Removal
}

// escrow writes escrow.json naming the archive key with its hash, as a
// verified escrow upload does.
func (x *rmFix) escrow() {
	x.t.Helper()
	b, err := os.ReadFile(mustKey(x.t, x.f.p, x.f.aid()))
	if err != nil {
		x.t.Fatal(err)
	}
	sum := sha256.Sum256(b)
	rec := map[string]any{"name": "relical-keys-host.example.test-20261106T053012Z.tar.age", "time": "2026-11-06T05:30:12Z",
		"recipients": []string{"age1example"}, "files": map[string]string{"archive/" + x.f.aid() + ".key": hex.EncodeToString(sum[:])}}
	j, _ := json.Marshal(rec)
	if err := os.WriteFile(filepath.Join(x.f.p.State, "escrow.json"), j, 0o600); err != nil {
		x.t.Fatal(err)
	}
}

// ready makes the archive (whose first run starts the grace of a new
// archive in a copy-and-delete domain), escrows its key and lets the
// grace pass.
func (x *rmFix) ready() {
	x.t.Helper()
	r := x.one()
	if !r.OK || r.Archive.Removal.State != job.RemovalGrace {
		x.t.Fatalf("first run: %+v %+v", r, r.Archive.Removal)
	}
	x.escrow()
	x.f.clock = x.f.clock.Add(25 * time.Hour)
}

// old and young are received dates on either side of the cut-off.
func (x *rmFix) old() time.Time   { return x.f.clock.Add(-60 * 24 * time.Hour) }
func (x *rmFix) young() time.Time { return x.f.clock.Add(-5 * 24 * time.Hour) }

func (x *rmFix) deliver(folder, body string, recv time.Time, flags string) string {
	x.t.Helper()
	return x.f.dc.Deliver(alice, folder, testutil.Mail{Body: body, Received: recv, Flags: flags})
}

// has reports whether the message base is still in folder.
func (x *rmFix) has(folder, base string) bool {
	x.t.Helper()
	_, ok := x.f.dc.File(alice, folder, base)
	return ok
}

// expunges are the doveadm expunge argument vectors so far.
func (x *rmFix) expunges() [][]string {
	var out [][]string
	for _, argv := range x.f.dc.Calls() {
		if testutil.CommandOf(argv) == "expunge" {
			out = append(out, argv)
		}
	}
	return out
}

// restores are the restic restores so far.
func (x *rmFix) restores() int { return x.f.rs.CallsTo(x.f.repo(), "restore") }

// gone is the index's gone instances by why.
func (x *rmFix) gone() map[index.GoneWhy]int {
	x.t.Helper()
	out := map[index.GoneWhy]int{}
	x.f.read(func(r *index.ReadTx) error {
		return r.ForEachInstanceAll(func(in index.Instance) error {
			if !in.Live() {
				out[in.GoneWhy]++
			}
			return nil
		})
	})
	return out
}

// removalLines are the removal lines of every snapshot of the
// repository, by message GUID.
func (x *rmFix) removalLines() map[string][]*manifest.Removal {
	x.t.Helper()
	out := map[string][]*manifest.Removal{}
	for _, s := range x.f.snapshots() {
		_, lines := x.f.manifestOf(s)
		for _, l := range lines {
			if r, ok := l.(*manifest.Removal); ok {
				out[r.GUID] = append(out[r.GUID], r)
			}
		}
	}
	return out
}

// writer is a writer of the archive's index, for tests that change its
// state at a point of removal (the process holds run.lock).
func (x *rmFix) writer() *index.Writer { return index.NewWriter(x.f.p.Index(x.f.aid())) }

// contentOf is the index's content of a message body.
func (x *rmFix) contentOf(body string) index.Content {
	x.t.Helper()
	sha, _ := index.ParseSHA(shaOf(body))
	var ct index.Content
	x.f.read(func(r *index.ReadTx) error {
		var ok bool
		var err error
		ct, ok, err = r.Content(sha)
		if err == nil && !ok {
			x.t.Fatalf("no content for %q", body)
		}
		return err
	})
	return ct
}

func (x *rmFix) snapIDOf(n uint32) string {
	x.t.Helper()
	var id string
	x.f.read(func(r *index.ReadTx) error {
		s, ok, err := r.SnapshotN(n)
		if err == nil && !ok {
			x.t.Fatalf("no snapshot %d", n)
		}
		id = s.ID.String()
		return err
	})
	return id
}

// alarms are the kinds of the archive's unacknowledged alarms.
func (x *rmFix) alarms() []string {
	x.t.Helper()
	var out []string
	x.f.read(func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				out = append(out, a.Kind)
			}
			return nil
		})
	})
	sort.Strings(out)
	return out
}

// The whole pipeline on one old message, one young and one flagged: the
// old one is removed once its bytes were read back and its live file
// hashed, in that order and in the same job; the repository records the
// removal in an events snapshot of the same run; the index records it
// once, with why removed; the result counts it.
func TestRemovalRemovesProvedMail(t *testing.T) {
	x := newRmFix(t)
	old := x.deliver("INBOX", "old message\n", x.old(), "S")
	young := x.deliver("INBOX", "young message\n", x.young(), "S")
	flagged := x.deliver("INBOX.Work", "flagged message\n", x.old(), "FS")
	x.ready()
	before := len(x.f.snapshots())
	r := x.one()
	rm := r.Archive.Removal
	if !r.OK || rm.State != job.RemovalDone || rm.Candidates != 1 || rm.Removed != 1 || rm.RemovedBytes != uint64(len("old message\n")) || rm.Capped != 0 {
		t.Fatalf("result %+v removal %+v warnings %q", r, rm, r.Archive.Warnings)
	}
	if r.Archive.ClockSkewSeconds == nil || *r.Archive.ClockSkewSeconds != 0 {
		t.Errorf("clock skew %v", r.Archive.ClockSkewSeconds)
	}
	if x.has("INBOX", old) || !x.has("INBOX", young) || !x.has("INBOX.Work", flagged) {
		t.Errorf("mailbox after removal: old %v young %v flagged %v", x.has("INBOX", old), x.has("INBOX", young), x.has("INBOX.Work", flagged))
	}
	if g := x.gone(); g[index.GoneRemoved] != 1 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	if r.Archive.Gone != 0 {
		t.Errorf("the run counted the removal as gone: %d", r.Archive.Gone)
	}
	lines := x.removalLines()
	if len(lines) != 1 || len(lines[old]) != 1 {
		t.Fatalf("removal lines %v", lines)
	}
	l := lines[old][0]
	if l.SHA != shaOf("old message\n") || l.Reason != manifest.ReasonAge || l.VerifiedSnapshot != x.snapIDOf(x.contentOf("old message\n").Snap) || !strings.HasPrefix(l.Job, "j") {
		t.Errorf("removal line %+v", l)
	}
	snaps := x.f.snapshots()
	if len(snaps) != before+1 || !hasTag(snaps[len(snaps)-1], "kind:events") {
		t.Errorf("the run wrote %d snapshots, the last %v", len(snaps)-before, snaps[len(snaps)-1].Tags)
	}
	if _, err := os.Stat(removalSpoolPath(x.f.p, x.f.aid())); !os.IsNotExist(err) {
		t.Errorf("the spool is still there: %v", err)
	}
	// The order of the proof, in this job: read-back, live hash, expunge.
	var kinds []string
	for _, e := range x.events {
		kinds = append(kinds, e.e.Kind)
	}
	if strings.Join(kinds, ",") != evReadBack+","+evHash+","+evExpunge {
		t.Errorf("events %q", kinds)
	}
	ex := x.expunges()
	if len(ex) != 1 {
		t.Fatalf("expunges %q", ex)
	}
	cut := x.f.clock.Add(-30 * 24 * time.Hour).Unix()
	want := []string{"expunge", "-u", alice, "--", "mailbox-guid", x.f.dc.FolderGUID(alice, "INBOX"), "(", "(", "uid", "1", "guid", old, ")", ")", "NOT", "FLAGGED", "before", strconv.FormatInt(cut, 10)}
	if strings.Join(ex[0], " ") != strings.Join(want, " ") {
		t.Errorf("expunge argv\n%q\nwant\n%q", ex[0], want)
	}
	// The read-back named the snapshot's stage, below the archive's
	// state directory.
	var restore []string
	for _, c := range x.f.rs.Calls() {
		if testutil.ResticCommand(c.Argv) == "restore" {
			restore = c.Argv
		}
	}
	if !strings.Contains(strings.Join(restore, " "), x.snapIDOf(x.contentOf("old message\n").Snap)+":"+strings.TrimPrefix(x.f.stage(), "/")+" --target "+verifyDir(x.f.p, x.f.aid())) {
		t.Errorf("restore argv %q", restore)
	}
	if _, err := os.Stat(verifyDir(x.f.p, x.f.aid())); !os.IsNotExist(err) {
		t.Errorf("the verify directory is still there: %v", err)
	}

	// The next run finds nothing more to remove and makes no restic call
	// for removal: no listing, no read-back.
	calls := x.f.resticCalls()
	r = x.one()
	after := x.f.resticCalls()
	if r.Archive.Removal.State != job.RemovalDone || r.Archive.Removal.Removed != 0 || after["restore"] != calls["restore"] || after["list snapshots"]-calls["list snapshots"] != 1 {
		t.Errorf("second run %+v, restic calls %v then %v", r.Archive.Removal, calls, after)
	}
	if g := x.gone(); g[index.GoneRemoved] != 1 || len(g) != 1 {
		t.Errorf("gone after the next run %v", g)
	}
}

// Default copy mode never reads back and never expunges, whatever the
// route: archive --domain, --archive, --due, with and without
// --no-remove, with old mail and a passed grace.
func TestRemovalCopyModeNeverExpunges(t *testing.T) {
	x := newRmFix(t)
	x.archive().Mode = "copy"
	x.deliver("INBOX", "old message\n", x.old(), "S")
	r := x.one()
	if r.Archive.Removal.State != job.RemovalSkipped || r.Archive.Removal.Reason != "mode is copy" {
		t.Fatalf("removal %+v", r.Archive.Removal)
	}
	x.escrow()
	for i := 0; i < 3; i++ {
		x.f.clock = x.f.clock.Add(25 * time.Hour)
		if r := x.one(); r.Archive.Removal.Reason != "mode is copy" {
			t.Errorf("--domain: %+v", r.Archive.Removal)
		}
		out, err := RunOne(context.Background(), x.env, x.inv, "", x.f.aid(), true)
		if err != nil || out.Results[0].Archive.Removal.Reason != "--no-remove was given" {
			t.Errorf("--archive --no-remove: %+v %v", out.Results, err)
		}
		out, _ = x.run(25 * time.Hour)
		for _, r := range out.Results {
			if r.Archive.Removal.State != job.RemovalSkipped {
				t.Errorf("--due: %+v", r.Archive.Removal)
			}
		}
	}
	if len(x.expunges()) != 0 || x.restores() != 0 || len(x.events) != 0 {
		t.Errorf("copy mode expunged %q, read back %d times, events %v", x.expunges(), x.restores(), x.events)
	}
	if g := meta(t, x.f.p, x.f.aid()); g.ModeSeen != "copy" || g.WidenedAt != 0 {
		t.Errorf("meta mode_seen %q widened_at %d", g.ModeSeen, g.WidenedAt)
	}
}

// --no-remove in copy-delete copies and removes nothing; the settings are
// still observed, so the grace starts.
func TestRemovalNoRemove(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old message\n", x.old(), "S")
	x.f.clock = x.f.clock.Add(time.Hour)
	out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", true)
	if err != nil || out.Results[0].Archive.Removal.Reason != "--no-remove was given" {
		t.Fatalf("%+v %v", out.Results, err)
	}
	if m := meta(t, x.f.p, x.f.aid()); m.ModeSeen != ModeCopyDelete || m.WidenedAt != x.f.clock.Unix() {
		t.Errorf("meta %+v", m)
	}
	if len(x.expunges()) != 0 || x.restores() != 0 {
		t.Error("--no-remove removed")
	}
}

var _ = dovecot.Pair{}
var _ = resticmodel.Fault{}

// changeUIDValidity gives folder a new UIDVALIDITY under the same GUID.
func changeUIDValidity(t *testing.T, dc *testutil.Dovecot, login, folder string) {
	t.Helper()
	dir := dc.Dir(login, folder)
	p := filepath.Join(dir, "dovecot-uidlist")
	b, err := os.ReadFile(p)
	if err != nil {
		t.Fatal(err)
	}
	lines := strings.SplitN(string(b), "\n", 2)
	f := strings.Fields(lines[0])
	for i, tok := range f {
		if strings.HasPrefix(tok, "V") {
			n, _ := strconv.Atoi(tok[1:])
			f[i] = "V" + strconv.Itoa(n+1000)
		}
	}
	lines[0] = strings.Join(f, " ")
	if err := os.WriteFile(p, []byte(strings.Join(lines, "\n")), 0o600); err != nil {
		t.Fatal(err)
	}
	dc.LoseIndex(login, folder)
}

// rewrite changes the bytes of a message's live file, keeping its size
// and received date.
func rewrite(t *testing.T, dc *testutil.Dovecot, login, folder, base string) {
	t.Helper()
	f, ok := dc.File(login, folder, base)
	if !ok {
		t.Fatalf("no %s", base)
	}
	fi, err := os.Stat(f.Path)
	if err != nil {
		t.Fatal(err)
	}
	b, _ := os.ReadFile(f.Path)
	b[0] ^= 0x20
	if err := os.WriteFile(f.Path, b, 0o600); err != nil {
		t.Fatal(err)
	}
	os.Chtimes(f.Path, fi.ModTime(), fi.ModTime())
}

// Each candidate below is never expunged; the control message, old and
// archived in INBOX, is removed in the same job unless the case stops
// the job. Every case reads the doveadm log: no expunge names the
// message (or its folder).
func TestRemovalNeverExpunges(t *testing.T) {
	const body = "kept message\n"
	type fix = rmFix
	for _, c := range []struct {
		name string
		// setup delivers the message before the archive is made; it
		// returns its folder and base.
		setup func(x *fix) (string, string)
		// before runs after the archive is ready, before the job.
		before func(x *fix, folder, base string)
		// at runs at the point of the job named.
		at    string
		do    func(x *fix, folder, base string)
		state string // removal state; "" is done
		alarm string
		// gone: the message is gone from the mailbox by the case itself.
		gone bool
		// group: the case stops the control message's read-back group
		// too (both contents are in one snapshot), or its mailbox.
		group bool
		// in is the folder the message is in after the case ("": the
		// same).
		in string
		// undo runs after the job.
		undo func(x *fix)
		// warn is a warning the job must give: the guard that kept it.
		warn string
		// reason is in the reason of a removal that did not finish.
		reason string
		// only, when set, makes do wait for a point at which it holds;
		// it is given the folder's GUID.
		only func(x *fix, fguid string) bool
		// named: an expunge names the message, and Dovecot's own
		// re-check keeps it.
		named bool
	}{
		{name: "unconfirmed", setup: nil,
			before: func(x *fix, folder, base string) {
				x.f.rs.Fault(resticmodel.Fault{Command: "dump", Exit: 1, Stderr: "Fatal: connection lost", Times: 1})
			}},
		{name: "bad", at: "start", do: func(x *fix, folder, base string) {
			if _, err := x.writer().MarkBad([]index.SHA{x.contentOf(body).SHA}, index.BadMismatch, nil); err != nil {
				t.Fatal(err)
			}
		}},
		{name: "lost", at: "start", do: func(x *fix, folder, base string) {
			if _, err := x.writer().MarkLost(nil, []index.SHA{x.contentOf(body).SHA}, nil); err != nil {
				t.Fatal(err)
			}
		}},
		{name: "snapshot missing from the fresh listing", setup: nil,
			before: func(x *fix, folder, base string) {
				x.f.clock = x.f.clock.Add(time.Hour)
				if out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", true); err != nil || !out.Results[0].OK {
					t.Fatalf("%+v %v", out, err)
				}
			},
			at: "start", do: func(x *fix, folder, base string) {
				x.f.rs.DropSnapshot(x.f.repo(), x.snapIDOf(x.contentOf(body).Snap))
			}},
		{name: "read-back mismatch", at: "start", state: job.RemovalStopped, alarm: index.AlarmIntegrity, do: func(x *fix, folder, base string) {
			ct := x.contentOf(body)
			x.f.rs.ReplaceFile(x.f.repo(), x.snapIDOf(ct.Snap), x.f.stage()+"/c/"+ct.SHA.String()[:2]+"/"+ct.SHA.String(), []byte("kept messagf\n"))
		}},
		{name: "read-back missing", at: "start", alarm: index.AlarmIntegrity, group: true, do: func(x *fix, folder, base string) {
			ct := x.contentOf(body)
			x.f.rs.RemoveFile(x.f.repo(), x.snapIDOf(ct.Snap), x.f.stage()+"/c/"+ct.SHA.String()[:2]+"/"+ct.SHA.String())
		}},
		{name: "live hash mismatch", at: "start", do: func(x *fix, folder, base string) { rewrite(t, x.f.dc, alice, folder, base) }},
		{name: "flagged", setup: func(x *fix) (string, string) { return "INBOX.Work", x.deliver("INBOX.Work", body, x.old(), "FS") }},
		// Flagged between its own folder's listing L1 and the expunge:
		// the expunge names it, Dovecot's NOT FLAGGED re-check keeps it,
		// and the second listing takes it as left by the guard, with no
		// alarm.
		{name: "flagged since the listing", named: true, at: "after-journal", only: func(x *fix, fguid string) bool {
			for i := len(x.events) - 1; i >= 0; i-- {
				if e := x.events[i].e; e.Kind == evHash {
					return e.FGUID == fguid
				}
			}
			return false
		}, do: func(x *fix, folder, base string) {
			x.f.dc.SetFlags(alice, folder, base, "FS")
		}},
		// A restore folder's file that cannot be decoded still exempts
		// the folder its name gives: removal fails closed.
		{name: "exempt file not valid", setup: func(x *fix) (string, string) {
			return "INBOX.Kept", x.deliver("INBOX.Kept", body, x.old(), "S")
		}, at: "start", do: func(x *fix, folder, base string) {
			g := x.f.dc.FolderGUID(alice, folder)
			if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{g}, x.f.clock); err != nil {
				t.Fatal(err)
			}
			file := filepath.Join(x.f.p.ExemptDir(guidA), g+".json")
			b, err := os.ReadFile(file)
			if err != nil {
				t.Fatal(err)
			}
			b = append(bytes.TrimSuffix(bytes.TrimSpace(b), []byte("}")), []byte(`,"note":"a later field"}`)...)
			if err := os.WriteFile(file, b, 0o600); err != nil {
				t.Fatal(err)
			}
		}},
		// A directory of restore folders that cannot be read: no removal
		// from the archive this run.
		{name: "exempt directory unreadable", state: job.RemovalSkipped, reason: "the restore folders of example.test could not be read",
			setup: func(x *fix) (string, string) { return "INBOX.Kept", x.deliver("INBOX.Kept", body, x.old(), "S") },
			at:    "start", do: func(x *fix, folder, base string) {
				if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{x.f.dc.FolderGUID(alice, folder)}, x.f.clock); err != nil {
					t.Fatal(err)
				}
				if err := os.Chmod(x.f.p.ExemptDir(guidA), 0); err != nil {
					t.Fatal(err)
				}
			}, undo: func(x *fix) { os.Chmod(x.f.p.ExemptDir(guidA), 0o700) }},
		{name: "exempt by GUID after a rename", setup: func(x *fix) (string, string) {
			return "INBOX.Kept", x.deliver("INBOX.Kept", body, x.old(), "S")
		}, at: "start", do: func(x *fix, folder, base string) {
			if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{x.f.dc.FolderGUID(alice, folder)}, x.f.clock); err != nil {
				t.Fatal(err)
			}
		}},
		{name: "exempt by generated name", setup: func(x *fix) (string, string) {
			x.deliver("INBOX.Restored 2026-01-02 0a1b2c3d.Work", "kept below\n", x.old(), "S")
			return "INBOX.Restored 2026-01-02 0a1b2c3d", x.deliver("INBOX.Restored 2026-01-02 0a1b2c3d", body, x.old(), "S")
		}},
		{name: "younger than the cut-off", setup: func(x *fix) (string, string) {
			return "INBOX.Work", x.deliver("INBOX.Work", body, x.young(), "S")
		}},
		{name: "changed folder GUID", at: "start", do: func(x *fix, folder, base string) {
			x.f.dc.DeleteFolder(alice, folder)
			x.f.dc.Deliver(alice, folder, testutil.Mail{Body: body, Received: x.old(), Flags: "S", Base: base})
		}},
		{name: "changed UIDVALIDITY", at: "start", do: func(x *fix, folder, base string) { changeUIDValidity(t, x.f.dc, alice, folder) }},
		{name: "folder gone", gone: true, at: "start", do: func(x *fix, folder, base string) { x.f.dc.DeleteFolder(alice, folder) }},
		// What R6 reads live, changed after R2 and the read-back.
		{name: "exempt file registered after the read-back", warn: "the folder changed since it was listed", at: "after-readback", do: func(x *fix, folder, base string) {
			if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{x.f.dc.FolderGUID(alice, folder)}, x.f.clock); err != nil {
				t.Fatal(err)
			}
		}},
		{name: "renamed to a restore folder's name after the read-back", in: "INBOX.Restored 2026-01-02 0a1b2c3d", warn: "the folder changed since it was listed",
			at: "after-readback", do: func(x *fix, folder, base string) {
				x.f.dc.RenameFolder(alice, folder, "INBOX.Restored 2026-01-02 0a1b2c3d")
			}},
		{name: "mailbox locked after the read-back", group: true, warn: "holds its lock; the rest of it waits for the next run", at: "after-readback", do: func(x *fix, folder, base string) {
			release, err := job.LockMailbox(context.Background(), x.f.p.State, alice, 0)
			if err != nil {
				t.Fatal(err)
			}
			t.Cleanup(release)
		}},
		{name: "Maildir moved after the read-back", group: true, warn: "Maildir-moved\" now", at: "after-readback", do: func(x *fix, folder, base string) {
			x.f.dc.SetUser(alice, func(u *dovecotmodel.User) { u.Maildir += "-moved" })
		}, undo: func(x *fix) {
			x.f.dc.SetUser(alice, func(u *dovecotmodel.User) { u.Maildir = strings.TrimSuffix(u.Maildir, "-moved") })
		}},
		{name: "received date changed after the read-back", at: "after-readback", do: func(x *fix, folder, base string) {
			x.f.dc.SetReceived(alice, folder, base, x.old().Add(-24*time.Hour))
		}},
		{name: "snapshot not ok in the index though listed", group: true, at: "start", do: func(x *fix, folder, base string) {
			setSnapshotLost(t, x.f.p.Index(x.f.aid()), x.contentOf(body).Snap)
		}},
	} {
		t.Run(c.name, func(t *testing.T) {
			x := newRmFix(t)
			control := x.deliver("INBOX", "control message\n", x.old(), "S")
			folder, base := "INBOX.Projects", ""
			if c.setup != nil {
				folder, base = c.setup(x)
			} else if c.before == nil {
				base = x.deliver(folder, body, x.old(), "S")
			}
			x.ready()
			if c.before != nil {
				if base == "" {
					base = x.deliver(folder, body, x.old(), "S")
				}
				c.before(x, folder, base)
			}
			fguid := x.f.dc.FolderGUID(alice, folder)
			x.at = func(p string) {
				if p == c.at && c.do != nil && (c.only == nil || c.only(x, fguid)) {
					c.do(x, folder, base)
					c.do = nil
				}
			}
			r := x.one()
			if c.do != nil {
				t.Fatalf("the job never reached %s", c.at)
			}
			if c.undo != nil {
				c.undo(x)
			}
			rm := r.Archive.Removal
			want := c.state
			if want == "" {
				want = job.RemovalDone
			}
			if rm.State != want || !strings.Contains(rm.Reason, c.reason) {
				t.Errorf("removal %+v, want %s; warnings %q", rm, want, r.Archive.Warnings)
			}
			named := false
			for _, argv := range x.expunges() {
				line := strings.Join(argv, " ")
				if strings.Contains(line, " "+base+" ") || strings.Contains(line, fguid) {
					named = true
					if !c.named {
						t.Errorf("expunge names the message: %q", argv)
					}
				}
			}
			if c.named && !named {
				t.Errorf("no expunge named the message: %q", x.expunges())
			}
			in := folder
			if c.in != "" {
				in = c.in
			}
			if !c.gone && !x.has(in, base) {
				t.Error("the message is gone")
			}
			if want == job.RemovalDone && !c.group && x.has("INBOX", control) {
				t.Errorf("the control message was not removed: %+v %q", rm, r.Archive.Warnings)
			}
			if c.warn != "" && !strings.Contains(strings.Join(r.Archive.Warnings, "\n"), c.warn) {
				t.Errorf("warnings %q, want one with %q", r.Archive.Warnings, c.warn)
			}
			if c.alarm != "" {
				if a := x.alarms(); len(a) != 1 || a[0] != c.alarm {
					t.Errorf("alarms %q, want %s", a, c.alarm)
				}
			} else if a := x.alarms(); len(a) != 0 {
				t.Errorf("alarms %q", a)
			}
		})
	}
}

// setSnapshotLost marks snapshot n lost in the index file and nothing
// else (its contents stay confirmed), as an inconsistent checkpoint can
// leave it: the writer always loses them together. The state is the
// tenth byte from the end of a snapshot row (index/records.go).
func setSnapshotLost(t *testing.T, path string, n uint32) {
	t.Helper()
	db, err := bolt.Open(path, 0o600, &bolt.Options{Timeout: 5 * time.Second})
	if err != nil {
		t.Fatal(err)
	}
	err = db.Update(func(tx *bolt.Tx) error {
		b := tx.Bucket([]byte("snap"))
		k := binary.BigEndian.AppendUint32(nil, n)
		v := append([]byte(nil), b.Get(k)...)
		if len(v) < 10 || v[len(v)-10] != byte(index.SnapOK) {
			return fmt.Errorf("snapshot %d: row %x", n, v)
		}
		v[len(v)-10] = byte(index.SnapLost)
		return b.Put(k, v)
	})
	if cerr := db.Close(); err == nil {
		err = cerr
	}
	if err != nil {
		t.Fatal(err)
	}
	var s index.Snapshot
	if err := index.Read(path, func(r *index.ReadTx) error { s, _, err = r.SnapshotN(n); return err }); err != nil || s.State != index.SnapLost {
		t.Fatalf("snapshot %+v %v", s, err)
	}
}

// A read-back that brings back fewer files than it asked for is first a
// fault of the command: nothing of the group is removed and nothing
// changes state while restic ls still shows the file; the third such
// fault in a row for the snapshot raises an integrity alarm. A file ls
// shows absent is lost, with an alarm naming it, and its live
// instance's folder is listed again so the next run archives it again.
func TestRemovalReadBackShortfall(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	ct := x.contentOf("old message\n")
	for i := 1; i <= 3; i++ {
		x.f.rs.Fault(resticmodel.Fault{Command: "restore", Exit: 0, Stdout: "", Times: 1})
		r := x.one()
		rm := r.Archive.Removal
		if rm.State != job.RemovalDone || rm.Removed != 0 || !x.has("INBOX", m) {
			t.Fatalf("run %d: %+v", i, rm)
		}
		if got := x.contentOf("old message\n"); got.State != index.ContentConfirmed || got.Snap != ct.Snap {
			t.Errorf("run %d: the content changed state: %+v", i, got)
		}
		var s index.Snapshot
		x.f.read(func(r *index.ReadTx) error { s, _, _ = r.SnapshotN(ct.Snap); return nil })
		if int(s.DumpFailures) != i {
			t.Errorf("run %d: %d faults counted", i, s.DumpFailures)
		}
		wantAlarms := 0
		if i == 3 {
			wantAlarms = 1
		}
		if a := x.alarms(); len(a) != wantAlarms {
			t.Errorf("run %d: alarms %q", i, a)
		}
	}
	if len(x.expunges()) != 0 {
		t.Errorf("expunged %q", x.expunges())
	}

	// The file truly absent: lost, named by an alarm.
	y := newRmFix(t)
	y.deliver("INBOX", "old message\n", y.old(), "S")
	y.ready()
	ct = y.contentOf("old message\n")
	y.f.rs.RemoveFile(y.f.repo(), y.snapIDOf(ct.Snap), y.f.stage()+"/c/"+ct.SHA.String()[:2]+"/"+ct.SHA.String())
	r := y.one()
	if r.Archive.Removal.Removed != 0 || len(y.expunges()) != 0 {
		t.Errorf("removed %+v", r.Archive.Removal)
	}
	if got := y.contentOf("old message\n"); got.State != index.ContentLost {
		t.Errorf("content %+v", got)
	}
	if a := y.alarms(); len(a) != 1 || a[0] != index.AlarmIntegrity {
		t.Errorf("alarms %q", a)
	}
	if f := y.f.folder(alice, "INBOX"); !f.Dirty {
		t.Error("the folder of the lost content's live instance is not dirty")
	}
	if !strings.Contains(strings.Join(r.Archive.Alarms, " "), "al") {
		t.Errorf("the result names no alarm: %q", r.Archive.Alarms)
	}
}

// No removal when a precondition fails; each skips with its reason, and
// nothing is read back or expunged.
func TestRemovalPreconditions(t *testing.T) {
	for _, c := range []struct {
		name   string
		before func(x *rmFix)
		at     func(x *rmFix)
		run    func(x *rmFix) job.Removal
		reason string
	}{
		{name: "frozen at the start", before: func(x *rmFix) {
			x.domain().State, x.domain().FrozenBy = "frozen", []string{"panel"}
		}, reason: "the domain is frozen in the inventory"},
		{name: "frozen at the reload", at: func(x *rmFix) {
			x.domain().State, x.domain().FrozenBy = "frozen", []string{"panel"}
			x.f.clock = x.f.clock.Add(11 * time.Minute)
		}, reason: "the domain is frozen in the inventory"},
		{name: "held", before: func(x *rmFix) {
			if err := x.writer().UpdateMeta(func(m *index.Meta) error {
				m.State, m.HeldReason, m.HeldSince = StateHeld, HeldOff, x.f.clock.Unix()
				return nil
			}); err != nil {
				t.Fatal(err)
			}
		}, reason: "the archive is held"},
		{name: "inventory older than 10 minutes", at: func(x *rmFix) {
			x.loadErr = os.ErrDeadlineExceeded
			x.f.clock = x.f.clock.Add(11 * time.Minute)
		}, reason: "the inventory could not be loaded again"},
		{name: "unacknowledged alarm", before: func(x *rmFix) {
			if _, err := x.writer().Alarm(index.Alarm{Kind: index.AlarmClock, Raised: x.f.clock.Unix()}); err != nil {
				t.Fatal(err)
			}
		}, reason: "an alarm of the archive is not acknowledged"},
		{name: "key not in escrow.json", before: func(x *rmFix) {
			os.Remove(filepath.Join(x.f.p.State, "escrow.json"))
		}, reason: "the archive key was never escrowed"},
		{name: "key changed since its escrow", before: func(x *rmFix) {
			b, _ := json.Marshal(map[string]any{"name": "n", "time": "t", "recipients": []string{}, "files": map[string]string{"archive/" + x.f.aid() + ".key": strings.Repeat("0", 64)}})
			os.WriteFile(filepath.Join(x.f.p.State, "escrow.json"), b, 0o600)
		}, reason: "the archive key is not in the last verified escrow upload"},
		{name: "clock skew beyond the limit", before: func(x *rmFix) { x.skew = 2 * time.Hour },
			reason: "the server clock and the destination's differ by -7200 seconds"},
		{name: "clock behind the newest snapshot", run: func(x *rmFix) job.Removal {
			x.deliver("INBOX", "new mail\n", x.young(), "S")
			x.f.clock = x.f.clock.Add(time.Hour)
			x.f.rs.SetNow(x.f.clock.Add(2 * time.Minute))
			out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", false)
			if err != nil {
				t.Fatal(err)
			}
			return out.Results[0].Archive.Removal
		}, reason: "is earlier than the newest snapshot"},
		{name: "removal journal not resolved", at: func(x *rmFix) {
			// A journal the copy's listing did not resolve (written after
			// it): no read-back is spent on a job that could not journal.
			fo := x.f.folder(alice, "INBOX")
			if err := x.writer().JournalRemoval(index.Journal{Job: "j20261106T030500Z-0a1b2c", Mailbox: alice, FGUID: fo.FGUID,
				UIDValidity: fo.UIDValidity, Pairs: []index.Pair{{UID: 1, GUID: "x"}}}); err != nil {
				t.Fatal(err)
			}
		}, reason: "the removal journal of job j20261106T030500Z-0a1b2c is not resolved yet"},
		{name: "cut-off less than a day before the real clock", before: func(x *rmFix) {
			// The arithmetic clock (RELICAL_TEST_NOW) 40 days ahead of the
			// real one: with a minimum age of 30 days its cut-off is in the
			// real future.
			x.env.Clock = func() time.Time { return x.f.clock.Add(40 * 24 * time.Hour) }
		}, reason: "the cut-off is less than a day in the past"},
		{name: "client's destination without single_copy_ack", before: func(x *rmFix) {
			x.env.Destinations = func(name string) (string, string) {
				n, _ := testDestinations(name)
				return n, config.OwnerClient
			}
		}, reason: "the archive is on the client's own destination and the single copy was not acknowledged"},
		{name: "destination owner not known", before: func(x *rmFix) {
			x.env.Destinations = func(name string) (string, string) {
				n, _ := testDestinations(name)
				return n, ""
			}
		}, reason: "the owner of the archive's destination is not known"},
		{name: "failed snapshot listing", at: func(x *rmFix) {
			ids := x.f.rs.SnapshotIDs(x.f.repo())
			x.f.rs.MakeUnreadable(x.f.repo(), ids[0])
		}, reason: "the snapshot listing was not clean"},
		{name: "full listing still needed after a rebuild", run: func(x *rmFix) job.Removal {
			os.Remove(x.f.p.Index(x.f.aid()))
			x.f.dc.Fault(dovecotmodel.Fault{Command: "fetch", Exit: 75, Stderr: "doveadm(alice@example.test): Error: fetch failed"})
			if r := x.one(); r.Archive.Removal.State != job.RemovalGrace {
				t.Fatalf("the rebuilt archive starts no grace: %+v %+v", r, r.Archive)
			}
			x.f.clock = x.f.clock.Add(25 * time.Hour)
			return x.one().Archive.Removal
		}, reason: "the index was rebuilt and no run has listed every folder in full since"},
	} {
		t.Run(c.name, func(t *testing.T) {
			x := newRmFix(t)
			m := x.deliver("INBOX", "old message\n", x.old(), "S")
			x.ready()
			if c.before != nil {
				c.before(x)
			}
			if c.at != nil {
				x.at = func(p string) {
					if p == "start" && c.at != nil {
						c.at(x)
						c.at = nil
					}
				}
			}
			var rm job.Removal
			if c.run != nil {
				rm = c.run(x)
			} else {
				rm = x.one().Archive.Removal
			}
			if rm.State != job.RemovalSkipped || !strings.Contains(rm.Reason, c.reason) {
				t.Errorf("removal %+v, want skipped: %s", rm, c.reason)
			}
			if !x.has("INBOX", m) || len(x.expunges()) != 0 || x.restores() != 0 {
				t.Errorf("removed: message there %v, expunges %q, restores %d", x.has("INBOX", m), x.expunges(), x.restores())
			}
		})
	}
}

// A freeze, an end or a settings change that keeps more mail, arriving
// while removal runs, stops it within minutes (R0.1, plan 9.1 "frozen
// means frozen"): the inventory is checked again before each folder and
// before each read-back group. a and b are in two snapshots, so two
// groups; the change comes with the inventory 11 minutes old, after the
// first group's read-back or after its expunge. Nothing is expunged and
// nothing is read back after it.
func TestRemovalStopsOnAChangeDuringTheJob(t *testing.T) {
	for _, c := range []struct {
		name    string
		keepOff bool
		change  func(x *rmFix)
		reason  string
	}{
		{name: "frozen", change: func(x *rmFix) { x.domain().State, x.domain().FrozenBy = "frozen", []string{"panel"} },
			reason: "the domain is now frozen in the inventory"},
		{name: "ended", change: func(x *rmFix) { x.archive().Domains = nil },
			reason: "the domain is no longer listed with archiving on in the inventory"},
		{name: "mode copy", change: func(x *rmFix) { x.archive().Mode = "copy" }, reason: "the mode is now copy"},
		{name: "minimum age raised", change: func(x *rmFix) { x.archive().AgeDays = 365 },
			reason: "the minimum age is now 365 days, more than the 30 this removal began with"},
		{name: "keep_flagged switched on", keepOff: true, change: func(x *rmFix) { x.archive().KeepFlagged = true },
			reason: "keep_flagged was switched on"},
	} {
		for _, point := range []string{"after-readback", "before-record"} {
			t.Run(c.name+" at "+point, func(t *testing.T) {
				x := newRmFix(t)
				if c.keepOff {
					x.archive().KeepFlagged = false
				}
				a := x.deliver("INBOX", "first message\n", x.old(), "S")
				x.ready()
				b := x.deliver("INBOX.Work", "second message\n", x.old(), "S")
				if out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", true); err != nil || !out.Results[0].OK {
					t.Fatalf("%+v %v", out, err)
				}
				if x.contentOf("first message\n").Snap == x.contentOf("second message\n").Snap {
					t.Fatal("the two messages are in one snapshot")
				}
				expunges, restores := -1, -1
				x.at = func(p string) {
					if p == point && expunges < 0 {
						c.change(x)
						x.f.clock = x.f.clock.Add(11 * time.Minute)
						expunges, restores = len(x.expunges()), x.restores()
					}
				}
				rm := x.one().Archive.Removal
				if rm.State != job.RemovalStopped || rm.Reason != c.reason {
					t.Errorf("removal %+v, want stopped: %s", rm, c.reason)
				}
				if expunges < 0 {
					t.Fatal("the job never reached " + point)
				}
				if n := len(x.expunges()); n != expunges {
					t.Errorf("%d expunges after the change", n-expunges)
				}
				if n := x.restores(); n != restores {
					t.Errorf("%d read-backs after the change", n-restores)
				}
				if x.has("INBOX", a) != (point == "after-readback") || !x.has("INBOX.Work", b) {
					t.Errorf("first message there %v, second %v", x.has("INBOX", a), x.has("INBOX.Work", b))
				}
			})
		}
	}
}

// A mailbox whose lock a restore holds is skipped this run, with a
// warning; the other mailboxes go on.
func TestRemovalSkipsALockedMailbox(t *testing.T) {
	x := newRmFix(t)
	x.f.dc.AddUser(bob, -1)
	ma := x.deliver("INBOX", "old message\n", x.old(), "S")
	mb := x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's old message\n", Received: x.old(), Flags: "S"})
	x.ready()
	release, err := job.LockMailbox(context.Background(), x.f.p.State, alice, 0)
	if err != nil {
		t.Fatal(err)
	}
	r := x.one()
	release()
	if r.Archive.Removal.State != job.RemovalDone || r.Archive.Removal.Removed != 1 || !x.has("INBOX", ma) {
		t.Errorf("removal %+v", r.Archive.Removal)
	}
	if _, ok := x.f.dc.File(bob, "INBOX", mb); ok {
		t.Error("bob's mailbox was not removed from")
	}
	if !strings.Contains(strings.Join(r.Archive.Warnings, "\n"), "mailbox "+alice+" is busy") {
		t.Errorf("warnings %q", r.Archive.Warnings)
	}
}

// graceOf is the index's grace row.
func (x *rmFix) graceOf() *index.Grace {
	x.t.Helper()
	var g *index.Grace
	x.f.read(func(r *index.ReadTx) error {
		var err error
		g, err = r.Grace()
		return err
	})
	return g
}

// The grace (R0.6): removal waits removal_grace_hours after the settings
// widen it, only counting what it would remove, which the index keeps
// for the screens; a new archive, a rebuilt one and a resumed or adopted
// one start one, since they start without mode_seen. Setting the mode
// back to copy cancels it; a narrower setting starts none.
func TestRemovalGrace(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.deliver("INBOX", "older message\n", x.old().Add(-time.Hour), "S")
	r := x.one()
	start := x.f.clock
	rm := r.Archive.Removal
	if rm.State != job.RemovalGrace || rm.Due != stamp(start.Add(24*time.Hour)) || rm.Candidates != 2 || rm.Removed != 0 {
		t.Fatalf("new archive: %+v", rm)
	}
	if r.Note != "removal waits for its grace period until "+rm.Due {
		t.Errorf("note %q", r.Note)
	}
	if g := x.graceOf(); g == nil || g.Due != start.Add(24*time.Hour).Unix() || g.Messages != 2 || g.Bytes != uint64(len("old message\nolder message\n")) {
		t.Errorf("grace row %+v", g)
	}
	if s, err := index.ReadSummary(x.f.p.Summary(x.f.aid())); err != nil || s.Grace == nil || s.Grace.Messages != 2 {
		t.Errorf("summary grace %+v %v", s.Grace, err)
	}
	x.escrow()
	// Still in the grace 23 hours later.
	if rm := x.oneAfter(22 * time.Hour).Archive.Removal; rm.State != job.RemovalGrace {
		t.Errorf("23 hours in: %+v", rm)
	}
	// Narrower settings (a larger minimum age) start no grace.
	x.archive().AgeDays = 40
	if rm := x.oneAfter(2 * time.Hour).Archive.Removal; rm.State != job.RemovalDone || rm.Removed != 2 || x.has("INBOX", m) {
		t.Errorf("after the grace: %+v", rm)
	}
	if x.graceOf() != nil {
		t.Error("the grace row is still there")
	}

	// A smaller age widens removal: a new grace.
	x.deliver("INBOX", "third\n", x.f.clock.Add(-35*24*time.Hour), "S")
	x.archive().AgeDays = 30
	if rm := x.one().Archive.Removal; rm.State != job.RemovalGrace || rm.Candidates != 1 {
		t.Errorf("age 40 to 30: %+v", rm)
	}
	// The cancel: mode back to copy clears the grace; copy-delete again
	// starts a new one.
	x.archive().Mode = "copy"
	if rm := x.one().Archive.Removal; rm.Reason != "mode is copy" || x.graceOf() != nil {
		t.Errorf("cancel: %+v %+v", rm, x.graceOf())
	}
	x.archive().Mode = ModeCopyDelete
	if rm := x.oneAfter(23 * time.Hour).Archive.Removal; rm.State != job.RemovalGrace || rm.Due != stamp(x.f.clock.Add(24*time.Hour)) {
		t.Errorf("copy-delete again: %+v", rm)
	}
	if len(x.expunges()) != 1 {
		t.Errorf("expunges %d", len(x.expunges()))
	}
}

// The three initial cases beside a new archive: a rebuilt index, a
// resumed archive (held while its domain was off, listed again) and an
// adopted one each start a grace (their mode_seen is reset: adopt_test,
// lifecycle_test and the index's replay test pin the reset).
func TestRemovalGraceAfterRebuildResumeAndAdoption(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	os.Remove(x.f.p.Index(x.f.aid()))
	if rm := x.one().Archive.Removal; rm.State != job.RemovalGrace {
		t.Errorf("rebuilt: %+v", rm)
	}
	x.f.clock = x.f.clock.Add(25 * time.Hour)
	if err := x.writer().UpdateMeta(func(m *index.Meta) error {
		m.State, m.HeldReason, m.HeldSince, m.StateSince = StateHeld, HeldOff, x.f.clock.Unix(), x.f.clock.Unix()
		return nil
	}); err != nil {
		t.Fatal(err)
	}
	x.runs++
	out, _ := x.run(time.Hour)
	if len(out.Results) != 1 || out.Results[0].Archive.Removal.State != job.RemovalGrace {
		t.Errorf("resumed: %+v", out.Results)
	}
	x.f.clock = x.f.clock.Add(25 * time.Hour)
	// Adoption resets mode_seen and age_seen as resumption does
	// (takeBinding).
	if err := x.writer().UpdateMeta(func(m *index.Meta) error { m.ModeSeen, m.AgeSeen = "", 0; return nil }); err != nil {
		t.Fatal(err)
	}
	if rm := x.one().Archive.Removal; rm.State != job.RemovalGrace {
		t.Errorf("adopted: %+v", rm)
	}
	if !x.has("INBOX", m) || len(x.expunges()) != 0 {
		t.Error("removed during a grace")
	}
	if rm := x.oneAfter(25 * time.Hour).Archive.Removal; rm.State != job.RemovalDone || rm.Removed != 1 {
		t.Errorf("after the grace: %+v", rm)
	}
}

func TestWidens(t *testing.T) {
	for _, c := range []struct {
		seenMode string
		seenAge  int64
		mode     string
		age      int
		want     bool
	}{
		{"", 0, ModeCopyDelete, 365, true},
		{"copy", 365, ModeCopyDelete, 365, true},
		{ModeCopyDelete, 0, ModeCopyDelete, 365, true},
		{ModeCopyDelete, 365, ModeCopyDelete, 180, true},
		{ModeCopyDelete, 365, ModeCopyDelete, 365, false},
		{ModeCopyDelete, 180, ModeCopyDelete, 365, false},
		{ModeCopyDelete, 365, "copy", 30, false},
		{"", 0, "copy", 30, false},
	} {
		if got := widens(index.Meta{ModeSeen: c.seenMode, AgeSeen: c.seenAge}, c.mode, c.age); got != c.want {
			t.Errorf("%+v: %v", c, got)
		}
	}
}

// What the second listing (R6f) proves. An expunge that removes nothing
// with exit 0 records no removal and raises expunge-ineffective, which
// stops removal; a message outside the batch that vanished meanwhile (a
// mail client) stops the mailbox for this run; an Error: line fails the
// batch, and the journal it leaves is resolved by the next run's listing.
func TestRemovalSecondListing(t *testing.T) {
	t.Run("silent exit 0", func(t *testing.T) {
		x := newRmFix(t)
		m := x.deliver("INBOX", "old message\n", x.old(), "S")
		x.ready()
		x.f.dc.Fault(dovecotmodel.Fault{Command: "expunge", Exit: 0})
		r := x.one()
		rm := r.Archive.Removal
		if rm.State != job.RemovalStopped || !strings.Contains(rm.Reason, "did not remove 1 message") || rm.Removed != 0 || !x.has("INBOX", m) {
			t.Errorf("removal %+v", rm)
		}
		if a := x.alarms(); len(a) != 1 || a[0] != index.AlarmExpungeIneffective {
			t.Errorf("alarms %q", a)
		}
		if g := x.gone(); len(g) != 0 {
			t.Errorf("gone %v", g)
		}
		if len(x.removalLines()) != 0 {
			t.Error("a removal line was written")
		}
		var j *index.Journal
		x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
		if j != nil {
			t.Errorf("journal left %+v", j)
		}
		x.f.dc.Fault(dovecotmodel.Fault{})
		if rm := x.oneAfter(25 * time.Hour).Archive.Removal; rm.State != job.RemovalSkipped || rm.Reason != "an alarm of the archive is not acknowledged" {
			t.Errorf("next run %+v", rm)
		}
	})
	t.Run("a message outside the batch vanished", func(t *testing.T) {
		x := newRmFix(t)
		m := x.deliver("INBOX", "old message\n", x.old(), "S")
		other := x.deliver("INBOX", "young message\n", x.young(), "S")
		x.f.dc.AddUser(bob, -1)
		mb := x.f.dc.Deliver(bob, "INBOX", testutil.Mail{Body: "bob's old message\n", Received: x.old(), Flags: "S"})
		x.ready()
		x.at = func(p string) {
			if p == "after-expunge" && x.has("INBOX", other) {
				x.f.dc.Delete(alice, "INBOX", other)
			}
		}
		r := x.one()
		rm := r.Archive.Removal
		if rm.State != job.RemovalDone || rm.Removed != 2 || x.has("INBOX", m) {
			t.Errorf("removal %+v", rm)
		}
		if _, ok := x.f.dc.File(bob, "INBOX", mb); ok {
			t.Error("the next mailbox was not removed from")
		}
		if !strings.Contains(strings.Join(r.Archive.Warnings, "\n"), "1 message outside the expunge went while it ran") {
			t.Errorf("warnings %q", r.Archive.Warnings)
		}
		if g := x.gone(); g[index.GoneRemoved] != 2 {
			t.Errorf("gone %v", g)
		}
		// The next run records the vanished message gone by the user.
		x.one()
		if g := x.gone(); g[index.GoneRemoved] != 2 || g[index.GoneMailbox] != 1 {
			t.Errorf("gone after the next run %v", g)
		}
	})
	t.Run("an error line", func(t *testing.T) {
		x := newRmFix(t)
		m := x.deliver("INBOX", "old message\n", x.old(), "S")
		x.ready()
		x.f.dc.Fault(dovecotmodel.Fault{Command: "expunge", Exit: 0, Run: true, Stderr: "doveadm(alice@example.test): Error: Mailbox INBOX: sync failed", Times: 1})
		rm := x.one().Archive.Removal
		if rm.State != job.RemovalStopped || !strings.Contains(rm.Reason, "doveadm expunge") || rm.Removed != 0 {
			t.Errorf("removal %+v", rm)
		}
		if x.has("INBOX", m) {
			t.Fatal("the fault did not run the expunge")
		}
		// The journal stays until the next run's listing resolves it:
		// the pair is gone, so it is recorded removed then, once.
		var j *index.Journal
		x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
		if j == nil || len(j.Pairs) != 1 {
			t.Fatalf("journal %+v", j)
		}
		x.one()
		x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
		if g := x.gone(); j != nil || g[index.GoneRemoved] != 1 || len(g) != 1 {
			t.Errorf("after the next run: journal %+v gone %v", j, g)
		}
	})
}

// The cap (R3) bounds each scheduled run: per mailbox at most
// max(removal_cap_messages, removal_cap_percent of its live messages),
// oldest first; the rest waits and the result says capped.
func TestRemovalCap(t *testing.T) {
	x := newRmFix(t)
	x.env.Copy.Archive.RemovalCapMessages, x.env.Copy.Archive.RemovalCapPercent = 2, 10
	var bases []string
	for i := 0; i < 5; i++ {
		bases = append(bases, x.deliver("INBOX", "message "+strconv.Itoa(i)+"\n", x.old().Add(time.Duration(i)*time.Hour), "S"))
	}
	x.ready()
	r := x.one()
	if rm := r.Archive.Removal; rm.State != job.RemovalDone || rm.Candidates != 5 || rm.Removed != 2 || rm.Capped != 3 {
		t.Fatalf("first run %+v", rm)
	}
	if r.Note != "removal capped: 3 messages wait for the next run" {
		t.Errorf("note %q", r.Note)
	}
	if x.has("INBOX", bases[0]) || x.has("INBOX", bases[1]) || !x.has("INBOX", bases[2]) {
		t.Error("the cap did not take the oldest first")
	}
	if rm := x.one().Archive.Removal; rm.Removed != 2 || rm.Capped != 1 {
		t.Errorf("second run %+v", rm)
	}
	if rm := x.one().Archive.Removal; rm.Removed != 1 || rm.Capped != 0 {
		t.Errorf("third run %+v", rm)
	}
	for _, ex := range x.expunges() {
		if n := strings.Count(strings.Join(ex, " "), " uid "); n > 2 {
			t.Errorf("an expunge of %d pairs", n)
		}
	}
	// The percentage: 10 % of 30 live messages is 3, above the 2.
	y := newRmFix(t)
	y.env.Copy.Archive.RemovalCapMessages, y.env.Copy.Archive.RemovalCapPercent = 2, 10
	for i := 0; i < 30; i++ {
		y.deliver("INBOX", "m "+strconv.Itoa(i)+"\n", y.old(), "S")
	}
	y.ready()
	if rm := y.one().Archive.Removal; rm.Removed != 3 || rm.Capped != 27 {
		t.Errorf("percentage cap %+v", rm)
	}
}

// cleanup runs the copy with the removal of clean-up plan id (5.4), the
// way archive-cleanup does.
func (x *rmFix) cleanup(id string) job.Removal {
	x.t.Helper()
	x.f.clock = x.f.clock.Add(time.Hour)
	x.f.rs.SetNow(x.f.clock)
	env := x.env.Copy
	env.LockWait = time.Minute
	fresh := x.env.fresh(x.inv, x.f.clock)
	env.Remove = func(ctx context.Context, rr *Removing) job.Removal {
		return rr.Remove(ctx, RemovalOptions{Inventory: fresh, Clock: x.env.clock, DestTime: x.env.DestTime, Plan: id, hooks: x.env.removalHooks})
	}
	res := Copy(context.Background(), env, x.f.cd)
	if !res.OK() || res.Removal == nil {
		x.t.Fatalf("clean-up run %+v", res)
	}
	return *res.Removal
}

// plan stores a clean-up plan of the messages named, by folder and base.
func (x *rmFix) plan(cutoff time.Time, expires time.Time, msgs map[string][]string) string {
	x.t.Helper()
	var items []index.PlanItem
	for folder, bases := range msgs {
		fo := x.f.folder(alice, folder)
		for _, b := range bases {
			var it index.PlanItem
			x.f.read(func(r *index.ReadTx) error {
				return r.ForEachInstance(fo.FGUID, fo.UIDValidity, func(in index.Instance) error {
					if in.GUID == b {
						it = index.PlanItem{FGUID: fo.FGUID, UIDValidity: fo.UIDValidity, UID: in.UID, GUID: b}
					}
					return nil
				})
			})
			if it.UID == 0 {
				x.t.Fatalf("no instance %s", b)
			}
			items = append(items, it)
		}
	}
	id, err := x.writer().Plan(index.Plan{Kind: "cleanup", Cutoff: cutoff.Unix(), Created: x.f.clock.Unix(), Expires: expires.Unix(),
		Mailboxes: []index.PlanMailbox{{Login: alice, Items: uint32(len(items))}}},
		func(add func(index.PlanItem) error) error {
			for _, it := range items {
				if err := add(it); err != nil {
					return err
				}
			}
			return nil
		})
	if err != nil {
		x.t.Fatal(err)
	}
	return id
}

// A clean-up removes only the intersection of the fresh candidates with
// its plan, with no cap and no grace, whatever the mode, with why
// cleanup; an expired plan and one that is not this archive's are
// refused with nothing done.
func TestRemovalCleanupPlan(t *testing.T) {
	x := newRmFix(t)
	x.archive().Mode = "copy"
	x.env.Copy.Archive.RemovalCapMessages, x.env.Copy.Archive.RemovalCapPercent = 1, 1
	a := x.deliver("INBOX", "a\n", x.old(), "S")
	b := x.deliver("INBOX", "b\n", x.old(), "S")
	c := x.deliver("INBOX", "c\n", x.old(), "S")
	fl := x.deliver("INBOX", "flagged\n", x.old(), "FS")
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	cut := x.f.clock.Add(-7 * 24 * time.Hour)
	expired := x.plan(cut, x.f.clock.Add(30*time.Minute), map[string][]string{"INBOX": {a}})
	if rm := x.cleanup(expired); rm.State != job.RemovalSkipped || !strings.Contains(rm.Reason, "expired") {
		t.Errorf("expired plan %+v", rm)
	}
	if rm := x.cleanup("p0123456789abcdef"); rm.State != job.RemovalSkipped || !strings.Contains(rm.Reason, "is not a plan of this archive") {
		t.Errorf("foreign plan %+v", rm)
	}
	// A plan whose cut-off is less than a day old is refused.
	recent := x.plan(x.f.clock.Add(-time.Hour), x.f.clock.Add(24*time.Hour), map[string][]string{"INBOX": {a}})
	if rm := x.cleanup(recent); rm.State != job.RemovalSkipped || rm.Reason != "the cut-off is less than a day in the past" {
		t.Errorf("recent plan %+v", rm)
	}
	// So is one less than a day before the arithmetic clock, when that
	// clock is behind the real one.
	behind := x.f.clock.Add(-10 * 24 * time.Hour)
	x.env.Clock = func() time.Time { return behind }
	recent = x.plan(behind.Add(-time.Hour), x.f.clock.Add(24*time.Hour), map[string][]string{"INBOX": {a}})
	if rm := x.cleanup(recent); rm.State != job.RemovalSkipped || rm.Reason != "the cut-off is less than a day in the past" {
		t.Errorf("recent plan, arithmetic clock behind %+v", rm)
	}
	x.env.Clock = func() time.Time { return x.f.clock }
	if len(x.expunges()) != 0 || x.restores() != 0 {
		t.Errorf("expunges %q, restores %d", x.expunges(), x.restores())
	}
	id := x.plan(cut, x.f.clock.Add(24*time.Hour), map[string][]string{"INBOX": {a, b, fl}})
	rm := x.cleanup(id)
	if rm.State != job.RemovalDone || rm.Removed != 2 || rm.Capped != 0 || rm.Candidates != 2 {
		t.Errorf("clean-up %+v", rm)
	}
	if x.has("INBOX", a) || x.has("INBOX", b) || !x.has("INBOX", c) || !x.has("INBOX", fl) {
		t.Error("the clean-up did not remove exactly the plan's removable messages")
	}
	if g := x.gone(); g[index.GoneCleanup] != 2 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	for _, ls := range x.removalLines() {
		if ls[0].Reason != manifest.ReasonCleanup {
			t.Errorf("removal line %+v", ls[0])
		}
	}
}

// A clean-up takes a mailbox's candidates chunk by chunk, in key order,
// so a plan naming every message of a large mailbox never holds them all
// in memory; a candidate that stays (its live file changed) is passed,
// never taken again, and the job ends.
func TestRemovalCleanupInChunks(t *testing.T) {
	defer func(n int) { cleanupChunk = n }(cleanupChunk)
	cleanupChunk = 2
	x := newRmFix(t)
	x.archive().Mode = "copy"
	var bases []string
	for i := 0; i < 5; i++ {
		bases = append(bases, x.deliver("INBOX", fmt.Sprintf("message %d\n", i), x.old(), "S"))
	}
	if r := x.one(); !r.OK {
		t.Fatalf("%+v", r)
	}
	x.escrow()
	id := x.plan(x.f.clock.Add(-7*24*time.Hour), x.f.clock.Add(24*time.Hour), map[string][]string{"INBOX": bases})
	rewrite(t, x.f.dc, alice, "INBOX", bases[1])
	before := x.restores()
	rm := x.cleanup(id)
	if rm.State != job.RemovalDone || rm.Removed != 4 || rm.Candidates != 5 || rm.Capped != 0 {
		t.Errorf("clean-up %+v", rm)
	}
	for i, b := range bases {
		if x.has("INBOX", b) != (i == 1) {
			t.Errorf("message %d there: %v", i, x.has("INBOX", b))
		}
	}
	if n := x.restores() - before; n != 3 {
		t.Errorf("%d read-backs, want one per chunk of 2 (3)", n)
	}
}

// rmKilled stands for the process dying at a point of removal.
type rmKilled struct{}

// oneKilled runs archive --domain and dies at point.
func (x *rmFix) oneKilled(point string) (died bool) {
	x.t.Helper()
	return x.oneKilledAt(point, 1, false)
}

// oneKilledAt runs archive --domain and dies the nth time it reaches
// point. A test panic still runs the job's deferred calls, which a
// killed process would not: with keepSpool the removal spool is put back
// as it was at the kill, undoing what the deferred flush did to it.
func (x *rmFix) oneKilledAt(point string, nth int, keepSpool bool) (died bool) {
	x.t.Helper()
	spool := removalSpoolPath(x.f.p, x.f.aid())
	var kept []byte
	x.at = func(p string) {
		if p == point {
			if nth--; nth == 0 {
				if keepSpool {
					b, err := os.ReadFile(spool)
					if err != nil {
						x.t.Fatalf("no spool at %s: %v", point, err)
					}
					kept = b
				}
				panic(rmKilled{})
			}
		}
	}
	defer func() {
		x.at = nil
		if v := recover(); v != nil {
			if _, ok := v.(rmKilled); !ok {
				panic(v)
			}
			died = true
			if kept != nil {
				if err := os.WriteFile(spool, kept, 0o600); err != nil {
					x.t.Fatal(err)
				}
			}
		}
	}()
	x.one()
	return false
}

// repoRecords counts, per message GUID, what the repository records of
// its removal: removal lines, and gone lines with why removed.
func (x *rmFix) repoRecords() map[string]int {
	x.t.Helper()
	guids := map[string]string{} // fguid/uid -> guid
	out := map[string]int{}
	for _, s := range x.f.snapshots() {
		_, lines := x.f.manifestOf(s)
		for _, l := range lines {
			switch v := l.(type) {
			case *manifest.Add:
				guids[v.FGUID+"/"+strconv.Itoa(int(v.UID))] = v.GUID
			case *manifest.Removal:
				out[v.GUID]++
			case *manifest.Gone:
				if v.Why == index.GoneRemoved.String() {
					out[guids[v.FGUID+"/"+strconv.Itoa(int(v.UID))]]++
				}
			}
		}
	}
	return out
}

// A kill at each fault point: the next run removes nothing outside a
// batch, records each removal once in the index and once in the
// repository, and leaves no journal and no spool.
func TestRemovalKillPoints(t *testing.T) {
	for _, point := range []string{"after-readback", "after-journal", "after-expunge", "before-record", "after-spool"} {
		t.Run(point, func(t *testing.T) {
			x := newRmFix(t)
			var olds []string
			for i := 0; i < 3; i++ {
				olds = append(olds, x.deliver("INBOX", "old "+strconv.Itoa(i)+"\n", x.old(), "S"))
			}
			young := x.deliver("INBOX", "young\n", x.young(), "S")
			flagged := x.deliver("INBOX", "flagged\n", x.old(), "FS")
			x.ready()
			// After the spool and before the index: the spool holds lines
			// whose removal the index does not record yet.
			if !x.oneKilledAt(point, 1, point == "after-spool") {
				t.Fatalf("the run did not reach %s", point)
			}
			r := x.one()
			if !r.OK {
				t.Fatalf("the run after the kill %+v %+v", r, r.Archive)
			}
			x.one()
			if !x.has("INBOX", young) || !x.has("INBOX", flagged) {
				t.Error("a message outside the batch went")
			}
			for _, b := range olds {
				if x.has("INBOX", b) {
					t.Errorf("%s was not removed", b)
				}
			}
			if g := x.gone(); g[index.GoneRemoved] != 3 || len(g) != 1 {
				t.Errorf("gone %v", g)
			}
			rec := x.repoRecords()
			for _, b := range olds {
				if rec[b] != 1 {
					t.Errorf("the repository records the removal of %s %d times", b, rec[b])
				}
			}
			var j *index.Journal
			x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
			if j != nil {
				t.Errorf("journal %+v", j)
			}
			if _, err := os.Stat(removalSpoolPath(x.f.p, x.f.aid())); !os.IsNotExist(err) {
				t.Errorf("spool left: %v", err)
			}
			if a := x.alarms(); len(a) != 0 {
				t.Errorf("alarms %q", a)
			}
		})
	}
}

// Removal lines that the run's events snapshot could not carry (its
// backup failed) stay in the spool, and the next run writes them; the
// index records each removal once.
func TestRemovalSpoolIsCarried(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	x.at = func(p string) {
		if p == "before-record" {
			x.f.rs.Fault(resticmodel.Fault{Command: "backup", Exit: 1, Stderr: "Fatal: connection lost", Times: 1})
		}
	}
	r := x.one()
	x.at = nil
	if r.Archive.Removal.Removed != 1 || x.has("INBOX", m) {
		t.Fatalf("removal %+v", r.Archive.Removal)
	}
	if !strings.Contains(strings.Join(r.Archive.Warnings, "\n"), "the next run writes them") {
		t.Errorf("warnings %q", r.Archive.Warnings)
	}
	if len(x.removalLines()) != 0 {
		t.Fatal("the line reached the repository")
	}
	lines, err := readSpool(removalSpoolPath(x.f.p, x.f.aid()))
	if err != nil || len(lines) != 1 || lines[0].GUID != m {
		t.Fatalf("spool %+v %v", lines, err)
	}
	x.one()
	if ls := x.removalLines(); len(ls) != 1 || len(ls[m]) != 1 {
		t.Errorf("removal lines %v", ls)
	}
	if _, err := os.Stat(removalSpoolPath(x.f.p, x.f.aid())); !os.IsNotExist(err) {
		t.Errorf("spool left: %v", err)
	}
	if g := x.gone(); g[index.GoneRemoved] != 1 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
}

// The dry run (R4) counts per mailbox from the index alone: what would
// go (all of it, with the cap that bounds one run), what keep_flagged
// keeps, what is not confirmed yet and the restore folders; it changes
// nothing and runs no command.
func TestRemovalDryRun(t *testing.T) {
	x := newRmFix(t)
	x.env.Copy.Archive.RemovalCapMessages = 3
	x.deliver("INBOX", "old one\n", x.old(), "S")
	x.deliver("INBOX.Work", "old two\n", x.old(), "S")
	x.deliver("INBOX", "flagged\n", x.old(), "FS")
	x.deliver("INBOX", "young\n", x.young(), "S")
	x.deliver("INBOX.Restored 2026-01-02 0a1b2c3d", "restored\n", x.old(), "S")
	x.one()
	x.f.rs.Fault(resticmodel.Fault{Command: "dump", Exit: 1, Stderr: "Fatal: connection lost", Times: 1})
	x.deliver("INBOX", "unconfirmed\n", x.old(), "S")
	x.f.clock = x.f.clock.Add(time.Hour)
	if out, err := RunOne(context.Background(), x.env, x.inv, "example.test", "", true); err != nil || !out.Results[0].OK {
		t.Fatalf("%+v %v", out, err)
	}
	st, _ := os.Stat(x.f.p.Index(x.f.aid()))
	resticBefore, doveBefore := len(x.f.rs.Calls()), len(x.f.dc.Calls())
	env := DryRunEnv{Paths: x.f.p, Archive: x.env.Copy.Archive, MailFolderPrefix: "INBOX.", Destinations: testDestinations,
		Clock: func() time.Time { return x.f.clock }}
	for _, by := range [][2]string{{"example.test", ""}, {"", x.f.aid()}} {
		d, err := RemovalDryRun(env, x.inv, by[0], by[1])
		if err != nil {
			t.Fatal(err)
		}
		want := DryRun{Domain: "example.test", Archive: x.f.aid(), Cutoff: x.f.clock.Unix() - 30*86400,
			Mailboxes: []DryRunMailbox{{Mbx: 1, Login: alice, RemoveMessages: 2, RemoveBytes: uint64(len("old one\nold two\n")),
				CappedAt: 3, KeptFlagged: 1, NotConfirmed: 1, ExemptFolders: 1}},
			Total: DryRunTotal{RemoveMessages: 2, RemoveBytes: uint64(len("old one\nold two\n"))}}
		if jsonOf(d) != jsonOf(want) {
			t.Errorf("dry run\n%s\nwant\n%s", jsonOf(d), jsonOf(want))
		}
	}
	// A restore folder whose registration cannot be decoded is still
	// exempt; registrations that cannot be read at all fail the dry run.
	work := x.f.dc.FolderGUID(alice, "INBOX.Work")
	if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{work}, x.f.clock); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(x.f.p.ExemptDir(guidA), work+".json"), []byte("{\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if d, err := RemovalDryRun(env, x.inv, "example.test", ""); err != nil || d.Total.RemoveMessages != 1 || d.Mailboxes[0].ExemptFolders != 2 {
		t.Errorf("dry run with an undecodable registration %+v %v", d, err)
	}
	os.Chmod(x.f.p.ExemptDir(guidA), 0)
	_, err := RemovalDryRun(env, x.inv, "example.test", "")
	os.Chmod(x.f.p.ExemptDir(guidA), 0o700)
	if err == nil || !strings.Contains(err.Error(), "the restore folders of example.test could not be read") {
		t.Errorf("dry run with unreadable registrations: %v", err)
	}
	if len(x.f.rs.Calls()) != resticBefore || len(x.f.dc.Calls()) != doveBefore {
		t.Error("the dry run ran a command")
	}
	if st2, _ := os.Stat(x.f.p.Index(x.f.aid())); !st2.ModTime().Equal(st.ModTime()) || st2.Size() != st.Size() {
		t.Error("the dry run wrote the index")
	}
	// The document has the contract's keys (cli/archive-dry-run.json).
	var keys map[string]any
	json.Unmarshal([]byte(jsonOf(DryRun{Mailboxes: []DryRunMailbox{{}}})), &keys)
	mb := keys["mailboxes"].([]any)[0].(map[string]any)
	var got []string
	for k := range keys {
		got = append(got, k)
	}
	for k := range mb {
		got = append(got, "mailboxes."+k)
	}
	sort.Strings(got)
	if strings.Join(got, ",") != "archive,cutoff,domain,mailboxes,mailboxes.capped_at,mailboxes.exempt_folders,mailboxes.kept_flagged,mailboxes.login,mailboxes.mbx,mailboxes.not_confirmed,mailboxes.remove_bytes,mailboxes.remove_messages,total" {
		t.Errorf("keys %q", got)
	}
}

func jsonOf(v any) string {
	b, err := json.Marshal(v)
	if err != nil {
		panic(err)
	}
	return string(b)
}

// A restore from another archive into this copy-and-delete domain makes
// a folder of old mail (the restore keeps received dates) and registers
// it under this domain's GUID; the user renames it before the domain's
// next run. Removal leaves it whole, by its GUID, while the rest of the
// mailbox is removed from.
func TestRemovalCrossDomainRestoreRenamed(t *testing.T) {
	x := newRmFix(t)
	control := x.deliver("INBOX", "control message\n", x.old(), "S")
	x.ready()
	restored := "INBOX.Restored archive of bob 2026-11-07 4f2a9c1e"
	var bases []string
	for i := 0; i < 3; i++ {
		bases = append(bases, x.deliver(restored, "restored "+strconv.Itoa(i)+"\n", x.old(), "S"))
	}
	bases = append(bases, x.deliver(restored+".Work", "restored below\n", x.old(), "S"))
	g := x.f.dc.FolderGUID(alice, restored)
	gw := x.f.dc.FolderGUID(alice, restored+".Work")
	if err := registerExempt(x.f.p, guidA, "alice", reqID, []string{g, gw}, x.f.clock); err != nil {
		t.Fatal(err)
	}
	x.f.dc.RenameFolder(alice, restored, "INBOX.Old projects")
	r := x.one()
	if rm := r.Archive.Removal; rm.State != job.RemovalDone || rm.Removed != 1 || x.has("INBOX", control) {
		t.Fatalf("removal %+v", rm)
	}
	for i, b := range bases {
		folder := "INBOX.Old projects"
		if i == 3 {
			folder += ".Work"
		}
		if !x.has(folder, b) {
			t.Errorf("%s left %s", b, folder)
		}
	}
	for _, ex := range x.expunges() {
		if line := strings.Join(ex, " "); strings.Contains(line, g) || strings.Contains(line, gw) {
			t.Errorf("an expunge names the restore folder: %q", ex)
		}
	}
	if f := x.f.folder(alice, "INBOX.Old projects"); f.Exempt != reqID {
		t.Errorf("the run did not register the restore folder in the index: %+v", f)
	}
	// Later runs keep it whole too.
	if rm := x.oneAfter(25 * time.Hour).Archive.Removal; rm.Removed != 0 {
		t.Errorf("a later run removed %+v", rm)
	}
}

// Finding P2: removal adds no restic call to an archive with nothing to
// remove, and to one with something to remove it adds the clean listing
// (snapshots, list snapshots), one read-back per snapshot group, and the
// events snapshot of the removal lines with its confirmation (backup,
// dump).
func TestRemovalResticCalls(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "young\n", x.young(), "S")
	x.ready()
	before := x.f.resticCalls()
	x.one()
	quiet := diff(before, x.f.resticCalls())
	want := map[string]int{"cat config": 1, "unlock": 1, "snapshots": 1, "list snapshots": 1}
	if jsonOf(quiet) != jsonOf(want) {
		t.Errorf("nothing to remove: restic calls %v, want %v", quiet, want)
	}
	t.Logf("one run of an unchanged copy-and-delete archive, nothing to remove: %v", quiet)
	// New old mail in one folder: the run archives it (backup, dump) and
	// removes it at once.
	x.deliver("INBOX.Work", "old\n", x.old(), "S")
	before = x.f.resticCalls()
	if rm := x.one().Archive.Removal; rm.Removed != 1 {
		t.Fatalf("removal %+v", rm)
	}
	busy := diff(before, x.f.resticCalls())
	want = map[string]int{"cat config": 1, "unlock": 1, "snapshots": 2, "list snapshots": 2, "restore": 1, "backup": 2, "dump": 2}
	if jsonOf(busy) != jsonOf(want) {
		t.Errorf("one message archived and removed: restic calls %v, want %v", busy, want)
	}
	t.Logf("one run with new mail in one folder, archived and removed: %v", busy)
}

func diff(before, after map[string]int) map[string]int {
	out := map[string]int{}
	for k, v := range after {
		if n := v - before[k]; n != 0 {
			out[k] = n
		}
	}
	return out
}

// Removal keeps the process time limit: past it, it does not start, and
// it stops between read-back groups.
func TestRemovalKeepsTheTimeLimit(t *testing.T) {
	x := newRmFix(t)
	x.deliver("INBOX", "old one\n", x.old(), "S")
	x.ready()
	x.deliver("INBOX", "old two\n", x.old(), "S")
	x.at = func(p string) {
		if p == "start" {
			x.f.clock = x.f.clock.Add(time.Duration(x.env.Cfg.Archive.MaxRunHours) * time.Hour)
		}
	}
	r := x.one()
	if rm := r.Archive.Removal; rm.State != job.RemovalSkipped || rm.Reason != "the time limit of the run was reached" {
		t.Errorf("past the limit: %+v", rm)
	}
	x.at = func(p string) {
		if p == "after-readback" {
			x.f.clock = x.f.clock.Add(time.Duration(x.env.Cfg.Archive.MaxRunHours) * time.Hour)
		}
	}
	x.deliver("INBOX.Work", "old three\n", x.old(), "S")
	r = x.one()
	// Three snapshots, three groups: the first is removed, then the limit
	// stops the job.
	if rm := r.Archive.Removal; rm.State != job.RemovalStopped || rm.Reason != "the time limit of the run was reached" || rm.Removed != 1 || rm.Candidates != 3 {
		t.Errorf("reached during removal: %+v", rm)
	}
	if r.Note != "removal stopped after 1 of 3 messages; the rest waits for the next run" {
		t.Errorf("note %q", r.Note)
	}
}

// A folder whose removal takes several expunge batches: every batch runs
// with its own second listing, compared with the listing before it; each
// batch is recorded in its own transaction, and the journal keeps the
// pairs not yet recorded until the last.
func TestRemovalExpungeBatches(t *testing.T) {
	x := newRmFix(t)
	x.env.Copy.Doveadm.ExpungeBatch = 2
	var olds []string
	for i := 0; i < 5; i++ {
		olds = append(olds, x.deliver("INBOX", "old "+strconv.Itoa(i)+"\n", x.old(), "S"))
	}
	young := x.deliver("INBOX", "young\n", x.young(), "S")
	x.ready()
	var journals []int // the journal's pairs at each record point
	x.at = func(p string) {
		if p == "before-record" {
			var j *index.Journal
			x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
			n := -1
			if j != nil {
				n = len(j.Pairs)
			}
			journals = append(journals, n)
		}
	}
	r := x.one()
	x.at = nil
	rm := r.Archive.Removal
	if rm.State != job.RemovalDone || rm.Removed != 5 || rm.Candidates != 5 {
		t.Fatalf("removal %+v; warnings %q", rm, r.Archive.Warnings)
	}
	if w := strings.Join(r.Archive.Warnings, "\n"); strings.Contains(w, "outside the expunge") {
		t.Errorf("warnings %q", r.Archive.Warnings)
	}
	ex := x.expunges()
	if len(ex) != 3 {
		t.Fatalf("expunges %q, want 3 batches", ex)
	}
	for i, n := range []int{2, 2, 1} {
		if got := strings.Count(strings.Join(ex[i], " "), " uid "); got != n {
			t.Errorf("batch %d names %d pairs, want %d", i, got, n)
		}
	}
	// Each batch's transaction takes its pairs out of the journal, and
	// the last clears it.
	if len(journals) != 3 || journals[0] != 5 || journals[1] != 3 || journals[2] != 1 {
		t.Errorf("journal at each record %v, want the pairs not yet recorded (5, 3, 1)", journals)
	}
	for _, b := range olds {
		if x.has("INBOX", b) {
			t.Errorf("%s was not removed", b)
		}
	}
	if !x.has("INBOX", young) {
		t.Error("the young message went")
	}
	if g := x.gone(); g[index.GoneRemoved] != 5 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	rec := x.repoRecords()
	for _, b := range olds {
		if rec[b] != 1 {
			t.Errorf("the repository records the removal of %s %d times", b, rec[b])
		}
	}
	var j *index.Journal
	x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
	if j != nil {
		t.Errorf("journal left %+v", j)
	}
}

// A kill after the second of three expunge batches: the journal is still
// there, and the next run records each removal exactly once and clears
// it.
func TestRemovalKilledInTheSecondBatch(t *testing.T) {
	x := newRmFix(t)
	x.env.Copy.Doveadm.ExpungeBatch = 2
	var olds []string
	for i := 0; i < 5; i++ {
		olds = append(olds, x.deliver("INBOX", "old "+strconv.Itoa(i)+"\n", x.old(), "S"))
	}
	x.ready()
	if !x.oneKilledAt("after-expunge", 2, false) {
		t.Fatal("the run did not reach the second batch")
	}
	var j *index.Journal
	x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
	if j == nil || len(j.Pairs) != 3 {
		t.Fatalf("journal after the kill %+v, want the 3 pairs not recorded", j)
	}
	if g := x.gone(); g[index.GoneRemoved] != 2 {
		t.Errorf("gone after the kill %v, want the first batch", g)
	}
	if r := x.one(); !r.OK {
		t.Fatalf("the run after the kill %+v %+v", r, r.Archive)
	}
	x.one()
	for _, b := range olds {
		if x.has("INBOX", b) {
			t.Errorf("%s was not removed", b)
		}
	}
	if g := x.gone(); g[index.GoneRemoved] != 5 || len(g) != 1 {
		t.Errorf("gone %v", g)
	}
	rec := x.repoRecords()
	for _, b := range olds {
		if rec[b] != 1 {
			t.Errorf("the repository records the removal of %s %d times", b, rec[b])
		}
	}
	x.f.read(func(r *index.ReadTx) error { j, _ = r.Journal(); return nil })
	if j != nil {
		t.Errorf("journal left %+v", j)
	}
	if _, err := os.Stat(removalSpoolPath(x.f.p, x.f.aid())); !os.IsNotExist(err) {
		t.Errorf("spool left: %v", err)
	}
}

// The spool's directory is synced when the spool is created, before the
// index records the removal it carries, so a power loss cannot take the
// spool's entry away while the index keeps the removal; an append to a
// spool that exists syncs the file alone.
func TestAppendSpoolSyncsItsDirectoryWhenItCreatesIt(t *testing.T) {
	defer func(f func(string) error) { spoolSyncDir = f }(spoolSyncDir)
	var synced []string
	spoolSyncDir = func(dir string) error {
		synced = append(synced, dir)
		return syncDir(dir)
	}
	dir := t.TempDir()
	path := filepath.Join(dir, "removal-spool.jsonl")
	line := func() []*manifest.Removal {
		return []*manifest.Removal{{FGUID: strings.Repeat("ab", 16), UIDValidity: 1, UID: 1, GUID: "g", SHA: strings.Repeat("0", 64), Job: "j", Reason: manifest.ReasonAge}}
	}
	if err := appendSpool(path, line()); err != nil {
		t.Fatal(err)
	}
	if len(synced) != 1 || synced[0] != dir {
		t.Fatalf("synced %q after the create, want %s", synced, dir)
	}
	if err := appendSpool(path, line()); err != nil {
		t.Fatal(err)
	}
	if len(synced) != 1 {
		t.Errorf("synced %q after an append", synced)
	}
	spoolSyncDir = func(string) error { return os.ErrPermission }
	if err := appendSpool(filepath.Join(dir, "other.jsonl"), line()); err == nil {
		t.Error("a directory that could not be synced gave no error")
	}
}

// On the client's own destination, removal runs once the single copy is
// acknowledged.
func TestRemovalClientDestinationAcknowledged(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	x.env.Destinations = func(name string) (string, string) {
		n, _ := testDestinations(name)
		return n, config.OwnerClient
	}
	x.archive().SingleCopyAck = true
	if rm := x.removal(); rm.State != job.RemovalDone || rm.Removed != 1 || x.has("INBOX", m) {
		t.Errorf("removal %+v", rm)
	}
}

// The clock check reads the server's real clock, never the arithmetic
// clock of RELICAL_TEST_NOW (contract 4.3): with the arithmetic clock
// three days ahead and the destination agreeing with the real clock,
// removal runs and measures no skew.
func TestRemovalClockIgnoresTheArithmeticClock(t *testing.T) {
	x := newRmFix(t)
	m := x.deliver("INBOX", "old message\n", x.old(), "S")
	x.ready()
	x.env.Clock = func() time.Time { return x.f.clock.Add(3 * 24 * time.Hour) }
	r := x.one()
	if rm := r.Archive.Removal; rm.State != job.RemovalDone || rm.Removed != 1 || x.has("INBOX", m) {
		t.Errorf("removal %+v", rm)
	}
	if s := r.Archive.ClockSkewSeconds; s == nil || *s != 0 {
		t.Errorf("skew %v, want 0", s)
	}
}

// Read-back faults count in a row: a read-back that brings back every
// file resets the count, so fault, success, fault, fault for one
// snapshot raises no alarm.
func TestRemovalReadBackFaultsCountInARow(t *testing.T) {
	x := newRmFix(t)
	x.env.Copy.Archive.RemovalCapMessages, x.env.Copy.Archive.RemovalCapPercent = 1, 1
	for i := 0; i < 4; i++ {
		x.deliver("INBOX", "old "+strconv.Itoa(i)+"\n", x.old().Add(time.Duration(i)*time.Hour), "S")
	}
	x.ready()
	snap := x.contentOf("old 0\n").Snap
	for i := 1; i < 4; i++ {
		if x.contentOf("old "+strconv.Itoa(i)+"\n").Snap != snap {
			t.Fatal("the messages are not in one snapshot")
		}
	}
	faults := func() int {
		var s index.Snapshot
		x.f.read(func(r *index.ReadTx) error { s, _, _ = r.SnapshotN(snap); return nil })
		return int(s.DumpFailures)
	}
	for i, fault := range []bool{true, false, true, true} {
		if fault {
			x.f.rs.Fault(resticmodel.Fault{Command: "restore", Exit: 0, Stdout: "", Times: 1})
		}
		rm := x.one().Archive.Removal
		want := 0
		if !fault {
			want = 1
		}
		if rm.State != job.RemovalDone || rm.Removed != want {
			t.Fatalf("run %d: %+v", i+1, rm)
		}
		if n, w := faults(), []int{1, 0, 1, 2}[i]; n != w {
			t.Errorf("run %d: %d faults in a row, want %d", i+1, n, w)
		}
	}
	if a := x.alarms(); len(a) != 0 {
		t.Errorf("alarms %q", a)
	}
}

// Scheduled removal takes a mailbox's candidates in chunks of
// cleanupChunk too, oldest first across the chunks, up to the cap: a cap
// of 100 percent never holds every old message of a large mailbox in
// memory at once.
func TestRemovalScheduledInChunks(t *testing.T) {
	defer func(n int) { cleanupChunk = n }(cleanupChunk)
	cleanupChunk = 2
	for _, c := range []struct {
		name                 string
		capMessages, percent int
		removed, capped      int
		readBacks            int
	}{
		{"cap of every message", 1, 100, 5, 0, 3},
		{"cap of three", 3, 1, 3, 2, 2},
	} {
		t.Run(c.name, func(t *testing.T) {
			x := newRmFix(t)
			x.env.Copy.Archive.RemovalCapMessages, x.env.Copy.Archive.RemovalCapPercent = c.capMessages, c.percent
			// Delivered newest first, so the oldest are not the first
			// UIDs.
			bases := make([]string, 5)
			for i := 4; i >= 0; i-- {
				bases[i] = x.deliver("INBOX", fmt.Sprintf("message %d\n", i), x.old().Add(time.Duration(i)*time.Hour), "S")
			}
			x.ready()
			before := x.restores()
			rm := x.one().Archive.Removal
			if rm.State != job.RemovalDone || rm.Removed != c.removed || rm.Candidates != 5 || rm.Capped != c.capped {
				t.Errorf("removal %+v", rm)
			}
			for i, b := range bases {
				if x.has("INBOX", b) != (i >= c.removed) {
					t.Errorf("message %d there: %v", i, x.has("INBOX", b))
				}
			}
			if n := x.restores() - before; n != c.readBacks {
				t.Errorf("%d read-backs, want one per chunk of 2 (%d)", n, c.readBacks)
			}
		})
	}
}
