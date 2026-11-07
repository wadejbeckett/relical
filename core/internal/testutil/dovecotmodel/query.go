package dovecotmodel

import (
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
)

// A search query, as doveadm reads it from its arguments (lab Q4, Q5,
// I2 1-6): keys ANDed in sequence, groups in parentheses, NOT before a
// key, and OR between the members of a group. OR may not be mixed with
// AND in one list ("Use parenthesis when mixing ANDs and ORs", exit 75).

// queryError is a malformed query: doveadm's "Fatal:" with exit 75.
type queryError struct{ msg string }

func (e *queryError) Error() string { return e.msg }

// notModelled is a valid form the model does not implement: exit 99.
type notModelled struct{ what string }

func (e *notModelled) Error() string { return "fake doveadm: " + e.what + " is not modelled" }

type node interface {
	match(f *Folder, m *Message, c *evalCtx) bool
}

type andNode []node
type orNode []node
type notNode struct{ n node }

type keyNode struct {
	key  string
	arg  string
	set  []uidRange
	date int64 // unix seconds
}

type uidRange struct{ lo, hi uint32 } // hi 0 = "*"

type evalCtx struct {
	keywords []string
	// rawNames: "mailbox" matches the unprefixed source folder names of
	// an import ("Sent", "Work*"), not live names under the prefix (lab Q7).
	rawNames bool
}

func (a andNode) match(f *Folder, m *Message, c *evalCtx) bool {
	for _, n := range a {
		if !n.match(f, m, c) {
			return false
		}
	}
	return true
}

func (o orNode) match(f *Folder, m *Message, c *evalCtx) bool {
	for _, n := range o {
		if n.match(f, m, c) {
			return true
		}
	}
	return false
}

func (n notNode) match(f *Folder, m *Message, c *evalCtx) bool { return !n.n.match(f, m, c) }

func hasFlag(m *Message, letter byte) bool { return strings.IndexByte(m.Flags, letter) >= 0 }

func (k keyNode) match(f *Folder, m *Message, c *evalCtx) bool {
	switch k.key {
	case "all":
		return true
	case "mailbox":
		if c.rawNames {
			return glob(k.arg, f.Name) || k.arg == f.Name
		}
		return MaskMatch(k.arg, f.Name)
	case "mailbox-guid":
		return f.GUID != "" && k.arg == f.GUID
	case "uid":
		for _, r := range k.set {
			lo, hi := r.lo, r.hi
			if hi != 0 && hi < lo {
				lo, hi = hi, lo
			}
			if m.UID >= lo && (hi == 0 || m.UID <= hi) {
				return true
			}
		}
		return false
	case "guid":
		return m.MsgGUID() == k.arg
	case "before":
		return m.Received < k.date
	case "since":
		return m.Received >= k.date
	case "on":
		return m.Received >= k.date && m.Received < k.date+86400
	case "savedbefore":
		return m.Saved < k.date
	case "savedsince":
		return m.Saved >= k.date
	case "flagged":
		return hasFlag(m, 'F')
	case "unflagged":
		return !hasFlag(m, 'F')
	case "seen":
		return hasFlag(m, 'S')
	case "unseen":
		return !hasFlag(m, 'S')
	case "answered":
		return hasFlag(m, 'R')
	case "unanswered":
		return !hasFlag(m, 'R')
	case "deleted":
		return hasFlag(m, 'T')
	case "undeleted":
		return !hasFlag(m, 'T')
	case "draft":
		return hasFlag(m, 'D')
	case "undraft":
		return !hasFlag(m, 'D')
	case "keyword", "unkeyword":
		has := false
		for _, kw := range keywordsOf(m.Flags, c.keywords) {
			if strings.EqualFold(kw, k.arg) {
				has = true
			}
		}
		return has == (k.key == "keyword")
	}
	return false
}

var flagKeys = map[string]bool{
	"all": true, "flagged": true, "unflagged": true, "seen": true, "unseen": true, "answered": true,
	"unanswered": true, "deleted": true, "undeleted": true, "draft": true, "undraft": true,
}

var argKeys = map[string]bool{
	"mailbox": true, "mailbox-guid": true, "uid": true, "guid": true, "before": true, "since": true, "on": true,
	"savedbefore": true, "savedsince": true, "keyword": true, "unkeyword": true,
}

