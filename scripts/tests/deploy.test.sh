#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
# None of the machine's own git settings: a developer's commit.gpgsign would sign the fixtures with a real key.
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
# No input of the caller's: the docker below reads its own whole, and would wait for ever on one left open. A case that
# types something pipes it in.
exec < /dev/null
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@t GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@t
DIGEST=$(printf 'a%.0s' {1..64})
# A checkout with the deploy script and the version script, committed and tagged as a release, and a docker that writes
# down how compose was called and with which images, pulls whatever it is given (PULL_CUT: nothing comes, or nothing whose
# name holds it), and says every image was built from LABEL_REV, but ABSENT ones, not on this machine until pulled. The
# services name the images of IMAGES beside the release's own. An up says whether releases/starting stood as it ran, when STARTING names it. An exec or
# a run reads its caller's input whole, as compose's does: one not given /dev/null takes the answers typed after it.
repo() {
  local d; d=$(mktemp -d)
  mkdir -p "$d/scripts/deploy" "$d/api" "$d/web"
  cp "$HERE/deploy/deploy.sh" "$HERE/deploy/mounts-digest.sh" "$d/scripts/deploy/"; cp "$HERE/build-version.sh" "$d/scripts/"
  echo a > "$d/api/a.php"; echo w > "$d/web/w.ts"
  git -C "$d" init -q && git -C "$d" add -A && git -C "$d" commit -qm release
  git -C "$d" tag v2026.10.12.1
  echo "$d"
}
# The edge counts, holds back and locks out by the visitor's address. Published with no address, a port answers on the
# server's IPv6 ones too, and Docker hands an IPv4-only network each of those visitors under one address, its own.
open_ports=$(sed -n '/^  edge:/,/^  api:/p' "$HERE/../compose.deploy.yaml" | grep -oE '"[^"]*(80:80|443:443)[^"]*"' | tr '\n' ' ')
check "a deployment's edge is published on IPv4 alone, where it sees who asks" 0 0 "$open_ports" '"0.0.0.0:80:80" "0.0.0.0:443:443" "0.0.0.0:443:443/udp" '
mkdir -p "$TMPDIR/bin"
cat > "$TMPDIR/bin/docker" <<'EOF'
#!/usr/bin/env bash
case "$1" in
  pull) [[ "${PULL_CUT:-}" != 1 && ( -z "${PULL_CUT:-}" || "$*" != *"$PULL_CUT"* ) ]] || { echo "error pulling image: TLS handshake timeout" >&2; exit 18; }
    echo "${@: -1}" >> "$TMPDIR/docker.pulled"; [[ "$*" == *" -q"* ]] || echo "${@: -1}: Pull complete" ;;
  image) for name in ${ABSENT:-}; do
      [[ "${@: -1}" != "$name" ]] || grep -qxF -e "$name" "$TMPDIR/docker.pulled" 2>/dev/null || { echo "Error: No such image: $name" >&2; exit 1; }
    done
    [[ -z "${IMAGE_MISSING:-}" ]] || { echo "Error: No such image: ${@: -1}" >&2; exit 1; }; printf '%s\n' "${LABEL_REV:-}" ;;
  compose)
    # --reset: the counts (SUMMARY, exiting 3 when it names a fiscal record), the backup's label (BACKUP_LABEL), the
    # emptying (EMPTY_EXIT) and the operator, each call and what it was given written down.
    echo "$*" >> "$TMPDIR/compose.calls"
    if [[ " $* " == *" exec "* || " $* " == *" run "* ]] && [[ ! -t 0 ]]; then
      cat > "$TMPDIR/compose-input.$$"; exec < "$TMPDIR/compose-input.$$"; rm -f "$TMPDIR/compose-input.$$"
    fi
    case "$*" in
      *"app:fiscal:inventory --summary"*) echo "${SUMMARY:-fiscal-records=0 fiscal-companies=0 companies=2}"; [[ "${SUMMARY:-}" != fiscal-records=[1-9]* ]] || exit 3; exit 0 ;;
      *"twes-backup before-update"*) [[ -z "${BACKUP_LABEL:-}" ]] || { echo "x before-update: $BACKUP_LABEL"; exit 0; } ;;
      *"app:platform:reset"*) { echo "$*"; cat; } > "$TMPDIR/emptied"
        # As the image's entrypoint and the command say it, all on one output: the wait, the question, then the record or why not.
        printf 'Waiting for the database...\n\n Type %s to go on:\n > \n' twes-in
        [[ -z "${EMPTY_EXIT:-}" ]] || { echo ' [ERROR] Nothing emptied.'; exit "$EMPTY_EXIT"; }; echo '{"tables":40}'; exit 0 ;;
      *"app:legal:seed-drafts"*) exit "${DRAFTS_EXIT:-0}" ;;
      *"app:seed"*) { echo "$*"; cat; } > "$TMPDIR/seeded"; exit 0 ;;
    esac
    if [[ " $* " == *" config --images "* ]]; then printf '%s\n' "$TWES_API_IMAGE" "$TWES_WEB_IMAGE" "$TWES_DATABASE_IMAGE" ${IMAGES:-}; exit 0; fi
    # The merged configuration deploy.sh reads the secrets from: those SECRETS names, each from its variable.
    if [[ " $* " == *" config"* ]]; then
      # And the paths MOUNTS names, bind-mounted by one service, in the long syntax compose writes them out in.
      if [[ -z "${MOUNTS:-}" ]]; then echo "services: {}"; else
        printf 'services:\n  edge:\n    volumes:\n'
        for path in $MOUNTS; do printf '      - type: bind\n        source: %s\n        target: /mounted\n        read_only: true\n        bind: {}\n' "$path"; done
        printf '      - type: volume\n        source: edge-data\n        target: /data\n'
      fi
      [[ -z "${SECRETS:-}" ]] || echo "secrets:"
      for name in ${SECRETS:-}; do printf '  %s:\n    environment: %s\n' "${name,,}" "$name"; done
      exit 0
    fi
    printf '%s\n' "API_BUILD_VERSION=${API_BUILD_VERSION:-}" "TWES_API_IMAGE=${TWES_API_IMAGE:-}" \
      "TWES_WEB_IMAGE=${TWES_WEB_IMAGE:-}" "TWES_DATABASE_IMAGE=${TWES_DATABASE_IMAGE:-}" \
      "TWES_SECRETS_DIGEST=${TWES_SECRETS_DIGEST:-}" "TWES_MOUNTS_DIGEST=${TWES_MOUNTS_DIGEST:-}" "$@" > "$TMPDIR/docker.args"
    [[ "$*" != *" up "* || -z "${STARTING:-}" ]] || cat "$STARTING" > "$TMPDIR/starting.seen" 2>/dev/null || echo none > "$TMPDIR/starting.seen"
    exit "${COMPOSE_EXIT:-0}" ;;
