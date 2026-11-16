#!/usr/bin/env bash
#
# Docker Plesk test for the Relical extension (plan Task 10; phase 3 task
# I4, plan 9.4).
#
# Starts the official plesk/plesk image and an atmoz/sftp container that
# stands in for the Storage Box (user u000000-sub1, port 2222), installs
# dist/relical-<version>.zip, sets the destination through the settings
# form, pins the host key, backs up mail, files, a database and the Plesk
# configuration, deletes the data, restores it the way the customer screens
# do, and checks the HTTP side with admin and customer sessions made with
# `plesk login`. Then the email archive (Dovecot 2.4.5): the upgrade from
# release 0.2.2, archiving through the plan item and "Archive now", copies
# and restores, removal, the customer's archive screens, suspension, a
# second mail domain, the control interface through agent.php, the hold
# after an end, escrow, a rename, SSH sessions and inventory time; then a
# subscription without web hosting (also archive-only), install edge cases
# and the rollback to 0.2.2. Every Relical screen and form is checked for
# new ERR lines in panel.log, and every inventory run for any new line.
# Everything uses example.test names; nothing leaves the workstation
# except the image's own apt request for openssh-client (the image ships
# without ssh, sftp and ssh-keygen).
#
# Usage (the default container names are shared by every checkout, so the
# run takes the lock):
#   make plesk-ext && flock /tmp/relical-docker-plesk.lock panels/plesk/tests/docker/run.sh
#
# Needs docker, curl, openssl and jq on the workstation, and release
# 0.2.2's package (TEST-PLAN.md, section "0.3.0: email archiving in the
# Docker Plesk test", says how to build it).
#
# Environment:
#   ZIP=<path>      the package to install (default dist/relical-0.3.0.zip)
#   OLD_ZIP=<path>  release 0.2.2's package, for the upgrade and the
#                   rollback (default dist/relical-0.2.2.zip; not needed
#                   when STOP_AFTER stops the run before step 9)
#   KEEP=1          leave the containers running afterwards (removed otherwise)
#   NAME=<prefix>   containers and network named <prefix>-plesk,
#                   <prefix>-sftp and <prefix>-net instead of the shared
#                   names (no lock needed then)
#   STOP_AFTER=<n>  stop after step n, keeping the containers
#
# No port is published: the panel is reached at the container's address on
# its network. Re-running is safe: containers and the network from an
# earlier run are removed first. Exit 0 means every check passed; the
# first failed check stops the run with "FAIL: ...".
#
# systemd: the image boots /sbin/init. On a cgroup v2 host its documented
# command (-v /sys/fs/cgroup:/sys/fs/cgroup:ro) exits at once, so the
# container gets the host's cgroup namespace and a writable
# /sys/fs/cgroup (systemd then manages only its own docker-<id>.scope).
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
ZIP=${ZIP:-$ROOT/dist/relical-0.3.0.zip}
OLD_ZIP=${OLD_ZIP:-$ROOT/dist/relical-0.2.2.zip}
# The administrator's password, set in step 2 for the control interface.
ADMIN_PASS='Adm1n-Pass-x7'
# The fixed names are shared by every checkout, so the run is started under
# flock (see Usage); NAME=<prefix> gives a run names of its own.
if [ -n "${NAME:-}" ]; then
    NET=$NAME-net P=$NAME-plesk SFTP=$NAME-sftp
else
    NET=relical-test P=relical-plesk SFTP=relical-sftp
fi
WORK=$(mktemp -d)
COOKIES="$WORK/cookies"
mkdir -p "$COOKIES"

cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        docker rm -f "$P" "$SFTP" >/dev/null 2>&1 || true
        docker network rm "$NET" >/dev/null 2>&1 || true
    else
        echo "KEEP=1: containers $P and $SFTP are still running (admin login: docker exec $P plesk login admin)"
    fi
    rm -rf "$WORK"
    exit $code
}
trap cleanup EXIT

say() {
    # STOP_AFTER=<n> ends the run (exit 0, containers kept) before step n+1.
    local n=${1%%.*}
    if [ -n "${STOP_AFTER:-}" ] && [[ $n =~ ^[0-9]+$ ]] && [ "$n" -gt "$STOP_AFTER" ]; then
        KEEP=1
        printf '\nSTOP_AFTER=%s: stopped before step %s\n' "$STOP_AFTER" "$1"
        exit 0
    fi
    printf '\n== %s\n' "$*"
}
ok() {
    if [ -s "$WORK/panel-err.txt" ]; then cat "$WORK/panel-err.txt" >&2; fail "a Relical screen added an ERR line to panel.log"; fi
    printf 'ok   %s\n' "$*"
}
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
# px runs a bash snippet as root in the Plesk container.
px() { docker exec "$P" bash -c "$1"; }
# The root entry point as the panel user runs it (Plesk's mod_wrapper link).
RR=/opt/psa/admin/bin/modules/relical/relical-root
# The core as root runs it, with the server's configuration.
R='/usr/local/lib/relical/relical -config /etc/relical/config.json'
asPanel() { docker exec "$P" su -s /bin/sh psaadm -c "$RR $*"; }
newId() { printf '%s-%s' "$(date -u +%Y%m%d%H%M%S)" "$(openssl rand -hex 12)"; }
# enc <text>: a value as the screens send it through mod_wrapper, which
# refuses arguments that are not printable ASCII (RootArgs::encode).
enc() { printf -- '-b64:%s' "$(printf '%s' "$1" | base64 -w0 | tr '+/' '-_' | tr -d '=')"; }
# restored <mailbox> <target>: the folders below a restore's target, with
# their message counts, one "<name><TAB><count>" per line, sorted.
restored() { px "doveadm -f tab mailbox status -u $1 messages -- '$2.*' | tail -n +2 | LC_ALL=C sort"; }
# want <target> <name> <count> ...: the lines restored() must print.
want() { local t=$1; shift; while [ $# -gt 0 ]; do printf '%s.%s\t%s\n' "$t" "$1" "$2"; shift 2; done | LC_ALL=C sort; }

[ -f "$ZIP" ] || fail "$ZIP is missing; run make plesk-ext first"
# Release 0.2.2's package is needed from step 9 on; a run that stops
# before it (STOP_AFTER below 9, as the Relical for WHMCS Docker test sets
# the panel up) does without it.
if ! [[ ${STOP_AFTER:-} =~ ^[0-9]+$ ]] || [ "$STOP_AFTER" -ge 9 ]; then
    [ -f "$OLD_ZIP" ] || fail "$OLD_ZIP is missing: build release 0.2.2's package (TEST-PLAN, 0.3.0 final run)"
fi
command -v jq >/dev/null || fail "jq is not installed"
command -v unzip >/dev/null || fail "unzip is not installed"
# The version and release of the package under test, from its own
# meta.xml: step 9 checks that the upgrade installed these stamps, so the
# run holds for the 0.3.0 package and for every later one.
PKG_META=$(unzip -p "$ZIP" meta.xml) || fail "$ZIP has no meta.xml"
PKG_VERSION=$(sed -n 's#.*<version>\([^<]*\)</version>.*#\1#p' <<<"$PKG_META" | head -n 1)
PKG_RELEASE=$(sed -n 's#.*<release>\([^<]*\)</release>.*#\1#p' <<<"$PKG_META" | head -n 1)
[[ $PKG_VERSION =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && $PKG_RELEASE =~ ^[0-9]+$ ]] || fail "$ZIP's meta.xml names no version and release ('$PKG_VERSION', '$PKG_RELEASE')"

plog_lines() { px 'if [ -f /var/log/plesk/panel.log ]; then wc -l < /var/log/plesk/panel.log; else echo 0; fi'; }
# plog_same <lines before> <what>: <what> added no line to panel.log (an
# inventory run from the command line, finding P1 of the 0.2.1 pilot).
plog_same() {
    local n
    n=$(plog_lines)
    [ "$n" = "$1" ] || fail "$2 added $((n - $1)) lines to panel.log: $(px "tail -n +$(($1 + 1)) /var/log/plesk/panel.log")"
}
# plog_screen <lines before> <what>: records how many lines <what> (a
# Relical screen or form, opened by get, post or postForm) added to
# panel.log in $WORK/screens.txt, and any ERR line among them, whatever it
# says, in $WORK/panel-err.txt; the next ok() fails on it (get runs in a
# command substitution, where fail would end only that subshell).
# Plesk logs every error message a page shows as an ERR line of the
# panel, and the extension's refusal of a request the test expects to be
# refused (REFUSAL=1 get ...) as "Permission denied". Such a line is
# allowed only when its message is shown, word for word (or HTML-escaped),
# on the page the request got, or is that refusal. Any other ERR line, a
# failing hook of another extension (P1) among them, fails the run.
plog_screen() { # plog_screen <lines before> <what> [<page>]
    local n line msg esc
    n=$(plog_lines)
    printf '%s\t%s\n' "$((n - $1))" "$2" >> "$WORK/screens.txt"
    [ "$n" -gt "$1" ] || return 0
    px "tail -n +$(($1 + 1)) /var/log/plesk/panel.log" | grep ' ERR ' | while IFS= read -r line; do
        if [[ $line =~ \ ERR\ \[panel(\.ui)?\]\ (.*)$ ]]; then
            msg=${BASH_REMATCH[2]}
            if [ "${REFUSAL:-0}" = 1 ]; then
                case $msg in 'pm_Exception: Permission denied' | 'Permission denied' | 'Permission denied.') continue ;; esac
            fi
            esc=$(printf '%s' "$msg" | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g; s/"/\&quot;/g; s/'"'"'/\&#039;/g')
            if [ -n "${3:-}" ] && [ -f "$3" ] && { grep -qF -- "$msg" "$3" || grep -qF -- "$esc" "$3"; }; then continue; fi
        fi
        printf '%s: %s\n' "$2" "$line"
    done >> "$WORK/panel-err.txt"
}

# api <name> <auth> <operation> [<field>=<value>]...: one call of the
# control interface through Plesk's agent.php, made inside the container
# (as a billing system on the server's address would). Request and
# response are kept as $WORK/api-<name>-request.xml and -response.xml and
# the answer's JSON (the text of <json>) as $WORK/api-<name>.json, empty
# when the response has none. auth: admin (login and password), cust
# (the customer's login and password) or key (the secret key $API_KEY).
api() {
    local name=$1 auth=$2 op=$3 h1 h2 f body=
    shift 3
    for f in "$@"; do body+="<${f%%=*}>${f#*=}</${f%%=*}>"; done
    case $auth in
        admin) h1="HTTP_AUTH_LOGIN: admin" h2="HTTP_AUTH_PASSWD: $ADMIN_PASS" ;;
        cust) h1="HTTP_AUTH_LOGIN: cust1" h2="HTTP_AUTH_PASSWD: Cust1-Pass-x9" ;;
        key) h1="KEY: $API_KEY" h2="X-Relical-Test: 1" ;;
        *) fail "api: unknown auth $auth" ;;
    esac
    printf '<packet><extension><call><relical><%s>%s</%s></relical></call></extension></packet>' "$op" "$body" "$op" > "$WORK/api-$name-request.xml"
    docker exec -i -e H1="$h1" -e H2="$h2" "$P" sh -c 'curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" --data-binary @- https://127.0.0.1:8443/enterprise/control/agent.php' \
        < "$WORK/api-$name-request.xml" > "$WORK/api-$name-response.xml"
    docker exec -i "$P" /opt/psa/admin/bin/php -r '$d = new DOMDocument(); if (@$d->loadXML(stream_get_contents(STDIN))) { $n = $d->getElementsByTagName("json"); if ($n->length === 1) { echo $n->item(0)->textContent; } }' \
        < "$WORK/api-$name-response.xml" > "$WORK/api-$name.json"
}
# rpcfix <name> <fixture>: sends the recorded API-RPC request
# tests/fixtures/contract/api/plesk-xml/<fixture>-request.xml through
# agent.php as the administrator, keeps the answer as
# $WORK/rpc-<name>.xml, and fails unless it equals
# <fixture>-response.xml byte for byte. The recorded requests name the
# test subscription by id 1.
rpcfix() {
    local fx=$ROOT/panels/plesk/tests/fixtures/contract/api/plesk-xml/$2
    [ "$DOM" = 1 ] || fail "$2: the recorded request names the webspace id 1, example.test is $DOM"
    docker exec -i -e H1="HTTP_AUTH_LOGIN: admin" -e H2="HTTP_AUTH_PASSWD: $ADMIN_PASS" "$P" sh -c 'curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" --data-binary @- https://127.0.0.1:8443/enterprise/control/agent.php' \
        < "$fx-request.xml" > "$WORK/rpc-$1.xml"
    diff "$fx-response.xml" "$WORK/rpc-$1.xml" || fail "$1: Plesk's answer to $2-request.xml differs from the recorded response"
}
# jt <file> <jq filter>: the filter holds for the JSON file.
jt() { jq -e "$2" "$1" >/dev/null 2>&1; }

# ---------------------------------------------------------------------------
say "1. containers"
docker rm -f "$P" "$SFTP" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
docker network create "$NET" >/dev/null
docker run -d --name "$P" --network "$NET" --hostname plesk.example.test \
    --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:rw,exec,size=2g \
    --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
    plesk/plesk:latest >/dev/null
cat > "$WORK/port.sh" <<'EOS'
#!/bin/sh
sed -i 's/^#\{0,1\}Port .*/Port 2222/' /etc/ssh/sshd_config
grep -q '^Port 2222' /etc/ssh/sshd_config || echo 'Port 2222' >> /etc/ssh/sshd_config
EOS
chmod 755 "$WORK/port.sh"
docker run -d --name "$SFTP" --network "$NET" --network-alias sftp.example.test \
    -v "$WORK/port.sh:/etc/sftp.d/port.sh:ro" atmoz/sftp:alpine 'u000000-sub1::1001:1001:relical' >/dev/null
ok "started $P and $SFTP"

say "2. Plesk and test data"
# No port is published: the panel is reached at the container's address on
# its network.
PIP=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$P")
[ -n "$PIP" ] || fail "the Plesk container has no address on $NET"
BASE=https://$PIP:8443
timeout 900 bash -c "until [ \"\$(curl -s -o /dev/null -w '%{http_code}' http://$PIP:8880/login_up.php)\" = 200 ]; do sleep 5; done" \
    || fail "Plesk did not answer on 8880 within 15 minutes"
timeout 300 bash -c "until docker exec $P plesk bin subscription --list >/dev/null 2>&1; do sleep 5; done" || fail "plesk bin is not ready"
[ "$(px 'systemctl is-system-running' || true)" != offline ] || fail "systemd is not running in the container"
ok "Plesk $(px 'plesk version | sed -n "s/^ *Product version: //p"'), systemd $(px 'systemctl is-system-running' || true)"
px 'command -v ssh-keygen >/dev/null || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq openssh-client >/dev/null; }' \
    || fail "could not install openssh-client in the Plesk container"
IP=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
px "plesk bin subscription --create example.test -owner admin -service-plan 'Default Domain' -ip $IP -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null"
# A chroot shell puts dev/null, dev/random and dev/urandom in the webspace.
px "plesk bin subscription --update example.test -shell /opt/psa/bin/chrootsh >/dev/null"
px "plesk bin subdomain --create sub -domain example.test >/dev/null"
px "plesk bin domalias --create alias.test -domain example.test >/dev/null"
px "plesk bin mail --create alice@example.test -passwd 'Al1ce-Pass-x' -mailbox true >/dev/null"
px "plesk bin database --create example_wp -domain example.test -type mysql >/dev/null"
px "plesk bin customer --create cust1 -name 'Customer One' -passwd 'Cust1-Pass-x9' -email cust1@example.test >/dev/null"
px 'M=/var/qmail/mailnames/example.test/alice/Maildir; t=$(mktemp)
    printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: relical test message\r\nMessage-ID: <relical-test-1@example.test>\r\n\r\nHello from the Relical Docker test.\r\n" > $t
    f="$M/cur/1761700000.M1P1.plesk.example.test,S=$(stat -c %s $t):2,S"; mv $t "$f"; chown popuser:popuser "$f"; chmod 600 "$f"'
# alice's folders are made by Dovecot itself, as a mail client makes them:
# names that are not ASCII (one nested), with "&", with a space, and a
# literal name that happens to be valid modified UTF-7. Each holds its own
# number of messages, so restores can be checked by exact name and count.
# Plesk's Dovecot 2.4 has mailbox_list_utf8 = yes: the directories are UTF-8.
docker exec -i "$P" bash -s <<'EOS' || fail "could not make alice's folders through Dovecot"
set -eu
while IFS='|' read -r f n; do
    doveadm mailbox create -u alice@example.test -- "$f"
    for i in $(seq "$n"); do
        printf 'From: bob@example.test\r\nTo: alice@example.test\r\nSubject: %s %s\r\n\r\nA message in a folder.\r\n' "$f" "$i" | doveadm save -u alice@example.test -m "$f"
    done
done <<'LIST'
INBOX.Träger|4
INBOX.Projekte.Übersicht|5
INBOX.R&D|2
INBOX.Plain Folder|3
INBOX.Tr&AOQ-ger|6
INBOX.日本語|3
LIST
EOS
[ "$(px 'doveadm config -h mailbox_list_utf8')" = yes ] || fail "Plesk's Dovecot does not report mailbox_list_utf8 = yes"
px 'test -d "/var/qmail/mailnames/example.test/alice/Maildir/.Träger" && test -d "/var/qmail/mailnames/example.test/alice/Maildir/.Tr&AOQ-ger"' \
    || fail "alice's folders are not stored with UTF-8 directory names"
