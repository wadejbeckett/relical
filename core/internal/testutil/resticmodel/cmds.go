package resticmodel

import (
	"archive/tar"
	"bufio"
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"os/signal"
	"os/user"
	"path"
	"path/filepath"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

var syscallZero = syscall.Signal(0)

func bytesReader(b []byte) io.Reader { return bytes.NewReader(b) }

// Flag kinds.
const (
	fBool  = 'b'
	fValue = 'v'
	fMulti = 'm'
	fNot   = 'x' // a real flag the model does not implement
)

var globalFlags = map[string]byte{
	"-o": fMulti, "--option": fMulti, "--limit-upload": fValue, "--limit-download": fValue, "--retry-lock": fValue,
	"--no-cache": fBool, "--json": fBool, "-q": fBool, "--quiet": fBool, "--no-lock": fBool, "-r": fValue, "--repo": fValue,
	"--password-file": fValue, "-p": fValue, "--cache-dir": fValue, "-v": fBool, "--verbose": fBool,
	"--repository-file": fNot, "--password-command": fNot, "--key-hint": fNot, "--insecure-tls": fNot, "--cacert": fNot,
	"--tls-client-cert": fNot, "--pack-size": fNot, "--compression": fNot, "--no-extra-verify": fNot, "--cleanup-cache": fNot,
}

var filterFlags = map[string]byte{"--host": fMulti, "-H": fMulti, "--tag": fMulti, "--path": fMulti}

var commandFlags = map[string]map[string]byte{
	"init":   {"--repository-version": fValue, "--from-repo": fNot, "--copy-chunker-params": fNot},
	"cat":    {},
	"list":   {},
	"unlock": {"--remove-all": fBool},
	"backup": {"--host": fValue, "-H": fValue, "--tag": fMulti, "--one-file-system": fBool, "-x": fBool, "--exclude": fMulti,
		"-e": fMulti, "--dry-run": fBool, "-n": fBool, "--exclude-caches": fNot, "--exclude-file": fNot, "--iexclude": fNot,
		"--stdin": fNot, "--stdin-from-command": fNot, "--stdin-filename": fNot, "--parent": fNot, "--force": fNot,
		"--group-by": fNot, "--skip-if-unchanged": fNot, "--files-from": fNot, "--time": fNot, "--exclude-larger-than": fNot,
		"--read-concurrency": fNot, "--no-scan": fNot, "--with-atime": fNot, "--ignore-ctime": fNot, "--ignore-inode": fNot},
	"snapshots": {"--latest": fNot, "--group-by": fNot, "-g": fNot, "--compact": fNot, "-c": fNot},
	"ls":        {"--recursive": fBool, "--long": fNot, "-l": fNot, "--human-readable": fNot, "--ncdu": fNot, "--sort": fNot, "--reverse": fNot},
	"dump":      {"--archive": fValue, "-a": fValue, "--target": fNot, "-t": fNot},
	"restore": {"--target": fValue, "-t": fValue, "--include": fMulti, "-i": fMulti, "--include-file": fMulti, "--exclude": fNot,
		"-e": fNot, "--iinclude": fNot, "--iexclude": fNot, "--exclude-file": fNot, "--iinclude-file": fNot, "--iexclude-file": fNot,
		"--verify": fNot, "--overwrite": fNot, "--delete": fNot, "--sparse": fNot, "--dry-run": fNot},
	"find":   {"--pack": fBool, "--blob": fNot, "--tree": fNot, "--show-pack-id": fNot, "--snapshot": fNot, "-s": fNot, "--long": fNot, "--oldest": fNot, "--newest": fNot, "--ignore-case": fNot, "-i": fNot},
	"check":  {"--read-data": fBool, "--read-data-subset": fValue, "--with-cache": fNot},
	"repair": {"--read-all-packs": fNot, "--forget": fNot, "--dry-run": fNot},
	"stats":  {"--mode": fValue},
}

// otherCommands are restic commands the model does not implement.
var otherCommands = map[string]bool{
	"forget": true, "prune": true, "key": true, "copy": true, "migrate": true, "mount": true, "tag": true, "rewrite": true,
	"version": true, "diff": true, "generate": true, "self-update": true, "features": true, "options": true, "recover": true,
	"completion": true, "help": true,
}

// exitErrorJSON is restic's --json "exit_error" item, in restic's key order.
func exitErrorJSON(code int, msg string) string {
	b, _ := json.Marshal(struct {
		MessageType string `json:"message_type"`
		Code        int    `json:"code"`
		Message     string `json:"message"`
	}{"exit_error", code, msg})
	return string(b)
}

// unknownCommand refuses a command: one restic has that the model does
// not implement (exit 99), or one restic does not have (exit 1, as cobra
// answers).
func unknownCommand(cmd string) error {
	if otherCommands[cmd] {
		return notModelled("restic " + cmd)
	}
	return quit(exitFatal, fmt.Sprintf("Error: unknown command %q for \"restic\"", cmd), "Run 'restic --help' for usage.")
}

// withFilter are the commands that take --host, --tag and --path.
var withFilter = map[string]bool{"snapshots": true, "ls": true, "dump": true, "restore": true, "stats": true}

type call struct {
	root, repoName string
	repo           *Repo
	cmd            string
	pos            []string
	flags          map[string][]string
	m              *Model
	out            *bufio.Writer
	errw           io.Writer
	json           bool
	lockID         string
}

// exit is the end of a command with a code.
type exit struct {
	code  int
	lines []string
}

func (e *exit) Error() string { return strings.Join(e.lines, "; ") }

func quit(code int, lines ...string) error { return &exit{code: code, lines: lines} }

func notModelled(what string) error {
	return quit(ExitNotModelled, "fake restic: "+what+" is not modelled")
}

func (c *call) has(f string) bool { _, ok := c.flags[f]; return ok }

func (c *call) one(names ...string) string {
	for _, n := range names {
		if v := c.flags[n]; len(v) > 0 {
			return v[len(v)-1]
		}
	}
	return ""
}

func (c *call) all(names ...string) []string {
	var out []string
	for _, n := range names {
		out = append(out, c.flags[n]...)
	}
	return out
}

var held struct {
	sync.Mutex
	repo *Repo
	id   string
}

// Main runs restic against the model in $FAKERESTIC_ROOT.
func Main(argv []string, stdout, stderr io.Writer, getenv func(string) string) int {
	root := getenv("FAKERESTIC_ROOT")
	if root == "" {
		fmt.Fprintln(stderr, "fake restic: FAKERESTIC_ROOT is not set")
		return ExitNotModelled
	}
	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGTERM, syscall.SIGINT)
	go func() {
		<-sig
		held.Lock()
		if held.repo != nil {
			held.repo.RemoveLock(held.id)
		}
		os.Exit(exitSignal)
	}()
	out := bufio.NewWriter(stdout)
	c := &call{root: root, out: out, errw: stderr, flags: map[string][]string{}}
	err := c.run(argv[1:], getenv)
	out.Flush()
	c.unlock()
	code := 0
	var e *exit
	switch {
	case errors.As(err, &e):
		for _, l := range e.lines {
			fmt.Fprintln(stderr, l)
		}
		code = e.code
	case err != nil:
		fmt.Fprintf(stderr, "Fatal: %v\n", err)
		code = exitFatal
	}
	if lerr := LogCall(root, Call{Argv: argv[1:], Repo: c.repoName, Exit: code, PasswordInEnv: getenv("RESTIC_PASSWORD") != ""}); lerr != nil {
		fmt.Fprintf(stderr, "fake restic: %v\n", lerr)
		return ExitNotModelled
	}
	return code
}