esac
EOF
chmod +x "$TMPDIR/bin/docker"
envfile() { local d f; d=$(mktemp -d); f="$d/deploy.env"; printf 'TWES_HOST=x\n%s' "${1:-}" > "$f"; chmod 600 "$f"; echo "$f"; }
staging_values() { envfile $'DEPLOY_ENV=staging\nBACKUP_S3_PREFIX=staging/\n'; }
release_lines() { # commit
  printf 'TWES_REVISION=%s\nTWES_API_IMAGE=ghcr.invalid/o/twes-in-api@sha256:%s\nTWES_WEB_IMAGE=ghcr.invalid/o/twes-in-web@sha256:%s\nTWES_DATABASE_IMAGE=ghcr.invalid/o/twes-in-database@sha256:%s\n' \
    "$1" "$DIGEST" "$DIGEST" "$DIGEST"
}
annotate() { # repo, message: the release tag again, annotated
  git -C "$1" tag -d v2026.10.12.1 >/dev/null; git -C "$1" tag -a v2026.10.12.1 -m "$2"
}
# DISK_FULL: no byte more can be written to any file, as on a full disk: a file is still made, and stays empty.
run() { rm -f "$TMPDIR/docker.args" "$TMPDIR/docker.pulled"; local d=$1; shift; (cd "$TMPDIR" && { [[ -z "${DISK_FULL:-}" ]] || { trap '' XFSZ; ulimit -f 0; }; } && PATH="$TMPDIR/bin:$PATH" LABEL_REV="${LABEL_REV:-$(git -C "$d" rev-parse HEAD)}" bash "$d/scripts/deploy/deploy.sh" "$@" 2>&1); }
called() { [[ -f "$TMPDIR/docker.args" ]] && tr '\n' ' ' < "$TMPDIR/docker.args"; }
echo "deploy"

# --build: a self-hosted instance, built here from the release it checked out.
d=$(repo); e=$(envfile)
out=$(run "$d" --build "$e"); check "a clean release tag deploys" $? 0 "$out" "v2026.10.12.1"
check "with the five files and the instance's own values" 0 0 "$(called)" "--env-file $e -f compose.yaml -f compose.prod.yaml -f compose.backup.yaml -f compose.backup-bucket.yaml -f compose.deploy.yaml up -d --build --wait --remove-orphans"
check "built as the version git says it is" 0 0 "$(called)" "API_BUILD_VERSION=$(TZ=Europe/Paris git -C "$d" log -1 --format=%cd --date=format-local:%Y.%m.%d).1 "

d=$(repo); e=$(envfile); echo b > "$d/api/b.php"; git -C "$d" add -A; git -C "$d" commit -qm after
out=$(run "$d" --build "$e"); check "a commit past the tag is refused" $? 1 "$out" "release tag"
[[ -z "$(called)" ]]; check "and nothing is built" $? 0 "" ""

d=$(repo); e=$(envfile); git -C "$d" tag -d v2026.10.12.1 >/dev/null; git -C "$d" tag beta
out=$(run "$d" --build "$e"); check "a tag that is not a release's is refused" $? 1 "$out" "release tag"

d=$(repo); e=$(envfile); echo x > "$d/api/untracked.php"
out=$(run "$d" --build "$e"); check "an untracked file, which the images would copy, is refused" $? 1 "$out" "api/untracked.php"

d=$(repo); e=$(envfile); echo changed >> "$d/web/w.ts"
out=$(run "$d" --build "$e"); check "a changed file is refused" $? 1 "$out" "web/w.ts"

d=$(repo); e=$(envfile); chmod 644 "$e"
out=$(run "$d" --build "$e"); check "values others may read are refused" $? 1 "$out" "600"
[[ -z "$(called)" ]]; check "and nothing is built" $? 0 "" ""

d=$(repo)
out=$(run "$d" --build "$TMPDIR/none.env"); check "a missing file is refused" $? 1 "$out" "none.env"

d=$(repo); e=$(staging_values)
out=$(run "$d" --build "$e"); check "staging's values never deploy a production instance" $? 1 "$out" "staging"

# Files in a bucket have a layer of their own, which mounts the bucket's secret key; a shop's stay on its computer.
d=$(repo); e=$(envfile $'FILES_STORAGE=s3\n')
out=$(run "$d" --build "$e"); check "files in a bucket deploy" $? 0 "$out" "v2026.10.12.1"
check "  through the layer that mounts the bucket's key" 0 0 "$(called)" "-f compose.deploy.yaml -f compose.files-bucket.yaml up -d"
d=$(repo); e=$(envfile $'FILES_STORAGE=S3\n')
out=$(run "$d" --build "$e"); check "files kept nowhere known are refused" $? 1 "$out" "FILES_STORAGE=S3: local, the volume the backups copy, or s3, a bucket"
[[ -z "$(called)" ]]; check "  and nothing is built" $? 0 "" ""
d=$(repo); e=$(envfile $'TWES_INSTALL=onprem\nFILES_STORAGE=s3\n')
out=$(run "$d" --release "$e"); check "a shop's files in a bucket are refused" $? 1 "$out" "a shop's files stay on its own computer"
[[ -z "$(called)" ]]; check "and nothing is built" $? 0 "" ""
d=$(repo); e=$(envfile $'FILES_STORAGE=local\n')
out=$(run "$d" --build "$e"); check "files on the local volume deploy" $? 0 "$out" "v2026.10.12.1"

# Each secret the installation mounts is filled in the values: compose would start the instance with nothing mounted.
d=$(repo); e=$(envfile $'MAILER_DSN=smtp://u:p@relay:587\nMONITOR_TOKEN=\n')
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); check "a secret left empty in the values is refused" $? 1 "$out" "give no value to MONITOR_TOKEN"
[[ -z "$(called)" ]]; check "and nothing is started" $? 0 "" ""
d=$(repo); e=$(envfile $'MAILER_DSN=smtp://u:p@relay:587\n')
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); check "a secret missing from the values is refused" $? 1 "$out" "give no value to MONITOR_TOKEN"
d=$(repo); e=$(envfile $'MAILER_DSN=""\nMONITOR_TOKEN=t\n')
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); check "a secret quoted empty is refused" $? 1 "$out" "give no value to MAILER_DSN"
d=$(repo); e=$(envfile $'MAILER_DSN=smtp://u:p@relay:587\nMONITOR_TOKEN=t\n')
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); check "every secret filled deploys" $? 0 "$out" "v2026.10.12.1"

