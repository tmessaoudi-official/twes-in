#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The lines we wrote: what stands at a revision, by area, kind, app and test, and what its history added and removed.

Reads the blobs of the revision from git, never the working tree, so an edit not committed or a file git ignores is
not counted. Both halves leave out the same files (third-party, generated, licence texts) and count a line as git
does, so what stands equals what the history added less what it removed; when they differ the report says by how
much and the run exits 1. The tests of the revision are counted as they are written: files, tests and assertions.

Usage: python3 -I scripts/stats/count-lines.py [--rev REV] [--out FILE] [--repo DIR]   (or `make count-lines`)
"""
import argparse
import collections
import os
import re
import subprocess
import sys

# Not ours, or not written by hand: locks, the generated notices and API types, licence texts, vendored code and
# fonts, and this report itself.
EXCLUDED = re.compile(
    r'(^|/)(composer\.lock|symfony\.lock|package-lock\.json|THIRD-PARTY-NOTICES\.md|LICENSE|lines_of_code\.txt)$'
    r'|^web/src/third-party/|^web/public/fonts/|^scripts/notices/texts/|^web/src/app/api/|types\.gen\.ts$')
CODE = {'php': 'PHP', 'ts': 'TypeScript', 'js': 'JavaScript', 'mjs': 'JavaScript', 'cjs': 'JavaScript',
        'html': 'HTML', 'scss': 'SCSS/CSS', 'css': 'SCSS/CSS', 'twig': 'Twig', 'sh': 'Shell', 'bash': 'Shell',
        'py': 'Python', 'sql': 'SQL', 'ps1': 'PowerShell'}
CONFIG = {'yaml', 'yml', 'json', 'xml', 'ini', 'conf', 'toml', 'env', 'neon', 'dist', 'service', 'timer', 'tsv'}
TEST = re.compile(r'(^|/)(tests?|e2e[^/]*)/|\.spec\.ts$|\.test\.sh$')
TEXTS = re.compile(r'^web/public/i18n/|^api/translations/|^web/src/app/shared/i18n/languages\.json$')
COMMENT = re.compile(r'^\s*(//|#(?!\[)|/\*|\*|<!--|\{#|--\s)')
AREAS = ('api', 'web', 'other')
# A file a test runner starts, by the runner; the first that matches names it.
RUNNERS = (('API (PHPUnit)', re.compile(r'^api/tests/.*Test\.php$')),
           ('web (specs)', re.compile(r'^web/src/.*\.spec\.ts$')),
           ('browser (Playwright)', re.compile(r'^web/e2e[^/]*/.*\.(spec|test)\.ts$')),
           ('lint rules', re.compile(r'^web/eslint-rules/.*\.test\.js$')),
           ('shell', re.compile(r'\.test\.sh$')),
           ('other', re.compile(r'(Test\.php|\.(spec|test)\.(ts|js|mjs|ps1))$')))
PHP_TEST = re.compile(r'\bpublic\s+(?:static\s+)?function\s+test\w*\s*\(')
PHP_ASSERTION = re.compile(r'(?:->|::)(?:assert|expect)[A-Z]\w*\(')
# it.each once; a skip, an only or the like is a test when a title follows, a condition inside one otherwise.
JS_TEST = re.compile(r'''(?<![\w.$'"])(?:it|test)(?:\(|\.each\b|\.(?:only|skip|fixme|fails|todo|concurrent)\(\s*['"`])''')
JS_ASSERTION = re.compile(r'(?<!function )(?<![\w$])(?:expect(?:\.(?:soft|poll))?|expect[A-Z]\w*|assert(?:\.\w+)?)\(')
PROVIDER = re.compile(r'#\[(?:DataProvider|TestWith)\w*')
EACH = re.compile(r'\b(?:it|test|describe)\.each\b')
SHELL_FUNCTION = re.compile(r'^(\s*)(?:function\s+)?(\w+)\s*\(\)\s*\{(.*)$')
SHELL_BRACE = re.compile(r'(?:(?<=[\s;&|(])|^)([{}])(?=$|[\s;)&|])')  # a brace that groups, never ${x} or a{b,c}
SHELL_PASS = re.compile(r'\bpass\w*(?:=\$\(\(|\+\+|\+=)', re.IGNORECASE)
OUTSIDE = (('texts', 'screen, mail and document texts (fr/en/ar)'), ('docs', 'Markdown docs'),
           ('config', 'config (YAML, JSON, XML, ini...)'))


def kind(path: str) -> str | None:
    """A code kind, 'texts', 'docs', 'config', or None for a kind of ours no table counts."""
    name = os.path.basename(path)
    if name.startswith('Dockerfile') or name.endswith('.Dockerfile'):
        return 'Dockerfile'
    if name.startswith('Makefile'):
        return 'Makefile'
    ext = name.rsplit('.', 1)[-1] if '.' in name else ''
    if TEXTS.search(path) and ext in ('json', 'yaml', 'yml'):
        return 'texts'
    if ext in CODE:
        return CODE[ext]
    if ext == 'md':
        return 'docs'
    return 'config' if ext in CONFIG else None


def role(path: str, k: str | None) -> str:
    return 'test' if k not in (None, 'docs', 'texts', 'config') and TEST.search(path) else 'app'


def area(path: str) -> str:
    return 'api' if path.startswith('api/') else 'web' if path.startswith('web/') else 'other'


def binary(blob: bytes) -> bool:
    """Git's own test, which its numstat follows: a NUL in the first 8,000 bytes."""
    return b'\0' in blob[:8000]


