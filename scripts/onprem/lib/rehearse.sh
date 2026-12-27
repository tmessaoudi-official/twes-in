# SPDX-License-Identifier: AGPL-3.0-or-later
# twes rehearse, sourced by scripts/onprem/twes: a release tried on this shop's own data before the shop takes it. Its
# latest backup is restored beside the installation, into containers, volumes and closed networks of their own
# (compose.rehearsal.yaml); the release's own migrations run on it, then every constraint they left unchecked is checked
# against the rows, the application's data check and the documents' chains read it, the start's own steps are asked, and
# somebody signs in. The installation goes on meanwhile: nothing of it is stopped, written or answered for.
#
# Given a release tag, which the pinned key must verify, its images by the digests the tag names; or a commit no tag names
# yet, which the same key must have signed, its images those published for it where the running release's came from. Run
# from the shop's checkout, or, while the release running there has no such command, from a clone at the commit tried,
# TWES_VALUES naming the shop's values.
#
# Proven, it writes rehearsals/<tree>.ok beside the values: the tree and the three digests tried, which
# scripts/release/tag-release.sh asks for before it tags that tree. Not tried: the web tier, the edge and the workers
# (the copy holds the mails the shop still had to send), and the stored files, which stay in their backup.

rehearsal_project=twes-rehearsal
rehearsal=$(dirname "$values")/rehearsal
rehearsed=$(dirname "$values")/rehearsals
declare -A rehearsal_image=()
rehearsal_red=()
# In the environment, which compose reads before the values: no mail account, no name outside, no monitor.
rehearsal_env=(MAILER_DSN=null://null MAILER_SENDER=rehearsal@twes.invalid LAN_HOST=192.0.2.1 TAILNET_HOST= PUBLIC_HOST=
  MONITOR_URL= SENTRY_DSN= BACKUP_OFFSITE=off "TWES_REHEARSAL_BACKUPS=${COMPOSE_PROJECT_NAME:-twes-in}_backup-local")

rehearsal_compose() {
  (cd "$rehearsal/release" && env "${rehearsal_env[@]}" "TWES_API_IMAGE=${rehearsal_image[api]}" \
    "TWES_WEB_IMAGE=${rehearsal_image[web]}" "TWES_DATABASE_IMAGE=${rehearsal_image[database]}" \
    docker compose -p "$rehearsal_project" --env-file "$rehearsal/install.env" -f compose.yaml -f compose.prod.yaml \
    -f compose.backup.yaml -f compose.backup-local.yaml -f compose.onprem.yaml -f compose.release.yaml \
    -f "$root/compose.rehearsal.yaml" "$@")
}
rehearsal_php() { # guard | backups, over its input, in a container that reaches nothing
  docker run --rm -i --network none --entrypoint php "${rehearsal_image[api]}" -r "$(sed 1d "$root/scripts/onprem/lib/rehearse.php")" "$@"
}
rehearsal_sql() { rehearsal_compose exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qtAXc "$1" < /dev/null; }

# By the project's name alone, so what a power cut left of an earlier one goes as well, whatever release it tried.
rehearsal_gone() {
  local left
  docker compose -p "$rehearsal_project" down --volumes --remove-orphans > /dev/null 2>&1 || true # said below, by what is left
  docker volume ls -q --filter "label=com.docker.compose.project=$rehearsal_project" | xargs -r docker volume rm -f > /dev/null 2>&1 || true # the same
  rm -rf "${rehearsal:?}"
  left=$({ docker ps -aq --filter "label=com.docker.compose.project=$rehearsal_project"; docker volume ls -q --filter "label=com.docker.compose.project=$rehearsal_project"; } | tr '\n' ' ') || left='what Docker did not name'
  [[ -z "$left" ]] || say "rehearse: a copy of the shop's data is still here ($left): twes rehearse again, or docker compose -p $rehearsal_project down --volumes"
}

