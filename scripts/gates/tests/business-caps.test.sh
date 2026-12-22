#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
GATE=$HERE/business-caps.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { # $1: the class's constants, one a line; $2: the list's lines
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Module/Shop/Application" "$d/scripts/gates"
  { echo '<?php'; echo 'final readonly class PickShops'; echo '{'; printf '    %s\n' "$1"; echo '}'; } > "$d/api/src/Module/Shop/Application/PickShops.php"
  printf '%s\n' '# a comment' "$2" > "$d/scripts/gates/business-caps.allowed"
  echo "$d"
}
gate() { BUSINESS_CAPS_FLOOR=${FLOOR:-1} BUSINESS_CAPS_CEILING=${CEILING:-1} bash "$GATE" --root "$1" 2>&1; }

echo "business-caps gate"
d=$(tree 'public const int SHOWN = 20;' 'PickShops::SHOWN moving a parameter')
out=$(gate "$d"); check "a cap on its way to a parameter passes under the ceiling" $? 0 "$out" "1 constants: 0 kept with their reason, 1 caps moving"

d=$(tree 'private const int BATCH = 200;' 'PickShops::BATCH kept a file'"'"'s rows read at once')
out=$(gate "$d"); check "a kept constant with its reason passes" $? 0 "$out" "1 kept"

d=$(tree 'public const int SHOWN = 20;' '')
out=$(gate "$d"); check "a constant classified nowhere is named with its place" $? 1 "$out" "PickShops.php:4 PickShops::SHOWN is classified nowhere"

d=$(tree 'const int SHOWN = 20;' '')
out=$(gate "$d"); check "a constant with no visibility is read too" $? 1 "$out" "PickShops::SHOWN is classified nowhere"

d=$(tree 'public const int SHOWN = 20;' 'PickShops::SHOWN kept')
out=$(gate "$d"); check "a line with no reason is refused" $? 1 "$out" "reads « <Class::NAME> kept|moving <why> »"

d=$(tree 'public const int SHOWN = 20;' 'PickShops::SHOWN later a parameter')
out=$(gate "$d"); check "a class other than kept or moving is refused" $? 1 "$out" "reads « <Class::NAME>"

d=$(tree 'public const int SHOWN = 20;' "$(printf '%s\n' 'PickShops::SHOWN moving a parameter' 'PickShops::GONE kept no more')")
out=$(gate "$d"); check "a line naming no constant must go" $? 1 "$out" "names PickShops::GONE, which api/src declares nowhere"

d=$(tree 'public const int SHOWN = 20;' "$(printf '%s\n' 'PickShops::SHOWN moving a parameter' 'PickShops::SHOWN kept twice')")
out=$(gate "$d"); check "a constant named twice is refused" $? 1 "$out" "names PickShops::SHOWN twice"

d=$(tree "$(printf '%s\n' 'public const int SHOWN = 20;' 'public const int MOST = 100;')" "$(printf '%s\n' 'PickShops::SHOWN moving a parameter' 'PickShops::MOST moving a parameter')")
out=$(gate "$d"); check "more caps moving than the ceiling is a cap moved back" $? 1 "$out" "2 caps moving, above the ceiling of 1"

d=$(tree "$(printf '%s\n' 'public const int NAME_MAX = 120;' 'public const int PRICE_DECIMALS = 4;' 'private const int AMOUNT_SCALE = 3;' 'public const int MAX_LENGTH = 64;' 'private const int RAW_BYTES = 32;' 'public const int VERSION = 1;' 'public const int SHOWN = 20;')" 'PickShops::SHOWN moving a parameter')
out=$(gate "$d"); check "a text's length, a scale, bytes and a version are the column's or the format's" $? 0 "$out" "1 constants"

d=$(tree 'private const int MAX = 25;' '')
out=$(FLOOR=0 gate "$d"); check "a bare MAX says nothing of what it bounds, so it is read" $? 1 "$out" "PickShops::MAX is classified nowhere"

d=$(tree "$(printf '%s\n' 'private const int OWNER_RANK = 3;' 'public const int SHOWN = 20;')" 'PickShops::SHOWN moving a parameter')
out=$(gate "$d"); check "a rank only orders" $? 0 "$out" "1 constants"

d=$(tree 'public const string SHOWN = "x";' '')
out=$(FLOOR=0 gate "$d"); check "a constant that is not an int is not read" $? 0 "$out" "0 constants"

d=$(tree 'public const int SHOWN = 20;' 'PickShops::SHOWN moving a parameter')
out=$(FLOOR=2 gate "$d"); check "fewer constants than the floor fail rather than pass on nothing" $? 1 "$out" "fewer than the floor of 2"

d=$(tree 'public const int SHOWN = 20;' 'PickShops::SHOWN moving a parameter'); rm "$d/scripts/gates/business-caps.allowed"
out=$(gate "$d"); check "a missing list fails" $? 1 "$out" "business-caps.allowed is missing"

echo "business-caps gate: $pass passed, $fail failed"
((fail == 0))
