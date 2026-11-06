package dovecot

import (
	"strings"
	"testing"
)

// A column the header does not name is an error, never the first
// column's value.
func TestRowGetFailsClosed(t *testing.T) {
	var got []string
	err := readTab(strings.NewReader("messages\tguid\n5\t70ec6d1c11aced6a721000006811dde9\n"), nil, func(rw row) error {
		v, err := rw.get("guid")
		if err != nil {
			return err
		}
		got = append(got, v)
		v, err = rw.get("mailbox")
		if err == nil {
			t.Errorf("a column the header lacks gave %q", v)
		}
		return nil
	})
	if err != nil || len(got) != 1 || got[0] != "70ec6d1c11aced6a721000006811dde9" {
		t.Fatalf("got %q, err %v", got, err)
	}
}
