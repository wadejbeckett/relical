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
#   upgrade     (SLICE 2 and later) install PREV_ZIP, the slice 1 package
#               as the owner has it, add a destination and a job there
#               (a job of slice 1 runs only by Run now), upgrade to ZIP and
#               check that the destination record slice 1 wrote (with its
#               "preset") still lists, opens, tests, backs up and loses the
#               key at its next save, that the jobs timer is installed and
#               that one elapse of it starts nothing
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
#   PREV_ZIP=<path> the slice 1 package (0.4.0 release 1) as the owner
#                  has it (required for the upgrade part)
#   NEXT_ZIP=<path> a throwaway package of the same version with the
#                  release raised by one and every stamp of it changed,
#                  built from a scratch copy of the commit; the regression
#                  part's step 6 installs it over ZIP. Without it, step 6
#                  installs ZIP with only meta.xml's release raised.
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
#                  "regression fresh upgrade" from SLICE=2
#   HOLD=1         keep the fresh part's containers running for the owner
#                  and print the administrator's login link; needs NAME;
#                  PARTS defaults to "fresh"; remove the lab with
#                  v2-lab-down.sh NAME=<prefix> only after he is done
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
if [ "$SLICE" -ge 2 ]; then PARTS=${PARTS:-regression fresh upgrade}; fi
PARTS=${PARTS:-regression fresh}
for part in $PARTS; do
    case $part in regression | fresh | upgrade) ;; *) fail "PARTS: unknown part '$part' (regression, fresh, upgrade)" ;; esac
done
if [[ " $PARTS " == *' upgrade '* ]]; then
    [ "$SLICE" -ge 2 ] || fail "the upgrade part checks the upgrade from the slice 1 package, so it needs SLICE=2 or later"
    [ -n "${PREV_ZIP:-}" ] && [ -f "$PREV_ZIP" ] || fail "PREV_ZIP=<the slice 1 package> is required for the upgrade part ('${PREV_ZIP:-}')"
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
    PREV_NAME=$(basename "$PREV_ZIP")
    cp -- "$PREV_ZIP" "$WORK/prev.zip"
    PREV_ZIP=$WORK/prev.zip
fi
if [ -n "${NEXT_ZIP:-}" ]; then
    NEXT_NAME=$(basename "$NEXT_ZIP")
    cp -- "$NEXT_ZIP" "$WORK/next-given.zip"
    NEXT_ZIP=$WORK/next-given.zip
fi
export -n ZIP BASE_ZIP PREV_ZIP NEXT_ZIP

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
    [ "$(pkg_stamp "$PREV_ZIP" version)-$(pkg_stamp "$PREV_ZIP" release)" = "$PKG_VERSION-1" ] \
        || fail "PREV_ZIP is $(pkg_stamp "$PREV_ZIP" version)-$(pkg_stamp "$PREV_ZIP" release), not the slice 1 package $PKG_VERSION-1"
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
    jobs0=$(if [ -n "${JOB:-}" ]; then job_snaps | ids; fi)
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
        [ "$(job_snaps | ids)" = "$jobs0" ] || fail "the night ($1) removed or added a copy of the job $JOB: before $jobs0, after $(job_snaps | ids)"
    fi
    before=$(repo_ids)
    [ "$before" = "$(cat <(ids < "$WORK/plain-$1-1.json") <(printf '%s' "$jobs0" | sed '/^$/d') | LC_ALL=C sort)" ] \
        || fail "after the night ($1) example.test's repository holds snapshots that are neither 0.3.0's nor the job's"
    service_ran check
    [ "$(repo_ids)" = "$before" ] || fail "the weekly check ($1) changed the snapshots of example.test's repository"
    px "$R report" > "$WORK/report-$1.json" || fail "relical report ($1): $(head -c 600 "$WORK/report-$1.json")"
    NIGHT_NOTE="backup --all and check --all each to its end with exit 0; the 0.3.0 copies $(jq length "$WORK/plain-$1-0.json") before, 3 new, $(jq length "$WORK/plain-$1-1.json") after, the oldest and newest of each unit"
    if [ -n "$jobs0" ]; then NIGHT_NOTE+=", the job's $(wc -l <<<"$jobs0") copies all kept (--keep-tag relical-job)"; fi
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
    if [ "${HOLD:-0}" = 1 ]; then slice_1_hold; return; fi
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
    grep -qF '<span class="relical-label">Backup type</span><div><span>Incremental</span><span class="relical-hint">Each run stores only what changed; every backup restores on its own.</span>' "$WORK/job-add.html" \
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
    # only choice (no 0.3.0 settings, so no "No job"), so the Job choice is
    # plain text, not a select.
    [ "$(get admin "$M/restore/index?dom_id=$DOM" "$WORK/restore-job.html")" = 200 ] || fail "the Backups page of example.test with the job"
    grep -qF '<p>Job: <strong>Website backup</strong></p>' "$WORK/restore-job.html" && ! grep -q 'id="relical-job"' "$WORK/restore-job.html" \
        && grep -qF 'These are the backups of the job <strong>Website backup</strong>' "$WORK/restore-job.html" \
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
    ok "three Run nows each backed up files and example_wp tagged job:j1 and relical-job and thinned the job to its newest copy of each (Keep newest 1); the repository holds just those two; Jobs list, job page and Overview ('1 OK · 0 failed', Restore link, steps 1 and 2 Done) show the run as OK; restore/index?dom_id=$DOM, plain before the job, now shows j1 as its one Job (plain text), 'These are the backups of the job Website backup' and its files copy"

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

