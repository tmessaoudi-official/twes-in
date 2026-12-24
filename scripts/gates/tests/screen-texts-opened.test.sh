#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/screen-texts-opened.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
run() { out=$(bash "$GATE" --root "$d" --floor "${1:-1}" 2>&1); code=$?; }
d=$(mktemp -d) || exit 1
app=$d/web/src/app
allowed=$d/scripts/gates/screen-texts-opened.allowed
mkdir -p "$d/web/public/i18n/records" "$d/web/public/i18n/closing" "$app/shop" "$app/shared" "$d/scripts/gates"
echo "screen-texts-opened gate"

printf '{"shop": {"title": "Boutique", "mixed": {"one": "Un"}}}\n' > "$d/web/public/i18n/fr.json"
printf '{"records": {"delete": "Supprimer", "kinds": {"shop": "Boutique"}}, "shop": {"mixed": {"two": "Deux"}}}\n' > "$d/web/public/i18n/records/fr.json"
printf '{"closing": {"title": "Fermer"}}\n' > "$d/web/public/i18n/closing/fr.json"
printf "export const RECORDS_TEXTS = 'records';\n" > "$app/shared/records-texts.ts"
printf "import { Bell } from './shared/bell';\n@Component({ imports: [Bell], template: '' })\nexport class App {}\n" > "$app/app.ts"
printf "@Component({ template: \`{{ 'shop.title' | translate }}\` })\nexport class Bell {}\n" > "$app/shared/bell.ts"
printf "import { routes } from './app.routes';\nexport const appConfig = { providers: [provideRouter(routes)] };\n" > "$app/app.config.ts"
# routes GUARDS [TITLE]: one page at /shop/:id, laid out as prettier does.
routes() {
  cat > "$app/app.routes.ts" <<TS
import { RECORDS_TEXTS } from './shared/records-texts';
export const routes: Routes = [
  {
    path: 'shop/:id',
    title: '${2:-shop.title}',
    canActivate: [shopGuard, $1],
    loadComponent: () => import('./shop/shop-page').then((m) => m.ShopPage),
  },
  { path: '**', redirectTo: '' },
];
TS
}
page() { printf '%s\n' "$1" > "$app/shop/shop-page.ts"; }

routes ''
page "import { ACTIONS } from './actions';
export class ShopPage { readonly actions = ACTIONS; }"
printf "export const ACTIONS = [{ label: 'records.delete' }];\n" > "$app/shop/actions.ts"
run; check "a page drawing a text of a part its route never opens is refused, with the way to it" $code 1 "$out" "/shop/:id never opens i18n/records, and draws « records.delete » in shop/actions.ts#ACTIONS (ACTIONS < ShopPage)"
check "and nothing else is" $code 1 "$(grep -c FAIL <<<"$out")" "1"
routes 'textsOpened(RECORDS_TEXTS)'
run; check "the route opening the part passes" $code 0 "$out" "OK"
routes 'textsOpened(CLOSING_TEXTS)'
run; check "a part opened by a name nothing declares is refused" $code 1 "$out" "opens CLOSING_TEXTS, which is no part's name"
routes "...textsPart('records', shopGuard)"
run; check "a page's own part counts as opened" $code 0 "$out" "OK"

routes ''
printf "export const ACTIONS = [{ label: 'shop.title' }];\nexport const OTHER = 'records.delete';\n" > "$app/shop/actions.ts"
run; check "a declaration the page never names is not its text" $code 1 "$out" "below the floor"
page "@Component({ templateUrl: './shop-page.html' })
export class ShopPage {}"
printf "<!-- 'records.delete' -->\n<p>{{ 'shop.title' | translate }}</p>\n" > "$app/shop/shop-page.html"
run; check "nor is a template's comment" $code 1 "$out" "below the floor"
printf "<p>{{ 'records.kinds.' + kind | translate }}</p>\n" > "$app/shop/shop-page.html"
run; check "a template's key joined at run time is read" $code 1 "$out" "« records.kinds. » in shop/shop-page.ts#ShopPage"
printf '<app-field accept="image/*" /><p>{{ "records.delete" | translate }}</p><i title="*/"></i>\n' > "$app/shop/shop-page.html"
run; check "a template is read past what looks like a comment" $code 1 "$out" "« records.delete »"
page 'export class ShopPage { said(code: string) { return `records.${code}`; } }'
run; check "a key joined in backquotes is read" $code 1 "$out" "« records. »"
page "export class ShopPage { said(code: string) { return 'shop.mixed.' + code; } }"
run; check "a prefix the language's own file holds too is not judged" $code 1 "$out" "below the floor"
page "export class ShopPage { readonly icons = { 'records.delete': 'bin' }; }"
run; check "an object's own key is no text" $code 1 "$out" "below the floor"