func (c *call) parse(args []string) error {
	var words []string
	for i := 0; i < len(args); i++ {
		a := args[i]
		if a == "--" {
			words = append(words, args[i+1:]...)
			break
		}
		if !strings.HasPrefix(a, "-") || a == "-" {
			words = append(words, a)
			if c.cmd == "" {
				c.cmd = a
			}
			continue
		}
		name, val, hasVal := strings.Cut(a, "=")
		kind, ok := globalFlags[name]
		if !ok && c.cmd != "" {
			kind, ok = commandFlags[c.cmd][name]
			if !ok && withFilter[c.cmd] {
				kind, ok = filterFlags[name]
			}
		}
		if !ok {
			if c.cmd != "" && commandFlags[c.cmd] == nil {
				return unknownCommand(c.cmd)
			}
			return quit(exitFatal, "unknown flag: "+name)
		}
		if kind == fNot {
			return notModelled("restic " + c.cmd + " " + name)
		}
		if kind == fBool {
			if hasVal {
				return notModelled("flag " + a)
			}
			c.flags[name] = append(c.flags[name], "")
			continue
		}
		if !hasVal {
			if i+1 >= len(args) {
				return quit(exitFatal, "flag needs an argument: "+name)
			}
			i++
			val = args[i]
		}
		c.flags[name] = append(c.flags[name], val)
	}
	if c.cmd == "" {
		return quit(exitFatal, "restic: no command given")
	}
	c.pos = words[1:]
	c.json = c.has("--json")
	return nil
}

func (c *call) run(args []string, getenv func(string) string) error {
	if err := c.parse(args); err != nil {
		return err
	}
	if _, ok := commandFlags[c.cmd]; !ok {
		return unknownCommand(c.cmd)
	}
	c.repoName = c.one("-r", "--repo")
	if c.repoName == "" {
		c.repoName = getenv("RESTIC_REPOSITORY")
	}
	if c.repoName == "" {
		return quit(exitFatal, "Fatal: Please specify repository location (-r or --repository-file)")
	}
	dir := c.repoName
	if !filepath.IsAbs(dir) {
		dir = filepath.Join(c.root, "repos", url.PathEscape(c.repoName))
	}
	c.repo = &Repo{Dir: dir, Name: c.repoName}
	sub := ""
	if len(c.pos) > 0 {
		sub = c.pos[0]
	}
	fault, m, err := takeFault(c.root, c.cmd, sub, c.repoName)
	if err != nil {
		return err
	}
	c.m = m
	if fault != nil {
		if fault.SleepMS > 0 {
			time.Sleep(time.Duration(fault.SleepMS) * time.Millisecond)
		}
		var runErr error
		if fault.Run {
			runErr = c.dispatch(getenv)
		}
		if !fault.Run && fault.Stdout != "" {
			fmt.Fprint(c.out, fault.Stdout)
		}
		if fault.Exit != 0 || !fault.Run {
			lines := []string{}
			if fault.Stderr != "" {
				lines = strings.Split(strings.TrimRight(fault.Stderr, "\n"), "\n")
			}
			return quit(fault.Exit, lines...)
		}
		if fault.Stderr != "" {
			fmt.Fprintln(c.errw, strings.TrimRight(fault.Stderr, "\n"))
		}
		return runErr
	}
	return c.dispatch(getenv)
}

func (c *call) password(getenv func(string) string) (string, error) {
	pf := c.one("--password-file", "-p")
	if pf == "" {
		pf = getenv("RESTIC_PASSWORD_FILE")
	}
	if pf == "" {
		if pw := getenv("RESTIC_PASSWORD"); pw != "" {
			return pw, nil
		}
		return "", quit(exitFatal, "Fatal: Please specify repository password (--password-file or RESTIC_PASSWORD_FILE)")
	}
	b, err := os.ReadFile(pf)
	if err != nil {
		return "", quit(exitFatal, "Fatal: Resolving password failed: "+err.Error())
	}
	return strings.TrimRight(string(b), "\r\n"), nil
}

