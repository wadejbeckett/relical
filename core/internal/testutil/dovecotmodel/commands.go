package dovecotmodel

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"os"
	"os/signal"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"syscall"
	"time"
)

// Exit codes of doveadm (lab Q10).
const (
	exitUsage  = 64
	exitExists = 65
	exitNoUser = 67
	exitNoBox  = 68
	exitFatal  = 75
)

// run is one doveadm invocation.
type run struct {
	s      *Store
	out    *bufio.Writer
	errw   io.Writer
	cmd    string // "mailbox status", "fetch", ...
	format string // -f
	login  string
	user   *User
	opts   map[string]string
	pos    []string
}

// failure ends a command with an exit code and stderr lines.
type failure struct {
	exit  int
	lines []string
}

func (f *failure) Error() string { return strings.Join(f.lines, "; ") }

func fail(exit int, lines ...string) error { return &failure{exit: exit, lines: lines} }

func (r *run) errLine(msg string) string {
	who := "doveadm"
	if r.login != "" {
		who += "(" + r.login + ")"
	}
	if r.s.M.Version == "2.4" {
		return who + ": Error: cmd " + r.cmd + ": " + msg
	}
	return who + ": Error: " + msg
}

func (r *run) fatal(msg string) error { return fail(exitFatal, "doveadm: Fatal: "+msg) }

// commands lists each command's options: true takes a value.
var commands = map[string]map[string]bool{
	"mailbox status": {"u": true},
	"mailbox list":   {"u": true},
	"mailbox path":   {"u": true},
	"mailbox create": {"u": true, "s": false},
	"mailbox delete": {"u": true, "r": false, "s": false},
	"mailbox rename": {"u": true, "s": false},
	"fetch":          {"u": true},
	"search":         {"u": true},
	"expunge":        {"u": true},
	"copy":           {"u": true},
	"import":         {"u": true, "s": false, "p": true},
	"quota get":      {"u": true},
	"quota recalc":   {"u": true},
	"config":         {"h": false},
}

// Main runs doveadm (or "dovecot --version" when argv[0] is dovecot)
// against the model in $FAKEDOVECOT_ROOT and returns the exit code.
func Main(argv []string, stdout, stderr io.Writer, getenv func(string) string) int {
	root := getenv("FAKEDOVECOT_ROOT")
	s, err := Open(root)
	if err != nil {
		fmt.Fprintf(stderr, "fake doveadm: %v\n", err)
		return ExitNotModelled
	}
	out := bufio.NewWriter(stdout)
	code := mainLocked(s, argv, out, stderr)
	out.Flush()
	s.M.CallCount++
	s.Changed()
	if err := s.Close(); err != nil {
		fmt.Fprintf(stderr, "fake doveadm: %v\n", err)
		code = ExitNotModelled
	}
	if filepath.Base(argv[0]) != "dovecot" {
		if err := LogCall(root, argv[1:], code); err != nil {
			fmt.Fprintf(stderr, "fake doveadm: %v\n", err)
			return ExitNotModelled
		}
	}
	return code
}

func mainLocked(s *Store, argv []string, out *bufio.Writer, stderr io.Writer) int {
	if filepath.Base(argv[0]) == "dovecot" {
		if len(argv) == 2 && argv[1] == "--version" {
			if s.M.Version == "2.4" {
				fmt.Fprintln(out, "2.4.5 (fake)")
			} else {
				fmt.Fprintln(out, "2.3.19.1 (fake)")
			}
			return 0
		}
		fmt.Fprintln(stderr, "fake dovecot: only --version is modelled")
		return ExitNotModelled
	}
	r := &run{s: s, out: out, errw: stderr}
	args := argv[1:]
	for len(args) > 0 && strings.HasPrefix(args[0], "-") {
		switch args[0] {
		case "-f":
			if len(args) < 2 {
				fmt.Fprintln(stderr, "doveadm: option requires an argument -- 'f'")
				return exitUsage
			}
			r.format = args[1]
			args = args[2:]
		default:
			fmt.Fprintf(stderr, "fake doveadm: global option %s is not modelled\n", args[0])
			return ExitNotModelled
		}
	}
	if len(args) == 0 {
		fmt.Fprintln(stderr, "doveadm: usage: doveadm [-Dv] [-f <formatter>] <command> [<args>]")
		return exitUsage
	}
	r.cmd = args[0]
	args = args[1:]
	if (r.cmd == "mailbox" || r.cmd == "quota") && len(args) > 0 {
		r.cmd += " " + args[0]
		args = args[1:]
	}
	spec, ok := commands[r.cmd]
	if !ok {
		fmt.Fprintf(stderr, "doveadm: Unknown command '%s'\n", r.cmd)
		return exitUsage
	}
	if err := r.parseOpts(spec, args); err != nil {
		return r.report(err)
	}
	if fault := r.fault(); fault != nil {
		if fault.SleepMS > 0 {
			if code, stopped := sleepOrTerm(time.Duration(fault.SleepMS) * time.Millisecond); stopped {
				return code
			}
		}
		code := 0
		if fault.Run {
			code = r.report(r.dispatch())
		} else if fault.Stdout != "" {
			out.WriteString(fault.Stdout)
		}
		if fault.Stderr != "" {
			fmt.Fprintln(stderr, fault.Stderr)
		}
		if fault.Exit != 0 || !fault.Run {
			return fault.Exit
		}
		return code
	}
	return r.report(r.dispatch())
}

