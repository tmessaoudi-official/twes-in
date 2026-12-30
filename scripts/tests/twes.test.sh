#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The shop's script (scripts/onprem/twes) over a checkout whose origin holds two release tags, with stand-ins for
# deploy.sh (it writes down how it was called and keeps the history as the real one does), curl (the edge's health and
# the mail relay) and the probes of the network address.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR
# Every case's fixture is made here and goes with it, each keyring's agents stopped first.
trap 'for g in "$TMPDIR"/*gnupg "$TMPDIR"/*/etc/release-keys; do [[ -d "$g" ]] && GNUPGHOME=$g gpgconf --kill all 2>/dev/null; done; rm -rf "$TMPDIR"' EXIT
# No input of the caller's: the docker below reads its own whole, and would wait for ever on one left open. A case that
# types something pipes it in.
exec < /dev/null
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
# None of the machine's own git settings: a developer's commit.gpgsign would sign the fixtures with a real key.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
# The developer's release key and a stranger's, each a throwaway with no passphrase in a keyring of its own.
newkey() { # keyring, name: prints the fingerprint
  mkdir -m 700 "$1"
  GNUPGHOME=$1 gpg --batch --quiet --pinentry-mode loopback --passphrase '' --quick-gen-key "$2 <$2@twes.test>" ed25519 sign never 2>/dev/null
  GNUPGHOME=$1 gpg --batch --with-colons --list-secret-keys | awk -F: '$1 == "fpr" { print $10; exit }'
}
DEV=$(newkey "$TMPDIR/dev-gnupg" release) OTHER=$(newkey "$TMPDIR/other-gnupg" stranger)
GNUPGHOME=$TMPDIR/dev-gnupg gpg --batch --armor --export "$DEV" > "$TMPDIR/release-key.asc"
GNUPGHOME=$TMPDIR/other-gnupg gpg --batch --armor --export "$OTHER" > "$TMPDIR/other-key.asc"
GNUPGHOME=$TMPDIR/dev-gnupg gpg --batch --armor --pinentry-mode loopback --passphrase '' --export-secret-keys "$DEV" > "$TMPDIR/secret-key.asc"
sign() { # repository, tag, by whom (SIGN_NEW for the newest: dev, the default, other or none), then its message's values
  local by=${3:-dev} message=$2${4:+$'\n\n'$4}
  case "$by" in
    dev) GNUPGHOME=$TMPDIR/dev-gnupg git -C "$1" tag -s -u "$DEV" "$2" -m "$message" ;;
    other) GNUPGHOME=$TMPDIR/other-gnupg git -C "$1" tag -s -u "$OTHER" "$2" -m "$message" ;;
    none) git -C "$1" tag -a "$2" -m "$message" ;;
  esac
}
OLD=v2026.10.20.1 NEW=v2026.10.21.1
LABEL=20261020-101500F_20261021-120000I
# What a release tag's message names, as scripts/release/tag-release.sh writes it.
IMAGES=$(for p in api web database; do printf 'TWES_%s_IMAGE=ghcr.io/x/twes-in-%s@sha256:%064d\n' "${p^^}" "$p" 0; done)
# 2026-10-21 12:30 UTC, 13:30 in Tunis.
NOON=1792585800

mkdir -p "$TMPDIR/bin" "$TMPDIR/stand-ins"
# deploy.sh: --release and --again keep releases/history as the real one does; --compose answers the backup's label, the
# application's console and the backups' outcomes as each case says.
cat > "$TMPDIR/stand-ins/deploy.sh" <<'EOF'
#!/usr/bin/env bash
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
mode=$1 values=$2; shift 2
records=$(dirname "$values")/releases; mkdir -p "$records"
rev=$(git -C "$root" rev-parse HEAD)
echo "LAN_HOST=${LAN_HOST:-} $mode $*" >> "$TMPDIR/deploy.calls"
# KILL_AT: the twes that called this killed as it makes the call holding these words, as a power cut would.
if [[ -n "${KILL_AT:-}" && "$mode $*" == *"$KILL_AT"* ]]; then kill -9 "$PPID"; exit 137; fi
case "$mode" in
  --release)
    # RELEASE_CUT: the update killed while it downloads, before any container is touched (fetch), while the containers
    # start (before), or once the release is written down and before its health is read (after), as a computer switched
    # off or a task's time limit would.
    if [[ -n "${RELEASE_CUT:-}" ]]; then
      [[ "$RELEASE_CUT" != before ]] || echo "$rev" > "$records/starting"
      [[ "$RELEASE_CUT" != after ]] || echo "t deployed $rev release" >> "$records/history"
      kill -9 "$PPID"; exit 137
    fi
    # FETCH_CUT: an image that does not come. REFUSES: what the release was given refused. Neither touches a container;
    # past them releases/starting is there until the containers answer, as the real one leaves it (RELEASE_EXIT).
    [[ -z "${FETCH_CUT:-}" ]] || { echo "deploy: an image could not be fetched" >&2; exit 75; }
    [[ -z "${REFUSES:-}" ]] || { echo "deploy: refused" >&2; exit 1; }
    echo "$rev" > "$records/starting"
    if [[ "${RELEASE_EXIT:-0}" == 0 ]]; then rm -f "$records/starting"; echo "t deployed $rev release" >> "$records/history"; else echo "t failed $rev release" >> "$records/history"; exit 1; fi ;;
  --prepare) [[ "${PREPARE_EXIT:-0}" == 0 ]] || exit "$PREPARE_EXIT"; echo "TWES_REVISION=$rev" > "$records/$rev.env" ;;
  --again)
    grep -q " $rev " "$records/history" 2>/dev/null || { echo "never deployed here" >&2; exit 1; }
    # Without the Tailscale name the shop publishes 443 on every address, refused while Tailscale holds it on its own.
    if [[ -s "$TMPDIR/serve" && -z "$(sed -n 's/^TAILNET_HOST=//p' "$TWES_VALUES")" ]]; then echo "failed to bind host port 0.0.0.0:443/tcp: address already in use" >&2; exit 1; fi
    # AGAIN_UNLOGGED: started, its line of history lost to a full disk, which stops nothing.
    if [[ -n "${AGAIN_UNLOGGED:-}" ]]; then exit 0; elif [[ "${AGAIN_EXIT:-0}" == 0 ]]; then echo "t started $rev again" >> "$records/history"; else echo "t failed $rev again" >> "$records/history"; exit 1; fi ;;
  --compose)
    # As the real one refuses a commit it holds no record of: only a release deployed or made ready here is reached.
    grep -qE " (deployed|started) $rev " "$records/history" 2>/dev/null || [[ -f "$records/$rev.env" ]] || { echo "deploy: refused — $rev was never deployed here" >&2; exit 1; }
    # Compose hands a container its caller's input on exec and run, and reads it whole: a call twes did not mean to feed
    # takes the answers typed or pasted after it (move-check, 2026-12-10). Each such call here eats its input as compose
    # does; a case that reads what it was fed finds it on its own input.
    case "$1" in exec | run) if [[ ! -t 0 ]]; then cat > "$TMPDIR/compose-input.$$"; exec < "$TMPDIR/compose-input.$$"; rm -f "$TMPDIR/compose-input.$$"; fi ;; esac
    # COMPOSE_MOVES: the drive holding that folder unplugged as the containers are stopped (stop or down).
    [[ -z "${COMPOSE_MOVES:-}" || ( "$*" != stop && "$*" != down ) ]] || mv "$COMPOSE_MOVES" "$COMPOSE_MOVES.away"
    case "$*" in
      "exec -T backup twes-backup before-update") [[ -n "${BACKUP_LABEL:-}" ]] || exit 1; echo "2026 twes-backup before-update: $BACKUP_LABEL" ;;
      "exec -T api bin/console app:installation:tell"*) echo "$*" >> "$TMPDIR/told"; [[ -z "${TELL_SAYS:-}" ]] || echo "$TELL_SAYS"; exit "${TELL_EXIT:-0}" ;;
      "exec -T api bin/console app:installation:sign-ins"*)
        echo "$*" > "$TMPDIR/sign-ins.asked"
        [[ "${SIGN_INS_EXIT:-0}" == 0 ]] || { echo "service \"api\" is not running" >&2; exit 1; }
        echo "${SIGN_INS:-failed=0 locked=0}" ;;
      # The web tier's access lines of the hour, WEB_LOG's (its \n written so).
      "logs --no-log-prefix --since 60m web") printf '%b' "${WEB_LOG:-}" ;;
      "exec -T api bin/console app:seed"*) { echo "$*"; cat; } > "$TMPDIR/seeded"; exit "${SEED_EXIT:-0}" ;;
      "exec -T api bin/console app:demo:switch-off-at-install"*) echo "$*" >> "$TMPDIR/demo-off"; [[ "${DEMO_EXIT:-0}" != 0 ]] || echo "${DEMO_SAYS:-demo switched off}"; exit "${DEMO_EXIT:-0}" ;;
      # Whether the backup before an update is still kept, and the tag its files were copied under (KEPT_TAG, the label by
      # default); KEPT_EXIT: 3 once it is gone, anything else when nothing answers.
      "exec -T backup twes-backup kept"*) [[ -z "${KEPT_EXIT:-}" ]] || exit "$KEPT_EXIT"; echo "2026 twes-backup kept: ${KEPT_TAG:-${*: -1}}" ;;
      # twes export: the backup folder (BACKUP_TREE, failing with BACKUP_TAR_FAILS; BACKUP_TAR_CHANGES: a file written
      # there meanwhile, which tar says by its status 1; whether the hold stood is kept),
      # PostgreSQL's major, the last migration, the counts, the edge's authority (EDGE_CA) and the release's images.
      "exec -T backup flock /tmp/twes-backup.lock tar -C /backup -cf - .") [[ -z "${BACKUP_TAR_FAILS:-}" ]] || exit 1
        [[ ! -f "$(dirname "$values")/state/hold" ]] || echo held > "$TMPDIR/held-while-read"; tar -C "$BACKUP_TREE" -cf - .; [[ -z "${BACKUP_TAR_CHANGES:-}" ]] || { echo "tar: ./pgbackrest: file changed as we read it" >&2; exit 1; } ;;
      # twes recover: the backups brought back into BACKUP_TREE (BRING_EXIT) or their folder looked at (FOLDER_EXIT); the
      # database replaying for as many readings as REPLAYS says, for ever at the same place when it is « stuck », then
      # ready, its last change at REPLAYED; whether it takes the values' password (OTHER_PASSWORD: not until it is given,
      # what psql read kept); whether the stored authenticators open (MFA_EXIT, MFA_SAYS).
      "run --rm --no-deps -T restore twes-backup bring-back")
        [[ "${BRING_EXIT:-0}" == 0 ]] || { mkdir -p "$BACKUP_TREE/pgbackrest" "$BACKUP_TREE/restic"; exit "$BRING_EXIT"; }
        mkdir -p "$BACKUP_TREE/pgbackrest" "$BACKUP_TREE/restic"; echo "${BRINGS_ID:-id}" > "$BACKUP_TREE/twes-in-backups.id" ;;
      "run --rm --no-deps -T restore twes-backup folder-check") exit "${FOLDER_EXIT:-0}" ;;
      *pg_is_in_recovery*) n=$(($(cat "$TMPDIR/replays" 2>/dev/null || echo 0) + 1)); echo "$n" > "$TMPDIR/replays"
        if [[ "${REPLAYS:-0}" == stuck ]]; then echo '1|0/3000|-'; elif ((n <= ${REPLAYS:-0})); then echo "1|0/300$n|-"; else echo "0|-|${REPLAYED--}"; fi ;;
      "exec -T postgres sh -c PGPASSWORD="*) [[ -z "${OTHER_PASSWORD:-}" || -f "$TMPDIR/password.sql" ]] ;;
      "exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qX") cat > "$TMPDIR/password.sql" ;;
      "run -T --rm --no-deps migrate bin/console app:keys:check-mfa"*) echo "${MFA_SAYS:-Every authenticator secret opens with this APP_MFA_KEY (2 stored).}"; exit "${MFA_EXIT:-0}" ;;
      "exec -T postgres sh -c"*) echo "${PG_MAJOR:-18}" ;;
      # The support grants naming an operator, ended before an older release runs again: the column asked (GRANT_COLUMN,
      # 1 by default), then the statement read and kept, each answering its count of GRANTS_ENDED in turn (0 by
      # default); PSQL_DOWN_AT, the release checked out when the database does not answer.
      "exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qtAX"*)
        at=$(git -C "$root" describe --exact-match --tags HEAD 2>/dev/null)
        [[ "$at" != "${PSQL_DOWN_AT:-none}" ]] || { echo "psql: connection refused" >&2; exit 2; }
        # The last migration an export names, read as the schema's owner.
        if [[ "$*" == *" -c "*doctrine_migration_versions* ]]; then echo 'DoctrineMigrations\Version20261114183314'; exit 0; fi
        if [[ "$*" == *" -c "* ]]; then echo "${GRANT_COLUMN:-1}"; exit 0; fi
        cat > "$TMPDIR/grants.sql"
        n=$(($(cat "$TMPDIR/grants.calls" 2>/dev/null || echo 0) + 1)); echo "$n" > "$TMPDIR/grants.calls"
        read -ra ended <<<"${GRANTS_ENDED:-0}"; echo "${ended[n - 1]:-0}" ;;
      # The migrations run as the schema's owner, whose address the api is never given: there they read the
      # development default and fail, as on a shop (move-check, 2026-12-10).
      "exec -T api bin/console doctrine:migrations"*) echo 'connection to server at "127.0.0.1", port 5433 failed: Connection refused' >&2; exit 1 ;;
      "exec -T api bin/console app:fiscal:inventory --json"*) echo '{"fiscal":true,"companies":[{"name":"Shop","fiscal":true}],"platform":[]}'; exit "${INVENTORY_EXIT:-3}" ;;
      "exec -T edge tar -C /data/caddy/pki/authorities -cf - local") [[ -n "${EDGE_CA:-}" ]] || exit 1; tar -C "$EDGE_CA" -cf - local ;;
      "config --images") [[ -z "${EXPORT_FOLDER:-}" ]] || find "$EXPORT_FOLDER" -type f -printf '%f\n' > "$TMPDIR/folder-seen"; for p in api web database; do printf 'ghcr.io/x/twes-in-%s@sha256:%064d\n' "$p" 0; done; echo gotenberg/gotenberg:8@sha256:dd ;;
      # twes reset: the counts (SUMMARY, exiting 3 when it names a fiscal record), the project, the emptying in place
      # (what it was given kept, EMPTY_EXIT), the backups moved aside in BACKUP_TREE as the container would, the new
      # stanza (INIT_EXIT).
      "exec -T api bin/console app:fiscal:inventory --summary"*)
        echo "${SUMMARY:-fiscal-records=0 fiscal-companies=0 companies=1}"; [[ "${SUMMARY:-}" != fiscal-records=[1-9]* ]] || exit 3 ;;
      "config --no-interpolate") printf 'name: twes-in\nservices:\n' ;;
      "run -T --rm --no-deps migrate bin/console app:platform:reset"*) { echo "$*"; cat; } > "$TMPDIR/emptied"
        # As the image's entrypoint and the command say it, all on one output: the wait, the question, then the record or why not.
        printf 'Waiting for the database...\n\n Type %s to go on:\n > \n' twes-in
        [[ "${EMPTY_EXIT:-0}" == 0 ]] || { echo ' [ERROR] Nothing emptied.'; exit "$EMPTY_EXIT"; }; echo '{"scope":"installation","mode":"in-place","tables":40,"files":3}' ;;
      # Docker makes a mounted folder that is not there, on the computer's own disk.
      "run -T --rm --no-deps restore sh -c"*) mkdir -p "$BACKUP_TREE"; script=${*: -1}; sh -c "${script//\/backup/$BACKUP_TREE}" ;;
      "run --rm --no-deps -T -v "*" backup twes-backup yearly-copy") echo "$*" > "$TMPDIR/yearly.ran"; exit "${YEARLY_EXIT:-0}" ;;
      "exec -T backup twes-backup init") exit "${INIT_EXIT:-0}" ;;
      # The steps past their period (LATE, `<step> <seconds> <limit>` a line); LATE_EXIT, an image that has no late yet.
      "exec -T backup twes-backup late")
        [[ -z "${LATE_EXIT:-}" ]] || { echo "usage: twes-backup run|init|full|diff|copy|verify" >&2; exit "$LATE_EXIT"; }
        printf '%b' "${LATE:-}" ;;
      # twes import: the edge's authority put back under EDGE_DIR as the container would, the database and files
      # restored (written down, RESTORE_EXIT), the chains (CHAIN_EXIT) and the data check (DATA_EXIT).
      "run -T --rm --no-deps --entrypoint sh edge -c"*) script=${*: -1}; sh -c "${script//\/data\/caddy/$EDGE_DIR}" ;;
      # A shop's edge has `sh -c` for its entrypoint, so a command given after its name is that shell's command string:
      # `edge sh -c '…'` runs a bare `sh`, which read the authority's tar as its script (move-check, 2026-12-10).
      "run -T --rm --no-deps edge"*) echo "sh: local/0000700: not found" >&2; exit 127 ;;
      # An image from before restore-files (NO_RESTORE_FILES) answers its usage.
      "run --rm --no-deps restore twes-backup restore-files"*) [[ -z "${NO_RESTORE_FILES:-}" ]] || exit 64; echo "$*" >> "$TMPDIR/restored"; exit "${RESTORE_EXIT:-0}" ;;
      "run --rm --no-deps restore gosu postgres pgbackrest"* | "run --rm --no-deps restore restic restore"*) echo "$*" >> "$TMPDIR/restored"; exit "${RESTORE_EXIT:-0}" ;;
      "exec -T api bin/console app:invoices:verify-chain"*) exit "${CHAIN_EXIT:-0}" ;;
      "exec -T api bin/console app:data:check"*) printf '%b' "${DATA_SAYS:-}"; exit "${DATA_EXIT:-0}" ;;
      # The stored files no copy held (LOST, twes-backup's lines); those not written down as lost (UNRECORDED) make it 3,
      # until it is told to write them down.
      "exec -T backup twes-backup lost-files"*) printf '%b' "${LOST:-}"; [[ "$*" != *--record ]] || touch "$TMPDIR/lost.recorded"; [[ -z "${UNRECORDED:-}" || -f "$TMPDIR/lost.recorded" ]] || exit 3 ;;
      # The data check on the copy the month's restore check serves: what it said (COPY_SAID) and its exit (COPY_EXIT);
      # what tick then tells the backup service.
      "exec -T -e DATABASE_URL_TEMPLATE="*" api bin/console app:data:check"*) echo "$*" >> "$TMPDIR/copy-checked"; printf '%b' "${COPY_SAID:-}"; exit "${COPY_EXIT:-0}" ;;
      "exec -T backup twes-backup served"*) echo "$*" >> "$TMPDIR/served"; exit "${SERVED_EXIT:-0}" ;;
      "exec -T backup sh -c"*)
        [[ -z "${OUTCOMES_DOWN:-}" ]] || exit 1
        # OUTCOME_DIR: twes's own script run against that folder, on the clock of whatever runs it, as the container does.
        if [[ -n "${OUTCOME_DIR:-}" ]]; then script=${*: -1}; sh -c "${script//\/var\/lib\/twes-backup\/outcome/$OUTCOME_DIR}"; exit; fi
        printf '%b' "${OUTCOMES:-}" ;;
    esac ;;
esac
EOF
# curl: the edge's root certificate, the deep health (503 for the release named in BAD, or every release when ALL_BAD, or
# for the first HEALTH_FAILS reads, as a container stopped and started again; never for the first HEALTH_OK; on the checks
# FAILING, or FAILING_NEW for the new release, with FAILED or FAILED_NEW failed messages; the header read on its input kept), and the
# relay, whose message and netrc it keeps. EDGE_FAILS: the first asks for the root certificate the edge, starting, refuses.
cat > "$TMPDIR/bin/sync" <<'EOF'
#!/usr/bin/env bash
# SYNC_FAILS: a drive that does not take what waits for a path holding these words.
echo "$*" >> "$TMPDIR/sync.calls"
[[ -z "${SYNC_FAILS:-}" || "$*" != *"$SYNC_FAILS"* ]] || { echo "sync: error syncing: Input/output error" >&2; exit 1; }
EOF
cat > "$TMPDIR/bin/curl" <<'EOF'
#!/usr/bin/env bash
echo "$*" >> "$TMPDIR/curl.calls"
out='' url='' upload='' netrc='' all="$*"
[[ "$*" != *"-H @-"* ]] || cat > "$TMPDIR/curl.header"
while (($#)); do
  case "$1" in -o) out=$2; shift ;; --url) url=$2; shift ;; --upload-file) upload=$2; shift ;; --netrc-file) netrc=$2; shift ;; http*) url=$1 ;; esac
  shift
done
case "$url" in
  */root.crt) asked=$(($(cat "$TMPDIR/edge.asked" 2>/dev/null || echo 0) + 1)); echo "$asked" > "$TMPDIR/edge.asked"
    ((asked > ${EDGE_FAILS:-0})) || exit 7; echo cert > "$out" ;;
  */api/health/deep)
    tag=$(git -C "$TWES_ROOT" describe --exact-match --tags HEAD 2>/dev/null)
    reads=$(($(cat "$TMPDIR/health.reads" 2>/dev/null || echo 0) + 1)); echo "$reads" > "$TMPDIR/health.reads"
    failing=${FAILING:-} failed=${FAILED:-1}
    if [[ "$tag" == "${NEW_TAG:-none}" ]]; then failing=${FAILING_NEW:-$failing} failed=${FAILED_NEW:-$failed}; fi
    if ((reads > ${HEALTH_OK:-0})) && { [[ -n "${ALL_BAD:-}" || "$tag" == "${BAD:-none}" ]] || ((reads <= ${HEALTH_FAILS:-0})); }; then if [[ -n "$failing" ]]; then echo "{\"status\":\"failing\",\"failing\":[$failing],\"readings\":{\"failedMessages\":$failed,\"oldestWaitingSeconds\":0,\"failedStartSteps\":[]}}" > "$out"; elif [[ "${STEP_FAILS:-}" == mixed ]]; then echo '{"status":"failing","failing":["queue","startSteps"],"readings":{"failedStartSteps":["app:invoices:seal-chain"],"oldestWaitingSeconds":0}}' > "$out"; elif [[ -n "${STEP_FAILS:-}" ]]; then echo '{"status":"warning","failing":["startSteps"],"readings":{"failedStartSteps":["app:invoices:seal-chain","app:platform:converge"],"oldestWaitingSeconds":0}}' > "$out"; [[ "$STEP_FAILS" == 503 ]] || { printf 200; exit 0; }; else echo '{"status":"failing","failing":["queue"]}' > "$out"; fi; printf 503
    else echo '{"status":"ok","failing":[]}' > "$out"; printf 200; fi ;;
  http://127.0.0.1:*/api/health) [[ -z "${DOOR_SHUT:-}" ]] || exit 7; echo '{"status":"ok"}' ;;
  # The Tailscale name answers once Tailscale has a rule for it, unless NAME_DEAD; localhost and the network's address
  # always, unless NETWORK_DEAD (never did from here) or DOORS_LOST names one lost once the Tailscale name is given.
  https://*.ts.net/api/health) host=${url#https://}; [[ -z "${NAME_DEAD:-}" ]] && grep -q "^${host%%/*}|" "$TMPDIR/serve" 2>/dev/null || exit 35; echo '{"status":"ok"}' ;;
  https://localhost/api/health | https://192.168.*/api/health) host=${url#https://}; host=${host%%/*}
    [[ -z "${NETWORK_DEAD:-}" || "$host" == localhost ]] || exit 7
    [[ "$host" != "${DOORS_LOST:-none}" || -z "$(sed -n 's/^\(TAILNET\|PUBLIC\)_HOST=//p' "$TWES_VALUES")" ]] || exit 7
    echo '{"status":"ok"}' ;;
  # The public name, asked at the public edge's port of this computer alone: a certificate once the name is given, unless
  # NO_CERTIFICATE. Where the internet's name servers say it leads (NAME_A, NAME_AAAA: addresses, or « none »), an alias before
  # them as a real answer has one; DNS_SAYS is their status when they could not tell, DNS_SILENT their silence.
  https://shop*.example.org/api/health) host=${url#https://}; host=${host%%/*}
    [[ -z "${NO_CERTIFICATE:-}" && "$all" == *"--connect-to $host:443:127.0.0.1:${PUBLIC_PORT:-8447} "* && "$(sed -n 's/^PUBLIC_HOST=//p' "$TWES_VALUES")" == *"$host" ]] || exit 60
    echo '{"status":"ok"}' ;;
  https://1.1.1.1/dns-query*) [[ -z "${DNS_SILENT:-}" ]] || exit 28
    [[ "$url" == *type=AAAA ]] && { kind=28 given=${NAME_AAAA:-none}; } || { kind=1 given=${NAME_A:-41.226.10.20}; }
    [[ -z "${DNS_SAYS:-}" ]] || { printf '{"Status":%s,"TC":false}\n' "$DNS_SAYS"; exit 0; }
    [[ "$given" != none ]] || { printf '{"Status": 3, "Question":[{"name":"shop.example.org","type":%s}]}\n' "$kind"; exit 0; }
    printf '{"Status": 0, "TC": false, "Question":[{"name":"shop.example.org","type":%s}],"Answer":[{"name":"shop.example.org","type":5,"TTL":300,"data":"box.example.net."}' "$kind"
    for one in $given; do printf ',\r\n {"name":"box.example.net","type":%s,"TTL":60,"data":"%s"}' "$kind" "$one"; done; printf ']}\n' ;;
  # Google, asked for a shop's Drive (its fields come on the input, kept in drive.asked): a code, DRIVE_CODE's error in its
  # place, then for each asking what DRIVE_ANSWERS says next, words apart: an error, « lost » for a connection that drops,
  # « granted » for an access, « other » for one to something else, « brief » for one that does not last.
  https://oauth2.googleapis.com/device/code) { cat; echo; } >> "$TMPDIR/drive.asked"
    [[ "${DRIVE_CODE:-}" != silent ]] || exit 6
    [[ -z "${DRIVE_CODE:-}" ]] || { printf '{\n  "error": "%s"\n}' "$DRIVE_CODE"; exit 0; }
    printf '{\n  "device_code": "AH-1Ng/3x",\n  "user_code": "GQVQ-JKEC",\n  "expires_in": %s,\n  "interval": %s,\n  "verification_url": "https://www.google.com/device"\n}' "${DRIVE_ENDS:-1800}" "${DRIVE_EVERY:-1}" ;;
  https://oauth2.googleapis.com/token) { cat; echo; } >> "$TMPDIR/drive.asked"
    n=$(($(cat "$TMPDIR/drive.tries" 2>/dev/null || echo 0) + 1)); echo "$n" > "$TMPDIR/drive.tries"
    read -ra said <<<"${DRIVE_ANSWERS:-granted}"; ((n <= ${#said[@]})) || n=${#said[@]}
    refresh=', "refresh_token": "1//03-aB_c.D~e+f="' scope=https://www.googleapis.com/auth/drive.file
    case "${said[n - 1]}" in
      lost) exit 28 ;;
      granted) ;;
      other) scope=https://www.googleapis.com/auth/drive.appdata ;;
      brief) refresh='' ;;
      *) printf '{\n  "error": "%s",\n  "error_description": "Said"\n}' "${said[n - 1]}"; exit 0 ;;
    esac
    printf '{\n  "access_token": "ya29.a0",\n  "expires_in": 3599%s,\n  "scope": "%s",\n  "token_type": "Bearer"\n}' "$refresh" "$scope" ;;
  https://api.ipify.org) [[ "${PUBLIC:-}" != silent ]] || exit 6; echo "${PUBLIC:-41.226.10.20}" ;;
  # One of the computer's own IPv6 addresses: nothing there, unless ANSWERS6 names the scheme that does.
  http://\[* | https://\[*) [[ "${ANSWERS6:-}" == "${url%%:*}" ]] || exit 7 ;;
  */api/auth/demo) [[ -z "${DEMO_SILENT:-}" ]] || { printf 000; exit 7; }; echo "{\"enabled\":${DEMO_OPEN:-false},\"countries\":[]}" > "$out"; printf 200 ;;
  smtp*) [[ -z "${MAIL_REFUSES:-}" ]] || ! grep -q "$MAIL_REFUSES" "$upload" || exit 55
    cp "$upload" "$TMPDIR/mail.eml"; cat "$upload" >> "$TMPDIR/mails"; cp "$netrc" "$TMPDIR/mail.netrc"; echo "$url" > "$TMPDIR/mail.url"; exit "${MAIL_EXIT:-0}" ;;
esac
EOF
printf '#!/usr/bin/env bash\n[[ -z "${NO_IP:-}" ]] || exit 127\nif [[ "$*" == "-6 "* ]]; then [[ "${IPV6:-}" != silent ]] || exit 1; for a in ${IPV6:-}; do echo "2: eth0    inet6 $a/64 scope global dynamic"; done; exit 0; fi\nif [[ "$*" == *address* ]]; then echo "1: lo    inet 127.0.0.1/8 scope host lo"; [[ -n "${NO_ROUTE:-}" ]] || echo "2: eth0    inet ${ADDRESS:-192.168.1.20}/24 brd 192.168.1.255 scope global eth0"; exit 0; fi\n[[ -z "${NO_ROUTE:-}" ]] || { echo "RTNETLINK answers: Network is unreachable" >&2; exit 2; }\necho "1.1.1.1 via 192.168.1.1 dev eth0 src ${ADDRESS:-192.168.1.20} uid 1000"\n' > "$TMPDIR/bin/ip"
# The computer's disks: its own, and a second one for any folder named second-disk or usb; two partitions of its own
# (…/partition) are one disk. NO_DISKS: a computer that cannot say, as macOS.
cat > "$TMPDIR/bin/findmnt" <<'EOF'
#!/usr/bin/env bash
[[ -z "${NO_DISKS:-}" ]] || exit 1
case "${*: -1}" in *second-disk* | *usb*) echo /dev/sdb1 ;; *partition*) echo /dev/sda3 ;; *) echo /dev/sda2 ;; esac
EOF
cat > "$TMPDIR/bin/lsblk" <<'EOF'
#!/usr/bin/env bash
case "${*: -1}" in /dev/sdb1) printf 'sdb1 part\nsdb disk\n' ;; *) printf '%s part\nsda disk\n' "$(basename "${*: -1}")" ;; esac
EOF
# powershell.exe: Windows' address, or asked its clock, Windows' time in seconds (WINDOWS_NOW, else the case's own); asked
# one of twes doctor's network probes, what its variable says, and nothing at all when it says « silent ».
cat > "$TMPDIR/bin/powershell.exe" <<'EOF'
#!/usr/bin/env bash
answer() { [[ "$1" == silent ]] || printf '%s\r\n' "$1"; }
case "$*" in
  *UtcNow*) [[ -n "${WINDOWS_NOW+set}" ]] || WINDOWS_NOW=$TWES_NOW; printf "%s\r\n" "$WINDOWS_NOW" ;;
  *NextHop*) answer "${GATEWAY:-192.168.1.1}" ;;
  *PrefixOrigin*ValidLifetime*) answer "${LEASE:-Dhcp 86400}" ;;
  *TraceRoute*) answer "${HOPS:-192.168.1.1 197.0.0.1 197.0.0.9}" ;;
  *"AddressFamily IPv6"*) answer "${IPV6:-none}" ;;
  *NetTCPConnection*) answer "${LISTENS6:-none}" ;;
  *NATUPnP*) answer "${UPNP:-off}" ;;
  *STANDBYIDLE*) answer "${SLEEP:-0}" ;;
  *Win32_Battery*) answer "${UPS:-none}" ;;
  *) printf "%s\r\n" "${ADDRESS:-192.168.1.30}" ;;
esac
EOF
# tailscale: its netcheck report, or nothing when TAILSCALE says « silent »; its status, written over lines as the real one
# writes it (TS_STATE, TS_NAME, TS_NO_CERTIFICATE, TS_ENDS); and serve, which keeps its rules in $TMPDIR/serve, one
# « <name>|<where it goes> », and opens nothing when SERVE_FAILS. What it was asked is in tailscale.calls.
cat > "$TMPDIR/bin/tailscale" <<'EOF'
#!/usr/bin/env bash
[[ "$*" == netcheck ]] || echo "$*" >> "$TMPDIR/tailscale.calls"
name=${TS_NAME:-shop-pc.tail0000.ts.net}
case "$*" in
  netcheck) [[ "${TAILSCALE:-}" != silent ]] || exit 1
    printf '\nReport:\n\t* UDP: true\n\t* IPv4: yes, 41.226.10.20:41641\n\t* IPv6: no, but OS has support\n\t* MappingVariesByDestIP: false\n\t* Nearest DERP: Frankfurt\n' ;;
  "status --json --peers=false") [[ -z "${TS_SILENT:-}" ]] || exit 1
    printf '{\r\n  "BackendState": "%s",\r\n  "Self": {\r\n    "DNSName": "%s."%s\r\n  },\r\n  "CertDomains": [%s]\r\n}\r\n' "${TS_STATE:-Running}" "$name" \
      "${TS_ENDS:+,\"KeyExpiry\": \"${TS_ENDS}T08:00:00Z\"}" "$([[ -n "${TS_NO_CERTIFICATE:-}" ]] || printf '\r\n    "%s"\r\n  ' "$name")" ;;
  "serve status --json") [[ -z "${SERVE_SILENT:-}" ]] || exit 1
    [[ -s "$TMPDIR/serve" ]] || { echo '{}'; exit 0; }
    printf '{\n  "TCP": {\n    "443": {\n      "HTTPS": true\n    }\n  },\n  "Web": {'; first=
    while IFS='|' read -r host goes; do printf '%s\n    "%s:443": {\n      "Handlers": {\n        "/": {\n          "Proxy": "%s"\n        }\n      }\n    }' "$first" "$host" "$goes"; first=,; done < "$TMPDIR/serve"
    printf '\n  }'; [[ -z "${FUNNEL:-}" ]] || printf ',\n  "AllowFunnel": {\n    "%s:443": true\n  }' "$name"; printf '\n}\n' ;;
  "serve --bg --https=443 "*) [[ -z "${SERVE_FAILS:-}" ]] || { echo "serve is refused here" >&2; exit 1; }; echo "$name|${*: -1}" >> "$TMPDIR/serve" ;;
  "serve --https=443 off") sed -i "/^$name|/d" "$TMPDIR/serve" ;;
  "set --unattended=true") exit "${UNATTENDED_EXIT:-0}" ;;
  *) echo "tailscale: unknown: $*" >&2; exit 2 ;;
esac
EOF
# docker: its daemon answers info once DOCKER_LATE tries have been made, never when it is "never"; asked its system, it
# names DOCKER_OS, Docker Engine's Ubuntu by default.
cat > "$TMPDIR/bin/docker" <<'EOF'
#!/usr/bin/env bash
# The images: loaded from an archive (kept), or pulled from the registry, which PULL_EXIT says does not answer.
# A saved image carries a name only when it was asked for by its tag; loaded, it answers by its digest only then, and
# where the archive kept that digest (OLD_STORE: a Docker of the older image store, which writes another).
if [[ "$1" == load ]]; then cat > "$TMPDIR/docker.loaded"; exit 0; fi
if [[ "$1 ${2:-}" == "image inspect" ]]; then
  [[ -z "${IMAGES_HERE:-}" ]] || exit 0
  [[ -s "$TMPDIR/docker.loaded" ]] && tar -xOf "$TMPDIR/docker.loaded" index.json | grep -qxF -e "${3%@*} ${3##*@}"; exit
fi
if [[ "$1" == tag ]]; then echo "$3 $2" >> "$TMPDIR/docker.tags"; exit "${TAG_EXIT:-0}"; fi
if [[ "$1" == rmi ]]; then shift; echo "$*" >> "$TMPDIR/docker.untagged"; exit 0; fi
if [[ "$1" == pull ]]; then echo "${*: -1}" >> "$TMPDIR/docker.pulled"; exit "${PULL_EXIT:-0}"; fi
if [[ "$1" == save ]]; then
  echo "$*" > "$TMPDIR/docker.save"; file=$3; shift 3; saved=$(mktemp -d)
  for name in "$@"; do
    digest=${name##*@}; [[ "$name" == *@* ]] || digest=$(awk -v n="$name" '$1 == n { d = $2 } END { sub(/.*@/, "", d); print d }' "$TMPDIR/docker.tags")
    [[ -z "${OLD_STORE:-}" ]] || digest=sha256:another
    if [[ "$name" == *@* ]]; then echo "- $digest"; else echo "${name%:*} $digest"; fi
  done > "$saved/index.json"
  tar -C "$saved" -cf "$file" index.json; rm -rf "$saved"; exit "${SAVE_EXIT:-0}"
fi
# Its volumes: each of VOLUMES there, removed one by one as asked (written down).
if [[ "$1" == volume ]]; then
  case "$2" in
    inspect) [[ " ${VOLUMES:-} " == *" $3 "* ]] && ! grep -qxF -e "$3" "$TMPDIR/volumes.removed" 2>/dev/null ;;
    rm) echo "$3" >> "$TMPDIR/volumes.removed" ;;
  esac
  exit
fi
[[ "$1" == info ]] || exit 0
tries=$(($(cat "$TMPDIR/docker.tries" 2>/dev/null || echo 0) + 1)); echo "$tries" > "$TMPDIR/docker.tries"
[[ "${DOCKER_LATE:-0}" != never ]] && ((tries > ${DOCKER_LATE:-0})) || { echo "Cannot connect to the Docker daemon" >&2; exit 1; }
[[ "$*" != *--format* ]] || echo "${DOCKER_OS:-Ubuntu 24.04.1 LTS}"
EOF
# gpg: the real one, but failing to write the file SEAL_FAILS names, as a full disk would, or to open anything when
# OPEN_FAILS is set, as an archive changed under it would.
printf '#!/usr/bin/env bash\n[[ -z "${SEAL_FAILS:-}" || "$*" != *"$SEAL_FAILS"* ]] || exit 2\n[[ -z "${OPEN_FAILS:-}" || "$*" != *--decrypt* ]] || exit 2\nexec %q "$@"\n' "$(command -v gpg)" > "$TMPDIR/bin/gpg"
# awk: the real one, but cut while it writes the values file again when VALUES_FULL is set, as a full disk would cut it.
printf '#!/usr/bin/env bash\nif [[ -n "${VALUES_FULL:-}" && "$*" == *TWES_K* ]]; then %q "$@" | head -c 100; echo "awk: No space left on device" >&2; exit 2; fi\nexec %q "$@"\n' "$(command -v awk)" "$(command -v awk)" > "$TMPDIR/bin/awk"
# sudo and systemctl: what they were asked is written down; systemctl fails when SYSTEMCTL_EXIT says so.
printf '#!/usr/bin/env bash\necho "sudo $*" >> "$TMPDIR/systemd.calls"\nexec "$@"\n' > "$TMPDIR/bin/sudo"
printf '#!/usr/bin/env bash\necho "systemctl $*" >> "$TMPDIR/systemd.calls"\nexit "${SYSTEMCTL_EXIT:-0}"\n' > "$TMPDIR/bin/systemctl"
# id: the account's number is the case's (AS_UID, else an ordinary account's), so no case reads the account the suite
# runs as (root, in a cloud session); every other question goes to the real id.
printf '#!/usr/bin/env bash\n[[ $# -eq 1 && "$1" == -u ]] && { echo "${AS_UID:-4242}"; exit 0; }\nexec %s "$@"\n' "$(command -v id)" > "$TMPDIR/bin/id"
chmod +x "$TMPDIR/bin/"* "$TMPDIR/stand-ins/deploy.sh"

# An origin with two releases, each carrying this script and the stand-in deploy.sh, and a shop's clone of it at none.
origin() {
  local w; w=$(mktemp -d)
  mkdir -p "$w/scripts/onprem" "$w/scripts/deploy" "$w/infra/onprem" "$w/infra/postgres"
  echo 'FROM postgres:18.6-trixie' > "$w/infra/postgres/Dockerfile"
  cp "$HERE/onprem/twes" "$w/scripts/onprem/twes"; cp -r "$HERE/onprem/lib" "$w/scripts/onprem/lib"; cp "$TMPDIR/stand-ins/deploy.sh" "$w/scripts/deploy/deploy.sh"
  cp "$HERE/deploy/new-instance.sh" "$w/scripts/deploy/new-instance.sh"; cp "$TMPDIR/release-key.asc" "$w/infra/onprem/release-key.asc"
  # OLD_NAMES_OPERATORS: the old release already knows a grant naming one operator.
  [[ -z "${OLD_NAMES_OPERATORS:-}" ]] || { mkdir -p "$w/api/migrations"; echo '<?php' > "$w/api/migrations/Version20261118025051.php"; }
  git -C "$w" init -q -b master && git -C "$w" add -A && git -C "$w" commit -qm one && sign "$w" "$OLD" dev "$IMAGES"
  echo two > "$w/two"; git -C "$w" add -A && git -C "$w" commit -qm two && sign "$w" "$NEW" "${SIGN_NEW:-dev}" "$IMAGES${SECURITY_NEW:+$'\n'SECURITY=$SECURITY_NEW}"
  # NEXT: an ordinary release made from the newest, which leaves it behind.
  if [[ -n "${NEXT:-}" ]]; then echo three > "$w/three"; git -C "$w" add -A && git -C "$w" commit -qm three && sign "$w" "$NEXT" dev "$IMAGES"; fi
  # PATCH: a patch on the old release's own branch (the maintenance lane), tagged after the newest, master left as it is.
  if [[ -n "${PATCH:-}" ]]; then
    git -C "$w" checkout -q -b "release/${OLD:1:10}" "$OLD"; echo patch > "$w/patch"; git -C "$w" add -A
    git -C "$w" commit -qm patch && sign "$w" "$PATCH"; git -C "$w" checkout -q master
  fi
  git clone -q --bare "$w" "$w.git"; echo "$w.git"
}
shop() { # the clone, and its values beside it under its own folder
  local o d; o=$(origin); d=$(mktemp -d)
  # DEEP: a folder whose keyring path is longer than a socket's, as a shop's own folder may be.
  [[ -z "${DEEP:-}" ]] || { d=$d/$(printf 'deep%.0s' {1..20}); mkdir -p "$d"; }
  git clone -q "$o" "$d/twes-in"
  mkdir -p "$d/etc"; bash "$HERE/deploy/new-instance.sh" --onprem "$d/etc/install.env" >/dev/null
  sed -i -e 's|^MAILER_DSN=.*|MAILER_DSN=smtp://shop%40gmail.com:abcd%20efgh@smtp.gmail.com:587|' \
    -e 's|^MAILER_SENDER=.*|MAILER_SENDER=shop@gmail.com|' -e 's|^ALERT_EMAIL=.*|ALERT_EMAIL=dev@example.test|' "$d/etc/install.env"
  [[ -n "${UNPINNED:-}" ]] || twes "$d" pin-key "$TMPDIR/release-key.asc" >/dev/null
  echo "$d"
}
twes() { # shop folder, then the command
  local d=$1; shift
  rm -f "$TMPDIR/grants.calls" "$TMPDIR/grants.sql" "$TMPDIR/demo-off" "$TMPDIR/deploy.calls" "$TMPDIR/curl.calls" "$TMPDIR/told" "$TMPDIR/mail.eml" "$TMPDIR/mails" "$TMPDIR/mail.netrc" "$TMPDIR/docker.tries" "$TMPDIR/seeded" \
    "$TMPDIR/systemd.calls" "$TMPDIR/docker.tags" "$TMPDIR/docker.untagged" "$TMPDIR/health.reads" "$TMPDIR/edge.asked"
  mkdir -p "$d/units"
  (cd "$TMPDIR" && env PATH="$TMPDIR/bin:$PATH" TWES_VALUES="$d/etc/install.env" TWES_ROOT="$d/twes-in" TWES_PLATFORM="${PLATFORM:-linux}" TWES_SYSTEMD_DIR="$d/units" TWES_BIN_DIR="$d/bin" \
    TWES_HEALTH_PAUSE=0 TWES_DOCKER_PAUSE=0 TWES_DOCKER_TRIES=4 TWES_NOW="${AT:-$NOON}" bash "$d/twes-in/scripts/onprem/twes" "$@" 2>&1)
}
at_tag() { git -C "$1/twes-in" describe --exact-match --tags HEAD 2>/dev/null; }
deployed() { [[ -f "$TMPDIR/deploy.calls" ]] && tr '\n' '|' < "$TMPDIR/deploy.calls"; }
told() { [[ -f "$TMPDIR/told" ]] && tr '\n' '|' < "$TMPDIR/told"; }
mailed() { [[ -f "$TMPDIR/mail.eml" ]] && cat "$TMPDIR/mail.eml"; } # the last one
all_mailed() { [[ -f "$TMPDIR/mails" ]] && cat "$TMPDIR/mails"; }
subjects() { all_mailed | sed -n 's/^Subject: =?UTF-8?B?\(.*\)?=\r$/\1/p' | while read -r one; do base64 -d <<<"$one"; echo; done; }
subject() { mailed | sed -n 's/^Subject: =?UTF-8?B?\(.*\)?=\r$/\1/p' | base64 -d; }
installed() { # a shop running the old release
  local d; d=$(shop); git -C "$d/twes-in" checkout -q --detach "$OLD"
  mkdir -p "$d/etc/releases"; echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" > "$d/etc/releases/history"
  mkdir -p "$d/etc/state"; echo 192.168.1.20 > "$d/etc/state/lan-host"; echo $((NOON - 7200)) > "$d/etc/state/started-at"
  # Already told today that no copy leaves the computer, so each case's own mail is the one read; OFFSITE_UNTOLD forgets it.
  [[ -n "${OFFSITE_UNTOLD:-}" ]] || echo 2026-10-21 > "$d/etc/state/offsite-told"
  # Nor that the keys were never put in escrow; ESCROW_UNTOLD forgets it.
  [[ -n "${ESCROW_UNTOLD:-}" ]] || echo "$NOON" > "$d/etc/state/escrow-told"
  echo "$d"
}
bare() { local d; d=$(mktemp -d); git clone -q "${1:-$(origin)}" "$d/twes-in"; echo "$d"; } # a clone of the origin named, or of a new one; nothing else yet
value_of() { awk -F= -v k="$2" '$1 == k { v = substr($0, length(k) + 2) } END { print v }' "$1/etc/install.env"; }
FPR=$(GNUPGHOME=$TMPDIR/dev-gnupg gpg --batch --with-colons --list-keys "$DEV" | awk -F: '$1 == "fpr" { print $10; exit }')
# NIGHT: whether the computer stays on at night; no asks the closing hour (CLOSING); WINDOW: what is typed at the window
# proposed (blank takes it).
answers() {
  printf '%s\n' shop@gmail.com 'abcd efgh ijkl mnop' dev@example.test "${BACKUPS:-}" "${NIGHT:-yes}"
  [[ "${NIGHT:-yes}" == yes ]] || printf '%s\n' "${CLOSING:-19:00}"
  printf '%s\n' "${WINDOW:-}" "${CONFIRM:-yes}" op@shop.test "${PW1:-a long passphrase 2026}" "${PW2:-a long passphrase 2026}"
}
echo "twes"

# start
d=$(shop)
out=$(twes "$d" start); check "nothing deployed: start says how to install" $? 1 "$out" "twes update installs"
d=$(installed)
out=$(twes "$d" start); check "a deployed release starts again" $? 0 "$out" "https://192.168.1.20"
check "  at the address the network gave, nothing fetched" 0 0 "$(deployed)" "LAN_HOST=192.168.1.20 --again"
out=$(PLATFORM=wsl ADDRESS=10.0.0.7 twes "$d" start); check "under WSL, Windows' own address, its line end dropped" $? 0 "$(deployed)" "LAN_HOST=10.0.0.7 --again"
# Started by systemd (-Engine Wsl), Windows' PATH is not appended: powershell.exe is found where Windows keeps it, and
# a probe that cannot run at all keeps the address last read rather than moving the shop to 127.0.0.1.
mkdir -p "$TMPDIR/windows"; mv "$TMPDIR/bin/powershell.exe" "$TMPDIR/windows/powershell.exe"
out=$(PLATFORM=wsl ADDRESS=10.0.0.8 TWES_POWERSHELL=$TMPDIR/windows/powershell.exe twes "$d" start)
check "under WSL from systemd, powershell.exe off the PATH: found where Windows keeps it" $? 0 "$(deployed)" "LAN_HOST=10.0.0.8 --again"
out=$(PLATFORM=wsl TWES_POWERSHELL=$TMPDIR/nowhere.exe twes "$d" start)
check "  nowhere at all: the address last read is kept" $? 0 "$(deployed)" "LAN_HOST=10.0.0.8 --again"
check "  said so" 0 0 "$out" "Windows' address could not be read (no powershell.exe): 10.0.0.8 kept"
mv "$TMPDIR/windows/powershell.exe" "$TMPDIR/bin/powershell.exe"
out=$(NO_IP=1 twes "$d" start); check "on Linux with no program ip: the address last read is kept" $? 0 "$(deployed)" "LAN_HOST=10.0.0.8 --again"
check "  said so, with how to have it" 0 0 "$out" "(the program ip is missing: sudo apt install iproute2): 10.0.0.8 kept"
rm "$d/etc/state/lan-host"; out=$(NO_IP=1 twes "$d" start); check "  none ever read: this computer alone" $? 0 "$(deployed)" "LAN_HOST=127.0.0.1"
check "    said so" 0 0 "$out" "sudo apt install iproute2): only this computer opens the shop until it can be, then twes start"
out=$(NO_ROUTE=1 twes "$d" start); check "no network: this computer alone, said so" $? 0 "$out" "only this computer opens https://localhost"
check "  at 127.0.0.1" 0 0 "$(deployed)" "LAN_HOST=127.0.0.1 --again"
echo 'LAN_HOST=192.168.1.99' >> "$d/etc/install.env"
out=$(twes "$d" start); check "an address fixed in the values wins" $? 0 "$(deployed)" "LAN_HOST=192.168.1.99 --again"
# With Tailscale on, the ports are published on that address: one this computer does not have would keep localhost shut.
echo 'TAILNET_HOST=shop-pc.tail0000.ts.net' >> "$d/etc/install.env"
out=$(NO_ROUTE=1 twes "$d" start); check "  with Tailscale on and the network down: this computer alone, still open" $? 0 "$(deployed)" "LAN_HOST=127.0.0.1 --again"
check "    said" 0 0 "$out" "192.168.1.99 (LAN_HOST in $d/etc/install.env) is not this computer's now"
out=$(ADDRESS=192.168.1.99 twes "$d" tick); check "    the network back: at the fixed address again" $? 0 "$(deployed)" "LAN_HOST=192.168.1.99 --again"
out=$(PLATFORM=wsl ADDRESS=192.168.1.99 twes "$d" start); check "    Windows' own asked under WSL" $? 0 "$(deployed)" "LAN_HOST=192.168.1.99 --again"
out=$(PLATFORM=wsl ADDRESS=192.168.1.42 twes "$d" start); check "      another now: at that one" $? 0 "$(deployed)" "LAN_HOST=192.168.1.42 --again"
sed -i 's/^TAILNET_HOST=.*/PUBLIC_HOST=shop.example.org/' "$d/etc/install.env"
out=$(NO_ROUTE=1 twes "$d" start); check "  with the public address on and the network down: the same" $? 0 "$(deployed)" "LAN_HOST=127.0.0.1 --again"
check "    said" 0 0 "$out" "192.168.1.99 (LAN_HOST in $d/etc/install.env) is not this computer's now"
out=$(ADDRESS=192.168.1.99 twes "$d" tick); check "    the network back: at the fixed address again" $? 0 "$(deployed)" "LAN_HOST=192.168.1.99 --again"
d=$(installed)
out=$(DOCKER_LATE=2 twes "$d" start); check "Docker still starting at logon: waited for, then started" $? 0 "$out" "Docker answered after 2 tries"
check "  then the release" 0 0 "$(deployed)" "--again"
out=$(DOCKER_LATE=never twes "$d" start); check "Docker never answering: refused after its tries, saying what to start" $? 1 "$out" "Docker did not answer after 4 tries"
[[ -z "$(deployed)" ]]; check "  and nothing started" $? 0 "$(deployed)" ""
out=$(twes "$d" start); check "Docker up already: no word about waiting" $? 0 "$out" "running:"
[[ "$out" != *"Docker answered"* ]]; check "  (none)" $? 0 "$out" ""
# A full disk takes no line more in the log: what is said is on the terminal, and nothing stops for it.
d=$(installed); rm -f "$d/etc/state/twes.log"; mkdir "$d/etc/state/twes.log"
out=$(twes "$d" start); check "a log that cannot be written: started all the same" $? 0 "$out" "running: https://localhost here"
# What a state file says is read back later: each is written whole beside itself and moved (put, note), never emptied
# first; a list only grows (>>), and the locks hold nothing.
in_place='(^|[^>])>[|]?[[:space:]]*"?\$\{?state\}?"?/'
out=$(grep -nE "$in_place" "$HERE/onprem/twes" "$HERE/onprem/lib/"*.sh | grep -v '\.lock"')
check "no state file is written in place" 0 0 "[$out]" "[]"
out=$(printf '%s\n' 'echo x > "$state/f"' 'echo x >"${state}/f"' 'echo x > $state/f' 'echo x > "$state"/f' 'echo x > "${state}"/f' 'echo x >| "$state/f"' '>"$state/f"' | grep -cE "$in_place")
check "  however the redirect is quoted" 0 0 "[$out]" "[7]"
out=$(printf '%s\n' 'echo x >> "$state/f"' 'put f "$x"' '[[ a > b ]] && cat "$state/f"' | grep -cE "$in_place")
check "  a line added to a list or a file read is none" 0 0 "[$out]" "[0]"
# An installer run again used to move the checkout to the newest release, which was never deployed here: every start,
# backup and update was then refused.
moved() { # a shop running the old release, its record there, the checkout left at the newest
  local d; d=$(installed); echo "TWES_REVISION=$(git -C "$d/twes-in" rev-parse HEAD)" > "$d/etc/releases/$(git -C "$d/twes-in" rev-parse HEAD).env"
  git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "$d"
}
d=$(moved)
out=$(twes "$d" start); check "a checkout moved to a release never deployed here: started again at the one that runs" $? 0 "$out" "back to $OLD, which runs"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  the checkout back on it" $? 0 "$(at_tag "$d")" ""
d=$(moved)
out=$(twes "$d" tick); check "  by a tick too" $? 0 "$(at_tag "$d")" "$OLD"
d=$(moved)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "  and an update, backed up from the release that runs" $? 0 "$out" "updated to $NEW"
check "    its way back written down" 0 0 "$(cat "$d/etc/state/last-update")" "$NEW $(git -C "$d/twes-in" rev-parse "$OLD^{commit}") $LABEL"

# The values file holds every key of the shop: written again on a full disk, it stays as it was.
d=$(installed); mkdir -p "$TMPDIR/second-disk"; sed -i "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$TMPDIR/second-disk|" "$d/etc/install.env"; cp "$d/etc/install.env" "$TMPDIR/values.before"
out=$(VALUES_FULL=1 twes "$d" start); check "the values cannot be written again (a full disk): started all the same" $? 0 "$(deployed)" "--again"
cmp -s "$TMPDIR/values.before" "$d/etc/install.env"; check "  the file byte for byte as it was" $? 0 "$(wc -c < "$d/etc/install.env") bytes" ""
check "  no cut copy left beside it" 0 0 "[$(compgen -G "$d/etc/install.env.new.*")]" "[]"
check "  said" 0 0 "$out" "BACKUP_FOLDER_ID could not be written in $d/etc/install.env"
check "  and mailed for what it is, not as a drive unplugged" 0 0 "$(subject)" "Le dossier des sauvegardes n'a pas pu être nommé"
out=$(VALUES_FULL=1 twes "$d" policy notify); check "  a policy that could not be written is not said to be" $? 1 "$out" "UPDATE_POLICY could not be written"
rm -rf "$TMPDIR/second-disk"

# The address the phones were told is told again whoever sees it change: the boot's start takes the new one before any
# tick could, and a start before the network is up runs on this computer alone, which moved nobody's address.
d=$(installed)
out=$(ADDRESS=192.168.1.42 twes "$d" start); check "an address changed while the computer was off: told by the start that finds it" $? 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.42"
out=$(ADDRESS=192.168.1.42 twes "$d" tick); [[ "$(told)" != *address_moved* ]]; check "  once" $? 0 "$(told)" ""
d=$(installed)
out=$(NO_ROUTE=1 twes "$d" start); out=$(AT=$((NOON + 900)) twes "$d" tick)
check "a start before the network is up: run at the address the next tick finds" 0 0 "$(deployed)" "LAN_HOST=192.168.1.20 --again"
[[ "$(told)" != *address_moved* ]]; check "  the same as before: nobody told it moved" $? 0 "$(told)" ""
out=$(AT=$((NOON + 1800)) NO_ROUTE=1 twes "$d" tick); out=$(AT=$((NOON + 2700)) ADDRESS=192.168.1.42 twes "$d" tick)
check "  moved across an outage: told from the address the phones had" 0 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.42"

# Found by a start whose containers did not answer, it is told by the next tick that finds the shop well again: by then the
# address is the one written down, and nothing starts to tell it.
d=$(installed)
out=$(ADDRESS=192.168.1.42 AGAIN_EXIT=1 ALL_BAD=1 twes "$d" tick); [[ "$(told)" != *address_moved* ]]; check "a new address found by a start that fails: not told yet" $? 0 "$(told)" ""
out=$(AT=$((NOON + 900)) ADDRESS=192.168.1.42 twes "$d" tick); [[ "$(deployed)" != *--again* ]]; check "  the shop well again at the next tick, nothing to start" $? 0 "$(deployed)" ""
check "    the phones' new address told" 0 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.42"
out=$(AT=$((NOON + 1800)) ADDRESS=192.168.1.42 twes "$d" tick); [[ "$(told)" != *address_moved* ]]; check "    once" $? 0 "$(told)" ""
d=$(installed)
out=$(ADDRESS=192.168.1.42 AGAIN_EXIT=1 ALL_BAD=1 twes "$d" tick); echo 'startSteps (app:platform:converge)' > "$d/etc/state/unhealthy"
out=$(AT=$((NOON + 900)) ADDRESS=192.168.1.42 STEP_FAILS=1 ALL_BAD=1 twes "$d" tick); check "    told, too, while only a start step still fails, the application answering" 0 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.42"

# A hold taken while a start waits for another is told nothing will start: the start asks again once its turn comes.
d=$(installed)
( exec 9> "$d/etc/state/start.lock"; flock 9; sleep 3 ) & sleeper=$!
sleep 0.5
twes "$d" start > "$TMPDIR/waited" & waiting=$!
sleep 1; echo "$NOON" > "$d/etc/state/hold"
wait "$waiting"; code=$?; wait "$sleeper"
check "a hold taken while a start waited its turn: refused" "$code" 1 "$(cat "$TMPDIR/waited")" "held for a restore"
[[ "$(deployed)" != *--again* ]]; check "  and nothing started" $? 0 "$(deployed)" ""

# Docker not coming up on the day the address moves: what tells the developer still runs.
d=$(installed)
out=$(DOCKER_LATE=never ADDRESS=192.168.1.42 ALL_BAD=1 twes "$d" tick); check "the address moved and Docker down: the developer told all the same" $? 0 "$(subject)" "ne va pas bien"
check "  the address still the old one, so the next tick starts it there again" 0 0 "$(cat "$d/etc/state/lan-host")" "192.168.1.20"

# schedule
unit() { cat "$1/units/$2"; }
systemd_calls() { [[ -f "$TMPDIR/systemd.calls" ]] && tr '\n' '|' < "$TMPDIR/systemd.calls"; }
d=$(installed)
out=$(twes "$d" schedule); check "schedule on Linux: done" $? 0 "$out" "scheduled: twes-in-start.service at boot, twes-in-tick.timer every quarter hour, as user 4242"
check "  start runs as this account" 0 0 "$(unit "$d" twes-in-start.service)" "User=4242"
check "  with these values" 0 0 "$(unit "$d" twes-in-start.service)" "Environment=\"TWES_VALUES=$d/etc/install.env\""
check "  this checkout's twes start" 0 0 "$(unit "$d" twes-in-start.service)" "ExecStart=$(command -v bash) \"$d/twes-in/scripts/onprem/twes\" start"
check "  once Docker runs" 0 0 "$(unit "$d" twes-in-start.service)" "After=docker.service network-online.target
Wants=docker.service network-online.target"
[[ "$(cat "$d/units/"*)" != *Requires=* ]]; check "  and still started when Docker does not: what tells the developer never waits for it" $? 0 "$(cat "$d/units/"*)" ""
check "  at boot" 0 0 "$(unit "$d" twes-in-start.service)" "WantedBy=multi-user.target"
check "  tick the same way" 0 0 "$(unit "$d" twes-in-tick.service)" "ExecStart=$(command -v bash) \"$d/twes-in/scripts/onprem/twes\" tick"
check "  every quarter hour" 0 0 "$(unit "$d" twes-in-tick.timer)" "OnCalendar=*:0/15"
check "  through sudo: units read again, start enabled, the timer enabled and started" 0 0 "$(systemd_calls)" \
  "sudo systemctl daemon-reload|systemctl daemon-reload|sudo systemctl enable twes-in-start.service|systemctl enable twes-in-start.service|sudo systemctl enable --now twes-in-tick.timer|systemctl enable --now twes-in-tick.timer|"
[[ "$(stat -c %a "$d/units/twes-in-start.service")" == 644 ]]; check "  units readable by systemd" $? 0 "$(stat -c '%a %n' "$d/units/"*)" ""
# As root (a computer set up that way, a cloud session): no sudo, and the units copied by install(1), never by the
# script's own install, which ran the shop's install again from there, and again, until bash fell over.
d=$(installed); out=$(AS_UID=0 twes "$d" schedule < /dev/null); check "schedule as root: done" $? 0 "$out" "as user 0"
check "  the units copied, the shop's install not run again" 0 0 "$(unit "$d" twes-in-start.service 2>&1)" "User=0"
[[ "$(systemd_calls)" != *sudo* ]]; check "  and no sudo asked" $? 0 "$(systemd_calls)" ""
out=$(PLATFORM=wsl DOCKER_OS='Docker Desktop' twes "$d" schedule); check "schedule under WSL with Docker Desktop: refused, install.ps1 schedules there" $? 1 "$out" "install.ps1"
out=$(PLATFORM=wsl twes "$d" schedule); check "schedule under WSL with Docker Engine in Ubuntu: systemd's units, as on Linux" $? 0 "$out" "scheduled: twes-in-start.service at boot"
check "  once Docker runs" 0 0 "$(unit "$d" twes-in-start.service)" "Wants=docker.service"
out=$(PLATFORM=wsl DOCKER_LATE=never twes "$d" schedule); check "  Docker not answering: refused, nothing guessed" $? 1 "$out" "Docker does not answer"
out=$(PLATFORM=macos twes "$d" schedule); check "schedule on macOS: refused, not built" $? 1 "$out" "not built"
out=$(SYSTEMCTL_EXIT=1 twes "$d" schedule); check "systemctl refusing: said" $? 1 "$out" "systemd did not take"
d=$(mktemp -d)/'100% shop'; mkdir -p "$d"; cp -r "$(installed)"/. "$d"
out=$(twes "$d" schedule); check "a percent sign in a path is written as systemd reads it" $? 0 "$(unit "$d" twes-in-start.service)" "TWES_VALUES=${d//%/%%}/etc/install.env"
d=$(mktemp -d)/'a "quoted" shop'; mkdir -p "$d"; cp -r "$(installed)"/. "$d"
out=$(twes "$d" schedule); check "a double quote in a path: refused" $? 1 "$out" "cannot be written in a systemd unit"

# Units an older release wrote ask Docker to be running: nothing here may write them again without sudo, so it is told.
d=$(installed); twes "$d" schedule > /dev/null; sed -i 's/^Wants=.*/Requires=docker.service\nWants=network-online.target/' "$d/units/twes-in-tick.service"
out=$(twes "$d" status); check "units an older release wrote: status says them" $? 0 "$out" "schedule: written by an older release: twes schedule"
out=$(twes "$d" tick); check "  tick mails the developer" $? 0 "$(subject)" "à écrire à nouveau"
check "    with the command and why" 0 0 "$(mailed)" "twes schedule"
rm -f "$TMPDIR/mail.eml"; echo $((NOON + 900)) > "$d/etc/state/last-tick"
out=$(AT=$((NOON + 1800)) twes "$d" tick); [[ ! -f "$TMPDIR/mail.eml" ]]; check "    once" $? 0 "$out" ""
twes "$d" schedule > /dev/null
out=$(twes "$d" status); [[ "$out" != *"schedule:"* ]]; check "  written again: nothing left to say" $? 0 "$out" ""
twes "$d" tick > /dev/null; [[ ! -f "$d/etc/state/units-told" ]]; check "    and told anew if they ever come back" $? 0 "$(ls "$d/etc/state")" ""
d=$(installed); out=$(twes "$d" tick); [[ "$(all_mailed)" != *"à écrire à nouveau"* && "$out" != *"twes schedule"* ]]; check "no unit here (Windows' tasks, macOS): nothing said" $? 0 "$out" ""

# install
d=$(bare)
out=$(answers | twes "$d" install); check "install on a computer with nothing: done" $? 0 "$out" "installed: $NEW"
check "  start and tick scheduled, on Linux" 0 0 "$out" "scheduled: twes-in-start.service"
check "  saying where it stands: the release's download first, with how long it usually takes" 0 0 "$out" "[1/4] downloading and starting $NEW: its images, then the database's migrations (usually 5-10 min"
check "  and what comes next" 0 0 "$out" "— next: reading its health through the edge"
check "  each step's time once it ends" 0 0 "$out" "[1/4] done in "
check "  then the operator and the systemd units, the last step" 0 0 "$out" "[4/4] giving twes start and twes tick to systemd"
check "  every step written in the log too" 0 0 "$(cat "$d/etc/state/twes.log")" "[3/4] making the platform operator"
check "  its values written, a shop's" 0 0 "$(value_of "$d" TWES_INSTALL)" "onprem"
[[ "$(stat -c %a "$d/etc/install.env")" == 600 && "$(stat -c %a "$d/etc")" == 700 ]]; check "  readable by its owner alone" $? 0 "$(stat -c '%a %n' "$d/etc" "$d/etc/install.env")" ""
check "  the shop's Gmail as the relay, the address and the app password encoded, its spaces gone" 0 0 "$(value_of "$d" MAILER_DSN)" "smtp://shop%40gmail.com:abcdefghijklmnop@smtp.gmail.com:587"
check "  the sender" 0 0 "$(value_of "$d" MAILER_SENDER)" "shop@gmail.com"
check "  who is alerted" 0 0 "$(value_of "$d" ALERT_EMAIL)" "dev@example.test"
check "  updates applied by themselves at night, the window proposed taken" 0 0 "$(value_of "$d" UPDATE_POLICY) $(value_of "$d" UPDATE_WINDOW)" "auto 02:00-05:00"
check "  the release key's fingerprint shown before it is pinned" 0 0 "$out" "$FPR"
check "  pinned" 0 0 "$(GNUPGHOME=$d/etc/release-keys gpg --batch --with-colons --list-keys 2>/dev/null)" "$FPR"
check "  the newest signed release deployed" 0 0 "$(at_tag "$d")" "$NEW"
check "  a twes shortcut made" 0 0 "$(cat "$d/bin/twes" 2>&1)" "exec bash '$d/twes-in/scripts/onprem/twes' \"\$@\""
out2=$(env TWES_VALUES="$d/etc/install.env" TWES_ROOT="$d/twes-in" PATH="$TMPDIR/bin:$PATH" bash "$d/bin/twes" bogus 2>&1)
check "  which runs this checkout's twes" $? 2 "$out2" "Usage: twes install"
check "  and the end of the install says how twes is typed" 0 0 "$out" "type twes"
check "  the operator made through the application" 0 0 "$(head -n 1 "$TMPDIR/seeded")" "app:seed --no-interaction --operator-email=op@shop.test --operator-password-stdin --without-company"
check "  the password on its input" 0 0 "$(sed -n 2p "$TMPDIR/seeded")" "a long passphrase 2026"
check "  the demo switched off through the application, once the operator exists" 0 0 "$(cat "$TMPDIR/demo-off" 2>&1)" "app:demo:switch-off-at-install"
check "  and said" 0 0 "$out" "the demo is off on this computer"
[[ "$(head -n 1 "$TMPDIR/seeded")" != *passphrase* ]]; check "  never on its command line" $? 0 "$(head -n 1 "$TMPDIR/seeded")" ""
[[ "$out" != *"a long passphrase"* && "$out" != *abcd* ]]; check "  and no secret said back" $? 0 "$out" ""
out=$(twes "$d" install < /dev/null); check "install again: nothing asked, nothing redone" $? 0 "$out" "installed: $NEW"
[[ "$out" != *"[1/"* ]]; check "  and no step said, one left being none worth counting" $? 0 "$out" ""
[[ ! -e "$TMPDIR/seeded" && "$(deployed)" != *--release* ]]; check "  (no operator, no deployment)" $? 0 "$(deployed)" ""
out=$(DEMO_SAYS='demo left as chosen' twes "$d" install < /dev/null); [[ "$out" != *"the demo is off"* ]]; check "  the demo asked again, an operator's choice kept and nothing said" $? 0 "$(cat "$TMPDIR/demo-off" 2>&1)" "app:demo:switch-off-at-install"
out=$(DEMO_EXIT=1 twes "$d" install < /dev/null); check "  the application not switching the demo off: installed all the same, saying what to do" $? 0 "$out" "switch the demo off in /platform"
out=$(PLATFORM=macos twes "$d" install); check "install again on macOS: scheduling said not built" $? 0 "$out" "not scheduled on macOS"
out=$(PLATFORM=wsl DOCKER_OS='Docker Desktop' twes "$d" install); [[ "$out" != *scheduled* ]]; check "install again under WSL with Docker Desktop: scheduling left to install.ps1" $? 0 "$out" ""
out=$(PLATFORM=wsl twes "$d" install); check "install again under WSL with Docker Engine: scheduled by systemd" $? 0 "$out" "scheduled: twes-in-start.service"
d=$(bare); mkdir -p "$TMPDIR/usb"
out=$(BACKUPS=$TMPDIR/usb answers | twes "$d" install); check "a backup folder given is the backups' folder" $? 0 "$(value_of "$d" BACKUP_DIRECTORY)" "$TMPDIR/usb"
[[ "$out" != *"a dead disk"* ]]; check "  no word about this computer's own disk" $? 0 "$out" ""
check "  but no copy off the computer: what a lost one costs, and how to send one" 0 0 "$out" "no copy leaves this computer: a stolen, burnt or encrypted computer loses every backup with it; twes offsite drive copies the folder every hour to the shop's Google Drive, or give a bucket's values (BACKUP_S3_*) in"
check "  the folder named by an identity, written in it and in the values" 0 0 "$(cat "$TMPDIR/usb/twes-in-backups.id")" "$(value_of "$d" BACKUP_FOLDER_ID)"
[[ "$(value_of "$d" BACKUP_FOLDER_ID)" =~ ^[0-9a-f-]{36}$ ]]; check "  a uuid" $? 0 "$(value_of "$d" BACKUP_FOLDER_ID)" ""

# The drive unplugged at start: the application starts all the same, the developer told, and nothing is backed up
# into an empty folder made in its place on this computer's own disk.
echo BACKUP_OFFSITE=on >> "$d/etc/install.env"; echo "$NOON" > "$d/etc/state/escrow-told"  # its own mail is the one read here
twes "$d" start >/dev/null; [[ -z "$(mailed)" ]]; check "the backups' folder there: started, nothing said" $? 0 "$(mailed)" ""
mv "$TMPDIR/usb" "$TMPDIR/usb-away"
out=$(twes "$d" start); check "the folder gone at start: started all the same" $? 0 "$(deployed)" "--again"
check "  said" 0 0 "$out" "the backups' folder $TMPDIR/usb is not there"
check "  and mailed" 0 0 "$(subject)" "Le dossier des sauvegardes n'est pas là"
check "  saying what to do" 0 0 "$(mailed)" "Rebranchez le disque"
out=$(AT=$((NOON + 900)) OUTCOMES="due $NOON ran\n" twes "$d" tick); [[ -z "$(mailed)" ]]; check "  tick: once a day, not every quarter hour" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 86400)) OUTCOMES="due $((NOON + 86400)) ran\n" twes "$d" tick); check "  and again the next day while it lasts" $? 0 "$(subject)" "Le dossier des sauvegardes n'est pas là"
mkdir -p "$TMPDIR/usb"
out=$(twes "$d" start); check "an empty folder in its place: not the backups' folder" $? 0 "$out" "is not the backups' folder"
check "  told as such" 0 0 "$(mailed)" "n'est pas celui des sauvegardes"
[[ ! -e "$TMPDIR/usb/twes-in-backups.id" ]]; check "  and never named the backups' folder in its place" $? 0 "$(ls -A "$TMPDIR/usb")" ""
rmdir "$TMPDIR/usb"; mv "$TMPDIR/usb-away" "$TMPDIR/usb"
out=$(twes "$d" start); [[ "$out" != *"backups' folder"* ]]; check "the drive back: nothing said" $? 0 "$out" ""
# A container keeps the folder it was started on: the drive plugged back in is another mount, which it does not see until
# it is started again, and compose leaves a container alone whose configuration did not change.
id=$(value_of "$d" BACKUP_FOLDER_ID); rm -f "$d/etc/state/folder-reopened"
out=$(OUTCOMES="folder-id none\ndue-age 60 ran\n" twes "$d" tick); check "the drive plugged back under running containers: both started again on it" $? 0 "$(deployed)" "restart postgres backup"
check "  said" 0 0 "$out" "is back"
out=$(AT=$((NOON + 900)) OUTCOMES="folder-id none\ndue-age 60 ran\n" twes "$d" tick); [[ "$(deployed)" != *"restart postgres"* ]]; check "  once a day at most: a restart that did not mend it is not repeated" $? 0 "$(deployed)" ""
rm -f "$d/etc/state/folder-reopened"; out=$(OUTCOMES="folder-id $id\ndue-age 60 ran\n" twes "$d" tick); [[ "$(deployed)" != *"restart postgres"* ]]; check "  seen by them: nothing started again" $? 0 "$(deployed)" ""
mv "$TMPDIR/usb" "$TMPDIR/usb-away"; out=$(OUTCOMES="folder-id none\ndue-age 60 ran\n" twes "$d" tick); [[ "$(deployed)" != *"restart postgres"* ]]; check "  still away: nothing started again" $? 0 "$(deployed)" ""
mv "$TMPDIR/usb-away" "$TMPDIR/usb"
d=$(installed); mkdir -p "$TMPDIR/old-usb"; echo "BACKUP_DIRECTORY=$TMPDIR/old-usb" >> "$d/etc/install.env"
out=$(twes "$d" start); check "an install from before the identity: its folder named at start" $? 0 "$(cat "$TMPDIR/old-usb/twes-in-backups.id")" "$(value_of "$d" BACKUP_FOLDER_ID)"
[[ -n "$(value_of "$d" BACKUP_FOLDER_ID)" ]]; check "  in the values too" $? 0 "$(cat "$d/etc/install.env")" ""
rm -r "$TMPDIR/old-usb"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "no update without the backups' folder, as an update backs up first" $? 1 "$out" "no update without it"
[[ "$(at_tag "$d")" == "$OLD" && "$(deployed)" != *--release* ]]; check "  nothing checked out or deployed" $? 0 "$(deployed)" ""

d=$(bare)
out=$(NIGHT=no CLOSING=19:30 answers | twes "$d" install); check "a computer switched off at night: the window an hour after closing" $? 0 "$(value_of "$d" UPDATE_WINDOW)" "20:30-21:30"
check "  proposed, so it may be changed" 0 0 "$out" "[20:30-21:30]"
d=$(bare)
out=$(NIGHT=no CLOSING=22:30 answers | twes "$d" install); check "  closing late: the window starts at midnight, never across it" $? 0 "$(value_of "$d" UPDATE_WINDOW)" "00:00-01:00"
d=$(bare)
out=$(NIGHT=no CLOSING=22:00 answers | twes "$d" install); check "  closing at 22:00: the window that would end at 24:00 starts at midnight" $? 0 "$(value_of "$d" UPDATE_WINDOW)" "00:00-01:00"
d=$(bare)
out=$(WINDOW=13:00-14:00 answers | twes "$d" install); check "another window typed: taken" $? 0 "$(value_of "$d" UPDATE_POLICY) $(value_of "$d" UPDATE_WINDOW)" "auto 13:00-14:00"
d=$(bare); out=$(BACKUPS='D:\no such\drive' answers | twes "$d" install); check "a folder written as Windows writes it: read where its Linux has the drive" $? 1 "$out" "no folder at /mnt/d/no such/drive"
# The window, the days and the hours told are the shop's: its computer's own zone, not another country's.
ln -sfn /usr/share/zoneinfo/Europe/Paris "$TMPDIR/localtime"; d=$(bare); out=$(answers | TWES_LOCALTIME="$TMPDIR/localtime" twes "$d" install)
check "the computer's own time zone taken at install" $? 0 "$(value_of "$d" SHOP_TIME_ZONE)" "Europe/Paris"
check "  and said" 0 0 "$out" "the shop's time zone: Europe/Paris"
ln -sfn /usr/share/zoneinfo/Etc/UTC "$TMPDIR/localtime"; d=$(bare); out=$(answers | TWES_LOCALTIME="$TMPDIR/localtime" twes "$d" install)
check "  one that keeps UTC names no shop's: Tunis's, and none written" $? 0 "[$(value_of "$d" SHOP_TIME_ZONE)] $out" "the shop's time zone: Africa/Tunis"
[[ -z "$(value_of "$d" SHOP_TIME_ZONE)" ]]; check "  the values left without one" $? 0 "$(value_of "$d" SHOP_TIME_ZONE)" ""
ln -sfn /usr/share/zoneinfo/UTC "$TMPDIR/localtime"; d=$(bare); out=$(answers | TWES_LOCALTIME="$TMPDIR/localtime" twes "$d" install)
[[ -z "$(value_of "$d" SHOP_TIME_ZONE)" ]]; check "  whichever way its link names it" $? 0 "$(value_of "$d" SHOP_TIME_ZONE)" ""
d=$(bare)
out=$(WINDOW=soon answers | twes "$d" install); check "a window that is none: refused, saying how one is written" $? 1 "$out" "a window is HH:MM-HH:MM"
d=$(bare)
out=$(NIGHT=perhaps answers | twes "$d" install); check "neither yes nor no: refused" $? 1 "$out" "yes or no"
d=$(bare)
out=$(answers | twes "$d" install); check "no backup folder: installed all the same, never blocked" $? 0 "$out" "installed: $NEW"
check "  saying in words what a dead disk costs and how to move them" 0 0 "$out" "the backups stay on this computer's own disk: a dead disk loses every invoice with its backups; plug in a second disk or a USB drive and set BACKUP_DIRECTORY in"
d=$(bare); odd="$TMPDIR/usb\nUPDATE_POLICY=off"; mkdir -p "$odd"
out=$(BACKUPS=$odd answers | twes "$d" install); check "a backup folder whose name holds a backslash is written as typed" $? 0 "$(value_of "$d" BACKUP_DIRECTORY)" "$odd"
[[ "$(grep -c '^UPDATE_POLICY=off$' "$d/etc/install.env")" == 0 ]]; check "  never read as a second value" $? 0 "$(cat "$d/etc/install.env")" ""
d=$(bare)
out=$(BACKUPS=$TMPDIR/nowhere/at/all answers | twes "$d" install); check "a backup folder that does not exist: refused" $? 1 "$out" "no folder at $TMPDIR/nowhere/at/all"
mkdir -p "$TMPDIR/usb-made"
out=$(BACKUPS=$TMPDIR/usb-made answers | tail -n +3 | twes "$d" install); check "  made, then install again: the folder asked again, and taken" $? 0 "$(value_of "$d" BACKUP_DIRECTORY)" "$TMPDIR/usb-made"
d=$(bare)
out=$(printf '%s\n' shop@gmail.com | twes "$d" install); check "cut before the app password: refused" $? 1 "$out" "no app password"
[[ -z "$(value_of "$d" MAILER_DSN)" ]]; check "  the mail account asked again next time" $? 0 "$(value_of "$d" MAILER_DSN)" ""
d=$(bare)
out=$(CONFIRM=no answers | twes "$d" install); check "the fingerprint not confirmed: refused" $? 1 "$out" "not pinned"
[[ ! -d "$d/etc/release-keys" && "$(deployed)" != *--release* ]]; check "  nothing pinned, nothing deployed" $? 0 "$(deployed)" ""
d=$(bare)
spaced=$(sed -E 's/(.{4})/\1 /g' <<<"${FPR,,}")
out=$(CONFIRM="$spaced" answers | twes "$d" install); check "the fingerprint typed back, spaced and in small letters: taken as yes" $? 0 "$out" "installed: $NEW"
check "  pinned" 0 0 "$(GNUPGHOME=$d/etc/release-keys gpg --batch --with-colons --list-keys 2>/dev/null)" "$FPR"
d=$(bare)
out=$(CONFIRM="$OTHER" answers | twes "$d" install); check "another key's fingerprint typed: refused, saying it is not the one shown" $? 1 "$out" "not the fingerprint shown"
[[ ! -d "$d/etc/release-keys" ]]; check "  nothing pinned" $? 0 "" ""
d=$(bare)
out=$(PW2='another one entirely' answers | twes "$d" install); check "the operator's two passwords differ: refused" $? 1 "$out" "differ"
[[ ! -e "$TMPDIR/seeded" ]]; check "  no operator made" $? 0 "" ""
out=$(printf '%s\n' op@shop.test 'a long passphrase 2026' 'a long passphrase 2026' | twes "$d" install); check "  asked again on the next run, nothing else" $? 0 "$(head -n 1 "$TMPDIR/seeded")" "--operator-email=op@shop.test"
d=$(bare)
out=$(printf '%s\n' 'not an address' | twes "$d" install); check "a mail address that is none: refused" $? 1 "$out" "not a mail address"
d=$(bare)
out=$(answers | SEED_EXIT=1 twes "$d" install); check "the application refusing the operator: said" $? 1 "$out" "operator"
out=$(twes "$d" status 2>&1); check "  the rest stays installed" 0 0 "$out" "release:  $NEW"

# update
d=$(shop)
out=$(twes "$d" update); check "a first install takes the newest release" $? 0 "$out" "updated to $NEW"
[[ "$(at_tag "$d")" == "$NEW" ]]; check "  checked out at its tag" $? 0 "$(at_tag "$d")" ""
[[ "$(deployed)" != *"before-update"* ]]; check "  with nothing to back up before it" $? 0 "$(deployed)" ""

d=$(PATCH=v2026.10.22.1 installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a patch tagged on a release's own branch, master's newest left behind, is taken" $? 0 "$out" "updated to v2026.10.22.1"
[[ "$(at_tag "$d")" == v2026.10.22.1 && ! -e "$d/twes-in/two" && -e "$d/twes-in/patch" ]]
check "  checked out at the patch, with none of master's work since its base" $? 0 "$(at_tag "$d"); $(ls "$d/twes-in")" ""

d=$(installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "an update to the newest release" $? 0 "$out" "updated to $NEW"
check "  saying where it stands: the backup first" 0 0 "$out" "[1/3] backing up the database and the files — next: downloading and starting $NEW"
check "  then the release, with how long it usually takes" 0 0 "$out" "[2/3] downloading and starting $NEW: its images, then the database's migrations (usually a few minutes)"
check "  then its health, the last step" 0 0 "$out" "[3/3] reading its health through the edge (usually under a minute, 3 min at most) — the last step"
check "  each step's time once it ends" 0 0 "$out" "[3/3] done in "
check "  backs up first, through the release running" 0 0 "$(deployed)" "--compose exec -T backup twes-backup before-update|"
check "  then deploys the new one by digest" 0 0 "$(deployed)" "--release"
check "  keeping the backup's label" 0 0 "$(cat "$d/etc/state/last-update")" "$NEW"
check "  and the health read through the edge with the token from a file, never the command line" 0 0 "$(grep deep "$TMPDIR/curl.calls")" "-H @"
grep -q "$(awk -F= '$1=="MONITOR_TOKEN"{print $2}' "$d/etc/install.env")" "$TMPDIR/curl.calls"; check "  (the token is in no argument)" $? 1 "" ""
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "up to date: nothing done" $? 0 "$out" "up to date: $NEW"
[[ "$out" != *"[1/"* ]]; check "  and no step said" $? 0 "$out" ""
# Years of releases: git lists the tags in more than one write, and a reader leaving at the first line would cut it off
# (SIGPIPE), which pipefail and set -e turn into an update that stops. 3,000 older tags, over 40 KB of names.
h=$(git -C "$d/twes-in" rev-parse HEAD)
for ((i = 0; i < 3000; i++)); do echo "create refs/tags/v2025.$(printf %02d $((i % 12 + 1))).$(printf %02d $((i % 28 + 1))).$i $h"; done | git -C "$d/twes-in" update-ref --stdin
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "  years of releases later, the newest still read" $? 0 "$out" "up to date: $NEW"

# A patch tagged after a release it does not hold would take that release's shops back onto older code: refused there.
d=$(PATCH=v2026.10.22.1 installed); git -C "$d/twes-in" checkout -q --detach "$NEW"
echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" >> "$d/etc/releases/history"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a newest tag that does not grow from the release running: refused" $? 1 "$out" "v2026.10.22.1"
[[ "$(at_tag "$d")" == "$NEW" ]]; check "  the release running kept" $? 0 "$(at_tag "$d")" ""
check "  the developer told" 0 0 "$(subject)" "v2026.10.22.1"
check "  and the operators, naming the release kept" 0 0 "$(told)" "installation.update_behind version=v2026.10.22.1 running=$NEW"

# A start step that fails only warns (docs/SPEC.md § 7, F13): it runs again at the next start, and a rollback would cost
# the shop the update and a restore over the new schema.
d=$(installed)
out=$(STEP_FAILS=1 BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "a release whose only failure is a start step is kept" $? 0 "$out" "updated to $NEW"
[[ "$(at_tag "$d")" == "$NEW" ]]; check "  the new release running" $? 0 "$(at_tag "$d")" ""
[[ "$(deployed)" != *--again* ]]; check "  nothing started again on the old schema" $? 0 "$(deployed)" ""
check "  the developer told which steps failed" 0 0 "$(mailed)" "startSteps (app:invoices:seal-chain, app:platform:converge)"
check "  and the operators" 0 0 "$(told)" "installation.unhealthy check=startSteps (app:invoices:seal-chain, app:platform:converge)"
! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  not written down as a failed release" $? 0 "" ""
out=$(STEP_FAILS=1 ALL_BAD=1 twes "$d" tick); [[ "$(told)" != *installation.unhealthy* ]]; check "  the next tick tells it no second time" $? 0 "$(told)" ""
out=$(STEP_FAILS=1 ALL_BAD=1 twes "$d" status); check "  status names it" 0 0 "$out" "failing (startSteps (app:invoices:seal-chain, app:platform:converge))"
# That episode is the start steps alone: a failure of anything else later is a new one, which the watch must not miss.
out=$(AT=$((NOON + 900)) ALL_BAD=1 twes "$d" tick); check "  the queue failing later: started again once" $? 0 "$(deployed)" "--again"
check "    and told" 0 0 "$(told)" "installation.unhealthy check=queue"
d=$(installed)
out=$(STEP_FAILS=mixed ALL_BAD=1 twes "$d" tick); check "an episode of a check beside the start steps: told" $? 0 "$(told)" "check=queue,startSteps (app:invoices:seal-chain)"
out=$(AT=$((NOON + 900)) STEP_FAILS=1 ALL_BAD=1 twes "$d" tick); [[ "$(told)" != *installation.unhealthy* && "$(deployed)" != *--again* ]]
check "  the check mended, the steps still failing: nothing started, nobody told again" $? 0 "$(told)$(deployed)" ""
out=$(AT=$((NOON + 1800)) ALL_BAD=1 twes "$d" tick); check "  then the queue failing anew: started again once" $? 0 "$(deployed)" "--again"
check "    and told" 0 0 "$(told)" "installation.unhealthy check=queue"

# The api of the release before answered 503 for it.
d=$(installed)
out=$(STEP_FAILS=503 BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "a start step alone, answered 503: kept too" $? 0 "$(mailed)" "startSteps (app:invoices:seal-chain, app:platform:converge)"

d=$(installed)
out=$(STEP_FAILS=mixed BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "a start step failing beside another check: rolled back" $? 1 "$out" "starting $OLD again"

# What was failing before the update says nothing of the release: one mail refused for good would take back every update,
# a security one among them, and mail « URGENT » with the commands that take the database back while the shop works.
export NEW_TAG=$NEW
d=$(installed)
out=$(ALL_BAD=1 FAILING='"failedMessages"' FAILED=3 BACKUP_LABEL=$LABEL twes "$d" update); check "a check failing before the update: the release kept" $? 0 "$out" "updated to $NEW"
[[ "$(at_tag "$d")" == "$NEW" && "$(deployed)" != *--again* ]]; check "  the new release running, nothing taken back" $? 0 "$(at_tag "$d") $(deployed)" ""
check "  and said" 0 0 "$out" "still failing, and not of the release's doing (it failed before the update too, or is the disk): failedMessages"
[[ "$(told)" != *installation.rolled_back* && "$(told)" != *installation.update_failed* && -z "$(mailed)" ]]; check "  nobody told of a failure" $? 0 "$(told)$(mailed)" ""
! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  not written down as a failed release" $? 0 "" ""
d=$(installed)
out=$(ALL_BAD=1 FAILING='"failedMessages"' FAILED=3 FAILED_NEW=4 BACKUP_LABEL=$LABEL twes "$d" update); check "  more failed messages than before: the release's own, rolled back" $? 1 "$out" "starting $OLD again"
check "    to a release failing as it did: back, never urgent" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD"
[[ "$(subject)" != *URGENT* ]]; check "    no urgent mail" $? 0 "$(subject)" ""
d=$(installed)
out=$(ALL_BAD=1 FAILING='"diskFree"' FAILING_NEW='"diskFree","oldestWaiting"' BACKUP_LABEL=$LABEL twes "$d" update); check "  a check that passed before failing beside it: rolled back" $? 1 "$out" "$NEW is unhealthy (diskFree,oldestWaiting)"
check "    and back, never urgent" 0 0 "$(told)" "installation.rolled_back version=$NEW"
d=$(installed)
out=$(BAD=$NEW FAILING='"diskFree"' BACKUP_LABEL=$LABEL twes "$d" update); check "the disk low once the images came: the computer's, not the release's, kept" $? 0 "$out" "updated to $NEW"
d=$(installed)
echo "$NEW $(git -C "$d/twes-in" rev-parse "$OLD^{commit}") $LABEL" > "$d/etc/state/update-in-progress"
echo "failedMessages 3" > "$d/etc/state/failing-before"
mkdir -p "$d/etc/releases"; : > "$d/etc/releases/starting"
out=$(ALL_BAD=1 FAILING='"failedMessages"' FAILED=3 twes "$d" start); check "an update cut short, taken back to what failed before it: back, never urgent" 0 0 "$(told)" "installation.rolled_back version=$NEW"
unset NEW_TAG

d=$(installed)
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "an unhealthy release is rolled back" $? 1 "$out" "starting $OLD again"
check "  its health step said to have failed, with its time" 0 0 "$out" "[3/3] failed after "
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  to the checkout it left" $? 0 "$(at_tag "$d")" ""
check "  started again from its own images" 0 0 "$(deployed | sed 's/[^|]*postgres psql[^|]*|//g')" "--release |LAN_HOST=192.168.1.20 --again"
check "  the developer mailed" 0 0 "$(subject)" "Mise à jour vers $NEW annulée"
check "  with the backup's label" 0 0 "$(mailed)" "$LABEL"
check "  and the operators told in the application" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD label=$LABEL"
check "  the release written down as failed" 0 0 "$(cat "$d/etc/state/failed-releases")" "$NEW"
out=$(twes "$d" restore-commands); check "restore-commands: what takes it back to before the last update" $? 0 "$out" "--set=$LABEL --type=immediate"
check "  its files from that very backup, whatever was copied since" 0 0 "$out" "restic restore latest --tag $LABEL --host twes"
out=$(KEPT_TAG=before-update twes "$d" restore-commands); check "  a copy made before each carried its label: the latest before an update" $? 0 "$out" "restic restore latest --tag before-update --host twes"
out=$(KEPT_EXIT=3 twes "$d" restore-commands); check "  that backup no longer kept: refused, no command that would stop the shop for nothing" $? 1 "$out" "is no longer kept"
[[ "$out" != *"twes hold on"* ]]; check "    none printed" $? 0 "$out" ""
out=$(KEPT_EXIT=1 twes "$d" restore-commands); check "  the backups not answering: printed, saying what to look for first" $? 0 "$out" "could not be asked whether $LABEL is still kept"
check "    the commands with it" 0 0 "$out" "restic restore latest --tag before-update"
check "  from the release it left" 0 0 "$out" "git checkout --detach $(git -C "$d/twes-in" rev-parse "$OLD^{commit}")"
check "  at this machine's address" 0 0 "$out" "LAN_HOST=192.168.1.20 bash scripts/deploy/deploy.sh --compose $d/etc/install.env stop"
check "  then started again" 0 0 "$out" "  bash scripts/onprem/twes start"
check "  held first, before anything is stopped" 0 0 "$(grep -m 1 '^  ' <<<"$out")" "  bash scripts/onprem/twes hold on"
# Stopped by the release that runs: the one gone back to names none of the services it lacks, and theirs would run on.
check "  everything stopped before the checkout, while its services are known" 0 0 "$(sed -n 's/^  //p' <<<"$out" | sed -n 2,3p | cut -c1-24 | tr '\n' '|')" "LAN_HOST=192.168.1.20 ba|git checkout --detach "
# The steps after the checkout run the release gone back to, which may predate the hold: its file is removed by name.
check "  the hold ended just before the start" 0 0 "$(grep -B 1 '^  bash scripts/onprem/twes start$' <<<"$out" | head -n 1)" "  rm -f $d/etc/state/hold"
# Pasted as one block, a command reading its input would take the lines after it as that input, and they never run.
runs=$(grep -c ' run --rm ' <<<"$out"); safe=$(grep -c ' run --rm .* < /dev/null &&$' <<<"$out")
check "  safe to paste as one block: both restores read no input" 0 0 "$runs $safe" "2 2"
# A release refused or not downloaded after it changed nothing here: what goes back is still the update before it.
echo "v2026.10.20.0 $(git -C "$d/twes-in" rev-parse "$OLD^{commit}") 20261001-101500F" > "$d/etc/state/last-update"
out=$(FETCH_CUT=1 BACKUP_LABEL=$LABEL twes "$d" update); check "  an update never started takes the place of none" $? 1 "$(cat "$d/etc/state/last-update")" "v2026.10.20.0 "
out=$(REFUSES=1 BACKUP_LABEL=$LABEL twes "$d" update); check "    nor one refused" $? 1 "$(cat "$d/etc/state/last-update")" "v2026.10.20.0 "
# The shop taken back by hand to before an update that had passed its checks (docs/RUNBOOK.md « Restore a shop »).
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update); twes "$d" policy auto 13:00-15:00 >/dev/null
git -C "$d/twes-in" checkout -q --detach "$OLD"
out=$(twes "$d" start); check "gone back by hand to before an update: said it is applied again only by hand" $? 0 "$out" "$NEW was gone back from"
check "  written down so" 0 0 "$(cat "$d/etc/state/failed-releases")" "$NEW"
echo $((NOON + 900)) > "$d/etc/state/last-tick"
out=$(AT=$((NOON + 1800)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(at_tag "$d")" == "$OLD" ]]; check "  the night's window leaves it where the restore put it" $? 0 "$(at_tag "$d") $out" "applied only by hand"
# A release from before « twes tailscale » publishes 443 on every address, which Tailscale's rule would keep it from.
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update); echo 'TAILNET_HOST=shop-pc.tail0000.ts.net' >> "$d/etc/install.env"
out=$(twes "$d" restore-commands); check "restore-commands to a release without Tailscale, the shop on it: its rule closed after the stop, before the checkout" $? 0 \
  "$(sed -n 's/^  //p' <<<"$out" | grep -A 1 ' stop &&$' | tail -n 1)" "tailscale serve --https=443 off < /dev/null"
check "  said" 0 0 "$out" "https://shop-pc.tail0000.ts.net stays shut until the next update, then twes tailscale on"
git -C "$d/twes-in" checkout -q --detach "$OLD"; : > "$d/twes-in/compose.onprem-tailnet.yaml"; git -C "$d/twes-in" add compose.onprem-tailnet.yaml
git -C "$d/twes-in" -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false commit -qm layer
echo "$NEW $(git -C "$d/twes-in" rev-parse HEAD) $LABEL" > "$d/etc/state/last-update"
out=$(twes "$d" restore-commands); [[ "$out" == *"git checkout --detach"* && "$out" != *"serve --https"* ]]; check "  to one that has it: Tailscale left as it is" $? 0 "$out" ""
# The release gone back to runs its own script, which may never write that down: the commands printed do, before it runs.
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update); twes "$d" policy auto 13:00-15:00 >/dev/null
sed -n 's/^  //p' <<<"$(twes "$d" restore-commands)" > "$d/block"
bash -n "$d/block"; check "the restore commands, pasted as one block, read as one command" $? 0 "$(cat "$d/block")" ""
[[ "$(grep -c ' &&$' "$d/block")" == "$(($(wc -l < "$d/block") - 1))" ]]; check "  each waiting for the one before: nothing goes on past a failed line" $? 0 "$(cat "$d/block")" ""
[[ "$(tail -n 1 "$d/block")" == "bash scripts/onprem/twes start" ]] && sed -i -e '$d' "$d/block" && sed -i -e '$ s/ &&$//' "$d/block"
out=$(cd "$d/twes-in" && TWES_VALUES="$d/etc/install.env" TWES_ROOT="$d/twes-in" TWES_NOW=$NOON bash -euo pipefail "$d/block" 2>&1)
check "the restore commands run as printed, up to the start" $? 0 "$out" "held: tick and update act on nothing"
check "  the release gone back from written down before the older one starts" 0 0 "[$(cat "$d/etc/state/failed-releases" 2>&1)]" "[$NEW]"
bash -euo pipefail -c "$(grep -F failed-releases "$d/block" | sed 's/ &&$//')"; check "  once, however often they run" $? 0 "[$(cat "$d/etc/state/failed-releases" 2>&1)]" "[$NEW]"
sed -i -E 's/^( *)\(?return_checkout\)?( .*)?$/\1:/' "$d/twes-in/scripts/onprem/twes"
! git -C "$d/twes-in" diff --quiet && ! grep -qE '^ *\(?return_checkout\)?( |$)' "$d/twes-in/scripts/onprem/twes"
check "  (that release's script made one that never looks)" $? 0 "$(grep -n return_checkout "$d/twes-in/scripts/onprem/twes")" ""
out=$(twes "$d" start); echo $((NOON + 900)) > "$d/etc/state/last-tick"
out=$(AT=$((NOON + 1800)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(at_tag "$d")" == "$OLD" ]]; check "  the night's window leaves the restore in place" $? 0 "$(at_tag "$d") $out" "applied only by hand"
d=$(installed)
out=$(twes "$d" restore-commands); check "restore-commands with no update made here: refused" $? 1 "$out" "no update"
# Run by whoever pastes them, on a shop whose account has a space or an apostrophe in its name.
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update); odd="$TMPDIR/l'atelier du coin"; mkdir -p "$odd"; cp -a "$d/etc" "$odd/etc"
out=$(PATH="$TMPDIR/bin:$PATH" TWES_VALUES="$odd/etc/install.env" bash "$d/twes-in/scripts/onprem/twes" restore-commands); sed -n 's/^  //p' <<<"$out" > "$d/block"
bash -n "$d/block"; check "values in a folder with a space and an apostrophe: the commands still read as one" $? 0 "$(cat "$d/block")" ""
bash -c "$(grep '^rm -f ' "$d/block" | sed 's/ &&$//')"; [[ -f "$odd/etc/install.env" ]] && : > "$odd/etc/state/hold" && bash -c "$(grep '^rm -f ' "$d/block" | sed 's/ &&$//')" && [[ ! -e "$odd/etc/state/hold" ]]
check "  the hold there ended by them" $? 0 "$(grep '^rm -f ' "$d/block")" ""
rm -rf "$odd"
# The tick of a release from before the hold knows nothing of it: it is kept out by the lock an update takes, held by the
# terminal the commands run in, or it would start the shop on a database being written back.
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update)
out=$(twes "$d" restore-commands); [[ "$out" != *"exec 8>"* ]]; check "restore-commands to a release that knows the hold: no lock taken" $? 0 "$out" ""
git -C "$d/twes-in" checkout -q --detach "$OLD"; printf '#!/usr/bin/env bash\n' > "$d/twes-in/scripts/onprem/twes"; git -C "$d/twes-in" add scripts/onprem/twes
git -C "$d/twes-in" -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false commit -qm older; older=$(git -C "$d/twes-in" rev-parse HEAD)
git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "$NEW $older $LABEL" > "$d/etc/state/last-update"
out=$(twes "$d" restore-commands); check "  to one from before it: the update's lock held from before the checkout" 0 0 "$(sed -n 's/^  //p' <<<"$out" | grep -B 1 '^git checkout' | sed -n 1p)" "exec 8> $d/etc/state/update.lock && flock 8 &&"
check "    and let go just before the start" 0 0 "$(sed -n 's/^  //p' <<<"$out" | tail -n 2 | head -n 1)" "exec 8>&- &&"

d=$(installed)
out=$(RELEASE_CUT=before BACKUP_LABEL=$LABEL twes "$d" update); [[ "$(at_tag "$d")" == "$NEW" ]]
check "an update cut short while it deploys: the checkout left on the new release" $? 0 "$(at_tag "$d")" ""
check "  what it was doing written down" 0 0 "$(cat "$d/etc/state/update-in-progress")" "$NEW $(git -C "$d/twes-in" rev-parse "$OLD^{commit}") $LABEL"
out=$(twes "$d" start); check "  the next start takes the shop back to the release it ran" $? 0 "$out" "the update to $NEW was cut short: starting $OLD again"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  checked out again" $? 0 "$(at_tag "$d")" ""
check "  started from its own images" 0 0 "$(deployed)" "--again"
check "  the developer mailed" 0 0 "$(subject)" "Mise à jour vers $NEW interrompue, $OLD a repris"
check "  and the operators told, with the backup's label" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD label=$LABEL"
check "  the release written down as failed, so it is not applied again by itself" 0 0 "$(cat "$d/etc/state/failed-releases")" "$NEW"
[[ ! -e "$d/etc/state/update-in-progress" ]]; check "  and the journal cleared" $? 0 "" ""
out=$(twes "$d" start); [[ "$out" != *"cut short"* ]]; check "  a start after it: nothing more to take back" $? 0 "$out" "running:"

# Cut before any container was touched (the images still coming), the release that runs was never left: nothing is taken
# back, and the release is not counted as failed, or a shop closing at night would never be given it again.
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null
out=$(RELEASE_CUT=fetch BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(at_tag "$d")" == "$NEW" && -s "$d/etc/state/update-in-progress" ]]
check "an update cut short while its images download" $? 0 "$(at_tag "$d")" ""
: > "$d/twes-in/.git/index.lock"
out=$(twes "$d" start); check "  the next start says nothing had started" $? 0 "$out" "the update to $NEW was cut short before anything started"
check "  the checkout back on the release that runs, whatever lock the cut left" 0 0 "$(at_tag "$d")" "$OLD"
[[ ! -e "$d/etc/state/update-in-progress" ]] && ! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  neither cut short any more nor written down as failed" $? 0 "$(ls "$d/etc/state")" ""
check "  the developer mailed what happened" 0 0 "$(mailed)" "elle a été interrompue avant que rien ne démarre"
[[ "$(told)" != *installation.* && "$(deployed)" != *psql* ]]; check "  the operators told of no rollback, no support grant ended" $? 0 "$(told) $(deployed)" ""
echo $((NOON + 86400 - 900)) > "$d/etc/state/last-tick" # on all day, ticking
out=$(AT=$((NOON + 86400)) BACKUP_LABEL=$LABEL twes "$d" tick); check "  the next day's window takes it" $? 0 "$out" "updated to $NEW"
# A mark an earlier failure left says nothing of this one.
d=$(installed)
out=$(RELEASE_EXIT=1 BACKUP_LABEL=$LABEL twes "$d" update); rm -f "$d/etc/state/failed-releases"
out=$(RELEASE_CUT=fetch BACKUP_LABEL=$LABEL twes "$d" update); out=$(twes "$d" tick)
! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  after another try that did fail: read for itself" $? 0 "$out" "cut short before anything started"
# The checkout not going back (a full disk): said, mailed once a day, and tried again until it does. No policy, whose fetch
# would give the emptied store its objects back.
d=$(installed); twes "$d" policy off >/dev/null; out=$(RELEASE_CUT=fetch BACKUP_LABEL=$LABEL twes "$d" update); mv "$d/twes-in/.git/objects" "$d/objects.kept"; mkdir "$d/twes-in/.git/objects"
out=$(twes "$d" tick); check "  a checkout that does not go back: the developer mailed what to do" 0 0 "$(all_mailed)" "n'a pas pu y revenir"
[[ -s "$d/etc/state/update-in-progress" ]]; check "    kept for the next try" $? 0 "$out" ""
out=$(AT=$((NOON + 900)) twes "$d" tick); [[ "$(all_mailed)" != *"n'a pas pu y revenir"* ]]; check "    mailed once a day" $? 0 "$(all_mailed)" ""
rm -rf "$d/twes-in/.git/objects"; mv "$d/objects.kept" "$d/twes-in/.git/objects"
out=$(AT=$((NOON + 1800)) twes "$d" tick); [[ ! -e "$d/etc/state/update-in-progress" ]]; check "    and back once it can" $? 0 "$(at_tag "$d")" "$OLD"

# Which release runs is read from the history: the line of a rollback a full disk refused is written once it can be, or the
# next update would name the release that failed as the one to go back to.
d=$(installed)
out=$(BAD=$NEW AGAIN_UNLOGGED=1 BACKUP_LABEL=$LABEL twes "$d" update); check "a rollback whose line of history was lost: told as the rollback it is" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD label=$LABEL"
printf '2026-10-21T12:30:00Z star' >> "$d/etc/releases/history" # what the full disk took of it
out=$(twes "$d" tick); check "  the next tick writes it" $? 0 "$(tail -n 1 "$d/etc/releases/history")" " started $(git -C "$d/twes-in" rev-parse "$OLD^{commit}") again"
lines=$(wc -l < "$d/etc/releases/history"); out=$(AT=$((NOON + 900)) twes "$d" tick); check "    once" 0 0 "$(wc -l < "$d/etc/releases/history")" "$lines"

# A grant naming one operator reads as open to every operator to a release older than that column (S5.72a).
# The last « again » is the start's own, after the take-back has run.
grants_order() { deployed | tr '|' '\n' | sed -n 's/.*postgres psql.* -c .*/column/p; s/.*postgres psql.*-qtAX$/end/p; s/.*--again.*/again/p' | tr '\n' ' '; }
d=$(installed)
out=$(RELEASE_CUT=after BACKUP_LABEL=$LABEL twes "$d" update)
out=$(GRANTS_ENDED="2 1" twes "$d" start); check "taken back to a release that reads no operator's name: the grants naming one ended" $? 0 "$out" "ended 3 support grants naming an operator, which $OLD would read as open to every operator"
check "  before it starts again, and once more as it starts" 0 0 "$(grants_order)" "column end again column end again "
cmp -s "$TMPDIR/grants.sql" "$HERE/onprem/lib/end-named-grants.sql"; check "  through the statement the release taken back from carries" $? 0 "" ""
check "  the developer told how many" 0 0 "$(mailed)" "Accès du support nommant un opérateur fermés : 3 ($OLD les lirait ouverts à tous les opérateurs)."
check "  and the operators told the rollback as before" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD label=$LABEL"
d=$(installed)
out=$(RELEASE_CUT=before BACKUP_LABEL=$LABEL twes "$d" update)
out=$(GRANTS_ENDED=3 twes "$d" start); check "cut while its containers start, no record of it to reach the database through: ended as the release taken back starts" $? 0 "$out" "ended 3 support grants"
d=$(installed)
out=$(RELEASE_CUT=after BACKUP_LABEL=$LABEL twes "$d" update)
out=$(PSQL_DOWN_AT=$OLD GRANTS_ENDED="1" twes "$d" start); check "the database not answering once it starts: the shop still taken back" $? 0 "$out" "the support grants naming an operator could not be ended"
check "  and the developer told to end them by hand" 0 0 "$(mailed)" "n'ont pas pu être fermés : $OLD les lit ouverts à tous les opérateurs"
[[ "$(mailed)" != *"fermés : 1"* ]]; check "  a first close that answered is not told as enough" $? 0 "$(mailed)" ""
d=$(installed)
out=$(RELEASE_CUT=after BACKUP_LABEL=$LABEL twes "$d" update)
out=$(GRANT_COLUMN=0 twes "$d" start); [[ "$(grants_order)" == "column again column again " && "$(mailed)" != *"Accès du support"* ]]
check "a schema that names no operator: nothing ended, nothing said" $? 0 "$(grants_order) $(mailed)" ""
d=$(OLD_NAMES_OPERATORS=1 installed)
out=$(RELEASE_CUT=before BACKUP_LABEL=$LABEL twes "$d" update)
out=$(GRANTS_ENDED="2 1" twes "$d" start); [[ "$(grants_order)" == "again again " && "$(mailed)" != *"Accès du support"* ]]
check "taken back to a release that knows an operator's name: no grant touched" $? 0 "$(grants_order) $(mailed)" ""

d=$(installed)
out=$(RELEASE_CUT=before BACKUP_LABEL=$LABEL twes "$d" update)
# Cut inside git's own checkout: git leaves its lock behind, and with it every later checkout refused.
: > "$d/twes-in/.git/index.lock"
out=$(twes "$d" start); check "cut inside the checkout, its lock left behind: the next start still takes the shop back" $? 0 "$out" "the update to $NEW was cut short: starting $OLD again"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  checked out again" $? 0 "$(at_tag "$d")" ""
check "  the developer mailed" 0 0 "$(subject)" "Mise à jour vers $NEW interrompue, $OLD a repris"
[[ ! -e "$d/twes-in/.git/index.lock" ]]; check "  the lock gone" $? 0 "" ""

d=$(installed)
out=$(RELEASE_CUT=after BACKUP_LABEL=$LABEL twes "$d" update)
out=$(twes "$d" tick); check "cut once deployed and before its health was read: tick takes the shop back" $? 0 "$out" "the update to $NEW was cut short: starting $OLD again"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  checked out again" $? 0 "$(at_tag "$d")" ""
check "  the operators told" 0 0 "$(told)" "installation.rolled_back version=$NEW previous=$OLD label=$LABEL"

d=$(installed)
out=$(RELEASE_CUT=before BACKUP_LABEL=$LABEL twes "$d" update)
out=$(AGAIN_EXIT=1 twes "$d" start); check "cut short, and the release it ran does not start again: the restore is mailed" $? 1 "$out" "URGENT"
check "  with its commands" 0 0 "$(mailed)" "--set=$LABEL"
[[ ! -e "$d/etc/state/update-in-progress" ]]; check "  told once: the journal cleared" $? 0 "" ""

d=$(installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); [[ ! -e "$d/etc/state/update-in-progress" ]]
check "an update that ends leaves no journal" $? 0 "$out" "updated to $NEW"
d=$(installed)
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); [[ ! -e "$d/etc/state/update-in-progress" ]]
check "  nor one rolled back" $? 0 "$out" "starting $OLD again"

out=$(AT=$((NOON + 86400)) BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update)
check "a release that failed may be tried again by hand" $? 1 "$(deployed)" "--release"
# The edge has no healthcheck, so compose counts it ready before it listens: it gets the same time to settle as the api.
d=$(installed)
out=$(EDGE_FAILS=1 BACKUP_LABEL=$LABEL twes "$d" update); check "an edge that is still starting: asked again, the update kept" $? 0 "$out" "updated to $NEW"
! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  no failed release written down" $? 0 "" ""
d=$(installed)
out=$(EDGE_FAILS=99 BACKUP_LABEL=$LABEL twes "$d" update); check "  one that never answers: named, and rolled back" $? 1 "$out" "$NEW is unhealthy (edge)"
d=$(installed)
out=$(EDGE_FAILS=2 twes "$d" tick); check "  after a tick's own repair too" $? 0 "$(cat "$d/etc/state/twes.log")" "healthy again once started again"
[[ "$(told)" != *installation.unhealthy* && -z "$(mailed)" ]]; check "    nobody told" $? 0 "$(told)$(mailed)" ""

# A release whose start was never tried says nothing of the release: nothing is taken back, and the next try takes it.
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null
out=$(FETCH_CUT=1 BACKUP_LABEL=$LABEL twes "$d" tick); check "a download the network cut: said as such" $? 1 "$out" "$NEW could not be downloaded: nothing changed"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  the checkout back on the release that runs" $? 0 "$(at_tag "$d")" ""
[[ "$(deployed)" != *--again* ]]; check "  which was never stopped, so not started again" $? 0 "$(deployed)" ""
[[ ! -e "$d/etc/state/update-in-progress" ]] && ! grep -qsx "$NEW" "$d/etc/state/failed-releases"; check "  not written down as cut short or as failed" $? 0 "$(ls "$d/etc/state")" ""
check "  the developer mailed what happened" 0 0 "$(mailed)" "ses images n'ont pas pu être téléchargées"
[[ "$(told)" != *installation.* ]]; check "  the operators not told of a rollback that was none" $? 0 "$(told)" ""
echo $((NOON + 86400 - 900)) > "$d/etc/state/last-tick" # on all day, ticking
out=$(AT=$((NOON + 86400)) BACKUP_LABEL=$LABEL twes "$d" tick); check "  the next day's window takes it" $? 0 "$out" "updated to $NEW"
d=$(installed)
out=$(REFUSES=1 BACKUP_LABEL=$LABEL twes "$d" update); check "a release refused before anything started: no failure of its own either" $? 1 "$out" "$NEW was refused before anything started"
[[ "$(at_tag "$d")" == "$OLD" && ! -e "$d/etc/state/failed-releases" && "$(deployed)" != *--again* ]]; check "  the shop as it was" $? 0 "$(at_tag "$d") $(deployed)" ""
# A start that did fail is the release's own, and says so in the mail's language.
d=$(installed)
out=$(RELEASE_EXIT=1 BACKUP_LABEL=$LABEL twes "$d" update); check "a release that does not start: taken back" $? 1 "$out" "$NEW is unhealthy (the start)"
check "  written down as failed" 0 0 "$(cat "$d/etc/state/failed-releases")" "$NEW"
check "  the mail in French" 0 0 "$(mailed)" "ne répondait pas (en échec : le démarrage)"
[[ "$(mailed)" != *"the start"* ]]; check "    throughout" $? 0 "$(mailed)" ""
d=$(shop)
out=$(RELEASE_EXIT=1 twes "$d" update); check "  a first install's too" $? 1 "$(mailed)" "ne répond pas (en échec : le démarrage)"
d=$(shop)
out=$(FETCH_CUT=1 twes "$d" update); check "a first install's download cut: said, nothing written down as failed" $? 1 "$(mailed)[$(cat "$d/etc/state/failed-releases" 2>/dev/null)]" "L'installation de $NEW n'a pas commencé : ses images n'ont pas pu être téléchargées"
# install runs update in a condition, where a failing line is passed over: a checkout that does not move is said.
d=$(installed); mkdir "$d/twes-in/two"; echo mine > "$d/twes-in/two/file"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a checkout git cannot move: nothing deployed" $? 1 "$out" "nothing changed"
[[ "$(deployed)" != *--release* && "$(at_tag "$d")" == "$OLD" ]]; check "  at the release that runs" $? 0 "$(at_tag "$d") $(deployed)" ""
# signed releases
d=$(UNPINNED=1 shop)
out=$(twes "$d" pin-key "$TMPDIR/release-key.asc"); check "pin-key: the release key pinned, its fingerprint said" $? 0 "$out" "$DEV"
out=$(twes "$d" pin-key "$TMPDIR/secret-key.asc"); check "pin-key: a file holding a secret key refused" $? 1 "$out" "secret key"
out=$(twes "$d" pin-key "$TMPDIR/release-key.asc.none"); check "pin-key: no such file refused" $? 1 "$out" "no key file"
printf 'not a key\n' > "$TMPDIR/nothing.asc"
out=$(twes "$d" pin-key "$TMPDIR/nothing.asc"); check "pin-key: a file holding no key refused" $? 1 "$out" "no public key"
d=$(DEEP=1 UNPINNED=1 shop)
out=$(twes "$d" pin-key "$TMPDIR/release-key.asc"); check "pin-key in a deep folder: pinned all the same" $? 0 "$out" "$DEV"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "  and a release verified and taken there" $? 0 "$(deployed)" "--release"
leftover=$(compgen -G '/tmp/twes-gpg.*'); check "  no link to the keys left behind" $? 1 "$leftover" ""
d=$(UNPINNED=1 shop)
out=$(twes "$d" update); check "no key pinned: nothing installed, saying how to pin one" $? 1 "$out" "twes pin-key"
[[ "$(deployed)" != *--release* ]]; check "  nothing deployed" $? 0 "$(deployed)" ""
d=$(SIGN_NEW=none installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "an unsigned release tag: refused" $? 1 "$out" "$NEW is not signed by the release key pinned here"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  the checkout left where it was" $? 0 "$(at_tag "$d")" ""
[[ "$(deployed)" != *--release* && "$(deployed)" != *before-update* ]]; check "  nothing backed up or deployed" $? 0 "$(deployed)" ""
check "  the developer mailed" 0 0 "$(subject)" "Mise à jour refusée"
check "  and the operators told" 0 0 "$(told)" "installation.update_refused version=$NEW"
d=$(SIGN_NEW=other installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a tag signed by another key: refused" $? 1 "$out" "not signed by the release key pinned here"
d=$(SIGN_NEW=other installed); twes "$d" policy auto 13:00-14:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); check "auto: a refused tag refused, the operators told" 0 0 "$(told)" "installation.update_refused"
rm -f "$d/etc/state/update-tried"; echo $((NOON + 86400 - 900)) > "$d/etc/state/last-tick" # on all day, ticking
out=$(AT=$((NOON + 86400)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ -z "$(told)" && "$(deployed)" != *--release* ]]; check "  and the next day neither tried nor told again" $? 0 "$(told)$(deployed)" ""
check "  saying it waits for a hand" 0 0 "$out" "applied only by hand"
d=$(SIGN_NEW=none installed); twes "$d" policy notify >/dev/null
out=$(twes "$d" tick); [[ "$(told)" != *update_available* ]]; check "notify: an unsigned release never announced to the owners" $? 0 "$(told)" ""
check "  but the operators alerted: the default policy hides no forged tag" 0 0 "$(told)" "installation.update_refused version=$NEW"
check "  mailed too" 0 0 "$(subject)" "Mise à jour refusée"
check "  written down as refused" 0 0 "$(cat "$d/etc/state/refused-releases")" "$NEW"
out=$(AT=$((NOON + 900)) twes "$d" tick); [[ -z "$(told)" && -z "$(mailed)" ]]; check "  and the next tick alerts it no more" $? 0 "$(told)$(mailed)" ""
d=$(installed); twes "$d" policy notify >/dev/null
out=$(twes "$d" tick); [[ "$(told)" != *update_refused* ]]; check "notify: a signed release alerts no one" $? 0 "$(told)" ""


d=$(installed)
out=$(HEALTH_OK=1 ALL_BAD=1 BACKUP_LABEL=$LABEL twes "$d" update); check "the way back unhealthy too: an urgent mail" $? 1 "$(subject)" "URGENT"
check "  naming the restore to the backup before the update" 0 0 "$(mailed)" "--set=$LABEL --type=immediate"
check "  its files from that backup's copy" 0 0 "$(mailed)" "restic restore latest --tag $LABEL --host twes"
check "  whatever lock a power cut left on them" 0 0 "$(mailed)" "--path /files --include /files --target / --no-lock < /dev/null"
check "  the commit to check out first" 0 0 "$(mailed)" "git checkout --detach $(git -C "$d/twes-in" rev-parse "$OLD^{commit}")"
check "  and the operators told" 0 0 "$(told)" "installation.update_failed version=$NEW"

d=$(installed)
out=$(twes "$d" update); check "a backup that names nothing stops the update" $? 1 "$(told)" "installation.backup_failed version=$NEW step=before-update"
[[ "$(at_tag "$d")" == "$OLD" && "$(deployed)" != *"--release"* ]]; check "  and nothing changed" $? 0 "$(deployed)" ""
check "  the developer told why" 0 0 "$(subject)" "sauvegarde d'avant"

d=$(installed); mv "$d/twes-in/.git/config" "$d/config.kept"; printf '[core]\n\trepositoryformatversion = 0\n[remote "origin"]\n\turl = %s\n' "$TMPDIR/nowhere.git" > "$d/twes-in/.git/config"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "no network: nothing changes" $? 1 "$out" "nothing changed"

# alerts
d=$(installed)
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update)
check "the relay is the shop's account, STARTTLS required" 0 0 "$(grep smtp "$TMPDIR/curl.calls")" "--ssl-reqd --netrc-file"
check "  at its host and port" 0 0 "$(cat "$TMPDIR/mail.url")" "smtp://smtp.gmail.com:587"
check "  the account and password decoded from the address, in a netrc" 0 0 "$(cat "$TMPDIR/mail.netrc")" "machine smtp.gmail.com login shop@gmail.com password abcd efgh"
grep -q "abcd" "$TMPDIR/curl.calls"; check "  never on curl's command line" $? 1 "" ""
[[ -z "$(ls "$d/etc/state" | grep -E 'netrc|eml')" ]]; check "  and not left behind" $? 0 "$(ls "$d/etc/state")" ""
check "  the mail to the developer" 0 0 "$(mailed)" "To: dev@example.test"

d=$(installed)
out=$(TELL_EXIT=1 BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "an application that does not answer: the alert held back" $? 1 "$out" "held back"
check "  written down" 0 0 "$(cat "$d/etc/state/pending-alerts")" "installation.rolled_back"
out=$(twes "$d" start); check "  delivered once it answers" $? 0 "$(told)" "installation.rolled_back"
[[ ! -e "$d/etc/state/pending-alerts" ]]; check "  and forgotten" $? 0 "" ""
d=$(installed)
out=$(TELL_EXIT=2 TELL_SAYS="unhealthy needs check." BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update)
check "a line the application refuses: said with its reason" $? 1 "$out" "refused installation.rolled_back: unhealthy needs check."
[[ ! -e "$d/etc/state/pending-alerts" ]]; check "  never held back, since it would never be delivered" $? 0 "" ""
d=$(installed)
out=$(TELL_EXIT=1 BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update)
out=$(TELL_EXIT=2 twes "$d" start); check "a held line the application refuses: said" $? 0 "$out" "refused installation.rolled_back"
[[ ! -e "$d/etc/state/pending-alerts" ]]; check "  and dropped" $? 0 "" ""

d=$(installed); sed -i 's|^ALERT_EMAIL=.*|ALERT_EMAIL=|' "$d/etc/install.env"
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" update); check "without ALERT_EMAIL nothing is mailed, and it says so" $? 1 "$out" "not mailed"

# policy
d=$(installed)
out=$(twes "$d" policy auto 13:00-14:00); check "updates inside a window" $? 0 "$out" "between 13:00 and 14:00"
d2=$(installed); echo 'SHOP_TIME_ZONE=Europe/Paris' >> "$d2/etc/install.env"
out=$(twes "$d2" policy auto 13:00-14:00); check "  in the shop's own time zone" $? 0 "$out" "Europe/Paris time"
sed -i 's|^SHOP_TIME_ZONE=.*|SHOP_TIME_ZONE=Paris|' "$d2/etc/install.env"
out=$(twes "$d2" policy auto 13:00-14:00); check "  one no clock knows: refused rather than read as UTC" $? 1 "$out" "SHOP_TIME_ZONE=Paris"
sed -i 's|^UPDATE_POLICY=.*|UPDATE_POLICY=notify|' "$d2/etc/install.env"; out=$(twes "$d2" tick); check "    the tick goes on, in Tunis's" $? 0 "$out" "(one such as Europe/Paris): Africa/Tunis is used"
check "  written in the values" 0 0 "$(grep -E '^UPDATE_(POLICY|WINDOW)=' "$d/etc/install.env" | tr '\n' ' ')" "UPDATE_POLICY=auto UPDATE_WINDOW=13:00-14:00"
check "  which stay readable by their owner alone" 0 0 "$(stat -c %a "$d/etc/install.env")" "600"
out=$(twes "$d" policy auto 1pm); check "a window not written HH:MM-HH:MM is refused" $? 1 "$out" "HH:MM-HH:MM"
out=$(twes "$d" policy auto 14:00-13:00); check "a window that ends before it starts is refused" $? 1 "$out" "ends before"
before=$(cat "$d/etc/install.env"); out=$(twes "$d" policy auto $'13:00-14:00\nUPDATE_POLICY=off'); check "a value holding a new line: refused" $? 1 "$out" "refused"
[[ "$(cat "$d/etc/install.env")" == "$before" ]]; check "  and nothing written" $? 0 "$(cat "$d/etc/install.env")" ""
# The window's own reading refuses that one first; what writes the values refuses it for every other value too.
sed -n '/^set_value()/,/^}/p' "$HERE/onprem/twes" > "$d/set-value.sh"
out=$(values="$d/etc/install.env" bash -c '. "$1"; set_value MAILER_SENDER "$2"' _ "$d/set-value.sh" $'a@b.test\nUPDATE_POLICY=off' 2>&1); check "  whichever value it is" $? 1 "$out" "MAILER_SENDER holds a line end"
out=$(values="$d/etc/install.env" bash -c '. "$1"; set_value MAILER_SENDER "$2"' _ "$d/set-value.sh" $'a@b.test\r' 2>&1); check "  and a carriage return, a Windows paste's" $? 1 "$out" "MAILER_SENDER holds a line end"
[[ "$(cat "$d/etc/install.env")" == "$before" ]]; check "    nothing written by either" $? 0 "$(cat "$d/etc/install.env")" ""
out=$(twes "$d" policy notify); check "back to notify, the window cleared" $? 0 "$(grep -E '^UPDATE_(POLICY|WINDOW)=' "$d/etc/install.env" | tr '\n' ' ')" "UPDATE_POLICY=notify UPDATE_WINDOW= "
out=$(twes "$d" policy sometimes); check "any other policy is refused" $? 2 "$out" "Usage"

# offsite
d=$(installed)
out=$(twes "$d" offsite on); check "the off-site copy needs its bucket first" $? 1 "$out" "BACKUP_S3_ENDPOINT"
sed -i -e 's|^BACKUP_S3_ENDPOINT=.*|BACKUP_S3_ENDPOINT=s3.example|' -e 's|^BACKUP_S3_BUCKET=.*|BACKUP_S3_BUCKET=b|' -e 's|^BACKUP_S3_REGION=.*|BACKUP_S3_REGION=r|' \
  -e 's|^BACKUP_S3_KEY=.*|BACKUP_S3_KEY=k|' -e 's|^BACKUP_S3_SECRET=.*|BACKUP_S3_SECRET=s|' "$d/etc/install.env"
out=$(twes "$d" offsite on); check "  given, it is switched on" $? 0 "$(grep '^BACKUP_OFFSITE=' "$d/etc/install.env")" "BACKUP_OFFSITE=on"
check "  and the installation started again over it" 0 0 "$(deployed)" "--again"
check "  where it goes, said" 0 0 "$(twes "$d" status)" "off site: on, copied every hour to the bucket b"

# twes offsite drive: the shop's Google Drive, opened by its own person with a code.
CLIENT=123-abc.apps.googleusercontent.com
PASS='a long shop passphrase'
driving() { rm -f "$TMPDIR/drive.asked" "$TMPDIR/drive.tries" "$TMPDIR/curl.calls"; twes "$@"; }
drive_untouched() { grep -E '^BACKUP_(DRIVE_[A-Z_]+|OFFSITE_KIND|OFFSITE)=' "$1/etc/install.env" | tr '\n' ' '; }
NO_DRIVE="BACKUP_OFFSITE=off BACKUP_OFFSITE_KIND=s3 BACKUP_DRIVE_CLIENT_ID= BACKUP_DRIVE_CLIENT_SECRET= BACKUP_DRIVE_TOKEN= BACKUP_DRIVE_FOLDER= "
d=$(installed)
out=$(printf '%s\nGOCSPX-se_cret\n' "$CLIENT" | DRIVE_ANSWERS="authorization_pending lost granted" driving "$d" offsite drive)
check "twes offsite drive: on, to the shop's Google Drive" $? 0 "$out" "off-site copy on, to the shop's Google Drive, folder twes-in-"
check "  the page to open and the code to type, said" 0 0 "$out" "open https://www.google.com/device
and type GQVQ-JKEC"
check "  asked for the files it writes there, and nothing else" 0 0 "$(sed -n 1p "$TMPDIR/drive.asked")" "client_id=$CLIENT&scope=https%3A%2F%2Fwww.googleapis.com%2Fauth%2Fdrive.file"
check "  asked again until it is allowed, a connection lost meanwhile" 0 0 "$(cat "$TMPDIR/drive.tries")" "3"
check "  with the code Google gave" 0 0 "$(sed -n 2p "$TMPDIR/drive.asked")" "client_id=$CLIENT&client_secret=GOCSPX-se_cret&device_code=AH-1Ng%2F3x&grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Adevice_code"
[[ "$(cat "$TMPDIR/curl.calls")" != *GOCSPX* && "$(cat "$TMPDIR/curl.calls")" != *AH-1Ng* ]]; check "  neither secret nor code on curl's command line" $? 0 "$(cat "$TMPDIR/curl.calls")" ""
[[ "$out" != *GOCSPX* && "$out" != *1//03* ]]; check "  nor either secret said" $? 0 "$out" ""
check "  the access kept as Google gave it, byte for byte" 0 0 "[$(value_of "$d" BACKUP_DRIVE_TOKEN)]" "[1//03-aB_c.D~e+f=]"
check "  its client" 0 0 "$(value_of "$d" BACKUP_DRIVE_CLIENT_ID) $(value_of "$d" BACKUP_DRIVE_CLIENT_SECRET)" "$CLIENT GOCSPX-se_cret"
check "  the kind, and the switch" 0 0 "$(value_of "$d" BACKUP_OFFSITE_KIND) $(value_of "$d" BACKUP_OFFSITE)" "drive on"
check "  the values still their owner's alone" 0 0 "$(stat -c %a "$d/etc/install.env")" "600"
check "  the installation started again over it" 0 0 "$(deployed)" "--again"
folder=$(value_of "$d" BACKUP_DRIVE_FOLDER)
[[ "$folder" =~ ^twes-in-[A-Za-z0-9-]+-20261021$ ]]; check "  a folder of this shop's own" $? 0 "$folder" ""
check "  status says where" 0 0 "$(twes "$d" status)" "off site: on, copied every hour to the shop's Google Drive, folder $folder"
printf '%s\n%s\n' "$PASS" "$PASS" | twes "$d" escrow "$(mktemp -d)" > /dev/null
check "  the sealed keys hold what opens it" 0 0 "$(bash -c '. "$1"; escrow_keys "$2"' _ "$HERE/onprem/lib/escrow.sh" "$d/etc/install.env" | sed 's/=.*//' | grep -E 'DRIVE|KIND' | tr '\n' ' ')" \
  "BACKUP_DRIVE_CLIENT_ID BACKUP_DRIVE_CLIENT_SECRET BACKUP_DRIVE_FOLDER BACKUP_DRIVE_TOKEN BACKUP_OFFSITE_KIND "
# The access taken back at Google, or six months unused: asked again, its client known, the same folder gone on with.
sed -i 's/^BACKUP_DRIVE_TOKEN=.*/BACKUP_DRIVE_TOKEN=old/' "$d/etc/install.env"
out=$(AT=$((NOON + 40 * 86400)) driving "$d" offsite drive < /dev/null); check "  run again: another access, no question asked" $? 0 "$(value_of "$d" BACKUP_DRIVE_TOKEN)" "1//03"
check "    in the same folder" 0 0 "$(value_of "$d" BACKUP_DRIVE_FOLDER)" "$folder"
out=$(driving "$d" offsite off); check "  switched off" $? 0 "$(value_of "$d" BACKUP_OFFSITE) $(value_of "$d" BACKUP_OFFSITE_KIND)" "off drive"
out=$(driving "$d" offsite on); check "  and on again, still the Drive" $? 0 "$(value_of "$d" BACKUP_OFFSITE) $(value_of "$d" BACKUP_OFFSITE_KIND)" "on drive"
out=$(driving "$d" offsite bucket); check "  back to a bucket: its values first" $? 1 "$out" "BACKUP_S3_ENDPOINT is empty"
check "    nothing changed" 0 0 "$(value_of "$d" BACKUP_OFFSITE) $(value_of "$d" BACKUP_OFFSITE_KIND)" "on drive"
sed -i 's/^\(BACKUP_S3_[A-Z]*\)=$/\1=there/' "$d/etc/install.env"
out=$(driving "$d" offsite bucket); check "    given, it goes there" $? 0 "$(value_of "$d" BACKUP_OFFSITE) $(value_of "$d" BACKUP_OFFSITE_KIND)" "on s3"
d=$(installed); sed -i 's/^BACKUP_OFFSITE_KIND=.*/BACKUP_OFFSITE_KIND=drive/' "$d/etc/install.env"
out=$(driving "$d" offsite on); check "  on, its access never given: said how" $? 1 "$out" "twes offsite drive asks for"
d=$(installed); sed -i 's/^BACKUP_OFFSITE_KIND=.*/BACKUP_OFFSITE_KIND=ftp/' "$d/etc/install.env"
out=$(driving "$d" offsite on); check "  a kind nobody knows refused" $? 1 "$out" "BACKUP_OFFSITE_KIND=ftp"
d=$(installed); sed -i '/^BACKUP_\(OFFSITE_KIND\|DRIVE_[A-Z_]*\)=/d' "$d/etc/install.env"
out=$(printf '%s\ns\n' "$CLIENT" | driving "$d" offsite drive); check "  a shop installed before Drive: its values added" $? 0 "$(value_of "$d" BACKUP_OFFSITE_KIND) $(value_of "$d" BACKUP_DRIVE_TOKEN)" "drive 1//03"
d=$(installed)
drive_refused() { check "  $1" "$code" 1 "$out" "$2"; check "    nothing written" 0 0 "[$(drive_untouched "$d")]" "[$NO_DRIVE]"; }
out=$(printf 'my client\n' | driving "$d" offsite drive); code=$?; drive_refused "a client's id that is none refused" "ends in .apps.googleusercontent.com"
out=$(printf '%s\n\n' "$CLIENT" | driving "$d" offsite drive); code=$?; drive_refused "no secret refused" "a Google client's secret"
[[ ! -e "$TMPDIR/drive.asked" ]]; check "    Google not asked" $? 0 "" ""
while IFS='|' read -r code_says answers name wanted; do
  out=$(printf '%s\ns\n' "$CLIENT" | DRIVE_CODE=$code_says DRIVE_ANSWERS=$answers driving "$d" offsite drive); code=$?; drive_refused "$name" "$wanted"
done <<'CASES'
silent||no internet|Google does not answer
invalid_client||a client Google does not know|TVs and Limited Input devices
|access_denied|the person says no|did not allow it
|expired_token|the code over|gives another
|org_internal|an organization that forbids it|its administrator
|new_error|an error nobody wrote down|Google refused (new_error)
|brief|an access that does not last|no lasting access
|other|something else allowed|something else than writing its own files
CASES
out=$(printf '%s\ns\n' "$CLIENT" | DRIVE_ENDS=1 DRIVE_ANSWERS=authorization_pending driving "$d" offsite drive); code=$?; drive_refused "nobody comes" "nobody allowed it in time"

# A folder a program keeps the same as an account on the internet is no place for the backups.
d=$(installed); drives=$(mktemp -d); mkdir -p "$drives/G/My Drive/twes" "$drives/OneDrive - Shop/twes" "$drives/plain/Dropbox-old/twes" "$drives/mirrored/a/twes" "$drives/usb"
ln -s "$drives/G/My Drive" "$drives/usb/link"; mkdir "$drives/mirrored/.tmp.driveupload"
for folder in "G/My Drive/twes" "OneDrive - Shop/twes" mirrored/a/twes usb/link/twes; do
  sed -i -e '/^BACKUP_FOLDER_ID=/d' -e "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$drives/$folder|" "$d/etc/install.env"; : > "$TMPDIR/deploy.calls"
  out=$(twes "$d" start); check "backups in a synced folder refused: $folder" $? 1 "$out" "keeps the same as an account on the internet"
  [[ "$(deployed)" != *--again* && ! -e "$drives/$folder/twes-in-backups.id" ]]; check "  nothing started, nothing written there" $? 0 "$(deployed)" ""
done
check "  the way to a copy on Drive said" 0 0 "$out" "twes offsite drive"
out=$(twes "$d" tick); check "  the developer mailed at the tick" $? 0 "$(subject)" "synchronis"
sed -i "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$drives/plain/Dropbox-old/twes|" "$d/etc/install.env"
out=$(twes "$d" start); check "  a name that only begins as one of theirs taken" $? 0 "$out" "running:"
# One named before twes looked: its backups go on, and status says what they are worth.
d=$(installed); echo older > "$drives/G/My Drive/twes/twes-in-backups.id"
sed -i "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$drives/G/My Drive/twes|" "$d/etc/install.env"; echo BACKUP_FOLDER_ID=older >> "$d/etc/install.env"
out=$(twes "$d" start); check "  one a shop has used until now: it still opens" $? 0 "$out" "running:"
check "    at risk in status" 0 0 "$(twes "$d" status)" "synced:   AT RISK: the backups' folder $drives/G/My Drive/twes is inside $drives/G/My Drive"

# A restore stops every container and runs for longer than a quarter hour: held, nothing scheduled starts them again.
d=$(installed)
out=$(twes "$d" hold on); check "hold on: what is scheduled acts on nothing until the hold ends" $? 0 "$out" "twes hold off"
out=$(ALL_BAD=1 twes "$d" tick); [[ "$(deployed)" != *--again* ]]; check "  held, an unhealthy tick starts nothing" $? 0 "$(deployed)" ""
check "  and says it is held" 0 0 "$(cat "$d/etc/state/twes.log")" "held for a restore"
[[ -z "$(told)" && -z "$(mailed)" ]]; check "  nor tells anyone the stopped installation is unhealthy" $? 0 "$(told)$(mailed)" ""
out=$(ADDRESS=192.168.1.42 twes "$d" tick); [[ "$(deployed)" != *--again* ]]; check "  nor a new address" $? 0 "$(deployed)" ""
out=$(twes "$d" start); check "  start refused while held, as the start at boot would run it mid-restore" $? 1 "$out" "held for a restore"
[[ "$(deployed)" != *--again* ]]; check "  starting nothing" $? 0 "$(deployed)" ""
out=$(twes "$d" update); check "  update refused while held" $? 1 "$out" "held for a restore"
check "  twes status says so" 0 0 "$(twes "$d" status)" "held:     for a restore since 2026-10-21"
out=$(twes "$d" hold off); check "hold off: what is scheduled acts again" $? 0 "$out" "hold ended"
out=$(HEALTH_FAILS=1 twes "$d" tick); check "  an unhealthy tick starts it again" $? 0 "$(deployed)" "--again"
out=$(twes "$d" hold); check "hold takes on or off" $? 2 "$out" "Usage"
# Left on once the restore is done, it silences everything that would say something is wrong: said once a shop day.
d=$(installed); twes "$d" hold on >/dev/null; out=$(AT=$((NOON + 7200)) twes "$d" tick); [[ -z "$(mailed)" ]]; check "held for two hours, a restore's time: nothing mailed" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 14400)) twes "$d" tick); check "held for four hours: the developer mailed" $? 0 "$(subject)" "tenue à l'arrêt depuis"
check "  how to end it" 0 0 "$(mailed)" "twes hold off"
out=$(AT=$((NOON + 15300)) twes "$d" tick); [[ -z "$(mailed)" ]]; check "  not again that day" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 86400)) twes "$d" tick); check "  again the next, while it lasts" $? 0 "$(subject)" "tenue à l'arrêt depuis"
[[ "$(deployed)" != *--again* ]]; check "  and still nothing started" $? 0 "$(deployed)" ""
out=$(MAIL_EXIT=1 AT=$((NOON + 172800)) twes "$d" tick); out=$(AT=$((NOON + 173700)) twes "$d" tick); check "  one that did not leave: sent by the next tick, held or not" $? 0 "$(subject)" "tenue à l'arrêt depuis"
# A start, tick or update already running when the hold is asked for is waited for: begun before it, it would start
# the installation in the middle of the restore.
d=$(installed)
( exec 9> "$d/etc/state/start.lock"; flock 9; sleep 3 ) & sleeper=$!
sleep 0.5
began=$SECONDS; out=$(twes "$d" hold on); code=$?; waited=$((SECONDS - began)); wait "$sleeper"
(( code == 0 && waited >= 2 )); check "hold on waits for a start already running ($waited s)" $? 0 "$out" "held: tick and update"
rm -f "$d/etc/state/hold"
( exec 8> "$d/etc/state/update.lock"; flock 8; sleep 6 ) & sleeper=$!
sleep 0.5
out=$(TWES_HOLD_WAIT=1 twes "$d" hold on); check "  one still running after the wait: refused" $? 1 "$out" "still running"
[[ ! -e "$d/etc/state/hold" ]]; check "  and nothing held" $? 0 "" ""
# A mark left by an export killed earlier names a process long gone: a hold taken since is the restore's own.
d=$(installed); echo "another-boot 1" > "$d/etc/state/export-hold"; twes "$d" hold on >/dev/null
out=$(twes "$d" tick); check "a hold taken over an old export's mark: kept by the tick" $? 0 "[$( [[ -f "$d/etc/state/hold" ]] && echo held)]" "[held]"
wait "$sleeper"

# tick
d=$(installed)
out=$(ADDRESS=192.168.1.42 twes "$d" tick); check "a new network address: started again at it" $? 0 "$(deployed)" "LAN_HOST=192.168.1.42 --again"
check "  and the owners and operators told the address phones now open" 0 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.42"
d=$(installed)
out=$(NO_ROUTE=1 twes "$d" tick); check "no network at all: started again on this computer alone" $? 0 "$(deployed)" "LAN_HOST=127.0.0.1 --again"
[[ "$(told)" != *address_moved* ]]; check "  and no phone told to open an address none can reach" $? 0 "$(told)" ""
# The start a move asks for is a start: what is still settling after it is left its ten minutes, and the tick that made
# it holds no lock of it any more.
d=$(installed)
out=$(ADDRESS=192.168.1.42 HEALTH_FAILS=1 TWES_START_WAIT=1 twes "$d" tick); check "unhealthy just after a move's own start: left to settle" $? 0 "$out" "within ten minutes of a start"
[[ "$out" != *"another twes start is running"* && -z "$(mailed)" ]]; check "  no second start waited for, nobody mailed" $? 0 "$out$(mailed)" ""
# Under WSL, Linux's clock may lag Windows' after a waking, and the application dates invoices and journals with it.
wsl() { PLATFORM=wsl ADDRESS=192.168.1.20 twes "$@"; }
d=$(installed)
out=$(WINDOWS_NOW=$((NOON - 95)) wsl "$d" tick); check "under WSL, Linux's clock 95 s ahead of Windows': the operators told" $? 0 "$(told)" "installation.clock_off seconds=95"
check "  said in its log" 0 0 "$(cat "$d/etc/state/twes.log")" "Linux's clock is 95 s off Windows'"
[[ -z "$(mailed)" ]]; check "  told in the application only, as a moved address is" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 900)) WINDOWS_NOW=$((NOON + 900 - 120)) wsl "$d" tick); [[ "$(told)" != *clock_off* ]]; check "  once per episode, not every quarter hour" $? 0 "$(told)" ""
out=$(AT=$((NOON + 1800)) WINDOWS_NOW=$((NOON + 1800 + 30)) wsl "$d" tick); [[ "$(told)" != *clock_off* ]]; check "  within a minute again: nobody told" $? 0 "$(told)" ""
out=$(AT=$((NOON + 2700)) WINDOWS_NOW=$((NOON + 2700 + 61)) wsl "$d" tick); check "  then off anew, behind this time: told again" $? 0 "$(told)" "installation.clock_off seconds=61"
d=$(installed)
out=$(WINDOWS_NOW=$((NOON + 60)) wsl "$d" tick); [[ "$(told)" != *clock_off* ]]; check "a minute exactly is not off" $? 0 "$(told)" ""
out=$(AT=$((NOON + 900)) WINDOWS_NOW=$((NOON + 900)) wsl "$d" tick); [[ "$(told)" != *clock_off* && "$(cat "$d/etc/state/twes.log")" != *"clock is"* ]]; check "  nor the same time" $? 0 "$(told)" ""
d=$(installed); echo $((NOON - 300)) > "$d/etc/state/started-at"
out=$(WINDOWS_NOW=$((NOON + 600)) wsl "$d" tick); [[ "$(told)" != *clock_off* ]]; check "within ten minutes of a start or a waking: left to settle" $? 0 "$(told)" ""
check "  and said" 0 0 "$out" "within ten minutes of a start or a waking: read again at the next tick"
d=$(installed)
out=$(WINDOWS_NOW=garbled wsl "$d" tick); [[ "$(told)" != *clock_off* ]]; check "Windows' clock unreadable: nobody told" $? 0 "$(told)" ""
check "  said once" 0 0 "$out" "Windows' clock could not be read"
out=$(AT=$((NOON + 900)) WINDOWS_NOW=garbled wsl "$d" tick); [[ "$out" != *"clock could not"* ]]; check "  not every quarter hour" $? 0 "$out" ""
d=$(installed)
out=$(WINDOWS_NOW=$((NOON + 600)) twes "$d" tick); [[ "$(told)" != *clock_off* && "$out" != *clock* ]]; check "on Linux, no Windows clock is read" $? 0 "$out$(told)" ""
d=$(installed)
out=$(ALL_BAD=1 twes "$d" tick); check "unhealthy: the developer told" $? 0 "$(subject)" "ne va pas bien (queue)"
check "  and the operators" 0 0 "$(told)" "installation.unhealthy check=queue"
out=$(AT=$((NOON + 900)) ALL_BAD=1 twes "$d" tick); [[ -z "$(told)" ]]; check "  once, not every quarter hour" $? 0 "$(told)" ""
out=$(AT=$((NOON + 1800)) twes "$d" tick); out=$(AT=$((NOON + 1800)) ALL_BAD=1 twes "$d" tick)
check "  and again once it mended and failed anew" $? 0 "$(told)" "installation.unhealthy"

d=$(installed)
out=$(HEALTH_FAILS=1 twes "$d" tick); check "unhealthy, as after Docker restarted: started again by itself" $? 0 "$(deployed)" "LAN_HOST=192.168.1.20 --again"
check "  said in its log" 0 0 "$(cat "$d/etc/state/twes.log")" "unhealthy (queue): starting the installation again"
[[ "$(told)" != *installation.unhealthy* && -z "$(mailed)" ]]; check "  healthy again, nobody told" $? 0 "$(told)$(mailed)" ""
check "  and twes status says when" 0 0 "$(twes "$d" status)" "started again by tick: 1 time(s), last "
out=$(AT=$((NOON + 900)) HEALTH_FAILS=1 twes "$d" tick); check "  a new episode: started again once more" $? 0 "$(deployed)" "--again"
d=$(installed)
out=$(ALL_BAD=1 twes "$d" tick); check "still unhealthy once started again: told, saying so" $? 0 "$(mailed)" "relancée"
out=$(AT=$((NOON + 900)) ALL_BAD=1 twes "$d" tick); [[ "$(deployed)" != *--again* ]]; check "  started again once per episode, not every quarter hour" $? 0 "$(deployed)" ""
d=$(installed)
out=$(AGAIN_EXIT=1 ALL_BAD=1 twes "$d" tick); [[ "$out" != *"running: https://localhost"* ]]; check "a repair whose start fails is not said to run" $? 0 "$out" "starting the installation again"
check "  nor written down as a start" 0 0 "$(cat "$d/etc/state/started-at")" "$((NOON - 7200))"
check "  and told" 0 0 "$(told)" "installation.unhealthy check=queue"
# A hold taken on a clock that ran ahead: forgotten, it is said all the same.
d=$(installed); echo $((NOON + 30 * 86400)) > "$d/etc/state/hold"
out=$(twes "$d" tick); out=$(AT=$((NOON + 14400)) twes "$d" tick); check "held on a clock since set back, then left on: the developer mailed" 0 0 "$(subject)" "tenue à l'arrêt depuis"

# A clock that ran ahead and was set back leaves moments still to come: counted from, every repair, alert and update
# would stay silent until that day.
for name in woke-at started-at; do
  d=$(installed); echo $((NOON + 30 * 86400)) > "$d/etc/state/$name"; echo $((NOON - 900)) > "$d/etc/state/last-tick"
  out=$(ALL_BAD=1 twes "$d" tick); check "$name on a clock since set back: said" $? 0 "$out" "$name was written on a clock since set back"
  out=$(AT=$((NOON + 900)) ALL_BAD=1 twes "$d" tick); check "  unhealthy at the next tick: started again" $? 0 "$(deployed)" "--again"
  check "    and told" 0 0 "$(told)" "installation.unhealthy"
done
d=$(installed); echo $((NOON - 300)) > "$d/etc/state/started-at"
out=$(ALL_BAD=1 twes "$d" tick); [[ "$(deployed)" != *--again* && "$(told)" != *installation.unhealthy* ]]
check "  never within ten minutes of a start: it may still be settling" $? 0 "$(deployed)" ""
d=$(installed); exec 9> "$d/etc/state/start.lock"; flock 9
out=$(TWES_START_WAIT=1 twes "$d" start); check "a start while another runs: waits for it, then refused naming it" $? 1 "$out" "another twes start is running"
exec 9>&-

d=$(installed)
out=$(OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick)
check "a failed backup step: the developer told" $? 0 "$(subject)" "Sauvegarde en échec : copy"
check "  and the operators" 0 0 "$(told)" "installation.backup_failed step=copy"
out=$(OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick); [[ -z "$(told)" ]]; check "  once for that failure" $? 0 "$(told)" ""
# A step stopped with its service (the computer switched off mid-copy) is no failure: the schedule runs it again.
d=$(installed)
out=$(OUTCOMES="offsite 2026-10-21T19:00:00Z stopped with the service\ndue $NOON ran\n" twes "$d" tick); [[ "$(told)" != *backup_failed* && "$(mailed)" != *Sauvegarde* ]]
check "a backup step stopped with the service: no alert" $? 0 "$(told) $(mailed)" ""
# A step the schedule runs again every half hour fails anew each time: told at the first, then once a shop day.
d=$(installed); seen=''
for k in 0 1 2 3; do out=$(AT=$((NOON + 1800 * k)) OUTCOMES="files 2026-10-21T1$k:00:00Z failed files exited 1\ndue $NOON ran\n" twes "$d" tick); seen+=$(told); done
check "a step failing every half hour: told once that day" 0 0 "$(grep -o 'step=files' <<<"$seen" | wc -l)" "1"
out=$(AT=$((NOON + 5400)) OUTCOMES="copy 2026-10-21T14:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick); check "  another step beside it: told too" $? 0 "$(told)" "installation.backup_failed step=copy"
out=$(AT=$((NOON + 86400)) OUTCOMES="files 2026-10-22T12:00:00Z failed files exited 1\ndue $NOON ran\n" twes "$d" tick); check "  and again the next day while it lasts" $? 0 "$(told)" "installation.backup_failed step=files"
# What is found, not tried again, has no second telling to wait for: two findings of one day are two mails.
out=$(OUTCOMES="archive-hole 2026-10-21T10:00:00Z failed from A to B\ndue $NOON ran\n" twes "$d" tick)
out=$(OUTCOMES="archive-hole 2026-10-21T11:00:00Z failed from C to D\ndue $NOON ran\n" twes "$d" tick); check "  a second hole found the same day: told" $? 0 "$(told)" "installation.backup_failed step=archive-hole"
# An evening without internet is not a backup that failed: the copy leaves once it is back, and is told late if it is not.
d=$(installed); seen=''; line="the off-site storage could not be reached (no internet?)"
for ((k = 0; k <= 24; k++)); do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age 60 ran\noffsite try-$((k / 2)) failed $line\nyearly try-1 failed $line\n" LATE="offsite 9000 43200\n" twes "$d" tick); seen+=$(told)$(mailed); done
[[ "$seen" != *step=* && "$seen" != *Sauvegarde* ]]; check "the off-site storage out of reach for six hours: no failed backup told" $? 0 "$seen" ""
for ((k = 25; k <= 56; k++)); do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age 60 ran\noffsite try-$((k / 2)) failed $line\n" LATE="offsite 50000 43200\n" twes "$d" tick); seen+=$(told)$(mailed); done
check "  past thirteen hours of the computer awake: told late" 0 0 "$seen" "installation.backup_stopped step=offsite"
check "  naming the internet among what keeps it" 0 0 "$seen" "internet"

# A mail that does not leave (no internet that minute, a password revoked) is kept and sent by the next tick.
d=$(installed)
out=$(MAIL_EXIT=1 OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick)
check "a mail that did not leave: said" $? 0 "$out" "the mail to dev@example.test did not leave, kept for the next tick: [twes-in"
check "  twes status counts it" 0 0 "$(MAIL_EXIT=1 twes "$d" status)" "held back: 1 mail(s)"
out=$(AT=$((NOON + 900)) OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick)
check "  the next tick sends it" $? 0 "$(subject)" "Sauvegarde en échec : copy"
check "  saying so" 0 0 "$out" "mailed to dev@example.test: [twes-in"
[[ "$(twes "$d" status)" != *"mail(s)"* ]]; check "  and none is held any more" $? 0 "$(twes "$d" status)" ""
check "  twes status says the demo is closed on this computer" 0 0 "$(twes "$d" status)" "demo:     off"
check "  and says when an operator opened it, and where to close it" 0 0 "$(DEMO_OPEN=true twes "$d" status)" "demo:     on, anyone reaching this computer may open a sandbox: /platform, Démo, to switch it off"
check "  and says when the application does not answer it" 0 0 "$(DEMO_SILENT=1 twes "$d" status)" "demo:     (the application does not answer)"
out=$(AT=$((NOON + 1800)) OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick); [[ -z "$(mailed)" ]]
check "  sent once" $? 0 "$(mailed)" ""
# A mail server that answers nothing holds each try a minute: one try a tick, or the pile makes the tick outlast the
# quarter hour, and the computer then reads as asleep, with no late backup told and no update applied.
d=$(installed); mkdir -p "$d/etc/state/pending-mails"
for k in $(seq 10 29); do echo "kept $k" > "$d/etc/state/pending-mails/$k-1-1.subject"; echo "body $k" > "$d/etc/state/pending-mails/$k-1-1.eml"; done
out=$(MAIL_EXIT=28 OUTCOMES="copy 2026-10-21T01:00:00Z failed copy exited 1\ndue $NOON ran\n" twes "$d" tick)
check "twenty kept mails and a server that does not answer: tried once in the tick" 0 0 "[$(grep -c -e smtp "$TMPDIR/curl.calls")]" "[1]"
check "  the tick's own mail kept with them, untried" 0 0 "$(MAIL_EXIT=28 twes "$d" status)" "held back: 21 mail(s)"
for k in 1 2; do out=$(MAIL_REFUSES='body 11' AT=$((NOON + 900 * k)) twes "$d" tick); done
check "  one the server refuses, and it alone: the others leave from the tick after" 0 0 "$(twes "$d" status)" "held back: 1 mail(s)"

d=$(installed)
out=$(OUTCOMES="due-age 6000 ran\n" twes "$d" tick); check "a schedule silent for over an hour and a half: told" $? 0 "$(told)" "installation.backup_stopped"
out=$(OUTCOMES="due-age 6000 ran\n" twes "$d" tick); [[ -z "$(told)" ]]; check "  once a day" $? 0 "$(told)" ""
d=$(installed); echo $((NOON - 600)) > "$d/etc/state/started-at"
out=$(OUTCOMES="due-age 6000 ran\n" twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]; check "  but not while the computer has just started" $? 0 "$(told)" ""
d=$(installed); echo $((NOON - 900)) > "$d/etc/state/last-tick"
out=$(OUTCOMES="due-age 6000 ran\n" twes "$d" tick); check "  told too when the ticks before it came every quarter hour" $? 0 "$(told)" "installation.backup_stopped"
d=$(installed)
out=$(OUTCOMES="due-age 1200 running copy\n" twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]; check "  never while a step runs within its time" $? 0 "$(told)" ""
# The schedule's age is read on the backup service's own clock: the host's and the container's may differ (Docker
# Desktop's virtual machine after a sleep), and a marker written on one clock is never compared with the other.
d=$(installed); mkdir -p "$TMPDIR/outcome"; echo "$(($(date +%s) - 6000)) ran" > "$TMPDIR/outcome/due"
out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick); check "  its age read on the service's clock, whatever the host's says" $? 0 "$(told)" "installation.backup_stopped"
d=$(installed); echo "$(($(date +%s) - 600)) ran" > "$TMPDIR/outcome/due"
out=$(AT=$((NOON - 86400)) OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]
check "  and a host clock a day behind reads a fresh schedule as fresh" $? 0 "$(told)" ""
# The month's restore check is read from the service's folder as every other step: one that failed is told.
d=$(installed); rm -f "$TMPDIR/outcome/due"; echo "2026-10-21T01:00:00Z failed restore-check exited 2" > "$TMPDIR/outcome/restore-check"
out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick); check "a monthly restore check that failed is told to the operators" $? 0 "$(told)" "installation.backup_failed step=restore-check"
# On a shop the month's restore check serves its copy a while (S1.13b): the next tick runs the application's data checks
# that hold on a copy against it, from the api, as the application's own role, and tells the backup service what they
# found, which writes it down as restore-check-data, read and told as every outcome.
rm -f "$TMPDIR/outcome/restore-check"; echo "1796850000 5499" > "$TMPDIR/outcome/restore-check.serving"; rm -f "$TMPDIR/copy-checked" "$TMPDIR/served"
served_major=$(sed -nE 's/^ *image: postgres:([0-9]+).*/\1/p' "$HERE/../compose.yaml")  # the server the copy is served by
d=$(installed); out=$(COPY_SAID=' [OK] Nothing found.\n' OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "a copy served: the data checks that hold on a copy run on it" $? 0 "$(cat "$TMPDIR/copy-checked" 2>&1)" "postgresql://twes_app:{postgres_app_password}@backup:5499/twes?serverVersion=$served_major&charset=utf8 api bin/console app:data:check --restored-copy"
check "  and what they found told the backup service" 0 0 "$(cat "$TMPDIR/served" 2>&1)" "exec -T backup twes-backup served clean"
rm -f "$TMPDIR/served"; d=$(installed); out=$(COPY_EXIT=1 COPY_SAID=' [ERROR] Found: 3.\n' OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "  what they found counted" $? 0 "$(cat "$TMPDIR/served" 2>&1)" "twes-backup served found 3"
rm -f "$TMPDIR/served"; d=$(installed); out=$(COPY_EXIT=1 COPY_SAID='The "--restored-copy" option does not exist.\n' OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "  a check that could not run said so, never read as a finding" $? 0 "$(cat "$TMPDIR/served" 2>&1)" "twes-backup served not-run"
check "  and why in tick's own words" 0 0 "$out" "the data check on the restored copy did not run (exit 1)"
rm -f "$TMPDIR/served" "$TMPDIR/copy-checked" "$TMPDIR/outcome/restore-check.serving"; d=$(installed); out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
[[ ! -e "$TMPDIR/copy-checked" && ! -e "$TMPDIR/served" ]]; check "  no copy served: no data check" $? 0 "$(cat "$TMPDIR/copy-checked" 2>&1)" ""
echo "2026-11-21T01:40:00Z failed the application's data check found 3 on the restored copy" > "$TMPDIR/outcome/restore-check-data"
d=$(installed); out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "what the data check found on the copy is told to the operators" $? 0 "$(told)" "installation.backup_failed step=restore-check-data"
# What a look at the archive, and a read-back of the off-site copy, found: read from the same folder, told the same way,
# with where to read what to do.
rm -f "$TMPDIR/outcome/restore-check-data"
hole="2026-11-21T01:40:00Z failed the archive misses the changes written between 2026-11-20 08:00 and 2026-11-20 19:10 UTC"
echo "$hole" > "$TMPDIR/outcome/archive-hole"; d=$(installed); out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "a hole in the archive is told to the operators" $? 0 "$(told)" "installation.backup_failed step=archive-hole"
check "  mailed with the moments it lost" 0 0 "$(mailed)" "between 2026-11-20 08:00 and 2026-11-20 19:10 UTC"
check "  and where to read what to do" 0 0 "$(mailed)" "Que faire : docs/RUNBOOK.md, « A hole in the archive »."
rm -f "$TMPDIR/outcome/archive-hole"
echo "2026-11-21T01:40:00Z failed the off-site copy is damaged" > "$TMPDIR/outcome/offsite-check"; d=$(installed); out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
check "a damaged off-site copy is told to the operators" $? 0 "$(told)" "installation.backup_failed step=offsite-check"
check "  and where to read what to do" 0 0 "$(mailed)" "Que faire : docs/RUNBOOK.md, « A read-back found damage »."
rm -f "$TMPDIR/outcome/offsite-check"
# The archive looked at every hour: what keeps it from looking is told by the drive's own mail and by « en retard », once
# a day, never by a mail an hour.
echo "2026-11-21T01:40:00Z failed the archive lists no segment" > "$TMPDIR/outcome/archive-check"; d=$(installed); out=$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" tick)
[[ "$(told)" != *backup_failed* ]]; check "an archive that could not be looked at sends no mail of its own" $? 0 "$(told)" ""
check "  twes status names it" 0 0 "$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" status)" "archive-check 2026-11-21T01:40:00Z failed the archive lists no segment"
rm -rf "$TMPDIR/outcome"
# A clock set back after it ran ahead leaves the schedule's last word dated after now, its age below zero: the schedule
# is silent from the moment a tick first reads it so, not never.
d=$(installed)
out=$(OUTCOMES="due-age -3000 ran\n" twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]
check "a schedule last heard on a clock since set back: not told at once" $? 0 "$(told)" ""
for k in 1 2 3 4 5 6 7; do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age -3000 ran\n" twes "$d" tick); done
check "  still silent an hour and a half later: told" $? 0 "$(told)" "installation.backup_stopped"
d=$(installed)
out=$(OUTCOMES="due-age -3000 ran\n" twes "$d" tick)
out=$(AT=$((NOON + 900)) OUTCOMES="due-age 60 ran\n" twes "$d" tick)
for k in 2 3 4 5 6 7; do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age -60 ran\n" twes "$d" tick); done; [[ "$(told)" != *backup_stopped* ]]
check "  once heard again, a later moment ahead is counted afresh" $? 0 "$(told)" ""
d=$(installed); echo $((NOON + 30 * 86400)) > "$d/etc/state/due-ahead"
out=$(OUTCOMES="due-age -3000 ran\n" twes "$d" tick)
for k in 1 2 3 4 5 6 7; do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age -3000 ran\n" twes "$d" tick); done
check "  first read so on a clock itself set back since: counted from now" 0 0 "$(told)" "installation.backup_stopped"
d=$(installed)
out=$(OUTCOMES_DOWN=1 twes "$d" tick); check "a backup service that does not answer: told" $? 0 "$(told)" "installation.backup_stopped"

# A computer that slept (or was off) stops ticking: the first tick after it wakes finds the schedule silent since it
# slept and Docker still coming back. Every check timed from a start is timed from the waking too.
d=$(installed); echo $((NOON - 10800)) > "$d/etc/state/last-tick"
out=$(OUTCOMES="due-age 11000 ran\n" twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]
check "a computer that slept three hours: no backup alert as it wakes" $? 0 "$(told)" ""
check "  its log says it slept" 0 0 "$(cat "$d/etc/state/twes.log")" "slept or was off for 180 min"
for k in 1 2 3 4 5 6; do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age $((11000 + 900 * k)) ran\n" twes "$d" tick); done
[[ "$(told)" != *backup_stopped* ]]; check "  nor once awake an hour and a half to the minute" $? 0 "$(told)" ""
out=$(AT=$((NOON + 6300)) OUTCOMES="due-age 17300 ran\n" twes "$d" tick)
check "  awake longer with the schedule still silent: told" $? 0 "$(told)" "installation.backup_stopped"
d=$(installed); echo $((NOON - 10800)) > "$d/etc/state/last-tick"
out=$(OUTCOMES_DOWN=1 twes "$d" tick); [[ "$(told)" != *backup_stopped* ]]; check "  a backup service not answering yet as it wakes: not told" $? 0 "$(told)" ""
d=$(installed); echo $((NOON - 10800)) > "$d/etc/state/last-tick"
out=$(ALL_BAD=1 twes "$d" tick); [[ "$(deployed)" != *--again* && "$(told)" != *installation.unhealthy* ]]
check "  unhealthy as it wakes: left to settle, as after a start" $? 0 "$(deployed)" ""

# A step past its period is late. The time it is late is counted while this computer is awake and the schedule runs that
# step or none, summed over the ticks, and once it passes the step's own limit and an hour (here 4 h + 1 h) the step had
# a whole try and did not succeed, stopped at each switching off or never started: told once a day.
late_ticks() { # the shop, the first tick, the last tick, then the schedule's line and the late lines
  local k; for ((k = $2; k <= $3; k++)); do out=$(AT=$((NOON + 900 * k)) OUTCOMES="$4" LATE="$5" twes "$1" tick); seen+=$(told); done
}
d=$(installed); seen=''
out=$(OUTCOMES="due-age 6000 ran\n" LATE="copy 90000 14400\n" twes "$d" tick)
check "a schedule silent and a step late: the schedule told first" $? 0 "$(told)" "installation.backup_stopped step=due"
late_ticks "$d" 1 20 "due-age 60 ran\n" "copy 90000 14400\n"
[[ "$seen" != *step=copy* ]]; check "  the step late for five hours awake, its limit and an hour: not told" $? 0 "$seen" ""
late_ticks "$d" 21 21 "due-age 60 ran\n" "copy 90000 14400\n"
check "  a quarter hour more: told, beside the schedule's own alert that day" $? 0 "$(told)" "installation.backup_stopped step=copy"
check "  the developer mailed, naming the step" 0 0 "$(subject)" "Sauvegarde en retard : copy"
check "  saying how long the computer was on, and what to do" 0 0 "$(mailed)" "5 h"
check "  and where to read more" 0 0 "$(mailed)" "RUNBOOK"
seen=''; late_ticks "$d" 22 30 "due-age 60 ran\n" "copy 90000 14400\n"
[[ "$seen" != *step=copy* ]]; check "  once a day" $? 0 "$seen" ""
out=$(AT=$((NOON + 86400)) OUTCOMES="due-age 60 ran\n" LATE="copy 176400 14400\n" twes "$d" tick)
check "  and again the next day while it lasts" $? 0 "$(told)" "installation.backup_stopped step=copy"
d=$(installed); seen=''
late_ticks "$d" 0 10 "due-age 60 ran\n" "copy 90000 14400\n"
late_ticks "$d" 22 32 "due-age 60 ran\n" "copy 90000 14400\n"
[[ "$seen" != *step=copy* ]]; check "  the time the computer slept is never counted" $? 0 "$seen" ""
late_ticks "$d" 33 33 "due-age 60 ran\n" "copy 90000 14400\n"
check "  only the time awake, summed over the startings" $? 0 "$(told)" "installation.backup_stopped step=copy"
d=$(installed); seen=''
late_ticks "$d" 0 22 "due-age 60 running full\n" "full 900000 14400\ncopy 90000 14400\n"
[[ "$seen" != *step=copy* ]]; check "  a step waiting behind another one is not counted" $? 0 "$seen" ""
check "  while the one running is" 0 0 "$seen" "installation.backup_stopped step=full"
d=$(installed); seen=''
late_ticks "$d" 0 15 "due-age 60 ran\n" "copy 90000 14400\n"
late_ticks "$d" 16 16 "due-age 60 ran\n" ""
late_ticks "$d" 17 32 "due-age 60 ran\n" "copy 90000 14400\n"
[[ "$seen" != *step=copy* ]]; check "  a step that succeeded is counted afresh when next late" $? 0 "$seen" ""
d=$(installed); seen=''
late_ticks "$d" 0 22 "due-age 60 ran\n" "offsite 90000 43200\n"
[[ "$seen" != *step=offsite* ]]; check "  the off-site copy under its own limit, twelve hours" $? 0 "$seen" ""
# A step that fails at each try leaves its last success old, so it is late too: the failure tells it, with its reason, and
# never the lateness beside it, whose words (stopped at each switching off, or never started) would be wrong for it.
d=$(installed); seen=''
for ((k = 0; k <= 24; k++)); do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age 60 ran\ncopy try-$((k / 2)) failed no space left\n" LATE="copy 90000 14400\n" twes "$d" tick); seen+=$(told); done
check "  a step failing at each try, six hours awake: its failure told" 0 0 "$seen" "installation.backup_failed step=copy"
[[ "$seen" != *backup_stopped* ]]; check "  and nothing said of its lateness" $? 0 "$seen" ""
seen=''
for ((k = 25; k <= 48; k++)); do out=$(AT=$((NOON + 900 * k)) OUTCOMES="due-age 60 ran\ncopy try-12 failed no space left\n" LATE="copy 90000 14400\n" twes "$d" tick); seen+=$(told); done
check "  but one that failed, then never ended again, is told late: that failure is old" 0 0 "$seen" "installation.backup_stopped step=copy"
d=$(installed)
out=$(LATE_EXIT=64 twes "$d" tick); status=$?; [[ "$(told)" != *backup_stopped* ]]
check "a backup service too old to say which steps are late: no alert" $? 0 "$(told)" ""
check "  the tick goes on" "$status" 0 "$out" ""
check "  and its log says so" 0 0 "$(cat "$d/etc/state/twes.log")" "does not say which backup steps are late"
check "twes status names a late step" 0 0 "$(LATE="copy 90000 14400\n" twes "$d" status)" "late:     copy, due for 25 h"

d=$(OFFSITE_UNTOLD=1 installed)
out=$(twes "$d" tick); check "no copy off the computer: the developer mailed" $? 0 "$(subject)" "Aucune copie des sauvegardes hors de cet ordinateur"
check "  saying the backups sit on this computer's own disk, and what to do" 0 0 "$(mailed)" "sur le disque de cet ordinateur"
check "  the shop's Google Drive, or a bucket's values" 0 0 "$(mailed)" "Lancez twes offsite drive"
out=$(AT=$((NOON + 900)) twes "$d" tick); [[ -z "$(mailed)" ]]; check "  once a day, not every quarter hour" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 86400)) twes "$d" tick); check "  and again the next day while it lasts" $? 0 "$(subject)" "Aucune copie des sauvegardes"
mkdir -p "$TMPDIR/usb"; echo "BACKUP_DIRECTORY=$TMPDIR/usb" >> "$d/etc/install.env"
out=$(AT=$((NOON + 2 * 86400)) twes "$d" tick); check "  on a USB drive: named, a lost computer still loses it" $? 0 "$(mailed)" "sur $TMPDIR/usb"
echo BACKUP_OFFSITE=on >> "$d/etc/install.env"
out=$(AT=$((NOON + 3 * 86400)) twes "$d" tick); [[ "$(mailed)" != *"Aucune copie"* ]]; check "  off site on: never" $? 0 "$(mailed)" ""
d=$(installed)
check "status says where the backups are and that none leaves the computer" 0 0 "$(twes "$d" status)" "backups to: AT RISK: this computer's own disk (Docker volume backup-local): a dead disk loses every invoice with its backups; name a folder of a second disk or a USB drive as BACKUP_DIRECTORY in $d/etc/install.env, then twes start
off site: AT RISK: off: a lost computer loses every backup; twes offsite drive, or twes offsite on once a bucket's values are given"
check "  in red on a terminal, both" 0 0 "[$(CLICOLOR_FORCE=1 twes "$d" status | grep -cF $'\033[31m')]" "[2]"
[[ "$(twes "$d" status)" != *$'\033'* ]]; check "  no colour in a file" $? 0 "" ""
mkdir -p "$TMPDIR/partition" "$TMPDIR/usb"; echo "BACKUP_DIRECTORY=$TMPDIR/partition" >> "$d/etc/install.env"
check "  a folder on another partition of the same disk: no safer" 0 0 "$(twes "$d" status)" "backups to: AT RISK: $TMPDIR/partition, on this computer's own disk"
check "  nor on the same filesystem, where the computer cannot name its disks" 0 0 "$(NO_DISKS=1 twes "$d" status)" "backups to: AT RISK: $TMPDIR/partition"
echo "BACKUP_DIRECTORY=$TMPDIR/usb" >> "$d/etc/install.env"; echo BACKUP_OFFSITE=on >> "$d/etc/install.env"
out=$(twes "$d" status); [[ "$out" != *"AT RISK"* ]]; check "  another disk and a copy elsewhere: nothing at risk" $? 0 "$out" "backups to: $TMPDIR/usb"

# twes yearly: ten years are kept off site by the backup service itself, and on a drive a person takes away.
check "yearly: neither made, status says both" 0 0 "$out" "yearly:   off site 2026's not made yet, or not read back (the yearly line below); on a drive, none for 2026: twes yearly <a folder of a USB drive>"
check "  the off-site one made" 0 0 "$(OUTCOMES="yearly 2026-10-21T03:30:00Z ok\n" twes "$d" status)" "yearly:   off site 2026's made"
mkdir -p "$TMPDIR/outcome"; echo "2026-10-21T03:30:00Z ok" | tee "$TMPDIR/outcome/yearly" > "$TMPDIR/outcome/offsite"
printf '#!/usr/bin/env bash\n[[ "$1" == elsewhere && "$2" == "${ELSEWHERE:-}" ]]\n' > "$TMPDIR/bin/twes-backup"; chmod +x "$TMPDIR/bin/twes-backup"
check "  made where the copies go" 0 0 "$(OUTCOME_DIR=$TMPDIR/outcome twes "$d" status)" "yearly:   off site 2026's made"
out=$(ELSEWHERE=yearly OUTCOME_DIR=$TMPDIR/outcome twes "$d" status); check "  made where they went before: not made here" $? 0 "$out" "yearly:   off site 2026's not made yet"
check "    its line saying so" 0 0 "$out" "yearly 2026-10-21T03:30:00Z made where the copies went before"
check "    and no other's" 0 0 "$out" "offsite 2026-10-21T03:30:00Z ok"
rm "$TMPDIR/bin/twes-backup"; rm -r "$TMPDIR/outcome"
check "  last year's is not this year's" 0 0 "$(OUTCOMES="yearly 2025-12-31T03:30:00Z ok\n" twes "$d" status)" "yearly:   off site 2026's not made yet"
o=$TMPDIR/usb/kept; mkdir -p "$o"
out=$(YEARLY_EXIT=1 twes "$d" yearly "$o"); check "  a drive it could not be written to or read back from: refused" $? 1 "$out" "do not rely on what is there"
check "    not written down" 0 0 "$(twes "$d" status)" "on a drive, none for 2026"
# Hours on a USB stick, begun on the year's last evening and over the next day: what it holds is the year it began in. The
# clock moves with the copy here, which the shop's own, standing still in these tests, cannot.
out=$(cd "$TMPDIR" && bash -uc 'source "$1/scripts/onprem/lib/yearly.sh"; state=$2; clock=$(date -ud "2026-12-31 20:00" +%s)
  say() { echo "$*"; }; refuse() { echo "refused $*"; exit 1; }; on_hold() { false; }; own_disk() { false; }; now() { echo "$clock"; }
  shop_day() { date -ud "@$1" +%F; }; compose() { echo "$*"; clock=$((clock + 8 * 3600)); }; note() { echo "noted $1 $(shop_day "${2%% *}")"; }
  yearly_write "$2"' - "$d/twes-in" "$o" 2>&1); check "    one over after midnight on the last day of the year: noted for the year it holds" $? 0 "$out" "noted yearly-copied 2026-12-31"
check "      which it was asked for" 0 0 "$out" "YEARLY_YEAR=2026"
out=$(twes "$d" yearly "$TMPDIR/usb/../usb/kept"); check "  written" $? 0 "$out" "the archive of 2026 is in $o/twes-yearly, read back whole"
check "    by the backup service, in that folder alone" 0 0 "$(cat "$TMPDIR/yearly.ran")" "run --rm --no-deps -T -v $o:/yearly -e YEARLY_REPOSITORY=/yearly/twes-yearly -e YEARLY_YEAR=2026 backup twes-backup yearly-copy"
[[ "$out" != *"own disk"* ]]; check "    a drive apart: no warning" $? 0 "$out" ""
check "    status says when and where" 0 0 "$(twes "$d" status)" "on a drive, 2026's written on 2026-10-21, in $o"
check "    no longer once the year is over" 0 0 "$(AT=$((NOON + 90 * 86400)) twes "$d" status)" "on a drive, none for 2027"
mkdir -p "$TMPDIR/partition/kept"; out=$(twes "$d" yearly "$TMPDIR/partition/kept"); check "  on this computer's own disk: written, saying it does not count" $? 0 "$out" "that copy is on this computer's own disk"
out=$(SYNC_FAILS="-f $o" twes "$d" yearly "$o" 2>&1); check "  the files of that drive waited for, not its folder's list alone: refused when they do not reach it" $? 1 "$out" "could not be written whole to $o"
out=$(twes "$d" yearly "$TMPDIR/usb/none"); check "  a folder that is not there refused" $? 1 "$out" "is not a folder this account can write"
touch "$d/etc/state/hold"; out=$(twes "$d" yearly "$o"); check "  held: refused" $? 1 "$out" "nothing written until twes hold off"
d=$(installed); twes "$d" tick > /dev/null; [[ "$(all_mailed)" != *"twes yearly"* ]]; check "a new shop is not asked for its year at once" $? 0 "$(all_mailed)" ""
AT=$((NOON + 29 * 86400)) twes "$d" tick > /dev/null; [[ "$(all_mailed)" != *"twes yearly"* ]]; check "  nor within the month" $? 0 "$(all_mailed)" ""
AT=$((NOON + 30 * 86400)) twes "$d" tick > /dev/null; check "  a month later it is" 0 0 "$(all_mailed)" "twes yearly"
AT=$((NOON + 31 * 86400)) twes "$d" tick > /dev/null; [[ "$(all_mailed)" != *"twes yearly"* ]]; check "  once a month" $? 0 "$(all_mailed)" ""
echo "$((NOON + 31 * 86400)) $o" > "$d/etc/state/yearly-copied"
AT=$((NOON + 61 * 86400)) twes "$d" tick > /dev/null; [[ "$(all_mailed)" != *"twes yearly"* ]]; check "  never while the year has its own" $? 0 "$(all_mailed)" ""

d=$(installed)
out=$(twes "$d" tick); check "notify: the owners told a release is out" $? 0 "$(told)" "installation.update_available version=$NEW previous=$OLD"
[[ "$(at_tag "$d")" == "$OLD" ]]; check "  and nothing applied" $? 0 "" ""
out=$(twes "$d" tick); [[ -z "$(told)" ]]; check "  once per release" $? 0 "$(told)" ""

d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); check "auto inside the window: applied" $? 0 "$out" "updated to $NEW"
d=$(installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "auto outside the window: waits" $? 0 "$(deployed)" ""
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null; echo $((NOON - 300)) > "$d/etc/state/started-at"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "auto never at start" $? 0 "$(deployed)" ""
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null; echo $((NOON - 10800)) > "$d/etc/state/last-tick"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "auto never as the computer wakes" $? 0 "$(deployed)" ""
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" tick)
out=$(AT=$((NOON + 600)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "auto tries once a day" $? 0 "$(deployed)" ""
echo $((NOON + 86400 - 900)) > "$d/etc/state/last-tick" # on all day, ticking
out=$(AT=$((NOON + 86400)) BACKUP_LABEL=$LABEL twes "$d" tick); check "  and never again a release that failed here" $? 0 "$out" "applied only by hand"
# The day's one try is a try that could be made: a line down as the window opens leaves the window's next tick its own.
d=$(installed); twes "$d" policy auto 13:00-14:00 >/dev/null
from=$(git -C "$d/twes-in" remote get-url origin); git -C "$d/twes-in" remote set-url origin "$TMPDIR/no-such-origin"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); check "auto with the line down as the window opens: tried again at its next tick" $? 0 "$out" "tried again at the next tick of the window"
git -C "$d/twes-in" remote set-url origin "$from"
out=$(AT=$((NOON + 900)) BACKUP_LABEL=$LABEL twes "$d" tick); check "  applied then" $? 0 "$out" "updated to $NEW"
# Releases that can no longer be read while the internet works (a lock git left at a power cut, a repository moved) leave
# the shop on its release for good, a security one included: mailed after a week of it, with git's own answer.
for policy in notify "auto 03:00-04:00"; do
  # shellcheck disable=SC2086 # two words: the policy and its window
  d=$(installed); twes "$d" policy $policy >/dev/null
  out=$(AT=$((NOON - 86400)) twes "$d" tick); check "$policy: status says when the releases were last read" 0 0 "$(twes "$d" status)" "releases: last read 2026-10-20 "
  git -C "$d/twes-in" tag -d "$NEW" > /dev/null; : > "$d/twes-in/.git/refs/tags/$NEW.lock"; seen=''
  for k in 0 1 6; do out=$(AT=$((NOON + 86400 * k)) twes "$d" tick); out=$(AT=$((NOON + 86400 * k + 1800)) twes "$d" tick); seen+=$(all_mailed); done
  [[ "$seen" != *"versions publiées"* ]]; check "  unread for six days: not mailed yet" $? 0 "$seen" ""
  echo $((NOON + 8 * 86400 - 900)) > "$d/etc/state/last-tick"
  out=$(AT=$((NOON + 8 * 86400)) twes "$d" tick); check "  eight days: mailed, with git's own answer" $? 0 "$(all_mailed)" "refs/tags/$NEW.lock"
  check "    and since when" 0 0 "$(all_mailed)" "lues pour la dernière fois le 2026-10-20 à"
  check "    status says so too" 0 0 "$(AT=$((NOON + 8 * 86400)) twes "$d" status)" "releases: AT RISK: last read 2026-10-20 "
  out=$(AT=$((NOON + 8 * 86400 + 900)) twes "$d" tick); [[ "$(all_mailed)" != *"versions publiées"* ]]; check "  once a week" $? 0 "$(all_mailed)" ""
  rm "$d/twes-in/.git/refs/tags/$NEW.lock"
  out=$(AT=$((NOON + 8 * 86400 + 1800)) twes "$d" tick); [[ ! -e "$d/etc/state/releases-unread" ]]; check "  read again: counted afresh" $? 0 "$(ls "$d/etc/state")" ""
done
d=$(installed); from=$(git -C "$d/twes-in" remote get-url origin); git -C "$d/twes-in" remote set-url origin "$TMPDIR/no-such-origin"
echo $((NOON + 30 * 86400)) > "$d/etc/state/releases-unread"
for k in 0 8; do out=$(AT=$((NOON + 86400 * k)) twes "$d" tick); [[ "$(all_mailed)" != *"versions publiées"* ]]; check "a computer waking after $k days, its line not back yet: not mailed" $? 0 "$(all_mailed)" ""; done
for k in 1 2; do out=$(AT=$((NOON + 86400 * 8 + 900 * k)) twes "$d" tick); done
check "  awake a half hour, still unread: mailed, a mark dated ahead counted from the tick that read it" 0 0 "$(cat "$d/etc/state/twes.log")" "mailed to dev@example.test: [twes-in $(hostname)] Les versions publiées ne peuvent plus être lues"
check "  never read here: said" 0 0 "$(AT=$((NOON + 86400 * 8)) twes "$d" status)" "releases: AT RISK: never read here"

# A computer switched off before each window never takes a release, and nothing said so: after three windows missed the
# owners are told in the application and the developer mailed, once for that release.
missing() { AT=$((NOON + 86400 * $2 - 14400)) twes "$1" tick; } # the shop $1 read at nine, on day $2, outside its window
d=$(installed); twes "$d" policy auto 21:00-22:00 >/dev/null; seen=''
for k in 1 2 3; do echo $((NOON + 86400 * k - 14400 - 900)) > "$d/etc/state/last-tick"; out=$(missing "$d" "$k"); seen+=$(told)$(mailed); done
[[ "$seen" != *update_available* && "$seen" != *fenêtre* ]]; check "auto, two windows passed with the computer off: nothing said yet" $? 0 "$seen" ""
echo $((NOON + 86400 * 4 - 14400 - 900)) > "$d/etc/state/last-tick"; out=$(missing "$d" 4)
check "  the third: the owners told" $? 0 "$(told)" "installation.update_available version=$NEW previous=$OLD"
check "  the developer mailed" 0 0 "$(subject)" "$NEW attend"
check "  which window it is, and how to choose another" 0 0 "$(mailed)" "twes policy auto"
echo $((NOON + 86400 * 5 - 14400 - 900)) > "$d/etc/state/last-tick"; out=$(missing "$d" 5); [[ "$(told)$(mailed)" != *update_available* && "$(mailed)" != *attend* ]]; check "  once for that release" $? 0 "$(told) $(mailed)" ""
d=$(installed); twes "$d" policy auto 21:00-22:00 >/dev/null; git -C "$d/twes-in" checkout -q --detach "$NEW"
echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" > "$d/etc/releases/history"; seen=''
for k in 1 2 3 4 5; do echo $((NOON + 86400 * k - 14400 - 900)) > "$d/etc/state/last-tick"; out=$(missing "$d" "$k"); seen+=$(told)$(mailed); done
[[ "$seen" != *update_available* && "$seen" != *attend* ]]; check "  the newest already running: no window missed" $? 0 "$seen" ""
d=$(installed); twes "$d" policy auto 21:00-22:00 >/dev/null; echo "$NEW" > "$d/etc/state/failed-releases"; seen=''
for k in 1 2 3 4 5; do echo $((NOON + 86400 * k - 14400 - 900)) > "$d/etc/state/last-tick"; out=$(missing "$d" "$k"); seen+=$(told)$(mailed); done
[[ "$seen" != *update_available* && "$seen" != *attend* ]]; check "  one that failed here, already told: nor then" $? 0 "$seen" ""
# A release taken back upstream, its tag deleted or made again on another commit: git refuses to move a tag it holds, and
# every later fetch failed with it, read as « no network ».
d=$(installed); git -C "$d/twes-in" -c user.name=t -c user.email=t@example.test tag -f "$NEW" "$OLD" >/dev/null 2>&1
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a tag made again upstream since it was fetched: taken as it is there now" $? 0 "$out" "updated to $NEW"
d=$(installed); git -C "$d/twes-in" -c tag.gpgsign=false tag v2099.01.01.1 "$NEW^{commit}"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "a tag no longer upstream: gone here too" $? 0 "$out" "updated to $NEW"
d=$(installed); out=$(BACKUP_LABEL=$LABEL twes "$d" update); from=$(git -C "$d/twes-in" remote get-url origin); git clone -q --bare "$from" "$d/withdrawn"
git -C "$d/withdrawn" tag -d "$NEW" >/dev/null; git -C "$d/twes-in" remote set-url origin "$d/withdrawn"
out=$(BACKUP_LABEL=$LABEL twes "$d" update); check "the release running withdrawn upstream: nothing newer, nothing refused" $? 0 "$out" "up to date: $NEW"
git -C "$d/twes-in" rev-parse -q --verify "refs/tags/$NEW" >/dev/null; check "  its tag kept, as going back to it names it" $? 0 "" ""
[[ -z "$(told)$(mailed)" ]]; check "  and nobody told" $? 0 "$(told) $(mailed)" ""

# A release its tag marks as mending a security defect (tag-release.sh --security) does not wait for the window: under
# auto it is applied at the next tick, the developer mailed and the owners told, whom the application mails.
d=$(SECURITY_NEW="a session kept after its password changed" installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); check "a security release, outside the window: applied at the next tick" $? 0 "$out" "updated to $NEW"
check "  saying why it did not wait" 0 0 "$out" "a session kept after its password changed"
check "  the developer mailed" 0 0 "$(subject)" "Mise à jour de sécurité vers $NEW faite"
check "  why, in the mail" 0 0 "$(mailed)" "a session kept after its password changed"
check "  the owners told, whom the application mails" 0 0 "$(told)" "installation.security_updated version=$NEW previous=$OLD"
out=$(AT=$((NOON + 900)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* && -z "$(told)" ]]
check "  once: the next tick finds it running" $? 0 "$(deployed)$(told)" ""
d=$(SECURITY_NEW="a session kept" installed); twes "$d" policy auto 15:00-16:00 >/dev/null; echo $((NOON - 300)) > "$d/etc/state/started-at"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "  never at start, as the window's" $? 0 "$(deployed)" ""
d=$(SECURITY_NEW="a session kept" SIGN_NEW=other installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]
check "  a mark on a tag the pinned key does not sign: nothing applied, the tag refused" $? 0 "$(told)" "installation.update_refused version=$NEW"
[[ "$(cat "$d/etc/state/twes.log")" != *"security defect"* ]]; check "  its mark never believed, not even in words" $? 0 "$(cat "$d/etc/state/twes.log")" ""
d=$(SECURITY_NEW="a session kept" installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BAD=$NEW BACKUP_LABEL=$LABEL twes "$d" tick); check "  unhealthy: taken back as any update, the tick stopping on it" $? 1 "$(at_tag "$d")" "$OLD"
[[ "$(told)" != *security_updated* ]]; check "  and nobody told it was applied" $? 0 "$(told)" ""
out=$(AT=$((NOON + 900)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "  then never retried by itself" $? 0 "$(deployed)" ""
d=$(SECURITY_NEW="a session kept" installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "  its backup failing: nothing changed" $? 0 "$(deployed)" ""
out=$(AT=$((NOON + 900)) BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "  tried once a day, as the window's" $? 0 "$(deployed)" ""
echo $((NOON + 86400 - 900)) > "$d/etc/state/last-tick" # on all day, ticking
out=$(AT=$((NOON + 86400)) BACKUP_LABEL=$LABEL twes "$d" tick); check "  and the next day again" $? 0 "$out" "updated to $NEW"
# Left behind by an ordinary release before this computer took it, its mark holds for the one that brings its fix.
late=v2026.10.22.1
d=$(SECURITY_NEW="a session kept" NEXT=$late installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); check "a security release left behind by an ordinary one: that one applied at the next tick" $? 0 "$out" "updated to $late"
check "  the developer mailed why" 0 0 "$(mailed)" "a session kept"
check "  the owners told" 0 0 "$(told)" "installation.security_updated version=$late previous=$OLD"
d=$(SECURITY_NEW="a session kept" NEXT=$late installed); twes "$d" policy auto 15:00-16:00 >/dev/null
git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" >> "$d/etc/releases/history"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "  already taken here: the ordinary one waits for its window" $? 0 "$(deployed)" ""
d=$(SECURITY_NEW="a session kept" installed); twes "$d" policy auto 15:00-16:00 >/dev/null
git -C "$d/twes-in" checkout -q --detach "$NEW"; git -C "$d/twes-in" commit -q --allow-empty -m past; echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" >> "$d/etc/releases/history"
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(cat "$d/etc/state/twes.log")" != *"a session kept"* ]]; check "  nor for a commit past every release" $? 0 "$(cat "$d/etc/state/twes.log")" ""
d=$(SECURITY_NEW="a session kept" SIGN_NEW=other NEXT=$late installed); twes "$d" policy auto 15:00-16:00 >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* && "$(cat "$d/etc/state/twes.log")" != *"a session kept"* ]]
check "  its mark on a tag the pinned key does not sign: never believed" $? 0 "$(deployed)$(cat "$d/etc/state/twes.log")" ""
d=$(SECURITY_NEW="a session kept" NEXT=$late installed)
out=$(twes "$d" tick); check "  notify: the developer mailed that its fix waits" $? 0 "$(subject)" "Mise à jour de sécurité disponible : $late"
check "  why, in the mail" 0 0 "$(mailed)" "a session kept"
out=$(AT=$((NOON + 900)) twes "$d" tick); [[ -z "$(mailed)" ]]; check "  once" $? 0 "$(mailed)" ""
# Under notify the updates are run by hand: a security release is told at once, to the owners and by mail to the
# developer, and applied by whoever runs them; under off, nothing.
d=$(SECURITY_NEW="a session kept" installed)
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* ]]; check "notify: a security release is not applied by itself" $? 0 "$(deployed)" ""
check "  the owners told it is out" 0 0 "$(told)" "installation.update_available version=$NEW previous=$OLD"
check "  the developer mailed that it waits" 0 0 "$(subject)" "Mise à jour de sécurité disponible : $NEW"
check "  why, in the mail" 0 0 "$(mailed)" "a session kept"
out=$(AT=$((NOON + 900)) twes "$d" tick); [[ -z "$(mailed)" ]]; check "  once per release" $? 0 "$(mailed)" ""
d=$(installed); out=$(twes "$d" tick); [[ -z "$(mailed)" ]]; check "  a release with no mark: no mail" $? 0 "$(mailed)" ""
d=$(SECURITY_NEW="a session kept" installed); twes "$d" policy off >/dev/null
out=$(BACKUP_LABEL=$LABEL twes "$d" tick); [[ "$(deployed)" != *"--release"* && -z "$(told)" ]]; check "off: nothing" $? 0 "$(deployed)$(told)" ""

# Signs of an attack once the shop is reachable from outside, read at each tick over the hour before: sign-ins refused
# and accounts locked (the application's journal), refusals (429) and server errors (5xx) at the web tier. Past its
# threshold, a value of the shop's, the developer is mailed, once an hour at most for each.
weblog() { # count, status: that many access lines of the web tier's format
  local i; for ((i = 0; i < $1; i++)); do printf '172.18.0.4 - - [21/Oct/2026:12:00:00 +0000] "POST /api/auth/login HTTP/1.1" %s 31 "-" "curl/8" "8.8.4.4" upstream="172.18.0.5:80" %s 0.001\\n' "$2" "$2"; done
}
d=$(installed)
out=$(SIGN_INS="failed=21 locked=0" twes "$d" tick); check "sign-ins refused past the threshold: the developer mailed" $? 0 "$(subject)" "Connexions refusées en nombre : 21 en une heure"
check "  read over the hour before" 0 0 "$(cat "$TMPDIR/sign-ins.asked")" "--since=$((NOON - 3600))"
check "  saying what to look at" 0 0 "$(mailed)" "twes status"
out=$(AT=$((NOON + 900)) SIGN_INS="failed=40 locked=0" twes "$d" tick); [[ -z "$(mailed)" ]]; check "  once an hour at most" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 3600)) SIGN_INS="failed=40 locked=0" twes "$d" tick); check "  again an hour later while it lasts" $? 0 "$(subject)" "Connexions refusées en nombre : 40 en une heure"
d=$(installed); out=$(SIGN_INS="failed=20 locked=0" twes "$d" tick); [[ -z "$(mailed)" ]]; check "  at the threshold itself: nothing" $? 0 "$(mailed)" ""
d=$(installed); echo ALERT_SIGN_IN_FAILURES=5 >> "$d/etc/install.env"
out=$(SIGN_INS="failed=6 locked=0" twes "$d" tick); check "  the threshold is the shop's value" $? 0 "$(subject)" "Connexions refusées en nombre : 6 en une heure"
d=$(installed); out=$(SIGN_INS="failed=10 locked=3" twes "$d" tick); check "accounts locked past the threshold: mailed" $? 0 "$(subject)" "Comptes verrouillés : 3 en une heure"
d=$(installed); out=$(SIGN_INS="failed=10 locked=2" twes "$d" tick); [[ -z "$(mailed)" ]]; check "  two in an hour: nothing" $? 0 "$(mailed)" ""
d=$(installed); out=$(WEB_LOG="$(weblog 101 429)$(weblog 3 200)" twes "$d" tick); check "refusals (429) past the threshold: mailed" $? 0 "$(subject)" "Requêtes refusées (429) : 101 en une heure"
check "  the web tier's hour read" 0 0 "$(deployed)" "logs --no-log-prefix --since 60m web"
d=$(installed); out=$(WEB_LOG="$(weblog 11 502)" twes "$d" tick); check "server errors (5xx) past the threshold: mailed" $? 0 "$(subject)" "Erreurs du serveur (5xx) : 11 en une heure"
d=$(installed); out=$(WEB_LOG="$(weblog 10 503)$(weblog 200 404)" twes "$d" tick); [[ -z "$(mailed)" ]]; check "  ten, and any number of 404s: nothing" $? 0 "$(mailed)" ""
d=$(installed); out=$(SIGN_INS_EXIT=1 twes "$d" tick); check "the journal unread: said, nothing mailed, the tick goes on" $? 0 "$(cat "$d/etc/state/twes.log")" "sign-ins not read"

d=$(installed); echo $((NOON + 30 * 86400)) > "$d/etc/state/sign-lockouts"
out=$(SIGN_INS="failed=0 locked=9" twes "$d" tick); check "a sign last told on a clock since set back: told" $? 0 "$(subject)" "Comptes verrouillés : 9 en une heure"

# twes doctor --network: what the developer reads at the shop before choosing how it is reached from outside. It runs
# before anything is installed, changes nothing, and a probe that answers nothing says so on its own line.
b=$(bare); out=$(PLATFORM=wsl twes "$b" doctor --network); check "doctor --network runs before any install" $? 0 "$out" "platform:  wsl"
for line in "engine:    Ubuntu 24.04.1 LTS" "gateway:   192.168.1.1" "lease:     DHCP, 24 h left: a reservation at the router keeps this address" \
  "public:    41.226.10.20" "route:     192.168.1.1 197.0.0.1 197.0.0.9: one router between this computer and the internet" \
  "ipv6:      no public IPv6 address" "upnp:      off" "  * UDP: true" "  * Nearest DERP: Frankfurt" "sleep:     never on mains" \
  "ups:       none: a power cut stops the database mid-write"; do
  check "  says $line" 0 0 "$out" "$line"
done
[[ ! -e "$b/etc" ]]; check "  and writes nothing" $? 0 "$(ls -A "$b")" ""
b=$(bare)
for probe in "GATEWAY|gateway:   (not read" "LEASE|lease:     (not read" "PUBLIC|public:    (not read" "HOPS|route:     (not read" \
  "IPV6|ipv6:      (not read" "UPNP|upnp:      (not read" "TAILSCALE|tailscale: (not read" "SLEEP|sleep:     (not read" "UPS|ups:       (not read"; do
  out=$(export "${probe%%|*}=silent"; PLATFORM=wsl twes "$b" doctor --network); check "  a ${probe%%|*} probe answering nothing says so" $? 0 "$out" "${probe#*|}"
done
out=$(DOCKER_LATE=never PLATFORM=wsl twes "$b" doctor --network); check "  an engine not answering says so" $? 0 "$out" "engine:    (not read: Docker does not answer)"
out=$(HOPS="192.168.1.1 100.72.0.1 41.0.0.1" PLATFORM=wsl twes "$b" doctor --network)
check "  a provider's shared address on the way out is CGNAT" 0 0 "$out" "behind the provider's NAT (CGNAT): no port opened at the router reaches this computer"
out=$(HOPS="192.168.1.1 192.168.0.1 41.0.0.1" PLATFORM=wsl twes "$b" doctor --network)
check "  a second private router on the way out is said" 0 0 "$out" "behind a second router: a port opened at the first does not reach this computer"
out=$(LEASE="Manual 4294967295" IPV6="2a01:e0a::1" UPNP="on 2" SLEEP=1200 UPS="battery 2" PLATFORM=wsl twes "$b" doctor --network)
for line in "lease:     fixed on this computer" "ipv6:      2a01:e0a::1: reachable from outside unless the router filters it, and the shop does not answer there" \
  "upnp:      on, 2 mapping(s): a program here may open a port by itself" "sleep:     after 20 min on mains: nobody reaches the shop while it sleeps" \
  "ups:       a battery (status 2)"; do
  check "  says $line" 0 0 "$out" "$line"
done
# A computer's IPv6 address is on the internet: the shop answering there is what the doctor fails for.
out=$(IPV6="2a01:e0a::1" ANSWERS6=https PLATFORM=wsl twes "$b" doctor --network); check "  the shop answering on a public IPv6 address fails it" $? 1 "$out" "ipv6:      2a01:e0a::1: port 443 ANSWERS THERE"
check "    and what follows is still read" 0 0 "$out" "ups:       none"
out=$(IPV6="2a01:e0a::1" ANSWERS6=http PLATFORM=wsl twes "$b" doctor --network); check "    on plain HTTP too" $? 1 "$out" "port 80 ANSWERS THERE"
out=$(IPV6="2a01:e0a::1" LISTENS6="80 and 443" PLATFORM=wsl twes "$b" doctor --network); check "    or listening there on Windows' side alone" $? 1 "$out" "port 80 and 443 ANSWERS THERE"
out=$(IPV6="2a01:e0a::1" LISTENS6=silent PLATFORM=wsl twes "$b" doctor --network); check "    Windows not saying what listens: said" $? 0 "$out" "whether the shop answers there not read: Windows answered nothing"
out=$(IPV6="fd12:3456::1 fe80::1" ANSWERS6=https PLATFORM=wsl twes "$b" doctor --network); check "    an address of the shop's own network only is not one" $? 0 "$out" "ipv6:      no public IPv6 address"
out=$(IPV6="2a01:e0a::1" ANSWERS6=https twes "$b" doctor --network); check "    on Linux the same" $? 1 "$out" "ipv6:      2a01:e0a::1: port 443 ANSWERS THERE"
out=$(twes "$b" doctor --network); check "    and none there says none" $? 0 "$out" "ipv6:      no public IPv6 address"
out=$(IPV6=silent twes "$b" doctor --network); check "    ip not answering says so" $? 0 "$out" "ipv6:      (not read: ip did not say)"
out=$(TWES_TAILSCALE=$TMPDIR/nowhere PLATFORM=wsl twes "$b" doctor --network); check "  tailscale absent is said" 0 0 "$out" "tailscale: not installed"
out=$(twes "$b" doctor --network); check "  off Windows, Windows' probes say why" 0 0 "$out" "sleep:     (not read: not under Windows)"
check "  and the gateway is read from Linux's route" 0 0 "$out" "gateway:   192.168.1.1"
out=$(NO_ROUTE=1 twes "$b" doctor --network); check "  off Windows with no route, the gateway says so" $? 0 "$out" "gateway:   (not read: no route)"
check "  and every probe after it still runs" 0 0 "$out" "ups:       (not read: not under Windows)"
out=$(twes "$b" doctor); check "  doctor alone asks for --network" $? 2 "$out" "Usage"

# Where the shop is reached from outside (TAILNET_HOST, PUBLIC_HOST and its ports, each empty while off), said by status.
d=$(installed); out=$(twes "$d" status)
check "status says the shop is reached on its own network only" 0 0 "$out" "address:  https://localhost, https://192.168.1.20"
check "  no tailnet" 0 0 "$out" "tailnet:  off: reached from the shop's network only"
check "  and the public path off" 0 0 "$out" "public:   off"
printf 'TAILNET_HOST=shop-pc.tail0000.ts.net\nPUBLIC_HOST=shop.example.org\nPUBLIC_HTTPS_PORT=8443\nPUBLIC_HTTP_PORT=\n' >> "$d/etc/install.env"
out=$(twes "$d" status)
check "  a tailnet name given while no site of the edge answers it: said, with what to do" 0 0 "$out" "tailnet:  https://shop-pc.tail0000.ts.net is given and mailed links carry it, but this release's edge does not answer it: empty TAILNET_HOST in $d/etc/install.env"
check "  the public name the same" 0 0 "$out" "public:   https://shop.example.org:8443 is given, but only port 443 gets a certificate: empty PUBLIC_HTTPS_PORT in $d/etc/install.env"
sed -i '/^PUBLIC_HTTPS_PORT=/d' "$d/etc/install.env"
check "    and on port 443 as well" 0 0 "$(twes "$d" status)" "public:   https://shop.example.org is given, but this release's edge does not answer it: empty PUBLIC_HOST in $d/etc/install.env"
printf 'https://{$TAILNET_HOST}, https://{$PUBLIC_HOST} {\n}\n' > "$d/twes-in/infra/onprem/Caddyfile"
echo "shop-pc.tail0000.ts.net|http://127.0.0.1:8446" > "$TMPDIR/serve"; out=$(twes "$d" status); rm "$TMPDIR/serve"
check "  the tailnet name once given and answered, which mailed links carry" 0 0 "$out" "tailnet:  https://shop-pc.tail0000.ts.net, which mailed links carry"
check "  the public name once given and answered" 0 0 "$out" "public:   https://shop.example.org: its edge answers with a certificate, and its name leads to the shop"
check "  without a certificate: said, with what to do" 0 0 "$(NO_CERTIFICATE=1 twes "$d" status)" "public:   https://shop.example.org has no certificate, or its edge does not answer: twes public on shop.example.org says why"

# twes tailscale on, off, status: the shop reached from its own devices anywhere.
tailnet_shop() { # a shop whose edge answers the Tailscale name, no rule of Tailscale's made yet
  local d; d=$(installed); printf 'http://{$TAILNET_HOST}:8446 {\n}\n' > "$d/twes-in/infra/onprem/Caddyfile"
  rm -f "$TMPDIR/serve" "$TMPDIR/tailscale.calls"; echo "$d"
}
asked_tailscale() { [[ ! -f "$TMPDIR/tailscale.calls" ]] || grep -v '^status\|^serve status' "$TMPDIR/tailscale.calls" | tr '\n' '|'; }
said_yes() { local d=$1; shift; echo yes | twes "$d" "$@"; }
unchanged() { [[ -z "$(value_of "$1" TAILNET_HOST)" && -z "$(deployed)" && -z "$(asked_tailscale)" ]]; }
NAME=shop-pc.tail0000.ts.net
d=$(tailnet_shop); out=$(said_yes "$d" tailscale on); check "tailscale on: the shop opens at this computer's Tailscale name" $? 0 "$out" "Tailscale on: https://$NAME"
check "  the name written in the values" 0 0 "$(value_of "$d" TAILNET_HOST)" "$NAME"
check "  the installation started with it" 0 0 "$(deployed)" "--again"
check "  Tailscale sending its visitors to the door of this computer alone" 0 0 "$(asked_tailscale)" "serve --bg --https=443 http://127.0.0.1:8446|"
[[ "$(asked_tailscale)" != *funnel* && "$(asked_tailscale)" != *reset* && "$(asked_tailscale)" != *unattended* ]]; check "  never the internet, never every rule, nothing of Windows' on Linux" $? 0 "$(asked_tailscale)" ""
for word in "Mailed links carry this address" "must have a second factor" "sign in with an authenticator code or" "becomes public in the registers" "may take some minutes"; do
  check "  said before or after: $word" 0 0 "$out" "$word"
done
check "  the door asked first, by the name it answers" 0 0 "$(cat "$TMPDIR/curl.calls")" "http://127.0.0.1:8446/api/health"
check "    that name" 0 0 "$(cat "$TMPDIR/curl.calls")" "Host: $NAME"
check "  then the address itself, as a link opens it" 0 0 "$(tail -n 1 "$TMPDIR/curl.calls")" "https://$NAME/api/health"
check "  status says it open" 0 0 "$(twes "$d" tailscale status)" "https://$NAME, which mailed links carry"
check "  and twes status with it" 0 0 "$(twes "$d" status)" "tailnet:  https://$NAME, which mailed links carry"
out=$(twes "$d" tailscale on); check "  on again asks nothing and changes nothing" $? 0 "$out" "Tailscale on"
[[ -z "$(deployed)" && "$(wc -l < "$TMPDIR/serve")" == 1 ]]; check "    neither started again nor opened twice" $? 0 "$(deployed)$(cat "$TMPDIR/serve")" ""
check "  a computer whose Tailscale key ends says when, and where to turn that off" 0 0 "$(TS_ENDS=2027-06-20 twes "$d" tailscale status)" "signs this computer out on 2027-06-20"
check "  Tailscale signed out: said" 0 0 "$(TS_STATE=NeedsLogin twes "$d" tailscale status)" "Tailscale is not connected on this computer (« NeedsLogin »)"
check "  the computer renamed in Tailscale: said with both names" 0 0 "$(TS_NAME=till.tail0000.ts.net twes "$d" tailscale status)" "is now called till.tail0000.ts.net"
check "  Tailscale gone: said" 0 0 "$(TWES_TAILSCALE=$TMPDIR/nowhere twes "$d" tailscale status)" "Tailscale is not on this computer any more"
check "  opened to the internet: said loudly" 0 0 "$(FUNNEL=1 twes "$d" tailscale status)" "OPEN TO THE WHOLE INTERNET"
check "  its rule there and the address dead all the same: said" 0 0 "$(NAME_DEAD=1 twes "$d" tailscale status)" "does not answer from this computer"
cp "$TMPDIR/serve" "$TMPDIR/serve.kept"; rm "$TMPDIR/serve"; check "  its rule gone from Tailscale: said, with what to do" 0 0 "$(twes "$d" tailscale status)" "does not send it to the application; twes tailscale on"
mv "$TMPDIR/serve.kept" "$TMPDIR/serve"
out=$(TS_NAME=till.tail0000.ts.net said_yes "$d" tailscale on); check "  on after a rename takes the new name" $? 0 "$out" "It replaces https://$NAME: passkeys made there stop working"
check "    in the values" 0 0 "$(value_of "$d" TAILNET_HOST)" "till.tail0000.ts.net"

d=$(tailnet_shop); said_yes "$d" tailscale on >/dev/null; rm -f "$TMPDIR/tailscale.calls"
out=$(echo no | twes "$d" tailscale off); check "tailscale off asks first" $? 1 "$out" "nothing changed"
check "  and a no keeps it" 0 0 "$(value_of "$d" TAILNET_HOST)" "$NAME"
out=$(said_yes "$d" tailscale off); check "tailscale off takes it back" $? 0 "$out" "Tailscale off"
[[ -z "$(value_of "$d" TAILNET_HOST)" && ! -s "$TMPDIR/serve" ]]; check "  out of the values and of Tailscale" $? 0 "$(value_of "$d" TAILNET_HOST)" ""
check "  this rule alone" 0 0 "$(asked_tailscale)" "serve --https=443 off|"
check "  status says it off" 0 0 "$(twes "$d" tailscale status)" "off: the shop opens from its own network only"
out=$(twes "$d" tailscale off); check "  off again asks nothing" $? 0 "$out" "Tailscale off"
echo "$NAME|http://127.0.0.1:3000" > "$TMPDIR/serve"; rm -f "$TMPDIR/tailscale.calls"
out=$(FUNNEL=1 twes "$d" tailscale off); check "  another program this computer opens to the internet: left as it is" $? 0 "[$(asked_tailscale)]$(cat "$TMPDIR/serve")" "[]$NAME|"
d=$(tailnet_shop); said_yes "$d" tailscale on >/dev/null; echo "$NAME|http://127.0.0.1:3000" > "$TMPDIR/serve"; rm -f "$TMPDIR/tailscale.calls"
out=$(said_yes "$d" tailscale off); check "off while another program holds 443 there: the shop could not start, so it stays on" $? 1 "$out" "does another program hold port 443"
[[ -z "$(asked_tailscale)" && -s "$TMPDIR/serve" ]]; check "  that program's rule is never closed" $? 0 "$(asked_tailscale)" ""
check "  and the name is back in the values" 0 0 "$(value_of "$d" TAILNET_HOST)" "$NAME"
d=$(tailnet_shop); said_yes "$d" tailscale on >/dev/null
out=$(AGAIN_EXIT=1 said_yes "$d" tailscale off); check "off on an installation that does not start without it: still on" $? 1 "$out" "it is still on"
[[ -s "$TMPDIR/serve" ]]; check "  Tailscale's rule opened again" $? 0 "$(asked_tailscale)" ""
out=$(TS_NAME=till.tail0000.ts.net said_yes "$d" tailscale off); check "off once the computer was renamed: on first, said" $? 1 "$out" "takes the new name, then twes tailscale off"
rm -f "$TMPDIR/serve"; out=$(TWES_TAILSCALE=$TMPDIR/nowhere said_yes "$d" tailscale off); check "off with Tailscale gone from the computer still works" $? 0 "$out" "Tailscale off"
[[ -z "$(value_of "$d" TAILNET_HOST)" ]]; check "  the name out of the values" $? 0 "$(value_of "$d" TAILNET_HOST)" ""

# Nothing is touched when it cannot be done, each with what to do.
d=$(tailnet_shop)
refused() { check "$1" "$2" 1 "$3" "$4"; unchanged "$d"; check "  and nothing changed" $? 0 "$(deployed)$(asked_tailscale)" ""; }
out=$(TWES_TAILSCALE=$TMPDIR/nowhere said_yes "$d" tailscale on); refused "Tailscale absent: where to get it" $? "$out" "https://tailscale.com/download"
out=$(TS_SILENT=1 said_yes "$d" tailscale on); refused "Tailscale not answering" $? "$out" "open it on this computer"
out=$(TS_STATE=NeedsLogin said_yes "$d" tailscale on); refused "Tailscale signed out" $? "$out" "it says « NeedsLogin »"
out=$(TS_NO_CERTIFICATE=1 said_yes "$d" tailscale on); refused "a network giving no certificate" $? "$out" "HTTPS Certificates"
out=$(SERVE_SILENT=1 said_yes "$d" tailscale on); refused "its rules not read, never taken for none" $? "$out" "serve status did not answer"
out=$(echo no | twes "$d" tailscale on); refused "anything but yes" $? "$out" "nothing changed"
out=$(twes "$d" tailscale on); refused "nobody there to answer" $? "$out" "nothing changed"
echo "$NAME|http://127.0.0.1:3000" > "$TMPDIR/serve"; out=$(said_yes "$d" tailscale on); refused "the name given to another program" $? "$out" "already goes to another program"
echo "$NAME|http://127.0.0.1:8446" > "$TMPDIR/serve"; out=$(FUNNEL=1 said_yes "$d" tailscale on); refused "the name open to the internet" $? "$out" "open to the whole internet"
rm -f "$TMPDIR/serve"; rm "$d/twes-in/infra/onprem/Caddyfile"; out=$(said_yes "$d" tailscale on); refused "a release with no site for it" $? "$out" "twes update, then twes tailscale on"

# twes public on, off, status: the shop opened on the internet, never by accident.
public_shop() { # a shop whose release has an edge for the internet
  local d; d=$(installed); printf 'https://{$PUBLIC_HOST} {\n}\n' > "$d/twes-in/infra/onprem/public.Caddyfile"; echo "$d"
}
SITE=shop.example.org
opening() { local d=$1; shift; printf '%s\n' "${TYPED-$SITE}" | BACKUP_LABEL=${KEEP-$LABEL} TWES_PUBLIC_PAUSE=0 twes "$d" "$@"; }
untouched() { check "$1" "$2" 1 "$3" "$4"; [[ -z "$(value_of "$d" PUBLIC_HOST)" && "$(deployed)" != *--again* ]]; check "  nothing changed" $? 0 "$(deployed)" ""; }
d=$(public_shop); out=$(opening "$d" public on "$SITE"); check "public on: the shop opens at its name" $? 0 "$out" "public on: https://$SITE"
check "  the name written in the values" 0 0 "[$(value_of "$d" PUBLIC_HOST)]" "[$SITE]"
check "  backed up, then started with it" 0 0 "$(deployed)" "twes-backup before-update|LAN_HOST=192.168.1.20 --again"
check "  the backup named" 0 0 "$out" "backed up before opening: $LABEL"
for word in "from the whole internet" "Everyone must have a second factor" "sign in with an authenticator code or" "Mailed links stay" "becomes public in the registers" \
  "port 443 from the internet, and no other, must go to 192.168.1.20, port 8447" "its Wi-Fi off"; do check "  said: $word" 0 0 "$out" "$word"; done
out=$(twes "$d" public status); check "  status says what was seen from here, and no more" 0 0 "$out" "https://$SITE: its edge answers with a certificate, and its name leads to the shop's internet address (41.226.10.20). Only a phone, its Wi-Fi off, shows that it opens from outside"
[[ "$out" != *"open to the whole internet"* ]]; check "    never that it is open" $? 0 "$out" ""
out=$(NAME_A=41.226.99.99 twes "$d" public status); check "  its name leading elsewhere since: both addresses said" 0 0 "$out" "its name leads to 41.226.99.99, and the shop's internet address is 41.226.10.20: correct its A record"
check "  its name leading nowhere" 0 0 "$(NAME_A=none twes "$d" public status)" "its name leads nowhere on the internet: give it an A record to 41.226.10.20"
check "  its name given an IPv6 address" 0 0 "$(NAME_AAAA=2001:db8::7 twes "$d" public status)" "(2001:db8::7), which the shop does not answer: remove its AAAA record"
for silent in PUBLIC=silent DNS_SILENT=1; do
  out=$(export "${silent?}"; twes "$d" public status); check "  where its name leads not read ($silent): the edge alone said" 0 0 "$out" "https://$SITE: its edge answers with a certificate. Where its name leads could not be read"
done
echo 192.168.1.42 > "$d/etc/state/lan-host"; out=$(twes "$d" public status); echo 192.168.1.20 > "$d/etc/state/lan-host"
check "  the computer's own address moved since: the router's forward to change" 0 0 "$out" "this computer was at 192.168.1.20 when it was opened, and is at 192.168.1.42 now: in the router, port 443 must go to 192.168.1.42, port 8447 (TCP), then twes public on $SITE"
echo 127.0.0.1 > "$d/etc/state/lan-host"; out=$(PUBLIC=silent twes "$d" public status); echo 192.168.1.20 > "$d/etc/state/lan-host"
[[ "$out" != *"must go to"* ]]; check "    not while its network is down, when it has none" $? 0 "$out" "could not be read"
# Told by the tick as Tailscale's is, once for each reason, and read twice: a name follows a new address a few minutes late.
told_public() { # the case, what it sets, what the mail says
  local k seen=''
  for k in 1 2 3 4; do out=$(export "${2?}"; AT=$((NOON + 900 * k)) twes "$d" tick); [[ "$(all_mailed)" != *"$SITE"* ]] || seen+=$k; done
  check "$1: mailed at the second tick that finds it, once" 0 0 "[$seen]" "[2]"
}
told_public "  a name that leads elsewhere" NAME_A=41.226.99.99
out=$(AT=$((NOON + 900 * 4)) NAME_A=41.226.99.98 twes "$d" tick); check "    nor again for another wrong address" 0 0 "[$(all_mailed)]" "[]"
out=$(AT=$((NOON + 900 * 5)) NAME_A=41.226.99.98 twes "$d" tick); out=$(AT=$((NOON + 900 * 6)) twes "$d" tick)
[[ ! -e "$d/etc/state/public-told" ]]; check "    mended: forgotten" $? 0 "$(ls "$d/etc/state")" ""
told_public "  an edge that answers no more" NO_CERTIFICATE=1
out=$(AT=$((NOON + 900 * 5)) twes "$d" tick); echo 192.168.1.9 > "$d/etc/state/public-door"
told_public "  a computer that moved from the address the router was given" A=
check "    with where the router must send the port" 0 0 "$(AT=$((NOON + 900 * 4)) twes "$d" public status)" "port 443 must go to 192.168.1.20, port 8447 (TCP)"
echo 192.168.1.20 > "$d/etc/state/public-door"
out=$(AT=$((NOON + 900 * 6)) twes "$d" tick)
out=$(AT=$((NOON + 900 * 7)) NAME_A=41.226.99.99 twes "$d" tick); out=$(AT=$((NOON + 900 * 8)) NAME_A=41.226.99.99 twes "$d" tick)
check "    in French, with both addresses and what to do" 0 0 "$(all_mailed)" "Le nom $SITE mène à 41.226.99.99, alors que l'adresse Internet du magasin est 41.226.10.20"
out=$(AT=$((NOON + 900 * 9)) DNS_SILENT=1 twes "$d" tick); [[ -z "$(mailed)" && -e "$d/etc/state/public-told" ]]; check "    not read once: neither told nor forgotten" $? 0 "$(mailed)" ""
out=$(AT=$((NOON + 900 * 10)) twes "$d" tick)
for k in 11 12; do out=$(AT=$((NOON + 900 * k)) ALL_BAD=1 NO_CERTIFICATE=1 twes "$d" tick); [[ "$(all_mailed)" != *"$SITE"* ]]; check "  the application itself down: its public address not told beside it" $? 0 "$(all_mailed)" ""; done
out=$(TWES_PUBLIC_PAUSE=0 twes "$d" public on "$SITE" < /dev/null); check "  on again asks nothing, and only asks the address" $? 0 "$out" "public on"
[[ -z "$(deployed)" ]]; check "    neither backed up nor started again" $? 0 "$(deployed)" ""
out=$(NO_CERTIFICATE=1 TWES_PUBLIC_PAUSE=0 twes "$d" public on "$SITE" < /dev/null); check "  its certificate gone since: said, and left on" $? 1 "$out" "It was on already, and was left so"
check "    in the values still" 0 0 "[$(value_of "$d" PUBLIC_HOST)]" "[$SITE]"
out=$(NO_CERTIFICATE=1 TYPED=shop2.example.org opening "$d" public on shop2.example.org); check "  another name that gets none gives the first one back" $? 1 "$out" "It replaces https://$SITE"
check "    in the values" 0 0 "[$(value_of "$d" PUBLIC_HOST)]" "[$SITE]"
out=$(echo no | twes "$d" public off); check "public off asks first" $? 1 "$out" "nothing changed"
out=$(said_yes "$d" public off); check "public off closes it" $? 0 "$out" "public off: nothing of the shop opens from the internet"
check "  out of the values, and the router's forward to remove said" 0 0 "[$(value_of "$d" PUBLIC_HOST)] $out" "[] "
check "    said" 0 0 "$out" "Remove the forward of port 443"
check "  status says it off" 0 0 "$(twes "$d" public status)" "off"
out=$(twes "$d" public off < /dev/null); check "  off again asks nothing" $? 0 "$out" "public off"

d=$(public_shop)
out=$(NAME_A=41.226.99.99 opening "$d" public on "$SITE"); untouched "a name leading elsewhere" $? "$out" "leads to 41.226.99.99 on the internet, and the shop's address is 41.226.10.20"
out=$(NAME_A='41.226.10.20 41.226.99.99' opening "$d" public on "$SITE"); untouched "a name leading here and elsewhere" $? "$out" "leads to 41.226.99.99"
out=$(NAME_A=none opening "$d" public on "$SITE"); untouched "a name leading nowhere" $? "$out" "give it an A record to 41.226.10.20"
out=$(NAME_AAAA=2001:db8::7 opening "$d" public on "$SITE"); untouched "a name with an IPv6 address too" $? "$out" "(2001:db8::7), which the shop does not answer: remove its AAAA record"
out=$(DNS_SILENT=1 opening "$d" public on "$SITE"); untouched "name servers that do not answer, never taken for a yes" $? "$out" "1.1.1.1 did not answer"
out=$(DNS_SAYS=2 opening "$d" public on "$SITE"); untouched "name servers that could not tell, never taken for « nowhere »" $? "$out" "1.1.1.1 did not answer"
out=$(PUBLIC=silent opening "$d" public on "$SITE"); untouched "the shop's own address not read" $? "$out" "api.ipify.org did not answer"
out=$(PLATFORM=wsl HOPS='192.168.1.1 100.72.0.1 197.0.0.9' opening "$d" public on "$SITE"); untouched "a computer behind the provider's NAT" $? "$out" "behind the provider's NAT"
out=$(PLATFORM=wsl HOPS='192.168.1.1 192.168.0.1 197.0.0.9' opening "$d" public on "$SITE"); untouched "a computer behind a second router" $? "$out" "behind a second router"
out=$(TYPED=yes opening "$d" public on "$SITE"); untouched "yes is not the name" $? "$out" "nothing changed"
out=$(TYPED= opening "$d" public on "$SITE"); untouched "nobody there to type it" $? "$out" "nothing changed"
out=$(KEEP= opening "$d" public on "$SITE"); untouched "a backup that did not finish" $? "$out" "the backup taken before opening did not finish"
for bad in "https://$SITE" "$SITE:8443" 203.0.113.7 Shop.example.org shop "$SITE/"; do
  out=$(opening "$d" public on "$bad"); untouched "« $bad » for a name" $? "$out" "is no public name"
done
out=$(opening "$d" public on shop-pc.tail0000.ts.net); untouched "Tailscale's name" $? "$out" "twes tailscale on"
printf 'PUBLIC_HTTPS_PORT=8443\n' >> "$d/etc/install.env"; out=$(opening "$d" public on "$SITE"); untouched "another port than 443" $? "$out" "on port 443 alone"
sed -i 's/^PUBLIC_HTTPS_PORT=.*/PUBLIC_HTTP_PORT=80/' "$d/etc/install.env"; out=$(opening "$d" public on "$SITE"); untouched "plain HTTP" $? "$out" "plain HTTP is never opened"
sed -i '/^PUBLIC_HTTP_PORT=/d' "$d/etc/install.env"; rm "$d/twes-in/infra/onprem/public.Caddyfile"
out=$(opening "$d" public on "$SITE"); untouched "a release with no edge for it" $? "$out" "twes update, then twes public on $SITE"
for words in "public" "public on" "public off now" "public open"; do # shellcheck disable=SC2086
  out=$(twes "$d" $words); check "« twes $words » is no command" $? 2 "$out" "Usage"; done
closed_again() { check "$1" "$2" 1 "$3" "$4"; [[ -z "$(value_of "$d" PUBLIC_HOST)" ]]; check "  the name out of the values again" $? 0 "$(value_of "$d" PUBLIC_HOST)" ""; }
d=$(public_shop); out=$(AGAIN_EXIT=1 opening "$d" public on "$SITE"); closed_again "an installation that does not start with it" $? "$out" "did not start with $SITE"
d=$(public_shop); out=$(DOORS_LOST=localhost opening "$d" public on "$SITE"); closed_again "localhost lost on the way" $? "$out" "no longer answers at https://localhost"
d=$(public_shop); out=$(DOORS_LOST=192.168.1.20 opening "$d" public on "$SITE"); closed_again "the shop's own network lost on the way" $? "$out" "or on its own network"
d=$(public_shop); out=$(NETWORK_DEAD=1 opening "$d" public on "$SITE"); check "a computer that never reached itself by its network address is not held to it" $? 0 "$out" "public on"
d=$(public_shop); out=$(NO_CERTIFICATE=1 opening "$d" public on "$SITE"); closed_again "no certificate coming, the router's forward to look at" $? "$out" "does port 443 go to 192.168.1.20, port 8447 (TCP)"
check "  the installation started again without it" 0 0 "$(deployed)" "--again |LAN_HOST=192.168.1.20 --again"
d=$(public_shop); out=$(DOCKER_OS='Docker Desktop' opening "$d" public on "$SITE"); check "Docker Desktop, which hides who asks: said before the name is typed" $? 0 "$out" "one address for every visitor"
d=$(public_shop); printf 'PUBLIC_DOOR_PORT=9447\n' >> "$d/etc/install.env"
out=$(PUBLIC_PORT=9447 opening "$d" public on "$SITE"); check "another port given for the internet's door is the one asked and said" $? 0 "$out" "192.168.1.20, port 9447 (TCP)"

# What fails on the way is taken back: no link may carry a name nothing answers.
back() { check "$1" "$2" 1 "$3" "$4"; [[ -z "$(value_of "$d" TAILNET_HOST)" && ! -s "$TMPDIR/serve" ]]; check "  the values back as they were, nothing opened" $? 0 "$(value_of "$d" TAILNET_HOST)" ""; }
d=$(tailnet_shop); out=$(AGAIN_EXIT=1 said_yes "$d" tailscale on); back "an installation that does not start with it" $? "$out" "did not start with $NAME"
d=$(tailnet_shop); out=$(DOOR_SHUT=1 said_yes "$d" tailscale on); back "a door that does not answer" $? "$out" "TAILNET_DOOR_PORT"
[[ "$(asked_tailscale)" != *"serve --bg"* ]]; check "  Tailscale never sent there" $? 0 "$(asked_tailscale)" ""
d=$(tailnet_shop); out=$(NAME_DEAD=1 said_yes "$d" tailscale on); back "an address that does not answer though Tailscale took the rule" $? "$out" "https://$NAME does not answer from this computer"
check "  the rule closed before the shop takes 443 on every address again" 0 0 "$(asked_tailscale)" "serve --bg --https=443 http://127.0.0.1:8446|serve --https=443 off|"
d=$(tailnet_shop); out=$(DOORS_LOST=localhost said_yes "$d" tailscale on); back "localhost lost on the way" $? "$out" "no longer answers at https://localhost"
d=$(tailnet_shop); out=$(DOORS_LOST=192.168.1.20 said_yes "$d" tailscale on); back "the shop's own network lost on the way" $? "$out" "or on its own network"
d=$(tailnet_shop); out=$(NETWORK_DEAD=1 said_yes "$d" tailscale on); check "a computer that never reached itself by its network address is not held to it" $? 0 "$out" "Tailscale on"
d=$(tailnet_shop); out=$(SERVE_FAILS=1 said_yes "$d" tailscale on); back "Tailscale refusing to open it" $? "$out" "serve is refused here"
check "  the installation started again without it" 0 0 "$(deployed)" "--again |LAN_HOST=192.168.1.20 --again"
d=$(tailnet_shop); printf 'TAILNET_DOOR_PORT=9446\n' >> "$d/etc/install.env"
said_yes "$d" tailscale on >/dev/null; check "another port given for the door is the one opened" $? 0 "$(asked_tailscale)" "http://127.0.0.1:9446|"

# The address shut again behind the shop's back: tick tells the developer, once for each reason, and days before for the key.
tailnet_on() { local d; d=$(tailnet_shop); said_yes "$d" tailscale on >/dev/null; echo $((NOON - 7200)) > "$d/etc/state/started-at"; echo "$d"; }
quiet() { [[ "$(all_mailed)" != *Tailscale* && "$(subject)" != *Tailscale* ]]; check "$1" $? 0 "$(subject)" ""; }
d=$(tailnet_on); out=$(twes "$d" tick); quiet "tick on an address that opens: nobody mailed"
out=$(TS_STATE=NeedsLogin twes "$d" tick); check "Tailscale signed out: tick mails the developer" $? 0 "$(subject)" "https://$NAME ne s'ouvre plus par Tailscale"
check "  with what it is and what to do" 0 0 "$(mailed)" "Tailscale est déconnecté de cet ordinateur"
out=$(AT=$((NOON + 900)) TS_STATE=NeedsLogin twes "$d" tick); quiet "  once, not every quarter hour"
out=$(AT=$((NOON + 1800)) TS_NAME=till.tail0000.ts.net twes "$d" tick); check "  another reason is told in its turn" $? 0 "$(mailed)" "s'appelle maintenant till.tail0000.ts.net"
out=$(AT=$((NOON + 2700)) twes "$d" tick); quiet "  open again: nobody mailed"
out=$(AT=$((NOON + 3600)) TS_NAME=till.tail0000.ts.net twes "$d" tick); check "  then shut anew for the same reason: told again" $? 0 "$(subject)" "ne s'ouvre plus par Tailscale"
d=$(tailnet_on); out=$(TWES_TAILSCALE=$TMPDIR/nowhere twes "$d" tick); check "Tailscale gone from the computer: told" $? 0 "$(mailed)" "n'est plus installé"
d=$(tailnet_on); out=$(TS_SILENT=1 twes "$d" tick); check "Tailscale not answering: told" $? 0 "$(mailed)" "ne répond pas"
d=$(tailnet_on); rm "$TMPDIR/serve"; out=$(twes "$d" tick); check "its rule gone: told" $? 0 "$(mailed)" "n'envoie plus cette adresse à l'application"
d=$(tailnet_on); out=$(FUNNEL=1 twes "$d" tick); check "opened to the internet: told as such" $? 0 "$(subject)" "https://$NAME est ouverte à tout Internet"
d=$(tailnet_on); out=$(NAME_DEAD=1 twes "$d" tick); check "the address dead though its rule is there: told" $? 0 "$(mailed)" "ne répond pas depuis cet ordinateur"
d=$(tailnet_on); echo $((NOON - 60)) > "$d/etc/state/started-at"; out=$(TS_STATE=Starting twes "$d" tick); quiet "within ten minutes of a start or a waking: left to connect"
[[ ! -e "$d/etc/state/tailnet-told" ]]; check "  and not taken as told" $? 0 "$(ls "$d/etc/state")" ""
d=$(tailnet_on); out=$(TS_ENDS=2026-11-20 twes "$d" tick); quiet "its key ending in a month: nobody mailed"
out=$(AT=$((NOON + 900)) TS_ENDS=2026-11-04 twes "$d" tick); check "in fourteen days: told, with the day" $? 0 "$(subject)" "Tailscale déconnecte cet ordinateur le 2026-11-04"
check "  and where to turn that off" 0 0 "$(mailed)" "Disable key expiry"
out=$(AT=$((NOON + 1800)) TS_ENDS=2026-11-04 twes "$d" tick); quiet "  once"
echo $((NOON + 11 * 86400 - 900)) > "$d/etc/state/last-tick"; echo 2026-11-01 > "$d/etc/state/offsite-told"; echo $((NOON + 11 * 86400 - 900)) > "$d/etc/state/escrow-told"
out=$(AT=$((NOON + 11 * 86400)) TS_ENDS=2026-11-04 twes "$d" tick); check "  again in its last three days" $? 0 "$(subject)" "le 2026-11-04"
out=$(AT=$((NOON + 11 * 86400 + 900)) TS_ENDS=2027-04-20 twes "$d" tick); quiet "  its key made anew: nobody mailed"
d=$(installed); out=$(TS_STATE=NeedsLogin twes "$d" tick); quiet "a shop with no Tailscale address: nothing asked, nobody mailed"
d=$(tailnet_on); twes "$d" hold on >/dev/null; out=$(TS_STATE=NeedsLogin twes "$d" tick); quiet "a shop on hold: nothing said"

# Under WSL it is Windows' own Tailscale, never one inside Ubuntu, and it is told to stay when nobody is signed in.
d=$(tailnet_shop); out=$(PLATFORM=wsl said_yes "$d" tailscale on); refused "under WSL, a Tailscale inside Ubuntu alone is not taken" $? "$out" "Windows' own is looked for"
cp "$TMPDIR/bin/tailscale" "$TMPDIR/bin/tailscale.exe"
out=$(PLATFORM=wsl said_yes "$d" tailscale on); check "under WSL, Windows' own is asked" $? 0 "$out" "Tailscale on: https://$NAME"
check "  and stays when nobody is signed in to Windows" 0 0 "$(asked_tailscale)" "set --unattended=true|"
out=$(PLATFORM=wsl UNATTENDED_EXIT=1 twes "$d" tailscale on); check "  a refusal of that is said, with where to tick it" $? 0 "$out" "Run unattended"
# The door is asked from Windows, where that Tailscale runs: one Ubuntu alone reaches is no door.
d=$(tailnet_shop); printf '#!/usr/bin/env bash\nexit 7\n' > "$TMPDIR/windows-curl"; chmod +x "$TMPDIR/windows-curl"
out=$(PLATFORM=wsl TWES_WINDOWS_CURL=$TMPDIR/windows-curl said_yes "$d" tailscale on); back "under WSL, a door Windows does not reach" $? "$out" "does not answer at http://127.0.0.1:8446"
rm "$TMPDIR/bin/tailscale.exe" "$TMPDIR/windows-curl"
out=$(twes "$d" tailscale); check "tailscale alone asks for its word" $? 2 "$out" "Usage"
rm -f "$TMPDIR/serve"

out=$(twes "$d" sometimes); check "an unknown command is refused" $? 2 "$out" "Usage"
d=$(installed); rm "$d/etc/install.env"; out=$(twes "$d" status); check "no values: refused, naming where they are looked for" $? 1 "$out" "twes install writes them"

# What install.ps1 runs in Ubuntu before anything from the checkout runs, read out of install.ps1 itself and run with the
# shop's folder as home: the tag HEAD is at, verified against the fingerprint the installer carries.
installer_runs() { # the variable of install.ps1 holding the line, shop folder
  local line
  line=$(sed -n "s/^\$$1 = '\(.*\)'\$/\1/p" "$HERE/onprem/install.ps1")
  [[ -n "$line" ]] || { echo "install.ps1 holds no \$$1 line"; return 99; }
  line=${line//\'\'/\'}; line=${line//RELEASE_KEY/$FPR}
  [[ "$line" != *'"'* ]] || { echo "a double quote, which Windows PowerShell drops"; return 98; }
  (HOME=$2 bash -c "$line" 2>&1)
}
checkout_check() { installer_runs verify "$1"; } # shop folder
d=$(installed); out=$(checkout_check "$d"); check "installer: a clean checkout at a tag the developer signed passes" $? 0 "$out" ""
# Reading the checkout writes nothing: a refreshing git status takes git's lock, which a kill would leave behind.
d=$(installed); git -C "$d/twes-in" ls-files -z | (cd "$d/twes-in" && xargs -0 -r touch -d @1893456000); index=$(stat -c %i "$d/twes-in/.git/index")
checkout_check "$d" > /dev/null; check "  reading the checkout leaves its index unwritten" 0 0 "[$(stat -c %i "$d/twes-in/.git/index")]" "[$index]"
echo '# changed' >> "$d/twes-in/scripts/onprem/twes"; out=$(checkout_check "$d"); check "  a changed file refused" $? 3 "$out" ""
d=$(installed); touch "$d/twes-in/extra.sh"; out=$(checkout_check "$d"); check "  a file of its own refused" $? 3 "$out" ""
d=$(installed); git -C "$d/twes-in" commit -q --allow-empty -m three; out=$(checkout_check "$d"); check "  a checkout at no tag refused" $? 4 "$out" ""
d=$(SIGN_NEW=none installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; out=$(checkout_check "$d"); check "  an unsigned tag refused" $? 5 "$out" ""
d=$(SIGN_NEW=other installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; out=$(checkout_check "$d"); check "  a tag signed by another key refused" $? 5 "$out" ""
d=$(installed); cp "$TMPDIR/other-key.asc" "$d/twes-in/infra/onprem/release-key.asc"
git -C "$d/twes-in" commit -qam "another key"; sign "$d/twes-in" v2026.10.22.1 other; git -C "$d/twes-in" checkout -q --detach v2026.10.22.1
out=$(checkout_check "$d"); check "  a tag signed by the key a forged checkout carries refused" $? 5 "$out" ""
# Run again on a computer already installed, it leaves the release that runs where it is: a newer one is twes update's to
# take, with its backup, and a checkout moved without it refuses every start.
at_release() { ln -sfn etc "$1/.twes-in"; installer_runs atRelease "$1"; } # shop folder
d=$(installed); out=$(at_release "$d"); check "installer run again on a shop, a newer release out: the checkout stays" $? 0 "$(at_tag "$d")" "$OLD"
out=$(twes "$d" start); check "  and the shop still starts" $? 0 "$out" "running:"
out=$(checkout_check "$d"); check "  its tag verified as before" $? 0 "$out" ""
d=$(installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; out=$(at_release "$d"); check "  a checkout moved earlier goes back to the release that runs" $? 0 "$(at_tag "$d")" "$OLD"
d=$(installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "$NEW x $LABEL" > "$d/etc/state/update-in-progress"
out=$(at_release "$d"); check "  an update cut short left to the start that takes it back" $? 0 "$(at_tag "$d")" "$NEW"
d=$(installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" >> "$d/etc/releases/history"
git -C "$d/twes-in" checkout -q --detach "$OLD"; echo "$NOON" > "$d/etc/state/hold"
out=$(at_release "$d"); check "  a restore under way left where it is" $? 0 "$(at_tag "$d")" "$OLD"
d=$(shop); git -C "$d/twes-in" checkout -q --detach "$OLD"; out=$(at_release "$d"); check "  nothing deployed: the newest release" $? 0 "$(at_tag "$d")" "$NEW"
d=$(shop); git -C "$d/twes-in" checkout -q --detach "$OLD"; mkdir -p "$d/etc/releases"; echo "t failed $(git -C "$d/twes-in" rev-parse HEAD) release" > "$d/etc/releases/history"
out=$(at_release "$d"); check "  only a first install that failed: the newest release too" $? 0 "$(at_tag "$d")" "$NEW"

# Windows PowerShell 5.1 reads a script without a byte-order mark in the computer's ANSI code page.
# grep answers 1 when no line holds anything else, 2 when it could not read the file.
out=$(LC_ALL=C grep -n '[^ -~	]' "$HERE/onprem/install.ps1" 2>&1); check "the Windows installer is plain ASCII" $? 1 "$out" ""

# twes export and twes verify-export: one archive, its MANIFEST sealed with the person's passphrase, read back whole.
mkdir -p "$TMPDIR/backup-tree/pgbackrest" "$TMPDIR/edge-ca/local"; echo wal > "$TMPDIR/backup-tree/pgbackrest/archive"; echo root > "$TMPDIR/edge-ca/local/root.crt"
exported() { BACKUP_TREE=$TMPDIR/backup-tree BACKUP_LABEL=$LABEL twes "$@"; } # shop folder, then export's arguments
archive_in() { compgen -G "$1/twes-export-*.tar" | head -n 1; }
unsealed() { # sealed file, file: opened with the passphrase in a keyring of the test's own
  local g; g=$(mktemp -d); printf '%s' "$PASS" > "$g/p"
  GNUPGHOME=$g gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$g/p" --decrypt --output "$2" "$1"; local s=$?
  GNUPGHOME=$g gpgconf --kill all 2>/dev/null; rm -rf "$g"; return "$s"
}
sealed() { # file, sealed file: what one holding the passphrase writes
  local g; g=$(mktemp -d); printf '%s' "$PASS" > "$g/p"
  GNUPGHOME=$g gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$g/p" --symmetric --output "$2" "$1"; local s=$?
  GNUPGHOME=$g gpgconf --kill all 2>/dev/null; rm -rf "$g"; return "$s"
}
repacked() { # archive, then what to do in its unpacked folder: the archive written again from that folder
  local a=$1 u; u=$(mktemp -d); shift; tar -C "$u" -xf "$a"; (cd "$u" && eval "$*" && tar -cf "$a" $(ls -A)); rm -rf "$u"
}
d=$(installed); o=$(mktemp -d)
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | EDGE_CA=$TMPDIR/edge-ca exported "$d" export "$o"); check "export: one archive written" $? 0 "$out" "exported to $o/twes-export-"
a=$(archive_in "$o"); members=$(tar -tf "$a" | sed 's|^\./||' | LC_ALL=C sort | tr '\n' ' ')
check "  it holds the MANIFEST, its seal and every member" 0 0 "$members" "MANIFEST MANIFEST.gpg backup.tar ca.tar.gpg counts.json release-keys.tar releases.tar state.tar values.env.gpg "
check "  no plain values, no images unless asked" 0 0 "$( [[ "$members" != *"values.env "* && "$members" != *images.tar* ]] && echo clean)" clean
check "  its sha256 beside it" 0 0 "$(cd "$o" && sha256sum -c "$(basename "$a").sha256" 2>&1)" ": OK"
u=$(mktemp -d); tar -C "$u" -xf "$a"
check "  the MANIFEST names the release, PostgreSQL, the migration, the backup and the key slots" 0 0 "$(tr '\n' '|' < "$u/MANIFEST")" "release $OLD $(git -C "$d/twes-in" rev-parse HEAD)|postgres-major 18|migration DoctrineMigrations\Version20261114183314|backup-label $LABEL|key-slots "
check "  APP_MFA_KEY among the key slots" 0 0 "$(grep '^key-slots' "$u/MANIFEST")" " APP_MFA_KEY"
check "  no value written in the MANIFEST" 0 0 "[$(grep -cF -e "$(value_of "$d" APP_MFA_KEY)" "$u/MANIFEST")]" "[0]"
check "  the counts are app:fiscal:inventory's" 0 0 "$(cat "$u/counts.json")" '"fiscal":true'
unsealed "$u/values.env.gpg" "$u/values.env"; check "  the values open with the passphrase, APP_MFA_KEY in them" $? 0 "[$(grep -cxF -e "APP_MFA_KEY=$(value_of "$d" APP_MFA_KEY)" "$u/values.env")]" "[1]"
check "  the backup folder whole" 0 0 "$(tar -xOf "$u/backup.tar" ./pgbackrest/archive)" wal
check "  held while the backups were read, the hold given back after" 0 0 "$(cat "$TMPDIR/held-while-read" 2>&1)$( [[ -f "$d/etc/state/hold" ]] || echo ' released')" "held released"
check "  backed up first" 0 0 "$(deployed)" "--compose exec -T backup twes-backup before-update|"
check "  the state carried without the export's own hold" 0 0 "[$(tar -tf "$u/state.tar" | grep -c hold)]" "[0]"
check "  nothing left behind in the folder" 0 0 "[$(cd "$o" && ls -A | tr '\n' ' ')]" "[$(basename "$a") $(basename "$a").sha256 ]"
rm -rf "$u"; rm -f "$TMPDIR/held-while-read"
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$a"); check "verify-export: the archive as sealed" $? 0 "$out" "verified: $a, 7 members as sealed"
check "  it says what the MANIFEST holds" 0 0 "$out" "backup-label $LABEL"
out=$(printf 'not the passphrase\n' | twes "$d" verify-export "$a"); check "  a wrong passphrase refused" $? 1 "$out" "the passphrase does not open the MANIFEST"
cp "$a" "$o/changed.tar"; repacked "$o/changed.tar" 'echo "{}" > counts.json'
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$o/changed.tar"); check "  a member changed after the MANIFEST refused" $? 1 "$out" "counts.json was changed after the MANIFEST"
cp "$a" "$o/dropped.tar"; repacked "$o/dropped.tar" 'rm state.tar'
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$o/dropped.tar"); check "  a member dropped refused" $? 1 "$out" "state.tar is named by the MANIFEST and missing"
cp "$a" "$o/extra.tar"; repacked "$o/extra.tar" 'echo x > extra.sh'
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$o/extra.tar"); check "  a member added refused" $? 1 "$out" "extra.sh is in the archive and not in the MANIFEST"
# Whoever changes a member and writes its sum in the MANIFEST again, without the passphrase, cannot seal it again.
cp "$a" "$o/forged.tar"; repacked "$o/forged.tar" 'echo "{}" > counts.json; sed -i "s/^sha256 [0-9a-f]* counts.json$/sha256 $(sha256sum counts.json | cut -d" " -f1) counts.json/" MANIFEST'
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$o/forged.tar"); check "  a MANIFEST written again without the passphrase refused" $? 1 "$out" "the MANIFEST was changed after it was sealed"
# One holding the passphrase who sealed a MANIFEST without a required member: an archive of another format, or cut.
cp "$a" "$o/unlisted.tar"; repacked "$o/unlisted.tar" 'grep -v " state.tar$" MANIFEST > m; mv m MANIFEST; rm state.tar MANIFEST.gpg; sealed MANIFEST MANIFEST.gpg'
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$o/unlisted.tar"); check "  a required member missing from the MANIFEST refused" $? 1 "$out" "state.tar is missing from the MANIFEST"
d=$(installed); o=$(mktemp -d)
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | EXPORT_FOLDER=$o EDGE_CA=$TMPDIR/edge-ca exported "$d" export "$o" --with-images); check "export --with-images: the release's images saved" $? 0 "$(tar -tf "$(archive_in "$o")")$(cat "$TMPDIR/docker.save")" "images.tar"
check "  each under a name of its own, which the new computer finds it by" 0 0 "$(cat "$TMPDIR/docker.save")" "ghcr.io/x/twes-in-database:twes-$(printf %064d 0) gotenberg/gotenberg:twes-dd"
check "  those names given up here afterwards" 0 0 "$(cat "$TMPDIR/docker.untagged")" "ghcr.io/x/twes-in-api:twes-$(printf %064d 0)"
check "  nothing secret ever plain where the archive goes" 0 0 "[$(grep -cxE 'values\.env|ca\.tar|twes-export-ca\..*' "$TMPDIR/folder-seen")]$(grep -cx values.env.gpg "$TMPDIR/folder-seen")" "[0]1"
d=$(installed); o=$(mktemp -d); out=$(printf '%s\n%s\n' "$PASS" "$PASS" | OLD_STORE=1 exported "$d" export "$o" --with-images)
check "  a Docker that keeps them under another digest: refused here, never found out on the new computer" $? 1 "$out" "without --with-images"
[[ -z "$(archive_in "$o")" ]]; check "    nothing exported" $? 0 "$(ls "$o")" ""
[[ ! -e "$TMPDIR/docker.untagged" ]]; check "    the names it was given left: that Docker drops an image's digest with its last name" $? 0 "$(cat "$TMPDIR/docker.untagged" 2>/dev/null)" ""
d=$(installed); o=$(mktemp -d); mkdir -p "$TMPDIR/backup-tree/pgbackrest/backup/twes/$LABEL"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | BACKUP_TAR_CHANGES=1 exported "$d" export "$o"); check "  a change archived while the backups are copied: exported all the same" $? 0 "$(archive_in "$o")" "twes-export-"
d=$(installed); o=$(mktemp -d); rm -rf "$TMPDIR/backup-tree/pgbackrest/backup"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | BACKUP_TAR_CHANGES=1 exported "$d" export "$o"); check "  the same status without the final backup in the copy: refused" $? 1 "$out" "the backup folder could not be read"
d=$(installed); o=$(mktemp -d); out=$(printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o")
check "  no authority where the edge has none" $? 0 "[$(tar -tf "$(archive_in "$o")" | grep -c ca.tar.gpg)]" "[0]"
# The archive leaves on a stick anyone may find: no member it carries plain holds a value of the shop's that is a key, the
# state folder's included, where an earlier release kept the monitor's token and a mail cut while it left keeps its account's.
d=$(installed); o6=$(mktemp -d); twes "$d" tick > /dev/null
check "  the monitor's token kept in no file of the state folder" 0 0 "[$(grep -rlF -e "$(value_of "$d" MONITOR_TOKEN)" "$d/etc/state")]" "[]"
check "    though the health check sent it" 0 0 "$(cat "$TMPDIR/curl.header")" "Authorization: Bearer $(value_of "$d" MONITOR_TOKEN)"
printf 'Authorization: Bearer %s\n' "$(value_of "$d" MONITOR_TOKEN)" > "$d/etc/state/health.header"
mkdir -p "$d/etc/state/pending-mails"; echo "machine smtp.gmail.com login shop@gmail.com password abcd efgh" > "$d/etc/state/pending-mails/1-2-3.netrc"
printf '%s\n%s\n' "$PASS" "$PASS" | EDGE_CA=$TMPDIR/edge-ca exported "$d" export "$o6" > /dev/null
u=$(mktemp -d); tar -C "$u" -xf "$(archive_in "$o6")"; for member in state releases release-keys backup; do mkdir "$u/$member"; tar -C "$u/$member" -xf "$u/$member.tar"; rm "$u/$member.tar"; done
found='' slots=0
while IFS='=' read -r name secret; do
  [[ "$name" =~ (_KEY|_SECRET|_PASSPHRASE|_PASSWORD|_TOKEN)$ && -n "$secret" ]] || continue
  slots=$((slots + 1)); ! grep -rqF -e "$secret" "$u" || found+="$name "
done < "$d/etc/install.env"
((slots >= 8)); check "  every key among the values looked for ($slots)" $? 0 "" ""
check "    none in a member carried plain" 0 0 "[$found$(grep -rlF -e 'abcd efgh' "$u")]" "[]"
rm -rf "$u"
# An export cut short (the computer switched off mid-copy) leaves its hold: given back at the next start or tick, but
# never while the export that took it still runs.
d=$(installed); twes "$d" hold on >/dev/null; printf '%s %s\n' "$(cat /proc/sys/kernel/random/boot_id)" "$$" > "$d/etc/state/export-hold"
check "export cut short: a hold whose export still runs is kept" 0 0 "$(twes "$d" status)" "held:     for a restore"
pid=$(bash -c 'echo $$'); printf '%s %s\n' "$(cat /proc/sys/kernel/random/boot_id)" "$pid" > "$d/etc/state/export-hold"
out=$(twes "$d" status); check "  one whose export is gone given back" 0 0 "[$( [[ "$out" == *"held:"* || -f "$d/etc/state/hold" ]] && echo held)]" "[]"
check "  and said" 0 0 "$out" "hold given back: the export that took it was cut short"
twes "$d" hold on >/dev/null; echo "another-boot 1" > "$d/etc/state/export-hold"
out=$(twes "$d" start); code=$?; check "  one from before the computer started again given back, the start goes on" $code 0 "[$( [[ -f "$d/etc/state/hold" ]] && echo held)]$out" "[]"
d=$(installed); o=$(mktemp -d)
out=$(printf 'too short\ntoo short\n' | exported "$d" export "$o"); check "export: a short passphrase refused" $? 1 "$out" "a passphrase of 12 characters at least: nothing exported"
out=$(printf '%s\n%s\n' "$PASS" "another passphrase" | exported "$d" export "$o"); check "  two passphrases differing refused" $? 1 "$out" "the two passphrases differ"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | BACKUP_LABEL='' twes "$d" export "$o"); check "  no final backup, nothing exported" $? 1 "$out" "the final backup was not made: nothing exported"
check "  the hold given back, nothing left in the folder" 0 0 "[$( [[ -f "$d/etc/state/hold" ]] && echo held)$(ls -A "$o")]" "[]"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | BACKUP_TAR_FAILS=1 exported "$d" export "$o"); check "  a backup folder unread refused" $? 1 "$out" "the backup folder could not be read (tar exited 1): nothing exported"
check "  and leaves no part behind" 0 0 "[$( [[ -f "$d/etc/state/hold" ]] && echo held)$(ls -A "$o")]" "[]"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | INVENTORY_EXIT=1 exported "$d" export "$o"); check "  a database that cannot be counted refused" $? 1 "$out" "could not be counted (app:fiscal:inventory exited 1)"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | SEAL_FAILS=ca.tar.gpg EDGE_CA=$TMPDIR/edge-ca exported "$d" export "$o"); check "  an authority gpg could not seal refused" $? 1 "$out" "gpg could not seal the authority: nothing exported"
check "  its plain copy gone from TMPDIR, nothing left in the folder" 0 0 "[$(compgen -G "$TMPDIR/twes-export-ca.*")$(ls -A "$o")]" "[]"
for late in .tar.part .sha256; do # the drive refusing the archive, or its last bytes
  o3=$(mktemp -d); out=$(printf '%s\n%s\n' "$PASS" "$PASS" | SYNC_FAILS=$late exported "$d" export "$o3" 2>&1)
  check "  a drive that does not take the archive's bytes ($late): refused" $? 1 "$out" "the archive could not be written whole to $o3"
  check "    nothing there that looks like one, never said exported" 0 0 "[$(ls -A "$o3")$(grep -c 'exported to' <<<"$out")]" "[0]"
done
: > "$TMPDIR/sync.calls"; o3=$(mktemp -d); printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o3" > /dev/null 2>&1
check "  on the drive before it is named, then its name" 0 0 "$(sed "s|$o3|O|g; s|twes-export-[^ ]*\.tar|A|g" "$TMPDIR/sync.calls" | tr '\n' '|')" "O/A.part|O/A.sha256 O|"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o/none"); check "  a folder that is not there refused" $? 1 "$out" "is not a folder this account can write"
twes "$d" hold on >/dev/null; out=$(printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o"); check "  on hold refused" $? 1 "$out" "no export until twes hold off"
twes "$d" hold off >/dev/null
# A cut update's record would travel in state.tar, and the new computer's first start would take it back to a backup of
# this one's.
echo "$NEW $(git -C "$d/twes-in" rev-parse HEAD) $LABEL" > "$d/etc/state/update-in-progress"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o"); check "  an update cut short refused" $? 1 "$out" "an update was cut short here, which twes start takes back first: no export"
rm "$d/etc/state/update-in-progress"; sed -i 's/^APP_MFA_KEY=.*/APP_MFA_KEY=/' "$d/etc/install.env"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | exported "$d" export "$o"); check "  no APP_MFA_KEY refused" $? 1 "$out" "the values hold no APP_MFA_KEY"
check "  none of them wrote anything" 0 0 "[$(ls -A "$o")]" "[]"
out=$(twes "$d" export); check "  no folder named: its usage" $? 2 "$out" "export <folder> [--with-images]"
out=$(twes "$d" export "$o" --with-everything); check "  an unknown option: its usage" $? 2 "$out" "verify-export <archive>"

# twes escrow: the keys sealed apart from this computer, proved by opening the copy, and asked for until one is.
escrow_in() { compgen -G "$1/twes-escrow-*.gpg" | head -n 1; }
d=$(ESCROW_UNTOLD=1 installed); o=$(mktemp -d)
check "escrow: never made, status says so" 0 0 "$(twes "$d" status)" "escrow:   no copy of the keys proved: without one a lost computer's backups open for nobody (twes escrow <folder>)"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | twes "$d" escrow "$o"); check "escrow: written, and what is left to do said" $? 0 "$out" "twes escrow verify"
e=$(escrow_in "$o"); f=$(mktemp -d)/v; unsealed "$e" "$f"
check "  the values as they are, whole" 0 0 "$(cmp "$f" "$d/etc/install.env" 2>&1 && echo same)" same
check "  readable by its owner alone, and alone in the folder" 0 0 "$(stat -c %a "$e") $(ls -A "$o" | wc -l)" "600 1"
check "  no key plain in it" 0 0 "[$(grep -acF "$(value_of "$d" BACKUP_DATABASE_PASSPHRASE)" "$e")]" "[0]"
check "  written is not proved" 0 0 "$(twes "$d" status)" "escrow:   no copy of the keys proved"
out=$(printf 'not the passphrase\n' | twes "$d" escrow verify "$e"); check "  a wrong passphrase refused" $? 1 "$out" "the passphrase does not open"
out=$(printf '%s\n' "$PASS" | twes "$d" escrow verify "$e"); check "escrow verify: opened, every key this shop's" $? 0 "$out" "opens, and holds the"
check "  and no value printed" 0 0 "[$(grep -cF -e "$(value_of "$d" BACKUP_DATABASE_PASSPHRASE)" -e "$(value_of "$d" APP_MFA_KEY)" <<<"$out")]" "[0]"
check "  status says since when" 0 0 "$(twes "$d" status)" "escrow:   proved on 2026-10-21"
out=$(twes "$d" tick); check "  the tick asks nothing more" $? 0 "[$(all_mailed | grep -c 'twes escrow')]" "[0]"
first=$(value_of "$d" BACKUP_FILES_PASSPHRASE)
sed -i 's/^BACKUP_FILES_PASSPHRASE=.*/BACKUP_FILES_PASSPHRASE=another/' "$d/etc/install.env"
check "  a key changed since: status says it no longer counts" 0 0 "$(twes "$d" status)" "escrow:   the keys changed since the copy proved on 2026-10-21"
out=$(printf '%s\n' "$PASS" | twes "$d" escrow verify "$e"); check "  that copy refused, the key named and not its value" $? 1 "$out" "does not hold this shop's keys any more: BACKUP_FILES_PASSPHRASE. Make another"
sed -i "s/^BACKUP_FILES_PASSPHRASE=.*/BACKUP_FILES_PASSPHRASE=$first/; "'s/^BACKUP_S3_BUCKET=.*/BACKUP_S3_BUCKET=elsewhere/' "$d/etc/install.env"
out=$(printf '%s\n' "$PASS" | twes "$d" escrow verify "$e"); check "  the bucket the copies are in counts as one" $? 1 "$out" "BACKUP_S3_BUCKET"
f3=$(mktemp -d); out=$(printf '%s\n%s\n' "$PASS" "$PASS" | SYNC_FAILS=$f3 twes "$d" escrow "$f3" 2>&1); check "  a drive that does not take it: refused" $? 1 "$out" "the sealed keys could not be written whole"
echo "not sealed" > "$o/other.gpg"; out=$(printf '%s\n' "$PASS" | twes "$d" escrow verify "$o/other.gpg"); check "  another file refused" $? 1 "$out" "does not open"
out=$(twes "$d" escrow verify "$o/none.gpg" < /dev/null); check "  a file that is not there refused" $? 1 "$out" "no such file"
out=$(printf 'short\nshort\n' | twes "$d" escrow "$o"); check "escrow: a short passphrase refused" $? 1 "$out" "a passphrase of 12 characters at least"
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | twes "$d" escrow "$o/none"); check "  a folder that is not there refused" $? 1 "$out" "is not a folder this account can write"
f2=$(mktemp -d)
out=$(printf '%s\n%s\n' "$PASS" "$PASS" | SEAL_FAILS=twes-escrow twes "$d" escrow "$f2"); check "  gpg failing leaves nothing behind" $? 1 "[$(ls -A "$f2")]" "[]"
check "    and says so" 0 0 "$out" "gpg could not seal the keys: nothing written"
# The reminder: at the first tick, then once a week, until a copy is proved.
d=$(ESCROW_UNTOLD=1 installed); twes "$d" tick > /dev/null
check "the tick asks for an escrow" 0 0 "$(all_mailed)" "twes escrow"
twes "$d" tick > /dev/null; check "  once" 0 0 "[$(all_mailed | grep -c 'twes escrow')]" "[0]"
AT=$((NOON + 6 * 86400)) twes "$d" tick > /dev/null; check "  not again within the week" 0 0 "[$(all_mailed | grep -c 'twes escrow')]" "[0]"
AT=$((NOON + 7 * 86400)) twes "$d" tick > /dev/null; check "  again a week later" 0 0 "$(all_mailed)" "twes escrow"

# twes reset: counted, held, an export kept aside and read back, then emptied in place (nothing fiscal) or its volumes
# removed (issued documents, only knowingly), the backups moved aside, a new stanza and a first backup, the operator again.
FISCAL='fiscal-records=12 fiscal-companies=1 companies=2' SENTENCE='erase 12 fiscal records in 1 of 2 companies of twes-in'
ALL_VOLUMES='twes-in_postgres-data twes-in_api-files twes-in_api-share twes-in_pgbackrest-spool twes-in_backup-dump twes-in_edge-data twes-in_edge-config twes-in_backup-local twes-in_backup-outcome'
resetting() { # shop folder, then reset's arguments: over the backups' folder $tree, its backups made if none are there
  mkdir -p "$tree/pgbackrest" "$tree/restic"; [[ -f "$tree/pgbackrest/archive" ]] || echo wal > "$tree/pgbackrest/archive"
  echo id > "$tree/twes-in-backups.id"; rm -f "$TMPDIR/emptied" "$TMPDIR/volumes.removed"
  BACKUP_TREE=$tree BACKUP_LABEL=${BACKUP_LABEL-$LABEL} VOLUMES=$ALL_VOLUMES twes "$@"
}
steps() { deployed | tr '|' '\n' | sed -n 's/.*\(before-update\|app:platform:reset\|--compose down\|restore sh\|--again\|app:seed\|twes-backup init\).*/\1/p' | tr '\n' ' '; }
held() { [[ -f "$1/etc/state/hold" ]] && echo held; }
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\nnew password\nnew password\n%s\n%s\n' "$PASS" "$PASS" | resetting "$d" reset)
check "reset, nothing fiscal: a new installation" $? 0 "$out" "reset: twes-in is a new installation, its operator op@shop.test"
check "  exported and read back, emptied in place, stopped, backups aside, started, operator, stanza, first backup, in that order" 0 0 "$(steps)" \
  "before-update app:platform:reset --compose down restore sh --again app:seed twes-backup init before-update "
check "  the record of what was emptied said alone" 0 0 "$out" 'reset: emptied in place {"scope":"installation"'
check "  the export read back before anything went" 0 0 "$out" "reset: the export kept aside reads back whole: $d/etc/kept-aside/twes-export-"
check "  emptied by app:platform:reset, the name typed back to it" 0 0 "$(tr '\n' '|' < "$TMPDIR/emptied")" "app:platform:reset --force --installation=twes-in --by=$(id -un) --json|twes-in|"
check "  no volume removed" 0 0 "[$(cat "$TMPDIR/volumes.removed" 2>/dev/null)]" "[]"
check "  the backups moved aside in their folder, never deleted" 0 0 "$(cat "$tree/before-reset-20261021-123000/pgbackrest/archive")[$(ls "$tree" | tr '\n' ' ')]" "wal[before-reset-20261021-123000 twes-in-backups.id ]"
check "  the operator made again with the password typed" 0 0 "$(tr '\n' '|' < "$TMPDIR/seeded")" "--operator-email=op@shop.test --operator-password-stdin --without-company|new password|"
check "  the hold given back" 0 0 "[$(held "$d")]" "[]"
a=$(compgen -G "$d/etc/kept-aside/twes-export-*.tar" | head -n 1)
check "  the record inside the export" 0 0 "$(tar -xOf "$a" reset-record.json)" "{\"scope\":\"installation\",\"mode\":\"in-place\",\"installation\":\"twes-in\",\"by\":\"$(id -un)\",\"at\":\"2026-10-21T12:30:00Z\",\"companies\":1,\"fiscalCompanies\":0,\"fiscalRecords\":0,\"backupsAside\":\"before-reset-20261021-123000\",\"volumesRemoved\":[]}"
check "  and as two lines outside the volumes, begun and done" 0 0 "$(cut -d' ' -f2 "$d/etc/resets.log" | tr '\n' ' ')$(grep -c '"mode":"in-place"' "$d/etc/resets.log")" "began done 2"
out=$(printf '%s\n' "$PASS" | twes "$d" verify-export "$a"); check "  the export verifies, its record a member the MANIFEST names" $? 0 "$out" "7 members as sealed"
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\nnew password\nnew password\n%s\n%s\n' "$PASS" "$PASS" | SYNC_FAILS=.tar.part resetting "$d" reset 2>&1); check "reset: an export the disk did not take: refused" $? 1 "$out" "nothing exported"
check "  nothing emptied nor moved, the hold given back" 0 0 "[$(steps)$(ls "$tree" | tr '\n' ' ')$(held "$d")]" "[before-update pgbackrest restic twes-in-backups.id ]"
d=$(installed); tree=$(mktemp -d)
out=$(SUMMARY=$FISCAL resetting "$d" reset < /dev/null); check "reset: issued documents refused without --with-issued-documents" $? 1 "$out" "the installation holds 12 fiscal records in 1 of 2 companies"
check "  nothing done, no export, no hold" 0 0 "[$(steps)$(ls -A "$d/etc/kept-aside")$(held "$d")]" "[]"
out=$(printf 'twes-in\nerase them all\n' | SUMMARY=$FISCAL resetting "$d" reset --with-issued-documents); check "  the counts typed wrong refused" $? 1 "$out" "the sentence typed was not « $SENTENCE »: nothing reset"
check "  nothing done" 0 0 "[$(steps)$(ls -A "$d/etc/kept-aside")$(held "$d")]" "[]"
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\n%s\nnew password\nnew password\n%s\n%s\n' "$SENTENCE" "$PASS" "$PASS" | SUMMARY=$FISCAL resetting "$d" reset --with-issued-documents)
check "reset --with-issued-documents, the counts typed: a new installation" $? 0 "$out" "reset: twes-in is a new installation"
check "  never emptied in place: its volumes removed after the export and the backups aside" 0 0 "$(steps)" "before-update --compose down restore sh --again app:seed twes-backup init before-update "
check "  the database, files, share, spool and dump volumes, nothing else" 0 0 "$(tr '\n' ' ' < "$TMPDIR/volumes.removed")" "twes-in_postgres-data twes-in_api-files twes-in_api-share twes-in_pgbackrest-spool twes-in_backup-dump "
check "  the edge's authority and the backups' folder kept" 0 0 "[$(grep -cE 'edge|backup-local|backup-outcome' "$TMPDIR/volumes.removed")]" "[0]"
check "  no app:platform:reset" 0 0 "[$(cat "$TMPDIR/emptied" 2>/dev/null)]" "[]"
check "  the record names them" 0 0 "$(tar -xOf "$(compgen -G "$d/etc/kept-aside/twes-export-*.tar" | head -n 1)" reset-record.json)" "\"mode\":\"volumes\",\"installation\":\"twes-in\",\"by\":\"$(id -un)\",\"at\":\"2026-10-21T12:30:00Z\",\"companies\":2,\"fiscalCompanies\":1,\"fiscalRecords\":12,\"backupsAside\":\"before-reset-20261021-123000\",\"volumesRemoved\":[\"postgres-data\",\"api-files\",\"api-share\",\"pgbackrest-spool\",\"backup-dump\"]"
d=$(installed); tree=$(mktemp -d)
out=$(printf 'twes\n' | resetting "$d" reset); check "reset: another name typed refused" $? 1 "$out" "the name typed is not twes-in: nothing reset"
out=$(printf 'twes-in\nnobody\n' | resetting "$d" reset); check "  an operator address that is none refused" $? 1 "$out" "not a mail address"
out=$(printf 'twes-in\nop@shop.test\none\ntwo\n' | resetting "$d" reset); check "  two passwords differing refused" $? 1 "$out" "the two passwords differ: nothing reset"
check "  none of them did anything" 0 0 "[$(steps)$(ls -A "$d/etc/kept-aside")$(held "$d")]" "[]"
out=$(printf 'twes-in\nop@shop.test\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | resetting "$d" reset); check "  the operator's address asked when none is known" $? 0 "$(tr '\n' '|' < "$TMPDIR/seeded")" "--operator-email=op@shop.test"
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | BACKUP_LABEL='' resetting "$d" reset); check "  an export that fails stops it before anything went" $? 1 "$out" "the final backup was not made"
check "  the hold given back, nothing stopped" 0 0 "[$(held "$d")$(steps | grep -o down)]" "[]"
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | OPEN_FAILS=1 resetting "$d" reset); check "  an export that does not read back stops it before anything went" $? 1 "$out" "the passphrase does not open the MANIFEST"
check "  the hold given back, nothing emptied or stopped, nothing logged" 0 0 "[$(held "$d")$(steps | grep -oE 'down|app:platform:reset')$(cat "$d/etc/resets.log" 2>/dev/null)]" "[]"
twes "$d" hold on > /dev/null
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | resetting "$d" reset); check "  on hold refused" $? 1 "$out" "no reset until twes hold off"
twes "$d" hold off > /dev/null
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | INIT_EXIT=1 resetting "$d" reset); check "  cut after it began: refused, said" $? 1 "$out" "the reset stopped after it began: the installation stays held"
check "  the hold kept, its log begun and never done" 0 0 "[$(held "$d")]$(cut -d' ' -f2 "$d/etc/resets.log" | tr '\n' ' ')" "[held]began "
# Killed before it changed anything, it gives its hold back as an export does; once it began, it keeps it and names its
# way back, which twes import takes on this same computer.
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | KILL_AT='exec -T backup flock' resetting "$d" reset)
check "reset killed during its export: held as it dies" 0 0 "[$(held "$d")]" "[held]"
out=$(twes "$d" start); check "  the next start gives the hold back and goes on" $? 0 "$out" "hold given back"
check "    started" 0 0 "[$(held "$d")]$(deployed)" "--again"
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d); sed -i -e "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$tree|" "$d/etc/install.env"; echo id > "$tree/twes-in-backups.id"
out=$(printf 'twes-in\n%s\npw\npw\n%s\n%s\n' "$SENTENCE" "$PASS" "$PASS" | SUMMARY=$FISCAL KILL_AT='twes-backup init' resetting "$d" reset --with-issued-documents)
a=$(compgen -G "$d/etc/kept-aside/twes-export-*.tar" | head -n 1)
out=$(twes "$d" start); check "reset killed once it began: its start refused, naming what takes it back" $? 1 "$out" "a reset began here and has not ended: if it was cut short, twes import $a takes the installation back as it was"
out=$(twes "$d" hold off); check "  hold off refused the same" $? 1 "$out" "twes import $a"
out=$(twes "$d" tick); check "  a tick says it and does nothing" $? 0 "$out" "twes import $a"
out=$(twes "$d" status); check "  and status" $? 0 "$out" "held:     a reset began here and has not ended"
# The backups' drive unplugged under it: their folder made anew on the computer's own disk would hold none of them, and the
# reset would say they were moved aside.
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d); sed -i -e "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$tree|" "$d/etc/install.env"; echo id > "$tree/twes-in-backups.id"
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | COMPOSE_MOVES=$tree resetting "$d" reset); check "  its backups' drive unplugged before they are moved: refused, held" $? 1 "$out" "refused — the backups' folder $tree is not there"
check "    nothing made in its place" 0 0 "[$([[ -e "$tree" ]] && echo made)$(held "$d")]" "[held]"
d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d)
out=$(printf 'twes-in\npw\npw\n%s\n%s\n' "$PASS" "$PASS" | EMPTY_EXIT=3 resetting "$d" reset); check "  app:platform:reset refusing stops it, held" $? 1 "$out" "app:platform:reset did not empty the installation"
check "  its own answer shown" 0 0 "$out" "[ERROR] Nothing emptied."
check "  nothing stopped after it" 0 0 "[$(held "$d")$(steps | grep -o down)]" "[held]"
out=$(twes "$d" reset --everything); check "  an unknown option: its usage" $? 2 "$out" "reset [--with-issued-documents]"

# twes import: on a computer with none, the installation an export carries, at its release, restored and checked.
exporting() { # shop folder, then export's arguments: over a backups' folder of its own, the authority, the label
  local t; t=$(mktemp -d); mkdir -p "$t/pgbackrest"; echo wal > "$t/pgbackrest/archive"
  printf '%s\n%s\n' "$PASS" "$PASS" | BACKUP_TREE=$t BACKUP_LABEL=$LABEL EDGE_CA=$TMPDIR/edge-ca twes "$@" > /dev/null
}
half_written() { : > "$1/infra/postgres/Dockerfile"; touch "$1/.git/index.lock"; } # a checkout cut as git wrote a file: the file empty, git's lock kept
importing() { # a clone, then import's arguments: into the backups' folder $into and the edge's data $edge
  rm -f "$TMPDIR/restored" "$TMPDIR/docker.loaded" "$TMPDIR/docker.pulled" "$TMPDIR/lost.recorded"
  BACKUP_TREE=$into EDGE_DIR=$edge twes "$@"
}
imported_nothing() { [[ -f "$1/etc/install.env" || -d "$1/etc/release-keys" || -d "$1/etc/releases" ]] && echo written; }
src=$(installed); o=$(mktemp -d); exporting "$src" export "$o"; a=$(archive_in "$o")
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "import: the installation set up on a computer with none" $? 0 "$out" "imported: $OLD, fiscal-records=0 fiscal-companies=0 companies=1, the chains verified and the data checked"
check "  its values, those of the computer it left" 0 0 "$(cmp "$src/etc/install.env" "$n/etc/install.env" && stat -c %a "$n/etc/install.env")" "600"
check "  at that release, its keys pinned as the other computer pinned them" 0 0 "$(at_tag "$n")[$(diff -r --exclude='S.*' "$src/etc/release-keys" "$n/etc/release-keys" > /dev/null && echo same)]" "$OLD[same]"
check "  the backups in their folder, the authority in the edge's" 0 0 "$(cat "$into/pgbackrest/archive")$(cat "$edge/pki/authorities/local/root.crt")" "walroot"
check "  the database to the archive's backup, then the files" 0 0 "$(tr '\n' '|' < "$TMPDIR/restored")" "--set=$LABEL --type=immediate --target-action=promote --delta restore|run --rm --no-deps restore twes-backup restore-files $LABEL before-update"
check "  backups and authority put back, restored, started, then checked, in that order" 0 0 "$(deployed | tr '|' '\n' | sed -n 's/.*\(restore sh\|entrypoint sh edge\|pgbackrest\|restore-files\|--again\|verify-chain\|app:data:check\|--summary\).*/\1/p' | tr '\n' ' ')" \
  "restore sh entrypoint sh edge pgbackrest restore-files --again verify-chain app:data:check --summary "
check "  the release's three images from the registry, the archive holding none" 0 0 "$(wc -l < "$TMPDIR/docker.pulled")" "3"
check "  what is left by hand listed, the other computer first" 0 0 "$out" "1. Switch the other computer's installation off for good"
check "  written down" 0 0 "$(cat "$n/etc/state/imports")" "imported $OLD from $(uname -n) $(basename "$a")"
check "  not held" 0 0 "[$( [[ -f "$n/etc/state/hold" ]] && echo held)]" "[]"
# An archive an earlier release made is restored by that release's own image, which knows no restore-files.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | NO_RESTORE_FILES=1 importing "$n" import "$a"); check "  a release from before restore-files: its files by restic's own latest" $? 0 "$(cat "$TMPDIR/restored")" "restore restic restore latest --tag before-update --host twes"
# Whatever a tick comes to note, somebody decides whether it is this computer's or the shop's: a mark named by neither
# list would travel with the archive unnoticed.
shop_knows=' address-told escrow-verified failed-releases lan-host last-update operator pending-alerts public-door release-waiting yearly-copied '
ticks_own=$(sed -n '/^ticks_own=(/,/)/p' "$HERE/onprem/lib/import.sh" | tr -d "'()" | sed 's/^ticks_own=//' | tr '\n' ' ')
noted=$(cd "$HERE/.." && grep -ohE '\bnote "?[a-z]+-[a-z-]+' scripts/onprem/twes scripts/onprem/lib/*.sh | sed -E 's/note "?//' | sort -u)
unnamed=$(for mark in $noted; do [[ " $ticks_own $shop_knows " == *" $mark "* || ( "$mark" == *- && " $ticks_own " == *" $mark* "* ) ]] || echo "$mark"; done)
check "every mark a tick notes is said to be its computer's or the shop's" 0 0 "[$unnamed]" "[]"
(($(wc -w <<<"$noted") >= 25)); check "  read from the code" $? 0 "$noted" ""
# What the other computer's ticks had noted of itself (an unhealthy episode open, steps late since a time, what it told
# that day) is its own: read here, it would keep this computer's first alerts silent or raise one it did not earn.
src_noted=$(installed); on=$(mktemp -d); echo queue > "$src_noted/etc/state/unhealthy"
echo 20000 > "$src_noted/etc/state/backup-late-copy"; echo $((NOON - 30 * 86400)) > "$src_noted/etc/state/due-ahead"
for mark in backup-stopped folder-told offsite-told; do echo 2026-10-21 > "$src_noted/etc/state/$mark"; done
for mark in last-tick woke-at clock-off clock-unread health.json self-restarts units-told checkout-told escrow-told yearly-told sign-in-failures releases-read releases-unread public-told public-wrong; do echo "$NOON" > "$src_noted/etc/state/$mark"; done
echo v2026.10.01.0 > "$src_noted/etc/state/refused-releases"
exporting "$src_noted" export "$on"; an=$(archive_in "$on")
nn=$(bare "$src_noted/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | importing "$nn" import "$an"); check "import: a computer whose ticks had noted much" $? 0 "$out" "imported: $OLD"
left=$(cd "$nn/etc/state" && compgen -G '*' | grep -xE 'unhealthy|backup-(late-.*|stopped)|due-ahead|(folder|offsite|units|checkout|escrow|yearly)-told|last-tick|woke-at|clock-(off|unread)|self-restarts|sign-in-failures|releases-(read|unread)|public-(told|wrong)' | tr '\n' ' ')
check "  nothing it had noted of itself comes along" 0 0 "[$left]" "[]"
check "  what it knew of the releases does" 0 0 "$(cat "$nn/etc/state/refused-releases")" "v2026.10.01.0"
check "  nor its start, this computer's own" 0 0 "$(cat "$nn/etc/state/started-at")" "$NOON"
out=$(AT=$((NOON + 900)) ALL_BAD=1 OUTCOMES="due-age -60 ran\n" LATE="copy 999999999 14400\n" twes "$nn" tick)
check "  unhealthy at its first tick: told, whatever was open there" $? 0 "$(told)" "installation.unhealthy check=queue"
[[ "$(told)" != *backup_stopped* ]]; check "  no backup called late, nor the schedule silent, for the time the other computer counted" $? 0 "$(told)" ""
check "  and says no copy leaves this computer, told on the other that day" 0 0 "$(subjects)" "Aucune copie des sauvegardes hors de cet ordinateur"
d=$(installed); echo 'LAN_HOST=192.168.1.99' >> "$d/etc/install.env"; of=$(mktemp -d); exporting "$d" export "$of"
n=$(bare "$d/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | importing "$n" import "$(archive_in "$of")"); check "  the other computer's fixed address not kept: this one's own" $? 0 "$(cat "$n/etc/state/lan-host")[$(value_of "$n" LAN_HOST)]" "192.168.1.20[]"
check "    said, with what to do" 0 0 "$out" "The other computer's fixed address was not kept"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d); out=$(printf 'not it\n' | importing "$n" import "$a"); check "  a wrong passphrase refused" $? 1 "$out" "the passphrase does not open the MANIFEST"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
cp "$a" "$o/forged.tar"; repacked "$o/forged.tar" 'sed -i "s/^postgres-major 18$/postgres-major 17/" MANIFEST'
n=$(bare "$src/twes-in"); out=$(printf '%s\n' "$PASS" | importing "$n" import "$o/forged.tar"); check "  a MANIFEST changed without the passphrase refused" $? 1 "$out" "the MANIFEST was changed after it was sealed"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
d=$(installed); o2=$(mktemp -d); PG_MAJOR=17 exporting "$d" export "$o2"
n=$(bare "$d/twes-in"); out=$(printf '%s\n' "$PASS" | importing "$n" import "$(archive_in "$o2")"); check "  another PostgreSQL major than the release's refused" $? 1 "$out" "the archive's database is PostgreSQL 17, and $OLD runs PostgreSQL 18"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
d=$(installed); git -C "$d/twes-in" checkout -q --detach "$NEW"; echo "t deployed $(git -C "$d/twes-in" rev-parse HEAD) release" >> "$d/etc/releases/history"
o3=$(mktemp -d); exporting "$d" export "$o3"
n=$(bare "$d/twes-in"); git -C "$n/twes-in" checkout -q --detach "$OLD"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$(archive_in "$o3")"); check "  a release newer than this checkout refused" $? 1 "$out" "the archive comes from $NEW, newer than this checkout ($OLD)"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
n=$(bare "$src/twes-in"); out=$(printf '%s\n' "$PASS" | PULL_EXIT=1 importing "$n" import "$a"); check "  no images in the archive and no registry refused" $? 1 "$out" "neither the archive nor the registry gave"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
n=$(bare "$src/twes-in"); git -C "$n/twes-in" tag -d "$OLD" > /dev/null; git -C "$n/twes-in" remote set-url origin "$TMPDIR/no-such-origin"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "  a release this checkout does not hold, with no network, refused" $? 1 "$out" "the archive comes from $OLD, which this checkout does not hold"
check "  said the releases could not be read" 0 0 "$out" "the releases could not be read (no network?)"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
d=$(installed); o4=$(mktemp -d); EXPORT_FOLDER=$o4 exporting "$d" export "$o4" --with-images
n=$(bare "$d/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | PULL_EXIT=1 importing "$n" import "$(archive_in "$o4")"); check "  the archive's images loaded when the registry does not answer" $? 0 "$(tar -xOf "$TMPDIR/docker.loaded" index.json | tr '\n' '|')[$(cat "$TMPDIR/docker.pulled" 2>/dev/null)]" "gotenberg/gotenberg sha256:dd|[]"
# An archive an earlier release made: its images carry no name, so nothing here answers to them once loaded.
unnamed=$(archive_in "$o4"); u=$(mktemp -d); printf -- '- sha256:%064d\n' 0 0 0 > "$u/index.json"; tar -C "$u" -cf "$u/images.tar" index.json
repacked "$unnamed" "cp '$u/images.tar' images.tar; sed -i \"s/^sha256 .* images.tar\$/sha256 \$(sha256sum images.tar | cut -d' ' -f1) images.tar/\" MANIFEST; rm MANIFEST.gpg; sealed MANIFEST MANIFEST.gpg"
n=$(bare "$d/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | PULL_EXIT=1 importing "$n" import "$unnamed"); check "  its images loaded under no name and no registry: refused before anything is written" $? 1 "$out" "neither the archive nor the registry gave ghcr.io"
check "    nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
n=$(bare "$d/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | importing "$n" import "$unnamed"); check "    with the registry: fetched, and imported" $? 0 "$out" "imported: $OLD"
rm -rf "$u"
out=$(printf '%s\n' "$PASS" | importing "$src" import "$a"); check "  a computer already running an installation refused" $? 1 "$out" "an installation runs here"
n=$(bare "$src/twes-in"); out=$(printf '%s\n' "$PASS" | VOLUMES=twes-in_postgres-data importing "$n" import "$a"); check "  a computer holding a database without its values refused" $? 1 "$out" "this computer holds a twes-in database already"
[[ ! -e "$n/etc/install.env" ]]; check "    nothing written" $? 0 "" ""
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | SUMMARY='fiscal-records=0 fiscal-companies=0 companies=2' importing "$n" import "$a"); check "  counts other than the archive's: held, said" $? 1 "$out" "imported, but the database holds fiscal-records=0 fiscal-companies=0 companies=2, the archive fiscal-records=0 fiscal-companies=0 companies=1"
check "  held" 0 0 "[$( [[ -f "$n/etc/state/hold" ]] && echo held)]" "[held]"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | CHAIN_EXIT=1 importing "$n" import "$a"); check "  chains that do not verify: held, said" $? 1 "$out" "imported, but the issued documents' chains do not verify"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | DATA_EXIT=1 importing "$n" import "$a"); check "  a data check that finds something: held, said" $? 1 "$out" "imported, but the data check found something: the installation is held until it is understood (twes hold off then); the other computer still has it all"
GONE='files.stored  company 01a1-02  2 file rows whose bytes are gone\n\n [ERROR] Found: 1.\n'
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | DATA_EXIT=1 DATA_SAYS=$GONE importing "$n" import "$a"); check "  stored files the shop knew were lost: imported" $? 0 "$out" "imported: $OLD"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | UNRECORDED=1 DATA_EXIT=1 DATA_SAYS=$GONE importing "$n" import "$a"); check "  ones it did not: held" $? 1 "$out" "imported, but the data check found something"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d); mkdir -p "$n/etc/state/imports"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "  a line of its log that cannot be written: imported all the same, saying so" $? 0 "$out" "$n/etc/state/imports could not be written"
# Cut short once it began writing: held, so no tick, update or start acts on half an installation, and taken again
# from the start by the same command.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | RESTORE_EXIT=1 importing "$n" import "$a"); check "  a restore that fails: held, said how to go on" $? 1 "$out" "the database could not be restored from the backup $LABEL: the installation is held, half set up; twes import $a again takes it from the start"
check "  held" 0 0 "[$( [[ -f "$n/etc/state/hold" ]] && echo held)]" "[held]"
out=$(twes "$n" start); check "  its start refused meanwhile" $? 1 "$out" "an import was cut short here"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "  the same import again: done" $? 0 "$out" "imported: $OLD"
check "  no longer held" 0 0 "[$( [[ -f "$n/etc/state/hold" || -f "$n/etc/state/import-in-progress" ]] && echo held)]" "[]"
# Cut while a git of its own held the checkout's lock (killed, or the computer switched off): the lock stays behind,
# and the same import, the only writer of a held checkout, takes it again over it.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | RESTORE_EXIT=1 importing "$n" import "$a"); check "  cut once more" $? 1 "$out" "twes import $a again takes it from the start"
half_written "$n/twes-in"; rm "$n/twes-in/two" # which the older release does not have
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a" 2>&1); check "  a checkout half written by the cut: the same import again: done" $? 0 "$out" "imported: $OLD"
check "  saying the lock was removed" 0 0 "$out" "a checkout cut short left git's lock: removed"
check "  its files whole, the archive's release's" 0 0 "$(at_tag "$n")[$(git -C "$n/twes-in" status --porcelain)]" "$OLD[]"
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d); echo changed >> "$n/twes-in/infra/postgres/Dockerfile"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a" 2>&1); check "  a change made by hand before the first try: refused, kept" $? 1 "$out$(tail -n 1 "$n/twes-in/infra/postgres/Dockerfile")" "nothing importedchanged"
# Cut short, its start and hold off point back at the import: started half set up, the next import would restore over
# what it issued meanwhile.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
printf '%s\n' "$PASS" | RESTORE_EXIT=1 importing "$n" import "$a" > /dev/null 2>&1
out=$(twes "$n" start); check "  cut short, its start points at the import" $? 1 "$out" "an import was cut short here: twes import $a again takes it from the start"
out=$(twes "$n" hold off); check "  and hold off refused" $? 1 "$out" "an import was cut short here: twes import $a again takes it from the start"
check "  still held" 0 0 "[$( [[ -f "$n/etc/state/hold" ]] && echo held)]" "[held]"
out=$(twes "$n" tick); check "  its tick names the import" $? 0 "$out" "an import was cut short here: twes import $a again"
out=$(twes "$n" update); check "  its update refused naming the import" $? 1 "$out" "an import was cut short here: twes import $a again"
out=$(twes "$n" status); check "  its status names the import" $? 0 "$out" "held:     an import was cut short here: twes import $a again"
out=$(twes "$n" export "$(mktemp -d)" < /dev/null); check "  its export refused naming the import" $? 1 "$out" "an import was cut short here: twes import $a again"
# Cut inside its own start (the stack up, or back at boot): the retry stops every container before it restores, as
# docs/RUNBOOK.md « Restore a shop » does, never under a running database.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | AGAIN_EXIT=1 importing "$n" import "$a" 2>&1); check "  cut inside its start: held, said how to go on" $? 1 "$out" "twes import $a again takes it from the start"
: > "$TMPDIR/deploy.calls"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "  the same import again: done" $? 0 "$out" "imported: $OLD"
order=$(grep -oE -- '--compose (stop|run --rm --no-deps restore gosu postgres pgbackrest)' "$TMPDIR/deploy.calls" | sed 's/--compose //; s/run.*/restore/' | uniq | tr '\n' ' ')
check "  every container stopped before the database restored" 0 0 "[$order]" "[stop restore ]"
# A reset cut once it began is taken back by the export it kept aside, on the computer it was cut on: the backups moved
# back from where it put them, what it had begun beside them kept apart, never mixed with them, its folder and its values its own.
undo() { printf '%s\n' "$PASS" | EDGE_DIR=$edge BACKUP_TREE=$tree SUMMARY=$FISCAL twes "$@"; } # shop folder, then import's arguments
cut_reset() { # a shop whose reset is killed as it makes the call holding these words: its folder in $d, its archive in $a
  d=$(installed); echo op@shop.test > "$d/etc/state/operator"; tree=$(mktemp -d); edge=$(mktemp -d); rm -f "$TMPDIR/restored" "$TMPDIR/docker.pulled"
  sed -i -e "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$tree|" "$d/etc/install.env"; echo id > "$tree/twes-in-backups.id"
  printf 'twes-in\n%s\npw\npw\n%s\n%s\n' "$SENTENCE" "$PASS" "$PASS" | SUMMARY=$FISCAL KILL_AT=$1 resetting "$d" reset --with-issued-documents > /dev/null 2>&1
  a=$(compgen -G "$d/etc/kept-aside/twes-export-*.tar" | head -n 1)
}
cut_reset 'twes-backup init'
mkdir -p "$tree/pgbackrest" "$tree/restic"; echo new > "$tree/pgbackrest/archive"
o5=$(mktemp -d); other=$(installed); exporting "$other" export "$o5"
out=$(undo "$d" import "$(archive_in "$o5")"); check "a cut reset: another archive refused" $? 1 "$out" "only its own export takes back: twes import $a"
check "  nothing touched" 0 0 "$(cat "$tree/pgbackrest/archive")[$(held "$d")]" "new[held]"
out=$(IMAGES_HERE=1 PULL_EXIT=1 undo "$d" import "$a"); check "  its own takes it back, its images here and no network" $? 0 "$out" "the installation is back as it was before the reset"
check "  the backups back in place" 0 0 "$(cat "$tree/pgbackrest/archive")" "wal"
check "  what the reset had begun kept apart" 0 0 "$(cat "$tree/after-before-reset-20261021-123000/pgbackrest/archive")" "new"
check "  the database and the files restored from them" 0 0 "$(grep -c "set=$LABEL\|restore-files" "$TMPDIR/restored")" "2"
check "  its backups' folder still its own" 0 0 "$(value_of "$d" BACKUP_DIRECTORY)" "$tree"
check "  neither held nor marked" 0 0 "[$(held "$d")$(ls "$d/etc/state" | grep progress)]" "[]"
check "  written down beside the reset" 0 0 "$(cut -d' ' -f2 "$d/etc/resets.log" | tr '\n' ' ')" "began undone "
[[ "$out" != *"Switch the other computer"* ]]; check "  and no other computer spoken of" $? 0 "$out" ""
out=$(twes "$d" start); check "  it starts again as any other" $? 0 "$out" "running:"
out=$(undo "$d" import "$a"); check "  and the same archive is refused from then on" $? 1 "$out" "an installation runs here"
cut_reset '--compose down'
out=$(undo "$d" import "$a"); check "  cut before the backups were moved: left where they are" $? 0 "$(cat "$tree/pgbackrest/archive")[$(compgen -G "$tree/after-*")]" "wal[]"
cut_reset 'twes-backup init'; rm -rf "$tree"/before-reset-*
out=$(undo "$d" import "$a"); check "  the folder it moved them to gone: the archive's own" $? 0 "$(cat "$tree/pgbackrest/archive")" "wal"
cut_reset 'twes-backup init'
out=$(RESTORE_EXIT=1 undo "$d" import "$a"); check "  itself cut short: held, said how to go on" $? 1 "$out" "twes import $a again takes it from the start"
out=$(undo "$d" import "$a"); check "    taken again: done" $? 0 "$out$(cat "$tree/pgbackrest/archive")" "back as it was before the reset"
cut_reset 'twes-backup init'
out=$(DATA_EXIT=1 undo "$d" import "$a"); check "  a check that fails after it: the export to keep named, no other computer" $? 1 "$out" "the export kept aside has it all: keep $a until then"
[[ "$out" != *"other computer"* ]]; check "    (none spoken of)" $? 0 "$out" ""
cut_reset 'twes-backup init'
out=$(PULL_EXIT=1 undo "$d" import "$a"); check "  its images gone and no network: the network asked for, no other computer" $? 1 "$out" "the network here, then twes import again; nothing imported"
rm -f "$d/etc/resets.log"; mkdir "$d/etc/resets.log"
out=$(undo "$d" import "$a"); check "  a line of its log that cannot be written: taken back all the same, saying so" $? 0 "$out" "$d/etc/resets.log could not be written"
# The backups' drive not mounted again after the cut: Docker would make its folder on the computer's own disk, the
# archive's backups put there would name it the backups' own, and the drive's would never be found again.
cut_reset 'twes-backup init'; mv "$tree" "$tree.away"; restored=$(compgen -G "$tree.away/before-reset-*")
out=$(undo "$d" import "$a"); check "  the backups' drive unplugged: refused before anything is written" $? 1 "$out" "the backups' folder $tree is not there: plug its drive back in"
check "    still a reset to take back, its backups where it put them" 0 0 "$(ls "$d/etc/state" | grep progress)[$([[ -e "$tree" || -e "$TMPDIR/restored" ]] && echo touched)]$(cat "$restored/pgbackrest/archive")" "reset-in-progress[]wal"
mkdir "$tree"; out=$(undo "$d" import "$a"); check "    its empty mount point there: refused the same" $? 1 "$out" "is not the backups' folder"
check "      nothing put in it" 0 0 "[$(ls -A "$tree")]" "[]"
rmdir "$tree"; mv "$tree.away" "$tree.moved"; sed -i "s|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=$tree.moved|" "$d/etc/install.env"; tree=$tree.moved
out=$(undo "$d" import "$a"); check "    back under another path, named in the values: taken back from there" $? 0 "$out$(cat "$tree/pgbackrest/archive")" "back as it was before the reset"
check "      the values keeping that path, not the export's" 0 0 "$(value_of "$d" BACKUP_DIRECTORY)" "$tree"
cut_reset 'twes-backup init'
out=$(COMPOSE_MOVES="$tree" undo "$d" import "$a"); check "    unplugged while it works: cut before the backups are touched" $? 1 "$out" "the backups' folder $tree is not there"
check "      nothing made in its place, held" 0 0 "[$([[ -e "$tree" ]] && echo made)$(held "$d")]" "[held]"
mv "$tree.away" "$tree"; out=$(undo "$d" import "$a"); check "      plugged back in, taken again: done" $? 0 "$out$(cat "$tree/pgbackrest/archive")" "back as it was before the reset"
# A new computer whose address is another than the one the shop's phones saved tells them.
a=$(archive_in "$o")
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d)
out=$(printf '%s\n' "$PASS" | ADDRESS=192.168.1.77 importing "$n" import "$a"); check "import at another address: the phones' new one told" $? 0 "$(told)" "installation.address_moved from=192.168.1.20 to=192.168.1.77"
# A step after the first write failing on its own (a file where the releases' folder goes) says how to go on too.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d); mkdir -p "$n/etc"; touch "$n/etc/releases"
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a" 2>&1); check "  any step failing once it writes: held, said how to go on" $? 1 "$out" "half set up; twes import $a again takes it from the start"
# A checkout with local changes: the move to the archive's release would fail half way, so refused before any write.
n=$(bare "$src/twes-in"); into=$(mktemp -d); edge=$(mktemp -d); echo changed >> "$n/twes-in/infra/postgres/Dockerfile"
# Its every file's time moved, so a git status that refreshes the index would write it, under git's lock.
git -C "$n/twes-in" ls-files -z | (cd "$n/twes-in" && xargs -0 -r touch -d @1893456000); index=$(stat -c %i "$n/twes-in/.git/index")
out=$(printf '%s\n' "$PASS" | importing "$n" import "$a"); check "  a checkout with local changes refused" $? 1 "$out" "local changes"
check "  nothing written" 0 0 "[$(imported_nothing "$n")]" "[]"
check "  its index not written either: reading the checkout takes no lock a kill would leave" 0 0 "[$(stat -c %i "$n/twes-in/.git/index")]" "[$index]"
out=$(twes "$n" import); check "  no archive named: its usage" $? 2 "$out" "import <archive>"

# twes recover: a lost computer's shop on one with none, from its sealed keys and its backups, everything restored before
# anything starts.
recovering() { # a clone, then recover's arguments: into the backups' folder $into
  rm -f "$TMPDIR/restored" "$TMPDIR/replays" "$TMPDIR/password.sql" "$TMPDIR/lost.recorded"
  BACKUP_TREE=$into TWES_REPLAY_BEAT=0 twes "$@"
}
typed() { printf '%s\n' "$PASS" "$@"; } # the passphrase, then the other answers
road() { deployed | tr '|' '\n' | sed -n 's/.*\(--prepare\|--compose stop\|bring-back\|folder-check\|pgbackrest\|restore-files\|up -d --no-deps postgres\|pg_is_in_recovery\|check-mfa\|--release\|verify-chain\|app:data:check\).*/\1/p' | uniq | tr '\n' ' '; }
marks() { compgen -G "$1/etc/state/*" | sed 's|.*/||' | grep -xE 'hold|recover-in-progress' | LC_ALL=C sort | tr '\n' ' '; }
lost=$(installed)
sed -i -e 's/^BACKUP_OFFSITE=.*/BACKUP_OFFSITE=on/' -e 's/^\(BACKUP_S3_[A-Z]*\)=$/\1=there/' -e 's|^BACKUP_DIRECTORY=.*|BACKUP_DIRECTORY=/mnt/lost|' \
  -e 's/^TAILNET_HOST=.*/TAILNET_HOST=lost.tail0000.ts.net/' -e 's/^PUBLIC_HOST=.*/PUBLIC_HOST=shop.example.org/' "$lost/etc/install.env"
echo 'LAN_HOST=192.168.1.99' >> "$lost/etc/install.env"; echo 'BACKUP_FOLDER_ID=older' >> "$lost/etc/install.env"
o=$(mktemp -d); printf '%s\n%s\n' "$PASS" "$PASS" | twes "$lost" escrow "$o" > /dev/null; e=$(escrow_in "$o")
fresh() { n=$(bare "$lost/twes-in"); into=$(mktemp -d); rm -f "$TMPDIR/volumes.removed"; } # a reset's own mark
opened_at() { compgen -G '/dev/shm/twes-recover.*'; compgen -G "$TMPDIR/twes-recover.*"; } # where the keys are opened
already=$(opened_at)
fresh; out=$(typed '' yes | REPLAYS=3 REPLAYED=$((NOON - 3600)) recovering "$n" recover "$e")
check "recover: a lost shop back from its off-site copy" $? 0 "$out" "brought back: $NEW, healthy, the chains verified and the data checked"
check "  every step in its order, nothing started before the restores" 0 0 "$(road)" \
  "--prepare --compose stop bring-back pgbackrest restore-files up -d --no-deps postgres pg_is_in_recovery check-mfa --release verify-chain app:data:check "
check "  at the newest release" 0 0 "$(at_tag "$n")" "$NEW"
check "  the database to its last archived change, then the files" 0 0 "$(tr '\n' '|' < "$TMPDIR/restored")" "--stanza=twes --spool-path=/tmp --type=default --delta restore|run --rm --no-deps restore twes-backup restore-files|"
check "  the lost shop's keys" 0 0 "$(value_of "$n" APP_MFA_KEY)$(value_of "$n" BACKUP_DATABASE_PASSPHRASE)$(stat -c %a "$n/etc/install.env")" "$(value_of "$lost" APP_MFA_KEY)$(value_of "$lost" BACKUP_DATABASE_PASSPHRASE)600"
check "  its folder and addresses not kept, this computer's own read" 0 0 "[$(for v in BACKUP_DIRECTORY BACKUP_FOLDER_ID LAN_HOST TAILNET_HOST PUBLIC_HOST; do value_of "$n" "$v"; done | tr -d '\n')]$(cat "$n/etc/state/lan-host")" "[]192.168.1.20"
check "  neither held nor marked" 0 0 "[$(marks "$n")]" "[]"
check "  the moment it is back to said" 0 0 "$out" "what was written after 2026-10-21 12:30 is not here"
check "  what is left listed, the lost computer first" 0 0 "$out" "1. Never start the lost computer's installation again"
check "    the router and the public name" 0 0 "$out" "twes public on shop.example.org"
check "    Tailscale's name taken over" 0 0 "$out" "(lost.tail0000.ts.net)"
check "    the backups on one disk" 0 0 "$out" "The backups are on this computer's own disk"
check "    no word of authenticators, their key being right" 0 0 "[$(grep -c authenticator <<<"$out")]" "[0]"
check "  no key printed" 0 0 "[$(grep -cF -e "$(value_of "$lost" BACKUP_DATABASE_PASSPHRASE)" -e "$(value_of "$lost" POSTGRES_PASSWORD)" -e "$(value_of "$lost" APP_MFA_KEY)" <<<"$out")]" "[0]"
check "  nothing of the keys left where they were opened" 0 0 "[$(opened_at)]" "[$already]"
check "  scheduled here" 0 0 "$(cat "$TMPDIR/systemd.calls")" "enable --now twes-in-tick.timer"
check "  the copy of its keys counts as proved" 0 0 "$(twes "$n" status)" "escrow:   proved on 2026-10-21"
out=$(twes "$n" start); check "  it starts again as any other" $? 0 "$out" "running:"
mkdir "$n/etc/rehearsal"; check "  a rehearsal cut short: the copy it left is said" 0 0 "$(twes "$n" status)" "rehearsal: one cut short left its copy of the shop's data in $n/etc/rehearsal"
exec 7> "$n/etc/state/rehearsal.lock"; flock 7; [[ "$(twes "$n" status)" != *"rehearsal: "* ]]; check "    not while one runs" $? 0 "" ""; exec 7>&-; rmdir "$n/etc/rehearsal"
[[ -s "$n/etc/state/operator" ]]; check "  an install run again would make no second operator" $? 0 "$out" ""
out=$(typed '' | recovering "$n" recover "$e"); check "  a computer already running an installation refused" $? 1 "$out" "an installation runs here"
# The lost shop kept another time than this computer's own: the moment it is back to is said in the shop's.
abroad=$(mktemp -d); cp -a "$lost/." "$abroad/"; echo 'SHOP_TIME_ZONE=Europe/Paris' >> "$abroad/etc/install.env"
oa=$(mktemp -d); printf '%s\n%s\n' "$PASS" "$PASS" | twes "$abroad" escrow "$oa" > /dev/null
fresh; out=$(typed '' yes | REPLAYS=3 REPLAYED=$((NOON - 3600)) recovering "$n" recover "$(escrow_in "$oa")")
check "recover: a lost shop of another time zone: the moment said in its own" $? 0 "$out" "what was written after 2026-10-21 13:30 is not here"
# The lost computer's backup drive survived: its folder is the source, whatever its keys' copy last knew it by.
fresh; mkdir "$into/pgbackrest" "$into/restic"; echo drive > "$into/twes-in-backups.id"
out=$(typed "$into" yes | recovering "$n" recover "$e"); check "recover: from the lost computer's own backup drive" $? 0 "$out" "brought back: $NEW"
check "  looked at, never fetched" 0 0 "$(road)" "--compose stop folder-check pgbackrest"
check "  the folder named in the values as it names itself" 0 0 "$(value_of "$n" BACKUP_DIRECTORY) $(value_of "$n" BACKUP_FOLDER_ID)" "$into drive"
check "  the last change unknown: said without a moment" 0 0 "$out" "what was written after the last copy of the backups is not here"
fresh; out=$(typed 'D:\twes copies' yes | recovering "$n" recover "$e"); check "recover: a folder given as Windows writes it: read as this computer does" 0 0 "$out" "under Windows' Linux that folder is /mnt/d/twes copies"
fresh; out=$(typed "$into" yes | recovering "$n" recover "$e"); check "recover: an empty folder on a second disk, filled from the off-site copy" $? 0 "$(road)" "--compose stop bring-back pgbackrest"
check "  its name the one the copy brought" 0 0 "$(value_of "$n" BACKUP_FOLDER_ID)" "id"
forged=$(SIGN_NEW=other installed); n=$(bare "$forged/twes-in"); into=$(mktemp -d)
out=$(typed '' yes | recovering "$n" recover "$e"); check "recover: a newer release the pinned key never signed passed over" $? 0 "$(at_tag "$n")" "$OLD"
check "  said" 0 0 "$out" "$NEW is not signed by the release key pinned here: passed over, tell the developer"
# Refused before anything is written.
refused_recovering() { # name, wanted answer; the answers and settings before it
  check "  $1" "$code" 1 "$out" "$2"; check "    nothing written" 0 0 "[$(imported_nothing "$n")$(marks "$n")$(deployed)]" "[]"
}
fresh; mkdir "$into/OneDrive"; out=$(typed "$into/OneDrive" | recovering "$n" recover "$e"); code=$?; refused_recovering "a folder a program keeps on the internet refused" "keeps the same as an account on the internet"
fresh; echo x > "$into/photos"; out=$(typed "$into" | recovering "$n" recover "$e"); code=$?; refused_recovering "a folder holding something else refused" "holds something else than a shop's backups"
fresh; out=$(typed "$into/none" | recovering "$n" recover "$e"); code=$?; refused_recovering "a folder that is not there refused" "no folder at $into/none"
fresh; out=$(printf 'not it\n' | recovering "$n" recover "$e"); code=$?; refused_recovering "a wrong passphrase refused" "the passphrase does not open"
fresh; out=$(recovering "$n" recover "$o/none" < /dev/null); code=$?; refused_recovering "a file that is not there refused" "no such file"
fresh; out=$(typed '' no | recovering "$n" recover "$e"); code=$?; refused_recovering "a release key no one confirmed refused" "the release key was not pinned"
fresh; echo changed >> "$n/twes-in/infra/postgres/Dockerfile"; out=$(typed '' yes | recovering "$n" recover "$e"); code=$?; refused_recovering "a checkout with local changes refused" "local changes"
fresh; out=$(VOLUMES=twes-in_postgres-data recovering "$n" recover "$e" < /dev/null); code=$?; refused_recovering "a computer holding a database without its values refused" "this computer holds a twes-in database already"
plain=$(mktemp -d)/v; without() { sed "$@" "$lost/etc/install.env" > "$plain"; rm -f "$o/part.gpg"; sealed "$plain" "$o/part.gpg"; } # sed's edit: keys sealed without something
without -e 's/^BACKUP_OFFSITE=.*/BACKUP_OFFSITE=off/' -e 's/^\(BACKUP_S3_[A-Z]*\)=.*/\1=/'; fresh; out=$(typed '' | recovering "$n" recover "$o/part.gpg"); code=$?; refused_recovering "no off-site copy and no drive refused" "only its backups' drive can bring it back"
without 's/^BACKUP_S3_KEY=.*/BACKUP_S3_KEY=/'; fresh; out=$(typed '' | recovering "$n" recover "$o/part.gpg"); code=$?; refused_recovering "a bucket with no key refused, the key named" "holds no BACKUP_S3_KEY"
without 's/^APP_MFA_KEY=.*/APP_MFA_KEY=/'; fresh; out=$(typed | recovering "$n" recover "$o/part.gpg"); code=$?; refused_recovering "keys that lack one refused, the key named" "holds no APP_MFA_KEY"
without 's/^TWES_INSTALL=.*/TWES_INSTALL=server/'; fresh; out=$(typed | recovering "$n" recover "$o/part.gpg"); code=$?; refused_recovering "a server's values refused" "does not hold a shop's values"
# Sealed before the off-site copy was switched on, its bucket's values already there: those say where the copy is.
without 's/^BACKUP_OFFSITE=.*/BACKUP_OFFSITE=off/'; fresh; out=$(typed '' yes | recovering "$n" recover "$o/part.gpg"); check "recover: keys sealed while the off-site copy was off: brought back from the bucket" $? 0 "$out" "brought back: $NEW"
check "  fetched there" 0 0 "$(road)" "--compose stop bring-back pgbackrest"
check "  said, as the bucket may hold an old copy" 0 0 "$out" "the keys were sealed while the off-site copy was off"
check "  which goes on from here" 0 0 "$(value_of "$n" BACKUP_OFFSITE)" "on"
fresh; typed '' yes | RESTORE_EXIT=1 recovering "$n" recover "$o/part.gpg" > /dev/null 2>&1; out=$(typed '' | recovering "$n" recover "$o/part.gpg")
check "  cut once it came, then taken again: still on" $? 0 "$(value_of "$n" BACKUP_OFFSITE) $(road)" "on --prepare --compose stop folder-check pgbackrest"
# The off-site copy on the shop's Google Drive, by the values its keys hold.
driven() { without -e 's/^\(BACKUP_S3_[A-Z]*\)=.*/\1=/' -e 's/^BACKUP_OFFSITE_KIND=.*/BACKUP_OFFSITE_KIND=drive/' -e 's/^\(BACKUP_DRIVE_[A-Z_]*\)=.*/\1=there/' "$@"; }
driven; fresh; out=$(typed '' yes | recovering "$n" recover "$o/part.gpg"); check "recover: from the shop's Google Drive" $? 0 "$out" "brought back: $NEW"
check "  fetched there" 0 0 "$(road)" "--compose stop bring-back pgbackrest"
check "  the copy going on to it" 0 0 "$(value_of "$n" BACKUP_OFFSITE) $(value_of "$n" BACKUP_OFFSITE_KIND) $(value_of "$n" BACKUP_DRIVE_TOKEN)" "on drive there"
driven -e 's/^BACKUP_DRIVE_TOKEN=there$/BACKUP_DRIVE_TOKEN=/'; fresh; out=$(typed '' | recovering "$n" recover "$o/part.gpg"); code=$?; refused_recovering "a Drive whose access is not in the keys refused, named" "holds no BACKUP_DRIVE_TOKEN"
# Cut short once it began writing: held, every door naming the way on, taken again from the start by the same command.
fresh; out=$(typed '' yes | RESTORE_EXIT=1 recovering "$n" recover "$e"); check "recover: a restore that fails: held, said how to go on" $? 1 "$out" "the installation is held, half set up; twes recover $e again takes it from the start"
check "  held and marked" 0 0 "[$(marks "$n")]" "[hold recover-in-progress ]"
check "  said once" 0 0 "[$(grep -c 'takes it from the start' <<<"$out")]" "[1]"
cut="a recovery was cut short here: twes recover $e again takes it from the start"
out=$(twes "$n" start); check "  its start refused, naming it" $? 1 "$out" "$cut"
out=$(twes "$n" hold off); check "  hold off refused the same" $? 1 "$out" "$cut"
out=$(twes "$n" tick); check "  its tick says it" $? 0 "$out" "$cut"
out=$(twes "$n" update); check "  its update refused" $? 1 "$out" "$cut"
out=$(twes "$n" status); check "  its status" $? 0 "$out" "$cut"
out=$(twes "$n" import "$a" < /dev/null); check "  an import refused" $? 1 "$out" "$cut"
git -C "$n/twes-in" checkout -q --detach "$OLD"; echo two > "$n/twes-in/two"; half_written "$n/twes-in" # on its way from an older one
out=$(typed '' | recovering "$n" recover "$e"); check "  taken again over a checkout half written: done" $? 0 "$out" "brought back: $NEW"
check "    the off-site copy, come whole, not fetched twice" 0 0 "$(road)" "--compose stop folder-check pgbackrest"
check "    git's lock left by the cut removed" 0 0 "$out" "a checkout cut short left git's lock: removed"
check "    its files whole, the release's" 0 0 "$(at_tag "$n")[$(git -C "$n/twes-in" status --porcelain)]" "$NEW[]"
check "    neither held nor marked" 0 0 "[$(marks "$n")]" "[]"
# A damaged page in the newest backup: the same command from an older set, its own ending run all the same.
OLDER=20261013-101500F
fresh; typed '' yes | RESTORE_EXIT=1 recovering "$n" recover "$e" > /dev/null 2>&1
out=$(typed '' | RESTORE_EXIT=1 recovering "$n" recover --set "$OLDER" "$e" 2>&1); check "recover --set: cut short too, the way on names the set" $? 1 "$out" "twes recover --set $OLDER $e again takes it from the start"
out=$(twes "$n" start); check "  its start as well" $? 1 "$out" "a recovery was cut short here: twes recover --set $OLDER $e again takes it from the start"
out=$(typed '' | recovering "$n" recover --set "$OLDER" "$e"); check "  taken again: done" $? 0 "$out" "brought back: $NEW, healthy"
check "    that set restored, every change after it replayed" 0 0 "$(head -n 1 "$TMPDIR/restored")" "--type=default --set=$OLDER --delta restore"
check "    ended as any other, scheduled and the list said" 0 0 "$(cat "$TMPDIR/systemd.calls")$out" "enable --now twes-in-tick.timer"
check "    what is left listed" 0 0 "$out" "1. Never start the lost computer's installation again"
fresh; out=$(typed '' yes | recovering "$n" recover --damaged-pages "$e"); check "recover --damaged-pages: every page restored as it is stored" $? 0 "$(head -n 1 "$TMPDIR/restored")" "--type=default --checksum-page-error=n --delta restore"
for wrong in "--set" "--set latest $e" "--set $OLDER" "--sets $OLDER $e"; do
  # shellcheck disable=SC2086 # the words of the command
  fresh; out=$(recovering "$n" recover $wrong 2>&1 < /dev/null); [[ $? -ne 0 && -z "$(marks "$n")" ]]; check "  recover ${wrong%% /*}: refused, nothing written" $? 0 "$out" ""
done
# Held on what its checks found, it is set up whole: the next steps are the same, and nobody would read them later.
fresh; out=$(typed '' yes | DATA_EXIT=1 recovering "$n" recover "$e" 2>&1); check "recover: a data check that finds something: held" $? 1 "$out" "brought back, but the data check found something: the installation is held until it is understood (twes hold off then)"
check "  held, no recovery to take again" 0 0 "[$(marks "$n")]" "[hold ]"
check "  scheduled all the same" 0 0 "$(cat "$TMPDIR/systemd.calls")" "enable --now twes-in-tick.timer"
check "  what is left listed" 0 0 "$out" "1. Never start the lost computer's installation again"
check "  the refusal the last thing read" 0 0 "$(tail -n 1 <<<"$out")" "twes: refused — brought back, but"
fresh; out=$(typed "$into" yes | BRING_EXIT=1 recovering "$n" recover "$e"); check "recover: the off-site copy cut as it comes" $? 1 "$out" "could not be brought back from the off-site copy"
out=$(typed "$into" | recovering "$n" recover "$e"); check "  taken again: the half that came is no drive, fetched again" $? 0 "$(road)" "--compose stop bring-back pgbackrest"
fresh; typed '' yes | KILL_AT='--release' recovering "$n" recover "$e" > /dev/null 2>&1
out=$(twes "$n" start); check "recover: killed as it starts: held, named" $? 1 "$out" "$cut"
out=$(typed '' | recovering "$n" recover "$e"); check "  taken again: done, its containers stopped first" $? 0 "$(road)" "--prepare --compose stop folder-check pgbackrest"
fresh; mkdir -p "$n/etc"; touch "$n/etc/releases"; out=$(typed '' yes | recovering "$n" recover "$e" 2>&1); check "recover: any step failing once it writes says how to go on" $? 1 "$out" "takes it from the start"
fresh; out=$(typed '' yes | FOLDER_EXIT=1 BRING_EXIT=1 PREPARE_EXIT=75 recovering "$n" recover "$e"); check "recover: images that do not come" $? 1 "$out" "$NEW could not be made ready"
check "  nothing restored" 0 0 "[$(cat "$TMPDIR/restored" 2>/dev/null)]" "[]"
# The database: waited for while its replay moves, never for ever; its password; the authenticators' key.
fresh; out=$(typed '' yes | REPLAYS=8 TWES_REPLAY_TRIES=3 recovering "$n" recover "$e"); check "recover: a long replay waited for as it moves" $? 0 "$out" "replaying the changes written after its backup, at 0/3008"
fresh; out=$(typed '' yes | REPLAYS=stuck TWES_REPLAY_TRIES=3 recovering "$n" recover "$e"); check "  one that stopped moving refused, held" $? 1 "$out" "the database is not ready for writes"
fresh; out=$(typed '' yes | OTHER_PASSWORD=1 recovering "$n" recover "$e"); check "recover: a database under another password given the keys' own" $? 0 "$out" "under another POSTGRES_PASSWORD than the sealed keys hold"
check "  read from the container's file, never written in the command" 0 0 "$(tr '\n' '|' < "$TMPDIR/password.sql")" "\\set given \`cat /run/secrets/postgres_password\`|ALTER ROLE twes PASSWORD :'given';|"
fresh; out=$(typed '' yes | recovering "$n" recover "$e"); [[ ! -f "$TMPDIR/password.sql" ]]; check "  the right one left as it is" $? 0 "$out" ""
WRONG='2 of 2 authenticator secrets do not open with this APP_MFA_KEY: it is not the key they were sealed under.'
fresh; out=$(typed '' yes no | MFA_EXIT=1 MFA_SAYS=$WRONG recovering "$n" recover "$e"); check "recover: keys sealed before the authenticators' was changed: said, stopped unless told to go on" $? 1 "$out" "is not the one the shop's authenticators were stored under"
check "  held, nothing started" 0 0 "[$(marks "$n")]$(road)" "[hold recover-in-progress ]"
[[ "$(road)" != *--release* ]]; check "    (nothing)" $? 0 "$out" ""
out=$(typed '' yes | MFA_EXIT=1 MFA_SAYS=$WRONG recovering "$n" recover "$e"); check "  told to go on: done, and who enrols again listed" $? 0 "$out" "Replace a lost authenticator"
fresh; out=$(typed '' yes | MFA_EXIT=1 MFA_SAYS='could not connect' recovering "$n" recover "$e"); check "  a question the image cannot answer: said, gone on" $? 0 "$out" "could not be asked: could not connect"
# Its checks: a finding holds it, set up whole all the same.
fresh; out=$(typed '' yes | CHAIN_EXIT=1 recovering "$n" recover "$e"); check "recover: chains that do not verify: held until understood" $? 1 "$out" "brought back, but the issued documents' chains do not verify"
check "  held, no longer a recovery to take again" 0 0 "[$(marks "$n")]" "[hold ]"
fresh; out=$(typed '' yes | DATA_EXIT=1 recovering "$n" recover "$e"); check "  a data check that finds something: the same" $? 1 "$out" "brought back, but the data check found something"
# Lost in the middle of its day: the database comes back to its last minutes, the files to their last hourly copy.
GONE='files.stored  company 01a1-02  2 file rows whose bytes are gone\n\n [ERROR] Found: 1.\n'
TWO='2026 twes-backup lost: Shop, facture 2.pdf (2026-10-21 10:10 UTC)\n2026 twes-backup lost: Shop, reçu taxi.jpg (2026-10-21 10:40 UTC)\n2026 twes-backup 2 of the 3 files\n'
fresh; out=$(typed '' yes | LOST=$TWO UNRECORDED=1 DATA_EXIT=1 DATA_SAYS=$GONE recovering "$n" recover "$e"); check "recover: files stored after their last copy: brought back all the same" $? 0 "$out" "brought back: $NEW"
check "  neither held nor marked" 0 0 "[$(marks "$n")]" "[]"
check "  each named among what is left" 0 0 "$out" "Shop, facture 2.pdf (2026-10-21 10:10 UTC)"
check "    how many, and what became of them" 0 0 "$out" "2 stored files were made after the last copy"
check "  written down for the copies to go on" 0 0 "$(deployed)" "exec -T backup twes-backup lost-files --record"
fresh; out=$(typed '' yes | LOST=$TWO DATA_EXIT=1 DATA_SAYS="${GONE/Found: 1/Found: 2}invoices.sums  company 01a1-02  1 invoice whose sums differ\n" recovering "$n" recover "$e"); check "  another finding beside them: held" $? 1 "$out" "brought back, but the data check found something"
fresh; out=$(typed '' yes | DATA_EXIT=1 DATA_SAYS='files.stored  company 01a1-02  4 stored files no row names\n\n [ERROR] Found: 1.\n' recovering "$n" recover "$e"); check "  files no row names: held" $? 1 "$out" "brought back, but the data check found something"
fresh; out=$(typed '' yes | SYSTEMCTL_EXIT=1 recovering "$n" recover "$e"); check "  systemd refusing its units: brought back, said" $? 0 "$out" "twes start and twes tick are not scheduled"
fresh; out=$(typed '' yes | ALL_BAD=1 recovering "$n" recover "$e"); check "  its health failing: brought back, said" $? 0 "$out" "its health still fails"
out=$(twes "$n" recover); check "  no file named: its usage" $? 2 "$out" "[--damaged-pages] <sealed keys>"

# The import cases run after the release keys' own check: a link left by any case is seen here.
leftover=$(compgen -G '/tmp/twes-gpg.*'); check "no link to the keys left behind by any case" $? 1 "$leftover" ""
echo "twes: $pass passed, $fail failed"
((fail == 0))
