#!/usr/bin/env bash
#
# Pins the doveadm forms of the archive pipeline on Plesk's Dovecot 2.4
# (plan task I2). The checks themselves are core/tests/e2e/dovecot-forms.sh,
# the same script the e2e test runs on Dovecot 2.3.
#
# Usage, on the workstation:
#   panels/plesk/tests/docker/dovecot-forms.sh
#
# run.sh copies this script and the checks into its own Plesk container and
# runs it there with --inside (the subscription example.test exists then);
# it removes the mailbox afterwards.
#
# It starts the official plesk/plesk image as <NAME>-plesk on an internal
# Docker network <NAME>-net (no published ports, no way out), waits for
# Plesk, makes the subscription example.test with a throwaway mailbox
# forms@example.test (quota 10 MiB), copies itself and the checks in, and
# runs itself there with --inside. The container and the network are
# removed afterwards.
#
# Environment:
#   NAME=<prefix>   container and network names (default relical-forms);
#                   leftovers of an earlier run under the same names are
#                   removed first
#   KEEP=1          leave the container running afterwards
#
# Exit 0 means every check passed on Dovecot 2.4.
#
# systemd: as in run.sh, the container gets the host's cgroup namespace
# and a writable /sys/fs/cgroup.
#
set -euo pipefail

LOGIN=forms@example.test
QUOTA_KIB=10240

if [ "${1:-}" = --inside ]; then
    # Inside the Plesk container.
    command -v plesk >/dev/null || { echo "FAIL --inside runs only in the Plesk container" >&2; exit 2; }
    # run.sh runs this inside its own container, where example.test exists.
    if ! plesk bin subscription --info example.test >/dev/null 2>&1; then
        IP=$(plesk bin ipmanage --ip_list | awk 'NR==2 {split($3, a, ":"); split(a[2], b, "/"); print b[1]}')
        plesk bin subscription --create example.test -owner admin -service-plan 'Default Domain' \
            -ip "$IP" -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null
    fi
    plesk bin mail --create "$LOGIN" -passwd 'F0rms-Pass-x9' -mailbox true -mbox_quota 10M >/dev/null
    timeout 300 bash -c "until doveadm user $LOGIN >/dev/null 2>&1; do sleep 2; done" \
        || { echo "FAIL Dovecot does not know $LOGIN" >&2; exit 2; }
    printf 'obs  plesk: %s\n' "$(plesk version | sed -n 's/^ *Product version: //p')"
    FORMS_QUOTA_KIB=$QUOTA_KIB exec bash /root/dovecot-forms-checks.sh "$LOGIN"
fi

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
NAME=${NAME:-relical-forms}
P=$NAME-plesk
NET=$NAME-net

cleanup() {
    local code=$?
    if [ "${KEEP:-0}" != 1 ]; then
        docker rm -f "$P" >/dev/null 2>&1 || true
        docker network rm "$NET" >/dev/null 2>&1 || true
    else
        echo "KEEP=1: container $P is still running"
    fi
    exit $code
}
trap cleanup EXIT

docker rm -f "$P" >/dev/null 2>&1 || true
docker network rm "$NET" >/dev/null 2>&1 || true
docker network create --internal "$NET" >/dev/null
docker run -d --name "$P" --network "$NET" --hostname plesk.example.test \
    --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:rw,exec,size=2g \
    --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
    plesk/plesk:latest >/dev/null
# As run.sh: Plesk is ready once its login page answers (asked from inside,
# no port is published) and plesk bin works; before that the image may
# still list the IP address it was built with.
timeout 900 bash -c "until [ \"\$(docker exec $P curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8880/login_up.php)\" = 200 ]; do sleep 5; done" \
    || { echo "FAIL Plesk did not answer on 8880 within 15 minutes" >&2; exit 1; }
timeout 300 bash -c "until docker exec $P plesk bin subscription --list >/dev/null 2>&1; do sleep 5; done" \
    || { echo "FAIL plesk bin is not ready" >&2; exit 1; }
docker cp "$ROOT/core/tests/e2e/dovecot-forms.sh" "$P:/root/dovecot-forms-checks.sh"
docker cp "$0" "$P:/root/dovecot-forms.sh"
docker exec "$P" bash /root/dovecot-forms.sh --inside
