package archive

// report.go is the archive part of `relical report` (4.4): one entry per
// active, frozen or held archive and one per blocked binding, the
// critical lines (the unacknowledged alarms of every archive that is not
// purged, duplicate bindings, owner files that cannot be read) and the
// archive warnings. It reads stored facts: owner files, summaries, the
// watch files, the escrow record, state.json and, only for archives with
// an open alarm, a summary that cannot be read or an owner file that
// cannot be read, their index (read-only).

import (
	"errors"
	"fmt"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/config"
	"github.com/wadejbeckett/relical/core/internal/escrow"
	"github.com/wadejbeckett/relical/core/internal/inventory"
	"github.com/wadejbeckett/relical/core/internal/job"
	"github.com/wadejbeckett/relical/core/internal/keys"
)

// Report thresholds (4.4).
const (
	// BehindWarn: an archive behind for longer is a warning.
	BehindWarn = 3 * 24 * time.Hour
	// RemovalSkippedWarn: a copy-and-delete archive whose removal was
	// skipped for longer is a warning, with the reason.
	RemovalSkippedWarn = 3 * 24 * time.Hour
	// EscrowWarn: archive keys without a verified escrow upload for
	// longer are a warning.
	EscrowWarn = 48 * time.Hour
	// MailboxProblemRuns: a mailbox with a problem on this many runs in a
	// row is a warning.
	MailboxProblemRuns = 3
)

// carriersText names the archives of a duplicate binding: "A and B",
// "A, B and C".
func carriersText(aids []string) string {
	if len(aids) < 2 {
		return strings.Join(aids, "")
	}
	return strings.Join(aids[:len(aids)-1], ", ") + " and " + aids[len(aids)-1]
}

