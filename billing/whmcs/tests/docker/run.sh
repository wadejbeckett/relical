#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
#
# Docker Plesk test of Relical for WHMCS's control client (plan D7, level 5;
# task W23). The module's own ControlClient, over its own CurlTransport,
# against the real Relical for Plesk hook in the official Plesk image.
#
# The panel is set up by the Plesk extension's own Docker test
# (panels/plesk/tests/docker/run.sh, steps 1 to 4: Plesk, the test
# subscription example.test with its subdomain sub.example.test, the
# customer cust1, the extension installed, the destination and the email
# archiving settings saved, the Storage Box's host key trusted). Then a PHP
# container on the panel's network stands in for the WHMCS server: every
# call is made there by client.php, through ControlClient, with a Plesk
# secret key bound to that container's address and the panel's certificate
# pinned (verification stays on). TEST-PLAN.md lists what each step proves.
#
# Usage (the Plesk containers are large, so the run takes the same lock as
# the extension's Docker test):
#   make plesk-ext && flock /tmp/relical-docker-plesk.lock billing/whmcs/tests/docker/run.sh
#
# Needs docker, openssl and jq on the workstation, the images plesk/plesk,
# atmoz/sftp:alpine and a PHP image with curl (php:8.4-cli by default,
# RELICAL_WHMCS_PHP_IMAGE names another; it is never pulled here).
#
# Environment:
#   ZIP=<path>     the extension's package (default dist/relical-0.3.0.zip)
#   NAME=<prefix>  containers <prefix>-plesk, -sftp and -client, network
#                  <prefix>-net (default relical-whmcs)
#   KEEP=1         leave the containers running afterwards
#
# No port is published. Exit 0 means every check passed; the first failed
# check stops the run with "FAIL: ...". Every check reads what the call
# answered (the typed result, the decoded answer, the module log), never
# an exit code alone.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
ZIP=${ZIP:-$ROOT/dist/relical-0.3.0.zip}
NAME=${NAME:-relical-whmcs}
P=$NAME-plesk SFTP=$NAME-sftp NET=$NAME-net C=$NAME-client
IMAGE=${RELICAL_WHMCS_PHP_IMAGE:-php:8.4-cli}
CLIENT=$ROOT/billing/whmcs/tests/docker/client.php
WORK=$(mktemp -d)

cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        docker rm -f "$C" "$P" "$SFTP" >/dev/null 2>&1 || true
        docker network rm "$NET" >/dev/null 2>&1 || true
    else
        echo "KEEP=1: containers $P, $SFTP and $C are still running"
    fi
    rm -rf "$WORK"
    exit $code
}
trap cleanup EXIT

say() { printf '\n== %s\n' "$*"; }
ok() { printf 'ok   %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
px() { docker exec "$P" bash -c "$1"; }
# jt <file> <jq filter>: the filter holds for the JSON file.
jt() { jq -e "$2" "$1" >/dev/null 2>&1; }
# The core as root runs it, and the root entry point of the extension.
R='/usr/local/lib/relical/relical -config /etc/relical/config.json'
RR=/opt/psa/admin/bin/modules/relical/relical-root

# call <name> <key> <operation> [<client.php option>]...: one control call
# through ControlClient in the client container, with the key of that name
# (admin, cust, far) and the pinned certificate; the output of client.php
# is kept as $WORK/<name>.json. Without --pin among the options the
# panel's own pin is used.
call() {
    local name=$1 key=$2 op=$3 pin=(--pin "$PIN")
    shift 3
    case " $* " in *' --pin '*) pin=() ;; esac
    docker exec "$C" php "$CLIENT" --host "$PIP" --key-file "/tmp/w/$key.key" "${pin[@]}" \
        --log /tmp/w/module.log --op "$op" "$@" > "$WORK/$name.json" 2> "$WORK/$name.err" \
        || fail "client.php $op ($name) did not run: $(cat "$WORK/$name.err")"
    jq -e 'has("ok") and .replace_vars_hold_key == true and .log_entries >= 1' "$WORK/$name.json" >/dev/null \
        || fail "$name: no answer, or the key was not given to logModuleCall as a value to mask: $(cat "$WORK/$name.json")"
}
# shaped <name>: the answer of <name> has exactly the fields of its fixture,
# each of a JSON type the contract's fixtures have at that path.
shaped() {
    jt "$WORK/$1.json" '.shape.extra == [] and .shape.missing == [] and .shape.types == []' \
        || fail "$1: the real answer differs from its contract fixture: $(jq -c '.shape' "$WORK/$1.json")"
}
# res <name> <jq filter>: the filter holds for the typed result of <name>.
res() { jt "$WORK/$1.json" ".ok and (.result | $2)" || fail "$1: $(jq -c '.' "$WORK/$1.json")"; }
# refused <name> <exception class> <field> <value>: the call was refused
# with that exception, error.<field> being <value>.
refused() {
    jt "$WORK/$1.json" "(.ok | not) and .error.class == \"$2\" and (.error.$3 | tostring) == \"$4\"" \
        || fail "$1 was not refused with $2 ($3 $4): $(jq -c '.' "$WORK/$1.json")"
}
# SUBT: the client.php options naming sub.example.test by its ids.
SUBT() { printf -- '--subscription-id\n%s\n--domain-id\n%s\n' "$DOM" "$SUB"; }
inv_entry() { px "$RR inventory.php" | jq -c --arg g "$1" '[.subscriptions[].archive.domains[]? | select(.guid == $g) | [.name, .enabled_by, .frozen_by]][0]'; }

