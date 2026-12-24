#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A reviewer's charter (.claude/agents/*.md) names only what the tree has: each path and each class written between
# backticks is found there. A charter sending its reviewer to a class that moved takes that check out of the review
# without a word. A path may be written from any folder (`Module/Invoices/`), a class without its App\, and `<CC>` stands
# for any one name. Left alone: a path git ignores (a report, generated code), a class of PHP's or of a library's, a
# command, a route. What does not exist is said in words, not between backticks: a name nothing finds reads as a mistake.
# The rules every session follows (.claude/rules/*.md, CLAUDE.md) name constants, methods and classes the same way: each
# mixed-case or capital name between backticks there is a word of some file of the tree, notes and plans aside, or one of
# ELSEWHERE_NAMES with whose it is. A rule sending its reader to a constant that went offers a way out that is not there.
# Usage: charter-names.sh [--root DIR] [--floor N] [--rules-floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=80  # a little below today's count of names read
rules_floor=930  # the same, of the names the rules give
while (($#)); do
  case "$1" in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    --rules-floor) rules_floor=$2; shift 2 ;;
    *) echo "charter-names: unknown argument $1" >&2; exit 2 ;;
  esac
done
python3 -I - "$root" "$floor" "$rules_floor" <<'PY'
import os, re, subprocess, sys

root, floor, rules_floor = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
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
# Names the rules give that are not of this tree: whose they are.
ELSEWHERE_NAMES = {
    'App_KernelTestContainer': 'the file the test kernel compiles',
    'AskUserQuestion': "Claude Code's",
    'DatePoint': "Symfony's",
    'GROUPS': "bash's",
    'O_CREAT': "open(2)'s",
    'O_EXCL': "open(2)'s",
    'ScalarColumnHydrator': "Doctrine's",
    'SELF_SIGNED_CERT_IN_CHAIN': "Node's",
    'omitBackground': "Playwright's",
    'readableLink': "API Platform's",
}
RULES = re.compile(r'\.claude/rules/[^/]+\.md|CLAUDE\.md')
# Read for no name: the notes themselves, the dated documents, and this gate with its test, which spell names out.
NOT_READ = re.compile(r'\.claude/(?!settings|hooks/).*|CLAUDE\.md|docs/(?:SPEC\.md|plans/.*|research/.*)|scripts/gates/(?:tests/)?charter-names\..*')
WORD = re.compile(r'[A-Za-z_$][\w$]*')
MIXED_OR_CAPITAL = re.compile(r'[\w$]*[a-z][A-Z][\w$]*|[A-Z][A-Z0-9_]{4,}')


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

words = set()
for path in files:
    words.update(WORD.findall(path))
    if NOT_READ.fullmatch(path) or not os.path.isfile(os.path.join(root, path)):
        continue
    with open(os.path.join(root, path), encoding='utf-8', errors='ignore') as f:
        words.update(WORD.findall(f.read()))
ruled = 0
for rule in filter(RULES.fullmatch, files):
    with open(os.path.join(root, rule), encoding='utf-8') as f:
        text = f.read()
    # An item of a list, a row or a paragraph at a time, for the same two reasons.
    for item in re.finditer(r'.+(?:\n(?![ \t]*(?:[-|#]|\d+\.) ).+)*', text):
        for quoted in re.finditer(r'`([^`]+)`', item.group()):
            for word in WORD.finditer(quoted.group(1)):
                if not MIXED_OR_CAPITAL.fullmatch(word.group()):
                    continue
                ruled += 1
                if word.group() not in words and word.group() not in ELSEWHERE_NAMES:
                    number = text.count('\n', 0, item.start() + quoted.start(1) + word.start()) + 1
                    wrong.append(f'{rule}:{number}: {word.group()}')

if read < floor:
    wrong.append(f'read {read} names, under the floor of {floor}: the reading lost some')
if ruled < rules_floor:
    wrong.append(f'read {ruled} names in the rules, under the floor of {rules_floor}: the reading lost some')
if wrong:
    print(f'charter-names: FAIL — {len(wrong)} name(s) a charter or a rule gives that the tree does not have:')
    for line in wrong:
        print(f'  {line}')
    sys.exit(1)
print(f'charter-names: OK — {read} names the reviewers\' charters give and {ruled} the rules give, each in the tree')
PY
