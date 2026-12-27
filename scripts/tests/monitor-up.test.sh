#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
SCRIPT=$HERE/scripts/monitor/monitor-up.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
echo "monitor-up"
# A docker that reads the files for `config`, as the real one does, and writes down how `up` was called.
mkdir -p "$TMPDIR/bin"; real=$(command -v docker)
cat > "$TMPDIR/bin/docker" <<STAND_IN
#!/usr/bin/env bash
[[ " \$* " == *" config "* ]] && exec "$real" "\$@"
printf '%s\n' "\$*" "mounts=\$TWES_MOUNTS_DIGEST" "secrets=\$TWES_SECRETS_DIGEST" > "$TMPDIR/up"
STAND_IN
chmod +x "$TMPDIR/bin/docker"
up() { rm -f "$TMPDIR/up"; PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "$@" 2>&1; }
digest() { sed -n "s/^$1=//p" "$TMPDIR/up"; }
values() {
  rm -f "$TMPDIR/m.env"; bash "$HERE/scripts/monitor/new-monitor.sh" "$TMPDIR/m.env" >/dev/null
  sed -i -E 's/^([A-Z_]+)=$/\1=given/' "$TMPDIR/m.env"
}
values; out=$(up "$TMPDIR/m.env"); check "the monitor is started from its values" $? 0 "$out$(cat "$TMPDIR/up")" "infra/monitor/compose.yaml up -d --wait"
[[ "$(digest mounts)" =~ ^[0-9a-f]{64}$ && "$(digest secrets)" =~ ^[0-9a-f]{64}$ ]]; check "  with the digest of its files and of its secrets" $? 0 "$(cat "$TMPDIR/up")" ""
first=$(digest secrets); mounts=$(digest mounts)
up "$TMPDIR/m.env" >/dev/null; [[ "$(digest secrets)" == "$first" && "$(digest mounts)" == "$mounts" ]]; check "  the same again while nothing changed: nothing is made anew" $? 0 "$(cat "$TMPDIR/up")" ""
sed -i 's/^STATUS_HOST=.*/STATUS_HOST=elsewhere/' "$TMPDIR/m.env"; up "$TMPDIR/m.env" >/dev/null
[[ "$(digest secrets)" == "$first" ]]; check "  nor for a value that is no secret, which Compose sees itself" $? 0 "" ""
for name in MONITOR_TOKEN MONITOR_HEARTBEAT_TOKEN ALERT_SMTP_PASSWORD TELEGRAM_TOKEN GLITCHTIP_DB_PASSWORD GLITCHTIP_SECRET_KEY; do
  values; up "$TMPDIR/m.env" >/dev/null; was=$(digest secrets)
  sed -i "s/^$name=.*/$name=rotated/" "$TMPDIR/m.env"; up "$TMPDIR/m.env" >/dev/null
  [[ -n "$was" && "$(digest secrets)" != "$was" ]]; check "a changed $name changes the secrets' digest" $? 0 "$was" ""
  sed -i "s/^$name=.*/$name=/" "$TMPDIR/m.env"; out=$(up "$TMPDIR/m.env"); check "  left empty, it is refused by its name" $? 1 "$out" "gives no value to $name"
  [[ ! -e "$TMPDIR/up" ]]; check "  before anything starts" $? 0 "" ""
done
values; sed -i 's/^STATUS_HOST=.*/STATUS_HOST=/' "$TMPDIR/m.env"; out=$(up "$TMPDIR/m.env"); check "a fact left empty is refused by its name" $? 1 "$out" "STATUS_HOST"
values; out=$(up "$TMPDIR/m.env" -p another); check "docker compose's own options are handed on" $? 0 "$out$(cat "$TMPDIR/up")" "-p another up -d --wait"
out=$(up "$TMPDIR/none.env"); check "values that cannot be read are refused" $? 1 "$out" "cannot read $TMPDIR/none.env"
out=$(up); check "the values must be named" $? 2 "$out" "Usage"

echo "monitor-up: $pass passed, $fail failed"
((fail == 0))
