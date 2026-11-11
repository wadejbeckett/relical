# shellcheck shell=bash
#
# Helpers of the v2 Docker Plesk lab (v2-lab.sh), taken from run.sh: the
# boot of the plesk/plesk and atmoz/sftp containers, the test data, the
# install, the HTTP sessions made with `plesk login`, the panel.log checks
# and the control interface call. run.sh keeps its own copies and stays
# the 0.3.0 regression; this file is sourced only by the v2 scripts.
#
# Sourced, not run. The caller sets ROOT (the checkout) and WORK (a
# private temporary folder) and calls lab_names <prefix> before booting.
# Every container and network is named <prefix>-<part> and carries the
# label relical.lab=<prefix>, which is what v2-lab-down.sh removes by.
# No port is published: the panel is reached at the container's address
# on its own network.

# The administrator's password, set with the test data (the control
# interface needs it).
ADMIN_PASS='Adm1n-Pass-x7'
# The root entry point as the panel user runs it (Plesk's mod_wrapper link).
RR=/opt/psa/admin/bin/modules/relical/relical-root
# The core as root runs it, with the server's configuration.
R='/usr/local/lib/relical/relical -config /etc/relical/config.json'
# The image every lab container is made from; its digest goes into the
# slice ledger (lab_image_digest).
LAB_IMAGE=plesk/plesk:latest
LAB_SFTP_IMAGE=atmoz/sftp:alpine
# A lab's name: relical-v2- and then lower-case letters, digits and dashes.
LAB_NAME_RE='^relical-v2-[a-z0-9][a-z0-9-]*$'

# lab_name_ok <lab>: fails unless <lab> can be a lab's name. A name
# ending in -reg is refused: the lab <x>-reg's own set would carry the
# names of the lab <x>'s regression set (<x>-reg-plesk, ...).
lab_name_ok() {
    [[ $1 =~ $LAB_NAME_RE ]] || fail "lab name '$1' is not relical-v2-<lower-case letters, digits, dashes>"
    case $1 in *-reg) fail "lab name '$1' ends in -reg, which names the regression set of the lab '${1%-reg}'" ;; esac
}

# lab_names <prefix> [<lab>]: the names of one container set, <prefix>-net,
# <prefix>-plesk and <prefix>-sftp, labelled relical.lab=<lab> (default
# <prefix>; a set of a lab is named <lab>-<something>). Sets LAB (the
# label), NET, P (Plesk) and SFTP, and forgets the objects of an earlier
# set (lab_remove removes only what this set made).
lab_names() {
    local lab=${2:-$1}
    lab_name_ok "$lab"
    case $1 in "$lab" | "$lab"-*) ;; *) fail "the set '$1' is not named after its lab '$lab'" ;; esac
    LAB=$lab NET=$1-net P=$1-plesk SFTP=$1-sftp
    LAB_MADE_C= LAB_MADE_N=
}

# ---------------------------------------------------------------------------
# Steps, their times, and the results.

LAB_T0=$(date +%s)
STEP_T0=
STEP_NAME=
# say <title>: starts a step. The time of the step before it is printed
# and kept in $WORK/times.txt (seconds<TAB>step).
say() {
    lab_step_end
    STEP_NAME=$*
    STEP_T0=$(date +%s)
    printf '\n== %s\n' "$*"
}
lab_step_end() {
    [ -n "$STEP_NAME" ] || return 0
    local s=$(($(date +%s) - STEP_T0))
    printf 'time %4ds  %s\n' "$s" "$STEP_NAME"
    printf '%s\t%s\n' "$s" "$STEP_NAME" >> "$WORK/times.txt"
    STEP_NAME=
}
# lab_times: every step's time and the whole run's.
lab_times() {
    lab_step_end
    printf '\nStep times:\n'
    [ -f "$WORK/times.txt" ] && awk -F'\t' '{printf "  %5ds  %s\n", $1, $2}' "$WORK/times.txt"
    printf '  %5ds  the whole run\n' "$(($(date +%s) - LAB_T0))"
}
ok() {
    if [ -s "$WORK/panel-err.txt" ]; then cat "$WORK/panel-err.txt" >&2; fail "a Relical screen added an ERR line to panel.log"; fi
    printf 'ok   %s\n' "$*"
}
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
# px runs a bash snippet as root in the Plesk container.
px() { docker exec "$P" bash -c "$1"; }
asPanel() { docker exec "$P" su -s /bin/sh psaadm -c "$RR $*"; }
newId() { printf '%s-%s' "$(date -u +%Y%m%d%H%M%S)" "$(openssl rand -hex 12)"; }
# enc <text>: a value as the screens send it through mod_wrapper, which
# refuses arguments that are not printable ASCII (RootArgs::encode).
enc() { printf -- '-b64:%s' "$(printf '%s' "$1" | base64 -w0 | tr '+/' '-_' | tr -d '=')"; }
# jt <file> <jq filter>: the filter holds for the JSON file.
jt() { jq -e "$2" "$1" >/dev/null 2>&1; }

