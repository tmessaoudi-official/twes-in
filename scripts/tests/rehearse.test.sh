#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# twes rehearse (scripts/onprem/lib/rehearse.sh) over a shop whose Docker is a stand-in: it writes down every call and
# answers each step as the case says, except what compose merges and what PHP reads of it, which are the real ones. Each
# step that finds something must red alone, name what it found and leave no proof; each way out of the rehearsal must
# stop it before anything starts; and whatever happens, nothing is asked of the installation's own project.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR
trap 'for g in "$TMPDIR"/*gnupg "$TMPDIR"/*/etc/release-keys; do [[ -d "$g" ]] && GNUPGHOME=$g gpgconf --kill all 2>/dev/null; done; rm -rf "$TMPDIR"' EXIT
exec < /dev/null
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
# None of the machine's own git settings: a developer's commit.gpgsign would sign the fixtures with a real key.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
newkey() { # keyring, name: prints the fingerprint
  mkdir -m 700 "$1"
  GNUPGHOME=$1 gpg --batch --quiet --pinentry-mode loopback --passphrase '' --quick-gen-key "$2 <$2@twes.test>" ed25519 sign never 2>/dev/null
  GNUPGHOME=$1 gpg --batch --with-colons --list-secret-keys | awk -F: '$1 == "fpr" { print $10; exit }'
}
DEV=$(newkey "$TMPDIR/dev-gnupg" release) OTHER=$(newkey "$TMPDIR/other-gnupg" stranger)
REAL_DOCKER=$(command -v docker) || { echo "docker is needed: compose merges the release's files here"; exit 1; }
export REAL_DOCKER
digest() { printf '%s' "$1" | sha256sum | cut -c1-64; }

mkdir "$TMPDIR/bin"
cat > "$TMPDIR/bin/docker" <<'EOF'
#!/usr/bin/env bash
echo "docker $*" >> "$CALLS"
case "$1 ${2:-}" in
  "pull "*) [[ "${NO_IMAGE:-}" != yes ]] || { echo "manifest unknown" >&2; exit 1; }
    ref=${2%@*}; [[ "$ref" == "$2" ]] || { echo "Digest: ${2#*@}"; exit 0; }
    echo "Digest: sha256:$(printf '%s' "${ref%:sha-*}" | sha256sum | cut -c1-64)"; exit 0 ;;
  "image inspect") echo "${BUILT_FROM:-$COMMIT}"; exit 0 ;;
  "volume ls") cat "$LEFT" 2>/dev/null; exit 0 ;;
  "volume rm") : > "$LEFT"; exit 0 ;;
  "ps -aq") exit 0 ;;
  "run --rm") # rehearse.php, on its input
    while [[ $# -gt 0 && "$1" != --entrypoint ]]; do shift; done
    shift 3; exec php "$@" ;;
esac
[[ "$1 $2 $3" == "compose -p twes-rehearsal" ]] || { echo "the stand-in answers no docker $*" >&2; exit 9; }
case " $* " in
  *" config "*) env > "$TMPDIR/compose.env"; "$REAL_DOCKER" "$@" > "$TMPDIR/merged.json" || exit; cat "$TMPDIR/merged.json" ;;
  # First: the script it runs names every other step.
  *" sign-in "*) cmp -s - "$TMPDIR/seeded" || echo 'another password'; printf '%s' "${SIGN_IN:-}" ;;
  *" down "*) ;;
  *" info "*) two='[{"backup":[{"label":"20261220-010000F","info":{"size":9}},{"label":"20261221-010000F","info":{"size":1000}}]}]'; echo "${BACKUPS-$two}" ;;
  *" df "*) printf 'Avail\n%s\n' "${ROOM:-1250}" ;;
  *" restore gosu "*) exit "${RESTORE:-0}" ;;
  *" up "*" postgres "*) echo data > "$LEFT" ;;
  *"pg_is_in_recovery"*) echo "${REPLAY:-ready}" ;;
  *"SHOW archive_mode"*) echo "${ARCHIVE:-off}" ;;
  *" migrate "*) echo 'Migrating up'; [[ -z "${MIGRATE:-}" ]] || { echo "SQLSTATE[23514]: Check violation: 7 ERROR:  $MIGRATE"; exit 1; } ;;
  *"convalidated"*) printf '%s\n' ${UNCHECKED:+"ALTER TABLE sale VALIDATE CONSTRAINT $UNCHECKED"} ;;
  *"VALIDATE CONSTRAINT"*) [[ -z "${BREAKS:-}" ]] || { echo "ERROR:  $BREAKS" >&2; exit 1; } ;;
  *" --wait api "*) exit "${START:-0}" ;;
  *"var/start-steps"*) printf '%s' "${STEPS:-}" ;;
  *"app:data:check"*) echo "${DATA:-Nothing found.}"; exit "${DATA_EXIT:-0}" ;;
  *"app:invoices:verify-chain"*) echo "${CHAIN:-every chain verifies}"; exit "${CHAIN_EXIT:-0}" ;;
  *"app:seed"*) cat > "$TMPDIR/seeded" ;;
  *" logs "*) echo 'the log' ;;
  *) echo "the stand-in answers no $*" >&2; exit 9 ;;
