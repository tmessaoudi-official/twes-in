#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A `$` that ends a PCRE pattern also matches before a last line feed: « TND » and « TND followed by a line feed » both
# pass `/^[A-Z]{3}$/`, and the second then fails in the database, or is stored with an end nobody sees. The `D` modifier
# keeps `$` for the very end, and a screen's field reads it too (`shared/form/api-pattern.ts`), so every pattern of
# api/src ending in `$` carries it. A pattern meant to stop before that line feed says so on its line or the one above:
# `// line-end: <why>`.
# Usage: exact-patterns.sh [--root DIR] [--floor N]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
# About 190 patterns end in `$` today: a reading that finds far fewer has lost them.
floor=150
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "exact-patterns: unknown argument $1" >&2; exit 2 ;;
  esac
done
if [[ ! -d "$root/api/src" ]]; then echo "exact-patterns: FAIL — found no api/src"; exit 1; fi
# One perl for every file: split over several, each would count its own.
found=$(cd "$root" && find api/src -name '*.php' -type f -print0 | sort -z | perl -0 -ne '
  BEGIN { our $read = 0; }
  chomp; my $file = $_;
  open(my $source, "<", $file) or die "exact-patterns: $file: $!\n";
  local $/ = "\n"; my $before = "";
  while (my $line = <$source>) {
    # The end of a quoted pattern: an unescaped $, the delimiter, the flags, the quote. A comment holds none.
    while ($line !~ m{^\s*(?:\*|/\*|//|\#(?!\[))} && $line =~ m{(?<!\\)(?:\\\\)*\$[/\#~%]([a-zA-Z]*)[\x27"]}g) {
      $read++;
      next if $1 =~ /D/ || grep { m{//\s*line-end:\s*\S} } $line, $before;
      (my $shown = $line) =~ s/^\s+|\s+$//g;
      print "$file:$.: ", substr($shown, 0, 110), "\n"; last;
    }
    $before = $line;
  }
  close $source;
  END { print "read $read\n"; }
') || { echo "exact-patterns: FAIL — api/src could not be read"; exit 1; }
read=${found##*read }
found=$(printf '%s\n' "$found" | sed '$d')
if [[ -n "$found" ]]; then
  printf 'exact-patterns: FAIL — %d pattern(s) whose $ lets a last line feed through (add the D modifier, or say why with // line-end: <why>):\n' "$(printf '%s\n' "$found" | wc -l)"
  printf '%s\n' "$found" | sed 's/^/  /'
  exit 1
fi
if ((read < floor)); then
  echo "exact-patterns: FAIL — $read pattern(s) ending in \$ under api/src, under the floor of $floor: the reading has stopped finding them"
  exit 1
fi
printf 'exact-patterns: OK — %d pattern(s) ending in $ stop at the very end\n' "$read"
