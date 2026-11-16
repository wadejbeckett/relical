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
# 4 draw them. It uses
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
            b2='<span class="relical-button" aria-disabled="true" id="relical-step-add-job">Add a job</span> <span class="relical-not-available">Add a destination first</span>' ;;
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
        <div class="relical-step-text">What is backed up and when. A new job opens with the usual settings: every subscription, every night, and one backup a month for the last 12 months.</div>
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
<p id="relical-recover-lost">Is this a new server that replaces a lost one? <span class="relical-button" aria-disabled="true" id="relical-recover-lost-button">Recover a lost server</span> <span class="relical-not-available">Not available yet</span></p>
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
bad_steps 's#and one backup a month for the last 12 months\.#and backups kept for a year.#' 'step relical-step-jobs reads'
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

printf '\nPASS (%s checks)\n' "$PASSES"
