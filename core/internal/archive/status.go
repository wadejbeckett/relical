package archive

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// DomainRef names a domain by its panel id, name and GUID.
type DomainRef struct {
	ID   string `json:"id"`
	Name string `json:"name"`
	GUID string `json:"guid"`
}

// SubscriptionRef names a subscription by its panel id and name.
type SubscriptionRef struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// StatusAlarm is an unacknowledged alarm of an archive.
type StatusAlarm struct {
	ID     string `json:"id"`
	Kind   string `json:"kind"`
	Raised string `json:"raised"`
	Detail string `json:"detail"`
}

// StatusGrace is a removal waiting for its grace period.
type StatusGrace struct {
	Due      string `json:"due"`
	Messages uint32 `json:"messages"`
	Bytes    uint64 `json:"bytes"`
}

// StatusMailbox is one archived mailbox: every message instance the
// archive recorded for it (live or gone), those still in the mailbox,
// those Relical removed, its folders and its oldest and newest received
// dates.
type StatusMailbox struct {
	Mbx          uint32   `json:"mbx"`
	Logins       []string `json:"logins"`
	Live         bool     `json:"live"`
	Messages     uint64   `json:"messages"`
	Bytes        uint64   `json:"bytes"`
	LiveMessages uint64   `json:"live_messages"`
	Removed      uint64   `json:"removed"`
	Folders      int      `json:"folders"`
	Oldest       *string  `json:"oldest"`
	Newest       *string  `json:"newest"`
}

// Status is what archive-status prints (contract 4.3).
type Status struct {
	Archive           string          `json:"archive"`
	Domain            DomainRef       `json:"domain"`
	Subscription      SubscriptionRef `json:"subscription"`
	State             string          `json:"state"`
	StateSince        *string         `json:"state_since"`
	HeldSince         *string         `json:"held_since"`
	HeldReason        *string         `json:"held_reason"`
	PurgeDue          *string         `json:"purge_due"`
	Mode              string          `json:"mode"`
	IntervalHours     *int64          `json:"interval_hours"`
	LastRun           *string         `json:"last_run"`
	LastSuccess       *string         `json:"last_success"`
	NextDue           *string         `json:"next_due"`
	Messages          uint64          `json:"messages"`
	Contents          uint64          `json:"contents"`
	ArchivedBytes     uint64          `json:"archived_bytes"`
	StoredBytes       uint64          `json:"stored_bytes"`
	StoredBytesAt     *string         `json:"stored_bytes_at"`
	StoredBytesMethod *string         `json:"stored_bytes_method"`
	ConfirmedPercent  float64         `json:"confirmed_percent"`
	PendingBatches    int             `json:"pending_batches"`
	BehindBytes       int64           `json:"behind_bytes"`
	FirstPassComplete bool            `json:"first_pass_complete"`
	OldestMessage     *string         `json:"oldest_message"`
	NewestMessage     *string         `json:"newest_message"`
	Grace             *StatusGrace    `json:"grace"`
	Alarms            []StatusAlarm   `json:"alarms"`
	Mailboxes         []StatusMailbox `json:"mailboxes"`
}

// DueSlack is how long before its interval has passed an archive is due
// (plan 5.8's due rule).
const DueSlack = 30 * time.Minute

// FindArchive returns the owner file of the archive named by aid, or by
// domain: the archive that is not retired whose owner file gives that
// name now. When several do, the one whose binding the last validated
// inventory listed is taken; when that does not settle it, the archives
// are named and the caller gives --archive.
func FindArchive(p Paths, aid, domain string) (keys.Owner, error) {
	if (aid == "") == (domain == "") {
		return keys.Owner{}, errors.New("give exactly one of --domain and --archive")
	}
	if aid != "" {
		o, err := keys.ReadOwner(p.Keys, aid)
		if errors.Is(err, fs.ErrNotExist) {
			return keys.Owner{}, fmt.Errorf("no archive %s", aid)
		}
		return o, err
	}
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if err != nil {
		return keys.Owner{}, err
	}
	if err := ownerProblems(problems); err != nil {
		return keys.Owner{}, err
	}
	var match []keys.Owner
	for _, o := range owners {
		if !o.IsRetired() && o.DomainName == domain {
			match = append(match, o)
		}
	}
	if len(match) > 1 {
		if l := readLast(p); l != nil {
			var listed []keys.Owner
			for _, o := range match {
				if has(l.Listed, o.Binding) {
					listed = append(listed, o)
				}
			}
			if len(listed) == 1 {
				match = listed
			}
		}
	}
	switch len(match) {
	case 0:
		return keys.Owner{}, fmt.Errorf("no archive of domain %s", domain)
	case 1:
		return match[0], nil
	}
	var aids []string
	for _, o := range match {
		aids = append(aids, o.AID)
	}
	sort.Strings(aids)
	return keys.Owner{}, fmt.Errorf("domain %s names the archives %s: give --archive", domain, strings.Join(aids, ", "))
}

