#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Deploys this checkout (docs/START.md § 14) with the instance's values, in the way it is asked:
#   --release <values>             production: HEAD at a release tag vYYYY.MM.DD.N, whose annotated message names the
#                                  three images by their digests (scripts/release/tag-release.sh writes it); nothing is
#                                  built, so what runs is byte for byte what staging ran.
#   --prepare <values>             a release fetched and written down as --release does, and nothing started: --compose then
#                                  reaches its images, so a lost shop's volumes are filled before anything runs on an empty
#                                  database (scripts/onprem/twes recover).
#   --staging <values> <release>   staging: HEAD at the commit the release file names (scripts/deploy/staging-follow.sh
#                                  writes it from the registry); nothing is built. Its values say DEPLOY_ENV=staging and
#                                  keep its backups under their own prefix, so staging never writes where production does.
#   --build <values>               a self-hosted instance: HEAD at a release tag, the images built here.
#   --again <values>               the release this checkout last deployed here, started again from the images its record
#                                  names, nothing pulled: a shop's computer in the morning, offline or not, and an update's
#                                  rollback to the release it left (scripts/onprem/twes).
#   --compose <values> <arguments> any compose command on the release running here, over its files and the images its
#                                  record names, saying nothing of its own and writing nothing down: what the shop's
#                                  script runs a backup and reads the services through.
#   --reset <values>               a server's installation emptied in place, its operator made again: what it holds
#                                  counted first, its name typed back, a labelled backup taken (the bucket keeps it), the
#                                  record written to releases/resets.log as it begins and when it is done. One holding
#                                  issued documents is refused: a shop's computer resets with scripts/onprem/twes reset.
# The values say which installation it is: a server (the default), its backups in a bucket behind compose.deploy.yaml's
# edge, or TWES_INSTALL=onprem, a shop's machine (docs/START.md § 16), its backups in its own folder, copied off site
# when BACKUP_OFFSITE=on, behind compose.onprem.yaml's edge; a shop is never staging.
# Every way refuses a checkout that differs from its commit, since the compose files, and built images, come from it as
# it is, untracked files included. The values file must be readable by its owner alone, and it takes the place of the
# committed development .env, which compose would otherwise read for any value the file lacks.
# A deployment by digest is written down in releases/ beside the values: <commit>.env, the images it ran, which is what a
# rollback deploys again, and a line of history, which is what staging-follow.sh compares with. releases/starting names a
# release from the moment its containers are touched until they answer: a deployment that failed, or was cut short, without
# writing it changed nothing, which scripts/onprem/twes reads; one that cannot write it (a full disk) touches none.
# Images that could not be fetched end it with 75 (sysexits.h's EX_TEMPFAIL), since trying again is what mends that;
# every other failure with 1.
set -euo pipefail
usage() {
  echo "Usage: deploy.sh --release <values file> | --prepare <values file> | --staging <values file> <release file> | --build <values file> | --again <values file>" >&2
  echo "       deploy.sh --compose <values file> <compose arguments> | --reset <values file>" >&2
  exit 2
}
mode=${1:-}
case "$mode" in
  --release | --prepare | --build | --again | --reset) [[ $# -eq 2 ]] || usage; values=$2 ;;
  --staging) [[ $# -eq 3 ]] || usage; values=$2 release=$3 ;;
  --compose) [[ $# -ge 3 ]] || usage; values=$2; shift 2 ;;
  *) usage ;;
esac
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
refuse() { echo "deploy: refused — $*" >&2; exit 1; }
# The last value the file gives a name, as compose reads it; empty when it gives none.
value() { awk -v k="$1" 'index($0, k "=") == 1 { v = substr($0, length(k) + 2) } END { print v }' "$values"; }

# make staging-check (scripts/staging/) adds its stand-in bucket and an edge publishing nothing; nothing else may add a file.
extra=()
if [[ -n "${DEPLOY_EXTRA_FILES:-}" ]]; then
  [[ "$mode" == --staging && "${COMPOSE_PROJECT_NAME:-}" == twes-staging-check ]] \
    || refuse "DEPLOY_EXTRA_FILES is make staging-check's alone: --staging under the compose project twes-staging-check"
  IFS=: read -ra layers <<<"$DEPLOY_EXTRA_FILES"
  for layer in "${layers[@]}"; do extra+=(-f "$layer"); done
fi
[[ -f "$values" ]] || refuse "no values file at $values (scripts/deploy/new-instance.sh writes one)"
[[ "$(stat -c %a "$values")" == 600 ]] || refuse "$values may be read by others than its owner: chmod 600 it"
commit=$(git -C "$root" rev-parse HEAD)
# Read without git's optional lock: a status refreshing the index writes it under that lock, and killed there (twes runs
# this before every compose command, a cut import's among them) it leaves the lock, which refuses the next checkout.
changed=$(git -C "$root" --no-optional-locks status --porcelain --untracked-files=all)
[[ -z "$changed" ]] || refuse "the checkout differs from its commit, and the deployment would carry it:
$changed"

# The compose files of this installation, in order, before the release overlay.
case "$(value TWES_INSTALL)" in
  '' | server)
    layers=(compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-bucket.yaml compose.deploy.yaml)
    case "$(value FILES_STORAGE)" in
      '' | local) ;;
      s3) layers+=(compose.files-bucket.yaml) ;;
      *) refuse "$values say FILES_STORAGE=$(value FILES_STORAGE): local, the volume the backups copy, or s3, a bucket" ;;
    esac ;;
  onprem)
    [[ "$(value FILES_STORAGE)" == '' || "$(value FILES_STORAGE)" == local ]] \
      || refuse "$values say FILES_STORAGE=$(value FILES_STORAGE): a shop's files stay on its own computer (local), where its backups copy them"
    [[ "$mode" != --staging ]] || refuse "$values say TWES_INSTALL=onprem: a shop's installation is never staging"
    layers=(compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-local.yaml)
    case "$(value BACKUP_OFFSITE)" in
      on)
        case "$(value BACKUP_OFFSITE_KIND)" in
          '' | s3) layers+=(compose.backup-offsite.yaml) ;;
          drive) layers+=(compose.backup-drive.yaml) ;;
          *) refuse "$values say BACKUP_OFFSITE_KIND=$(value BACKUP_OFFSITE_KIND): s3, a bucket, or drive, the shop's Google Drive" ;;
        esac ;;
      '' | off) ;;
      *) refuse "$values say BACKUP_OFFSITE=$(value BACKUP_OFFSITE): on or off, nothing else" ;;
    esac
    layers+=(compose.onprem.yaml)
    # The door Tailscale passes the shop's visitors to, on this computer alone, published only once its name is given.
    [[ -z "$(value TAILNET_HOST)" ]] || layers+=(compose.onprem-tailnet.yaml)
    # The edge the shop's router forwards the internet to, there only while its public name is given.
    [[ -z "$(value PUBLIC_HOST)" ]] || layers+=(compose.onprem-public.yaml) ;;
  *) refuse "$values say TWES_INSTALL=$(value TWES_INSTALL): server or onprem, nothing else" ;;
