#!/usr/bin/env bash
#
# Lab facts for slice 4 (task S3-L1, part A): one subscription's Plesk
# configuration backed up through restic ten times and timed, and put
# back by Plesk. Runs against a held worker lab made by
#   KEEP=1 SLICE=0 PARTS=fresh NAME=<prefix> ZIP=<package> v2-lab.sh
# whose data (lab-lib.sh lab_data) has the subscription example.test with
# a file, the database example_wp and the mailbox alice@example.test.
# Everything runs inside the container with `docker exec`; every time is
# taken inside it with `date +%s.%N`, so docker's own cost is not counted.
#
# It prints every command, every timing and every value before, after the
# change and after the restore. It writes only under /root/s3l1 in the
# container (a local restic repository, its key file and the dumps) and
# changes three of example.test's settings, then asks Plesk to put them
# back; it is for a throwaway lab only, never a real server.
#
# Usage:
#   P=<container> panels/plesk/tests/docker/config-facts.sh
#
set -euo pipefail

P=${P:-}
[[ $P =~ ^relical-v2-[a-z0-9-]+-plesk$ ]] || { echo "FAIL: P=<a worker lab's Plesk container> is required ('$P')" >&2; exit 1; }
case $P in relical-v2-demo* | relical-v2-walk*) echo "FAIL: $P is not a worker lab" >&2; exit 1 ;; esac

px() { docker exec "$P" bash -c "$1"; }
say() { printf '\n== %s\n' "$*"; }
median_max() {
    printf '%s\n' "$@" | sort -g | awk '{v[NR] = $1} END {m = NR % 2 ? v[(NR + 1) / 2] : (v[NR / 2] + v[NR / 2 + 1]) / 2; printf "%.3f %.3f\n", m, v[NR]}'
}

D=/root/s3l1
RESTIC=/usr/local/lib/relical/restic
OLD_PASS='Al1ce-Pass-x' # lab-lib.sh lab_data
NEW_PASS='Al1ce-New-y7'
BACKUP_CMD="/usr/sbin/plesk bin pleskbackup --domains-name example.test -exclude-mail -exclude-files -exclude-databases -exclude-logs -output-file stdout"

# values <label>: the three settings and the other data, one line each.
values() {
    echo "-- $1"
    echo "   memory_limit (plesk bin subscription --show-php-settings example.test): $(px "plesk bin subscription --show-php-settings example.test | sed -n 's/^memory_limit = //p' | head -n1")"
    echo "   memory_limit (/var/www/vhosts/system/example.test/etc/php.ini): $(px "sed -n 's/^memory_limit = //p' /var/www/vhosts/system/example.test/etc/php.ini")"
    echo "   A records of relicaltest (plesk bin dns --info example.test): $(px "plesk bin dns --info example.test | awk '\$1 == \"relicaltest.example.test.\" && \$2 == \"A\" {print \$3}' | sort | tr '\n' ' '")"
    echo "   doveadm auth test alice@example.test <old password>: $(px "doveadm auth test alice@example.test '$OLD_PASS' 2>&1 | head -n1")"
    echo "   doveadm auth test alice@example.test <new password>: $(px "doveadm auth test alice@example.test '$NEW_PASS' 2>&1 | head -n1")"
    echo "   alice's INBOX (doveadm mailbox status -u alice@example.test messages INBOX): $(px 'doveadm mailbox status -u alice@example.test messages INBOX')"
    echo "   example_wp rows (select count(*) from posts): $(px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" -Ne "select count(*) from example_wp.posts"')"
    echo "   httpdocs/relical-test.txt sha256: $(px 'sha256sum /var/www/vhosts/example.test/httpdocs/relical-test.txt | cut -c1-64')"
}

say "0. the lab"
echo "container $P; $(px 'plesk version | sed -n "s/^ *Product version: //p"'); $(px "$RESTIC version")"

say "1. the baseline"
px "mkdir -p $D && printf 'memory_limit=256M\n' > $D/php-256.ini && printf 'memory_limit=512M\n' > $D/php-512.ini"
echo "+ plesk bin subscription --update-php-settings example.test -settings $D/php-256.ini   (file: memory_limit=256M)"
px "plesk bin subscription --update-php-settings example.test -settings $D/php-256.ini >/dev/null"
for ip in 192.0.2.10 192.0.2.20; do
    px "plesk bin dns --del example.test -a relicaltest -ip $ip >/dev/null 2>&1 || true"
