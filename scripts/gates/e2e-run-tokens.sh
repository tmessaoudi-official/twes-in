#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A browser scenario names its own records with the run's digits, `runDigits()` or `runToken()` (web/e2e/run.ts), never
# a base-36 token: `Date.now().toString(36)` drew « MWGMWXMF », the widest letters, a list gave a low column way to fit
# the name, and the scenario reading its row by that column found nothing. Digits draw alike every run.
# Usage: e2e-run-tokens.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=101
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "e2e-run-tokens: unknown argument $1" >&2; exit 2 ;;
  esac
done
problems=()
uses=0

while IFS= read -r file; do
  [[ -f "$file" ]] || continue
  relative=${file#"$root/"}
  lineNumber=0
  while IFS= read -r line; do
    lineNumber=$((lineNumber + 1))
    # A comment may name what is refused; only code is read.
    code=${line%%//*}
    [[ $code =~ ^[[:space:]]*\* ]] && continue
    [[ $code == *'toString(36)'* ]] \
      && problems+=("$relative:$lineNumber names its records in base-36 letters, whose width changes every run: use runToken() or runDigits() from web/e2e/run.ts")
    rest=$code
    while [[ $rest =~ run(Token|Digits)\(\) ]]; do
      uses=$((uses + 1))
      rest=${rest#*"${BASH_REMATCH[0]}"}
    done
  done <"$file"
done < <(find "$root"/web -path "$root/web/node_modules" -prune -o -path "$root/web/e2e*" -name '*.ts' -print 2>/dev/null | LC_ALL=C sort)

((uses >= floor)) \
  || problems+=("found $uses use(s) of runToken() or runDigits(), below the floor of $floor: the search reads less than it should")

if ((${#problems[@]})); then
  printf 'e2e-run-tokens: FAIL\n'
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'e2e-run-tokens: OK — %d uses of the run'\''s digits, no base-36 token\n' "$uses"