px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" example_wp -e "CREATE TABLE posts (id INT PRIMARY KEY, title VARCHAR(100)); INSERT INTO posts VALUES (1, \"hello relical\")"'
px 'echo "relical docker test file" > /var/www/vhosts/example.test/httpdocs/relical-test.txt; chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt'
px 'd=/var/www/vhosts/example.test/httpdocs/Bücher; mkdir "$d" && echo "a file whose name is not ASCII" > "$d/Übersicht.txt" && chown -R exampleuser:psacln "$d"'
[ "$(px 'find /var/www/vhosts/example.test/dev -type c | wc -l')" -ge 1 ] || fail "the chroot webspace has no device nodes"
DOM=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
SUB=$(px "plesk db -Ne \"select id from domains where name='sub.example.test'\"")
[ "$(px "plesk db -Ne \"select webspace_id from domains where id=$DOM\"")" = 0 ] || fail "webspace_id of a main domain is not 0"
[ "$(px "plesk db -Ne \"select webspace_id from domains where id=$SUB\"")" = "$DOM" ] || fail "webspace_id of the subdomain is not its subscription"
px "PSA_PASSWORD='$ADMIN_PASS' plesk bin admin --set-admin-password -passwd '' >/dev/null"
# Finding P1: from the command line, a plan-items hook of another
# extension logs ERR lines to panel.log; WP Toolkit's does in this image
# (SSL It!, the other one the pilot saw, is not in the image, and adding it
# would need a download from Plesk's catalogue).
px 'plesk bin extension --list' | grep -q '^wp-toolkit ' || fail "WP Toolkit is not in the image, so the panel.log checks prove nothing"
ok "subscription example.test (id $DOM, chroot shell), subdomain (id $SUB), alias, mailbox with folders made by Dovecot (UTF-8 names), database, customer cust1; WP Toolkit installed"

# ---------------------------------------------------------------------------
say "3. install"
docker cp "$ZIP" "$P:/root/relical.zip"
px 'plesk bin extension -i /root/relical.zip' | tee "$WORK/install.txt"
px 'test -x /opt/psa/admin/sbin/modules/relical/relical-root && test -L /opt/psa/admin/bin/modules/relical/relical-root' \
    || fail "Plesk did not install sbin/relical-root and its mod_wrapper link"
# Plesk registers hook plan items on the first plan operation that names them.
for item in relical-mail relical-web; do
    px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:$item >/dev/null" \
        || fail "plan item $item cannot be added to a plan"
    px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -q "urn:ext:relical:plan-item-sdk:$item\$" \
        || fail "plan item $item is not on the plan"
done
ok "plan items urn:ext:relical:plan-item-sdk:relical-mail and relical-web"
px 'cd /opt/psa/admin/plib/modules/relical/bin && sed "s#  #  /usr/local/lib/relical/#" SHA256SUMS | sha256sum --quiet -c -' \
    || fail "installed binaries do not match the package's SHA256SUMS"
[ "$(px 'stat -c %a:%U /usr/local/lib/relical/relical /usr/local/lib/relical/restic | sort -u')" = 755:root ] || fail "binary modes"
[ "$(px 'stat -c %a /etc/relical /etc/relical/keys /etc/relical/ssh /var/lib/relical | sort -u')" = 700 ] || fail "directory modes"
[ "$(px 'stat -c %a:%U /etc/relical/keys/archive /etc/relical/subscriptions /etc/relical/domains /var/lib/relical/archive /var/lib/relical/archive/exempt /var/lib/relical/locks /var/lib/relical/panel | sort -u')" = 700:root ] || fail "the archive's directories are not 0700 root"
px 'test -z "$(ls -A /etc/relical/keys)" || test "$(ls -A /etc/relical/keys)" = archive' || fail "the install wrote into /etc/relical/keys"
px 'test ! -e /etc/relical/panel-settings.json && test ! -e /etc/relical/config.json.pre-0.3.0' || fail "a fresh install without settings wrote the settings mirror or a rollback copy"
[ "$(px 'stat -c %a:%U /etc/relical/mysql.cnf /etc/relical/ssh/id_ed25519')" = "$(printf '600:root\n600:root')" ] || fail "mysql.cnf or the SSH key is not 0600 root"
px 'test ! -e /etc/relical/config.json' || fail "config.json was written before the destination was saved"
px 'systemctl is-enabled relical-backup.timer relical-check.timer >/dev/null' || fail "timers are not enabled"
px 'grep -q "^Nice=19" /etc/systemd/system/relical-backup.service && grep -q "^IOSchedulingClass=idle" /etc/systemd/system/relical-check.service' || fail "services are not at idle priority"
px 'grep -q "^OnFailure=relical-notify@%n.service" /etc/systemd/system/relical-backup.service && grep -q "^OnFailure=relical-notify@%n.service" /etc/systemd/system/relical-check.service' || fail "services do not name relical-notify@ in OnFailure="
px 'grep -q "^ExecStart=/opt/psa/admin/sbin/modules/relical/relical-root notify.php %i$" "/etc/systemd/system/relical-notify@.service"' || fail "relical-notify@.service does not run notify.php through relical-root"
px 'systemd-analyze verify /etc/systemd/system/relical-backup.service /etc/systemd/system/relical-check.service "/etc/systemd/system/relical-notify@.service" 2>&1 | grep relical' && fail "systemd-analyze verify complains about a Relical unit"
ok "binaries match SHA256SUMS; /etc/relical, keys, ssh, the archive's directories, mysql.cnf modes; timers enabled; no config.json yet; OnFailure= and relical-notify@ in place"
# Plesk runs the hooks and `extension --exec` as psaadm; the scripts hand themselves to relical-root.
[ "$(px 'plesk bin extension --exec relical running.php')" = '{"running":false}' ] || fail "running.php through extension --exec"
ok "plesk bin extension --exec relical <script> reaches root"
# The panel user's environment must not reach PHP as root (whole-branch review finding 7).
# The ini sets error_log to a marker file. Plesk's PHP 8.4 reads a scanned
# ini but does not enforce disable_functions from it, so the checks use
# what it does honour: error_log, read back with ini_get(), and an error
# logged to the marker. (auto_append_file, the review's proof, does not run
# after exit(), which every root script calls.)
# The probe below calls trigger_error on purpose, and as root that warning
# lands in panel.log. Step 7 skips exactly the lines written while it ran.
PROBE_FROM=$(plog_lines)
px 'mkdir -p /tmp/relical-ini && printf "%s\n" "log_errors=1" "display_errors=0" "error_log=/tmp/relical-ini/marker" > /tmp/relical-ini/zz.ini && cp /tmp/relical-ini/zz.ini /tmp/relical-ini/php.ini && chmod -R a+rX /tmp/relical-ini && chmod 1777 /tmp/relical-ini'
OUT=$(docker exec "$P" su -s /bin/sh psaadm -c "PHP_INI_SCAN_DIR=/tmp/relical-ini PHPRC=/tmp/relical-ini $RR running.php" 2>&1 || true)
[ "$OUT" = '{"running":false}' ] || fail "running.php with the panel user's PHP_INI_SCAN_DIR: $OUT"
# A root script that reports what PHP read: running.php is swapped for a
# probe for these checks only (relical-root runs only its allowlisted names).
S=/opt/psa/admin/plib/modules/relical/scripts
px "cp -p $S/running.php /root/running.php.keep"
docker exec -i "$P" sh -c "cat > $S/running.php" <<'EOP'
<?php
echo json_encode(['error_log' => (string) ini_get('error_log'), 'scanned' => (string) php_ini_scanned_files(), 'loaded' => (string) php_ini_loaded_file()]), "\n";
trigger_error('relical ini probe', E_USER_WARNING);
EOP
# Positive control: plain PHP with PHP_INI_SCAN_DIR reads the ini and logs to the marker.
CTRL=$(px "PHP_INI_SCAN_DIR=/tmp/relical-ini /opt/psa/admin/bin/php $S/running.php 2>/dev/null" || true)
case $CTRL in *'"error_log":"\/tmp\/relical-ini\/marker"'*) ;; *) fail "the ini trick itself did not work (ini_get), so the check below proves nothing: $CTRL" ;; esac
px 'test -s /tmp/relical-ini/marker' || fail "the ini trick itself did not work (no error logged to the marker), so the check below proves nothing"
px 'rm -f /tmp/relical-ini/marker'
# The same probe as the panel user runs it through relical-root.
ROOTOUT=$(docker exec "$P" su -s /bin/sh psaadm -c "PHP_INI_SCAN_DIR=/tmp/relical-ini PHPRC=/tmp/relical-ini $RR running.php 2>/dev/null" || true)
px "mv /root/running.php.keep $S/running.php"
case $ROOTOUT in *'"error_log":'*) ;; *) fail "the probe did not run as root through relical-root: $ROOTOUT" ;; esac
case $ROOTOUT in *relical-ini*) fail "PHP_INI_SCAN_DIR or PHPRC from the panel user reached PHP as root through relical-root: $ROOTOUT" ;; esac
px 'test ! -e /tmp/relical-ini/marker' || fail "PHP_INI_SCAN_DIR from the panel user reached PHP as root: the root script logged to the marker"
[ "$(px 'plesk bin extension --exec relical running.php')" = '{"running":false}' ] || fail "running.php was not put back"
px 'rm -rf /tmp/relical-ini'
PROBE_TO=$(plog_lines)
ok "relical-root clears the environment: PHP_INI_SCAN_DIR and PHPRC do not reach PHP"

# ---------------------------------------------------------------------------
say "4. settings, host key, probe"
login() { # login <plesk user> <cookie name>
    local secret
    secret=$(px "plesk login $1" | head -n 1 | sed 's/.*secret=//')
    rm -f "$COOKIES/$2"
    curl -sk -c "$COOKIES/$2" -b "$COOKIES/$2" -o /dev/null "$BASE/login?secret=$secret"
}
get() { # get <cookie> <path> <out file>; prints the HTTP code
    local l
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -o "$3" -w '%{http_code}' "$BASE$2"
    plog_screen "$l" "GET $2" "$3"
}
post() { # post <cookie> <path> <form page> <fields>; prints the JSON answer
    local token
    token=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]*"' "$3" | head -n 1 | grep -o '[0-9a-f]\{32\}')
    local l
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -H 'X-Requested-With: XMLHttpRequest' \
        --data "forgery_protection_token=$token&$4" "$BASE$2"
    plog_screen "$l" "POST $2"
}
login admin admin
# Since 0.4.0 the extension opens on Overview (index/index), and the 0.3.0
# settings page, unchanged, is at index/settings; its saves and every
# 0.3.0 screen lead back there (task S1-E4). Before any destination,
# Overview shows the set-up block "Set up backups in three steps" with
# step 1, Destinations, "Not done" (since slice 3, SCREENS-3 1b; without
# the words "Relical is installed") and links the settings page.
SETTINGS=/modules/relical/index.php/index/settings
SAVED='"redirect":"\\/modules\\/relical\\/index.php\\/index\\/settings"'
[ "$(get admin /modules/relical/index.php "$WORK/overview.html")" = 200 ] || fail "the Overview"
grep -qF '<div id="relical-setup">' "$WORK/overview.html" && grep -qF '<h3>Set up backups in three steps</h3>' "$WORK/overview.html" \
    && perl -0ne 'exit(m{<div class="relical-step" id="relical-step-destinations">(?:(?!<div class="relical-step" ).)*<span class="relical-pill relical-pill-off">Not done</span>}s ? 0 : 1)' "$WORK/overview.html" \
    && ! grep -qF 'Relical is installed' "$WORK/overview.html" || fail "Overview before any destination does not show 'Set up backups in three steps' with step 1 'Not done' (and not 'Relical is installed')"
grep -q 'href="/modules/relical/index.php/index/settings"' "$WORK/overview.html" || fail "Overview does not link the 0.3.0 settings page"
[ "$(get admin "$SETTINGS" "$WORK/admin.html")" = 200 ] || fail "admin settings page"
grep -q "$(px 'cut -d" " -f2 /etc/relical/ssh/id_ed25519.pub')" "$WORK/admin.html" || fail "the settings page does not show the public key"
grep -q 'No status yet' "$WORK/admin.html" || fail "the status table before configuration does not show the core's error"
[ "$(get admin /modules/relical/index.php/index/log "$WORK/log.html")" = 200 ] && grep -q 'There is no log yet' "$WORK/log.html" || fail "log screen before the first run"
ok "Overview says Nothing set up and links the settings page; settings page shows the key and the unconfigured status; log screen says there is no log yet"
FORM='scope=all&sftp_host=sftp.example.test&sftp_port=2222&sftp_user=u000000-sub1&sftp_path=relical&retention_daily=14&retention_weekly=8&retention_monthly=12&backup_time=02:15&limit_upload_kib=0&hidden='
curl -sk -b "$COOKIES/admin" -H 'X-Requested-With: XMLHttpRequest' --data "$FORM" $BASE$SETTINGS \
    | grep -q 'Session token has expired' || fail "a POST without the forgery token was not refused"
post admin $SETTINGS "$WORK/admin.html" "${FORM/sftp_port=2222/sftp_port=99999}" \
    | grep -q '"sftp_port":\["Storage Box port must be between 1 and 65535.' || fail "an invalid port did not come back as a field error"
post admin $SETTINGS "$WORK/admin.html" "$FORM" | grep -q "$SAVED" || fail "a valid save did not redirect"
[ "$(px 'stat -c %a:%U /etc/relical/config.json')" = 600:root ] || fail "config.json is not 0600 root"
px '/usr/local/lib/relical/relical -config /etc/relical/config.json inventory' > "$WORK/inventory.json" || fail "the core cannot read the inventory"
grep -q '"name": "example.test"' "$WORK/inventory.json" || fail "example.test is not in the inventory"
grep -q '"restored-\*"' "$WORK/inventory.json" || fail "restored-* is not excluded"
px 'systemctl show relical-backup.timer -p TimersCalendar' | grep -q '02:15:00' || fail "saving 02:15 did not reach systemd"
ok "forgery token required, field errors, save writes config.json 0600, inventory resolves, timer moved to 02:15"

# The email archiving section (design 4.6, level 1): its own form on the
# same page, told apart by relical_form=archive; check boxes as name[].
grep -q 'name="relical_form" value="archive"' "$WORK/admin.html" || fail "the settings page has no email archiving form"
grep -q 'name="client_may\[\]"' "$WORK/admin.html" || fail "the email archiving form has no client_may check boxes"
AFORM='relical_form=archive&archive_interval_hours=12&archive_mode=copy-delete&archive_age_days=400&archive_keep_flagged=1&client_may%5B%5D=interval&client_may%5B%5D=domain_off&client_intervals%5B%5D=24&client_intervals%5B%5D=12&client_min_age_days=180&backup_last_max=30&archive_hold_days=400&archive_auto_purge=0&escrow_recipients=&hidden='
post admin $SETTINGS "$WORK/admin.html" "$AFORM" > "$WORK/archive-refused.json"
grep -q '"archive_mode":\["Copy and delete can be the default only once an escrow recipient' "$WORK/archive-refused.json" \
    || fail "copy and delete without an escrow recipient was not a field error: $(head -c 600 "$WORK/archive-refused.json")"
post admin $SETTINGS "$WORK/admin.html" "${AFORM/archive_mode=copy-delete/archive_mode=copy}" > "$WORK/archive-saved.json"
grep -q "$SAVED" "$WORK/archive-saved.json" || fail "a valid email archiving save did not redirect: $(head -c 600 "$WORK/archive-saved.json")"
[ "$(px 'stat -c %a:%U /etc/relical/panel-settings.json')" = 600:root ] || fail "panel-settings.json is not 0600 root"
px 'cat /etc/relical/panel-settings.json' > "$WORK/mirror.json"
for kv in '"sftp_host": "sftp.example.test"' '"backup_time": "02:15"' '"archive_interval_hours": "12"' '"archive_mode": "copy"' '"client_may": "interval,domain_off"' '"client_intervals": "24,12"' '"archive_hold_days": "400"'; do
    grep -qF "$kv" "$WORK/mirror.json" || fail "the settings mirror lacks $kv"
done
px "grep -q '\"hold_days\": 400' /etc/relical/config.json" || fail "the hold period did not reach config.json"
[ "$(get admin "$SETTINGS" "$WORK/admin.html")" = 200 ] || fail "the settings page after the email archiving save"
grep -q 'archives mail every 12 hours' "$WORK/admin.html" || fail "the settings page does not show what a subscription without settings gets"
ok "email archiving form: copy and delete needs an escrow recipient, save writes the 0600 mirror and the hold period"

px 'plesk bin extension --exec relical hostkey.php scan' > "$WORK/scan.json"
FP=$(sed -n 's/.*"fingerprint":"\([^"]*\)".*/\1/p' "$WORK/scan.json")
[ "$FP" = "$(docker exec "$SFTP" ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}')" ] || fail "scanned fingerprint $FP differs from the server's"
if px 'plesk bin extension --exec relical hostkey.php trust SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' >/dev/null 2>&1; then fail "a different fingerprint was trusted"; fi
px 'test ! -e /etc/relical/ssh/known_hosts' || fail "a refused trust wrote known_hosts"
px "plesk bin extension --exec relical hostkey.php trust $FP" | grep -q '"ok":true' || fail "trusting the scanned key"
[ "$(px 'stat -c %a:%U /etc/relical/ssh/known_hosts')" = 600:root ] || fail "known_hosts is not 0600 root"
px 'grep -q "^\[sftp.example.test\]:2222 ssh-ed25519 " /etc/relical/ssh/known_hosts' || fail "known_hosts line"
px 'plesk bin extension --exec relical probe.php' | grep -q 'Permission denied (publickey' || fail "probe without the authorised key did not give sftp's reason"
PUB=$(px 'cat /etc/relical/ssh/id_ed25519.pub')
docker exec "$SFTP" sh -c "mkdir -p /home/u000000-sub1/.ssh && echo '$PUB' > /home/u000000-sub1/.ssh/authorized_keys && chown -R 1001:1001 /home/u000000-sub1/.ssh && chmod 700 /home/u000000-sub1/.ssh && chmod 600 /home/u000000-sub1/.ssh/authorized_keys"
px 'plesk bin extension --exec relical probe.php' | grep -q '"ok":true' || fail "probe with the key"
ok "host key scan matches ssh-keygen -l, a changed key pins nothing, known_hosts 0600, probe fails then connects"

# ---------------------------------------------------------------------------
say "5. backup"
px 'plesk bin extension --exec relical cli.php backup --all' > "$WORK/backup.json" || { cat "$WORK/backup.json"; fail "backup --all"; }
for unit in mail files db panel-config; do
    grep -q "\"unit\": \"$unit\"" "$WORK/backup.json" || fail "no $unit result"
