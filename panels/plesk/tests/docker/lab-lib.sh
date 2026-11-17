# shellcheck shell=bash
#
# Helpers of the v2 Docker Plesk lab (v2-lab.sh), taken from run.sh: the
# boot of the plesk/plesk and atmoz/sftp containers, the test data, the
# install, the HTTP sessions made with `plesk login`, the panel.log checks
# and the control interface call. run.sh keeps its own copies and stays
# the 0.3.0 regression; this file is sourced only by the v2 scripts.
#
# Sourced, not run. The caller sets ROOT (the checkout) and WORK (a
# private temporary folder) and calls lab_names <prefix> before booting.
# Every container and network is named <prefix>-<part> and carries the
# label relical.lab=<prefix>, which is what v2-lab-down.sh removes by.
# No port is published: the panel is reached at the container's address
# on its own network.

# The administrator's password, set with the test data (the control
# interface needs it).
ADMIN_PASS='Adm1n-Pass-x7'
# The root entry point as the panel user runs it (Plesk's mod_wrapper link).
RR=/opt/psa/admin/bin/modules/relical/relical-root
# The core as root runs it, with the server's configuration.
R='/usr/local/lib/relical/relical -config /etc/relical/config.json'
# The image every lab container is made from; its digest goes into the
# slice ledger (lab_image_digest).
LAB_IMAGE=plesk/plesk:latest
LAB_SFTP_IMAGE=atmoz/sftp:alpine
# The test SFTP user (atmoz/sftp's user spec, name:password:uid:gid:dirs):
# u000000-sub1, uid 1001, with the folders relical, relical2 and relical3
# in its home, each its own to write to. The home itself belongs to root
# (the image's chroot), so the user cannot make a folder there; a second
# and a third destination on one server take relical2 and relical3.
LAB_SFTP_USER='u000000-sub1::1001:1001:relical,relical2,relical3'
# A lab's name: relical-v2- and then lower-case letters, digits and dashes.
LAB_NAME_RE='^relical-v2-[a-z0-9][a-z0-9-]*$'

# lab_name_ok <lab>: fails unless <lab> can be a lab's name. A name
# ending in -reg is refused: the lab <x>-reg's own set would carry the
# names of the lab <x>'s regression set (<x>-reg-plesk, ...).
lab_name_ok() {
    [[ $1 =~ $LAB_NAME_RE ]] || fail "lab name '$1' is not relical-v2-<lower-case letters, digits, dashes>"
    case $1 in *-reg) fail "lab name '$1' ends in -reg, which names the regression set of the lab '${1%-reg}'" ;; esac
}

# lab_names <prefix> [<lab>]: the names of one container set, <prefix>-net,
# <prefix>-plesk and <prefix>-sftp, labelled relical.lab=<lab> (default
# <prefix>; a set of a lab is named <lab>-<something>). Sets LAB (the
# label), NET, P (Plesk) and SFTP, and forgets the objects of an earlier
# set (lab_remove removes only what this set made).
lab_names() {
    local lab=${2:-$1}
    lab_name_ok "$lab"
    case $1 in "$lab" | "$lab"-*) ;; *) fail "the set '$1' is not named after its lab '$lab'" ;; esac
    LAB=$lab NET=$1-net P=$1-plesk SFTP=$1-sftp
    LAB_MADE_C= LAB_MADE_N=
}

# ---------------------------------------------------------------------------
# Steps, their times, and the results.

LAB_T0=$(date +%s)
STEP_T0=
STEP_NAME=
# say <title>: starts a step. The time of the step before it is printed
# and kept in $WORK/times.txt (seconds<TAB>step).
say() {
    lab_step_end
    STEP_NAME=$*
    STEP_T0=$(date +%s)
    printf '\n== %s\n' "$*"
}
lab_step_end() {
    [ -n "$STEP_NAME" ] || return 0
    local s=$(($(date +%s) - STEP_T0))
    printf 'time %4ds  %s\n' "$s" "$STEP_NAME"
    printf '%s\t%s\n' "$s" "$STEP_NAME" >> "$WORK/times.txt"
    STEP_NAME=
}
# lab_times: every step's time and the whole run's.
lab_times() {
    lab_step_end
    printf '\nStep times:\n'
    [ -f "$WORK/times.txt" ] && awk -F'\t' '{printf "  %5ds  %s\n", $1, $2}' "$WORK/times.txt"
    printf '  %5ds  the whole run\n' "$(($(date +%s) - LAB_T0))"
}
ok() {
    if [ -s "$WORK/panel-err.txt" ]; then cat "$WORK/panel-err.txt" >&2; fail "a Relical screen added an ERR line to panel.log"; fi
    screen_flush
    printf 'ok   %s\n' "$*"
}
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
# px runs a bash snippet as root in the Plesk container.
px() { docker exec "$P" bash -c "$1"; }
asPanel() { docker exec "$P" su -s /bin/sh psaadm -c "$RR $*"; }
newId() { printf '%s-%s' "$(date -u +%Y%m%d%H%M%S)" "$(openssl rand -hex 12)"; }
# enc <text>: a value as the screens send it through mod_wrapper, which
# refuses arguments that are not printable ASCII (RootArgs::encode).
enc() { printf -- '-b64:%s' "$(printf '%s' "$1" | base64 -w0 | tr '+/' '-_' | tr -d '=')"; }
# jt <file> <jq filter>: the filter holds for the JSON file.
jt() { jq -e "$2" "$1" >/dev/null 2>&1; }

# pkg_stamp <zip> <version|release>: the stamp from the package's meta.xml.
pkg_stamp() {
    unzip -p "$1" meta.xml | sed -n "s#.*<$2>\([^<]*\)</$2>.*#\1#p" | head -n 1
}
# api_stamp <zip>: the version and release the package's control
# interface reports (ApiOps::EXTENSION_VERSION in the package's code).
api_stamp() {
    unzip -p "$1" plib/library/Relical/ApiOps.php | sed -n "s/.*EXTENSION_VERSION = '\([^']*\)'.*/\1/p" | head -n 1
}
# zipdir <out>: zips the current folder into <out>, never reading options
# from the environment (zip takes them from ZIP and ZIPOPT).
zipdir() { env -u ZIP -u ZIPOPT zip -rqX "$1" .; }
# lab_image_digest: the repository digest of the image the lab runs on.
lab_image_digest() { docker image inspect -f '{{index .RepoDigests 0}}' "$LAB_IMAGE"; }

# ---------------------------------------------------------------------------
# panel.log

plog_lines() { px 'if [ -f /var/log/plesk/panel.log ]; then wc -l < /var/log/plesk/panel.log; else echo 0; fi'; }
# plog_same <lines before> <what>: <what> added no line to panel.log.
plog_same() {
    local n
    n=$(plog_lines)
    [ "$n" = "$1" ] || fail "$2 added $((n - $1)) lines to panel.log: $(px "tail -n +$(($1 + 1)) /var/log/plesk/panel.log")"
}
# plog_screen <lines before> <what> [<page>]: records how many lines <what>
# (a Relical screen or form, opened by get, post or postForm) added to
# panel.log in $WORK/screens.txt, and any ERR line among them in
# $WORK/panel-err.txt; the next ok() fails on it (get runs in a command
# substitution, where fail would end only that subshell). An ERR line is
# allowed only when its message is shown, word for word (or HTML-escaped),
# on the page the request got, or is the extension's refusal of a request
# the test expects to be refused (REFUSAL=1).
plog_screen() {
    local n line msg esc
    n=$(plog_lines)
    printf '%s\t%s\n' "$((n - $1))" "$2" >> "$WORK/screens.txt"
    [ "$n" -gt "$1" ] || return 0
    px "tail -n +$(($1 + 1)) /var/log/plesk/panel.log" | grep ' ERR ' | while IFS= read -r line; do
        if [[ $line =~ \ ERR\ \[panel(\.ui)?\]\ (.*)$ ]]; then
            msg=${BASH_REMATCH[2]}
            if [ "${REFUSAL:-0}" = 1 ]; then
                case $msg in 'pm_Exception: Permission denied' | 'Permission denied' | 'Permission denied.') continue ;; esac
            fi
            esc=$(printf '%s' "$msg" | sed 's/&/\&amp;/g; s/</\&lt;/g; s/>/\&gt;/g; s/"/\&quot;/g; s/'"'"'/\&#039;/g')
            if [ -n "${3:-}" ] && [ -f "$3" ] && { grep -qF -- "$msg" "$3" || grep -qF -- "$esc" "$3"; }; then continue; fi
        fi
        printf '%s: %s\n' "$2" "$line"
    done >> "$WORK/panel-err.txt"
}

# ---------------------------------------------------------------------------
# The screens as a browser would run them.
#
# curl reads a page as it arrives and runs none of its scripts, so a page
# can pass every grep and still be broken in a browser (TEST-PLAN.md, "v2
# slice 1: the fix pass"). Every Relical screen that get opens with a 200
# is also checked on its HTML as fetched, inside the extension's own
# content (what Plesk hands the page in <template id="gen-id-...">, which
# its script moves into #main):
#   (a) no element id occurs twice. Plesk gives every pm_Form_Simple the
#       same ids (btn-send, btn-cancel, the forgery token), and each form's
#       script dresses the first element with the id btn-send: with two
#       forms on a page one button reads the other's title and the other is
#       an empty stub. The one exception is the as-built 0.3.0 settings
#       page (index/settings, and index/index of the 0.3.0 package itself,
#       which is the same page), which has carried two Plesk forms since
#       0.3.0 and is replaced in slice 7.
#   (b) on jobs/add, index/destination-add, index/destination and
#       jobs/edit, no script that looks up markup stands before the end of
#       the page's form unless it waits for DOMContentLoaded (a script that
#       runs before the form exists finds nothing and moves nothing); the
#       page's own script box (SCREEN_BOX) stands after the form, so the
#       check is never empty. Plesk's own scripts (Jsw.*) are not ours.
#   (c) jobs/edit has exactly one Plesk form (one element with the id
#       btn-send) and a control with the visible text "Run now" in its own
#       markup (not a title a script sets), not carrying btn-send, in a
#       form that posts to jobs/run.
# A passed check is kept in $WORK/screen-ok.txt and printed by the next
# ok(); a failed one is kept in $WORK/screen-err.txt and fails the next
# ok() with the page and the reason (get runs in a command substitution,
# where fail would end only that subshell).

# The pages whose own script sets rows of the form, with the id of the
# element that holds the script's data (S1-F1's markers).
declare -A SCREEN_BOX=(
    [jobs/add]=relical-job
    [jobs/edit]=relical-job-saved
    [index/destination-add]=relical-dest
    [index/destination]=relical-dest
)
# The as-built 0.3.0 settings page, the one page allowed doubled ids.
SCREEN_AS_BUILT=index/settings

