#!/usr/bin/env bash
#
# The v2 Docker Plesk lab (plan "Relical for Plesk v2: the build in
# slices", section 1, "The two lab scripts"). run.sh stays the 0.3.0
# regression; this script runs the checks of v2 slices 1 to SLICE against
# a slice package, in two parts, one container set at a time:
#
#   regression  install BASE_ZIP (the 0.3.0 package), make 0.3.0 data,
#               save the 0.3.0 destination through the 0.3.0 settings
#               form, back up, upgrade to ZIP, check that the 0.3.0
#               configuration is unchanged, every backup is still listed,
#               a backup still runs and a file restores from the copy made
#               before the upgrade; then install ZIP again with its
#               release raised by one, as the next slice's package is
#               installed over this one, and check the same again; after
#               each upgrade also the 0.3.0 settings page with the saved
#               settings and the status table, and the four 0.3.0 timers'
#               unit files and calendars byte for byte as before;
#               regression_<n> for each slice n that has one
#   fresh       install ZIP on a fresh server with the same data, log in
#               through a `plesk login` link exactly as a person would,
#               open the extension's first page; slice_<n> for slices 1 to
#               SLICE (SLICE=0 runs none)
#   upgrade     (SLICE 3 and later) one server through every release:
#               install FIRST_ZIP (release 1) and add a destination and a
#               job there (the destination's record keeps "preset", the
#               job has no Runs and runs only by Run now); install PREV_ZIP
#               (the release before ZIP) in place and add two jobs there as
#               the owner's slice 2 lab has them, each run once (from SLICE
#               4 also a third, a whole-subscription job of that release);
#               then install ZIP and check that every destination and job
#               record is byte for byte as before, config.json's job
#               entries, each job's snapshots and the restic forget command
#               lines are as before (from SLICE 4 the whole-subscription
#               job's entry gains Plesk configuration, and its first run
#               after the upgrade backs it up), the pages read the old
#               records, the release 1
#               destination still lists, opens, tests, backs up and loses
#               "preset" at its next save, and one elapse of the jobs
#               timer starts nothing for the job without Runs
#
# The parts use their own containers, so they can run at the same time
# as separate runs of this script with the same NAME and one part each
# (PARTS=regression, PARTS=fresh, PARTS=upgrade).
#
# Each step prints its time, and the run ends with every step's time.
# Every Relical screen and form is checked for new ERR lines in panel.log
# (plog_screen in lab-lib.sh, as in run.sh).
#
# Usage:
#   ZIP=<slice package> BASE_ZIP=<0.3.0 package> SLICE=<n> \
#       panels/plesk/tests/docker/v2-lab.sh
#
# Environment:
#   SLICE=<n>      the slice whose checks run, with every slice before it
#                  (required; 0 runs the harness alone)
#   ZIP=<path>     the slice package (required)
#   BASE_ZIP=<path> the 0.3.0 package as installed in production
#                  (required for the regression part)
#   FIRST_ZIP=<path> the slice 1 package (0.4.0 release 1) as the owner
#                  has it (required for the upgrade part)
#   PREV_ZIP=<path> the package of the release before ZIP's (0.4.0 release
#                  PKG_RELEASE-1), as the owner's lab of the slice before
#                  has it (required for the upgrade part)
#   NEXT_ZIP=<path> a throwaway package of the same version with the
#                  release raised by one and every stamp of it changed,
#                  built from a scratch copy of the commit (for slice 4's
#                  release 5, a release 6 kept out of the packages folder
#                  and deleted after the run); the regression part's step
#                  6 installs it over ZIP. Without it, step 6 installs ZIP
#                  with only meta.xml's release raised.
#   NAME=<prefix>  the lab's name (default relical-v2-<SLICE>); containers
#                  and the network are <prefix>-reg-* in the regression
#                  part, <prefix>-up-* in the upgrade part and <prefix>-*
#                  in the fresh part, all labelled
#                  relical.lab=<prefix>. Must match
#                  relical-v2-[a-z0-9-]+, so it never meets run.sh's
#                  relical-plesk and relical-sftp, and must not end in
#                  -reg (that would name another lab's regression set).
#                  A part whose names are already taken (a lab of that
#                  name still there, held for the owner or still running)
#                  stops before it makes or removes anything; the run
#                  removes only the containers and network it made.
#   PARTS=<list>   which parts run, "regression fresh" by default, and
#                  "regression fresh upgrade" from SLICE=3
#   HOLD=1         the owner's lab: the fresh part runs only the last
#                  slice's hold (slice_<SLICE>_hold, which sets up what he
#                  is to look at), not the checks of slices 1 to SLICE, and
#                  keeps the containers running and prints the
#                  administrator's login link; needs NAME; PARTS defaults
#                  to "fresh"; SLICE=0 holds a fresh install with nothing
#                  set up; remove the lab with v2-lab-down.sh
#                  NAME=<prefix> only after he is done
#   FACTS=1        in the fresh part, also print the lab facts of slice 1
#                  (TEST-PLAN.md, "v2 slice 1: the lab harness"): what the
#                  trial licence allows, and how Plesk draws tabs on an
#                  extension page (a throwaway extension, relicaltabs,
#                  installed only in that container and removed again)
#   KEEP=1         keep the last container set when the run ends or fails
#
# No port is published and nothing leaves the workstation except the
# image's own apt request for openssh-client. Exit 0 means every check
# passed; the first failed check stops the run with "FAIL: ...".
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
WORK=$(mktemp -d)
COOKIES="$WORK/cookies"
mkdir -p "$COOKIES"
# shellcheck source=lab-lib.sh
. "$ROOT/panels/plesk/tests/docker/lab-lib.sh"

[[ ${SLICE:-} =~ ^[0-9]+$ ]] || fail "SLICE=<n> is required (0 runs the harness alone)"
if [ "${HOLD:-0}" = 1 ]; then
    [ -n "${NAME:-}" ] || fail "HOLD=1 needs NAME=<prefix> (the owner's lab is relical-v2-demo-<slice>)"
    PARTS=${PARTS:-fresh}
fi
NAME=${NAME:-relical-v2-$SLICE}
lab_name_ok "$NAME"
if [ "$SLICE" -ge 3 ]; then PARTS=${PARTS:-regression fresh upgrade}; fi
PARTS=${PARTS:-regression fresh}
for part in $PARTS; do
    case $part in regression | fresh | upgrade) ;; *) fail "PARTS: unknown part '$part' (regression, fresh, upgrade)" ;; esac
done
if [[ " $PARTS " == *' upgrade '* ]]; then
    [ "$SLICE" -ge 3 ] || fail "the upgrade part checks the chain from release 1 through the release before ZIP's to ZIP, so it needs SLICE=3 or later"
    [ -n "${FIRST_ZIP:-}" ] && [ -f "$FIRST_ZIP" ] || fail "FIRST_ZIP=<the slice 1 package, release 1> is required for the upgrade part ('${FIRST_ZIP:-}')"
    [ -n "${PREV_ZIP:-}" ] && [ -f "$PREV_ZIP" ] || fail "PREV_ZIP=<the package of the release before ZIP's> is required for the upgrade part ('${PREV_ZIP:-}')"
fi
if [ -n "${NEXT_ZIP:-}" ]; then [ -f "$NEXT_ZIP" ] || fail "NEXT_ZIP '$NEXT_ZIP' does not exist"; fi
if [ "${HOLD:-0}" = 1 ] && [[ " $PARTS " != *' fresh '* ]]; then fail "HOLD=1 keeps the fresh part, and PARTS has no fresh"; fi
[ -n "${ZIP:-}" ] && [ -f "$ZIP" ] || fail "ZIP=<slice package> is required and must exist ('${ZIP:-}')"
if [[ " $PARTS " == *' regression '* ]]; then
    [ -n "${BASE_ZIP:-}" ] && [ -f "$BASE_ZIP" ] || fail "BASE_ZIP=<the 0.3.0 package> is required for the regression part ('${BASE_ZIP:-}')"
fi
for tool in docker curl openssl jq unzip zip perl; do command -v "$tool" >/dev/null || fail "$tool is not installed"; done
# zip reads its options from the environment variable ZIP, so with ZIP
# exported a `zip` call would write into the slice package itself. The
# run works on copies of both packages, and no child process sees either
# name.
PKG_NAME=$(basename "$ZIP")
cp -- "$ZIP" "$WORK/slice.zip"
ZIP=$WORK/slice.zip
if [[ " $PARTS " == *' regression '* ]]; then
    BASE_NAME=$(basename "$BASE_ZIP")
    cp -- "$BASE_ZIP" "$WORK/base.zip"
    BASE_ZIP=$WORK/base.zip
fi
if [[ " $PARTS " == *' upgrade '* ]]; then
    FIRST_NAME=$(basename "$FIRST_ZIP")
    cp -- "$FIRST_ZIP" "$WORK/first.zip"
    FIRST_ZIP=$WORK/first.zip
    PREV_NAME=$(basename "$PREV_ZIP")
    cp -- "$PREV_ZIP" "$WORK/prev.zip"
    PREV_ZIP=$WORK/prev.zip
fi
if [ -n "${NEXT_ZIP:-}" ]; then
    NEXT_NAME=$(basename "$NEXT_ZIP")
    cp -- "$NEXT_ZIP" "$WORK/next-given.zip"
    NEXT_ZIP=$WORK/next-given.zip
fi
export -n ZIP BASE_ZIP FIRST_ZIP PREV_ZIP NEXT_ZIP

PKG_VERSION=$(pkg_stamp "$ZIP" version)
PKG_RELEASE=$(pkg_stamp "$ZIP" release)
[[ $PKG_VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && $PKG_RELEASE =~ ^[0-9]+$ ]] || fail "$ZIP's meta.xml names no version and release ('$PKG_VERSION', '$PKG_RELEASE')"
[ "$(api_stamp "$ZIP")" = "$PKG_VERSION-$PKG_RELEASE" ] || fail "the package's control interface names $(api_stamp "$ZIP"), but its meta.xml $PKG_VERSION-$PKG_RELEASE"
if [[ " $PARTS " == *' regression '* ]]; then
    BASE_VERSION=$(pkg_stamp "$BASE_ZIP" version)
    BASE_RELEASE=$(pkg_stamp "$BASE_ZIP" release)
    [ "$BASE_VERSION" = 0.3.0 ] || fail "BASE_ZIP is version '$BASE_VERSION', not 0.3.0"
fi
if [[ " $PARTS " == *' upgrade '* ]]; then
    [ "$(pkg_stamp "$FIRST_ZIP" version)-$(pkg_stamp "$FIRST_ZIP" release)" = "$PKG_VERSION-1" ] \
        || fail "FIRST_ZIP is $(pkg_stamp "$FIRST_ZIP" version)-$(pkg_stamp "$FIRST_ZIP" release), not the slice 1 package $PKG_VERSION-1"
    [ "$(pkg_stamp "$PREV_ZIP" version)-$(pkg_stamp "$PREV_ZIP" release)" = "$PKG_VERSION-$((PKG_RELEASE - 1))" ] \
        || fail "PREV_ZIP is $(pkg_stamp "$PREV_ZIP" version)-$(pkg_stamp "$PREV_ZIP" release), not the release before ZIP's, $PKG_VERSION-$((PKG_RELEASE - 1))"
    [ "$((PKG_RELEASE - 1))" -gt 1 ] || fail "PREV_ZIP would be release 1, which FIRST_ZIP already is: the chain needs ZIP at release 3 or later"
fi
if [ -n "${NEXT_ZIP:-}" ]; then
    [ "$(pkg_stamp "$NEXT_ZIP" version)-$(pkg_stamp "$NEXT_ZIP" release)" = "$PKG_VERSION-$((PKG_RELEASE + 1))" ] \
        || fail "NEXT_ZIP is $(pkg_stamp "$NEXT_ZIP" version)-$(pkg_stamp "$NEXT_ZIP" release), not $PKG_VERSION-$((PKG_RELEASE + 1))"
    [ "$(api_stamp "$NEXT_ZIP")" = "$PKG_VERSION-$((PKG_RELEASE + 1))" ] || fail "NEXT_ZIP's control interface names $(api_stamp "$NEXT_ZIP"), not $PKG_VERSION-$((PKG_RELEASE + 1)): its stamps were not all changed"
fi
HELD=
cleanup() {
    local code=$?
    if [ -n "$HELD" ]; then
        :
    elif [ "${KEEP:-0}" = 1 ] && [ -n "${LAB:-}" ]; then
        echo "KEEP=1: $P and $SFTP are still running; remove them with v2-lab-down.sh NAME=$LAB"
    elif [ -n "${LAB:-}" ]; then
        lab_remove
    fi
    rm -rf "$WORK"
    exit $code
}
trap cleanup EXIT

printf 'v2 lab %s: slice %s, package %s (%s-%s), parts: %s\n' "$NAME" "$SLICE" "$PKG_NAME" "$PKG_VERSION" "$PKG_RELEASE" "$PARTS"
printf 'image %s\n' "$(lab_image_digest)"

# ---------------------------------------------------------------------------
# What a 0.3.0 server keeps that an upgrade must leave as it is.
# Every file must exist: a missing one is an error, not an empty line.
kept030() {
    px 'cd /etc/relical && sha256sum config.json panel-settings.json ssh/known_hosts ssh/id_ed25519 ssh/id_ed25519.pub && find keys -type f -exec sha256sum {} + | LC_ALL=C sort' \
        || fail "a file the 0.3.0 server keeps is missing: $(px 'ls -l /etc/relical /etc/relical/ssh')"
}
# units030: the unit files of the four 0.3.0 timers (relical-backup,
# -check, -archive and -escrow) and of the services they start, byte for
# byte, their drop-ins (none is expected) and each timer's calendar
# (without the next time it fires: timer_calendars).
units030() {
    px 'cd /etc/systemd/system && for t in backup check archive escrow; do
            sha256sum relical-$t.timer relical-$t.service || exit 1
            systemctl show -p TimersCalendar relical-$t.timer
            systemctl show -p DropInPaths relical-$t.timer relical-$t.service
        done' > "$WORK/units030.txt" || fail "a unit file of the 0.3.0 timers is missing: $(px 'ls -l /etc/systemd/system/ | grep relical')"
    timer_calendars < "$WORK/units030.txt"
}

# shown_last030 <subscription>: when the subscription's newest 0.3.0
# backup that succeeded was made (state.json, as `relical status`
# prints it), in the form the 0.3.0 settings page's status table shows
# it: Y-m-d H:i in the panel's time zone, by the panel's own PHP.
shown_last030() {
    local t
    t=$(px "$R status" | jq -r --arg s "$1" '.[$s] // {} | [to_entries[] | select(.key != "repository") | .value.backup? | select(. != null and .ok == true) | .time] | max // empty')
    [ -n "$t" ] || fail "relical status names no 0.3.0 backup of $1 that succeeded"
    docker exec "$P" /opt/psa/admin/bin/php -r 'echo (new DateTimeImmutable($argv[1]))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format("Y-m-d H:i");' "$t"
}

# settings_check <what> <last success shown> <name>: the 0.3.0 settings
# page (index/settings) answers 200 and shows the saved 0.3.0 settings
# (FORM030) in its form, and its status table lists example.test with
# mail, files and example_wp OK and the given last success, and the Plesk
# configuration OK. The session is the cookie jar "admin".
settings_check() {
    local what=$1 shown=$2 page=$WORK/settings-$3.html f v row
    [ "$(get admin "$M/index/settings" "$page")" = 200 ] || fail "$what: the 0.3.0 settings page at index/settings"
    for f in scope=all sftp_host=sftp.example.test sftp_port=2222 sftp_user=u000000-sub1 sftp_path=relical \
        retention_daily=14 retention_weekly=8 retention_monthly=12 backup_time=02:15 limit_upload_kib=0; do
        v=$(form_value "$page" "${f%%=*}")
        [ "$v" = "${f#*=}" ] || fail "$what: index/settings shows ${f%%=*} '$v', not the saved '${f#*=}'"
    done
    grep -q '<h3 class="relical-section">Status</h3>' "$page" && grep -q '<th>Subscription</th>' "$page" || fail "$what: index/settings has no status table"
    row=$(status_row "$page" example.test)
    for f in 'mail OK' 'files OK' 'db:example_wp OK'; do
        [[ " $row " == *" $f "* ]] || fail "$what: the status row of example.test lacks '$f': '$row'"
    done
    [[ $row == *" | $shown | "* ]] || fail "$what: the status row of example.test does not show the last success $shown: '$row'"
    [[ $(status_row "$page" 'Plesk configuration') == *' panel-config OK '* ]] || fail "$what: the status row of the Plesk configuration: '$(status_row "$page" 'Plesk configuration')'"
    grep -q '<h3 class="relical-section">Last report' "$page" || fail "$what: index/settings has no Last report"
}

# upgrade_check <package> <version> <release> <what> <none|jobs>: after
# installing <package> over the server: the stamps, the kept files, the
# timers' unit files and calendars, the jobs units as <none|jobs> says
# the server must have them (jobs_units_check), the copies made before,
# the first page, the 0.3.0 settings page with the backup made before the
# upgrade, a backup, and a file restored from the first copy.
upgrade_check() {
    local zip=$1 v=$2 rel=$3 what=$4 expect=$5 l shown api ju0 jobs_note
    shown=$(shown_last030 example.test)
    ju0=$(jobs_units_state)
    lab_install "$zip"
    # The control interface names the version the code carries
    # (ApiOps::EXTENSION_VERSION): the package's own stamp, or for a
    # package whose meta.xml alone was raised, the stamp of the code in it.
    api=$(api_stamp "$zip")
    api "info-$rel" admin info
    jt "$WORK/api-info-$rel.json" '.ok and .extension_version == "'"$api"'"' || fail "$what: the control interface does not answer $api: $(cat "$WORK/api-info-$rel-response.xml")"
    px '/usr/local/lib/relical/relical version' | grep -qF "\"version\": \"$v\"" || fail "$what: the core was not replaced: $(px '/usr/local/lib/relical/relical version')"
    # In place: Plesk keeps the extension's row (its id) and stamps the
    # new version and release on it.
    [ "$(module_record)" = "$(printf '%s\t%s\t%s' "$MODULE_ID" "$v" "$rel")" ] \
        || fail "$what: Plesk's record of the extension is '$(module_record)', not id $MODULE_ID with $v release $rel"
    [ "$(kept030)" = "$KEPT030" ] || fail "$what changed the 0.3.0 configuration, the settings mirror, the host key or a key"
    px 'systemctl is-enabled relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer >/dev/null' || fail "$what: the 0.3.0 timers are not enabled"
    [ "$(units030)" = "$UNITS030" ] || fail "$what changed a unit file, a drop-in or a calendar of the 0.3.0 timers: $(diff <(echo "$UNITS030") <(units030))"
    ok "$what: the four 0.3.0 timers and their services (backup, check, archive, escrow) have the unit files byte for byte as before the upgrade, no drop-in, the same calendars"
    jobs_note=$(jobs_units_check "$what" "$ju0" "$zip" "$expect")
    ok "$what: $jobs_note"
    for u in files db mail; do
        listed "$u" > "$WORK/listed-$u-$rel.txt"
    done
    grep -q "^$FILES1" "$WORK/listed-files-$rel.txt" && grep -q "^$DB1" "$WORK/listed-db-$rel.txt" && grep -q "^$MAIL1" "$WORK/listed-mail-$rel.txt" \
        || fail "$what: a backup made by 0.3.0 is no longer listed"
    login admin admin
    l=$(get admin /modules/relical/index.php "$WORK/first-$rel.html")
    [ "$l" = 200 ] || fail "$what: the extension's first page answered $l"
    settings_check "$what" "$shown" "$rel"
    ok "$what: index/settings answers 200 with the saved 0.3.0 settings in its form (whole server, sftp.example.test:2222, u000000-sub1, relical, 14/8/12, 02:15) and the status table of the backup made before it (example.test mail, files, example_wp OK, last success $shown; Plesk configuration OK)"
    px 'plesk bin extension --exec relical cli.php backup --all' > "$WORK/backup-$rel.json" || { cat "$WORK/backup-$rel.json"; fail "$what: backup --all"; }
    if grep -q '"ok": false' "$WORK/backup-$rel.json"; then cat "$WORK/backup-$rel.json"; fail "$what: a unit failed"; fi
    grep -q '"unit": "files"' "$WORK/backup-$rel.json" || fail "$what: backup --all backed up no files"
    px 'rm -f /var/www/vhosts/example.test/httpdocs/relical-test.txt; rm -rf /var/www/vhosts/example.test/restored-*'
    asPanel "restore-run.php $(newId) --admin restore --subscription example.test --unit files --snapshot $FILES1 --path httpdocs/relical-test.txt" > "$WORK/restore-$rel.json" \
        || fail "$what: restoring a file from $FILES1: $(cat "$WORK/restore-$rel.json")"
    [ "$(px "cat /var/www/vhosts/example.test/restored-*-$FILES1/httpdocs/relical-test.txt")" = 'relical docker test file' ] \
        || fail "$what: the file restored from $FILES1 differs"
    px 'cp /var/www/vhosts/example.test/restored-*/httpdocs/relical-test.txt /var/www/vhosts/example.test/httpdocs/ && chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt && rm -rf /var/www/vhosts/example.test/restored-*'
    ok "$what: Plesk records $v release $rel on the same extension (id $MODULE_ID), configuration, mirror, host key and keys unchanged, timers enabled, $FILES1, $DB1 and $MAIL1 still listed, first page 200, a backup runs, a file restores from $FILES1"
}

# raise_release <zip> <out>: the same package with <release> raised by
# one, as the next slice's lab package is stamped.
raise_release() {
    local d=$WORK/next
    rm -rf "$d" && mkdir -p "$d"
    unzip -q "$1" -d "$d"
    sed -i "s#<release>$PKG_RELEASE</release>#<release>$((PKG_RELEASE + 1))</release>#" "$d/meta.xml"
    [ "$(sed -n 's#.*<release>\([^<]*\)</release>.*#\1#p' "$d/meta.xml")" = "$((PKG_RELEASE + 1))" ] || fail "could not raise the release in a copy of the package"
    (cd "$d" && zipdir "$2")
}

regression() {
    lab_names "$NAME-reg" "$NAME"
    say "regression 1. containers, Plesk and 0.3.0 data"
    lab_boot
    lab_data

    say "regression 2. install the 0.3.0 package"
    lab_install "$BASE_ZIP"
    px '/usr/local/lib/relical/relical version' | grep -qF '"version": "0.3.0"' || fail "the core of BASE_ZIP is not 0.3.0"
    MODULE_ID=$(module_record | cut -f1)
    [ "$(module_record)" = "$(printf '%s\t0.3.0\t%s' "$MODULE_ID" "$BASE_RELEASE")" ] || fail "Plesk's record of the 0.3.0 extension: '$(module_record)'"
    ok "$BASE_NAME installed (0.3.0-$BASE_RELEASE)"

    say "regression 3. the 0.3.0 destination"
    lab_destination_030
    UNITS030=$(units030)
    ok "destination saved through the 0.3.0 settings form, host key pinned, connection probe passes"

    say "regression 4. a 0.3.0 backup"
    px 'plesk bin extension --exec relical cli.php backup --all' > "$WORK/backup030.json" || { cat "$WORK/backup030.json"; fail "backup --all with 0.3.0"; }
    for u in mail files db panel-config; do grep -q "\"unit\": \"$u\"" "$WORK/backup030.json" || fail "no $u result from 0.3.0"; done
    if grep -q '"ok": false' "$WORK/backup030.json"; then cat "$WORK/backup030.json"; fail "a unit failed under 0.3.0"; fi
    # snap_id fails unless each is a short id: an empty one would match
    # every listed snapshot in the checks below and in upgrade_check.
    FILES1=$(snap_id files "$WORK/backup030.json")
    DB1=$(snap_id db "$WORK/backup030.json")
    MAIL1=$(snap_id mail "$WORK/backup030.json")
    listed files | grep -q "^$FILES1" || fail "0.3.0 does not list its own files backup $FILES1"
    listed db | grep -q "^$DB1" || fail "0.3.0 does not list its own db backup $DB1"
    listed mail | grep -q "^$MAIL1" || fail "0.3.0 does not list its own mail backup $MAIL1"
    KEPT030=$(kept030)
    # Slice 4 (regression_4): example.test's lock, its sync with its plans
    # and its 0.3.0 plan-items, which the upgrade must leave as they are.
    if [ "$SLICE" -ge 4 ]; then SYNC030=$(sync_state example.test); fi
    ok "0.3.0 backed up mail $MAIL1, files $FILES1, db $DB1 and the Plesk configuration"

    say "regression 5. upgrade to $PKG_VERSION-$PKG_RELEASE"
    # 0.3.0 has no jobs: the upgrade must leave the server without a job
    # record and without the jobs units, whatever it wrote.
    upgrade_check "$ZIP" "$PKG_VERSION" "$PKG_RELEASE" "the upgrade from 0.3.0" none
    for n in $(seq 1 "$SLICE"); do
        if declare -F "regression_$n" >/dev/null; then
            say "regression 5.$n. slice $n"
            "regression_$n"
        fi
    done

    say "regression 6. the next release over this one, in place"
    if [ -n "${NEXT_ZIP:-}" ]; then
        cp -- "$NEXT_ZIP" "$WORK/next.zip"
    else
        raise_release "$ZIP" "$WORK/next.zip"
    fi
    # The regression steps of the slices added jobs over HTTP.
    upgrade_check "$WORK/next.zip" "$PKG_VERSION" "$((PKG_RELEASE + 1))" "$PKG_VERSION-$((PKG_RELEASE + 1)) over $PKG_VERSION-$PKG_RELEASE" jobs
    ok "Plesk upgrades $PKG_VERSION-$PKG_RELEASE to $PKG_VERSION-$((PKG_RELEASE + 1)) in place ($(if [ -n "${NEXT_ZIP:-}" ]; then printf '%s, every stamp raised' "$NEXT_NAME"; else printf 'the package with only meta.xml raised'; fi))"

    lab_step_end
    if [ "${KEEP:-0}" != 1 ] || [[ " $PARTS " == *' fresh '* ]]; then lab_remove; fi
}

# ---------------------------------------------------------------------------
# login_check: logs in through `plesk login` links with a cookie jar, as a
# browser does. A plain link lands on Plesk's home page; a link with
# success_redirect_url opens the extension's first page. A fresh
# administrator's every page carries Plesk's End-User License Agreement
# as a modal (showModal "app/eula") until a person accepts it; the
# script reads the pages with the modal in them and accepts nothing.
login_check() {
    local out code url
    rm -f "$COOKIES/plain"
    out=$(curl -sk -L -c "$COOKIES/plain" -b "$COOKIES/plain" -o "$WORK/landing.html" -w '%{http_code} %{url_effective}' "$(login_link admin)")
    code=${out%% *} url=${out#* }
    [ "$code" = 200 ] || fail "the plain login link ended with HTTP $code at $url"
    [ "${url#"$BASE"}" = /cp/home ] || fail "the plain login link landed on ${url#"$BASE"}, not Plesk's home page /cp/home"
    grep -q 'app\\/eula' "$WORK/landing.html" || fail "Plesk's home page no longer opens the End-User License Agreement for a fresh administrator; TEST-PLAN's lab fact needs a new look"
    rm -f "$COOKIES/link"
    out=$(curl -sk -L -c "$COOKIES/link" -b "$COOKIES/link" -o "$WORK/first.html" -w '%{http_code} %{url_effective}' "$(login_link admin /modules/relical/index.php)")
    code=${out%% *} url=${out#* }
    [ "$code" = 200 ] && [ "${url#"$BASE"}" = /modules/relical/index.php ] || fail "the login link to the extension ended with HTTP $code at $url"
    grep -q '<title>Relical for Plesk' "$WORK/first.html" || fail "the extension's first page is not titled Relical for Plesk"
    grep -q 'app\\/eula' "$WORK/first.html" || fail "the extension's first page no longer carries the End-User License Agreement modal"
    code=$(get link /modules/relical/index.php "$WORK/first-again.html")
    [ "$code" = 200 ] || fail "the extension's first page answered $code to the link's session"
    [ "$(px "plesk bin init_conf --check-configured >/dev/null 2>&1 && echo yes")" = yes ] || fail "Plesk is not initially configured"
    [ "$(px "plesk db -Ne \"select val from misc where param='admin_info_not_required'\"")" = true ] || fail "Plesk asks the administrator for contact details"
    ok "a plain plesk login link lands on /cp/home and one with success_redirect_url on the extension's first page (200, the link's session kept); Plesk is configured and asks for no contact details; every page carries the End-User License Agreement modal for a person to accept"
}

# facts: the trial licence and Plesk's tabs, printed for TEST-PLAN.md
# (fact_try is in lab-lib.sh).
facts() {
    local ip p
    say "fresh facts. the trial licence"
    px 'plesk bin keyinfo --list' > "$WORK/keyinfo.txt" 2>&1 || true
    grep -E '^lim_(cl|dom|domain_aliases|subdom|resellers|date):' "$WORK/keyinfo.txt" | sed 's/^/  /' || true
    ip=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    fact_try "a second subscription" refused "plesk bin subscription --create second.example.test -owner admin -service-plan 'Default Domain' -ip $ip -login seconduser -passwd 'Sec0nd-Pass-x1'" 'no available resources of this type (domains)'
    fact_try "an additional domain in example.test" refused 'plesk bin site --create extra.example.test -webspace-name example.test'
    fact_try "a subdomain of example.test" allowed 'plesk bin subdomain --create sub -domain example.test'
    fact_try "a second customer" refused "plesk bin customer --create cust2 -name 'Customer Two' -passwd 'Cust2-Pass-x9' -email cust2@example.test"
    ok "the trial licence: one domain (a second subscription and an additional domain refused), one customer, subdomains allowed"

    say "fresh facts. tabs on an extension page"
    p=$WORK/tabs
    mkdir -p "$p/htdocs" "$p/plib/controllers" "$p/plib/views/scripts/index"
    printf '<?php\npm_Context::init(%s);\n$application = new pm_Application();\n$application->run();\n' "'relicaltabs'" > "$p/htdocs/index.php"
    cat > "$p/meta.xml" <<'EOX'
<?xml version="1.0" encoding="utf-8"?>
<module>
    <id>relicaltabs</id>
    <name>Relical tabs probe (test only)</name>
    <description>A throwaway extension for the v2 lab: three tabs drawn with renderTabs, and one page that sets tabs but does not draw them. Never install it on a real server.</description>
    <category>other</category>
    <version>1.0.0</version>
    <release>1</release>
    <vendor>Relical test</vendor>
    <plesk_min_version>18.0.55</plesk_min_version>
    <os>unix</os>
</module>
EOX
    cat > "$p/plib/controllers/IndexController.php" <<'EOP'
<?php
class IndexController extends pm_Controller_Action
{
    public function init()
    {
        parent::init();
        $this->view->pageTitle = 'Tabs probe';
        $this->view->tabs = [
            ['title' => 'Overview', 'action' => 'index'],
            ['title' => 'Jobs', 'action' => 'jobs'],
            ['title' => 'Destinations', 'action' => 'destinations'],
        ];
    }
    public function indexAction() {}
    public function jobsAction() {}
    public function destinationsAction() {}
    public function plainAction() {}
}
EOP
    for a in index jobs destinations; do
        printf '<?php echo $this->renderTabs($this->tabs); ?>\n<p id="probe-%s">body of %s</p>\n' "$a" "$a" > "$p/plib/views/scripts/index/$a.phtml"
    done
    printf '<p id="probe-plain">tabs set, renderTabs not called</p>\n' > "$p/plib/views/scripts/index/plain.phtml"
    (cd "$p" && zipdir "$WORK/tabs.zip")
    docker cp "$WORK/tabs.zip" "$P:/root/relicaltabs.zip"
    px 'plesk bin extension -i /root/relicaltabs.zip' > "$WORK/tabs-install.txt" 2>&1 || { cat "$WORK/tabs-install.txt"; fail "installing the tabs probe"; }
    login admin tabs
    local code
    for a in jobs plain; do
        code=$(curl -sk -b "$COOKIES/tabs" -c "$COOKIES/tabs" -o "$WORK/tabs-$a.html" -w '%{http_code}' "$BASE/modules/relicaltabs/index.php/index/$a")
        [ "$code" = 200 ] || fail "the tabs probe's $a page answered $code: $(px 'tail -n 5 /var/log/plesk/panel.log')"
    done
    printf 'fact: the markup renderTabs draws on index/jobs:\n'
    tr '\n' ' ' < "$WORK/tabs-jobs.html" | grep -o '<div[^>]*class="[^"]*tabs[^"]*".\{0,1200\}' | head -n 1 | sed 's/>[[:space:]]*</>\n</g' | grep -v '^[[:space:]]*$' | sed 's/^/  /' | head -n 40 || true
    # Pinned: an empty <div class="tabs">, filled by Plesk's JavaScript
    # (Jsw.bar.Tabs) from a JSON list of the tabs, the current action's
    # tab marked "containerCls":"active"; without renderTabs no tabs are
    # drawn in the HTML.
    tr '\n' ' ' < "$WORK/tabs-jobs.html" > "$WORK/tabs-jobs.txt"
    grep -q '<div id="pm-bar-[0-9a-f]*" class="tabs">[[:space:]]*</div>' "$WORK/tabs-jobs.txt" || fail "renderTabs no longer draws an empty div.tabs"
    grep -q 'new Jsw.bar.Tabs(' "$WORK/tabs-jobs.txt" || fail "renderTabs no longer fills the tabs with Jsw.bar.Tabs"
    grep -q '"href":"\\/modules\\/relicaltabs\\/index.php\\/index\\/jobs","containerCls":"active","title":"Jobs"' "$WORK/tabs-jobs.txt" || fail "the current action's tab is not the one marked active"
    grep -q '"containerCls":"","title":"Overview"' "$WORK/tabs-jobs.txt" || fail "another tab is not drawn inactive"
    ! grep -q -E 'class="tabs"|Jsw\.bar\.Tabs' "$WORK/tabs-plain.html" || fail "a page that sets tabs without renderTabs draws them"
    grep -q '"tabs":\[{"title":"Overview","action":"index"}' "$WORK/tabs-plain.html" || fail "a page that sets tabs without renderTabs no longer carries them in its page data"
    printf 'fact: a page that sets $this->view->tabs without renderTabs draws no div.tabs and no Jsw.bar.Tabs; the list appears only in the page data ("tabs":[...])\n'

    px 'plesk bin extension -u relicaltabs' >/dev/null 2>&1 || fail "removing the tabs probe"
    ok "tabs facts printed; the tabs probe is removed"
}

# ---------------------------------------------------------------------------
# Slice 1: one job, end to end (plan "Relical for Plesk v2: the build in
# slices", slice 1; TEST-PLAN.md, "v2 slice 1: the lab run").

M=/modules/relical/index.php
# The SFTP user's folder in the SFTP containers: a destination's folder is
# "relical" unless a check names relical2 or relical3 (LAB_SFTP_USER), so
# a subscription's repository is $SREPO/<subscription>.
SREPO=/home/u000000-sub1/relical
W=/var/www/vhosts/example.test
SQL='mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)"'
DUMP='mysqldump -uadmin -p"$(cat /etc/psa/.psa.shadow)" --skip-comments --skip-dump-date'

# sftp_other <alias>: a second SFTP container on the set's network, another
# host (<alias>) with its own host key, and the user, folders and port of
# the first. Named <set>-sftp2 and removed with the set.
sftp_other() {
    local id name=${P%-plesk}-sftp2
    if docker container inspect "$name" >/dev/null 2>&1; then fail "already there: $name"; fi
    id=$(docker create --name "$name" --label "relical.lab=$LAB" --network "$NET" --network-alias "$1" \
        "$LAB_SFTP_IMAGE" "$LAB_SFTP_USER")
    LAB_MADE_C+=" $id"
    docker cp "$WORK/sftp.d" "$id:/etc/sftp.d"
    docker start "$id" >/dev/null
    SFTP2=$name
    timeout 60 bash -c "until docker exec $name test -s /etc/ssh/ssh_host_ed25519_key.pub; do sleep 1; done" || fail "$name made no host key"
}

# sftp_authorize <sftp container>: puts the server's public key into the
# SFTP user's authorized_keys there, as the administrator does by hand.
sftp_authorize() {
    local pub
    pub=$(px 'cat /etc/relical/ssh/id_ed25519.pub')
    [ -n "$pub" ] || fail "the server has no public key"
    docker exec "$1" sh -c "mkdir -p /home/u000000-sub1/.ssh && echo '$pub' > /home/u000000-sub1/.ssh/authorized_keys && chown -R 1001:1001 /home/u000000-sub1/.ssh && chmod 700 /home/u000000-sub1/.ssh && chmod 600 /home/u000000-sub1/.ssh/authorized_keys"
}

# host_fp <sftp container>: the SHA256 fingerprint of its ed25519 host key.
host_fp() { docker exec "$1" ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}'; }

# dest_record <name>: the id of the one destination record named <name>.
dest_record() {
    local id
    id=$(px 'for f in /etc/relical/destinations/d*.json; do [ -e "$f" ] && cat "$f" && echo; done' \
        | jq -rs --arg n "$1" '[.[] | select(.name == $n) | .id] | if length == 1 then .[0] else empty end')
    [[ $id =~ ^d[1-9][0-9]*$ ]] || fail "no single destination record is named '$1': $(px 'ls -l /etc/relical/destinations')"
    printf '%s' "$id"
}

# add_destination <sftp container> <host> <name> [<folder>]: adds an SFTP
# destination over HTTP as Add a destination does: Check host key
# (op=scan), Test connection of the values as typed (op=test, type sftp),
# then Save (Destination type SFTP server), which tests again and stores
# the record with the checked key. <folder> is the Folder, relical by
# default (relical2 and relical3 are the SFTP user's too, LAB_SFTP_USER).
# Sets DEST_ID. The session is the cookie jar "admin". The page is read
# as slice 3 draws it (FIX_PL destform, preset, hostkey) and the
# Destinations list after Save (destlist); the record has no "preset"
# key. With DEST_OLD=1 the page is an earlier package's, which posts
# neither a Destination type nor a test's type (both read as SFTP) and
# posts its Preset select (None, as a browser leaves it) when it has
# one, and the record it writes keeps "preset" when it posted one: the
# upgrade part's starting point.
add_destination() {
    local box=$1 host=$2 name=$3 folder=${4:-relical} fp out preset=() type=() ttype=()
    sftp_authorize "$box"
    [ "$(get admin "$M/index/destination-add" "$WORK/dest-add.html")" = 200 ] || fail "Add a destination answered no 200"
    grep -qF "$(px 'cut -d" " -f2 /etc/relical/ssh/id_ed25519.pub')" "$WORK/dest-add.html" || fail "Add a destination does not show this server's public key"
    if [ "${DEST_OLD:-0}" = 1 ]; then
        if grep -q 'name="dest_preset"' "$WORK/dest-add.html"; then preset=(dest_preset=none); fi
    else
        fix_check destform "$WORK/dest-add.html"
        fix_check preset "$WORK/dest-add.html"
        fix_check hostkey "$WORK/dest-add.html"
        type=(dest_type=sftp) ttype=(type=sftp)
    fi
    post admin "$M/index/destination-check" "$WORK/dest-add.html" "op=scan&host=$host&port=2222" > "$WORK/dest-scan.json"
    fp=$(jq -r 'select(.ok) | .fingerprint' "$WORK/dest-scan.json")
    [ -n "$fp" ] && [ "$fp" = "$(host_fp "$box")" ] || fail "Check host key of $host: $(cat "$WORK/dest-scan.json"), not $(host_fp "$box")"
    postForm admin "$M/index/destination-check" "$WORK/dest-add.html" op=test "${ttype[@]}" id= "host=$host" port=2222 user=u000000-sub1 "path=$folder" "fingerprint=$fp" > "$WORK/dest-test.json"
    jt "$WORK/dest-test.json" '.ok == true' || fail "Test connection of $host:$folder as typed: $(cat "$WORK/dest-test.json")"
    out=$(postForm admin "$M/index/destination-add" "$WORK/dest-add.html" "dest_name=$name" "${type[@]}" "${preset[@]}" "dest_host=$host" dest_port=2222 \
        dest_user=u000000-sub1 "dest_path=$folder" "dest_fingerprint=$fp")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/destinations"' <<<"$out" || fail "Save on Add a destination did not store $host:$folder: $(head -c 600 <<<"$out")"
    [ "${DEST_OLD:-0}" = 1 ] || msg_page admin "$M/index/destinations" "$WORK/dests.html" "Destination $name saved; test OK." "'saved' on the Destinations tab after Save on Add a destination"
    DEST_ID=$(dest_record "$name")
    [ "$(px "stat -c %a:%U /etc/relical/destinations/$DEST_ID.json /etc/relical/ssh/known_hosts.$DEST_ID" | sort -u)" = 600:root ] || fail "the record or its known_hosts file is not 0600 root"
    px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e --arg h "$host" --arg f "$folder" '.type == "sftp" and .sftp.host == $h and .sftp.port == 2222 and .sftp.user == "u000000-sub1" and .sftp.path == $f' >/dev/null \
        || fail "the record of $DEST_ID is not the SFTP server $host, port 2222, u000000-sub1, folder $folder: $(px "cat /etc/relical/destinations/$DEST_ID.json")"
    if [ "${#preset[@]}" -gt 0 ]; then
        px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e '.preset == "none"' >/dev/null || fail "the earlier package's record of $DEST_ID has no preset 'none': $(px "cat /etc/relical/destinations/$DEST_ID.json")"
    else
        px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e 'has("preset") | not' >/dev/null || fail "the record of $DEST_ID has a 'preset' key: $(px "cat /etc/relical/destinations/$DEST_ID.json")"
    fi
    px "ssh-keygen -lf /etc/relical/ssh/known_hosts.$DEST_ID" | grep -qF "$fp" || fail "known_hosts.$DEST_ID does not pin $fp"
    [ "$(get admin "$M/index/destinations" "$WORK/dests.html")" = 200 ] && grep -qF "$name" "$WORK/dests.html" || fail "the Destinations tab does not list $name"
    [ "${DEST_OLD:-0}" = 1 ] || fix_check destlist "$WORK/dests.html"
    [ "$(get admin "$M/index/destination?id=$DEST_ID" "$WORK/dest-page.html")" = 200 ] || fail "the page of $DEST_ID"
    if [ "${DEST_OLD:-0}" != 1 ]; then
        fix_check preset "$WORK/dest-page.html"
        fix_check hostkey "$WORK/dest-page.html"
    fi
    post admin "$M/index/destination-check" "$WORK/dest-page.html" "op=probe&id=$DEST_ID" > "$WORK/dest-probe.json"
    jt "$WORK/dest-probe.json" '.ok == true' || fail "Test connection of $DEST_ID: $(cat "$WORK/dest-probe.json")"
    px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e '.last_test.ok == true' >/dev/null || fail "$DEST_ID does not keep its passed test"
}

# add_folder_destination <name> <path>: adds a folder on this server over
# HTTP as Add a destination does (SCREENS-3 4a, 4d): Test connection with
# type folder and the Path (op=test), then Save with Destination type A
# folder on this server and the Path, which tests again. Sets DEST_ID.
# The session is the cookie jar "admin". The record is the folder type
# with that path and no known_hosts file; its page's Test connection
# passes and is kept as its last test.
add_folder_destination() {
    local name=$1 path=$2 out
    [ "$(get admin "$M/index/destination-add" "$WORK/dest-add.html")" = 200 ] || fail "Add a destination answered no 200"
    fix_check destform "$WORK/dest-add.html"
    postForm admin "$M/index/destination-check" "$WORK/dest-add.html" op=test type=folder id= "path=$path" > "$WORK/dest-test.json"
    jt "$WORK/dest-test.json" '.ok == true' || fail "Test connection of the folder $path as typed: $(cat "$WORK/dest-test.json")"
    out=$(postForm admin "$M/index/destination-add" "$WORK/dest-add.html" "dest_name=$name" dest_type=folder "dest_folder_path=$path")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/destinations"' <<<"$out" || fail "Save on Add a destination did not store the folder $path: $(head -c 600 <<<"$out")"
    DEST_ID=$(dest_record "$name")
    [ "$(px "stat -c %a:%U /etc/relical/destinations/$DEST_ID.json")" = 600:root ] || fail "the record of $DEST_ID is not 0600 root"
    px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e --arg p "$path" '.type == "folder" and .folder == {"path": $p} and (has("sftp") | not) and (has("preset") | not)' >/dev/null \
        || fail "the record of $DEST_ID is not the folder $path: $(px "cat /etc/relical/destinations/$DEST_ID.json")"
    px "test ! -e /etc/relical/ssh/known_hosts.$DEST_ID" || fail "the folder destination $DEST_ID has a known_hosts file"
    [ "$(get admin "$M/index/destinations" "$WORK/dests.html")" = 200 ] && grep -qF "$name" "$WORK/dests.html" || fail "the Destinations tab does not list $name"
    fix_check destlist "$WORK/dests.html"
    [ "$(get admin "$M/index/destination?id=$DEST_ID" "$WORK/dest-page.html")" = 200 ] || fail "the page of $DEST_ID"
    post admin "$M/index/destination-check" "$WORK/dest-page.html" "op=probe&id=$DEST_ID" > "$WORK/dest-probe.json"
    jt "$WORK/dest-probe.json" '.ok == true' || fail "Test connection of $DEST_ID: $(cat "$WORK/dest-probe.json")"
    px "cat /etc/relical/destinations/$DEST_ID.json" | jq -e '.last_test.ok == true' >/dev/null || fail "$DEST_ID does not keep its passed test"
}

# repo_files <sftp container>: every snapshot file in every repository
# under $SREPO there, the ground truth of what was written and removed.
repo_files() { docker exec "$1" sh -c "find $SREPO -path '*/snapshots/*' -type f | sort"; }
# service_ran <backup|check>: start relical-<command>.service by hand
# (the night's backup --all, or the weekly check --all) and prove that
# relical itself ran <command> --all to its end and exited 0. `systemctl
# start` returning 0 and Result=success prove neither: systemd reports
# both when ConditionPathExists= skipped the run without starting
# relical, and when relical exited 4 (stopped, SuccessExitStatus=). So
# the unit must have started a new main process (a new invocation and a
# new ExecMainStartTimestampMonotonic), its condition must have held,
# that process must have exited 0, and the run log must hold that
# process's start line for <command> --all and its end line with code 0.
service_prop() { px "systemctl show -p $2 --value $1"; }
service_ran() {
    local c=$1 u=relical-$1.service log=/var/lib/relical/relical.log inv0 t0 n0 inv t1 pid
    inv0=$(service_prop "$u" InvocationID)
    t0=$(service_prop "$u" ExecMainStartTimestampMonotonic)
    n0=$(px "if [ -f $log ]; then wc -l < $log; else echo 0; fi")
    px "systemctl start $u" || fail "$u failed: $(px "journalctl -u $u --no-pager -n 30")"
    inv=$(service_prop "$u" InvocationID)
    t1=$(service_prop "$u" ExecMainStartTimestampMonotonic)
    pid=$(service_prop "$u" ExecMainPID)
    [ -n "$inv" ] && [ "$inv" != "$inv0" ] || fail "$u started no new invocation (InvocationID '$inv', before '$inv0')"
    [ "$(service_prop "$u" ConditionResult)" = yes ] || fail "$u was skipped: a start condition failed ($(px "systemctl show -p ConditionResult -p ConditionTimestamp $u | tr '\n' ' '"))"
    [ "$t1" != "$t0" ] && [ "$t1" != 0 ] || fail "$u started no process (ExecMainStartTimestampMonotonic '$t1', before '$t0')"
    [ "$(service_prop "$u" ExecMainStatus)" = 0 ] || fail "relical $c --all exited $(service_prop "$u" ExecMainStatus), not 0: $(px "journalctl _SYSTEMD_INVOCATION_ID=$inv --no-pager -o cat | tail -n 30")"
    [ "$(service_prop "$u" Result)" = success ] || fail "$u did not succeed (Result $(service_prop "$u" Result))"
    [[ $pid =~ ^[1-9][0-9]*$ ]] || fail "$u names no main process (ExecMainPID '$pid')"
    px "tail -n +$((n0 + 1)) $log" | jq -se --argjson pid "$pid" --arg c "$c" '
        (map(.event == "start" and .command == $c and .pid == $pid and (.args | index("--all") != null)) | index(true)) as $s
        | $s != null and (.[$s + 1:] | any(.event == "end" and .command == $c and .code == 0))' >/dev/null \
        || fail "the run log holds no start and end (code 0) of $c --all by process $pid: $(px "tail -n +$((n0 + 1)) $log" | head -c 1500)"
}
backup_all_ran() { service_ran backup; }
# job_snaps / plain_snaps: example.test's snapshots of job $JOB, and those
# of no job, as the core lists them (JSON).
job_snaps() { px "$R snapshots --subscription example.test --job $JOB"; }
plain_snaps() { px "$R snapshots --subscription example.test"; }
ids() { jq -r '.[].id' | LC_ALL=C sort; }
# count <unit tag>: the snapshots on stdin that carry the tag.
count() { jq --arg t "$1" '[.[] | select(.tags | index($t))] | length'; }
# far_runs: sets RUNS_POST to Add a job's Run this job fields as a
# browser posts them (every field of the row, the chosen form's own among
# them, SCREENS-3 6e) and RUNS_WEEKDAY to their day: weekly, three days
# after the container's today, at 01:00, so the jobs timer never starts
# the job while these checks press Run now and count its copies.
far_runs() {
    RUNS_WEEKDAY=$(px 'date -d "+3 days" +%A' | tr '[:upper:]' '[:lower:]')
    [[ $RUNS_WEEKDAY =~ ^(mon|tues|wednes|thurs|fri|satur|sun)day$ ]] || fail "the container's day in three days: '$RUNS_WEEKDAY'"
    runs_post weekly "$RUNS_WEEKDAY" 01:00
}
# repo_ids: the snapshot ids of example.test's repository at the SFTP
# container, read from its files.
repo_ids() { docker exec "$SFTP" sh -c "ls $SREPO/example.test/snapshots" | LC_ALL=C sort; }

# run_now <n>: presses Run now on the job's page and waits until the run
# and the forget it runs after its backups have recorded results, each OK.
run_now() {
    local t page=$WORK/job-run-$1.html state end=$((SECONDS + 900))
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    [ "$(get admin "$M/jobs/edit?id=$JOB" "$page")" = 200 ] || fail "the job's page"
    grep -q "name=\"job_id\" value=\"$JOB\"" "$page" && grep -qF 'Run now' "$page" || fail "the job's page has no Run now"
    postForm admin "$M/jobs/run" "$page" "job_id=$JOB" > "$WORK/run-$1.json"
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$JOB"'"' "$WORK/run-$1.json" || fail "Run now $1: $(cat "$WORK/run-$1.json")"
    until state=$(px "systemctl show -p ActiveState --value relical-job-$JOB.service") \
        && [ "$state" != active ] && [ "$state" != activating ] && [ "$state" != deactivating ] \
        && px "$R status --job $JOB" | jq -e --arg t "$t" '.["example.test"].repository.forget.time >= $t' >/dev/null 2>&1; do
        [ "$state" != failed ] || fail "Run now $1: relical-job-$JOB.service failed: $(px "journalctl -u relical-job-$JOB.service --no-pager -n 30")"
        [ $SECONDS -lt $end ] || fail "Run now $1 did not finish in 15 minutes: $(px "$R status --job $JOB")"
        sleep 3
    done
    px "$R status --job $JOB" > "$WORK/status-$1.json"
    jq -e --arg t "$t" --arg j "$JOB" '.["example.test"] | [.files.backup, .["db:example_wp"].backup, .repository.forget] | all(.ok == true and .time >= $t and .job == $j)' "$WORK/status-$1.json" >/dev/null \
        || fail "Run now $1: a result is missing, failed or older than the run: $(cat "$WORK/status-$1.json")"
}

# settings_030: saves the 0.3.0 settings through the 0.3.0 page (now at
# index/settings) to the SFTP container, pins its host key in the 0.3.0
# known_hosts and runs the 0.3.0 connection probe.
settings_030() {
    local fp
    [ "$(get admin "$M/index/settings" "$WORK/settings.html")" = 200 ] || fail "the 0.3.0 settings page at index/settings"
    post admin "$M/index/settings" "$WORK/settings.html" "$FORM030" | grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/settings"' \
        || fail "saving the 0.3.0 settings did not redirect to index/settings"
    px 'plesk bin extension --exec relical hostkey.php scan' > "$WORK/scan.json"
    fp=$(sed -n 's/.*"fingerprint":"\([^"]*\)".*/\1/p' "$WORK/scan.json")
    [ "$fp" = "$(host_fp "$SFTP")" ] || fail "scanned fingerprint '$fp' differs from the server's"
    px "plesk bin extension --exec relical hostkey.php trust $fp" | grep -q '"ok":true' || fail "trusting the scanned key"
    px 'plesk bin extension --exec relical probe.php' | grep -q '"ok":true' || fail "the 0.3.0 connection probe"
}

# restore_wait <post answer> <what>: waits for the restore a form started
# and prints its id once it is done.
restore_wait() {
    local id
    id=$(grep -o '[0-9]\{14\}-[0-9a-f]\{24\}' "$1" | head -n 1)
    [ -n "$id" ] && grep -q 'restore\\/status' "$1" || fail "$2: the form did not start the restore: $(cat "$1")"
    timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $id' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 3; done" \
        || fail "$2 did not finish: $(asPanel "restore-result.php $id")"
    asPanel "restore-result.php $id" | grep -q '"state":"done"' || fail "$2: $(asPanel "restore-result.php $id")"
    printf '%s\n' "$id"
}

# regression_1: on the server upgraded from 0.3.0, a v2 destination on
# another SFTP host is added and trusted; the 0.3.0 configuration keeps
# every value (only the destination's entry is added), the 0.3.0 host key
# file, settings and keys are untouched, the timer is unchanged, and the
# 0.3.0 backup still runs to the 0.3.0 destination and nothing to the new one.
regression_1() {
    local before files
    px 'cat /etc/relical/config.json' > "$WORK/config-before.json"
    before=$(px 'cd /etc/relical && sha256sum panel-settings.json ssh/known_hosts ssh/id_ed25519 ssh/id_ed25519.pub && find keys -type f -exec sha256sum {} + | LC_ALL=C sort')
    sftp_other sftp2.example.test
    login admin admin
    add_destination "$SFTP2" sftp2.example.test 'Second host'
    px 'cat /etc/relical/config.json' > "$WORK/config-after.json"
    [ "$(jq -S "del(.destinations.$DEST_ID)" "$WORK/config-after.json")" = "$(jq -S . "$WORK/config-before.json")" ] \
        || fail "adding $DEST_ID changed more of the 0.3.0 configuration than its own entry: $(diff <(jq -S . "$WORK/config-before.json") <(jq -S . "$WORK/config-after.json"))"
    jt "$WORK/config-after.json" '.default_destination == "storagebox" and (.destinations | keys_unsorted) == ["storagebox", "'"$DEST_ID"'"] and (has("jobs") | not)' \
        || fail "the configuration after adding $DEST_ID: $(jq -c '{default_destination, d: (.destinations | keys_unsorted), jobs}' "$WORK/config-after.json")"
    jt "$WORK/config-after.json" '.destinations.storagebox.sftp_args | contains("UserKnownHostsFile=/etc/relical/ssh/known_hosts ")' || fail "the 0.3.0 destination no longer uses the 0.3.0 known_hosts"
    jt "$WORK/config-after.json" '.destinations.'"$DEST_ID"'.sftp_args | contains("UserKnownHostsFile=/etc/relical/ssh/known_hosts.'"$DEST_ID"' ")' || fail "$DEST_ID does not use its own known_hosts"
    [ "$(px 'cd /etc/relical && sha256sum panel-settings.json ssh/known_hosts ssh/id_ed25519 ssh/id_ed25519.pub && find keys -type f -exec sha256sum {} + | LC_ALL=C sort')" = "$before" ] \
        || fail "adding $DEST_ID changed the 0.3.0 settings mirror, host key file or keys"
    [ "$(units030)" = "$UNITS030" ] || fail "adding $DEST_ID changed a unit file or a calendar of the 0.3.0 timers"
    px 'plesk bin extension --exec relical cli.php backup --all' > "$WORK/backup-reg1.json" || { cat "$WORK/backup-reg1.json"; fail "backup --all after $DEST_ID was trusted"; }
    if grep -q '"ok": false' "$WORK/backup-reg1.json"; then cat "$WORK/backup-reg1.json"; fail "a unit failed after $DEST_ID was trusted"; fi
    for u in mail files db panel-config; do grep -q "\"unit\": \"$u\"" "$WORK/backup-reg1.json" || fail "no $u result after $DEST_ID was trusted"; done
    files=$(snap_id files "$WORK/backup-reg1.json")
    listed files | grep -q "^$files" || fail "0.3.0 does not list the files backup $files made after $DEST_ID was trusted"
    [ -z "$(docker exec "$SFTP2" sh -c "find $SREPO -mindepth 1 | head -n 1")" ] || fail "the 0.3.0 backup wrote to the new destination: $(docker exec "$SFTP2" find $SREPO | head)"
    screen_require index/destination-add index/destination
    ok "destination $DEST_ID on sftp2.example.test added over HTTP (host key checked, tested, its own known_hosts.$DEST_ID); config.json gained only its entry, storagebox stays the default with the 0.3.0 known_hosts; settings, host key file, keys and the 0.3.0 timers' units unchanged; backup --all ran (files $files listed) and wrote nothing to $DEST_ID"

    say "regression 5.1.2. the 0.3.0 night and weekly check, before a job"
    night030 reg0
    jt "$WORK/report-reg0.json" '.failed == 0 and .ok > 0 and (has("jobs") | not)' || fail "the 0.3.0 report before a job: $(jq -c 'del(.rows)' "$WORK/report-reg0.json")"
    ok "relical-backup.service and relical-check.service each ran relical ($NIGHT_NOTE); the 0.3.0 report has $(jq .ok "$WORK/report-reg0.json") OK rows, 0 failed, $(jq '.warnings | length' "$WORK/report-reg0.json") warnings and no jobs part"

    say "regression 5.1.3. a job beside 0.3.0 in its repository, Run now"
    regression_1_job

    say "regression 5.1.4. the 0.3.0 night and weekly check with the job"
    regression_1_night

    say "regression 5.1.5. a subscription outside the 0.3.0 scope"
    regression_1_outside

    # The next release must keep the new destinations and the job too.
    KEPT030=$(kept030)
}

# night_jobs_snaps: the ids of example.test's copies of the jobs night030
# watches (NIGHT_JOBS, or else JOB), sorted.
night_jobs_snaps() {
    local j
    for j in ${NIGHT_JOBS:-${JOB:-}}; do snaps_of "$j"; done | LC_ALL=C sort
}

# night030 <name>: the night's backup and the weekly check of the 0.3.0
# server, started by hand as their timers start them (service_ran). The
# backup's new 0.3.0 copies and what its retention removed are read from
# the repository (`relical snapshots` of the copies of no job before and
# after, and the snapshot files at the SFTP container), never from exit
# codes: each unit (mail, files, example_wp) gains one copy and keeps the
# oldest and newest of the day (retained030), a job's copies all stay, the
# repository holds the 0.3.0 copies and the job's and nothing else, and
# the check changes no snapshot. Keeps the 0.3.0 copies before and after
# ($WORK/plain-<name>-{0,1}.json), the report ($WORK/report-<name>.json)
# and a line for the ok in NIGHT_NOTE.
night030() {
    local jobs0 new before
    plain_snaps > "$WORK/plain-$1-0.json"
    jobs0=$(night_jobs_snaps)
    [ "$(repo_ids)" = "$(cat <(ids < "$WORK/plain-$1-0.json") <(printf '%s' "$jobs0" | sed '/^$/d') | LC_ALL=C sort)" ] \
        || fail "before the night ($1) example.test's repository holds snapshots that are neither 0.3.0's nor the job's"
    service_ran backup
    plain_snaps > "$WORK/plain-$1-1.json"
    new=$(comm -13 <(ids < "$WORK/plain-$1-0.json") <(ids < "$WORK/plain-$1-1.json"))
    [ "$(grep -c . <<<"$new")" = 3 ] || fail "the night ($1) added $(grep -c . <<<"$new") 0.3.0 copies to example.test's repository, not 3 (mail, files, example_wp)"
    [ "$(jq -r --argjson n "$(jq -R . <<<"$new" | jq -s .)" '[.[] | select(.id as $i | $n | index($i)) | .tags | map(select(. == "mail" or . == "files" or . == "db:example_wp")) | .[]] | sort | join(" ")' "$WORK/plain-$1-1.json")" = 'db:example_wp files mail' ] \
        || fail "the night ($1) did not add exactly one 0.3.0 copy of mail, files and example_wp: $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/plain-$1-1.json")"
    jq -s 'add | unique_by(.id)' "$WORK/plain-$1-0.json" "$WORK/plain-$1-1.json" > "$WORK/plain-$1-all.json"
    [ "$(ids < "$WORK/plain-$1-1.json")" = "$(retained030 "$WORK/plain-$1-all.json")" ] \
        || fail "after the night ($1) the 0.3.0 copies are not those from before and the night's, thinned by the 0.3.0 retention to the oldest and newest of each unit: before $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/plain-$1-0.json"), after $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/plain-$1-1.json")"
    if [ -n "$jobs0" ]; then
        [ "$(night_jobs_snaps)" = "$jobs0" ] || fail "the night ($1) removed or added a copy of the jobs ${NIGHT_JOBS:-$JOB}: before $jobs0, after $(night_jobs_snaps)"
    fi
    before=$(repo_ids)
    [ "$before" = "$(cat <(ids < "$WORK/plain-$1-1.json") <(printf '%s' "$jobs0" | sed '/^$/d') | LC_ALL=C sort)" ] \
        || fail "after the night ($1) example.test's repository holds snapshots that are neither 0.3.0's nor the job's"
    service_ran check
    [ "$(repo_ids)" = "$before" ] || fail "the weekly check ($1) changed the snapshots of example.test's repository"
    px "$R report" > "$WORK/report-$1.json" || fail "relical report ($1): $(head -c 600 "$WORK/report-$1.json")"
    NIGHT_NOTE="backup --all and check --all each to its end with exit 0; the 0.3.0 copies $(jq length "$WORK/plain-$1-0.json") before, 3 new, $(jq length "$WORK/plain-$1-1.json") after, the oldest and newest of each unit"
    if [ -n "$jobs0" ]; then NIGHT_NOTE+=", the $(wc -l <<<"$jobs0") copies of ${NIGHT_JOBS:-$JOB} all kept (--keep-tag relical-job)"; fi
    NIGHT_NOTE+="; the check changed no snapshot"
}

# regression_1_job: on the upgraded 0.3.0 server, a destination on the
# 0.3.0 host, user and path (so the job's copies and the 0.3.0 copies
# share example.test's repository, as they do when both write to one
# place) and a job of Website files and Databases to it, added over HTTP;
# Run now. The 0.3.0 configuration keeps every value (only the
# destination and the job are added), the 0.3.0 timers' units are
# unchanged, and the job's run and its forget leave every 0.3.0 copy.
regression_1_job() {
    local out p0
    px 'cat /etc/relical/config.json' > "$WORK/config-job-0.json"
    add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    D030=$DEST_ID
    [ "$(get admin "$M/jobs/add" "$WORK/job-add-reg.html")" = 200 ] || fail "Add job on the upgraded server"
    far_runs
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add-reg.html" 'job_name=Website backup' job_back_up=parts 'job_sources[]=files' 'job_sources[]=db' job_covers=server job_leave_out_logs=1 \
        "job_destination=$D030" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0)
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Add job on the upgraded server did not save: $(head -c 600 <<<"$out")"
    JOB=j1
    px 'cat /etc/relical/config.json' > "$WORK/config-job-1.json"
    [ "$(jq -S "del(.destinations.$D030, .jobs)" "$WORK/config-job-1.json")" = "$(jq -S . "$WORK/config-job-0.json")" ] \
        || fail "the destination and the job changed more of the 0.3.0 configuration than their own entries: $(diff <(jq -S . "$WORK/config-job-0.json") <(jq -S . "$WORK/config-job-1.json"))"
    jt "$WORK/config-job-1.json" '.default_destination == "storagebox" and .destinations.'"$D030"'.repository == .destinations.storagebox.repository
        and (.jobs | length) == 1 and .jobs[0].id == "j1" and .jobs[0].sources == ["files", "db"] and .jobs[0].destination == "'"$D030"'"
        and .jobs[0].runs == {"every": "weekly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "'"$RUNS_WEEKDAY"'", "month_day": ""}
        and .jobs[0].keep == {"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0, "everything": false}' \
        || fail "config.json after the job: $(jq -c '{default_destination, r: [.destinations[].repository], jobs}' "$WORK/config-job-1.json")"
    px '/opt/psa/admin/sbin/modules/relical/relical-root inventory.php' > "$WORK/inventory-reg-job.json" || fail "inventory.php: $(head -c 600 "$WORK/inventory-reg-job.json")"
    jt "$WORK/inventory-reg-job.json" '.subscriptions[] | select(.name == "example.test") | (.features | index("files") != null and index("mail") != null) and (.jobs | map(.id)) == ["j1"]' \
        || fail "the inventory with the 0.3.0 settings and the job: $(jq -c '[.subscriptions[] | {name, features, jobs}]' "$WORK/inventory-reg-job.json")"
    [ "$(units030)" = "$UNITS030" ] || fail "the job changed a unit file or a calendar of the 0.3.0 timers"
    plain_snaps > "$WORK/plain-job-0.json"
    p0=$(ids < "$WORK/plain-job-0.json")
    run_now reg
    job_snaps > "$WORK/job-snaps-reg.json"
    [ "$(count files < "$WORK/job-snaps-reg.json")" = 1 ] && [ "$(count db:example_wp < "$WORK/job-snaps-reg.json")" = 1 ] && [ "$(jq length "$WORK/job-snaps-reg.json")" = 2 ] \
        || fail "Run now on the upgraded server did not leave one job copy of each: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/job-snaps-reg.json")"
    jq -e 'all(.[]; (.tags | index("job:j1")) and (.tags | index("relical-job")))' "$WORK/job-snaps-reg.json" >/dev/null || fail "a job copy lacks the tag job:j1 or relical-job"
    [ "$(plain_snaps | ids)" = "$p0" ] || fail "Run now and the job's forget removed or added a 0.3.0 copy: $(diff <(echo "$p0") <(plain_snaps | ids))"
    [ "$(repo_ids)" = "$(cat <(echo "$p0") <(ids < "$WORK/job-snaps-reg.json") | LC_ALL=C sort)" ] || fail "example.test's repository holds other snapshots than the 0.3.0 copies and the job's two"
    # Two more job copies of each, without the job's forget, so that each
    # job group holds three copies made on one day: the 0.3.0 retention
    # (Daily 14, Weekly 8, Monthly 12, grouped by tags) would remove the
    # middle one of each, so the night's forget leaves them all only
    # through --keep-tag relical-job (as slice 1.6 does on a fresh server).
    for n in 1 2; do
        px "$R backup --job j1 --no-forget" > "$WORK/bjob-reg-$n.json" || { cat "$WORK/bjob-reg-$n.json"; fail "backup --job j1 --no-forget $n on the upgraded server"; }
        jt "$WORK/bjob-reg-$n.json" 'all(.[]; .ok == true) and all(.[]; .action != "forget")' || fail "backup --job j1 --no-forget $n on the upgraded server: $(cat "$WORK/bjob-reg-$n.json")"
    done
    job_snaps > "$WORK/job-snaps-reg.json"
    [ "$(count files < "$WORK/job-snaps-reg.json")" = 3 ] && [ "$(count db:example_wp < "$WORK/job-snaps-reg.json")" = 3 ] && [ "$(jq length "$WORK/job-snaps-reg.json")" = 6 ] \
        || fail "three job copies of each expected on the upgraded server: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/job-snaps-reg.json")"
    [ "$(retained030 "$WORK/job-snaps-reg.json" | wc -l)" = 4 ] \
        || fail "the job's copies are not three of each made on one day, which the 0.3.0 retention without --keep-tag relical-job would thin to two: $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/job-snaps-reg.json")"
    [ "$(plain_snaps | ids)" = "$p0" ] || fail "backup --job j1 --no-forget removed or added a 0.3.0 copy: $(diff <(echo "$p0") <(plain_snaps | ids))"
    [ "$(repo_ids)" = "$(cat <(echo "$p0") <(ids < "$WORK/job-snaps-reg.json") | LC_ALL=C sort)" ] || fail "example.test's repository holds other snapshots than the 0.3.0 copies and the job's six"
    ok "destination $D030 on the 0.3.0 host, user and path and the job j1 (Website files, Databases, Keep 0/14/8/12/0) added over HTTP; config.json gained only their entries, the 0.3.0 timers' units unchanged, the inventory keeps example.test's 0.3.0 features and adds j1; Run now made one job copy of each (job:j1, relical-job) in the 0.3.0 repository and left all $(wc -l <<<"$p0") 0.3.0 copies; two runs of backup --job j1 --no-forget made three job copies of each on one day, of which the 0.3.0 retention alone would remove the middle one"
}

# regression_1_night: the night's backup and the weekly check again, now
# with the job: both run relical to its end with exit 0, the 0.3.0 copies
# and the job's are as night030 says, and the 0.3.0 report is what it was
# before the job apart from its jobs part (report030). The 0.3.0 settings
# page still shows its status table with the night's backup.
regression_1_night() {
    local shown row
    night030 reg1
    [ "$(report030 "$WORK/report-reg1.json")" = "$(report030 "$WORK/report-reg0.json")" ] \
        || fail "the 0.3.0 report with the job differs from the one before it: $(diff <(report030 "$WORK/report-reg0.json") <(report030 "$WORK/report-reg1.json"))"
    jt "$WORK/report-reg1.json" '(.jobs | length) == 1 and .jobs[0].job == "j1" and .jobs[0].ok == true and .jobs[0].failed == 0' \
        || fail "the report's jobs part: $(jq -c .jobs "$WORK/report-reg1.json")"
    shown=$(shown_last030 example.test)
    settings_check "with the job" "$shown" job
    row=$(status_row "$WORK/settings-job.html" example.test)
    ok "with the job: $NIGHT_NOTE; the 0.3.0 report's counts, rows, warnings, failures and skipped lines are those from before the job ($(jq .ok "$WORK/report-reg1.json") OK, $(jq .failed "$WORK/report-reg1.json") failed, $(jq '.warnings | length' "$WORK/report-reg1.json") warnings), its jobs part has j1 OK; index/settings shows the 0.3.0 settings and the night's backup ($row)"
}

# regression_1_outside: a second subscription, outside the 0.3.0 scope and
# with a broken home, cannot be made under the trial licence (TEST-PLAN.md,
# lab fact 3); the check fails when the licence allows it, so the lab is
# extended then instead of passing without it.
regression_1_outside() {
    local ip
    ip=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    fact_try "a second subscription" refused "plesk bin subscription --create second.example.test -owner admin -service-plan 'Default Domain' -ip $ip -login seconduser -passwd 'Sec0nd-Pass-x1'" 'no available resources of this type (domains)'
    ok "a second subscription is refused by the trial licence (lab fact 3), so a subscription outside the 0.3.0 scope with a broken home is not made here; the core's TestJobOnlyInvalidLineIsNoPartOfThe030Runs, TestJobsOnlyLineIsNoPartOfThe030Runs and TestReportLeavesJobOnlySubscriptionsOutOfThe030Part and the extension's testAFilesFailureOnlyAJobWantsIsMarkedJobsOnly and testAFilesFailureOutsideTheScopeIsWrittenOnlyForAJobThatCoversItAndTicksFiles prove it, with the other tests TEST-PLAN.md names"
}

# slice_1_hold: the owner's lab. The server is left as a fresh install
# with nothing set up, for him to add the destination and the job himself;
# only what he cannot do from a browser is done: the server's key goes
# into the SFTP user's authorized_keys.
slice_1_hold() {
    login admin admin
    [ "$(get admin "$M" "$WORK/overview-hold.html")" = 200 ] || fail "Overview"
    fix_check steps "$WORK/overview-hold.html" none
    fix_check tabs "$WORK/overview-hold.html"
    sftp_authorize "$SFTP"
    HOLD_NOTE=$(printf '%s\n' \
        "Nothing is set up yet. For Add a destination: Host sftp.example.test, Port 2222, User u000000-sub1, Folder relical;" \
        "this server's key is already in that user's authorized_keys.")
    ok "fresh install with nothing set up: Overview shows 'Set up backups in three steps' (Destinations and Jobs Not done, Add a job disabled until a destination exists, Recovery Not available yet) under the tabs Overview, Destinations, Jobs, Recovery, Settings, Log; the server's key is authorized at sftp.example.test"
}

# denied <path>: as the customer cust1 (the cookie jar cust), the page ends
# on Plesk's "Permission denied"; its ERR line is the refusal expected.
denied() {
    local l
    l=$(plog_lines)
    curl -sk -L -b "$COOKIES/cust" -c "$COOKIES/cust" -o "$WORK/denied.html" "$BASE$1"
    REFUSAL=1 plog_screen "$l" "GET $1" "$WORK/denied.html"
    grep -q 'Permission denied' "$WORK/denied.html"
}

# next_runs_listed <Jobs list page>: how many rows of the list show a time
# in their Next run cell (the eighth), in the list form of list_time.
next_runs_listed() {
    perl -0ne 'my $n = 0; while (m{<tr>(.*?)</tr>}gs) { my @c = $1 =~ m{<td\b[^>]*>(.*?)</td>}gs; $n++ if @c == 8 && $c[7] =~ m{^(today [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2} [0-9]{1,2} [A-Z][a-z]{2}( [0-9]{4})? [0-9]{2}:[0-9]{2})$}; } print $n' "$1"
}

# list_time <epoch>: the time as a list shows it (SCREENS-3, "Dates and
# times"), in the container's (the core's) zone: "today 01:00", "Fri 13
# Nov 01:00", or "Fri 1 Jan 2027 01:00" in another year.
list_time() {
    px "t=$1; if [ \"\$(date -d @\$t +%F)\" = \"\$(date +%F)\" ]; then LC_ALL=C date -d @\$t '+today %H:%M'; elif [ \"\$(date -d @\$t +%Y)\" = \"\$(date +%Y)\" ]; then LC_ALL=C date -d @\$t '+%a %-d %b %H:%M'; else LC_ALL=C date -d @\$t '+%a %-d %b %Y %H:%M'; fi"
}

slice_1() {
    local out t before after jobsA plainB snap0 f B id rf rd
    login admin admin

    say "slice 1.1 nothing set up"
    px 'test ! -e /etc/relical/config.json' || fail "a fresh install with nothing saved wrote config.json"
    [ "$(get admin "$M" "$WORK/overview-0.html")" = 200 ] || fail "Overview"
    fix_check steps "$WORK/overview-0.html" none
    grep -q 'href="/modules/relical/index.php/index/settings"' "$WORK/overview-0.html" || fail "Overview does not link the 0.3.0 settings page"
    [ "$(get admin "$M/index/destinations" "$WORK/dests-0.html")" = 200 ] || fail "the Destinations tab"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-tab-0.html")" = 200 ] || fail "the Jobs tab"
    [ "$(get admin "$M/recovery/index" "$WORK/recovery-tab-0.html")" = 200 ] || fail "the Recovery tab"
    [ "$(get admin "$M/settings/index" "$WORK/settings-tab-0.html")" = 200 ] || fail "the Settings tab"
    [ "$(get admin "$M/log/index" "$WORK/log-tab-0.html")" = 200 ] || fail "the Log tab"
    for page in overview-0 dests-0 jobs-tab-0 recovery-tab-0 settings-tab-0 log-tab-0; do fix_check tabs "$WORK/$page.html"; done
    for page in recovery-tab-0 settings-tab-0 log-tab-0; do fix_check notyet "$WORK/$page.html"; done
    login cust1 cust
    for page in recovery settings log; do denied "$M/$page/index" || fail "the customer cust1 opened $page/index"; done
    screen_require recovery/index settings/index log/index
    ok "no config.json; Overview shows 'Set up backups in three steps' (Destinations and Jobs Not done, Add a job disabled with 'Add a destination first', Recovery Not available yet, 'Recover a lost server' disabled; not 'Relical is installed' or 'Add a destination, then a job.') and the link to index/settings; Overview, Destinations, Jobs, Recovery, Settings and Log each draw the tabs Overview, Destinations, Jobs, Recovery, Settings, Log in that order; Recovery, Settings and Log each hold only 'Not available yet in this version.', and the customer cust1 gets Permission denied on each"

    say "slice 1.1.1 the Backups page of a subscription nothing backs up"
    px 'test ! -e /etc/relical/config.json && test ! -e /etc/relical/panel-settings.json' || fail "a fresh install with nothing saved has config.json or the 0.3.0 settings"
    [ "$(get admin "$M/restore/index?dom_id=$DOM" "$WORK/restore-nothing.html")" = 200 ] || fail "the Backups page of example.test before any job"
    fix_check nothing "$WORK/restore-nothing.html" example.test
    ok "before any job, without the 0.3.0 settings and config.json, the administrator's restore/index?dom_id=$DOM answers 200 with 'No job backs up example.test yet, so there is nothing to restore here.' and the Jobs link, and the body says neither 'every night' nor 'config.json'"

    say "slice 1.2 a destination, added and tested over HTTP"
    add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    [ "$DEST_ID" = d1 ] || fail "the first destination is $DEST_ID, not d1"
    px 'cat /etc/relical/config.json' > "$WORK/config-d1.json"
    jt "$WORK/config-d1.json" '.default_destination == "d1" and (.destinations | keys) == ["d1"] and (has("jobs") | not) and (.destinations.d1.repository == "sftp:u000000-sub1@sftp.example.test:relical/{subscription}")' \
        || fail "config.json after the first destination: $(jq -c '{default_destination, destinations, jobs}' "$WORK/config-d1.json")"
    px 'test ! -e /etc/relical/ssh/known_hosts' || fail "a destination record wrote the 0.3.0 known_hosts"
    [ "$(get admin "$M" "$WORK/overview-d1.html")" = 200 ] || fail "Overview with a destination"
    fix_check steps "$WORK/overview-d1.html" 'dest|Lab SFTP, test OK {time}'
    ok "Lab SFTP saved as d1 through Add a destination as slice 3 draws it (SFTP server, Folder relical; host key checked, test passed, its own known_hosts.d1) and listed under Name, Destination type, Where, Last test; config.json written with d1 as the only and default destination, no jobs, no 0.3.0 known_hosts; Overview's step 1 Done with 'Lab SFTP, test OK <time>', step 2 Add a job primary"

    say "slice 1.3 the job, added over HTTP"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-0.html")" = 200 ] || fail "the Jobs tab"
    grep -qF 'No jobs yet. A job says what is backed up, which subscriptions, when, and how long backups are kept.' "$WORK/jobs-0.html" || fail "the Jobs tab with no job"
    [ "$(get admin "$M/jobs/add" "$WORK/job-add.html")" = 200 ] || fail "Add a job"
    grep -qF '<span class="relical-label">Backup type</span><div><span>Incremental</span><span class="relical-hint hint">Each run stores only what changed; every backup restores on its own.</span>' "$WORK/job-add.html" \
        && grep -qF 'id="relical-runs-zone">Time zone: ' "$WORK/job-add.html" \
        && perl -0ne 'exit(m{for="job_covers-server">\s*The whole server\s*</label>} ? 0 : 1)' "$WORK/job-add.html" || fail "Add a job lacks the Backup type, Run this job's time zone line or the Subscriptions choice The whole server"
    far_runs
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add.html" 'job_name=Website backup' job_back_up=parts 'job_sources[]=files' 'job_sources[]=db' job_covers=server job_leave_out_logs=1 \
        "job_destination=d1" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=0 job_keep_weekly=0 job_keep_monthly=0 job_keep_yearly=0 job_keep_last=1)
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Add job did not save: $(head -c 600 <<<"$out")"
    JOB=j1
    px 'cat /etc/relical/config.json' > "$WORK/config-j1.json"
    jt "$WORK/config-j1.json" '.default_destination == "d1" and (.jobs | length) == 1 and .jobs[0].id == "j1" and .jobs[0].sources == ["files", "db"] and .jobs[0].destination == "d1"
        and .jobs[0].runs == {"every": "weekly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "'"$RUNS_WEEKDAY"'", "month_day": ""}
        and .jobs[0].keep == {"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 1, "everything": false}' \
        || fail "config.json after Add job: $(jq -c .jobs "$WORK/config-j1.json")"
    px '/opt/psa/admin/sbin/modules/relical/relical-root inventory.php' > "$WORK/inventory-j1.json" || fail "inventory.php: $(head -c 600 "$WORK/inventory-j1.json")"
    jt "$WORK/inventory-j1.json" '(.subscriptions[] | select(.name == "example.test") | .features == [] and .jobs == [{"id": "j1", "retention": null}]) and .server.features == []' \
        || fail "the inventory without 0.3.0 settings: $(jq -c '[.subscriptions[] | {name, features, jobs}], .server.features' "$WORK/inventory-j1.json")"
    [ "$(get admin "$M/jobs/add" "$WORK/job-add-2.html")" = 200 ] && grep -q 'name="job_name"' "$WORK/job-add-2.html" || fail "Add job with a job saved does not open its form"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-1.html")" = 200 ] && grep -qF 'Website backup' "$WORK/jobs-1.html" || fail "the Jobs tab does not list Website backup"
    fix_check jobslist "$WORK/jobs-1.html"
    ok "Website backup saved as j1 (Only these parts: files and databases, the whole server, to d1, weekly on $RUNS_WEEKDAY at 01:00, Keep newest 1, the rest 0); the inventory gives example.test features [] and jobs j1, the server features []; Add a job still opens its form with a job saved; the Jobs list has the columns Name, Backs up, Subscriptions, Destination, Runs, Keeps, Last run, Next run"

    say "slice 1.4 three Run nows"
    for n in 1 2 3; do
        run_now "$n"
        job_snaps > "$WORK/job-snaps-$n.json"
        [ "$(count files < "$WORK/job-snaps-$n.json")" = 1 ] && [ "$(count db:example_wp < "$WORK/job-snaps-$n.json")" = 1 ] && [ "$(jq length "$WORK/job-snaps-$n.json")" = 2 ] \
            || fail "after Run now $n the job does not keep exactly one copy of each: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/job-snaps-$n.json")"
        # The copies left are the ones this run made.
        [ "$(ids < "$WORK/job-snaps-$n.json")" = "$(jq -r '.["example.test"] | .files.backup.snapshot, .["db:example_wp"].backup.snapshot' "$WORK/status-$n.json" | LC_ALL=C sort)" ] \
            || fail "after Run now $n the copies kept are not the newest"
    done
    jq -e --arg h "$(jq -r .server_id "$WORK/config-j1.json")" 'all(.[]; (.tags | index("job:j1")) and (.tags | index("relical-job")) and .hostname == $h)' "$WORK/job-snaps-3.json" >/dev/null \
        || fail "a job copy lacks the tag job:j1 or relical-job: $(jq -c '[.[] | .tags]' "$WORK/job-snaps-3.json")"
    [ "$(plain_snaps | jq length)" = 0 ] || fail "the copies of no job include a job's copy: $(plain_snaps)"
    [ "$(repo_ids)" = "$(ids < "$WORK/job-snaps-3.json")" ] || fail "the repository holds other snapshots than the job's two: $(repo_ids)"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-ok.html")" = 200 ] && grep -q 'relical-pill-ok">OK<' "$WORK/jobs-ok.html" || fail "the Jobs list does not show the run as OK"
    [ "$(get admin "$M/jobs/edit?id=j1" "$WORK/job-ok.html")" = 200 ] && grep -q 'relical-pill-ok">OK</span> last run' "$WORK/job-ok.html" || fail "the job's page does not show the run as OK"
    [ "$(get admin "$M" "$WORK/overview-1.html")" = 200 ] || fail "Overview"
    fix_check steps "$WORK/overview-1.html" 'both|Lab SFTP, test OK {time}|Website backup'
    grep -qF '1 OK · 0 failed' "$WORK/overview-1.html" || fail "Overview's Jobs tile does not read '1 OK · 0 failed'"
    grep -q "href=\"/modules/relical/index.php/restore/index?dom_id=$DOM\"" "$WORK/overview-1.html" || fail "Overview's Subscriptions table has no Restore link for example.test"
    # The address that showed the plain Backups page before the job now
    # shows the job's restore points, as before the fix pass. j1 is the
    # only choice (no 0.3.0 settings, so no "No job"), so there is no
    # select and no "Job:" line: the paragraph names the job (SCREENS-4
    # C18).
    [ "$(get admin "$M/restore/index?dom_id=$DOM" "$WORK/restore-job.html")" = 200 ] || fail "the Backups page of example.test with the job"
    ! grep -qF '<p>Job: ' "$WORK/restore-job.html" && ! grep -q 'id="relical-job"' "$WORK/restore-job.html" \
        && [ "$(grep -cF 'These are the backups of the job <strong>Website backup</strong>.' "$WORK/restore-job.html")" = 1 ] \
        && grep -q "snapshot=$(jq -r '.[] | select(.tags | index("files")) | .id' "$WORK/job-snaps-3.json")" "$WORK/restore-job.html" \
        || fail "restore/index?dom_id=$DOM with the job does not show the job's restore points"
    ! grep -qF 'No job backs up' "$WORK/restore-job.html" || fail "restore/index?dom_id=$DOM with the job still says no job backs it up"
    # That read cached j1's restore points for RestoreStore::CACHE_TTL
    # (300 s); 1.5 and 1.6 make and forget copies well within that, and
    # 1.7 reads the list they leave. Forget the cache as an administrator
    # would (cache-clear.php, the restore screens' own tool).
    px 'plesk bin extension --exec relical cache-clear.php example.test' > "$WORK/cache-clear-1.json"
    jt "$WORK/cache-clear-1.json" '.removed >= 1' || fail "cache-clear.php example.test after the Backups page: $(cat "$WORK/cache-clear-1.json")"
    # Every form page has been opened by now: each must have been checked.
    screen_require "${!SCREEN_BOX[@]}"
    ok "three Run nows each backed up files and example_wp tagged job:j1 and relical-job and thinned the job to its newest copy of each (Keep newest 1); the repository holds just those two; Jobs list, job page and Overview ('1 OK · 0 failed', Restore link, steps 1 and 2 Done) show the run as OK; restore/index?dom_id=$DOM, plain before the job, now shows j1 as its one Job (no select, no 'Job:' line), 'These are the backups of the job Website backup.' once and its files copy"

    say "slice 1.5 the night's backup --all on this server, started by hand"
    px 'systemctl cat relical-backup.service' | grep -q '^ExecStart=/usr/local/lib/relical/relical .*backup --all' || fail "relical-backup.service does not run backup --all"
    px 'systemctl is-enabled relical-backup.timer >/dev/null' || fail "the 0.3.0 backup timer is not enabled on a fresh install"
    before=$(repo_files "$SFTP")
    backup_all_ran
    after=$(repo_files "$SFTP")
    [ "$after" = "$before" ] || fail "backup --all without 0.3.0 settings wrote or removed a snapshot: $(diff <(echo "$before") <(echo "$after"))"
    ok "relical-backup.service started relical backup --all, which ran to its end and exited 0 (new invocation and main process, condition met, run log start and end of that process) without 0.3.0 settings: no snapshot written, none removed ($(wc -l <<<"$before") snapshot files before and after)"

    say "slice 1.6 forget --all and forget --job leave each other's copies"
    settings_030
    px 'cat /etc/relical/config.json' > "$WORK/config-030.json"
    jt "$WORK/config-030.json" '.default_destination == "storagebox" and (.destinations | keys_unsorted) == ["storagebox", "d1"] and .destinations.storagebox.repository == .destinations.d1.repository and .jobs[0].id == "j1"' \
        || fail "config.json after the 0.3.0 settings were saved: $(jq -c '{default_destination, d: (.destinations | keys_unsorted), jobs: [.jobs[]?.id]}' "$WORK/config-030.json")"
    # Three 0.3.0 copies and three job copies of each, side by side in the
    # one repository, made the same day. restic 0.19 keeps the oldest copy
    # of a daily, weekly or monthly count it cannot fill ("oldest daily
    # snapshot"), so of three copies a day the 0.3.0 retention keeps the
    # first and the last and removes the middle one: forget --all removes
    # the middle 0.3.0 copy, and would remove the middle job copy if
    # --keep-tag relical-job did not keep it.
    for n in 1 2 3; do
        px "$R backup --all --no-forget" > "$WORK/b030-$n.json" || { cat "$WORK/b030-$n.json"; fail "backup --all --no-forget $n"; }
        if grep -q '"ok": false' "$WORK/b030-$n.json"; then cat "$WORK/b030-$n.json"; fail "a unit of backup --all --no-forget $n failed"; fi
    done
    for n in 1 2; do
        px "$R backup --job j1 --no-forget" > "$WORK/bjob-$n.json" || { cat "$WORK/bjob-$n.json"; fail "backup --job j1 --no-forget $n"; }
        jt "$WORK/bjob-$n.json" 'all(.[]; .ok == true) and all(.[]; .action != "forget")' || fail "backup --job j1 --no-forget $n: $(cat "$WORK/bjob-$n.json")"
    done
    job_snaps > "$WORK/jA.json"; plain_snaps > "$WORK/pA.json"
    [ "$(count files < "$WORK/jA.json")" = 3 ] && [ "$(count db:example_wp < "$WORK/jA.json")" = 3 ] || fail "three job copies of each expected: $(jq -c '[.[] | .tags]' "$WORK/jA.json")"
    [ "$(count files < "$WORK/pA.json")" = 3 ] && [ "$(count db:example_wp < "$WORK/pA.json")" = 3 ] || fail "three 0.3.0 copies of each expected: $(jq -c '[.[] | .tags]' "$WORK/pA.json")"
    [ "$(repo_ids)" = "$(cat <(ids < "$WORK/jA.json") <(ids < "$WORK/pA.json") | LC_ALL=C sort)" ] || fail "the repository holds snapshots that are neither the job's nor 0.3.0's"
    jobsA=$(ids < "$WORK/jA.json")

    px "$R forget --all" > "$WORK/forget-all.json" || { cat "$WORK/forget-all.json"; fail "forget --all"; }
    jt "$WORK/forget-all.json" 'any(.[]; .subscription == "example.test" and .action == "forget" and .ok == true)' || fail "forget --all: $(cat "$WORK/forget-all.json")"
    job_snaps > "$WORK/jB.json"; plain_snaps > "$WORK/pB.json"
    [ "$(ids < "$WORK/jB.json")" = "$jobsA" ] || fail "forget --all removed a job copy: $(diff <(echo "$jobsA") <(ids < "$WORK/jB.json"))"
    # Of each 0.3.0 group (files, db:example_wp, mail) the middle copy is gone.
    [ "$(ids < "$WORK/pB.json")" = "$(jq -r 'group_by(.tags) | map(sort_by(.time) | del(.[1])) | flatten | .[].id' "$WORK/pA.json" | LC_ALL=C sort)" ] \
        || fail "forget --all did not thin each 0.3.0 group to its first and last copy: $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/pB.json")"

    plainB=$(ids < "$WORK/pB.json")
    px "$R forget --job j1" > "$WORK/forget-job.json" || { cat "$WORK/forget-job.json"; fail "forget --job j1"; }
    jt "$WORK/forget-job.json" 'length == 1 and .[0].ok == true and .[0].job == "j1" and .[0].subscription == "example.test"' || fail "forget --job j1: $(cat "$WORK/forget-job.json")"
    [ "$(plain_snaps | ids)" = "$plainB" ] || fail "forget --job j1 removed a 0.3.0 copy: $(diff <(echo "$plainB") <(plain_snaps | ids))"
    job_snaps > "$WORK/jC.json"
    [ "$(ids < "$WORK/jC.json")" = "$(jq -r '.[] | select(.unit == "files" or .unit == "db") | .snapshot' "$WORK/bjob-2.json" | LC_ALL=C sort)" ] \
        || fail "forget --job j1 did not keep exactly the job's newest copy of each: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/jC.json")"
    ok "with three 0.3.0 and three job copies of each in one repository: forget --all removed the middle 0.3.0 copy of each group and kept every job copy; forget --job j1 thinned the job to its newest copy of each (Last 1) and kept every 0.3.0 copy"

    say "slice 1.7 restore from the job: a file and a database"
    f=$(jq -r '.[] | select(.tags | index("files")) | .id' "$WORK/jC.json")
    snap0=$(jq -r '.[] | select(.tags | index("files")) | .id' "$WORK/pB.json" | head -n 1)
    [ "$(get admin "$M/restore/index?dom_id=$DOM&job=j1" "$WORK/r-idx-j1.html")" = 200 ] || fail "the restore points of j1"
    grep -qF 'These are the backups of the job <strong>Website backup</strong>' "$WORK/r-idx-j1.html" || fail "the restore points page does not name the job"
    grep -q "snapshot=$f" "$WORK/r-idx-j1.html" || fail "the job's files copy ${f:0:8} is not offered"
    ! grep -q "snapshot=$snap0" "$WORK/r-idx-j1.html" || fail "the job's restore points offer a 0.3.0 copy"
    [ "$(get admin "$M/restore/index?dom_id=$DOM&job=" "$WORK/r-idx-none.html")" = 200 ] || fail "the restore points of no job"
    grep -q "snapshot=$snap0" "$WORK/r-idx-none.html" && ! grep -q "snapshot=$f" "$WORK/r-idx-none.html" || fail "the copies of no job are not exactly 0.3.0's"
    B="$M/restore/files?dom_id=$DOM&job=j1&snapshot=$f&path=httpdocs"
    [ "$(get admin "$B" "$WORK/r-files.html")" = 200 ] && grep -qF 'relical-test.txt' "$WORK/r-files.html" || fail "the job's copy of httpdocs does not list relical-test.txt"
    postForm admin "$B" "$WORK/r-files.html" "snapshot=$f" path=httpdocs what=folder > "$WORK/r-files-post.json"
    id=$(restore_wait "$WORK/r-files-post.json" "the files restore from j1")
    rf=$(px "ls -d $W/restored-*-${f:0:8}")
    [ "$(px "cd $W/httpdocs && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum")" = "$(px "cd $rf/httpdocs && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum")" ] \
        || fail "the restored httpdocs differs from the site's"
    [ "$(px "cat $rf/httpdocs/relical-test.txt")" = 'relical docker test file' ] || fail "the restored relical-test.txt differs"
    t=$(jq -r '.[] | select(.tags | index("db:example_wp")) | .id' "$WORK/jC.json")
    [ "$(get admin "$M/restore/database?dom_id=$DOM&job=j1" "$WORK/r-db.html")" = 200 ] || fail "the job's database restore form"
    grep -q "option value=\"$t\"" "$WORK/r-db.html" || fail "the job's example_wp copy ${t:0:8} is not offered"
    postForm admin "$M/restore/database?dom_id=$DOM&job=j1" "$WORK/r-db.html" "snapshot=$t" > "$WORK/r-db-post.json"
    restore_wait "$WORK/r-db-post.json" "the database restore from j1" >/dev/null
    rd=$(px "ls $W/restored-*-${t:0:8}/example_wp.sql")
    [ "$(px "stat -c %a:%U $rd")" = 600:exampleuser ] || fail "the dump is not 0600 exampleuser"
    px "$SQL -e 'DROP DATABASE IF EXISTS scratch_wp; CREATE DATABASE scratch_wp' && $SQL scratch_wp < $rd"
    [ "$(px "$DUMP scratch_wp")" = "$(px "$DUMP example_wp")" ] || fail "the database restored from the dump differs from example_wp: $(diff <(px "$DUMP example_wp") <(px "$DUMP scratch_wp") | head -n 20)"
    px "$SQL -e 'DROP DATABASE scratch_wp'"
    ok "the restore pages offer j1's copies under the job and only 0.3.0's under no job; httpdocs from j1 restored into $(basename "$rf") matches the site file for file; the dump $(basename "$(dirname "$rd")")/example_wp.sql from j1 loads into a database identical to example_wp"
}

# ---------------------------------------------------------------------------
# Slice 2: any number of jobs, each on its own schedule (plan slice 2;
# TEST-PLAN.md, "v2 slice 2: the lab run").
#
# The jobs timer elapses at :00, :15, :30 and :45. The checks wait for the
# real timer and never start relical-jobs.service by hand: a job's slot is
# set a minute ahead of the container's clock (the core's zone, the zone
# Runs are counted in) and before the timer's next elapse (lab_slot), and
# each wait has its budget. The first timer check and the regression's
# run against the timer as the package installs it; the later waits (Turn
# off and Turn on, the upgrade from the slice 1 package) add a drop-in in
# the lab container only that makes it elapse every minute (fast_timer),
# after the installed unit files' checksums are kept, and say so.

LOG=/var/lib/relical/relical.log
SYSD=/etc/systemd/system
# What a job's start may take after its slot (the timer's quarter hour and
# a margin), and a run after its start.
START_BUDGET=1020
RUN_BUDGET=1800
# The drop-in fast_timer adds, in the lab container only.
FAST_DROPIN=$SYSD/relical-jobs.timer.d/lab-every-minute.conf

# unit_time <unit> <property>: a time systemctl shows for the unit, as
# seconds since the epoch; 0 when there is none.
unit_time() {
    px "t=\$(systemctl show -p $2 --value $1); case \$t in '' | n/a | 0) echo 0 ;; *) date -d \"\$t\" +%s ;; esac"
}
now_s() { px 'date +%s'; }
# at_local <epoch> <format>: the time in the container's (the core's) zone.
at_local() { px "date -d @$1 '+$2'"; }
log_mark() { px "if [ -f $LOG ]; then wc -l < $LOG; else echo 0; fi"; }
log_since() { px "if [ -f $LOG ]; then tail -n +$(($1 + 1)) $LOG; fi"; }
# job_id <name>: the id of the one job of that name in config.json.
job_id() {
    local id
    id=$(px 'cat /etc/relical/config.json' | jq -r --arg n "$1" '[.jobs[]? | select(.name == $n) | .id] | if length == 1 then .[0] else empty end')
    [[ $id =~ ^j[a-z0-9-]+$ ]] || fail "config.json holds no single job named '$1'"
    printf '%s' "$id"
}
# cfg_job <id>: the job's entry in config.json.
cfg_job() { px 'cat /etc/relical/config.json' | jq -c --arg j "$1" '.jobs[] | select(.id == $j)'; }
# snaps_of <job>: the full ids of example.test's copies of the job, sorted.
snaps_of() { px "$R snapshots --subscription example.test --job $1" | ids; }

# runs_post <every> <values>: sets RUNS_POST to the Run this job fields
# as a browser posts them (SCREENS-3 6e), every field of the row with the
# chosen form's own, the others at the page's defaults:
#   hours <n> <minute> | daily <HH:MM> | weekly <day> <HH:MM>
#   | monthly <day> <HH:MM> | none
# The time is the hour and the minute select (job_runs_at_hour, _minute);
# a minute that is not a quarter hour is one more option the page offers.
runs_post() {
    local hours=6 minute=0 weekday=sunday day=1 at=01:00
    case $1 in
        hours) hours=$2 minute=$3 ;;
        daily) at=$2 ;;
        weekly) weekday=$2 at=$3 ;;
        monthly) day=$2 at=$3 ;;
        none) ;;
        *) fail "runs_post: unknown form $1" ;;
    esac
    [[ $at =~ ^[0-9]{2}:[0-9]{2}$ ]] || fail "runs_post: the time '$at' is not HH:MM"
    RUNS_POST=("job_runs_every=$1" "job_runs_hours=$hours" "job_runs_minute=$minute" "job_runs_weekday=$weekday" "job_runs_month_day=$day" \
        "job_runs_at_hour=${at%:*}" "job_runs_at_minute=${at#*:}")
}

# coverage_guids <page> <picker> <words> [<field>=<value>...]: the GUIDs
# of the items <words> (comma separated, each an item's words exactly as
# the picker shows them: "Default Domain", "cust1", "example.test"), in
# that order and joined by ",", as Add a job's script takes them from its
# picker: from jobs/coverage's choices (SCREENS-4 3b, 3c), posted with the
# page's forgery token; never from Plesk directly. <picker> is plans,
# clients, subscriptions, or except <kind> (Except offers what <kind>
# takes now with the fields given, the chosen choice's list among them).
coverage_guids() {
    local page=$1 picker=$2 words=$3 out guid w guids= f=(op=choices seq=1)
    shift 3
    case $picker in
        plans | clients | subscriptions) f+=("picker=$picker") ;;
        except) f+=(picker=except "kind=$1"); shift ;;
        *) fail "coverage_guids: unknown picker $picker" ;;
    esac
    out=$(postForm admin "$M/jobs/coverage" "$page" "${f[@]}" "$@")
    jq -e '.ok == true and (.items | type) == "array"' <<<"$out" >/dev/null || fail "jobs/coverage gave no choices for $picker: $(head -c 600 <<<"$out")"
    IFS=, read -r -a w <<<"$words"
    for words in "${w[@]}"; do
        guid=$(jq -r --arg w "$words" '[.items[] | select(.words == $w) | .guid] | if length == 1 then .[0] else empty end' <<<"$out")
        [[ $guid =~ ^[0-9a-f][0-9a-f-]{7,63}$ ]] || fail "the picker $picker offers no one item '$words': $(jq -c '[.items[].words]' <<<"$out")"
        guids+=${guids:+,}$guid
    done
    printf '%s' "$guids"
}

# add_job <name> <sources> <keep> <destination> [<subscriptions> [<except>]]:
# Add a job over HTTP with the Runs of RUNS_POST, as a browser posts the
# form (SCREENS-3 6c to 6i, SCREENS-4 3a to 3f). <sources> is comma
# separated: whole (Back up "The whole subscription", whose parts the
# server takes, so no part is posted), or the parts panel-config, mail,
# files and db (Back up "Only these parts:"); leave ticks Leave out "Log
# files". <subscriptions> is the Subscriptions choice: server (The whole
# server, the default), switched_on, or plans:<plan,...>,
# clients:<customer or reseller,...> or subscriptions:<name,...>, each
# item in its picker's words; <except> the names of the subscriptions
# Except leaves out, comma separated. The page posts job_covers and the
# four hidden lists of SCREENS-4 3c as its script writes them: the chosen
# choice's GUIDs, the other three empty, and Except's GUIDs (none with
# "Only these subscriptions", whose script empties it). <keep> is
# everything (Keep every backup: the six boxes are greyed and post
# nothing) or H/D/W/M/L[/Y], the hours, days, weeks, months and newest
# counts and the years, 0 when left out. Save, not Save and run now. Sets
# JOB_ID.
# A form of release 4 (no hidden element job_except) is posted as release
# 4 posts it: job_covers=server and no list, and only the whole server
# and no Except can be asked of it. A form of release 3 or before (it has
# the one time field job_runs_at) is posted as that release's page posts
# it: the parts files and db only, the time as HH:MM, and with Keep every
# backup the table's counts as the page held them; no Back up,
# Subscriptions or years.
add_job() {
    local name=$1 src=$2 keep=$3 dest=$4 subs=${5:-server} except=${6:-} out h d w m l y part parts=() old=0 r runs=() kind items= lists=()
    local f=(job_name="$name")
    [ "$(get admin "$M/jobs/add" "$WORK/job-add-s2.html")" = 200 ] || fail "Add a job"
    if grep -q 'name="job_runs_at"' "$WORK/job-add-s2.html"; then old=1; elif ! grep -q 'name="job_except"' "$WORK/job-add-s2.html"; then old=4; fi
    kind=${subs%%:*}
    case $subs in
        server | switched_on) ;;
        plans:?* | clients:?* | subscriptions:?*) items=${subs#*:} ;;
        *) fail "add_job: Subscriptions '$subs' is not server, switched_on, plans:<...>, clients:<...> or subscriptions:<...>" ;;
    esac
    [ "$old" = 0 ] || [ "$subs$except" = server ] || fail "add_job: the form of release $([ "$old" = 1 ] && echo '3 or before' || echo 4) offers only the whole server, not '$subs' with Except '$except'"
    [ -z "$except" ] || [ "$kind" != subscriptions ] || fail "add_job: Except is not used with Only these subscriptions"
    for part in panel-config mail files db; do
        case ,$src, in *,$part,*) parts+=("job_sources[]=$part") ;; esac
    done
    if [ "$old" = 1 ]; then
        case ,$src, in *,whole,* | *,mail,* | *,panel-config,*) fail "add_job: the form of release 3 or before has no '$src'" ;; esac
        f+=("${parts[@]}")
    else
        [ "$old" = 0 ] || case ,$src, in *,panel-config,*) fail "add_job: the form of release 4 has no Plesk configuration to tick" ;; esac
        case ,$src, in
            *,whole,*)
                [ "${#parts[@]}" = 0 ] || fail "add_job: '$src' names parts beside whole"
                f+=(job_back_up=whole) ;;
            *) f+=(job_back_up=parts "${parts[@]}") ;;
        esac
        f+=("job_covers=$kind")
    fi
    if [ "$old" = 0 ]; then
        lists=(job_covers_plans= job_covers_clients= job_covers_subscriptions=)
        # coverage_guids fails in its command substitution: the message is
        # printed there, and the run stops here.
        if [ -n "$items" ]; then
            r=$(coverage_guids "$WORK/job-add-s2.html" "$kind" "$items") || exit 1
            lists=("${lists[@]/#job_covers_$kind=/job_covers_$kind=$r}")
        fi
        r=
        if [ -n "$except" ]; then r=$(coverage_guids "$WORK/job-add-s2.html" except "$except" "$kind" "${lists[@]}") || exit 1; fi
        lists+=("job_except=$r")
        f+=("${lists[@]}")
    fi
    case ,$src, in *,leave,*) f+=(job_leave_out_logs=1) ;; *) f+=(job_leave_out_logs=0) ;; esac
    if [ "$old" = 1 ]; then
        for r in "${RUNS_POST[@]}"; do
            case $r in job_runs_at_hour=* | job_runs_at_minute=*) ;; *) runs+=("$r") ;; esac
        done
        runs+=("job_runs_at=$(sed -n 's/^job_runs_at_hour=//p' <<<"$(printf '%s\n' "${RUNS_POST[@]}")"):$(sed -n 's/^job_runs_at_minute=//p' <<<"$(printf '%s\n' "${RUNS_POST[@]}")")")
    else
        runs=("${RUNS_POST[@]}")
    fi
    f+=("job_destination=$dest" "${runs[@]}")
    if [ "$keep" = everything ]; then
        f+=(job_keep_mode=everything)
        if [ "$old" = 1 ]; then f+=(job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_last=0); fi
    else
        IFS=/ read -r h d w m l y <<<"$keep"
        f+=(job_keep_mode=table "job_keep_hourly=$h" "job_keep_daily=$d" "job_keep_weekly=$w" "job_keep_monthly=$m")
        if [ "$old" = 1 ]; then
            [ "${y:-0}" = 0 ] || fail "add_job: the form of release 3 or before has no years"
        else
            f+=("job_keep_yearly=${y:-0}")
        fi
        f+=("job_keep_last=$l")
    fi
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add-s2.html" "${f[@]}")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Add a job '$name' did not save: $(head -c 600 <<<"$out")"
    # J1 ends with a full stop since release 5 (SCREENS-4 section 9).
    if [ "$old" = 0 ]; then
        msg_page admin "$M/jobs/index" "$WORK/jobs-after-add.html" "Job $name saved." "J1 on the Jobs tab after Save on Add a job"
    elif [ "$old" = 4 ]; then
        msg_page admin "$M/jobs/index" "$WORK/jobs-after-add.html" "Job $name saved" "J1 of release 4 on the Jobs tab after Save on Add a job"
    fi
    JOB_ID=$(job_id "$name")
}

# set_runs <job>: Save on the job's page with its name and the Runs of
# RUNS_POST, from the revision the page was built from, and Leave out log
# files as the page holds it (SCREENS-3 7b: the page posts it whenever
# the tick is shown; a job without Website files shows none).
set_runs() {
    local page=$WORK/job-$1-set.html out name rev leave=()
    [ "$(get admin "$M/jobs/edit?id=$1" "$page")" = 200 ] || fail "the page of $1"
    name=$(form_value "$page" job_name)
    rev=$(form_value "$page" job_rev)
    [ -n "$name" ] && [[ $rev =~ ^[0-9]+$ ]] || fail "the page of $1 has no name or revision ('$name', '$rev')"
    if grep -q 'name="job_leave_out_logs"' "$page"; then leave=("job_leave_out_logs=$(form_value "$page" job_leave_out_logs)"); fi
    out=$(postForm admin "$M/jobs/edit?id=$1" "$page" "job_name=$name" "${RUNS_POST[@]}" "${leave[@]}" "job_rev=$rev")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$1"'"' <<<"$out" || fail "Save on the page of $1: $(head -c 600 <<<"$out")"
}

# switch_job <job> <off|on>: Turn off or Turn on on the job's page, then
# the page again with the message.
switch_job() {
    local page=$WORK/job-$1-$2.html out rev name msg
    [ "$(get admin "$M/jobs/edit?id=$1" "$page")" = 200 ] || fail "the page of $1"
    grep -q "id=\"relical-turn-$2\"" "$page" || fail "the page of $1 has no Turn $2"
    rev=$(perl -0ne 'print $1 if /<form[^>]*id="relical-switch-form".*?name="job_rev" value="([0-9]+)"/s' "$page")
    name=$(form_value "$page" job_name)
    [[ $rev =~ ^[0-9]+$ ]] || fail "Turn $2 of $1 carries no revision"
    out=$(postForm admin "$M/jobs/turn-$2" "$page" "job_id=$1" "job_rev=$rev")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$1"'"' <<<"$out" || fail "Turn $2 of $1: $(head -c 600 <<<"$out")"
    if [ "$2" = off ]; then msg="$name is off: it makes no new backups. What it stored stays restorable; nothing is deleted."; else msg="$name is on"; fi
    msg_page admin "$M/jobs/edit?id=$1" "$page" "$msg" "Turn $2 on the page of $1"
    grep -q "id=\"relical-turn-$([ "$2" = off ] && echo on || echo off)\"" "$page" || fail "the page of $1 after Turn $2 does not offer the other"
    [ "$(cfg_job "$1" | jq -r .enabled)" = "$([ "$2" = off ] && echo false || echo true)" ] || fail "config.json after Turn $2 of $1: $(cfg_job "$1")"
}

# press_run_now <job>: presses Run now on the job's page (no wait).
press_run_now() {
    local page=$WORK/job-$1-run.html
    [ "$(get admin "$M/jobs/edit?id=$1" "$page")" = 200 ] || fail "the page of $1"
    postForm admin "$M/jobs/run" "$page" "job_id=$1" > "$WORK/run-$1.json"
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$1"'"' "$WORK/run-$1.json" || fail "Run now of $1: $(cat "$WORK/run-$1.json")"
}

# job_wait <job> <since> <budget> <unit>...: waits until the job's lock is
# free and `status --job` holds, for example.test, the backup of each
# unit (files, db:example_wp) and the forget after them, each OK, made
# by the job at <since> (RFC 3339 UTC) or later.
job_wait() {
    local j=$1 t=$2 end=$((SECONDS + $3)) u keys=
    shift 3
    for u in "$@"; do keys+="$(jq -cn --arg u "$u" '$u'),"; done
    keys="[${keys%,}]"
    until px "$R status --job $j" 2>/dev/null | jq -e --arg t "$t" --arg j "$j" --argjson u "$keys" '.["example.test"] as $s | $s != null
            and ([$u[] | $s[.].backup] + [$s.repository.forget] | all(. != null and .time >= $t and .job == $j))' >/dev/null \
        && px "flock -n /var/lib/relical/locks/job-$j.lock true"; do
        [ $SECONDS -lt $end ] || fail "the run of $j since $t did not finish in $3 seconds: $(px "$R status --job $j" | head -c 1500)"
        sleep 5
    done
    px "$R status --job $j" | jq -e --arg t "$t" --argjson u "$keys" '.["example.test"] as $s | [$u[] | $s[.].backup] + [$s.repository.forget] | all(.ok == true)' >/dev/null \
        || fail "a result of the run of $j is not OK: $(px "$R status --job $j")"
}

# jobs_units_state: the jobs units' checksums, or "none <unit>".
jobs_units_state() {
    px "cd $SYSD && for u in relical-jobs.timer relical-jobs.service; do if [ -e \$u ]; then sha256sum \$u; else echo \"none \$u\"; fi; done"
}

# jobs_timer_installed <what>: the jobs units are the package's
# templates byte for byte, the timer is enabled and waiting, elapses
# every 15 minutes and has no drop-in.
jobs_timer_installed() {
    local t=/opt/psa/admin/plib/modules/relical/resources/systemd
    px "cmp $SYSD/relical-jobs.timer $t/relical-jobs.timer && cmp $SYSD/relical-jobs.service $t/relical-jobs.service" \
        || fail "$1: the jobs units are not the package's templates: $(px "ls -l $SYSD/relical-jobs.* $t/relical-jobs.*" 2>&1)"
    [ "$(px 'systemctl is-enabled relical-jobs.timer')" = enabled ] && [ "$(px 'systemctl is-active relical-jobs.timer')" = active ] \
        || fail "$1: relical-jobs.timer is $(px 'systemctl is-enabled relical-jobs.timer' || true) and $(px 'systemctl is-active relical-jobs.timer' || true)"
    px 'systemctl show -p TimersCalendar --value relical-jobs.timer' | grep -qF 'OnCalendar=*-*-* *:00/15:00' \
        || fail "$1: relical-jobs.timer does not elapse every 15 minutes: $(px 'systemctl show -p TimersCalendar --value relical-jobs.timer')"
    [ -z "$(px 'systemctl show -p DropInPaths --value relical-jobs.timer relical-jobs.service' | tr -d '[:space:]')" ] || fail "$1: the jobs units have a drop-in"
}

# jobs_units_check <what> <state before> <zip> <none|jobs>: after an
# install, the state the caller expects, never one read from the server
# (an install that wrongly wrote a job record must fail, not pass as a
# server with jobs). none: the jobs folder holds nothing (no record, no
# file a faulty install could have left) and there is no relical-jobs
# unit. jobs: a job record exists and the jobs units are the package's
# (as before the install, byte for byte, when it had them). Prints what
# held, for the ok line. A package without the jobs units (slice 1) is
# not checked.
jobs_units_check() {
    local entries
    [[ $4 == none || $4 == jobs ]] || fail "jobs_units_check: expected none or jobs, got '$4'"
    # grep reads the whole listing (no -q): with pipefail, unzip killed by
    # an early exit of grep would read as a package without the units.
    if [ -z "$(unzip -Z1 "$3" | grep -x 'plib/resources/systemd/relical-jobs.timer')" ]; then
        printf 'the package has no jobs timer (slice 1)'
        return 0
    fi
    entries=$(px 'if [ -e /etc/relical/jobs ]; then ls -A /etc/relical/jobs/; fi')
    if [ "$4" = none ]; then
        [ -z "$entries" ] || fail "$1: a server without jobs has entries in /etc/relical/jobs: $(tr '\n' ' ' <<<"$entries")"
        px "test ! -e $SYSD/relical-jobs.timer && test ! -e $SYSD/relical-jobs.service" || fail "$1: a server without a job has jobs units: $(px "ls -l $SYSD/relical-jobs.*")"
        px 'systemctl cat relical-jobs.timer >/dev/null 2>&1' && fail "$1: systemd knows relical-jobs.timer on a server without a job"
        printf 'no job record (nothing in /etc/relical/jobs), and no relical-jobs unit'
        return 0
    fi
    grep -qE '^j[a-z0-9-]+\.json$' <<<"$entries" || fail "$1: a server with jobs has no job record in /etc/relical/jobs: '$(tr '\n' ' ' <<<"$entries")'"
    jobs_timer_installed "$1"
    if [[ $2 != *none* ]]; then
        [ "$(jobs_units_state)" = "$2" ] || fail "$1 changed the jobs units: before $2, after $(jobs_units_state)"
        printf 'a job record, and the jobs units byte for byte as before (%s), the timer enabled and waiting, every 15 minutes, no drop-in' "$(tr '\n' ' ' <<<"$2" | awk '{printf "%s %s, %s %s", substr($1,1,12), $2, substr($3,1,12), $4}')"
    else
        printf 'a job record, and the jobs units installed as the package has them, the timer enabled and waiting, every 15 minutes'
    fi
}

# fast_timer <on|off>: in the lab container only, a drop-in that makes
# relical-jobs.timer elapse every minute (AccuracySec=1s), or its
# removal. The unit files themselves are never changed: their checksums
# before the drop-in are kept in FAST_UNITS and checked when it goes.
fast_timer() {
    if [ "$1" = on ]; then
        FAST_UNITS=$(jobs_units_state)
        [[ $FAST_UNITS != *none* ]] || fail "fast_timer: the jobs units are not installed"
        px "mkdir -p $(dirname "$FAST_DROPIN") && printf '%s\n' '# v2-lab.sh, lab container only: elapse every minute.' '[Timer]' 'OnCalendar=' 'OnCalendar=*:*:00' 'AccuracySec=1s' > $FAST_DROPIN && systemctl daemon-reload && systemctl restart relical-jobs.timer"
        px 'systemctl show -p TimersCalendar --value relical-jobs.timer' | grep -qF 'OnCalendar=*-*-* *:*:00' || fail "fast_timer: the drop-in did not take"
    else
        px "rm -f $FAST_DROPIN && rmdir $(dirname "$FAST_DROPIN") && systemctl daemon-reload && systemctl restart relical-jobs.timer"
        [ "$(jobs_units_state)" = "$FAST_UNITS" ] || fail "the jobs units changed while the drop-in was there: $(jobs_units_state)"
        jobs_timer_installed "after the lab's drop-in was removed"
    fi
}

# wait_elapse_gap: waits, when the jobs timer's next elapse is under two
# minutes away, until it has passed and its pass has ended; then sets
# SLOT (lab_slot) and ELAPSE, the elapse that must start the job.
wait_elapse_gap() {
    local now
    while :; do
        now=$(now_s)
        ELAPSE=$(unit_time relical-jobs.timer NextElapseUSecRealtime)
        [ "$ELAPSE" -gt "$now" ] || fail "relical-jobs.timer has no next elapse ($ELAPSE)"
        if SLOT=$(lab_slot "$now" "$ELAPSE"); then return 0; fi
        sleep $((ELAPSE - now + 5))
        timeout 600 bash -c "while [ \"\$(docker exec $P systemctl is-active relical-jobs.service)\" = activating ]; do sleep 2; done" || true
    done
}

# minute_ahead: with the every-minute drop-in, waits until the clock is at
# most 15 seconds into a minute and sets SLOT to the next whole minute,
# which is also the timer's next elapse (ELAPSE).
minute_ahead() {
    local now
    now=$(now_s)
    if [ $((now % 60)) -gt 15 ]; then sleep $((61 - now % 60)); now=$(now_s); fi
    SLOT=$(((now / 60 + 1) * 60))
    ELAPSE=$(unit_time relical-jobs.timer NextElapseUSecRealtime)
    [ "$ELAPSE" = "$SLOT" ] || fail "with the drop-in the timer's next elapse is $ELAPSE, not the next minute $SLOT"
}

# pass_ran_after <elapse> <budget>: waits until relical-jobs.service has
# run a pass that ended after <elapse> (ExecMainExitTimestamp) and is
# no longer running; prints that time.
pass_ran_after() {
    local end=$((SECONDS + $2)) t
    while :; do
        t=$(unit_time relical-jobs.service ExecMainExitTimestamp)
        if [ "$t" -ge "$1" ] && [ "$(px 'systemctl is-active relical-jobs.service' || true)" != activating ]; then
            printf '%s' "$t"
            return 0
        fi
        [ $SECONDS -lt $end ] || fail "relical-jobs.service ran no pass after $(at_local "$1" '%H:%M:%S') within $2 seconds (last exit $(at_local "$t" '%H:%M:%S'))"
        sleep 3
    done
}

# due_started <job> <slot> <log mark>: waits until a backup --due pass has
# started the job for <slot> (the note "job J started, due at <slot>"),
# at most START_BUDGET seconds after the slot, and checks with
# log_due_start that every start of the job since the mark was the pass's.
# Prints how many seconds after the slot it started.
due_started() {
    local j=$1 slot=$2 mark=$3 line t s
    until line=$(log_since "$mark" | log_due_start "$j" 2>/dev/null); do
        [ "$(now_s)" -lt $((slot + START_BUDGET)) ] || fail "no backup --due pass started $j within $START_BUDGET seconds of its slot $(at_local "$slot" '%H:%M'): $(log_since "$mark" | log_due_start "$j" 2>&1 | tail -n 1)"
        sleep 10
    done
    t=$(px "date -d '$(cut -f1 <<<"$line")' +%s")
    s=$(px "date -d '$(cut -f2 <<<"$line")' +%s")
    [ "$s" = "$slot" ] || fail "$j was started for the slot $(cut -f2 <<<"$line"), not $(at_local "$slot" '%Y-%m-%dT%H:%M:%S%:z')"
    [ "$t" -ge "$slot" ] && [ $((t - slot)) -le "$START_BUDGET" ] || fail "$j started $((t - slot)) seconds after its slot, beyond the budget of $START_BUDGET"
    printf '%s' "$((t - slot))"
}

# regression_2: on the server upgraded from 0.3.0 (regression_1 left the
# job j1 there, Runs weekly in three days): the jobs timer that the job's
# add installed (upgrade_check showed none before it); a second job added
# over HTTP with its slot before the timer's next elapse, started by that
# elapse; the 0.3.0 night still backs up, lists and restores with both
# jobs; and a job's Run now beside the 0.3.0 forget waits for the
# repository instead of failing.
regression_2() {
    local mark j2 delay z before after night new r a out t n
    say "regression 5.2.1. the jobs timer, installed when the job was added"
    jobs_timer_installed "the upgraded 0.3.0 server with a job"
    [ "$(units030)" = "$UNITS030" ] || fail "the jobs timer changed a unit file or a calendar of the 0.3.0 timers"
    ok "the job's Add installed relical-jobs.timer and .service (none after the upgrade from 0.3.0 without a job): the package's templates byte for byte, enabled and waiting, every 15 minutes; the 0.3.0 timers' units and calendars, relical-backup.timer among them, unchanged"

    say "regression 5.2.2. a job added with its slot before the next elapse, started by it"
    z=$(px 'date "+%Z%z"')
    wait_elapse_gap
    runs_post daily "$(at_local "$SLOT" '%H:%M')"
    mark=$(log_mark)
    login admin admin
    add_job 'Daily sites' files,leave,db 0/7/0/0/0 "$D030"
    j2=$JOB_ID
    [ "$(now_s)" -lt "$SLOT" ] || fail "the job was saved after its slot"
    jt <(cfg_job "$j2") '.enabled and .runs.every == "daily" and .runs.at == "'"$(at_local "$SLOT" '%H:%M')"'"' || fail "config.json after Add job: $(cfg_job "$j2")"
    before=$(snaps_of "$j2")
    [ -z "$before" ] || fail "$j2 has copies before its first run"
    delay=$(due_started "$j2" "$SLOT" "$mark")
    job_wait "$j2" "$(px "date -u -d @$((SLOT - 1)) +%Y-%m-%dT%H:%M:%SZ")" "$RUN_BUDGET" files db:example_wp
    after=$(px "$R snapshots --subscription example.test --job $j2")
    [ "$(count files <<<"$after")" = 1 ] && [ "$(count db:example_wp <<<"$after")" = 1 ] && jq -e --arg t "job:$j2" 'all(.[]; .tags | index($t))' <<<"$after" >/dev/null \
        || fail "the run of $j2 did not leave one copy of each tagged job:$j2: $(jq -c '[.[] | {id: .id[:8], tags}]' <<<"$after")"
    ok "'Daily sites' ($j2, daily at $(at_local "$SLOT" '%H:%M'), the container's zone $z) saved over HTTP with its slot before the timer's elapse at $(at_local "$ELAPSE" '%H:%M'); a backup --due pass started it $delay seconds after the slot (the pass's note and start line, no Run now; the timer as the package installs it); one copy of files and example_wp tagged job:$j2"

    say "regression 5.2.3. the 0.3.0 night with two jobs"
    plain_snaps > "$WORK/plain-reg2-0.json"
    before="$(snaps_of j1)$(snaps_of "$j2")"
    service_ran backup
    plain_snaps > "$WORK/plain-reg2-1.json"
    new=$(comm -13 <(ids < "$WORK/plain-reg2-0.json") <(ids < "$WORK/plain-reg2-1.json"))
    [ "$(grep -c . <<<"$new")" = 3 ] || fail "the night with two jobs added $(grep -c . <<<"$new") 0.3.0 copies, not 3"
    [ "$(snaps_of j1)$(snaps_of "$j2")" = "$before" ] || fail "the night with two jobs removed or added a job copy"
    night=$(jq -r --argjson n "$(jq -R . <<<"$new" | jq -s .)" '.[] | select(.id as $i | $n | index($i)) | select(.tags | index("files")) | .id[:8]' "$WORK/plain-reg2-1.json")
    listed files | grep -q "^$night" || fail "0.3.0 does not list the night's files copy $night"
    px 'rm -f /var/www/vhosts/example.test/httpdocs/relical-test.txt'
    asPanel "restore-run.php $(newId) --admin restore --subscription example.test --unit files --snapshot $night --path httpdocs/relical-test.txt" > "$WORK/restore-reg2.json" \
        || fail "restoring a file from the night's copy $night: $(cat "$WORK/restore-reg2.json")"
    [ "$(px "cat /var/www/vhosts/example.test/restored-*-$night/httpdocs/relical-test.txt")" = 'relical docker test file' ] || fail "the file restored from $night differs"
    px 'cp /var/www/vhosts/example.test/restored-*/httpdocs/relical-test.txt /var/www/vhosts/example.test/httpdocs/ && chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt && rm -rf /var/www/vhosts/example.test/restored-*'
    ok "relical-backup.service ran backup --all to its end with exit 0 beside two jobs: 3 new 0.3.0 copies, files $night listed and a file restored from it that matches; every copy of j1 and $j2 kept"

    say "regression 5.2.4. a job's Run now beside the 0.3.0 forget"
    # The 0.3.0 forget of one small repository holds it for a second or
    # two, less than Run now takes to reach it. So while its restic forget
    # runs, the SFTP container is paused (a destination that stalls, at
    # most 90 seconds, within the ssh keepalive of 120): the forget keeps
    # the repository until the Run now's backup has written its wait note.
    for a in 1 2 3; do
        mark=$(log_mark)
        t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
        docker exec "$P" bash -c "$R forget --all > /root/forget-all-reg2.json 2>&1" &
        r=$!
        docker exec "$P" bash -c 'for i in $(seq 1200); do pgrep -f "relical/r[e]stic .*forget" >/dev/null && exit 0; sleep 0.05; done; exit 1' \
            || { wait "$r" || true; fail "no restic forget process of the 0.3.0 forget --all was seen: $(px 'cat /root/forget-all-reg2.json' | head -c 600)"; }
        docker pause "$SFTP" >/dev/null
        press_run_now j1
        n=0
        until log_since "$mark" | jq -se --arg w "waiting for the repository of example.test at $D030" 'any(.[]; .event == "note" and .command == "backup" and .result == $w)' >/dev/null 2>&1 || [ $n -ge 90 ]; do
            sleep 1
            n=$((n + 1))
        done
        docker unpause "$SFTP" >/dev/null
        wait "$r" || fail "the 0.3.0 forget --all beside the Run now of j1: $(px 'cat /root/forget-all-reg2.json' | head -c 1500)"
        px 'cat /root/forget-all-reg2.json' > "$WORK/forget-all-reg2-$a.json"
        jt "$WORK/forget-all-reg2-$a.json" 'all(.[]; .ok == true) and any(.[]; .subscription == "example.test" and .action == "forget")' || fail "the 0.3.0 forget --all: $(cat "$WORK/forget-all-reg2-$a.json")"
        job_wait j1 "$t" "$RUN_BUDGET" files db:example_wp
        if out=$(log_since "$mark" | log_waits_for backup j1 forget '' forget example.test "$D030" 2> "$WORK/waits-reg2.err"); then break; fi
        grep -q 'it did not wait' "$WORK/waits-reg2.err" && [ "$a" -lt 3 ] || fail "the Run now of j1 beside the 0.3.0 forget: $(cat "$WORK/waits-reg2.err")"
        printf 'note: attempt %s: the 0.3.0 forget had let the repository go before the Run now of j1 reached it; again\n' "$a"
    done
    ok "while the 0.3.0 forget --all (with prune) ran restic forget (the SFTP container paused ${n} seconds to hold it there), Run now of j1 started; its backup wrote 'waiting for the repository of example.test at $D030', then '$out' after the forget's result, and both are OK (attempt $a; no place note)"

    # The next release must keep the second job too.
    KEPT030=$(kept030)
}

# slice_2_hold: the owner's lab. Over HTTP as a person would: the
# destination d1 and two jobs, Hourly sites (every hour at minute 0,
# Keep Hourly 24 and Daily 7) and Site archive (daily at 01:00, Keep
# everything), each run once by Run now, so the Jobs list, Overview and
# the restore page show both with an OK run and the next time. The
# timer runs as the package installs it.
slice_2_hold() {
    local jh ja
    login admin admin
    add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    [ "$DEST_ID" = d1 ] || fail "the first destination is $DEST_ID, not d1"
    runs_post hours 1 0
    add_job 'Hourly sites' files,leave,db 24/7/0/0/0 d1
    jh=$JOB_ID
    runs_post daily 01:00
    add_job 'Site archive' files,db everything d1
    ja=$JOB_ID
    [ "$jh $ja" = 'j1 j2' ] || fail "the jobs are $jh and $ja, not j1 and j2"
    JOB=j1 run_now hold-1
    JOB=j2 run_now hold-2
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-hold.html")" = 200 ] || fail "the Jobs list"
    fix_check jobslist "$WORK/jobs-hold.html"
    [ "$(grep -c 'relical-pill-ok">OK<' "$WORK/jobs-hold.html")" -ge 2 ] && [ "$(next_runs_listed "$WORK/jobs-hold.html")" = 2 ] \
        || fail "the Jobs list does not show both jobs OK with a next run"
    [ "$(get admin "$M" "$WORK/overview-hold-2.html")" = 200 ] && grep -qF '2 OK · 0 failed' "$WORK/overview-hold-2.html" && grep -q 'id="relical-run-all"' "$WORK/overview-hold-2.html" \
        || fail "Overview does not read '2 OK · 0 failed' with Run all jobs now"
    [ "$(get admin "$M/restore/index?dom_id=$DOM" "$WORK/restore-hold.html")" = 200 ] && grep -q '<option value="j1"' "$WORK/restore-hold.html" && grep -q '<option value="j2"' "$WORK/restore-hold.html" \
        || fail "the restore page of example.test does not offer both jobs"
    HOLD_NOTE=$(printf '%s\n' \
        "Set up: the destination Lab SFTP (sftp.example.test, port 2222, user u000000-sub1, folder relical) and two jobs, each run once:" \
        "Hourly sites (website files without log files, and databases; every hour at minute 0; Keep 24 hours and 7 days)" \
        "and Site archive (website files and databases; daily at 01:00; Keep every backup)." \
        "Hourly sites also runs by itself every hour on the hour, and Site archive every night at 01:00. The server checks for" \
        "due jobs every 15 minutes, so a job starts up to 15 minutes after its time." \
        "To try: Add a job with each Run this job choice; Turn off and Turn on on a job's page; Duplicate; Run all jobs now on Overview;" \
        "restore a file or a database of example.test from either job (Restore on Overview, then choose the job).")
    ok "Lab SFTP saved as d1; Hourly sites (j1, every hour at minute 0, Keep 24/7/0/0/0) and Site archive (j2, daily at 01:00, Keep every backup) added over HTTP and each run once by Run now, OK; the Jobs list shows both OK with their next run, Overview '2 OK · 0 failed' with Run all jobs now, the restore page of example.test both jobs"
}

slice_2() {
    local z mark jh ja jb t delay_h delay_a size dry n wait_note out arch ids_a f r id first rf j page before tile
    login admin admin

    say "slice 2.1 two jobs to one destination, started by the jobs timer"
    jobs_timer_installed "a fresh server with a job"
    z=$(px 'date "+%Z%z"')
    wait_elapse_gap
    mark=$(log_mark)
    runs_post hours 1 "$((10#$(at_local "$SLOT" '%M')))"
    add_job 'Hourly sites' files,leave,db 24/7/0/0/0 d1
    jh=$JOB_ID
    runs_post daily "$(at_local "$SLOT" '%H:%M')"
    add_job 'Site archive' files,db everything d1
    ja=$JOB_ID
    [ "$(now_s)" -lt "$SLOT" ] || fail "the jobs were saved after their slot"
    jt <(cfg_job "$jh") '.enabled and .runs == {"every": "hours", "hours": 1, "minute": '"$((10#$(at_local "$SLOT" '%M')))"', "at": "", "weekday": "", "month_day": ""}
        and .keep == {"hourly": 24, "daily": 7, "weekly": 0, "monthly": 0, "last": 0, "everything": false}' || fail "config.json of Hourly sites: $(cfg_job "$jh")"
    jt <(cfg_job "$ja") '.enabled and .runs.every == "daily" and .runs.at == "'"$(at_local "$SLOT" '%H:%M')"'"
        and .keep == {"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "last": 0, "everything": true}' || fail "config.json of Site archive: $(cfg_job "$ja")"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-s2-0.html")" = 200 ] || fail "the Jobs list"
    fix_check jobslist "$WORK/jobs-s2-0.html"
    n=$(list_time "$SLOT")
    [ "$(grep -c "<td class=\"relical-list-next-run relical-nowrap\">$n</td>" "$WORK/jobs-s2-0.html")" = 2 ] || fail "the Jobs list does not show both new jobs with the next run '$n'"
    grep -q '<td><span class="relical-nowrap">Every backup</span></td>' "$WORK/jobs-s2-0.html" || fail "the Jobs list does not show Keeps 'Every backup' for Site archive"
    delay_h=$(due_started "$jh" "$SLOT" "$mark")
    delay_a=$(due_started "$ja" "$SLOT" "$mark")
    t=$(px "date -u -d @$((SLOT - 1)) +%Y-%m-%dT%H:%M:%SZ")
    job_wait "$jh" "$t" "$RUN_BUDGET" files db:example_wp
    job_wait "$ja" "$t" "$RUN_BUDGET" files db:example_wp
    for j in "$jh" "$ja"; do
        out=$(px "$R snapshots --subscription example.test --job $j")
        [ "$(count files <<<"$out")" = 1 ] && [ "$(count db:example_wp <<<"$out")" = 1 ] && jq -e --arg t "job:$j" 'all(.[]; (.tags | index($t)) and (.tags | index("relical-job")))' <<<"$out" >/dev/null \
            || fail "the first run of $j did not leave one copy of each tagged job:$j: $(jq -c '[.[] | {id: .id[:8], tags}]' <<<"$out")"
    done
    [ "$(px "$R status --job $ja" | jq -r '.["example.test"].repository.forget.note')" = 'the job keeps everything (archive); nothing was forgotten or pruned' ] \
        || fail "the forget of Site archive: $(px "$R status --job $ja" | jq -c '.["example.test"].repository')"
    # From here on only the timer checks below may start Hourly sites:
    # its hourly slot moves to a daily one at the same time.
    runs_post daily "$(at_local "$SLOT" '%H:%M')"
    set_runs "$jh"
    jt <(cfg_job "$jh") '.runs.every == "daily"' || fail "Save of Hourly sites' Runs: $(cfg_job "$jh")"
    ok "Hourly sites ($jh, every hour at minute $(at_local "$SLOT" '%M'), Keep Hourly 24 and Daily 7) and Site archive ($ja, daily at $(at_local "$SLOT" '%H:%M'), Keep every backup) to d1, saved over HTTP before their slot $(at_local "$SLOT" '%H:%M') (the container's zone $z) and the timer's elapse at $(at_local "$ELAPSE" '%H:%M'), the Jobs list with that next run ('$n') and Keeps 'Every backup'; a backup --due pass started them $delay_h and $delay_a seconds after the slot (its notes and start lines, no Run now; the timer as the package installs it); each made one copy of files and example_wp tagged job:<id> and relical-job, Site archive's forget ran nothing ('the job keeps everything'); Hourly sites' Runs then saved as daily at the same time"

    say "slice 2.2 a forget beside a long backup in the same repository"
    # Big sites is saved and then turned off, so only Run now starts it
    # (its Runs, weekly three days ahead, never fall in this run either):
    # Run now runs a job that is off once.
    far_runs
    add_job 'Big sites' files 0/14/8/12/0 d1
    jb=$JOB_ID
    switch_job "$jb" off
    size=500
    while :; do
        px "rm -rf $W/httpdocs/relical-big && mkdir -p $W/httpdocs/relical-big && for i in \$(seq 1 $((size / 100))); do head -c 100M /dev/urandom > $W/httpdocs/relical-big/r\$i.bin; done"
        dry=$(dry_run "$W/httpdocs/relical-big")
        printf 'note: a dry run of %s MB of new random data took %s seconds\n' "$size" "$dry"
        [ "$dry" -lt 30 ] || break
        [ "$size" -lt 16000 ] || fail "a dry run of $size MB still took under 30 seconds"
        size=$((size * 2))
    done
    mark=$(log_mark)
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jb"
    docker exec "$P" bash -c 'for i in $(seq 1200); do pgrep -f "relical/r[e]stic .*backup .*job:'"$jb"'( |$)" >/dev/null && exit 0; sleep 0.1; done; exit 1' \
        || fail "no restic backup process of $jb was seen within two minutes of Run now"
    px "$R forget --job $jh" > "$WORK/forget-jh.json" || fail "forget --job $jh beside the backup of $jb: $(cat "$WORK/forget-jh.json")"
    jt "$WORK/forget-jh.json" 'length == 1 and .[0].ok == true and .[0].job == "'"$jh"'" and .[0].subscription == "example.test"' || fail "forget --job $jh: $(cat "$WORK/forget-jh.json")"
    job_wait "$jb" "$t" "$RUN_BUDGET" files
    wait_note=$(log_since "$mark" | log_waits_for forget "$jh" backup "$jb" backup example.test d1) \
        || fail "forget --job $jh beside the backup of $jb: $(log_since "$mark" | log_waits_for forget "$jh" backup "$jb" backup example.test d1 2>&1 | tail -n 1)"
    n=$(px "$R status --job $jb" | jq -r '.["example.test"].files.backup.seconds // 0 | floor')
    out=$(px "$R snapshots --subscription example.test --job $jb")
    [ "$(jq length <<<"$out")" = 1 ] && [ "$(count files <<<"$out")" = 1 ] && jq -e --arg t "job:$jb" 'all(.[]; (.tags | index($t)) and (.tags | index("relical-job")))' <<<"$out" >/dev/null \
        || fail "Run now of $jb, which is off, did not leave one copy of its website files tagged job:$jb: $(jq -c '[.[] | {id: .id[:8], tags}]' <<<"$out")"
    [ "$(log_since "$mark" | log_starts "$jb")" = 1 ] || fail "Run now of $jb, which is off, did not start it once"
    jt <(cfg_job "$jb") '.enabled == false' || fail "Big sites is no longer off after its Run now: $(cfg_job "$jb")"
    px "rm -rf $W/httpdocs/relical-big"
    ok "Big sites ($jb, Website files, Keep table, weekly on $RUNS_WEEKDAY at 01:00) saved and turned off; $size MB of new random data in example.test (a dry run of it $dry seconds); Run now of $jb while off ran it once: one new copy of its website files tagged job:$jb and relical-job, and it stays off; once its restic backup ran, forget --job $jh (with prune) as root: the forget wrote 'waiting for the repository of example.test at d1' and '$wait_note' after $jb's backup result for example.test (the backup took $n seconds), no place note, every result OK; the data then removed from the site"

    say "slice 2.3 Run all jobs now"
    mark=$(log_mark)
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    [ "$(get admin "$M" "$WORK/overview-s2.html")" = 200 ] || fail "Overview"
    grep -q 'id="relical-run-all-form"' "$WORK/overview-s2.html" || fail "Overview has no Run all jobs now"
    out=$(postForm admin "$M/jobs/run-all" "$WORK/overview-s2.html")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/index"' <<<"$out" || fail "Run all jobs now: $(head -c 600 <<<"$out")"
    msg_page admin "$M" "$WORK/overview-s2-run.html" 'Started: Hourly sites, Site archive, Website backup.' "Started on Overview after Run all jobs now"
    grep -qF 'Started: Hourly sites, Site archive, Website backup.' "$WORK/overview-s2-run.html" && grep -qF 'Backup jobs beyond 2 at once wait for a free place.' "$WORK/overview-s2-run.html" \
        || fail "Overview after Run all jobs now does not name the three jobs that are on: $(grep -o 'Started[^"<]*' "$WORK/overview-s2-run.html" | head -n 3)"
    ! grep -qF 'Big sites' "$WORK/overview-s2-run.html" || fail "Run all jobs now names Big sites, which is off"
    for j in j1 "$jh" "$ja"; do job_wait "$j" "$t" "$RUN_BUDGET" files db:example_wp; done
    [ "$(log_since "$mark" | log_starts "$jb")" = 0 ] || fail "Run all jobs now started Big sites, which is off"
    for j in j1 "$jh" "$ja"; do
        [ "$(log_since "$mark" | jq -sr --arg j "$j" "$LOG_JQ_DEFS"'starts($j) as $s | passes as $p | if any($s[]; .pid as $x | $p | index($x) != null) then "pass" else ($s | length) end')" = 1 ] || fail "Run all jobs now did not start $j once, by itself"
    done
    ok "Run all jobs now started Website backup (j1), Hourly sites and Site archive, each once, and not Big sites, which is off; Overview: 'Started: Hourly sites, Site archive, Website backup. Backup jobs beyond 2 at once wait for a free place.'; each run OK"

    say "slice 2.4 Site archive's third run"
    JOB=$ja run_now s2-3
    ids_a=$(snaps_of "$ja")
    [ "$(wc -l <<<"$ids_a")" = 6 ] || fail "Site archive does not hold 6 copies after three runs: $ids_a"
    ok "Site archive's third run (Run now): it holds all 6 copies of its three runs"

    say "slice 2.5 Turn off and Turn on (the timer elapses every minute: the lab's drop-in)"
    fast_timer on
    minute_ahead
    runs_post daily "$(at_local "$SLOT" '%H:%M')"
    set_runs "$jh"
    switch_job "$jh" off
    [ "$(now_s)" -lt "$SLOT" ] || fail "Turn off came after the slot"
    mark=$(log_mark)
    before=$(snaps_of "$jh")
    r=$(pass_ran_after "$ELAPSE" 300)
    [ "$(log_since "$mark" | log_starts "$jh")" = 0 ] && [ "$(snaps_of "$jh")" = "$before" ] || fail "Hourly sites, turned off, was started at the elapse at $(at_local "$ELAPSE" '%H:%M')"
    ok "Hourly sites' Runs saved as daily at $(at_local "$SLOT" '%H:%M'), then Turn off, both before that minute; the pass at $(at_local "$ELAPSE" '%H:%M') ran (ended $(at_local "$r" '%H:%M:%S')) and started nothing: no start line, no new copy (the timer elapsing every minute through the lab's drop-in)"
    first=$SLOT
    switch_job "$jh" on
    jt <(cfg_job "$jh") '.enabled and .runs_since > "'"$(px "date -u -d @$first +%Y-%m-%dT%H:%M:%SZ")"'"' || fail "Turn on did not move runs_since past the slot that fell while off: $(cfg_job "$jh")"
    mark=$(log_mark)
    ELAPSE=$(unit_time relical-jobs.timer NextElapseUSecRealtime)
    r=$(pass_ran_after "$ELAPSE" 300)
    [ "$(log_since "$mark" | log_starts "$jh")" = 0 ] && [ "$(snaps_of "$jh")" = "$before" ] || fail "Turn on ran the slot $(at_local "$first" '%H:%M') that fell while Hourly sites was off"
    ok "Turn on before the next elapse, nothing else set: the pass at $(at_local "$ELAPSE" '%H:%M') ran (ended $(at_local "$r" '%H:%M:%S')) and did not run the slot $(at_local "$first" '%H:%M') missed while off: no start line, no new copy (the lab's drop-in)"
    minute_ahead
    runs_post daily "$(at_local "$SLOT" '%H:%M')"
    mark=$(log_mark)
    set_runs "$jh"
    [ "$(now_s)" -lt "$SLOT" ] || fail "the Runs were saved after the slot"
    delay_h=$(due_started "$jh" "$SLOT" "$mark")
    job_wait "$jh" "$(px "date -u -d @$((SLOT - 1)) +%Y-%m-%dT%H:%M:%SZ")" "$RUN_BUDGET" files db:example_wp
    fast_timer off
    ok "Hourly sites' Runs saved as daily at $(at_local "$SLOT" '%H:%M'): a backup --due pass started it $delay_h seconds after that slot, its run and its forget (Keep Hourly 24, Daily 7) OK (the lab's drop-in); the drop-in removed, the jobs units byte for byte as before it, every 15 minutes again"

    say "slice 2.6 a 0.3.0 forget, then what Keep everything kept"
    px "$R forget --all" > "$WORK/forget-all-s2.json" || fail "forget --all: $(cat "$WORK/forget-all-s2.json")"
    jt "$WORK/forget-all-s2.json" 'all(.[]; .ok == true) and any(.[]; .subscription == "example.test" and .action == "forget")' || fail "forget --all: $(cat "$WORK/forget-all-s2.json")"
    docker exec "$SFTP" sh -c "ls $SREPO/example.test/snapshots" | LC_ALL=C sort > "$WORK/repo-ls-s2.txt"
    [ "$(comm -23 <(printf '%s\n' "$ids_a") "$WORK/repo-ls-s2.txt")" = '' ] || fail "a copy of Site archive is gone from the repository: $(comm -23 <(printf '%s\n' "$ids_a") "$WORK/repo-ls-s2.txt")"
    [ "$(snaps_of "$ja")" = "$ids_a" ] || fail "Site archive's copies changed"
    arch=$(px "$R snapshots --subscription example.test --job $ja" | jq -r 'sort_by(.time) | map(select(.tags | index("files"))) | .[0].id')
    B="$M/restore/files?dom_id=$DOM&job=$ja&snapshot=$arch&path=httpdocs"
    [ "$(get admin "$B" "$WORK/r-files-a.html")" = 200 ] && grep -qF 'relical-test.txt' "$WORK/r-files-a.html" || fail "Site archive's first copy of httpdocs does not list relical-test.txt"
    postForm admin "$B" "$WORK/r-files-a.html" "snapshot=$arch" path=httpdocs what=folder > "$WORK/r-files-a-post.json"
    id=$(restore_wait "$WORK/r-files-a-post.json" "the restore of httpdocs from Site archive")
    rf=$(px "ls -d $W/restored-*-${arch:0:8}")
    [ "$(px "sha256sum < $rf/httpdocs/relical-test.txt")" = "$(px "sha256sum < $W/httpdocs/relical-test.txt")" ] || fail "relical-test.txt restored from Site archive's first copy differs from the site's"
    px "rm -rf $W/restored-*"
    ok "after the forgets and prunes of Hourly sites (Keep 24/7), the slice 1 job's, and the 0.3.0 forget --all with prune: all 6 copies of Site archive's three runs are files in example.test's snapshots/ at the SFTP container (ls), and relical-test.txt restored from its first copy ${arch:0:8} (restore $id) matches the site's"

    say "slice 2.7 each job's restore page lists only its own copies"
    for j in j1 "$jh" "$ja" "$jb"; do
        page=$WORK/r-idx-$j.html
        [ "$(get admin "$M/restore/index?dom_id=$DOM&job=$j" "$page")" = 200 ] || fail "the restore points of $j"
        for f in $(px "$R snapshots --subscription example.test --job $j" | jq -r '.[] | select(.tags | index("files")) | .id'); do
            grep -q "snapshot=$f" "$page" || fail "the restore points of $j do not offer its copy ${f:0:8}"
        done
        for r in j1 "$jh" "$ja" "$jb"; do
            [ "$r" != "$j" ] || continue
            for f in $(px "$R snapshots --subscription example.test --job $r" | jq -r '.[] | select(.tags | index("files")) | .id'); do
                ! grep -q "snapshot=$f" "$page" || fail "the restore points of $j offer ${f:0:8} of $r"
            done
        done
    done
    [ "$(get admin "$M/restore/index?dom_id=$DOM" "$WORK/r-idx-s2.html")" = 200 ] || fail "the restore page of example.test"
    for j in j1 "$jh" "$ja" "$jb"; do grep -q "<option value=\"$j\"" "$WORK/r-idx-s2.html" || fail "the restore page's Job does not offer $j"; done
    ok "the restore page of example.test offers every job, Big sites (off) among them, and each job's restore points offer its own copies and none of another job's"

    say "slice 2.8 Duplicate, the Jobs list and Overview"
    [ "$(get admin "$M/jobs/add?from=$jh" "$WORK/job-dup.html")" = 200 ] || fail "Duplicate of Hourly sites"
    [ "$(form_value "$WORK/job-dup.html" job_name)" = 'Copy of Hourly sites' ] || fail "Duplicate does not fill the name 'Copy of Hourly sites': '$(form_value "$WORK/job-dup.html" job_name)'"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-s2-1.html")" = 200 ] || fail "the Jobs list"
    for f in 'Hourly sites' 'Site archive' 'Big sites' 'Website backup'; do grep -qF "$f" "$WORK/jobs-s2-1.html" || fail "the Jobs list lacks $f"; done
    grep -q 'relical-pill[^"]*">Off<' "$WORK/jobs-s2-1.html" || fail "the Jobs list does not show Big sites Off"
    [ "$(get admin "$M" "$WORK/overview-s2-1.html")" = 200 ] || fail "Overview"
    # Every job has run, Big sites (off) by its Run now, and none failed:
    # each of the four counts as OK or as a warning.
    tile=$(perl -0ne 'print "$1|$2" if /relical-tile-value">(\d+ OK · \d+ failed)<.*?relical-tile-note">(.*?)<\/div>/s' "$WORK/overview-s2-1.html" | sed 's/<[^>]*>//g; s/[[:space:]]\+/ /g')
    [[ $tile =~ ^([0-9]+)\ OK\ ·\ 0\ failed\|(([0-9]+)\ warnings?)? ]] && [ $((BASH_REMATCH[1] + ${BASH_REMATCH[3]:-0})) = 4 ] || fail "Overview's Jobs tile does not count the four jobs that ran, Big sites (off) among them, none failed: '$tile'"
    # SCREENS-4 8a: the notes name the job that is off, after the warnings and running notes.
    [[ $tile =~ \|([0-9]+\ warnings?\ ·\ )?([0-9]+\ running\ ·\ )?1\ off\ ·\ last\ run\  ]] || fail "Overview's Jobs tile does not note '1 off' for Big sites after its other notes: '$tile'"
    screen_require jobs/index jobs/add jobs/edit index/index restore/index restore/files
    ok "Duplicate opens Add job filled as 'Copy of Hourly sites'; the Jobs list shows the four jobs, Big sites Off; Overview's Jobs tile counts the four jobs that ran, Big sites (off) among them, none failed ('$tile')"
}

# dry_run <folder>: the seconds `restic backup --dry-run` of the folder
# takes against example.test's repository at d1 (it reads and hashes
# every file and stores nothing).
dry_run() {
    local repo sargs
    repo=$(px 'cat /etc/relical/config.json' | jq -r '.destinations.d1.repository | sub("\\{subscription\\}"; "example.test")')
    sargs=$(px 'cat /etc/relical/config.json' | jq -r '.destinations.d1.sftp_args')
    docker exec -e RESTIC_REPOSITORY="$repo" -e RESTIC_PASSWORD_FILE=/etc/relical/keys/example.test.key -e SARGS="$sargs" -e DIR="$1" "$P" \
        bash -c 's=$(date +%s); /usr/local/lib/relical/restic -o "sftp.args=$SARGS" --no-cache backup --dry-run --quiet --host relical-lab-dry-run "$DIR" >/dev/null || exit 1; echo $(($(date +%s) - s))' \
        || fail "the dry run of $1"
}

# ---------------------------------------------------------------------------
# Slice 3: a destination first, then a job that backs up the whole
# subscription (plan rev2, slice 3; SCREENS-3.md, cited by section).

# The readers of a page's HTML for slice 3: perl -e "$PAGE_PL" <what>
# <file> [<arg>] prints what the page holds (see each below); it exits 1
# when the page lacks what was asked for.
#   text <file>             what the extension's content shows (its
#                           scripts and styles left out, tags read as a
#                           space but strong, em, b, i, a and code dropped,
#                           entities read, spaces folded)
#   box <file> <id>         the text of the element with that id
#   select <file> <name>    the value of the chosen option of the select,
#                           or of its first when none is chosen
#   options <file> <name>   the select's options, "<value>=<text>" each,
#                           joined by "; "
#   row <file> <name>       the row of the page's first relical-table
#                           whose first cell reads <name>: its cells'
#                           text joined by " | ", a line break in a cell
#                           read as " / "
# shellcheck disable=SC2016
PAGE_PL='
use strict;
use warnings;
my ($what, $file, $arg) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
my ($c) = $html =~ m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s;
exit 1 unless defined $c;
$c =~ s{<(script|style)\b[^>]*>.*?</\1\s*>}{}gis;
sub unesc { my ($s) = @_; $s =~ s/&quot;/"/g; $s =~ s/&#0*39;/\x27/g; $s =~ s/&lt;/</g; $s =~ s/&gt;/>/g; $s =~ s/&nbsp;/ /g; $s =~ s/&middot;/\xc2\xb7/g; $s =~ s/&ndash;/\xe2\x80\x93/g; $s =~ s/&amp;/&/g; return $s; }
# text: an inline tag of words (strong, em, b, i, a, code) is dropped
# where it stands, every other tag read as a space.
sub text { my ($s) = @_; $s =~ s{</?(?:strong|em|b|i|a|code)\b[^>]*>}{}gi; $s =~ s/<[^>]*>/ /g; $s = unesc($s); $s =~ s/\s+/ /g; $s =~ s/^ | $//g; return $s; }
# element <markup> <id>: the inner markup of the element with that id, up
# to the closing tag that balances its opening one.
sub element {
    my ($s, $id) = @_;
    return undef unless $s =~ m{<(\w+)\b[^>]*\sid="\Q$id\E"[^>]*>}g;
    my ($tag, $start, $depth) = ($1, $+[0], 1);
    while ($s =~ m{<(/?)\Q$tag\E\b[^>]*?(/?)>}g) {
        next if $2 eq "/";
        $depth += $1 eq "/" ? -1 : 1;
        return substr($s, $start, $-[0] - $start) if $depth == 0;
    }
    return undef;
}
sub options { my ($s, $n) = @_; my ($sel) = $s =~ m{<select\b[^>]*\sname="\Q$n\E"[^>]*>(.*?)</select>}s; return () unless defined $sel; my @o; while ($sel =~ m{<option\b([^>]*)>(.*?)</option>}gs) { my ($a, $t) = ($1, $2); my ($v) = $a =~ /\svalue="([^"]*)"/; push @o, [$v // "", $a, text($t)]; } return @o; }
if ($what eq "text") { print text($c); }
elsif ($what eq "box") { my $e = element($c, $arg); exit 1 unless defined $e; print text($e); }
elsif ($what eq "select") { my @o = options($c, $arg); exit 1 unless @o; my ($s) = grep { $_->[1] =~ /\sselected\b/ } @o; print +($s // $o[0])->[0]; }
elsif ($what eq "options") { my @o = options($c, $arg); exit 1 unless @o; print join("; ", map { "$_->[0]=$_->[2]" } @o); }
elsif ($what eq "row") {
    my ($t) = $c =~ m{<table\b[^>]*\sclass="relical-table"[^>]*>(.*?)</table>}s;
    exit 1 unless defined $t;
    while ($t =~ m{<tr\b[^>]*>(.*?)</tr>}gs) {
        my @cells = map { my $x = $_; $x =~ s{<br\s*/?>}{ / }g; text($x) } $1 =~ m{<td\b[^>]*>(.*?)</td>}gs;
        next unless @cells && $cells[0] eq $arg;
        print join(" | ", @cells);
        exit 0;
    }
    exit 1;
} else { die "unknown reading $what\n"; }
'
# page <what> <file> [<arg>]: PAGE_PL's reading of a page; nothing when the
# page lacks it.
page() { perl -e "$PAGE_PL" "$@" || true; }

# The checks of Add a job as it opens (SCREENS-3 6a to 6i), on its HTML:
# perl -e "$JOB_ADD_PL" <file> prints one line per fault. NAME is the
# Name it must open with, NEXT_RUNS the Next runs line it must show, and
# DESTINATIONS "several" (the select opens on "Choose a destination") or
# the id of the one destination it opens on.
# shellcheck disable=SC2016
JOB_ADD_PL='
use strict;
use warnings;
my ($file) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
my ($c) = $html =~ m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s;
if (!defined $c) { print "no extension content\n"; exit 0; }
$c =~ s{<(script|style)\b[^>]*>.*?</\1\s*>}{}gis;
sub unesc { my ($s) = @_; $s =~ s/&quot;/"/g; $s =~ s/&#0*39;/\x27/g; $s =~ s/&lt;/</g; $s =~ s/&gt;/>/g; $s =~ s/&nbsp;/ /g; $s =~ s/&amp;/&/g; return $s; }
sub text { my ($s) = @_; $s =~ s/<[^>]*>/ /g; $s = unesc($s); $s =~ s/\s+/ /g; $s =~ s/^ | $//g; return $s; }
sub element {
    my ($s, $id) = @_;
    return undef unless $s =~ m{<(\w+)\b[^>]*\sid="\Q$id\E"[^>]*>}g;
    my ($tag, $start, $depth) = ($1, $+[0], 1);
    while ($s =~ m{<(/?)\Q$tag\E\b[^>]*?(/?)>}g) { next if $2 eq "/"; $depth += $1 eq "/" ? -1 : 1; return substr($s, $start, $-[0] - $start) if $depth == 0; }
    return undef;
}
sub box { my $e = element($c, $_[0]); return defined $e ? text($e) : undef; }
# inputs <name>: each input of that name as {value, checked, disabled}.
sub inputs { my ($n) = @_; my @i; while ($c =~ m{<input\b([^>]*)>}gs) { my $a = $1; next unless $a =~ /\sname="\Q$n\E"/; next if $a =~ /\stype="hidden"/; my ($v) = $a =~ /\svalue="([^"]*)"/; push @i, {value => $v // "", checked => $a =~ /\schecked\b/ ? 1 : 0, disabled => $a =~ /\sdisabled\b/ ? 1 : 0}; } return @i; }
sub options { my ($n) = @_; my ($sel) = $c =~ m{<select\b[^>]*\sname="\Q$n\E"[^>]*>(.*?)</select>}s; return () unless defined $sel; my @o; while ($sel =~ m{<option\b([^>]*)>(.*?)</option>}gs) { my ($a, $t) = ($1, $2); my ($v) = $a =~ /\svalue="([^"]*)"/; push @o, {value => $v // "", selected => ($a =~ /\sselected\b/ ? 1 : 0), text => text($t)}; } return @o; }
sub chosen { my @o = options($_[0]); return undef unless @o; my ($s) = grep { $_->{selected} } @o; return ($s // $o[0])->{value}; }
sub fault { print "$_[0]\n"; }
sub same { my ($what, $got, $want) = @_; fault("$what reads \"" . ($got // "(nothing)") . "\", not \"$want\"") if !defined $got || $got ne $want; }
same("the lead line", box("relical-job-lead"), "The usual settings are already chosen. Check the destination, then save.");
my @name = inputs("job_name");
same("Name", @name ? $name[0]{value} : undef, $ENV{NAME});
my $radio = sub {
    my ($n, $want, @off) = @_;
    my @i = inputs($n);
    my @on = map { $_->{value} } grep { $_->{checked} } @i;
    same("the chosen $n", join(",", @on), $want);
    for my $v (@off) { my ($x) = grep { $_->{value} eq $v } @i; if (!defined $x) { fault("$n has no choice $v"); } elsif (!$x->{disabled}) { fault("the choice $v of $n is not disabled"); } }
};
$radio->("job_back_up", "whole");
my %src = map { $_->{value} => $_ } inputs("job_sources[]");
# SCREENS-4 section 4: the four parts live and ticked on a blank job.
same("the ticks of Back up", join(",", map { $_->{value} . ($_->{checked} ? "+" : "") . ($_->{disabled} ? "(disabled)" : "") } inputs("job_sources[]")), "panel-config+,mail+,files+,db+");
# SCREENS-4 3a: the five choices live, The whole server chosen.
$radio->("job_covers", "server");
same("the choices of Subscriptions", join(",", map { $_->{value} . ($_->{disabled} ? "(disabled)" : "") } inputs("job_covers")), "server,switched_on,plans,clients,subscriptions");
same("the count of The whole server", box("relical-job-count"), "1 subscription");
# SCREENS-4 3d: Except live, with its helper.
my $except = element($c, "relical-job-except");
fault("Except is not a live \"Choose subscriptions\" button with its helper") unless defined $except && $except =~ m{<button type="button" class="relical-button" id="relical-job-except-button"[^>]*>Choose subscriptions</button>}
    && $except !~ /aria-disabled|not yet available/ && text($except) =~ /^Except Choose subscriptions Left out of this job although the choice above includes them\.$/;
same("the choices of Run this job", join(", ", map { "$_->{value}=$_->{text}" } options("job_runs_every")), "daily=Daily, hours=Hourly, weekly=Weekly, monthly=Monthly, none=Only when I press Run now");
my %runs = (job_runs_every => "daily", job_runs_at_hour => "01", job_runs_at_minute => "00", job_runs_hours => "6", job_runs_minute => "0", job_runs_weekday => "sunday", job_runs_month_day => "1");
same("$_", chosen($_), $runs{$_}) for sort keys %runs;
$radio->("job_keep_mode", "table");
my %keep = (hourly => 0, daily => 14, weekly => 8, monthly => 12, yearly => 0, last => 0);
for my $k (sort keys %keep) { my @i = inputs("job_keep_$k"); same("job_keep_$k", @i ? $i[0]{value} : undef, $keep{$k}); }
same("the Backup type row", box("relical-job-type"), "Backup type Incremental Each run stores only what changed; every backup restores on its own.");
my @d = options("job_destination");
if ($ENV{DESTINATIONS} eq "several") {
    fault("Destination does not open on \"Choose a destination\" first and chosen: " . join("; ", map { "$_->{value}=$_->{text}" . ($_->{selected} ? " (chosen)" : "") } @d))
        unless @d > 2 && $d[0]{value} eq "" && $d[0]{text} eq "Choose a destination" && !grep { $_->{selected} && $_->{value} ne "" } @d;
} else {
    same("the chosen destination", chosen("job_destination"), $ENV{DESTINATIONS});
}
my $zone = box("relical-runs-zone") // "";
fault("the time zone line reads \"$zone\"") unless $zone =~ /^Time zone: \S.*, the server\x27s\.$/;
same("the Next runs line", box("relical-next-runs"), $ENV{NEXT_RUNS});
my $result = box("relical-keep-result") // "";
if ($result =~ /^After a year of daily runs this keeps ([0-9]+) backups; the oldest is (about [0-9]+ months|about a year) old\. The newest backup always stays\.$/) {
    fault("the result line counts $1 backups, not 28 to 31") if $1 < 28 || $1 > 31;
} else { fault("the result line reads \"$result\""); }
same("the Keep helper", box("relical-keep-help"), "Days, weeks, months and years without a backup are not counted. A backup that any line keeps stays.");
'

# folder_listing <container> <folder>: every file and folder under <folder>
# in that container, one per line, sorted: its type, mode, owner and
# path, and of a file its size and SHA-256. No times: a test that adds
# and removes a file of its own changes the times of the folder, and only
# those (S3-E4's lab).
folder_listing() {
    docker exec -e D="$2" "$1" sh -c 'find "$D" | LC_ALL=C sort | while IFS= read -r f; do
            if [ -d "$f" ] && [ ! -L "$f" ]; then stat -c "%F %a %U:%G %n" "$f"
            elif [ -f "$f" ] && [ ! -L "$f" ]; then printf "%s %s\n" "$(stat -c "%F %a %U:%G %s %n" "$f")" "$(sha256sum < "$f" | cut -c1-64)"
            else stat -c "%F %a %U:%G %s %n" "$f"; fi
        done' || fail "could not list $2 in $1"
}

# forget_line <job>: runs the job's forget (relical forget --job, as root)
# and prints the command line of the restic forget it starts, as `pgrep
# -af` shows it, without the process id, read while the SFTP container is
# paused so that restic is held at the repository; then lets it finish and
# checks its result. No command prints these arguments (ForgetJobArgs
# only builds them). Up to three tries when a forget ends before it is
# seen.
forget_line() {
    local j=$1 a r line
    for a in 1 2 3; do
        line=
        docker exec "$P" bash -c "$R forget --job $j > /root/forget-line-$j.json 2>&1" &
        r=$!
        if docker exec "$P" bash -c 'for i in $(seq 1200); do pgrep -f "relical/r[e]stic .* forget --tag job:'"$j"' " >/dev/null && exit 0; sleep 0.05; done; exit 1'; then
            docker pause "$SFTP" >/dev/null
            line=$(px "pgrep -af 'relical/r[e]stic .* forget --tag job:$j '" | cut -d' ' -f2-) || line=
            docker unpause "$SFTP" >/dev/null
        fi
        wait "$r" || fail "forget --job $j: $(px "cat /root/forget-line-$j.json" | head -c 1500)"
        px "cat /root/forget-line-$j.json" | jq -e --arg j "$j" 'length > 0 and all(.[]; .ok == true and .job == $j)' >/dev/null \
            || fail "forget --job $j: $(px "cat /root/forget-line-$j.json" | head -c 1500)"
        [ "$(grep -c . <<<"$line")" -le 1 ] || fail "more than one restic forget of $j: $line"
        if [ -n "$line" ]; then printf '%s\n' "$line"; return 0; fi
        printf 'note: attempt %s: the forget of %s ended before its command line was read; again\n' "$a" "$j" >&2
    done
    fail "the restic forget of $j was never seen running in three tries"
}

# forget_tail <line>: the restic arguments from "forget" on; forget_head
# <line>: what stands before them (the restic binary and its global
# options). The global options' sftp.args hold spaces, never " forget --tag ".
forget_tail() { printf 'forget --tag %s' "${1#* forget --tag }"; }
forget_head() { printf '%s' "${1%% forget --tag *}"; }

# mail_counts: alice@example.test's folders as Dovecot lists them, one
# "<name><TAB><messages>" per line, sorted; a folder that is only the
# parent of others reads "-". Each folder is asked by its own name: the
# lab's Dovecot matches no folder for "*" in mailbox status (S3-E7).
mail_counts() {
    docker exec -i "$P" bash -s <<'EOS' | LC_ALL=C sort
doveadm mailbox list -u alice@example.test | while IFS= read -r f; do
    if n=$(doveadm mailbox status -u alice@example.test messages -- "$f" 2>/dev/null | sed -n 's/.* messages=\([0-9][0-9]*\)$/\1/p') && [ -n "$n" ]; then
        printf '%s\t%s\n' "$f" "$n"
    else
        printf '%s\t-\n' "$f"
    fi
done
EOS
}

# jobs_idle <budget>: waits until no job's service is running and no job
# holds its lock.
jobs_idle() {
    local end=$((SECONDS + $1))
    until px 'systemctl list-units --no-legend --state=active,activating,deactivating "relical-job-*.service" | grep -q . && exit 1
            for l in /var/lib/relical/locks/job-*.lock; do [ -e "$l" ] || continue; flock -n "$l" true || exit 1; done'; do
        [ $SECONDS -lt $end ] || fail "jobs still running after $1 seconds: $(px 'systemctl list-units --no-legend "relical-job-*.service"')"
        sleep 5
    done
}

# list_row <page> <name>: the row named <name> of the page's list, as
# PAGE_PL reads it; fails when the list has no such row.
list_row() {
    local r
    r=$(perl -e "$PAGE_PL" row "$1" "$2") || fail "$(basename "$1") lists no row named '$2'"
    printf '%s' "$r"
}

# next_daily <HH:MM> <n>: the n-th next slot of a daily job at HH:MM after
# the container's clock, as seconds since the epoch (the container's, the
# core's, zone).
next_daily() {
    local t now i k=0
    now=$(now_s)
    for i in $(seq 0 $(($2 + 1))); do
        t=$(px "date -d 'today $1 $i days' +%s")
        if [ "$t" -gt "$now" ]; then k=$((k + 1)); fi
        if [ "$k" = "$2" ]; then printf '%s' "$t"; return 0; fi
    done
    fail "no $2-th daily slot at $1"
}
# next_weekday <day> <HH:MM>: the next slot of a weekly job, as seconds.
next_weekday() {
    local t now i
    now=$(now_s)
    for i in 0 1 2 3 4 5 6 7; do
        t=$(px "date -d 'today $2 $i days' +%s")
        if [ "$t" -gt "$now" ] && [ "$(px "LC_ALL=C date -d @$t +%A" | tr '[:upper:]' '[:lower:]')" = "$1" ]; then printf '%s' "$t"; return 0; fi
    done
    fail "no $1 at $2 in the next eight days"
}

# test_said <answer file> <ok|failed> <message>: the answer of Test
# connection (op=test or op=probe) is OK (or Failed) with exactly that
# message (SCREENS-3 4d, 4e).
test_said() {
    local want=true
    [ "$2" = ok ] || want=false
    jq -e --argjson ok "$want" --arg m "$3" '.ok == $ok and .message == $m' "$1" >/dev/null \
        || fail "Test connection answered $(cat "$1"), not ok $want with '$3'"
}

# ---------------------------------------------------------------------------
# The slice 3 fix pass (tasks S3-F1 to S3-F4; browser-check.md, "Screens of
# slice 3"): what a browser found that the checks above could not see,
# checked over HTTP as far as HTTP shows it. Each check failed on the first
# release 4 package (relical-0.4.0-S3-L2-bbc896c.zip; TEST-PLAN.md, "v2
# slice 3: the fix pass").

# The status messages of a page: perl -e "$STATUS_PL" <file> prints each
# box Plesk shows at the top of the page as "<level><TAB><text>". Plesk
# writes them into the page's data as JSON ("data":{"status":[...]}), not
# as elements (S3-F1); a page without that data exits 2.
# shellcheck disable=SC2016
STATUS_PL='
use strict;
use warnings;
use JSON::PP;
binmode(STDOUT, ":encoding(UTF-8)");
my ($file) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
my $key = q|"data":{"status":|;
my $at = index($html, $key);
exit 2 if $at < 0;
my ($list) = JSON::PP->new->utf8->decode_prefix(substr($html, $at + length($key)));
exit 2 unless ref($list) eq "ARRAY";
for my $m (@$list) { my $t = $m->{content} // ""; $t =~ s/\s+/ /g; printf "%s\t%s\n", $m->{status} // "", $t; }
'
# page_status <page>: STATUS_PL's reading; fails when the page has no
# status data.
page_status() {
    local out
    out=$(perl -e "$STATUS_PL" "$1") || fail "$(basename "$1") carries no status messages in Plesk's page data"
    printf '%s' "$out"
}

# no_error_box <page> <what> <words>...: the page shows no error box at the
# top and no status message with any of the words (browser-check.md,
# slice 3, finding 2: a refusal answered to the form must not wait in the
# session for the next page).
no_error_box() {
    local f=$1 what=$2 s w
    shift 2
    s=$(page_status "$f")
    ! grep -q $'^error\t' <<<"$s" || fail "$what shows an error box: $(tr '\n' ';' <<<"$s")"
    for w in "$@"; do
        ! grep -qF -- "$w" <<<"$s" || fail "$what shows a status message with '$w': $(tr '\n' ';' <<<"$s")"
    done
}

# msg_page <cookie> <path> <page file> <message> <what>: the page a
# redirect led to shows the status message the action queued for it.
# Plesk can answer the form post before the session that holds the
# queued message is written, so a GET sent at once can miss it and the
# page after show it (S3-F2's lab, once in three runs). When the first GET
# misses it, the page is read a second time before the check fails. Each
# reading is kept in $WORK/msg-after-redirect.tsv ("<what><TAB>first" or
# "<what><TAB>second"); the summary counts them.
msg_page() {
    local c=$1 path=$2 f=$3 msg=$4 what=$5
    [ "$(get "$c" "$path" "$f")" = 200 ] || fail "$what: GET $path"
    if page_status "$f" | cut -f2 | grep -qF -- "$msg"; then
        printf '%s\tfirst\n' "$what" >> "$WORK/msg-after-redirect.tsv"
        return 0
    fi
    printf 'note: %s: the first GET of %s after the redirect did not show "%s" (%s); reading it again\n' "$what" "$path" "$msg" "$(page_status "$f" | tr '\n' ';')"
    [ "$(get "$c" "$path" "$f")" = 200 ] || fail "$what: GET $path"
    page_status "$f" | cut -f2 | grep -qF -- "$msg" || fail "$what: neither the first nor a second GET of $path shows '$msg': $(page_status "$f" | tr '\n' ';')"
    printf '%s\tsecond\n' "$what" >> "$WORK/msg-after-redirect.tsv"
}

# HOST_ROW_RULES: the Host row of Add a destination and of a destination's
# page as S3-F1 draws it (browser-check.md, slice 3, findings 1 and 3):
# a wrapping flex line with Port and Check host key in it, the Port row's
# ::before and ::after (Plesk's clearing block) off, and the two error
# lines under it, in that order. Since S4-V2 (SCREENS-4 V4a, measured
# 17 November) the line stands on one baseline, the host key box gives
# Check host key and its result line to it (display: contents), and the
# result takes a line of its own under the whole row, after Host's and
# Port's errors, starting at the Host field's x (release 4's order 5,
# 6, 7); the result line is a helper line, at most 500 px wide.
HOST_ROW_RULES=(
    '#dest_host-form-row > .field-value { display: flex; flex-wrap: wrap; align-items: baseline; }'
    '#dest_host-form-row #dest_port-form-row, #dest_host-form-row #dest_port-form-row > .field-value { display: contents; }'
    '#dest_host-form-row #dest_port-form-row::before, #dest_host-form-row #dest_port-form-row::after { content: none; display: none; }'
    '#relical-dest-host-key { display: contents; }'
    '#relical-check-host-key { margin: 0 0 0 8px; vertical-align: baseline; white-space: nowrap; }'
    '#relical-host-key { overflow-wrap: anywhere; }'
    '#dest_host-errors, #dest_port-errors, #relical-host-key-line { flex: 0 0 100%; }'
    '#dest_host-errors { order: 5; } #dest_port-errors { order: 6; } #relical-host-key-line { order: 7; }'
    '.relical-hint { display: block; margin-top: 4px; max-width: 500px; font-size: 12px; }'
)
# host_row_rules <page>: the page's own content holds every rule of
# HOST_ROW_RULES (fix pass check 7).
host_row_rules() {
    local missing
    missing=$(RULES=$(printf '%s\n' "${HOST_ROW_RULES[@]}") perl -0ne 'my ($c) = m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s; $c //= ""; for my $r (split /\n/, $ENV{RULES}) { print "$r | " if index($c, $r) < 0; }' "$1")
    [ -z "$missing" ] || fail "$(basename "$1") lacks the Host row rules: $missing"
}

# dest_taken <Add a destination page> <fingerprint>: Save with the name of
# Lab SFTP, which is taken, is refused under Name with no redirect and
# stores nothing, and the Destinations page opened next shows no error
# box (fix pass check 1).
dest_taken() {
    local n0 out
    n0=$(px 'ls /etc/relical/destinations' | grep -c '\.json$')
    out=$(postForm admin "$M/index/destination-add" "$1" 'dest_name=Lab SFTP' dest_type=sftp dest_host=sftp.example.test dest_port=2222 dest_user=u000000-sub1 dest_path=relical2 "dest_fingerprint=$2")
    jq -e '.formMessages.dest_name == ["Name is already used by another destination."] and (.redirect // null) == null' <<<"$out" >/dev/null \
        || fail "Save on Add a destination with the taken name Lab SFTP was not refused under Name alone: $(head -c 600 <<<"$out")"
    [ "$(px 'ls /etc/relical/destinations' | grep -c '\.json$')" = "$n0" ] || fail "the refused Save stored a destination: $(px 'ls -l /etc/relical/destinations')"
    [ "$(get admin "$M/index/destinations" "$WORK/s3-dests-taken.html")" = 200 ] || fail "the Destinations tab after the refused Save"
    no_error_box "$WORK/s3-dests-taken.html" "the Destinations tab opened after the refused Save" 'already used'
}

# scan_closed <Add a destination page>: Check host key of a port where no
# SSH server answers (2223) says SCREENS-3 4c's sentence for a host that
# gives no key (fix pass check 2; finding 11).
scan_closed() {
    local want='sftp.example.test gave no ED25519 host key on port 2223. Check the host name and the port, and that the backup server lets this server in, then press Check host key again.'
    post admin "$M/index/destination-check" "$1" "op=scan&id=&host=sftp.example.test&port=2223" > "$WORK/s3-scan-2223.json"
    jq -e --arg m "$want" '.ok == false and .message == $m' "$WORK/s3-scan-2223.json" >/dev/null \
        || fail "Check host key of port 2223 answered $(cat "$WORK/s3-scan-2223.json"), not ok false with '$want'"
}

# result_script_after <Add a job page>: the script that fills the result
# line under Keep (the one that looks up cfg.lines.result) stands after
# the line #relical-keep-result in the page (fix pass check 6; finding 4).
result_script_after() {
    perl -0ne 'my ($c) = m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s; exit 2 unless defined $c; my $r = index($c, q{id="relical-keep-result"}); my $s = -1; while ($c =~ m{<script\b[^>]*>(.*?)</script\s*>}gs) { if (index($1, q{getElementById(cfg.lines.result)}) >= 0) { $s = $-[0]; last; } } print "$r $s"; exit(($r >= 0 && $s > $r) ? 0 : 1)' "$1" > "$WORK/s3-result-script.txt" \
        || fail "on $(basename "$1") the script that fills the result line does not stand after #relical-keep-result (offsets in the content: the line, the script: $(cat "$WORK/s3-result-script.txt"))"
}

# LIST_REFRESH: the Jobs list's own reload while a job runs (SCREENS-3
# section 8; finding 9).
LIST_REFRESH='<meta http-equiv="refresh" content="5;url=/modules/relical/index.php/jobs/index">'
job_held() { px "! flock -n /var/lib/relical/locks/job-$1.lock true"; }
# list_refresh_running <job>: while the job's run holds its lock, the
# Jobs list reloads itself (fix pass check 3, first half). The SFTP
# container is paused for the reading, so that the run cannot end
# between the two readings of the lock around it.
list_refresh_running() {
    local i
    for i in $(seq 1 40); do job_held "$1" && break; sleep 0.5; done
    job_held "$1" || fail "the run of $1 does not hold its lock, so the Jobs list's reload cannot be read"
    docker pause "$SFTP" >/dev/null
    if [ "$(get admin "$M/jobs/index" "$WORK/s3-jobs-running.html")" != 200 ]; then docker unpause "$SFTP" >/dev/null; fail "the Jobs tab while $1 runs"; fi
    if ! job_held "$1"; then docker unpause "$SFTP" >/dev/null; fail "the run of $1 ended while the Jobs list was read"; fi
    docker unpause "$SFTP" >/dev/null
    grep -qF "$LIST_REFRESH" "$WORK/s3-jobs-running.html" || fail "the Jobs list does not reload itself while $1 holds its lock: $(grep -o '<meta http-equiv="refresh"[^>]*>' "$WORK/s3-jobs-running.html" || echo 'no refresh')"
    grep -q 'relical-pill-info">Running' "$WORK/s3-jobs-running.html" || fail "the Jobs list does not show a job Running while $1 holds its lock"
}
# list_refresh_idle: when no job runs, the Jobs list does not reload
# itself (fix pass check 3, second half). A job the timer starts during
# the reading makes it read again.
list_refresh_idle() {
    local a
    for a in 1 2 3; do
        jobs_idle "$RUN_BUDGET"
        [ "$(get admin "$M/jobs/index" "$WORK/s3-jobs-idle.html")" = 200 ] || fail "the Jobs tab"
        if px 'for l in /var/lib/relical/locks/job-*.lock; do [ -e "$l" ] || continue; flock -n "$l" true || exit 1; done'; then
            ! grep -q 'http-equiv="refresh"' "$WORK/s3-jobs-idle.html" || fail "the Jobs list reloads itself with no job running: $(grep -o '<meta http-equiv="refresh"[^>]*>' "$WORK/s3-jobs-idle.html")"
            return 0
        fi
        printf 'note: a job started while the Jobs list was read; again\n'
    done
    fail "a job ran each of three times the idle Jobs list was read"
}

# restore_status_job <post answer> <job> <job name> <what>: a restore
# started from the job's restore pages keeps the job (fix pass check 5;
# finding 10): the redirect, and on the status page the reload, Reload
# now (both while it runs) and Back to the backups carry it, and Back's
# page names the job. Prints "running" or "finished", the state the
# status page was first read in.
restore_status_job() {
    local r f=$WORK/s3-status-$4.html refresh reload back state=finished
    r=$(jq -r '.redirect // empty' "$1")
    [[ $r == "$M/restore/status?dom_id=$DOM&id="*"&job=$2" ]] || fail "$4: the restore form led to '$r', not the status page with job=$2"
    [ "$(get admin "$r" "$f")" = 200 ] || fail "$4: GET $r"
    refresh=$(grep -o '<meta http-equiv="refresh" content="[^"]*"' "$f" | sed 's/.*;url=//; s/"$//; s/&amp;/\&/g') || refresh=
    reload=$(grep -o 'href="[^"]*">Reload now<' "$f" | sed 's/^href="//; s/">.*//; s/&amp;/\&/g') || reload=
    back=$(grep -o 'href="[^"]*">Back to the backups<' "$f" | sed 's/^href="//; s/">.*//; s/&amp;/\&/g') || back=
    if grep -qF 'The restore is running.' "$f"; then
        state=running
        [ "$refresh" = "$r" ] && [ "$reload" = "$r" ] || fail "$4: the status page while it runs reloads to '$refresh' and Reload now opens '$reload', not '$r'"
    else
        grep -qF '<strong>The restore has finished.</strong>' "$f" || fail "$4: the status page says neither that the restore runs nor that it has finished: $(page text "$f" | head -c 600)"
    fi
    [ "$back" = "$M/restore/index?dom_id=$DOM&job=$2" ] || fail "$4: Back to the backups opens '$back', not the backups of $2"
    [ "$(get admin "$back" "$WORK/s3-back-$4.html")" = 200 ] || fail "$4: GET $back"
    page text "$WORK/s3-back-$4.html" | grep -qF "These are the backups of the job $3." || fail "$4: Back to the backups does not name the job $3: $(page text "$WORK/s3-back-$4.html" | grep -o 'These are the backups of the job [^.]*\.' || echo 'no job line')"
    printf '%s' "$state"
}

# slice_3_hold: the owner's lab of slice 3 (SCREENS-3, "Check list for
# the hand-over"). Over HTTP as a person would, and nothing more:
# alice@example.test gets a few messages in INBOX and in one folder
# (through Dovecot), so that a mail restore shows something; the
# destination Lab SFTP (folder relical); and one job, Daily backup, with
# every value Add a job opens with (the whole subscription, the whole
# server, Daily at 01:00, Keep 14 days, 8 weeks, 12 months, 0 years,
# Leave out log files), saved with Save and run now and finished OK. Then
# it reads what he will see: Overview's steps Done, Done, Not available
# yet with the Jobs tile; the Jobs list's row of Daily backup with its
# last run and next run; the job's restore page with its Mail section.
# Test connection of the folders relical2 and relical3 (not saved) is OK
# and leaves each empty, for his own second destination. The jobs timer
# runs as the package installs it, with no drop-in.
slice_3_hold() {
    local jd t out want n f slots=() fp
    login admin admin
    docker exec -i "$P" bash -s <<'EOS' || fail "could not give alice more messages and a folder through Dovecot"
set -eu
doveadm mailbox create -u alice@example.test -- 'INBOX.Lab Folder'
while IFS='|' read -r f n; do
    for i in $(seq "$n"); do
        printf 'From: bob@example.test\r\nTo: alice@example.test\r\nSubject: %s %s\r\n\r\nA message for the slice 3 lab.\r\n' "$f" "$i" | doveadm save -u alice@example.test -m "$f"
    done
done <<'LIST'
INBOX|2
INBOX.Lab Folder|3
LIST
EOS
    add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    [ "$DEST_ID" = d1 ] || fail "the first destination is $DEST_ID, not d1"

    [ "$(get admin "$M/jobs/add" "$WORK/hold-job-add.html")" = 200 ] || fail "Add a job"
    for n in 1 2 3; do slots+=("$(list_time "$(next_daily 01:00 "$n")")"); done
    out=$(NAME='Daily backup' DESTINATIONS=d1 NEXT_RUNS="Next runs: ${slots[0]} · ${slots[1]} · ${slots[2]}." perl -e "$JOB_ADD_PL" "$WORK/hold-job-add.html")
    [ -z "$out" ] || fail "Add a job does not open with the usual settings: $(tr '\n' ';' <<<"$out")"
    [ "$(form_value "$WORK/hold-job-add.html" job_leave_out_logs)" = 1 ] || fail "Add a job does not open with Leave out Log files ticked"
    runs_post daily 01:00
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    out=$(postForm admin "$M/jobs/add" "$WORK/hold-job-add.html" 'job_name=Daily backup' job_back_up=whole job_covers=server job_leave_out_logs=1 job_destination=d1 "${RUNS_POST[@]}" \
        job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 job_run_now=1)
    jd=$(job_id 'Daily backup')
    [ "$jd" = j1 ] || fail "the first job is $jd, not j1"
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$jd"'"' <<<"$out" || fail "Save and run now of Daily backup did not lead to its page: $(head -c 600 <<<"$out")"
    msg_page admin "$M/jobs/edit?id=$jd" "$WORK/hold-jd.html" 'Job Daily backup saved. Daily backup started. This page shows when it has finished.' "J2 on the page of $jd after Save and run now"
    job_wait "$jd" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    cfg_job "$jd" | jq -e '.sources == ["files", "db", "mail", "panel-config"] and (has("whole_subscription") | not) and .runs.every == "daily" and .runs.at == "01:00" and .enabled == true
        and .keep == {"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0, "everything": false}' >/dev/null \
        || fail "config.json's entry of Daily backup: $(cfg_job "$jd")"
    px "cat /etc/relical/jobs/$jd.json" | jq -e '.whole_subscription == true and .sources == ["files", "db", "mail", "panel-config"]' >/dev/null || fail "the record of Daily backup: $(px "cat /etc/relical/jobs/$jd.json")"
    [ "$(px 'ls /etc/relical/jobs /etc/relical/destinations' | grep -c '\.json$')" = 2 ] || fail "the lab holds other records than d1 and j1: $(px 'ls -l /etc/relical/jobs /etc/relical/destinations')"

    [ "$(get admin "$M" "$WORK/overview-hold-3.html")" = 200 ] || fail "Overview"
    fix_check tabs "$WORK/overview-hold-3.html"
    fix_check steps "$WORK/overview-hold-3.html" "both|Lab SFTP, test OK {time}|Daily backup"
    grep -qF '1 OK · 0 failed' "$WORK/overview-hold-3.html" && grep -q 'id="relical-run-all"' "$WORK/overview-hold-3.html" \
        || fail "Overview does not show the Jobs tile '1 OK · 0 failed' with Run all jobs now"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-hold-3.html")" = 200 ] || fail "the Jobs tab"
    fix_check jobslist "$WORK/jobs-hold-3.html"
    out=$(list_row "$WORK/jobs-hold-3.html" 'Daily backup')
    want="Daily backup | The whole subscription | The whole server (1) | Lab SFTP | Daily at 01:00 | 14 days · 8 weeks · 12 months | OK "
    [[ $out == "$want"* ]] && [[ ${out#"$want"} =~ ^(today\ [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2}\ [0-9]{1,2}\ [A-Z][a-z]{2}(\ [0-9]{4})?\ [0-9]{2}:[0-9]{2})\ \|\ (.*)$ ]] && [ "${BASH_REMATCH[3]}" = "$(list_time "$(next_daily 01:00 1)")" ] \
        || fail "the Jobs list's row of Daily backup reads '$out', not '$want<time> | $(list_time "$(next_daily 01:00 1)")'"
    [ "$(get admin "$M/restore/index?dom_id=$DOM&job=$jd" "$WORK/restore-hold-3.html")" = 200 ] || fail "the restore points of Daily backup"
    grep -q '<h3 class="relical-section">Mail</h3>' "$WORK/restore-hold-3.html" && grep -q '>Restore mail</a>' "$WORK/restore-hold-3.html" \
        || fail "the restore points of Daily backup have no Mail section with Restore mail"

    fp=$(host_fp "$SFTP")
    [ "$(get admin "$M/index/destination-add" "$WORK/hold-dest-add.html")" = 200 ] || fail "Add a destination"
    for f in relical2 relical3; do
        [ -z "$(docker exec "$SFTP" find "/home/u000000-sub1/$f" -mindepth 1)" ] || fail "$f is not empty before its test"
        postForm admin "$M/index/destination-check" "$WORK/hold-dest-add.html" op=test type=sftp id= host=sftp.example.test port=2222 user=u000000-sub1 "path=$f" "fingerprint=$fp" > "$WORK/hold-test-$f.json"
        test_said "$WORK/hold-test-$f.json" ok "Relical wrote, read back and removed a test file in $f on sftp.example.test."
        [ -z "$(docker exec "$SFTP" find "/home/u000000-sub1/$f" -mindepth 1)" ] || fail "the test left something in $f: $(docker exec "$SFTP" find "/home/u000000-sub1/$f" -mindepth 1)"
    done
    [ "$(px 'ls /etc/relical/destinations' | grep -c '\.json$')" = 1 ] || fail "a test saved a destination: $(px 'ls -l /etc/relical/destinations')"
    jobs_timer_installed "the owner's lab"

    HOLD_NOTE=$(printf '%s\n' \
        "Set up: the destination Lab SFTP (SFTP server sftp.example.test, port 2222, user u000000-sub1, folder relical) and one job, Daily backup," \
        "with every value Add a job opens with (the whole subscription, the whole server, Daily at 01:00, Keep 14 days, 8 weeks, 12 months," \
        "0 years, Leave out log files), saved with Save and run now; its first run finished OK. alice@example.test has messages in INBOX" \
        "and in the folder Lab Folder. Server time is UTC. Daily backup runs by itself every night at 01:00; the server checks for due jobs" \
        "every 15 minutes, so a job starts up to 15 minutes after its time." \
        "For a second SFTP destination: Host sftp.example.test, Port 2222, User u000000-sub1, Folder relical2 or relical3 (relical holds" \
        "Lab SFTP); this server's key is already in that user's authorized_keys. The host key Check host key must show: $fp" \
        "For a folder destination: Path /var/backups/relical-lab; /var/www/vhosts/x shows the refusal." \
        "Passwords: admin's is ADMIN_PASS in panels/plesk/tests/docker/lab-lib.sh; alice@example.test's is the one lab_data gives her there." \
        "Webmail (Roundcube) for alice@example.test answers only at the name webmail.example.test, which the workstation does not" \
        "resolve, so it does not open from the browser here; after a mail restore, its status page names the new folder of the mailbox" \
        "and counts the messages restored.")
    ok "Lab SFTP saved as d1 and Daily backup ($jd) saved with Add a job's own values by Save and run now over HTTP, its first run OK (mail, files, example_wp, Plesk configuration); its record keeps whole_subscription, config.json does not; Overview: Done, Done, Not available yet ('Lab SFTP, test OK <time>', 'Daily backup') with '1 OK · 0 failed'; the Jobs list '$out'; the restore page of Daily backup has its Mail section; Test connection of relical2 and relical3 OK, each left empty, nothing saved; the jobs timer as installed, no drop-in"
}

slice_3() {
    local n f t page out before after decoy fp d dl jl jd jm jy jh ja jb host ly lh want snap0 pA pB dA dB mA id rf counts0 counts1 T sum ok_msg slots kept saved cfg0 tile st k
    login admin admin
    jh=$(job_id 'Hourly sites')
    ja=$(job_id 'Site archive')
    jb=$(job_id 'Big sites')

    say "slice 3.1 the tab pages, Not available yet, and Overview with a destination and jobs"
    n=$(px 'cat /etc/relical/config.json' | jq '.jobs | length')
    [ "$(get admin "$M" "$WORK/s3-overview.html")" = 200 ] || fail "Overview"
    fix_check tabs "$WORK/s3-overview.html"
    k=$(px 'cat /etc/relical/config.json' | jq '[.jobs[] | select(.enabled == false)] | length')
    # SCREENS-4 8a: step 2's line counts the jobs that are off.
    if [ "$k" = 0 ]; then fix_check steps "$WORK/s3-overview.html" "both|Lab SFTP, test OK {time}|$n jobs"; else fix_check steps "$WORK/s3-overview.html" "both|Lab SFTP, test OK {time}|$n jobs, $k off"; fi
    # SCREENS-4 V3 and V5: Run all jobs now in Plesk's blue; list times.
    fix_check mainbtn "$WORK/s3-overview.html" overview
    fix_check listdate "$WORK/s3-overview.html" overview
    # SCREENS-3 1c: the set-up block, the Jobs tile, Run all jobs now, the
    # Subscriptions table and the 0.3.0 link, in that order.
    perl -0ne 'my ($c) = m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s; my @at = map { index($c, $_) } (q{<div id="relical-setup">}, q{class="relical-tile-value"}, q{id="relical-run-all"}, q{<th>Subscription</th>}, q{<a href="/modules/relical/index.php/index/settings">0.3.0 settings, status and email archiving</a>}); exit((grep { $_ < 0 } @at) || join(",", @at) ne join(",", sort { $a <=> $b } @at) ? 1 : 0)' "$WORK/s3-overview.html" \
        || fail "Overview does not show the set-up block, the Jobs tile, Run all jobs now, the Subscriptions table and the 0.3.0 link in that order"
    for page in recovery settings log; do
        [ "$(get admin "$M/$page/index" "$WORK/s3-$page.html")" = 200 ] || fail "the $page tab"
        fix_check tabs "$WORK/s3-$page.html"
        fix_check notyet "$WORK/s3-$page.html"
    done
    ok "Overview with Lab SFTP and $n jobs: the six tabs; 'Set up backups in three steps' with Destinations Done ('Lab SFTP, test OK <time>'), Jobs Done ('$n jobs', with ', $k off' when $k of them are off), Recovery Not available yet and the recover line; then the Jobs tile, Run all jobs now ('btn action'), the Subscriptions table and the 0.3.0 link (SCREENS-3 1c), its times in the list form (SCREENS-4 V3, V5); Recovery, Settings and Log each only 'Not available yet in this version.'"

    say "slice 3.2 Add a destination and the Destinations list"
    [ "$(get admin "$M/index/destination-add" "$WORK/s3-dest-add.html")" = 200 ] || fail "Add a destination"
    fix_check destform "$WORK/s3-dest-add.html"
    # SCREENS-4 V1a and V4: the live rows' labels; Plesk's hint on every line.
    fix_check labels "$WORK/s3-dest-add.html" destadd
    fix_check hint "$WORK/s3-dest-add.html"
    [ "$(get admin "$M/index/destinations" "$WORK/s3-dests.html")" = 200 ] || fail "the Destinations tab"
    fix_check destlist "$WORK/s3-dests.html"
    fix_check mainbtn "$WORK/s3-dests.html" destinations
    fix_check listdate "$WORK/s3-dests.html" destinations
    out=$(list_row "$WORK/s3-dests.html" 'Lab SFTP')
    [[ $out =~ ^Lab\ SFTP\ \|\ SFTP\ server\ \|\ u000000-sub1@sftp\.example\.test,\ port\ 2222,\ folder\ relical\ \|\ OK\ (today\ [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2}\ [0-9]{1,2}\ [A-Z][a-z]{2}(\ [0-9]{4})?\ [0-9]{2}:[0-9]{2})$ ]] \
        || fail "the Destinations list's row of Lab SFTP reads '$out'"
    # The fix pass: the Host row's rules on both pages, Check host key of
    # a port without an SSH server, and a refused Save that leaves no
    # error for the next page.
    host_row_rules "$WORK/s3-dest-add.html"
    [ "$(get admin "$M/index/destination?id=d1" "$WORK/s3-d1-row.html")" = 200 ] || fail "the page of d1"
    host_row_rules "$WORK/s3-d1-row.html"
    fix_check hint "$WORK/s3-d1-row.html"
    scan_closed "$WORK/s3-dest-add.html"
    dest_taken "$WORK/s3-dest-add.html" "$(host_fp "$SFTP")"
    ok "Add a destination as SCREENS-3 4a and 4b draw it (the six Destination types, four greyed; Port and Check host key in the Host row; Sign in with; More options), with SCREENS-4's live labels and Plesk's hint on its lines (V1a, V4); Add a destination in 'btn action' and Last test in the list form (V3, V5); the Destinations list has Name, Destination type, Where, Last test and the row '$out'; Add a destination and the page of d1 hold the Host row's rules (a flex line, Port's row with no ::before or ::after, the error lines and the host key line under it); Check host key of port 2223 says 'sftp.example.test gave no ED25519 host key on port 2223. ... then press Check host key again.'; Save with the taken name Lab SFTP was refused under Name, stored nothing, and the Destinations tab after it shows no error box"

    say "slice 3.3 Test connection leaves the folder as it was"
    # A decoy named as a test file, with content of its own, beside
    # example.test's repository: the test must never take, change or
    # remove a file it did not write (rule 30).
    decoy=$SREPO/.relical-test-0000000000000000
    docker exec "$SFTP" sh -c "test ! -e $decoy && printf 'a file named like a test file, not written by Relical\n' > $decoy && chown 1001:100 $decoy && chmod 644 $decoy" || fail "could not put the decoy into $SREPO"
    docker exec "$SFTP" test -d "$SREPO/example.test" || fail "$SREPO holds no repository of example.test"
    before=$(folder_listing "$SFTP" "$SREPO")
    ok_msg='Relical wrote, read back and removed a test file in relical on sftp.example.test.'
    [ "$(get admin "$M/index/destination?id=d1" "$WORK/s3-d1.html")" = 200 ] || fail "the page of d1"
    for n in $(seq 1 10); do
        post admin "$M/index/destination-check" "$WORK/s3-d1.html" "op=probe&id=d1" > "$WORK/s3-probe-$n.json"
        test_said "$WORK/s3-probe-$n.json" ok "$ok_msg"
    done
    fp=$(host_fp "$SFTP")
    [ "$(get admin "$M/index/destination-add" "$WORK/s3-dest-add.html")" = 200 ] || fail "Add a destination"
    for n in $(seq 1 10); do
        postForm admin "$M/index/destination-check" "$WORK/s3-dest-add.html" op=test type=sftp id= host=sftp.example.test port=2222 user=u000000-sub1 path=relical "fingerprint=$fp" > "$WORK/s3-test-$n.json"
        test_said "$WORK/s3-test-$n.json" ok "$ok_msg"
    done
    after=$(folder_listing "$SFTP" "$SREPO")
    [ "$after" = "$before" ] || fail "twenty tests changed $SREPO: $(diff <(echo "$before") <(echo "$after") | head -n 20)"
    [ "$(docker exec "$SFTP" cat "$decoy")" = 'a file named like a test file, not written by Relical' ] || fail "the decoy $decoy changed"
    [ -z "$(docker exec "$SFTP" find /home/u000000-sub1/relical2 -mindepth 1)" ] || fail "relical2 is not empty before its test"
    postForm admin "$M/index/destination-check" "$WORK/s3-dest-add.html" op=test type=sftp id= host=sftp.example.test port=2222 user=u000000-sub1 path=relical2 "fingerprint=$fp" > "$WORK/s3-test-relical2.json"
    test_said "$WORK/s3-test-relical2.json" ok 'Relical wrote, read back and removed a test file in relical2 on sftp.example.test.'
    [ -z "$(docker exec "$SFTP" find /home/u000000-sub1/relical2 -mindepth 1)" ] || fail "the test left something in relical2: $(docker exec "$SFTP" find /home/u000000-sub1/relical2 -mindepth 1)"
    docker exec "$SFTP" rm "$decoy"
    ok "ten Test connections of d1 (op=probe) and ten of the typed values (op=test) each answered OK '$ok_msg'; $SREPO ($(wc -l <<<"$before") files and folders, example.test's repository and the decoy $(basename "$decoy") among them) is the same before and after, file for file (type, mode, owner, size, SHA-256), the decoy unchanged; a test of relical2 answered OK and left relical2 empty; the decoy then removed"

    say "slice 3.4 a folder on this server"
    postForm admin "$M/index/destination-check" "$WORK/s3-dest-add.html" op=test type=folder id= path=/var/www/vhosts/x > "$WORK/s3-folder-vhosts.json"
    test_said "$WORK/s3-folder-vhosts.json" failed "/var/www/vhosts/x is inside /var/www/vhosts, which holds the subscriptions' websites. Choose a folder outside it, for example /var/backups/relical."
    px 'test ! -e /var/backups/relical-link && ln -s /var/www/vhosts /var/backups/relical-link' || fail "could not make the link /var/backups/relical-link"
    postForm admin "$M/index/destination-check" "$WORK/s3-dest-add.html" op=test type=folder id= path=/var/backups/relical-link/x > "$WORK/s3-folder-link.json"
    test_said "$WORK/s3-folder-link.json" failed "/var/backups/relical-link/x leads to /var/www/vhosts/x, which is inside /var/www/vhosts, which holds the subscriptions' websites. Choose a folder outside it, for example /var/backups/relical."
    px 'test ! -e /var/www/vhosts/x' || fail "a refused test made /var/www/vhosts/x"
    px 'rm /var/backups/relical-link'
    px 'test ! -e /var/backups/relical-lab' || fail "/var/backups/relical-lab is there before its first test"
    postForm admin "$M/index/destination-check" "$WORK/s3-dest-add.html" op=test type=folder id= path=/var/backups/relical-lab > "$WORK/s3-folder-made.json"
    test_said "$WORK/s3-folder-made.json" ok 'Relical created the folder /var/backups/relical-lab, then wrote, read back and removed a test file in it.'
    [ -z "$(px 'find /var/backups/relical-lab -mindepth 1')" ] || fail "the test left something in /var/backups/relical-lab"
    add_folder_destination 'Local folder' /var/backups/relical-lab
    dl=$DEST_ID
    px 'cat /etc/relical/config.json' | jq -e --arg d "$dl" '.destinations[$d].repository == "/var/backups/relical-lab/{subscription}"' >/dev/null \
        || fail "config.json's entry of $dl: $(px 'cat /etc/relical/config.json' | jq -c --arg d "$dl" '.destinations[$d]')"
    far_runs
    add_job 'Local files' files 0/14/8/12/0 "$dl"
    jl=$JOB_ID
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jl"
    job_wait "$jl" "$t" "$RUN_BUDGET" files
    out=$(px "$R snapshots --subscription example.test --job $jl")
    [ "$(jq length <<<"$out")" = 1 ] && jq -e --arg t "job:$jl" 'all(.[]; (.tags | index("files")) and (.tags | index($t)) and (.tags | index("relical-job")))' <<<"$out" >/dev/null \
        || fail "Run now of $jl did not leave one files copy tagged job:$jl: $out"
    f=$(jq -r '.[0].id' <<<"$out")
    [ "$(px 'ls /var/backups/relical-lab/example.test/snapshots')" = "$f" ] || fail "the copy $f is not the one snapshot in /var/backups/relical-lab/example.test: $(px 'ls -R /var/backups/relical-lab | head -n 20')"
    page="$M/restore/files?dom_id=$DOM&job=$jl&snapshot=$f&path=httpdocs"
    [ "$(get admin "$page" "$WORK/s3-r-files.html")" = 200 ] && grep -qF 'relical-test.txt' "$WORK/s3-r-files.html" || fail "the folder destination's copy of httpdocs does not list relical-test.txt"
    postForm admin "$page" "$WORK/s3-r-files.html" "snapshot=$f" path=httpdocs what=folder > "$WORK/s3-r-files-post.json"
    id=$(restore_wait "$WORK/s3-r-files-post.json" "the files restore from the folder destination")
    rf=$(px "ls -d $W/restored-*-${f:0:8}")
    [ "$(px "sha256sum < $rf/httpdocs/relical-test.txt")" = "$(px "sha256sum < $W/httpdocs/relical-test.txt")" ] || fail "relical-test.txt restored from the folder destination differs from the site's"
    px "rm -rf $W/restored-*"
    ok "Test connection of /var/www/vhosts/x and of the link /var/backups/relical-link/x (to /var/www/vhosts) refused with SCREENS-3 4e's lines; /var/backups/relical-lab OK with 'Relical created the folder /var/backups/relical-lab, then wrote, read back and removed a test file in it.'; Local folder saved as $dl (type folder, no sftp block, config.json repository /var/backups/relical-lab/{subscription}); the job Local files ($jl, Website files) backed up to it by Run now ($f, the one snapshot under /var/backups/relical-lab/example.test) and httpdocs/relical-test.txt restored from it through the restore page (restore $id) matches the site's"

    say "slice 3.5 Add a job opens with the usual settings; jobs/next-runs"
    [ "$(get admin "$M/jobs/add" "$WORK/s3-job-add.html")" = 200 ] || fail "Add a job"
    slots=()
    for n in 1 2 3; do slots+=("$(list_time "$(next_daily 01:00 "$n")")"); done
    out=$(NAME='Daily backup' DESTINATIONS=several NEXT_RUNS="Next runs: ${slots[0]} · ${slots[1]} · ${slots[2]}." perl -e "$JOB_ADD_PL" "$WORK/s3-job-add.html")
    [ -z "$out" ] || fail "Add a job does not open with the usual settings: $(tr '\n' ';' <<<"$out")"
    # SCREENS-4 3a to 3d, section 4, V1a and V4.
    fix_check subs "$WORK/s3-job-add.html"
    fix_check parts "$WORK/s3-job-add.html"
    fix_check labels "$WORK/s3-job-add.html" jobadd
    fix_check hint "$WORK/s3-job-add.html"
    runs_post daily 01:00
    postForm admin "$M/jobs/next-runs" "$WORK/s3-job-add.html" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 seq=7 > "$WORK/s3-next-runs.json"
    jq -e --arg a "${slots[0]}" --arg b "${slots[1]}" --arg c "${slots[2]}" '.ok == true and .seq == 7 and .slots == [$a, $b, $c] and .kept >= 28 and .kept <= 31 and .never == false' "$WORK/s3-next-runs.json" >/dev/null \
        || fail "jobs/next-runs of the form's defaults: $(cat "$WORK/s3-next-runs.json"), not three slots ${slots[*]} and a kept count from 28 to 31"
    kept=$(jq .kept "$WORK/s3-next-runs.json")
    runs_post none
    postForm admin "$M/jobs/next-runs" "$WORK/s3-job-add.html" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 seq=8 > "$WORK/s3-next-runs-none.json"
    jq -e '.ok == true and .seq == 8 and .slots == [] and .never == true and .next_runs == ""' "$WORK/s3-next-runs-none.json" >/dev/null \
        || fail "jobs/next-runs with Only when I press Run now: $(cat "$WORK/s3-next-runs-none.json")"
    result_script_after "$WORK/s3-job-add.html"
    ok "the script that fills the result line stands after #relical-keep-result (offsets $(cat "$WORK/s3-result-script.txt")); Add a job opens as SCREENS-3 6b to 6i and SCREENS-4 3a to 4: Name 'Daily backup', The whole subscription (Plesk configuration, Mail, Website files, Databases ticked, all live), The whole server with '1 subscription' (the other four, their pickers and Except live; the four hidden lists), Daily at 01 : 00 with 'Next runs: ${slots[0]} · ${slots[1]} · ${slots[2]}.', Backup type Incremental, Keep these 0, 14, 8, 12, 0 years, 0, 'Choose a destination' first; jobs/next-runs of those values: ok, those three slots, $kept backups kept; with Only when I press Run now: no slots, never"

    say "slice 3.6 Save and run now: Daily backup, the whole subscription"
    # alice gets more messages and folders before the job's first run
    # (as run.sh makes hers, through Dovecot), for 3.8's restore.
    docker exec -i "$P" bash -s <<'EOS' || fail "could not give alice more messages and folders through Dovecot"
set -eu
while IFS='|' read -r f n; do
    [ "$f" = INBOX ] || doveadm mailbox create -u alice@example.test -- "$f"
    for i in $(seq "$n"); do
        printf 'From: bob@example.test\r\nTo: alice@example.test\r\nSubject: %s %s\r\n\r\nA message for the slice 3 lab.\r\n' "$f" "$i" | doveadm save -u alice@example.test -m "$f"
    done
done <<'LIST'
INBOX|2
INBOX.Lab Folder|3
INBOX.Projekte|4
LIST
EOS
    [ "$(get admin "$M/jobs/add" "$WORK/s3-job-add.html")" = 200 ] || fail "Add a job"
    runs_post daily 01:00
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    out=$(postForm admin "$M/jobs/add" "$WORK/s3-job-add.html" 'job_name=Daily backup' job_back_up=whole job_covers=server job_leave_out_logs=1 job_destination=d1 "${RUNS_POST[@]}" \
        job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 job_run_now=1)
    jd=$(job_id 'Daily backup')
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$jd"'"' <<<"$out" || fail "Save and run now of Daily backup did not lead to its page: $(head -c 600 <<<"$out")"
    msg_page admin "$M/jobs/edit?id=$jd" "$WORK/s3-jd.html" 'Job Daily backup saved. Daily backup started. This page shows when it has finished.' "J2 on the page of $jd after Save and run now"
    list_refresh_running "$jd"
    job_wait "$jd" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    cfg_job "$jd" | jq -e '.sources == ["files", "db", "mail", "panel-config"] and (has("whole_subscription") | not) and .runs.every == "daily" and .runs.at == "01:00"
        and .keep == {"hourly": 0, "daily": 14, "weekly": 8, "monthly": 12, "last": 0, "everything": false}' >/dev/null \
        || fail "config.json's entry of Daily backup: $(cfg_job "$jd")"
    px "cat /etc/relical/jobs/$jd.json" | jq -e '.whole_subscription == true and .sources == ["files", "db", "mail", "panel-config"]' >/dev/null || fail "the record of Daily backup: $(px "cat /etc/relical/jobs/$jd.json")"
    [ "$(get admin "$M/jobs/add" "$WORK/s3-job-add-2.html")" = 200 ] || fail "Add a job"
    [ "$(form_value "$WORK/s3-job-add-2.html" job_name)" = 'Daily backup 2' ] || fail "Add a job with Daily backup saved opens with the Name '$(form_value "$WORK/s3-job-add-2.html" job_name)', not 'Daily backup 2'"
    ok "Daily backup ($jd) saved by Save and run now: its page with 'Job Daily backup saved. Daily backup started. This page shows when it has finished.'; while its run held its lock the Jobs list reloaded itself every 5 seconds and showed it Running; the run backed up mail, files, example_wp and Plesk configuration; its record keeps whole_subscription true with sources files, db, mail, panel-config, and config.json's entry lists files, db, mail, panel-config with no whole_subscription key; Add a job now opens as 'Daily backup 2'"

    say "slice 3.7 job mail survives the 0.3.0 forget and another job's"
    for n in 1 2 3; do
        px "$R backup --all --no-forget" > "$WORK/s3-b030-$n.json" || { cat "$WORK/s3-b030-$n.json"; fail "backup --all --no-forget $n"; }
        if grep -q '"ok": false' "$WORK/s3-b030-$n.json"; then cat "$WORK/s3-b030-$n.json"; fail "a unit of backup --all --no-forget $n failed"; fi
    done
    for n in 1 2; do
        px "$R backup --job $jd --no-forget" > "$WORK/s3-bjob-$n.json" || { cat "$WORK/s3-bjob-$n.json"; fail "backup --job $jd --no-forget $n"; }
        jt "$WORK/s3-bjob-$n.json" 'all(.[]; .ok == true) and all(.[]; .action != "forget") and any(.[]; .unit == "mail")' || fail "backup --job $jd --no-forget $n: $(cat "$WORK/s3-bjob-$n.json")"
    done
    far_runs
    add_job 'Mail only' mail 0/14/8/12/0 d1
    jm=$JOB_ID
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jm"
    job_wait "$jm" "$t" "$RUN_BUDGET" mail
    px "$R snapshots --subscription example.test --job $jd" > "$WORK/s3-dA.json"
    px "$R snapshots --subscription example.test --job $jm" > "$WORK/s3-mA.json"
    plain_snaps > "$WORK/s3-pA.json"
    [ "$(count mail < "$WORK/s3-dA.json")" = 3 ] && [ "$(count files < "$WORK/s3-dA.json")" = 3 ] && [ "$(count db:example_wp < "$WORK/s3-dA.json")" = 3 ] && [ "$(count panel-config < "$WORK/s3-dA.json")" = 3 ] && [ "$(jq length "$WORK/s3-dA.json")" = 12 ] \
        || fail "Daily backup does not hold three copies of mail, files, example_wp and Plesk configuration: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/s3-dA.json")"
    [ "$(jq length "$WORK/s3-mA.json")" = 1 ] && [ "$(count mail < "$WORK/s3-mA.json")" = 1 ] || fail "Mail only does not hold one mail copy: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/s3-mA.json")"
    for j in "$jd" "$jm"; do
        jq -e --arg t "job:$j" '[.[] | select(.tags | index("mail"))] | length > 0 and all(.[]; (.tags | index($t)) and (.tags | index("relical-job")))' "$WORK/s3-$([ "$j" = "$jd" ] && echo d || echo m)A.json" >/dev/null \
            || fail "a mail copy of $j lacks job:$j or relical-job"
    done
    [ "$(count mail < "$WORK/s3-pA.json")" -ge 3 ] || fail "fewer than three 0.3.0 mail copies: $(jq -c '[.[] | {id: .id[:8], tags}]' "$WORK/s3-pA.json")"
    dA=$(ids < "$WORK/s3-dA.json")
    mA=$(ids < "$WORK/s3-mA.json")
    px "$R forget --all" > "$WORK/s3-forget-all.json" || { cat "$WORK/s3-forget-all.json"; fail "forget --all"; }
    jt "$WORK/s3-forget-all.json" 'all(.[]; .ok == true) and any(.[]; .subscription == "example.test" and .action == "forget")' || fail "forget --all: $(cat "$WORK/s3-forget-all.json")"
    [ "$(snaps_of "$jd")" = "$dA" ] || fail "forget --all removed a copy of Daily backup: $(diff <(echo "$dA") <(snaps_of "$jd"))"
    [ "$(snaps_of "$jm")" = "$mA" ] || fail "forget --all removed the copy of Mail only"
    plain_snaps > "$WORK/s3-pB.json"
    [ "$(ids < "$WORK/s3-pB.json")" = "$(retained030 "$WORK/s3-pA.json")" ] \
        || fail "forget --all did not thin the 0.3.0 copies to the oldest and newest of each unit: before $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/s3-pA.json"), after $(jq -c '[.[] | {id: .id[:8], time, tags}]' "$WORK/s3-pB.json")"
    pB=$(ids < "$WORK/s3-pB.json")
    px "$R forget --job $jd" > "$WORK/s3-forget-jd.json" || { cat "$WORK/s3-forget-jd.json"; fail "forget --job $jd"; }
    jt "$WORK/s3-forget-jd.json" 'length == 1 and .[0].ok == true and .[0].job == "'"$jd"'"' || fail "forget --job $jd: $(cat "$WORK/s3-forget-jd.json")"
    [ "$(plain_snaps | ids)" = "$pB" ] || fail "forget --job $jd removed a 0.3.0 copy: $(diff <(echo "$pB") <(plain_snaps | ids))"
    [ "$(snaps_of "$jm")" = "$mA" ] || fail "forget --job $jd removed the copy of Mail only"
    [ "$(snaps_of "$jd")" = "$(retained030 "$WORK/s3-dA.json")" ] || fail "forget --job $jd (Keep 14/8/12) did not keep the oldest and newest copy of each of its parts: $(px "$R snapshots --subscription example.test --job $jd" | jq -c '[.[] | {id: .id[:8], time, tags}]')"
    ok "Daily backup's three copies of mail, files, example_wp and Plesk configuration and Mail only's ($jm) one mail copy each carry job:<id> and relical-job; forget --all kept all thirteen and thinned the $(jq length "$WORK/s3-pA.json") 0.3.0 copies to $(jq length "$WORK/s3-pB.json"), the oldest and newest of each unit (mail among them); forget --job $jd removed no 0.3.0 copy and not Mail only's, and thinned Daily backup to the oldest and newest copy of each part (Keep 14/8/12)"

    say "slice 3.8 a mailbox restored from the job into a new folder"
    [ "$(get admin "$M/restore/index?dom_id=$DOM&job=$jd" "$WORK/s3-r-idx.html")" = 200 ] || fail "the restore points of Daily backup"
    # SCREENS-4 section 7: Plesk configuration first, before Mail.
    fix_check config "$WORK/s3-r-idx.html"
    page text "$WORK/s3-r-idx.html" | grep -qF "These are the backups of the job Daily backup. A restore puts a copy of the backed-up data beside the live data: mail goes into a new folder in the mailbox, website files and databases into a new folder in the subscription's home directory. Nothing live is overwritten or changed, so you can compare the copy and take what you need from it." \
        || fail "the restore points of Daily backup do not say SCREENS-3 section 9's paragraph"
    grep -q '<h3 class="relical-section">Mail</h3>' "$WORK/s3-r-idx.html" && grep -q '>Restore mail</a>' "$WORK/s3-r-idx.html" || fail "the restore points of Daily backup have no Mail section with Restore mail"
    [ "$(get admin "$M/restore/mail?dom_id=$DOM&job=$jd" "$WORK/s3-r-mail.html")" = 200 ] || fail "the mail restore page of Daily backup"
    [ "$(page box "$WORK/s3-r-mail.html" relical-mail-job)" = 'These are the backups of the job Daily backup.' ] || fail "the mail restore page has no line #relical-mail-job: '$(page box "$WORK/s3-r-mail.html" relical-mail-job)'"
    snap0=$(px "$R snapshots --subscription example.test --job $jd" | jq -r '[.[] | select(.tags | index("mail"))] | sort_by(.time) | last | .id')
    grep -q "option value=\"$snap0\"" "$WORK/s3-r-mail.html" || fail "the mail restore page does not offer the job's newest mail copy ${snap0:0:8}"
    for f in $(jq -r '.[] | select(.tags | index("mail")) | .id' "$WORK/s3-pB.json"); do
        ! grep -q "option value=\"$f\"" "$WORK/s3-r-mail.html" || fail "the job's mail restore page offers the 0.3.0 copy ${f:0:8}"
    done
    counts0=$(mail_counts)
    postForm admin "$M/restore/mail?dom_id=$DOM&job=$jd" "$WORK/s3-r-mail.html" mailbox=alice@example.test "snapshot=$snap0" folder= > "$WORK/s3-r-mail-post.json"
    st=$(restore_status_job "$WORK/s3-r-mail-post.json" "$jd" 'Daily backup' mail)
    id=$(restore_wait "$WORK/s3-r-mail-post.json" "the mail restore from Daily backup")
    asPanel "restore-result.php $id" > "$WORK/s3-r-mail-result.json"
    T=$(jq -r '.record.result.restored_to' "$WORK/s3-r-mail-result.json")
    [[ $T =~ ^INBOX\.Restored\ [0-9]{4}-[0-9]{2}-[0-9]{2}\ ${snap0:0:8}$ ]] && jt "$WORK/s3-r-mail-result.json" '.record.request.job == "'"$jd"'"' \
        || fail "the mail restore from Daily backup: $(cat "$WORK/s3-r-mail-result.json")"
    counts1=$(mail_counts)
    [ "$(grep -vF -e "$T"$'\t' -e "$T." <<<"$counts1")" = "$counts0" ] || fail "the restore changed alice's other folders: $(diff <(echo "$counts0") <(grep -vF -e "$T"$'\t' -e "$T." <<<"$counts1"))"
    # Each folder that held messages is there again under the new folder,
    # by name (INBOX as INBOX, INBOX.<name> as <name>), with its count.
    want=$(awk -F'\t' -v t="$T" '$2 != "-" && $2 > 0 { n = $1; sub(/^INBOX\./, "", n); printf "%s.%s\t%s\n", t, n, $2 }' <<<"$counts0" | LC_ALL=C sort)
    [ "$(grep -F "$T." <<<"$counts1" | awk -F'\t' '$2 != "-"' | LC_ALL=C sort)" = "$want" ] || fail "the restored folders and counts differ: want $(tr '\n' ';' <<<"$want"), got $(grep -F "$T." <<<"$counts1" | tr '\n' ';')"
    sum=$(awk -F'\t' '$2 != "-" { s += $2 } END { print s + 0 }' <<<"$counts0")
    jt "$WORK/s3-r-mail-result.json" ".record.result.messages == $sum" || fail "the mail restore counts $(jq .record.result.messages "$WORK/s3-r-mail-result.json") messages, not alice's $sum"
    ok "restore/index with Daily backup shows section 9's paragraph, the Plesk configuration section first (SCREENS-4 section 7) and the Mail section; restore/mail shows 'These are the backups of the job Daily backup.' and offers the job's mail copies, not 0.3.0's; alice@example.test restored from ${snap0:0:8} (no folder) into '$T' on Plesk's Dovecot $(px 'dovecot --version' | cut -d' ' -f1): all $sum messages, each folder under its name with its count ($(sed "s/^$T\.//; s/\t/ /" <<<"$want" | paste -sd, - | sed 's/,/, /g')), alice's other folders unchanged; the restore form led to its status page with job=$jd, which ($st when first read) reloads, Reload now and Back to the backups with the job, and Back names Daily backup"

    say "slice 3.8.1 website files and a database restored from the job: the status page keeps the job"
    # The fix pass (check 5; finding 10): a restore's status page and Back
    # to the backups keep the job it was started from.
    f=$(px "$R snapshots --subscription example.test --job $jd" | jq -r '[.[] | select(.tags | index("files"))] | sort_by(.time) | last | .id')
    page="$M/restore/files?dom_id=$DOM&job=$jd&snapshot=$f&path=httpdocs"
    [ "$(get admin "$page" "$WORK/s3-r-files-jd.html")" = 200 ] && grep -qF 'relical-test.txt' "$WORK/s3-r-files-jd.html" || fail "the files restore page of Daily backup's copy ${f:0:8} does not list relical-test.txt"
    postForm admin "$page" "$WORK/s3-r-files-jd.html" "snapshot=$f" path=httpdocs what=folder > "$WORK/s3-r-files-jd-post.json"
    out=$(restore_status_job "$WORK/s3-r-files-jd-post.json" "$jd" 'Daily backup' files)
    id=$(restore_wait "$WORK/s3-r-files-jd-post.json" "the files restore from Daily backup")
    asPanel "restore-result.php $id" | jq -e --arg j "$jd" '.record.request.job == $j' >/dev/null || fail "the files restore from Daily backup: $(asPanel "restore-result.php $id")"
    d=$(px "$R snapshots --subscription example.test --job $jd" | jq -r '[.[] | select(.tags | index("db:example_wp"))] | sort_by(.time) | last | .id')
    [ "$(get admin "$M/restore/database?dom_id=$DOM&job=$jd" "$WORK/s3-r-db-jd.html")" = 200 ] && grep -q "option value=\"$d\"" "$WORK/s3-r-db-jd.html" || fail "the database restore page of Daily backup does not offer its copy ${d:0:8}"
    postForm admin "$M/restore/database?dom_id=$DOM&job=$jd" "$WORK/s3-r-db-jd.html" "snapshot=$d" > "$WORK/s3-r-db-jd-post.json"
    ly=$(restore_status_job "$WORK/s3-r-db-jd-post.json" "$jd" 'Daily backup' database)
    rf=$(restore_wait "$WORK/s3-r-db-jd-post.json" "the database restore from Daily backup")
    asPanel "restore-result.php $rf" | jq -e --arg j "$jd" '.record.request.job == $j' >/dev/null || fail "the database restore from Daily backup: $(asPanel "restore-result.php $rf")"
    px "rm -rf $W/restored-*"
    ok "a folder of website files (${f:0:8}, restore $id, status page $out when first read) and the database example_wp (${d:0:8}, restore $rf, $ly) restored from Daily backup: each form led to the status page with job=$jd, which reloads, Reload now and Back to the backups with the job while it runs, and Back names Daily backup; the restored folders then removed"

    say "slice 3.9 a years row in Keep: the restic forget command line"
    far_runs
    add_job 'Yearly' files 0/0/0/0/0/1 d1
    jy=$JOB_ID
    cfg_job "$jy" | jq -e '.keep == {"hourly": 0, "daily": 0, "weekly": 0, "monthly": 0, "yearly": 1, "last": 0, "everything": false}' >/dev/null || fail "config.json's entry of Yearly: $(cfg_job "$jy")"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jy"
    job_wait "$jy" "$t" "$RUN_BUDGET" files
    host=$(px 'cat /etc/relical/config.json' | jq -r .server_id)
    [ -n "$host" ] && [ "$host" != null ] || fail "config.json has no server_id"
    ly=$(forget_line "$jy")
    lh=$(forget_line "$jh")
    want="forget --tag job:$jy --host $host --group-by tags --keep-daily 0 --keep-weekly 0 --keep-monthly 0 --keep-yearly 1 --keep-tag archive --prune"
    [ "$(forget_tail "$ly")" = "$want" ] || fail "the forget of Yearly ran '$(forget_tail "$ly")', not '$want'"
    want="forget --tag job:$jh --host $host --group-by tags --keep-hourly 24 --keep-daily 7 --keep-weekly 0 --keep-monthly 0 --keep-tag archive --prune"
    [ "$(forget_tail "$lh")" = "$want" ] || fail "the forget of Hourly sites ran '$(forget_tail "$lh")', not its release 3 line '$want'"
    [[ $(forget_head "$ly") =~ ^(nice\ -n\ 19\ ionice\ -c\ 3\ )?/usr/local/lib/relical/restic\ -o\ \"sftp\.args=[^\"]+\"(\ --retry-lock\ [0-9a-z]+)?$ ]] && [ "$(forget_head "$ly")" = "$(forget_head "$lh")" ] \
        || fail "the restic of the two forgets differs before its arguments: '$(forget_head "$ly")' and '$(forget_head "$lh")'"
    ok "Yearly ($jy, Website files, Keep 0, 0, 0, 0, 1 year, 0) ran once; its forget ran restic '$(forget_tail "$ly")'; Hourly sites ($jh, 24 hours, 7 days) '$(forget_tail "$lh")', its release 3 line, no --keep-yearly; both the same restic and global options (read with pgrep -af, the SFTP container paused)"

    say "slice 3.10 the saved job's page"
    [ "$(get admin "$M/jobs/edit?id=$jd" "$WORK/s3-jd.html")" = 200 ] || fail "the page of Daily backup"
    # SCREENS-4 5a to 5c, V1a and V4.
    fix_check members "$WORK/s3-jd.html" server
    fix_check labels "$WORK/s3-jd.html" jobedit
    fix_check hint "$WORK/s3-jd.html"
    [ "$(page box "$WORK/s3-jd.html" relical-job-saved)" = "Back up The whole subscription Website files, databases, mail and Plesk configuration of each subscription." ] \
        || fail "Back up on the page of Daily backup reads '$(page box "$WORK/s3-jd.html" relical-job-saved)'"
    [ "$(page box "$WORK/s3-jd.html" relical-job-saved-subscriptions)" = 'Subscriptions The whole server 1 subscription' ] || fail "Subscriptions on the page of Daily backup reads '$(page box "$WORK/s3-jd.html" relical-job-saved-subscriptions)'"
    [ "$(page box "$WORK/s3-jd.html" relical-job-saved-except)" = 'Except None' ] || fail "Except on the page of Daily backup reads '$(page box "$WORK/s3-jd.html" relical-job-saved-except)'"
    [[ $(page box "$WORK/s3-jd.html" relical-job-saved-keep) =~ ^Keep\ One\ backup\ a\ day\ for\ the\ last\ 14\ days\ One\ backup\ a\ week\ for\ the\ last\ 8\ weeks\ One\ backup\ a\ month\ for\ the\ last\ 12\ months\ After\ a\ year\ of\ daily\ runs\ this\ keeps\ [0-9]+\ backups ]] \
        || fail "Keep on the page of Daily backup reads '$(page box "$WORK/s3-jd.html" relical-job-saved-keep)'"
    [ "$(page box "$WORK/s3-jd.html" relical-job-saved-destination)" = 'Destination Lab SFTP' ] || fail "Destination on the page of Daily backup reads '$(page box "$WORK/s3-jd.html" relical-job-saved-destination)'"
    grep -qF '<span class="relical-button" aria-disabled="true" id="relical-job-delete">Delete</span> <span class="relical-not-available">Not available yet</span>' "$WORK/s3-jd.html" || fail "Delete on the page of Daily backup is not disabled with 'Not available yet'"
    [ "$(page box "$WORK/s3-jd.html" relical-job-fixed)" = "Back up, Subscriptions, Except, Keep and Destination cannot be changed yet: a change there would leave earlier backups outside this job's Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job's backups stay restorable." ] \
        || fail "the page of Daily backup lacks the line #relical-job-fixed"
    # A field is a control of that name; the page's shared style names
    # input[name="job_covers"] in its selectors since slice 4. Slice 4
    # adds Except to what cannot change, and Add a job's four hidden
    # elements would post a new Except or coverage list from here.
    for f in job_back_up job_covers job_destination job_keep_daily job_keep_mode \
        job_except job_covers_plans job_covers_clients job_covers_subscriptions; do
        ! F=$f perl -0ne 'exit(m{<(?:input|select|textarea)\b[^>]*\sname="\Q$ENV{F}\E(?:\[\])?"}s ? 0 : 1)' "$WORK/s3-jd.html" || fail "the page of Daily backup has the field $f, which cannot change"
    done
    cfg0=$(px 'sha256sum < /etc/relical/config.json')
    saved=$(px "sha256sum < /etc/relical/jobs/$jd.json")
    runs_post hours 6 0
    out=$(postForm admin "$M/jobs/edit?id=$jd" "$WORK/s3-jd.html" 'job_name=Daily backup' "${RUNS_POST[@]}" "job_leave_out_logs=$(form_value "$WORK/s3-jd.html" job_leave_out_logs)" "job_rev=$(form_value "$WORK/s3-jd.html" job_rev)")
    jq -e '.formMessages.job_runs_every == ["Not saved: this job keeps no hourly backups, so running it every few hours would keep only the last backup of each day. Add a new hourly job instead."]' <<<"$out" >/dev/null \
        || fail "Save with Runs Hourly on Daily backup was not refused with J5 under Run this job: $(head -c 600 <<<"$out")"
    [ "$(px 'sha256sum < /etc/relical/config.json')" = "$cfg0" ] && [ "$(px "sha256sum < /etc/relical/jobs/$jd.json")" = "$saved" ] || fail "the refused Save changed config.json or the record of $jd"
    # The fix pass (check 4; finding 2): a refused Save of a saved job
    # leaves no error for the next page, J5 here and a stale page below.
    [ "$(get admin "$M/jobs/edit?id=$jd" "$WORK/s3-jd-after-j5.html")" = 200 ] || fail "the page of Daily backup after the J5 refusal"
    no_error_box "$WORK/s3-jd-after-j5.html" "the page of Daily backup opened after the J5 refusal" 'Not saved: this job keeps no hourly backups'
    runs_post weekly sunday 01:00
    set_runs "$jd"
    cfg_job "$jd" | jq -e '.runs == {"every": "weekly", "hours": 0, "minute": 0, "at": "01:00", "weekday": "sunday", "month_day": ""} and .leave_out_logs == true' >/dev/null || fail "Save with Weekly on Sunday at 01:00: $(cfg_job "$jd")"
    # Save from the page opened before that save: its revision is stale.
    cfg0=$(px 'sha256sum < /etc/relical/config.json')
    saved=$(px "sha256sum < /etc/relical/jobs/$jd.json")
    runs_post monthly 1 01:00
    out=$(postForm admin "$M/jobs/edit?id=$jd" "$WORK/s3-jd.html" 'job_name=Daily backup' "${RUNS_POST[@]}" "job_leave_out_logs=$(form_value "$WORK/s3-jd.html" job_leave_out_logs)" "job_rev=$(form_value "$WORK/s3-jd.html" job_rev)")
    jq -e '(.formMessages.job_name | length == 1 and (.[0] | contains("changed since the page was opened"))) and (.redirect // null) == null' <<<"$out" >/dev/null \
        || fail "Save from a page of Daily backup opened before its last save was not refused under Name: $(head -c 600 <<<"$out")"
    [ "$(px 'sha256sum < /etc/relical/config.json')" = "$cfg0" ] && [ "$(px "sha256sum < /etc/relical/jobs/$jd.json")" = "$saved" ] || fail "the refused stale Save changed config.json or the record of $jd"
    [ "$(get admin "$M/jobs/index" "$WORK/s3-jobs-after-stale.html")" = 200 ] || fail "the Jobs tab after the refused stale Save"
    no_error_box "$WORK/s3-jobs-after-stale.html" "the Jobs tab opened after the refused stale Save" 'changed since the page was opened'
    ok "the page of Daily backup shows Back up, Subscriptions, Except ('None'), Keep and Destination as text, 'Subscriptions in this job', the line why they cannot change yet (with Except), its live labels and Plesk's hint on its lines (SCREENS-4 5a to 5c, V1a, V4), and Delete disabled with 'Not available yet'; Save with Runs Hourly was refused with J5 under Run this job and changed neither config.json nor the record; Save with Weekly on Sunday at 01:00 stored it, Leave out log files kept; the page opened after the J5 refusal shows no error box; Save from the page opened before the Weekly save was refused under Name ('$(jq -r '.formMessages.job_name[0]' <<<"$out")'), changed nothing, and the Jobs tab after it shows no error box"

    say "slice 3.11 the Jobs list; Run all jobs now from the Jobs tab"
    [ "$(get admin "$M/jobs/index" "$WORK/s3-jobs.html")" = 200 ] || fail "the Jobs tab"
    fix_check jobslist "$WORK/s3-jobs.html"
    # SCREENS-4 V3, V5 and 6a.
    fix_check mainbtn "$WORK/s3-jobs.html" jobs
    fix_check listdate "$WORK/s3-jobs.html" jobs
    fix_check jobcells "$WORK/s3-jobs.html" 'Daily backup|The whole subscription|The whole server (1)'
    fix_check jobcells "$WORK/s3-jobs.html" 'Mail only|Mail only|The whole server (1)'
    out=$(list_row "$WORK/s3-jobs.html" 'Daily backup')
    want="Daily backup | The whole subscription | The whole server (1) | Lab SFTP | Weekly on Sunday at 01:00 | 14 days · 8 weeks · 12 months | OK "
    [[ $out == "$want"* ]] && [[ ${out#"$want"} =~ ^(today\ [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2}\ [0-9]{1,2}\ [A-Z][a-z]{2}(\ [0-9]{4})?\ [0-9]{2}:[0-9]{2})\ \|\ (.*)$ ]] && [ "${BASH_REMATCH[3]}" = "$(list_time "$(next_weekday sunday 01:00)")" ] \
        || fail "the Jobs list's row of Daily backup reads '$out', not '$want<time> | $(list_time "$(next_weekday sunday 01:00)")'"
    [[ $(list_row "$WORK/s3-jobs.html" 'Big sites') =~ \|\ Off$ ]] && grep -q 'relical-pill-off">Off</span></td>' "$WORK/s3-jobs.html" || fail "the Jobs list does not show Big sites Off in Next run: '$(list_row "$WORK/s3-jobs.html" 'Big sites')'"
    [ "$(list_row "$WORK/s3-jobs.html" 'Mail only' | cut -d'|' -f2)" = ' Mail only ' ] || fail "the Jobs list's Backs up of Mail only: '$(list_row "$WORK/s3-jobs.html" 'Mail only')'"
    [ "$(list_row "$WORK/s3-jobs.html" 'Yearly' | cut -d'|' -f6)" = ' 1 year ' ] || fail "the Jobs list's Keeps of Yearly: '$(list_row "$WORK/s3-jobs.html" 'Yearly')'"
    [ "$(list_row "$WORK/s3-jobs.html" 'Site archive' | cut -d'|' -f6)" = ' Every backup ' ] || fail "the Jobs list's Keeps of Site archive: '$(list_row "$WORK/s3-jobs.html" 'Site archive')'"
    grep -q 'name="return" value="jobs"' "$WORK/s3-jobs.html" || fail "Run all jobs now on the Jobs tab does not post return=jobs"
    out=$(postForm admin "$M/jobs/run-all" "$WORK/s3-jobs.html" return=jobs)
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Run all jobs now from the Jobs tab did not lead back to it: $(head -c 600 <<<"$out")"
    msg_page admin "$M/jobs/index" "$WORK/s3-jobs-run.html" 'Started: ' "Started on the Jobs tab after Run all jobs now"
    jobs_idle "$RUN_BUDGET"
    list_refresh_idle
    ok "the Jobs list has Name, Backs up, Subscriptions, Destination, Runs, Keeps, Last run, Next run, Add a job in 'btn action' and Last run in the list form (SCREENS-4 V3, V5); Daily backup reads '$(list_row "$WORK/s3-jobs.html" 'Daily backup')' (SCREENS-3 8c), Mail only 'Mail only', Yearly '1 year', Site archive 'Every backup', Big sites Off; Run all jobs now from the Jobs tab (return=jobs) led back to jobs/index with 'Started: ...', and every job it started finished; with no job running the Jobs list does not reload itself"

    say "slice 3.12 the extension's icons"
    for f in 32 64 128; do
        unzip -p "$ZIP" "_meta/icons/${f}x${f}.png" > "$WORK/icon-$f.png" || fail "the package has no _meta/icons/${f}x${f}.png"
        [ "$(head -c 24 "$WORK/icon-$f.png" | od -An -tx1 | tr -d ' \n' | cut -c1-16,33-48)" = "89504e470d0a1a0a$(printf '%08x%08x' "$f" "$f")" ] \
            || fail "_meta/icons/${f}x${f}.png is not a PNG of $f by $f pixels"
    done
    unzip -p "$ZIP" htdocs/images/backups.png > "$WORK/backups.png" || fail "the package has no htdocs/images/backups.png"
    git -C "$ROOT" show aff42e8:panels/plesk/htdocs/images/backups.png > "$WORK/backups-release-3.png" || fail "release 3's backups.png (aff42e8) cannot be read from the repository"
    [ "$(head -c 8 "$WORK/backups.png" | od -An -tx1 | tr -d ' \n')" = 89504e470d0a1a0a ] && ! cmp -s "$WORK/backups.png" "$WORK/backups-release-3.png" \
        || fail "htdocs/images/backups.png is not a PNG that differs from release 3's (aff42e8)"
    ok "the package carries _meta/icons/32x32.png, 64x64.png and 128x128.png (PNG, each its size) and an htdocs/images/backups.png that differs from release 3's (the stand-in icon)"

    say "slice 3.13 no word cover on the pages slice 3 opened"
    screen_require index/destination-add index/destination jobs/add jobs/edit jobs/index restore/index restore/mail restore/files recovery/index settings/index log/index
    screen_nocover "$WORK/fresh-start" index/index index/destinations index/destination-add index/destination jobs/index jobs/add jobs/edit recovery/index settings/index log/index restore/index restore/mail restore/files
    ok "none of the $NOCOVER_N v2 administrator pages kept so far shows the word cover, covers, covered or covering; every slice 3 screen opened was checked on its HTML"
}

# regression_3: on the server upgraded from 0.3.0, after regression_1 and
# regression_2 (the 0.3.0 settings, D030 on the 0.3.0 host, user and
# folder, and the jobs j1 and Daily sites there): the 0.3.0 connection
# probe still only lists its folder, the new Test connection of D030's
# values writes, reads back and removes only its own file in the folder
# that holds the 0.3.0 repositories, a whole-subscription job's mail copy
# stands in the 0.3.0 repository and the 0.3.0 night keeps it, and the
# administrator's mail restore page offers it beside the 0.3.0 settings.
regression_3() {
    local folder before after out fp jw t jobs mail plain
    folder=$SREPO
    say "regression 5.3.1. the 0.3.0 connection probe still only lists"
    before=$(folder_listing "$SFTP" "$folder")
    out=$(px 'plesk bin extension --exec relical probe.php') || fail "the 0.3.0 probe: $out"
    grep -q '"ok":true' <<<"$out" || fail "the 0.3.0 probe: $out"
    after=$(folder_listing "$SFTP" "$folder")
    [ "$after" = "$before" ] || fail "the 0.3.0 probe changed $folder: $(diff <(echo "$before") <(echo "$after") | head -n 20)"
    [ -z "$(docker exec "$SFTP" find /home/u000000-sub1 -name '.relical-test-*')" ] || fail "the 0.3.0 probe left a test file: $(docker exec "$SFTP" find /home/u000000-sub1 -name '.relical-test-*')"
    ok "probe.php (the 0.3.0 page's connection probe, no destination id) answered OK and left $folder, which holds the 0.3.0 repositories, as it was: $(wc -l <<<"$before") files and folders, each with its type, mode, owner, size and SHA-256; no .relical-test file anywhere in the SFTP user's home"

    say "regression 5.3.2. Test connection of the 0.3.0 folder's values"
    login admin admin
    [ "$(get admin "$M/index/destination-add" "$WORK/reg3-dest-add.html")" = 200 ] || fail "Add a destination"
    fp=$(host_fp "$SFTP")
    before=$(folder_listing "$SFTP" "$folder")
    postForm admin "$M/index/destination-check" "$WORK/reg3-dest-add.html" op=test type=sftp id= host=sftp.example.test port=2222 user=u000000-sub1 path=relical "fingerprint=$fp" > "$WORK/reg3-test.json"
    test_said "$WORK/reg3-test.json" ok 'Relical wrote, read back and removed a test file in relical on sftp.example.test.'
    after=$(folder_listing "$SFTP" "$folder")
    [ "$after" = "$before" ] || fail "Test connection of the 0.3.0 folder changed it: $(diff <(echo "$before") <(echo "$after") | head -n 20)"
    ok "Test connection of the 0.3.0 destination's values (sftp.example.test, 2222, u000000-sub1, relical) answered 'Relical wrote, read back and removed a test file in relical on sftp.example.test.' and left the folder as it was, file for file"

    say "regression 5.3.3. a whole-subscription job in the 0.3.0 repository, and the 0.3.0 night"
    far_runs
    add_job 'Whole site' whole 0/14/8/12/0 "$D030"
    jw=$JOB_ID
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jw"
    job_wait "$jw" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    out=$(px "$R snapshots --subscription example.test --job $jw")
    mail=$(jq -r --arg t "job:$jw" '[.[] | select((.tags | index("mail")) and (.tags | index($t)) and (.tags | index("relical-job")))] | if length == 1 then .[0].id else empty end' <<<"$out")
    [ -n "$mail" ] || fail "the run of $jw left no one mail copy tagged mail, job:$jw and relical-job: $(jq -c '[.[] | {id: .id[:8], tags}]' <<<"$out")"
    repo_ids | grep -qx "$mail" || fail "the mail copy ${mail:0:8} of $jw is not in example.test's 0.3.0 repository at the SFTP container"
    jobs=$(px 'cat /etc/relical/config.json' | jq -r '[.jobs[].id] | join(" ")')
    NIGHT_JOBS=$jobs night030 reg3
    snaps_of "$jw" | grep -qx "$mail" || fail "the 0.3.0 night removed the job's mail copy ${mail:0:8}"
    ok "Whole site ($jw, the whole subscription, to $D030) ran once by Run now: its mail copy ${mail:0:8} (mail, job:$jw, relical-job) stands in example.test's 0.3.0 repository; with every job's copies there ($jobs): $NIGHT_NOTE"

    say "regression 5.3.4. the administrator's mail restore beside the 0.3.0 settings"
    px 'test -s /etc/relical/panel-settings.json' || fail "the 0.3.0 settings are no longer saved"
    px 'plesk bin extension --exec relical cache-clear.php example.test' >/dev/null
    [ "$(get admin "$M/restore/index?dom_id=$DOM&job=$jw" "$WORK/reg3-r-idx.html")" = 200 ] || fail "the restore points of $jw"
    grep -q '<h3 class="relical-section">Mail</h3>' "$WORK/reg3-r-idx.html" && grep -q '>Restore mail</a>' "$WORK/reg3-r-idx.html" || fail "the restore points of $jw beside the 0.3.0 settings have no Mail section"
    [ "$(get admin "$M/restore/mail?dom_id=$DOM&job=$jw" "$WORK/reg3-r-mail.html")" = 200 ] || fail "the mail restore page of $jw"
    [ "$(page box "$WORK/reg3-r-mail.html" relical-mail-job)" = 'These are the backups of the job Whole site.' ] || fail "the mail restore page of $jw has no line #relical-mail-job"
    grep -q "option value=\"$mail\"" "$WORK/reg3-r-mail.html" || fail "the mail restore page beside the 0.3.0 settings does not offer the job's mail copy ${mail:0:8}"
    plain=$(plain_snaps | jq -r '.[] | select(.tags | index("mail")) | .id')
    for t in $plain; do ! grep -q "option value=\"$t\"" "$WORK/reg3-r-mail.html" || fail "the job's mail restore page offers the 0.3.0 copy ${t:0:8}"; done
    [ "$(get admin "$M/restore/mail?dom_id=$DOM&job=" "$WORK/reg3-r-mail-030.html")" = 200 ] || fail "the 0.3.0 mail restore page"
    for t in $plain; do grep -q "option value=\"$t\"" "$WORK/reg3-r-mail-030.html" || fail "the 0.3.0 mail restore page no longer offers the 0.3.0 copy ${t:0:8}"; done
    ! grep -q "option value=\"$mail\"" "$WORK/reg3-r-mail-030.html" || fail "the 0.3.0 mail restore page offers the job's copy"
    screen_require restore/mail
    ok "with the 0.3.0 settings saved, restore/index?job=$jw shows the Mail section and restore/mail?job=$jw opens with 'These are the backups of the job Whole site.' and offers the job's mail copy ${mail:0:8} and none of the $(wc -w <<<"$plain") 0.3.0 mail copies, which the page without a job still offers"

    # The next release must keep the new job too.
    KEPT030=$(kept030)
}

# ---------------------------------------------------------------------------
# Slice 4: which subscriptions a job takes, the switch Backup with Relical,
# and Plesk configuration in a job (plan rev2, slice 4; SCREENS-4.md, cited
# by section; S4-CONFIG-ROUTE.md). Every word a check compares is copied
# from SCREENS-4.md.

# The permission Plesk draws as "Backup with Relical" (SCREENS-4 section 2).
SWITCH=relical_backup
# PanelConfigAtOnce (S4-L0.json, verdict (a); S4-CONFIG-ROUTE.md section 3,
# step 4): at most this many Plesk configuration calls hold a slot at once.
PANEL_CONFIG_AT_ONCE=4
# The core's staging folder (contract 0.4.0, "Plesk configuration in a
# job") and the folder Plesk stages a piped dump in (S4-CONFIG-ROUTE.md
# section 13).
STAGING=/var/lib/relical/staging
PSA_TMP=/opt/psa/tmp

# plan_switch_off <what>: `plesk bin service_plan --info 'Default Domain'`
# shows Backup with Relical, and shows it off (SCREENS-4 section 2: off on
# every plan that exists or is made; rule 8). Plesk's own words for the
# line are kept in $WORK/plan-info.txt.
plan_switch_off() {
    local line
    px "plesk bin service_plan --info 'Default Domain'" > "$WORK/plan-info.txt" 2>&1 || fail "$1: plesk bin service_plan --info 'Default Domain': $(head -c 600 "$WORK/plan-info.txt")"
    line=$(grep -F 'Backup with Relical' "$WORK/plan-info.txt") || fail "$1: service_plan --info 'Default Domain' does not show Backup with Relical: $(grep -i relical "$WORK/plan-info.txt" | tr '\n' ';')"
    [ "$(grep -c . <<<"$line")" = 1 ] && [[ $line =~ ^[[:space:]]*Backup\ with\ Relical:?[[:space:]]+(false|Off|off|No|no)[[:space:]]*$ ]] \
        || fail "$1: service_plan --info 'Default Domain' shows Backup with Relical as '$line', not off"
    printf '%s' "$line"
}

# sync_state <subscription>: what Plesk says of the subscription's lock and
# its sync with its plans (webspace get, subscriptions/subscription/locked
# and synchronized) and the plan-items of its entry in the inventory as
# the core reads it (inventory.php through relical-root), one line each
# (finding F6 safety-and-screens: registering relical_backup must neither
# lock a subscription nor put it out of sync, since PleskSource marks such
# a subscription customised, which changes the 0.3.0 plan-items scope).
sync_state() {
    local out
    lab_word subscription "$1"
    xmlapi sync-state "<webspace><get><filter><name>$1</name></filter><dataset><subscriptions/></dataset></get></webspace>"
    xml_status "$WORK/xml-sync-state-response.xml"
    out=$(perl -0777 -ne '
        my @l = m{<locked>([^<]*)</locked>}sg; my @s = m{<synchronized>([^<]*)</synchronized>}sg;
        if (@l == 1 && @s == 1) { print "locked=$l[0] synchronized=$s[0]"; exit 0; }
        print "locked " . join(",", @l) . ", synchronized " . join(",", @s); exit 1;
    ' "$WORK/xml-sync-state-response.xml") || fail "sync_state: Plesk gives $1 $out, not one locked and one synchronized"
    printf '%s\n' "$out"
    px '/opt/psa/admin/sbin/modules/relical/relical-root inventory.php' > "$WORK/inventory-sync.json" || fail "inventory.php: $(head -c 600 "$WORK/inventory-sync.json")"
    jq -er --arg s "$1" '[.subscriptions[] | select(.name == $s)] | if length == 1 then "plan_items=\(.[0].plan_items | tojson)" else error("not one entry") end' "$WORK/inventory-sync.json" \
        || fail "the inventory has no one entry of $1: $(jq -c '[.subscriptions[].name]' "$WORK/inventory-sync.json")"
}

# cov_ask <Add a job page> count|list <kind> | choices <picker> |
# choices except:<kind>, [plans|clients|subscriptions|except=<GUIDs>]...:
# posts jobs/coverage as Add a job's script posts it (SCREENS-4 3b, 3c;
# contract 0.4.0, "jobs/coverage and coverage.php"): op, kind or picker,
# seq and the four hidden elements, each empty unless given; prints the
# answer, which must be ok with the seq posted.
COV_SEQ=100
cov_ask() {
    local page=$1 op=$2 what=$3 f out lists=(job_covers_plans= job_covers_clients= job_covers_subscriptions= job_except=) req=()
    shift 3
    for f in "$@"; do
        case ${f%%=*} in
            plans | clients | subscriptions) lists=("${lists[@]/#job_covers_${f%%=*}=/job_covers_$f}") ;;
            except) lists=("${lists[@]/#job_except=/job_except=${f#*=}}") ;;
            *) fail "cov_ask: unknown list '$f'" ;;
        esac
    done
    COV_SEQ=$((COV_SEQ + 1))
    case $op:$what in
        count:* | list:*) req=("op=$op" "kind=$what") ;;
        choices:except:*) req=(op=choices picker=except "kind=${what#except:}") ;;
        choices:*) req=(op=choices "picker=$what") ;;
        *) fail "cov_ask: unknown request $op $what" ;;
    esac
    out=$(postForm admin "$M/jobs/coverage" "$page" "${req[@]}" "seq=$COV_SEQ" "${lists[@]}")
    jq -e --argjson s "$COV_SEQ" '.ok == true and .seq == $s' <<<"$out" >/dev/null || fail "jobs/coverage $op $what $*: $(head -c 600 <<<"$out")"
    printf '%s' "$out"
}

# job_add_refused <Add a job page> <message> <field=value>...: Save on Add
# a job with the fields given (the four hidden elements empty unless
# given, Back up The whole subscription, the page's other values) is
# refused with exactly <message> under the radios (job_covers, SCREENS-4
# 3f), with no redirect, and stores nothing.
job_add_refused() {
    local page=$1 msg=$2 out n0 cfg0
    shift 2
    n0=$(px 'ls /etc/relical/jobs' | grep -c '\.json$')
    cfg0=$(px 'sha256sum < /etc/relical/config.json')
    runs_post daily 01:00
    out=$(postForm admin "$M/jobs/add" "$page" 'job_name=Refused job' job_back_up=whole job_leave_out_logs=1 job_destination=d1 "${RUNS_POST[@]}" \
        job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 \
        job_covers_plans= job_covers_clients= job_covers_subscriptions= job_except= "$@")
    jq -e --arg m "$msg" '.formMessages.job_covers == [$m] and (.redirect // null) == null' <<<"$out" >/dev/null \
        || fail "Save on Add a job with $* was not refused under the radios with '$msg' alone: $(head -c 600 <<<"$out")"
    [ "$(px 'ls /etc/relical/jobs' | grep -c '\.json$')" = "$n0" ] && [ "$(px 'sha256sum < /etc/relical/config.json')" = "$cfg0" ] \
        || fail "the refused Save ($*) stored a job or changed config.json"
}

# psa_tmp: the names in Plesk's /opt/psa/tmp, with their type, sorted.
psa_tmp() { px "find $PSA_TMP -mindepth 1 -maxdepth 1 -printf '%y %f\n' | LC_ALL=C sort"; }
# leftovers <psa_tmp before> <what>: around a job run that took Plesk
# configuration, /opt/psa/tmp holds the same names as before and Relical's
# staging folder is empty (S4-CONFIG-ROUTE.md section 13: no dump outlives
# its call, in Plesk's folder or in Relical's).
leftovers() {
    local now staged
    now=$(psa_tmp)
    [ "$now" = "$1" ] || fail "$2: $PSA_TMP holds other files than before the run: $(diff <(echo "$1") <(echo "$now") | grep '^[<>]' | tr '\n' ';')"
    staged=$(px "find $STAGING -mindepth 1 -printf '%y %m %u %s %P\n'") || fail "$2: $STAGING cannot be listed"
    [ -z "$staged" ] || fail "$2: $STAGING is not empty after the run: $(tr '\n' ';' <<<"$staged")"
}

# server_snaps: the ids of the _server repository's snapshots, sorted, or
# the core's answer when it lists none (contract 4.6: _server is the 0.3.0
# configuration backup, which no job touches).
server_snaps() {
    local out
    out=$(px "$R snapshots --subscription _server" 2>&1) || true
    jq -r '.[].id' <<<"$out" 2>/dev/null | LC_ALL=C sort || printf '%s\n' "$out"
}
# a_records: the A records of relicaltest.example.test as Plesk lists them.
a_records() { px 'plesk bin dns --info example.test' | grep -E '(^|[[:space:]])relicaltest(\.example\.test\.?)?[[:space:]]' | grep -E '[[:space:]]A[[:space:]]' || true; }

# job_ran <job>: presses Run now on the job's page and waits until the run
# log holds the start of that run (backup --job <job>, after the press)
# and the run has ended: its unit (relical-job-<job>.service, which
# systemd forgets once it ends) is not running and the job's lock is
# free. For a run that records no result of example.test, which job_wait
# waits for.
job_ran() {
    local mark state end=$((SECONDS + RUN_BUDGET))
    mark=$(log_mark)
    press_run_now "$1"
    until log_since "$mark" | jq -se --arg j "$1" 'any(.[]; .event == "start" and .command == "backup" and (.args[-2:] == ["--job", $j]))' >/dev/null 2>&1 \
        && state=$(px "systemctl show -p ActiveState --value relical-job-$1.service 2>/dev/null || true") && [ "$state" != active ] && [ "$state" != activating ] && [ "$state" != deactivating ] \
        && px "flock -n /var/lib/relical/locks/job-$1.lock true"; do
        [ $SECONDS -lt $end ] || fail "the run of $1 did not start and end in $RUN_BUDGET seconds: $(log_since "$mark" | tail -n 5)"
        sleep 3
    done
}

# members_text <job page>: the text of "Subscriptions in this job" and of
# "No longer in this job" (SCREENS-4 5b), "|" between the two.
members_text() { printf '%s|%s' "$(page box "$1" relical-job-members)" "$(page box "$1" relical-job-leavers)"; }

slice_4() {
    login admin admin
    jd=$(job_id 'Daily backup')
    slice_4_switch
    slice_4_owner
    slice_4_addon
    slice_4_switched_job
    slice_4_slots
    slice_4_leaver
    slice_4_choices
    slice_4_config_file
    slice_4_off
    slice_4_recreated
    screen_require jobs/add jobs/edit jobs/index restore/index restore/status index/index
}

slice_4_switch() {
    local line
    say "slice 4.1 the switch Backup with Relical is off on Default Domain"
    line=$(plan_switch_off "a plan that existed before the install")
    ok "service_plan --info 'Default Domain' shows '$(tr -s ' ' <<<"$line" | sed 's/^ //')': the switch is off on a plan that existed before the install (SCREENS-4 section 2; rule 8)"
}

slice_4_owner() {
    local t out guid0 guid1
    say "slice 4.2 example.test to the customer cust1; Daily backup after it"
    guid0=$(px "plesk db -Ne \"select guid from domains where name='example.test'\"")
    sub_owner example.test cust1
    guid1=$(px "plesk db -Ne \"select guid from domains where name='example.test'\"")
    [ -n "$guid0" ] && [ "$guid1" = "$guid0" ] || fail "the change of owner changed example.test's GUID ('$guid0', now '$guid1')"
    [ "$(get admin "$M/jobs/add" "$WORK/s4-add-owner.html")" = 200 ] || fail "Add a job"
    out=$(cov_ask "$WORK/s4-add-owner.html" list server)
    jq -e '.total == 1 and .rows[0].name == "example.test" and .rows[0].owner == "cust1" and .rows[0].plan == "Default Domain"' <<<"$out" >/dev/null \
        || fail "Show them of The whole server after the change of owner: $out"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jd"
    job_wait "$jd" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    ok "example.test given to cust1 (plesk bin subscription --change-owner; its GUID unchanged), listed by Show them of The whole server as example.test | cust1 | Default Domain; Run now of Daily backup ($jd) after it: mail, files, example_wp and Plesk configuration OK (the owner check passes)"
}

slice_4_addon() {
    local out v
    say "slice 4.3 the add-on plan Backup switches Relical on for example.test"
    addon_make Backup
    plan_permission addon Backup "$SWITCH" true
    sub_unlock_sync example.test
    addon_attach example.test Backup
    v=$(sub_permission example.test "$SWITCH")
    [ "$v" = true ] || fail "example.test with the add-on plan Backup reads ext_permission_relical_$SWITCH '$v', not true"
    [ "$(get admin "$M/jobs/add" "$WORK/s4-add-on.html")" = 200 ] || fail "Add a job"
    out=$(cov_ask "$WORK/s4-add-on.html" count switched_on)
    jq -e '.counts.switched_on == 1 and .switched_on_all == 1 and .counts.server == 1 and .skipped == []' <<<"$out" >/dev/null \
        || fail "the count of 'Subscriptions that have Relical switched on' is not 1: $out"
    out=$(cov_ask "$WORK/s4-add-on.html" list switched_on)
    jq -e '.total == 1 and (.rows | length) == 1 and .rows[0].name == "example.test" and .rows[0].owner == "cust1" and .rows[0].plan == "Default Domain" and .rows[0].locked == false' <<<"$out" >/dev/null \
        || fail "Show them of 'Subscriptions that have Relical switched on': $out"
    ok "add-on plan Backup made with Backup with Relical ticked (service_plan_addon -ext_permission_relical_$SWITCH true), example.test unlocked and synced, Backup attached (webspace add-subscription): Plesk gives example.test the switch true; Add a job's count request (jobs/coverage op=count kind=switched_on) answers 1 subscription (switched_on_all 1), and Show them lists example.test | cust1 | Default Domain, not Locked"
}

slice_4_switched_job() {
    local t s0 tmp0 out snaps cfgsnap secs wall start row
    say "slice 4.4 Save and run now: Switched on backup, the whole subscription of the subscriptions that have Relical switched on"
    [ "$(get admin "$M/jobs/add" "$WORK/s4-add-js.html")" = 200 ] || fail "Add a job"
    s0=$(server_snaps)
    tmp0=$(psa_tmp)
    runs_post daily 01:00
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    start=$SECONDS
    out=$(postForm admin "$M/jobs/add" "$WORK/s4-add-js.html" 'job_name=Switched on backup' job_back_up=whole job_covers=switched_on \
        job_covers_plans= job_covers_clients= job_covers_subscriptions= job_except= job_leave_out_logs=1 job_destination=d1 "${RUNS_POST[@]}" \
        job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_yearly=0 job_keep_last=0 job_run_now=1)
    js=$(job_id 'Switched on backup')
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/edit?id='"$js"'"' <<<"$out" || fail "Save and run now of Switched on backup did not lead to its page: $(head -c 600 <<<"$out")"
    msg_page admin "$M/jobs/edit?id=$js" "$WORK/s4-js-j2.html" 'Job Switched on backup saved. Switched on backup started. This page shows when it has finished.' "J2 on the page of $js after Save and run now"
    job_wait "$js" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    wall=$((SECONDS - start))
    cfg_job "$js" | jq -e '.sources == ["files", "db", "mail", "panel-config"] and .covers == {"kind": "switched_on", "items": []} and .except == []' >/dev/null \
        || fail "config.json's entry of Switched on backup: $(cfg_job "$js")"
    snaps=$(px "$R snapshots --subscription example.test --job $js")
    cfgsnap=$(jq -c '[.[] | select(.tags | index("panel-config"))]' <<<"$snaps")
    jq -e --arg j "job:$js" 'length == 1 and (.[0].tags | sort) == ([$j, "panel-config", "relical-job"] | sort) and .[0].paths == ["/panel-config-example.test.tar"]' <<<"$cfgsnap" >/dev/null \
        || fail "example.test's snapshots of $js hold no one Plesk configuration snapshot tagged panel-config, job:$js and relical-job with the one path /panel-config-example.test.tar: $(jq -c '[.[] | {id: .id[:8], tags, paths}]' <<<"$snaps")"
    cfgsnap=$(jq -r '.[0].id' <<<"$cfgsnap")
    repo_ids | grep -qx "$cfgsnap" || fail "the Plesk configuration snapshot ${cfgsnap:0:8} is not in example.test's repository at the SFTP container"
    px "$R ls --subscription example.test --snapshot $cfgsnap --job $js" > "$WORK/s4-ls-config.json" || fail "relical ls of ${cfgsnap:0:8}: $(head -c 600 "$WORK/s4-ls-config.json")"
    jq -e '.path == "/" and ([.entries[] | "\(.name):\(.type)"] == ["panel-config-example.test.tar:file"])' "$WORK/s4-ls-config.json" >/dev/null \
        || fail "relical ls of ${cfgsnap:0:8} does not list the one file /panel-config-example.test.tar: $(head -c 800 "$WORK/s4-ls-config.json")"
    [ "$(server_snaps)" = "$s0" ] || fail "the run of $js changed the _server repository: before $(tr '\n' ' ' <<<"$s0"), after $(server_snaps | tr '\n' ' ')"
    leftovers "$tmp0" "the run of $js"
    secs=$(px "$R status --job $js" | jq -r '.["example.test"]["panel-config"].backup.seconds')
    [[ $secs =~ ^[0-9]+(\.[0-9]+)?$ ]] || fail "the Plesk configuration result of $js has no seconds: $(px "$R status --job $js")"
    RUN_TIMES="the whole run of $js (Save and run now to its last result) ${wall} s; its Plesk configuration result ${secs} s (the restic backup of the dump, as the core counts it)"
    printf 'note: %s\n' "$RUN_TIMES"
    [ "$(get admin "$M/jobs/edit?id=$js" "$WORK/s4-js.html")" = 200 ] || fail "the page of $js"
    fix_check members "$WORK/s4-js.html" switched_on
    [ "$(page box "$WORK/s4-js.html" relical-job-saved-subscriptions)" = 'Subscriptions Subscriptions that have Relical switched on 1 subscription' ] \
        || fail "Subscriptions on the page of $js reads '$(page box "$WORK/s4-js.html" relical-job-saved-subscriptions)'"
    [ "$(page box "$WORK/s4-js.html" relical-job-saved-except)" = 'Except None' ] || fail "Except on the page of $js reads '$(page box "$WORK/s4-js.html" relical-job-saved-except)'"
    row=$(members_text "$WORK/s4-js.html")
    [[ $row =~ ^Subscription\ Last\ backup\ by\ this\ job\ example\.test\ OK\ (today\ [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2}\ [0-9]{1,2}\ [A-Z][a-z]{2}\ [0-9]{2}:[0-9]{2})\ Restore\ 1\ item\ total\|$ ]] \
        || fail "Subscriptions in this job on the page of $js reads '$row' (and No longer in this job must not be shown)"
    [ "$(get admin "$M/jobs/index" "$WORK/s4-jobs-js.html")" = 200 ] || fail "the Jobs tab"
    fix_check jobcells "$WORK/s4-jobs-js.html" 'Switched on backup|The whole subscription|Relical switched on (1)'
    px '/opt/psa/admin/sbin/modules/relical/relical-root inventory.php' > "$WORK/s4-inventory-js.json" || fail "inventory.php: $(head -c 600 "$WORK/s4-inventory-js.json")"
    jt "$WORK/s4-inventory-js.json" '[.subscriptions[] | select(.name == "example.test") | .jobs[].id] | index("'"$js"'") != null' \
        || fail "the inventory does not give example.test the job $js: $(jq -c '[.subscriptions[] | {name, jobs}]' "$WORK/s4-inventory-js.json")"
    ok "Switched on backup ($js) saved by Save and run now with J2; config.json: sources files, db, mail, panel-config, covers switched_on, Except none; its run backed up mail, files, example_wp and Plesk configuration: one snapshot ${cfgsnap:0:8} tagged panel-config, job:$js and relical-job whose one file is /panel-config-example.test.tar (relical ls), in example.test's repository at the SFTP container; the _server snapshots the same before and after ($(grep -c . <<<"$s0") lines); $PSA_TMP holds the same names and $STAGING is empty after the run; $RUN_TIMES; its page: 'Subscriptions that have Relical switched on' with '1 subscription', Except 'None', 'Subscriptions in this job' with example.test OK, no 'No longer in this job' (5a, 5b); the Jobs list 'Relical switched on (1)' (6a); the inventory gives example.test the job $js"
}

slice_4_slots() {
    local t page out held max=0 n=0 j
    say "slice 4.5 two whole-subscription jobs started together: the Plesk configuration slots"
    jobs_idle "$RUN_BUDGET"
    [ "$(get admin "$M/jobs/index" "$WORK/s4-jobs-all.html")" = 200 ] || fail "the Jobs tab"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    out=$(postForm admin "$M/jobs/run-all" "$WORK/s4-jobs-all.html" return=jobs)
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Run all jobs now from the Jobs tab: $(head -c 600 <<<"$out")"
    msg_page admin "$M/jobs/index" "$WORK/s4-jobs-all-run.html" 'Started: ' "Started on the Jobs tab after Run all jobs now"
    # Every 2 seconds, how many slot lock files a call holds (flock -n
    # cannot take them), until no job runs.
    while :; do
        held=$(px 'n=0; for l in /var/lib/relical/locks/panel-config-*.lock; do [ -e "$l" ] || continue; flock -n "$l" true || n=$((n + 1)); done; echo $n')
        n=$((n + 1))
        [ "$held" -le "$max" ] || max=$held
        [ "$held" -le "$PANEL_CONFIG_AT_ONCE" ] || fail "$held Plesk configuration slots are held at once, more than PanelConfigAtOnce $PANEL_CONFIG_AT_ONCE"
        if px 'systemctl list-units --no-legend --state=active,activating,deactivating "relical-job-*.service" | grep -q . && exit 1
                for l in /var/lib/relical/locks/job-*.lock; do [ -e "$l" ] || continue; flock -n "$l" true || exit 1; done'; then break; fi
        [ "$n" -lt $((RUN_BUDGET / 2)) ] || fail "the jobs Run all jobs now started did not end in $RUN_BUDGET seconds"
        sleep 2
    done
    for j in "$jd" "$js"; do
        px "$R status --job $j" | jq -e --arg t "$t" --arg j "$j" '.["example.test"]["panel-config"].backup | .ok == true and .time >= $t and .job == $j' >/dev/null \
            || fail "the Plesk configuration result of $j after Run all jobs now: $(px "$R status --job $j" | jq -c '.["example.test"]["panel-config"]')"
    done
    SLOT_READING="$n readings 2 s apart while the jobs ran; at most $max of the slots panel-config-<n>.lock held at once (PanelConfigAtOnce $PANEL_CONFIG_AT_ONCE)"
    printf 'note: %s\n' "$SLOT_READING"
    ok "Run all jobs now from the Jobs tab started every job; Daily backup ($jd) and Switched on backup ($js) each backed up Plesk configuration OK; $SLOT_READING"
}

slice_4_leaver() {
    local v out t1 t2 a1 files1 f1 line forget1 sw0 page want
    say "slice 4.6 the leaver: the add-on plan removed, example.test leaves Switched on backup and keeps its backups"
    sub_unlock_sync example.test
    addon_detach example.test Backup
    v=$(sub_permission example.test "$SWITCH")
    [ "$v" = false ] || fail "example.test without the add-on plan Backup reads ext_permission_relical_$SWITCH '$v', not false"
    [ "$(get admin "$M/jobs/add" "$WORK/s4-add-off.html")" = 200 ] || fail "Add a job"
    out=$(cov_ask "$WORK/s4-add-off.html" count switched_on)
    jq -e '.counts.switched_on == 0 and .switched_on_all == 0' <<<"$out" >/dev/null || fail "the count of 'Subscriptions that have Relical switched on' without the add-on plan: $out"
    # The page's script shows the button after the amber count (3e).
    grep -q '<button type="button" class="relical-link" id="relical-switch-how"' "$WORK/s4-add-off.html" && [ "$(page box "$WORK/s4-add-off.html" relical-switch-how)" = '› How to switch Relical on' ] \
        || fail "Add a job has no button 'How to switch Relical on' (#relical-switch-how): '$(page box "$WORK/s4-add-off.html" relical-switch-how)'"
    want='Relical is switched on for a subscription by the permission "Backup with Relical" on its service plan or on one of its add-on plans. It is off on every plan until you tick it.'
    want+=' 1. In Plesk, open Service Plans and press "Add an Add-on". Name the add-on plan, for example "Backup". On its Permissions tab tick "Backup with Relical", at the foot of the list, and press OK.'
    want+=' 2. Add that add-on plan to a subscription: Subscriptions, tick the subscription, Change Plan, choose "add" beside the add-on plan, then OK. Your billing system can add and remove it for you when a customer buys or cancels backups.'
    want+=' 3. Or open a service plan in Service Plans, tick "Backup with Relical" on its Permissions tab and press Update & Sync: every subscription on that plan is then switched on.'
    want+=' 4. Come back here: the count follows. A subscription whose permissions were changed by hand is locked and keeps its own value until you press "Unlock & sync" in the Account box at the side of its page in Plesk.'
    [ "$(page box "$WORK/s4-add-off.html" relical-switch-help)" = "$want" ] || fail "the box of How to switch Relical on (#relical-switch-help) reads '$(page box "$WORK/s4-add-off.html" relical-switch-help)'"
    far_runs
    add_job 'Switched on spare' whole 0/14/8/12/0 d1 switched_on
    sw0=$JOB_ID
    page_status "$WORK/jobs-after-add.html" | grep -qxF $'warning\tJob Switched on spare saved. No subscription has Relical switched on yet, so it backs up nothing until one has.' \
        || fail "Save of a switched-on job while none has Relical switched on did not say J15 as a warning: $(page_status "$WORK/jobs-after-add.html" | tr '\n' ';')"
    ok "add-on plan Backup removed from example.test (unlocked and synced first; webspace remove-subscription): the switch reads false; the count of Subscriptions that have Relical switched on is 0 (switched_on_all 0), the page holds 'How to switch Relical on' and its box with 3e's four steps; Save of 'Switched on spare' ($sw0) said J15 as a warning"

    say "slice 4.6.1 Run now: example.test is missing at the check, still in the job"
    printf 'note: before the first run without the switch, the snapshot files of example.test at the SFTP container: %s; of %s: %s\n' "$(repo_ids | wc -l)" "$js" "$(snaps_of "$js" | wc -l)"
    t1=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$js"
    job_wait "$js" "$t1" "$RUN_BUDGET" files db:example_wp mail panel-config
    [ "$(get admin "$M/jobs/edit?id=$js" "$WORK/s4-js-missed.html")" = 200 ] || fail "the page of $js"
    line=$(members_text "$WORK/s4-js-missed.html")
    [[ $line =~ ^Subscription\ Last\ backup\ by\ this\ job\ example\.test\ Missing\ at\ the\ check\ of\ ([^.]+)\.\ It\ leaves\ this\ job\ if\ it\ is\ still\ missing\ at\ a\ check\ an\ hour\ or\ more\ later\.\ OK\ .*\ Restore\ 1\ item\ total\|$ ]] \
        || fail "Subscriptions in this job after the first run without the switch reads '$line'"
    # What the job holds of example.test once this run's own Keep has
    # thinned it (example.test is still a member): from here nothing may
    # remove or add one of these.
    a1=$(snaps_of "$js")
    files1=$(repo_ids)
    forget1=$(px "$R status --job $js" | jq -r '.["example.test"].repository.forget.time')
    ok "Run now of $js: example.test is still in the job, with 'Missing at the check of ${BASH_REMATCH[1]}. It leaves this job if it is still missing at a check an hour or more later.' (5b); kept: its $(wc -l <<<"$a1") snapshots of $js and the $(wc -l <<<"$files1") snapshot files at the SFTP container"

    say "slice 4.6.2 the inventory state set back an hour; Run now again: example.test has left the job"
    jobs_idle "$RUN_BUDGET"
    line=$(inv_back_cmd "$P") || exit 1
    out=$(timeout 120 bash -c "$line" 2>&1) || fail "the set-back of the inventory state did not work in 120 s: $out"
    [[ $out =~ ^Relical\'s\ inventory\ state\ is\ set\ back\ one\ hour:\ ([1-9][0-9]*)\ times\ moved\.$ ]] || fail "the set-back printed '$out'"
    t2=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    job_ran "$js"
    [ "$(get admin "$M/jobs/edit?id=$js" "$WORK/s4-js-left.html")" = 200 ] || fail "the page of $js"
    line=$(members_text "$WORK/s4-js-left.html")
    [[ $line =~ ^No\ subscription\ is\ in\ this\ job\ now\.\ Subscriptions\ join\ it\ when\ Relical\ is\ switched\ on\ for\ them\.\|This\ subscription\ was\ backed\ up\ by\ this\ job\ and\ is\ no\ longer\ in\ it\.\ Its\ backups\ in\ this\ job\ are\ kept\ as\ they\ are:\ nothing\ thins\ or\ removes\ them,\ and\ they\ can\ still\ be\ restored\.\ Subscription\ Last\ backup\ by\ this\ job\ example\.test\ (today\ [0-9]{2}:[0-9]{2}|[A-Z][a-z]{2}\ [0-9]{1,2}\ [A-Z][a-z]{2}\ [0-9]{2}:[0-9]{2})\ Restore\ 1\ item\ total$ ]] \
        || fail "the lists on the page of $js after example.test left read '$line'"
    grep -qF "href=\"$M/restore/index?dom_id=$DOM&amp;job=$js\">Restore</a>" "$WORK/s4-js-left.html" || fail "No longer in this job has no Restore link to restore/index?dom_id=$DOM&job=$js"
    [ "$(get admin "$M/jobs/index" "$WORK/s4-jobs-left.html")" = 200 ] || fail "the Jobs tab"
    fix_check jobcells "$WORK/s4-jobs-left.html" 'Switched on backup|The whole subscription|Relical switched on (0)'
    px "$R status --job $js" | jq -e --arg f "$forget1" --arg t "$t2" '.["example.test"] as $s | ([$s | .. | objects | select(has("time") and .time >= $t)] | length == 0) and ($s.repository.forget.time == $f)' >/dev/null \
        || fail "the run of $js after example.test left recorded a result or a forget for it: $(px "$R status --job $js" | jq -c '.["example.test"]')"
    [ "$(snaps_of "$js")" = "$a1" ] || fail "the run of $js after example.test left added or removed a snapshot of it: before $(tr '\n' ' ' <<<"$a1"), after $(snaps_of "$js" | tr '\n' ' ')"
    f1=$(repo_ids)
    for v in $a1; do grep -qx "$v" <<<"$f1" || fail "the snapshot file ${v:0:8} of $js is gone from the SFTP container"; done
    ok "the set-back printed '$out'; Run now of $js again: 'Subscriptions in this job' reads 'No subscription is in this job now. Subscriptions join it when Relical is switched on for them.' and 'No longer in this job' lists example.test with its last backup and Restore (5b); the Jobs list 'Relical switched on (0)' (6a); the run recorded nothing for example.test and made no forget for it (its forget still $forget1); the job's $(wc -l <<<"$a1") snapshots of example.test are the same, id for id, each still a file at the SFTP container"

    say "slice 4.6.3 the restore page offers the job example.test left"
    page="$M/restore/index?dom_id=$DOM&job=$js"
    [ "$(get admin "$page" "$WORK/s4-r-left.html")" = 200 ] || fail "the restore page of example.test with $js"
    page options "$WORK/s4-r-left.html" job | tr ';' '\n' | sed 's/^ //' | grep -qxF "$js=Switched on backup (example.test has left this job)" \
        || fail "the restore page's job choice does not name '$js=Switched on backup (example.test has left this job)': $(page options "$WORK/s4-r-left.html" job)"
    [ "$(page select "$WORK/s4-r-left.html" job)" = "$js" ] || fail "the restore page with job=$js does not have it chosen"
    perl -0ne 'my $c = $_; my @w = map { index($c, qq{<h3 class="relical-section">$_</h3>}) } ("Plesk configuration", "Mail", "Website files", "Databases"); exit((grep { $_ < 0 } @w) || join(",", @w) ne join(",", sort { $a <=> $b } @w) ? 1 : 0)' "$WORK/s4-r-left.html" \
        || fail "the restore page of $js does not show Plesk configuration, Mail, Website files and Databases in that order"
    fix_check config "$WORK/s4-r-left.html"
    sub_unlock_sync example.test
    addon_attach example.test Backup
    v=$(sub_permission example.test "$SWITCH")
    [ "$v" = true ] || fail "example.test with Backup attached again reads '$v', not true"
    ok "restore/index of example.test offers 'Switched on backup (example.test has left this job)', chosen, with the sections Plesk configuration, Mail, Website files and Databases (8b, 7); Backup attached to example.test again: the switch true"
}

slice_4_choices() {
    local plan client sub out t jp
    say "slice 4.7 the other Subscriptions choices: counts, pickers and refusals"
    [ "$(get admin "$M/jobs/add" "$WORK/s4-add-choices.html")" = 200 ] || fail "Add a job"
    plan=$(coverage_guids "$WORK/s4-add-choices.html" plans 'Default Domain') || exit 1
    client=$(coverage_guids "$WORK/s4-add-choices.html" clients cust1) || exit 1
    sub=$(coverage_guids "$WORK/s4-add-choices.html" subscriptions example.test) || exit 1
    out=$(cov_ask "$WORK/s4-add-choices.html" count plans "plans=$plan")
    jq -e '.counts.plans == 1 and .unknown.plans == []' <<<"$out" >/dev/null || fail "the count of Subscriptions on these service plans (Default Domain): $out"
    out=$(cov_ask "$WORK/s4-add-choices.html" count clients "clients=$client")
    jq -e '.counts.clients == 1 and .unknown.clients == []' <<<"$out" >/dev/null || fail "the count of Subscriptions of these customers or resellers (cust1): $out"
    out=$(cov_ask "$WORK/s4-add-choices.html" count subscriptions "subscriptions=$sub")
    jq -e '.counts.subscriptions == 1 and .unknown.subscriptions == []' <<<"$out" >/dev/null || fail "the count of Only these subscriptions (example.test): $out"
    out=$(cov_ask "$WORK/s4-add-choices.html" count server "except=$sub")
    jq -e '.counts.server == 0 and .except == 1' <<<"$out" >/dev/null || fail "the count of The whole server with Except example.test: $out, not 0 with 1 left out"
    out=$(cov_ask "$WORK/s4-add-choices.html" choices clients)
    jq -e '[.items[].words] == ["cust1"]' <<<"$out" >/dev/null || fail "the picker of customers or resellers offers $(jq -c '[.items[].words]' <<<"$out"), not cust1 alone"
    job_add_refused "$WORK/s4-add-choices.html" 'Choose at least one service plan.' job_covers=plans
    job_add_refused "$WORK/s4-add-choices.html" 'Except leaves no subscription in this job. Take at least one subscription out of Except.' job_covers=server "job_except=$sub"
    far_runs
    add_job 'Plan backup' files,db 0/14/8/12/0 d1 'plans:Default Domain'
    jp=$JOB_ID
    cfg_job "$jp" | jq -e --arg p "$plan" '.sources == ["files", "db"] and .covers == {"kind": "plans", "items": [$p]} and .except == []' >/dev/null || fail "config.json's entry of Plan backup: $(cfg_job "$jp")"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jp"
    job_wait "$jp" "$t" "$RUN_BUDGET" files db:example_wp
    [ "$(get admin "$M/jobs/index" "$WORK/s4-jobs-plan.html")" = 200 ] || fail "the Jobs tab"
    fix_check jobcells "$WORK/s4-jobs-plan.html" 'Plan backup|Website files and databases|Service plan Default Domain (1)'
    ok "jobs/coverage counts 1 for the plan Default Domain, 1 for cust1, 1 for Only these example.test, and 0 for The whole server with Except example.test, which leaves 1 out (3b, 3d); the picker of customers or resellers offers cust1 and no reseller; Save of the plans choice with no chip refused under the radios with 'Choose at least one service plan.', and of The whole server with Except example.test with 'Except leaves no subscription in this job. Take at least one subscription out of Except.' (3f), neither storing anything; Plan backup ($jp, Website files and Databases, the plan Default Domain) saved and run once: the Jobs list 'Plan backup | Website files and databases | Service plan Default Domain (1)' (6a)"
    JP=$jp
}

slice_4_config_file() {
    local t page points snap label fact action token hdr loc id rec path dns php_after cmd info code want l cust
    say "slice 4.8 Plesk configuration saved as a file and put back with Plesk's own tool"
    px "printf 'memory_limit=256M\n' > /root/s4-php-256.ini && plesk bin subscription --update-php-settings example.test -settings /root/s4-php-256.ini >/dev/null" || fail "setting memory_limit 256M"
    px 'plesk bin dns --add example.test -a relicaltest -ip 192.0.2.10 >/dev/null' || fail "adding the A record relicaltest 192.0.2.10"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jd"
    job_wait "$jd" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    px "printf 'memory_limit=512M\n' > /root/s4-php-512.ini && plesk bin subscription --update-php-settings example.test -settings /root/s4-php-512.ini >/dev/null" || fail "setting memory_limit 512M"
    px 'plesk bin dns --del example.test -a relicaltest -ip 192.0.2.10 >/dev/null && plesk bin dns --add example.test -a relicaltest -ip 192.0.2.20 >/dev/null' || fail "changing the A record to 192.0.2.20"
    px "plesk bin mail --update alice@example.test -passwd 'Al1ce-Pass-new2' >/dev/null" || fail "changing alice's password"
    px "doveadm auth test alice@example.test 'Al1ce-Pass-new2' >/dev/null 2>&1" && ! px "doveadm auth test alice@example.test 'Al1ce-Pass-x' >/dev/null 2>&1" || fail "alice's new password does not take"
    dns=$(a_records)
    [[ $dns == *192.0.2.20* && $dns != *192.0.2.10* ]] || fail "the A record of relicaltest after the change: '$dns'"
    page="$M/restore/index?dom_id=$DOM&job=$jd"
    [ "$(get admin "$page" "$WORK/s4-r-config.html")" = 200 ] || fail "the restore page of example.test with Daily backup"
    fix_check config "$WORK/s4-r-config.html"
    snap=$(page select "$WORK/s4-r-config.html" snapshot)
    label=$(page options "$WORK/s4-r-config.html" snapshot | sed 's/; .*//; s/^[^=]*=//')
    [ "$snap" = "$(px "$R snapshots --subscription example.test --job $jd" | jq -r '[.[] | select(.tags | index("panel-config"))] | sort_by(.time) | last | .id')" ] \
        || fail "the restore point chosen first is not Daily backup's newest Plesk configuration snapshot"
    # The status page names the restore point in the fact form ("17 Nov
    # 2026 18:30", SCREENS-4 section 7), in the server's zone.
    fact=$(px "LC_ALL=C date -d '$(px "$R snapshots --subscription example.test --job $jd" | jq -r --arg s "$snap" '.[] | select(.id == $s) | .time')' '+%-d %b %Y %H:%M'")
    # Save as a file posts the section's own form as a browser does (no
    # XMLHttpRequest): its action, its forgery token and the chosen point.
    action=$(perl -0ne 'print $1 if m{<form method="post" action="([^"]*)" id="relical-config-form">}' "$WORK/s4-r-config.html" | sed 's/&amp;/\&/g')
    token=$(perl -0ne 'print $1 if m{id="relical-config-form">\s*<input type="hidden" name="forgery_protection_token" value="([0-9a-f]{32})">}' "$WORK/s4-r-config.html")
    # The section's script copies the page's token into an empty field.
    [ -n "$token" ] || token=$(page_token "$WORK/s4-r-config.html")
    [ "$action" = "$M/restore/config?dom_id=$DOM&job=$jd" ] && [ -n "$token" ] || fail "Save as a file posts to '$action' with the token '$token'"
    l=$(plog_lines)
    hdr=$(curl -sk -b "$COOKIES/admin" -c "$COOKIES/admin" -o "$WORK/s4-config-post.html" -D - --data-urlencode "forgery_protection_token=$token" --data-urlencode "snapshot=$snap" "$BASE$action")
    plog_screen "$l" "POST $action"
    code=$(head -n 1 <<<"$hdr" | awk '{print $2}')
    loc=$(grep -i '^location:' <<<"$hdr" | sed 's/^[Ll]ocation: *//; s/\r$//')
    [[ $code =~ ^30[1237]$ && ${loc#"$BASE"} =~ ^$M/restore/status\?dom_id=$DOM\&id=([0-9]{14}-[0-9a-f]{24})\&job=$jd$ ]] || fail "Save as a file answered $code to '$loc', not a redirect to its status page"
    id=${BASH_REMATCH[1]}
    timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $id' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 3; done" || fail "Save as a file did not finish: $(asPanel "restore-result.php $id")"
    asPanel "restore-result.php $id" > "$WORK/s4-config-result.json"
    jt "$WORK/s4-config-result.json" '.record.state == "done" and .record.request.job == "'"$jd"'"' || fail "Save as a file: $(cat "$WORK/s4-config-result.json")"
    path=$(jq -r '.record.result.restored_to' "$WORK/s4-config-result.json")
    [[ $path =~ ^/var/lib/relical/restore/panel-config-[0-9]{4}-[0-9]{2}-[0-9]{2}-${snap:0:8}\.tar$ ]] || fail "Save as a file wrote '$path'"
    [ "$(px "stat -c %a:%U:%F '$path'")" = '600:root:regular file' ] || fail "$path is $(px "stat -c %a:%U:%F '$path'"), not a regular file 0600 root"
    [ "$(get admin "${loc#"$BASE"}" "$WORK/s4-config-status.html")" = 200 ] || fail "the status page of Save as a file"
    for want in 'The restore has finished. Nothing live was changed.' \
        "The Plesk configuration of example.test from the restore point of $fact is in the file $path on this server, readable only by root. Nothing was applied." \
        "To put it back, use Plesk's own tool as root: PLESK_BACKUP_PASSWORD=\$(cat /etc/relical/keys/example.test.key) plesk bin pleskrestore --restore $path -level domains -filter list:example.test -configuration-only" \
        "Plesk's own restore may not bring back a site's own PHP settings; check them afterwards." \
        'Delete the file afterwards: it holds the subscription'"'"'s settings and, encrypted, its passwords.'; do
        page text "$WORK/s4-config-status.html" | grep -qF -- "$want" || fail "the status page of Save as a file does not say '$want': $(page text "$WORK/s4-config-status.html" | head -c 1200)"
    done
    info=$(px "cd /var/lib/relical/restore && PLESK_BACKUP_PASSWORD=\$(cat /etc/relical/keys/example.test.key) plesk bin pleskrestore --info '$path'" 2>&1) || fail "pleskrestore --info $path: $info"
    grep -qF 'example.test' <<<"$info" && grep -qiE 'domain' <<<"$info" || fail "pleskrestore --info does not read $path as the domain example.test: $(head -c 800 <<<"$info")"
    # The screen's line, as written, run as root from the restore folder.
    cmd=$(page text "$WORK/s4-config-status.html" | grep -oF "PLESK_BACKUP_PASSWORD=\$(cat /etc/relical/keys/example.test.key) plesk bin pleskrestore --restore $path -level domains -filter list:example.test -configuration-only")
    px "cd /var/lib/relical/restore && $cmd" > "$WORK/s4-pleskrestore.txt" 2>&1 || fail "the line of the status page did not put the configuration back: $(tail -c 1500 "$WORK/s4-pleskrestore.txt")"
    dns=$(a_records)
    [[ $dns == *192.0.2.10* && $dns != *192.0.2.20* ]] || fail "after pleskrestore the A record of relicaltest is '$dns', not 192.0.2.10 again"
    px "doveadm auth test alice@example.test 'Al1ce-Pass-x' >/dev/null 2>&1" || fail "after pleskrestore alice's old password does not authenticate"
    php_after="subscription --show-php-settings '$(px 'plesk bin subscription --show-php-settings example.test' | sed -n 's/^memory_limit = //p' | head -n 1)'"
    php_after+=", site --show-php-settings '$(px 'plesk bin site --show-php-settings example.test' | sed -n 's/^memory_limit = //p' | head -n 1)'"
    php_after+=", the site's php.ini '$(px 'sed -n "s/^memory_limit = //p" /var/www/vhosts/system/example.test/etc/php.ini' | head -n 1)'"
    PHP_AFTER="memory_limit after the put-back, as found: $php_after (256M when backed up, 512M before the put-back; S3-L1 found a site's own PHP settings come back only in part)"
    printf 'note: %s\n' "$PHP_AFTER"
    px "rm -f '$path'"
    # As cust1, who owns example.test now, the same post is refused.
    login cust1 cust
    # Plesk's forgery token is the session's: read from cust1's own home.
    curl -sk -L -b "$COOKIES/cust" -c "$COOKIES/cust" -o "$WORK/s4-cust-home.html" "$BASE/smb/"
    token=$(page_token "$WORK/s4-cust-home.html")
    [ -n "$token" ] || fail "cust1's home page carries no forgery token"
    cust=$(px 'ls /var/lib/relical/restore | LC_ALL=C sort')
    l=$(plog_lines)
    curl -sk -L -b "$COOKIES/cust" -c "$COOKIES/cust" -o "$WORK/s4-config-cust.html" --data-urlencode "forgery_protection_token=$token" --data-urlencode "snapshot=$snap" "$BASE$action"
    REFUSAL=1 plog_screen "$l" "POST $action (cust1)" "$WORK/s4-config-cust.html"
    grep -q 'Permission denied' "$WORK/s4-config-cust.html" || fail "Save as a file posted as cust1 was not refused with Permission denied: $(perl -e "$PAGE_PL" text "$WORK/s4-config-cust.html" 2>/dev/null | head -c 600)"
    [ "$(px 'ls /var/lib/relical/restore | LC_ALL=C sort')" = "$cust" ] || fail "Save as a file posted as cust1 wrote a file"
    ok "with the A record relicaltest 192.0.2.10 and memory_limit 256M, Daily backup ran; then the record went to 192.0.2.20, memory_limit to 512M and alice's password changed; restore/index with Daily backup shows section 7 (first, its newest restore point chosen, which the select names '$label'); Save as a file, posted as its form posts, led to the status page, which says section 7's four paragraphs with $path and /etc/relical/keys/example.test.key; the file is 0600 root, pleskrestore --info reads it as example.test; the page's line run as root from /var/lib/relical/restore put the A record back to 192.0.2.10 and alice's old password authenticates; $PHP_AFTER; the file removed; the same post as cust1 ended on Permission denied and wrote nothing"
}

slice_4_off() {
    local n k d note
    say "slice 4.9 Overview with a job that is off"
    switch_job "$JP" off
    n=$(px 'cat /etc/relical/config.json' | jq '.jobs | length')
    k=$(px 'cat /etc/relical/config.json' | jq '[.jobs[] | select(.enabled == false)] | length')
    d=$(px 'ls /etc/relical/destinations' | grep -c '\.json$')
    [ "$k" -ge 1 ] || fail "no job is off after Turn off of $JP"
    [ "$(get admin "$M" "$WORK/s4-overview-off.html")" = 200 ] || fail "Overview"
    fix_check steps "$WORK/s4-overview-off.html" "both|$d destinations|$n jobs, $k off"
    note=$(perl -0ne 'my ($c) = m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s; print $1 if defined $c && $c =~ m{<div class="relical-tile-note">(.*?)</div>}s' "$WORK/s4-overview-off.html" | sed 's/<[^>]*>//g')
    [[ " · $note" == *" · $k off · "* ]] || fail "the Jobs tile's notes read '$note', without '$k off'"
    ok "Plan backup ($JP) turned off: Overview's step 2 reads '$n jobs, $k off' and the Jobs tile's notes '$note' (8a)"
}

slice_4_recreated() {
    local f0 k0 p0 b0 t id2 st row s
    say "slice 4.10 a re-created subscription: refused, its earlier backups left as they are"
    case $LAB in relical-v2-demo*) fail "the re-created subscription is never made in the owner's lab $LAB" ;; esac
    jobs_idle "$RUN_BUDGET"
    f0=$(docker exec "$SFTP" sh -c "find $SREPO -path '*/snapshots/*' -type f" | LC_ALL=C sort)
    k0=$(px 'cd /etc/relical/keys && ls -l --time-style=+ . && sha256sum example.test.key example.test.id')
    p0=$(px 'if [ -f /var/log/plesk/PMM/pmmcli.log ]; then wc -l < /var/log/plesk/PMM/pmmcli.log; else echo 0; fi')
    b0=$(px 'ls -d /var/log/plesk/PMM/backup-* 2>/dev/null | LC_ALL=C sort')
    px 'plesk bin subscription --remove example.test >/dev/null' || fail "removing example.test"
    s=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    px "plesk bin subscription --create example.test -owner cust1 -service-plan 'Default Domain' -ip $s -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null" || fail "creating example.test again"
    px "plesk bin subscription --update example.test -shell /opt/psa/bin/chrootsh >/dev/null"
    px "plesk bin mail --create alice@example.test -passwd 'Al1ce-Pass-x' -mailbox true >/dev/null"
    px "plesk bin database --create example_wp -domain example.test -type mysql >/dev/null"
    id2=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
    [ -n "$id2" ] && [ "$id2" != "$DOM" ] || fail "the re-created example.test has the id '$id2', the old one's ($DOM)"
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    job_ran "$jd"
    st=$(px "$R status --job $jd" | jq -c --arg t "$t" '.["example.test"] | [to_entries[] | .key as $u | .value | to_entries[] | select(.value.time >= $t) | {u: $u, a: .key, ok: .value.ok, e: .value.error}]')
    jq -e 'length > 0 and all(.[]; .a == "backup" and .ok == false and (.e | test("belongs to subscription id|but no owner file, so it may belong to an earlier subscription of the same name")))' <<<"$st" >/dev/null \
        || fail "the run of $jd after the re-creation recorded for example.test something else than the owner check's refusal: $st"
    jq -e 'map(.u) | index("panel-config") != null' <<<"$st" >/dev/null || fail "the run of $jd recorded no refused Plesk configuration of example.test: $st"
    [ "$(px 'if [ -f /var/log/plesk/PMM/pmmcli.log ]; then wc -l < /var/log/plesk/PMM/pmmcli.log; else echo 0; fi')" = "$p0" ] \
        && [ "$(px 'ls -d /var/log/plesk/PMM/backup-* 2>/dev/null | LC_ALL=C sort')" = "$b0" ] || fail "the run of $jd made a pleskbackup call for the re-created example.test (pmmcli.log or the PMM backup logs grew)"
    [ "$(docker exec "$SFTP" sh -c "find $SREPO -path '*/snapshots/*' -type f" | LC_ALL=C sort)" = "$f0" ] || fail "a snapshot file at the SFTP container changed after the re-creation"
    [ "$(px 'cd /etc/relical/keys && ls -l --time-style=+ . && sha256sum example.test.key example.test.id')" = "$k0" ] || fail "the keys folder or example.test's key or owner file changed after the re-creation"
    s='example.test: This repository belongs to an earlier subscription of the same name.'
    [ "$(get admin "$M/jobs/edit?id=$jd" "$WORK/s4-jd-recreated.html")" = 200 ] || fail "the page of $jd"
    page text "$WORK/s4-jd-recreated.html" | grep -qF " · $s" || fail "the Status fact of $jd does not give the reason '$s': $(page text "$WORK/s4-jd-recreated.html" | grep -o 'Status [^|]\{0,200\}' | head -n 1)"
    [ "$(get admin "$M/jobs/index" "$WORK/s4-jobs-recreated.html")" = 200 ] || fail "the Jobs tab"
    row=$(list_row "$WORK/s4-jobs-recreated.html" 'Daily backup')
    [[ $row == *"Failed "*" / $s |"* ]] || fail "the Jobs list's row of Daily backup does not give '$s' under its Last run: '$row'"
    DOM=$id2
    ok "example.test removed and made again (owner cust1, id $id2, was the old id): Run now of Daily backup ($jd) recorded for it only the owner check's refusal ($(jq -r 'map(.u) | join(", ")' <<<"$st")), no forget, no pleskbackup call (pmmcli.log $p0 lines before and after, no new PMM backup log); the job's page says '$s' as its Status reason and the Jobs list under Last run (5d); the $(grep -c . <<<"$f0") snapshot files at the SFTP container and the keys folder (example.test.key and .id) are as before"
}

# regression_4: on the server upgraded from 0.3.0, after regression_3
# (Whole site there, the whole subscription to the 0.3.0 repository):
# the switch is off on Default Domain; Whole site now takes Plesk
# configuration into example.test's 0.3.0 repository and leaves _server
# alone; the 0.3.0 night keeps every job copy, that one among them, and its
# own configuration backup runs as before; example.test's lock, sync and
# 0.3.0 plan-items are what they were before the upgrade.
regression_4() {
    local line jw t s0 snaps cfgsnap shown jobs
    say "regression 5.4.1. the switch is off on Default Domain after the upgrade from 0.3.0"
    line=$(plan_switch_off "after the upgrade from 0.3.0")
    ok "service_plan --info 'Default Domain' shows '$(tr -s ' ' <<<"$line" | sed 's/^ //')' after the upgrade from 0.3.0"

    say "regression 5.4.2. Whole site takes Plesk configuration into the 0.3.0 repository"
    login admin admin
    jw=$(job_id 'Whole site')
    s0=$(server_snaps)
    t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
    press_run_now "$jw"
    job_wait "$jw" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
    snaps=$(px "$R snapshots --subscription example.test --job $jw")
    cfgsnap=$(jq -r --arg j "job:$jw" --arg t "$t" '[.[] | select((.tags | index("panel-config")) and .time >= $t)] | if length == 1 and ((.[0].tags | sort) == ([$j, "panel-config", "relical-job"] | sort)) and .[0].paths == ["/panel-config-example.test.tar"] then .[0].id else empty end' <<<"$snaps")
    [ -n "$cfgsnap" ] || fail "the run of $jw left no one Plesk configuration snapshot tagged panel-config, job:$jw and relical-job with the one path /panel-config-example.test.tar: $(jq -c '[.[] | {id: .id[:8], time, tags, paths}]' <<<"$snaps")"
    repo_ids | grep -qx "$cfgsnap" || fail "the Plesk configuration snapshot ${cfgsnap:0:8} of $jw is not in example.test's 0.3.0 repository at the SFTP container"
    [ "$(server_snaps)" = "$s0" ] || fail "the run of $jw changed the _server repository: before $(tr '\n' ' ' <<<"$s0"), after $(server_snaps | tr '\n' ' ')"
    ok "Run now of Whole site ($jw): its Plesk configuration snapshot ${cfgsnap:0:8} (panel-config, job:$jw, relical-job; the one path /panel-config-example.test.tar) stands in example.test's 0.3.0 repository at the SFTP container; the _server snapshots the same before and after"

    say "regression 5.4.3. the 0.3.0 night keeps every job copy, Plesk configuration among them"
    jobs=$(px 'cat /etc/relical/config.json' | jq -r '[.jobs[].id] | join(" ")')
    NIGHT_JOBS=$jobs night030 reg4
    snaps_of "$jw" | grep -qx "$cfgsnap" || fail "the 0.3.0 night removed the Plesk configuration copy ${cfgsnap:0:8} of $jw"
    shown=$(shown_last030 example.test)
    settings_check "after the night with Plesk configuration in a job" "$shown" reg4
    ok "with every job's copies there ($jobs): $NIGHT_NOTE; the copy ${cfgsnap:0:8} kept; index/settings still shows the 0.3.0 settings and the Plesk configuration panel-config OK"

    say "regression 5.4.4. example.test's lock, sync and 0.3.0 plan-items as before the upgrade"
    [ -n "${SYNC030:-}" ] || fail "the state of example.test before the upgrade from 0.3.0 was not kept"
    [ "$(sync_state example.test)" = "$SYNC030" ] || fail "example.test's lock, sync or 0.3.0 plan-items changed across the upgrade: before $(tr '\n' ' ' <<<"$SYNC030"), after $(sync_state example.test | tr '\n' ' ')"
    ok "example.test reads $(tr '\n' ' ' <<<"$SYNC030")before the upgrade from 0.3.0 and after it (webspace get; inventory.php's plan_items): registering $SWITCH neither locked it nor put it out of sync"

    # The next release must keep the new copies too.
    KEPT030=$(kept030)
}

# upgrade: one server through every release (the owner's labs were
# upgraded in place the same way). The slice 1 package (FIRST_ZIP, release
# 1) with a destination and its job, which has no Runs and runs only by
# Run now; the release before ZIP's (PREV_ZIP) installed over it, with two
# jobs as the owner's slice 2 lab has them, each run once; then ZIP. The
# records releases 1 to PKG_RELEASE-1 wrote stay byte for byte as they
# were, config.json's job entries, each job's snapshots and the restic
# forget command lines too, and the pages read them: the destination with
# its "preset" lists, opens, tests OK, backs up and loses the key at its
# next save (contract 0.4.0, destination records; task S2-F4), and one
# elapse of the jobs timer starts nothing for the job without Runs.
upgrade() {
    local before mark e r out page rev rec jh ja jw j f t prev_rel lines0 lines1 snaps0 snaps1 cfg0 cfg1 row sync0 jobs_up
    prev_rel=$((PKG_RELEASE - 1))
    lab_names "$NAME-up" "$NAME"
    say "upgrade 1. containers, Plesk and data"
    lab_boot
    lab_data

    say "upgrade 2. install the slice 1 package"
    lab_install "$FIRST_ZIP"
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t1' "$PKG_VERSION")" ] || fail "Plesk's record of the slice 1 package: '$(module_record)'"
    ok "$FIRST_NAME installed ($PKG_VERSION-1)"

    say "upgrade 3. a destination and a job on the slice 1 package"
    login admin admin
    DEST_OLD=1 add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    [ "$DEST_ID" = d1 ] || fail "the slice 1 package's first destination is $DEST_ID, not d1"
    [ "$(get admin "$M/jobs/add" "$WORK/job-add-up.html")" = 200 ] || fail "Add job of the slice 1 package"
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add-up.html" 'job_name=Website backup' 'job_sources[]=files' 'job_sources[]=db' job_leave_out_logs=1 \
        "job_destination=$DEST_ID" job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_last=0)
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Add job of the slice 1 package did not save: $(head -c 600 <<<"$out")"
    JOB=j1
    jt <(cfg_job j1) '.runs == null' || fail "the slice 1 job has Runs: $(cfg_job j1)"
    run_now up
    px "test ! -e $SYSD/relical-jobs.timer" || fail "the slice 1 package installed a jobs timer"
    px 'cat /etc/relical/destinations/d1.json' > "$WORK/d1-slice1.json"
    jq -e '.preset == "none"' "$WORK/d1-slice1.json" >/dev/null || fail "the slice 1 package wrote d1 without \"preset\": $(cat "$WORK/d1-slice1.json")"
    ok "Lab SFTP (d1, its record with \"preset\": \"none\" as the slice 1 package writes it) and the job j1 (runs only by Run now) added over HTTP on the slice 1 package; Run now made its copies; no jobs timer"

    say "upgrade 4. the release before, $PKG_VERSION-$prev_rel, over it, and two jobs there"
    lab_install "$PREV_ZIP"
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t%s' "$PKG_VERSION" "$prev_rel")" ] || fail "Plesk's record after $PREV_NAME: '$(module_record)'"
    [ "$(px 'cat /etc/relical/destinations/d1.json')" = "$(cat "$WORK/d1-slice1.json")" ] || fail "$PREV_NAME rewrote the record of d1: $(px 'cat /etc/relical/destinations/d1.json')"
    jt <(cfg_job j1) '.runs == null and .enabled' || fail "$PREV_NAME changed the slice 1 job: $(cfg_job j1)"
    login admin admin
    runs_post hours 1 0
    add_job 'Hourly sites' files,leave,db 24/7/0/0/0 d1
    jh=$JOB_ID
    runs_post daily 01:00
    add_job 'Site archive' files,db everything d1
    ja=$JOB_ID
    JOB=$jh run_now up-hourly
    JOB=$ja run_now up-archive
    cfg_job "$jh" | jq -e '.runs == {"every": "hours", "hours": 1, "minute": 0, "at": "", "weekday": "", "month_day": ""} and .keep == {"hourly": 24, "daily": 7, "weekly": 0, "monthly": 0, "last": 0, "everything": false}' >/dev/null \
        || fail "$PREV_NAME's Hourly sites: $(cfg_job "$jh")"
    cfg_job "$ja" | jq -e '.runs.every == "daily" and .runs.at == "01:00" and .keep.everything == true' >/dev/null || fail "$PREV_NAME's Site archive: $(cfg_job "$ja")"
    jobs_up="Hourly sites ($jh, every hour at minute 0, Keep 24 hours and 7 days) and Site archive ($ja, daily at 01:00, Keep every backup)"
    # From slice 4: a whole-subscription job of the release before
    # (release 4's form posts job_covers=server), which takes Plesk
    # configuration from its first run after the upgrade (rule 22).
    jw=
    if [ "$SLICE" -ge 4 ]; then
        far_runs
        add_job 'Whole site' whole 0/14/8/12/0 d1
        jw=$JOB_ID
        t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
        press_run_now "$jw"
        job_wait "$jw" "$t" "$RUN_BUDGET" files db:example_wp mail
        cfg_job "$jw" | jq -e '.sources == ["files", "db", "mail"]' >/dev/null || fail "$PREV_NAME's Whole site: $(cfg_job "$jw")"
        px "cat /etc/relical/jobs/$jw.json" | jq -e '.whole_subscription == true and .sources == ["files", "db", "mail"]' >/dev/null || fail "the record of $PREV_NAME's Whole site: $(px "cat /etc/relical/jobs/$jw.json")"
        [ "$(snaps_of "$jw" | wc -l)" -ge 3 ] && [ "$(px "$R snapshots --subscription example.test --job $jw" | count panel-config)" = 0 ] \
            || fail "$PREV_NAME's Whole site did not back up mail, files and example_wp without Plesk configuration: $(px "$R snapshots --subscription example.test --job $jw" | jq -c '[.[] | {id: .id[:8], tags}]')"
        jobs_up+=" and Whole site ($jw, the whole subscription of the whole server, sources files, db, mail as $PREV_NAME saves it)"
    fi
    ok "$PREV_NAME installed in place over the slice 1 package; d1's record (with \"preset\") and j1 unchanged by it; $jobs_up added over HTTP as the owner's slice 2 lab has them, each run once by Run now"

    say "upgrade 5. what the earlier releases wrote, before $PKG_VERSION-$PKG_RELEASE"
    # Hourly sites runs by itself at every full hour: what is kept and
    # compared below must not straddle one of its runs.
    quiet_hour
    px 'rm -rf /root/records-before && mkdir /root/records-before && cp -a /etc/relical/destinations /etc/relical/jobs /root/records-before/'
    px 'cd /root/records-before && find . -type f | LC_ALL=C sort' > "$WORK/records-before.txt"
    grep -qx './destinations/d1.json' "$WORK/records-before.txt" && grep -qx "./jobs/$jh.json" "$WORK/records-before.txt" && grep -qx './jobs/j1.json' "$WORK/records-before.txt" \
        || fail "the records to keep: $(tr '\n' ' ' < "$WORK/records-before.txt")"
    cfg0=$(px 'cat /etc/relical/config.json' | jq -S .jobs)
    lines0=$(for j in j1 "$jh"; do forget_line "$j"; done)
    snaps0=$(for j in j1 "$jh" "$ja" $jw; do printf '%s: %s\n' "$j" "$(snaps_of "$j" | tr '\n' ' ')"; done)
    if [ -n "$jw" ]; then sync0=$(sync_state example.test); fi
    ok "kept: $(wc -l < "$WORK/records-before.txt") record files ($(sed 's#^\./##' "$WORK/records-before.txt" | paste -sd' ' -)), config.json's $(jq length <<<"$cfg0") job entries, each job's snapshot ids, and the restic forget command lines of j1 and Hourly sites"

    say "upgrade 6. upgrade to $PKG_VERSION-$PKG_RELEASE"
    lab_install "$ZIP"
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t%s' "$PKG_VERSION" "$PKG_RELEASE")" ] || fail "Plesk's record after the upgrade: '$(module_record)'"
    [ "$(px 'cd /etc/relical && find destinations jobs -type f | LC_ALL=C sort | sed "s#^#./#"')" = "$(cat "$WORK/records-before.txt")" ] \
        || fail "the upgrade added or removed a record file: $(diff "$WORK/records-before.txt" <(px 'cd /etc/relical && find destinations jobs -type f | LC_ALL=C sort | sed "s#^#./#"'))"
    while IFS= read -r f; do
        px "cmp /root/records-before/$f /etc/relical/$f" || fail "the upgrade changed the record $f: $(px "cat /etc/relical/$f")"
    done < "$WORK/records-before.txt"
    cfg1=$(px 'cat /etc/relical/config.json' | jq -S .jobs)
    if [ -n "$jw" ]; then
        # The installer renders config.json again: a whole-subscription
        # record of release 4 now lists Plesk configuration last (rule 22;
        # contract 0.4.0, "Job records: Subscriptions and Except"), and
        # nothing else of any entry changes.
        jq -e --arg w "$jw" '[.[] | select(.id == $w)] | length == 1 and .[0].sources == ["files", "db", "mail"]' <<<"$cfg0" >/dev/null || fail "config.json's entry of $jw before the upgrade: $(jq -c --arg w "$jw" '.[] | select(.id == $w)' <<<"$cfg0")"
        [ "$cfg1" = "$(jq -S --arg w "$jw" 'map(if .id == $w then .sources += ["panel-config"] else . end)' <<<"$cfg0")" ] \
            || fail "the upgrade changed config.json's job entries otherwise than adding panel-config last to the sources of $jw: $(diff <(echo "$cfg0") <(echo "$cfg1"))"
        [ "$(sync_state example.test)" = "$sync0" ] || fail "the upgrade changed example.test's lock, sync or 0.3.0 plan-items: before $(tr '\n' ' ' <<<"$sync0"), after $(sync_state example.test | tr '\n' ' ')"
    else
        [ "$cfg1" = "$cfg0" ] || fail "the upgrade changed config.json's job entries: $(diff <(echo "$cfg0") <(echo "$cfg1"))"
    fi
    login admin admin
    jobs_timer_installed "the upgrade from the release before"
    lines1=$(for j in j1 "$jh"; do forget_line "$j"; done)
    [ "$lines1" = "$lines0" ] || fail "the restic forget command lines changed: before $lines0, after $lines1"
    snaps1=$(for j in j1 "$jh" "$ja" $jw; do printf '%s: %s\n' "$j" "$(snaps_of "$j" | tr '\n' ' ')"; done)
    [ "$snaps1" = "$snaps0" ] || fail "the snapshots of the jobs changed: before $snaps0, after $snaps1"
    ok "after the upgrade every record is byte for byte as before (cmp of $(wc -l < "$WORK/records-before.txt") files: d1 with \"preset\", j1 without Runs, Hourly sites, Site archive$([ -z "$jw" ] || printf ', Whole site')), config.json's job entries are as before ($(if [ -n "$jw" ]; then printf "but for panel-config added last to the sources of Whole site; example.test's %s and its plan-items the same" "$(head -n 1 <<<"$sync0")"; else printf 'no key added or changed'; fi)), the restic forget command lines of j1 and Hourly sites are the same ('$(forget_tail "$(head -n 1 <<<"$lines1")")'; '$(forget_tail "$(tail -n 1 <<<"$lines1")")'), each job's snapshots the same; the jobs timer as the package has it"

    say "upgrade 6.1. the pages read the earlier releases' jobs"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-up.html")" = 200 ] || fail "the Jobs tab after the upgrade"
    fix_check jobslist "$WORK/jobs-up.html"
    row=$(list_row "$WORK/jobs-up.html" 'Website backup')
    [ "$(cut -d'|' -f5,6 <<<"$row")" = ' Only when I press Run now | 14 days · 8 weeks · 12 months ' ] || fail "the Jobs list's row of j1: '$row'"
    row=$(list_row "$WORK/jobs-up.html" 'Hourly sites')
    [ "$(cut -d'|' -f5,6 <<<"$row")" = ' Hourly, every hour at minute 0 | 24 hours · 7 days ' ] || fail "the Jobs list's row of Hourly sites: '$row'"
    row=$(list_row "$WORK/jobs-up.html" 'Site archive')
    [ "$(cut -d'|' -f5,6 <<<"$row")" = ' Daily at 01:00 | Every backup ' ] || fail "the Jobs list's row of Site archive: '$row'"
    for j in j1:'Keep One backup a day for the last 14 days One backup a week for the last 8 weeks One backup a month for the last 12 months' \
        "$jh":'Keep One backup an hour for the last 24 hours One backup a day for the last 7 days' "$ja":'Keep Keep every backup'; do
        [ "$(get admin "$M/jobs/edit?id=${j%%:*}" "$WORK/job-up-${j%%:*}.html")" = 200 ] || fail "the page of ${j%%:*} after the upgrade"
        [[ $(page box "$WORK/job-up-${j%%:*}.html" relical-job-saved-keep) == "${j#*:}"* ]] || fail "the page of ${j%%:*} shows its Keep as '$(page box "$WORK/job-up-${j%%:*}.html" relical-job-saved-keep)', not '${j#*:} ...'"
    done
    [ "$(page select "$WORK/job-up-j1.html" job_runs_every)" = none ] || fail "the page of j1 does not open on 'Only when I press Run now'"
    [ "$(px 'cat /etc/relical/jobs/j1.json')" = "$(px 'cat /root/records-before/jobs/j1.json')" ] || fail "opening the pages rewrote j1"
    ok "the Jobs list reads j1 'Only when I press Run now' (Keeps '14 days · 8 weeks · 12 months'), Hourly sites 'Hourly, every hour at minute 0' ('24 hours · 7 days') and Site archive 'Every backup'; each job's page shows its Keep as text, j1's Run this job opens on Only when I press Run now; nothing rewritten"

    if [ -n "$jw" ]; then
        say "upgrade 6.1.1. the release before's whole-subscription job takes Plesk configuration"
        row=$(list_row "$WORK/jobs-up.html" 'Whole site')
        [ "$(cut -d'|' -f2 <<<"$row")" = ' The whole subscription ' ] || fail "the Jobs list's Backs up of Whole site: '$row'"
        [ "$(get admin "$M/jobs/edit?id=$jw" "$WORK/job-up-$jw.html")" = 200 ] || fail "the page of $jw after the upgrade"
        fix_check members "$WORK/job-up-$jw.html" server
        [ "$(page box "$WORK/job-up-$jw.html" relical-job-saved)" = "Back up The whole subscription Website files, databases, mail and Plesk configuration of each subscription." ] \
            || fail "Back up on the page of $jw reads '$(page box "$WORK/job-up-$jw.html" relical-job-saved)'"
        [ "$(page box "$WORK/job-up-$jw.html" relical-job-saved-except)" = 'Except None' ] || fail "Except on the page of $jw reads '$(page box "$WORK/job-up-$jw.html" relical-job-saved-except)'"
        before=$(px "$R snapshots --subscription example.test --job $jw" | count panel-config)
        [ "$before" = 0 ] || fail "Whole site holds $before Plesk configuration snapshots before its first run after the upgrade"
        t=$(px "date -u -d '-1 sec' +%Y-%m-%dT%H:%M:%SZ")
        press_run_now "$jw"
        job_wait "$jw" "$t" "$RUN_BUDGET" files db:example_wp mail panel-config
        out=$(px "$R snapshots --subscription example.test --job $jw")
        jq -e --arg j "job:$jw" '[.[] | select(.tags | index("panel-config"))] | length == 1 and ((.[0].tags | sort) == ([$j, "panel-config", "relical-job"] | sort)) and .[0].paths == ["/panel-config-example.test.tar"]' <<<"$out" >/dev/null \
            || fail "Run now of $jw after the upgrade did not make one Plesk configuration snapshot: $(jq -c '[.[] | {id: .id[:8], tags, paths}]' <<<"$out")"
        px "cmp /root/records-before/jobs/$jw.json /etc/relical/jobs/$jw.json" || fail "opening the pages or the run of $jw rewrote its record: $(px "cat /etc/relical/jobs/$jw.json")"
        ok "Whole site ($jw, saved by $PREV_NAME) reads 'The whole subscription' in the Jobs list (6a) and on its page 'Website files, databases, mail and Plesk configuration of each subscription.', Except 'None', with Subscriptions in this job; Run now after the upgrade made one Plesk configuration snapshot (panel-config, job:$jw, relical-job; the one path /panel-config-example.test.tar); its record is still byte for byte as $PREV_NAME wrote it"
    fi

    say "upgrade 6.2. the slice 1 destination after the upgrade"
    before=$(snaps_of j1)
    [ "$(get admin "$M" "$WORK/overview-up.html")" = 200 ] || fail "Overview after the upgrade"
    fix_check tabs "$WORK/overview-up.html"
    fix_check installed "$WORK/overview-up.html"
    [ "$(get admin "$M/index/destinations" "$WORK/dests-up.html")" = 200 ] || fail "the Destinations tab after the upgrade"
    fix_check tabs "$WORK/dests-up.html"
    fix_check destlist "$WORK/dests-up.html"
    [ "$(list_row "$WORK/dests-up.html" 'Lab SFTP' | cut -d'|' -f2)" = ' SFTP server ' ] || fail "the Destinations list does not read d1 as 'SFTP server': '$(list_row "$WORK/dests-up.html" 'Lab SFTP')'"
    page=$WORK/dest-up.html
    [ "$(get admin "$M/index/destination?id=d1" "$page")" = 200 ] || fail "the page of d1 after the upgrade"
    fix_check preset "$page"
    fix_check hostkey "$page"
    # Listing and opening only read the record: it is as slice 1 wrote it.
    [ "$(px 'cat /etc/relical/destinations/d1.json')" = "$(cat "$WORK/d1-slice1.json")" ] || fail "listing or opening d1 rewrote its record: $(px 'cat /etc/relical/destinations/d1.json')"
    post admin "$M/index/destination-check" "$page" "op=probe&id=d1" > "$WORK/dest-probe-up.json"
    test_said "$WORK/dest-probe-up.json" ok 'Relical wrote, read back and removed a test file in relical on sftp.example.test.'
    # Test connection keeps its result as the record's last test: a write,
    # which leaves the key out (contract 0.4.0, destination records).
    px 'cat /etc/relical/destinations/d1.json' | jq -e --argjson o "$(cat "$WORK/d1-slice1.json")" '(has("preset") | not) and .rev == $o.rev and .sftp == $o.sftp and .last_test.ok == true' >/dev/null \
        || fail "d1 after Test connection: $(px 'cat /etc/relical/destinations/d1.json')"
    JOB=j1 run_now up-after
    [ "$(snaps_of j1 | wc -l)" -gt "$(wc -l <<<"$before")" ] || fail "Run now of j1 after the upgrade made no new copy at d1"
    [ "$(get admin "$M/index/destination?id=d1" "$page")" = 200 ] || fail "the page of d1"
    rev=$(form_value "$page" dest_rev)
    [[ $rev =~ ^[0-9]+$ ]] || fail "the page of d1 carries no revision ('$rev')"
    out=$(postForm admin "$M/index/destination?id=d1" "$page" 'dest_name=Lab SFTP saved' "dest_host=$(form_value "$page" dest_host)" "dest_port=$(form_value "$page" dest_port)" \
        "dest_user=$(form_value "$page" dest_user)" "dest_path=$(form_value "$page" dest_path)" dest_fingerprint= "dest_rev=$rev")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/destination?id=d1"' <<<"$out" || fail "Save on the page of d1 after the upgrade: $(head -c 600 <<<"$out")"
    rec=$(px 'cat /etc/relical/destinations/d1.json')
    jq -e --argjson r "$rev" --argjson o "$(cat "$WORK/d1-slice1.json")" '(has("preset") | not) and .name == "Lab SFTP saved" and .rev == $r + 1 and .sftp == $o.sftp and .type == "sftp"' <<<"$rec" >/dev/null \
        || fail "the record of d1 after its save: $rec"
    ok "after the upgrade the record d1 the slice 1 package wrote (with \"preset\": \"none\") is listed on the Destinations tab as 'SFTP server' and its page opens without a preset and with Check host key in the Host row, neither of which rewrote it; Test connection answers OK (the write test) and its last-test write leaves the key out (same revision, same place), Run now of j1 backs up to it; Save on its page (name 'Lab SFTP saved') wrote revision $((rev + 1)) without the key, the host, port, user and folder as before; Overview and Destinations draw the six tabs"

    say "upgrade 7. one elapse of the jobs timer (every minute: the lab's drop-in)"
    fast_timer on
    before=$(snaps_of j1)
    mark=$(log_mark)
    e=$(unit_time relical-jobs.timer NextElapseUSecRealtime)
    r=$(pass_ran_after "$e" 300)
    [ "$(log_since "$mark" | log_starts j1)" = 0 ] && [ "$(snaps_of j1)" = "$before" ] || fail "the pass after the upgrade started j1, whose Runs are null"
    jobs_idle "$RUN_BUDGET"
    fast_timer off
    ok "relical-jobs.service ran a pass at the elapse at $(at_local "$e" '%H:%M') (ended $(at_local "$r" '%H:%M:%S')) and did not start j1: no start line, no new copy (the lab's drop-in, removed again, the units byte for byte as before it)"

    lab_step_end
    if [ "${KEEP:-0}" != 1 ]; then lab_remove; fi
}

# quiet_hour: waits, when the clock is 40 minutes or more into the hour,
# until two minutes past the next; then until no job runs. A job that runs
# every hour at minute 0 then starts no run for at least 38 minutes.
quiet_hour() {
    local now m
    now=$(now_s)
    m=$(((now % 3600) / 60))
    if [ "$m" -ge 40 ]; then
        printf 'note: %s minutes into the hour; waiting until two minutes past the next hour\n' "$m"
        sleep $((3600 - now % 3600 + 120))
    fi
    jobs_idle "$RUN_BUDGET"
}

fresh() {
    local f n need
    lab_names "$NAME"
    touch "$WORK/fresh-start"
    say "fresh 1. containers, Plesk and data"
    lab_boot
    lab_data

    say "fresh 2. install $PKG_VERSION-$PKG_RELEASE"
    lab_install "$ZIP"
    # The control interface needs a configured server (it answers "the
    # server name could not be read" before a destination is saved), so
    # the stamps are read from Plesk's own record.
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t%s' "$PKG_VERSION" "$PKG_RELEASE")" ] || fail "Plesk's record of the fresh install: '$(module_record)'"
    ok "$PKG_NAME installed on a fresh server"

    say "fresh 3. the administrator's login link"
    login_check

    # The owner's lab gets the last slice's hold alone: each hold sets up
    # what that slice shows him, and an earlier slice's would add its own
    # destination and jobs, or check words the later slice changed.
    if [ "${HOLD:-0}" = 1 ]; then
        if [ "$SLICE" -ge 1 ]; then
            say "fresh 4.$SLICE. slice $SLICE, held for the owner"
            "slice_${SLICE}_hold"
        fi
    else
        for n in $(seq 1 "$SLICE"); do
            say "fresh 4.$n. slice $n"
            "slice_$n"
        done
    fi

    if [ "${FACTS:-0}" = 1 ]; then facts; fi

    # No page this part opened says "Relical is installed" or "Add a
    # destination, then a job." (Overview shows the set-up steps since
    # slice 3), and no v2 administrator page shows the word cover.
    say "fresh 5. no page says 'Relical is installed' or 'Add a destination, then a job.', none shows the word cover"
    n=0
    while IFS= read -r f; do
        fix_check installed "$f"
        n=$((n + 1))
    done < <(find "$WORK" -maxdepth 1 -name '*.html' -newer "$WORK/fresh-start" | LC_ALL=C sort)
    [ "$n" -gt 0 ] || fail "the fresh part kept no page to read"
    need=(index/index)
    if [ "$SLICE" -ge 1 ] && [ "${HOLD:-0}" != 1 ]; then
        need+=(index/destinations index/destination-add index/destination jobs/index jobs/add jobs/edit recovery/index settings/index log/index restore/index restore/files restore/database)
        if [ "$SLICE" -ge 3 ]; then need+=(restore/mail); fi
    fi
    screen_nocover "$WORK/fresh-start" "${need[@]}"
    ok "none of the $n pages the fresh part kept says 'Relical is installed' or 'Add a destination, then a job.'; none of the $NOCOVER_N v2 administrator pages it kept ($(tr ' ' ',' <<<"${need[*]}") among them) shows the word cover, covers, covered or covering"

    if [ "${HOLD:-0}" = 1 ]; then
        say "hold"
        HELD=1
        printf '\nThe lab %s is running (slice %s, %s-%s).\n' "$LAB" "$SLICE" "$PKG_VERSION" "$PKG_RELEASE"
        printf 'Administrator: %s\n' "$(login_link admin /modules/relical/index.php)"
        printf 'The browser will warn about the self-signed certificate.\n'
        if [ -n "${HOLD_NOTE:-}" ]; then printf '%s\n' "$HOLD_NOTE"; fi
        printf 'Plesk first shows its End-User License Agreement, for a person to accept; the link works once.\n'
        case $LAB in
            relical-v2-demo*) printf 'Remove it only once the owner is done with it: OWNER_DONE=1 NAME=%s panels/plesk/tests/docker/v2-lab-down.sh\n' "$LAB" ;;
            *) printf 'Remove it with: NAME=%s panels/plesk/tests/docker/v2-lab-down.sh\n' "$LAB" ;;
        esac
    fi
    lab_step_end
}

# Every slice up to SLICE has its checks (slice_<n>, defined above), and
# the owner's lab of slice n its hold (slice_<n>_hold).
for n in $(seq 1 "$SLICE"); do
    declare -F "slice_$n" >/dev/null || fail "v2-lab.sh has no checks for slice $n (slice_$n)"
done
if [ "${HOLD:-0}" = 1 ] && [ "$SLICE" -ge 1 ]; then
    declare -F "slice_${SLICE}_hold" >/dev/null || fail "v2-lab.sh has no owner's lab for slice $SLICE (slice_${SLICE}_hold)"
fi
for part in $PARTS; do "$part"; done

say "summary"
screen_flush
echo "Relical screens and forms opened: $(wc -l < "$WORK/screens.txt"); lines they added to panel.log: $(awk -F'\t' '{s += $1} END {print s + 0}' "$WORK/screens.txt"), none of them an ERR line other than a message the page showed or an expected refusal"
echo "Relical screens checked on their HTML (doubled ids; on the form pages, scripts after the form; on the job's page, Run now): $(wc -l < "$WORK/screens-checked.txt" 2>/dev/null || echo 0)"
# The status messages read on the page a redirect led to (msg_page): how
# often the first GET missed the message and the second showed it.
if [ -s "$WORK/msg-after-redirect.tsv" ]; then
    echo "Status messages read on the page a redirect led to: $(wc -l < "$WORK/msg-after-redirect.tsv"); the first GET missed the message $(grep -c $'\tsecond$' "$WORK/msg-after-redirect.tsv") times$(awk -F'\t' '$2 == "second" { printf "%s%s", (n++ ? "; " : " ("), $1 } END { if (n) printf ")" }' "$WORK/msg-after-redirect.tsv")"
else
    echo "Status messages read on the page a redirect led to: 0"
fi
lab_times
printf '\nPASS\n'