func strPtr(s string) *string {
	if s == "" {
		return nil
	}
	return &s
}

func unixPtr(v int64) *string {
	if v <= 0 {
		return nil
	}
	s := time.Unix(v, 0).UTC().Format(time.RFC3339)
	return &s
}

// purgeDue is when a held archive may be purged: holdDays after it was
// held.
func purgeDue(m index.Meta, holdDays int) *string {
	if m.State != StateHeld || m.HeldSince <= 0 {
		return nil
	}
	return unixPtr(m.HeldSince + int64(holdDays)*86400)
}

// alarmDetail is an alarm's detail as one line: its "detail" or "message"
// text when the stored JSON object has one, else the JSON itself.
func alarmDetail(raw json.RawMessage) string {
	var obj map[string]any
	if json.Unmarshal(raw, &obj) == nil {
		for _, k := range []string{"detail", "message"} {
			if s, ok := obj[k].(string); ok {
				return s
			}
		}
	}
	var b bytes.Buffer
	if json.Compact(&b, raw) == nil {
		return b.String()
	}
	return string(raw)
}

// ArchiveStatus reads the status of archive aid from its index, read-only.
// holdDays is archive.hold_days.
func ArchiveStatus(p Paths, aid string, holdDays int) (Status, error) {
	var st Status
	err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		sum, err := r.Summarize()
		if err != nil {
			return err
		}
		st = Status{
			Archive: aid, Domain: DomainRef{ID: m.DomainID, Name: m.DomainName, GUID: m.Binding},
			Subscription: SubscriptionRef{ID: m.SubscriptionID, Name: m.SubscriptionName},
			State:        m.State, StateSince: unixPtr(m.StateSince), Mode: m.Mode(),
			Messages: sum.Messages, Contents: sum.Contents, ArchivedBytes: sum.ArchivedBytes, StoredBytes: sum.StoredBytes,
			StoredBytesAt: sum.StoredBytesAt, StoredBytesMethod: sum.StoredBytesMethod, BehindBytes: m.BehindBytes,
			FirstPassComplete: m.FirstPassComplete, OldestMessage: sum.Oldest, NewestMessage: sum.Newest,
			LastRun: sum.LastRun, LastSuccess: sum.LastSuccess, Alarms: []StatusAlarm{}, Mailboxes: []StatusMailbox{},
		}
		if m.State == StateHeld {
			st.HeldSince, st.HeldReason, st.PurgeDue = unixPtr(m.HeldSince), strPtr(m.HeldReason), purgeDue(m, holdDays)
		}
		if m.IntervalSeen > 0 {
			h := m.IntervalSeen
			st.IntervalHours = &h
		}
		var lastOK int64
		if err := r.ForEachRun(func(run index.Run) error {
			if run.Result == index.RunOK {
				lastOK = run.Start
			}
			return nil
		}); err != nil {
			return err
		}
		if st.IntervalHours != nil && lastOK > 0 && (m.State == StateActive || m.State == "") {
			st.NextDue = unixPtr(lastOK + *st.IntervalHours*3600 - int64(DueSlack/time.Second))
		}
		var confirmed uint64
		if err := r.ForEachContent(func(c index.Content) error {
			if c.State == index.ContentConfirmed {
				confirmed++
			}
			return nil
		}); err != nil {
			return err
		}
		st.ConfirmedPercent = 100
		if sum.Contents > 0 {
			st.ConfirmedPercent = float64(int64(float64(confirmed)*1000/float64(sum.Contents))) / 10
		}
		if err := r.ForEachPending(func(index.Pending) error { st.PendingBatches++; return nil }); err != nil {
			return err
		}
		if g := sum.Grace; g != nil {
			st.Grace = &StatusGrace{Due: g.Due, Messages: g.Messages, Bytes: g.Bytes}
		}
		if err := r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				st.Alarms = append(st.Alarms, StatusAlarm{ID: a.ID, Kind: a.Kind, Raised: *orEmptyTime(a.Raised), Detail: alarmDetail(a.Detail)})
			}
			return nil
		}); err != nil {
			return err
		}
		mbs, err := mailboxStats(r, m.DomainName)
		if err != nil {
			return err
		}
		st.Mailboxes = mbs
		return nil
	})
	if err != nil {
		return Status{}, err
	}
	return st, nil
}

func orEmptyTime(v int64) *string {
	if p := unixPtr(v); p != nil {
		return p
	}
	s := ""
	return &s
}