# Compose keeps a container whose secret's value alone changed, and it reads the old one: the digest of the values,
# a label of every service mounting one, is what makes a rotated secret recreate them.
digest_of() { called | grep -o 'TWES_SECRETS_DIGEST=[^ ]*' | cut -d= -f2; }
first=$(digest_of)
[[ "$first" =~ ^[0-9a-f]{64}$ ]]; check "compose is handed the digest of the secrets' values" $? 0 "$first" ""
[[ "$(called)" != *"relay:587"* ]]; check "  never a value itself" $? 0 "$(called)" ""
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); [[ "$(digest_of)" == "$first" ]]
check "  the same while nothing is rotated, so nothing is recreated for nothing" $? 0 "$(digest_of) $first" ""
d=$(repo); e=$(envfile $'MAILER_DSN=smtp://u:p@relay:587\nMONITOR_TOKEN=rotated\n')
out=$(SECRETS="MAILER_DSN MONITOR_TOKEN" run "$d" --build "$e"); [[ "$(digest_of)" =~ ^[0-9a-f]{64}$ && "$(digest_of)" != "$first" ]]
check "  another once one secret is rotated" $? 0 "$(digest_of) $first" ""

# Compose keeps a container whose configuration is unchanged, and its mount keeps the file it started with: the digest
# of the files the services mount, a label of each, is what makes an update's new Caddyfile reach the edge.
mounts_of() { called | grep -o 'TWES_MOUNTS_DIGEST=[^ ]*' | cut -d= -f2; }
m=$(mktemp -d); printf 'old\n' > "$m/Caddyfile"; mkdir "$m/source"; printf 'a\n' > "$m/source/a.php"
d=$(repo); e=$(envfile)
out=$(MOUNTS="$m/Caddyfile $m/source" run "$d" --build "$e"); first=$(mounts_of)
[[ "$first" =~ ^[0-9a-f]{64}$ ]]; check "compose is handed the digest of the files the services mount" $? 0 "$first $out" ""
out=$(MOUNTS="$m/Caddyfile $m/source" run "$d" --build "$e"); [[ "$(mounts_of)" == "$first" ]]
check "  the same while no mounted file changed, so nothing is recreated for nothing" $? 0 "$(mounts_of) $first" ""
printf 'b\n' > "$m/source/a.php"
out=$(MOUNTS="$m/Caddyfile $m/source" run "$d" --build "$e"); [[ "$(mounts_of)" == "$first" ]]
check "  the same when only a mounted directory's content changed, which its mount sees by itself" $? 0 "$(mounts_of) $first" ""
printf 'new\n' > "$m/Caddyfile.next"; mv "$m/Caddyfile.next" "$m/Caddyfile"
out=$(MOUNTS="$m/Caddyfile $m/source" run "$d" --build "$e"); [[ "$(mounts_of)" =~ ^[0-9a-f]{64}$ && "$(mounts_of)" != "$first" ]]
check "  another once a mounted file is written anew, as a checkout writes it" $? 0 "$(mounts_of) $first" ""

out=$(run "$d" "$e"); check "a way of deploying must be named" $? 2 "$out" "Usage"
out=$(run "$d" --build); check "the values file must be named" $? 2 "$out" "Usage"
out=$(run "$d" --staging "$e"); check "staging names its release file" $? 2 "$out" "Usage"

# --release: production, from the images the release tag names, nothing built.
d=$(repo); e=$(envfile); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "twes-in v2026.10.12.1

$(release_lines "$head")"
out=$(run "$d" --release "$e"); check "an annotated release tag deploys its images" $? 0 "$out" "v2026.10.12.1"
check "  each download showing its own progress, never quiet" 0 0 "$out" "twes-in-web@sha256:$DIGEST: Pull complete"
check "by their digests, over the release overlay, building nothing" 0 0 "$(called)" "-f compose.deploy.yaml -f compose.release.yaml up -d --no-build --wait --remove-orphans"
check "the api image is the tag's" 0 0 "$(called)" "TWES_API_IMAGE=ghcr.invalid/o/twes-in-api@sha256:$DIGEST"
check "the database image is the tag's" 0 0 "$(called)" "TWES_DATABASE_IMAGE=ghcr.invalid/o/twes-in-database@sha256:$DIGEST"
check "each image is pulled by its digest first" 0 0 "$(tr '\n' ' ' < "$TMPDIR/docker.pulled")" "ghcr.invalid/o/twes-in-web@sha256:$DIGEST"
check "and the release is written down beside the values" 0 0 "$(cat "$(dirname "$e")/releases/$head.env" 2>&1)" "TWES_WEB_IMAGE=ghcr.invalid/o/twes-in-web@sha256:$DIGEST"
check "  with a line of history" 0 0 "$(tail -1 "$(dirname "$e")/releases/history" 2>&1)" "deployed $head release"