[ -f "$ZIP" ] || fail "$ZIP is missing; run make plesk-ext first"
[ -f "$CLIENT" ] || fail "$CLIENT is missing"
command -v jq >/dev/null || fail "jq is not installed"
command -v openssl >/dev/null || fail "openssl is not installed"
docker image inspect "$IMAGE" >/dev/null 2>&1 || fail "the PHP image $IMAGE is not on this machine"

# ---------------------------------------------------------------------------
say "1. the panel, set up by the extension's Docker test (its steps 1 to 4)"
docker rm -f "$C" >/dev/null 2>&1 || true
NAME=$NAME STOP_AFTER=4 ZIP=$ZIP "$ROOT/panels/plesk/tests/docker/run.sh" > "$WORK/plesk-setup.log" 2>&1 \
    || { tail -n 40 "$WORK/plesk-setup.log"; fail "the extension's Docker test did not set the panel up"; }
grep -q '^STOP_AFTER=4: stopped before step 5\. ' "$WORK/plesk-setup.log" || { tail -n 40 "$WORK/plesk-setup.log"; fail "the extension's Docker test did not stop after step 4"; }
grep -q '^FAIL' "$WORK/plesk-setup.log" && fail "the extension's Docker test reported a failure"
PIP=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$P")
[ -n "$PIP" ] || fail "the Plesk container has no address on $NET"
DOM=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
SUB=$(px "plesk db -Ne \"select id from domains where name='sub.example.test'\"")
[ -n "$DOM" ] && [ -n "$SUB" ] || fail "example.test or sub.example.test is missing"
ok "Plesk at $PIP: example.test (id $DOM), sub.example.test (id $SUB), Relical for Plesk $(px '/usr/local/lib/relical/relical version' | jq -r .version) installed and set up ($(grep -c '^ok ' "$WORK/plesk-setup.log") ok lines)"

# ---------------------------------------------------------------------------
say "2. the panel's certificate, pinned as the tls_pins setting pins it"
# Plesk's own certificate does not name the address the module calls, so
# the panel gets a self-signed one that does (the case tls_pins exists for).
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj '/CN=plesk.example.test' \
    -addext "subjectAltName=DNS:plesk.example.test,IP:$PIP" \
    -keyout "$WORK/panel.key" -out "$WORK/panel.crt" 2>/dev/null || fail "openssl could not make the panel's certificate"
