#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A browser run whose pages look right is red when a server failed under it, and a log that cannot be read is never
# taken for a clean one. Docker is a stand-in serving logs written here, in the forms nginx, Monolog and FrankenPHP
# write them.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
RUN=$ROOT/scripts/e2e/server-errors.sh
pass=0; fail=0
ok() { pass=$((pass+1)); echo "  ok   $1"; }
ko() { fail=$((fail+1)); echo "  FAIL $1 ($2)"; sed 's/^/       /' <<< "$out"; }
is() { if [[ $code -eq $2 && "$out" == *"$3"* ]]; then ok "$1"; else ko "$1" "exit $code, wanted $2 with '$3'"; fi; }
without() { if [[ "$out" != *"$2"* ]]; then ok "$1"; else ko "$1" "'$2' is said"; fi; }
unset BASE_URL

# The stand-in: a folder a stack, one a container under it: `before` and `since` what it printed on each side of the
# run's start, `log/` its application's day files (none: not the application), `nginx` there when it serves with nginx.
mkdir -p "$TMPDIR/bin"
cat > "$TMPDIR/bin/docker" <<'FAKE'
#!/usr/bin/env bash
[[ -z "${DOCKER_DOWN:-}" ]] || { echo 'Cannot connect to the Docker daemon' >&2; exit 1; }
of() { grep -l "^$1$" "$STACK"/*/id | sed 's#/id$##'; }
case "$1" in
  ps) case "$*" in
      *publish=18090*) echo twes-try ;;
      *publish=*) ;;
      *project=twes-try*) for c in "$STACK"/*/; do echo "$(cat "$c/id") $(basename "$c")"; done ;;
    esac ;;
  logs) c=$(of "$4"); [[ "$2" == --since ]] && cat "$c/since" || cat "$c/before" ;;
  exec) c=$(of "$2"); case "$3 $4" in
      "test -f") [[ -d "$c/log" ]] ;;
      "sh -c") [[ "$5" != 'command -v nginx' ]] || { [[ -e "$c/nginx" ]]; exit; }
        mkdir -p "$TMPDIR/app"; exec sh -c "${5//\/app\/var\/log/$c/log}" "${@:6}" ;;
    esac ;;
  *) exit 64 ;;
esac
FAKE
chmod +x "$TMPDIR/bin/docker"
SINCE=$(date -u -d '2026-03-10T09:00:00' +%s)
UUID=01a2a681-d205-7e2e-8b20-2a1edc414175 OTHER=01a2a69e-ca78-76e9-825d-374146997a3c
agent='"http://127.0.0.1:18090/invoices" "Mozilla/5.0" "-" upstream="172.21.0.5:80" 200 0.000'
asked() { printf '172.21.0.1 - - [10/Mar/2026:09:10:00 +0000] "%s" %s 84 %s\n' "$1" "$2" "$agent"; }
record() { printf '[%s.120000+00:00] %s {"a":1} []\n' "$1" "$2"; }
stack() { # a new one, clean, the run's own requests answered
  STACK=$(mktemp -d); export STACK
  local n=0 c
  for c in web api worker import-worker postgres; do
    n=$((n+1)); mkdir "$STACK/$c"; printf 'c0ffee%d\n' "$n" > "$STACK/$c/id"
    echo 'started' > "$STACK/$c/before"; : > "$STACK/$c/since"
  done
  touch "$STACK/web/nginx"
  { asked 'GET /api/me HTTP/1.1' 200; asked 'GET /api/companies/500/report HTTP/1.1' 403; } > "$STACK/web/since"
  for c in api worker import-worker; do
    mkdir "$STACK/$c/log"
    record 2026-03-10T09:10:00 'request.WARNING: Uncaught PHP Exception Refused: "no" at X.php line 3' > "$STACK/$c/log/request-2026-03-10.log"
  done
}
read_since() { out=$(PATH="$TMPDIR/bin:$PATH" BASE_URL="${ADDRESS-http://127.0.0.1:18090}" bash "$RUN" "$@" --since "$SINCE" 2>&1 < /dev/null); code=$?; }
echo "server errors under a browser run"

