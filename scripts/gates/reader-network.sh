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
# `!(error instanceof HttpErrorResponse)`, in the statement or the block it opens, reds too, however prettier wraps it,
# unless the line saying it or opening the guard, or the one above either, says `network-kept: <why>` (the phone keeps
# its send through anything but a refusal). A floor of readers on the rule reds
# a gate gone blind.
# Usage: reader-network.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=95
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
# A failure that is no answer said as the network: file:line of every 'network' written so, the exempted ones left out.
# Each file is read whole, since prettier lays a long ternary, call or guard out over lines.
said_list=$(perl -0777 -ne '
  our @lines = split /\n/, $_, -1;
  my %at;
  sub kept { grep { $_ >= 1 && $lines[$_ - 1] =~ /network-kept:/ } $_[0], $_[0] - 1 }
  sub line_of { 1 + (substr($_, 0, $_[0]) =~ tr/\n//) }
  # The branch the refusal takes, whatever it holds: texts, brackets, `?.`, `??` and choices of its own up to the colon that is its.
  $at{line_of($-[1])} = 1 while /instanceof\s+\w+Refused\b(?:[^;:?{}]|\?\.|\?\?)*\?(?![.?])(?&branch):\s*(?:\/\/[^\n]*\s*)*(\x27network\x27)
    (?(DEFINE)
      (?<text>\x27(?:[^\x27\\\n]|\\.)*\x27|"(?:[^"\\\n]|\\.)*"|`(?:[^`\\]|\\.)*`|\/\/[^\n]*|\/\*.*?\*\/)
      (?<inside>(?:(?&text)|[(\[{](?&inside)[)\]}]|[^()\[\]{}])*+)
      (?<branch>(?:(?&text)|[(\[{](?&inside)[)\]}]|\?\.|\?\?|\?(?&branch):|[^;?:()\[\]{}])*+)
    )/gsx;
  $at{line_of($-[1])} = 1 while /new\s+\w+Refused\(\s*(\x27network\x27)\s*,?\s*\)/g;
  while (/!\(\s*\w+\s+instanceof\s+HttpErrorResponse\s*\)([^;{]*(?:(\{(?:[^{}]|(?2))*\})|;))/g) {
    my ($from, $statement) = ($-[1], $1);
    next if kept(line_of($-[0]));
    $at{line_of($from + $-[0])} = 1 while $statement =~ /\x27network\x27/g;
  }
  for my $n (sort { $a <=> $b } keys %at) {
    print "$ARGV:$n\n" unless kept($n);
  }' "${sources[@]}" /dev/null) || { echo "reader-network: FAIL — the sources could not be read"; exit 1; }
mapfile -t said < <(printf '%s' "$said_list")
if ((${#said[@]} > 0)); then
  echo "reader-network: FAIL — ${#said[@]} places say a failure that is no answer as the network; use failureOf(error) from shared/errors/unknown-refusal-api.ts, or say network-kept: <why>:"
  printf '  %s\n' "${said[@]#"$root/"}"
  exit 1
fi
echo "reader-network: OK — ${#sources[@]} sources read, ${#users[@]} decide the network through isUnreachable or failureOf, none by the status alone, none saying a fault as the network"
