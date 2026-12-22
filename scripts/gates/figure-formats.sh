#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A figure, a percentage, a file's size or a day is written one way, the reader's: `FormatFacade` and its pipes
# (web/src/app/shared/i18n/format-pipes.ts, `| amount`, `| quantity`, `| rate`, `| day`, `| moment`; `| fileSize` in
# shared/files). A screen writing one by hand shows « 19.500 % » or « 12 KB » where the page beside it says « 19,5 % » or
# « 12 Ko », and an arrow between two values points backwards in Arabic. Refused in the web's sources:
#   - a percent sign or a size's unit written after a value (`{{ rate }} %`, `${size} KB`);
#   - zeros cut or a point turned into a comma by hand (`replace(/0+$/, '')`, `replace('.', ',')`): `plainDecimal` and
#     `decimalsOf` read a decimal as typed, the pipes write one as read;
#   - an arrow written between two values: it is a word of the sentence, so its text says it in each language;
#   - the day taken from `new Date().toISOString()`, which is Greenwich's: `todayIn(<the company's timezone>)`.
# A line saying `figure-kept: <why>` on the line or the one above keeps one: a value compared or computed, never shown.
# Specs and the generated API types are not read, nor shared/i18n/format.ts, which is where the ways are written.
# Usage: figure-formats.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# The figures the sources write through the pipes today, less some: losing a feature's templates, or the pipes' names, reds.
floor=300
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "figure-formats: unknown argument $1" >&2; exit 2 ;;
  esac
done
[[ -d "$root/web/src/app" ]] || { echo "figure-formats: FAIL — found no web/src/app under $root"; exit 1; }

python3 - "$root" "$floor" <<'PY'
import pathlib, re, sys

root, floor = pathlib.Path(sys.argv[1]), int(sys.argv[2])
app = root / 'web/src/app'
value = r'(?:\}\}|\$\{[^{}]*\})(?:</bdi>)?'
gap = r'(?:\s|&nbsp;|&#160;|\\u00a0|\\u202f)*'
rules = [
    (re.compile(value + gap + r'%(?![\w{])'), 'a percent sign written after a value: `| rate`'),
    (re.compile(value + gap + r'(?:[KMGkmg][Bo]|octets|bytes)\b'), 'a size written by hand: `| fileSize`'),
    (re.compile(r'replace\(\s*/[^/\n]*0[+*]\$[^/\n]*/'), 'zeros cut by hand: `plainDecimal`, `decimalsOf`, or a pipe where it is shown'),
    (re.compile(r'''replace(?:All)?\(\s*(?:['"]\.['"]|/\\\./g?)\s*,\s*['"],['"]'''), 'a decimal comma written by hand: a pipe'),
    (re.compile(value + r'\s*(?:[→←]|&[lr]arr;)\s*(?:<bdi>)?(?:\{\{|\$\{)'), 'an arrow between two values: a text of its own in each language'),
    (re.compile(r'new Date\(\)\s*\.toISOString\(\)\s*\.(?:slice|substring|substr|split)\('), "Greenwich's day, not the company's: `todayIn`"),
]
shown = re.compile(r'\|\s*(?:amount|quantity|rate|fileSize|day|moment|measure|signed)\b')
said = re.compile(r'figure-kept:\s*\S')

problems, found = [], 0
for source in sorted([*app.rglob('*.html'), *app.rglob('*.ts')]):
    rel = source.relative_to(root).as_posix()
    if rel.endswith(('.spec.ts', 'shared/i18n/format.ts')) or rel.startswith('web/src/app/api/'):
        continue
    text = source.read_text(encoding='utf-8')
    lines = text.split('\n')
    found += len(shown.findall(text))
    for pattern, why in rules:
        for m in pattern.finditer(text):
            n = text.count('\n', 0, m.start()) + 1
            if not said.search('\n'.join(lines[max(n - 2, 0):n])):
                problems.append(f'  {rel}:{n} {why}')

if problems:
    print(f'figure-formats: FAIL — {len(problems)} figure written by hand instead of through the reader\'s formats:')
    print('\n'.join(problems))
    sys.exit(1)
if found < floor:
    print(f'figure-formats: FAIL — {found} figure through the pipes, fewer than the {floor} expected: the reading broke')
    sys.exit(1)
print(f'figure-formats: OK — {found} figure through the pipes, none written by hand')
PY
