#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What one list gains, every list of its kind is judged for: only the invoices list
# had a selection among 27, and nothing asked the others. Every list a template draws (`<app-data-list>`) offers, or
# says below why it does not, five things: selection, bulk actions (an `appDataListSelection` template), row actions
# (its descriptor's `actions`), import (a link to `/imports/…`) and export (`<app-list-export>`); the last two belong
# to the page, the first three to each list on it. A button drawn in a cell is not a row action and reds: it asks
# nothing, folds nowhere and reaches no other surface, which is how « Comptes » once passed with text buttons.
#
# A list is keyed `<template path under web/src/app>#<the descriptor it is given>`, `()` dropped and an `@if (x; as y)`
# alias read as `x`. Its descriptor is read from the component beside the template, following what it names into the
# feature's own files (never `shared/`), three levels deep; a descriptor that cannot be read reds, since nothing could
# then be judged. A list whose descriptor is chosen at run time (the watch page's, one per subject) is judged on all
# of them at once. Red too on an aspect with neither, on a reason left for an aspect that is offered, and on a reason
# naming no list.
#
# Each list also says what it holds before it holds anything: an `[empty]` state (`EmptyState`: an icon, a title, the
# list's own create action), or a reason below; a state drawn with no action of its own (`empty-action`) says why too. A new company sees only empty lists, and a bare « Aucun … » left it
# with no way to the first record. The retired `emptyKey` reds wherever it is written, and fewer lists drawing an empty
# state than the floor red too, so a list losing its own is seen. Usage: list-stances.sh [--root DIR] [--stances FILE]
# [--empty-floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
stances_file=
# Every list drawn today, 33, says what it holds when empty.
empty_floor=33
while (($#)); do
  case "$1" in
    --root) root=$2; shift 2 ;;
    --stances) stances_file=$2; shift 2 ;;
    --empty-floor) empty_floor=$2; shift 2 ;;
    *) echo "list-stances: unknown argument $1"; exit 2 ;;
  esac
