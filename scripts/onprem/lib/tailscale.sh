# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by scripts/onprem/twes: the shop reached from its own devices anywhere, over its private Tailscale network
# (docs/START.md § 16). Tailscale on this computer (under WSL, Windows' own, never one inside Ubuntu) answers
# https://<this computer's name>, holds and renews its certificate, and passes each request to the door of the edge that
# this computer alone reaches (compose.onprem-tailnet.yaml). One rule of Tailscale's is ever opened or closed here, port
# 443 to that door: never another application's, never every rule at once, and never to the internet (« funnel »).
# A shop's computer has no JSON reader, so Tailscale's answers are read as text, their spaces taken out.

ts=()
tailscale_found() { # fills ts with the command of this computer's Tailscale
  local found
  if [[ "$(platform)" == wsl ]]; then
    # Started by systemd, a process is not given Windows' PATH: Tailscale is then looked for where Windows keeps it.
    for found in "${TWES_TAILSCALE:-tailscale.exe}" "/mnt/c/Program Files/Tailscale/tailscale.exe"; do
      ! command -v "$found" >/dev/null || { ts=("$found"); return 0; }
    done
    return 1
  fi
  found=${TWES_TAILSCALE:-tailscale}
  command -v "$found" >/dev/null && ts=("$found")
}
tailscale_text() { "${ts[@]}" "$@" < /dev/null | tr -d ' \r\n\t'; } # its answer on one line, failing when it does

door_port() { local given; given=$(value TAILNET_DOOR_PORT); echo "${given:-8446}"; }

