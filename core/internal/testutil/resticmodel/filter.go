package resticmodel

import (
	"path/filepath"
	"strings"
)

// An include pattern, matched as restic's filter package does (checked
// against restic 0.19.1 in the fake's integration test):
//   - the pattern is split at "/"; a trailing "/" is dropped;
//   - a pattern starting with "/" is matched from the root of the
//     restored tree (the subfolder for "<snap>:<subfolder>"); any other
//     pattern may start at any depth ("ab11" matches "/c/ab/ab11");
//   - each part is a filepath.Match glob, with "\" escaping the next
//     character, and "**" matches any number of parts;
//   - a pattern that matches a directory selects everything below it
//     ("/c" restores /c/ab/ab11), and the directories above a selected
//     node are restored as its parents;
//   - a pattern part never matches part of a name ("/c/ab/ab1" selects
//     nothing).
type pattern struct {
	parts []string
}

func parsePattern(s string) (pattern, bool) {
	s = filepath.ToSlash(s)
	abs := strings.HasPrefix(s, "/")
	s = strings.Trim(s, "/")
	if s == "" {
		return pattern{}, false
	}
	parts := strings.Split(s, "/")
	if !abs {
		parts = append([]string{"**"}, parts...)
	}
	return pattern{parts: parts}, true
}

func splitPath(p string) []string {
	p = strings.Trim(p, "/")
	if p == "" {
		return nil
	}
	return strings.Split(p, "/")
}

// matches reports whether the pattern matches path or a directory above it.
func (pt pattern) matches(path string) bool {
	return matchParts(pt.parts, splitPath(path), true)
}

// childMayMatch reports whether something below directory path could match.
func (pt pattern) childMayMatch(path string) bool {
	return matchParts(pt.parts, splitPath(path), false)
}

// matchParts matches pattern parts against path parts. With prefix, the
// pattern must be used up (the rest of the path lies below a match);
// without, the path must be used up with pattern parts left (a child
// may still match).
func matchParts(pat, str []string, prefix bool) bool {
	if len(pat) == 0 {
		return prefix
	}
	if pat[0] == "**" {
		for i := 0; i <= len(str); i++ {
			if matchParts(pat[1:], str[i:], prefix) {
				return true
			}
		}
		return !prefix
	}
	if len(str) == 0 {
		return !prefix
	}
	ok, err := filepath.Match(pat[0], str[0])
	if err != nil || !ok {
		return false
	}
	return matchParts(pat[1:], str[1:], prefix)
}