done
if grep -q '"ok": false' "$WORK/backup.json"; then cat "$WORK/backup.json"; fail "a unit failed"; fi
snap() { sed -n "/\"unit\": \"$1\"/,/\"snapshot\"/s/.*\"snapshot\": \"\([0-9a-f]*\)\".*/\1/p" "$2" | head -n 1 | cut -c1-8; }
MAIL1=$(snap mail "$WORK/backup.json"); FILES1=$(snap files "$WORK/backup.json"); DB1=$(snap db "$WORK/backup.json")
[ -z "$(px 'find /var/lib/relical /tmp /var/www/vhosts -name "*.sql" -o -name "*.tar" -path "/var/lib/relical/*"')" ] || fail "a dump or tar was left on disk"
px 'plesk bin extension --exec relical cli.php status' | grep -q '"panel-config"' || fail "status"
px 'plesk bin extension --exec relical cli.php report' > "$WORK/report.json"
grep -q '"failed": 0' "$WORK/report.json" && grep -q '"ok": 4' "$WORK/report.json" || fail "report"
ok "mail $MAIL1, files $FILES1, db $DB1 and panel-config backed up (real pleskbackup); no dump on disk; status and report"
# A real failure: a drop-in makes the run fail, and OnFailure= must start
# relical-notify@relical-backup.service.service (%n is the full unit name).
NOTIFY=relical-notify@relical-backup.service.service
[ "$(px 'systemctl show -p OnFailure --value relical-backup.service')" = "$NOTIFY" ] || fail "OnFailure= of relical-backup.service is not $NOTIFY"
px 'test ! -e /var/lib/relical/last-failure.json && ! grep -q "relical-notify:" /var/lib/relical/relical.log' || fail "a failure notice exists before the forced failure"
px 'mkdir -p /etc/systemd/system/relical-backup.service.d && printf "%s\n" "[Service]" "ExecStart=" "ExecStart=/bin/false" > /etc/systemd/system/relical-backup.service.d/zz-test-fail.conf && systemctl daemon-reload'
if px 'systemctl start relical-backup.service'; then fail "relical-backup.service with ExecStart=/bin/false did not fail"; fi
timeout 120 bash -c "until docker exec $P grep -q 'relical-notify: relical-backup.service failed' /var/lib/relical/relical.log; do sleep 2; done" \
    || fail "OnFailure= did not write the failure notice to the run log"
timeout 60 bash -c "while [ \"\$(docker exec $P systemctl show -p ActiveState --value $NOTIFY)\" = activating ]; do sleep 1; done" || true
px 'rm /etc/systemd/system/relical-backup.service.d/zz-test-fail.conf && rmdir /etc/systemd/system/relical-backup.service.d && systemctl daemon-reload && systemctl reset-failed relical-backup.service'
px 'systemctl cat relical-backup.service | grep -q "^ExecStart=/usr/local/lib/relical/relical "' || fail "the failing drop-in was not removed"
[ "$(px 'stat -c %a:%U /var/lib/relical/last-failure.json')" = 600:root ] || fail "last-failure.json is not 0600 root"
px 'grep -q "\"unit\":\"relical-backup.service\"" /var/lib/relical/last-failure.json' || fail "last-failure.json does not name relical-backup.service"
px "journalctl -u $NOTIFY --no-pager -n 20" | tee "$WORK/notify.txt" | grep -q '"logged":true' || fail "notify.php did not log: $(cat "$WORK/notify.txt")"
grep -o '"mailed":[a-z]*,"to":"[^"]*"' "$WORK/notify.txt" || true   # mail delivery is reported, not required here
get admin "$SETTINGS" "$WORK/admin-failed.html" >/dev/null
grep -q 'Last failed run' "$WORK/admin-failed.html" && grep -q 'Last successful backup' "$WORK/admin-failed.html" || fail "the settings page does not show the last failure and success"
ok "a failing run starts $NOTIFY, which logs it and writes last-failure.json (0600 root); the settings page shows it"

# ---------------------------------------------------------------------------
say "6. restores (as restore-run.php is started by the customer screens)"
px 'rm /var/www/vhosts/example.test/httpdocs/relical-test.txt'
px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" example_wp -e "DROP TABLE posts"'
px 'doveadm expunge -u alice@example.test mailbox INBOX ALL'
W=/var/www/vhosts/example.test
asPanel "restore-run.php $(newId) restore --subscription example.test --unit files --snapshot $FILES1 --path httpdocs" > "$WORK/r-files.json"
RF=$(px "ls -d $W/restored-*-$FILES1")
[ "$(px "stat -c %a:%U $RF")" = 700:exampleuser ] || fail "restored folder is not 0700 exampleuser"
[ "$(px "cat $RF/httpdocs/relical-test.txt")" = 'relical docker test file' ] || fail "restored file content"
[ "$(px "stat -c %U $RF/httpdocs/relical-test.txt")" = exampleuser ] || fail "restored file owner"
ID=$(newId)
if asPanel "restore-run.php $ID restore --subscription example.test --unit files --snapshot $FILES1 --path httpdocs" >/dev/null 2>&1; then fail "a second restore of the same point was not refused"; fi
asPanel "restore-result.php $ID" | grep -q 'already exists' || fail "the refusal is not in the record"
ok "files: httpdocs restored into $(basename "$RF") (0700, exampleuser); the same point again is refused"

asPanel "restore-run.php $(newId) restore --subscription example.test --unit db --database example_wp --snapshot $DB1" > /dev/null
SQL=$(px "ls $W/restored-*-$DB1/example_wp.sql")
[ "$(px "stat -c %a:%U $SQL")" = 600:exampleuser ] || fail "dump is not 0600 exampleuser"
px "mysql -uadmin -p\"\$(cat /etc/psa/.psa.shadow)\" -e 'CREATE DATABASE scratch_wp' && mysql -uadmin -p\"\$(cat /etc/psa/.psa.shadow)\" scratch_wp < $SQL"
[ "$(px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" -N scratch_wp -e "select title from posts where id=1"')" = 'hello relical' ] || fail "dump does not load"
px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" -e "DROP DATABASE scratch_wp"'
asPanel "restore-running.php example.test" | grep -q '"recent_restores":2' \
    || fail "the refused second files restore counted towards the daily limit: $(asPanel "restore-running.php example.test")"
ok "db: example_wp.sql (0600, exampleuser) loads into a scratch database; the refused restore did not count (2 of 3 today)"

asPanel "restore-run.php $(newId) restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAIL1" > "$WORK/r-mail.json"
grep -q "\"restored_to\":\"INBOX.Restored [0-9-]* $MAIL1\"" "$WORK/r-mail.json" || fail "mail restore: $(cat "$WORK/r-mail.json")"
px "doveadm fetch -u alice@example.test hdr.subject mailbox 'INBOX.Restored*' ALL" | grep -q 'relical test message' || fail "restored message not found"
# Every folder, under its exact name and with its exact count (0.2.0 left
# out the UTF-8 ones and reported the smaller count as success).
grep -q '"messages":24' "$WORK/r-mail.json" || fail "the whole-mailbox restore did not bring back 24 messages: $(cat "$WORK/r-mail.json")"
T=$(sed -n 's/.*"restored_to":"\([^"]*\)".*/\1/p' "$WORK/r-mail.json")
diff <(want "$T" INBOX 1 'Plain Folder' 3 'Projekte.Übersicht' 5 'R&D' 2 'Tr&AOQ-ger' 6 'Träger' 4 '日本語' 3) <(restored alice@example.test "$T") \
    || fail "the whole-mailbox restore: folders or counts differ"
ID=$(newId)
if asPanel "restore-run.php $ID restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAIL1 --folder INBOX" >/dev/null 2>&1; then fail "a second mail restore of the same point was not refused"; fi
asPanel "restore-result.php $ID" | grep -q 'already exists' || fail "mail refusal not recorded"
ok "mail: whole mailbox into INBOX.Restored <date> $MAIL1, every folder by exact name and count (Träger, Projekte.Übersicht, R&D, Tr&AOQ-ger, Plain Folder, 日本語); the same point again is refused"

for args in "--subscription _server --unit panel-config" "--subscription _server --unit files"; do
    if asPanel "restore-run.php $(newId) restore $args" > "$WORK/server.json" 2>&1; then fail "restore-run accepted $args"; fi
    grep -q 'refused' "$WORK/server.json" || fail "_server refusal: $(cat "$WORK/server.json")"
done
ok "_server is refused by restore-run.php"

# A second backup, then the whole webspace (with the chroot's device nodes),
# and INBOX only from the new mail point.
px 'M=/var/qmail/mailnames/example.test/alice/Maildir; t=$(mktemp)
    printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: second message\r\n\r\nA second message.\r\n" > $t
    f="$M/cur/1761700100.M2P1.plesk.example.test,S=$(stat -c %s $t):2,S"; mv $t "$f"; chown popuser:popuser "$f"; chmod 600 "$f"'
px 'plesk bin extension --exec relical cli.php backup --subscription example.test' > "$WORK/backup2.json"
FILES2=$(snap files "$WORK/backup2.json"); MAIL2=$(snap mail "$WORK/backup2.json"); DB2=$(snap db "$WORK/backup2.json")
# The customer's third files or database restore today (the limit is 3).
asPanel "restore-run.php $(newId) restore --subscription example.test --unit files --snapshot $FILES2" > "$WORK/r-whole.json"
grep -q '"dropped":\["dev/null","dev/random","dev/urandom"\]' "$WORK/r-whole.json" || fail "device nodes not listed as dropped: $(cat "$WORK/r-whole.json")"
px "test -d $W/restored-*-$FILES2/httpdocs && test -z \"\$(find $W/restored-*-$FILES2 -type c)\"" || fail "whole-webspace restore"
px "test ! -e $W/restored-*-$FILES2/restored-*" || fail "a restored-* copy was backed up again"
asPanel "restore-run.php $(newId) restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAIL2 --folder INBOX" > "$WORK/r-inbox.json"
grep -q '"messages":0' "$WORK/r-inbox.json" && fail "INBOX restore imported nothing"
px "doveadm mailbox list -u alice@example.test" | grep -q "^INBOX.Restored [0-9-]* $MAIL2.INBOX\$" || fail "INBOX-only restore folder"
px "doveadm fetch -u alice@example.test hdr.subject mailbox 'INBOX.Restored * $MAIL2.INBOX' ALL" | grep -q 'second message' || fail "INBOX-only restore content"
ok "whole webspace $FILES2 lists dev/null, dev/random, dev/urandom as dropped; restored-* not backed up; INBOX only from $MAIL2"

# The daily limit: a fourth customer files or database restore is refused
# before the core runs; an administrator's is not held to it.
asPanel "restore-running.php example.test" | grep -q '"recent_restores":3' || fail "restore-running.php does not report 3 restores today"
ID=$(newId)
if asPanel "restore-run.php $ID restore --subscription example.test --unit db --database example_wp --snapshot $DB2" > "$WORK/r-fourth.txt" 2>&1; then
    fail "a fourth customer restore in 24 hours was not refused"
fi
asPanel "restore-result.php $ID" | grep -q 'has had 3 website or database restores in the last 24 hours' || fail "the fourth restore's refusal is not in the record"
px "test -z \"\$(ls -d $W/restored-*-$DB2 2>/dev/null)\"" || fail "the refused fourth restore wrote a restored-* folder"
asPanel "restore-run.php $(newId) --admin restore --subscription example.test --unit db --database example_wp --snapshot $DB2" > /dev/null \
    || fail "an administrator's restore past the daily limit was refused"
px "test -s $W/restored-*-$DB2/example_wp.sql" || fail "the administrator's restore past the limit wrote no dump"
asPanel "restore-running.php example.test" | grep -q '"recent_restores":3' || fail "the administrator's restore counted towards the customer's limit"
ok "a fourth customer restore in 24 hours is refused (TOO_MANY_RESTORES, nothing written); an administrator's runs and does not count"

# One folder with a name that is not ASCII, started as the screens start
# it: through relical-root as the panel user, the folder encoded. Raw, it
# never gets past Plesk's mod_wrapper, which is why the screens encode it.
mailsnap() { px 'plesk bin extension --exec relical cli.php backup --subscription example.test --unit mail' > "$WORK/b-mail.json" || fail "mail backup"; snap mail "$WORK/b-mail.json"; }
MAILA=$(mailsnap)
ID=$(newId)
if asPanel "restore-run.php $ID restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAILA --folder INBOX.Träger" > "$WORK/r-raw.txt" 2>&1; then
    fail "mod_wrapper let a raw non-ASCII argument through; the encoding is no longer needed: $(cat "$WORK/r-raw.txt")"
fi
grep -q 'contains unprintable characters' "$WORK/r-raw.txt" || fail "a raw non-ASCII folder failed for another reason: $(cat "$WORK/r-raw.txt")"
asPanel "restore-run.php --check $(newId) restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAILA --folder $(enc INBOX.Träger)" \
    | grep -q '"ok":true' || fail "restore-run.php --check refused the encoded folder"
ID=$(newId)
asPanel "restore-run.php $ID restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAILA --folder $(enc INBOX.Träger)" > "$WORK/r-trager.json" \
    || fail "the encoded single-folder restore of INBOX.Träger: $(cat "$WORK/r-trager.json")"
grep -q '"messages":4' "$WORK/r-trager.json" || fail "INBOX.Träger: $(cat "$WORK/r-trager.json")"
asPanel "restore-result.php $ID" | grep -q '"folder":"INBOX.Tr\\u00e4ger"' || fail "the record does not hold the decoded folder: $(asPanel "restore-result.php $ID")"
T=$(sed -n 's/.*"restored_to":"\([^"]*\)".*/\1/p' "$WORK/r-trager.json")
diff <(want "$T" 'Träger' 4) <(restored alice@example.test "$T") || fail "INBOX.Träger alone: folders or counts differ"
ok "INBOX.Träger alone through relical-root: raw it is refused by mod_wrapper; encoded it is checked, restored (4 messages) and recorded under its own name"

# The same through the web form, for the nested folder.
MAILB=$(mailsnap)
postForm() { # postForm <cookie> <path> <form page> <field=value>...: each field url-encoded
    local c=$1 path=$2 page=$3 token f; shift 3
    token=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]*"' "$page" | head -n 1 | grep -o '[0-9a-f]\{32\}')
    local args=(--data-urlencode "forgery_protection_token=$token")
    for f in "$@"; do args+=(--data-urlencode "$f"); done
    local l
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$c" -c "$COOKIES/$c" -H 'X-Requested-With: XMLHttpRequest' "${args[@]}" "$BASE$path"
    plog_screen "$l" "POST $path"
}
[ "$(get admin "/modules/relical/index.php/restore/mail?dom_id=$DOM" "$WORK/a-mail.html")" = 200 ] || fail "the mail restore form"
FULLB=$(grep -o "option value=\"$MAILB[0-9a-f]*\"" "$WORK/a-mail.html" | head -n 1 | sed 's/.*value="\([0-9a-f]*\)"/\1/')
[ -n "$FULLB" ] || fail "restore point $MAILB is not offered on the mail form"
postForm admin "/modules/relical/index.php/restore/mail?dom_id=$DOM" "$WORK/a-mail.html" mailbox=alice@example.test "snapshot=$FULLB" 'folder=INBOX.Projekte.Übersicht' hidden= > "$WORK/f-post.json"
ID=$(grep -o '[0-9]\{14\}-[0-9a-f]\{24\}' "$WORK/f-post.json" | head -n 1)
[ -n "$ID" ] && grep -q 'restore\\/status' "$WORK/f-post.json" || fail "the form did not start the restore: $(cat "$WORK/f-post.json")"
timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $ID' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 3; done" \
    || fail "the restore started by the form did not finish: $(asPanel "restore-result.php $ID")"
asPanel "restore-result.php $ID" > "$WORK/f-result.json"
grep -q '"state":"done"' "$WORK/f-result.json" && grep -q '"messages":5' "$WORK/f-result.json" || fail "the form's restore: $(cat "$WORK/f-result.json")"
T=$(sed -n 's/.*"restored_to":"\([^"]*\)".*/\1/p' "$WORK/f-result.json")
diff <(want "$T" 'Projekte.Übersicht' 5) <(restored alice@example.test "$T") || fail "INBOX.Projekte.Übersicht from the form: folders or counts differ"
get admin "/modules/relical/index.php/restore/status?dom_id=$DOM&id=$ID" "$WORK/f-status.html" >/dev/null
grep -q 'The restore has finished' "$WORK/f-status.html" && grep -q '(5 messages)' "$WORK/f-status.html" || fail "the status page of the form's restore"
ok "INBOX.Projekte.Übersicht through the web form: started, finished (5 messages), exact folder and count, and the status page says so"

# A website file whose name is not ASCII: browsed and restored the way the
# screens do (restore-read.php ls, then restore-run.php --path), both
# encoded. An administrator's restore, so the customer limits stay as they
# are, from a new files snapshot (the earlier ones have restored-* folders).
px 'plesk bin extension --exec relical cli.php backup --subscription example.test --unit files' > "$WORK/b-files.json" || fail "files backup"
FILESU=$(snap files "$WORK/b-files.json")
asPanel "restore-read.php ls example.test $FILESU $(enc httpdocs/Bücher)" > "$WORK/ls-u.json" || fail "browsing httpdocs/Bücher: $(cat "$WORK/ls-u.json")"
grep -q '"name": *"Übersicht.txt"' "$WORK/ls-u.json" || fail "the listing of httpdocs/Bücher: $(cat "$WORK/ls-u.json")"
px 'rm -r /var/www/vhosts/example.test/httpdocs/Bücher'
asPanel "restore-run.php $(newId) --admin restore --subscription example.test --unit files --snapshot $FILESU --path $(enc httpdocs/Bücher)" > "$WORK/r-u.json" \
    || fail "restoring httpdocs/Bücher: $(cat "$WORK/r-u.json")"
RU=$(px "ls -d $W/restored-*-$FILESU")
[ "$(px "cat '$RU/httpdocs/Bücher/Übersicht.txt'")" = 'a file whose name is not ASCII' ] || fail "the restored file with a non-ASCII name"
px "rm -r '$RU'"
ok "httpdocs/Bücher/Übersicht.txt: listed and restored through relical-root with the path encoded"

# The same through the files screens, which encode the path themselves:
# the browse page of httpdocs/Bücher lists the file, and its form restores
# the folder.
[ "$(get admin "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/a-idx-u.html")" = 200 ] || fail "the restore index"
FULLU=$(grep -o "snapshot=$FILESU[0-9a-f]*" "$WORK/a-idx-u.html" | head -n 1 | cut -d= -f2)
[ -n "$FULLU" ] || fail "restore point $FILESU is not offered on the restore index"
BROWSE="/modules/relical/index.php/restore/files?dom_id=$DOM&snapshot=$FULLU&path=httpdocs%2FB%C3%BCcher"
[ "$(get admin "$BROWSE" "$WORK/a-files-u.html")" = 200 ] || fail "the files screen for httpdocs/Bücher"
grep -q 'Übersicht.txt' "$WORK/a-files-u.html" || fail "the files screen does not list Übersicht.txt: $(grep -o 'relical-[a-z-]*error[^<]*<[^<]*' "$WORK/a-files-u.html" | head -n 3)"
postForm admin "$BROWSE" "$WORK/a-files-u.html" "snapshot=$FULLU" 'path=httpdocs/Bücher' what=folder > "$WORK/fu-post.json"
ID=$(grep -o '[0-9]\{14\}-[0-9a-f]\{24\}' "$WORK/fu-post.json" | head -n 1)
[ -n "$ID" ] && grep -q 'restore\\/status' "$WORK/fu-post.json" || fail "the files form did not start the restore: $(cat "$WORK/fu-post.json")"
timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $ID' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 3; done" \
    || fail "the files restore started by the form did not finish: $(asPanel "restore-result.php $ID")"
asPanel "restore-result.php $ID" | grep -q '"state":"done"' || fail "the files form's restore: $(asPanel "restore-result.php $ID")"
asPanel "restore-result.php $ID" | grep -q '"path":"httpdocs\\\?/B\\u00fccher"' || fail "the record does not hold the decoded path: $(asPanel "restore-result.php $ID")"
RU=$(px "ls -d $W/restored-*-$FILESU")
[ "$(px "cat '$RU/httpdocs/Bücher/Übersicht.txt'")" = 'a file whose name is not ASCII' ] || fail "the file restored by the form"
px "rm -r '$RU'"
ok "httpdocs/Bücher through the files screens: the browse page lists Übersicht.txt, and the form restores it (path encoded by the screens)"

# ---------------------------------------------------------------------------
say "7. HTTP: admin and customer screens"
[ "$(get admin "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/a-idx.html")" = 200 ] || fail "admin restore index"
grep -q 'Restore mail' "$WORK/a-idx.html" && grep -q "$FILES2" "$WORK/a-idx.html" || fail "admin restore index content"
[ "$(get admin "/modules/relical/index.php/restore/index?site_id=$SUB" "$WORK/a-sub.html")" = 200 ] || fail "restore index for the subdomain (site_id)"
[ "$(REFUSAL=1 get admin "/modules/relical/index.php/restore/index?alias_id=1" "$WORK/a-alias.html")" = 302 ] || fail "an alias must not open the restore screens"
[ "$(REFUSAL=1 get admin "/modules/relical/index.php/index/backup?subscription=BAD" "$WORK/a-bad.html")" = 302 ] || fail "an invalid GET backup"
curl -sk -b "$COOKIES/admin" -D - -o /dev/null "$BASE/modules/relical/index.php/index/backup?subscription=BAD" \
    | grep -qi "^location: $BASE/modules/relical/" || fail "invalid backup redirects elsewhere"
ok "admin: restore index for dom_id and site_id, alias refused, invalid backup redirects to the settings page"

login cust1 cust
denied() { # denied <path>: a 302/303 whose target says Permission denied
    local l
    l=$(plog_lines)
    curl -sk -L -b "$COOKIES/cust" -c "$COOKIES/cust" -o "$WORK/denied.html" "$BASE$1"
    REFUSAL=1 plog_screen "$l" "GET $1" "$WORK/denied.html"
    grep -q 'Permission denied' "$WORK/denied.html"
}
denied "/modules/relical/index.php/restore/index?dom_id=$DOM" || fail "a customer opened another account's subscription"
denied "/modules/relical/index.php/index/index" || fail "a customer opened the administrator screens"
denied "$SETTINGS" || fail "a customer opened the 0.3.0 settings page"
px "plesk bin subscription --change-owner example.test -owner cust1 >/dev/null"
[ "$(get cust "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/c-idx.html")" = 200 ] || fail "customer restore index"
grep -q 'Restore mail' "$WORK/c-idx.html" || fail "customer restore index content"
grep -q 'sftp.example.test\|u000000-sub1\|/etc/relical' "$WORK/c-idx.html" && fail "the customer page names the Storage Box or /etc/relical"
denied "/modules/relical/index.php/index/index" || fail "the owning customer opened the administrator screens"
denied "$SETTINGS" || fail "the owning customer opened the 0.3.0 settings page"
px "plesk bin subscription_settings --update example.test -ext_permission_relical_relical_restore false >/dev/null"
denied "/modules/relical/index.php/restore/index?dom_id=$DOM" || fail "relical_restore switched off still lets the customer in"
px "plesk bin subscription_settings --update example.test -ext_permission_relical_relical_restore true >/dev/null"
ok "customer: foreign subscription, admin screens and the settings page refused; own subscription opens; relical_restore off refuses"

# A start the root helper refuses is shown at once, not as "running": with
# restore-run.php moved aside relical-root refuses (" ... is missing"), and
# the customer's mail form goes back to the index with the plain sentence,
# writing no record.
SCRIPTS=/opt/psa/admin/plib/modules/relical/scripts
STORE=/opt/psa/var/modules/relical/restores
[ "$(get cust "/modules/relical/index.php/restore/mail?dom_id=$DOM" "$WORK/c-mail.html")" = 200 ] || fail "the customer's mail form"
BEFORE=$(px "find $STORE -type f | wc -l")
px "mv $SCRIPTS/restore-run.php $SCRIPTS/restore-run.php.aside"
postForm cust "/modules/relical/index.php/restore/mail?dom_id=$DOM" "$WORK/c-mail.html" mailbox=alice@example.test "snapshot=$FULLB" 'folder=INBOX.Träger' hidden= > "$WORK/c-refused.json"
px "mv $SCRIPTS/restore-run.php.aside $SCRIPTS/restore-run.php"
grep -q 'restore\\/index' "$WORK/c-refused.json" && ! grep -q 'restore\\/status' "$WORK/c-refused.json" || fail "a refused start did not go back to the index: $(cat "$WORK/c-refused.json")"
[ "$(REFUSAL=1 get cust "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/c-refused.html")" = 200 ] || fail "the customer's index after a refused start"
grep -q 'The restore could not be started: the server refused the request. Nothing was restored.' "$WORK/c-refused.html" || fail "the refused start is not shown on the index"
grep -q 'is missing\|relical-root' "$WORK/c-refused.html" && fail "the customer reads the root helper's own words"
[ "$(px "find $STORE -type f | wc -l")" = "$BEFORE" ] || fail "a refused start wrote a restore record"
ok "customer: a start the root helper refuses goes back to the index at once with REFUSED_START, and no record is written"