done
# One line per aspect not offered: `<key>|<aspect>=<reason>`, the reason written out or named from the list in the
# Python below. A reason that waits for something to be built names its row (`plan row S5.27d`, any plan's;
# `first-client plan row 66`, that plan's; `row 334`, the spec's own table), which is held open: once it closes, the line
# is offered or says a reason of its own.
read -r -d '' STANCES <<'EOF'
activity/activity-page|import=the journal is evidence of what was done, never typed in
activity/activity-page#list|bulk=ruled-list
activity/activity-page#list|row-actions=ruled-list
activity/activity-page#list|selection=ruled-list
activity/activity-page#list|empty-action=a journal of what was done: nothing is created here
company/custom-fields-page|export=ruled-list
company/custom-fields-page|import=ruled-import
company/custom-fields-page#list|bulk=ruled-list
company/custom-fields-page#list|selection=ruled-list
company/establishments-page|export=ruled-list
company/establishments-page|import=ruled-import
company/establishments-page#list|bulk=ruled-list
company/establishments-page#list|selection=ruled-list
company/members-page|export=ruled-list
company/members-page|import=ruled to go through a dry-run preview, since each invitation is mailed; not built here yet: plan row S5.27
company/members-page#list|bulk=ruled-list
company/members-page#list|selection=ruled-list
company/members-page#list|empty-action=never empty, whoever reads it is a member; inviting is the form beside the list
company/numbering-page|export=ruled-list
company/numbering-page|import=ruled for a series that has issued nothing, since its numbers are gapless and given at issue; not built here yet: plan row S5.27
company/numbering-page#list|bulk=ruled-list
company/numbering-page#list|selection=ruled-list
company/numbering-page#list|empty-action=a series is opened by the first document of its kind in an establishment, never by hand
customers/customer-groups-page|export=ruled-list
customers/customer-groups-page|import=ruled-import
customers/customer-groups-page#list|bulk=ruled-list
customers/customer-groups-page#list|selection=ruled-list
customers/customer-page|export=ruled-list
customers/customer-page|import=ruled-import
customers/customer-page#contactList|bulk=ruled-list
customers/customer-page#contactList|selection=ruled-list
customers/customers-page#list|row-actions=row-260
delivery-notes/delivery-notes-page|import=foreign-documents
delivery-notes/delivery-notes-page#list|row-actions=row-260
expenses/expense-categories-page|export=ruled-list
expenses/expense-categories-page|import=ruled-import
expenses/expense-categories-page#list|bulk=ruled-list
expenses/expense-categories-page#list|selection=ruled-list
expenses/expenses-page|import=ruled-import
expenses/expenses-page#list|bulk=ruled-list
expenses/expenses-page#list|row-actions=row-260
expenses/expenses-page#list|selection=ruled-list
fiscal/fiscal-taxes-page|export=ruled-list
fiscal/fiscal-taxes-page|import=taxes-by-code
fiscal/fiscal-taxes-page#list|bulk=taxes-by-code
fiscal/fiscal-taxes-page#list|selection=taxes-by-code
fiscal/fiscal-taxes-page#regimeList|bulk=taxes-by-code
fiscal/fiscal-taxes-page#regimeList|row-actions=ruled-list
fiscal/fiscal-taxes-page#regimeList|selection=taxes-by-code
fiscal/fiscal-taxes-page#regimeList|empty-action=the regimes are the country preset's, never created by a company
fiscal/fiscal-units-page|export=ruled-list
fiscal/fiscal-units-page|import=ruled-import
fiscal/fiscal-units-page#list|bulk=ruled-list
fiscal/fiscal-units-page#list|selection=ruled-list
inventory/stock-locations-page|export=ruled-list
inventory/stock-locations-page|import=ruled to come with the stock plan drawn from a file, places alone; not built here yet: first-client plan row 66
inventory/stock-locations-page#list|bulk=ruled-list
inventory/stock-locations-page#list|selection=ruled-list
inventory/stock-movements-page|import=ruled-import
inventory/stock-movements-page#list|bulk=ruled-list
inventory/stock-movements-page#list|selection=ruled-list
inventory/stock-movements-page#list|empty-action=a movement is made by receiving, selling or moving stock, on the stock page and the documents
inventory/stock-valuation-page|import=a valuation is worked out from the stock and its costs, never typed in
inventory/stock-valuation-page#list|bulk=a line is a figure worked out, with nothing to do to several at once
inventory/stock-valuation-page#list|row-actions=a line is a figure worked out from the stock, acted on through the product and its receipts
inventory/stock-valuation-page#list|selection=a line is a figure worked out, with nothing to do to several at once
inventory/stock-valuation-page#list|empty-action=stock is valued once it comes in, on the stock page
inventory/stock-page#list|bulk=ruled-list
inventory/stock-page#list|selection=ruled-list
invoices/invoices-page|import=foreign-documents
invoices/invoices-page#list|row-actions=row-260
invoices/portfolio/portfolio-page|export=ruled-list
invoices/portfolio/portfolio-page|import=ruled a design question, put to the developer before anything is built: plan row S5.27
invoices/portfolio/portfolio-page#list|bulk=ruled-list
invoices/portfolio/portfolio-page#list|row-actions=ruled-list
invoices/portfolio/portfolio-page#list|selection=ruled-list
invoices/portfolio/portfolio-page#list|empty-action=a cheque or a bill is recorded with the payment it settles, on the invoice
platform/platform-page|export=ruled-list
platform/platform-page|import=ruled to go through a dry-run preview, since a company's signing key is made with it; not built here yet: plan row S5.27
platform/platform-page#accountsList|bulk=ruled-list
platform/platform-page#accountsList|selection=ruled-list
platform/platform-page#accountsList|empty-action=an account is made by its own sign-up or an accepted invitation, never by the operator
platform/platform-page#companiesList|bulk=ruled-list
platform/platform-page#companiesList|selection=ruled-list
price-lists/price-lists-page|export=ruled-list
price-lists/price-lists-page|import=ruled-import
price-lists/price-lists-page#list|bulk=ruled-list
price-lists/price-lists-page#list|selection=ruled-list
products/products-page#list|row-actions=row-260
purchases/purchases-page|export=ruled-list
purchases/purchases-page|import=ruled-import
purchases/purchases-page#list|bulk=ruled-list
purchases/purchases-page#list|row-actions=row-260
purchases/purchases-page#list|selection=ruled-list
quotes/quotes-page|export=ruled-list
quotes/quotes-page|import=foreign-documents
quotes/quotes-page#list|bulk=ruled-list
quotes/quotes-page#list|row-actions=row-260
quotes/quotes-page#list|selection=ruled-list
recently-deleted/recently-deleted-page|export=whether the bin gives a file waits for an answer: plan row S5.93
recently-deleted/recently-deleted-page|import=what is here was taken away by a delete, a merge or an undone import, never typed in
recently-deleted/recently-deleted-page#list|bulk=each removal is put back on its own, so its toast says what came back or why not
recently-deleted/recently-deleted-page#list|selection=each removal is put back on its own, so its toast says what came back or why not
recently-deleted/recently-deleted-page#list|empty-action=a removal arrives from a delete, a merge or an undone import on its own screen
recurring-expenses/recurring-expenses-page|export=ruled-list
recurring-expenses/recurring-expenses-page|import=ruled-import
recurring-expenses/recurring-expenses-page#list|bulk=ruled-list
recurring-expenses/recurring-expenses-page#list|selection=ruled-list
recurring-expenses/recurring-expenses-page#list|empty-action=made from an expense's « Rendre récurrente », which the empty title names
recurring/recurring-page|export=ruled-list
recurring/recurring-page|import=ruled-import
recurring/recurring-page#list|bulk=ruled-list
recurring/recurring-page#list|selection=ruled-list
recurring/recurring-page#list|empty-action=made from an invoice's « Rendre récurrente » in « ⋮ », which the empty title names
texts/texts-page|export=a text is worded one at a time, beside its original, in the dialog its row opens
texts/texts-page|import=a text is worded one at a time, beside its original, in the dialog its row opens
texts/texts-page#list|bulk=a text is worded one at a time, beside its original, in the dialog its row opens
texts/texts-page#list|selection=a text is worded one at a time, beside its original, in the dialog its row opens
texts/texts-page#list|empty-action=the texts are the release's, worded otherwise here, never created
vendors/vendors-page#list|row-actions=row-260
watch/watch-subject-page|export=ruled-list
watch/watch-subject-page|import=what is watched is worked out from the records, never typed in
watch/watch-subject-page#list|bulk=ruled-list
watch/watch-subject-page#list|selection=ruled-list
watch/watch-subject-page#list|empty-action=what is watched is computed from the records, nothing is created here
EOF
[[ -n "$stances_file" ]] && STANCES=$(cat "$stances_file")
export STANCES
export EMPTY_FLOOR=$empty_floor
cd "$root" && python3 -I - <<'PY'
import glob, os, re, subprocess, sys

