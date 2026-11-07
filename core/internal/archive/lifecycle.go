package archive

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// The lifecycle states of an archive (plan 6.1) and the reasons of a hold.
const (
	StateActive = "active"
	StateFrozen = "frozen"
	StateHeld   = "held"
	StatePurged = "purged"

	HeldOff          = "off"
	HeldOwnerChanged = "owner-changed"
	HeldRetired      = "retired"
)

// AbsenceGap is how far apart the first and the latest of the consecutive
// validated inventories that miss a binding must be before it is held
// (plan 6.2): one absence never holds.
const AbsenceGap = time.Hour

// Notes of an outcome that callers show as they are.
const (
	NoteOwnerChanged = "held: owner changed, needs adoption"
	NoteBusy         = "busy: another command holds its run.lock, so it is evaluated by its own next run"
)

// Outcome is what Evaluate did with one archive. From and To are its
// states before and after (equal when nothing moved); Transition is set
// when they differ, Changed when anything was committed (a transition, a
// new name, a same-account move, the absence count). Failed is set when
// the archive's domain state is unknown because of an invalid inventory
// entry or invalid archive settings that name it: `archive --due` gives it
// a failed result saying nothing was done for it. Err is set when
// something went wrong in evaluating the archive itself (its run.lock or
// index could not be used, a commit, the owner file update, a ledger line
// or summary.json could not be written): `archive --due` gives it a failed
// result with that error, and what the outcome says was committed stands.
// Busy, Failed and Err are separate: a busy archive is no failure, and an
// unknown domain state is not an error of the archive.
type Outcome struct {
	AID        string
	Binding    string
	Domain     string
	From, To   string
	HeldReason string
	Transition bool
	Changed    bool
	Busy       bool
	Failed     bool
	Err        error
	Note       string
}

// fail records err as an error of the archive, and in its note.
func (o *Outcome) fail(err error) {
	o.Err = errors.Join(o.Err, err)
	o.Note = joinNote(o.Note, err.Error())
}

// The owner file update and the ledger append of Evaluate, replaced in
// tests to make them fail.
var (
	rewriteOwner = keys.RewriteOwner
	appendLedger = AppendLedger
)

// Evaluation is the result of one Evaluate. HoldsBlocked, when not empty,
// says once for the run why no archive could be declared missing;
// Problems are owner files that could not be read (their archives were
// not evaluated); Duplicates are bindings carried by several archives.
type Evaluation struct {
	Outcomes     []Outcome
	HoldsBlocked string
	Problems     []string
	Duplicates   []*DuplicateBindingError
}

// Transitions reports whether any archive changed state, after which the
// caller rewrites usage.json.
func (e Evaluation) Transitions() bool {
	for _, o := range e.Outcomes {
		if o.Transition {
			return true
		}
	}
	return false
}

// lastInventory is inventory-last.json: what the previous validated
// inventory said about bindings. Listed are the GUIDs of valid archive
// objects; Unknown the GUIDs whose state it could not tell (invalid
// archive objects, skipped entries); UnknownSubscriptions the ids of
// invalid entries for subscriptions it did not list; Complete is false
// while an entry blocked every hold. Subscriptions are what the usage
// document reports of each listed subscription, so `usage` never runs
// the inventory.
type lastInventory struct {
	Format               string             `json:"format"`
	Version              int                `json:"version"`
	Loaded               string             `json:"loaded"`
	Complete             bool               `json:"complete"`
	Listed               []string           `json:"listed"`
	Unknown              []string           `json:"unknown"`
	UnknownSubscriptions []string           `json:"unknown_subscriptions"`
	Subscriptions        []lastSubscription `json:"subscriptions,omitempty"`
}

// lastSubscription is one subscription of inventory-last.json: its
// identity, owner, status, backup features, destination and retention
// override, and its archive settings when they are valid.
type lastSubscription struct {
	ID          string            `json:"id"`
	Name        string            `json:"name"`
	PanelStatus string            `json:"panel_status"`
	Owner       *inventory.Owner  `json:"owner"`
	Features    []string          `json:"features"`
	Destination string            `json:"destination"`
	Retention   *config.Retention `json:"retention"`
	Archive     *lastArchive      `json:"archive"`
}