func (c *call) dispatch(getenv func(string) string) error {
	pw, err := c.password(getenv)
	if err != nil {
		return err
	}
	if c.cmd == "init" {
		return c.initRepo(pw)
	}
	if !c.repo.Exists() {
		return quit(exitNoRepo,
			"Fatal: repository does not exist: unable to open config file: stat "+c.repo.p("config")+": no such file or directory",
			"Is there a repository at the following location?", c.repoName)
	}
	if !c.repo.PasswordOK(pw) {
		return quit(exitPassword, "Fatal: wrong password or no key found")
	}
	switch c.cmd {
	case "cat":
		return c.cat()
	case "unlock":
		return c.unlockCmd()
	case "list":
		return c.list()
	case "backup":
		return c.backup()
	case "snapshots":
		return c.snapshots()
	case "ls":
		return c.ls()
	case "dump":
		return c.dump()
	case "restore":
		return c.restore()
	case "find":
		return c.find()
	case "check":
		return c.check()
	case "repair":
		return c.repair()
	case "stats":
		return c.stats()
	}
	return notModelled("restic " + c.cmd)
}

func (c *call) initRepo(pw string) error {
	if c.one("--repository-version") != "2" {
		return notModelled("init without --repository-version 2")
	}
	if c.repo.Exists() {
		return quit(exitFatal, "Fatal: create repository at "+c.repoName+" failed: config file already exists")
	}
	if err := os.MkdirAll(c.repo.Dir, 0o700); err != nil {
		return err
	}
	seq, err := nextSeq(c.root)
	if err != nil {
		return err
	}
	cfg, err := c.repo.Create(pw, seq)
	if err != nil {
		return err
	}
	fmt.Fprintf(c.out, "created restic repository %s at %s\n\n", shortID(cfg.ID), c.repoName)
	fmt.Fprintln(c.out, "Please note that knowledge of your password is required to access\nthe repository. Losing your password means that your data is\nirrecoverably lost.")
	return nil
}

func (c *call) cat() error {
	if len(c.pos) != 1 || c.pos[0] != "config" {
		return notModelled("restic cat " + strings.Join(c.pos, " "))
	}
	cfg, err := c.repo.ReadConfig()
	if err != nil {
		return err
	}
	b, _ := json.MarshalIndent(cfg, "", "  ")
	fmt.Fprintln(c.out, string(b))
	return nil
}

