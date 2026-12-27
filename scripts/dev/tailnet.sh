#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Development reached from the developer's own devices over Tailscale (docs/START.md § 0): « tailscale serve » answers
# https://<this machine's name>:<port> on the private network, with a real certificate, and sends it to the web tier,
# and the next port to the development mail inbox (Mailpit), which every mail of the application lands in.
# The name and port are DEV_TAILNET_HOST, from the shell or .env.local; empty, development is on localhost alone.
# DEV_TAILNET_MAIL_PORT names another port for the inbox.
# One machine has one name, so each application on it takes ports of its own: only the two given here are ever opened
# or closed, never another application's, never every rule at once, and never to the internet (« funnel »), since
# development's passwords are in the repository and the inbox has none. Not the shop's TAILNET_HOST, which also holds
# owners to a second factor.
# Usage: tailnet.sh on|off      make tailnet, make tailnet-off
#        tailnet.sh valid       what make up asks first: the name reads as one
#        tailnet.sh status      what make up says last; it reports and never fails
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
act=${1:-}
[[ "$act" =~ ^(on|off|valid|status)$ ]] || { echo "Usage: tailnet.sh on|off|valid|status" >&2; exit 2; }
given=${DEV_TAILNET_HOST:-}

# A status is a line under make up's own: what is wrong is said there, and the stack is up all the same.
refuse() { if [[ "$act" == status ]]; then echo "Tailscale: $1"; exit 0; fi; echo "tailnet: $1" >&2; exit 1; }

