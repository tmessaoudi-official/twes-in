#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A web unit case opens its page once. A page's first render on a worker costs several cases' time, and a case opening
# its page two, three or six times pays a render for each: under a loaded machine such a case outran Vitest's five
# seconds while the same case alone took under one. A case is counted when it renders a component twice or more, through
# `TestBed.createComponent` itself or through a helper of its spec that calls it (`open`, `render`, `mount`); one that
# needs two pages says why on a line of its own inside it, `// two-pages: <why>`. The cases still opening their page
# several times are held under a ceiling that only comes down: one more reds with its file and line, and one split into
# a case per page (`it.each`) lowers the ceiling here in the same change. A floor of spec files read reds a gate gone
# blind.
# Usage: one-page-per-case.sh [--root DIR] [--ceiling N] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
ceiling=99
# Three below the spec files read today: a walk reading fewer stopped somewhere.
floor=578
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --ceiling) ceiling=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "one-page-per-case: unknown argument $1"; exit 2 ;;
  esac
done
app="$root/web/src/app"
if [[ ! -d "$app" ]]; then echo "one-page-per-case: FAIL — found no web/src/app"; exit 1; fi
python3 -I - "$root" "$ceiling" "$floor" <<'PY'
import os, re, sys

root, ceiling, floor = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
app = os.path.join(root, 'web', 'src', 'app')

def closing(text, start):
    """The index just past the bracket closing the one at `start`, skipping strings, templates and comments."""
    pairs = {'(': ')', '{': '}', '[': ']'}
    stack, i, n = [], start, len(text)
    while i < n:
        c = text[i]
        if c in '\'"`':
            quote, i = c, i + 1
            while i < n and text[i] != quote:
                if text[i] == '\\':
                    i += 1
                elif quote == '`' and text.startswith('${', i):
                    i = closing(text, i + 1) - 1
                i += 1
        elif text.startswith('//', i):
            i = text.find('\n', i)
            if i < 0:
                return n
        elif text.startswith('/*', i):
            i = text.find('*/', i) + 1
            if i <= 0:
                return n
        elif c in pairs:
            stack.append(pairs[c])
        elif c in ')}]':
            if not stack or stack.pop() != c:
                return i + 1
            if not stack:
                return i + 1
        i += 1
    return n

def code_only(text):
    """The text with every string, template and comment blanked out, so only what runs is counted."""
    out, i, n = [], 0, len(text)
    while i < n:
        c = text[i]
        if c in '\'"`':
            quote, j = c, i + 1
            while j < n and text[j] != quote:
                j += 2 if text[j] == '\\' else 1
            out.append(' ' * (min(j, n - 1) - i + 1)); i = j + 1
        elif text.startswith('//', i):
            j = text.find('\n', i); j = n if j < 0 else j
            out.append(' ' * (j - i)); i = j
        elif text.startswith('/*', i):
            j = text.find('*/', i); j = n if j < 0 else j + 2
            out.append(re.sub(r'[^\n]', ' ', text[i:j])); i = j
        else:
            out.append(c); i += 1
    return ''.join(out)

HELPER = re.compile(r'(?:async\s+)?function\s+([A-Za-z_$][\w$]*)\s*(?:<[^>]*>)?\s*\(|(?:const|let)\s+([A-Za-z_$][\w$]*)\s*=\s*(?:async\s*)?\([^)]*\)\s*(?::\s*[^=]+)?=>\s*\{')
CASE = re.compile(r'(?<![\w$.])(?:it|test)(?:\.each\s*\((?:[^()]|\([^()]*\))*\))?\s*\(\s*([\'"`])')
RENDERS = 'TestBed.createComponent('

files, members = 0, []
for directory, _, names in os.walk(app):
    for name in sorted(names):
        if not name.endswith('.spec.ts'):
            continue
        path = os.path.join(directory, name)
        rel = os.path.relpath(path, root)
        with open(path, encoding='utf-8') as handle:
            text = handle.read()
        files += 1
        # The spec's own helpers that render a page, found by what their body calls.
        # A default among its parameters may hold braces of its own, so they are passed whole first; and a helper opens
        # a page through another one too, so the set grows until it stops growing. Two groups of cases may each declare one
        # under the same name: every body is kept, so whichever opens a page is read, wherever it stands in the file.
        bodies = []
        for match in HELPER.finditer(text):
            brace = text.find('{', match.end() - 1 if match.group(2) else closing(text, match.end() - 1))
            # The braces of a return type close before `>`, `[` or the body's own.
            while brace >= 0 and text[closing(text, brace):].lstrip()[:1] in ('>', '[', '{'):
                brace = text.find('{', closing(text, brace))
            if brace >= 0:
                bodies.append((match.group(1) or match.group(2), code_only(text[brace:closing(text, brace)])))
        helpers = {name for name, body in bodies if RENDERS in body}
        while helpers:
            grown = helpers | {
                name for name, body in bodies
                # A name the body declares itself is its own, not the helper's.
                if any(re.search(r'(?<![\w$.])' + re.escape(h) + r'\s*\(', body) and not re.search(r'\b(?:const|let|function)\s+' + re.escape(h) + r'\b', body) for h in helpers)
            }
            if grown == helpers:
                break
            helpers = grown
        calls = re.compile(r'(?<![\w$.])(?:' + '|'.join(re.escape(h) for h in sorted(helpers)) + r')\s*\(') if helpers else None
        for match in CASE.finditer(text):
            paren = text.rfind('(', 0, match.start(1))
            body = text[paren:closing(text, paren)]
            code = code_only(body)
            renders = code.count(RENDERS) + (len(calls.findall(code)) if calls else 0)
            if renders < 2 or re.search(r'^\s*// two-pages: \S', body, re.M):
                continue
            line = text.count('\n', 0, match.start()) + 1
            members.append(f'{rel}:{line} renders its page {renders} times')

problems = []
if files < floor:
    problems.append(f'read {files} spec files, fewer than the floor of {floor}: the walk stopped reading')
count = len(members)
if count > ceiling:
    problems.append(f'{count} cases open their page more than once, over the ceiling of {ceiling}: one page per case (it.each), or say why on a line inside it, // two-pages: <why>')
    problems.extend(members)
elif count < ceiling:
    problems.append(f'{count} cases open their page more than once, under the ceiling of {ceiling}: lower the ceiling in scripts/gates/one-page-per-case.sh to {count}')
if problems:
    print(f'one-page-per-case: FAIL — {len(problems)} problem(s):')
    for problem in problems:
        print(f'  {problem}')
    sys.exit(1)
print(f'one-page-per-case: OK — {files} spec files read, {count} cases still open their page more than once, the ceiling')
PY
