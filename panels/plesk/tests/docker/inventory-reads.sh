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
#
# Names: container relical-p3-e4-reads-plesk and network
# relical-p3-e4-reads-net; no port is published. The throwaway extension
# of plesk-facts.sh (facts-ext/, id relicalfacts) is installed only in
# this container, which is removed at the end.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
EXT=$ROOT/panels/plesk/tests/docker/facts-ext
NET=relical-p3-e4-reads-net
P=relical-p3-e4-reads-plesk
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
(cd "$WORK/ext" && zip -qr "$WORK/facts.zip" meta.xml plib)
docker cp "$WORK/facts.zip" "$P:/root/facts.zip"
px 'plesk bin extension -i /root/facts.zip >/dev/null'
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
say "5. clean up"
px 'plesk bin extension -u relicalfacts >/dev/null'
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
