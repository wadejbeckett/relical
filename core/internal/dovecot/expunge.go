package dovecot

import (
	"context"
	"errors"
	"fmt"
	"strconv"
	"strings"
)

// Pair names one message for removal: its UID and its message GUID.
// Dovecot removes it only while both still match, so a UID reused after
// a rebuild, or another message under that UID, is never removed (lab Q5).
type Pair struct {
	UID  uint32
	GUID string
}

// maxExpungeArgv bounds the argument vector of one expunge, far below
// 128 KiB per argument and 2 MiB in total (lab Q4).
const maxExpungeArgv = 64 * 1024

// expungeArgs is the argument vector of section 5.3 R6e of the plan:
//
//	expunge -u LOGIN -- mailbox-guid G ( uid U guid M ) [NOT FLAGGED] before CUTOFF
//	expunge -u LOGIN -- mailbox-guid G ( ( uid U1 guid M1 ) OR ( uid U2 guid M2 ) ... ) [NOT FLAGGED] before CUTOFF
//
// every token one argument. One pair is one group in parentheses; two or
// more are each in their own parentheses, joined by OR, inside an outer
// pair (Dovecot refuses ORs mixed with ANDs without them, lab Q4).
func expungeArgs(login, folderGUID string, pairs []Pair, notFlagged bool, before int64, batch int) ([]string, error) {
	if err := checkLogin(login); err != nil {
		return nil, err
	}
	if !isGUID(folderGUID) {
		return nil, fmt.Errorf("folder GUID %q is not 32 hex digits", folderGUID)
	}
	if len(pairs) == 0 {
		return nil, errors.New("an expunge needs at least one message")
	}
	if len(pairs) > batch {
		return nil, fmt.Errorf("an expunge of %d messages is more than the batch of %d", len(pairs), batch)
	}
	if before <= 0 {
		return nil, fmt.Errorf("an expunge needs a received-before date in unix seconds, got %d", before)
	}
	args := []string{"expunge", "-u", login, "--", "mailbox-guid", folderGUID}
	seen := map[uint32]bool{}
	group := func(p Pair) []string {
		return []string{"(", "uid", strconv.FormatUint(uint64(p.UID), 10), "guid", p.GUID, ")"}
	}
	for _, p := range pairs {
		if p.UID == 0 {
			return nil, errors.New("an expunge pair has uid 0")
		}
		if seen[p.UID] {
			return nil, fmt.Errorf("uid %d is in the expunge twice", p.UID)
		}
		seen[p.UID] = true
		if p.GUID == "" || strings.ContainsAny(p.GUID, "/() \t") || hasControl(p.GUID) {
			return nil, fmt.Errorf("message guid %q of uid %d is not one Dovecot gives", p.GUID, p.UID)
		}
	}
	if len(pairs) == 1 {
		args = append(args, group(pairs[0])...)
	} else {
		args = append(args, "(")
		for i, p := range pairs {
			if i > 0 {
				args = append(args, "OR")
			}
			args = append(args, group(p)...)
		}
		args = append(args, ")")
	}
	if notFlagged {
		args = append(args, "NOT", "FLAGGED")
	}
	args = append(args, "before", strconv.FormatInt(before, 10))
	total := 0
	for _, a := range args {
		total += len(a) + 1
	}
	if total > maxExpungeArgv {
		return nil, fmt.Errorf("an expunge of %d messages needs %d bytes of arguments, more than %d", len(pairs), total, maxExpungeArgv)
	}
	return args, nil
}

// Expunge removes the messages pairs names from the folder with GUID
// folderGUID in login's mailbox, each only while its UID and GUID still
// match, and, with notFlagged, only while it is not \Flagged, and only
// when it was received before the unix time before. Every term is checked
// by Dovecot at the moment of removal. It refuses more than the client's
// ExpungeBatch pairs or 64 KiB of arguments.
//
// The call runs on a context that ignores ctx's cancellation (it keeps
// ctx's values, and the deadline is the client's), so a stopped run never
// interrupts an expunge half way. Exit 0 proves nothing about what was
// removed: an unknown folder GUID, UIDs that are gone and (2.4) an unknown
// folder name all exit 0 (lab Q5); the caller lists the folder again. Any
// Error: line on stderr fails the call.
func (c *Client) Expunge(ctx context.Context, login, folderGUID string, pairs []Pair, notFlagged bool, before int64) error {
	batch := c.ExpungeBatch
	if batch <= 0 {
		batch = DefaultExpungeBatch
	}
	if batch > MaxExpungeBatch {
		batch = MaxExpungeBatch
	}
	args, err := expungeArgs(login, folderGUID, pairs, notFlagged, before, batch)
	if err != nil {
		return err
	}
	res, err := c.run(context.WithoutCancel(ctx), args, nil)
	if err != nil {
		return err
	}
	if lines := ErrorLines(res.stderr); len(lines) > 0 {
		return fmt.Errorf("doveadm expunge for %s, folder %s, reported errors despite exit 0: %s", login, folderGUID, strings.Join(lines, "; "))
	}
	if res.truncated {
		return fmt.Errorf("doveadm expunge for %s, folder %s, wrote more than %d bytes of messages, which could not all be read", login, folderGUID, maxStderr)
	}
	return nil
}
