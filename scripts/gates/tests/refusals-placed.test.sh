#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/refusals-placed.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# Thirty editors, each drawing a descriptor form in its template and placing its refusals, as the tree's do.
repo() {
  local d i; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/shared/form"
  printf '<form><ng-content /></form>\n' > "$d/web/src/app/shared/form/descriptor-form.html"
  printf 'export class DescriptorForm { showRefused() {} }\n' > "$d/web/src/app/shared/form/descriptor-form.ts"
  for i in $(seq 1 30); do
    mkdir -p "$d/web/src/app/f$i"
    printf '<app-descriptor-form\n  [descriptor]="descriptor()"\n  [form]="form"\n/>\n' > "$d/web/src/app/f$i/p$i-page.html"
    printf 'export class P%s {\n  save() {\n    this.editor()?.showRefused(this.facade.refusals());\n  }\n}\n' "$i" > "$d/web/src/app/f$i/p$i-page.ts"
  done
  git -C "$d" add -A; echo "$d"
}
echo "refusals-placed gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" 2>&1); check "thirty editors, each placing its refusals under its fields, pass" $? 0 "$out" "OK — 30 descriptor forms"
printf 'export class P3 {\n  save() {\n    this.facade.error();\n  }\n}\n' > "$d/web/src/app/f3/p3-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "an editor saying its refusals above the form only is named" $? 1 "$out" "f3/p3-page.html draws a descriptor form"
d=$(repo); printf '@Component({ template: `<app-descriptor-form [form]="group" />` })\nexport class Dialog { }\n' > "$d/web/src/app/f1/dialog.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "an inline template drawing the form without placing its refusals is named" $? 1 "$out" "f1/dialog.ts draws"
printf '@Component({ template: `<app-descriptor-form [form]="group" />` })\n// refusals-placed: the dialog closes before its request\nexport class Dialog { }\n' > "$d/web/src/app/f1/dialog.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a form saying why its refusal cannot come back to it passes" $? 0 "$out" "OK — 31 descriptor forms"
printf '@Component({ template: `<app-descriptor-form [form]="group" />` })\n// refusals-placed:\nexport class Dialog { }\n' > "$d/web/src/app/f1/dialog.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a mark giving no reason is no reason" $? 1 "$out" "f1/dialog.ts draws"
d=$(repo); printf 'it("draws", () => { render(`<app-descriptor-form />`); });\n' > "$d/web/src/app/f1/p1-page.spec.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a spec drawing the form is not an editor" $? 0 "$out" "OK — 30 descriptor forms"
d=$(repo); git -C "$d" rm -q --cached "web/src/app/f30/p30-page.html"
out=$(bash "$GATE" --root "$d" 2>&1); check "twenty-nine forms, under the floor, red rather than passing over too little" $? 1 "$out" "29 descriptor forms found"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