# pkg_stamp <zip> <version|release>: the stamp from the package's meta.xml.
pkg_stamp() {
    unzip -p "$1" meta.xml | sed -n "s#.*<$2>\([^<]*\)</$2>.*#\1#p" | head -n 1
}
# zipdir <out>: zips the current folder into <out>, never reading options
# from the environment (zip takes them from ZIP and ZIPOPT).
zipdir() { env -u ZIP -u ZIPOPT zip -rqX "$1" .; }
# lab_image_digest: the repository digest of the image the lab runs on.
lab_image_digest() { docker image inspect -f '{{index .RepoDigests 0}}' "$LAB_IMAGE"; }

# ---------------------------------------------------------------------------
# panel.log

plog_lines() { px 'if [ -f /var/log/plesk/panel.log ]; then wc -l < /var/log/plesk/panel.log; else echo 0; fi'; }
# plog_same <lines before> <what>: <what> added no line to panel.log.
plog_same() {
    local n
    n=$(plog_lines)
    [ "$n" = "$1" ] || fail "$2 added $((n - $1)) lines to panel.log: $(px "tail -n +$(($1 + 1)) /var/log/plesk/panel.log")"
}
# plog_screen <lines before> <what> [<page>]: records how many lines <what>
# (a Relical screen or form, opened by get, post or postForm) added to
# panel.log in $WORK/screens.txt, and any ERR line among them in
# $WORK/panel-err.txt; the next ok() fails on it (get runs in a command
# substitution, where fail would end only that subshell). An ERR line is
# allowed only when its message is shown, word for word (or HTML-escaped),
# on the page the request got, or is the extension's refusal of a request
# the test expects to be refused (REFUSAL=1).
plog_screen() {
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
# control interface through Plesk's agent.php, made inside the container.
# The answer's JSON is kept as $WORK/api-<name>.json. auth: admin or cust.
api() {
    local name=$1 auth=$2 op=$3 h1 h2 f body=
    shift 3
    for f in "$@"; do body+="<${f%%=*}>${f#*=}</${f%%=*}>"; done
    case $auth in
        admin) h1="HTTP_AUTH_LOGIN: admin" h2="HTTP_AUTH_PASSWD: $ADMIN_PASS" ;;
        cust) h1="HTTP_AUTH_LOGIN: cust1" h2="HTTP_AUTH_PASSWD: Cust1-Pass-x9" ;;
        *) fail "api: unknown auth $auth" ;;
    esac
    printf '<packet><extension><call><relical><%s>%s</%s></relical></call></extension></packet>' "$op" "$body" "$op" > "$WORK/api-$name-request.xml"
    docker exec -i -e H1="$h1" -e H2="$h2" "$P" sh -c 'curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" --data-binary @- https://127.0.0.1:8443/enterprise/control/agent.php' \
        < "$WORK/api-$name-request.xml" > "$WORK/api-$name-response.xml"
    docker exec -i "$P" /opt/psa/admin/bin/php -r '$d = new DOMDocument(); if (@$d->loadXML(stream_get_contents(STDIN))) { $n = $d->getElementsByTagName("json"); if ($n->length === 1) { echo $n->item(0)->textContent; } }' \
        < "$WORK/api-$name-response.xml" > "$WORK/api-$name.json"
}

