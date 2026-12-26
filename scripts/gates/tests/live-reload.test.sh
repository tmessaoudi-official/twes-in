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
# The screens a case exempts, one `path=reason` a line; the tree's own list names files no fixture holds.
EXEMPT="$TMPDIR/exempt"; : > "$EXEMPT"
run() { bash "$GATE" --root "$1" --floor "${2:-0}" --exempt "$EXEMPT" 2>&1; }
echo "live-reload gate"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], () => this.facade.load(id), this.destroyRef); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a page that reads and calls reloadOn passes" $? 0 "$out" "OK — 1 "
printf '@Component({}) export class APage { init() { void this.facade.loadValuation(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a page that reads through its facade and never reloads is named" $? 1 "$out" "x/a-page.ts"
printf '@Component({}) export class APage { look() { return this.api.find(id, words); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a page that reads through its API and never reloads is named" $? 1 "$out" "x/a-page.ts"
printf '@Component({}) export class ASheet { open() { return this.facade.peek(id, open); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a sheet that peeks at a record beside its list and never reloads is named" $? 1 "$out" "x/a-page.ts"
printf '@Component({}) export class APage { readonly record = liveRecord(this.facade.loadOne(id)); }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a page keeping its record live passes" $? 0 "$out" "OK"
printf '@Component({}) export class APanel { init() { void this.homes.load(id, productId); } }\n' > "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(run "$d"); check "a panel inside a page, reading through any member, is asked too" $? 1 "$out" "x/a-panel.ts"
printf '@Component({}) export class APanel { init() { leaveOnceOpen(); void this.companies.load(); } }\n' > "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(run "$d"); check "a screen outside the shell asking again on focus passes" $? 0 "$out" "OK — 2 "
printf 'export class AFacade { async refresh() { this.rows.set(await this.api.list(id)); } }\n' > "$d/web/src/app/x/a-facade.ts"; git -C "$d" add -A
out=$(run "$d"); check "a facade is not a screen" $? 0 "$out" "OK — 2 "
for verb in onHand stockTotals substitutes; do
  printf '@Component({}) export class ALines { readStock() { return this.inventory.%s(id, products); } }\n' "$verb" > "$d/web/src/app/x/a-lines.ts"; git -C "$d" add -A
  out=$(run "$d"); check "a component reading stock through $verb and never reloading is named" $? 1 "$out" "x/a-lines.ts"
done
rm "$d/web/src/app/x/a-lines.ts"; git -C "$d" add -A
printf "@Component({}) export class ASection { init() { this.live.reloadOn(['product', 'stock_movement'], r, d); void this.substitutes.load(id); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(run "$d"); check "a stock reader whose reloadOn names no stock kind is named" $? 1 "$out" "x/a-section.ts reads stock"
printf "@Component({}) export class ASection { init() { this.live.reloadOn(['product', 'stock'], r, d); void this.substitutes.load(id); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(run "$d"); check "a stock reader hearing stock passes" $? 0 "$out" "1 stock readers hear stock"
printf "@Component({}) export class ASection { init() { this.live.reloadOn(\n      withSessionKinds(['stock']), r, d); void this.inventory.onHand(id, p); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(run "$d"); check "a stock reader hearing stock with the session passes" $? 0 "$out" "1 stock readers hear stock"
printf "export class AFacade { async refresh() { this.rows.set(await this.substitutes.load(id)); } }\n" > "$d/web/src/app/x/a-facade.ts"; git -C "$d" add -A
out=$(run "$d"); check "a facade reading stock is not a screen" $? 0 "$out" "1 stock readers hear stock"
for verb in countContexts loadContents loadValuation; do
  printf "@Component({}) export class ASection { init() { this.live.reloadOn(['product'], r, d); void this.facade.%s(id); } }\n" "$verb" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
  out=$(run "$d"); check "$verb is a read of stock too" $? 1 "$out" "x/a-section.ts reads stock"
