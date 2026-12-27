#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/infra/postgres/backup/twes-backup
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

# The backup's tools answer with STEP_STATUS; curl writes down how it was called and answers with CURL_STATUS.
mkdir -p "$TMPDIR/bin"
# STEP_SLEEP makes each call hang that long first, as a network gone mid-upload does; with STEP_MARK, only the first
# call hangs, and says it started by making that file.
# The wait for a server that takes writes is answered first, as a running primary: what these cases fail is the step.
for tool in gosu restic; do printf '#!/usr/bin/env bash\ncase " $* " in *" pg_isready "*) exit 0 ;; *pg_is_in_recovery*) echo f; exit 0 ;; *pg_ls_archive_statusdir*) echo "${WAITING:-0}"; exit 0 ;; esac\n[[ -z "${STEP_SLEEP:-}" ]] || [[ -n "${STEP_MARK:-}" && -e "${STEP_MARK:-}" ]] || { [[ -z "${STEP_MARK:-}" ]] || : > "$STEP_MARK"; sleep "$STEP_SLEEP"; }\n[[ -z "${STEP_KILLED:-}" ]] || kill -9 $$\n%s\nexit "${STEP_STATUS:-0}"\n' \
  "[[ \" \$* \" != *' verify '* ]] || echo \"status: \${VERIFY_SAYS:-ok}\"