REASONS = {
    'ruled-list': 'ruled to be offered as the list × action matrix marks it, not built here yet: plan row S5.27d',
    'ruled-import': 'ruled to be offered as the list × action matrix marks it, not built here yet: plan row S5.27',
    'foreign-documents': 'a document another system issued enters no series, no chain and no PDF: what is owed comes in as an opening balance instead',
    'taxes-by-code': 'ruled: imported matched by code, the selected archived or restored together; not built here yet: row 334',
    'row-260': 'ruled: every action of a record reachable from its list row; not built here yet: row 260',
}
ASPECTS_OF_LIST = ('selection', 'bulk', 'row-actions', 'empty')
ASPECTS_OF_PAGE = ('import', 'export')
APP = 'web/src/app/'


def read(path):
    with open(path, encoding='utf-8') as handle:
        return handle.read()


def balanced(text, start):
    """The declaration from `start`: a function to its body's closing brace, anything else to its `;` at depth 0."""
    head = re.match(r'(?:export\s+)?(?:async\s+)?function\b', text[start:])
    depth = 0
    for index in range(start, len(text)):
        char = text[index]
        if char in '([{':
            depth += 1
        elif char in ')]}':
            depth -= 1
            if head and char == '}' and depth == 0:
                return text[start:index + 1]
        elif char == ';' and depth == 0 and not head:
            return text[start:index]
    return text[start:]