stack; read_since
is 'a stack that answered every request: clean, saying what was read' 0 'read from web, api import-worker worker of twes-try'

stack; { asked "POST /api/companies/$UUID/invoices/$OTHER/preview?a=1 HTTP/1.1" 500
  asked "POST /api/companies/$OTHER/invoices/$UUID/preview HTTP/1.1" 500
  asked 'GET /api/pages/12 HTTP/2.0' 504; } >> "$STACK/web/since"; read_since
is 'a request answered 500 behind a page: red' 1 '2 web | POST /api/companies/{id}/invoices/{id}/preview answered 500'
is '  each one, a gateway that waited in vain too' 1 '1 web | GET /api/pages/{n} answered 504'
without '  and never one refused' 'report'

stack; asked 'POST /api/x HTTP/1.1' 500 >> "$STACK/web/before"
record 2026-03-10T08:59:59 'request.CRITICAL: Uncaught PHP Exception Old' >> "$STACK/api/log/request-2026-03-10.log"; read_since
is 'what failed before the run is not its own' 0 'none since'

stack; record 2026-03-10T09:10:00 "request.CRITICAL: Uncaught PHP Exception Lost: \"no $UUID\" at X.php line 3" >> "$STACK/api/log/request-2026-03-10.log"
record 2026-03-10T09:11:00 'messenger.CRITICAL: Error thrown while handling message' >> "$STACK/import-worker/log/messenger-2026-03-10.log"
record 2026-03-10T09:12:00 'client.ERROR: TypeError: x is undefined' >> "$STACK/api/log/app-2026-03-10.log"; read_since
is 'what the api logged as an error: red, its ids and context left out' 1 '1 api | request.CRITICAL: Uncaught PHP Exception Lost: "no {id}" at X.php line 3
'
is '  a worker'"'"'s too, which no request shows' 1 'import-worker | messenger.CRITICAL: Error thrown while handling message'
is '  and a browser'"'"'s own, which the page reported' 1 'api | client.ERROR: TypeError: x is undefined'

stack; line=$(record 2026-03-10T09:10:00 'app.ERROR: Once'); for c in api worker import-worker; do echo "$line" >> "$STACK/$c/log/app-2026-03-10.log"; done; read_since
is 'one folder of logs mounted into them all tells an error once' 1 '1 api | app.ERROR: Once'
without '  not once a container' 'worker | app.ERROR'

stack; echo '[10-Mar-2026 09:10:00 UTC] PHP Fatal error: Allowed memory size of 9 bytes exhausted in X.php' > "$STACK/worker/since"
echo '{"level":"error","ts":1.5,"logger":"http","msg":"worker script crashed","n":1}' > "$STACK/api/since"; read_since
is 'a fault PHP could only print: red' 1 'worker | PHP Fatal error: Allowed memory size'
is '  and one the server printed' 1 'api | server: worker script crashed'

# A producer still writing when its reader has read enough fails under pipefail: a long log after the first error.
stack; asked 'GET /api/first HTTP/1.1' 502 > "$STACK/web/since"; for ((i = 0; i < 20000; i++)); do echo '172.21.0.1 - - [x] "GET /api/me HTTP/1.1" 200 1 "-"'; done >> "$STACK/web/since"; cp "$STACK/web/since" "$STACK/web/before"; read_since
is 'a long log is read to its end' 1 '1 web | GET /api/first answered 502'