[[ -n "$given" ]] || refuse "no name given: write DEV_TAILNET_HOST=<this machine's Tailscale name>:<a free port> in .env.local, such as my-pc.tail1234.ts.net:8444 (docs/START.md § 0)"
label='[a-z0-9]([a-z0-9-]*[a-z0-9])?'
name=${given%%:*} port=443
[[ "$given" != *:* ]] || port=${given#*:}
if ! [[ "$name" =~ ^$label(\.$label)+$ && "$port" =~ ^[1-9][0-9]{0,4}$ ]] || ((port > 65535)); then
  refuse "DEV_TAILNET_HOST=$given is no name and port: this machine's Tailscale name in lower case and a port, nothing else, such as my-pc.tail1234.ts.net:8444"
fi
mail=${DEV_TAILNET_MAIL_PORT:-$((port + 1))}
if ! [[ "$mail" =~ ^[1-9][0-9]{0,4}$ ]] || ((mail > 65535 || mail == port)); then
  refuse "DEV_TAILNET_MAIL_PORT=$mail is no port of its own for the mail inbox: a number up to 65535, other than $port"
fi
[[ "$act" != valid ]] || exit 0

if [[ "$act" == status ]]; then
  for tool in tailscale jq; do type -P "$tool" >/dev/null || refuse "DEV_TAILNET_HOST is given and $tool is not installed here"; done
fi
bash "$root/scripts/lib/host-needs.sh" tailnet jq tailscale || exit 2
# What each port opens, the application first: its address, where it goes, and the setting that moves it.
ports=("$port" "$mail")
declare -A address=(["$port"]="https://$given" ["$mail"]="https://$name:$mail")
declare -A target=(["$port"]="http://127.0.0.1:${WEB_PORT:-8090}" ["$mail"]="http://127.0.0.1:${MAILPIT_UI_PORT:-8092}")
declare -A what=(["$port"]="" ["$mail"]=" (the mail inbox)")
declare -A setting=(["$port"]="DEV_TAILNET_HOST another port" ["$mail"]="DEV_TAILNET_MAIL_PORT another one")

# What holds a port now: ours, free, public, or what another application put there. A question Tailscale leaves
# unanswered is said, never read as « nothing there ».
holder() {
  local rules
  rules=$(tailscale serve status --json) || return 1
  jq -rn --argjson rules "${rules:-null}" --arg key "$name:$1" --arg port "$1" --arg target "${target[$1]}" '
    ($rules // {}) as $r | ($r.Web[$key].Handlers // {}) as $paths
    | if $r.AllowFunnel[$key] == true then "public"
      elif $paths == {"/": {Proxy: $target}} then "ours"
      elif $paths != {} then ([$paths[] | .Proxy // .Path // .Text // "something else"] | join(", "))
      elif $r.TCP[$port] != null then ($r.TCP[$port].TCPForward // "something else")
      else "free" end'
}
declare -A held
for one in "${ports[@]}"; do
  held[$one]=$(holder "$one") || refuse "tailscale serve status did not answer: is Tailscale running here (tailscale status)?"
done
public() { echo "${address[$1]}${what[$1]} is open to the whole internet (tailscale funnel), and development's passwords are in the repository: close it with « tailscale funnel --https=$1 off »"; }
taken() { echo "port $1 of $name already goes to ${held[$1]}: give ${setting[$1]}"; }

case "$act" in
  status)
    for one in "${ports[@]}"; do
      case "${held[$one]}" in
        ours) echo "From your Tailscale devices: ${address[$one]}${what[$one]}" ;;
        public) echo "Tailscale: $(public "$one")" ;;
        free) echo "Tailscale: ${address[$one]}${what[$one]} is not opened yet: make tailnet" ;;
        *) echo "Tailscale: $(taken "$one")" ;;
      esac
    done ;;
  on)
    state=$(tailscale status --json) || refuse "tailscale status did not answer: is Tailscale running here?"
    [[ $(jq -r '.BackendState // ""' <<<"$state") == Running ]] || refuse "Tailscale is not connected here: tailscale up"
    here=$(jq -r '.Self.DNSName // "" | rtrimstr(".")' <<<"$state")
    [[ "$name" == "$here" ]] || refuse "$name is not this machine's name, which is $here: only its own can be answered here"
    jq -e --arg name "$name" '.CertDomains // [] | index($name) != null' >/dev/null <<<"$state" \
      || refuse "this Tailscale network gives no certificate for $name: turn on MagicDNS and HTTPS Certificates in its admin console, under DNS"
    # Both are looked at before either is opened, so a refusal leaves neither half done.
    for one in "${ports[@]}"; do
      case "${held[$one]}" in
        ours | free) ;;
        public) refuse "$(public "$one")" ;;
        *) refuse "$(taken "$one")" ;;
      esac
    done
    for one in "${ports[@]}"; do
      if [[ "${held[$one]}" == ours ]]; then echo "Already open: ${address[$one]}${what[$one]}"; continue; fi
      tailscale serve --bg --https="$one" "${target[$one]}" >/dev/null || refuse "Tailscale refused to open ${address[$one]} (above)"
      [[ $(holder "$one") == ours ]] || refuse "${address[$one]} was asked for and tailscale serve status does not show it"
      echo "Open to your own Tailscale devices: ${address[$one]}${what[$one]} (kept after a restart; make tailnet-off closes it)"
    done
    echo "Run make up again for the application to answer there." ;;
  off)
    left=0
    for one in "${ports[@]}"; do
      case "${held[$one]}" in
        free) echo "There is nothing to close at ${address[$one]}${what[$one]}" ;;
        ours)
          tailscale serve --https="$one" off >/dev/null || refuse "Tailscale refused to close ${address[$one]} (above)"
          [[ $(holder "$one") == free ]] || refuse "${address[$one]} was closed and tailscale serve status still shows it"
          echo "Closed: ${address[$one]}${what[$one]}" ;;
        public) echo "tailnet: $(public "$one")" >&2; left=1 ;;
        *) echo "tailnet: port $one of $name goes to ${held[$one]}, not to this application: left as it is" >&2; left=1 ;;
      esac
    done
    ((left == 0)) || exit 1
    echo "Empty DEV_TAILNET_HOST and run make up for links to leave it too." ;;
esac
