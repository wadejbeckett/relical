package archive

import (
	"reflect"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/job"
)

func TestMailboxOfAWarning(t *testing.T) {
	for w, want := range map[string]string{
		"mailbox alice@example.test: its folders could not be listed": "alice@example.test",
		`mailbox bob@example.test, folder "Work": 3 messages changed`: "bob@example.test",
		"restic could not read 2 file(s) of batch 1":                  "",
		"mailbox : nothing": "",
	} {
		if got := mailboxOf(w); got != want {
			t.Errorf("%q: %q", w, got)
		}
	}
}

// What a run leaves in the watch file: since when it is behind, since
// when removal is skipped and why (copy-and-delete only), removals of the
// last 24 hours, and mailbox problems counted over runs in a row; a run
// that did not list everything leaves the mailbox counts alone.
func TestWatchUpdate(t *testing.T) {
	w := newWatch()
	skipped := job.Removal{State: job.RemovalSkipped, Reason: removalReasonAlarm}
	at := t0
	run := func(res CopyResult, r job.Removal, mode string) {
		w.update(&res, r, mode, at)
		at = at.Add(time.Hour)
	}
	problem := CopyResult{BehindBytes: 10, Warnings: []string{"mailbox alice@example.test: x", `mailbox bob@example.test, folder "A": y`, "other"}}
	run(problem, skipped, "copy-delete")
	run(problem, skipped, "copy-delete")
	if w.BehindSince != stamp(t0) || w.RemovalSkippedSince != stamp(t0) || w.RemovalSkippedReason != removalReasonAlarm ||
		!reflect.DeepEqual(w.MailboxProblems, map[string]int{"alice@example.test": 2, "bob@example.test": 2}) {
		t.Fatalf("%+v", w)
	}
	run(CopyResult{Behind: "the run budget is spent", Warnings: []string{}}, skipped, "copy-delete")
	if w.MailboxProblems["alice@example.test"] != 2 {
		t.Errorf("a run that stopped early changed the counts: %+v", w.MailboxProblems)
	}
	run(CopyResult{Warnings: []string{"mailbox alice@example.test: x"}}, job.Removal{State: job.RemovalDone, Removed: 5}, "copy-delete")
	if w.BehindSince != "" || w.RemovalSkippedSince != "" || w.RemovalAttempted != stamp(t0.Add(3*time.Hour)) ||
		!reflect.DeepEqual(w.MailboxProblems, map[string]int{"alice@example.test": 3}) || len(w.Removals) != 1 {
		t.Fatalf("%+v", w)
	}
	if got := w.problemMailboxes(3); !reflect.DeepEqual(got, []string{"alice@example.test"}) {
		t.Errorf("%q", got)
	}
	if n := w.removed24h(t0.Add(26 * time.Hour)); n != 5 {
		t.Errorf("removed in 24 hours: %d", n)
	}
	if n := w.removed24h(t0.Add(28 * time.Hour)); n != 0 {
		t.Errorf("removed in 24 hours, a day later: %d", n)
	}
	run(CopyResult{}, job.Removal{State: job.RemovalSkipped, Reason: "mode is copy"}, "copy")
	if w.RemovalSkippedSince != "" {
		t.Errorf("a copy-mode archive's removal counts as skipped: %+v", w)
	}
}

// removalReasonAlarm is a reason removal is skipped for, in the tests of
// the watch file and the report.
const removalReasonAlarm = "an alarm of the archive is not acknowledged"
