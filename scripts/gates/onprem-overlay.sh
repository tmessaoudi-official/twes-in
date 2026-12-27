#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What a shop's installation promises (docs/START.md § 16), read from its files merged as scripts/deploy/deploy.sh
# merges them for TWES_INSTALL=onprem: compose.yaml, compose.prod.yaml, compose.backup.yaml, compose.backup-local.yaml
# and compose.onprem.yaml, and with compose.backup-offsite.yaml (a bucket) or compose.backup-drive.yaml (the shop's
# Google Drive) once the off-site copy is on.
#   ports      only the edge publishes, on 80 and 443: the shop's network reaches nothing else, the database least of all
#   addresses  passkeys are bound to localhost, the one name the shop's computer has; mailed links, the phone's pairing
#              and the realtime origins name the network address LAN_HOST, which may change between two starts
#   reached    the Tailscale name (TAILNET_HOST) and the public one (PUBLIC_HOST), empty while off, reach every value naming
#              where the app is answered once given: links and pairing carry the Tailscale name, the passkey, realtime
#              origins and the edge every name; the API answers only localhost, IPv4 addresses and those names
#   door       Tailscale's visitors come through one more port of the edge, on 127.0.0.1 alone and only once its name is
#              given (compose.onprem-tailnet.yaml): the one site that believes the client address it is told
#   database   api and the workers connect as the application's role; the owner's password reaches postgres and migrate only
#   public     the internet comes in through an edge of its own (compose.onprem-public.yaml, infra/onprem/public.Caddyfile),
#              there only once PUBLIC_HOST is given, answering that name alone, marking what it passes on
#   required   LAN_HOST and MAILER_SENDER have no default; each secret (the two database passwords, the mail account, the
#              deep health's token, both backup passphrases) is a compose secret every service that needs it mounts,
#              which compose refuses to start without and scripts/deploy/deploy.sh refuses empty; the off-site copy, once
#              on, requires every bucket value, its secret key mounted the same way
#   monitor    optional: SENTRY_DSN and MONITOR_URL may be left empty, and the installation still starts
#   mailpit    behind a profile, so it never starts
#   pdf        Gotenberg runs no JavaScript, opens no URL but its own files, and sits on an internal network only the api
#              and the workers join (scripts/gates/lib/pdf-renderer.sh)
#   edge       infra/onprem/Caddyfile answers on https://localhost and the network address, from its own authority, its
#              certificates outliving a night asleep and made again at every start, as development's phone door's are
# Usage: onprem-overlay.sh [--root DIR]
set -uo pipefail
# shellcheck source=scripts/gates/lib/pdf-renderer.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib/pdf-renderer.sh"
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
problems=()
problem() { problems+=("$1"); }
finish() {
  if ((${#problems[@]})); then
    printf 'onprem-overlay: FAIL — %d problem(s) with a shop'"'"'s installation (docs/START.md § 16):\n' "${#problems[@]}"
    printf '  %s\n' "${problems[@]}"
    exit 1
  fi
  printf 'onprem-overlay: OK — only the edge publishes, and the public one once named, passkeys on localhost, links on the network address, %d settings and %d secrets required, the monitor optional\n' "${#REQUIRED[@]}" "${#SECRETS[@]}"
  exit 0
}

REQUIRED=(LAN_HOST MAILER_SENDER)
# Each secret, by its variable, and the services that must mount it.
SECRETS=("APP_SECRET:api worker demo-worker import-worker migrate" "APP_MFA_KEY:api worker demo-worker import-worker migrate"
  "REALTIME_TOKEN_KEY:api worker demo-worker import-worker migrate centrifugo" "REALTIME_API_KEY:api worker demo-worker import-worker migrate centrifugo"
  "POSTGRES_PASSWORD:postgres migrate" "POSTGRES_APP_PASSWORD:api worker demo-worker import-worker migrate"
  "MAILER_DSN:api worker demo-worker import-worker migrate" "MONITOR_TOKEN:api worker demo-worker import-worker migrate"
  "MONITOR_HEARTBEAT_TOKEN:backup" "BACKUP_DATABASE_PASSPHRASE:postgres backup" "BACKUP_FILES_PASSPHRASE:backup")
OFFSITE_REQUIRED=(BACKUP_S3_ENDPOINT BACKUP_S3_BUCKET BACKUP_S3_REGION BACKUP_S3_KEY)
DRIVE_REQUIRED=(BACKUP_DRIVE_FOLDER BACKUP_DRIVE_CLIENT_ID)
LAN=192.0.2.10
# Every value the files need, made up, given as deploy.sh gives them: in an --env-file, with nothing of the developer's
# own environment. The monitor's are left out on purpose: a shop may have none.
values=(LAN_HOST=$LAN POSTGRES_PASSWORD=gate-postgres POSTGRES_APP_PASSWORD=gate-app
  MAILER_DSN=smtp://shop%40gmail.invalid:app@smtp.gmail.invalid:587 MAILER_SENDER=shop@gmail.invalid APP_SECRET=s APP_MFA_KEY=k
  REALTIME_TOKEN_KEY=t REALTIME_API_KEY=a BACKUP_DATABASE_PASSPHRASE=d BACKUP_FILES_PASSPHRASE=f MONITOR_TOKEN=gate-monitor
  MONITOR_HEARTBEAT_TOKEN=gate-heartbeat)
bucket=(BACKUP_S3_ENDPOINT=e BACKUP_S3_BUCKET=b BACKUP_S3_REGION=r BACKUP_S3_KEY=k BACKUP_S3_SECRET=s)
gdrive=(BACKUP_DRIVE_CLIENT_ID=i BACKUP_DRIVE_CLIENT_SECRET=c BACKUP_DRIVE_TOKEN=t BACKUP_DRIVE_FOLDER=f)
shop=(compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-local.yaml compose.onprem.yaml)
tailnet=("${shop[@]}" compose.onprem-tailnet.yaml)
public=("${shop[@]}" compose.onprem-public.yaml)
both=("${tailnet[@]}" compose.onprem-public.yaml)
offsite=(compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-local.yaml compose.backup-offsite.yaml compose.onprem.yaml)
drive=(compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-local.yaml compose.backup-drive.yaml compose.onprem.yaml)
for f in "${offsite[@]}" compose.backup-drive.yaml compose.onprem-tailnet.yaml compose.onprem-public.yaml infra/onprem/Caddyfile infra/onprem/public.Caddyfile infra/onprem/values.defaults scripts/deploy/new-instance.sh; do
  [[ -f "$root/$f" ]] || problem "found no $f"
done
((${#problems[@]})) && finish
# What deploy.sh fills in on an update (infra/onprem/values.defaults) is in every shop's values once it has updated.
defaulted=()
while IFS= read -r line || [[ -n "$line" ]]; do
  [[ -z "$line" || "$line" == \#* ]] && continue
  if [[ ! "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]]; then problem "infra/onprem/values.defaults: '$line' is not NAME=value"; continue; fi
  defaulted+=("${BASH_REMATCH[1]}")
  [[ "${BASH_REMATCH[2]}" == generate:* ]] && values+=("${BASH_REMATCH[1]}=gate-generated") || values+=("$line")
done < "$root/infra/onprem/values.defaults"
installer_dir=$(mktemp -d)
env_file=$(mktemp); trap 'rm -f "$env_file"; rm -rf "$installer_dir"' EXIT
compose() { # layers (a name of an array), then the values
  local -n layers=$1; shift
  local args=() layer
  for layer in "${layers[@]}"; do args+=(-f "$layer"); done
  printf '%s\n' "$@" > "$env_file"
  (cd "$root" && env -i PATH="$PATH" HOME="$HOME" docker compose --env-file "$env_file" "${args[@]}" config --format json 2>&1)
}
# Each secret named is the source of a compose secret, and every service listed with it mounts it.
mounted() { # configuration, then entries VARIABLE:service...
  local config=$1 entry name secret service; shift
  for entry in "$@"; do
    name=${entry%%:*}
    secret=$(jq -r --arg v "$name" '[(.secrets // {}) | to_entries[] | select(.value.environment == $v) | .key] | first // ""' <<<"$config")
    if [[ -z "$secret" ]]; then problem "$name is no compose secret: a shop without it would start on a default"; continue; fi
    for service in ${entry#*:}; do
      jq -e --arg s "$service" --arg k "$secret" '[.services[$s].secrets // [] | .[] | .source] | index($k)' <<<"$config" >/dev/null \
        || problem "$service does not mount $name (the secret $secret)"
    done
  done
}
without() { # name, then values: the values without that name
  local name=$1 value; shift
  for value in "$@"; do [[ "$value" == "$name="* ]] || printf '%s\n' "$value"; done
}

config=$(compose shop "${values[@]}") || { problem "docker compose config failed: $config"; finish; }

for name in "${REQUIRED[@]}"; do
  mapfile -t rest < <(without "$name" "${values[@]}")
  out=$(compose shop "${rest[@]}")
  if [[ $? -eq 0 || "$out" != *"$name"* ]]; then problem "$name is not required: a shop without it would start on a default"; fi
done
mounted "$config" "${SECRETS[@]}"
# The configuration above resolved without the monitor's values; none may then carry one the shop never gave.
for name in SENTRY_DSN MONITOR_URL; do
  [[ "$(jq -r --arg k "$name" '[.services[] | .environment // {} | .[$k] // empty | select(. != "")] | length' <<<"$config")" == 0 ]] \
    || problem "$name has a value no shop gave it"
  grep -qE "\\\$\\{$name:\\?" "$root/compose.onprem.yaml" && problem "compose.onprem.yaml requires $name: the monitor is optional on premises"
done

offsite_config=$(compose offsite "${values[@]}" "${bucket[@]}") || problem "docker compose config failed with the off-site copy on: $offsite_config"
for name in "${OFFSITE_REQUIRED[@]}"; do
  mapfile -t rest < <(without "$name" "${values[@]}" "${bucket[@]}")
  out=$(compose offsite "${rest[@]}")
  if [[ $? -eq 0 || "$out" != *"$name"* ]]; then problem "$name is not required once the off-site copy is on: it would copy nowhere"; fi
done
mounted "$offsite_config" "BACKUP_S3_SECRET:backup"

drive_config=$(compose drive "${values[@]}" "${gdrive[@]}") || problem "docker compose config failed with the off-site copy on the shop's Drive: $drive_config"
for name in "${DRIVE_REQUIRED[@]}"; do
  mapfile -t rest < <(without "$name" "${values[@]}" "${gdrive[@]}")
  out=$(compose drive "${rest[@]}")
  if [[ $? -eq 0 || "$out" != *"$name"* ]]; then problem "$name is not required once the off-site copy goes to the shop's Drive: it would copy nowhere"; fi
done
mounted "$drive_config" "BACKUP_DRIVE_CLIENT_SECRET:backup" "BACKUP_DRIVE_TOKEN:backup"

while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done < <(jq -r '.services | to_entries[]
  | select(.key != "edge" and ((.value.ports // []) | length) > 0)
  | "\(.key) publishes \([.value.ports[] | "\(.published // "?"):\(.target)"] | join(", ")): only the edge may"' <<<"$config")
# A port published with no address, or on ::, is on every IPv6 address of the computer too, which is the internet's: no
# router's forward stands before it.
on_ipv4_alone() { # merged configuration, label
  local line
  while IFS= read -r line; do
    [[ -n "$line" ]] && problem "with $2 given, $line: on an IPv6 address the internet reaches it, whatever the router forwards (write the IPv4 address before the port)"
  done < <(jq -r '.services | to_entries[] | .key as $s | .value.ports // [] | .[]
    | select((.host_ip // "") | test("^([0-9]{1,3}\\.){3}[0-9]{1,3}$") | not) | "\($s) publishes \(.published) on \(.host_ip // "every address")"' <<<"$1")
}
edge_ports=$(jq -r '[.services.edge.ports // [] | .[] | "\(.published):\(.target)/\(.protocol // "tcp")"] | sort | join(" ")' <<<"$config")
[[ "$edge_ports" == "443:443/tcp 80:80/tcp" ]] || problem "the edge publishes [$edge_ports], wanted 80 and 443"
on_ipv4_alone "$config" "nothing outside"

for service in api worker demo-worker import-worker migrate; do
  for pair in "DEFAULT_URI=https://$LAN" "APP_WEBAUTHN_RP_ID=localhost" "APP_WEBAUTHN_ORIGINS=https://localhost" \
    "PAIRING_ORIGIN=https://$LAN" "PAIRING_TAILNET_ORIGIN=" "MAILER_SENDER=shop@gmail.invalid" "APP_ENV=prod"; do
    key=${pair%%=*} want=${pair#*=}
    got=$(jq -r --arg s "$service" --arg k "$key" '.services[$s].environment[$k] // "(unset)"' <<<"$config")
    [[ "$got" == "$want" ]] || problem "$service $key is $got, wanted $want"
  done
done
for service in api worker demo-worker import-worker; do
  got=$(jq -r --arg s "$service" '.services[$s].environment.DATABASE_URL_TEMPLATE // ""' <<<"$config")
  [[ "$got" == "postgresql://twes_app:{postgres_app_password}@"* ]] || problem "$service DATABASE_URL_TEMPLATE is not the application's role with its password's placeholder: $got"
done
got=$(jq -r '.services.migrate.environment.DATABASE_MIGRATION_URL_TEMPLATE // ""' <<<"$config")
[[ "$got" == "postgresql://twes:{postgres_password}@"* ]] || problem "migrate DATABASE_MIGRATION_URL_TEMPLATE is not the owner with its password's placeholder: $got"
while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done < <(jq -r '.services | to_entries[]
  | select(.key != "postgres" and .key != "migrate")
  | select([.value.environment // {} | .[] | tostring | contains("gate-postgres")] | any)
  | "\(.key) holds the owner'"'"'s password: only postgres and migrate may"' <<<"$config")
got=$(jq -r '.services.centrifugo.environment.CENTRIFUGO_CLIENT_ALLOWED_ORIGINS // "(unset)"' <<<"$config")
[[ "$got" == "https://localhost https://$LAN" ]] || problem "centrifugo accepts origins [$got], wanted https://localhost https://$LAN"
# Which Host the API answers: localhost, any IPv4 address, since the network address may change between two starts
# while a container still runs on the one before, and the outside names once given; nothing else.
hosts_answered() { # merged configuration, label, then host=yes|no ...
  local config=$1 label=$2 service pattern host want got patterns list pair; shift 2
  for service in api worker demo-worker import-worker migrate; do
    patterns=$(jq -r --arg s "$service" '.services[$s].environment.SYMFONY_TRUSTED_HOSTS // ""' <<<"$config")
    if [[ -z "$patterns" ]]; then problem "$service answers any Host ($label): SYMFONY_TRUSTED_HOSTS is not set"; continue; fi
    # Symfony splits the list on its commas and matches each pattern case-insensitively (Request::setTrustedHosts).
    IFS=, read -ra list <<<"$patterns"
    for pair in "$@"; do
      host=${pair%=*} want=${pair##*=} got=no
      for pattern in "${list[@]}"; do
        [[ "${host,,}" =~ $pattern ]] && got=yes
      done
      [[ "$got" == "$want" ]] || problem "$service $([[ $want == yes ]] && echo refuses || echo answers) the Host $host ($label; SYMFONY_TRUSTED_HOSTS $patterns)"
    done
  done
}
hosts_answered "$config" "nothing outside" localhost=yes "$LAN=yes" 192.0.2.77=yes shop-pc.tail0000.ts.net=no elsewhere.example=no
for service in api worker demo-worker import-worker migrate edge; do
  for key in TAILNET_HOST PUBLIC_HOST; do
    [[ "$service $key" == "edge PUBLIC_HOST" ]] && continue
    got=$(jq -r --arg s "$service" --arg k "$key" '.services[$s].environment[$k] // "(unset)"' <<<"$config")
    [[ "$got" == "" ]] || problem "$service $key is $got with none given, wanted it empty: off"
  done
done
# reached: the Tailscale name, once the shop's computer has joined its tailnet, and the public name, built and switched
# off, reach every value naming where the app is answered; links carry the Tailscale name when it is on, else the network
# address, the phone's pairing offers both, and passkeys work on each name, localhost first. A browser names the default
# port in no origin, so the public name is listed with and without the one the router forwards.
TAILNET=shop-pc.tail0000.ts.net PUBLIC=shop.example.org
reached=$(compose both "${values[@]}" TAILNET_HOST=$TAILNET PUBLIC_HOST=$PUBLIC PUBLIC_HTTPS_PORT=8443) \
  || { problem "docker compose config failed with the Tailscale and public names given: $reached"; reached='{}'; }
for service in api worker demo-worker import-worker migrate; do
  for pair in "DEFAULT_URI=https://$TAILNET" "PAIRING_ORIGIN=https://$LAN" "PAIRING_TAILNET_ORIGIN=https://$TAILNET" "APP_WEBAUTHN_RP_ID=localhost" \
    "APP_WEBAUTHN_ORIGINS=https://localhost,https://$TAILNET,https://$PUBLIC,https://$PUBLIC:8443" \
    "TAILNET_HOST=$TAILNET" "PUBLIC_HOST=$PUBLIC"; do
    key=${pair%%=*} want=${pair#*=}
    got=$(jq -r --arg s "$service" --arg k "$key" '.services[$s].environment[$k] // "(unset)"' <<<"$reached")
    [[ "$got" == "$want" ]] || problem "$service $key is $got with the Tailscale and public names given, wanted $want"
  done
done
on_ipv4_alone "$reached" "the Tailscale and public names"
got=$(jq -r '.services.edge.environment.TAILNET_HOST // "(unset)"' <<<"$reached")
[[ "$got" == "$TAILNET" ]] || problem "the edge's TAILNET_HOST is $got, wanted $TAILNET: it cannot answer on that name"
got=$(jq -r '.services["public-edge"].environment.PUBLIC_HOST // "(unset)"' <<<"$reached")
[[ "$got" == "$PUBLIC" ]] || problem "the public edge's PUBLIC_HOST is $got, wanted $PUBLIC: it cannot answer on that name"
got=$(jq -r '.services.centrifugo.environment.CENTRIFUGO_CLIENT_ALLOWED_ORIGINS // "(unset)"' <<<"$reached")
want="https://localhost https://$LAN https://$TAILNET https://$PUBLIC https://$PUBLIC:8443"
[[ "$got" == "$want" ]] || problem "centrifugo accepts origins [$got] with the Tailscale and public names given, wanted $want"
hosts_answered "$reached" "the Tailscale and public names given" localhost=yes "$LAN=yes" 192.0.2.77=yes "$TAILNET=yes" \
  "$PUBLIC=yes" "${TAILNET^^}=yes" elsewhere.example=no "$TAILNET.elsewhere.example=no" "x$PUBLIC=no"
# door: Tailscale, on this computer, passes the shop's visitors to one more port of the edge, which nothing else may reach:
# the site behind it takes the client's address from who asks, and a phone of the shop's network could then sign in as
# another. It is published on 127.0.0.1 alone, only with the name, 80 and 443 then on their own two addresses, and no other site of the edge believes that header.
got=$(jq -r '[.services.edge.ports // [] | .[] | "\(.host_ip // "")|\(.published):\(.target)"] | sort | join(" ")' <<<"$reached")
[[ "$got" == "127.0.0.1|443:443 127.0.0.1|80:80 127.0.0.1|8446:8446 192.0.2.10|443:443 192.0.2.10|80:80" ]] \
  || problem "Tailscale's door: the edge publishes [$got] once its name is given, wanted 80 and 443 on 127.0.0.1 and LAN_HOST, never on every address, where Tailscale holds 443 too, and 8446 on 127.0.0.1 alone"
door=$(sed -n '/^http:\/\/{$TAILNET_HOST}:8446 {$/,/^}$/p' "$root/infra/onprem/Caddyfile")
if [[ -z "$door" ]]; then problem "infra/onprem/Caddyfile does not answer on port 8446 for the Tailscale name alone (http://{\$TAILNET_HOST}:8446)"
elif ! grep -qE '^[[:space:]]*trusted_proxies private_ranges$' <<<"$door"; then
  problem "infra/onprem/Caddyfile: Tailscale's door has no trusted_proxies private_ranges, so every device's address reads as this computer's"
fi
[[ "$(grep -cE '^[^#]*trusted_proxies' "$root/infra/onprem/Caddyfile")" -le "$(grep -cE '^[^#]*trusted_proxies' <<<"$door")" ]] \
  || problem "infra/onprem/Caddyfile: a site besides Tailscale's door has trusted_proxies: a phone of the shop's network could claim another's address"
# public: the internet comes in through an edge of its own, there only while its name is given, on one port of the network's
# address the router forwards to, and answers that name alone, with a certificate a browser trusts. What it passes on is
# marked, so nginx holds one visitor back (infra/web/nginx.conf), and the shop's own doors never carry the mark.
jq -e '.services | has("public-edge") | not' <<<"$config" >/dev/null || problem "the public edge starts in a shop that gave no public name"
opened=$(compose public "${values[@]}" PUBLIC_HOST=$PUBLIC) || { problem "docker compose config failed with the public name given: $opened"; opened='{}'; }
for pair in "alone:$opened" "with Tailscale's:$reached"; do
  got=$(jq -r '[.services["public-edge"].ports // [] | .[] | "\(.host_ip // "")|\(.published):\(.target)"] | sort | join(" ")' <<<"${pair#*:}")
  [[ "$got" == "127.0.0.1|8447:443 192.0.2.10|8447:443" ]] \
    || problem "the public edge publishes [$got], its name given ${pair%%:*}: wanted 443 alone, as 8447, on 127.0.0.1 and LAN_HOST, never on every address"
done
got=$(jq -r '[.services.edge.ports // [] | .[] | "\(.published):\(.target)"] | sort | join(" ")' <<<"$opened")
[[ "$got" == "443:443 80:80" ]] || problem "the shop's own edge publishes [$got] once the public name is given, wanted 80 and 443 as before"
got=$(jq -r '.services["public-edge"].environment.PUBLIC_CERTIFICATE // "(unset)"' <<<"$opened")
[[ "$got" == authority ]] || problem "the public edge's PUBLIC_CERTIFICATE is $got with none given, wanted authority: a browser trusts no other"
while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done < <(jq -r '.services["public-edge"].volumes // [] | .[]
  | select(.type == "volume" and (.source | startswith("public-edge-") | not)) | "the public edge mounts the volume \(.source): the shop'"'"'s authority stays out of its reach"' <<<"$opened")
outside="$root/infra/onprem/public.Caddyfile"
sites=$(grep -E '^[^[:space:]#({}].*\{$' "$outside")
[[ "$sites" == 'https://{$PUBLIC_HOST} {' ]] || problem "infra/onprem/public.Caddyfile answers [$sites], wanted https://{\$PUBLIC_HOST} alone"
grep -qE '^[[:space:]]*default_sni' "$outside" && problem "infra/onprem/public.Caddyfile shows a certificate to a visitor naming no address (default_sni): any scan of addresses then finds the shop"
grep -qE '^[^#]*trusted_proxies' "$outside" && problem "infra/onprem/public.Caddyfile believes the address a visitor says it has (trusted_proxies)"
grep -qF 'header Strict-Transport-Security "max-age=31536000"' "$outside" || problem "infra/onprem/public.Caddyfile sends no HSTS for its host alone (header Strict-Transport-Security \"max-age=31536000\")"
grep -qE '^[[:space:]]*read_header 10s$' "$outside" || problem "infra/onprem/public.Caddyfile gives a visitor all the time it wants to send its headers (servers { timeouts { read_header 10s } })"
grep -qE '^[[:space:]]*header_up X-Twes-Outside 1$' "$outside" || problem "infra/onprem/public.Caddyfile does not mark what comes from the internet (header_up X-Twes-Outside 1): nothing holds a visitor back"
grep -qE '^[^#]*X-Twes-Outside' "$root/infra/onprem/Caddyfile" && problem "infra/onprem/Caddyfile marks the shop's own network as the internet (X-Twes-Outside): a busy shop would be held back"
jq -e '.services | has("mailpit") | not' <<<"$config" >/dev/null || problem "mailpit starts in a shop's installation: put it behind a profile"
while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done < <(pdf_renderer_shut_in "$config")
jq -e '.services | has("lan") | not' <<<"$config" >/dev/null || problem "development's phone door starts in a shop's installation: the edge is the door"

caddy="$root/infra/onprem/Caddyfile"
grep -qE '^https://localhost, https://\{\$LAN_HOST\} \{$' "$caddy" || problem "infra/onprem/Caddyfile does not answer on https://localhost and https://{\$LAN_HOST}"
grep -qE '^[[:space:]]*issuer internal \{$' "$caddy" || problem "infra/onprem/Caddyfile does not take its certificates from its own authority (tls { issuer internal { … } })"
# Caddy's own lifetimes, twelve hours a leaf and seven days the intermediate, end while a computer sleeps, and it wakes
# on a browser's warning until Caddy next checks them. A leaf is renewed with a third of its life left. The same holds
# for every Caddy with an authority of its own: the shop's edge, and development's phone door on a laptop.
lifetimes() { # Caddyfile, as named in a problem
  local file=$1 name=$2 leaf intermediate
  leaf=$(sed -n 's/^[[:space:]]*lifetime \([0-9][0-9]*\)d$/\1/p' "$file" | head -n 1)
  intermediate=$(sed -n 's/^[[:space:]]*intermediate_lifetime \([0-9][0-9]*\)d$/\1/p' "$file" | head -n 1)
  if [[ -z "$leaf" ]]; then
    problem "$name's leaf certificates last twelve hours, Caddy's default: a computer asleep past their end wakes on a browser's warning (issuer internal { lifetime <N>d }, 7 at least)"
  elif ((leaf < 7)); then
    problem "$name's leaf certificates last $leaf days: 7 at least, so a computer asleep for days still wakes on a valid one"
  fi
  if [[ -z "$intermediate" ]]; then
    problem "$name's intermediate lasts seven days, Caddy's default (pki { ca local { intermediate_lifetime <N>d } }, 90 at least and longer than the leaves)"
  elif ((intermediate < 90 || intermediate <= ${leaf:-0})); then
    problem "$name's intermediate lasts $intermediate days: 90 at least and longer than the leaves it signs"
  fi
}
# Kept certificates keep the lifetimes they were made with: the intermediate and the leaves are made again from the kept
# root at every start, which phones trust, so a changed lifetime holds from the next start on.
remade() { # merged configuration, service
  local start
  start=$(jq -r --arg s "$2" '[.services[$s].entrypoint // [], .services[$s].command // []] | flatten | join(" ")' <<<"$1")
  [[ "$start" == *"rm -f /data/caddy/pki/authorities/local/intermediate.crt /data/caddy/pki/authorities/local/intermediate.key"* \
    && "$start" == *"rm -rf /data/caddy/certificates/local && "* && "$start" == *"exec caddy run --config /etc/caddy/Caddyfile"* ]] \
    || problem "$3 does not make its intermediate and leaves again from the kept root at every start: those an older Caddyfile made keep its lifetimes"
}
lifetimes "$caddy" infra/onprem/Caddyfile
remade "$config" edge "the edge"
if [[ -f "$root/infra/lan/Caddyfile" ]]; then
  lifetimes "$root/infra/lan/Caddyfile" infra/lan/Caddyfile
  development=$(cd "$root" && env -i PATH="$PATH" HOME="$HOME" docker compose -f compose.yaml --profile lan config --no-interpolate --format json 2>&1) \
    || problem "development's compose.yaml cannot be read: $development"
  remade "$development" lan "development's phone door (lan)"
fi
grep -qE '^[[:space:]]*@root path /root.crt$' "$caddy" || problem "infra/onprem/Caddyfile does not hand out its root certificate at /root.crt"

# carried: a shop updates with the values file its install wrote, so every value the files require and every secret
# they mount is one every release's installer wrote, or one values.defaults fills in. Before any release, the
# tree's installer is the one a shop runs. LAN_HOST is the twes script's, read at each start.
# Every release's installer is read, a patch's off master's history too: a shop keeps the values file the release it
# was installed at wrote, whatever it updated to since.
releases=$(git -C "$root" tag --list 'v[0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9].*' --sort=v:refname 2>/dev/null)
needed=$(for f in "${offsite[@]}" compose.onprem-public.yaml; do grep -oE '\$\{[A-Z_][A-Z0-9_]*:\?' "$root/$f"; done | sed 's/^\${//; s/:?$//')
for entry in "${SECRETS[@]}"; do needed+=$'\n'"${entry%%:*}"; done
carried() { # the installer's label: every value it lacks that no default fills is named
  rm -f "$installer_dir/shop.env"
  if ! bash "$installer_dir/new-instance.sh" --onprem "$installer_dir/shop.env" >/dev/null 2>&1; then
    problem "$1 did not run (bash new-instance.sh --onprem <file>), so no shop's values could be read"; return
  fi
  local written name
  written=$(grep -oE '^[A-Z][A-Z0-9_]*=' "$installer_dir/shop.env" | tr -d '=')
  for name in $(sort -u <<<"$needed"); do
    # The public name is there or its layer is not (scripts/deploy/deploy.sh).
    [[ "$name" == LAN_HOST || "$name" == PUBLIC_HOST ]] && continue
    grep -qxF -e "$name" <<<"$written" && continue
    grep -qxF -e "$name" < <(printf '%s\n' "${defaulted[@]}") && continue
    problem "$name is required, but $1 never wrote it and infra/onprem/values.defaults does not fill it: a shop updating would stop on it (add NAME=value or NAME=generate:<length> there)"
  done
}
if [[ -n "$releases" ]]; then
  while IFS= read -r release; do
    if git -C "$root" show "$release:scripts/deploy/new-instance.sh" > "$installer_dir/new-instance.sh" 2>/dev/null; then
      carried "the installer of $release"
    else
      problem "the release $release has no scripts/deploy/new-instance.sh to read a shop's values from"
    fi
  done <<<"$releases"
else
  cp "$root/scripts/deploy/new-instance.sh" "$installer_dir/new-instance.sh"; carried "this tree's installer"
fi
finish
