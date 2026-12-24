#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A failure caught and dropped is said nowhere: a choice the next reload forgets, a phone still lent, a draft not kept.
# Every catch in the web's sources that does nothing (a `catch {}` or `catch (e) {}` holding only comments, a
# `.catch(() => {})`, a `then`'s second answer) or only hands back a value the failure has no part in (`return null;`,
# `return [];`, `.catch(() => false)`) says why its failure may stay unsaid, with
# `failure-kept: <why>` in its body, on its line or on the line above: a read with a fallback (words, a list beside the
# page), a browser call that may decline (storage, a wake lock, a video), a tab closing. A write whose failure matters
# says it in its own words instead, through `Feedback`, and its catch then does something. Specs and the generated API
# types are not read.
# Usage: empty-catches.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# The catches of this kind the sources hold today, less a few: losing a whole file's worth reds.
floor=105
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "empty-catches: unknown argument $1" >&2; exit 2 ;;
  esac
done
[[ -d "$root/web/src/app" ]] || { echo "empty-catches: FAIL — found no web/src/app under $root"; exit 1; }

python3 - "$root" "$floor" <<'PY'
import pathlib, re, sys

root, floor = pathlib.Path(sys.argv[1]), int(sys.argv[2])
app = root / 'web/src/app'
comment = re.compile(r'//[^\n]*|/\*.*?\*/', re.S)
block = re.compile(r'\bcatch\s*(?:\(\s*(\w+)\s*(?::[^()]*)?\))?\s*\{')
nested = r'(?:[^()]|\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))*?'
arrow = re.compile(r'\.(?:catch\(|then\(' + nested + r',)(?:\s|//[^\n]*\n)*(?:async\s*)?(?:\(\s*(\w*)[^()]*\)|(\w+))\s*=>\s*', re.S)
said = re.compile(r'failure-kept:\s*\S')



def until(text, start):
    """What an opened block or an arrow's answer holds, up to where it closes or the next argument starts."""
    depth = 0
    for i in range(start, len(text)):
        if text[i] in '{([':
            depth += 1
        elif text[i] in '})]':
            if depth == 0:
                return text[start:i]
            depth -= 1
        elif text[i] == ',' and depth == 0 and text[start - 1] != '{':
            return text[start:i]
    return text[start:]


problems, found = [], 0
for source in sorted(app.rglob('*.ts')):
    rel = source.relative_to(root).as_posix()
    if rel.endswith('.spec.ts') or rel.startswith('web/src/app/api/'):
        continue
    text = source.read_text(encoding='utf-8')
    lines = text.split('\n')
    for pattern in (block, arrow):
        for m in pattern.finditer(text):
            braced = pattern is block or text[m.end():m.end() + 1] == '{'
            raw = until(text, m.end() if braced and pattern is block else m.end() + braced)
            does = comment.sub('', raw).strip()
            # What it does is nothing, or handing back a value the failure has no part in.
            if braced and does and not re.fullmatch(r'return\b[^;]*;?', does):
                continue
            failure = next((name for name in m.groups() if name), None)
            if failure and re.search(r'\b' + failure + r'\b', does):
                continue
            # An arrow calling something, a message or a page's own method, does something about it.
            if re.search(r'\b(?:this|feedback)\.[\w.]*\(' if braced else r'\w\(', does) and not does.startswith('new '):
                continue
            found += 1
            n = text.count('\n', 0, m.start()) + 1
            near = '\n'.join(lines[max(n - 2, 0):n]) + raw + text[m.end() + len(raw):].split('\n', 1)[0]
            if said.search(m.group(0)) or said.search(near):
                continue
            shown = re.sub(r'\s+', ' ', m.group(0) + raw)[:80]
            problems.append(f'{rel}:{n}: {shown}')

if problems:
    print(f'empty-catches: FAIL — {len(problems)} catch(es) dropping a failure unsaid (say it through Feedback in its own '
          'words, or say why it may stay unsaid with // failure-kept: <why> in it, on its line or the line above):')
    print('\n'.join('  ' + p for p in problems))
    sys.exit(1)
if found < floor:
    print(f'empty-catches: FAIL — found {found} catches dropping a failure, under the floor of {floor}: the reading has stopped finding them')
    sys.exit(1)
print(f'empty-catches: OK — {found} catches dropping a failure in web/src/app, each saying why its failure stays unsaid')
PY
