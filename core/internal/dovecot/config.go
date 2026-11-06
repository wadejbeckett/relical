package dovecot

import (
	"context"
	"io"
	"strings"
)

// ListUTF8 asks Dovecot whether it stores folder names in UTF-8
// (mailbox_list_utf8 = yes, as Plesk's Dovecot 2.4 does):
//
//	doveadm config -h mailbox_list_utf8
//
// Both 2.3 and 2.4 exit 0 for a setting they do not know, with an empty
// line, so only the answer "yes" counts ("YES", "no" and "" do not).
// `doveadm config` is doveconf, so no second binary is configured. An
// error means Dovecot could not be asked: the caller must not guess, a
// wrong guess loses folders or restores them under other names.
func (c *Client) ListUTF8(ctx context.Context) (bool, error) {
	var out strings.Builder
	_, err := c.run(ctx, []string{"config", "-h", "mailbox_list_utf8"}, func(r io.Reader) error {
		return scanLines(r, func(l string) error {
			out.WriteString(l)
			out.WriteByte('\n')
			return nil
		})
	})
	if err != nil {
		return false, err
	}
	return strings.TrimSpace(out.String()) == "yes", nil
}