// mailboxStats counts the instances of every mailbox, folder by folder.
func mailboxStats(r *index.ReadTx, domain string) ([]StatusMailbox, error) {
	byMbx := map[uint32]*StatusMailbox{}
	var order []uint32
	if err := r.ForEachMailbox(func(mb index.Mailbox) error {
		s := &StatusMailbox{Mbx: mb.Mbx, Logins: []string{}, Live: mb.Live}
		for _, l := range mb.Locals {
			s.Logins = append(s.Logins, l+"@"+domain)
		}
		byMbx[mb.Mbx] = s
		order = append(order, mb.Mbx)
		return nil
	}); err != nil {
		return nil, err
	}
	oldest, newest := map[uint32]int64{}, map[uint32]int64{}
	if err := r.ForEachFolder(func(f index.Folder) error {
		s := byMbx[f.Mbx]
		if s == nil {
			return nil
		}
		s.Folders++
		return r.ForEachFolderInstance(f.FGUID, func(in index.Instance) error {
			s.Messages++
			s.Bytes += uint64(in.Size)
			if in.Live() {
				s.LiveMessages++
			} else if in.GoneWhy == index.GoneRemoved || in.GoneWhy == index.GoneCleanup {
				s.Removed++
			}
			if o, ok := oldest[f.Mbx]; !ok || in.Received < o {
				oldest[f.Mbx] = in.Received
			}
			if in.Received > newest[f.Mbx] {
				newest[f.Mbx] = in.Received
			}
			return nil
		})
	}); err != nil {
		return nil, err
	}
	out := []StatusMailbox{}
	for _, n := range order {
		s := byMbx[n]
		if o, ok := oldest[n]; ok {
			s.Oldest = unixPtr(o)
		}
		s.Newest = unixPtr(newest[n])
		out = append(out, *s)
	}
	return out, nil
}

// ListEntry is one archive of archive-list (contract 4.3).
type ListEntry struct {
	Archive          string          `json:"archive"`
	Domain           DomainRef       `json:"domain"`
	Subscription     SubscriptionRef `json:"subscription"`
	Account          keys.Account    `json:"account"`
	State            string          `json:"state"`
	HeldReason       *string         `json:"held_reason"`
	HeldSince        *string         `json:"held_since"`
	PurgeDue         *string         `json:"purge_due"`
	DestinationOwner string          `json:"destination_owner"`
	StoredBytes      uint64          `json:"stored_bytes"`
	Messages         uint64          `json:"messages"`
	RemovedEver      uint64          `json:"removed_ever"`
	HasContent       bool            `json:"has_content"`
	DuplicateOf      []string        `json:"duplicate_of"`
	ReadError        *string         `json:"read_error"`
}

// ListRepo is what archive-list needs of an archive repository whose
// index shows no content: its snapshot listing and a read-back of their
// manifests.
type ListRepo interface {
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
}