# The checks on one page's HTML: perl -e "$SCREEN_PL" <check> <file> [<box>]
# prints one line per fault (nothing when the page passes), or the fault
# "no extension content" and exits 2 when the page carries no template.
# A page with no form and no script box exits 3 under "order".
# shellcheck disable=SC2016
SCREEN_PL='
use strict;
use warnings;
my ($check, $file, $box) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
my ($c) = $html =~ m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s;
if (!defined $c) { print "no extension content (no <template id=\"gen-id-...\">)\n"; exit 2; }
(my $markup = $c) =~ s{<(script|style)\b[^>]*>.*?</\1\s*>}{}gis;
sub ids { my ($s) = @_; my %n; $n{$2}++ while $s =~ /<[a-zA-Z][^>]*?\sid=(["\x27])(.*?)\1/g; return %n; }
if ($check eq "ids") {
    my %n = ids($markup);
    print "the id \"$_\" occurs $n{$_} times\n" for sort grep { $n{$_} > 1 } keys %n;
} elsif ($check eq "order") {
    my $end = rindex($c, "</form>");
    my $at = index($c, "id=\"$box\"");
    if ($end < 0) {
        if ($at >= 0) { print "the page script box #$box stands on a page with no form\n"; exit 0; }
        exit 3;
    }
    if ($at < 0) { print "the page script box #$box is not on the page\n"; }
    elsif ($at < $end) { print "the page script box #$box stands before the end of the form\n"; }
    while ($c =~ m{<script\b[^>]*>(.*?)</script\s*>}gis) {
        my ($body, $start) = ($1, $-[0]);
        next if $body =~ /\bJsw\./;
        next unless $body =~ /querySelector|getElementById|getElementsBy|\$\(/;
        next if $start > $end || $body =~ /DOMContentLoaded/;
        (my $head = $body) =~ s/\s+/ /g;
        $head =~ s/^ //;
        print "a script that looks up markup runs before the form exists: " . substr($head, 0, 70) . "\n";
    }
} elsif ($check eq "runnow") {
    my %n = ids($markup);
    my $forms = $n{"btn-send"} // 0;
    print "$forms Plesk forms (elements with the id btn-send), not one\n" if $forms != 1;
    my $found = 0;
    while ($markup =~ m{(<form\b[^>]*>)(.*?)</form\s*>}gis) {
        my ($open, $body) = ($1, $2);
        next unless $open =~ /\saction=["\x27][^"\x27]*\/jobs\/run["\x27]/i && $open =~ /\smethod=["\x27]post["\x27]/i;
        while ($body =~ m{<button\b([^>]*)>\s*Run now\s*</button>|<input\b([^>]*\svalue=["\x27]Run now["\x27][^>]*)>}gi) {
            my $attrs = defined $1 ? $1 : $2;
            next if defined $2 && $attrs !~ /\stype=["\x27]submit["\x27]/i;
            if ($attrs =~ /\sid=["\x27]btn-send["\x27]/) { print "Run now carries the id btn-send of a Plesk form\n"; next; }
            $found = 1;
        }
    }
    print "no control with the visible text \"Run now\" in its own markup in a form that posts to jobs/run\n" unless $found;
} else {
    die "unknown check $check\n";
}
'

# screen_route <path>: the controller/action of a Relical page's path
# (/modules/relical/index.php/jobs/edit?id=j1 is jobs/edit; the module's
# own address is index/index).
screen_route() {
    local p=${1%%\?*}
    p=${p#/modules/relical}
    p=${p#/index.php}
    p=${p#/}
    p=${p%/}
    [ -n "$p" ] || p=index/index
    case $p in */*) ;; *) p=$p/index ;; esac
    printf '%s' "$p"
}

# screen_note <ok|err> <route> <path> <text>: keeps one result of a check.
screen_note() {
    if [ "$1" = ok ]; then
        printf 'ok   screen %s: %s\n' "$2" "$4" >> "$WORK/screen-ok.txt"
    else
        printf 'screen %s (GET %s): %s\n' "$2" "$3" "$4" >> "$WORK/screen-err.txt"
    fi
}

# screen_check <path> <page file>: the checks (a), (b) and (c) above on a
# page get fetched with a 200. With SCREEN_030=1 the page is the 0.3.0
# package's own first page, the as-built settings page at index/index.
screen_check() {
    local path=$1 file=$2 route out code line
    route=$(screen_route "$path")
    printf '%s\n' "$route" >> "$WORK/screens-checked.txt"
    out=$(perl -e "$SCREEN_PL" ids "$file") || {
        screen_note err "$route" "$path" "$out"
        return 0
    }
    if [ "$route" = "$SCREEN_AS_BUILT" ] || [ "${SCREEN_030:-0}" = 1 ]; then
        screen_note ok "$route" "$path" "doubled ids allowed: the as-built 0.3.0 settings page, two Plesk forms since 0.3.0, replaced in slice 7"
    elif [ -n "$out" ]; then
        while IFS= read -r line; do screen_note err "$route" "$path" "(a) $line"; done <<<"$out"
    else
        screen_note ok "$route" "$path" "no element id twice in the extension's content"
    fi
    if [ -n "${SCREEN_BOX[$route]:-}" ]; then
        code=0
        out=$(perl -e "$SCREEN_PL" order "$file" "${SCREEN_BOX[$route]}") || code=$?
        if [ "$code" = 3 ]; then
            screen_note ok "$route" "$path" "no form and no page script on the page"
        elif [ "$code" != 0 ] || [ -n "$out" ]; then
            while IFS= read -r line; do screen_note err "$route" "$path" "(b) $line"; done <<<"${out:-the order check stopped with $code}"
        else
            screen_note ok "$route" "$path" "every page script that looks up markup stands after the form"
        fi
    fi
    if [ "$route" = jobs/edit ]; then
        out=$(perl -e "$SCREEN_PL" runnow "$file") || out=${out:-the Run now check stopped}
        if [ -n "$out" ]; then
            while IFS= read -r line; do screen_note err "$route" "$path" "(c) $line"; done <<<"$out"
        else
            screen_note ok "$route" "$path" "one Plesk form; Run now is a control of its own, its text in its markup, posting to jobs/run"
        fi
    fi
}

# screen_flush: fails on a failed screen check, else prints the passed
# ones (ok() calls it before its own line).
screen_flush() {
    if [ -s "$WORK/screen-err.txt" ]; then
        cat "$WORK/screen-err.txt" >&2
        fail "a Relical screen failed a check of its HTML (doubled ids, a script before its form, or Run now)"
    fi
    if [ -s "$WORK/screen-ok.txt" ]; then
        cat "$WORK/screen-ok.txt"
        : > "$WORK/screen-ok.txt"
    fi
}

# screen_require <route>...: fails unless each route's page was checked
# (screen_check, from get) at least once in this run, so a run whose get
# stopped checking pages, or that never opened a form page, cannot pass
# with fewer checks than it names.
screen_require() {
    local r missing=
    for r in "$@"; do
        grep -qxF -- "$r" "$WORK/screens-checked.txt" 2>/dev/null || missing+=" $r"
    done
    [ -z "$missing" ] || fail "screens never checked on their HTML:$missing"
}

# The v2 administrator pages whose shown words must hold no "cover"
# (FIX_PL nocover; SCREENS-3 open point 12). The 0.3.0 pages index/settings
# and index/log are not v2 pages.
NOCOVER_ROUTES='index/index index/destinations index/destination-add index/destination jobs/index jobs/add jobs/edit recovery/index settings/index log/index restore/index restore/mail restore/files restore/database'

# screen_nocover <since> <route>...: FIX_PL's nocover on every page get
# kept since the file <since> was made (a page of NOCOVER_ROUTES fetched
# with a 200, not as the customer cust), each file as last fetched; fails
# unless each named route was among them. Sets NOCOVER_N to how many
# pages it read (call it outside a command substitution: it fails the run).
screen_nocover() {
    local since=$1 route cookie file n=0 r missing= seen=
    shift
    [ -f "$WORK/pages.tsv" ] || fail "no page was kept to read for the word cover"
    while IFS=$'\t' read -r route cookie file; do
        [ "$cookie" != cust ] && [[ " $NOCOVER_ROUTES " == *" $route "* ]] && [ -f "$file" ] && [ "$file" -nt "$since" ] || continue
        fix_check nocover "$file"
        seen+=" $route "
        n=$((n + 1))
    done < <(tac "$WORK/pages.tsv" | awk -F'\t' '!s[$3]++' | tac)
    for r in "$@"; do [[ $seen == *" $r "* ]] || missing+=" $r"; done
    [ -z "$missing" ] || fail "pages never read for the word cover:$missing"
    NOCOVER_N=$n
}

# ---------------------------------------------------------------------------
# The screens the slice 2 fix pass and slice 3 changed (tasks S2-F4 and
# S3-L2a; TEST-PLAN.md, "v2 slice 2: the fix pass"; SCREENS-3.md).
# perl -e "$FIX_PL" <check> <file> [<arg>] prints one line per fault and
# nothing when the page passes:
#   tabs      the tab bar Plesk draws (Jsw.bar.Tabs, lab fact 4) reads
#             Overview, Destinations, Jobs, Recovery, Settings, Log, in
#             that order (SCREENS-3 1a)
#   steps     Overview's set-up block #relical-setup (SCREENS-3 1b): the
#             heading, the three step rows with their names, texts,
#             buttons and pills (step 3's disabled button without a grey
#             note, its pill saying "Not available yet": SCREENS-4 V11),
#             and the recover line #relical-recover-lost.
#             <arg> is the state: "none" (no destination, no job),
#             "dest|<line>" (a destination, no job) or "both|<line>|<line>"
#             (a destination and a job), each <line> the grey line under a
#             done step, "{time}" standing for a fact time ("13 Nov 2026
#             01:00"). Neither "Relical is installed" nor "Add a
#             destination, then a job." is on the page
#   installed the page says neither "Relical is installed" nor "Add a
#             destination, then a job." (the whole page, so also a Plesk
#             page without extension content)
#   notyet    a tab page not built yet (SCREENS-3 section 2): one
#             #relical-not-available reading "Not available yet in this
#             version." and no form, link or button in the extension's
#             content (its scripts and styles left out)
#   destform  Add a destination (SCREENS-3 4a, 4b): the Destination type
#             select with its six options in order, the four last
#             disabled; Port and Check host key put into the Host row by
#             the page script (its data, hostKey); Sign in with, its
#             second radio disabled; More options with Belongs to and Use
#             only to restore from
#   destlist  the Destinations list (SCREENS-3 section 3): the columns
#             Name, Destination type, Where, Last test, and no Owner
#   jobslist  the Jobs list (SCREENS-3 8c): the columns Name, Backs up,
#             Subscriptions, Destination, Runs, Keeps, Last run, Next run
#   nocover   no word cover, covers, covered or covering (whole words, any
#             case; "Recover" is not one) in what the extension's content
#             shows: its text, the title, placeholder, alt, aria-label and
#             label attributes, the value of a submit or button input, and
#             the sentences (string values with a space) in a page
#             script's data-config (SCREENS-3 open point 12)
#   preset    the extension's content names no preset (dest_preset among
#             them) and no storage company (Hetzner, Storage Box)
#   hostkey   the box relical-dest-host-key holds Check host key and its
#             result line and is no row of its own (no label, not a
#             relical-dest-rows box), and the page script's data puts it
#             into the Host row (hostKey: the box and dest_host) instead
#             of listing it among the rows it orders
#   nothing   the Backups page of the subscription <arg> that nothing backs
#             up, as the administrator sees it: "No job backs up <arg> yet,
#             so there is nothing to restore here." with a link to the
#             Jobs tab, and the whole body says neither "every night" nor
#             "config.json"
# And the screens slice 4 changed (task S4-L2a; SCREENS-4.md, each check
# failing on the pages of release 4):
#   mainbtn   <arg> destinations, jobs or overview: that page's main button
#             (Add a destination #relical-add-destination, Add a job
#             #relical-add-job, Run all jobs now #relical-run-all) reads
#             its words and carries Plesk's classes "btn action", and no
#             element of the extension's content carries relical-primary
#             (SCREENS-4 V3, V3a, C3)
#   labels    <arg> destadd, jobadd, jobedit or jobedit-nofiles (a saved
#             job without Website files, which shows no Leave out tick):
#             the labels of our own rows that carry relical-label-live are
#             exactly V1a's for that page (Sign in with, This server's key,
#             Test, Belongs to; Subscriptions *, Run this job, Keep, Leave
#             out; Run this job and Leave out; Run this job); every other
#             label of ours stays grey (SCREENS-4 V1, V1a, C1)
#   hint      every element of our own markup with relical-hint also
#             carries Plesk's hint, and the result and helper lines
#             #relical-host-key, #relical-test-result, #relical-probe-result,
#             #relical-next-runs, #relical-runs-zone, #relical-keep-result
#             and #relical-keep-help carry both (SCREENS-4 V4, C4)
#   listdate  <arg> jobs, destinations or overview: each time in the Jobs
#             list's Last run, the Destinations list's Last test, or
#             Overview's Last backup and its Jobs tile is in S3's list form
#             ("today 14:40", "Fri 13 Nov 14:40", "Fri 1 Jan 2027 14:40"):
#             never the fact form "16 Nov 2026 14:40" (no weekday), and a
#             date of this year without its year (SCREENS-4 V5, C5)
#   subs      Add a job's Subscriptions row (SCREENS-4 3a to 3d): the
#             radios job_covers offer the five choices live, in order, with
#             their words and The whole server chosen; nothing in the row is
#             greyed or says "(not yet available)"; every count, Show them
#             and picker id of 3a is there; Choose service plans, Choose,
#             Choose subscriptions and Except's Choose subscriptions are
#             live buttons of type button; the Except line has its helper;
#             the form has the four hidden elements of 3c (job_covers_plans,
#             job_covers_clients, job_covers_subscriptions, job_except)
#   parts     Add a job's Back up row (SCREENS-4 section 4, 0c strings 7 to
#             9): the ticks Plesk configuration, Mail, Website files and
#             Databases, all live and ticked, under The whole subscription,
#             and no line "Plesk configuration is not available yet"
#   config    the administrator's restore page with a job that takes Plesk
#             configuration (SCREENS-4 section 7): #relical-config first,
#             before Mail, with its heading, the line "{n} restore points,
#             the latest from {time}." naming the first restore point, the
#             select relical-config-backup labelled Restore point and opened
#             on the newest, Save as a file (#relical-config-save) in "btn
#             action" in a form that posts to restore/config, the helper
#             with hint, and Put it back in Plesk (#relical-config-apply)
#             disabled with "Not available yet" after it
#   members   <arg> the saved job's Subscriptions choice (server,
#             switched_on, plans, clients or subscriptions): its page has
#             #relical-job-saved-subscriptions, #relical-job-saved-except
#             labelled Except (none for subscriptions, SCREENS-4 5a), the
#             box #relical-job-members under the heading "Subscriptions in
#             this job" (5b), and #relical-job-fixed reads 5c's sentence
#             for its choice
#   jobcells  <arg> "<name>|<Backs up>|<Subscriptions>": the Jobs list's
#             row of <name> has those Backs up and Subscriptions cells, a
#             line break read as " / " (SCREENS-4 6a)
FIX_PL='
use strict;
use warnings;
use JSON::PP;
my ($check, $file, $arg) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
if ($check eq "installed") {
    for my $w ("Relical is installed", "Add a destination, then a job.") { print "the page says \"$w\"\n" if index($html, $w) >= 0; }
    exit 0;
}
my ($c) = $html =~ m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s;
if (!defined $c) { print "no extension content (no <template id=\"gen-id-...\">)\n"; exit 0; }
sub unesc { my ($s) = @_; $s =~ s/&quot;/"/g; $s =~ s/&#0*39;/\x27/g; $s =~ s/&lt;/</g; $s =~ s/&gt;/>/g; $s =~ s/&nbsp;/ /g; $s =~ s/&amp;/&/g; return $s; }
# text <markup>: what it shows, tags dropped, entities read, spaces folded.
sub text { my ($s) = @_; $s =~ s/<[^>]*>/ /g; $s = unesc($s); $s =~ s/\s+/ /g; $s =~ s/^ | $//g; return $s; }
# attrs <open tag>: its attributes; one without a value is there with "".
sub attrs { my ($t) = @_; my %a; $a{lc $1} = defined $3 ? unesc($3) : "" while $t =~ /\s([a-zA-Z][\w:-]*)(=(?:"([^"]*)"))?/g; return \%a; }
# bare <markup>: the markup without its scripts and styles.
sub bare { my ($s) = @_; $s =~ s{<(script|style)\b[^>]*>.*?</\1\s*>}{}gis; return $s; }
# choices <markup>: each label that holds an input, as [attributes of the input, text].
sub choices { my ($s) = @_; my @l; push @l, [attrs($1), text($2)] while $s =~ m{<label\b[^>]*>\s*<input\b([^>]*)>(.*?)</label>}gs; return @l; }
# columns <markup>: the column names of the first relical-table, or undef.
sub columns { my ($s) = @_; my ($h) = $s =~ m{<table\b[^>]*\sclass="relical-table"[^>]*>\s*<thead>\s*<tr>(.*?)</tr>}s; return undef unless defined $h; return [map { text($_) } $h =~ m{<th\b[^>]*>(.*?)</th>}gs]; }
sub config { my ($s, $id) = @_; my ($cfg) = $s =~ m{<div\b[^>]*\sid="\Q$id\E"[^>]*\sdata-config="([^"]*)"}; return defined $cfg ? eval { decode_json(unesc($cfg)) } : undef; }
# element <markup> <id>: [the open tag, the inner markup] of the element
# with that id, up to the closing tag that balances its opening one, or
# undef.
sub element {
    my ($s, $id) = @_;
    return undef unless $s =~ m{(<(\w+)\b[^>]*\sid="\Q$id\E"[^>]*>)}g;
    my ($open, $tag, $start, $depth) = ($1, $2, $+[0], 1);
    return [$open, ""] if $tag =~ /^(input|img|br|hr|meta|link)$/i;
    while ($s =~ m{<(/?)\Q$tag\E\b[^>]*?(/?)>}g) {
        next if $2 eq "/";
        $depth += $1 eq "/" ? -1 : 1;
        return [$open, substr($s, $start, $-[0] - $start)] if $depth == 0;
    }
    return undef;
}
# has_class <open tag> <class>: the tag carries that class.
sub has_class { my ($t, $k) = @_; return (" " . (attrs($t)->{class} // "") . " ") =~ /\s\Q$k\E\s/ ? 1 : 0; }
# list_cells <markup> <column>: for the first relical-table with that
# column, each body row as [the text of its cells, a line break read as " / "],
# and the index of the column; or undef.
sub list_cells {
    my ($s, $col) = @_;
    while ($s =~ m{<table\b[^>]*\sclass="relical-table"[^>]*>(.*?)</table>}gs) {
        my $t = $1;
        my ($h) = $t =~ m{<thead>\s*<tr>(.*?)</tr>}s;
        next unless defined $h;
        my @cols = map { text($_) } $h =~ m{<th\b[^>]*>(.*?)</th>}gs;
        my ($i) = grep { $cols[$_] eq $col } 0 .. $#cols;
        next unless defined $i;
        my ($b) = $t =~ m{<tbody>(.*?)</tbody>}s;
        $b //= "";
        my @rows;
        while ($b =~ m{<tr\b[^>]*>(.*?)</tr>}gs) { push @rows, [map { my $x = $_; $x =~ s{<br\s*/?>}{ / }g; text($x) } $1 =~ m{<td\b[^>]*>(.*?)</td>}gs]; }
        return [$i, \@rows];
    }
    return undef;
}
# SCREENS-4 V1a: the labels of our own rows that carry relical-label-live
# (a row whose control can be used now), per page; every other label of
# ours on the page stays grey.
my %LIVE = (
    destadd => ["Sign in with", "This server\x27s key", "Test", "Belongs to"],
    jobadd => ["Subscriptions *", "Run this job", "Keep", "Leave out"],
    jobedit => ["Run this job", "Leave out"],
    "jobedit-nofiles" => ["Run this job"],
);
# SCREENS-4 V4: the result and helper lines of our own markup that carry
# the class hint of Plesk beside relical-hint wherever they stand.
my @HINT_IDS = ("relical-host-key", "relical-test-result", "relical-probe-result", "relical-next-runs", "relical-runs-zone", "relical-keep-result", "relical-keep-help");
# SCREENS-4 5c: the line under Name of a saved job.
my $FIXED = " cannot be changed yet: a change there would leave earlier backups outside this job\x27s Keep, and the list that keeps them safe is not built yet. To change them, use Duplicate, change the new job, then turn this one off. This job\x27s backups stay restorable.";
my $M = "/modules/relical/index.php";
if ($check eq "tabs") {
    my ($js) = $html =~ m{new Jsw\.bar\.Tabs\((.*?)</script>}s;
    if (!defined $js) { print "no tab bar (no Jsw.bar.Tabs)\n"; exit 0; }
    my @t = $js =~ /"containerCls":"[^"]*","title":"([^"]*)"/g;
    my $got = join(", ", @t);
    my $want = "Overview, Destinations, Jobs, Recovery, Settings, Log";
    print "the tabs read \"$got\", not \"$want\"\n" if $got ne $want;
} elsif ($check eq "steps") {
    for my $w ("Relical is installed", "Add a destination, then a job.") { print "Overview says \"$w\"\n" if index($c, $w) >= 0; }
    my @line = split /\|/, ($arg // ""), -1;
    my $state = shift @line;
    my %lines = (none => 0, dest => 1, both => 2);
    die "steps: the state is none, dest|<line> or both|<line>|<line>, not \"" . ($arg // "") . "\"\n" unless defined $state && exists $lines{$state} && @line == $lines{$state};
    my $at = index($c, "<div id=\"relical-setup\">");
    if ($at < 0) { print "no set-up block (#relical-setup)\n"; exit 0; }
    my $block = substr($c, $at);
    my $end = index($block, "<p id=\"relical-recover-lost\">");
    my $steps = $end < 0 ? $block : substr($block, 0, $end);
    print "the set-up block does not start with the heading \"Set up backups in three steps\"\n" unless $block =~ m{^<div id="relical-setup">\s*<h3>Set up backups in three steps</h3>};
    my @ids = $steps =~ /<div class="relical-step" id="([^"]*)"/g;
    print "the step rows are \"@ids\", not \"relical-step-destinations relical-step-jobs relical-step-recovery\"\n" if "@ids" ne "relical-step-destinations relical-step-jobs relical-step-recovery";
    my $time = qr/[0-9]{1,2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}/;
    my $none = $state eq "none";
    my @want = (
        ["relical-step-destinations", 1, "Destinations", "Where backups are stored: another server, a storage service or a disk you mounted.",
            ["link", "Add a destination", "relical-step-add-destination", "$M/index/destination-add", $none], $none ? undef : $line[0]],
        ["relical-step-jobs", 2, "Jobs", "What is backed up and when. A new job opens with the usual settings: every subscription, every night, with one backup a day kept for 14 days, one a week for 8 weeks and one a month for 12 months.",
            $none ? ["off", "Add a job", "relical-step-add-job", "Add a destination first"] : ["link", "Add a job", "relical-step-add-job", "$M/jobs/add", $state eq "dest"], $state eq "both" ? $line[1] : undef],
        ["relical-step-recovery", 3, "Recovery", "A key you keep off this server, so that a lost server can be rebuilt on a new one.",
            ["off", "Set up recovery", "relical-step-recovery-button", ""], undef],
    );
    for my $w (@want) {
        my ($id, $n, $name, $txt, $button, $done) = @$w;
        my ($s) = $steps =~ m{<div class="relical-step" id="\Q$id\E">(.*?)(?=<div class="relical-step" id=|<hr\b|\z)}s;
        if (!defined $s) { print "no step $id\n"; next; }
        my ($got_n) = $s =~ m{<span class="relical-step-number">\s*(.*?)\s*</span>}s;
        print "step $id is numbered \"" . ($got_n // "") . "\", not $n\n" if ($got_n // "") ne $n;
        my ($got_name) = $s =~ m{<div class="relical-step-name">(.*?)</div>}s;
        print "step $id is named \"" . text($got_name // "") . "\", not \"$name\"\n" if text($got_name // "") ne $name;
        my ($got_txt) = $s =~ m{<div class="relical-step-text">(.*?)</div>}s;
        print "step $id reads \"" . text($got_txt // "") . "\", not \"$txt\"\n" if text($got_txt // "") ne $txt;
        if ($button->[0] eq "link") {
            my ($a, $t) = $s =~ m{<a\b([^>]*\sid="\Q$button->[2]\E"[^>]*)>(.*?)</a>}s;
            if (!defined $a) { print "step $id has no link $button->[1] (#$button->[2])\n"; }
            else {
                my $at = attrs($a);
                print "step $id: the link reads \"" . text($t) . "\", not \"$button->[1]\"\n" if text($t) ne $button->[1];
                print "step $id: $button->[1] leads to \"" . ($at->{href} // "") . "\", not $button->[3]\n" if ($at->{href} // "") ne $button->[3];
                my $cls = " " . ($at->{class} // "") . " ";
                my $primary = $cls =~ / btn / && $cls =~ / action / ? 1 : 0;
                print "step $id: $button->[1] is " . ($primary ? "primary" : "plain") . ", not " . ($button->[4] ? "primary" : "plain") . "\n" if $primary != ($button->[4] ? 1 : 0);
            }
            print "step $id: $button->[1] is also shown disabled\n" if $s =~ /aria-disabled/;
        } else {
            print "step $id: $button->[1] is a link, not disabled\n" if $s =~ /<a\b/;
            if ($button->[3] eq "") {
                # SCREENS-4 V11: the pill says "Not available yet"; the button carries no second note.
                print "step $id has no disabled $button->[1] (#$button->[2]) alone in its cell\n"
                    unless $s =~ m{<div class="relical-step-action"><span class="relical-button" aria-disabled="true" id="\Q$button->[2]\E">\Q$button->[1]\E</span></div>};
                print "step $id: $button->[1] has a grey note after it\n" if $s =~ /relical-not-available/;
            } else {
                print "step $id has no disabled $button->[1] (#$button->[2]) with the grey \"$button->[3]\" after it\n"
                    unless $s =~ m{<span class="relical-button" aria-disabled="true" id="\Q$button->[2]\E">\Q$button->[1]\E</span> <span class="relical-not-available">\Q$button->[3]\E</span>};
            }
        }
        my ($pc, $pw) = $s =~ m{<span class="relical-pill ([^"]*)">(.*?)</span>}s;
        my ($wc, $ww) = $id eq "relical-step-recovery" ? ("relical-pill-off", "Not available yet") : defined $done ? ("relical-pill-ok", "Done") : ("relical-pill-off", "Not done");
        print "step $id shows the pill \"" . text($pw // "") . "\" (" . ($pc // "none") . "), not \"$ww\" ($wc)\n" if text($pw // "") ne $ww || ($pc // "") ne $wc;
        my ($dl) = $s =~ m{<div class="relical-muted" id="\Q$id\E-done">(.*?)</div>}s;
        if (defined $done) {
            my $re = join($time, map { quotemeta } split(/\{time\}/, $done, -1));
            if (!defined $dl) { print "step $id has no grey line \"$done\" (#$id-done)\n"; }
            elsif (text($dl) !~ /^$re$/) { print "step $id: the grey line reads \"" . text($dl) . "\", not \"$done\"\n"; }
        } elsif (defined $dl || $s =~ /-done"/) {
            print "step $id has a grey line of a done step\n";
        }
    }
    if ($end < 0) { print "no recover line (#relical-recover-lost)\n"; }
    else {
        my ($p) = substr($block, $end) =~ m{^<p id="relical-recover-lost">(.*?)</p>}s;
        print "no rule before the recover line\n" unless $steps =~ m{<hr\b[^>]*>\s*$};
        print "the recover line reads \"" . text($p // "") . "\", not \"Is this a new server that replaces a lost one? Recover a lost server Not available yet\"\n"
            unless ($p // "") =~ m{^Is this a new server that replaces a lost one\? (<span class="relical-greyed">)?<span class="relical-button" aria-disabled="true" id="relical-recover-lost-button">Recover a lost server</span> <span class="relical-not-available">Not available yet</span>(?(1)</span>)$};
    }
} elsif ($check eq "notyet") {
    my $m = bare($c);
    my @n = $m =~ m{<(\w+)\b[^>]*\sid="relical-not-available"[^>]*>(.*?)</\1\s*>}gs;
    if (@n != 2) { print "the page has " . (@n / 2) . " elements #relical-not-available, not one\n"; }
    elsif (text($n[1]) ne "Not available yet in this version.") { print "#relical-not-available reads \"" . text($n[1]) . "\", not \"Not available yet in this version.\"\n"; }
    print "the page has a form\n" if $m =~ /<form\b/i;
    print "the page has a link\n" if $m =~ /<a\b/i;
    print "the page has a button\n" if $m =~ /<button\b/i || $m =~ /<input\b[^>]*\stype="(submit|button|image|reset)"/i;
} elsif ($check eq "destform") {
    my $m = bare($c);
    my ($sel) = $m =~ m{<select\b[^>]*\sname="dest_type"[^>]*>(.*?)</select>}s;
    if (!defined $sel) { print "no Destination type select (dest_type)\n"; }
    else {
        my @o;
        push @o, [attrs($1), text($2)] while $sel =~ m{<option\b([^>]*)>(.*?)</option>}gs;
        my @want = (["sftp", "SFTP server", 0], ["folder", "A folder on this server", 0], ["s3", "S3-compatible storage (not yet available)", 1],
            ["other-cloud", "Other cloud storage (not yet available)", 1], ["rest", "restic REST server (not yet available)", 1],
            ["rclone", "FTP and other services, through rclone (not yet available)", 1]);
        my $got = join("; ", map { ($_->[0]{value} // "") . "=" . $_->[1] . (exists $_->[0]{disabled} ? " (disabled)" : "") } @o);
        my $exp = join("; ", map { "$_->[0]=$_->[1]" . ($_->[2] ? " (disabled)" : "") } @want);
        print "the Destination type options are \"$got\", not \"$exp\"\n" if $got ne $exp;
    }
    print "no Port field (dest_port)\n" unless $m =~ /<input\b[^>]*\sname="dest_port"/;
    my $d = config($c, "relical-dest");
    if (ref $d ne "HASH") { print "the page script has no data (#relical-dest data-config)\n"; }
    else {
        my $hk = $d->{hostKey};
        print "the page script does not put Port into the Host row (hostKey: port dest_port, field dest_host)\n"
            unless ref $hk eq "HASH" && ($hk->{port} // "") eq "dest_port" && ($hk->{field} // "") eq "dest_host";
    }
    my $auth = index($m, "id=\"relical-dest-auth\"");
    if ($auth < 0) { print "no row Sign in with (#relical-dest-auth)\n"; }
    else {
        my ($row) = substr($m, $auth) =~ m{^(.*?)(?=class="relical-dest-rows"|id="relical-dest-host-key"|id="relical-dest-more"|\z)}s;
        print "the row #relical-dest-auth is not labelled \"Sign in with\"\n" unless $row =~ m{<span class="relical-label relical-label-live">Sign in with</span>};
        my @r = choices($row);
        my $got = join("; ", map { $_->[1] . (exists $_->[0]{checked} ? " (chosen)" : "") . (exists $_->[0]{disabled} ? " (disabled)" : "") } @r);
        my $exp = "This server\x27s key (recommended) (chosen); Password (not yet available) (disabled)";
        print "Sign in with offers \"$got\", not \"$exp\"\n" if $got ne $exp || grep { ($_->[0]{type} // "") ne "radio" } @r;
    }
    my ($mb, $mt) = $m =~ m{<button\b([^>]*\sid="relical-dest-more"[^>]*)>(.*?)</button>}s;
    my $box = index($m, "<div id=\"relical-dest-more-box\">");
    if (!defined $mb) { print "no button More options (#relical-dest-more)\n"; }
    else {
        my $want = "\xe2\x80\xba More options: who it belongs to, use only to restore from";
        print "More options reads \"" . text($mt) . "\", not \"$want\"\n" if text($mt) ne $want;
        print "More options is not closed when the page opens (aria-expanded false)\n" unless (attrs($mb)->{"aria-expanded"} // "") eq "false";
    }
    if ($box < 0) { print "no box More options (#relical-dest-more-box)\n"; }
    else {
        my $in = substr($m, $box);
        my $owner = index($in, "id=\"relical-dest-owner\"");
        my $only = index($in, "id=\"relical-dest-restore-only-row\"");
        if ($owner < 0) { print "the More options box has no row Belongs to (#relical-dest-owner)\n"; }
        else {
            my ($row) = substr($in, $owner) =~ m{^(.*?)(?=id="relical-dest-restore-only-row"|\z)}s;
            my @r = choices($row);
            my $got = join("; ", map { $_->[1] . (exists $_->[0]{checked} ? " (chosen)" : "") . (exists $_->[0]{disabled} ? " (disabled)" : "") } @r);
            my $exp = "You, the server administrator (chosen); A customer (not yet available) (disabled)";
            print "the row #relical-dest-owner is not labelled \"Belongs to\"\n" unless $row =~ m{<span class="relical-label relical-label-live">Belongs to</span>};
            print "Belongs to offers \"$got\", not \"$exp\"\n" if $got ne $exp;
        }
        if ($only < 0) { print "the More options box has no row Use only to restore from (#relical-dest-restore-only-row)\n"; }
        else {
            my $row = substr($in, $only);
            my @r = choices($row);
            my $got = @r ? $r[0][1] . (($r[0][0]{type} // "") eq "checkbox" ? "" : " (not a tick)") . (exists $r[0][0]{disabled} ? " (disabled)" : "") . (exists $r[0][0]{checked} ? " (ticked)" : "") : "";
            print "the row #relical-dest-restore-only-row is not labelled \"Use only to restore from\"\n" unless $row =~ m{<span class="relical-label">Use only to restore from</span>};
            print "Use only to restore from offers \"$got\", not \"Never write to this destination (not yet available) (disabled)\"\n" if $got ne "Never write to this destination (not yet available) (disabled)";
        }
    }
} elsif ($check eq "destlist" || $check eq "jobslist") {
    my @want = $check eq "destlist" ? ("Name", "Destination type", "Where", "Last test") : ("Name", "Backs up", "Subscriptions", "Destination", "Runs", "Keeps", "Last run", "Next run");
    my $got = columns(bare($c));
    if (!defined $got) { print "no list (no table relical-table)\n"; }
    else {
        print "the columns are \"" . join(", ", @$got) . "\", not \"" . join(", ", @want) . "\"\n" if join("|", @$got) ne join("|", @want);
        print "the list has an Owner column\n" if grep { $_ eq "Owner" } @$got;
    }
} elsif ($check eq "nocover") {
    my $m = bare($c);
    my @shown = (text($m));
    while ($m =~ /<([a-zA-Z][\w-]*)(\s[^>]*)?>/g) {
        my ($tag, $a) = (lc $1, attrs($2 // ""));
        for my $k ("title", "placeholder", "alt", "aria-label", "label") { push @shown, $a->{$k} if defined $a->{$k}; }
        push @shown, $a->{value} if $tag eq "input" && ($a->{type} // "") =~ /^(submit|button|reset)$/i && defined $a->{value};
    }
    my @data;
    my $walk; $walk = sub { my ($v) = @_; if (ref $v eq "HASH") { $walk->($_) for values %$v; } elsif (ref $v eq "ARRAY") { $walk->($_) for @$v; } elsif (defined $v && !ref $v && $v =~ / /) { push @data, $v; } };
    while ($c =~ /\sdata-config="([^"]*)"/g) { my $d = eval { decode_json(unesc($1)) }; $walk->($d) if defined $d; }
    for (@data) { my $s = $_; utf8::encode($s) if utf8::is_utf8($s); push @shown, $s; }
    my %seen;
    for my $s (@shown) {
        while ($s =~ /\b(cover(?:s|ed|ing)?)\b/gi) {
            my $w = $1;
            my $ctx = substr($s, $-[0] > 40 ? $-[0] - 40 : 0, 100);
            print "the page shows the word \"$w\": \"$ctx\"\n" unless $seen{"$w $ctx"}++;
        }
    }
} elsif ($check eq "preset") {
    my %seen;
    while ($c =~ /(\w*preset\w*|Hetzner|Storage Box)/gi) { print "the page names \"$1\"\n" unless $seen{lc $1}++; }
} elsif ($check eq "hostkey") {
    my ($open, $inner) = $c =~ m{(<div\b[^>]*\sid="relical-dest-host-key"[^>]*>)(.*?)</div>}s;
    if (!defined $open) { print "no box relical-dest-host-key\n"; }
    else {
        print "the box relical-dest-host-key is a row of its own (relical-dest-rows)\n" if $open =~ /\sclass="[^"]*relical-dest-rows/;
        print "the box relical-dest-host-key has a row or a label of its own\n" if $inner =~ /relical-row|relical-label/;
        print "the box relical-dest-host-key has no button Check host key\n" unless $inner =~ m{<button\b[^>]*\sid="relical-check-host-key"[^>]*>\s*Check host key\s*</button>};
        print "the box relical-dest-host-key has no result line\n" unless $inner =~ m{<span\b[^>]*\sid="relical-host-key"[^>]*\srole="status"};
    }
    my $d = config($c, "relical-dest");
    if (ref $d ne "HASH") { print "the page script has no data (#relical-dest data-config)\n"; }
    else {
        my $hk = $d->{hostKey};
        print "the page script does not put the box into the Host row (hostKey)\n"
            unless ref $hk eq "HASH" && ($hk->{box} // "") eq "relical-dest-host-key" && ($hk->{field} // "") eq "dest_host";
        print "the page script orders the box as a row of its own\n" if grep { $_ eq "#relical-dest-host-key" } @{ $d->{order} // [] };
    }
} elsif ($check eq "nothing") {
    my $want = "No job backs up $arg yet, so there is nothing to restore here.";
    print "the page does not read \"$want\"\n" if index($c, $want) < 0;
    print "the page has no link to the Jobs tab\n" unless $c =~ m{<a href="/modules/relical/index\.php/jobs(/index)?">Jobs</a>};
    for my $w ("every night", "config.json") { print "the page says \"$w\"\n" if index($html, $w) >= 0; }
} elsif ($check eq "mainbtn") {
    my %want = (destinations => ["relical-add-destination", "Add a destination"], jobs => ["relical-add-job", "Add a job"], overview => ["relical-run-all", "Run all jobs now"]);
    die "mainbtn: the page is destinations, jobs or overview, not \"" . ($arg // "") . "\"\n" unless defined $arg && exists $want{$arg};
    my ($id, $words) = @{ $want{$arg} };
    my $m = bare($c);
    my $b = element($m, $id);
    if (!defined $b || $b->[0] !~ /^<(a|button)\b/) { print "no main button $words (#$id)\n"; }
    else {
        print "#$id reads \"" . text($b->[1]) . "\", not \"$words\"\n" if text($b->[1]) ne $words;
        print "$words (#$id) does not carry Plesk\x27s classes \"btn action\" (its class is \"" . (attrs($b->[0])->{class} // "") . "\")\n" unless has_class($b->[0], "btn") && has_class($b->[0], "action");
    }
    my %seen;
    while ($m =~ /(<([a-zA-Z][\w-]*)\b[^>]*>)/g) {
        my ($t, $tag) = ($1, $2);
        next unless has_class($t, "relical-primary");
        my $who = attrs($t)->{id} // $tag;
        print "an element carries the class relical-primary ($who)\n" unless $seen{$who}++;
    }
} elsif ($check eq "labels") {
    die "labels: the page is " . join(", ", sort keys %LIVE) . ", not \"" . ($arg // "") . "\"\n" unless defined $arg && exists $LIVE{$arg};
    my %want = map { $_ => 1 } @{ $LIVE{$arg} };
    my (%live, %grey);
    my $m = bare($c);
    while ($m =~ m{(<(span|label)\b[^>]*>)(.*?)</\2\s*>}gs) {
        my ($t, $inner) = ($1, $3);
        next unless has_class($t, "relical-label");
        (has_class($t, "relical-label-live") ? \%live : \%grey)->{text($inner)} = 1;
    }
    for my $w (@{ $LIVE{$arg} }) {
        if ($grey{$w}) { print "the label \"$w\" is grey (relical-label without relical-label-live), though its row can be used now\n"; }
        elsif (!$live{$w}) { print "no label \"$w\" of our own markup\n"; }
    }
    print "the label \"$_\" carries relical-label-live, though its row has no control to use now\n" for sort grep { !$want{$_} } keys %live;
} elsif ($check eq "hint") {
    my $m = bare($c);
    my %seen;
    while ($m =~ /(<([a-zA-Z][\w-]*)\b[^>]*>)/g) {
        my ($t, $end) = ($1, pos($m));
        my $id = attrs($t)->{id};
        if (has_class($t, "relical-hint") && !has_class($t, "hint")) {
            my ($at) = substr($m, $end) =~ /^([^<]*)/;
            $at = text($at // "");
            my $who = defined $id ? "#$id" : "\"" . substr($at, 0, 60) . "\"";
            print "a helper line carries relical-hint without Plesk\x27s hint: $who\n" unless $seen{$who}++;
        }
        if (defined $id && grep { $_ eq $id } @HINT_IDS) {
            print "the line #$id does not carry both relical-hint and hint\n" unless has_class($t, "relical-hint") && has_class($t, "hint");
        }
    }
} elsif ($check eq "listdate") {
    my %col = (jobs => "Last run", destinations => "Last test", overview => "Last backup");
    die "listdate: the page is jobs, destinations or overview, not \"" . ($arg // "") . "\"\n" unless defined $arg && exists $col{$arg};
    my $m = bare($c);
    my @cells;
    my $l = list_cells($m, $col{$arg});
    if (!defined $l) { print "no list with the column $col{$arg}\n"; }
    else { push @cells, map { ["$col{$arg} of " . ($_->[0] // ""), $_->[$l->[0]] // ""] } @{ $l->[1] }; }
    if ($arg eq "overview") {
        while ($m =~ m{<div class="relical-tile-note">(.*?)</div>}gs) { push @cells, ["the Jobs tile", text($1)]; }
    }
    my $year = (gmtime)[5] + 1900;
    my $mon = qr/Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec/;
    for my $cell (@cells) {
        my ($who, $s) = @$cell;
        while ($s =~ /(?:\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun) )?\b([0-9]{1,2}) ($mon)(?: ([0-9]{4}))? ([0-9]{2}:[0-9]{2})\b/g) {
            my ($wd, $y, $all) = ($1, $4, $&);
            if (!defined $wd) { print "$who reads \"$all\" in the fact form, not the list form (\"today 14:40\", \"Fri 13 Nov 14:40\")\n"; }
            elsif (defined $y && $y == $year) { print "$who reads \"$all\": a date of this year with its year\n"; }
        }
    }
} elsif ($check eq "subs") {
    my $m = bare($c);
    my @want = (["server", "The whole server"], ["switched_on", "Subscriptions that have Relical switched on"], ["plans", "Subscriptions on these service plans"],
        ["clients", "Subscriptions of these customers or resellers"], ["subscriptions", "Only these subscriptions"]);
    my @got;
    while ($m =~ /<input\b([^>]*)>/g) {
        my $a = attrs($1);
        next unless ($a->{name} // "") eq "job_covers" && ($a->{type} // "") eq "radio";
        my $v = $a->{value} // "";
        my ($l) = $m =~ m{<label\b[^>]*\sfor="job_covers-\Q$v\E"[^>]*>(.*?)</label>}s;
        push @got, ($v . "=" . text($l // "") . (exists $a->{checked} ? " (chosen)" : "") . (exists $a->{disabled} ? " (disabled)" : ""));
    }
    my $exp = join("; ", map { "$_->[0]=$_->[1]" . ($_->[0] eq "server" ? " (chosen)" : "") } @want);
    print "Subscriptions offers \"" . join("; ", @got) . "\", not \"$exp\"\n" if join("; ", @got) ne $exp;
    my $row = element($m, "relical-job-subscriptions");
    if (!defined $row) { print "no Subscriptions row (#relical-job-subscriptions)\n"; }
    else {
        print "the Subscriptions row says \"(not yet available)\"\n" if index(text($row->[1]), "(not yet available)") >= 0;
        print "the Subscriptions row has a greyed control (aria-disabled or disabled)\n" if $row->[1] =~ /\saria-disabled="true"|<(?:input|button|select)\b[^>]*\sdisabled\b/;
    }
    for my $id (qw(relical-job-count relical-job-count-switched-on relical-job-count-plans relical-job-count-clients relical-job-count-subscriptions
        relical-job-show-them relical-job-show-them-switched-on relical-job-show-them-plans relical-job-show-them-clients relical-job-show-them-subscriptions
        relical-job-picker-plans relical-job-picker-clients relical-job-picker-subscriptions relical-job-picker-except relical-job-except-count)) {
        print "no #$id in the Subscriptions row\n" unless defined $row && defined element($row->[1], $id);
    }
    for my $b (["relical-job-choose-plans", "Choose service plans"], ["relical-job-choose-clients", "Choose"], ["relical-job-choose-subscriptions", "Choose subscriptions"], ["relical-job-except-button", "Choose subscriptions"]) {
        my $e = defined $row ? element($row->[1], $b->[0]) : undef;
        if (!defined $e || $e->[0] !~ /^<button\b/) { print "no button \"$b->[1]\" (#$b->[0])\n"; next; }
        print "#$b->[0] reads \"" . text($e->[1]) . "\", not \"$b->[1]\"\n" if text($e->[1]) ne $b->[1];
        print "#$b->[0] is not type=\"button\"\n" unless (attrs($e->[0])->{type} // "") eq "button";
        print "#$b->[0] is greyed\n" if exists attrs($e->[0])->{disabled} || (attrs($e->[0])->{"aria-disabled"} // "") eq "true";
    }
    my $ex = defined $row ? element($row->[1], "relical-job-except") : undef;
    if (!defined $ex) { print "no Except line (#relical-job-except)\n"; }
    else {
        my $t = text($ex->[1]);
        print "the Except line reads \"$t\", not \"Except Choose subscriptions ... Left out of this job although the choice above includes them.\"\n"
            unless $t =~ /^Except Choose subscriptions\b/ && index($t, "Left out of this job although the choice above includes them.") >= 0;
    }
    for my $n ("job_covers_plans", "job_covers_clients", "job_covers_subscriptions", "job_except") {
        print "no hidden element $n of the form\n" unless $m =~ /<input\b(?=[^>]*\stype="hidden")(?=[^>]*\sname="\Q$n\E")[^>]*>/;
    }
} elsif ($check eq "parts") {
    my $m = bare($c);
    my @t;
    while ($m =~ m{<label\b[^>]*>\s*<input\b([^>]*)>(.*?)</label>}gs) {
        my ($a, $w) = (attrs($1), text($2));
        next unless ($a->{name} // "") eq "job_sources[]";
        push @t, ($a->{value} // "") . "=$w" . (exists $a->{checked} ? " (ticked)" : "") . (exists $a->{disabled} ? " (disabled)" : "");
    }
    my $exp = "panel-config=Plesk configuration (ticked); mail=Mail (ticked); files=Website files (ticked); db=Databases (ticked)";
    print "Back up\x27s ticks are \"" . join("; ", @t) . "\", not \"$exp\"\n" if join("; ", @t) ne $exp;
    my %back = map { my $a = attrs($_); ($a->{value} // "") => exists $a->{checked} } grep { /\sname="job_back_up"/ && /\stype="radio"/ } $m =~ /<input\b([^>]*)>/g;
    print "Back up does not open on \"The whole subscription\"\n" unless $back{whole};
    print "the page says \"Plesk configuration is not available yet\"\n" if index(text($m), "Plesk configuration is not available yet") >= 0;
} elsif ($check eq "config") {
    my $m = bare($c);
    my $box = element($m, "relical-config");
    if (!defined $box) { print "no Plesk configuration section (#relical-config)\n"; exit 0; }
    my $in = $box->[1];
    print "the section #relical-config does not start with the heading \"Plesk configuration\"\n" unless $in =~ m{^\s*<h3 class="relical-section">Plesk configuration</h3>};
    my $at = index($m, "id=\"relical-config\"");
    for my $h ("Mail", "Website files", "Databases") {
        my $p = index($m, "<h3 class=\"relical-section\">$h</h3>");
        print "the section $h stands before Plesk configuration\n" if $p >= 0 && $p < $at;
    }
    print "the page has no section Mail after Plesk configuration\n" if index($m, "<h3 class=\"relical-section\">Mail</h3>") < 0;
    my ($line) = $in =~ m{</h3>\s*<p>(.*?)</p>}s;
    my @o;
    my ($sel, $opts) = $in =~ m{(<select\b[^>]*\sid="relical-config-backup"[^>]*>)(.*?)</select>}s;
    push @o, [attrs($1), text($2)] while defined $opts && $opts =~ m{<option\b([^>]*)>(.*?)</option>}gs;
    if (!defined $line || text($line) !~ /^(1 restore point|[0-9]+ restore points), the latest from (.+)\.$/) { print "the section\x27s line reads \"" . text($line // "") . "\", not \"{n} restore points, the latest from {time}.\"\n"; }
    else {
        my ($n, $latest) = ($1, $2);
        print "the line counts $n, but the select offers " . scalar(@o) . "\n" if @o && ($n =~ /^([0-9]+)/)[0] != @o;
        print "the line\x27s latest \"$latest\" is not the first restore point \"$o[0][1]\"\n" if @o && $o[0][1] ne $latest;
    }
    if (!defined $sel) { print "no select relical-config-backup\n"; }
    else {
        print "the select relical-config-backup offers no restore point\n" unless @o;
        print "the select relical-config-backup does not open on the newest restore point\n" if @o && !exists $o[0][0]{selected};
        print "the select relical-config-backup is not labelled \"Restore point\"\n" unless $in =~ m{<label\b[^>]*\sfor="relical-config-backup"[^>]*>Restore point</label>};
    }
    my ($form) = $in =~ m{(<form\b[^>]*>)}s;
    print "the section\x27s form does not post to restore/config\n" unless defined $form && (attrs($form)->{method} // "") =~ /^post$/i && (attrs($form)->{action} // "") =~ m{/restore/config(\?|$)};
    my $save = element($in, "relical-config-save");
    if (!defined $save) { print "no button Save as a file (#relical-config-save)\n"; }
    else {
        print "#relical-config-save reads \"" . text($save->[1]) . "\", not \"Save as a file\"\n" if text($save->[1]) ne "Save as a file";
        print "Save as a file does not carry Plesk\x27s classes \"btn action\"\n" unless has_class($save->[0], "btn") && has_class($save->[0], "action");
    }
    my $help = "Relical writes this subscription\x27s Plesk configuration from the chosen restore point into a file on this server. Nothing is applied: the live configuration stays as it is.";
    print "the section has no helper \"$help\" with Plesk\x27s hint\n" unless $in =~ m{<span class="relical-hint hint">\s*\Q$help\E\s*</span>} || (grep { index(text($_), $help) >= 0 } $in =~ m{<span class="[^"]*\bhint\b[^"]*">(.*?)</span>}gs);
    print "Put it back in Plesk (#relical-config-apply) is not disabled with the grey \"Not available yet\" after it\n"
        unless $in =~ m{<span class="relical-button" aria-disabled="true" id="relical-config-apply">Put it back in Plesk</span> <span class="relical-not-available">Not available yet</span>};
} elsif ($check eq "members") {
    my %kinds = map { $_ => 1 } qw(server switched_on plans clients subscriptions);
    die "members: the choice is server, switched_on, plans, clients or subscriptions, not \"" . ($arg // "") . "\"\n" unless defined $arg && $kinds{$arg};
    my $m = bare($c);
    print "no row Subscriptions (#relical-job-saved-subscriptions)\n" unless defined element($m, "relical-job-saved-subscriptions");
    my $ex = element($m, "relical-job-saved-except");
    if ($arg eq "subscriptions") { print "the page has a row Except, which Only these subscriptions does not use\n" if defined $ex; }
    elsif (!defined $ex) { print "no row Except (#relical-job-saved-except)\n"; }
    elsif ($ex->[1] !~ m{<span class="relical-label">Except</span>}) { print "the row #relical-job-saved-except is not labelled \"Except\"\n"; }
    my $mb = element($m, "relical-job-members");
    if (!defined $mb) { print "no box Subscriptions in this job (#relical-job-members)\n"; }
    else { print "the box #relical-job-members has not the heading \"Subscriptions in this job\" before it\n" unless $m =~ m{<h3>Subscriptions in this job</h3>\s*<div id="relical-job-members">}; }
    my $f = element($m, "relical-job-fixed");
    my $want = "Back up, Subscriptions, " . ($arg eq "subscriptions" ? "" : "Except, ") . "Keep and Destination$FIXED";
    if (!defined $f) { print "no line under Name (#relical-job-fixed)\n"; }
    elsif (text($f->[1]) ne $want) { print "the line under Name reads \"" . text($f->[1]) . "\", not \"$want\"\n"; }
} elsif ($check eq "jobcells") {
    my ($name, $back, $subs) = split /\|/, ($arg // ""), -1;
    die "jobcells: the argument is <name>|<Backs up>|<Subscriptions>, not \"" . ($arg // "") . "\"\n" unless defined $subs;
    my $l = list_cells(bare($c), "Backs up");
    my $s = list_cells(bare($c), "Subscriptions");
    if (!defined $l || !defined $s) { print "no Jobs list with the columns Backs up and Subscriptions\n"; exit 0; }
    my ($row) = grep { ($_->[0] // "") eq $name } @{ $l->[1] };
    if (!defined $row) { print "the Jobs list has no row $name\n"; exit 0; }
    print "the Backs up of $name reads \"" . ($row->[$l->[0]] // "") . "\", not \"$back\"\n" if ($row->[$l->[0]] // "") ne $back;
    print "the Subscriptions of $name reads \"" . ($row->[$s->[0]] // "") . "\", not \"$subs\"\n" if ($row->[$s->[0]] // "") ne $subs;
} else {
    die "unknown check $check\n";
}
'

# fix_check <check> <page file> [<arg>]: FIX_PL's check on a page, failing
# the run with every fault it found.
fix_check() {
    local out
    out=$(perl -e "$FIX_PL" "$1" "$2" "${3:-}") || fail "the check $1 of $(basename "$2") stopped: $out"
    [ -z "$out" ] || fail "$(basename "$2") fails the check $1: $(tr '\n' ';' <<<"$out")"
}

# api <name> <auth> <operation> [<field>=<value>]...: one call of the
# control interface through Plesk's agent.php, made inside the container.
# The answer's JSON is kept as $WORK/api-<name>.json. auth: admin or cust.
api() {
    local name=$1 auth=$2 op=$3 h1 h2 f body=
    shift 3
    for f in "$@"; do body+="<${f%%=*}>${f#*=}</${f%%=*}>"; done
    case $auth in
        admin) h1="HTTP_AUTH_LOGIN: admin" h2="HTTP_AUTH_PASSWD: $ADMIN_PASS" ;;
        cust) h1="HTTP_AUTH_LOGIN: cust1" h2="HTTP_AUTH_PASSWD: Cust1-Pass-x9" ;;
        *) fail "api: unknown auth $auth" ;;
    esac
    printf '<packet><extension><call><relical><%s>%s</%s></relical></call></extension></packet>' "$op" "$body" "$op" > "$WORK/api-$name-request.xml"
    docker exec -i -e H1="$h1" -e H2="$h2" "$P" sh -c 'curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" --data-binary @- https://127.0.0.1:8443/enterprise/control/agent.php' \
        < "$WORK/api-$name-request.xml" > "$WORK/api-$name-response.xml"
    docker exec -i "$P" /opt/psa/admin/bin/php -r '$d = new DOMDocument(); if (@$d->loadXML(stream_get_contents(STDIN))) { $n = $d->getElementsByTagName("json"); if ($n->length === 1) { echo $n->item(0)->textContent; } }' \
        < "$WORK/api-$name-response.xml" > "$WORK/api-$name.json"
}

# xml_send: posts the packet on stdin to Plesk's agent.php inside the
# container as the administrator, as api does, and writes Plesk's answer
# to stdout. The one place the XML API's transport runs (a test stands
# it in).
xml_send() {
    docker exec -i -e H1="HTTP_AUTH_LOGIN: admin" -e H2="HTTP_AUTH_PASSWD: $ADMIN_PASS" "$P" sh -c 'curl -sk -H "$H1" -H "$H2" -H "Content-Type: text/xml" --data-binary @- https://127.0.0.1:8443/enterprise/control/agent.php'
}

# xmlapi <name> <packet body>: one call of Plesk's own XML API with the
# body as given (the calls a billing system makes), not wrapped in
# Relical's extension call as api's are. The request and the answer are
# kept as $WORK/xml-<name>-request.xml and $WORK/xml-<name>-response.xml.
xmlapi() {
    printf '<packet>%s</packet>' "$2" > "$WORK/xml-$1-request.xml"
    xml_send < "$WORK/xml-$1-request.xml" > "$WORK/xml-$1-response.xml" || fail "the XML API call $1 could not be made (request $WORK/xml-$1-request.xml)"
}

# xml_status <answer file>: succeeds when the answer holds at least one
# <result> and the status of every result is ok; else fails the run
# naming each errcode and errtext of the answer.
xml_status() {
    local out
    out=$(perl -0777 -ne '
        my @r = m{<result>(.*?)</result>}sg;
        my $bad = !@r;
        for (@r) { my ($s) = m{<status>(.*?)</status>}s; $bad = 1 unless defined $s && $s eq "ok"; }
        exit 0 unless $bad;
        my @e;
        while (m{<errcode>(.*?)</errcode>\s*<errtext>(.*?)</errtext>}sg) { push @e, "errcode $1: $2"; }
        print @e ? join("; ", @e) : @r ? "a result is not ok" : "no result";
        exit 1;
    ' "$1") || fail "the XML API answer $(basename "$1") is not ok: ${out:-it could not be read}"
}

# ---------------------------------------------------------------------------
# Boot, test data and install.

# Ids of the containers and the network this run made for the current
# set, in the order made. lab_remove removes these and nothing else.
LAB_MADE_C=
LAB_MADE_N=

# lab_remove: removes the containers (with their anonymous volumes) and
# the network this run made for the current set, and nothing else: not a
# container or network that has the set's name but was there before (an
# earlier run's held lab, the owner's lab, another lab's set), which only
# v2-lab-down.sh removes.
lab_remove() {
    local id
    for id in $LAB_MADE_C; do docker rm -f -v "$id" >/dev/null 2>&1 || true; done
    for id in $LAB_MADE_N; do docker network rm "$id" >/dev/null 2>&1 || true; done
    LAB_MADE_C= LAB_MADE_N=
}

# lab_free: fails, removing nothing, when a container or network named
# like the current set already exists.
lab_free() {
    local n taken=
    for n in "$P" "$SFTP"; do
        if docker container inspect "$n" >/dev/null 2>&1; then taken+=" $n"; fi
    done
    if docker network inspect "$NET" >/dev/null 2>&1; then taken+=" $NET"; fi
    [ -z "$taken" ] || fail "already there:$taken. A lab of that name is running (an earlier run's, maybe held for the owner) or another run uses the name; remove it with v2-lab-down.sh NAME=$LAB (the owner's lab only once he is done, with OWNER_DONE=1), or choose another NAME"
}

# lab_network: makes the set's network.
lab_network() {
    local id
    id=$(docker network create --label "relical.lab=$LAB" "$NET")
    LAB_MADE_N+=" $id"
}

# lab_sftp: the SFTP container that stands in for the destination (user
# u000000-sub1 with the folders of LAB_SFTP_USER, port 2222). Its port
# script is copied into the container
# before it starts, not mounted from WORK, so a held lab still starts on
# 2222 after a restart once the run that made it has deleted WORK.
lab_sftp() {
    local id
    mkdir -p "$WORK/sftp.d"
    cat > "$WORK/sftp.d/port.sh" <<'EOS'
#!/bin/sh
sed -i 's/^#\{0,1\}Port .*/Port 2222/' /etc/ssh/sshd_config
grep -q '^Port 2222' /etc/ssh/sshd_config || echo 'Port 2222' >> /etc/ssh/sshd_config
EOS
    chmod 755 "$WORK/sftp.d/port.sh"
    id=$(docker create --name "$SFTP" --label "relical.lab=$LAB" --network "$NET" --network-alias sftp.example.test \
        "$LAB_SFTP_IMAGE" "$LAB_SFTP_USER")
    LAB_MADE_C+=" $id"
    docker cp "$WORK/sftp.d" "$id:/etc/sftp.d"
    docker start "$id" >/dev/null
}

# lab_boot: refuses a set whose names are taken (lab_free), then starts
# the Plesk container and the SFTP container, waits for Plesk and installs
# openssh-client (the image ships without it). Sets PIP and BASE.
lab_boot() {
    local id
    lab_free
    lab_network
    # systemd: on a cgroup v2 host the image's documented command exits at
    # once, so the container gets the host's cgroup namespace and a
    # writable /sys/fs/cgroup.
    id=$(docker run -d --name "$P" --label "relical.lab=$LAB" --network "$NET" --hostname plesk.example.test \
        --tmpfs /run --tmpfs /run/lock --tmpfs /tmp:rw,exec,size=2g \
        --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
        "$LAB_IMAGE")
    LAB_MADE_C+=" $id"
    lab_sftp
    PIP=$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$P")
    [ -n "$PIP" ] || fail "the Plesk container has no address on $NET"
    BASE=https://$PIP:8443
    timeout 900 bash -c "until [ \"\$(curl -s -o /dev/null -w '%{http_code}' http://$PIP:8880/login_up.php)\" = 200 ]; do sleep 5; done" \
        || fail "Plesk did not answer on 8880 within 15 minutes"
    timeout 300 bash -c "until docker exec $P plesk bin subscription --list >/dev/null 2>&1; do sleep 5; done" || fail "plesk bin is not ready"
    [ "$(px 'systemctl is-system-running' || true)" != offline ] || fail "systemd is not running in the container"
    px 'command -v ssh-keygen >/dev/null || { apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq openssh-client >/dev/null; }' \
        || fail "could not install openssh-client in the Plesk container"
    ok "started $P and $SFTP; Plesk $(px 'plesk version | sed -n "s/^ *Product version: //p"') at $PIP, systemd $(px 'systemctl is-system-running' || true)"
}

# lab_data: the subscription example.test (chroot shell) with a file, a
# database with one row and the mailbox alice@example.test with one
# message; the customer cust1; the administrator's password. Sets DOM.
lab_data() {
    local ip
    ip=$(px "plesk bin ipmanage --ip_list | awk 'NR==2 {split(\$3, a, \":\"); split(a[2], b, \"/\"); print b[1]}'")
    px "plesk bin subscription --create example.test -owner admin -service-plan 'Default Domain' -ip $ip -login exampleuser -passwd 'Ex4mple-Pass-1' >/dev/null"
    px "plesk bin subscription --update example.test -shell /opt/psa/bin/chrootsh >/dev/null"
    px "plesk bin mail --create alice@example.test -passwd 'Al1ce-Pass-x' -mailbox true >/dev/null"
    px "plesk bin database --create example_wp -domain example.test -type mysql >/dev/null"
    px "plesk bin customer --create cust1 -name 'Customer One' -passwd 'Cust1-Pass-x9' -email cust1@example.test >/dev/null"
    px 'M=/var/qmail/mailnames/example.test/alice/Maildir; t=$(mktemp)
        printf "From: bob@example.test\r\nTo: alice@example.test\r\nSubject: relical test message\r\nMessage-ID: <relical-test-1@example.test>\r\n\r\nHello from the Relical Docker test.\r\n" > $t
        f="$M/cur/1761700000.M1P1.plesk.example.test,S=$(stat -c %s $t):2,S"; mv $t "$f"; chown popuser:popuser "$f"; chmod 600 "$f"'
    px 'mysql -uadmin -p"$(cat /etc/psa/.psa.shadow)" example_wp -e "CREATE TABLE posts (id INT PRIMARY KEY, title VARCHAR(100)); INSERT INTO posts VALUES (1, \"hello relical\")"'
    px 'echo "relical docker test file" > /var/www/vhosts/example.test/httpdocs/relical-test.txt; chown exampleuser:psacln /var/www/vhosts/example.test/httpdocs/relical-test.txt'
    DOM=$(px "plesk db -Ne \"select id from domains where name='example.test'\"")
    px "PSA_PASSWORD='$ADMIN_PASS' plesk bin admin --set-admin-password -passwd '' >/dev/null"
    ok "subscription example.test (id $DOM) with a file, the database example_wp and the mailbox alice@example.test; customer cust1"
}

# lab_install <zip>: installs the package as an administrator does and
# checks that Plesk put relical-root and its mod_wrapper link in place.
lab_install() {
    docker cp "$1" "$P:/root/relical.zip"
    px 'plesk bin extension -i /root/relical.zip' > "$WORK/install.txt" 2>&1 || { cat "$WORK/install.txt"; fail "installing $(basename "$1")"; }
    px 'test -x /opt/psa/admin/sbin/modules/relical/relical-root && test -L /opt/psa/admin/bin/modules/relical/relical-root' \
        || fail "Plesk did not install sbin/relical-root and its mod_wrapper link"
    px 'cd /opt/psa/admin/plib/modules/relical/bin && sed "s#  #  /usr/local/lib/relical/#" SHA256SUMS | sha256sum --quiet -c -' \
        || fail "the installed binaries do not match the package's SHA256SUMS"
}

# ---------------------------------------------------------------------------
# HTTP sessions, made with `plesk login` (the secret is single use).

# login_secret <plesk user>: a fresh secret of `plesk login`.
login_secret() { px "plesk login $1" | head -n 1 | sed 's/.*secret=//'; }
# login_link <plesk user> [<path>]: a login link at the container's
# address; with <path>, Plesk opens that page after logging in.
login_link() {
    printf '%s/login?secret=%s' "$BASE" "$(login_secret "$1")"
    if [ -n "${2:-}" ]; then printf '&success_redirect_url=%s' "$(jq -rn --arg p "$2" '$p|@uri')"; fi
}
# module_record: Plesk's own record of the installed extension, as
# "<id><TAB><version><TAB><release>" (release is a reserved word in SQL).
module_record() { px "plesk db -Ne 'select id, version, \`release\` from Modules where name=\"relical\"'"; }
login() { # login <plesk user> <cookie name>
    local secret
    secret=$(login_secret "$1")
    rm -f "$COOKIES/$2"
    curl -sk -c "$COOKIES/$2" -b "$COOKIES/$2" -o /dev/null "$BASE/login?secret=$secret"
}
# get <cookie> <path> <out file>: prints the HTTP code. A page answered
# with a 200 is checked (screen_check) and kept in $WORK/pages.tsv as
# "<route><TAB><cookie><TAB><file>" for screen_nocover.
get() {
    local l code
    l=$(plog_lines)
    code=$(curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -o "$3" -w '%{http_code}' "$BASE$2")
    plog_screen "$l" "GET $2" "$3"
    if [ "$code" = 200 ]; then
        screen_check "$2" "$3"
        printf '%s\t%s\t%s\n' "$(screen_route "$2")" "$1" "$3" >> "$WORK/pages.tsv"
    fi
    printf '%s' "$code"
}
# page_token <page>: Plesk's forgery token as a browser posts it: the
# first form field that carries one, or else the page's own (the meta tag
# a page's script copies into a field that the server left empty).
page_token() {
    local t
    t=$(grep -o 'name="forgery_protection_token" value="[0-9a-f]\{32\}"' "$1" | head -n 1 | grep -o '[0-9a-f]\{32\}') || t=
    if [ -z "$t" ]; then
        t=$(grep -o '<meta [^>]*name="forgery_protection_token"[^>]*content="[0-9a-f]\{32\}"' "$1" | head -n 1 | grep -o 'content="[0-9a-f]\{32\}"' | grep -o '[0-9a-f]\{32\}') || t=
    fi
    printf '%s' "$t"
}
post() { # post <cookie> <path> <form page> <fields>; prints the JSON answer
    local token l
    token=$(page_token "$3")
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -H 'X-Requested-With: XMLHttpRequest' \
        --data "forgery_protection_token=$token&$4" "$BASE$2"
    plog_screen "$l" "POST $2"
}
postForm() { # postForm <cookie> <path> <form page> <field=value>...: each field url-encoded
    local c=$1 path=$2 page=$3 token f l
    shift 3
    token=$(page_token "$page")
    local args=(--data-urlencode "forgery_protection_token=$token")
    for f in "$@"; do args+=(--data-urlencode "$f"); done
    l=$(plog_lines)
    curl -sk -b "$COOKIES/$c" -c "$COOKIES/$c" -H 'X-Requested-With: XMLHttpRequest' "${args[@]}" "$BASE$path"
    plog_screen "$l" "POST $path"
}

# ---------------------------------------------------------------------------
# The 0.3.0 destination.

# The 0.3.0 settings form: the whole server to the SFTP container.
FORM030='scope=all&sftp_host=sftp.example.test&sftp_port=2222&sftp_user=u000000-sub1&sftp_path=relical&retention_daily=14&retention_weekly=8&retention_monthly=12&backup_time=02:15&limit_upload_kib=0&hidden='

# lab_destination_030: saves the 0.3.0 destination through the 0.3.0
# settings form, pins the SFTP container's host key, authorises the
# server's key there and runs the connection probe.
lab_destination_030() {
    local fp pub
    login admin admin
    # The 0.3.0 package's first page is the as-built 0.3.0 settings page.
    [ "$(SCREEN_030=1 get admin /modules/relical/index.php "$WORK/admin030.html")" = 200 ] || fail "the 0.3.0 settings page"
    post admin /modules/relical/index.php/index/index "$WORK/admin030.html" "$FORM030" | grep -q '"redirect":"\\/modules\\/relical\\/"' \
        || fail "saving the 0.3.0 settings did not redirect"
    [ "$(px 'stat -c %a:%U /etc/relical/config.json')" = 600:root ] || fail "config.json is not 0600 root"
    px 'plesk bin extension --exec relical hostkey.php scan' > "$WORK/scan.json"
    fp=$(sed -n 's/.*"fingerprint":"\([^"]*\)".*/\1/p' "$WORK/scan.json")
    [ "$fp" = "$(docker exec "$SFTP" ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub | awk '{print $2}')" ] || fail "scanned fingerprint '$fp' differs from the server's"
    px "plesk bin extension --exec relical hostkey.php trust $fp" | grep -q '"ok":true' || fail "trusting the scanned key"
    pub=$(px 'cat /etc/relical/ssh/id_ed25519.pub')
    docker exec "$SFTP" sh -c "mkdir -p /home/u000000-sub1/.ssh && echo '$pub' > /home/u000000-sub1/.ssh/authorized_keys && chown -R 1001:1001 /home/u000000-sub1/.ssh && chmod 700 /home/u000000-sub1/.ssh && chmod 600 /home/u000000-sub1/.ssh/authorized_keys"
    px 'plesk bin extension --exec relical probe.php' | grep -q '"ok":true' || fail "the connection probe"
}

# snap <unit> <backup output>: the short id of the unit's snapshot.
snap() { sed -n "/\"unit\": \"$1\"/,/\"snapshot\"/s/.*\"snapshot\": \"\([0-9a-f]*\)\".*/\1/p" "$2" | head -n 1 | cut -c1-8; }
# snap_id <unit> <backup output>: snap, failing unless it is a short id
# (eight hex digits): an empty id would match every line of `listed`.
snap_id() {
    local id
    id=$(snap "$1" "$2")
    [[ $id =~ ^[0-9a-f]{8}$ ]] || fail "no snapshot id for the unit $1 in $(basename "$2") ('$id')"
    printf '%s\n' "$id"
}
# listed <unit>: the full ids `snapshots --subscription example.test
# --unit <unit>` lists, one per line.
listed() { px "$R snapshots --subscription example.test --unit $1" | grep -o '"id": *"[0-9a-f]*"' | grep -o '[0-9a-f]\{8,\}'; }

# ---------------------------------------------------------------------------
# The 0.3.0 server with a job (v2-lab.sh, regression part).

# retained030 <snapshots JSON file>: the ids, sorted, that the 0.3.0
# retention (Daily 14, Weekly 8, Monthly 12) keeps of 0.3.0 copies all
# made on one day: of each unit (the same tags, in any order) the newest,
# the day's last, and the oldest, which restic 0.19 keeps for a count it
# cannot fill. Fails when the copies were made on more than one day,
# where this is not the rule.
retained030() {
    jq -er 'if (map(.time[:10]) | unique | length) > 1 then error("the copies were made on more than one day")
        else group_by(.tags | sort) | map(sort_by(.time) | if length > 2 then [first, last] else . end) | flatten | .[].id end' "$1" \
        | LC_ALL=C sort
}

# report030 <report JSON file>: the 0.3.0 part of `relical report` as it
# is compared before and after a job is added: the counts, each row's
# subscription, unit, result and error, the renamed, skipped, warning and
# critical lines and the archives' states. The jobs part, the times and
# the sizes are left out.
report030() {
    jq -Se '{subscriptions, ok, failed, skipped_rows, renamed, skipped, warnings, critical,
        rows: [.rows[]? | {subscription, unit, ok, error}],
        archives: [.archives[]? | {domain, subscription, archive, state, ok}]}' "$1"
}

# timer_calendars: on stdin what units030 prints (unit file hashes,
# `systemctl show -p TimersCalendar` and `-p DropInPaths`); on stdout the
# same without each calendar's next_elapse, the next time the timer
# fires, which moves on whenever the timer fires during a run.
timer_calendars() { sed -E 's/ ; next_elapse=[^}]*}/ }/'; }

# form_value <page> <field>: the value the form would send for the input
# named <field> on a Plesk form page (of a radio button or a checkbox,
# the checked one's), whatever the order of its attributes; nothing when
# the page has no such input, or none of them is checked. A Plesk tick
# is a hidden input "0" and then the checkbox of the same name: the form
# sends both and the server reads the last, so a ticked checkbox wins
# over the hidden value before it, and an unticked one leaves it.
form_value() {
    perl -0ne 'my $v; while (/<input\b([^>]*)>/g) { my $a = $1; next unless $a =~ /\sname="\Q'"$2"'\E"/; my $t = $a =~ /\stype="(radio|checkbox)"/ ? $1 : ""; next if $t ne "" && $a !~ /\schecked\b/; my ($x) = $a =~ /\svalue="([^"]*)"/; if ($t ne "") { $v = $x; last } $v //= $x; } print $v if defined $v' "$1"
}

# status_row <page> <subscription>: the row of the 0.3.0 settings page's
# status table whose first cell is <subscription>, as its cells' text
# joined with " | " (spaces folded); nothing when there is no such row.
status_row() {
    perl -0ne 'my $s = "'"$2"'"; while (m{<tr\b[^>]*>(.*?)</tr>}gs) { my @c = map { my $t = $_; $t =~ s/<[^>]*>/ /g; $t =~ s/\s+/ /g; $t =~ s/^ | $//g; $t } ($1 =~ m{<td\b[^>]*>(.*?)</td>}gs); next unless @c && $c[0] eq $s; print join(" | ", grep { $_ ne "" } @c); last }' "$1"
}

# ---------------------------------------------------------------------------
# The jobs timer and the run log (v2-lab.sh, slice 2).

# lab_slot <now> <next elapse>: for a job that the jobs timer's next
# elapse must start, the slot (seconds since the epoch): the first whole
# minute at least 60 seconds after <now>. Prints nothing and fails when
# the elapse is under two minutes away (the check waits for it to pass
# first), so the slot always falls before the elapse and after the save.
lab_slot() {
    local now=$1 elapse=$2 slot
    [[ $now =~ ^[0-9]+$ && $elapse =~ ^[0-9]+$ ]] || return 1
    slot=$(((now + 60 + 59) / 60 * 60))
    [ $((elapse - now)) -ge 120 ] && [ "$slot" -le "$elapse" ] || return 1
    printf '%s\n' "$slot"
}

# The run log's start line of a backup --due pass (its args are the
# command line: -config <file> backup --due; a job's start inside a pass
# has the args --job <id>, a Run now's its command line), the note a pass writes
# when it starts a job, and the notes of a wait for a place (contract
# 0.4.0, "backup --due" and "Jobs at once").
# shellcheck disable=SC2016
LOG_JQ_DEFS='
def passes: [.[] | select(.event == "start" and .command == "backup" and ((.args // []) | index("--due")) != null) | .pid];
def jobargs($j): (.args // []) as $a | any(range(0; ($a | length) - 1); $a[.] == "--job" and $a[. + 1] == $j);
def starts($j): [.[] | select(.event == "start" and .command == "backup" and jobargs($j))];
def started($j): [.[] | select(.event == "note" and (.result | type) == "string" and (.result | startswith("job " + $j + " started, due at ")))];
def place_notes: [.[] | select(.event == "note" and (.result | type) == "string" and (.result | test("a free place|has a free place")))];
'

# log_due_start <job>: on stdin the run log's lines. Succeeds when <job>
# was started by a backup --due pass and by nothing else: a note "job
# <job> started, due at <slot>", start lines of backup --job <job>, and
# each of them written by a pass (its pid is the pid of a start line of
# backup --due), so none by Run now, which runs in a process of its own.
# Prints "<note time>TAB<slot>" of the first such note; on a fault, the
# reason on stderr.
log_due_start() {
    jq -sr --arg j "$1" "$LOG_JQ_DEFS"'
        passes as $p | starts($j) as $s | started($j) as $n
        | if ($s | length) == 0 then error("no start line of backup --job " + $j)
          elif any($s[]; .pid as $x | $p | index($x) == null) then error("a start line of backup --job " + $j + " was not written by a backup --due pass (pids of the passes: \($p), of the starts: \([$s[].pid]))")
          elif ($n | length) == 0 then error("no note \"job " + $j + " started, due at ...\"")
          else "\($n[0].time)\t\($n[0].result | ltrimstr("job " + $j + " started, due at "))" end'
}

# log_starts <job>: on stdin the run log's lines; prints how many start
# lines of backup --job <job> and notes "job <job> started" they hold
# (0 when the job was not started).
log_starts() {
    jq -sr --arg j "$1" "$LOG_JQ_DEFS"'(starts($j) | length) + (started($j) | length)'
}

# log_waits_for <waiter command> <waiter job> <holder command> <holder
# job, or "" for a 0.3.0 run> <holder action> <subscription> <destination>:
# on stdin the run log's lines. Succeeds when the waiter waited for the
# repository the holder held and got it only after the holder was done:
# the waiter's note "waiting for the repository of <subscription> at
# <destination>" (contract 0.4.0, "The repository lock"), its note "the
# repository of ... is free after ..." and its results all after the
# holder's last result of <holder action> for the subscription; every
# result of the waiter and of the holder OK; and no note of a wait for a
# place (both took a place, or the holder none, and two were free).
# Prints the waiter's "is free after" note; on a fault, the reason on
# stderr.
log_waits_for() {
    jq -sr --arg wc "$1" --arg wj "$2" --arg hc "$3" --arg hj "$4" --arg ha "$5" --arg s "$6" --arg d "$7" "$LOG_JQ_DEFS"'
        def at(f): [to_entries[] | select(.value | f) | .key];
        def ofjob($j): if $j == "" then (.result.job // "") == "" else .result.job == $j end;
        ("waiting for the repository of " + $s + " at " + $d) as $wait
        | ("the repository of " + $s + " at " + $d + " is free after ") as $free
        | at(.event == "note" and .command == $wc and .result == $wait) as $w
        | at(.event == "note" and .command == $wc and (.result | type) == "string" and (.result | startswith($free))) as $f
        | at(.event == "result" and .command == $wc and (.result | type) == "object" and ofjob($wj)) as $wr
        | at(.event == "result" and .command == $hc and (.result | type) == "object" and ofjob($hj)) as $hr
        | at(.event == "result" and .command == $hc and (.result | type) == "object" and ofjob($hj) and .result.action == $ha and .result.subscription == $s) as $h
        | . as $l
        | if ($w | length) == 0 then error("the " + $wc + " run of " + (if $wj == "" then "0.3.0" else $wj end) + " wrote no note \"" + $wait + "\": it did not wait")
          elif ($h | length) == 0 then error("no " + $ha + " result of the " + $hc + " run for " + $s)
          elif ($f | length) == 0 then error("no note \"" + $free + "...\" after the wait")
          elif $f[0] < $h[-1] then error("the wait ended before the holder'"'"'s last " + $ha + " result for " + $s)
          elif ($wr | length) == 0 then error("the waiting run has no result")
          elif $wr[0] < $h[-1] then error("a result of the waiting run comes before the holder'"'"'s last " + $ha + " result")
          elif any(($wr + $hr)[]; $l[.].result.ok != true) then error("a result is not OK: \([($wr + $hr)[] | $l[.].result | select(.ok != true)])")
          elif (place_notes | length) > 0 then error("a note of a wait for a place: \([place_notes[].result])")
          else $l[$f[0]].result end'
}

# fact_try <what> <allowed|refused> <command> [<reason>]: runs the
# command in the Plesk container, prints what Plesk did, and fails when
# that is not the outcome TEST-PLAN.md records; with <reason>, a refusal
# counts only when Plesk's output contains it (a refusal for another
# reason, such as a changed option, is not the lab fact).
fact_try() {
    local out got
    if out=$(px "$3" 2>&1); then got=allowed; else got=refused; fi
    printf 'fact: %s is %s%s\n' "$1" "$got" "$([ "$got" = refused ] && printf ': %s' "$(tr '\n' ' ' <<<"$out")")"
    [ "$got" = "$2" ] || fail "$1 is $got, but TEST-PLAN.md records it as $2: the lab fact needs a new look"
    if [ "$got" = refused ] && [ -n "${4:-}" ] && ! grep -qF -- "$4" <<<"$out"; then
        fail "$1 was refused, but not for the reason TEST-PLAN.md records ('$4'): $out"
    fi
}

# ---------------------------------------------------------------------------
# Plans, add-on plans and the switch (slice 4).
#
# What an administrator and a billing system do to a subscription's
# permissions: a service plan, an add-on plan, a Relical permission ticked
# on either, the add-on plan attached to and removed from a subscription,
# a subscription locked and then unlocked and synced, a subscription given
# to another customer. Making plans and ticking permissions use plesk bin
# (docs/research/2026-11-12-interface-billing.md:217-223); attaching,
# removing and reading the switch use the XML API, the calls a billing
# system makes. A permission is the extension's key (relical_restore,
# relical_backup); Plesk names it ext_permission_relical_<key>. Every
# helper fails the run on any error and prints nothing else, apart from
# addon_guid and sub_permission, which print what they read.

# lab_word <what> <value>: fails unless <value> is a plain name (ASCII
# letters, digits, space, dot, dash and underscore), which goes into a px
# string or an XML packet as it is. The classes are spelt out: a range
# such as a-z can take accented letters in some locales.
lab_word() {
    [[ $2 =~ ^[ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789\ ._-]+$ ]] || fail "$1 '$2' is not a plain name (letters, digits, space, dot, dash and underscore)"
}
# lab_perm <permission> [<value>]: fails unless <permission> is an
# extension key (lower-case letters, digits, underscore) and <value>, when
# given, true or false.
lab_perm() {
    [[ $1 =~ ^[abcdefghijklmnopqrstuvwxyz0123456789_]+$ ]] || fail "permission '$1' is not an extension key (lower-case letters, digits and underscore)"
    [ $# -lt 2 ] || [ "$2" = true ] || [ "$2" = false ] || fail "the value '$2' of permission $1 is not true or false"
}
# lab_bin <command>: runs a plesk bin command in the Plesk container,
# fails the run with Plesk's output when it fails, prints nothing.
lab_bin() {
    local out
    out=$(px "$1" 2>&1) || fail "$1: $(tr '\n' ' ' <<<"$out")"
}

# plan_make <name>: a service plan of the administrator.
plan_make() {
    lab_word "service plan" "$1"
    lab_bin "plesk bin service_plan --create '$1'"
}
# addon_make <name>: an add-on plan of the administrator.
addon_make() {
    lab_word "add-on plan" "$1"
    lab_bin "plesk bin service_plan_addon --create '$1'"
}
# plan_permission plan|addon <name> <permission> true|false: ticks or
# clears a Relical permission on a service plan or an add-on plan.
plan_permission() {
    local util
    case $1 in
        plan) util=service_plan ;;
        addon) util=service_plan_addon ;;
        *) fail "plan_permission: '$1' is not plan or addon" ;;
    esac
    lab_word "$1" "$2"
    lab_perm "$3" "$4"
    lab_bin "plesk bin $util -u '$2' -ext_permission_relical_$3 $4"
}
# addon_guid <name>: prints the GUID of the one add-on plan of that name;
# fails when there is none or more than one.
addon_guid() {
    local out
    lab_word "add-on plan" "$1"
    xmlapi addon-guid "<service-plan-addon><get><filter><name>$1</name></filter></get></service-plan-addon>"
    out=$(perl -0777 -ne '
        my (@g, @e);
        for my $r (m{<result>(.*?)</result>}sg) {
            my ($s) = $r =~ m{<status>(.*?)</status>}s;
            if (defined $s && $s eq "ok") { my ($g) = $r =~ m{<guid>([^<]+)</guid>}; push @g, $g if defined $g; }
        }
        while (m{<errcode>(.*?)</errcode>\s*<errtext>(.*?)</errtext>}sg) { push @e, "errcode $1: $2"; }
        if (@g == 1) { print $g[0]; exit 0; }
        print @g ? scalar(@g) . " add-on plans (" . join(", ", @g) . ")" : "none" . (@e ? " (" . join("; ", @e) . ")" : "");
        exit 1;
    ' "$WORK/xml-addon-guid-response.xml") || fail "addon_guid: Plesk gives the add-on plan '$1' $out, not one GUID"
    printf '%s\n' "$out"
}
# addon_attach <subscription> <add-on plan>: attaches the add-on plan to
# the subscription, as a billing system does.
addon_attach() {
    local guid
    lab_word subscription "$1"
    guid=$(addon_guid "$2") || exit 1
    xmlapi addon-attach "<webspace><add-subscription><filter><name>$1</name></filter><plan-guid>$guid</plan-guid></add-subscription></webspace>"
    xml_status "$WORK/xml-addon-attach-response.xml"
}
# addon_detach <subscription> <add-on plan>: removes the add-on plan from
# the subscription.
addon_detach() {
    local guid
    lab_word subscription "$1"
    guid=$(addon_guid "$2") || exit 1
    xmlapi addon-detach "<webspace><remove-subscription><filter><name>$1</name></filter><plan-guid>$guid</plan-guid></remove-subscription></webspace>"
    xml_status "$WORK/xml-addon-detach-response.xml"
}
# sub_permission <subscription> <permission>: prints true or false, the
# value Plesk gives the subscription for the permission (its plans'
# value, or its own when it is locked), read with webspace get.
sub_permission() {
    local out
    lab_word subscription "$1"
    lab_perm "$2"
    xmlapi sub-permission "<webspace><get><filter><name>$1</name></filter><dataset><permissions/></dataset></get></webspace>"
    xml_status "$WORK/xml-sub-permission-response.xml"
    out=$(perl -0777 -ne '
        my $p = "ext_permission_relical_" . $ARGV[0];
        my @v = m{<permission>\s*<name>\Q$p\E</name>\s*<value>([^<]*)</value>\s*</permission>}sg;
        if (@v == 1 && $v[0] =~ /\A(?:true|false)\z/) { print $v[0]; exit 0; }
        print @v ? "the values " . join(", ", @v) : "no such permission";
        exit 1;
    ' "$WORK/xml-sub-permission-response.xml" "$2") || fail "sub_permission: Plesk gives $1 $out for ext_permission_relical_$2"
    printf '%s\n' "$out"
}
# sub_lock <subscription> <permission> true|false: sets the subscription's
# own value, which locks it (Plesk then no longer follows its plans).
sub_lock() {
    lab_word subscription "$1"
    lab_perm "$2" "$3"
    lab_bin "plesk bin subscription_settings --update '$1' -ext_permission_relical_$2 $3"
}
# sub_unlock_sync <subscription>: unlocks the subscription and syncs it
# with its plans again.
sub_unlock_sync() {
    lab_word subscription "$1"
    lab_bin "plesk bin subscription --unlock-subscription '$1'"
    lab_bin "plesk bin subscription --sync-subscription '$1'"
}
# sub_owner <subscription> <login>: gives the subscription to another
# customer (or back to admin). Its GUID does not change.
sub_owner() {
    lab_word subscription "$1"
    lab_word login "$2"
    lab_bin "plesk bin subscription --change-owner '$1' -owner '$2'"
}

# The inventory state the extension keeps (contract 0.4.0, "Which
# subscriptions a job takes: job-members.json"): each job's list, with
# the time each member was first missed. A member leaves a job only when
# two inventories at least an hour apart miss it (rule 4).
INV_STATE=/var/lib/relical/job-members.json
# INV_BACK_PL: the program that sets the state back an hour. It takes the
# exclusive flock of job-members.lock beside the file, as the inventory
# does, and holds it from the read to the rename; reads the file strictly
# as JobMembers writes it (four-space indented, exactly version, jobs,
# members, name, locked and missed); moves every missed time 3600 s back
# in the same form; writes a temporary file beside it and renames it over
# the old one with the old mode and owner. Only modules perl-base ships
# (strict, warnings, POSIX, Fcntl), no comment and no single quote: it
# is pasted as one line inside single quotes.
INV_BACK_PL='use strict; use warnings; use POSIX qw(strftime mktime tzset); use Fcntl qw(:flock O_RDWR O_CREAT O_WRONLY O_EXCL O_NOFOLLOW);
my $f = shift @ARGV;
sub unchanged { print "The inventory state was not changed: $_[0].\n"; exit 1; }
sub none_yet { print "Relical has no inventory state yet: nothing to set back.\n"; exit 0; }
unchanged("no state file was named") unless defined $f && length $f;
unchanged("$f is a symbolic link") if -l $f;
none_yet() unless -e $f;
(my $d = $f) =~ s{/[^/]*\z}{};
$d = "." if $d eq $f;
$d = "/" if $d eq "";
my $lk = "$d/job-members.lock";
sysopen(my $L, $lk, O_RDWR | O_CREAT | O_NOFOLLOW, 0600) or unchanged("the lock file $lk cannot be opened ($!)");
flock($L, LOCK_EX) or unchanged("the lock file $lk cannot be locked ($!)");
unchanged("$f is a symbolic link") if -l $f;
none_yet() unless -e $f;
my @st = stat $f;
unchanged("$f cannot be read ($!)") unless @st;
open(my $F, "<", $f) or unchanged("$f cannot be read ($!)");
my $t = do { local $/; <$F> };
close $F;
unchanged("$f cannot be read") unless defined $t;
my $str = qr/"(?:[^"\\\x00-\x1f]|\\["\\\/bfnrt]|\\u[0-9a-fA-F]{4})*"/;
my $mem = qr/ {16}"[0-9a-f][0-9a-f-]{7,63}": \{\n {20}"name": $str,\n {20}"locked": (?:true|false|null),\n {20}"missed": (?:null|"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z")\n {16}\}/;
my $mems = qr/(?:\{\}|\{\n$mem(?:,\n$mem)*\n {12}\})/;
my $job = qr/ {8}"j[a-z0-9-]{1,31}": \{\n {12}"members": $mems\n {8}\}/;
my $jobs = qr/(?:\{\}|\{\n$job(?:,\n$job)*\n {4}\})/;
$t =~ /\A\{\n {4}"version": 1,\n {4}"jobs": $jobs\n\}\n\z/ or unchanged("$f is not the shape Relical writes (version 1, jobs, members with name, locked and missed)");
$ENV{TZ} = "UTC";
tzset();
my $n = 0;
$t =~ s{^( {20}"missed": ")([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(Z")$}{my ($pre, $y, $mo, $dd, $h, $mi, $s, $z) = ($1, $2, $3, $4, $5, $6, $7, $8); my $was = "$y-$mo-${dd}T$h:$mi:${s}Z"; my $e = mktime($s, $mi, $h, $dd, $mo - 1, $y - 1900); unchanged("the time $was in $f is not a real UTC time") unless defined $e && strftime("%Y-%m-%dT%H:%M:%SZ", gmtime $e) eq $was; $n++; $pre . strftime("%Y-%m-%dT%H:%M:%S", gmtime($e - 3600)) . $z}gme;
if ($n > 0) {
my $tmp = "$f.inv-back.$$";
sysopen(my $T, $tmp, O_WRONLY | O_CREAT | O_EXCL | O_NOFOLLOW, 0600) or unchanged("$tmp cannot be made ($!)");
unless ((print {$T} $t) && close($T) && chown($st[4], $st[5], $tmp) && chmod($st[2] & 07777, $tmp) && rename($tmp, $f)) { my $why = "$!"; unlink $tmp; unchanged("$f cannot be saved ($why)"); }
}
print "Relical\x27s inventory state is set back one hour: $n times moved.\n";'

# inv_back_cmd <Plesk container>: prints the one line a person pastes on
# the workstation to set the lab's inventory state back an hour, so a
# subscription that left a job can be seen leave without waiting:
#   docker exec <container> perl -e '<INV_BACK_PL>' <INV_STATE>
# It prints "Relical's inventory state is set back one hour: <n> times
# moved." when it worked, "Relical has no inventory state yet: nothing
# to set back." without a state file, and "The inventory state was not
# changed: <reason>." (exit 1) when the file is not what the extension
# writes. Only a lab's Plesk container (relical-v2-*-plesk) is taken.
inv_back_cmd() {
    [[ $1 =~ ^relical-v2-[abcdefghijklmnopqrstuvwxyz0123456789-]+-plesk$ ]] || fail "inv_back_cmd: '$1' is not a lab's Plesk container (relical-v2-<name>-plesk)"
    [[ $INV_STATE =~ ^/[ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789/._-]+$ ]] || fail "inv_back_cmd: the state file '$INV_STATE' is not a plain path"
    printf "docker exec %s perl -e '%s' %s\n" "$1" "$(printf '%s' "$INV_BACK_PL" | tr '\n' ' ')" "$INV_STATE"
}
# inv_back: runs the very line inv_back_cmd prints for the lab's Plesk
# container $P, prints its line, and fails the run when it did not work.
inv_back() {
    local line out
    line=$(inv_back_cmd "$P") || exit 1
    out=$(eval "$line" 2>&1) || fail "inv_back: $out"
    printf '%s\n' "$out"
}