// lastArchive is a valid archive object of the last inventory.
type lastArchive struct {
	Mode        string       `json:"mode"`
	Destination string       `json:"destination"`
	Domains     []lastDomain `json:"domains"`
}

// lastDomain is one archived domain of a lastArchive.
type lastDomain struct {
	ID        string   `json:"id"`
	GUID      string   `json:"guid"`
	Name      string   `json:"name"`
	State     string   `json:"state"`
	EnabledBy []string `json:"enabled_by"`
	FrozenBy  []string `json:"frozen_by"`
}

const lastFormat = "relical-inventory-last"

func has(list []string, v string) bool {
	for _, x := range list {
		if x == v {
			return true
		}
	}
	return false
}

// absent reports whether the previous inventory was validated before now,
// was read in full and knew the binding to be absent.
func (l *lastInventory) absent(binding, subscriptionID string, now time.Time) bool {
	if l == nil || !l.Complete {
		return false
	}
	t, err := time.Parse(time.RFC3339, l.Loaded)
	if err != nil || !t.Before(now) {
		return false
	}
	return !has(l.Listed, binding) && !has(l.Unknown, binding) && !has(l.UnknownSubscriptions, subscriptionID)
}

// readLast reads inventory-last.json; a missing or unreadable file reads
// as no previous inventory, which only delays a hold.
func readLast(p Paths) *lastInventory {
	b, err := os.ReadFile(p.InventoryLast())
	if err != nil {
		return nil
	}
	dec := json.NewDecoder(bytes.NewReader(b))
	dec.DisallowUnknownFields()
	var l lastInventory
	if dec.Decode(&l) != nil || l.Format != lastFormat || l.Version != 1 {
		return nil
	}
	return &l
}

func lastOf(inv inventory.Inventory, now time.Time) lastInventory {
	l := lastInventory{Format: lastFormat, Version: 1, Loaded: stamp(now), Complete: len(inv.HoldsBlocked()) == 0,
		Listed: []string{}, Unknown: []string{}, UnknownSubscriptions: []string{}}
	for _, s := range inv.Subscriptions {
		ls := lastSubscription{ID: s.ID, Name: s.Name, PanelStatus: string(s.PanelStatus), Owner: s.Owner,
			Features: append([]string{}, s.Features...), Destination: s.Destination, Retention: s.Retention}
		if s.Archive != nil && s.ArchiveInvalid == "" {
			la := &lastArchive{Mode: s.Archive.Mode, Destination: s.Archive.Destination, Domains: []lastDomain{}}
			for _, d := range s.Archive.Domains {
				la.Domains = append(la.Domains, lastDomain{ID: d.ID, GUID: d.GUID, Name: d.Name, State: d.State,
					EnabledBy: append([]string{}, d.EnabledBy...), FrozenBy: append([]string{}, d.FrozenBy...)})
			}
			ls.Archive = la
		}
		l.Subscriptions = append(l.Subscriptions, ls)
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			if s.ArchiveInvalid == "" {
				l.Listed = append(l.Listed, d.GUID)
			} else {
				l.Unknown = append(l.Unknown, d.GUID)
			}
		}
	}
	for _, k := range inv.Skipped {
		l.Unknown = append(l.Unknown, k.GUIDs.List()...)
		if k.Invalid && k.ID != "" && !listsSubscription(inv, k.ID) {
			l.UnknownSubscriptions = append(l.UnknownSubscriptions, k.ID)
		}
	}
	for _, s := range [][]string{l.Listed, l.Unknown, l.UnknownSubscriptions} {
		sort.Strings(s)
	}
	return l
}

func writeLast(p Paths, l lastInventory) error {
	b, err := json.Marshal(l)
	if err != nil {
		return err
	}
	if err := stateDir(p.State); err != nil {
		return err
	}
	f, err := os.CreateTemp(p.State, ".inventory-last-*.tmp")
	if err != nil {
		return err
	}
	tmp := f.Name()
	done := false
	defer func() {
		if !done {
			os.Remove(tmp)
		}
	}()
	if _, err := f.Write(append(b, '\n')); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp, p.InventoryLast()); err != nil {
		return err
	}
	done = true
	d, err := os.Open(filepath.Dir(p.InventoryLast()))
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}

