#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/outcomes-as-toasts.sh
# The gate's own floor, read from it: a copy here would red each time it is raised.
FLOOR=$(sed -n 's/^floor=\([0-9]*\)$/\1/p' "$GATE"); [[ -n "$FLOOR" ]] || { echo "outcomes-as-toasts.sh says no floor"; exit 1; }
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() { local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x"; echo "$d"; }
# The gate over a small tree: its own floor, and the page states the case speaks of (those its lines carry, by default).
run() { bash "$GATE" --root "$1" --floor 1 --states "${2-}" 2>&1; }
echo "outcomes-as-toasts gate"
d=$(repo); printf '@if (saved()) {\n  <p\n    role="status"\n    data-testid="x-saved"\n  >{{ %s }}</p>\n}\n' "'x.saved' | translate" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(run "$d"); check "an inline outcome line is caught, by file, line and test id" $? 1 "$out" "web/src/app/x/a.html:2 x-saved"
d=$(repo); printf "@Component({ template: \`<div role=\"status\" data-testid=\"x-recorded\">ok</div>\` })\nexport class A {}\n" > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(run "$d"); check "an inline component template is read too" $? 1 "$out" "web/src/app/x/a.ts:1 x-recorded"
d=$(repo); printf '<p role="status" data-testid="login-expired">x</p>\n<p role="status" data-testid="signup-sent">x</p>\n' > "$d/web/src/app/x/a.html"; printf '<p role="status">x</p>\n' > "$d/web/src/app/x/a.spec.ts"; git -C "$d" add -A
out=$(run "$d" "login-expired signup-sent"); check "a status naming the page's own state is allowed, and specs are not read" $? 0 "$out" "OK — 2 status lines, all page states"
d=$(repo); printf '<p role="status">x</p>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(run "$d"); check "a status without a test id cannot claim to be a page state" $? 1 "$out" "web/src/app/x/a.html:1 (no test id)"
d=$(repo); printf "<span role=\"status\" [attr.data-testid]=\"testId() + '-changes'\">x</span>\n" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(run "$d" "*-changes"); check "a test id bound from a prefix is read by its fixed end, and a page state named so passes" $? 0 "$out" "OK — 1 status lines"
d=$(repo); printf "<span role=\"status\" [attr.data-testid]=\"testId() + '-saved'\">x</span>\n" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(run "$d"); check "a bound test id whose end is no page state is caught" $? 1 "$out" "web/src/app/x/a.html:1 *-saved"
d=$(repo); out=$(run "$d"); check "an empty tree is reported, not read as a pass over nothing" $? 1 "$out" "read 0 status line(s), below the floor of 1"
d=$(repo); printf '<p role="status" data-testid="login-expired">x</p>\n<app-read-failed testId="signup-sent" />\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(run "$d" "login-expired signup-sent"); check "a page state no status line carries any more is named, its reason gone with it" $? 1 "$out" "signup-sent"
out=$(bash "$GATE" --root "$d" 2>&1); check "fewer lines than the tree holds today are refused" $? 1 "$out" "below the floor of $FLOOR"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
