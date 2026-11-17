package job

import "strings"

// GoodAction is the action key in state-jobs.json, beside "backup", of
// the newest backup result of a job, subscription and unit key that is
// OK with a snapshot. Only a newer such result replaces it (keepGood),
// so a failure, a result not tried for time or an OK result without a
// snapshot never hides the last good backup. state.json never has it.
const GoodAction = "good"

// PanelConfigNotTriedTime is the error of a panel-config backup result
// of a job whose configuration phase ran out of time before it reached
// the subscription. The report counts it as not tried (time), not as
// failed, in the panel-config part.
const PanelConfigNotTriedTime = "Plesk configuration not tried in this run: its time ran out. It goes first in the next run."

// isGood is whether r is a backup that is OK with a snapshot.
func isGood(r Result) bool {
	return r.Action == "backup" && r.OK && r.Snapshot != ""
}

// keepGood puts each good backup result of results under GoodAction in
// js, when there is none there yet or it is newer than the one there.
// js already holds every result's subscription and unit key (merge).
func keepGood(js JobState, results []Result) {
	for _, r := range results {
		if !isGood(r) {
			continue
		}
		acts := js[r.Job][r.Subscription][r.StateKey()]
		if g, ok := acts[GoodAction]; !ok || r.Time.After(g.Time) {
			acts[GoodAction] = r
		}
	}
}

// NewestGood is the newest good backup of job's subscription sub and
// unit key unitKey in js (state-jobs.json): the newer of its "good"
// result and its "backup" result when that one is OK with a snapshot,
// so a file written before "good" existed gives its last backup when it
// was good. False when there is neither. It reads state-jobs.json only:
// a 0.3.0 result in state.json is never a job's.
func NewestGood(js JobState, job, sub, unitKey string) (Result, bool) {
	acts := js[job][sub][unitKey]
	g, ok := acts[GoodAction]
	if b, bok := acts["backup"]; bok && isGood(b) && (!ok || b.Time.After(g.Time)) {
		g, ok = b, true
	}
	return g, ok
}

// partOrder is the order of the report's parts: Plesk's.
var partOrder = []string{PanelConfigTag, MailTag, FilesTag, DBTag}

// PartOf is the part of a unit key of state-jobs.json: db for db and
// db:<name>; files, mail and panel-config as they are; "" for repository
// and anything else.
func PartOf(unitKey string) string {
	switch {
	case unitKey == DBTag || strings.HasPrefix(unitKey, DBTag+":"):
		return DBTag
	case unitKey == FilesTag || unitKey == MailTag || unitKey == PanelConfigTag:
		return unitKey
	}
	return ""
}
