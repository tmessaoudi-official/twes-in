#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/refusal-prose-read.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: an adapter reading a reason, one keeping a sentence whole.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/web/src/app/things" "$d/web/e2e"
  cat > "$d/web/src/app/things/things-api.ts" <<'TS'
// Never by its sentence: detail.startsWith('thing_gone:') once told it.
/** `detail.split(':')` neither. */
export const gone = (body: unknown) => refusalsIn(body).some((refusal) => refusal.reason === 'thing_gone');
export const isProof = (detail: unknown) => detail === PROOF_REQUIRED;
export const dialog = { message: 'things.ask.message' };
export const kept = Array.from(report.message).slice(0, 10);
TS
  printf "export const held = 1;\n" > "$d/web/e2e/helper.ts"
  echo "$d"
}
run() { PROSE_READ_FLOOR=2 bash "$GATE" --root "$1" 2>&1; }
echo "refusal-prose-read gate"

d=$(tree); out=$(run "$d"); check "a refusal read by its reason passes, and a comment, a whole value compared and a text cut to fit with it" $? 0 "$out" "OK"

for read in "detail.startsWith('x:')" "detail?.includes('x')" "(detail as string).indexOf(':')" "error.error.detail.split(':')[0]" "detail.slice(0, colon)" "/^x:/.test(detail)" "/^x:/.exec(body.detail)" "violation.message.startsWith('x')" "detail.trim().match(/x/)"; do
  d=$(tree); printf "const a = 1;\nexport const read = %s;\n" "$read" > "$d/web/src/app/things/read.ts"
  out=$(run "$d"); check "refused with its file and line: $read" $? 1 "$out" "read.ts:2"
done

d=$(tree); printf "const said =\n  typeof detail === 'string' &&\n  detail\n    .startsWith('x:');\n" > "$d/web/src/app/things/split.ts"
out=$(run "$d"); check "a call written over two lines is refused at its first" $? 1 "$out" "split.ts:3"

d=$(tree); printf "export const held = detail.startsWith('x:');\n" > "$d/web/e2e/step.ts"
out=$(run "$d"); check "a browser test's helper is read too" $? 1 "$out" "web/e2e/step.ts:1"

d=$(tree); printf "// prose-read: the browser's own message, which no code names\nexport const lost = error.message.includes('chunk');\n" > "$d/web/src/app/things/said.ts"
out=$(run "$d"); check "a sentence read with its reason above passes" $? 0 "$out" "OK"

d=$(tree); printf "expect(detail.startsWith('x:')).toBe(true);\n" > "$d/web/src/app/things/things-api.spec.ts"
out=$(run "$d"); check "a spec, which writes such bodies, is left" $? 0 "$out" "OK"

d=$(tree); out=$(PROSE_READ_FLOOR=3 bash "$GATE" --root "$d" 2>&1); check "under the floor of files read, the gate is blind and reds" $? 1 "$out" "floor"

d=$(mktemp -d); out=$(run "$d"); check "a tree with no web/src/app reds" $? 1 "$out" "no web/src/app"

echo "refusal-prose-read: $pass passed, $fail failed"
((fail == 0))
