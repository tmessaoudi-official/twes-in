#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
GATE=$HERE/e2e-run-tokens.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # "path:line" pairs, each line appended to web/<path>
  local d; d=$(mktemp -d); mkdir -p "$d/web/e2e" "$d/web/e2e-gallery" "$d/web/node_modules/x" "$d/web/src"
  for entry in "$@"; do printf '%s\n' "${entry#*:}" >> "$d/web/${entry%%:*}"; done
  echo "$d"
}

echo "e2e-run-tokens gate"
d=$(tree "e2e/a.spec.ts:const run = runToken();" "e2e/b.spec.ts:const run = runDigits(); const other = runToken();" \
  "e2e/run.ts: * never \`Date.now().toString(36)\`, whose letters change a name's width.")
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "the run's digits pass, and a comment naming the refused form is not code" $? 0 "$out" "OK — 3 uses"

d=$(tree "e2e/a.spec.ts:const run = runToken();" "e2e/b.spec.ts:  const run = Date.now().toString(36).toUpperCase();")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a base-36 token is named with its file and line" $? 1 "$out" "web/e2e/b.spec.ts:1 names its records in base-36"

d=$(tree "e2e/a.spec.ts:const run = runToken();" "e2e-gallery/c.spec.ts:const id = Math.random().toString(36);")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a sibling suite's folder is read too" $? 1 "$out" "web/e2e-gallery/c.spec.ts:1"

d=$(tree "e2e/a.spec.ts:const run = runToken(); // not Date.now().toString(36)")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a trailing comment is not code" $? 0 "$out" "OK — 1 uses"

d=$(tree "e2e/a.spec.ts:const run = runToken();" "src/x.ts:const v = Date.now().toString(36);" "node_modules/x/y.ts:Date.now().toString(36)")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "the application and its dependencies are not the suites" $? 0 "$out" "OK — 1 uses"

d=$(tree "e2e/a.spec.ts:const run = runToken();")
out=$(bash "$GATE" --root "$d" --floor 5 2>&1); check "fewer uses than the floor fail rather than pass on nothing" $? 1 "$out" "below the floor of 5"

echo "e2e-run-tokens gate: $pass passed, $fail failed"
((fail == 0))
