#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/release-overlay.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

# The deployment's files as the real ones are shaped: three things built (the api's Dockerfile for api, worker and the
# toolchain, the web's, the database's under infra/postgres), restore running the image the database builds; two
# third-party services started by tag and digest (a renderer, the edge), and a development one behind a profile by tag.
# A shop's files beside them, its own edge pinned the same way.
PIN="1.37@sha256:$(printf '0%.0s' {1..64})"
project() {
  local d; d=$(mktemp -d)
  mkdir -p "$d/infra/api" "$d/infra/web" "$d/infra/postgres"
  cat > "$d/compose.yaml" <<'EOF'
name: t
services:
  api:
    build: &api {context: ., dockerfile: infra/api/Dockerfile}
  worker:
    build: *api
  web:
    build: {context: ., dockerfile: infra/web/Dockerfile}
  postgres:
    image: busybox
  renderer:
    image: busybox:PIN
  mailpit:
    profiles: [mailpit]
    image: busybox
  tools:
    profiles: [tools]
    build: *api
EOF
  printf 'services:\n  api:\n    restart: unless-stopped\n' > "$d/compose.prod.yaml"
  cat > "$d/compose.backup.yaml" <<'EOF'
services:
  postgres:
    build: {context: infra/postgres}
    image: twes-in-postgres-backup
  backup:
    image: twes-in-postgres-backup
  restore:
    profiles: [restore]
    image: twes-in-postgres-backup
EOF
  printf 'services:\n  backup:\n    environment:\n      BUCKET: "${BACKUP_S3_BUCKET:?set BACKUP_S3_BUCKET}"\n' > "$d/compose.backup-bucket.yaml"
  printf 'services:\n  edge:\n    image: busybox:PIN\n    environment:\n      HOST: "${TWES_HOST:?set TWES_HOST}"\n' > "$d/compose.deploy.yaml"
  printf 'services:\n  backup:\n    environment:\n      SCHEDULE: due\n' > "$d/compose.backup-local.yaml"
  printf 'services:\n  backup:\n    environment:\n      OFFSITE: "${BACKUP_S3_BUCKET:?set BACKUP_S3_BUCKET}"\n' > "$d/compose.backup-offsite.yaml"
  printf 'services:\n  backup:\n    environment:\n      DRIVE: "${BACKUP_DRIVE_FOLDER:?set BACKUP_DRIVE_FOLDER}"\n' > "$d/compose.backup-drive.yaml"
  printf 'services:\n  edge:\n    image: busybox:PIN\n    environment:\n      HOST: "${LAN_HOST:?set LAN_HOST}"\n' > "$d/compose.onprem.yaml"
  printf 'services:\n  public-edge:\n    image: busybox:PIN\n    environment:\n      HOST: "${PUBLIC_HOST:?set PUBLIC_HOST}"\n' > "$d/compose.onprem-public.yaml"
  sed -i "s/busybox:PIN/busybox:$PIN/" "$d/compose.yaml" "$d/compose.deploy.yaml" "$d/compose.onprem.yaml" "$d/compose.onprem-public.yaml"
  cat > "$d/compose.release.yaml" <<'EOF'
services:
  api: {image: "${TWES_API_IMAGE:?set TWES_API_IMAGE}", build: !reset null}
  worker: {image: "${TWES_API_IMAGE:?set TWES_API_IMAGE}", build: !reset null}
  web: {image: "${TWES_WEB_IMAGE:?set TWES_WEB_IMAGE}", build: !reset null}
  postgres: {image: "${TWES_DATABASE_IMAGE:?set TWES_DATABASE_IMAGE}", build: !reset null}
  backup: {image: "${TWES_DATABASE_IMAGE:?set TWES_DATABASE_IMAGE}"}
  restore: {image: "${TWES_DATABASE_IMAGE:?set TWES_DATABASE_IMAGE}"}
EOF
  echo "$d"
}
run() { local out; out=$(bash "$GATE" --root "$1" 2>&1); echo "$?"; echo "$out"; }
verdict() { local r; r=$(run "$2"); check "$1" "$(head -1 <<<"$r")" "$3" "$(tail -n +2 <<<"$r")" "$4"; }

