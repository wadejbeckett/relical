#!/usr/bin/env bash
#
# Docker Plesk test for the Relical extension (plan Task 10).
#
# Starts the official plesk/plesk image and an atmoz/sftp container that
# stands in for the Storage Box (user u000000-sub1, port 2222), installs
# dist/relical-<version>.zip, sets the destination through the settings
# form, pins the host key, backs up mail, files, a database and the Plesk
# configuration, deletes the data, restores it the way the customer screens
# do, and checks the HTTP side with admin and customer sessions made with
# `plesk login`. Everything uses example.test names; nothing leaves the
# workstation except the image's own apt request for openssh-client (the
# image ships without ssh, sftp and ssh-keygen).
#
# Usage:
#   make plesk-ext && panels/plesk/tests/docker/run.sh
#
# Environment:
#   ZIP=<path>   the package to install (default dist/relical-0.3.0.zip)
#   KEEP=1       leave the containers running afterwards (removed otherwise)
#
# Re-running is safe: containers and the network from an earlier run are
# removed first. Exit 0 means every check passed; the first failed check
# stops the run with "FAIL: ...".
#
# systemd: the image boots /sbin/init. On a cgroup v2 host its documented
# command (-v /sys/fs/cgroup:/sys/fs/cgroup:ro) exits at once, so the
# container gets the host's cgroup namespace and a writable
# /sys/fs/cgroup (systemd then manages only its own docker-<id>.scope).
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
ZIP=${ZIP:-$ROOT/dist/relical-0.3.0.zip}
NET=relical-test
P=relical-plesk
SFTP=relical-sftp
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

say() { printf '\n== %s\n' "$*"; }
ok() { printf 'ok   %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
# px runs a bash snippet as root in the Plesk container.
px() { docker exec "$P" bash -c "$1"; }
# The root entry point as the panel user runs it (Plesk's mod_wrapper link).
RR=/opt/psa/admin/bin/modules/relical/relical-root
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

# ---------------------------------------------------------------------------
say "1. containers"
docker rm -f "$P" "$SFTP" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
docker network create "$NET" >/dev/null
docker run -d --name "$P" --network "$NET" --hostname plesk.example.test \
    -p 127.0.0.1:8880:8880 -p 127.0.0.1:8443:8443 \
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
timeout 900 bash -c "until [ \"\$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8880/login_up.php)\" = 200 ]; do sleep 5; done" \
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
ok "subscription example.test (id $DOM, chroot shell), subdomain (id $SUB), alias, mailbox with folders made by Dovecot (UTF-8 names), database, customer cust1"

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
plog_lines() { px 'if [ -f /var/log/plesk/panel.log ]; then wc -l < /var/log/plesk/panel.log; else echo 0; fi'; }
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
    curl -sk -c "$COOKIES/$2" -b "$COOKIES/$2" -o /dev/null "https://127.0.0.1:8443/login?secret=$secret"
}
get() { # get <cookie> <path> <out file>; prints the HTTP code
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -o "$3" -w '%{http_code}' "https://127.0.0.1:8443$2"
}
post() { # post <cookie> <path> <form page> <fields>; prints the JSON answer
    local token
    token=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]*"' "$3" | head -n 1 | grep -o '[0-9a-f]\{32\}')
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -H 'X-Requested-With: XMLHttpRequest' \
        --data "forgery_protection_token=$token&$4" "https://127.0.0.1:8443$2"
}
login admin admin
[ "$(get admin /modules/relical/index.php "$WORK/admin.html")" = 200 ] || fail "admin settings page"
grep -q "$(px 'cut -d" " -f2 /etc/relical/ssh/id_ed25519.pub')" "$WORK/admin.html" || fail "the settings page does not show the public key"
grep -q 'No status yet' "$WORK/admin.html" || fail "the status table before configuration does not show the core's error"
[ "$(get admin /modules/relical/index.php/index/log "$WORK/log.html")" = 200 ] && grep -q 'There is no log yet' "$WORK/log.html" || fail "log screen before the first run"
ok "settings page shows the key and the unconfigured status; log screen says there is no log yet"
FORM='scope=all&sftp_host=sftp.example.test&sftp_port=2222&sftp_user=u000000-sub1&sftp_path=relical&retention_daily=14&retention_weekly=8&retention_monthly=12&backup_time=02:15&limit_upload_kib=0&hidden='
curl -sk -b "$COOKIES/admin" -H 'X-Requested-With: XMLHttpRequest' --data "$FORM" https://127.0.0.1:8443/modules/relical/index.php/index/index \
    | grep -q 'Session token has expired' || fail "a POST without the forgery token was not refused"
