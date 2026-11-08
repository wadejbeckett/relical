package archive

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/wadejbeckett/relical/core/internal/archive/index"
	"github.com/wadejbeckett/relical/core/internal/dovecot"
)

const (
	removalScaleMessages = 1_000_000
	removalScaleBatch    = 500
)

// fakeBigFolder stands in for doveadm fetch of one folder of
// $FAKE_MESSAGES messages, each with a 32-hex GUID, a storage id of about
// 40 characters, \Seen and a received date, in ascending UID. The UIDs
// from $FAKE_GONE_FROM to $FAKE_GONE_TO are left out (an expunge took
// them).
const fakeBigFolder = `#!/bin/sh
exec awk -v n="$FAKE_MESSAGES" -v from="${FAKE_GONE_FROM:-0}" -v to="${FAKE_GONE_TO:-0}" 'BEGIN {
  printf "uid\tguid\tstorageid\tflags\tsize.physical\tdate.received.unixtime\n"
  for (i = 1; i <= n; i++) {
    if (i >= from && i <= to) continue
    printf "%d\t%032x\t%d.M%dP1.host.example.test,S=%d\t\\Seen\t%d\t%d\n", i, i, 1600000000 + i, i, 1000 + i % 5000, 1000 + i % 5000, 1600000000 + i
  }
}'
`

// millionListing lists a folder of a million messages as removal does
// for one expunge batch: L1 asking about the batch's 500 messages, then,
// with L1 still held, L2 after they went, and the comparison of the two
// (R6b, R6f). It fails when the Go heap exceeds 100 MB at any sample
// (C10's budget for a million instances).
func millionListing(tb testing.TB) {
	bin := filepath.Join(tb.TempDir(), "doveadm")
	if err := os.WriteFile(bin, []byte(fakeBigFolder), 0o755); err != nil {
		tb.Fatal(err)
	}
	env := map[string]string{"FAKE_MESSAGES": "1000000"}
	dv := &dovecot.Client{Bin: bin, Env: env, Timeout: 10 * time.Minute}
	g, _ := index.ParseGUID(strings.Repeat("ab", 16))
	const first = 400_001
	batch := map[uint32]bool{}
	for u := uint32(first); u < first+removalScaleBatch; u++ {
		batch[u] = true
	}
	ctx := context.Background()
	heap := watchPeakHeap()
	start := time.Now()
	l1, err := listFolder(ctx, dv, "alice@example.test", g, batch)
	if err != nil {
		tb.Fatal(err)
	}
	env["FAKE_GONE_FROM"], env["FAKE_GONE_TO"] = "400001", "400500"
	l2, err := listFolder(ctx, dv, "alice@example.test", g, batch)
	if err != nil {
		tb.Fatal(err)
	}
	outside := vanished(l1.uids, l2.uids, batch)
	peak := heap.done()
	if len(l1.rows) != removalScaleBatch || len(l1.uids) != removalScaleMessages || len(l2.rows) != 0 ||
		len(l2.uids) != removalScaleMessages-removalScaleBatch || outside != 0 {
		tb.Fatalf("L1 %d rows of %d, L2 %d rows of %d, %d outside", len(l1.rows), len(l1.uids), len(l2.rows), len(l2.uids), outside)
	}
	tb.Logf("two listings of %d messages in %v, peak Go heap %d MB", removalScaleMessages, time.Since(start).Round(time.Millisecond), peak>>20)
	if peak > selectHeapLimit {
		tb.Fatalf("listing for removal: peak Go heap %d MB, limit %d MB", peak>>20, selectHeapLimit>>20)
	}
}

func TestRemovalListingOfAMillionStaysUnder100MBOfHeap(t *testing.T) { millionListing(t) }

func BenchmarkRemovalListingOfAMillion(b *testing.B) {
	for i := 0; i < b.N; i++ {
		millionListing(b)
	}
}

// vanished counts what went from the first listing outside the batch,
// whatever arrived meanwhile.
func TestVanished(t *testing.T) {
	batch := map[uint32]bool{3: true, 4: true}
	for _, c := range []struct {
		before, after []uint32
		want          int
	}{
		{[]uint32{1, 2, 3, 4, 5}, []uint32{1, 2, 5}, 0},
		{[]uint32{1, 2, 3, 4, 5}, []uint32{1, 2, 4, 5, 6, 7}, 0},
		{[]uint32{1, 2, 3, 4, 5}, []uint32{2, 5}, 1},
		{[]uint32{1, 2, 3, 4, 5}, []uint32{6}, 3},
		{[]uint32{1, 2, 3, 4, 5}, nil, 3},
		{nil, []uint32{1}, 0},
	} {
		if got := vanished(c.before, c.after, batch); got != c.want {
			t.Errorf("vanished(%v, %v) = %d, want %d", c.before, c.after, got, c.want)
		}
	}
}
