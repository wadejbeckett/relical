package archive

// alarms.go: the archive alarms (plan 3.4) and their acknowledgement
// (archive-ack, contract 4.3). Every alarm freezes removal from its
// archive until an administrator acknowledges it; copying goes on. An
// alarm's detail is a JSON object whose "detail" is the one line the
// screens and the report show, the other keys what the administrator
// needs to act on it (snapshot ids, contents, messages).

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"
	"sort"
	"strings"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
)

var (
	alarmIDRE = regexp.MustCompile(`^al[0-9a-f]{12}$`)
	actorRE   = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._@+-]{0,99}$`)
)

// ValidAlarmID reports whether s is an alarm id (`al` + 12 hex).
func ValidAlarmID(s string) bool { return alarmIDRE.MatchString(s) }

// ValidActor reports whether s is an actor: the panel login that acts
// (contract 4.3).
func ValidActor(s string) bool { return actorRE.MatchString(s) }

// newAlarm is an alarm of kind raised at at, its detail the text the
// screens show plus fields; snaps are the snapshot ids it names.
func newAlarm(kind string, at time.Time, text string, fields map[string]any, snaps []index.SnapID) (index.Alarm, error) {
	d := map[string]any{"detail": text}
	for k, v := range fields {
		d[k] = v
	}
	b, err := json.Marshal(d)
	if err != nil {
		return index.Alarm{}, err
	}
	return index.Alarm{Kind: kind, Raised: at.Unix(), Detail: b, Snapshots: snaps}, nil
}

// raiseAlarm raises an alarm on the archive's index and returns its id.
func raiseAlarm(w *index.Writer, kind string, at time.Time, text string, fields map[string]any, snaps []index.SnapID) (string, error) {
	a, err := newAlarm(kind, at, text, fields, snaps)
	if err != nil {
		return "", err
	}
	return w.Alarm(a)
}

// plural is "1 content" or "3 contents".
func plural(n int, one, many string) string {
	if n == 1 {
		return fmt.Sprintf("%d %s", n, one)
	}
	return fmt.Sprintf("%d %s", n, many)
}

// snapStrings are snapshot ids as strings, sorted.
func snapStrings(ids []index.SnapID) []string {
	out := make([]string, 0, len(ids))
	for _, id := range ids {
		out = append(out, id.String())
	}
	sort.Strings(out)
	return out
}

// AckResult is what archive-ack prints: the alarm as it now stands.
// Snapshots are the snapshot ids the alarm named. Those of a
// foreign-snapshot alarm, and those of an integrity alarm that the index
// does not know (unloadable or unreadable snapshots a stopped run may
// have left), reconcile never imports and never alarms on or stops for
// again; for another kind they are named for information.
type AckResult struct {
	Archive      string   `json:"archive"`
	Domain       string   `json:"domain"`
	Alarm        string   `json:"alarm"`
	Kind         string   `json:"kind"`
	Raised       string   `json:"raised"`
	Detail       string   `json:"detail"`
	Acknowledged string   `json:"acknowledged"`
	By           string   `json:"by"`
	Snapshots    []string `json:"snapshots"`
}

// AckLockWait is how long archive-ack waits for the archive's run.lock
// (contract 4.3); a variable so that tests can shorten it.
var AckLockWait = 2 * time.Minute

// Acknowledge acknowledges alarm alarmID of archive aid for actor
// (archive-ack). It holds the archive's run.lock, so no run raises or
// reads alarms meanwhile; the ledger line (who, when, which alarm and the
// snapshots it named) is written and synced before the index records the
// acknowledgement, so no acknowledgement takes effect unrecorded. An
// acknowledged foreign-snapshot alarm puts the snapshots it named into
// `ackedsnap`, and an acknowledged integrity alarm those it named that
// the index does not know. An alarm that does not exist, or was
// acknowledged already, is an error and changes nothing.
func Acknowledge(p Paths, aid, alarmID, actor string, now time.Time) (AckResult, error) {
	if !ValidAlarmID(alarmID) {
		return AckResult{}, fmt.Errorf("%q is not an alarm id", alarmID)
	}
	if !ValidActor(actor) {
		return AckResult{}, fmt.Errorf("%q is not an actor", actor)
	}
	o, err := FindArchive(p, aid, "")
	if err != nil {
		return AckResult{}, err
	}
	lock, err := LockRun(p, o.AID, AckLockWait)
	if errors.Is(err, ErrBusy) {
		return AckResult{}, fmt.Errorf("archive %s is busy: another relical process held its run.lock for more than %s; nothing was acknowledged, try again in a few minutes", o.AID, AckLockWait)
	}
	if err != nil {
		return AckResult{}, err
	}
	defer lock.Release()
	w := index.NewWriter(p.Index(o.AID))
	var a index.Alarm
	var m index.Meta
	if err := w.View(func(r *index.ReadTx) error {
		var ok bool
		var err error
		if m, err = r.Meta(); err != nil {
			return err
		}
		a, ok, err = r.Alarm(alarmID)
		if err != nil {
			return err
		}
		if !ok {
			return fmt.Errorf("archive %s has no alarm %s", o.AID, alarmID)
		}
		if a.Acked != 0 {
			return fmt.Errorf("alarm %s of archive %s was acknowledged already, on %s by %s", alarmID, o.AID, *orEmptyTime(a.Acked), a.AckedBy)
		}
		return nil
	}); err != nil {
		return AckResult{}, err
	}
	snaps := snapStrings(a.Snapshots)
	detail := map[string]string{"alarm": alarmID, "kind": a.Kind}
	if len(snaps) > 0 {
		detail["snapshots"] = strings.Join(snaps, ",")
	}
	if err := AppendLedger(p, Entry{Event: EventAck, AID: o.AID, Binding: m.Binding, By: actor, Detail: detail}, now); err != nil {
		return AckResult{}, fmt.Errorf("the ledger: %w; nothing was acknowledged", err)
	}
	if err := w.Ack(alarmID, actor, now.Unix()); err != nil {
		return AckResult{}, err
	}
	if err := writeSummary(p, o.AID); err != nil {
		return AckResult{}, err
	}
	return AckResult{Archive: o.AID, Domain: m.DomainName, Alarm: alarmID, Kind: a.Kind, Raised: *orEmptyTime(a.Raised),
		Detail: alarmDetail(a.Detail), Acknowledged: stamp(now), By: actor, Snapshots: snaps}, nil
}
