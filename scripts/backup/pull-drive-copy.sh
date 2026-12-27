#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The developer's own copy of a shop's Google Drive, pulled from a machine that is not the shop's (docs/RUNBOOK.md « The
# developer's copy of a shop's Drive »). A bucket keeps its copies from the shop's own key; a Drive does not: whoever holds
# the shop's computer holds what opens its Drive, and may empty it. This copy only ever takes what is new: a file the
# Drive lost stays here, one altered there is told and the one kept here is not touched. Run nightly.
# Usage: scripts/backup/pull-drive-copy.sh [--first] <values> <folder> [image]
#   <values>  the shop's escrowed values, or its BACKUP_DRIVE_* and BACKUP_FILES_PASSPHRASE lines alone, mode 600
#   <folder>  this machine's folder for that shop, on a disk of its own; --first begins one, empty
#   [image]   the shop's database image, which holds the tools; else TWES_DATABASE_IMAGE of the values
set -euo pipefail

refuse() { echo "pull-drive-copy: $1" >&2; exit 1; }
first=''
[[ "${1:-}" != --first ]] || { first=yes; shift; }
(($# == 2 || $# == 3)) || { echo "Usage: pull-drive-copy.sh [--first] <values> <folder> [image]" >&2; exit 2; }
values=$1 folder=$2
[[ -f "$values" ]] || refuse "no values file at $values"
[[ "$(stat -c %a "$values")" == 600 ]] || refuse "$values may be read by others than its owner: chmod 600 it"
[[ -d "$folder" ]] || refuse "$folder is not a folder: is its disk there?"
folder=$(cd "$folder" && pwd)

# The last line naming it, as compose reads the file.
value() { NAME=$1 awk 'index($0, ENVIRON["NAME"] "=") == 1 { found = substr($0, length(ENVIRON["NAME"]) + 2) } END { print found }' "$values"; }
[[ "$(value BACKUP_OFFSITE_KIND)" == drive ]] || refuse "BACKUP_OFFSITE_KIND of $values is not drive: a bucket needs no such copy, its key cannot delete"
for name in BACKUP_DRIVE_CLIENT_ID BACKUP_DRIVE_CLIENT_SECRET BACKUP_DRIVE_TOKEN BACKUP_DRIVE_FOLDER BACKUP_FILES_PASSPHRASE; do
  [[ -n "$(value "$name")" ]] || refuse "$values give no $name"
done
image=${3:-$(value TWES_DATABASE_IMAGE)}
[[ -n "$image" ]] || refuse "no image: the shop's TWES_DATABASE_IMAGE, as its releases/<commit>.env names it, on the line or in $values"

exec 9> "$folder/.twes-pull.lock"
flock -n 9 || refuse "another pull into $folder is running"
if [[ -n "$first" ]]; then
  [[ ! -e "$folder/twes-pull.id" ]] || refuse "$folder already holds a pulled copy: run it without --first"
  [[ -z "$(find "$folder" -mindepth 1 -maxdepth 1 ! -name .twes-pull.lock ! -name lost+found)" ]] || refuse "$folder is not empty"
  # Written before the pull, so one cut short is gone on with rather than refused both ways.
  date -u +%Y-%m-%dT%H:%M:%SZ > "$folder/twes-pull.id"
else
  [[ -e "$folder/twes-pull.id" ]] || refuse "$folder holds no earlier copy: its disk is not mounted, or this is the first, begun with --first"
fi

# In a file and not on the command line, which every program of the machine may read.
handed=$(mktemp)
trap 'rm -f "$handed"' EXIT
where="rclone:drive:$(value BACKUP_DRIVE_FOLDER)"
printf '%s\n' "OFFSITE_REPOSITORY=$where/offsite" "YEARLY_REPOSITORY=$where/yearly" "RCLONE_CONFIG_DRIVE_TYPE=drive" \
  "RCLONE_CONFIG_DRIVE_SCOPE=drive.file" "RCLONE_CONFIG_DRIVE_CLIENT_ID=$(value BACKUP_DRIVE_CLIENT_ID)" \
  "RCLONE_CONFIG_DRIVE_CLIENT_SECRET=$(value BACKUP_DRIVE_CLIENT_SECRET)" "OFFSITE_DRIVE_TOKEN=$(value BACKUP_DRIVE_TOKEN)" \
  "RESTIC_PASSWORD=$(value BACKUP_FILES_PASSPHRASE)" > "$handed"
docker run --rm --user "$(id -u):$(id -g)" -v "$folder:/copy" --env-file "$handed" --entrypoint twes-backup "$image" pull-drive < /dev/null