def imported(path, text):
    """The names a file takes from the feature's own files, each with the file it comes from."""
    names = {}
    for listed, module in re.findall(r"import\s*(?:type\s*)?\{([^}]*)\}\s*from\s*'(\.{1,2}/[^']+)'", text):
        target = os.path.normpath(os.path.join(os.path.dirname(path), module + '.ts'))
        if target.startswith(APP + 'shared/') or not os.path.isfile(target):
            continue
        for name in listed.split(','):
            name = name.strip().split(' as ')[-1].strip()
            if name:
                names[name] = target
    return names


DECLARED = r'(?m)(?:^|(?<=[{;]))[ \t]*(?:export\s+)?(?:(?:protected|private|public)\s+)?(?:readonly\s+)?(?:const\s+|(?:async\s+)?function\s+)?'


def descriptor(path, name, depth=0):
    """What `name` is declared as in `path`, with every declaration it names in the feature's files after it."""
    text = read(path)
    found = re.search(DECLARED + re.escape(name) + r'\b\s*[:=(<]', text)
    if not found:
        return ''
    body = balanced(text, found.start() + len(found.group(0)) - len(found.group(0).lstrip()))
    if depth >= 3:
        return body
    for other, target in imported(path, text).items():
        if re.search(r'\b' + re.escape(other) + r'\b', body):
            body += '\n' + descriptor(target, other, depth + 1)
    for other in set(re.findall(r'\b[A-Za-z_]\w*\b', body)) - {name}:
        if re.search(r'(?m)^(?:export\s+)?(?:const|(?:async\s+)?function)\s+' + re.escape(other) + r'\b', text):
            body += '\n' + descriptor(path, other, depth + 1)
    return body


def table_state(path, wanted):
    """The state of the row `wanted` in a file's tables (`| id | step | size | state | …`), or None."""
    if not os.path.isfile(path):
        return None
    for line in read(path).splitlines():
        cells = re.split(r'(?<!\\)\|', line)  # a `\|` inside a cell is that cell's text
        if len(cells) > 5 and cells[1].strip() == wanted:
            return cells[4].strip()
    return None


def closed_rows(reason):
    """The rows a reason waits on that are no longer open, or that nothing holds."""
    for wanted in re.findall(r'\brow (S[0-9]+\.[0-9a-z-]+|[0-9]+)\b', reason):
        if wanted.startswith('S'):
            paths = sorted(glob.glob('docs/plans/*.plan.md'))
        else:
            named = re.search(r'\b([a-z-]+) plan row ' + wanted + r'\b', reason)
            paths = [f'docs/plans/{named.group(1)}.plan.md' if named else 'docs/SPEC.md']
        states = [state for state in (table_state(path, wanted) for path in paths) if state is not None]
        if not states or all(state in ('done', 'dropped') for state in states):
            yield wanted


