#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
# None of the machine's own git settings: a developer's commit.gpgsign would sign the fixtures with a real key.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/stats/count-lines.py
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# The report with every run of spaces made one, so a row reads « PHP 6 4 2 2 2 » whatever its column widths.
count() { local out; out=$(python3 -I "$SCRIPT" --repo "$d" "$@" 2>&1); local s=$?; printf '%s' "$out" | tr -s ' ' > "$TMPDIR/out"; return $s; }
commit() { git -C "$d" add -A && git -C "$d" -c user.name=T -c user.email=t@example.com commit -qm "$1"; }
echo "count-lines"

d=$TMPDIR/repo; mkdir -p "$d"; git -C "$d" init -q
mkdir -p "$d/api/src" "$d/api/tests" "$d/web/src/app" "$d/web/public/i18n" "$d/docs" "$d/scripts"
# Hand-counted: every line git counts, « code » the lines neither blank nor a comment.
printf '<?php\n// a comment\n\nfinal class A {}\n' > "$d/api/src/A.php"              # 4 lines, 2 code
printf '<?php\n// old\n' > "$d/api/src/Old.php"                                       # 2 lines, 1 code
printf '<?php\nfinal class ATest {}\n' > "$d/api/tests/ATest.php"                     # test: 2 lines, 2 code
printf 'export const x = 1;\n/* note */\nexport const y = 2;' > "$d/web/src/app/x.ts"  # no last newline: 3 lines, 2 code
printf "it('x', () => {});\n" > "$d/web/src/app/x.spec.ts"                            # test: 1 line, 1 code
printf '<p>x</p>\n<!-- c -->\n' > "$d/web/src/app/x.html"                             # 2 lines, 1 code
printf '{\n  "a": "b"\n}\n' > "$d/web/public/i18n/fr.json"                            # texts: 3 lines
printf '# A\n\ntext\n' > "$d/docs/a.md"                                               # docs: 3 lines
printf 'services: {}\n' > "$d/compose.yaml"                                           # config: 1 line
printf 'all:\n\ttrue\n' > "$d/Makefile"                                               # 2 lines, 2 code
printf '#!/usr/bin/env bash\necho hi\n' > "$d/scripts/x.sh"                           # 2 lines, 1 code
printf 'one\ntwo\n' > "$d/notes.txt"                                                  # another kind: 2 lines
printf 'caf\351\nbar\n' > "$d/latin.txt"                                              # not UTF-8, no NUL: 2 lines
printf 'a\nb\nc\nd\ne\n' > "$d/api/composer.lock"                                     # left out: a lock file
printf 'MIT\n\ntext\n' > "$d/LICENSE"                                                 # left out: a licence text
printf '\211PNG\000\001\n\002\n' > "$d/web/public/logo.png"                           # binary: a NUL, no lines
commit first; first=$(git -C "$d" rev-parse HEAD)

# The second commit: an edit, a deletion, a new file and a rename INTO an excluded path, which leaves the count.
printf '<?php\n// a comment\n\nfinal class A\n{\n}\n' > "$d/api/src/A.php"             # +3 -1: 6 lines, 4 code
git -C "$d" rm -q notes.txt                                                          # -2
printf 'export const z = 3;\n' > "$d/web/src/app/y.ts"                                # +1
mkdir -p "$d/web/src/third-party"; git -C "$d" mv api/src/Old.php web/src/third-party/Old.php  # -2
commit second
# Neither a working-tree edit nor an untracked file is counted: the tool reads the commit.
printf 'export const w = 4;\n' >> "$d/web/src/app/y.ts"; printf 'x\n' > "$d/untracked.ts"

