#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Development reached over the developer's own Tailscale network, under this machine's name and a port of its own
# (scripts/dev/tailnet.sh, DEV_TAILNET_HOST). A stand-in tailscale keeps its rules in a file, as tailscaled does, so
# no case touches the machine's real ones: another app's rule survives every call, nothing is ever made public, and
# with the name left empty development is what it was.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
SCRIPT="$ROOT/scripts/dev/tailnet.sh"
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /' | sed -n 1,20p; fi; }
same() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (got '$2', wanted '$3')"; fi; }
echo "development over Tailscale"

NAME=my-pc.tail1234.ts.net
export RULES="$TMPDIR/rules.json" CALLS="$TMPDIR/calls"
mkdir -p "$TMPDIR/bin"
cat > "$TMPDIR/bin/tailscale" <<'FAKE'
#!/usr/bin/env bash
[[ "$1 ${2:-}" == "status --json" ]] && { [[ -z "${STATUS_FAILS:-}" ]] || exit 1
  jq -n --arg n "my-pc.tail1234.ts.net" --arg s "${STATE:-Running}" --arg c "${CERTS-my-pc.tail1234.ts.net}" \
    '{BackendState: $s, Self: {DNSName: ($n + ".")}, CertDomains: (if $c == "" then null else [$c] end)}'; exit 0; }
[[ "$1 ${2:-} ${3:-}" == "serve status --json" ]] && { [[ -z "${SERVE_FAILS:-}" ]] || exit 1; cat "$RULES"; exit 0; }
echo "$*" >> "$CALLS"
[[ -z "${REFUSES:-}" ]] || { echo "Access denied: serve config denied" >&2; exit 1; }
case "$*" in
  "serve --bg --https="*" http://127.0.0.1:"*) port=${3#--https=}
    jq --arg p "$port" --arg k "my-pc.tail1234.ts.net:$port" --arg t "$4" '.TCP[$p] = {HTTPS: true} | .Web[$k].Handlers["/"].Proxy = $t' "$RULES" > "$RULES.new" && mv "$RULES.new" "$RULES" ;;
  "serve --https="*" off") port=${2#--https=}
    jq --arg p "$port" --arg k "my-pc.tail1234.ts.net:$port" 'del(.TCP[$p], .Web[$k])' "$RULES" > "$RULES.new" && mv "$RULES.new" "$RULES" ;;
  *) echo "the stand-in knows no: tailscale $*" >&2; exit 64 ;;
esac
FAKE
chmod +x "$TMPDIR/bin/tailscale"
# Another app of the same machine, on the port an address without one means.
OTHER='{"TCP":{"443":{"HTTPS":true}},"Web":{"my-pc.tail1234.ts.net:443":{"Handlers":{"/":{"Proxy":"http://127.0.0.1:8765"}}}}}'
fresh() { printf '%s\n' "${1:-$OTHER}" > "$RULES"; : > "$CALLS"; }
tailnet() { local host=$1; shift; env -u WEB_PORT -u MAILPIT_UI_PORT -u DEV_TAILNET_MAIL_PORT DEV_TAILNET_HOST="$host" PATH="$TMPDIR/bin:$PATH" "${SET[@]}" bash "$SCRIPT" "$@" 2>&1 < /dev/null; }
SET=(env)
rule() { jq -r --arg k "$NAME:$1" '.Web[$k].Handlers["/"].Proxy // "none"' "$RULES"; }

fresh; out=$(tailnet "$NAME:8444" on); check "on: this machine's name and port send to the web tier" $? 0 "$out" "https://$NAME:8444"
check "  and the next port to the mail inbox" 0 0 "$out" "https://$NAME:8445 (the mail inbox)"
same "  each rule is made, over HTTPS, kept after a restart" "$(cat "$CALLS")" "serve --bg --https=8444 http://127.0.0.1:8090"$'\n'"serve --bg --https=8445 http://127.0.0.1:8092"
same "  the other app's rule is left" "$(rule 443)" "http://127.0.0.1:8765"
: > "$CALLS"; out=$(tailnet "$NAME:8444" on); check "on again: already so, nothing asked twice" $? 0 "$out" "https://$NAME:8444"
same "  no call made" "$(cat "$CALLS")" ""
out=$(tailnet "$NAME:8444" status); check "status: the address, once it answers" $? 0 "$out" "From your Tailscale devices: https://$NAME:8444"
check "  and the inbox's" 0 0 "$out" "From your Tailscale devices: https://$NAME:8445 (the mail inbox)"
out=$(tailnet "$NAME:8444" off); check "off: those two ports alone are closed" $? 0 "$out" "https://$NAME:8444"
same "  each by its own port, never a reset" "$(cat "$CALLS")" "serve --https=8444 off"$'\n'"serve --https=8445 off"
same "  the other app's rule is left" "$(rule 443)" "http://127.0.0.1:8765"
: > "$CALLS"; out=$(tailnet "$NAME:8444" off); check "off again: nothing to close" $? 0 "$out" "nothing"
same "  no call made" "$(cat "$CALLS")" ""
out=$(tailnet "$NAME:8444" status); check "status: a name given and no rule says what to run" $? 0 "$out" "make tailnet"