func sleepOrTerm(d time.Duration) (int, bool) {
	ch := make(chan os.Signal, 1)
	signal.Notify(ch, syscall.SIGTERM)
	defer signal.Stop(ch)
	select {
	case <-ch:
		return 130, true
	case <-time.After(d):
		return 0, false
	}
}

func (r *run) report(err error) int {
	if err == nil {
		return 0
	}
	var f *failure
	if errors.As(err, &f) {
		for _, l := range f.lines {
			fmt.Fprintln(r.errw, l)
		}
		return f.exit
	}
	var nm *notModelled
	if errors.As(err, &nm) {
		fmt.Fprintln(r.errw, nm.Error())
		return ExitNotModelled
	}
	var qe *queryError
	if errors.As(err, &qe) {
		fmt.Fprintln(r.errw, "doveadm: Fatal: "+qe.msg)
		return exitFatal
	}
	fmt.Fprintf(r.errw, "fake doveadm: %v\n", err)
	return ExitNotModelled
}

// parseOpts reads options as getopt does with argument permutation: an
// option may follow a positional argument, "--" ends the options, and a
// positional argument starting with "-" before "--" is an option (lab Q3:
// "mailbox -dash" is "invalid option -- 'd'").
func (r *run) parseOpts(spec map[string]bool, args []string) error {
	r.opts = map[string]string{}
	name := strings.Fields(r.cmd)[len(strings.Fields(r.cmd))-1]
	for i := 0; i < len(args); i++ {
		a := args[i]
		if a == "--" {
			r.pos = append(r.pos, args[i+1:]...)
			break
		}
		if len(a) < 2 || a[0] != '-' {
			r.pos = append(r.pos, a)
			continue
		}
		o := a[1:2]
		takes, known := spec[o]
		if o == "p" && r.cmd == "import" && r.s.M.Version == "2.3" {
			known = false
		}
		if !known {
			return fail(exitUsage, fmt.Sprintf("%s: invalid option -- '%s'", name, o))
		}
		if !takes {
			if len(a) > 2 {
				return &notModelled{"option cluster " + a}
			}
			r.opts[o] = ""
			continue
		}
		v := a[2:]
		if v == "" {
			if i+1 >= len(args) {
				return fail(exitUsage, fmt.Sprintf("%s: option requires an argument -- '%s'", name, o))
			}
			i++
			v = args[i]
		}
		if o == "p" {
			if _, dup := r.opts["p"]; dup {
				return &notModelled{"import with two -p options"}
			}
		}
		r.opts[o] = v
	}
	if _, needsUser := spec["u"]; needsUser {
		login, ok := r.opts["u"]
		if !ok {
			return fail(exitUsage, "doveadm: Fatal: USER environment is missing and -u option not used")
		}
		r.login = login
		if strings.ContainsAny(login, "*?") {
			return &notModelled{"-u with a wildcard"}
		}
	}
	return nil
}

// fault takes the first fault that applies to this call.
func (r *run) fault() *Fault {
	for i := range r.s.M.Faults {
		f := &r.s.M.Faults[i]
		if f.Command != r.cmd || (f.Login != "" && f.Login != r.login) || (f.Times > 0 && f.Used >= f.Times) {
			continue
		}
		f.Used++
		r.s.Changed()
		if err := r.s.Save(); err != nil {
			fmt.Fprintf(r.errw, "fake doveadm: %v\n", err)
		}
		return f
	}
	return nil
}

func (r *run) dispatch() error {
	if r.login != "" {
		u, ok := r.s.M.Users[r.login]
		if !ok {
			return fail(exitNoUser, r.errLine("User doesn't exist"))
		}
		r.user = u
	}
	switch r.cmd {
	case "config":
		return r.config()
	case "mailbox list":
		return r.mailboxList()
	case "mailbox path":
		return r.mailboxPath()
	case "mailbox status":
		return r.mailboxStatus()
	case "mailbox create":
		return r.mailboxCreate()
	case "mailbox delete":
		return r.mailboxDelete()
	case "mailbox rename":
		return r.mailboxRename()
	case "fetch":
		return r.fetch()
	case "search":
		return r.search(false)
	case "expunge":
		return r.search(true)
	case "copy":
		return r.copyCmd()
	case "import":
		return r.importCmd()
	case "quota get":
		return r.quotaGet()
	case "quota recalc":
		return r.s.QuotaRecalc(r.user.Maildir, r.user.QuotaKiB)
	}
	return &notModelled{"command " + r.cmd}
}

