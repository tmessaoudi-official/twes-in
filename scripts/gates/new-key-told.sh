#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# N opens a new record on the list it belongs to (the shell's `newOnThisList`: a creation whose route is the list's own
# address followed by /new), and a shortcut that works is told where its action is: every button leading to such a
# route says the person's key, `[attr.aria-keyshortcuts]` for a screen reader and the `keyName(…)` hint drawn in it.
# Three lists answered N without saying so (customers, vendors, products). A creation nothing links to reds too: N then
# opens a page no button offers. Reads the manifests and templates from the index, specs excluded; a floor of 8 routes.
# Usage: new-key-told.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=8
mapfile -t navs < <(cd "$root" && git ls-files -- 'web/src/app/*-nav.ts')
mapfile -t routes < <(cd "$root" && ((${#navs[@]})) && grep -ho "route: '/[a-z-]*/new'" "${navs[@]}" | sed "s/route: '//; s/'\$//" | sort -u)
if ((${#routes[@]} < floor)); then
  printf 'new-key-told: FAIL — %d creation routes found in the menus, under the floor of %d: the gate would pass over too little\n' "${#routes[@]}" "$floor"
  exit 1
fi
mapfile -t templates < <(cd "$root" && git ls-files -- 'web/src/app/*.html')
status=0
buttons=0
for route in "${routes[@]}"; do
  ((${#templates[@]})) || templates=(/dev/null)
  found=$(cd "$root" && ROUTE="$route" perl -0777 -ne '
    my $route = $ENV{ROUTE};
    while (/(<a\b(?:[^>]*?)routerLink="\Q$route\E"[^>]*>.*?<\/a>)/gs) {
      my $element = $1;
      my $told = ($element =~ /\[attr\.aria-keyshortcuts\]/ && $element =~ /keyName\(/) ? "told" : "untold";
      print "$ARGV $told\n";
    }' "${templates[@]}")
  if [[ -z "$found" ]]; then
    printf 'new-key-told: FAIL — N opens %s, but no button in a template leads there\n' "$route"
    status=1
    continue
  fi
  while read -r file told; do
    buttons=$((buttons + 1))
    if [[ $told == untold ]]; then
      printf 'new-key-told: FAIL — %s leads to %s, which N opens, without naming the key ([attr.aria-keyshortcuts] and a keyName(…) hint)\n' "$file" "$route"
      status=1
    fi
  done <<<"$found"
done
((status)) && exit 1
printf 'new-key-told: OK — %d creations N opens, %d buttons leading to them, each naming the key\n' "${#routes[@]}" "$buttons"
