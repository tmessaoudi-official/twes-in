#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly read of the runtimes' own advisories (.github/workflows/advisory-feeds.yml; docs/UPDATE.md): composer audit,
# npm audit and advisory-feeds.sh read packages, Trivy reads what a distribution packaged, and none of them reads a
# runtime built from its own sources: php-src publishes for `ext-session`, a package no lock holds, and the PHP of the
# api image rides on FrankenPHP's tag. This reads each runtime's own feed against the version the images carry:
#   php         php-src's published GitHub advisories by range, and php.net's release list: a security release of
#               our branch newer than ours (an advisory not yet fixed has no release, a fix shipped without one no range)
#   node        nodejs.org's release index: a security release of our major newer than ours (the web build's, read from
#               its pin in infra/web/Dockerfile: the web image serves files and carries no Node)
#   postgresql  postgresql.org's security table: an advisory naming our major whose fixed release of it is past ours
#   nginx       nginx.org's advisories: a vulnerable range holding ours that its « Not vulnerable » releases do not cover
#   caddy, frankenphp  their published GitHub advisories, by range (gh, as advisory-feeds.sh), for every Caddy we run:
#               the proxy image's and the one FrankenPHP carries
#   centrifugo, gotenberg, mailpit, gatus, supercronic, rclone  the binaries shipped beside them: their own GitHub advisories,
#               by range, against the version their compose file or Dockerfile pins (Trivy reads only their Go
#               dependencies). GlitchTip, on the monitor machine, publishes on GitLab and is not read here: Trivy reads
#               its packages (docs/UPDATE.md)
# and fails on what reaches a version unless .advisoryignore names it (a CVE or GHSA, or php-<release> and
# node-<release> for a security release) with its verdict and a date not yet passed. The two pages scraped must read
# as at least as many advisories as they held when this was written: a page whose layout changed is a failure, never a
# quiet week.
#   exit 0  nothing reaches a version run outside .advisoryignore
#   exit 3  something does: take the fixed release, or triage it with its verdict
#   exit 1  a feed, an image or an advisory's range could not be read: the run says nothing of those
#   exit 2  usage, or a version list leaving a runtime out
# Usage: runtime-advisories.sh --images <registry prefix> [.advisoryignore]   read the versions from our three images at
#                                                                              :master and the proxy's by its digest
#        runtime-advisories.sh --tree [.advisoryignore]                       the same, ours from the base images this
#                                                                              tree's Dockerfiles name: for a push, whose
#                                                                              own images :master does not hold yet
#        runtime-advisories.sh <versions file> [.advisoryignore]              lines « <runtime> <version> <where> »
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
bash "$root/scripts/lib/host-needs.sh" runtime-advisories curl gh jq || exit 2
# shellcheck source=lib/versions.sh
source "$root/scripts/security/lib/versions.sh"
usage() { echo "Usage: runtime-advisories.sh (--images <registry prefix> | --tree | <versions file>) [.advisoryignore]" >&2; exit 2; }
required=(php frankenphp caddy nginx postgresql node centrifugo gotenberg mailpit gatus supercronic rclone)
# Advisories each scraped page held on 2026-12-10 (postgresql.org 118, nginx.org 85), less a margin for the oldest
# falling off: fewer means the page is no longer read as it was laid out.
PG_FLOOR=60 NGINX_FLOOR=50

