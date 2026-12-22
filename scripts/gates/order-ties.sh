#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# An order whose last key is a moment ties: two rows written in one second, two documents of one day, come back in
# either order, so a list pages them twice or not at all and a test reading the first of them passes one run in four
# (InvoicesFromDeliveryNotesTest). Every order in api/src whose last key is a moment (`createdAt`, `ends_at`, `at`,
# `issue_date`, `paidOn`, `date`, `day`) is refused: the query builder chain's last orderBy/addOrderBy, each ORDER BY
# written in a SQL or DQL string, an inner query's on its own, a collection's #[ORM\OrderBy] mapping, the order array of
# a findBy or findOneBy, and the tie-break handed to ListOrder::apply when the chain adds nothing after it. An order whose
# last key is not written there (a variable, a constant, a text put together at run time) cannot be read, and is refused
# too, wherever it stands. The id goes last, or the line or the one above says why the order ties nothing:
# `// order-tie: <why>` (a query grouping by the day it orders by). A floor of orders read reds a gate gone blind.
# Usage: order-ties.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
[[ -d "$root/api/src" ]] || { echo "order-ties: FAIL — found no api/src under $root"; exit 1; }
ORDER_TIES_ROOT=$root ORDER_TIES_FLOOR=${ORDER_TIES_FLOOR:-251} python3 - <<'PY'
import os
import re
import sys

root = os.environ['ORDER_TIES_ROOT']
floor = int(os.environ['ORDER_TIES_FLOOR'])
MOMENT = re.compile(r'(^|\.)([a-z_]*_at|at|[a-z][A-Za-z]*At|[a-z_]*_date|[a-z][A-Za-z]*Date|date|[a-z_]*_on|[a-z][A-Za-z]*On|day)$')
END = re.compile(r'\b(LIMIT|OFFSET|FOR\s+UPDATE|ROWS\s+BETWEEN|RANGE\s+BETWEEN)\b', re.I)
SAID = re.compile(r'//\s*order-tie:\s*\S')


def comment(line: str) -> bool:
    code = line.lstrip()
    return code.startswith(('*', '/*', '//')) or (code.startswith('#') and not code.startswith('#['))


TOKEN = re.compile(r"""(?P<comment>//[^\n]*|\#(?!\[)[^\n]*|/\*.*?\*/)
    |<<<[ \t]*(?P<mark>['"]?)(?P<name>\w+)(?P=mark)\r?\n(?P<doc>.*?)\n[ \t]*(?P=name)\b
    |'(?P<single>(?:[^'\\]|\\.)*)'|"(?P<double>(?:[^"\\]|\\.)*)\"""", re.S | re.X)


def texts(src: str) -> tuple[str, list[list[tuple[int, str]]]]:
    """The source with its comments blanked, and its strings, each as the pieces (place, text) a dot joins in a row."""
    code, found, end = src, [], -1
    for m in TOKEN.finditer(src):
        if m.group('comment') is not None:
            code = code[:m.start()] + re.sub(r'[^\n]', ' ', m.group(0)) + code[m.end():]
            continue
        piece = next(name for name in ('doc', 'single', 'double') if m.group(name) is not None)
        joined = end >= 0 and code[end:m.start()].strip() == '.'
        (found[-1] if joined else found.append([]) or found[-1]).append((m.start(piece), m.group(piece)))
        end = m.end()
    return code, found


def clause(text: str) -> str:
    """The keys of one ORDER BY: up to the statement's end, its own closing parenthesis or a LIMIT."""
    depth, quoted, out = 0, False, []
    for ch in text:
        quoted ^= ch == "'"
        if not quoted and ch == '(':
            depth += 1
        elif not quoted and ch == ')':
            if depth == 0:
                break
            depth -= 1
        out.append(ch)
    keys = ''.join(out)
    end = END.search(keys)
    return keys[:end.start()] if end else keys


def last_key(keys: str) -> str:
    depth, parts, cur = 0, [], ''
    for ch in keys:
        depth += (ch == '(') - (ch == ')')
        if ch == ',' and depth == 0:
            parts.append(cur)
            cur = ''
        else:
            cur += ch
    parts.append(cur)
    key = re.sub(r'\s+(ASC|DESC|NULLS|COLLATE)\b.*$', '', parts[-1].strip(), flags=re.I | re.S)
    # A direction or a lock put in after the key says nothing of the key.
    return re.sub(r'(?<=[\w)\'])\s*%(\d+\$)?s$', '', key.strip())


def unread(key: str) -> bool:
    """Whether the key's own name is put in at run time: `$column`, `t.$column`, `%s`, `t.%s`, or nothing at all."""
    name = key.rsplit('.', 1)[-1]
    return not name or '$' in name or re.fullmatch(r'%s', name) is not None


