#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# No script reaches the application through a `php -r` snippet naming its classes, on its line or a helper's: such a snippet is read by no PHPStan
# and run only where its script runs, and the staging check went red six days after a constructor it called took a key
# ring instead of a string. A script reaches application code through a console command the suite runs
# (`bin/console app:mfa:code`, `app:mail-stop:token`). Read: the Makefile, and in scripts/, infra/
# and .github/ every shell, PowerShell, YAML and make file, a shell script with no extension (the shop's own command) by
# its first line.
# Usage: php-snippets.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=205
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "php-snippets: unknown argument $1" >&2; exit 2 ;;
  esac
done
problems=()
read=0

while IFS= read -r file; do
  read=$((read + 1))
  lineNumber=0
  while IFS= read -r line; do
    lineNumber=$((lineNumber + 1))
    [[ $line =~ ^[[:space:]]*# ]] && continue
    # A class named with its namespace, `App\\Kernel` or `App\\Identity\\…`, in a shell string: what a `php -r` (or a helper wrapping one) runs.
    [[ $line =~ App\\\\?[A-Z] ]] \
      && problems+=("${file#"$root/"}:$lineNumber names application code in a shell string, which no check reads: call a console command the suite runs")
  done <"$file"
done < <(
  { [[ -f "$root/Makefile" ]] && printf '%s\n' "$root/Makefile"
    { find "$root/scripts" "$root/infra" "$root/.github" -type f \( -name '*.sh' -o -name '*.yml' -o -name '*.yaml' -o -name '*.mk' -o -name 'Makefile' -o -name '*.ps1' \) 2>/dev/null
      while IFS= read -r file; do
        first=$(head -c 200 "$file" | sed -n 1p)
        if [[ "$first" =~ ^#!.*[/[:space:]](ba|da|a|k|z)?sh([[:space:]]|$) ]]; then printf '%s\n' "$file"; fi
      done < <(find "$root/scripts" "$root/infra" "$root/.github" -type f ! -name '*.*' ! -name Makefile 2>/dev/null)
    } | grep -v '/scripts/gates/tests/' | grep -v '/scripts/refactor/tests/'
  } | LC_ALL=C sort
)

((read >= floor)) \
  || problems+=("read $read file(s), below the floor of $floor: the search reads less than it should")

if ((${#problems[@]})); then
  printf 'php-snippets: FAIL\n'
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'php-snippets: OK — %d files read, no php -r naming application code\n' "$read"
