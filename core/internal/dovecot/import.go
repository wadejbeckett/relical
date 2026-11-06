package dovecot

import (
	"context"
	"errors"
	"fmt"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

// Import is one "doveadm import" of a staged Maildir into a live mailbox.
type Import struct {
	Login  string // the mailbox that receives
	Source string // the staged Maildir: a clean absolute path without ":"
	Target string // the folder the staged folders arrive under
	// UTF8 says the staged directory names are UTF-8 (ListUTF8 answered
	// yes): then -p mailbox_list_utf8=yes goes before "--". Without it
	// Dovecot 2.4 leaves every non-ASCII folder out, exiting 0; Dovecot
	// 2.3 has no -p (lab Q6).
	UTF8 bool
	// Folder is the one staged folder to import, unprefixed as the stage
	// names it ("INBOX", "Sent", "Work.Projects"); empty imports every folder.
	Folder string
	// Since and Before, unix seconds, select by received date; 0 is no bound.
	Since, Before int64
	// ErrorScope is the path whose error lines on stderr fail an import
	// that exited 0; Source when empty.
	ErrorScope string
	// Deadline replaces the client's deadline for this import: an import
	// takes as long as the mail it copies, not a stall's bound. Negative
	// sets none, and ctx alone bounds the import; 0 keeps the client's.
	Deadline time.Duration
}

// args is the argument vector of the import:
//
//	import -s -u LOGIN [-p mailbox_list_utf8=yes] -- maildir:SOURCE TARGET QUERY
//
// QUERY is "all", or "mailbox FOLDER", then "since N" and "before N" when
// set (unix seconds: day dates are local time on 2.3 and UTC on 2.4,
// lab Q4). "--" ends doveadm's options: the folder is the customer's,
// and one starting with - must be read as a name, never as an option.
func (im Import) args() ([]string, error) {
	if err := checkLogin(im.Login); err != nil {
		return nil, err
	}
	// The source is a mail location: a ":" would start its parameters.
	if !filepath.IsAbs(im.Source) || filepath.Clean(im.Source) != im.Source || strings.ContainsRune(im.Source, ':') || hasControl(im.Source) {
		return nil, fmt.Errorf("import source %q is not a clean absolute path without \":\"", im.Source)
	}
	if im.Target == "" || hasControl(im.Target) {
		return nil, fmt.Errorf("import target %q is empty or holds a control character", im.Target)
	}
	if hasControl(im.Folder) {
		return nil, fmt.Errorf("import folder %q holds a control character", im.Folder)
	}
	if im.Since < 0 || im.Before < 0 || (im.Since > 0 && im.Before > 0 && im.Since >= im.Before) {
		return nil, fmt.Errorf("import dates since %d before %d are not a range", im.Since, im.Before)
	}
	args := []string{"import", "-s", "-u", im.Login}
	if im.UTF8 {
		args = append(args, "-p", "mailbox_list_utf8=yes")
	}
	args = append(args, "--", "maildir:"+im.Source, im.Target)
	if im.Folder != "" {
		args = append(args, "mailbox", im.Folder)
	}
	if im.Since > 0 {
		args = append(args, "since", strconv.FormatInt(im.Since, 10))
	}
	if im.Before > 0 {
		args = append(args, "before", strconv.FormatInt(im.Before, 10))
	}
	if im.Folder == "" && im.Since == 0 && im.Before == 0 {
		args = append(args, "all")
	}
	return args, nil
}

// Import runs im. doveadm import exits 0 when it cannot read the source
// and only logs an error naming it, so an error line on stderr that
// mentions the stage fails the import; other error lines (Dovecot
// repairing a corrupt cache in the live mailbox) do not. Exit 0 still
// proves nothing about what arrived: a folder Dovecot did not recognise,
// a duplicate it renamed, a missing source folder on 2.4 (lab Q6, Q7).
// The caller counts what arrived with Status.
func (c *Client) Import(ctx context.Context, im Import) error {
	args, err := im.args()
	if err != nil {
		return err
	}
	timeout := c.timeout()
	if im.Deadline != 0 {
		timeout = im.Deadline
	}
	res, err := c.runFor(ctx, timeout, args, nil)
	if err != nil {
		return err
	}
	scope := im.ErrorScope
	if scope == "" {
		scope = im.Source
	}
	if lines := ErrorLinesMentioning(res.stderr, scope); len(lines) > 0 {
		return fmt.Errorf("doveadm import reported errors reading the restored copy despite exit 0: %s", strings.Join(lines, "; "))
	}
	if res.truncated {
		return fmt.Errorf("doveadm import wrote more than %d bytes of messages, which could not all be read", maxStderr)
	}
	return nil
}

// MailboxDelete removes folder and every folder below it from login's
// mailbox, unsubscribing them:
//
//	doveadm mailbox delete -r -s -u LOGIN -- FOLDER
//
// A folder that does not exist is ErrNoMailbox (68, both versions).
func (c *Client) MailboxDelete(ctx context.Context, login, folder string) error {
	if err := checkLogin(login); err != nil {
		return err
	}
	if folder == "" || hasControl(folder) {
		return errors.New("the folder to delete is empty or holds a control character")
	}
	_, err := c.run(ctx, []string{"mailbox", "delete", "-r", "-s", "-u", login, "--", folder}, nil)
	return err
}
