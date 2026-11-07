// Package clock is the test clock of the 0.3.0 contract (4.3):
// RELICAL_TEST_NOW=<unix seconds> stands in for the present only when
// RELICAL_TEST_ENV=1 is also set, and only for the time arithmetic of
// cut-offs, the removal grace, the hold debounce, the due rule, hold
// periods and the 20-hour removal spacing. Everything else, the clock
// check of removal (R0.4) above all, reads time.Now and never this
// package. Neither variable is set by any shipped unit.
package clock

import (
	"os"
	"regexp"
	"strconv"
	"time"
)

// Variables of the test clock.
const (
	TestEnvVar = "RELICAL_TEST_ENV"
	TestNowVar = "RELICAL_TEST_NOW"
)

var unixRE = regexp.MustCompile(`^[0-9]{9,11}$`)

// Policy returns the clock of the arithmetic of 4.3, read from getenv:
// a fixed RELICAL_TEST_NOW when RELICAL_TEST_ENV is exactly 1 and
// RELICAL_TEST_NOW is unix seconds, else time.Now. A value that is not
// unix seconds is ignored like an unset one.
func Policy(getenv func(string) string) func() time.Time {
	if getenv(TestEnvVar) != "1" {
		return time.Now
	}
	v := getenv(TestNowVar)
	if !unixRE.MatchString(v) {
		return time.Now
	}
	s, err := strconv.ParseInt(v, 10, 64)
	if err != nil {
		return time.Now
	}
	t := time.Unix(s, 0).UTC()
	return func() time.Time { return t }
}

// Arithmetic is Policy of the process environment.
func Arithmetic() func() time.Time { return Policy(os.Getenv) }
