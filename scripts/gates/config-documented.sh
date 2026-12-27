#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# docs/CONFIGURATION.md names, between backticks, every value an installation reads and every command `twes` has: whoever
# runs one finds there all that can be set. (Its tables of settings and parameters are written from the code by
# `make configuration` and held by the API's ConfigurationGuideTest.)
# The values: what scripts/deploy/new-instance.sh writes, infra/onprem/values.defaults, `${NAME}` in the compose files an
# installation and the monitor run, and what twes, its libraries and deploy.sh read (`value NAME`, `ALERT_…`).
# The commands: the ones twes's own usage line lists.
# Usage: config-documented.sh [--root DIR] [--floor N]     (the floor: how many distinct names must be found)
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=50
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "config-documented: unknown argument $1" >&2; exit 2 ;;
  esac
done

guide=$root/docs/CONFIGURATION.md
[[ -f "$guide" ]] || { echo "config-documented: FAIL — docs/CONFIGURATION.md is missing"; exit 1; }
for needed in scripts/deploy/new-instance.sh scripts/deploy/deploy.sh scripts/onprem/twes infra/onprem/values.defaults compose.prod.yaml; do
  [[ -f "$root/$needed" ]] || { echo "config-documented: FAIL — $needed is missing: what it reads cannot be held"; exit 1; }
done

# One `name<TAB>where` a line.
found() { # the pattern, what is kept of a match, then the files
  local pattern=$1 kept=$2 file; shift 2
  for file in "$@"; do
    [[ -f "$file" ]] || continue
    LC_ALL=C grep -oE "$pattern" "$file" | sed -E "s/$kept/\1/" | LC_ALL=C sort -u | sed "s|\$|\t${file#"$root/"}|"
  done
}
names=$(
  found '^#? ?[A-Z][A-Z0-9_]+=' '^#? ?([A-Z0-9_]+)=' "$root/scripts/deploy/new-instance.sh" "$root/infra/onprem/values.defaults"
  found '\$\{[A-Z][A-Z0-9_]+' '..([A-Z0-9_]+)' "$root"/compose.prod.yaml "$root"/compose.deploy.yaml "$root"/compose.backup*.yaml "$root"/compose.onprem*.yaml \
    "$root/infra/monitor/compose.yaml"
  found '\bvalue [A-Z][A-Z0-9_]+' 'value ([A-Z0-9_]+)' "$root/scripts/onprem/twes" "$root"/scripts/onprem/lib/*.sh "$root/scripts/deploy/deploy.sh"
  found '\bALERT_[A-Z_]+' '(ALERT_[A-Z_]+)' "$root/scripts/onprem/twes" "$root"/scripts/onprem/lib/*.sh
)
usage=$(sed -n '/^usage()/,/^}/s/.*Usage: twes \(.*\)" >&2.*/\1/p' "$root/scripts/onprem/twes")
# « policy (auto HH:MM | off) | tick »: what stands in brackets are a command's own words, never another command.
verbs=$(sed -E ':a; s/\([^()]*\)//; ta; s/\[[^]]*\]//g; s/<[^>]*>//g' <<<"$usage" | tr '|' '\n' | awk 'NF { print $1 }')
[[ -n "$verbs" ]] || { echo "config-documented: FAIL — twes's usage line lists no command: it is no longer read"; exit 1; }

missing=()
while IFS=$'\t' read -r name where; do
  [[ -z "$name" ]] || grep -qF -e "\`$name\`" "$guide" || missing+=("$name, which $where holds")
done <<<"$names"
while IFS= read -r verb; do
  grep -qE -e "\`twes $verb[\` ]" "$guide" || missing+=("twes $verb")
done <<<"$verbs"
count=$(cut -f1 <<<"$names" | grep . | LC_ALL=C sort -u | wc -l)
if ((${#missing[@]})) || ((count < floor)); then
  echo "config-documented: FAIL"
  ((${#missing[@]} == 0)) || printf '  docs/CONFIGURATION.md does not name %s\n' "${missing[@]}"
  ((count >= floor)) || echo "  $count value(s) found, below the floor of $floor: the search reads less than it should"
  exit 1
fi
echo "config-documented: OK — $count values and $(wc -l <<<"$verbs") commands named in docs/CONFIGURATION.md"
