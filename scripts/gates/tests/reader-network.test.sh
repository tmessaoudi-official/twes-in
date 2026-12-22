#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/reader-network.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: the canon, one reader on it, the interceptor allowed, a spec testing status 0.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/web/src/app/shared/errors" "$d/web/src/app/shared/submissions" "$d/web/src/app/things"
  printf "export function isUnreachable(error: unknown): boolean {\n  return UNREACHABLE.has(status);\n}\n" > "$d/web/src/app/shared/errors/unknown-refusal-api.ts"
  printf "function codeOf(error: unknown) {\n  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) return failureOf(error);\n}\n" > "$d/web/src/app/things/things-api.ts"
  printf "const code = (error: unknown) => (error instanceof ThingsRefused ? error.code : failureOf(error));\n" > "$d/web/src/app/things/things-facade.ts"
  printf "function stillUnanswered(error: HttpErrorResponse) {\n  return error.status === 0 || error.status >= 500;\n}\n" > "$d/web/src/app/shared/submissions/submission-interceptor.ts"
  printf "it('reads', () => expect(error.status === 0).toBe(true));\n" > "$d/web/src/app/things/things-api.spec.ts"
  echo "$d"
}
run() { bash "$GATE" --root "$1" --floor "${2:-1}" 2>&1; }
echo "reader-network gate"

d=$(tree); out=$(run "$d"); check "readers on the rule, the interceptor and a spec pass" $? 0 "$out" "OK — 4 sources read, 2 decide the network through isUnreachable or failureOf"

d=$(tree); printf "function codeOf(error: HttpErrorResponse) {\n  if (error.status === 0) return 'network';\n}\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "a reader testing status === 0 is refused with its file and line" $? 1 "$out" "web/src/app/things/other-api.ts:2"

d=$(tree); printf "const named = error instanceof HttpErrorResponse && error.status > 0;\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "a reader testing status > 0 is refused" $? 1 "$out" "other-api.ts:1"

d=$(tree); printf "if (error.status!==0) read();\n" > "$d/web/src/app/things/other-facade.ts"
out=$(run "$d"); check "a test without spaces, in any source, is refused" $? 1 "$out" "other-facade.ts:1"

d=$(tree); printf "if (error.status === 0) return;\n" > "$d/web/src/app/shared/submissions/other-interceptor.ts"
out=$(run "$d"); check "only the interceptor named is allowed, not its folder" $? 1 "$out" "other-interceptor.ts:1"

d=$(tree); printf "if (error.status === 404) return;\nif (raw.statusCode === 0) return;\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "another status is not counted" $? 0 "$out" "none by the status alone"

d=$(tree); out=$(run "$d" 3); check "fewer readers on the rule than the floor is refused" $? 1 "$out" "below the floor of 3"

d=$(mktemp -d); out=$(bash "$GATE" --root "$d" 2>&1); check "a tree without web/src/app is refused" $? 1 "$out" "found no web/src/app"

d=$(tree); printf "const code = (error: unknown) => (error instanceof ThingsRefused ? error.code : 'network');\n" > "$d/web/src/app/things/things-facade.ts"
out=$(run "$d"); check "a facade saying anything but its refusal as the network is refused" $? 1 "$out" "web/src/app/things/things-facade.ts:1"

d=$(tree); printf "x;\nthrow refusedFor(error, new ThingsRefused('network'));\n" > "$d/web/src/app/things/other-facade.ts"
out=$(run "$d"); check "a refusal made of the network for any failure is refused" $? 1 "$out" "other-facade.ts:2"

d=$(tree); printf "function codeOf(error: unknown) {\n  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {\n    return 'network';\n  }\n}\n" > "$d/web/src/app/things/things-api.ts"
out=$(run "$d"); check "a reader's guard saying any failure as the network on the next line is refused" $? 1 "$out" "things-api.ts:3"

d=$(tree); printf "if (!(error instanceof HttpErrorResponse)) return 'network';\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "a guard saying a fault as the network on its own line is refused" $? 1 "$out" "other-api.ts:1"

d=$(tree); printf "  // network-kept: the phone keeps its send.\n  if (!(error instanceof HttpErrorResponse)) return 'network';\nconst c = error instanceof PairingRefused ? error.reason : 'network'; // network-kept: retried\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "a fallback saying network-kept on its line or the one above passes" $? 0 "$out" "none saying a fault as the network"