esac
files=()
for layer in "${layers[@]}"; do files+=(-f "$layer"); done

# Where a shop is reached from outside, each empty while off (docs/START.md § 16): compose writes the names into every
# origin and Host the app answers as they are given, so a scheme, a port or a path in a name would start the shop on
# origins nothing answers, or an API answering any Host. A shop installed before they existed gives none: off.
if [[ "$(value TWES_INSTALL)" == onprem ]]; then
  label='[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?'
  given=$(value TAILNET_HOST)
  [[ -z "$given" || "$given" =~ ^($label\.)+ts\.net$ ]] \
    || refuse "$values say TAILNET_HOST=$given: this machine's Tailscale name alone, in lower case, such as shop-pc.tail1234.ts.net (tailscale status shows it), or empty while the shop has no tailnet"
  given=$(value PUBLIC_HOST)
  [[ -z "$given" || "$given" =~ ^($label\.)+[a-z]([a-z0-9-]*[a-z0-9])?$ ]] \
    || refuse "$values say PUBLIC_HOST=$given: a name alone, in lower case, such as shop.example.org, with no scheme, port or path (an address gets no certificate), or empty while the public path is off"
  for port in PUBLIC_HTTPS_PORT PUBLIC_HTTP_PORT PUBLIC_DOOR_PORT TAILNET_DOOR_PORT; do
    given=$(value "$port")
    [[ -z "$given" ]] || { [[ "$given" =~ ^[1-9][0-9]{0,4}$ ]] && ((given <= 65535)); } \
      || refuse "$values say $port=$given: a port from 1 to 65535, or empty (HTTPS then 443, plain HTTP off, the internet's door 8447, Tailscale's 8446)"
  done
  # Given while the edge has no site for it, a name is written into every mailed link and nothing answers there. Said and
  # not refused: a shop that opened yesterday opens this morning.
  for name in TAILNET_HOST PUBLIC_HOST; do
    given=$(value "$name")
    [[ -z "$given" || "$mode" == --compose ]] || grep -qsE "^[^#]*\{\\\$$name" "$root/infra/onprem/Caddyfile" "$root/infra/onprem/public.Caddyfile" \
      || echo "deploy: no site of this shop's edge answers https://$given ($name): empty it in $values, or the links that carry it lead nowhere" >&2
  done
