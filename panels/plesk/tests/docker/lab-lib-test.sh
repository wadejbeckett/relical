#!/usr/bin/env bash
#
# Checks of lab-lib.sh that need Docker but not Plesk: a lab never
# removes what it did not make, a name that could meet another lab's
# regression set is refused, the 0.3.0 snapshot ids are real ids, the
# SFTP container of a held lab keeps its port and its user's three
# folders when it is restarted after the run's temporary folder is gone,
# and the screen checks of a page's
# HTML (doubled ids, a script before its form, Run now) fail on bad
# fixture pages and pass on good ones; and the readers of the regression
# part's 0.3.0 server with a job (retained030, report030, form_value,
# status_row) on fixtures, and fact_try with px stood in for; and the
# checks of the screens the slice 2 fix pass changed (FIX_PL: the tabs,
# Overview with nothing set up, no preset, the host key box, the plain
# Backups page) on fixtures shaped as release 2 and the fix pass draw
# them, and those of slice 3 (the six tabs, the set-up steps, the pages
# not built yet, Add a destination, the two lists' columns, no word
# cover, and screen_nocover) on fixtures shaped as release 3 and release
# 4 draw them, and those of slice 4 (the main buttons, the live labels,
# Plesk's hint, the list times, the Subscriptions row, Back up's four
# parts, the Plesk configuration section of the restore page, a saved
# job's Except and list, and the Jobs list's cells) on fixtures shaped as
# release 4 and release 5 draw them; and the helpers of slice 4 for
# plans, add-on plans and the switch (plan_make, addon_make,
# plan_permission, addon_guid, addon_attach, addon_detach,
# sub_permission, sub_lock, sub_unlock_sync, sub_owner, with xmlapi and
# xml_status) with px and xml_send stood in
# and Plesk's answers canned, and the inventory state set back an hour
# (inv_back_cmd, inv_back) with docker stood in by the workstation's
# perl on copies of the extension's fixture of job-members.json. It uses
# only alpine:3 and atmoz/sftp:alpine (both small), publishes no port,
# and removes every container and network it made.
#
# Usage:
#   panels/plesk/tests/docker/lab-lib-test.sh
#
# Environment:
#   T=<prefix>  the names this test uses (default relical-v2-lab-lib-test);
#               every container and network it makes is named <prefix>-*,
#               and a container or network of that name already there
#               stops the test before it starts.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
T=${T:-relical-v2-lab-lib-test}
WORK=$(mktemp -d)
# shellcheck source=lab-lib.sh
. "$ROOT/panels/plesk/tests/docker/lab-lib.sh"
# The Plesk image is never started here: a lab_boot that got past its
# guard would start alpine, which exits at once and fails the boot.
LAB_IMAGE=alpine:3

PASSES=0
pass() { PASSES=$((PASSES + 1)); printf 'ok   %s\n' "$*"; }
# mine: every container and network named <T>-*.
mine_c() { docker ps -a --format '{{.Names}}' | grep -E "^$T-" || true; }
mine_n() { docker network ls --format '{{.Name}}' | grep -E "^$T-" || true; }
cleanup() {
    local code=$? c n
    for c in $(mine_c); do docker rm -f -v "$c" >/dev/null 2>&1 || true; done
    for n in $(mine_n); do docker network rm "$n" >/dev/null 2>&1 || true; done
    rm -rf "$WORK"
    [ -z "$(mine_c)$(mine_n)" ] || { printf 'FAIL: the test left %s\n' "$(mine_c) $(mine_n)" >&2; code=1; }
    exit $code
}
[ -z "$(mine_c)$(mine_n)" ] || fail "containers or networks named $T-* already exist; this test would remove them"
trap cleanup EXIT

# decoy <name> <label value>: a running container that is not the lab's;
# prints its id (a lab that removed it and made its own would have the
# name but not the id).
decoy() { docker run -d --name "$1" --label "relical.lab=$2" alpine:3 sleep 600; }
exists_c() { docker container inspect "$1" >/dev/null 2>&1; }
exists_n() { docker network inspect "$1" >/dev/null 2>&1; }
# same_c <name> <id>: the container <name> is still the one with <id>.
same_c() { [ "$(docker container inspect -f '{{.Id}}' "$1" 2>/dev/null)" = "$2" ]; }
# boot_try <prefix>: lab_boot of the set <prefix> in a fresh shell, given
# a minute (a boot that got past its guard waits for a Plesk that never
# answers).
boot_try() {
    timeout 60 env ROOT="$ROOT" WORK="$WORK" bash -c '. "$ROOT/panels/plesk/tests/docker/lab-lib.sh"; LAB_IMAGE=alpine:3; lab_names "$1"; lab_boot' _ "$1"
}

# 1. lab_boot refuses a set whose names are taken and removes nothing:
# another lab's container, the owner's lab, and a network alone.
id=$(decoy "$T-a-plesk" "$T-other")
if boot_try "$T-a" > "$WORK/boot-a.txt" 2>&1; then fail "lab_boot started over another lab's $T-a-plesk"; fi
same_c "$T-a-plesk" "$id" || fail "lab_boot removed another lab's container $T-a-plesk"
grep -q 'v2-lab-down.sh' "$WORK/boot-a.txt" || fail "lab_boot's refusal does not name v2-lab-down.sh: $(cat "$WORK/boot-a.txt")"
pass "lab_boot refuses when <prefix>-plesk exists, leaves it, and names v2-lab-down.sh"

id=$(decoy "$T-b-sftp" "$T-b")
if boot_try "$T-b" > "$WORK/boot-b.txt" 2>&1; then fail "lab_boot started over its own lab's running $T-b-sftp"; fi
same_c "$T-b-sftp" "$id" || fail "lab_boot removed the running $T-b-sftp of its own name (an owner's lab held by an earlier run)"
pass "lab_boot refuses when a set of the same lab is still there (an earlier, held run) and leaves it"

id=$(docker network create --label "relical.lab=$T-c" "$T-c-net")
if boot_try "$T-c" > "$WORK/boot-c.txt" 2>&1; then fail "lab_boot started over the network $T-c-net"; fi
[ "$(docker network inspect -f '{{.Id}}' "$T-c-net" 2>/dev/null)" = "$id" ] || fail "lab_boot removed the network $T-c-net"
pass "lab_boot refuses when <prefix>-net exists and leaves it"

# 2. lab_remove removes only what this run made: never a container that
# has the set's name but was made by someone else.
id=$(decoy "$T-d-plesk" "$T-d")
id2=$(decoy "$T-d-sftp" "$T-other")
(lab_names "$T-d"; lab_remove)
same_c "$T-d-plesk" "$id" && same_c "$T-d-sftp" "$id2" || fail "lab_remove removed a container this run did not make"
pass "lab_remove leaves containers named like the set that this run did not make"

# 3. A lab name ending in -reg would name another lab's regression set.
if (lab_names "$T-e-reg") 2>/dev/null; then fail "lab_names accepts the lab name $T-e-reg"; fi
(lab_names "$T-e-reg" "$T-e") || fail "lab_names refuses the regression set $T-e-reg of the lab $T-e"
(lab_names "$T-e-regx") || fail "lab_names refuses $T-e-regx"
pass "a lab name ending in -reg is refused; the regression set <lab>-reg of a lab is not"

# 4. The 0.3.0 snapshot ids: snap_id fails unless the id is eight hex digits.
cat > "$WORK/backup.json" <<'EOJ'
{
  "results": [
    {
      "unit": "files",
      "ok": true,
      "snapshot": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
    },
    {
      "unit": "mail",
      "ok": true,
      "snapshot": ""
    }
  ]
}
EOJ
[ "$(snap_id files "$WORK/backup.json")" = 01234567 ] || fail "snap_id files did not give 01234567"
if (snap_id db "$WORK/backup.json") >/dev/null 2>&1; then fail "snap_id accepted a unit with no result"; fi
if (snap_id mail "$WORK/backup.json") >/dev/null 2>&1; then fail "snap_id accepted an empty snapshot id"; fi
pass "snap_id gives the short id and fails on a missing unit or an empty id"

# 5. The SFTP container of a held lab carries its port script inside
# itself: with the run's folder gone it restarts on port 2222. Its user
# u000000-sub1 has the folders relical, relical2 and relical3, each its
# own (uid 1001) and writable by it, before and after the restart: the
# home itself is root's, so the user could not make them.
sftp_folders() { # sftp_folders <when>: the three folders, the user's own and writable
    local d out
    out=$(docker exec "$SFTP" stat -c '%u %F %n' /home/u000000-sub1 /home/u000000-sub1/relical /home/u000000-sub1/relical2 /home/u000000-sub1/relical3) \
        || fail "$1: a folder of the SFTP user is missing: $(docker exec "$SFTP" ls -la /home/u000000-sub1 2>&1)"
    [ "$out" = "$(printf '0 directory /home/u000000-sub1\n1001 directory /home/u000000-sub1/relical\n1001 directory /home/u000000-sub1/relical2\n1001 directory /home/u000000-sub1/relical3')" ] \
        || fail "$1: the SFTP user's home and folders are not root's, then the user's (uid 1001): $out"
    for d in relical relical2 relical3; do
        docker exec -u 1001 "$SFTP" sh -c "touch /home/u000000-sub1/$d/.lab-lib-test && rm /home/u000000-sub1/$d/.lab-lib-test" \
            || fail "$1: the SFTP user cannot write in $d"
    done
    if docker exec -u 1001 "$SFTP" mkdir /home/u000000-sub1/relical4 2>/dev/null; then fail "$1: the SFTP user can make a folder in its home, which is root's"; fi
}
(
    lab_names "$T-f"
    lab_network
    lab_sftp
    timeout 30 bash -c "until docker exec $SFTP sh -c 'netstat -ltn 2>/dev/null | grep -q \":2222 \"'; do sleep 1; done" \
        || fail "$SFTP does not listen on 2222: $(docker logs --tail 20 "$SFTP" 2>&1)"
    sftp_folders "after the start"
    rm -rf "$WORK/sftp.d" "$WORK/port.sh"
    [ "$(docker inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{.Source}} {{end}}{{end}}' "$SFTP")" = "" ] || fail "$SFTP bind-mounts a file from the workstation"
    docker restart "$SFTP" >/dev/null || fail "$SFTP does not restart once the run's folder is gone"
    timeout 30 bash -c "until docker exec $SFTP sh -c 'netstat -ltn 2>/dev/null | grep -q \":2222 \"'; do sleep 1; done" \
        || fail "$SFTP does not listen on 2222 after a restart: $(docker logs --tail 20 "$SFTP" 2>&1)"
    [ "$(docker container inspect -f '{{.State.Running}}' "$SFTP")" = true ] || fail "$SFTP is not running after a restart"
    sftp_folders "after a restart"
    lab_remove
    ! exists_c "$SFTP" && ! exists_n "$NET" || fail "lab_remove left the container or network this run made"
) || exit 1
pass "the SFTP container restarts on port 2222 without the run's folder; its user has relical, relical2 and relical3 of its own to write in, in a home it cannot add to, before and after the restart; lab_remove removes what the run made"

# 6. The screen checks (screen_check), on fixture pages shaped as Plesk
# sends an extension's page: the extension's content in a <template> that
# Plesk's script moves into #main, with Plesk's own markup around it.
page() { # page <file>: the content on stdin, wrapped as Plesk wraps it
    {
        printf '<!DOCTYPE html><html><head><title>Relical for Plesk</title>\n'
        printf '<input type="hidden" id="forgery_protection_token" value="0123">\n</head><body><div id="main"></div>\n'
        printf '<template id="gen-id-0123456789abcdef">'
        cat
        printf '</template>\n<script>document.getElementById("main");</script>\n</body></html>\n'
    } > "$1"
}
# A Plesk form as pm_Form_Simple draws it: every such form has these ids,
# and its script dresses the first element with the id btn-send.
plesk_form() { # plesk_form <rows> [<title>]
    printf '<form method="post" action="" enctype="application/x-www-form-urlencoded">'
    printf '<input type="hidden" name="forgery_protection_token" id="form_forgery_protection_token" value="0123">%s' "$1"
    printf '<div class="btns-box"><button type="submit" id="btn-send"></button> <a id="btn-cancel">Cancel</a></div>'
    printf '<script type="text/javascript">new Jsw.CommandButton({applyTo: "btn-send", title: "%s"});</script></form>\n' "${2:-Save}"
}
NAME_ROW='<div class="form-row"><label for="job_name">Name</label><input type="text" name="job_name" id="job_name" value=""></div>'
JOB_BOX='<div id="relical-job" data-config="{}"><div id="relical-job-keep">Keep</div></div>
<script type="text/javascript">(function () { var box = document.getElementById("relical-job"); })();</script>'
DEST_BOX='<div id="relical-dest" data-config="{}"></div>
<script type="text/javascript">(function () { var n = document.querySelector("[name=dest_host]"); })();</script>'
RUN_FORM='<form method="post" action="/modules/relical/index.php/jobs/run" id="relical-run-now-form"><input type="hidden" name="forgery_protection_token" value="0123"><input type="hidden" name="job_id" value="j1"><button type="submit" class="relical-button" id="relical-run-now">Run now</button></form>'
SAVED_BOX='<div id="relical-job-saved"></div>
<script type="text/javascript">(function () { var rows = document.getElementById("relical-job-saved"); })();</script>'
# screen <path> <file>: screen_check alone; succeeds when it kept no fault,
# the faults are in $WORK/screen-err.txt and the passes in screen-ok.txt.
screen() {
    rm -f "$WORK/screen-ok.txt" "$WORK/screen-err.txt"
    screen_check "$1" "$2"
    [ ! -s "$WORK/screen-err.txt" ]
}
# screen_fails <path> <file> <reason>: the page fails, naming the reason.
screen_fails() {
    if screen "$1" "$2"; then fail "the screen check passed $(basename "$2") as $1: $(cat "$WORK/screen-ok.txt")"; fi
    grep -qF -- "$3" "$WORK/screen-err.txt" || fail "the screen check failed $(basename "$2") but not for '$3': $(cat "$WORK/screen-err.txt")"
}
# screen_passes <path> <file> <count>: the page passes with <count> ok lines.
screen_passes() {
    screen "$1" "$2" || fail "the screen check failed $(basename "$2") as $1: $(cat "$WORK/screen-err.txt")"
    [ "$(wc -l < "$WORK/screen-ok.txt")" = "$3" ] || fail "$(basename "$2") as $1 printed not $3 ok lines: $(cat "$WORK/screen-ok.txt")"
}
M=/modules/relical/index.php

[ "$(screen_route "$M")" = index/index ] && [ "$(screen_route /modules/relical/)" = index/index ] && [ "$(screen_route "$M/jobs")" = jobs/index ] \
    && [ "$(screen_route "$M/jobs/edit?id=j1")" = jobs/edit ] && [ "$(screen_route "$M/index/destination?id=d1")" = index/destination ] \
    || fail "screen_route does not give the controller and action of a page's path"
pass "screen_route gives the controller and action of a Relical page's path"

# (a) Doubled ids, only inside the extension's content.
printf '<div class="relical-zone"><span id="zone">Server time: UTC</span></div><p id="note">one</p><p id="note">two</p>' | page "$WORK/dup.html"
screen_fails "$M" "$WORK/dup.html" 'the id "note" occurs 2 times'
printf '<div class="relical-zone"><span id="zone">Server time: UTC</span></div><p id="note">one</p>' | page "$WORK/overview.html"
screen_passes "$M" "$WORK/overview.html" 1
grep -qF 'ok   screen index/index: no element id twice' "$WORK/screen-ok.txt" || fail "the ok line names no page: $(cat "$WORK/screen-ok.txt")"
pass "(a) a page with an id twice in its content fails, naming the id; the same page with it once passes (the forgery token of Plesk's own page outside the content is not counted)"

{ plesk_form '<div class="form-row"><input name="sftp_host"></div>'; plesk_form '<div class="form-row"><input name="archive_mode"></div>'; } | page "$WORK/two-forms.html"
screen_fails "$M/restore/index?dom_id=1" "$WORK/two-forms.html" 'the id "btn-send" occurs 2 times'
screen_passes "$M/index/settings" "$WORK/two-forms.html" 1
grep -qF 'the as-built 0.3.0 settings page' "$WORK/screen-ok.txt" || fail "index/settings is let through without naming why: $(cat "$WORK/screen-ok.txt")"
SCREEN_030=1 screen_passes "$M" "$WORK/two-forms.html" 1
pass "(a) two Plesk forms on one page fail on btn-send, except the as-built 0.3.0 settings page (index/settings, and the 0.3.0 package's own first page), which is named"

printf '<p>no template</p>' > "$WORK/bare.html"
screen_fails "$M" "$WORK/bare.html" 'no extension content'
pass "(a) a page without the extension's content fails rather than passing unread"

# (b) The page scripts after the form: the order of d06faab (the script
# before the form) fails, the order of S1-F1 passes, on each page.
{ printf '%s\n' "$JOB_BOX"; plesk_form "$NAME_ROW"; } | page "$WORK/add-early.html"
screen_fails "$M/jobs/add" "$WORK/add-early.html" '(b) a script that looks up markup runs before the form exists'
grep -qF 'the page script box #relical-job stands before the end of the form' "$WORK/screen-err.txt" || fail "the early box is not named: $(cat "$WORK/screen-err.txt")"
{ plesk_form "$NAME_ROW"; printf '%s\n' "$JOB_BOX"; } | page "$WORK/add-good.html"
screen_passes "$M/jobs/add" "$WORK/add-good.html" 2
grep -qF 'ok   screen jobs/add: every page script that looks up markup stands after the form' "$WORK/screen-ok.txt" || fail "no ok line for the order: $(cat "$WORK/screen-ok.txt")"
{ printf '<script>document.addEventListener("DOMContentLoaded", function () { document.getElementById("relical-job"); });</script>'; plesk_form "$NAME_ROW"; printf '%s\n' "$JOB_BOX"; } | page "$WORK/add-waits.html"
screen_passes "$M/jobs/add" "$WORK/add-waits.html" 2
plesk_form "$NAME_ROW" | page "$WORK/add-nobox.html"
screen_fails "$M/jobs/add" "$WORK/add-nobox.html" 'the page script box #relical-job is not on the page'
printf '<p>This version runs one job.</p>' | page "$WORK/add-one-job.html"
screen_passes "$M/jobs/add" "$WORK/add-one-job.html" 2
for route in index/destination-add 'index/destination?id=d1'; do
    { printf '%s\n' "$DEST_BOX"; plesk_form '<div class="form-row"><input name="dest_host"></div>'; } | page "$WORK/dest-early.html"
    screen_fails "$M/$route" "$WORK/dest-early.html" '(b) a script that looks up markup runs before the form exists'
    { plesk_form '<div class="form-row"><input name="dest_host"></div>'; printf '%s\n' "$DEST_BOX"; } | page "$WORK/dest-good.html"
    screen_passes "$M/$route" "$WORK/dest-good.html" 2
done
pass "(b) on Add job and both destination pages a script before the form fails and the box after it passes; one that waits for DOMContentLoaded passes; a form page without its script box fails; Add job with no form (one job saved) passes"

