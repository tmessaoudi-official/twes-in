#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/list-stances.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() { local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x" "$d/web/src/app/shared/list"; echo "$d"; }
# The stances a fixture declares, one "key|aspect=reason" per line, read by the gate from --stances.
# Every case but the empty state's own gives `x/a-page#list` its empty-state reason, so each judges what it names.
stances() { printf '%s\n' "$@" ${EMPTY_STANCE-'x/a-page#list|empty=r'} > "$TMPDIR/stances.txt"; echo "$TMPDIR/stances.txt"; }
page() { printf '%s\n' "$2" > "$1/web/src/app/x/a-page.html"; printf '%s\n' "$3" > "$1/web/src/app/x/a-page.ts"; git -C "$1" add -A; }
run() { bash "$GATE" --root "$1" --stances "$2" --empty-floor "${FLOOR:-0}" 2>&1; }
ALL_BUT_ROWS=('x/a-page#list|selection=r' 'x/a-page#list|bulk=r' 'x/a-page|import=r' 'x/a-page|export=r')
NONE=("${ALL_BUT_ROWS[@]}" 'x/a-page#list|row-actions=r')
echo "list-stances gate"

d=$(repo); page "$d" '<app-data-list [descriptor]="list()" [rows]="rows()" />' \
  'export class APage { protected readonly list = computed(() => ({ id: "a", actions: [OPEN] })); }'
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "a list offering row actions, with a reason for each of the rest, passes" $? 0 "$out" "OK — 1 lists on 1 pages"

out=$(run "$d" "$(stances 'x/a-page#list|selection=r' 'x/a-page|import=r' 'x/a-page|export=r')"); check "an aspect neither offered nor given a reason is named" $? 1 "$out" "x/a-page#list|bulk"

out=$(run "$d" "$(stances "${NONE[@]}")"); check "a reason left for an aspect the list offers is named" $? 1 "$out" "x/a-page#list|row-actions is listed with a reason but offered"

out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}" 'x/b-page#list|bulk=r')"); check "a reason naming no list is named" $? 1 "$out" "x/b-page#list|bulk names no list"

out=$(run "$d" "$(stances 'x/a-page#list|selection=r' 'x/a-page#list|bulk=' 'x/a-page|import=r' 'x/a-page|export=r')"); check "an empty reason is no reason" $? 1 "$out" "x/a-page#list|bulk has an empty reason"

# A reason that waits for something names the row that builds it, and that row is still open: the matrix was ruled and 93
# lines went on saying it was not.
out=$(run "$d" "$(stances 'x/a-page#list|selection=not-ruled' 'x/a-page#list|bulk=r' 'x/a-page|import=r' 'x/a-page|export=r')"); check "« not ruled yet » is a reason no more: the matrix is ruled" $? 1 "$out" "x/a-page#list|selection gives « not-ruled », which names no reason"
mkdir -p "$d/docs/plans"
printf '| # | Step | Size | State | Evidence | Files |\n|---|---|---|---|---|---|\n| S5.27d | Lists, `a \\| b` told apart | L | todo | - | web/** |\n| S5.27c | Deletes | S | done | abc | web/** |\n' > "$d/docs/plans/stable-release.plan.md"
printf '| 66 | Places from a file | M | dropped | - | web/** |\n' > "$d/docs/plans/first-client.plan.md"
printf '## 8. Status\n| 334 | Taxes imported by code | M | doing | - | api/** |\n' > "$d/docs/SPEC.md"
out=$(run "$d" "$(stances 'x/a-page#list|selection=not built: plan row S5.27d' 'x/a-page#list|bulk=not built: row 334' 'x/a-page|import=r' 'x/a-page|export=r')"); check "a reason naming an open row passes, a plan's or the spec's" $? 0 "$out" "OK"
out=$(run "$d" "$(stances 'x/a-page#list|selection=not built: plan row S5.27c' 'x/a-page#list|bulk=r' 'x/a-page|import=r' 'x/a-page|export=r')"); check "one naming a row since done is named" $? 1 "$out" "x/a-page#list|selection waits on row S5.27c, which is not open"
out=$(run "$d" "$(stances 'x/a-page#list|selection=r' 'x/a-page#list|bulk=r' 'x/a-page|import=not built: first-client plan row 66' 'x/a-page|export=r')"); check "one naming another plan's dropped row is named" $? 1 "$out" "x/a-page|import waits on row 66, which is not open"
out=$(run "$d" "$(stances 'x/a-page#list|selection=r' 'x/a-page#list|bulk=r' 'x/a-page|import=r' 'x/a-page|export=not built: row 335')"); check "one naming a row nothing holds is named" $? 1 "$out" "x/a-page|export waits on row 335, which is not open"