fresh; SET=(env WEB_PORT=9090); out=$(tailnet "$NAME:8444" on); check "the web tier moved to another port" $? 0 "$out" ""
same "  is where the rule sends" "$(rule 8444)" "http://127.0.0.1:9090"
fresh; SET=(env MAILPIT_UI_PORT=9092 DEV_TAILNET_MAIL_PORT=9445); out=$(tailnet "$NAME:8444" on); check "the inbox on a port of its choosing, from where Mailpit is" $? 0 "$out" "https://$NAME:9445 (the mail inbox)"
same "  is where that rule sends" "$(rule 9445) $(rule 8445)" "http://127.0.0.1:9092 none"; SET=(env)

# A port another app holds, the one an address without a port means included.
fresh; out=$(tailnet "$NAME" on); check "a name with no port is 443, which another app holds: refused, saying whose" $? 1 "$out" "http://127.0.0.1:8765"
same "  nothing asked of Tailscale" "$(cat "$CALLS")" ""
out=$(tailnet "$NAME" off); check "  and never closed" $? 1 "$out" "http://127.0.0.1:8765"
same "  its rule stands" "$(rule 443)" "http://127.0.0.1:8765"
fresh '{"TCP":{"8444":{"TCPForward":"127.0.0.1:22"}}}'
out=$(tailnet "$NAME:8444" on); check "a port forwarding something raw is held too" $? 1 "$out" "8444"
out=$(tailnet "$NAME:8444" off); check "  and never closed" $? 1 "$out" "8444"
same "  nothing asked of Tailscale" "$(cat "$CALLS")" ""
fresh '{"TCP":{"8444":{"HTTPS":true}},"Web":{"my-pc.tail1234.ts.net:8444":{"Handlers":{"/":{"Proxy":"http://127.0.0.1:8090"}}}},"AllowFunnel":{"my-pc.tail1234.ts.net:8444":true}}'
out=$(tailnet "$NAME:8444" on); check "a port open to the whole internet is refused: development's passwords are public" $? 1 "$out" "internet"
out=$(tailnet "$NAME:8444" status); check "  and status says it" $? 0 "$out" "internet"

fresh 'null'; out=$(tailnet "$NAME:8444" on); check "no rule at all yet" $? 0 "$out" "https://$NAME:8444"
fresh; : > "$RULES"; out=$(tailnet "$NAME:8444" status); check "  nor any configuration printed" $? 0 "$out" "make tailnet"

# The inbox has no password at all: its port is held to the same, and refused before the application's is opened.
fresh '{"TCP":{"8445":{"HTTPS":true}},"Web":{"my-pc.tail1234.ts.net:8445":{"Handlers":{"/":{"Proxy":"http://127.0.0.1:8765"}}}}}'
out=$(tailnet "$NAME:8444" on); check "the inbox's port held by another app: refused, with the setting that moves it" $? 1 "$out" "DEV_TAILNET_MAIL_PORT"
same "  nothing opened, the application's neither" "$(cat "$CALLS")" ""
out=$(tailnet "$NAME:8444" off); check "  and never closed" $? 1 "$out" "http://127.0.0.1:8765"
same "  its rule stands" "$(rule 8445)" "http://127.0.0.1:8765"
fresh '{"TCP":{"8445":{"HTTPS":true}},"Web":{"my-pc.tail1234.ts.net:8445":{"Handlers":{"/":{"Proxy":"http://127.0.0.1:8092"}}}},"AllowFunnel":{"my-pc.tail1234.ts.net:8445":true}}'
out=$(tailnet "$NAME:8444" on); check "an inbox open to the whole internet is refused" $? 1 "$out" "internet"
out=$(tailnet "$NAME:8444" status); check "  and status says it" $? 0 "$out" "internet"

