#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The web server's nginx.conf, run for real in the image the web container uses, behind stand-ins of the two doors: what
# an edge open to the internet passes on (X-Twes-Outside) is held back by the visitor's own address, past a burst no
# page makes, and its realtime sockets counted; the shop's own network, whose edge says nothing, never is.
set -uo pipefail
here=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
image=$(sed -n 's/^FROM \(nginx:[^ ]*\).*/\1/p' "$here/Dockerfile")
pass=0; fail=0
check() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (got '$2', wanted '$3')"; fi; }
command -v docker >/dev/null || { echo "docker is not installed"; exit 1; }
echo "web nginx: what comes from the internet is held back by address ($image)"
check "the web image's nginx is found in its Dockerfile" "$([[ -n "$image" ]] && echo yes)" yes

id=twes-lim-$$
dir=$(mktemp -d) || exit 1
cleanup() { docker rm -f "$id-web" "$id-api" >/dev/null 2>&1; docker network rm "$id" >/dev/null 2>&1; rm -rf "$dir"; }
trap cleanup EXIT
# The API answers at once; the realtime server keeps each connection open, as a socket is.
printf 'server { listen 80; location / { return 200 "api [$http_x_twes_outside]"; } }\nserver { listen 8000; location / { root /srv; limit_rate 1; } }\n' > "$dir/echo.conf"
printf '<!doctype html><title>t</title>\n' > "$dir/index.html"
mkdir -p "$dir/srv/connection"; head -c 4096 /dev/zero > "$dir/srv/connection/websocket"
# Many requests at once from one container: nginx's image has no load tool, so a shell sends them, wget each.
cat > "$dir/ask.sh" <<'ASK'
#!/bin/sh
# how many, the path, then wget's headers; prints how many answers came of each status
n=$1 path=$2; shift 2
i=0
while [ "$i" -lt "$n" ]; do
  (wget -S -T 5 -O /dev/null "$@" "http://web$path" 2>&1 | sed -n 's/^  HTTP\/1.1 \([0-9]*\).*/\1/p' | tail -n 1) &
  i=$((i + 1)); [ $((i % 100)) -ne 0 ] || wait
done > /tmp/answers
wait
sort /tmp/answers | uniq -c | sed 's/^ *//' | tr '\n' ' '
ASK
docker pull -q "$image" >/dev/null
docker network create "$id" >/dev/null
docker run -d --name "$id-api" --network "$id" --network-alias api --network-alias centrifugo \
    -v "$dir/echo.conf:/etc/nginx/conf.d/default.conf:ro" -v "$dir/ask.sh:/ask.sh:ro" -v "$dir/srv:/srv:ro" "$image" >/dev/null
docker run -d --name "$id-web" --network "$id" --network-alias web \
    -v "$here/nginx.conf:/etc/nginx/conf.d/default.conf:ro" \
    -v "$dir/index.html:/usr/share/nginx/html/index.html:ro" "$image" >/dev/null
for _ in $(seq 1 50); do
    docker exec "$id-api" wget -qO- http://web/api/ >/dev/null 2>&1 && break
    sleep 0.2
done
ask() { docker exec "$id-api" sh /ask.sh "$@"; }
some() { [[ "$1" =~ (^| )([0-9]+)\ $2\  ]] && ((BASH_REMATCH[2] > 0)) && echo yes || echo "no: $1"; }
outside() { printf -- '--header=X-Twes-Outside: 1'; }

said() { docker exec "$id-api" wget -qO- "$@" http://web/api/x; }
# The API refuses the platform's operators to whom the edge marked (ShopNetwork), whatever address is seen.
check "the API is told what the edge marked" "$(said "$(outside)" '--header=X-Forwarded-For: 198.51.100.9')" "api [1]"
check "  and nothing of the shop's own network" "$(said '--header=X-Forwarded-For: 192.168.1.20')" "api []"
check "a page's own hundred requests at once are all answered" "$(ask 100 /api/x "$(outside)" '--header=X-Forwarded-For: 198.51.100.1')" "100 200 "
got=$(ask 900 /api/x "$(outside)" '--header=X-Forwarded-For: 198.51.100.2')
check "nine hundred from one address are not" "$(some "$got" 429)" yes
check "  what the burst allows is answered" "$(some "$got" 200)" yes
check "  another address is not held back by it" "$(ask 1 /api/x "$(outside)" '--header=X-Forwarded-For: 198.51.100.3')" "1 200 "
check "  the application's own files are, neither" "$(ask 1 / "$(outside)" '--header=X-Forwarded-For: 198.51.100.2')" "1 200 "
check "the shop's network is never held back" "$(ask 900 /api/x '--header=X-Forwarded-For: 192.168.1.20')" "900 200 "
got=$(ask 400 /api/x "$(outside)" '--header=X-Forwarded-For: 2001:db8:1:2:aaaa::1'; ask 400 /api/x "$(outside)" '--header=X-Forwarded-For: 2001:db8:1:2:bbbb::2')
check "an IPv6 visitor is one by its network, whichever of its addresses it takes" "$(some "$got" 429)" yes
# wget says nothing of a refusal but its status, so the answer is read off the connection itself.
said=$(docker exec "$id-api" sh -c 'sh /ask.sh 600 /api/x "--header=X-Twes-Outside: 1" "--header=X-Forwarded-For: 198.51.100.4" >/dev/null; for i in $(seq 1 200); do printf "GET /api/x HTTP/1.1\r\nHost: web\r\nX-Twes-Outside: 1\r\nX-Forwarded-For: 198.51.100.4\r\nConnection: close\r\n\r\n" | nc -w 5 web 80 & done; wait' | tr -d '\r')
check "a held back request is told when to ask again" "$(grep -qx 'Retry-After: 1' <<<"$said" && echo yes)" yes
check "  in the words an API's refusal has, not a page's" "$(grep -q '"status":429' <<<"$said" && echo yes)" yes
check "  still under the headers every answer carries" "$(grep -A 20 '^HTTP/1.1 429' <<<"$said" | grep -qi '^X-Content-Type-Options: nosniff' && echo yes)" yes
check "sixty sockets of one address are not all opened" "$(some "$(ask 60 /connection/websocket "$(outside)" '--header=X-Forwarded-For: 198.51.100.5')" 429)" yes

for path in /bundles/x /.well-known/security.txt; do
  got=$(ask 900 "$path" "$(outside)" '--header=X-Forwarded-For: 198.51.100.6')
  check "$path is held back as the API is" "$(some "$got" 429)" yes
  check "  never for the shop's network" "$(ask 900 "$path" '--header=X-Forwarded-For: 192.168.1.20')" "900 200 "
done
# Each place that asks another container for its answer is counted: a new one written without its limit is named here.
unheld=$(awk '/^ *location /{name=$0; held=0; passed=0} /limit_req |limit_conn /{held=1} /proxy_pass /{passed=1} /^    }/{if (passed && !held) print name; passed=0}' "$here/nginx.conf")
check "no place passes a request on without a limit" "$unheld" ""

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
