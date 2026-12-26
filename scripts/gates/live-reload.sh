#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A screen that reads records a teammate can change reads them again when they change (`LiveChanges.reloadOn`), keeps an
# open record in step (`LiveRecord`, `RecordSync`), or, outside the shell, asks again on focus (`leaveOnceOpen`): pages
# that went without kept showing old prices, stock values and price lists until reloaded (audit 2026-10-06, C-7), and
# the panels inside pages (a customer's statement, the invoices home, an invoice's reminders) did the same while only
# `*-page.ts` was asked (hunt C1-C6). A site is any component under web/src/app, specs excluded, that reads through one of
# its members (a load, reload, find, list, read or peek call on `this.<member>`, or a stock read: onHand, stockTotals,
# substitutes, the figures a line editor says beside what is typed). A screen that has a reason not to is listed
# below with that reason, and reds once it no longer needs its line: gone, reading nothing, or reading again on changes.
# Usage: live-reload.sh [--root DIR] [--floor N] [--exempt FILE] (FILE: `path=reason` lines in place of the list below)
set -uo pipefail
export LC_ALL=C
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
root=$(cd "$here/../.." && pwd)
exempt_file=
floor=6 # listeners through LiveChanges.on today: fewer read means the gate went blind to them
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    --exempt) exempt_file=$2; shift 2 ;;
    *) echo "live-reload: unknown argument $1" >&2; exit 2 ;;
  esac
done
declare -A exempt=(
  [web/src/app/inventory/location-labels-page.ts]="a sheet of labels read once for the printer"
  [web/src/app/account/account-page.ts]="reads the person's companies, which the shell reads again on every membership, company and grant change"
  [web/src/app/account/connected-devices.ts]="a device signing in is recorded outside any unit of work, so no change is said of it: read when opened"
  [web/src/app/auth/two-factor-page.ts]="hears the session itself (LiveChanges.on), standing outside the shell, and reads its passkeys again with it"
  [web/src/app/auth/login-page.ts]="signed out, with no live connection: reads whether sign-up is open"
  [web/src/app/signup/signup-page.ts]="signed out, with no live connection: reads whether sign-up is open"
  [web/src/app/signup/finish-signup-page.ts]="signed out, with no live connection: reads the link it was opened from"
  [web/src/app/invitation/accept-invitation-page.ts]="signed out, with no live connection: reads the invitation it was opened from"
  [web/src/app/company/company-switcher.ts]="reads the companies the shell reads again on every membership, company and grant change, and again when a grant ends"
  [web/src/app/shared/form/colour-field.ts]="reads no record: a search in its own list of colours"
  [web/src/app/shared/legal/legal-text.ts]="a legal page's text, read when opened: a new version is validated by the operators, never by a teammate"
  [web/src/app/shared/scan/camera-view.ts]="reads a barcode from the camera, not a record"
)
if [[ -n "$exempt_file" ]]; then
  exempt=()
  while IFS='=' read -r file reason; do [[ -n "$file" ]] && exempt[$file]=$reason; done < "$exempt_file"
fi
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
reads='this\.[A-Za-z]+\.(load|reload|find|list|read|peek|onHand|stockTotals|substitutes)[A-Za-z]*\('
hears='reloadOn|LiveRecord|liveRecord|RecordSync|leaveOnceOpen'
status=0
# An exemption outlives its reason in silence: the count sheet kept its line once it read again on changes, so the day it
# stopped, nothing would have said so.
for file in "${!exempt[@]}"; do
  if [[ -z "${exempt[$file]//[[:space:]]/}" ]]; then
    printf 'live-reload: FAIL — %s is exempt with no reason\n' "$file"
  elif ! grep -q '@Component(' "$root/$file" 2>/dev/null; then
    printf 'live-reload: FAIL — %s is exempt and is no component of the tree: remove its line\n' "$file"
  elif ! grep -qE "$reads" "$root/$file"; then
    printf 'live-reload: FAIL — %s is exempt and reads nothing: remove its line\n' "$file"
  elif grep -qE "$hears" "$root/$file"; then
    printf 'live-reload: FAIL — %s is exempt and already reads again on a change: remove its line, so the day it stops is seen\n' "$file"
  else continue; fi
  status=1
done
checked=0
for file in "${files[@]}"; do
  grep -q '@Component(' "$root/$file" 2>/dev/null || continue
  grep -qE "$reads" "$root/$file" || continue
  [[ -n "${exempt[$file]:-}" ]] && continue
  checked=$((checked + 1))
  if ! grep -qE "$hears" "$root/$file"; then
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
# `loadStockContext` reads the places and lots a screen offers, no figure, so it is not one.
stock_read='this\.[A-Za-z]+\.(?:(?:onHand|stockTotals|substitutes|levels|valuation|countContexts)[A-Za-z]*|(?:load|reload)(?:Stock|Valuation|Movements|Contents|Holdings|Whereabouts))\(|this\.substitutes\.(?:load|reload)\('
stocked=0
for file in "${files[@]}"; do
  grep -q '@Component(' "$root/$file" 2>/dev/null || continue
  [[ -n "${exempt[$file]:-}" ]] && continue
  READ="$stock_read" perl -0ne 'exit(/$ENV{READ}/ ? 0 : 1)' "$root/$file" || continue
  stocked=$((stocked + 1))
  if ! perl -0ne 'exit(/reloadOn\(\s*(withSessionKinds\(\s*)?\[[^\]]*\x27stock\x27/ ? 0 : 1)' "$root/$file"; then
    printf 'live-reload: FAIL — %s reads stock and no reloadOn names `stock`, the kind every movement is said as: its figures stay as first read\n' "$file"
    status=1
  fi