# What https://<name> goes to now: ours, free, public (ours, open to the internet), public-other, or something else. A name this computer had before does not count:
# Tailscale answers no request for it any more, and opening the new one replaces it.
tailnet_holder() { # name, the name before
  local rules mine="{\"Handlers\":{\"/\":{\"Proxy\":\"http://127.0.0.1:$(door_port)\"}}}"
  rules=$(tailscale_text serve status --json) || return 1
  if [[ "$rules" =~ \"AllowFunnel\":\{[^}]*\"$1:443\":true ]]; then
    [[ "$rules" == *"\"$1:443\":$mine"* ]] && echo public || echo public-other
  elif [[ "$rules" == *"\"$1:443\":$mine"* ]]; then echo ours
  elif [[ "$rules" == *"\"$1:443\":"* ]]; then echo other
  elif [[ -n "${2:-}" && "$2" != "$1" && "$rules" == *"\"$2:443\":$mine"* ]]; then echo free
  elif [[ "$rules" == *'"443":{'* ]]; then echo other
  else echo free; fi
}

# What Tailscale says of this computer: whether it is connected, its name, and when its key ends, empty when it does not.
tailscale_read() {
  local said
  said=$(tailscale_text status --json --peers=false) || return 1
  ts_state='' ts_name='' ts_certified='' ts_ends=''
  [[ ! "$said" =~ \"BackendState\":\"([A-Za-z]+)\" ]] || ts_state=${BASH_REMATCH[1]}
  [[ ! "$said" =~ \"DNSName\":\"([a-z0-9.-]+)\.\" ]] || ts_name=${BASH_REMATCH[1]}
  [[ ! "$said" =~ \"KeyExpiry\":\"([0-9]{4}-[0-9]{2}-[0-9]{2})T ]] || ts_ends=${BASH_REMATCH[1]}
  [[ -z "$ts_name" || ! "$said" =~ \"CertDomains\":\[[^]]*\"$ts_name\" ]] || ts_certified=yes
}
key_ends_said() {
  [[ -n "$ts_ends" ]] || return 0
  echo "Tailscale signs this computer out on $ts_ends, and nobody reaches the shop from outside after it: in its admin console, « Machines », this computer's menu, « Disable key expiry »"
}

# An address of the shop asked from this computer, from Windows when it is Windows' Tailscale that answers or asks: a port
# of Ubuntu's that Ubuntu reaches may still not be there for Windows.
answers() { # its URL, then what curl is told
  local ask=curl
  [[ "$(platform)" != wsl || ! -x "${TWES_WINDOWS_CURL:=/mnt/c/Windows/System32/curl.exe}" ]] || ask=$TWES_WINDOWS_CURL
  [[ "$("$ask" -sS --max-time 20 "${@:2}" "$1/api/health" < /dev/null 2>/dev/null)" == *'"status":"ok"'* ]]
}
door_answers() { answers "http://127.0.0.1:$(door_port)" -H "Host: $1"; } # the name Tailscale passes on
# The first request for the name waits for Tailscale to fetch its certificate.
tailnet_answers() { answers "https://$1" --max-time "${2:-90}"; }
own_door_answers() { # localhost, or the address on the shop's network, its certificate the edge's own authority's
  curl -fsS --max-time 10 -o "$state/root.crt" http://localhost/root.crt < /dev/null 2>/dev/null \
    && [[ "$(curl -sS --max-time 10 --cacert "$state/root.crt" "https://$1/api/health" < /dev/null 2>/dev/null)" == *'"status":"ok"'* ]]
}
in_time() { # what is asked, until it answers: the edge listens a moment after it is said started
  local tries
  for ((tries = 0; tries < 6; tries++)); do ! "$@" || return 0; sleep "${TWES_HEALTH_PAUSE:-5}"; done
  return 1
}

serve_open() { "${ts[@]}" serve --bg --https=443 "http://127.0.0.1:$(door_port)" < /dev/null >/dev/null && [[ "$(tailnet_holder "$1")" == ours ]]; }
serve_close() { "${ts[@]}" serve --https=443 off < /dev/null >/dev/null && [[ "$(tailnet_holder "$1")" == free ]]; }

# The installation started with the name given or taken away; one that does not start gets the name it had back.
restarted_as() { # new name, the name before
  set_value TAILNET_HOST "$1" || return 1
  (start) && return 0
  put_name_back "$2"
  return 1
}
put_name_back() {
  set_value TAILNET_HOST "$1" || return 1
  (start) || say "the installation did not start again either: twes start, then twes status"
}
# What « on » did, undone. Tailscale's rule goes first: without the name, the shop publishes 443 on every address again,
# which is refused while Tailscale holds it on its own.
on_undone() { # the name, the name before, whether the rule was made here
  [[ -z "$3" ]] || serve_close "$1" || say "Tailscale did not close port 443 again: tailscale serve --https=443 off, then twes start"
  [[ "$2" == "$1" ]] || put_name_back "$2"
}

tailscale_on() {
  local old held network='' opened='' undone
  start_allowed
  tailscale_found || refuse "Tailscale is not on this computer$([[ "$(platform)" != wsl ]] || echo " (Windows' own is looked for, not one inside Ubuntu)"): install it from https://tailscale.com/download, sign in to the shop's account, then twes tailscale on"
  tailscale_read || refuse "Tailscale did not answer: open it on this computer, then twes tailscale on"
  [[ "$ts_state" == Running && -n "$ts_name" ]] || refuse "Tailscale is not connected on this computer (it says « ${ts_state:-nothing} »): open it, sign in to the shop's account, then twes tailscale on"
  [[ -n "$ts_certified" ]] || refuse "this Tailscale network gives no certificate for $ts_name: in its admin console, under DNS, turn on MagicDNS and HTTPS Certificates, then twes tailscale on"
  edge_answers TAILNET_HOST || refuse "this release does not answer over Tailscale yet: twes update, then twes tailscale on"
  old=$(value TAILNET_HOST)
  held=$(tailnet_holder "$ts_name" "$old") || refuse "tailscale serve status did not answer: open Tailscale on this computer, then twes tailscale on"
  case "$held" in
    public | public-other) refuse "https://$ts_name is open to the whole internet (tailscale funnel): close it with « tailscale funnel --https=443 off », then twes tailscale on" ;;
    other) refuse "https://$ts_name already goes to another program of this computer (tailscale serve status shows it): nothing of it was touched" ;;
  esac
  if [[ "$old" != "$ts_name" ]]; then
    cat >&2 <<EOF
The shop will open at https://$ts_name from the devices signed in to its Tailscale network, and from nowhere else.
https://localhost and the shop's own network keep working as they do now. What changes:
  - Mailed links carry this address: only a device of that network opens them.
  - Owners and administrators must have a second factor: whoever has none sets one up at the next sign-in.
  - A passkey works only at the address it was made at. The first time at this one, sign in with an authenticator code or
    a recovery code, then add a passkey there: whoever has passkeys alone needs a recovery code at hand before.
  - The name $ts_name, not what is behind it, becomes public in the registers every certificate is written in.
EOF
    [[ -z "$old" ]] || echo "  - It replaces https://$old: passkeys made there stop working, and the links already mailed lead nowhere." >&2
    [[ "$(ask "Go on? (yes to accept)")" == yes ]] || refuse "nothing changed"
    # Asked before, since some computers never reach themselves by that address, whatever the phones do.
    ! own_door_answers "$(recall lan-host)" || network=$(recall lan-host)
    restarted_as "$ts_name" "$old" || refuse "the installation did not start with $ts_name, and nothing was opened: $([[ -n "$old" ]] && echo "it is back on $old" || echo "it runs as before")"
  fi
  undone="and what was changed is taken back"
  [[ "$old" != "$ts_name" ]] || undone="and nothing was changed"
  # Each address the shop had still answers, then the door as Tailscale will ask it, before anyone is sent there.
  if ! in_time own_door_answers localhost || { [[ -n "$network" ]] && ! in_time own_door_answers "$(recall lan-host)"; }; then
    on_undone "$ts_name" "$old" ''
    refuse "with $ts_name given, the shop no longer answers at https://localhost or on its own network, $undone"
  fi
  if ! in_time door_answers "$ts_name"; then
    on_undone "$ts_name" "$old" ''
    refuse "the application does not answer at http://127.0.0.1:$(door_port), where Tailscale would send its visitors (is another program using that port? TAILNET_DOOR_PORT in $values names another), $undone"
  fi
  if [[ "$held" != ours ]]; then
    if ! serve_open "$ts_name"; then
      on_undone "$ts_name" "$old" ''
      refuse "Tailscale did not open https://$ts_name (what it said is above), $undone"
    fi
    opened=yes
  fi
  # The address itself, as the links open it on this computer: a rule of Tailscale's that reads well may still lead nowhere.
  say "asking https://$ts_name, which may take some minutes while Tailscale fetches its certificate"
  if ! in_time tailnet_answers "$ts_name"; then
    on_undone "$ts_name" "$old" "$opened"
    refuse "https://$ts_name does not answer from this computer (is another program using port 443 of its Tailscale address?), $undone"
  fi
  # Windows' Tailscale disconnects when nobody is signed in to Windows, unless told to stay.
  if [[ "$(platform)" == wsl ]] && ! "${ts[@]}" set --unattended=true < /dev/null; then
    say "Tailscale may stop when nobody is signed in to Windows: in its menu, Preferences, tick « Run unattended »"
  fi
  say "Tailscale on: https://$ts_name, from the shop's own Tailscale devices"
  key_ends_said >&2
  echo "It answers from this computer; open it once from a phone signed in to that network, its Wi-Fi off." >&2
}

tailscale_off() {
  local old held closed=''
  start_allowed
  old=$(value TAILNET_HOST)
  if [[ -n "$old" ]]; then
    echo "https://$old will no longer open: the links already mailed lead nowhere, and passkeys made there wait for the address to come back." >&2
    [[ "$(ask "Go on? (yes to accept)")" == yes ]] || refuse "nothing changed"
  fi
  # Tailscale's rule first: without the name, the shop publishes 443 on every address again, refused while Tailscale
  # holds it on its own. Tailscale gone from here holds nothing; one that does not answer is said.
  if tailscale_found; then
    if ! tailscale_read || [[ -z "$ts_name" ]] || ! held=$(tailnet_holder "$ts_name"); then
      [[ -z "$old" ]] || say "Tailscale does not answer: once it does, tailscale serve --https=443 off"
    elif [[ "$held" == ours || "$held" == public ]]; then
      serve_close "$ts_name" || refuse "Tailscale did not close https://$ts_name (what it said is above): nothing changed"
      closed=yes
    elif [[ -n "$old" && "$old" != "$ts_name" && "$(tailnet_holder "$old")" == ours ]]; then
      refuse "this computer is now called $ts_name in Tailscale, which still holds port 443 for $old: twes tailscale on takes the new name, then twes tailscale off. Nothing changed"
    fi
  fi
  if [[ -n "$old" ]] && ! restarted_as '' "$old"; then
    [[ -z "$closed" ]] || serve_open "$ts_name" || say "Tailscale did not open https://$ts_name again: twes tailscale on"
    refuse "the installation did not start without $old, and it is still on (does another program hold port 443 of this computer? tailscale serve status)"
  fi
  say "Tailscale off: the shop opens at https://localhost and from its own network"
}

# On, off, or what stands between the two: the name given here against what Tailscale does with it.
tailscale_status() {
  local name held
  name=$(value TAILNET_HOST)
  [[ -n "$name" ]] || { echo "off: the shop opens from its own network only; twes tailscale on"; return 0; }
  tailscale_found || { echo "https://$name does not open: Tailscale is not on this computer any more"; return 0; }
  tailscale_read || { echo "https://$name: not read, Tailscale does not answer; open it on this computer"; return 0; }
  [[ "$ts_state" == Running ]] || { echo "https://$name does not open: Tailscale is not connected on this computer (« ${ts_state:-nothing} »)"; return 0; }
  [[ "$ts_name" == "$name" ]] || { echo "https://$name does not open: this computer is now called $ts_name in Tailscale; give it its name back there, or twes tailscale on"; return 0; }
  held=$(tailnet_holder "$name") || { echo "https://$name: not read, tailscale serve status does not answer"; return 0; }
  case "$held" in
    ours) if tailnet_answers "$name" 20; then echo "https://$name, which mailed links carry"
      else echo "https://$name does not answer from this computer, though Tailscale sends it to the application: twes tailscale on says why"; fi ;;
    public | public-other) echo "https://$name is OPEN TO THE WHOLE INTERNET: tailscale funnel --https=443 off" ;;
    *) echo "https://$name does not open: Tailscale does not send it to the application; twes tailscale on" ;;
  esac
  key_ends_said
}
