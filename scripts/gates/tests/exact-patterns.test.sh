#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/exact-patterns.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree with two patterns held to their very end, one of them written with another delimiter and another flag.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Licensing"
  cat > "$d/api/src/Licensing/Terms.php" <<'PHP'
<?php
private const string CURRENCY = '/^[A-Z]{3}$/D';
if (1 !== preg_match('#^[a-z/]+$#uD', $path)) { throw new Refused(); }
PHP
  echo "$d"
}
add() { printf '<?php\n%s\n' "$2" > "$1/api/src/Licensing/Added.php"; }
run() { bash "$GATE" --root "$1" --floor 1 2>&1; }
echo "exact-patterns gate"

d=$(tree); out=$(run "$d"); check "patterns held to their very end pass, and are counted" $? 0 "$out" "OK — 2"

d=$(tree); add "$d" "private const string AMOUNT = '/^[0-9]+\$/';"
out=$(run "$d"); check "a pattern letting a last line feed through is refused with its file and line" $? 1 "$out" "api/src/Licensing/Added.php:2"

d=$(tree); add "$d" "return 1 === preg_match('#^(?:'.\$pattern.')\$#u', \$value);"
out=$(run "$d"); check "another delimiter, a pattern built at run time and another flag are held to the same" $? 1 "$out" "Added.php:2"

d=$(tree); add "$d" "return 1 === preg_match(\"/^[a-z]+\$/\", \$value);"
out=$(run "$d"); check "a pattern between double quotes is held to the same" $? 1 "$out" "Added.php:2"

d=$(tree); add "$d" "if (preg_match('/^[a-z]+\$/D', \$a) && preg_match('/^[0-9]+\$/', \$b)) {}"
out=$(run "$d"); check "the second pattern of a line is read too" $? 1 "$out" "Added.php:2"

d=$(tree); add "$d" "preg_match('/\\\$/', \$price);"
out=$(run "$d"); check "an escaped dollar sign is a dollar sign, not an end" $? 0 "$out" "OK — 2"

d=$(tree); add "$d" "// line-end: a line read with its own end
preg_match('/^[a-z]+\$/', \$line);"
out=$(run "$d"); check "a reason on the line above passes" $? 0 "$out" "OK — 3"

d=$(tree); add "$d" "preg_match('/^[a-z]+\$/', \$line); // line-end:"
out=$(run "$d"); check "a reason left empty is no reason" $? 1 "$out" "Added.php:2"

d=$(tree); add "$d" "/**
 * A name matches '/^[a-z]+\$/'.
 */"
out=$(run "$d"); check "a pattern named in a comment is no pattern" $? 0 "$out" "OK — 2"

d=$(tree); rm -r "$d/api/src"
out=$(run "$d"); check "a missing api/src is refused, not skipped" $? 1 "$out" "found no api/src"

d=$(tree); out=$(bash "$GATE" --root "$d" --floor 5 2>&1); check "fewer patterns than the floor is refused, not passed" $? 1 "$out" "under the floor of 5"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
