#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every service of every installation has its output rotated by Docker's json-file driver, 10 MB × 5 files (docs/SPEC.md
# § 7): a service added without it grows its log until the disk is full. Reads the resolved configuration, so an anchor,
# an override or an extension counts as what Docker will run. Each installation is read as its own shape, every profile
# on, since a later file can lend a service its rotation or take it away: a server, a shop, development live and from the
# images, and the monitor (the shapes compose-restart.sh reads). A layer gone from where it was is refused, not skipped.
# Usage: compose-log-rotation.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
declare -A installations=(
  [server]="compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-bucket.yaml compose.deploy.yaml compose.release.yaml"
  [shop]="compose.yaml compose.prod.yaml compose.backup.yaml compose.backup-local.yaml compose.backup-offsite.yaml compose.backup-drive.yaml compose.onprem.yaml compose.onprem-public.yaml compose.release.yaml"
  [development]="compose.yaml compose.live.yaml"
  [images]="compose.yaml"
  [monitor]="infra/monitor/compose.yaml"
)
unread=() wrong=() names=()
for installation in server shop development images monitor; do
  args=()
  for layer in ${installations[$installation]}; do
    [[ -f "$root/$layer" ]] || { unread+=("$installation: found no $layer"); continue 2; }
    args+=(-f "$layer")
  done
  # The secrets are left as written (--no-interpolate): they are required where a service runs and never needed to say how
  # its log rotates. env -i: the Makefile exports COMPOSE_FILE and COMPOSE_PROFILES, which would replace what is named here.
  config=$(cd "$root" && env -i PATH="$PATH" HOME="$HOME" docker compose "${args[@]}" --profile '*' config --no-interpolate --format json 2>&1) \
    || { unread+=("$installation: docker compose config failed: $config"); continue; }
  # A reader's own exit is asked for: one that stopped names nothing, which would read as nothing wrong.
  found=$(jq -r '.services | keys[]' <<<"$config") \
    || unread+=("$installation: jq could not read its configuration (exit $?): ${config:0:200}")
  [[ -z "$found" ]] || mapfile -t -O "${#names[@]}" names <<<"$found"
  found=$(jq -r '.services | to_entries[]
    | select(.value.logging.driver != "json-file" or .value.logging.options["max-size"] != "10m" or .value.logging.options["max-file"] != "5")
    | .key' <<<"$config") \
    || unread+=("$installation: jq could not read its configuration (exit $?): ${config:0:200}")
  while IFS= read -r service; do
    if [[ -n "$service" ]]; then wrong+=("$service ($installation)"); fi
  done <<<"$found"
done
((${#names[@]})) || unread+=("read no service in any installation: the check would pass over nothing")
if ((${#unread[@]})); then
  printf 'compose-log-rotation: FAIL — an installation could not be read:\n'
  printf '  %s\n' "${unread[@]}"
fi
if ((${#wrong[@]})); then
  printf 'compose-log-rotation: FAIL — %d service(s) without json-file rotation at 10m × 5 (fix: logging: *logging):\n' "${#wrong[@]}"
  printf '  %s\n' "${wrong[@]}"
fi
((${#unread[@]} + ${#wrong[@]})) && exit 1
total=$(printf '%s\n' "${names[@]}" | sort -u | wc -l)
printf 'compose-log-rotation: OK — %d services rotate their logs over %d installations\n' "$total" "${#installations[@]}"