done
printf "@Component({}) export class ASection { init() { this.live.reloadOn(['setting'], r, d); void this.facade.loadStockContext(id); } }\n" > "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
out=$(run "$d"); check "the places and lots a stock screen offers are no stock read" $? 0 "$out" "0 stock readers hear stock"
rm "$d/web/src/app/x/a-section.ts"; git -C "$d" add -A
d=$(repo); printf '@Component({}) export class LocationLabelsPage { init() { void this.facade.load(id); } }\n' > "$d/web/src/app/inventory/location-labels-page.ts"
printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], r, d); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
echo 'web/src/app/inventory/location-labels-page.ts=a sheet read once for the printer' > "$EXEMPT"
out=$(run "$d"); check "a page listed with its reason is not asked" $? 0 "$out" "OK — 1 "
# An exemption holds only while it is needed: a screen that hears changes since keeps nobody watching those calls.
echo 'web/src/app/x/a-page.ts=it stays put while someone types' >> "$EXEMPT"
out=$(run "$d"); check "an exempt page that reads again on changes is named: its line has to go" $? 1 "$out" "x/a-page.ts is exempt and already reads again on a change"
echo 'web/src/app/x/gone-page.ts=read once' > "$EXEMPT"
out=$(run "$d"); check "an exempt page that is gone is named" $? 1 "$out" "x/gone-page.ts is exempt and is no component of the tree"
printf '@Component({}) export class BPage {}\n' > "$d/web/src/app/x/b-page.ts"; git -C "$d" add -A
echo 'web/src/app/x/b-page.ts=read once' > "$EXEMPT"
out=$(run "$d"); check "an exempt page reading nothing is named" $? 1 "$out" "x/b-page.ts is exempt and reads nothing"
echo 'web/src/app/inventory/location-labels-page.ts=' > "$EXEMPT"
out=$(run "$d"); check "an exemption giving no reason is refused" $? 1 "$out" "location-labels-page.ts is exempt with no reason"
: > "$EXEMPT"
d=$(repo); printf "@Component({}) export class APage { readonly r = liveRecord({ kind: 'customer' }); readonly s = listRecord({ kind: 'contact', reload: () => this.facade.loadContacts(id) }); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list kept by listRecord with no reloadOn of its kind is named" $? 1 "$out" "x/a-page.ts keeps its contact list"
printf "@Component({}) export class APage { readonly r = liveRecord({ kind: 'customer' }); readonly s = listRecord({ kind: 'contact', reload: () => this.facade.loadContacts(id) }); init() { this.live.reloadOn(['contact'], r, d); } }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list kept by listRecord that also reloads on its kind passes" $? 0 "$out" "1 lists kept by listRecord"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(WATCHED_KINDS, () => this.facade.load(id), this.destroyRef); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list filtered by the reader's role that does not hear the session is named" $? 1 "$out" "x/a-page.ts reads again on WATCHED_KINDS"
printf '@Component({}) export class APage { init() { this.live.reloadOn(\n      withSessionKinds(WATCHED_KINDS), () => this.facade.load(id), this.destroyRef); } }\n' > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list filtered by the reader's role that hears the session passes" $? 0 "$out" "OK"
d=$(repo); printf "@Component({}) export class APage { init() { this.live.reloadOn(['recurring_invoice'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.customerName }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list showing a customer's name and never hearing customer is named" $? 1 "$out" "x/a-page.ts shows row.customerName"
printf "@Component({}) export class APage { init() { this.live.reloadOn(\n      ['recurring_invoice', 'customer'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.customerName }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a list hearing the kind its column shows passes" $? 0 "$out" "1 columns showing another record"
printf "@Component({}) export class APage { init() { this.live.reloadOn(['price_list'], () => this.facade.load(id), this.destroyRef); } protected groupName(row: R) { return ''; } }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a group's name drawn by a method is a column too" $? 1 "$out" "never names customer_group"
printf "@Component({}) export class APage { init() { this.live.reloadOn(['stock'], () => this.facade.load(id), this.destroyRef); } cols = [{ value: (row) => row.productLabel }, { value: (row) => row.payee }]; }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "every field of the table is read, each named" $? 1 "$out" "row.payee"
# A name drawn in the template is a column too, whatever its loop calls the row.
d=$(repo); printf "@Component({\n  templateUrl: './a-panel.html',\n}) export class APanel { init() { this.live.reloadOn(['vendor'], () => this.facade.load(id), this.destroyRef); } }\n" > "$d/web/src/app/x/a-panel.ts"
printf '<!-- {{ row.payee }} -->\n<bdi>{{ row.productName }}</bdi>\n' > "$d/web/src/app/x/a-panel.html"; git -C "$d" add -A
out=$(run "$d"); check "a product's name drawn in the template alone is read" $? 1 "$out" "x/a-panel.html shows row.productName and never names product"
printf '@for (group of groups(); track group.id) { <bdi>{{ group.establishmentName }}</bdi> }\n' > "$d/web/src/app/x/a-panel.html"; git -C "$d" add -A
out=$(run "$d"); check "whatever the loop calls its row" $? 1 "$out" "shows group.establishmentName and never names establishment"
printf '@if (row.purchase; as bought) { <bdi>{{ bought.vendorName }}</bdi> }\n' > "$d/web/src/app/x/a-panel.html"; git -C "$d" add -A
out=$(run "$d"); check "a template's name the screen hears passes, a comment's left alone" $? 0 "$out" "1 columns showing another record"
rm "$d/web/src/app/x/a-panel.html"; git -C "$d" add -A
out=$(run "$d"); check "a template that is not there is refused, not read as drawing nothing" $? 1 "$out" "x/a-panel.html, which is not there"
printf "@Component({ template: \`<bdi>{{ line.locationCode }}</bdi>\` }) export class APanel { init() { this.live.reloadOn(['stock'], () => this.facade.load(id), this.destroyRef); } }\n" > "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(run "$d"); check "an inline template is read as one" $? 1 "$out" "shows line.locationCode and never names stock_location"
# A signal read, a row picked by its place, a value said to be there: each is a name drawn all the same.
printf "@Component({\n  templateUrl: './a-panel.html',\n}) export class APanel { init() { this.live.reloadOn(['order'], () => this.facade.load(id), this.destroyRef); } }\n" > "$d/web/src/app/x/a-panel.ts"
for shown in 'o.vendorName' 'order()?.vendorName' 'order()!.vendorName' 'rows()[0].vendorName' 'row!.vendorName'; do
  printf '<bdi>{{ %s }}</bdi>\n' "$shown" > "$d/web/src/app/x/a-panel.html"; git -C "$d" add -A
  out=$(run "$d"); check "$shown in a template is read" $? 1 "$out" "x/a-panel.html shows $shown and never names vendor"
