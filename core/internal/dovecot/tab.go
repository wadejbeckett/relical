package dovecot

import (
	"bufio"
	"errors"
	"fmt"
	"io"
	"strconv"
	"strings"
	"unicode/utf8"
)

// scanLines calls fn for each line of r as it arrives, refusing a line
// longer than MaxLine.
func scanLines(r io.Reader, fn func(line string) error) error {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 0, 64*1024), MaxLine)
	sc.Split(splitLF)
	for sc.Scan() {
		if err := fn(sc.Text()); err != nil {
			return err
		}
	}
	if err := sc.Err(); err != nil {
		if errors.Is(err, bufio.ErrTooLong) {
			return ErrLineTooLong
		}
		return err
	}
	return nil
}

// row is one line of a "-f tab" answer, read by its header.
type row struct {
	col  map[string]int
	cols []string
}

// get is the value of the column the header names name. A name the
// header lacks is an error, never another column's value.
func (r row) get(name string) (string, error) {
	i, ok := r.col[name]
	if !ok {
		return "", fmt.Errorf("the answer has no column %q", name)
	}
	return r.cols[i], nil
}

// readTab reads a "-f tab" answer from r as it arrives: a header line
// naming the columns, then one line per row with exactly as many
// tab-separated values. Every name in need must be in the header (in any
// position: Dovecot prints its own order, lab Q3). An answer with no
// lines at all has no rows. fn is called for each row; its error stops
// the reading.
func readTab(r io.Reader, need []string, fn func(row) error) error {
	var col map[string]int
	var width int
	return scanLines(r, func(line string) error {
		cols := strings.Split(line, "\t")
		if col == nil {
			col = map[string]int{}
			for i, c := range cols {
				if _, dup := col[c]; !dup {
					col[c] = i
				}
			}
			var missing []string
			for _, n := range need {
				if _, ok := col[n]; !ok {
					missing = append(missing, n)
				}
			}
			if len(missing) > 0 {
				return fmt.Errorf("the answer has no header naming %s: %q", strings.Join(missing, ", "), line)
			}
			width = len(cols)
			return nil
		}
		if len(cols) != width {
			return fmt.Errorf("the answer has a line with %d columns under a header of %d: %q", len(cols), width, line)
		}
		return fn(row{col: col, cols: cols})
	})
}

// number parses a decimal count as Dovecot prints it: digits only.
func number(field, s string, bits int) (uint64, error) {
	if s == "" || strings.TrimLeft(s, "0123456789") != "" {
		return 0, fmt.Errorf("the answer has %q for %s", s, field)
	}
	n, err := strconv.ParseUint(s, 10, bits)
	if err != nil {
		return 0, fmt.Errorf("the answer has %q for %s", s, field)
	}
	return n, nil
}

// isGUID reports whether s is a mailbox GUID as Dovecot prints it: 32
// lower-case hex digits.
func isGUID(s string) bool {
	if len(s) != 32 {
		return false
	}
	for i := 0; i < len(s); i++ {
		c := s[i]
		if !(c >= '0' && c <= '9' || c >= 'a' && c <= 'f') {
			return false
		}
	}
	return true
}

// hasControl reports whether s holds a control character (C0, DEL, C1)
// or is not UTF-8.
func hasControl(s string) bool {
	if !utf8.ValidString(s) {
		return true
	}
	for _, r := range s {
		if r < 0x20 || (r >= 0x7f && r < 0xa0) {
			return true
		}
	}
	return false
}
