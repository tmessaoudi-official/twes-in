#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# An answer is handed over only to the session that asked for it: sessionAnswersInterceptor
# (web/src/app/shared/session/session-answers-interceptor.ts) replaces one arriving after the person or the company
# changed by `SessionLeft`. A facade's own catch block that writes what it keeps (`.set(`, `.update(`) or says
# something (`feedback.`) would still put the old company's refusal into the values SessionData just forgot, or say it
# on the next company's screens: every such block in a file keeping `sessionSignal` values reads `sessionLeft(` or
# `saidAlready(` (shared/errors/said-already.ts), or says why on the catch line or the one above with
# `session-left: <why>`. A failure RequestState handles (`state.fail`, `read`, `write`) is dropped there already.
# Usage: session-answers.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
status=0
read_files=0
blocks=0
for file in "${files[@]}"; do
  grep -q 'sessionSignal[<(]' "$root/$file" 2>/dev/null || continue
  read_files=$((read_files + 1))
  # Each catch block, from its line to its closing brace, as `<line>\t<block on one line>\t<line above>`.
  while IFS=$'\t' read -r line block above; do
    blocks=$((blocks + 1))
    [[ "$block" =~ \.set\(|\.update\(|feedback\. ]] || continue
    [[ "$block" =~ sessionLeft\(|saidAlready\(|session-left: || "$above" == *session-left:* ]] && continue
    printf 'session-answers: FAIL — %s:%d writes or says a failure without reading sessionLeft: an answer dropped because the session moved would land on the next company; read sessionLeft(error) or say why with session-left: <why>\n' "$file" "$line"
    status=1
  done < <(awk '
    function count(s, c,   n) { n = gsub(c, "", s); return n }
    {
      if (depth > 0) {
        body = body " " $0
        depth += count($0, "{") - count($0, "}")
        if (depth <= 0) { printf "%d\t%s\t%s\n", start, body, before; depth = 0 }
      } else if ($0 ~ /catch( \(| \{)/) {
        start = NR; before = previous; body = $0
        tail = $0; sub(/.*catch/, "", tail)
        depth = count(tail, "{") - count(tail, "}")
        if (depth <= 0) { printf "%d\t%s\t%s\n", start, body, before; depth = 0 }
      }
      previous = $0
    }' "$root/$file")
done
# 57 catch blocks were read when this gate was written: far fewer means the scan went blind.
if ((blocks < 50)); then
  printf 'session-answers: FAIL — %d catch blocks read in %d files keeping session values, 50 at least expected: the scan no longer sees them\n' "$blocks" "$read_files"
  exit 1
fi
((status)) && exit 1
printf 'session-answers: OK — %d catch blocks in %d files keeping session values leave a dropped answer unsaid\n' "$blocks" "$read_files"
