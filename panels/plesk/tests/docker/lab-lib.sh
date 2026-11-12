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

# ---------------------------------------------------------------------------
# The screens the slice 2 fix pass changed (task S2-F4; TEST-PLAN.md, "v2
# slice 2: the fix pass"). perl -e "$FIX_PL" <check> <file> [<arg>]
# prints one line per fault and nothing when the page passes:
#   tabs      the tab bar Plesk draws (Jsw.bar.Tabs, lab fact 4) reads
#             Overview, Destinations, Jobs, in that order
#   empty     Overview with nothing set up reads "Add a destination, then
#             a job." and not "Relical is installed"
#   installed the page does not say "Relical is installed" (the whole
#             page, so also a Plesk page without extension content)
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
# shellcheck disable=SC2016
FIX_PL='
use strict;
use warnings;
use JSON::PP;
my ($check, $file, $arg) = @ARGV;
open(my $fh, "<", $file) or die "cannot read $file\n";
my $html = do { local $/; <$fh> };
if ($check eq "installed") {
    print "the page says \"Relical is installed\"\n" if index($html, "Relical is installed") >= 0;
    exit 0;
}
my ($c) = $html =~ m{<template\s+id="gen-id-[^"]*"\s*>(.*?)</template>}s;
if (!defined $c) { print "no extension content (no <template id=\"gen-id-...\">)\n"; exit 0; }
sub unesc { my ($s) = @_; $s =~ s/&quot;/"/g; $s =~ s/&#0*39;/\x27/g; $s =~ s/&lt;/</g; $s =~ s/&gt;/>/g; $s =~ s/&amp;/&/g; return $s; }
if ($check eq "tabs") {
    my ($js) = $html =~ m{new Jsw\.bar\.Tabs\((.*?)</script>}s;
    if (!defined $js) { print "no tab bar (no Jsw.bar.Tabs)\n"; exit 0; }
    my @t = $js =~ /"containerCls":"[^"]*","title":"([^"]*)"/g;
    my $got = join(", ", @t);
    print "the tabs read \"$got\", not \"Overview, Destinations, Jobs\"\n" if $got ne "Overview, Destinations, Jobs";
} elsif ($check eq "empty") {
    print "Overview does not read \"Add a destination, then a job.\"\n" if index($c, "Add a destination, then a job.") < 0;
    print "Overview says \"Relical is installed\"\n" if index($c, "Relical is installed") >= 0;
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
    my ($cfg) = $c =~ m{<div\b[^>]*\sid="relical-dest"[^>]*\sdata-config="([^"]*)"};
    my $d = defined $cfg ? eval { decode_json(unesc($cfg)) } : undef;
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
# u000000-sub1, port 2222). Its port script is copied into the container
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
        "$LAB_SFTP_IMAGE" 'u000000-sub1::1001:1001:relical')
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
get() { # get <cookie> <path> <out file>; prints the HTTP code
    local l code
    l=$(plog_lines)
    code=$(curl -sk -b "$COOKIES/$1" -c "$COOKIES/$1" -o "$3" -w '%{http_code}' "$BASE$2")
    plog_screen "$l" "GET $2" "$3"
    if [ "$code" = 200 ]; then screen_check "$2" "$3"; fi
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
# the page has no such input, or none of them is checked.
form_value() {
    perl -0ne 'while (/<input\b([^>]*)>/g) { my $a = $1; next unless $a =~ /\sname="\Q'"$2"'\E"/; next if $a =~ /\stype="(radio|checkbox)"/ && $a !~ /\schecked\b/; print $1 if $a =~ /\svalue="([^"]*)"/; last }' "$1"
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
