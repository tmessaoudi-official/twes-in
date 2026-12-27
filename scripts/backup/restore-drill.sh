#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The restore drill (docs/SPEC.md § 7, 2026-10-12 00:23; docs/START.md § 13): the production images with the backup
# overlay, a stand-in bucket, and the whole round trip, from the bucket alone into empty volumes. Two demo companies are
# built first, as a visitor's « Essayer » builds them (issued invoices with their PDFs, stock, files), so the restores
# have something to lose. It backs the database up, writes a row, reads every company's figures (scripts/backup/figures.sql),
# notes the moment from the database's own clock, writes a second row and builds a third company, then restores twice:
#   to that moment       only the first row and the figures read before the moment come back (the target is honoured)
#   to the latest        both rows and the figures read last come back (the WAL after the base backup reached the bucket)
# On the second it starts the API, which must answer healthy, and runs the data check, which must find nothing; restic
# gives back the files volume, every file matching the sha256 its row records, and the nightly dump. Each step's time is printed.
# `local` drills a shop's backups instead (compose.backup-local.yaml, docs/START.md § 16): the repositories in a folder,
# copied off site to the stand-in bucket (compose.backup-offsite.yaml), the copy an update takes first restored by its
# label, and the latest restored after the folder itself is lost, from the off-site copy alone.
# `drive` drills that shop with its off-site copy on its Google Drive (compose.backup-drive.yaml), played by a folder
# behind the same rclone remote: the folder comes back from the Drive, then again from the copy the developer's machine
# pulled of it, the Drive emptied as whoever held the shop's computer could.
# Runs under the compose project `twes-drill` only, with volumes of its own, which it removes at the end: it never
# reaches a development stack, and refuses to run under any other project name.
# Usage: scripts/backup/restore-drill.sh [bucket|local|drive]   (make backup-drill [DRILL=local|drive]; CI's restore-drill workflow)
set -euo pipefail

PROJECT=twes-drill
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${COMPOSE_PROJECT_NAME:-$PROJECT}" == "$PROJECT" ]] || { echo "restore-drill: refuses COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME, it runs as $PROJECT only" >&2; exit 2; }
export COMPOSE_PROJECT_NAME=$PROJECT
mode=${1:-bucket}
case "$mode" in
  bucket) destination="$root/compose.backup-bucket.yaml" ;;
  local) destination="$root/compose.backup-local.yaml:$root/compose.backup-offsite.yaml" ;;
  drive) destination="$root/compose.backup-local.yaml:$root/compose.backup-drive.yaml" ;;
  *) echo "Usage: restore-drill.sh [bucket|local|drive]" >&2; exit 2 ;;
esac
export COMPOSE_FILE="$root/compose.yaml:$root/compose.prod.yaml:$root/compose.backup.yaml:$destination:$root/scripts/backup/drill.compose.yaml"
if [[ "$mode" == drive ]]; then COMPOSE_FILE+=":$root/scripts/backup/drill-drive.compose.yaml"; fi
# The agent proxy's CA, as the Makefile adds it: only where CCS_EXTRA_CA_FILE names a file (scripts/gates/build-extra-ca.sh).
if [[ -n "${CCS_EXTRA_CA_FILE:-}" && -f "$CCS_EXTRA_CA_FILE" ]]; then COMPOSE_FILE+=":$root/compose.extra-ca.yaml"; fi
export COMPOSE_PROFILES=
DRILL_DIR=$(mktemp -d); export DRILL_DIR
VOLUMES=(twes-drill-pg-a twes-drill-pg-t twes-drill-pg-b twes-drill-pg-u)
# A shop's folder as a host path, as on a second disk: the services write it as their own users, so it is emptied
# through one of them before the run's directory goes.
export BACKUP_DIRECTORY=$DRILL_DIR/backup
mkdir -p "$BACKUP_DIRECTORY" "$DRILL_DIR/drive" "$DRILL_DIR/pulled"

