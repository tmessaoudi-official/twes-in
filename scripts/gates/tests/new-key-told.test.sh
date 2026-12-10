#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/new-key-told.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
kinds=(a b c d e f g h)
# A tree of eight lists, each a creation in its menu and a button leading to it, as prettier lays them out.
repo() {
  local d k; d=$(mktemp -d); git -C "$d" init -q
  for k in "${kinds[@]}"; do
    mkdir -p "$d/web/src/app/$k"
    printf "export const NAV = [\n  {\n    route: '/%s/new',\n    group: 'create',\n  },\n];\n" "$k" > "$d/web/src/app/$k/$k-nav.ts"
    printf '<a\n  mat-flat-button\n  routerLink="/%s/new"\n  data-testid="%s-add"\n  [attr.aria-keyshortcuts]="newKey()"\n>\n  {{ "%s.add" | translate }}\n  <kbd class="twes-button-key" aria-hidden="true">{{ keyName(newKey()) }}</kbd>\n</a>\n' "$k" "$k" "$k" > "$d/web/src/app/$k/$k-page.html"
  done
  git -C "$d" add -A; echo "$d"
}
echo "new-key-told gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" 2>&1); check "eight creations, each button naming the key, pass" $? 0 "$out" "OK — 8 creations N opens, 8 buttons"
printf '<a mat-flat-button routerLink="/c/new" data-testid="c-add">\n  {{ "c.add" | translate }}\n</a>\n' > "$d/web/src/app/c/c-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a button leading to a creation N opens without naming the key is named" $? 1 "$out" "c/c-page.html leads to /c/new"
d=$(repo); printf '<a\n  mat-flat-button\n  routerLink="/d/new"\n  [attr.aria-keyshortcuts]="newKey()"\n>\n  {{ "d.add" | translate }}\n</a>\n' > "$d/web/src/app/d/d-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a key told to a screen reader but not drawn on the button is named" $? 1 "$out" "d/d-page.html leads to /d/new"
d=$(repo); printf '<a mat-stroked-button routerLink="/e/new">x</a>\n<a mat-flat-button routerLink="/e" [attr.aria-keyshortcuts]="newKey()">{{ keyName(newKey()) }}</a>\n' > "$d/web/src/app/e/e-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "the hint on another button beside it does not count for the one leading to the creation" $? 1 "$out" "e/e-page.html leads to /e/new"
d=$(repo); git -C "$d" rm -q --cached "web/src/app/f/f-page.html"
out=$(bash "$GATE" --root "$d" 2>&1); check "a creation N opens that no button leads to is named" $? 1 "$out" "N opens /f/new, but no button"
d=$(repo); git -C "$d" rm -q --cached "web/src/app/h/h-nav.ts"
out=$(bash "$GATE" --root "$d" 2>&1); check "seven creations, under the floor, red rather than passing over too little" $? 1 "$out" "7 creation routes found"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
