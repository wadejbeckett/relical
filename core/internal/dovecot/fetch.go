package dovecot

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strings"
)

// Message is one row of "doveadm -f tab fetch". Only the fields asked
// for are set; UID always is.
type Message struct {
	UID uint32
	// GUID is the message GUID. Dovecot gives a delivered message its
	// Maildir base name, and keeps the GUID when it copies, moves or
	// imports a message under a new file name (C18), so the GUID does
	// not name the file.
	GUID string
	// StorageID is the base name of the message's Maildir file (fetch
	// field storageid): the name before ":2,", whatever its GUID.
	StorageID string
	Flags     []string // e.g. \Seen \Flagged $Important
	Size      uint64   // size.physical
	VSize     uint64   // size.virtual
	Received  int64    // date.received.unixtime: the file's mtime (lab Q1)
}

// Flagged reports whether the message carries \Flagged.
func (m Message) Flagged() bool {
	for _, f := range m.Flags {
		if f == `\Flagged` {
			return true
		}
	}
	return false
}

// fetchFields are the fields Fetch reads into a Message. date.saved is
// not one: it is index time or ctime and changes on rebuild, copy and
// restore (lab Q1, Q6).
var fetchFields = map[string]bool{
	"uid": true, "guid": true, "storageid": true, "flags": true, "size.physical": true, "size.virtual": true, "date.received.unixtime": true,
}

// Fetch lists every message of the folder with GUID folderGUID in
// login's mailbox and calls fn with each row as it arrives:
//
//	doveadm -f tab fetch -u LOGIN 'FIELD ...' -- mailbox-guid GUID all
//
// The query always names the folder by its GUID: "uid" alone matches that
// UID in every folder (lab Q4). fields must include uid. Rows must come in
// strictly ascending UID; a row that does not, a message GUID or storage
// id that is empty or holds "/" or a control character, or a field that
// is not a number where one is due stops doveadm and fails the call (fn
// may have seen earlier rows). An error from fn stops doveadm and is returned as
// it is. A folder GUID that no folder has gives no rows and exit 0
// (lab Q10), as does a folder that vanished on 2.4: the caller compares
// with what status said. Exit 75 (ErrFatal) is also a fetch that met
// messages which vanished while it ran (lab Q9).
func (c *Client) Fetch(ctx context.Context, login, folderGUID string, fields []string, fn func(Message) error) error {
	if err := checkLogin(login); err != nil {
		return err
	}
	if !isGUID(folderGUID) {
		return fmt.Errorf("folder GUID %q is not 32 hex digits", folderGUID)
	}
	hasUID := false
	for _, f := range fields {
		if !fetchFields[f] {
			return fmt.Errorf("fetch field %q is not one Relical reads", f)
		}
		hasUID = hasUID || f == "uid"
	}
	if !hasUID {
		return errors.New("fetch needs the uid field")
	}
	args := []string{"-f", "tab", "fetch", "-u", login, strings.Join(fields, " "), "--", "mailbox-guid", folderGUID, "all"}
	fromFn := false
	_, err := c.run(ctx, args, func(r io.Reader) error {
		var last uint32
		return readTab(r, fields, func(rw row) error {
			m, err := messageOf(rw, fields)
			if err != nil {
				return err
			}
			if m.UID <= last {
				return fmt.Errorf("the answer has uid %d after uid %d", m.UID, last)
			}
			last = m.UID
			err = fn(m)
			fromFn = err != nil
			return err
		})
	})
	var de *Error
	if err != nil && !fromFn && !errors.As(err, &de) {
		return fmt.Errorf("doveadm fetch for %s, folder %s: %w", login, folderGUID, err)
	}
	return err
}

func messageOf(rw row, fields []string) (Message, error) {
	var m Message
	for _, name := range fields {
		v, err := rw.get(name)
		if err != nil {
			return m, err
		}
		var n uint64
		switch name {
		case "uid":
			n, err = number(name, v, 32)
			if err == nil && n == 0 {
				err = errors.New("the answer has uid 0")
			}
			m.UID = uint32(n)
		case "guid":
			if v == "" || strings.ContainsRune(v, '/') || hasControl(v) {
				return m, fmt.Errorf("the answer has %q for a message guid", v)
			}
			m.GUID = v
		case "storageid":
			if v == "" || strings.ContainsRune(v, '/') || hasControl(v) {
				return m, fmt.Errorf("the answer has %q for a message storage id", v)
			}
			m.StorageID = v
		case "flags":
			m.Flags = strings.Fields(v)
		case "size.physical":
			m.Size, err = number(name, v, 64)
		case "size.virtual":
			m.VSize, err = number(name, v, 64)
		case "date.received.unixtime":
			n, err = number(name, v, 63)
			m.Received = int64(n)
		}
		if err != nil {
			return m, err
		}
	}
	return m, nil
}
