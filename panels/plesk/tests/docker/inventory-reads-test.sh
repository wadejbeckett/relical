#!/usr/bin/env bash
#
# Checks of inventory-reads-lib.sh, the counting helpers of
# inventory-reads.sh, without Docker or Plesk: a switch that could not
# be read fails the run, and a difference from MODEL is counted and
# labelled on its own, apart from what the image cannot show.
#
# Usage:
#   panels/plesk/tests/docker/inventory-reads-test.sh
#
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../../../.." && pwd)
LIB=$ROOT/panels/plesk/tests/docker/inventory-reads-lib.sh

PASSES=0 FAILS=0
pass() { PASSES=$((PASSES + 1)); printf 'ok   %s\n' "$*"; }
fail() { FAILS=$((FAILS + 1)); printf 'FAIL %s\n' "$*"; }

# run <bash body>: sources the library in a fresh shell, runs the body,
# and sets OUT to its output and RC to its exit code.
run() {
    set +e
    OUT=$(bash -c ". '$LIB'; $1" 2>&1)
    RC=$?
    set -e
}

# 1. A switch that could not be read: every read is empty, so the four
#    reads agree on nothing and section 6 must still end in FAIL.
run 'INFO_V=""
     switch_read "case 1: subscription_settings --info gives true or false" "$INFO_V"
     check "case 1: the reads agree" ",," "$INFO_V,$INFO_V,$INFO_V"
     expect "case 1" "$INFO_V" true
     summary'
if [ "$RC" != 0 ] && printf '%s\n' "$OUT" | grep -q '^FAIL  case 1: subscription_settings --info gives true or false'; then
    pass "an empty switch value fails the run (exit $RC)"
else
    fail "an empty switch value did not fail the run (exit $RC): $OUT"
fi

# 2. A value other than true or false fails as well.
run 'switch_read "case 2: subscription_settings --info gives true or false" "(none)"; summary'
if [ "$RC" != 0 ]; then pass "a value that is neither true nor false fails the run"; else fail "\"(none)\" passed: $OUT"; fi

# 3. true and false are read values.
run 'switch_read "a" true; switch_read "b" false; summary'
if [ "$RC" = 0 ] && printf '%s\n' "$OUT" | grep -q '^2 checks: 2 ok, 0 not observable, 0 differ from MODEL, 0 FAIL$'; then
    pass "true and false pass"
else
    fail "true and false: exit $RC, $OUT"
fi

# 4. A difference from MODEL has its own counter and label, apart from
#    the notes of what the image cannot show; it does not fail the run.
run 'note "WP Toolkit is not installed in this image"
     expect "case 3" true false
     expect "case 2" true true
     summary'
if [ "$RC" = 0 ] \
    && printf '%s\n' "$OUT" | grep -q '^3 checks: 1 ok, 1 not observable, 1 differ from MODEL, 0 FAIL$' \
    && printf '%s\n' "$OUT" | grep -q '^DIFF  case 3: Plesk gives "true", MODEL expects "false"'; then
    pass "a difference from MODEL is counted as differ from MODEL, not as not observable"
else
    fail "a difference from MODEL: exit $RC, $OUT"
fi

# 5. A failed check still fails the summary.
run 'check "x" a b; summary'
if [ "$RC" != 0 ]; then pass "a failed check fails the summary"; else fail "a failed check passed: $OUT"; fi

printf '\n%d checks: %d ok, %d FAIL\n' $((PASSES + FAILS)) "$PASSES" "$FAILS"
[ "$FAILS" = 0 ] || exit 1
echo PASS
