#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/stacked-docblocks.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: a class whose own comment and method each carry one doc comment.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Money" "$d/web/src/app"
  printf '<?php\n\n/*\n * SPDX\n */\n\n/** Adds amounts. */\nfinal class Sum\n{\n    /**\n     * The sum.\n     *\n     * @param string $a one amount\n     */\n    public function of(string $a): string\n    {\n        return $a; /** as it is */\n    }\n\n    /** The other. */\n    public function other(): void {}\n}\n' > "$d/api/src/Money/Sum.php"
  printf '/**\n * What this file is.\n */\n\n/** What this says. */\nexport const A = 1;\n' > "$d/web/src/app/a.ts"
  echo "$d"
}
run() { STACKED_DOCBLOCKS_FLOOR=${2:-2} bash "$GATE" --root "$1" 2>&1; }
echo "stacked-docblocks gate"

d=$(tree); out=$(run "$d"); check "one comment on each thing, a file's own kept apart by a blank line, passes" $? 0 "$out" "OK — 2 files"

d=$(tree); printf '<?php\nfinal class Two\n{\n    /** What it is. */\n    /** @param string $a */\n    public function of(string $a): void {}\n}\n' > "$d/api/src/Money/Two.php"
out=$(run "$d"); check "two one-line comments are refused with the second one's line" $? 1 "$out" "api/src/Money/Two.php:5"

d=$(tree); mkdir -p "$d/api/tests"; printf '<?php\n    /**\n     * Left behind.\n     */\n    /**\n     * Its own.\n     */\n    public function a(): void {}\n' > "$d/api/tests/ATest.php"
out=$(run "$d"); check "two blocks are refused, in the tests too" $? 1 "$out" "api/tests/ATest.php:5"

d=$(tree); printf '  /** One. */\n  /** Two. */\n  b = 1;\n' > "$d/web/src/app/b.ts"
out=$(run "$d"); check "the web is read" $? 1 "$out" "web/src/app/b.ts:2"

d=$(tree); printf '/** One. */\n/** Two. */\n' > "$d/web/src/app/types.gen.ts"
out=$(run "$d"); check "the generated types are not" $? 0 "$out" "OK — 2 files"

d=$(tree); printf '<?php\n/** Ends the file. */' > "$d/api/src/Money/End.php"; printf '<?php\n' > "$d/api/src/Money/Fine.php"
out=$(run "$d"); check "a comment ending one file is not stacked on the next file's" $? 0 "$out" "OK"

d=$(tree); out=$(run "$d" 3); check "too few files read is reported, not read as a pass" $? 1 "$out" "under the floor of 3"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