# (c) The job's page: one Plesk form, Run now a control of its own.
{ printf '%s\n' "$RUN_FORM"; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-good.html"
screen_passes "$M/jobs/edit?id=j1" "$WORK/edit-good.html" 3
grep -qF 'ok   screen jobs/edit: one Plesk form; Run now is a control of its own' "$WORK/screen-ok.txt" || fail "no ok line for Run now: $(cat "$WORK/screen-ok.txt")"
# As at d06faab: Run now was a Plesk form of its own, its title set by
# its script, so its button and the job form's share btn-send.
{ plesk_form '<input type="hidden" name="job_id" value="j1">' 'Run now' | sed 's#action=""#action="/modules/relical/index.php/jobs/run"#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-two-forms.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-two-forms.html" '(a) the id "btn-send" occurs 2 times'
grep -qF '(c) 2 Plesk forms (elements with the id btn-send), not one' "$WORK/screen-err.txt" && grep -qF '(c) no control with the visible text "Run now" in its own markup' "$WORK/screen-err.txt" \
    || fail "the job's page with two Plesk forms does not fail (c) on both counts: $(cat "$WORK/screen-err.txt")"
{ printf '%s\n' "$RUN_FORM" | sed 's#<button.*</button>#<script>document.getElementById("relical-run-now-form").innerHTML += "<button type=\\"submit\\" id=\\"relical-run-now\\">Run now</button>";</script>#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-script-text.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-script-text.html" '(c) no control with the visible text "Run now" in its own markup'
{ printf '%s\n' "$RUN_FORM" | sed 's#jobs/run#jobs/edit#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-wrong-target.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-wrong-target.html" '(c) no control with the visible text "Run now"'
{ printf '%s\n' "$RUN_FORM"; printf '%s\n' "$SAVED_BOX"; plesk_form "$NAME_ROW"; } | page "$WORK/edit-early.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-early.html" '(b) a script that looks up markup runs before the form exists'
{ printf '%s\n' "$RUN_FORM"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-no-form.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-no-form.html" '(c) 0 Plesk forms (elements with the id btn-send), not one'
{ printf '%s\n' "$RUN_FORM" | sed 's#method="post"#method="get"#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-get.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-get.html" '(c) no control with the visible text "Run now"'
{ printf '%s\n' "$RUN_FORM" | sed 's#<button.*</button>#<input type="button" id="relical-run-now" value="Run now">#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-input-button.html"
screen_fails "$M/jobs/edit?id=j1" "$WORK/edit-input-button.html" '(c) no control with the visible text "Run now"'
{ printf '%s\n' "$RUN_FORM" | sed 's#<button.*</button>#<input type="submit" id="relical-run-now" value="Run now">#'; plesk_form "$NAME_ROW"; printf '%s\n' "$SAVED_BOX"; } | page "$WORK/edit-input-submit.html"
screen_passes "$M/jobs/edit?id=j1" "$WORK/edit-input-submit.html" 3
pass "(c) the job's page passes with one Plesk form and Run now in its own form to jobs/run (a button, or an input of type submit); it fails with Run now as a second Plesk form (as at d06faab), with no Plesk form at all, with Run now's text set by a script, posting elsewhere, in a form sent with GET, as an input that does not submit, or with its script before the form"

# screen_require: a run fails unless each named page was checked at least
# once, so a lab whose get stopped checking does not pass with nothing
# checked.
rm -f "$WORK/screens-checked.txt"
if (screen_require jobs/add) > "$WORK/req-out.txt" 2>&1; then fail "screen_require passed with no page checked"; fi
printf 'jobs/add\nindex/destination-add\n' > "$WORK/screens-checked.txt"
if (screen_require jobs/add jobs/edit index/destination-add index/destination) > "$WORK/req-out.txt" 2>&1; then fail "screen_require passed with jobs/edit and index/destination never checked"; fi
grep -qF 'screens never checked on their HTML: jobs/edit index/destination' "$WORK/req-out.txt" || fail "screen_require does not name the pages never checked: $(cat "$WORK/req-out.txt")"
printf 'jobs/edit\nindex/destination\n' >> "$WORK/screens-checked.txt"
(screen_require jobs/add jobs/edit index/destination-add index/destination) > "$WORK/req-out.txt" 2>&1 || fail "screen_require failed with every page checked: $(cat "$WORK/req-out.txt")"
pass "screen_require fails, naming them, while any of the named pages was never checked, and passes once each was"

# get checks every page it fetched with a 200, and only those (curl and
# the container are stood in for: get fetches the fixture page).
rm -f "$WORK/screens-checked.txt" "$WORK/screen-ok.txt" "$WORK/screen-err.txt" "$WORK/pages.tsv"
(
    # shellcheck disable=SC2329
    px() { printf '0\n'; }
    # shellcheck disable=SC2329
    curl() {
        local out=
        while [ $# -gt 0 ]; do
            if [ "$1" = -o ]; then out=$2; shift; fi
            shift
        done
        cp "$WORK/$GOT_PAGE" "$out"
        printf '%s' "$GOT_CODE"
    }
    BASE=https://lab.example.test:8443 COOKIES=$WORK
    code=$(GOT_PAGE=edit-good.html GOT_CODE=200 get admin "$M/jobs/edit?id=j1" "$WORK/got.html")
    [ "$code" = 200 ] || fail "get printed '$code', not 200"
    code=$(GOT_PAGE=dup.html GOT_CODE=403 get admin "$M/jobs/add" "$WORK/got.html")
    [ "$code" = 403 ] || fail "get printed '$code', not 403"
) || exit 1
[ "$(cat "$WORK/screens-checked.txt")" = jobs/edit ] || fail "get did not check the page it fetched with a 200 (and only it): '$(cat "$WORK/screens-checked.txt" 2>/dev/null)'"
[ "$(cat "$WORK/pages.tsv")" = "$(printf 'jobs/edit\tadmin\t%s' "$WORK/got.html")" ] || fail "get did not keep the page it fetched with a 200 (and only it) in pages.tsv: '$(cat "$WORK/pages.tsv" 2>/dev/null)'"
grep -qF 'ok   screen jobs/edit: one Plesk form; Run now is a control of its own' "$WORK/screen-ok.txt" && [ ! -s "$WORK/screen-err.txt" ] || fail "get's check of the job's page kept no pass: $(cat "$WORK/screen-ok.txt" "$WORK/screen-err.txt" 2>/dev/null)"
pass "get checks the page it fetched with a 200 and records it in screens-checked.txt and, with its cookie jar and file, in pages.tsv; a page answered otherwise is not checked"

# ok() fails the run on a screen check that failed in a subshell, and
# prints the passed checks before its own line.
screen "$M" "$WORK/dup.html" || true
if (ok "after a failed screen check") > "$WORK/ok-out.txt" 2>&1; then fail "ok() passed after a failed screen check"; fi
grep -qF 'a Relical screen failed a check of its HTML' "$WORK/ok-out.txt" && grep -qF 'screen index/index (GET /modules/relical/index.php): (a) the id "note" occurs 2 times' "$WORK/ok-out.txt" \
    || fail "ok() after a failed screen check does not name the page and the reason: $(cat "$WORK/ok-out.txt")"
code=$(get_page() { screen_check "$M/jobs/add" "$WORK/add-good.html"; printf 200; }; rm -f "$WORK/screen-err.txt" "$WORK/screen-ok.txt"; get_page)
[ "$code" = 200 ] || fail "a screen check printed into get's answer: '$code'"
ok "after passed screen checks" > "$WORK/ok-out.txt"
[ "$(tail -n 1 "$WORK/ok-out.txt")" = 'ok   after passed screen checks' ] && grep -qF 'ok   screen jobs/add:' "$WORK/ok-out.txt" && [ ! -s "$WORK/screen-ok.txt" ] \
    || fail "ok() did not print the passed screen checks once before its line: $(cat "$WORK/ok-out.txt")"
pass "ok() fails with the page and the reason after a screen check failed in a command substitution, and prints the passed checks once before its own line"

# 7. What the regression part reads on the upgraded 0.3.0 server with a
# job (TEST-PLAN.md, "v2 slice 2: the upgraded 0.3.0 server with a job").
# retained030: of 0.3.0 copies made on one day, the oldest and the newest
# of each unit (restic 0.19 keeps the oldest copy of a count it cannot
# fill, and the last of the day).
cat > "$WORK/snaps.json" <<'EOJ'
[
  {"id": "f1", "time": "2026-11-12T03:01:00.1+00:00", "tags": ["files"]},
  {"id": "f3", "time": "2026-11-12T03:20:00.1+00:00", "tags": ["files"]},
  {"id": "f2", "time": "2026-11-12T03:10:00.1+00:00", "tags": ["files"]},
  {"id": "d1", "time": "2026-11-12T03:01:01.1+00:00", "tags": ["db:example_wp", "db"]},
  {"id": "d2", "time": "2026-11-12T03:21:01.1+00:00", "tags": ["db", "db:example_wp"]},
  {"id": "d3", "time": "2026-11-12T03:11:01.1+00:00", "tags": ["db", "db:example_wp"]},
  {"id": "m1", "time": "2026-11-12T03:01:02.1+00:00", "tags": ["mail"]}
]
EOJ
[ "$(retained030 "$WORK/snaps.json" | tr '\n' ' ')" = 'd1 d2 f1 f3 m1 ' ] || fail "retained030 kept '$(retained030 "$WORK/snaps.json" | tr '\n' ' ')', not the oldest and newest of each unit"
jq '.[1].time = "2026-11-13T00:00:01.1+00:00"' "$WORK/snaps.json" > "$WORK/snaps-2days.json"
if (retained030 "$WORK/snaps-2days.json") >/dev/null 2>&1; then fail "retained030 gave an answer for copies made on two days"; fi
pass "retained030 keeps the oldest and the newest copy of each unit made on one day (tags in any order) and refuses copies of two days"

# report030: the 0.3.0 part of `relical report` as compared before and
# after a job: counts, rows, warnings, failures and skipped lines, without
# the jobs part, the times and the sizes.
cat > "$WORK/report-0.json" <<'EOJ'
{"generated": "2026-11-12T03:00:00Z", "subscriptions": 2, "ok": 5, "failed": 0, "skipped_rows": 0, "stored_bytes": 100,
 "rows": [{"subscription": "example.test", "unit": "files", "ok": true, "time": "2026-11-12T03:00:00Z", "error": "", "stored_bytes": 100}],
 "renamed": [], "skipped": [], "warnings": ["w1"], "archives": [], "critical": []}
EOJ
jq '.generated = "2026-11-12T04:00:00Z" | .stored_bytes = 200 | .rows[0].time = "2026-11-12T04:00:00Z" | .rows[0].stored_bytes = 200
    | .jobs = [{"id": "j1"}]' "$WORK/report-0.json" > "$WORK/report-same.json"
[ "$(report030 "$WORK/report-same.json")" = "$(report030 "$WORK/report-0.json")" ] || fail "report030 differs on the jobs part, a time or a size"
for change in '.failed = 1' '.ok = 4' '.subscriptions = 1' '.warnings += ["w2"]' '.rows[0].ok = false' '.rows[0].error = "e"' \
    '.rows += [{"subscription": "other.example.test", "unit": "files", "ok": true, "time": "", "error": ""}]' \
    '.skipped = [{"name": "other.example.test", "reason": "r"}]' '.critical = ["c"]' '.skipped_rows = 1'; do
    jq "$change" "$WORK/report-0.json" > "$WORK/report-changed.json"
    [ "$(report030 "$WORK/report-changed.json")" != "$(report030 "$WORK/report-0.json")" ] || fail "report030 does not see the change $change"
done
if (report030 "$WORK/no-such-report.json") >/dev/null 2>&1; then fail "report030 gave an answer for a missing report"; fi
pass "report030 leaves out the jobs part, the times and the sizes, and sees a change of any count, row, warning, failure or skipped line"

# form_value and status_row: the saved 0.3.0 settings and the status table
# on the 0.3.0 settings page, as Plesk's form and the page draw them.
cat > "$WORK/settings.html" <<'EOH'
<form><div class="form-row"><input type="text" name="sftp_host" id="sftp_host" value="sftp.example.test" class="f-large-size"></div>
<input type="text" name="sftp_port" id="sftp_port" value="2222"><input type="text" value="02:15" name="backup_time" id="backup_time">
<input type="radio" name="scope" id="scope-plans" value="plans"><input type="radio" name="scope" id="scope-all" value="all" checked="checked">
<input type="radio" name="other" id="other-a" value="a"></form>
<table class="relical-table"><thead><tr><th>Subscription</th><th>Units</th><th>Last success</th></tr></thead><tbody>
<tr>
  <td>example.test</td>
  <td><span class="relical-unit relical-ok" title="2026-11-12 03:01">files OK</span>
  <span class="relical-unit relical-error" title="2026-11-12 03:01">mail failed</span></td>
  <td>2026-11-12 03:01</td>
</tr>
<tr><td>Plesk configuration</td><td><span class="relical-unit relical-ok" title="2026-11-12 03:02">panel-config OK</span></td><td>2026-11-12 03:02</td></tr>
</tbody></table>
EOH
[ "$(form_value "$WORK/settings.html" sftp_host)" = sftp.example.test ] && [ "$(form_value "$WORK/settings.html" backup_time)" = 02:15 ] \
    || fail "form_value did not read sftp_host and backup_time"
[ "$(form_value "$WORK/settings.html" scope)" = all ] || fail "form_value scope gave '$(form_value "$WORK/settings.html" scope)', not the checked radio button's value"
[ -z "$(form_value "$WORK/settings.html" other)" ] || fail "form_value read a radio button that is not checked"
[ -z "$(form_value "$WORK/settings.html" sftp_user)" ] || fail "form_value read a field that is not on the page"
# A Plesk tick: a hidden "0", then the checkbox of the same name.
printf '<input type="hidden" name="job_leave_out_logs" value="0"><input type="checkbox" name="job_leave_out_logs" id="job_leave_out_logs" value="1" checked="checked">\n<input type="hidden" name="job_other" value="0"><input type="checkbox" name="job_other" id="job_other" value="1">\n<input type="hidden" name="job_rev" value="3"><input type="hidden" name="job_rev" value="4">\n' > "$WORK/tick.html"
[ "$(form_value "$WORK/tick.html" job_leave_out_logs)" = 1 ] && [ "$(form_value "$WORK/tick.html" job_other)" = 0 ] && [ "$(form_value "$WORK/tick.html" job_rev)" = 3 ] \
    || fail "form_value of a Plesk tick: ticked '$(form_value "$WORK/tick.html" job_leave_out_logs)', not ticked '$(form_value "$WORK/tick.html" job_other)', a field twice '$(form_value "$WORK/tick.html" job_rev)'"
[ "$(status_row "$WORK/settings.html" example.test)" = 'example.test | files OK mail failed | 2026-11-12 03:01' ] \
    || fail "status_row example.test gave '$(status_row "$WORK/settings.html" example.test)'"
[ "$(status_row "$WORK/settings.html" 'Plesk configuration')" = 'Plesk configuration | panel-config OK | 2026-11-12 03:02' ] || fail "status_row of the Plesk configuration"
[ -z "$(status_row "$WORK/settings.html" other.example.test)" ] || fail "status_row gave a row for a subscription not in the table"
pass "form_value reads a field's value in any attribute order, of radio buttons the checked one's, of a Plesk tick 1 when ticked and its hidden 0 when not, of a field twice the first; status_row gives a status row's cells as text, nothing for a subscription not listed"

# timer_calendars: a timer's calendar as units030 compares it, without
# the next time it fires, which moves on whenever the timer fires during a
# run (the hourly archive timer does, in any run that crosses an hour).
printf 'abc  relical-archive.timer\nTimersCalendar={ OnCalendar=*-*-* *:05:00 ; next_elapse=Thu 2026-11-12 04:05:00 UTC }\nDropInPaths=\n' > "$WORK/cal-0.txt"
sed 's/04:05:00 UTC/05:05:00 UTC/' "$WORK/cal-0.txt" > "$WORK/cal-1.txt"
[ "$(timer_calendars < "$WORK/cal-1.txt")" = "$(timer_calendars < "$WORK/cal-0.txt")" ] || fail "timer_calendars differs when only the next time the timer fires moved: $(diff <(timer_calendars < "$WORK/cal-0.txt") <(timer_calendars < "$WORK/cal-1.txt"))"
grep -qxF 'TimersCalendar={ OnCalendar=*-*-* *:05:00 }' <(timer_calendars < "$WORK/cal-0.txt") || fail "timer_calendars did not keep the calendar: $(timer_calendars < "$WORK/cal-0.txt")"
for change in 's/\*:05:00 ;/*:06:00 ;/' 's/^abc /abd /' 's/^DropInPaths=$/DropInPaths=\/etc\/x.conf/'; do
    sed "$change" "$WORK/cal-0.txt" > "$WORK/cal-2.txt"
    [ "$(timer_calendars < "$WORK/cal-2.txt")" != "$(timer_calendars < "$WORK/cal-0.txt")" ] || fail "timer_calendars does not see the change $change"
done
pass "timer_calendars leaves out only the next time a timer fires, and sees a change of calendar, unit file hash or drop-in"

# fact_try: a lab fact holds only when Plesk did what TEST-PLAN.md
# records, and a refusal counts only when Plesk gave the reason the fact
# names (a refusal for another reason, such as a bad option, is no fact).
# px is stood in for by a function that prints a message and exits 1 or 0.
LIC='Error: no available resources of this type (domains) left'
(px() { printf '%s\n' "$LIC"; return 1; }; fact_try "a second subscription" refused cmd 'no available resources of this type (domains)') > "$WORK/fact-lic.txt" 2>&1 \
    || fail "fact_try failed on the licence's refusal: $(cat "$WORK/fact-lic.txt")"
grep -qF 'fact: a second subscription is refused: Error: no available resources' "$WORK/fact-lic.txt" || fail "fact_try did not print the refusal: $(cat "$WORK/fact-lic.txt")"
if (px() { printf 'Unable to find service plan Default Domain\n'; return 1; }; fact_try "a second subscription" refused cmd 'no available resources of this type (domains)') > "$WORK/fact-other.txt" 2>&1; then
    fail "fact_try counted a refusal for another reason as the licence's: $(cat "$WORK/fact-other.txt")"
fi
grep -qF 'Unable to find service plan Default Domain' "$WORK/fact-other.txt" || fail "fact_try did not show the other refusal's output: $(cat "$WORK/fact-other.txt")"
if (px() { return 0; }; fact_try "a second subscription" refused cmd 'no available resources of this type (domains)') > "$WORK/fact-allowed.txt" 2>&1; then
    fail "fact_try passed a fact recorded as refused that Plesk allowed"
fi
(px() { printf 'Error: something\n'; return 1; }; fact_try "a second customer" refused cmd) > "$WORK/fact-any.txt" 2>&1 || fail "fact_try without a reason refused a refusal: $(cat "$WORK/fact-any.txt")"
(px() { return 0; }; fact_try "a subdomain" allowed cmd) > /dev/null 2>&1 || fail "fact_try failed on an allowed fact recorded as allowed"
pass "fact_try passes the refusal TEST-PLAN.md records only with the reason it names, fails on a refusal for another reason (showing Plesk's output) and on an allowed command"

# page_token: the first form field with a token, else the page's meta tag.
A=0123456789abcdef0123456789abcdef B=fedcba9876543210fedcba9876543210
printf '<meta name="forgery_protection_token" id="forgery_protection_token" content="%s">\n<input type="hidden" name="forgery_protection_token" value="">\n<input type="hidden" name="forgery_protection_token" value="%s">\n' "$A" "$B" > "$WORK/tok-1.html"
[ "$(page_token "$WORK/tok-1.html")" = "$B" ] || fail "page_token with a filled field: $(page_token "$WORK/tok-1.html")"
printf '<meta name="forgery_protection_token" id="forgery_protection_token" content="%s">\n<input type="hidden" name="forgery_protection_token" value="">\n' "$A" > "$WORK/tok-2.html"
[ "$(page_token "$WORK/tok-2.html")" = "$A" ] || fail "page_token with only an empty field: $(page_token "$WORK/tok-2.html")"
printf '<input type="hidden" name="forgery_protection_token" value="">\n' > "$WORK/tok-3.html"
[ -z "$(page_token "$WORK/tok-3.html")" ] || fail "page_token made up a token"
pass "page_token takes the first field that carries a token, else the page's meta tag, and nothing when neither has one"

# lab_slot: the first whole minute at least a minute ahead, and before
# the timer's next elapse; none when the elapse is under two minutes away.
E=1794470400 # a quarter hour (:00)
[ "$(lab_slot $((E - 600)) $E)" = $((E - 540)) ] || fail "lab_slot 10 minutes before the elapse: $(lab_slot $((E - 600)) $E)"
[ "$(lab_slot $((E - 599)) $E)" = $((E - 480)) ] || fail "lab_slot 9:59 before the elapse: $(lab_slot $((E - 599)) $E)"
[ "$(lab_slot $((E - 120)) $E)" = $((E - 60)) ] || fail "lab_slot two minutes before the elapse: $(lab_slot $((E - 120)) $E)"
for d in 119 60 1 0 -5; do
    if lab_slot $((E - d)) $E >/dev/null; then fail "lab_slot gave a slot $d seconds before the elapse"; fi
done
if lab_slot x $E >/dev/null; then fail "lab_slot took a time that is not a number"; fi
pass "lab_slot gives the first whole minute at least 60 seconds ahead, before the elapse, and nothing when the elapse is under two minutes away"

# The run log readers, on fixture lines as the core writes them.
logl() { # logl <event> <command> <pid or ""> <json result or ""> [<args json>]
    jq -cn --arg e "$1" --arg c "$2" --arg p "$3" --arg r "$4" --arg a "${5:-}" \
        '{time: "2026-11-12T10:15:02Z", event: $e, command: $c} + (if $a != "" then {args: ($a | fromjson)} else {} end)
         + (if $p != "" then {pid: ($p | tonumber)} else {} end) + (if $r != "" then {result: ($r | fromjson)} else {} end)'
}
note() { logl note "$1" "" "$(jq -cn --arg n "$2" '$n')"; }
res() { logl result "$1" "" "$2"; }
{
    logl start backup 41 '' '["-config","/etc/relical/config.json","backup","--due"]'
    note backup 'job j2 started, due at 2026-11-12T10:14:00Z'
    logl start backup 41 '' '["--job","j2"]'
    res backup '{"subscription":"example.test","unit":"files","action":"backup","ok":true,"job":"j2"}'
} > "$WORK/log-due.jsonl"
[ "$(log_due_start j2 < "$WORK/log-due.jsonl")" = "$(printf '2026-11-12T10:15:02Z\t2026-11-12T10:14:00Z')" ] || fail "log_due_start on a pass's start: $(log_due_start j2 < "$WORK/log-due.jsonl" 2>&1)"
[ "$(log_starts j2 < "$WORK/log-due.jsonl")" = 2 ] && [ "$(log_starts j3 < "$WORK/log-due.jsonl")" = 0 ] || fail "log_starts: j2 $(log_starts j2 < "$WORK/log-due.jsonl"), j3 $(log_starts j3 < "$WORK/log-due.jsonl")"
{ cat "$WORK/log-due.jsonl"; logl start backup 77 '' '["-config","/etc/relical/config.json","backup","--job","j2"]'; } > "$WORK/log-runnow.jsonl"
[ "$(log_starts j2 < "$WORK/log-runnow.jsonl")" = 3 ] || fail "log_starts does not count a Run now's start line (its args are the command line)"
if log_due_start j2 < "$WORK/log-runnow.jsonl" 2> "$WORK/log-runnow.err"; then fail "log_due_start passed a start of j2 by another process (Run now)"; fi
grep -q 'not written by a backup --due pass' "$WORK/log-runnow.err" || fail "log_due_start's reason: $(cat "$WORK/log-runnow.err")"
sed '/"--due"/d' "$WORK/log-due.jsonl" > "$WORK/log-nopass.jsonl"
if log_due_start j2 < "$WORK/log-nopass.jsonl" 2>/dev/null; then fail "log_due_start passed a start with no backup --due pass"; fi
grep -v 'started, due at' "$WORK/log-due.jsonl" > "$WORK/log-nonote.jsonl"
if log_due_start j2 < "$WORK/log-nonote.jsonl" 2>/dev/null; then fail "log_due_start passed without the pass's note"; fi
if log_due_start j3 < "$WORK/log-due.jsonl" 2>/dev/null; then fail "log_due_start passed a job that was not started"; fi
if log_due_start j < "$WORK/log-due.jsonl" 2>/dev/null; then fail "log_due_start took j2's note for the job j"; fi
pass "log_due_start passes a job started by a backup --due pass and fails on a start by Run now, with no pass, without the pass's note, or for a job not started; log_starts counts a job's start lines and notes"

W8='waiting for the repository of example.test at d1'
FREE='the repository of example.test at d1 is free after 41s'
{
    logl start backup 50 '' '["--job","j4"]'
    logl start forget 51 '' '["--job","j2"]'
    note forget "$W8"
    res backup '{"subscription":"example.test","unit":"files","action":"backup","ok":true,"job":"j4"}'
    note forget "$FREE"
    res forget '{"subscription":"example.test","action":"forget","ok":true,"job":"j2"}'
    res backup '{"subscription":"example.test","unit":"repository","action":"forget","ok":true,"job":"j4"}'
} > "$WORK/log-wait.jsonl"
waits() { log_waits_for forget j2 backup j4 backup example.test d1; }
[ "$(waits < "$WORK/log-wait.jsonl")" = "$FREE" ] || fail "log_waits_for on a forget that waited for a backup: $(waits < "$WORK/log-wait.jsonl" 2>&1)"
bad_wait() { # bad_wait <what> <sed script> <reason the check must give>
    sed "$2" "$WORK/log-wait.jsonl" > "$WORK/log-bad.jsonl"
    if waits < "$WORK/log-bad.jsonl" > /dev/null 2> "$WORK/log-bad.err"; then fail "log_waits_for passed $1"; fi
    grep -qF -- "$3" "$WORK/log-bad.err" || fail "log_waits_for on $1 gave: $(cat "$WORK/log-bad.err")"
}
bad_wait "a forget that never waited" "/waiting for the repository/d" 'it did not wait'
bad_wait "a wait note of the backup, not the forget" 's/"command":"forget","result":"waiting/"command":"backup","result":"waiting/' 'it did not wait'
bad_wait "a wait at another destination" 's/example.test at d1"/example.test at d2"/' 'it did not wait'
bad_wait "a wait that ended before the backup's result" '4{h;d};5{G}' 'ended before'
bad_wait "a forget result before the backup's result" '4{h;d};6{G}' 'ended before'
bad_wait "a failed forget" '6s/"ok":true/"ok":false/' 'is not OK'
bad_wait "a failed backup of the holder" '7s/"ok":true/"ok":false/' 'is not OK'
bad_wait "no backup result of the holder" '4d' 'no backup result'
{ cat "$WORK/log-wait.jsonl"; note backup 'job j4 waits for a free place (jobs at once: 2)'; } > "$WORK/log-place.jsonl"
if waits < "$WORK/log-place.jsonl" > /dev/null 2> "$WORK/log-place.err"; then fail "log_waits_for passed a wait for a place"; fi
grep -qF 'a wait for a place' "$WORK/log-place.err" || fail "log_waits_for on a place note gave: $(cat "$WORK/log-place.err")"
# A job's Run now that waited for the 0.3.0 forget (a result of no job).
{
    logl start forget 60 '' '["--all"]'
    logl start backup 61 '' '["--job","j1"]'
    note backup 'waiting for the repository of example.test at d2'
    res forget '{"subscription":"example.test","action":"forget","ok":true}'
    note backup 'the repository of example.test at d2 is free after 3s'
    res backup '{"subscription":"example.test","unit":"files","action":"backup","ok":true,"job":"j1"}'
} > "$WORK/log-030.jsonl"
log_waits_for backup j1 forget '' forget example.test d2 < "$WORK/log-030.jsonl" > /dev/null || fail "log_waits_for on a Run now that waited for the 0.3.0 forget: $(log_waits_for backup j1 forget '' forget example.test d2 < "$WORK/log-030.jsonl" 2>&1)"
sed '4s/"ok":true}/"ok":true,"job":"j9"}/' "$WORK/log-030.jsonl" > "$WORK/log-030-job.jsonl"
if log_waits_for backup j1 forget '' forget example.test d2 < "$WORK/log-030-job.jsonl" > /dev/null 2>&1; then fail "log_waits_for took a job's forget result for the 0.3.0 forget's"; fi
pass "log_waits_for passes a run that waited for the repository and went on after the holder's result, and fails without the wait note (or one of another run or destination), on a wait or result before the holder's result, a failed result, no holder result, a place note, or a job's result taken for the 0.3.0 run's"


# 8. The screens the slice 2 fix pass and slice 3 changed (FIX_PL,
# fix_check), on fixture pages shaped as the packages draw them: release
# 2 (relical-0.4.0-S2-L1-*) and release 3 (relical-0.4.0-S2-L2-*), and
# the fix pass and release 4 (slice 3, SCREENS-3.md): each check fails on
# the earlier page, naming the fault, and passes on the later one.
# fix <check> <file> [<arg>]: the faults FIX_PL prints.
fix() { perl -e "$FIX_PL" "$1" "$2" "${3:-}"; }
# fix_fails <check> <file> <reason> [<arg>]: the page fails, naming the reason.
fix_fails() {
    local out
    out=$(fix "$1" "$2" "${4:-}")
    [ -n "$out" ] || fail "the check $1 passed $(basename "$2")"
    grep -qF -- "$3" <<<"$out" || fail "the check $1 failed $(basename "$2") but not for '$3': $out"
}
# fix_passes <check> <file> [<arg>]: the page passes.
fix_passes() {
    local out
    out=$(fix "$1" "$2" "${3:-}")
    [ -z "$out" ] || fail "the check $1 failed $(basename "$2"): $out"
}
# tabs <title>...: the tab bar renderTabs draws (lab fact 4), the first
# tab active.
tabs() {
    local t items= cls=active
    for t in "$@"; do
        items+="{\"href\":\"\\/modules\\/relical\\/index.php\\/x\",\"containerCls\":\"$cls\",\"title\":\"$t\"},"
        cls=
    done
    printf '<div id="pm-bar-0a1b" class="tabs"></div><script type="text/javascript">Jsw.onReady(function () { new Jsw.bar.Tabs({"id":"pm-bar-0a1b","items":[%s]}); });</script>' "${items%,}"
}
SIX='Overview Destinations Jobs Recovery Settings Log'
# shellcheck disable=SC2086
{ tabs $SIX; printf '<p id="relical-not-available">Not available yet in this version.</p>'; } | page "$WORK/fix-tab-r4.html"
{ tabs Overview Destinations Jobs; printf '<p>Add a destination, then a job.</p>'; } | page "$WORK/fix-tab-r3.html"
{ tabs Overview Jobs Destinations; printf '<p>Relical is installed. Add a destination, then a job.</p>'; } | page "$WORK/fix-tab-r2.html"
printf '<p>Add a destination, then a job.</p>' | page "$WORK/fix-notabs.html"
fix_passes tabs "$WORK/fix-tab-r4.html"
fix_fails tabs "$WORK/fix-tab-r3.html" 'the tabs read "Overview, Destinations, Jobs", not "Overview, Destinations, Jobs, Recovery, Settings, Log"'
fix_fails tabs "$WORK/fix-tab-r2.html" 'the tabs read "Overview, Jobs, Destinations", not "Overview, Destinations, Jobs, Recovery, Settings, Log"'
# shellcheck disable=SC2086
{ tabs Overview Destinations Jobs Settings Recovery Log; } | page "$WORK/fix-tab-order.html"
fix_fails tabs "$WORK/fix-tab-order.html" 'the tabs read "Overview, Destinations, Jobs, Settings, Recovery, Log"'
fix_fails tabs "$WORK/fix-notabs.html" 'no tab bar'
fix_fails tabs "$WORK/bare.html" 'no extension content'
pass "the tabs check passes Overview, Destinations, Jobs, Recovery, Settings, Log and fails release 3's three tabs, release 2's Overview, Jobs, Destinations, the six in another order and a page without a tab bar"

# setup <state> [<line 1> [<line 2>]]: Overview's set-up block as release 4
# draws it (views/scripts/index/index.phtml, Overview::setupSteps): state
# none, dest or both; a line is the grey line under a done step.
setup() {
    local s1 s2 b1 b2 p1 p2
    case $1 in
        none) b1='btn action' p1='relical-pill-off">Not done' p2='relical-pill-off">Not done'
            b2='<span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-step-add-job">Add a job</span> <span class="relical-not-available">Add a destination first</span></span>' ;;
        dest) b1='relical-button' p1='relical-pill-ok">Done' p2='relical-pill-off">Not done' s1="<div class=\"relical-muted\" id=\"relical-step-destinations-done\">$2</div>"
            b2='<a href="/modules/relical/index.php/jobs/add" class="btn action" id="relical-step-add-job">Add a job</a>' ;;
        both) b1='relical-button' p1='relical-pill-ok">Done' p2='relical-pill-ok">Done' s1="<div class=\"relical-muted\" id=\"relical-step-destinations-done\">$2</div>" s2="<div class=\"relical-muted\" id=\"relical-step-jobs-done\">$3</div>"
            b2='<a href="/modules/relical/index.php/jobs/add" class="relical-button" id="relical-step-add-job">Add a job</a>' ;;
    esac
    cat <<EOH
<div id="relical-setup">
<h3>Set up backups in three steps</h3>
<div class="relical-step" id="relical-step-destinations">
    <span class="relical-step-number">1</span>
    <div class="relical-step-main">
        <div class="relical-step-name">Destinations</div>
        <div class="relical-step-text">Where backups are stored: another server, a storage service or a disk you mounted.</div>
        ${s1:-}
    </div>
    <div class="relical-step-action"><a href="/modules/relical/index.php/index/destination-add" class="$b1" id="relical-step-add-destination">Add a destination</a></div>
    <div class="relical-step-state"><span class="relical-pill $p1</span></div>
</div>
<div class="relical-step" id="relical-step-jobs">
    <span class="relical-step-number">2</span>
    <div class="relical-step-main">
        <div class="relical-step-name">Jobs</div>
        <div class="relical-step-text">What is backed up and when. A new job opens with the usual settings: every subscription, every night, with one backup a day kept for 14 days, one a week for 8 weeks and one a month for 12 months.</div>
        ${s2:-}
    </div>
    <div class="relical-step-action">$b2</div>
    <div class="relical-step-state"><span class="relical-pill $p2</span></div>
</div>
<div class="relical-step" id="relical-step-recovery">
    <span class="relical-step-number">3</span>
    <div class="relical-step-main">
        <div class="relical-step-name">Recovery</div>
        <div class="relical-step-text">A key you keep off this server, so that a lost server can be rebuilt on a new one.</div>
    </div>
    <div class="relical-step-action"><span class="relical-button" aria-disabled="true" id="relical-step-recovery-button">Set up recovery</span></div>
    <div class="relical-step-state"><span class="relical-pill relical-pill-off">Not available yet</span></div>
</div>
<hr class="relical-rule">
<p id="relical-recover-lost">Is this a new server that replaces a lost one? <span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-recover-lost-button">Recover a lost server</span> <span class="relical-not-available">Not available yet</span></span></p>
</div>
EOH
}
R3_NOTHING='<p>Add a destination, then a job.</p>
<ol class="relical-steps">
    <li><a href="/modules/relical/index.php/index/destination-add">Add destination</a></li>
    <li><a href="/modules/relical/index.php/jobs/add">Add job</a></li>
</ol>'
SETTINGS_LINK='<p class="relical-section"><a href="/modules/relical/index.php/index/settings">0.3.0 settings, status and email archiving</a></p>'
# shellcheck disable=SC2086
{ tabs $SIX; setup none; printf '%s' "$SETTINGS_LINK"; } | page "$WORK/fix-overview.html"
# shellcheck disable=SC2086
{ tabs $SIX; setup dest 'Lab SFTP, test OK 16 Nov 2026 07:34'; printf '%s' "$SETTINGS_LINK"; } | page "$WORK/fix-overview-dest.html"
# shellcheck disable=SC2086
{ tabs $SIX; setup both 'Lab SFTP, test OK 16 Nov 2026 07:34' 'Website backup'; printf '<div class="relical-tiles"></div>%s' "$SETTINGS_LINK"; } | page "$WORK/fix-overview-both.html"
{ tabs Overview Destinations Jobs; printf '%s%s' "$R3_NOTHING" "$SETTINGS_LINK"; } | page "$WORK/fix-overview-r3.html"
{ tabs Overview Jobs Destinations; printf '<p>Relical is installed. Add a destination, then a job.</p>'; } | page "$WORK/fix-overview-r2.html"
fix_passes steps "$WORK/fix-overview.html" none
fix_passes steps "$WORK/fix-overview-dest.html" 'dest|Lab SFTP, test OK {time}'
fix_passes steps "$WORK/fix-overview-both.html" 'both|Lab SFTP, test OK {time}|Website backup'
out=$(fix steps "$WORK/fix-overview-r3.html" none)
for r in 'Overview says "Add a destination, then a job."' 'no set-up block (#relical-setup)'; do grep -qF -- "$r" <<<"$out" || fail "the steps check of release 3's Overview does not say '$r': $out"; done
fix_fails steps "$WORK/fix-overview-r2.html" 'Overview says "Relical is installed"' none
# Each state's page fails as another state, naming the step that differs.
fix_fails steps "$WORK/fix-overview.html" 'step relical-step-destinations shows the pill "Not done" (relical-pill-off), not "Done" (relical-pill-ok)' 'dest|Lab SFTP, test OK {time}'
fix_fails steps "$WORK/fix-overview-dest.html" 'step relical-step-jobs: Add a job is a link, not disabled' none
fix_fails steps "$WORK/fix-overview-dest.html" 'step relical-step-destinations: Add a destination is plain, not primary' none
fix_fails steps "$WORK/fix-overview-both.html" 'step relical-step-jobs: Add a job is plain, not primary' 'dest|Lab SFTP, test OK {time}'
fix_fails steps "$WORK/fix-overview-both.html" 'the grey line reads "Website backup", not "Daily backup"' 'both|Lab SFTP, test OK {time}|Daily backup'
fix_fails steps "$WORK/fix-overview-dest.html" 'the grey line reads "Lab SFTP, test OK 16 Nov 2026 07:34", not "Lab SFTP, test failed {time}"' 'dest|Lab SFTP, test failed {time}'
# One fault at a time in release 4's page: each is named.
bad_steps() { # bad_steps <sed script> <reason> [<state>]
    sed "$1" "$WORK/fix-overview.html" > "$WORK/fix-overview-bad.html"
    fix_fails steps "$WORK/fix-overview-bad.html" "$2" "${3:-none}"
}
bad_steps 's#<h3>Set up backups in three steps</h3>#<h3>Set up backups</h3>#' 'does not start with the heading "Set up backups in three steps"'
bad_steps 's#id="relical-step-recovery"#id="relical-step-keys"#' 'the step rows are "relical-step-destinations relical-step-jobs relical-step-keys"'
bad_steps 's#a disk you mounted\.#a disk outside this server.#' 'step relical-step-destinations reads "Where backups are stored: another server, a storage service or a disk outside this server."'
bad_steps 's#and one a month for 12 months\.#and backups kept for a year.#' 'step relical-step-jobs reads'
bad_steps 's#<span class="relical-not-available">Add a destination first</span>##' 'step relical-step-jobs has no disabled Add a job (#relical-step-add-job) with the grey "Add a destination first" after it'
bad_steps 's#<span class="relical-button" aria-disabled="true" id="relical-step-add-job">Add a job</span>#<a href="/modules/relical/index.php/jobs/add" id="relical-step-add-job">Add a job</a>#' 'step relical-step-jobs: Add a job is a link, not disabled'
bad_steps 's#relical-pill-off">Not available yet#relical-pill-off">Not set up#' 'step relical-step-recovery shows the pill "Not set up" (relical-pill-off), not "Not available yet" (relical-pill-off)'
bad_steps 's#<span class="relical-button" aria-disabled="true" id="relical-step-recovery-button">Set up recovery</span></div>#<span class="relical-button" id="relical-step-recovery-button">Set up recovery</span></div>#' 'step relical-step-recovery has no disabled Set up recovery (#relical-step-recovery-button) alone in its cell'
# Slice 3's grey note after step 3's button, which SCREENS-4 V11 removes.
bad_steps 's#id="relical-step-recovery-button">Set up recovery</span></div>#id="relical-step-recovery-button">Set up recovery</span> <span class="relical-not-available">Not available yet</span></div>#' 'step relical-step-recovery: Set up recovery has a grey note after it'
bad_steps 's#<span class="relical-step-number">2</span>#<span class="relical-step-number">3</span>#' 'step relical-step-jobs is numbered "3", not 2'
bad_steps 's#<div class="relical-step-name">Destinations</div>#<div class="relical-step-name">Storage</div>#' 'step relical-step-destinations is named "Storage", not "Destinations"'
bad_steps 's#<p id="relical-recover-lost">.*</p>##' 'no recover line (#relical-recover-lost)'
bad_steps 's#aria-disabled="true" id="relical-recover-lost-button"#id="relical-recover-lost-button"#' 'the recover line reads'
bad_steps 's#<hr class="relical-rule">##' 'no rule before the recover line'
# Slice 3's main button (relical-primary) is no longer read as primary: the step to take carries Plesk's own "btn action" (SCREENS-4 V3).
bad_steps 's#class="btn action" id="relical-step-add-destination"#class="relical-button relical-primary" id="relical-step-add-destination"#' 'step relical-step-destinations: Add a destination is plain, not primary'
bad_steps 's#class="btn action" id="relical-step-add-destination"#class="btn" id="relical-step-add-destination"#' 'step relical-step-destinations: Add a destination is plain, not primary'
bad_steps 's#index/destination-add" class#index/destinations" class#' 'step relical-step-destinations: Add a destination leads to "/modules/relical/index.php/index/destinations", not /modules/relical/index.php/index/destination-add'
if (fix steps "$WORK/fix-overview.html" dest) >/dev/null 2>&1; then fail "the steps check took the state 'dest' without its line"; fi
pass "the steps check passes release 4's set-up block with nothing set up, with a destination (step 1 Done with its grey line, Add a job primary) and with both (both Done, both buttons plain); it fails release 3's 'Add a destination, then a job.' list, release 2's 'Relical is installed', each state read as another, a grey line of another job or test, and one by one a changed heading, step id, number, name, text, button, link, pill, rule or recover line, and step 3's button with slice 3's grey note after it"

fix_passes installed "$WORK/fix-overview.html"
fix_fails installed "$WORK/fix-overview-r3.html" 'the page says "Add a destination, then a job."'
fix_fails installed "$WORK/fix-overview-r2.html" 'the page says "Relical is installed"'
# Plesk's own pages (the login link's landing page) carry no extension
# content; 'installed' reads them whole all the same.
printf '<html><body><p>End-User License Agreement</p></body></html>' > "$WORK/fix-plesk-page.html"
fix_passes installed "$WORK/fix-plesk-page.html"
printf '<html><body><p>Relical is installed.</p></body></html>' > "$WORK/fix-plesk-page-r2.html"
fix_fails installed "$WORK/fix-plesk-page-r2.html" 'the page says "Relical is installed"'
pass "'installed' fails any page that says 'Relical is installed' or 'Add a destination, then a job.' (releases 2 and 3), a Plesk page without extension content among them, and passes release 4's Overview and such a page that says neither"

# notyet: Recovery, Settings and Log as release 4 draws them (the tab bar,
# the zone line, the one line); release 3 has no such page (Plesk answers
# its own error page, without the extension's content).
NOTYET='<div class="relical-zone"><span>Server time: UTC</span></div>
<p id="relical-not-available">Not available yet in this version.</p>'
# shellcheck disable=SC2086
{ tabs $SIX; printf '<style>.relical-not-available { color: #888; }</style>%s' "$NOTYET"; } | page "$WORK/fix-notyet.html"
fix_passes notyet "$WORK/fix-notyet.html"
printf '<html><body><h1>Page not found</h1></body></html>' > "$WORK/fix-notyet-r3.html"
fix_fails notyet "$WORK/fix-notyet-r3.html" 'no extension content'
bad_notyet() { # bad_notyet <sed script> <reason>
    sed "$1" "$WORK/fix-notyet.html" > "$WORK/fix-notyet-bad.html"
    fix_fails notyet "$WORK/fix-notyet-bad.html" "$2"
}
bad_notyet 's#Not available yet in this version\.#Not available yet.#' '#relical-not-available reads "Not available yet.", not "Not available yet in this version."'
bad_notyet 's#<p id="relical-not-available">#<p id="relical-later">#' 'the page has 0 elements #relical-not-available, not one'
bad_notyet 's#</p>#</p><p><a href="/modules/relical/index.php/index/settings">0.3.0 settings</a></p>#' 'the page has a link'
bad_notyet 's#</p>#</p><button type="button">Set up</button>#' 'the page has a button'
bad_notyet 's#</p>#</p><input type="submit" value="Save">#' 'the page has a button'
bad_notyet 's#</p>#</p><form method="post"></form>#' 'the page has a form'
bad_notyet 's#</p>#</p><p id="relical-not-available">Not available yet in this version.</p>#' 'the page has 2 elements #relical-not-available, not one'
pass "the notyet check passes release 4's Recovery, Settings and Log page (its tab bar script and style are not read) and fails release 3's missing page, other words, no or two such lines, and a link, a button, a submit input or a form"

DEST_FORM='<div class="form-row"><label for="dest_name">Name</label><input type="text" name="dest_name" id="dest_name" value=""></div><div class="form-row"><label for="dest_host">Host</label><div class="field-value"><input type="text" name="dest_host" id="dest_host" value=""></div></div>'
R2_PRESET='<div class="form-row"><label for="dest_preset">Preset</label><select name="dest_preset" id="dest_preset"><option value="none" selected="selected">None</option><option value="hetzner">Hetzner Storage Box</option></select></div>'
R3_CFG='{&quot;mode&quot;:&quot;add&quot;,&quot;names&quot;:{&quot;host&quot;:&quot;dest_host&quot;},&quot;order&quot;:[&quot;dest_name&quot;,&quot;dest_host&quot;,&quot;#relical-dest-owner&quot;],&quot;hostKey&quot;:{&quot;box&quot;:&quot;relical-dest-host-key&quot;,&quot;field&quot;:&quot;dest_host&quot;}}'
R2_CFG='{&quot;mode&quot;:&quot;add&quot;,&quot;names&quot;:{&quot;host&quot;:&quot;dest_host&quot;},&quot;order&quot;:[&quot;dest_name&quot;,&quot;dest_preset&quot;,&quot;dest_host&quot;,&quot;#relical-dest-host-key&quot;,&quot;#relical-dest-owner&quot;],&quot;presets&quot;:{&quot;none&quot;:{&quot;port&quot;:22}}}'
R3_BOX='<div id="relical-dest-host-key">
        <button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>
        <span class="relical-result" id="relical-host-key" role="status"></span>
    </div>'
R2_BOX='<div class="relical-dest-rows" id="relical-dest-host-key">
        <div class="relical-row">
            <span class="relical-label">Host key</span>
            <div>
                <button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>
                <span class="relical-result" id="relical-host-key" role="status"></span>
            </div>
        </div>
    </div>'
{ plesk_form "$DEST_FORM"; printf '<div id="relical-dest" data-config="%s">%s<div class="relical-dest-rows" id="relical-dest-owner"></div></div>' "$R3_CFG" "$R3_BOX"; } | page "$WORK/fix-dest.html"
{ plesk_form "$R2_PRESET$DEST_FORM"; printf '<div id="relical-dest" data-config="%s">%s<div class="relical-dest-rows" id="relical-dest-owner"></div></div>' "$R2_CFG" "$R2_BOX"; } | page "$WORK/fix-dest-r2.html"
fix_passes preset "$WORK/fix-dest.html"
fix_fails preset "$WORK/fix-dest-r2.html" 'the page names "dest_preset"'
out=$(fix preset "$WORK/fix-dest-r2.html")
for w in dest_preset Preset presets Hetzner 'Storage Box'; do grep -qiF "the page names \"$w\"" <<<"$out" || fail "the preset check of release 2's page does not name $w: $out"; done
printf '<p>No preset here.</p>' | page "$WORK/fix-dest-word.html"
fix_fails preset "$WORK/fix-dest-word.html" 'the page names "preset"'
sed 's#</head>#<script>var preset = 1; /* Plesk: Storage Box */</script></head>#' "$WORK/fix-dest.html" > "$WORK/fix-dest-chrome.html"
fix_passes preset "$WORK/fix-dest-chrome.html"
pass "the preset check passes the fix pass's destination form and fails release 2's (dest_preset, Preset, presets, Hetzner, Storage Box each named) and a page that names a preset in its text; Plesk's own markup outside the extension's content is not read"

fix_passes hostkey "$WORK/fix-dest.html"
out=$(fix hostkey "$WORK/fix-dest-r2.html")
for r in 'is a row of its own (relical-dest-rows)' 'has a row or a label of its own' 'does not put the box into the Host row (hostKey)' 'orders the box as a row of its own'; do
    grep -qF -- "$r" <<<"$out" || fail "the hostkey check of release 2's page does not say '$r': $out"
done
{ plesk_form "$DEST_FORM"; printf '<div id="relical-dest" data-config="%s"><div id="relical-dest-host-key"><span class="relical-result" id="relical-host-key"></span></div></div>' "$R3_CFG"; } | page "$WORK/fix-dest-nobutton.html"
out=$(fix hostkey "$WORK/fix-dest-nobutton.html")
grep -qF 'has no button Check host key' <<<"$out" && grep -qF 'has no result line' <<<"$out" || fail "the hostkey check of a box without the button and the status line: $out"
{ plesk_form "$DEST_FORM"; printf '<div id="relical-dest" data-config="%s"></div>' "$R3_CFG"; } | page "$WORK/fix-dest-nobox.html"
fix_fails hostkey "$WORK/fix-dest-nobox.html" 'no box relical-dest-host-key'
{ plesk_form "$DEST_FORM"; printf '%s' "$R3_BOX"; } | page "$WORK/fix-dest-nocfg.html"
fix_fails hostkey "$WORK/fix-dest-nocfg.html" 'the page script has no data'
pass "the hostkey check passes the box with Check host key and its result line that the page script puts into the Host row, and fails release 2's row of its own (its class, its label, no hostKey, ordered as a row), a box without the button or the status line, no box, and a page without the script's data"

NOTHING='<p>No job backs up example.test yet, so there is nothing to restore here.</p>
<p><a href="/modules/relical/index.php/jobs/index">Jobs</a></p>'
printf '%s' "$NOTHING" | page "$WORK/fix-nothing.html"
fix_passes nothing "$WORK/fix-nothing.html" example.test
printf '<div class="relical-error">The restore points could not be read: open /etc/relical/config.json: no such file or directory</div><p>Backups run every night.</p>' | page "$WORK/fix-nothing-r2.html"
out=$(fix nothing "$WORK/fix-nothing-r2.html" example.test)
for r in 'does not read "No job backs up example.test yet' 'no link to the Jobs tab' 'says "every night"' 'says "config.json"'; do
    grep -qF -- "$r" <<<"$out" || fail "the nothing check of release 2's error page does not say '$r': $out"
done
fix_fails nothing "$WORK/fix-nothing.html" 'does not read "No job backs up other.example.test yet' other.example.test
printf '%s' "$NOTHING" | page "$WORK/fix-nothing-night.html"
sed -i 's#</body>#<p>Plesk backs up every night.</p></body>#' "$WORK/fix-nothing-night.html"
fix_fails nothing "$WORK/fix-nothing-night.html" 'says "every night"'
pass "the nothing check passes the plain Backups page with its Jobs link and fails release 2's core error, a page for another subscription, and 'every night' anywhere in the body"

# destform: Add a destination as release 4 draws it (Plesk's form with the
# Destination type select and Port, then the rows of our own markup and
# the page script's data) and as release 3 drew it (no select, the type,
# Authentication and Owner as plain rows).
R4_FORM='<div class="form-row" id="dest_name-form-row"><div class="field-name"><label for="dest_name">Name</label></div><div class="field-value"><input type="text" name="dest_name" id="dest_name" value=""></div></div>
<div class="form-row" id="dest_type-form-row"><div class="field-name"><label for="dest_type">Destination type</label></div><div class="field-value"><select name="dest_type" id="dest_type">
    <option value="sftp" selected="selected">SFTP server</option>
    <option value="folder">A folder on this server</option>
    <option value="s3" disabled="disabled">S3-compatible storage (not yet available)</option>
    <option value="other-cloud" disabled="disabled">Other cloud storage (not yet available)</option>
    <option value="rest" disabled="disabled">restic REST server (not yet available)</option>
    <option value="rclone" disabled="disabled">FTP and other services, through rclone (not yet available)</option>
</select></div></div>
<div class="form-row" id="dest_host-form-row"><div class="field-name"><label for="dest_host">Host</label></div><div class="field-value"><input type="text" name="dest_host" id="dest_host" value=""></div></div>
<div class="form-row" id="dest_port-form-row"><div class="field-name"><label for="dest_port">Port</label></div><div class="field-value"><input type="text" name="dest_port" id="dest_port" value="22"></div></div>'
R4_CFG='{&quot;mode&quot;:&quot;add&quot;,&quot;names&quot;:{&quot;host&quot;:&quot;dest_host&quot;,&quot;port&quot;:&quot;dest_port&quot;},&quot;order&quot;:[&quot;dest_name&quot;,&quot;dest_type&quot;,&quot;dest_host&quot;,&quot;dest_port&quot;],&quot;hostKey&quot;:{&quot;box&quot;:&quot;relical-dest-host-key&quot;,&quot;field&quot;:&quot;dest_host&quot;,&quot;port&quot;:&quot;dest_port&quot;},&quot;words&quot;:{&quot;trusts&quot;:&quot;Saving trusts this host key. If it changes later, backups stop until you check it again.&quot;}}'
R4_ROWS='<div class="relical-dest-rows" id="relical-dest-auth">
        <div class="relical-row"><span class="relical-label relical-label-live">Sign in with</span><div>
            <label class="relical-choice"><input type="radio" id="relical-dest-auth-key" checked> This server&#039;s key (recommended)</label>
            <label class="relical-choice relical-not-available"><input type="radio" id="relical-dest-auth-password" disabled> Password (not yet available)</label>
        </div></div>
    </div>
    <div id="relical-dest-host-key">
        <button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>
        <span class="relical-result relical-hint hint" id="relical-host-key" role="status"></span>
    </div>
    <button type="button" class="relical-link" id="relical-dest-more" aria-expanded="false" aria-controls="relical-dest-more-box"><span class="relical-more-arrow">›</span> More options: who it belongs to, use only to restore from</button>
    <div id="relical-dest-more-box">
        <div class="relical-dest-rows" id="relical-dest-owner">
            <div class="relical-row"><span class="relical-label relical-label-live">Belongs to</span><div>
                <label class="relical-choice"><input type="radio" id="relical-dest-owner-you" checked> You, the server administrator</label>
                <label class="relical-choice relical-not-available"><input type="radio" id="relical-dest-owner-customer" disabled> A customer (not yet available)</label>
                <span class="relical-hint hint">A customer&#039;s destination holds only that customer&#039;s subscriptions.</span>
            </div></div>
        </div>
        <div class="relical-dest-rows" id="relical-dest-restore-only-row">
            <div class="relical-row"><span class="relical-label">Use only to restore from</span><div>
                <label class="relical-choice relical-not-available"><input type="checkbox" id="relical-dest-restore-only" disabled> Never write to this destination (not yet available)</label>
                <span class="relical-hint hint">Used to read the backups of an old server. Jobs cannot choose it.</span>
            </div></div>
        </div>
    </div>'
R3_ROWS='<div class="relical-dest-rows" id="relical-dest-type">
        <div class="relical-row"><span class="relical-label">Destination type</span><span>SFTP</span></div>
    </div>
    <div class="relical-dest-rows" id="relical-dest-auth">
        <div class="relical-row"><span class="relical-label">Authentication</span><span>This server&#039;s key</span></div>
    </div>
    <div id="relical-dest-host-key">
        <button type="button" class="relical-button" id="relical-check-host-key">Check host key</button>
        <span class="relical-result" id="relical-host-key" role="status"></span>
    </div>
    <div class="relical-dest-rows" id="relical-dest-owner">
        <div class="relical-row"><span class="relical-label">Owner</span><span>Provider</span></div>
    </div>'
DEST_SCRIPT='<script type="text/javascript">(function () { var box = document.getElementById("relical-dest"); })();</script>'
{ plesk_form "$R4_FORM"; printf '<div id="relical-dest" data-config="%s">%s</div>%s' "$R4_CFG" "$R4_ROWS" "$DEST_SCRIPT"; } | page "$WORK/fix-destform.html"
{ plesk_form "$DEST_FORM"; printf '<div id="relical-dest" data-config="%s">%s</div>%s' "$R3_CFG" "$R3_ROWS" "$DEST_SCRIPT"; } | page "$WORK/fix-destform-r3.html"
fix_passes destform "$WORK/fix-destform.html"
fix_passes hostkey "$WORK/fix-destform.html"
fix_passes preset "$WORK/fix-destform.html"
out=$(fix destform "$WORK/fix-destform-r3.html")
for r in 'no Destination type select (dest_type)' 'no Port field (dest_port)' 'the page script does not put Port into the Host row' 'the row #relical-dest-auth is not labelled "Sign in with"' 'Sign in with offers ""' 'no button More options (#relical-dest-more)' 'no box More options (#relical-dest-more-box)'; do
    grep -qF -- "$r" <<<"$out" || fail "the destform check of release 3's Add destination does not say '$r': $out"
done
bad_destform() { # bad_destform <sed script> <reason>
    sed "$1" "$WORK/fix-destform.html" > "$WORK/fix-destform-bad.html"
    fix_fails destform "$WORK/fix-destform-bad.html" "$2"
}
bad_destform 's#<option value="s3" disabled="disabled">#<option value="s3">#' 'the Destination type options are "sftp=SFTP server; folder=A folder on this server; s3=S3-compatible storage (not yet available); other-cloud'
bad_destform 's#<option value="folder">A folder on this server</option>##' 'the Destination type options are "sftp=SFTP server; s3='
bad_destform 's#<option value="folder">#<option value="folder" disabled="disabled">#' 'folder=A folder on this server (disabled)'
bad_destform 's#Other cloud storage#Cloud storage#' 'other-cloud=Cloud storage (not yet available) (disabled)'
bad_destform 's#&quot;field&quot;:&quot;dest_host&quot;,&quot;port&quot;:&quot;dest_port&quot;#\&quot;field\&quot;:\&quot;dest_host\&quot;#' 'the page script does not put Port into the Host row'
bad_destform 's#name="dest_port"#name="dest_portx"#' 'no Port field (dest_port)'
bad_destform 's#id="relical-dest-auth-password" disabled#id="relical-dest-auth-password"#' 'Sign in with offers "This server'"'"'s key (recommended) (chosen); Password (not yet available)", not'
bad_destform 's#Password (not yet available)#Password#' 'Password (disabled)'
bad_destform 's#<span class="relical-label relical-label-live">Sign in with</span>#<span class="relical-label relical-label-live">Authentication</span>#' 'is not labelled "Sign in with"'
bad_destform 's#<span class="relical-label relical-label-live">Sign in with</span>#<span class="relical-label">Sign in with</span>#' 'is not labelled "Sign in with"'
bad_destform 's#<span class="relical-more-arrow">›</span> ##' 'More options reads "More options: who it belongs to, use only to restore from"'
bad_destform 's#aria-expanded="false"#aria-expanded="true"#' 'More options is not closed when the page opens'
bad_destform 's#id="relical-dest-owner-customer" disabled#id="relical-dest-owner-customer"#' 'Belongs to offers "You, the server administrator (chosen); A customer (not yet available)", not'
bad_destform 's#<span class="relical-label relical-label-live">Belongs to</span>#<span class="relical-label relical-label-live">Owner</span>#' 'is not labelled "Belongs to"'
bad_destform 's#<span class="relical-label relical-label-live">Belongs to</span>#<span class="relical-label">Belongs to</span>#' 'is not labelled "Belongs to"'
bad_destform 's#id="relical-dest-restore-only" disabled#id="relical-dest-restore-only"#' 'Use only to restore from offers "Never write to this destination (not yet available)", not'
bad_destform 's#<div id="relical-dest-more-box">#<div id="relical-dest-more-panel">#' 'no box More options (#relical-dest-more-box)'
pass "the destform check passes release 4's Add a destination (the type select's six options in order, the four last disabled; Port and Check host key into the Host row; Sign in with, its second radio disabled; More options closed, with Belongs to and Use only to restore from greyed) and fails release 3's page on each of them, and release 4's page with one of them changed"

# destlist and jobslist: the lists' columns as release 4 and release 3
# draw them (release 3: Owner on the Destinations list; Covers, Keep and
# Status on the Jobs list).
list() { # list <column>...: a relical-table with those columns and one row
    local h= c= t
    for t in "$@"; do h+="<th>$t</th>"; c+='<td>x</td>'; done
    printf '<table class="relical-table">\n    <thead>\n        <tr>%s</tr>\n    </thead>\n    <tbody><tr>%s</tr></tbody>\n</table>' "$h" "$c"
}
# shellcheck disable=SC2086
{ tabs $SIX; list Name 'Destination type' Where 'Last test'; } | page "$WORK/fix-destlist.html"
{ tabs Overview Destinations Jobs; list Name 'Destination type' Owner 'Last test'; } | page "$WORK/fix-destlist-r3.html"
# shellcheck disable=SC2086
{ tabs $SIX; list Name 'Backs up' Subscriptions Destination Runs Keeps 'Last run' 'Next run'; } | page "$WORK/fix-jobslist.html"
{ tabs Overview Destinations Jobs; list Name 'Backs up' Covers Destination Runs Keep 'Last run' Status; } | page "$WORK/fix-jobslist-r3.html"
fix_passes destlist "$WORK/fix-destlist.html"
out=$(fix destlist "$WORK/fix-destlist-r3.html")
grep -qF 'the columns are "Name, Destination type, Owner, Last test", not "Name, Destination type, Where, Last test"' <<<"$out" && grep -qF 'the list has an Owner column' <<<"$out" \
    || fail "the destlist check of release 3's list: $out"
fix_passes jobslist "$WORK/fix-jobslist.html"
fix_fails jobslist "$WORK/fix-jobslist-r3.html" 'the columns are "Name, Backs up, Covers, Destination, Runs, Keep, Last run, Status", not "Name, Backs up, Subscriptions, Destination, Runs, Keeps, Last run, Next run"'
fix_fails jobslist "$WORK/fix-destlist.html" 'the columns are "Name, Destination type, Where, Last test"'
# shellcheck disable=SC2086
{ tabs $SIX; printf '<p>No jobs yet.</p>'; } | page "$WORK/fix-nolist.html"
fix_fails destlist "$WORK/fix-nolist.html" 'no list (no table relical-table)'
fix_fails jobslist "$WORK/fix-nolist.html" 'no list (no table relical-table)'
# shellcheck disable=SC2086
{ tabs $SIX; list Name 'Backs up' Subscriptions Destination Runs Keeps 'Next run' 'Last run'; } | page "$WORK/fix-jobslist-order.html"
fix_fails jobslist "$WORK/fix-jobslist-order.html" 'the columns are "Name, Backs up, Subscriptions, Destination, Runs, Keeps, Next run, Last run"'
pass "the destlist and jobslist checks pass release 4's columns (Name, Destination type, Where, Last test; Name, Backs up, Subscriptions, Destination, Runs, Keeps, Last run, Next run) and fail release 3's (Owner; Covers, Keep, Status), the other list, columns out of order and a page without a list"

# nocover: release 4's words, and release 3's ("Covers", "For each
# covered subscription:", "does not cover"). Ids, names, classes, scripts
# and the keys of a page script's data are not words on the screen;
# "Recover a lost server" holds the letters but not the word.
NOCOVER_R4='<div id="relical-job" data-config="{&quot;names&quot;:{&quot;covers&quot;:&quot;job_covers&quot;},&quot;covers&quot;:{&quot;box&quot;:&quot;relical-job-covers-choice&quot;},&quot;words&quot;:{&quot;runs&quot;:&quot;This job never runs by itself.&quot;}}">
<div class="relical-row" id="relical-job-covers-server"><label for="job_covers-server">The whole server</label><input type="radio" name="job_covers" id="job_covers-server" value="server" checked></div>
<p id="relical-recover-lost">Is this a new server that replaces a lost one? <span class="relical-button" aria-disabled="true" id="relical-recover-lost-button">Recover a lost server</span></p>
<p>Subscriptions: The whole server (1). Discovery runs; recovered is not this word: recovered.</p></div>
<script>var covers = document.getElementById("relical-job-covers-choice"); // covered</script>
<style>#relical-job-covers-server { margin: 0; } /* covers */</style>'
printf '%s' "$NOCOVER_R4" | page "$WORK/fix-nocover.html"
fix_passes nocover "$WORK/fix-nocover.html"
printf '<table class="relical-table"><thead><tr><th>Name</th><th>Backs up</th><th>Covers</th></tr></thead></table><p>For each covered subscription:</p><p>job j1 does not cover example.test</p>' | page "$WORK/fix-nocover-r3.html"
out=$(fix nocover "$WORK/fix-nocover-r3.html")
for w in Covers covered cover; do grep -qF "the page shows the word \"$w\"" <<<"$out" || fail "the nocover check of release 3's words does not name '$w': $out"; done
bad_nocover() { # bad_nocover <sed script> <word>
    sed "$1" "$WORK/fix-nocover.html" > "$WORK/fix-nocover-bad.html"
    fix_fails nocover "$WORK/fix-nocover-bad.html" "the page shows the word \"$2\""
}
bad_nocover 's#<p>Subscriptions:#<p title="Covering every subscription">Subscriptions:#' Covering
bad_nocover 's#value="server" checked>#value="server" checked><input type="submit" value="Save covers">#' covers
bad_nocover 's#<label for="job_covers-server">#<label for="job_covers-server" aria-label="COVER">#' COVER
bad_nocover 's#This job never runs by itself\.#This job covers nothing.#' covers
bad_nocover 's#<option#<option#; s#The whole server</label>#The whole server</label><select><option label="covered">x</option></select>#' covered
pass "the nocover check passes release 4's words (with 'Recover' and 'recovered', and 'covers' in ids, names, keys, scripts and styles) and fails release 3's Covers, covered and cover, and the word in a title, a submit button, an aria-label, a label attribute or a sentence of a page script's data, in any case"

# screen_nocover: every page get kept since a mark, of the v2 routes and
# not as the customer, each file as last fetched, and every route named.
(
    : > "$WORK/pages.tsv"
    mkdir -p "$WORK/nc"
    touch -d '-1 min' "$WORK/nc/mark"
    cp "$WORK/fix-nocover.html" "$WORK/nc/a.html"
    cp "$WORK/fix-nocover-r3.html" "$WORK/nc/cust.html"
    cp "$WORK/fix-nocover-r3.html" "$WORK/nc/settings030.html"
    printf 'jobs/index\tadmin\t%s\nrestore/mail\tcust\t%s\nindex/settings\tadmin\t%s\n' "$WORK/nc/a.html" "$WORK/nc/cust.html" "$WORK/nc/settings030.html" > "$WORK/pages.tsv"
    screen_nocover "$WORK/nc/mark" jobs/index
    [ "$NOCOVER_N" = 1 ] || fail "screen_nocover read $NOCOVER_N pages, not the one of a v2 route as the administrator"
    if (screen_nocover "$WORK/nc/mark" jobs/index jobs/add) > "$WORK/nc/out.txt" 2>&1; then fail "screen_nocover passed with jobs/add never read"; fi
    grep -qF 'pages never read for the word cover: jobs/add' "$WORK/nc/out.txt" || fail "screen_nocover does not name the route never read: $(cat "$WORK/nc/out.txt")"
    printf 'jobs/add\tadmin\t%s\n' "$WORK/nc/cust.html" >> "$WORK/pages.tsv"
    if (screen_nocover "$WORK/nc/mark" jobs/index) > "$WORK/nc/out.txt" 2>&1; then fail "screen_nocover passed a page that shows covered"; fi
    grep -qF 'cust.html fails the check nocover: the page shows the word' "$WORK/nc/out.txt" || fail "screen_nocover does not name the page and the word: $(cat "$WORK/nc/out.txt")"
    printf 'jobs/edit\tadmin\t%s\n' "$WORK/nc/cust.html" >> "$WORK/pages.tsv"
    touch -d '-2 min' "$WORK/nc/cust.html"
    screen_nocover "$WORK/nc/mark" jobs/index
) || exit 1
pass "screen_nocover reads the pages of the v2 routes kept since its mark as the administrator (not the customer's, not index/settings, not a page older than the mark), fails naming a page that shows the word, and fails naming a route it never read"

if (fix_check tabs "$WORK/fix-overview-r2.html") > "$WORK/fix-check.txt" 2>&1; then fail "fix_check passed release 2's tabs"; fi
grep -qF 'fix-overview-r2.html fails the check tabs: the tabs read' "$WORK/fix-check.txt" || fail "fix_check does not name the page and the fault: $(cat "$WORK/fix-check.txt")"
(fix_check tabs "$WORK/fix-overview.html") || fail "fix_check failed a passing page"
pass "fix_check fails the run naming the page, the check and the fault, and passes a passing page"

# The screens slice 4 changed (FIX_PL: mainbtn, labels, hint, listdate,
# subs, parts, config, members, jobcells), on fixture pages shaped as the
# release 4 package (relical-0.4.0-S3-F4-85cdd8c) and release 5 (slice 4,
# SCREENS-4.md) draw them: each check fails on release 4's page, naming
# the fault, and passes on release 5's.
# s4 <name> <release 5 markup> <release 4 markup>: both pages, with the tabs.
s4() {
    # shellcheck disable=SC2086
    { tabs $SIX; printf '%s' "$2"; } | page "$WORK/s4-$1.html"
    # shellcheck disable=SC2086
    { tabs $SIX; printf '%s' "$3"; } | page "$WORK/s4-$1-r4.html"
}
# bad <check> <name> <sed script> <reason> [<arg>]: release 5's page with
# one fault, which the check names.
bad() {
    sed "$3" "$WORK/s4-$2.html" > "$WORK/s4-$2-bad.html"
    fix_fails "$1" "$WORK/s4-$2-bad.html" "$4" "${5:-}"
}

# mainbtn: the main buttons of V3a carry "btn action"; no relical-primary.
R5_DESTS='<div class="relical-toolbar"><a class="btn action" id="relical-add-destination" href="/modules/relical/index.php/index/destination-add">Add a destination</a></div>'
R5_JOBS='<div class="relical-toolbar"><a class="btn action" id="relical-add-job" href="/modules/relical/index.php/jobs/add">Add a job</a>
<form method="post" action="/modules/relical/index.php/jobs/run-all" id="relical-run-all-form" class="relical-run-now"><input type="hidden" name="forgery_protection_token" value="0123"><input type="hidden" name="return" value="jobs"><button type="submit" class="relical-button" id="relical-run-all">Run all jobs now</button></form></div>'
R5_RUNALL='<div class="relical-toolbar"><form method="post" action="/modules/relical/index.php/jobs/run-all" id="relical-run-all-form" class="relical-run-now"><input type="hidden" name="forgery_protection_token" value="0123"><input type="hidden" name="return" value="overview"><button type="submit" class="btn action" id="relical-run-all">Run all jobs now</button></form></div>'
s4 dests "$R5_DESTS" "${R5_DESTS/btn action/relical-button relical-primary}"
s4 jobs "$R5_JOBS" "${R5_JOBS/btn action/relical-button relical-primary}"
s4 overview "$(setup both 'Lab SFTP, test OK 16 Nov 2026 07:34' 'Daily backup')$R5_RUNALL" \
    "$(setup both 'Lab SFTP, test OK 16 Nov 2026 07:34' 'Daily backup' | sed 's/class="relical-button" id="relical-step-add/class="relical-button relical-primary" id="relical-step-add/')${R5_RUNALL/btn action/relical-button relical-primary}"
fix_passes mainbtn "$WORK/s4-dests.html" destinations
fix_passes mainbtn "$WORK/s4-jobs.html" jobs
fix_passes mainbtn "$WORK/s4-overview.html" overview
out=$(fix mainbtn "$WORK/s4-dests-r4.html" destinations)
for r in 'Add a destination (#relical-add-destination) does not carry Plesk'"'"'s classes "btn action" (its class is "relical-button relical-primary")' 'an element carries the class relical-primary (relical-add-destination)'; do
    grep -qF -- "$r" <<<"$out" || fail "the mainbtn check of release 4's Destinations does not say '$r': $out"
done
fix_fails mainbtn "$WORK/s4-jobs-r4.html" 'Add a job (#relical-add-job) does not carry Plesk'"'"'s classes "btn action"' jobs
out=$(fix mainbtn "$WORK/s4-overview-r4.html" overview)
for r in 'Run all jobs now (#relical-run-all) does not carry' 'relical-primary (relical-run-all)' 'relical-primary (relical-step-add-destination)'; do
    grep -qF -- "$r" <<<"$out" || fail "the mainbtn check of release 4's Overview does not say '$r': $out"
done
fix_fails mainbtn "$WORK/s4-jobs.html" 'no main button Add a destination (#relical-add-destination)' destinations
bad mainbtn jobs 's#>Add a job</a>#>New job</a>#' '#relical-add-job reads "New job", not "Add a job"' jobs
bad mainbtn jobs 's#class="btn action" id="relical-add-job"#class="btn" id="relical-add-job"#' 'does not carry Plesk' jobs
bad mainbtn jobs 's#class="relical-button" id="relical-run-all"#class="relical-button relical-primary" id="relical-run-all"#' 'carries the class relical-primary (relical-run-all)' jobs
if (fix mainbtn "$WORK/s4-jobs.html" recovery) >/dev/null 2>&1; then fail "the mainbtn check took the page 'recovery'"; fi
pass "the mainbtn check passes release 5's Add a destination, Add a job and Run all jobs now on Overview in Plesk's 'btn action' and fails release 4's relical-primary on each page (and on Overview's step), a page without the button, other words, a class without action, and relical-primary on any element"

# labels: the rows of V1a carry relical-label-live; the others stay grey.
lab() { # lab <class> <text>: a label of our own row
    printf '<div class="relical-row"><span class="%s">%s</span><div><span>x</span></div></div>' "$1" "$2"
}
L=relical-label LL='relical-label relical-label-live'
s4 destadd "$(lab "$LL" 'Sign in with')<div class=\"relical-row\"><label class=\"$LL\" for=\"relical-public-key\">This server&#039;s key</label><div></div></div>$(lab "$LL" Test)$(lab "$LL" 'Belongs to')$(lab "$L" 'Use only to restore from')" \
    "$(lab "$L" 'Sign in with')<div class=\"relical-row\"><label class=\"$L\" for=\"relical-public-key\">This server&#039;s key</label><div></div></div>$(lab "$L" Test)$(lab "$L" 'Belongs to')$(lab "$L" 'Use only to restore from')"
GREYED_MORE="$(lab 'relical-label relical-not-available' 'Warn me (not yet available)')$(lab 'relical-label relical-not-available' 'Customers (not yet available)')"
s4 jobadd-labels "$(lab "$LL" 'Subscriptions *')$(lab "$L" 'Backup type')$(lab "$LL" Keep)$(lab "$LL" 'Run this job')$(lab "$LL" 'Leave out')$GREYED_MORE" \
    "$(lab "$L" 'Subscriptions *')$(lab "$L" 'Backup type')$(lab "$L" Keep)$(lab "$L" 'Run this job')$(lab "$L" 'Leave out')$GREYED_MORE"
SAVED_TEXT="$(lab "$L" 'Back up')$(lab "$L" Subscriptions)$(lab "$L" Except)$(lab "$L" 'Backup type')$(lab "$L" Destination)$(lab "$L" Keep)"
s4 jobedit-labels "$SAVED_TEXT$(lab "$LL" 'Run this job')$(lab "$LL" 'Leave out')$GREYED_MORE" "$SAVED_TEXT$(lab "$L" 'Run this job')$(lab "$L" 'Leave out')$GREYED_MORE"
fix_passes labels "$WORK/s4-destadd.html" destadd
fix_passes labels "$WORK/s4-jobadd-labels.html" jobadd
fix_passes labels "$WORK/s4-jobedit-labels.html" jobedit
out=$(fix labels "$WORK/s4-destadd-r4.html" destadd)
for w in 'Sign in with' "This server's key" Test 'Belongs to'; do
    grep -qF "the label \"$w\" is grey (relical-label without relical-label-live)" <<<"$out" || fail "the labels check of release 4's Add a destination does not name '$w': $out"
done
out=$(fix labels "$WORK/s4-jobadd-labels-r4.html" jobadd)
for w in 'Subscriptions *' 'Run this job' Keep 'Leave out'; do grep -qF "the label \"$w\" is grey" <<<"$out" || fail "the labels check of release 4's Add a job does not name '$w': $out"; done
fix_fails labels "$WORK/s4-jobedit-labels-r4.html" 'the label "Run this job" is grey' jobedit
# A saved job without Website files shows no Leave out tick: its label stays grey.
sed 's#<span class="relical-label relical-label-live">Leave out</span>#<span class="relical-label">Leave out</span>#' "$WORK/s4-jobedit-labels.html" > "$WORK/s4-jobedit-nofiles.html"
fix_passes labels "$WORK/s4-jobedit-nofiles.html" jobedit-nofiles
fix_fails labels "$WORK/s4-jobedit-labels.html" 'the label "Leave out" carries relical-label-live, though its row has no control to use now' jobedit-nofiles
bad labels jobadd-labels 's#<span class="relical-label">Backup type</span>#<span class="relical-label relical-label-live">Backup type</span>#' 'the label "Backup type" carries relical-label-live' jobadd
bad labels jobadd-labels 's#relical-label relical-not-available">Warn me#relical-label relical-label-live">Warn me#' 'the label "Warn me (not yet available)" carries relical-label-live' jobadd
bad labels jobedit-labels 's#<span class="relical-label">Except</span>#<span class="relical-label relical-label-live">Except</span>#' 'the label "Except" carries relical-label-live' jobedit
bad labels destadd 's#>Test</span>#>Check</span>#' 'no label "Test" of our own markup' destadd
if (fix labels "$WORK/s4-destadd.html" destination) >/dev/null 2>&1; then fail "the labels check took the page 'destination'"; fi
pass "the labels check passes release 5's labels (Add a destination: Sign in with, This server's key, Test, Belongs to; Add a job: Subscriptions, Run this job, Keep, Leave out; a job's page: Run this job, and Leave out only with Website files) and fails release 4's grey labels, a text row or a greyed row of More options that carries relical-label-live, and a missing label"

# hint: every helper and result line of ours carries Plesk's hint.
HINT_R5='<span class="relical-hint hint">Every subscription. New ones are included as they are created.</span>
<span class="relical-hint hint" id="relical-runs-zone">Time zone: UTC, the server&#039;s.</span>
<span class="relical-hint hint" id="relical-next-runs" aria-live="polite">Next runs: today 01:00</span>
<div><span class="relical-hint hint" id="relical-keep-help">Days, weeks, months and years without a backup are not counted.</span></div>
<span class="relical-hint hint" id="relical-keep-result" aria-live="polite">After a year of daily runs this keeps 30 backups.</span>
<span class="relical-result relical-hint hint" id="relical-test-result" role="status"></span>
<span id="job_sources-hint" class="hint">MySQL and MariaDB databases on this server.</span>'
s4 hint "$HINT_R5" "$(sed 's/relical-hint hint/relical-hint/g' <<<"$HINT_R5")"
fix_passes hint "$WORK/s4-hint.html"
out=$(fix hint "$WORK/s4-hint-r4.html")
for r in 'without Plesk'"'"'s hint: "Every subscription. New ones are included' '#relical-runs-zone' '#relical-next-runs' 'the line #relical-keep-result does not carry both relical-hint and hint' '#relical-test-result'; do
    grep -qF -- "$r" <<<"$out" || fail "the hint check of release 4's lines does not say '$r': $out"
done
bad hint hint 's#class="relical-hint hint" id="relical-next-runs"#class="hint" id="relical-next-runs"#' 'the line #relical-next-runs does not carry both relical-hint and hint'
bad hint hint 's#class="relical-hint hint">Every#class="relical-hint relical-muted">Every#' 'a helper line carries relical-hint without Plesk'
pass "the hint check passes release 5's helper and result lines (relical-hint with Plesk's hint; Plesk's own hint alone) and fails release 4's relical-hint without hint, naming each line, and a result line with hint but not relical-hint"

# listdate: list times in Last run, Last test, Last backup and the tile.
Y=$(date -u +%Y)
cells() { # cells <column> <time>...: a relical-table with Name and <column>, one row per time
    local r= t n=0
    for t in "${@:2}"; do n=$((n + 1)); r+="<tr><td>row $n</td><td><span class=\"relical-nowrap\"><span class=\"relical-pill relical-pill-ok\">OK</span> $t</span></td></tr>"; done
    printf '<table class="relical-table">\n    <thead>\n        <tr><th>Name</th><th>%s</th></tr>\n    </thead>\n    <tbody>%s</tbody>\n</table>' "$1" "$r"
}
s4 dates-jobs "$(cells 'Last run' 'today 14:40' 'Fri 13 Nov 14:40' "Fri 1 Jan $((Y + 1)) 14:40")" "$(cells 'Last run' "16 Nov $Y 14:40" "13 Nov $Y 14:40")"
s4 dates-dests "$(cells 'Last test' 'today 07:34')" "$(cells 'Last test' "16 Nov $Y 07:34")"
TILE='<div class="relical-tile-note">1 off · last run <span title="16 Nov '$Y' 14:00">%s</span></div>'
# shellcheck disable=SC2059
s4 dates-overview "$(printf "$TILE" 'Mon 16 Nov 14:00')$(cells 'Last backup' 'Mon 16 Nov 14:00')" "$(printf "$TILE" "16 Nov $Y 14:00")$(cells 'Last backup' "16 Nov $Y 14:00")"
fix_passes listdate "$WORK/s4-dates-jobs.html" jobs
fix_passes listdate "$WORK/s4-dates-dests.html" destinations
fix_passes listdate "$WORK/s4-dates-overview.html" overview
out=$(fix listdate "$WORK/s4-dates-jobs-r4.html" jobs)
for r in "Last run of row 1 reads \"16 Nov $Y 14:40\" in the fact form" "Last run of row 2 reads \"13 Nov $Y 14:40\""; do grep -qF -- "$r" <<<"$out" || fail "the listdate check of release 4's Jobs list does not say '$r': $out"; done
fix_fails listdate "$WORK/s4-dates-dests-r4.html" "Last test of row 1 reads \"16 Nov $Y 07:34\" in the fact form" destinations
out=$(fix listdate "$WORK/s4-dates-overview-r4.html" overview)
for r in "the Jobs tile reads \"16 Nov $Y 14:00\" in the fact form" "Last backup of row 1 reads \"16 Nov $Y 14:00\" in the fact form"; do grep -qF -- "$r" <<<"$out" || fail "the listdate check of release 4's Overview does not say '$r': $out"; done
bad listdate dates-jobs "s#Fri 13 Nov 14:40#Fri 13 Nov $Y 14:40#" "Last run of row 2 reads \"Fri 13 Nov $Y 14:40\": a date of this year with its year" jobs
fix_fails listdate "$WORK/s4-dates-dests.html" 'no list with the column Last run' jobs
pass "the listdate check passes release 5's list times ('today 14:40', 'Fri 13 Nov 14:40', another year's date with its year) in the Jobs list's Last run, the Destinations list's Last test, Overview's Last backup and the Jobs tile (its title keeps the fact form), and fails release 4's fact form in each, this year's date with its year, and a page without the column"

# subs: Add a job's Subscriptions row with every choice live.
radio() { # radio <name> <value> <words> [checked|disabled]...: a Plesk radio as pm_Form draws it
    local a=
    case " ${*:4} " in *' checked '*) a+=' checked="checked"' ;; esac
    case " ${*:4} " in *' disabled '*) a+=' disabled="disabled"' ;; esac
    printf '<div class="indent-box">\n<input type="radio"\n value="%s"\n id="%s-%s"\n class="radio"\n name="%s"%s />\n<div class="indent-box-content">\n<label for="%s-%s">\n %s </label>\n</div>\n</div>\n' "$2" "$1" "$2" "$1" "$a" "$1" "$2" "$3"
}
count_line() { # count_line <kind id part> [<count>]
    local c=relical-job-count s=relical-job-show-them l=relical-job-count-line
    [ "$1" = server ] || { c=$c-$1 s=$s-$1 l=$l-$1; }
    printf '<span class="relical-count-line relical-hint hint" id="%s"><span class="relical-count" id="%s">%s</span><span class="relical-count-sep" hidden> · </span><button type="button" class="relical-show-them" id="%s" aria-expanded="false" aria-controls="relical-job-list-%s" hidden>Show them</button></span>' "$l" "$c" "${2:-}" "$s" "$1"
}
picker() { # picker <picker> <placeholder>
    printf '<div class="relical-picker" id="relical-job-picker-%s"><input type="text" class="relical-picker-search" id="relical-job-search-%s" placeholder="%s" aria-label="%s" autocomplete="off"><div class="relical-picker-matches" id="relical-job-matches-%s" aria-live="polite"></div><div class="relical-chips" id="relical-job-chips-%s"></div></div>' "$1" "$1" "$2" "$2" "$1" "$1"
}
choose() { # choose <kind> <words> <placeholder>
    printf '<span class="relical-radio-line" id="relical-job-line-%s"><button type="button" class="relical-button" id="relical-job-choose-%s" aria-expanded="false" aria-controls="relical-job-picker-%s">%s</button>%s</span><div class="relical-sub-option" id="relical-job-covers-%s">%s<span class="relical-hint hint" id="relical-job-help-%s" hidden></span></div>' "$1" "$1" "$1" "$2" "$(count_line "$1")" "$1" "$(picker "$1" "$3")" "$1"
}
COVERS_R5="<div class=\"form-row\" id=\"job_covers-form-row\"><div class=\"field-name\"><label for=\"job_covers\"></label></div><div class=\"field-value\"><div class=\"text-value\">$(radio job_covers server 'The whole server' checked)$(radio job_covers switched_on 'Subscriptions that have Relical switched on')$(radio job_covers plans 'Subscriptions on these service plans')$(radio job_covers clients 'Subscriptions of these customers or resellers')$(radio job_covers subscriptions 'Only these subscriptions')</div></div></div>"
HIDDEN_R5='<input type="hidden" name="job_covers_plans" value="" id="job_covers_plans"><input type="hidden" name="job_covers_clients" value="" id="job_covers_clients"><input type="hidden" name="job_covers_subscriptions" value="" id="job_covers_subscriptions"><input type="hidden" name="job_except" value="" id="job_except">'
ROW_R5="<div class=\"relical-dest-rows relical-job-plain\" id=\"relical-job-subscriptions\" data-config=\"{}\"><div class=\"relical-row\"><span class=\"relical-label relical-label-live\">Subscriptions *</span><div><div id=\"relical-job-covers-choice\"></div>$(count_line server '1 subscription')<div class=\"relical-sub-option\" id=\"relical-job-covers-server\"><span class=\"relical-hint hint\" id=\"relical-job-help-server\">Every subscription. New ones are included as they are created.</span></div>$(count_line switched-on)<div class=\"relical-sub-option\" id=\"relical-job-covers-switched-on\"><span class=\"relical-hint hint\">Switched on by their service plan or an add-on plan, for example from your billing system.</span></div>$(choose plans 'Choose service plans' 'Search service plans')$(choose clients Choose 'Search customers and resellers')$(choose subscriptions 'Choose subscriptions' 'Search subscriptions')<div id=\"relical-job-except\"><span class=\"relical-except-word\">Except</span> <button type=\"button\" class=\"relical-button\" id=\"relical-job-except-button\" aria-expanded=\"false\" aria-controls=\"relical-job-picker-except\">Choose subscriptions</button><span class=\"relical-count-line relical-hint hint\" id=\"relical-job-except-count-line\"><span class=\"relical-count\" id=\"relical-job-except-count\"></span></span> <span class=\"relical-hint hint\" id=\"relical-job-except-help\">Left out of this job although the choice above includes them.</span>$(picker except 'Search subscriptions')</div></div></div></div>"
COVERS_R4="<div class=\"form-row\" id=\"job_covers-form-row\"><div class=\"field-name\"><label for=\"job_covers\"></label></div><div class=\"field-value\"><div class=\"text-value\">$(radio job_covers server 'The whole server' checked)$(radio job_covers switched_on 'Subscriptions that have Relical switched on (not yet available)' disabled)$(radio job_covers plans 'Subscriptions on these service plans (not yet available)' disabled)$(radio job_covers clients 'Subscriptions of these customers or resellers (not yet available)' disabled)$(radio job_covers subscriptions 'Only these subscriptions (not yet available)' disabled)</div></div></div>"
ROW_R4='<div class="relical-dest-rows relical-job-plain" id="relical-job-subscriptions"><div class="relical-row"><span class="relical-label">Subscriptions *</span><div><div id="relical-job-covers-choice"></div><div class="relical-sub-option" id="relical-job-covers-server"><span class="relical-count" id="relical-job-count">1 subscription</span> <span class="relical-button" aria-disabled="true" id="relical-job-show-them">Show them (not yet available)</span> <span class="relical-hint">Every subscription. New ones are included as they are created.</span></div><div class="relical-sub-option" id="relical-job-covers-switched-on"><span class="relical-hint">Switched on by their service plan or an add-on plan, for example from your billing system.</span></div><div class="relical-sub-option" id="relical-job-covers-plans"><span class="relical-button" aria-disabled="true" id="relical-job-choose-plans">Choose service plans</span></div><div class="relical-sub-option" id="relical-job-covers-clients"><span class="relical-button" aria-disabled="true" id="relical-job-choose-clients">Choose</span></div><div class="relical-sub-option" id="relical-job-covers-subscriptions"><span class="relical-button" aria-disabled="true" id="relical-job-choose-subscriptions">Choose subscriptions</span></div><div id="relical-job-except"><span class="relical-not-available">Except</span> <span class="relical-button" aria-disabled="true" id="relical-job-except-button">Choose subscriptions</span><span class="relical-not-available"> (not yet available)</span> <span class="relical-hint">Left out of this job although the choice above includes them.</span></div></div></div></div>'
s4 subs "$(plesk_form "$COVERS_R5$HIDDEN_R5")$ROW_R5" "$(plesk_form "$COVERS_R4")$ROW_R4"
fix_passes subs "$WORK/s4-subs.html"
out=$(fix subs "$WORK/s4-subs-r4.html")
for r in 'Subscriptions offers "server=The whole server (chosen); switched_on=Subscriptions that have Relical switched on (not yet available) (disabled);' \
    'the Subscriptions row says "(not yet available)"' 'the Subscriptions row has a greyed control' 'no #relical-job-count-switched-on in the Subscriptions row' 'no #relical-job-picker-except' \
    'no button "Choose service plans" (#relical-job-choose-plans)' 'no button "Choose subscriptions" (#relical-job-except-button)' 'no hidden element job_covers_plans of the form' 'no hidden element job_except of the form'; do
    grep -qF -- "$r" <<<"$out" || fail "the subs check of release 4's Add a job does not say '$r': $out"
done
bad subs subs 's#value="switched_on"#value="switched_on" disabled="disabled"#' 'switched_on=Subscriptions that have Relical switched on (disabled)'
bad subs subs 's# checked="checked"##' 'server=The whole server; switched_on'
bad subs subs 's#<button type="button" class="relical-button" id="relical-job-choose-clients"#<button type="submit" class="relical-button" id="relical-job-choose-clients"#' '#relical-job-choose-clients is not type="button"'
bad subs subs 's#id="relical-job-except-button" aria-expanded#id="relical-job-except-button" aria-disabled="true" aria-expanded#' '#relical-job-except-button is greyed'
bad subs subs 's#<input type="hidden" name="job_except" value="" id="job_except">##' 'no hidden element job_except of the form'
bad subs subs 's#Left out of this job although#Not in this job although#' 'the Except line reads'
bad subs subs 's#id="relical-job-count-plans"#id="relical-job-count-plan"#' 'no #relical-job-count-plans in the Subscriptions row'
pass "the subs check passes release 5's Subscriptions row (the five choices live in order, The whole server chosen; every count, Show them and picker id of 3a; the three Choose buttons and Except's live, type=button; the Except line; the four hidden elements of 3c) and fails release 4's greyed choices with '(not yet available)', its greyed buttons and Except, and release 5's page with one of them changed"

# parts: Back up's four ticks live and ticked on a blank job.
tick() { # tick <value> <words> [checked] [disabled]
    local a=
    case " ${*:3} " in *' checked '*) a+=' checked="checked"' ;; esac
    case " ${*:3} " in *' disabled '*) a+=' disabled="disabled"' ;; esac
    printf '<label><input type="checkbox" name="job_sources[]" id="job_sources-%s" value="%s"%s> %s</label>' "$1" "$1" "$a" "$2"
}
BACKUP_RADIOS="<div class=\"form-row\" id=\"job_back_up-form-row\"><div class=\"field-name\"><label for=\"job_back_up\">Back up <span class=\"required\">*</span></label></div><div class=\"field-value\"><div class=\"text-value\">$(radio job_back_up whole 'The whole subscription' checked)$(radio job_back_up parts 'Only these parts:')</div></div></div>"
TICKS_R5="<div id='job_sources-form-row' class='form-row'><div class='field-value'><div class='text-value'><div class='checkbox-group'>$(tick panel-config 'Plesk configuration' checked)$(tick mail Mail checked)$(tick files 'Website files' checked)$(tick db Databases checked)</div></div></div></div>"
TICKS_R4="<div id='job_sources-form-row' class='form-row'><div class='field-value'><div class='text-value'><div class='checkbox-group'>$(tick panel-config 'Plesk configuration (not yet available)' disabled)$(tick mail Mail checked)$(tick files 'Website files' checked)$(tick db Databases checked)</div></div></div></div>"
WHOLE_R5='<div class="relical-sub-option" id="relical-job-whole"><span class="relical-hint hint">Website files, databases, mail and Plesk configuration of each subscription.</span></div>'
WHOLE_R4='<div class="relical-sub-option" id="relical-job-whole"><span class="relical-hint">Website files, databases, mail and Plesk configuration of each subscription.</span> <span class="relical-hint">Plesk configuration is not available yet; until it is, the job backs up the other three.</span></div>'
s4 parts "$(plesk_form "$BACKUP_RADIOS$TICKS_R5")$WHOLE_R5" "$(plesk_form "$BACKUP_RADIOS$TICKS_R4")$WHOLE_R4"
fix_passes parts "$WORK/s4-parts.html"
out=$(fix parts "$WORK/s4-parts-r4.html")
for r in 'Back up'"'"'s ticks are "panel-config=Plesk configuration (not yet available) (disabled); mail=Mail (ticked); files=Website files (ticked); db=Databases (ticked)"' 'the page says "Plesk configuration is not available yet"'; do
    grep -qF -- "$r" <<<"$out" || fail "the parts check of release 4's Add a job does not say '$r': $out"
done
bad parts parts 's#id="job_sources-db" value="db" checked="checked"#id="job_sources-db" value="db"#' 'db=Databases", not'
bad parts parts 's#id="job_sources-mail" value="mail" checked="checked"#id="job_sources-mail" value="mail" checked="checked" disabled="disabled"#' 'mail=Mail (ticked) (disabled)'
bad parts parts 's#value="whole"#value="whole-x"#' 'Back up does not open on "The whole subscription"'
pass "the parts check passes release 5's four ticks (Plesk configuration, Mail, Website files, Databases), live and ticked under The whole subscription, and fails release 4's greyed Plesk configuration with its line 'Plesk configuration is not available yet', a tick unticked or greyed, and Back up opening elsewhere"

# config: the administrator's restore page with a job that takes Plesk configuration.
SECTIONS='<h3 class="relical-section">Mail</h3><p>1 restore point, the latest from 2026-11-17 12:07.</p><a href="#">Restore mail</a>
<h3 class="relical-section">Website files</h3><p>1 restore point, the latest from 2026-11-17 12:07.</p>
<h3 class="relical-section">Databases</h3><p>1 restore point, the latest from 2026-11-17 12:07.</p>'
CONFIG_R5='<div id="relical-config">
<h3 class="relical-section">Plesk configuration</h3>
<p>
    2 restore points,
    the latest from 2026-11-17 12:08.
</p>
<form method="post" action="/modules/relical/index.php/restore/config?dom_id=1&amp;job=j1" id="relical-config-form">
    <input type="hidden" name="forgery_protection_token" value="0123">
    <div class="relical-config-row">
        <label class="relical-label" for="relical-config-backup">Restore point</label>
        <select id="relical-config-backup" name="snapshot">
            <option value="0a1b2c3d" selected>2026-11-17 12:08</option>
            <option value="4e5f6a7b">2026-11-16 01:04</option>
        </select>
    </div>
    <div class="relical-config-stack">
        <button type="submit" class="btn action" id="relical-config-save">Save as a file</button>
        <span class="relical-hint hint">Relical writes this subscription'"'"'s Plesk configuration from the chosen restore point into a file on this server. Nothing is applied: the live configuration stays as it is.</span>
    </div>
    <div class="relical-config-row">
        <span class="relical-greyed"><span class="relical-button" aria-disabled="true" id="relical-config-apply">Put it back in Plesk</span> <span class="relical-not-available">Not available yet</span></span>
    </div>
</form>
</div>'
s4 config "<p>These are the backups of the job <strong>Daily backup</strong>.</p>$CONFIG_R5$SECTIONS" "<p>These are the backups of the job <strong>Daily backup</strong>.</p>$SECTIONS"
fix_passes config "$WORK/s4-config.html"
fix_fails config "$WORK/s4-config-r4.html" 'no Plesk configuration section (#relical-config)'
# The section after Mail (as release 4 would have put a fourth section).
{ tabs Overview Destinations Jobs Recovery Settings Log; printf '%s%s' "$SECTIONS" "$CONFIG_R5"; } | page "$WORK/s4-config-late.html"
fix_fails config "$WORK/s4-config-late.html" 'the section Mail stands before Plesk configuration'
bad config config 's#<h3 class="relical-section">Plesk configuration</h3>#<h3 class="relical-section">Configuration</h3>#' 'does not start with the heading "Plesk configuration"'
bad config config 's#    2 restore points,#    3 restore points,#' 'the line counts 3 restore points, but the select offers 2'
bad config config 's#the latest from 2026-11-17 12:08\.#the latest from 17 Nov 2026 12:08.#' 'the line'"'"'s latest "17 Nov 2026 12:08" is not the first restore point "2026-11-17 12:08"'
bad config config 's#value="0a1b2c3d" selected#value="0a1b2c3d"#' 'does not open on the newest restore point'
bad config config 's#class="btn action" id="relical-config-save"#class="relical-button" id="relical-config-save"#' 'Save as a file does not carry Plesk'
bad config config 's#restore/config?dom_id#restore/index?dom_id#' 'the section'"'"'s form does not post to restore/config'
bad config config 's#<span class="relical-button" aria-disabled="true" id="relical-config-apply">#<span class="relical-button" id="relical-config-apply">#' 'Put it back in Plesk (#relical-config-apply) is not disabled'
bad config config 's#Nothing is applied: the live#Nothing is changed: the live#' 'the section has no helper'
bad config config 's#for="relical-config-backup">Restore point#for="relical-config-backup">Backup#' 'is not labelled "Restore point"'
pass "the config check passes release 5's Plesk configuration section (first, before Mail; its line, Restore point select newest first, Save as a file in 'btn action' posting to restore/config, the helper, Put it back in Plesk greyed with 'Not available yet') and fails release 4's page without it, the section after Mail, and release 5's with one part changed"

# members: a saved job's Except, its list of subscriptions and the line under Name.
FIXED_TAIL=' cannot be changed yet: a change there would leave earlier backups outside this job&#039;s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job&#039;s backups stay restorable.'
SAVED_SUBS='<div class="relical-dest-rows relical-job-plain" id="relical-job-saved-subscriptions"><div class="relical-row"><span class="relical-label">Subscriptions</span><div><span>The whole server</span><span class="relical-hint hint">1 subscription</span></div></div></div>'
SAVED_EXCEPT='<div class="relical-dest-rows relical-job-plain" id="relical-job-saved-except"><div class="relical-row"><span class="relical-label">Except</span><div><span>None</span></div></div></div>'
MEMBERS='<div id="relical-job-lists"><h3>Subscriptions in this job</h3><div id="relical-job-members"><div class="relical-list"><table class="relical-table"><thead><tr><th>Subscription</th><th>Last backup by this job</th><th></th></tr></thead><tbody><tr><td><span class="relical-nowrap">example.test</span></td><td>OK today 14:00</td><td><a href="/modules/relical/index.php/restore/index?dom_id=1&amp;job=j1">Restore</a></td></tr></tbody></table></div><p class="relical-muted">1 item total</p></div></div>'
s4 members "$SAVED_SUBS$SAVED_EXCEPT<p class=\"relical-muted\" id=\"relical-job-fixed\">Back up, Subscriptions, Except, Keep and Destination$FIXED_TAIL</p>$MEMBERS" \
    "$SAVED_SUBS<p class=\"relical-muted\" id=\"relical-job-fixed\">Back up, Subscriptions, Keep and Destination$FIXED_TAIL</p>"
fix_passes members "$WORK/s4-members.html" server
fix_passes members "$WORK/s4-members.html" switched_on
out=$(fix members "$WORK/s4-members-r4.html" server)
for r in 'no row Except (#relical-job-saved-except)' 'no box Subscriptions in this job (#relical-job-members)' 'the line under Name reads "Back up, Subscriptions, Keep and Destination cannot'; do
    grep -qF -- "$r" <<<"$out" || fail "the members check of release 4's job page does not say '$r': $out"
done
# Only these subscriptions: no Except row, the slice 3 line under Name.
sed "s#$SAVED_EXCEPT##; s#Subscriptions, Except, Keep#Subscriptions, Keep#" "$WORK/s4-members.html" > "$WORK/s4-members-only.html"
fix_passes members "$WORK/s4-members-only.html" subscriptions
fix_fails members "$WORK/s4-members.html" 'the page has a row Except, which Only these subscriptions does not use' subscriptions
fix_fails members "$WORK/s4-members-only.html" 'no row Except (#relical-job-saved-except)' plans
bad members members 's#<h3>Subscriptions in this job</h3>#<h3>Members</h3>#' 'has not the heading "Subscriptions in this job" before it' server
if (fix members "$WORK/s4-members.html" plan_item) >/dev/null 2>&1; then fail "the members check took the choice 'plan_item'"; fi
pass "the members check passes release 5's job page (Subscriptions and Except as text, 'Subscriptions in this job' with its box, the line under Name with Except; for Only these subscriptions no Except and the slice 3 line) and fails release 4's page without Except, without the list and with the slice 3 line, and each choice read as the other"

# jobcells: the Jobs list's Backs up and Subscriptions cells of 6a.
ROW_CELLS='<table id="relical-jobs-table" class="relical-table"><thead><tr><th>Name</th><th>Backs up</th><th>Subscriptions</th><th>Destination</th></tr></thead><tbody>
<tr><td class="relical-nowrap"><a href="/modules/relical/index.php/jobs/edit?id=j1">Daily backup</a></td><td>%s</td><td>%s</td><td class="relical-nowrap">Lab SFTP</td></tr>
<tr><td class="relical-nowrap"><a href="/modules/relical/index.php/jobs/edit?id=j2">Plan backup</a></td><td>Website files and databases</td><td>Service plan <span class="relical-nowrap">Default Domain (1)</span><br><span class="relical-muted">Except example.test</span></td><td>Lab SFTP</td></tr></tbody></table>'
# shellcheck disable=SC2059
s4 cells "$(printf "$ROW_CELLS" 'The whole subscription' 'The whole <span class="relical-nowrap">server (1)</span>')" \
    "$(printf "$ROW_CELLS" 'The whole subscription<br><span class="relical-muted">Plesk configuration is not available yet.</span>' 'The whole server (1)')"
fix_passes jobcells "$WORK/s4-cells.html" 'Daily backup|The whole subscription|The whole server (1)'
fix_passes jobcells "$WORK/s4-cells.html" 'Plan backup|Website files and databases|Service plan Default Domain (1) / Except example.test'
fix_fails jobcells "$WORK/s4-cells-r4.html" 'the Backs up of Daily backup reads "The whole subscription / Plesk configuration is not available yet.", not "The whole subscription"' 'Daily backup|The whole subscription|The whole server (1)'
fix_fails jobcells "$WORK/s4-cells.html" 'the Subscriptions of Daily backup reads "The whole server (1)", not "Relical switched on (1)"' 'Daily backup|The whole subscription|Relical switched on (1)'
fix_fails jobcells "$WORK/s4-cells.html" 'the Jobs list has no row Weekly backup' 'Weekly backup|The whole subscription|The whole server (1)'
fix_fails jobcells "$WORK/fix-nolist.html" 'no Jobs list with the columns Backs up and Subscriptions' 'Daily backup|x|y'
if (fix jobcells "$WORK/s4-cells.html" 'Daily backup') >/dev/null 2>&1; then fail "the jobcells check took an argument without its cells"; fi
pass "the jobcells check reads a row's Backs up and Subscriptions cells (a line break as ' / ', the grey Except line among them) and fails release 4's 'Plesk configuration is not available yet.' under The whole subscription, other words, a row that is not there and a page without the list"

# Plans, add-on plans and the switch (slice 4), and the inventory state
# set back an hour. px and xml_send are stood in for in a subshell, as
# for fact_try: each helper's exact command or packet is recorded and
# answered with Plesk's answers as a real Plesk gave them (Obsidian 18,
# 17 November 2026, cut to what the helpers read; the GUIDs made up).
L1=$WORK/l1
mkdir -p "$L1"
XH='<?xml version="1.0" encoding="UTF-8"?>
<packet version="1.6.9.1">'
GUID_A=6f1c2d3e-0000-4000-8000-0000000000a1
GUID_B=6f1c2d3e-0000-4000-8000-0000000000b2
ANS_GUID="$XH<service-plan-addon><get><result><status>ok</status><id>8</id><name>Backup</name><guid>$GUID_A</guid><external-id></external-id><owner-login>admin</owner-login><limits><limit><name>max_site</name><value>0</value></limit></limits><permissions><permission><name>ext_permission_relical_relical_restore</name><value>true</value></permission></permissions></result></get></service-plan-addon></packet>"
ANS_GUID_NONE="$XH<service-plan-addon><get><result><status>error</status><errcode>1013</errcode><errtext>There is no such a service plan</errtext><name>Backup</name></result></get></service-plan-addon></packet>"
ANS_GUID_TWO="$XH<service-plan-addon><get><result><status>ok</status><id>8</id><name>Backup</name><guid>$GUID_A</guid></result><result><status>ok</status><id>9</id><name>Backup</name><guid>$GUID_B</guid></result></get></service-plan-addon></packet>"
ANS_ATTACH_OK="$XH<webspace><add-subscription><result><status>ok</status><filter-id>example.test</filter-id><id>1</id></result></add-subscription></webspace></packet>"
ANS_ATTACH_ERR="$XH<webspace><add-subscription><result><status>error</status><errcode>1013</errcode><errtext>There is no such a service plan</errtext><filter-id>example.test</filter-id><id>1</id></result></add-subscription></webspace></packet>"
ANS_DETACH_OK="$XH<webspace><remove-subscription><result><status>ok</status><filter-id>example.test</filter-id><id>1</id></result></remove-subscription></webspace></packet>"
ANS_DETACH_ERR="$XH<webspace><remove-subscription><result><status>error</status><errcode>1013</errcode><errtext>There is no such a service plan</errtext><filter-id>example.test</filter-id><id>1</id></result></remove-subscription></webspace></packet>"
ANS_AUTH="$XH<system><status>error</status><errcode>1001</errcode><errtext>Authentication failed - wrong password.</errtext></system></packet>"
ANS_SUB_NONE="$XH<webspace><get><result><status>error</status><errcode>1013</errcode><errtext>domain does not exist</errtext><filter-id>nosuch.example.test</filter-id></result></get></webspace></packet>"
# ans_perm <relical_restore> <relical_backup>: a webspace get with the
# permissions data set; "" leaves the Relical permissions out.
ans_perm() {
    local p=
    [ -z "$1" ] || p="<permission><name>ext_permission_relical_relical_restore</name><value>$1</value></permission><permission><name>ext_permission_relical_relical_archive</name><value>true</value></permission><permission><name>ext_permission_relical_relical_backup</name><value>$2</value></permission>"
    printf '%s' "$XH<webspace><get><result><status>ok</status><filter-id>example.test</filter-id><id>1</id><data><permissions><permission><name>manage_sh_access</name><value>false</value></permission><permission><name>manage_dns</name><value>true</value></permission>$p</permissions></data></result></get></webspace></packet>"
}
# l1 <add-on plan answer> <other answer> <command...>: runs the command in
# a subshell with px and xml_send stood in. px records its snippet in
# $L1/px.txt (and fails with $PX_FAIL as Plesk's output when that is
# set); xml_send records each packet in $L1/sent.txt and answers a
# service-plan-addon packet with the first answer, any other with the
# second. Its output goes to $L1/out.txt and $L1/err.txt.
l1() {
    local g=$1 x=$2
    shift 2
    : > "$L1/px.txt"
    : > "$L1/sent.txt"
    (
        px() { printf '%s\n' "$1" >> "$L1/px.txt"; [ -z "${PX_FAIL:-}" ] || { printf '%s\n' "$PX_FAIL"; return 1; }; }
        xml_send() {
            local req
            req=$(cat)
            printf '%s\n' "$req" >> "$L1/sent.txt"
            case $req in *'<service-plan-addon>'*) printf '%s' "$g" ;; *) printf '%s' "$x" ;; esac
        }
        "$@"
    ) > "$L1/out.txt" 2> "$L1/err.txt"
}
# l1_sent <file> <line>...: the file holds exactly these lines.
l1_sent() {
    local f=$1
    shift
    [ "$(cat "$f")" = "$(printf '%s\n' "$@")" ] || fail "$(basename "$f") holds '$(cat "$f")', not '$(printf '%s\n' "$@")'"
}