# The commit to try and its images, their digests read.
rehearsal_release() { # release tag or commit
  local asked=$1 line part prefix='' reference said names=''
  if [[ "$asked" =~ ^v[0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]+$ ]]; then
    fetch_releases || say "rehearse: the releases could not be read (no network?): the tags already here decide"
    git -C "$root" rev-parse -q --verify "refs/tags/$asked" > /dev/null || refuse "no release $asked here"
    said=$(unsigned "$asked")
    [[ -z "$said" ]] || refuse "$said"
    rehearsal_commit=$(git -C "$root" rev-parse "refs/tags/$asked^{commit}")
    names=$(git -C "$root" for-each-ref --format='%(contents)' "refs/tags/$asked")
  elif [[ "$asked" =~ ^[0-9a-f]{40}$ ]]; then
    git -C "$root" cat-file -e "$asked^{commit}" 2> /dev/null || git -C "$root" fetch --quiet origin "$asked" \
      || refuse "the commit $asked is neither here nor given by the repository"
    keyring git -C "$root" verify-commit "$asked" > /dev/null 2>&1 \
      || refuse "$asked is not signed by the release key pinned here, and it would run on the shop's data"
    rehearsal_commit=$asked
    line=$(grep -m 1 '^TWES_API_IMAGE=' "$records/$(running).env") || refuse "the release running here names no image: no registry to look for $asked in"
    prefix=${line#*=} prefix=${prefix%/twes-in-api@*}
  else
    refuse "$asked is neither a release tag (vYYYY.MM.DD.N) nor a commit's 40 digits"
  fi
  for part in api web database; do
    if [[ -n "$names" ]]; then reference=$(sed -n "s/^TWES_${part^^}_IMAGE=//p" <<<"$names" | tail -n 1)
    else reference=$prefix/twes-in-$part:sha-$rehearsal_commit; fi
    [[ -n "$reference" ]] || refuse "$asked names no $part image"
    said=$(docker pull "$reference" | tee /dev/stderr) || refuse "$reference could not be fetched: read docker's answer above; the installation is untouched"
    said=$(sed -n 's/^Digest: \(sha256:[0-9a-f]\{64\}\)$/\1/p' <<<"$said" | tail -n 1)
    [[ -n "$said" ]] || refuse "docker named no digest for $reference"
    reference=${reference%@*}
    rehearsal_image[$part]=${reference%:sha-*}@$said
    said=$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "${rehearsal_image[$part]}")
    [[ "$said" == "$rehearsal_commit" ]] || refuse "${rehearsal_image[$part]} was built from ${said:-a commit it does not name}, not $rehearsal_commit"
  done
}

# The release's own compose files and the shop's values, with what this release asks of them that they do not give yet
# (infra/onprem/values.defaults, which deploy.sh fills at the update): made up here, as nothing outlives the rehearsal.
rehearsal_files() {
  local line name given
  (umask 077; mkdir -p "$rehearsal/release"; cp "$values" "$rehearsal/install.env")
  git -C "$root" archive "$rehearsal_commit" | tar -x -C "$rehearsal/release"
  [[ -z "$(tail -c 1 "$rehearsal/install.env")" ]] || echo >> "$rehearsal/install.env"
  [[ -f "$rehearsal/release/infra/onprem/values.defaults" ]] || return 0
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]] || continue
    name=${BASH_REMATCH[1]} given=${BASH_REMATCH[2]}
    ! grep -qE "^[[:space:]]*(export[[:space:]]+)?$name=" "$values" || continue
    if [[ "$given" =~ ^generate:([0-9]+)$ ]]; then
      [[ "$name" != *_MASTER_KEY ]] || refuse "this release asks for $name, a master key no update makes: give it in $values first"
      given=$(head -c "${BASH_REMATCH[1]}" /dev/urandom | od -An -tx1 | tr -d ' \n') given=${given:0:${BASH_REMATCH[1]}}
    fi
    echo "$name=$given" >> "$rehearsal/install.env"
  done < "$rehearsal/release/infra/onprem/values.defaults"
}

