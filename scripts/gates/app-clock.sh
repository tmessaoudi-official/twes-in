#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every moment the API decides on comes from the application's clock (`Psr\Clock\ClockInterface`, `$this->clock->now()`),
# which a test's MockClock and the demo's moved clock set apart from the server's. A domain method takes the moment as a
# required parameter; a `$now ?? new \DateTimeImmutable()` default read the system clock wherever a caller forgot it.
# Refused in api/src: a DateTime built with no argument or a zone alone, or from a clock word or a shift from now
# (`'today'`, `'now'`, `'+3 days'`, even after `??`), PHP's `time()`, `microtime()`, `date()`, `gmdate()`, `strtotime()`,
# `mktime()`, `date_create()`, `getdate()`, `localtime()`, `gettimeofday()`, `idate()` and `$_SERVER['REQUEST_TIME']`.
# Left alone: a date parsed from data, a fixed day, `'@'.$stamp`, a method or key named like a clock, and `hrtime()`, a
# span measured, no moment. A read that must be the system's (a library comparing with its own `time()`) says why on its
# line or the one above: `// system-clock: <why>`. The SQL half is database-clock.sh.
# Every PHP file git tracks under api/src is read, each one passed over named: a count written here aged by hundreds of
# files, until a whole module could have gone unread under it.
# Usage: app-clock.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    *) echo "app-clock: unknown argument $1" >&2; exit 2 ;;
  esac
done
problems=()
datetime="new[[:space:]]+\\\\?DateTime(Immutable)?[[:space:]]*\\("
# Built with nothing, or with a zone alone: now.
bare="${datetime}[[:space:]]*(\\)|timezone[[:space:]]*:)"
# A quoted string opening on a clock word or a shift from now, anywhere inside the constructor's own parentheses.
word="${datetime}[^)]*['\"][[:space:]]*(now|today|yesterday|tomorrow|midnight|noon|monday|tuesday|wednesday|thursday|friday|saturday|sunday|first day|last day|next |last |this |[+-][[:space:]]*[0-9])"
# PHP's own clock functions, never a method, a static call, a variable, a string or a declaration of that name.
call="(^|[^a-zA-Z0-9_>\$:'\"\\\\])\\\\?(time|microtime|date|gmdate|strtotime|mktime|date_create|date_create_immutable|idate|getdate|localtime|gettimeofday)[[:space:]]*\\("
declared="function[[:space:]]+&?(time|microtime|date|gmdate|strtotime|mktime|date_create|date_create_immutable|idate|getdate|localtime|gettimeofday)[[:space:]]*\\("
request="REQUEST_TIME"
said='//[[:space:]]*system-clock:[[:space:]]*[^[:space:]]'
seen=0 tracked=0
declare -A was_read=()

if [[ ! -d "$root/api/src" ]]; then problems+=("found no api/src")
else
  while IFS= read -r file; do
    seen=$((seen + 1))
    was_read[${file#"$root/"}]=1
    previous=''
    n=0
    while IFS= read -r line || [[ -n "$line" ]]; do
      n=$((n + 1))
      code=${line#"${line%%[![:space:]]*}"}
      if [[ "$code" == '*'* || "$code" == '/*'* || "$code" == '//'* || "$code" == '#'* ]]; then previous=$line; continue; fi
      read_off=0
      [[ "$code" =~ $bare || "$code" =~ $word || "$code" == *"$request"* ]] && read_off=1
      [[ "$code" =~ $call ]] && ! [[ "$code" =~ $declared ]] && read_off=1
      if ((read_off)) && ! [[ "$line" =~ $said || "$previous" =~ $said ]]; then
        problems+=("${file#"$root/"}:$n: ${code:0:110}")
      fi
      previous=$line
    done < "$file"
  done < <(find "$root/api/src" -name '*.php' -type f | sort)
  while IFS= read -r file; do
    tracked=$((tracked + 1))
    # Deleted and not yet staged, it holds nothing to read.
    if [[ -e "$root/$file" && -z "${was_read[$file]:-}" ]]; then problems+=("$file: tracked and never read"); fi
  done < <(git -C "$root" ls-files -- 'api/src/*.php')
  ((seen > 0)) || problems+=("read no PHP file under api/src")
  ((tracked > 0)) || problems+=("git tracks no PHP file under api/src: nothing says what should have been read")
fi

if ((${#problems[@]})); then
  printf 'app-clock: FAIL — %d read(s) of the system clock in api/src, or source(s) unread (take the moment from ClockInterface, a required parameter in Domain/, or say why on the line with // system-clock: <why>):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'app-clock: OK — %d PHP files, every moment from the application clock unless it says why\n' "$seen"