var unmodelledKeys = map[string]bool{
	"larger": true, "smaller": true, "subject": true, "from": true, "to": true, "cc": true, "bcc": true,
	"body": true, "text": true, "header": true, "sentbefore": true, "sentsince": true, "senton": true,
	"savedon": true, "recent": true, "new": true, "old": true, "modseq": true, "mailbox-guid-list": true,
	"oldestonly": true, "older": true, "younger": true, "x-mailbox": true,
}

type parser struct {
	toks []string
	i    int
	now  time.Time
	utc  bool // 2.4 reads day dates in UTC, 2.3 in local time (lab Q4)
}

// ParseQuery parses a doveadm search query.
func ParseQuery(toks []string, now time.Time, utcDays bool) (node, error) {
	if len(toks) == 0 {
		return nil, &queryError{"Missing search query"}
	}
	p := &parser{toks: toks, now: now, utc: utcDays}
	n, err := p.list(false)
	if err != nil {
		return nil, err
	}
	if p.i < len(p.toks) {
		return nil, &queryError{"Unexpected ')'"}
	}
	return n, nil
}

func (p *parser) list(inGroup bool) (node, error) {
	var items []node
	ors, ands := 0, 0
	lastWasItem := false
	for p.i < len(p.toks) {
		t := p.toks[p.i]
		if t == ")" {
			if !inGroup {
				return nil, &queryError{"Unexpected ')'"}
			}
			break
		}
		if strings.EqualFold(t, "OR") {
			if !lastWasItem {
				return nil, &queryError{"Use parenthesis when mixing ANDs and ORs"}
			}
			ors++
			p.i++
			lastWasItem = false
			continue
		}
		if lastWasItem {
			ands++
		}
		n, err := p.item()
		if err != nil {
			return nil, err
		}
		items = append(items, n)
		lastWasItem = true
	}
	if ors > 0 && (ands > 0 || !lastWasItem) {
		return nil, &queryError{"Use parenthesis when mixing ANDs and ORs"}
	}
	if len(items) == 0 {
		return nil, &queryError{"Empty search query"}
	}
	if ors > 0 {
		return orNode(items), nil
	}
	return andNode(items), nil
}

func (p *parser) item() (node, error) {
	t := p.toks[p.i]
	p.i++
	if t == "(" {
		n, err := p.list(true)
		if err != nil {
			return nil, err
		}
		if p.i >= len(p.toks) || p.toks[p.i] != ")" {
			return nil, &queryError{"Missing ')'"}
		}
		p.i++
		return n, nil
	}
	k := strings.ToLower(t)
	if k == "not" {
		if p.i >= len(p.toks) {
			return nil, &queryError{"Missing parameter for search key (for search key: NOT)"}
		}
		n, err := p.item()
		if err != nil {
			return nil, err
		}
		return notNode{n}, nil
	}
	if flagKeys[k] {
		return keyNode{key: k}, nil
	}
	if unmodelledKeys[k] {
		return nil, &notModelled{"search key " + t}
	}
	if !argKeys[k] {
		if seqSetRE.MatchString(t) {
			return nil, &notModelled{"search by sequence set " + t}
		}
		return nil, &queryError{"Unknown argument: " + t}
	}
	if p.i >= len(p.toks) {
		return nil, &queryError{"Missing parameter for search key (for search key: " + strings.ToUpper(k) + ")"}
	}
	arg := p.toks[p.i]
	p.i++
	kn := keyNode{key: k, arg: arg}
	switch k {
	case "uid":
		set, err := parseUIDSet(arg)
		if err != nil {
			return nil, err
		}
		kn.set = set
	case "before", "since", "on", "savedbefore", "savedsince":
		d, err := p.date(arg)
		if err != nil {
			return nil, err
		}
		kn.date = d
	}
	return kn, nil
}