# ---------------------------------------------------------------------------
# Boot, test data and install.

# Ids of the containers and the network this run made for the current
# set, in the order made. lab_remove removes these and nothing else.
LAB_MADE_C=
LAB_MADE_N=

# lab_remove: removes the containers (with their anonymous volumes) and
# the network this run made for the current set, and nothing else: not a
# container or network that has the set's name but was there before (an
# earlier run's held lab, the owner's lab, another lab's set), which only
# v2-lab-down.sh removes.
lab_remove() {
    local id
    for id in $LAB_MADE_C; do docker rm -f -v "$id" >/dev/null 2>&1 || true; done
    for id in $LAB_MADE_N; do docker network rm "$id" >/dev/null 2>&1 || true; done
    LAB_MADE_C= LAB_MADE_N=
}

# lab_free: fails, removing nothing, when a container or network named
# like the current set already exists.
lab_free() {
    local n taken=
    for n in "$P" "$SFTP"; do
        if docker container inspect "$n" >/dev/null 2>&1; then taken+=" $n"; fi
    done
    if docker network inspect "$NET" >/dev/null 2>&1; then taken+=" $NET"; fi
    [ -z "$taken" ] || fail "already there:$taken. A lab of that name is running (an earlier run's, maybe held for the owner) or another run uses the name; remove it with v2-lab-down.sh NAME=$LAB (the owner's lab only once he is done, with OWNER_DONE=1), or choose another NAME"
}

# lab_network: makes the set's network.
lab_network() {
    local id
    id=$(docker network create --label "relical.lab=$LAB" "$NET")
    LAB_MADE_N+=" $id"
}

# lab_sftp: the SFTP container that stands in for the destination (user
# u000000-sub1, port 2222). Its port script is copied into the container
# before it starts, not mounted from WORK, so a held lab still starts on
# 2222 after a restart once the run that made it has deleted WORK.
lab_sftp() {
    local id
    mkdir -p "$WORK/sftp.d"
    cat > "$WORK/sftp.d/port.sh" <<'EOS'
#!/bin/sh
sed -i 's/^#\{0,1\}Port .*/Port 2222/' /etc/ssh/sshd_config
grep -q '^Port 2222' /etc/ssh/sshd_config || echo 'Port 2222' >> /etc/ssh/sshd_config
EOS
    chmod 755 "$WORK/sftp.d/port.sh"
    id=$(docker create --name "$SFTP" --label "relical.lab=$LAB" --network "$NET" --network-alias sftp.example.test \
        "$LAB_SFTP_IMAGE" 'u000000-sub1::1001:1001:relical')
    LAB_MADE_C+=" $id"
    docker cp "$WORK/sftp.d" "$id:/etc/sftp.d"
    docker start "$id" >/dev/null
}

# lab_boot: refuses a set whose names are taken (lab_free), then starts
# the Plesk container and the SFTP container, waits for Plesk and installs
# openssh-client (the image ships without it). Sets PIP and BASE.
lab_boot() {
    local id
    lab_free
    lab_network
    # systemd: on a cgroup v2 host the image's documented command exits at
    # once, so the container gets the host's cgroup namespace and a
    # writable /sys/fs/cgroup.
    id=$(docker run -d --name "$P" --label "relical.lab=$LAB" --network "$NET" --hostname plesk.example.test \
        --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:rw,exec,size=2g \
        --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
        "$LAB_IMAGE")
    LAB_MADE_C+=" $id"
    lab_sftp
    PIP=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$P")
    [ -n "$PIP" ] || fail "the Plesk container has no address on $NET"
    BASE=https://$PIP:8443
    timeout 900 bash -c "until [ \"\$(curl -s -o /dev/null -w '%{http_code}' http://$PIP:8880/login_up.php)\" = 200 ]; do sleep 5; done" \
        || fail "Plesk did not answer on 8880 within 15 minutes"
    timeout 300 bash -c "until docker exec $P plesk bin subscription --list >/dev/null 2>&1; do sleep 5; done" || fail "plesk bin is not ready"
    [ "$(px 'systemctl is-system-running' || true)" != offline ] || fail "systemd is not running in the container"
    px 'command -v ssh-keygen >/dev/null || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq openssh-client >/dev/null; }' \
        || fail "could not install openssh-client in the Plesk container"
    ok "started $P and $SFTP; Plesk $(px 'plesk version | sed -n "s/^ *Product version: //p"') at $PIP, systemd $(px 'systemctl is-system-running' || true)"
}

