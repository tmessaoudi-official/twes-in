#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# The load script: the production image held to 2 cores and 4 GB (scripts/stress/load.compose.yaml, compose project
# `twes-load`, no port published), a company of 100,000 invoices beside many small ones, and five people selling without
# a pause, first all in the large company, then each in a small one of their own, then again while sign-ins that fail
# flood the door. load-judge.py then holds every route to its p95 and every answer to being one, and the api's memory to
# not growing with what it answers. Its run folder is var/stress/load-<time>; report.md there has the figures.
#
#   load.sh [--sabotage] [--keep]
#     --sabotage  starts the api from an entry point that keeps part of every request: the run must then go red
#     --keep      leaves the stack and its data up afterwards: the next run finds the dataset made (about ten minutes
#                 less); `docker compose -p twes-load down --volumes` ends it
#
# LOAD_SECONDS (120) each phase, LOAD_SELLERS (5), LOAD_INVOICES (100000), LOAD_COMPANIES (200), LOAD_SLO_MS (500),
# LOAD_CORES (0,1) and LOAD_SELLERS_CORES (2,3). The images are built from the working tree, untracked files included. It
# takes the gate's lock: never beside a gate (`make load`). Its figures are the machine's it runs on: the load average
# when each phase began is written beside them.
set -euo pipefail

PROJECT=twes-load
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
bash "$root/scripts/lib/host-needs.sh" load jq
[[ "${COMPOSE_PROJECT_NAME:-$PROJECT}" == "$PROJECT" ]] || { echo "load: refuses COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME, it runs as $PROJECT only" >&2; exit 2; }

sabotage=0 keep=0
for arg in "$@"; do
  case "$arg" in
    --sabotage) sabotage=1 ;;
    --keep) keep=1 ;;
    *) echo "load: unknown argument $arg (--sabotage, --keep)" >&2; exit 2 ;;
  esac
done

SECONDS_EACH=${LOAD_SECONDS:-120}
SELLERS=${LOAD_SELLERS:-5}
INVOICES=${LOAD_INVOICES:-100000}
COMPANIES=${LOAD_COMPANIES:-200}
SLO_MS=${LOAD_SLO_MS:-500}
ATTEMPTS=${LOAD_HASHES:-60}
LEAK_KB=${LOAD_LEAK_KB:-16}
for each in SECONDS_EACH SELLERS INVOICES COMPANIES SLO_MS ATTEMPTS LEAK_KB; do
  [[ "${!each}" =~ ^[1-9][0-9]*$ ]] || { echo "load: $each is ${!each}, wanted a whole number above 0" >&2; exit 2; }
done
((COMPANIES >= SELLERS)) || { echo "load: $SELLERS sellers each work in a small company of their own, and $COMPANIES are made" >&2; exit 2; }

export COMPOSE_PROJECT_NAME=$PROJECT COMPOSE_PROFILES=
export COMPOSE_FILE="$root/compose.yaml:$root/compose.prod.yaml:$root/scripts/stress/load.compose.yaml"
ca=()
if [[ -n "${CCS_EXTRA_CA_FILE:-}" && -f "$CCS_EXTRA_CA_FILE" ]]; then COMPOSE_FILE+=":$root/compose.extra-ca.yaml"; ca=(--secret "id=extra_ca,src=$CCS_EXTRA_CA_FILE"); fi
if ((sabotage == 1)); then COMPOSE_FILE+=":$root/scripts/stress/leaky.compose.yaml"; fi
unset LAN_ORIGIN LAN_HOST TAILNET_ORIGIN
LOAD_OUT="$root/var/stress/load-$(date +%Y%m%d-%H%M%S)"
LOAD_UID=$(id -u) LOAD_GID=$(id -g)
export LOAD_OUT LOAD_UID LOAD_GID
mkdir -p "$LOAD_OUT"

# The production image starts on no development key. A stack nobody outside reaches is given keys of its own, the same at
# every run, since a kept database holds what the first ones sealed.
key() { printf '%s' "twes-load $1, on no server" | sha256sum | cut -c1-"$2"; }
APP_SECRET=$(key app-secret 64) REALTIME_TOKEN_KEY=$(key realtime-token 64) REALTIME_API_KEY=$(key realtime-api 64)
POSTGRES_PASSWORD=$(key postgres 32) POSTGRES_APP_PASSWORD=$(key postgres-app 32) MAILER_DSN=smtp://mailpit:1025
APP_MFA_KEY=$(key mfa 32 | tr -d '\n' | base64)
export APP_SECRET REALTIME_TOKEN_KEY REALTIME_API_KEY POSTGRES_PASSWORD POSTGRES_APP_PASSWORD MAILER_DSN APP_MFA_KEY