func listsSubscription(inv inventory.Inventory, id string) bool {
	for _, s := range inv.Subscriptions {
		if s.ID == id {
			return true
		}
	}
	return false
}

// look is what the inventory says about one binding.
type look struct {
	listed  bool
	sub     inventory.Subscription
	dom     inventory.ArchiveDomain
	unknown string // why its state cannot be told, when it cannot
	failed  bool   // unknown because of an invalid entry or invalid settings
}

// classify reads the inventory for an archive's binding. A valid archive
// object that lists the binding decides, even when an entry also names it
// (an invalid entry for a listed subscription's website files). Otherwise
// the state is unknown when an invalid archive object lists the binding,
// a skipped entry names it, an invalid entry names the archive's
// subscription by id while the inventory does not list that
// subscription, the archive object of the archive's own subscription does
// not say which domains it is about, or an invalid entry or another
// archive object does not say which domains it is about (no archive can
// then be declared missing). Only what is left is
// absent. The name and the domain id never bind.
func classify(inv inventory.Inventory, o keys.Owner, blocked []inventory.Skip) look {
	if s, d, ok := inv.ArchivedDomain(o.Binding); ok {
		return look{listed: true, sub: s, dom: d}
	}
	for _, s := range inv.Subscriptions {
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			if d.GUID == o.Binding {
				return look{unknown: fmt.Sprintf("subscription %s lists the domain, but %s", s.Name, s.ArchiveInvalid), failed: true}
			}
		}
	}
	if k, ok := inv.NamedBySkip(o.Binding); ok {
		return look{unknown: fmt.Sprintf("the inventory entry %q names the domain (%s)", k.Name, k.Reason), failed: k.Invalid}
	}
	for _, k := range inv.Skipped {
		if k.Invalid && k.ID != "" && k.ID == o.SubscriptionID && !listsSubscription(inv, k.ID) {
			return look{unknown: fmt.Sprintf("the invalid inventory entry %q names the archive's subscription id %s (%s)", k.Name, k.ID, k.Reason), failed: true}
		}
	}
	for _, s := range inv.Subscriptions {
		if s.ID == o.SubscriptionID && s.ArchiveDomainsUnknown() {
			return look{unknown: fmt.Sprintf("the archive settings of its subscription %s do not say which domains they are about (%s)", s.Name, s.ArchiveInvalid), failed: true}
		}
	}
	if len(blocked) > 0 {
		return look{unknown: "an invalid inventory entry does not say which domains it is about, so no archive is declared missing"}
	}
	return look{}
}

