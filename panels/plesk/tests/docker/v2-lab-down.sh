#!/usr/bin/env bash
#
# Removes one v2 lab made by v2-lab.sh: exactly the containers and the
# network labelled relical.lab=<NAME> and named <NAME>-<part>, with the
# backups they hold (the SFTP container keeps them inside itself; the
# lab mounts no volume). Nothing else is touched: not run.sh's
# relical-plesk, relical-sftp and relical-test, not a lab of another name
# (relical-v2-demo-1 never removes relical-v2-demo-12), not a container
# that has the name but not the label.
#
# Usage:
#   NAME=<prefix> panels/plesk/tests/docker/v2-lab-down.sh
#
# The owner's lab (a name starting relical-v2-demo) is removed only after
# he has said he is done with it; the run then needs OWNER_DONE=1 as well.
# A worker's lab (any other relical-v2-* name) needs only NAME.
#
set -euo pipefail

fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }

NAME=${NAME:-}
[[ $NAME =~ ^relical-v2-[a-z0-9][a-z0-9-]*$ ]] || fail "NAME=<prefix> is required and must be relical-v2-<lower-case letters, digits, dashes> ('$NAME')"
case $NAME in
    relical-v2-demo*)
        [ "${OWNER_DONE:-0}" = 1 ] || fail "$NAME is the owner's lab: remove it only after he has said he is done with it, then run again with OWNER_DONE=1"
        ;;
esac

# Only what carries the label and is named <NAME>-<part>.
mine() { # mine <docker object kind: ps|network>
    local cmd
    case $1 in
        ps) cmd=(docker ps -a --filter "label=relical.lab=$NAME" --format '{{.Names}}') ;;
        network) cmd=(docker network ls --filter "label=relical.lab=$NAME" --format '{{.Name}}') ;;
    esac
    "${cmd[@]}" | while IFS= read -r n; do
        case $n in "$NAME"-*) printf '%s\n' "$n" ;; esac
    done
}

CONTAINERS=$(mine ps)
NETWORKS=$(mine network)
if [ -z "$CONTAINERS$NETWORKS" ]; then
    echo "nothing to remove: no container or network of the lab $NAME"
    exit 0
fi
for c in $CONTAINERS; do
    docker rm -f -v "$c" >/dev/null
    echo "removed container $c"
done
for n in $NETWORKS; do
    docker network rm "$n" >/dev/null
    echo "removed network $n"
done
[ -z "$(mine ps)$(mine network)" ] || fail "something of the lab $NAME is still there"
echo "the lab $NAME is removed"
