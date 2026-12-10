#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A field typed by hand says its limit and how many characters are there once a value passes it, as every field of a
# descriptor form does: `lengthSaid` or `lengthSaidOf`, shared/form/length-said.ts. A value past the limit is kept
# whole (pastes-kept-whole.sh refuses `maxlength`), so a field that does not say it leaves the save refused, or waiting,
# with nothing under the field to say why: the price list's name, the invitation's address and the signup's names did.
# Every `matInput` (an input or a textarea) of a template, in its own file or written inline, but those typed as a
# number, a day, a password, a telephone or a search, a numeric or decimal keyboard's, a read-only one and the
# descriptor form's own, says it in its `mat-form-field` or the few lines
# after it (a line of its own): `lengthSaid`, or a `…TooLong` / `…tooLong` value, read in the template or in the body
# of a member of the component the template calls there. Or the comment just before the field says why it has no
# limit to say, `<!-- length-said: <why> -->` (a code of a fixed format, a scanner's burst, a search). Reads templates
# from the index; reds below a floor of fields read, so a pattern that stops matching cannot pass over nothing.
# Usage: lengths-said.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=38
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "lengths-said: unknown argument $1"; exit 2 ;;
  esac
done
# The toolchain's git reads an exclude pathspec wrongly: the descriptor form's template is filtered out here instead.
# Templates in their own file and those written inline in a component (`template:`), specs aside.
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' \
  | grep -v -e 'shared/form/descriptor-form\.html$' -e '\.spec\.ts$')
python3 -I - "$root" "$floor" "${files[@]}" <<'PY'
import os, re, sys

root, floor, files = sys.argv[1], int(sys.argv[2]), sys.argv[3:]
NOT_TEXT = re.compile(
    r'appDecimal|appDay|appCount|typedCount|inputmode="(numeric|decimal)"|\breadonly\b|\[readonly\]'
    r'|type="(password|search|hidden|number|date|time|color|file|checkbox|radio|tel)"'
)
SAID = re.compile(r'lengthSaid|[tT]ooLong')
REASON = re.compile(r'<!--\s*length-said:\s*\S[^>]*-->\s*$')
CALL = re.compile(r'\b([a-zA-Z_]\w*)\s*\(')
AFTER = 12  # lines after the field where a line of its own says it


def member_body(source, name):
    """The body of a member of the component: from its declaration to the brace or semicolon closing it."""
    found = re.search(r'^\s*(?:(?:protected|private|public|readonly|static|async|override)\s+)*' + re.escape(name)
                      + r'\b\s*(?:[=(<:])', source, re.M)
    if not found:
        return ''
    depth, start = 0, found.start()
    # From the character that opened it, so a parameter list's parenthesis counts.
    for i in range(found.end() - 1, len(source)):
        c = source[i]
        if c in '({[':
            depth += 1
        elif c in ')}]':
            depth -= 1
            if depth == 0 and source[i] == '}':
                return source[start:i + 1]
        elif c == ';' and depth == 0:
            return source[start:i + 1]
    return source[start:]


fields = 0
status = 0
for name in files:
    path = os.path.join(root, name)
    if not os.path.isfile(path):
        continue
    text = open(path, encoding='utf-8').read()
    if '<mat-form-field' not in text:
        continue
    if name.endswith('.ts'):
        # An inline template: its component is the file itself.
        source = text
    else:
        ts_path = path[:-5] + '.ts'
        source = open(ts_path, encoding='utf-8').read() if os.path.isfile(ts_path) else ''
    for block in re.finditer(r'<mat-form-field\b.*?</mat-form-field>', text, re.S):
        inputs = [m for m in re.finditer(r'<(?:input|textarea)\b[^>]*\bmatInput\b[^>]*>', block.group(0), re.S)
                  if not NOT_TEXT.search(m.group(0))]
        if not inputs:
            continue
        fields += 1
        before = text[:block.start()].rstrip().split('\n')[-1]
        if REASON.search(before):
            continue
        following = text[block.end():].split('\n')[1:AFTER + 1]
        near = block.group(0) + '\n' + '\n'.join(following)
        if SAID.search(near):
            continue
        if source and any(SAID.search(member_body(source, call)) for call in set(CALL.findall(near))):
            continue
        line = text[:block.start() + inputs[0].start()].count('\n') + 1
        print(f'lengths-said: FAIL — {name}:{line} is a field typed by hand that says no length: a value past its '
              f'limit would be refused or held with nothing under it (say lengthSaid / lengthSaidOf there, or '
              f'<!-- length-said: <why> --> just before its mat-form-field)')
        status = 1
if fields < floor:
    print(f'lengths-said: FAIL — {fields} fields typed by hand found, below the floor of {floor}: the pattern no '
          f'longer matches')
    status = 1
if status == 0:
    print(f'lengths-said: ok — {fields} fields typed by hand, each saying its length or why it has none')
sys.exit(status)
PY