d=$(tree); printf "const state = requestState((error) =>\n  error instanceof ThingsRefused\n    ? error.code\n    : 'network',\n);\n" > "$d/web/src/app/things/things-facade.ts"
out=$(run "$d"); check "a fallback wrapped over lines, as prettier lays a long one out, is refused at the line saying the network" $? 1 "$out" "web/src/app/things/things-facade.ts:4"

d=$(tree); printf "const state = (error) =>\n  error instanceof OtherRefused\n    ? unreadPart('places', error.code)\n    : error instanceof ThingsRefused\n      ? error.code\n      : // network-kept: the phone keeps its send.\n        'network';\n" > "$d/web/src/app/things/other-facade.ts"
out=$(run "$d"); check "a wrapped fallback that says why on the line above passes" $? 0 "$out" "none saying a fault as the network"

# Whatever stands in the branch of the refusal, the branch after it is what says the network.
saying() { # what, the expression, its line
  local d out; d=$(tree); printf '%b\n' "$2" > "$d/web/src/app/things/things-facade.ts"
  out=$(run "$d"); check "$1" $? 1 "$out" "web/src/app/things/things-facade.ts:$3"
}
saying "a fallback after a code with a default is refused" "const c = error instanceof ThingsRefused ? (error.code ?? 'invalid') : 'network';" 1
saying "  and after one that may be missing" "const c = error instanceof ThingsRefused\n  ? error.refusal?.code\n  : 'network';" 3
saying "  and after a choice of its own" "const c = error instanceof ThingsRefused ? (error.gone ? 'gone' : 'invalid') : 'network';" 1
saying "  in parentheses or not" "const c = error instanceof ThingsRefused\n  ? error.gone\n    ? 'gone'\n    : 'invalid'\n  : 'network';" 5
saying "  and after an object, or a text holding a colon" "const c = error instanceof ThingsRefused ? { code: 'a?b', of: texts['x: y'] } : 'network';" 1
saying "  and when the refusal is asked something more" "const c = error instanceof ThingsRefused && error.code !== null ? error.code : 'network';" 1

d=$(tree); printf "const c = error instanceof ThingsRefused ? error.code : isUnreachable(error) ? 'network' : failureOf(error);\nconst u = error instanceof ThingsRefused ? (gone(error) ? 'gone' : 'network') : failureOf(error);\ntype T = { a?: string; b: 'network' };\nif (error instanceof ThingsRefused) {\n  said = away ? 'gone' : 'network';\n}\n" > "$d/web/src/app/things/things-facade.ts"
out=$(run "$d"); check "the network said for an unreachable answer, or inside the refusal's own branch, passes" $? 0 "$out" "none saying a fault as the network"

d=$(tree); printf "x;\nthrow refusedFor(\n  error,\n  new ThingsRefused(\n    'network',\n  ),\n);\n" > "$d/web/src/app/things/other-facade.ts"
out=$(run "$d"); check "a refusal made of the network over several lines is refused" $? 1 "$out" "other-facade.ts:5"

d=$(tree); printf "function codeOf(error: unknown) {\n  if (\n    !(error instanceof HttpErrorResponse) ||\n    isUnreachable(error)\n  ) {\n    seen(error);\n\n    return 'network';\n  }\n  return error.status === 404 ? 'gone' : 'invalid';\n}\n" > "$d/web/src/app/things/things-api.ts"
out=$(run "$d"); check "a guard's whole block is read, however far down it says the network" $? 1 "$out" "things-api.ts:8"

d=$(tree); printf "// network-kept: the phone keeps its send.\nif (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {\n  seen(error);\n  return 'network';\n}\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "a guard that says why above it speaks for its whole block" $? 0 "$out" "none saying a fault as the network"

d=$(tree); printf "function codeOf(error: unknown) {\n  if (!(error instanceof HttpErrorResponse)) return failureOf(error);\n  if (isUnreachable(error)) return 'network';\n}\n" > "$d/web/src/app/things/things-api.ts"
out=$(run "$d"); check "what follows the guard's own statement is not the guard's" $? 0 "$out" "none saying a fault as the network"

d=$(tree); printf "if (isUnreachable(error)) return 'network';\nconst state = 'network';\n" > "$d/web/src/app/things/other-api.ts"
out=$(run "$d"); check "the network said for an unreachable answer passes" $? 0 "$out" "none saying a fault as the network"

echo "$pass passed, $fail failed"
((fail == 0))
