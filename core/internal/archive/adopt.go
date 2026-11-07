package archive

// adopt.go is archive-adopt (plan 6.3): an administrator gives a held
// archive (or one of the archives that carry one domain's binding) to a
// live archived domain. Three cases:
//
//  1. the archive is the domain's own (it carries the domain's GUID) and
//     is held because the domain moved to another account
//     (owner-changed): the owner file takes the new account and the
//     archive resumes;
//  2. a held archive takes the binding of another domain, whose own
//     archive (if it has one) must be empty in its repository: that one
//     is retired;
//  3. the domain's binding is carried by several archives
//     (duplicate-binding): the one named keeps it, every other carrier is
//     retired, holding mail or not (a retired archive that holds mail is
//     never purged).
//
// The writes go in a fixed order, each synced before the next: the
// ledger's adopt-start (naming the archives to retire), each retirement
// (owner file, index, ledger line), the adopting archive (owner file,
// index, ledger line), then adopt-done. While an adopt-start for the
// domain's GUID has no adopt-done, Locate and Create refuse that GUID and
// Evaluate leaves the archives alone, so a crash between the writes can
// never make a new archive or leave two archives silently sharing the
// binding; repeating the same command completes it.

import (
	"context"
	"errors"
	"fmt"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/keys"
	"github.com/wadejbeckett/relical/core/internal/restic"
)

// The cases of an adoption, as the result and the ledger name them.
const (
	AdoptOwnerChanged = "owner-changed"
	AdoptHeld         = "held"
	AdoptDuplicate    = "duplicate-binding"
)

// AdoptLockWait is how long archive-adopt waits for each run.lock.
var AdoptLockWait = 2 * time.Minute

// afterRetirements runs between the retirements and the adopting
// archive's own write; tests make it fail, as a kill there would stop
// the adoption.
var afterRetirements = func() error { return nil }

// AdoptRepo is what adoption reads of the repository of an archive it
// would retire as empty: its config id, its snapshot files, the
// snapshots restic loads, and a read-back of their manifests
// (restic.ArchiveRepo).
type AdoptRepo interface {
	ConfigID(ctx context.Context) (string, error)
	ListSnapshotFiles(ctx context.Context) ([]string, error)
	SnapshotsJSON(ctx context.Context) (restic.SnapshotListing, error)
	ReadBack() (*restic.ReadBack, error)
}

// AdoptEnv is what an adoption needs: the paths, the inventory loaded by
// this process, the repository of an archive and the clock.
type AdoptEnv struct {
	Paths Paths
	Inv   inventory.Inventory
	Repo  func(o keys.Owner) (AdoptRepo, error)
	Now   func() time.Time
}

// AdoptRequest is archive-adopt's flags: the archive, the live domain it
// is adopted into, that domain typed again, the administrator, and, when
// the domain's account is not the archive's, the confirmation of the
// archive's account by its login.
type AdoptRequest struct {
	AID, Domain, Confirm, Actor string
	OtherAccountOK              bool
	ConfirmAccount              string
}

// AdoptResult is what archive-adopt prints.
type AdoptResult struct {
	Archive         string          `json:"archive"`
	Case            string          `json:"case"`
	Domain          DomainRef       `json:"domain"`
	Subscription    SubscriptionRef `json:"subscription"`
	Account         keys.Account    `json:"account"`
	PreviousAccount keys.Account    `json:"previous_account"`
	State           string          `json:"state"`
	Retired         []string        `json:"retired"`
	Resumed         bool            `json:"resumed"`
}

// adoptRefusal is the end of every refusal about an archive that may
// hold mail.
const adoptRefusal = "restore the held archive into a mailbox instead"

