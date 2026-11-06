package dovecot

import (
	"context"
	"errors"
	"fmt"
	"io"
	"strconv"
)

// Quota is one row of "doveadm -f tab quota get": a quota root and one
// of its resources. Value and Limit are in KiB for STORAGE and in
// messages for MESSAGE; Limit is -1 when there is none ("-").
type Quota struct {
	Root  string // "User quota"
	Type  string // "STORAGE" or "MESSAGE"
	Value int64
	Limit int64
}

// The header of the tab answer, as Dovecot 2.3.19.1 prints it.
const (
	quotaRootCol  = "Quota name"
	quotaTypeCol  = "Type"
	quotaValueCol = "Value"
	quotaLimitCol = "Limit"
)

// QuotaGet reads login's quota:
//
//	doveadm -f tab quota get -u LOGIN
//
// A user without the quota plugin gives no rows.
func (c *Client) QuotaGet(ctx context.Context, login string) ([]Quota, error) {
	if err := checkLogin(login); err != nil {
		return nil, err
	}
	var out []Quota
	_, err := c.run(ctx, []string{"-f", "tab", "quota", "get", "-u", login}, func(r io.Reader) error {
		return readTab(r, []string{quotaRootCol, quotaTypeCol, quotaValueCol, quotaLimitCol}, func(rw row) error {
			var cols [4]string
			for i, name := range []string{quotaRootCol, quotaTypeCol, quotaValueCol, quotaLimitCol} {
				v, err := rw.get(name)
				if err != nil {
					return err
				}
				cols[i] = v
			}
			q := Quota{Root: cols[0], Type: cols[1]}
			if q.Type == "" {
				return errors.New("the answer has a quota row without a type")
			}
			v, err := number("the quota value", cols[2], 63)
			if err != nil {
				return err
			}
			q.Value = int64(v)
			q.Limit = -1
			if l := cols[3]; l != "-" {
				n, err := number("the quota limit", l, 63)
				if err != nil {
					return err
				}
				q.Limit = int64(n)
			}
			out = append(out, q)
			return nil
		})
	})
	if err != nil {
		var de *Error
		if errors.As(err, &de) {
			return nil, err
		}
		return nil, fmt.Errorf("doveadm quota get for %s: %w", login, err)
	}
	return out, nil
}

// StorageLeft is the room left under the tightest STORAGE limit of
// quotas, in bytes, and false when no STORAGE row has a limit.
func StorageLeft(quotas []Quota) (int64, bool) {
	left, limited := int64(0), false
	for _, q := range quotas {
		if q.Type != "STORAGE" || q.Limit < 0 {
			continue
		}
		room := (q.Limit - q.Value) * 1024
		if room < 0 {
			room = 0
		}
		if !limited || room < left {
			left, limited = room, true
		}
	}
	return left, limited
}

// String is the quota row as Dovecot names it, for messages.
func (q Quota) String() string {
	l := "-"
	if q.Limit >= 0 {
		l = strconv.FormatInt(q.Limit, 10)
	}
	return fmt.Sprintf("%s %s %d of %s", q.Root, q.Type, q.Value, l)
}