// Evaluate moves archives through the inventory-driven transitions of
// plan 6.2. It runs only in `archive --due`, which proves it by the
// archive.lock it holds (due), and only from an inventory that load
// returns in this process: when load fails (a command error, a timeout,
// output too large, a bad shape), nothing changes and inventory-last.json
// is not written. Each archive is evaluated under its own run.lock, taken
// without waiting: a busy archive is left to its own next run. Retired
// archives, carriers of a duplicate binding, the archives of an
// unfinished adoption and those of an unfinished purge are not evaluated. Each transition is one index
// commit and one ledger line, followed by a rewrite of summary.json.
//
// The transitions: listed active or frozen follows the listed state;
// listed again after a hold for `off` resumes (mode_seen and age_seen
// reset, so a copy-and-delete subscription starts a grace); listed under
// another owner account (by account id) holds for `owner-changed`, which
// only archive-adopt ends; a move to another subscription of the same
// account updates the owner file's subscription_id and continues; a new
// name is added to the name history; a listed archive of the same
// account records its subscription's interval (meta interval_seen, which
// archive-status shows); absent from two consecutive
// validated inventories at least AbsenceGap apart holds for `off`. An
// archive whose domain state is unknown (classify) never moves.
func Evaluate(ctx context.Context, due *DueLock, p Paths, load func(context.Context) (inventory.Inventory, error), now time.Time) (Evaluation, error) {
	if due == nil || due.l == nil || due.l.f == nil {
		return Evaluation{}, errors.New("lifecycle transitions are evaluated only under archive.lock")
	}
	inv, err := load(ctx)
	if err != nil {
		return Evaluation{}, fmt.Errorf("the inventory failed, so no archive changed state: %w", err)
	}
	entries, err := ReadLedger(p)
	if err != nil {
		return Evaluation{}, fmt.Errorf("no archive changed state: %w", err)
	}
	pending := pendingAdoptions(entries)
	purges := purgeStates(entries)
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if err != nil {
		return Evaluation{}, fmt.Errorf("no archive changed state: %w", err)
	}
	var ev Evaluation
	for _, e := range problems {
		ev.Problems = append(ev.Problems, e.Error())
	}
	blocked := inv.HoldsBlocked()
	if len(blocked) > 0 {
		var names []string
		for _, k := range blocked {
			names = append(names, fmt.Sprintf("%q (%s)", k.Name, k.Reason))
		}
		ev.HoldsBlocked = "no archive was held as missing in this run: the inventory has invalid entries that do not say which domains they are about: " + strings.Join(names, "; ")
	}
	carriers := map[string][]string{}
	for _, o := range owners {
		if !o.IsRetired() {
			carriers[o.Binding] = append(carriers[o.Binding], o.AID)
		}
	}
	var bindings []string
	for b, aids := range carriers {
		if len(aids) > 1 {
			bindings = append(bindings, b)
		}
	}
	sort.Strings(bindings)
	dup := map[string]*DuplicateBindingError{}
	for _, b := range bindings {
		d := &DuplicateBindingError{Binding: b, AIDs: append([]string(nil), carriers[b]...)}
		sort.Strings(d.AIDs)
		dup[b] = d
		ev.Duplicates = append(ev.Duplicates, d)
		if _, err := RecordDuplicate(p, d, now); err != nil {
			return ev, err
		}
	}
	e := evaluator{p: p, inv: inv, prev: readLast(p), blocked: blocked, now: now}
	for _, o := range owners {
		out := Outcome{AID: o.AID, Binding: o.Binding, Domain: o.DomainName}
		switch {
		case o.IsRetired():
			continue
		case pending.bindings[o.Binding] || pending.aids[o.AID]:
			out.Note = ErrAdoptionInProgress.Error()
		case purges[o.AID].deleting:
			out.Note = NoteUnfinishedPurge
		case dup[o.Binding] != nil:
			out.Note = dup[o.Binding].Error()
		default:
			out = e.one(o, out)
		}
		ev.Outcomes = append(ev.Outcomes, out)
	}
	if err := writeLast(p, lastOf(inv, now)); err != nil {
		return ev, err
	}
	return ev, nil
}

type evaluator struct {
	p       Paths
	inv     inventory.Inventory
	prev    *lastInventory
	blocked []inventory.Skip
	now     time.Time
}

func (e *evaluator) one(o keys.Owner, out Outcome) Outcome {
	rl, err := LockRun(e.p, o.AID, 0)
	if errors.Is(err, ErrBusy) {
		out.Busy, out.Note = true, NoteBusy
		return out
	}
	if err != nil {
		out.fail(err)
		return out
	}
	defer rl.Release()
	w := index.NewWriter(e.p.Index(o.AID))
	m, err := readMeta(w)
	if errors.Is(err, index.ErrMissing) || errors.Is(err, fs.ErrNotExist) {
		out.Note = "the archive has no index, so its state is evaluated after its rebuild"
		return out
	}
	if err != nil {
		out.fail(fmt.Errorf("the archive's index cannot be read: %w", err))
		return out
	}
	out.From, out.To, out.HeldReason = m.State, m.State, m.HeldReason
	switch m.State {
	case StateActive, StateFrozen, StateHeld:
	case StatePurged:
		out.Note = "purged"
		return out
	default:
		out.fail(fmt.Errorf("the index records the state %q, which no transition starts from", m.State))
		return out
	}
	lk := classify(e.inv, o, e.blocked)
	switch {
	case lk.listed:
		return e.listed(w, o, m, lk, out)
	case lk.unknown != "":
		out.Failed = lk.failed
		out.Note = "state unknown, nothing was concluded for this archive: " + lk.unknown
		if m.AbsentCount != 0 || m.AbsentFirst != 0 {
			return e.commit(w, o, m, func(n *index.Meta) string { n.AbsentFirst, n.AbsentCount = 0, 0; return "" }, out)
		}
		return out
	}
	return e.absent(w, o, m, out)
}