def line_count(blob: bytes) -> int:
    """As git counts: every newline, and a last line without one."""
    return blob.count(b'\n') + (1 if blob and not blob.endswith(b'\n') else 0)


def runner(path: str) -> str | None:
    return next((name for name, files in RUNNERS if files.search(path)), None)


def shell_checks(lines: list[str]) -> int:
    """The calls, outside the helpers, of a helper that can record a pass: itself or through another. The « bad » of
    `… && ok … || bad …` records none, so such a check counts once."""
    bodies, outside, inside, indent, depth = {}, [], None, '', 0
    for line in lines:
        if not inside:
            opening = SHELL_FUNCTION.match(line)
            if not opening:
                outside.append(line)
                continue
            indent, inside, line = opening.groups()
            bodies[inside], depth = '', 1
        elif line.startswith(indent + '}'):
            inside = None
            continue
        bodies[inside] += line + '\n'
        depth += sum(1 if brace == '{' else -1 for brace in SHELL_BRACE.findall(line))
        if depth <= 0:
            inside = None

    def calls(names: set[str], text: str) -> int:
        if not names:
            return 0
        return len(re.findall(r'(?:^|[;&|({!]|\b(?:then|do|else))[ \t]*(?:' + '|'.join(sorted(names)) + r')(?=[ \t])',
                              text, re.MULTILINE))

    passing = {name for name, body in bodies.items() if SHELL_PASS.search(body)}
    while more := {name for name, body in bodies.items() if name not in passing and calls(passing, body)}:
        passing |= more
    return calls(passing, '\n'.join(outside))


def written(path: str, blob: bytes) -> tuple[int | None, int]:
    """The tests (None where the runner has no such thing) and the assertions a test file writes, comments aside."""
    lines = blob.decode('utf-8', 'replace').split('\n')
    if path.endswith('.sh'):
        return None, shell_checks([line for line in lines if not line.lstrip().startswith('#')])
    text = '\n'.join(line for line in lines if not COMMENT.match(line))
    test, assertion = (PHP_TEST, PHP_ASSERTION) if path.endswith('.php') else (JS_TEST, JS_ASSERTION)
    return len(test.findall(text)), len(assertion.findall(text))


