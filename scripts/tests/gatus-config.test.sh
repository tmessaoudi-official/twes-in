#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
SCRIPT=$HERE/infra/monitor/gatus-config.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
echo "gatus-config"
S=$TMPDIR/secrets; W=$TMPDIR/written.yaml
FILLS=$(sed -n 's/^ *GATUS_FILLS: //p' "$HERE/infra/monitor/compose.yaml")
# The secrets the service mounts, from the compose file itself, each with a value of its own.
mounted=$(awk '/^  gatus-config:$/ { on = 1; next } on && /^  [a-z]/ { exit } on && /^    secrets: / { gsub(/[],[]/, " "); $1 = ""; print }' "$HERE/infra/monitor/compose.yaml")
fresh() { rm -rf "$S" "$W"; mkdir -p "$S"; local name; for name in $mounted; do printf 'value-of-%s' "$name" > "$S/$name"; done; }
write() { TWES_SECRETS_DIRECTORY=$S GATUS_FILLS="${FILLED-$FILLS}" sh "$SCRIPT" "${FROM:-$HERE/infra/monitor/gatus.yaml}" "$W" 2>&1; }

fresh; out=$(write); check "the monitor's own file is written, its secrets in it" $? 0 "$out$(cat "$W")" 'Authorization: "Bearer value-of-monitor_token"'
check "  the heartbeats' token on each of its lines" 0 0 "$(grep -c 'token: "value-of-monitor_heartbeat_token"' "$W")" "$(grep -c 'token: "${MONITOR_HEARTBEAT_TOKEN}"' "$HERE/infra/monitor/gatus.yaml")"
check "  what is no secret is left for Gatus" 0 0 "$(cat "$W")" 'from: "${ALERT_FROM}"'
check "  read by its owner alone" 0 0 "$(stat -c %a "$W")" 600
check "  and nothing else is left beside it" 0 0 "[$(ls "$TMPDIR" | tr '\n' ' ')]" "[secrets written.yaml ]"
[[ "$(sed 's/value-of-[a-z_]*/X/g' "$W")" == "$(sed -E 's/\$\{(MONITOR_TOKEN|MONITOR_HEARTBEAT_TOKEN|ALERT_SMTP_PASSWORD|TELEGRAM_TOKEN)\}/X/g' "$HERE/infra/monitor/gatus.yaml")" ]]
check "  every other character is the file's" $? 0 "$(diff "$W" "$HERE/infra/monitor/gatus.yaml")" ""

# A password is anybody's: Gatus reads $ as a variable, YAML reads " and \, and awk's own sub reads &.
fresh; printf '%s' 'a$b${ALERT_TO}"c\d&e' > "$S/alert_smtp_password"
out=$(write); check "a password's own signs are written so Gatus reads them back" $? 0 "$out$(cat "$W")" 'password: "a$$b$${ALERT_TO}\"c\\d&e"'
fresh; printf 'one\n' > "$S/telegram_token"; out=$(write); check "a line's end after a value is not part of it" $? 0 "$out$(cat "$W")" 'token: "one"'
fresh; : > "$S/telegram_token"; out=$(write); check "an empty secret is refused by its name" $? 1 "$out" "set TELEGRAM_TOKEN in the values file"
[[ ! -e "$W" && ! -e "$W.new" ]]; check "  and no file is written" $? 0 "$(ls "$TMPDIR")" ""
fresh; printf 'one\ntwo' > "$S/telegram_token"; out=$(write); check "a secret of two lines is refused, its value unsaid" $? 1 "$out" "telegram_token holds more than one line"
[[ "$out" != *two* ]]; check "  (the value is not in the answer)" $? 0 "$out" ""
fresh; rm "$S/monitor_token"; out=$(write); check "a secret gatus.yaml names and nobody mounts is refused" $? 1 "$out" 'nothing gives ${MONITOR_TOKEN} a value'
fresh; printf x > "$S/spare"; out=$(write); check "a secret mounted that gatus.yaml never names is refused" $? 1 "$out" 'never names ${SPARE}'
fresh; out=$(FILLED='' write); check "a value Gatus would find in no variable is refused" $? 1 "$out" 'nothing gives ${ALERT_FROM} a value'
fresh; out=$(write); printf 'changed' > "$S/monitor_token"; out=$(write); check "written again, it carries the new value" $? 0 "$out$(cat "$W")" "Bearer changed"
fresh; sh "$SCRIPT" one >/dev/null 2>&1; check "both files must be named" $? 2 "" ""

echo "gatus-config: $pass passed, $fail failed"
((fail == 0))
