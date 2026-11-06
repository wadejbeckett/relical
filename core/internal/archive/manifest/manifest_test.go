package manifest

import (
	"bytes"
	"crypto/sha256"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

const (
	tAID   = "a3f9c2e17b4d5a608"
	tRID   = "r20261106T030500Z-3fa8c2"
	tF1    = "70ec6d1c11aced6a721000006811dde9"
	tF2    = "984e0d2011aced6a761000006811dde9"
	tInbox = "d588773410aced6ade0d0000d23dd890"
)

var (
	tSHA  = strings.Repeat("54e5", 16)
	tSnap = strings.Repeat("8c1d", 16)
)

func header() Header {
	return Header{
		Format: ManifestFormat, Version: Version, AID: tAID,
		Binding: "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f", Domain: "example.test", DomainID: "17",
		SubscriptionID: "17", RID: tRID, Batch: 3, Rseq: 41, Kind: KindContent, Prev: tSnap,
		Created: "2026-11-06T03:41:12Z", ServerID: "host.example.test", Relical: "0.3.0",
	}
}

// everyLine has one line of each type after the header.
func everyLine() []Line {
	return []Line{
		&Mailbox{Mbx: 4, Local: "alice", InboxGUID: tInbox},
		&Folder{Mbx: 4, FGUID: tF1, UIDValidity: 1793960977, Name: "INBOX.Träger"},
		&Rename{FGUID: tF1, Name: "INBOX.Projects"},
		&Content{SHA: tSHA, Size: 180},
		&Add{FGUID: tF1, UID: 12, GUID: "1678874400.M1P100.host.example.test,S=180", SHA: tSHA, Size: 180, Recv: 1678874400, Flags: "S"},
		&Flags{FGUID: tF1, UID: 12, Flags: "FS"},
		&Exempt{FGUID: tF2, Restore: "20261106091200-4f2a9c1e0b3d4f5e6a7b8c9d"},
		&Removal{FGUID: tF1, UIDValidity: 1793960977, UID: 12, GUID: "1678874400.M1P100.host.example.test,S=180", SHA: tSHA,
			Job: "j20261106T041000Z-aa11bb", Removed: "2026-11-06T04:10:22Z", VerifiedSnapshot: tSnap, Reason: ReasonAge},
		&Gone{FGUID: tF1, UID: 12, Why: WhyRemoved},
		&FolderGone{FGUID: tF1},
		&MailboxGone{Mbx: 4},
	}
}

func writeManifest(t *testing.T, path string, h Header, lines []Line) Sum {
	t.Helper()
	w, err := Create(path, h)
	if err != nil {
		t.Fatalf("create: %v", err)
	}
	for _, l := range lines {
		if err := w.Write(l); err != nil {
			t.Fatalf("write %T: %v", l, err)
		}
	}
	sum, err := w.Close()
	if err != nil {
		t.Fatalf("close: %v", err)
	}
	return sum
}

func readAll(b []byte) (*Header, []Line, *End, error) {
	var got []Line
	var first Line
	h, end, err := Read(bytes.NewReader(b), func(l Line) error {
		if first == nil {
			first = l
			return nil
		}
		got = append(got, l)
		return nil
	})
	if err == nil && first != Line(h) {
		return h, got, end, errors.New("the header was not the first line given to fn")
	}
	return h, got, end, err
}

func TestManifestRoundTrip(t *testing.T) {
	path := filepath.Join(t.TempDir(), ManifestName)
	sum := writeManifest(t, path, header(), everyLine())

	b, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	if sum.SHA256 != sha256.Sum256(b) || sum.Size != int64(len(b)) {
		t.Fatalf("the sum does not describe the file")
	}
	st, _ := os.Stat(path)
	if st.Mode().Perm() != 0o600 {
		t.Fatalf("mode %v, want 0600", st.Mode().Perm())
	}
	first := strings.SplitN(string(b), "\n", 2)[0]
	if !strings.HasPrefix(first, `{"t":"header","format":"relical-archive-manifest","version":1,"aid":"a3f9c2e17b4d5a608"`) {
		t.Fatalf("header line %s", first)
	}
	lines := strings.Split(strings.TrimSuffix(string(b), "\n"), "\n")
	if last := lines[len(lines)-1]; last != `{"t":"end","lines":12,"contents":1,"adds":1,"events":7}` {
		t.Fatalf("trailer %s", last)
	}

	h, got, end, err := readAll(b)
	if err != nil {
		t.Fatalf("read: %v", err)
	}
	want := header()
	want.T = "header"
	if *h != want {
		t.Fatalf("header %+v", *h)
	}
	if end.Lines != 12 || end.Adds != 1 || end.Contents != 1 || end.Events != 7 {
		t.Fatalf("end %+v", *end)
	}
	exp := everyLine()
	for _, l := range exp {
		l.setT()
	}
	if !reflect.DeepEqual(got, exp) {
		t.Fatalf("lines differ:\n got %+v\nwant %+v", got, exp)
	}
}

func TestManifestCutAnywhereIsTruncated(t *testing.T) {
	path := filepath.Join(t.TempDir(), ManifestName)
	writeManifest(t, path, header(), everyLine())
	b, _ := os.ReadFile(path)
	for n := 0; n < len(b); n++ {
		applied := 0
		_, _, err := Read(bytes.NewReader(b[:n]), func(Line) error { applied++; return nil })
		if !errors.Is(err, ErrTruncated) {
			t.Fatalf("cut at byte %d of %d: %v, want ErrTruncated", n, len(b), err)
		}
	}
	if _, _, _, err := readAll(b); err != nil {
		t.Fatalf("the whole file: %v", err)
	}
}

func TestManifestTrailerMustMatch(t *testing.T) {
	path := filepath.Join(t.TempDir(), ManifestName)
	writeManifest(t, path, header(), everyLine())
	b, _ := os.ReadFile(path)
	lines := strings.SplitAfter(string(b), "\n")
	lines = lines[:len(lines)-1] // the empty string after the last newline

	dropped := strings.Join(append(append([]string{}, lines[:3]...), lines[4:]...), "")
	if _, _, _, err := readAll([]byte(dropped)); !errors.Is(err, ErrTruncated) {
		t.Fatalf("a line dropped from the middle: %v", err)
	}
	extra := string(b) + lines[1]
	if _, _, _, err := readAll([]byte(extra)); !errors.Is(err, ErrTruncated) {
		t.Fatalf("a line after the trailer: %v", err)
	}
	wrong := strings.Replace(string(b), `"events":7`, `"events":6`, 1)
	if _, _, _, err := readAll([]byte(wrong)); !errors.Is(err, ErrTruncated) {
		t.Fatalf("a wrong count: %v", err)
	}
	moved := strings.Join(append([]string{lines[0], lines[len(lines)-1]}, lines[1:len(lines)-1]...), "")
	if _, _, _, err := readAll([]byte(moved)); !errors.Is(err, ErrTruncated) {
		t.Fatalf("the trailer moved up: %v", err)
	}
}

func TestManifestReaderRefusesMalformedLines(t *testing.T) {
	path := filepath.Join(t.TempDir(), ManifestName)
	writeManifest(t, path, header(), []Line{&Mailbox{Mbx: 4, Local: "alice", InboxGUID: tInbox}})
	b, _ := os.ReadFile(path)
	lines := strings.SplitAfter(string(b), "\n")
	cases := map[string]string{
		"unknown field":    `{"t":"mailbox","mbx":4,"local":"alice","inbox_guid":"` + tInbox + `","extra":1}` + "\n",
		"unknown type":     `{"t":"mystery","mbx":4}` + "\n",
		"bad local part":   `{"t":"mailbox","mbx":4,"local":"-alice","inbox_guid":"` + tInbox + `"}` + "\n",
		"not json":         "not json\n",
		"second header":    lines[0],
		"too long":         `{"t":"mailbox","local":"` + strings.Repeat("a", MaxLine) + `"}` + "\n",
		"trailing garbage": `{"t":"mailbox","mbx":4,"local":"alice","inbox_guid":"` + tInbox + `"} {}` + "\n",
	}
	for name, l := range cases {
		doc := lines[0] + l + lines[2]
		if _, _, _, err := readAll([]byte(doc)); !errors.Is(err, ErrInvalid) {
			t.Errorf("%s: %v, want ErrInvalid", name, err)
		}
	}
	if _, _, _, err := readAll([]byte(lines[1] + lines[2])); !errors.Is(err, ErrInvalid) {
		t.Errorf("no header: %v", err)
	}
}

func TestManifestWriterRefusesWhatTheReaderWould(t *testing.T) {
	dir := t.TempDir()
	bad := header()
	bad.AID = "a3f9"
	if _, err := Create(filepath.Join(dir, "x"), bad); !errors.Is(err, ErrInvalid) {
		t.Fatalf("bad header: %v", err)
	}
	if _, err := os.Stat(filepath.Join(dir, "x")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("a refused header left a file")
	}
	path := filepath.Join(dir, ManifestName)
	w, err := Create(path, header())
	if err != nil {
		t.Fatal(err)
	}
	refused := []Line{
		&Add{FGUID: tF1, UID: 1, GUID: "a/b", SHA: tSHA, Size: 1, Flags: "S"},
		&Add{FGUID: tF1, UID: 1, GUID: "g", SHA: tSHA, Size: 1, Flags: "SF"},
		&Add{FGUID: tF1, UID: 0, GUID: "g", SHA: tSHA, Size: 1},
		&Add{FGUID: tF1, UID: 1, GUID: "g\x01", SHA: tSHA, Size: 1},
		&Content{SHA: "54E5" + tSHA[4:], Size: 1},
		&Gone{FGUID: tF1, UID: 1, Why: "deleted"},
		&Folder{Mbx: 1, FGUID: tF1, UIDValidity: 1, Name: "a\nb"},
		&Removal{FGUID: tF1, UIDValidity: 1, UID: 1, GUID: "g", SHA: tSHA, Job: "j1", Removed: "2026-11-06T04:10:22Z", VerifiedSnapshot: tSnap, Reason: ReasonAge},
		&Removal{FGUID: tF1, UID: 12, GUID: "1678874400.M1P100.host.example.test,S=180", SHA: tSHA,
			Job: "j20261106T041000Z-aa11bb", Removed: "2026-11-06T04:10:22Z", VerifiedSnapshot: tSnap, Reason: ReasonAge},
		&Header{},
	}
	for _, l := range refused {
		if err := w.Write(l); !errors.Is(err, ErrInvalid) {
			t.Errorf("%#v: %v, want ErrInvalid", l, err)
		}
	}
	if _, err := w.Close(); err != nil {
		t.Fatal(err)
	}
	if _, err := Create(path, header()); !errors.Is(err, os.ErrExist) {
		t.Fatalf("an existing manifest was not refused: %v", err)
	}
	b, _ := os.ReadFile(path)
	if _, got, _, err := readAll(b); err != nil || len(got) != 0 {
		t.Fatalf("refused lines reached the file: %v %v", got, err)
	}
}

func TestReadHeaderReadsOnlyTheFirstLine(t *testing.T) {
	path := filepath.Join(t.TempDir(), ManifestName)
	writeManifest(t, path, header(), everyLine())
	b, _ := os.ReadFile(path)
	cut := b[:bytes.IndexByte(b, '\n')+1]
	h, err := ReadHeader(bytes.NewReader(cut))
	if err != nil || h.Rseq != 41 || h.Batch != 3 {
		t.Fatalf("header %+v, %v", h, err)
	}
}

func ckLines() []CkLine {
	return []CkLine{
		&CkSnap{N: 1, ID: tSnap, Time: 1793960977, RID: tRID, Batch: 1, Rseq: 1, Kind: KindContent, Contents: 1, DataAddedPacked: 99, State: "ok"},
		&CkMailbox{Mbx: 4, Locals: []string{"alice"}, InboxGUID: tInbox, FirstSeen: 1, LastSeen: 2, Live: true},
		&CkFolder{FGUID: tF1, Mbx: 4, Names: []string{"INBOX"}, UIDValidity: 7, Alive: true},
		&CkFolder{FGUID: tF2, Mbx: 4, Names: []string{"INBOX.Restored 2026-11-06 4f2a9c1e"}, UIDValidity: 8, Alive: true},
		&CkContent{SHA: tSHA, Size: 180, Snapshot: tSnap},
		&CkInst{FGUID: tF1, UIDValidity: 7, UID: 1, GUID: "g1", SHA: tSHA, Size: 180, Recv: 5, Flags: "S", AddedRseq: 1},
		&CkInst{FGUID: tF1, UIDValidity: 7, UID: 2, GUID: "g2", SHA: tSHA, Size: 180, Recv: 5, AddedRseq: 1, GoneRseq: 1, Why: WhyMailbox},
		&CkRun{Rseq: 1, RID: tRID, Start: 1, End: 2, Result: "ok", Snapshots: []string{tSnap}, Adds: 2, Gones: 1},
		&CkExempt{FGUID: tF2, Restore: "20261106091200-4f2a9c1e0b3d4f5e6a7b8c9d"},
	}
}

func writeCheckpoint(t *testing.T, path string, lines []CkLine) Sum {
	t.Helper()
	w, err := CreateCheckpoint(path, CheckpointHeader{Format: CheckpointFormat, Version: Version, AID: tAID, Created: "2026-11-06T03:41:12Z"})
	if err != nil {
		t.Fatal(err)
	}
	for _, l := range lines {
		if err := w.Write(l); err != nil {
			t.Fatalf("write %T: %v", l, err)
		}
	}
	s, err := w.Close(1)
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func TestCheckpointRoundTripAndOrder(t *testing.T) {
	dir := t.TempDir()
	p1, p2 := filepath.Join(dir, "1"), filepath.Join(dir, "2")
	s1 := writeCheckpoint(t, p1, ckLines())
	s2 := writeCheckpoint(t, p2, ckLines())
	if s1 != s2 {
		t.Fatalf("two checkpoints of the same state differ")
	}
	b, _ := os.ReadFile(p1)
	var got []CkLine
	_, end, err := ReadCheckpoint(bytes.NewReader(b), func(l CkLine) error { got = append(got, l); return nil })
	if err != nil {
		t.Fatalf("read: %v", err)
	}
	exp := ckLines()
	for _, l := range exp {
		l.ckSet()
	}
	if !reflect.DeepEqual(got, exp) {
		t.Fatalf("lines differ:\n got %+v\nwant %+v", got, exp)
	}
	if end.Lines != 10 || end.ThroughRseq != 1 || len(end.Snapshots) != 1 || end.Snapshots[0] != tSnap {
		t.Fatalf("end %+v", *end)
	}

	w, err := CreateCheckpoint(filepath.Join(dir, "3"), CheckpointHeader{Format: CheckpointFormat, Version: Version, AID: tAID, Created: "2026-11-06T03:41:12Z"})
	if err != nil {
		t.Fatal(err)
	}
	l := ckLines()
	if err := w.Write(l[2]); err != nil {
		t.Fatal(err)
	}
	if err := w.Write(l[1]); !errors.Is(err, ErrInvalid) {
		t.Fatalf("a mailbox after a folder: %v", err)
	}
	if err := w.Write(l[2]); !errors.Is(err, ErrInvalid) {
		t.Fatalf("the same key twice: %v", err)
	}
	w.Abort()
	if _, err := os.Stat(filepath.Join(dir, "3")); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("an aborted checkpoint is left")
	}

	lines := strings.SplitAfter(string(b), "\n")
	swapped := append([]string{}, lines...)
	swapped[5], swapped[6] = swapped[6], swapped[5]
	if _, _, err := ReadCheckpoint(strings.NewReader(strings.Join(swapped, "")), nil); !errors.Is(err, ErrInvalid) {
		t.Fatalf("an unsorted file: %v", err)
	}
	for n := 0; n < len(b); n++ {
		if _, _, err := ReadCheckpoint(bytes.NewReader(b[:n]), nil); !errors.Is(err, ErrTruncated) {
			t.Fatalf("cut at %d: %v", n, err)
		}
	}
	short := strings.Replace(string(b), `"snapshots":["`+tSnap+`"]}`, `"snapshots":[]}`, 1)
	if _, _, err := ReadCheckpoint(strings.NewReader(short), nil); !errors.Is(err, ErrTruncated) {
		t.Fatalf("a trailer without the snapshot: %v", err)
	}
}

func TestCheckpointRefusesAThroughRseqOlderThanItsRuns(t *testing.T) {
	path := filepath.Join(t.TempDir(), CheckpointName)
	w, err := CreateCheckpoint(path, CheckpointHeader{Format: CheckpointFormat, Version: Version, AID: tAID, Created: "2026-11-06T03:41:12Z"})
	if err != nil {
		t.Fatal(err)
	}
	if err := w.Write(&CkRun{Rseq: 5, RID: tRID, Result: "ok"}); err != nil {
		t.Fatal(err)
	}
	if _, err := w.Close(4); !errors.Is(err, ErrInvalid) {
		t.Fatalf("through 4 with run 5: %v", err)
	}
	if _, err := os.Stat(path); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("the refused checkpoint is left")
	}
}

func TestHexIdentifiers(t *testing.T) {
	for s, want := range map[string]bool{
		tSHA:              true,
		tSHA[:63]:         false,
		tSHA + "0":        false,
		"54E5" + tSHA[4:]: false,
		"g" + tSHA[1:]:    false,
		"":                false,
	} {
		if ValidSHA(s) != want {
			t.Errorf("ValidSHA(%q) = %v", s, !want)
		}
	}
	for s, want := range map[string]bool{tF1: true, tF1[:31]: false, tF1[:31] + "A": false, tF1[:31] + "/": false} {
		if ValidGUID(s) != want {
			t.Errorf("ValidGUID(%q) = %v", s, !want)
		}
	}
}