done
echo "+ plesk bin dns --add example.test -a relicaltest -ip 192.0.2.10"
px 'plesk bin dns --add example.test -a relicaltest -ip 192.0.2.10 >/dev/null'
echo "+ (alice's password as lab-lib.sh lab_data set it: plesk bin mail --create alice@example.test -passwd <old password>)"
values "before (the baseline)"

say "2. the repository"
px "rm -rf $D/repo $D/key $D/cfg.tar $D/server.tar /root/.cache/restic && umask 077 && openssl rand -hex 32 > $D/key && chmod 0600 $D/key"
echo "+ openssl rand -hex 32 > $D/key (mode $(px "stat -c %a $D/key")); $RESTIC -r $D/repo init"
px "RESTIC_PASSWORD_FILE=$D/key $RESTIC -r $D/repo init 2>&1 | head -n1"

say "3. ten backups of example.test's configuration through restic"
echo "+ PLESK_BACKUP_PASSWORD=\$(cat $D/key) RESTIC_PASSWORD_FILE=$D/key $RESTIC -r $D/repo backup --json --tag panel-config --stdin-filename example.test-config.tar --stdin-from-command -- $BACKUP_CMD"
echo "  (--json only so that the snapshot id and the bytes stored can be read; one line per call: seconds, exit, snapshot, data_added_packed bytes, stderr)"
T_PIPE=()
for i in 1 2 3 4 5 6 7 8 9 10; do
    line=$(px "cd $D; a=\$(date +%s.%N); PLESK_BACKUP_PASSWORD=\$(cat $D/key) RESTIC_PASSWORD_FILE=$D/key $RESTIC -r $D/repo backup --json --tag panel-config --stdin-filename example.test-config.tar --stdin-from-command -- $BACKUP_CMD > $D/out.json 2> $D/err.txt; e=\$?; b=\$(date +%s.%N)
        s=\$(grep '\"message_type\":\"summary\"' $D/out.json | sed -n 's/.*\"snapshot_id\":\"\\([0-9a-f]*\\)\".*/\\1/p' | cut -c1-8)
        z=\$(grep '\"message_type\":\"summary\"' $D/out.json | sed -n 's/.*\"data_added_packed\":\\([0-9]*\\).*/\\1/p')
        printf '%s %s %s %s %s\n' \"\$(awk -v a=\$a -v b=\$b 'BEGIN {printf \"%.3f\", b - a}')\" \"\$e\" \"\${s:-none}\" \"\${z:-none}\" \"\$(tr '\n' ' ' < $D/err.txt | cut -c1-300)\"")
    echo "call $i: $line"
    T_PIPE+=("${line%% *}")
done
read -r M_PIPE X_PIPE <<<"$(median_max "${T_PIPE[@]}")"
echo "median $M_PIPE s, slowest $X_PIPE s; 1,000 subscriptions at the slowest: $(awk -v x="$X_PIPE" 'BEGIN {printf "%.0f s, %.2f hours", 1000 * x, 1000 * x / 3600}')"
echo "route A (one call per subscription) holds when every call took at most 30 s: $(printf '%s\n' "${T_PIPE[@]}" | awk '$1 > 30 {n++} END {print n ? "no" : "yes"}')"
echo "restic snapshots: $(px "RESTIC_PASSWORD_FILE=$D/key $RESTIC -r $D/repo snapshots --compact 2>/dev/null | grep -c panel-config || true") with tag panel-config; repository size on disk: $(px "du -sb $D/repo | cut -f1") bytes"

say "4. ten runs of pleskbackup alone"
echo "+ PLESK_BACKUP_PASSWORD=\$(cat $D/key) $BACKUP_CMD > /dev/null"
T_ALONE=()
for i in 1 2 3 4 5 6 7 8 9 10; do
    line=$(px "a=\$(date +%s.%N); PLESK_BACKUP_PASSWORD=\$(cat $D/key) $BACKUP_CMD > /dev/null 2> $D/err.txt; e=\$?; b=\$(date +%s.%N); printf '%s %s %s\n' \"\$(awk -v a=\$a -v b=\$b 'BEGIN {printf \"%.3f\", b - a}')\" \"\$e\" \"\$(tr '\n' ' ' < $D/err.txt | cut -c1-300)\"")
    echo "call $i: $line"
    T_ALONE+=("${line%% *}")
done
read -r M_ALONE X_ALONE <<<"$(median_max "${T_ALONE[@]}")"
echo "median $M_ALONE s, slowest $X_ALONE s; restic's share of the median piped call: $(awk -v a="$M_PIPE" -v b="$M_ALONE" 'BEGIN {printf "%.3f", a - b}') s"

