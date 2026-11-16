#!/usr/bin/env bash
#
# Lab facts for slice 4 (task S4-L0): Plesk configuration calls at the
# same time, on the lab's one domain. Runs against a held worker lab made
# by
#   KEEP=1 SLICE=0 PARTS=fresh NAME=<prefix> ZIP=<package> v2-lab.sh
# whose data (lab-lib.sh lab_data) has the subscription example.test.
#
#   warm-up  one piped call into repo-1 alone, recorded, not counted
#   (a)      three rounds of four piped calls for example.test, one per
#            repository 1 to 4, started 2 s apart; a round passes when
#            every call exits 0, each repository gains one snapshot, the
#            wall time is at most 130 s and every dump reads as Domain
#            example.test with pleskrestore --info; (a) passes when all
#            three rounds pass, and PanelConfigAtOnce is then 4, else 1
#   (b)      one whole-server dump and, 2 s later, one piped call
#   (c)      two whole-server dumps started 2 s apart
#   (d)      the size of Plesk's dumps folder before round 1, after its
#            calls, after its --info reads, after (b) and after (c)
#
# Everything runs inside the container with `docker exec`, under
# /root/s4l0 only; every time is taken inside it with `date +%s.%N`. The
# calls of a round run in the background of one `docker exec bash -c`
# script, each timing itself, and the script waits for all. A call that
# exits non-zero is a result, not a fault: its stderr and the pmmcli.log
# lines are kept and the run goes on. It prints every command, timing and
# value, and at the end one JSON object with the raw results.
#
# It is for a throwaway worker lab only, never a real server.
#
# Usage:
#   P=<container> panels/plesk/tests/docker/config-overlap.sh
#
set -euo pipefail

P=${P:-}
[[ $P =~ ^relical-v2-[a-z0-9-]+-plesk$ ]] || { echo "FAIL: P=<a worker lab's Plesk container> is required ('$P')" >&2; exit 1; }
case $P in relical-v2-demo* | relical-v2-walk*) echo "FAIL: $P is not a worker lab" >&2; exit 1 ;; esac
command -v jq >/dev/null || { echo "FAIL: jq is required on the host" >&2; exit 1; }

px() { docker exec "$P" bash -c "$1"; }
say() { printf '\n== %s\n' "$*"; }

D=/root/s4l0
RESTIC=/usr/local/lib/relical/restic
PMM=/var/log/plesk/PMM
PIPED="PLESK_BACKUP_PASSWORD=\$(cat $D/key-<n>) RESTIC_PASSWORD_FILE=$D/key-<n> $RESTIC -r $D/repo-<n> backup --json --tag panel-config --stdin-filename panel-config-example.test.tar --stdin-from-command -- /usr/sbin/plesk bin pleskbackup --domains-name example.test -exclude-mail -exclude-files -exclude-databases -exclude-logs -output-file stdout"
SERVER="/usr/sbin/plesk bin pleskbackup --server -exclude-mail -exclude-files -exclude-databases -exclude-logs -include-server-settings -output-file $D/server-<x>.tar"

W=$(mktemp -d)
trap 'rm -rf "$W"' EXIT

