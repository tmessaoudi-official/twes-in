#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Runs a browser run against the stack, then reads what the servers wrote meanwhile: a page can look right over a request
# that answered a server error, and no scenario asks. Red, naming each one with its count, on
#   web      every 5xx in nginx's access log, which every request of the browser goes through
#   the api  and each worker (every container of the stack holding the application): every record of its own logs at
#            ERROR or above, a browser's own uncaught error, which the page reports, among them, and a PHP or server
#            fault it printed
# The stack read is the one publishing the port the browser is sent to (BASE_URL). A log that cannot be read, or no
# longer holds the start of the run, is refused too, never taken for a clean one. The live stack of `make up` serves the
# pages without nginx and has no access log: that is said, and the api's records alone tell its failures.
# A deliberate error is listed with its reason in server-errors.allowed, beside this file.
# Usage: server-errors.sh [--allowed FILE] (<command>... | --since <seconds since 1970>)
#        exit: the command's own when it is not 0; then 0 clean, 1 server errors, 2 a log that cannot be read
set -uo pipefail
allowed=$(dirname "${BASH_SOURCE[0]}")/server-errors.allowed
[[ "${1:-}" == --allowed && -n "${2:-}" ]] && { allowed=$2; shift 2; }
[[ $# -gt 0 ]] || { echo "usage: $(basename "$0") [--allowed FILE] (<command>... | --since <seconds since 1970>)" >&2; exit 2; }
work=$(mktemp -d) || { echo "server-errors: no temporary folder could be made" >&2; exit 2; }
trap 'rm -rf "$work"' EXIT

ran=0
if [[ "$1" == --since ]]; then
  [[ "${2:-}" =~ ^[0-9]+$ ]] || { echo "server-errors: --since takes the seconds since 1970" >&2; exit 2; }
  since=$2
else
  since=$(date +%s)
  "$@"
  ran=$?
fi
# A run already red keeps its own exit, whatever the logs say; they are read all the same, since they often say why.
unread() { echo "server-errors: $1" >&2; exit "$((ran ? ran : 2))"; }

why=$(grep -nvE '^[[:space:]]*(#|$)|^[^|]+ \| [^|]+ \| .*[^[:space:]]' "$allowed" 2>&1) \
  && unread "$allowed holds a line that is not « service | error | why »: $why"
[[ -f "$allowed" ]] || unread "no list of the deliberate errors at $allowed"

address=${BASE_URL:-http://127.0.0.1:8090}
[[ "$address" =~ ^https?://(127\.0\.0\.1|localhost):([0-9]+) ]] \
  || unread "the logs behind $address are not on this machine: nothing says what its servers answered"
port=${BASH_REMATCH[2]}
project=$(docker ps --filter "publish=$port" --format '{{.Label "com.docker.compose.project"}}') || unread "docker did not say what publishes port $port"
[[ "$project" =~ ^[a-z0-9_-]+$ ]] || unread "no container of a compose project publishes port $port, so no log can be read"
containers=$(docker ps --filter "label=com.docker.compose.project=$project" --format '{{.ID}} {{.Label "com.docker.compose.service"}}') \
  || unread "docker did not list the containers of $project"
web=$(sed -nE 's/^([0-9a-f]+) web$/\1/p' <<< "$containers")
[[ "$web" =~ ^[0-9a-f]+$ ]] || unread "$project has no one web container to read"

# Docker rotates a container's output: one that went on long enough has thrown the run's start away.
printed() { # the container, its service: what it printed since the run began, into the work folder
  local before
  docker logs --since "$since" "$1" > "$work/out" 2>&1 || unread "the output of $2 cannot be read"
  before=$(docker logs --until "$since" "$1" 2>&1 | wc -l) || unread "the output of $2 cannot be read"
  ((before > 0)) || unread "the output of $2 no longer holds the start of the run (or $2 was made again during it), so what it answered first is not known"
}
# A record's or an address's own ids are no part of what went wrong: the same failure of two records is one, twice.
ids='s/[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}/{id}/g; s#/[0-9]+(/|$| )#/{n}\1#g'

found=$work/found; : > "$found"
notes=()
printed "$web" web
if docker exec "$web" sh -c 'command -v nginx' > /dev/null 2>&1; then
  # "<method> <address> <protocol>" <status>: nginx writes a quote inside a request as \x22, so the first pair is it.
  sed -nE 's/^[^"]*"([A-Z]+) ([^ "?]+)[^"]*" (5[0-9][0-9]) .*$/\1 \2 answered \3/p' "$work/out" \
    | sed -E "$ids" | sed 's/^/web | /' >> "$found"
else
  notes+=("the web tier of $project is not nginx and keeps no access log: read from the application's records alone")
fi

began=$(date -u -d "@$since" +%Y-%m-%dT%H:%M:%S) || unread "the time $since cannot be written"
read_from=()
: > "$work/records"
while read -r id service; do
  docker exec "$id" test -f /app/bin/console < /dev/null 2> /dev/null || continue
  read_from+=("$service")
  # A line of the day's files is « [2026-01-31T10:00:00.000000+00:00] channel.LEVEL: what {context} [] ».
  # shellcheck disable=SC2016  # the container's own shell expands it
  docker exec "$id" sh -c 'began=$1; set -- /app/var/log/*-????-??-??.log; [ -f "$1" ] || exit 3
    set -- $(find "$@" -newermt "@$began"); [ $# -gt 0 ] || exit 0
    grep -hE "^\[[^]]+\] [a-z_]+\.(ERROR|CRITICAL|ALERT|EMERGENCY): " "$@"; [ $? -le 1 ]' sh "$since" < /dev/null > "$work/all" 2> "$work/said" \
    || unread "the application's logs in $service cannot be read ($(tr '\n' ' ' < "$work/said")none of /app/var/log/<channel>-<day>.log?)"
  grep -vqE '^\[[0-9T:.-]+\+00:00\] ' "$work/all" && unread "the application's logs in $service are not on UTC, so the run's start cannot be told in them"
  sed "s/^/$service /" "$work/all" >> "$work/records"
  printed "$id" "$service"
  sed -nE -e '/"level":"(error|dpanic|panic|fatal)"/s/^.*"msg":"([^"]*)".*$/server: \1/p' -e 's/^.*(PHP (Fatal|Parse) error: .*)$/\1/p' "$work/out" \
    | sed -E "$ids" | cut -c1-240 | sed "s/^/$service | /" >> "$found"
done <<< "$containers"
[[ " ${read_from[*]-} " == *' api '* && " ${read_from[*]} " == *'worker '* ]] \
  || unread "found no api and worker of $project to read (found: ${read_from[*]-none})"
# Under `make up` they all write into one mounted folder: a record met again through another container is the same one.
awk -v began="[$began" '{ at = index($0, " "); line = substr($0, at + 1) } line >= began && !met[line]++' "$work/records" \
  | sed -E -e 's/^([^ ]+) \[[^]]+\] /\1 | /' -e 's/ \{".*$//; s/( (\[\]|\{\}))+$//' -e "$ids" | cut -c1-240 >> "$found"

for note in "${notes[@]-}"; do [[ -z "$note" ]] || echo "server-errors: $note"; done
grep -vE '^[[:space:]]*(#|$)' "$allowed" | sed -E 's/^([^|]+ \| [^|]+) \| .*$/\1/' > "$work/allowed"
grep -vxFf "$work/allowed" "$found" | sort | uniq -c | sort -rn > "$work/refused"
if [[ -s "$work/refused" ]]; then
  {
    echo "server-errors: the servers failed while the browser ran, whatever its pages showed:"
    cat "$work/refused"
    echo "Fix what failed. One a scenario causes on purpose is listed with its reason in scripts/e2e/server-errors.allowed."
  } >&2
  exit "$((ran ? ran : 1))"
fi
echo "server-errors: none since $began UTC, read from web, ${read_from[*]} of $project"
exit "$ran"