done
# A list's columns are most often declared in the feature's own files, not beside the component: its descriptor is
# followed there, through what it is built from.
d=$(repo); mkdir -p "$d/web/src/app/shared/list"
printf "import { ORDERS_LIST } from './a-forms';\n@Component({ templateUrl: './a-page.html' }) export class APage {\n  protected readonly list = { ...ORDERS_LIST, actions: [] };\n  init() { this.live.reloadOn(['order'], () => this.facade.load(id), this.destroyRef); }\n}\n" > "$d/web/src/app/x/a-page.ts"
printf '<app-data-list [descriptor]="list" [rows]="rows()" />\n' > "$d/web/src/app/x/a-page.html"
printf "import { PLACE } from './a-columns';\nexport const OTHER_LIST = { id: 'x.other', columns: [{ value: (row) => row.customerName }] };\nexport const ORDERS_LIST = { id: 'x.orders', columns: [{ value: (row) => row.vendorName }, PLACE] };\n" > "$d/web/src/app/x/a-forms.ts"
printf "export const PLACE = { value: (row) => row.locationLabel };\n" > "$d/web/src/app/x/a-columns.ts"; git -C "$d" add -A
out=$(run "$d"); check "a column of a list declared in the feature's forms file is read" $? 1 "$out" "x/a-forms.ts shows row.vendorName and never names vendor in a reloadOn (or a liveRecord's readsAgainOn) of web/src/app/x/a-page.ts"
check "  as is one its descriptor takes from a further file" 1 1 "$out" "x/a-columns.ts shows row.locationLabel and never names stock_location"
if [[ "$out" == *customerName* ]]; then said=1; else said=0; fi
check "  while another list's columns in the same file are not this screen's" "$said" 0 "$out" ""
sed -i "s/\['order'\]/[\n        \/\/ The company's own ['words'].\n        'order', 'vendor', 'stock_location']/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and a screen hearing both passes, a comment among its kinds" $? 0 "$out" "2 columns showing another record"
sed -i "s/reloadOn(\[/reloadOn(\n      \/\/ Said by the API.\n      [/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  or before them" $? 0 "$out" "2 columns showing another record"
# An open record's own code says another's name too: a question before a number is given, a toast.
d=$(repo); printf "@Component({}) export class APage { sync = liveRecord({ kind: 'quote', readsAgainOn: ['setting'], reload: () => this.facade.loadOne(id) }); ask() { return current.customerName; } }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a name the open record's code says is read" $? 1 "$out" "x/a-page.ts shows current.customerName and never names customer"
d=$(repo)
# An open record's heading names another record as it is called today: it hears it through readsAgainOn.
printf "@Component({\n  templateUrl: './a-page.html' }) export class APage { sync = liveRecord({ kind: 'expense', readsAgainOn: ['setting'], reload: () => this.facade.loadOne(id) }); }\n" > "$d/web/src/app/x/a-panel.ts"
printf '<p>{{ expense.vendorName }}</p>\n' > "$d/web/src/app/x/a-page.html"; git -C "$d" add -A
out=$(run "$d"); check "an open record showing another's name and never hearing it is named" $? 1 "$out" "shows expense.vendorName and never names vendor"
sed -i "s/\['setting'\]/['setting', 'vendor']/" "$d/web/src/app/x/a-panel.ts"; git -C "$d" add -A
out=$(run "$d"); check "one hearing it through readsAgainOn passes" $? 0 "$out" "1 columns showing another record"
# Nor its number alone: a delivery note names the invoices made from it, whose issue numbers them under their own kind.
d=$(repo); printf "@Component({\n  templateUrl: './a-page.html' }) export class APage { sync = liveRecord({ kind: 'delivery_note', readsAgainOn: ['setting'], reload: () => this.facade.loadOne(id) }); }\n" > "$d/web/src/app/x/a-page.ts"
printf '@for (invoice of note.invoices; track invoice.invoiceId) { {{ invoice.number }} }\n' > "$d/web/src/app/x/a-page.html"; git -C "$d" add -A
out=$(run "$d"); check "a record naming the invoices made from it and never hearing one is named" $? 1 "$out" "shows note.invoices and never names invoice"
sed -i "s/ }); }/ }); constructor() { this.live.reloadOn(['invoice'], r, d); } }/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and one hearing them passes" $? 0 "$out" "1 columns showing another record"
# What a form offers to choose is held apart from its record: a category added elsewhere was not offered until a reload.
d=$(repo); printf "@Component({}) export class APage { sync = liveRecord({ kind: 'product', readsAgainOn: ['unit'], reload: () => this.facade.loadOne(id) }); form = f(this.facade.categories()); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a form offering choices it never hears change is named" $? 1 "$out" "x/a-page.ts offers facade.categories() and never names product_category or expense_category"
sed -i "s/\['unit'\]/['unit', 'product_category']/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and one hearing them passes" $? 0 "$out" "live-reload: OK"
# The choices often come with what the form is read with, and are drawn by the feature's own form function: the vendor's
# usual expense category was offered as first read, the component itself naming no category.
d=$(repo); printf "import { aForm } from './a-forms';\n@Component({}) export class APage { sync = liveRecord({ kind: 'vendor', reload: () => this.facade.loadOne(id) }); form = aForm(this.facade.options()); }\n" > "$d/web/src/app/x/a-page.ts"
printf "export function aForm(options: AOptions) {\n  return options.expenseCategories.map((each) => each.name);\n}\n\nexport function other(options: AOptions) {\n  return options.groups;\n}\n" > "$d/web/src/app/x/a-forms.ts"; git -C "$d" add -A
out=$(run "$d"); check "choices its form function draws from the options are read too" $? 1 "$out" "x/a-page.ts offers options.expenseCategories through aForm() and never names expense_category"
sed -i "s/kind: 'vendor',/kind: 'vendor', readsAgainOn: ['expense_category'],/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and hearing them passes, a function it never calls left alone" $? 0 "$out" "live-reload: OK"
# A document's units and taxes come among its options: its page reads them, and hands them to its lines.
d=$(repo); printf "@Component({}) export class APage { sync = liveRecord({ kind: 'quote', readsAgainOn: ['unit'], reload: () => this.facade.loadOne(id) }); units = everyUnit(options); names = everyTax(options); }\n" > "$d/web/src/app/x/a-page.ts"
printf "@Component({}) export class ALines { readonly options = input.required<Options>(); units = everyUnit(this.options()); init() { this.live.reloadOn(['stock'], () => this.facade.loadStock(id), d); } }\n" > "$d/web/src/app/x/a-lines.ts"; git -C "$d" add -A
out=$(run "$d"); check "a document offering taxes it never hears change is named" $? 1 "$out" "x/a-page.ts offers everyTax and never names tax_component"
if [[ "$out" == *a-lines.ts* ]]; then said=1; else said=0; fi
check "  while the lines it hands them to are not" "$said" 0 "$out" ""
sed -i "s/\['unit'\]/['unit', 'tax_component']/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and one hearing both passes" $? 0 "$out" "live-reload: OK"
d=$(repo); printf "@Component({}) export class APage { sync = liveRecord({ kind: 'setting', reload: () => this.settings.load(id) }); form = f(this.fiscal.units()); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a settings form offering the units it never hears change is named" $? 1 "$out" "x/a-page.ts offers fiscal.units() and never names unit"
# A screen of its own offers its options' units, taxes and establishments, through its form function or by itself; the
# lines a document hands them to build a line through the same function, and their page is the one that hears.
d=$(repo); printf "import { aForm } from './a-forms';\n@Component({}) export class APage { init() { this.live.reloadOn(['stock'], () => this.facade.loadStock(id), d); } form = aForm(this.facade.options()); }\n" > "$d/web/src/app/x/a-page.ts"
printf "import { aForm } from './a-forms';\n@Component({}) export class ALines { readonly options = input.required<Options>(); line = aForm(this.options()); init() { this.live.reloadOn(['stock'], () => this.facade.loadStock(id), d); } }\n" > "$d/web/src/app/x/a-lines.ts"
printf "export function aForm(options: AOptions) {\n  return [options.units, options.taxes, options.establishments];\n}\n" > "$d/web/src/app/x/a-forms.ts"; git -C "$d" add -A
out=$(run "$d"); check "a form offering the units its options hold is named" $? 1 "$out" "x/a-page.ts offers options.units through aForm() and never names unit"
check "  the taxes too" 1 1 "$out" "x/a-page.ts offers options.taxes through aForm() and never names tax_component"
check "  and the establishments" 1 1 "$out" "x/a-page.ts offers options.establishments through aForm() and never names establishment"
if [[ "$out" == *a-lines.ts* ]]; then said=1; else said=0; fi
check "  while the lines a page hands them to are not" "$said" 0 "$out" ""
printf "@Component({}) export class APage { init() { this.live.reloadOn(['stock'], () => this.facade.loadStock(id), d); } list = aList(this.facade.options()?.establishments ?? []); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a filter reading them by itself is named" $? 1 "$out" "x/a-page.ts offers options()?.establishments and never names establishment"
sed -i "s/\['stock'\], () => this.facade.loadStock(id), d); } list/['stock', 'establishment'], () => this.facade.loadStock(id), d); } list/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and one hearing them passes" $? 0 "$out" "live-reload: OK"
# Places and establishments are read by a facade call of their own: the screen that reads them is the one that hears.
printf "@Component({}) export class APage { init() { this.live.reloadOn(['stock'], () => this.facade.loadLocations(id), d); } form = f(this.facade.locations()); }\n" > "$d/web/src/app/x/a-page.ts"
printf "@Component({}) export class APart { init() { this.live.reloadOn(['stock'], () => this.facade.loadStock(id), d); } form = f(this.facade.locations()); }\n" > "$d/web/src/app/x/a-part.ts"; git -C "$d" add -A
out=$(run "$d"); check "a screen offering the places it reads and never hears change is named" $? 1 "$out" "x/a-page.ts offers facade.locations() and never names stock_location"
if [[ "$out" == *a-part.ts* ]]; then said=1; else said=0; fi
check "  while a part of it, offering what the screen read, is not" "$said" 0 "$out" ""
rm "$d/web/src/app/x/a-part.ts"
printf "export const A_KINDS = ['stock', 'customer'] as const;\n@Component({}) export class APage { init() { this.live.reloadOn(withSessionKinds(A_KINDS), () => this.establishmentsFacade.loadEstablishments(id), d); } some = this.establishmentsFacade.establishments(); }\n" > "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "a screen offering the establishments it reads and never hears change is named" $? 1 "$out" "x/a-page.ts offers establishmentsFacade.establishments() and never names establishment"
sed -i "s/'customer'\]/'establishment']/" "$d/web/src/app/x/a-page.ts"; git -C "$d" add -A
out=$(run "$d"); check "  and one naming them in a list of its own passes" $? 0 "$out" "live-reload: OK"
d=$(repo); printf '@Component({}) export class APage { init() { void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.spec.ts"; git -C "$d" add -A
out=$(run "$d"); check "a spec is not a page" $? 1 "$out" "pass over nothing"
d=$(repo); git -C "$d" add -A
out=$(run "$d"); check "a tree with no page reading anything reds rather than passing over nothing" $? 1 "$out" "pass over nothing"
d=$(repo); printf '@Component({}) export class APage { init() { this.live.reloadOn(["a"], r, d); void this.facade.load(id); } }\n' > "$d/web/src/app/x/a-page.ts"
printf "export class ATexts { constructor() { const live = inject(LiveChanges);\n    live.on(['text'], () => void this.refresh(), destroyRef); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(run "$d"); check "a listener that never hears the connection come back is named with its line" $? 1 "$out" "x/a-texts.ts:2 listens with LiveChanges.on"
printf "export class ATexts { constructor() { const live = inject(LiveChanges);\n    live.on(['text'], () => void this.refresh(), destroyRef);\n    live.onReconnected(() => void this.refresh(), destroyRef); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(run "$d"); check "a listener hearing the connection come back passes" $? 0 "$out" "1 listeners hear the connection come back"
printf "export class AShell { constructor() {\n    inject(LiveChanges).on(['session'], check, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(run "$d"); check "a listener through inject(LiveChanges) is read too" $? 1 "$out" "x/a-texts.ts:2"
printf "export class AJobs { constructor() {\n    // reconnect-read: read again on its own backoff.\n    inject(LiveChanges).on(['import_job'], heard, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(run "$d"); check "a listener saying why it need not hear the reconnection passes" $? 0 "$out" "1 listeners hear"
printf "export class AJobs { constructor() {\n    // reconnect-read:\n    inject(LiveChanges).on(['import_job'], heard, inject(DestroyRef)); } }\n" > "$d/web/src/app/x/a-texts.ts"; git -C "$d" add -A
out=$(run "$d"); check "a marker giving no reason does not count" $? 1 "$out" "x/a-texts.ts:3"
out=$(run "$d" 2); check "fewer listeners than the floor is a gate gone blind" $? 1 "$out" "read 1 listeners through LiveChanges.on, below the floor of 2"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