done
# A column showing another record's name or code is that record read too: recurring invoices showed a model's number and
# a customer's name, price lists a group's, stock movements a product's, and none heard it renamed. A field of this table
# on a screen that reads again on changes (`reloadOn`) or keeps an open record (`liveRecord`, whose `readsAgainOn` names
# what its answer reads beside it) makes it name that kind; a new such field joins the table. The component is read
# (`row.<field>`, a cell's text; `current.<field>`, the open record's), then the descriptor of each list its template
# draws, wherever the feature declares it (most in a `*-forms.ts`: the cheque portfolio's customer and the stock
# movements' place stayed unread there), and the template beside it, where a loop may call its row anything: a vendor's
# purchases drew their products' names there, unseen, and kept the old ones. A document's own copy of a name, kept as it
# was issued or sent, is no other record's: a document form's own fields are not read.
columns_out=$(cd "$root" && python3 -I - "$here/lib" "${files[@]}" <<'PY'
import os, re, sys

sys.dont_write_bytecode = True
sys.path.insert(0, sys.argv[1])
from web_descriptors import declarations, lists

SHOWN = {
    'customerName': 'customer',
    'vendorName': 'vendor',
    'payee': 'vendor',
    'productName': 'product',
    'productLabel': 'product',
    'productReference': 'product',
    'modelNumber': 'invoice',
    'invoices': 'invoice',
    'establishmentCode': 'establishment',
    'establishmentName': 'establishment',
    'locationCode': 'stock_location',
    'locationName': 'stock_location',
    'locationLabel': 'stock_location',
    'groupName': 'customer_group',
    'unitName': 'unit',
}
FIELD = '|'.join(SHOWN)
# What a form or a filter offers to choose, held apart from the record: a choice added, renamed or taken away elsewhere
# is offered as it now is. A company's categories are the products' or the expenses'. The units and the taxes come among a
# document's options, which its page hands to its lines or its bill: the page naming them among those options is the one
# that reads them again.
OFFERED = {
    r'facade\.customFields\(\)': ('custom_field',),
    r'facade\.groups\(\)': ('customer_group',),
    r'facade\.categories\(\)': ('product_category', 'expense_category'),
    r'fiscal\.units\(\)': ('unit',),
    r'fiscal\.taxes\(\)': ('tax_component',),
    r'everyUnit\(': ('unit',),
    r'everyTax\(': ('tax_component',),
    r'billGroup\(': ('tax_component',),
}
# The same choices as a feature's form function draws them from the options it is given, by the option's name.
OPTIONS = {
    'customFields': ('custom_field',),
    'groups': ('customer_group',),
    'categories': ('product_category', 'expense_category'),
    'expenseCategories': ('expense_category',),
    'units': ('unit',),
    'retiredUnits': ('unit',),
    'establishments': ('establishment',),
    'taxes': ('tax_component',),
    'retiredTaxes': ('tax_component',),
    'charges': ('tax_component',),
    'withholdings': ('tax_component',),
}
# Places and establishments a screen reads by a call of their own, which a part of it offers too: the one calling hears.
READ = {
    r'facade\.locations\(\)': (r'\bfacade\.load(?:Locations|StockContext|PlanContext)\(', ('stock_location',)),
    r'establishmentsFacade\.establishments\(\)': (r'\bestablishmentsFacade\.loadEstablishments\(', ('establishment',)),
}
columns = 0
for file in sys.argv[2:]:
    try:
        with open(file, encoding='utf-8') as handle:
            text = handle.read()
    except OSError:
        continue
    if '@Component(' not in text or not re.search(r'\b(?:reloadOn|liveRecord)\(', text):
        continue
    kinds = set()
    text = re.sub(r'(?m)^\s*//.*$', '', text)  # a comment may stand before the kinds or among them
    for named in re.findall(r'(?:reloadOn\(\s*(?:withSessionKinds\(\s*)?|\breadsAgainOn:\s*)\[([^\]]*)\]', text):
        kinds.update(re.findall(r"'([a-z_]+)'", named))
    for constant in re.findall(r'\breloadOn\(\s*(?:withSessionKinds\(\s*)?([A-Z][A-Z_]*)\b', text):
        for named in re.findall(r'\bconst ' + constant + r'\b[^=]*=\s*\[([^\]]*)\]', text):
            kinds.update(re.findall(r"'([a-z_]+)'", named))
    # Where each field is drawn: the component's own columns, its lists' descriptors, then its template, named by the file
    # or inline.
    shown = {}

    def cells(path, code):
        for m in re.finditer(r'\b(?:row|current)\.(' + FIELD + r')\b', code):
            shown.setdefault((path, m.group(0)), SHOWN[m.group(1)])
        if re.search(r'\bgroupName\(row', code):
            shown.setdefault((path, 'groupName(row'), 'customer_group')

    cells(file, text)
    templates = [(file, inline) for inline in re.findall(r'\btemplate:\s*`([^`]*)`', text)]
    for beside in re.findall(r"\btemplateUrl:\s*['\"]([^'\"]+)['\"]", text):
        path = os.path.normpath(os.path.join(os.path.dirname(file), beside))
        try:
            with open(path, encoding='utf-8') as handle:
                templates.append((path, handle.read()))
        except OSError:
            print(f'live-reload: FAIL — {file} draws {path}, which is not there: what it shows cannot be read')
    for path, template in templates:
        template = re.sub(r'<!--.*?-->', '', template, flags=re.S)
        # A signal read, a row picked by its place, a value said to be there: each still names the field after it.
        for m in re.finditer(r'\b[A-Za-z_]\w*(?:\(\)|\[[^\]]*\]|[!?])*\.(' + FIELD + r')\b', template):
            shown.setdefault((path, m.group(0)), SHOWN[m.group(1)])
        for _, _, _, name in lists(template):
            for declared_in, body in declarations(file, name) if name else []:
                cells(declared_in, body)
    # What a component is handed, its parent reads.
    handed = re.search(r'\boptions = input\b', text) is not None
    for offer, of in OFFERED.items():
        m = re.search(r'\b' + offer, text)
        if m is None or (handed and not offer.startswith(('facade', 'fiscal'))) or not kinds.isdisjoint(of):
            continue
        print(f'live-reload: FAIL — {file} offers {m.group(0).removesuffix("(")} and never names {" or ".join(of)} '
              f'in a reloadOn (or a liveRecord\'s readsAgainOn): changed elsewhere, it is offered as first read')
    for offer, (read, of) in READ.items():
        m = re.search(r'\b' + offer, text)
        if m is None or not re.search(read, text) or not kinds.isdisjoint(of):
            continue
        print(f'live-reload: FAIL — {file} offers {m.group(0)} and never names {" or ".join(of)} '
              f'in a reloadOn (or a liveRecord\'s readsAgainOn): changed elsewhere, it is offered as first read')
    # The same choices read with the options, by the component itself or by the feature's form function it builds from.
    drawn = {} if handed else {m.group(0): m.group(1) for m in re.finditer(r'\boptions\(\)[?!]?\.(' + '|'.join(OPTIONS) + r')\b', text)}
    for expression, offered in drawn.items():
        if kinds.isdisjoint(OPTIONS[offered]):
            print(f'live-reload: FAIL — {file} offers {expression} and never names {" or ".join(OPTIONS[offered])} '
                  f'in a reloadOn (or a liveRecord\'s readsAgainOn): changed elsewhere, it is offered as first read')
    for beside in [] if handed else re.findall(r"from\s+'(\./[\w/-]+-forms)'", text):
        path = os.path.normpath(os.path.join(os.path.dirname(file), beside + '.ts'))
        try:
            with open(path, encoding='utf-8') as handle:
                forms = handle.read()
        except OSError:
            continue
        for name, body in re.findall(r'(?ms)^export function (\w+)\((.*?)^\}', forms):
            if not re.search(r'\b' + name + r'\(', text):
                continue
            for offered in sorted(set(re.findall(r'\boptions\.(' + '|'.join(OPTIONS) + r')\b', body))):
                if kinds.isdisjoint(OPTIONS[offered]):
                    print(f'live-reload: FAIL — {file} offers options.{offered} through {name}() and never names '
                          f'{" or ".join(OPTIONS[offered])} in a reloadOn (or a liveRecord\'s readsAgainOn): changed '
                          f'elsewhere, it is offered as first read')
    for (path, expression), kind in sorted(shown.items()):
        columns += 1
        if kind not in kinds:
            # A descriptor's own file names the component drawing it, whose reads are the ones to widen.
            by = '' if path == file or path.endswith('.html') else f' of {file}'
            print(f'live-reload: FAIL — {path} shows {expression} and never names {kind} in a reloadOn (or a '
                  f'liveRecord\'s readsAgainOn){by}: renamed elsewhere, it stays as first read')
print(f'COLUMNS {columns}')
PY
)
columns=$(sed -n 's/^COLUMNS //p' <<<"$columns_out")
if [[ -z "$columns" ]]; then
  echo "live-reload: FAIL — the columns could not be read"
  status=1
fi
if grep -v '^COLUMNS ' <<<"$columns_out"; then status=1; fi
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
