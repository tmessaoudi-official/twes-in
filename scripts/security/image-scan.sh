#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly image scan (.github/workflows/image-scan.yml; docs/UPDATE.md): every image a shop or a server runs, read by
# Trivy for its operating system's and its binaries' known vulnerabilities. Fails on a CRITICAL or HIGH that has a fix,
# unless .trivyignore names it with its verdict and an expiry date (exp:YYYY-MM-DD, after which it fails again). One
# without a fix is shown and does not fail: there is nothing to take yet.
#   ours         the three published images at :master, <prefix>/twes-in-{api,web,database}, as scripts/release/publish.sh
#                names them
#   third-party  every image the compose files of a shop, a server or the monitor name by digest (scripts/gates/release-overlay.sh
#                requires one for each a shop or a server starts; the monitor's Gatus and GlitchTip carry theirs, and its
#                postgres is the tag the database image is built on), read from the files, so a bump moves one place
# Trivy itself is pinned by its index digest and run as an image, never through aquasecurity/trivy-action: the March
# 2026 compromise (GHSA-69fq-xp46-6x23) reached the binary 0.69.4, the images 0.69.5 and 0.69.6, and the action's tags.
# 0.77.0 is past it and past what a crafted database could do to the scanner itself (GHSA-mcj4-mphf-j9ff, a path
# traversal, fixed in 0.71.1). It reads the registries itself (--image-src remote), so it is handed no Docker socket. Its
# vulnerability database is fetched at each run and is not pinned: the job holds no secret.
# Usage: image-scan.sh <registry prefix, such as ghcr.io/owner>      (TRIVY_CACHE=<dir> keeps the database between runs)
set -uo pipefail
TRIVY_IMAGE=aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36
[[ $# -eq 1 && -n "$1" ]] || { echo "Usage: image-scan.sh <registry prefix>" >&2; exit 2; }
prefix=${1%/}
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "$TRIVY_IMAGE" =~ ^aquasec/trivy:[0-9.]+@sha256:[0-9a-f]{64}$ ]] || { echo "image-scan: Trivy is not pinned by its digest" >&2; exit 2; }
[[ -f "$root/.trivyignore" ]] || { echo "image-scan: found no .trivyignore" >&2; exit 2; }

mapfile -t third < <(grep -hoE '^[[:space:]]*image: [^[:space:]"]+@sha256:[0-9a-f]{64}' \
  "$root/compose.yaml" "$root/compose.deploy.yaml" "$root/compose.onprem.yaml" "$root/infra/monitor/compose.yaml" | sed 's/^[[:space:]]*image: //' | sort -u)
((${#third[@]})) || { echo "image-scan: found no image named by digest in the compose files: the scan would read nothing of theirs" >&2; exit 2; }
images=("$prefix/twes-in-api:master" "$prefix/twes-in-web:master" "$prefix/twes-in-database:master" "${third[@]}")

cache=${TRIVY_CACHE:-}
own_cache=no
if [[ -z "$cache" ]]; then cache=$(mktemp -d); own_cache=yes; fi
# docker reads a relative path as a volume's name and refuses it: the folder is named from where the scan runs.
[[ "$cache" == /* ]] || cache="$PWD/$cache"
# Made here, and written by whoever runs the scan: Trivy's image runs as root, whose files the cleanup below could not
# remove on a machine where the scan is not root's.
mkdir -p "$cache" || { echo "image-scan: could not make the cache folder $cache" >&2; exit 2; }
cleanup() { [[ "$own_cache" == yes ]] && rm -rf "$cache"; }
trap cleanup EXIT
# Behind a proxy that re-terminates TLS (a claude.ai cloud session), Trivy's database and the registries are read through
# it: its CA is handed over as the Makefile hands it to every toolchain run, only when CCS_EXTRA_CA_FILE names a file,
# so CI scans exactly as before.
extra_ca=()
[[ -n "${CCS_EXTRA_CA_FILE:-}" && -f "$CCS_EXTRA_CA_FILE" ]] \
  && extra_ca=(-v "$CCS_EXTRA_CA_FILE:/etc/ccs-ca.crt:ro" -e SSL_CERT_FILE=/etc/ccs-ca.crt)

failed=() found=no
for image in "${images[@]}"; do
  echo "::group::$image"
  # Exit 3 says what was found, so a scan that could not run (exit 1: a registry or the database unreachable) is told apart.
  docker run --rm "${extra_ca[@]}" -v "$root/.trivyignore:/scan/.trivyignore:ro" -v "$cache:/cache" --user "$(id -u):$(id -g)" "$TRIVY_IMAGE" \
    image --cache-dir /cache --image-src remote --scanners vuln --severity CRITICAL,HIGH --ignore-unfixed \
    --ignorefile /scan/.trivyignore --exit-code 3 --no-progress --skip-version-check "$image"
  status=$?
  echo "::endgroup::"
  case $status in
    0) echo "image-scan: $image — nothing fixable at HIGH or CRITICAL outside .trivyignore" ;;
    3) failed+=("$image: a fixable CRITICAL or HIGH (the table above)"); found=yes ;;
    *) failed+=("$image: Trivy could not scan it (exit $status)") ;;
  esac
done

if ((${#failed[@]})); then
  printf 'image-scan: FAIL — %d of %d image(s):\n' "${#failed[@]}" "${#images[@]}"
  printf '  %s\n' "${failed[@]}"
  [[ "$found" == no ]] || echo "Move the image to a fixed release (docs/UPDATE.md), or triage the finding into .trivyignore with its verdict and exp:."
  ! printf '%s\n' "${failed[@]}" | grep -q 'could not scan' \
    || echo "A scan that could not run says nothing of its image: settle its error above, then run it again."
  exit 1
fi
printf 'image-scan: OK — %d images, nothing fixable at HIGH or CRITICAL outside .trivyignore\n' "${#images[@]}"
