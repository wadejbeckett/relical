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
#   NAME=<prefix>  the lab's name (default relical-v2-<SLICE>); containers
#                  and the network are <prefix>-reg-* in the regression
#                  part and <prefix>-* in the fresh part, all labelled
#                  relical.lab=<prefix>. Must match
#                  relical-v2-[a-z0-9-]+, so it never meets run.sh's
#                  relical-plesk and relical-sftp, and must not end in
#                  -reg (that would name another lab's regression set).
#                  A part whose names are already taken (a lab of that
#                  name still there, held for the owner or still running)
#                  stops before it makes or removes anything; the run
#                  removes only the containers and network it made.
#   PARTS=<list>   which parts run, "regression fresh" by default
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
PARTS=${PARTS:-regression fresh}
for part in $PARTS; do
    case $part in regression | fresh) ;; *) fail "PARTS: unknown part '$part' (regression, fresh)" ;; esac
done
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
export -n ZIP BASE_ZIP

PKG_VERSION=$(pkg_stamp "$ZIP" version)
PKG_RELEASE=$(pkg_stamp "$ZIP" release)
[[ $PKG_VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && $PKG_RELEASE =~ ^[0-9]+$ ]] || fail "$ZIP's meta.xml names no version and release ('$PKG_VERSION', '$PKG_RELEASE')"
if [[ " $PARTS " == *' regression '* ]]; then
    BASE_VERSION=$(pkg_stamp "$BASE_ZIP" version)
    BASE_RELEASE=$(pkg_stamp "$BASE_ZIP" release)
    [ "$BASE_VERSION" = 0.3.0 ] || fail "BASE_ZIP is version '$BASE_VERSION', not 0.3.0"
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