def written(order: str) -> str:
    """The last key of an order as PHP writes it, a string or an array of keys; '' for one this gate cannot read."""
    if order.startswith('['):
        entries, _ = arguments(order, 1)
        key = re.match(r'([\'"])([^\'"]+)\1\s*=>', entries[-1]) if entries else None
        return key.group(2).strip() if key else ''
    literal = re.fullmatch(r"'((?:[^'\\]|\\.)*)'|\"((?:[^\"\\]|\\.)*)\"", order, re.S)
    return last_key(literal.group(1) or literal.group(2) or '') if literal else ''


def argument(given: list[str], name: str, place: int) -> str:
    """An argument handed by its name or at its place."""
    named = [a.split(':', 1)[1].strip() for a in given if re.match(name + r'\s*:(?!:)', a)]
    placed = [a for a in given if not re.match(r'\w+\s*:(?!:)', a)]
    return named[0] if named else placed[place] if len(placed) > place else ''


def arguments(src: str, start: int) -> tuple[list[str], int]:
    """The arguments of a call opened just before `start`, a string's commas and brackets left alone, and its end."""
    depth, quote, parts, cur, i = 0, '', [], '', start
    while i < len(src):
        ch = src[i]
        if quote:
            if ch == '\\':
                cur += ch
                i += 1
                ch = src[i]
            elif ch == quote:
                quote = ''
        elif ch in '\'"':
            quote = ch
        elif ch in '([{':
            depth += 1
        elif ch in ')]}':
            if depth == 0:
                break
            depth -= 1
        elif ch == ',' and depth == 0:
            parts.append(cur.strip())
            cur = ''
            i += 1
            continue
        cur += ch
        i += 1
    if cur.strip():
        parts.append(cur.strip())
    return parts, i


problems, read = [], 0
for directory, _, names in os.walk(os.path.join(root, 'api/src')):
    for name in names:
        if not name.endswith('.php'):
            continue
        path = os.path.join(directory, name)
        src = open(path, encoding='utf-8').read()
        lines = src.split('\n')

        def refuse(offset: int, key: str, what: str = 'ends on ') -> None:
            n = src.count('\n', 0, offset)
            if comment(lines[n]) or SAID.search(lines[n]) or (n > 0 and SAID.search(lines[n - 1])):
                return
            problems.append(f'{os.path.relpath(path, root)}:{n + 1}: {what}{key}: {lines[n].strip()[:100]}')

        def judge(offset: int, key: str, order: str) -> None:
            global read
            read += 1
            if unread(key):
                refuse(offset, re.sub(r'\s+', ' ', order).strip()[:60] or 'nothing follows it', 'order not written out here, ')
            elif MOMENT.search(key):
                refuse(offset, key)

        code, strings = texts(src)
        for pieces in strings:
            whole = ''.join(text for _, text in pieces)
            for m in re.finditer(r'ORDER\s+BY\b\s*', whole):
                before = m.start()
                for start, text in pieces:
                    if before < len(text):
                        break
                    before -= len(text)
                keys = clause(whole[m.end():])
                judge(start + before, last_key(keys), keys)
        # A builder chain: its last orderBy or addOrderBy, up to the end of its statement.
        for m in re.finditer(r'->(?:orderBy|addOrderBy)\(', code):
            given, end = arguments(code, m.end())
            if re.search(r'->addOrderBy\(', code[end:code.find(';', end)]):
                continue
            order = argument(given, 'sort', 0)
            judge(m.start(), written(order), order)
        # A collection's mapped order: Doctrine loads it in the order its #[ORM\OrderBy] names, last key last.
        for m in re.finditer(r'\bORM\\OrderBy\(', code):
            order = argument(arguments(code, m.end())[0], 'value', 0)
            judge(m.start(), written(order), order)
        # Doctrine's own finders: the order is their second argument, or the one named orderBy.
        for m in re.finditer(r'->(?:findBy|findOneBy)\(', code):
            order = argument(arguments(code, m.end())[0], 'orderBy', 1)
            if order not in ('', 'null', '[]'):
                judge(m.start(), written(order), order)
        # A paged list: ListOrder adds its fifth argument last, and the chain may add the id after it.
        for m in re.finditer(r'\bListOrder::apply\(', code):
            given, end = arguments(code, m.end())
            if not re.search(r'->addOrderBy\(', code[end:code.find(';', end)]):
                order = argument(given, 'tieBreak', 4)
                judge(m.start(), written(order), order)

if read < floor:
    problems.append(f'read {read} orders in api/src, under the floor of {floor}: the orders moved somewhere this gate does not read')
if problems:
    print(f'order-ties: FAIL — {len(problems)} order(s) end on a moment, which two rows can share, or on a key put in at run time (write it there, add its id last, or say why it ties nothing with // order-tie: <why>):')
    print('\n'.join('  ' + p for p in problems))
    sys.exit(1)
print(f'order-ties: OK — no order in api/src ends on a moment ({read} orders read)')
PY