count --out "$TMPDIR/r.txt"; s=$?
out=$(cat "$TMPDIR/out")
check "the API's PHP: app lines, app code, test lines, test code, files" $s 0 "$out" "PHP 6 4 2 2 2"
check "the web's TypeScript, a file without its last newline counted as git does" $s 0 "$out" "TypeScript 4 3 1 1 3"
check "a comment in HTML is no code" $s 0 "$out" "HTML 2 1 0 0 1"
check "a shell script's shebang reads as a comment" $s 0 "$out" "Shell 2 1 0 0 1"
check "the Makefile is its own kind" $s 0 "$out" "Makefile 2 2 0 0 1"
check "texts, docs and config outside the code total" $s 0 "$out" "screen, mail and document texts (fr/en/ar) 3 lines 1 files"
check "the standing total: code, tests, texts, docs and config" $s 0 "$out" "TOTAL 26 lines 11 files"
check "other kinds of ours: the text file that is not UTF-8, no lock, licence or binary" $s 0 "$out" "other kinds of ours 2 lines 1 files"
check "the history, the rename into an excluded path read as a removal" $s 0 "$out" "lines added 33"
check "  ... and what it removed" $s 0 "$out" "lines removed 5"
check "what stands equals what the history added less what it removed" $s 0 "$out" "check: what stands 28 (26 + other kinds 2) = net 28 (33 added - 5 removed)"
check "the commits counted" $s 0 "$out" "2 commits"
check "the report is written where --out says, with how to update it" $s 0 "$(tr -s ' ' < "$TMPDIR/r.txt")" "make count-lines"
check "  ... and the same numbers" $s 0 "$(tr -s ' ' < "$TMPDIR/r.txt")" "TOTAL 26 lines 11 files"

count --rev "$first" --out "$TMPDIR/r1.txt"; s=$?
out=$(cat "$TMPDIR/out")
check "another revision is counted as it was then" $s 0 "$out" "check: what stands 29 (25 + other kinds 4) = net 29 (29 added - 0 removed)"
check "  ... its old file still in its table" $s 0 "$out" "PHP 6 3 2 2 3"

# A merge whose own commit changes a line: the history reads no change in a merge, so the halves differ, and say so.
e=$TMPDIR/merge; mkdir -p "$e"; git -C "$e" init -q -b main; d=$e
printf 'a\n' > "$e/f.ts"; commit base
git -C "$e" checkout -q -b side; printf 'b\n' > "$e/g.ts"; commit side
git -C "$e" checkout -q main; printf 'c\n' > "$e/h.ts"; commit main
git -C "$e" -c user.name=T -c user.email=t@example.com merge -q --no-ff --no-commit side >/dev/null 2>&1
printf 'a\nadded in the merge\n' > "$e/f.ts"; commit merge
count --out "$TMPDIR/r2.txt"; s=$?
check "halves that differ fail, naming why they can" $s 1 "$(cat "$TMPDIR/out")" "differ by 1"
check "  ... the report written all the same" 0 0 "$(cat "$TMPDIR/r2.txt" 2>/dev/null)" "differ by 1"