# upgrade_check <package> <version> <release> <what>: after installing
# <package> over the server: the stamps, the kept files, the timers' unit
# files and calendars, the copies made before, the first page, the 0.3.0
# settings page with the backup made before the upgrade, a backup, and a
# file restored from the first copy.
upgrade_check() {
    local zip=$1 v=$2 rel=$3 what=$4 l shown
    shown=$(shown_last030 example.test)
    lab_install "$zip"
    # The control interface names the version the code carries
    # (ApiOps::EXTENSION_VERSION), which is the package's own stamp.
    api "info-$rel" admin info
    jt "$WORK/api-info-$rel.json" '.ok and .extension_version == "'"$PKG_VERSION-$PKG_RELEASE"'"' || fail "$what: the control interface does not answer $PKG_VERSION-$PKG_RELEASE: $(cat "$WORK/api-info-$rel-response.xml")"
    px '/usr/local/lib/relical/relical version' | grep -qF "\"version\": \"$v\"" || fail "$what: the core was not replaced: $(px '/usr/local/lib/relical/relical version')"
    # In place: Plesk keeps the extension's row (its id) and stamps the
    # new version and release on it.
    [ "$(module_record)" = "$(printf '%s\t%s\t%s' "$MODULE_ID" "$v" "$rel")" ] \
        || fail "$what: Plesk's record of the extension is '$(module_record)', not id $MODULE_ID with $v release $rel"
    [ "$(kept030)" = "$KEPT030" ] || fail "$what changed the 0.3.0 configuration, the settings mirror, the host key or a key"
    px 'systemctl is-enabled relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer >/dev/null' || fail "$what: the 0.3.0 timers are not enabled"
    [ "$(units030)" = "$UNITS030" ] || fail "$what changed a unit file, a drop-in or a calendar of the 0.3.0 timers: $(diff <(echo "$UNITS030") <(units030))"
    ok "$what: the four 0.3.0 timers and their services (backup, check, archive, escrow) have the unit files byte for byte as before the upgrade, no drop-in, the same calendars"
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
    upgrade_check "$ZIP" "$PKG_VERSION" "$PKG_RELEASE" "the upgrade from 0.3.0"
    for n in $(seq 1 "$SLICE"); do
        if declare -F "regression_$n" >/dev/null; then
            say "regression 5.$n. slice $n"
            "regression_$n"
        fi
    done

    say "regression 6. the next release over this one, in place"
    raise_release "$ZIP" "$WORK/next.zip"
    upgrade_check "$WORK/next.zip" "$PKG_VERSION" "$((PKG_RELEASE + 1))" "$PKG_VERSION-$((PKG_RELEASE + 1)) over $PKG_VERSION-$PKG_RELEASE"
    ok "Plesk upgrades $PKG_VERSION-$PKG_RELEASE to $PKG_VERSION-$((PKG_RELEASE + 1)) in place"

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
# The SFTP user's folder in the SFTP containers: every destination's path
# is "relical", so a subscription's repository is $SREPO/<subscription>.
SREPO=/home/u000000-sub1/relical
W=/var/www/vhosts/example.test
SQL='mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)"'
DUMP='mysqldump -uadmin -p"$(cat /etc/psa/.psa.shadow)" --skip-comments --skip-dump-date'

# sftp_other <alias>: a second SFTP container on the set's network, another
# host (<alias>) with its own host key, user and port as the first. Named
# <set>-sftp2 and removed with the set.
sftp_other() {
    local id name=${P%-plesk}-sftp2
    if docker container inspect "$name" >/dev/null 2>&1; then fail "already there: $name"; fi
    id=$(docker create --name "$name" --label "relical.lab=$LAB" --network "$NET" --network-alias "$1" \
        "$LAB_SFTP_IMAGE" 'u000000-sub1::1001:1001:relical')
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

# add_destination <sftp container> <host> <name>: adds an SFTP destination
# over HTTP as the Add destination page does: Check host key (op=scan),
# Test connection of the values as typed (op=test), then Save, which tests
# again and stores the record with the checked key. Sets DEST_ID. The
# session is the cookie jar "admin".
add_destination() {
    local box=$1 host=$2 name=$3 fp out
    sftp_authorize "$box"
    [ "$(get admin "$M/index/destination-add" "$WORK/dest-add.html")" = 200 ] || fail "Add destination answered no 200"
    grep -qF "$(px 'cut -d" " -f2 /etc/relical/ssh/id_ed25519.pub')" "$WORK/dest-add.html" || fail "Add destination does not show this server's public key"
    post admin "$M/index/destination-check" "$WORK/dest-add.html" "op=scan&host=$host&port=2222" > "$WORK/dest-scan.json"
    fp=$(jq -r 'select(.ok) | .fingerprint' "$WORK/dest-scan.json")
    [ -n "$fp" ] && [ "$fp" = "$(host_fp "$box")" ] || fail "Check host key of $host: $(cat "$WORK/dest-scan.json"), not $(host_fp "$box")"
    postForm admin "$M/index/destination-check" "$WORK/dest-add.html" op=test "host=$host" port=2222 user=u000000-sub1 path=relical "fingerprint=$fp" > "$WORK/dest-test.json"
    jt "$WORK/dest-test.json" '.ok == true' || fail "Test connection of $host as typed: $(cat "$WORK/dest-test.json")"
    out=$(postForm admin "$M/index/destination-add" "$WORK/dest-add.html" "dest_name=$name" dest_preset=none "dest_host=$host" dest_port=2222 \
        dest_user=u000000-sub1 dest_path=relical "dest_fingerprint=$fp")
    grep -q '"redirect":"\\/modules\\/relical\\/index.php\\/index\\/destinations"' <<<"$out" || fail "Save on Add destination did not store $host: $(head -c 600 <<<"$out")"
    DEST_ID=$(px "grep -l '\"host\": *\"$host\"' /etc/relical/destinations/d*.json" | head -n 1 | sed 's#.*/\(d[0-9]*\)\.json#\1#')
    [[ $DEST_ID =~ ^d[1-9][0-9]*$ ]] || fail "no destination record holds $host: $(px 'ls -l /etc/relical/destinations')"
    [ "$(px "stat -c %a:%U /etc/relical/destinations/$DEST_ID.json /etc/relical/ssh/known_hosts.$DEST_ID" | sort -u)" = 600:root ] || fail "the record or its known_hosts file is not 0600 root"
    px "ssh-keygen -lf /etc/relical/ssh/known_hosts.$DEST_ID" | grep -qF "$fp" || fail "known_hosts.$DEST_ID does not pin $fp"
    [ "$(get admin "$M/index/destinations" "$WORK/dests.html")" = 200 ] && grep -qF "$name" "$WORK/dests.html" || fail "the Destinations tab does not list $name"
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
# far_runs: sets RUNS_POST to Add job's Runs fields as a browser posts
# them (every field of the row, the chosen form's own among them) and
# RUNS_WEEKDAY to their day: weekly, three days after the container's
# today, at 01:00, so the jobs timer never starts the job while these
# checks press Run now and count its copies.
far_runs() {
    RUNS_WEEKDAY=$(px 'date -d "+3 days" +%A' | tr '[:upper:]' '[:lower:]')
    [[ $RUNS_WEEKDAY =~ ^(mon|tues|wednes|thurs|fri|satur|sun)day$ ]] || fail "the container's day in three days: '$RUNS_WEEKDAY'"
    RUNS_POST=(job_runs_every=weekly job_runs_hours=2 job_runs_minute=0 "job_runs_weekday=$RUNS_WEEKDAY" job_runs_month_day=1 job_runs_at=01:00)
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
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add-reg.html" 'job_name=Website backup' 'job_sources[]=files' 'job_sources[]=db' job_leave_out_logs=1 \
        "job_destination=$D030" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=14 job_keep_weekly=8 job_keep_monthly=12 job_keep_last=0)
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
    grep -qF 'Relical is installed. Add a destination, then a job.' "$WORK/overview-hold.html" || fail "Overview does not say Relical is installed"
    sftp_authorize "$SFTP"
    HOLD_NOTE=$(printf '%s\n' \
        "Nothing is set up yet. For Add destination: Host sftp.example.test, Port 2222, User u000000-sub1, Path relical" \
        "(Preset None); this server's key is already in that user's authorized_keys.")
    ok "fresh install with nothing set up: Overview says Relical is installed; the server's key is authorized at sftp.example.test"
}

slice_1() {
    if [ "${HOLD:-0}" = 1 ]; then slice_1_hold; return; fi
    local out t before after jobsA plainB snap0 f B id rf rd
    login admin admin

    say "slice 1.1 nothing set up"
    px 'test ! -e /etc/relical/config.json' || fail "a fresh install with nothing saved wrote config.json"
    [ "$(get admin "$M" "$WORK/overview-0.html")" = 200 ] || fail "Overview"
    grep -qF 'Relical is installed. Add a destination, then a job.' "$WORK/overview-0.html" || fail "Overview does not say Relical is installed"
    grep -q 'href="/modules/relical/index.php/index/destination-add"' "$WORK/overview-0.html" && grep -q 'href="/modules/relical/index.php/jobs/add"' "$WORK/overview-0.html" \
        || fail "Overview's two steps do not link Add destination and Add job"
    grep -q 'href="/modules/relical/index.php/index/settings"' "$WORK/overview-0.html" || fail "Overview does not link the 0.3.0 settings page"
    ok "no config.json; Overview says 'Relical is installed. Add a destination, then a job.' with both steps and the link to index/settings"

    say "slice 1.2 a destination, added and tested over HTTP"
    add_destination "$SFTP" sftp.example.test 'Lab SFTP'
    [ "$DEST_ID" = d1 ] || fail "the first destination is $DEST_ID, not d1"
    px 'cat /etc/relical/config.json' > "$WORK/config-d1.json"
    jt "$WORK/config-d1.json" '.default_destination == "d1" and (.destinations | keys) == ["d1"] and (has("jobs") | not) and (.destinations.d1.repository == "sftp:u000000-sub1@sftp.example.test:relical/{subscription}")' \
        || fail "config.json after the first destination: $(jq -c '{default_destination, destinations, jobs}' "$WORK/config-d1.json")"
    px 'test ! -e /etc/relical/ssh/known_hosts' || fail "a destination record wrote the 0.3.0 known_hosts"
    ok "Lab SFTP saved as d1 (host key checked, test passed, its own known_hosts.d1); config.json written with d1 as the only and default destination, no jobs, no 0.3.0 known_hosts"

    say "slice 1.3 the job, added over HTTP"
    [ "$(get admin "$M/jobs/index" "$WORK/jobs-0.html")" = 200 ] || fail "the Jobs tab"
    grep -qF 'No jobs yet.' "$WORK/jobs-0.html" || fail "the Jobs tab with no job"
    [ "$(get admin "$M/jobs/add" "$WORK/job-add.html")" = 200 ] || fail "Add job"
    grep -qF 'Incremental. The first run copies everything; each later run stores only what changed. Every copy restores on its own, as a full copy would.' "$WORK/job-add.html" \
        && grep -qF 'A run stores what it finds. Something added and deleted again between two runs is not stored.' "$WORK/job-add.html" \
        && grep -qF 'The whole server' "$WORK/job-add.html" || fail "Add job lacks the Backup type, Runs or Covers line"
    far_runs
    out=$(postForm admin "$M/jobs/add" "$WORK/job-add.html" 'job_name=Website backup' 'job_sources[]=files' 'job_sources[]=db' job_leave_out_logs=1 \
        "job_destination=d1" "${RUNS_POST[@]}" job_keep_mode=table job_keep_hourly=0 job_keep_daily=0 job_keep_weekly=0 job_keep_monthly=0 job_keep_last=1)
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
    ok "Website backup saved as j1 (files and databases to d1, weekly on $RUNS_WEEKDAY at 01:00, Keep table Last 1, the rest 0); the inventory gives example.test features [] and jobs j1, the server features []; Add job still opens its form with a job saved"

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
    grep -qF '1 OK · 0 failed' "$WORK/overview-1.html" || fail "Overview's Jobs tile does not read '1 OK · 0 failed'"
    grep -q "href=\"/modules/relical/index.php/restore/index?dom_id=$DOM\"" "$WORK/overview-1.html" || fail "Overview's Subscriptions table has no Restore link for example.test"
    # Every form page has been opened by now: each must have been checked.
    screen_require "${!SCREEN_BOX[@]}"
    ok "three Run nows each backed up files and example_wp tagged job:j1 and relical-job and thinned the job to its newest copy of each (Keep Last 1); the repository holds just those two; Jobs list, job page and Overview ('1 OK · 0 failed', Restore link) show the run as OK"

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
    grep -qF 'These are the copies of the job <strong>Website backup</strong>' "$WORK/r-idx-j1.html" || fail "the restore points page does not name the job"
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

fresh() {
    lab_names "$NAME"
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
