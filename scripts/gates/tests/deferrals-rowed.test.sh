#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/deferrals-rowed.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: a spec whose status names its rows, a plan holding them, a rules file and an allow-list.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/docs/plans" "$d/.claude/rules" "$d/scripts/gates"
  cat > "$d/docs/SPEC.md" <<'EOF'
## 7. Decisions Log
- [2026-10-01 10:00] AGREED: this waits until the release, and the log is history, never read.
## 8. Status
| 12 | A row of the spec's own table, not scheduled yet. | todo |
### Known issues
- A screen nobody built, not scheduled: row S1.2 holds it.
- ~~Struck through, not scheduled.~~ Closed.
- A plain fact with no deferral in it.
EOF
  printf '| # | Step | Size | State |\n|---|---|---|---|\n| S1.2 | the screen | S | todo |\n| S1.3 | another | M | doing |\n| S1.4 | closed | S | done |\n' > "$d/docs/plans/stable-release.plan.md"
  printf 'Reads held until the release (S1.3).\n' > "$d/.claude/rules/api.md"
  printf 'web/src/app/things 30 to be split (S1.3), not yet done\n' > "$d/scripts/gates/folder-cap.allowed"
  echo "$d"
}
run() { bash "$GATE" --root "$1" --floor "${2:-1}" 2>&1; }
echo "deferrals-rowed gate"

d=$(tree); out=$(run "$d"); check "every deferral naming its row passes" $? 0 "$out" "OK — 3 files read, 3 deferrals, each naming its row"

d=$(tree); printf -- '- Switching company from that page is not built.\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a deferral naming no row is refused with its file and line" $? 1 "$out" "docs/SPEC.md:9 names no row"

d=$(tree); printf -- '- Left until the release, see S9.9.\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a deferral naming a row no plan holds is refused, naming it" $? 1 "$out" "names S9.9, which no open plan row holds"

d=$(tree); printf -- '- Left until the release, see S1.4.\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a deferral naming a row already done is refused" $? 1 "$out" "names S1.4, which no open plan row holds"

d=$(tree); printf -- '- Kept after the release (row 12).\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a row of the spec's own table is a row" $? 0 "$out" "4 deferrals"

d=$(tree); printf -- '- Kept after the release (row 13).\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a spec row that does not exist is refused" $? 1 "$out" "names row 13, which the spec's table does not hold"

d=$(tree); printf -- '- Not yet built, and never will be. <!-- deferral-kept: a design note, nothing to build -->\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "a line saying why it keeps its deferral passes" $? 0 "$out" "3 deferrals"

d=$(tree); printf 'Read until the release.\n' >> "$d/.claude/rules/api.md"
out=$(run "$d"); check "a rules file is read" $? 1 "$out" ".claude/rules/api.md:2"

d=$(tree); printf 'web/src/app/others 40 to be split, not yet done\n' >> "$d/scripts/gates/folder-cap.allowed"
out=$(run "$d"); check "an allow-list is read" $? 1 "$out" "scripts/gates/folder-cap.allowed:2"

d=$(tree); printf -- '- Not Scheduled at all.\n' >> "$d/docs/SPEC.md"
out=$(run "$d"); check "the words are read in any case" $? 1 "$out" "docs/SPEC.md:9"

d=$(tree); out=$(run "$d" 4); check "fewer files than the floor is a gate gone blind" $? 1 "$out" "below the floor of 4"

d=$(tree); rm "$d/docs/SPEC.md"; out=$(run "$d"); check "no spec is refused" $? 1 "$out" "found no docs/SPEC.md"

d=$(tree); sed -i 's/^## 8\. Status$/## 8. State/' "$d/docs/SPEC.md"; out=$(run "$d"); check "a spec with no status section is refused" $? 1 "$out" "no « ## 8. Status »"

echo "deferrals-rowed: $pass passed, $fail failed"
((fail == 0))
