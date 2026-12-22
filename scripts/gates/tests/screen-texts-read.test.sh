#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/screen-texts-read.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
run() { git -C "$d" add -A; out=$(bash "$GATE" --root "$d" --floor "${1:-1}" 2>&1); code=$?; }
texts() { printf '%s\n' "$1" > "$d/web/public/i18n/fr.json"; }
d=$(mktemp -d) || exit 1
git -C "$d" init -q
mkdir -p "$d/web/public/i18n/shop" "$d/web/src/app/shop" "$d/api/src" "$d/scripts/gates"
echo "screen-texts-read gate"

printf "<h1>{{ 'shop.title' | translate }}</h1>\n" > "$d/web/src/app/shop/page.html"
texts '{"shop": {"title": "Boutique"}}'
run; check "a text a template names passes" $code 0 "$out" "OK — 1 "
texts '{"shop": {"title": "Boutique", "save": "Enregistrer"}}'
run; check "a text nothing names is refused by its file and key" $code 1 "$out" "web/public/i18n/fr.json: shop.save"
printf "it('x', () => { expect(said).toBe('shop.save'); });\n" > "$d/web/src/app/shop/page.spec.ts"
run; check "a spec naming it does not count" $code 1 "$out" "shop.save"
rm "$d/web/src/app/shop/page.spec.ts"

texts '{"shop": {"title": "Boutique"}}'
printf '{"shop": {"part": "Partie"}}\n' > "$d/web/public/i18n/shop/fr.json"
run; check "a page's own part is read too" $code 1 "$out" "web/public/i18n/shop/fr.json: shop.part"
rm "$d/web/public/i18n/shop/fr.json"

texts '{"shop": {"title": "Boutique", "states": {"open": "Ouverte", "lost": "Perdue"}}}'
printf "export const key = (s: 'open' | 'shut') => 'shop.states.' + s;\n" > "$d/web/src/app/shop/states.ts"
run; check "under a key joined at run time, a member the code never names is refused" $code 1 "$out" "shop.states.lost"
check "and the one it names is not" $code 1 "$(grep -c 'states.open' <<<"$out")" "0"
texts '{"shop": {"title": "Boutique", "states": {"open": "Ouverte"}}}'
run; check "a key joined after its prefix passes" $code 0 "$out" "OK — 2 "

texts '{"shop": {"title": "Boutique", "kinds": {"stock_low": "Stock bas"}, "ask_open": "Ouvrir ?", "cost_set": "Fixé"}}'
printf 'export const KINDS = ["stock.low"]; const k = `shop.kinds.${kind}`; const a = `shop.ask_${s}`; const c = `shop.cost${set ? "_set" : ""}`;\n' > "$d/web/src/app/shop/kinds.ts"
run; check "a dotted code read with « _ », a key joined inside a word and one with its end added pass" $code 0 "$out" "OK — 4 "

texts '{"shop": {"title": "Boutique", "colour": "Couleur", "colour_hint": "Celle du titre"}}'
rm "$d/web/src/app/shop/kinds.ts"
printf "<?php new Definition('shop.colour');\n" > "$d/api/src/Colour.php"
printf 'export const hint = (label: string) => `${label}_hint`;\n' > "$d/web/src/app/shop/hint.ts"
run; check "a text the API names passes, and the hint the form adds to it" $code 0 "$out" "OK — 3 "

texts '{"shop": {"title": "Boutique", "decided_yes": "Accepté"}}'
printf '# why\nshop.decided_yes the kind and its answer joined\n' > "$d/scripts/gates/screen-texts-read.allowed"
run; check "a listed key passes" $code 0 "$out" "OK"
texts '{"shop": {"title": "Boutique"}}'
run; check "a listed key no text holds is refused" $code 1 "$out" "shop.decided_yes"
rm "$d/scripts/gates/screen-texts-read.allowed"
run 2; check "fewer texts than the floor reds" $code 1 "$out" "floor"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