# Coverage by plan item.
px "/opt/psa/admin/sbin/modules/relical/relical-root inventory.php" > /dev/null
px "plesk bin subscription --unlock-subscription example.test >/dev/null 2>&1 || true"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\$argv[1], \$argv[2]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
setting() { px "/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php $1 $2"; }
setting scope plan-items
px "plesk bin service_plan --remove-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-web >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null"
# Since 0.3.0 relical-mail gives no mail backup: it switches email
# archiving on for the main domain, so example.test is archive-only. The
# inventory reads Plesk in bulk and adds no line to panel.log (P1).
LI=$(px 'wc -l < /var/log/plesk/panel.log')
px "$RR inventory.php" > "$WORK/inv-mail-item.json" || fail "plan-items inventory: $(cat "$WORK/inv-mail-item.json")"
[ "$(px 'wc -l < /var/log/plesk/panel.log')" = "$LI" ] || fail "an inventory run wrote to panel.log: $(px "tail -n +$((LI + 1)) /var/log/plesk/panel.log")"
grep -q '"name":"example.test","renamed_from":"[^"]*","sys_user":"[^"]*","uid":[0-9]*,"gid":[0-9]*,"home":"[^"]*","features":\[\]' "$WORK/inv-mail-item.json" || fail "a plan with relical-mail only must give no backup feature: $(cat "$WORK/inv-mail-item.json")"
grep -q '"domains":\[{"id":"'"$DOM"'","guid":"[0-9a-f-]*","name":"example.test","state":"active","enabled_by":\["plan"\],"frozen_by":\[\]}\]' "$WORK/inv-mail-item.json" || fail "a plan with relical-mail must archive the main domain: $(cat "$WORK/inv-mail-item.json")"
px '/usr/local/lib/relical/relical -config /etc/relical/config.json inventory' > "$WORK/core-mail-item.json" || fail "the core cannot read the archive-only inventory"
grep -q '"name": "example.test"' "$WORK/core-mail-item.json" || fail "the core left out the archive-only example.test: $(cat "$WORK/core-mail-item.json")"
[ "$(REFUSAL=1 get cust "/modules/relical/index.php/restore/database?dom_id=$DOM" "$WORK/c-db.html")" = 302 ] || fail "database screen without relical-web"
px "plesk bin service_plan --remove-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-mail >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null"
get cust "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/c-nc.html" >/dev/null
grep -q 'not included in the plan' "$WORK/c-nc.html" || fail "uncovered subscription page"
setting scope all
px 'rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
ok "plan-items scope: relical-mail archives the main domain and gives no backup feature, the inventory writes nothing to panel.log, no item gives the not-included page"

# Admin run buttons.
get admin "/modules/relical/index.php/index/backup?all=1" "$WORK/run.html" >/dev/null
post admin "/modules/relical/index.php/index/backup?all=1" "$WORK/run.html" 'all=1&hidden=' >/dev/null
sleep 2
post admin "/modules/relical/index.php/index/backup?all=1" "$WORK/run.html" 'all=1&hidden=' >/dev/null
get admin "$SETTINGS" "$WORK/after-run.html" >/dev/null
grep -q 'already in progress' "$WORK/after-run.html" || fail "a second Run everything now while one runs"
timeout 600 bash -c "while docker exec $P pgrep -f 'relical -config /etc/relical/config.json backup' >/dev/null; do sleep 3; done" || fail "the background run did not finish"
px 'journalctl -u relical-backup.service --no-pager | grep -q "Relical nightly backup"' || fail "Run everything now did not start relical-backup.service"
ok "Run everything now starts relical-backup.service (run-all.php); a second click says a run is already in progress"

# Key escrow on the settings page: no recipient, no "Upload now"; a pasted
# secret key is a field error that does not repeat it; with a recipient
# "Upload now" starts relical-escrow.service (escrow-run.php) and the page
# shows the verified upload. The test identity of the contract protects
# nothing; the recipients are emptied again afterwards.
grep -q 'Key escrow is not configured' "$WORK/after-run.html" || fail "the settings page without an escrow recipient does not say key escrow is not configured"
grep -q '>Upload now</a>' "$WORK/after-run.html" && fail "the settings page offers Upload now without an escrow recipient"
KEYGEN="$ROOT/panels/plesk/tests/fixtures/contract/cli/escrow-keygen.txt"
ESECRET=$(grep '^AGE-SECRET-KEY-1' "$KEYGEN")
EPUB=$(sed -n 's/^# public key: //p' "$KEYGEN")
EFORM=${AFORM/archive_mode=copy-delete/archive_mode=copy}
post admin $SETTINGS "$WORK/after-run.html" "${EFORM/escrow_recipients=/escrow_recipients=$ESECRET}" > "$WORK/escrow-secret.json"
grep -q '"escrow_recipients":\["This is a secret key' "$WORK/escrow-secret.json" || fail "a pasted secret key was not a field error: $(head -c 600 "$WORK/escrow-secret.json")"
grep -qi "${ESECRET:16:20}" "$WORK/escrow-secret.json" && fail "the answer to a pasted secret key repeats it"
px "grep -qi '${ESECRET:16:20}' /etc/relical/panel-settings.json /etc/relical/config.json" && fail "a pasted secret key reached the settings"
post admin $SETTINGS "$WORK/after-run.html" "${EFORM/escrow_recipients=/escrow_recipients=$EPUB}" \
    | grep -q "$SAVED" || fail "saving an escrow recipient did not redirect"
px "grep -q '$EPUB' /etc/relical/config.json" || fail "the escrow recipient did not reach config.json"
get admin "$SETTINGS" "$WORK/escrow.html" >/dev/null
grep -q '<tr><td>Recipients</td><td>1 public key</td></tr>' "$WORK/escrow.html" || fail "the settings page does not count the escrow recipient"
grep -q 'Last verified upload</td><td class="relical-error">none yet' "$WORK/escrow.html" || fail "the settings page shows a verified escrow upload before any"
grep -q 'href="/modules/relical/index.php/index/escrow">Upload now</a>' "$WORK/escrow.html" || fail "the settings page does not offer Upload now"
[ "$(get admin /modules/relical/index.php/index/escrow "$WORK/escrow-confirm.html")" = 200 ] || fail "the Upload now page"
post admin /modules/relical/index.php/index/escrow "$WORK/escrow-confirm.html" 'hidden=' \
    | grep -q "$SAVED" || fail "Upload now did not redirect"
timeout 180 bash -c "until docker exec $P /usr/local/lib/relical/relical -config /etc/relical/config.json status | grep -q '\"escrow\"'; do sleep 2; done" \
    || fail "Upload now recorded no escrow result"
px 'journalctl -u relical-escrow.service --no-pager | grep -q "Relical key escrow upload"' || fail "Upload now did not start relical-escrow.service"
get admin "$SETTINGS" "$WORK/escrow-after.html" >/dev/null
grep -q 'Last verified upload</td><td class="relical-ok">[0-9-]* [0-9:]* (relical-keys-' "$WORK/escrow-after.html" \
    || fail "the settings page does not show the verified escrow upload: $(grep -o 'Last run</td><td[^<]*' "$WORK/escrow-after.html")"
grep -q 'Last run</td><td class="relical-ok">' "$WORK/escrow-after.html" || fail "the settings page does not show the escrow run"
post admin $SETTINGS "$WORK/escrow-after.html" "$EFORM" | grep -q "$SAVED" \
    || fail "emptying the escrow recipients again did not redirect"
ok "key escrow: a pasted secret key is a field error and is not repeated; with a recipient Upload now starts relical-escrow.service and the page shows the verified upload"

# Every line except those step 3's deliberate ini probe wrote (lines
# PROBE_FROM+1 to PROBE_TO), so a real error before or after it still counts.
if px "awk -v a=$PROBE_FROM -v b=$PROBE_TO 'NR <= a || NR > b' /var/log/plesk/panel.log | grep -i 'fatal\|warning\|exception' | grep -i relical | grep -v 'Permission denied'" > "$WORK/panel-errors.txt"; then
    cat "$WORK/panel-errors.txt"; fail "panel.log has PHP errors from the extension"
fi
ok "no PHP fatal, warning or exception from the extension in panel.log"

# ---------------------------------------------------------------------------
say "8. a stopped run and a timed-out run"
# relical exits 4 when SIGTERM stops it and the units list SuccessExitStatus=4,
# so a deliberate stop is a clean end (Result=success): no forget, no notice.
# A run that hits TimeoutStartSec= is still a failure (Result=timeout).
# Pausing the SFTP container keeps a run busy (ssh waits for the server).
notices() { px 'grep -c "relical-notify: relical-backup.service failed" /var/lib/relical/relical.log || true'; }
invocation() { px "systemctl show -p InvocationID --value $NOTIFY"; }
unpause() { docker unpause "$SFTP" >/dev/null 2>&1 || true; }
running() { timeout 60 bash -c "until [ \"\$(docker exec $P systemctl show -p ActiveState --value relical-backup.service)\" = activating ] && docker exec $P pgrep -f 'relical -config /etc/relical/config.json backup' >/dev/null; do sleep 1; done"; }
N0=$(notices); I0=$(invocation)
L0=$(px 'wc -l < /var/lib/relical/relical.log')
docker pause "$SFTP" >/dev/null
px 'systemctl start --no-block relical-backup.service'
running || { unpause; fail "the backup did not start"; }
sleep 3
T0=$(date +%s)
timeout 960 docker exec "$P" systemctl stop relical-backup.service || { unpause; fail "systemctl stop relical-backup did not return within 15 minutes"; }
T1=$(date +%s)
unpause
[ $((T1 - T0)) -le 900 ] || fail "systemctl stop relical-backup took $((T1 - T0)) s"
RESULT=$(px 'systemctl show -p Result --value relical-backup.service')
[ "$RESULT" = success ] || fail "a deliberate stop ended with Result=$RESULT, not success (SuccessExitStatus=4 and relical's exit 4)"
px "tail -n +$((L0 + 1)) /var/lib/relical/relical.log" > "$WORK/stopped.log"
grep -q '"action":"forget"' "$WORK/stopped.log" && fail "a stopped run ran forget: $(cat "$WORK/stopped.log")"
sleep 5
[ "$(notices)" = "$N0" ] && [ "$(invocation)" = "$I0" ] || fail "a deliberate stop started $NOTIFY"
ok "systemctl stop relical-backup returned in $((T1 - T0)) s with Result=success; no forget, no failure notice"

px 'mkdir -p /etc/systemd/system/relical-backup.service.d && printf "%s\n" "[Service]" "TimeoutStartSec=5s" > /etc/systemd/system/relical-backup.service.d/zz-test-timeout.conf && systemctl daemon-reload'
docker pause "$SFTP" >/dev/null
if px 'systemctl start relical-backup.service'; then unpause; fail "a run past TimeoutStartSec=5s did not fail"; fi
unpause
RESULT=$(px 'systemctl show -p Result --value relical-backup.service')
px 'rm /etc/systemd/system/relical-backup.service.d/zz-test-timeout.conf && rmdir /etc/systemd/system/relical-backup.service.d && systemctl daemon-reload'
[ "$RESULT" = timeout ] || fail "a run past TimeoutStartSec= ended with Result=$RESULT, not timeout"
timeout 120 bash -c "until [ \"\$(docker exec $P grep -c 'relical-notify: relical-backup.service failed' /var/lib/relical/relical.log)\" -gt $N0 ]; do sleep 2; done" \
    || fail "a timed-out run did not start $NOTIFY"
[ "$(invocation)" != "$I0" ] || fail "a timed-out run did not start $NOTIFY (same invocation)"
px 'systemctl reset-failed relical-backup.service'
px 'systemctl show -p TimeoutStartUSec --value relical-backup.service' | grep -q '^20h$' || fail "the timeout drop-in was not removed"
ok "a run past TimeoutStartSec= fails with Result=timeout and starts $NOTIFY"

# ---------------------------------------------------------------------------
say "9. upgrade from 0.2.2"
# A server as release 0.2.2 leaves it: the extension removed with its state
# kept (keys, host key, repositories), the 0.3.0 configuration, settings
# mirror, archive directories and run state moved away, then 0.2.2
# installed and set up through its own settings form, with relical-mail on
# the service plan, and a backup made. 0.3.0 is then installed over it, as
# an administrator upgrades.
ITEM_MAIL=urn:ext:relical:plan-item-sdk:relical-mail
item() { # item <field>: Item <field> of relical-mail in custom_plan_items --list
    px "plesk bin custom_plan_items --list" | grep -A6 "^Item name: $ITEM_MAIL\$" | sed -n "s/^Item $1: //p"
}
onPlan() { px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -c "^Item name: $ITEM_MAIL\$" || true; }
px 'plesk bin extension -u relical' > "$WORK/u9.txt" 2>&1 || { cat "$WORK/u9.txt"; fail "removing 0.3.0 before installing 0.2.2"; }
px 'rm -rf /root/relical-030 && mkdir -m 700 /root/relical-030 && mv /etc/relical/config.json /etc/relical/panel-settings.json /etc/relical/subscriptions /etc/relical/domains /etc/relical/keys/archive /var/lib/relical /root/relical-030/'
docker cp "$OLD_ZIP" "$P:/root/relical-0.2.2.zip"
px 'plesk bin extension -i /root/relical-0.2.2.zip' > "$WORK/i022.txt" 2>&1 || { cat "$WORK/i022.txt"; fail "installing 0.2.2"; }
px '/usr/local/lib/relical/relical version' | grep -q '"version": "0.2.2"' || fail "the core after installing 0.2.2: $(px '/usr/local/lib/relical/relical version')"
login admin admin
[ "$(get admin /modules/relical/index.php "$WORK/admin022.html")" = 200 ] || fail "the 0.2.2 settings page"
grep -q 'name="relical_form" value="archive"' "$WORK/admin022.html" && fail "the 0.2.2 settings page has the 0.3.0 archive form"
post admin /modules/relical/index.php/index/index "$WORK/admin022.html" "$FORM" | grep -q '"redirect":"\\/modules\\/relical\\/"' || fail "saving the settings in 0.2.2"
px 'grep -q "\"archive_repository\"\|\"archive\":" /etc/relical/config.json' && fail "0.2.2 wrote archive settings"
px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name $ITEM_MAIL >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null"
[ "$(item hint)" = 'Mail backup (Relical)' ] || fail "the plan item's label under 0.2.2: $(item hint)"
UUID022=$(item UUID)
px 'plesk bin extension --exec relical cli.php backup --subscription example.test' > "$WORK/b022.json" || { cat "$WORK/b022.json"; fail "a backup with 0.2.2"; }
if grep -q '"ok": false' "$WORK/b022.json"; then cat "$WORK/b022.json"; fail "a unit failed under 0.2.2"; fi
CFG022=$(px 'sha256sum < /etc/relical/config.json')
KEYS022=$(px 'cd /etc/relical && find keys ssh -type f -exec sha256sum {} + | LC_ALL=C sort')
ok "0.2.2 installed over the kept state, set up through its own form, relical-mail on the plan ($(item hint)), backed up"

