#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)
GATE=$HERE/scripts/gates/monitor-config.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

# The real monitor files and the backup script whose heartbeats it takes, copied, so each case mutates one promise.
project() {
  local d; d=$(mktemp -d)
  mkdir -p "$d/infra/monitor" "$d/infra/postgres/backup"
  cp "$HERE"/infra/monitor/{compose.yaml,gatus.yaml,Caddyfile} "$d/infra/monitor/"
  cp "$HERE/infra/postgres/backup/twes-backup" "$d/infra/postgres/backup/"
  echo "$d"
}
edit() { sed -i "$2" "$1"; }

echo "monitor-config gate"
d=$(project)
out=$(bash "$GATE" --root "$d" 2>&1); check "the monitor as shipped passes" $? 0 "$out" "OK"

d=$(project); edit "$d/infra/monitor/compose.yaml" '0,/^  glitchtip-db:/{/^  glitchtip-db:/a\    ports: ["5432:5432"]
}'
out=$(bash "$GATE" --root "$d" 2>&1); check "a published database port is named" $? 1 "$out" "glitchtip-db publishes"
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/"0\.0\.0\.0:443:443"/"443:443"/'
out=$(bash "$GATE" --root "$d" 2>&1); check "an edge answering on IPv6 too is refused" $? 1 "$out" "every address:443:443/tcp"

d=$(project); edit "$d/infra/monitor/compose.yaml" 's/\${ALERT_TO:?[^}]*}/${ALERT_TO:-x}/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a required value given a default is named" $? 1 "$out" "ALERT_TO is not required"

# A secret in an environment is shown by docker inspect; one mounted and read by nothing, or left out of the digest, never arrives.
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/^      VALKEY_URL: ""/&\n      EMAIL_HOST_PASSWORD: "${ALERT_SMTP_PASSWORD:?set it}"/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a secret written in an environment is named" $? 1 "$out" "the value of ALERT_SMTP_PASSWORD is written"
d=$(project); edit "$d/infra/monitor/compose.yaml" '/^  telegram_token:$/,/TELEGRAM_TOKEN$/d; s/, telegram_token\]/]/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a secret that is no compose secret is named" $? 1 "$out" "TELEGRAM_TOKEN is no compose secret"
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/, telegram_token\]/]/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a secret no service mounts is named" $? 1 "$out" "no service mounts TELEGRAM_TOKEN"
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/^secrets:$/&\n  spare:\n    environment: SPARE/; s/, telegram_token\]/, telegram_token, spare]/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a secret the gate does not know is named" $? 1 "$out" "the compose secret SPARE is not in SECRETS"
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/^    entrypoint: \[sh, \/twes-secrets\]$//'
out=$(bash "$GATE" --root "$d" 2>&1); check "a secret mounted that nothing reads is named" $? 1 "$out" "glitchtip mounts"
d=$(project); edit "$d/infra/monitor/compose.yaml" '/POSTGRES_PASSWORD_FILE/d'
out=$(bash "$GATE" --root "$d" 2>&1); check "a database password no file points at is named" $? 1 "$out" "glitchtip-db mounts"
d=$(project); edit "$d/infra/monitor/compose.yaml" '/^  twes.secrets-digest:/d'
out=$(bash "$GATE" --root "$d" 2>&1); check "a changed secret that would never arrive is named" $? 1 "$out" "without the label twes.secrets-digest"

for written in '${NEW_TOKEN:-}' '${NEW_TOKEN}' '$NEW_TOKEN'; do
  d=$(project); edit "$d/infra/monitor/compose.yaml" "s/^      VALKEY_URL: \"\"/&\n      NEW_TOKEN: \"$written\"/"
  out=$(bash "$GATE" --root "$d" 2>&1); check "a new value a monitor would start without is named, written $written" $? 1 "$out" "NEW_TOKEN has no"
