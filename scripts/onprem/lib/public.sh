# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by scripts/onprem/twes: the shop opened on the internet at a name of its own (docs/START.md § 16), off until
# asked for by typing that name. An edge of its own answers it (compose.onprem-public.yaml), on one port of this computer
# the shop's router forwards port 443 to; its certificate comes from a public authority, which asks for it at that name
# on port 443, so a certificate a browser trusts is also the proof that the forward works. What would leave it shut, or
# open more than this one port, is asked before anything changes, and what fails on the way is taken back.

public_door_port() { local given; given=$(value PUBLIC_DOOR_PORT); echo "${given:-8447}"; }

# The addresses of a name as the internet sees them, one a line: asked of a public resolver over HTTPS, since the shop's
# router may answer its own. It fails when the resolver could not be asked, which is never « no address ».
public_addresses() { # name, A or AAAA
  local said kind=1
  [[ "$2" == A ]] || kind=28
  said=$(curl -fsS --max-time 15 -H 'accept: application/dns-json' "https://1.1.1.1/dns-query?name=$1&type=$2" < /dev/null 2>/dev/null | tr -d ' \r\n\t') || return 1
  # 0 it has that name, 3 there is no such name; anything else is a resolver that could not tell.
  [[ "$said" =~ \"Status\":(0|3)[,}] ]] || return 1
  while [[ "$said" =~ \"type\":$kind,\"TTL\":[0-9]+,\"data\":\"([0-9A-Fa-f.:]+)\"(.*) ]]; do
    echo "${BASH_REMATCH[1]}"; said=${BASH_REMATCH[2]}
  done
}

# The name asked on this computer as the internet asks it, at the public edge's own port: only a certificate a browser
# trusts passes, which the authority gives once it has reached the shop at that name.
public_answers() { [[ "$(curl -sS --max-time 20 --connect-to "$1:443:127.0.0.1:$(public_door_port)" "https://$1/api/health" < /dev/null 2>/dev/null)" == *'"status":"ok"'* ]]; }
in_public_time() { # some three minutes: the authority is asked again after a first refusal
  local tries
  for ((tries = 0; tries < 18; tries++)); do ! public_answers "$1" || return 0; sleep "${TWES_PUBLIC_PAUSE:-10}"; done
  return 1
}

public_restarted_as() { # new name, the name before
  set_value PUBLIC_HOST "$1" || return 1
  (start) && return 0
  public_name_back "$2"
  return 1
}
public_name_back() {
  set_value PUBLIC_HOST "$1" || return 1
  (start) || say "the installation did not start again either: twes start, then twes status"
}

public_on() { # the name
  local name=$1 old label='[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?' wan addresses address route why kept network reaches=''
  start_allowed
  [[ "$name" =~ ^($label\.)+[a-z]([a-z0-9-]*[a-z0-9])?$ ]] \
    || refuse "« $name » is no public name: a name alone, in lower case, such as shop.example.org, with no scheme, port or path"
  [[ "$name" != *.ts.net ]] || refuse "$name is Tailscale's, which opens to the shop's own devices alone: twes tailscale on"
  edge_answers PUBLIC_HOST || refuse "this release does not answer on the internet yet: twes update, then twes public on $name"
  why=$(value PUBLIC_HTTPS_PORT)
  [[ -z "$why" || "$why" == 443 ]] \
    || refuse "$values say PUBLIC_HTTPS_PORT=$why: the authority that signs the certificate asks for it on port 443 alone. Empty it, forward port 443, then twes public on $name"
  [[ -z "$(value PUBLIC_HTTP_PORT)" ]] || refuse "$values say PUBLIC_HTTP_PORT=$(value PUBLIC_HTTP_PORT): plain HTTP is never opened to the internet. Empty it, then twes public on $name"
  if route=$(route_hops); then
    why=$(route_blocked "$route")
    [[ -z "$why" ]] || refuse "this computer is $why. Ask the internet provider for a public address, or use twes tailscale on"
  fi
  wan=$(wan_address) || refuse "the shop's internet address could not be read (api.ipify.org did not answer), so nothing says whether $name leads here: try again"
  addresses=$(public_addresses "$name" A) || refuse "the internet's name servers could not be asked where $name leads (1.1.1.1 did not answer): try again"
  [[ -n "$addresses" ]] || refuse "$name leads nowhere on the internet: where that name is managed, give it an A record to $wan, the shop's address, and try again once it is known there"
  while IFS= read -r address; do
    [[ "$address" == "$wan" ]] || refuse "$name leads to $address on the internet, and the shop's address is $wan: correct its A record where that name is managed, and try again"
  done <<< "$addresses"
  # An IPv6 address of this computer is not behind the router's forward: whoever takes that road meets another door, or none.
  addresses=$(public_addresses "$name" AAAA) || refuse "the internet's name servers could not be asked whether $name has an IPv6 address (1.1.1.1 did not answer): try again"
  [[ -z "$addresses" ]] || refuse "$name also has an IPv6 address (${addresses%%$'\n'*}), which the shop does not answer: remove its AAAA record where that name is managed, and try again"
  old=$(value PUBLIC_HOST)
  if [[ "$old" != "$name" ]]; then
    network=$(recall lan-host)
    cat >&2 <<EOF_SAID
The shop will open at https://$name from the whole internet: anyone can reach its sign-in page.
https://localhost and the shop's own network keep working as they do now. What changes:
  - Everyone must have a second factor: whoever has none sets one up at the next sign-in.
  - A passkey works only at the address it was made at: the first time at this one, sign in with an authenticator code or
    a recovery code, then add a passkey there.
  - Mailed links stay on the address they carry today.
  - The name $name becomes public in the registers every certificate is written in, and is soon visited by strangers.
In the shop's router, port 443 from the internet, and no other, must go to $network, port $(public_door_port) (TCP).
EOF_SAID
    ! docker_desktop || echo "  - Docker Desktop is known to show the shop one address for every visitor: strangers guessing a password here can lock its holder out for a quarter hour, even at the counter. The installer's -Engine Wsl does not." >&2
    [[ -z "$old" ]] || echo "  - It replaces https://$old: passkeys made there stop working, and that address no longer opens." >&2
    [[ "$(ask "To go on, type the name, $name:")" == "$name" ]] || refuse "nothing changed"
    why=$(backup_folder_ready) || refuse "$why: nothing changed, since the installation is backed up before it is opened"
    kept=$(compose exec -T backup twes-backup before-update | sed -n 's/.*before-update: //p' | tail -n 1) || kept=''
    [[ "$kept" =~ ^[0-9]{8}-[0-9]{6}F(_[0-9]{8}-[0-9]{6}[DI])?$ ]] || refuse "the backup taken before opening did not finish, and nothing changed: twes status says why"
    say "backed up before opening: $kept"
    ! own_door_answers "$network" || reaches=yes
    public_restarted_as "$name" "$old" || refuse "the installation did not start with $name, and nothing was opened: $([[ -n "$old" ]] && echo "it is back on $old" || echo "it runs as before")"
    if ! in_time own_door_answers localhost || { [[ -n "$reaches" ]] && ! in_time own_door_answers "$network"; }; then
      public_name_back "$old"
      refuse "with $name given, the shop no longer answers at https://localhost or on its own network, and what was changed is taken back"
    fi
  fi
  say "asking for the certificate of https://$name, which takes up to three minutes"
  if ! in_public_time "$name"; then
    if [[ "$old" == "$name" ]]; then why="It was on already, and was left so"; else public_name_back "$old"; why="What was changed is taken back"; fi
    refuse "https://$name got no certificate, which is asked for from the internet, on port 443: in the shop's router, does port 443 go to $(recall lan-host), port $(public_door_port) (TCP), and does this computer's firewall let it in? $why"
  fi
  # Where the router's forward goes, as far as is known here: a computer that moves away from it is told.
  note public-door "$(recall lan-host)"
  say "public on: https://$name, from the whole internet"
  echo "Open it once from a phone, its Wi-Fi off: only that shows the road from outside. twes public off closes it." >&2
}

public_off() {
  local old
  start_allowed
  old=$(value PUBLIC_HOST)
  if [[ -n "$old" ]]; then
    echo "https://$old will no longer open. Passkeys made there wait for the address to come back; every other address stays." >&2
    [[ "$(ask "Go on? (yes to accept)")" == yes ]] || refuse "nothing changed"
    public_restarted_as '' "$old" || refuse "the installation did not start without $old, and it is still on"
    rm -f "$state/public-door"
    echo "Remove the forward of port 443 from the shop's router as well: it leads nowhere now." >&2
  fi
  say "public off: nothing of the shop opens from the internet"
}

# What this computer sees of the road from the internet to that name: the public edge asked here, then where the name leads
# against the shop's own internet address, then its address against the one the router sent port 443 to. Whether the router
# still sends it is seen from outside alone, so « seen » is all that is ever claimed.
public_is='' public_wan='' public_leads=''
public_read() { # name
  local address addresses door here
  public_wan='' public_leads=''
  public_answers "$1" || { public_is=silent; return 0; }
  door=$(recall public-door) here=$(recall lan-host)
  # Its network down for now, it has no address to send the router to.
  if [[ -n "$door" && "$door" != "$here" && "$here" != 127.* ]]; then public_is=moved public_leads=$door; return 0; fi
  public_is=unread
  public_wan=$(wan_address) || return 0
  addresses=$(public_addresses "$1" A) || return 0
  [[ -n "$addresses" ]] || { public_is=nowhere; return 0; }
  while IFS= read -r address; do
    [[ "$address" == "$public_wan" ]] || { public_is=elsewhere public_leads=$address; return 0; }
  done <<< "$addresses"
  addresses=$(public_addresses "$1" AAAA) || return 0
  [[ -z "$addresses" ]] || { public_is=ipv6 public_leads=${addresses%%$'\n'*}; return 0; }
  public_is=seen
}

public_status() {
  local name port; name=$(value PUBLIC_HOST) port=$(value PUBLIC_HTTPS_PORT)
  if [[ -z "$name" ]]; then echo "off"
  elif [[ "${port:-443}" != 443 ]]; then echo "https://$name:$port is given, but only port 443 gets a certificate: empty PUBLIC_HTTPS_PORT in $values, then twes public on $name"
  elif ! edge_answers PUBLIC_HOST; then echo "https://$name is given, but this release's edge does not answer it: empty PUBLIC_HOST in $values, then twes start"
  else
    public_read "$name"
    case "$public_is" in
      silent) echo "https://$name has no certificate, or its edge does not answer: twes public on $name says why" ;;
      moved) echo "https://$name: this computer was at $public_leads when it was opened, and is at $(recall lan-host) now: in the router, port 443 must go to $(recall lan-host), port $(public_door_port) (TCP), then twes public on $name" ;;
      nowhere) echo "https://$name does not open from outside: its name leads nowhere on the internet: give it an A record to $public_wan, the shop's address" ;;
      elsewhere) echo "https://$name does not open from outside: its name leads to $public_leads, and the shop's internet address is $public_wan: correct its A record where that name is managed" ;;
      ipv6) echo "https://$name does not open for everyone: its name also has an IPv6 address ($public_leads), which the shop does not answer: remove its AAAA record where that name is managed" ;;
      unread) echo "https://$name: its edge answers with a certificate. Where its name leads could not be read (api.ipify.org or 1.1.1.1 did not answer), and only a phone, its Wi-Fi off, shows that it opens from outside" ;;
      seen) echo "https://$name: its edge answers with a certificate, and its name leads to the shop's internet address ($public_wan). Only a phone, its Wi-Fi off, shows that it opens from outside" ;;
    esac
  fi
}

