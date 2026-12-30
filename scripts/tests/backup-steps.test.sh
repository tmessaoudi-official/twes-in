#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The backup command's steps a shop relies on (infra/postgres/backup/twes-backup): its folder made for the database's
# user, the off-site copy that is off until switched on, and the copy taken before an update, which names what a
# restore would go back to. Its tools are stand-ins that write down how they were called.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/infra/postgres/backup/twes-backup
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

# Each tool appends its own line to calls; pgbackrest answers `info` with INFO_JSON, restic fails when told to and,
# with RESTIC_SHOW_KEY, writes down the bucket key it ran under. A backup asked for JSON names its snapshot (5a1, 5a2…
# by the backups made so far), one of a command's output runs it and keeps nothing when it fails, as 0.18.0 does; `ls`
# lists what SNAP_HOLDS_<n> says the n-th listing holds, else SNAP_HOLDS; pg_restore reads the dump's file table as
# holding DUMP_KEYS.
mkdir -p "$TMPDIR/bin"
cat > "$TMPDIR/bin/gosu" <<'EOF'
#!/usr/bin/env bash
shift
exec "$@"
EOF
cat > "$TMPDIR/bin/pgbackrest" <<'EOF'
#!/usr/bin/env bash
echo "pgbackrest $*" >> "$TMPDIR/calls"
# CLOCK_REFUSES: the types of backup whose label would come before one a clock running ahead gave. 2.60.1 answers 106, and
# (observed) a differential dated ahead refuses the next of its own set and not a full one, a full one only a full one.
for type in ${CLOCK_REFUSES:-}; do
  [[ " $* " != *" --type=$type "* || " $* " != *" backup "* ]] || { echo "ERROR: [106]: new backup label is not later than latest backup label" >&2; exit 106; }
done
[[ " $* " == *" info "* ]] && printf '%s\n' "${INFO_JSON:-[]}"
# verify's verdict is what it prints: 2.60.1 exits 0 on a damaged repository (observed), so VERIFY_SAYS is all it says.
[[ " $* " == *" verify "* ]] && printf 'stanza: twes\nstatus: %s\n  archiveId: 18-1, total WAL checked: 2, total valid WAL: 1\n' "${VERIFY_SAYS:-ok}"
# The archive as repo-ls lists it: ARCHIVE holds `<archive id>/<segment>@<time>` words, each with its .backup beside it.
if [[ " $* " == *" repo-ls "* ]]; then
  printf '{".":{"type":"path"}'
  for wal in ${ARCHIVE:-}; do
    id=${wal%%/*} at=${wal##*@}; wal=${wal#*/}; wal=${wal%@*}
    printf ',"%s/%s/%s-5294de2c04365273bb01d4b2a420700fa6aef920.zst":{"type":"file","size":624,"time":%s}' "$id" "${wal:0:16}" "$wal" "$at"
    printf ',"%s/%s/%s.00000028.backup":{"type":"file","size":400,"time":%s}' "$id" "${wal:0:16}" "$wal" "$at"
  done
  printf '}\n'
fi
exit "${PGBR_STATUS:-0}"
EOF
cat > "$TMPDIR/bin/restic" <<'EOF'
#!/usr/bin/env bash
echo "restic $*${RESTIC_SHOW_KEY:+ key=$AWS_ACCESS_KEY_ID secret=${AWS_SECRET_ACCESS_KEY:-}}" >> "$TMPDIR/calls"
# The exclusive lock a power cut left behind (restic.lock): whatever asks for a lock is refused with 11, as 0.18.0 does
# for one of any age, until unlock removes it.
[[ -z "${RESTIC_SHOW_DRIVE:-}" ]] || echo "token=${RCLONE_CONFIG_DRIVE_TOKEN:-}" >> "$TMPDIR/calls"
[[ " $* " != *" unlock "* ]] || { rm -f "$TMPDIR/restic.lock"; exit 0; }
[[ ! -e "$TMPDIR/restic.lock" || " $* " == *" --no-lock "* ]] || { echo "repository is already locked exclusively" >&2; exit 11; }
# check answers CHECK_STATUS alone when it is given.
[[ " $* " != *" check "* || -z "${CHECK_STATUS:-}" ]] || exit "$CHECK_STATUS"
# A repository found missing reads back once it has been made.
[[ " $* " == *" cat config "* ]] && { if grep -qE ' init( |$)' "$TMPDIR/calls" || [[ "${RESTIC_MISSING:-0}" == 0 ]]; then printf '{\n  "version": 2,\n  "id": "%s"\n}\n' "${REPOSITORY_ID-0ff5e7}"; exit 0; fi; exit "$RESTIC_MISSING"; }
# The snapshots kept: SNAPSHOTS, or those of the tag asked when it is the one TAGGED names.
if [[ " $* " == *" snapshots "* ]]; then
  if [[ -n "${TAGGED:-}" ]]; then [[ " $* " == *" --tag $TAGGED "* || "$*" == *" --tag $TAGGED" ]] && echo "${SNAPSHOTS:-[{\"short_id\":\"5a1\"}]}" || echo '[]'; else echo "${SNAPSHOTS:-null}"; fi
fi
if [[ " $* " == *" --stdin-from-command -- "* ]]; then
  command=(); for word; do [[ ${#command[@]} -eq 0 && "$word" != -- ]] || command+=("$word"); done
  "${command[@]:1}" > "$TMPDIR/dumped" || { echo "Fatal: command failed" >&2; exit 1; }
fi
if [[ " $* " == *" backup "* && " $* " == *" --json "* ]]; then
  echo '{"message_type":"status","percent_done":1}'
  echo "{\"message_type\":\"summary\",\"files_new\":2,\"snapshot_id\":\"5a$(grep -c ' backup ' "$TMPDIR/calls")\"}"
fi
if [[ " $* " == *" ls "* ]]; then
  held=SNAP_HOLDS_$(grep -c ' ls ' "$TMPDIR/calls"); held=${!held-${SNAP_HOLDS:-}}
  echo "snapshot 5a of [/var/lib/twes-backup/dump /files] at 2026-11-15 01:30:00:"
  echo /files; echo /files/companies
  for key in $held; do echo "/files/$key"; done
fi
exit "${RESTIC_STATUS:-0}"
EOF
cat > "$TMPDIR/bin/pg_restore" <<'EOF'
#!/usr/bin/env bash
echo "pg_restore $*" >> "$TMPDIR/calls"
# It leaves its input early, as the real one does past the last table asked for: whoever writes it must not die of that.
IFS= read -r -N 5 head; [[ "$head" == PGDMP ]] || { echo "pg_restore: input file does not appear to be a valid archive" >&2; exit 1; }
printf 'SET statement_timeout = 0;\n\nCOPY public.file (id, company_id, storage_key, original_name, mime) FROM stdin;\n'
for key in ${DUMP_KEYS:-}; do printf '01a1\t01b2\t%s\tfacture 1.pdf\tapplication/pdf\n' "$key"; done
printf '\\.\n\n'
# What a real dump writes after the table's rows, DUMP_TAIL lines of it: more than a pipe holds.
for ((line = 0; line < ${DUMP_TAIL:-0}; line++)); do printf 'SELECT pg_catalog.setval(%s, 1, true);\n' "$line"; done
EOF
cat > "$TMPDIR/bin/pg_dump" <<'EOF'
#!/usr/bin/env bash
echo "pg_dump $*" >> "$TMPDIR/calls"
printf PGDMP; for ((line = 0; line < ${DUMP_TAIL:-1}; line++)); do printf 'a row of the dump, %s\n' "$line"; done
exit "${DUMP_STATUS:-0}"
EOF
for tool in pg_isready supercronic; do printf '#!/usr/bin/env bash\necho "%s $*" >> "$TMPDIR/calls"\n' "$tool" > "$TMPDIR/bin/$tool"; done
# rclone over a folder standing in for the Drive ($TMPDIR/drive), as 1.76.1 answered: 3 for a folder that is not there,
# and, under --immutable, a file that differs left as it is, the others copied, and 6. Nothing is ever deleted by a copy.
cat > "$TMPDIR/bin/rclone" <<'EOF'
#!/usr/bin/env bash
echo "rclone $*" >> "$TMPDIR/calls"
[[ -z "${RCLONE_STATUS:-}" ]] || exit "$RCLONE_STATUS"
verb=$1 names='' status=0 immutable='' kept=() places=(); shift
while (($#)); do
  case "$1" in
    --files-from-raw) names=$(cat "$2") || exit 1; shift ;;
    --exclude) kept+=("$2"); shift ;;
    --immutable) immutable=yes ;;
    --*) ;;
    *) places+=("${1/#drive:/$TMPDIR/drive/}") ;;
  esac
  shift