func (r *run) needFormat(want string) error {
	if r.format != want {
		if want == "" {
			return &notModelled{fmt.Sprintf("%s with -f %s", r.cmd, r.format)}
		}
		return &notModelled{fmt.Sprintf("%s without -f %s", r.cmd, want)}
	}
	return nil
}

func (r *run) config() error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	if _, ok := r.opts["h"]; !ok || len(r.pos) != 1 || r.pos[0] != "mailbox_list_utf8" {
		return &notModelled{"config " + strings.Join(r.pos, " ") + " (only -h mailbox_list_utf8)"}
	}
	if r.s.M.ConfigExit != 0 {
		return fail(r.s.M.ConfigExit, "doveconf: Fatal: Error in configuration file /etc/dovecot/dovecot.conf")
	}
	answer := ""
	if r.s.M.Version == "2.4" {
		answer = "yes"
	}
	if r.s.M.ConfigAnswer != nil {
		answer = *r.s.M.ConfigAnswer
	}
	fmt.Fprintln(r.out, answer)
	return nil
}

func (r *run) folders() ([]FolderRef, error) {
	return ListFolders(r.user.Maildir, r.s.M.UTF8Store())
}

func (r *run) mailboxList() error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	refs, err := r.folders()
	if err != nil {
		return err
	}
	for _, f := range refs {
		if len(r.pos) == 0 {
			fmt.Fprintln(r.out, f.Name)
			continue
		}
		for _, m := range r.pos {
			if MaskMatch(m, f.Name) {
				fmt.Fprintln(r.out, f.Name)
				break
			}
		}
	}
	return nil
}

func (r *run) mailboxPath() error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	if len(r.pos) != 1 {
		return fail(exitUsage, "doveadm mailbox path: Usage: doveadm mailbox path [-t <type>] [-u <user>] <mailbox>")
	}
	dir, ok := FolderDir(r.user.Maildir, r.pos[0], r.s.M.UTF8Store())
	if ok {
		fmt.Fprintln(r.out, dir)
	}
	return nil
}

// statusOrder is the order of Dovecot's status columns (lab Q3).
var statusOrder = []string{"messages", "uidnext", "uidvalidity", "unseen", "deleted", "highestmodseq", "vsize", "guid"}

func (r *run) mailboxStatus() error {
	if err := r.needFormat("tab"); err != nil {
		return err
	}
	if len(r.pos) < 2 {
		return fail(exitUsage, "doveadm mailbox status: Usage: doveadm mailbox status [-t] [-u <user>] <fields> <mailbox mask> [...]")
	}
	asked := map[string]bool{}
	for _, f := range strings.Fields(r.pos[0]) {
		switch f {
		case "messages", "uidnext", "uidvalidity", "unseen", "highestmodseq", "vsize", "guid":
		case "deleted":
			if r.s.M.Version != "2.4" {
				return fail(exitUsage, r.errLine("Invalid status item: "+f))
			}
		case "recent", "firstsaved", "all", "cache", "permanent", "nonpermanent":
			return &notModelled{"status field " + f}
		default:
			return fail(exitUsage, r.errLine("Invalid status item: "+f))
		}
		asked[f] = true
	}
	cols := []string{"mailbox"}
	for _, f := range statusOrder {
		if asked[f] {
			cols = append(cols, f)
		}
	}
	refs, err := r.folders()
	if err != nil {
		return err
	}
	var missing []string
	for _, m := range r.pos[1:] {
		if strings.ContainsAny(m, "*%") {
			continue
		}
		found := false
		for _, f := range refs {
			if MaskMatch(m, f.Name) {
				found = true
			}
		}
		if !found {
			missing = append(missing, m)
		}
	}
	fmt.Fprintln(r.out, strings.Join(cols, "\t"))
	for _, ref := range refs {
		hit := false
		for _, m := range r.pos[1:] {
			hit = hit || MaskMatch(m, ref.Name)
		}
		if !hit {
			continue
		}
		f, warnings, err := r.s.Sync(ref)
		if err != nil {
			return err
		}
		r.warn(warnings)
		vals := []string{f.Name}
		for _, c := range cols[1:] {
			vals = append(vals, statusValue(f, c))
		}
		fmt.Fprintln(r.out, strings.Join(vals, "\t"))
	}
	if len(missing) > 0 {
		return fail(exitNoBox, r.errLine("Mailbox "+missing[0]+": Mailbox doesn't exist: "+missing[0]))
	}
	return nil
}

