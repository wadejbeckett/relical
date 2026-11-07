#!/usr/bin/env bash
#
# End to end of email archiving, part A (plan 9.3, task C18: no removal),
# on Dovecot 2.3 in a Debian 12 container. archive-dovecot.sh runs it
# with /work/relical and /work/restic. Steps A1 to A11 below: copy mode,
# the repository's contents read straight from restic, the live mail
# untouched, a run that uploads nothing, a flag change and a move, a lost
# dovecot-uidlist, every restore mode with a refused repeat, the 0.2.x
# mail restore of non-ASCII folders, a deleted state directory and
# archive-rebuild, backups and forget leaving the archive alone, the ssh
# argument lists against a hostile /root/.ssh/config, a change of
# server_id, and the key escrow. It ends with "E2E ARCHIVE A PASS".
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
