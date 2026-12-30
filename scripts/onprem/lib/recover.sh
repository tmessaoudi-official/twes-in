# SPDX-License-Identifier: AGPL-3.0-or-later
# twes recover, sourced by scripts/onprem/twes after scripts/onprem/lib/export.sh: a lost computer's shop set up again on
# this one, from the keys its escrow sealed (twes escrow) and its backups, whether their drive survived or only the
# off-site copy did.
#
# Nothing is asked of a person that a command can check, and what would only show days later is checked before anything
# runs: that the backups open under the escrow's keys, that the folder keeps the owners and the writes its tools need,
# that the database takes the owner's password the values hold, that the stored authenticators open with their key. The
# release is written down and its images fetched first (deploy.sh --prepare), so the volumes are filled before anything
# starts: a stack started on an empty database would begin backups of its own under the lost shop's keys.
#
# Held from its first write until its checks have passed; cut short, the same command takes it again from the start, the
# off-site copy fetched a second time only if it had not come whole.

# Read by the EXIT trap, after the function's own variables are gone.
recover_work='' recover_sealed='' recover_how='' recover_told=''
recover_cut() { recover_told=1; refuse "$1: the installation is held, half set up; twes recover $recover_how$recover_sealed again takes it from the start"; }
recover_ended() { # exit status
  [[ -z "$recover_work" ]] || rm -rf "$recover_work"
  (($1 == 0)) || [[ -n "$recover_told" || ! -f "$state/recover-in-progress" ]] \
    || echo "twes: refused — the recovery stopped half way: the installation is held, half set up; twes recover $recover_how$recover_sealed again takes it from the start" >&2
}
# The release, the sealed file, where the backups come from, their folder here and the options given, a line each.
recover_mark() { put recover-in-progress "$1"$'\n'"$recover_sealed"$'\n'"$2"$'\n'"$3"$'\n'"$recover_how"; }
recover_marked() { [[ ! -f "$state/recover-in-progress" ]] || sed -n "$1p" "$state/recover-in-progress"; }