func statusValue(f *Folder, c string) string {
	switch c {
	case "messages":
		return strconv.Itoa(len(f.Msgs))
	case "uidnext":
		return strconv.FormatUint(uint64(f.UIDNext), 10)
	case "uidvalidity":
		return strconv.FormatUint(uint64(f.UIDValidity), 10)
	case "highestmodseq":
		return strconv.FormatUint(f.ModSeq, 10)
	case "guid":
		return f.GUID
	case "unseen", "deleted":
		letter := byte('S')
		if c == "deleted" {
			letter = 'T'
		}
		n := 0
		for i := range f.Msgs {
			if hasFlag(&f.Msgs[i], letter) == (c == "deleted") {
				n++
			}
		}
		return strconv.Itoa(n)
	case "vsize":
		var total int64
		for _, m := range f.Msgs {
			total += m.VSize
		}
		return strconv.FormatInt(total, 10)
	}
	return ""
}

func (r *run) warn(lines []string) {
	for _, l := range lines {
		who := "doveadm(" + r.login + ")"
		fmt.Fprintln(r.errw, who+": Warning: "+l)
	}
}

// checkNewName applies Dovecot's checks of a new folder name (I2 8).
func (r *run) checkNewName(name string) error {
	refuse := func(why string) error {
		return fail(exitUsage, r.errLine("Can't create mailbox "+name+": "+why))
	}
	if hasControl(name) {
		if r.s.M.Version == "2.4" {
			for _, c := range name {
				if c < 0x20 || (c >= 0x7f && c < 0xa0) {
					return refuse(fmt.Sprintf("New mailbox name contains forbidden character (U+%04X)", c))
				}
			}
		}
		return refuse("Control characters not allowed in new mailbox names")
	}
	if strings.Contains(name, "/") {
		return refuse("Invalid mailbox name: Name must not have '/' characters")
	}
	rest, ok := strings.CutPrefix(name, Prefix)
	if !ok {
		return &notModelled{"a folder name outside the INBOX. namespace (" + name + ")"}
	}
	for _, part := range strings.Split(rest, string(Sep)) {
		if part == "" {
			return refuse("Invalid mailbox name: Has adjacent hierarchy separators")
		}
		if strings.HasPrefix(part, "~") {
			return refuse("Invalid mailbox name: Begins with '~'")
		}
	}
	return nil
}

func (r *run) mailboxCreate() error {
	if len(r.pos) == 0 {
		return fail(exitUsage, "doveadm mailbox create: Usage: doveadm mailbox create [-s] [-u <user>] <mailbox> [...]")
	}
	for _, name := range r.pos {
		if strings.EqualFold(name, "INBOX") {
			return fail(exitExists, r.errLine("Can't create mailbox "+name+": Mailbox already exists"))
		}
		if err := r.checkNewName(name); err != nil {
			return err
		}
		dir, _ := FolderDir(r.user.Maildir, name, r.s.M.UTF8Store())
		if fileExists(filepath.Join(dir, "cur")) {
			return fail(exitExists, r.errLine("Can't create mailbox "+name+": Mailbox already exists"))
		}
		if err := r.s.CreateFolderDir(dir); err != nil {
			return err
		}
	}
	return nil
}

func (r *run) find(name string) (FolderRef, bool, error) {
	refs, err := r.folders()
	if err != nil {
		return FolderRef{}, false, err
	}
	for _, f := range refs {
		if MaskMatch(name, f.Name) && !strings.ContainsAny(name, "*%") {
			return f, true, nil
		}
	}
	return FolderRef{}, false, nil
}

func children(refs []FolderRef, name string) []FolderRef {
	var out []FolderRef
	for _, f := range refs {
		if strings.HasPrefix(f.Name, name+string(Sep)) {
			out = append(out, f)
		}
	}
	return out
}

func (r *run) mailboxDelete() error {
	if len(r.pos) == 0 {
		return fail(exitUsage, "doveadm mailbox delete: Usage: doveadm mailbox delete [-e] [-r] [-s] [-u <user>] <mailbox> [...]")
	}
	_, recursive := r.opts["r"]
	for _, name := range r.pos {
		ref, ok, err := r.find(name)
		if err != nil {
			return err
		}
		if !ok {
			return fail(exitNoBox, r.errLine("Can't delete mailbox "+name+": Mailbox doesn't exist: "+name))
		}
		if strings.EqualFold(ref.Name, "INBOX") {
			return &notModelled{"deleting INBOX"}
		}
		refs, err := r.folders()
		if err != nil {
			return err
		}
		kids := children(refs, ref.Name)
		if len(kids) > 0 && !recursive {
			return &notModelled{"mailbox delete without -r of a folder with children"}
		}
		for _, k := range append(kids, ref) {
			if err := r.dropFolder(k); err != nil {
				return err
			}
		}
	}
	return nil
}

// dropFolder removes a folder and takes its messages off the quota.
func (r *run) dropFolder(ref FolderRef) error {
	files, _, err := ScanFiles(ref.Dir, func(int64) string { return "" })
	if err != nil {
		return err
	}
	var total int64
	for _, f := range files {
		p, _ := sizes(f)
		total += p
	}
	if err := os.RemoveAll(ref.Dir); err != nil {
		return err
	}
	if len(files) > 0 {
		return r.s.QuotaAdd(r.user.Maildir, r.user.QuotaKiB, -total, -int64(len(files)))
	}
	return nil
}

