#!/usr/bin/env bash
#
# End to end of email archiving (plan 9.3) on Dovecot 2.3 in a Debian 12
# container. archive-dovecot.sh runs it with /work/relical and
# /work/restic.
#
# Part A (task C18), steps A1 to A11, removes nothing: copy mode, the
# repository's contents read straight from restic, the live mail
# untouched, a run that uploads nothing, a flag change and a move, a lost
# dovecot-uidlist, every restore mode with a refused repeat, the 0.2.x
# mail restore of non-ASCII folders, a deleted state directory and
# archive-rebuild, backups and forget leaving the archive alone, the ssh
# argument lists against a hostile /root/.ssh/config, a change of
# server_id, and the key escrow. It prints "E2E ARCHIVE A PASS".
#
# Part B (task C23), steps B0 to B9, is copy and delete on the same data:
# the grace period, the cap, removal under an open IMAP session with
# deliveries and flag changes inside the removal window, SIGTERM and
# SIGKILL at the upload, the confirmation and the expunge, a clean-up,
# a rolled-back destination, and at the end every removal recorded once
# and restorable. It prints "E2E ARCHIVE B PASS".
#
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive LC_ALL=C.UTF-8
if ! command -v doveadm >/dev/null || ! command -v jq >/dev/null || ! command -v ssh >/dev/null; then
  apt-get update -qq && apt-get install -y -qq dovecot-imapd openssh-client jq >/dev/null
fi
fail() { echo "FAIL: $*"; exit 1; }
step() { echo "== $*"; }

NOW=$(date +%s)
DAY=86400
ROOT=/var/qmail/mailnames
DOM=example.test
GUID=6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f
A=alice@$DOM
B=bob@$DOM
MA=$ROOT/$DOM/alice/Maildir
MB=$ROOT/$DOM/bob/Maildir

useradd -r -u 2000 -U -d /nonexistent -s /usr/sbin/nologin popuser

# ---------------------------------------------------------------- Dovecot
cat > /etc/dovecot/conf.d/99-relical-e2e.conf <<'EOC'
mail_location = maildir:/var/qmail/mailnames/%d/%n/Maildir
first_valid_uid = 2000
namespace inbox {
  prefix = INBOX.
  separator = .
}
service imap-login {
  inet_listener imap {
    port = 0
  }
  inet_listener imaps {
    port = 0
  }
}
passdb {
  driver = passwd-file
  args = /etc/dovecot/e2e-users
}
userdb {
  driver = passwd-file
  args = /etc/dovecot/e2e-users
}
mail_plugins = $mail_plugins quota
log_path = /var/log/dovecot.log
plugin {
  quota = maildir:User quota
  quota_rule = *:storage=1G
}
EOC
printf '%s\n' "$A:{PLAIN}e2e:2000:2000::$ROOT/$DOM/alice::" "$B:{PLAIN}e2e:2000:2000::$ROOT/$DOM/bob::" > /etc/dovecot/e2e-users
dovecot

# ------------------------------------------------------------------ mail
# put <Maildir> <folder dir> <age days> <flags> <id> [new]: one message,
# whose body is its id (so two messages with one id are one content),
# received <age days> ago. The folder dir is "" for INBOX or the
# Maildir++ directory name (".Tr&AOQ-ger"); flags are the maildir info
# letters (F flagged, S seen).
SEQ=0
put() {
  local md=$1 dir=$2 age=$3 flags=$4 id=$5 sub=cur
  [ "${6:-}" = new ] && sub=new
  local d=$md${dir:+/$dir}
  mkdir -p "$d/cur" "$d/new" "$d/tmp"
  SEQ=$((SEQ + 1))
  local f="$d/$sub/$((NOW - age * DAY)).M${SEQ}P1.e2e"
  [ "$sub" = cur ] && f="$f:2,$flags"
  printf 'From: sender@example.test\nMessage-ID: <%s@example.test>\nSubject: %s\n\nbody of %s\n' "$id" "$id" "$id" > "$f"
  touch -d "@$((NOW - age * DAY))" "$f"
}
# A 3 MB message.
big() {
  local f="$MA/cur/$((NOW - 400 * DAY)).Mbig.e2e:2,S"
  { printf 'From: sender@example.test\nMessage-ID: <big@example.test>\nSubject: big\n\n'; head -c 3145728 /dev/zero | tr '\0' 'x' | fold -w 76; } > "$f"
  touch -d "@$((NOW - 400 * DAY))" "$f"
}
put "$MA" ""                               2   S  a-inbox-1
put "$MA" ""                               400 S  a-inbox-2
put "$MA" ""                               800 S  a-inbox-3
put "$MA" ""                               400 FS a-inbox-flagged
put "$MA" ""                               2   "" a-inbox-new new
put "$MA" ""                               800 S  shared
big
put "$MA" .Sent                            2   S  a-sent-1
put "$MA" .Sent                            400 S  a-sent-2
put "$MA" .Work                            800 S  a-work-1
put "$MA" .Work                            900 S  shared
put "$MA" .Work.Projects                   400 S  a-projects-1
put "$MA" .Work.Projects                   2   S  a-projects-2
put "$MA" '.My Folder'                     2   S  a-my-1
put "$MA" '.My Folder'                     800 FS a-my-flagged
put "$MA" '.Tr&AOQ-ger'                    400 S  a-traeger-1
put "$MA" '.Tr&AOQ-ger'                    400 S  a-traeger-2
put "$MA" '.R&-D'                          800 S  a-rd-1
put "$MA" '.R&-D'                          2   S  a-rd-2
put "$MA" '.R&-D'                          400 S  a-rd-3
put "$MA" .-dash                           400 S  a-dash-1
put "$MA" '.Restored 2026-01-01 deadbeef'  800 S  a-restored-old
put "$MA" '.Restored furniture invoices'   800 S  a-furniture-1
put "$MA" '.Restored furniture invoices'   400 S  a-furniture-2
put "$MB" ""                               2   S  b-inbox-1
put "$MB" ""                               800 S  shared
put "$MB" ""                               400 FS b-inbox-flagged
put "$MB" .Sent                            400 S  b-sent-1
put "$MB" .Work                            2   S  b-work-1
put "$MB" '.Tr&AOQ-ger'                    800 S  b-traeger-1
put "$MB" '.Tr&AOQ-ger'                    2   S  b-traeger-2
put "$MB" '.Tr&AOQ-ger'                    400 S  b-traeger-3
put "$MB" '.R&-D'                          400 S  b-rd-1
put "$MB" '.R&-D'                          800 S  b-rd-2
chown -R popuser:popuser $ROOT
chmod 700 $ROOT/$DOM/alice $ROOT/$DOM/bob