def tests(files: dict[str, bytes], by_file: str) -> tuple[list[str], list[str]]:
    """The report's section on the tests, and the lines of the file beside it: every test file, most asserted first."""
    found = {path: written(path, blob) for path, blob in files.items() if runner(path)}
    out = ['=' * 78, 'TESTS, as they are written', '=' * 78,
           f'{"runner":<24}{"files":>8}{"tests":>10}{"assertions":>13}']

    def row(name: str, counts: list[tuple[int | None, int]]) -> str:
        held = [t for t, _ in counts if t is not None]
        return f'{name:<24}{fmt(len(counts)):>8}{fmt(sum(held)) if held else "-":>10}{fmt(sum(a for _, a in counts)):>13}'

    for name, _ in RUNNERS:
        counts = [count for path, count in found.items() if runner(path) == name]
        if counts:
            out.append(row(name, counts))
    out += ['-' * 55, row('ALL TESTS', list(found.values()))]
    texts = [blob.decode('utf-8', 'replace') for path, blob in files.items() if runner(path)]
    out += [f'  Written, not run: {fmt(sum(len(PROVIDER.findall(t)) for t in texts))} data providers and '
            f'{fmt(sum(len(EACH.findall(t)) for t in texts))} it.each run one test several times,',
            '  a loop too, so a runner says more than this. An assertion is a call named assert… or expect…, our own helpers',
            '  included, in a test file; a shell test has checks and no tests. Read by pattern, so approximate.']
    unread = sorted(path for path, (t, a) in found.items() if not t and not a)
    if unread:
        out.append(f'  Nothing recognised in {len(unread)} of them, which run all the same:')
        out += [f'    {path}' for path in unread]
    out += [f'  File by file: {by_file}', '']
    lines = [f'{"assertions":>10}{"tests":>8}  file']
    for path, (t, a) in sorted(found.items(), key=lambda item: (-item[1][1], item[0])):
        lines.append(f'{fmt(a):>10}{"-" if t is None else fmt(t):>8}  {path}')
    return out, lines


def git(repo: str, *args: str, data: bytes | None = None) -> bytes:
    return subprocess.run(['git', '-C', repo, *args], input=data, capture_output=True, check=True).stdout


def blobs(repo: str, rev: str) -> dict[str, bytes]:
    """Every file of the revision with its content, read in one `cat-file --batch`."""
    entries = []
    for entry in git(repo, 'ls-tree', '-r', '-z', rev).split(b'\0'):
        if not entry:
            continue
        meta, path = entry.split(b'\t', 1)
        mode, kind_, sha = meta.split()
        if kind_ == b'blob':
            entries.append((path.decode('utf-8', 'surrogateescape'), sha))
    out = git(repo, 'cat-file', '--batch', data=b''.join(sha + b'\n' for _, sha in entries))
    contents, at = {}, 0
    for path, _ in entries:
        end = out.index(b'\n', at)
        size = int(out[at:end].split()[2])
        contents[path] = out[end + 1:end + 1 + size]
        at = end + 1 + size + 1
    return contents


def history(repo: str, rev: str) -> tuple[collections.Counter, collections.Counter, int, str]:
    """Lines added and removed per category over every commit reaching the revision; renames read as a removal and
    an addition, so a file moved into an excluded path leaves the count as it leaves the tree."""
    added, removed = collections.Counter(), collections.Counter()
    for record in git(repo, 'log', '--no-renames', '--format=', '--numstat', '-z', rev).split(b'\0'):
        record = record.lstrip(b'\n')
        if not record:
            continue
        a, d, path = record.decode('utf-8', 'surrogateescape').split('\t', 2)
        if a == '-' or EXCLUDED.search(path):
            continue
        category = group(path)
        added[category] += int(a)
        removed[category] += int(d)
    commits = int(git(repo, 'rev-list', '--count', rev))
    first = git(repo, 'log', '--max-parents=0', '--format=%cs', rev).decode().split()[-1]
    return added, removed, commits, first


def group(path: str) -> str:
    """Which line of « EVERYTHING » a file falls on."""
    k = kind(path)
    if k is None:
        return 'other kinds of ours'
    if k in ('texts', 'docs', 'config'):
        return k
    return 'tests' if role(path, k) == 'test' else 'code (app)'


def fmt(n: int) -> str:
    return f'{n:,}'.replace(',', ' ')


