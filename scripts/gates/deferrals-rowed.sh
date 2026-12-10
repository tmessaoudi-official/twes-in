#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A deferral no row holds is forgotten: the 2026-11-19 audit found nineteen, written « not scheduled », « until the
# release » or « not yet done » in the spec's status, the rules files and the gates' allow-lists, which no plan row
# carried, so nothing brought them back before the tag. Each such line names the row that holds it: a plan row
# (`S5.72a`, any `| <id> |` of docs/plans/*.plan.md whose state is not done) or a row of the spec's own table (`row 338`). A line that keeps its
# deferral as a design note says `deferral-kept: <why>`. Read: docs/SPEC.md from « ## 8. Status » on (the Decisions
# Log is history and is not read; table rows and struck-through lines neither), .claude/rules/*.md and
# scripts/gates/*.allowed. A floor of files read reds a gate gone blind.
# Usage: deferrals-rowed.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=9
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "deferrals-rowed: unknown argument $1"; exit 2 ;;
  esac
done
spec="$root/docs/SPEC.md"
if [[ ! -f "$spec" ]]; then echo "deferrals-rowed: FAIL — found no docs/SPEC.md"; exit 1; fi
if ! grep -q '^## 8\. Status$' "$spec"; then
  echo "deferrals-rowed: FAIL — docs/SPEC.md has no « ## 8. Status », where the status is read from"; exit 1
fi

shopt -s nullglob
plans=("$root"/docs/plans/*.plan.md)
others=("$root"/.claude/rules/*.md "$root"/scripts/gates/*.allowed)
shopt -u nullglob
read_count=$((1 + ${#others[@]}))
if ((read_count < floor)); then
  echo "deferrals-rowed: FAIL — read $read_count files, below the floor of $floor: are the rules files and allow-lists where they were?"
  exit 1
fi

# The rows that bring a deferral back: every plan's ids not done (the fourth column, its state), and the spec's own
# table's numbers, whose state this gate does not read.
rows=$(
  { ((${#plans[@]})) && awk -F'|' '/^\| S[0-9]/ { id = $2; state = $5; gsub(/ /, "", id); gsub(/ /, "", state)
      if (state != "done") print "plan " id }' "${plans[@]}"
    sed -n 's/^| \([0-9][0-9]*\) |.*/spec \1/p' "$spec"; } | sort -u
)

# Each file's lines to read, as `<path>:<line>:<text>`: the spec from its status on, the others whole.
lines() {
  awk -v name="docs/SPEC.md" '/^## 8\. Status$/ { on = 1 } on && !/^\|/ && !/~~/ { print name ":" NR ":" $0 }' "$spec"
  local f
  for f in "${others[@]}"; do
    awk -v name="${f#"$root/"}" '{ print name ":" FNR ":" $0 }' "$f"
  done
}

found=0
problems=()
while IFS= read -r line; do
  text=${line#*:*:}
  where=${line%%:"$text"}
  lower=${text,,}
  [[ $lower =~ not\ scheduled|until\ the\ release|after\ the\ release|not\ yet\ done|not\ yet\ built|is\ not\ built ]] || continue
  [[ $text == *"deferral-kept:"* ]] && continue
  found=$((found + 1))
  named=()
  while read -r id; do [[ -n $id ]] && named+=("plan $id"); done < <(grep -oE '\bS[0-9]+\.[0-9]+[a-z0-9-]*' <<< "$text" | sed 's/-$//')
  while read -r n; do [[ -n $n ]] && named+=("spec $n"); done < <(grep -oiE '\brows? [0-9]+' <<< "$text" | grep -oE '[0-9]+')
  held=0
  for ref in "${named[@]}"; do
    if grep -qxF -e "$ref" <<< "$rows"; then held=1; break; fi
  done
  ((held)) && continue
  if ((${#named[@]} == 0)); then
    problems+=("$where names no row")
  else
    ref=${named[0]}
    if [[ $ref == plan* ]]; then problems+=("$where names ${ref#plan }, which no open plan row holds")
    else problems+=("$where names row ${ref#spec }, which the spec's table does not hold"); fi
  fi
done < <(lines)

if ((${#problems[@]})); then
  echo "deferrals-rowed: FAIL — ${#problems[@]} deferrals no row holds; name the plan row that brings each back (S5.72a, row 338), or say deferral-kept: <why> on the line:"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
echo "deferrals-rowed: OK — $read_count files read, $found deferrals, each naming its row"
