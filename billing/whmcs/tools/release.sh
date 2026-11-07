#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-3.0-or-later
#
# Builds the release package of Relical for WHMCS for a tagged version:
# relical-for-whmcs-VERSION.zip, holding modules/servers/relical/,
# modules/addons/relicalbilling/, LICENSE, README.md, CHANGELOG.md and the
# administrator's guides docs/INSTALL.md and docs/BILLING.md, and a .sha256
# beside it.
#
# Usage: billing/whmcs/tools/release.sh VERSION [OUTDIR]
#        (OUTDIR defaults to dist/ at the repository root)
#
# The package is built from `git archive` of tag whmcs-vVERSION, never from
# the working tree. It refuses (exit 2) when VERSION is not X.Y.Z, the tag is
# missing, the working tree has uncommitted changes, or at the tag
# Module::VERSION, whmcs.json or the newest CHANGELOG.md entry is another
# version or that entry is still marked unreleased. It fails (exit 1) when the
# archive does not hold exactly the module files tracked at the tag plus the
# five documents, or holds a development file.
set -euo pipefail

# tar applies the umask to the modes it extracts and zip stores those modes,
# so a fixed umask keeps the package bytes the same on every builder.
umask 022

die() { echo "release.sh: $*" >&2; exit 2; }

version=${1:?usage: billing/whmcs/tools/release.sh VERSION [OUTDIR]}
outdir=${2:-}

[[ "$version" =~ ^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]] ||
  die "VERSION must look like 1.2.3 (got \"$version\")"

root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
if [[ -z "$outdir" ]]; then
  outdir="$root/dist"
elif [[ "$outdir" != /* ]]; then
  outdir="$PWD/$outdir"
fi
cd "$root"

w=billing/whmcs
tag="whmcs-v$version"
name="relical-for-whmcs-$version"
zip="$outdir/$name.zip"

git rev-parse -q --verify "refs/tags/$tag^{commit}" >/dev/null || die "tag $tag does not exist"
git diff --quiet && git diff --cached --quiet ||
  die "working tree has uncommitted changes; commit or stash them first"

module_version=$(git show "$tag:$w/modules/servers/relical/lib/Support/Module.php" |
  sed -n "s/.*public const VERSION = '\([^']*\)'.*/\1/p")
[[ "$module_version" == "$version" ]] ||
  die "Module::VERSION at $tag is \"$module_version\", not \"$version\""

json_version=$(git show "$tag:$w/modules/servers/relical/whmcs.json" |
  sed -n 's/^[[:space:]]*"version"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' | head -n 1)
[[ "$json_version" == "$version" ]] ||
  die "whmcs.json at $tag has version \"$json_version\", not \"$version\""

entry=$(git show "$tag:$w/CHANGELOG.md" | grep -m 1 '^## ' || true)
entry_version=$(sed -n 's/^## \([^[:space:]]*\).*/\1/p' <<<"$entry")
[[ "$entry_version" == "$version" ]] ||
  die "newest entry of CHANGELOG.md at $tag is \"$entry_version\", not \"$version\""
if grep -qi 'unreleased' <<<"$entry"; then
  die "CHANGELOG.md at $tag still marks $version as unreleased"
fi

# The shipped paths, as tracked at the tag, and where each lands in the package.
shipped=("$w/modules/servers/relical" "$w/modules/addons/relicalbilling" "$w/README.md" "$w/CHANGELOG.md"
  "$w/docs/INSTALL.md" "$w/docs/BILLING.md" LICENSE)

mkdir -p "$outdir"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/src" "$work/$name"
git archive --format=tar "$tag" -- "${shipped[@]}" | tar -xf - -C "$work/src"
mkdir -p "$work/$name/modules/servers" "$work/$name/modules/addons" "$work/$name/docs"
mv "$work/src/$w/modules/servers/relical" "$work/$name/modules/servers/relical"
mv "$work/src/$w/modules/addons/relicalbilling" "$work/$name/modules/addons/relicalbilling"
mv "$work/src/$w/README.md" "$work/src/$w/CHANGELOG.md" "$work/src/LICENSE" "$work/$name/"
mv "$work/src/$w/docs/INSTALL.md" "$work/src/$w/docs/BILLING.md" "$work/$name/docs/"

rm -f "$zip" "$zip.sha256"
(cd "$work" && find "$name" -type f | LC_ALL=C sort | TZ=UTC zip -X -q -D "$zip" -@)

fail() {
  rm -f "$zip"
  echo "release.sh: $*" >&2
  exit 1
}

# Exactly the module files tracked at the tag, plus the five documents.
expected=$( {
  git ls-tree -r --name-only "$tag" -- "$w/modules/servers/relical" "$w/modules/addons/relicalbilling" |
    sed "s#^$w/##"
  printf 'LICENSE\nREADME.md\nCHANGELOG.md\ndocs/INSTALL.md\ndocs/BILLING.md\n'
} | sed "s#^#$name/#" | LC_ALL=C sort)
actual=$(unzip -Z1 "$zip" | LC_ALL=C sort)
if [[ "$expected" != "$actual" ]]; then
  diff <(echo "$expected") <(echo "$actual") >&2 || true
  fail "archive contents differ from the files tracked at $tag"
fi

# No development file ships: the modules need nothing from composer.
dev=$(grep -E '(^|/)(tests|vendor|tools|\.phpunit\.cache)/|(^|/)(composer\.(json|lock)|phpunit\.xml(\.dist)?|phpstan\.neon(\.dist)?|\.gitignore|\.gitattributes)$' <<<"$actual" || true)
if [[ -n "$dev" ]]; then
  echo "$dev" >&2
  fail "archive holds development files"
fi

(cd "$outdir" && sha256sum "$name.zip" >"$name.zip.sha256")
echo "$zip ($(wc -l <<<"$actual") files)"
cat "$zip.sha256"