# releases/starting tells a release that failed from one that was never tried: twes takes the shop back from the first and
# leaves the second for its next try.
d=$(repo); e=$(envfile); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"; s=$(dirname "$e")/releases/starting
out=$(STARTING=$s run "$d" --release "$e"); check "the release being started is written down while its containers start" 0 0 "$(cat "$TMPDIR/starting.seen")" "$head"
[[ ! -e "$s" ]]; check "  and no longer once they answer" $? 0 "$out" ""
out=$(COMPOSE_EXIT=1 run "$d" --release "$e"); check "  it stays when they do not" $? 1 "$(cat "$s" 2>&1)" "$head"
rm -f "$s"; lines=$(wc -l < "$(dirname "$e")/releases/history")
out=$(PULL_CUT=1 run "$d" --release "$e"); check "an image that cannot be fetched: 75, which says to try again" $? 75 "$out" "could not be fetched: read docker's answer above; nothing was started"
[[ -z "$(called)" && ! -e "$s" && "$(wc -l < "$(dirname "$e")/releases/history")" == "$lines" ]]; check "  nothing started, nothing written down as failed" $? 0 "$(called)" ""
# So for the images the release does not build, the edge's and the PDF engine's: asked of compose, they would be fetched once
# the start is written down, and a line cut there would read as a release that failed.
edge=caddy:9@sha256:$DIGEST pdf=gotenberg/gotenberg:9@sha256:$DIGEST
out=$(IMAGES="$edge $pdf" ABSENT="$pdf" run "$d" --release "$e"); check "an image of another's not on this machine is fetched before anything starts" $? 0 "$(tail -n 1 "$TMPDIR/docker.pulled")" "$pdf"
[[ "$(cat "$TMPDIR/docker.pulled")" != *"$edge"* ]]; check "  one already here is not asked of its registry again" $? 0 "$(cat "$TMPDIR/docker.pulled")" ""
lines=$(wc -l < "$(dirname "$e")/releases/history")
out=$(IMAGES="$edge $pdf" ABSENT="$pdf" PULL_CUT=gotenberg run "$d" --release "$e"); check "  one that cannot be fetched: 75 as well" $? 75 "$out" "$pdf could not be fetched: read docker's answer above; nothing was started"
[[ -z "$(called)" && ! -e "$s" && "$(wc -l < "$(dirname "$e")/releases/history")" == "$lines" ]]; check "  nothing started, nothing written down as failed" $? 0 "$(called)" ""
out=$(IMAGES="$edge $pdf" ABSENT="$pdf" run "$d" --again "$e"); [[ ! -e "$TMPDIR/docker.pulled" ]]; check "  started again, nothing is fetched" $? 0 "$out" ""
# Made and left empty by a full disk, it would read as a start that was tried, and an update that touched nothing would be
# taken back and never applied again by itself.
out=$(DISK_FULL=1 run "$d" --release "$e"); check "a disk too full to write it: refused, saying so" $? 1 "$out" "refused — $s could not be written (is the disk full?): nothing was started"
[[ ! -e "$TMPDIR/docker.args" && -z "$(ls "$(dirname "$s")" | grep starting)" ]]; check "  no container touched, and none left empty to say one was" $? 0 "$(ls "$(dirname "$s")")" ""
# Which release runs is read from the history alone: a deployment whose line is lost counts as failed, and says why.
h=$(dirname "$s")/history; mv "$h" "$h.kept"; ln -s /dev/full "$h"
out=$(run "$d" --release "$e"); check "a deployment whose line of history cannot be written: failed, saying so" $? 1 "$out" "$head runs, but $h could not be written (is the disk full?): it counts as not deployed"
check "  its start still written down as tried" 0 0 "$(cat "$s" 2>&1)" "$head"
rm -f "$h" "$s"; mv "$h.kept" "$h"
# A power cut keeps what was synced: the mark gone and the line lost would say a release that ran was never tried.
printf '#!/usr/bin/env bash\n[[ "$1" != */history ]]\n' > "$TMPDIR/bin/sync"; chmod +x "$TMPDIR/bin/sync"
out=$(run "$d" --release "$e"); check "a line of history not known to be on the disk: deployed, its start still written down as tried" $? 0 "$(cat "$s" 2>&1)" "$head"
rm -f "$TMPDIR/bin/sync"

d=$(repo); e=$(envfile)
out=$(run "$d" --release "$e"); check "a lightweight tag, which names no image, is refused" $? 1 "$out" "annotated"
[[ -z "$(called)" ]]; check "and nothing starts" $? 0 "" ""

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)" | sed 's/^TWES_WEB_IMAGE=.*/TWES_WEB_IMAGE=ghcr.invalid\/o\/twes-in-web:latest/')"
out=$(run "$d" --release "$e"); check "an image named by a tag, not a digest, is refused" $? 1 "$out" "web image by its digest"

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)" | sed 's/twes-in-database@/twes-in-api@/')"
out=$(run "$d" --release "$e"); check "another part's image in a part's place is refused" $? 1 "$out" "database image by its digest"

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(printf 'b%.0s' {1..40})")"
out=$(run "$d" --release "$e"); check "a tag naming another commit's images is refused" $? 1 "$out" "bbbbbbbb"

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(LABEL_REV=$(printf 'c%.0s' {1..40}) run "$d" --release "$e"); check "an image built from another commit than it claims is refused" $? 1 "$out" "built from cccccccc"
[[ -z "$(called)" ]]; check "and nothing starts" $? 0 "" ""

d=$(repo); e=$(staging_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "staging's values never deploy production's release" $? 1 "$out" "staging"

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)" | sed 's|ghcr.invalid/o/|localhost:5099/o/|')"
out=$(run "$d" --release "$e"); check "a registry named with its port is a registry" $? 0 "$out" "running"

# --staging: any commit master published, from the release file the registry gave, nothing built.
d=$(repo); e=$(staging_values); echo c > "$d/api/c.php"; git -C "$d" add -A; git -C "$d" commit -qm next; head=$(git -C "$d" rev-parse HEAD)
r="$TMPDIR/release.env"; release_lines "$head" > "$r"
out=$(run "$d" --staging "$e" "$r"); check "a published commit with no tag deploys on staging" $? 0 "$out" "$head"
check "  by its digests, building nothing" 0 0 "$(called)" "-f compose.release.yaml up -d --no-build --wait --remove-orphans"
check "  and is written down" 0 0 "$(tail -1 "$(dirname "$e")/releases/history" 2>&1)" "deployed $head staging"

d=$(repo); e=$(envfile $'BACKUP_S3_PREFIX=staging/\n'); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD)" > "$r"
out=$(run "$d" --staging "$e" "$r"); check "values that do not say DEPLOY_ENV=staging are refused" $? 1 "$out" "DEPLOY_ENV=staging"

d=$(repo); e=$(envfile $'DEPLOY_ENV=staging\n'); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD)" > "$r"
out=$(run "$d" --staging "$e" "$r"); check "staging's backups go under their own prefix, never production's" $? 1 "$out" "BACKUP_S3_PREFIX=staging/"

d=$(repo); e=$(staging_values); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD~0)" > "$r"
echo d > "$d/api/d.php"; git -C "$d" add -A; git -C "$d" commit -qm later
out=$(run "$d" --staging "$e" "$r"); check "a checkout at another commit than the release is refused" $? 1 "$out" "git checkout --detach"

d=$(repo); e=$(staging_values); r="$TMPDIR/release.env"
{ release_lines "$(git -C "$d" rev-parse HEAD)"; echo "TWES_API_IMAGE=\$(touch $TMPDIR/ran)"; } > "$r"
out=$(run "$d" --staging "$e" "$r"); check "a release file is read as data, never run" $? 1 "$out" "api image by its digest"
[[ ! -e "$TMPDIR/ran" ]]; check "  and what it held did not run" $? 0 "" ""

d=$(repo); e=$(staging_values); r="$TMPDIR/release.env"; head=$(git -C "$d" rev-parse HEAD); release_lines "$head" > "$r"
out=$(COMPOSE_EXIT=1 run "$d" --staging "$e" "$r"); check "a start that fails fails the deploy" $? 1 "$out" "did not start"
check "  and is written down as failed, so a follower does not try it again and again" 0 0 "$(tail -1 "$(dirname "$e")/releases/history" 2>&1)" "failed $head staging"

