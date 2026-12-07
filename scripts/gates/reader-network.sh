#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A reader decides a lost connection by the one rule, `isUnreachable` (`web/src/app/shared/errors/unknown-refusal-api.ts`):
# no answer at all, or a gateway answering 502, 503 or 504 for an API that is restarting. A reader testing the status
# against 0 itself says a restarting API's 503 in its own words (« invalide », « refusé ») instead of « injoignable »,
# as 33 readers did. Any such test in the app's TypeScript reds with its file and line; the one place allowed asks
# another question and says why below.
# The other way round, a failure that is no answer is never said as the network: what a reader or a screen has no case
# for goes through `failureOf(error)`, which keeps the network, names an answer by its code and reports a fault of the
# page itself (a mapping that threw) in its own sentence. A fallback writing 'network' for it, `x instanceof
# ThingsRefused ? x.code : 'network'`, `new ThingsRefused('network')`, or a `'network'` after a guard
# `!(error instanceof HttpErrorResponse)`, on that line or the next, reds too, unless its line or the one above says
# `network-kept: <why>` (the phone keeps its send through anything but a refusal). A floor of readers on the rule reds
# a gate gone blind.
# Usage: reader-network.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=90
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "reader-network: unknown argument $1"; exit 2 ;;
  esac
done
app="$root/web/src/app"
if [[ ! -d "$app" ]]; then echo "reader-network: FAIL — found no web/src/app"; exit 1; fi

# Allowed, each with its reason: the submissions interceptor asks whether a write may not have been answered yet, which
# every server error leaves open too, not whether the connection is lost.
allowed=(web/src/app/shared/submissions/submission-interceptor.ts)

mapfile -t sources < <(find "$app" -name '*.ts' ! -name '*.spec.ts' | sort)
mapfile -t users < <(grep -lE '\b(isUnreachable|failureOf|reportedFault)\(' "${sources[@]}" /dev/null | grep -v 'unknown-refusal-api\.ts$')
if ((${#users[@]} < floor)); then
  echo "reader-network: FAIL — ${#users[@]} files decide the network through isUnreachable or failureOf, below the floor of $floor: is web/src/app where it was?"
  exit 1
fi

found=()
while IFS= read -r hit; do
  file=${hit%%:*}
  rel=${file#"$root/"}
  skip=0
  for one in "${allowed[@]}"; do [[ $rel == "$one" ]] && skip=1; done
  ((skip)) || found+=("$rel:$(cut -d: -f2 <<<"$hit")")
done < <(grep -nE '\bstatus[[:space:]]*(===|==|!==|!=|>|<=)[[:space:]]*0\b' "${sources[@]}" /dev/null)

if ((${#found[@]} > 0)); then
  echo "reader-network: FAIL — ${#found[@]} places decide the network by the status alone; use isUnreachable(error) from shared/errors/unknown-refusal-api.ts:"
  printf '  %s\n' "${found[@]}"
  exit 1
fi
# A failure that is no answer said as the network: file:line of every fallback, the exempted ones left out.
mapfile -t said < <(awk '
  FNR == 1 { prev = ""; guard = 0 }
  {
    hit = 0
    if ($0 ~ /instanceof [A-Za-z]+Refused \? [A-Za-z_]+\.[A-Za-z]+ : \x27network\x27/) hit = 1
    if ($0 ~ /new [A-Za-z]+Refused\(\x27network\x27\)/) hit = 1
    if ($0 ~ /\x27network\x27/ && (guard || $0 ~ /!\([A-Za-z_]+ instanceof HttpErrorResponse\)/)) hit = 1
    if (hit && $0 !~ /network-kept:/ && prev !~ /network-kept:/) print FILENAME ":" FNR
    guard = ($0 ~ /!\([A-Za-z_]+ instanceof HttpErrorResponse\)/)
    prev = $0
  }' "${sources[@]}" /dev/null)
if ((${#said[@]} > 0)); then
  echo "reader-network: FAIL — ${#said[@]} places say a failure that is no answer as the network; use failureOf(error) from shared/errors/unknown-refusal-api.ts, or say network-kept: <why>:"
  printf '  %s\n' "${said[@]#"$root/"}"
  exit 1
fi
echo "reader-network: OK — ${#sources[@]} sources read, ${#users[@]} decide the network through isUnreachable or failureOf, none by the status alone, none saying a fault as the network"
