#!/usr/bin/env bash
#
# Measures the reads the inventory could make in bulk (task E4), on the
# official plesk/plesk image, from the command line as inventory.php
# runs: how many lines each one adds to panel.log, and what it answers.
# The production pilot of 0.2.1 found that pm_Domain::getPlanItems()
# from the command line logs two "ERR [panel] Call to a member function
# getParam() on null" lines per call (finding P1 of the base-0.2.1 delta),
# so the inventory may use only reads that add none.
#
# Each check prints one line:
#   ok    the observed value is the pinned one
#   NOTE  something this image cannot show, with the reason
#   FAIL  the observed value differs from the pinned one (exit 1)
# The results are recorded in docs/contract/0.3.0-pinned-plesk.md,
# section "Inventory reads and panel.log (task E4)".
#
# Usage:
#   panels/plesk/tests/docker/inventory-reads.sh
#
# Environment:
#   OUT=<dir>  also write the request and response XML of every API-RPC
#              read to <dir> (the inventory-*.xml fixtures under
#              tests/fixtures/contract/api/plesk-xml/ were made this way)
#   KEEP=1     leave the container running afterwards (removed otherwise)
#   NAME=<prefix>  the container is <prefix>-plesk and its network
#              <prefix>-net (default relical-p3-e4-reads)
#   ZIP=<path> a Relical package that carries the permission
#              relical_backup (task S3-L1's throwaway package); it is
#              installed after the facts extension, and section 6 reads
#              the permission's effective value for the subscription in
#              four cases, both through the inventory's webspace get and
#              through one psa query, and times both. Without ZIP
#              section 6 is not run.
#
# Names: container <NAME>-plesk and network <NAME>-net; no port is
# published. The throwaway extension of plesk-facts.sh (facts-ext/, id
# relicalfacts) and the package ZIP are installed only in this
# container, which is removed at the end.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
EXT=$ROOT/panels/plesk/tests/docker/facts-ext
NAME=${NAME:-relical-p3-e4-reads}
[[ $NAME =~ ^relical-[a-z0-9][a-z0-9-]*$ ]] || { echo "FAIL: NAME must be relical-<lower-case letters, digits, dashes> ('$NAME')" >&2; exit 1; }
case $NAME in relical-v2-demo* | relical-v2-walk*) echo "FAIL: $NAME is a name kept for the owner's and the coordinating session's labs" >&2; exit 1 ;; esac
NET=$NAME-net
P=$NAME-plesk
if [ -n "${ZIP:-}" ]; then [ -f "$ZIP" ] || { echo "FAIL: ZIP '$ZIP' does not exist" >&2; exit 1; }; fi
IMAGE=plesk/plesk:latest
WORK=$(mktemp -d)
X=/tmp/relical-reads    # requests and responses, readable by the extension
LOG=/var/log/plesk/panel.log
ITEM=urn:ext:relicalfacts:plan-item-sdk:facts-item

cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        docker rm -f "$P" >/dev/null 2>&1 || true
        docker network rm "$NET" >/dev/null 2>&1 || true
    else
        echo "KEEP=1: container $P is still running"
    fi
    rm -rf "$WORK"
    exit $code
}
trap cleanup EXIT

say() { printf '\n== %s\n' "$*"; }
die() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
px() { docker exec "$P" bash -c "$1"; }

N_OK=0 N_NOTE=0 N_FAIL=0
# check <what> <observed> <pinned>
check() {
    if [ "$2" = "$3" ]; then
        N_OK=$((N_OK + 1))
        printf 'ok    %s: "%s"\n' "$1" "$2"
    else
        N_FAIL=$((N_FAIL + 1))
        printf 'FAIL  %s: observed "%s", pinned "%s"\n' "$1" "$2" "$3"
    fi
}
note() { N_NOTE=$((N_NOTE + 1)); printf 'NOTE  %s\n' "$1"; }