post admin /modules/relical/index.php/index/index "$WORK/admin.html" "${FORM/sftp_port=2222/sftp_port=99999}" \
    | grep -q '"sftp_port":\["Storage Box port must be between 1 and 65535.' || fail "an invalid port did not come back as a field error"
post admin /modules/relical/index.php/index/index "$WORK/admin.html" "$FORM" | grep -q '"redirect":"\\/modules\\/relical\\/"' || fail "a valid save did not redirect"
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
post admin /modules/relical/index.php/index/index "$WORK/admin.html" "$AFORM" > "$WORK/archive-refused.json"
grep -q '"archive_mode":\["Copy and delete can be the default only once an escrow recipient' "$WORK/archive-refused.json" \
    || fail "copy and delete without an escrow recipient was not a field error: $(head -c 600 "$WORK/archive-refused.json")"
post admin /modules/relical/index.php/index/index "$WORK/admin.html" "${AFORM/archive_mode=copy-delete/archive_mode=copy}" > "$WORK/archive-saved.json"
grep -q '"redirect":"\\/modules\\/relical\\/"' "$WORK/archive-saved.json" || fail "a valid email archiving save did not redirect: $(head -c 600 "$WORK/archive-saved.json")"
[ "$(px 'stat -c %a:%U /etc/relical/panel-settings.json')" = 600:root ] || fail "panel-settings.json is not 0600 root"
px 'cat /etc/relical/panel-settings.json' > "$WORK/mirror.json"
for kv in '"sftp_host": "sftp.example.test"' '"backup_time": "02:15"' '"archive_interval_hours": "12"' '"archive_mode": "copy"' '"client_may": "interval,domain_off"' '"client_intervals": "24,12"' '"archive_hold_days": "400"'; do
    grep -qF "$kv" "$WORK/mirror.json" || fail "the settings mirror lacks $kv"
done
px "grep -q '\"hold_days\": 400' /etc/relical/config.json" || fail "the hold period did not reach config.json"
[ "$(get admin /modules/relical/index.php "$WORK/admin.html")" = 200 ] || fail "the settings page after the email archiving save"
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
get admin /modules/relical/index.php "$WORK/admin-failed.html" >/dev/null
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
grep -q '"messages":21' "$WORK/r-mail.json" || fail "the whole-mailbox restore did not bring back 21 messages: $(cat "$WORK/r-mail.json")"
T=$(sed -n 's/.*"restored_to":"\([^"]*\)".*/\1/p' "$WORK/r-mail.json")
diff <(want "$T" INBOX 1 'Plain Folder' 3 'Projekte.Übersicht' 5 'R&D' 2 'Tr&AOQ-ger' 6 'Träger' 4) <(restored alice@example.test "$T") \
    || fail "the whole-mailbox restore: folders or counts differ"
ID=$(newId)
if asPanel "restore-run.php $ID restore --subscription example.test --unit mail --domain example.test --mailbox alice --snapshot $MAIL1 --folder INBOX" >/dev/null 2>&1; then fail "a second mail restore of the same point was not refused"; fi
asPanel "restore-result.php $ID" | grep -q 'already exists' || fail "mail refusal not recorded"
ok "mail: whole mailbox into INBOX.Restored <date> $MAIL1, every folder by exact name and count (Träger, Projekte.Übersicht, R&D, Tr&AOQ-ger, Plain Folder); the same point again is refused"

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
    curl -sk -b "$COOKIES/$c" -c "$COOKIES/$c" -H 'X-Requested-With: XMLHttpRequest' "${args[@]}" "https://127.0.0.1:8443$path"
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
[ "$(get admin "/modules/relical/index.php/restore/index?alias_id=1" "$WORK/a-alias.html")" = 302 ] || fail "an alias must not open the restore screens"
[ "$(get admin "/modules/relical/index.php/index/backup?subscription=BAD" "$WORK/a-bad.html")" = 302 ] || fail "an invalid GET backup"
curl -sk -b "$COOKIES/admin" -D - -o /dev/null "https://127.0.0.1:8443/modules/relical/index.php/index/backup?subscription=BAD" \
    | grep -qi '^location: https://127.0.0.1:8443/modules/relical/' || fail "invalid backup redirects elsewhere"
