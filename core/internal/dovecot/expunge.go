package dovecot

import (
	"context"
	"errors"
	"fmt"
	"math"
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
// 128 KiB per argument and 2 MiB in total (lab Q4). A Maildir GUID
// carries the server's host name, so 64 KiB holds fewer pairs than
// MaxExpungeBatch when the name is long; ExpungeBatches splits by both.
const maxExpungeArgv = 64 * 1024

// checkPairs refuses a uid of 0, a uid named twice and a message GUID
// Dovecot does not give.
func checkPairs(pairs []Pair) error {
	seen := make(map[uint32]bool, len(pairs))
	for _, p := range pairs {
		if p.UID == 0 {
			return errors.New("an expunge pair has uid 0")
		}
		if seen[p.UID] {
			return fmt.Errorf("uid %d is in the expunge twice", p.UID)
		}
		seen[p.UID] = true
		if p.GUID == "" || strings.ContainsAny(p.GUID, "/() \t") || hasControl(p.GUID) {
			return fmt.Errorf("message guid %q of uid %d is not one Dovecot gives", p.GUID, p.UID)
		}
	}
	return nil
}

// pairArgv is the most bytes of arguments (each with its NUL) one pair
// adds to an expunge: "(" "uid" U "guid" M ")" and the "OR" before it.
func pairArgv(p Pair) int {
	uid := strconv.FormatUint(uint64(p.UID), 10)
	return len("(") + 1 + len("uid") + 1 + len(uid) + 1 + len("guid") + 1 + len(p.GUID) + 1 + len(")") + 1 + len("OR") + 1
}

// expungeFrame is the most bytes of arguments an expunge takes besides
// its pairs: the command, the login, the folder GUID, the outer
// parentheses, NOT FLAGGED and the longest received-before date.
func expungeFrame(login, folderGUID string) int {
	total := 0
	for _, a := range []string{"expunge", "-u", login, "--", "mailbox-guid", folderGUID, "(", ")", "NOT", "FLAGGED", "before", strconv.FormatInt(math.MaxInt64, 10)} {
		total += len(a) + 1
	}
	return total
}

func (c *Client) expungeBatch() int {
	batch := c.ExpungeBatch
	if batch <= 0 {
		batch = DefaultExpungeBatch
	}
	if batch > MaxExpungeBatch {
		batch = MaxExpungeBatch
	}
	return batch
}

// ExpungeBatches splits pairs, in their order, into batches Expunge
// accepts for login and folderGUID: none longer than the client's
// ExpungeBatch and none needing more than 64 KiB of arguments, whatever
// notFlagged and the date. It refuses what Expunge would refuse for the
// whole list (a uid twice, even in two batches), and a pair that needs
// more than 64 KiB alone.
func (c *Client) ExpungeBatches(login, folderGUID string, pairs []Pair) ([][]Pair, error) {
	if err := checkLogin(login); err != nil {
		return nil, err
	}
	if !isGUID(folderGUID) {
		return nil, fmt.Errorf("folder GUID %q is not 32 hex digits", folderGUID)
	}
	if len(pairs) == 0 {
		return nil, errors.New("an expunge needs at least one message")
	}
	if err := checkPairs(pairs); err != nil {
		return nil, err
	}
	batch := c.expungeBatch()
	frame := expungeFrame(login, folderGUID)
	var out [][]Pair
	start, size := 0, frame
	for i, p := range pairs {
		n := pairArgv(p)
		if frame+n > maxExpungeArgv {
			return nil, fmt.Errorf("uid %d alone needs more than %d bytes of arguments", p.UID, maxExpungeArgv)
		}
		if i-start == batch || size+n > maxExpungeArgv {
			out = append(out, pairs[start:i:i])
			start, size = i, frame
		}
		size += n
	}
	return append(out, pairs[start:len(pairs):len(pairs)]), nil
}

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
	if err := checkPairs(pairs); err != nil {
		return nil, err
	}
	args := []string{"expunge", "-u", login, "--", "mailbox-guid", folderGUID}
	group := func(p Pair) []string {
		return []string{"(", "uid", strconv.FormatUint(uint64(p.UID), 10), "guid", p.GUID, ")"}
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
		return nil, fmt.Errorf("an expunge of %d messages needs %d bytes of arguments, more than %d (ExpungeBatches splits by both)", len(pairs), total, maxExpungeArgv)
	}
	return args, nil
}

// Expunge removes the messages pairs names from the folder with GUID
// folderGUID in login's mailbox, each only while its UID and GUID still
// match, and, with notFlagged, only while it is not \Flagged, and only
// when it was received before the unix time before. Every term is checked
// by Dovecot at the moment of removal. It refuses more than the client's
// ExpungeBatch pairs or 64 KiB of arguments; ExpungeBatches makes
// batches it accepts.
//
// The call runs on a context that ignores ctx's cancellation (it keeps
// ctx's values, and the deadline is the client's), so a stopped run never
// interrupts an expunge half way. Exit 0 proves nothing about what was
// removed: an unknown folder GUID, UIDs that are gone and (2.4) an unknown
// folder name all exit 0 (lab Q5); the caller lists the folder again. Any
// Error: line on stderr fails the call.
func (c *Client) Expunge(ctx context.Context, login, folderGUID string, pairs []Pair, notFlagged bool, before int64) error {
	args, err := expungeArgs(login, folderGUID, pairs, notFlagged, before, c.expungeBatch())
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