l1 "" "" plan_permission plan 'Default Domain' relical_restore false || fail "plan_permission plan failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin service_plan -u 'Default Domain' -ext_permission_relical_relical_restore false"
[ ! -s "$L1/out.txt" ] && [ ! -s "$L1/sent.txt" ] || fail "plan_permission printed '$(cat "$L1/out.txt")' or used the XML API"
l1 "" "" plan_permission addon Backup relical_backup true || fail "plan_permission addon failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin service_plan_addon -u 'Backup' -ext_permission_relical_relical_backup true"
l1 "" "" plan_make 'Lab Plan' || fail "plan_make failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin service_plan --create 'Lab Plan'"
l1 "" "" addon_make Backup || fail "addon_make failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin service_plan_addon --create 'Backup'"
if PX_FAIL="Unable to create a hosting plan: A service plan with the name 'Lab Plan' already exists." l1 "" "" plan_make 'Lab Plan'; then fail "plan_make passed when Plesk refused"; fi
grep -qF "already exists" "$L1/err.txt" || fail "plan_make's failure does not give Plesk's output: $(cat "$L1/err.txt")"
for bad in 'plan Backup relical_restore yes' 'plan Backup relical-restore true' 'plan Backup Relical_restore true' 'plans Backup relical_restore true'; do
    # shellcheck disable=SC2086 # the words are the arguments
    if l1 "" "" plan_permission $bad; then fail "plan_permission $bad passed"; fi
    [ ! -s "$L1/px.txt" ] || fail "plan_permission $bad ran $(cat "$L1/px.txt")"
