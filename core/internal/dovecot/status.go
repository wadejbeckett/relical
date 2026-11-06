package dovecot

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strings"
)

// Folder is one row of "doveadm -f tab mailbox status". Only the fields
// asked for are set.
type Folder struct {
	Name          string // in UTF-8, with the namespace prefix (lab Q3)
	GUID          string // the mailbox GUID, 32 hex digits
	UIDValidity   uint32
	UIDNext       uint32
	Messages      int
	HighestModseq uint64
	VSize         uint64
}

// statusFields are the fields Status reads into a Folder.
var statusFields = map[string]bool{
	"guid": true, "uidvalidity": true, "uidnext": true, "messages": true, "highestmodseq": true, "vsize": true,
}

// Status lists the folders of login's mailbox that match masks, with the
// fields asked for:
//
//	doveadm -f tab mailbox status -u LOGIN -- 'FIELD ...' MASK ...
//
// The fields go as one argument (Dovecot takes them space-separated) and
// the masks after it. A mask is a folder name or a pattern with * and %
// (see Masks: under a prefix, "*" alone matches nothing, lab Q3). The
// columns are read by the header. A folder named in a mask that does not
// exist is ErrNoMailbox (68); a pattern that matches nothing gives no rows.
func (c *Client) Status(ctx context.Context, login string, fields []string, masks ...string) ([]Folder, error) {
	if err := checkLogin(login); err != nil {
		return nil, err
	}
	if len(fields) == 0 {
		return nil, errors.New("mailbox status needs at least one field")
	}
	for _, f := range fields {
		if !statusFields[f] {
			return nil, fmt.Errorf("mailbox status field %q is not one Relical reads", f)
		}
	}
	if len(masks) == 0 {
		return nil, errors.New("mailbox status needs at least one folder or pattern")
	}
	for _, m := range masks {
		if m == "" || hasControl(m) {
			return nil, fmt.Errorf("folder pattern %q is empty or holds a control character", m)
		}
	}
	args := append([]string{"-f", "tab", "mailbox", "status", "-u", login, "--", strings.Join(fields, " ")}, masks...)
	var out []Folder
	_, err := c.run(ctx, args, func(r io.Reader) error {
		return readTab(r, append([]string{"mailbox"}, fields...), func(rw row) error {
			f, err := folderOf(rw, fields)
			if err != nil {
				return err
			}
			out = append(out, f)
			return nil
		})
	})
	if err != nil {
		var de *Error
		if errors.As(err, &de) {
			return nil, err
		}
		return nil, fmt.Errorf("doveadm mailbox status for %s: %w", login, err)
	}
	return out, nil
}

func folderOf(rw row, fields []string) (Folder, error) {
	name, err := rw.get("mailbox")
	if err != nil {
		return Folder{}, err
	}
	f := Folder{Name: name}
	if f.Name == "" {
		return f, errors.New("the answer has a folder without a name")
	}
	for _, name := range fields {
		v, err := rw.get(name)
		if err != nil {
			return f, err
		}
		var n uint64
		switch name {
		case "guid":
			if !isGUID(v) {
				return f, fmt.Errorf("the answer has %q for the guid of %q", v, f.Name)
			}
			f.GUID = v
		case "uidvalidity":
			n, err = number(name, v, 32)
			f.UIDValidity = uint32(n)
		case "uidnext":
			n, err = number(name, v, 32)
			f.UIDNext = uint32(n)
		case "messages":
			n, err = number(name, v, 31)
			f.Messages = int(n)
		case "highestmodseq":
			f.HighestModseq, err = number(name, v, 64)
		case "vsize":
			f.VSize, err = number(name, v, 64)
		}
		if err != nil {
			return f, err
		}
	}
	return f, nil
}

// Masks are the status patterns that list every folder of a namespace
// with prefix (mail_folder_prefix): the prefix without its separator and
// the prefix followed by "*" ("INBOX" and "INBOX.*" for "INBOX."), or "*"
// for an empty prefix. Under a prefix "*" alone matches nothing (lab Q3).
func Masks(prefix string) []string {
	if prefix == "" {
		return []string{"*"}
	}
	return []string{prefix[:len(prefix)-1], prefix + "*"}
}

// Below reports whether folder name lies below parent, and returns the
// hierarchy separator, read from the name (the character after parent:
// "." on Plesk, "/" for a namespace with separator = /, which an empty
// prefix does not show), and the rest of the name after it.
func Below(parent, name string) (sep, rest string, ok bool) {
	r, found := strings.CutPrefix(name, parent)
	if !found || len(r) < 2 || (r[0] != '.' && r[0] != '/') {
		return "", "", false
	}
	return r[:1], r[1:], true
}

// List calls fn with each folder name of login's mailbox, as
// "doveadm mailbox list -u LOGIN" prints them, as they arrive. An error
// from fn stops doveadm and is returned as it is.
func (c *Client) List(ctx context.Context, login string, fn func(name string) error) error {
	if err := checkLogin(login); err != nil {
		return err
	}
	fromFn := false
	_, err := c.run(ctx, []string{"mailbox", "list", "-u", login}, func(r io.Reader) error {
		return scanLines(r, func(l string) error {
			err := fn(l)
			fromFn = err != nil
			return err
		})
	})
	var de *Error
	if err != nil && !fromFn && !errors.As(err, &de) {
		return fmt.Errorf("reading doveadm mailbox list for %s: %w", login, err)
	}
	return err
}

// checkLogin refuses a login that doveadm could read as an option or
// that is not one argument of text. Logins come from the locator, which
// validates them; this keeps every call safe on its own.
func checkLogin(login string) error {
	if login == "" || strings.HasPrefix(login, "-") || hasControl(login) || strings.ContainsAny(login, " \t") {
		return fmt.Errorf("mail login %q is not valid", login)
	}
	return nil
}
