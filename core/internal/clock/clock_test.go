package clock

import (
	"testing"
	"time"
)

func env(m map[string]string) func(string) string { return func(k string) string { return m[k] } }

func near(t time.Time) bool { d := time.Since(t); return d >= -time.Minute && d <= time.Minute }

func TestTheTestClockIsIgnoredWithoutTheTestEnvironment(t *testing.T) {
	for _, m := range []map[string]string{
		{TestNowVar: "1790812800"},
		{TestNowVar: "1790812800", TestEnvVar: "0"},
		{TestNowVar: "1790812800", TestEnvVar: "true"},
		{TestNowVar: "1790812800", TestEnvVar: "1 "},
	} {
		if got := Policy(env(m))(); !near(got) {
			t.Errorf("%v: the clock reads %s, not the real time", m, got)
		}
	}
}

func TestTheTestClockIsHonouredInTheTestEnvironment(t *testing.T) {
	got := Policy(env(map[string]string{TestEnvVar: "1", TestNowVar: "1790812800"}))()
	if !got.Equal(time.Unix(1790812800, 0)) {
		t.Errorf("the clock reads %s", got)
	}
}

func TestATestClockThatIsNotUnixSecondsIsIgnored(t *testing.T) {
	for _, v := range []string{"", "abc", "-1790812800", "1790812800.5", "17908128", "179081280000"} {
		if got := Policy(env(map[string]string{TestEnvVar: "1", TestNowVar: v}))(); !near(got) {
			t.Errorf("%q: the clock reads %s", v, got)
		}
	}
}

func TestArithmeticReadsTheProcessEnvironment(t *testing.T) {
	t.Setenv(TestEnvVar, "")
	t.Setenv(TestNowVar, "1790812800")
	if !near(Arithmetic()()) {
		t.Error("the test clock was honoured without RELICAL_TEST_ENV=1")
	}
	t.Setenv(TestEnvVar, "1")
	if got := Arithmetic()(); !got.Equal(time.Unix(1790812800, 0)) {
		t.Errorf("the clock reads %s", got)
	}
}