# A damaged page stops a restore: --set takes the backup before it, the changes archived since replayed over it as over the
# newest, and --damaged-pages, once every set holds one, restores each page as it is stored.
recover_installation() { # --set and a backup's label, --damaged-pages, or neither, then the sealed keys
  local from=() sealed
  while [[ "${1:-}" == --* ]]; do
    case "$1" in
      --set)
        [[ "${2:-}" =~ ^[0-9]{8}-[0-9]{6}F(_[0-9]{8}-[0-9]{6}[DI])?$ ]] || refuse "--set takes a backup's label, as docs/RUNBOOK.md « Restore a lost shop machine » lists them (20261013-101500F), not « ${2:-} »; nothing set up"
        from+=("--set=$2") recover_how+="--set $2 "; shift 2 ;;
      --damaged-pages) from+=(--checksum-page-error=n) recover_how+="--damaged-pages "; shift ;;
      *) usage ;;
    esac
  done
  [[ $# -eq 1 ]] || usage
  sealed=$1
  local passphrase opened name source folder tag='' commit why keyless='' retake='' project=${COMPOSE_PROJECT_NAME:-twes-in} tags tailnet public until='' failing code=0 left lost
  local names given='' offsite=''
  [[ -f "$sealed" ]] || refuse "no such file: $sealed; nothing set up"
  recover_sealed=$(realpath "$sealed")
  [[ ! -f "$state/recover-in-progress" ]] || retake=1
  [[ ! -f "$state/import-in-progress" ]] || refuse "$(import_cut_said)"
  [[ ! -f "$state/reset-in-progress" ]] || refuse "$(reset_cut_said)"
  [[ -n "$retake" || -z "$(running)" ]] || refuse "an installation runs here: twes recover sets up a computer that has none; nothing set up"
  mkdir -p "$state"; chmod 700 "$(dirname "$values")"
  docker_ready
  # Its values gone but its database here, this is no lost computer: the backups would go over data newer than them.
  left=$([[ -n "$retake" ]] || left_database)
  [[ -z "$left" ]] \
    || refuse "this computer holds a twes-in database already (the Docker volume $left), newer than any backup if the shop ran here: when only its values are lost, open the sealed keys to $values (gpg --decrypt), then twes install; when it is of no use, remove that volume, then twes recover again; nothing set up"

  trap 'recover_ended $?' EXIT
  passphrase=$(ask "The passphrase the keys were sealed with:" secret)
  # Every key in plain: in memory where there is such a folder, and gone with the command.
  if [[ -d /dev/shm && -w /dev/shm ]]; then recover_work=$(mktemp -d /dev/shm/twes-recover.XXXXXX); else recover_work=$(mktemp -d -t twes-recover.XXXXXX); fi
  opened=$recover_work/values
  export_open "$passphrase" "$sealed" "$opened" 2>/dev/null \
    || refuse "the passphrase does not open $sealed: a wrong passphrase, a damaged copy, or a file that is not the keys sealed; nothing set up"
  recovered() { (values=$opened; value "$1"); }
  [[ "$(recovered TWES_INSTALL)" == onprem ]] || refuse "$sealed does not hold a shop's values (TWES_INSTALL=onprem); nothing set up"
  for name in BACKUP_DATABASE_PASSPHRASE BACKUP_FILES_PASSPHRASE POSTGRES_PASSWORD POSTGRES_APP_PASSWORD APP_MFA_KEY APP_SECRET; do
    [[ -n "$(recovered "$name")" ]] || refuse "$sealed holds no $name, without which the shop cannot be brought back; nothing set up"
  done

  folder=$(ask "The backups' folder: the lost computer's drive if it survived, or an empty folder on a second disk to bring them back into (blank: this computer's own disk):")
  folder=$(folder_here "$folder")
  source=$(recover_source "$folder") || exit 1
  if [[ "$source" == bucket ]]; then
    # Its place's values decide, never the switch: keys sealed before the copy was switched on say off, and proving
    # that copy of them (twes escrow verify) compares the values, which are all its bucket or its Drive opens with.
    mapfile -t names <<<"$(offsite_names "$(values=$opened; offsite_kind)")"
    for name in "${names[@]}"; do [[ -z "$name" || -z "$(recovered "$name")" ]] || given=1; done
    [[ -n "$given" ]] || refuse "the lost shop kept no off-site copy (the keys' file names no bucket, BACKUP_S3_*, and no Google Drive, BACKUP_DRIVE_*): only its backups' drive can bring it back; nothing set up"
    for name in "${names[@]}"; do
      [[ -n "$(recovered "$name")" ]] || refuse "$sealed holds no $name, so the off-site copy cannot be reached; nothing set up"
    done
    [[ "$(recovered BACKUP_OFFSITE)" == on ]] || say "the keys were sealed while the off-site copy was off: switched on here, and what it holds may be old (the last change brought back is said at the end)"
  fi
  # Read without git's optional lock, which a status killed while refreshing the index would leave behind. Not asked of
  # a recovery taken again: what its own cut checkout half wrote reads as local changes.
  [[ -n "$retake" || -z "$(git -C "$root" --no-optional-locks status --porcelain --untracked-files=no)" ]] \
    || refuse "this checkout has local changes (git -C $root status): the move to a release would stop on them; nothing set up"
  release_key_confirmed

  fetch_releases || say "the releases could not be read (no network?): the tags already here decide"
  # The newest the pinned key signed: a tag anyone could push must not keep a shop from coming back.
  tags=$(git -C "$root" tag --list "$release_tags" --sort=-v:refname)
  [[ -n "$tags" ]] || refuse "no release published yet; nothing set up"
  while IFS= read -r name; do
    why=$(unsigned "$name")
    if [[ -z "$why" ]]; then tag=$name; break; fi
    say "$why: passed over, tell the developer"
  done <<<"$tags"
  [[ -n "$tag" ]] || refuse "no release here is signed by the release key pinned here; nothing set up"
  commit=$(git -C "$root" rev-parse "refs/tags/$tag^{commit}")

  say "recover: $tag, the backups from $(if [[ "$source" == bucket ]]; then echo "the off-site copy"; else echo "$(recover_place "$folder")"; fi)"
  # From here on it writes: held, so no tick, update or start acts on half an installation until the checks have passed.
  hold on > /dev/null
  recover_mark "$tag" "$source" "$folder" \
    || { [[ -n "$retake" ]] || rm -f "$state/hold"; refuse "$state could not be written (is the disk full?): nothing set up"; }
  [[ -n "$retake" || ! -f "$values" ]] || cp -p "$values" "$values.before-recover-$(date -u -d "@$(now)" +%Y%m%d-%H%M%S)"
  # Taken again once the copy came, its folder is the source, and what the first try switched on would go back off.
  if [[ "$source" == bucket || ( -n "$retake" && -f "$values" && "$(value BACKUP_OFFSITE)" == on ) ]]; then offsite=on; fi
  # Beside the file, then over it: a full disk must not leave the one holding every key cut.
  command install -m 600 "$opened" "$values.new.$$"
  mv -f "$values.new.$$" "$values"
  zone_read
  rm -rf "$recover_work"
  # Its folder and its addresses were the lost computer's; what each one opened is asked again below, by hand.
  tailnet=$(value TAILNET_HOST) public=$(value PUBLIC_HOST)
  set_value BACKUP_DIRECTORY "$folder" && set_value BACKUP_FOLDER_ID '' && set_value LAN_HOST '' && set_value TAILNET_HOST '' && set_value PUBLIC_HOST '' \
    || recover_cut "the values could not be written"
  [[ -z "$offsite" ]] || set_value BACKUP_OFFSITE on || recover_cut "the values could not be written"
  # Taken again after a cut, the installation held since: this command is the checkout's only writer, so what
  # stands in its way is the cut's own.
  if [[ -n "$retake" ]]; then checkout_back "$commit"; else git -C "$root" checkout --quiet --detach "$commit"; fi
  put lan-host "$(lan_address)" || recover_cut "$state/lan-host could not be written"
  LAN_HOST=$(recall lan-host) bash "$deploy" --prepare "$values" || recover_cut "$tag could not be made ready"
  compose stop < /dev/null || recover_cut "the containers could not be stopped for the restore"

  recover_backups "$tag" "$source" "$folder"
  compose run --rm --no-deps restore gosu postgres pgbackrest --stanza=twes --spool-path=/tmp --type=default ${from[@]+"${from[@]}"} --delta restore < /dev/null \
    || recover_cut "the database could not be restored (docs/RUNBOOK.md « Restore a lost shop machine » says what each answer above means)"
  restored_files || recover_cut "the files could not be restored"
  compose up -d --no-deps postgres || recover_cut "the database did not start"
  until=$(recover_replayed) || recover_cut "the database is not ready for writes: its own log says why (docker logs $project-postgres-1)"
  recover_password
  recover_authenticators || keyless=1

  LAN_HOST=$(recall lan-host) bash "$deploy" --release "$values" || recover_cut "$tag did not start"
  note started-at "$(now)"
  tell_address "$(recall lan-host)"
  why=''
  compose exec -T api bin/console app:invoices:verify-chain --no-interaction || why="the issued documents' chains do not verify"
  # The database is back to its last minutes and the files to their last hourly copy: those stored between the two are
  # lost, named to the person and written down, so the copies and the updates to come go on without them.
  lost=$(compose exec -T backup twes-backup lost-files --record) || say "the files lost since their last copy could not be written down: ${lost##*$'\n'}"
  lost=$(sed -n 's/^.* twes-backup lost: //p' <<<"$lost")
  [[ -n "$why" ]] || why=$(data_held)
  # Set up whole, so no longer a recovery to take again, and what is left to do is the same; still held, as it has been
  # since it began writing, for what the checks found.
  if [[ -n "$why" ]]; then rm -f "$state/recover-in-progress"; else rm -f "$state/recover-in-progress" "$state/hold"; fi
  # The sealed file has just opened, and what it holds runs this shop: that is what a verified escrow is.
  note escrow-verified "$(now) $(escrow_digest)"
  # The operator is the lost shop's own, so an install run again does not make another.
  [[ -s "$state/operator" ]] || note operator "the one the backups brought back"
  shortcut
  if scheduled_by_systemd; then
    (schedule) || say "twes start and twes tick are not scheduled: twes schedule tries again"
  fi
  if [[ -n "$why" ]]; then
    recover_left "$until" "$tailnet" "$public" "$keyless" "$lost" >&2
    refuse "brought back, but $why: the installation is held until it is understood (twes hold off then)"
  fi
  failing=$(deep_health 18) || code=$?
  if ((code == 0)); then say "brought back: $tag, healthy, the chains verified and the data checked"
  else say "brought back: $tag, the chains verified and the data checked; its health still fails: $failing"; fi
  recover_left "$until" "$tailnet" "$public" "$keyless" "$lost" >&2
}

recover_place() { if [[ -n "$1" ]]; then echo "$1"; else echo "this computer's own disk"; fi; }
# Whether that folder holds the lost shop's backups or awaits them from the off-site copy. One a try before this one was
# filling holds a part of them, and passes for whole ones by its look: what that try wrote down decides.
recover_source() { # folder
  local synced
  if [[ -f "$state/recover-in-progress" && "$(recover_marked 4)" == "$1" ]]; then recover_marked 3; return 0; fi
  [[ -n "$1" ]] || { echo bucket; return 0; }
  [[ "$1" == /* && -d "$1" && -w "$1" ]] || refuse "no folder at $1 that this account may write (its whole path, from /): nothing set up"
  ! synced=$(synced_folder "$1") || refuse "$(synced_said "$1" "$synced"); a folder that holds the backups is copied out of it first; nothing set up"
  if [[ -d "$1/pgbackrest" && -d "$1/restic" ]]; then echo folder; return 0; fi
  [[ -z "$(ls -A "$1")" ]] || refuse "$1 holds something else than a shop's backups: name the backups' own folder on the drive, or an empty one; nothing set up"
  echo bucket
}
# The backups in their folder, which must keep what their tools ask of it, whichever way they came.
recover_backups() { # release, source, folder
  local why
  if [[ "$2" == bucket ]]; then
    compose run --rm --no-deps -T restore twes-backup bring-back || recover_cut "the backups could not be brought back from the off-site copy"
    recover_mark "$1" folder "$3" || say "$state/recover-in-progress could not be written: cut after this, the off-site copy is fetched again"
  else
    compose run --rm --no-deps -T restore twes-backup folder-check || recover_cut "the backups' folder cannot be used as it is"
  fi
  why=$(backup_folder_ready) || recover_cut "$why"
}

recover_ask_database() { compose exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qtAX -c "$1"; }
# Waited for as long as its replay moves, as the migrate service does (infra/api/migrate.sh): a day's changes take longer
# than any fixed wait. Prints the moment of the last change replayed, in seconds, or nothing when it replayed none.
recover_replayed() {
  local tries=${TWES_REPLAY_TRIES:-300} said replaying at seen='' moment
  while ((tries > 0)); do
    if said=$(recover_ask_database "SELECT CASE WHEN pg_is_in_recovery() THEN 1 ELSE 0 END, coalesce(pg_last_wal_replay_lsn()::text, '-'), coalesce(floor(extract(epoch FROM pg_last_xact_replay_timestamp()))::bigint::text, '-')" 2>/dev/null); then
      IFS='|' read -r replaying at moment <<<"$said"
      if [[ "$replaying" == 0 ]]; then
        [[ ! "$moment" =~ ^[0-9]+$ ]] || echo "$moment"
        return 0
      fi
      if [[ "$at" != "$seen" ]]; then
        seen=$at tries=${TWES_REPLAY_TRIES:-300}
        say "the database is replaying the changes written after its backup, at $at" >&2
      fi
    fi
    tries=$((tries - 1))
    sleep "${TWES_REPLAY_BEAT:-1}"
  done
  return 1
}
# The database keeps the password it was backed up with: one the values changed since would stop the migrations. Tried
# from the container's own network address, as its socket and 127.0.0.1 ask for none; set from the file the container
# holds it in, never on a command line.
recover_password() {
  # shellcheck disable=SC2016 # the container's shell reads them
  ! compose exec -T postgres sh -c 'PGPASSWORD=$(cat /run/secrets/postgres_password) psql -h "$(hostname -i | cut -d" " -f1)" -U twes -d twes -qtAXc "SELECT 1"' > /dev/null 2>&1 || return 0
  say "the database was backed up under another POSTGRES_PASSWORD than the sealed keys hold: given theirs"
  # shellcheck disable=SC2016 # psql runs what is between its backquotes
  printf '%s\n' '\set given `cat /run/secrets/postgres_password`' "ALTER ROLE twes PASSWORD :'given';" \
    | compose_fed exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qX || recover_cut "the database did not take the sealed keys' POSTGRES_PASSWORD"
}
# A key kept from before a rotation leaves nobody with an authenticator able to sign in. It says so and goes on only if
# told to, as the shop's data is whole all the same; it fails then, for the list of what is left to say how they come back.
recover_authenticators() {
  local said code=0
  said=$(compose run -T --rm --no-deps migrate bin/console app:keys:check-mfa --no-interaction 2>&1) || code=$?
  ((code != 0)) || return 0
  if [[ "$said" != *"do not open with this APP_MFA_KEY"* ]]; then
    say "whether the stored authenticators open with the sealed keys could not be asked: $(tail -n 3 <<<"$said" | tr '\n' ' ')"
    return 0
  fi
  say "the sealed keys' APP_MFA_KEY is not the one the shop's authenticators were stored under: a copy sealed after it changed would hold the right one"
  [[ "$(ask "Type yes to go on without them, each person enrolling an authenticator again (anything else stops here, to be taken again from a later copy of the keys):")" == yes ]] \
    || recover_cut "stopped at the authenticators' key"
  return 1
}

recover_left() { # the last change replayed, the lost computer's Tailscale name and its public one, whether the authenticators' key was wrong, the files lost
  local n=0 files since="the last copy of the backups"
  [[ -z "$1" ]] || since="$(shop_day "$1") $(shop_time "$1")"
  left() { n=$((n + 1)); printf '  %d. %s\n' "$n" "$1"; }
  echo "What is left by hand, in this order:"
  left "Never start the lost computer's installation again if it comes back: two installations would number the same series
     twice."
  left "Tell the shop that what was written after $since is not here: it is entered again, and an invoice issued
     after it leaves a gap in its series to explain to their accountant."
  if [[ -n "$5" ]]; then
    files=$(wc -l <<<"$5")
    left "$files stored files were made after the last copy of the files and are lost: their documents are there, and no longer
     open their file. The invoice mailed to its client holds its PDF; a photo is taken again. docs/RUNBOOK.md « A stored
     file is lost » names them again:
$(head -n 20 <<<"$5" | sed 's/^/       /')$( ((files <= 20)) || printf '\n       and %d more' $((files - 20)))"
  fi
  left "The shop's phones and tills: open http://$(recall lan-host)/root.crt once on each and trust it, then
     https://$(recall lan-host): this computer has an authority of its own."
  [[ -z "$4" ]] || left "Each person who had an authenticator, the operator first: docs/RUNBOOK.md « Replace a lost authenticator »."
  [[ -z "$3" ]] || left "The internet: the router's port 443 now goes to this computer, port $(public_door_port), then twes public on $3; until then
     nothing answers there."
  [[ -z "$2" ]] || left "Tailscale: in its admin console, « Machines », remove the lost computer and give its name to this one
     ($2), or every passkey made at that address stops working; then twes tailscale on."
  scheduled_by_systemd || left "Schedule the start and the quarter-hour tick here (Windows: install.ps1; macOS: docs/START.md § 16)."
  [[ -n "$(value BACKUP_DIRECTORY)" ]] || left "The backups are on this computer's own disk: name a folder on a second one with BACKUP_DIRECTORY in
     $values, then twes start."
  left "Put $recover_sealed away from this computer again: whoever holds it and its passphrase opens every backup."
}