esac
EOF
chmod +x "$TMPDIR/bin/docker"

# A shop: a checkout with the release it runs and a signed commit beyond it, its values, its record and the pinned key.
# EDIT: a sed over the candidate's compose.release.yaml; BY: whose key signs it.
fixture() {
  local d; d=$(mktemp -d "$TMPDIR/shop.XXXXXX")
  mkdir -p "$d/repo/scripts" "$d/etc/releases" "$d/etc/state"
  cp "$ROOT"/compose*.yaml "$d/repo/"; cp -r "$ROOT/infra" "$d/repo/"
  mkdir -p "$d/repo/scripts/onprem" "$d/repo/scripts/lib"
  cp "$ROOT/scripts/onprem/twes" "$d/repo/scripts/onprem/"; cp -r "$ROOT/scripts/onprem/lib" "$d/repo/scripts/onprem/"
  git -C "$d/repo" init -q -b master; git -C "$d/repo" add -A; git -C "$d/repo" commit -qm one
  git -C "$d/repo" remote add origin "$d/repo"
  local running; running=$(git -C "$d/repo" rev-parse HEAD)
  if [[ -n "${EDIT:-}" ]]; then sed -i "$EDIT" "$d/repo/compose.release.yaml"; git -C "$d/repo" add -A; fi
  if [[ "${BY:-dev}" == dev ]]; then GNUPGHOME=$TMPDIR/dev-gnupg git -C "$d/repo" -c user.signingkey="$DEV" commit -S --allow-empty -qm two
  else GNUPGHOME=$TMPDIR/other-gnupg git -C "$d/repo" -c user.signingkey="$OTHER" commit -S --allow-empty -qm two; fi
  echo "2026-12-20T10:00:00Z deployed $running v2026.12.20.1" > "$d/etc/releases/history"
  echo "TWES_API_IMAGE=ghcr.io/x/twes-in-api@sha256:$(digest running)" > "$d/etc/releases/$running.env"
  printf '%s\n' LAN_HOST=192.168.1.20 MAILER_DSN=smtp://shop:secret@smtp.test:587 MAILER_SENDER=shop@shop.test POSTGRES_PASSWORD=p \
    POSTGRES_APP_PASSWORD=a APP_SECRET=s APP_MFA_KEY=k REALTIME_TOKEN_KEY=t REALTIME_API_KEY=r BACKUP_DATABASE_PASSPHRASE=d \
    TWES_INSTALL=onprem BACKUP_FILES_PASSPHRASE=f MONITOR_TOKEN=m MONITOR_HEARTBEAT_TOKEN=h MONITOR_URL=https://monitor.test TAILNET_HOST=shop.ts.net > "$d/etc/install.env"
  mkdir -m 700 "$d/etc/release-keys"
  GNUPGHOME=$TMPDIR/dev-gnupg gpg --batch --armor --export "$DEV" | GNUPGHOME=$d/etc/release-keys gpg --batch --quiet --import 2>/dev/null
  echo "$d"
}
rehearse() { # shop, release or commit (HEAD by default), then what the stand-in answers
  local d=$1 asked=${2:-}; shift; shift || true
  local head; head=$(git -C "$d/repo" rev-parse HEAD)
  env "$@" CALLS="$d/calls" LEFT="$d/left" COMMIT="$head" PATH="$TMPDIR/bin:$PATH" TWES_VALUES="$d/etc/install.env" TWES_REPLAY_BEAT=0 TWES_REPLAY_TRIES=3 \
    bash "$d/repo/scripts/onprem/twes" rehearse "${asked:-$head}" 2>&1
}
proof() { echo "$1/etc/rehearsals/$(git -C "$1/repo" rev-parse 'HEAD^{tree}').ok"; }
# A red run: what it says, and no proof left, not even the one an earlier run wrote.
red() { # name, what it must say, then the stand-in's answers
  local name=$1 want=$2 out code=0; shift 2
  mkdir -p "$shop/etc/rehearsals"; echo earlier > "$(proof "$shop")"
  out=$(rehearse "$shop" "" "$@") || code=$?
  check "$name" "$code" 1 "$out" "$want"
  [[ ! -e "$(proof "$shop")" ]]; check "  and no proof is left" $? 0 "$out" ""
}