# TWES_INSTALL=onprem: a shop's installation (docs/START.md § 16), its backups in its own folder, behind its own edge.
onprem_values() { envfile "TWES_INSTALL=onprem
${1:-}"; }
d=$(repo); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "a shop's installation deploys a release" $? 0 "$out" "running"
check "  with its folder for backups and its own edge, by digest" 0 0 "$(called)" "--env-file $e -f compose.yaml -f compose.prod.yaml -f compose.backup.yaml -f compose.backup-local.yaml -f compose.onprem.yaml -f compose.release.yaml up -d --no-build --wait --remove-orphans"
[[ "$(called)" != *"compose.deploy.yaml"* && "$(called)" != *"compose.backup-bucket.yaml"* ]]; check "  and never a server's edge or bucket" $? 0 "$(called)" ""

d=$(repo); e=$(onprem_values 'BACKUP_OFFSITE=on'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "the off-site copy switched on" $? 0 "$out" "running"
check "  adds its layer over the folder" 0 0 "$(called)" "-f compose.backup-local.yaml -f compose.backup-offsite.yaml -f compose.onprem.yaml"
d=$(repo); e=$(onprem_values $'BACKUP_OFFSITE=on\nBACKUP_OFFSITE_KIND=drive'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "  going to the shop's Drive" $? 0 "$out" "running"
check "  adds that layer in the bucket's place" 0 0 "$(called)" "-f compose.backup-local.yaml -f compose.backup-drive.yaml -f compose.onprem.yaml"
d=$(repo); e=$(onprem_values $'BACKUP_OFFSITE=on\nBACKUP_OFFSITE_KIND=dropbox'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "  a place it does not know is refused, never read as a bucket" $? 1 "$out" "BACKUP_OFFSITE_KIND"
[[ -z "$(called)" ]]; check "  and nothing starts" $? 0 "" ""
d=$(repo); e=$(onprem_values 'BACKUP_OFFSITE=off'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); [[ "$(called)" != *"compose.backup-offsite.yaml"* ]]; check "  and switched off, leaves it out" $? 0 "$(called)" ""
d=$(repo); e=$(onprem_values 'BACKUP_OFFSITE=yes'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "  any other word is refused, never read as one or the other" $? 1 "$out" "BACKUP_OFFSITE"
[[ -z "$(called)" ]]; check "  and nothing starts" $? 0 "" ""

# The outside names and ports (docs/SPEC.md § 7, 2026-11-01 10:20): compose writes them into every origin as they are, so
# a scheme, a path or a port in a name, or a port that is no port, would start the shop on origins nothing answers.
d=$(repo); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
e=$(onprem_values $'TAILNET_HOST=shop-pc.tail0000.ts.net\nPUBLIC_HOST=shop.example.org\nPUBLIC_HTTPS_PORT=443\nPUBLIC_HTTP_PORT=80')
out=$(run "$d" --release "$e"); check "a shop given its Tailscale and public names deploys" $? 0 "$out" "running"
check "  saying that its edge answers neither yet, and what to do" 0 0 "$out" "deploy: no site of this shop's edge answers https://shop-pc.tail0000.ts.net (TAILNET_HOST): empty it in $e"
check "  each of the two" 0 0 "$out" "answers https://shop.example.org (PUBLIC_HOST): empty it in $e"
out=$(run "$d" --compose "$e" ps); [[ "$out" != *"no site"* ]]; check "  a compose command saying nothing of its own" $? 0 "$out" ""
mkdir -p "$d/infra/onprem"; printf '# {$PUBLIC_HOST} has none yet\nhttps://{$TAILNET_HOST} {\n}\n' > "$d/infra/onprem/Caddyfile"
git -C "$d" add -A; git -C "$d" commit -qm edge; git -C "$d" tag -f v2026.10.12.1 >/dev/null; annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); [[ "$out" == *"running"* && "$out" != *"(TAILNET_HOST)"* && "$out" == *"(PUBLIC_HOST)"* ]]; check "  a name the edge has a site for is no longer said" $? 0 "$out" ""
check "  the Tailscale name adding its door, on this computer alone, after the shop's own layer" 0 0 "$(called)" "-f compose.onprem.yaml -f compose.onprem-tailnet.yaml -f "
printf 'https://{$PUBLIC_HOST} {\n}\n' > "$d/infra/onprem/public.Caddyfile"
git -C "$d" add -A; git -C "$d" commit -qm public; git -C "$d" tag -f v2026.10.12.1 >/dev/null; annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); [[ "$out" == *"running"* && "$out" != *"no site"* ]]; check "  nor is the public one, once its own edge is there" $? 0 "$out" ""
check "  which its name adds, after Tailscale's door" 0 0 "$(called)" "-f compose.onprem.yaml -f compose.onprem-tailnet.yaml -f compose.onprem-public.yaml -f compose.release.yaml"
e=$(onprem_values $'TAILNET_HOST=\nPUBLIC_HOST=\nPUBLIC_HTTPS_PORT=\nPUBLIC_HTTP_PORT=')
out=$(run "$d" --release "$e"); check "  and with all four left empty, off" $? 0 "$out" "running"
[[ "$(called)" != *compose.onprem-tailnet.yaml* ]]; check "  with no door for Tailscale" $? 0 "$(called)" ""
[[ "$(called)" != *compose.onprem-public.yaml* ]]; check "  nor any edge on the internet" $? 0 "$(called)" ""
for bad in 'TAILNET_HOST=https://shop-pc.tail0000.ts.net' 'TAILNET_HOST=shop-pc' 'TAILNET_HOST=shop-pc.example.org' \
  'TAILNET_HOST=Shop-PC.tail0000.ts.net' 'PUBLIC_HOST=shop.example.org:8443' 'PUBLIC_HOST=203.0.113.7' 'PUBLIC_HOST=shop.example.org/' \
  'PUBLIC_HOST=-shop.example.org' 'PUBLIC_HTTPS_PORT=0' 'PUBLIC_HTTPS_PORT=65536' 'PUBLIC_HTTP_PORT=http' \
  'PUBLIC_DOOR_PORT=0' 'PUBLIC_DOOR_PORT=8447-8448' 'TAILNET_DOOR_PORT=0' 'TAILNET_DOOR_PORT=127.0.0.1:8446'; do
  e=$(onprem_values "$bad")
  out=$(run "$d" --release "$e"); check "  $bad is refused" $? 1 "$out" "${bad%%=*}"
  [[ -z "$(called)" ]]; check "    and nothing starts" $? 0 "" ""
  out=$(run "$d" --compose "$e" ps); check "    nor any compose command" $? 1 "$out" "${bad%%=*}"
done
# A shop installed before they existed gives none of them: off, as before.
e=$(onprem_values); run "$d" --release "$e" >/dev/null
out=$(run "$d" --compose "$e" ps); check "  a shop's values naming none of them still run compose" $? 0 "$out" ""

d=$(repo); e=$(onprem_values)
out=$(run "$d" --build "$e"); check "a shop's installation may build from its release tag" $? 0 "$out" "v2026.10.12.1"
check "  over its own layers" 0 0 "$(called)" "-f compose.backup-local.yaml -f compose.onprem.yaml up -d --build --wait --remove-orphans"

d=$(repo); e=$(onprem_values); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD)" > "$r"
out=$(run "$d" --staging "$e" "$r"); check "a shop's values never deploy staging" $? 1 "$out" "TWES_INSTALL"

d=$(repo); e=$(envfile 'TWES_INSTALL=onpremise'); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --release "$e"); check "an installation of a kind it does not know is refused" $? 1 "$out" "TWES_INSTALL"

# --again: the release this checkout last deployed, started again from the images it recorded, nothing pulled, so a shop's
# computer starts in the morning without the internet, and an update rolls back to the release it left.
d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
out=$(run "$d" --again "$e"); check "the release deployed here starts again" $? 0 "$out" "running"
check "  from the images it recorded, building nothing" 0 0 "$(called)" "TWES_API_IMAGE=ghcr.invalid/o/twes-in-api@sha256:$DIGEST"
check "  over the installation's layers" 0 0 "$(called)" "-f compose.onprem.yaml -f compose.release.yaml up -d --no-build --wait --remove-orphans"
[[ ! -f "$TMPDIR/docker.pulled" ]]; check "  and pulls nothing" $? 0 "" ""
check "  and is written down" 0 0 "$(tail -1 "$(dirname "$e")/releases/history" 2>&1)" "started $head again"

# --prepare: the release here and written down, nothing started, so a lost shop's volumes are filled before anything runs on
# an empty database (twes recover).
d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"; r=$(dirname "$e")/releases
out=$(IMAGES="$pdf" ABSENT="$pdf" run "$d" --prepare "$e"); check "a release prepared here, nothing started" $? 0 "$out" "$head ready here, nothing started"
[[ -z "$(called)" && ! -e "$r/history" && ! -e "$r/starting" ]]; check "  no container touched, no line of history, no release said to be starting" $? 0 "$(called)$(ls "$r")" ""
check "  every image fetched, the ones the release does not build as well" 0 0 "$(tr '\n' ' ' < "$TMPDIR/docker.pulled")" "twes-in-database@sha256:$DIGEST $pdf"
out=$(run "$d" --compose "$e" run --rm restore); check "  compose reaches it from then on" $? 0 "$(called)" "-f compose.release.yaml run --rm restore"
out=$(run "$d" --release "$e"); check "  and it starts as any release does" $? 0 "$(tail -1 "$r/history")" "deployed $head release"
d=$(repo); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(PULL_CUT=1 run "$d" --prepare "$e"); check "  one whose image cannot be fetched: 75, nothing written down" $? 75 "$out$(ls "$(dirname "$e")/releases" 2>/dev/null)" "nothing was started"
git -C "$d" tag -d v2026.10.12.1 >/dev/null; out=$(run "$d" --prepare "$e"); check "  only ever a release tag" $? 1 "$out" "release tag"

# The record is what a start reads: written again at each one, a full disk or a cut would empty it, and every later start
# would refuse. One an earlier version emptied so says what writes it again.
d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"; run "$d" --release "$e" >/dev/null
k=$(dirname "$e")/releases/$head.env; touch -d @1700000000 "$k"; was=$(stat -c '%i %Y' "$k")
run "$d" --again "$e" >/dev/null; check "a start again writes nothing in the record it read" 0 0 "[$(stat -c '%i %Y' "$k")]" "[$was]"
out=$(STARTING=$(dirname "$e")/releases/starting run "$d" --again "$e"); check "  nor that a release is being started" 0 0 "$(cat "$TMPDIR/starting.seen")" "none"
run "$d" --release "$e" >/dev/null; [[ "$(stat -c %i "$k")" != "${was% *}" && ! -e "$k.new" ]]; check "  a deployment writes it whole, beside it, then moves it there" $? 0 "$(ls "$(dirname "$k")")" ""
: > "$k"
out=$(run "$d" --again "$e"); check "a record found empty names what writes it again" $? 1 "$out" "is empty (a disk once full, or a power cut): deploy the release again with --release"
out=$(run "$d" --release "$e"); check "  which does" $? 0 "$(cat "$k")" "TWES_REVISION=$head"

d=$(repo); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --again "$e"); check "a release never deployed here is refused" $? 1 "$out" "never deployed here"
[[ -z "$(called)" ]]; check "  and nothing starts" $? 0 "" ""