// Adopt adopts archive req.AID into the live archived domain req.Domain
// (plan 6.3). Nothing is written until every check has passed; the
// writes then go in the order of the file comment.
func Adopt(ctx context.Context, env AdoptEnv, req AdoptRequest) (*AdoptResult, error) {
	if !config.ValidArchiveID(req.AID) || !config.ValidDomain(req.Domain) || req.Actor == "" {
		return nil, errors.New("archive-adopt needs an archive id, a domain and the actor")
	}
	if req.Confirm != req.Domain {
		return nil, fmt.Errorf("the name typed to confirm (%q) is not the domain %s, so nothing was adopted", req.Confirm, req.Domain)
	}
	sub, dom, err := adoptTarget(env.Inv, req.Domain)
	if err != nil {
		return nil, err
	}
	acct := keys.Account{ID: sub.Owner.ID, Login: sub.Owner.Login, Type: sub.Owner.Type}
	p := env.Paths

	// The archives involved, found before their locks are taken and found
	// again under them: the archive, the other carriers of the domain's
	// binding, and those an unfinished adoption of it named.
	look := func() (keys.Owner, []keys.Owner, *Entry, error) {
		entries, err := ReadLedger(p)
		if err != nil {
			return keys.Owner{}, nil, nil, err
		}
		start := openAdoption(entries, dom.GUID)
		if start != nil && start.AID != req.AID {
			return keys.Owner{}, nil, nil, fmt.Errorf("the adoption of %s into archive %s is in progress: repeat that archive-adopt", req.Domain, start.AID)
		}
		if start == nil {
			if pendingAdoptions(entries).aids[req.AID] {
				return keys.Owner{}, nil, nil, fmt.Errorf("archive %s is part of another adoption in progress: repeat that archive-adopt first", req.AID)
			}
		}
		if purgeOf(entries, req.AID).deleting {
			return keys.Owner{}, nil, nil, fmt.Errorf("archive %s is not adopted: %s", req.AID, NoteUnfinishedPurge)
		}
		owners, problems, err := keys.ArchiveOwners(p.Keys)
		if err != nil {
			return keys.Owner{}, nil, nil, err
		}
		if err := ownerProblems(problems); err != nil {
			return keys.Owner{}, nil, nil, err
		}
		var a *keys.Owner
		var carriers []keys.Owner
		for i := range owners {
			o := owners[i]
			switch {
			case o.AID == req.AID:
				a = &owners[i]
			case !o.IsRetired() && o.Binding == dom.GUID:
				carriers = append(carriers, o)
			}
		}
		if a == nil {
			return keys.Owner{}, nil, nil, fmt.Errorf("no archive %s", req.AID)
		}
		if a.IsRetired() {
			return keys.Owner{}, nil, nil, fmt.Errorf("archive %s was retired into archive %s, so it is adopted into no domain; %s", a.AID, a.Retired.Into, adoptRefusal)
		}
		return *a, carriers, start, nil
	}
	a, carriers, start, err := look()
	if err != nil {
		return nil, err
	}
	involved := map[string]bool{a.AID: true}
	for _, c := range carriers {
		involved[c.AID] = true
	}
	if start != nil {
		for _, x := range start.AIDs {
			involved[x] = true
		}
	}
	var order []string
	for x := range involved {
		order = append(order, x)
	}
	sort.Strings(order)
	for _, x := range order {
		l, err := LockRun(p, x, AdoptLockWait)
		if err != nil {
			return nil, err
		}
		defer l.Release()
	}
	a2, carriers2, start2, err := look()
	if err != nil {
		return nil, err
	}
	if !sameOwners(carriers, carriers2) || (start == nil) != (start2 == nil) || a2.Binding != a.Binding {
		return nil, errors.New("the archives of this domain changed while their locks were taken: repeat archive-adopt")
	}
	a, carriers, start = a2, carriers2, start2

	am, err := readMeta(index.NewWriter(p.Index(a.AID)))
	if err != nil {
		return nil, fmt.Errorf("archive %s: its index cannot be read (%v), so its state is not known; rebuild it first", a.AID, err)
	}

	res := &AdoptResult{Archive: a.AID, Domain: DomainRef{ID: dom.ID, Name: dom.Name, GUID: dom.GUID},
		Subscription: SubscriptionRef{ID: sub.ID, Name: sub.Name}, Account: acct, PreviousAccount: a.Account,
		State: dom.State, Retired: []string{}}
	var retire []string
	switch {
	case start != nil:
		res.Resumed, res.Case = true, start.Detail["case"]
		retire = append(retire, start.AIDs...)
	case a.Binding == dom.GUID && len(carriers) > 0:
		res.Case = AdoptDuplicate
		for _, c := range carriers {
			retire = append(retire, c.AID)
		}
	case a.Binding == dom.GUID:
		if am.State != StateHeld || am.HeldReason != HeldOwnerChanged {
			return nil, fmt.Errorf("archive %s is already the archive of %s and is %s, not held because its domain changed owner: there is nothing to adopt",
				a.AID, req.Domain, stateName(am))
		}
		res.Case = AdoptOwnerChanged
	default:
		if am.State != StateHeld {
			return nil, fmt.Errorf("archive %s is %s: only a held archive is adopted into another domain", a.AID, stateName(am))
		}
		res.Case = AdoptHeld
		for _, c := range carriers {
			retire = append(retire, c.AID)
		}
	}
	sort.Strings(retire)

	// The archive's account and the domain's: another account needs the
	// flags and the archive's account login typed again. A repeated
	// adoption compares with the account its adopt-start recorded, since
	// the owner file may carry the new one already.
	prevID, prevLogin := a.Account.ID, a.Account.Login
	if res.Resumed {
		prevID, prevLogin = start.Detail["account_from_id"], start.Detail["account_from"]
		res.PreviousAccount = keys.Account{ID: prevID, Login: prevLogin, Type: a.Account.Type}
	}
	if acct.ID != prevID && (!req.OtherAccountOK || req.ConfirmAccount != prevLogin) {
		return nil, fmt.Errorf("%s belongs to account %s, not to %s, the account archive %s records; adopting it there needs --other-account-ok and --confirm-account %s",
			req.Domain, acct.Login, prevLogin, a.AID, prevLogin)
	}

	// Case 2: each archive to retire must be empty in its repository.
	if res.Case == AdoptHeld {
		for _, x := range retire {
			o, err := keys.ReadOwner(p.Keys, x)
			if err != nil {
				return nil, err
			}
			if o.IsRetired() {
				continue // retired before a crash; checked then
			}
			if err := checkEmpty(ctx, env, o); err != nil {
				return nil, err
			}
		}
	}

	now := env.Now()
	if start == nil {
		if err := AppendLedger(p, Entry{Event: EventAdoptStart, AID: a.AID, Binding: dom.GUID, AIDs: retire, By: req.Actor,
			Detail: map[string]string{"case": res.Case, "domain": dom.Name, "account_from": a.Account.Login, "account_from_id": a.Account.ID,
				"account_to": acct.Login}}, now); err != nil {
			return nil, err
		}
	}
	for _, x := range retire {
		if err := retireInto(p, x, a.AID, dom.GUID, req.Actor, now); err != nil {
			return nil, err
		}
		res.Retired = append(res.Retired, x)
	}
	if err := afterRetirements(); err != nil {
		return nil, err
	}
	if err := takeBinding(p, a, am, sub, dom, acct, req.Actor, now); err != nil {
		return nil, err
	}
	if err := AppendLedger(p, Entry{Event: EventAdoptDone, AID: a.AID, Binding: dom.GUID, AIDs: retire, By: req.Actor}, now); err != nil {
		return nil, err
	}
	return res, nil
}

