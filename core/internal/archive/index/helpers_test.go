package index

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"math/rand"
	"os"
	"path/filepath"
	"sort"
	"strings"
	"testing"
	"time"

	bolt "go.etcd.io/bbolt"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

const testAID = "a3f9c2e17b4d5a608"

func testMeta() Meta {
	return Meta{
		AID: testAID, Binding: "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f", DomainID: "17",
		DomainName: "example.test", SubscriptionID: "17", SubscriptionName: "example.test",
		Account: `{"id":"5","login":"cust1","type":"customer"}`, State: "active",
		Destination: "storagebox", DestinationOwner: "provider",
	}
}

// newIndex creates an index in a fresh 0700 directory.
func newIndex(t testing.TB) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "archive", testAID, "index.db")
	if err := Create(path, testMeta()); err != nil {
		t.Fatalf("create: %v", err)
	}
	return path
}

func hexOf(seed string, n int) string {
	h := sha256.Sum256([]byte(seed))
	return hex.EncodeToString(h[:])[:n]
}

func snapHex(name string) string { return hexOf("snap "+name, 64) }
func snapID(name string) SnapID  { id, _ := ParseSnapID(snapHex(name)); return id }
func shaHex(name string) string  { return hexOf("content "+name, 64) }
func shaOf(name string) SHA      { s, _ := ParseSHA(shaHex(name)); return s }
func guidHex(name string) string { return hexOf("folder "+name, 32) }
func guidOf(name string) GUID    { g, _ := ParseGUID(guidHex(name)); return g }

func ridOf(n int) string { return fmt.Sprintf("r202611%02dT030500Z-%06x", n, n) }

func created(minute int) string {
	return time.Date(2026, 11, 6, 3, minute, 0, 0, time.UTC).Format(time.RFC3339)
}

func header(rid string, rseq uint32, batch int, kind, prev string, minute int) manifest.Header {
	return manifest.Header{
		Format: manifest.ManifestFormat, Version: manifest.Version, AID: testAID,
		Binding: "6f1c2d3e-4b5a-4c6d-8e7f-9a0b1c2d3e4f", Domain: "example.test", DomainID: "17",
		SubscriptionID: "17", RID: rid, Batch: batch, Rseq: rseq, Kind: kind, Prev: prev,
		Created: created(minute), ServerID: "host.example.test", Relical: "0.3.0",
	}
}

// testWriter is a writer with a fixed random source and a short lock wait.
func testWriter(path string, seed int64) *Writer {
	w := NewWriter(path)
	w.rand = rand.New(rand.NewSource(seed))
	w.timeout = 2 * time.Second
	return w
}

// rawDump renders every bucket's keys and values, so two indexes compare
// byte for byte at the value level. Entries of `cnew` are rendered as
// `content`: where a content's lookup entry sits is not state.
func rawDump(t testing.TB, path string) string {
	t.Helper()
	var lines []string
	err := readWith(path, time.Second, func(r *ReadTx) error {
		return r.tx.ForEach(func(name []byte, bk *bolt.Bucket) error {
			n := string(name)
			if n == "cnew" {
				n = "content"
			}
			return bk.ForEach(func(k, v []byte) error {
				lines = append(lines, fmt.Sprintf("%s %x %x", n, k, v))
				return nil
			})
		})
	})
	if err != nil {
		t.Fatalf("dump: %v", err)
	}
	sort.Strings(lines)
	return strings.Join(lines, "\n")
}

// logicalDump renders what a rebuild must reproduce, with numbers resolved
// to ids and SHA-256s: snapshots, contents (size and holding snapshot),
// mailboxes, folders (identity, names, UIDVALIDITY, alive, exempt),
// instances and runs (run id, snapshots, counts). It leaves out the
// confirmation state and the listing caches, which a rebuild resets.
func logicalDump(t testing.TB, path string) string {
	t.Helper()
	var lines []string
	add := func(format string, a ...any) { lines = append(lines, fmt.Sprintf(format, a...)) }
	err := readWith(path, time.Second, func(r *ReadTx) error {
		snapOf := func(n uint32) string {
			s, ok, err := r.SnapshotN(n)
			if err != nil || !ok {
				return fmt.Sprintf("missing-%d", n)
			}
			return s.ID.String()[:12]
		}
		if err := r.ForEachSnapshot(func(s Snapshot) error {
			add("snap %s t=%d rid=%s b=%d rseq=%d kind=%s contents=%d dap=%d state=%d",
				s.ID.String()[:12], s.Time, s.RID, s.Batch, s.Rseq, s.Kind, s.Contents, s.DataAddedPacked, s.State)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachContent(func(c Content) error {
			add("content %s size=%d snap=%s", c.SHA.String()[:12], c.Size, snapOf(c.Snap))
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachMailbox(func(m Mailbox) error {
			add("mbx %d %v inbox=%s first=%d last=%d live=%v", m.Mbx, m.Locals, m.InboxGUID, m.FirstSeen, m.LastSeen, m.Live)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachFolder(func(f Folder) error {
			add("folder %s mbx=%d %q uidv=%d alive=%v exempt=%q", f.FGUID, f.Mbx, f.Names, f.UIDValidity, f.Alive, f.Exempt)
			return nil
		}); err != nil {
			return err
		}
		if err := r.ForEachInstanceAll(func(in Instance) error {
			c, _, _ := r.ContentN(in.Content)
			add("inst %s/%d/%d %s %s size=%d recv=%d flags=%s added=%d gone=%d why=%s",
				in.FGUID, in.UIDValidity, in.UID, in.GUID, c.SHA.String()[:12], in.Size, in.Received,
				FlagString(in.Flags), in.AddedRseq, in.GoneRseq, in.GoneWhy)
			return nil
		}); err != nil {
			return err
		}
		return r.ForEachRun(func(run Run) error {
			var ids []string
			for _, n := range run.Snapshots {
				ids = append(ids, snapOf(n))
			}
			add("run %d %s snaps=%v adds=%d gones=%d", run.Rseq, run.RID, ids, run.Adds, run.Gones)
			return nil
		})
	})
	if err != nil {
		t.Fatalf("dump: %v", err)
	}
	sort.Strings(lines)
	return strings.Join(lines, "\n")
}

func diff(a, b string) string {
	al, bl := strings.Split(a, "\n"), strings.Split(b, "\n")
	in := map[string]int{}
	for _, l := range bl {
		in[l]++
	}
	var out []string
	for _, l := range al {
		if in[l] > 0 {
			in[l]--
			continue
		}
		out = append(out, "- "+l)
	}
	for l, n := range in {
		for ; n > 0; n-- {
			out = append(out, "+ "+l)
		}
	}
	sort.Strings(out)
	return strings.Join(out, "\n")
}

func copyFile(t testing.TB, from, to string) {
	t.Helper()
	b, err := os.ReadFile(from)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(to, b, 0o600); err != nil {
		t.Fatal(err)
	}
}