docker cp "$WORK/panel.key" "$P:/root/panel.key"
docker cp "$WORK/panel.crt" "$P:/root/panel.crt"
px "chmod 600 /root/panel.key"
# -default makes it the certificate that secures the panel itself.
px "plesk bin certificate --create relical-whmcs-test -admin -key-file /root/panel.key -cert-file /root/panel.crt -default >/dev/null"
PIN=$(openssl x509 -in "$WORK/panel.crt" -outform DER | sha256sum | cut -c1-64)
timeout 120 bash -c "until [ \"\$(openssl s_client -connect $PIP:8443 </dev/null 2>/dev/null | openssl x509 -outform DER 2>/dev/null | sha256sum | cut -c1-64)\" = $PIN ]; do sleep 3; done" \
    || fail "the panel does not serve the new certificate on 8443"
ok "the panel serves a self-signed certificate for plesk.example.test and $PIP, SHA-256 $PIN"

# ---------------------------------------------------------------------------
say "3. the WHMCS side: a PHP container on the panel's network, and the keys"
docker run -d --name "$C" --network "$NET" --user "$(id -u):$(id -g)" \
    -v "$ROOT:$ROOT:ro" "$IMAGE" sleep infinity >/dev/null
CIP=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$C")
[ -n "$CIP" ] || fail "the client container has no address on $NET"
docker exec "$C" php -r 'exit(extension_loaded("curl") && extension_loaded("dom") ? 0 : 1);' || fail "$IMAGE lacks curl or dom"
docker exec "$C" sh -c 'umask 077 && mkdir /tmp/w && : > /tmp/w/module.log'
# keyfile <name> <key>: the key into the client container, never on a command line.
keyfile() { printf '%s\n' "$2" | docker exec -i "$C" sh -c "umask 077 && cat > /tmp/w/$1.key"; }
ADMIN_KEY=$(px "plesk bin secret_key --create -ip-address $CIP -description relical-whmcs-test")
CUST_KEY=$(px "plesk bin secret_key --create -login cust1 -ip-address $CIP -description relical-whmcs-test-customer")
FAR_KEY=$(px "plesk bin secret_key --create -ip-address 192.0.2.10 -description relical-whmcs-test-far")
for k in "$ADMIN_KEY" "$CUST_KEY" "$FAR_KEY"; do [[ $k =~ ^[[:graph:]]{16,}$ ]] || fail "plesk bin secret_key --create gave '$k'"; done
keyfile admin "$ADMIN_KEY"
keyfile cust "$CUST_KEY"
keyfile far "$FAR_KEY"
ok "client container $C at $CIP; the administrator's key and cust1's key bound to $CIP, a third key bound to 192.0.2.10"

# ---------------------------------------------------------------------------
say "4. who may call: info with each key, and a wrong pin"
call info admin info --fixture info
shaped info
res info '.apiVersion == 1 and .serverId == "plesk.example.test" and .planItem == "relical-mail" and (.extensionVersion | startswith("0.3.0"))
    and (["info","subscription-get","archive-get","archive-enable","archive-freeze","archive-unfreeze","archive-end","usage"] - .operations == [])'
call info-cust cust info
refused info-cust PermissionDeniedException plesk_code 1006
call info-far far info
refused info-far PleskErrorException plesk_code 11003
call info-pin admin info --pin "$(printf '0%.0s' $(seq 64))"
refused info-pin TransportException code null
jt "$WORK/info-pin.json" '.error.message | test("pinned fingerprint")' || fail "a wrong pin was refused for another reason: $(jq -c .error "$WORK/info-pin.json")"
jt "$WORK/info-pin.json" '.answer == null' || fail "a call with a wrong pin got an answer"
ok "the administrator's key: info as its fixture (API 1, server plesk.example.test, every operation the module uses); cust1's key: 1006; a key bound to 192.0.2.10: 11003; a wrong pin: refused before anything is sent"

# ---------------------------------------------------------------------------
say "5. subscription-get, and a customer's archive-enable changes nothing"
# The subdomain gets its own mail service and a mailbox, as in step 14 of
# the extension's test.
px "plesk bin site --update sub.example.test -mail_service true >/dev/null 2>&1"
px "plesk bin mail --create shopper@sub.example.test -passwd 'Sh0p-Pass-9876' -mailbox true >/dev/null"
px 'for i in 1 2 3; do printf "From: bob@example.test\r\nTo: shopper@sub.example.test\r\nSubject: order %s\r\n\r\nAn order.\r\n" $i | doveadm save -u shopper@sub.example.test; done'
call sget admin subscription-get --subscription-id "$DOM" --fixture subscription-get
shaped sget
res sget '.id == "'"$DOM"'" and .name == "example.test" and .panelStatus == "active"
    and ([.domains[] | .domain.name] | sort == ["example.test", "sub.example.test"])
    and ([.domains[] | select(.domain.name == "example.test") | .main] == [true])
    and ([.domains[] | select(.domain.name == "sub.example.test") | [.main, .mail, .archive, .domain.id]] == [[false, true, "off", "'"$SUB"'"]])'
