#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The move check (docs/START.md § 16, « The move check », and its table's `twes export` and `twes import`): a shop's installation
# exported by twes export, its computer taken down for good, and set up on a computer where nothing was ever deployed by
# twes import, cut once in the middle and taken again, as scripts/onprem/twes runs them, with real containers:
#   the shop      a release (A) installed by twes update, as make onprem-check installs it; a first company (app:seed), the
#                 operator's authenticator enrolled, a customer, an issued invoice and a logo, so the database holds a
#                 chained fiscal record and the files' volume a stored file
#   export        twes export, the passphrase given twice on its input, writes the archive; the shop is then taken down,
#                 held (twes hold on), its containers and volumes gone, so nothing of it is read again but the archive
#   the cut       twes import on another clone, its own values, state and compose project, with no container or volume:
#                 `compose stop` has nothing to stop. Once its stack has started and its checks have begun (the database
#                 restored, promoted to a new timeline and archiving into the backups' folder), the import's whole
#                 process group is killed (SIGKILL). The cut must be left marked: the import's marker and the hold there,
#                 the first attempt's timeline in the archive
#   again         twes import of the same archive takes it from the start and ends imported: the chains verified, the data
#                 checked, the counts the archive's, the hold ended, the import written down; the database on a timeline
#                 of its own beside the first attempt's; pgBackRest's check and info pass and a new backup is made; the
#                 operator signs in with the same password and authenticator, through the authority the shop's phones
#                 trusted; the invoice reads as issued, its number kept, and the logo's bytes are the same
#   reset         twes reset on the moved shop: refused while it holds an issued invoice, nothing changed; then with
#                 --with-issued-documents, its name and sentence typed: an export kept aside, the backups moved aside in
#                 their folder, the volumes removed and started again, the operator alone, written down as done
# What it checks is the working tree as it is, committed or not: a snapshot commit made through a temporary index, as
# make onprem-check makes. The edge publishes 80 and 443, as a shop's does, so both must be free, and neither make
# onprem-check nor make update-rehearsal can run beside it. Runs under the compose projects `twes-move-check-from` and
# `twes-move-check-to` only, with a registry of its own on 127.0.0.1, and removes its containers, volumes, images and
# directories at the end.
# Usage: scripts/onprem/move-check.sh   (make move-check)
set -euo pipefail

FROM_PROJECT=twes-move-check-from
TO_PROJECT=twes-move-check-to
REGISTRY_PORT=5097
PREFIX=localhost:$REGISTRY_PORT/twes-move-check
REGISTRY_NAME=twes-move-check-registry
REGISTRY_IMAGE=registry:3.1.5
A=v2026.10.20.1
OPERATOR=operator@move-check.twes.test
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
bash "$root/scripts/lib/host-needs.sh" move-check curl flock gpg ip jq python3
case "${COMPOSE_PROJECT_NAME:-$FROM_PROJECT}" in
  "$FROM_PROJECT" | "$TO_PROJECT") ;;
  *) echo "move-check: refuses COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME, it runs as $FROM_PROJECT and $TO_PROJECT only" >&2; exit 2 ;;
esac
# No profile of the Makefile's (its LAN door) reaches a shop's compose, and no file list of the caller's either.
export COMPOSE_PROFILES=
unset COMPOSE_FILE
WORK=$(mktemp -d)
# Two computers: each its own checkout, values, state and compose project.
from_shop=$WORK/from/twes-in from_values=$WORK/from/etc/install.env from_state=$WORK/from/etc/state
to_shop=$WORK/to/twes-in to_values=$WORK/to/etc/install.env to_state=$WORK/to/etc/state
# The publisher's keyring holds the check's own key, never the developer's, and the host's git settings (a global
# commit.gpgsign among them) reach none of the check's repositories.
export GNUPGHOME=$WORK/gnupg GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
revisions=()
passphrase=$(head -c 18 /dev/urandom | od -An -tx1 | tr -d ' \n')

# The commands docs/RUNBOOK.md « Move a shop to another computer » gives for the move itself are the ones run here, in
# that order: a guide whose steps nobody runs is one the shop finds wrong on the day.
guide=$(sed -n '/^## Move a shop to another computer$/,/^4\. /p' "$root/docs/RUNBOOK.md" | tr '\n' ' ' | grep -oE 'bash +scripts/onprem/twes +[a-z-]+( +on)?' | tr -s ' ' | sed 's/.*twes //' | paste -sd, -)
[[ "$guide" == "export,hold on,import" ]] || { echo "move-check: docs/RUNBOOK.md moves a shop with « $guide »; this check runs export, hold on, import: change both" >&2; exit 1; }

