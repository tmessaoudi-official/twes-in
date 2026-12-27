#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What the checks of a shop's installation do about who holds ports 80 and 443 on the machine they run on: the holder is
# named, and a program of the machine's own on another loopback address (GitHub's runners have one on 127.0.0.2:443) is
# published around in the check's own copy, never in the shop's file.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
pass=0; fail=0
check() { if [[ "$2" == 0 ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1"; echo "${3:-}" | sed -n '1,8s/^/       /p'; fi; }

bin=$TMPDIR/bin; mkdir "$bin"
# ss as iproute2 answers it, its header left out with -H, its processes only for root.
cat > "$bin/ss" <<'SS'
#!/usr/bin/env bash
[[ "$*" == *-H* ]] || echo 'State  Recv-Q Send-Q Local Address:Port Peer Address:Port Process'
while read -r address who; do
  [[ -n "$address" ]] || continue
  line="LISTEN 0      4096       $address       0.0.0.0:*"
  [[ -z "${AS_ROOT:-}" ]] || line+="    users:((\"$who\",pid=1961,fd=4))"
  echo "$line"
done <<< "$LISTENING"
SS
cat > "$bin/sudo" <<'SUDO'
#!/usr/bin/env bash
[[ "$1" == -n ]] || { echo "asked for a password" >&2; exit 1; }
[[ -z "${NO_SUDO:-}" ]] || exit 1
shift; AS_ROOT=1 "$@"
SUDO
printf '#!/usr/bin/env bash\n[[ -z "${NO_ROUTE:-}" ]] || exit 2\necho "1.1.1.1 via 10.1.0.1 dev eth0 src 10.1.0.7 uid 1001"\n' > "$bin/ip"
printf '#!/usr/bin/env bash\necho "shop-edge-1 0.0.0.0:443->443/tcp"\n' > "$bin/docker"
chmod +x "$bin"/*
run() { LISTENING=$1 PATH="$bin:$PATH" bash -c 'set -euo pipefail; source "$1/scripts/lib/edge-ports.sh"; shift; "$@"' _ "$root" "${@:2}" 2>&1; }

echo "edge-ports: who holds a shop's two ports is named"
out=$(run $'127.0.0.2:443 outbound-proxy\n0.0.0.0:22 sshd' edge_ports_held); code=$?
check "the program is named with its address" "$([[ $code -eq 0 && "$out" == *'127.0.0.2:443'*outbound-proxy* ]]; echo $?)" "$out"
check "another port is not" "$([[ "$out" != *sshd* ]]; echo $?)" "$out"
check "a container publishing one is" "$([[ "$out" == *shop-edge-1* ]]; echo $?)" "$out"
out=$(NO_SUDO=1 run '127.0.0.2:443 outbound-proxy' edge_ports_held); code=$?
check "with no right to read programs, the address is said and nothing fails" "$([[ $code -eq 0 && "$out" == *127.0.0.2:443* && "$out" != *password* ]]; echo $?)" "$code $out"

echo "edge-ports: only another loopback address is published around"
beside() { run "$1" edge_ports_beside; }
check "GitHub's own program on 127.0.0.2" "$([[ "$(beside '127.0.0.2:443 outbound-proxy')" == 127.0.0.2:443 ]]; echo $?)" "$(beside '127.0.0.2:443 x')"
for held in '' '127.0.0.53:53 resolver' '127.0.0.2:4430 x' '0.0.0.0:443 nginx' '*:443 nginx' '[::]:443 nginx' '127.0.0.1:443 nginx' '10.1.0.7:443 nginx' $'127.0.0.2:443 x\n0.0.0.0:80 nginx'; do
  got=$(beside "$held"); check "not for « ${held//$'\n'/ + } »" "$([[ -z "$got" ]]; echo $?)" "$got"
done

echo "edge-ports: the check's copy publishes on the two addresses it asks"
git init -q "$TMPDIR/tree"; cp "$root/compose.onprem.yaml" "$TMPDIR/tree/"; git -C "$TMPDIR/tree" add compose.onprem.yaml
index=$TMPDIR/index
fresh() { cp "$TMPDIR/tree/.git/index" "$index"; }
copy() { GIT_INDEX_FILE=$index git -C "$TMPDIR/tree" show :compose.onprem.yaml; }
fresh; out=$(run '127.0.0.2:443 outbound-proxy' edge_ports_in_index "$TMPDIR/tree" "$index"); code=$?
check "both ports, on localhost and the machine's network address" "$([[ $code -eq 0 ]] && for p in 80 443; do for a in 127.0.0.1 10.1.0.7; do copy | grep -qxF "      - \"$a:$p:$p\"" || exit 1; done; done; echo $?)" "$out"
check "never on every address any more" "$(copy | grep -qE '^ +- "(0\.0\.0\.0:)?(80:80|443:443)"$'; [[ $? -eq 1 ]]; echo $?)" "$(copy | grep -n '":*[0-9]*:')"
check "and nothing else changed" "$([[ "$(diff <(cat "$TMPDIR/tree/compose.onprem.yaml") <(copy) | grep -c '^[<>]')" == 6 ]]; echo $?)" "$(diff "$TMPDIR/tree/compose.onprem.yaml" <(copy))"
check "it is said, with what holds the port" "$([[ "$out" == *127.0.0.2:443* && "$out" == *10.1.0.7* ]]; echo $?)" "$out"
check "the shop's own file is left alone" "$(cmp -s "$root/compose.onprem.yaml" "$TMPDIR/tree/compose.onprem.yaml"; echo $?)"
fresh; out=$(run '0.0.0.0:22 sshd' edge_ports_in_index "$TMPDIR/tree" "$index"); code=$?
check "with the ports free, the copy is the shop's file and nothing is said" "$([[ $code -eq 0 && -z "$out" ]] && copy | cmp -s - "$root/compose.onprem.yaml"; echo $?)" "$code $out"
fresh; out=$(NO_ROUTE=1 run '127.0.0.2:443 x' edge_ports_in_index "$TMPDIR/tree" "$index"); code=$?
check "with no network address it stops and says so" "$([[ $code -ne 0 && "$out" == *"network address"* ]]; echo $?)" "$code $out"
sed -i 's/"0.0.0.0:443:443"/"0.0.0.0:8443:443"/' "$TMPDIR/tree/compose.onprem.yaml"; git -C "$TMPDIR/tree" add compose.onprem.yaml; fresh
out=$(run '127.0.0.2:443 x' edge_ports_in_index "$TMPDIR/tree" "$index"); code=$?
check "a file publishing otherwise stops it rather than leaving it half done" "$([[ $code -ne 0 && "$out" == *compose.onprem.yaml* ]]; echo $?)" "$code $out"

echo "edge-ports: the checks use it"
for script in onprem-check move-check; do
  grep -q 'edge_ports_in_index "$root" "$WORK/index"' "$root/scripts/onprem/$script.sh"; check "$script publishes around such a holder" $?
done
for script in onprem-check move-check update-rehearsal; do
  grep -q 'edge_ports_held; fail' "$root/scripts/onprem/$script.sh"; check "$script names the holder when a start fails" $?
done

echo "$pass passed, $fail failed"
((fail == 0))
