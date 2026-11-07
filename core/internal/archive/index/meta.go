package index

import (
	"encoding/binary"
	"fmt"
	"os"
	"path/filepath"
	"regexp"

	bolt "go.etcd.io/bbolt"
)

// Meta is the `meta` bucket. A zero field is an absent key: strings are
// stored as their bytes, integers as u64, booleans as one byte 1.
type Meta struct {
	Schema            int64
	AID               string
	Binding           string // the domain GUID
	DomainID          string
	DomainName        string
	SubscriptionID    string
	SubscriptionName  string
	Account           string // JSON {"id","login","type"}
	RepoID            string // restic config.id
	Destination       string
	DestinationOwner  string
	State             string // active, frozen, held, purged
	StateSince        int64
	HeldSince         int64
	HeldReason        string // off, owner-changed, retired
	AbsentFirst       int64
	AbsentCount       int64
	LastRseq          int64
	LastRunStart      int64
	LastRunEnd        int64
	LastRunOK         bool
	LastFullListing   int64
	FirstPassComplete bool
	BehindBytes       int64
	RebuiltAt         int64
	FullListingNeeded bool
	ModeSeen          string // absent reads copy (Mode)
	AgeSeen           int64  // days; absent reads unbounded (Age)
	IntervalSeen      int64  // hours: the subscription's interval as the last lifecycle evaluation (archive --due) read it; absent until one has
	WidenedAt         int64
	ListingFailures   int64
	// UnreadStops counts the runs in a row whose copy reconcile stopped
	// because a snapshot a stopped run of this index may have left could
	// not be read (reset by a run that is not stopped so).
	UnreadStops        int64
	CheckNextPart      int64
	CheckLast          int64
	StoredPacked       int64
	StoredRaw          int64
	StoredRawAt        int64
	ArchivedBytes      int64
	LastCheckpointRseq int64
}

// Mode is the removal mode last seen: an absent mode_seen reads `copy`, so
// a new, rebuilt, adopted or resumed archive starts the removal grace.
func (m Meta) Mode() string {
	if m.ModeSeen == "" {
		return "copy"
	}
	return m.ModeSeen
}

// Age is the age limit last seen in days; bounded is false when age_seen is
// absent, which reads as unbounded.
func (m Meta) Age() (days int64, bounded bool) {
	return m.AgeSeen, m.AgeSeen > 0
}

type metaKind int

const (
	mString metaKind = iota
	mInt
	mBool
)

type metaField struct {
	key  string
	kind metaKind
	s    *string
	i    *int64
	b    *bool
}

func (m *Meta) fields() []metaField {
	s := func(k string, p *string) metaField { return metaField{key: k, kind: mString, s: p} }
	i := func(k string, p *int64) metaField { return metaField{key: k, kind: mInt, i: p} }
	b := func(k string, p *bool) metaField { return metaField{key: k, kind: mBool, b: p} }
	return []metaField{
		i("schema", &m.Schema),
		s("aid", &m.AID),
		s("binding", &m.Binding),
		s("domain_id", &m.DomainID),
		s("domain_name", &m.DomainName),
		s("subscription_id", &m.SubscriptionID),
		s("subscription_name", &m.SubscriptionName),
		s("account", &m.Account),
		s("repo_id", &m.RepoID),
		s("destination", &m.Destination),
		s("destination_owner", &m.DestinationOwner),
		s("state", &m.State),
		i("state_since", &m.StateSince),
		i("held_since", &m.HeldSince),
		s("held_reason", &m.HeldReason),
		i("absent_first", &m.AbsentFirst),
		i("absent_count", &m.AbsentCount),
		i("last_rseq", &m.LastRseq),
		i("last_run_start", &m.LastRunStart),
		i("last_run_end", &m.LastRunEnd),
		b("last_run_ok", &m.LastRunOK),
		i("last_full_listing", &m.LastFullListing),
		b("first_pass_complete", &m.FirstPassComplete),
		i("behind_bytes", &m.BehindBytes),
		i("rebuilt_at", &m.RebuiltAt),
		b("full_listing_needed", &m.FullListingNeeded),
		s("mode_seen", &m.ModeSeen),
		i("age_seen", &m.AgeSeen),
		i("interval_seen", &m.IntervalSeen),
		i("widened_at", &m.WidenedAt),
		i("listing_failures", &m.ListingFailures),
		i("unread_stops", &m.UnreadStops),
		i("check_next_part", &m.CheckNextPart),
		i("check_last", &m.CheckLast),
		i("stored_packed", &m.StoredPacked),
		i("stored_raw", &m.StoredRaw),
		i("stored_raw_at", &m.StoredRawAt),
		i("archived_bytes", &m.ArchivedBytes),
		i("last_checkpoint_rseq", &m.LastCheckpointRseq),
	}
}

func getMeta(b *bolt.Bucket) (Meta, error) {
	var m Meta
	for _, f := range m.fields() {
		v := b.Get([]byte(f.key))
		if v == nil {
			continue
		}
		switch f.kind {
		case mString:
			*f.s = string(v)
		case mInt:
			if len(v) != 8 {
				return Meta{}, fmt.Errorf("%w (meta %s)", errCorrupt, f.key)
			}
			*f.i = int64(binary.BigEndian.Uint64(v))
		case mBool:
			if len(v) != 1 || v[0] != 1 {
				return Meta{}, fmt.Errorf("%w (meta %s)", errCorrupt, f.key)
			}
			*f.b = true
		}
	}
	return m, nil
}

// putMeta writes the fields of m that differ from old: a zero value deletes
// the key.
func putMeta(st store, old, m Meta) error {
	of, nf := old.fields(), m.fields()
	for n, f := range nf {
		o := of[n]
		var v []byte
		switch f.kind {
		case mString:
			if *f.s == *o.s {
				continue
			}
			if *f.s != "" {
				v = []byte(*f.s)
			}
		case mInt:
			if *f.i == *o.i {
				continue
			}
			if *f.i != 0 {
				v = binary.BigEndian.AppendUint64(nil, uint64(*f.i))
			}
		case mBool:
			if *f.b == *o.b {
				continue
			}
			if *f.b {
				v = []byte{1}
			}
		}
		var err error
		if v == nil {
			err = st.del(bMeta, []byte(f.key))
		} else {
			err = st.put(bMeta, []byte(f.key), v)
		}
		if err != nil {
			return err
		}
	}
	return nil
}

var reAID = regexp.MustCompile(`^a[0-9a-f]{16}$`)

func validAID(s string) bool { return reAID.MatchString(s) }

// ensureDir makes the index's directory (0700) and refuses one open to
// group or others.
func ensureDir(path string) error {
	dir := filepath.Dir(path)
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return err
	}
	st, err := os.Stat(dir)
	if err != nil {
		return err
	}
	if st.Mode().Perm()&0o077 != 0 {
		return fmt.Errorf("archive index: %s must have mode 0700", dir)
	}
	return nil
}

func syncParent(path string) error {
	d, err := os.Open(filepath.Dir(path))
	if err != nil {
		return err
	}
	err = d.Sync()
	if cerr := d.Close(); err == nil {
		err = cerr
	}
	return err
}
