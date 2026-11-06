//go:build integration

package testutil_test

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"testing"

	"github.com/wadejbeckett/relical/core/internal/testutil"
)

// The fake restic against the pinned restic 0.19.1: one scenario of every
// form the archive pipeline relies on (plan 3.2, 5.6, 5.7) runs on both,
// and what each observably did must be the same. A fake that matched an
// include line, listed a snapshot or failed on a missing pack otherwise
// than restic does fails here.
func TestFakeResticBehavesAsRestic(t *testing.T) {
	real := os.Getenv("RELICAL_RESTIC")
	if real == "" {
		t.Fatal("RELICAL_RESTIC is not set (make integration sets it)")
	}
	fake := testutil.NewRestic(t)
	want := observeRestic(t, real, nil)
	t.Logf("restic 0.19.1 showed %+v", want)
	got := observeRestic(t, fake.Bin, fake.Env())
	wv, gv := reflect.ValueOf(want), reflect.ValueOf(got)
	for i := 0; i < wv.NumField(); i++ {
		if !reflect.DeepEqual(wv.Field(i).Interface(), gv.Field(i).Interface()) {
			t.Errorf("%s:\nrestic %#v\nfake   %#v", wv.Type().Field(i).Name, wv.Field(i).Interface(), gv.Field(i).Interface())
		}
	}
}

// observation is what one scenario showed, with every id and temporary
// path taken out.
type observation struct {
	Init, Backup       int
	SnapshotPaths      []string
	Includes           map[string][]string // include line -> files restored (exit code first)
	PrefixedSummary    bool                // "Restored 0 files/dirs" for the prefixed line
	LsFile, LsAbsent   []string            // node lines (type path), exit code first
	LsDir              []string
	DumpNames          []string
	DryRun             []string // exit, dry_run, snapshots before and after
	Exit3              []string // exit, then the stderr items
	Config             []string
	WrongPassword      int
	NoRepository       int
	Unreadable         []string // exit, loaded, listed, stderr shape
	Corrupt            []string
	FindPaths          []string
	MissingPackDump    []string
	MissingPackRestore []string
	MissingPackCheck   []string
	MissingPackRepair  []string
	AfterRepairBackup  []string
}

type resticRun struct {
	t    *testing.T
	bin  string
	env  []string
	repo string
}

func (r *resticRun) run(args ...string) (string, string, int) {
	r.t.Helper()
	cmd := exec.Command(r.bin, args...)
	cmd.Env = r.env
	var out, errb bytes.Buffer
	cmd.Stdout, cmd.Stderr = &out, &errb
	err := cmd.Run()
	var ee *exec.ExitError
	if errors.As(err, &ee) {
		return out.String(), errb.String(), ee.ExitCode()
	}
	if err != nil {
		r.t.Fatal(err)
	}
	return out.String(), errb.String(), 0
}

