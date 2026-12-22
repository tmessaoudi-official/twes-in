#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly image scan (scripts/security/image-scan.sh), its Trivy a stand-in docker that writes down how it was run
# and answers with DOCKER_STATUS: the cache a person names is handed to docker as a folder, never as a volume's name,
# and a scan that could not run is told as such, never as a finding to fix.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/scripts/security/image-scan.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

mkdir -p "$TMPDIR/bin" "$TMPDIR/work"
printf '#!/usr/bin/env bash\nprintf "%%s\\n" "$@" >> "%s/docker.args"\nexit "${DOCKER_STATUS:-0}"\n' "$TMPDIR" > "$TMPDIR/bin/docker"
chmod +x "$TMPDIR/bin/docker"
run() { rm -f "$TMPDIR/docker.args"; (cd "$TMPDIR/work" && env PATH="$TMPDIR/bin:$PATH" "$@" bash "$SCRIPT" ghcr.io/owner 2>&1); }
mounts() { grep -A1 -x -- '-v' "$TMPDIR/docker.args" | grep -v -x -- '-v' | grep -v -x -- '--' | grep ':/cache$' | sort -u; }
echo "image scan"

out=$(run TRIVY_CACHE=var/cache/trivy); status=$?
check "a clean scan says so" "$status" 0 "$out" "image-scan: OK"
check "  a cache named from where it runs reaches docker as that folder" 0 0 "$(mounts)" "$TMPDIR/work/var/cache/trivy:/cache"
# Trivy's image runs as root: what it left in the cache was root's, and the run's own cleanup could not remove it.
grep -A1 -x -- '--user' "$TMPDIR/docker.args" | grep -qxF -- "$(id -u):$(id -g)"; check "  Trivy writes it as whoever runs the scan" $? 0 "$out" ""
grep -A1 -x -- '--cache-dir' "$TMPDIR/docker.args" | grep -qxF -- /cache; check "  and is told where it is" $? 0 "$out" ""
[[ -d "$TMPDIR/work/var/cache/trivy" ]]; check "  the folder is made before docker would make it as root" $? 0 "$out" ""
scans=$(grep -c -x 'image' "$TMPDIR/docker.args")
((scans >= 4)); check "  our three images and every one a shop starts by digest are scanned" $? 0 "$scans scans" ""
# The monitor's own images, on a machine of their own, are read too: each named by tag and index digest, as a shop's are.
monitor="$(dirname "$SCRIPT")/../../infra/monitor/compose.yaml"
for name in twinproduction/gatus glitchtip/glitchtip; do
  pinned=$(grep -oE "^[[:space:]]*image: $name:[^[:space:]@]+@sha256:[0-9a-f]{64}$" "$monitor" | sed 's/^[[:space:]]*image: //')
  [[ -n "$pinned" ]]; check "  the monitor's $name is named by tag and digest" $? 0 "$pinned" ""
  [[ -n "$pinned" ]] && grep -qxF -- "$pinned" "$TMPDIR/docker.args"; check "  and is scanned" $? 0 "$pinned" ""
done
out=$(run TRIVY_CACHE="$TMPDIR/cache"); check "an absolute cache is handed over as it is" 0 0 "$(mounts)" "$TMPDIR/cache:/cache"

out=$(run DOCKER_STATUS=3); check "a finding fails the scan" $? 1 "$out" "a fixable CRITICAL or HIGH"
check "  and says how to settle it" 0 0 "$out" "Move the image to a fixed release"

out=$(run DOCKER_STATUS=125); check "a scan that could not run fails too" $? 1 "$out" "Trivy could not scan it (exit 125)"
[[ "$out" != *"Move the image to a fixed release"* ]]; check "  and is never told as a finding to fix" $? 0 "$out" ""
check "  but as a scan to run again once its error above is settled" 0 0 "$out" "could not run"

# Behind a proxy that re-terminates TLS (a cloud session), Trivy fetches its database and reads the registries through
# it: it is handed the proxy's CA when CCS_EXTRA_CA_FILE names a file, as the Makefile's runs are, and nothing otherwise.
printf 'a CA\n' > "$TMPDIR/ca.crt"
out=$(run CCS_EXTRA_CA_FILE="$TMPDIR/ca.crt")
grep -qxF -- "$TMPDIR/ca.crt:/etc/ccs-ca.crt:ro" "$TMPDIR/docker.args"; check "a proxy's CA, when one is named, is mounted read-only" $? 0 "$out" ""
grep -qxF -- 'SSL_CERT_FILE=/etc/ccs-ca.crt' "$TMPDIR/docker.args"; check "  and Trivy reads it through SSL_CERT_FILE" $? 0 "$out" ""
out=$(run CCS_EXTRA_CA_FILE=)
! grep -q 'ccs-ca' "$TMPDIR/docker.args"; check "no CA named (a computer, CI): the scan runs as before" $? 0 "$out" ""
out=$(run CCS_EXTRA_CA_FILE="$TMPDIR/absent.crt")
! grep -q 'ccs-ca' "$TMPDIR/docker.args"; check "a CA named but absent is not mounted (docker would make it a folder)" $? 0 "$out" ""

echo "image scan: $pass passed, $fail failed"
((fail == 0))
