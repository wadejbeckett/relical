# shellcheck shell=bash
#
# The counting helpers of inventory-reads.sh, kept apart so that
# inventory-reads-test.sh can prove them without Docker or Plesk.
#
# Four counters, each with its own label in the summary:
#   N_OK    a check or a MODEL expectation that held
#   N_NOTE  something this image cannot show (not observable)
#   N_DIFF  Plesk differs from MODEL (a fact for slice 4, not a failure)
#   N_FAIL  a check that did not hold (the run ends in exit 1)

N_OK=0 N_NOTE=0 N_DIFF=0 N_FAIL=0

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

# expect <what> <observed> <MODEL's value>
expect() {
    if [ "$2" = "$3" ]; then
        N_OK=$((N_OK + 1))
        printf 'ok    %s: "%s" as MODEL expects\n' "$1" "$2"
    else
        N_DIFF=$((N_DIFF + 1))
        printf 'DIFF  %s: Plesk gives "%s", MODEL expects "%s" (a fact for slice 4)\n' "$1" "$2" "$3"
    fi
}

# switch_read <what> <value>: the value of the switch must be exactly
# true or false; an empty or other value means it could not be read
# (the permission is missing or the parse missed), which fails the run.
switch_read() {
    case $2 in
        true | false)
            N_OK=$((N_OK + 1))
            printf 'ok    %s: "%s"\n' "$1" "$2"
            ;;
        *)
            N_FAIL=$((N_FAIL + 1))
            printf 'FAIL  %s: observed "%s", which is neither true nor false (the switch was not read)\n' "$1" "$2"
            ;;
    esac
}

# summary: prints the four counts and returns 1 when any check failed.
summary() {
    printf '\n%d checks: %d ok, %d not observable, %d differ from MODEL, %d FAIL\n' \
        $((N_OK + N_NOTE + N_DIFF + N_FAIL)) "$N_OK" "$N_NOTE" "$N_DIFF" "$N_FAIL"
    [ "$N_FAIL" = 0 ]
}
