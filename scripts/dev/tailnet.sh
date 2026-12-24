#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Development reached from the developer's own devices over Tailscale (docs/START.md § 0): « tailscale serve » answers
# https://<this machine's name>:<port> on the private network, with a real certificate, and sends it to the web tier.
# The name and port are DEV_TAILNET_HOST, from the shell or .env.local; empty, development is on localhost alone.
# One machine has one name, so each application on it takes a port of its own: only the port given here is ever opened
# or closed, never another application's, never every rule at once, and never to the internet (« funnel »), since
# development's passwords are in the repository. Not the shop's TAILNET_HOST, which also holds owners to a second factor.
# Usage: tailnet.sh on|off      make tailnet, make tailnet-off
#        tailnet.sh valid       what make up asks first: the name reads as one
#        tailnet.sh status      what make up says last; it reports and never fails
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
act=${1:-}
[[ "$act" =~ ^(on|off|valid|status)$ ]] || { echo "Usage: tailnet.sh on|off|valid|status" >&2; exit 2; }
given=${DEV_TAILNET_HOST:-} target=http://127.0.0.1:${WEB_PORT:-8090}

# A status is a line under make up's own: what is wrong is said there, and the stack is up all the same.
refuse() { if [[ "$act" == status ]]; then echo "Tailscale: $1"; exit 0; fi; echo "tailnet: $1" >&2; exit 1; }

[[ -n "$given" ]] || refuse "no name given: write DEV_TAILNET_HOST=<this machine's Tailscale name>:<a free port> in .env.local, such as my-pc.tail1234.ts.net:8444 (docs/START.md § 0)"
label='[a-z0-9]([a-z0-9-]*[a-z0-9])?'
name=${given%%:*} port=443
[[ "$given" != *:* ]] || port=${given#*:}
if ! [[ "$name" =~ ^$label(\.$label)+$ && "$port" =~ ^[1-9][0-9]{0,4}$ ]] || ((port > 65535)); then
  refuse "DEV_TAILNET_HOST=$given is no name and port: this machine's Tailscale name in lower case and a port, nothing else, such as my-pc.tail1234.ts.net:8444"
fi
[[ "$act" != valid ]] || exit 0

if [[ "$act" == status ]] && ! type -P tailscale >/dev/null; then refuse "DEV_TAILNET_HOST is given and tailscale is not installed here"; fi
bash "$root/scripts/lib/host-needs.sh" tailnet jq tailscale || exit 2
address=https://$given key=$name:$port

# What holds the port now: ours, free, public, or what another application put there. A question Tailscale leaves
# unanswered is said, never read as « nothing there ».
holder() {
  local rules
  rules=$(tailscale serve status --json) || return 1
  jq -rn --argjson rules "${rules:-null}" --arg key "$key" --arg port "$port" --arg target "$target" '
    ($rules // {}) as $r | ($r.Web[$key].Handlers // {}) as $paths
    | if $r.AllowFunnel[$key] == true then "public"
      elif $paths == {"/": {Proxy: $target}} then "ours"
      elif $paths != {} then ([$paths[] | .Proxy // .Path // .Text // "something else"] | join(", "))
      elif $r.TCP[$port] != null then ($r.TCP[$port].TCPForward // "something else")
      else "free" end'
}
held=$(holder) || refuse "tailscale serve status did not answer: is Tailscale running here (tailscale status)?"
public="$address is open to the whole internet (tailscale funnel), and development's passwords are in the repository: close it with « tailscale funnel --https=$port off »"

case "$act" in
  status)
    case "$held" in
      ours) echo "From your Tailscale devices: $address" ;;
      public) refuse "$public" ;;
      free) refuse "$address is not opened yet: make tailnet" ;;
      *) refuse "port $port of $name already goes to $held: give DEV_TAILNET_HOST another port" ;;
    esac ;;
  on)
    state=$(tailscale status --json) || refuse "tailscale status did not answer: is Tailscale running here?"
    [[ $(jq -r '.BackendState // ""' <<<"$state") == Running ]] || refuse "Tailscale is not connected here: tailscale up"
    here=$(jq -r '.Self.DNSName // "" | rtrimstr(".")' <<<"$state")
    [[ "$name" == "$here" ]] || refuse "$name is not this machine's name, which is $here: only its own can be answered here"
    jq -e --arg name "$name" '.CertDomains // [] | index($name) != null' >/dev/null <<<"$state" \
      || refuse "this Tailscale network gives no certificate for $name: turn on MagicDNS and HTTPS Certificates in its admin console, under DNS"
    case "$held" in
      ours) echo "Already open: $address"; exit 0 ;;
      public) refuse "$public" ;;
      free) ;;
      *) refuse "port $port of $name already goes to $held: give DEV_TAILNET_HOST another port" ;;
    esac
    tailscale serve --bg --https="$port" "$target" >/dev/null || refuse "Tailscale refused to open $address (above)"
    [[ $(holder) == ours ]] || refuse "$address was asked for and tailscale serve status does not show it"
    echo "Open to your own Tailscale devices: $address (kept after a restart; make tailnet-off closes it)"
    echo "Run make up again for the application to answer there." ;;
  off)
    case "$held" in
      free) echo "There is nothing to close at $address"; exit 0 ;;
      ours) ;;
      public) refuse "$public" ;;
      *) refuse "port $port of $name goes to $held, not to this application: left as it is" ;;
    esac
    tailscale serve --https="$port" off >/dev/null || refuse "Tailscale refused to close $address (above)"
    [[ $(holder) == free ]] || refuse "$address was closed and tailscale serve status still shows it"
    echo "Closed: $address. Empty DEV_TAILNET_HOST and run make up for links to leave it too." ;;
esac