# As recover_replayed (lib/recover.sh): for as long as the replay moves, given up once it stands still.
rehearsal_replayed() {
  local tries=${TWES_REPLAY_TRIES:-300} said seen=''
  while ((tries > 0)); do
    said=$(rehearsal_sql "SELECT CASE WHEN pg_is_in_recovery() THEN pg_last_wal_replay_lsn()::text ELSE 'ready' END" 2> /dev/null) || said='' # not up yet
    [[ "$said" != ready ]] || return 0
    [[ "$said" == "$seen" ]] || { seen=$said; tries=${TWES_REPLAY_TRIES:-300}; }
    tries=$((tries - 1))
    sleep "${TWES_REPLAY_BEAT:-1}"
  done
  return 1
}
rehearsal_found() { rehearsal_red+=("$1"); say "rehearse: $1"; }
# The lines that say why, of an answer that may hold a page of a console's drawing.
rehearsal_why() { { grep -E 'ERROR:|SQLSTATE|violat' <<<"$1" || tail -n 5 <<<"$1"; } | head -n 3 | tr -s ' \n' ' '; }

rehearse() { # release tag or commit
  local asked=$1 folder said code label size room statement statements password part tree
  [[ -f "$values" && -n "$(running)" ]] || refuse "no installation runs here: a rehearsal is on a shop's own backup"
  ! on_hold || refuse "$(held_why "a rehearsal once it is over")"
  folder=$(value BACKUP_DIRECTORY)
  [[ -z "$folder" || -d "$folder" ]] || refuse "the backups' folder $folder is not there: plug its drive back in"
  exec 6> "$state/rehearsal.lock"
  flock -n 6 || refuse "another rehearsal is running"
  trap 'rehearsal_gone' EXIT
  rehearsal_gone

  plan_steps "the release read and its images fetched|a few minutes" "the latest backup restored beside the installation|a few minutes" \
    "the release's migrations run on it|a minute" "the release started on it and read|a few minutes"
  step
  rehearsal_release "$asked"
  tree=$(git -C "$root" rev-parse "$rehearsal_commit^{tree}")
  # An earlier run's proof of the same tree stands for nothing once this one began.
  mkdir -p "$rehearsed"; rm -f "${rehearsed:?}/${tree:?}.ok"
  rehearsal_files
  said=$(rehearsal_compose --profile restore config --format json) || refuse "docker compose cannot read this release's files with the shop's values: read its answer above"
  said=$(rehearsal_php guard <<<"$said") || refuse "what the rehearsal would start could not be read: nothing started"
  [[ -z "$said" ]] || refuse "the rehearsal would not be closed, so nothing was started: $(tr '\n' ';' <<<"$said")"

  step
  said=$(rehearsal_compose run --rm --no-deps -T restore gosu postgres pgbackrest --stanza=twes info --output=json < /dev/null) \
    || refuse "the backups could not be read"
  said=$(rehearsal_php backups <<<"$said") || refuse "the backups' list could not be read"
  read -r label size <<<"$said"
  [[ "$size" =~ ^[0-9]+$ ]] || refuse "there is no backup to rehearse on yet"
  room=$(rehearsal_compose run --rm --no-deps -T restore df --output=avail -B1 /var/lib/postgresql < /dev/null | tail -n 1 | tr -d ' ')
  # A quarter above the database's size, for the changes replayed over it, as the monthly restore check counts it.
  [[ "$room" =~ ^[0-9]+$ ]] && ((room >= size * 5 / 4)) || refuse "the copy needs $((size * 5 / 4)) bytes, ${room:-an unknown number} are free"
  rehearsal_compose run --rm --no-deps -T restore gosu postgres pgbackrest --stanza=twes --archive-mode=off --spool-path=/tmp restore < /dev/null \
    || refuse "the backup $label could not be restored: that is the backups' trouble, not the release's"
  rehearsal_compose up -d --no-deps postgres < /dev/null || refuse "the copy did not start"
  rehearsal_replayed || { rehearsal_compose logs --no-color --tail 20 postgres >&2; refuse "the copy never finished replaying its changes"; }
  [[ "$(rehearsal_sql 'SHOW archive_mode')" == off ]] || refuse "the copy would archive over the shop's backups: stopped"

  step
  code=0
  said=$(rehearsal_compose run --rm --no-deps -T migrate < /dev/null 2>&1) || code=$?
  if ((code != 0)); then
    printf '%s\n' "$said" | tail -n 30 >&2
    rehearsal_found "its migrations do not pass on the shop's rows: $(rehearsal_why "$said")"
  else
    # A rule added NOT VALID holds new rows alone, and the old ones are found only when somebody edits them.
    statements=$(rehearsal_sql "SELECT format('ALTER TABLE %s VALIDATE CONSTRAINT %I', conrelid::regclass, conname) FROM pg_constraint WHERE NOT convalidated AND conenforced ORDER BY 1") \
      || { statements=''; rehearsal_found "the rules its migrations left unchecked could not be read"; }
    while IFS= read -r statement; do
      [[ -n "$statement" ]] || continue
      code=0; said=$(rehearsal_sql "$statement" 2>&1) || code=$?
      ((code == 0)) || rehearsal_found "rows of the shop break a rule its migrations left unchecked: $(rehearsal_why "$said")"
    done <<<"$statements"

    step
    if ! rehearsal_compose up -d --no-deps --wait api < /dev/null; then
      rehearsal_compose logs --no-color --tail 40 api >&2
      rehearsal_found "it does not start on the shop's data"
    else
      said=$(rehearsal_compose exec -T api sh -c 'if [ -d var/start-steps ]; then ls var/start-steps; fi' < /dev/null) || said='(not read)'
      [[ -z "$said" ]] || rehearsal_found "steps of its start failed: $(tr '\n' ' ' <<<"$said")"
      code=0; said=$(rehearsal_compose exec -T api bin/console app:data:check --restored-copy --no-interaction < /dev/null 2>&1) || code=$?
      if ((code != 0)) || [[ "$said" != *"Nothing found."* ]]; then
        printf '%s\n' "$said" >&2; rehearsal_found "the data check found something (exit $code): read it above"
      fi
      code=0; said=$(rehearsal_compose exec -T api bin/console app:invoices:verify-chain --no-interaction < /dev/null 2>&1) || code=$?
      ((code == 0)) || { printf '%s\n' "$said" >&2; rehearsal_found "the issued documents' chains do not verify (exit $code): read it above"; }
      # Somebody of the copy's alone: no password of the shop's people is known here.
      password=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
      code=0; said=$(rehearsal_compose exec -T api bin/console app:seed --no-interaction --operator-email=rehearsal@twes.example --operator-password-stdin --without-company <<<"$password" 2>&1) || code=$?
      if ((code == 0)); then
        said=$(rehearsal_compose exec -T api php -r "$(sed 1d "$root/scripts/onprem/lib/rehearse.php")" sign-in rehearsal@twes.example <<<"$password" 2>&1) || code=$?
        [[ -z "$said" ]] || code=1
      fi
      ((code == 0)) || { printf '%s\n' "$said" >&2; rehearsal_found "nobody can sign in: $(tail -n 1 <<<"$said")"; }
    fi
  fi
  step_end
  if ((${#rehearsal_red[@]})); then
    say "rehearse: RED: $asked must not reach this shop (tried on the backup $label; the installation is untouched):"
    printf '  - %s\n' "${rehearsal_red[@]}" >&2
    return 1
  fi
  {
    echo "twes rehearse OK $(date -u +%Y-%m-%dT%H:%M:%SZ) on the backup $label"
    echo "TWES_REVISION=$rehearsal_commit"
    for part in api web database; do echo "TWES_${part^^}_IMAGE=${rehearsal_image[$part]}"; done
  } > "$rehearsed/$tree.ok"
  say "rehearse: OK: $asked runs on the shop's data (the backup $label); the installation is untouched"
  echo "The developer's proof is $rehearsed/$tree.ok: copy it to var/claude/gates/proofs/shop-$tree.ok of the checkout that tags."
}
