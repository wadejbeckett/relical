#!/usr/bin/env bash
#
# Pins the exact doveadm forms the archive pipeline uses (plan task I2),
# against the Dovecot that runs this script: 2.3 in the e2e container
# (core/tests/e2e/inside.sh runs it) and 2.4 in the Docker Plesk container
# (panels/plesk/tests/docker/dovecot-forms.sh copies it in and runs it).
#
# Usage: dovecot-forms.sh <login>
#
# <login> must be a mailbox of its own with an empty INBOX and none of the
# folders the script makes (INBOX.Forms*, Restored items, R&D), in Plesk's
# layout (namespace prefix "INBOX.", separator "."), with a storage quota
# of FORMS_QUOTA_KIB KiB (default 10240). The script
# writes messages into it, expunges, creates folders and imports; it is
# meant for a throwaway mailbox only.
#
# Each check prints "ok   <what>" or "FAIL <what>"; each observed value
# that the contract records prints "obs  <key>: <value>". Every check runs
# even after a failure; the exit status is 0 only when none failed.
#
set -uo pipefail

U=${1:?usage: dovecot-forms.sh <login>}
QUOTA_KIB=${FORMS_QUOTA_KIB:-10240}
PASSES=0
FAILS=0
ok() { PASSES=$((PASSES + 1)); printf 'ok   %s\n' "$*"; }
bad() { FAILS=$((FAILS + 1)); printf 'FAIL %s\n' "$*"; }
check() { local what=$1; shift; if "$@"; then ok "$what"; else bad "$what"; fi; }
obs() { printf 'obs  %s: %s\n' "$1" "$2"; }
die() { printf 'FAIL %s\n' "$*"; exit 2; }

# run <name> <doveadm args...>: runs doveadm, keeps stdout, stderr and the
# exit code in OUT_<name>, ERR_<name> and RC_<name>.
run() {
    local name=$1; shift
    local o e rc
    o=$(mktemp); e=$(mktemp)
    doveadm "$@" >"$o" 2>"$e"; rc=$?
    printf -v "OUT_$name" '%s' "$(cat "$o")"
    printf -v "ERR_$name" '%s' "$(cat "$e")"
    printf -v "RC_$name" '%s' "$rc"
    rm -f "$o" "$e"
}
rc() { local v="RC_$1"; printf '%s' "${!v}"; }
out() { local v="OUT_$1"; printf '%s' "${!v}"; }
err() { local v="ERR_$1"; printf '%s' "${!v}"; }
# clean <name>: exit 0 and no "Error:" line, the success rule for a call
# that changes mail (plan 5, rules for doveadm).
clean() { [ "$(rc "$1")" = 0 ] && ! err "$1" | grep -q 'Error:'; }

VERSION=$(dovecot --version | awk '{print $1}')
case $VERSION in
    2.3.*) V=23 ;;
    2.4.*) V=24 ;;
    *) die "Dovecot $VERSION is neither 2.3 nor 2.4" ;;
esac
obs version "$VERSION"

NOW=$(date +%s)
OLD=$((NOW - 30 * 86400))
YOUNG=$((NOW - 3600))
CUT=$((NOW - 86400))
SEQ=0
PAD=$(printf '%056d' 0)

MD=$(doveadm mailbox path -u "$U" -- INBOX) || die "doveadm mailbox path INBOX failed for $U"
[ -d "$MD/cur" ] || die "$MD/cur is not a directory"
OWNER=$(stat -c %u:%g "$MD")
# Plesk makes Spam, Drafts, Sent and Trash for a new mailbox; they may
# stay. The folders this script makes must not exist yet.
FOLDERS=$(doveadm mailbox list -u "$U")
if echo "$FOLDERS" | grep -qE '^INBOX\.(Forms|Restored items|R&D)'; then
    die "$U already has folders this script makes: $(echo "$FOLDERS" | tr '\n' ' ')"
fi