docker cp "$ZIP" "$P:/root/relical.zip"
px 'plesk bin extension -i /root/relical.zip' > "$WORK/i030.txt" 2>&1 || { cat "$WORK/i030.txt"; fail "installing $PKG_VERSION over 0.2.2"; }
# The control interface answers at once, with the new version (open fact
# O4: the throwaway extension's first call after an upgrade once answered
# the old version). Plesk re-reads the other hooks too: the new
# permissions are offered, and the plan item has the new label.
api info-upgraded admin info
jt "$WORK/api-info-upgraded.json" '.ok and .extension_version == "'"$PKG_VERSION-$PKG_RELEASE"'"' || fail "the first control call after the upgrade: $(cat "$WORK/api-info-upgraded-response.xml")"
px 'plesk bin subscription_settings --help' | grep -q -- '-ext_permission_relical_relical_archive_settings' || fail "Plesk does not offer the new permissions after the upgrade"
px '/usr/local/lib/relical/relical version' | grep -qF "\"version\": \"$PKG_VERSION\"" || fail "the core was not replaced: $(px '/usr/local/lib/relical/relical version')"
px 'cd /opt/psa/admin/plib/modules/relical/bin && sed "s#  #  /usr/local/lib/relical/#" SHA256SUMS | sha256sum --quiet -c -' || fail "the binaries after the upgrade do not match the package"
[ "$(px 'stat -c %a:%U /etc/relical/config.json.pre-0.3.0')" = 600:root ] || fail "config.json.pre-0.3.0 is not 0600 root"
[ "$(px 'sha256sum < /etc/relical/config.json.pre-0.3.0')" = "$CFG022" ] || fail "config.json.pre-0.3.0 is not the 0.2.2 configuration"
px 'grep -q "\"version\": 2" /etc/relical/config.json && grep -q "\"archive_repository\"" /etc/relical/config.json' || fail "the upgrade did not write the 0.3.0 configuration"
[ "$(px 'cd /etc/relical && find keys ssh -type f ! -path "keys/archive/*" -exec sha256sum {} + | LC_ALL=C sort')" = "$KEYS022" ] || fail "the upgrade changed a key"
px 'systemctl is-enabled relical-backup.timer relical-check.timer relical-archive.timer relical-escrow.timer >/dev/null' || fail "the timers after the upgrade"
[ "$(px 'stat -c %a:%U /etc/relical/keys/archive /etc/relical/subscriptions /etc/relical/domains /var/lib/relical/archive | sort -u')" = 700:root ] || fail "the archive's directories after the upgrade"
[ "$(px 'stat -c %a:%U /etc/relical/panel-settings.json')" = 600:root ] || fail "the upgrade did not write the settings mirror"
[ "$(item hint)" = 'Email archiving and backup (Relical)' ] || fail "the plan item's label after the upgrade: $(item hint)"
[ "$(item UUID)" = "$UUID022" ] && [ "$(onPlan)" = 1 ] || fail "the plan item lost its UUID or left the plan in the upgrade"
px 'plesk bin extension --exec relical cli.php backup --subscription example.test' > "$WORK/b030.json" || { cat "$WORK/b030.json"; fail "the first backup after the upgrade"; }
if grep -q '"ok": false' "$WORK/b030.json"; then cat "$WORK/b030.json"; fail "a unit failed after the upgrade"; fi
px 'rm -rf /root/relical-030'
ok "$PKG_VERSION over 0.2.2: binaries replaced, config.json.pre-0.3.0 is the 0.2.2 configuration (0600), keys untouched, four timers, the plan item relabelled with its UUID and still on the plan, the first control call answered $PKG_VERSION-$PKG_RELEASE, the new permissions offered, a backup runs"

# ---------------------------------------------------------------------------
say "10. email archiving: the plan item, Archive now, copies and restores on Dovecot 2.4"
# Archive-wide helpers, as the e2e test of Dovecot 2.3 checks the archive.
MAILROOT=/var/qmail/mailnames/example.test
# live: every message of the archived mailboxes ($LOGINS), "<login> <folder>
# <GUID>", sorted.
LOGINS=alice@example.test
live() { px "for u in $LOGINS; do doveadm -f tab fetch -u \$u 'mailbox guid' ALL | tail -n +2 | sed \"s/^/\$u\t/\"; done" | LC_ALL=C sort; }
# shas: the distinct SHA-256 of every message file of example.test's mailboxes.
shas() { px "find $MAILROOT/*/Maildir \\( -path '*/cur/*' -o -path '*/new/*' \\) -type f -exec sha256sum {} + | cut -c1-64" | LC_ALL=C sort -u; }
# ajob <name> <kind> <domain> [<field>=<value>]...: an archive job started
# from the administrator's subscription page (job page, then its form);
# waits for it and keeps its record as $WORK/job-<name>.json.
ajob() {
    local name=$1 kind=$2 dom=$3 id
    shift 3
    [ "$(get admin "/modules/relical/index.php/index/job?id=$DOM&domain=$dom&kind=$kind" "$WORK/job-$name.html")" = 200 ] || fail "the job page of $kind"
    postForm admin /modules/relical/index.php/index/job "$WORK/job-$name.html" "id=$DOM" "domain=$dom" "kind=$kind" alarm= after= hidden= "$@" > "$WORK/job-$name-post.json"
    id=$(grep -o 'job=j[0-9TZ-]*[0-9a-f]*' "$WORK/job-$name-post.json" | head -n 1 | cut -d= -f2)
    [ -n "$id" ] || fail "the $kind job did not start: $(cat "$WORK/job-$name-post.json")"
    timeout 900 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR archive-job.php --result $id' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 2; done" \
        || fail "the $kind job $id did not finish"
    asPanel "archive-job.php --result $id" | jq '.record' > "$WORK/job-$name.json"
}
# arun <name>: "Archive now" for example.test; it must succeed with no alarm.
arun() {
    ajob "$1" archive example.test
    jt "$WORK/job-$1.json" '.state == "done" and ([.result[] | select(.unit == "archive")] | length == 1) and (.result[] | select(.unit == "archive") | .ok and .archive.alarms == [])' \
        || fail "Archive now ($1): $(cat "$WORK/job-$1.json")"
}
afact() { jq -r ".result[] | select(.unit == \"archive\") | .archive.$2" "$WORK/job-$1.json"; }
# arepo <restic args>: restic on a copy of the archive's repository taken
# from the SFTP container, with the archive's key, without a cache.
arepo_copy() {
    docker exec "$SFTP" tar -C /home/u000000-sub1/relical/_archive -cf - "$AID" | docker exec -i "$P" sh -c 'rm -rf /root/arepo && mkdir -m 700 /root/arepo && tar -C /root/arepo -xf -'
}
arepo() { px "RESTIC_REPOSITORY=/root/arepo/$AID RESTIC_PASSWORD_FILE=/etc/relical/keys/archive/$AID.key /usr/local/lib/relical/restic --no-cache $*"; }
# repo_shas: every content in the archive's repository, dumped straight
# from restic, must hash to its name; prints the names, sorted.
repo_shas() {
    arepo_copy
    px 'rm -rf /root/adump && mkdir -m 700 /root/adump'
    local s
    for s in $(arepo "snapshots --json" | jq -r '.[] | select(.tags | index("kind:content")) | .id'); do
        arepo "dump --archive tar $s / | tar -x -C /root/adump"
    done
    px 'find /root/adump -path "*/stage/c/*/*" -type f -exec sha256sum {} + | while read -r h f; do [ "$h" = "${f##*/}" ] || echo "BAD $f"; done' | grep BAD && fail "a content in the archive's repository does not hash to its name"
    px 'find /root/adump -path "*/stage/c/*/*" -type f -printf "%f\n"' | LC_ALL=C sort
}

# Older mail, as a mail client keeps it: files received 800, 500 (flagged),
# 450 and 400 days ago and 2 days ago, put in place before Dovecot first
# reads them. Step 11 removes exactly the old unflagged ones.
docker exec -i "$P" bash -s <<'EOS' || fail "could not put alice's older mail in place"
set -eu
doveadm mailbox create -u alice@example.test -- INBOX.Alt
M=/var/qmail/mailnames/example.test/alice/Maildir
put() { # put <folder dir> <days> <flags> <subject>
    local t f
    t=$(mktemp)
    # About 20 KB each, so the quota shows what removal frees.
    { printf 'From: bob@example.test\r\nTo: alice@example.test\r\nSubject: %s\r\nMessage-ID: <%s@example.test>\r\n\r\nA message from %s days ago.\r\n' "$4" "$4" "$2"
      for _ in $(seq 256); do printf '%076d\r\n' 0; done; } > "$t"
    f="$M/$1/cur/$(date -d "-$2 days" +%s).M$2P1.plesk.example.test,S=$(stat -c %s "$t"):2,$3"
    mv "$t" "$f"
    chown popuser:popuser "$f"
    chmod 600 "$f"
    touch -d "-$2 days" "$f"
}
put .Alt 800 S old-800
put .Alt 500 FS old-flagged
put .Alt 400 S old-400
put .Alt 2 S young-2
put . 450 S old-inbox
EOS
[ "$(px "doveadm -f tab fetch -u alice@example.test date.received.unixtime mailbox INBOX.Alt subject old-800 | tail -n 1")" -lt "$(date -d '-799 days' +%s)" ] \
    || fail "Dovecot does not read the old message's received date from its file"

# The plan carries relical-mail (and relical-web, so the website and
# database stay backed up), and the scope is plan-items: the main domain
# is archived because of the plan item.
px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-web >/dev/null"
px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -q 'relical-mail$' || fail "relical-mail is not on the plan after the upgrade"
px "plesk bin subscription --sync-subscription example.test >/dev/null"
get admin "$SETTINGS" "$WORK/admin10.html" >/dev/null
post admin $SETTINGS "$WORK/admin10.html" "${FORM/scope=all/scope=plan-items}" | grep -q '"redirect"' || fail "saving scope plan-items"
L=$(plog_lines)
px "$RR inventory.php" > "$WORK/inv10.json" || fail "inventory: $(cat "$WORK/inv10.json")"
plog_same "$L" "the plan-items inventory"
jt "$WORK/inv10.json" '.subscriptions[] | select(.name == "example.test") | .archive.domains == [{"id": "'"$DOM"'", "guid": .archive.domains[0].guid, "name": "example.test", "state": "active", "enabled_by": ["plan"], "frozen_by": []}]' \
    || fail "relical-mail on the plan does not archive example.test: $(cat "$WORK/inv10.json")"
GUID=$(jq -r '.subscriptions[] | select(.name == "example.test") | .archive.domains[0].guid' "$WORK/inv10.json")
ok "relical-mail on the plan, scope plan-items: example.test is archived by the plan (GUID $GUID); the inventory added nothing to panel.log"

# Archive now, from the administrator's subscription page.
[ "$(get admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub10.html")" = 200 ] || fail "the administrator's subscription page"
grep -q 'kind=archive' "$WORK/sub10.html" || fail "the subscription page offers no Archive now"
live > "$WORK/live-10a.txt"
LIVE_N=$(wc -l < "$WORK/live-10a.txt")
arun run1
AID=$(afact run1 id)
[[ $AID =~ ^a[0-9a-f]{16}$ ]] || fail "archive id '$AID'"
[ "$(afact run1 added)" = "$LIVE_N" ] || fail "the first run added $(afact run1 added) of $LIVE_N messages"
[ "$(afact run1 'removal.reason')" = "mode is copy" ] || fail "the first run's removal: $(afact run1 removal)"
live | diff "$WORK/live-10a.txt" - || fail "the first copy changed the live mail"
repo_shas > "$WORK/repo-10.txt"
shas | diff - "$WORK/repo-10.txt" || fail "the archive's repository does not hold exactly the live messages"
[ "$(wc -l < "$WORK/repo-10.txt")" = "$(afact run1 new_contents)" ] || fail "contents in the repository and the run's new_contents differ"
arun run2
[ "$(afact run2 new_contents)" = 0 ] && [ "$(afact run2 new_bytes)" = 0 ] || fail "a second run uploaded: $(afact run2 '{new_contents, new_bytes}')"
live | diff "$WORK/live-10a.txt" - || fail "the second copy changed the live mail"
ok "Archive now: archive $AID, $LIVE_N messages as $(wc -l < "$WORK/repo-10.txt") contents that hash to their names in the repository; the live mail unchanged; a second run uploads nothing"

# Restores of archived mail on Dovecot 2.4 (UTF-8 folder names on disk):
# one folder by its GUID as the screens start it (restore-run.php through
# relical-root), one through the web form, then everything.
fguid() { px "doveadm -f tab mailbox status -u alice@example.test guid -- '$1' | tail -n 1 | cut -f2"; }
# arestore <name> <restore-run.php arguments after the id> [--admin]: a
# restore of archived mail started as the screens start it, a customer's
# or (with --admin) an administrator's; prints its id.
arestore() {
    local id
    id=$(newId)
    asPanel "restore-run.php $id ${3:-} archive-restore --subscription example.test --domain example.test --from 1 --into alice@example.test --request $id $2" > "$WORK/ar-$1.json" \
        || fail "archive restore $1: $(cat "$WORK/ar-$1.json")"
    jt "$WORK/ar-$1.json" '.state == "done" and .result.not_restored == []' || fail "archive restore $1: $(cat "$WORK/ar-$1.json")"
    echo "$id"
}
# rfolders <restore record>: "<folder below the target><TAB><imported>", sorted.
rfolders() { jq -r '.result as $r | $r.folders[] | "\(.name | ltrimstr($r.restored_to + "."))\t\(.imported)"' "$1" | LC_ALL=C sort; }
# The customer's counter allows 3 archive restores a day; this step uses
# one, and step 12 the other two.
for f in 'INBOX.Träger|Träger|4|' 'INBOX.日本語|日本語|3|--admin'; do
    IFS='|' read -r folder leaf n who <<<"$f"
    id=$(arestore "f-$leaf" "--folder-guid $(fguid "$folder")" "$who")
    diff <(printf '%s\t%s\n' "$leaf" "$n") <(rfolders "$WORK/ar-f-$leaf.json") || fail "$folder by its GUID: folders or counts differ"
    T=$(jq -r '.result.restored_to' "$WORK/ar-f-$leaf.json")
    [[ $T =~ ^INBOX\.Restored\ archive\ [0-9]{4}-[0-9]{2}-[0-9]{2}\ ${id:15:8}$ ]] || fail "the restore folder of $folder is '$T'"
    px "test -d '$MAILROOT/alice/Maildir/.${T#INBOX.}.$leaf'" || fail "$folder was not restored under its UTF-8 name on disk"
    [ "$(px "doveadm -f tab mailbox status -u alice@example.test messages -- '$T.$leaf' | tail -n 1 | cut -f2")" = "$n" ] || fail "Dovecot does not count $n messages in $T.$leaf"
done
if asPanel "restore-run.php $id --admin archive-restore --subscription example.test --domain example.test --from 1 --into alice@example.test --request $id --folder-guid $(fguid INBOX.Träger)" > "$WORK/ar-again.txt" 2>&1; then
    fail "a restore with an id already used was accepted: $(cat "$WORK/ar-again.txt")"
fi
grep -q 'a restore with this id exists already' "$WORK/ar-again.txt" || fail "a used restore id was refused for another reason: $(cat "$WORK/ar-again.txt")"
ok "INBOX.Träger (4, a customer's restore) and INBOX.日本語 (3, an administrator's) by folder GUID through relical-root: exact folders and counts, UTF-8 directory names on disk; a restore id cannot be used twice"

[ "$(get admin "/modules/relical/index.php/archive/restore?dom_id=$DOM&domain=example.test&mbx=1" "$WORK/ar-form.html")" = 200 ] || fail "the archive restore form"
postForm admin "/modules/relical/index.php/archive/restore?dom_id=$DOM&domain=example.test&mbx=1" "$WORK/ar-form.html" domain=example.test mbx=1 what=folder \
    "folder=$(fguid 'INBOX.R&D')" since= before= into=alice@example.test ignore_quota=0 hidden= > "$WORK/ar-form-post.json"
ID=$(grep -o '[0-9]\{14\}-[0-9a-f]\{24\}' "$WORK/ar-form-post.json" | head -n 1 || true)
[ -n "$ID" ] || fail "the archive restore form did not start a restore: $(cat "$WORK/ar-form-post.json")"
timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $ID' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 2; done" || fail "the form's archive restore did not finish"
asPanel "restore-result.php $ID" | jq '.record' > "$WORK/ar-form.json"
jt "$WORK/ar-form.json" '.state == "done" and .by_admin == true' || fail "the form's archive restore: $(cat "$WORK/ar-form.json")"
diff <(printf 'R&D\t2\n') <(rfolders "$WORK/ar-form.json") || fail "INBOX.R&D from the form: folders or counts differ"
[ "$(get admin "/modules/relical/index.php/archive/status?dom_id=$DOM&id=$ID" "$WORK/ar-status.html")" = 200 ] || fail "the archive restore status page"
grep -q 'finished' "$WORK/ar-status.html" || fail "the archive restore status page does not say the restore finished"
ok "INBOX.R&D through the web form (folder by GUID): 2 messages; the status page says it finished"

id=$(arestore all "" --admin)
T=$(jq -r '.result.restored_to' "$WORK/ar-all.json")
# Everything is every distinct content once, in the folder of its newest
# instance: exactly the contents of the repository, byte for byte.
[ "$(jq -r '.result.messages' "$WORK/ar-all.json")" = "$(wc -l < "$WORK/repo-10.txt")" ] || fail "the restore of everything brought $(jq -r '.result.messages' "$WORK/ar-all.json") messages, not one per content"
px "find '$MAILROOT/alice/Maildir' -path '*/.${T#INBOX.}*' \\( -path '*/cur/*' -o -path '*/new/*' \\) -type f -exec sha256sum {} + | cut -c1-64" | LC_ALL=C sort | diff - "$WORK/repo-10.txt" \
    || fail "the restore of everything is not the archive's contents"
ok "everything archived into $T: each of the $(wc -l < "$WORK/repo-10.txt") contents once, byte for byte"

# ---------------------------------------------------------------------------
say "11. removal on Dovecot 2.4: copy and delete after the grace period"
# Copy and delete needs an escrow recipient: the contract's test identity
# (it protects nothing) goes into the global settings, and the subscription
# gets the administrator's override: copy and delete, 365 days. The grace
# period (24 hours) is passed with RELICAL_TEST_ENV=1 RELICAL_TEST_NOW, on
# the core's own command line, the command the hourly unit and Archive now
# run. A wrapper logs every doveadm call of that run, so the expunge's
# exact form is read from what the product ran.
KEYGEN="$ROOT/panels/plesk/tests/fixtures/contract/cli/escrow-keygen.txt"
ESECRET=$(grep '^AGE-SECRET-KEY-1' "$KEYGEN")
EPUB=$(sed -n 's/^# public key: //p' "$KEYGEN")
AFORM2="relical_form=archive&archive_interval_hours=12&archive_mode=copy&archive_age_days=400&archive_keep_flagged=1&client_may%5B%5D=interval&client_may%5B%5D=domain_off&client_intervals%5B%5D=24&client_intervals%5B%5D=12&client_min_age_days=180&backup_last_max=30&archive_hold_days=400&archive_auto_purge=0&escrow_recipients=$EPUB&hidden="
get admin "$SETTINGS" "$WORK/admin11.html" >/dev/null
post admin $SETTINGS "$WORK/admin11.html" "$AFORM2" | grep -q '"redirect"' || fail "saving the email archiving settings with an escrow recipient"
[ "$(get admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub11.html")" = 200 ] || fail "the subscription page"
REV=$(grep -o 'name="rev" value="[0-9]*"' "$WORK/sub11.html" | grep -o '[0-9]*')
postForm admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub11.html" relical_form=settings "rev=$REV" override_mode=copy-delete override_age_days=365 \
    override_interval_hours= override_keep_flagged= retention_daily= retention_weekly= retention_monthly= retention_last= frozen=0 hidden= > "$WORK/sub11-post.json"
grep -q '"redirect"' "$WORK/sub11-post.json" || fail "the copy and delete override: $(cat "$WORK/sub11-post.json")"
px "$RR inventory.php" > "$WORK/inv11.json"
jt "$WORK/inv11.json" '.subscriptions[] | select(.name == "example.test") | .archive | .mode == "copy-delete" and .age_days == 365 and .keep_flagged' \
    || fail "the override is not in the inventory: $(jq -c '.subscriptions[].archive' "$WORK/inv11.json")"
px "plesk bin mail --update alice@example.test -mbox_quota 50M >/dev/null"
ok "escrow recipient saved; the administrator's override puts example.test in copy and delete at 365 days (keep flagged); alice's quota 50 MB"

# Removal needs the archive's key escrowed: Upload now on the settings
# page (relical-escrow.service). The bundle on the SFTP container is then
# decrypted with escrow-decrypt and the contract's identity, and holds
# exactly the server's keys directory.
get admin "$SETTINGS" "$WORK/escrow11.html" >/dev/null
grep -q 'href="/modules/relical/index.php/index/escrow">Upload now</a>' "$WORK/escrow11.html" || fail "the settings page does not offer Upload now"
[ "$(get admin /modules/relical/index.php/index/escrow "$WORK/escrow11-confirm.html")" = 200 ] || fail "the Upload now page"
escrow_runs() { px "journalctl -u relical-escrow.service --no-pager -o cat | grep -c '^Finished relical-escrow.service' || true"; }
E0=$(escrow_runs)
post admin /modules/relical/index.php/index/escrow "$WORK/escrow11-confirm.html" 'hidden=' | grep -q '"redirect"' || fail "Upload now did not redirect"
timeout 300 bash -c "until [ \"\$(docker exec $P journalctl -u relical-escrow.service --no-pager -o cat | grep -c '^Finished relical-escrow.service')\" -gt $E0 ]; do sleep 2; done" \
    || fail "relical-escrow.service did not finish after Upload now"
px "grep -q '\"archive/$AID.key\"' /var/lib/relical/escrow.json" || fail "Upload now did not escrow the archive key: $(px 'cat /var/lib/relical/escrow.json 2>&1')"
px 'journalctl -u relical-escrow.service --no-pager | grep -q "Relical key escrow upload"' || fail "Upload now did not start relical-escrow.service"
ESC=/home/u000000-sub1/relical/_escrow/plesk.example.test/$(px 'cat /var/lib/relical/escrow.json' | jq -r .name)
docker exec "$SFTP" test -s "$ESC" || fail "the escrow bundle $ESC is not on the SFTP container"
docker exec "$SFTP" cat "$ESC" | docker exec -i "$P" sh -c 'cat > /root/escrow.age'
px "umask 077; printf '%s\n' '$ESECRET' > /root/escrow-identity.txt && rm -rf /root/escrow-out && $R escrow-decrypt --identity /root/escrow-identity.txt --in /root/escrow.age --out /root/escrow-out >/dev/null" \
    || fail "escrow-decrypt of $ESC"
px 'diff -r /etc/relical/keys /root/escrow-out/keys' || fail "the escrow bundle does not hold exactly /etc/relical/keys"
px 'test -f /root/escrow-out/keys/archive/'"$AID"'.key' || fail "the escrow bundle lacks the archive key"
px 'rm -rf /root/escrow-out /root/escrow.age /root/escrow-identity.txt'
ok "Upload now escrowed the keys to the SFTP container ($(basename "$ESC")); escrow-decrypt with the contract's identity gives exactly /etc/relical/keys, the archive key included"

# The first copy-and-delete run only starts the grace period.
arun grace
jt "$WORK/job-grace.json" '.result[] | select(.unit == "archive") | .archive.removal | .state == "grace" and .removed == 0' \
    || fail "the first run in copy and delete: $(afact grace removal)"
ok "Archive now in copy and delete: the grace period starts, nothing removed ($(afact grace 'removal | "\(.candidates) candidates, due \(.due)"'))"

# fetchall: every message of alice, "<folder><TAB><GUID><TAB><flags><TAB><size><TAB><subject>".
fetchall() { px "doveadm -f tab fetch -u alice@example.test 'mailbox guid flags size.physical hdr.subject' ALL | tail -n +2" | LC_ALL=C sort; }
# quota: "<STORAGE KiB> <MESSAGE count>" as Dovecot's quota answers for alice.
quota() { px "doveadm -f tab quota get -u alice@example.test" | awk -F'\t' '$2 == "STORAGE" {s = $3} $2 == "MESSAGE" {m = $3} END {print s, m}'; }
fetchall > "$WORK/mail-11a.txt"
read -r Q0 M0 <<<"$(quota)"
# What must go: older than 365 days, not flagged, outside restore folders:
# old-800, old-400 (INBOX.Alt) and old-inbox (INBOX); old-flagged stays.
awk -F'\t' '($1 == "INBOX" || $1 == "INBOX.Alt") && $5 ~ /^old-(800|400|inbox)$/' "$WORK/mail-11a.txt" | cut -f1,2 | LC_ALL=C sort > "$WORK/due-11.txt"
[ "$(wc -l < "$WORK/due-11.txt")" = 3 ] || fail "alice does not hold the three old messages: $(cat "$WORK/mail-11a.txt")"
px 'printf "%s\n" "#!/bin/sh" "printf \"%s\\n\" \"\$*\" >> /var/log/relical-i4-doveadm.log" "exec /usr/bin/doveadm \"\$@\"" > /usr/local/bin/doveadm-logged && chmod 755 /usr/local/bin/doveadm-logged && : > /var/log/relical-i4-doveadm.log'
px 'cp -p /etc/relical/config.json /root/config.json.keep && sed -i "s#\"doveadm_bin\": \"/usr/bin/doveadm\"#\"doveadm_bin\": \"/usr/local/bin/doveadm-logged\"#" /etc/relical/config.json'
AT=$(( $(date +%s) + 25 * 3600 ))
px "RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$AT $R archive --domain example.test" > "$WORK/removal.json" || { px 'cp -p /root/config.json.keep /etc/relical/config.json'; cat "$WORK/removal.json"; fail "the removal run"; }
px 'cp -p /root/config.json.keep /etc/relical/config.json && rm /root/config.json.keep /usr/local/bin/doveadm-logged'
jt "$WORK/removal.json" '[.[] | select(.unit == "archive")][0] | .ok and .archive.alarms == [] and .archive.warnings == [] and .archive.removal.removed == 3' \
    || { cat "$WORK/removal.json"; fail "the removal run did not remove exactly three messages"; }
fetchall > "$WORK/mail-11b.txt"
diff <(LC_ALL=C comm -23 <(cut -f1,2 "$WORK/mail-11a.txt" | LC_ALL=C sort) <(cut -f1,2 "$WORK/mail-11b.txt" | LC_ALL=C sort)) "$WORK/due-11.txt" \
    || fail "what went is not exactly old-800, old-400 and old-inbox"
grep -q $'\told-flagged$' "$WORK/mail-11b.txt" && grep -q $'\tyoung-2$' "$WORK/mail-11b.txt" || fail "the flagged or the young message went"
px 'cat /var/log/relical-i4-doveadm.log' > "$WORK/doveadm-11.txt"
grep '^expunge ' "$WORK/doveadm-11.txt" > "$WORK/expunge-11.txt" || fail "the removal ran no expunge"
# The guarded query pinned by I2 (contract D1): per folder, by folder GUID,
# each pair of UID and GUID in parentheses, NOT FLAGGED and the cut-off.
while IFS= read -r line; do
    [[ $line =~ ^expunge\ -u\ alice@example\.test\ --\ mailbox-guid\ [0-9a-f]{32}\ \(\ \(\ uid\ [0-9]+\ guid\ [^\ ]+\ \)(\ OR\ \(\ uid\ [0-9]+\ guid\ [^\ ]+\ \))*\ \)\ NOT\ FLAGGED\ before\ [0-9]+$ ]] \
        || fail "an expunge not in the guarded form: $line"
done < "$WORK/expunge-11.txt"
[ "$(wc -l < "$WORK/expunge-11.txt")" = 2 ] || fail "expected one expunge per folder (INBOX, INBOX.Alt): $(cat "$WORK/expunge-11.txt")"
[ "$(grep -o 'uid [0-9]* guid' "$WORK/expunge-11.txt" | wc -l)" = 3 ] || fail "the expunges name $(grep -o 'uid [0-9]* guid' "$WORK/expunge-11.txt" | wc -l) messages, not 3"
# Each expunge was preceded by a read of the messages it names (the live
# hash, R6c), in this run.
first=$(grep -n '^expunge ' "$WORK/doveadm-11.txt" | head -n 1 | cut -d: -f1)
head -n "$first" "$WORK/doveadm-11.txt" | grep -q 'fetch.*storageid' || fail "no fetch of the storage ids before the first expunge"
read -r Q1 M1 <<<"$(quota)"
REMOVED_KIB=$(( $(awk -F'\t' '($1 == "INBOX" || $1 == "INBOX.Alt") && $5 ~ /^old-(800|400|inbox)$/ {s += $4} END {print s}' "$WORK/mail-11a.txt") / 1024 ))
[ $((M0 - M1)) = 3 ] || fail "the quota's message count went from $M0 to $M1"
[ $((Q0 - Q1)) -ge $((REMOVED_KIB - 1)) ] && [ $((Q0 - Q1)) -le $((REMOVED_KIB + 1)) ] || fail "the quota went from $Q0 to $Q1 KiB for $REMOVED_KIB KiB removed"
ok "removal after the grace period: exactly old-800, old-400 and old-inbox went (the flagged and the young stayed); two guarded expunges ($(head -c 120 "$WORK/expunge-11.txt")...); quota $Q0 -> $Q1 KiB, $M0 -> $M1 messages"

# What was removed comes back from the archive.
id=$(arestore removed "--folder-guid $(fguid INBOX.Alt)" --admin)
T=$(jq -r '.result.restored_to' "$WORK/ar-removed.json")
px "doveadm -f tab fetch -u alice@example.test hdr.subject mailbox '$T.Alt' ALL | tail -n +2" | LC_ALL=C sort > "$WORK/back-11.txt"
printf '%s\n' old-400 old-800 old-flagged young-2 | diff - "$WORK/back-11.txt" || fail "INBOX.Alt from the archive after the removal"
ok "INBOX.Alt restored from the archive after the removal: old-800 and old-400 are back beside the two that stayed"

# ---------------------------------------------------------------------------
say "12. customer screens of the email archive"
# cust1 owns example.test (step 7). The global settings let a client choose
# 24 or 12 hours and switch a domain off; the mode is the administrator's.
login cust1 cust
[ "$(get cust "/modules/relical/index.php/archive/index?dom_id=$DOM" "$WORK/c-ai.html")" = 200 ] || fail "the customer's email archive page"
grep -q 'alice@example.test' "$WORK/c-ai.html" && grep -q 'Restore archived mail' "$WORK/c-ai.html" || fail "the customer's email archive page does not list alice or offer a restore"
grep -q 'sftp.example.test\|u000000-sub1\|/etc/relical\|_archive' "$WORK/c-ai.html" && fail "the customer's email archive page names the Storage Box or Relical's paths"
[ "$(get cust "/modules/relical/index.php/archive/settings?dom_id=$DOM" "$WORK/c-as.html")" = 200 ] || fail "the customer's archive settings page"
grep -q '<option value="6"' "$WORK/c-as.html" && fail "the customer is offered an interval the administrator does not allow"
CREV=$(grep -o 'name="rev" value="[0-9]*"' "$WORK/c-as.html" | grep -o '[0-9]*')
csettings() { postForm cust "/modules/relical/index.php/archive/settings?dom_id=$DOM" "$WORK/c-as.html" "rev=$CREV" "interval_hours=$1" "guid_0=$GUID" rev_0=0 off_0=0 hidden=; }
csettings 6 > "$WORK/c-as-6.json"
grep -q '"interval_hours"' "$WORK/c-as-6.json" && ! grep -q '"redirect"' "$WORK/c-as-6.json" || fail "a forged interval of 6 hours was not a field error: $(cat "$WORK/c-as-6.json")"
csettings 24 | grep -q '"redirect"' || fail "the customer could not choose 24 hours"
px "$RR inventory.php" | jq -e '.subscriptions[] | select(.name == "example.test") | .archive.interval_hours == 24' >/dev/null || fail "the customer's 24 hours did not reach the inventory"
SREV=$(asPanel "subscription-settings.php get $DOM" | jq -r '.settings.rev')
forged() { docker exec "$P" su -s /bin/sh psaadm -c "$RR subscription-settings.php set-client $DOM $1 '{\"rev\":$SREV,\"client\":{\"mode\":$2,\"age_days\":null,\"interval_hours\":$3,\"backup_last\":null,\"single_copy_ack\":false}}'" 2>&1; }
OUT=$(forged cust1 null 6) && fail "subscription-settings.php accepted 6 hours from the customer: $OUT"
case $OUT in *'mail can be archived every 24 or 12 hours'*) ;; *) fail "6 hours refused for another reason: $OUT" ;; esac
OUT=$(forged cust1 '"copy"' null) && fail "subscription-settings.php let the customer change the mode: $OUT"
case $OUT in *'set by your provider'*) ;; *) fail "the mode refused for another reason: $OUT" ;; esac
OUT=$(forged bob null 24) && fail "subscription-settings.php accepted another login: $OUT"
case $OUT in *'you may not change the settings of subscription'*) ;; *) fail "another login refused for another reason: $OUT" ;; esac
[ "$(asPanel "subscription-settings.php get $DOM" | jq -r '.settings.rev')" = "$SREV" ] || fail "a refused payload changed the settings"
ok "customer settings: 24 hours saved and in the inventory; a forged 6 hours is a field error; as root, subscription-settings.php refuses 6 hours, a change of mode and another login, and writes nothing"