func observeRestic(t *testing.T, bin string, extra map[string]string) observation {
	dir := t.TempDir()
	repo := filepath.Join(dir, "repo")
	pw := filepath.Join(dir, "pw")
	os.WriteFile(pw, []byte("0123456789abcdef\n"), 0o600)
	env := []string{"PATH=" + os.Getenv("PATH"), "HOME=" + dir, "RESTIC_REPOSITORY=" + repo, "RESTIC_PASSWORD_FILE=" + pw, "RESTIC_CACHE_DIR=" + filepath.Join(dir, "cache")}
	for k, v := range extra {
		env = append(env, k+"="+v)
	}
	r := &resticRun{t: t, bin: bin, env: env, repo: repo}
	stage := filepath.Join(dir, "stage")
	for name, body := range map[string]string{"c/ab/ab11": "one", "c/cd/cd22": "two", "manifest.jsonl": "{\"x\":1}\n"} {
		p := filepath.Join(stage, name)
		os.MkdirAll(filepath.Dir(p), 0o700)
		os.WriteFile(p, []byte(body), 0o600)
	}
	rel := func(s string) string {
		return strings.ReplaceAll(strings.ReplaceAll(s, stage, "<stage>"), dir, "<dir>")
	}
	var o observation
	_, _, o.Init = r.run("init", "--repository-version", "2")
	out, _, code := r.run("backup", "--json", "--no-cache", "--host", "srv1", "--tag", "archive", "--tag", "kind:content", stage)
	o.Backup = code
	snap := summaryID(t, out)
	snaps := r.snapshots()
	if len(snaps) == 1 {
		for _, p := range snaps[0].Paths {
			o.SnapshotPaths = append(o.SnapshotPaths, rel(p))
		}
	}
	sub := snap + ":" + strings.TrimPrefix(stage, "/")
	o.Includes = map[string][]string{}
	for _, line := range []string{"/c/ab/ab11", "/c", "ab11", "c/ab", "/c/a?/*", "/c/ab/ab1", "/c/ab/ab11/", "**/cd22", `/c/\a\b/ab11`, stage + "/c/ab/ab11"} {
		inc := filepath.Join(dir, "include")
		os.WriteFile(inc, []byte(line+"\n"), 0o600)
		target := filepath.Join(dir, "t-"+fmt.Sprint(len(o.Includes)))
		out, _, code := r.run("restore", "--no-cache", sub, "--target", target, "--include-file", inc)
		o.Includes[rel(line)] = append([]string{fmt.Sprint(code)}, filesUnder(t, target)...)
		if line == stage+"/c/ab/ab11" {
			o.PrefixedSummary = strings.Contains(out, "Restored 0 files/dirs")
		}
	}
	lsNodes := func(args ...string) []string {
		out, _, code := r.run(append([]string{"ls", "--json", "--no-cache"}, args...)...)
		res := []string{fmt.Sprint(code)}
		for _, l := range strings.Split(strings.TrimSpace(out), "\n") {
			var n struct {
				MessageType string `json:"message_type"`
				Type        string `json:"type"`
				Path        string `json:"path"`
			}
			if json.Unmarshal([]byte(l), &n) == nil && n.MessageType == "node" {
				res = append(res, n.Type+" "+rel(n.Path))
			}
		}
		return res
	}
	o.LsFile = lsNodes(snap, stage+"/c/ab/ab11")
	o.LsAbsent = lsNodes(snap, stage+"/c/ab/zz")
	o.LsDir = lsNodes(snap, stage+"/c")
	out, _, code = r.run("dump", "--no-cache", "--archive", "tar", sub, "/")
	names, err := tarNames(t, []byte(out))
	o.DumpNames = append([]string{fmt.Sprint(code, err)}, names...)
	out, _, code = r.run("backup", "--json", "--no-cache", "--dry-run", stage)
	o.DryRun = []string{fmt.Sprint(code), fmt.Sprint(strings.Contains(out, `"dry_run":true`)), fmt.Sprint(len(r.listSnapshots()))}

	bad := filepath.Join(dir, "s3", "bad")
	os.MkdirAll(filepath.Dir(bad), 0o700)
	os.WriteFile(bad, []byte("b"), 0o600)
	os.WriteFile(filepath.Join(dir, "s3", "ok"), []byte("a"), 0o600)
	os.Chmod(bad, 0)
	_, stderr, code := r.run("backup", "--json", "--no-cache", filepath.Join(dir, "s3"), filepath.Join(dir, "nope"))
	os.Chmod(bad, 0o600)
	o.Exit3 = []string{fmt.Sprint(code)}
	for _, l := range strings.Split(strings.TrimSpace(stderr), "\n") {
		var item struct {
			MessageType string `json:"message_type"`
			Code        int    `json:"code"`
			Item        string `json:"item"`
			Error       struct{ Message string }
		}
		if json.Unmarshal([]byte(l), &item) != nil {
			o.Exit3 = append(o.Exit3, "text: "+rel(l))
			continue
		}
		o.Exit3 = append(o.Exit3, fmt.Sprintf("%s %d %s %s", item.MessageType, item.Code, rel(item.Item), rel(item.Error.Message)))
	}

	out, _, code = r.run("cat", "config")
	var cfg struct {
		Version int    `json:"version"`
		ID      string `json:"id"`
	}
	json.Unmarshal([]byte(out), &cfg)
	o.Config = []string{fmt.Sprint(code), fmt.Sprint(cfg.Version), fmt.Sprint(len(cfg.ID))}
	wrong := filepath.Join(dir, "wrong")
	os.WriteFile(wrong, []byte("nope\n"), 0o600)
	_, _, o.WrongPassword = r.run("--password-file", wrong, "--no-cache", "snapshots", "--json")
	_, _, o.NoRepository = r.run("-r", filepath.Join(dir, "none"), "cat", "config")

	ids := r.listSnapshots()
	sort.Strings(ids)
	victim := snap
	sp := filepath.Join(repo, "snapshots", victim)
	os.Chmod(sp, 0)
	o.Unreadable = r.loadShape(victim, ids)
	os.Chmod(sp, 0o600)
	saved, _ := os.ReadFile(sp)
	os.WriteFile(sp, []byte("garbage"), 0o600)
	o.Corrupt = r.loadShape(victim, ids)
	os.WriteFile(sp, saved, 0o600)

	packOf := map[string]string{}
	packs, _, _ := r.run("list", "packs", "--no-cache")
	for _, p := range strings.Fields(packs) {
		out, _, _ := r.run("find", "--no-cache", "--pack", p, "--json")
		var objs []struct {
			ObjectType string `json:"object_type"`
			Path       string `json:"path"`
			Snapshot   string `json:"snapshot"`
		}
		json.Unmarshal([]byte(out), &objs)
		for _, ob := range objs {
			if ob.ObjectType == "blob" && ob.Snapshot == snap {
				o.FindPaths = append(o.FindPaths, rel(ob.Path))
				packOf[ob.Path] = p
			}
		}
	}
	sort.Strings(o.FindPaths)
	victimPack := packOf[stage+"/c/ab/ab11"]
	filepath.Walk(filepath.Join(repo, "data"), func(p string, info os.FileInfo, err error) error {
		if err == nil && info.Name() == victimPack {
			os.Remove(p)
		}
		return nil
	})
	out, stderr, code = r.run("dump", "--no-cache", "--archive", "tar", sub, "/")
	names, err = tarNames(t, []byte(out))
	o.MissingPackDump = append([]string{fmt.Sprint(code, err != nil), fmt.Sprint(strings.Contains(stderr, "Fatal: cannot dump file: ReadFull(<data/"+victimPack[:10]+">)"))}, names...)
	inc := filepath.Join(dir, "include")
	os.WriteFile(inc, []byte("/c/ab/ab11\n"), 0o600)
	target := filepath.Join(dir, "t-missing")
	_, stderr, code = r.run("restore", "--no-cache", sub, "--target", target, "--include-file", inc)
	o.MissingPackRestore = append([]string{fmt.Sprint(code),
		fmt.Sprint(strings.Contains(stderr, "ignoring error for /c/ab/ab11: ReadFull(<data/"+victimPack[:10]+">)")),
		fmt.Sprint(strings.Contains(stderr, "Fatal: There were 2 errors"))}, filesUnder(t, target)...)
	_, stderr, code = r.run("check", "--no-cache")
	o.MissingPackCheck = []string{fmt.Sprint(code), fmt.Sprint(strings.Contains(stderr, "pack "+victimPack+": does not exist")), fmt.Sprint(strings.Contains(stderr, "Fatal: repository contains errors"))}
	out, stderr, code = r.run("repair", "index", "--no-cache")
	o.MissingPackRepair = []string{fmt.Sprint(code), fmt.Sprint(strings.Contains(out, "removing not found pack file "+victimPack)),
		fmt.Sprint(strings.Contains(stderr, "removing not found pack file "+victimPack))}
	// The next backup of the unchanged stage stores the lost blobs again,
	// reporting each file, and exits 3; the new snapshot reads back.
	out, stderr, code = r.run("backup", "--json", "--no-cache", "--host", "srv1", "--tag", "archive", "--tag", "kind:content", stage)
	o.AfterRepairBackup = []string{fmt.Sprint(code)}
	for _, l := range strings.Split(strings.TrimSpace(stderr), "\n") {
		var item struct {
			MessageType string `json:"message_type"`
			Code        int    `json:"code"`
			Item        string `json:"item"`
			Error       struct{ Message string }
		}
		json.Unmarshal([]byte(l), &item)
		o.AfterRepairBackup = append(o.AfterRepairBackup, fmt.Sprintf("%s %d %s %s", item.MessageType, item.Code, rel(item.Item), rel(item.Error.Message)))
	}
	sort.Strings(o.AfterRepairBackup[1:])
	again := summaryID(t, out)
	dumped, _, code := r.run("dump", "--no-cache", again, stage+"/c/ab/ab11")
	o.AfterRepairBackup = append(o.AfterRepairBackup, fmt.Sprint(code), dumped, fmt.Sprint(len(r.listSnapshots())))
	return o
}

