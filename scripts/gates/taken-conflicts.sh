#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A value another record already holds (a name, a code, a number, an address already a member, a format another series
# prints) is refused on the field that holds it, `DomainRule::conflict(<field>, …, '<reason>')`, so the form says it
# under that field. A bare ConflictHttpException carries no field and was said only above the form. So no catch of a
# `*Taken`, `AlreadyAMember` or `*Overlap` class in api/src throws one, unless the throw's line or the one above says why the
# refusal is the act's, not a field's: `// taken-conflict: <why>` (a number taken at issue). A floor of 40 such catches
# read, so a renamed family reds rather than passes on nothing.
# Usage: taken-conflicts.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=${TAKEN_CONFLICTS_FLOOR:-40}
problems=()
read_count=0

if [[ ! -d "$root/api/src" ]]; then problems+=("found no api/src")
else
  # awk's -v would read the backslash as an escape of its own, so the pattern reaches it through the environment.
  export catch_of_taken='catch[[:space:]]*\([^)]*(Taken|AlreadyAMember|Overlap)[[:space:]|)]'
  while IFS= read -r file; do
    # Each such catch, then its block's lines until the one closing it: a line starting with « } ».
    while IFS=$'\t' read -r kind n text; do
      case $kind in
        catch) read_count=$((read_count + 1)) ;;
        bare) problems+=("${file#"$root/"}:$n: ${text:0:110}") ;;
      esac
    done < <(awk '
      function trim(s) { sub(/^[ \t]+/, "", s); return s }
      inside && trim($0) ~ /^}/ { inside = 0 }
      inside && /new[ \t]+ConflictHttpException/ {
        if ($0 !~ /\/\/[ \t]*taken-conflict:[ \t]*[^ \t]/ && previous !~ /\/\/[ \t]*taken-conflict:[ \t]*[^ \t]/) {
          printf "bare\t%d\t%s\n", NR, trim($0)
        }
      }
      $0 ~ ENVIRON["catch_of_taken"] { inside = 1; printf "catch\t%d\t\n", NR }
      { previous = $0 }
    ' "$file")
  done < <(grep -rlE --include='*.php' "$catch_of_taken" "$root/api/src")
  ((read_count < floor)) && problems+=("read $read_count catch(es) of a *Taken, AlreadyAMember or *Overlap class, under the floor of $floor: the gate no longer finds them")
fi

if ((${#problems[@]})); then
  printf 'taken-conflicts: FAIL — %d place(s) answer a value already held with a bare 409, said above the form rather than under its field (DomainRule::conflict(<field>, …, <reason>), or // taken-conflict: <why> for an act):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'taken-conflicts: OK — %d catch(es) of a value already held, each refused on its field or saying why it is an act\n' "$read_count"