// commit applies change to the archive's meta in one transaction; when
// the state moved, it writes the ledger line and summary.json.
func (e *evaluator) commit(w *index.Writer, o keys.Owner, m index.Meta, change func(*index.Meta) string, out Outcome) Outcome {
	n := m
	if note := change(&n); note != "" {
		out.Note = joinNote(out.Note, note)
	}
	if n == m {
		return out
	}
	if err := w.UpdateMeta(func(cur *index.Meta) error {
		if *cur != m {
			return fmt.Errorf("archive %s: its index changed while it was being evaluated", o.AID)
		}
		*cur = n
		return nil
	}); err != nil {
		out.fail(err)
		return out
	}
	out.Changed = true
	out.To, out.HeldReason = n.State, n.HeldReason
	if n.State == m.State && n.HeldReason == m.HeldReason {
		return out
	}
	out.Transition = true
	if err := appendLedger(e.p, Entry{Event: EventState, AID: o.AID, Binding: o.Binding, From: stateName(m), To: stateName(n), Reason: n.HeldReason, By: "inventory"}, e.now); err != nil {
		out.fail(fmt.Errorf("the state change of archive %s is committed, but its ledger line is not written: %w", o.AID, err))
	}
	if err := writeSummary(e.p, o.AID); err != nil {
		out.fail(fmt.Errorf("the state change of archive %s is committed, but summary.json is not rewritten: %w", o.AID, err))
	}
	return out
}

func stateName(m index.Meta) string {
	if m.State == StateHeld && m.HeldReason != "" {
		return m.State + ":" + m.HeldReason
	}
	return m.State
}

func joinNote(a, b string) string {
	if a == "" {
		return b
	}
	return a + "; " + b
}

