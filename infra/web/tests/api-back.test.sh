#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The web server's nginx.conf, run for real in the image the web container uses, in front of an api that is recreated at
# another address, as `twes start` leaves it after a value changed: the shop answers again within seconds of the api
# coming back. Docker's resolver has no outside server to ask here, as in a shop without internet, so it answers
# « server failure » for a container that is away, which nginx asks again for as long as resolver_timeout lets it.
set -uo pipefail
here=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
image=$(sed -n 's/^FROM \(nginx:[^ ]*\).*/\1/p' "$here/Dockerfile")
pass=0; fail=0
check() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (got '$2', wanted '$3')"; fi; }
command -v docker >/dev/null || { echo "docker is not installed"; exit 1; }
echo "web nginx: an api back at another address ($image)"
check "the web image's nginx is found in its Dockerfile" "$([[ -n "$image" ]] && echo yes)" yes

id=twes-back-$$
dir=$(mktemp -d) || exit 1
cleanup() { docker rm -f "$id-web" "$id-api" "$id-other" >/dev/null 2>&1; docker network rm "$id" >/dev/null 2>&1; rm -rf "$dir"; }
trap cleanup EXIT
printf 'server { listen 80; location / { return 200 "api"; } }\n' > "$dir/echo.conf"
docker pull -q "$image" >/dev/null
docker network create "$id" >/dev/null
api() { docker run -d --name "$id-api" --network "$id" --network-alias api --network-alias centrifugo \
    -v "$dir/echo.conf:/etc/nginx/conf.d/default.conf:ro" "$image" >/dev/null; }
address() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$id-api"; }
answers() { [[ "$(docker exec "$id-web" wget -T 1 -qO- http://127.0.0.1/api/ 2>/dev/null)" == api ]]; }
api; first=$(address)
docker run -d --name "$id-web" --network "$id" --dns 127.0.0.1 \
    -v "$here/nginx.conf:/etc/nginx/conf.d/default.conf:ro" "$image" >/dev/null
for _ in $(seq 1 50); do answers && break; sleep 0.2; done
check "the api answers through the web tier" "$(answers && echo yes)" yes

# Away long enough for one lookup to fail, its old address taken meanwhile.
docker rm -f "$id-api" >/dev/null
docker run -d --name "$id-other" --network "$id" "$image" >/dev/null
sleep 7
api; back=$SECONDS
check "  and comes back at another address" "$([[ "$(address)" != "$first" ]] && echo yes)" yes
docker rm -f "$id-other" >/dev/null
while ! answers && ((SECONDS - back < 40)); do sleep 0.3; done
took=$((SECONDS - back))
check "it answers again within 12 seconds of being back (took $took)" "$( ((took <= 12)) && echo yes)" yes

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
