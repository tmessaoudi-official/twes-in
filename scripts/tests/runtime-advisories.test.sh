#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly read of the runtimes' own advisories (scripts/security/runtime-advisories.sh), its curl, gh and docker
# stand-ins answering from fixtures written in each feed's real shape: a security release or an advisory reaching the
# version a runtime runs fails the run unless .advisoryignore names it with a date not yet passed, and a feed that cannot
# be read, or whose page no longer reads as it did, is said, never taken for « nothing found ».
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
SCRIPT=$ROOT/scripts/security/runtime-advisories.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (found '$3')"; echo "$2" | sed 's/^/       /'; fi; }

mkdir -p "$TMPDIR/bin" "$TMPDIR/feeds"
# curl answers each feed's URL from feeds/, or fails as curl -f does; gh answers repos/<owner>/<repo>/security-advisories
# from feeds/<owner>__<repo>.json; docker answers « run --rm --entrypoint <program> <image> <args> » from feeds/docker.tsv.
cat > "$TMPDIR/bin/curl" <<EOF
#!/usr/bin/env bash
url=\${*: -1}; out=
while ((\$#)); do [[ "\$1" == -o ]] && out=\$2; shift; done
case "\$url" in
  https://www.php.net/releases/index.php?json\&version=8\&max=1000) f=php.json ;;
  https://nodejs.org/dist/index.json) f=node.json ;;
  https://www.postgresql.org/support/security/) f=pg.html ;;
  https://nginx.org/en/security_advisories.html) f=nginx.html ;;
  *) echo "curl: unexpected \$url" >&2; exit 2 ;;
esac
[[ -f "$TMPDIR/feeds/\$f" ]] || { echo "curl: (22) The requested URL returned error: 404" >&2; exit 22; }
if [[ -n "\$out" ]]; then cat "$TMPDIR/feeds/\$f" > "\$out"; else cat "$TMPDIR/feeds/\$f"; fi
EOF
cat > "$TMPDIR/bin/gh" <<EOF
#!/usr/bin/env bash
repo=\$(printf '%s\n' "\$@" | sed -n 's|^repos/\([^/]*/[^/]*\)/security-advisories.*|\1|p')
f="$TMPDIR/feeds/\${repo/\//__}.json"
[[ -f "\$f" ]] || { echo "gh: Not Found (HTTP 404)" >&2; exit 1; }
[[ -z "\${NOTICE:-}" ]] || echo "\$NOTICE" >&2
cat "\$f"
EOF
# As on a runner, no image is there before it is pulled: « pull -q » fetches one the registry holds (any docker.tsv
# names), and « run » of one not pulled first writes the pull's progress on stderr before its answer, as docker does.
cat > "$TMPDIR/bin/docker" <<EOF
#!/usr/bin/env bash
held() { awk -F'\t' -v i="\$1" '{ split(\$1, k, " "); if (k[2] == i) found = 1 } END { exit !found }' "$TMPDIR/feeds/docker.tsv"; }
if [[ "\$1" == pull ]]; then
  [[ "\$2" == -q ]] || { echo "docker: unexpected \$*" >&2; exit 2; }
  held "\$3" || { echo "Error response from daemon: manifest unknown" >&2; exit 1; }
  echo "\$3" >> "$TMPDIR/pulled"; echo "\$3"; exit 0
fi
[[ "\$1 \$2" == "run --rm" ]] || { echo "docker: unexpected \$*" >&2; exit 2; }
shift 2; never=no
[[ "\$1 \$2" == "--pull never" ]] && { never=yes; shift 2; }
[[ "\$1" == --entrypoint ]] || { echo "docker: unexpected \$*" >&2; exit 2; }
key="\$2 \$3"
if ! grep -qxF -e "\$3" "$TMPDIR/pulled" 2>/dev/null; then
  [[ "\$never" == yes ]] && { echo "docker: Error response from daemon: No such image: \$3" >&2; exit 125; }
  held "\$3" || { echo "Unable to find image '\$3' locally" >&2; exit 125; }
  printf "Unable to find image '%s' locally\nmaster: Pulling from o/x\nStatus: Downloaded newer image for %s\n" "\$3" "\$3" >&2
fi
line=\$(awk -F'\t' -v k="\$key" '\$1 == k { print \$2 }' "$TMPDIR/feeds/docker.tsv")
[[ -n "\$line" ]] || { echo "exec: \"\$2\": executable file not found in \\\$PATH" >&2; exit 127; }
printf '%b\n' "\$line"
EOF
chmod +x "$TMPDIR/bin/curl" "$TMPDIR/bin/gh" "$TMPDIR/bin/docker"

php() {  # version:tag … (tag security or none)
  local items=() item v t
  for item in "$@"; do
    v=${item%%:*} t=${item#*:}
    [[ "$t" == security ]] && t='"security"' || t=''
    items+=("\"$v\":{\"announcement\":true,\"tags\":[$t],\"date\":\"1 Jan 2026\",\"source\":[]}")
  done
  local joined; joined=$(IFS=,; echo "${items[*]}"); printf '{%s}\n' "$joined" > "$TMPDIR/feeds/php.json"
}
node() {  # version:security …
  local items=() item v s
  for item in "$@"; do
    v=${item%%:*} s=${item#*:}
    [[ "$s" == security ]] && s=true || s=false
    items+=("{\"version\":\"v$v\",\"date\":\"2026-11-11\",\"files\":[\"src\"],\"lts\":false,\"security\":$s}")
  done
  local joined; joined=$(IFS=,; echo "${items[*]}"); printf '[%s]\n' "$joined" > "$TMPDIR/feeds/node.json"
}
pg_row() {  # cve, affected majors, fixed versions, as postgresql.org lays out a row
  printf '      <tr>\n        <td>\n          <span class="nobr"><a href="/support/security/%s/">%s</a></span><br/>\n          <a href="/about/news/x/">Announcement</a><br/>\n        </td>\n        <td>%s</td>\n        <td>%s</td>\n        <td>core server<br/>\n    </td>\n        <td>A flaw<br/><br/><a href="/support/security/%s/">more details</a></td>\n      </tr>\n' "$1" "$1" "$2" "$3" "$1"
}
pg() {  # rows of filler (old majors), then cve|affected|fixed …
  local n=$1 i item cve a f; shift
  { printf '<table class="table">\n  <thead>\n    <tr>\n      <th>Reference</th>\n      <th>Affected</th>\n      <th>Fixed</th>\n    </tr>\n  </thead>\n  <tbody>\n'
    for item in "$@"; do IFS='|' read -r cve a f <<<"$item"; pg_row "$cve" "$a" "$f"; done
    for ((i = 1; i <= n; i++)); do pg_row "CVE-2020-$((1000 + i))" "12, 11" "12.4, 11.9"; done
    printf '  </tbody>\n</table>\n'; } > "$TMPDIR/feeds/pg.html"
}
nginx() {  # entries of filler (old ranges), then cve|not vulnerable|vulnerable …
  local n=$1 i item cve nv v; shift
  { printf '<html><body><ul>\n\n'
    for item in "$@"; do
      IFS='|' read -r cve nv v <<<"$item"
      printf '<li><p>A flaw<br><a href="https://my.f5.com/x">Advisory</a><br><a href="https://www.cve.org/CVERecord?id=%s">%s</a><br>Not vulnerable: %s<br>Vulnerable: %s</p></li>\n\n' "$cve" "$cve" "$nv" "$v"
    done
    for ((i = 1; i <= n; i++)); do
      printf '<li><p>An old flaw<br><a href="http://mailman.nginx.org/x">Advisory</a><br><a href="http://cve.mitre.org/cgi-bin/cvename.cgi?name=CVE-2014-%s">CVE-2014-%s</a><br>Not vulnerable: 1.7.4+, 1.6.1+<br>Vulnerable: 0.6.18-1.7.3</p></li>\n\n' "$((3000 + i))" "$((3000 + i))"
    done
    printf '</ul></body></html>\n'; } > "$TMPDIR/feeds/nginx.html"
}
gh_feed() {  # repository, then ghsa|range[|package name, github.com/<repository> when absent] …
  local repo=$1; shift; local items=() item id range package
  for item in "$@"; do
    IFS='|' read -r id range package <<<"$item"
    [[ "$range" == null ]] && range=null || range="\"$range\""
    items+=("{\"ghsa_id\":\"$id\",\"severity\":\"high\",\"summary\":\"a flaw\",\"withdrawn_at\":null,\"vulnerabilities\":[{\"package\":{\"ecosystem\":\"go\",\"name\":\"${package:-github.com/$repo}\"},\"vulnerable_version_range\":$range}]}")
  done
  local joined; joined=$(IFS=,; echo "${items[*]}"); printf '[%s]\n' "$joined" > "$TMPDIR/feeds/${repo/\//__}.json"
}
PINNED=("centrifugo 6.10.3 compose.yaml" "gotenberg 9.9.3 compose.yaml" "mailpit 1.33.1 compose.yaml" "gatus 5.38.0 infra/monitor/compose.yaml" "supercronic 0.2.51 infra/postgres/Dockerfile" "rclone 1.76.1 infra/postgres/Dockerfile")
versions() { printf '%s\n' "$@" "${PINNED[@]}" > "$TMPDIR/versions"; }
quiet() {  # every feed in its shape, nothing reaching the versions below
  versions "php 8.6.0 api" "frankenphp 1.14.0 api" "caddy 2.11.9 api" "caddy 2.11.9 proxy" "nginx 1.31.9 web" "postgresql 18.7 database" "node 26.13.1 web build"
  php 8.6.0:none 8.5.13:security 8.5.12:security
  node 27.0.0:none 26.13.1:security 26.13.0:none 25.9.4:security
  pg 70 "CVE-2026-120154|18, 17|18.7, 17.12"
  nginx 60 "CVE-2026-137663|1.31.9+, 1.30.9+|0.8.21-1.31.8"
  gh_feed caddyserver/caddy "GHSA-aaaa-aaaa-aaaa|< 2.11.9"
  gh_feed php/frankenphp "GHSA-bbbb-bbbb-bbbb|>= 1.0.0, < 1.13.6"
  gh_feed php/php-src "GHSA-ffff-ffff-ffff|>= 8.5.0, < 8.5.13"
  gh_feed centrifugal/centrifugo "GHSA-iiii-iiii-iiii|< 6.10.3"
  gh_feed gotenberg/gotenberg; gh_feed axllent/mailpit; gh_feed TwiN/gatus; gh_feed aptible/supercronic; gh_feed rclone/rclone
  : > "$TMPDIR/ignore"
}
run() { env PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "${@:-$TMPDIR/versions}" "$TMPDIR/ignore" 2>&1; }
echo "runtime advisories"

quiet
out=$(run); check "nothing reaching the versions run passes" $? 0 "$out" "runtime-advisories: OK"
check "  and every runtime is named as read" 0 0 "$out" "php 8.6.0, frankenphp 1.14.0, caddy 2.11.9, caddy 2.11.9, nginx 1.31.9, postgresql 18.7, node 26.13.1"

# php-src publishes no package a lock holds: what reaches us is its own advisory by range, or a security release of our
# own branch newer than ours.
php 8.6.1:security 8.6.0:none 8.5.14:security
out=$(run); check "a security release of PHP's branch newer than ours fails" $? 3 "$out" "php 8.6.0 (api): php-8.6.1"
php 8.6.1:none 8.6.0:none 8.5.14:security
out=$(run); check "  a newer release that is not a security one passes" $? 0 "$out" "runtime-advisories: OK"
php 8.7.1:security 8.6.0:none
out=$(run); check "  as does a security release of another branch" $? 0 "$out" "runtime-advisories: OK"
php 8.6.1:none 8.5.14:security
out=$(run); check "a PHP list without the version we run is not read as quiet" $? 1 "$out" "php 8.6.0 is not in"
quiet
gh_feed php/php-src "GHSA-gggg-gggg-gggg|>= 8.6.0, < 8.6.1"
out=$(run); check "a php-src advisory whose range holds our PHP fails, fixed or not" $? 3 "$out" "php 8.6.0 (api): GHSA-gggg-gggg-gggg"
printf '[{"ghsa_id":"GHSA-hhhh-hhhh-hhhh","severity":"high","summary":"a flaw","withdrawn_at":null,"vulnerabilities":[]}]\n' > "$TMPDIR/feeds/php__php-src.json"
out=$(run); check "  one naming no affected version at all is said, never skipped" $? 1 "$out" "GHSA-hhhh-hhhh-hhhh names no version range (php/php-src)"
quiet

node 26.13.2:security 26.13.1:none 25.9.5:security
out=$(run); check "a Node security release of our major newer than ours fails" $? 3 "$out" "node 26.13.1 (web build): node-26.13.2"
node 26.14.0:none 26.13.1:none 27.1.0:security
out=$(run); check "  and none of our major passes" $? 0 "$out" "runtime-advisories: OK"
node 26.13.0:security
out=$(run); check "a Node list without the version we run is not read as quiet" $? 1 "$out" "node 26.13.1 is not in"
quiet

pg 70 "CVE-2026-130001|18, 17|18.8, 17.13"
out=$(run); check "a PostgreSQL advisory fixed past our version in our major fails" $? 3 "$out" "postgresql 18.7 (database): CVE-2026-130001 (fixed in 18.8)"
pg 70 "CVE-2026-130001|17, 16|17.13, 16.17"
out=$(run); check "  one leaving our major alone passes" $? 0 "$out" "runtime-advisories: OK"
pg 70 "CVE-2026-130001|18, 17|17.13"
out=$(run); check "  one naming our major without a fixed release of it fails" $? 3 "$out" "CVE-2026-130001 (no fixed release of 18)"
pg 20 "CVE-2026-130001|17|17.13"
out=$(run); check "a PostgreSQL page reading as fewer advisories than it holds is not read as quiet" $? 1 "$out" "postgresql.org: read 21 advisories"
quiet

nginx 60 "CVE-2026-141128|1.31.11+, 1.30.9+|1.13.0-1.31.10"
out=$(run); check "an nginx advisory whose vulnerable range holds our version fails" $? 3 "$out" "nginx 1.31.9 (web): CVE-2026-141128"
versions "php 8.6.0 api" "frankenphp 1.14.0 api" "caddy 2.11.9 api" "caddy 2.11.9 proxy" "nginx 1.30.9 web" "postgresql 18.7 database" "node 26.13.1 web build"
out=$(run); check "  our branch's own fixed release passes, 1.30.9 under 1.30.9+" $? 0 "$out" "runtime-advisories: OK"
versions "php 8.6.0 api" "frankenphp 1.14.0 api" "caddy 2.11.9 api" "caddy 2.11.9 proxy" "nginx 1.32.1 web" "postgresql 18.7 database" "node 26.13.1 web build"
nginx 60 "CVE-2026-141128|1.31.0+, 1.30.1+|1.13.0-1.32.4"
out=$(run); check "  as does a newer branch than the newest named, 1.32.1 under 1.31.0+" $? 0 "$out" "runtime-advisories: OK"
quiet
nginx 60 "CVE-2026-141199|none|all"
out=$(run); check "  « Vulnerable: all » with nothing fixed fails" $? 3 "$out" "CVE-2026-141199"
nginx 60 "CVE-2026-141199|1.31.11+|nginx/Windows 0.7.52-1.31.10"
out=$(run); check "  an advisory for nginx on Windows alone passes" $? 0 "$out" "runtime-advisories: OK"
nginx 60 "CVE-2026-141199|1.31.11+|most versions"
out=$(run); check "an nginx range that cannot be read is said" $? 1 "$out" "« most versions » could not be read"
nginx 10
out=$(run); check "an nginx page reading as fewer advisories than it holds is not read as quiet" $? 1 "$out" "nginx.org: read 10 advisories"
quiet

gh_feed caddyserver/caddy "GHSA-cccc-cccc-cccc|>= 2.0.0, < 2.11.10"
out=$(run); check "a Caddy advisory reaching our version fails, for every Caddy we run" $? 3 "$out" "caddy 2.11.9 (proxy): GHSA-cccc-cccc-cccc"
check "  the one FrankenPHP carries too" 3 3 "$out" "caddy 2.11.9 (api): GHSA-cccc-cccc-cccc"
gh_feed php/frankenphp "GHSA-dddd-dddd-dddd|<= 1.14.0"
gh_feed caddyserver/caddy
out=$(run); check "a FrankenPHP advisory reaching our version fails" $? 3 "$out" "frankenphp 1.14.0 (api): GHSA-dddd-dddd-dddd"
gh_feed php/frankenphp "GHSA-dddd-dddd-dddd|null"
out=$(run); check "an advisory naming no range is said, never skipped" $? 1 "$out" "GHSA-dddd-dddd-dddd names no version range"
rm -f "$TMPDIR/feeds/php__frankenphp.json"
out=$(run); check "a repository that cannot be read fails the run" $? 1 "$out" "php/frankenphp: could not be read"
lacks "  and is never told as read" "$out" "runtime-advisories: OK"
quiet
echo '<html>blocked</html>' > "$TMPDIR/feeds/php__frankenphp.json"
out=$(run); check "  as does one answering a page in its list's place" $? 1 "$out" "php/frankenphp: could not be read"
gh_feed php/frankenphp "GHSA-dddd-dddd-dddd|<= 1.14.0"
out=$(NOTICE="A new release of gh is available" run); check "a notice beside a list hides nothing of it" $? 3 "$out" "frankenphp 1.14.0 (api): GHSA-dddd-dddd-dddd"
printf '[{"ghsa_id":"GHSA-pppp-pppp-pppp","severity":null,"summary":null,"withdrawn_at":null,"vulnerabilities":[{"package":{"ecosystem":"go","name":"github.com/php/frankenphp/v9"},"vulnerable_version_range":"> 0.1"}]}]\n' > "$TMPDIR/feeds/php__frankenphp.json"
out=$(run); check "  nor does a blank summary shift what follows it" $? 0 "$out" "runtime-advisories: OK"
quiet
printf '{"8.6.0":{"tags":[]},"8.5.13":{"tags":7},"8.6.1":{"tags":["security"]}}\n' > "$TMPDIR/feeds/php.json"
out=$(run); check "a PHP list read only in part is said, never read as quiet" $? 1 "$out" "php.net: its release list is not in the shape known"
quiet

# The binaries shipped beside the runtimes publish their own advisories, which Trivy's read of their dependencies misses:
# each is read by range against the version its compose file or Dockerfile pins.
for item in "centrifugo 6.10.3 centrifugal/centrifugo compose.yaml" "gotenberg 9.9.3 gotenberg/gotenberg compose.yaml" \
    "mailpit 1.33.1 axllent/mailpit compose.yaml" "gatus 5.38.0 TwiN/gatus infra/monitor/compose.yaml" \
    "supercronic 0.2.51 aptible/supercronic infra/postgres/Dockerfile" "rclone 1.76.1 rclone/rclone infra/postgres/Dockerfile"; do
  read -r name v repo where <<<"$item"
  quiet; gh_feed "$repo" "GHSA-jjjj-jjjj-jjjj|<= $v"
  out=$(run); check "a $name advisory reaching the version pinned fails" $? 3 "$out" "$name $v ($where): GHSA-jjjj-jjjj-jjjj"
done
quiet

# A Go module of another major is another product line: gotenberg/v7's « >= 7.0.0 » says nothing of our 9.9.3 (first live
# read, GHSA-2m5g). Only an explicit /vN unlike ours sets an entry aside; a name without one is read.
gh_feed gotenberg/gotenberg "GHSA-kkkk-kkkk-kkkk|>= 7.0.0|github.com/gotenberg/gotenberg/v7"
out=$(run); check "an advisory's entry for another Go major leaves our version alone" $? 0 "$out" "runtime-advisories: OK"
gh_feed gotenberg/gotenberg "GHSA-kkkk-kkkk-kkkk|>= 9.0.0, < 9.11.1|github.com/gotenberg/gotenberg/v9"
out=$(run); check "  the entry for our major is read" $? 3 "$out" "gotenberg 9.9.3 (compose.yaml): GHSA-kkkk-kkkk-kkkk"
gh_feed gotenberg/gotenberg "GHSA-kkkk-kkkk-kkkk|>= 7.0.0|github.com/gotenberg/gotenberg"
out=$(run); check "  and so is one whose name names no major" $? 3 "$out" "gotenberg 9.9.3 (compose.yaml): GHSA-kkkk-kkkk-kkkk"
quiet

# A range written in words (« v2.4.0 and later », « all ») is read by a person: its verdict in .advisoryignore is kept,
# never asked again while its date runs; and it is said once, however many versions read that repository.
gh_feed caddyserver/caddy "GHSA-llll-llll-llll|v2.4.0 and later"
out=$(run); check "a range in words is said, never skipped" $? 1 "$out" "GHSA-llll-llll-llll: the range « v2.4.0 and later » could not be read (caddyserver/caddy)"
said=$(grep -c 'GHSA-llll-llll-llll' <<<"$out")
check "  once, though two Caddies read it" 0 0 "said $said times" "said 1 times"
printf 'GHSA-llll-llll-llll exp:2099-01-01\n#   read by hand: fixed in 2.11.3, ours 2.11.9\n' > "$TMPDIR/ignore"
out=$(run); check "  a person's verdict on it in .advisoryignore is kept" $? 0 "$out" "1 triaged"
printf 'GHSA-llll-llll-llll exp:2020-01-01\n' > "$TMPDIR/ignore"
out=$(run); check "  until its date passes" $? 1 "$out" "GHSA-llll-llll-llll: the range"
quiet
gh_feed php/frankenphp "GHSA-mmmm-mmmm-mmmm|null"
printf 'GHSA-mmmm-mmmm-mmmm exp:2099-01-01\n' > "$TMPDIR/ignore"
out=$(run); check "  as is a verdict on one naming no range" $? 0 "$out" "1 triaged"
quiet

rm -f "$TMPDIR/feeds/nginx.html"
out=$(run); check "a feed that cannot be fetched fails the run" $? 1 "$out" "nginx.org: could not be read"
quiet

nginx 60 "CVE-2026-141128|1.31.11+|1.13.0-1.31.10"
printf 'CVE-2026-141128 exp:2099-01-01\n#   HIGH nginx: NOT REACHABLE, a reason\n' > "$TMPDIR/ignore"
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "$TMPDIR/versions" "$TMPDIR/ignore" 2>&1)
check "a triaged advisory passes" $? 0 "$out" "1 triaged"
printf 'CVE-2026-141128 exp:2020-01-01\n' > "$TMPDIR/ignore"
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "$TMPDIR/versions" "$TMPDIR/ignore" 2>&1)
check "  but not once its date has passed" $? 3 "$out" "CVE-2026-141128"
php 8.6.1:security 8.6.0:none
printf 'php-8.6.1 exp:2099-01-01\n#   PHP 8.6.1: a reason\n' > "$TMPDIR/ignore"
nginx 60
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "$TMPDIR/versions" "$TMPDIR/ignore" 2>&1)
check "  a security release is triaged by its name, php-8.6.1" $? 0 "$out" "1 triaged"
quiet

