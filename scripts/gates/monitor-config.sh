#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What the monitor promises (docs/START.md § 15), read from infra/monitor/:
#   ports      only the edge publishes, on 80, 443 and 443/udp: Docker's published ports pass by the host's firewall;
#              each on 0.0.0.0, since a port with no address answers on IPv6, where every visitor has one address
#   required   every value the compose file reads has no default, so a monitor missing one stops before starting
#              anything, but the few listed in DEFAULTED with why each may be left out
#   mounted    the secrets (SECRETS) are compose secrets: no value of one is written in the configuration, where
#              `docker inspect` and `docker compose config` show it, each is mounted by a service that reads it, and that
#              service carries the label twes.secrets-digest, without which a changed one never reaches it
#   sign-up    GlitchTip lets nobody sign up or open an organisation
#   logs       every service rotates its output, 10 MB × 5
#   public     the status page is public, so every line of gatus.yaml hides its address, host, port, conditions and
#              errors, and alerts by mail and Telegram
#   first      a backup's heartbeat, once a day or once a week, is told by both channels at the first that fails or never
#              comes, and again at the first good one: three in a row, right for a reading a minute, is three weeks there
#   secrets    every token and Authorization header in gatus.yaml is a ${…} the compose file fills in: the repository is
#              public, so a value written out is published
#   names      a name is plain letters, digits and spaces (Gatus takes no heartbeat for an accented one), and the backups'
#              heartbeats are exactly the ones infra/postgres/backup/twes-backup sends
#   HSTS       infra/monitor/Caddyfile sends max-age=31536000 to each of its two hosts, no includeSubDomains, no preload
# gatus.yaml is read line by line, in the shape it is written: a line per endpoint (`  - name:`), each pointing at the
# `&alerts` (or `&heartbeats`) and `&hidden` anchors the first one sets. No YAML parser is on the licence job.
# Usage: monitor-config.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
problems=()
problem() { problems+=("$1"); }
finish() {
  if ((${#problems[@]})); then
    printf 'monitor-config: FAIL — %d problem(s) with the monitor (docs/START.md § 15):\n' "${#problems[@]}"
    printf '  %s\n' "${problems[@]}"
    exit 1
  fi
  printf 'monitor-config: OK — only the edge publishes, %d values required, sign-up closed, %d lines hidden and alerting\n' "${#REQUIRED[@]}" "$lines"
  exit 0
}

REQUIRED=(TWES_HOST STATUS_HOST ERRORS_HOST EDGE_TLS MONITOR_TOKEN MONITOR_HEARTBEAT_TOKEN ALERT_SMTP_HOST ALERT_SMTP_PORT
  ALERT_SMTP_USERNAME ALERT_SMTP_PASSWORD ALERT_FROM ALERT_TO TELEGRAM_TOKEN TELEGRAM_CHAT_ID GLITCHTIP_SECRET_KEY
  GLITCHTIP_DB_PASSWORD)
# Those of them that are secrets: monitor-up.sh refuses an empty one, since compose mounts an empty file for it.
SECRETS=(MONITOR_TOKEN MONITOR_HEARTBEAT_TOKEN ALERT_SMTP_PASSWORD TELEGRAM_TOKEN GLITCHTIP_SECRET_KEY GLITCHTIP_DB_PASSWORD)
is_secret() { [[ " ${SECRETS[*]} " == *" $1 "* ]]; }
# The values a monitor may start without, each with why.
declare -A DEFAULTED=(
  [ALERT_SMTP_STARTTLS]="the relay is spoken to over TLS unless the values file says false: left out, it is the safe answer"
  [TWES_MOUNTS_DIGEST]="worked out by monitor-up.sh, never typed: docker compose reads the file once before it exists"
  [TWES_SECRETS_DIGEST]="worked out by monitor-up.sh, as TWES_MOUNTS_DIGEST"
)
lines=0
monitor=$root/infra/monitor
for f in "$monitor/compose.yaml" "$monitor/gatus.yaml" "$monitor/Caddyfile" "$root/infra/postgres/backup/twes-backup"; do
  [[ -f "$f" ]] || problem "found no ${f#"$root"/}"
done
((${#problems[@]})) && finish

env_file=$(mktemp); trap 'rm -f "$env_file"' EXIT
compose() {
  # A secret's value is unlike any other, so finding it anywhere is the finding.
  local name; for name in "$@"; do if is_secret "$name"; then printf '%s=GateValue%s\n' "$name" "${name//_/}"; else printf '%s=gate\n' "$name"; fi; done > "$env_file"
  (cd "$root" && env -i PATH="$PATH" HOME="$HOME" docker compose --env-file "$env_file" -f infra/monitor/compose.yaml config --format json 2>&1)
}
config=$(compose "${REQUIRED[@]}") || { problem "docker compose config failed: $config"; finish; }
for name in "${REQUIRED[@]}"; do
  is_secret "$name" && continue
  without=()
  for other in "${REQUIRED[@]}"; do [[ "$other" == "$name" ]] || without+=("$other"); done
  out=$(compose "${without[@]}")
  if [[ $? -eq 0 || "$out" != *"$name"* ]]; then problem "$name is not required: a monitor without it would start on a default"; fi
done

for name in "${SECRETS[@]}"; do
  [[ "$config" != *"GateValue${name//_/}"* ]] || problem "the value of $name is written in the configuration: hand it as a compose secret"
  [[ "$(jq -r --arg n "$name" '[(.secrets // {})[] | select(.environment == $n)] | length' <<<"$config")" == 1 ]] \
    || problem "$name is no compose secret (secrets: … environment: $name)"
  [[ "$(jq -r --arg n "$name" '[(.secrets // {}) | to_entries[] | select(.value.environment == $n) | .key] as $keys
    | [.services[] | (.secrets // [])[] | .source | select(. as $s | $keys | index($s))] | length' <<<"$config")" != 0 ]] \
    || problem "no service mounts $name"
done
while IFS= read -r name; do
  is_secret "$name" || problem "the compose secret $name is not in SECRETS: monitor-config.sh would not hold it"
done < <(jq -r '(.secrets // {})[] | .environment // "(none)"' <<<"$config")
# Who reads a mounted secret: twes-secrets as the entrypoint, gatus-config.sh, or a <NAME>_FILE pointing at it.
found=$(jq -r '.services | to_entries[] | .key as $s | .value as $v
  | select(($v.secrets // []) | length > 0)
  | (select(($v.labels // {}) | has("twes.secrets-digest") | not)
     | "\($s) mounts a secret without the label twes.secrets-digest: a changed one would never reach it"),
    (($v.entrypoint // []) | join(" ") | test("^sh /(twes-secrets|gatus-config\\.sh)")) as $reads
    | select($reads | not)
    | ([($v.environment // {}) | to_entries[] | select(.key | endswith("_FILE")) | .value]) as $files
    | $v.secrets[] | .target as $t | select($files | map(split("/") | last) | index($t | split("/") | last) | not)
    | "\($s) mounts \($t) and nothing reads it"' <<<"$config") \
  || problem "the secrets of the services could not be read: jq stopped before its end (exit $?)"
while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done <<<"$found"

# Read from the file itself: a value given a default is one compose never asks for, so no list of names would show it.
declare -A read_from=()
while read -r name asked; do
  read_from[$name]=1
  [[ "$asked" == ':?' || -n "${DEFAULTED[$name]:-}" ]] \
    || problem "$name has no \${$name:?…} in infra/monitor/compose.yaml: a monitor without it would start on a default (write :? with what to set, or say why in DEFAULTED)"
done < <(perl -ne 'next if /^\s*#/; s/\$\$//g; print "$1 ", ($2 // "") || "-", "\n" while /\$\{?([A-Za-z_]\w*)(:?[-?+])?/g' "$monitor/compose.yaml" | sort -u)
for name in "${!DEFAULTED[@]}"; do
  [[ -n "${read_from[$name]:-}" ]] || problem "$name is in DEFAULTED and infra/monitor/compose.yaml reads it no more: take it out"
done

while IFS= read -r line; do [[ -n "$line" ]] && problem "$line"; done < <(jq -r '.services | to_entries[]
  | (select(.key != "edge" and ((.value.ports // []) | length) > 0)
     | "\(.key) publishes \([.value.ports[] | "\(.published // "?"):\(.target)"] | join(", ")): only the edge may"),
    (select(.value.logging.driver != "json-file" or .value.logging.options["max-size"] != "10m"
       or .value.logging.options["max-file"] != "5")
     | "\(.key) does not rotate its output at 10m × 5 (logging: *logging)")' <<<"$config")
edge_ports=$(jq -r '[.services.edge.ports // [] | .[] | "\(.host_ip // "every address"):\(.published):\(.target)/\(.protocol // "tcp")"] | sort | join(" ")' <<<"$config")
[[ "$edge_ports" == "0.0.0.0:443:443/tcp 0.0.0.0:443:443/udp 0.0.0.0:80:80/tcp" ]] || problem "the edge publishes [$edge_ports], wanted 80, 443 and 443/udp, each on 0.0.0.0"
for key in ENABLE_USER_REGISTRATION ENABLE_ORGANIZATION_CREATION; do
  got=$(jq -r --arg k "$key" '.services.glitchtip.environment[$k] // "(unset)"' <<<"$config")
  [[ "$got" == false ]] || problem "glitchtip $key is $got: a stranger could make an account on the error tracker"
done
# GlitchTip ignores a name it retired, with a warning, and applies its default: the retention falls to 90 days and its
# next maintenance run keeps that. The names are glitchtip/startup.py's RETIRED_ENV_VARS in the pinned release.
RETIRED=(GLITCHTIP_RUST_INGEST USE_ASYNC_SERVER GLITCHTIP_EMBED_WORKER IS_WORKER SERVER_ROLE GLITCHTIP_MAX_EVENT_LIFE_DAYS
  GLITCHTIP_MAX_TRANSACTION_EVENT_LIFE_DAYS GLITCHTIP_MAX_UPTIME_CHECK_LIFE_DAYS GLITCHTIP_MAX_FILE_LIFE_DAYS
  GLITCHTIP_LOGS_COLD_DAYS GLITCHTIP_EVENTS_HOT_DAYS GLITCHTIP_LOGS_HOT_DAYS ENABLE_OPEN_USER_REGISTRATION DATABASE_CONN_MAX_AGE)
for key in "${RETIRED[@]}"; do
  jq -e --arg k "$key" '.services.glitchtip.environment // {} | has($k)' <<<"$config" >/dev/null \
    && problem "glitchtip $key is a name GlitchTip no longer reads: it is ignored and its default applies (docs/UPDATE.md, GlitchTip)"
done
retention=$(jq -r '.services.glitchtip.environment.GLITCHTIP_RETENTION_DAYS // "(unset)"' <<<"$config")
[[ "$retention" =~ ^[0-9]+$ ]] || problem "glitchtip GLITCHTIP_RETENTION_DAYS is $retention: error reports would be kept GlitchTip's default 90 days"

# One record per endpoint: section, name, whether it points at the hidden set, the set it alerts by.
records=$(awk '
  /^[a-z-]+:/ { section = $1; sub(/:$/, "", section) }
  /^  - name: / { if (name != "") print kind "\t" name "\t" hides "\t" alerts; kind = section; name = substr($0, 11); hides = 0; alerts = "-"; next }
  /^    ui: [*&]hidden$/ { hides = 1 }
  /^    alerts: [*&](alerts|heartbeats)$/ { alerts = substr($2, 2) }
  END { if (name != "") print kind "\t" name "\t" hides "\t" alerts }
' "$monitor/gatus.yaml")
hidden=$(awk '/^    ui: &hidden$/ { on = 1; next } on && /^      hide-[a-z]+: true$/ { sub(/^ +/, ""); sub(/: true$/, ""); print; next } on { exit }' "$monitor/gatus.yaml" | sort | tr '\n' ' ')
for flag in hide-conditions hide-errors hide-hostname hide-port hide-url; do
  [[ " $hidden" == *" $flag "* ]] || problem "gatus.yaml's &hidden set lacks $flag: true, so every line shows that detail on the public page"
done
# The heartbeats' own set, a line per channel: what it is, and whether each threshold is one.
told=$(awk '/^    alerts: &heartbeats$/ { on = 1; next }
  on && /^      - type: / { type = $3; print type; next }
  on && /^        (failure|success)-threshold: / { sub(/^ +/, ""); print type " " $0; next }
  on { exit }' "$monitor/gatus.yaml")
for channel in email telegram; do
  grep -qxF -e "$channel" <<<"$told" || { problem "gatus.yaml's &heartbeats set does not tell by $channel"; continue; }
  for threshold in failure-threshold success-threshold; do
    grep -qxF -e "$channel $threshold: 1" <<<"$told" \
      || problem "gatus.yaml's &heartbeats set lacks $threshold: 1 for $channel: a heartbeat a day or a week apart is told at the first"
  done
done
expected=()
while IFS=$'\t' read -r section name hides alerts; do
  [[ -z "$section" ]] && continue
  lines=$((lines + 1))
  [[ "$name" =~ ^[A-Za-z0-9\ ]+$ ]] || problem "gatus.yaml line \"$name\" is not plain letters, digits and spaces: Gatus takes no heartbeat for an accented name"
  [[ "$section" == endpoints && "$hides" != 1 ]] && problem "gatus.yaml line $name does not hide its details (ui: *hidden) on the public page"
  case "$section:$alerts" in
    *:-) problem "gatus.yaml line $name alerts nobody (alerts: *alerts, or *heartbeats for a backup's)" ;;
    external-endpoints:alerts) problem "gatus.yaml line $name waits for three failures in a row, three days or three weeks for a backup's heartbeat (alerts: *heartbeats)" ;;
  esac
  [[ "$section" == external-endpoints ]] && expected+=("$name")
done <<<"$records"
((lines > 0)) || problem "gatus.yaml has no line at all: read in the shape it is written, one '  - name:' per line"
# The first word of every call to heartbeat or beat, a step's trap or the script itself: a name, in quotes or not, `-` for
# a step with no line to tell, or heartbeat handing on its own. Any other is refused, as one the gate cannot read goes by
# unseen, and its heartbeat to a line the monitor may not have.
names=()
while IFS= read -r word; do
  case "$word" in \"*\" | \'*\') word=${word:1:-1} ;; esac
  if [[ "$word" =~ ^[A-Za-z0-9_]+$ ]]; then names+=("$word")
  elif [[ "$word" != - && "$word" != "\$endpoint" ]]; then problem "twes-backup sends a heartbeat named $word, which is no name written out: the gate cannot hold it to gatus.yaml's"; fi
done < <(grep -vE '^[[:space:]]*#' "$root/infra/postgres/backup/twes-backup" | grep -oE '(^|[^A-Za-z_])(heartbeat|beat)[[:space:]]+[^[:space:]]+' | awk '{print $NF}')
sent=$(printf '%s\n' "${names[@]}" | sort -u | tr '\n' ' ')
taken=$(printf '%s\n' "${expected[@]}" | sort -u | tr '\n' ' ')
[[ "$sent" == "$taken" ]] || problem "the backups send heartbeats [${sent% }] and gatus.yaml takes [${taken% }]: each must be the other"

while IFS= read -r line; do
  problem "gatus.yaml has a secret written out, where a \${…} from the values file belongs: ${line#"${line%%[![:space:]]*}"}"
done < <(grep -E '^[[:space:]]*(token:|Authorization:)' "$monitor/gatus.yaml" | grep -vE ':[[:space:]]*"(Bearer )?\$\{[A-Z_]+\}"[[:space:]]*$')

caddy=$monitor/Caddyfile
hsts=$(grep -cE '^[[:space:]]*header Strict-Transport-Security' "$caddy")
exact=$(grep -cE '^[[:space:]]*header Strict-Transport-Security "max-age=31536000"$' "$caddy")
[[ "$hsts" == 2 && "$exact" == 2 ]] || problem "infra/monitor/Caddyfile must send exactly Strict-Transport-Security \"max-age=31536000\" for each of its two hosts (no includeSubDomains, no preload)"
finish