// adoptTarget finds the live archived domain named name: listed, with
// archiving on, in exactly one valid archive object, under a known owner.
func adoptTarget(inv inventory.Inventory, name string) (inventory.Subscription, inventory.ArchiveDomain, error) {
	var subs []inventory.Subscription
	var doms []inventory.ArchiveDomain
	for _, s := range inv.Subscriptions {
		if s.Archive == nil {
			continue
		}
		for _, d := range s.Archive.Domains {
			if !strings.EqualFold(d.Name, name) {
				continue
			}
			if s.ArchiveInvalid != "" {
				return inventory.Subscription{}, inventory.ArchiveDomain{}, fmt.Errorf("%s: %s, so nothing is adopted into it", name, s.ArchiveInvalid)
			}
			subs, doms = append(subs, s), append(doms, d)
		}
	}
	switch {
	case len(doms) == 0:
		return inventory.Subscription{}, inventory.ArchiveDomain{}, fmt.Errorf("%s is not an archived domain of the inventory: an archive is adopted only into a live domain whose archiving is on", name)
	case len(doms) > 1:
		return inventory.Subscription{}, inventory.ArchiveDomain{}, fmt.Errorf("the inventory lists %s %d times, so the domain to adopt into is not known", name, len(doms))
	case subs[0].Owner == nil:
		return inventory.Subscription{}, inventory.ArchiveDomain{}, fmt.Errorf("the inventory gives no owner account for %s, so nothing is adopted into it", name)
	}
	return subs[0], doms[0], nil
}