fi

# Every secret the installation mounts must have its value: compose starts a container whose secret is set but empty
# with nothing mounted, so a blank MAILER_DSN, which new-instance.sh leaves for the developer to fill, would start an
# instance that sends no mail. Read from the merged configuration, where the top-level secrets are only those mounted.
# Only what makes containers needs it: a shop's `twes stop` or `status` (--compose) still runs with one blank.
creates=yes
if [[ "$mode" == --compose ]]; then
  creates=no
  for word in "$@"; do [[ "$word" == up || "$word" == run || "$word" == create ]] && { creates=yes; break; }; done
fi
# A shop's update runs this release's deploy.sh with the values file its first install wrote: a value this release adds
# would stop compose (`:?`) or mount an empty secret. infra/onprem/values.defaults names each one, `NAME=value` or
# `NAME=generate:<length>` for a random secret made here; a name the file already gives, even empty, is never touched. The file is
# copied aside first, readable by its owner alone. A master key is never generated: it encrypts what is already stored,
# and a new one would lock it out, so it is refused for the developer to set.
defaults=$root/infra/onprem/values.defaults
if [[ "$creates" == yes && "$(value TWES_INSTALL)" == onprem && -f "$defaults" ]]; then
  missing=()
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ -z "$line" || "$line" == \#* ]] && continue
    [[ "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]] || refuse "infra/onprem/values.defaults: '$line' is not NAME=value"
    name=${BASH_REMATCH[1]} given=${BASH_REMATCH[2]}
    # Given is given, even empty, indented or exported by a hand edit: filling it again would append a second line, which
    # the env file reads last, and replace a shop's own secret with a new one.
    grep -qE "^[[:space:]]*(export[[:space:]]+)?$name=" "$values" && continue
    [[ "$given" == generate:* && "$name" == *_MASTER_KEY ]] \
      && refuse "$values give no $name, and a master key is never generated on an update: set the installation's own, from the password manager"
    [[ "$given" != generate:* || "${given#generate:}" =~ ^[1-9][0-9]*$ ]] \
      || refuse "infra/onprem/values.defaults: $name=$given: generate takes a length"
    missing+=("$name=$given")
  done < "$defaults"
  if ((${#missing[@]})); then
    backup="$values.before-$(date +%Y%m%d%H%M%S)"
    (umask 077 && cp "$values" "$backup") || refuse "cannot copy $values aside before filling it"
    chmod 600 "$backup"
    # Filled beside the file, then moved over it: a full disk half way would leave a cut secret that every later update
    # takes for the shop's own.
    filled=$values.new.$$ added=()
    trap 'rm -f "$filled"' EXIT
    (umask 077 && cp "$values" "$filled")
    [[ -z "$(tail -c 1 "$filled")" ]] || echo >> "$filled"
    echo "# Added by deploy.sh on $(date -u +%Y-%m-%dT%H:%MZ) from the release's infra/onprem/values.defaults." >> "$filled"
    for pair in "${missing[@]}"; do
      name=${pair%%=*} given=${pair#*=}
      if [[ "$given" == generate:* ]]; then
        length=${given#generate:} given=''
        while ((${#given} < length)); do given+=$(head -c 4096 /dev/urandom | LC_ALL=C tr -dc 'A-Za-z0-9'); done
        given=${given:0:length}
      fi
      echo "$name=$given" >> "$filled"
      added+=("deploy: $values gave no $name; filled from the release's defaults (the file as it was: $backup)")
    done
    chmod 600 "$filled"
    mv -f "$filled" "$values"
    trap - EXIT
    printf '%s\n' "${added[@]}"
  fi
fi
if [[ "$creates" == yes ]]; then
  merged=$(cd "$root" && docker compose --env-file "$values" "${files[@]}" config 2>&1) \
    || refuse "docker compose cannot read this installation's files with $values: $merged"
  said=''
  while IFS= read -r name; do
    given=$(value "$name"); given=${given#\"}; given=${given%\"}; given=${given#\'}; given=${given%\'}
    [[ -n "$given" ]] || refuse "$values give no value to $name, a secret this installation mounts: fill it in, from the password manager"
    said+="$name=$given"$'\n'
  done < <(awk '/^[^ #]/ { top = $0 } top == "secrets:" && $1 == "environment:" { print $2 }' <<<"$merged")
  # Compose keeps a running container whose secret's value alone changed, reading the old one: every service mounting
  # a secret carries this digest as a label (scripts/gates/secrets-overlay.sh), so a rotated secret recreates them and
  # an unchanged one recreates nothing. The values never leave this shell; the digest of all of them together, random
  # keys among them, gives none of them away.
  TWES_SECRETS_DIGEST=$(printf '%s' "$said" | sha256sum | cut -d' ' -f1)
  # The same for the files a service mounts from the checkout: an update writes them anew, the running container's mount
  # keeps the old ones and Compose keeps the container, so every such service carries their digest as a label
  # (scripts/gates/secrets-overlay.sh): a changed Caddyfile or shim recreates what mounts it, and an unchanged one nothing.
  TWES_MOUNTS_DIGEST=$(bash "$root/scripts/deploy/mounts-digest.sh" <<<"$merged") \
    || refuse "cannot read the files this installation mounts: $TWES_MOUNTS_DIGEST"
  export TWES_SECRETS_DIGEST TWES_MOUNTS_DIGEST
fi

staging_values=no
[[ "$(value DEPLOY_ENV)" == staging || "$(value BACKUP_S3_PREFIX)" == staging/ ]] && staging_values=yes
if [[ "$mode" == --staging ]]; then
  [[ "$(value DEPLOY_ENV)" == staging ]] || refuse "$values do not say DEPLOY_ENV=staging (new-instance.sh --staging writes it)"
  [[ "$(value BACKUP_S3_PREFIX)" == staging/ ]] \
    || refuse "$values do not say BACKUP_S3_PREFIX=staging/: staging's backups go under their own prefix, never production's"
elif [[ "$mode" != --compose ]]; then
  [[ "$staging_values" == no ]] || refuse "$values are staging's (DEPLOY_ENV=staging or BACKUP_S3_PREFIX=staging/), never a production instance's"
  tag=$(git -C "$root" describe --exact-match --tags --match 'v[0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9].*' HEAD 2>/dev/null) \
    || refuse "HEAD is not at a release tag (vYYYY.MM.DD.N): check one out, git checkout <tag>"
  echo "deploy: $tag"
fi

# Every up removes the containers of services this release does not define (--remove-orphans): the release taken back, or
# one that dropped a service, would leave its container running other code on the same database, started at every boot and
# named by no later command. A service a profile keeps off is still defined, and a one-off still running is left alone.
if [[ "$mode" == --build ]]; then
  set -a
  # shellcheck source=/dev/null
  source <(bash "$root/scripts/build-version.sh" --root "$root" --env)
  set +a
  cd "$root"
  # extra-ca: a server's own build from its tag, never a cloud session's (no deploy from the cloud)
  exec docker compose --env-file "$values" "${files[@]}" up -d --build --wait --remove-orphans
fi

# The release is data: read line by line, never sourced, and each of its four values held to the one shape it may take.
declare -A release_value
read_release() {
  local line
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^(TWES_REVISION|TWES_API_IMAGE|TWES_WEB_IMAGE|TWES_DATABASE_IMAGE)=(.*)$ ]] || continue
    release_value[${BASH_REMATCH[1]}]=${BASH_REMATCH[2]}
  done
}
records="$(dirname "$values")/releases"
if [[ "$mode" == --again || "$mode" == --compose || "$mode" == --reset ]]; then
  [[ -f "$records/$commit.env" ]] || refuse "$commit was never deployed here (no $records/$commit.env): deploy its release with --release"
  read_release < "$records/$commit.env"
  source_name="$records/$commit.env"
elif [[ "$mode" == --release || "$mode" == --prepare ]]; then
  [[ "$(git -C "$root" cat-file -t "refs/tags/$tag")" == tag ]] \
    || refuse "$tag is not annotated, so it names no image: scripts/release/tag-release.sh writes the release tag"
  read_release < <(git -C "$root" for-each-ref --format='%(contents)' "refs/tags/$tag")
  source_name="the tag $tag"
else
  [[ -f "$release" ]] || refuse "no release file at $release"
  read_release < "$release"
  source_name=$release
fi
revision=${release_value[TWES_REVISION]:-}
# Emptied by an earlier version, which wrote it again at every start: the tag still names what it held.
[[ -n "$revision" || ! -f "$records/$commit.env" || "$source_name" != "$records/$commit.env" ]] \
  || refuse "$source_name is empty (a disk once full, or a power cut): deploy the release again with --release, which writes it"
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || refuse "$source_name names no commit (TWES_REVISION, 40 hexadecimal digits)"
for part in api web database; do
  name="TWES_${part^^}_IMAGE"
  [[ "${release_value[$name]:-}" =~ ^[a-z0-9][a-z0-9._-]*(:[0-9]+)?(/[a-z0-9._-]+)*/twes-in-$part@sha256:[0-9a-f]{64}$ ]] \
    || refuse "$source_name names no $part image by its digest ($name=<registry>/twes-in-$part@sha256:<64 hex>)"
done
[[ "$revision" == "$commit" ]] \
  || refuse "$source_name is commit $revision and HEAD is $commit; the compose files must be the images' own: git checkout --detach $revision"

if [[ "$mode" == --compose ]]; then
  export TWES_API_IMAGE=${release_value[TWES_API_IMAGE]} TWES_WEB_IMAGE=${release_value[TWES_WEB_IMAGE]}
  export TWES_DATABASE_IMAGE=${release_value[TWES_DATABASE_IMAGE]}
  cd "$root"
  exec docker compose --env-file "$values" "${files[@]}" -f compose.release.yaml "$@"
fi

# A server's reset (scripts/onprem/twes reset is a shop's): emptied in place by app:platform:reset, run in the migrate
# service, which alone holds the owner's address. Issued documents are never emptied in place, and removing a server's
# volumes would start a new database under a bucket whose Object Lock keeps the old one's stanza: refused here.
if [[ "$mode" == --reset ]]; then
  [[ "$(value TWES_INSTALL)" != onprem ]] || refuse "$values are a shop's: scripts/onprem/twes reset resets it"
  export TWES_API_IMAGE=${release_value[TWES_API_IMAGE]} TWES_WEB_IMAGE=${release_value[TWES_WEB_IMAGE]}
  export TWES_DATABASE_IMAGE=${release_value[TWES_DATABASE_IMAGE]}
  cd "$root"
  # An exec or a run hands the container its caller's input, read whole: the answers typed below are never compose's, and
  # what is fed on purpose goes through dc_fed.
  dc_fed() { docker compose --env-file "$values" "${files[@]}" -f compose.release.yaml "$@"; }
  dc() { dc_fed "$@" < /dev/null; }
  code=0
  summary=$(dc exec -T api bin/console app:fiscal:inventory --summary --no-interaction) || code=$?
  ((code == 0 || code == 3)) && [[ "$summary" =~ fiscal-records=([0-9]+)\ fiscal-companies=([0-9]+)\ companies=([0-9]+) ]] \
    || refuse "what the installation holds could not be counted (app:fiscal:inventory exited $code): nothing reset"
  counted=${BASH_REMATCH[1]} fiscal=${BASH_REMATCH[2]} companies=${BASH_REMATCH[3]}
  ((code == 0)) || refuse "the installation holds $counted fiscal records in $fiscal of $companies companies (issued documents and their ledger, which the law keeps): a server holding them is never reset; nothing reset"
  project=${COMPOSE_PROJECT_NAME:-twes-in}
  echo "deploy: $companies companies here, none holding a fiscal record"
  printf "Type the installation's name, %s, to reset it: " "$project" >&2; IFS= read -r typed || typed=''
  [[ "$typed" == "$project" ]] || refuse "the name typed is not $project: nothing reset"
  printf "The platform operator's mail address: " >&2; IFS= read -r email || email=''
  [[ "$email" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || refuse "not a mail address: $email"
  printf 'Their password: ' >&2; IFS= read -rs first || first=''; echo >&2
  printf 'Again: ' >&2; IFS= read -rs second || second=''; echo >&2
  [[ -n "$first" && "$first" == "$second" ]] || refuse "the two passwords differ: nothing reset"
  label=$(dc exec -T backup twes-backup before-update | sed -n 's/.*before-update: //p' | tail -n 1) || label=''
  [[ "$label" =~ ^[0-9]{8}-[0-9]{6}F(_[0-9]{8}-[0-9]{6}[DI])?$ ]] || refuse "the backup before the reset was not made: nothing reset"
  at=$(date -u +%Y-%m-%dT%H:%M:%SZ)
  record=$(printf '{"scope":"installation","mode":"in-place","installation":"%s","by":"%s","at":"%s","companies":%d,"fiscalCompanies":0,"fiscalRecords":0,"backupLabel":"%s"}' \
    "$project" "$(id -un)" "$at" "$companies" "$label")
  umask 077; mkdir -p "$records"
  echo "$at began $record" >> "$records/resets.log"
  emptied=$(printf '%s\n' "$project" | dc_fed run -T --rm --no-deps migrate bin/console app:platform:reset --force \
    "--installation=$project" "--by=$(id -un)" --json) \
    || { printf '%s\n' "$emptied" >&2; refuse "app:platform:reset did not empty the installation: read its answer above; the backup $label takes it back"; }
  # The container's start and the command's question share that output: the record is its last line.
  emptied=${emptied##*$'\n'}
  printf '%s\n' "$first" | dc_fed exec -T api bin/console app:seed --no-interaction "--operator-email=$email" \
    --operator-password-stdin --without-company >&2 || refuse "the application did not make the operator: read its answer above"
  # Only a start writes the legal pages' drafts, and this one's ran before the emptying took them.
  dc exec -T api bin/console app:legal:seed-drafts --no-interaction >&2 \
    || echo "deploy: the legal pages have no text until the api starts again: read app:legal:seed-drafts' answer above" >&2
  # Done whatever the log takes: failed for its last line, it would be run again over the installation just made.
  echo "$(date -u +%Y-%m-%dT%H:%M:%SZ) done $record" >> "$records/resets.log" \
    || echo "deploy: $records/resets.log could not be written (is the disk full?): this reset is not marked done in it" >&2
  echo "deploy: emptied in place $emptied; the operator $email made again; the backup $label holds what was there"
  exit 0
fi

# Each image says which commit it was built from (scripts/release/publish.compose.yaml): one that disagrees with its
# release was recorded wrong, and starting it would run other code than the compose files around it expect. Started
# again, the images are the ones already here: nothing is fetched.
# Its own progress shown, on stderr where whatever reads this script's output never takes it: a first install downloads for
# minutes, and a quiet pull read as a hang.
fetch() { docker pull "$1" >&2 || { echo "deploy: $1 could not be fetched: read docker's answer above; nothing was started" >&2; exit 75; }; }
for part in api web database; do
  image=${release_value[TWES_${part^^}_IMAGE]}
  if [[ "$mode" == --again ]]; then
    found=$(docker image inspect --format '{{.Id}}' "$image" 2>&1) \
      || refuse "$image is not on this machine any more (docker: $found): deploy the release with --release while the network answers"
  else
    fetch "$image"
  fi
  built=$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$image")
  [[ "$built" == "$revision" ]] || refuse "$image was built from ${built:-a commit it does not name}, not $revision"
done

way=${mode#--} done_word=deployed
[[ "$mode" == --again ]] && done_word=started
umask 077
mkdir -p "$records"
export TWES_API_IMAGE=${release_value[TWES_API_IMAGE]} TWES_WEB_IMAGE=${release_value[TWES_WEB_IMAGE]}
export TWES_DATABASE_IMAGE=${release_value[TWES_DATABASE_IMAGE]}
# Written whole and on the disk before what follows it: left empty by a full disk, or lost to a power cut while what came
# after it was kept, a file here would say what is not so.
whole() { # file, text
  if printf '%s\n' "$2" > "$1.new" && sync "$1.new" && mv -f "$1.new" "$1" && sync "$records"; then return 0; fi
  rm -f "$1.new"
  return 1
}
# A line of history, begun on a line of its own where a full disk cut the one before.
log_line() { # its word
  local cut=''
  [[ ! -s "$records/history" || -z "$(tail -c 1 "$records/history")" ]] || cut=$'\n'
  printf '%s%s %s %s %s\n' "$cut" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1" "$revision" "$way" >> "$records/history"
}
echo "deploy: $revision ($way), by digest"
cd "$root"
# The images the release does not build (the edge, the live updates, the PDF engine) are fetched here too: the up below would
# fetch them once the start is written down, and a line cut there would read as a release that ran and failed.
if [[ "$mode" != --again ]]; then
  named=$(docker compose --env-file "$values" "${files[@]}" -f compose.release.yaml "${extra[@]}" config --images) \
    || refuse "docker compose cannot name the images this release runs: read its answer above; nothing was started"
  while IFS= read -r image; do
    [[ -z "$image" ]] || docker image inspect --format '{{.Id}}' "$image" > /dev/null 2>&1 || fetch "$image"
  done < <(sort -u <<<"$named")
fi
# What it ran, or will run: read by every later command.
write_record() {
  whole "$records/$revision.env" "TWES_REVISION=$revision
TWES_API_IMAGE=$TWES_API_IMAGE
TWES_WEB_IMAGE=$TWES_WEB_IMAGE
TWES_DATABASE_IMAGE=$TWES_DATABASE_IMAGE"
}
if [[ "$mode" == --prepare ]]; then
  write_record || refuse "$records/$revision.env could not be written (is the disk full?): nothing prepared"
  echo "deploy: $revision ready here, nothing started"
  exit 0
fi
[[ "$mode" == --again ]] || whole "$records/starting" "$revision" \
  || refuse "$records/starting could not be written (is the disk full?): nothing was started"
if ! docker compose --env-file "$values" "${files[@]}" -f compose.release.yaml "${extra[@]}" up -d --no-build --wait --remove-orphans; then
  log_line failed || echo "deploy: $records/history could not be written (is the disk full?)" >&2
  echo "deploy: $revision did not start; the last line of $records/history before this one names what ran" >&2
  exit 1
fi
# Started again, the record is what was just read: written again at every start, a full disk or a cut would empty it one
# morning and every later start would refuse.
if [[ "$mode" != --again ]]; then
  write_record \
    || refuse "$revision runs, but $records/$revision.env could not be written (is the disk full?): it counts as not deployed"
fi
if ! log_line "$done_word"; then
  # What runs is read from the history alone, so a deployment without its line failed. One started again was running before:
  # the shop is open, and a start or a rollback counted as failed for a line would send it to a restore it does not need.
  [[ "$mode" == --again ]] \
    || refuse "$revision runs, but $records/history could not be written (is the disk full?): it counts as not deployed"
  echo "deploy: $revision runs, but $records/history could not be written (is the disk full?): make room, the next start writes it" >&2
  exit 0
fi
# The line on the disk before the mark goes: the mark gone and the line lost to a power cut would say nothing was touched.
[[ "$mode" == --again ]] || { sync "$records/history" && rm -f "$records/starting"; }
echo "deploy: $revision running; written down in $records"
