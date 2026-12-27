#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/config-documented.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # an installation's files, each value and command named in the guide
  local d; d=$(mktemp -d)
  mkdir -p "$d/docs" "$d/scripts/deploy" "$d/scripts/onprem/lib" "$d/infra/onprem" "$d/infra/monitor"
  printf 'cat <<VALUES\nTWES_HOST=\n# SENTRY_DSN=\nVALUES\n' > "$d/scripts/deploy/new-instance.sh"
  printf 'host=x # value TWES_HOST\n' > "$d/scripts/deploy/deploy.sh"
  printf 'UPDATE_POLICY=notify\n' > "$d/infra/onprem/values.defaults"
  printf 'services:\n  api:\n    image: ${API_IMAGE:-x}\n' > "$d/compose.prod.yaml"
  printf 'services:\n  errors:\n    x: ${ERRORS_HOST:?set it}\n' > "$d/infra/monitor/compose.yaml"
  cat > "$d/scripts/onprem/twes" <<'TWES'
usage() {
  echo "Usage: twes start | policy (auto HH:MM-HH:MM | notify | off) | export <folder> [--with-images] | escrow (<folder> | verify <file>)" >&2
  exit 2
}
limit=${ALERT_LOCKOUTS:-2}
TWES
  printf 'where=$(value BACKUP_DIRECTORY)\n' > "$d/scripts/onprem/lib/import.sh"
  # shellcheck disable=SC2016
  printf '%s\n' '`TWES_HOST` `SENTRY_DSN` `UPDATE_POLICY` `API_IMAGE` `ERRORS_HOST` `ALERT_LOCKOUTS` `BACKUP_DIRECTORY`' \
    '`twes start` `twes policy auto 03:00-05:00` `twes export` `twes escrow`' > "$d/docs/CONFIGURATION.md"
  echo "$d"
}
unsaid() { sed -i "s/$2//" "$1/docs/CONFIGURATION.md"; }
run() { bash "$GATE" --root "$1" --floor "${2:-7}" 2>&1; }

echo "config-documented gate"
d=$(tree); out=$(run "$d"); check "a guide naming everything passes, a command's own words asked of nobody" $? 0 "$out" "OK — 7 values and 4 commands"
while IFS='|' read -r name what; do
  d=$(tree); unsaid "$d" "\`$name\`"
  out=$(run "$d"); check "$what the guide leaves out is named" $? 1 "$out" "does not name $name"
done <<'CASES'
TWES_HOST|a value new-instance.sh writes
SENTRY_DSN|one it writes put aside
UPDATE_POLICY|one values.defaults fills
API_IMAGE|one a compose file reads
ERRORS_HOST|one the monitor reads
ALERT_LOCKOUTS|a threshold of twes
BACKUP_DIRECTORY|one its libraries read
twes export|a command
CASES
d=$(tree); sed -i 's/`TWES_HOST`/TWES_HOST_NAME/' "$d/docs/CONFIGURATION.md"
out=$(run "$d"); check "a longer name is not the one asked for" $? 1 "$out" "does not name TWES_HOST"
d=$(tree); out=$(run "$d" 8); check "fewer values than the floor is a failure" $? 1 "$out" "below the floor of 8"
d=$(tree); sed -i 's/Usage: twes/Commands:/' "$d/scripts/onprem/twes"
out=$(run "$d"); check "a usage line it cannot read is a failure" $? 1 "$out" "lists no command"
d=$(tree); rm "$d/infra/onprem/values.defaults"
out=$(run "$d"); check "a file it reads that is gone is a failure" $? 1 "$out" "values.defaults is missing"
d=$(tree); rm "$d/docs/CONFIGURATION.md"
out=$(run "$d"); check "no guide is a failure" $? 1 "$out" "CONFIGURATION.md is missing"

echo "config-documented gate: $pass passed, $fail failed"
((fail == 0))
