#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/doc-comments.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: a PHP class with its header and its methods' comments, a component's beside it.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Money" "$d/api/tests" "$d/api/migrations" "$d/web/src/app/api" "$d/web/e2e"
  printf '<?php\n\n/*\n * SPDX-License-Identifier: AGPL-3.0-or-later\n */\n\n/** Adds amounts. */\nfinal class Sum\n{\n    /** Both, added. */\n    public function of(): string\n    {\n        return "0";\n    }\n\n    /**\n     * One.\n     *\n     * @return string its text\n     */\n    public function one(): string\n    {\n        return "1";\n    }\n}\n' > "$d/api/src/Money/Sum.php"
  printf '/** What this file is. */\n\n/** One card. */\nexport class Card {}\n' > "$d/web/src/app/card.ts"
  printf '<?php\n' | tee "$d/api/tests/SumTest.php" > "$d/api/migrations/Version1.php"; printf 'export {};\n' > "$d/web/e2e/card.spec.ts"
  echo "$d"
}
run() { DOC_COMMENTS_FLOOR=${2:-5} bash "$GATE" --root "$1" 2>&1; }
echo "doc-comments gate"

d=$(tree); out=$(run "$d"); check "comments each above their subject pass, a file's header apart" $? 0 "$out" "each of 5 doc comments"

d=$(tree); printf '<?php\n/** Whole days between two. */\n/** Whether they were told. */\nfunction told() {}\n' > "$d/api/src/Money/Days.php"
out=$(run "$d"); check "two in a row are refused with the file and the second's line" $? 1 "$out" "api/src/Money/Days.php:3"

d=$(tree); printf '<?php\nclass T\n{\n    /**\n     * Pays it.\n     */\n    /**\n     * @throws Refused\n     */\n    function pay() {}\n}\n' > "$d/api/tests/PayTest.php"
out=$(run "$d"); check "two of several lines are refused, in the tests too" $? 1 "$out" "api/tests/PayTest.php:7"

d=$(tree); printf 'export interface Row {\n  /** Its name. */\n  /** Its day. */\n  day: string;\n}\n' > "$d/web/src/app/row.ts"
out=$(run "$d"); check "the web's are read as the API's" $? 1 "$out" "web/src/app/row.ts:3"

d=$(tree); printf '/** Made. */\n/** By a tool. */\nexport type A = 1;\n' > "$d/web/src/app/api/types.gen.ts"
out=$(run "$d"); check "the generated types are not read" $? 0 "$out" "OK"

d=$(tree); out=$(run "$d" 6); check "fewer comments than the floor is refused: the sources are no longer read" $? 1 "$out" "fewer than the floor of 6"

d=$(tree); rm "$d/web/e2e/card.spec.ts"
out=$(run "$d"); check "a folder with nothing to read is refused, not skipped" $? 1 "$out" "found no .ts file in web/e2e"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
