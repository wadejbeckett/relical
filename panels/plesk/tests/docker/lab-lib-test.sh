#!/usr/bin/env bash
#
# Checks of lab-lib.sh that need Docker but not Plesk: a lab never
# removes what it did not make, a name that could meet another lab's
# regression set is refused, the 0.3.0 snapshot ids are real ids, and the
# SFTP container of a held lab keeps its port when it is restarted after
# the run's temporary folder is gone. It uses only alpine:3 and
# atmoz/sftp:alpine (both small), publishes no port, and removes every
# container and network it made.
#
# Usage:
#   panels/plesk/tests/docker/lab-lib-test.sh
#
# Environment:
#   T=<prefix>  the names this test uses (default relical-v2-lab-lib-test);
#               every container and network it makes is named <prefix>-*,
#               and a container or network of that name already there
#               stops the test before it starts.
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
T=${T:-relical-v2-lab-lib-test}
WORK=$(mktemp -d)
# shellcheck source=lab-lib.sh
. "$ROOT/panels/plesk/tests/docker/lab-lib.sh"
# The Plesk image is never started here: a lab_boot that got past its
# guard would start alpine, which exits at once and fails the boot.
LAB_IMAGE=alpine:3

PASSES=0
pass() { PASSES=$((PASSES + 1)); printf 'ok   %s\n' "$*"; }
# mine: every container and network named <T>-*.
mine_c() { docker ps -a --format '{{.Names}}' | grep -E "^$T-" || true; }
mine_n() { docker network ls --format '{{.Name}}' | grep -E "^$T-" || true; }
cleanup() {
    local code=$? c n
    for c in $(mine_c); do docker rm -f -v "$c" >/dev/null 2>&1 || true; done
    for n in $(mine_n); do docker network rm "$n" >/dev/null 2>&1 || true; done
    rm -rf "$WORK"
    [ -z "$(mine_c)$(mine_n)" ] || { printf 'FAIL: the test left %s\n' "$(mine_c) $(mine_n)" >&2; code=1; }
    exit $code
}
[ -z "$(mine_c)$(mine_n)" ] || fail "containers or networks named $T-* already exist; this test would remove them"
trap cleanup EXIT

# decoy <name> <label value>: a running container that is not the lab's;
# prints its id (a lab that removed it and made its own would have the
# name but not the id).
decoy() { docker run -d --name "$1" --label "relical.lab=$2" alpine:3 sleep 600; }
exists_c() { docker container inspect "$1" >/dev/null 2>&1; }
exists_n() { docker network inspect "$1" >/dev/null 2>&1; }
# same_c <name> <id>: the container <name> is still the one with <id>.
same_c() { [ "$(docker container inspect -f '{{.Id}}' "$1" 2>/dev/null)" = "$2" ]; }
# boot_try <prefix>: lab_boot of the set <prefix> in a fresh shell, given
# a minute (a boot that got past its guard waits for a Plesk that never
# answers).
boot_try() {
    timeout 60 env ROOT="$ROOT" WORK="$WORK" bash -c '. "$ROOT/panels/plesk/tests/docker/lab-lib.sh"; LAB_IMAGE=alpine:3; lab_names "$1"; lab_boot' _ "$1"
}

# 1. lab_boot refuses a set whose names are taken and removes nothing:
# another lab's container, the owner's lab, and a network alone.
id=$(decoy "$T-a-plesk" "$T-other")
if boot_try "$T-a" > "$WORK/boot-a.txt" 2>&1; then fail "lab_boot started over another lab's $T-a-plesk"; fi
same_c "$T-a-plesk" "$id" || fail "lab_boot removed another lab's container $T-a-plesk"
grep -q 'v2-lab-down.sh' "$WORK/boot-a.txt" || fail "lab_boot's refusal does not name v2-lab-down.sh: $(cat "$WORK/boot-a.txt")"
pass "lab_boot refuses when <prefix>-plesk exists, leaves it, and names v2-lab-down.sh"

