#!/usr/bin/env bash
#
# Pins the Plesk facts phase 3 rests on (plan task I2b), on the official
# plesk/plesk image, before the code that relies on them is written:
#
#   - API-RPC webspace gen_info (guid, status, owner) and the plan GUIDs
#     of a subscription, and how a customised subscription shows;
#   - site gen_info/guid of a subdomain and of the main domain, and
#     whether GUIDs and ids survive a rename, a move to a second
#     subscription and a change of owner;
#   - an ApiRpc hook (facts-ext/, a throwaway extension): what call() is
#     given, who pm_Session::getClient() is inside the call for each way
#     of authenticating, how Plesk renders a nested array, a JSON string
#     and a pm_Exception, and how non-ASCII request values arrive;
#   - the label of a hook plan item after the extension is upgraded.
#
# Each fact prints one line:
#   ok    the observed value agrees with the plan's assumption
#   DIFF  the observed value differs from the plan's assumption; the
#         script checks the observed (pinned) value, so a later Plesk that
#         behaves like the plan, or like neither, fails here
#   NOTE  a fact this image cannot show, with the reason Plesk gave
#   FAIL  the pinned value no longer holds (exit 1)
# The results are recorded in docs/contract/0.3.0-pinned-plesk.md.
#
# Usage:
#   panels/plesk/tests/docker/plesk-facts.sh
#
# Environment:
#   OUT=<dir>  also write every request and response XML exchanged with
#              agent.php to <dir> (the fixtures under
#              tests/fixtures/contract/api/plesk-xml/ were made this way)
#   KEEP=1     leave the container running afterwards (removed otherwise)
#
# Names: container relical-p3-i2b-plesk, a short-lived caller container
# relical-p3-i2b-caller and network relical-p3-i2b-net, so this never
# meets run.sh's fixed names; no port is published (every HTTP call runs
# inside the containers). The throwaway extension is installed only in
# this container, uninstalled at the end, and the container is removed.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
EXT=$ROOT/panels/plesk/tests/docker/facts-ext
NET=relical-p3-i2b-net
P=relical-p3-i2b-plesk
CALLER=relical-p3-i2b-caller
IMAGE=plesk/plesk:latest
WORK=$(mktemp -d)
X=/root/relical-facts      # where the container keeps the XML exchanged
PHP=/opt/psa/admin/bin/php
ADMIN_PASS='Adm1n-Pass-x7'
CUST_PASS='Cust1-Pass-x9'
ITEM=urn:ext:relicalfacts:plan-item-sdk:facts-item

cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        docker rm -f "$P" "$CALLER" >/dev/null 2>&1 || true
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