# status1 <field> <folder>: one status field of one folder, by the header
# (Dovecot prints its own column order, with a mailbox column).
status1() {
    doveadm -f tab mailbox status -u "$U" "$1" -- "$2" |
        awk -F'\t' -v f="$1" 'NR==1 {for (i = 1; i <= NF; i++) c[$i] = i; next} {print $c[f]}'
}
# guidof <folder>: the folder's mailbox GUID.
guidof() { status1 guid "$1"; }
[ "$(status1 messages INBOX)" = 0 ] || die "$U's INBOX is not empty"
# put <dir> <received unix> <flags>: writes one message file straight into
# <dir>/cur with that received date (a Maildir's received date is the
# file's mtime) and leaves its GUID in PUT (Dovecot takes a Maildir
# message's GUID from its base file name). It sets a variable rather than
# printing, so the file counter survives: names must never repeat.
put() {
    SEQ=$((SEQ + 1))
    local base="$2.M${SEQ}P$$.forms"
    local f="$1/cur/$base:2,$3"
    # About 2 KiB each, so a quota in KiB shows what an expunge freed.
    { printf 'From: forms@example.test\r\nSubject: forms %s\r\n\r\n' "$SEQ"
      for _ in $(seq 32); do printf 'body %s %s\r\n' "$SEQ" "$PAD"; done; } > "$f"
    touch -d "@$2" "$f"
    chown "$OWNER" "$f"
    PUT=$base
}
# listing <folder guid>: "uid guid flags received" rows (tab separated;
# flags hold spaces), the columns found by the header.
listing() {
    doveadm -f tab fetch -u "$U" 'uid guid flags date.received.unixtime' -- mailbox-guid "$1" all |
        awk -F'\t' -v OFS='\t' 'NR==1 {for (i = 1; i <= NF; i++) c[$i] = i; next}
            {print $c["uid"], $c["guid"], $c["flags"], $c["date.received.unixtime"]}'
}
# guids <folder guid>: the GUIDs present, sorted.
guids() { listing "$1" | awk -F'\t' '{print $2}' | LC_ALL=C sort; }
# uidof <folder guid> <message guid>
uidof() { listing "$1" | awk -F'\t' -v g="$2" '$2 == g {print $1}'; }
sorted() { printf '%s\n' "$@" | LC_ALL=C sort; }
storage() { doveadm -f tab quota get -u "$U" | awk -F'\t' 'NR==1 {for (i = 1; i <= NF; i++) c[$i] = i; next} $c["Type"] == "STORAGE" {print $c["Value"]}'; }

# ---------------------------------------------------------------------------
# 1. The guarded expunge in INBOX: four pairs, of which only the first
#    (old, unflagged, right GUID) may go.
# The twin folder holds a copy of message A under the same file name, so
# the same GUID and the same UID 1: only the mailbox-guid key keeps the
# query out of it.
TWIN=INBOX.FormsTwin
doveadm mailbox create -u "$U" -- "$TWIN" || die "cannot create $TWIN"
TWIN_DIR=$(doveadm mailbox path -u "$U" -- "$TWIN")
put "$MD" "$OLD" S; GA=$PUT
cp -p "$MD/cur/$GA:2,S" "$TWIN_DIR/cur/$GA:2,S"
G=$(guidof INBOX)
GT=$(guidof "$TWIN")
UA=$(uidof "$G" "$GA")
check "message A is uid 1 in INBOX and in $TWIN (same GUID, same UID)" \
    test "$UA" = 1 -a "$(uidof "$GT" "$GA")" = 1
put "$MD" "$OLD" FS; GB=$PUT
put "$MD" "$OLD" S; GC=$PUT
put "$MD" "$YOUNG" S; GD=$PUT
put "$MD" "$OLD" S; GE=$PUT
put "$MD" "$OLD" S; GF=$PUT
UB=$(uidof "$G" "$GB"); UC=$(uidof "$G" "$GC"); UD=$(uidof "$G" "$GD")
UE=$(uidof "$G" "$GE"); UF=$(uidof "$G" "$GF")
check "INBOX holds six messages with distinct uids" \
    test "$(sorted "$UA" "$UB" "$UC" "$UD" "$UE" "$UF" | uniq | wc -l)" = 6
check "B is flagged, the others are not" \
    test "$(listing "$G" | awk -F'\t' '$3 ~ /Flagged/ {print $2}')" = "$GB"
