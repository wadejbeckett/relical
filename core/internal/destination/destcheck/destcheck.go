// Package destcheck finds code that reaches a configured destination
// directly instead of receiving a destination.Target (plan 7a.1). The
// source tests of the archive and escrow packages run it on their own
// directories; nothing else imports it.
package destcheck

import (
	"fmt"
	"go/ast"
	"go/importer"
	"go/parser"
	"go/token"
	"go/types"
	"io/fs"
	"os"
	"path/filepath"
	"sort"
	"strings"
)

const configPath = "github.com/wadejbeckett/relical/core/internal/config"

// configUses are the members of config.Config that hand out a
// destination or one of its repository strings.
var configUses = map[string]bool{"Destinations": true, "DestinationFor": true, "ArchiveFor": true, "Base": true}

// Violations type-checks every package at or below dir (its non-test Go
// files; testdata, vendor and hidden directories are skipped) and returns
// one line per place that reads a config.Destination field or method,
// holds a value whose type is or contains config.Destination, or uses a
// config.Config member that hands out a destination or a repository
// string (Destinations, DestinationFor, ArchiveFor, Base). A package that
// does not type-check is an error, never a pass.
func Violations(dir string) ([]string, error) {
	if _, err := os.Stat(dir); err != nil {
		return nil, err
	}
	fset := token.NewFileSet()
	imp := importer.ForCompiler(fset, "source", nil)
	var out []string
	err := filepath.WalkDir(dir, func(path string, d fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if !d.IsDir() {
			return nil
		}
		if path != dir {
			n := d.Name()
			if n == "testdata" || n == "vendor" || strings.HasPrefix(n, ".") || strings.HasPrefix(n, "_") {
				return filepath.SkipDir
			}
		}
		v, err := checkPackage(fset, imp, path)
		if err != nil {
			return err
		}
		out = append(out, v...)
		return nil
	})
	return out, err
}

func checkPackage(fset *token.FileSet, imp types.Importer, dir string) ([]string, error) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	var files []*ast.File
	for _, e := range entries {
		n := e.Name()
		if e.IsDir() || !strings.HasSuffix(n, ".go") || strings.HasSuffix(n, "_test.go") {
			continue
		}
		f, err := parser.ParseFile(fset, filepath.Join(dir, n), nil, parser.SkipObjectResolution)
		if err != nil {
			return nil, err
		}
		files = append(files, f)
	}
	if len(files) == 0 {
		return nil, nil
	}
	info := &types.Info{
		Types:      map[ast.Expr]types.TypeAndValue{},
		Uses:       map[*ast.Ident]types.Object{},
		Selections: map[*ast.SelectorExpr]*types.Selection{},
	}
	conf := types.Config{Importer: imp}
	if _, err := conf.Check(dir, fset, files, info); err != nil {
		return nil, fmt.Errorf("type-checking %s: %w", dir, err)
	}

	seen := map[string]bool{}
	var out []string
	add := func(pos token.Pos, format string, args ...any) {
		s := fset.Position(pos).String() + ": " + fmt.Sprintf(format, args...)
		if !seen[s] {
			seen[s] = true
			out = append(out, s)
		}
	}
	for sel, s := range info.Selections {
		if isDestination(s.Recv()) {
			add(sel.Sel.Pos(), "reads config.Destination.%s", sel.Sel.Name)
		}
	}
	for id, obj := range info.Uses {
		if obj.Pkg() == nil || obj.Pkg().Path() != configPath || !configUses[obj.Name()] {
			continue
		}
		switch o := obj.(type) {
		case *types.Var:
			if o.IsField() {
				add(id.Pos(), "uses config.Config.%s", o.Name())
			}
		case *types.Func:
			if o.Type().(*types.Signature).Recv() != nil {
				add(id.Pos(), "calls config.Config.%s", o.Name())
			}
		}
	}
	for e, tv := range info.Types {
		if tv.IsType() || tv.Type == nil {
			continue
		}
		if containsDestination(tv.Type, map[types.Type]bool{}) {
			add(e.Pos(), "holds a value of type %s, which is or contains config.Destination", tv.Type)
		}
	}
	sort.Strings(out)
	return out, nil
}

// isDestination reports whether t is config.Destination or a pointer to it.
func isDestination(t types.Type) bool {
	if p, ok := t.(*types.Pointer); ok {
		t = p.Elem()
	}
	n, ok := t.(*types.Named)
	return ok && n.Obj().Pkg() != nil && n.Obj().Pkg().Path() == configPath && n.Obj().Name() == "Destination"
}

// containsDestination reports whether a value of type t is or carries a
// config.Destination: directly, through pointers, slices, arrays, maps,
// channels, struct fields or results of a function value. Named types
// other than config.Destination are looked into through their underlying
// type, except config.Config, whose destinations are caught by
// configUses (an archive pipeline may read its other settings).
func containsDestination(t types.Type, seen map[types.Type]bool) bool {
	if seen[t] {
		return false
	}
	seen[t] = true
	if isDestination(t) {
		return true
	}
	switch u := t.(type) {
	case *types.Named:
		if u.Obj().Pkg() != nil && u.Obj().Pkg().Path() == configPath && u.Obj().Name() == "Config" {
			return false
		}
		return containsDestination(u.Underlying(), seen)
	case *types.Pointer:
		return containsDestination(u.Elem(), seen)
	case *types.Slice:
		return containsDestination(u.Elem(), seen)
	case *types.Array:
		return containsDestination(u.Elem(), seen)
	case *types.Map:
		return containsDestination(u.Key(), seen) || containsDestination(u.Elem(), seen)
	case *types.Chan:
		return containsDestination(u.Elem(), seen)
	case *types.Struct:
		for i := 0; i < u.NumFields(); i++ {
			if containsDestination(u.Field(i).Type(), seen) {
				return true
			}
		}
	case *types.Tuple:
		for i := 0; i < u.Len(); i++ {
			if containsDestination(u.At(i).Type(), seen) {
				return true
			}
		}
	case *types.Signature:
		return containsDestination(u.Params(), seen) || containsDestination(u.Results(), seen)
	}
	return false
}
