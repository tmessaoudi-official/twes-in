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

# What stands between the shop and its Tailscale address now, in one word: off, open, absent, silent, signed-out, renamed,
# unread (its rules), public, unruled, or dead (its rule there, no answer). Read by status, a person's, and by tick.
tailnet_read() { # seconds the address itself is given to answer, none when it is not asked
  local name held
  name=$(value TAILNET_HOST) ts_state='' ts_name='' ts_ends=''
  if [[ -z "$name" ]]; then tailnet_is=off
  elif ! tailscale_found; then tailnet_is=absent
  elif ! tailscale_read; then tailnet_is=silent
  elif [[ "$ts_state" != Running ]]; then tailnet_is=signed-out
  elif [[ "$ts_name" != "$name" ]]; then tailnet_is=renamed
  elif ! held=$(tailnet_holder "$name"); then tailnet_is=unread
  elif [[ "$held" == public* ]]; then tailnet_is=public
  elif [[ "$held" != ours ]]; then tailnet_is=unruled
  elif [[ -n "${1:-}" ]] && ! tailnet_answers "$name" "$1"; then tailnet_is=dead
  else tailnet_is=open; fi
}

# On, off, or what stands between the two: the name given here against what Tailscale does with it.
tailscale_status() {
  local name; name=$(value TAILNET_HOST)
  tailnet_read 20
  case "$tailnet_is" in
    off) echo "off: the shop opens from its own network only; twes tailscale on" ;;
    absent) echo "https://$name does not open: Tailscale is not on this computer any more" ;;
    silent) echo "https://$name: not read, Tailscale does not answer; open it on this computer" ;;
    signed-out) echo "https://$name does not open: Tailscale is not connected on this computer (« ${ts_state:-nothing} »)" ;;
    renamed) echo "https://$name does not open: this computer is now called $ts_name in Tailscale; give it its name back there, or twes tailscale on" ;;
    unread) echo "https://$name: not read, tailscale serve status does not answer" ;;
    public) echo "https://$name is OPEN TO THE WHOLE INTERNET: tailscale funnel --https=443 off" ;;
    unruled) echo "https://$name does not open: Tailscale does not send it to the application; twes tailscale on" ;;
    dead) echo "https://$name does not answer from this computer, though Tailscale sends it to the application: twes tailscale on says why" ;;
    open) echo "https://$name, which mailed links carry" ;;
  esac
  case "$tailnet_is" in open | dead | public | unruled) key_ends_said ;; esac
}

# The days left before Tailscale signs this computer out, nothing when its key does not end or its day cannot be read.
key_days_left() {
  local ends
  [[ -n "$ts_ends" ]] || return 0
  if date -d @0 +%s >/dev/null 2>&1; then ends=$(date -u -d "$ts_ends" +%s); else ends=$(date -u -j -f '%F %T' "$ts_ends 00:00:00" +%s); fi || return 0
  echo $(((ends - $(now) + 86399) / 86400))
}
# Tick's: an address that stops opening behind the shop's back, seen today only by whoever asks twes status, is mailed to
# the developer, once for each reason (state/tailnet-told), and its key's end days before. Nobody is told while Tailscale
# still connects after a start or a waking, nor that the address does not answer while the application itself does not.
tailnet_told() { # when the computer has been awake since, what fails in the application
  local name why='' left reason first stays
  name=$(value TAILNET_HOST)
  [[ -n "$name" ]] || { rm -f "$state/tailnet-told"; return 0; }
  (($(now) - $1 >= 600)) || return 0
  if [[ -z "$2" ]]; then tailnet_read 20; else tailnet_read; fi
  reason=$tailnet_is
  first="https://$name ne s'ouvre plus par Tailscale"
  stays="Les appareils du magasin ne l'ouvrent plus hors de son réseau, et les liens envoyés par courrier ne mènent nulle part ; https://localhost et le réseau du magasin ne changent pas."
  case "$tailnet_is" in
    absent) why="Tailscale n'est plus installé sur cet ordinateur. $stays Installez-le (https://tailscale.com/download), connectez-le au compte du magasin, puis lancez twes tailscale on." ;;
    silent) why="Tailscale ne répond pas sur cet ordinateur. $stays Ouvrez Tailscale sur cet ordinateur, puis lancez twes tailscale status." ;;
    signed-out) why="Tailscale est déconnecté de cet ordinateur (il répond « ${ts_state:-rien} »). $stays Ouvrez Tailscale sur cet ordinateur et connectez-le au compte du magasin, puis dans sa console d'administration, « Machines », menu de cet ordinateur, choisissez « Disable key expiry »." ;;
    renamed) why="Cet ordinateur s'appelle maintenant $ts_name dans Tailscale. $stays Rendez-lui son nom dans la console d'administration de Tailscale, ou lancez twes tailscale on, qui prend le nouveau : les clés d'accès (passkeys) créées à l'ancienne adresse ne servent plus à la nouvelle." ;;
    unread) why="Tailscale ne dit plus où il envoie cette adresse (tailscale serve status ne répond pas). Ouvrez Tailscale sur cet ordinateur, puis lancez twes tailscale status." ;;
    unruled) why="Tailscale n'envoie plus cette adresse à l'application. $stays Lancez twes tailscale on, qui la rouvre." ;;
    dead) why="Tailscale envoie cette adresse à l'application, mais elle ne répond pas depuis cet ordinateur. $stays Lancez twes tailscale on, qui dit pourquoi." ;;
    public)
      first="https://$name est ouverte à tout Internet"
      why="Tailscale ouvre cette adresse à tout Internet (« funnel »), et non aux seuls appareils du magasin. Fermez-la sur cet ordinateur : tailscale funnel --https=443 off." ;;
    open)
      left=$(key_days_left)
      if [[ -n "$left" ]] && ((left <= 14)); then
        reason="key-$ts_ends"; ((left > 3)) || reason+=-soon
        first="Tailscale déconnecte cet ordinateur le $ts_ends"
        why="La clé Tailscale de cet ordinateur finit le $ts_ends : après ce jour, personne n'ouvre https://$name. Dans la console d'administration de Tailscale, « Machines », menu de cet ordinateur, choisissez « Disable key expiry » : elle ne finit plus."
      fi ;;
  esac
  [[ -n "$why" ]] || { rm -f "$state/tailnet-told"; return 0; }
  [[ "$(recall tailnet-told)" != "$reason" ]] || return 0
  note tailnet-told "$reason"
  say "https://$name over Tailscale: $reason, the developer is mailed"
  mail_alert "[twes-in $(hostname)] $first" "$why"
}