# reads <read> <arg>...: runs reads.php, prints its JSON answer and sets
# ADDED to the number of lines it added to panel.log.
ADDED=0
reads() {
    local before after
    before=$(px "wc -l < $LOG")
    ANSWER=$(docker exec "$P" plesk bin extension --exec relicalfacts reads.php "$@")
    after=$(px "wc -l < $LOG")
    ADDED=$((after - before))
}
# rpc <name> <request without packet>: one API-RPC read through pm_ApiRpc.
rpc() {
    printf '%s' "$2" | docker exec -i "$P" bash -c "cat > $X/$1.in && chmod 644 $X/$1.in"
    reads rpc "$1" "$X/$1.in"
}
# xq <name> <xpath>: the XPath 1.0 result on <name>-response.xml.
xq() {
    docker exec "$P" /opt/psa/admin/bin/php -r '
        $d = new DOMDocument();
        if (!@$d->load($argv[1])) { echo "(not XML)\n"; exit; }
        $r = (new DOMXPath($d))->evaluate($argv[2]);
        if ($r instanceof DOMNodeList) { $t = []; foreach ($r as $n) { $t[] = $n->textContent; } echo implode(",", $t), "\n"; }
        elseif (is_bool($r)) { echo $r ? "true" : "false", "\n"; }
        else { echo $r, "\n"; }' -- "$X/$1-response.xml" "$2"
}
WSDATA='<dataset><gen_info/><subscriptions/><plan-items/></dataset>'

# ---------------------------------------------------------------------------
say "1. container"
docker rm -f "$P" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
docker network create "$NET" >/dev/null
# As run.sh: systemd needs the host's cgroup namespace and a writable cgroup fs.
docker run -d --name "$P" --network "$NET" --hostname plesk.example.test \
    --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:rw,exec,size=2g \
    --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
    "$IMAGE" >/dev/null
timeout 900 bash -c "until [ \"\$(docker exec $P curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8880/login_up.php 2>/dev/null)\" = 200 ]; do sleep 5; done" \
    || die "Plesk did not answer on 8880 within 15 minutes"
timeout 300 bash -c "until docker exec $P plesk bin subscription --list >/dev/null 2>&1; do sleep 5; done" || die "plesk bin is not ready"
echo "image $IMAGE ($(docker image inspect -f '{{.Id}}' "$IMAGE" | cut -c1-19)): $(px 'plesk version | sed -n "s/^ *Product version: //p"')"

say "2. test data and the throwaway extension"
IP=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
px "plesk bin customer --create cust1 -name 'Customer One' -passwd 'Cust1-Pass-x9' -email cust1@example.test >/dev/null"
px "plesk bin subscription --create example.test -owner cust1 -service-plan 'Default Domain' -ip $IP -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null"
px "plesk bin subdomain --create sub -domain example.test >/dev/null"
px "plesk bin service_plan_addon --create 'Facts Addon' >/dev/null"
px "plesk bin subscription --add-subscription example.test -service-plan 'Facts Addon' >/dev/null"
WS=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
SUBD=$(px "plesk db -Ne \"select id from domains where name='sub.example.test'\"")
CUST_ID=$(px "plesk db -Ne \"select id from clients where login='cust1'\"")
rm -rf "$WORK/ext" && cp -r "$EXT" "$WORK/ext"
# zip reads its default options from the variable ZIP, which here names
# the Relical package: without env -u it would add the facts extension's
# files to that package.
(cd "$WORK/ext" && env -u ZIP zip -qr "$WORK/facts.zip" meta.xml plib)
# Through stdin, not docker cp: the docker client may not see this
# shell's private /tmp (a sandboxed shell), while a stream always arrives.
docker exec -i "$P" bash -c 'cat > /root/facts.zip' < "$WORK/facts.zip"
px 'plesk bin extension -i /root/facts.zip >/dev/null'
if [ -n "${ZIP:-}" ]; then
    # Relical's post-install needs ssh-keygen, which this image lacks;
    # installed exactly as lab-lib.sh lab_start does for every v2 lab.
    px 'command -v ssh-keygen >/dev/null || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq openssh-client >/dev/null; }' \
        || die "could not install openssh-client in the Plesk container"
    docker exec -i "$P" bash -c 'cat > /root/relical.zip' < "$ZIP"
    px 'plesk bin extension -i /root/relical.zip >/dev/null'
    echo "installed $(basename "$ZIP") (sha256 $(sha256sum "$ZIP" | cut -c1-16)...)"