d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
sed -i 's|^TWES_WEB_IMAGE=.*|TWES_WEB_IMAGE=$(touch '"$TMPDIR"'/ran)|' "$(dirname "$e")/releases/$head.env"
out=$(run "$d" --again "$e"); check "a record is read as data, never run" $? 1 "$out" "web image by its digest"
[[ ! -e "$TMPDIR/ran" ]]; check "  and what it held did not run" $? 0 "" ""

d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
out=$(COMPOSE_EXIT=1 run "$d" --again "$e"); check "a start again that fails fails" $? 1 "$out" "did not start"
check "  and is written down as failed" 0 0 "$(tail -1 "$(dirname "$e")/releases/history" 2>&1)" "failed $head again"
# A log line stops no start: the shop runs, and a rollback counted as failed would send it to a restore it does not need.
out=$(DISK_FULL=1 run "$d" --again "$e"); check "a start again whose line of history cannot be written: started, saying so" $? 0 "$out" "$head runs, but $(dirname "$e")/releases/history could not be written (is the disk full?)"
[[ -e "$TMPDIR/docker.args" ]]; check "  its containers brought up" $? 0 "$out" ""
out=$(DISK_FULL=1 COMPOSE_EXIT=1 run "$d" --again "$e"); check "  one that fails still says that it did not start" $? 1 "$out" "$head did not start"

d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
out=$(IMAGE_MISSING=1 run "$d" --again "$e"); check "an image no longer on this machine is named, never fetched" $? 1 "$out" "not on this machine"
[[ -z "$(called)" && ! -f "$TMPDIR/docker.pulled" ]]; check "  and nothing starts" $? 0 "" ""

