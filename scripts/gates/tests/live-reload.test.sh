#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/live-reload.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x" "$d/web/src/app/inventory"
  echo "$d"
}
echo "live-reload gate"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], () => this.facade.load(id), this.destroyRef); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a page that reads and calls reloadOn passes" $? 0 "$out" "OK — 1 "
printf '@Component({}) export class APage { init() { void this.facade.loadValuation(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a page that reads through its facade and never reloads is named" $? 1 "$out" "x/a-page.ts"
printf '@Component({}) export class APage { look() { return this.api.find(id, words); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a page that reads through its API and never reloads is named" $? 1 "$out" "x/a-page.ts"
printf '@Component({}) export class APage { readonly record = liveRecord(this.facade.loadOne(id)); }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a page keeping its record live passes" $? 0 "$out" "OK"
printf '@Component({}) export class APanel { init() { void this.homes.load(id, productId); } }\n' > "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a panel inside a page, reading through any member, is asked too" $? 1 "$out" "x/a-panel.ts"
printf '@Component({}) export class APanel { init() { leaveOnceOpen(); void this.companies.load(); } }\n' > "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a screen outside the shell asking again on focus passes" $? 0 "$out" "OK — 2 "
printf 'export class AFacade { async refresh() { this.rows.set(await this.api.list(id)); } }\n' > "$d/web/src/app/x/a-facade.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a facade is not a screen" $? 0 "$out" "OK — 2 "
for verb in onHand stockTotals substitutes; do
  printf '@Component({}) export class ALines { readStock() { return this.inventory.%s(id, products); } }\n' "$verb" > "$d/web/src/app/x/a-lines.ts"; git -C "$d" add -A
  out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a component reading stock through $verb and never reloading is named" $? 1 "$out" "x/a-lines.ts"
done
rm "$d/web/src/app/x/a-lines.ts"; git -C "$d" add -A
printf "@Component({}) export class ASection { init() { this.live.reloadOn(['product', 'stock_movement'], r, d); void this.substitutes.load(id); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a stock reader whose reloadOn names no stock kind is named" $? 1 "$out" "x/a-section.ts reads stock"
printf "@Component({}) export class ASection { init() { this.live.reloadOn(['product', 'stock'], r, d); void this.substitutes.load(id); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a stock reader hearing stock passes" $? 0 "$out" "1 stock readers hear stock"
printf "@Component({}) export class ASection { init() { this.live.reloadOn(\n      withSessionKinds(['stock']), r, d); void this.inventory.onHand(id, p); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a stock reader hearing stock with the session passes" $? 0 "$out" "1 stock readers hear stock"
printf "export class AFacade { async refresh() { this.rows.set(await this.substitutes.load(id)); } }\n" > "$d/web/src/app/x/a-facade.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a facade reading stock is not a screen" $? 0 "$out" "1 stock readers hear stock"
rm "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
d=$(repo); printf '@Component({}) export class LocationLabelsPage { init() { void this.facade.load(id); } }\n' > "$d/web/src/app/inventory/location-labels-page.ts"
printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], r, d); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a page listed with its reason is not asked" $? 0 "$out" "OK — 1 "
d=$(repo); printf "@Component({}) export class APage { readonly r = liveRecord({ kind: 'customer' }); readonly s = listRecord({ kind: 'contact', reload: () => this.facade.loadContacts(id) }); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list kept by listRecord with no reloadOn of its kind is named" $? 1 "$out" "x/a-page.ts keeps its contact list"
printf "@Component({}) export class APage { readonly r = liveRecord({ kind: 'customer' }); readonly s = listRecord({ kind: 'contact', reload: () => this.facade.loadContacts(id) }); init() { this.live.reloadOn(['contact'], r, d); } }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list kept by listRecord that also reloads on its kind passes" $? 0 "$out" "1 lists kept by listRecord"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(WATCHED_KINDS, () => this.facade.load(id), this.destroyRef); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list filtered by the reader's role that does not hear the session is named" $? 1 "$out" "x/a-page.ts reads again on WATCHED_KINDS"
printf '@Component({}) export class APage { init() { this.live.reloadOn(\n      withSessionKinds(WATCHED_KINDS), () => this.facade.load(id), this.destroyRef); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list filtered by the reader's role that hears the session passes" $? 0 "$out" "OK"
d=$(repo); printf "@Component({}) export class APage { init() { this.live.reloadOn(['recurring_invoice'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.customerName }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list showing a customer's name and never hearing customer is named" $? 1 "$out" "x/a-page.ts shows row.customerName"
printf "@Component({}) export class APage { init() { this.live.reloadOn(\n      ['recurring_invoice', 'customer'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.customerName }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a list hearing the kind its column shows passes" $? 0 "$out" "1 columns showing another record"
printf "@Component({}) export class APage { init() { this.live.reloadOn(['price_list'], () => this.facade.load(id), this.destroyRef); } protected groupName(row: R) { return ''; } }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a group's name drawn by a method is a column too" $? 1 "$out" "never names customer_group"
printf "@Component({}) export class APage { init() { this.live.reloadOn(['stock'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.productLabel }, { value: (row) => row.payee }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "every field of the table is read, each named" $? 1 "$out" "row.payee"
d=$(repo); printf '@Component({}) export class APage { init() { void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.spec.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a spec is not a page" $? 1 "$out" "pass over nothing"
d=$(repo); git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a tree with no page reading anything reds rather than passing over nothing" $? 1 "$out" "pass over nothing"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], r, d); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"
printf "export class ATexts { constructor() { const live = inject(LiveChanges);\n    live.on(['text'], () => void this.refresh(), destroyRef); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a listener that never hears the connection come back is named with its line" $? 1 "$out" "x/a-texts.ts:2 listens with LiveChanges.on"
printf "export class ATexts { constructor() { const live = inject(LiveChanges);\n    live.on(['text'], () => void this.refresh(), destroyRef);\n    live.onReconnected(() => void this.refresh(), destroyRef); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a listener hearing the connection come back passes" $? 0 "$out" "1 listeners hear the connection come back"
printf "export class AShell { constructor() {\n    inject(LiveChanges).on(['session'], check, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a listener through inject(LiveChanges) is read too" $? 1 "$out" "x/a-texts.ts:2"
printf "export class AJobs { constructor() {\n    // reconnect-read: read again on its own backoff.\n    inject(LiveChanges).on(['import_job'], heard, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a listener saying why it need not hear the reconnection passes" $? 0 "$out" "1 listeners hear"
printf "export class AJobs { constructor() {\n    // reconnect-read:\n    inject(LiveChanges).on(['import_job'], heard, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "a marker giving no reason does not count" $? 1 "$out" "x/a-texts.ts:3"
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "fewer listeners than the floor is a gate gone blind" $? 1 "$out" "read 1 listeners through LiveChanges.on, below the floor of 2"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
