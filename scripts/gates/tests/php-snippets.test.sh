#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
GATE=$HERE/php-snippets.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # "path:line" pairs, each line appended to <path> under a fresh root
  local d; d=$(mktemp -d); mkdir -p "$d/scripts/staging" "$d/scripts/gates/tests" "$d/infra/api" "$d/.github/workflows" "$d/web"
  for entry in "$@"; do printf '%s\n' "${entry#*:}" >> "$d/${entry%%:*}"; done
  echo "$d"
}

echo "php-snippets gate"
d=$(tree "Makefile:	docker compose exec -T api bin/console app:mfa:code \$(SECRET) --min-left=12" \
  "scripts/staging/check.sh:code_now() { dc exec -T api bin/console app:mfa:code \"\$1\" --next-step; }")
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "console commands pass" $? 0 "$out" "OK — 2 files read"

d=$(tree "Makefile:	docker compose exec -T api php -r 'require \"vendor/autoload.php\"; echo (new App\\\\Identity\\\\Infrastructure\\\\Totp\\\\TotpCodes())->now(\"X\");'")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a php -r naming a class is named with its file and line" $? 1 "$out" "Makefile:1 names application code"

d=$(tree "scripts/staging/check.sh:php_in_api() { dc exec -T api php -r \"\$1\"; }" \
  "scripts/staging/check.sh:stop_link() { php_in_api 'echo (new App\\Inbox\\Application\\MailStopTokens(\$k))->issue();'; }")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a class handed to a helper wrapping php -r is named too" $? 1 "$out" "scripts/staging/check.sh:2 names application code"

d=$(tree "infra/api/a.yaml:run: php -r 'App\\Kernel::boot();'" ".github/workflows/b.yml:run: echo ok")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "infra/ is read too" $? 1 "$out" "infra/api/a.yaml:1"

d=$(tree "scripts/staging/check.sh:# never php -r 'new App\\Identity\\X' here" "scripts/gates/tests/x.test.sh:echo 'App\\Identity\\X'" \
  "web/y.sh:echo 'App\\Identity\\X'")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a comment, a gate's own test and a folder not read pass" $? 0 "$out" "OK — 1 files read"

d=$(tree "scripts/staging/twes:#!/usr/bin/env bash" "scripts/staging/twes:dc exec -T api php -r 'new App\\\\Kernel();'" "infra/api/crontab:# 'App\\Kernel' is no script's")
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a shell script with no extension is read by its first line" $? 1 "$out" "scripts/staging/twes:2 names application code"
sed -i '1s/bash/sh/' "$d/scripts/staging/twes"; out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "  whichever shell env starts" $? 1 "$out" "scripts/staging/twes:2 names application code"
sed -i 2d "$d/scripts/staging/twes"; out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "  and a file that is no script is left out" $? 0 "$out" "OK — 1 files read"

d=$(tree "Makefile:all:")
out=$(bash "$GATE" --root "$d" --floor 5 2>&1); check "fewer files than the floor fail rather than pass on nothing" $? 1 "$out" "below the floor of 5"

echo "php-snippets gate: $pass passed, $fail failed"
((fail == 0))