# --compose: any compose command on the release running here, over its files and images (scripts/onprem/twes runs the
# backup before an update and reads the services through it), never a deployment of its own.
d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
lines=$(wc -l < "$(dirname "$e")/releases/history")
out=$(run "$d" --compose "$e" exec -T backup twes-backup before-update); check "a command reaches the release running here" $? 0 "$out" ""
check "  over its files and images" 0 0 "$(called)" "TWES_API_IMAGE=ghcr.invalid/o/twes-in-api@sha256:$DIGEST"
check "  with the arguments as given, after the release overlay" 0 0 "$(called)" "-f compose.onprem.yaml -f compose.release.yaml exec -T backup twes-backup before-update"
[[ "$out" != *"deploy:"* ]]; check "  saying nothing of its own, so what the command prints can be read" $? 0 "$out" ""
[[ "$(wc -l < "$(dirname "$e")/releases/history")" == "$lines" && ! -f "$TMPDIR/docker.pulled" ]]; check "  writing nothing down and pulling nothing" $? 0 "" ""
out=$(COMPOSE_EXIT=3 run "$d" --compose "$e" exec -T backup false); check "  and failing as the command fails" $? 3 "$out" ""
# A blank secret stops what makes containers, never a stop or a status: the shop can still bring its stack down.
out=$(SECRETS="BLANK_SECRET" run "$d" --compose "$e" stop); check "  a stop runs with a secret left blank" $? 0 "$out" ""
out=$(SECRETS="BLANK_SECRET" run "$d" --compose "$e" up -d --no-build --wait); check "  an up is refused with it" $? 1 "$out" "give no value to BLANK_SECRET"
out=$(SECRETS="BLANK_SECRET" run "$d" --compose "$e" --profile restore run --rm restore true); check "  and so is a run" $? 1 "$out" "give no value to BLANK_SECRET"

d=$(repo); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(run "$d" --compose "$e" ps); check "a command on a release never deployed here is refused" $? 1 "$out" "never deployed here"
out=$(run "$d" --compose "$e"); check "  and a command must be given" $? 2 "$out" "Usage"

# --reset: a server emptied in place, counted first, its name typed, a labelled backup before, the record kept outside
# the volumes; never one holding issued documents, never a shop's.
LABEL=20261020-101500F_20261021-120000I
resetting() { rm -f "$TMPDIR/compose.calls" "$TMPDIR/emptied" "$TMPDIR/seeded"; BACKUP_LABEL=${BACKUP_LABEL-$LABEL} run "$@"; }
steps() { [[ -f "$TMPDIR/compose.calls" ]] && sed -n 's/.*\(app:fiscal:inventory\|before-update\|app:platform:reset\|app:seed\|app:legal:seed-drafts\).*/\1/p' "$TMPDIR/compose.calls" | tr '\n' ' '; }
d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"; run "$d" --release "$e" > /dev/null
out=$(printf 'twes-in\nop@example.test\nnew password\nnew password\n' | resetting "$d" --reset "$e"); check "--reset: a server emptied in place" $? 0 "$out" 'deploy: emptied in place {"tables":40}; the operator'
check "  counted, backed up, emptied, the operator and the legal pages' drafts made again, in that order" 0 0 "$(steps)" "app:fiscal:inventory before-update app:platform:reset app:seed app:legal:seed-drafts "
check "  by app:platform:reset in the migrate service, the name typed back to it" 0 0 "$(tr '\n' '|' < "$TMPDIR/emptied")" "run -T --rm --no-deps migrate bin/console app:platform:reset --force --installation=twes-in --by=$(id -un) --json|twes-in|"
check "  the operator with the password typed" 0 0 "$(tr '\n' '|' < "$TMPDIR/seeded")" "--operator-email=op@example.test --operator-password-stdin --without-company|new password|"
check "  the record outside the volumes, begun and done, naming the backup" 0 0 "$(cut -d' ' -f2 "$(dirname "$e")/releases/resets.log" | tr '\n' ' ')$(grep -c "\"backupLabel\":\"$LABEL\"" "$(dirname "$e")/releases/resets.log")" "began done 2"
out=$(printf 'twes-in\nop@example.test\npw\npw\n' | SUMMARY='fiscal-records=5 fiscal-companies=1 companies=2' resetting "$d" --reset "$e"); check "  issued documents refused" $? 1 "$out" "holds 5 fiscal records in 1 of 2 companies"
check "  before any backup or emptying" 0 0 "$(steps)" "app:fiscal:inventory "
out=$(printf 'twes\n' | resetting "$d" --reset "$e"); check "  another name typed refused" $? 1 "$out" "the name typed is not twes-in: nothing reset"
out=$(printf 'twes-in\nop@example.test\none\ntwo\n' | resetting "$d" --reset "$e"); check "  two passwords differing refused" $? 1 "$out" "the two passwords differ"
check "  nothing done" 0 0 "$(steps)" "app:fiscal:inventory "
out=$(printf 'twes-in\nop@example.test\npw\npw\n' | BACKUP_LABEL='' resetting "$d" --reset "$e"); check "  no backup before it, nothing reset" $? 1 "$out" "the backup before the reset was not made"
check "  nothing emptied" 0 0 "[$(cat "$TMPDIR/emptied" 2>/dev/null)]" "[]"
out=$(printf 'twes-in\nop@example.test\npw\npw\n' | EMPTY_EXIT=1 resetting "$d" --reset "$e"); check "  an emptying that fails refused, naming the backup" $? 1 "$out" "the backup $LABEL takes it back"
check "  the command's own answer shown" 0 0 "$out" "[ERROR] Nothing emptied."
check "  its record begun and never done" 0 0 "$(tail -n 1 "$(dirname "$e")/releases/resets.log" | cut -d' ' -f2)" "began"
out=$(printf 'twes-in\nop@example.test\npw\npw\n' | DRAFTS_EXIT=1 resetting "$d" --reset "$e"); check "  the legal pages' drafts not written: said, the reset done" $? 0 "$out" "the legal pages have no text until the api starts again"
check "  and marked so" 0 0 "$(tail -n 1 "$(dirname "$e")/releases/resets.log" | cut -d' ' -f2)" "done"
d=$(repo); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"; run "$d" --release "$e" > /dev/null
out=$(printf 'twes-in\n' | resetting "$d" --reset "$e"); check "  a shop's values refused: twes reset is the shop's" $? 1 "$out" "scripts/onprem/twes reset resets it"
check "  nothing counted" 0 0 "[$(steps)]" "[]"

