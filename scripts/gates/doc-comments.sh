#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A doc comment sits right above what it describes. Two of them one after the other mean a declaration was slipped
# between a comment and its subject, which then describes the wrong thing, or that one subject has two, of which PHP and
# the tools read only the last: its `@param` or its sentence is lost. No `*/` is followed, on the next line, by another
# `/**` in api/src, api/tests, api/migrations, web/src or web/e2e: the first is moved above its own subject or merged
# into the second. A comment apart from the next by a blank line (a file's header) is left alone. A folder with no file
# to read reds, and a floor when the sources are no longer read.
# Usage: doc-comments.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
FLOOR=${DOC_COMMENTS_FLOOR:-20000}

cd "$root" && FLOOR=$FLOOR python3 -I - <<'PY'
import glob, os, re, sys

floor = int(os.environ['FLOOR'])
folders = [('api/src', 'php'), ('api/tests', 'php'), ('api/migrations', 'php'), ('web/src', 'ts'), ('web/e2e', 'ts')]
stacked = re.compile(r'\*/[ \t]*\r?\n[ \t]*/\*\*')
problems, comments = [], 0

for folder, kind in folders:
    # What is generated is not ours to order.
    paths = sorted(glob.glob(f'{folder}/**/*.{kind}', recursive=True))
    if not paths:
        problems.append(f'found no .{kind} file in {folder}')
    for path in paths:
        if path.startswith('web/src/app/api/'):
            continue
        with open(path, encoding='utf-8') as file:
            src = file.read()
        comments += src.count('/**')
        for match in stacked.finditer(src):
            line = src.count('\n', 0, match.end()) + 1
            problems.append(f'{path}:{line} opens a doc comment right under another one')

if comments < floor:
    problems.append(f'found {comments} doc comments, fewer than the floor of {floor}: the sources are no longer read')
if problems:
    print(f'doc-comments: FAIL — {len(problems)} doc comment(s) away from what they describe (move the first above its subject, or merge the two):')
    for problem in problems:
        print(f'  {problem}')
    sys.exit(1)
print(f'doc-comments: OK — each of {comments} doc comments stands alone above what it describes')
PY
