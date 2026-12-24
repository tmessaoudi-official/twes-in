#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/test-tmpdir.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A repository holding two tests that stop when their temporary folder cannot be made, and the runner that does too.
tree() {
  local d; d=$(mktemp -d) || return 1; mkdir -p "$d/scripts/gates/tests" "$d/scripts/tests"
  local good='TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap '"'"'rm -rf "$TMPDIR"'"'"' EXIT'
  printf '#!/usr/bin/env bash\nset -uo pipefail\n%s\necho ok\n' "$good" > "$d/scripts/gates/tests/one.test.sh"
  printf '#!/usr/bin/env bash\n%s\necho ok\n' "$good" > "$d/scripts/tests/two.test.sh"
  printf '#!/usr/bin/env bash\nown=$(mktemp -d) || { echo "no folder" >&2; exit 2; }\n' > "$d/scripts/gates/tests/no-leftovers.sh"
  git -C "$d" init -q && git -C "$d" add -A
  echo "$d"
}
# Every test of the tree is on its gate list, unless the case wrote a list of its own.
run() {
  local list=$1/scripts/gate/licences.list
  [[ -f "$list" ]] || { mkdir -p "${list%/*}"; git -C "$1" ls-files -- '*.test.sh' | sed 's/^/test parallel bash /' > "$list"; }
  bash "$GATE" --root "$1" --floor "${2:-2}" 2>&1
}
echo "test-tmpdir gate"

d=$(tree); out=$(run "$d"); check "tests that stop when mktemp fails pass" $? 0 "$out" "OK"

d=$(tree); sed -i 's/ || exit 1;/;/' "$d/scripts/tests/two.test.sh"
out=$(run "$d"); check "an unchecked TMPDIR=\$(mktemp -d) is refused with its file" $? 1 "$out" "scripts/tests/two.test.sh"

d=$(tree); printf '#!/usr/bin/env bash\necho no folder made\n' > "$d/scripts/gates/tests/one.test.sh"
out=$(run "$d"); check "a test with no temporary folder line is refused" $? 1 "$out" "one.test.sh"

d=$(tree); sed -i 's/ || exit 1;/ || true;/' "$d/scripts/gates/tests/one.test.sh"
out=$(run "$d"); check "  a check that goes on (|| true) is no check" $? 1 "$out" "one.test.sh"

d=$(tree); printf '#!/usr/bin/env bash\nown=$(mktemp -d)\n' > "$d/scripts/gates/tests/no-leftovers.sh"
out=$(run "$d"); check "the runner's own unchecked mktemp is refused too" $? 1 "$out" "no-leftovers.sh"

d=$(tree); printf '#!/usr/bin/env bash\necho untracked\n' > "$d/scripts/tests/three.test.sh"
out=$(run "$d"); check "a staged-only enumeration: an untracked test is not read" $? 0 "$out" "OK"

d=$(tree); out=$(run "$d" 3); check "fewer tests than the floor is refused, not read as all clean" $? 1 "$out" "floor"

# Tests elsewhere (infra/**/tests, scripts/<area>/tests) need no TMPDIR line, but any folder they make at the top
# stops them when it cannot be made.
d=$(tree); mkdir -p "$d/infra/web/tests"; printf '#!/usr/bin/env bash\ndir=$(mktemp -d)\nprintf x > "$dir/echo.conf"\n' > "$d/infra/web/tests/log.test.sh"; git -C "$d" add -A
out=$(run "$d"); check "an unchecked top-level dir=\$(mktemp -d) anywhere is refused" $? 1 "$out" "infra/web/tests/log.test.sh"

d=$(tree); mkdir -p "$d/scripts/release/tests"; printf '#!/usr/bin/env bash\nTMPDIR=$(mktemp -d); export TMPDIR\n' > "$d/scripts/release/tests/tag.test.sh"; git -C "$d" add -A
out=$(run "$d"); check "  an unchecked TMPDIR line outside the two folders too" $? 1 "$out" "scripts/release/tests/tag.test.sh"

