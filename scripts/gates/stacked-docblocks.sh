#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A doc comment sits on what it describes: a /** */ directly under another one is the only one a reader's tools attach, so
# the first is lost or, left behind when its method moved, describes the wrong one. The two are one comment, or the first
# belongs above its own method. A file's own comment stays apart by the blank line after it.
# Read: every .php under api/src, api/tests and api/migrations, every .ts under web/src but the generated types. A floor of
# files read reds a gate gone blind.
# Usage: stacked-docblocks.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=${STACKED_DOCBLOCKS_FLOOR:-3000}

dirs=()
for dir in api/src api/tests api/migrations web/src; do [[ -d "$root/$dir" ]] && dirs+=("$root/$dir"); done
mapfile -t files < <(((${#dirs[@]})) && find "${dirs[@]}" -type f \( -name '*.php' -o -name '*.ts' \) ! -name 'types.gen.ts' | LC_ALL=C sort)
if ((${#files[@]} < floor)); then
  printf 'stacked-docblocks: FAIL — %d file(s) read, under the floor of %d: the sources moved somewhere this gate does not read\n' "${#files[@]}" "$floor"
  exit 1
fi

stacked=$(printf '%s\0' "${files[@]}" | xargs -0 awk -v root="$root/" '
  FNR == 1 { closed = 0 }
  {
    code = $0; sub(/^[ \t]+/, "", code); sub(/[ \t\r]+$/, "", code)
    if (closed && code ~ /^\/\*\*/) printf "  %s:%d: %s\n", substr(FILENAME, length(root) + 1), FNR, substr(code, 1, 110)
    # The end of a comment of its own lines, never one closing a line of code.
    closed = code ~ /\*\/$/ && code ~ /^(\*|\/\*\*)/
  }')
if [[ -n "$stacked" ]]; then
  printf 'stacked-docblocks: FAIL — a doc comment directly under another (merge the two, or put the first above what it describes):\n%s\n' "$stacked"
  exit 1
fi
printf 'stacked-docblocks: OK — %d files, no doc comment directly under another\n' "${#files[@]}"
