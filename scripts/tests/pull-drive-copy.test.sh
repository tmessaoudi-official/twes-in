#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The developer's own copy of a shop's Drive (scripts/backup/pull-drive-copy.sh): what it hands the backup image, and what
# it refuses. The pull itself is twes-backup's, held by backup-steps.test.sh. A stand-in docker writes what it was given.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR
trap 'rm -rf "$TMPDIR"' EXIT
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../backup" && pwd)/pull-drive-copy.sh
pass=0 fail=0
check() { # name, exit code, wanted code, output, needle
  if [[ "$2" == "$3" && "$4" == *"$5"* ]]; then pass=$((pass + 1)); echo "  ok   $1"
  else fail=$((fail + 1)); printf '  FAIL %s (exit %s, wanted %s with %q)\n       %s\n' "$1" "$2" "$3" "$5" "$4"; fi
}
mkdir -p "$TMPDIR/bin" "$TMPDIR/copy"
cat > "$TMPDIR/bin/docker" <<'EOF'
#!/usr/bin/env bash
echo "docker $*" >> "$TMPDIR/calls"
while (($#)); do [[ "$1" != --env-file ]] || { stat -c 'env file mode %a' "$2"; cat "$2"; } >> "$TMPDIR/calls"; shift; done
cat >> "$TMPDIR/input"
exit "${DOCKER_STATUS:-0}"
EOF
chmod +x "$TMPDIR/bin/docker"
V=$TMPDIR/shop.env K=$TMPDIR/copy
values() {
  printf '%s\n' "BACKUP_OFFSITE_KIND=drive" "BACKUP_DRIVE_CLIENT_ID=12-ab.apps.googleusercontent.com" "BACKUP_DRIVE_CLIENT_SECRET=GOC-x=y" \
    "BACKUP_DRIVE_TOKEN=1//0a-B_c" "BACKUP_DRIVE_FOLDER=twes in" "BACKUP_FILES_PASSPHRASE=pass" "APP_SECRET=never-handed-over" \
    "TWES_DATABASE_IMAGE=ghcr.io/x/db@sha256:1" "$@" > "$V"; chmod 600 "$V"; }
pull() { rm -f "$TMPDIR/calls" "$TMPDIR/input"; env PATH="$TMPDIR/bin:$PATH" "${ENVS[@]}" bash "$SCRIPT" "$@" 2>&1 <<<"a line of whoever calls it"; }
ENVS=(A=)
calls() { [[ ! -f "$TMPDIR/calls" ]] || cat "$TMPDIR/calls"; }
echo "pull-drive-copy"

values; out=$(pull --first "$V" "$K"); check "a shop's Drive pulled into a new folder" $? 0 "$(calls)" "--entrypoint twes-backup ghcr.io/x/db@sha256:1 pull-drive"
check "  the folder alone mounted, written as its owner" 0 0 "$(calls)" "--user $(id -u):$(id -g) -v $K:/copy "
for line in "OFFSITE_REPOSITORY=rclone:drive:twes in/offsite" "YEARLY_REPOSITORY=rclone:drive:twes in/yearly" "RCLONE_CONFIG_DRIVE_TYPE=drive" \
  "RCLONE_CONFIG_DRIVE_SCOPE=drive.file" "RCLONE_CONFIG_DRIVE_CLIENT_ID=12-ab.apps.googleusercontent.com" "RCLONE_CONFIG_DRIVE_CLIENT_SECRET=GOC-x=y" \
  "OFFSITE_DRIVE_TOKEN=1//0a-B_c" "RESTIC_PASSWORD=pass" "env file mode 600"; do
  [[ $'\n'"$(calls)"$'\n' == *$'\n'"$line"$'\n'* ]]; check "  handed: ${line%%=*}" $? 0 "$(calls)" ""
done
[[ "$(calls)" != *never-handed-over* ]]; check "  no other value of the shop" $? 0 "" ""
[[ "$(calls | grep '^docker')" != *GOC-x* && "$(calls | grep '^docker')" != *0a-B_c* ]]; check "  none on the command line" $? 0 "" ""
[[ ! -s "$TMPDIR/input" ]]; check "  its caller's input left alone" $? 0 "" ""
[[ -z "$(find "$TMPDIR" -mindepth 1 -maxdepth 1 -name 'tmp.*')" ]]; check "  the file of values gone after it" $? 0 "$(ls "$TMPDIR")" ""

# A disk not mounted leaves its empty folder behind, which a pull would fill anew on the computer's own disk, the copy it
# is meant to go on with nowhere near.
rm "$K/twes-pull.id"; out=$(pull "$V" "$K"); check "a folder holding no earlier copy: refused, saying how to begin one" $? 1 "$out" "--first"
[[ -z "$(calls)" ]]; check "  nothing run" $? 0 "$(calls)" ""
ENVS=(DOCKER_STATUS=137); out=$(pull --first "$V" "$K"); check "a first pull cut short: failed" $? 137 "$out" ""
ENVS=(A=); mkdir "$K/offsite"; out=$(pull "$V" "$K"); check "  and gone on with the next night" $? 0 "$(calls)" "pull-drive"
out=$(pull --first "$V" "$K"); check "  begun again over it: refused" $? 1 "$out" "already holds"
rm -r "$K/offsite" "$K/twes-pull.id"; echo x > "$K/holiday.jpg"; out=$(pull --first "$V" "$K"); check "a folder holding something else: refused" $? 1 "$out" "is not empty"
rm "$K/holiday.jpg"; touch "$K/twes-pull.id"
out=$(pull "$V" "$TMPDIR/nowhere"); check "no such folder: refused" $? 1 "$out" "is not a folder"
ENVS=(DOCKER_STATUS=1); out=$(pull "$V" "$K"); check "a pull that failed fails" $? 1 "$out" ""; ENVS=(A=)
exec 8> "$K/.twes-pull.lock"; flock 8; out=$(pull "$V" "$K"); check "another pull into it running: refused" $? 1 "$out" "another pull"; exec 8>&-

chmod 644 "$V"; out=$(pull "$V" "$K"); check "values others may read: refused" $? 1 "$out" "chmod 600"
values "BACKUP_OFFSITE_KIND=s3"; out=$(pull "$V" "$K"); check "a shop copied to a bucket: refused" $? 1 "$out" "BACKUP_OFFSITE_KIND"
values "BACKUP_DRIVE_TOKEN="; out=$(pull "$V" "$K"); check "a value missing: named" $? 1 "$out" "BACKUP_DRIVE_TOKEN"
[[ "$out" != *0a-B_c* ]]; check "  none said" $? 0 "$out" ""
values "TWES_DATABASE_IMAGE="; out=$(pull "$V" "$K"); check "no image named: asked for" $? 1 "$out" "TWES_DATABASE_IMAGE"
out=$(pull "$V" "$K" other/db:1); check "  given on the line: taken" $? 0 "$(calls)" "other/db:1 pull-drive"
out=$(pull "$V"); check "no folder given: its use said" $? 2 "$out" "Usage"

echo "$pass passed, $fail failed"
((fail == 0))