d=$(tree); mkdir -p "$d/infra/web/tests"; printf '#!/usr/bin/env bash\ndir=$(mktemp -d) || exit 1\necho ok\n' > "$d/infra/web/tests/log.test.sh"; git -C "$d" add -A
out=$(run "$d"); check "  one that stops passes, with no TMPDIR line asked of it" $? 0 "$out" "OK"

d=$(tree); mkdir -p "$d/.claude/hooks/tests"; printf '#!/usr/bin/env bash\nmkdir -p "$ROOT/var"; TMP=$(mktemp -d "$ROOT/var/hook.XXXXXX"); trap x EXIT\n' > "$d/.claude/hooks/tests/lint.test.sh"; git -C "$d" add -A
out=$(run "$d"); check "  a folder made after another command, from a template of its own, is read too" $? 1 "$out" ".claude/hooks/tests/lint.test.sh"

d=$(tree); mkdir -p "$d/.claude/hooks/tests"; printf '#!/usr/bin/env bash\nTMP=$(mktemp -d "$ROOT/var/hook.XXXXXX") || exit 1\n' > "$d/.claude/hooks/tests/lint.test.sh"; git -C "$d" add -A
out=$(run "$d"); check "  and passes once it stops" $? 0 "$out" "OK"

# A test nothing runs guards nothing: every one is a line of the list the gate and CI run, under the name that finds it.
d=$(tree); mkdir -p "$d/scripts/gate"; printf 'test parallel bash scripts/gates/tests/no-leftovers.sh scripts/gates/tests/one.test.sh\n# scripts/tests/two.test.sh\n' > "$d/scripts/gate/licences.list"; git -C "$d" add -A
out=$(run "$d"); check "a test the gate's list does not run is refused, a comment naming it or not" $? 1 "$out" "scripts/tests/two.test.sh: no line of scripts/gate/licences.list runs it"
printf 'test parallel bash scripts/gates/tests/no-leftovers.sh scripts/tests/two.test.sh\n' >> "$d/scripts/gate/licences.list"
out=$(run "$d"); check "  listed, it passes" $? 0 "$out" "OK"

d=$(tree); mkdir -p "$d/scripts/gate"; : > "$d/scripts/gate/licences.list"
out=$(run "$d"); check "  a list that names no test is refused" $? 1 "$out" "scripts/gates/tests/one.test.sh: no line"

d=$(tree); mkdir -p "$d/.claude/hooks"; printf '#!/usr/bin/env bash\necho ok\n' > "$d/.claude/hooks/test-lint.sh"; printf '#!/usr/bin/env bash\necho gate\n' > "$d/scripts/gates/test-clock.sh"; git -C "$d" add -A
out=$(run "$d"); check "a test under another name, which no enumeration finds, is refused" $? 1 "$out" ".claude/hooks/test-lint.sh: a shell test is named <subject>.test.sh"
[[ "$out" != *"test-clock.sh: a shell test is named"* ]]; check "  a gate about tests is no test" $? 0 "$out" ""

# A gate nothing runs holds nothing: its test goes on passing on its fixtures while the tree is never read.
d=$(tree); mkdir -p "$d/scripts/gate"; printf '#!/usr/bin/env bash\necho OK\n' > "$d/scripts/gates/one.sh"
printf '<?php echo "OK";\n' > "$d/scripts/gates/two.php"; printf '<?php echo "OK";\n' > "$d/scripts/gates/production-image.php"; git -C "$d" add -A
printf '%s\n' 'test parallel bash scripts/gates/tests/one.test.sh' 'test parallel bash scripts/tests/two.test.sh' \
  'gate parallel bash scripts/gates/one.sh' 'gate serial php scripts/gates/two.php --all' > "$d/scripts/gate/licences.list"
out=$(run "$d"); check "every gate on the list passes, the one a job of its own runs aside" $? 0 "$out" "2 gates"
sed -i 's/^gate parallel/test parallel/' "$d/scripts/gate/licences.list"
out=$(run "$d"); check "  one a test's line alone names is refused" $? 1 "$out" "scripts/gates/one.sh: no gate line of scripts/gate/licences.list runs it"
sed -i '/two\.php/d' "$d/scripts/gate/licences.list"
out=$(run "$d"); check "  a PHP gate too" $? 1 "$out" "scripts/gates/two.php: no gate line"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