# Restores by the customer: one folder by its GUID through restore-run.php
# and one through the web form; the status page. These are the customer's
# second and third archive restores today, so a fourth is refused.
id=$(arestore c-plain "--folder-guid $(fguid 'INBOX.Plain Folder')")
diff <(printf 'Plain Folder\t3\n') <(rfolders "$WORK/ar-c-plain.json") || fail "INBOX.Plain Folder by the customer: folders or counts differ"
[ "$(get cust "/modules/relical/index.php/archive/restore?dom_id=$DOM&domain=example.test&mbx=1" "$WORK/c-ar.html")" = 200 ] || fail "the customer's archive restore form"
grep -q 'name="ignore_quota"' "$WORK/c-ar.html" && fail "the customer is offered to ignore the quota"
postForm cust "/modules/relical/index.php/archive/restore?dom_id=$DOM&domain=example.test&mbx=1" "$WORK/c-ar.html" domain=example.test mbx=1 what=folder \
    "folder=$(fguid 'INBOX.Tr&AOQ-ger')" since= before= into=alice@example.test hidden= > "$WORK/c-ar-post.json"
ID=$(grep -o '[0-9]\{14\}-[0-9a-f]\{24\}' "$WORK/c-ar-post.json" | head -n 1 || true)
[ -n "$ID" ] || fail "the customer's archive restore form did not start a restore: $(cat "$WORK/c-ar-post.json")"
timeout 300 bash -c "until docker exec $P su -s /bin/sh psaadm -c '$RR restore-result.php $ID' | grep -q '\"state\":\"\(done\|failed\)\"'; do sleep 2; done" || fail "the customer's archive restore did not finish"
asPanel "restore-result.php $ID" | jq '.record' > "$WORK/c-ar.json"
jt "$WORK/c-ar.json" '.state == "done" and .by_admin == false' || fail "the customer's archive restore: $(cat "$WORK/c-ar.json")"
diff <(printf 'Tr&AOQ-ger\t6\n') <(rfolders "$WORK/c-ar.json") || fail "INBOX.Tr&AOQ-ger from the customer's form: folders or counts differ"
[ "$(get cust "/modules/relical/index.php/archive/status?dom_id=$DOM&id=$ID" "$WORK/c-ar-status.html")" = 200 ] || fail "the customer's archive restore status page"
grep -q 'finished' "$WORK/c-ar-status.html" && grep -q '6 messages' "$WORK/c-ar-status.html" || fail "the customer's status page does not show the finished restore"
ID=$(newId)
if asPanel "restore-run.php $ID archive-restore --subscription example.test --domain example.test --from 1 --into alice@example.test --request $ID --folder-guid $(fguid INBOX.Alt)" > "$WORK/c-fourth.txt" 2>&1; then
    fail "a fourth customer archive restore in 24 hours was accepted"
fi
grep -q 'has had 3 restores from the email archive in the last 24 hours' "$WORK/c-fourth.txt" || fail "the fourth restore was refused for another reason: $(cat "$WORK/c-fourth.txt")"
ok "customer restores: INBOX.Plain Folder by GUID through relical-root (3), INBOX.Tr&AOQ-ger through the form (6, the status page says so); no quota override offered; a fourth in 24 hours is refused"

# The administrator freezes the subscription: the customer's pages say the
# archive is not available, offer no form, and a restore is refused as root.
[ "$(get admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub12.html")" = 200 ] || fail "the subscription page"
freeze() {
    get admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub12.html" >/dev/null
    postForm admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sub12.html" relical_form=settings "rev=$(grep -o 'name="rev" value="[0-9]*"' "$WORK/sub12.html" | grep -o '[0-9]*')" \
        override_mode=copy-delete override_age_days=365 override_interval_hours= override_keep_flagged= retention_daily= retention_weekly= retention_monthly= retention_last= "frozen=$1" hidden= > "$WORK/freeze.json"
    grep -q '"redirect"' "$WORK/freeze.json" || fail "the administrator's freeze ($1): $(cat "$WORK/freeze.json")"
}
freeze 1
[ "$(get cust "/modules/relical/index.php/archive/settings?dom_id=$DOM" "$WORK/c-frozen.html")" = 200 ] || fail "the customer's settings page while frozen"
grep -q 'The email archive is not available at the moment.' "$WORK/c-frozen.html" && ! grep -q 'name="interval_hours"' "$WORK/c-frozen.html" || fail "the customer's settings page while frozen"
ID=$(newId)
if asPanel "restore-run.php $ID --admin archive-restore --subscription example.test --domain example.test --from 1 --into alice@example.test --request $ID --folder-guid $(fguid INBOX.Alt)" > "$WORK/frozen-restore.txt" 2>&1; then
    fail "an archive restore ran while the subscription was frozen"
fi
grep -q 'not available at the moment' "$WORK/frozen-restore.txt" || fail "the frozen restore was refused for another reason: $(cat "$WORK/frozen-restore.txt")"
px "$RR inventory.php" | jq -e '.subscriptions[] | select(.name == "example.test") | .archive.domains[0].frozen_by == ["admin"]' >/dev/null || fail "the freeze is not in the inventory"
freeze 0
px "$RR inventory.php" | jq -e '.subscriptions[] | select(.name == "example.test") | .archive.domains[0].frozen_by == []' >/dev/null || fail "the freeze was not lifted"
ok "frozen by the administrator: the customer's settings page says the archive is not available and offers no form; restore-run.php refuses even an administrator's restore; lifted again"

# ---------------------------------------------------------------------------
say "13. suspension"
# subscription --suspend suspends the main domain alone (contract A3: the
# webspace stays 0, the main domain's site status is 16): the archive is
# frozen by the panel. --webspace-off suspends the whole subscription, and
# Plesk then also switches its mail service off (R10): the inventory keeps
# the domain in mail_domains and in the archive, frozen by the panel too
# (amendment A13), with no skipped entry for it. Either way no run, no
# hold, and restores are refused; site --on and --webspace-on resume.
inv_now() { px "$RR inventory.php" > "$WORK/inv-susp.json" || fail "inventory: $(cat "$WORK/inv-susp.json")"; }
frozen_by() { jq -c '.subscriptions[] | select(.name == "example.test") | [.panel_status, (.archive.domains[0].state // null), (.archive.domains[0].frozen_by // null)]' "$WORK/inv-susp.json"; }
restore_refused() {
    local id
    id=$(newId)
    if asPanel "restore-run.php $id --admin archive-restore --subscription example.test --domain example.test --from 1 --into alice@example.test --request $id --folder-guid $(fguid INBOX.Alt)" > "$WORK/susp-restore.txt" 2>&1; then
        fail "an archive restore ran while the subscription was suspended ($1)"
    fi
    grep -q 'not available at the moment' "$WORK/susp-restore.txt" || fail "the restore while suspended ($1) was refused for another reason: $(cat "$WORK/susp-restore.txt")"
}
# The subscription page offers no Archive now while suspended.
no_archive_now() { [ "$(REFUSAL=1 get admin "/modules/relical/index.php/index/job?id=$DOM&domain=example.test&kind=archive" "$WORK/susp-job.html")" = 302 ] || fail "Archive now is offered while suspended ($1)"; }

px "plesk bin subscription --suspend example.test >/dev/null"
inv_now
[ "$(frozen_by)" = '["suspended","frozen",["panel"]]' ] || fail "after subscription --suspend: $(frozen_by)"
no_archive_now --suspend
px "$R archive --domain example.test" > "$WORK/susp-run.json" && fail "an archive run succeeded while the main domain was suspended: $(cat "$WORK/susp-run.json")"
jt "$WORK/susp-run.json" '.[0] | (.ok | not) and .archive.added == 0 and .archive.removal.removed == 0 and (.error | test("frozen"))' \
    || fail "the archive run while the main domain was suspended: $(cat "$WORK/susp-run.json")"
restore_refused --suspend
px "plesk bin site --on example.test >/dev/null"
inv_now
[ "$(frozen_by)" = '["active","active",[]]' ] || fail "after site --on: $(frozen_by)"
ok "subscription --suspend (the main domain alone): frozen by the panel, no Archive now, its run does nothing, restores refused; site --on resumes"

px "plesk bin subscription --webspace-off example.test >/dev/null"
inv_now
[ "$(px "plesk bin subscription --info example.test" | grep -c 'Disabled for incoming mail')" -ge 1 ] || fail "--webspace-off left the mail service on: the step proves nothing"
[ "$(frozen_by)" = '["suspended","frozen",["panel"]]' ] || fail "after --webspace-off: $(frozen_by)"
jt "$WORK/inv-susp.json" '(.subscriptions[] | select(.name == "example.test") | .mail_domains | index("example.test") != null) and ([.skipped[] | select((.guids // []) | index("'"$GUID"'") != null)] == [])' \
    || fail "after --webspace-off the domain is not in mail_domains, or a skipped entry names it: $(jq -c '[(.subscriptions[] | select(.name == "example.test") | .mail_domains), .skipped]' "$WORK/inv-susp.json")"
no_archive_now --webspace-off
px "$R archive --domain example.test" > "$WORK/susp-run.json" && fail "an archive run succeeded while the subscription was suspended: $(cat "$WORK/susp-run.json")"
jt "$WORK/susp-run.json" '.[0] | (.ok | not) and .archive.added == 0 and .archive.removal.removed == 0 and (.error | test("frozen"))' \
    || fail "the archive run while the subscription was suspended: $(cat "$WORK/susp-run.json")"
# Two hourly runs an hour apart (time injected): nothing is copied and the
# archive is frozen, not held.
NOW=$(date +%s)
for t in 0 3700; do
    px "RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$((NOW + t)) $R archive --due" > "$WORK/susp-due.json" || fail "archive --due while suspended: $(cat "$WORK/susp-due.json")"
    jt "$WORK/susp-due.json" '[.[] | select(.unit == "archive" and .archive.added > 0)] == []' || fail "archive --due copied while suspended: $(cat "$WORK/susp-due.json")"
done
px "$R archive-status --domain example.test" | jq -e '.state == "frozen" and .held_since == null' >/dev/null || fail "the archive is not frozen, or is held, while the subscription was suspended: $(px "$R archive-status --domain example.test")"
restore_refused --webspace-off
px "plesk bin subscription --webspace-on example.test >/dev/null"
inv_now
[ "$(frozen_by)" = '["active","active",[]]' ] || fail "after --webspace-on: $(frozen_by)"
# The hourly run evaluates the lifecycle (Archive now does not, 5.8), so
# the freeze the core recorded is lifted there.
px "$R archive --due" > "$WORK/susp-due.json" || fail "archive --due after --webspace-on: $(cat "$WORK/susp-due.json")"
px "$R archive-status --domain example.test" | jq -e '.state == "active" and .held_since == null' >/dev/null || fail "the hourly run after --webspace-on did not lift the freeze: $(px "$R archive-status --domain example.test")"
arun resumed
ok "subscription --webspace-off: Plesk switches mail off too; the archive is frozen by the panel all the same, its run does nothing, two hourly runs an hour apart copy nothing and leave it frozen, not held, restores refused; --webspace-on and the next hourly run resume it, and Archive now runs"

