package archive

// usage.go builds the usage document (4.5) from stored facts only: the
// owner files (and the names of those that cannot be read), each
// archive's summary.json, the ledger's state lines,
// state.json and inventory-last.json. It opens no index and runs neither
// restic nor doveadm, and it never evaluates or commits a lifecycle
// transition.

import (
	"errors"
	"io/fs"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// The blocked_reason of a usage entry (4.5): two archives carry the
// domain's binding, or an owner file that cannot be read may.
const (
	BlockedDuplicate = "duplicate-binding"
	BlockedOwnerFile = "owner-file-unreadable"
)

// facts are the stored facts of every archive.
type facts struct {
	owners   []keys.Owner
	sums     map[string]index.Summary // by aid; missing when unreadable
	carriers map[string][]string      // binding -> non-retired aids
	last     *lastInventory
	// problems are the owner files that could not be read: while there
	// is one, no archive on the server is found or created (Locate).
	problems []error
}

func readFacts(p Paths) (facts, error) {
	f := facts{sums: map[string]index.Summary{}, carriers: map[string][]string{}, last: readLast(p)}
	owners, problems, err := keys.ArchiveOwners(p.Keys)
	if errors.Is(err, fs.ErrNotExist) {
		return f, nil
	}
	if err != nil {
		return f, err
	}
	f.owners, f.problems = owners, problems
	for _, o := range owners {
		if s, err := index.ReadSummary(p.Summary(o.AID)); err == nil && s.AID == o.AID {
			f.sums[o.AID] = s
		}
		if !o.IsRetired() {
			f.carriers[o.Binding] = append(f.carriers[o.Binding], o.AID)
		}
	}
	for b := range f.carriers {
		sort.Strings(f.carriers[b])
	}
	return f, nil
}

// lastDomainOf finds a binding among the last inventory's archived
// domains.
func (f facts) lastDomainOf(binding string) (*lastSubscription, *lastDomain) {
	if f.last == nil {
		return nil, nil
	}
	for i := range f.last.Subscriptions {
		s := &f.last.Subscriptions[i]
		if s.Archive == nil {
			continue
		}
		for j := range s.Archive.Domains {
			if s.Archive.Domains[j].GUID == binding {
				return s, &s.Archive.Domains[j]
			}
		}
	}
	return nil, nil
}

func (f facts) lastSubscriptionByID(id string) *lastSubscription {
	if f.last == nil {
		return nil
	}
	for i := range f.last.Subscriptions {
		if f.last.Subscriptions[i].ID == id {
			return &f.last.Subscriptions[i]
		}
	}
	return nil
}

// panelNumber orders panel ids numerically, then as text.
func panelLess(a, b string) bool {
	x, errA := strconv.ParseUint(a, 10, 64)
	y, errB := strconv.ParseUint(b, 10, 64)
	if errA == nil && errB == nil && x != y {
		return x < y
	}
	return a < b
}

func usageAccount(a keys.Account) job.UsageAccount {
	return job.UsageAccount{ID: a.ID, Login: a.Login, Type: a.Type}
}

func atProvider(owner string, n uint64) uint64 {
	if owner == config.OwnerProvider {
		return n
	}
	return 0
}

// activeSince is when the archive began archiving: the last time the
// lifecycle resumed it from a hold, else its creation.
func activeSince(o keys.Owner, ledger []Entry) *string {
	since := o.Created
	for _, e := range ledger {
		if e.Event == EventState && e.AID == o.AID && e.To == StateActive && strings.HasPrefix(e.From, StateHeld) {
			since = e.At
		}
	}
	return strPtr(since)
}

// purgeDueAt is when a held archive may be purged: holdDays after its
// hold.
func purgeDueAt(heldSince *string, holdDays int) *string {
	if heldSince == nil {
		return nil
	}
	t, err := time.Parse(time.RFC3339, *heldSince)
	if err != nil {
		return nil
	}
	return strPtr(stamp(t.Add(time.Duration(holdDays) * 24 * time.Hour)))
}

// lastBinding is the binding a retired owner file last carried.
func lastBinding(o keys.Owner) string {
	if o.Binding != "" {
		return o.Binding
	}
	for i := len(o.History) - 1; i >= 0; i-- {
		if o.History[i].Binding != "" {
			return o.History[i].Binding
		}
	}
	return ""
}

// BuildUsage builds the usage document at now (4.5). version is the
// Relical version that writes it.
func BuildUsage(p Paths, cfg *config.Config, dests Destinations, st job.State, version string, now time.Time) (job.Usage, error) {
	u := job.Usage{Format: job.UsageFormat, Version: job.UsageVersion, Generated: stamp(now), ServerID: cfg.ServerID, Relical: version,
		Domains: []job.UsageDomain{}, Subscriptions: []job.UsageSubscription{}, HeldArchives: []job.UsageHeld{}}
	f, err := readFacts(p)
	if err != nil {
		return u, err
	}
	ledger, err := ReadLedger(p)
	if err != nil && !errors.Is(err, fs.ErrNotExist) {
		return u, err
	}
	type keyed struct {
		sub, dom string
		d        job.UsageDomain
	}
	var domains []keyed
	for _, o := range f.owners {
		s, ok := f.sums[o.AID]
		if !ok {
			continue
		}
		if s.State == StateHeld {
			binding := lastBinding(o)
			h := job.UsageHeld{Archive: o.AID, LastDomain: job.UsageDomainRef{ID: o.DomainID, Name: o.DomainName, GUID: binding},
				LastSubscription: job.UsageRef{ID: o.SubscriptionID, Name: s.SubscriptionName}, LastAccount: usageAccount(o.Account),
				State: StateHeld, HeldReason: s.HeldReason, HeldSince: s.HeldSince, PurgeDue: purgeDueAt(s.HeldSince, cfg.Archive.HoldDays),
				DestinationOwner: o.DestinationOwner, ArchivedBytes: s.ArchivedBytes, StoredBytes: s.StoredBytes,
				BytesAtProvider: atProvider(o.DestinationOwner, s.StoredBytes), LastRun: s.LastRun, LastSuccess: s.LastSuccess}
			u.HeldArchives = append(u.HeldArchives, h)
			continue
		}
		if o.IsRetired() || len(f.carriers[o.Binding]) > 1 || (s.State != StateActive && s.State != StateFrozen) {
			continue
		}
		subName := s.SubscriptionName
		ua := job.UsageArchive{ID: strPtr(o.AID), State: s.State, EnabledBy: []string{}, FrozenBy: []string{}, Mode: "copy",
			DestinationOwner: o.DestinationOwner, ArchivedBytes: s.ArchivedBytes, ArchivedBytesMeasuredAt: s.LastRun,
			StoredBytes: s.StoredBytes, StoredBytesMeasuredAt: s.StoredBytesAt, StoredBytesMethod: s.StoredBytesMethod,
			BytesAtProvider: atProvider(o.DestinationOwner, s.StoredBytes), Mailboxes: s.Mailboxes, Messages: s.Messages,
			OldestMessage: s.Oldest, NewestMessage: s.Newest, ActiveSince: activeSince(o, ledger),
			LastRun: s.LastRun, LastSuccess: s.LastSuccess, FirstPassComplete: s.FirstPassComplete}
		if s.State == StateFrozen {
			ua.FrozenSince = s.StateSince
		}
		if ls, ld := f.lastDomainOf(o.Binding); ld != nil {
			ua.EnabledBy, ua.FrozenBy, ua.Mode = orEmpty(ld.EnabledBy), orEmpty(ld.FrozenBy), ls.Archive.Mode
			subName = ls.Name
		}
		domains = append(domains, keyed{o.SubscriptionID, o.DomainID, job.UsageDomain{
			Domain:       job.UsageDomainRef{ID: o.DomainID, Name: o.DomainName, GUID: o.Binding},
			Subscription: job.UsageRef{ID: o.SubscriptionID, Name: subName}, Account: usageAccount(o.Account), Archive: ua}})
	}
	// A listed domain whose binding several archives carry stays in the
	// document, blocked, until an administrator resolves it. So does one
	// that no readable archive carries while an owner file cannot be
	// read: that file may be its archive's, and no archive is copied or
	// created until it is repaired.
	if f.last != nil {
		for _, ls := range f.last.Subscriptions {
			if ls.Archive == nil {
				continue
			}
			for _, ld := range ls.Archive.Domains {
				reason := ""
				switch n := len(f.carriers[ld.GUID]); {
				case n > 1:
					reason = BlockedDuplicate
				case n == 0 && len(f.problems) > 0:
					reason = BlockedOwnerFile
				default:
					continue
				}
				_, owner := dests(ls.Archive.Destination)
				var acct job.UsageAccount
				if ls.Owner != nil {
					acct = job.UsageAccount{ID: ls.Owner.ID, Login: ls.Owner.Login, Type: ls.Owner.Type}
				}
				domains = append(domains, keyed{ls.ID, ld.ID, job.UsageDomain{
					Domain:       job.UsageDomainRef{ID: ld.ID, Name: ld.Name, GUID: ld.GUID},
					Subscription: job.UsageRef{ID: ls.ID, Name: ls.Name}, Account: acct,
					Archive: job.UsageArchive{State: "blocked", BlockedReason: reason, EnabledBy: orEmpty(ld.EnabledBy),
						FrozenBy: orEmpty(ld.FrozenBy), Mode: ls.Archive.Mode, DestinationOwner: owner}}})
			}
		}
	}
	sort.SliceStable(domains, func(i, j int) bool {
		if domains[i].sub != domains[j].sub {
			return panelLess(domains[i].sub, domains[j].sub)
		}
		return panelLess(domains[i].dom, domains[j].dom)
	})
	for _, d := range domains {
		u.Domains = append(u.Domains, d.d)
	}
	sort.SliceStable(u.HeldArchives, func(i, j int) bool {
		a, b := u.HeldArchives[i], u.HeldArchives[j]
		if *orNil(a.HeldSince) != *orNil(b.HeldSince) {
			return *orNil(a.HeldSince) < *orNil(b.HeldSince)
		}
		return a.Archive < b.Archive
	})
	if f.last != nil {
		for _, ls := range f.last.Subscriptions {
			u.Subscriptions = append(u.Subscriptions, usageSubscription(cfg, dests, st, ls))
		}
	}
	return u, nil
}

func orNil(s *string) *string {
	if s == nil {
		e := ""
		return &e
	}
	return s
}

// usageSubscription is one subscription of the last inventory with its
// backup: units, destination owner, the repository's last measured size
// (state.json) and the retention in force.
func usageSubscription(cfg *config.Config, dests Destinations, st job.State, ls lastSubscription) job.UsageSubscription {
	us := job.UsageSubscription{ID: ls.ID, Name: ls.Name, PanelStatus: ls.PanelStatus, ArchivedDomains: []string{}}
	if ls.Owner != nil {
		us.Account = job.UsageAccount{ID: ls.Owner.ID, Login: ls.Owner.Login, Type: ls.Owner.Type}
	}
	if ls.Archive != nil {
		for _, d := range ls.Archive.Domains {
			us.ArchivedDomains = append(us.ArchivedDomains, d.Name)
		}
	}
	_, owner := dests(ls.Destination)
	ret := cfg.Retention
	if ls.Retention != nil {
		ret = *ls.Retention
	}
	b := job.UsageBackup{Units: orEmpty(ls.Features), DestinationOwner: owner,
		Retention: job.UsageRetention{Daily: ret.Daily, Weekly: ret.Weekly, Monthly: ret.Monthly, Last: ret.Last}}
	if stats, ok := st[ls.Name][job.RepositoryKey]["stats"]; ok && stats.OK {
		b.StoredBytes = stats.StoredBytes
		b.StoredBytesMeasuredAt = strPtr(stamp(stats.Time))
		b.BytesAtProvider = atProvider(owner, stats.StoredBytes)
	}
	us.Backup = b
	return us
}
