#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every list offers the same page sizes, the « Lignes par page » choices (`LIST_PAGE_SIZES`, web/src/app/shared/list/
# page-sizes.ts), and departs only where its API answers fewer rows a page, saying so under its pages. The web's caps
# must be the API's: `API_PAGE_MAX` is API Platform's `pagination_maximum_items_per_page`, `TEXTS_PAGE_MAX` the texts
# catalogue's `app.texts.catalogue_page_max`. A cap the API set on one operation of its own is not known to its list,
# so it is refused unless its line says `// page-max: <the list told it>`. DataList draws the one paginator, offering
# its computed sizes; another paginator would offer its own. Reads the tracked files.
# Usage: page-sizes.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
status=0
fail() { printf 'page-sizes: FAIL — %s\n' "$1"; status=1; }
# The first number written after a name in one tracked file, or nothing.
number_after() {
  local file=$1 pattern=$2
  # A file git does not track is not the tree's: its own « did not match » message is that answer, not a fault.
  git -C "$root" ls-files --error-unmatch -- "$file" >/dev/null 2>&1 || return 0
  sed -n "s/.*$pattern *\([0-9][0-9]*\).*/\1/p" "$root/$file" | sed -n 1p
}
pair() {
  local what=$1 api_file=$2 api_name=$3 web_file=$4 web_name=$5 api web
  api=$(number_after "$api_file" "$api_name:")
  web=$(number_after "$web_file" "$web_name =")
  if [[ -z "$api" ]]; then
    fail "$api_name is not found in $api_file: the $what cap cannot be compared"
  elif [[ -z "$web" ]]; then
    fail "$web_name is not found in $web_file: the $what cap cannot be compared"
  elif [[ "$api" != "$web" ]]; then
    fail "$web_name in $web_file is $web, but the API answers at most $api ($api_name, $api_file): a list would offer a page the API cuts, or hide one it serves"
  else
    compared=$((compared + 1))
  fi
}
compared=0
pair 'API Platform' api/config/packages/api_platform.yaml pagination_maximum_items_per_page web/src/app/shared/list/page-sizes.ts 'export const API_PAGE_MAX'
pair 'texts catalogue' api/config/services.yaml app.texts.catalogue_page_max web/src/app/texts/texts-list.ts 'const TEXTS_PAGE_MAX'
while IFS= read -r hit; do
  [[ -z "$hit" ]] && continue
  [[ "$hit" == *'page-max:'* ]] && continue
  fail "${hit%%:*} line $(cut -d: -f2 <<<"$hit") sets a page cap of its own, which its list does not know; tell the list its pageMax and say so with // page-max: <list>"
done < <(cd "$root" && git grep -n 'paginationMaximumItemsPerPage' -- 'api/src/*.php')
paginators=0
while IFS= read -r hit; do
  [[ -z "$hit" ]] && continue
  file=${hit%%:*}
  if [[ "$file" != web/src/app/shared/list/data-list.html ]]; then
    fail "$file draws a paginator of its own; a list goes through DataList, which offers every list the same sizes"
  else
    paginators=$((paginators + 1))
  fi
done < <(cd "$root" && git grep -n '<mat-paginator' -- 'web/src/app/*.html')
while IFS= read -r hit; do
  [[ -z "$hit" ]] && continue
  [[ "$hit" == *'[pageSizeOptions]="pageSizes()"'* ]] && continue
  fail "${hit%%:*} offers page sizes other than DataList's computed ones: $(sed 's/^[^:]*:[^:]*: *//' <<<"$hit")"
done < <(cd "$root" && git grep -n 'pageSizeOptions' -- 'web/src/app/*.html')
((paginators == 1)) || fail "DataList's paginator was not found in web/src/app/shared/list/data-list.html: the gate would pass over nothing"
((status)) && exit 1
printf 'page-sizes: OK — %d caps equal to the API'"'"'s, one paginator offering the shared sizes\n' "$compared"