fi
px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name $ITEM >/dev/null"
px "mkdir -p $X && chmod 777 $X"
echo "customer cust1 (id $CUST_ID), subscription example.test (id $WS) on Default Domain with add-on plan Facts Addon, subdomain sub (id $SUBD), the facts plan item on Default Domain"
EXTS=$(px 'plesk bin extension --list' | awk '{print $1}' | tr '\n' ' ')
echo "extensions: $EXTS"
case " $EXTS " in *" wp-toolkit "*) ;; *) note "WP Toolkit is not installed in this image" ;; esac
case " $EXTS " in
    *" sslit "*) ;;
    *) note "SSL It! is not installed in this image, and installing it would download it from Plesk's catalogue; the lines below are with WP Toolkit's plan items hook only" ;;
esac

# ---------------------------------------------------------------------------
say "3. what each read adds to panel.log from the command line"
reads domain-plan-items example.test
check "pm_Domain::getPlanItems() of one subscription: lines added to panel.log" "$ADDED" 2
check "  its answer" "$ANSWER" '["facts-item"]'
check "  the lines added" "$(px "tail -n 2 $LOG" | grep -c 'ERR \[panel\] Call to a member function getParam() on null' || true)" 2
PLAN_ID=$(px "plesk db -Ne \"select id from Templates where name='Default Domain'\"")
reads plan-plan-items "$PLAN_ID"
check "pm_Plan::getPlanItems() of its service plan: lines added" "$ADDED" 2
reads domains
check "pm_Domain::getAllDomains(true) with id, name, hosting, GUID, system user and home: lines added" "$ADDED" 0
reads client-id "$CUST_ID"
check "pm_Client::getByClientId() of the customer: lines added" "$ADDED" 0
check "  its answer" "$ANSWER" "{\"id\":\"$CUST_ID\",\"login\":\"cust1\",\"admin\":false,\"reseller\":false,\"client\":true}"
reads client-login admin
check "pm_Client::getByLogin(admin): lines added" "$ADDED" 0
check "  its answer" "$(printf '%s' "$ANSWER" | sed 's/"id":"[0-9]*"/"id":"N"/')" '{"id":"N","login":"admin","admin":true,"reseller":false,"client":false}'