started=$(date +%s); step_started=$started
step() { local now; now=$(date +%s); printf 'move-check: %-66s %4ss\n' "$1" "$((now - step_started))"; step_started=$now; }
fail() { echo "move-check: FAIL — $*" >&2; exit 1; }
# Who holds the edge's ports, said when a start fails rather than « address already in use » left to be guessed at.
# shellcheck source=scripts/lib/edge-ports.sh
source "$root/scripts/lib/edge-ports.sh"
# Which computer a command acts on is named on each call: its checkout, its values (and the state beside them), its
# project.
on() { # from|to, then the command
  local side=$1; shift
  if [[ "$side" == from ]]; then COMPOSE_PROJECT_NAME=$FROM_PROJECT TWES_VALUES=$from_values "$@"
  else COMPOSE_PROJECT_NAME=$TO_PROJECT TWES_VALUES=$to_values "$@"; fi
}
twes_on() { local side=$1 shop; shift; shop=$from_shop; [[ "$side" == from ]] || shop=$to_shop; on "$side" bash "$shop/scripts/onprem/twes" "$@"; }
dc() { # from|to, then compose's arguments
  local side=$1 shop values state; shift
  if [[ "$side" == from ]]; then shop=$from_shop values=$from_values state=$from_state
  else shop=$to_shop values=$to_values state=$to_state; fi
  (cd "$shop" && on "$side" env LAN_HOST="$(cat "$state/lan-host")" bash scripts/deploy/deploy.sh --compose "$values" "$@")
}
sql() { dc "$1" exec -T postgres psql -U twes -d twes -tAc "$2" < /dev/null; }
pgbackrest_on() { local side=$1; shift; dc "$side" exec -T backup twes-secrets gosu postgres pgbackrest "$@" < /dev/null; }
value() { awk -v k="$2" 'index($0, k "=") == 1 { v = substr($0, length(k) + 2) } END { print v }' "$1"; }
# The timeline the database writes on now, from the name of its current WAL file.
timeline() { sql "$1" "SELECT substr(pg_walfile_name(pg_current_wal_lsn()), 1, 8)" | tr -d '[:space:]'; }

cleanup() {
  local status=$? revision part project
  if ((status != 0)); then
    for side in from to; do
      local state=$from_state; [[ "$side" == from ]] || state=$to_state
      [[ -f "$state/lan-host" ]] && dc "$side" logs --no-color --tail 60 edge api migrate backup postgres < /dev/null 2>/dev/null || true
    done
    [[ ! -f "$WORK/import-1.log" ]] || { echo "--- the first import:" >&2; tail -n 40 "$WORK/import-1.log" >&2; }
  fi
  [[ -z "${importer:-}" ]] || kill -KILL -- "-$importer" 2>/dev/null || true
  for project in "$FROM_PROJECT" "$TO_PROJECT"; do
    docker compose -p "$project" down --volumes --remove-orphans >/dev/null 2>&1 || true
    docker volume ls -q --filter "label=com.docker.compose.project=$project" | xargs -r docker volume rm -f >/dev/null 2>&1 || true
  done
  docker rm -f "$REGISTRY_NAME" >/dev/null 2>&1 || true
  for revision in "${revisions[@]}"; do
    for part in api web database; do docker image rm -f "twes-release-$part:$revision" >/dev/null 2>&1 || true; done
  done
  docker image ls --format '{{.Repository}}:{{.Tag}}' | grep "^$PREFIX/" | xargs -r docker image rm -f >/dev/null 2>&1 || true
  docker image ls --format '{{.Repository}}@{{.Digest}}' | grep "^$PREFIX/" | xargs -r docker image rm -f >/dev/null 2>&1 || true
  for part in "$GNUPGHOME" "$WORK/from/etc/release-keys" "$WORK/to/etc/release-keys"; do [[ -d "$part" ]] && GNUPGHOME=$part gpgconf --kill all; done
  rm -rf "$WORK"
  exit "$status"
}
trap cleanup EXIT