started=$(date +%s); step_started=$started
step() { local now; now=$(date +%s); printf 'restore-drill: %-58s %4ss\n' "$1" "$((now - step_started))"; step_started=$now; }
fail() { echo "restore-drill: FAIL — $*" >&2; exit 1; }
dc() { (cd "$root" && docker compose "$@"); }
# psql against whichever server the compose postgres service runs now.
sql() { dc exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -tAc "$1"; }
# Every company's figures, as figures.sql reads them, from the server the given command reaches.
figures_of() { "$@" -v ON_ERROR_STOP=1 -tA -f - < "$root/scripts/backup/figures.sql"; }
figures() { figures_of dc exec -T postgres psql -U twes -d twes; }
same_figures() { # what was read before, what the restore holds, where
  [[ "$2" == "$1" ]] || fail "restored $3, the figures differ (< before, > restored):
$(diff <(printf '%s\n' "$1") <(printf '%s\n' "$2"))"
}
# A visitor's « Essayer » on the API, which hands them the ready Tunisian demo company and has the pool build what
# replaces it; says the HTTP status. The header and origin are what the browser sends.
demo_entry() {
  dc exec -T api php -r '$c = stream_context_create(["http" => ["method" => "POST", "ignore_errors" => true, "content" => "{\"country\":\"TN\"}",
    "header" => "content-type: application/json\r\ncsrf-token: restore-drill-0123456789abcdef01234567\r\norigin: http://localhost\r\n"]]);
    file_get_contents("http://localhost/api/auth/demo", false, $c); echo explode(" ", $http_response_header[0])[1];'
}
# The workers have built every sandbox queued and handled every message due: what the demo wrote is all in. A message
# set aside as failed is a build that did not finish, which fails the drill.
settled() {
  local waited=0
  until [[ "$(sql "SELECT (SELECT count(*) FROM demo_sandbox WHERE state IN ('queued', 'building')) + (SELECT count(*) FROM messenger_messages WHERE queue_name <> 'failed' AND available_at <= now())")" == 0 ]]; do
    ((waited < 300)) || fail "the demo companies were not built in 300 s"
    sleep 2; waited=$((waited + 2))
  done
  [[ "$(sql "SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'")" == 0 ]] || fail "a message failed while the demo companies were built"
  [[ "$(sql "SELECT count(*) FROM demo_sandbox WHERE state = 'ready'")" == 2 ]] || fail "the demo pool holds no ready company per country"
}

# A folder of the run's emptied by root in the backup image, which wrote it; the stack's containers are gone by then.
empty_folder() { # the folder, the shop's own when none is named
  docker run --rm -v "${1:-$BACKUP_DIRECTORY}:/emptied" --entrypoint sh twes-in-postgres-backup -c 'rm -rf /emptied/* /emptied/.[!.]*'
}

cleanup() {
  local status=$?
  if ((status != 0)); then dc logs --no-color --tail 80 s3 postgres backup api migrate 2>/dev/null || true; fi
  dc --profile restore down --volumes --remove-orphans >/dev/null 2>&1 || true
  docker volume rm "${VOLUMES[@]}" >/dev/null 2>&1 || true
  if [[ "$mode" != bucket ]]; then empty_folder >/dev/null 2>&1 || true; fi
  if [[ "$mode" == drive ]]; then empty_folder "$DRILL_DIR/drive" >/dev/null 2>&1 || true; empty_folder "$DRILL_DIR/pulled" >/dev/null 2>&1 || true; fi
  rm -rf "$DRILL_DIR"
  exit "$status"
}
trap cleanup EXIT

# This instance's own keys, never the development ones (production refuses those), and the bucket's.
random() { head -c "$1" /dev/urandom | base64 | tr -d '\n/+=' | head -c "$2"; }
export APP_SECRET=$(random 48 48) REALTIME_TOKEN_KEY=$(random 48 48) REALTIME_API_KEY=$(random 48 48)
export APP_MFA_KEY=$(head -c 32 /dev/urandom | base64) POSTGRES_PASSWORD=$(random 48 40) POSTGRES_APP_PASSWORD=$(random 48 40)
# Development's mail catcher, as the secret a relay's address would be.
export MAILER_DSN=smtp://mailpit:1025
export BACKUP_S3_ENDPOINT=s3 BACKUP_S3_PORT=8333 BACKUP_S3_BUCKET=twes-backups BACKUP_S3_REGION=us-east-1 BACKUP_S3_URI_STYLE=path
export BACKUP_S3_KEY=drill$(random 24 12) BACKUP_S3_SECRET=$(random 48 32)
# A Drive's, which its stand-in never reads: the layer requires each.
export BACKUP_DRIVE_CLIENT_ID=drill.apps.invalid BACKUP_DRIVE_CLIENT_SECRET=drill BACKUP_DRIVE_TOKEN=1//drill BACKUP_DRIVE_FOLDER=twes-in-drill
export BACKUP_DATABASE_PASSPHRASE=$(random 48 40) BACKUP_FILES_PASSPHRASE=$(random 48 40)
export DRILL_PG_DATA=twes-drill-pg-a

# shellcheck source=scripts/backup/stand-in-bucket.sh
source "$root/scripts/backup/stand-in-bucket.sh"
stand_in_bucket_keys
step "images built, keys and certificate made"

if [[ "$mode" != drive ]]; then stand_in_bucket_up; fi
dc up -d --build --wait postgres gotenberg api backup worker demo-worker import-worker centrifugo mailpit
step "stack up: production api and workers, archiving database, backup service ready"

[[ "$(demo_entry)" == 503 ]] || fail "the first demo visitor was let in before any demo company was built"
settled
[[ "$(sql "SELECT (SELECT count(*) FROM invoice WHERE issued_at IS NOT NULL) > 0 AND (SELECT count(*) FROM stock_movement) > 0 AND (SELECT count(*) FROM file) > 0")" == t ]] \
  || fail "the demo companies hold no issued invoice, stock movement or file: comparing figures would prove nothing"
# Stopped while figures are read: nothing writes them then but the drill.
dc stop worker demo-worker import-worker >/dev/null
step "two demo companies built: issued invoices, PDFs, stock"

if [[ "$mode" != bucket ]]; then
  # A shop's schedule (twes-backup due) on a new install: nothing done yet, so it takes the full backup, the copy, the
  # read-back and the month's restore check by itself, each under the lock and written down in the outcome volume, and
  # the next run finds nothing due. The check's promoted copy must leave no timeline in the folder: the restores below
  # follow the newest one they find there.
  # Its restore check serves the copy it restored, and the drill does what a shop's twes tick does: the application's
  # data check run on it from the api, as the application's own role over the compose network, its word told back.
  dc exec -T backup twes-backup due < /dev/null &
  due_run=$!
  for _ in $(seq 1800); do
    dc exec -T backup test -e /var/lib/twes-backup/outcome/restore-check.serving < /dev/null && break
    kill -0 "$due_run" 2> /dev/null || fail "due ended before its restore check served the copy"
    sleep 1
  done
  copy_said=$(dc exec -T -e "DATABASE_URL_TEMPLATE=postgresql://twes_app:{postgres_app_password}@backup:5499/twes?serverVersion=18&charset=utf8" \
    api bin/console app:data:check --restored-copy --no-interaction < /dev/null 2>&1) || fail "the data check on the restored copy failed: $copy_said"
  [[ "$copy_said" == *"Nothing found."* ]] || fail "the data check on the restored copy said: $copy_said"
  dc exec -T backup twes-backup served clean < /dev/null
  wait "$due_run" || fail "due failed"
  dc exec -T backup grep -q ' ok clean' /var/lib/twes-backup/outcome/restore-check-data < /dev/null \
    || fail "the restore check wrote down no clean data check of its copy"
  for done_step in full archive-check copy verify restore-check; do
    dc exec -T backup test -s "/var/lib/twes-backup/outcome/$done_step.ok" || fail "due wrote down no success for $done_step"
  done
  # The off-site copy is made in that run, so its first read-back falls due in the next, and nothing in the one after.
  dc exec -T backup twes-backup due < /dev/null
  dc exec -T backup test -s /var/lib/twes-backup/outcome/offsite-check.ok || fail "the run after the first off-site copy read none of it back"
  again=$(dc exec -T backup twes-backup due 2>&1)
  [[ -z "$again" ]] || fail "due ran again what it had just done: $again"
  dc exec -T backup test ! -e /var/lib/twes-backup/restore-check || fail "the restore check left its folder behind"
  step "due on a new shop: full backup, copy, read-back, restore check with the data check on its copy, each written down"
else
  dc exec -T backup twes-backup full
  step "full base backup"
fi
# The first segments were pushed before the stanza existed, and their failed asynchronous pushes once made postgres, then
# PID 1, cut every connection (scripts/gates/compose-init.sh): the server archived all of that without one reset.
server_log=$(dc logs --no-color postgres 2>&1) || fail "postgres's log could not be read: $(tail -n 3 <<<"$server_log")"
[[ "$server_log" == *"database system is ready to accept connections"* ]] || fail "postgres's log holds no start of the server: its resets cannot be counted in it"
resets=$(grep -c 'terminating any other active server processes' <<<"$server_log") || true  # none counted is grep's exit 1
[[ "$resets" == 0 ]] || fail "postgres reset every connection $resets time(s) while archiving: does it still run under an init?"
step "archiving cut no connection"

# What a pilot writes after last night's backup: it must come back from the WAL alone.
sql "CREATE TABLE restore_drill (n int PRIMARY KEY); INSERT INTO restore_drill VALUES (1)" >/dev/null
before=$(figures)
sleep 2
target=$(sql "SELECT now()")
sleep 2
sql "INSERT INTO restore_drill VALUES (2)" >/dev/null
# A visitor takes the Tunisian company and the pool builds its replacement: a whole company after the moment.
[[ "$(demo_entry)" == 200 ]] || fail "the second demo visitor was not let in"
dc up -d --wait worker demo-worker import-worker >/dev/null
settled
dc stop worker demo-worker import-worker >/dev/null
after=$(figures)
[[ "$after" != "$before" ]] || fail "the figures did not move after $target: a restore to it could not be told from the latest"
sql "SELECT pg_switch_wal()" >/dev/null
dc exec -T backup twes-secrets gosu postgres pgbackrest --stanza=twes check >/dev/null
# The nightly differential over Sunday's full: the latest restore goes through both, then the WAL after them.
dc exec -T backup twes-backup diff
step "rows and a demo company written either side of $target, WAL archived"

if [[ "$mode" != bucket ]]; then
  # What an update takes first (scripts/onprem/twes): the label it names is what a restore goes back to.
  label=$(dc exec -T backup twes-backup before-update | sed -n 's/.*before-update: //p')
  [[ "$label" =~ ^[0-9]{8}-[0-9]{6}F(_[0-9]{8}-[0-9]{6}[DI])?$ ]] || fail "the copy before an update named no backup: [$label]"
  sql "INSERT INTO restore_drill VALUES (3)" >/dev/null
  step "the copy before an update made: $label; a third row written after it"
fi

# Every file the drill writes comes before the copy: a restore to the latest gives the database back to its last WAL
# but the files only as the last copy held them.
dc exec -T api sh -c 'head -c 65536 /dev/urandom > /app/var/files/restore-drill.bin && sha256sum /app/var/files/restore-drill.bin' > "$DRILL_DIR/files.sha256"
dc exec -T backup twes-backup copy
# What the weekly check runs: the database's repository read back whole, and the files' (a bucket's, one part in four).
dc exec -T backup twes-backup verify
if [[ "$mode" != bucket ]]; then
  sql "SELECT pg_switch_wal()" >/dev/null
  dc exec -T backup twes-secrets gosu postgres pgbackrest --stanza=twes check >/dev/null
  dc exec -T backup twes-backup offsite
fi
# The year's archive, in a repository of its own: made once, both halves under the year, and never pruned as the copy is.
dc exec -T backup twes-backup yearly
dc exec -T backup twes-backup yearly
yearly=$(dc exec -T backup printenv YEARLY_REPOSITORY)
dc exec -T backup twes-secrets restic -r "$yearly" --no-lock snapshots --json --tag "yearly,$(date -u +%Y)" > "$DRILL_DIR/yearly.json" || fail "the yearly archive could not be listed"
[[ "$(grep -o '"short_id"' "$DRILL_DIR/yearly.json" | wc -l)" == 2 ]] || fail "the year's archive is not one dump and one copy of the files: $(cat "$DRILL_DIR/yearly.json")"
dc exec -T backup twes-secrets restic -r "$yearly" --no-lock dump --path /twes.dump latest /twes.dump > "$DRILL_DIR/yearly.dump" || fail "restic gave back no yearly dump"
dc exec -T backup pg_restore --list < "$DRILL_DIR/yearly.dump" > "$DRILL_DIR/yearly.list" || fail "the yearly dump cannot be read back"
# Made at the first run, before the drill's own table: the invoices are what ten years are kept for.
grep -q "TABLE DATA public invoice_line " "$DRILL_DIR/yearly.list" || fail "the yearly dump does not hold the invoices"
if said=$(dc exec -T -e OFFSITE_REPOSITORY="$yearly" -e AWS_ACCESS_KEY_ID=the-computers-own -e OFFSITE_PRUNE_KEY="$BACKUP_S3_KEY" \
  -e OFFSITE_PRUNE_SECRET="$BACKUP_S3_SECRET" -e OFFSITE_PRUNE_DRIVE=yes backup twes-backup prune-offsite < /dev/null 2>&1); then
  fail "a fourteen days' prune ran on the yearly archives: $said"
fi
[[ "$said" == *"holds the yearly archives"* ]] || fail "the fourteen days' prune of the yearly archives failed for another reason: $said"
step "the year's archive made once, read back, its prune at fourteen days refused"
# The file changes after the copy, so only a restore can bring the written bytes back.
dc exec -T api sh -c 'head -c 65536 /dev/urandom > /app/var/files/restore-drill.bin'
step "nightly dump and files copied, both repositories verified"

if [[ "$mode" != bucket ]]; then
  # The same step on a copy of the folder with four bytes changed in one file, its size kept, as a failing disk does, or
  # one file gone: it must fail each time, or the week's read-back proves nothing. Outcomes of its own, and a lock.
  damaged() { # what is damaged, the step that must find it, the words it must say, the shell line doing the damage
    dc exec -T backup sh -c "rm -rf /tmp/damaged /tmp/damaged.outcome && cp -a /backup /tmp/damaged && cd /tmp/damaged && $4" < /dev/null \
      || fail "$1 could not be damaged on the copy"
    local said
    if said=$(dc exec -T -e PGBACKREST_REPO1_PATH=/tmp/damaged/pgbackrest -e RESTIC_REPOSITORY=/tmp/damaged/restic \
      -e OUTCOME_DIRECTORY=/tmp/damaged.outcome backup twes-backup "$2" < /dev/null 2>&1) && [[ "$2" == verify ]]; then
      fail "twes-backup verify passed with $1: $said"
    fi
    [[ "$said" == *"$3"* ]] || fail "twes-backup $2 did not name $1: $said"
  }
  change='chmod u+w "$f" && printf "\\377\\000\\377\\000" | dd of="$f" bs=1 seek=$(($(stat -c %s "$f") / 2)) conv=notrunc 2> /dev/null'
  damaged "a damaged file of a base backup" verify "the database's repository is damaged" \
    "f=\$(find pgbackrest/backup/twes/*F/pg_data/base -type f -size +10k | sed -n 1p) && $change"
  damaged "a damaged segment of the archive" verify "the database's repository is damaged" \
    "f=\$(find pgbackrest/archive/twes -name '*.zst' | sort | sed -n 2p) && $change"
  damaged "a damaged pack of the files" verify "the files' repository is damaged" \
    "f=\$(ls -S restic/data/*/* | sed -n 1p) && $change"
  # An early one, which every base backup but the first is past: the step would otherwise take one, into the copy.
  damaged "a segment missing from the archive" archive-check "the archive misses the changes written between" \
    "f=\$(find pgbackrest/archive/twes -name '*.zst' | sort | sed -n 2p) && rm \"\$f\""
  dc exec -T backup rm -rf /tmp/damaged /tmp/damaged.outcome < /dev/null
  step "a damaged backup, segment and pack, and a missing segment: each found on a copy"
fi

dc stop api backup postgres >/dev/null
# The overlay's restore service, as docs/START.md § 13 runs it, into a database volume nothing has written to, as on a
# new machine: the server's data is never deleted here.
restore_into() {
  local volume=$1; shift
  DRILL_PG_DATA=$volume dc run --rm --no-deps -T restore gosu postgres pgbackrest --stanza=twes --spool-path=/tmp "$@" restore >/dev/null
}
# A restored server answers pg_isready, and so its healthcheck, while it still replays WAL towards its target (hot
# standby): what it holds is read once it has promoted, never at its first answer. Says how long that took past the answer.
promoted() { # a command that runs psql's arguments against the restored server
  local waited=0
  until [[ "$("$@" -tAc 'SELECT pg_is_in_recovery()')" == f ]]; do
    ((waited < 120)) || fail "the restored server never left recovery"
    sleep 1; waited=$((waited + 1))
  done
  echo "restore-drill: promoted ${waited}s after it first answered" >&2
}
rows_in() {
  DRILL_PG_DATA=$1 dc up -d --wait postgres >/dev/null
  promoted dc exec -T postgres psql -U twes -d twes
  sql "SELECT coalesce(string_agg(n::text, ',' ORDER BY n), '') FROM restore_drill"
}

restore_into twes-drill-pg-t --type=time "--target=$target" --target-action=promote
# Read with archiving off: promoted, it starts a timeline of its own, which must never reach the bucket the next restore
# reads, since a restore follows the newest timeline it finds there.
DRILL_PG_DATA=twes-drill-pg-t dc run -d --no-deps --name twes-drill-pitr postgres postgres -c archive_mode=off >/dev/null
for _ in $(seq 1 60); do docker exec twes-drill-pitr pg_isready -q -U twes -d twes 2>/dev/null && break; sleep 1; done
promoted docker exec twes-drill-pitr psql -U twes -d twes
if ! got=$(docker exec twes-drill-pitr psql -U twes -d twes -v ON_ERROR_STOP=1 -tAc "SELECT coalesce(string_agg(n::text, ',' ORDER BY n), '') FROM restore_drill"); then
  docker logs twes-drill-pitr 2>&1 | tail -n 40
  docker rm -f twes-drill-pitr >/dev/null
  fail "the server restored to $target could not be read"
fi
got_figures=$(figures_of docker exec -i twes-drill-pitr psql -U twes -d twes)
docker rm -f twes-drill-pitr >/dev/null
[[ "$got" == "1" ]] || fail "restored to $target, the table holds [$got], wanted [1]"
same_figures "$before" "$got_figures" "to $target"
step "restored to the moment between the rows: [1], the figures read before it"

latest=1,2
if [[ "$mode" != bucket ]]; then
  latest=1,2,3
  restore_into twes-drill-pg-u "--set=$label" --type=immediate --target-action=promote
  DRILL_PG_DATA=twes-drill-pg-u dc run -d --no-deps --name twes-drill-update postgres postgres -c archive_mode=off >/dev/null
  for _ in $(seq 1 60); do docker exec twes-drill-update pg_isready -q -U twes -d twes 2>/dev/null && break; sleep 1; done
  promoted docker exec twes-drill-update psql -U twes -d twes
  got=$(docker exec twes-drill-update psql -U twes -d twes -v ON_ERROR_STOP=1 -tAc "SELECT coalesce(string_agg(n::text, ',' ORDER BY n), '') FROM restore_drill")
  got_figures=$(figures_of docker exec -i twes-drill-update psql -U twes -d twes)
  docker rm -f twes-drill-update >/dev/null
  [[ "$got" == "1,2" ]] || fail "restored to the copy before an update, the table holds [$got], wanted [1,2]"
  same_figures "$after" "$got_figures" "to the copy before an update"
  step "restored to the copy taken before an update: [1,2]"

  # The machine's folder is lost: it comes back from the off-site copy alone, then the database from it.
  empty_folder
  # The new computer starts on an empty database with this bucket among its values: a copy of its folder would be the
  # latest there, and the next line would bring the empty shop back.
  if said=$(dc run --rm --no-deps -T -e OUTCOME_DIRECTORY=/tmp/none restore twes-backup offsite < /dev/null 2>&1); then
    fail "an empty folder was copied over the off-site copy: $said"
  fi
  [[ "$said" == *"nothing copied"* ]] || fail "the off-site copy of an empty folder failed for another reason: $said"
  said=$(dc run --rm --no-deps -T -e OUTCOME_DIRECTORY=/tmp/none restore twes-backup bring-back < /dev/null 2>&1) \
    || fail "the folder did not come back from the off-site copy: $said"
  step "the lost folder brought back from the off-site copy"
fi
if [[ "$mode" == drive ]]; then
  # Whoever holds the shop's computer can empty its Drive too: what the developer's machine pulled before stays, and
  # opens the same way.
  dc run --rm --no-deps -T -e OUTCOME_DIRECTORY=/tmp/none restore twes-backup pull-drive < /dev/null || fail "the Drive was not pulled"
  empty_folder; empty_folder "$DRILL_DIR/drive"
  if said=$(dc run --rm --no-deps -T -e OUTCOME_DIRECTORY=/tmp/none restore twes-backup pull-drive < /dev/null 2>&1); then
    fail "an emptied Drive was pulled as if nothing had happened: $said"
  fi
  said=$(dc run --rm --no-deps -T -e OUTCOME_DIRECTORY=/tmp/none -e OFFSITE_REPOSITORY=/copy/offsite restore twes-backup bring-back < /dev/null 2>&1) \
    || fail "the folder did not come back from the developer's copy of the Drive: $said"
  step "the Drive pulled, then emptied with the folder: the folder brought back from the pulled copy"
fi
restore_into twes-drill-pg-b --type=default
got=$(rows_in twes-drill-pg-b)
[[ "$got" == "$latest" ]] || fail "restored to the latest, the table holds [$got], wanted [$latest]"
same_figures "$after" "$(figures)" "to the latest"
step "restored to the latest: [$latest], the figures read last"

# The files as docs/START.md § 13 brings them back, over the volume the api reads, before the api starts on it.
DRILL_PG_DATA=twes-drill-pg-b dc run --rm --no-deps -T restore twes-backup restore-files >/dev/null || fail "the files did not come back"
DRILL_PG_DATA=twes-drill-pg-b dc up -d --wait api >/dev/null
dc exec -T api php -r 'exit(str_contains((string) file_get_contents("http://localhost/api/health"), "\"status\":\"ok\"") ? 0 : 1);' \
  || fail "the API on the restored database is not healthy"
dc exec -T api php bin/console app:data:check --no-interaction || fail "the data check found something in the restored database"
step "API healthy and data check clean on the restored database"

dc exec -T api sha256sum /app/var/files/restore-drill.bin > "$DRILL_DIR/back.sha256" || fail "restic gave back no files volume"
[[ "$(cut -d' ' -f1 "$DRILL_DIR/files.sha256")" == "$(cut -d' ' -f1 "$DRILL_DIR/back.sha256")" ]] || fail "the file restic gave back differs from the one copied"
# Every file the restored database names, back with the bytes its row records.
sql "SELECT sha256 || '  ' || storage_key FROM file ORDER BY storage_key" > "$DRILL_DIR/files.recorded"
dc exec -T api sh -c 'cd /app/var/files && sha256sum --check --quiet' < "$DRILL_DIR/files.recorded" \
  || fail "a file the restored database names is missing or differs from the sha256 its row records"
DRILL_PG_DATA=twes-drill-pg-b dc up -d --wait backup >/dev/null
# Under the steps' lock (twes-backup's BACKUP_LOCK): the service just started prepares its repositories, and its half-hourly
# schedule may start a step whose prune takes restic's repository for itself.
dc exec -T backup flock /tmp/twes-backup.lock twes-secrets restic dump --host twes --path /twes.dump --no-lock latest /twes.dump > "$DRILL_DIR/back.dump" \
  || fail "restic gave back no nightly dump"
dc exec -T backup pg_restore --list < "$DRILL_DIR/back.dump" > "$DRILL_DIR/back.list" || fail "the nightly dump cannot be read back"
grep -q "TABLE DATA public restore_drill" "$DRILL_DIR/back.list" || fail "the nightly dump does not hold the database"
# In plain it holds every invoice: it goes from the database straight into restic, and no file of it stays beside the backups.
left=$(dc exec -T backup ls -A /var/lib/twes-backup/dump) || fail "the volume of the plain dumps could not be read"
[[ -z "$left" ]] || fail "a plain dump lies on the disk beside the encrypted backups: $left"
step "files ($(wc -l < "$DRILL_DIR/files.recorded") named) and nightly dump restored from restic, identical"

if [[ "$mode" != bucket ]]; then whence="the off-site copy alone"; else whence="the bucket alone"; fi
if [[ "$mode" == drive ]]; then whence="the pulled copy of the Drive alone"; fi
printf 'restore-drill: OK (%s) — restored from %s in %ss in all\n' "$mode" "$whence" "$(($(date +%s) - started))"