# The functions the rounds use, written into the container once.
lib() {
    cat <<'LIB'
D=/root/s4l0
RESTIC=/usr/local/lib/relical/restic
PMM=/var/log/plesk/PMM
now() { date +%s.%N; }
# piped <n> <tag>: one piped call for example.test into repo-<n>.
piped() {
    local n=$1 tag=$2 a b e
    a=$(now)
    PLESK_BACKUP_PASSWORD=$(cat $D/key-$n) RESTIC_PASSWORD_FILE=$D/key-$n $RESTIC -r $D/repo-$n backup --json --tag panel-config --stdin-filename panel-config-example.test.tar --stdin-from-command -- /usr/sbin/plesk bin pleskbackup --domains-name example.test -exclude-mail -exclude-files -exclude-databases -exclude-logs -output-file stdout > $D/$tag.out 2> $D/$tag.err
    e=$?
    b=$(now)
    echo "$a $b $e" > $D/$tag.time
}
# server <x> <tag>: one whole-server dump as 0.3.0 runs it, to server-<x>.tar.
server() {
    local x=$1 tag=$2 a b e
    a=$(now)
    /usr/sbin/plesk bin pleskbackup --server -exclude-mail -exclude-files -exclude-databases -exclude-logs -include-server-settings -output-file $D/server-$x.tar > $D/$tag.out 2> $D/$tag.err
    e=$?
    b=$(now)
    echo "$a $b $e" > $D/$tag.time
}
# mark <tag>: what pmmcli.log and the backup logs hold before a step.
mark() {
    if [ -f $PMM/pmmcli.log ]; then wc -l < $PMM/pmmcli.log; else echo 0; fi > $D/$1.pmm-lines
    ls -d $PMM/backup-* 2>/dev/null | sort > $D/$1.backup-dirs || true
}
# gained <tag>: the pmmcli.log lines and backup log folders a step added.
gained() {
    tail -n +$(($(cat $D/$1.pmm-lines) + 1)) $PMM/pmmcli.log > $D/$1.pmmcli.log 2>/dev/null || true
    ls -d $PMM/backup-* 2>/dev/null | sort | comm -13 $D/$1.backup-dirs - > $D/$1.new-backup-dirs || true
}
snapcount() { RESTIC_PASSWORD_FILE=$D/key-$1 $RESTIC -r $D/repo-$1 snapshots --json 2>/dev/null | grep -o '"short_id"' | wc -l; }
LIB
}

# field <file> <json key>: a value of restic's summary line.
summary() { px "grep '\"message_type\":\"summary\"' $D/$1.out | sed -n 's/.*\"$2\":\"\{0,1\}\([0-9a-f]*\)\"\{0,1\}[,}].*/\1/p' | head -n1"; }

# report_call <tag> <round start> <kind> <label>: prints a call's line and
# appends its record to $W/<tag>.json.
report_call() {
    local tag=$1 r0=$2 kind=$3 label=$4 t a b e secs off snap packed err
    t=$(px "cat $D/$tag.time")
    read -r a b e <<<"$t"
    secs=$(awk -v a="$a" -v b="$b" 'BEGIN {printf "%.3f", b - a}')
    off=$(awk -v a="$a" -v r="$r0" 'BEGIN {printf "%.3f", a - r}')
    err=$(px "tr '\n' ' ' < $D/$tag.err | cut -c1-600")
    if [ "$kind" = piped ]; then
        snap=$(summary "$tag" snapshot_id | cut -c1-8)
        packed=$(summary "$tag" data_added_packed)
    else
        snap=""
        packed=$(px "stat -c %s $D/server-${label#server-}.tar 2>/dev/null || true")
    fi
    echo "  $label: start offset ${off} s, ${secs} s, exit $e, snapshot ${snap:-none}, $([ "$kind" = piped ] && echo data_added_packed || echo bytes) ${packed:-none}, stderr: ${err:-(none)}"
    jq -n --arg label "$label" --arg kind "$kind" --argjson off "$off" --argjson secs "$secs" --argjson exit "$e" \
        --arg snap "$snap" --arg packed "$packed" --arg err "$err" --arg a "$a" --arg b "$b" \
        '{call: $label, kind: $kind, start_offset_s: $off, seconds: $secs, exit: $exit,
          snapshot: (if $snap == "" then null else $snap end),
          data_added_packed: (if $kind == "piped" and $packed != "" then ($packed | tonumber) else null end),
          bytes: (if $kind == "server" and $packed != "" then ($packed | tonumber) else null end),
          stderr: $err, start_epoch: ($a | tonumber), end_epoch: ($b | tonumber)}' > "$W/$tag.json"
}

