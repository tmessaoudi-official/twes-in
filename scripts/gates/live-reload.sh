#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A screen that reads records a teammate can change reads them again when they change (`LiveChanges.reloadOn`), keeps an
# open record in step (`LiveRecord`, `RecordSync`), or, outside the shell, asks again on focus (`leaveOnceOpen`): pages
# that went without kept showing old prices, stock values and price lists until reloaded (audit 2026-10-06, C-7), and
# the panels inside pages (a customer's statement, the invoices home, an invoice's reminders) did the same while only
# `*-page.ts` was asked (hunt C1-C6). A site is any component under web/src/app, specs excluded, that reads through one of
# its members (a load, reload, find, list or read call on `this.<member>`, or a stock read: onHand, stockTotals,
# substitutes, the figures a line editor says beside what is typed). A screen that has a reason not to is listed
# below with that reason. Usage: live-reload.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=6 # listeners through LiveChanges.on today: fewer read means the gate went blind to them
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "live-reload: unknown argument $1" >&2; exit 2 ;;
  esac
done
declare -A exempt=(
  [web/src/app/inventory/location-labels-page.ts]="a sheet of labels read once for the printer"
  [web/src/app/inventory/stock-count-page.ts]="a count being typed: the places and products it counts against stay put under the person counting"
  [web/src/app/inventory/place-movement.ts]="inside the stock map, which reads its stock again on every change; it reads again after its own move"
  [web/src/app/account/account-page.ts]="reads the person's companies, which the shell reads again on every membership, company and grant change"
  [web/src/app/account/connected-devices.ts]="a device signing in is recorded outside any unit of work, so no change is said of it: read when opened"
  [web/src/app/auth/two-factor-page.ts]="the person's own passkeys and factors, changed by them alone, and every change mailed to them"
  [web/src/app/auth/login-page.ts]="signed out, with no live connection: reads whether sign-up is open"
  [web/src/app/signup/signup-page.ts]="signed out, with no live connection: reads whether sign-up is open"
  [web/src/app/signup/finish-signup-page.ts]="signed out, with no live connection: reads the link it was opened from"
  [web/src/app/invitation/accept-invitation-page.ts]="signed out, with no live connection: reads the invitation it was opened from"
  [web/src/app/company/company-switcher.ts]="reads the companies the shell reads again on every membership, company and grant change, and again when a grant ends"
  [web/src/app/shared/form/colour-field.ts]="reads no record: a search in its own list of colours"
  [web/src/app/shared/legal/legal-text.ts]="a legal page's text, read when opened: a new version is validated by the operators, never by a teammate"
  [web/src/app/shared/scan/camera-view.ts]="reads a barcode from the camera, not a record"
)
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
status=0
checked=0
for file in "${files[@]}"; do
  grep -q '@Component(' "$root/$file" 2>/dev/null || continue
  grep -qE 'this\.[A-Za-z]+\.(load|reload|find|list|read|onHand|stockTotals|substitutes)[A-Za-z]*\(' "$root/$file" || continue
  [[ -n "${exempt[$file]:-}" ]] && continue
  checked=$((checked + 1))
  if ! grep -qE 'reloadOn|LiveRecord|liveRecord|RecordSync|leaveOnceOpen' "$root/$file"; then
    printf 'live-reload: FAIL — %s reads records but never calls reloadOn nor keeps a LiveRecord: a change made elsewhere stays invisible until a reload\n' "$file"
    status=1
  fi
done
if ((checked == 0)); then
  echo "live-reload: FAIL — no component reads through one of its members: the gate would pass over nothing"
  exit 1
fi
# `listRecord` follows the row open in a list, never the list: with no row open, a row a teammate added (a contact named
# from a delivery note's « Reçu par ») stayed unseen, and « Aucun contact » invited the same person twice (hunt FS-5).
# Every list it keeps also reads again on its own kind, named in a reloadOn.
lists=0
for file in "${files[@]}"; do
  while read -r kind; do
    [[ -z "$kind" ]] && continue
    lists=$((lists + 1))
    if ! KIND="$kind" perl -0ne 'exit(/reloadOn\(\s*\[[^\]]*\x27\Q$ENV{KIND}\E\x27/ ? 0 : 1)' "$root/$file"; then
      printf 'live-reload: FAIL — %s keeps its %s list with listRecord, which follows the open row only, and no reloadOn names %s: a row added elsewhere stays unseen until a reload\n' "$file" "$kind" "$kind"
      status=1
    fi
  done < <(perl -0ne 'while (/listRecord\(\{\s*kind:\s*\x27([a-z_]+)\x27/g) { print "$1\n" }' "$root/$file")