done
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/\${TELEGRAM_CHAT_ID:?/${TELEGRAM_CHAT_ID?/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a value asked for but taken empty is named" $? 1 "$out" "TELEGRAM_CHAT_ID has no"
d=$(project); edit "$d/infra/monitor/compose.yaml" 's/\${ALERT_SMTP_STARTTLS:-true}/true/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a value allowed its default that nothing reads any more is named" $? 1 "$out" "ALERT_SMTP_STARTTLS is in DEFAULTED"

d=$(project); edit "$d/infra/monitor/compose.yaml" 's/ENABLE_USER_REGISTRATION: "false"/ENABLE_USER_REGISTRATION: "true"/'
out=$(bash "$GATE" --root "$d" 2>&1); check "open sign-up on the error tracker is refused" $? 1 "$out" "ENABLE_USER_REGISTRATION"

d=$(project); edit "$d/infra/monitor/compose.yaml" 's/GLITCHTIP_RETENTION_DAYS:/GLITCHTIP_MAX_EVENT_LIFE_DAYS:/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a setting under a name GlitchTip no longer reads is refused" $? 1 "$out" "GLITCHTIP_MAX_EVENT_LIFE_DAYS is a name GlitchTip no longer reads"

d=$(project); edit "$d/infra/monitor/compose.yaml" '/GLITCHTIP_RETENTION_DAYS:/d'
out=$(bash "$GATE" --root "$d" 2>&1); check "a retention left to GlitchTip's default is named" $? 1 "$out" "GLITCHTIP_RETENTION_DAYS is (unset)"

d=$(project); edit "$d/infra/monitor/compose.yaml" '0,/logging: \*logging/{/logging: \*logging/d}'
out=$(bash "$GATE" --root "$d" 2>&1); check "a service without log rotation is named" $? 1 "$out" "edge does not rotate"

d=$(project); edit "$d/infra/monitor/gatus.yaml" '0,/    ui: \*hidden/{/    ui: \*hidden/d}'
out=$(bash "$GATE" --root "$d" 2>&1); check "a line showing its details on the public page is named" $? 1 "$out" "Traitements does not hide"

d=$(project); edit "$d/infra/monitor/gatus.yaml" '/hide-errors: true/d'
out=$(bash "$GATE" --root "$d" 2>&1); check "the hidden set missing a detail is named" $? 1 "$out" "hide-errors"

d=$(project); edit "$d/infra/monitor/gatus.yaml" '0,/    alerts: \*alerts/{/    alerts: \*alerts/d}'
out=$(bash "$GATE" --root "$d" 2>&1); check "a line that alerts nobody is named" $? 1 "$out" "Traitements alerts nobody"

d=$(project); edit "$d/infra/monitor/gatus.yaml" 's/name: Copie/name: Copié/'
out=$(bash "$GATE" --root "$d" 2>&1); check "an accented name is refused" $? 1 "$out" "Copié"

d=$(project); edit "$d/infra/postgres/backup/twes-backup" "s/heartbeat Relecture verify/heartbeat Verification verify/"
out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat the monitor does not expect is named" $? 1 "$out" "Verification"

# A step's name is any word: one the gate could not read went by unseen, and its heartbeat to no line.
d=$(project); edit "$d/infra/postgres/backup/twes-backup" "s/heartbeat Copie copy/heartbeat Hors_site copy/"
out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat whose name holds an underscore is read too" $? 1 "$out" "Hors_site"

# However it is written: bash reads a quoted name, or one after two spaces, as the same word.
for written in "'Hors_site'" '"Hors_site"' ' Hors_site'; do
  d=$(project); printf 'beat %s false "written another way"\n' "$written" >> "$d/infra/postgres/backup/twes-backup"
  out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat written « beat $written » is read too" $? 1 "$out" "Annuelle Base Copie Fichiers Hors_site Relecture"
done
for written in '"$name"' "Hors'_site'" '\'; do
  d=$(project); printf 'beat %s false\n' "$written" >> "$d/infra/postgres/backup/twes-backup"
  out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat whose name the gate cannot read, « $written », is refused" $? 1 "$out" "is no name written out"
done

# A heartbeat comes once a day or once a week: told at the first that fails or never comes, not after three.
for line in Base Copie Fichiers Annuelle Relecture; do
  d=$(project); edit "$d/infra/monitor/gatus.yaml" "/name: $line\$/,/alerts:/s/alerts: .*/alerts: *alerts/"
  out=$(bash "$GATE" --root "$d" 2>&1); check "the $line heartbeat told after three in a row is named" $? 1 "$out" "gatus.yaml line $line waits"
done
for set in failure success; do
  d=$(project); edit "$d/infra/monitor/gatus.yaml" "/^external-endpoints:/,\$ s/$set-threshold: 1/$set-threshold: 2/"
  out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat set asking two in a row is refused ($set)" $? 1 "$out" "$set-threshold: 1"
done
d=$(project); edit "$d/infra/monitor/gatus.yaml" '/^external-endpoints:/,$ { /- type: telegram/,/success-threshold/d }'
out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat set that tells one of the two channels only is refused" $? 1 "$out" "telegram"

d=$(project); edit "$d/infra/monitor/gatus.yaml" 's/Bearer \${MONITOR_TOKEN}/Bearer 0123456789abcdef/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a token written into gatus.yaml is refused" $? 1 "$out" "written out"

d=$(project); edit "$d/infra/monitor/gatus.yaml" '0,/token: "\${MONITOR_HEARTBEAT_TOKEN}"/s//token: "abc"/'
out=$(bash "$GATE" --root "$d" 2>&1); check "a heartbeat token written out is refused" $? 1 "$out" "written out"

d=$(project); edit "$d/infra/monitor/Caddyfile" '0,/max-age=31536000"/s//max-age=31536000; includeSubDomains"/'
out=$(bash "$GATE" --root "$d" 2>&1); check "HSTS reaching the subdomains is refused" $? 1 "$out" "Strict-Transport-Security"

d=$(project); rm "$d/infra/monitor/gatus.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "a tree without gatus.yaml fails" $? 1 "$out" "gatus.yaml"

echo "monitor-config gate: $pass passed, $fail failed"
((fail == 0))
