#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The api image's entrypoint (infra/api/docker-entrypoint.sh) against a stand-in console: a server or a consumer waits
# for the database, brings the rows up to date and starts; a container started once the api is up (the demo-worker)
# waits and starts, leaving the rows to the api rather than running the steps beside another container's; anything else
# starts untouched.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

mkdir -p "$TMPDIR/bin"
# `php bin/console <command>` as the entrypoint runs it: each command written down, the database answering at once.
cat > "$TMPDIR/bin/php" <<'EOF'
#!/usr/bin/env bash
echo "console ${2%% *}" >> "$TMPDIR/ran"
# FAIL_STEP names a step that fails, as a seal-chain over a row it cannot read would.
[[ -n "${FAIL_STEP:-}" && "$2" == "$FAIL_STEP" ]] && { echo "In SealChain.php line 42: the chain broke at FA-2026-0412"; exit 1; }
exit 0
EOF
# What the official image's own entrypoint is handed, written down instead of run.
cat > "$TMPDIR/bin/docker-php-entrypoint" <<'EOF'
#!/usr/bin/env bash
echo "started $*" >> "$TMPDIR/ran"
EOF
chmod +x "$TMPDIR/bin/"*

start() { (rm -f "$TMPDIR/ran" && PATH="$TMPDIR/bin:$PATH" DATABASE_URL=postgresql://stand-in TWES_START_STEPS_DIR="$TMPDIR/steps" "$@" 2>&1); }
ran() { cat "$TMPDIR/ran" 2>/dev/null; }
steps="app:modules:announce-arrivals app:platform:converge app:legal:seed-drafts app:texts:follow-moved app:invoices:seal-chain app:support-access:tell-ended"

start env -u TWES_RELEASE_STEPS sh "$HERE/docker-entrypoint.sh" php bin/console messenger:consume async >/dev/null
check "a consumer waits for the database first" $? 0 "$(ran | head -n 1)" "console dbal:run-sql"
for step in $steps; do check "  then runs $step" 0 0 "$(ran)" "console $step"; done
check "  then starts" 0 0 "$(ran | tail -n 1)" "started php bin/console messenger:consume async"

start env TWES_RELEASE_STEPS=api sh "$HERE/docker-entrypoint.sh" php bin/console messenger:consume demo >/dev/null
check "a container leaving the rows to the api waits for the database" $? 0 "$(ran | head -n 1)" "console dbal:run-sql"
check "  runs none of the steps" 0 0 "$(ran | grep -c 'console app:' || true)" "0"
check "  and starts" 0 0 "$(ran | tail -n 1)" "started php bin/console messenger:consume demo"

# Production names its address by a template the console fills from the secrets (ContainerSecrets), never DATABASE_URL.
start env -u TWES_RELEASE_STEPS -u DATABASE_URL DATABASE_URL_TEMPLATE='postgresql://twes_app:{postgres_app_password}@postgres/twes' sh "$HERE/docker-entrypoint.sh" frankenphp run >/dev/null
check "production's api, its address a template, waits for the database" $? 0 "$(ran | head -n 1)" "console dbal:run-sql"
for step in $steps; do check "  then runs $step" 0 0 "$(ran)" "console $step"; done

start env -u TWES_RELEASE_STEPS -u DATABASE_URL sh "$HERE/docker-entrypoint.sh" frankenphp run >/dev/null
check "a server with no database at all starts without waiting" $? 0 "$(ran)" "started frankenphp run"
check "  asking the console nothing" 0 0 "$(ran | grep -c '^console' || true)" "0"

start env -u TWES_RELEASE_STEPS sh "$HERE/docker-entrypoint.sh" sh -c true >/dev/null
check "a shell starts untouched" $? 0 "$(ran)" "started sh -c true"
check "  asking the console nothing" 0 0 "$(ran | grep -c '^console' || true)" "0"

# A start step that fails never stops the start: the server answers, and the deep health names the step that failed
# (var/start-steps/<step>.failed, read by DoctrineDeepHealthReader) until a later start runs it through.
out=$(start env -u TWES_RELEASE_STEPS FAIL_STEP=app:invoices:seal-chain sh "$HERE/docker-entrypoint.sh" frankenphp run)
check "a step that fails: the server starts all the same" $? 0 "$(ran | tail -n 1)" "started frankenphp run"
check "  the steps after it still run" 0 0 "$(ran)" "console app:invoices:seal-chain"
check "  what failed is said in the log" 0 0 "$out" "app:invoices:seal-chain failed"
check "  with the step's own status, read from the file it travels through" 0 0 "$out" "failed (status 1)"
[[ "$out" != *"No such file"* ]]; check "  and nothing else is said about that file" $? 0 "$out" ""
check "  and kept for the deep health, with its last lines" 0 0 "$(cat "$TMPDIR/steps/app:invoices:seal-chain.failed" 2>&1)" "the chain broke at FA-2026-0412"
out=$(start env -u TWES_RELEASE_STEPS FAIL_STEP=app:platform:converge sh "$HERE/docker-entrypoint.sh" frankenphp run)
check "an early step that fails: the later ones run" $? 0 "$(ran)" "console app:legal:seed-drafts"
start env -u TWES_RELEASE_STEPS sh "$HERE/docker-entrypoint.sh" frankenphp run >/dev/null
[[ ! -e "$TMPDIR/steps/app:invoices:seal-chain.failed" && ! -e "$TMPDIR/steps/app:platform:converge.failed" ]]
check "a later start that runs them through clears what was kept" $? 0 "" ""

echo "entrypoint: $pass passed, $fail failed"
((fail == 0))