ok "admin: restore index for dom_id and site_id, alias refused, invalid backup redirects to the settings page"

login cust1 cust
denied() { # denied <path>: a 302/303 whose target says Permission denied
    curl -sk -L -b "$COOKIES/cust" -c "$COOKIES/cust" -o "$WORK/denied.html" "https://127.0.0.1:8443$1"
    grep -q 'Permission denied' "$WORK/denied.html"
}
denied "/modules/relical/index.php/restore/index?dom_id=$DOM" || fail "a customer opened another account's subscription"
denied "/modules/relical/index.php/index/index" || fail "a customer opened the administrator screens"
px "plesk bin subscription --change-owner example.test -owner cust1 >/dev/null"
[ "$(get cust "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/c-idx.html")" = 200 ] || fail "customer restore index"
grep -q 'Restore mail' "$WORK/c-idx.html" || fail "customer restore index content"
grep -q 'sftp.example.test\|u000000-sub1\|/etc/relical' "$WORK/c-idx.html" && fail "the customer page names the Storage Box or /etc/relical"
denied "/modules/relical/index.php/index/index" || fail "the owning customer opened the administrator screens"
px "plesk bin subscription_settings --update example.test -ext_permission_relical_relical_restore false >/dev/null"
denied "/modules/relical/index.php/restore/index?dom_id=$DOM" || fail "relical_restore switched off still lets the customer in"
px "plesk bin subscription_settings --update example.test -ext_permission_relical_relical_restore true >/dev/null"
ok "customer: foreign subscription and admin screens refused; own subscription opens; relical_restore off refuses"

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
[ "$(get cust "/modules/relical/index.php/restore/index?dom_id=$DOM" "$WORK/c-refused.html")" = 200 ] || fail "the customer's index after a refused start"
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
[ "$(get cust "/modules/relical/index.php/restore/database?dom_id=$DOM" "$WORK/c-db.html")" = 302 ] || fail "database screen without relical-web"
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
get admin /modules/relical/index.php "$WORK/after-run.html" >/dev/null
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
post admin /modules/relical/index.php/index/index "$WORK/after-run.html" "${EFORM/escrow_recipients=/escrow_recipients=$ESECRET}" > "$WORK/escrow-secret.json"
grep -q '"escrow_recipients":\["This is a secret key' "$WORK/escrow-secret.json" || fail "a pasted secret key was not a field error: $(head -c 600 "$WORK/escrow-secret.json")"
grep -qi "${ESECRET:16:20}" "$WORK/escrow-secret.json" && fail "the answer to a pasted secret key repeats it"
px "grep -qi '${ESECRET:16:20}' /etc/relical/panel-settings.json /etc/relical/config.json" && fail "a pasted secret key reached the settings"
post admin /modules/relical/index.php/index/index "$WORK/after-run.html" "${EFORM/escrow_recipients=/escrow_recipients=$EPUB}" \
    | grep -q '"redirect":"\\/modules\\/relical\\/"' || fail "saving an escrow recipient did not redirect"
px "grep -q '$EPUB' /etc/relical/config.json" || fail "the escrow recipient did not reach config.json"
get admin /modules/relical/index.php "$WORK/escrow.html" >/dev/null
grep -q '<tr><td>Recipients</td><td>1 public key</td></tr>' "$WORK/escrow.html" || fail "the settings page does not count the escrow recipient"
grep -q 'Last verified upload</td><td class="relical-error">none yet' "$WORK/escrow.html" || fail "the settings page shows a verified escrow upload before any"
grep -q 'href="/modules/relical/index.php/index/escrow">Upload now</a>' "$WORK/escrow.html" || fail "the settings page does not offer Upload now"
[ "$(get admin /modules/relical/index.php/index/escrow "$WORK/escrow-confirm.html")" = 200 ] || fail "the Upload now page"
post admin /modules/relical/index.php/index/escrow "$WORK/escrow-confirm.html" 'hidden=' \
    | grep -q '"redirect":"\\/modules\\/relical\\/"' || fail "Upload now did not redirect"
timeout 180 bash -c "until docker exec $P /usr/local/lib/relical/relical -config /etc/relical/config.json status | grep -q '\"escrow\"'; do sleep 2; done" \
    || fail "Upload now recorded no escrow result"