[[ \" \$* \" != *' cat config '* ]] || echo '{\"id\": \"0ff5e7\"}'
[[ \" \$* \" != *' backup --json '* ]] || { : > \"\$DUMP_NAMES\"; echo '{\"message_type\":\"summary\",\"snapshot_id\":\"5a1\"}'; }" > "$TMPDIR/bin/$tool"; done
printf '#!/usr/bin/env bash\nprintf "%%s\\n" "$@" > "%s/curl.args"\nexit "${CURL_STATUS:-0}"\n' "$TMPDIR" > "$TMPDIR/bin/curl"
chmod +x "$TMPDIR/bin/"*
# Bounded itself: a step that is not bounded must read red here, never hang the suite.
run() { rm -f "$TMPDIR/curl.args"; env PATH="$TMPDIR/bin:$PATH" MONITOR_URL="${URL-https://monitor.test}" MONITOR_HEARTBEAT_TOKEN="${TOKEN-beat}" OUTCOME_DIRECTORY="$TMPDIR/outcome" BACKUP_FOLDER="$TMPDIR" BACKUP_LOCK="$TMPDIR/backup.lock" DUMP_DIR="$TMPDIR/dump" DUMP_NAMES="$TMPDIR/dump.names" "$@" timeout 60 bash "$SCRIPT" "${STEP:-full}" 2>&1; }
called() { [[ -f "$TMPDIR/curl.args" ]] && tr '\n' ' ' < "$TMPDIR/curl.args"; }
echo "backup heartbeat"

out=$(STEP=full run); check "a full backup that worked exits 0" $? 0 "$out" "full backup done"
check "and tells the monitor's base heartbeat it worked" 0 0 "$(called)" "success=true"
check "with its token" 0 0 "$(called)" "Authorization: Bearer beat "
check "at its endpoint" 0 0 "$(called)" " https://monitor.test/api/v1/endpoints/Sauvegardes_Base/external "

out=$(STEP=diff run); check "a differential feeds the same base heartbeat" 0 0 "$(called)" "Sauvegardes_Base/external"

out=$(STEP=full run STEP_STATUS=3); check "a backup that failed exits with its own status" $? 3 "$out" ""
check "and tells the monitor it failed, and why" 0 0 "$(called)" "success=false --data-urlencode error=full exited 3"

out=$(STEP=copy run); check "the nightly copy has its own heartbeat" $? 0 "$(called)" "Sauvegardes_Copie/external"
out=$(STEP=files run); check "and the files' hourly one" $? 0 "$(called)" "Sauvegardes_Fichiers/external"
out=$(STEP=files run STEP_STATUS=1); check "  failed: told" $? 1 "$(called)" "success=false --data-urlencode error=files exited 1"
out=$(STEP=yearly run YEARLY_REPOSITORY=/yearly); check "and the yearly archive" $? 0 "$(called)" "Sauvegardes_Annuelle/external"
out=$(STEP=yearly run); [[ -z "$(called)" ]]; check "  none where no copy leaves: no heartbeat to raise an alert" $? 0 "$(called)" ""
out=$(STEP=archive-check run WAITING=100); check "too many changes waiting for the archive: told on the base's line" 0 0 "$(called)" "success=false --data-urlencode error=1600 MB of changes wait for the archive"
out=$(STEP=verify run); check "so does the weekly verify" $? 0 "$(called)" "Sauvegardes_Relecture/external"
# pgBackRest's verify exits 0 on a damaged repository: its verdict is in what it prints.
out=$(STEP=verify run VERIFY_SAYS=error); check "a damaged repository found by a verify exiting 0: the monitor told it failed, and why" $? 1 "$(called)" "success=false --data-urlencode error=the database's repository is damaged"
check "  on the read-back's line" 0 0 "$(called)" "Sauvegardes_Relecture/external"

out=$(STEP=full run CURL_STATUS=7); check "a monitor that does not answer never fails the backup" $? 0 "$out" "did not take the Base heartbeat"

out=$(URL='' STEP=full run); check "without a monitor (development, the drill) the step still runs" $? 0 "$out" "full backup done"
[[ -z "$(called)" ]]; check "and no heartbeat is sent" $? 0 "" ""

out=$(TOKEN='' STEP=full run); check "a monitor named without its token is refused" $? 1 "$out" "MONITOR_HEARTBEAT_TOKEN"

out=$(STEP=init run); [[ -z "$(called)" ]]; check "preparing the bucket sends no heartbeat" $? 0 "$out" ""

# Every step ends within its time: one that hangs fails as itself, rather than holding the lock every later step and an
# update's own copy wait on, and the schedule goes on.
rm -rf "$TMPDIR/outcome"; started=$SECONDS
out=$(STEP=copy run BACKUP_STEP_LIMIT=2 STEP_SLEEP=30); status=$?
check "a step past its time limit is stopped and fails" "$status" 124 "$out" "copy stopped after its time limit of 2 s"
((SECONDS - started < 20)); check "  within its time, not the hang's" $? 0 "$((SECONDS - started)) s" ""
check "  its outcome written down as failed, saying why" 0 0 "$(cat "$TMPDIR/outcome/copy" 2>/dev/null)" "failed copy stopped after its time limit of 2 s"
check "  and the monitor told it failed" 0 0 "$(called)" "success=false"
[[ ! -f "$TMPDIR/outcome/copy.ok" ]]; check "  never written down as done, so the schedule runs it again" $? 0 "$(ls "$TMPDIR/outcome")" ""
rm -rf "$TMPDIR/outcome"
out=$(STEP=copy run STEP_KILLED=1); check "a tool the machine killed for want of memory: failed as such" $? 137 "$out" "copy was killed before its time limit: the computer is probably out of memory"
check "  written down so, never as a limit to raise" 0 0 "$(cat "$TMPDIR/outcome/copy" 2>/dev/null)" "failed copy was killed before its time limit"
out=$(STEP=before-update run BACKUP_STEP_LIMIT=2 STEP_SLEEP=30); check "the copy before an update is bounded too" $? 124 "$out" "before-update stopped after its time limit of 2 s"
out=$(STEP=offsite run OFFSITE_REPOSITORY=s3:offsite.test/twes BACKUP_STEP_LIMIT=1 BACKUP_OFFSITE_LIMIT=20 STEP_SLEEP=2)
check "the off-site copy has its own, longer limit: a first upload takes hours" $? 0 "$out" "local folder copied off site"
out=$(STEP=copy run BACKUP_STEP_LIMIT=soon); check "a limit that is not a number of seconds is refused" $? 1 "$out" "BACKUP_STEP_LIMIT=soon: a number of seconds"

# While a step runs, the schedule says every few minutes that it is alive and which step it runs, so a long step is no
# stopped schedule; once done it says it ran.
rm -rf "$TMPDIR/outcome"
(STEP=due run BACKUP_STEP_LIMIT=2 DUE_BEAT=0.2 STEP_SLEEP=30 > "$TMPDIR/due.out") &
sleep 1.5; marker=$(cat "$TMPDIR/outcome/due" 2>/dev/null); wait
check "the schedule says it is alive while a step runs" 0 0 "$marker" " running full"
check "  and that it ran, once done" 0 0 "$(cat "$TMPDIR/outcome/due")" " ran"
check "  every step bounded, each failure written down" 0 0 "$(cat "$TMPDIR/outcome/copy" "$TMPDIR/outcome/verify" 2>/dev/null | tr '\n' '|')" "failed copy stopped after its time limit of 2 s|"
# The month's restore check done just now: its stand-in tools are not these.
rm -rf "$TMPDIR/outcome"; mkdir -p "$TMPDIR/outcome"; date +%s > "$TMPDIR/outcome/restore-check.ok"; started=$SECONDS
out=$(STEP=due run DUE_BEAT=300); status=$?
((status == 0 && SECONDS - started < 20)); check "the schedule's run hands its output back once done, its keeper gone with it" $? 0 "exit $status in $((SECONDS - started)) s" ""

# An outcome is written whole: twes tick reads the schedule's line and each step's while they are written again, and a
# `>` that empties the file before writing it let a read find nothing (CI, 2026-11-05: a stopped schedule's check
# skipped, a step's `.ok` read as never, so the step ran again).
rm -rf "$TMPDIR/outcome"
(STEP=due run BACKUP_STEP_LIMIT=1 DUE_BEAT=0.001 STEP_SLEEP=30 > /dev/null) &
for _ in {1..300}; do [[ -s "$TMPDIR/outcome/due" ]] && break; sleep 0.01; done
reads=0 torn=0; end=$((SECONDS + 2))
while ((SECONDS < end)); do c=$(< "$TMPDIR/outcome/due"); reads=$((reads + 1)); [[ -n "$c" ]] || torn=$((torn + 1)); done
wait
((reads > 100 && torn == 0)); check "the schedule's line is never read empty while it is written again" $? 0 "$reads reads, $torn empty" ""
writes=$(grep -nE '>>? *"?\$OUTCOME_DIRECTORY' "$SCRIPT")
[[ -z "$writes" ]]; check "  and no outcome is written but through the one that writes it whole" $? 0 "$writes" ""

# The service's start-up prepares both repositories while a step may already be running (a drill's, an update's): it
# takes the steps' lock, so restic never finds its repository locked by the other, and lets it go before the schedule.
mv "$TMPDIR/bin/restic" "$TMPDIR/restic.steps"
printf '#!/usr/bin/env bash\nflock -n "$BACKUP_LOCK" true && echo restic-unlocked >> "%s/lock.seen" || echo restic-locked >> "%s/lock.seen"\n' "$TMPDIR" "$TMPDIR" > "$TMPDIR/bin/restic"
printf '#!/usr/bin/env bash\nflock -n "$BACKUP_LOCK" true && echo schedule-unlocked >> "%s/lock.seen" || echo schedule-locked >> "%s/lock.seen"\n' "$TMPDIR" "$TMPDIR" > "$TMPDIR/bin/supercronic"
chmod +x "$TMPDIR/bin/restic" "$TMPDIR/bin/supercronic"
rm -f "$TMPDIR/lock.seen"
out=$(URL='' STEP=run run BACKUP_LOCK="$TMPDIR/backup.lock"); seen=$(tr '\n' ' ' < "$TMPDIR/lock.seen" 2>/dev/null)
check "the start-up prepares the repositories under the steps' lock" $? 0 "$seen" "restic-locked restic-locked"
[[ "$seen" != *restic-unlocked* ]]; check "and never outside it" $? 0 "$seen" ""
check "and the schedule starts with the lock let go" 0 0 "$seen" "schedule-unlocked"
mv "$TMPDIR/restic.steps" "$TMPDIR/bin/restic"

# A stop while a step runs: Docker sends the service SIGINT (the postgres image's STOPSIGNAL; TERM by hand), then kills it
# after its grace. supercronic waits for
# the job it runs and signals it nothing (probed on v0.2.51), so the step ran on until it was killed, its
# outcome never written and its tools' locks left. The service now stops the step: written down as stopped, which the
# schedule runs again and no alert reads as a failure, the monitor not told, and nothing else started after it.
cat > "$TMPDIR/bin/supercronic" <<'EOF'
#!/usr/bin/env bash
# As supercronic does: the job in a process group of its own; a stop ends the schedule, which waits for the job.
trap 'echo "schedule: stopping, waiting for the job"' TERM INT
STEP_SLEEP=12 STEP_MARK="$TMPDIR/step.started" setsid bash "$SCRIPT" "$JOB" &
job=$!
while [[ -e /proc/$job ]]; do wait "$job"; done
EOF
chmod +x "$TMPDIR/bin/supercronic"
# The service is started with SIGINT at its default: a bash started with `&` ignores it, and could not trap it.
stopped() { # job signal
  rm -rf "$TMPDIR/outcome" "$TMPDIR/step.started" "$TMPDIR/curl.args"
  env PATH="$TMPDIR/bin:$PATH" MONITOR_URL=https://monitor.test MONITOR_HEARTBEAT_TOKEN=beat OUTCOME_DIRECTORY="$TMPDIR/outcome" \
    BACKUP_LOCK="$TMPDIR/backup.lock" DUMP_DIR="$TMPDIR/dump" DUMP_NAMES="$TMPDIR/dump.names" SCRIPT="$SCRIPT" JOB="$1" env --default-signal=INT bash "$SCRIPT" run > "$TMPDIR/stop.out" 2>&1 &
  local service=$! _
  for _ in {1..300}; do [[ -e "$TMPDIR/step.started" ]] && break; sleep 0.05; done
  started=$SECONDS
  kill -"$2" "$service"
  wait "$service"
  took=$((SECONDS - started))
}
stopped copy INT
((took < 8)); check "Docker's stop while a step runs ends the step, not the grace" $? 0 "$took s (the step hangs 12 s)" ""
check "  its outcome written down as stopped" 0 0 "$(cat "$TMPDIR/outcome/copy" 2>/dev/null)" " stopped with the service"
[[ ! -f "$TMPDIR/outcome/copy.ok" ]]; check "  never as done, so the schedule runs it again" $? 0 "$(ls "$TMPDIR/outcome" 2>&1)" ""
[[ -z "$(called)" ]]; check "  and the monitor not told: no failure, and its missing heartbeat still alerts" $? 0 "$(called)" ""
stopped due TERM
((took < 8)); check "the schedule's run stopped mid-step by hand ends too" $? 0 "$took s" ""
check "  the step written down as stopped" 0 0 "$(cat "$TMPDIR/outcome/full" 2>/dev/null)" " stopped with the service"
[[ ! -e "$TMPDIR/outcome/copy" ]]; check "  and no later step started after the stop" $? 0 "$(ls "$TMPDIR/outcome" 2>&1)" ""
# A stop while the service prepares the repositories: the preparation finishes (a repository cut short half made reads
# as unreadable from then on), and no schedule starts, rather than the stop being lost and the service killed.
rm -rf "$TMPDIR/outcome" "$TMPDIR/step.started"
env PATH="$TMPDIR/bin:$PATH" MONITOR_URL= OUTCOME_DIRECTORY="$TMPDIR/outcome" BACKUP_FOLDER="$TMPDIR" BACKUP_LOCK="$TMPDIR/backup.lock" \
  STEP_SLEEP=2 STEP_MARK="$TMPDIR/step.started" SCRIPT="$SCRIPT" JOB=copy env --default-signal=INT bash "$SCRIPT" run > "$TMPDIR/stop.out" 2>&1 &
service=$!
for _ in {1..300}; do [[ -e "$TMPDIR/step.started" ]] && break; sleep 0.05; done
kill -INT "$service"; wait "$service"; status=$?
check "a stop while the service starts lets it prepare, then starts no schedule" "$status" 0 "$(cat "$TMPDIR/stop.out")" "stopped while starting: the schedule not started"
[[ "$(cat "$TMPDIR/stop.out")" != *schedule:* && ! -e "$TMPDIR/outcome" ]]; check "  no step run" $? 0 "$(cat "$TMPDIR/stop.out")" ""

echo "backup heartbeat: $pass passed, $fail failed"
((fail == 0))
