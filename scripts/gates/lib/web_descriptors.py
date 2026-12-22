# SPDX-License-Identifier: AGPL-3.0-or-later
# How a gate reads the list a template draws: `<app-data-list [descriptor]="list">` names a member of the component
# beside it, whose columns are most often declared in the feature's own `*-forms.ts`. Read here once, for every gate that
# judges a list by its descriptor (list-stances.sh, live-reload.sh). Paths are from the root of the tree, where the gate
# runs.
import os, re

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


def declarations(path, name, depth=0):
    """What `name` is declared as in `path`, then every declaration it names in the feature's files, three levels deep,
    each with the file it is written in; nothing when it is not declared there."""
    text = read(path)
    found = re.search(DECLARED + re.escape(name) + r'\b\s*[:=(<]', text)
    if not found:
        return []
    body = balanced(text, found.start() + len(found.group(0)) - len(found.group(0).lstrip()))
    parts = [(path, body)]
    if depth >= 3:
        return parts
    # What the declaration itself names, and what those name in their turn.
    for other, target in imported(path, text).items():
        if re.search(r'\b' + re.escape(other) + r'\b', ''.join(each for _, each in parts)):
            parts += declarations(target, other, depth + 1)
    for other in set(re.findall(r'\b[A-Za-z_]\w*\b', ''.join(each for _, each in parts))) - {name}:
        if re.search(r'(?m)^(?:export\s+)?(?:const|(?:async\s+)?function)\s+' + re.escape(other) + r'\b', text):
            parts += declarations(path, other, depth + 1)
    return parts


def descriptor(path, name):
    """The same, as one text."""
    return '\n'.join(body for _, body in declarations(path, name))


def aliases(template):
    """The names a template gives a signal it tested, `@if (x(); as y)`, each with that signal's."""
    return dict((alias, source) for source, alias in re.findall(r'@if\s*\(\s*([\w.]+)\(\)\s*;\s*as\s+(\w+)\s*\)', template))


def lists(template):
    """Each list a template draws: its tag, what its descriptor is bound to, and the component's member that names."""
    renamed = aliases(template)
    for tag in re.finditer(r'<app-data-list\b(.*?)/?>', template, re.S):
        bound = re.search(r'\[descriptor\]="([^"]+)"', tag.group(1))
        expression = bound.group(1) if bound else ''
        head = expression.split('.')[0].removesuffix('()')
        yield tag, expression, head, renamed.get(head, head)