# ---------------------------------------------------------------------------
say "14. a second mail domain, the control interface, end and hold"
# The trial licence allows one domain, so the second mail domain is the
# subdomain sub.example.test with its own mail service and mailbox
# (shop.example.test of plan 9.4 needs a second domain; the move between
# subscriptions needs a second subscription: both are proved on the pilot,
# TEST-PLAN). It is switched on by the administrator, then by the control
# interface, separately.
px "plesk bin site --update sub.example.test -mail_service true >/dev/null 2>&1"
px "plesk bin mail --create shopper@sub.example.test -passwd 'Sh0p-Pass-9876' -mailbox true >/dev/null"
px 'for i in 1 2 3; do printf "From: bob@example.test\r\nTo: shopper@sub.example.test\r\nSubject: order %s\r\n\r\nAn order.\r\n" $i | doveadm save -u shopper@sub.example.test; done'
SUBGUID=$(px "$RR inventory.php" | jq -r '.domains_off[] | select(.name == "sub.example.test") | .guid')
[ -n "$SUBGUID" ] || fail "sub.example.test is not a live domain of the inventory"
# switch <domain GUID> <auto|on|off>: the administrator's switch on the subscription page.
switch() {
    local i f=()
    get admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sw.html" >/dev/null
    for i in 0 1; do
        local g r v
        g=$(grep -o "name=\"guid_$i\" value=\"[^\"]*\"" "$WORK/sw.html" | cut -d'"' -f4)
        r=$(grep -o "name=\"rev_$i\" value=\"[^\"]*\"" "$WORK/sw.html" | cut -d'"' -f4)
        v=$(sed -n "/name=\"switch_$i\"/,/<\/select>/p" "$WORK/sw.html" | grep -o '<option value="[a-z]*" selected' | cut -d'"' -f2)
        [ "$g" = "$1" ] && v=$2
        f+=("guid_$i=$g" "rev_$i=$r" "switch_$i=$v")
    done
    postForm admin "/modules/relical/index.php/index/subscription?id=$DOM" "$WORK/sw.html" relical_form=switches "${f[@]}" hidden= | grep -q '"redirect"' || fail "the administrator's switch $2 for $1"
}
archived_as() { px "$RR inventory.php" | jq -c --arg g "$1" '[.subscriptions[].archive.domains[]? | select(.guid == $g) | [.name, .enabled_by, .frozen_by]][0]'; }
off_as() { px "$RR inventory.php" | jq -c --arg g "$1" '[.domains_off[] | select(.guid == $g) | .off_by][0]'; }
switch "$SUBGUID" on
[ "$(archived_as "$SUBGUID")" = '["sub.example.test",["admin"],[]]' ] || fail "the administrator's On for sub.example.test: $(archived_as "$SUBGUID")"
ajob sub1 archive sub.example.test
jt "$WORK/job-sub1.json" '.result[] | select(.unit == "archive") | .ok and .archive.added == 3 and .archive.alarms == []' || fail "Archive now for sub.example.test: $(cat "$WORK/job-sub1.json")"
AID2=$(jq -r '.result[] | select(.unit == "archive") | .archive.id' "$WORK/job-sub1.json")
[ "$AID2" != "$AID" ] || fail "sub.example.test got example.test's archive"
switch "$SUBGUID" auto
[ "$(off_as "$SUBGUID")" = '[]' ] || fail "Automatic for sub.example.test did not switch it off: $(off_as "$SUBGUID")"
ok "sub.example.test (mail service on, shopper@ with 3 messages): the administrator's On archives it into its own archive $AID2 (3 messages); Automatic switches it off again"

# The control interface, with a secret key bound to the caller's address.
API_KEY=$(px 'plesk bin secret_key --create -ip-address 127.0.0.1 -description relical-docker-test')
SUB=$(px "plesk db -Ne \"select id from domains where name='sub.example.test'\"")
api info key info
jt "$WORK/api-info.json" '.ok and .api_version == 1 and .server_id == "plesk.example.test" and .plan_item == "relical-mail"' || fail "info: $(cat "$WORK/api-info-response.xml")"
# The envelope, byte for byte: the fixture pins it (contract 7b.1).
X=$ROOT/panels/plesk/tests/fixtures/contract/api/plesk-xml
diff "$X/relical-info-request.xml" "$WORK/api-info-request.xml" || fail "the info request differs from its fixture"
# The fixture pins 0.3.0's stamp (0.3.0-1); a later package answers with
# its own (PKG_VERSION-PKG_RELEASE from its meta.xml), the rest unchanged.
grep -qF '&quot;extension_version&quot;:&quot;0.3.0-1&quot;' "$X/relical-info-response.xml" || fail "the info fixture no longer pins extension_version 0.3.0-1"
sed "s/&quot;extension_version&quot;:&quot;0\.3\.0-1&quot;/\&quot;extension_version\&quot;:\&quot;$PKG_VERSION-$PKG_RELEASE\&quot;/" "$X/relical-info-response.xml" > "$WORK/info-response-expected.xml"
diff "$WORK/info-response-expected.xml" "$WORK/api-info-response.xml" || fail "Plesk's info envelope differs from the fixture"
api cust-info cust info
diff "$X/relical-info-customer-response.xml" "$WORK/api-cust-info-response.xml" || fail "a customer's call is not refused with 1006 as the fixture pins it"
api cust-enable cust archive-enable "subscription_id=$DOM" "domain_id=$SUB"
grep -q '<errcode>1006</errcode>' "$WORK/api-cust-enable-response.xml" || fail "a customer's archive-enable was not refused with 1006"
[ "$(off_as "$SUBGUID")" = '[]' ] || fail "a customer's refused call changed the domain"
api sget key subscription-get "subscription_id=$DOM" request_id=i4-sget
jt "$WORK/api-sget.json" '.ok and ([.subscription.domains[] | .name] | sort == ["example.test", "sub.example.test"]) and ([.subscription.domains[] | select(.name == "sub.example.test") | .mail and .archive == "off"] == [true])' \
    || fail "subscription-get: $(cat "$WORK/api-sget.json")"
LA0=$(px "plesk db -Ne 'select coalesce(max(id), 0) from log_actions'")
api en1 key archive-enable "subscription_id=$DOM" "domain_id=$SUB" request_id=i4-enable-1
jt "$WORK/api-en1.json" '.ok and .request.changed and .archive.on and .archive.enabled_by == ["api"] and .archive.archive_id == "'"$AID2"'" and .overridden == false' \
    || fail "archive-enable: $(cat "$WORK/api-en1.json")"
api en2 key archive-enable "subscription_id=$DOM" "domain_id=$SUB" request_id=i4-enable-2
jt "$WORK/api-en2.json" '.ok and (.request.changed | not) and .archive.on' || fail "a repeated archive-enable: $(cat "$WORK/api-en2.json")"
[ "$(archived_as "$SUBGUID")" = '["sub.example.test",["api"],[]]' ] || fail "archive-enable did not reach the inventory: $(archived_as "$SUBGUID")"
px "plesk db -Ne \"select count(*) from log_actions where id > $LA0 and action_name = 'ext_relical_relical_archive_enabled' and object_id = $SUB\"" | grep -qx 1 \
    || fail "archive-enable is not in Plesk's Action Log once"
ok "control interface with a secret key: info (envelope as the fixture), subscription-get, archive-enable (its own archive $AID2, changed) and again (changed false), in the Action Log once; a customer's login gets 1006 and changes nothing"

# A rename keeps the domain's GUID and id, and its archive.
px "plesk bin subdomain --update sub -domain example.test -new_name shop >/dev/null"
[ "$(archived_as "$SUBGUID")" = '["shop.example.test",["api"],[]]' ] || fail "after the rename: $(archived_as "$SUBGUID")"
[ "$(px "plesk db -Ne \"select id from domains where name='shop.example.test'\"")" = "$SUB" ] || fail "the renamed domain has another id"
px 'printf "From: bob@example.test\r\nTo: shopper@shop.example.test\r\nSubject: order 4\r\n\r\nAn order after the rename.\r\n" | doveadm save -u shopper@shop.example.test'
ajob shop1 archive shop.example.test
jt "$WORK/job-shop1.json" '.result[] | select(.unit == "archive") | .ok and .archive.id == "'"$AID2"'" and .archive.domain == "shop.example.test" and .archive.new_contents == 1' \
    || fail "Archive now after the rename: $(cat "$WORK/job-shop1.json")"
api get-renamed key archive-get "subscription_id=$DOM" "domain_id=$SUB"
jt "$WORK/api-get-renamed.json" '.ok and .domain.name == "shop.example.test" and .domain.guid == "'"$SUBGUID"'" and .archive.archive_id == "'"$AID2"'"' || fail "archive-get after the rename: $(cat "$WORK/api-get-renamed.json")"
ok "sub.example.test renamed shop.example.test: same GUID and id, still archived by the API, Archive now continues archive $AID2 (1 new message)"

api fr key archive-freeze "subscription_id=$DOM" "domain_id=$SUB"
jt "$WORK/api-fr.json" '.ok and .request.changed and .archive.frozen_by == ["api"]' || fail "archive-freeze: $(cat "$WORK/api-fr.json")"
[ "$(archived_as "$SUBGUID")" = '["shop.example.test",["api"],["api"]]' ] || fail "the freeze is not in the inventory: $(archived_as "$SUBGUID")"
api unfr key archive-unfreeze "subscription_id=$DOM" "domain_id=$SUB"
jt "$WORK/api-unfr.json" '.ok and .request.changed and .archive.frozen_by == []' || fail "archive-unfreeze: $(cat "$WORK/api-unfr.json")"
api usage key usage
jt "$WORK/api-usage.json" '.ok' || fail "usage: $(cat "$WORK/api-usage.json")"
api usage-sub key usage "subscription_id=$DOM"
jt "$WORK/api-usage-sub.json" '.ok' || fail "usage of the subscription: $(cat "$WORK/api-usage-sub.json")"
ok "archive-freeze (frozen by the API in the inventory), archive-unfreeze, usage of the server and of the subscription"

# The mail unit leaves an archived domain to its archive where the scope
# backs mail up; ended, the domain is backed up again. example.test is
# switched On by the administrator first, so scope all keeps archiving it.
switch "$GUID" on
get admin "$SETTINGS" "$WORK/admin14.html" >/dev/null
post admin $SETTINGS "$WORK/admin14.html" "$FORM" | grep -q '"redirect"' || fail "saving scope all"
px "$R backup --subscription example.test --unit mail" > "$WORK/b14a.json" || fail "mail backup: $(cat "$WORK/b14a.json")"
jt "$WORK/b14a.json" '.[0] | .ok and (.mailboxes // 0) == 0 and (.note | test("left to their email archive: example.test, shop.example.test"))' || fail "the mail unit while both domains are archived: $(cat "$WORK/b14a.json")"
api end key archive-end "subscription_id=$DOM" "domain_id=$SUB" request_id=i4-end
jt "$WORK/api-end.json" '.ok and .request.changed and (.archive.on | not) and .archive.sources.api == "ended"' || fail "archive-end: $(cat "$WORK/api-end.json")"
[ "$(off_as "$SUBGUID")" = '["api"]' ] || fail "archive-end is not in the inventory: $(off_as "$SUBGUID")"
# Held after two validated inventories an hour apart (time injected into
# the hourly run's own command line).
NOW=$(date +%s)
for t in 0 3700; do
    px "RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$((NOW + t)) $R archive --due" > "$WORK/due14.json" || fail "archive --due: $(cat "$WORK/due14.json")"
done
api held key archive-get "subscription_id=$DOM" "domain_id=$SUB"
jt "$WORK/api-held.json" '.ok and .archive.core_state == "held" and .held_archive.id == "'"$AID2"'" and .held_archive.purge_due != null' || fail "archive-get after two inventories: $(cat "$WORK/api-held.json")"
px "$R archive-list --held" | jq -e --arg a "$AID2" '[.[] | select(.archive == $a and .held_reason == "off")] | length == 1' >/dev/null || fail "archive-list --held does not list $AID2"
px "$R archive-purge --archive $AID2 --dry-run" > "$WORK/purge14.json"
jt "$WORK/purge14.json" '(.would_purge | not) and ([.guards[] | select(.guard == "held-past-hold" and (.ok | not))] | length == 1)' || fail "the purge dry run before the hold period: $(cat "$WORK/purge14.json")"
px "$R archive-purge --archive $AID2 --confirm shop.example.test" > "$WORK/purge14-real.json" 2>&1 && fail "a purge before the hold period ran: $(cat "$WORK/purge14-real.json")"
docker exec "$SFTP" test -d "/home/u000000-sub1/relical/_archive/$AID2" || fail "the refused purge removed the repository"
px "$R backup --subscription example.test --unit mail" > "$WORK/b14b.json" || fail "mail backup: $(cat "$WORK/b14b.json")"
jt "$WORK/b14b.json" '.[0] | .ok and .mailboxes == 1 and (.note | test("left to their email archive: example.test$"))' || fail "the mail unit after archive-end does not back shop.example.test up again: $(cat "$WORK/b14b.json")"
ok "scope all: the mail unit leaves both archived domains to their archives; archive-end, then two hourly runs an hour apart hold $AID2 (archive-get answers held_archive), a purge before the hold period is refused and the repository stays, and the mail unit backs shop.example.test up again"

# ---------------------------------------------------------------------------
say "15. what only the whole product shows: SSH sessions, inventory time, Dovecot 2.4 forms, an unlimited mailbox"
# SSH sessions the SFTP container accepted (its sshd logs each one).
sessions() { docker logs "$SFTP" 2>&1 | grep -c 'Accepted publickey for u000000-sub1' || true; }
px 'printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: one more\r\n\r\nOne more message.\r\n" | doveadm save -u alice@example.test'
N0=$(sessions)
arun sessions
[ "$(afact sessions new_contents)" = 1 ] || fail "the run for the session count uploaded $(afact sessions new_contents) contents, not 1"
N1=$(sessions)
id=$(arestore sessions "--folder-guid $(fguid INBOX)" --admin)
N2=$(sessions)
[ $((N1 - N0)) -ge 1 ] && [ $((N2 - N1)) -ge 1 ] || fail "no SSH session was counted ($N0, $N1, $N2)"
ok "SSH sessions on the SFTP container: $((N1 - N0)) for one Archive now with one new message, $((N2 - N1)) for one restore of a folder"

# The inventory's time on this server (one subscription, two mail domains),
# from the command line as the core runs it; and no line in panel.log.
T_INV=""
for _ in 1 2 3; do
    L=$(plog_lines)
    t0=$(date +%s%N)
    px "$RR inventory.php" > /dev/null || fail "inventory.php"
    t1=$(date +%s%N)
    plog_same "$L" "an inventory run"
    T_INV="$T_INV $(( (t1 - t0) / 1000000 ))"
done
for ms in $T_INV; do [ "$ms" -lt 30000 ] || fail "an inventory took $ms ms (the plan's ceiling is 30 s)"; done
ok "inventory.php took$(printf ' %s ms' $T_INV) (three runs) and added nothing to panel.log"

# The doveadm forms of the archive pipeline on Plesk's Dovecot 2.4, with
# section 9 (a copy keeps the GUID; storageid names the file; open fact
# O9), on a throwaway mailbox of its own, removed afterwards.
docker cp "$ROOT/core/tests/e2e/dovecot-forms.sh" "$P:/root/dovecot-forms-checks.sh"
docker cp "$ROOT/panels/plesk/tests/docker/dovecot-forms.sh" "$P:/root/dovecot-forms.sh"
px 'bash /root/dovecot-forms.sh --inside' > "$WORK/forms.txt" 2>&1 || { cat "$WORK/forms.txt"; fail "the Dovecot forms on Plesk's Dovecot 2.4"; }
grep -q '^DOVECOT FORMS PASS on 2\.4\.' "$WORK/forms.txt" || { cat "$WORK/forms.txt"; fail "the Dovecot forms did not pass on 2.4"; }
grep -qx "ok   the copy keeps the message's GUID" "$WORK/forms.txt" && grep -qx 'ok   storageid names exactly one file of the copy'"'"'s folder' "$WORK/forms.txt" \
    || { cat "$WORK/forms.txt"; fail "the forms' section 9 did not run"; }
px "plesk bin mail --remove forms@example.test >/dev/null"
ok "$(tail -n 1 "$WORK/forms.txt"), section 9 included ($(grep '^obs  copy: guid, storageid:' "$WORK/forms.txt" | cut -c6-)); the throwaway mailbox is removed"

# A Plesk mailbox with an unlimited quota (open fact O6): Dovecot reports
# the limit as "-", which is no limit, and an archive restore into it runs.
px "plesk bin subscription_settings --update example.test -mbox_quota -1 >/dev/null && plesk bin mail --update alice@example.test -mbox_quota -1 >/dev/null"
[ "$(px "doveadm -f tab quota get -u alice@example.test" | awk -F'\t' '$2 == "STORAGE" {print $4}')" = - ] || fail "an unlimited Plesk mailbox: $(px 'doveadm -f tab quota get -u alice@example.test')"
id=$(arestore unlimited "--folder-guid $(fguid INBOX.Alt)" --admin)
ok "an unlimited Plesk mailbox: Dovecot's STORAGE limit is '-', and an archive restore into it runs ($(jq -r '.result.messages' "$WORK/ar-unlimited.json") messages)"

# The steps after this one expect example.test archived by the plan item
# alone, one subdomain named sub and a subscription that follows its plan
# (switching the subdomain's mail on in step 14 locked it): the
# administrator's switch goes back to Automatic, the subdomain gets its
# name back and the subscription is unlocked.
switch "$GUID" auto
px "plesk bin subdomain --update shop -domain example.test -new_name sub >/dev/null"
px "plesk bin subscription --unlock-subscription example.test >/dev/null"

# ---------------------------------------------------------------------------
say "16. a subscription without web hosting"
# A mail-only customer: hosting type "none". Plesk throws "Site without
# PhysicalHosting cannot be Webspace" from pm_Domain::getHomePath() and
# getSysUserLogin() for such a webspace, which stopped 0.2.0's inventory.
# The trial licence allows one domain, so the test subscription itself has
# its web hosting switched off here, after every step that needs it. Plesk
# refuses that while the subscription has sites, so the subdomain goes first.
L9=$(px 'wc -l < /var/log/plesk/panel.log')
# The plan items for the plan-items check below go on now: once web hosting
# is off, Plesk refuses to sync the plan (which has physical hosting) onto
# the subscription ("It is impossible to change hosting type when editing a
# plan"), and the subscription keeps the items it had.
for item in relical-mail relical-web; do
    px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:$item >/dev/null"
done
px "plesk bin subscription --sync-subscription example.test >/dev/null"
px "plesk bin subdomain --remove sub -domain example.test >/dev/null"
# With web hosting and no additional domain, Plesk answers the inventory's
# site read by parent-id with no result at all (F58), and the webspace's
# statistics count no subdomain and one domain; the subscription is still
# listed, with its files (task I4 found the inventory leaving it out).
rpcfix parent-none-hosted inventory-site-get-parent-none
rpcfix stat-hosted inventory-webspace-get-stat
px "$RR inventory.php" > "$WORK/inv-nosub.json" || fail "inventory without additional domains: $(cat "$WORK/inv-nosub.json")"
jt "$WORK/inv-nosub.json" '[.subscriptions[] | select(.name == "example.test") | .features | index("files") != null] == [true] and .skipped == []' \
    || fail "a subscription without additional domains is not listed with its files: $(cat "$WORK/inv-nosub.json")"
px "plesk bin subscription --update example.test -hosting false >/dev/null"
[ "$(px "plesk db -Ne \"select htype from domains where id=$DOM\"")" = none ] || fail "web hosting is still on for example.test"
rpcfix parent-none-nohost inventory-site-get-parent-none
rpcfix stat-nohost inventory-webspace-get-stat
px 'test ! -e /var/www/vhosts/example.test && ! getent passwd exampleuser >/dev/null' || fail "the webspace or its system user is still there"
px 'printf "%s\n" "<?php" "pm_Loader::registerAutoload();" "try { pm_Domain::getByDomainId((int) \$argv[1])->getHomePath(); echo \"no exception\"; } catch (Throwable \$e) { echo \$e->getMessage(); }" > /tmp/zz-home.php'
px "/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /tmp/zz-home.php $DOM; rm /tmp/zz-home.php" | grep -q 'Site without PhysicalHosting cannot be Webspace' || fail "getHomePath() no longer throws for a webspace without hosting: the step proves nothing"
px "doveadm fetch -u alice@example.test hdr.subject mailbox INBOX ALL" | grep -q 'second message' || fail "mail did not survive switching web hosting off"
ok "web hosting off for example.test (hosting type none, no webspace or system user, getHomePath() throws); its mail is still there; the site read by parent-id and the webspace statistics answer as recorded, with web hosting and without"