// lock takes the repository lock as restic does: shared for reading and
// backup, exclusive for check and repair. A lock in the way (any lock
// for an exclusive one, an exclusive one for any) makes restic wait up to
// --retry-lock (bounded by the model's RetryLockCapMS) and then exit 11.
func (c *call) lock(exclusive bool) error {
	if c.has("--no-lock") && !exclusive {
		return nil
	}
	retry := time.Duration(0)
	if v := c.one("--retry-lock"); v != "" {
		d, err := time.ParseDuration(v)
		if err != nil {
			return quit(exitFatal, "invalid argument \""+v+"\" for \"--retry-lock\" flag")
		}
		retry = d
	}
	wait := retry
	if limit := time.Duration(c.m.RetryLockCapMS) * time.Millisecond; wait > limit {
		wait = limit
	}
	deadline := time.Now().Add(wait)
	announced := false
	seq, err := nextSeq(c.root)
	if err != nil {
		return err
	}
	u := currentUser()
	for {
		held.Lock()
		id, block, blockID, err := c.repo.TryLock(Lock{PID: os.Getpid(), Exclusive: exclusive, Time: time.Now(), Hostname: hostname(), Username: u.name, UID: u.uid, GID: u.gid}, seq)
		if err == nil && block == nil {
			held.repo, held.id = c.repo, id
		}
		held.Unlock()
		if err != nil {
			return err
		}
		if block == nil {
			c.lockID = id
			return nil
		}
		if !announced && !c.json {
			fmt.Fprintf(c.out, "repo already locked, waiting up to %s for the lock\n", retry)
			announced = true
		}
		if time.Now().After(deadline) {
			how := "locked"
			if block.Exclusive {
				how = "locked exclusively"
			}
			msg := fmt.Sprintf("unable to create lock in backend: repository is already %s by PID %d on %s by %s (UID %d, GID %d)\nlock was created at %s (%s ago)\nstorage ID %s\nthe `unlock` command can be used to remove stale locks",
				how, block.PID, block.Hostname, block.Username, block.UID, block.GID, block.Time.Format("2006-01-02 15:04:05"), time.Since(block.Time), blockID[:8])
			if c.json {
				return quit(exitLocked, exitErrorJSON(exitLocked, msg))
			}
			return quit(exitLocked, strings.Split(msg, "\n")...)
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func (c *call) unlock() {
	held.Lock()
	defer held.Unlock()
	if c.lockID != "" {
		c.repo.RemoveLock(c.lockID)
		held.repo = nil
		c.lockID = ""
	}
}

type who struct {
	name     string
	uid, gid int
}

func currentUser() who {
	w := who{name: "root", uid: os.Getuid(), gid: os.Getgid()}
	if u, err := user.Current(); err == nil {
		w.name = u.Username
	}
	return w
}

func hostname() string {
	h, err := os.Hostname()
	if err != nil {
		return "localhost"
	}
	return h
}

func (c *call) unlockCmd() error {
	locks, err := c.repo.Locks()
	if err != nil {
		return err
	}
	n := 0
	for id, l := range locks {
		if c.has("--remove-all") || l.Stale() {
			c.repo.RemoveLock(id)
			n++
		}
	}
	if n > 0 {
		fmt.Fprintf(c.out, "successfully removed %d locks\n", n)
	}
	return nil
}

func (c *call) list() error {
	if len(c.pos) != 1 {
		return notModelled("restic list " + strings.Join(c.pos, " "))
	}
	if err := c.lock(false); err != nil {
		return err
	}
	var ids []string
	var err error
	switch c.pos[0] {
	case "snapshots":
		ids, err = c.repo.SnapshotIDs()
	case "packs":
		ids, err = c.repo.PackIDs()
	case "locks":
		var locks map[string]Lock
		locks, err = c.repo.Locks()
		for id := range locks {
			ids = append(ids, id)
		}
		sort.Strings(ids)
	default:
		return notModelled("restic list " + c.pos[0])
	}
	if err != nil {
		return err
	}
	for _, id := range ids {
		fmt.Fprintln(c.out, id)
	}
	return nil
}

func (c *call) filter() Filter {
	var f Filter
	f.Hosts = c.all("--host", "-H")
	for _, t := range c.all("--tag") {
		f.Tags = append(f.Tags, strings.Split(t, ","))
	}
	f.Paths = c.all("--path")
	return f
}

// snapshotJSON is a snapshot as restic prints it.
func snapshotJSON(s *Snapshot, extra map[string]any) map[string]any {
	m := map[string]any{
		"time": s.Time, "tree": s.Tree, "paths": s.Paths, "hostname": s.Hostname, "username": s.Username,
		"uid": s.UID, "gid": s.GID, "program_version": s.ProgramVersion, "id": s.ID, "short_id": shortID(s.ID),
	}
	if s.Parent != "" {
		m["parent"] = s.Parent
	}
	if len(s.Tags) > 0 {
		m["tags"] = s.Tags
	}
	if len(s.Summary) > 0 {
		m["summary"] = s.Summary
	}
	for k, v := range extra {
		m[k] = v
	}
	return m
}

func (c *call) snapshots() error {
	if !c.json {
		return notModelled("restic snapshots without --json")
	}
	if len(c.pos) > 0 {
		return notModelled("restic snapshots with snapshot ids")
	}
	if err := c.lock(false); err != nil {
		return err
	}
	snaps, stderr, err := c.repo.LoadSnapshots()
	if err != nil {
		return err
	}
	for _, l := range stderr {
		fmt.Fprintln(c.errw, l)
	}
	f := c.filter()
	list := []map[string]any{}
	for _, s := range snaps {
		if f.Match(s) {
			list = append(list, snapshotJSON(s, nil))
		}
	}
	b, err := json.Marshal(list)
	if err != nil {
		return err
	}
	fmt.Fprintln(c.out, string(b))
	return nil
}

// resolve reads "<snap>" or "<snap>:<subfolder>".
func (c *call) resolve(arg string) (*Snapshot, string, error) {
	sel, sub, _ := strings.Cut(arg, ":")
	s, err := c.repo.Resolve(sel, c.filter())
	var le *loadError
	if errors.As(err, &le) {
		return nil, "", quit(exitFatal, append(le.lines, "Fatal: failed to load snapshot "+shortID(le.id)+": "+le.cause)...)
	}
	if err != nil {
		return nil, "", quit(exitFatal, "Fatal: "+err.Error())
	}
	if sub != "" {
		sub = "/" + strings.Trim(path.Clean("/"+sub), "/")
		found := false
		for _, n := range s.Nodes {
			found = found || (n.Path == sub && n.Type == "dir")
		}
		if !found {
			return nil, "", quit(exitFatal, fmt.Sprintf("Fatal: failed to find subfolder %q in snapshot %s", strings.TrimPrefix(sub, "/"), shortID(s.ID)))
		}
	}
	return s, sub, nil
}

// below lists the nodes of s at or below dir (absolute), by path.
func below(s *Snapshot, dir string) []Node {
	var out []Node
	for _, n := range s.Nodes {
		if dir == "/" || n.Path == dir || strings.HasPrefix(n.Path, dir+"/") {
			out = append(out, n)
		}
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Path < out[j].Path })
	return out
}

// under reports whether p is dir or below it.
func under(p, dir string) bool { return dir == "/" || p == dir || strings.HasPrefix(p, dir+"/") }

// goneAt is the highest of the gone trees (sorted) at or above p, "" when
// none is.
func goneAt(gone []string, p string) string {
	for _, g := range gone {
		if under(p, g) {
			return g
		}
	}
	return ""
}

// goneBelow are the gone trees strictly below p, without those below
// another of them.
func goneBelow(gone []string, p string) []string {
	var out []string
	for _, g := range gone {
		if g != p && under(g, p) && goneAt(out, g) == "" {
			out = append(out, g)
		}
	}
	return out
}

// treeGone is restic's error for the tree of dir of s that is gone.
func treeGone(s *Snapshot, dir string) string {
	return "id " + s.TreeID(dir) + " not found in repository"
}

// subfolderGone is restic's error for a subfolder below a gone tree:
// "path <the subfolder>: ..." (restic 0.19.1, run of 7 Nov; for the root
// tree it names only the subfolder's first part).
func subfolderGone(s *Snapshot, sub, g string) error {
	name := strings.TrimPrefix(sub, "/")
	if g == "/" {
		name, _, _ = strings.Cut(name, "/")
	}
	return quit(exitFatal, "path "+name+": "+treeGone(s, g))
}

func nodeJSON(n Node) map[string]any {
	m := map[string]any{
		"name": path.Base(n.Path), "type": n.Type, "path": n.Path, "uid": n.UID, "gid": n.GID, "mode": n.Mode,
		"permissions": n.Mode.String(), "mtime": n.MTime, "atime": n.MTime, "ctime": n.MTime, "inode": n.Inode,
		"message_type": "node", "struct_type": "node",
	}
	if n.Type == "file" {
		m["size"] = n.Size
	}
	if n.Type == "symlink" {
		m["linktarget"] = n.LinkTarget
	}
	return m
}

// ls prints the snapshot line, then for each path the node at that path
// and, for a directory, the nodes directly in it (all below it with
// --recursive); an absent path prints no node and still exits 0 (run of
// 6 Nov).
func (c *call) ls() error {
	if !c.json {
		return notModelled("restic ls without --json")
	}
	if len(c.pos) == 0 {
		return quit(exitFatal, "Fatal: no snapshot ID specified, specify snapshot ID or use special ID 'latest'")
	}
	if err := c.lock(false); err != nil {
		return err
	}
	s, sub, err := c.resolve(c.pos[0])
	if err != nil {
		return err
	}
	if sub != "" {
		return notModelled("restic ls of <snapshot>:<subfolder>")
	}
	b, _ := json.Marshal(snapshotJSON(s, map[string]any{"message_type": "snapshot", "struct_type": "snapshot"}))
	fmt.Fprintln(c.out, string(b))
	paths := c.pos[1:]
	if len(paths) == 0 {
		paths = []string{"/"}
	}
	recursive := c.has("--recursive")
	gone, err := c.repo.GoneTrees(s.ID)
	if err != nil {
		return err
	}
	for _, p := range paths {
		p = path.Clean("/" + p)
		// restic stops at the first tree it cannot load: one on the way
		// to p, or, listing recursively, one below it.
		stop := goneAt(gone, p)
		if b := goneBelow(gone, p); stop == "" && recursive && len(b) > 0 {
			stop = b[0]
		}
		for _, n := range s.Nodes {
			if stop != "" && (under(n.Path, stop) || n.Path > stop) {
				continue
			}
			rel := strings.TrimPrefix(n.Path, p)
			switch {
			case n.Path == p && p != "/":
			case p == "/" && n.Path != "/" && (recursive || !strings.Contains(strings.TrimPrefix(n.Path, "/"), "/")):
			case p != "/" && strings.HasPrefix(n.Path, p+"/") && (recursive || !strings.Contains(rel[1:], "/")):
			default:
				continue
			}
			b, _ := json.Marshal(nodeJSON(n))
			fmt.Fprintln(c.out, string(b))
		}
		if stop != "" {
			return quit(exitFatal, exitErrorJSON(exitFatal, treeGone(s, stop)+"\ngithub.com/restic/restic/internal/repository.(*Repository).LoadBlob"))
		}
	}
	return nil
}

// readFile reads a file node's content, or the error restic prints.
func (c *call) readFile(n Node) ([]byte, error) {
	if n.Blob == "" {
		return nil, nil
	}
	return c.repo.ReadBlob(n.Blob)
}

// dump writes one file, or a directory as a tar archive with names
// relative to it ("c/ab/ab11", "manifest.jsonl"; run of 6 Nov). A blob
// that cannot be read ends the stream there, with restic's error and
// exit 1.
func (c *call) dump() error {
	if len(c.pos) != 2 {
		return quit(exitFatal, "Fatal: no file and no snapshot ID specified")
	}
	archive := c.one("--archive", "-a")
	if archive != "" && archive != "tar" {
		return notModelled("restic dump --archive " + archive)
	}
	if err := c.lock(false); err != nil {
		return err
	}
	s, sub, err := c.resolve(c.pos[0])
	if err != nil {
		return err
	}
	base := sub
	if base == "" {
		base = "/"
	}
	want := path.Clean(path.Join(base, c.pos[1]))
	// A tree gone on the way: restic 0.19.1's words (run of 7 Nov).
	gone, err := c.repo.GoneTrees(s.ID)
	if err != nil {
		return err
	}
	if g := goneAt(gone, base); g != "" && sub != "" {
		if g == sub {
			return quit(exitFatal, fmt.Sprintf("Fatal: loading tree for snapshot %q failed: %s", c.pos[0], treeGone(s, g)))
		}
		return subfolderGone(s, sub, g)
	}
	if g := goneAt(gone, path.Dir(want)); g == "/" {
		return quit(exitFatal, fmt.Sprintf("Fatal: loading tree for snapshot %q failed: %s", s.ID, treeGone(s, g)))
	} else if g != "" {
		return quit(exitFatal, fmt.Sprintf("Fatal: cannot dump file: cannot load subtree for %q: %s", g, treeGone(s, g)))
	}
	if g := goneAt(gone, want); g != "" {
		return quit(exitFatal, "Fatal: cannot dump file: "+treeGone(s, g))
	}
	lacking := goneBelow(gone, want)
	var target *Node
	for i := range s.Nodes {
		if s.Nodes[i].Path == want {
			target = &s.Nodes[i]
		}
	}
	if want == "/" {
		target = &Node{Path: "/", Type: "dir"}
	}
	if target == nil {
		return quit(exitFatal, fmt.Sprintf("Fatal: cannot dump file: path %q not found in snapshot", strings.TrimPrefix(c.pos[1], "/")))
	}
	if target.Type == "file" && archive == "" {
		b, err := c.readFile(*target)
		if err != nil {
			return c.dumpFailed(err)
		}
		c.out.Write(b)
		return nil
	}
	if target.Type != "dir" {
		return notModelled("restic dump of a " + target.Type)
	}
	tw := tar.NewWriter(c.out)
	for _, n := range below(s, want) {
		if n.Path == want {
			continue
		}
		if g := goneAt(lacking, n.Path); g != "" {
			// restic stops before the directory's own entry (run of 7 Nov).
			tw.Flush()
			c.out.Flush()
			return quit(exitFatal, "Fatal: cannot dump file: "+treeGone(s, g))
		}
		name := strings.TrimPrefix(strings.TrimPrefix(n.Path, want), "/")
		hdr := &tar.Header{Name: name, Mode: int64(n.Mode.Perm()), ModTime: n.MTime, Uid: n.UID, Gid: n.GID, Format: tar.FormatPAX}
		var body []byte
		switch n.Type {
		case "dir":
			hdr.Typeflag, hdr.Name = tar.TypeDir, name+"/"
		case "symlink":
			hdr.Typeflag, hdr.Linkname = tar.TypeSymlink, n.LinkTarget
		default:
			// restic writes the header, then the content: a blob it
			// cannot read leaves the archive cut inside the member.
			hdr.Typeflag, hdr.Size = tar.TypeReg, int64(n.Size)
			if err := tw.WriteHeader(hdr); err != nil {
				return err
			}
			b, err := c.readFile(n)
			if err != nil {
				tw.Flush()
				c.out.Flush()
				return c.dumpFailed(err)
			}
			if _, err := tw.Write(b); err != nil {
				return err
			}
			continue
		}
		if err := tw.WriteHeader(hdr); err != nil {
			return err
		}
		if _, err := tw.Write(body); err != nil {
			return err
		}
	}
	return tw.Close()
}

func (c *call) dumpFailed(err error) error {
	var be *blobError
	if errors.As(err, &be) {
		return quit(exitFatal, append(be.lines, "Fatal: cannot dump file: "+be.msg)...)
	}
	return err
}

// restore restores the selected nodes of "<snap>[:<subfolder>]" under
// --target, matching includes relative to the subfolder (filter.go). A
// file whose blob cannot be read is reported and left out, the others are
// restored, and restic exits 1 at the end ("There were N errors").
func (c *call) restore() error {
	if len(c.pos) != 1 {
		return quit(exitFatal, "Fatal: no snapshot ID specified, specify snapshot ID or use special ID 'latest'")
	}
	target := c.one("--target", "-t")
	if target == "" {
		return quit(exitFatal, "Fatal: please specify a directory to restore to (--target)")
	}
	var pats []pattern
	for _, p := range c.all("--include", "-i") {
		if pt, ok := parsePattern(p); ok {
			pats = append(pats, pt)
		}
	}
	for _, file := range c.all("--include-file") {
		b, err := os.ReadFile(file)
		if err != nil {
			return quit(exitFatal, "Fatal: failed to read include patterns from file: "+err.Error())
		}
		for _, l := range strings.Split(string(b), "\n") {
			l = strings.TrimSpace(l)
			if l == "" || strings.HasPrefix(l, "#") {
				continue
			}
			if pt, ok := parsePattern(os.ExpandEnv(l)); ok {
				pats = append(pats, pt)
			}
		}
	}
	if err := c.lock(false); err != nil {
		return err
	}
	s, sub, err := c.resolve(c.pos[0])
	if err != nil {
		return err
	}
	root := sub
	if root == "" {
		root = "/"
	}
	rel := func(p string) string {
		if root == "/" {
			return p
		}
		return "/" + strings.TrimPrefix(strings.TrimPrefix(p, root), "/")
	}
	// A tree gone above the subfolder stops the restore; the subfolder's
	// own, or one below it, is reported and left out, as restic 0.19.1
	// does (run of 7 Nov).
	gone, err := c.repo.GoneTrees(s.ID)
	if err != nil {
		return err
	}
	var errLines []string
	nerr := 0
	lacking := goneBelow(gone, root)
	if g := goneAt(gone, root); g != "" {
		if root == "/" {
			return notModelled("restic restore of a whole snapshot whose root tree is gone")
		}
		if g != root {
			return subfolderGone(s, root, g)
		}
		lacking = []string{root}
	}
	for _, g := range lacking {
		hit := len(pats) == 0 || g == root
		for _, pt := range pats {
			hit = hit || pt.matches(rel(g)) || pt.childMayMatch(rel(g))
		}
		if hit {
			line := "ignoring error for " + rel(g) + ": " + treeGone(s, g)
			errLines = append(errLines, line, line)
			nerr += 2
		}
	}
	var nodes []Node
	for _, n := range below(s, root) {
		if g := goneAt(lacking, n.Path); g == "" || (g == n.Path && g != root) {
			nodes = append(nodes, n)
		}
	}
	selected := map[string]bool{} // matched by a pattern (or no patterns)
	needed := map[string]bool{}   // parents of selected nodes
	for _, n := range nodes {
		if n.Path == root {
			continue
		}
		r := rel(n.Path)
		hit := len(pats) == 0
		for _, pt := range pats {
			hit = hit || pt.matches(r)
		}
		if hit {
			selected[n.Path] = true
			for d := path.Dir(n.Path); d != root && d != "/" && strings.HasPrefix(d, root); d = path.Dir(d) {
				needed[d] = true
			}
		}
	}
	if err := os.MkdirAll(target, 0o700); err != nil {
		return err
	}
	fmt.Fprintf(c.out, "restoring snapshot %s of [%s] at %s by %s@%s to %s\n", shortID(s.ID), strings.Join(s.Paths, " "), s.Time, s.Username, s.Hostname, target)
	var finished, total int
	var doneBytes, totalBytes uint64
	var dirs []Node
	for _, n := range nodes {
		if n.Path == root || (!selected[n.Path] && !needed[n.Path]) {
			continue
		}
		dst := filepath.Join(target, filepath.FromSlash(rel(n.Path)))
		if selected[n.Path] {
			total++
			totalBytes += n.Size
		}
		switch n.Type {
		case "dir":
			if err := os.MkdirAll(dst, 0o700); err != nil {
				return err
			}
			dirs = append(dirs, n)
			finished++
		case "symlink":
			if err := os.Symlink(n.LinkTarget, dst); err != nil {
				return err
			}
			finished++
		default:
			if err := os.MkdirAll(filepath.Dir(dst), 0o700); err != nil {
				return err
			}
			b, err := c.readFile(n)
			if err != nil {
				var be *blobError
				if !errors.As(err, &be) {
					return err
				}
				errLines = append(errLines, be.lines...)
				errLines = append(errLines, "ignoring error for "+rel(n.Path)+": "+be.msg,
					"ignoring error for "+rel(n.Path)+": lchown "+dst+": no such file or directory")
				nerr += 2
				continue
			}
			if err := os.WriteFile(dst, b, n.Mode.Perm()); err != nil {
				return err
			}
			os.Chmod(dst, n.Mode.Perm())
			os.Chtimes(dst, n.MTime, n.MTime)
			finished++
			doneBytes += n.Size
		}
	}
	for i := len(dirs) - 1; i >= 0; i-- {
		dst := filepath.Join(target, filepath.FromSlash(rel(dirs[i].Path)))
		os.Chmod(dst, dirs[i].Mode.Perm())
		os.Chtimes(dst, dirs[i].MTime, dirs[i].MTime)
	}
	if finished == total && doneBytes == totalBytes {
		fmt.Fprintf(c.out, "Summary: Restored %d files/dirs (%s) in 0:00\n", finished, formatBytes(doneBytes))
	} else {
		fmt.Fprintf(c.out, "Summary: Restored %d / %d files/dirs (%s / %s) in 0:00\n", finished, total, formatBytes(doneBytes), formatBytes(totalBytes))
	}
	if nerr > 0 {
		return quit(exitFatal, append(errLines, fmt.Sprintf("Fatal: There were %d errors", nerr))...)
	}
	return nil
}

// formatBytes is restic's ui.FormatBytes.
func formatBytes(b uint64) string {
	switch {
	case b >= 1<<40:
		return fmt.Sprintf("%.3f TiB", float64(b)/(1<<40))
	case b >= 1<<30:
		return fmt.Sprintf("%.3f GiB", float64(b)/(1<<30))
	case b >= 1<<20:
		return fmt.Sprintf("%.3f MiB", float64(b)/(1<<20))
	case b >= 1<<10:
		return fmt.Sprintf("%.3f KiB", float64(b)/(1<<10))
	}
	return fmt.Sprintf("%d B", b)
}

// find --pack lists the file blobs (by snapshot and path) that the
// index places in the given packs, as a JSON array. A tree that is gone
// stops the walk below it: restic 0.19.1 writes "Unable to load tree" and
// the snapshot on standard output, into the array, and exits 0 (run of 7
// Nov).
func (c *call) find() error {
	if !c.has("--pack") || !c.json {
		return notModelled("restic find without --pack --json")
	}
	if len(c.pos) == 0 {
		return quit(exitFatal, "Fatal: wrong number of arguments")
	}
	if err := c.lock(false); err != nil {
		return err
	}
	want := map[string]bool{}
	for _, p := range c.pos {
		want[p] = true
	}
	ix, err := c.repo.Index()
	if err != nil {
		return err
	}
	snaps, stderr, err := c.repo.LoadSnapshots()
	if err != nil {
		return err
	}
	for _, l := range stderr {
		fmt.Fprintln(c.errw, l)
	}
	opened, items := false, 0
	for _, s := range snaps {
		gone, err := c.repo.GoneTrees(s.ID)
		if err != nil {
			return err
		}
		told := map[string]bool{}
		nodes := below(s, "/")
		for _, n := range nodes {
			if g := goneAt(gone, n.Path); g != "" {
				if !told[g] {
					told[g] = true
					fmt.Fprintf(c.out, "Unable to load tree %s\n ... which belongs to snapshot %s\n", s.TreeID(path.Dir(g)), s.ID)
				}
				continue
			}
			if n.Blob == "" || !want[ix[n.Blob]] {
				continue
			}
			b, err := json.Marshal(map[string]any{"object_type": "blob", "id": n.Blob, "path": n.Path,
				"parent_tree": s.TreeID(path.Dir(n.Path)), "snapshot": s.ID, "time": s.Time})
			if err != nil {
				return err
			}
			switch {
			case !opened:
				fmt.Fprint(c.out, "[")
				opened = true
			case items > 0:
				fmt.Fprint(c.out, ",")
			}
			c.out.Write(b)
			items++
		}
		if g := goneAt(gone, "/"); g == "/" && !told[g] {
			fmt.Fprintf(c.out, "Unable to load tree %s\n ... which belongs to snapshot %s\n", s.TreeID("/"), s.ID)
		}
	}
	if !opened {
		fmt.Fprint(c.out, "[")
	}
	fmt.Fprintln(c.out, "]")
	return nil
}

// check takes the exclusive lock (holding it for the model's
// CheckDelayMS), checks that every pack the index and the snapshots need
// exists and, with --read-data or --read-data-subset n/t, that every blob
// in the packs read hashes to its id.
func (c *call) check() error {
	readAll := c.has("--read-data")
	subset := c.one("--read-data-subset")
	n, t := 0, 0
	if subset != "" {
		a, b, ok := strings.Cut(subset, "/")
		n, _ = strconv.Atoi(a)
		t, _ = strconv.Atoi(b)
		if !ok || n < 1 || t < 1 || n > t {
			return notModelled("restic check --read-data-subset " + subset + " (only n/t)")
		}
	}
	fmt.Fprintln(c.out, "create exclusive lock for repository")
	if err := c.lock(true); err != nil {
		return err
	}
	if c.m.CheckDelayMS > 0 {
		time.Sleep(time.Duration(c.m.CheckDelayMS) * time.Millisecond)
	}
	fmt.Fprintln(c.out, "load indexes")
	ix, err := c.repo.Index()
	if err != nil {
		return err
	}
	packs, err := c.repo.PackIDs()
	if err != nil {
		return err
	}
	present := map[string]bool{}
	for _, p := range packs {
		present[p] = true
	}
	var errs []string
	fmt.Fprintln(c.out, "check all packs")
	missing := map[string]bool{}
	for _, p := range ix {
		if !present[p] {
			missing[p] = true
		}
	}
	var gone []string
	for p := range missing {
		gone = append(gone, p)
	}
	sort.Strings(gone)
	for _, p := range gone {
		errs = append(errs, "pack "+p+": does not exist")
	}
	fmt.Fprintln(c.out, "check snapshots, trees and blobs")
	snaps, stderr, err := c.repo.LoadSnapshots()
	if err != nil {
		return err
	}
	ids, _ := c.repo.SnapshotIDs()
	for _, l := range stderr {
		if strings.HasPrefix(l, "Ignoring") {
			errs = append(errs, "snapshot "+strings.TrimPrefix(l, "Ignoring "))
		}
	}
	for _, s := range snaps {
		for _, nd := range s.Nodes {
			if nd.Blob != "" && ix[nd.Blob] == "" {
				errs = append(errs, fmt.Sprintf("tree %s: file %q blob %s not found in index", s.Tree[:8], path.Base(nd.Path), nd.Blob))
			}
		}
	}
	fmt.Fprintf(c.out, "[0:00] 100.00%%  %d / %d snapshots\n", len(ids), len(ids))
	if readAll || subset != "" {
		var read []string
		for _, p := range packs {
			if readAll || subsetHas(p, n, t) {
				read = append(read, p)
			}
		}
		fmt.Fprintf(c.out, "read group #1 of %d data packs (out of total %d packs in 1 groups\n", len(read), len(packs))
		for _, p := range read {
			pk, raw, err := c.repo.readPack(p)
			if err != nil {
				errs = append(errs, "pack "+p+": "+err.Error())
				continue
			}
			var bad []string
			blobIDs := make([]string, 0, len(pk.Blobs))
			for id := range pk.Blobs {
				blobIDs = append(blobIDs, id)
			}
			sort.Strings(blobIDs)
			for _, id := range blobIDs {
				if _, err := c.repo.ReadBlob(id); err != nil {
					bad = append(bad, fmt.Sprintf("blob %s: %s", id, strings.Replace(err.Error(), "decrypting blob", "decrypting blob", 1)))
				}
			}
			if got := sum(raw); got != p {
				bad = append(bad, "unexpected pack id "+got)
			}
			if len(bad) > 0 {
				errs = append(errs, fmt.Sprintf("pack %s contains %d errors: [%s]", p, len(bad), strings.Join(bad, " ")))
			}
		}
		fmt.Fprintf(c.out, "[0:00] 100.00%%  %d / %d packs\n", len(read), len(read))
	}
	if len(errs) > 0 {
		return quit(exitFatal, append(errs, "", "The repository is damaged and must be repaired. Please follow the troubleshooting guide at https://restic.readthedocs.io/en/stable/077_troubleshooting.html .", "", "Fatal: repository contains errors")...)
	}
	fmt.Fprintln(c.out, "no errors were found")
	return nil
}

// subsetHas is restic's --read-data-subset n/t: the packs whose id's
// first byte modulo t is n-1.
func subsetHas(packID string, n, t int) bool {
	b, err := strconv.ParseUint(packID[:2], 16, 8)
	return err == nil && int(b)%t == n-1
}

// repair index rebuilds the index from the packs; repair packs IDS
// salvages the intact blobs of each pack into a new pack and removes it.
func (c *call) repair() error {
	if len(c.pos) == 0 {
		return notModelled("restic repair without a subcommand")
	}
	if err := c.lock(true); err != nil {
		return err
	}
	switch c.pos[0] {
	case "index":
		if len(c.pos) != 1 {
			return quit(exitFatal, "Fatal: repair index takes no arguments")
		}
		fmt.Fprintln(c.out, "loading indexes...\ngetting pack files to read...")
		gone, err := c.repo.RebuildIndex()
		if err != nil {
			return err
		}
		for _, p := range gone {
			fmt.Fprintln(c.errw, "removing not found pack file "+p)
		}
		fmt.Fprintln(c.out, "rebuilding index\ndone")
		return nil
	case "packs":
		ids := c.pos[1:]
		if len(ids) == 0 {
			return quit(exitFatal, "Fatal: no ids specified")
		}
		// restic 0.19 first saves a copy of every pack, as pack-<id> in
		// its working directory, and never overwrites one: a copy left by
		// an earlier run stops it, as a pack no longer in the repository
		// does.
		fmt.Fprintln(c.out, "saving backup copies of pack files to current folder")
		packs := map[string]*pack{}
		for _, id := range ids {
			pk, raw, err := c.repo.readPack(id)
			if errors.Is(err, os.ErrNotExist) {
				short := "<data/" + id[:10] + ">"
				line := fmt.Sprintf("Load(%s, 0, 0) failed: open %s: no such file or directory", short, c.repo.p("data", id))
				return quit(exitFatal, line, line, "open "+c.repo.p("data", id)+": no such file or directory")
			}
			if err != nil {
				return err
			}
			f, err := os.OpenFile("pack-"+id, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o666)
			if errors.Is(err, os.ErrExist) {
				return quit(exitFatal, "open pack-"+id+": file exists")
			}
			if err != nil {
				return err
			}
			_, err = f.Write(raw)
			if cerr := f.Close(); err == nil {
				err = cerr
			}
			if err != nil {
				return err
			}
			packs[id] = pk
		}
		fmt.Fprintln(c.out, "salvaging intact data from specified pack files")
		for _, id := range ids {
			pk := packs[id]
			good := map[string][]byte{}
			for blob := range pk.Blobs {
				b, err := c.repo.ReadBlob(blob)
				if err != nil {
					fmt.Fprintf(c.errw, "failed to load blob %s: %s\n", blob, err)
					continue
				}
				good[blob] = b
			}
			if err := os.Remove(c.repo.p("data", id)); err != nil {
				return err
			}
			if _, err := c.repo.RebuildIndex(); err != nil {
				return err
			}
			if _, err := c.repo.WritePack(good); err != nil {
				return err
			}
		}
		fmt.Fprintln(c.out, "rebuilding index\nremoving salvaged pack files\n\nUse `restic repair snapshots --forget` to remove the corrupted data blobs from all snapshots")
		return nil
	}
	return notModelled("restic repair " + c.pos[0])
}

func (c *call) stats() error {
	if !c.json {
		return notModelled("restic stats without --json")
	}
	if err := c.lock(false); err != nil {
		return err
	}
	mode := c.one("--mode")
	switch mode {
	case "raw-data":
		if len(c.pos) > 0 {
			return notModelled("restic stats --mode raw-data of chosen snapshots")
		}
		packs, err := c.repo.PackIDs()
		if err != nil {
			return err
		}
		var size, raw, blobs uint64
		for _, p := range packs {
			pk, b, err := c.repo.readPack(p)
			if err != nil {
				continue
			}
			size += uint64(len(b))
			for _, enc := range pk.Blobs {
				raw += uint64(len(enc) * 3 / 4)
				blobs++
			}
		}
		ids, _ := c.repo.SnapshotIDs()
		b, _ := json.Marshal(map[string]any{"total_size": size, "total_uncompressed_size": raw, "compression_ratio": 1,
			"compression_progress": 100, "compression_space_saving": 0, "total_blob_count": blobs, "snapshots_count": len(ids)})
		fmt.Fprintln(c.out, string(b))
		return nil
	case "restore-size":
		if len(c.pos) != 1 {
			return notModelled("restic stats --mode restore-size of other than one snapshot")
		}
		s, _, err := c.resolve(c.pos[0])
		if err != nil {
			return err
		}
		var size uint64
		count := 0
		for _, n := range s.Nodes {
			if n.Path != "/" {
				count++
			}
			size += n.Size
		}
		b, _ := json.Marshal(map[string]any{"total_size": size, "total_file_count": count, "snapshots_count": 1})
		fmt.Fprintln(c.out, string(b))
		return nil
	}
	return notModelled("restic stats --mode " + mode)
}