done
pass "plan_permission sends plesk bin service_plan -u <plan> -ext_permission_relical_<perm> <value>, and service_plan_addon for an add-on plan; plan_make and addon_make send --create; a refusal fails naming Plesk's output; a permission that is not a key, a value not true or false, or a kind not plan or addon is refused"

for bad in "it's" 'back\slash' 'semi;colon' 'dollar$x' 'quote"d' 'tab	x' 'new
line' 'amp&x' 'lt<x' 'café' ''; do
    for cmd in "plan_make" "addon_make" "plan_permission plan" "plan_permission addon" "addon_guid" "addon_attach example.test" "addon_attach" "addon_detach example.test" "addon_detach" "sub_permission" "sub_lock" "sub_unlock_sync" "sub_owner" "sub_owner example.test"; do
        args=()
        case $cmd in
            "plan_permission "*) args=("${cmd#* }" "$bad" relical_restore true) ;;
            "addon_attach example.test" | "addon_detach example.test") args=(example.test "$bad") ;;
            addon_attach | addon_detach) args=("$bad" Backup) ;;
            sub_permission) args=("$bad" relical_restore) ;;
            sub_lock) args=("$bad" relical_restore true) ;;
            "sub_owner example.test") args=(example.test "$bad") ;;
            sub_owner) args=("$bad" cust1) ;;
            *) args=("$bad") ;;
        esac
        if l1 "$ANS_GUID" "$ANS_ATTACH_OK" "${cmd%% *}" "${args[@]}"; then fail "$cmd passed the name '$bad'"; fi
        [ ! -s "$L1/px.txt" ] && [ ! -s "$L1/sent.txt" ] || fail "$cmd with the name '$bad' ran something: $(cat "$L1/px.txt" "$L1/sent.txt")"
        grep -qF 'is not a plain name' "$L1/err.txt" || fail "$cmd with the name '$bad' failed for another reason: $(cat "$L1/err.txt")"
    done