d=$(project)
verdict "every built service runs its digest and builds nothing, every third-party one its tag and digest" "$d" 0 "6 services run a published image by its digest, none builds, 3 images required, 5 third-party services started by tag and digest"

d=$(project); sed -i 's/  web: {image: "${TWES_WEB_IMAGE:?set TWES_WEB_IMAGE}", build: !reset null}/  web: {image: "${TWES_WEB_IMAGE:?set TWES_WEB_IMAGE}"}/' "$d/compose.release.yaml"
verdict "a service that keeps its build is refused" "$d" 1 "web still builds"

d=$(project); sed -i '/^  restore:/d' "$d/compose.release.yaml"
verdict "a service running a built image's tag is refused" "$d" 1 "restore runs twes-in-postgres-backup, wanted \${TWES_DATABASE_IMAGE}"

d=$(project); sed -i 's/  worker: {image: "${TWES_API_IMAGE:?set TWES_API_IMAGE}"/  worker: {image: "${TWES_WEB_IMAGE:?set TWES_WEB_IMAGE}"/' "$d/compose.release.yaml"
verdict "a service given another part's image is refused" "$d" 1 "worker runs ghcr.invalid/twes-in-web@"

d=$(project); sed -i 's/${TWES_WEB_IMAGE:?set TWES_WEB_IMAGE}/${TWES_WEB_IMAGE:-twes-in-web}/' "$d/compose.release.yaml"
verdict "an image with a default is refused" "$d" 1 "TWES_WEB_IMAGE is not required"

d=$(project); printf '  gotenberg:\n    build: {context: ., dockerfile: infra/gotenberg/Dockerfile}\n' >> "$d/compose.yaml"
verdict "a new build the gate cannot name is refused" "$d" 1 "gotenberg builds something this gate cannot name"

d=$(project); sed -i "s/busybox:$PIN/busybox:1.37/" "$d/compose.deploy.yaml"
verdict "a server's third-party image named by tag alone is refused" "$d" 1 "the server starts edge on busybox:1.37: name it by tag and index digest"

d=$(project); sed -i "s/busybox:$PIN/busybox:1.37/" "$d/compose.onprem.yaml"
verdict "a shop's third-party image named by tag alone is refused" "$d" 1 "the shop starts edge on busybox:1.37: name it by tag and index digest"

d=$(project); sed -i "s/busybox:$PIN/busybox@sha256:$(printf '0%.0s' {1..64})/" "$d/compose.yaml"
verdict "a digest without its tag, which says no version, is refused" "$d" 1 "the server starts renderer on busybox@sha256:"

d=$(project); sed -i '/profiles: \[mailpit\]/d' "$d/compose.yaml"
verdict "a development service by tag that loses its profile, and so starts, is refused" "$d" 1 "the shop starts mailpit on busybox"

d=$(project); sed -i "s/busybox:$PIN/busybox:1.37/" "$d/compose.onprem-public.yaml"
verdict "a shop's edge on the internet with no digest is refused" "$d" 1 "public-edge"
d=$(project); rm "$d/compose.onprem.yaml"
verdict "a missing shop overlay is refused" "$d" 1 "found no compose.onprem.yaml"

d=$(project); rm "$d/compose.release.yaml"
verdict "a missing overlay is refused" "$d" 1 "found no compose.release.yaml"

# A warning Docker prints beside the configuration leaves it unreadable: that installation was not held, and says so.
mkdir "$TMPDIR/noisy"; printf '#!/bin/sh\ncase "$*" in *compose.onprem.yaml*) echo "WARN an option is deprecated";; esac\nexec %s "$@"\n' "$(command -v docker)" > "$TMPDIR/noisy/docker"
chmod +x "$TMPDIR/noisy/docker"
d=$(project); sed -i "s|$PIN|1.37|" "$d/compose.onprem.yaml"
verdict "  (the shop's edge started by its tag alone is refused)" "$d" 1 "the shop starts edge on"
out=$(PATH="$TMPDIR/noisy:$PATH" bash "$GATE" --root "$d" 2>&1); check "an installation whose configuration cannot be read is named" $? 1 "$out" "jq could not read the shop's configuration (exit "

echo "release-overlay.test: $pass passed, $fail failed"
((fail == 0))
