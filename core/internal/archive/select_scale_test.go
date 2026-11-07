package archive

import (
	"crypto/sha256"
	"encoding/binary"
	"encoding/hex"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/archive/manifest"
)

const (
	selectScaleInstances = 1_000_000
	selectScaleFolders   = 10
	selectScaleBatch     = 50_000
	selectHeapLimit      = 100 << 20
)

// peakHeap samples the Go heap until stopped and keeps the peak.
type peakHeap struct {
	peak atomic.Uint64
	stop chan struct{}
	wg   sync.WaitGroup
}

func watchPeakHeap() *peakHeap {
	h := &peakHeap{stop: make(chan struct{})}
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

func (h *peakHeap) done() uint64 {
	close(h.stop)
	h.wg.Wait()
	return h.peak.Load()
}

func scaleContent(i int) string {
	var b [8]byte
	binary.BigEndian.PutUint64(b[:], uint64(i))
	s := sha256.Sum256(b[:])
	return hex.EncodeToString(s[:])
}

// millionSelection records one mailbox of a million message instances in
// ten folders, in batches of 50,000 (every tenth instance a second copy of
// the content before it), then selects everything of
// it for a restore and reads the selection back group by group, as a
// restore does. It fails when the Go heap exceeds 100 MB at any sample of
// the selection or the read-back (plan 3.4: a restore copies its
// selection list to a file in its stage).
func millionSelection(tb testing.TB) {
	dir := tb.TempDir()
	if err := os.Chmod(dir, 0o700); err != nil {
		tb.Fatal(err)
	}
	path := filepath.Join(dir, "index.db")
	if err := index.Create(path, index.Meta{AID: aid1, Binding: guidA, DomainID: "17", DomainName: "example.test", SubscriptionID: "17",
		SubscriptionName: "example.test", RepoID: strings.Repeat("c", 64), Destination: "d", DestinationOwner: "provider",
		State: StateActive, StateSince: t0.Unix()}); err != nil {
		tb.Fatal(err)
	}
	w := index.NewWriter(path)
	rid := "r20261106T030500Z-000001"
	rseq, err := w.StartRun(rid, t0.Unix())
	if err != nil {
		tb.Fatal(err)
	}
	folders := make([]string, selectScaleFolders)
	for i := range folders {
		h := sha256.Sum256([]byte(fmt.Sprintf("folder %d", i)))
		folders[i] = hex.EncodeToString(h[:16])
	}
	perFolder := selectScaleInstances / selectScaleFolders
	start := time.Now()
	prev := ""
	contents := 0
	var size uint64
	for batch, n := 1, 0; n < selectScaleInstances; batch++ {
		lines := make([]manifest.Line, 0, 2*selectScaleBatch+selectScaleFolders+1)
		if batch == 1 {
			lines = append(lines, &manifest.Mailbox{Mbx: 1, Local: "alice", InboxGUID: inboxA})
			for i, f := range folders {
				lines = append(lines, &manifest.Folder{Mbx: 1, FGUID: f, UIDValidity: 1, Name: fmt.Sprintf("INBOX.F%d", i)})
			}
		}
		for j := 0; j < selectScaleBatch && n < selectScaleInstances; j, n = j+1, n+1 {
			if n%10 != 9 {
				size = uint64(1000 + n%50000)
				lines = append(lines, &manifest.Content{SHA: scaleContent(contents), Size: size})
				contents++
			}
			lines = append(lines, &manifest.Add{FGUID: folders[n/perFolder], UID: uint32(n%perFolder) + 1,
				GUID: fmt.Sprintf("%d.M%dP1.host.example.test,S=%d", 1600000000+n, n, size),
				SHA:  scaleContent(contents - 1), Size: size, Recv: int64(1600000000 + n), Flags: "S"})
		}
		id := scaleContent(-batch)
		mpath := filepath.Join(dir, fmt.Sprintf("manifest-%d.jsonl", batch))
		mw, err := manifest.Create(mpath, manifest.Header{Format: manifest.ManifestFormat, Version: manifest.Version, AID: aid1, Binding: guidA,
			Domain: "example.test", DomainID: "17", SubscriptionID: "17", RID: rid, Batch: batch, Rseq: rseq, Kind: manifest.KindContent,
			Prev: prev, Created: t0.UTC().Format(time.RFC3339), ServerID: "host.example.test", Relical: "0.3.0"})
		if err != nil {
			tb.Fatal(err)
		}
		for _, l := range lines {
			if err := mw.Write(l); err != nil {
				tb.Fatal(err)
			}
		}
		if _, err := mw.Close(); err != nil {
			tb.Fatal(err)
		}
		sid, err := index.ParseSnapID(id)
		if err != nil {
			tb.Fatal(err)
		}
		if _, err := w.CommitBatch(index.Batch{Snapshot: sid, Time: t0.Unix(), Manifest: mpath}); err != nil {
			tb.Fatalf("batch %d: %v", batch, err)
		}
		if err := os.Remove(mpath); err != nil {
			tb.Fatal(err)
		}
		prev = id
	}
	if err := w.EndRun(rseq, t0.Add(time.Hour).Unix(), index.RunOK, true); err != nil {
		tb.Fatal(err)
	}
	recorded := time.Since(start)

	heap := watchPeakHeap()
	start = time.Now()
	sel, err := selectItems(path, Scope{Mbx: 1}, filepath.Join(dir, "selection"))
	if err != nil {
		tb.Fatal(err)
	}
	selected := time.Since(start)
	items, groups := 0, 0
	var bytes uint64
	if err := sel.eachGroup(func(snap uint32, first int, its []item) error {
		if first != items {
			return fmt.Errorf("group %d starts at %d, not %d", snap, first, items)
		}
		groups++
		items += len(its)
		for _, it := range its {
			bytes += it.size
		}
		return nil
	}); err != nil {
		tb.Fatal(err)
	}
	peak := heap.done()
	if items != contents || sel.count != contents || bytes != sel.bytes || groups != selectScaleInstances/selectScaleBatch {
		tb.Fatalf("%d items in %d groups (%d bytes), selection says %d (%d bytes); want %d contents", items, groups, bytes, sel.count, sel.bytes, contents)
	}
	st, err := os.Stat(sel.file)
	if err != nil {
		tb.Fatal(err)
	}
	tb.Logf("%d instances recorded in %v; %d contents selected in %v (selection file %d MB), peak Go heap %d MB",
		selectScaleInstances, recorded.Round(time.Millisecond), contents, selected.Round(time.Millisecond), st.Size()>>20, peak>>20)
	if peak > selectHeapLimit {
		tb.Fatalf("selecting and reading back: peak Go heap %d MB, limit %d MB", peak>>20, selectHeapLimit>>20)
	}
}

func TestRestoreSelectionOfAMillionStaysUnder100MBOfHeap(t *testing.T) { millionSelection(t) }

func BenchmarkRestoreSelectionOfAMillion(b *testing.B) {
	for i := 0; i < b.N; i++ {
		millionSelection(b)
	}
}
