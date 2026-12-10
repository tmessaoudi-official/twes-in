#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/editors-addressed.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree of two editor lists, each on the address, and a spec calling listRecord, which is not read.
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q
  mkdir -p "$d/web/src/app/units" "$d/web/src/app/groups"
  printf '  sync = listRecord({\n    kind: "unit",\n  });\n  address = editorOnAddress({\n    named: this.named,\n  });\n' > "$d/web/src/app/units/units-page.ts"
  printf '  sync = listRecord({ kind: "group" });\n  address = editorOnAddress({ named: this.named });\n' > "$d/web/src/app/groups/groups-page.ts"
  printf 'listRecord({ kind: "unit" });\n' > "$d/web/src/app/units/units-page.spec.ts"
  git -C "$d" add -A; echo "$d"
}
echo "editors-addressed gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "editor lists on the address pass, a spec not counted" $? 0 "$out" "ok — 2 editor lists"
sed -i '/editorOnAddress/,$d' "$d/web/src/app/groups/groups-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "an editor list off the address is named" $? 1 "$out" "web/src/app/groups/groups-page.ts opens a row's editor through listRecord"
printf '  // editor-address: a sub-list of a record page, whose address names the record\n' >> "$d/web/src/app/groups/groups-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "an editor list saying why passes" $? 0 "$out" "ok — 2 editor lists"
printf '  // editor-address:\n' > "$d/web/src/app/groups/groups-page.ts"; printf '  sync = listRecord({ kind: "group" });\n' >> "$d/web/src/app/groups/groups-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a marker giving no reason does not excuse" $? 1 "$out" "groups-page.ts opens a row's editor"
d=$(repo)
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "fewer editor lists than the floor red rather than passing over nothing" $? 1 "$out" "2 components calling listRecord found, below the floor of 3"
d=$(repo); printf 'listRecord({ kind: "x" });\n' > "$d/web/src/app/units/unstaged-page.ts"
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a file outside the index is not read" $? 0 "$out" "ok — 2 editor lists"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
