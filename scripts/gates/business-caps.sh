#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A number a business could want otherwise is a parameter or a setting, never a constant (docs/SPEC.md § 7, everything
# parametrized). Every `const int` in api/src is named in business-caps.allowed with its class: `kept <why>` (a standard,
# a format, a technical chunk, a typo guard, a setting's own range, the demo's data) or `moving <where it goes>`, a cap
# on its way to a parameter, under a ceiling that only comes down. A constant named as a text's length or a decimal
# scale (`NAME_MAX`, `*_LENGTH`, `*_DECIMALS`, `*SCALE`, `*_BYTES`, a version) is the column's or the format's, one named
# `*_RANK` only orders, and neither is read; a bare `MAX` says nothing of what it bounds and is. A new constant reds until
# it is classified; an entry naming no constant reds; a floor reds when api/src is no longer read. A number written in
# place is not a constant: a list's own maximum is list-limits.sh's to hold.
# Usage: business-caps.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
FLOOR=${BUSINESS_CAPS_FLOOR:-96}
CEILING=${BUSINESS_CAPS_CEILING:-5}

cd "$root" && FLOOR=$FLOOR CEILING=$CEILING python3 -I - <<'PY'
import glob, os, re, sys

floor, ceiling = int(os.environ['FLOOR']), int(os.environ['CEILING'])
listed = 'scripts/gates/business-caps.allowed'
lengths = re.compile(r'(_DECIMALS|SCALE|_BYTES|LENGTH|_RANK|^VERSION|_VERSION'
                     r'|(NAME|TEXT|LABEL|DESCRIPTION|NOTES?|REASON|REFERENCE|CODE|MENTION|ACCOUNT|PAYEE|BANK|NUMBER'
                     r'|SECTION|GROUP|LINE|CITY|EMAIL|WEBSITE|TAB|FIELD|PARAMS|DETAILS)_MAX)$')
declared = re.compile(r'^\s*(?:(?:public|protected|private|final)\s+)*const\s+int\s+([A-Z][A-Z0-9_]*)\s*=')
found = {}
for path in sorted(glob.glob('api/src/**/*.php', recursive=True)):
    cls = os.path.basename(path)[:-4]
    for number, line in enumerate(open(path, encoding='utf-8'), 1):
        m = declared.match(line)
        if m and not lengths.search(m.group(1)):
            found.setdefault(f'{cls}::{m.group(1)}', f'{path}:{number}')

problems, kept, moving = [], 0, 0
entries = {}
if not os.path.isfile(listed):
    problems.append(f'{listed} is missing')
else:
    for number, line in enumerate(open(listed, encoding='utf-8'), 1):
        line = line.strip()
        if not line or line.startswith('#'):
            continue
        parts = line.split(None, 2)
        if len(parts) < 3 or parts[1] not in ('kept', 'moving') or not parts[2].strip():
            problems.append(f'{listed}:{number} reads « <Class::NAME> kept|moving <why> »: {line}')
            continue
        if parts[0] in entries:
            problems.append(f'{listed}:{number} names {parts[0]} twice')
        entries[parts[0]] = parts[1]

for name, where in sorted(found.items()):
    state = entries.get(name)
    if state is None:
        problems.append(f'{where} {name} is classified nowhere: a parameter or a setting if a business could want it otherwise, else a « kept » line with why')
    elif state == 'kept':
        kept += 1
    else:
        moving += 1
for name in sorted(set(entries) - set(found)):
    problems.append(f'{listed} names {name}, which api/src declares nowhere: remove its line')
if moving > ceiling:
    problems.append(f'{moving} caps moving, above the ceiling of {ceiling}: a cap moves to a parameter, never back to a constant')
if len(found) < floor:
    problems.append(f'found {len(found)} constants in api/src, fewer than the floor of {floor}: the source is no longer read')
if problems:
    print(f'business-caps: FAIL — {len(problems)} problem(s):')
    for problem in problems:
        print(f'  {problem}')
    sys.exit(1)
print(f'business-caps: OK — {len(found)} constants: {kept} kept with their reason, {moving} caps moving (ceiling {ceiling})')
PY
