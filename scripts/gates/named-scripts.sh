#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every script or configuration a comment or a guide names by its path (scripts/…, infra/…) is in the tree: a gate
# renamed or merged into another left comments naming the former one, which whoever adds what it holds then looks for.
# Read: every tracked file under api/, web/, scripts/, infra/, .claude/, .github/ and at the root, and the guides of
# docs/. Not read: the tests, whose fixtures make files of their own, and the dated documents (docs/SPEC.md, plans,
# research, history), which name what stood when they were written.
# Usage: named-scripts.sh [--root DIR] [--floor N]     (the floor: how many distinct paths must be found named)
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=250
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "named-scripts: unknown argument $1" >&2; exit 2 ;;
  esac
done

tracked=$(git -C "$root" ls-files) || { echo "named-scripts: FAIL — the tree's files could not be listed"; exit 1; }
# `file:line:path`, the path without the character before it: one that continues a longer path (api/scripts/…) is another's.
named=$(git -C "$root" --no-pager grep --no-color -noIE '(^|[^A-Za-z0-9_./*{}$-]|\./|\$root/|\$HERE/)(scripts|infra)/[A-Za-z0-9_./-]+\.(sh|php|py|ps1|sql|yaml|tsv|list|caddy)' -- \
  ':(exclude)docs/SPEC.md' ':(exclude)docs/plans' ':(exclude)docs/research' ':(exclude)docs/history' ':(exclude)THIRD-PARTY-NOTICES.md' \
  ':(exclude,glob)**/tests/**' ':(exclude,glob)**/*.test.*' ':(exclude,glob)**/*.spec.*' \
  | sed -E 's/^([^:]*:[0-9]+:)[^A-Za-z]*(root\/|HERE\/)?/\1/')
missing=$(LC_ALL=C awk -F: 'NR == FNR { held[$0] = 1; next } !($3 in held) { print "  " $1 ":" $2 " names " $3 ", which is not in the tree" }' \
  <(printf '%s\n' "$tracked") <(printf '%s\n' "$named"))
count=$(cut -d: -f3 <<<"$named" | grep . | LC_ALL=C sort -u | wc -l)
if [[ -n "$missing" ]] || ((count < floor)); then
  echo "named-scripts: FAIL"
  [[ -z "$missing" ]] || printf '%s\n' "$missing"
  ((count >= floor)) || echo "  $count path(s) found named, below the floor of $floor: the search reads less than it should"
  exit 1
fi
echo "named-scripts: OK — $count scripts and configurations named, each in the tree"