versions "php 8.6.0 api" "caddy 2.11.9 proxy" "nginx 1.31.9 web" "postgresql 18.7 database" "node 26.13.1 web build"
out=$(run); check "a version list leaving a runtime out reads nothing of it and fails" $? 2 "$out" "no version of frankenphp"
printf '%s\n' "php 8.6.0 api" "frankenphp 1.14.0 api" "caddy 2.11.9 api" "nginx 1.31.9 web" "postgresql 18.7 database" "node 26.13.1 web build" "${PINNED[@]:1}" > "$TMPDIR/versions"
out=$(run); check "  a binary beside them as much, centrifugo" $? 2 "$out" "no version of centrifugo"
versions "php 8.6 api" "frankenphp 1.14.0 api" "caddy 2.11.9 api" "nginx 1.31.9 web" "postgresql 18.7 database" "node 26.13.1 web build"
out=$(run); check "  as does a version that is not one, 8.6" $? 2 "$out" "« 8.6 » is not a version"
quiet

# --images reads each version from the images themselves (Node from the web build's pin: the web image carries none).
printf '%s\t%s\n' \
  "php ghcr.io/o/twes-in-api:master" "8.6.0" \
  "frankenphp ghcr.io/o/twes-in-api:master" "FrankenPHP v1.14.0 PHP 8.6.0 Caddy v2.11.9 h1:abc" \
  "nginx ghcr.io/o/twes-in-web:master" "nginx version: nginx/1.31.9" \
  "postgres ghcr.io/o/twes-in-database:master" "postgres (PostgreSQL) 18.7 (Debian 18.7-1.pgdg13+1)" \
  > "$TMPDIR/feeds/docker.tsv"