N_OK=0 N_DIFF=0 N_NOTE=0 N_FAIL=0
# fact <id> <what> <observed> <pinned> [<the plan's assumption>]
# Without the fifth argument the plan assumed the pinned value.
fact() {
    if [ "$3" != "$4" ]; then
        N_FAIL=$((N_FAIL + 1))
        printf 'FAIL  %s %s: observed "%s", pinned "%s"\n' "$1" "$2" "$3" "$4"
    elif [ $# -ge 5 ]; then
        N_DIFF=$((N_DIFF + 1))
        printf 'DIFF  %s %s: observed "%s"; the plan assumed %s\n' "$1" "$2" "$3" "$5"
    else
        N_OK=$((N_OK + 1))
        printf 'ok    %s %s: "%s"\n' "$1" "$2" "$3"
    fi
}
note() { N_NOTE=$((N_NOTE + 1)); printf 'NOTE  %s %s\n' "$1" "$2"; }

# api <name> <auth> < request: posts the request to agent.php inside the
# container and keeps request and response as $X/<name>-{request,response}.xml.
# auth: admin (login and password), admin-key, cust (login and password),
# cust-key, far-key (a key bound to another address), wrong (bad password).
api() {
    local h1 h2=
    case $2 in
        admin) h1="HTTP_AUTH_LOGIN: admin"; h2="HTTP_AUTH_PASSWD: $ADMIN_PASS" ;;
        cust) h1="HTTP_AUTH_LOGIN: cust1"; h2="HTTP_AUTH_PASSWD: $CUST_PASS" ;;
        wrong) h1="HTTP_AUTH_LOGIN: admin"; h2="HTTP_AUTH_PASSWD: not-the-password" ;;
        admin-key) h1="KEY: $ADMIN_KEY" ;;
        cust-key) h1="KEY: $CUST_KEY" ;;
        far-key) h1="KEY: $FAR_KEY" ;;
        *) die "api: unknown auth $2" ;;
    esac
    docker exec -i -e H1="$h1" -e H2="${h2:-X-Relical-Facts: 1}" -e N="$1" "$P" bash -c '
        cat > "'"$X"'/$N-request.xml"
        curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" \
            --data-binary @"'"$X"'/$N-request.xml" \
            https://127.0.0.1:8443/enterprise/control/agent.php > "'"$X"'/$N-response.xml"'
}
# xq <name> <xpath>: the XPath 1.0 result on <name>-response.xml, one node's
# text per line, or the value of a count(), string() or boolean expression.
xq() {
    docker exec "$P" "$PHP" -r '
        $d = new DOMDocument();
        if (!@$d->load($argv[1])) { echo "(not XML)\n"; exit; }
        $r = (new DOMXPath($d))->evaluate($argv[2]);
        if ($r instanceof DOMNodeList) { foreach ($r as $n) { echo $n->textContent, "\n"; } }
        elseif (is_bool($r)) { echo $r ? "true" : "false", "\n"; }
        else { echo $r, "\n"; }' -- "$X/$1-response.xml" "$2"
}
# facts <arg>...: the throwaway extension's facts.php (pm_Domain, pm_Client).
facts() { docker exec "$P" plesk bin extension --exec relicalfacts facts.php "$@"; }
# jq-free JSON reading: jget <json> <php expression on $j>
jget() { docker exec -i "$P" "$PHP" -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$2"'; echo is_bool($v) ? ($v ? "true" : "false") : (is_array($v) ? json_encode($v) : (string) $v), "\n";' <<<"$1"; }
isguid() { if [[ $1 =~ ^[0-9a-f][0-9a-f-]{7,63}$ ]]; then echo matches; else echo "no match"; fi; }
wsget() { printf '<packet><webspace><get><filter><id>%s</id></filter><dataset><gen_info/><subscriptions/></dataset></get></webspace></packet>' "$WS" | api "$1" admin; }
siteget() { printf '<packet><site><get><filter><id>%s</id></filter><dataset><gen_info/></dataset></get></site></packet>' "$2" | api "$1" admin; }
G=/packet/webspace/get/result/data/gen_info
SG=/packet/site/get/result/data/gen_info
CALL=/packet/extension/call/result

# ---------------------------------------------------------------------------
say "1. container"
docker rm -f "$P" "$CALLER" >/dev/null 2>&1 || true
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
px "mkdir -p $X && chmod 700 $X"
echo "image $IMAGE ($(docker image inspect -f '{{.Id}}' "$IMAGE" | cut -c1-19)): $(px 'plesk version | sed -n "s/^ *Product version: //p"'), licence lim_dom $(px "plesk bin keyinfo -l | sed -n 's/^lim_dom: //p'")"

say "2. test data and the throwaway extension"
px "PSA_PASSWORD='$ADMIN_PASS' plesk bin admin --set-admin-password -passwd '' >/dev/null"
IP=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
px "plesk bin customer --create cust1 -name 'Customer One' -passwd '$CUST_PASS' -email cust1@example.test >/dev/null"
px "plesk bin subscription --create example.test -owner cust1 -service-plan 'Default Domain' -ip $IP -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null"
px "plesk bin subdomain --create sub -domain example.test >/dev/null"
px "plesk bin service_plan_addon --create 'Facts Addon' >/dev/null"
px "plesk bin subscription --add-subscription example.test -service-plan 'Facts Addon' >/dev/null"
WS=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
SUBD=$(px "plesk db -Ne \"select id from domains where name='sub.example.test'\"")
CUST_ID=$(px "plesk db -Ne \"select id from clients where login='cust1'\"")
ADMIN_ID=$(px "plesk db -Ne \"select id from clients where login='admin'\"")
rm -rf "$WORK/ext" && cp -r "$EXT" "$WORK/ext"
# Package 1.0.1 is package 1.0.0 with its version string replaced
# (meta.xml, the plan item label, the ApiRpc echo).
cp -r "$EXT" "$WORK/ext2"
grep -rl '1\.0\.0' "$WORK/ext2" | xargs sed -i 's/1\.0\.0/1.0.1/g'
[ "$(grep -rc '1\.0\.1' "$WORK/ext2" | awk -F: '{s+=$2} END {print s}')" -ge 3 ] || die "package 1.0.1 was not built"
(cd "$WORK/ext" && zip -qr "$WORK/facts-1.0.0.zip" meta.xml plib)
(cd "$WORK/ext2" && zip -qr "$WORK/facts-1.0.1.zip" meta.xml plib)
docker cp "$WORK/facts-1.0.0.zip" "$P:/root/facts-1.0.0.zip"
docker cp "$WORK/facts-1.0.1.zip" "$P:/root/facts-1.0.1.zip"
px 'plesk bin extension -i /root/facts-1.0.0.zip >/dev/null'
px "plesk bin service_plan --add-custom-plan-item 'Default Domain' -custom-plan-item-name $ITEM >/dev/null"
echo "customer cust1 (id $CUST_ID), subscription example.test (id $WS) on Default Domain with add-on plan Facts Addon, subdomain sub (id $SUBD), extension relicalfacts 1.0.0, plan item $ITEM on Default Domain"

# ---------------------------------------------------------------------------
say "3. webspace gen_info and plan GUIDs (plan 8.1 step 1)"
wsget webspace-get-customer-owned
WS_GUID=$(xq webspace-get-customer-owned "string($G/guid)")
fact F01 "webspace gen_info/guid matches the inventory's GUID rule" "$(isguid "$WS_GUID")" matches
fact F02 "webspace gen_info/status of an active subscription" "$(xq webspace-get-customer-owned "string($G/status)")" 0
fact F03 "webspace gen_info/owner-id of a customer's subscription is the customer's id" "$(xq webspace-get-customer-owned "string($G/owner-id)")" "$CUST_ID"
fact F04 "webspace gen_info of a customer's subscription has owner-login" "$(xq webspace-get-customer-owned "boolean($G/owner-login)")" false \
    "gen_info/owner-login beside owner-id (read the login and type with pm_Client::getByClientId(owner-id) instead)"
PLAN_GUID=$(xq webspace-get-customer-owned "string(/packet/webspace/get/result/data/subscriptions/subscription/plan[1]/plan-guid)")
ADDON_GUID=$(xq webspace-get-customer-owned "string(/packet/webspace/get/result/data/subscriptions/subscription/plan[2]/plan-guid)")
fact F05 "plan-guid elements of the subscription (main plan and add-on plan)" "$(xq webspace-get-customer-owned "count(/packet/webspace/get/result/data/subscriptions/subscription/plan/plan-guid)")" 2
echo '<packet><service-plan><get><filter><name>Default Domain</name></filter></get></service-plan></packet>' | api service-plan-get admin
echo '<packet><service-plan-addon><get><filter><name>Facts Addon</name></filter></get></service-plan-addon></packet>' | api service-plan-addon-get admin
PLAN_ID=$(xq service-plan-get 'string(/packet/service-plan/get/result/id)')
fact F06 "service-plan get gives the main plan's GUID and id (plan-guid 1 is Default Domain)" "$(xq service-plan-get 'string(/packet/service-plan/get/result/guid)')" "$PLAN_GUID"
fact F07 "service-plan-addon get gives the add-on plan's GUID (plan-guid 2 is Facts Addon)" "$(xq service-plan-addon-get 'string(/packet/service-plan-addon/get/result/guid)')" "$ADDON_GUID"
# The plan does not say how main and add-on plans are told apart: only by
# which of service-plan get and service-plan-addon get knows the GUID.
fact F08 "elements beside plan-guid in a plan entry (nothing marks main or add-on)" "$(xq webspace-get-customer-owned "count(/packet/webspace/get/result/data/subscriptions/subscription/plan/*[name() != 'plan-guid'])")" 0
fact F09 "a subscription that follows its plan: locked, synchronized" "$(xq webspace-get-customer-owned 'concat(//subscription/locked, ",", //subscription/synchronized)')" "false,true"
fact F10 "pm_Domain::getPlanItems() of a subscription that follows its plan" "$(jget "$(facts example.test)" '$j["domains"]["example.test"]["plan_items"]')" '["facts-item"]'
px "plesk bin subscription --remove-custom-plan-item example.test -custom-plan-item-name $ITEM >/dev/null"
wsget webspace-get-customised
fact F11 "a subscription whose plan items were changed by hand: locked, synchronized" "$(xq webspace-get-customised 'concat(//subscription/locked, ",", //subscription/synchronized)')" "true,true" \
    "a customised subscription shows as not synchronised (synchronized=false); it shows locked=true and synchronized stays true"
fact F12 "pm_Domain::getPlanItems() of that subscription leaves out the plan's item" "$(jget "$(facts example.test)" '$j["domains"]["example.test"]["plan_items"]')" '[]'
px 'plesk bin subscription --unlock-subscription example.test >/dev/null && plesk bin subscription --sync-subscription example.test >/dev/null'
wsget webspace-get-resynced
fact F13 "after unlock and sync: locked, synchronized, plan items" "$(xq webspace-get-resynced 'concat(//subscription/locked, ",", //subscription/synchronized)'),$(jget "$(facts example.test)" '$j["domains"]["example.test"]["plan_items"]')" 'false,true,["facts-item"]'

say "4. suspension and gen_info/status"
px 'plesk bin subscription --webspace-off example.test >/dev/null 2>&1'
wsget webspace-get-suspended
siteget site-get-main-suspended "$WS"
siteget site-get-sub-suspended "$SUBD"
fact F14 "webspace gen_info/status after subscription --webspace-off (not 0)" "$(xq webspace-get-suspended "string($G/status)")" 1
fact F15 "site gen_info/status of the main domain and the subdomain after --webspace-off" "$(xq site-get-main-suspended "string($SG/status)"),$(xq site-get-sub-suspended "string($SG/status)")" "2,2"
px 'plesk bin subscription --webspace-on example.test >/dev/null 2>&1'
wsget webspace-get-reactivated
fact F16 "webspace gen_info/status after --webspace-on" "$(xq webspace-get-reactivated "string($G/status)")" 0
px 'plesk bin subscription --suspend example.test >/dev/null 2>&1'
wsget webspace-get-domain-suspended
siteget site-get-main-domain-suspended "$WS"
fact F17 "subscription --suspend (the main domain only): webspace status, main site status" "$(xq webspace-get-domain-suspended "string($G/status)"),$(xq site-get-main-domain-suspended "string($SG/status)")" "0,16" \
    "webspace gen_info/status non-zero whenever the subscription is suspended or disabled; a main domain suspended on its own leaves it 0 and shows only in its site gen_info/status"
px 'plesk bin site --on example.test >/dev/null 2>&1'
wsget webspace-get-domain-on
siteget site-get-main-domain-on "$WS"
fact F18 "after site --on: webspace status, main site status" "$(xq webspace-get-domain-on "string($G/status)"),$(xq site-get-main-domain-on "string($SG/status)")" "0,0"

say "5. domain GUIDs (plan 8.1 step 3) and pm_Domain"
siteget site-get-subdomain "$SUBD"
siteget site-get-main "$WS"
SUB_GUID=$(xq site-get-subdomain "string($SG/guid)")
fact F19 "site gen_info/guid of a subdomain matches the GUID rule" "$(isguid "$SUB_GUID")" matches
fact F20 "site gen_info of a subdomain: webspace-id and webspace-guid name its subscription" "$(xq site-get-subdomain "concat($SG/webspace-id, ',', $SG/webspace-guid)")" "$WS,$WS_GUID"
fact F21 "site gen_info/guid of the main domain is the webspace GUID" "$(xq site-get-main "string($SG/guid)")" "$WS_GUID"
J=$(facts example.test sub.example.test -- "$CUST_ID" "$ADMIN_ID")
fact F22 "pm_Domain::getGuid() equals the API-RPC guid (main domain, subdomain)" "$(jget "$J" '$j["domains"]["example.test"]["guid"] . "," . $j["domains"]["sub.example.test"]["guid"]')" "$WS_GUID,$SUB_GUID"
fact F23 "pm_Client::getByClientId(owner-id): login, isAdmin, isReseller, isClient" "$(jget "$J" 'implode(",", array_map("json_encode", $j["clients"]["'"$CUST_ID"'"]))')" '"cust1",false,false,true'
fact F24 "pm_Client::getByClientId(the administrator's id): isAdmin" "$(jget "$J" '$j["clients"]["'"$ADMIN_ID"'"]["is_admin"]')" true
ADDON_OUT=$(px "plesk bin site --create shop.example.test -webspace-name example.test -www-root shop 2>&1" || true)
if [ -n "$(px "plesk db -Ne \"select id from domains where name='shop.example.test'\"")" ]; then
    ADDON_ID=$(px "plesk db -Ne \"select id from domains where name='shop.example.test'\"")
    siteget site-get-addon "$ADDON_ID"
    ADDON_DOMAIN_GUID=$(xq site-get-addon "string($SG/guid)")
    fact F25 "site gen_info/guid of an add-on domain matches the GUID rule" "$(isguid "$ADDON_DOMAIN_GUID")" matches
else
    ADDON_ID=
    note F25 "add-on domain not observed: Plesk refused to create one: $(printf '%s' "$ADDON_OUT" | head -n 1)"
fi

say "6. GUIDs across renames"
px 'plesk bin subdomain --update sub -domain example.test -new_name sub2 >/dev/null'
siteget site-get-subdomain-renamed "$SUBD"
fact F26 "a renamed subdomain keeps its id and GUID" "$(xq site-get-subdomain-renamed "concat($SG/name, ',', /packet/site/get/result/id, ',', $SG/guid)")" "sub2.example.test,$SUBD,$SUB_GUID"
px 'plesk bin site --update example.test -new_name renamed.test >/dev/null'
wsget webspace-get-renamed
siteget site-get-subdomain-parent-renamed "$SUBD"
fact F27 "a renamed main domain keeps its webspace id and GUID" "$(xq webspace-get-renamed "concat($G/name, ',', /packet/webspace/get/result/id, ',', $G/guid)")" "renamed.test,$WS,$WS_GUID"
fact F28 "its subdomain follows the new name and keeps its GUID" "$(xq site-get-subdomain-parent-renamed "concat($SG/name, ',', $SG/guid)")" "sub2.renamed.test,$SUB_GUID"
J=$(facts renamed.test sub2.renamed.test)
fact F29 "pm_Domain after the renames: same GUIDs" "$(jget "$J" '$j["domains"]["renamed.test"]["guid"] . "," . $j["domains"]["sub2.renamed.test"]["guid"]')" "$WS_GUID,$SUB_GUID"
px 'plesk bin site --update renamed.test -new_name bücher.test >/dev/null'
wsget webspace-get-idn
fact F30 "a rename to an IDN: name, ascii-name, GUID" "$(xq webspace-get-idn "concat($G/name, ',', $G/ascii-name, ',', $G/guid)")" "bücher.test,xn--bcher-kva.test,$WS_GUID"
J=$(facts bücher.test xn--bcher-kva.test)
fact F31 "pm_Domain::getByName() takes the Unicode and the punycode name alike" "$(jget "$J" '$j["domains"]["bücher.test"]["id"] . "," . $j["domains"]["xn--bcher-kva.test"]["id"]')" "$WS,$WS"
px 'plesk bin site --update bücher.test -new_name example.test >/dev/null && plesk bin subdomain --update sub2 -domain example.test -new_name sub >/dev/null'

say "7. GUIDs across a move to a second subscription of the same customer"
SECOND_OUT=$(px "plesk bin subscription --create second.example.test -owner cust1 -service-plan 'Default Domain' -ip $IP -login seconduser -passwd 'Ex4mple-Pass-2' 2>&1" || true)
SECOND=$(px "plesk db -Ne \"select id from domains where name='second.example.test'\"")
if [ -n "$SECOND" ] && [ -n "$ADDON_ID" ]; then
    px 'plesk bin site --move shop.example.test -webspace-name second.example.test >/dev/null'
    siteget site-get-addon-moved "$ADDON_ID"
    fact F32 "an add-on domain moved to another subscription keeps id and GUID and names the new webspace" \
        "$(xq site-get-addon-moved "concat(/packet/site/get/result/id, ',', $SG/guid, ',', $SG/webspace-id)")" "$ADDON_ID,$ADDON_DOMAIN_GUID,$SECOND"
else
    note F32 "move not observed: Plesk refused the second subscription: $(printf '%s' "$SECOND_OUT" | head -n 1)"
fi

say "8. GUIDs across a change of owner"
px 'plesk bin subscription --change-owner example.test -owner admin >/dev/null'
wsget webspace-get-admin-owned
siteget site-get-subdomain-admin-owned "$SUBD"
fact F33 "an administrator's subscription: owner-login, and whether owner-id is there" "$(xq webspace-get-admin-owned "concat($G/owner-login, ',', boolean($G/owner-id))")" "admin,false" \
    "gen_info has owner-id and owner-login for every owner; an administrator's subscription has owner-login and no owner-id"
fact F34 "a change of owner keeps the webspace GUID and the subdomain GUID" "$(xq webspace-get-admin-owned "string($G/guid)"),$(xq site-get-subdomain-admin-owned "string($SG/guid)")" "$WS_GUID,$SUB_GUID"
px 'plesk bin subscription --change-owner example.test -owner cust1 >/dev/null'

# ---------------------------------------------------------------------------
say "9. the ApiRpc hook (plan 7b.1)"
ADMIN_KEY=$(px 'plesk bin secret_key --create -ip-address 127.0.0.1 -description relicalfacts-admin')
CUST_KEY=$(px 'plesk bin secret_key --create -login cust1 -ip-address 127.0.0.1 -description relicalfacts-cust')
FAR_KEY=$(px 'plesk bin secret_key --create -ip-address 192.0.2.10 -description relicalfacts-far')
fact F35 "secret keys are stored only as a hash (columns of SecretKeys)" "$(px "plesk db -Ne 'select group_concat(column_name order by ordinal_position) from information_schema.columns where table_schema=\"psa\" and table_name=\"SecretKeys\"'")" "id,clientId,hash,description,lookupId"
FLAT='<packet><extension><call><relicalfacts><echo><subscription_id>17</subscription_id><domain_name>example.test</domain_name><request_id>r-1</request_id></echo></relicalfacts></call></extension></packet>'
E=$CALL/relicalfacts/echo
for who in admin admin-key cust cust-key; do
    printf '%s' "$FLAT" | api "extension-echo-$who" "$who"
    printf '%s' '<packet><extension><call><relicalfacts><admin/></relicalfacts></call></extension></packet>' | api "extension-admin-check-$who" "$who"
done
for who in admin admin-key; do
    fact "F36-$who" "inside an ApiRpc call as the administrator ($who): login, is_admin, is_client" "$(xq "extension-echo-$who" "concat($E/caller/login, ',', $E/caller/is_admin, ',', $E/caller/is_client)")" "admin,1,"
    fact "F37-$who" "the administrator check lets the administrator ($who) through" "$(xq "extension-admin-check-$who" "concat($CALL/status, ',', $CALL/relicalfacts/admin/allowed)")" "ok,yes"
done
for who in cust cust-key; do
    fact "F38-$who" "a customer ($who) reaches the hook; inside it: login, is_admin, is_client" "$(xq "extension-echo-$who" "concat($CALL/status, ',', $E/caller/login, ',', $E/caller/is_admin, ',', $E/caller/is_client)")" "ok,cust1,,1"
    fact "F39-$who" "the hook's pm_Exception('Permission denied', 1006) for a customer ($who)" "$(xq "extension-admin-check-$who" "concat($CALL/status, ',', $CALL/errcode, ',', $CALL/errtext)")" "error,1006,Permission denied"
done
printf '%s' "$FLAT" | api extension-echo-far-key far-key
fact F40 "a secret key used from an address it is not bound to: refused before the hook" "$(xq extension-echo-far-key 'concat(/packet/system/status, ",", /packet/system/errcode)')" "error,11003"
printf '%s' "$FLAT" | api extension-echo-wrong-password wrong
fact F41 "a wrong password: refused before the hook" "$(xq extension-echo-wrong-password 'concat(/packet/system/status, ",", /packet/system/errcode)')" "error,1001"
fact F42 "what call() is given for flat fields (as JSON)" "$(xq extension-echo-admin "string($E/given_json)")" '{"echo":{"subscription_id":"17","domain_name":"example.test","request_id":"r-1"}}'
fact F43 "the response envelope: result status, then <relicalfacts><echo>" "$(xq extension-echo-admin "concat($CALL/status, ',', name($CALL/*[2]), ',', name($CALL/*[2]/*[1]))")" "ok,relicalfacts,echo"
fact F44 "a nested array in the answer: list, map, true, null, integer" "$(xq extension-echo-admin "concat(count($E/nested/list), ':', $E/nested/list[1], '/', $E/nested/list[2], ',', $E/nested/map/b/c, ',', $E/nested/flag, ',[', $E/nested/none, '],', $E/nested/number)")" "2:first/second,deep,1,[],7"
fact F45 "a false in the answer is rendered like null (an empty element)" "$(xq extension-echo-admin "concat('[', $E/caller/is_reseller, ']')")" "[]"
printf '%s' '<packet><extension><call><relicalfacts><echo><a><b>1</b></a><list>x</list><list>y</list><empty/></echo></relicalfacts></call></extension></packet>' | api extension-echo-nested-request admin
fact F46 "a nested request with a repeated element: what call() is given" "$(xq extension-echo-nested-request "string($E/given_json)")" '{"echo":{"a":{"b":"1"},"list":"y","empty":[]}}'
printf '%s' '<packet><extension><call><relicalfacts><json><subscription_id>17</subscription_id></json></relicalfacts></call></extension></packet>' | api extension-json admin
JSON=$(xq extension-json "string($CALL/relicalfacts/json/json)")
fact F47 "one JSON string in <json> comes back byte for byte (decoded: ok, list, text)" "$(jget "$JSON" 'json_encode([$j["ok"], $j["nested"]["list"], $j["text"]], JSON_UNESCAPED_UNICODE)')" '[true,["first","second"],"a<b & \"c\" '"'"'d'"'"' Ü \u2028"]'
fact F48 "the JSON answer's caller inside the call (administrator)" "$(jget "$JSON" 'json_encode($j["caller"])')" '{"login":"admin","id":"1","is_admin":true,"is_reseller":false,"is_client":false}'
printf '%s' '<packet><extension><call><relicalfacts><archive-get/></relicalfacts></call></extension></packet>' | api extension-unknown-op admin
fact F49 "a pm_Exception with another code reaches the caller with that code and text" "$(xq extension-unknown-op "concat($CALL/status, ',', $CALL/errcode, ',', $CALL/errtext)")" "error,1014,unknown operation: archive-get"
printf '<packet><extension><call><relicalfacts><echo><name>b\xc3\xbccher</name><other>\xc5\x82\xe2\x82\xac</other></echo></relicalfacts></call></extension></packet>' | api extension-echo-non-ascii admin
fact F50 "UTF-8 request values ü, ł, € as call() gets them, in hex (not UTF-8; the plan keeps every field ASCII)" \
    "$(px "LC_ALL=C grep -o '<given>.*</given>' $X/extension-echo-non-ascii-response.xml | sed 's#<given><name>b##; s#cher</name><other>#|#; s#</other></given>##' | tr -d '\n' | od -An -tx1 | tr -d ' \n'")" "fc7cc582a4"

say "10. the plan item label across an upgrade (plan 8.6 step 6)"
UUID1=$(px "plesk bin custom_plan_items --list | grep -A2 '^Item name: $ITEM\$' | sed -n 's/^Item UUID: //p'")
fact F51 "the plan item's label (custom_plan_items --list hint) under package 1.0.0" "$(px "plesk bin custom_plan_items --list | grep -A6 '^Item name: $ITEM\$' | sed -n 's/^Item hint: //p'")" "Relical facts item, package 1.0.0"
px 'plesk bin extension -i /root/facts-1.0.1.zip >/dev/null'
fact F52 "the installed version after installing package 1.0.1 over 1.0.0" "$(px "plesk db -Ne \"select version from Modules where name='relicalfacts'\"")" 1.0.1
fact F53 "the plan item's label after the upgrade" "$(px "plesk bin custom_plan_items --list | grep -A6 '^Item name: $ITEM\$' | sed -n 's/^Item hint: //p'")" "Relical facts item, package 1.0.1"
fact F54 "the plan item keeps its UUID and stays on the plan" "$(px "plesk bin custom_plan_items --list | grep -A2 '^Item name: $ITEM\$' | sed -n 's/^Item UUID: //p'"),$(px "plesk bin service_plan --show-custom-plan-items 'Default Domain' | grep -c '^Item name: $ITEM\$'")" "$UUID1,1"
px "u=\$(plesk login admin | head -n 1); c=$X/cookies; rm -f \$c; curl -sk -c \$c -b \$c -o /dev/null \"https://127.0.0.1:8443/login?secret=\${u##*secret=}\"; curl -sk -c \$c -b \$c -L -o $X/plan-page.html https://127.0.0.1:8443/admin/customer-service-plan/edit/id/$PLAN_ID"
fact F55 "the label the plan's page shows after the upgrade" "$(px "grep -o 'Relical facts item, package [0-9.]*' $X/plan-page.html | sort -u | tr '\n' ' '")" "Relical facts item, package 1.0.1 "
# One development run's first call after the upgrade still answered 1.0.0
# (not reproduced in eight later upgrades), so the calls are repeated, one
# a second, and the number of stale answers is printed.
printf '%s' "$FLAT" | api extension-echo-after-upgrade admin
PKG=$(xq extension-echo-after-upgrade "string($E/package)")
FIRST=$PKG STALE=0
while [ "$PKG" != 1.0.1 ] && [ "$STALE" -lt 30 ]; do
    STALE=$((STALE + 1))
    sleep 1
    printf '%s' "$FLAT" | api extension-echo-after-upgrade-retry admin
    PKG=$(xq extension-echo-after-upgrade-retry "string($E/package)")
done
echo "the first call after the upgrade answered package $FIRST; $STALE more call(s) until 1.0.1"
fact F56 "the ApiRpc hook runs the new package's code within 30 s of the upgrade" "$PKG" 1.0.1

say "11. clean up"
px 'plesk bin extension -u relicalfacts >/dev/null'
fact F57 "uninstalling removes the extension and takes its item off the plan" "$(px 'plesk bin extension --list | grep -c "^relicalfacts " || true'),$(px "plesk bin service_plan --show-custom-plan-items 'Default Domain' | grep -c '^Item name: $ITEM\$' || true")" "0,0"
if [ -n "${OUT:-}" ]; then
    mkdir -p "$OUT"
    docker cp "$P:$X/." "$WORK/xml"
    find "$WORK/xml" -name '*.xml' -exec cp {} "$OUT/" \;
    echo "XML exchanged with agent.php written to $OUT"
fi

printf '\n%d facts: %d agree with the plan, %d differ from it (pinned), %d not observable here, %d FAIL\n' \
    $((N_OK + N_DIFF + N_NOTE + N_FAIL)) "$N_OK" "$N_DIFF" "$N_NOTE" "$N_FAIL"
[ "$N_FAIL" = 0 ] || exit 1
echo PASS
