#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The English sentence an API refusal carries (`detail`, a violation's `message`) says it to whoever reads the API
# without a screen; it is reworded, and one day translated. The web tells a refusal by its reason (`refusalsIn`) or its
# declared `{error}` code, never by a piece of that sentence: four adapters read a token off the front of `detail`, and a
# refusal reworded there would have been said as another one, with nothing to red.
# In web/src/app and the browser tests' helpers, no `detail` is searched or cut (startsWith, includes, indexOf, match,
# search, split, slice, substring, replace, a regular expression's test or exec) and no `message` is searched, unless the
# line or the one above says `prose-read: <why>`. A comment is not code, nor is a spec, which writes such bodies.
# A sentence handed to another name first escapes it. A floor of files read reds a gate gone blind.
# Usage: refusal-prose-read.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
[[ -d "$root/web/src/app" ]] || { echo "refusal-prose-read: FAIL — found no web/src/app under $root"; exit 1; }
PROSE_READ_ROOT=$root PROSE_READ_FLOOR=${PROSE_READ_FLOOR:-740} python3 - <<'PY'
import os
import re
import sys
from pathlib import Path

root = Path(os.environ['PROSE_READ_ROOT'])
floor = int(os.environ['PROSE_READ_FLOOR'])
SEARCHED = r'startsWith|endsWith|includes|indexOf|match|matchAll|search'
CUT = r'split|slice|substring|replace|replaceAll|charAt|at'
# The value may be wrapped before the call: `(detail as string).startsWith(`, `detail?.trim().split(`.
AFTER = r'\b(?:\s+as\s+string\s*\))?\s*[?!]?\s*(?:\.\s*(?:trim|toLowerCase|toString)\(\)\s*)?\??\.\s*'
READ = re.compile(
    rf'\bdetail{AFTER}(?:{SEARCHED}|{CUT})\s*\('
    rf'|\bmessage{AFTER}(?:{SEARCHED})\s*\('
    r'|\.(?:test|exec)\(\s*(?:[\w?.]+\.)?(?:detail|message)\b'
)
SAID = re.compile(r'prose-read:\s*\S')

files = [path for path in sorted((root / 'web/src/app').rglob('*.ts')) if not path.name.endswith('.spec.ts')]
for folder in sorted((root / 'web').glob('e2e*')):
    files += [path for path in sorted(folder.rglob('*.ts')) if not path.name.endswith('.spec.ts')]


def blanked(source: str) -> str:
    """The code with its comments blanked, every line and column kept."""
    keep = lambda found: re.sub(r'[^\n]', ' ', found.group(0)) if found.group(0)[0] == '/' else found.group(0)
    return re.sub(r"/\*.*?\*/|//[^\n]*|'(?:\\.|[^'\\\n])*'|\"(?:\\.|[^\"\\\n])*\"", keep, source, flags=re.S)


problems = []
for path in files:
    source = path.read_text(encoding='utf-8')
    if 'detail' not in source and 'message' not in source:
        continue
    lines = source.split('\n')
    code = blanked(source)
    for found in READ.finditer(code):
        at = code.count('\n', 0, found.start())
        if SAID.search(lines[at]) or (at > 0 and SAID.search(lines[at - 1])):
            continue
        problems.append(f'{path.relative_to(root)}:{at + 1}: {lines[at].strip()[:110]}')

if len(files) < floor:
    print(f'refusal-prose-read: FAIL — read {len(files)} files, under the floor of {floor}: the gate looks at the wrong place')
    sys.exit(1)
if problems:
    print(f'refusal-prose-read: FAIL — {len(problems)} refusal(s) told by the words of a sentence (read its reason through refusalsIn, or its error code; or say why with prose-read: <why>):')
    print('\n'.join('  ' + problem for problem in problems))
    sys.exit(1)
print(f'refusal-prose-read: OK — {len(files)} files read, no refusal told by the words of its sentence')
PY
