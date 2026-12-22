#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every action a workflow uses is pinned by a full commit SHA, its release named beside it (`@<40 hex> # v7.0.1`), as
# GitHub's security hardening guide recommends: a tag can be moved to other code, a commit cannot (docs/UPDATE.md).
# Every use of an action names the same commit and release: a bump made in one workflow and forgotten in another leaves
# the old code running there, and each pin still reads well on its own. The actions of one repository (actions/cache/save
# and actions/cache/restore) are one release. A local action (`./…`) carries no version and is let through.
# Usage: action-pins.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
problems=()
problem() { problems+=("$1"); }

checked=0
declare -A pins=() where=()  # an action's repository: how many pins it has; « repository pin »: the places using it
pinned='^([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)(/[A-Za-z0-9_./-]+)?@([0-9a-f]{40})[[:space:]]+#[[:space:]]+(v[0-9][^[:space:]]*)$'
for path in "$root"/.github/workflows/*.y{,a}ml "$root"/.github/actions/*/action.y{,a}ml; do
  [[ -f "$path" ]] || continue
  file=${path#"$root/"}
  while IFS=: read -r n line; do
    use=${line#*uses:}; use=${use#"${use%%[![:space:]]*}"}
    [[ "$use" == ./* ]] && continue
    checked=$((checked + 1))
    if [[ ! "$use" =~ $pinned ]]; then
      problem "$file:$n uses $use: pin it by the release's full commit SHA, the tag as a comment (@<sha> # vX.Y.Z)"; continue
    fi
    action=${BASH_REMATCH[1],,} pin="${BASH_REMATCH[4]} in $file:$n (${BASH_REMATCH[3]:0:12})" key="${BASH_REMATCH[1],,} ${BASH_REMATCH[3]} ${BASH_REMATCH[4]}"
    [[ -n "${where[$key]:-}" ]] || pins[$action]=$((${pins[$action]:-0} + 1))
    where[$key]+="${where[$key]:+, }$pin"
  done < <(grep -nE '^\s*(-\s+)?uses:' "$path")
done
for action in "${!pins[@]}"; do
  ((pins[$action] == 1)) && continue
  uses=''
  for key in "${!where[@]}"; do [[ "$key" == "$action "* ]] && uses+="${uses:+; }${where[$key]}"; done
  problem "$action is pinned at ${pins[$action]} commits or releases, one for every use of it: $uses"
done
((checked)) || problem "found no action used under .github: the gate reads nothing"

if ((${#problems[@]})); then
  printf 'action-pins: FAIL — %d problem(s):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'action-pins: OK — %d uses of %d actions, each action pinned at one commit SHA with its release named\n' "$checked" "${#pins[@]}"