# lab_data: the subscription example.test (chroot shell) with a file, a
# database with one row and the mailbox alice@example.test with one
# message; the customer cust1; the administrator's password. Sets DOM.
lab_data() {
    local ip
    ip=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    px "plesk bin subscription --create example.test -owner admin -service-plan 'Default Domain' -ip $ip -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null"
    px "plesk bin subscription --update example.test -shell /opt/psa/bin/chrootsh >/dev/null"
    px "plesk bin mail --create alice@example.test -passwd 'Al1ce-Pass-x' -mailbox true >/dev/null"
    px "plesk bin database --create example_wp -domain example.test -type mysql >/dev/null"
    px "plesk bin customer --create cust1 -name 'Customer One' -passwd 'Cust1-Pass-x9' -email cust1@example.test >/dev/null"
    px 'M=/var/qmail/mailnames/example.test/alice/Maildir; t=$(mktemp)
        printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: relical test message\r\nMessage-ID: <relical-test-1@example.test>\r\n\r\nHello from the Relical Docker test.\r\n" > $t
        f="$M/cur/1761700000.M1P1.plesk.example.test,S=$(stat -c %s $t):2,S"; mv $t "$f"; chown popuser:popuser "$f"; chmod 600 "$f"'
    px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" example_wp -e "CREATE TABLE posts (id INT PRIMARY KEY, title VARCHAR(100)); INSERT INTO posts VALUES (1, \"hello relical\")"'
    px 'echo "relical docker test file" > /var/www/vhosts/example.test/httpdocs/relical-test.txt; chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt'
    DOM=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
    px "PSA_PASSWORD='$ADMIN_PASS' plesk bin admin --set-admin-password -passwd '' >/dev/null"
    ok "subscription example.test (id $DOM) with a file, the database example_wp and the mailbox alice@example.test; customer cust1"
}

# lab_install <zip>: installs the package as an administrator does and
# checks that Plesk put relical-root and its mod_wrapper link in place.
lab_install() {
    docker cp "$1" "$P:/root/relical.zip"
    px 'plesk bin extension -i /root/relical.zip' > "$WORK/install.txt" 2>&1 || { cat "$WORK/install.txt"; fail "installing $(basename "$1")"; }
    px 'test -x /opt/psa/admin/sbin/modules/relical/relical-root && test -L /opt/psa/admin/bin/modules/relical/relical-root' \
        || fail "Plesk did not install sbin/relical-root and its mod_wrapper link"
    px 'cd /opt/psa/admin/plib/modules/relical/bin && sed "s#  #  /usr/local/lib/relical/#" SHA256SUMS | sha256sum --quiet -c -' \
        || fail "the installed binaries do not match the package's SHA256SUMS"
}

# ---------------------------------------------------------------------------
# HTTP sessions, made with `plesk login` (the secret is single use).

# login_secret <plesk user>: a fresh secret of `plesk login`.
login_secret() { px "plesk login $1" | head -n 1 | sed 's/.*secret=//'; }
# login_link <plesk user> [<path>]: a login link at the container's
# address; with <path>, Plesk opens that page after logging in.
login_link() {
    printf '%s/login?secret=%s' "$BASE" "$(login_secret "$1")"
    if [ -n "${2:-}" ]; then printf '&success_redirect_url=%s' "$(jq -rn --arg p "$2" '$p|@uri')"; fi
}
# module_record: Plesk's own record of the installed extension, as
# "<id><TAB><version><TAB><release>" (release is a reserved word in SQL).
module_record() { px "plesk db -Ne 'select id, version, \`release\` from Modules where name=\"relical\"'"; }
login() { # login <plesk user> <cookie name>
    local secret
    secret=$(login_secret "$1")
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
    local token l
    token=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]*"' "$3" | head -n 1 | grep -o '[0-9a-f]\{32\}')
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -H 'X-Requested-With: XMLHttpRequest' \
        --data "forgery_protection_token=$token&$4" "$BASE$2"
    plog_screen "$l" "POST $2"
}
postForm() { # postForm <cookie> <path> <form page> <field=value>...: each field url-encoded
    local c=$1 path=$2 page=$3 token f l
    shift 3
    token=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]*"' "$page" | head -n 1 | grep -o '[0-9a-f]\{32\}')
    local args=(--data-urlencode "forgery_protection_token=$token")
    for f in "$@"; do args+=(--data-urlencode "$f"); done
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$c" -c "$COOKIES/$c" -H 'X-Requested-With: XMLHttpRequest' "${args[@]}" "$BASE$path"
    plog_screen "$l" "POST $path"
}

