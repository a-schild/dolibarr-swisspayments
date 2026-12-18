#!/usr/bin/env bash
# Release gate + release notes, used by .github/workflows/release.yml.
#
#   .github/scripts/release-check.sh <tag> <notes-file>
#
# Fails (exit 1) unless
#   - <tag> equals `const VERSION` in core/modules/modSwisspayments.class.php, and
#   - CHANGELOG.md has a non-empty "## [<tag>]" section.
# On success the body of that CHANGELOG section (without its heading, hard-wrapped lines
# joined) is written to <notes-file>.
set -euo pipefail

TAG="${1:?usage: release-check.sh <tag> <notes-file>}"
OUT="${2:?usage: release-check.sh <tag> <notes-file>}"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DESCRIPTOR="$ROOT/core/modules/modSwisspayments.class.php"
CHANGELOG="$ROOT/CHANGELOG.md"

VERSION="$(sed -n "s/^[[:space:]]*const VERSION = '\([^']*\)';.*/\1/p" "$DESCRIPTOR" | head -n 1)"
if [ -z "$VERSION" ]; then
  echo "::error::No 'const VERSION' found in ${DESCRIPTOR#"$ROOT"/}"
  exit 1
fi
if [ "$TAG" != "$VERSION" ]; then
  echo "::error::Tag '$TAG' does not match const VERSION '$VERSION' in ${DESCRIPTOR#"$ROOT"/}. Bump VERSION (or tag the right commit) and tag again."
  exit 1
fi

# Section body: the lines after "## [<tag>]" up to the next "## " heading.
awk -v head="## [$TAG]" '
  index($0, head) == 1 { found = 1; next }
  found && /^## /      { exit }
  found                { print }
' "$CHANGELOG" > "$OUT"

# Unwrap the hard-wrapped CHANGELOG lines (GitHub renders a single newline in a release
# body as a line break): a line that does not start a new block (blank line, heading or
# list item, possibly indented) is joined onto the previous one.
awk '
  function flush() { if (have) print buf; have = 0 }
  /^[[:space:]]*$/                                { flush(); print ""; next }
  /^[[:space:]]*(#|[-*+][[:space:]]|[0-9]+\.[[:space:]])/ { flush(); buf = $0; have = 1; next }
  have { sub(/^[[:space:]]+/, ""); buf = buf " " $0; next }
                                                  { buf = $0; have = 1 }
  END { flush() }
' "$OUT" > "$OUT.tmp" && mv "$OUT.tmp" "$OUT"

# Trim leading/trailing blank lines.
sed -i -e '/./,$!d' "$OUT"
sed -i -e ':a' -e '/^\n*$/{$d;N;ba' -e '}' "$OUT"

if ! grep -q '[^[:space:]]' "$OUT"; then
  echo "::error::CHANGELOG.md has no (or an empty) '## [$TAG]' section. Add the release notes there and tag again."
  exit 1
fi

echo "Tag $TAG matches VERSION; release notes from CHANGELOG.md ($(wc -l < "$OUT") lines):"
cat "$OUT"
