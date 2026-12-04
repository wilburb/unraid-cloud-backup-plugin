#!/bin/bash
# Static checks: shellcheck, php -l (including .page bodies), xmllint on the .plg.
# Tools that are not installed are reported and skipped unless CI=true.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
fail=0

need() {
  if command -v "$1" >/dev/null 2>&1; then return 0; fi
  if [[ "${CI:-}" == "true" ]]; then
    echo "missing required tool: $1" >&2
    fail=1
  else
    echo "skipping: $1 not installed" >&2
  fi
  return 1
}

if need shellcheck; then
  mapfile -t shells < <(grep -rIlE '^#!/(usr/)?bin/(env )?bash' src build tests --exclude='*.bats')
  if ((${#shells[@]})); then
    shellcheck -x "${shells[@]}" || fail=1
  fi
fi

if need php; then
  while IFS= read -r -d '' f; do
    php -l "$f" >/dev/null || fail=1
  done < <(find src tests -name '*.php' -print0)
  # A .page file is a header, a line of ---, then PHP/HTML. Lint the body.
  while IFS= read -r -d '' f; do
    sed '1,/^---$/d' "$f" | php -l >/dev/null || { echo "php -l failed: $f" >&2; fail=1; }
  done < <(find src -name '*.page' -print0)
fi

if need xmllint; then
  while IFS= read -r -d '' f; do
    xmllint --noout "$f" || fail=1
  done < <(find plugin -name '*.plg' -print0)
fi

exit "$fail"