// openAdoption is the adopt-start of binding that has no adopt-done yet.
func openAdoption(entries []Entry, binding string) *Entry {
	var open *Entry
	for i := range entries {
		e := &entries[i]
		if e.Binding != binding {
			continue
		}
		switch e.Event {
		case EventAdoptStart:
			open = e
		case EventAdoptDone:
			open = nil
		}
	}
	return open
}

func sameOwners(a, b []keys.Owner) bool {
	if len(a) != len(b) {
		return false
	}
	var x, y []string
	for i := range a {
		x, y = append(x, a[i].AID), append(y, b[i].AID)
	}
	return sameSet(x, y)
}

// checkEmpty refuses unless the archive o holds no mail in its
// repository, read now under its run.lock (plan 6.3 case 2): its index is
// present, not rebuilt since its last full listing, and records no content
// and no removal; the repository is the one the index records; restic's
// listing is clean (every snapshot file loads and the two lists agree);
// no snapshot is a content snapshot and no manifest has a removal line;
// and the index knows exactly the snapshots the repository holds.
func checkEmpty(ctx context.Context, env AdoptEnv, o keys.Owner) error {
	p := env.Paths
	refuse := func(format string, a ...any) error {
		return fmt.Errorf("archive %s, the archive of %s, %s; it is not retired, so nothing was adopted: %s",
			o.AID, o.DomainName, fmt.Sprintf(format, a...), adoptRefusal)
	}
	var m index.Meta
	known := map[string]bool{}
	content := false
	err := index.Read(p.Index(o.AID), func(r *index.ReadTx) error {
		var err error
		if m, err = r.Meta(); err != nil {
			return err
		}
		if err := r.ForEachSnapshot(func(s index.Snapshot) error {
			if s.Kind == index.KindContent {
				content = true
			}
			if s.State == index.SnapOK {
				known[s.ID.String()] = true
			}
			return nil
		}); err != nil {
			return err
		}
		return r.ForEachInstanceAll(func(in index.Instance) error {
			if in.GoneWhy == index.GoneRemoved || in.GoneWhy == index.GoneCleanup {
				content = true
			}
			return nil
		})
	})
	switch {
	case errors.Is(err, index.ErrMissing):
		return refuse("has no index, so whether it holds mail is not known")
	case err != nil:
		return refuse("has an index that cannot be read (%v)", err)
	case content:
		return refuse("holds mail")
	case m.RebuiltAt > m.LastFullListing || m.FullListingNeeded:
		return refuse("has an index rebuilt since its last full listing of the repository")
	case m.RepoID == "":
		return refuse("has no repository recorded in its index")
	}
	repo, err := env.Repo(o)
	if err != nil {
		return refuse("cannot be opened (%v)", err)
	}
	id, err := repo.ConfigID(ctx)
	if err != nil {
		return refuse("has a repository that cannot be read (%v)", err)
	}
	if id != m.RepoID {
		return refuse("has repository %s at its destination, not %s, the one its index records", id, m.RepoID)
	}
	files, err := repo.ListSnapshotFiles(ctx)
	if err != nil {
		return refuse("has snapshot files that cannot be listed (%v)", err)
	}
	l, err := repo.SnapshotsJSON(ctx)
	if err != nil {
		return refuse("has snapshots that cannot be listed (%v)", err)
	}
	if !l.Clean(files) {
		return refuse("has a repository whose snapshot listing is not clean (a snapshot file that does not load, or two lists that disagree)")
	}
	has, err := listingHasContent(ctx, l, repo.ReadBack)
	if err != nil {
		return refuse("has a repository whose manifests cannot be read (%v)", err)
	}
	if has {
		return refuse("holds mail in its repository")
	}
	listed := map[string]bool{}
	for _, s := range l.Snapshots {
		listed[s.ID] = true
	}
	if len(listed) != len(known) {
		return refuse("has an index that does not agree with its repository (%d snapshots recorded, %d at the destination)", len(known), len(listed))
	}
	for id := range listed {
		if !known[id] {
			return refuse("has snapshot %s at its destination, which its index does not record", id)
		}
	}
	return nil
}