def report(repo: str, rev: str, by_file: str) -> tuple[list[str], list[str], int]:
    files = blobs(repo, rev)
    raw, code, nfiles = collections.Counter(), collections.Counter(), collections.Counter()
    other, nother = collections.Counter(), collections.Counter()
    for path, blob in files.items():
        if EXCLUDED.search(path) or binary(blob):
            continue
        k = kind(path)
        n = line_count(blob)
        if k is None:
            name = os.path.basename(path)
            ext = name.rsplit('.', 1)[-1] if '.' in name.lstrip('.') else name
            other[ext] += n
            nother[ext] += 1
            continue
        key = (area(path), k, role(path, k))
        nfiles[key] += 1
        raw[key] += n
        lines = blob.decode('utf-8', 'replace').split('\n')
        code[key] += sum(1 for line in lines if line.strip() and not COMMENT.match(line))

    def total(counter, areas=AREAS, kinds=None, roles=('app', 'test')):
        return sum(v for (a, k, r), v in counter.items() if a in areas and (kinds is None or k in kinds) and r in roles)

    code_kinds = sorted({k for _, k, _ in raw} - {'docs', 'texts', 'config'})
    head = git(repo, 'log', '-1', '--format=%h %cs', rev).decode().strip()
    out = []
    w = out.append
    w(f'twes-in: lines we wrote, counted at commit {head} (the files git tracks there, as committed)')
    w('')
    w('Left out: vendor/ and node_modules/ (never tracked), everything generated (gitignored: the OpenAPI types, the')
    w('icon font, Symfony\'s config reference), the lock files, THIRD-PARTY-NOTICES.md, LICENSE, the vendored zxing')
    w('reader, the self-hosted fonts, the licence texts and binary files. "lines" = every line, as git counts them;')
    w('"code" = lines that are neither blank nor a comment (approximate: a comment is a line starting with //, #,')
    w('/*, *, <!--, {# or --).')
    w('')
    for label, areas in (('API (api/)', ('api',)), ('WEB (web/)', ('web',)),
                         ('OTHER (scripts/, infra/, .github/, compose files, root)', ('other',)),
                         ('ALL OF IT (api + web + other)', AREAS)):
        w('=' * 78)
        w(label)
        w('=' * 78)
        w(f'{"kind":<14}{"app lines":>12}{"app code":>11}{"test lines":>12}{"test code":>11}{"files":>8}')
        rows = [(k, {k}) for k in code_kinds] + [('CODE TOTAL', set(code_kinds))]
        for name, kinds in rows:
            cells = [total(raw, areas, kinds, ('app',)), total(code, areas, kinds, ('app',)),
                     total(raw, areas, kinds, ('test',)), total(code, areas, kinds, ('test',)),
                     total(nfiles, areas, kinds)]
            if name == 'CODE TOTAL':
                w('-' * 68)
            elif not any(cells):
                continue
            w(f'{name:<14}' + ''.join(f'{fmt(c):>{n}}' for c, n in zip(cells, (12, 11, 12, 11, 8))))
        w(f'  app + tests: {fmt(cells[0] + cells[2])} lines, {fmt(cells[1] + cells[3])} of code')
        w('  outside the code total:')
        for k, what in OUTSIDE:
            if total(raw, areas, {k}):
                w(f'    {what:<46}{fmt(total(raw, areas, {k})):>10} lines{fmt(total(nfiles, areas, {k})):>7} files')
        w('')
    standing = total(raw)
    w('=' * 78)
    w('EVERYTHING: code + tests + texts + docs + config')
    w('=' * 78)
    for label, kinds, roles in (('code (app)', set(code_kinds), ('app',)), ('tests', set(code_kinds), ('test',)),
                                ('screen, mail and document texts', {'texts'}, ('app', 'test')),
                                ('Markdown docs', {'docs'}, ('app', 'test')), ('config', {'config'}, ('app', 'test'))):
        w(f'  {label:<44}{fmt(total(raw, AREAS, kinds, roles)):>10} lines{fmt(total(nfiles, AREAS, kinds, roles)):>7} files')
    w('-' * 68)
    w(f'  {"TOTAL":<44}{fmt(standing):>10} lines{fmt(total(nfiles)):>7} files')
    w(f'  {"other kinds of ours":<44}{fmt(sum(other.values())):>10} lines{fmt(sum(nother.values())):>7} files')
    w('    (' + ', '.join(f'{e} {fmt(v)}' for e, v in other.most_common()) + ')')
    w('')
    section, tests_by_file = tests(files, by_file)
    out += section
    added, removed, commits, first = history(repo, rev)
    a, d = sum(added.values()), sum(removed.values())
    here = standing + sum(other.values())
    w('=' * 78)
    w(f'WRITTEN OVER THE HISTORY ({fmt(commits)} commits since the {first} root, renames read as a removal and an addition)')
    w('=' * 78)
    w(f'  {"lines added":<44}{fmt(a):>10}')
    w(f'  {"lines removed":<44}{fmt(d):>10}')
    w(f'  {"net (what stands)":<44}{fmt(a - d):>10}')
    w('  added, by kind: ' + ', '.join(f'{k} {fmt(v)}' for k, v in added.most_common()))
    w('  "Added" counts a line rewritten ten times ten times: it is the work done, not the size.')
    w('')
    w(f'check: what stands {fmt(here)} ({fmt(standing)} + other kinds {fmt(sum(other.values()))})'
      f' = net {fmt(a - d)} ({fmt(a)} added - {fmt(d)} removed)')
    drift = here - (a - d)
    if drift:
        w(f'  The two halves differ by {fmt(drift)} lines. Two things are seen by one half only: what a merge commit')
        w('  itself changes (the history reads no change in a merge), and a file that switched between binary and')
        w('  text (git counts no line of a binary change).')
    w('')
    w('Notes')
    for prefix, suffix, what in (('api/migrations/', '.php', 'API app PHP includes the database migrations'),
                                 ('api/resources/legal/', '.md', 'The API\'s Markdown is the legal pages\' shipped drafts')):
        found = [p for p in files if p.startswith(prefix) and p.endswith(suffix)]
        if found:
            w(f'- {what}: {fmt(sum(line_count(files[p]) for p in found))} lines in {len(found)} files.')
    w('- "test" = files under tests/, test/, e2e*/ folders, *.spec.ts and *.test.sh; the rest is "app".')
    w('')
    w('=' * 78)
    w('HOW TO UPDATE')
    w('=' * 78)
    w('From the repository, `make count-lines` counts HEAD again and writes this file (var/claude/lines_of_code.txt,')
    w('gitignored) and tests_by_file.txt beside it; `make count-lines REV=<commit or tag>` counts another revision. It runs in the tools container')
    w('(no Python on the host) and reads only what git holds at that revision, never the working tree. It exits 1')
    w('when the check line above does not hold. The script is scripts/stats/count-lines.py.')
    return out, tests_by_file, 1 if drift else 0


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--rev', default='HEAD')
    parser.add_argument('--out', default='var/claude/lines_of_code.txt')
    parser.add_argument('--repo', default='.')
    args = parser.parse_args()
    resolved = subprocess.run(['git', '-C', args.repo, 'rev-parse', '--verify', '--quiet', args.rev + '^{commit}'],
                              capture_output=True, text=True)
    if resolved.returncode != 0:
        print(f'count-lines: {args.rev} names no commit in {args.repo}', file=sys.stderr)
        return 2
    by_file = os.path.join(os.path.dirname(args.out), 'tests_by_file.txt')
    lines, tests_by_file, status = report(args.repo, resolved.stdout.strip(), by_file)
    os.makedirs(os.path.dirname(os.path.abspath(args.out)), exist_ok=True)
    for path, content in ((args.out, lines), (by_file, tests_by_file)):
        with open(path, 'w', encoding='utf-8') as f:
            f.write('\n'.join(content) + '\n')
    print('\n'.join(lines))
    print(f'count-lines: written to {args.out} and {by_file}', file=sys.stderr)
    return status


if __name__ == '__main__':
    sys.exit(main())
