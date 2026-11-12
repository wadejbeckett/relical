#!/bin/bash
# What systemd does to each design's process shape under a Type=oneshot
# service like relical-jobs.service, checked with transient units of the
# user's own service manager (systemd-run --user; nothing as root, no
# file under /etc). Part of the S2-C3 prototype; run it by hand:
#
#   bash core/internal/job/testdata/s2c3/systemd-check.sh
#
# Design A's shape: the main process waits for its work and exits last.
# Design B's shape: the main process starts a child and exits at once.
# Every unit is named relical-v2-s2c3-* and removed at the end. Each check
# prints "ok" or "FAIL" and the script exits 1 when one failed.
set -u
dir=$(mktemp -d)
units=()
failed=0
cleanup() {
	for u in "${units[@]}"; do
		systemctl --user stop "$u" >/dev/null 2>&1
		systemctl --user reset-failed "$u" >/dev/null 2>&1
	done
	rm -rf "$dir"
}
trap cleanup EXIT

check() { # name, condition result (0 true)
	if [ "$2" -eq 0 ]; then echo "ok   $1"; else echo "FAIL $1"; failed=1; fi
}

prop() { systemctl --user show "$1" -p "$2" --value; }

# 1. TimeoutStartSec, read while each unit runs (a finished transient
# unit is unloaded, and show then prints the defaults): a oneshot with
# TimeoutStartSec=infinity has no start timeout; one without the line is
# reported here as well, for the record.
u=relical-v2-s2c3-timeout.service; units+=("$u")
systemd-run --user --quiet --no-block --unit="$u" -p Type=oneshot -p TimeoutStartSec=infinity /bin/sleep 2
u2=relical-v2-s2c3-default.service; units+=("$u2")
systemd-run --user --quiet --no-block --unit="$u2" -p Type=oneshot /bin/sleep 2
sleep 1
t1=$(prop "$u" TimeoutStartUSec)
t2=$(prop "$u2" TimeoutStartUSec)
k2=$(prop "$u2" KillMode)
sleep 2
echo "     a oneshot with TimeoutStartSec=infinity: TimeoutStartUSec=$t1"
echo "     a transient oneshot without the line: TimeoutStartUSec=$t2, KillMode=$k2"
check "TimeoutStartSec=infinity leaves the oneshot without a start timeout" "$([ "$t1" = infinity ]; echo $?)"

# 2. Design B's shape under KillMode=control-group (the default): the
# child is stopped when the main process exits.
u=relical-v2-s2c3-b-cgroup.service; units+=("$u")
systemd-run --user --quiet --unit="$u" -p Type=oneshot -p KillMode=control-group \
	/bin/sh -c "(sleep 2; echo done > $dir/b-cgroup) >/dev/null 2>&1 & echo started > $dir/b-cgroup-main"
sleep 4
echo "     B, KillMode=control-group: main $(cat "$dir/b-cgroup-main" 2>/dev/null), child $(cat "$dir/b-cgroup" 2>/dev/null || echo 'stopped before it finished'); unit $(prop "$u" ActiveState)"
check "B under KillMode=control-group: the job process is stopped" "$([ ! -e "$dir/b-cgroup" ]; echo $?)"

# 3. Design B's shape under KillMode=process: the child survives, but the
# unit is inactive while it runs (systemd no longer accounts for it).
u=relical-v2-s2c3-b-process.service; units+=("$u")
systemd-run --user --quiet --unit="$u" -p Type=oneshot -p KillMode=process -p RemainAfterExit=no \
	/bin/sh -c "(sleep 3; echo done > $dir/b-process) >/dev/null 2>&1 & echo started > $dir/b-process-main"
state=$(prop "$u" ActiveState)
tasks=$(prop "$u" TasksCurrent)
sleep 4
echo "     B, KillMode=process: while the child ran the unit was $state with $tasks task(s); child $(cat "$dir/b-process" 2>/dev/null || echo stopped)"
check "B under KillMode=process: the job process survives" "$([ -e "$dir/b-process" ]; echo $?)"
check "B under KillMode=process: the unit is inactive while its job runs" "$([ "$state" = inactive ]; echo $?)"

# 4. Design A's shape: the unit stays active until the work ends, and
# nothing is stopped.
u=relical-v2-s2c3-a.service; units+=("$u")
systemd-run --user --quiet --no-block --unit="$u" -p Type=oneshot -p KillMode=control-group -p TimeoutStartSec=infinity \
	/bin/sh -c "sleep 2 & wait; echo done > $dir/a"
sleep 1
state=$(prop "$u" ActiveState)
sleep 3
echo "     A: while its work ran the unit was $state; work $(cat "$dir/a" 2>/dev/null || echo stopped)"
check "A: the unit is active (activating) while its jobs run" "$([ "$state" = activating ]; echo $?)"
check "A: the work finishes" "$([ -e "$dir/a" ]; echo $?)"

# 5. A timer elapse while the oneshot is active is dropped: a timer every
# 2 seconds on a service that takes 5 starts it about every 6 seconds.
u=relical-v2-s2c3-timer; units+=("$u.timer" "$u.service")
systemd-run --user --quiet --unit="$u" --on-calendar='*:*:0/2' --timer-property=AccuracySec=1ms \
	-p Type=oneshot /bin/sh -c "date +%s >> $dir/starts; sleep 5"
sleep 13
systemctl --user stop "$u.timer" >/dev/null 2>&1
n=$(wc -l < "$dir/starts" 2>/dev/null || echo 0)
echo "     timer every 2 s on a 5 s oneshot: $n starts in 13 s (6 elapses would be 6 starts)"
check "an elapse while the service is active is dropped" "$([ "$n" -le 3 ] && [ "$n" -ge 1 ]; echo $?)"

exit $failed
