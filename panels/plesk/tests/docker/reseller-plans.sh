#!/usr/bin/env bash
#
# Plans owned by resellers (task E4b, fact F60 of
# docs/contract/0.3.0-pinned-plesk.md), on the official plesk/plesk
# image: the API-RPC answers the inventory's plan reads rest on, and the
# real extension's plan-items inventory of a subscription that follows a
# reseller's service plan and add-on plan.
#
# The image's trial licence allows one client account, and that account
# can be a reseller when no customer exists. So this script has no
# customer: one reseller res1 owns the service plan "Reseller Plan" (with
# the plan items relical-mail and relical-web) and the add-on plan
# "Reseller Addon" (no plan item: neither plesk bin nor API-RPC can put
# a hook plan item on an add-on plan, inventory-reads.sh), and the
# subscription r.example.test, owned by res1, follows both.
#
# Each check prints one line:
#   ok    the observed value is the pinned one
#   FAIL  the observed value differs from the pinned one (exit 1)
#
# Usage (needs the package of this checkout, `make plesk-ext`):
#   panels/plesk/tests/docker/reseller-plans.sh
#
# Nothing leaves the workstation except the image's own apt request for
# openssh-client, which the extension's install needs.
#
# Environment:
#   ZIP=<path> the package to install (default dist/relical-0.3.0.zip)
#   OUT=<dir>  also write the request and response XML of every API-RPC
#              read to <dir> (the reseller-*.xml fixtures under
#              tests/fixtures/contract/api/plesk-xml/ were made this way)
#   KEEP=1     leave the container running afterwards (removed otherwise)
#
# Names: container relical-p3-e4b-plesk and network relical-p3-e4b-net;
# no port is published. The throwaway extension of plesk-facts.sh
# (facts-ext/, id relicalfacts) makes the API-RPC reads; both extensions
# are installed only in this container, which is removed at the end.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
EXT=$ROOT/panels/plesk/tests/docker/facts-ext
ZIP=${ZIP:-$ROOT/dist/relical-0.3.0.zip}
NET=relical-p3-e4b-net
P=relical-p3-e4b-plesk
IMAGE=plesk/plesk:latest
WORK=$(mktemp -d)
X=/tmp/relical-reseller    # requests and responses, readable by the extension
RR=/opt/psa/admin/sbin/modules/relical/relical-root
MAIL=urn:ext:relical:plan-item-sdk:relical-mail
WEB=urn:ext:relical:plan-item-sdk:relical-web

[ -f "$ZIP" ] || { echo "FAIL: $ZIP is missing (make plesk-ext)" >&2; exit 1; }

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

N_OK=0 N_FAIL=0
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

# rpc <name> <request without packet>: one API-RPC read through pm_ApiRpc,
# kept as $X/<name>-{request,response}.xml.
rpc() {
    printf '%s' "$2" | docker exec -i "$P" bash -c "cat > $X/$1.in && chmod 644 $X/$1.in"
    docker exec "$P" plesk bin extension --exec relicalfacts reads.php rpc "$1" "$X/$1.in" >/dev/null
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
RESELLERS='<reseller><get><filter><all/></filter><dataset><gen-info/></dataset></get></reseller>'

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
echo "image $IMAGE ($(docker image inspect -f '{{.Id}}' "$IMAGE" | cut -c1-19))"

# ---------------------------------------------------------------------------
say "2. the reseller list of a server without resellers"
rm -rf "$WORK/ext" && cp -r "$EXT" "$WORK/ext"
(cd "$WORK/ext" && zip -qr "$WORK/facts.zip" meta.xml plib)
docker cp "$WORK/facts.zip" "$P:/root/facts.zip"
px 'plesk bin extension -i /root/facts.zip >/dev/null'
px "mkdir -p $X && chmod 777 $X"
check "no reseller and no customer yet" "$(px "plesk db -Ne \"select count(*) from clients where type in ('reseller', 'client')\"")" 0
rpc reseller-get-none "$RESELLERS"
check "<reseller><get> with <all/> and no reseller: results, status, ids, data" \
    "$(xq reseller-get-none 'concat(count(//reseller/get/result), ",", //reseller/get/result/status, ",", count(//reseller/get/result/id), ",", count(//reseller/get/result/data))')" "1,ok,0,0"