// retireInto retires archive aid into archive into (its run.lock held by
// the caller): the owner file (binding into history, binding "", retired
// set), then its index (held, reason retired), its ledger line and
// summary.json. An archive retired into into already (an adoption
// repeated after a crash) keeps its owner file; its index is brought in
// line and its ledger line written again, which a crash may have left
// out.
func retireInto(p Paths, aid, into, binding, by string, now time.Time) error {
	o, err := keys.ReadOwner(p.Keys, aid)
	if err != nil {
		return err
	}
	switch {
	case o.IsRetired() && o.Retired.Into == into:
		// Retired before a crash; its index and ledger line follow.
	case o.IsRetired():
		return fmt.Errorf("archive %s was retired into archive %s, not %s", aid, o.Retired.Into, into)
	default:
		if err := o.Retire(now, by, into); err != nil {
			return err
		}
		if err := keys.RewriteOwner(p.Keys, o); err != nil {
			return err
		}
	}
	w := index.NewWriter(p.Index(aid))
	err = w.UpdateMeta(func(m *index.Meta) error {
		if m.State == StateHeld && m.HeldReason == HeldRetired {
			return nil
		}
		if m.State != StateHeld || m.HeldSince <= 0 {
			m.HeldSince = now.Unix()
		}
		m.State, m.HeldReason, m.StateSince = StateHeld, HeldRetired, now.Unix()
		m.AbsentFirst, m.AbsentCount = 0, 0
		return nil
	})
	switch {
	case errors.Is(err, index.ErrMissing):
		// No index (it is rebuilt from the repository and its owner file,
		// which says retired): the owner file carries the retirement.
	case err != nil:
		return fmt.Errorf("archive %s is retired in its owner file, but its index could not be updated: %w", aid, err)
	default:
		if err := writeSummary(p, aid); err != nil {
			return err
		}
	}
	return AppendLedger(p, Entry{Event: EventRetire, AID: aid, Binding: binding, To: into, By: by}, now)
}

// takeBinding gives archive a the domain dom of sub under account acct
// (its run.lock held by the caller): the owner file (the binding, the
// domain's id and name, the subscription and the account, the values
// they replace kept in one history entry), then the index (the same
// identity; the domain's listed state; held fields cleared; mode_seen
// and age_seen reset, so a copy-and-delete domain starts a removal
// grace), the ledger line and summary.json.
func takeBinding(p Paths, a keys.Owner, am index.Meta, sub inventory.Subscription, dom inventory.ArchiveDomain, acct keys.Account, by string, now time.Time) error {
	o, err := keys.ReadOwner(p.Keys, a.AID)
	if err != nil {
		return err
	}
	if o.Binding != dom.GUID || o.Account != acct || o.SubscriptionID != sub.ID || o.DomainID != dom.ID || o.DomainName != dom.Name {
		old := o.Account
		o.History = append(o.History, keys.HistoryEvent{At: stamp(now), Event: EventAdopt, By: by, Binding: o.Binding,
			SubscriptionID: o.SubscriptionID, DomainID: o.DomainID, Account: &old})
		o.Binding, o.Account, o.SubscriptionID, o.DomainID = dom.GUID, acct, sub.ID, dom.ID
		o.Rename(dom.Name, now)
		if err := keys.RewriteOwner(p.Keys, o); err != nil {
			return err
		}
	}
	if err := index.NewWriter(p.Index(a.AID)).UpdateMeta(func(m *index.Meta) error {
		m.Binding, m.DomainID, m.DomainName = dom.GUID, dom.ID, dom.Name
		m.SubscriptionID, m.SubscriptionName, m.Account = sub.ID, sub.Name, accountJSON(acct)
		m.State, m.StateSince, m.HeldSince, m.HeldReason = dom.State, now.Unix(), 0, ""
		m.AbsentFirst, m.AbsentCount = 0, 0
		m.ModeSeen, m.AgeSeen = "", 0
		return nil
	}); err != nil {
		return fmt.Errorf("archive %s: its owner file carries the domain, but its index could not be updated: %w", a.AID, err)
	}
	if err := writeSummary(p, a.AID); err != nil {
		return err
	}
	return AppendLedger(p, Entry{Event: EventAdopt, AID: a.AID, Binding: dom.GUID, From: am.Binding, By: by,
		Detail: map[string]string{"domain": dom.Name, "subscription_id": sub.ID, "account_from": a.Account.Login, "account_to": acct.Login,
			"state_from": stateName(am), "state_to": dom.State}}, now)
}