proxy=$(grep -hoE '^[[:space:]]*image: caddy:[^[:space:]"]+@sha256:[0-9a-f]{64}' "$ROOT/compose.deploy.yaml" | sed 's/^[[:space:]]*image: //' | sed -n 1p)
pin=$(sed -nE 's/^FROM node:([0-9.]+)-alpine AS node-base$/\1/p' "$ROOT/infra/web/Dockerfile")
printf '%s\t%s\n' "caddy $proxy" "v2.11.9 h1:def" >> "$TMPDIR/feeds/docker.tsv"
node "$pin:none"
pin_of() { sed -nE "s#$1#\\1#p" "$ROOT/$2" | sed -n 1p; }
pins="centrifugo $(pin_of '^[[:space:]]*image: centrifugo/centrifugo:v([0-9.]+)@.*$' compose.yaml)"
pins+=", gotenberg $(pin_of '^[[:space:]]*image: gotenberg/gotenberg:([0-9.]+)@.*$' compose.yaml)"
pins+=", mailpit $(pin_of '^[[:space:]]*image: axllent/mailpit:v([0-9.]+).*$' compose.yaml)"
pins+=", gatus $(pin_of '^[[:space:]]*image: twinproduction/gatus:v([0-9.]+)@.*$' infra/monitor/compose.yaml)"
pins+=", supercronic $(pin_of '^.*/aptible/supercronic/releases/download/v([0-9.]+)/.*$' infra/postgres/Dockerfile)"
pins+=", rclone $(pin_of '^.*/rclone/rclone/releases/download/v([0-9.]+)/.*$' infra/postgres/Dockerfile)"
out=$(run --images ghcr.io/o); check "--images reads every runtime from the images" $? 0 "$out" "php 8.6.0, frankenphp 1.14.0, caddy 2.11.9, caddy 2.11.9, nginx 1.31.9, postgresql 18.7, node $pin, $pins"
check "  and the binaries beside them from their pins" 0 0 "$out" "${pins##*, } (infra/postgres/Dockerfile)"
check "  naming where each was read" 0 0 "$out" "caddy 2.11.9 ($proxy)"
sed -i '/^frankenphp /d' "$TMPDIR/feeds/docker.tsv"
out=$(run --images ghcr.io/o); check "  an image that cannot be read fails the run" $? 1 "$out" "frankenphp: could not be read from ghcr.io/o/twes-in-api:master"
printf '%s\t%s\n' "frankenphp ghcr.io/o/twes-in-api:master" "FrankenPHP dev" >> "$TMPDIR/feeds/docker.tsv"
out=$(run --images ghcr.io/o); check "  and so does one answering with no version" $? 1 "$out" "frankenphp: could not be read from ghcr.io/o/twes-in-api:master"
sed -i '/twes-in-web:master/d' "$TMPDIR/feeds/docker.tsv"; rm -f "$TMPDIR/pulled"
out=$(run --images ghcr.io/o); check "  and so does one the registry does not hold, with the pull's reason" $? 1 "$out" "ghcr.io/o/twes-in-web:master: could not be pulled (Error response from daemon: manifest unknown)"