// ArchiveReportOf builds the archive part of the report at now. inv is
// the inventory when it could be loaded (it names the subscription of a
// blocked domain), else nil.
func ArchiveReportOf(p Paths, cfg *config.Config, st job.State, inv *inventory.Inventory, now time.Time) job.ArchiveReport {
	rep := job.ArchiveReport{Archives: []job.ReportArchive{}, Critical: []string{}, Warnings: []string{}}
	f, err := readFacts(p)
	if err != nil {
		rep.Warnings = append(rep.Warnings, "the archives could not be read: "+err.Error())
		return rep
	}
	type keyed struct {
		held       bool
		heldSince  string
		sub, dom   string
		aid        string
		entry      job.ReportArchive
		warnings   []string
		topWarning []string
	}
	var entries []keyed
	for _, o := range f.owners {
		// Every open alarm is critical, whatever keeps its archive out of
		// the entries below (a retired archive, a duplicate binding, a
		// summary that cannot be read); only a purged archive has none.
		rep.Critical = append(rep.Critical, openAlarms(p, o.AID, o.DomainName, f.sums)...)
	}
	for _, pr := range f.problems {
		rep.Critical = append(rep.Critical, unreadableOwner(p, pr)...)
	}
	for _, o := range f.owners {
		s, ok := f.sums[o.AID]
		if !ok {
			if !o.IsRetired() {
				rep.Warnings = append(rep.Warnings, fmt.Sprintf("archive %s (%s): its summary could not be read", o.AID, o.DomainName))
			}
			continue
		}
		if s.State != StateActive && s.State != StateFrozen && s.State != StateHeld {
			continue
		}
		if s.State != StateHeld && (o.IsRetired() || len(f.carriers[o.Binding]) > 1) {
			continue
		}
		aid := o.AID
		e := job.ReportArchive{Domain: o.DomainName, Subscription: s.SubscriptionName, Archive: &aid, State: s.State, OK: true,
			LastRun: s.LastRun, LastSuccess: s.LastSuccess, Messages: s.Messages, StoredBytes: s.StoredBytes, BehindBytes: s.BehindBytes}
		if r, ok := st[s.SubscriptionName][job.ArchiveStatePrefix+o.DomainName]["archive"]; ok && r.Archive != nil && r.Archive.ID == aid {
			e.OK, e.Error = r.OK, r.Error
		}
		k := keyed{held: s.State == StateHeld, sub: o.SubscriptionID, dom: o.DomainID, aid: aid}
		var mine []string
		prefix := fmt.Sprintf("archive %s (%s)", aid, o.DomainName)
		if s.State == StateHeld && s.HeldSince != nil {
			k.heldSince = *s.HeldSince
			mine = append(mine, fmt.Sprintf("held since %s (%s)", *s.HeldSince, s.HeldReason))
			k.topWarning = append(k.topWarning, fmt.Sprintf("%s is held since %s (%s)", prefix, *s.HeldSince, s.HeldReason))
			if due := purgeDueAt(s.HeldSince, cfg.Archive.HoldDays); due != nil {
				if t, err := time.Parse(time.RFC3339, *due); err == nil && !now.Before(t) {
					mine = append(mine, "purge due since "+*due)
					k.topWarning = append(k.topWarning, fmt.Sprintf("%s: purge due since %s", prefix, *due))
				}
			}
		}
		if w, err := readWatch(p, aid); err == nil {
			e.Removed24h = w.removed24h(now)
			if t, ok := parseStamp(w.BehindSince); ok && s.BehindBytes > 0 && now.Sub(t) > BehindWarn {
				msg := fmt.Sprintf("behind since %s (%s left)", w.BehindSince, humanBytes(uint64(s.BehindBytes)))
				mine = append(mine, msg)
				k.topWarning = append(k.topWarning, prefix+": "+msg)
			}
			if t, ok := parseStamp(w.RemovalSkippedSince); ok && s.State == StateActive && now.Sub(t) > RemovalSkippedWarn {
				msg := fmt.Sprintf("removal skipped since %s: %s", w.RemovalSkippedSince, w.RemovalSkippedReason)
				mine = append(mine, msg)
				k.topWarning = append(k.topWarning, prefix+": "+msg)
			}
			for _, l := range w.problemMailboxes(MailboxProblemRuns) {
				msg := fmt.Sprintf("mailbox %s had a problem on %d runs in a row", l, w.MailboxProblems[l])
				mine = append(mine, msg)
				k.topWarning = append(k.topWarning, prefix+": "+msg)
			}
		}
		e.Warning = strings.Join(mine, "; ")
		k.entry = e
		entries = append(entries, k)
	}
	var bindings []string
	for b, aids := range f.carriers {
		if len(aids) > 1 {
			bindings = append(bindings, b)
		}
	}
	sort.Strings(bindings)
	for _, b := range bindings {
		aids := f.carriers[b]
		name, sub, subID, domID := "", "", "", ""
		if inv != nil {
			if s, d, ok := inv.ArchivedDomain(b); ok {
				name, sub, subID, domID = d.Name, s.Name, s.ID, d.ID
			}
		}
		if name == "" {
			for _, o := range f.owners {
				if o.AID == aids[0] {
					name, subID, domID = o.DomainName, o.SubscriptionID, o.DomainID
					sub = f.sums[o.AID].SubscriptionName
				}
			}
		}
		e := job.ReportArchive{Domain: name, Subscription: sub, State: "blocked", OK: false,
			Error: fmt.Sprintf("archives %s carry the same binding; nothing is archived until an administrator resolves it", carriersText(aids))}
		entries = append(entries, keyed{sub: subID, dom: domID, entry: e})
		rep.Critical = append(rep.Critical, fmt.Sprintf("%s: archives %s carry the same binding", name, carriersText(aids)))
	}
	sort.SliceStable(entries, func(i, j int) bool {
		a, b := entries[i], entries[j]
		if a.held != b.held {
			return !a.held
		}
		if a.held {
			if a.heldSince != b.heldSince {
				return a.heldSince < b.heldSince
			}
			return a.aid < b.aid
		}
		if a.sub != b.sub {
			return panelLess(a.sub, b.sub)
		}
		if a.dom != b.dom {
			return panelLess(a.dom, b.dom)
		}
		return a.aid < b.aid
	})
	for _, e := range entries {
		rep.Archives = append(rep.Archives, e.entry)
		rep.Warnings = append(rep.Warnings, e.topWarning...)
	}
	if len(f.owners) > 0 {
		rec, ok, err := escrow.ReadRecord(cfg.StateDir)
		switch {
		case err != nil:
			rep.Warnings = append(rep.Warnings, "the key escrow record could not be read: "+err.Error())
		case !ok:
			rep.Warnings = append(rep.Warnings, "the archive keys have no verified escrow upload yet")
		default:
			if t, perr := time.Parse(time.RFC3339, rec.Time); perr != nil || now.Sub(t) > EscrowWarn {
				rep.Warnings = append(rep.Warnings, "the archive keys have no verified escrow upload for 48 hours (the last: "+rec.Time+")")
			}
		}
	}
	return rep
}

