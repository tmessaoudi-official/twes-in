# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by the checks that install the application for real: where the application's files go when this machine's disk is fuller
# than a shop's may be.
#
# The deep health is unhealthy under 20 % of the disk free (app.health.disk_free_minimum), and an update that ends unhealthy
# is taken back: right for a shop, but a cloud session's disk is a shared one whose size says nothing of the room left, so
# no check could install there. The files' volume alone is then a small disk of its own, in memory, which the health reads
# as it reads any other; the bound itself is never loosened. A disk in memory lives as long as something holds it, so a
# container does, through the stops and starts of the check.

FILES_VOLUME_SHARE=25 # percent free under which the volume is made: above the health's 20, since the check's images fill it

files_free() { # prints the percent free where Docker keeps its files, nothing where this machine cannot look
  local docker_root free
  docker_root=$(docker info --format '{{.DockerRootDir}}') || return 1
  # Docker Desktop's folder is in its own machine: its disk is left as it is.
  [[ -d "$docker_root" ]] || return 0
  free=$(df -kP "$docker_root" | LC_ALL=C awk 'NR == 2 { print int($4 * 100 / $2) }') || return 1
  [[ "$free" =~ ^[0-9]+$ ]] || { echo "files-volume: df did not say how much of $docker_root is free" >&2; return 1; }
  echo "$free"
}
files_volume() { # compose project, image already on this machine
  local free
  free=$(files_free) || return 1
  [[ -n "$free" ]] && ((free < FILES_VOLUME_SHARE)) || return 0
  docker volume create --driver local --opt type=tmpfs --opt device=tmpfs --opt o=size=512m,mode=0755 \
    --label "com.docker.compose.project=$1" --label com.docker.compose.volume=api-files "$1_api-files" > /dev/null || return 1
  docker run -d --name "$1-files" --network none --log-opt max-size=10m --log-opt max-file=5 -v "$1_api-files:/files" \
    --entrypoint sleep "$2" infinity > /dev/null || return 1
  echo "files-volume: $free % of this machine's disk is free, less than a shop may run on: $1's files are on a small disk in memory" >&2
}

files_volume_gone() { docker rm -f "$1-files" > /dev/null 2>&1 || true; } # before the project's volumes are removed