# The reset it ends on makes the files' volume again itself, on this machine's own disk, which the deep health then reads:
# no small disk in memory can stand in for it, as scripts/lib/files-volume.sh gives the other checks.
# shellcheck source=scripts/lib/files-volume.sh
source "$root/scripts/lib/files-volume.sh"
free=$(files_free) || fail "how much of this machine's disk is free could not be read"
[[ -z "$free" ]] || ((free >= FILES_VOLUME_SHARE)) \
  || fail "$free % of this machine's disk is free, and a shop under 20 % is unhealthy: free some first (docker builder prune), or run this elsewhere"

for port in 80 443 "$REGISTRY_PORT"; do
  (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null && { edge_ports_held; fail "127.0.0.1:$port is taken: a shop's edge needs 80 and 443, the check's registry $REGISTRY_PORT"; }
done

# The working tree as one commit on top of HEAD, made in a copy of the index.
git_dir=$(git -C "$root" rev-parse --absolute-git-dir)
cp "$git_dir/index" "$WORK/index"
GIT_INDEX_FILE=$WORK/index git -C "$root" add -A
edge_ports_in_index "$root" "$WORK/index" || fail "this machine's ports 80 and 443 cannot be published"
tree=$(GIT_INDEX_FILE=$WORK/index git -C "$root" write-tree)
snapshot=$(git -C "$root" -c user.name=move-check -c user.email=move-check@twes.test commit-tree "$tree" -p HEAD -m "move-check snapshot")
git init -q --bare "$WORK/origin.git"
git -C "$root" push -q "$WORK/origin.git" "$snapshot:refs/heads/master"
git clone -q "$WORK/origin.git" "$WORK/publish"
git -C "$WORK/publish" config user.name move-check
git -C "$WORK/publish" config user.email move-check@twes.test
mkdir -m 700 "$GNUPGHOME"
gpg --batch --quiet --passphrase '' --quick-generate-key 'move-check <move-check@twes.test>' ed25519 sign never
export TWES_RELEASE_KEY
TWES_RELEASE_KEY=$(gpg --batch --with-colons --list-secret-keys | awk -F: '$1 == "fpr" { print $10; exit }')
gpg --batch --armor --export "$TWES_RELEASE_KEY" > "$WORK/release-key.asc"
step "snapshot $snapshot cloned to an origin and a publisher, its release key made"

docker run -d --name "$REGISTRY_NAME" --log-opt max-size=10m --log-opt max-file=5 -p "127.0.0.1:$REGISTRY_PORT:5000" "$REGISTRY_IMAGE" >/dev/null
for _ in $(seq 1 30); do (exec 3<>"/dev/tcp/127.0.0.1/$REGISTRY_PORT") 2>/dev/null && break; sleep 1; done
revisions+=("$(git -C "$WORK/publish" rev-parse HEAD)")
bash "$WORK/publish/scripts/release/publish.sh" "$PREFIX" "$WORK/$A.env" > "$WORK/publish-$A.log" 2>&1 \
  || { tail -n 40 "$WORK/publish-$A.log" >&2; fail "publish.sh failed for $A"; }
git -C "$WORK/publish" fetch -q origin
(cd "$WORK/publish" && bash scripts/release/tag-release.sh "$PREFIX" "$A") > "$WORK/tag-$A.log" 2>&1 \
  || { cat "$WORK/tag-$A.log" >&2; fail "tag-release.sh failed for $A"; }
git -C "$WORK/publish" push -q origin "$A"
step "$A built from the snapshot, pushed and tagged by digest"

# The shop: a clone of the origin, its values as new-instance.sh --onprem writes them, its mail going nowhere.
git clone -q "$WORK/origin.git" "$from_shop"
mkdir -p "$(dirname "$from_values")"
bash "$from_shop/scripts/deploy/new-instance.sh" --onprem "$from_values" >/dev/null
fact() { sed -i "s|^$1=.*|$1=$2|" "$from_values"; grep -q "^$1=$2\$" "$from_values" || fail "could not set $1"; }
fact MAILER_DSN null://null
fact MAILER_SENDER no-reply@move-check.twes.test
out=$(twes_on from pin-key "$WORK/release-key.asc" 2>&1) || fail "the shop could not pin the release key: $out"
out=$(twes_on from update 2>&1) || { echo "$out" >&2; edge_ports_held; fail "the shop's install did not come up"; }
[[ "$out" == *"updated to $A"* ]] || fail "the shop's install did not deploy $A: $out"
step "the shop: $A installed by twes update, healthy through its edge"

curl -fsS --max-time 10 -o "$WORK/root.crt" http://localhost/root.crt || fail "plain HTTP did not serve the root certificate"
ask() { curl -sS --cacert "$WORK/root.crt" "$@"; }
# 200 alone is a health with nothing to say: a start step that failed answers 200 too, named in the body.
deep() {
  local code
  code=$(ask --max-time 15 -o "$WORK/deep.json" -w '%{http_code}' -H @"$WORK/health.header" https://localhost/api/health/deep)
  [[ "$code" != 200 || "$(jq -r .status "$WORK/deep.json")" == ok ]] || code="200, $(jq -c '.readings.failedStartSteps' "$WORK/deep.json") failed"
  echo "$code"
}
csrf=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
api() { ask --max-time 30 -b "$WORK/jar" -c "$WORK/jar" -H 'Origin: https://localhost' -H "csrf-token: $csrf" "$@"; }
password=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
# The password reaches curl from files in the check's own folder, never on a command line any user can list.
printf '{"email":"%s","password":"%s"}' "$OPERATOR" "$password" > "$WORK/login-body.json"
printf '{"password":"%s"}' "$password" > "$WORK/step-up-body.json"
printf '%s\n' "$password" | dc from exec -T api bin/console app:seed --no-interaction --operator-email="$OPERATOR" --operator-password-stdin --company-name='Déménagement' >/dev/null \
  || fail "app:seed could not make the operator and the first company"
dc from exec -T api bin/console app:demo:switch-off-at-install < /dev/null >/dev/null || fail "the demo could not be switched off as twes install does"
# An operator acts on a company only once their authenticator is enrolled, and production refuses to seed one: the
# check enrols it as an operator does, and answers its code at each sign-in after. A code is taken once in its 30
# seconds, so each one asked waits for a step of its own. The secret reaches python through its environment.
secret=''
last_step=0
next_code() {
  while (($(date +%s) / 30 == last_step)); do sleep 1; done
  last_step=$(($(date +%s) / 30))
  code_now=$(TOTP_SECRET="$secret" python3 -I -c 'import base64, hashlib, hmac, os, struct, time
secret = os.environ["TOTP_SECRET"]
key = base64.b32decode(secret.upper() + "=" * (-len(secret) % 8))
mac = hmac.new(key, struct.pack(">Q", int(time.time()) // 30), hashlib.sha1).digest()
at = mac[-1] & 15
print("%06d" % ((struct.unpack(">I", mac[at:at + 4])[0] & 0x7fffffff) % 1000000))')
}
signs_in() {
  local code
  rm -f "$WORK/jar"
  code=$(api -o "$WORK/login.json" -w '%{http_code}' -H 'Content-Type: application/json' \
    --data @"$WORK/login-body.json" https://localhost/api/auth/login)
  [[ "$code" == 200 ]] || fail "$1: signing in at https://localhost answered $code"
  if jq -e '.mfaRequired == true' "$WORK/login.json" >/dev/null; then
    [[ -n "$secret" ]] || fail "$1: a second factor was asked before the check enrolled one"
    next_code
    code=$(api -o "$WORK/verify.json" -w '%{http_code}' -H 'Content-Type: application/json' \
      --data "{\"code\":\"$code_now\"}" https://localhost/api/auth/mfa/verify)
    [[ "$code" == 200 ]] || fail "$1: the authenticator's code answered $code: $(head -c 300 "$WORK/verify.json")"
  fi
  api https://localhost/api/auth/me > "$WORK/me.json"
  jq -e --arg who "$OPERATOR" '.user.email == $who' "$WORK/me.json" >/dev/null || fail "$1: the session did not read /api/auth/me: $(head -c 400 "$WORK/me.json")"
}
held_back() { [[ "$1" == 403 ]] && grep -q '"step_up_required"' "$2"; }
prove() {
  local code body="$WORK/step-up-body.json"
  if [[ -n "$secret" ]]; then
    next_code
    jq --arg code "$code_now" '. + {code: $code}' "$WORK/step-up-body.json" > "$WORK/step-up-coded.json"
    body="$WORK/step-up-coded.json"
  fi
  code=$(api -o "$WORK/step-up.json" -w '%{http_code}' -H 'Content-Type: application/json' \
    --data @"$body" https://localhost/api/auth/step-up)
  [[ "$code" == 204 ]] || fail "proving who the operator is answered $code: $(head -c 300 "$WORK/step-up.json")"
}
# A write, sent again once the operator proved who they are when it is held back for that; its answer in $WORK/<name>.json.
write() { # name, then curl's arguments
  local name=$1 code; shift
  code=$(api -o "$WORK/$name.json" -w '%{http_code}' "$@")
  if held_back "$code" "$WORK/$name.json"; then
    prove
    code=$(api -o "$WORK/$name.json" -w '%{http_code}' "$@")
  fi
  [[ "$code" == 2* ]] || fail "$name answered $code: $(head -c 600 "$WORK/$name.json")"
}
signs_in "installed"
write enrol -X POST https://localhost/api/auth/mfa/enrolment
secret=$(jq -r '.secret // empty' "$WORK/enrol.json")
[[ -n "$secret" ]] || fail "the enrolment gave no secret"
next_code
write confirm -H 'Content-Type: application/json' --data "{\"code\":\"$code_now\"}" https://localhost/api/auth/mfa/enrolment/confirm
signs_in "enrolled"
company=$(jq -r '.company.id // empty' "$WORK/me.json")
[[ -n "$company" ]] || fail "the operator signed in to no company: $(head -c 400 "$WORK/me.json")"
base=https://localhost/api/companies/$company
for module in customers products invoices; do
  write "module-$module" -X PUT -H 'Content-Type: application/json' --data '{"enabled":true}' "$base/modules/$module"
done
# An invoice names its seller as the law asks before it takes a number: the profile a first company is seeded with
# holds none of that, so the four fields the issue would refuse without are filled, on the version the profile holds.
write profile "$base/profile"
# No identifier yet is PHP's empty array, which JSON writes as [], so the number is merged onto an object either way.
jq '.legalName = "Déménagement SARL" | .addressLine1 = "Rue de Marseille" | .city = "Tunis"
  | .identifiers = ((.identifiers | if type == "object" then . else {} end) + {matricule_fiscal: "1234567A/B/M/000"})' \
  "$WORK/profile.json" > "$WORK/profile-body.json"
write profile-saved -X PUT -H 'Content-Type: application/json' --data @"$WORK/profile-body.json" "$base/profile"
step "the operator enrolled, signed in to a first company with its seller named, invoices on"

jq -n '{number: "MOVE-1", kind: "individual", customerGroupId: null, taxRegime: "standard", name: "Client du déménagement",
  legalName: null, identifiers: {}, email: null, phone: null, website: null, billingAddressLine1: "Rue de Rome",
  billingAddressLine2: null, billingPostalCode: "1000", billingCity: "Tunis", billingCountryCode: "TN",
  shippingAddressLine1: null, shippingAddressLine2: null, shippingPostalCode: null, shippingCity: null,
  shippingCountryCode: null, defaultTaxComponentIds: [], defaultDiscountRate: null, notes: null, isActive: true,
  customFields: {}}' > "$WORK/customer-body.json"
write customer -H 'Content-Type: application/json' --data @"$WORK/customer-body.json" "$base/customers"
customer=$(jq -r '.id // empty' "$WORK/customer.json")
write options "$base/invoice-options"
unit=$(jq -r '[.units[] | select(.code == "C62")][0].id // .units[0].id // empty' "$WORK/options.json")
[[ -n "$customer" && -n "$unit" ]] || fail "no customer or unit to invoice with: $(head -c 300 "$WORK/customer.json")"
jq -n --arg customer "$customer" --arg unit "$unit" '{customerId: $customer, establishmentId: null, lines: [{description: "Déménagement",
  quantity: "2", unitId: $unit, unitPriceNet: "150", discountRate: null, taxComponentIds: []}]}' > "$WORK/invoice-body.json"
write invoice -H 'Content-Type: application/json' --data @"$WORK/invoice-body.json" "$base/invoices"
invoice=$(jq -r '.id // empty' "$WORK/invoice.json")
[[ -n "$invoice" ]] || fail "the draft invoice named no id: $(head -c 300 "$WORK/invoice.json")"
write issued -H 'Content-Type: application/json' --data null "$base/invoices/$invoice/issue"
write issued-read "$base/invoices/$invoice"
number=$(jq -r 'select(.status == "issued") | .number // empty' "$WORK/issued-read.json")
[[ -n "$number" ]] || fail "the invoice was not issued: $(head -c 400 "$WORK/issued-read.json")"
# One pixel, PNG: the smallest picture the logo takes.
base64 -d > "$WORK/logo.png" <<< 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
write logo -F "file=@$WORK/logo.png;type=image/png" "$base/logo"
# What the shop serves is compared after the move: a picture may be stored as the application normalised it.
code=$(api -o "$WORK/logo-read.png" -w '%{http_code}' "$base/logo")
[[ "$code" == 200 && -s "$WORK/logo-read.png" ]] || fail "the shop does not give its logo back: $code"
logo_sum=$(sha256sum < "$WORK/logo-read.png" | cut -d' ' -f1)
step "the shop holds invoice $number and a logo"

# The archive, written to a folder standing for the USB stick the shop carries.
mkdir -p "$WORK/stick"
out=$(printf '%s\n%s\n' "$passphrase" "$passphrase" | twes_on from export "$WORK/stick" 2>&1) || { echo "$out" >&2; fail "twes export failed"; }
archives=("$WORK"/stick/twes-export-*.tar)
((${#archives[@]} == 1)) && [[ -f "${archives[0]}" ]] || fail "twes export wrote no single archive: $(ls -A "$WORK/stick")"
archive=${archives[0]}
# What the archive counts is what the import must find again; the shop held an issued invoice, so it is fiscal.
counts=$(tar -xOf "$archive" MANIFEST | sed -n 's/^counts //p')
[[ "$counts" =~ ^fiscal-records=[1-9][0-9]*\ fiscal-companies=1\  ]] || fail "the archive does not count the shop's issued invoice: [$counts]"
step "exported: $(basename "$archive") ($counts)"

# Held first, as the runbook's second step has it: no tick of the old computer starts it again.
out=$(twes_on from hold on 2>&1) || { echo "$out" >&2; fail "the old computer could not be held"; }
[[ -e "$from_state/hold" ]] || fail "twes hold on left no hold on the old computer"

# The shop's computer taken down for good: nothing of it is read again but the archive. Its edge's ports are freed.
dc from down --volumes --remove-orphans < /dev/null > "$WORK/down.log" 2>&1 || { cat "$WORK/down.log" >&2; fail "the shop's computer could not be taken down"; }
docker volume ls -q --filter "label=com.docker.compose.project=$FROM_PROJECT" | xargs -r docker volume rm -f >/dev/null
[[ -z "$(docker volume ls -q --filter "label=com.docker.compose.project=$FROM_PROJECT")$(docker ps -aq --filter "label=com.docker.compose.project=$FROM_PROJECT")" ]] \
  || fail "the shop's containers or volumes are still there"
[[ -z "$(docker volume ls -q --filter "label=com.docker.compose.project=$TO_PROJECT")$(docker ps -aq --filter "label=com.docker.compose.project=$TO_PROJECT")" ]] \
  || fail "the new computer already holds containers or volumes"
step "the shop's computer taken down, its volumes gone"
# What a killed twes leaves in its temporary folder (twes-import.*) goes with the check.
mkdir -p "$WORK/tmp"
export TMPDIR=$WORK/tmp

# The new computer: a clone of the origin and nothing else, no values, no state.
git clone -q "$WORK/origin.git" "$to_shop"
mkdir -p "$(dirname "$to_values")"
# The first import, in a session of its own so its whole process group can be killed; the passphrase on its input.
printf '%s\n' "$passphrase" > "$WORK/passphrase"
chmod 600 "$WORK/passphrase"
importer=''
(on to setsid --wait bash -c 'echo $$ > "$1"; exec bash "$2/scripts/onprem/twes" import "$3"' _ "$WORK/importer.pid" "$to_shop" "$archive" \
  < "$WORK/passphrase" > "$WORK/import-1.log" 2>&1) &
waiter=$!
for _ in $(seq 1 50); do [[ -s "$WORK/importer.pid" ]] && break; sleep 0.1; done
importer=$(cat "$WORK/importer.pid" 2>/dev/null) || fail "the first import did not start"
# Its checks begin once its stack has started: the database restored, promoted and running. The cut falls there.
checking=''
for _ in $(seq 1 18000); do
  group=$(ps -eo pgid=,args= | awk -v g="$importer" '$1 == g')
  if [[ "$group" =~ app:(invoices:verify-chain|data:check|fiscal:inventory) ]]; then checking=1; break; fi
  kill -0 "$importer" 2>/dev/null || break
  sleep 0.1
done
[[ -n "$checking" ]] || { cat "$WORK/import-1.log" >&2; fail "the first import ended before its checks began"; }
kill -KILL -- "-$importer"
code=0; wait "$waiter" || code=$?
importer=''
((code != 0)) || fail "the import killed during its checks exited 0"
[[ -f "$to_state/import-in-progress" ]] || fail "the import cut short left no marker: twes import would not take it again"
[[ -f "$to_state/hold" ]] || fail "the import cut short left the installation unheld: a tick or a start could act on half of it"
[[ "$(sed -n 2p "$to_state/import-in-progress")" == "$(realpath "$archive")" ]] || fail "the marker does not name the archive: $(cat "$to_state/import-in-progress")"
first=$(timeline to)
[[ "$first" =~ ^[0-9A-F]{8}$ && "$first" != 00000001 ]] || fail "the first attempt's database is on timeline [$first], not one of its own"
# The first attempt's timeline reaches the backups' folder, a whole segment of it, before anything else happens, as it
# would on a computer left running after the import's process died: the second attempt must then choose another.
history=$first.history
segment=$(sql to "SELECT pg_walfile_name(pg_current_wal_lsn())" | tr -d '[:space:]')
[[ "$segment" == "$first"* ]] || fail "the first attempt writes $segment, not on its timeline $first"
sql to "SELECT pg_switch_wal()" > /dev/null
archived=''
for _ in $(seq 1 120); do
  archived=$(pgbackrest_on to repo-ls --recurse archive/twes 2>/dev/null) || archived=''
  [[ "$archived" == *"$history"* && "$archived" == *"/$segment-"* ]] && break
  sleep 1
done
[[ "$archived" == *"$history"* && "$archived" == *"/$segment-"* ]] || fail "the first attempt's timeline $first and its segment $segment never reached the archive: $archived"
step "the first import killed in its checks (exit $code): held, marked, timeline $first archived"

out=$(on to bash "$to_shop/scripts/onprem/twes" import "$archive" < "$WORK/passphrase" 2>&1) || { echo "$out" >&2; fail "twes import did not take the cut import again"; }
echo "$out" > "$WORK/import-2.log"
[[ "$out" == *"imported: $A, $counts, the chains verified and the data checked"* ]] || fail "the second import did not end imported: $out"
[[ ! -e "$to_state/import-in-progress" && ! -e "$to_state/hold" ]] || fail "the import ended and left its marker or the hold"
[[ "$(wc -l < "$to_state/imports")" == 1 ]] && grep -q " imported $A from " "$to_state/imports" || fail "the import was not written down once: $(cat "$to_state/imports" 2>/dev/null)"
second=$(timeline to)
[[ "$second" =~ ^[0-9A-F]{8}$ && "$second" != "$first" && "$second" != 00000001 ]] || fail "the second attempt's database is on timeline [$second], the first's was $first"
step "imported again: timeline $second beside the first's $first"

pgbackrest_on to --stanza=twes check > "$WORK/check.log" 2>&1 || { cat "$WORK/check.log" >&2; fail "pgBackRest's check failed after the import"; }
pgbackrest_on to repo-ls --recurse archive/twes > "$WORK/archive.txt"
grep -q -- "$history" "$WORK/archive.txt" && grep -q -- "$second.history" "$WORK/archive.txt" \
  || fail "the archive does not hold both attempts' timelines: $(grep history "$WORK/archive.txt")"
grep -q -- "/$segment-" "$WORK/archive.txt" || fail "the first attempt's segment $segment left the archive"
label=$(dc to exec -T backup twes-backup before-update < /dev/null | sed -n 's/.*before-update: //p' | tail -n 1) || label=''
[[ "$label" =~ ^[0-9]{8}-[0-9]{6}F ]] || fail "no new backup could be made after the import"
pgbackrest_on to --stanza=twes info > "$WORK/info.txt" || fail "pgBackRest's info failed after the import"
grep -qF -- "$label" "$WORK/info.txt" || fail "the new backup $label is not in the repository"
step "pgBackRest's check passes, both timelines archived, a new backup $label made"

printf 'Authorization: Bearer %s\n' "$(value "$to_values" MONITOR_TOKEN)" > "$WORK/health.header"
deep=$(deep)
[[ "$deep" == 200 ]] || fail "the moved installation answers its deep health $deep"
# The same root certificate the shop served: the authority the phones trust came along, so ask() still trusts it.
signs_in "moved"
[[ "$(jq -r '.company.id // empty' "$WORK/me.json")" == "$company" ]] || fail "the operator signed in to another company"
api -o "$WORK/moved-invoice.json" "$base/invoices/$invoice"
[[ "$(jq -r '.status + " " + (.number // "")' "$WORK/moved-invoice.json")" == "issued $number" ]] \
  || fail "invoice $number does not read as issued with its number: $(head -c 400 "$WORK/moved-invoice.json")"
api -o "$WORK/moved-logo.png" "$base/logo"
[[ "$(sha256sum < "$WORK/moved-logo.png" | cut -d' ' -f1)" == "$logo_sum" ]] || fail "the logo's bytes did not come along"
step "the operator signs in through the shop's authority; invoice $number and the logo are there"

# twes reset on the moved shop, which holds an issued invoice: refused unless acknowledged, then reset whole, as
# scripts/onprem/lib/reset.sh runs it with real containers (an export kept aside, the backups moved aside in their
# folder, the volumes removed, the stack started again, the operator made again, a new stanza and a first backup).
out=$(twes_on to reset < /dev/null 2>&1) && fail "twes reset of a shop holding an issued invoice was not refused: $out"
[[ "$out" == *"it is reset only knowingly, twes reset --with-issued-documents"* ]] || fail "twes reset was refused for another reason: $out"
[[ ! -e "$to_state/hold" && "$(sql to "SELECT count(*) FROM invoice WHERE number = '$number'" | tr -d '[:space:]')" == 1 ]] \
  || fail "the refused reset left the hold or lost invoice $number"
step "twes reset refused without --with-issued-documents; invoice $number still there"

project=$TO_PROJECT
# The counts reset reads are the archive's, which the import checked the database against.
[[ "$counts" =~ ^fiscal-records=([0-9]+)\ fiscal-companies=([0-9]+)\ companies=([0-9]+)$ ]] || fail "the archive's counts could not be read: $counts"
records=${BASH_REMATCH[1]} fiscal=${BASH_REMATCH[2]} companies=${BASH_REMATCH[3]}
new_password=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
{
  printf '%s\n' "$project" "erase $records fiscal records in $fiscal of $companies companies of $project"
  [[ -s "$to_state/operator" ]] || printf '%s\n' "$OPERATOR"
  printf '%s\n' "$new_password" "$new_password" "$passphrase" "$passphrase"
} > "$WORK/reset-answers"
chmod 600 "$WORK/reset-answers"
out=$(twes_on to reset --with-issued-documents < "$WORK/reset-answers" 2>&1) || { echo "$out" >&2; fail "twes reset --with-issued-documents failed"; }
echo "$out" > "$WORK/reset.log"
[[ "$out" == *"reset: $project is a new installation, its operator $OPERATOR"* ]] || fail "the reset did not end as a new installation: $out"
[[ ! -e "$to_state/hold" ]] || fail "the reset ended and left the hold"
[[ "$(sql to 'SELECT count(*) FROM invoice' | tr -d '[:space:]')" == 0 ]] || fail "invoices are left after the reset"
[[ "$(sql to "SELECT string_agg(email, ',') FROM \"user\"" | tr -d '[:space:]')" == "$OPERATOR" ]] || fail "the reset's accounts are not its operator alone"
last=$(tail -n 1 "$(dirname "$to_values")/resets.log")
[[ "$last" == *' done {"scope":"installation","mode":"volumes"'* ]] || fail "the reset was not written down as done: $last"
compgen -G "$(dirname "$to_values")/kept-aside/twes-export-*.tar" > /dev/null || fail "no export was kept aside before the reset"
dc to exec -T backup sh -c 'ls -d /backup/before-reset-*/pgbackrest' < /dev/null > /dev/null || fail "the backups were not moved aside in their folder"
deep=$(deep)
[[ "$deep" == 200 ]] || fail "the reset installation answers its deep health $deep through the authority it kept"
step "twes reset --with-issued-documents: a new installation, its operator alone, the old one kept aside"

printf 'move-check: OK — exported, imported once cut and once whole, on a computer of its own, then reset, in %ss in all\n' "$(($(date +%s) - started))"
