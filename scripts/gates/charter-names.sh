#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A reviewer's charter (.claude/agents/*.md) names only what the tree has: each path and each class written between
# backticks is found there. A charter sending its reviewer to a class that moved takes that check out of the review
# without a word. A path may be written from any folder (`Module/Invoices/`), a class without its App\, and `<CC>` stands
# for any one name. Left alone: a path git ignores (a report, generated code), a class of PHP's or of a library's, a
# command, a route. What does not exist is said in words, not between backticks: a name nothing finds reads as a mistake.
# Usage: charter-names.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=80  # a little below today's count of names read
while (($#)); do
  case "$1" in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "charter-names: unknown argument $1" >&2; exit 2 ;;
  esac
done
python3 -I - "$root" "$floor" <<'PY'
import os, re, subprocess, sys

root, floor = sys.argv[1], int(sys.argv[2])
listing = subprocess.run(['git', '-C', root, 'ls-files', '-z'], capture_output=True, text=True)
if listing.returncode != 0:
    print(f'charter-names: FAIL — git could not list the files of {root}: {listing.stderr.strip()}')
    sys.exit(1)
files = [path for path in listing.stdout.split('\0') if path]
folders = {'/'.join(path.split('/')[:n]) for path in files for n in range(1, path.count('/') + 1)}
# Each path as it is, and a class file without its .php, as a charter names a test.
paths = '\n'.join(sorted(set(files) | folders | {path[:-4] for path in files if path.endswith('.php')}))
classes = {path[len('api/src/'):-4].replace('/', '\\') for path in files if path.startswith('api/src/') and path.endswith('.php')}
ELSEWHERE = {'BcMath', 'Doctrine', 'Psr', 'Symfony'}  # the namespaces of PHP's own and of the libraries, not of api/src
PATH = re.compile(r'\.?[\w<>*.-]+(?:/[\w<>*.-]+)*/?')
FILE = re.compile(r'[\w-]+(?:\.[\w-]+)*\.(?:css|json|md|neon|php|py|scss|sh|ts|ya?ml)')


def ignored(path):
    answer = subprocess.run(['git', '-C', root, 'check-ignore', '-q', '--no-index', path], capture_output=True)
    return answer.returncode == 0


wrong, read = [], 0
for charter in files:
    if not re.fullmatch(r'\.claude/agents/[^/]+\.md', charter):
        continue
    with open(os.path.join(root, charter), encoding='utf-8') as f:
        text = f.read()
    # A paragraph at a time, so a name broken over two lines is read whole and an odd backtick spoils its paragraph alone.
    for paragraph in re.finditer(r'(?:.+(?:\n|$))+', text):
        for quoted in re.finditer(r'`([^`]+)`', paragraph.group()):
            name = re.sub(r'\s*\n\s*', ' ', quoted.group(1))
            number = text.count('\n', 0, paragraph.start() + quoted.start()) + 1
            if re.fullmatch(r'\\?[A-Z]\w*(?:\\\w+)+(?:::.*)?', name):
                target = re.sub(r'^\\?(?:App\\)?', '', name.split('::')[0])
                if target.split('\\')[0] in ELSEWHERE:
                    continue
                read += 1
                if target not in classes and not any(known.endswith('\\' + target) for known in classes):
                    wrong.append(f'{charter}:{number}: {name}')
            elif FILE.fullmatch(name) or ('/' in name and PATH.fullmatch(name)):
                if name.startswith('vendor/') or ignored(name):
                    continue
                read += 1
                pattern = re.escape(name.rstrip('/')).replace(r'\*\*', '.*').replace(r'\*', '[^/\n]*')
                pattern = re.sub(r'<\w+>', r'[^/\\n]+', pattern)
                if not re.search(rf'(?:^|/){pattern}$', paths, re.M):
                    wrong.append(f'{charter}:{number}: {name}')

if read < floor:
    wrong.append(f'read {read} names, under the floor of {floor}: the reading lost some')
if wrong:
    print(f'charter-names: FAIL — {len(wrong)} name(s) a charter gives that the tree does not have:')
    for line in wrong:
        print(f'  {line}')
    sys.exit(1)
print(f'charter-names: OK — {read} names the reviewers\' charters give, each in the tree')
PY