# ---------------------------------------------------------------------------
# The 0.3.0 destination.

# The 0.3.0 settings form: the whole server to the SFTP container.
FORM030='scope=all&sftp_host=sftp.example.test&sftp_port=2222&sftp_user=u000000-sub1&sftp_path=relical&retention_daily=14&retention_weekly=8&retention_monthly=12&backup_time=02:15&limit_upload_kib=0&hidden='

# lab_destination_030: saves the 0.3.0 destination through the 0.3.0
# settings form, pins the SFTP container's host key, authorises the
# server's key there and runs the connection probe.
lab_destination_030() {
    local fp pub
    login admin admin
    [ "$(get admin /modules/relical/index.php "$WORK/admin030.html")" = 200 ] || fail "the 0.3.0 settings page"
    post admin /modules/relical/index.php/index/index "$WORK/admin030.html" "$FORM030" | grep -q '"redirect":"\\/modules\\/relical\\/"' \
        || fail "saving the 0.3.0 settings did not redirect"
    [ "$(px 'stat -c %a:%U /etc/relical/config.json')" = 600:root ] || fail "config.json is not 0600 root"
    px 'plesk bin extension --exec relical hostkey.php scan' > "$WORK/scan.json"
    fp=$(sed -n 's/.*"fingerprint":"\([^"]*\)".*/\1/p' "$WORK/scan.json")
    [ "$fp" = "$(docker exec "$SFTP" ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}')" ] || fail "scanned fingerprint '$fp' differs from the server's"
    px "plesk bin extension --exec relical hostkey.php trust $fp" | grep -q '"ok":true' || fail "trusting the scanned key"
    pub=$(px 'cat /etc/relical/ssh/id_ed25519.pub')
    docker exec "$SFTP" sh -c "mkdir -p /home/u000000-sub1/.ssh && echo '$pub' > /home/u000000-sub1/.ssh/authorized_keys && chown -R 1001:1001 /home/u000000-sub1/.ssh && chmod 700 /home/u000000-sub1/.ssh && chmod 600 /home/u000000-sub1/.ssh/authorized_keys"
    px 'plesk bin extension --exec relical probe.php' | grep -q '"ok":true' || fail "the connection probe"
}

# snap <unit> <backup output>: the short id of the unit's snapshot.
snap() { sed -n "/\"unit\": \"$1\"/,/\"snapshot\"/s/.*\"snapshot\": \"\([0-9a-f]*\)\".*/\1/p" "$2" | head -n 1 | cut -c1-8; }
# snap_id <unit> <backup output>: snap, failing unless it is a short id
# (eight hex digits): an empty id would match every line of `listed`.
snap_id() {
    local id
    id=$(snap "$1" "$2")
    [[ $id =~ ^[0-9a-f]{8}$ ]] || fail "no snapshot id for the unit $1 in $(basename "$2") ('$id')"
    printf '%s\n' "$id"
}
# listed <unit>: the full ids `snapshots --subscription example.test
# --unit <unit>` lists, one per line.
listed() { px "$R snapshots --subscription example.test --unit $1" | grep -o '"id": *"[0-9a-f]*"' | grep -o '[0-9a-f]\{8,\}'; }