// openAlarms are the critical lines of an archive's open alarms. With
// its summary, the summary's alarm count says whether to read the index;
// without one, the index is read (read-only) for its state and alarms,
// and an index that cannot be read adds nothing (the summary's warning
// already names the archive).
func openAlarms(p Paths, aid, domain string, sums map[string]index.Summary) []string {
	if s, ok := sums[aid]; ok {
		if s.State == StatePurged || s.Alarms == 0 {
			return nil
		}
		return alarmLines(p, aid, domain)
	}
	var out []string
	err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		if m.State == StatePurged {
			return nil
		}
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				out = append(out, alarmLine(domain, a))
			}
			return nil
		})
	})
	if err != nil {
		return nil
	}
	return out
}

// unreadableOwner are the critical lines of an owner file that cannot be
// read: one saying that no archive on the server is copied until it is
// repaired (Locate refuses while any owner file cannot be read), and the
// open alarms of its archive, whose id the file's name gives. The domain
// and the alarms come from the archive's index, read-only; without it the
// line names the archive.
func unreadableOwner(p Paths, problem error) []string {
	const stopped = "no archive on this server is copied until it is repaired"
	var ofe *keys.OwnerFileError
	if !errors.As(problem, &ofe) {
		return []string{fmt.Sprintf("an archive owner file cannot be read (%v); %s", problem, stopped)}
	}
	name := "archive " + ofe.AID
	var open []index.Alarm
	_ = index.Read(p.Index(ofe.AID), func(r *index.ReadTx) error {
		m, err := r.Meta()
		if err != nil {
			return err
		}
		if m.DomainName != "" {
			name = m.DomainName
		}
		if m.State == StatePurged {
			return nil
		}
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				open = append(open, a)
			}
			return nil
		})
	})
	out := []string{fmt.Sprintf("%s: the owner file of archive %s cannot be read (%v); %s", name, ofe.AID, ofe.Err, stopped)}
	for _, a := range open {
		out = append(out, alarmLine(name, a))
	}
	return out
}

func alarmLine(domain string, a index.Alarm) string {
	return fmt.Sprintf("%s: %s alarm %s raised %s: %s", domain, a.Kind, a.ID, stamp(time.Unix(a.Raised, 0)), alarmDetail(a.Detail))
}

// alarmLines are the critical lines of an archive's unacknowledged
// alarms: "<domain>: <kind> alarm <id> raised <time>: <detail>".
func alarmLines(p Paths, aid, domain string) []string {
	var out []string
	err := index.Read(p.Index(aid), func(r *index.ReadTx) error {
		return r.ForEachAlarm(func(a index.Alarm) error {
			if a.Acked == 0 {
				out = append(out, alarmLine(domain, a))
			}
			return nil
		})
	})
	if err != nil {
		out = append(out, fmt.Sprintf("%s: archive %s has open alarms, but its index could not be read: %v", domain, aid, err))
	}
	return out
}