# add_job <name> <sources> <keep> <destination>: Add a job over HTTP with
# the Runs of RUNS_POST, as a browser posts the form (SCREENS-3 6c to 6i).
# <sources> is comma separated: whole (Back up "The whole subscription",
# whose parts the server takes, so no part is posted), or the parts mail,
# files and db (Back up "Only these parts:"); leave ticks Leave out "Log
# files". Subscriptions is "The whole server". <keep> is everything (Keep
# every backup: the six boxes are greyed and post nothing) or
# H/D/W/M/L[/Y], the hours, days, weeks, months and newest counts and the
# years, 0 when left out. Save, not Save and run now. Sets JOB_ID.
add_job() {
    local name=$1 src=$2 keep=$3 dest=$4 out h d w m l y part parts=()
    local f=(job_name="$name")
    for part in mail files db; do
        case ,$src, in *,$part,*) parts+=("job_sources[]=$part") ;; esac
    done
    case ,$src, in
        *,whole,*)
            [ "${#parts[@]}" = 0 ] || fail "add_job: '$src' names parts beside whole"
            f+=(job_back_up=whole) ;;
        *) f+=(job_back_up=parts "${parts[@]}") ;;
    esac
    f+=(job_covers=server)
    case ,$src, in *,leave,*) f+=(job_leave_out_logs=1) ;; *) f+=(job_leave_out_logs=0) ;; esac
    f+=("job_destination=$dest" "${RUNS_POST[@]}")
    if [ "$keep" = everything ]; then
        f+=(job_keep_mode=everything)
    else
        IFS=/ read -r h d w m l y <<<"$keep"
        f+=(job_keep_mode=table "job_keep_hourly=$h" "job_keep_daily=$d" "job_keep_weekly=$w" "job_keep_monthly=$m" "job_keep_yearly=${y:-0}" "job_keep_last=$l")
    fi
    [ "$(get admin "$M/jobs/add" "$WORK/job-add-s2.html")" = 200 ] || fail "Add a job"
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add-s2.html" "${f[@]}")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/jobs\\/index"' <<<"$out" || fail "Add a job '$name' did not save: $(head -c 600 <<<"$out")"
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
    [ "$(get admin "$M/jobs/edit?id=$1" "$page")" = 200 ] || fail "the page of $1 after Turn $2"
    if [ "$2" = off ]; then msg="$name is off: it makes no new backups. What it stored stays restorable; nothing is deleted."; else msg="$name is on"; fi
    grep -qF "$msg" "$page" || fail "the page of $1 after Turn $2 does not say '$msg'"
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
    if [ "${HOLD:-0}" = 1 ]; then slice_2_hold; return; fi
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
    [ "$(grep -c "<td>$n</td>" "$WORK/jobs-s2-0.html")" = 2 ] || fail "the Jobs list does not show both new jobs with the next run '$n'"
    grep -q '<td>Every backup</td>' "$WORK/jobs-s2-0.html" || fail "the Jobs list does not show Keeps 'Every backup' for Site archive"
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
    [ "$(get admin "$M" "$WORK/overview-s2-run.html")" = 200 ] || fail "Overview after Run all jobs now"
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