done
pass "a name with a quote, a backslash or a character outside letters, digits, space, dot, dash and underscore is refused before anything runs, by every plan and subscription helper"

l1 "$ANS_GUID" "$ANS_ATTACH_OK" addon_attach example.test Backup || fail "addon_attach failed: $(cat "$L1/err.txt")"
l1_sent "$L1/sent.txt" "<packet><service-plan-addon><get><filter><name>Backup</name></filter></get></service-plan-addon></packet>" \
    "<packet><webspace><add-subscription><filter><name>example.test</name></filter><plan-guid>$GUID_A</plan-guid></add-subscription></webspace></packet>"
[ ! -s "$L1/out.txt" ] || fail "addon_attach printed $(cat "$L1/out.txt")"
[ "$(cat "$WORK/xml-addon-attach-request.xml")" = "<packet><webspace><add-subscription><filter><name>example.test</name></filter><plan-guid>$GUID_A</plan-guid></add-subscription></webspace></packet>" ] \
    && [ "$(cat "$WORK/xml-addon-attach-response.xml")" = "$ANS_ATTACH_OK" ] || fail "xmlapi did not keep the request and the answer as xml-addon-attach-request.xml and -response.xml"
l1 "$ANS_GUID" "" addon_guid Backup || fail "addon_guid failed: $(cat "$L1/err.txt")"
[ "$(cat "$L1/out.txt")" = "$GUID_A" ] || fail "addon_guid printed '$(cat "$L1/out.txt")'"
if l1 "$ANS_GUID" "$ANS_ATTACH_ERR" addon_attach example.test Backup; then fail "addon_attach passed an error result"; fi
grep -qF 'errcode 1013: There is no such a service plan' "$L1/err.txt" || fail "addon_attach's failure does not name errcode and errtext: $(cat "$L1/err.txt")"
if l1 "$ANS_GUID" "$ANS_AUTH" addon_attach example.test Backup; then fail "addon_attach passed an answer without a result"; fi
grep -qF 'errcode 1001: Authentication failed - wrong password.' "$L1/err.txt" || fail "addon_attach's failure on a refused login does not name errcode and errtext: $(cat "$L1/err.txt")"
if l1 "$ANS_GUID_NONE" "$ANS_ATTACH_OK" addon_attach example.test Backup; then fail "addon_attach passed when no add-on plan has the name"; fi
grep -qF "the add-on plan 'Backup' none (errcode 1013: There is no such a service plan)" "$L1/err.txt" || fail "addon_attach does not say no GUID was found: $(cat "$L1/err.txt")"
[ "$(wc -l < "$L1/sent.txt")" = 1 ] || fail "addon_attach sent add-subscription without a GUID: $(cat "$L1/sent.txt")"
if l1 "$ANS_GUID_TWO" "$ANS_ATTACH_OK" addon_attach example.test Backup; then fail "addon_attach passed when two add-on plans have the name"; fi
grep -qF "2 add-on plans ($GUID_A, $GUID_B)" "$L1/err.txt" || fail "addon_attach does not name the two GUIDs: $(cat "$L1/err.txt")"
[ "$(wc -l < "$L1/sent.txt")" = 1 ] || fail "addon_attach sent add-subscription with two GUIDs found: $(cat "$L1/sent.txt")"
pass "addon_attach looks up the add-on plan GUID by name and sends webspace add-subscription with that GUID; it fails naming errcode and errtext when a result is not ok, and when the GUID lookup finds none or two"

