#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
# None of the machine's own git settings: a developer's commit.gpgsign would sign the fixtures with a real key.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/named-scripts.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # "path:line" pairs, each line appended to <path>; scripts/gates/held.sh is always there
  local d entry; d=$(mktemp -d); mkdir -p "$d/scripts/gates"; echo x > "$d/scripts/gates/held.sh"
  for entry in "$@"; do mkdir -p "$d/$(dirname "${entry%%:*}")"; printf '%s\n' "${entry#*:}" >> "$d/${entry%%:*}"; done
  git -C "$d" init -q; git -C "$d" add -A
  echo "$d"
}
run() { bash "$GATE" --root "$1" --floor "${2:-1}" 2>&1; }

echo "named-scripts gate"
d=$(tree "web/a.ts:// held by scripts/gates/held.sh" "compose.yaml:# (scripts/gates/held.sh, docs/START.md)" "docs/START.md:Run \`bash scripts/gates/held.sh\`.")
out=$(run "$d"); check "a script named and in the tree passes" $? 0 "$out" "OK — 1 scripts"
d=$(tree "scripts/deploy/x.sh:# (scripts/gates/gone.sh), so a changed file recreates it")
out=$(run "$d"); check "one that is not is named, with where" $? 1 "$out" "scripts/deploy/x.sh:1 names scripts/gates/gone.sh, which is not in the tree"
d=$(tree "api/a.php:// held by scripts/gates/held.sh and infra/gone.yaml")
out=$(run "$d"); check "  the second path of a line too" $? 1 "$out" "api/a.php:1 names infra/gone.yaml"
d=$(tree "docs/RUNBOOK.md:see scripts/gone.sh")
out=$(run "$d"); check "  a guide's too" $? 1 "$out" "docs/RUNBOOK.md:1 names scripts/gone.sh"
d=$(tree "compose.yaml:# scripts/gates/held.sh" "docs/SPEC.md:then scripts/gone.sh" "scripts/gates/tests/x.test.sh:echo x > scripts/gone.sh" "web/node/scripts/other.sh:x" "web/b.ts:// web/node/scripts/other.sh")
out=$(run "$d"); check "a dated document, a test's fixture and a longer path are not read" $? 0 "$out" "OK"
out=$(run "$d" 5); check "fewer paths than the floor is a failure" $? 1 "$out" "below the floor of 5"
out=$(bash "$GATE" --root "$TMPDIR" 2>&1); check "a folder git does not know is a failure, never a pass" $? 1 "$out" "could not be listed"

echo "named-scripts gate: $pass passed, $fail failed"
((fail == 0))