SUBGUID=$(jq -r '.result.domains[] | select(.domain.name == "sub.example.test") | .domain.guid' "$WORK/sget.json")
[[ $SUBGUID =~ ^[0-9a-f-]{36}$ ]] || fail "the subdomain's GUID is '$SUBGUID'"
call sget-name admin subscription-get --subscription-name example.test --addon 101
res sget-name '.id == "'"$DOM"'" and ([.domains[] | .domain.guid] | index("'"$SUBGUID"'") != null)'
jt "$WORK/sget-name.json" '.answer.subscription.id == "'"$DOM"'"' || fail "subscription-get by name: $(jq -c . "$WORK/sget-name.json")"
call get0 admin archive-get $(SUBT) --fixture archive-get
shaped get0
res get0 '(.on | not) and .state == "off" and .sources.api == "none" and .domain.guid == "'"$SUBGUID"'" and .changed == false'
call cust-enable cust archive-enable $(SUBT) --addon 101
refused cust-enable PermissionDeniedException plesk_code 1006
call get0b admin archive-get $(SUBT)
res get0b '(.on | not) and .sources.api == "none"'
ok "subscription-get by id (as its fixture) and by name: both domains, the subdomain with mail and archive off (GUID $SUBGUID); cust1's archive-enable: 1006, the domain still off"

# ---------------------------------------------------------------------------
say "6. archive-enable, repeated, and the core's first run"
call en1 admin archive-enable $(SUBT) --addon 101 --fixture archive-enable
shaped en1
res en1 '.on and .changed and .enabledBy == ["api"] and .sources.api == "on" and .overridden == false
    and (.requestId | test("^whmcs-101-archive-enable-[0-9]{14}$"))'
call en2 admin archive-enable $(SUBT) --addon 101 --fixture archive-enable-repeated
shaped en2
res en2 '.on and (.changed | not) and .enabledBy == ["api"]'
[ "$(inv_entry "$SUBGUID")" = '["sub.example.test",["api"],[]]' ] || fail "archive-enable did not reach the inventory: $(inv_entry "$SUBGUID")"
px "$R archive --domain sub.example.test" > "$WORK/run1.json" || fail "the core's archive run: $(cat "$WORK/run1.json")"
jt "$WORK/run1.json" '.[0] | .ok and .archive.added == 3' || fail "the core's archive run: $(cat "$WORK/run1.json")"
AID=$(jq -r '.[0].archive.id' "$WORK/run1.json")
call get1 admin archive-get $(SUBT) --addon 101 --fixture archive-get
shaped get1
res get1 '.on and .archiveId == "'"$AID"'" and .coreState == "active" and .lastSuccess != null and .heldArchive == null and .frozenBy == []'
ok "archive-enable (as its fixture, changed, request id whmcs-101-archive-enable-<time>) and again (changed false), in the inventory as enabled by the API; the core archived 3 messages into $AID, and archive-get shows it"

# ---------------------------------------------------------------------------
say "7. archive-freeze and archive-unfreeze, each repeated"
call fr1 admin archive-freeze $(SUBT) --addon 101 --fixture archive-freeze
shaped fr1
res fr1 '.changed and .frozenBy == ["api"] and .state == "frozen" and .sources.apiFrozen'
call fr2 admin archive-freeze $(SUBT) --addon 101
res fr2 '(.changed | not) and .frozenBy == ["api"]'
[ "$(inv_entry "$SUBGUID")" = '["sub.example.test",["api"],["api"]]' ] || fail "the freeze is not in the inventory: $(inv_entry "$SUBGUID")"
call uf1 admin archive-unfreeze $(SUBT) --addon 101 --fixture archive-unfreeze
shaped uf1
res uf1 '.changed and .frozenBy == [] and .state == "active" and (.sources.apiFrozen | not)'
call uf2 admin archive-unfreeze $(SUBT) --addon 101
res uf2 '(.changed | not) and .frozenBy == []'
ok "archive-freeze (frozen by the API, in the inventory) and again (changed false); archive-unfreeze and again (changed false)"

