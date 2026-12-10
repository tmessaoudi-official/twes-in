#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A list whose rows open an editor on the same page (`listRecord`, shared/form/list-record.ts) opens it from the row's
# name as well as from « Modifier », and the address names the row open (`?open=<id>`), as a record list's first column
# leads to its page: `editorOnAddress`, shared/list/editor-address.ts. Before, the name was plain text on eight lists
# and an address copied while an editor was open opened nothing. Every component calling `listRecord(` calls
# `editorOnAddress(`, or a line of it says why its rows stay off the address, `// editor-address: <why>`. Reads sources
# from the index, specs excluded, and reds below a floor of editor lists, so a pattern that stops matching cannot pass
# over nothing.
# Usage: editors-addressed.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=11
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "editors-addressed: unknown argument $1"; exit 2 ;;
  esac
done
# The toolchain's git reads an exclude pathspec wrongly once a spec is staged: specs are filtered out here instead.
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
status=0
editors=0
for file in "${files[@]}"; do
  path=$root/$file
  [[ -f "$path" ]] || continue
  grep -q 'listRecord(' "$path" || continue
  editors=$((editors + 1))
  grep -q 'editorOnAddress(' "$path" && continue
  if grep -Eq '// editor-address: [^[:space:]]' "$path"; then continue; fi
  printf 'editors-addressed: FAIL — %s opens a row'"'"'s editor through listRecord and puts no row on the address: its names open nothing and a copied address opens nothing (call editorOnAddress, or say // editor-address: <why>)\n' "$file"
  status=1
done
if ((editors < floor)); then
  printf 'editors-addressed: FAIL — %d components calling listRecord found, below the floor of %d: the pattern no longer matches\n' "$editors" "$floor"
  status=1
fi
((status == 0)) && printf 'editors-addressed: ok — %d editor lists, each on the address or saying why\n' "$editors"
exit "$status"
