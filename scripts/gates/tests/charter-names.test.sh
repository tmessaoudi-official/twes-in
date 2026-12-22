#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/charter-names.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # the charter's text
  local d; d=$(mktemp -d); mkdir -p "$d/.claude/agents" "$d/api/src/Shared/Domain/Service" "$d/api/src/Module/Invoices" "$d/api/tests/Architecture" "$d/docs/fiscal" "$d/scripts/gates"
  printf '%s\n' "$1" > "$d/.claude/agents/some-reviewer.md"
  touch "$d/api/src/Shared/Domain/Service/CompanyOwned.php" "$d/api/src/Module/Invoices/Invoice.php" "$d/api/tests/Architecture/CompanyColumnTest.php" "$d/docs/fiscal/TN.md" "$d/scripts/gates/one.sh"
  printf 'var/\napi/generated/\n' > "$d/.gitignore"
  git -C "$d" init -q && git -C "$d" add -A
  echo "$d"
}
run() { bash "$GATE" --root "$1" --floor "${2:-1}" 2>&1; }
echo "charter-names gate"

d=$(tree 'Read `scripts/gates/one.sh`, `api/src/Module`, `docs/fiscal/<CC>.md` and `Module/Invoices/`; `api/tests/Architecture/CompanyColumnTest` holds `Shared\Domain\Service\CompanyOwned`.')
out=$(run "$d"); check "a file, a folder, a template and a class of the tree pass" $? 0 "$out" "OK — 6 names"

d=$(tree 'It is marked `Shared\Domain\CompanyOwned`.')
out=$(run "$d"); check "a class that moved is refused, with where it is named" $? 1 "$out" ".claude/agents/some-reviewer.md:1: Shared\\Domain\\CompanyOwned"

d=$(tree 'Look at `App\Shared\Domain\Service\CompanyOwned::of()`, never at `Shared\Domain\Service\Gone::of()`.')
out=$(run "$d"); check "a method's class is read, its App\\ or not" $? 1 "$out" "Shared\\Domain\\Service\\Gone::of()"
check "  and it alone is refused" 0 0 "$out" "1 name(s)"

d=$(tree 'The guard is `Shared\Domain\Gone::of(id,
   permission)`, called first.')
out=$(run "$d"); check "a name broken over two lines is read whole" $? 1 "$out" "some-reviewer.md:1: Shared\\Domain\\Gone::of(id, permission)"

d=$(tree 'There is no `docs/archive/` here.')
out=$(run "$d"); check "a folder the tree does not have is refused, said missing or not" $? 1 "$out" "docs/archive/"

d=$(tree 'Money is `BcMath\Number`; write to `var/claude/x-<date>.md`; `api/generated/` is generated; run `vendor/bin/phpunit` or `composer gate:static`; `/pair`.')
out=$(run "$d"); check "what is not the tree's is left alone: PHP's own, an ignored path, a command, a route" $? 1 "$out" "read 0 names, under the floor of 1"

d=$(tree 'no names')
rm -r "$d/.claude/agents"; git -C "$d" add -A
out=$(run "$d"); check "a tree with no charter is refused" $? 1 "$out" "under the floor"

d=$(mktemp -d)
out=$(run "$d"); check "a folder git cannot list is refused" $? 1 "$out" "could not list"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
