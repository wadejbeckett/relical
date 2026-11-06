package dovecot

import (
	"context"
	"fmt"
	"io"
	"path/filepath"
)

// MailboxPath is the directory of folder in login's mailbox:
//
//	doveadm mailbox path -u LOGIN -- FOLDER
//
// Dovecot prints a path, with exit 0, even for a folder that does not
// exist, so this proves nothing about existence (lab Q2); for a name it
// cannot place (an unprefixed "-dash" under the INBOX. prefix) it prints
// nothing, which is an error here. The answer must be one clean absolute
// path.
func (c *Client) MailboxPath(ctx context.Context, login, folder string) (string, error) {
	if err := checkLogin(login); err != nil {
		return "", err
	}
	if folder == "" || hasControl(folder) {
		return "", fmt.Errorf("folder name %q is empty or holds a control character", folder)
	}
	var lines []string
	_, err := c.run(ctx, []string{"mailbox", "path", "-u", login, "--", folder}, func(r io.Reader) error {
		return scanLines(r, func(l string) error {
			lines = append(lines, l)
			if len(lines) > 1 {
				return fmt.Errorf("doveadm mailbox path for %s, folder %q, answered more than one line", login, folder)
			}
			return nil
		})
	})
	if err != nil {
		return "", err
	}
	if len(lines) != 1 || !filepath.IsAbs(lines[0]) || filepath.Clean(lines[0]) != lines[0] || hasControl(lines[0]) {
		return "", fmt.Errorf("doveadm mailbox path for %s, folder %q, did not answer with one clean absolute path: %q", login, folder, lines)
	}
	return lines[0], nil
}
