#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A workflow that runs only on a push to the paths it lists lists every file its own script reads: the script, and each
# file of the tree the script names (a compose layer, a script it calls, a file it mounts). One left out is a change that
# starts nothing, and what it broke shows at the weekly run. The script is the one the workflow runs, or the one the make
# target it runs starts (read from the Makefile). A comment names nothing, nor does a document, which a message points at.
# What a named script reads in its turn is not followed: deploy.sh names the layers of every kind of installation, of
# which a check boots one. Not asked for, each with why, below: UNLISTED.
# Usage: workflow-paths.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=7  # one below today's count of workflows read
while (($#)); do
  case "$1" in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "workflow-paths: unknown argument $1" >&2; exit 2 ;;
  esac
done
python3 -I - "$root" "$floor" <<'PY'
import os, re, subprocess, sys

root, floor = sys.argv[1], int(sys.argv[2])
listing = subprocess.run(['git', '-C', root, 'ls-files', '-z'], capture_output=True, text=True)
if listing.returncode != 0:
    print(f'workflow-paths: FAIL — git could not list the files of {root}: {listing.stderr.strip()}')
    sys.exit(1)
tracked = set(listing.stdout.split('\0')) - {''}
UNLISTED = {
    'compose.extra-ca.yaml': "read only where CCS_EXTRA_CA_FILE names a file, a cloud session's, never on GitHub's machines",
    'scripts/build-version.sh': 'gives each image its version; ci.yml runs its test and builds with it on every push',
}
# decision-stamps.yml runs the docs gates over the whole tree, on exactly what ci.yml skips: docs-gates-paths.sh holds it.
HELD_ELSEWHERE = {'.github/workflows/decision-stamps.yml'}
NAME = re.compile(r'[\w.-]+(?:/[\w.-]+)*')


def text(path):
    with open(os.path.join(root, path), encoding='utf-8') as f:
        return f.read()


def named(source):
    """The files of the tree a script's lines name, behind `$root/` or another folder of the script's own or not."""
    found = set()
    for line in source.split('\n'):
        if line.lstrip().startswith('#'):
            continue
        for name in NAME.findall(line):
            parts = name.split('/')
            for i in range(len(parts)):
                path = '/'.join(parts[i:])
                if path in tracked:
                    found.add(path)
                    break
    return {path for path in found if not path.endswith('.md')}


def listed(workflow):
    """The items of the push trigger's `paths:`, or None when it has none; an empty list when they are not one a line."""
    lines = workflow.split('\n')
    for n, line in enumerate(lines):
        if not line.startswith('    paths:'):
            continue
        items = []
        for item in lines[n + 1:]:
            if re.match(r'      - ', item):
                items.append(item.strip()[2:].split(' #')[0].strip().strip('\'"'))
            elif not re.match(r'      #|\s*$', item):
                break
        return items
    return None


def covers(item, path):
    pattern = re.escape(item).replace(r'\*\*', '.*').replace(r'\*', '[^/]*')
    return re.fullmatch(pattern, path) is not None


def recipe(target):
    """The lines a make target runs."""
    body = re.search(rf'^{re.escape(target)}:.*\n((?:\t.*\n|{re.escape(target)}:.*\n)*)', text('Makefile'), re.M)
    return body.group(1) if body else ''


problems, read = [], 0
for path in sorted(tracked):
    if not re.fullmatch(r'\.github/workflows/[^/]+\.ya?ml', path) or path in HELD_ELSEWHERE:
        continue
    workflow = text(path)
    items = listed(workflow)
    if items is None:
        continue
    read += 1
    if not items:
        problems.append(f'{path}: its paths could not be read, one item a line')
        continue
    scripts = set()
    for run in re.findall(r'^\s*(?:- )?run:\s*(\S.*)$', workflow, re.M):
        scripts |= {name for name in named(run) if name.startswith('scripts/')}
        for target in re.findall(r'\bmake\s+([\w-]+)', run):
            scripts |= {name for name in named(recipe(target)) if name.startswith('scripts/')}
    scripts -= set(UNLISTED)
    if not scripts:
        problems.append(f'{path}: runs no script this can read')
        continue
    wanted = {script: 'which it runs' for script in scripts}
    for script in sorted(scripts):
        for name in named(text(script)):
            wanted.setdefault(name, f'which {script} reads')
    for name, why in sorted(wanted.items()):
        if name not in UNLISTED and not any(covers(item, name) for item in items):
            problems.append(f'{path}: a push to {name}, {why}, does not start it: add it to its paths')

if read < floor:
    problems.append(f'read {read} workflows with paths, under the floor of {floor}: the reading lost some')
if problems:
    print(f'workflow-paths: FAIL — {len(problems)} problem(s):')
    for problem in problems:
        print(f'  {problem}')
    sys.exit(1)
print(f'workflow-paths: OK — {read} workflows start on a push to every file their script reads')
PY