started=$(date +%s); step_started=$started
step() { local now; now=$(date +%s); printf 'load: %-72s %4ss\n' "$1" "$((now - step_started))"; step_started=$now; }
fail() { echo "load: FAIL — $*" >&2; exit 1; }
dc() { (cd "$root" && docker compose "$@"); }

# Everything below may remove: only once compose itself says the project, and every volume, is this one's.
config=$(dc config --format json) || fail "compose could not read its files"
[[ "$(jq -r .name <<<"$config")" == "$PROJECT" ]] || fail "compose would act on project $(jq -r .name <<<"$config"), not $PROJECT"
foreign=$(jq -r --arg p "${PROJECT}_" '.volumes // {} | to_entries[] | select((.value.name // "") | startswith($p) | not) | .key' <<<"$config")
[[ -z "$foreign" ]] || fail "volumes outside $PROJECT: $foreign"
[[ "$(jq -r '[.services | to_entries[] | select(.key as $k | ["web", "lan"] | index($k) | not) | .value | select((.ports // []) | length > 0)] | length' <<<"$config")" == 0 ]] || fail "a service publishes a port"

sampler=
cleanup() {
  local status=$?
  if [[ -n "$sampler" ]]; then kill "$sampler" 2>/dev/null || true; fi
  if ((status != 0)); then
    dc logs --no-color api worker postgres > "$LOAD_OUT/stack.log" 2>&1 || true
    docker cp "${PROJECT}-api-1:/app/var/log" "$LOAD_OUT/api-log" >/dev/null 2>&1 || true
  fi
  if ((keep == 0)); then dc --profile load down --volumes --remove-orphans >/dev/null 2>&1 || true; fi
  exit "$status"
}
trap cleanup EXIT

dc build api >"$LOAD_OUT/build.log" 2>&1 || fail "building the production image (see $LOAD_OUT/build.log)"
docker build -q --load ${ca[@]+"${ca[@]}"} --target dev -f "$root/infra/api/Dockerfile" -t twes-load-loader "$root" >>"$LOAD_OUT/build.log" 2>&1 || fail "building the loader (see $LOAD_OUT/build.log)"
step "the production image and the loader built from the working tree"

# The api and the workers stay down until the data is there, so what they start on is what they are measured on.
dc stop api worker demo-worker import-worker >/dev/null 2>&1 || true
dc up -d --wait postgres mailpit centrifugo gotenberg >"$LOAD_OUT/up.log" 2>&1 || fail "the database did not come up (see $LOAD_OUT/up.log)"
dc run --rm -T migrate </dev/null >"$LOAD_OUT/migrate.log" 2>&1 || fail "migrating (see $LOAD_OUT/migrate.log)"
dc --profile load run --rm -T loader sh -c "bin/console app:seed --operator-password=twes-operator-dev --operator-totp-secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP \
  && bin/console doctrine:fixtures:load --append --no-interaction \
  && bin/console app:scale:companies --no-debug --companies=$COMPANIES \
  && bin/console app:scale:generate --no-debug --company='Carthage Conseil' --invoices=$INVOICES" </dev/null >"$LOAD_OUT/data.log" 2>&1 || fail "making the dataset (see $LOAD_OUT/data.log)"
# What the loader made belongs to the schema's owner: the application's role is granted it, as a start does.
dc run --rm -T migrate </dev/null >>"$LOAD_OUT/migrate.log" 2>&1 || fail "granting the dataset (see $LOAD_OUT/migrate.log)"
dc exec -T postgres psql -q -U twes -d twes_scale -c 'VACUUM (ANALYZE)' </dev/null >>"$LOAD_OUT/data.log" 2>&1 || fail "the planner's statistics"
step "the data: a company of $INVOICES invoices beside $COMPANIES small ones"

dc up -d --wait api worker demo-worker import-worker >>"$LOAD_OUT/up.log" 2>&1 || fail "the api did not come up (see $LOAD_OUT/up.log)"
waited=0
until [[ "$(dc exec -T postgres psql -U twes -d twes_scale -At -c "SELECT count(*) FROM messenger_messages WHERE queue_name = 'events'" </dev/null)" == 0 ]]; do
  ((waited >= 600)) && fail "the worker left what the dataset asked of it unrun after ${waited} s"
  sleep 5
  waited=$((waited + 5))