# ---------------------------------------------------------------------------
say "8. usage: the server, the subscription, the domain; the log keeps a summary"
call us-all admin usage --fixture usage
shaped us-all
res us-all '.serverId == "plesk.example.test" and ([.domains[] | select(.domain.guid == "'"$SUBGUID"'") | [.archiveId, .state, .storedBytes > 0]] == [["'"$AID"'", "active", true]])'
call us-sub admin usage --subscription-id "$DOM" --addon 101 --fixture usage-subscription
shaped us-sub
res us-sub '[.domains[] | .subscription.id] | unique == ["'"$DOM"'"]'
call us-dom admin usage $(SUBT) --addon 101 --fixture usage-domain
shaped us-dom
res us-dom '[.domains[] | .domain.guid] == ["'"$SUBGUID"'"]'
docker exec "$C" cat /tmp/w/module.log > "$WORK/module.log"
jq -s -e '[.[] | select(.action == "usage")] | length == 3 and all(.response | startswith("usage answer of ")) and all(.processed | has("stored_bytes"))' "$WORK/module.log" >/dev/null \
    || fail "a usage call was logged in full: $(jq -s -c '[.[] | select(.action == "usage") | .response[0:200]]' "$WORK/module.log")"
jq -s -c '.[] | select(.action == "usage")' "$WORK/module.log" | grep -qF -e "$SUBGUID" -e 'sub.example.test' -e shopper && fail "the module log of a usage call names a domain"
ok "usage of the server, of example.test and of sub.example.test (each as its fixture, the archive's size read); the module log keeps only their summaries, no domain"

# ---------------------------------------------------------------------------
say "9. a rename is followed by the ids, and refused by the old name"
px "plesk bin subdomain --update sub -domain example.test -new_name shop >/dev/null"
call ren admin archive-get $(SUBT) --addon 101
res ren '.domain.name == "shop.example.test" and .domain.guid == "'"$SUBGUID"'" and .domain.id == "'"$SUB"'" and .archiveId == "'"$AID"'" and .on'
call ren-old admin archive-get $(SUBT) --domain-name sub.example.test --fixture error-name-mismatch
shaped ren-old
refused ren-old ControlRefusedException code name_mismatch
call ren-new admin archive-get $(SUBT) --domain-name shop.example.test
res ren-new '.domain.name == "shop.example.test" and .archiveId == "'"$AID"'"'
ok "sub.example.test renamed shop.example.test: archive-get by ids follows it (same GUID, id and archive), by ids and the old name is name_mismatch (as its fixture), by the new name it answers"

# ---------------------------------------------------------------------------
say "10. a panel suspension is frozen_by panel, and the API does not lift it"
px "plesk bin subscription --webspace-off example.test >/dev/null"
call susp admin archive-get $(SUBT) --addon 101
res susp '.panelStatus == "suspended" and (.frozenBy | index("panel") != null) and .state == "frozen" and .on'
call susp-uf admin archive-unfreeze $(SUBT) --addon 101
res susp-uf '(.changed | not) and (.frozenBy | index("panel") != null) and .state == "frozen"'
px "plesk bin subscription --webspace-on example.test >/dev/null"
px "$R archive --due" > "$WORK/due-on.json" || fail "archive --due after --webspace-on: $(cat "$WORK/due-on.json")"
call susp-off admin archive-get $(SUBT) --addon 101
res susp-off '.panelStatus == "active" and .frozenBy == [] and .state == "active" and .coreState == "active"'
ok "subscription --webspace-off: archive-get shows the subscription suspended and the archive frozen by the panel; archive-unfreeze leaves it frozen; --webspace-on and the hourly run resume it"

