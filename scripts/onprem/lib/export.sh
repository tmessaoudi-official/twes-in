# SPDX-License-Identifier: AGPL-3.0-or-later
# twes export and twes verify-export, sourced by scripts/onprem/twes, whose helpers (say, refuse, ask, compose, value,
# running, tag_of, hold, on_hold) and folders (values, state, records, keys) they use.
#
# One archive carries what moving the installation to another computer needs and no backup alone holds: the backup
# folder with a final backup made for it, the values (every key slot among them, APP_MFA_KEY first) sealed with a
# passphrase of the person's own (gpg --symmetric), the pinned release keys, the deployment record, the script's state,
# the edge's local authority sealed the same way when there is one, and the images with --with-images. Its MANIFEST
# names the release, PostgreSQL's major, the last migration, the backup's label, the key slots' names, the counts of
# what the database holds (app:fiscal:inventory) and the sha256 of every member; MANIFEST.gpg is the MANIFEST sealed with
# the same passphrase, so only who holds it could have written a MANIFEST that verifies: the archive's MAC.

# What every archive holds; ca.tar.gpg and images.tar only when there is a local authority, or when asked for.
export_members=(counts.json values.env.gpg backup.tar releases.tar state.tar release-keys.tar)
export_optional=(ca.tar.gpg images.tar reset-record.json)
# Read by the EXIT trap, after the function's own variables are gone.
export_work='' export_held='' export_plain=''

# A passphrase reaches gpg through a file of mode 600 and a keyring of its own, never the command line nor the person's
# own keyring; the file and the keyring go with the call.
export_gpg() { # passphrase, then gpg's arguments
  local home pass status=0 secret=$1; shift
  home=$(mktemp -d -t twes-export-gpg.XXXXXX)
  pass=$home/pass
  (umask 077 && printf '%s' "$secret" > "$pass")
  GNUPGHOME=$home gpg --batch --quiet --no-tty --no-symkey-cache --pinentry-mode loopback --passphrase-file "$pass" "$@" || status=$?
  GNUPGHOME=$home gpgconf --kill all 2>/dev/null || true # gpgconf may find no agent to stop: nothing was started then
  rm -rf "$home"
  return "$status"
}
export_seal() { export_gpg "$1" --symmetric --cipher-algo AES256 --output "$3" "$2"; } # passphrase, file, sealed file
export_open() { export_gpg "$1" --decrypt --output "$3" "$2"; }                         # passphrase, sealed file, file

