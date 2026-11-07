#!/usr/bin/env bash
# End to end of email archiving, part A (plan 9.3, task C18): copy,
# confirmation, restore, rebuild, escrow and retention safety against a
# real Dovecot 2.3 (Debian 12) in Docker, before any removal code. It
# prints "E2E ARCHIVE A PASS" and exits 0 when every check holds.
#
# RELICAL_RESTIC is the restic binary to copy in (default .tools/restic);
# RELICAL_DOCKER_ARGS adds docker run arguments (a host with no container
# egress needs "--network host" for apt); RELICAL_E2E_NAME names the
# container (default relical-e2e-archive-<pid>). The container is removed
# when the run ends; it publishes no port and its Dovecot listens on none.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
RESTIC=${RELICAL_RESTIC:-$ROOT/.tools/restic}
NAME=${RELICAL_E2E_NAME:-relical-e2e-archive-$$}
WORK=$(mktemp -d)
trap 'docker rm -f "$NAME" >/dev/null 2>&1 || true; rm -rf "$WORK"' EXIT
(cd "$ROOT/core" && CGO_ENABLED=0 go build -mod=vendor -o "$WORK/relical" ./cmd/relical)
cp "$RESTIC" "$WORK/restic"
cp "$ROOT/core/tests/e2e/archive-inside.sh" "$WORK/archive-inside.sh"
# shellcheck disable=SC2086
docker run --rm --name "$NAME" ${RELICAL_DOCKER_ARGS:-} -v "$WORK:/work:ro" debian:12 bash /work/archive-inside.sh