check "the received dates are the files' mtimes" \
    test "$(listing "$G" | awk -F'\t' -v g="$GD" '$2 == g {print $4}')" = "$YOUNG" -a \
        "$(listing "$G" | awk -F'\t' -v g="$GA" '$2 == g {print $4}')" = "$OLD"
WRONG="$OLD.M999P$$.forms-wrong"
PAIRS4=('(' '(' uid "$UA" guid "$GA" ')' OR '(' uid "$UB" guid "$GB" ')' OR '(' uid "$UC" guid "$WRONG" ')' OR '(' uid "$UD" guid "$GD" ')' ')')

# search, the same terms in another order, before anything is removed.
run s4 search -u "$U" -- NOT FLAGGED before "$CUT" "${PAIRS4[@]}" mailbox-guid "$G"
obs "search (terms reordered) output" "$(out s4 | tr '\n' ';')"
check "search exits 0 with no Error: line" clean s4
check "search with the terms in another order matches only A in INBOX" \
    test "$(out s4)" = "$G $UA"

BEFORE=$(guids "$G")
run e4 expunge -u "$U" -- mailbox-guid "$G" "${PAIRS4[@]}" NOT FLAGGED before "$CUT"
obs "four-pair expunge exit" "$(rc e4)"
obs "four-pair expunge stderr" "$(err e4 | tr '\n' ';')"
check "four-pair expunge exits 0 with no Error: line" clean e4
check "four-pair expunge removed exactly A (B flagged, C wrong GUID, D too young, E and F not asked for stay)" \
    test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE" "$GF")"
check "A's twin with the same GUID and UID in $TWIN stays" test "$(guids "$GT")" = "$GA"
check "the file of A is gone from INBOX's cur/" test ! -e "$MD/cur/$GA:2,S"
obs "INBOX before four-pair expunge" "$(echo "$BEFORE" | wc -l) messages"

# Re-expunging the pair already gone matches nothing.
run e4again expunge -u "$U" -- mailbox-guid "$G" '(' '(' uid "$UA" guid "$GA" ')' ')' NOT FLAGGED before "$CUT"
obs "re-expunge of a gone pair exit" "$(rc e4again)"
check "re-expunging a gone pair exits 0 and removes nothing" \
    eval 'clean e4again && test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE" "$GF")" && test "$(guids "$GT")" = "$GA"'

# 2. One pair in one pair of parentheses.
run s1 search -u "$U" -- mailbox-guid "$G" '(' '(' uid "$UF" guid "$GF" ')' ')' NOT FLAGGED before "$CUT"
check "search with one pair matches only F" test "$(out s1)" = "$G $UF"
run e1 expunge -u "$U" -- mailbox-guid "$G" '(' '(' uid "$UF" guid "$GF" ')' ')' NOT FLAGGED before "$CUT"
obs "one-pair expunge exit" "$(rc e1)"
check "one-pair expunge exits 0 with no Error: line" clean e1
check "one-pair expunge removed exactly F" test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE")"

# The guards alone: a flagged message or a young one named with its right
# GUID is not removed.
run eguard expunge -u "$U" -- mailbox-guid "$G" '(' '(' uid "$UB" guid "$GB" ')' OR '(' uid "$UD" guid "$GD" ')' ')' NOT FLAGGED before "$CUT"
check "expunge naming only the flagged B and the young D removes nothing" \
    eval 'clean eguard && test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE")"'
# A pair whose uid is right and whose GUID is another message's.
run ecross expunge -u "$U" -- mailbox-guid "$G" '(' '(' uid "$UE" guid "$GC" ')' ')' NOT FLAGGED before "$CUT"
check "expunge of a pair with E's uid and C's GUID removes nothing" \
    eval 'clean ecross && test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE")"'

# 3. A wrong folder GUID: nothing removed anywhere.
WRONGFOLDER=$(od -An -tx1 -N16 /dev/urandom | tr -d ' \n')
run ewf expunge -u "$U" -- mailbox-guid "$WRONGFOLDER" '(' '(' uid "$UE" guid "$GE" ')' ')' NOT FLAGGED before "$CUT"
obs "wrong folder GUID expunge exit" "$(rc ewf)"
obs "wrong folder GUID expunge stderr" "$(err ewf | tr '\n' ';')"
check "expunge with a wrong folder GUID exits 0" test "$(rc ewf)" = 0
check "expunge with a wrong folder GUID removes nothing" \
    test "$(guids "$G")" = "$(sorted "$GB" "$GC" "$GD" "$GE")" -a "$(guids "$GT")" = "$GA"
