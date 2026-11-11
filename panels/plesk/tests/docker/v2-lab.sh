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
#               installed over this one, and check the same again;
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
for tool in docker curl openssl jq unzip zip; do command -v "$tool" >/dev/null || fail "$tool is not installed"; done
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
# upgrade_check <package> <version> <release> <what>: after installing
# <package> over the server: the stamps, the kept files, the timers, the
# copies made before, the first page, a backup, and a file restored from
# the first copy.
upgrade_check() {
    local zip=$1 v=$2 rel=$3 what=$4 l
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
    [ "$(px 'systemctl show relical-backup.timer -p TimersCalendar')" = "$TIMER030" ] || fail "$what changed the 0.3.0 backup timer"
    for u in files db mail; do
        listed "$u" > "$WORK/listed-$u-$rel.txt"
    done
    grep -q "^$FILES1" "$WORK/listed-files-$rel.txt" && grep -q "^$DB1" "$WORK/listed-db-$rel.txt" && grep -q "^$MAIL1" "$WORK/listed-mail-$rel.txt" \
        || fail "$what: a backup made by 0.3.0 is no longer listed"
    login admin admin
    l=$(get admin /modules/relical/index.php "$WORK/first-$rel.html")
    [ "$l" = 200 ] || fail "$what: the extension's first page answered $l"
    px 'plesk bin extension --exec relical cli.php backup --all' > "$WORK/backup-$rel.json" || { cat "$WORK/backup-$rel.json"; fail "$what: backup --all"; }
    if grep -q '"ok": false' "$WORK/backup-$rel.json"; then cat "$WORK/backup-$rel.json"; fail "$what: a unit failed"; fi
    grep -q '"unit": "files"' "$WORK/backup-$rel.json" || fail "$what: backup --all backed up no files"
    px 'rm -f /var/www/vhosts/example.test/httpdocs/relical-test.txt; rm -rf /var/www/vhosts/example.test/restored-*'
    asPanel "restore-run.php $(newId) --admin restore --subscription example.test --unit files --snapshot $FILES1 --path httpdocs/relical-test.txt" > "$WORK/restore-$rel.json" \
        || fail "$what: restoring a file from $FILES1: $(cat "$WORK/restore-$rel.json")"
    [ "$(px "cat /var/www/vhosts/example.test/restored-*-$FILES1/httpdocs/relical-test.txt")" = 'relical docker test file' ] \
        || fail "$what: the file restored from $FILES1 differs"
    px 'cp /var/www/vhosts/example.test/restored-*/httpdocs/relical-test.txt /var/www/vhosts/example.test/httpdocs/ && chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt && rm -rf /var/www/vhosts/example.test/restored-*'
    ok "$what: Plesk records $v release $rel on the same extension (id $MODULE_ID), configuration, mirror, host key and keys unchanged, timers as before, $FILES1, $DB1 and $MAIL1 still listed, first page 200, a backup runs, a file restores from $FILES1"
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
    TIMER030=$(px 'systemctl show relical-backup.timer -p TimersCalendar')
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

# facts: the trial licence and Plesk's tabs, printed for TEST-PLAN.md.
# fact_try <what> <allowed|refused> <command>: runs the command in the
# Plesk container, prints what Plesk did, and fails when that is not the
# outcome TEST-PLAN.md records.
fact_try() {
    local out got
    if out=$(px "$3" 2>&1); then got=allowed; else got=refused; fi
    printf 'fact: %s is %s%s\n' "$1" "$got" "$([ "$got" = refused ] && printf ': %s' "$(tr '\n' ' ' <<<"$out")")"
    [ "$got" = "$2" ] || fail "$1 is $got, but TEST-PLAN.md records it as $2: the lab fact needs a new look"
}

facts() {
    local ip p
    say "fresh facts. the trial licence"
    px 'plesk bin keyinfo --list' > "$WORK/keyinfo.txt" 2>&1 || true
    grep -E '^lim_(cl|dom|domain_aliases|subdom|resellers|date):' "$WORK/keyinfo.txt" | sed 's/^/  /' || true
    ip=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    fact_try "a second subscription" refused "plesk bin subscription --create second.example.test -owner admin -service-plan 'Default Domain' -ip $ip -login seconduser -passwd 'Sec0nd-Pass-x1'"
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
echo "Relical screens and forms opened: $(wc -l < "$WORK/screens.txt"); lines they added to panel.log: $(awk -F'\t' '{s += $1} END {print s + 0}' "$WORK/screens.txt"), none of them an ERR line other than a message the page showed or an expected refusal"
lab_times
printf '\nPASS\n'
