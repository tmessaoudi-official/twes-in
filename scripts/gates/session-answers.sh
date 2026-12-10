#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# An answer is handed over only to the session that asked for it: sessionAnswersInterceptor
# (web/src/app/shared/session/session-answers-interceptor.ts) replaces one arriving after the person or the company
# changed by `SessionLeft`. A facade's own catch block that writes what it keeps (`.set(`, `.update(`) or says
# something (`feedback.`) would still put the old company's refusal into the values SessionData just forgot, or say it
# on the next company's screens: every such block in a file keeping `sessionSignal` values reads `sessionLeft(` or
# `saidAlready(` (shared/errors/said-already.ts), or says why on the catch line or the one above with
# `session-left: <why>`. A failure RequestState handles (`state.fail`, `read`, `write`) is dropped there already.
# A block handing the failure to a method of its own (`this.fail(error)`) is read with that method's body, and with
# the bodies of the methods it calls in turn: a write there is the block's, unless a guard read on the way down to it
# excuses it (a guard in a method called beside the write excuses nothing).
# Usage: session-answers.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
# One unit's text (a catch block or a method's body), whether a guard was read above it on this path, and the method it
# is: a write it makes unguarded is the block's failure; the methods it calls are walked in turn, each once a block.
walk() { # text guarded name
  local text=$1 guarded=$2 name=$3 called
  local -a calls
  [[ "$text" =~ sessionLeft\(|saidAlready\(|session-left: ]] && guarded=1
  ((guarded)) && return 0
  if [[ "$text" =~ \.set\(|\.update\(|feedback\. ]] && ((unsaid == 0)); then
    unsaid=1; [[ -z "$name" ]] || through=" through this.$name()"
  fi
  mapfile -t calls < <(perl -ne 'print "$1\n" while /this\.(\w+)\(/g' <<<"$text" | sort -u)
  for called in "${calls[@]}"; do
    [[ -n "$called" && -n "${body[$called]+x}" && -z "${seen[$called]+x}" ]] || continue
    seen[$called]=1
    walk "${body[$called]}" 0 "$called"
  done
}
declare -A seen=()
status=0
read_files=0
blocks=0
for file in "${files[@]}"; do
  grep -q 'sessionSignal[<(]' "$root/$file" 2>/dev/null || continue
  read_files=$((read_files + 1))
  # The file's own methods and arrow properties, each as `<name>\t<body on one line>`.
  declare -A body=()
  while IFS=$'\t' read -r name text; do
    [[ -n "$name" && -z "${body[$name]+x}" ]] && body[$name]=$text
  done < <(perl -0777 -ne '
    while (/^[ \t]*(?:(?:private|protected|public|static|readonly|async|override)\s+)*(\w+)\s*(?:=\s*(?:async\s*)?)?\((?:[^()]|\([^()]*\))*\)\s*(?::[^{=;]*?)?\s*(?:=>\s*)?(?<b>\{(?:[^{}]++|(?&b))*\})/mg) {
      my ($n, $t) = ($1, $+{b}); $t =~ s/\s+/ /g; print "$n\t$t\n";
    }' "$root/$file")
  # Each catch block, from its line to its closing brace, as `<line>\t<block on one line>\t<line above>`.
  while IFS=$'\t' read -r line block above; do
    blocks=$((blocks + 1))
    # Each call path from the block is walked: a guard read on the way down excuses what is written below it, never
    # what the block or a method beside it writes.
    seen=() through='' unsaid=0
    guarded=0; [[ "$above" == *session-left:* ]] && guarded=1
    walk "$block" "$guarded" ''
    ((unsaid)) || continue
    printf 'session-answers: FAIL — %s:%d writes or says a failure%s without reading sessionLeft: an answer dropped because the session moved would land on the next company; read sessionLeft(error) or say why with session-left: <why>\n' "$file" "$line" "$through"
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
