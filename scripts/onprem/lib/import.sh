# SPDX-License-Identifier: AGPL-3.0-or-later
# twes import, sourced by scripts/onprem/twes after scripts/onprem/lib/export.sh: the installation an archive of
# twes export carries, set up on this computer as it ran on the other one.
#
# The archive is read back first with its passphrase (export_check: the sealed MANIFEST is its MAC, every member's
# sha256). Refused before anything is written: a release this checkout does not hold or that is newer than it (update
# the checkout first), a PostgreSQL major other than that release's database image, no images in the archive while
# the registry does not answer, and an installation already running here. Then that release, and no other, is set up:
# the release keys, the values, the deployment record and the state put back, the checkout moved to it, the backups'
# folder, the edge's authority, the database (pgBackRest, to the archive's final backup) and the files (restic)
# restored, the installation started, its documents' chains verified, its data checked, its counts compared with the
# MANIFEST's. A check that fails holds the installation. What a person does by hand after a move ends it, as a list.
#
# Given the export a reset cut short kept aside (state/reset-in-progress names it), the same road takes this computer's
# own installation back as it was: its backups' folder kept, the backups moved back from where the reset put them, and
# what the reset had begun beside them moved aside, never deleted.

import_installation() { # archive
  local archive=$1 passphrase release tag commit major want label counts now_counts image images=() opened code why importing=1 retake='' undone='' left
  local folder folder_id fixed='' images_from='twes export --with-images on the other computer, or the network here' kept='the other computer still has it all'
  # An import cut short once it began writing left its marker: the same command takes it again from the start.
  [[ ! -f "$state/import-in-progress" ]] || retake=1
  [[ ! -f "$state/reset-in-progress" ]] || undone=$(sed -n 1p "$state/reset-in-progress")
  [[ ! -f "$values" || -z "$(running)" || -f "$state/import-in-progress" || -n "$undone" ]] \
    || refuse "an installation runs here: twes import sets up a computer that has none; nothing imported"
  [[ ! -f "$state/recover-in-progress" ]] || refuse "$(recover_cut_said)"
  # Its values gone but its database here, this is no blank computer: the archive would go over data newer than it.
  left=$([[ -n "$retake$undone" ]] || left_database)
  [[ -z "$left" ]] \
    || refuse "this computer holds a twes-in database already (the Docker volume $left), newer than the archive if the shop ran here: when only its values are lost, open the keys twes escrow sealed to $values (gpg --decrypt), then twes install; when it is of no use, remove that volume, then twes import again; nothing imported"
  export_readable "$archive"
  # Any other archive would be set over what the reset left of this installation, and its own way back lost with it.
  [[ -z "$undone" || "$(tar -xOf "$archive" reset-record.json 2>/dev/null)" == *"\"backupsAside\":\"$undone\""* ]] \
    || refuse "a reset was cut short here, which only its own export takes back: twes import $(sed -n 2p "$state/reset-in-progress"); nothing imported"
  import_archive=$(realpath "$archive")
  if [[ -n "$undone" ]]; then
    # Its drive away, Docker would make the backups' folder on this computer's own disk, and what is put there, the
    # folder's name with it, would pass for the backups from then on.
    why=$(backup_folder_ready) || refuse "$why: $(import_drive_back); nothing imported"
    images_from='the network here, then twes import again' kept="the export kept aside has it all: keep $import_archive until then"
  fi
  # Where its log goes from the first line it says, the values' folder readable by this account alone.
  mkdir -p "$state"; chmod 700 "$(dirname "$values")"
  # Its plain parts (the values, the authority) live in this computer's TMPDIR while they are put in place.
  trap 'import_ended $?' EXIT
  import_work=$(mktemp -d -t twes-import.XXXXXX)
  passphrase=$(ask "The export's passphrase:" secret) || exit 1
  export_check "$archive" "$passphrase"

  release=$(sed -n 's/^release //p' <<<"$export_manifest")
  tag=${release%% *} commit=${release#* }
  major=$(sed -n 's/^postgres-major //p' <<<"$export_manifest")
  label=$(sed -n 's/^backup-label //p' <<<"$export_manifest")
  counts=$(sed -n 's/^counts //p' <<<"$export_manifest")
  [[ "$tag" =~ ^v[0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]+$ && "$commit" =~ ^[0-9a-f]{40}$ ]] \
    || refuse "the archive's installation ran no release ($release): only a release is set up again; nothing imported"
  if [[ "$(git -C "$root" rev-parse -q --verify "refs/tags/$tag^{commit}")" != "$commit" ]]; then
    fetch_releases || say "the releases could not be read (no network?): the tags already here decide"
  fi
  [[ "$(git -C "$root" rev-parse -q --verify "refs/tags/$tag^{commit}")" == "$commit" ]] \
    || refuse "the archive comes from $tag, which this checkout does not hold: git fetch --tags with the network, then twes import again; nothing imported"
  git -C "$root" merge-base --is-ancestor "$commit" HEAD \
    || refuse "the archive comes from $tag, newer than this checkout ($(git -C "$root" describe --tags --always HEAD)): git pull it first, then twes import again; nothing imported"
  want=$(git -C "$root" show "$commit:infra/postgres/Dockerfile" | sed -n 's/^FROM postgres:\([0-9][0-9]*\)[.-].*/\1/p' | head -n 1)
  [[ -n "$major" && "$major" == "$want" ]] \
    || refuse "the archive's database is PostgreSQL ${major:-?}, and $tag runs PostgreSQL ${want:-?}: its data cannot be read there; nothing imported"

  # The keys the archive carries are the ones its installation pinned, sealed in with the rest: the release is taken
  # only if they verify it.
  mkdir -m 700 "$import_work/keys"
  tar -xOf "$archive" release-keys.tar | tar -C "$import_work/keys" -xf - || refuse "the release keys could not be read; nothing imported"
  why=$(keys=$import_work/keys; unsigned "$tag")
  [[ -z "$why" ]] || refuse "$why: nothing imported"

  if tar -tf "$archive" images.tar > /dev/null 2>&1; then
    tar -xOf "$archive" images.tar | docker load > /dev/null || refuse "docker could not load the archive's images; nothing imported"
  fi
  # Each of the release's asked by the digest deploy.sh starts it under, whichever way it came: an archive an earlier
  # release made holds images without a name, and one this Docker took under another digest starts nothing.
  mapfile -t images < <(git -C "$root" for-each-ref --format='%(contents)' "refs/tags/$tag" | sed -n 's/^TWES_\(API\|WEB\|DATABASE\)_IMAGE=//p')
  ((${#images[@]} == 3)) || refuse "$tag names no images; nothing imported"
  for image in "${images[@]}"; do
    # Named by its digest, so one already here is the one wanted: the installation a reset left needs no network.
    docker image inspect "$image" > /dev/null 2>&1 || docker pull -q "$image" > /dev/null \
      || refuse "neither the archive nor the registry gave $image: $images_from; nothing imported"
  done

  say "import: $tag, PostgreSQL $major, the backup $label"
  opened=$import_work/values.env
  export_open "$passphrase" <(tar -xOf "$archive" values.env.gpg) "$opened" || refuse "the values could not be opened; nothing imported"
  [[ "$(awk 'index($0, "TWES_INSTALL=") == 1 { v = substr($0, 14) } END { print v }' "$opened")" == onprem ]] \
    || refuse "the archive's values are not a shop's (TWES_INSTALL=onprem); nothing imported"
  # The move to the archive's release would carry local changes along or stop half way; deploy.sh refuses them anyway.
  # Read without git's optional lock, which a status killed while refreshing the index would leave behind. Not asked of
  # an import taken again: what its own cut checkout half wrote reads as local changes.
  [[ -n "$retake" || -z "$(git -C "$root" --no-optional-locks status --porcelain --untracked-files=no)" ]] \
    || refuse "this checkout has local changes (git -C $root status): the move to $tag would stop on them; nothing imported"
  # Its backups' folder is where it is now, which a drive back under another name moved since the export.
  if [[ -n "$undone" ]]; then
    folder=$(value BACKUP_DIRECTORY) folder_id=$(value BACKUP_FOLDER_ID)
    (values=$opened; set_value BACKUP_DIRECTORY "$folder" && set_value BACKUP_FOLDER_ID "$folder_id") || refuse "nothing imported"
  fi
  # From here on it writes: held, so no tick, update or start acts on half an installation (its own start, which
  # `importing` names, passes), until the checks below have passed.
  hold on > /dev/null
  put import-in-progress "$tag"$'\n'"$import_archive" \
    || { [[ -n "$retake$undone" ]] || hold off > /dev/null; refuse "$state could not be written (is the disk full?): nothing imported"; }
  [[ ! -f "$values" ]] || cp -p "$values" "$values.before-import-$(date -u -d "@$(now)" +%Y%m%d-%H%M%S)"
  # twes defines install() (the shop's setup), which a bare `install` would run: coreutils' is asked for by name. Beside
  # the file, then over it: a full disk must not leave the one holding every key cut.
  command install -m 600 "$opened" "$values.new.$$"
  mv -f "$values.new.$$" "$values"
  zone_read
  rm -f "$opened"
  # The other computer's backups' folder (a drive of its own) is not this one's: the backups go to this computer's
  # Docker volume until a folder is named here again.
  if [[ -z "$undone" && -n "$(value BACKUP_DIRECTORY)" ]]; then
    set_value BACKUP_DIRECTORY ''
    set_value BACKUP_FOLDER_ID ''
  fi
  # Nor is the address its router kept for it: this computer's own is read at each start until one is fixed here.
  if [[ -z "$undone" && -n "$(value LAN_HOST)" ]]; then
    fixed="
     The other computer's fixed address was not kept: once the router keeps one for this computer, give it as LAN_HOST in
     $values, then twes start."
    set_value LAN_HOST ''
  fi
  mkdir -p "$keys" "$records"; chmod 700 "$keys"
  cp -a "$import_work/keys/." "$keys/"
  tar -xOf "$archive" releases.tar | tar -C "$records" -xf -
  tar -xOf "$archive" state.tar | tar -C "$state" "${ticks_own[@]/#/--exclude=./}" -xf -
  # Taken again after a cut, the installation held since: this import is the checkout's only writer, so what stands in
  # its way is the cut's own.
  if [[ -n "$retake" ]]; then checkout_back "$commit"; else git -C "$root" checkout --quiet --detach "$commit"; fi
  # The phones knew the other computer's address, which its state brought: its start tells them this one's.
  keep_address_told
  put lan-host "$(lan_address)" || import_cut "$state/lan-host could not be written"
  # Taken again after a cut inside its start, the stack is up (or back at boot): every container stopped first, as
  # docs/RUNBOOK.md « Restore a shop » does, never restored under a running database. Nothing to stop the first time.
  compose stop < /dev/null || import_cut "the containers could not be stopped for the restore"

  # Asked again: the images may have taken minutes to come, and the drive is one a person unplugs.
  why=$(backup_folder_ready) || import_cut "$why ($(import_drive_back))"
  import_backups "$archive" "$undone"
  if tar -tf "$archive" ca.tar.gpg > /dev/null 2>&1; then
    export_open "$passphrase" <(tar -xOf "$archive" ca.tar.gpg) "$import_work/ca.tar" || import_cut "the edge's authority could not be opened"
    # The edge's own entrypoint is `sh -c` (compose.onprem.yaml), which would take `sh` alone for its command string.
    compose_fed run -T --rm --no-deps --entrypoint sh edge -c 'mkdir -p /data/caddy/pki/authorities && tar -C /data/caddy/pki/authorities -xf -' < "$import_work/ca.tar" \
      || import_cut "the edge's authority could not be put back"
    rm -f "$import_work/ca.tar"
  fi
  compose run --rm --no-deps restore gosu postgres pgbackrest --stanza=twes --spool-path=/tmp "--set=$label" --type=immediate \
    --target-action=promote --delta restore < /dev/null || import_cut "the database could not be restored from the backup $label"
  # The files of that very backup; before-update for one made before its files carried its label.
  restored_files "$label" before-update || import_cut "the files could not be restored"
  start

  why=''
  compose exec -T api bin/console app:invoices:verify-chain --no-interaction || why="the issued documents' chains do not verify"
  [[ -n "$why" ]] || why=$(data_held)
  if [[ -z "$why" ]]; then
    code=0
    now_counts=$(compose exec -T api bin/console app:fiscal:inventory --summary --no-interaction) || code=$?
    ((code == 0 || code == 3)) && [[ "$now_counts" == "$counts" ]] \
      || why="the database holds ${now_counts:-what could not be counted}, the archive ${counts:-no count}"
  fi
  if [[ -n "$why" ]]; then
    # Set up whole, so no longer an import to take again; still held, as it has been since it began writing.
    rm -f "$state/import-in-progress" "$state/reset-in-progress"
    refuse "imported, but $why: the installation is held until it is understood (twes hold off then); $kept"
  fi
  [[ -z "$undone" ]] || printf '%s undone backupsAside=%s export=%s\n' "$(date -u -d "@$(now)" +%Y-%m-%dT%H:%M:%SZ)" "$undone" "$import_archive" >> "$(dirname "$values")/resets.log" \
    || say "$(dirname "$values")/resets.log could not be written (is the disk full?): it does not say that the reset was undone"
  rm -f "$state/import-in-progress" "$state/reset-in-progress" "$state/hold"
  echo "$(date -u -d "@$(now)" +%Y-%m-%dT%H:%M:%SZ) imported $tag from $(sed -n 's/^host //p' <<<"$export_manifest") $(basename "$archive")" >> "$state/imports" \
    || say "$state/imports could not be written (is the disk full?): this import is not in it"
  say "imported: $tag, $counts, the chains verified and the data checked"
  if [[ -n "$undone" ]]; then
    say "the installation is back as it was before the reset; the reset may be run again"
    return 0
  fi
  cat >&2 <<EOF
What is left by hand, in this order:
  1. Switch the other computer's installation off for good (on it: twes hold on): two installations would number the
     same series twice.
  2. The shop's phones and tills: open https://$(cat "$state/lan-host") once; the authority they trust came along.$fixed
  3. Schedule the start at boot and the quarter-hour tick here: twes schedule (Windows: install.ps1).
  4. The backups now go to this computer's Docker volume: name a second disk with BACKUP_DIRECTORY in $values, then
     twes start; the off-site copy follows as it was (twes status says it).
  5. Tailscale, if the shop had it: in its admin console, « Machines », remove the old computer and give its name to this
     one, or every passkey made at that address stops working; then twes tailscale on. The public address, if any: point it here.
EOF
}
import_drive_back() { echo "plug its drive back in, or name the folder in BACKUP_DIRECTORY, in $values, if its path changed; then the same twes import again"; }
# The backups in their folder. After a cut reset they are still in it, moved aside whole or not yet moved, so they are
# taken from there: the archive's copy over a stanza the reset had begun would mix two histories. Taken again after a cut,
# what is back in place stays. An aside folder no longer there (4) leaves the archive's own.
import_backups() { # archive, the folder a cut reset moved the backups to or nothing
  local code=4
  if [[ -n "$2" ]]; then
    code=0
    compose run -T --rm --no-deps restore sh -c "set -e; new=/backup/after-$2; for d in pgbackrest restic; do if [ -e /backup/$2/\$d ]; then if [ -e /backup/\$d ]; then mkdir -p \$new; mv /backup/\$d \$new/\$d; fi; mv /backup/$2/\$d /backup/\$d; fi; done; if [ -e /backup/pgbackrest ] && [ -e /backup/restic ]; then exit 0; else exit 4; fi" \
      || code=$?
    ((code == 0 || code == 4)) || import_cut "the backups could not be taken back from $2 in their folder"
  fi
  ((code == 4)) || return 0
  compose_fed run -T --rm --no-deps restore sh -c 'tar -C /backup -xf -' < <(tar -xOf "$1" backup.tar) \
    || import_cut "the backups could not be put in their folder"
}
# What a computer's ticks and starts note of that computer: when it started, woke and ticked, how its clock stands, the
# unhealthy episode open, how long each step was late there, what was told that day. Read on another one, they would keep
# its first alerts silent (an episode already open, a day already told) or raise one it did not earn (a step late by the
# other's hours). Left out here rather than at the export, so an archive written by an earlier release is read the same.
# What the shop knows stays: the releases refused, failed or told, the address its phones saved, the alerts waiting.
ticks_own=(started-at woke-at last-tick due-ahead clock-off clock-unread unhealthy health.json health.header self-restarts
  failing-before releases-read releases-unread backup-stopped 'backup-late-*' 'backup-failed-*' 'sign-*' units-told
  checkout-told folder-told folder-reopened offsite-told public-told public-wrong tailnet-told escrow-told yearly-told
  hold-told update-tried security-tried)
import_work='' import_archive='' import_told=''
import_cut() { import_told=1; refuse "$1: the installation is held, half set up; twes import $import_archive again takes it from the start"; }
# Any other step failing once it wrote (set -e, or a refusal inside start) says the same, from the EXIT trap.
import_ended() { # exit status
  rm -rf "$export_check_work" "$import_work"
  (($1 == 0)) || [[ -n "$import_told" || ! -f "$state/import-in-progress" ]] \
    || echo "twes: refused — the import stopped half way: the installation is held, half set up; twes import $import_archive again takes it from the start" >&2
}