done
[[ "$verb" != cat ]] || { cat "${places[0]}"; exit; }
[[ -d "${places[0]}" ]] || { echo "directory not found" >&2; exit 3; }
cd "${places[0]}" || exit 1
[[ "$verb" != lsf ]] || [[ -z "${RCLONE_LISTS_NOT:-}" || "$PWD" != *"$RCLONE_LISTS_NOT" ]] || exit 1
[[ "$verb" != lsf ]] || { find . -maxdepth 1 -type f -printf '%f\n'; exit 0; }
[[ "$verb" == copy && -n "$immutable" ]] || { echo "the stand-in knows no rclone $verb without --immutable" >&2; exit 9; }
[[ -n "$names" ]] || names=$(find . -type f -printf '%P\n')
while read -r name; do
  for skip in "${kept[@]}"; do [[ "/$name" != ${skip/\*\*/*} ]] || continue 2; done
  if [[ ! -e "${places[1]}/$name" ]]; then mkdir -p "$(dirname "${places[1]}/$name")" && cat "$name" > "${places[1]}/$name"
  elif ! cmp -s "$name" "${places[1]}/$name"; then echo "ERROR : $name: immutable file modified" >&2; status=6; fi
done <<<"$names"
exit "$status"
EOF
printf '#!/usr/bin/env bash\necho "curl $*" >> "$TMPDIR/calls"\nexit "${CURL_STATUS:-0}"\n' > "$TMPDIR/bin/curl"
# mv stands in for the dump's move, whose file the stand-in pg_dump never wrote; an outcome, written beside its file and
# renamed over it, is moved for real.
cat > "$TMPDIR/bin/mv" <<'EOF'
#!/usr/bin/env bash
[[ -e "${@: -2:1}" ]] && { command -p mv "$@"; exit; }
echo "mv $*" >> "$TMPDIR/calls"
EOF
cat > "$TMPDIR/bin/install" <<'EOF'
#!/usr/bin/env bash
echo "install $*" >> "$TMPDIR/calls"
EOF
# A folder keeping no owner (KEEPS_NO_OWNER) lets chown pass and names another one afterwards; one refusing fsync
# (NO_FSYNC) fails sync. The test runs where no user is named postgres.
printf '#!/usr/bin/env bash\necho "chown $*" >> "$TMPDIR/calls"\n' > "$TMPDIR/bin/chown"
cat > "$TMPDIR/bin/stat" <<'EOF'
#!/usr/bin/env bash
[[ "$*" == "-c %U %a "* ]] || exec /usr/bin/stat "$@"
if [[ -n "${KEEPS_NO_OWNER:-}" ]]; then echo "root 777"; else echo "postgres 750"; fi
EOF
printf '#!/usr/bin/env bash\n[[ -z "${NO_FSYNC:-}" ]] || exit 1\n' > "$TMPDIR/bin/sync"
chmod +x "$TMPDIR/bin/"*
# The month's restore check: pg_ctl starts a server that leaves its pid file behind, as a real one does; psql says the
# live cluster's size (DB_SIZE) and that the restored server has left recovery; df says the room left (AVAIL bytes);
# pg_amcheck answers AMCHECK_STATUS.
cat > "$TMPDIR/bin/pg_ctl" <<'EOF'
#!/usr/bin/env bash
echo "pg_ctl $*" >> "$TMPDIR/calls"
# The server it starts outlives it, holding whatever it was handed, as a real one does: the steps' lock among them.
if [[ " $* " == *" start "* ]]; then
  mkdir -p "$2"; echo 4242 > "$2/postmaster.pid"
  sleep 30 > /dev/null 2>&1 < /dev/null & echo $! > "$2/server.pid"
fi
[[ " $* " != *" stop "* ]] || { [[ ! -f "$2/server.pid" ]] || kill "$(cat "$2/server.pid")"; rm -f "$2/postmaster.pid"; }
EOF
cat > "$TMPDIR/bin/psql" <<'EOF'
#!/usr/bin/env bash
echo "psql $*" >> "$TMPDIR/calls"
[[ "$*" == *pg_database_size* ]] && echo "${DB_SIZE:-1000}"
# A server restored from a backup answers while it replays its WAL: RECOVERING_FOR checks say it is still in recovery.
if [[ "$*" == *pg_is_in_recovery* ]]; then
  (($(grep -c pg_is_in_recovery "$TMPDIR/calls") <= ${RECOVERING_FOR:-0})) && echo t || echo f
fi
[[ "$*" == *pg_stat_archiver* ]] && echo "${LAST_WAL:-}"
# The stored files' rows: FILE_ROWS, `<key> <day> <hour> <company> <name>` a line; FILE_ROWS_DOWN, a database not answering.
[[ "$*" != *"FROM file "* ]] || { [[ -z "${FILE_ROWS_DOWN:-}" ]] || exit 2; [[ -z "${FILE_ROWS:-}" ]] || printf '%s\n' "$FILE_ROWS" | sed -E 's/^([^ ]+) ([^ ]+ [^ ]+) ([^ ]+) /\1\t\2\t\3\t/'; }
[[ "$*" == *pg_ls_archive_statusdir* ]] && echo "${WAITING:-0}"
exit 0
EOF
cat > "$TMPDIR/bin/pg_amcheck" <<'EOF'
#!/usr/bin/env bash
echo "pg_amcheck $*" >> "$TMPDIR/calls"
exit "${AMCHECK_STATUS:-0}"
EOF
cat > "$TMPDIR/bin/df" <<'EOF'
#!/usr/bin/env bash
echo "df $*" >> "$TMPDIR/calls"
printf '    Avail\n%s\n' "${AVAIL:-100000000}"
EOF
chmod +x "$TMPDIR/bin/"*
O=$TMPDIR/outcome
C=$TMPDIR/check
S=$TMPDIR/shop-folder; mkdir -p "$S"
run() { rm -f "$TMPDIR/calls"; env PATH="$TMPDIR/bin:$PATH" BACKUP_FOLDER="$S" MONITOR_URL= OUTCOME_DIRECTORY="$O" BACKUP_LOCK="$TMPDIR/lock" CHECK_DIR="$C" DUMP_DIR="$TMPDIR/dump" DUMP_NAMES="$TMPDIR/names" "$@" bash "$SCRIPT" $STEP 2>&1; }
# A step's last success, so many hours ago.
done_ago() { mkdir -p "$O"; echo "$(( $(date +%s) - $2 * 3600 ))" > "$O/$1.ok"; }
calls() { [[ -f "$TMPDIR/calls" ]] && tr '\n' '|' < "$TMPDIR/calls"; }
echo "backup steps"

# A power cut, a killed WSL or an out-of-memory kill leaves restic's exclusive lock behind, and restic refuses every
# later command that takes one, whatever the lock's age, until `unlock` removes the stale ones. Every step ran into it.
info='[{"backup":[{"label":"20261019-010001F","type":"full"}],"name":"twes"}]'
for step in init copy verify before-update; do
  rm -rf "$O"; : > "$TMPDIR/restic.lock"
  out=$(STEP=$step run INFO_JSON="$info")
  check "$step with the lock a power cut left: done all the same" $? 0 "$out" ""
done
rm -f "$TMPDIR/restic.lock"
rm -rf "$O"; out=$(STEP=copy run)
check "  the stale locks removed before the first step that takes one" $? 0 "$(calls | tr '|' '\n' | grep '^restic' | tr '\n' '|')" "restic -o s3.bucket-lookup=dns unlock|restic -o s3.bucket-lookup=dns backup"
[[ "$(calls)" != *"--remove-all"* ]]; check "  and never one in use: a restore's own lock stays" $? 0 "$(calls)" ""

out=$(STEP=init run PGBACKREST_REPO1_TYPE=posix PGBACKREST_REPO1_PATH=/backup/pgbackrest)
check "a shop's folder is made for the database's user before the stanza" $? 0 "$(calls)" "install -d -o postgres -g postgres -m 0750 /backup/pgbackrest|pgbackrest --stanza=twes stanza-create"
# The folder a shop's values name by its identity: an empty one in its place (the drive unplugged) is refused, so the
# database's archive waits in pg_wal for the drive rather than starting a stray repository.
F=$TMPDIR/folder; mkdir -p "$F"
out=$(STEP=init run PGBACKREST_REPO1_TYPE=posix PGBACKREST_REPO1_PATH=/backup/pgbackrest BACKUP_FOLDER="$F" BACKUP_FOLDER_ID=f0f0)
check "a folder without the values' identity: refused" $? 1 "$out" "not the backups' folder"
[[ "$(calls)" != *stanza-create* && "$(calls)" != *"restic"* ]]; check "  no stanza, no repository made in it" $? 0 "$(calls)" ""
echo f0f1 > "$F/twes-in-backups.id"
out=$(STEP=init run PGBACKREST_REPO1_TYPE=posix PGBACKREST_REPO1_PATH=/backup/pgbackrest BACKUP_FOLDER="$F" BACKUP_FOLDER_ID=f0f0)
check "  another folder's identity: refused" $? 1 "$out" "not the backups' folder"
echo f0f0 > "$F/twes-in-backups.id"
out=$(STEP=init run PGBACKREST_REPO1_TYPE=posix PGBACKREST_REPO1_PATH=/backup/pgbackrest BACKUP_FOLDER="$F" BACKUP_FOLDER_ID=f0f0)
check "  its own: made ready" $? 0 "$(calls)" "pgbackrest --stanza=twes stanza-create"
out=$(STEP=init run PGBACKREST_REPO1_TYPE=s3 PGBACKREST_REPO1_PATH=/pgbackrest)
[[ "$(calls)" != *"install "* ]]; check "a bucket needs no folder made" $? 0 "$out" ""
# restic says 10 when a repository does not exist; anything else (a bucket out of reach, a key refused, a wrong
# passphrase) is no missing repository, and one made then would start a second history beside the first.
out=$(STEP=init run RESTIC_MISSING=10)
check "the files repository not found: made" $? 0 "$(calls)" "restic -o s3.bucket-lookup=dns init"
out=$(STEP=init run RESTIC_MISSING=1)
check "the files repository unreadable: refused, saying why" $? 1 "$out" "could not be read (restic exited 1)"
[[ "$(calls)" != *" init"* ]]; check "  and no repository made" $? 0 "$(calls)" ""
out=$(STEP=init run RESTIC_MISSING=12)
check "  nor for a wrong passphrase" $? 12 "$(calls)" ""
[[ "$(calls)" != *" init"* ]]; check "  which makes none either" $? 0 "$(calls)" ""

out=$(STEP=offsite run OFFSITE_REPOSITORY=)
check "the off-site copy is off until switched on, and says so" $? 0 "$out" "off-site copy off"
[[ -z "$(calls)" ]]; check "and touches nothing" $? 0 "$(calls)" ""
out=$(STEP=offsite run OFFSITE_REPOSITORY= MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
[[ "$(calls)" != *"curl"* ]]; check "nor tells a server's monitor of a step it never runs" $? 0 "$(calls)" ""
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
[[ "$(calls)" != *"curl"* ]]; check "  nor, switched on, of a shop's step no line of it takes: twes tick tells it" $? 0 "$(calls)" ""

rm -rf "$O"; out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite)
check "switched on, it copies the whole local folder into the off-site repository" $? 0 "$(calls)" "restic -o s3.bucket-lookup=dns -r s3:https://bucket.test:443/b/offsite backup --tag offsite --host twes /backup|"
# The computer's key only adds: one that could prune could also empty the bucket, so a computer taken over would
# take its off-site copies with it. The developer prunes, with a key the computer never holds.
[[ "$(calls)" != *" forget "* && "$(calls)" != *"prune"* ]]; check "  and never prunes it, whatever the time since" $? 0 "$(calls)" ""
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite RESTIC_MISSING=10)
check "making the off-site repository the first time" $? 0 "$(calls)" "-r s3:https://bucket.test:443/b/offsite init"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite RESTIC_MISSING=1)
check "an off-site bucket that cannot be read: the copy fails, saying why" $? 1 "$out" "could not be read (restic exited 1)"
[[ "$(calls)" != *" init"* && "$(calls)" != *" backup "* ]]; check "  and nothing is made or copied there" $? 0 "$(calls)" ""

# An evening without internet fails every step on the bucket: said as that once a copy was made there, so twes tick does
# not tell a failed backup each half hour; before a first copy it is told, as an address mistyped looks the same.
AWAY=s3:http://127.0.0.1:9/b/offsite # nothing listens there
rm -rf "$O"; out=$(STEP=offsite run OFFSITE_REPOSITORY=$AWAY RESTIC_MISSING=1); [[ "$(cat "$O/offsite")" != *"could not be reached"* ]]
check "a bucket out of reach before any copy: a failure like another" $? 0 "$(cat "$O/offsite")" "failed"
done_ago offsite 3; out=$(STEP=offsite run OFFSITE_REPOSITORY=$AWAY RESTIC_MISSING=1); check "  once a copy was made there: said as out of reach" $? 1 "$(cat "$O/offsite")" "failed the off-site storage could not be reached"
out=$(STEP=offsite-check run OFFSITE_REPOSITORY=$AWAY CHECK_STATUS=1); check "  so is the reading back of a share of it" $? 1 "$(cat "$O/offsite-check")" "failed the off-site storage could not be reached"
python3 -I -c 'import socket, sys, time
s = socket.socket(); s.bind(("127.0.0.1", 0)); s.listen(8); print(s.getsockname()[1], flush=True); time.sleep(60)' > "$TMPDIR/port" & listener=$!
for ((k = 0; k < 100; k++)); do [[ -s "$TMPDIR/port" ]] && break; sleep 0.1; done
out=$(STEP=offsite run OFFSITE_REPOSITORY="s3:http://127.0.0.1:$(cat "$TMPDIR/port")/b/offsite" RESTIC_MISSING=1); [[ "$(cat "$O/offsite")" != *"could not be reached"* ]]
check "  one that answers and refuses: its own failure told" $? 0 "$(cat "$O/offsite")" "failed"
kill "$listener"; wait "$listener" 2>/dev/null
# Copies made elsewhere (twes offsite bucket, or drive) say nothing of the place asked now.
rm -rf "$O"; done_ago offsite 3; echo rclone:drive:old > "$O/offsite.place"
out=$(STEP=offsite run OFFSITE_REPOSITORY=$AWAY RESTIC_MISSING=1); [[ "$(cat "$O/offsite")" != *"could not be reached"* ]]
check "  a place never copied to, though another was: told as before a first copy" $? 0 "$(cat "$O/offsite")" "failed"
echo "$AWAY" > "$O/offsite.place"; out=$(STEP=offsite run OFFSITE_REPOSITORY=$AWAY RESTIC_MISSING=1); check "  the place of the last copy: out of reach" $? 1 "$(cat "$O/offsite")" "could not be reached"
# Each step off site names the place it was done at, read by twes status and by the schedule: a year's archive or a read-back
# done where the copies went before says nothing of where they go now.
rm -rf "$O"; for step in offsite-check yearly; do out=$(STEP=$step run OFFSITE_REPOSITORY=s3:b/offsite YEARLY_REPOSITORY=s3:b/yearly); check "$step names the place it was done at" $? 0 "$(cat "$O/$step.place")" "s3:b/"; done
out=$(STEP="elsewhere yearly" run OFFSITE_REPOSITORY=s3:b/offsite YEARLY_REPOSITORY=s3:b/yearly); check "  not elsewhere while the copies go there" $? 1 "$out" ""
out=$(STEP="elsewhere yearly" run OFFSITE_REPOSITORY=s3:c/offsite YEARLY_REPOSITORY=s3:c/yearly); check "  elsewhere once they go to another place" $? 0 "$out" ""
out=$(STEP="elsewhere offsite-check" run OFFSITE_REPOSITORY=s3:c/offsite YEARLY_REPOSITORY=s3:c/yearly); check "  the read-back too" $? 0 "$out" ""
rm -f "$O/yearly.place"; out=$(STEP="elsewhere yearly" run OFFSITE_REPOSITORY=s3:c/offsite YEARLY_REPOSITORY=s3:c/yearly); check "  nor one done before its place was written" $? 1 "$out" ""
out=$(STEP="elsewhere copy" run OFFSITE_REPOSITORY=s3:c/offsite); check "  a step of this computer's own has no place: refused" $? 64 "$out" "usage"
echo s3:b/yearly > "$O/yearly.place"; done_ago yearly 2; done_ago yearly-tried 30; done_ago offsite 0
out=$(STEP=late run OFFSITE_REPOSITORY=s3:c/offsite YEARLY_REPOSITORY=s3:c/yearly); check "  a year's archive made elsewhere is due here" $? 0 "$out" "yearly "
# An older release wrote no place: the service says it as it starts, before anyone sends the copies to another one.
rm -rf "$O"; done_ago offsite 1; done_ago yearly 2; out=$(STEP=run run OFFSITE_REPOSITORY=s3:b/offsite YEARLY_REPOSITORY=s3:b/yearly)
out=$(STEP="elsewhere offsite" run OFFSITE_REPOSITORY=s3:c/offsite); check "a copy an older release made, sent elsewhere after the update: told as elsewhere" $? 0 "$out" ""
out=$(STEP="elsewhere yearly" run YEARLY_REPOSITORY=s3:b/yearly); check "  not while the copies go where they did" $? 1 "$out" ""
[[ ! -e "$O/offsite-check.place" ]]; check "  nor a place for a step never done" $? 0 "" ""
echo s3:a/offsite > "$O/offsite.place"; out=$(STEP=run run OFFSITE_REPOSITORY=s3:b/offsite); check "  a place written stays through another start" $? 0 "$(cat "$O/offsite.place")" "s3:a/offsite"
rm -rf "$O"; done_ago offsite 1; out=$(STEP=run run OFFSITE_REPOSITORY=); out=$(STEP="elsewhere offsite" run OFFSITE_REPOSITORY=s3:b/offsite); check "  off as it starts, on later: made elsewhere" $? 0 "$out" ""
# On to that same bucket, nothing written here can tell it from another shop's: refused in words true of both, never copied.
rm -rf "$S"; mkdir -p "$S"; out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "    its own old bucket or another shop's: refused as not known to be its own" $? 1 "$out" "nothing here says they are this folder's"
# A year's archive begun on the year's last evening, over after midnight, is that year's: the clock moves once restic ran.
rm -rf "$O"; printf '#!/usr/bin/env bash\n[[ "$*" != *-d* ]] || exec %q "$@"\ngrep -q "restic.* cat config\|restic.*snapshots" "$TMPDIR/calls" 2>/dev/null && at="2027-01-01 00:20Z" || at="2026-12-31 23:40Z"\nexec %q -d "$at" "$@"\n' "$(command -v date)" "$(command -v date)" > "$TMPDIR/bin/date"; chmod +x "$TMPDIR/bin/date"
out=$(STEP=yearly run TZ=UTC OFFSITE_REPOSITORY=s3:b/offsite YEARLY_REPOSITORY=s3:b/yearly); check "a year's archive over after midnight on its last day: told as that year's" $? 0 "$(cat "$O/yearly")" "2026-12-31T23:40:00Z ok"
check "  the clock having moved meanwhile" 0 0 "$(TZ=UTC PATH="$TMPDIR/bin:$PATH" date +%Y)$(calls)" "2027"
rm "$TMPDIR/bin/date"
# So is every copy dated, by when it began: what changed while it ran is not promised to be in it.
for step in copy files offsite; do
  rm -rf "$O"; printf '#!/usr/bin/env bash\n[[ "$*" != *-d* ]] || exec %q "$@"\ngrep -q "restic.* backup " "$TMPDIR/calls" 2>/dev/null && at="2026-06-02 03:20Z" || at="2026-06-02 01:40Z"\nexec %q -d "$at" "$@"\n' "$(command -v date)" "$(command -v date)" > "$TMPDIR/bin/date"; chmod +x "$TMPDIR/bin/date"
  out=$(STEP=$step run TZ=UTC OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS=null); check "$step: dated by when it began" $? 0 "$(cat "$O/$step")" "2026-06-02T01:40:00Z ok"
  check "  its next run counted from when it ended" 0 0 "[$(cat "$O/$step.ok")]" "[$(date -d '2026-06-02 03:20Z' +%s)]"
  rm "$TMPDIR/bin/date"
done
# The same folder's name on another Google account is another place, which the access given tells apart.
G=rclone:drive:twes-in-a/offsite
rm -rf "$O" "$S"; mkdir -p "$S"; out=$(STEP=offsite run OFFSITE_REPOSITORY=$G OFFSITE_DRIVE_TOKEN=first SNAPSHOTS=null); check "a Drive's copy names the access it was made with" $? 0 "$(cat "$O/offsite.place")" "$G "
[[ "$(cat "$O/offsite.place")" != *first* ]]; check "  never the access itself" $? 0 "$(cat "$O/offsite.place")" ""
out=$(STEP="elsewhere offsite" run OFFSITE_REPOSITORY=$G OFFSITE_DRIVE_TOKEN=first); check "  the same access: the same place" $? 1 "$out" ""
out=$(STEP="elsewhere offsite" run OFFSITE_REPOSITORY=$G OFFSITE_DRIVE_TOKEN=second); check "  another access: another place" $? 0 "$out" ""
echo "$G" > "$O/offsite.place"; out=$(STEP="elsewhere offsite" run OFFSITE_REPOSITORY=$G OFFSITE_DRIVE_TOKEN=second); check "  a place written before its access was: taken for this one" $? 1 "$out" ""

# A computer replacing a lost one starts on an empty database with the lost shop's bucket among its values: its own first
# copy would be the latest there, and the restore under way would bring the empty shop back.
rm -rf "$O" "$S"; mkdir -p "$S"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]')
check "a new folder where the bucket holds a shop's backups: refused, saying what to do" $? 1 "$out" "bring them back first"
[[ "$(calls)" != *" backup "* ]]; check "  nothing copied over them" $? 0 "$(calls)" ""
check "  the reason kept for twes tick" 0 0 "$(cat "$O/offsite")" "failed the off-site copy already holds a shop's backups"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "  and refused again the next time" $? 1 "$out" "nothing copied"
out=$(STEP=offsite-adopt run OFFSITE_REPOSITORY=s3:b/offsite); check "  said to be the one to keep" $? 0 "$out" "this folder continues the off-site copy 0ff5e7"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "    copied" $? 0 "$(calls)" "backup --tag offsite --host twes /backup"
rm -rf "$O"; out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "the folder brought back, its mark with it: copied on another computer" $? 0 "$(calls)" "backup --tag offsite --host twes /backup"
rm -rf "$O" "$S"; mkdir -p "$S"; done_ago offsite 1
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "a folder copied there before the mark existed: goes on" $? 0 "$(cat "$S/twes-offsite.id")" "0ff5e7"
rm -rf "$O" "$S"; mkdir -p "$S"; out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS=null); check "an empty bucket: the first copy made, the mark in it" $? 0 "$(cat "$S/twes-offsite.id")" "0ff5e7"
check "  where it went written beside it" 0 0 "$(cat "$O/offsite.place")" "s3:b/offsite"
# A shop moves its copies to another place, then back: each keeps its own mark.
echo beef01 > "$S/twes-offsite.id"; echo rclone:drive:new > "$O/offsite.place"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "another place holding copies this folder never continued: refused, though it copied elsewhere" $? 1 "$out" "nothing copied"
rm -f "$O/offsite.place"; out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "  so where no place is written, the folder being marked for another" $? 1 "$out" "nothing copied"
rm -f "$S/twes-offsite.id"; done_ago offsite 1; echo rclone:drive:new > "$O/offsite.place"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "  so in a folder with no mark, its last copy made elsewhere" $? 1 "$out" "nothing copied"
echo beef01 > "$S/twes-offsite.id"
out=$(STEP=offsite-adopt run OFFSITE_REPOSITORY=s3:b/offsite); check "  continued on demand, the first place's mark kept" $? 0 "$(tr '\n' ' ' < "$S/twes-offsite.id")" "beef01 0ff5e7"
printf '0ff5e7\nbeef01\n' > "$S/twes-offsite.id"; echo rclone:drive:new > "$O/offsite.place"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]'); check "back to the first place: its own copies go on" $? 0 "$(calls)" "backup --tag offsite --host twes /backup"
out=$(STEP=offsite-adopt run OFFSITE_REPOSITORY=); check "nothing to continue while the off-site copy is off" $? 1 "$out" "off-site copy off"

# A lost computer's folder brought back (twes recover): the folder it goes to is tried first, as the restore and the
# backups will use it, since a Windows drive mounted without its metadata keeps no owner.
rm -rf "$O" "$S"; mkdir -p "$S"
# Copies as restic 0.18.0 lists them, each `<id>@<hours from now>`.
copies() {
  local copy list=''
  for copy; do
    list+="${list:+,}{\"time\":\"$(date -u -d "@$(($(date +%s) + ${copy##*@} * 3600))" +%Y-%m-%dT%H:%M:%S.123456789Z)\",\"tree\":\"bf\",\"paths\":[\"/files\"],\"tags\":[\"files\"],\"summary\":{\"backup_start\":\"2026-01-01T00:00:00Z\"},\"id\":\"${copy%%@*}\",\"short_id\":\"${copy%%@*}\"}"
  done
  printf '[%s]' "$list"
}
out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS="$(copies 5a1@-9 5a2@-1)"); check "a lost folder brought back from the off-site copy" $? 0 "$(calls)" "--no-lock restore 5a2 --include /backup --target / -r s3:b/offsite|"
check "  which it continues from then on" 0 0 "$(cat "$S/twes-offsite.id")" "0ff5e7"
check "  nothing of the try left in it" 0 0 "[$(ls -A "$S")]" "[twes-offsite.id]"
rm -rf "$S"; mkdir -p "$S"; out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]' KEEPS_NO_OWNER=1); check "a folder that keeps no owner: refused, saying what to change" $? 1 "$out" "/etc/wsl.conf"
[[ "$(calls)" != *" restore "* && -z "$(ls -A "$S")" ]]; check "  nothing brought back, nothing left there" $? 0 "$(calls)$(ls -A "$S")" ""
out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS='[{"short_id":"5a1"}]' NO_FSYNC=1); check "a folder that refuses fsync: refused" $? 1 "$out" "fsync refused"
# A clock that ran ahead an afternoon dated that afternoon's copies months from now: restic's own latest is still them
# when the computer is lost, weeks of newer ones beside them.
rm -rf "$S"; mkdir -p "$S"; out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS="$(copies 5a1@-3 5a2@-1 5a3@2160)"); check "a copy dated after now: passed over for the newest before it" $? 0 "$(calls)" "restore 5a2 "
check "  said, with the day taken" 0 0 "$out" "the copy of $(date -u -d '1 hour ago' '+%Y-%m-%d %H'):"
check "  and how many were passed over" 0 0 "$out" "1 dated after now passed over"
out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS="$(copies 5a1@30 5a2@50)"); check "  every copy dated after now (this computer's clock is late): the newest all the same" $? 0 "$(calls)" "restore 5a2 "
check "    said to be checked" 0 0 "$out" "read this computer's clock"
# The files, as twes recover, twes import and the runbook bring them back.
out=$(STEP=restore-files run SNAPSHOTS="$(copies 5a1@-3 5a2@-1 5a3@2160)"); check "the files restored: the newest copy not dated after now" $? 0 "$(calls)" "--no-lock restore 5a2 --include /files --target /|"
check "  read among the files' own copies" 0 0 "$(calls)" "snapshots --json --host twes --path /files|"
out=$(STEP="restore-files 20261019-010001F before-update" run TAGGED=before-update SNAPSHOTS="$(copies 5a1@-3)"); check "  of a backup's own copy, or of the next tag named when it has none" $? 0 "$(calls)" "--path /files --tag before-update|restic -o s3.bucket-lookup=dns --no-lock restore 5a1 "
out=$(STEP="restore-files none" run TAGGED=before-update); check "  none under that tag: refused" $? 1 "$out" "no copy of the files"
out=$(STEP=restore-files run RESTIC_STATUS=1); check "  copies that cannot be read: refused" $? 1 "$out" "could not be read"
[[ "$(calls)" != *" restore "* ]]; check "    nothing restored" $? 0 "$(calls)" ""
out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite SNAPSHOTS=null); check "an off-site repository holding no copy: said" $? 1 "$out" "holds no copy of a shop"
out=$(STEP=bring-back run OFFSITE_REPOSITORY=s3:b/offsite RESTIC_STATUS=1); check "one that cannot be read: said apart" $? 1 "$out" "could not be read"
[[ "$(calls)" != *" restore "* ]]; check "  nothing brought back" $? 0 "$(calls)" ""
out=$(STEP=bring-back run OFFSITE_REPOSITORY=); check "nothing to bring back while the off-site copy is off" $? 1 "$out" "off-site copy off"

# A backups' folder that survived the computer is asked the same before a shop is restored from it; it needs no off-site copy.
# A shop's own Google Drive (compose.backup-drive.yaml), reached by restic through rclone, which is told of it by its
# environment alone: the one part of its access that lasts is kept, and handed over as the token rclone reads.
D=rclone:drive:twes-in/offsite
rm -rf "$O" "$S"; mkdir -p "$S"
out=$(STEP=offsite run OFFSITE_REPOSITORY=$D OFFSITE_DRIVE_TOKEN='1//0a-B_c' RESTIC_SHOW_DRIVE=1)
check "a Drive takes the folder's copy" $? 0 "$(calls)" "-r $D backup --tag offsite --host twes /backup|"
check "  opened with the shop's own access" 0 0 "$(calls)" 'token={"access_token":"","token_type":"Bearer","refresh_token":"1//0a-B_c","expiry":"2000-01-01T00:00:00Z"}'
[[ "$(calls)" != *" forget "* && "$(calls)" != *prune* ]]; check "  never pruned from the shop" $? 0 "$(calls)" ""
out=$(STEP=offsite run OFFSITE_REPOSITORY=$D OFFSITE_DRIVE_TOKEN='a"b'); check "  an access no Drive gives: refused" $? 1 "$out" "OFFSITE_DRIVE_TOKEN"
[[ "$out" != *'a"b'* ]]; check "  never said" $? 0 "$out" ""; [[ -z "$(calls)" ]]; check "  nothing run with it" $? 0 "$(calls)" ""
done_ago offsite 3; printf '#!/usr/bin/env bash\n[[ "$*" == *googleapis.com* ]] || exec /usr/bin/timeout "$@"\nexit 1\n' > "$TMPDIR/bin/timeout"; chmod +x "$TMPDIR/bin/timeout"
out=$(STEP=offsite run OFFSITE_REPOSITORY=$D OFFSITE_DRIVE_TOKEN='1//0a-B_c' RCLONE_CONFIG_DRIVE_TYPE=drive RESTIC_MISSING=1); check "  an evening without internet: said as that" $? 1 "$(cat "$O/offsite")" "failed the off-site storage could not be reached"
rm "$TMPDIR/bin/timeout"
# A Drive has no key that only adds: what may write there may empty it, and the developer's prune says it knows.
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=$D OFFSITE_PRUNE_KEY=dev OFFSITE_PRUNE_SECRET=s); check "a Drive's prune asked as a bucket's: refused" $? 1 "$out" "OFFSITE_PRUNE_DRIVE=yes"
[[ -z "$(calls)" ]]; check "  touching nothing" $? 0 "$(calls)" ""
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=$D OFFSITE_PRUNE_DRIVE=yes); check "  said: fourteen days kept" $? 0 "$(calls)" "-r $D forget --host twes --group-by host --keep-within 14d --prune"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite OFFSITE_PRUNE_DRIVE=yes); check "  no word for a bucket" $? 1 "$out" "the bucket's prune key"

# The developer's own copy of that Drive, which adds and never takes away: whoever holds the shop's computer holds what
# opens its Drive, so this is the copy they cannot empty (scripts/backup/pull-drive-copy.sh runs it).
G=$TMPDIR/drive/twes-in; K=$TMPDIR/pulled
drive() { rm -rf "$TMPDIR/drive" "$K"; mkdir -p "$G"/{offsite,yearly}/{data/0a,index,keys,snapshots,locks} "$K"
  for r in offsite yearly; do for f in config data/0a/0a1 index/i1 keys/k1 snapshots/s1 locks/l1; do echo "$r $f" > "$G/$r/$f"; done; done; }
fresh="[{\"time\":\"$(date -u -d '-3 hours' +%Y-%m-%dT%H:%M:%SZ)\",\"id\":\"5a1\"}]"
pull() { STEP=pull-drive run OFFSITE_REPOSITORY=$D YEARLY_REPOSITORY=rclone:drive:twes-in/yearly PULL_FOLDER="$K" SNAPSHOTS="$fresh" "$@"; }
held() { (cd "$K" && find . -type f -printf '%P ' | tr ' ' '\n' | sort | tr '\n' ' '); }
drive; out=$(pull); check "the Drive's copy pulled" $? 0 "$out" "nothing taken away"
check "  the copy and the yearly archives, no lock" 0 0 "$(held)" "offsite/config offsite/data/0a/0a1 offsite/index/i1 offsite/keys/k1 offsite/snapshots/s1 yearly/config yearly/data/0a/0a1 yearly/index/i1 yearly/keys/k1 yearly/snapshots/s1"
[[ "$(held)" != *lock* ]]; check "  none of its locks" $? 0 "$(held)" ""
check "  each read back" 0 0 "$(calls)" "-r $K/offsite --no-lock check --read-data-subset="; check "  the archives too" 0 0 "$(calls)" "-r $K/yearly --no-lock check --read-data-subset="
[[ "$(calls)" != *"rclone sync"* && "$(calls)" != *delete* && "$(calls)" != *purge* ]]; check "  nothing that deletes ever run" $? 0 "$(calls)" ""
rm "$G/offsite/data/0a/0a1" "$G/offsite/snapshots/s1"; echo new > "$G/offsite/snapshots/s2"; out=$(pull)
check "a Drive pruned: the new pulled" $? 0 "$(held)" "offsite/snapshots/s2"; check "  what it lost still here" 0 0 "$(held)" "offsite/data/0a/0a1 offsite/index/i1 offsite/keys/k1 offsite/snapshots/s1"
echo garbage > "$G/offsite/data/0a/0a1"; out=$(pull); check "a file altered there: told" $? 1 "$out" "differs from the one pulled"
check "  the pulled one kept" 0 0 "$(cat "$K/offsite/data/0a/0a1")" "offsite data/0a/0a1"
rm -r "$G/offsite"; out=$(pull); check "a Drive emptied: told" $? 1 "$out" "holds no copy any more"; check "  the pulled one kept" 0 0 "$(held)" "offsite/snapshots/s1"
check "  the archives pulled all the same" 0 0 "$(calls)" "$K/yearly"
drive; pull > /dev/null; echo other > "$G/offsite/config"; echo other > "$G/offsite/snapshots/s9"; out=$(pull)
check "a Drive filled anew by another repository: told" $? 1 "$out" "is another repository than the one pulled before"
[[ "$(held)" != *s9* ]]; check "  none of it mixed into the copy" $? 0 "$(held)" ""
drive; out=$(pull RCLONE_LISTS_NOT=/index); check "a list of it that cannot be read: nothing pulled" $? 1 "$out" "could not be listed: nothing pulled"
[[ "$(held)" != *offsite* ]]; check "  not a file" $? 0 "$(held)" ""
drive; rm -r "$G/yearly"; out=$(pull); check "no yearly archive there yet: said" $? 0 "$out" "none on the Drive yet"
drive; pull > /dev/null; rm -r "$G/yearly"; out=$(pull); check "  one gone since: told" $? 1 "$out" "holds no yearly archives any more"
drive; out=$(pull RCLONE_STATUS=1); check "a Drive that cannot be read is not taken for an empty one" $? 1 "$out" "could not be read"
drive; out=$(pull CHECK_STATUS=1); check "a pulled copy found damaged: told" $? 1 "$out" "is damaged"
drive; out=$(pull SNAPSHOTS='[{"time":"2026-01-02T03:04:05Z","id":"5a1"}]'); check "a shop that copies nothing any more: told" $? 1 "$out" "newest copy is of 2026-01-02 03:04"
out=$(STEP=pull-drive run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite YEARLY_REPOSITORY=$D PULL_FOLDER="$K"); check "a bucket has its own guard: refused" $? 1 "$out" "a shop's Drive"
out=$(STEP=pull-drive run OFFSITE_REPOSITORY=$D YEARLY_REPOSITORY=rclone:drive:twes-in/yearly PULL_FOLDER="$TMPDIR/nowhere"); check "no folder to pull into: refused" $? 1 "$out" "is not a folder"

rm -rf "$S"; mkdir -p "$S"
out=$(STEP=folder-check run OFFSITE_REPOSITORY=); check "a surviving folder that keeps owners and writes: taken" $? 0 "$out" ""
out=$(STEP=folder-check run OFFSITE_REPOSITORY= KEEPS_NO_OWNER=1); check "  one that keeps no owner: refused, saying what to change" $? 1 "$out" "/etc/wsl.conf"
out=$(STEP=folder-check run OFFSITE_REPOSITORY= NO_FSYNC=1); check "  one that refuses fsync: refused" $? 1 "$out" "fsync refused"
check "  nothing of the try left in it" 0 0 "[$(ls -A "$S")]" "[]"

# The prune the developer runs from a machine of their own (docs/RUNBOOK.md), with the prune key given for that run.
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite)
check "the off-site prune without its own key: refused" $? 1 "$out" "OFFSITE_PRUNE_KEY and OFFSITE_PRUNE_SECRET: the bucket's prune key"
[[ -z "$(calls)" ]]; check "  touching nothing" $? 0 "$(calls)" ""
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite AWS_ACCESS_KEY_ID=pc OFFSITE_PRUNE_KEY=dev)
check "  nor with its key's name alone" $? 1 "$out" "the bucket's prune key"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite AWS_ACCESS_KEY_ID=pc OFFSITE_PRUNE_KEY=pc OFFSITE_PRUNE_SECRET=s)
check "  the computer's own key given as the prune key: refused" $? 1 "$out" "the computer's own"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=)
check "  no off-site repository named: refused" $? 1 "$out" "OFFSITE_REPOSITORY"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite AWS_ACCESS_KEY_ID=pc OFFSITE_PRUNE_KEY=dev OFFSITE_PRUNE_SECRET=s RESTIC_SHOW_KEY=1)
check "with its key: fourteen days kept, the rest pruned" $? 0 "$(calls)" "restic -o s3.bucket-lookup=dns -r s3:https://bucket.test:443/b/offsite forget --host twes --group-by host --keep-within 14d --prune"
check "  under the prune key, never the computer's" 0 0 "$(calls)" "--prune key=dev secret=s"
check "  the stale locks the computer's copies could not remove gone first" 0 0 "$(calls)" "-r s3:https://bucket.test:443/b/offsite unlock key=dev secret=s|restic -o s3.bucket-lookup=dns -r s3:https://bucket.test:443/b/offsite forget"
check "  what is left checked after it, under the same key" 0 0 "$(calls)" "--prune key=dev secret=s|restic -o s3.bucket-lookup=dns -r s3:https://bucket.test:443/b/offsite --no-lock check key=dev secret=s|"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite OFFSITE_PRUNE_KEY=dev OFFSITE_PRUNE_SECRET=s CHECK_STATUS=1)
check "  a repository the prune left damaged: said" $? 1 "$out" "is damaged"
out=$(STEP=prune-offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite OFFSITE_PRUNE_KEY=dev OFFSITE_PRUNE_SECRET=s RESTIC_STATUS=1)
check "  a prune that fails says so" $? 1 "$out" ""
[[ "$(calls)" != *" check"* ]]; check "  and checks nothing" $? 0 "$(calls)" ""
[[ "$out" != *"the rest pruned"* ]]; check "  and claims nothing" $? 0 "$out" ""
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite BACKUP_S3_URI_STYLE=path)
check "addressed by path when the bucket is" $? 0 "$(calls)" "restic -o s3.bucket-lookup=path -r s3:https://bucket.test:443/b/offsite backup"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite RESTIC_STATUS=1)
check "a night without the internet fails that night's copy, loudly" $? 1 "$out" ""

# The law asks for ten years where every other copy keeps fourteen days: an archive a year, in a repository of its own that
# no prune of fourteen days may touch, though one letter apart in a line typed by hand.
Y=s3:https://bucket.test:443/b/yearly; YEAR=$(date +%Y)
out=$(STEP=yearly run); check "no off-site copy, no yearly archive" $? 0 "$out" "no yearly archive"
[[ -z "$(calls)" ]]; check "  and touches nothing" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y RESTIC_MISSING=10 SNAPSHOTS='[]' DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=companies/c1/f1)
check "the first yearly archive: its repository made" $? 0 "$(calls)" "-r $Y init"
check "  the dump in it, under its year" 0 0 "$(calls)" "-r $Y backup --json --tag yearly --tag $YEAR --host twes --stdin-filename /twes.dump"
check "  the files after it" 0 0 "$(calls)" "-r $Y backup --json --tag yearly --tag $YEAR --host twes /files|"
check "  a part of it read back" 0 0 "$(calls)" "-r $Y --no-lock check --read-data-subset=1/84|"
[[ "$(calls)" != *forget* && "$(calls)" != *prune* ]]; check "  nothing of it ever pruned here" $? 0 "$(calls)" ""
check "  said" 0 0 "$out" "the archive of $YEAR is made"
out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR"); check "  the next day: read back, the next part" $? 0 "$(calls)" "check --read-data-subset=2/84|"
[[ "$(calls)" != *" backup "* ]]; check "  never made twice in a year" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$((YEAR - 1))" DUMP_KEYS= SNAP_HOLDS=); check "last year's alone: this year's made" $? 0 "$(calls)" " backup --json --tag yearly --tag $YEAR"
# The archive is in the repository before its files are held against the dump's names, so one that failed there, or was
# stopped, is found under its year the next day: made again, never taken as made.
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$((YEAR - 1))" DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=); check "a year's archive missing a file its dump names: failed" $? 1 "$(cat "$O/yearly")" "failed yearly exited 1"
out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR" DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=companies/c1/f1); check "  the next day, though its year is there: made again" $? 0 "$(calls)" " backup --json --tag yearly --tag $YEAR"
check "    said" 0 0 "$out" "the archive of $YEAR is made"
out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR"); [[ "$(calls)" != *" backup "* ]]; check "  the day after: whole, so left" $? 0 "$(calls)" "check --read-data-subset"
echo "$YEAR beef01" > "$O/yearly.making"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR"); [[ "$(calls)" != *" backup "* ]]; check "  one that failed in another repository says nothing of this one's" $? 0 "$(calls)" "check --read-data-subset"
echo "$((YEAR - 1)) 0ff5e7" > "$O/yearly.making"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR"); [[ "$(calls)" != *" backup "* ]]; check "  nor one of another year" $? 0 "$(calls)" "check --read-data-subset"
# What failed is a repository's, known by the id it keeps itself: the shop's Drive given again under a new access, or an
# address written another way, is the same one, and one failed meanwhile elsewhere takes nothing from what this one owes.
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=rclone:drive:twes-in/yearly OFFSITE_DRIVE_TOKEN=1//one SNAPSHOTS='[]' DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=)
out=$(STEP=yearly run YEARLY_REPOSITORY=rclone:drive:twes-in/yearly OFFSITE_DRIVE_TOKEN=1//two TAGGED="yearly,$YEAR" DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=companies/c1/f1)
check "  one failed on a Drive whose access was renewed since: made again" $? 0 "$(calls)" " backup --json --tag yearly --tag $YEAR"
rm -rf "$O"; for id in a11a11 b22b22; do out=$(STEP=yearly run YEARLY_REPOSITORY=$Y REPOSITORY_ID=$id SNAPSHOTS='[]' DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=); done
check "  failed in one repository, then in another: both owed" 0 0 "$(tr '\n' ' ' < "$O/yearly.making")" "$YEAR a11a11 $YEAR b22b22"
out=$(STEP=yearly run YEARLY_REPOSITORY=$Y REPOSITORY_ID=a11a11 TAGGED="yearly,$YEAR" DUMP_KEYS=companies/c1/f1 SNAP_HOLDS=companies/c1/f1)
check "    back in the first: made again" $? 0 "$(calls)" " backup --json --tag yearly --tag $YEAR"
check "    the other's still owed, and it alone" 0 0 "[$(tr '\n' ' ' < "$O/yearly.making")]" "[$YEAR b22b22 ]"
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y REPOSITORY_ID= TAGGED="yearly,$YEAR"); check "  a repository naming no id: failed, not taken as made" $? 1 "$out" "names no id"
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR" CHECK_STATUS=1)
check "a yearly archive found damaged: failed, saying which" $? 1 "$(cat "$O/yearly" 2>&1)" "failed the yearly archives are damaged"
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y RESTIC_MISSING=1); check "a bucket that cannot be read: nothing made there" $? 1 "$out" "nothing made"
rm -rf "$O"; out=$(STEP=yearly run YEARLY_REPOSITORY=$Y TAGGED="yearly,$YEAR" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
check "a server's monitor told" $? 0 "$(calls)" "Sauvegardes_Annuelle/external"
P="AWS_ACCESS_KEY_ID=pc OFFSITE_PRUNE_KEY=dev OFFSITE_PRUNE_SECRET=s RESTIC_SHOW_KEY=1"
out=$(STEP=prune-offsite run $P OFFSITE_REPOSITORY=$Y TAGGED=yearly); check "a fourteen days' prune run on the yearly archives: refused" $? 1 "$out" "holds the yearly archives"
[[ "$(calls)" != *forget* && "$(calls)" != *unlock* ]]; check "  nothing removed" $? 0 "$(calls)" ""
out=$(STEP=prune-offsite run $P OFFSITE_REPOSITORY=$Y RESTIC_STATUS=1); check "  one it cannot read is not taken for an empty one" $? 1 "$(calls)" "snapshots"
[[ "$(calls)" != *forget* ]]; check "    nothing removed" $? 0 "$(calls)" ""
out=$(STEP=prune-yearly run $P YEARLY_REPOSITORY=$Y TAGGED=yearly); check "their own prune, under the developer's key: ten years kept" $? 0 "$(calls)" "-r $Y forget --host twes --group-by host --keep-within 10y --prune key=dev secret=s"
out=$(STEP=prune-yearly run YEARLY_REPOSITORY=$Y); check "  refused without that key" $? 1 "$out" "the bucket's prune key"
out=$(STEP=prune-yearly run $P); check "  and with no repository named" $? 1 "$out" "YEARLY_REPOSITORY"
# The copy a person keeps elsewhere, on a drive: written and read back whole while the drive is there.
rm -rf "$O"; out=$(STEP=yearly-copy run YEARLY_REPOSITORY=/yearly/twes-yearly RESTIC_MISSING=10 DUMP_KEYS= SNAP_HOLDS=)
check "a yearly archive on a drive: written there" $? 0 "$(calls)" "-r /yearly/twes-yearly backup --json --tag yearly --tag $YEAR --host twes /files|"
check "  and read back whole" 0 0 "$(calls)" "-r /yearly/twes-yearly --no-lock check --read-data|"
[[ ! -e "$O/yearly.ok" ]]; check "  never taken for the off-site one" $? 0 "$(ls "$O" 2>&1)" ""
out=$(STEP=yearly-copy run YEARLY_REPOSITORY=/yearly/twes-yearly DUMP_KEYS= SNAP_HOLDS= CHECK_STATUS=1); check "  a drive that gives back other bytes: failed" $? 1 "$out" "damaged"
out=$(STEP=yearly-copy run YEARLY_REPOSITORY=/yearly/twes-yearly YEARLY_YEAR=2031 DUMP_KEYS= SNAP_HOLDS=)
check "  the year twes asks for, the shop's, whatever this container's clock says" $? 0 "$(calls)$out" "archive of 2031 is written"
out=$(STEP=yearly-copy run); check "  nowhere named: refused" $? 1 "$out" "YEARLY_REPOSITORY"
done_all() { rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago files 0; done_ago archive-check 0; done_ago verify 30; done_ago restore-check 240; }
done_all; out=$(STEP=late run YEARLY_REPOSITORY=$Y OFFSITE_REPOSITORY=$Y); [[ "$out" != *yearly* ]]
check "before the first off-site copy no yearly one: a new computer may hold a lost shop's bucket" $? 0 "$out" ""
done_ago offsite 0; done_ago offsite-check 2; out=$(STEP=late run YEARLY_REPOSITORY=$Y OFFSITE_REPOSITORY=$Y); check "  then once a day" $? 0 "$out" "yearly 999"
check "    with the off-site copy's own time" 0 0 "$(grep '^yearly' <<<"$out")" " 43200"
done_ago yearly 2; done_ago yearly-tried 2; out=$(STEP=late run YEARLY_REPOSITORY=$Y OFFSITE_REPOSITORY=$Y); check "    and not again that day" $? 0 "[$out]" "[]"
done_ago files 2; out=$(STEP=late run); check "the files are late an hour after their last copy" $? 0 "$out" "files "
# Counted by the clock, which moves on while the step starts.
[[ "$out" =~ files\ 42[0-5][0-9]\ 14400 ]]; check "  told how late, and how late is too late" $? 0 "$out" ""

label='20261020-130501F_20261020-130512I'
info='[{"backup":[{"label":"20261019-010001F","type":"full"},{"label":"'$label'","type":"incr"}],"name":"twes"}]'
out=$(STEP=before-update run INFO_JSON="$info")
check "before an update, an incremental base backup marked as such" $? 0 "$(calls)" "pgbackrest --stanza=twes --type=incr --annotation=reason=before-update backup"
check "then the dump and the files, tagged, the backup's own label among the tags" 0 0 "$(calls)" "restic -o s3.bucket-lookup=dns backup --json --tag before-update --tag $label --host twes --stdin-filename /twes.dump"
check "  the files too, last, under both" 0 0 "$(calls)" "backup --json --tag before-update --tag $label --host twes /files|"
check "and it names the backup a restore goes back to" 0 0 "$out" "before-update: $label"
out=$(STEP="kept $label" run INFO_JSON="$info" TAGGED="$label"); check "asked for later: kept, its files under its label" $? 0 "$out" "kept: $label"
check "  the files' own copy asked for, never the dump's beside it" 0 0 "$(calls)" "--tag $label --path /files"
out=$(STEP="kept $label" run INFO_JSON="$info" TAGGED=before-update); check "  copied before copies carried it: under before-update" $? 0 "$out" "kept: before-update"
out=$(STEP="kept $label" run INFO_JSON="$info" TAGGED=nightly); check "  its files gone: no longer kept" $? 3 "$out" "are no longer kept"
out=$(STEP="kept $label" run INFO_JSON='[]' TAGGED="$label"); check "  the backup expired: no longer kept" $? 3 "$out" "is no longer kept"
out=$(STEP="kept $label" run PGBR_STATUS=5); check "  a repository that does not answer is no backup gone" $? 5 "$out" ""
out=$(STEP="kept latest" run INFO_JSON="$info"); check "  no label at all: refused" $? 1 "$out" "takes a backup's label"
out=$(STEP=before-update run PGBR_STATUS=5)
check "a base backup that fails stops the update before anything else" $? 5 "$out" ""
[[ "$(calls)" != *"restic"* ]]; check "and nothing is copied after it" $? 0 "$(calls)" ""
out=$(STEP=before-update run INFO_JSON='[]')
check "a backup it cannot name is a failure, never an update without a way back" $? 1 "$out" "names no backup"

# The dump and the files from one point: a file the dump names, removed before restic read the files (a removal ends
# its row, then its bytes), would come back named and missing. Every file the dump names is looked for in the snapshot.
count() { calls | grep -o -- "$1" | wc -l; }
rm -rf "$O"; out=$(STEP=copy run DUMP_KEYS="companies/c1/f1 companies/c1/f2" SNAP_HOLDS="companies/c1/f1 companies/c1/f2 companies/c2/f9")
check "the copy: the dump straight into restic, never on the disk" $? 0 "$(calls)" "restic -o s3.bucket-lookup=dns backup --json --tag nightly --host twes --stdin-filename /twes.dump --stdin-from-command -- "
check "  what it takes in is the dump itself" 0 0 "$(head -c 5 "$TMPDIR/dumped")" "PGDMP"
[[ "$(calls | tr '|' '\n' | grep '^pg_dump')" != *--file* && "$(calls)" != *"$TMPDIR/dump"* ]]; check "  no file of it written anywhere" $? 0 "$(calls)" ""
[[ -z "$(find "$TMPDIR" -maxdepth 1 -name 'names*')" ]]; check "  nor the names it holds left behind" $? 0 "$(ls "$TMPDIR")" ""
# A restore typed or printed by an earlier release takes the latest copy, whatever is in it, and restic restores nothing
# from the dump's with an exit of 0 (observed on 0.18.0): the files' is the last one made, always.
check "  the files after it, as a copy of their own" 0 0 "$(calls | tr '|' '\n' | grep ' backup ' | sed -n '$p')" "restic -o s3.bucket-lookup=dns backup --json --tag nightly --host twes /files"
check "  every file the dump names looked for in the files' copy" 0 0 "$(calls)" "restic -o s3.bucket-lookup=dns --no-lock ls --recursive 5a2 /files|"
[[ "$(count ' backup --json')" == 2 ]]; check "  found, taken once" $? 0 "$(calls)" ""
check "  then what is past 14 days pruned, all the shop's copies as one series" 0 0 "$(calls)" "forget --host twes --group-by host --keep-within 14d --prune"
rm -rf "$O"; out=$(STEP=copy run DUMP_KEYS="companies/c1/f1" SNAP_HOLDS="companies/c1/f1" DUMP_STATUS=1)
check "a dump that fails: nothing copied, the step failed" $? 1 "$(cat "$O/copy" 2>&1)" "failed copy exited 1"
[[ "$(calls)" != *"/files|"* && "$(calls)" != *forget* ]]; check "  and nothing pruned after it" $? 0 "$(calls)" ""
mkdir -p "$TMPDIR/dump"; touch "$TMPDIR/dump/twes.dump" "$TMPDIR/dump/twes.dump.part"
out=$(STEP=init run); check "the plain dump an earlier release left on the disk" $? 0 "$(ls -A "$TMPDIR/dump")" ""
[[ -z "$(ls -A "$TMPDIR/dump")" ]]; check "  removed as the service starts" $? 0 "$(ls -A "$TMPDIR/dump")" ""

# The files alone every hour: the database's changes leave every five minutes, the PDFs and photos beside it did once a day.
rm -rf "$O"; out=$(STEP=files run); check "the files copied by themselves" $? 0 "$(calls)" "restic -o s3.bucket-lookup=dns backup --tag files --host twes /files|"
[[ "$(calls)" != *pg_* && "$(calls)" != *forget* && -f "$O/files.ok" ]]; check "  the database not asked, nothing pruned, written down" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=copy run DUMP_KEYS="companies/c1/f1" SNAP_HOLDS="companies/c1/f1" DUMP_TAIL=20000)
check "a dump with more after the files' rows than a pipe holds: read to its end, the copy done" $? 0 "$out" "dump and files copied"
rm -rf "$O"; out=$(STEP=copy run DUMP_KEYS="companies/c1/f1 companies/c1/f2" SNAP_HOLDS_1="companies/c1/f1" SNAP_HOLDS="companies/c1/f1 companies/c1/f2")
check "a file the dump names gone from the snapshot: the dump and the files taken again" $? 0 "$out" "1 file the dump names was removed before the files were read: copied again"
[[ "$(count ' backup --json')" == 4 && "$(count 'pg_dump ')" == 2 ]]; check "  the dump with them" $? 0 "$(calls)" ""
check "  and the second found whole" 0 0 "$out" "dump and files copied (nightly)"
rm -rf "$O"; out=$(STEP=copy run DUMP_KEYS="companies/c1/f1 companies/c1/f2" SNAP_HOLDS="companies/c1/f1")
check "never found whole: the copy fails, saying why" $? 1 "$out" "1 file the dump names is still missing from the files after 3 copies"
check "  and where the way on is written" 0 0 "$out" "« A stored file is lost »"
[[ "$(count ' backup --json')" == 6 ]]; check "  after three tries" $? 0 "$(calls)" ""
[[ "$out" != *"dump and files copied"* ]]; check "  and claims nothing" $? 0 "$out" ""
# A disk lost between two copies of the files: the database comes back to its last minutes, naming files no copy holds.
# Named once and written down in the backups' folder, they no longer refuse the copies; any other still does.
rm -rf "$O" "$S"; mkdir -p "$S" "$TMPDIR/files/companies/c1"; echo pdf > "$TMPDIR/files/companies/c1/f1"
ROWS=$'companies/c1/f1 2026-10-21 08:00 Shop facture 1.pdf\ncompanies/c1/f2 2026-10-21 10:10 Shop facture 2.pdf\ncompanies/c1/f3 2026-10-21 10:40 Shop reçu taxi.jpg'
out=$(STEP=lost-files run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"); check "stored files lost: each named" $? 3 "$out" "lost: Shop, facture 2.pdf (2026-10-21 10:10 UTC)"
check "  how many, of how many" 0 0 "$out" "2 of the 3 files the database names are lost, 2 not written down"
[[ ! -e "$S/twes-lost-files" ]]; check "  nothing written down unasked" $? 0 "$out" ""
out=$(STEP="lost-files --record" run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"); check "  written down when asked" $? 0 "$(cat "$S/twes-lost-files")" $'companies/c1/f2\ncompanies/c1/f3'
[[ "$(cat "$S/twes-lost-files")" != *facture* ]]; check "    by their keys alone, no name in the folder" $? 0 "$(cat "$S/twes-lost-files")" ""
out=$(STEP=lost-files run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"); check "  still named afterwards" $? 0 "$out" "lost: Shop, reçu taxi.jpg (2026-10-21 10:40 UTC)"
out=$(STEP=copy run DUMP_KEYS="companies/c1/f1 companies/c1/f2 companies/c1/f3" SNAP_HOLDS="companies/c1/f1"); check "  the copy goes on without them" $? 0 "$out" "dump and files copied"
out=$(STEP=copy run DUMP_KEYS="companies/c1/f1 companies/c1/f3 companies/c1/f4" SNAP_HOLDS="companies/c1/f1"); check "  one more missing: refused all the same" $? 1 "$out" "1 file the dump names is still missing"
out=$(STEP=lost-files run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"$'\ncompanies/c1/f4 2026-10-22 09:00 Shop devis.pdf'); check "  and told apart from those written down" $? 3 "$out" "3 of the 4 files the database names are lost, 1 not written down"
out=$(STEP="lost-files --record" run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"$'\ncompanies/c1/f4 2026-10-22 09:00 Shop devis.pdf'); check "  written down beside the others" $? 0 "$(wc -l < "$S/twes-lost-files")" "3"
out=$(STEP="lost-files --record" run FILES_DIR="$TMPDIR/files" FILE_ROWS_DOWN=1); check "  a database that does not answer: said, the list left as it was" $? 1 "$out$(wc -l < "$S/twes-lost-files")" "the database did not say which files it names"
rm -rf "$S"; out=$(STEP="lost-files --record" run FILES_DIR="$TMPDIR/files" FILE_ROWS="$ROWS"); check "  a server, with no backups' folder: beside the steps' outcomes" $? 0 "$(cat "$O/lost-files")" "companies/c1/f2"
mkdir -p "$S"; out=$(STEP=lost-files run FILES_DIR="$TMPDIR/files" FILE_ROWS="companies/c1/f1 2026-10-21 08:00 Shop facture 1.pdf"); check "no file lost: said" $? 0 "$out" "every file the database names is there (1)"
rm -rf "$O"; out=$(STEP=copy run RESTIC_STATUS=1)
check "a backup that fails fails the copy" $? 1 "$out" ""
[[ "$(count ' backup --json')" == 1 ]]; check "  without trying again" $? 0 "$(calls)" ""

# Each step writes down how it ended, monitor or not: what due reads, and what a shop's twes tick alerts on.
rm -rf "$O"; out=$(STEP=full run)
check "a step that worked is written down as such" $? 0 "$(cat "$O/full" 2>&1)" " ok"
[[ -s "$O/full.ok" ]]; check "  with the moment of its last success" $? 0 "" ""
out=$(STEP=diff run PGBR_STATUS=2)
check "a step that failed is written down with why" 0 0 "$(cat "$O/diff" 2>&1)" "failed diff exited 2"
[[ ! -e "$O/diff.ok" ]]; check "  and no success is claimed for it" $? 0 "" ""

# A server restored from a backup answers pg_isready while it replays its WAL, and takes no backup, dump or stanza until
# it is promoted: every step that reads the live database waits for one that takes writes. The wait's seconds pass at once.
printf '#!/usr/bin/env bash\necho "sleep $*" >> "$TMPDIR/calls"\n' > "$TMPDIR/bin/sleep"; chmod +x "$TMPDIR/bin/sleep"
for step in full diff copy before-update init; do
  rm -rf "$O"; out=$(STEP=$step run RECOVERING_FOR=3 DUMP_KEYS= SNAP_HOLDS= INFO_JSON='[{"backup":[{"label":"20261202-010000F"}]}]')
  check "$step on a server still replaying: waits until it takes writes" $? 0 "$(calls)" "pg_is_in_recovery()|sleep 1|"
  first=$(calls | tr '|' '\n' | grep -n -m1 -E 'pgbackrest --stanza=twes (--type|stanza-create)|pg_dump' | cut -d: -f1)
  # The fourth check is the first to find it taking writes; before-update checks again for its own copy, later.
  writable=$(calls | tr '|' '\n' | grep -n pg_is_in_recovery | sed -n 4p | cut -d: -f1)
  [[ -n "$first" && -n "$writable" && "$writable" -lt "$first" ]]; check "  and only then reads it" $? 0 "$(calls)" ""
done
rm -rf "$O"; out=$(STEP=full run RECOVERING_FOR=999)
check "a server replaying past the wait: the step fails, saying why" $? 1 "$out" "still replaying"
[[ "$(calls)" != *"--type=full"* ]]; check "  and takes no backup of it" $? 0 "$(calls)" ""
rm -f "$TMPDIR/bin/sleep"

# The weekly read-back. pgBackRest's verify exits 0 whatever it finds: its verdict is what it prints. restic's check
# reads no stored data unless told to: a damaged pack of the files' repository passed for months.
rm -rf "$O"; out=$(STEP=verify run RESTIC_REPOSITORY=/backup/restic)
check "a healthy read-back is done" $? 0 "$(cat "$O/verify" 2>&1)" " ok"
check "  pgBackRest asked for its verdict" 0 0 "$(calls)" "--output=text --verbose verify|"
check "  the files' data read whole from a shop's own folder" 0 0 "$(calls)" " check --read-data|"
check "  and says what was read" 0 0 "$out" "the database's repository read back whole, the files' whole"
for says in error '' 'ok, more or less'; do
  rm -rf "$O"; out=$(STEP=verify run VERIFY_SAYS="${says:-?}")
  check "a repository pgBackRest finds damaged while exiting 0 (status: ${says:-nothing}): failed" $? 1 "$(cat "$O/verify" 2>&1)" "failed the database's repository is damaged"
  [[ ! -e "$O/verify.ok" && "$out" != *"read back whole"* ]]; check "  and claims nothing" $? 0 "$out" ""
  check "  the files' repository read all the same" 0 0 "$(calls)" " check --read-data"
done
rm -rf "$O"; out=$(STEP=verify run CHECK_STATUS=1)
check "a damaged files' repository: failed" $? 1 "$(cat "$O/verify" 2>&1)" "failed the files' repository is damaged"
# A bucket is read over the line, and paid by some providers: a quarter a week, the whole in four weeks, each success
# passing to the next part and a failure staying on its own, so damage is told until it is mended.
B=s3:https://bucket.test:443/b/restic
rm -rf "$O"; parts=''
for _ in 1 2 3 4 5; do out=$(STEP=verify run RESTIC_REPOSITORY=$B); parts+=$(calls | grep -oE 'subset=[0-9/]+')' '; done
[[ "$parts" == "subset=1/4 subset=2/4 subset=3/4 subset=4/4 subset=1/4 " ]]; check "a bucket: a quarter of the files' data a week, the next one each time" $? 0 "$parts" ""
check "  said as such, never as whole" 0 0 "$out" "part 1 of 4 of the files'"
out=$(STEP=verify run RESTIC_REPOSITORY=$B CHECK_STATUS=1); out=$(STEP=verify run RESTIC_REPOSITORY=$B)
check "  a part found damaged is read again, not passed over" $? 0 "$(calls)" "subset=2/4"
rm -rf "$O"; out=$(STEP=verify run RESTIC_REPOSITORY=/backup/restic BACKUP_READ_PARTS=8)
check "  how many parts is the values' to say" $? 0 "$(calls)" "subset=1/8"
for wrong in 0 many 257; do
  out=$(STEP=verify run BACKUP_READ_PARTS=$wrong); check "  a number of parts restic cannot make ($wrong): refused" $? 1 "$out" "BACKUP_READ_PARTS=$wrong"
done
# A damaged repository found is told once a day, never read again every half hour.
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago restore-check 240
out=$(STEP=due run VERIFY_SAYS=error); out=$(STEP=due run VERIFY_SAYS=error)
[[ "$(calls)" != *" verify"* ]]; check "a read-back that failed waits a day, rather than every half hour" $? 0 "$(calls)" ""
done_ago verify-tried 25; out=$(STEP=due run VERIFY_SAYS=error); check "  and runs again the next day" $? 1 "$(calls)" " verify"

# The off-site copy read back: nothing read it but the restore after a computer is lost. A share a day, so that a shop's
# line and the steps' lock are held minutes; without a lock, as the computer's key could never remove it.
OFF=s3:https://bucket.test:443/b/offsite
rm -rf "$O"; out=$(STEP=offsite-check run OFFSITE_REPOSITORY=)
check "no off-site copy, nothing to read back" $? 0 "$out" "off-site copy off"
[[ -z "$(calls)" ]]; check "  and touches nothing" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=offsite-check run OFFSITE_REPOSITORY=$OFF)
check "the off-site copy read back, a share of it, leaving no lock" $? 0 "$(calls)" "-r $OFF --no-lock check --read-data-subset=1/28|"
out=$(STEP=offsite-check run OFFSITE_REPOSITORY=$OFF); check "  the next share the next time" $? 0 "$(calls)" "subset=2/28"
out=$(STEP=offsite-check run OFFSITE_REPOSITORY=$OFF BACKUP_OFFSITE_READ_PARTS=5); check "  as many as the values say" $? 0 "$(calls)" "subset=3/5"
out=$(STEP=offsite-check run OFFSITE_REPOSITORY=$OFF CHECK_STATUS=1)
check "an off-site copy found damaged: failed, saying which" $? 1 "$(cat "$O/offsite-check" 2>&1)" "failed the off-site copy is damaged"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago offsite 0; done_ago offsite-check 21; done_ago restore-check 240
out=$(STEP=due run OFFSITE_REPOSITORY=$OFF); check "a day since the off-site copy was read back: read" $? 0 "$(calls)" "--no-lock check --read-data-subset"
out=$(STEP=due run OFFSITE_REPOSITORY=$OFF); [[ "$(calls)" != *"--read-data-subset"* ]]; check "  and once a day" $? 0 "$(calls)" ""
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240
out=$(STEP=due run OFFSITE_REPOSITORY=$OFF RESTIC_STATUS=1); [[ "$(calls)" != *"--read-data-subset"* ]]
check "an off-site copy never made is not read back" $? 0 "$(calls)" ""

# What waits for the archive is told while pgBackRest still holds it: past 4 GB it drops the pile, which only the hole says.
rm -rf "$O"; out=$(STEP=archive-check run WAITING=70 MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
check "a gigabyte of changes waiting for the archive: told as an outcome of its own" $? 0 "$(cat "$O/archive-waiting" 2>&1)" " failed 1120 MB of changes wait for the archive"
check "  and on the base backups' line of a server's monitor" 0 0 "$(calls)" "success=false --data-urlencode error=1120 MB of changes wait"
told=$(cat "$O/archive-waiting"); sleep 1.1
out=$(STEP=archive-check run WAITING=90); [[ "$(cat "$O/archive-waiting")" == "$told" ]]; check "  told once while it lasts" $? 0 "$(cat "$O/archive-waiting")" ""
rm -rf "$O.held"; cp -r "$O" "$O.held"
out=$(STEP=archive-check run WAITING=90 PGBR_STATUS=5); check "  told though the archive itself does not answer" $? 5 "$out" "1440 MB"
out=$(STEP=archive-check run WAITING=3); check "  over: its line says so" $? 0 "$(cat "$O/archive-waiting")" " ok 48 MB wait"
rm -rf "$O" "$O.held"; out=$(STEP=archive-check run WAITING=3); [[ ! -e "$O/archive-waiting" ]]; check "a few waiting: nothing told" $? 0 "$out" ""
rm -rf "$O"; out=$(STEP=archive-check run WAITING=70 ARCHIVE_WAITING_LIMIT=2048); [[ ! -e "$O/archive-waiting" ]]; check "  how many is the values' to say" $? 0 "$out" ""
rm -rf "$O"; out=$(STEP=archive-check run WAITING=many); check "  a database that does not say how many: failed, never none" $? 1 "$out" "does not say how many"

# Past archive-push-queue-max pgBackRest drops the changes waiting and answers PostgreSQL that they are archived
# (observed on 2.60.1), so the deep health turns green over a hole no restore crosses. Only the archive shows it.
base() { echo '[{"archive":[{"database":{"id":1},"id":"18-1","max":"0","min":"0"}],"backup":[{"archive":{"start":"000000010000000000000002","stop":"000000010000000000000003"},"label":"20261019-010001F"},{"archive":{"start":"'"$1"'","stop":"'"$1"'"},"label":"20261020-010001D"}],"name":"twes"}]'; }
whole="18-1/0000000100000000000000FE@1796000000 18-1/0000000100000000000000FF@1796000300 18-1/000000010000000100000000@1796000600 18-1/000000010000000100000001@1796000900"
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$whole" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 0000000100000000000000FE)")
check "an archive with every segment: nothing found" $? 0 "$out" "the archive holds every change"
[[ "$(calls)" != *" backup"* && ! -e "$O/archive-hole" ]]; check "  no backup taken for it, no hole told" $? 0 "$(calls)" ""
holed="18-1/0000000100000000000000FE@1796000000 18-1/000000010000000100000001@1796000900"
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 0000000100000000000000FE)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
check "segments missing between two others: a hole, told as an outcome of its own" $? 0 "$(cat "$O/archive-hole" 2>&1)" " failed the archive misses the changes written between 2026-11-30 00:53 and 2026-11-30 01:08 UTC"
check "  a base backup taken at once, so that later moments restore" 0 0 "$(calls)" "pgbackrest --stanza=twes --type=incr --annotation=reason=archive-hole backup"
check "  a server's monitor told, on the base backups' line" 0 0 "$(calls)" "success=false --data-urlencode error=the archive misses the changes"
check "  at its endpoint" 0 0 "$(calls)" "Sauvegardes_Base/external"
[[ "$(calls)" != *"success=true"* ]]; check "  never told green by it: the night's own backup says that" $? 0 "$(calls)" ""
told=$(cat "$O/archive-hole")
out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 000000010000000100000001)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
[[ $? -eq 0 && "$(calls)" != *" backup|"* && "$(calls)" != *curl* && "$(cat "$O/archive-hole")" == "$told" ]]
check "  told once: the next hour, a backup past it made, nothing more" $? 0 "$(calls) $(cat "$O/archive-hole")" ""
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 0000000100000000000000FE)" PGBR_STATUS=0)
out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 0000000100000000000000FE)")
check "  while no backup is past it, one is tried again" $? 0 "$(calls)" "--annotation=reason=archive-hole backup"
out=$(STEP=archive-check run ARCHIVE="$whole" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 0000000100000000000000FE)")
check "  once the hole has left the window, its line says so" $? 0 "$(cat "$O/archive-hole")" " ok the archive holds every change again"
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="18-1/0000000100000000000000FE@1796000000" LAST_WAL=000000010000000100000003 INFO_JSON="$(base 0000000100000000000000FE)")
check "the last segments PostgreSQL was told are archived not there: a hole up to now" $? 0 "$(cat "$O/archive-hole" 2>&1)" " failed the archive misses the changes written between 2026-11-30 00:53 and "
# After an outage the asynchronous push goes on past a segment it failed, which PostgreSQL still holds and tries again: a
# gap past the last one it was told is archived is a segment on its way, not a hole.
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=0000000100000000000000FE INFO_JSON="$(base 0000000100000000000000FE)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
check "a gap past the last segment PostgreSQL was told of: still to come, no hole" $? 0 "$out" "the archive holds every change"
[[ ! -e "$O/archive-hole" && "$(calls)" != *" backup"* && "$(calls)" != *curl* ]]; check "  none told, no base backup taken" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=0000000100000000000000FF INFO_JSON="$(base 0000000100000000000000FE)")
check "  but a gap that starts at one it was told of is a hole" $? 0 "$(cat "$O/archive-hole" 2>&1)" " failed the archive misses the changes"
# After a base backup the last one told is its label, named by the segment it starts in; every one before was told too.
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001.00000028.backup INFO_JSON="$(base 0000000100000000000000FE)")
check "a backup's label the last one told: a hole before it is told" $? 0 "$(cat "$O/archive-hole" 2>&1)" " failed the archive misses the changes"
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=0000000100000000000000FE.00000028.backup INFO_JSON="$(base 0000000100000000000000FE)")
[[ $? -eq 0 && ! -e "$O/archive-hole" ]]; check "  one after it is not" $? 0 "$out" ""
# A crash empties PostgreSQL's account of what it archived, until the next segment: nothing is judged meanwhile, neither
# a hole told nor one told before said to be over.
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL= INFO_JSON="$(base 0000000100000000000000FE)")
check "nothing told as archived since a crash: the look left to the next run" $? 0 "$out" "looked at again at the next run"
[[ ! -e "$O/archive-hole" && "$(calls)" != *" backup"* ]]; check "  no hole told, no backup taken" $? 0 "$(calls)" ""
echo "2026-11-30T01:45:00Z failed the archive misses" > "$O/archive-hole"; out=$(STEP=archive-check run ARCHIVE="$whole" LAST_WAL=)
check "  and a hole told before not said to be over" $? 0 "$(cat "$O/archive-hole")" "failed the archive misses"
# The outage that made the hole may keep the monitor out of reach too: this heartbeat comes once, and the night's good
# base backup would leave nothing missing for the monitor to notice.
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 000000010000000100000001)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat CURL_STATUS=7)
check "a hole the monitor did not take: the look itself did not fail" $? 0 "$out" "the monitor did not take the Base heartbeat"
told=$(cat "$O/archive-hole")
out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 000000010000000100000001)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
check "  told it again at the next run" $? 0 "$(calls)" "success=false --data-urlencode error=the archive misses the changes written between 2026-11-30 00:53"
[[ "$(cat "$O/archive-hole")" == "$told" ]]; check "  the outcome a shop's tick mails left as it was: one mail" $? 0 "$(cat "$O/archive-hole")" ""
out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 000000010000000100000001)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
[[ "$(calls)" != *curl* ]]; check "  and once it took it, no more" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE="$holed" LAST_WAL=000000010000000100000001 INFO_JSON="$(base 000000010000000100000001)" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat CURL_STATUS=7)
out=$(STEP=archive-check run ARCHIVE="$whole" LAST_WAL=000000010000000100000001 MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
out+=$(STEP=archive-check run ARCHIVE="$whole" LAST_WAL=000000010000000100000001 MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat)
[[ "$out" == *"holds every change"* && "$(calls)" != *curl* ]]; check "  nor one gone from the archive's window meanwhile" $? 0 "$(calls)" ""
# A restore starts a timeline from the segment it left, and an upgraded stanza an archive of its own: no hole either.
rm -rf "$O"; out=$(STEP=archive-check run LAST_WAL=000000010000000000000001 INFO_JSON="$(base 000000020000000000000005)" \
  ARCHIVE="18-1/000000010000000000000004@1796000000 18-1/000000010000000000000005@1796000300 18-1/000000010000000000000006@1796000600 18-1/000000020000000000000005@1796000900 18-2/000000010000000000000001@1796000900")
[[ $? -eq 0 && ! -e "$O/archive-hole" ]]; check "a restore's new timeline is no hole" $? 0 "$out" ""
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE= LAST_WAL=000000010000000000000005)
check "an archive listing nothing though PostgreSQL archived: the repository is not there, failed, no hole claimed" $? 1 "$out" "lists no segment"
[[ ! -e "$O/archive-hole" && "$(calls)" != *" backup"* ]]; check "  and no backup started into it" $? 0 "$(calls)" ""
rm -rf "$O"; out=$(STEP=archive-check run ARCHIVE= LAST_WAL=); check "a server that archived nothing yet: nothing to find" $? 0 "$out" "nothing archived yet"
rm -rf "$O"; out=$(STEP=archive-check run PGBR_STATUS=5); check "an archive that cannot be listed: failed" $? 5 "$(cat "$O/archive-check" 2>&1)" "failed"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240; done_ago archive-check 1
out=$(STEP=due run); check "an hour since the archive was looked at: looked at" $? 0 "$(calls)" "repo-ls"
out=$(STEP=due run); [[ "$(calls)" != *"repo-ls"* ]]; check "  and not again within the hour" $? 0 "$(calls)" ""

# due: what a computer switched off at night runs once it is on, each step once its last success is older than its period.
rm -rf "$O"; before=$(date +%s); out=$(STEP=due run)
check "nothing done yet: a full backup first" $? 0 "$(calls)" "pgbackrest --stanza=twes --type=full backup"
ran='' word=''; [[ -f "$O/due" ]] && read -r ran word < "$O/due"; [[ "$ran" =~ ^[0-9]+$ && "$ran" -ge "$before" && "$word" == ran ]]
check "  and the schedule writes down that it ran, which twes tick reads to know it is alive" $? 0 "$(cat "$O/due" 2>&1)" ""
check "  then the copy" 0 0 "$(calls)" "pg_dump"
check "  then both repositories read back" 0 0 "$(calls)" " verify|"
[[ "$(calls)" != *"--type=diff"* && "$(calls)" != *"offsite"* ]]; check "  and no differential, nor the off-site copy while it is off" $? 0 "$(calls)" ""

rm -rf "$O"; done_ago full 30; done_ago copy 1; done_ago verify 30; done_ago restore-check 1
out=$(STEP=due run)
check "a day since the full backup: a differential" $? 0 "$(calls)" "--type=diff backup"
[[ "$(calls)" != *"--type=full"* && "$(calls)" != *"pg_dump"* && "$(calls)" != *" verify|"* ]]
check "  and nothing whose last success is recent" $? 0 "$(calls)" ""

rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30
out=$(STEP=due run); [[ "$(calls)" != *"pgbackrest --stanza=twes --type"* ]]
check "a differential two hours old: no base backup" $? 0 "$(calls)" ""

rm -rf "$O"; done_ago full 200; done_ago diff 2; done_ago copy 2; done_ago verify 30
out=$(STEP=due run); check "a full backup older than a week: a full one, whatever the differentials" $? 0 "$(calls)" "--type=full backup"

# What a clock that ran ahead leaves in the repository: labels on days still to come, before which none is given.
rm -rf "$O"; done_ago full 30; out=$(STEP=diff run CLOCK_REFUSES="diff incr")
check "a differential refused for one dated ahead: a full one instead" $? 0 "$(calls)" "--type=diff backup|pgbackrest --stanza=twes --type=full backup"
check "  said" 0 0 "$out" "full backup done"
[[ -f "$O/full.ok" && "$(cat "$O/diff")" == *" ok" ]]; check "  counted as the week's, the step done" $? 0 "$(cat "$O/diff")" ""
out=$(STEP=before-update run CLOCK_REFUSES="diff incr" INFO_JSON='[{"backup":[{"label":"20261202-010000F"}]}]')
check "the backup before an update, an export or a reset: a full one too, marked as its own" $? 0 "$(calls)" "--type=full --annotation=reason=before-update backup"
check "  its label given" 0 0 "$out" "before-update: 20261202-010000F"
rm -rf "$O"; out=$(STEP=full run CLOCK_REFUSES=full)
check "a full backup refused for one dated ahead: failed, a differential taken meanwhile" $? 106 "$(calls)" "--type=full backup|pgbackrest --stanza=twes --type=diff backup"
check "  in its own words, the way out named" 0 0 "$(cat "$O/full")" "failed the database's last full backup is dated on a day still to come (a clock that ran ahead), and pgBackRest takes no other until then: docs/RUNBOOK.md « A shop's clock ran ahead »; a differential one a day meanwhile"
out=$(STEP=full run CLOCK_REFUSES=full); [[ "$(calls)" != *"--type=diff"* ]]; check "  the differential once a day, though the step is tried each half hour" $? 0 "$(calls)$(cat "$O/full")" "a differential one a day meanwhile"
rm -rf "$O"; out=$(STEP=full run CLOCK_REFUSES="full diff incr"); check "  nothing it takes: failed, said without that comfort" $? 106 "$(cat "$O/full")" "and no differential one either"
rm -rf "$O"; out=$(STEP=full run PGBR_STATUS=55); [[ "$(calls)" != *"--type=diff"* ]]; check "any other failure stays its own" $? 0 "$(cat "$O/full")" "failed full exited 55"

rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 30; done_ago verify 200
out=$(STEP=due run); check "a week since the last read-back: read back" $? 0 "$(calls)" " verify|"

# A clock that ran ahead wrote its successes on days still to come; set right again, those ages read below zero, and
# every step would wait for the clock to catch up, weeks without a backup. A success after now is no success to rely on.
rm -rf "$O"; done_ago full -720; done_ago diff -720; done_ago copy -720; done_ago verify -720
out=$(STEP=due run); check "successes dated after now (a clock that ran ahead): a full backup" $? 0 "$(calls)" "--type=full backup"
check "  the copy" 0 0 "$(calls)" "pg_dump"
check "  and the read-back" 0 0 "$(calls)" " verify|"

rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30
out=$(STEP=due run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite)
check "the off-site copy switched on, never made: made" $? 0 "$(calls)" "-r s3:https://bucket.test:443/b/offsite backup"
[[ "$(calls)" != *" forget "* ]]; check "  and never pruned from here" $? 0 "$(calls)" ""

# A lost computer loses what the bucket lacks: the folder goes off site every hour.
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago offsite 1
out=$(STEP=due run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite)
check "an hour since the off-site copy: copied again" $? 0 "$(calls)" "-r s3:https://bucket.test:443/b/offsite backup"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago offsite 0
out=$(STEP=due run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite); [[ "$(calls)" != *"offsite backup"* ]]
check "an off-site copy just made: not again" $? 0 "$(calls)" ""
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago offsite 2
out=$(STEP=due run OFFSITE_REPOSITORY=s3:https://bucket.test:443/b/offsite OFFSITE_EVERY=86400); [[ "$(calls)" != *"offsite backup"* ]]
check "the period is a parameter: once a day, two hours is not due" $? 0 "$(calls)" ""

rm -rf "$O"; out=$(STEP=due run PGBR_STATUS=2)
check "a base backup that fails fails the run" $? 1 "$out" "failed"
check "  and the copy still runs" 0 0 "$(calls)" "pg_dump"

# The month's restore check: the latest backup restored into a folder of its own, never the server's, started with
# archiving off (promoted, it begins a timeline of its own, which must never reach the repository the next restore
# reads), every table and index checked and every row read, then stopped and removed, whatever happened.
rm -rf "$O"; out=$(STEP=restore-check run)
check "the restore check restores the latest into its own folder, archiving off" $? 0 "$(calls)" "pgbackrest --stanza=twes --pg1-path=$C --archive-mode=off --spool-path=/tmp restore"
check "  its folder and its socket's made for the database's user" 0 0 "$(calls)" "install -d -o postgres -g postgres -m 0700 $C $C.socket"
check "  starts it with archiving off, on a socket of its own" 0 0 "$(calls)" "pg_ctl -D $C -l $C.log -w -t 3600 -o -c archive_mode=off -c listen_addresses= -c port=5499 -c unix_socket_directories=$C.socket start"
check "  checks every table and index once it has left recovery" 0 0 "$(calls)" "pg_is_in_recovery()|pg_amcheck -h $C.socket -p 5499 -U twes --all --heapallindexed --install-missing"
check "  reads every row" 0 0 "$(calls)" "pg_dump -h $C.socket -p 5499 -U twes -d twes --format=custom --no-sync --file=/dev/null"
check "  then stops it" 0 0 "$(calls)" "pg_ctl -D $C -m fast -w stop"
[[ ! -e "$C" && ! -e "$C.log" ]]; check "  and removes it" $? 0 "$(ls -a "$TMPDIR")" ""
[[ "$(calls)" != *"/var/lib/postgresql/data"* ]]; check "  never naming the server's own data" $? 0 "$(calls)" ""
check "  written down as done" 0 0 "$(cat "$O/restore-check" 2>&1)" " ok"
[[ -s "$O/restore-check.ok" && -s "$O/restore-check-tried.ok" ]]; check "  with its success and its try" $? 0 "$(ls "$O")" ""
rm -rf "$O"; out=$(STEP=restore-check run AMCHECK_STATUS=2)
check "a check that finds damage fails, saying so" $? 2 "$(cat "$O/restore-check" 2>&1)" "failed restore-check exited 2"
check "  its server stopped all the same" 0 0 "$(calls)" "pg_ctl -D $C -m fast -w stop"
[[ ! -e "$C" ]]; check "  and its folder removed" $? 0 "" ""
[[ ! -e "$O/restore-check.ok" && -s "$O/restore-check-tried.ok" ]]; check "  tried, never claimed" $? 0 "$(ls "$O")" ""
# A shop's copy served to its twes tick, which runs the application's data check on it (RESTORE_CHECK_SERVES,
# compose.backup-local.yaml): reachable on the compose network once its own checks pass, the steps' lock let go meanwhile
# (tick's update waits for that lock), until tick says what the check found or the wait ends. What it found is an
# outcome of its own, restore-check-data, which tick reads with the others and tells when it failed.
served() { env PATH="$TMPDIR/bin:$PATH" OUTCOME_DIRECTORY="$O" bash "$SCRIPT" served "$@" 2>&1; }
serve() { # the wait, then what tick says
  rm -rf "$O"; STEP=restore-check run RESTORE_CHECK_SERVES=1 RESTORE_CHECK_SERVE_FOR="$1" > "$TMPDIR/served.out" & serving=$!
  for _ in $(seq 100); do [[ -f "$O/restore-check.serving" ]] && break; sleep 0.1; done
}
serve 20
check "a shop's copy is served once its checks pass, saying where" 0 0 "$(cat "$O/restore-check.serving" 2>&1)" " 5499"
check "  on the compose network" 0 0 "$(calls)" "-c listen_addresses='*' -c port=5499"
flock -n "$TMPDIR/lock" true; check "  the steps' lock let go while it waits, its server holding none of it" $? 0 "" ""
out=$(served clean); check "tick's word taken" $? 0 "$out" ""
wait "$serving"; check "  the check ends once tick has said, saying what" $? 0 "$(cat "$TMPDIR/served.out")" "the application's data check on the copy: clean"
check "  written down as an outcome of its own" 0 0 "$(cat "$O/restore-check-data" 2>&1)" " ok clean"
[[ ! -e "$O/restore-check.serving" && ! -e "$O/restore-check.served" ]]; check "  its marks gone with it" $? 0 "$(ls "$O")" ""
check "  its server stopped and removed as ever" 0 0 "$(calls)" "pg_ctl -D $C -m fast -w stop"
check "  the restore check itself done" 0 0 "$(cat "$O/restore-check" 2>&1)" " ok"
serve 20; out=$(served found 3); wait "$serving"
check "what the data check found on the copy: a failed outcome, which tick tells" 0 0 "$(cat "$O/restore-check-data" 2>&1)" " failed the application's data check found 3 on the restored copy"
check "  the restore check itself still done" 0 0 "$(cat "$O/restore-check" 2>&1)" " ok"
serve 20; out=$(served not-run); wait "$serving"
check "a data check tick could not run: said, never a failure" 0 0 "$(cat "$O/restore-check-data" 2>&1)" " not run by twes tick"
# Its lock let go and taken again while it serves: dated by when it first took it.
rm -rf "$O"; printf '#!/usr/bin/env bash\n[[ "$*" != *-d* ]] || exec %q "$@"\ngrep -q "pg_dump -h" "$TMPDIR/calls" 2>/dev/null && at="2026-06-02 03:20Z" || at="2026-06-02 01:40Z"\nexec %q -d "$at" "$@"\n' "$(command -v date)" "$(command -v date)" > "$TMPDIR/bin/date"; chmod +x "$TMPDIR/bin/date"
out=$(STEP=restore-check run TZ=UTC RESTORE_CHECK_SERVES=1 RESTORE_CHECK_SERVE_FOR=0); check "a served restore check: dated by when it began" $? 0 "$(cat "$O/restore-check")" "2026-06-02T01:40:00Z ok"
check "  what the data check found, by when it was said" 0 0 "$(cat "$O/restore-check-data")" "2026-06-02T03:20:00Z not run"
rm "$TMPDIR/bin/date"
rm -rf "$O"; out=$(STEP=restore-check run RESTORE_CHECK_SERVES=1 RESTORE_CHECK_SERVE_FOR=20 AMCHECK_STATUS=2)
[[ ! -e "$O/restore-check-data" ]]; check "a copy its own checks find damaged is never served" $? 0 "$(cat "$O/restore-check" 2>&1)" "failed"
rm -rf "$O"; out=$(STEP=restore-check run RESTORE_CHECK_SERVES=1 RESTORE_CHECK_SERVE_FOR=1)
check "no tick within the wait: the restore check still done, the data check said not run" $? 0 "$out" "no twes tick checked the copy's data within 1 s"
check "  written down so" 0 0 "$(cat "$O/restore-check-data" 2>&1)" " not run: no twes tick checked the copy's data within 1 s"
[[ ! -e "$O/restore-check.serving" ]]; check "  its mark gone" $? 0 "$(ls "$O")" ""
check "  the restore check written down as done" 0 0 "$(cat "$O/restore-check" 2>&1)" " ok"
rm -rf "$O"; out=$(served found 3)
check "a word while no copy is served is refused" $? 1 "$out" "no copy is served"
serve 20; out=$(served 'found three'); code=$?; served clean > /dev/null; wait "$serving"
check "a word tick does not say is refused" $code 1 "$out" "clean, found <count> or not-run"
rm -rf "$O"; out=$(STEP=restore-check run); [[ ! -e "$O/restore-check-data" ]]
check "a server's restore check serves nothing and says no data check" $? 0 "$(ls "$O")" ""
out=$(STEP=restore-check run DB_SIZE=1000000 AVAIL=1000)
check "too little room for the check: refused, saying how much it needs" $? 1 "$out" "needs 1250000 bytes"
[[ "$(calls)" != *" restore"* ]]; check "  before restoring anything" $? 0 "$(calls)" ""
mkdir -p "$C"; echo 4242 > "$C/postmaster.pid"
out=$(STEP=restore-check run)
check "a killed check's server and folder: stopped and removed first" $? 0 "$(calls)" "pg_ctl -D $C -m fast -w stop|"
[[ "$(calls)" == *"-w stop|"*"--pg1-path=$C"*" restore"* ]]; check "  before the restore" $? 0 "$(calls)" ""

rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30
out=$(STEP=due run); check "a shop never checked: a restore check" $? 0 "$(calls)" "--pg1-path=$C"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240
out=$(STEP=due run); [[ "$(calls)" != *"--pg1-path"* ]]; check "checked ten days ago: not again" $? 0 "$(calls)" ""
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 744
out=$(STEP=due run); check "a month since: checked" $? 0 "$(calls)" "--pg1-path=$C"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 744
out=$(STEP=due run AMCHECK_STATUS=2)
out=$(STEP=due run); [[ "$(calls)" != *"--pg1-path"* ]]; check "  a check that failed waits a day, rather than every half hour" $? 0 "$(calls)" ""
done_ago restore-check-tried 25
out=$(STEP=due run); check "  and runs again the next day" $? 0 "$(calls)" "--pg1-path=$C"

# A shop's twes tick asks late which steps are past their period: each with the seconds since it fell due and its own
# time limit, read where due reads them. It takes no lock: a tick must never wait behind a twelve-hour off-site copy.
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 30; done_ago verify 200; done_ago restore-check 240
out=$(STEP=late run); [[ "$out" =~ (^|$'\n')copy\ 3600[0-2]\ 14400($'\n'|$) ]]
check "late names a step past its period, the seconds since it fell due and its time limit" $? 0 "$out" ""
[[ "$out" =~ (^|$'\n')verify\ 11520[0-2]\ 14400($'\n'|$) ]]; check "  the week's read-back too" $? 0 "$out" ""
[[ "$out" != *full* && "$out" != *diff* && "$out" != *restore-check* ]]; check "  and no step within its period" $? 0 "$out" ""
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago files 0; done_ago verify 30; done_ago restore-check 240; done_ago offsite 2; done_ago offsite-check 1; done_ago archive-check 0
out=$(STEP=late run OFFSITE_REPOSITORY=$OFF); [[ "$out" =~ (^|$'\n')offsite\ 420[0-2]\ 43200($'\n'|$) ]]
check "  the off-site copy switched on, under its own limit" $? 0 "$out" ""
echo "$OFF" > "$O/offsite.place"; done_ago offsite 0; out=$(STEP=late run OFFSITE_REPOSITORY=$OFF); [[ "$out" != *offsite\ * ]]; check "  a copy just made there: not late" $? 0 "$out" ""
echo rclone:drive:new > "$O/offsite.place"; out=$(STEP=late run OFFSITE_REPOSITORY=$OFF); check "  one just made elsewhere: late as one never made" $? 0 "$out" "offsite 999"
out=$(STEP=late run); [[ -z "$out" ]]; check "  nothing while it is off and every other step is within its period" $? 0 "$out" ""
out=$(STEP=late run OFFSITE_REPOSITORY=$OFF OFFSITE_EVERY=soon); check "  a period that is no number: refused" $? 1 "$out" "OFFSITE_EVERY"
rm -rf "$O"; out=$(STEP=late run BACKUP_STEP_LIMIT=60); [[ "$out" =~ (^|$'\n')copy\ [0-9]+\ 60($'\n'|$) ]]
check "  a step never done is late, under the limit the values set" $? 0 "$out" ""
( exec 9> "$TMPDIR/lock"; flock 9; sleep 20 ) & holder=$!
for _ in {1..100}; do flock -n "$TMPDIR/lock" true 2>/dev/null || break; sleep 0.05; done
started=$SECONDS; out=$(STEP=late run); status=$?; kill "$holder"; wait "$holder" 2>/dev/null
((SECONDS - started < 5)); check "  answered at once while a step holds the steps' lock" $? 0 "$status $out" "copy"
# late and due read the same periods and conditions: in each case the steps late names are exactly the steps due runs.
agree() { # the case, then the run's values
  local named ran before f
  named=$(STEP=late run "${@:2}" | cut -d' ' -f1 | sort | tr '\n' ' ')
  before=$(cd "$O" 2>/dev/null && grep -H . -- *.ok)
  STEP=due run "${@:2}" > /dev/null
  # A step ran when its last success changed (a success dated after now stays as it was when its step does not run).
  ran=$(cd "$O" && for f in *.ok; do grep -qxF -e "$f:$(< "$f")" <<<"$before" || basename "$f" .ok; done | grep -vE -e "-tried$" | sort | tr '\n' ' ')
  [[ "$named" == "$ran" ]]; check "late and due agree: $1" $? 0 "late: $named; due: $ran" ""
}
rm -rf "$O"; agree "a shop never backed up" OFFSITE_REPOSITORY=$OFF
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 30; done_ago verify 200; done_ago restore-check 240
agree "a day's copy and the week's read-back"
rm -rf "$O"; done_ago full 200; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240
agree "a full backup a week old"
rm -rf "$O"; done_ago full 30; done_ago diff 30; done_ago copy 2; done_ago verify 30; done_ago restore-check 744
agree "a differential and the month's restore check"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240; done_ago offsite 2
agree "the off-site copy" OFFSITE_REPOSITORY=$OFF
rm -rf "$O"; done_ago full -720; done_ago diff -720; done_ago copy -720; done_ago verify -720
agree "successes dated after now"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 200; done_ago verify-tried 2; done_ago restore-check 240; done_ago archive-check 2
agree "a read-back that failed two hours ago, and the archive's hour"
rm -rf "$O"; done_ago full 30; done_ago diff 2; done_ago copy 2; done_ago verify 30; done_ago restore-check 240; done_ago offsite 0; done_ago offsite-check 30
agree "the off-site copy's read-back" OFFSITE_REPOSITORY=$OFF

out=$(STEP=run run BACKUP_SCHEDULE=due)
check "a shop's schedule runs due every half hour" $? 0 "$(calls)" "supercronic -passthrough-logs /etc/twes-backup/crontab.due"
out=$(STEP=run run)
check "a server keeps the nightly schedule" $? 0 "$(calls)" "supercronic -passthrough-logs /etc/twes-backup/crontab|"
out=$(STEP=run run BACKUP_SCHEDULE=weekly)
check "a schedule of another name is refused" $? 1 "$out" "BACKUP_SCHEDULE"

# A run with little to do stops the schedule's keeper as it starts: a sleep it left behind held the run's output open for
# five minutes, and supercronic waits on that output. The keeper's own lines, stopped at a moment that moves: one time in
# fourteen left one before, so any of 300 holds this output for its whole minute.
keeper=$(awk '/^  \($/ { f = 1 } f { print } f && /^  \) &$/ { exit }' "$SCRIPT")
[[ "$keeper" == *DUE_BEAT* ]]; check "the schedule's keeper is found in the script" $? 0 "$keeper" ""
started=$SECONDS
out=$(put() { :; }; export DUE_BEAT=60.$$ OUTCOME_DIRECTORY=$TMPDIR
  for i in {1..300}; do
    eval "$keeper"
    for ((j = 0; j < i % 60 * 25; j++)); do :; done
    kill "$!"; wait "$!"
  done 2>&1)
pkill -x -f "sleep 60.$$"
((SECONDS - started < 55)); check "  stopped as it starts, 300 times: its output is let go each time" $? 0 "$((SECONDS - started)) s" ""

echo "backup steps: $pass passed, $fail failed"
((fail == 0))