shop=$(fixture); head=$(git -C "$shop/repo" rev-parse HEAD)
before=$(cat "$shop/etc/install.env" "$shop/etc/releases/history")
out=$(rehearse "$shop"); check "a signed commit whose copy reads well is rehearsed" $? 0 "$out" "rehearse: OK: $head runs on the shop's data (the backup 20261221-010000F)"
said=$(cat "$(proof "$shop")" 2>&1); check "  its proof names the commit" $? 0 "$said" "TWES_REVISION=$head"
for part in api web database; do
  check "  and the $part image by the digest docker gave" 0 0 "$said" "TWES_${part^^}_IMAGE=ghcr.io/x/twes-in-$part@sha256:$(digest "ghcr.io/x/twes-in-$part")"
done
check "  its images are the commit's own" 0 0 "$(cat "$shop/calls")" "docker pull ghcr.io/x/twes-in-web:sha-$head"
[[ "$before" == "$(cat "$shop/etc/install.env" "$shop/etc/releases/history")" ]]; check "  the shop's values and record are as they were" $? 0 "" ""
[[ ! -e "$shop/etc/rehearsal" ]]; check "  the clone and the copy of the values are gone" $? 0 "$(ls -R "$shop/etc")" ""
! grep '^docker compose' "$shop/calls" | grep -v '^docker compose -p twes-rehearsal '; check "  and the installation's own project was asked nothing" $? 0 "" ""
! grep -E ' (worker|demo-worker|import-worker|scheduler|backup|web|edge|gotenberg|centrifugo)( |$)' "$shop/calls"; check "  no worker, web tier or edge was started" $? 0 "" ""
last=$(grep '^docker compose' "$shop/calls" | tail -n 1); check "  the copy went last" 0 0 "$last" "down --volumes --remove-orphans"
given=$(cat "$TMPDIR/compose.env"); check "  no mail account was handed to it" 0 0 "$given" "MAILER_DSN=null://null"
check "  nor the monitor, nor the name outside" 0 0 "$(grep -cxE 'MONITOR_URL=|TAILNET_HOST=|PUBLIC_HOST=|SENTRY_DSN=' <<<"$given")" 4

GNUPGHOME=$TMPDIR/dev-gnupg git -C "$shop/repo" tag -s -u "$DEV" v2026.12.26.1 -m "twes-in

