package index

import (
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

const (
	scaleInstances = 1_000_000
	scaleFolders   = 10
	scaleBatch     = 50_000 // batch_max_contents of the contract's sample configuration
	heapLimit      = 100 << 20
)

// heapWatch samples the Go heap until stopped and keeps the peak.
type heapWatch struct {
	peak atomic.Uint64
	stop chan struct{}
	wg   sync.WaitGroup
}

func watchHeap() *heapWatch {
	h := &heapWatch{stop: make(chan struct{})}
	runtime.GC()
	h.wg.Add(1)
	go func() {
		defer h.wg.Done()
		var ms runtime.MemStats
		tick := time.NewTicker(2 * time.Millisecond)
		defer tick.Stop()
		for {
			runtime.ReadMemStats(&ms)
			if ms.HeapAlloc > h.peak.Load() {
				h.peak.Store(ms.HeapAlloc)
			}
			select {
			case <-h.stop:
				return
			case <-tick.C:
			}
		}
	}()
	return h
}

func (h *heapWatch) done() uint64 {
	close(h.stop)
	h.wg.Wait()
	return h.peak.Load()
}

func scaleSHA(i int) string {
	var b [8]byte
	binary.BigEndian.PutUint64(b[:], uint64(i))
	s := sha256.Sum256(b[:])
	return hex.EncodeToString(s[:])
}

// millionInstances records one million message instances of one mailbox in
// ten folders, in batches of 50,000 new contents, then merge-joins every
// folder against a listing in which every thousandth message is gone and a
// hundred are new. It then writes a checkpoint and rebuilds the index twice,
// from the checkpoint and from the twenty manifests alone. It fails when the
// Go heap exceeds 100 MB at any sample of any of these steps.
func millionInstances(tb testing.TB) {
	path := newIndex(tb)
	w := NewWriter(path)
	rid := ridOf(1)
	if _, err := w.StartRun(rid, 1); err != nil {
		tb.Fatal(err)
	}
	perFolder := scaleInstances / scaleFolders
	folders := make([]string, scaleFolders)
	for i := range folders {
		folders[i] = guidHex(fmt.Sprintf("scale %d", i))
	}
	inbox := hexOf("inbox scale", 32)
	stage := tb.TempDir()
	var sources []ReplaySource

	heap := watchHeap()
	start := time.Now()
	prev := ""
	for batch, n := 1, 0; n < scaleInstances; batch++ {
		lines := make([]manifest.Line, 0, 2*scaleBatch+scaleFolders+1)
		if batch == 1 {
			lines = append(lines, &manifest.Mailbox{Mbx: 1, Local: "alice", InboxGUID: inbox})
			for i, f := range folders {
				lines = append(lines, &manifest.Folder{Mbx: 1, FGUID: f, UIDValidity: 1, Name: fmt.Sprintf("INBOX.F%d", i)})
			}
		}
		for j := 0; j < scaleBatch && n < scaleInstances; j, n = j+1, n+1 {
			sha := scaleSHA(n)
			size := uint64(1000 + n%50000)
			lines = append(lines,
				&manifest.Content{SHA: sha, Size: size},
				&manifest.Add{FGUID: folders[n/perFolder], UID: uint32(n%perFolder) + 1,
					GUID: fmt.Sprintf("%d.M%dP1.host.example.test,S=%d", 1600000000+n, n, size),
					SHA:  sha, Size: size, Recv: int64(1600000000 + n), Flags: "S"})
		}
		id := snapID(fmt.Sprintf("scale %d", batch))
		mpath := filepath.Join(stage, fmt.Sprintf("manifest-%d.jsonl", batch))
		mw, err := manifest.Create(mpath, header(rid, 1, batch, manifest.KindContent, prev, 10))
		if err != nil {
			tb.Fatal(err)
		}
		for _, l := range lines {
			if err := mw.Write(l); err != nil {
				tb.Fatal(err)
			}
		}
		sum, err := mw.Close()
		if err != nil {
			tb.Fatal(err)
		}
		lines = nil
		if _, err := w.CommitBatch(Batch{Snapshot: id, Time: 1, Manifest: mpath,
			Pending: &Pending{Stage: "/stage", ManifestSHA: sum.SHA256, ManifestSize: sum.Size}}); err != nil {
			tb.Fatalf("batch %d: %v", batch, err)
		}
		sources = append(sources, ReplaySource{Snapshot: id, Time: 1, Manifest: mpath})
		prev = id.String()
	}
	inserted := time.Since(start)

	start = time.Now()
	var both, listed, indexOnly int
	err := w.View(func(r *ReadTx) error {
		for _, f := range folders {
			g, _ := ParseGUID(f)
			uid := uint32(0)
			next := func() (Listed, bool, error) {
				uid++
				if uid%1000 == 0 {
					uid++
				}
				if uid > uint32(perFolder)+100 {
					return Listed{}, false, nil
				}
				return Listed{UID: uid, GUID: "x"}, true, nil
			}
			if err := r.JoinFolder(g, next, func(l *Listed, in *Instance) error {
				switch {
				case l != nil && in != nil:
					both++
				case l != nil:
					listed++
				default:
					indexOnly++
				}
				return nil
			}); err != nil {
				return err
			}
		}
		return nil
	})
	if err != nil {
		tb.Fatal(err)
	}
	joined := time.Since(start)
	peak := heap.done()
	checkHeap(tb, "recording and joining", peak)

	gone := scaleFolders * (perFolder / 1000)
	if both != scaleInstances-gone || indexOnly != gone || listed != scaleFolders*100 {
		tb.Fatalf("join: %d in both, %d only listed, %d only in the index", both, listed, indexOnly)
	}
	st, err := os.Stat(path)
	if err != nil {
		tb.Fatal(err)
	}
	tb.Logf("%d instances: index.db %d MB, inserted in %v, joined in %v, peak Go heap %d MB",
		scaleInstances, st.Size()>>20, inserted.Round(time.Millisecond), joined.Round(time.Millisecond), peak>>20)

	// The checkpoint, written from one read transaction and recorded as
	// the run's last snapshot.
	cpID := snapID("scale checkpoint")
	cpManifest := filepath.Join(stage, "manifest-cp.jsonl")
	mw, err := manifest.Create(cpManifest, header(rid, 1, len(sources)+1, manifest.KindCheckpoint, prev, 20))
	if err != nil {
		tb.Fatal(err)
	}
	if _, err := mw.Close(); err != nil {
		tb.Fatal(err)
	}
	cp := &ReplaySource{Snapshot: cpID, Time: 2, Manifest: cpManifest, Checkpoint: filepath.Join(stage, manifest.CheckpointName)}
	heap = watchHeap()
	start = time.Now()
	if err := w.View(func(r *ReadTx) error {
		_, _, err := r.WriteCheckpoint(cp.Checkpoint, time.Unix(1700000000, 0))
		return err
	}); err != nil {
		tb.Fatal(err)
	}
	peak = heap.done()
	tb.Logf("checkpoint written in %v, peak Go heap %d MB", time.Since(start).Round(time.Millisecond), peak>>20)
	checkHeap(tb, "writing the checkpoint", peak)
	if _, err := w.CommitBatch(Batch{Snapshot: cpID, Time: 2, Manifest: cpManifest}); err != nil {
		tb.Fatal(err)
	}

	rebuild := func(name string, cp *ReplaySource) {
		path := newIndex(tb)
		heap := watchHeap()
		start := time.Now()
		res, err := Replay(path, cp, sources, ReplayOptions{Now: 3})
		peak := heap.done()
		if err != nil {
			tb.Fatalf("rebuild %s: %v", name, err)
		}
		if res.Skipped != 0 || len(res.Truncated) != 0 || len(res.Unreadable) != 0 {
			tb.Fatalf("rebuild %s: %+v", name, res)
		}
		n := 0
		if err := Read(path, func(r *ReadTx) error {
			return r.ForEachInstanceAll(func(Instance) error { n++; return nil })
		}); err != nil {
			tb.Fatal(err)
		}
		if n != scaleInstances {
			tb.Fatalf("rebuild %s: %d instances", name, n)
		}
		tb.Logf("rebuilt %s in %v, peak Go heap %d MB", name, time.Since(start).Round(time.Millisecond), peak>>20)
		checkHeap(tb, "rebuilding "+name, peak)
	}
	rebuild("from the checkpoint", cp)
	rebuild("from the manifests", nil)
}

func checkHeap(tb testing.TB, what string, peak uint64) {
	tb.Helper()
	if peak > heapLimit {
		tb.Fatalf("%s: peak Go heap %d MB, limit %d MB", what, peak>>20, heapLimit>>20)
	}
}

func TestMillionInstancesStayUnder100MBOfHeap(t *testing.T) { millionInstances(t) }

func BenchmarkMillionInstances(b *testing.B) {
	for i := 0; i < b.N; i++ {
		millionInstances(b)
	}
}
