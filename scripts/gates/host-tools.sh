#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every stage, command and gate runs in Docker, never on the host's PHP, Composer or Node (docs/SPEC.md § 7).
# Nothing else stops that coming back: a setup-php step in CI, a bare `npm` recipe in the Makefile. This refuses both.
#   CI        in every workflow and action of ours: no setup-php / setup-node / apt-get, and no run step, on one line or
#             in a block, with a command of its own that is a host tool (php, composer, npm, npx, node, bin/console,
#             anything under vendor/bin)
#   Makefile  the same commands, or a `cd api|web &&`, are allowed only in an `in-*` target, which runs inside the tools
#             container
# A command is read where the shell starts one: after `&&`, `||`, `;`, `|` or a new line, behind make's `@`, `-` and `+`
# and the variables set for it. What a wrapper is handed (its quoted script, its arguments, on this line or the next)
# runs in the container and is not one.
# Usage: host-tools.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
python3 -I - "$root" <<'PY'
import glob, os, re, sys

root = sys.argv[1]
problems = []
TOOL = re.compile(r'(?:\S*/)?(?:php|composer|npm|npx|node|bin/console)|(?:\S*/)?vendor/bin/\S+')
ASSIGNMENT = re.compile(r'[A-Za-z_][A-Za-z0-9_]*=')
LEADING = {'if', 'then', 'else', 'elif', 'while', 'until', 'do', '!', '{', 'env', 'exec', 'command', 'time', 'nohup'}


def commands(text, make):
    """Each command the shell starts in `text`, as (the line it starts on, counted from 0, its words)."""
    found, words, word, begun, line, quote, i = [], [], '', 0, 0, '', 0

    def end_word():
        nonlocal word, begun
        if word:
            if not words:
                begun = line
            words.append(word)
        word = ''

    def end_command():
        nonlocal words
        end_word()
        if words:
            found.append((begun, words))
        words = []

    while i < len(text):
        char, pair = text[i], text[i:i + 2]
        if quote:
            if char == '\\' and quote == '"':
                word += pair
                line += pair.count('\n')
                i += 2
                continue
            if char == quote:
                quote = ''
            word += char
            line += char == '\n'
        elif char in '"\'`':
            quote = char
            word += char
        elif pair == '\\\n':
            end_word()
            line += 1
            i += 2
            continue
        elif char == '\\':
            word += pair
            i += 2
            continue
        elif make and pair in ('$(', '${') and text[i - 1:i] != '$':
            # Make's own reference, `$(TOOLS)`: a word, whatever it holds.
            depth, start = 0, i
            while i < len(text):
                depth += (text[i] in '({') - (text[i] in ')}')
                i += 1
                if depth == 0 and i > start + 1:
                    break
            word += text[start:i]
            line += text[start:i].count('\n')
            continue
        elif char == '#' and not word:
            while i < len(text) and text[i] != '\n':
                i += 1
            continue
        elif char == '\n':
            end_command()
            line += 1
        elif char in ';|()' or (char == '&' and text[i - 1:i] != '>' and text[i + 1:i + 2] != '>'):
            end_command()
        elif char.isspace():
            end_word()
        else:
            word += char
        i += 1
    end_command()
    return found


def host_tool(words):
    """Whether a command, its leading words and variables read past, is a tool of the host's."""
    rest = list(words)
    while rest and (rest[0] in LEADING or ASSIGNMENT.match(rest[0])):
        rest.pop(0)
    return bool(rest) and TOOL.fullmatch(rest[0].strip('"\'')) is not None


def steps(lines):
    """Each run step's script, as (the line it starts on, counted from 0, the script)."""
    i = 0
    while i < len(lines):
        step = re.match(r'(\s*(?:-\s+)?)run:\s*(.*)$', lines[i])
        if not step:
            i += 1
            continue
        key, value, start = len(step.group(1)), step.group(2).strip(), i
        i += 1
        block = []
        while i < len(lines) and (not lines[i].strip() or len(lines[i]) - len(lines[i].lstrip()) > key):
            block.append(lines[i])
            i += 1
        if re.match(r'[|>][-+0-9]*(\s|$)', value):
            # A folded block's lines are one command line: each but a blank one goes on from the last.
            yield start + 1, ' \\\n'.join(block) if value[0] == '>' else '\n'.join(block)
        else:
            if len(value) > 1 and value[0] == value[-1] and value[0] in '"\'':
                value = value[1:-1]
            yield start, ' \\\n'.join([value, *block])


def read(path):
    with open(path, encoding='utf-8') as source:
        return source.read()


# ci.yml must be there; every other workflow is held to the same rule, since each one runs on a runner of its own.
if not os.path.isfile(os.path.join(root, '.github/workflows/ci.yml')):
    problems.append('found no .github/workflows/ci.yml')
workflows = []
for ending in ('yml', 'yaml'):
    workflows += glob.glob(os.path.join(root, '.github/workflows/*.' + ending))
    workflows += glob.glob(os.path.join(root, '.github/actions/**/action.' + ending), recursive=True)
for path in sorted(workflows):
    name, lines = os.path.relpath(path, root), read(path).split('\n')
    named = {n for n, text in enumerate(lines) if re.search(r'setup-php|setup-node|apt-get', text)}
    for start, script in steps(lines):
        named |= {start + at for at, words in commands(script, make=False) if host_tool(words)}
    problems += [f'{name}:{n + 1} names a host toolchain step: {lines[n].strip()}' for n in sorted(named)]

if not os.path.isfile(os.path.join(root, 'Makefile')):
    problems.append('found no Makefile')
else:
    lines, target, n = read(os.path.join(root, 'Makefile')).split('\n'), '?', 0
    while n < len(lines):
        rule = re.match(r'([A-Za-z0-9_.-]+):(?:$|[^=])', lines[n])
        if rule:
            target = rule.group(1)
        if not lines[n].startswith('\t'):
            n += 1
            continue
        start, recipe = n, [lines[n]]
        while lines[n].endswith('\\') and n + 1 < len(lines):
            n += 1
            recipe.append(lines[n])
        n += 1
        script = re.sub(r'^\s*[@+-][@+\s-]*', '', '\n'.join(recipe))
        named = {at for at, words in commands(script, make=True) if host_tool(words)}
        if re.match(r'\s*cd\s+(api|web)\s*&&', script):
            named.add(0)
        if named and not target.startswith('in-'):
            shown = recipe[min(named)].strip()[:70]
            problems.append(f'Makefile:{start + 1 + min(named)}, target {target}, runs a host tool outside an in-* target: {shown}')

if problems:
    print(f'host-tools: FAIL — {len(problems)} host-toolchain use(s) (the project runs in Docker: CLAUDE.md § Run everything in Docker):')
    for problem in problems:
        print('  ' + problem)
    sys.exit(1)
print('host-tools: OK — CI names no host toolchain, and the Makefile runs host tools only inside in-* targets')
PY