# pmm_report <tag>: prints the pmmcli.log lines a step added, whole, and
# the tasks they name with the first and last time each is named; writes
# the tasks to $W/<tag>.tasks.json.
pmm_report() {
    local tag=$1
    echo "  pmmcli.log lines gained ($(px "wc -l < $D/$tag.pmmcli.log")), whole:"
    px "sed 's/^/    | /' $D/$tag.pmmcli.log"
    echo "  backup log folders gained: $(px "tr '\n' ' ' < $D/$tag.new-backup-dirs")"
    # A pmmcli.log entry starts with its time; the task id is named as
    # <task-id>N</task-id> or task-id N or a "task N" word.
    px "awk '
        match(\$0, /^\\[?[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9:.,]+/) { ts = substr(\$0, RSTART, RLENGTH); gsub(/^\\[/, \"\", ts) }
        {
            line = \$0
            while (match(line, /(<task-id>|task-id[=: \"]*|[Tt]ask[ _-]?[Ii][Dd][=: \"]*)[0-9]+/)) {
                id = substr(line, RSTART, RLENGTH); gsub(/[^0-9]/, \"\", id)
                if (!(id in first)) { first[id] = ts; order[++n] = id }
                last[id] = ts
                line = substr(line, RSTART + RLENGTH)
            }
        }
        END { for (i = 1; i <= n; i++) printf \"%s\\t%s\\t%s\\n\", order[i], first[order[i]], last[order[i]] }
    ' $D/$tag.pmmcli.log" > "$W/$tag.tasks.tsv"
    echo "  tasks named (id, first time, last time):"
    sed 's/^/    /' "$W/$tag.tasks.tsv"
    jq -R -s 'split("\n") | map(select(length > 0) | split("\t") | {task: .[0], first: .[1], last: .[2]})' "$W/$tag.tasks.tsv" > "$W/$tag.tasks.json"
    # Plesk's own backup log of each task: its first and last timed line.
    local dir
    : > "$W/$tag.backuplogs.tsv"
    for dir in $(px "cat $D/$tag.new-backup-dirs"); do
        printf '%s\t%s\t%s\n' "$dir" \
            "$(px "grep -h -o -m1 -E '[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9:.,]+' $dir/backup.log 2>/dev/null | head -n1")" \
            "$(px "grep -h -o -E '[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9:.,]+' $dir/backup.log 2>/dev/null | tail -n1")" >> "$W/$tag.backuplogs.tsv"
    done
    echo "  Plesk's backup logs (folder, first time, last time):"
    sed 's/^/    /' "$W/$tag.backuplogs.tsv"
    jq -R -s 'split("\n") | map(select(length > 0) | split("\t") | {folder: .[0], first: .[1], last: .[2]})' "$W/$tag.backuplogs.tsv" > "$W/$tag.backuplogs.json"
}

# overlapped <json array of {first,last}>: true when at least two of the
# intervals share a moment (times compared as text, same format).
overlapped() {
    jq '[.[] | select(.first != "" and .last != "")] as $t
        | [range(0; $t | length) as $i | range($i + 1; $t | length) as $j
           | select($t[$i].first <= $t[$j].last and $t[$j].first <= $t[$i].last)] | length > 0' "$1"
}

# info <file> <label> <password key or ""> <want type> <want name>: runs
# pleskrestore --info, prints its output, appends a record to $W/<label>.info.json.
info() {
    local file=$1 label=$2 key=$3 type=$4 name=$5 out ok envs=""
    [ -n "$key" ] && envs="PLESK_BACKUP_PASSWORD=\$(cat $D/$key) "
    echo "  + ${envs}plesk bin pleskrestore --info $file"
    out=$(px "${envs}plesk bin pleskrestore --info $file 2>&1 | head -n 40" || true)
    printf '%s\n' "$out" | sed 's/^/    | /'
    ok=false
    if printf '%s\n' "$out" | grep -Eiq "type[^a-z]*$type" && printf '%s\n' "$out" | grep -q "$name"; then ok=true; fi
    echo "  reads as $type $name: $ok"
    jq -n --arg f "$file" --arg out "$out" --argjson ok "$ok" --arg want "$type $name" \
        '{file: $f, want: $want, reads: $ok, output: $out}' > "$W/$label.info.json"
}

dumps_size() { # dumps_size <label>
    local s n
    s=$(px "du -sb /var/lib/psa/dumps | cut -f1")
    n=$(px "find /var/lib/psa/dumps -type f | wc -l")
    echo "  /var/lib/psa/dumps ($1): du -sb $s bytes, $n files"
    jq -n --arg when "$1" --argjson b "$s" --argjson n "$n" '{when: $when, du_sb_bytes: $b, files: $n}' > "$W/d-$(printf '%s' "$1" | tr -c 'a-z0-9' '-').json"
    echo "$1" >> "$W/d.order"
}

say "0. the lab"
echo "container $P; $(px 'plesk version | sed -n "s/^ *Product version: //p"'); $(px "$RESTIC version")"
echo "the piped call for repository n: $PIPED"
echo "the whole-server dump: $SERVER"
PLESK_VERSION=$(px 'plesk version | sed -n "s/^ *Product version: *//p"')

say "1. four repositories and their keys"
px "rm -rf $D /root/.cache/restic && mkdir -p $D && chmod 0700 $D"
lib | docker exec -i "$P" bash -c "cat > $D/lib.sh"
for n in 1 2 3 4; do
    echo "+ umask 077; openssl rand -hex 32 > $D/key-$n; RESTIC_PASSWORD_FILE=$D/key-$n $RESTIC -r $D/repo-$n init"
    px "umask 077; openssl rand -hex 32 > $D/key-$n; RESTIC_PASSWORD_FILE=$D/key-$n $RESTIC -r $D/repo-$n init 2>&1 | head -n1"
done

say "2. warm-up: one piped call into repo-1 alone (recorded, not counted)"
px "source $D/lib.sh; mark warm; r0=\$(now); echo \$r0 > $D/warm.r0; piped 1 warm-1; gained warm"
report_call warm-1 "$(px "cat $D/warm.r0")" piped warm-1
pmm_report warm
jq -n --slurpfile c "$W/warm-1.json" --slurpfile t "$W/warm.tasks.json" --slurpfile l "$W/warm.backuplogs.json" \
    '{call: $c[0], pmmcli_tasks: $t[0], backup_logs: $l[0]}' > "$W/warm.json"

say "3. part (a): three rounds of four piped calls, 2 s apart"
for r in 1 2 3; do
    echo "-- round $r"
    if [ "$r" = 1 ]; then dumps_size "before round 1"; fi
    before=$(px "source $D/lib.sh; for n in 1 2 3 4; do printf '%s ' \$(snapcount \$n); done")
    echo "  snapshots before (repo 1 to 4): $before"
    px "source $D/lib.sh; mark a$r; r0=\$(now); echo \$r0 > $D/a$r.r0
        piped 1 a$r-1 & sleep 2; piped 2 a$r-2 & sleep 2; piped 3 a$r-3 & sleep 2; piped 4 a$r-4 &
        wait; gained a$r"
    r0=$(px "cat $D/a$r.r0")
    for n in 1 2 3 4; do report_call "a$r-$n" "$r0" piped "a$r-$n"; done
    wall=$(jq -s '(map(.end_epoch) | max) - (map(.start_epoch) | min) | . * 1000 | round / 1000' "$W"/a"$r"-[1234].json)
    echo "  wall time, first start to last end: $wall s"
    pmm_report "a$r"
    t_over=$(overlapped "$W/a$r.tasks.json")
    l_over=$(overlapped "$W/a$r.backuplogs.json")
    echo "  pmmcli tasks overlapped in time: $t_over; Plesk's backup logs overlapped in time: $l_over"
    after=$(px "source $D/lib.sh; for n in 1 2 3 4; do printf '%s ' \$(snapcount \$n); done")
    echo "  snapshots after (repo 1 to 4): $after"
    one_each=$(paste <(tr ' ' '\n' <<<"$before" | sed '/^$/d') <(tr ' ' '\n' <<<"$after" | sed '/^$/d') | awk '$2 - $1 != 1 {bad = 1} END {print bad ? "false" : "true"}')
    echo "  each repository gained exactly one snapshot: $one_each"
    if [ "$r" = 1 ]; then dumps_size "after round 1's calls, before --info"; fi
    for n in 1 2 3 4; do
        echo "  + RESTIC_PASSWORD_FILE=$D/key-$n $RESTIC -r $D/repo-$n dump latest panel-config-example.test.tar > $D/cfg-$n.tar"
        px "RESTIC_PASSWORD_FILE=$D/key-$n $RESTIC -r $D/repo-$n dump latest panel-config-example.test.tar > $D/cfg-$n.tar 2> $D/dump-$n.err" || echo "  restic dump exited non-zero: $(px "cat $D/dump-$n.err")"
        info "$D/cfg-$n.tar" "a$r-$n" "key-$n" Domain example.test
    done
    if [ "$r" = 1 ]; then dumps_size "after round 1's --info reads"; fi
    jq -n --argjson r "$r" --argjson wall "$wall" --argjson to "$t_over" --argjson lo "$l_over" --argjson one "$one_each" \
        --arg before "$before" --arg after "$after" \
        --slurpfile c1 "$W/a$r-1.json" --slurpfile c2 "$W/a$r-2.json" --slurpfile c3 "$W/a$r-3.json" --slurpfile c4 "$W/a$r-4.json" \
        --slurpfile i1 "$W/a$r-1.info.json" --slurpfile i2 "$W/a$r-2.info.json" --slurpfile i3 "$W/a$r-3.info.json" --slurpfile i4 "$W/a$r-4.info.json" \
        --slurpfile t "$W/a$r.tasks.json" --slurpfile l "$W/a$r.backuplogs.json" '
        [$c1[0], $c2[0], $c3[0], $c4[0]] as $calls | [$i1[0], $i2[0], $i3[0], $i4[0]] as $infos
        | {round: $r,
           calls: [range(0; 4) as $k | $calls[$k] + {repository: ($k + 1)}],
           wall_s: $wall,
           snapshots_before: $before, snapshots_after: $after, one_snapshot_each: $one,
           pmmcli_tasks: $t[0], backup_logs: $l[0],
           tasks_overlapped: $to, backup_logs_overlapped: $lo,
           info_reads: $infos,
           pass: (($calls | all(.exit == 0)) and $one and $wall <= 130 and ($infos | all(.reads)))}' > "$W/round-$r.json"
    echo "  round $r passes: $(jq .pass "$W/round-$r.json")"
done
A_PASS=$(jq -s 'all(.pass)' "$W"/round-[123].json)
if [ "$A_PASS" = true ]; then AT_ONCE=4; else AT_ONCE=1; fi

say "4. part (b): one whole-server dump, and 2 s later one piped call into repo-1"
before=$(px "source $D/lib.sh; snapcount 1")
px "source $D/lib.sh; mark b; r0=\$(now); echo \$r0 > $D/b.r0
    server b b-server & sleep 2; piped 1 b-piped &
    wait; gained b"
r0=$(px "cat $D/b.r0")
report_call b-server "$r0" server server-b
report_call b-piped "$r0" piped b-piped
pmm_report b
echo "  repo-1 snapshots: $before before, $(px "source $D/lib.sh; snapcount 1") after"
info "$D/server-b.tar" b-server "" Server ""
px "RESTIC_PASSWORD_FILE=$D/key-1 $RESTIC -r $D/repo-1 dump latest panel-config-example.test.tar > $D/cfg-b.tar 2>/dev/null" || true
info "$D/cfg-b.tar" b-piped key-1 Domain example.test
dumps_size "after (b)"
jq -n --slurpfile s "$W/b-server.json" --slurpfile p "$W/b-piped.json" --slurpfile si "$W/b-server.info.json" --slurpfile pi "$W/b-piped.info.json" \
    --slurpfile t "$W/b.tasks.json" --slurpfile l "$W/b.backuplogs.json" --argjson to "$(overlapped "$W/b.tasks.json")" --argjson lo "$(overlapped "$W/b.backuplogs.json")" '
    {server_dump: ($s[0] + {info: $si[0]}), piped_call: ($p[0] + {info: $pi[0]}),
     pmmcli_tasks: $t[0], backup_logs: $l[0], tasks_overlapped: $to, backup_logs_overlapped: $lo,
     pass: ($s[0].exit == 0 and $p[0].exit == 0 and $si[0].reads and $pi[0].reads)}' > "$W/part-b.json"
echo "  (b) passes: $(jq .pass "$W/part-b.json")"

say "5. part (c): two whole-server dumps started 2 s apart"
px "source $D/lib.sh; mark c; r0=\$(now); echo \$r0 > $D/c.r0
    server c1 c-1 & sleep 2; server c2 c-2 &
    wait; gained c"
r0=$(px "cat $D/c.r0")
report_call c-1 "$r0" server server-c1
report_call c-2 "$r0" server server-c2
pmm_report c
info "$D/server-c1.tar" c-1 "" Server ""
info "$D/server-c2.tar" c-2 "" Server ""
dumps_size "after (c)"
jq -n --slurpfile s1 "$W/c-1.json" --slurpfile s2 "$W/c-2.json" --slurpfile i1 "$W/c-1.info.json" --slurpfile i2 "$W/c-2.info.json" \
    --slurpfile t "$W/c.tasks.json" --slurpfile l "$W/c.backuplogs.json" --argjson to "$(overlapped "$W/c.tasks.json")" --argjson lo "$(overlapped "$W/c.backuplogs.json")" '
    {server_dumps: [$s1[0] + {info: $i1[0]}, $s2[0] + {info: $i2[0]}],
     pmmcli_tasks: $t[0], backup_logs: $l[0], tasks_overlapped: $to, backup_logs_overlapped: $lo,
     pass: ($s1[0].exit == 0 and $s2[0].exit == 0 and $i1[0].reads and $i2[0].reads)}' > "$W/part-c.json"
echo "  (c) passes: $(jq .pass "$W/part-c.json")"

say "6. summary"
D_FILES=()
while read -r w; do D_FILES+=("$W/d-$(printf '%s' "$w" | tr -c 'a-z0-9' '-').json"); done < "$W/d.order"
for r in 1 2 3; do echo "round $r: wall $(jq .wall_s "$W/round-$r.json") s, exits $(jq -c '[.calls[].exit]' "$W/round-$r.json"), pass $(jq .pass "$W/round-$r.json")"; done
echo "(a) passes: $A_PASS"
echo "PanelConfigAtOnce: $AT_ONCE"
echo "(b) passes: $(jq .pass "$W/part-b.json"); (c) passes: $(jq .pass "$W/part-c.json")"
echo "results (JSON):"
jq -n --arg p "$P" --arg v "$PLESK_VERSION" --slurpfile w "$W/warm.json" \
    --slurpfile r1 "$W/round-1.json" --slurpfile r2 "$W/round-2.json" --slurpfile r3 "$W/round-3.json" \
    --argjson ap "$A_PASS" --argjson n "$AT_ONCE" \
    --slurpfile b "$W/part-b.json" --slurpfile c "$W/part-c.json" --slurpfile d <(cat "${D_FILES[@]}") '
    {container: $p, plesk_version: $v, warm_up: $w[0],
     part_a: {rounds: [$r1[0], $r2[0], $r3[0]], pass: $ap},
     panel_config_at_once: $n, part_b: $b[0], part_c: $c[0], part_d: $d}'
echo "VERDICT (a): $([ "$A_PASS" = true ] && echo PASS || echo FAIL); PanelConfigAtOnce=$AT_ONCE"
