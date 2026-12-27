#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A shop's edge (infra/onprem/Caddyfile), run for real in the image compose.onprem.yaml names, asked from three networks:
# a private one, a public one the computer itself is on, and the internet, as a router forwarding one port too many would
# let it in. Only the last gets nothing, on HTTPS and on plain HTTP alike.
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)
image=$(sed -n 's/^ *image: \(caddy:[^ ]*\).*/\1/p' "$root/compose.onprem.yaml")
pass=0; fail=0
check() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (got '$2', wanted '$3')"; fi; }
for tool in docker curl; do command -v "$tool" >/dev/null || { echo "$tool is not installed"; exit 1; }; done
echo "a shop's edge answers the shop's network alone ($image)"
check "the edge's image is found in compose.onprem.yaml" "$([[ -n "$image" ]] && echo yes)" yes

id=twes-shopnet-$$
cleanup() {
  docker rm -f "$id-web" "$id-lan" "$id-public" >/dev/null 2>&1
  docker network rm "$id-private" "$id-own" "$id-internet" >/dev/null 2>&1
}
trap cleanup EXIT
# Addresses set aside for documentation and benchmarks, public to Caddy and nobody's.
docker network create --subnet 192.168.213.0/24 "$id-private" >/dev/null || exit 1
docker network create --subnet 198.51.100.0/24 "$id-own" >/dev/null || exit 1
docker network create --subnet 198.18.213.0/24 "$id-internet" >/dev/null || exit 1
docker run -d --name "$id-web" --network "$id-private" --network-alias web "$image" caddy respond --listen :80 --body shop >/dev/null
# One edge on a private network, one whose computer has a public address of its own.
edge() { # name, LAN_HOST, its network
  docker create --name "$id-$1" --network "$3" --ip "$2" -e "LAN_HOST=$2" -e TAILNET_HOST= \
    -v "$root/infra/onprem/Caddyfile:/etc/caddy/Caddyfile:ro" "$image" >/dev/null
  [[ "$3" == "$id-private" ]] || docker network connect "$id-private" "$id-$1"
  docker network connect "$id-internet" "$id-$1"
  docker start "$id-$1" >/dev/null
}
edge lan 192.168.213.10 "$id-private"
edge public 198.51.100.10 "$id-own"
address() { docker inspect -f "{{(index .NetworkSettings.Networks \"$2\").IPAddress}}" "$id-$1"; }
# What a visitor on one of the networks reads: the body, or « nothing » when the connection is closed on it. Asked from
# here, the edge sees that network's own gateway. The name asked is the shop's address, as a forwarded visitor may send any.
ask() { # scheme, the edge's address on the visitor's network, the name asked, path
  local body
  body=$(curl -gksS --noproxy '*' --max-time 5 --connect-to "$3:80:$2:80" --connect-to "$3:443:$2:443" "$1://$3$4" 2>/dev/null) || { echo nothing; return; }
  head -n 1 <<< "$body"
}
for _ in $(seq 1 50); do [[ "$(ask https "$(address lan "$id-private")" 192.168.213.10 /)" == shop ]] && break; sleep 0.2; done
check "the shop's own network is answered" "$(ask https "$(address lan "$id-private")" 192.168.213.10 /)" shop
check "  and takes the authority's certificate over plain HTTP" "$(ask http "$(address lan "$id-private")" 192.168.213.10 /root.crt)" "-----BEGIN CERTIFICATE-----"
check "a visitor from the internet gets nothing" "$(ask https "$(address lan "$id-internet")" 192.168.213.10 /)" nothing
check "  not the certificate either" "$(ask http "$(address lan "$id-internet")" 192.168.213.10 /root.crt)" nothing
check "  nor a redirect" "$(ask http "$(address lan "$id-internet")" 192.168.213.10 /)" nothing
check "a shop whose network has public addresses is answered on it" "$(ask https 198.51.100.10 198.51.100.10 /)" shop
check "  and on no other public one" "$(ask https "$(address public "$id-internet")" 198.51.100.10 /)" nothing
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