# status <login> [pattern...]: "<folder>\t<messages>" per folder, sorted;
# every folder of the mailbox without a pattern.
status() {
  local u=$1; shift
  [ $# -gt 0 ] || set -- INBOX 'INBOX.*'
  doveadm -f tab mailbox status -u "$u" messages -- "$@" | tail -n +2 | LC_ALL=C sort
}
status $A | tee /tmp/alice-folders.txt
status $B | tee /tmp/bob-folders.txt
printf '%s\t%s\n' INBOX 7 INBOX.Sent 2 INBOX.Work 2 INBOX.Work.Projects 2 'INBOX.My Folder' 2 INBOX.Träger 2 'INBOX.R&D' 3 \
  INBOX.-dash 1 'INBOX.Restored 2026-01-01 deadbeef' 1 'INBOX.Restored furniture invoices' 2 | LC_ALL=C sort | diff - /tmp/alice-folders.txt || fail "alice's folders as made"
printf '%s\t%s\n' INBOX 3 INBOX.Sent 1 INBOX.Work 1 INBOX.Träger 3 'INBOX.R&D' 2 | LC_ALL=C sort | diff - /tmp/bob-folders.txt || fail "bob's folders as made"
[ -z "$(doveadm config -h mailbox_list_utf8)" ] || fail "Dovecot 2.3 answered for mailbox_list_utf8"
doveadm -f tab quota get -u $A | grep -q STORAGE || fail "no quota for alice"
[ -f "$MA/maildirsize" ] || fail "the quota plugin wrote no maildirsize"

# --------------------------------------------------------- webspace, keys
useradd -u 10001 -U -d /var/www/vhosts/$DOM -s /usr/sbin/nologin exampleuser
W=/var/www/vhosts/$DOM
mkdir -p $W/httpdocs
echo '<h1>example</h1>' > $W/httpdocs/index.html
chown -R exampleuser:exampleuser $W
chmod 710 $W
install -d -m 700 /etc/relical /etc/relical/keys /etc/relical/escrow

# The escrow identity is made by Relical itself, as an administrator would
# make it on another computer; only its public key goes into the config.
/work/relical escrow-keygen > /etc/relical/escrow/identity.txt
grep -q '^AGE-SECRET-KEY-1' /etc/relical/escrow/identity.txt || fail "escrow-keygen printed no identity"
RECIPIENT=$(sed -n 's/^# public key: //p' /etc/relical/escrow/identity.txt)
[ -n "$RECIPIENT" ] || fail "escrow-keygen printed no public key"
[ ! -e /etc/relical/config.json ] || fail "escrow-keygen wrote a config"

# doveadm through a wrapper that logs every call, so the test can say
# what Relical asked Dovecot to do (no expunge in part A, no -p on 2.3).
cat > /usr/local/bin/doveadm-logged <<'EOW'
#!/bin/sh
printf '%s\n' "$*" >> /var/log/relical-doveadm.log
exec /usr/bin/doveadm "$@"
EOW
chmod 755 /usr/local/bin/doveadm-logged

# The inventory as a panel adapter would print it: one subscription with
# mail and files, its domain archived in copy mode.
cat > /etc/relical/inventory.json <<EOI
{
  "version": 2,
  "subscriptions": [
    {
      "id": "1", "name": "$DOM", "renamed_from": "",
      "sys_user": "exampleuser", "uid": 10001, "gid": 10001, "home": "$W",
      "features": ["mail", "files"],
      "mail_domains": ["$DOM"],
      "files": ["$W"],
      "file_excludes": ["logs/**", "tmp/**", "restored-*"],
      "databases": [],
      "destination": "",
      "retention": null,
      "panel_status": "active",
      "owner": {"id": "5", "login": "cust1", "type": "customer"},
      "archive": {
        "mode": "copy", "age_days": 365, "keep_flagged": true, "interval_hours": 24,
        "destination": "", "single_copy_ack": false,
        "domains": [{"id": "1", "guid": "$GUID", "name": "$DOM", "state": "active", "enabled_by": ["plan"], "frozen_by": []}]
      }
    }
  ],
  "skipped": [],
  "domains_off": []
}
EOI
chmod 600 /etc/relical/inventory.json

# config <server_id> <file>: the configuration, with a local destination
# whose archive repositories and escrow sit below /srv/repo.
config() {
  cat > "$2" <<EOC
{
  "version": 2,
  "server_id": "$1",
  "restic_bin": "/work/restic",
  "doveadm_bin": "/usr/local/bin/doveadm-logged",
  "state_dir": "/var/lib/relical",
  "keys_dir": "/etc/relical/keys",
  "mailbox_pattern": "$ROOT/{domain}/{mailbox}/Maildir",
  "mail_folder_prefix": "INBOX.",
  "default_destination": "local",
  "destinations": {"local": {"repository": "/srv/repo/{subscription}", "archive_repository": "/srv/repo/_archive/{archive}", "prune": "local"}},
  "inventory_command": ["/bin/cat", "/etc/relical/inventory.json"],
  "escrow": {"recipients": ["$RECIPIENT"], "destination": "", "keep_daily": 30, "keep_monthly": 12}
}
EOC
  chmod 600 "$2"
}
config e2e.example.test /etc/relical/config.json
R="/work/relical -config /etc/relical/config.json"
$R inventory > /tmp/inventory.json || { cat /tmp/inventory.json; fail "inventory"; }

# ------------------------------------------------------------- helpers
# live: "<folder dir>/<cur|new>/<file name> <sha256>" of every message
# file of both mailboxes, sorted: what the live mail is, byte for byte.
live() {
  (cd $ROOT/$DOM && find . \( -path '*/cur/*' -o -path '*/new/*' \) -type f -exec sha256sum {} + | awk '{print $2, $1}' | LC_ALL=C sort)
}
# live_shas: the distinct SHA-256 of every message the mailboxes hold.
live_shas() { live | awk '{print $NF}' | LC_ALL=C sort -u; }
# searches: what Dovecot answers for "search ALL" in both mailboxes.
searches() { for u in $A $B; do echo "$u"; doveadm search -u "$u" ALL | LC_ALL=C sort; done; }
# arepo <restic args>: restic on the archive's repository with its key,
# through a cache of the test's own.
arepo() {
  RESTIC_REPOSITORY=/srv/repo/_archive/$AID RESTIC_PASSWORD_FILE=/etc/relical/keys/archive/$AID.key \
    RESTIC_CACHE_DIR=/tmp/e2e-restic-cache /work/restic "$@"
}
# snaps [kind]: the ids of the archive's snapshots (of one kind), sorted.
snaps() {
  arepo snapshots --json --no-cache | jq -r --arg k "${1:-}" '.[] | select($k == "" or (.tags | index("kind:" + $k))) | .id' | LC_ALL=C sort
}
# jqt <file> <filter>: true when the jq filter holds for the JSON file.
jqt() { jq -e "$2" "$1" >/dev/null; }
# arun <name> [archive flags]: one archive run of the domain (or --due);
# it must succeed in copy mode with no alarm and, unless WARN_OK=1, no
# warning. The output is /tmp/<name>.json.
arun() {
  local name=$1; shift
  [ $# -gt 0 ] || set -- --domain $DOM
  $R archive "$@" > /tmp/$name.json || { cat /tmp/$name.json; fail "archive run $name exited $?"; }
  jq -c '.[] | select(.unit == "archive") | .archive | {added, new_contents, new_bytes, confirmed, gone, batches, warnings}' /tmp/$name.json
  jqt /tmp/$name.json '[.[] | select(.unit == "archive")] | length == 1' || fail "$name: not one archive result"
  jqt /tmp/$name.json '.[] | select(.unit == "archive") | .ok and .archive.domain == "example.test" and .archive.alarms == []
    and .archive.removal == {"state": "skipped", "reason": "mode is copy", "candidates": 0, "removed": 0, "removed_bytes": 0, "capped": 0}
    and ($ENV.WARN_OK == "1" or .archive.warnings == [])' \
    || { cat /tmp/$name.json; fail "$name: not a clean copy-mode run"; }
}
# facts <name> <added> <new_contents> <confirmed> <gone>: the counts of
# run <name>.
facts() {
  jq -e --argjson a "$2" --argjson n "$3" --argjson c "$4" --argjson g "$5" \
    '.[] | select(.unit == "archive") | .archive | .added == $a and .new_contents == $n and .confirmed == $c and .gone == $g and .behind_bytes == 0' \
    /tmp/$1.json >/dev/null || fail "$1: expected added $2, new contents $3, confirmed $4, gone $5"
}

# ---------------------------------------- the 0.2.x mail backup, first
# The rolling mail unit backs the domain up while it is not archived yet;
# its snapshot serves the 0.2.x restore of the non-ASCII folders below.
$R backup --subscription $DOM --unit mail > /tmp/backup-mail.json || { cat /tmp/backup-mail.json; fail "mail backup"; }
jqt /tmp/backup-mail.json '.[0].ok and .[0].unit == "mail" and .[0].mailboxes == 2' || fail "mail backup result"

# ------------------------------------------------- A1: the first copy
step "A1 first copy"
live > /tmp/live-0.txt
searches > /tmp/search-0.txt
arun run1 --due
facts run1 34 32 32 0
AID=$(jq -r '.[] | select(.unit == "archive") | .archive.id' /tmp/run1.json)
[[ $AID =~ ^a[0-9a-f]{16}$ ]] || fail "archive id '$AID'"
# The process that made the archive key escrowed it.
jqt /tmp/run1.json '.[] | select(.unit == "escrow") | .ok and .subscription == "_server"' || fail "the new archive key was not escrowed"
# Copying changed no message and nothing Dovecot reports.
live | diff /tmp/live-0.txt - || fail "the first copy changed the live mail"
searches | diff /tmp/search-0.txt - || fail "search ALL differs after the first copy"
# Copy mode asked Dovecot for nothing that changes mail.
if grep -E '^(expunge|import|move|copy|flags|save|mailbox (create|delete|rename))' /var/log/relical-doveadm.log; then
  fail "the copy ran a doveadm command that changes mail"
fi
grep -q '^-f tab fetch -u alice@example.test ' /var/log/relical-doveadm.log || fail "the copy did not fetch alice's folders"

# Every content in the repository hashes to its name, and the names are
# exactly the messages of both mailboxes (the same message in two folders
# and in two mailboxes is one content). Read straight from restic.
mapfile -t CONTENT_SNAPS < <(snaps content)
[ "${#CONTENT_SNAPS[@]}" = 1 ] || fail "the first copy made ${#CONTENT_SNAPS[@]} content snapshots"
contents_check() {
  rm -rf /tmp/dump && mkdir /tmp/dump
  local s
  for s in $(snaps content); do
    arepo dump --archive tar "$s" / | tar -x -C /tmp/dump
  done
  local f n=0 bad=0
  while IFS= read -r -d '' f; do
    n=$((n + 1))
    [ "$(sha256sum < "$f" | cut -c1-64)" = "$(basename "$f")" ] || { echo "content $f does not hash to its name"; bad=1; }
  done < <(find /tmp/dump -path '*/stage/c/*/*' -type f -print0)
  [ "$bad" = 0 ] || fail "contents in the repository do not hash to their names"
  find /tmp/dump -path '*/stage/c/*/*' -type f -printf '%f\n' | LC_ALL=C sort > /tmp/repo-shas.txt
  echo "$n contents dumped"
}
contents_check
live_shas | diff - /tmp/repo-shas.txt || fail "the repository's contents are not the live messages"
[ "$(wc -l < /tmp/repo-shas.txt)" = 32 ] || fail "32 contents expected in the repository"
BIG=$(sha256sum < "$(ls $MA/cur/*.Mbig.*)" | cut -c1-64)
[ "$(find /tmp/dump -name "$BIG" -size +3M | wc -l)" = 1 ] || fail "the 3 MB message is not in the repository whole"
# The bundle the first run escrowed decrypts with the identity and holds
# exactly the keys directory.
# decrypt_check <server_id>: the newest bundle escrowed for that server.
decrypt_check() {
  local bundle
  bundle=$(ls -t /srv/repo/_escrow/$1/*.tar.age | head -n 1)
  [ -n "$bundle" ] || fail "no escrow bundle below /srv/repo/_escrow"
  rm -rf /tmp/escrow-out
  /work/relical escrow-decrypt --identity /etc/relical/escrow/identity.txt --in "$bundle" --out /tmp/escrow-out > /tmp/escrow-decrypt.json \
    || { cat /tmp/escrow-decrypt.json; fail "escrow-decrypt $bundle"; }
  diff -r /etc/relical/keys /tmp/escrow-out/keys || fail "the escrow bundle $bundle differs from the keys directory"
  [ -f "/tmp/escrow-out/keys/archive/$AID.key" ] || fail "the escrow bundle lacks the archive key"
}
decrypt_check e2e.example.test
$R archive-status --domain $DOM > /tmp/status-1.json || { cat /tmp/status-1.json; fail "archive-status"; }
MBX_A=$(jq -r '.mailboxes[] | select(.logins == ["alice@example.test"]) | .mbx' /tmp/status-1.json)
MBX_B=$(jq -r '.mailboxes[] | select(.logins == ["bob@example.test"]) | .mbx' /tmp/status-1.json)
[[ $MBX_A =~ ^[0-9]+$ && $MBX_B =~ ^[0-9]+$ ]] || fail "archive-status does not list alice and bob"
jqt /tmp/status-1.json '.state == "active" and .mode == "copy" and .messages == 34 and .contents == 32 and .confirmed_percent == 100
  and .first_pass_complete and .alarms == [] and ([.mailboxes[].live_messages] | add) == 34' || { cat /tmp/status-1.json; fail "archive-status after the first copy"; }

# ------------------------------------- A2: a second run uploads nothing
step "A2 second run"
snaps > /tmp/snaps-1.txt
arun run2
facts run2 0 0 0 0
jqt /tmp/run2.json '.[0].archive.new_bytes == 0' || fail "run2 uploaded"
snaps | diff /tmp/snaps-1.txt - || fail "a run with nothing new wrote a snapshot"

# --------------------------------- A3: a flag change and a move: events
step "A3 flags and a move"
doveadm flags add -u $A '\Flagged' mailbox INBOX.Sent HEADER Message-ID a-sent-1
doveadm move -u $A INBOX.Work.Projects mailbox INBOX.Work HEADER Message-ID a-work-1
# Dovecot keeps the moved message's GUID under a new file name.
MOVED=$(doveadm -f tab fetch -u $A 'guid storageid' mailbox INBOX.Work.Projects HEADER Message-ID a-work-1 | tail -n +2)
[ "$(cut -f1 <<<"$MOVED")" != "$(cut -f2 <<<"$MOVED")" ] || fail "Dovecot kept the moved file's name; the move does not test the storage id"
arun run3
# The moved message is one new instance of an archived content and one
# gone; the flag change is only an event. Nothing is uploaded but the
# events snapshot.
facts run3 1 0 0 1
jqt /tmp/run3.json '.[0].archive.new_bytes == 0' || fail "run3 uploaded"
snaps content | diff <(printf '%s\n' "${CONTENT_SNAPS[@]}") - || fail "the move uploaded a content snapshot"
[ "$(snaps events | wc -l)" = 1 ] || fail "the flag change and the move gave no events snapshot"
EV=$(snaps events)
arepo dump "$EV" /var/qmail/mailnames/.relical-archive/$AID/stage/manifest.jsonl > /tmp/events-manifest.jsonl
# One flag line (\Flagged added: "FS"), one gone line and one add line
# with the moved message's GUID, and no content line.
jq -se --arg g "$(cut -f1 <<<"$MOVED")" '
  ([.[] | select(.t == "flags")] | length == 1 and .[0].flags == "FS") and
  ([.[] | select(.t == "gone")] | length == 1) and
  ([.[] | select(.t == "add")] | length == 1 and .[0].guid == $g) and
  ([.[] | select(.t == "content")] | length == 0)' /tmp/events-manifest.jsonl >/dev/null \
  || { cat /tmp/events-manifest.jsonl; fail "the events manifest does not record the flag change and the move"; }

# ---------------------- A4: a lost dovecot-uidlist re-uploads nothing
step "A4 lost dovecot-uidlist"
OLD_PROJ=$(doveadm -f tab mailbox status -u $A guid INBOX.Work.Projects | tail -n 1)
rm "$MA/.Work.Projects/dovecot-uidlist"
# A mail client's reads: Dovecot answers the first from its stale index
# and gives the folder a new GUID on the next (lab Q9). Until a read makes
# it renumber, the folder's status is unchanged and a run skips it.
for _ in 1 2; do doveadm fetch -u $A guid mailbox INBOX.Work.Projects all >/dev/null 2>&1 || true; done
NEW_PROJ=$(doveadm -f tab mailbox status -u $A guid INBOX.Work.Projects | tail -n 1)
[ "$OLD_PROJ" != "$NEW_PROJ" ] || fail "the lost uidlist kept the folder GUID $OLD_PROJ"
OLD_PROJ=${OLD_PROJ##*$'\t'} NEW_PROJ=${NEW_PROJ##*$'\t'}
# The folder's three messages are recorded again under its new GUID, the
# three old instances are gone, and nothing is uploaded.
arun run4
facts run4 3 0 0 3
snaps content | diff <(printf '%s\n' "${CONTENT_SNAPS[@]}") - || fail "the lost uidlist uploaded a content snapshot"
$R archive-points --domain $DOM --from "$MBX_A" > /tmp/points-a.json
jq -e --arg n "$NEW_PROJ" --arg o "$OLD_PROJ" \
  '[.folders[] | select(.names[-1] == "INBOX.Work.Projects")] | map({guid, live, messages}) | sort_by(.guid)
   == ([{guid: $o, live: false, messages: 3}, {guid: $n, live: true, messages: 3}] | sort_by(.guid))' /tmp/points-a.json >/dev/null \
  || { jq . /tmp/points-a.json; fail "the folders of Work.Projects in archive-points"; }

# ------------------------------------------------------- A5: restores
step "A5 restores"
# restore_check <json> <login> <table>: the restore of <json> succeeded,
# every folder it names arrived whole, and the target folder holds exactly
# <table> ("<folder below the target>\t<count>" lines), nothing else.
restore_check() {
  local out=$1 login=$2 table=$3 T
  jqt "$out" '(has("error") | not) and .not_restored == [] and ([.folders[] | select(.staged != .imported)] == [])
    and ([.folders[].imported] | add) == .messages' || { cat "$out"; fail "restore $out"; }
  T=$(jq -r .restored_to "$out")
  [[ $T == "INBOX.Restored archive "* ]] || fail "restored to '$T'"
  status "$login" "$T" "$T.*" > /tmp/restored.txt
  printf '%s' "$table" | sed "s|^|$T.|" | LC_ALL=C sort > /tmp/restored-want.txt
  diff /tmp/restored-want.txt /tmp/restored.txt || fail "restore into $T: folders or counts differ"
  jq -r '.folders[] | "\(.name)\t\(.imported)"' "$out" | LC_ALL=C sort | diff /tmp/restored-want.txt - || fail "restore $out names other folders than arrived"
}
fguid() { jq -r --arg n "$2" '.folders[] | select(.live and .names[-1] == $n) | .guid' "$1"; }
$R archive-points --domain $DOM --from "$MBX_A" > /tmp/points-alice.json
$R archive-points --domain $DOM --from "$MBX_B" > /tmp/points-bob.json
RUN1=$(jq -r '.[0].archive.rid' /tmp/run1.json)
jq -e --arg r "$RUN1" '[.runs[].run] | index($r) != null' /tmp/points-alice.json >/dev/null || fail "archive-points does not list the first run"

# Everything alice ever had, once, in the folder of its newest instance
# and with its last flags: the moved message in Work.Projects, the
# message held in INBOX and Work in INBOX (its newer copy).
$R archive-restore --domain $DOM --from "$MBX_A" --into $A --request 20261107100000-a10000000000000000000001 > /tmp/restore-all.json || { cat /tmp/restore-all.json; fail "restore everything"; }
restore_check /tmp/restore-all.json $A "$(printf '%s\t%s\n' INBOX 7 Sent 2 Work.Projects 3 'My Folder' 2 Träger 2 'R&D' 3 -dash 1 \
  'Restored 2026-01-01 deadbeef' 1 'Restored furniture invoices' 2)"
T_ALL=$(jq -r .restored_to /tmp/restore-all.json)
doveadm -f tab fetch -u $A flags mailbox "$T_ALL.Sent" HEADER Message-ID a-sent-1 | grep -q 'Flagged' || fail "the restore did not bring the last flags"
doveadm -f tab fetch -u $A hdr.subject mailbox "$T_ALL.Work.Projects" ALL | grep -qx 'a-work-1' || fail "the moved message is not restored in its new folder"
cmp <(doveadm fetch -u $A text mailbox "$T_ALL.INBOX" HEADER Message-ID big) <(doveadm fetch -u $A text mailbox INBOX HEADER Message-ID big) \
  || fail "the restored 3 MB message differs from the live one"

# bob's Träger by its folder GUID.
G_TRAEGER=$(fguid /tmp/points-bob.json INBOX.Träger)
[[ $G_TRAEGER =~ ^[0-9a-f]{32}$ ]] || fail "no folder GUID for bob's Träger"
$R archive-restore --domain $DOM --from "$MBX_B" --into $B --folder-guid "$G_TRAEGER" --request 20261107100100-b20000000000000000000002 > /tmp/restore-traeger.json \
  || { cat /tmp/restore-traeger.json; fail "restore Träger"; }
restore_check /tmp/restore-traeger.json $B "$(printf '%s\t%s\n' Träger 3)"
# The same restore again is refused, and creates nothing.
status $B > /tmp/bob-before-repeat.txt
if $R archive-restore --domain $DOM --from "$MBX_B" --into $B --folder-guid "$G_TRAEGER" --request 20261107100100-b20000000000000000000002 > /tmp/restore-again.json; then
  fail "a repeated restore was not refused"
fi
jqt /tmp/restore-again.json '.error | test("already exists")' || { cat /tmp/restore-again.json; fail "the repeated restore's error"; }
status $B | diff /tmp/bob-before-repeat.txt - || fail "the refused restore changed bob's folders"

# alice's R&D by its folder GUID.
$R archive-restore --domain $DOM --from "$MBX_A" --into $A --folder-guid "$(fguid /tmp/points-alice.json 'INBOX.R&D')" \
  --request 20261107100200-c30000000000000000000003 > /tmp/restore-rd.json || { cat /tmp/restore-rd.json; fail "restore R&D"; }
restore_check /tmp/restore-rd.json $A "$(printf '%s\t%s\n' 'R&D' 3)"

# alice as she was after the first run: every folder as it was made.
$R archive-restore --domain $DOM --from "$MBX_A" --into $A --as-at "$RUN1" --request 20261107100300-d40000000000000000000004 > /tmp/restore-asat.json \
  || { cat /tmp/restore-asat.json; fail "restore as at the first run"; }
restore_check /tmp/restore-asat.json $A "$(printf '%s\t%s\n' INBOX 7 Sent 2 Work 2 Work.Projects 2 'My Folder' 2 Träger 2 'R&D' 3 -dash 1 \
  'Restored 2026-01-01 deadbeef' 1 'Restored furniture invoices' 2)"

# alice's mail received between 500 and 100 days ago: the 400-day messages.
$R archive-restore --domain $DOM --from "$MBX_A" --into $A --since $((NOW - 500 * DAY)) --before $((NOW - 100 * DAY)) \
  --request 20261107100400-e50000000000000000000005 > /tmp/restore-range.json || { cat /tmp/restore-range.json; fail "restore a date range"; }
restore_check /tmp/restore-range.json $A "$(printf '%s\t%s\n' INBOX 3 Sent 1 Work.Projects 1 Träger 2 'R&D' 1 -dash 1 'Restored furniture invoices' 1)"

# ------------------- A6: the 0.2.x mail restore of non-ASCII folders
step "A6 mail restore of Träger and R&D"
# From the mail backup taken before archiving began; Dovecot 2.3 stores
# modified UTF-7 names, so the import runs without -p.
# The log holds A5's archive-restore imports already; only the lines these
# two restores add are theirs.
before=$(wc -l < /var/log/relical-doveadm.log)
for f in 'INBOX.Träger 3' 'INBOX.R&D 2'; do
  name=${f% *}; n=${f##* }
  $R restore --domain $DOM --mailbox bob --folder "$name" > /tmp/restore-mail.json || { cat /tmp/restore-mail.json; fail "mail restore of $name"; }
  jq -e --argjson n "$n" '.messages == $n' /tmp/restore-mail.json >/dev/null \
    || { cat /tmp/restore-mail.json; fail "mail restore of $name did not bring back $n messages"; }
  T=$(jq -r .restored_to /tmp/restore-mail.json)
  status $B "$T" "$T.*" | diff <(printf '%s\t%s\n' "$T.${name#INBOX.}" "$n") - || fail "mail restore of $name: folders or counts differ"
  # The restore folder is named after the snapshot; the next folder of the
  # same snapshot needs it gone.
  doveadm mailbox delete -u $B -s -- "$T.${name#INBOX.}"
done
tail -n +$((before + 1)) /var/log/relical-doveadm.log | { grep '^import ' || true; } > /tmp/mail-imports.txt
[ "$(wc -l < /tmp/mail-imports.txt)" = 2 ] || { cat /tmp/mail-imports.txt; fail "the mail restores did not run one import each"; }
if grep -e ' -p ' /tmp/mail-imports.txt; then fail "an import on Dovecot 2.3 passed -p"; fi

# ------------- A5 (end): into another mailbox after bob's is deleted
step "A5 restore of bob into alice"
rm -rf "$MB"
$R archive-restore --domain $DOM --from "$MBX_B" --into $A --request 20261107100500-f60000000000000000000006 > /tmp/restore-bob.json \
  || { cat /tmp/restore-bob.json; fail "restore bob into alice"; }
jqt /tmp/restore-bob.json '.from == ["bob@example.test"] and .mailbox == "alice" and .messages == 10' || { cat /tmp/restore-bob.json; fail "restore bob into alice: result"; }
restore_check /tmp/restore-bob.json $A "$(printf '%s\t%s\n' INBOX 3 Sent 1 Work 1 Träger 3 'R&D' 2)"
# No restore asked Dovecot for anything but the import of its own stage.
if grep -E '^(expunge|move|copy|flags|mailbox (delete|rename))' /var/log/relical-doveadm.log; then
  fail "a restore ran a doveadm command that changes existing mail"
fi
if grep '^import ' /var/log/relical-doveadm.log | grep -e ' -p '; then fail "an archive restore on Dovecot 2.3 passed -p"; fi

# The restored messages are archived like any others: new instances of
# contents the archive holds, nothing uploaded, no warning. bob's mailbox
# is gone.
arun run5
jqt /tmp/run5.json '.[0].archive | .new_contents == 0 and .new_bytes == 0 and .added == 70 and .gone == 10' \
  || { cat /tmp/run5.json; fail "run5: the restored messages"; }
snaps content | diff <(printf '%s\n' "${CONTENT_SNAPS[@]}") - || fail "archiving the restored messages uploaded a content snapshot"

# ------------- A7: the state directory deleted, then archive-rebuild
step "A7 state directory deleted and rebuilt"
stable() { jq -S '{archive, domain, mode, messages, contents, archived_bytes, alarms, mailboxes}' "$1"; }
points() { jq -S '{archive, mbx, logins, folders, runs: [.runs[].run]}' "$1"; }
$R archive-status --domain $DOM > /tmp/status-before.json
for m in "$MBX_A" "$MBX_B"; do $R archive-points --domain $DOM --from "$m" > /tmp/points-before-$m.json; done
LIVE=$(jq '[.mailboxes[].live_messages] | add' /tmp/status-before.json)
rm -rf /var/lib/relical
$R archive-rebuild --archive "$AID" --dry-run > /tmp/rebuild-dry.json || { cat /tmp/rebuild-dry.json; fail "archive-rebuild --dry-run"; }
jq -e --argjson l "$LIVE" '.dry_run and .total.rebuilt == {"live_messages": $l, "contents": 32, "removed": 0}' /tmp/rebuild-dry.json >/dev/null \
  || { cat /tmp/rebuild-dry.json; fail "the rebuild dry run"; }
[ ! -e "/var/lib/relical/archive/$AID/index.db" ] || fail "the rebuild dry run wrote index.db"
$R archive-rebuild --archive "$AID" > /tmp/rebuild.json || { cat /tmp/rebuild.json; fail "archive-rebuild"; }
jq -e --argjson l "$LIVE" '(.dry_run | not) and .kept == null and .total.rebuilt == {"live_messages": $l, "contents": 32, "removed": 0}
  and (.warnings | map(test("had no index.db")) | any)' /tmp/rebuild.json >/dev/null || { cat /tmp/rebuild.json; fail "the rebuild"; }
# The rebuilt index holds what the lost one held, but whether contents
# were confirmed; the next run reads them back again and uploads nothing.
$R archive-status --archive "$AID" > /tmp/status-rebuilt.json
diff <(stable /tmp/status-before.json) <(stable /tmp/status-rebuilt.json) || fail "the rebuilt index differs from the lost one"
for m in "$MBX_A" "$MBX_B"; do
  $R archive-points --archive "$AID" --from "$m" > /tmp/points-rebuilt-$m.json
  diff <(points /tmp/points-before-$m.json) <(points /tmp/points-rebuilt-$m.json) || fail "archive-points of mailbox $m after the rebuild"
done
arun run6
facts run6 0 0 32 0
snaps content | diff <(printf '%s\n' "${CONTENT_SNAPS[@]}") - || fail "the run after the rebuild uploaded a content snapshot"
$R archive --due > /tmp/due-after-rebuild.json || { cat /tmp/due-after-rebuild.json; fail "archive --due after the rebuild"; }
$R archive-status --archive "$AID" > /tmp/status-after.json
diff <(stable /tmp/status-before.json) <(stable /tmp/status-after.json) || fail "the index after the rebuild and a run differs"
jqt /tmp/status-after.json '.confirmed_percent == 100 and .pending_batches == 0 and .first_pass_complete and .state == "active"
  and .subscription == {"id": "1", "name": "example.test"}' || { cat /tmp/status-after.json; fail "archive-status after the rebuild"; }

# ------------- A8: backups and forget leave the archive repository alone
step "A8 backup --all and forget --all"
untouched() { snaps; arepo list packs --no-cache | LC_ALL=C sort; arepo cat config --no-cache | jq -r .id; }
untouched > /tmp/archive-repo-before.txt
for i in 1 2 3; do
  $R backup --all > /tmp/backup-all-$i.json || { cat /tmp/backup-all-$i.json; fail "backup --all ($i)"; }
  jqt /tmp/backup-all-$i.json 'all(.ok) and any(.unit == "files")' || { cat /tmp/backup-all-$i.json; fail "backup --all ($i) results"; }
  $R forget --all > /tmp/forget-all-$i.json || { cat /tmp/forget-all-$i.json; fail "forget --all ($i)"; }
  jqt /tmp/forget-all-$i.json 'all(.ok) and length > 0' || { cat /tmp/forget-all-$i.json; fail "forget --all ($i) results"; }
done
untouched | diff /tmp/archive-repo-before.txt - || fail "backups and forget changed the archive repository"
[ -d /srv/repo/$DOM ] || fail "backup --all made no backup repository"

# ------ A9: every ssh argument list ignores a hostile /root/.ssh/config
step "A9 ssh -G against a hostile /root/.ssh/config"
install -d -m 700 /root/.ssh /etc/relical/ssh
printf 'Host *\n  IdentityFile /x\n  ProxyCommand false\n' > /root/.ssh/config
: > /etc/relical/ssh/id_ed25519
: > /etc/relical/ssh/known_hosts
chmod 600 /root/.ssh/config /etc/relical/ssh/id_ed25519
# Without -F, ssh takes the hostile file: the check below is not vacuous.
ssh -G storage.example.test > /tmp/ssh-g-plain.txt 2>/dev/null
grep -qx 'identityfile /x' /tmp/ssh-g-plain.txt && grep -qx 'proxycommand false' /tmp/ssh-g-plain.txt \
  || fail "ssh does not read /root/.ssh/config here"
# A stand-in ssh on PATH records each argument list and connects nowhere;
# sftp runs the real sftp with it, so the list is the one sftp builds.
install -d /opt/sshlog /tmp/sshargs
cat > /opt/sshlog/ssh <<'EOW'
#!/bin/sh
printf '%s\0' "$@" > "$(mktemp /tmp/sshargs/argv.XXXXXX)"
exit 255
EOW
cat > /opt/sshlog/sftp <<'EOW'
#!/bin/sh
exec /usr/bin/sftp -S /opt/sshlog/ssh "$@"
EOW
chmod 755 /opt/sshlog/ssh /opt/sshlog/sftp
# The same server on a Storage Box-like destination: its sftp_args, as an
# administrator might write them by hand, have no -F /dev/null. A state
# directory of its own, so escrow has a bundle to send.
jq '.state_dir = "/var/lib/relical-sftp"
  | .destinations.local = {"repository": "sftp:u000000-sub1@storage.example.test:relical/{subscription}",
      "archive_repository": "sftp:u000000-sub1@storage.example.test:relical/_archive/{archive}",
      "sftp_args": "-p 23 -i /etc/relical/ssh/id_ed25519 -o IdentitiesOnly=yes -o UserKnownHostsFile=/etc/relical/ssh/known_hosts -o StrictHostKeyChecking=yes",
      "prune": "local"}' /etc/relical/config.json > /etc/relical/config-sftp.json
chmod 600 /etc/relical/config-sftp.json
RS="/work/relical -config /etc/relical/config-sftp.json"
# ssh_check <name> <relical args>: the command runs ssh at least once (and
# fails: there is no server), and every argument list it gave ssh starts
# with -F /dev/null and, read by ssh -G as root with the hostile file in
# place, uses the destination's key only and no proxy.
ssh_check() {
  local name=$1 f n=0; shift
  rm -f /tmp/sshargs/argv.*
  PATH=/opt/sshlog:$PATH $RS "$@" > /tmp/ssh-$name.json 2>&1 || true
  for f in /tmp/sshargs/argv.*; do
    [ -f "$f" ] || continue
    n=$((n + 1))
    mapfile -d '' -t argv < "$f"
    printf '%s: %s\n' "$name" "${argv[*]}"
    printf '%s\n' "${argv[@]}" | grep -qx -- '-F' || fail "$name: ssh ran without -F: ${argv[*]}"
    printf '%s\n' "${argv[@]}" | grep -A1 -x -- '-F' | sed -n 2p | grep -qx /dev/null || fail "$name: -F names another file: ${argv[*]}"
    ssh -G "${argv[@]}" > /tmp/ssh-g.txt || fail "$name: ssh -G refused ${argv[*]}"
    [ "$(grep '^identityfile ' /tmp/ssh-g.txt)" = 'identityfile /etc/relical/ssh/id_ed25519' ] \
      || { grep '^identityfile ' /tmp/ssh-g.txt; fail "$name: ssh would offer another key"; }
    if grep -E '^(proxycommand|proxyjump) ' /tmp/ssh-g.txt | grep -v ' none$'; then fail "$name: ssh would use a proxy"; fi
    grep -qx 'hostname storage.example.test' /tmp/ssh-g.txt && grep -qx 'port 23' /tmp/ssh-g.txt && grep -qx 'user u000000-sub1' /tmp/ssh-g.txt \
      || fail "$name: ssh would reach another server, port or user"
  done
  [ "$n" -gt 0 ] || { cat /tmp/ssh-$name.json; fail "$name ran no ssh"; }
}
ssh_check backup-repository snapshots --subscription $DOM
ssh_check backup backup --subscription $DOM --unit files
ssh_check archive-repository archive-rebuild --archive "$AID" --dry-run
ssh_check escrow escrow
grep -q 'sftp' /tmp/ssh-escrow.json || { cat /tmp/ssh-escrow.json; fail "escrow did not try its sftp batch"; }
rm -rf /root/.ssh /var/lib/relical-sftp /etc/relical/config-sftp.json

# ------------------ A10: a change of server_id between two runs
step "A10 server_id changed"
config e2e-renamed.example.test /etc/relical/config.json
put "$MA" "" 2 S a-after-rename
chown -R popuser:popuser "$MA"
arun run7
facts run7 1 1 1 0
jqt "/etc/relical/keys/archive/$AID.owner" '[.hosts[].server_id] == ["e2e.example.test", "e2e-renamed.example.test"]' \
  || { cat "/etc/relical/keys/archive/$AID.owner"; fail "the owner file's hosts"; }
NEWEST=$(arepo snapshots --json --no-cache | jq -r 'max_by(.time) | .hostname')
[ "$NEWEST" = e2e-renamed.example.test ] || fail "the newest snapshot was made by $NEWEST"
$R archive-status --archive "$AID" > /tmp/status-renamed.json
jqt /tmp/status-renamed.json '.alarms == [] and .messages == 109 and .contents == 33' || { cat /tmp/status-renamed.json; fail "archive-status after the server_id change"; }
arun run8
facts run8 0 0 0 0

# ---------------- A11: the key escrow equals the keys directory
step "A11 escrow"
$R escrow > /tmp/escrow.json || { cat /tmp/escrow.json; fail "escrow"; }
jqt /tmp/escrow.json '.[0].ok and (.[0].note | test("^/srv/repo/_escrow/e2e-renamed.example.test/.*verified"))' || { cat /tmp/escrow.json; fail "escrow result"; }
decrypt_check e2e-renamed.example.test
# escrow-decrypt refuses an --out that is not empty.
if /work/relical escrow-decrypt --identity /etc/relical/escrow/identity.txt --in "$(ls -t /srv/repo/_escrow/e2e-renamed.example.test/*.tar.age | head -n 1)" --out /tmp/escrow-out > /tmp/escrow-again.json 2>&1; then
  fail "escrow-decrypt wrote into a directory that is not empty"
fi

# No step of part A asked Dovecot to remove a message.
if grep '^expunge' /var/log/relical-doveadm.log; then fail "part A ran an expunge"; fi
echo "E2E ARCHIVE A PASS"

# ===================================================== Part B: removal
# Plan 9.3 part B (task C23): copy and delete with the minimum age of 365
# days after a grace period shortened to 1 hour, the present moved past it
# with RELICAL_TEST_ENV=1 RELICAL_TEST_NOW (the clock check of removal
# still reads the real clock). What Relical removed is read from Dovecot
# itself and compared, message by message, with what the rules say it
# must remove. Both wrappers below act only when a step arms them, and
# only on the relical process that called them: the doveadm one can stop
# an expunge until the step lets it go, or kill relical right before or
# after the expunge; the restic one can send relical SIGTERM or SIGKILL
# at a restic command.
step "B0 copy and delete"
install -d -m 700 /run/e2e
cat > /usr/local/bin/doveadm-logged <<'EOW'
#!/bin/bash
# Logs every call and its standard error. /run/e2e/doveadm, "<action>
# <word>", arms it for the first call naming <word>: pause (wait for
# /run/e2e/go, with the call in /run/e2e/paused), kill-before or
# kill-after (SIGKILL to the relical that called, before or after
# doveadm ran).
printf '%s\n' "$*" >> /var/log/relical-doveadm.log
act=""
if [ -f /run/e2e/doveadm ] && [ "$(cat /proc/$PPID/comm)" = relical ]; then
  read -r a w < /run/e2e/doveadm
  case " $* " in *" $w "*) act=$a; rm -f /run/e2e/doveadm ;; esac
fi
case $act in
  pause)
    printf '%s\n' "$@" > /run/e2e/paused.tmp && mv /run/e2e/paused.tmp /run/e2e/paused
    for _ in $(seq 1200); do [ -e /run/e2e/go ] && break; sleep 0.1; done ;;
  kill-before) kill -KILL "$PPID"; exit 137 ;;
esac
/usr/bin/doveadm "$@" 2> >(tee -a /var/log/relical-doveadm-stderr.log >&2)
rc=$?
[ "$act" = kill-after ] && kill -KILL "$PPID"
exit $rc
EOW
cat > /usr/local/bin/restic-e2e <<'EOW'
#!/bin/bash
# Logs every call. /run/e2e/restic, "<signal> <dir> <words>", arms it for
# the first call whose arguments hold <words>: that signal goes to the
# relical that called. With <dir> "-" it goes before restic starts, and
# restic then runs (TERM) or not (KILL). With a directory it goes once
# restic, already running, has written a new complete file there (a pack
# in the repository's data/); /run/e2e/restic-sent records that it went.
printf '%s\n' "$*" >> /var/log/relical-restic.log
if [ -f /run/e2e/restic ] && [ "$(cat /proc/$PPID/comm)" = relical ]; then
  read -r s d w < /run/e2e/restic
  case " $* " in
    *" $w "*)
      rm -f /run/e2e/restic
      rel=$PPID
      if [ "$d" = - ]; then
        kill -"$s" "$rel"
        [ "$s" = KILL ] && exit 137
      else
        # The watcher outlives this shell, which becomes restic below; it
        # stops when restic ends without having written a file.
        n0=$(find "$d" -type f ! -name '*-tmp-*' | wc -l) me=$$
        (
          for _ in $(seq 12000); do
            if [ "$(find "$d" -type f ! -name '*-tmp-*' | wc -l)" -gt "$n0" ]; then
              kill -"$s" "$rel" && echo "$s" > /run/e2e/restic-sent
              exit 0
            fi
            [ "$(cat /proc/$me/comm 2>/dev/null)" = restic ] || [ "$(cat /proc/$me/comm 2>/dev/null)" = restic-e2e ] || exit 0
            sleep 0.02
          done
        ) < /dev/null > /dev/null 2>&1 &
      fi ;;
  esac
fi
exec /work/restic "$@"
EOW
chmod 755 /usr/local/bin/doveadm-logged /usr/local/bin/restic-e2e
: > /var/log/relical-restic.log
: > /var/log/relical-doveadm-stderr.log
DLOG=$(wc -l < /var/log/relical-doveadm.log)

# setcfg <jq filter>: changes the configuration; setinv <jq filter> the
# inventory's archive settings.
setcfg() { jq "$1" /etc/relical/config.json > /tmp/cfg.json && cat /tmp/cfg.json > /etc/relical/config.json; }
setinv() { jq ".subscriptions[0].archive |= ($1)" /etc/relical/inventory.json > /tmp/inv.json && cat /tmp/inv.json > /etc/relical/inventory.json; }
setcfg '.restic_bin = "/usr/local/bin/restic-e2e" | .archive = {"removal_grace_hours": 1, "removal_cap_messages": 3, "removal_cap_percent": 1}'

# bob gets a mailbox again: old mail, a flagged message, and a content
# alice holds too.
put "$MB" ""      2   S  b2-inbox-1
put "$MB" ""      800 S  shared
put "$MB" ""      500 FS b2-flagged
put "$MB" .Sent   400 S  b2-sent-1
put "$MB" .Sent   600 S  a-traeger-1
put "$MB" .Work   700 S  b2-work-1
chown -R popuser:popuser "$MB"
chmod 700 $ROOT/$DOM/bob

# old <login> <folder dir> <age days> <flags> <id>: one message, as put,
# owned by the mail user.
old() {
  local md=$ROOT/$DOM/${1%@*}/Maildir
  put "$md" "$2" "$3" "$4" "$5"
  chown -R popuser:popuser "$md"
}
# mail <file>: every message of both mailboxes, one line each,
# "<login>\t<folder>\t<GUID>\t<flags>\t<received>\t<size>\t<subject>
# \t<folder GUID>\t<UID>", sorted (the subject is the message's id), as
# Dovecot answers now.
mail() {
  local u
  for u in $A $B; do
    doveadm -f tab fetch -u $u 'mailbox guid flags date.received.unixtime size.physical hdr.subject mailbox-guid uid' ALL | tail -n +2 | sed "s/^/$u\t/"
  done | LC_ALL=C sort > "$1"
}
keys() { cut -f1-3 "$1" | LC_ALL=C sort; }
# due <mail file> <cut-off>: the messages removal must take at that
# cut-off: received before it, not flagged, outside every folder
# Relical's restores made (their generated names; plan 5.3 R2).
due() {
  awk -F'\t' -v c="$2" '$5 < c && $4 !~ /Flagged/ \
    && $2 !~ /^INBOX\.Restored (archive (of [^ ]+ )?)?[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9] [0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f](\.|$)/ \
    {print $1 "\t" $2 "\t" $3}' "$1" | LC_ALL=C sort
}
# went <before> <after>: the messages of <before> that <after> lacks.
went() { LC_ALL=C comm -23 <(keys "$1") <(keys "$2"); }
# came <before> <after>: the messages of <after> that <before> lacks.
came() { LC_ALL=C comm -13 <(keys "$1") <(keys "$2"); }
# pick <mail file> <keys file>: the lines of <mail file> named by <keys>.
pick() { awk -F'\t' 'NR == FNR {k[$0]; next} ($1 "\t" $2 "\t" $3) in k' "$2" "$1"; }
# bytes <mail lines file>: the sum of their sizes.
bytes() { awk -F'\t' '{s += $6} END {print s + 0}' "$1"; }
# has <mail file> <subject> [folder]: a message with that subject (in
# that folder) is in the file.
has() { awk -F'\t' -v id="$2" -v f="${3:-}" '$7 == id && (f == "" || $2 == f) {n++} END {exit !n}' "$1"; }
# per <login> <keys file>: how many of them are the login's.
per() { awk -F'\t' -v u="$1" '$1 == u' "$2" | wc -l; }
# msize <login>: "<bytes> <messages>" summed from maildirsize; qget
# <login>: what doveadm quota answers, "<KiB, rounded up> <messages>".
msize() { awk 'NR > 1 {b += $1; n += $2} END {print b, n}' "$ROOT/$DOM/${1%@*}/Maildir/maildirsize"; }
qget() { doveadm -f tab quota get -u "$1" | awk -F'\t' '$2 == "STORAGE" {s = $3} $2 == "MESSAGE" {m = $3} END {print s, m}'; }
# The removed messages of every step, as mail lists them, for the final
# checks.
: > /tmp/removed-all.txt
# removed_add <mail before> <keys>: records those messages as removed.
removed_add() { pick "$1" "$2" >> /tmp/removed-all.txt; }

# brun <name> <arithmetic now or ""> <exit> [archive flags]: one run of
# the domain (default --domain), its output in /tmp/<name>.json; the exit
# status must be <exit>.
brun() {
  local name=$1 at=$2 want=$3 rc=0
  shift 3
  [ $# -gt 0 ] || set -- --domain $DOM
  if [ -n "$at" ]; then
    RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$at $R archive "$@" > /tmp/$name.json || rc=$?
  else
    $R archive "$@" > /tmp/$name.json || rc=$?
  fi
  [ "$rc" = "$want" ] || { cat /tmp/$name.json; fail "archive run $name exited $rc, not $want"; }
  jq -c '.[]? | select(.unit == "archive") | {ok, error, archive: (.archive | {added, confirmed, gone, removal, alarms, warnings})}' /tmp/$name.json 2>/dev/null || true
}
# removal <name> <jq filter>: run <name> succeeded with no alarm and no
# warning, and the filter holds for its removal.
removal() {
  jqt /tmp/$1.json "[.[] | select(.unit == \"archive\")] | length == 1 and (.[0] | .ok and .archive.alarms == [] and .archive.warnings == [] and (.archive.removal | $2))" \
    || { cat /tmp/$1.json; fail "$1: removal is not $2"; }
}
# expunges: how many expunges Relical asked Dovecot for since Part B began.
expunges() { tail -n +$((DLOG + 1)) /var/log/relical-doveadm.log | grep -c '^expunge ' || true; }

setinv '.mode = "copy-delete"'
[ "$(jq -r '.subscriptions[0].archive | "\(.mode) \(.age_days) \(.keep_flagged)"' /etc/relical/inventory.json)" = "copy-delete 365 true" ] \
  || fail "the inventory is not copy and delete, 365 days, keep flagged"

# --------------------------------- B1: the grace period, then its end
step "B1 grace period"
T0=$(date +%s)
mail /tmp/mail-b1.txt
due /tmp/mail-b1.txt $((T0 - 365 * DAY)) > /tmp/due-b1.txt
NDUE=$(wc -l < /tmp/due-b1.txt)
[ "$NDUE" -gt 0 ] && [ "$(per $B /tmp/due-b1.txt)" = 4 ] || { cat /tmp/due-b1.txt; fail "the test data gives no old mail for both mailboxes"; }
# The first run in copy and delete only counts: the grace (1 hour) starts
# with the change. bob's new mailbox is archived by this same run.
brun b1 "" 0
T0E=$(date +%s)
DUE=$(jq -r '.[0].archive.removal.due' /tmp/b1.json)
DUEU=$(date -d "$DUE" +%s)
[ "$DUEU" -ge $((T0 + 3600)) ] && [ "$DUEU" -le $((T0E + 3600)) ] || fail "the grace ends at $DUE, not an hour after the change"
removal b1 ".state == \"grace\" and .candidates == $NDUE and .removed == 0"
$R archive-status --domain $DOM > /tmp/status-b1.json
jqt /tmp/status-b1.json ".mode == \"copy-delete\" and .grace.due == \"$DUE\" and .grace.messages == $NDUE" || { cat /tmp/status-b1.json; fail "archive-status during the grace"; }
# Half an hour later the grace still runs, to the same end.
brun b1b $((T0 + 1800)) 0
removal b1b ".state == \"grace\" and .due == \"$DUE\" and .candidates == $NDUE"
[ "$(expunges)" = 0 ] || fail "removal ran during its grace period"
mail /tmp/mail-b1b.txt
[ -z "$(went /tmp/mail-b1.txt /tmp/mail-b1b.txt)" ] || fail "mail went during the grace period"

# Two hours after the change: the dry run counts what removal will take.
T1=$((T0 + 7200))
CUT=$((T1 - 365 * DAY))
RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$T1 $R archive --domain $DOM --dry-run > /tmp/b1-dry.json || { cat /tmp/b1-dry.json; fail "the removal dry run"; }
due /tmp/mail-b1b.txt $CUT > /tmp/due-b2.txt
jq -e --argjson c "$CUT" --argjson n "$(wc -l < /tmp/due-b2.txt)" --argjson a "$(per $A /tmp/due-b2.txt)" --argjson b "$(per $B /tmp/due-b2.txt)" \
  '.cutoff == $c and .total.remove_messages == $n
   and ([.mailboxes[] | select(.login == "alice@example.test") | .remove_messages, .capped_at] == [$a, 3])
   and ([.mailboxes[] | select(.login == "bob@example.test") | .remove_messages, .capped_at] == [$b, 3])' /tmp/b1-dry.json >/dev/null \
  || { cat /tmp/b1-dry.json; fail "the dry run does not count the old mail"; }

# ---------------------------------------- B2: the cap of one run
step "B2 the cap"
# At most max(3, 1% of the live messages) per mailbox, the oldest first.
doveadm quota recalc -u $A
doveadm quota recalc -u $B
QA0=$(msize $A) QB0=$(msize $B)
brun b2 $T1 0
mail /tmp/mail-b2.txt
went /tmp/mail-b1b.txt /tmp/mail-b2.txt > /tmp/went-b2.txt
[ -z "$(came /tmp/mail-b1b.txt /tmp/mail-b2.txt)" ] || fail "b2: messages appeared"
[ -z "$(LC_ALL=C comm -23 /tmp/went-b2.txt /tmp/due-b2.txt)" ] || { LC_ALL=C comm -23 /tmp/went-b2.txt /tmp/due-b2.txt; fail "b2 removed messages the rules keep"; }
[ "$(per $A /tmp/went-b2.txt)" = 3 ] && [ "$(per $B /tmp/went-b2.txt)" = 3 ] || { cat /tmp/went-b2.txt; fail "b2 did not remove 3 messages of each mailbox"; }
NA=$(per $A /tmp/due-b2.txt) NB=$(per $B /tmp/due-b2.txt)
removal b2 ".state == \"done\" and .candidates == $((NA + NB)) and .removed == 6 and .capped == $((NA + NB - 6)) and .removed_bytes == $(pick /tmp/mail-b1b.txt /tmp/went-b2.txt > /tmp/went-b2-lines.txt; bytes /tmp/went-b2-lines.txt)"
# The oldest went first: none left is older than one removed.
for u in $A $B; do
  newest_went=$(awk -F'\t' -v u=$u '$1 == u {print $5}' /tmp/went-b2-lines.txt | sort -n | tail -n 1)
  oldest_left=$(LC_ALL=C comm -23 /tmp/due-b2.txt /tmp/went-b2.txt | pick /tmp/mail-b1b.txt /dev/stdin | awk -F'\t' -v u=$u '$1 == u {print $5}' | sort -n | head -n 1)
  [ -z "$oldest_left" ] || [ "$newest_went" -le "$oldest_left" ] || fail "b2 removed a newer message of $u before an older one"
done
# Quota and maildirsize fell by exactly the removed messages' sizes.
for u in $A $B; do
  q0=$QA0; [ $u = $B ] && q0=$QB0
  awk -F'\t' -v u=$u '$1 == u' /tmp/went-b2-lines.txt > /tmp/went-u.txt
  [ "$(msize $u)" = "$(( ${q0% *} - $(bytes /tmp/went-u.txt) )) $(( ${q0#* } - 3 ))" ] \
    || fail "maildirsize of $u: $q0 before, $(msize $u) after removing $(bytes /tmp/went-u.txt) bytes in 3 messages"
  q=$(msize $u)
  [ "$(qget $u)" = "$(( (${q% *} + 1023) / 1024 )) ${q#* }" ] || fail "doveadm quota of $u ($(qget $u)) is not maildirsize ($q)"
done
removed_add /tmp/mail-b1b.txt /tmp/went-b2.txt

# ------------- B3: removal under an open IMAP session and a busy mailbox
step "B3 removal with an IMAP session, deliveries and flag changes"
setcfg 'del(.archive.removal_cap_messages)'
mail /tmp/mail-b3.txt
due /tmp/mail-b3.txt $CUT > /tmp/due-b3.txt
NRACE=$(wc -l < /tmp/due-b3.txt)
grep -q "^$A	INBOX	" /tmp/due-b3.txt || fail "no old mail left in alice's INBOX for the IMAP session to see go"
# An IMAP session holds alice's INBOX open across the run.
rm -f /tmp/imap.in && mkfifo /tmp/imap.in
doveadm exec imap -u $A < /tmp/imap.in > /tmp/imap.out 2> /tmp/imap.err &
IMAP=$!
exec 7> /tmp/imap.in
printf 'a SELECT INBOX\r\n' >&7
# A mail client delivers to alice and changes a flag all through the run.
touch /run/e2e/loop
(
  i=0
  while [ -e /run/e2e/loop ]; do
    i=$((i + 1))
    printf 'From: sender@example.test\nMessage-ID: <loop-%s@example.test>\nSubject: loop-%s\n\nbody of loop-%s\n' $i $i $i | doveadm save -u $A -m INBOX
    if [ $((i % 2)) = 1 ]; then op=add; else op=remove; fi
    doveadm flags $op -u $A '\Flagged' mailbox INBOX HEADER Message-ID a-inbox-1
    echo $i > /run/e2e/loop-count
    sleep 0.2
  done
) &
LOOP=$!
# Inside the removal window: the first expunge waits while a message it
# names is flagged and an old message that was never archived arrives in
# the folder that expunge is for, and Dovecot gives it a UID; then it goes
# on. Dovecot's own check at the expunge (NOT FLAGGED) must keep the
# flagged one; nothing may take the new one, and its new UID must not make
# Relical stop the mailbox.
echo "pause expunge" > /run/e2e/doveadm
(
  for _ in $(seq 1200); do [ -e /run/e2e/paused ] && break; sleep 0.1; done
  if [ -e /run/e2e/paused ]; then
    mapfile -t argv < /run/e2e/paused
    # expunge -u LOGIN -- mailbox-guid G ( ( uid U guid M ) ...
    login=${argv[2]} fg=${argv[5]} uid=${argv[9]} mg=${argv[11]}
    doveadm flags add -u "$login" '\Flagged' mailbox-guid "$fg" uid "$uid"
    # The held folder's name, and its Maildir++ directory: the one whose
    # dovecot-uidlist header carries the folder's GUID.
    fname=$(doveadm -f tab fetch -u "$login" 'mailbox' mailbox-guid "$fg" uid "$uid" | tail -n +2)
    md=$ROOT/$DOM/${login%@*}/Maildir fdir=-
    for d in "$md" "$md"/.?*; do
      if [ -f "$d/dovecot-uidlist" ] && head -n 1 "$d/dovecot-uidlist" | grep -q " G$fg\( \|$\)"; then
        fdir=${d#"$md"} && fdir=${fdir#/}
      fi
    done
    if [ -n "$fname" ] && [ "$fdir" != - ]; then
      old "$login" "$fdir" 600 S race-1
      # Dovecot sees it now, under a UID above the held one.
      ruid=$(doveadm -f tab fetch -u "$login" 'uid hdr.subject' mailbox-guid "$fg" ALL | awk -F'\t' '$2 == "race-1" {print $1}')
      printf '%s\t%s\t%s\t%s\t%s\n' "$login" "$mg" "$fname" "$uid" "$ruid" > /run/e2e/raced
    fi
  fi
  touch /run/e2e/go
) &
RACER=$!
brun b3 $T1 0
wait $RACER
rm -f /run/e2e/loop
wait $LOOP
[ -s /run/e2e/raced ] || fail "b3: no expunge reached the window the test acts in"
printf 'b NOOP\r\n' >&7
sleep 1
printf 'c LOGOUT\r\n' >&7
exec 7>&-
wait $IMAP || fail "the IMAP session failed"
mail /tmp/mail-b3-after.txt
went /tmp/mail-b3.txt /tmp/mail-b3-after.txt > /tmp/went-b3.txt
IFS=$'\t' read -r RLOGIN RGUID RFOLDER RUID RNEW < /run/e2e/raced
[ -n "$RNEW" ] && [ "$RNEW" -gt "$RUID" ] || fail "b3: the message delivered in the window has no UID above the held one ($RUID) in $RFOLDER"
RKEY=$(awk -F'\t' -v u="$RLOGIN" -v g="$RGUID" '$1 == u && $3 == g {print $1 "\t" $2 "\t" $3}' /tmp/mail-b3.txt)
[ -n "$RKEY" ] && grep -qxF "$RKEY" /tmp/due-b3.txt || fail "the message flagged in the window ($RLOGIN $RGUID) was not one removal should take"
# Exactly the old unflagged mail outside restore folders went, but the
# message flagged in the window.
grep -vxF "$RKEY" /tmp/due-b3.txt | diff - /tmp/went-b3.txt || fail "b3 did not remove exactly the old unflagged mail outside restore folders"
removal b3 ".state == \"done\" and .candidates == $NRACE and .removed == $((NRACE - 1)) and .capped == 0"
grep -F "$RKEY" /tmp/mail-b3-after.txt | cut -f4 | grep -q Flagged || fail "the message flagged in the window is not there, flagged"
# What came: the loop's deliveries and the never archived old message, in
# the folder whose expunge was held, all still there.
NLOOP=$(cat /run/e2e/loop-count)
came /tmp/mail-b3.txt /tmp/mail-b3-after.txt | pick /tmp/mail-b3-after.txt /dev/stdin | cut -f1,2,7 | LC_ALL=C sort > /tmp/came-b3.txt
{ for i in $(seq "$NLOOP"); do printf '%s\tINBOX\tloop-%s\n' $A $i; done; printf '%s\t%s\trace-1\n' "$RLOGIN" "$RFOLDER"; } | LC_ALL=C sort \
  | diff - /tmp/came-b3.txt || fail "b3: what arrived during the run is not all there"
[ "$NLOOP" -ge 2 ] || fail "the delivery loop ran $NLOOP times"
has /tmp/mail-b3-after.txt race-1 "$RFOLDER" || fail "the message delivered in the held folder $RFOLDER is not there"
# The restore folders keep their old mail; the user's folder named
# "Restored furniture invoices" is an ordinary folder.
has /tmp/mail-b3-after.txt a-restored-old "INBOX.Restored 2026-01-01 deadbeef" || fail "the generated-name restore folder lost its message"
if grep -q "	INBOX.Restored furniture invoices	" /tmp/mail-b3-after.txt; then fail "the user's folder 'Restored furniture invoices' kept old mail"; fi
grep "^$A	INBOX.Restored archive " /tmp/mail-b3.txt | keys /dev/stdin > /tmp/restored-folders-b3.txt
[ -s /tmp/restored-folders-b3.txt ] || fail "alice has no restore folders from part A"
[ -z "$(LC_ALL=C comm -12 /tmp/restored-folders-b3.txt /tmp/went-b3.txt)" ] || fail "removal took mail from a restore folder"
# Flagged old mail stays.
for id in a-inbox-flagged a-my-flagged b2-flagged; do
  awk -F'\t' -v id=$id '$7 == id && $2 !~ /Restored archive/ && $4 ~ /Flagged/' /tmp/mail-b3-after.txt | grep -q . || fail "flagged $id is gone"
done
# The IMAP session saw each INBOX message go, with no error.
NINBOX=$(grep -c "^$A	INBOX	" /tmp/went-b3.txt || true)
[ "$(grep -c '^\* [0-9]* EXPUNGE' /tmp/imap.out)" = "$NINBOX" ] || { cat /tmp/imap.out; fail "the IMAP session did not see $NINBOX expunges"; }
grep -q '^b OK' /tmp/imap.out && grep -q '^c OK' /tmp/imap.out || { cat /tmp/imap.out; fail "the IMAP session got an error"; }
if grep -E '^[abc] (NO|BAD)' /tmp/imap.out || grep -i 'error' /tmp/imap.err; then fail "the IMAP session reported an error"; fi
removed_add /tmp/mail-b3.txt /tmp/went-b3.txt

# removed_total: what archive-status counts as removed, all mailboxes.
removed_total() { $R archive-status --archive "$AID" | jq '[.mailboxes[].removed] | add'; }
# msg_sha <id>: the SHA-256 of the message put writes for <id>.
msg_sha() { printf 'From: sender@example.test\nMessage-ID: <%s@example.test>\nSubject: %s\n\nbody of %s\n' "$1" "$1" "$1" | sha256sum | cut -c1-64; }
# interrupted <name> <mail before>: the interrupted run <name> removed
# nothing and asked Dovecot for no expunge.
interrupted() {
  mail /tmp/mail-$1-stopped.txt
  [ -z "$(went "$2" /tmp/mail-$1-stopped.txt)" ] || fail "$1: the interrupted run removed mail"
  [ "$(expunges)" = "$XN" ] || fail "$1: the interrupted run ran an expunge"
}
# finished <name> <mail before> <ids>: run <name> completed removal, and
# removed exactly what the rules take, which is the messages <ids> (one
# word, space-separated).
finished() {
  mail /tmp/mail-$1-after.txt
  due "$2" $CUT > /tmp/due-$1.txt
  went "$2" /tmp/mail-$1-after.txt > /tmp/went-$1.txt
  diff /tmp/due-$1.txt /tmp/went-$1.txt || fail "$1 did not remove exactly the old unflagged mail outside restore folders"
  pick "$2" /tmp/went-$1.txt | cut -f7 | LC_ALL=C sort | diff <(tr ' ' '\n' <<<"$3" | LC_ALL=C sort) - || fail "$1 did not remove $3"
  removal "$1" ".state == \"done\" and .removed == $(wc -l < /tmp/went-$1.txt)"
  removed_add "$2" /tmp/went-$1.txt
}

# -------------------------------------- B4: SIGTERM during the upload
step "B4 SIGTERM during the upload"
REPO=/srv/repo/_archive/$AID
# huge <login> <folder dir> <age days> <id>: a message of 48 MB of random
# text, more than one restic pack (16 MiB), so restic writes packs to the
# repository well before it saves the snapshot.
huge() {
  local md=$ROOT/$DOM/${1%@*}/Maildir
  local d=$md${2:+/$2}
  SEQ=$((SEQ + 1))
  local f="$d/cur/$((NOW - $3 * DAY)).M${SEQ}P1.e2e:2,S"
  { printf 'From: sender@example.test\nMessage-ID: <%s@example.test>\nSubject: %s\n\n' "$4" "$4"; head -c 37748736 /dev/urandom | base64 -w 76; } > "$f"
  touch -d "@$((NOW - $3 * DAY))" "$f"
  chown -R popuser:popuser "$md"
}
# packs: the complete files in the archive repository's data/.
packs() { find "$REPO/data" -type f ! -name '*-tmp-*' | wc -l; }
old $A .Work 500 S b4-1
old $A .Work 500 S b4-2
old $B ""    500 S b4-3
huge $A .Work 500 b4-huge
mail /tmp/mail-b4.txt
XN=$(expunges)
P0=$(packs)
snaps content > /tmp/snaps-b4.txt
# relical gets SIGTERM once the restic uploading the contents has written
# a pack, and stops it.
rm -f /run/e2e/restic-sent
echo "TERM $REPO/data kind:content" > /run/e2e/restic
brun b4 $T1 4
[ ! -e /run/e2e/restic ] || fail "b4: no upload started"
[ -e /run/e2e/restic-sent ] || fail "b4: restic wrote no pack before it ended, so the SIGTERM did not come during the upload"
jqt /tmp/b4.json '[.[] | select(.unit == "archive")][0].archive.warnings | any(test("restic backup of batch [0-9]+: restic backup: cancelled"))' || { cat /tmp/b4.json; fail "b4: the run does not say the upload was cancelled"; }
interrupted b4 /tmp/mail-b4.txt
# The upload stopped after it wrote packs and before it saved a snapshot.
[ "$(packs)" -gt "$P0" ] || fail "b4: the interrupted upload left no pack"
snaps content | diff /tmp/snaps-b4.txt - || fail "b4: the interrupted upload saved a content snapshot"
echo "b4: $(( $(packs) - P0 )) packs written without a snapshot, $(find "$REPO/locks" -type f | wc -l) locks left"
# The next run completes. It also takes the old message that arrived
# inside B3's removal window, now that it is archived.
brun b4b $T1 0
finished b4b /tmp/mail-b4.txt "b4-1 b4-2 b4-3 b4-huge race-1"

# --------------------------------- B5: SIGKILL during the confirmation
step "B5 SIGKILL during the confirmation"
old $A .Sent 500 S b5-1
old $A ""    500 S b5-2
old $B .Sent 500 S b5-3
mail /tmp/mail-b5.txt
XN=$(expunges)
echo "KILL - dump --archive tar" > /run/e2e/restic
brun b5 $T1 137
[ ! -e /run/e2e/restic ] || fail "b5: no confirmation started"
interrupted b5 /tmp/mail-b5.txt
$R archive-status --archive "$AID" > /tmp/status-b5.json
jqt /tmp/status-b5.json '.pending_batches == 1' || { cat /tmp/status-b5.json; fail "b5: the killed run left no pending batch"; }
brun b5b $T1 0
finished b5b /tmp/mail-b5.txt "b5-1 b5-2 b5-3"
# Nothing was lost: every content in the repository hashes to its name,
# and the three removed messages are there.
contents_check
for id in b5-1 b5-2 b5-3; do grep -qx "$(msg_sha $id)" /tmp/repo-shas.txt || fail "$id is not in the repository"; done

# ---------------------------------- B6: SIGKILL during the removal
step "B6 SIGKILL right before and right after an expunge"
# Killed after the journal and before the expunge: nothing went.
old $A .Work.Projects 500 S b6-1
old $A .Work.Projects 500 S b6-2
mail /tmp/mail-b6.txt
XN=$(expunges)
RT=$(removed_total)
echo "kill-before expunge" > /run/e2e/doveadm
brun b6 $T1 137
[ ! -e /run/e2e/doveadm ] || fail "b6: no expunge started"
XN=$((XN + 1))
interrupted b6 /tmp/mail-b6.txt
brun b6b $T1 0
finished b6b /tmp/mail-b6.txt "b6-1 b6-2"
[ "$(removed_total)" = $((RT + 2)) ] || fail "b6b: removed counts $(removed_total), not $((RT + 2))"
# Killed after the expunge, before the removal was recorded: the messages
# went; the next run records them, once, and removes nothing else.
old $B "" 500 S b6-3
old $B "" 500 S b6-4
mail /tmp/mail-b6c.txt
RT=$(removed_total)
echo "kill-after expunge" > /run/e2e/doveadm
brun b6c $T1 137
[ ! -e /run/e2e/doveadm ] || fail "b6c: no expunge started"
mail /tmp/mail-b6c-killed.txt
went /tmp/mail-b6c.txt /tmp/mail-b6c-killed.txt | pick /tmp/mail-b6c.txt /dev/stdin | cut -f7 | LC_ALL=C sort | diff <(printf '%s\n' b6-3 b6-4) - \
  || fail "b6c: the expunge before the kill did not remove b6-3 and b6-4"
[ "$(removed_total)" = "$RT" ] || fail "b6c: the killed run recorded its removal"
brun b6d $T1 0
removal b6d '.state == "done" and .removed == 0'
mail /tmp/mail-b6d.txt
[ -z "$(went /tmp/mail-b6c-killed.txt /tmp/mail-b6d.txt)" ] || fail "b6d removed more"
[ "$(removed_total)" = $((RT + 2)) ] || fail "b6d: removed counts $(removed_total), not $((RT + 2))"
went /tmp/mail-b6c.txt /tmp/mail-b6c-killed.txt > /tmp/went-b6c.txt
removed_add /tmp/mail-b6c.txt /tmp/went-b6c.txt

# ------------------------------------- B7: clean-up, dry run then run
step "B7 clean-up"
# Mail of 330 days, younger than the minimum age: scheduled removal keeps
# it; a clean-up of mail received before 300 days ago takes it.
old $A ""    330 S  c-1
old $A .Work 330 S  c-2
old $A ""    330 FS c-flagged
old $B .Sent 330 S  c-3
brun b7 $T1 0
removal b7 '.state == "done" and .removed == 0'
# One more arrives before the dry run (it is archived first by the
# clean-up), and one after it (no plan names it).
old $A .Sent 330 S c-4
BEFORE=$((T1 - 300 * DAY))
mail /tmp/mail-b7.txt
XN=$(expunges)
due /tmp/mail-b7.txt $BEFORE > /tmp/due-b7.txt
pick /tmp/mail-b7.txt /tmp/due-b7.txt | cut -f7 | LC_ALL=C sort | diff <(printf '%s\n' c-1 c-2 c-3 c-4) - || fail "b7: the old mail is not c-1 to c-4"
RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$T1 $R archive-cleanup --domain $DOM --before $BEFORE --dry-run > /tmp/b7-dry.json || { cat /tmp/b7-dry.json; fail "the clean-up dry run"; }
jq -c . /tmp/b7-dry.json
# kept <login>: the login's flagged mail received before BEFORE outside
# restore folders.
kept() {
  awk -F'\t' -v u="$1" -v c=$BEFORE '$1 == u && $5 < c && $4 ~ /Flagged/ && $2 !~ /^INBOX\.Restored (archive|[0-9])/' /tmp/mail-b7.txt | wc -l
}
jq -e --argjson ka "$(kept $A)" --argjson kb "$(kept $B)" --argjson b $BEFORE '
  .before == $b and .warnings == [] and .total.remove_messages == 3
  and ([.mailboxes[] | select(.login == "alice@example.test") | .remove_messages, .archive_first_messages, .kept_flagged] == [2, 1, $ka])
  and ([.mailboxes[] | select(.login == "bob@example.test") | .remove_messages, .archive_first_messages, .kept_flagged] == [1, 0, $kb])' /tmp/b7-dry.json >/dev/null \
  || fail "the clean-up dry run does not count c-1 to c-4 (c-4 archived first) and the flagged mail"
PLAN=$(jq -r .plan /tmp/b7-dry.json)
[ "$(expunges)" = "$XN" ] || fail "the clean-up dry run ran an expunge"
mail /tmp/mail-b7-dry.txt
[ -z "$(went /tmp/mail-b7.txt /tmp/mail-b7-dry.txt)" ] || fail "the clean-up dry run removed mail"
old $A "" 330 S c-late
mail /tmp/mail-b7-late.txt
# Another domain's name, and a wrong plan, are refused before anything
# is done.
if RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$T1 $R archive-cleanup --domain $DOM --plan "$PLAN" --confirm other.example.test > /tmp/b7-refused.json; then
  fail "a clean-up confirmed with another name ran"
fi
jqt /tmp/b7-refused.json '.error | test("nothing was done")' || { cat /tmp/b7-refused.json; fail "the refused clean-up's error"; }
RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$T1 $R archive-cleanup --domain $DOM --plan "$PLAN" --confirm $DOM > /tmp/b7-run.json || { cat /tmp/b7-run.json; fail "the clean-up"; }
jq -c '.[0] | {ok, note, removal: .archive.removal}' /tmp/b7-run.json
jqt /tmp/b7-run.json "length == 1 and (.[0] | .ok and .action == \"cleanup\" and .archive.alarms == []
  and .archive.removal.state == \"done\" and .archive.removal.plan == \"$PLAN\" and .archive.removal.planned == 4 and .archive.removal.removed == 4
  and .archive.removal.mailboxes == [{\"login\": \"alice@example.test\", \"planned\": 3, \"removed\": 3, \"skipped\": 0},
                                     {\"login\": \"bob@example.test\", \"planned\": 1, \"removed\": 1, \"skipped\": 0}])" \
  || { cat /tmp/b7-run.json; fail "the clean-up did not remove what its dry run planned"; }
mail /tmp/mail-b7-after.txt
went /tmp/mail-b7-late.txt /tmp/mail-b7-after.txt > /tmp/went-b7.txt
diff /tmp/due-b7.txt /tmp/went-b7.txt || fail "the clean-up did not remove exactly c-1 to c-4"
has /tmp/mail-b7-after.txt c-late || fail "the clean-up removed mail that arrived after its dry run"
has /tmp/mail-b7-after.txt c-flagged || fail "the clean-up removed flagged mail"
removed_add /tmp/mail-b7-late.txt /tmp/went-b7.txt
# The same plan run again finds what it named gone and removes nothing.
RELICAL_TEST_ENV=1 RELICAL_TEST_NOW=$T1 $R archive-cleanup --domain $DOM --plan "$PLAN" --confirm $DOM > /tmp/b7-again.json || { cat /tmp/b7-again.json; fail "the plan run again"; }
jqt /tmp/b7-again.json '.[0] | .ok and .archive.removal.removed == 0 and ([.archive.removal.mailboxes[].reason | test("deleted, moved or changed since the dry run")] | all)' \
  || { cat /tmp/b7-again.json; fail "the plan run again"; }
mail /tmp/mail-b7-again.txt
[ -z "$(went /tmp/mail-b7-after.txt /tmp/mail-b7-again.txt)" ] || fail "the plan used again removed mail"

# ------------------------------------ B8: the destination rolled back
step "B8 the destination rolled back"
rm -rf /srv/repo-aside && cp -a "$REPO" /srv/repo-aside
old $A .Work 450 S r-1
old $B ""    450 S r-2
mail /tmp/mail-b8a.txt
brun b8a $T1 0
finished b8a /tmp/mail-b8a.txt "r-1 r-2"
old $A .Sent 450 S r-3
old $A ""    450 S r-4
mail /tmp/mail-b8b.txt
brun b8b $T1 0
finished b8b /tmp/mail-b8b.txt "r-3 r-4"
cat /tmp/went-b8a.txt /tmp/went-b8b.txt | LC_ALL=C sort > /tmp/lost-b8.txt
# The destination goes back to the copy taken before those two runs: the
# copies of r-1 to r-4 are gone with it, and so are the mailboxes' ones.
rm -rf "$REPO" && cp -a /srv/repo-aside "$REPO"
old $A "" 450 S r-5
mail /tmp/mail-b8c.txt
brun b8c $T1 1
ALARM=$(jq -r '.[0].archive.alarms | if length == 1 then .[0] else "" end' /tmp/b8c.json)
[[ $ALARM =~ ^al[0-9a-f]{12}$ ]] || { cat /tmp/b8c.json; fail "the rollback raised no single alarm"; }
$R archive-status --archive "$AID" > /tmp/status-b8.json
jq -e --arg a "$ALARM" '.alarms | length == 1 and .[0].id == $a and .[0].kind == "repository-rollback"
  and (.[0].detail | test("4 messages that Relical removed may no longer exist anywhere"))' /tmp/status-b8.json >/dev/null \
  || { cat /tmp/status-b8.json; fail "archive-status does not show the rollback alarm for the 4 removed messages"; }
# The alarm's list names exactly the four removed messages.
LIST=$(jq -r '.alarms[0].detail' /tmp/status-b8.json | sed -n 's/.*(listed in \(.*\))$/\1/p')
[ -f "$LIST" ] || fail "the rollback alarm names no list ($LIST)"
jq -r '"\(.mailbox)@example.test\t\(.folder)\t\(.message_guid)"' "$LIST" | LC_ALL=C sort | diff /tmp/lost-b8.txt - \
  || fail "the rollback alarm's list is not the four removed messages"
# Nothing is removed until the alarm is acknowledged.
mail /tmp/mail-b8c-after.txt
[ -z "$(went /tmp/mail-b8c.txt /tmp/mail-b8c-after.txt)" ] || fail "the run that found the rollback removed mail"
brun b8d $T1 0
removal b8d '.state == "skipped" and (.reason | test("not acknowledged"))'
mail /tmp/mail-b8d.txt
[ -z "$(went /tmp/mail-b8c.txt /tmp/mail-b8d.txt)" ] || fail "removal ran with the rollback alarm open"
$R archive-ack --archive "$AID" --alarm "$ALARM" --actor admin > /tmp/b8-ack.json || { cat /tmp/b8-ack.json; fail "archive-ack"; }
brun b8e $T1 0
finished b8e /tmp/mail-b8d.txt "r-5"
pick /tmp/mail-b8a.txt /tmp/went-b8a.txt > /tmp/lost-lines.txt
pick /tmp/mail-b8b.txt /tmp/went-b8b.txt >> /tmp/lost-lines.txt

# ----------------- B9: each removal recorded once, and nothing lost
step "B9 each removal recorded once; everything removed can be restored"
# How the repository records each removal: a removal line, or, for the
# expunge whose run was killed before it recorded it (B6), a gone line
# with the reason "removed" written by the run that resolved its journal.
# Each removed message is recorded once, and nothing else is, but the
# messages whose records went with the rollback.
: > /tmp/removal-records.txt
for s in $(snaps); do
  arepo dump "$s" /var/qmail/mailnames/.relical-archive/$AID/stage/manifest.jsonl 2>/dev/null \
    | jq -r 'select(.t == "removal" or (.t == "gone" and (.why == "removed" or .why == "cleanup"))) | "\(.fguid)\t\(.uid)"' >> /tmp/removal-records.txt || true
done
[ -z "$(LC_ALL=C sort /tmp/removal-records.txt | uniq -d)" ] || { LC_ALL=C sort /tmp/removal-records.txt | uniq -d; fail "a removal is recorded twice in the repository"; }
cut -f8,9 /tmp/removed-all.txt | LC_ALL=C sort > /tmp/removed-ids.txt
cut -f8,9 /tmp/lost-lines.txt | LC_ALL=C sort > /tmp/lost-ids.txt
LC_ALL=C comm -23 /tmp/removed-ids.txt /tmp/lost-ids.txt | diff - <(LC_ALL=C sort /tmp/removal-records.txt) \
  || fail "the repository's removal records are not the removed messages"
[ "$(removed_total)" = "$(wc -l < /tmp/removed-all.txt)" ] || fail "archive-status counts $(removed_total) removed, the test $(wc -l < /tmp/removed-all.txt)"
# Every message Relical removed comes back from a restore of everything,
# but the four whose copies went with the rollback.
N=0
for row in $($R archive-status --archive "$AID" | jq -r '.mailboxes[] | select(.removed > 0) | "\(.mbx):\(.logins[0])"'); do
  N=$((N + 1))
  mbx=${row%%:*} login=${row#*:}
  mail /tmp/mail-b9-before.txt
  $R archive-restore --archive "$AID" --from "$mbx" --into "$login" --request "$(date -u +%Y%m%d%H%M%S)-b9000000000000000000000$N" > /tmp/b9-restore-$N.json || true
  jq -c '{messages, not_restored: (.not_restored | length), error}' /tmp/b9-restore-$N.json
  mail /tmp/mail-b9-after.txt
  came /tmp/mail-b9-before.txt /tmp/mail-b9-after.txt | pick /tmp/mail-b9-after.txt /dev/stdin | cut -f7 | LC_ALL=C sort -u > /tmp/b9-restored.txt
  awk -F'\t' -v u="$login" '$1 == u {print $7}' /tmp/removed-all.txt | LC_ALL=C sort -u > /tmp/b9-removed.txt
  awk -F'\t' -v u="$login" '$1 == u {print $7}' /tmp/lost-lines.txt | LC_ALL=C sort -u > /tmp/b9-lost.txt
  LC_ALL=C comm -23 /tmp/b9-removed.txt /tmp/b9-lost.txt > /tmp/b9-want.txt
  [ -s /tmp/b9-want.txt ] || fail "no removed message of $login to restore"
  LC_ALL=C comm -23 /tmp/b9-want.txt /tmp/b9-restored.txt > /tmp/b9-missing.txt
  [ ! -s /tmp/b9-missing.txt ] || { cat /tmp/b9-missing.txt; fail "removed messages of $login are not restored"; }
  [ -z "$(LC_ALL=C comm -12 /tmp/b9-lost.txt /tmp/b9-restored.txt)" ] || fail "a message whose copy the rollback took came back"
  # The restore names those, and only those, as not restored.
  jq -e --argjson n "$(wc -l < /tmp/b9-lost.txt)" '(.not_restored | length) == $n and (.not_restored | all(.reason | test("not in the repository")))
    and (if $n == 0 then (has("error") | not) else (.error | test("not restored")) end)' /tmp/b9-restore-$N.json >/dev/null \
    || { cat /tmp/b9-restore-$N.json; fail "the restore of $login does not name the messages the rollback took"; }
  jq -r '.not_restored[].sha' /tmp/b9-restore-$N.json | LC_ALL=C sort | diff <(while read -r id; do msg_sha "$id"; done < /tmp/b9-lost.txt | LC_ALL=C sort) - \
    || fail "the restore of $login names other contents as not restored than the rollback took"
done
[ "$N" -ge 2 ] || fail "the restores covered $N mailboxes"
# No doveadm command of part B printed an error, and neither did the
# Dovecot daemon (its log_path) in either part.
if grep 'Error:' /var/log/relical-doveadm-stderr.log; then fail "doveadm printed errors"; fi
[ -f /var/log/dovecot.log ] || fail "Dovecot wrote no log to its log_path"
if grep -E 'Error:|Fatal:|Panic:' /var/log/dovecot.log; then fail "the Dovecot daemon logged errors"; fi
echo "E2E ARCHIVE B PASS"