# What was typed.
fresh
for wrong in "https://$NAME:8444" "$NAME:8444/" "My-PC.tail1234.ts.net:8444" "$NAME:0" "$NAME:70000" "$NAME:" "*.ts.net" "my-pc" "$NAME :8444" "a.ts.net,b.ts.net"; do
  out=$(tailnet "$wrong" valid); check "« $wrong » is no name and port" $? 1 "$out" "DEV_TAILNET_HOST"
done
for wrong in 0 70000 8444 mail; do
  SET=(env DEV_TAILNET_MAIL_PORT=$wrong); out=$(tailnet "$NAME:8444" valid); check "« $wrong » is no port for the inbox" $? 1 "$out" "DEV_TAILNET_MAIL_PORT"
done; SET=(env)
out=$(tailnet "$NAME:65535" valid); check "  nor is the one after the last" $? 1 "$out" "DEV_TAILNET_MAIL_PORT"
out=$(tailnet "$NAME:8444" valid); check "a name and a port is one" $? 0 "$out" ""
out=$(tailnet "" on); check "no name given: says where to write it" $? 1 "$out" ".env.local"
out=$(tailnet "other-pc.tail1234.ts.net:8444" on); check "another machine's name is refused, naming this one's" $? 1 "$out" "$NAME"
same "  nothing asked of Tailscale" "$(cat "$CALLS")" ""

# Tailscale itself.
SET=(env STATE=Stopped); out=$(tailnet "$NAME:8444" on); check "Tailscale stopped" $? 1 "$out" "tailscale up"
SET=(env CERTS=); out=$(tailnet "$NAME:8444" on); check "no HTTPS certificates on this network" $? 1 "$out" "HTTPS Certificates"
SET=(env STATUS_FAILS=1); out=$(tailnet "$NAME:8444" on); check "a status that does not answer is no empty one" $? 1 "$out" "did not answer"
SET=(env SERVE_FAILS=1); out=$(tailnet "$NAME:8444" on); check "  nor are rules that cannot be read" $? 1 "$out" "did not answer"
same "  nothing asked of Tailscale" "$(cat "$CALLS")" ""
out=$(tailnet "$NAME:8444" status); check "  status never stops make up for it" $? 0 "$out" "did not answer"
SET=(env REFUSES=1); out=$(tailnet "$NAME:8444" on); check "a rule Tailscale refuses is said, with its own words" $? 1 "$out" "Access denied"
SET=(env)
mkdir "$TMPDIR/none"; for tool in bash env dirname jq printf; do ln -s "$(type -P "$tool")" "$TMPDIR/none/$tool"; done
out=$(DEV_TAILNET_HOST="$NAME:8444" PATH="$TMPDIR/none" bash "$SCRIPT" on 2>&1); check "no Tailscale here: named before anything" $? 2 "$out" "tailscale"
out=$(DEV_TAILNET_HOST="$NAME:8444" PATH="$TMPDIR/none" bash "$SCRIPT" status 2>&1); check "  and make up goes on" $? 0 "$out" "tailscale"
mkdir "$TMPDIR/no-jq"; for tool in bash dirname env; do ln -s "$(type -P "$tool")" "$TMPDIR/no-jq/$tool"; done; printf '#!/bin/sh\n' > "$TMPDIR/no-jq/tailscale"; chmod +x "$TMPDIR/no-jq/tailscale"
out=$(DEV_TAILNET_HOST="$NAME:8444" PATH="$TMPDIR/no-jq" bash "$SCRIPT" status 2>&1); check "  without jq too, said" $? 0 "$out" "jq is not installed here"

# The Makefile: the name is read from the shell, then from .env.local, which git ignores.
mkdir "$TMPDIR/tree"; cp "$ROOT/Makefile" "$TMPDIR/tree/Makefile"
says() { (cd "$TMPDIR/tree" && env -i HOME="$TMPDIR" PATH="$PATH" "${@:2}" make --no-print-directory --eval='say: ; @printf "%s" "$($(WHAT))"' say WHAT="$1" 2>/dev/null); }
same "no name: no address" "$(says TAILNET_ORIGIN)" ""
same "  the shell's" "$(says TAILNET_ORIGIN DEV_TAILNET_HOST="$NAME:8444")" "https://$NAME:8444"
printf '# mine\nDEV_TAILNET_HOST=%s\nWEB_PORT="9191"\nLAN_HOST=192.0.2.7\nexport NOT_ONE=1\n' "$NAME:8444" > "$TMPDIR/tree/.env.local"
same "  .env.local's" "$(says TAILNET_ORIGIN)" "https://$NAME:8444"
same "  the shell wins over it" "$(says TAILNET_ORIGIN DEV_TAILNET_HOST=)" ""
same "  any other setting there is read too, its quotes off" "$(says WEB_PORT)" "9191"
same "  before what it changes is worked out" "$(says LAN_ORIGIN)" "https://192.0.2.7:8443"
out=$(cd "$TMPDIR/tree" && env -i HOME="$TMPDIR" PATH="$PATH" make --no-print-directory --eval='say: ; @printf "%s" "$$TAILNET_ORIGIN $$WEB_PORT"' say 2>/dev/null)
same "  and handed to what a recipe starts" "$out" "https://$NAME:8444 9191"