done
# « À surveiller », the reports and the first steps are filtered by the reader's role and modules: a member raised or
# lowered kept the former role's subjects and count until a reload (hunt FS-1, FS-2). Their kinds go through
# `withSessionKinds`, which adds every change of the session.
for file in "${files[@]}"; do
  if perl -0ne 'exit(/reloadOn\(\s*(WATCHED_KINDS|REPORT_KINDS|FIRST_STEPS_KINDS)\b/ ? 0 : 1)' "$root/$file"; then
    printf 'live-reload: FAIL — %s reads again on %s alone: what it lists is filtered by the reader'"'"'s role and modules, so it must hear the session too (withSessionKinds)\n' "$file" "$(perl -0ne 'print $1 if /reloadOn\(\s*(WATCHED_KINDS|REPORT_KINDS|FIRST_STEPS_KINDS)\b/' "$root/$file")"
    status=1
  fi
done
# A movement of stock is said as `stock`, whatever moved it (a sale, a receipt, a merge, an import undone): a stock reader
# listening to another kind, `stock_movement` (a loss's attachments), kept the substitutes' on-hand as first read.
stocked=0
for file in "${files[@]}"; do
  grep -q '@Component(' "$root/$file" 2>/dev/null || continue
  perl -0ne 'exit(/this\.[A-Za-z]+\.(onHand|stockTotals|substitutes|levels|valuation)[A-Za-z]*\(|this\.substitutes\.(load|reload)\(/ ? 0 : 1)' "$root/$file" || continue
  stocked=$((stocked + 1))
  if ! perl -0ne 'exit(/reloadOn\(\s*(withSessionKinds\(\s*)?\[[^\]]*\x27stock\x27/ ? 0 : 1)' "$root/$file"; then
    printf 'live-reload: FAIL — %s reads stock and no reloadOn names `stock`, the kind every movement is said as: its figures stay as first read\n' "$file"
    status=1
  fi
done
# A column showing another record's name or code is that record read too: recurring invoices showed a model's number and
# a customer's name, price lists a group's, stock movements a product's, and none heard it renamed (S5.27d lf-stale). A
# field of this table on a screen that reads again on changes makes it name that kind; a new such field joins the table.
declare -A shown=(
  ['row\.customerName\b']=customer
  ['row\.vendorName\b']=vendor
  ['row\.payee\b']=vendor
  ['row\.productName\b']=product
  ['row\.productLabel\b']=product
  ['row\.modelNumber\b']=invoice
  ['row\.establishmentCode\b']=establishment
  ['row\.establishmentName\b']=establishment
  ['row\.locationCode\b']=stock_location
  ['row\.locationName\b']=stock_location
  ['\bgroupName\(row']=customer_group
)
columns=0
for file in "${files[@]}"; do
  grep -q '@Component(' "$root/$file" 2>/dev/null || continue
  grep -q 'reloadOn(' "$root/$file" || continue
  for field in "${!shown[@]}"; do
    grep -qP "$field" "$root/$file" || continue
    columns=$((columns + 1))
    kind=${shown[$field]}
    if ! KIND="$kind" perl -0ne 'exit(/reloadOn\(\s*(withSessionKinds\(\s*)?\[[^\]]*\x27\Q$ENV{KIND}\E\x27/ ? 0 : 1)' "$root/$file"; then
      printf 'live-reload: FAIL — %s shows %s and never names %s in a reloadOn: what it shows of a %s changed elsewhere stays as first read\n' "$file" "$(sed 's/\\[bs]//g; s/\\//g' <<<"$field")" "$kind" "$kind"
      status=1
    fi
  done
done
# A live change published while the connection was away is never sent again: a listener reading something on a change
# (`LiveChanges.on`: the texts, the settings chain, the session, a support grant) kept what it held until a reload, while
# the screens were read again (S5.101). Every file listening so also asks to hear the connection come back
# (`onReconnected`), or says why it need not on the line or the one above (`reconnect-read: <why>`).
listeners=0
for file in "${files[@]}"; do
  while read -r line; do
    [[ -z "$line" ]] && continue
    listeners=$((listeners + 1))
    grep -q 'onReconnected(' "$root/$file" && continue
    above=$((line - 1))
    if ! sed -n "${above},${line}p" "$root/$file" | grep -q 'reconnect-read: [^ ]'; then
      printf 'live-reload: FAIL — %s:%s listens with LiveChanges.on and never calls onReconnected: what changed while the connection was away stays unseen until a reload (or say `reconnect-read: <why>`)\n' "$file" "$line"
      status=1
    fi
  done < <(grep -nE '(\blive|this\.live|LiveChanges\))\.on\(' "$root/$file" | cut -d: -f1)
done
if ((listeners < floor)); then
  printf 'live-reload: FAIL — read %d listeners through LiveChanges.on, below the floor of %d: do listeners still call it so?\n' "$listeners" "$floor"
  status=1
fi
((status)) && exit 1
printf 'live-reload: OK — %d screens read again on a live change (%d exempt with a reason); %d lists kept by listRecord read again on their kind; %d stock readers hear stock; %d columns showing another record hear it; %d listeners hear the connection come back\n' "$checked" "${#exempt[@]}" "$lists" "$stocked" "$columns" "$listeners"