rpc inventory-webspace-get "<webspace><get><filter><id>$WS</id></filter>$WSDATA</get></webspace>"
check "API-RPC <webspace><get> with gen_info, subscriptions and plan-items: lines added" "$ADDED" 0
check "  plan-items of a subscription that follows its plan" "$(xq inventory-webspace-get '//data/plan-items/item/name')" "$ITEM"
PLAN_GUID=$(xq inventory-webspace-get 'string(//subscription/plan[1]/plan-guid)')
ADDON_GUID=$(xq inventory-webspace-get 'string(//subscription/plan[2]/plan-guid)')
G="<guid>$PLAN_GUID</guid><guid>$ADDON_GUID</guid>"
rpc inventory-service-plan-get "<service-plan><get><filter>$G</filter></get></service-plan>"
check "API-RPC <service-plan><get> by GUID: lines added" "$ADDED" 0
check "  the main plan's item, and the add-on plan's GUID is not found (1013)" "$(xq inventory-service-plan-get "concat(//result[guid='$PLAN_GUID']/plan-items/item/name, ',', //result[guid='$ADDON_GUID']/errcode)")" "$ITEM,1013"
rpc inventory-service-plan-addon-get "<service-plan-addon><get><filter>$G</filter></get></service-plan-addon>"
check "API-RPC <service-plan-addon><get> by GUID: lines added" "$ADDED" 0
check "  the add-on plan's id, and the main plan's GUID is not found (1013)" "$(xq inventory-service-plan-addon-get "concat(//result[guid='$ADDON_GUID']/status, ',', //result[guid='$PLAN_GUID']/errcode)")" "ok,1013"
rpc inventory-site-get-parent "<site><get><filter><parent-id>$WS</parent-id></filter><dataset><gen_info/></dataset></get></site>"
check "API-RPC <site><get> by parent-id: lines added" "$ADDED" 0
check "  the sites it lists are the subdomain only, not the main domain" "$(xq inventory-site-get-parent '//result/id')" "$SUBD"
rpc inventory-site-get-main "<site><get><filter><id>$WS</id></filter><dataset><gen_info/></dataset></get></site>"
check "API-RPC <site><get> by id (the main domain): lines added" "$ADDED" 0
check "  the main domain's site status and GUID (the webspace GUID)" "$(xq inventory-site-get-main "concat(//gen_info/status, ',', //gen_info/guid = //gen_info/webspace-guid)")" "0,true"
rpc inventory-mail-get-prefs "<mail><get_prefs><filter><site-id>$WS</site-id><site-id>$SUBD</site-id></filter></get_prefs></mail>"
check "API-RPC <mail><get_prefs>: lines added" "$ADDED" 0
rpc inventory-webspace-get-missing "<webspace><get><filter><id>$WS</id><id>99999</id></filter>$WSDATA</get></webspace>"
check "API-RPC <webspace><get> naming an id that does not exist: that id's result is an error, the other ok" "$(xq inventory-webspace-get-missing "concat(//result[id='$WS']/status, ',', //result[filter-id='99999']/status)")" "ok,error"

# ---------------------------------------------------------------------------
say "4. the webspace's plan-items against pm_Domain::getPlanItems()"
px "plesk bin subscription --remove-custom-plan-item example.test -custom-plan-item-name $ITEM >/dev/null"
rpc inventory-webspace-get-locked "<webspace><get><filter><id>$WS</id></filter>$WSDATA</get></webspace>"
reads domain-plan-items example.test
check "a subscription whose item was removed by hand: locked, plan-items, getPlanItems()" "$(xq inventory-webspace-get-locked 'concat(//subscription/locked, ",", count(//data/plan-items/item))'),$ANSWER" "true,0,[]"
px 'plesk bin subscription --unlock-subscription example.test >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null'
px "plesk bin service_plan --remove-custom-plan-item 'Default Domain' -custom-plan-item-name $ITEM >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null"
rpc inventory-webspace-get-no-item "<webspace><get><filter><id>$WS</id></filter>$WSDATA</get></webspace>"
reads domain-plan-items example.test
check "no plan carries the item: locked, plan-items, getPlanItems()" "$(xq inventory-webspace-get-no-item 'concat(//subscription/locked, ",", count(//data/plan-items/item))'),$ANSWER" "false,0,[]"
note "an add-on plan carrying a hook plan item: neither plesk bin service_plan_addon nor <service-plan-addon><set> can add one (the set answers that plan-items is not expected), so it is not observed here"

# ---------------------------------------------------------------------------
# Section 6 (task S3-L1): the switch "Backup with Relical" read in bulk.
# MODEL rules 8 to 11 of the v2 working model: a subscription is switched
# on when its plan or any attached add-on plan grants the permission;
# a subscription locked by its own value keeps that value until it is
# synchronised. MODEL's expectation is printed as ok or NOTE (a
# difference is a fact for slice 4, not a failure); the two reads must
# agree with each other and with subscription_settings --info.
PERM=ext_permission_relical_relical_backup
WSPERM='<dataset><gen_info/><subscriptions/><plan-items/><permissions/></dataset>'
# expect <what> <observed> <MODEL's value>
expect() {
    if [ "$2" = "$3" ]; then
        N_OK=$((N_OK + 1))
        printf 'ok    %s: "%s" as MODEL expects\n' "$1" "$2"
    else
        N_NOTE=$((N_NOTE + 1))
        printf 'NOTE  %s: Plesk gives "%s", MODEL expects "%s" (a fact for slice 4)\n' "$1" "$2" "$3"
    fi
}
# median_max <values>: "median slowest" of the values, in seconds.
median_max() {
    printf '%s\n' "$@" | sort -g | awk '{v[NR] = $1} END {m = NR % 2 ? v[(NR + 1) / 2] : (v[NR / 2] + v[NR / 2 + 1]) / 2; printf "%.4f %.4f\n", m, v[NR]}'
}
# readperm <case>: reads the switch both ways and from subscription_settings
# --info; sets RPC_V, RPC_ADDED, PSA_V, PSA_ADDED, PHP_V, PHP_ADDED, INFO_V,
# LOCKED, SYNCED and prints them on one line.
readperm() {
    local before after
    rpc "s3l1-$1" "<webspace><get><filter><id>$WS</id></filter>$WSPERM</get></webspace>"
    RPC_ADDED=$ADDED
    RPC_V=$(xq "s3l1-$1" "string(//result[id='$WS']/data/permissions/permission[name='$PERM']/value)")
    LOCKED=$(xq "s3l1-$1" "string(//result[id='$WS']/data/subscriptions/subscription/locked)")
    SYNCED=$(xq "s3l1-$1" "string(//result[id='$WS']/data/subscriptions/subscription/synchronized)")
    before=$(px "wc -l < $LOG")
    PSA_V=$(px "plesk db -Ne \"SELECT p.value FROM domains d JOIN Subscriptions s ON s.object_type='domain' AND s.object_id=d.id JOIN SubscriptionProperties sp ON sp.subscription_id=s.id AND sp.name='permissionsId' JOIN Permissions p ON p.id=sp.value AND p.permission='$PERM' WHERE d.id=$WS\"")
    after=$(px "wc -l < $LOG")
    PSA_ADDED=$((after - before))
    reads psa-permission "$PERM"
    PHP_ADDED=$ADDED
    PHP_V=$(printf '%s' "$ANSWER" | docker exec -i "$P" /opt/psa/admin/bin/php -r '$a = json_decode(stream_get_contents(STDIN), true); foreach ($a["rows"] as $r) { if ($r["subscription_id"] !== "" && $r["name"] === $argv[1]) { echo $r["value"]; } }' -- example.test)
    INFO_V=$(px "plesk bin subscription_settings --info example.test" | awk -v p="$PERM" '$1 == p {print $2}')
    printf 'case %s: webspace get %s (locked %s, synchronized %s, %s lines added), plesk db %s (%s added), psa from PHP %s (%s added), subscription_settings --info %s\n' \
        "$1" "${RPC_V:-(none)}" "$LOCKED" "$SYNCED" "$RPC_ADDED" "${PSA_V:-(no row)}" "$PSA_ADDED" "${PHP_V:-(no row)}" "$PHP_ADDED" "${INFO_V:-(none)}"
    check "  case $1: the webspace get adds no line to panel.log" "$RPC_ADDED" 0
    check "  case $1: the psa query from PHP adds no line to panel.log" "$PHP_ADDED" 0
    check "  case $1: the webspace get, the psa query, the psa query from PHP and subscription_settings --info agree" "$RPC_V,$PSA_V,$PHP_V" "$INFO_V,$INFO_V,$INFO_V"
}

if [ -n "${ZIP:-}" ]; then
    say "6. the switch Backup with Relical ($PERM), read in bulk (task S3-L1)"
    px "plesk bin subscription --remove-subscription example.test -service-plan 'Facts Addon' >/dev/null"
    px "plesk bin service_plan_addon --create Backup >/dev/null"
    SET_ADDON="plesk bin service_plan_addon -u Backup -$PERM true"
    px "$SET_ADDON" >"$WORK/set-addon.txt" 2>&1 || { cat "$WORK/set-addon.txt"; die "Plesk refused to set $PERM on the add-on plan Backup (its words above): no route"; }
    echo "set on the add-on plan: $SET_ADDON"
    echo "  service_plan_addon --info Backup: $(px "plesk bin service_plan_addon --info Backup" | grep -i 'Backup with Relical' | tr -s ' ')"
    rpc s3l1-addon-guid "<service-plan-addon><get><filter><name>Backup</name></filter></get></service-plan-addon>"
    BACKUP_GUID=$(xq s3l1-addon-guid 'string(//result/guid)')
    [ -n "$BACKUP_GUID" ] || die "no GUID for the add-on plan Backup"
    attach() {
        rpc s3l1-attach "<webspace><add-subscription><filter><id>$WS</id></filter><plan-guid>$BACKUP_GUID</plan-guid></add-subscription></webspace>"
        check "  <webspace><add-subscription> with the add-on plan Backup's GUID" "$(xq s3l1-attach 'string(//result/status)')" ok
    }
    detach() {
        rpc s3l1-detach "<webspace><remove-subscription><filter><id>$WS</id></filter><plan-guid>$BACKUP_GUID</plan-guid></remove-subscription></webspace>"
        check "  <webspace><remove-subscription> with the add-on plan Backup's GUID" "$(xq s3l1-detach 'string(//result/status)')" ok
    }
    plan() { px "plesk bin service_plan -u 'Default Domain' -$PERM $1 >/dev/null"; }
    echo "set on the service plan: plesk bin service_plan -u 'Default Domain' -$PERM false|true"
    echo "  service_plan --info 'Default Domain' (as installed): $(px "plesk bin service_plan --info 'Default Domain'" | grep -i 'Backup with Relical' | tr -s ' ')"
    readperm 0-installed
    expect "case 0, as installed (the permission's default is false, so the plan is off)" "$INFO_V" false

    plan false
    attach
    readperm 1
    expect "case 1, the plan off and the add-on plan Backup attached" "$INFO_V" true

    plan true
    detach
    readperm 2
    expect "case 2, the plan on and no add-on plan" "$INFO_V" true

    plan false
    readperm 3
    expect "case 3, the plan off and the add-on plan removed" "$INFO_V" false

    attach
    readperm 4a
    expect "case 4a, the plan off and the add-on plan attached" "$INFO_V" true
    px "plesk bin subscription_settings --update example.test -$PERM false >/dev/null"
    plan true
    readperm 4b
    expect "case 4b, the subscription's own value false, then the plan on: the subscription is locked" "$LOCKED" true
    expect "case 4b, the locked subscription keeps its own value" "$INFO_V" false
    px 'plesk bin subscription --unlock-subscription example.test >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null'
    readperm 4c
    expect "case 4c, unlocked and synchronised: it follows the plan and the add-on plan" "$INFO_V,$LOCKED" true,false

    say "6b. timings, ten runs each, inside PHP as the inventory runs (and plesk db from the shell)"
    T_PLAIN=() T_PERM=() T_PHP=() T_DB=()
    for i in 1 2 3 4 5 6 7 8 9 10; do
        rpc s3l1-t-plain "<webspace><get><filter><id>$WS</id></filter>$WSDATA</get></webspace>"
        T_PLAIN+=("$(printf '%s' "$ANSWER" | sed -n 's/.*"seconds":"\([0-9.]*\)".*/\1/p')")
        rpc s3l1-t-perm "<webspace><get><filter><id>$WS</id></filter>$WSPERM</get></webspace>"
        T_PERM+=("$(printf '%s' "$ANSWER" | sed -n 's/.*"seconds":"\([0-9.]*\)".*/\1/p')")
        reads psa-permission "$PERM"
        T_PHP+=("$(printf '%s' "$ANSWER" | sed -n 's/.*"seconds":"\([0-9.]*\)".*/\1/p')")
        T_DB+=("$(px "a=\$(date +%s.%N); plesk db -Ne \"SELECT d.name, s.id, p.value FROM domains d JOIN Subscriptions s ON s.object_type='domain' AND s.object_id=d.id JOIN SubscriptionProperties sp ON sp.subscription_id=s.id AND sp.name='permissionsId' JOIN Permissions p ON p.id=sp.value AND p.permission='$PERM'\" >/dev/null; b=\$(date +%s.%N); awk -v a=\$a -v b=\$b 'BEGIN {printf \"%.4f\", b - a}'")")
    done
    echo "webspace get, inventory dataset (s): ${T_PLAIN[*]}"
    echo "webspace get, with <permissions/> (s): ${T_PERM[*]}"
    echo "psa query from PHP (s): ${T_PHP[*]}"
    echo "psa query with plesk db -Ne, wall (s): ${T_DB[*]}"
    read -r M_PLAIN X_PLAIN <<<"$(median_max "${T_PLAIN[@]}")"
    read -r M_PERM X_PERM <<<"$(median_max "${T_PERM[@]}")"
    read -r M_PHP X_PHP <<<"$(median_max "${T_PHP[@]}")"
    read -r M_DB X_DB <<<"$(median_max "${T_DB[@]}")"
    echo "median and slowest: webspace get $M_PLAIN $X_PLAIN; with <permissions/> $M_PERM $X_PERM; psa from PHP $M_PHP $X_PHP; plesk db $M_DB $X_DB"
    ADDED_PER_CALL=$(awk -v a="$X_PERM" -v b="$M_PLAIN" 'BEGIN {d = a - b; printf "%.4f", d < 0 ? 0 : d}')
    WS_1000=$(awk -v a="$X_PERM" 'BEGIN {printf "%.2f", 5 * a}')
    echo "1,000 subscriptions: five webspace gets of 200 ids; the slowest call with <permissions/> times five is $WS_1000 s, of which the switch adds at most $(awk -v d="$ADDED_PER_CALL" 'BEGIN {printf "%.2f", 5 * d}') s (slowest with it less median without, times five); the psa query is one query, slowest $X_PHP s from PHP. One subscription shows the cost of a call, not how it grows with 200 ids in it."
    check "the webspace get with <permissions/> for 1,000 subscriptions, worked out from one subscription, within the inventory's 50 seconds" "$(awk -v t="$WS_1000" 'BEGIN {print (t <= 50) ? "yes" : "no"}')" yes
    check "the psa query from PHP within the inventory's 50 seconds" "$(awk -v t="$X_PHP" 'BEGIN {print (t <= 50) ? "yes" : "no"}')" yes
else
    note "ZIP is not set: section 6 (the switch Backup with Relical, task S3-L1) is not run"
fi

# ---------------------------------------------------------------------------
say "5. clean up"
px 'plesk bin extension -u relicalfacts >/dev/null'
if [ -n "${ZIP:-}" ]; then px 'plesk bin extension -u relical >/dev/null'; fi
if [ -n "${OUT:-}" ]; then
    mkdir -p "$OUT"
    # docker cp cannot read the container's /tmp (a tmpfs): copy it out of there first.
    px "rm -rf /root/relical-reads && mkdir /root/relical-reads && cp $X/inventory-*.xml /root/relical-reads/"
    docker cp "$P:/root/relical-reads/." "$WORK/xml"
    find "$WORK/xml" -name 'inventory-*.xml' -exec cp {} "$OUT/" \;
    echo "XML written to $OUT"
fi
printf '\n%d checks: %d ok, %d not observable, %d FAIL\n' $((N_OK + N_FAIL + N_NOTE)) "$N_OK" "$N_NOTE" "$N_FAIL"
[ "$N_FAIL" = 0 ] || exit 1
echo PASS