# ---------------------------------------------------------------------------
say "11. archive-end, the hold, and archive-enable resuming the held archive"
call end1 admin archive-end $(SUBT) --addon 101 --fixture archive-end
shaped end1
res end1 '.changed and (.on | not) and .state == "off" and .sources.api == "ended" and .archiveId == "'"$AID"'"'
call end2 admin archive-end $(SUBT) --addon 101
res end2 '(.changed | not) and .sources.api == "ended"'
# Held after two validated inventories an hour apart (time injected into
# the hourly run's own command line), as in step 14 of the extension's test.
NOW=$(date +%s)
for t in 0 3700; do
    px "RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$((NOW + t)) $R archive --due" > "$WORK/due-held.json" || fail "archive --due: $(cat "$WORK/due-held.json")"
done
call held admin archive-get $(SUBT) --addon 101 --fixture archive-get-held
shaped held
res held '.coreState == "held" and .heldSince != null and .heldArchive.id == "'"$AID"'" and .heldArchive.purgeDue != null and (.on | not)'
call us-held admin usage --subscription-id "$DOM" --addon 101
res us-held '[.heldArchives[] | select(.archiveId == "'"$AID"'") | .lastDomain.guid] == ["'"$SUBGUID"'"]'
# The server-wide usage fixture holds a full held archive, so the real
# held_archives[] entry is compared with it field by field and type by type.
call us-held-all admin usage --fixture usage
shaped us-held-all
jt "$WORK/us-held-all.json" '[.answer.held_archives[] | select(.archive == "'"$AID"'")] | length == 1' \
    || fail "the server-wide usage does not list $AID among the held archives: $(jq -c '.answer.held_archives' "$WORK/us-held-all.json")"
res us-held-all '[.heldArchives[] | select(.archiveId == "'"$AID"'") | .lastDomain.guid] == ["'"$SUBGUID"'"]'
call res1 admin archive-enable $(SUBT) --addon 101 --fixture archive-enable-resumed
shaped res1
res res1 '.changed and .on and .archiveId == "'"$AID"'" and .enabledBy == ["api"]'
px "$R archive --due" > "$WORK/due-resume.json" || fail "archive --due after archive-enable: $(cat "$WORK/due-resume.json")"
call res2 admin archive-get $(SUBT) --addon 101
res res2 '.on and .coreState == "active" and .archiveId == "'"$AID"'" and .heldArchive == null and .heldSince == null'
px "$R archive-list --held" | jq -e --arg a "$AID" '[.[] | select(.archive == $a)] == []' >/dev/null || fail "$AID is still listed as held"
ok "archive-end (as its fixture) and again (changed false); two hourly runs an hour apart hold $AID (archive-get as its fixture, usage of the subscription and of the server, as its fixture, lists the held archive by the domain's GUID); archive-enable resumes it (as its fixture): after the next hourly run it is active again, the same archive, no longer held"

# ---------------------------------------------------------------------------
say "12. a deleted key, and the module log"
px "plesk bin secret_key --delete -key '$ADMIN_KEY' >/dev/null"
call info-deleted admin info
refused info-deleted PleskErrorException plesk_code 11003
jt "$WORK/info-deleted.json" '.error.message | test("key is not found")' || fail "the deleted key was refused for another reason: $(jq -c .error "$WORK/info-deleted.json")"
docker exec "$C" cat /tmp/w/module.log > "$WORK/module.log"
N=$(wc -l < "$WORK/module.log")
[ "$N" -ge 30 ] || fail "the module log holds only $N entries"
for k in "$ADMIN_KEY" "$CUST_KEY" "$FAR_KEY"; do
    grep -qF -- "$k" "$WORK/module.log" && fail "a secret key reached the module log"
    grep -qF -- "$k" "$WORK"/*.json && fail "a secret key is in client.php's output"
done
[ "$(jq -s '[.[] | select(.request | startswith("POST https://'"$PIP"':8443/enterprise/control/agent.php\nKEY: ***\n\n<packet>"))] | length' "$WORK/module.log")" = "$N" ] \
    || fail "a module log entry does not show the request with the key masked"
ok "plesk bin secret_key --delete -key: the deleted key is refused (11003, key is not found); none of the three keys is in the $N module log entries or in any answer, and every entry shows the request with KEY: ***"

say "PASS"
