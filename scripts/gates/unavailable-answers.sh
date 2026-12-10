#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A part of the installation that did not do its work while the API answered (the PDF renderer, a file to prepare) says
# so with its reason, `new Unavailable(<message>, Unavailable::<REASON>, …)`: 503 and a Retry-After, its reason a refusal
# of the whole request. A bare 503 names nothing, and a screen can only take it for a gateway answering for an API that
# restarts, « le serveur est injoignable ». So no `ServiceUnavailableHttpException` thrown or extended, and no response
# answered 503 by its constant or its number, in api/src, unless its line or the one above says why the status is the
# answer: `// unavailable: <why>` (the health check's verdict, the demo naming its own code, the database out of reach).
# A controller answering one has `'_api_respond' => true` on its routes, or is a link the browser follows and says
# `// unavailable-link: <why>`. A floor of 12 reasoned answers read, so a renamed class reds rather than passes on nothing.
# Usage: unavailable-answers.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
floor=${UNAVAILABLE_ANSWERS_FLOOR:-12}
problems=()
read_count=0

if [[ ! -d "$root/api/src" ]]; then problems+=("found no api/src")
else
  while IFS= read -r file; do
    while IFS=$'\t' read -r kind n text; do
      case $kind in
        named) read_count=$((read_count + 1)) ;;
        bare) problems+=("${file#"$root/"}:$n: ${text:0:110}") ;;
      esac
    done < <(awk '
      function trim(s) { sub(/^[ \t]+/, "", s); return s }
      function said(s) { return s ~ /\/\/[ \t]*unavailable:[ \t]*[^ \t]/ }
      /new[ \t]+Unavailable\(/ { printf "named\t%d\t\n", NR }
      /(new|extends)[ \t]+ServiceUnavailableHttpException|HTTP_SERVICE_UNAVAILABLE|Response\([^;]*,[ \t]*503[ \t]*[,)]|setStatusCode\([ \t]*503/ {
        if (!said($0) && !said(previous)) { printf "bare\t%d\t%s\n", NR, trim($0) }
      }
      { previous = $0 }
    ' "$file")
  done < <(grep -rlE --include='*.php' 'Unavailable|HTTP_SERVICE_UNAVAILABLE|503' "$root/api/src")
  # A controller answering one, itself or through ScratchFiles, is read by the screen only where API Platform answers
  # its errors (`'_api_respond' => true` on its routes): elsewhere Symfony's own problem carries no reason, and the
  # screen says it as the server out of reach. A link the browser follows shows the page as it is, and says so.
  while IFS= read -r file; do
    grep -q "'_api_respond' => true" "$file" && continue
    if grep -q 'new[[:space:]]*Unavailable(' "$file"; then
      while IFS= read -r n; do problems+=("${file#"$root/"}:$n: answers Unavailable where Symfony words the error: add '_api_respond' => true to its route, or say // unavailable-link: <why> above it"); done < <(
        awk '/new[ \t]+Unavailable\(/ && previous !~ /\/\/[ \t]*unavailable-link:[ \t]*[^ \t]/ { print NR } { previous = $0 }' "$file")
    elif ! grep -qE '//[[:space:]]*unavailable-link:[[:space:]]*[^[:space:]]' "$file"; then
      problems+=("${file#"$root/"}: prepares a file through ScratchFiles where Symfony words the error: add '_api_respond' => true to its route, or say // unavailable-link: <why>")
    fi
  done < <(grep -rlE --include='*.php' 'new[[:space:]]*Unavailable\(|ScratchFiles' "$root/api/src" | grep '/Infrastructure/Http/')
  ((read_count < floor)) && problems+=("read $read_count answer(s) through Unavailable, under the floor of $floor: the gate no longer finds them")
fi

if ((${#problems[@]})); then
  printf 'unavailable-answers: FAIL — %d place(s) answer 503 with no reason a screen reads, which it can only say as the server out of reach:\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'unavailable-answers: OK — %d answer(s) of a part unavailable, each naming its reason; every other 503 says why\n' "$read_count"