say "5. what the dump is"
echo "+ $RESTIC -r $D/repo dump latest example.test-config.tar > $D/cfg.tar"
px "RESTIC_PASSWORD_FILE=$D/key $RESTIC -r $D/repo dump latest example.test-config.tar > $D/cfg.tar"
echo "size $(px "stat -c %s $D/cfg.tar") bytes; file: $(px "file -b $D/cfg.tar")"
echo "tar -tvf (first lines):"
px "tar -tvf $D/cfg.tar | head -n 12"
echo "entries: $(px "tar -tf $D/cfg.tar | wc -l")"
echo "+ plesk bin pleskrestore --info $D/cfg.tar (first lines):"
px "PLESK_BACKUP_PASSWORD=\$(cat $D/key) plesk bin pleskrestore --info $D/cfg.tar 2>&1 | head -n 15" || true

say "6. one whole-server configuration dump, as 0.3.0 runs it"
echo "+ plesk bin pleskbackup --server -exclude-mail -exclude-files -exclude-databases -exclude-logs -include-server-settings -output-file $D/server.tar"
line=$(px "a=\$(date +%s.%N); plesk bin pleskbackup --server -exclude-mail -exclude-files -exclude-databases -exclude-logs -include-server-settings -output-file $D/server.tar > $D/err.txt 2>&1; e=\$?; b=\$(date +%s.%N); printf '%s %s %s\n' \"\$(awk -v a=\$a -v b=\$b 'BEGIN {printf \"%.3f\", b - a}')\" \"\$e\" \"\$(stat -c %s $D/server.tar 2>/dev/null || echo none)\"")
echo "seconds, exit, bytes: $line (output: $(px "tr '\n' ' ' < $D/err.txt | cut -c1-300"))"
echo "this is route B's cost per run on a server with one subscription"

say "7. the change"
echo "+ plesk bin subscription --update-php-settings example.test -settings $D/php-512.ini   (file: memory_limit=512M)"
px "plesk bin subscription --update-php-settings example.test -settings $D/php-512.ini >/dev/null"
echo "+ plesk bin dns --del example.test -a relicaltest -ip 192.0.2.10 && plesk bin dns --add example.test -a relicaltest -ip 192.0.2.20"
px 'plesk bin dns --del example.test -a relicaltest -ip 192.0.2.10 >/dev/null && plesk bin dns --add example.test -a relicaltest -ip 192.0.2.20 >/dev/null'
echo "+ plesk bin mail --update alice@example.test -passwd <new password>"
px "plesk bin mail --update alice@example.test -passwd '$NEW_PASS' >/dev/null"
values "after the change"

say "8. put back from the newest backup ($D/cfg.tar)"
restore_try() { # restore_try <label> <command>
    echo "+ $2"
    local out code
    out=$(px "cd $D; a=\$(date +%s.%N); PLESK_BACKUP_PASSWORD=\$(cat $D/key) $2 > $D/restore.txt 2>&1; e=\$?; b=\$(date +%s.%N); printf '%s %s\n' \"\$(awk -v a=\$a -v b=\$b 'BEGIN {printf \"%.3f\", b - a}')\" \"\$e\"")
    code=${out##* }
    echo "  $1: seconds and exit: $out"
    echo "  its output:"
    px "sed 's/^/    | /' $D/restore.txt | head -n 40"
    [ "$code" = 0 ]
}
if ! restore_try "try 1, the file where it is" "plesk bin pleskrestore --restore $D/cfg.tar -level domains -filter list:example.test -configuration-only"; then
    DUMPS=$(px "sed -n 's/^DUMP_D[[:space:]]*//p' /etc/psa/psa.conf")
    echo "  Plesk's backup folder (DUMP_D of /etc/psa/psa.conf): $DUMPS"
    px "cp $D/cfg.tar '$DUMPS/s3l1-cfg.tar' && chown psaadm:psaadm '$DUMPS/s3l1-cfg.tar' 2>/dev/null || true"
    if ! restore_try "try 2, the file in Plesk's backup folder" "plesk bin pleskrestore --restore '$DUMPS/s3l1-cfg.tar' -level domains -filter list:example.test -configuration-only"; then
        restore_try "try 3, with -ignore-sign (listed in --help)" "plesk bin pleskrestore --restore '$DUMPS/s3l1-cfg.tar' -level domains -filter list:example.test -configuration-only -ignore-sign" || true
    fi
    px "rm -f '$DUMPS/s3l1-cfg.tar'"
fi
values "after the restore"

say "9. summary"
echo "piped calls: median $M_PIPE s, slowest $X_PIPE s; pleskbackup alone: median $M_ALONE s, slowest $X_ALONE s"
echo PASS