done
step "the api and the workers up, what the dataset left them to do done"

# FrankenPHP is the container's first process, its threads the PHP workers: what it holds of its own, and the processor
# it used in hundredths of a second, are read there, whatever version of control groups the machine has.
held() { docker exec "${PROJECT}-api-1" cat /proc/1/status | awk '/^RssAnon:/ {print $2 * 1024}'; }
worked_ms() { docker exec "${PROJECT}-api-1" cat /proc/1/stat | awk '{sub(/^.*\) /, ""); print ($12 + $13) * 10}'; }
[[ "$(held)" =~ ^[1-9][0-9]+$ && "$(worked_ms)" =~ ^[1-9][0-9]*$ ]] || fail "the api's memory and processor time cannot be read"
: > "$LOAD_OUT/memory.tsv"
sample() { while true; do printf '%s\t%s\n' "$(date +%s%3N)" "$(held)" >> "$LOAD_OUT/memory.tsv"; sleep 2; done; }

uptimes=
people() { dc --profile load run --rm -T sellers "$@" </dev/null >>"$LOAD_OUT/people.log" 2>&1; }
phase() { uptimes+="${uptimes:+, }$1 $(cut -d' ' -f1 /proc/loadavg)"; }

# A first pass nobody measures: every worker thread has then answered, and the tables' pages are in memory.
people sell warm-up 20 "$SELLERS" carthage || fail "the sellers could not warm the api up (see $LOAD_OUT/people.log)"
sed -i '/^warm-up\t/d' "$LOAD_OUT/answers.tsv"
step "warmed up"

sample & sampler=$!
phase large
people sell large "$SECONDS_EACH" "$SELLERS" carthage || echo "load: a seller stopped in the large company (see $LOAD_OUT/people.log)" >&2
step "$SELLERS sellers in the large company"
phase small
people sell small "$SECONDS_EACH" "$SELLERS" commerce || echo "load: a seller stopped in a small company (see $LOAD_OUT/people.log)" >&2
kill "$sampler" 2>/dev/null || true; sampler=
step "$SELLERS sellers, each in a small company"

before=$(worked_ms)
people flood hash 0 1 "$ATTEMPTS" || fail "the refused sign-ins could not be made (see $LOAD_OUT/people.log)"
hash_cpu_ms=$(($(worked_ms) - before))
step "$ATTEMPTS sign-ins refused one after another"
phase flood
people flood flood-sign-ins "$SECONDS_EACH" 8 10000000 &
flooding=$!
people sell flood "$SECONDS_EACH" "$SELLERS" carthage || echo "load: a seller stopped during the flood (see $LOAD_OUT/people.log)" >&2
wait "$flooding" || echo "load: the flood stopped (see $LOAD_OUT/people.log)" >&2
step "$SELLERS sellers while sign-ins flood the door"

jq -n --argjson sellers "$SELLERS" --argjson slo "$SLO_MS" --argjson cores "$(tr ',' '\n' <<<"${LOAD_CORES:-0,1}" | wc -l)" --arg memory '4 GB' --arg uptime "$uptimes" \
  --argjson cpu "$hash_cpu_ms" --argjson attempts "$ATTEMPTS" --argjson leak "$LEAK_KB" \
  '{sellers: $sellers, slo_ms: $slo, cores: $cores, memory: $memory, uptime: $uptime, hash_cpu_ms: $cpu, hash_attempts: $attempts, leak_kb: $leak}' > "$LOAD_OUT/run.json"
code=0
docker run --rm --network none -v "$root/scripts/stress/load-judge.py:/load-judge.py:ro" -v "$LOAD_OUT:/out" -u "$LOAD_UID:$LOAD_GID" twes-in-tools python3 -I /load-judge.py /out >"$LOAD_OUT/judge.log" 2>&1 || code=$?
[[ -s "$LOAD_OUT/report.md" ]] || { cat "$LOAD_OUT/judge.log" >&2; fail "the judge could not read the run"; }
cat "$LOAD_OUT/report.md"
if ((sabotage == 1)); then
  ((code != 0)) && grep -q 'the api leaks' "$LOAD_OUT/judge.log" || fail "the planted leak went unseen"
  step "sabotage seen: the run is red, as it must be"
  exit 0
fi
((code == 0)) || fail "the judge found what is above (run folder $LOAD_OUT)"
step "judged: every promise kept (run folder $LOAD_OUT)"