d=$(repo); page "$d" '<app-data-list [descriptor]="list" [rows]="rows()" />' \
  'export class APage { protected readonly list = ELSEWHERE; }'
out=$(run "$d" "$(stances "${NONE[@]}")"); check "a descriptor that cannot be read reds rather than judging nothing" $? 1 "$out" "x/a-page#list: its descriptor could not be read"

d=$(repo); printf '%s\n' 'export const A_LIST: ListDescriptor<Row> = { id: "a", selection: { countKey: "k" } };' > "$d/web/src/app/x/a-forms.ts"
page "$d" '<app-data-list [descriptor]="list" [(selected)]="selected">
  <ng-template appDataListSelection><button type="button">Go</button></ng-template>
</app-data-list>' "import { A_LIST } from './a-forms';
export class APage { protected readonly list = A_LIST; }"
out=$(run "$d" "$(stances 'x/a-page#list|row-actions=r' 'x/a-page|import=r' 'x/a-page|export=r')"); check "selection and bulk reached through an imported descriptor are offered" $? 0 "$out" "OK"
out=$(run "$d" "$(stances 'x/a-page#list|row-actions=r' 'x/a-page|import=r' 'x/a-page|export=r' 'x/a-page#list|bulk=r')"); check "a bulk template's button is not a row action, and bulk is offered" $? 1 "$out" "x/a-page#list|bulk is listed with a reason but offered"

d=$(repo); printf '%s\n' 'export const A_LIST: ListDescriptor<Row> = { id: "a", selection: { countKey: "k" } };' > "$d/web/src/app/x/a-forms.ts"
page "$d" '<app-data-list [descriptor]="list" />' "import { A_LIST } from './a-forms';
export class APage { protected readonly list = A_LIST; }"
out=$(run "$d" "$(stances "${NONE[@]}")"); check "a selection the descriptor alone declares is offered" $? 1 "$out" "x/a-page#list|selection is listed with a reason but offered"

d=$(repo); printf '%s\n' 'export function aList(fields: string[]): ListDescriptor<Row> {
  return { id: "a", columns: fields.map((f) => ({ id: f })) };
}
export const B_LIST: ListDescriptor<Row> = { id: "b", selection: { countKey: "k" }, actions: [OPEN] };' > "$d/web/src/app/x/a-forms.ts"
page "$d" '<app-data-list [descriptor]="list()" />' "import { aList, B_LIST } from './a-forms';
export class APage { protected readonly list = computed(() => aList(this.fields())); other = B_LIST; }"
out=$(run "$d" "$(stances "${NONE[@]}")"); check "the descriptor after a function in its file is not read as the function's" $? 0 "$out" "OK"

d=$(repo); page "$d" '@if (view(); as current) { <app-data-list [descriptor]="current.list" /> }' \
  "import { subjectView } from './a-subjects';
export class APage { protected readonly view = computed(() => subjectView(this.kind())); }"
printf '%s\n' 'const VIEWS = { a: { list: { id: "a", actions: [OPEN] } } };
export function subjectView(kind: string) {
  return VIEWS[kind];
}' > "$d/web/src/app/x/a-subjects.ts"; git -C "$d" add -A
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "a list named through an @if alias is read from what the alias holds" $? 0 "$out" "OK"

d=$(repo); page "$d" '<app-data-list [descriptor]="list">
  <ng-template appDataListCell="actions" let-row><button type="button">Lock</button></ng-template>
</app-data-list>' 'export class APage { protected readonly list = { id: "a", columns: [] }; }'
out=$(run "$d" "$(stances "${NONE[@]}")"); check "a button in a cell reds, and is no row action" $? 1 "$out" "x/a-page#list: a cell draws a button"
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "so row actions stay not offered beside it" $? 1 "$out" "x/a-page#list|row-actions is neither offered"

d=$(repo); page "$d" '<app-data-list [descriptor]="list">
  <ng-template appDataListCell="state" let-row><span (click)="act(row)">Lock</span></ng-template>
</app-data-list>' 'export class APage { protected readonly list = { id: "a", actions: [OPEN] }; }'
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "a click handler in a cell reds even beside declared actions" $? 1 "$out" "a cell draws a button"