# upgrade: the slice 1 package (PREV_ZIP) with a destination and its job
# (which runs only by Run now), upgraded to ZIP: the jobs timer is
# installed, one elapse runs a pass that starts nothing, and the job's
# page still reads "When you press Run now". The destination record the
# slice 1 package wrote, with its "preset" key, still lists, opens, tests
# OK and backs up after the upgrade, and loses the key at its next save
# (contract 0.4.0, destination records; task S2-F4).
upgrade() {
    local before mark e r out page rev rec
    lab_names "$NAME-up" "$NAME"
    say "upgrade 1. containers, Plesk and data"
    lab_boot
    lab_data

    say "upgrade 2. install the slice 1 package"
    lab_install "$PREV_ZIP"
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t1' "$PKG_VERSION")" ] || fail "Plesk's record of the slice 1 package: '$(module_record)'"
    ok "$PREV_NAME installed ($PKG_VERSION-1)"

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
    ok "Lab SFTP (d1, its record with \"preset\": \"none\" as the slice 1 package writes it) and the job j1 (runs only by Run now) added over HTTP on the slice 1 package; Run now made its copies; no jobs timer"

    say "upgrade 4. upgrade to $PKG_VERSION-$PKG_RELEASE"
    lab_install "$ZIP"
    [ "$(module_record | cut -f2,3)" = "$(printf '%s\t%s' "$PKG_VERSION" "$PKG_RELEASE")" ] || fail "Plesk's record after the upgrade: '$(module_record)'"
    login admin admin
    jobs_timer_installed "the upgrade from the slice 1 package"
    jt <(cfg_job j1) '.runs == null and .enabled' || fail "the upgrade changed the slice 1 job: $(cfg_job j1)"
    [ "$(get admin "$M/jobs/edit?id=j1" "$WORK/job-up.html")" = 200 ] && grep -qF 'When you press Run now' "$WORK/job-up.html" || fail "the job's page after the upgrade does not read 'When you press Run now'"
    ok "$PKG_NAME installed over the slice 1 package in place; the jobs timer installed (the package's units, enabled, every 15 minutes); j1 unchanged (Runs null, on) and its page reads 'When you press Run now'"

    say "upgrade 4.1. the slice 1 destination after the upgrade"
    before=$(snaps_of j1)
    [ "$(px 'cat /etc/relical/destinations/d1.json')" = "$(cat "$WORK/d1-slice1.json")" ] || fail "the upgrade rewrote the record of d1: $(px 'cat /etc/relical/destinations/d1.json')"
    [ "$(get admin "$M" "$WORK/overview-up.html")" = 200 ] || fail "Overview after the upgrade"
    fix_check tabs "$WORK/overview-up.html"
    fix_check installed "$WORK/overview-up.html"
    [ "$(get admin "$M/index/destinations" "$WORK/dests-up.html")" = 200 ] && grep -qF 'Lab SFTP' "$WORK/dests-up.html" || fail "the Destinations tab after the upgrade does not list Lab SFTP"
    fix_check tabs "$WORK/dests-up.html"
    page=$WORK/dest-up.html
    [ "$(get admin "$M/index/destination?id=d1" "$page")" = 200 ] || fail "the page of d1 after the upgrade"
    fix_check preset "$page"
    fix_check hostkey "$page"
    # Listing and opening only read the record: it is as slice 1 wrote it.
    [ "$(px 'cat /etc/relical/destinations/d1.json')" = "$(cat "$WORK/d1-slice1.json")" ] || fail "listing or opening d1 rewrote its record: $(px 'cat /etc/relical/destinations/d1.json')"
    post admin "$M/index/destination-check" "$page" "op=probe&id=d1" > "$WORK/dest-probe-up.json"
    jt "$WORK/dest-probe-up.json" '.ok == true' || fail "Test connection of d1 after the upgrade: $(cat "$WORK/dest-probe-up.json")"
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
    jq -e --argjson r "$rev" --argjson o "$(cat "$WORK/d1-slice1.json")" '(has("preset") | not) and .name == "Lab SFTP saved" and .rev == $r + 1 and .sftp == $o.sftp' <<<"$rec" >/dev/null \
        || fail "the record of d1 after its save: $rec"
    ok "after the upgrade the record d1 the slice 1 package wrote (with \"preset\": \"none\") is unchanged by the install, listed on the Destinations tab and its page opens without a preset and with Check host key in the Host row, neither of which rewrote it; Test connection passes and its last-test write leaves the key out (same revision, same place), Run now of j1 backs up to it; Save on its page (name 'Lab SFTP saved') wrote revision $((rev + 1)) without the key, the host, port, user and path as before; Overview and Destinations draw the tabs Overview, Destinations, Jobs, Recovery, Settings, Log"

    say "upgrade 5. one elapse of the jobs timer (every minute: the lab's drop-in)"
    fast_timer on
    before=$(snaps_of j1)
    mark=$(log_mark)
    e=$(unit_time relical-jobs.timer NextElapseUSecRealtime)
    r=$(pass_ran_after "$e" 300)
    [ "$(log_since "$mark" | log_starts j1)" = 0 ] && [ "$(snaps_of j1)" = "$before" ] || fail "the pass after the upgrade started j1, whose Runs are null"
    fast_timer off
    ok "relical-jobs.service ran a pass at the elapse at $(at_local "$e" '%H:%M') (ended $(at_local "$r" '%H:%M:%S')) and did not start j1: no start line, no new copy (the lab's drop-in, removed again, the units byte for byte as before it)"

    lab_step_end
    if [ "${KEEP:-0}" != 1 ]; then lab_remove; fi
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

    for n in $(seq 1 "$SLICE"); do
        say "fresh 4.$n. slice $n"
        "slice_$n"
    done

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

# Every slice up to SLICE has its checks (slice_<n>, defined above).
for n in $(seq 1 "$SLICE"); do
    declare -F "slice_$n" >/dev/null || fail "v2-lab.sh has no checks for slice $n (slice_$n)"
done
for part in $PARTS; do "$part"; done

say "summary"
screen_flush
echo "Relical screens and forms opened: $(wc -l < "$WORK/screens.txt"); lines they added to panel.log: $(awk -F'\t' '{s += $1} END {print s + 0}' "$WORK/screens.txt"), none of them an ERR line other than a message the page showed or an expected refusal"
echo "Relical screens checked on their HTML (doubled ids; on the form pages, scripts after the form; on the job's page, Run now): $(wc -l < "$WORK/screens-checked.txt" 2>/dev/null || echo 0)"
lab_times
printf '\nPASS\n'
