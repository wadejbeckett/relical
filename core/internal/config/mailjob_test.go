package config

import (
	"strings"
	"testing"
)

// Mail is a part a job backs up from slice 3 on: a job with Mail alone,
// and one with Website files, Databases and Mail, load with their sources
// as written.
func TestAJobMayBackUpMail(t *testing.T) {
	for _, sources := range [][]any{{"mail"}, {"files", "db", "mail"}, {"mail", "files"}} {
		c, err := loadJobs(t, jobWith(func(j map[string]any) { j["sources"] = sources }))
		if err != nil {
			t.Errorf("sources %v: %v", sources, err)
			continue
		}
		var want []string
		for _, s := range sources {
			want = append(want, s.(string))
		}
		if got := strings.Join(c.Jobs[0].Sources, ","); got != strings.Join(want, ",") {
			t.Errorf("sources %v read as %s", sources, got)
		}
	}
}
