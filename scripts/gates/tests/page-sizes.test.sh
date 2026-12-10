#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/page-sizes.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree whose caps agree and whose one paginator offers DataList's sizes, as prettier lays it out.
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q
  mkdir -p "$d/api/config/packages" "$d/api/src/Activity" "$d/web/src/app/shared/list" "$d/web/src/app/texts"
  printf 'api_platform:\n    defaults:\n        pagination_items_per_page: 25\n        pagination_maximum_items_per_page: 100\n' > "$d/api/config/packages/api_platform.yaml"
  printf 'parameters:\n    app.texts.catalogue_page_size: 25\n    app.texts.catalogue_page_max: 200\n' > "$d/api/config/services.yaml"
  printf '<?php\nnew GetCollection(uriTemplate: "/activity");\n' > "$d/api/src/Activity/ActivityResource.php"
  printf '/** API Platform'"'"'s cap. */\nexport const API_PAGE_MAX = 100;\n' > "$d/web/src/app/shared/list/page-sizes.ts"
  printf 'const TEXTS_PAGE_MAX = 200;\n' > "$d/web/src/app/texts/texts-list.ts"
  printf '  @if (paged()) {\n    <mat-paginator\n      [length]="page().total"\n      [pageSizeOptions]="pageSizes()"\n    />\n  }\n' > "$d/web/src/app/shared/list/data-list.html"
  git -C "$d" add -A; echo "$d"
}
echo "page-sizes gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" 2>&1); check "caps equal to the API's and one shared paginator pass" $? 0 "$out" "OK — 2 caps equal"
sed -i 's/= 100;/= 200;/' "$d/web/src/app/shared/list/page-sizes.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a web cap above API Platform's is named" $? 1 "$out" "API_PAGE_MAX in web/src/app/shared/list/page-sizes.ts is 200, but the API answers at most 100"
d=$(repo); sed -i 's/catalogue_page_max: 200/catalogue_page_max: 500/' "$d/api/config/services.yaml"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "the texts catalogue's cap moved without its list is named" $? 1 "$out" "TEXTS_PAGE_MAX in web/src/app/texts/texts-list.ts is 200, but the API answers at most 500"
d=$(repo); git -C "$d" rm -q --cached web/src/app/shared/list/page-sizes.ts
out=$(bash "$GATE" --root "$d" 2>&1); check "a cap the web no longer declares reds rather than passing" $? 1 "$out" "export const API_PAGE_MAX is not found"
d=$(repo); printf '<?php\nnew GetCollection(paginationMaximumItemsPerPage: 500);\n' > "$d/api/src/Activity/ActivityResource.php"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "an operation's cap of its own, unknown to its list, is named" $? 1 "$out" "api/src/Activity/ActivityResource.php line 2 sets a page cap of its own"
d=$(repo); printf '<?php\nnew GetCollection(paginationMaximumItemsPerPage: 500); // page-max: activity\n' > "$d/api/src/Activity/ActivityResource.php"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "an operation's cap its list is told of passes" $? 0 "$out" "OK"
d=$(repo); mkdir -p "$d/web/src/app/x"; printf '<mat-paginator\n  [pageSizeOptions]="[5, 10]"\n/>\n' > "$d/web/src/app/x/x-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a paginator of its own offering its own sizes is named" $? 1 "$out" "web/src/app/x/x-page.html draws a paginator of its own"
d=$(repo); sed -i 's/pageSizes()/[10, 25]/' "$d/web/src/app/shared/list/data-list.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "DataList offering fixed sizes rather than its computed ones is named" $? 1 "$out" "offers page sizes other than DataList's computed ones"
d=$(repo); git -C "$d" rm -q --cached web/src/app/shared/list/data-list.html
out=$(bash "$GATE" --root "$d" 2>&1); check "no paginator found reds rather than passing over nothing" $? 1 "$out" "DataList's paginator was not found"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