func (r *run) mailboxRename() error {
	if len(r.pos) != 2 {
		return fail(exitUsage, "doveadm mailbox rename: Usage: doveadm mailbox rename [-s] [-u <user>] <old name> <new name>")
	}
	from, to := r.pos[0], r.pos[1]
	ref, ok, err := r.find(from)
	if err != nil {
		return err
	}
	if !ok {
		return fail(exitNoBox, r.errLine("Can't rename mailbox "+from+" to "+to+": Mailbox doesn't exist: "+from))
	}
	if strings.EqualFold(ref.Name, "INBOX") {
		return &notModelled{"renaming INBOX"}
	}
	if err := r.checkNewName(to); err != nil {
		return err
	}
	if _, exists, _ := r.find(to); exists {
		return fail(exitExists, r.errLine("Can't rename mailbox "+from+" to "+to+": Target mailbox already exists"))
	}
	refs, err := r.folders()
	if err != nil {
		return err
	}
	// The uidlist moves with the directory: GUID and UIDVALIDITY stay (lab Q9).
	for _, k := range append(children(refs, ref.Name), ref) {
		newName := to + strings.TrimPrefix(k.Name, ref.Name)
		dir, _ := FolderDir(r.user.Maildir, newName, r.s.M.UTF8Store())
		if err := os.Rename(k.Dir, dir); err != nil {
			return err
		}
	}
	return nil
}

// candidates are the folders a query can touch, synced, and whether a
// folder named in a top-level "mailbox" key is missing.
func (r *run) candidates(q node) ([]*Folder, string, error) {
	refs, err := r.folders()
	if err != nil {
		return nil, "", err
	}
	names, guids := topKeys(q)
	missing := ""
	for _, n := range names {
		if strings.ContainsAny(n, "*%") {
			continue
		}
		found := false
		for _, f := range refs {
			found = found || MaskMatch(n, f.Name)
		}
		if !found && missing == "" {
			missing = n
		}
	}
	var out []*Folder
	for _, ref := range refs {
		if len(names) > 0 {
			ok := true
			for _, n := range names {
				ok = ok && MaskMatch(n, ref.Name)
			}
			if !ok {
				continue
			}
		}
		if len(guids) > 0 {
			g, _, ok := Header(ref.Dir)
			if ok {
				same := true
				for _, want := range guids {
					same = same && want == g
				}
				if !same {
					continue
				}
			}
		}
		f, warnings, err := r.s.Sync(ref)
		if err != nil {
			return nil, "", err
		}
		r.warn(warnings)
		out = append(out, f)
	}
	return out, missing, nil
}

func (r *run) query(toks []string) (node, error) {
	return ParseQuery(toks, r.s.Now(), r.s.M.Version == "2.4")
}

// staleFail is a read on a folder whose uidlist was lost (lab Q9): an
// Error line per message, exit 75, and the next sync renumbers.
func (r *run) staleFail(f *Folder, field string) error {
	var lines []string
	for _, m := range f.Msgs {
		lines = append(lines, r.errLine(fmt.Sprintf("%s(%s) failed for box=%s uid=%d: Message was expunged", r.cmd, field, f.Name, m.UID)))
	}
	if err := MarkStaleRead(f.Dir); err != nil {
		return err
	}
	return fail(exitFatal, lines...)
}

// fetchFields are the fields the model can answer.
var fetchFields = map[string]bool{
	"mailbox": true, "mailbox-guid": true, "uid": true, "seq": true, "guid": true, "storageid": true, "flags": true,
	"modseq": true, "size.physical": true, "size.virtual": true, "date.received.unixtime": true, "date.saved.unixtime": true,
}

// fileFields need the message file, so they fail on a stale index.
var fileFields = map[string]bool{"guid": true, "storageid": true, "size.physical": true, "size.virtual": true, "date.received.unixtime": true}

var knownFetchFields = map[string]bool{
	"user": true, "hdr": true, "body": true, "body.preview": true, "body.snippet": true, "text": true, "text.utf8": true,
	"date.received": true, "date.sent": true, "date.saved": true, "date.sent.unixtime": true, "imap.envelope": true,
	"imap.body": true, "imap.bodystructure": true, "pop3.uidl": true, "pop3.order": true, "refcount": true, "mime.parts": true,
}