# A new passphrase, asked twice; what is asked and what a refusal leaves are the caller's.
new_passphrase() { # prompt, what was not done
  local first second
  first=$(ask "$1" secret)
  ((${#first} >= 12)) || refuse "a passphrase of 12 characters at least: $2"
  second=$(ask "Again:" secret)
  [[ "$first" == "$second" ]] || refuse "the two passphrases differ: $2"
  printf '%s' "$first"
}
export_passphrase() { new_passphrase "A passphrase to seal the values and the authority with (12 characters at least; the new computer asks it):" "nothing exported"; }

# The names of the values that are keys, never their values: what a move must carry or lose every secret sealed under it.
export_key_slots() {
  awk -F= '$1 ~ /^[A-Z0-9_]+$/ && $1 ~ /(_KEY|_SECRET|_PASSPHRASE|_PASSWORD|_TOKEN)$/ && $2 != "" { print $1 }' "$values" | sort -u | tr '\n' ' ' | sed 's/ $//'
}

export_installation() { # folder, --with-images or nothing
  local folder=$1 images=${2:-} passphrase
  export_ready "$folder" "no export"
  passphrase=$(export_passphrase) || exit 1
  # Held while it reads, so neither tick nor an update restarts or moves the installation under it; the hold is given
  # back however the export ends, and anything recorded after the final backup stays here. An export cut short (the
  # computer switched off, the process killed) leaves its mark, this boot and this process, by which on_hold gives the
  # hold back rather than keep the shop shut.
  trap 'rm -rf "$export_work" "$export_plain"; [[ -z "$export_held" ]] || hold off >/dev/null' EXIT
  hold on >/dev/null
  export_held=yes
  export_hold_marked
  export_write "$folder" "$images" "$passphrase" ''
}

# The hold's mark: this boot and this process, which on_hold gives the hold back by once either is gone.
export_hold_marked() { put export-hold "$(cat /proc/sys/kernel/random/boot_id) $$" || refuse "$state could not be written (is the disk full?)"; }

# What an export needs before it asks anything: a folder to write, a release running, no hold, the backups' folder,
# APP_MFA_KEY among the values. A caller holding the installation itself (twes reset) asks this before its own hold.
export_ready() { # folder, what is refused (« no export », « no reset »)
  local why
  [[ -d "$1" && -w "$1" ]] || refuse "$1 is not a folder this account can write: $2"
  [[ -n "$(running)" ]] || refuse "nothing is deployed here: $2"
  ! on_hold || refuse "$(held_why "$2 until twes hold off")"
  # Its record would travel in state.tar, and the new computer's first start would take it back to this one's backup.
  [[ ! -s "$state/update-in-progress" ]] || refuse "an update was cut short here, which twes start takes back first: $2"
  why=$(backup_folder_ready) || refuse "$why: $2 without it, as an export backs up first"
  [[ " $(export_key_slots) " == *" APP_MFA_KEY "* ]] || refuse "the values hold no APP_MFA_KEY: an export without it loses every authenticator: $2"
}

# The archive written under a hold its caller took: its path is left in export_archive. A reset carries its own record
# (reset-record.json) as one more member the MANIFEST names.
export_archive=''
# The images by a name the new computer finds them under. A release names each by its digest (name@sha256:…), and Docker
# saves an image asked for that way with no name at all: loaded, nothing answers to it. So each is given a tag of its own
# for the time of the copy, and the archive is read back: a Docker that keeps images its older way writes them under
# another digest, which the new computer would refuse.
export_images() { # file, images
  local file=$1 image tag index names=() given=()
  shift
  for image in "$@"; do
    [[ "$image" == *@sha256:* ]] || { names+=("$image"); continue; }
    tag=${image%@*}
    [[ "${tag##*/}" != *:* ]] || tag=${tag%:*}
    tag+=:twes-${image##*@sha256:}
    docker tag "$image" "$tag" || refuse "docker could not name $image for the copy: nothing exported"
    names+=("$tag") given+=("$tag")
  done
  docker save -o "$file" "${names[@]}" || refuse "docker could not save the images: nothing exported"
  index=$(tar -xOf "$file" index.json) || refuse "docker's copy of the images could not be read back: nothing exported"
  for image in "$@"; do
    [[ "$image" != *@sha256:* || "$index" == *"${image##*@}"* ]] \
      || refuse "this Docker does not keep $image under its digest (its older image store), so another computer could not start from the copy: twes export without --with-images, the new computer then takes them from the network; nothing exported"
  done
  # The copy's own names go last: an older image store, refused above, drops an image's digest with its last name, and the
  # shop would find its release gone at the next start.
  ((${#given[@]} == 0)) || docker rmi "${given[@]}" > /dev/null || say "the names given to the images for the copy stay here: ${given[*]}"
}

export_write() { # folder, --with-images or nothing, passphrase, a record to carry or nothing
  local folder=$1 images=$2 passphrase=$3 record=${4:-} present=() list=() commit tag label major migration counts summary code slots stamp work archive member
  commit=$(running)
  tag=$(tag_of "$commit")
  slots=$(export_key_slots)
  stamp=$(date -u -d "@$(now)" +%Y%m%d-%H%M%S)
  umask 077
  work=$(mktemp -d "$folder/.twes-export.XXXXXX")
  export_work=$work

  say "export: a final backup first"
  label=$(compose exec -T backup twes-backup before-update | sed -n 's/.*before-update: //p' | tail -n 1) || label=''
  [[ "$label" =~ ^[0-9]{8}-[0-9]{6}F(_[0-9]{8}-[0-9]{6}[DI])?$ ]] || refuse "the final backup was not made: nothing exported"
  major=$(compose exec -T postgres sh -c 'cat "$PGDATA/PG_VERSION"' | tr -d '[:space:]') || major=''
  [[ "$major" =~ ^[0-9]+$ ]] || refuse "PostgreSQL's major version could not be read: nothing exported"
  # Read as the schema's owner: the migrations' commands run on its connection, whose address the api is never given,
  # so `doctrine:migrations:current` there reads the development default. Versions sort as Doctrine orders them.
  migration=$(compose exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qtAX \
    -c 'SELECT version FROM doctrine_migration_versions ORDER BY version DESC LIMIT 1' | tr -d '[:space:]') || migration=''
  [[ -n "$migration" ]] || refuse "the database's last migration could not be read: nothing exported"
  code=0
  counts=$(compose exec -T api bin/console app:fiscal:inventory --json --no-interaction) || code=$?
  ((code == 0 || code == 3)) || refuse "the database could not be counted (app:fiscal:inventory exited $code): nothing exported"
  printf '%s\n' "$counts" > "$work/counts.json"
  # The same counts in one line the shell reads, which twes import compares once it has restored.
  code=0
  summary=$(compose exec -T api bin/console app:fiscal:inventory --summary --no-interaction) || code=$?
  ((code == 0 || code == 3)) && [[ "$summary" =~ ^fiscal-records=[0-9]+\ fiscal-companies=[0-9]+\ companies=[0-9]+$ ]] \
    || refuse "the database could not be counted (app:fiscal:inventory --summary exited $code): nothing exported"

  # Under the steps' lock, so no step writes there meanwhile; the database still archives a change now and then, which tar
  # says by its status 1 (« file changed as we read it »): a segment more or less after the final backup, which it does
  # not need. Any other failure is one.
  code=0
  compose exec -T backup flock /tmp/twes-backup.lock tar -C /backup -cf - . > "$work/backup.tar" || code=$?
  # Docker says 1 too, when it reaches no container: the copy is taken only once read back holding the final backup.
  ((code == 0)) || { ((code == 1)) && [[ "$(tar -tf "$work/backup.tar" | awk -v want="/backup/twes/$label/" 'index($0, want) { found = 1 } END { print found }')" == 1 ]]; } \
    || refuse "the backup folder could not be read (tar exited $code): nothing exported"
  # Nothing secret is ever written plain where the archive goes, a USB stick as often as not, where neither a mode nor
  # a delete keeps the bytes: the values are sealed from their own file, the authority from this computer's TMPDIR.
  export_seal "$passphrase" "$values" "$work/values.env.gpg" || refuse "gpg could not seal the values: nothing exported"
  tar -C "$records" -cf "$work/releases.tar" .
  # The export's own hold stays here: a computer given this state would otherwise start held. So do the secrets this
  # folder may hold, as the archive carries it plain: the monitor's token an earlier release kept there, and the mail
  # account's password beside a mail whose sending was cut.
  tar -C "$state" --exclude='./*.lock' --exclude=./hold --exclude=./export-hold --exclude=./health.header \
    --exclude='./pending-mails/*.netrc' --exclude='./*.new.*' -cf "$work/state.tar" .
  tar -C "$keys" --exclude='./S.*' -cf "$work/release-keys.tar" .
  # The edge's local authority, which the shop's phones trust: carried, sealed, so they keep trusting the new computer.
  # An edge that never made one answers tar's « No such file », said nowhere: there is no authority to carry then.
  export_plain=$(mktemp -t twes-export-ca.XXXXXX)
  if compose exec -T edge tar -C /data/caddy/pki/authorities -cf - local > "$export_plain" 2>/dev/null && [[ -s "$export_plain" ]]; then
    export_seal "$passphrase" "$export_plain" "$work/ca.tar.gpg" || refuse "gpg could not seal the authority: nothing exported"
  fi
  rm -f "$export_plain"
  if [[ "$images" == --with-images ]]; then
    mapfile -t list < <(compose config --images)
    ((${#list[@]})) || refuse "the release's images could not be listed: nothing exported"
    export_images "$work/images.tar" "${list[@]}"
  fi
  [[ -z "$record" ]] || cp "$record" "$work/reset-record.json"

  {
    echo "format twes-export 1"
    echo "created $(date -u -d "@$(now)" +%Y-%m-%dT%H:%M:%SZ)"
    echo "host $(uname -n)"
    echo "release ${tag:--} $commit"
    echo "postgres-major $major"
    echo "migration $migration"
    echo "backup-label $label"
    echo "key-slots $slots"
    echo "counts $summary"
    for member in "${export_members[@]}" "${export_optional[@]}"; do
      [[ ! -f "$work/$member" ]] || echo "sha256 $(sha256sum "$work/$member" | cut -d' ' -f1) $member"
    done
  } > "$work/MANIFEST"
  export_seal "$passphrase" "$work/MANIFEST" "$work/MANIFEST.gpg" || refuse "gpg could not seal the MANIFEST: nothing exported"

  archive=$folder/twes-export-$(uname -n)-$stamp.tar
  present=()
  for member in "${export_members[@]}" "${export_optional[@]}"; do [[ ! -f "$work/$member" ]] || present+=("$member"); done
  # Its last gigabytes may still wait in this computer's memory, and what comes next is to unplug that drive, or to remove
  # what the archive keeps: on the drive before it takes its name, and its name before it is said.
  tar -C "$work" -cf "$archive.part" MANIFEST MANIFEST.gpg "${present[@]}" && sync "$archive.part" && mv -f "$archive.part" "$archive" \
    && (cd "$folder" && sha256sum "$(basename "$archive")" > "$(basename "$archive").sha256") && sync "$archive.sha256" "$folder" \
    || { rm -f "$archive.part" "$archive" "$archive.sha256"; refuse "the archive could not be written whole to $folder (the drive full, failing or unplugged?): nothing exported"; }
  rm -rf "$work"
  export_work='' export_archive=$archive
  say "exported to $archive (sha256 in $(basename "$archive").sha256): the backup $label, release ${tag:-$commit}, PostgreSQL $major; keep the passphrase apart from the archive, the new computer asks it"
}

# The archive read back: its MANIFEST unsealed with the passphrase and equal to the one beside it, every member it
# names present with its sha256, every required member there, and nothing it does not name. Only the two MANIFESTs are
# unpacked; each member is read through sha256sum where it lies, as a shop's backups may be larger than TMPDIR.
verify_export() { # archive
  local passphrase
  export_readable "$1"
  trap 'rm -rf "$export_check_work"' EXIT
  passphrase=$(ask "The export's passphrase:" secret) || exit 1
  export_check "$1" "$passphrase"
}
export_readable() { # archive
  [[ -f "$1" ]] || refuse "$1 is not a file"
  tar -tf "$1" > /dev/null 2>&1 || refuse "$1 is not an archive tar reads"
}
# Read back by whoever holds the passphrase already, as twes reset does with the archive it just wrote; its folder in
# TMPDIR is in export_check_work for its caller's EXIT trap, as a refusal ends the script.
export_check_work='' export_manifest=''
export_check() { # archive, passphrase
  local archive=$1 passphrase=$2 work member name sum inside=() listed=() problems=()
  mapfile -t inside < <(tar -tf "$archive") && ((${#inside[@]})) || refuse "$archive is not an archive tar reads"
  [[ " ${inside[*]} " == *" MANIFEST "* && " ${inside[*]} " == *" MANIFEST.gpg "* ]] || refuse "$archive holds no sealed MANIFEST: not a twes export"
  work=$(mktemp -d -t twes-verify.XXXXXX)
  export_check_work=$work
  tar -C "$work" -xf "$archive" MANIFEST MANIFEST.gpg || refuse "the MANIFEST of $archive could not be read"
  export_open "$passphrase" "$work/MANIFEST.gpg" "$work/MANIFEST.opened" || refuse "the passphrase does not open the MANIFEST: a wrong passphrase, or an archive changed"
  cmp -s "$work/MANIFEST" "$work/MANIFEST.opened" || problems+=("the MANIFEST was changed after it was sealed")
  while read -r sum name; do
    [[ -n "$name" ]] || continue
    listed+=("$name")
    if [[ " ${inside[*]} " != *" $name "* ]]; then problems+=("$name is named by the MANIFEST and missing")
    elif [[ "$(tar -xOf "$archive" "$name" | sha256sum | cut -d' ' -f1)" != "$sum" ]]; then problems+=("$name was changed after the MANIFEST")
    fi
  done < <(awk '$1 == "sha256" { print $2, $3 }' "$work/MANIFEST.opened")
  for member in "${export_members[@]}"; do
    [[ " ${listed[*]} " == *" $member "* ]] || problems+=("$member is missing from the MANIFEST")
  done
  for member in "${inside[@]}"; do
    case "$member" in MANIFEST | MANIFEST.gpg) continue ;; esac
    [[ " ${listed[*]} " == *" $member "* ]] || problems+=("$member is in the archive and not in the MANIFEST")
  done
  if ((${#problems[@]})); then
    printf 'twes: %s\n' "${problems[@]}" >&2
    refuse "$archive does not verify: ${#problems[@]} problem(s) above"
  fi
  grep -v '^sha256 ' "$work/MANIFEST.opened"
  export_manifest=$(cat "$work/MANIFEST.opened")
  rm -rf "$work"
  export_check_work=''
  say "verified: $archive, ${#listed[@]} members as sealed"
}
