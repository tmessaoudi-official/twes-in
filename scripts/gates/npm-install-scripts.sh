#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A dependency's install script runs only once reviewed (docs/SPEC.md § 7, the install scripts denied): web/package.json's
# allowScripts names each package that brings one, and every project install, npm ci or npm install, in the Makefile,
# an image, a container's script, a workflow or a script, says --strict-allow-scripts, so a package bringing a new one
# stops the install, naming itself, instead of running with a notice. The flag rather than an .npmrc: .gitignore keeps
# every .npmrc out of the tree, since one may hold a registry token.
# npm's bypass, --dangerously-allow-all-scripts or its npm_config_ variable, is refused wherever the gate reads.
# Not read: a global install (--global, -g: npm's own docs give it no project policy), a comment, and the tests'
# fixtures (scripts/tests, scripts/gates/tests). An install is read with its continuation lines, its verb on any of them,
# and whatever options stand before that verb, quoted or not, in every shell script, one with no extension known by its first line.
# A floor: the Makefile's, the web image's and the live container's installs, so an install moved out of sight reds.
# Usage: npm-install-scripts.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=3

read_out=$(python3 -I - "$root" "$floor" <<'PY'
import json, os, re, sys
root, floor = sys.argv[1], int(sys.argv[2])
WORD = r"""(?:[^\s;&|)"']|"[^"\n]*"|'[^'\n]*')+"""  # one word of a command, whatever is quoted in it
INSTALL = re.compile(r'\bnpm(?P<options>(?:\s+-' + WORD + r'(?:\s+(?!(?:ci|install|i)\b)(?!-)' + WORD + r')?)*)\s+(?P<verb>ci|install|i)\b(?P<rest>[^;&|)]*)')
SHELL = re.compile(r'#!.*[/\s](?:ba|da|a|k|z)?sh(?:\s|$)')  # by its path or by env, /usr/bin/env sh as /bin/sh

def shell(path):
    # A script with no extension says what it is on its first line. One that cannot be read is kept, and named below.
    try:
        with open(path, encoding='utf-8', errors='replace') as source:
            return SHELL.match(source.readline()) is not None
    except OSError:
        return True

def files():
    out = []
    if os.path.exists(os.path.join(root, 'Makefile')):
        out.append('Makefile')
    for top in ('infra', 'scripts', os.path.join('.github', 'workflows')):
        for dp, dn, fn in os.walk(os.path.join(root, top)):
            rel_dir = os.path.relpath(dp, root)
            if rel_dir.startswith(('scripts/tests', 'scripts/gates/tests')):
                continue
            for f in fn:
                if f == 'Dockerfile' or f.endswith(('.Dockerfile', '.sh', '.yml', '.yaml')) or ('.' not in f and shell(os.path.join(dp, f))):
                    out.append(os.path.join(rel_dir, f))
    return sorted(out)

# npm's own way past the policy, which its refusal names: with it every denied script runs, the flag kept or not. Its
# npm_config_ variable is the same switch, in any case (npm reads both).
BYPASS = re.compile(r'dangerously[-_]allow[-_]all[-_]scripts', re.I)

def commands(text, rel):
    """Each command line as its shell reads it, with the place it starts at: its comments blanked and the lines a backslash
    continues joined, every character kept where it was so a place still says its line. An image's build drops a comment
    line standing inside a command, a shell ends the command there."""
    out, continued = [], False
    for line in text.split('\n'):
        whole = line.lstrip().startswith('#')
        code = line if rel.endswith(('.yml', '.yaml')) and not whole else re.sub(r'(?:^|(?<=\s))#.*', lambda m: ' ' * len(m.group(0)), line)
        if whole and continued and rel.endswith('Dockerfile'):
            out.append(code + ' ')
            continue
        continued = code.endswith('\\')
        out.append(code[:-1] + '  ' if continued else code + '\n')
    return re.finditer(r'[^\n]+', ''.join(out))

found, problems = 0, []
for rel in files():
    try:
        with open(os.path.join(root, rel), encoding='utf-8', errors='replace') as source:
            text = source.read()
    except OSError as error:  # a problem of its own, and the files after it are still held
        problems.append('%s cannot be read (%s): what it installs is unknown' % (rel, error.strerror))
        continue
    for command in commands(text, rel):
        code, line = command.group(0), lambda m: text.count('\n', 0, command.start() + m.start()) + 1
        # The match is printed rather than spelled out here: this file is under scripts/, which the gate reads.
        for bypass in BYPASS.finditer(code):
            problems.append('%s:%d lets every install script run (%s): the policy would be skipped' % (rel, line(bypass), bypass.group(0)))
        for m in INSTALL.finditer(code):
            words = m.group('options').split() + m.group('rest').split()
            if '--global' in words or '-g' in words:
                continue
            found += 1
            if '--strict-allow-scripts' not in words:
                problems.append('%s:%d runs npm %s without --strict-allow-scripts: an unreviewed install script would run'
                                % (rel, line(m), m.group('verb')))

manifest = os.path.join(root, 'web', 'package.json')
try:
    policy = json.load(open(manifest, encoding='utf-8')).get('allowScripts')
except (OSError, ValueError) as error:
    policy = None
    problems.append('web/package.json could not be read: %s' % error)
if not isinstance(policy, dict) or not policy:
    problems.append('web/package.json declares no allowScripts: --strict-allow-scripts would stop every install that brings a script')
if found < floor:
    problems.append('found %d project install(s), fewer than the floor of %d: an install moved where this gate does not read' % (found, floor))
print('found=%d' % found)
for p in problems:
    print(p)
PY
)
finished=$?
mapfile -t lines <<<"$read_out"
found=${lines[0]#found=}
problems=("${lines[@]:1}")
# What a reading that stopped had not reached was never held, so it is never an OK.
((finished == 0)) || problems+=("the reading stopped before its end (python3 answered $finished): what it says above is all it read")
if ((${#problems[@]})); then
  printf 'npm-install-scripts: FAIL — %d problem(s):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'npm-install-scripts: OK — %s installs, each stopping on an install script web/package.json'"'"'s allowScripts does not name\n' "$found"