id=$(decoy "$T-b-sftp" "$T-b")
if boot_try "$T-b" > "$WORK/boot-b.txt" 2>&1; then fail "lab_boot started over its own lab's running $T-b-sftp"; fi
same_c "$T-b-sftp" "$id" || fail "lab_boot removed the running $T-b-sftp of its own name (an owner's lab held by an earlier run)"
pass "lab_boot refuses when a set of the same lab is still there (an earlier, held run) and leaves it"

id=$(docker network create --label "relical.lab=$T-c" "$T-c-net")
if boot_try "$T-c" > "$WORK/boot-c.txt" 2>&1; then fail "lab_boot started over the network $T-c-net"; fi
[ "$(docker network inspect -f '{{.Id}}' "$T-c-net" 2>/dev/null)" = "$id" ] || fail "lab_boot removed the network $T-c-net"
pass "lab_boot refuses when <prefix>-net exists and leaves it"

# 2. lab_remove removes only what this run made: never a container that
# has the set's name but was made by someone else.
id=$(decoy "$T-d-plesk" "$T-d")
id2=$(decoy "$T-d-sftp" "$T-other")
(lab_names "$T-d"; lab_remove)
same_c "$T-d-plesk" "$id" && same_c "$T-d-sftp" "$id2" || fail "lab_remove removed a container this run did not make"
pass "lab_remove leaves containers named like the set that this run did not make"

# 3. A lab name ending in -reg would name another lab's regression set.
if (lab_names "$T-e-reg") 2>/dev/null; then fail "lab_names accepts the lab name $T-e-reg"; fi
(lab_names "$T-e-reg" "$T-e") || fail "lab_names refuses the regression set $T-e-reg of the lab $T-e"
(lab_names "$T-e-regx") || fail "lab_names refuses $T-e-regx"
pass "a lab name ending in -reg is refused; the regression set <lab>-reg of a lab is not"

# 4. The 0.3.0 snapshot ids: snap_id fails unless the id is eight hex digits.
cat > "$WORK/backup.json" <<'EOJ'
{
  "results": [
    {
      "unit": "files",
      "ok": true,
      "snapshot": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
    },
    {
      "unit": "mail",
      "ok": true,
      "snapshot": ""
    }
  ]
}
EOJ
[ "$(snap_id files "$WORK/backup.json")" = 01234567 ] || fail "snap_id files did not give 01234567"
if (snap_id db "$WORK/backup.json") >/dev/null 2>&1; then fail "snap_id accepted a unit with no result"; fi
if (snap_id mail "$WORK/backup.json") >/dev/null 2>&1; then fail "snap_id accepted an empty snapshot id"; fi
pass "snap_id gives the short id and fails on a missing unit or an empty id"

# 5. The SFTP container of a held lab carries its port script inside
# itself: with the run's folder gone it restarts on port 2222.
(
    lab_names "$T-f"
    lab_network
    lab_sftp
    rm -rf "$WORK/sftp.d" "$WORK/port.sh"
    [ "$(docker inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{.Source}} {{end}}{{end}}' "$SFTP")" = "" ] || fail "$SFTP bind-mounts a file from the workstation"
    docker restart "$SFTP" >/dev/null || fail "$SFTP does not restart once the run's folder is gone"
    timeout 30 bash -c "until docker exec $SFTP sh -c 'netstat -ltn 2>/dev/null | grep -q \":2222 \"'; do sleep 1; done" \
        || fail "$SFTP does not listen on 2222 after a restart: $(docker logs --tail 20 "$SFTP" 2>&1)"
    [ "$(docker container inspect -f '{{.State.Running}}' "$SFTP")" = true ] || fail "$SFTP is not running after a restart"
    lab_remove
    ! exists_c "$SFTP" && ! exists_n "$NET" || fail "lab_remove left the container or network this run made"
) || exit 1
pass "the SFTP container restarts on port 2222 without the run's folder, and lab_remove removes what the run made"

printf '\nPASS (%s checks)\n' "$PASSES"