l1 "$ANS_GUID" "$ANS_DETACH_OK" addon_detach example.test Backup || fail "addon_detach failed: $(cat "$L1/err.txt")"
l1_sent "$L1/sent.txt" "<packet><service-plan-addon><get><filter><name>Backup</name></filter></get></service-plan-addon></packet>" \
    "<packet><webspace><remove-subscription><filter><name>example.test</name></filter><plan-guid>$GUID_A</plan-guid></remove-subscription></webspace></packet>"
if l1 "$ANS_GUID" "$ANS_DETACH_ERR" addon_detach example.test Backup; then fail "addon_detach passed an error result"; fi
grep -qF 'errcode 1013: There is no such a service plan' "$L1/err.txt" || fail "addon_detach's failure does not name errcode and errtext: $(cat "$L1/err.txt")"
pass "addon_detach sends remove-subscription with the add-on plan's GUID, and fails naming errcode and errtext when the result is not ok"

for want in "true false relical_restore true" "false true relical_restore false" "true false relical_backup false" "false true relical_backup true"; do
    read -r restore backup perm value <<<"$want"
    l1 "" "$(ans_perm "$restore" "$backup")" sub_permission example.test "$perm" || fail "sub_permission $perm failed: $(cat "$L1/err.txt")"
    [ "$(cat "$L1/out.txt")" = "$value" ] || fail "sub_permission $perm read '$(cat "$L1/out.txt")' where Plesk gives $value"