# ---------------------------------------------------------------------------
say "3. a reseller's plans and its subscription"
IP=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
px "plesk bin reseller --create res1 -name 'Reseller One' -passwd 'Res1-Pass-x8' -email res1@example.test >/dev/null"
px "plesk bin ip_pool --add $IP -type shared -owner res1 >/dev/null"
px "plesk bin service_plan --create 'Reseller Plan' -owner res1 >/dev/null"
px "plesk bin service_plan_addon --create 'Reseller Addon' -owner res1 >/dev/null"
RES_ID=$(px "plesk db -Ne \"select id from clients where login='res1'\"")
check "res1 is a reseller" "$(px "plesk db -Ne \"select type from clients where id=$RES_ID\"")" reseller
# The extension's install needs ssh-keygen, which the image lacks (as in run.sh).
px 'command -v ssh-keygen >/dev/null || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq openssh-client >/dev/null; }' \
    || die "could not install openssh-client in the Plesk container"
docker cp "$ZIP" "$P:/root/relical.zip"
px 'plesk bin extension -i /root/relical.zip >/dev/null'
for item in "$MAIL" "$WEB"; do
    px "plesk bin service_plan --add-custom-plan-item 'Reseller Plan' -owner res1 -custom-plan-item-name $item >/dev/null"
done
px "plesk bin subscription --create r.example.test -owner res1 -service-plan 'Reseller Plan' -ip $IP -login ruser -passwd 'Rus3r-Pass-x5' >/dev/null"
px "plesk bin subscription --add-subscription r.example.test -service-plan 'Reseller Addon' >/dev/null"
WS=$(px "plesk db -Ne \"select id from domains where name='r.example.test'\"")
echo "reseller res1 (id $RES_ID), subscription r.example.test (id $WS) on its plan Reseller Plan and its add-on plan Reseller Addon"

rpc reseller-webspace-get "<webspace><get><filter><id>$WS</id></filter><dataset><gen_info/><subscriptions/><plan-items/></dataset></get></webspace>"
PLAN_GUID=$(xq reseller-webspace-get 'string(//subscription/plan[1]/plan-guid)')
ADDON_GUID=$(xq reseller-webspace-get 'string(//subscription/plan[2]/plan-guid)')
check "the subscription follows two plans, and its owner is the reseller" \
    "$(xq reseller-webspace-get 'concat(count(//subscription/plan), ",", //gen_info/owner-id)')" "2,$RES_ID"
[ -n "$PLAN_GUID" ] && [ -n "$ADDON_GUID" ] || die "the subscription names no plan GUID"

rpc reseller-get "$RESELLERS"
check "<reseller><get> with <all/>: results, status, id, login" \
    "$(xq reseller-get 'concat(count(//reseller/get/result), ",", //reseller/get/result/status, ",", //reseller/get/result/id, ",", //reseller/get/result/data/gen-info/login)')" "1,ok,$RES_ID,res1"