# DEPLOY_EXTRA_FILES: make staging-check's own layers, taken under its compose project with --staging alone.
d=$(repo); e=$(staging_values); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD)" > "$r"
out=$(COMPOSE_PROJECT_NAME=twes-staging-check DEPLOY_EXTRA_FILES=/x/a.yaml:/x/b.yaml run "$d" --staging "$e" "$r"); check "the staging check adds its own layers" $? 0 "$out" "running"
check "  after the release overlay, in order" 0 0 "$(called)" "-f compose.release.yaml -f /x/a.yaml -f /x/b.yaml up -d --no-build --wait --remove-orphans"

d=$(repo); e=$(staging_values); r="$TMPDIR/release.env"; release_lines "$(git -C "$d" rev-parse HEAD)" > "$r"
out=$(COMPOSE_PROJECT_NAME=twes DEPLOY_EXTRA_FILES=/x/a.yaml run "$d" --staging "$e" "$r"); check "extra layers under any other project are refused" $? 1 "$out" "DEPLOY_EXTRA_FILES"
[[ -z "$(called)" ]]; check "  and nothing starts" $? 0 "" ""

d=$(repo); e=$(envfile); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
out=$(COMPOSE_PROJECT_NAME=twes-staging-check DEPLOY_EXTRA_FILES=/x/a.yaml run "$d" --release "$e"); check "extra layers never reach a production deployment" $? 1 "$out" "DEPLOY_EXTRA_FILES"

d=$(repo); e=$(envfile)
out=$(COMPOSE_PROJECT_NAME=twes-staging-check DEPLOY_EXTRA_FILES=/x/a.yaml run "$d" --build "$e"); check "  nor a built one" $? 1 "$out" "DEPLOY_EXTRA_FILES"

# An update hands the new deploy.sh the shop's OLD values file: what this release adds is filled in from
# infra/onprem/values.defaults before compose reads it, the file backed up first, a secret generated where marked.
defaults_repo() { # the defaults' lines
  local d; d=$(repo); mkdir -p "$d/infra/onprem"; printf '%s\n' "$1" > "$d/infra/onprem/values.defaults"
  git -C "$d" add -A; git -C "$d" commit -qm defaults; git -C "$d" tag -f v2026.10.12.1 >/dev/null
  annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"; echo "$d"
}
d=$(defaults_repo $'# What a shop says when nobody set it.\nSHOP_GREETING=Bonjour\nNEW_KEY=generate:32'); e=$(onprem_values)
out=$(SECRETS=NEW_KEY run "$d" --release "$e"); check "a value the old file lacks is filled from the release's defaults" $? 0 "$out" "running"
check "  the default as written" 0 0 "$(cat "$e")" "SHOP_GREETING=Bonjour"
check "  a secret marked generate, made here" 0 0 "$(grep -cE '^NEW_KEY=[A-Za-z0-9]{32}$' "$e")" "1"
check "  said in the output" 0 0 "$out" "NEW_KEY"
check "  the file backed up first, readable by its owner alone" 0 0 "$(stat -c %a "$e".before-* 2>&1)" "600"
check "  the backup the file as it was" 0 0 "$(grep -c NEW_KEY "$e".before-* 2>&1)" "0"
check "  the file still its owner's alone" 0 0 "$(stat -c %a "$e")" "600"
before=$(sha256sum < "$e")
out=$(SECRETS=NEW_KEY run "$d" --release "$e"); check "  run again: nothing to fill" $? 0 "$out" "running"
check "  the file unchanged, the secret not made twice" 0 0 "$(sha256sum < "$e")" "$before"
# Stopped half way (a full disk, a default it cannot make), the one file holding every key is as it was: a secret cut
# short in it would be taken for the shop's own by every later update.
d=$(defaults_repo $'SHOP_GREETING=Bonjour\nNEW_KEY=generate:32'); e=$(onprem_values); before=$(sha256sum < "$e")
printf '#!/usr/bin/env bash\necho "chmod: No space left on device" >&2\n[[ "$*" != *.new.* ]] || exit 1\nexec %q "$@"\n' "$(command -v chmod)" > "$TMPDIR/bin/chmod"; chmod +x "$TMPDIR/bin/chmod"
out=$(SECRETS=NEW_KEY run "$d" --release "$e"); check "filling the values stopped half way: refused" $? 1 "$out" "No space left"
rm -f "$TMPDIR/bin/chmod"
check "  the file as it was, nothing left beside it but its copy" 0 0 "$(sha256sum < "$e")[$(compgen -G "$e.new.*")]" "$before[]"
d=$(defaults_repo 'SHOP_GREETING=Bonjour'); e=$(onprem_values $'SHOP_GREETING=Salut\n')
out=$(run "$d" --release "$e"); check "a value the shop set is never replaced" $? 0 "$out" "running"
check "  it stays its own" 0 0 "$(grep -c '^SHOP_GREETING=' "$e"):$(grep '^SHOP_GREETING=' "$e")" "1:SHOP_GREETING=Salut"
for given in 'export SHOP_GREETING=Salut' '  SHOP_GREETING=Salut' 'SHOP_GREETING='; do
  d=$(defaults_repo 'SHOP_GREETING=Bonjour'); e=$(onprem_values "$given"$'\n')
  out=$(run "$d" --release "$e"); check "a value the shop gave as '$given' is never filled again" $? 0 "$out" "running"
  check "  its line the only one" 0 0 "$(grep -c 'SHOP_GREETING=' "$e")" "1"
done
d=$(defaults_repo 'SIGNING_MASTER_KEY=generate:64'); e=$(onprem_values)
out=$(run "$d" --release "$e"); check "a master key is never generated on an update: refused" $? 1 "$out" "SIGNING_MASTER_KEY"
d=$(defaults_repo 'SHOP_GREETING=Bonjour'); e=$(onprem_values); annotate "$d" "$(release_lines "$(git -C "$d" rev-parse HEAD)")"
run "$d" --compose "$e" ps >/dev/null
check "a command that makes no container writes nothing to the values" 0 0 "$(grep -c SHOP_GREETING "$e")" "0"

# Reading the checkout's state writes nothing: a git status refreshing the index takes git's lock, and one killed there
# (twes compose runs this before every command, a cut import's checks among them) leaves the lock, which refuses the
# next checkout. Every tracked file's time moved, so a refreshing status would write the index.
d=$(repo); e=$(onprem_values); head=$(git -C "$d" rev-parse HEAD); annotate "$d" "$(release_lines "$head")"
run "$d" --release "$e" >/dev/null
git -C "$d" ls-files -z | (cd "$d" && xargs -0 -r touch -d @1893456000); index=$(stat -c %i "$d/.git/index")
run "$d" --compose "$e" ps >/dev/null
check "reading the checkout's state leaves its index unwritten" 0 0 "[$(stat -c %i "$d/.git/index")]" "[$index]"

echo "deploy: $pass passed, $fail failed"
((fail == 0))