done
l1_sent "$L1/sent.txt" "<packet><webspace><get><filter><name>example.test</name></filter><dataset><permissions/></dataset></get></webspace></packet>"
if l1 "" "$(ans_perm "" "")" sub_permission example.test relical_restore; then fail "sub_permission passed a permission that is not in the answer"; fi
grep -qF 'example.test no such permission for ext_permission_relical_relical_restore' "$L1/err.txt" || fail "sub_permission does not say the permission is missing: $(cat "$L1/err.txt")"
if l1 "" "$(ans_perm true false)" sub_permission example.test relical_archive_settings; then fail "sub_permission read a permission that is not in the answer as another"; fi
if l1 "" "$(ans_perm maybe false)" sub_permission example.test relical_restore; then fail "sub_permission passed a value that is not true or false"; fi
if l1 "" "$ANS_SUB_NONE" sub_permission nosuch.example.test relical_restore; then fail "sub_permission passed a subscription Plesk does not have"; fi
grep -qF 'errcode 1013: domain does not exist' "$L1/err.txt" || fail "sub_permission's failure does not name errcode and errtext: $(cat "$L1/err.txt")"
pass "sub_permission reads the value of ext_permission_relical_<perm> from a webspace get answer, and fails when the permission is not in it, when its value is not true or false, and when the result is not ok"