func (r *run) fetch() error {
	if err := r.needFormat("tab"); err != nil {
		return err
	}
	if len(r.pos) < 2 {
		return fail(exitUsage, "doveadm fetch: Usage: doveadm fetch [-u <user>] <fields> <search query>")
	}
	fields := strings.Fields(r.pos[0])
	for _, f := range fields {
		if fetchFields[f] {
			continue
		}
		if knownFetchFields[f] || strings.HasPrefix(f, "hdr.") || strings.HasPrefix(f, "body.") || strings.HasPrefix(f, "binary.") {
			return &notModelled{"fetch field " + f}
		}
		return r.fatal("fetch: Unknown fetch field: " + f)
	}
	q, err := r.query(r.pos[1:])
	if err != nil {
		return err
	}
	folders, _, err := r.candidates(q)
	if err != nil {
		return err
	}
	fmt.Fprintln(r.out, strings.Join(fields, "\t"))
	kw := r.keywords()
	for _, f := range folders {
		ctx := &evalCtx{keywords: kw}
		var hits []*Message
		for i := range f.Msgs {
			if q.match(f, &f.Msgs[i], ctx) {
				hits = append(hits, &f.Msgs[i])
			}
		}
		if f.Stale && len(hits) > 0 {
			// Dovecot prints what it can and skips the rest, so the tab
			// rows run together (lab Q9b: "1\t2\n3\t4\n5").
			failed := ""
			var vals []string
			for _, m := range hits {
				for _, fl := range fields {
					if fileFields[fl] {
						if failed == "" {
							failed = fl
						}
						continue
					}
					vals = append(vals, fetchValue(f, m, fl, kw))
				}
			}
			for i, v := range vals {
				r.out.WriteString(v)
				if i == len(vals)-1 || (i+1)%len(fields) == 0 {
					r.out.WriteByte('\n')
				} else {
					r.out.WriteByte('\t')
				}
			}
			if failed == "" {
				continue
			}
			sub := make([]Message, len(hits))
			for i, m := range hits {
				sub[i] = *m
			}
			ff := *f
			ff.Msgs = sub
			return r.staleFail(&ff, failed)
		}
		for _, m := range hits {
			vals := make([]string, len(fields))
			for i, fl := range fields {
				vals[i] = fetchValue(f, m, fl, kw)
			}
			fmt.Fprintln(r.out, strings.Join(vals, "\t"))
		}
	}
	return nil
}

// flagNames are the system flags in Dovecot's order.
var flagNames = []struct {
	letter byte
	name   string
}{{'R', `\Answered`}, {'F', `\Flagged`}, {'T', `\Deleted`}, {'S', `\Seen`}, {'D', `\Draft`}}

func flagString(flags string, kw []string) string {
	var out []string
	for _, f := range flagNames {
		if strings.IndexByte(flags, f.letter) >= 0 {
			out = append(out, f.name)
		}
	}
	return strings.Join(append(out, keywordsOf(flags, kw)...), " ")
}

func fetchValue(f *Folder, m *Message, field string, kw []string) string {
	switch field {
	case "mailbox":
		return f.Name
	case "mailbox-guid":
		return f.GUID
	case "uid":
		return strconv.FormatUint(uint64(m.UID), 10)
	case "seq":
		for i := range f.Msgs {
			if f.Msgs[i].UID == m.UID {
				return strconv.Itoa(i + 1)
			}
		}
	case "guid":
		return m.MsgGUID()
	case "storageid":
		return m.Base
	case "flags":
		return flagString(m.Flags, kw)
	case "modseq":
		return strconv.FormatUint(m.ModSeq, 10)
	case "size.physical":
		return strconv.FormatInt(m.Size, 10)
	case "size.virtual":
		return strconv.FormatInt(m.VSize, 10)
	case "date.received.unixtime":
		return strconv.FormatInt(m.Received, 10)
	case "date.saved.unixtime":
		return strconv.FormatInt(m.Saved, 10)
	}
	return ""
}

// keywords reads dovecot-keywords of the Maildir root: "<n> <name>" lines.
func (r *run) keywords() []string {
	b, err := os.ReadFile(filepath.Join(r.user.Maildir, "dovecot-keywords"))
	if err != nil {
		return nil
	}
	var out []string
	for _, l := range splitLines(string(b)) {
		n, name, ok := strings.Cut(l, " ")
		i, err := strconv.Atoi(n)
		if !ok || err != nil || i < 0 || i > 25 {
			continue
		}
		for len(out) <= i {
			out = append(out, "")
		}
		out[i] = name
	}
	return out
}

// search runs "search" (print "<mailbox guid> <uid>" per match, I2 2)
// or, with remove, "expunge": each match's file is removed, its uidlist
// line dropped and maildirsize lowered (lab Q5). Neither checks that
// anything matched: no match is exit 0.
func (r *run) search(remove bool) error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	q, err := r.query(r.pos)
	if err != nil {
		return err
	}
	folders, missing, err := r.candidates(q)
	if err != nil {
		return err
	}
	if missing != "" && r.s.M.Version == "2.3" {
		verb := "Couldn't get mailbox '" + missing + "' GUID: Mailbox doesn't exist"
		if remove {
			verb = "Syncing mailbox '" + missing + "' failed: Mailbox doesn't exist"
		}
		return fail(exitNoBox, r.errLine(verb))
	}
	kw := r.keywords()
	for _, f := range folders {
		ctx := &evalCtx{keywords: kw}
		var hits []Message
		for i := range f.Msgs {
			if q.match(f, &f.Msgs[i], ctx) {
				hits = append(hits, f.Msgs[i])
			}
		}
		if len(hits) == 0 {
			continue
		}
		if f.Stale {
			ff := *f
			ff.Msgs = hits
			return r.staleFail(&ff, "guid")
		}
		if !remove {
			for _, m := range hits {
				fmt.Fprintf(r.out, "%s %d\n", f.GUID, m.UID)
			}
			continue
		}
		var freed, count int64
		for _, m := range hits {
			if err := os.Remove(m.Path); err != nil {
				if errors.Is(err, os.ErrNotExist) {
					continue
				}
				return err
			}
			freed += m.Size
			count++
		}
		r.s.M.ExpungeRemoved += int(count)
		r.s.Changed()
		if _, _, err := r.s.Sync(FolderRef{Name: f.Name, Dir: f.Dir}); err != nil {
			return err
		}
		if count > 0 {
			if err := r.s.QuotaAdd(r.user.Maildir, r.user.QuotaKiB, -freed, -count); err != nil {
				return err
			}
		}
	}
	return nil
}

