#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# « Montrer ce qui arrive, marqué « Bientôt » » (docs/SPEC.md § 7, row 150) hides everything planned, so a template that draws the
# « Bientôt » chip (the `shell.soon` key) must sit beside a component that reads `showComing`: a chip drawn without it
# stays on screen after the person chose to hide what is coming (the account page's two tabs did, 2026-10-02). Reads the
# templates and inline templates from the index, specs excluded. Two screens are exempt on purpose: « En construction »
# itself, which a person reaches by asking for it, and the command palette, which draws only the commands the shell
# already filtered. A floor three below the sites found today.
# Usage: coming-gated.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=5
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "coming-gated: unknown argument $1" >&2; exit 2 ;;
  esac
done
exempt=(web/src/app/shell/pages/coming-page.html web/src/app/shell/command-palette.html)
mapfile -t sites < <(cd "$root" && git ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' | grep -v '\.spec\.ts$' | xargs -r grep -l 'shell\.soon' 2>/dev/null)
if ((${#sites[@]} == 0)); then
  echo "coming-gated: FAIL — no template draws the « Bientôt » chip (shell.soon): the gate would pass over nothing"
  exit 1
fi
status=0
checked=0
for site in "${sites[@]}"; do
  [[ " ${exempt[*]} " == *" $site "* ]] && continue
  component=$site
  [[ $site == *.html ]] && component="${site%.html}.ts"
  checked=$((checked + 1))
  if ! grep -q 'showComing' "$root/$component" 2>/dev/null; then
    printf 'coming-gated: FAIL — %s draws « Bientôt » but %s never reads showComing, so it stays when what is coming is hidden\n' "$site" "$component"
    status=1
  fi
done
if ((checked < floor)); then
  printf 'coming-gated: FAIL — read %d « Bientôt » site(s), below the floor of %d: the search reads less than it should\n' "$checked" "$floor"
  status=1
fi
((status)) && exit 1
printf 'coming-gated: OK — %d « Bientôt » sites, each beside a component that honours showComing\n' "$checked"