// ArchiveList lists the archives of the owner files: every one, or with
// held only those that are held and those whose binding another archive
// that is not retired carries too. holdDays is archive.hold_days; repo
// opens an archive's repository, which is asked only when the index shows
// no content. The counts come from the archive's summary.json (rewritten
// after every commit); only when it cannot be read are the index's
// instances walked. What cannot be read of one archive (its index, its
// repository) is named on that archive's entry (read_error), never fails
// the list; an archive whose repository cannot be read is taken to hold
// mail, so it is never shown as empty.
func ArchiveList(ctx context.Context, p Paths, held bool, holdDays int, repo func(o keys.Owner) (ListRepo, error)) ([]ListEntry, error) {
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if err != nil {
		return nil, err
	}
	if err := ownerProblems(problems); err != nil {
		return nil, err
	}
	byBinding := map[string][]string{}
	for _, o := range owners {
		if !o.IsRetired() {
			byBinding[o.Binding] = append(byBinding[o.Binding], o.AID)
		}
	}
	out := []ListEntry{}
	sort.Slice(owners, func(i, j int) bool { return owners[i].AID < owners[j].AID })
	for _, o := range owners {
		if err := ctx.Err(); err != nil {
			return nil, err
		}
		dups := []string{}
		if !o.IsRetired() {
			for _, a := range byBinding[o.Binding] {
				if a != o.AID {
					dups = append(dups, a)
				}
			}
			sort.Strings(dups)
		}
		e := ListEntry{
			Archive: o.AID, Domain: DomainRef{ID: o.DomainID, Name: o.DomainName, GUID: o.Binding},
			Subscription: SubscriptionRef{ID: o.SubscriptionID}, Account: o.Account,
			State: StateActive, DestinationOwner: o.DestinationOwner, DuplicateOf: dups,
		}
		if o.IsRetired() {
			e.State, e.HeldReason = StateHeld, strPtr(HeldRetired)
		}
		sum, serr := index.ReadSummary(p.Summary(o.AID))
		haveSum := serr == nil && sum.AID == o.AID
		// The meta decides whether --held lists the archive, before any
		// count is read.
		skip := false
		err := index.Read(p.Index(o.AID), func(r *index.ReadTx) error {
			m, err := r.Meta()
			if err != nil {
				return err
			}
			e.Subscription.Name = m.SubscriptionName
			if m.State != "" {
				e.State = m.State
			}
			e.HeldReason, e.HeldSince, e.PurgeDue = nil, nil, nil
			if m.State == StateHeld {
				e.HeldReason, e.HeldSince, e.PurgeDue = strPtr(m.HeldReason), unixPtr(m.HeldSince), purgeDue(m, holdDays)
			}
			if held && e.State != StateHeld && len(dups) == 0 {
				skip = true
				return nil
			}
			if e.StoredBytes, _, _, err = r.StoredBytes(); err != nil {
				return err
			}
			if haveSum {
				e.Messages, e.RemovedEver = sum.Messages, sum.RemovedEver
			} else if err := r.ForEachInstanceAll(func(in index.Instance) error {
				e.Messages++
				if in.GoneWhy == index.GoneRemoved || in.GoneWhy == index.GoneCleanup {
					e.RemovedEver++
				}
				return nil
			}); err != nil {
				return err
			}
			if e.RemovedEver > 0 {
				e.HasContent = true
			}
			return r.ForEachSnapshot(func(s index.Snapshot) error {
				if s.Kind == index.KindContent {
					e.HasContent = true
				}
				return nil
			})
		})
		if err != nil && !errors.Is(err, index.ErrMissing) {
			e.ReadError = strPtr(fmt.Sprintf("its index cannot be read: %v", err))
			e.HasContent, e.Messages, e.RemovedEver, e.StoredBytes = false, 0, 0, 0
		}
		if err != nil {
			// No index (the state directory was lost, a rebuild is due) or
			// one that cannot be read: the last summary.json, when there is
			// one, gives the state and the counts; the repository says
			// whether it holds mail.
			skip = false
			if haveSum {
				if sum.State != "" {
					e.State = sum.State
				}
				e.StoredBytes, e.Messages, e.RemovedEver = sum.StoredBytes, sum.Messages, sum.RemovedEver
			}
		}
		if skip || held && e.State != StateHeld && len(dups) == 0 {
			continue
		}
		if !e.HasContent {
			rp, err := repo(o)
			if err == nil {
				e.HasContent, err = repositoryHasContent(ctx, rp)
			}
			if err != nil {
				if cerr := ctx.Err(); cerr != nil {
					return nil, cerr
				}
				msg := fmt.Sprintf("whether its repository holds mail cannot be read, so it is taken to hold mail: %v", err)
				if e.ReadError != nil {
					msg = *e.ReadError + "; " + msg
				}
				e.HasContent, e.ReadError = true, &msg
			}
		}
		out = append(out, e)
	}
	return out, nil
}

// repositoryHasContent reports whether the repository holds a content
// snapshot (tag kind:content) or an events snapshot whose manifest has a
// removal line: what the repository holds, whatever an index says.
func repositoryHasContent(ctx context.Context, rp ListRepo) (bool, error) {
	l, err := rp.SnapshotsJSON(ctx)
	if err != nil {
		return false, err
	}
	return listingHasContent(ctx, l, rp.ReadBack)
}

// listingHasContent is repositoryHasContent of a listing already made:
// a content snapshot, or an events snapshot whose manifest (read through
// a ReadBack that open makes) has a removal line. A listing with load
// errors cannot say there is none.
func listingHasContent(ctx context.Context, l restic.SnapshotListing, open func() (*restic.ReadBack, error)) (bool, error) {
	var events []restic.Snapshot
	for _, s := range l.Snapshots {
		for _, t := range s.Tags {
			switch t {
			case "kind:" + manifest.KindContent:
				return true, nil
			case "kind:" + manifest.KindEvents:
				events = append(events, s)
			}
		}
	}
	if len(l.LoadErrors) > 0 {
		return false, fmt.Errorf("restic could not load every snapshot: %s", strings.Join(l.LoadErrors, "; "))
	}
	if len(events) == 0 {
		return false, nil
	}
	rb, err := open()
	if err != nil {
		return false, err
	}
	defer rb.Close()
	for _, s := range events {
		if len(s.Paths) != 1 {
			return false, fmt.Errorf("snapshot %s has %d paths, not the stage alone", s.ID, len(s.Paths))
		}
		var b bytes.Buffer
		if err := rb.DumpFile(ctx, s.ID, s.Paths[0]+"/"+manifest.ManifestName, &b); err != nil {
			return false, err
		}
		found := false
		_, _, err := manifest.Read(&b, func(l manifest.Line) error {
			if _, ok := l.(*manifest.Removal); ok {
				found = true
			}
			return nil
		})
		if found {
			return true, nil
		}
		if err != nil {
			return false, fmt.Errorf("the manifest of snapshot %s: %w", s.ID, err)
		}
	}
	return false, nil
}