run swf search -u "$U" -- mailbox-guid "$WRONGFOLDER" '(' '(' uid "$UE" guid "$GE" ')' ')'
check "search with a wrong folder GUID matches nothing" test -z "$(out swf)"

# 4. One batch of 500 pairs. Pair 250 carries a wrong GUID and pair 499
#    names a flagged message; two more messages are not in the batch.
BATCH=INBOX.FormsBatch
doveadm mailbox create -u "$U" -- "$BATCH" || die "cannot create $BATCH"
BD=$(doveadm mailbox path -u "$U" -- "$BATCH")
declare -a BG
for i in $(seq 1 500); do
    if [ "$i" = 499 ]; then put "$BD" "$OLD" FS; BG[i]=$PUT; else put "$BD" "$OLD" S; BG[i]=$PUT; fi
done
put "$BD" "$OLD" S; O1=$PUT
put "$BD" "$OLD" S; O2=$PUT
GBATCH=$(guidof "$BATCH")
declare -A BU
while IFS=$'\t' read -r uid guid _; do BU[$guid]=$uid; done < <(listing "$GBATCH")
check "the batch folder holds 502 messages" test "${#BU[@]}" = 502
Q=(mailbox-guid "$GBATCH" '(')
for i in $(seq 1 500); do
    g=${BG[i]}
    [ "$i" = 250 ] && g="$OLD.M250P$$.forms-wrong"
    [ "$i" -gt 1 ] && Q+=(OR)
    Q+=('(' uid "${BU[${BG[i]}]}" guid "$g" ')')
