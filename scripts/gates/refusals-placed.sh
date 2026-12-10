#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What the API refused on a field is said under that field, on every editor alike: a component drawing a descriptor
# form hands the refusals of its save to `showRefused` (`shared/form/descriptor-form.ts`), the line above the form
# keeping only what no field took (`RefusalLine`). Expense categories once said a parent making a cycle above the form
# in a code's words while six other list editors said theirs under the field. A form whose refusal cannot come back to
# it, a dialog closed before its request is sent, says why with `refusals-placed: <why>` in its component. Reads the
# templates and components from the index, specs excluded; a floor of 30 forms.
# Usage: refusals-placed.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=30
mapfile -t sites < <(cd "$root" && git ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' | grep -v '\.spec\.ts$' | grep -v '^web/src/app/shared/form/descriptor-form\.' | xargs -r grep -l '<app-descriptor-form' 2>/dev/null)
status=0
checked=0
for site in "${sites[@]}"; do
  component=$site
  [[ $site == *.html ]] && component="${site%.html}.ts"
  checked=$((checked + 1))
  if ! grep -q 'showRefused(\|refusals-placed: [^ ]' "$root/$component" 2>/dev/null; then
    printf 'refusals-placed: FAIL — %s draws a descriptor form, but %s never hands its refusals to showRefused, so a refused field is said above the form rather than under it (or say `refusals-placed: <why>`)\n' "$site" "$component"
    status=1
  fi
done
if ((checked < floor)); then
  printf 'refusals-placed: FAIL — %d descriptor forms found, under the floor of %d: the gate would pass over too little\n' "$checked" "$floor"
  exit 1
fi
((status)) && exit 1
printf 'refusals-placed: OK — %d descriptor forms, each saying a refused field under it or why it cannot\n' "$checked"