func (e *evaluator) listed(w *index.Writer, o keys.Owner, m index.Meta, lk look, out Outcome) Outcome {
	sub, dom := lk.sub, lk.dom
	nu := o
	nu.Names = append([]keys.OwnerName(nil), o.Names...)
	nu.History = append([]keys.HistoryEvent(nil), o.History...)
	at := stamp(e.now)
	var lines []Entry
	if nu.Rename(dom.Name, e.now) {
		lines = append(lines, Entry{Event: EventRenamed, AID: o.AID, Binding: o.Binding, From: o.DomainName, To: dom.Name, By: "inventory"})
	}
	if dom.ID != o.DomainID {
		nu.History = append(nu.History, keys.HistoryEvent{At: at, Event: EventDomainID, By: "inventory", DomainID: o.DomainID})
		nu.DomainID = dom.ID
		lines = append(lines, Entry{Event: EventDomainID, AID: o.AID, Binding: o.Binding, From: o.DomainID, To: dom.ID, By: "inventory"})
	}
	same := sub.Owner != nil && sub.Owner.ID == o.Account.ID
	if same {
		if sub.ID != o.SubscriptionID {
			nu.History = append(nu.History, keys.HistoryEvent{At: at, Event: EventSubscriptionMove, By: "inventory", SubscriptionID: o.SubscriptionID})
			nu.SubscriptionID = sub.ID
			lines = append(lines, Entry{Event: EventSubscriptionMove, AID: o.AID, Binding: o.Binding, From: o.SubscriptionID, To: sub.ID, By: "inventory",
				Detail: map[string]string{"subscription": sub.Name, "account": sub.Owner.Login}})
		}
		acct := keys.Account{ID: sub.Owner.ID, Login: sub.Owner.Login, Type: sub.Owner.Type}
		if acct != o.Account {
			old := o.Account
			nu.History = append(nu.History, keys.HistoryEvent{At: at, Event: EventAccountLogin, By: "inventory", Account: &old})
			nu.Account = acct
			lines = append(lines, Entry{Event: EventAccountLogin, AID: o.AID, Binding: o.Binding, From: old.Login, To: acct.Login, By: "inventory"})
		}
	}
	// A failed owner file update keeps back only the owner changes (the
	// meta keeps mirroring the owner file); the state change listed in the
	// same inventory is still committed.
	ownerOK := true
	if len(lines) > 0 {
		if err := rewriteOwner(e.p.Keys, nu); err != nil {
			out.fail(fmt.Errorf("the owner file could not be updated, so its name, domain id, subscription and account changes wait for the next run: %w", err))
			nu, ownerOK = o, false
		} else {
			out.Changed = true
			for _, l := range lines {
				if err := appendLedger(e.p, l, e.now); err != nil {
					out.fail(fmt.Errorf("the owner file of archive %s is updated, but its %s ledger line is not written: %w", o.AID, l.Event, err))
				}
			}
			out.Domain = nu.DomainName
		}
	}
	now := e.now.Unix()
	return e.commit(w, o, m, func(n *index.Meta) string {
		n.AbsentFirst, n.AbsentCount = 0, 0
		n.DomainName, n.DomainID = nu.DomainName, nu.DomainID
		if !same {
			switch {
			case m.State == StateHeld && m.HeldReason == HeldOwnerChanged:
				return NoteOwnerChanged
			case m.State == StateHeld && m.HeldReason != HeldOff:
				return "held: " + m.HeldReason
			}
			if m.State != StateHeld {
				n.HeldSince = now
			}
			n.State, n.HeldReason, n.StateSince = StateHeld, HeldOwnerChanged, now
			return fmt.Sprintf("the domain is listed under account %s, not %s: %s", sub.Owner.Login, o.Account.Login, NoteOwnerChanged)
		}
		if ownerOK {
			n.SubscriptionID, n.SubscriptionName, n.Account = nu.SubscriptionID, sub.Name, accountJSON(nu.Account)
		}
		// The interval the subscription archives at now, which
		// archive-status shows with the next due time.
		if sub.Archive != nil && sub.Archive.IntervalHours > 0 {
			n.IntervalSeen = int64(sub.Archive.IntervalHours)
		}
		switch m.State {
		case StateActive, StateFrozen:
			if dom.State != m.State {
				n.State, n.StateSince = dom.State, now
			}
		case StateHeld:
			switch m.HeldReason {
			case HeldOff:
				n.State, n.StateSince = dom.State, now
				n.HeldSince, n.HeldReason = 0, ""
				n.ModeSeen, n.AgeSeen = "", 0
				return "listed again: archiving resumes on this archive"
			case HeldOwnerChanged:
				return NoteOwnerChanged
			default:
				return "held: " + m.HeldReason
			}
		}
		return ""
	}, out)
}

func (e *evaluator) absent(w *index.Writer, o keys.Owner, m index.Meta, out Outcome) Outcome {
	if m.State == StateHeld {
		return out
	}
	now := e.now.Unix()
	consecutive := m.AbsentCount > 0 && m.AbsentFirst > 0 && m.AbsentFirst <= now && e.prev.absent(o.Binding, o.SubscriptionID, e.now)
	return e.commit(w, o, m, func(n *index.Meta) string {
		switch {
		case consecutive && now-m.AbsentFirst >= int64(AbsenceGap/time.Second):
			n.AbsentCount++
			n.State, n.HeldReason, n.HeldSince, n.StateSince = StateHeld, HeldOff, now, now
			return "absent from consecutive validated inventories an hour or more apart: held"
		case consecutive:
			n.AbsentCount++
			return "absent again, but less than an hour after it was first missed: not held yet"
		}
		n.AbsentFirst, n.AbsentCount = now, 1
		return "absent from this inventory: held only when it is still absent an hour or more later"
	}, out)
}
