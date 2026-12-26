#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/coming-gated.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x" "$d/web/src/app/shell/pages"
  echo "$d"
}
# The gate over a small tree, with a floor of its own.
run() { bash "$GATE" --root "$1" --floor 0 2>&1; }
echo "coming-gated gate"
d=$(repo); printf '<span class="twes-soon">{{ "shell.soon" | translate }}</span>\n' > "$d/web/src/app/x/a.html"
printf 'export class A { readonly show = inject(ThemeFacade).showComing; }\n' > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(run "$d"); check "a template drawing the chip whose component reads showComing passes" $? 0 "$out" "OK — 1 "
printf 'export class A { }\n' > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(run "$d"); check "a chip whose component never reads showComing is named" $? 1 "$out" "x/a.html"
d=$(repo); printf '@Component({ template: `<span>{{ "shell.soon" | translate }}</span>` })\nexport class B { }\n' > "$d/web/src/app/x/b.ts"; git -C "$d" add -A
out=$(run "$d"); check "an inline template drawing the chip without showComing is named" $? 1 "$out" "x/b.ts"
d=$(repo); printf '<span>{{ "shell.soon" | translate }}</span>\n' > "$d/web/src/app/shell/pages/coming-page.html"; git -C "$d" add -A
out=$(run "$d"); check "the « En construction » page itself, reached on purpose, is exempt" $? 0 "$out" "OK"
d=$(repo); printf '<span>{{ "shell.soon" | translate }}</span>\n' > "$d/web/src/app/x/a.spec.ts"; git -C "$d" add -A
out=$(run "$d"); check "a spec naming the key is not a site" $? 1 "$out" "no template"
d=$(repo); git -C "$d" add -A
out=$(run "$d"); check "a tree with no chip at all reds rather than passing over nothing" $? 1 "$out" "no template"
d=$(repo); printf '<span>{{ "shell.soon" | translate }}</span>\n' > "$d/web/src/app/x/a.html"
printf 'export class A { readonly show = inject(ThemeFacade).showComing; }\n' > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "fewer sites than the tree holds today are refused" $? 1 "$out" "read 1 « Bientôt » site(s), below the floor of 5"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