$(for part in api web database; do printf 'TWES_%s_IMAGE=ghcr.io/tagged/twes-in-%s@sha256:%064d\n' "${part^^}" "$part" 1; done)"
: > "$shop/calls"; out=$(rehearse "$shop" v2026.12.26.1); check "a release is rehearsed by its tag" $? 0 "$out" "rehearse: OK: v2026.12.26.1"
check "  its images by the digests the tag names" 0 0 "$(cat "$shop/calls")" "docker pull ghcr.io/tagged/twes-in-api@sha256:$(printf '%064d' 1)"

red "a migration the shop's rows refuse is red, and says which rule" 'check constraint "sale_amount" of relation "sale" is violated by some row' \
  MIGRATE='check constraint "sale_amount" of relation "sale" is violated by some row'
red "a rule its migrations left unchecked, that a row breaks, is red" 'rows of the shop break a rule its migrations left unchecked: ERROR: check constraint "sale_day"' \
  UNCHECKED=sale_day BREAKS='check constraint "sale_day" of relation "sale" is violated by some row'
out=$(rehearse "$shop" "" UNCHECKED=sale_day); check "  one every row keeps is not" $? 0 "$out" "rehearse: OK"
red "a release that does not start on the copy is red" "it does not start on the shop's data" START=1
red "a start step that failed is red" "steps of its start failed: tax-rates.failed" STEPS=tax-rates.failed
red "a finding of the data check is red" "the data check found something (exit 1)" DATA='Found: 2.' DATA_EXIT=1
red "  a data check that says nothing is red too" "the data check found something (exit 0)" DATA=' '
red "a chain that does not verify is red" "the issued documents' chains do not verify (exit 1)" CHAIN='FAC-2026-0007 is altered' CHAIN_EXIT=1
red "a sign-in refused is red" "nobody can sign in: signing in answered HTTP/1.1 500" SIGN_IN='signing in answered HTTP/1.1 500'
out=$(rehearse "$shop" "" DATA_EXIT=1 CHAIN_EXIT=1); check "two findings are both said" $? 1 "$out" "the data check"; check "  the second with the first" 0 0 "$out" "chains do not verify"

red "a backup that does not restore stops it" "the backup 20261221-010000F could not be restored" RESTORE=1
red "a replay standing still stops it" "never finished replaying" REPLAY=0/1
red "a copy that would archive stops it" "would archive over the shop's backups" ARCHIVE=on
red "no backup stops it" "there is no backup to rehearse on yet" 'BACKUPS=[{"backup":[]}]'
red "a list of backups it cannot read stops it" "the backups' list could not be read" 'BACKUPS=no list'
red "a disk a byte too small stops it" "the copy needs 1250 bytes, 1249 are free" ROOM=1249
out=$(rehearse "$shop" "" NO_IMAGE=yes); check "an image nobody published stops it" $? 1 "$out" "could not be fetched"
out=$(rehearse "$shop" "" BUILT_FROM=0123); check "an image built from another commit stops it" $? 1 "$out" "was built from 0123, not $head"

echo cut-short > "$shop/left"; : > "$shop/calls"; mkdir -p "$shop/etc/rehearsal/release"; echo old > "$shop/etc/rehearsal/release/old"
out=$(rehearse "$shop"); check "what a rehearsal cut short left goes at the next one's start" $? 0 "$out" "rehearse: OK"
first=$(grep -n 'volume rm' "$shop/calls" | head -n 1 | cut -d: -f1) pulled=$(grep -n ' pull ' "$shop/calls" | head -n 1 | cut -d: -f1)
[[ -n "$first" && "$first" -lt "$pulled" ]]; check "  before anything else" $? 0 "$first $pulled" ""
exec 5> "$shop/etc/state/rehearsal.lock"; flock 5
out=$(rehearse "$shop"); check "one at a time" $? 1 "$out" "another rehearsal is running"
exec 5>&-
echo x > "$shop/etc/state/hold"; out=$(rehearse "$shop"); check "an installation held is left alone" $? 1 "$out" "refused"; rm "$shop/etc/state/hold"
echo BACKUP_DIRECTORY="$shop/unplugged" >> "$shop/etc/install.env"
out=$(rehearse "$shop"); check "an unplugged drive's backups are not taken for none" $? 1 "$out" "unplugged is not there"
[[ ! -e "$shop/unplugged" ]]; check "  and its folder is not made" $? 0 "" ""
mkdir "$shop/unplugged"; out=$(rehearse "$shop"); check "  plugged in, its backups are read" $? 0 "$out" "rehearse: OK"
out=$(rehearse "$shop" master); check "neither a tag nor a commit is refused" $? 1 "$out" "is neither a release tag"
out=$(TWES_VALUES=$TMPDIR/none/install.env bash "$ROOT/scripts/onprem/twes" rehearse "$head" 2>&1); check "a computer with no installation has nothing to rehearse on" $? 1 "$out" "no values at"

