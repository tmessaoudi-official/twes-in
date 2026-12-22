#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every icon-only control (mat-icon-button, mat-mini-fab) in the web app is named through the appLabel directive,
# which gives it its accessible name and, from the same string, its tooltip (docs/SPEC.md § 7, 2026-09-16 review).
# An aria-label alone satisfies axe but leaves a pointer user guessing what the icon does. Reads templates and
# inline component templates from the index, specs excluded. A `>` inside an attribute value would end the tag
# early; no template here writes one. The floor is the fewest such controls a tree holds: fewer read means the reading
# has gone blind. Usage: icon-buttons-named.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=51  # three below today's count, for a control removed on purpose
while (($#)); do
  case $1 in
    --root) root=${2:?}; shift 2 ;;
    --floor) floor=${2:?}; shift 2 ;;
    *) echo "Usage: icon-buttons-named.sh [--root DIR] [--floor N]" >&2; exit 2 ;;
  esac
done
mapfile -t files < <(git -C "$root" ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
result=$(cd "$root" && perl -0777 -ne '
  while (/<(?:button|a)\b[^>]*?\bmat-(?:icon-button|mini-fab)\b[^>]*>/sg) {
    my ($tag, $at) = ($&, $-[0]);
    $checked++;
    next if $tag =~ /\[?appLabel\]?=/;
    my $line = 1 + (substr($_, 0, $at) =~ tr/\n//);
    print "WRONG $ARGV:$line\n";
  }
  END { print "CHECKED ", ($checked // 0), "\n" }
' "${files[@]}" /dev/null)
checked=$(sed -n 's/^CHECKED //p' <<<"$result")
mapfile -t wrong < <(sed -n 's/^WRONG //p' <<<"$result")
if ((${#wrong[@]})); then
  printf 'icon-buttons-named: FAIL — %d icon-only control(s) without appLabel (fix: [appLabel]="… | translate" instead of aria-label):\n' "${#wrong[@]}"
  printf '  %s\n' "${wrong[@]}"
  exit 1
fi
if ((checked < floor)); then
  printf 'icon-buttons-named: FAIL — %d icon-only controls read, below the floor of %d: the scan no longer sees them, or one was removed on purpose (then set the floor to the new count)\n' "$checked" "$floor"
  exit 1
fi
printf 'icon-buttons-named: OK — %d icon-only controls are named with appLabel\n' "$checked"