# Plesk keeps the database example_wp when hosting goes off; it is still
# backed up (a dump needs no home), so example.test is listed for mail and db.
NOHOST='"name":"example.test","renamed_from":"[^"]*","sys_user":"","uid":0,"gid":0,"home":"","features":\["mail","db"\],"mail_domains":\["example.test"\],"files":\[\],"file_excludes":\[[^]]*\],"databases":\[{"type":"mysql","name":"example_wp"}\]'
px "$RR inventory.php" > "$WORK/inv-nohost.json" || fail "inventory without web hosting: $(cat "$WORK/inv-nohost.json")"
grep -q "$NOHOST" "$WORK/inv-nohost.json" || fail "scope all: example.test is not listed for mail and its database: $(cat "$WORK/inv-nohost.json")"
if grep -q '"reason":"website files\|"invalid":true' "$WORK/inv-nohost.json"; then fail "a note or failure for a subscription that simply has no web hosting: $(cat "$WORK/inv-nohost.json")"; fi
px '/usr/local/lib/relical/relical -config /etc/relical/config.json inventory' > "$WORK/core-nohost.json" || fail "the core cannot read the inventory without web hosting"
grep -q '"name": "example.test"' "$WORK/core-nohost.json" && ! grep -q '"invalid": true' "$WORK/core-nohost.json" || fail "the core did not accept example.test without hosting: $(cat "$WORK/core-nohost.json")"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\$argv[1], \$argv[2]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
setting scope plan-items
px "$RR inventory.php" > "$WORK/inv-nohost-plan.json" || fail "plan-items inventory without web hosting: $(cat "$WORK/inv-nohost-plan.json")"
# In scope plan-items relical-web gives the database, and relical-mail
# archives the mail instead of backing it up.
NOHOST_PLAN=${NOHOST/'"features":\["mail","db"\]'/'"features":\["db"\]'}
[ "$NOHOST_PLAN" != "$NOHOST" ] || fail "the plan-items pattern was not derived"
grep -q "$NOHOST_PLAN" "$WORK/inv-nohost-plan.json" || fail "scope plan-items with relical-mail and relical-web: example.test is not listed for its database: $(cat "$WORK/inv-nohost-plan.json")"
grep -q '"enabled_by":\["plan"\]' "$WORK/inv-nohost-plan.json" || fail "scope plan-items without web hosting: example.test is not archived: $(cat "$WORK/inv-nohost-plan.json")"
setting scope all
px 'rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
ok "inventory, scope all (mail and example_wp) and plan-items (relical-mail and relical-web: example_wp, and the mail archived): example.test without home, system user or files, and no note; the core accepts it"

# The earlier files snapshot is the newest one the repository holds: the
# backups since step 6 (step 7's "Run everything now" among them) applied
# retention, one snapshot a day per tag set, which forgets the older files
# snapshots of today, FILES2 among them. restic lists the oldest first.
FILES9=$(px '/usr/local/lib/relical/relical -config /etc/relical/config.json snapshots --subscription example.test --unit files' | grep -o '"id": *"[0-9a-f]*"' | tail -n 1 | grep -o '[0-9a-f]\{8,\}' | cut -c1-8)
[ -n "$FILES9" ] || fail "no files snapshot of example.test is left for step 9"
px 'plesk bin extension --exec relical cli.php backup --subscription example.test' > "$WORK/backup-nohost.json" || { cat "$WORK/backup-nohost.json"; fail "backup without web hosting"; }
grep -q '"unit": "mail"' "$WORK/backup-nohost.json" && grep -q '"database": "example_wp"' "$WORK/backup-nohost.json" || { cat "$WORK/backup-nohost.json"; fail "no mail or database result without web hosting"; }
if grep -q '"ok": false\|"unit": "files"' "$WORK/backup-nohost.json"; then cat "$WORK/backup-nohost.json"; fail "a failed result, or files, without web hosting"; fi
MAIL3=$(snap mail "$WORK/backup-nohost.json"); DB3=$(snap db "$WORK/backup-nohost.json")
[ -n "$MAIL3" ] && [ "$MAIL3" != "$MAIL2" ] || fail "the mail backup without web hosting made no new snapshot"
[ -n "$DB3" ] && [ "$DB3" != "$DB2" ] || fail "the database backup without web hosting made no new snapshot"
px 'doveadm expunge -u alice@example.test mailbox INBOX ALL'
asPanel "restore-run.php $(newId) restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAIL3 --folder INBOX" > "$WORK/r-nohost.json" \
    || fail "mail restore without web hosting: $(cat "$WORK/r-nohost.json")"
px "doveadm fetch -u alice@example.test hdr.subject mailbox 'INBOX.Restored * $MAIL3.INBOX' ALL" | grep -q 'second message' || fail "the mail restored without web hosting is not there"
ID=$(newId)
if asPanel "restore-run.php $ID --admin restore --subscription example.test --unit files --snapshot $FILES9" >/dev/null 2>&1; then fail "a files restore without web hosting ran"; fi
asPanel "restore-result.php $ID" | grep -q 'nowhere to restore to' || fail "the refused files restore does not say why: $(asPanel "restore-result.php $ID")"
ID=$(newId)
if asPanel "restore-run.php $ID --admin restore --subscription example.test --unit db --database example_wp --snapshot $DB3" >/dev/null 2>&1; then fail "a database restore without web hosting ran"; fi
asPanel "restore-result.php $ID" | grep -q 'nowhere to restore to' || fail "the refused database restore does not say why: $(asPanel "restore-result.php $ID")"
px "/usr/local/lib/relical/relical -config /etc/relical/config.json ls --subscription example.test --snapshot $FILES9" > "$WORK/ls-nohost.json" \
    || fail "the earlier files snapshot cannot be listed without web hosting: $(cat "$WORK/ls-nohost.json")"
grep -q '"path": "/var/www/vhosts/example.test"' "$WORK/ls-nohost.json" && grep -q '"name": "httpdocs"' "$WORK/ls-nohost.json" \
    || fail "the earlier files snapshot is not listed from its own path: $(cat "$WORK/ls-nohost.json")"
ok "mail $MAIL3 and database $DB3 backed up, no files; the earlier files snapshot $FILES9 is still listed; INBOX restored into INBOX.Restored <date> $MAIL3.INBOX; files and database restores are refused (nowhere to restore to)"

login admin admin
login cust1 cust
for who in admin cust; do
    [ "$(get $who "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/$who-nohost.html")" = 200 ] || fail "$who: restore index without web hosting"
    grep -q 'Restore mail' "$WORK/$who-nohost.html" && grep -q 'has no web hosting' "$WORK/$who-nohost.html" || fail "$who: the restore index does not offer mail and say there is no web hosting"
    grep -q 'Website files</h3>\|Databases</h3>' "$WORK/$who-nohost.html" && fail "$who: the restore index still offers files or databases"
    for screen in files database; do
        [ "$(get $who "/modules/relical/index.php/restore/$screen?dom_id=$DOM&snapshot=$FILES9" "$WORK/$who-$screen.html")" = 200 ] || fail "$who: the $screen screen without web hosting"
        grep -q 'has no web hosting, so there is no home directory' "$WORK/$who-$screen.html" || fail "$who: the $screen screen does not say there is no web hosting"
    done
    [ "$(get $who "/modules/relical/index.php/restore/mail?dom_id=$DOM" "$WORK/$who-mail.html")" = 200 ] && grep -q 'alice@example.test' "$WORK/$who-mail.html" || fail "$who: the mail screen without web hosting"
done
[ "$(get admin "$SETTINGS" "$WORK/admin-nohost.html")" = 200 ] && grep -q 'example.test' "$WORK/admin-nohost.html" || fail "the settings page without web hosting"
if px "tail -n +$((L9 + 1)) /var/log/plesk/panel.log | grep -i 'fatal\|warning\|exception' | grep -i relical | grep -v 'Permission denied'" > "$WORK/panel-errors9.txt"; then
    cat "$WORK/panel-errors9.txt"; fail "panel.log has PHP errors from the extension in step 9"
fi
ok "admin and customer: the restore index offers mail and says there is no web hosting; the files and database screens say so plainly; mail screen and settings page open; no PHP error in panel.log"


# An archive-only subscription: with relical-web taken off the
# subscription itself (Plesk will not sync a plan with hosting onto it),
# only relical-mail is left, so in scope plan-items it has no backup
# feature and its main domain is archived; Archive now runs for it.
px "plesk bin subscription --remove-custom-plan-item example.test -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-web >/dev/null"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\$argv[1], \$argv[2]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
setting scope plan-items
px "$RR inventory.php" > "$WORK/inv-archive-only.json" || fail "inventory of the archive-only subscription: $(cat "$WORK/inv-archive-only.json")"
jt "$WORK/inv-archive-only.json" '.subscriptions[] | select(.name == "example.test") | .features == [] and .home == "" and ([.archive.domains[] | [.name, .enabled_by]] == [["example.test", ["plan"]]])' \
    || fail "the archive-only subscription: $(jq -c '.subscriptions' "$WORK/inv-archive-only.json")"
px 'printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: archive only\r\n\r\nMail of an archive-only subscription.\r\n" | doveadm save -u alice@example.test'
arun archive-only
[ "$(afact archive-only new_contents)" = 1 ] || fail "Archive now for the archive-only subscription uploaded $(afact archive-only new_contents) contents, not 1"
setting scope all
px 'rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
ok "an archive-only subscription (no web hosting, only relical-mail): no backup feature, its main domain archived by the plan, and Archive now runs for it"

# ---------------------------------------------------------------------------
say "17. install edge cases"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\"sftp_port\", \$argv[1]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
px '/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php 0'
before=$(px 'stat -c %Y /etc/relical/config.json')
if px 'plesk bin extension --exec relical post-install.php' > "$WORK/bad-install.txt" 2>&1; then fail "post-install accepted invalid settings"; fi
grep -q 'installation failed: the saved settings cannot be used: Storage Box port must be between 1 and 65535; nothing was changed' "$WORK/bad-install.txt" || fail "invalid settings: $(cat "$WORK/bad-install.txt")"
[ "$(px 'stat -c %Y /etc/relical/config.json')" = "$before" ] || fail "config.json changed although post-install stopped"
px '/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php 2222; rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
PRE=$(px 'sha256sum < /etc/relical/config.json.pre-0.3.0')
px 'plesk bin extension --exec relical post-install.php upgrade 0.3.0' | grep -q 'Relical: done' || fail "post-install upgrade run"
[ "$(px 'stat -c %a:%U /etc/relical/panel-settings.json')" = 600:root ] || fail "the settings mirror is not 0600 root"
px 'grep -q "\"sftp_user\": \"u000000-sub1\"" /etc/relical/panel-settings.json' || fail "the settings mirror does not hold the saved settings"
[ "$(px 'sha256sum < /etc/relical/config.json.pre-0.3.0')" = "$PRE" ] || fail "a re-run of the upgrade replaced the 0.2.x configuration kept by step 9 with one written by 0.3.0"
ok "invalid saved settings stop post-install before anything changes; a re-run as upgrade finishes, mirrors the settings and keeps config.json.pre-0.3.0"

# Open fact O7: where relical-mail stays when the extension is removed
# and installed again. It is on the service plan and, since step 16, on
# the locked subscription itself. (An add-on plan cannot be given a hook
# plan item without Plesk's own form: TEST-PLAN.)
places() { printf 'plan %s, subscription %s' "$(px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -c 'relical-mail$' || true)" "$(px "plesk bin subscription --show-custom-plan-items example.test" | grep -c 'relical-mail$' || true)"; }
[ "$(places)" = 'plan 1, subscription 1' ] || fail "relical-mail before the removal: $(places)"
px 'touch /usr/local/lib/relical/local-note.txt'
px 'plesk bin extension -u relical' > "$WORK/uninstall.txt" 2>&1 || { cat "$WORK/uninstall.txt"; fail "uninstall"; }
PLACES_REMOVED=$(places)
px 'test -e /usr/local/lib/relical/local-note.txt && test ! -e /usr/local/lib/relical/relical && test ! -e /etc/systemd/system/relical-backup.timer' \
    || fail "removal did not keep the foreign file or left Relical's files"
px 'test -d /etc/relical/keys && test -d /var/lib/relical' || fail "removal deleted the keys or state"
px 'test -f /etc/relical/panel-settings.json && test -f /etc/relical/config.json' || fail "removal deleted the settings mirror or the configuration"
ok "removal keeps a foreign file in /usr/local/lib/relical, removes the units and binaries, keeps keys, state and the settings mirror"

# Plesk drops pm_Settings with the extension; installing it again puts
# them back from the mirror before anything else. `plesk bin extension -i`
# prints none of the installer's steps, so the settings are read back
# through the SDK: first without the mirror (they are gone), then with it.
settingsNow() {
    px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "echo pm_Settings::get(\"sftp_user\"), \"/\", pm_Settings::get(\"sftp_port\");" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-get.php'
    px '/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-get.php; rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-get.php'
}
config=$(px 'sha256sum /etc/relical/config.json')
px 'mv /etc/relical/panel-settings.json /root/panel-settings.json'
px 'plesk bin extension -i /root/relical.zip' > "$WORK/reinstall.txt" 2>&1 || { cat "$WORK/reinstall.txt"; fail "install without the mirror"; }
[ "$(settingsNow)" = "/" ] || fail "the settings outlived the removal: '$(settingsNow)'"
px 'test ! -e /etc/relical/panel-settings.json' || fail "an install without settings wrote a settings mirror"
px 'plesk bin extension -u relical' > "$WORK/uninstall2.txt" 2>&1 || { cat "$WORK/uninstall2.txt"; fail "the second removal"; }
px 'mv /root/panel-settings.json /etc/relical/panel-settings.json'
px 'plesk bin extension -i /root/relical.zip' > "$WORK/reinstall.txt" 2>&1 || { cat "$WORK/reinstall.txt"; fail "reinstall"; }
got=$(settingsNow)
[ "$got" = "u000000-sub1/2222" ] || fail "the settings after the reinstall are '$got'"
[ "$(px 'sha256sum /etc/relical/config.json')" = "$config" ] || fail "the reinstall rendered another configuration from the restored settings"
px 'systemctl is-enabled relical-backup.timer relical-archive.timer relical-escrow.timer >/dev/null' || fail "the timers are not enabled after the reinstall"
# Pinned (O7): the removal takes relical-mail off the service plan and
# off the locked subscription, and installing the extension again puts it
# back on neither (the rollback runbook re-adds it by hand).
[ "$PLACES_REMOVED" = 'plan 0, subscription 0' ] || fail "relical-mail after the removal: $PLACES_REMOVED"
[ "$(places)" = 'plan 0, subscription 0' ] || fail "relical-mail after installing again: $(places)"
px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-mail >/dev/null"
ok "open fact O7: the removal takes relical-mail off the service plan and off the locked subscription; installing again puts it back on neither (put back on the plan by hand for the rollback)"
ok "removal drops the settings in Plesk; a reinstall restores them from the mirror, renders the same configuration and enables the timers"

# ---------------------------------------------------------------------------
say "18. rollback to 0.2.2 (README, Rolling back to 0.2.2)"
# The runbook's steps in order, then: a 0.2.2 backup runs, the archive
# repositories under _archive/ are untouched, and the archive's state on
# the server stays for a return to 0.3.0.
ARCH0=$(docker exec "$SFTP" sh -c 'cd /home/u000000-sub1/relical/_archive && find . -type f -exec sha256sum {} + | sort')
[ -n "$ARCH0" ] || fail "there is no archive repository to keep"
STATE0=$(px 'cd /etc/relical && find keys/archive subscriptions domains -type f -exec sha256sum {} + | sort; find /var/lib/relical/archive -maxdepth 1 | sort')
# 1. Where the plan item is.
px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -q 'relical-mail$' || fail "relical-mail is not on the service plan before the rollback"
# 2. The archive and escrow timers.
px 'systemctl disable --now relical-archive.timer relical-escrow.timer' >/dev/null 2>&1
# 3. 0.2.2 over 0.3.0.
if px 'plesk bin extension -i /root/relical-0.2.2.zip' > "$WORK/rollback-install.txt" 2>&1; then
    OVER="installed over 0.3.0"
else
    # Plesk refused the lower version: the runbook's other way.
    OVER="refused over 0.3.0 ($(tr '\n' ' ' < "$WORK/rollback-install.txt" | cut -c1-160)), so removed and installed"
    px 'plesk bin extension -u relical' >/dev/null 2>&1 || fail "removing 0.3.0 for the rollback"
    px 'plesk bin extension -i /root/relical-0.2.2.zip' > "$WORK/rollback-install2.txt" 2>&1 || { cat "$WORK/rollback-install2.txt"; fail "installing 0.2.2 after the removal"; }
    px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name urn:ext:relical:plan-item-sdk:relical-mail >/dev/null"
fi
px '/usr/local/lib/relical/relical version' | grep -q '"version": "0.2.2"' || fail "the core after the rollback: $(px '/usr/local/lib/relical/relical version')"
# 4. The 0.2.x configuration back, then the settings saved once.
px 'cp /etc/relical/config.json.pre-0.3.0 /etc/relical/config.json'
login admin admin
[ "$(get admin /modules/relical/index.php "$WORK/admin-rollback.html")" = 200 ] || fail "the 0.2.2 settings page after the rollback"
post admin /modules/relical/index.php/index/index "$WORK/admin-rollback.html" "$FORM" | grep -q '"redirect"' || fail "saving the settings in 0.2.2 after the rollback"
px 'grep -q "\"archive_repository\"\|\"archive\":" /etc/relical/config.json' && fail "the configuration after the rollback is still 0.3.0's"
# 5. The four units 0.2.2 does not install.
px 'rm /etc/systemd/system/relical-archive.service /etc/systemd/system/relical-archive.timer /etc/systemd/system/relical-escrow.service /etc/systemd/system/relical-escrow.timer && systemctl daemon-reload'
px 'systemctl is-enabled relical-backup.timer relical-check.timer >/dev/null' || fail "the backup timers after the rollback"
[ "$(px "plesk bin custom_plan_items --list" | grep -A6 '^Item name: urn:ext:relical:plan-item-sdk:relical-mail$' | sed -n 's/^Item hint: //p')" = 'Mail backup (Relical)' ] || fail "the plan item's label after the rollback"
px "plesk bin service_plan --show-custom-plan-items 'Default Domain'" | grep -q 'relical-mail$' || fail "relical-mail left the service plan in the rollback"
px 'plesk bin extension --exec relical cli.php backup --subscription example.test' > "$WORK/b-rollback.json" || { cat "$WORK/b-rollback.json"; fail "a backup with 0.2.2 after the rollback"; }
if grep -q '"ok": false' "$WORK/b-rollback.json"; then cat "$WORK/b-rollback.json"; fail "a unit failed after the rollback"; fi
grep -q '"unit": "mail"' "$WORK/b-rollback.json" || fail "0.2.2 did not back the mail up after the rollback"
[ "$(docker exec "$SFTP" sh -c 'cd /home/u000000-sub1/relical/_archive && find . -type f -exec sha256sum {} + | sort')" = "$ARCH0" ] || fail "the rollback changed an archive repository"
[ "$(px 'cd /etc/relical && find keys/archive subscriptions domains -type f -exec sha256sum {} + | sort; find /var/lib/relical/archive -maxdepth 1 | sort')" = "$STATE0" ] || fail "the rollback changed the archive's state on the server"
ok "rollback: 0.2.2 $OVER; config.json.pre-0.3.0 back and saved once; the four archive units gone; the plan item reads 'Mail backup (Relical)' on its plan; a 0.2.2 backup with mail runs; _archive/ and the archive's state untouched"

say "summary"
echo "Relical screens and forms opened: $(wc -l < "$WORK/screens.txt"); lines they added to panel.log: $(awk -F'\t' '{s += $1} END {print s + 0}' "$WORK/screens.txt"), none of them an ERR line other than a message the page showed or an expected refusal"
say "PASS"
