#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Starts the monitor (docs/START.md § 15), and starts it again after a `git pull` or a changed value: only what changed is
# made anew. Compose keeps a running container whose configuration did not change, though a file it mounts from the
# checkout or a secret it reads did, so two digests are handed to it as labels: the mounted files' (twes.mounts-digest)
# and the secrets' (twes.secrets-digest), as scripts/deploy/deploy.sh does for an instance. A secret left empty is
# refused by its name before anything starts: Compose would mount an empty file.
# Usage: monitor-up.sh <values file> [docker compose options…]      (such as /etc/twes-monitor/monitor.env)
set -euo pipefail
refuse() { echo "monitor-up: $*" >&2; exit 1; }
[[ $# -ge 1 ]] || { echo "Usage: monitor-up.sh <values file> [docker compose options…]" >&2; exit 2; }
values=$1; shift
[[ -r "$values" ]] || refuse "cannot read $values"
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
compose=(docker compose --env-file "$values" -f "$root/infra/monitor/compose.yaml" "$@")
merged=$("${compose[@]}" config 2>&1) || refuse "docker compose cannot read the monitor's files with $values: $merged"
said=''
while IFS= read -r name; do
  given=$(awk -v name="$name" 'index($0, name "=") == 1 { value = substr($0, length(name) + 2) } END { print value }' "$values")
  given=${given#\"}; given=${given%\"}; given=${given#\'}; given=${given%\'}
  [[ -n "$given" ]] || refuse "$values gives no value to $name: fill it in"
  said+="$name=$given"$'\n'
done < <(awk '/^[^ #]/ { top = $0 } top == "secrets:" && $1 == "environment:" { print $2 }' <<<"$merged")
[[ -n "$said" ]] || refuse "found no secret in the monitor's files: they would start without one"
TWES_SECRETS_DIGEST=$(printf '%s' "$said" | sha256sum | cut -d' ' -f1)
TWES_MOUNTS_DIGEST=$(bash "$root/scripts/deploy/mounts-digest.sh" <<<"$merged") || refuse "cannot read the files the monitor mounts"
export TWES_SECRETS_DIGEST TWES_MOUNTS_DIGEST
exec "${compose[@]}" up -d --wait