func parseUIDSet(s string) ([]uidRange, error) {
	bad := &queryError{"Invalid UID messageset"}
	var out []uidRange
	for _, part := range strings.Split(s, ",") {
		lo, hi, isRange := strings.Cut(part, ":")
		num := func(v string) (uint32, error) {
			if v == "*" {
				return 0, nil
			}
			n, err := strconv.ParseUint(v, 10, 32)
			if err != nil || n == 0 {
				return 0, bad
			}
			return uint32(n), nil
		}
		a, err := num(lo)
		if err != nil {
			return nil, err
		}
		if !isRange {
			if a == 0 {
				// "*" alone: the highest uid; not used by Relical.
				return nil, &notModelled{"uid *"}
			}
			out = append(out, uidRange{a, a})
			continue
		}
		b, err := num(hi)
		if err != nil {
			return nil, err
		}
		if a == 0 {
			a, b = b, 0
		}
		out = append(out, uidRange{a, b})
	}
	return out, nil
}

var seqSetRE = regexp.MustCompile(`^[0-9*][0-9,:*]*$`)

var intervalRE = regexp.MustCompile(`^([0-9]+)(secs?|mins?|hours?|h|days?|d|weeks?|w)$`)

// date reads a search date: unix seconds exactly, a day (YYYY-MM-DD or
// 6-Nov-2025) at midnight in the version's time zone, or an interval
// before now ("365d", "52weeks", "1h", "1mins"; not "1y").
func (p *parser) date(s string) (int64, error) {
	if s != "" && strings.Trim(s, "0123456789") == "" && len(s) > 6 {
		n, err := strconv.ParseInt(s, 10, 64)
		if err == nil {
			return n, nil
		}
	}
	loc := time.Local
	if p.utc {
		loc = time.UTC
	}
	for _, layout := range []string{"2006-01-02", "2-Jan-2006"} {
		if t, err := time.ParseInLocation(layout, s, loc); err == nil {
			return t.Unix(), nil
		}
	}
	if m := intervalRE.FindStringSubmatch(s); m != nil {
		n, _ := strconv.ParseInt(m[1], 10, 64)
		unit := map[byte]int64{'s': 1, 'm': 60, 'h': 3600, 'd': 86400, 'w': 7 * 86400}[m[2][0]]
		return p.now.Unix() - n*unit, nil
	}
	return 0, &queryError{"Invalid search date parameter: " + s}
}

// MaskMatch matches a folder name against a mask under Plesk's prefix: an
// exact name (INBOX in any case), or a pattern with * (anything) and %
// (anything but the separator) that starts with the prefix; under the
// prefix "*", "%" and "INBOX*" match nothing (lab Q3).
func MaskMatch(mask, name string) bool {
	if !strings.ContainsAny(mask, "*%") {
		if strings.EqualFold(mask, "INBOX") {
			return strings.EqualFold(name, "INBOX")
		}
		return mask == name
	}
	if !strings.HasPrefix(mask, Prefix) || strings.EqualFold(name, "INBOX") {
		return false
	}
	return glob(mask, name)
}

// glob matches name against a pattern with * and %.
func glob(pat, name string) bool {
	if pat == "" {
		return name == ""
	}
	switch pat[0] {
	case '*':
		for i := 0; i <= len(name); i++ {
			if glob(pat[1:], name[i:]) {
				return true
			}
		}
		return false
	case '%':
		for i := 0; i <= len(name); i++ {
			if i > 0 && name[i-1] == Sep {
				return false
			}
			if glob(pat[1:], name[i:]) {
				return true
			}
		}
		return false
	}
	return name != "" && name[0] == pat[0] && glob(pat[1:], name[1:])
}

// topKeys are the "mailbox" and "mailbox-guid" keys ANDed at the top
// of a query: they bound the folders a query can match.
func topKeys(n node) (names, guids []string) {
	a, ok := n.(andNode)
	if !ok {
		return nil, nil
	}
	for _, it := range a {
		if k, ok := it.(keyNode); ok {
			switch k.key {
			case "mailbox":
				names = append(names, k.arg)
			case "mailbox-guid":
				guids = append(guids, k.arg)
			}
		}
	}
	return names, guids
}

// keywordsOf names the keyword letters (a-z) of flags from the folder's
// dovecot-keywords list; a letter without a name is "unknown-<n>" (lab Q6).
func keywordsOf(flags string, names []string) []string {
	var out []string
	for i := 0; i < len(flags); i++ {
		c := flags[i]
		if c < 'a' || c > 'z' {
			continue
		}
		n := int(c - 'a')
		if n < len(names) && names[n] != "" {
			out = append(out, names[n])
		} else {
			out = append(out, fmt.Sprintf("unknown-%d", n))
		}
	}
	return out
}