# The services, read as compose merges them.
of() { (cd "$ROOT" && env -i HOME="$TMPDIR" PATH="$PATH" "${@:3}" docker compose $1 config --format json 2>&1 | jq -r "$2"); }
IMAGES="-f compose.yaml"; LIVE="-f compose.yaml -f compose.live.yaml"; LAN=LAN_ORIGIN=https://192.0.2.10:8443; ON=TAILNET_ORIGIN=https://$NAME:8444
API='.services.api.environment | "\(.DEFAULT_URI) \(.PAIRING_ORIGIN) \(.PAIRING_TAILNET_ORIGIN)"'; SOCKET='.services.centrifugo.environment.CENTRIFUGO_CLIENT_ALLOWED_ORIGINS'
same "no name: links and the phone's pairing carry the network address" "$(of "$IMAGES" "$API" "$LAN")" "https://192.0.2.10:8443 https://192.0.2.10:8443 "
same "  or this computer's, with no network" "$(of "$IMAGES" "$API")" "http://localhost:8090  "
same "  the socket accepts what it did" "$(of "$IMAGES" "$SOCKET" "$LAN")" "http://localhost:8090 http://127.0.0.1:8090 https://192.0.2.10:8443"
same "a name: links carry it, and a phone may come by the network or by it" "$(of "$IMAGES" "$API" "$LAN" "$ON")" "https://$NAME:8444 https://192.0.2.10:8443 https://$NAME:8444"
same "  the socket accepts it beside the others" "$(of "$IMAGES" "$SOCKET" "$LAN" "$ON")" "http://localhost:8090 http://127.0.0.1:8090 https://192.0.2.10:8443 https://$NAME:8444"
same "  passkeys are made at each address, this computer's first" "$(of "$IMAGES" '.services.api.environment | "\(.APP_WEBAUTHN_RP_ID) \(.APP_WEBAUTHN_ORIGINS)"' "$ON")" "localhost http://localhost:8090,https://$NAME:8444"
same "  and at this computer's alone with no name" "$(of "$IMAGES" '.services.api.environment.APP_WEBAUTHN_ORIGINS')" "http://localhost:8090"
same "  no service is told the shop's own name, which would hold every owner to a second factor" "$(of "$LIVE" '[.services[].environment // {} | select(has("TAILNET_HOST"))] | length' "$ON")" 0
same "  the dev server is told it" "$(of "$LIVE" '.services.web.environment.TAILNET_ORIGIN' "$ON")" "https://$NAME:8444"

# The dev server answers no name it was not given (Vite's own check): the one given and no other.
mkdir -p "$TMPDIR/app/node_modules" "$TMPDIR/app/public" "$TMPDIR/live"; : > "$TMPDIR/app/package-lock.json"
sha256sum "$TMPDIR/app/package-lock.json" | cut -d ' ' -f 1 > "$TMPDIR/app/node_modules/.twes-lock-sum"
printf '#!/bin/sh\n[ "$1" = start ] && echo "$*"\nexit 0\n' > "$TMPDIR/live/npm"; printf '#!/bin/sh\nexit 0\n' > "$TMPDIR/live/wget"; chmod +x "$TMPDIR/live/npm" "$TMPDIR/live/wget"
sed "s|^cd /app\$|cd $TMPDIR/app|" "$ROOT/infra/web/live.sh" > "$TMPDIR/live/live.sh"
serves() { env PATH="$TMPDIR/live:$PATH" TAILNET_ORIGIN="$1" sh "$TMPDIR/live/live.sh" 2>&1; }
same "the dev server with no name starts as it did" "$(serves "")" "start -- --host 0.0.0.0 --port 80 --proxy-config proxy.live.json"
same "  with one, it answers that name, its port left out" "$(serves "https://$NAME:8444")" "start -- --host 0.0.0.0 --port 80 --proxy-config proxy.live.json --allowed-hosts $NAME"

echo "development over Tailscale: $pass passed, $fail failed"
((fail == 0))