rm -f "$TMPDIR/pulled"
printf '%s\t%s\n' "nginx ghcr.io/o/twes-in-web:master" "nginx version: nginx/1.31.9" >> "$TMPDIR/feeds/docker.tsv"
sed -i '/^frankenphp /d' "$TMPDIR/feeds/docker.tsv"
printf '%s\t%s\n' "frankenphp ghcr.io/o/twes-in-api:master" "FrankenPHP v1.14.0 PHP 8.6.0 Caddy v2.11.9 h1:abc" >> "$TMPDIR/feeds/docker.tsv"
tree=$TMPDIR/tree; mkdir -p "$tree/scripts/security/lib" "$tree/scripts/lib" "$tree/infra/web" "$tree/infra/postgres" "$tree/infra/monitor"
cp "$SCRIPT" "$tree/scripts/security/"; cp "$ROOT/scripts/security/lib/versions.sh" "$tree/scripts/security/lib/"; cp "$ROOT/scripts/lib/host-needs.sh" "$tree/scripts/lib/"
for f in compose.deploy.yaml compose.onprem.yaml infra/monitor/compose.yaml infra/web/Dockerfile infra/postgres/Dockerfile; do cp "$ROOT/$f" "$tree/$f"; done
grep -v 'image: centrifugo/centrifugo:' "$ROOT/compose.yaml" > "$tree/compose.yaml"
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/security/runtime-advisories.sh" --images ghcr.io/o "$TMPDIR/ignore" 2>&1)
check "a binary whose pin the files no longer name fails the run" $? 1 "$out" "centrifugo: no version pinned in"
cp "$ROOT/compose.yaml" "$tree/compose.yaml"
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/security/runtime-advisories.sh" --images ghcr.io/o "$TMPDIR/ignore" 2>&1)
check "  and passes once they do again" $? 0 "$out" "runtime-advisories: OK"