// copyCmd is "copy -u L DEST QUERY" as Dovecot 2.3 does it (D11): every
// message the query matches is hard-linked into the existing folder DEST
// under a new file name, under DEST's next uid, and keeps its GUID as the
// G extension of its new uidlist line.
func (r *run) copyCmd() error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	if len(r.pos) < 2 {
		return fail(exitUsage, "doveadm copy: Usage: doveadm copy [-u <user>] <destination> <search query>")
	}
	dest := r.pos[0]
	q, err := r.query(r.pos[1:])
	if err != nil {
		return err
	}
	dir, ok := FolderDir(r.user.Maildir, dest, r.s.M.UTF8Store())
	if !ok || !fileExists(filepath.Join(dir, "cur")) {
		return fail(exitNoBox, r.errLine("Mailbox "+dest+": Mailbox doesn't exist"))
	}
	folders, _, err := r.candidates(q)
	if err != nil {
		return err
	}
	kw := r.keywords()
	now := r.s.Now().Unix()
	var added, count int64
	for _, f := range folders {
		ctx := &evalCtx{keywords: kw}
		for i := range f.Msgs {
			m := &f.Msgs[i]
			if !q.match(f, m, ctx) {
				continue
			}
			r.s.M.Seq++
			r.s.Changed()
			nb := fmt.Sprintf("%d.M%dP%d.fake.example.test,S=%d", now, r.s.M.Seq, os.Getpid(), m.Size)
			file := File{Base: m.Base, Flags: m.Flags, Path: m.Path, MTime: m.Received, Size: m.Size}
			if err := r.s.CopyRenamed(FolderRef{Name: dest, Dir: dir}, file, nb, m.MsgGUID(), true); err != nil {
				return err
			}
			added += m.Size
			count++
		}
	}
	if count > 0 {
		return r.s.QuotaAdd(r.user.Maildir, r.user.QuotaKiB, added, count)
	}
	return nil
}

func (r *run) quotaGet() error {
	if err := r.needFormat("tab"); err != nil {
		return err
	}
	if r.user.NoQuotaPlugin {
		return fail(exitFatal, "doveadm: Fatal: Unknown command 'quota', but plugin quota exists. Try to set mail_plugins=quota")
	}
	used, count, err := r.s.QuotaUsage(r.user.Maildir, r.user.QuotaKiB)
	if err != nil {
		return err
	}
	name := "User quota"
	if r.s.M.Version == "2.4" {
		name = "user"
	}
	kib := used / 1024
	if used < 0 {
		kib = 0
	}
	limit, pct := "-", "0"
	if r.user.QuotaKiB >= 0 {
		limit = strconv.FormatInt(r.user.QuotaKiB, 10)
		if r.user.QuotaKiB > 0 {
			pct = strconv.FormatInt(kib*100/r.user.QuotaKiB, 10)
		}
	}
	fmt.Fprintln(r.out, "Quota name\tType\tValue\tLimit\t%")
	fmt.Fprintf(r.out, "%s\tSTORAGE\t%d\t%s\t%s\n", name, kib, limit, pct)
	fmt.Fprintf(r.out, "%s\tMESSAGE\t%d\t-\t0\n", name, count)
	return nil
}