G="<guid>$PLAN_GUID</guid><guid>$ADDON_GUID</guid>"
rpc reseller-service-plan-get-admin "<service-plan><get><filter>$G</filter></get></service-plan>"
check "the administrator's <service-plan><get> by the reseller's GUIDs: both 1013" \
    "$(xq reseller-service-plan-get-admin "concat(//result[guid='$PLAN_GUID']/errcode, ',', //result[guid='$ADDON_GUID']/errcode)")" "1013,1013"
rpc reseller-service-plan-addon-get-admin "<service-plan-addon><get><filter>$G</filter></get></service-plan-addon>"
check "the administrator's <service-plan-addon><get> by the reseller's GUIDs: both 1013" \
    "$(xq reseller-service-plan-addon-get-admin "concat(//result[guid='$PLAN_GUID']/errcode, ',', //result[guid='$ADDON_GUID']/errcode)")" "1013,1013"
rpc reseller-service-plan-get-owner "<service-plan><get><filter>$G</filter><owner-id>$RES_ID</owner-id></get></service-plan>"
check "<service-plan><get> with <owner-id>: the plan ok with its owner-id, no owner-login, its two items; the add-on plan 1013" \
    "$(xq reseller-service-plan-get-owner "concat(//result[guid='$PLAN_GUID']/status, ',', //result[guid='$PLAN_GUID']/owner-id, ',', count(//result[guid='$PLAN_GUID']/owner-login), ',', count(//result[guid='$PLAN_GUID']/plan-items/item), ',', //result[guid='$ADDON_GUID']/errcode)")" "ok,$RES_ID,0,2,1013"
rpc reseller-service-plan-addon-get-owner "<service-plan-addon><get><filter>$G</filter><owner-id>$RES_ID</owner-id></get></service-plan-addon>"
check "<service-plan-addon><get> with <owner-id>: the add-on plan ok with its owner-id, no plan items; the service plan 1013" \
    "$(xq reseller-service-plan-addon-get-owner "concat(//result[guid='$ADDON_GUID']/status, ',', //result[guid='$ADDON_GUID']/owner-id, ',', count(//result[guid='$ADDON_GUID']/plan-items/item), ',', //result[guid='$PLAN_GUID']/errcode)")" "ok,$RES_ID,0,1013"

# ---------------------------------------------------------------------------
say "4. the extension's plan-items inventory"
px 'printf "%s\n" "<?php" "pm_Context::init(\"relical\");" "pm_Settings::set(\$argv[1], \$argv[2]);" > /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
px "/opt/psa/admin/bin/php -dauto_prepend_file=sdk.php /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php scope plan-items"
px 'rm /opt/psa/admin/plib/modules/relical/scripts/zz-test-set.php'
px "$RR inventory.php" > "$WORK/inv.json" || die "the plan-items inventory failed: $(cat "$WORK/inv.json")"
check "r.example.test is in the inventory, with relical-web's features" \
    "$(jq -c '[.subscriptions[] | select(.name == "r.example.test") | .features | length > 0]' "$WORK/inv.json")" "[true]"
check "relical-mail archives its main domain by the plan" \
    "$(jq -c '[.subscriptions[] | select(.name == "r.example.test") | .archive.domains[] | [.name, .enabled_by]]' "$WORK/inv.json")" '[["r.example.test",["plan"]]]'
check "no skipped line" "$(jq -c '.skipped' "$WORK/inv.json")" "[]"

# ---------------------------------------------------------------------------
say "5. clean up"
px 'plesk bin extension -u relicalfacts >/dev/null'
if [ -n "${OUT:-}" ]; then
    mkdir -p "$OUT"
    # docker cp cannot read the container's /tmp (a tmpfs): copy it out of there first.
    px "rm -rf /root/relical-reseller && mkdir /root/relical-reseller && cp $X/reseller-*.xml /root/relical-reseller/"
    docker cp "$P:/root/relical-reseller/." "$WORK/xml"
    # The reseller list's gen-info carries the test password's hash: it
    # is kept out of the fixtures, the element stays.
    for f in "$WORK"/xml/reseller-*.xml; do
        sed 's#<password>[^<]*</password>#<password>(removed)</password>#g' "$f" > "$OUT/$(basename "$f")"
    done
    echo "XML written to $OUT (password hashes removed)"
fi
printf '\n%d checks: %d ok, %d FAIL\n' $((N_OK + N_FAIL)) "$N_OK" "$N_FAIL"
[ "$N_FAIL" = 0 ] || exit 1
echo PASS