page "export class ShopPage { ask() { return import('./ask-dialog').then((m) => m.AskDialog); } }"
printf "export class AskDialog { readonly title = 'records.delete'; }\n" > "$app/shop/ask-dialog.ts"
run; check "a dialog fetched when asked for is followed" $code 1 "$out" "(AskDialog < ShopPage)"
page "import { RECORDS_TEXTS } from '../shared/records-texts';
export class ShopPage { async ask() { await this.texts.open(RECORDS_TEXTS); return import('./ask-dialog').then((m) => m.AskDialog); } }"
run; check "one whose page opens the part before it passes" $code 0 "$out" "OK"
page "export class ShopPage { async ask() { await this.texts.open('records'); return import('./ask-dialog').then((m) => m.AskDialog); } }"
run; check "and so does the part opened by its name" $code 0 "$out" "OK"
page "import { RECORDS_TEXTS } from '../shared/records-texts';
export class ShopPage { readonly part = RECORDS_TEXTS; ask() { return import('./ask-dialog').then((m) => m.AskDialog); } }"
run; check "naming the part without opening it does not" $code 1 "$out" "« records.delete »"

page "export class ShopPage {}"
routes '' closing.title
run; check "a page's title is one of its texts" $code 1 "$out" "/shop/:id never opens i18n/closing, and draws its own title"
routes ''
printf "@Component({ template: \`{{ 'records.delete' | translate }}\` })\nexport class Bell {}\n" > "$app/shared/bell.ts"
run; check "what stands on every page may open nothing by a route" $code 1 "$out" "app.ts never opens i18n/records"
printf "export class Bell {}\n" > "$app/shared/bell.ts"

cat > "$app/app.routes.ts" <<'TS'
import { RECORDS_TEXTS } from './shared/records-texts';
export const routes: Routes = [
  {
    path: 'shop',
    canActivate: [textsOpened(RECORDS_TEXTS)],
    loadChildren: () => import('./shop/shop.routes').then((m) => m.SHOP_ROUTES),
  },
];
TS
printf "import { ShopPage } from './shop-page';\nexport const SHOP_ROUTES: Routes = [\n  { path: ':id', component: ShopPage },\n];\n" > "$app/shop/shop.routes.ts"
page "export class ShopPage { readonly label = 'records.delete'; }"
run; check "routes fetched with their first page keep what the one above them opened" $code 0 "$out" "OK"
sed -i 's/\[textsOpened(RECORDS_TEXTS)\]/[]/' "$app/app.routes.ts"
run; check "and are read when it opened nothing" $code 1 "$out" "/:id never opens i18n/records"

routes ''
printf 'route /shop/:id records drawn once saved\n' > "$allowed"
run; check "a listed page passes" $code 0 "$out" "OK"
printf 'skip shop/shop-page.ts#ShopPage records.delete a name, not a text\n' > "$allowed"
run; check "a listed text leaves nothing read" $code 1 "$out" "FAIL — 0 texts of the parts read"
printf 'skip shop/shop-page.ts#* records.* names, not texts\nroute /shop/:id closing never\n' > "$allowed"
run; check "a line nothing meets is refused" $code 1 "$out" "lists « route /shop/:id closing »"
printf 'route /shop/:id records\n' > "$allowed"
run; check "a line saying no reason is refused" $code 1 "$out" "then two names and why"
page "export class ShopPage {}"
printf 'read shop/shop-page.ts#ShopPage records said through a pipe\n' > "$allowed"
run; check "a declaration listed as saying a part's words is held to its being opened" $code 1 "$out" "/shop/:id never opens i18n/records"
rm "$allowed"

page "import { Gone } from './gone';
export class ShopPage { readonly gone = Gone; }"
run; check "a file imported and not there is refused, never passed over" $code 1 "$out" "imports ./gone, which is not there"
printf "export class Other {}\n" > "$app/shop/gone.ts"
run; check "and so is a name the file does not declare" $code 1 "$out" "declares no Gone"
page "export class ShopPage { readonly label = 'records.delete'; }"
sed -i 's/loadComponent: .*/loadComponent: shopPage,/' "$app/app.routes.ts"
run; check "a page fetched in a way it cannot read is refused" $code 1 "$out" "how /shop/:id fetches its page is not read"
routes 'textsOpened(RECORDS_TEXTS)'
run 2; check "fewer texts than the floor reds" $code 1 "$out" "floor"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