names=() versions=() wheres=() unread=()
add() { names+=("$1"); versions+=("$2"); wheres+=("$3"); }
if [[ "${1:-}" == --images || "${1:-}" == --tree ]]; then
  if [[ "$1" == --images ]]; then
    [[ -n "${2:-}" ]] || usage
    prefix=${2%/}; shift 2
    api=$prefix/twes-in-api:master web=$prefix/twes-in-web:master database=$prefix/twes-in-database:master
  else
    shift
    api=$(sed -nE 's#^FROM (dunglas/frankenphp:[^[:space:]]+) AS base$#\1#p' "$root/infra/api/Dockerfile")
    web=$(sed -nE 's#^FROM (nginx:[^[:space:]]+)$#\1#p' "$root/infra/web/Dockerfile")
    database=$(sed -nE 's#^FROM (postgres:[^[:space:]]+)$#\1#p' "$root/infra/postgres/Dockerfile")
    [[ -n "$api" ]] || unread+=("php and frankenphp: no « FROM dunglas/frankenphp:<tag> AS base » in infra/api/Dockerfile")
    [[ -n "$web" ]] || unread+=("nginx: no « FROM nginx:<tag> » in infra/web/Dockerfile")
    [[ -n "$database" ]] || unread+=("postgresql: no « FROM postgres:<tag> » in infra/postgres/Dockerfile")
    if ((${#unread[@]})); then
      echo "runtime-advisories: FAIL — a version that cannot be read cannot be checked:"
      printf '  %s\n' "${unread[@]}"
      exit 1
    fi
  fi
  mapfile -t proxies < <(grep -hoE '^[[:space:]]*image: caddy:[^[:space:]"]+@sha256:[0-9a-f]{64}' \
    "$root/compose.deploy.yaml" "$root/compose.onprem.yaml" "$root/infra/monitor/compose.yaml" | sed 's/^[[:space:]]*image: //' | sort -u)
  ((${#proxies[@]})) || unread+=("caddy: no proxy image named by its digest in the compose files")
  # Each image pulled quietly first, as a run pulling it itself writes the pull's progress before the program's answer;
  # a pull that fails is said with its reason. Then each runtime is asked for its own version, never pulling again.
  for image in "$api" "$web" "$database" "${proxies[@]}"; do
    err=$(docker pull -q "$image" 2>&1 >/dev/null) || unread+=("$image: could not be pulled ($(sed -n 1p <<<"$err"))")
  done
  ask() { local program=$1 image=$2; shift 2; docker run --rm --pull never --entrypoint "$program" "$image" "$@" 2>&1; }
  out=$(ask php "$api" -r 'echo PHP_VERSION;')
  if [[ "$out" =~ ^[[:space:]]*([0-9]+\.[0-9]+\.[0-9]+)[[:space:]]*$ ]]; then add php "${BASH_REMATCH[1]}" "$api"
  else unread+=("php: could not be read from $api ($(sed -n 1p <<<"$out"))"); fi
  out=$(ask frankenphp "$api" version)
  if [[ "$out" =~ FrankenPHP\ v?([0-9]+\.[0-9]+\.[0-9]+) ]] && frank=${BASH_REMATCH[1]} \
      && [[ "$out" =~ Caddy\ v?([0-9]+\.[0-9]+\.[0-9]+) ]]; then
    add frankenphp "$frank" "$api"; add caddy "${BASH_REMATCH[1]}" "$api"
  else unread+=("frankenphp: could not be read from $api ($(sed -n 1p <<<"$out"))"); fi
  for proxy in "${proxies[@]}"; do
    out=$(ask caddy "$proxy" version)
    if [[ "$out" =~ ^[[:space:]]*v?([0-9]+\.[0-9]+\.[0-9]+) ]]; then add caddy "${BASH_REMATCH[1]}" "$proxy"
    else unread+=("caddy: could not be read from $proxy ($(sed -n 1p <<<"$out"))"); fi
  done
  out=$(ask nginx "$web" -v)
  if [[ "$out" =~ nginx/([0-9]+\.[0-9]+\.[0-9]+) ]]; then add nginx "${BASH_REMATCH[1]}" "$web"
  else unread+=("nginx: could not be read from $web ($(sed -n 1p <<<"$out"))"); fi
  out=$(ask postgres "$database" --version)
  if [[ "$out" =~ \(PostgreSQL\)\ ([0-9]+\.[0-9]+) ]]; then add postgresql "${BASH_REMATCH[1]}" "$database"
  else unread+=("postgresql: could not be read from $database ($(sed -n 1p <<<"$out"))"); fi
  pin=$(sed -nE 's/^FROM node:([0-9]+\.[0-9]+\.[0-9]+)-alpine AS node-base$/\1/p' "$root/infra/web/Dockerfile")
  if [[ -n "$pin" ]]; then add node "$pin" "the web build, infra/web/Dockerfile"
  else unread+=("node: no « FROM node:<version>-alpine AS node-base » in infra/web/Dockerfile"); fi
  # A binary's version as the files pin it: $1 the runtime, $2 a pattern whose group is the version, then the files.
  pinned() {
    local name=$1 pattern=$2 file v found=no; shift 2
    for file in "$@"; do
      [[ -f "$root/$file" ]] || continue
      while read -r v; do [[ -n "$v" ]] && { add "$name" "$v" "$file"; found=yes; }; done < <(sed -nE "s#$pattern#\1#p" "$root/$file" | sort -u)
    done
    [[ "$found" == yes ]] || unread+=("$name: no version pinned in $*")
  }
  three='([0-9]+\.[0-9]+\.[0-9]+)'
  pinned centrifugo "^[[:space:]]*image: centrifugo/centrifugo:v$three@.*\$" compose.yaml compose.deploy.yaml compose.onprem.yaml
  pinned gotenberg "^[[:space:]]*image: gotenberg/gotenberg:$three@.*\$" compose.yaml compose.deploy.yaml compose.onprem.yaml
  pinned mailpit "^[[:space:]]*image: axllent/mailpit:v$three([@[:space:]].*)?\$" compose.yaml
  pinned gatus "^[[:space:]]*image: twinproduction/gatus:v$three@.*\$" infra/monitor/compose.yaml
  pinned supercronic "^.*/aptible/supercronic/releases/download/v$three/.*\$" infra/postgres/Dockerfile
  pinned rclone "^.*/rclone/rclone/releases/download/v$three/.*\$" infra/postgres/Dockerfile
  if ((${#unread[@]})); then
    echo "runtime-advisories: FAIL — a version that cannot be read cannot be checked:"
    printf '  %s\n' "${unread[@]}"
    exit 1
  fi
else
  [[ -n "${1:-}" && -f "$1" ]] || usage
  while read -r name version where; do
    [[ -z "$name" || "$name" == \#* ]] && continue
    add "$name" "$version" "$where"
  done < "$1"
  shift
fi
ignore=${1:-$root/.advisoryignore}

for runtime in "${required[@]}"; do
  [[ " ${names[*]} " == *" $runtime "* ]] || { echo "runtime-advisories: no version of $runtime: the run would say nothing of it" >&2; exit 2; }
done
for i in "${!names[@]}"; do
  shape='^[0-9]+\.[0-9]+\.[0-9]+$'; [[ "${names[i]}" == postgresql ]] && shape='^[0-9]+\.[0-9]+$'
  [[ "${versions[i]}" =~ $shape ]] || { echo "runtime-advisories: ${names[i]}: « ${versions[i]} » is not a version" >&2; exit 2; }
  echo "  ${names[i]} ${versions[i]} (${wheres[i]})"
done

declare -A triaged=() seen=() pages=()
read_triage "$ignore"
found=() problems=() read=0 kept=0
# The page at $1; on a failure, curl's first error line and status 1.
fetch() {
  local err out
  err=$(mktemp) || { echo "no temporary file"; return 1; }
  if out=$(curl -fsSL --max-time 60 "$1" 2>"$err"); then rm -f "$err"; printf '%s' "$out"; return 0; fi
  sed -n 1p "$err"; rm -f "$err"; return 1
}
# One finding for runtime $1 at index $2: id $3, detail $4, link $5; a triaged id is counted instead, once per version.
reach() {
  [[ -n "${seen[$3|$2]:-}" ]] && return; seen[$3|$2]=1
  if [[ -n "${triaged[$3]:-}" ]]; then kept=$((kept + 1)); return; fi
  found+=("$1 ${versions[$2]} (${wheres[$2]}): $3 ($4) — $5")
}

# The published GitHub advisories of repository $3, read once a run, for runtime $1 at index $2: each by its range, as
# advisory-feeds.sh reads a package's. An advisory naming no range, or none that can be read, is said, never skipped.
# An entry for a Go module of another major (a name ending /vN, N not ours) is another product line and left alone.
github() {
  local name=$1 i=$2 repo=$3 v=${versions[$2]} page rows id range severity summary status package
  if [[ -z "${pages[gh:$repo]+x}" ]]; then
    if ! page=$(published_advisories "$repo"); then problems+=("$repo: could not be read ($page)"); pages[gh:$repo]=; return; fi
    if ! rows=$(jq -r '.[] | .ghsa_id as $id | (.severity // "-") as $s
        | (if (.summary // "") == "" then "-" else .summary | gsub("[\t\n]"; " ") end) as $t
        | (if ((.vulnerabilities // []) | length) == 0 then [{}] else .vulnerabilities end)[]
        | [$id, (if (.vulnerable_version_range // "") == "" then "null" else .vulnerable_version_range end), $s, $t, (.package.name // "")] | @tsv' <<<"$page" 2>/dev/null); then
      problems+=("$repo: could not be read (an advisory is not in the shape known)"); pages[gh:$repo]=; return
    fi
    pages[gh:$repo]="read"$'\n'$rows
  fi
  [[ -n "${pages[gh:$repo]}" ]] || return
  read=$((read + 1))
  while IFS=$'\t' read -r id range severity summary package; do
    [[ -n "$id" ]] || continue
    [[ "$package" =~ /v([0-9]+)$ && "${BASH_REMATCH[1]}" != "${v%%.*}" ]] && continue
    if [[ -z "$range" || "$range" == null ]]; then unreadable "$id" "$id names no version range ($repo)"; continue; fi
    within "$v" "$range"; status=$?
    if ((status == 2)); then unreadable "$id" "$id: the range « $range » could not be read ($repo)"; continue; fi
    ((status == 0)) && reach "$name" "$i" "$id" "$range, $severity: $summary" "https://github.com/$repo/security/advisories/$id"
  done < <(sed 1d <<<"${pages[gh:$repo]}")
}

for i in "${!names[@]}"; do
  name=${names[i]} v=${versions[i]}
  case "$name" in
    php)
      # php-src's own advisories, by range, and php.net's security releases of our branch: an advisory not yet fixed has
      # no release, and a fix shipped without an advisory has no range.
      github php "$i" php/php-src
      url="https://www.php.net/releases/index.php?json&version=${v%%.*}&max=1000"
      if ! page=$(fetch "$url"); then problems+=("php.net: could not be read ($page)"); continue; fi
      if ! keys=$(jq -r 'keys[]' <<<"$page" 2>/dev/null); then problems+=("php.net: its release list is not JSON"); continue; fi
      grep -qxF -e "$v" <<<"$keys" || { problems+=("php $v is not in php.net's release list: it says nothing of our branch"); continue; }
      if ! list=$(jq -r 'to_entries[] | select(.value.tags | if type == "array" then index("security") else error("no tags") end) | .key' <<<"$page" 2>/dev/null); then
        problems+=("php.net: its release list is not in the shape known"); continue
      fi
      read=$((read + 1))
      branch=${v%.*}
      while read -r release; do
        [[ "$release" == "$branch".* && "$(compare "$release" "$v")" == 1 ]] || continue
        reach php "$i" "php-$release" "a security release of $branch" "https://www.php.net/ChangeLog-${v%%.*}.php#$release"
      done <<<"$list"
      ;;
    node)
      url=https://nodejs.org/dist/index.json
      if ! page=$(fetch "$url"); then problems+=("nodejs.org: could not be read ($page)"); continue; fi
      if ! list=$(jq -r '.[] | [.version, (.security | tostring)] | @tsv' <<<"$page" 2>/dev/null); then
        problems+=("nodejs.org: its release index is not JSON"); continue
      fi
      grep -q -e "^v$v	" <<<"$list" || { problems+=("node $v is not in nodejs.org's release index: it says nothing of our major"); continue; }
      read=$((read + 1))
      while IFS=$'\t' read -r release security; do
        release=${release#v}
        [[ "$security" == true && "$release" == "${v%%.*}".* && "$(compare "$release" "$v")" == 1 ]] || continue
        reach node "$i" "node-$release" "a security release of Node ${v%%.*}" "https://nodejs.org/en/blog/release/v$release"
      done <<<"$list"
      ;;
    postgresql)
      url=https://www.postgresql.org/support/security/
      if ! page=$(fetch "$url"); then problems+=("postgresql.org: could not be read ($page)"); continue; fi
      # One line per advisory: its CVE, the majors it affects, the releases fixing it, from the table's two number cells.
      rows=$(awk '/<tr/ { id = ""; a = ""; f = "" }
        /class="nobr"><a href="\/support\/security\/CVE-/ { if (id == "") { match($0, /CVE-[0-9]+-[0-9]+/); id = substr($0, RSTART, RLENGTH) } }
        /^[[:space:]]*<td>[0-9][0-9., ]*<\/td>[[:space:]]*$/ { t = $0; gsub(/<\/?td>|[[:space:]]/, "", t); if (a == "") a = t; else if (f == "") f = t }
        /<\/tr>/ { if (id != "" && a != "" && f != "") print id, a, f }' <<<"$page")
      count=$(grep -c . <<<"$rows")
      if ((count < PG_FLOOR)); then
        problems+=("postgresql.org: read $count advisories, fewer than the $PG_FLOOR its page held: its layout may have changed"); continue
      fi
      read=$((read + 1))
      major=${v%%.*}
      while read -r id affected fixed; do
        [[ ",$affected," == *",$major,"* ]] || continue
        fix=$(tr ',' '\n' <<<"$fixed" | grep -E "^$major\.[0-9]+$" | sed -n 1p)
        if [[ -z "$fix" ]]; then
          reach postgresql "$i" "$id" "no fixed release of $major" "https://www.postgresql.org/support/security/$id/"
        elif [[ "$(compare "$v" "$fix")" == -1 ]]; then
          reach postgresql "$i" "$id" "fixed in $fix" "https://www.postgresql.org/support/security/$id/"
        fi
      done <<<"$rows"
      ;;
    nginx)
      url=https://nginx.org/en/security_advisories.html
      if ! page=$(fetch "$url"); then problems+=("nginx.org: could not be read ($page)"); continue; fi
      entries=$(grep -E '<br>Not vulnerable: [^<]*<br>Vulnerable: [^<]*</p>' <<<"$page")
      count=$(grep -c . <<<"$entries")
      if ((count < NGINX_FLOOR)); then
        problems+=("nginx.org: read $count advisories, fewer than the $NGINX_FLOOR its page held: its layout may have changed"); continue
      fi
      read=$((read + 1))
      n=0
      while read -r entry; do
        n=$((n + 1))
        id=$(grep -oE 'CVE-[0-9]+-[0-9]+' <<<"$entry" | sed -n 1p); id=${id:-nginx-advisory-$n}
        safe=$(sed -nE 's/.*<br>Not vulnerable: ([^<]*)<br>.*/\1/p' <<<"$entry")
        vulnerable=$(sed -nE 's/.*<br>Vulnerable: ([^<]*)<\/p>.*/\1/p' <<<"$entry")
        # Is ours in a vulnerable range? « a-b », « a », « all »; one for nginx on Windows does not apply to the image.
        hit=no bad=no
        IFS=',' read -ra items <<<"$vulnerable"
        for item in "${items[@]}"; do
          item=$(sed -E 's/^[[:space:]]+|[[:space:]]+$//g' <<<"$item")
          if [[ "$item" == all ]]; then hit=yes
          elif [[ "$item" == nginx/Windows\ * ]]; then :
          elif [[ "$item" =~ ^([0-9]+\.[0-9]+\.[0-9]+)-([0-9]+\.[0-9]+\.[0-9]+)$ ]]; then
            [[ "$(compare "$v" "${BASH_REMATCH[1]}")" != -1 && "$(compare "$v" "${BASH_REMATCH[2]}")" != 1 ]] && hit=yes
          elif [[ "$item" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
            [[ "$(compare "$v" "$item")" == 0 ]] && hit=yes
          else bad=yes
          fi
        done
        if [[ "$bad" == yes ]]; then problems+=("$id: the range « $vulnerable » could not be read (nginx.org)"); continue; fi
        [[ "$hit" == yes ]] || continue
        # Covered by a « X+ » of our own branch, or past the newest X+ named (a later branch than the advisory knew).
        covered=no newest=
        IFS=',' read -ra items <<<"$safe"
        for item in "${items[@]}"; do
          item=$(sed -E 's/^[[:space:]]+|[[:space:]]+$//g' <<<"$item")
          [[ "$item" == none ]] && continue
          [[ "$item" =~ ^([0-9]+\.[0-9]+\.[0-9]+)\+$ ]] || { bad=yes; break; }
          x=${BASH_REMATCH[1]}
          [[ -z "$newest" || "$(compare "$x" "$newest")" == 1 ]] && newest=$x
          [[ "${x%.*}" == "${v%.*}" && "$(compare "$v" "$x")" != -1 ]] && covered=yes
        done
        if [[ "$bad" == yes ]]; then problems+=("$id: the releases « $safe » could not be read (nginx.org)"); continue; fi
        [[ -n "$newest" && "$(compare "$v" "$newest")" != -1 ]] && covered=yes
        [[ "$covered" == yes ]] || reach nginx "$i" "$id" "vulnerable: $vulnerable; not vulnerable: $safe" "$url"
      done <<<"$entries"
      ;;
    caddy) github caddy "$i" caddyserver/caddy ;;
    frankenphp) github frankenphp "$i" php/frankenphp ;;
    centrifugo) github centrifugo "$i" centrifugal/centrifugo ;;
    gotenberg) github gotenberg "$i" gotenberg/gotenberg ;;
    mailpit) github mailpit "$i" axllent/mailpit ;;
    gatus) github gatus "$i" TwiN/gatus ;;
    supercronic) github supercronic "$i" aptible/supercronic ;;
    rclone) github rclone "$i" rclone/rclone ;;
    *) echo "runtime-advisories: « $name » is not a runtime this reads (${required[*]})" >&2; exit 2 ;;
  esac
done

if ((${#found[@]})); then
  echo "runtime-advisories: ${#found[@]} advisory(ies) or security release(s) reach a version run:"
  printf '  %s\n' "${found[@]}"
  echo "Take the fixed release (docs/UPDATE.md), or triage it into .advisoryignore with its verdict and exp:."
fi
if ((${#problems[@]})); then
  echo "runtime-advisories: FAIL — what could not be read says nothing of its runtime:"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
((${#found[@]})) && exit 3
list=(); for i in "${!names[@]}"; do list+=("${names[i]} ${versions[i]}"); done
printf 'runtime-advisories: OK — %s: %d versions read against their feeds, nothing reaches them outside .advisoryignore (%d triaged)\n' \
  "$(IFS=,; echo "${list[*]}" | sed 's/,/, /g')" "$read" "$kept"