l1 "" "" sub_lock example.test relical_restore true || fail "sub_lock failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin subscription_settings --update 'example.test' -ext_permission_relical_relical_restore true"
l1 "" "" sub_unlock_sync example.test || fail "sub_unlock_sync failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin subscription --unlock-subscription 'example.test'" "plesk bin subscription --sync-subscription 'example.test'"
[ ! -s "$L1/out.txt" ] && [ ! -s "$L1/sent.txt" ] || fail "sub_unlock_sync printed '$(cat "$L1/out.txt")' or used the XML API"
if PX_FAIL='Unable to sync subscription' l1 "" "" sub_unlock_sync example.test; then fail "sub_unlock_sync passed when Plesk refused"; fi
l1_sent "$L1/px.txt" "plesk bin subscription --unlock-subscription 'example.test'"
pass "sub_lock and sub_unlock_sync send the subscription_settings and subscription commands, and sub_unlock_sync stops at the first that Plesk refuses"

l1 "" "" sub_owner example.test cust1 || fail "sub_owner failed: $(cat "$L1/err.txt")"
l1_sent "$L1/px.txt" "plesk bin subscription --change-owner 'example.test' -owner 'cust1'"
pass "sub_owner sends --change-owner"

# The inventory state: inv_back runs the line inv_back_cmd prints, with
# docker stood in by the workstation's perl, on copies of S4-E3's own
# fixture of the state file.
FIX_MEMBERS=$ROOT/panels/plesk/tests/fixtures/job-members.json
L1C=$T-l1-plesk
# ib <state file>: inv_back for the lab container $L1C with docker stood
# in; the container it was given goes to $L1/container.txt.
ib() {
    (
        INV_STATE=$1
        P=$L1C
        docker() { printf '%s\n' "$2" > "$L1/container.txt"; [ "$1" = exec ] || return 99; shift 2; "$@"; }
        inv_back
    ) > "$L1/out.txt" 2> "$L1/err.txt"
}
# shifted <file> <seconds>: the file with every missed time that many
# seconds earlier, sorted, worked out by jq.
shifted() { jq -S --argjson s "$2" '.jobs[].members[] |= (if .missed == null then . else .missed |= (fromdateiso8601 - $s | todateiso8601) end)' "$1"; }
# same_but_missed <before> <after>: the two files differ in missed lines only.
same_but_missed() {
    [ "$(wc -l < "$1")" = "$(wc -l < "$2")" ] && diff <(grep -v '"missed": ' "$1") <(grep -v '"missed": ' "$2") > /dev/null \
        || fail "inv_back changed more than the missed times: $(diff "$1" "$2")"
}
mkdir -p "$L1/s1" "$L1/s2"
cp "$FIX_MEMBERS" "$L1/s1/job-members.json"
sed 's/"missed": null/"missed": "2026-03-01T00:10:00Z"/' "$FIX_MEMBERS" > "$L1/s2/job-members.json"
# The copies get a group of the tester's other than the primary one, so a
# new file that inv_back did not give the old owner would show up: it
# would carry the primary group.
l1_group=
for g in $(id -G); do [ "$g" = "$(id -g)" ] || { l1_group=$g; break; }; done
[ -n "$l1_group" ] || fail "the tester belongs to no group but the primary one, so inv_back's kept owner cannot be checked"
for d in s1 s2; do
    chgrp "$l1_group" "$L1/$d/job-members.json"
    chmod 0640 "$L1/$d/job-members.json"
    cp "$L1/$d/job-members.json" "$L1/$d/before.json"
    owner=$(stat -c %u:%g "$L1/$d/job-members.json")
    [ "$owner" = "$(id -u):$l1_group" ] || fail "the copy on $d did not take the group $l1_group: $owner"
    ib "$L1/$d/job-members.json" || fail "inv_back failed on $d: $(cat "$L1/out.txt" "$L1/err.txt")"
    n=$(grep -c '"missed": "' "$L1/$d/before.json")
    [ "$(cat "$L1/out.txt")" = "Relical's inventory state is set back one hour: $n times moved." ] || fail "inv_back printed '$(cat "$L1/out.txt")' on $d"
    [ "$(cat "$L1/container.txt")" = "$L1C" ] || fail "inv_back ran in '$(cat "$L1/container.txt")', not the lab's $L1C"
    diff <(shifted "$L1/$d/before.json" 3600) <(jq -S . "$L1/$d/job-members.json") > /dev/null || fail "inv_back did not move every time back exactly 3600 s on $d: $(diff <(shifted "$L1/$d/before.json" 3600) <(jq -S . "$L1/$d/job-members.json"))"
    same_but_missed "$L1/$d/before.json" "$L1/$d/job-members.json"
    [ "$(stat -c %a "$L1/$d/job-members.json")" = 640 ] && [ "$(stat -c %u:%g "$L1/$d/job-members.json")" = "$owner" ] || fail "inv_back did not keep the mode 640 and the owner $owner: $(stat -c '%a %u:%g' "$L1/$d/job-members.json")"
    [ "$(cd "$L1/$d" && ls -A | sort | tr '\n' ' ')" = "before.json job-members.json job-members.lock " ] || fail "inv_back left $(ls -A "$L1/$d") in the folder"
done
grep -qF '"missed": "2026-02-28T23:10:00Z"' "$L1/s2/job-members.json" && grep -qF '"missed": "2026-11-16T09:00:00Z"' "$L1/s2/job-members.json" || fail "inv_back did not move 2026-03-01T00:10:00Z and 2026-11-16T10:00:00Z back an hour: $(grep missed "$L1/s2/job-members.json")"
grep -qF '"missed": null' "$L1/s1/job-members.json" || fail "inv_back changed a missed null"
pass "inv_back moves every time of the inventory state back exactly 3600 s and nothing else, keeps the file's mode and owner, and prints its line"

ib "$L1/s2/job-members.json" || fail "a second inv_back failed: $(cat "$L1/out.txt" "$L1/err.txt")"
diff <(shifted "$L1/s2/before.json" 7200) <(jq -S . "$L1/s2/job-members.json") > /dev/null || fail "a second inv_back did not move the times another hour: $(grep missed "$L1/s2/job-members.json")"
[ "$(cat "$L1/out.txt")" = "Relical's inventory state is set back one hour: 2 times moved." ] || fail "a second inv_back printed '$(cat "$L1/out.txt")'"
pass "a second inv_back moves another hour"

mkdir -p "$L1/s3"
cp "$FIX_MEMBERS" "$L1/s3/job-members.json"
cp "$FIX_MEMBERS" "$L1/s3/before.json"
# The stand-in for an inventory holds the lock until it is let go, or for
# 30 s at most, so a failing check never leaves it behind.
flock "$L1/s3/job-members.lock" sh -c 'touch "$1/held"; i=0; while [ ! -e "$1/release" ] && [ $i -lt 300 ]; do sleep 0.1; i=$((i + 1)); done' _ "$L1/s3" > /dev/null 2>&1 &
holder=$!
l1_let_go() { touch "$L1/s3/release"; wait "$holder" || true; }
for _ in $(seq 100); do [ -e "$L1/s3/held" ] && break; sleep 0.1; done
[ -e "$L1/s3/held" ] || { l1_let_go; fail "the stand-in for the inventory did not take the lock"; }
ib "$L1/s3/job-members.json" &
setter=$!
sleep 2
kill -0 "$setter" 2>/dev/null || { l1_let_go; fail "inv_back did not wait for job-members.lock: $(cat "$L1/out.txt" "$L1/err.txt")"; }
cmp -s "$L1/s3/before.json" "$L1/s3/job-members.json" || { l1_let_go; wait "$setter" || true; fail "inv_back changed the state while another process held job-members.lock"; }
l1_let_go
wait "$setter" || fail "inv_back failed after the lock was let go: $(cat "$L1/out.txt" "$L1/err.txt")"
diff <(shifted "$L1/s3/before.json" 3600) <(jq -S . "$L1/s3/job-members.json") > /dev/null || fail "inv_back did not move the times after the lock was let go"
pass "inv_back waits for the lock file job-members.lock while another process holds it, and moves the times only after that process lets go"

# The lock is held from the read to the rename. The state file is a FIFO,
# so inv_back stops inside its read with the lock taken. While it waits
# there, a stand-in for an inventory asks for the lock; then the text, in
# the shape JobMembers writes and long enough that working it through
# takes a while, goes into the FIFO. The stand-in must get the lock only
# after the set-back file has replaced the FIFO: had inv_back let go
# after its read, the stand-in would find the FIFO still in place.
mkdir -p "$L1/s6"
jq --indent 4 '.jobs.j1.members = ([range(4000)] | map({key: ("6f1c2d3e-0000-4000-8000-" + ("00000000000" + tostring)[-12:]), value: {name: ("site" + tostring + ".example.test"), locked: false, missed: "2026-11-16T10:00:00Z"}}) | from_entries)' "$FIX_MEMBERS" > "$L1/s6/text.json"
mkfifo -m 0640 "$L1/s6/job-members.json"
ib "$L1/s6/job-members.json" &
setter=$!
for _ in $(seq 100); do flock -n "$L1/s6/job-members.lock" true 2>/dev/null || break; sleep 0.1; done
if flock -n "$L1/s6/job-members.lock" true 2>/dev/null; then
    kill "$setter" 2>/dev/null; timeout 5 cat "$L1/s6/job-members.json" > /dev/null 2>&1; wait "$setter" || true
    fail "inv_back did not hold job-members.lock while it read the state file"
fi
timeout 30 perl -e 'use Fcntl qw(:flock); open(my $L, ">>", $ARGV[0]) or die "$!\n"; open(my $W, ">", $ARGV[2]) or die "$!\n"; close $W; flock($L, LOCK_EX) or die "$!\n"; print((-p $ARGV[1]) ? "fifo\n" : "file\n");' \
    "$L1/s6/job-members.lock" "$L1/s6/job-members.json" "$L1/s6/asking" > "$L1/s6/seen.txt" 2>&1 &
asker=$!
for _ in $(seq 100); do [ -e "$L1/s6/asking" ] && break; sleep 0.1; done
sleep 0.5
timeout 30 sh -c 'cat "$1" > "$2"' _ "$L1/s6/text.json" "$L1/s6/job-members.json" || { kill "$setter" "$asker" 2>/dev/null; fail "inv_back did not read the state file"; }
wait "$setter" || { wait "$asker" || true; fail "inv_back failed on the state file it read: $(cat "$L1/out.txt" "$L1/err.txt")"; }
wait "$asker" || fail "the stand-in for the inventory did not get the lock: $(cat "$L1/s6/seen.txt")"
[ "$(cat "$L1/s6/seen.txt")" = file ] || fail "the stand-in for the inventory got the lock before inv_back had saved the state: it saw '$(cat "$L1/s6/seen.txt")'"
[ "$(cat "$L1/out.txt")" = "Relical's inventory state is set back one hour: 4000 times moved." ] || fail "inv_back printed '$(cat "$L1/out.txt")' on the FIFO"
diff <(shifted "$L1/s6/text.json" 3600) <(jq -S . "$L1/s6/job-members.json") > /dev/null || fail "inv_back did not move the times it read from the FIFO"
flock -n "$L1/s6/job-members.lock" true || fail "job-members.lock was still held after inv_back ended"
pass "inv_back holds job-members.lock from the read of the state file to the rename of the new one"

mkdir -p "$L1/s4"
ib "$L1/s4/job-members.json" || fail "inv_back without a state file failed: $(cat "$L1/out.txt" "$L1/err.txt")"
[ "$(cat "$L1/out.txt")" = "Relical has no inventory state yet: nothing to set back." ] || fail "inv_back without a state file printed '$(cat "$L1/out.txt")'"
[ -z "$(ls -A "$L1/s4")" ] || fail "inv_back without a state file made $(ls -A "$L1/s4")"
pass "without a state file inv_back changes nothing and prints the nothing-to-set-back line"

mkdir -p "$L1/s5"
bad_state() { # bad_state <label> <sed script>: a state file inv_back must refuse and leave
    sed "$2" "$FIX_MEMBERS" > "$L1/s5/job-members.json"
    cp "$L1/s5/job-members.json" "$L1/s5/before.json"
    if ib "$L1/s5/job-members.json"; then fail "inv_back took a state file with $1: $(cat "$L1/out.txt")"; fi
    [ ! -s "$L1/out.txt" ] && [ "$(wc -l < "$L1/err.txt")" = 1 ] && grep -qE '^FAIL: inv_back: The inventory state was not changed: .+\.$' "$L1/err.txt" \
        || fail "inv_back on a state file with $1 did not fail the run with the one line 'The inventory state was not changed: <reason>.': $(cat "$L1/out.txt" "$L1/err.txt")"
    cmp -s "$L1/s5/before.json" "$L1/s5/job-members.json" || fail "inv_back changed a state file with $1"
    [ "$(cd "$L1/s5" && ls -A | grep -v -x -e before.json -e job-members.json -e job-members.lock)" = "" ] || fail "inv_back left a file beside a state file with $1: $(ls -A "$L1/s5")"
}
bad_state "version 2" 's/"version": 1,/"version": 2,/'
bad_state "a key S4-E3 does not write" 's/"locked": false,/"locked": false,\n                    "left": true,/'
bad_state "a time that is not a real day" 's/2026-11-16T10:00:00Z/2026-02-30T10:00:00Z/'
bad_state "a real time before one that is not" 's/"missed": "2026-11-16T10:00:00Z"/"missed": "2026-11-16T24:00:00Z"/; s/"missed": null/"missed": "2026-11-16T10:00:00Z"/'
bad_state "a time in another form" 's/2026-11-16T10:00:00Z/2026-11-16 10:00:00/'
bad_state "a time with a zone" 's/2026-11-16T10:00:00Z/2026-11-16T10:00:00+02:00/'
bad_state "locked a string" 's/"locked": true/"locked": "yes"/'
bad_state "a member key that is not a GUID" 's/6f1c2d3e-0000-4000-8000-000000000002/Example.Test/'
bad_state "a job id that is not a job id" 's/"j2": {/"job 2": {/'
bad_state "a file cut short" '$d'
bad_state "the file not as the extension writes it (on one line)" ':a;N;$!ba;s/\n */ /g'
rm -f "$L1/s5/job-members.json"
ln -s "$FIX_MEMBERS" "$L1/s5/job-members.json"
if ib "$L1/s5/job-members.json"; then fail "inv_back took a state file that is a symbolic link"; fi
grep -qF "FAIL: inv_back: The inventory state was not changed: $L1/s5/job-members.json is a symbolic link." "$L1/err.txt" || fail "inv_back on a symbolic link said '$(cat "$L1/out.txt" "$L1/err.txt")'"
[ -z "$(git -C "$ROOT" status --porcelain -- panels/plesk/tests/fixtures/job-members.json)" ] || fail "inv_back changed the fixture through the symbolic link"
pass "a state file that is not the shape S4-E3 writes (or a symbolic link) is refused and left as it was"

for c in foo relical-v2-demo-4 relical-v2-x-sftp RELICAL-V2-X-PLESK 'relical-v2-x-plesk;rm' 'relical-v2--plesk x' 'relical-v2-x-plesk
relical-v2-y-plesk' ''; do
    if (inv_back_cmd "$c") > "$L1/out.txt" 2>&1; then fail "inv_back_cmd took the container '$c'"; fi
    grep -qF "is not a lab's Plesk container" "$L1/out.txt" || fail "inv_back_cmd refused '$c' for another reason: $(cat "$L1/out.txt")"
    if (P=$c; docker() { printf 'docker ran\n'; }; inv_back) > "$L1/out.txt" 2>&1; then fail "inv_back took the container '$c'"; fi
    if grep -qF 'docker ran' "$L1/out.txt"; then fail "inv_back ran docker for the container '$c'"; fi
done
line=$(inv_back_cmd relical-v2-demo-4-plesk)
[ "$(printf '%s\n' "$line" | wc -l)" = 1 ] && [[ $line == "docker exec relical-v2-demo-4-plesk perl -e 'use strict; "*"' /var/lib/relical/job-members.json" ]] \
    || fail "inv_back_cmd relical-v2-demo-4-plesk printed '$line'"
pass "inv_back_cmd refuses a container that is not relical-v2-*-plesk, and prints for one that is a single line that runs perl in it on /var/lib/relical/job-members.json"

printf '\nPASS (%s checks)\n' "$PASSES"