echo ' the deliberate ones'
stack; { asked 'GET /api/broken HTTP/1.1' 503; asked 'GET /api/broken/more HTTP/1.1' 503; } >> "$STACK/web/since"
printf '# why\n\nweb | GET /api/broken answered 503 | a scenario stops the service\n' > "$TMPDIR/list"; read_since --allowed "$TMPDIR/list"
is 'one listed is passed over, and only it' 1 '1 web | GET /api/broken/more answered 503'
without '  the listed one is not said' '/api/broken answered'
printf 'web | GET /api/broken answered 503 | \n' > "$TMPDIR/list"; read_since --allowed "$TMPDIR/list"; is 'one listed with no reason is refused' 2 'is not « service | error | why »'
read_since --allowed "$TMPDIR/none"; is 'so is a list that is not there' 2 'no list of the deliberate errors'

echo ' what cannot be read is never clean'
stack; : > "$STACK/web/before"; read_since; is 'an output rotated past the start of the run' 2 'no longer holds the start of the run'
stack; rm -r "$STACK/api/log"; read_since; is 'no api to read' 2 'found no api and worker of twes-try'
stack; rm -r "$STACK/worker/log" "$STACK/import-worker/log"; read_since; is 'no worker to read' 2 'found no api and worker'
stack; rm "$STACK/worker/log/"*; read_since; is 'an application writing its logs elsewhere' 2 'logs in worker cannot be read'
stack; echo '[2026-03-10T10:10:00.120000+01:00] app.ERROR: Late' >> "$STACK/api/log/app-2026-03-10.log"; read_since; is 'logs on another clock' 2 'not on UTC'
stack; ADDRESS=http://127.0.0.1:9999 read_since; is 'nothing on the port the browser was sent to' 2 'publishes port 9999'
stack; ADDRESS=https://staging.example.com read_since; is 'a stack on another machine' 2 'not on this machine'
stack; DOCKER_DOWN=1 read_since; is 'no docker' 2 'docker did not say'
stack; rm "$STACK/web/nginx"; asked 'GET /api/x HTTP/1.1' 500 >> "$STACK/web/since"; read_since; is 'the live stack, whose pages come without nginx: said, the records read' 0 'keeps no access log'

echo ' around a run'
around() { out=$(PATH="$TMPDIR/bin:$PATH" BASE_URL=http://127.0.0.1:18090 bash "$RUN" "$@" 2>&1 < /dev/null); code=$?; }
stack; around sh -c 'echo ran "$1"' x 'two words'; is 'the command runs as written, then the logs are read' 0 'ran two words
server-errors: none since'
stack; asked 'GET /api/x HTTP/1.1' 500 >> "$STACK/web/since"; around true; is 'a green run over a server error is red' 1 'GET /api/x answered 500'
around sh -c 'exit 7'; is 'a red one keeps its own exit, the server error said' 7 'GET /api/x answered 500'
stack; around sh -c 'exit 7'; is '  over a clean stack too' 7 'none since'
stack; : > "$STACK/web/before"; around sh -c 'exit 7'; is '  and over a log that cannot be read' 7 'no longer holds'
out=$(bash "$RUN" 2>&1); code=$?; is 'nothing to run: refused' 2 'usage:'

# Playwright started any other way passes over a server error in silence.
out=$(grep '^WATCHED_WEB_TOOLS := ' "$ROOT/Makefile"); code=$?; is 'the Makefile has one way to start a browser run, through it' 0 'bash scripts/e2e/server-errors.sh docker compose'
out=$(grep -c 'WATCHED_WEB_TOOLS) .*npx playwright test' "$ROOT/Makefile"); code=$?; is '  the scenarios, the gallery and the videos take it' 0 3
out=$(grep -n 'playwright test' "$ROOT/Makefile" | grep -v 'WATCHED_WEB_TOOLS'); code=$?; is '  no recipe starts Playwright without it' 1 ''
out=$(grep -rn 'playwright test' "$ROOT/.github/workflows"); code=$?; is '  nor does a workflow' 1 ''
out=$(grep -rn 'make e2e' "$ROOT/.github/workflows/ci.yml"); code=$?; is '  each shard of the browser job starts it' 0 'make e2e E2E_ARGS=--shard='

echo "$pass passed, $fail failed"
[[ $fail -eq 0 && $pass -ge 37 ]]
