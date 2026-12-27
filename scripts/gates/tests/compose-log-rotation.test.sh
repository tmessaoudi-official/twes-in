#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/compose-log-rotation.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# Every layer an installation is made of is there, naming no service, so each case writes only the one it is about.
layers=(compose.live.yaml compose.prod.yaml compose.release.yaml compose.backup.yaml compose.backup-bucket.yaml
  compose.backup-local.yaml compose.backup-offsite.yaml compose.backup-drive.yaml compose.deploy.yaml compose.onprem.yaml compose.onprem-public.yaml infra/monitor/compose.yaml)
project() {
  local d layer; d=$(mktemp -d); mkdir -p "$d/infra/monitor"
  for layer in "${layers[@]}"; do printf 'name: t\nservices: {}\n' > "$d/$layer"; done
  printf '%s\n' "$1" > "$d/compose.yaml"; echo "$d"
}
echo "compose-log-rotation gate"
d=$(project 'name: t
x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  a:
    image: busybox
    logging: *logging
  b:
    image: busybox
    logging: *logging')
out=$(bash "$GATE" --root "$d" 2>&1); check "every service rotated through the shared anchor passes" $? 0 "$out" "OK — 2 services"
d=$(project 'name: t
x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  a:
    image: busybox
    logging: *logging
  worker:
    image: busybox')
out=$(bash "$GATE" --root "$d" 2>&1); check "a service added without the anchor is named" $? 1 "$out" "worker"
d=$(project 'name: t
services:
  a:
    image: busybox
    logging:
      driver: json-file
      options:
        max-size: 50m
        max-file: "5"')
out=$(bash "$GATE" --root "$d" 2>&1); check "a different size is refused, not only a missing one" $? 1 "$out" "a"
d=$(project 'name: t
services:
  a:
    image: busybox
    logging:
      driver: local
      options:
        max-size: 10m
        max-file: "5"')
out=$(bash "$GATE" --root "$d" 2>&1); check "another driver is refused" $? 1 "$out" "a"
# The backup overlay is a file of its own: its services rotate too, and the secrets it requires are not needed to read it.
d=$(project 'name: t
x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  a:
    image: busybox
    logging: *logging')
printf '%s\n' 'x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  backup:
    image: busybox
    environment:
      KEY: "${BACKUP_KEY:?set BACKUP_KEY}"
    logging: *logging' > "$d/compose.backup.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "the overlay's services are counted, its required secrets unset" $? 0 "$out" "OK — 2 services"
d=$(project 'name: t
x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  a:
    image: busybox
    logging: *logging')
printf '%s\n' 'services:
  backup:
    image: busybox' > "$d/compose.backup.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "a service only the overlay adds, without rotation, is named" $? 1 "$out" "backup"
# The deploy overlay too: its edge serves every request, and logs each.
d=$(project 'name: t
x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"
services:
  a:
    image: busybox
    logging: *logging')
printf '%s\n' 'services:
  edge:
    image: busybox
    environment:
      TWES_HOST: "${TWES_HOST:?set TWES_HOST}"' > "$d/compose.deploy.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "the deploy overlay's edge, without rotation, is named" $? 1 "$out" "edge"
# A shop's installation is its own shape (compose.onprem.yaml): read apart from the server's, so the deploy overlay's
# rotated edge never hides the shop's.
rotated='x-logging: &logging
  driver: json-file
  options:
    max-size: 10m
    max-file: "5"'
d=$(project "name: t
$rotated
services:
  a:
    image: busybox
    logging: *logging")
printf '%s\n' "$rotated" 'services:
  edge:
    image: busybox
    logging: *logging' > "$d/compose.deploy.yaml"
printf '%s\n' 'services:
  edge:
    image: busybox
    environment:
      LAN_HOST: "${LAN_HOST:?set LAN_HOST}"' > "$d/compose.onprem.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "a shop's edge without rotation is named beside a server's that has it" $? 1 "$out" "edge (shop)"
printf '%s\n' "$rotated" 'services:
  edge:
    image: busybox
    logging: *logging' > "$d/compose.onprem.yaml"
printf '%s\n' 'services:
  backup:
    volumes: ["${BACKUP_DIRECTORY:-backup-local}:/backup"]
  offsite:
    image: busybox' > "$d/compose.backup-offsite.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "and a service a shop's backup layer adds is read in the shop's shape" $? 1 "$out" "offsite (shop)"
# Each other installation is read too: development's live services, the layers a server and a shop share, the monitor.
alone() { # layer, services: that layer over a compose.yaml whose one service rotates
  local d; d=$(project "name: t
$rotated
services:
  a:
    image: busybox
    logging: *logging"); printf '%s\n' "$2" > "$d/$1"; echo "$d"
}
d=$(alone infra/monitor/compose.yaml 'name: m
services:
  uptime:
    image: busybox')
out=$(bash "$GATE" --root "$d" 2>&1); check "a monitor's service without rotation is named" $? 1 "$out" "uptime (monitor)"
d=$(alone compose.live.yaml 'services:
  watcher:
    image: busybox')
out=$(bash "$GATE" --root "$d" 2>&1); check "a service only development's live layer adds, without rotation, is named" $? 1 "$out" "watcher (development)"
d=$(alone compose.prod.yaml 'services:
  cache:
    image: busybox')
out=$(bash "$GATE" --root "$d" 2>&1); check "a service the production layer adds is read on a server" $? 1 "$out" "cache (server)"
check "and in a shop" 1 1 "$out" "cache (shop)"
d=$(alone compose.release.yaml 'services:
  a:
    logging: !reset null')
out=$(bash "$GATE" --root "$d" 2>&1); check "a rotation the release layer takes away is named" $? 1 "$out" "a (server)"
d=$(alone compose.live.yaml 'services: {}'); rm "$d/infra/monitor/compose.yaml"
out=$(bash "$GATE" --root "$d" 2>&1); check "a layer gone from where it was is refused, not skipped" $? 1 "$out" "monitor: found no infra/monitor/compose.yaml"
# A warning Docker prints beside the configuration leaves it unreadable: that installation was not held, and says so.
mkdir "$TMPDIR/noisy"; printf '#!/bin/sh\ncase "$*" in *compose.onprem.yaml*) echo "WARN an option is deprecated";; esac\nexec %s "$@"\n' "$(command -v docker)" > "$TMPDIR/noisy/docker"
chmod +x "$TMPDIR/noisy/docker"
d=$(alone compose.live.yaml 'services: {}')
out=$(PATH="$TMPDIR/noisy:$PATH" bash "$GATE" --root "$d" 2>&1); check "an installation whose configuration cannot be read is named" $? 1 "$out" "shop: jq could not read its configuration (exit "
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