done
Q+=(')' NOT FLAGGED before "$CUT")
ARGV_BYTES=0
for a in expunge -u "$U" -- "${Q[@]}"; do ARGV_BYTES=$((ARGV_BYTES + ${#a} + 1)); done
obs "500-pair batch argv" "${#Q[@]} arguments after --, $ARGV_BYTES bytes"
# Messages written straight into the Maildir are not in maildirsize yet.
doveadm quota recalc -u "$U" || bad "quota recalc failed"
STORAGE_BEFORE=$(storage)
run sb search -u "$U" -- "${Q[@]}"
obs "500-pair search" "exit $(rc sb), $(out sb | grep -c .) lines, stderr $(err sb | head -c 300 | tr '\n' ';')"
WANT_SB=$(for i in $(seq 1 500); do [ "$i" = 250 ] || [ "$i" = 499 ] || echo "$GBATCH ${BU[${BG[i]}]}"; done | LC_ALL=C sort)
check "search with the 500-pair batch matches exactly the 498 removable messages" \
    test "$(out sb | LC_ALL=C sort)" = "$WANT_SB"
SECONDS=0
run eb expunge -u "$U" -- "${Q[@]}"
obs "500-pair expunge" "exit $(rc eb), $SECONDS s"
check "500-pair expunge exits 0 with no Error: line" clean eb
check "500-pair expunge left exactly the wrong-GUID pair, the flagged pair and the two outside the batch" \
    test "$(guids "$GBATCH")" = "$(sorted "${BG[250]}" "${BG[499]}" "$O1" "$O2")"
STORAGE_AFTER=$(storage)
obs "quota STORAGE before and after the 500-pair expunge (KiB)" "$STORAGE_BEFORE -> $STORAGE_AFTER"
check "the expunge lowered the quota's STORAGE value" test "$STORAGE_AFTER" -lt "$STORAGE_BEFORE"

# 5. mailbox_list_utf8.
run cfg config -h mailbox_list_utf8
obs "doveadm config -h mailbox_list_utf8" "'$(out cfg)' (exit $(rc cfg))"
if [ $V = 24 ]; then
    check "2.4: mailbox_list_utf8 is yes" test "$(out cfg)" = yes
else
    check "2.3: mailbox_list_utf8 is empty" test -z "$(out cfg)" -a "$(rc cfg)" = 0
fi

# 6. Folder names: refused and accepted.
dirs() { (cd "$MD" && find . -mindepth 1 -maxdepth 1 -type d | LC_ALL=C sort); }
for name in 'INBOX.a/b' 'INBOX.a..b' 'INBOX.~x' $'INBOX.x\001y' $'INBOX.x\ty'; do
    shown=$(printf '%q' "$name")
    before=$(dirs)
    run mk mailbox create -u "$U" -- "$name"
    obs "mailbox create $shown" "exit $(rc mk), $(err mk | tr '\n' ';')"
    check "mailbox create $shown is refused (exit not 0, no directory made)" \
        test "$(rc mk)" != 0 -a "$(dirs)" = "$before"
    doveadm mailbox list -u "$U" | grep -qxF -- "$name" && bad "$shown is listed after its refusal"
done
for name in 'INBOX.Restored items' 'INBOX.R&D'; do
    run mk mailbox create -u "$U" -- "$name"
    obs "mailbox create '$name'" "exit $(rc mk)"
    check "mailbox create '$name' is accepted and listed by that name" \
        eval 'clean mk && doveadm mailbox list -u "$U" | grep -qxF -- "$name"'
done
obs "Maildir directories after the name checks" "$(dirs | tr '\n' ' ')"
if [ $V = 24 ]; then
    check "2.4: R&D is stored as .R&D" test -d "$MD/.R&D"
else
    check "2.3: R&D is stored as .R&-D" test -d "$MD/.R&-D"
fi
doveadm mailbox delete -s -u "$U" -- 'INBOX.Restored items' 'INBOX.R&D' || bad "cannot delete the name-check folders"

# 7. Import of a stage in the store's encoding.
STAGE=$(mktemp -d /tmp/relical-forms-stage.XXXXXX)
SM=$STAGE/Maildir
if [ $V = 24 ]; then
    TRAEGER='.Träger'; RD='.R&D'
else
    TRAEGER='.Tr&AOQ-ger'; RD='.R&-D'
fi
for d in "" "/$TRAEGER" "/$RD" "/.Plain Folder"; do mkdir -p "$SM$d/cur" "$SM$d/new" "$SM$d/tmp"; done
put "$SM" "$OLD" S
put "$SM/$TRAEGER" "$OLD" S; put "$SM/$TRAEGER" "$OLD" FS
put "$SM/$RD" "$OLD" S
put "$SM/.Plain Folder" "$OLD" S
chown -R "$OWNER" "$STAGE"
# The stage's own INBOX (its cur/) arrives as <target>.INBOX, as the
# 0.2.x restores already show.
want() { local t=$1; printf '%s\t%s\n' "$t.INBOX" 1 "$t.Plain Folder" 1 "$t.R&D" 1 "$t.Träger" 2 | LC_ALL=C sort; }
got() { doveadm -f tab mailbox status -u "$U" messages -- "$1" "$1.*" | awk -F'\t' 'NR==1 {for (i = 1; i <= NF; i++) c[$i] = i; next} {print $c["mailbox"] "\t" $c["messages"]}' | LC_ALL=C sort; }
T=INBOX.FormsImport
if [ $V = 24 ]; then
    run imp import -s -u "$U" -p mailbox_list_utf8=yes -- "maildir:$SM" "$T" all
    obs "2.4 import with -p of a UTF-8 stage" "exit $(rc imp); $(got "$T" | tr '\t\n' '=;')"
    check "2.4: import with -p mailbox_list_utf8=yes of a UTF-8 stage brings every folder by name and count" \
        eval 'clean imp && test "$(got "$T")" = "$(want "$T")"'
    run impnop import -s -u "$U" -- "maildir:$SM" "$T-noP" all
    obs "2.4 import without -p of a UTF-8 stage" "exit $(rc impnop); $(got "$T-noP" | tr '\t\n' '=;') stderr $(err impnop | head -c 300 | tr '\n' ';')"
    # Without -p Dovecot 2.4 reads the stage's directory names as modified
    # UTF-7: .Träger is not valid modified UTF-7 and neither is .R&D (a
    # bare "&"), so both are left out, and the import still exits 0.
    check "2.4: the same import without -p exits 0 and brings only INBOX and Plain Folder (Träger and R&D left out)" \
        eval 'test "$(rc impnop)" = 0 && test "$(got "$T-noP")" = "$(printf "%s\t1\n" "$T-noP.INBOX" "$T-noP.Plain Folder" | LC_ALL=C sort)"'
else
    run imp import -s -u "$U" -- "maildir:$SM" "$T" all
    obs "2.3 import without -p of a modified UTF-7 stage" "exit $(rc imp); $(got "$T" | tr '\t\n' '=;')"
    check "2.3: import without -p of a modified UTF-7 stage (R&-D) brings every folder by name and count" \
        eval 'clean imp && test "$(got "$T")" = "$(want "$T")"'
    run impp import -s -u "$U" -p mailbox_list_utf8=yes -- "maildir:$SM" "$T-P" all
    obs "2.3 import with -p" "exit $(rc impp), $(err impp | tr '\n' ';')"
    check "2.3: import with -p mailbox_list_utf8=yes is refused and imports nothing" \
        eval 'test "$(rc impp)" != 0 && ! doveadm mailbox list -u "$U" | grep -q "^$T-P"'
fi
rm -rf "$STAGE"

# 8. quota get: columns and the STORAGE row.
run q -f tab quota get -u "$U"
obs "quota get -f tab" "exit $(rc q); $(out q | tr '\t\n' '|;')"
check "quota get exits 0 with no Error: line" clean q
check "quota get's header names Quota name, Type, Value, Limit and %" \
    test "$(out q | head -n 1)" = "$(printf 'Quota name\tType\tValue\tLimit\t%%')"
check "quota get's STORAGE row has the mailbox's limit of $QUOTA_KIB KiB and a value above 0" \
    eval 'out q | awk -F"\t" -v l="$QUOTA_KIB" "\$2 == \"STORAGE\" && \$4 == l && \$3 ~ /^[0-9]+\$/ && \$3 > 0 {f = 1} END {exit !f}"'

# 9. A copy keeps the message's GUID, and fetch's storageid names the
#    message's file (task C18): the archive copy finds a message's file by
#    its storage id, since Dovecot 2.3 gives a copied, moved or imported
#    message a new file name and keeps its GUID in the uidlist.
COPYF=INBOX.FormsCopy
doveadm mailbox create -u "$U" -- "$COPYF" || die "cannot create $COPYF"
COPY_DIR=$(doveadm mailbox path -u "$U" -- "$COPYF")
put "$MD" "$OLD" S; GK=$PUT
run cp copy -u "$U" "$COPYF" mailbox-guid "$(guidof INBOX)" guid "$GK"
check "copy of one message by its GUID exits 0 with no Error: line" clean cp
# gsid <folder>: "guid<TAB>storageid" of each message, by the header.
gsid() {
    doveadm -f tab fetch -u "$U" 'uid guid storageid' -- mailbox-guid "$(guidof "$1")" all |
        awk -F'\t' -v OFS='\t' 'NR==1 {for (i = 1; i <= NF; i++) c[$i] = i; next} {print $c["guid"], $c["storageid"]}'
}
CROW=$(gsid "$COPYF")
obs "copy: guid, storageid" "$(printf '%s' "$CROW" | tr '\t' ' ')"
CSID=${CROW#*$'\t'}
check "the copy keeps the message's GUID" test "${CROW%%$'\t'*}" = "$GK"
check "storageid names exactly one file of the copy's folder" \
    eval 'test -n "$CSID" && test "$( { ls -1 "$COPY_DIR/cur"; ls -1 "$COPY_DIR/new"; } | grep -cxF -e "$CSID" -e "$CSID:2,S")" = 1'
check "storageid of a delivered message is its file name" \
    eval 'gsid INBOX | awk -F"\t" -v g="$GK" "\$1 == g && \$2 == g {f = 1} END {exit !f}"'

printf '\n'
if [ "$FAILS" = 0 ]; then
    printf 'DOVECOT FORMS PASS on %s (%d checks)\n' "$VERSION" "$PASSES"
else
    printf 'DOVECOT FORMS FAIL on %s (%d of %d checks failed)\n' "$VERSION" "$FAILS" "$((PASSES + FAILS))"
    exit 1
fi