func summaryID(t *testing.T, out string) string {
	t.Helper()
	for _, l := range strings.Split(out, "\n") {
		var s struct {
			MessageType string `json:"message_type"`
			SnapshotID  string `json:"snapshot_id"`
		}
		if json.Unmarshal([]byte(l), &s) == nil && s.MessageType == "summary" {
			return s.SnapshotID
		}
	}
	t.Fatalf("no summary in %s", out)
	return ""
}

type snapRow struct {
	ID    string   `json:"id"`
	Paths []string `json:"paths"`
}

func (r *resticRun) snapshots() []snapRow {
	out, _, _ := r.run("snapshots", "--json", "--no-cache")
	var rows []snapRow
	json.Unmarshal([]byte(out), &rows)
	return rows
}

func (r *resticRun) listSnapshots() []string {
	out, _, _ := r.run("list", "snapshots", "--no-cache")
	return strings.Fields(out)
}

// loadShape is how snapshots --json and list snapshots treat one
// snapshot file restic cannot load.
func (r *resticRun) loadShape(victim string, ids []string) []string {
	out, stderr, code := r.run("snapshots", "--json", "--no-cache")
	var rows []snapRow
	json.Unmarshal([]byte(out), &rows)
	loaded := false
	for _, row := range rows {
		loaded = loaded || row.ID == victim
	}
	listed := r.listSnapshots()
	sort.Strings(listed)
	return []string{
		fmt.Sprint(code), fmt.Sprint(len(rows)), fmt.Sprint(loaded), fmt.Sprint(reflect.DeepEqual(listed, ids)),
		fmt.Sprint(strings.Contains(stderr, fmt.Sprintf("Ignoring %q: failed to load snapshot %s: ", victim, victim[:8]))),
		fmt.Sprint(strings.Count(stderr, "Load(<snapshot/"+victim[:10]+">, 0, 0) failed")),
		fmt.Sprint(strings.Contains(stderr, "LoadRaw(<snapshot/"+victim[:10]+">): invalid data returned")),
	}
}
