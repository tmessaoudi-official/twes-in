#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Where a check's shop keeps its files on a machine whose disk is fuller than a shop's may be: a small disk in memory, held
# by a container through every stop, and nothing at all where there is room.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
pass=0; fail=0
check() { if [[ "$2" == 0 ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1"; echo "${3:-}" | sed -n '1,8s/^/       /p'; fi; }

bin=$TMPDIR/bin; mkdir "$bin"
cat > "$bin/docker" <<'DOCKER'
#!/usr/bin/env bash
echo "$*" >> "$TMPDIR/calls"
[[ "$1" != info ]] || { [[ -z "${NO_DOCKER:-}" ]] || exit 1; echo "${DOCKER_ROOT:-$TMPDIR}"; }
[[ "$1 $2" != "volume create" || -z "${NO_VOLUME:-}" ]] || exit 1
DOCKER
printf '#!/usr/bin/env bash\n[[ -z "${NO_DF:-}" ]] || exit 1\nprintf "Filesystem 1024-blocks Used Available Capacity Mounted on\\n/dev/vda 1000 0 %%s 0%%%% /\\n" "$FREE"\n' > "$bin/df"
chmod +x "$bin"/*
run() { : > "$TMPDIR/calls"; PATH="$bin:$PATH" bash -c 'set -euo pipefail; source "$1/scripts/lib/files-volume.sh"; shift; "$@"' _ "$root" "$@" 2>&1; }
made() { grep -cE '^(volume create|run )' "$TMPDIR/calls"; }

out=$(FREE=170 run files_volume twes-x registry:1); code=$?
check "less free than a shop may run on: a disk in memory" "$([[ $code -eq 0 ]] && grep -qF 'type=tmpfs' "$TMPDIR/calls" && grep -qE ' twes-x_api-files$' "$TMPDIR/calls"; echo $?)" "$out $(cat "$TMPDIR/calls")"
check "  known to compose as the project's own" "$(grep -qF -e '--label com.docker.compose.project=twes-x --label com.docker.compose.volume=api-files' "$TMPDIR/calls"; echo $?)" "$(cat "$TMPDIR/calls")"
check "  held by a container of its own" "$(grep -qE '^run -d --name twes-x-files .*-v twes-x_api-files:/files .*registry:1 infinity$' "$TMPDIR/calls"; echo $?)" "$(cat "$TMPDIR/calls")"
check "  and said" "$([[ "$out" == *"17 % of this machine's disk is free"* ]]; echo $?)" "$out"
out=$(FREE=600 run files_volume twes-x registry:1); code=$?
check "room enough: the files on the disk, as in a shop" "$([[ $code -eq 0 && -z "$out" && "$(made)" == 0 ]]; echo $?)" "$out"
out=$(FREE=170 DOCKER_ROOT=/no/such/folder run files_volume twes-x registry:1); code=$?
check "Docker's folder on another machine: left as it is" "$([[ $code -eq 0 && "$(made)" == 0 ]]; echo $?)" "$out"
for lost in NO_DOCKER NO_DF NO_VOLUME; do
  out=$(export "$lost=1"; FREE=170 run files_volume twes-x registry:1); code=$?
  check "not known or not made ($lost): the check stops" "$([[ $code -ne 0 ]]; echo $?)" "$out"
done
FREE=0 run files_volume_gone twes-x > /dev/null; check "let go before the project's volumes are removed" "$(grep -qx 'rm -f twes-x-files' "$TMPDIR/calls"; echo $?)" "$(cat "$TMPDIR/calls")"

# Every check that installs the application and reads its deep health: held while it runs, let go wherever it removes the
# volumes. move-check alone cannot: twes reset, which it tries, removes every volume itself, and one held would refuse it;
# it runs where the disk has room, as CI's does.
mapfile -t checks < <(grep -rl 'health/deep' "$root"/scripts/*/*-check.sh "$root"/scripts/*/*-rehearsal.sh | grep -v '/move-check.sh$')
check "every check reading the deep health is found" "$((${#checks[@]} >= 3 ? 0 : 1))" "${checks[*]}"
for file in "${checks[@]}"; do
  check "$(basename "$file" .sh) takes its files' volume from here and lets it go" "$(grep -q '^files_volume ' "$file" && grep -q 'files_volume_gone ' "$file"; echo $?)"
done
echo; echo "files volume: $pass passed, $fail failed"; exit $((fail > 0))