# --tree reads the base images the tree's own Dockerfiles name, for a push: :master still holds the images published before
# it, so a pin just moved was read at its old version and the push that took the fix went red.
for f in infra/api/Dockerfile; do mkdir -p "$tree/${f%/*}"; cp "$ROOT/$f" "$tree/$f"; done
api_base=$(sed -nE 's/^FROM (dunglas\/frankenphp:[^[:space:]]+) AS base$/\1/p' "$ROOT/infra/api/Dockerfile")
web_base=$(sed -nE 's/^FROM (nginx:[^[:space:]]+)$/\1/p' "$ROOT/infra/web/Dockerfile")
database_base=$(sed -nE 's/^FROM (postgres:[^[:space:]]+)$/\1/p' "$ROOT/infra/postgres/Dockerfile")
printf '%s\t%s\n' "php $api_base" "8.6.1" "frankenphp $api_base" "FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9 h1:abc" \
  "nginx $web_base" "nginx version: nginx/1.31.10" "postgres $database_base" "postgres (PostgreSQL) 18.8 (Debian 18.8-1.pgdg13+1)" >> "$TMPDIR/feeds/docker.tsv"
php 8.6.0:none 8.6.1:security
treed() { env PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/security/runtime-advisories.sh" --tree "$TMPDIR/none" 2>&1; }
: > "$TMPDIR/none"
out=$(env PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/security/runtime-advisories.sh" --images ghcr.io/o "$TMPDIR/none" 2>&1)
check "the images published before a push still read at the version it leaves" $? 3 "$out" "php 8.6.0 (ghcr.io/o/twes-in-api:master): php-8.6.1"
out=$(treed); check "  while --tree reads the version it takes, and passes" $? 0 "$out" "php 8.6.1 ($api_base)"
for want in "frankenphp 1.14.2 ($api_base)" "nginx 1.31.10 ($web_base)" "postgresql 18.8 ($database_base)" "caddy 2.11.9 ($proxy)" "node $pin (the web build"; do
  check "  and ${want%% *} from where the tree names it" 0 0 "$out" "$want"
done
lacks "  never from a published image" "$out" "twes-in-"
php 8.6.0:none 8.6.1:none 8.6.2:security
out=$(treed); check "  a pin its own feed reaches fails the push" $? 3 "$out" "php 8.6.1 ($api_base): php-8.6.2"
php 8.6.0:none 8.6.1:security
sed -i 's/^FROM nginx:/FROM registry.example\/nginx:/' "$tree/infra/web/Dockerfile"
out=$(treed); check "  a Dockerfile whose base is no longer named as known fails it too" $? 1 "$out" "nginx: no « FROM nginx:<tag> » in infra/web/Dockerfile"

echo "runtime advisories: $pass passed, $fail failed"
((fail == 0))
