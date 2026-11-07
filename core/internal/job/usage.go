package job

import (
	"encoding/json"
	"os"
	"path/filepath"
)

// UsageName is the usage document in the state directory (4.5).
const UsageName = "usage.json"

// The format and version of the usage document.
const (
	UsageFormat  = "relical-usage"
	UsageVersion = 1
)

// Usage is the usage document of 4.5: what each archived domain and each
// subscription occupies, from stored facts only. Every list is [] and
// never null.
type Usage struct {
	Format        string              `json:"format"`
	Version       int                 `json:"version"`
	Generated     string              `json:"generated"`
	ServerID      string              `json:"server_id"`
	Relical       string              `json:"relical"`
	Domains       []UsageDomain       `json:"domains"`
	Subscriptions []UsageSubscription `json:"subscriptions"`
	HeldArchives  []UsageHeld         `json:"held_archives"`
}

// UsageRef is an id and a name.
type UsageRef struct {
	ID   string `json:"id"`
	Name string `json:"name"`
}

// UsageDomainRef is a domain: its panel id, name and GUID.
type UsageDomainRef struct {
	ID   string `json:"id"`
	Name string `json:"name"`
	GUID string `json:"guid"`
}

// UsageAccount is the panel account that owns a subscription.
type UsageAccount struct {
	ID    string `json:"id"`
	Login string `json:"login"`
	Type  string `json:"type"`
}

// UsageDomain is one domain whose archive is active or frozen, or whose
// binding several archives carry (archive id null, state blocked).
type UsageDomain struct {
	Domain       UsageDomainRef `json:"domain"`
	Subscription UsageRef       `json:"subscription"`
	Account      UsageAccount   `json:"account"`
	Archive      UsageArchive   `json:"archive"`
}

// UsageArchive is the archive of a UsageDomain. BlockedReason is set only
// with state blocked.
type UsageArchive struct {
	ID                      *string  `json:"id"`
	State                   string   `json:"state"`
	BlockedReason           string   `json:"blocked_reason,omitempty"`
	EnabledBy               []string `json:"enabled_by"`
	FrozenBy                []string `json:"frozen_by"`
	Mode                    string   `json:"mode"`
	DestinationOwner        string   `json:"destination_owner"`
	ArchivedBytes           uint64   `json:"archived_bytes"`
	ArchivedBytesMeasuredAt *string  `json:"archived_bytes_measured_at"`
	StoredBytes             uint64   `json:"stored_bytes"`
	StoredBytesMeasuredAt   *string  `json:"stored_bytes_measured_at"`
	StoredBytesMethod       *string  `json:"stored_bytes_method"`
	BytesAtProvider         uint64   `json:"bytes_at_provider"`
	Mailboxes               int      `json:"mailboxes"`
	Messages                uint64   `json:"messages"`
	OldestMessage           *string  `json:"oldest_message"`
	NewestMessage           *string  `json:"newest_message"`
	ActiveSince             *string  `json:"active_since"`
	FrozenSince             *string  `json:"frozen_since"`
	HeldSince               *string  `json:"held_since"`
	PurgeDue                *string  `json:"purge_due"`
	LastRun                 *string  `json:"last_run"`
	LastSuccess             *string  `json:"last_success"`
	FirstPassComplete       bool     `json:"first_pass_complete"`
}

// UsageSubscription is one subscription of the last validated inventory
// with its backup.
type UsageSubscription struct {
	ID              string       `json:"id"`
	Name            string       `json:"name"`
	PanelStatus     string       `json:"panel_status"`
	Account         UsageAccount `json:"account"`
	ArchivedDomains []string     `json:"archived_domains"`
	Backup          UsageBackup  `json:"backup"`
}

// UsageBackup is a subscription's backup: its units (the features), where
// its repository is, its size and its retention.
type UsageBackup struct {
	Units                 []string       `json:"units"`
	DestinationOwner      string         `json:"destination_owner"`
	StoredBytes           uint64         `json:"stored_bytes"`
	StoredBytesMeasuredAt *string        `json:"stored_bytes_measured_at"`
	BytesAtProvider       uint64         `json:"bytes_at_provider"`
	Retention             UsageRetention `json:"retention"`
}

// UsageRetention is a subscription's retention.
type UsageRetention struct {
	Daily   int `json:"daily"`
	Weekly  int `json:"weekly"`
	Monthly int `json:"monthly"`
	Last    int `json:"last"`
}

// UsageHeld is one held archive with the domain, subscription and account
// it last belonged to.
type UsageHeld struct {
	Archive          string         `json:"archive"`
	LastDomain       UsageDomainRef `json:"last_domain"`
	LastSubscription UsageRef       `json:"last_subscription"`
	LastAccount      UsageAccount   `json:"last_account"`
	State            string         `json:"state"`
	HeldReason       string         `json:"held_reason"`
	HeldSince        *string        `json:"held_since"`
	PurgeDue         *string        `json:"purge_due"`
	DestinationOwner string         `json:"destination_owner"`
	ArchivedBytes    uint64         `json:"archived_bytes"`
	StoredBytes      uint64         `json:"stored_bytes"`
	BytesAtProvider  uint64         `json:"bytes_at_provider"`
	LastRun          *string        `json:"last_run"`
	LastSuccess      *string        `json:"last_success"`
}

// WriteUsage writes u to <stateDir>/usage.json under state.lock (waiting
// up to StateLockWait), atomically: a temporary file, fsync, rename and a
// sync of the directory. The file is 0600, like state.json: it names
// every subscription, customer login and archived domain, and the
// extension reads it only as root.
func WriteUsage(stateDir string, u Usage) error {
	b, err := json.MarshalIndent(u, "", "  ")
	if err != nil {
		return err
	}
	unlock, err := LockState(stateDir, StateLockWait)
	if err != nil {
		return err
	}
	defer unlock()
	f, err := os.CreateTemp(stateDir, ".usage-*.tmp")
	if err != nil {
		return err
	}
	tmp := f.Name()
	done := false
	defer func() {
		if !done {
			os.Remove(tmp)
		}
	}()
	if err := f.Chmod(0o600); err != nil {
		f.Close()
		return err
	}
	if _, err := f.Write(append(b, '\n')); err != nil {
		f.Close()
		return err
	}
	if err := f.Sync(); err != nil {
		f.Close()
		return err
	}
	if err := f.Close(); err != nil {
		return err
	}
	if err := os.Rename(tmp, filepath.Join(stateDir, UsageName)); err != nil {
		return err
	}
	done = true
	d, err := os.Open(stateDir)
	if err != nil {
		return err
	}
	defer d.Close()
	return d.Sync()
}