mv "$shop/etc/releases/history" "$shop/history"; out=$(rehearse "$shop"); check "  nor one whose installation never started" $? 1 "$out" "no installation runs here"

shop=$(BY=other fixture); out=$(rehearse "$shop"); check "a commit another key signed never runs on the shop's data" $? 1 "$out" "is not signed by the release key pinned here"
! grep -q pull "$shop/calls"; check "  and nothing of it is fetched" $? 0 "$(cat "$shop/calls")" ""

# What a later release's own layers could open again: each stops it before anything of the release starts.
opened() { # name, what it must say, then the edit of the candidate's compose.release.yaml
  shop=$(EDIT="$3" fixture)
  red "$1" "$2"
  ! grep -E '^docker compose .* (up|run|exec) ' "$shop/calls"; check "  and nothing is started" $? 0 "$(cat "$shop/calls")" ""
}
opened "a network of the release's own leading outside stops it" "api: its network out leads outside" $'s/^  api:$/  api:\\n    networks: [out]/; $a networks: {out: {}}'
opened "a folder of the computer's a release may write stops it" "may write /srv/shop, which is not the rehearsal's" $'s/^  migrate:$/  migrate:\\n    volumes: ["\\/srv\\/shop:\\/srv"]/'
opened "the host's own network stops it" "migrate: runs on the network host" $'s/^  migrate:$/  migrate:\\n    network_mode: host\\n    networks: !reset null/'

# A port a later release publishes is closed by the rehearsal's own layer, and the trial goes on.
for service in postgres api; do
  shop=$(EDIT="s/^  $service:\$/  $service:\\n    ports: [\"127.0.0.1:59999:80\"]/" fixture)
  grep -q 59999 "$shop/repo/compose.release.yaml"; check "a release publishing a port of its $service" $? 0 "" ""
  out=$(rehearse "$shop"); check "  is rehearsed with it closed" $? 0 "$out" "rehearse: OK"
done

shop=$(fixture); rehearse "$shop" > /dev/null
# The guard alone, over what compose merged above, each opening put back by hand: its own layer closes these today.
guard() { php -r "$(sed 1d "$ROOT/scripts/onprem/lib/rehearse.php")" guard; }
out=$(guard < "$TMPDIR/merged.json"); check "the rehearsal as it is merged is closed" $? 0 "[$out]" "[]"
open() { # what it must say, jq's edit
  out=$(jq "$2" "$TMPDIR/merged.json" | guard); check "the guard says: $1" $? 0 "$out" "$1"
  [[ $(wc -l <<<"$out") -eq 1 ]]; check "  and that alone" $? 0 "$out" ""
}
open "postgres: publishes a port" '.services.postgres.ports = [{"target": 5432, "published": "5432"}]'
open "api: comes back by itself (restart: always)" '.services.api.restart = "always"'
open "restore: may write twes-in_backup-local, which is not the rehearsal's" '.services.restore.volumes[1].read_only = false'
open "postgres: archives what it writes" '.services.postgres.command = ["postgres", "-c", "archive_mode=on"]'
open "api: its network pdf leads outside" '.networks.pdf.internal = false'
open "migrate: this release has no such service" 'del(.services.migrate)'

echo "rehearse: $pass passed, $fail failed"
((fail == 0))