# Tick's, as tailnet_told is Tailscale's: once for each reason (state/public-told), and only one the tick before read too
# (state/public-wrong), as a name follows a new address some minutes late. What could not be read tells nothing new.
public_told() { # when the computer has been awake since, what fails in the application
  local name port why='' first reason stays="https://localhost et le réseau du magasin ne changent pas."
  name=$(value PUBLIC_HOST) port=$(value PUBLIC_HTTPS_PORT)
  [[ -n "$name" && "${port:-443}" == 443 ]] && edge_answers PUBLIC_HOST || { rm -f "$state/public-told" "$state/public-wrong"; return 0; }
  # Its edge answers nothing while the application is down, which is told already.
  [[ -z "$2" ]] && (($(now) - $1 >= 600)) || return 0
  public_read "$name"
  first="https://$name ne s'ouvre plus depuis Internet"
  case "$public_is" in
    unread) return 0 ;;
    silent) why="L'adresse publique du magasin, https://$name, ne répond pas sur cet ordinateur, ou son certificat n'est plus valable. $stays Lancez twes public on $name, qui dit pourquoi." ;;
    moved)
      first="https://$name : la box doit être réglée"
      why="Cet ordinateur était à l'adresse $public_leads du réseau du magasin quand https://$name a été ouverte ; il est maintenant à $(recall lan-host). $stays Dans la box, envoyez le port 443 vers $(recall lan-host), port $(public_door_port) (TCP), et réservez-lui cette adresse, puis lancez twes public on $name." ;;
    nowhere) why="Le nom $name ne mène nulle part sur Internet. $stays Là où ce nom est géré, donnez-lui un enregistrement A vers $public_wan, l'adresse Internet du magasin." ;;
    elsewhere) why="Le nom $name mène à $public_leads, alors que l'adresse Internet du magasin est $public_wan. $stays Là où ce nom est géré, corrigez son enregistrement A. Si l'adresse du magasin change souvent, demandez une adresse fixe au fournisseur, ou laissez la box tenir le nom à jour (DNS dynamique)." ;;
    ipv6)
      first="https://$name ne s'ouvre pas pour tout le monde"
      why="Le nom $name a aussi une adresse IPv6 ($public_leads), à laquelle le magasin ne répond pas. $stays Là où ce nom est géré, retirez son enregistrement AAAA." ;;
  esac
  [[ -n "$why" ]] || { rm -f "$state/public-told" "$state/public-wrong"; return 0; }
  reason=$public_is
  [[ "$(recall public-told)" != "$reason" ]] || return 0
  [[ "$(recall public-wrong)" == "$reason" ]] || { note public-wrong "$reason"; return 0; }
  note public-told "$reason"
  say "https://$name from the internet: $reason, the developer is mailed"
  mail_alert "[twes-in $(hostname)] $first" "$why"
}