templates = subprocess.run(['git', 'ls-files', '--', APP + '*.html'], capture_output=True, text=True, check=True).stdout.split()
offered = {}
unread = []
drawn = []
retired = []
pages = set()
for template in templates:
    text = read(template)
    tags = list(re.finditer(r'<app-data-list\b(.*?)/?>', text, re.S))
    if not tags:
        continue
    page = template[len(APP):-len('.html')]
    component = template[:-len('.html')] + '.ts'
    pages.add(page)
    aliases = dict((alias, source) for source, alias in re.findall(r'@if\s*\(\s*([\w.]+)\(\)\s*;\s*as\s+(\w+)\s*\)', text))
    for tag in tags:
        bound = re.search(r'\[descriptor\]="([^"]+)"', tag.group(1))
        expression = bound.group(1) if bound else ''
        head = expression.split('.')[0].removesuffix('()')
        name = aliases.get(head, head)
        key = f'{page}#{expression.split(".")[-1].removesuffix("()") if head in aliases else name}'
        closing = text.find('</app-data-list>', tag.end())
        inner = text[tag.end():closing] if closing != -1 and not tag.group(0).endswith('/>') else ''
        if re.search(r'\bemptyKey\b', tag.group(1)):
            retired.append(key)
        body = descriptor(component, name) if name and os.path.isfile(component) else ''
        if not re.search(r'\bid\s*:', body):  # every descriptor names its list's id; without one it was not reached
            unread.append(key)
            continue
        cells = ''.join(re.findall(r'<ng-template\s+appDataListCell\b.*?</ng-template>', inner, re.S))
        offered[f'{key}|selection'] = bool(re.search(r'\[\(selected\)\]|\(selectedChange\)', tag.group(1)) or re.search(r'\bselection\s*:', body))
        offered[f'{key}|bulk'] = 'appDataListSelection' in inner
        # Row actions are what the descriptor declares; a control drawn in a cell is none of them, and reds below.
        offered[f'{key}|row-actions'] = bool(re.search(r'\bactions\s*:\s*(\[(?!\s*\])|onRows\()', body))
        offered[f'{key}|empty'] = bool(re.search(r'\[empty\]\s*=\s*"[^"]+"', tag.group(1)))
        bound_empty = re.search(r'\[empty\]\s*=\s*"([^"]+)"', tag.group(1))
        if bound_empty:
            # The state's own create action: read from the binding as written and from what it names beside the template.
            empty_head = re.match(r'\s*([A-Za-z_]\w*)', bound_empty.group(1))
            empty_name = aliases.get(empty_head.group(1), empty_head.group(1)) if empty_head else ''
            empty_body = bound_empty.group(1) + '\n' + (descriptor(component, empty_name) if empty_name and os.path.isfile(component) else '')
            offered[f'{key}|empty-action'] = bool(re.search(r'\baction\s*:', empty_body))
        if re.search(r'<button\b|<a\s[^>]*\bmat-[\w-]*button\b|\(click\)', cells):
            drawn.append(key)
    offered[f'{page}|import'] = 'routerLink="/imports/' in text
    offered[f'{page}|export'] = '<app-list-export' in text

status = 0
if not pages:
    print('list-stances: FAIL — no template draws a list: the gate would pass over nothing')
    sys.exit(1)
for key in unread:
    print(f'list-stances: FAIL — {key}: its descriptor could not be read, so no stance can be judged')
    status = 1
for key in drawn:
    print(f'list-stances: FAIL — {key}: a cell draws a button; declare it in the descriptor\'s actions, which ask, fold and reach every surface')
    status = 1
for key in retired:
    print(f'list-stances: FAIL — {key}: emptyKey is retired; give the list an [empty] state, its icon, title and own create action')
    status = 1
empties = sum(1 for aspect_key, has in offered.items() if has and aspect_key.endswith('|empty'))
floor = int(os.environ['EMPTY_FLOOR'])
if empties < floor:
    print(f'list-stances: FAIL — {empties} lists draw an empty state, below the floor of {floor}: a list lost its own')
    status = 1

reasons = {}
for line in os.environ.get('STANCES', '').splitlines():
    if not line.strip():
        continue
    aspect_key, _, reason = line.partition('=')
    aspect_key, reason = aspect_key.strip(), reason.strip()
    if reason not in REASONS and re.fullmatch(r'[a-z]+(?:-[a-z0-9]+)+', reason):
        print(f'list-stances: FAIL — {aspect_key} gives « {reason} », which names no reason: say why it is not offered, or name the open row that builds it')
        status = 1
    reasons[aspect_key] = REASONS.get(reason, reason)
for aspect_key, reason in sorted(reasons.items()):
    if aspect_key not in offered:
        if aspect_key.split('|')[0] not in unread:
            print(f'list-stances: FAIL — {aspect_key} names no list')
            status = 1
    elif not reason:
        print(f'list-stances: FAIL — {aspect_key} has an empty reason')
        status = 1
    elif offered.get(aspect_key):
        print(f'list-stances: FAIL — {aspect_key} is listed with a reason but offered: remove its line')
        status = 1
    for row in closed_rows(reason):
        print(f'list-stances: FAIL — {aspect_key} waits on row {row}, which is not open: offer it, or say why it is not')
        status = 1
for aspect_key, has in sorted(offered.items()):
    if not has and aspect_key not in reasons:
        print(f'list-stances: FAIL — {aspect_key} is neither offered nor given a reason')
        status = 1
if status:
    sys.exit(1)
lists = len({key.split('|')[0] for key in offered if '#' in key})
print(f'list-stances: OK — {lists} lists on {len(pages)} pages, {empties} with an empty state: {sum(offered.values())} offered, {len(reasons)} not, each with its reason')
PY