// importCmd is "import -s -u LOGIN [-p mailbox_list_utf8=yes] --
// maildir:SOURCE TARGET QUERY" (lab Q6, Q7, I2 9): every message of a
// source folder that matches arrives in TARGET.<folder> (the source's own
// INBOX in TARGET.INBOX) with its base name, flags and mtime; only folders
// that receive a message are made; nothing is de-duplicated. Source
// directory names are read as modified UTF-7, or as UTF-8 with -p
// mailbox_list_utf8=yes; on 2.4 a name that does not decode is left out
// silently, on 2.3 it fails the import with exit 68.
func (r *run) importCmd() error {
	if err := r.needFormat(""); err != nil {
		return err
	}
	if _, ok := r.opts["s"]; !ok {
		return &notModelled{"import without -s"}
	}
	utf8Src := false
	if p, ok := r.opts["p"]; ok {
		if p != "mailbox_list_utf8=yes" {
			return &notModelled{"import -p " + p}
		}
		utf8Src = true
	}
	if len(r.pos) < 3 {
		return fail(exitUsage, "doveadm import: Usage: doveadm import [-u <user>] [-s] <source mail location> <dest parent mailbox> <search query>")
	}
	loc, target := r.pos[0], r.pos[1]
	src, ok := strings.CutPrefix(loc, "maildir:")
	if !ok || strings.Contains(src, ":") {
		return &notModelled{"import source " + loc + " (only maildir:PATH)"}
	}
	q, err := r.query(r.pos[2:])
	if err != nil {
		return err
	}
	if _, err := os.Stat(src); errors.Is(err, os.ErrNotExist) {
		return nil // lab Q7: a missing source path is exit 0, nothing imported
	}
	type srcFolder struct{ name, dir string }
	sources := []srcFolder{{"INBOX", src}}
	ents, err := os.ReadDir(src)
	if err != nil {
		fmt.Fprintln(r.errw, r.errLine(fmt.Sprintf("opendir(%s) failed: Permission denied", src)))
		return nil
	}
	var bad []string
	for _, e := range ents {
		n := e.Name()
		if !e.IsDir() || len(n) < 2 || n[0] != '.' || n == ".." {
			continue
		}
		name, ok := DirName(n[1:], utf8Src)
		if !ok {
			bad = append(bad, n[1:])
			continue
		}
		sources = append(sources, srcFolder{name, filepath.Join(src, n)})
	}
	sort.Slice(sources[1:], func(i, j int) bool { return sources[1+i].name < sources[1+j].name })
	names, _ := topKeys(q)
	missing := ""
	for _, n := range names {
		if strings.ContainsAny(n, "*%") {
			continue
		}
		found := false
		for _, sf := range sources {
			found = found || n == sf.name
		}
		if !found && missing == "" {
			missing = n
		}
	}
	now := r.s.Now().Unix()
	var added, addedCount int64
	for _, sf := range sources {
		files, warnings, err := ScanFiles(sf.dir, func(size int64) string {
			r.s.M.Seq++
			r.s.Changed()
			return fmt.Sprintf("%d.M%dP%d.fake.example.test,S=%d", now, r.s.M.Seq, os.Getpid(), size)
		})
		if err != nil {
			fmt.Fprintln(r.errw, r.errLine(fmt.Sprintf("opendir(%s) failed: Permission denied", sf.dir)))
			continue
		}
		r.warn(warnings)
		bases := make([]string, 0, len(files))
		for b := range files {
			bases = append(bases, b)
		}
		sort.Strings(bases)
		srcF := &Folder{Name: sf.name}
		var picked []File
		for _, b := range bases {
			file := files[b]
			m := &Message{Base: file.Base, Flags: file.Flags, Received: file.MTime, Saved: now}
			if q.match(srcF, m, &evalCtx{rawNames: true}) {
				picked = append(picked, file)
			}
		}
		if len(picked) == 0 {
			continue
		}
		destName := target + string(Sep) + sf.name
		dir, ok := FolderDir(r.user.Maildir, destName, r.s.M.UTF8Store())
		if !ok {
			return &notModelled{"import into " + target + " (outside the INBOX. namespace)"}
		}
		if !fileExists(filepath.Join(dir, "cur")) {
			if err := r.checkNewName(destName); err != nil {
				return err
			}
			if err := r.s.CreateFolderDir(dir); err != nil {
				return err
			}
		}
		for _, file := range picked {
			// Dovecot 2.3 keeps the message's GUID (the stage file's base)
			// under a new file name (C18).
			p, _ := sizes(file)
			r.s.M.Seq++
			r.s.Changed()
			nb := fmt.Sprintf("%d.M%dP%d.fake.example.test,S=%d", now, r.s.M.Seq, os.Getpid(), p)
			if err := r.s.CopyRenamed(FolderRef{Name: destName, Dir: dir}, file, nb, file.Base, false); err != nil {
				return err
			}
			added += p
			addedCount++
		}
		if _, _, err := r.s.Sync(FolderRef{Name: destName, Dir: dir}); err != nil {
			return err
		}
	}
	if addedCount > 0 {
		if err := r.s.QuotaAdd(r.user.Maildir, r.user.QuotaKiB, added, addedCount); err != nil {
			return err
		}
	}
	if r.s.M.Version == "2.3" && len(bad) > 0 {
		n := bad[0]
		return fail(exitNoBox, r.errLine("Mailbox "+n+": Mailbox sync failed: Mailbox doesn't exist: "+n))
	}
	if missing != "" && r.s.M.Version == "2.3" {
		return fail(exitNoBox, r.errLine("Mailbox "+missing+": Mailbox sync failed: Mailbox doesn't exist"))
	}
	return nil
}