px 'journalctl -u relical-escrow.service --no-pager | grep -q "Relical key escrow upload"' || fail "Upload now did not start relical-escrow.service"
get admin /modules/relical/index.php "$WORK/escrow-after.html" >/dev/null
grep -q 'Last verified upload</td><td class="relical-ok">[0-9-]* [0-9:]* (relical-keys-' "$WORK/escrow-after.html" \
    || fail "the settings page does not show the verified escrow upload: $(grep -o 'Last run</td><td[^<]*' "$WORK/escrow-after.html")"
grep -q 'Last run</td><td class="relical-ok">' "$WORK/escrow-after.html" || fail "the settings page does not show the escrow run"
post admin /modules/relical/index.php/index/index "$WORK/escrow-after.html" "$EFORM" | grep -q '"redirect":"\\/modules\\/relical\\/"' \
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
say "9. a subscription without web hosting"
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
px "plesk bin subscription --update example.test -hosting false >/dev/null"
[ "$(px "plesk db -Ne \"select htype from domains where id=$DOM\"")" = none ] || fail "web hosting is still on for example.test"
px 'test ! -e /var/www/vhosts/example.test && ! getent passwd exampleuser >/dev/null' || fail "the webspace or its system user is still there"
px 'printf "%s\n" "<?php" "pm_Loader::registerAutoload();" "try { pm_Domain::getByDomainId((int) \$argv[1])->getHomePath(); echo \"no exception\"; } catch (Throwable \$e) { echo \$e->getMessage(); }" > /tmp/zz-home.php'
px "/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /tmp/zz-home.php $DOM; rm /tmp/zz-home.php" | grep -q 'Site without PhysicalHosting cannot be Webspace' || fail "getHomePath() no longer throws for a webspace without hosting: the step proves nothing"
px "doveadm fetch -u alice@example.test hdr.subject mailbox INBOX ALL" | grep -q 'second message' || fail "mail did not survive switching web hosting off"
ok "web hosting off for example.test (hosting type none, no webspace or system user, getHomePath() throws); its mail is still there"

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
[ "$(get admin /modules/relical/index.php "$WORK/admin-nohost.html")" = 200 ] && grep -q 'example.test' "$WORK/admin-nohost.html" || fail "the settings page without web hosting"
if px "tail -n +$((L9 + 1)) /var/log/plesk/panel.log | grep -i 'fatal\|warning\|exception' | grep -i relical | grep -v 'Permission denied'" > "$WORK/panel-errors9.txt"; then
    cat "$WORK/panel-errors9.txt"; fail "panel.log has PHP errors from the extension in step 9"
fi
ok "admin and customer: the restore index offers mail and says there is no web hosting; the files and database screens say so plainly; mail screen and settings page open; no PHP error in panel.log"

# ---------------------------------------------------------------------------
say "10. install edge cases"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\"sftp_port\", \$argv[1]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
px '/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php 0'
before=$(px 'stat -c %Y /etc/relical/config.json')
if px 'plesk bin extension --exec relical post-install.php' > "$WORK/bad-install.txt" 2>&1; then fail "post-install accepted invalid settings"; fi
grep -q 'installation failed: the saved settings cannot be used: Storage Box port must be between 1 and 65535; nothing was changed' "$WORK/bad-install.txt" || fail "invalid settings: $(cat "$WORK/bad-install.txt")"
[ "$(px 'stat -c %Y /etc/relical/config.json')" = "$before" ] || fail "config.json changed although post-install stopped"
px '/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php 2222; rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
px 'plesk bin extension --exec relical post-install.php upgrade 0.3.0' | grep -q 'Relical: done' || fail "post-install upgrade run"
[ "$(px 'stat -c %a:%U /etc/relical/panel-settings.json')" = 600:root ] || fail "the settings mirror is not 0600 root"
px 'grep -q "\"sftp_user\": \"u000000-sub1\"" /etc/relical/panel-settings.json' || fail "the settings mirror does not hold the saved settings"
px 'test ! -e /etc/relical/config.json.pre-0.3.0' || fail "a configuration written by 0.3.0 was kept as the 0.2.x one"
ok "invalid saved settings stop post-install before anything changes; a re-run as upgrade finishes and mirrors the settings"

px 'touch /usr/local/lib/relical/local-note.txt'
px 'plesk bin extension -u relical' > "$WORK/uninstall.txt" 2>&1 || { cat "$WORK/uninstall.txt"; fail "uninstall"; }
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
ok "removal drops the settings in Plesk; a reinstall restores them from the mirror, renders the same configuration and enables the timers"

say "PASS"