# The tests: what is written at the revision, each kind with what only looks like a test or an assertion beside it.
e=$TMPDIR/tests; mkdir -p "$e/api/tests/Unit" "$e/web/src/app" "$e/web/e2e" "$e/web/eslint-rules" "$e/scripts/tests"; d=$e; git -C "$d" init -q -b main
cat > "$e/api/tests/Unit/MoneyTest.php" <<'PHP'
<?php
final class MoneyTest
{
    #[DataProvider('amounts')]
    public function testAdds(): void
    {
        self::assertSame(1, 1);
        // self::assertSame(2, 2);
        $this->assertRefused('x');
        $this->expectException(\LogicException::class);
        self::fail('not reached');
    }
    public function test_rounds(): void { static::assertTrue(true); }
    private function assertRefused(string $code): void {}
    private function testament(): void {}
}
PHP
printf '<?php\nabstract class Base { protected function assertHeld(): void { self::assertTrue(true); } }\n' > "$e/api/tests/Unit/Base.php"
cat > "$e/web/src/app/x.spec.ts" <<'TS'
describe('x', () => {
  it('one', () => { expect(1).toBe(1); http.expectOne('/a'); });
  // it('gone', () => { expect(1).toBe(1); });
  it.each([1, 2])('many %s', (n) => { expect(call).toHaveBeenCalledWith(expect.objectContaining({ n })); });
  it(
    'on lines of its own',
    () => { expect(/a/.test('a')).toBe(true); },
  );
});
TS
cat > "$e/web/e2e/a.spec.ts" <<'TS'
async function expectShown(page) { await expect(page).toBeVisible(); }
test.describe('a', () => {
  test.beforeEach(() => {});
  test('opens', async ({ page }) => {
    test.skip(isPhone, 'a phone');
    test.setTimeout(1);
    await expectShown(page);
    await expect.poll(() => 1).toBe(1);
  });
  test.skip('left aside', () => {});
});
TS
printf "new RuleTester().run('r', rule, { valid: ['a'] });\n" > "$e/web/eslint-rules/r.test.js"
cat > "$e/scripts/tests/one.test.sh" <<'SH'
#!/usr/bin/env bash
check() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "ok $1"; else fail=$((fail+1)); fi; }
# Its closing brace ends a line rather than starting one: the checks after it are read all the same.
runs() { local d=$1
  [[ -d $d ]] || { echo no; return 1; }
  (cd "$d" && true); }  # a word after it
# check "a comment" 1 1
check "one" 1 1
out=$(run); check "two on a line" $? 0
SH
cat > "$e/scripts/tests/two.test.sh" <<'SH'
#!/usr/bin/env bash
ok() { PASS=$((PASS+1)); echo "  ok $1"; }
bad() { FAIL=$((FAIL+1)); echo "  FAIL $1"; }
has() {
  if [[ "$2" == *"$3"* ]]; then ok "$1"; else bad "$1"; fi
}
[[ 1 == 1 ]] && ok "one check, said twice" || bad "one check, said twice"
has "through another" abc b
SH
commit tests
printf "it('not committed', () => { expect(1).toBe(1); });\n" >> "$e/web/src/app/x.spec.ts"
count --out "$TMPDIR/t/r.txt"; s=$?
out=$(cat "$TMPDIR/out"); by=$(tr -s ' ' < "$TMPDIR/t/tests_by_file.txt" 2>/dev/null)
check "PHPUnit: files, tests, assertions; no comment, helper, fail() or base class" $s 0 "$out" "API (PHPUnit) 1 2 4"
check "the web's specs: it.each once, a matcher is no assertion, an edit not committed is not read" $s 0 "$out" "web (specs) 1 3 4"
check "the browser's: a skip inside a test is no test" $s 0 "$out" "browser (Playwright) 1 2 3"
check "the shell's: one check a call that can pass, whatever its helper" $s 0 "$out" "shell 2 - 4"
check "a test file nothing is recognised in is counted as a file" $s 0 "$out" "lint rules 1 0 0"
check "  ... and named, never passed over" $s 0 "$out" "web/eslint-rules/r.test.js"
check "the total of them all" $s 0 "$out" "ALL TESTS 6 7 15"
check "the report says a test is counted as written, not as run" $s 0 "$out" "1 data providers and 1 it.each"
check "each file on its line, beside the report" $s 0 "$by" "4 2 api/tests/Unit/MoneyTest.php"
check "  ... a shell test has no count of tests" $s 0 "$by" "2 - scripts/tests/one.test.sh"
check "  ... the most asserted first" 0 0 "$(grep -oE '[^ ]+\.(php|ts|js|sh)$' <<< "$by" | tr '\n' ' ')" "api/tests/Unit/MoneyTest.php web/src/app/x.spec.ts web/e2e/a.spec.ts scripts/tests/one.test.sh scripts/tests/two.test.sh web/eslint-rules/r.test.js"

count --rev no-such-rev --out "$TMPDIR/r3.txt"; s=$?
check "a revision that does not exist is refused" $s 2 "$(cat "$TMPDIR/out")" "no-such-rev"

echo "$pass passed, $fail failed"
((fail == 0))