d=$(repo); page "$d" '<app-data-list [descriptor]="list" />' \
  'export class APage { protected readonly list = { id: "a", actions: onRows(A_ACTIONS) }; }'
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "actions bound from a record declaration through onRows are offered" $? 0 "$out" "OK"

d=$(repo); page "$d" '<a routerLink="/imports/a">Import</a><app-list-export [address]="a()" />
<app-data-list [descriptor]="list" />' 'export class APage { protected readonly list = { id: "a" }; }'
out=$(run "$d" "$(stances "${NONE[@]}")"); check "an import link and an export button are offered by the page" $? 1 "$out" "x/a-page|import is listed with a reason but offered"
out=$(run "$d" "$(stances 'x/a-page#list|selection=r' 'x/a-page#list|bulk=r' 'x/a-page#list|row-actions=r')"); check "with no reason for them" $? 0 "$out" "OK"

d=$(repo); page "$d" '<p>no list</p>' 'export class APage {}'
out=$(run "$d" "$(stances)"); check "a tree with no list reds rather than passing over nothing" $? 1 "$out" "pass over nothing"

d=$(repo); page "$d" '<app-data-list [descriptor]="list" />' 'export class APage { protected readonly list = { id: "a" }; }'
printf '%s\n' '<app-data-list [descriptor]="rows" />' > "$d/web/src/app/x/b-dialog.html"
printf '%s\n' 'export class BDialog { protected readonly rows = { id: "b" }; }' > "$d/web/src/app/x/b-dialog.ts"; git -C "$d" add -A
out=$(run "$d" "$(stances "${NONE[@]}")"); check "a list drawn outside a page is judged too" $? 1 "$out" "x/b-dialog#rows|selection"
d=$(repo); page "$d" '<app-data-list [descriptor]="list" />' 'export class APage { protected readonly list = { id: "a", actions: [OPEN] }; }'
out=$(EMPTY_STANCE='' run "$d" "$(EMPTY_STANCE='' stances "${ALL_BUT_ROWS[@]}")"); check "a list with no empty state and no reason for it is named" $? 1 "$out" "x/a-page#list|empty is neither offered"

d=$(repo); page "$d" '<app-data-list [descriptor]="list" [empty]="emptyState()" />' 'export class APage { protected readonly list = { id: "a", actions: [OPEN] }; protected readonly emptyState = computed(() => ({ icon: "add", title: "a.none", action: { id: "create", label: "a.add" } })); }'
out=$(FLOOR=1 run "$d" "$(EMPTY_STANCE='' stances "${ALL_BUT_ROWS[@]}")"); check "a list given an empty state passes, at the floor" $? 0 "$out" "1 with an empty state"
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "a reason left for an empty state the list draws is named" $? 1 "$out" "x/a-page#list|empty is listed with a reason but offered"
out=$(FLOOR=2 run "$d" "$(EMPTY_STANCE='' stances "${ALL_BUT_ROWS[@]}")"); check "fewer empty states than the floor red, so losing one is seen" $? 1 "$out" "below the floor of 2"

# An empty state offers the list's first action too, or says why it has none: a new company sees only empty lists.
d=$(repo); page "$d" '<app-data-list [descriptor]="list" [empty]="emptyState" />' 'export class APage { protected readonly list = { id: "a", actions: [OPEN] }; protected readonly emptyState: EmptyState = { icon: "add", title: "a.none" }; }'
out=$(FLOOR=1 run "$d" "$(EMPTY_STANCE='' stances "${ALL_BUT_ROWS[@]}")"); check "an empty state offering no action and giving no reason is named" $? 1 "$out" "x/a-page#list|empty-action is neither offered"
out=$(FLOOR=1 run "$d" "$(EMPTY_STANCE='' stances "${ALL_BUT_ROWS[@]}" 'x/a-page#list|empty-action=a journal: nothing is made here')"); check "an empty state with its reason for no action passes" $? 0 "$out" "1 with an empty state"
d=$(repo); page "$d" '<app-data-list [descriptor]="list" emptyKey="a.none" />' 'export class APage { protected readonly list = { id: "a", actions: [OPEN] }; }'
out=$(run "$d" "$(stances "${ALL_BUT_ROWS[@]}")"); check "the retired emptyKey reds wherever it is written" $? 1 "$out" "emptyKey"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
