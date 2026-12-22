#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/git-pipe-readers.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: shell scripts under scripts/ and infra/, setting pipefail.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/scripts/onprem" "$d/infra/api"
  printf '#!/usr/bin/env bash\nset -euo pipefail\nnewest=$(git tag --list "v*" --sort=-v:refname | sed -n 1p)\n' > "$d/scripts/onprem/twes"
  printf '#!/bin/sh\nset -eu\necho start\n' > "$d/infra/api/entry.sh"
  echo "$d"
}
run() { GIT_PIPE_READERS_FLOOR=1 bash "$GATE" --root "$1" 2>&1; }
echo "git-pipe-readers gate"

d=$(tree); out=$(run "$d"); check "a tree reading every git listing whole passes" $? 0 "$out" "OK — 1 shell scripts"

d=$(tree); printf '#!/usr/bin/env bash\nset -euo pipefail\nnewest=$(git tag --list "v*" | head -n 1)\n' > "$d/scripts/onprem/twes"
out=$(run "$d"); check "a git listing cut by head is refused with its file and line" $? 1 "$out" "scripts/onprem/twes:3"

d=$(tree); printf 'set -o pipefail\nif git status --porcelain | grep -q .; then echo dirty; fi\n' > "$d/scripts/dirty.sh"
out=$(run "$d"); check "grep -q is refused" $? 1 "$out" "scripts/dirty.sh:2"

d=$(tree); printf 'set -o pipefail\ngit log --format=%%s | grep -m1 fix\n' > "$d/scripts/last.sh"
out=$(run "$d"); check "grep -m is refused" $? 1 "$out" "scripts/last.sh:2"

d=$(tree); printf 'set -o pipefail\ngit tag | grep --quiet v1\n' > "$d/scripts/long.sh"
out=$(run "$d"); check "grep --quiet is refused" $? 1 "$out" "scripts/long.sh:2"

d=$(tree); printf 'set -o pipefail\ngit -C "$d" ls-files | grep -iq readme\n' > "$d/scripts/readme.sh"
out=$(run "$d"); check "grep -q among other options is refused" $? 1 "$out" "scripts/readme.sh:2"

for options in '-qE "^v"' '-E -q "^v"' '-e v -q' '-c -m 1 v' '-iE --quiet v'; do
  d=$(tree); printf 'set -o pipefail\ngit tag | grep %s\n' "$options" > "$d/scripts/among.sh"
  out=$(run "$d"); check "grep $options is refused, its option anywhere" $? 1 "$out" "scripts/among.sh:2"
done

d=$(tree); printf 'set -o pipefail\ngit tag | grep -v rc; echo -l\ngit tag | grep -E "^v" | sed -n 1p\n' > "$d/scripts/whole.sh"
out=$(run "$d"); check "an option after the reader ended, or a reader with none of them, passes" $? 0 "$out" "OK"

d=$(tree); printf '#!/usr/bin/env bash\nset -o pipefail\ngit tag | head -1\n' > "$d/infra/api/tags"
out=$(run "$d"); check "a script with no .sh, known by its first line, is read" $? 1 "$out" "infra/api/tags:3"
sed -i '1s/bash/sh/' "$d/infra/api/tags"; out=$(run "$d"); check "  whichever shell env starts" $? 1 "$out" "infra/api/tags:3"

d=$(tree); printf 'set -o pipefail\nprintf "%%%%s\\n" "${failed[@]}" | grep -q scan || echo none\n' > "$d/scripts/array.sh"
out=$(run "$d"); check "a whole array written line by line into an early reader is refused" $? 1 "$out" "scripts/array.sh:2"
printf 'set -o pipefail\nprintf "%%%%s\\n" "$one" | grep -q scan || echo none\n' > "$d/scripts/array.sh"
out=$(run "$d"); check "  one value, written at once, passes" $? 0 "$out" "OK"

d=$(tree); printf 'set -eu\ngit tag | head -n 1\n' > "$d/scripts/plain.sh"
out=$(run "$d"); check "a script without pipefail is not read: the cut costs it nothing" $? 0 "$out" "OK"

d=$(tree); printf 'set -o pipefail\nfirst=$(git ls-files -- "$one" | head -n 1) # pipe-read: one path asked, a line at most\n' > "$d/scripts/one.sh"
out=$(run "$d"); check "a reason on the line passes" $? 0 "$out" "OK"

d=$(tree); printf 'set -o pipefail\n# pipe-read: one path asked, a line at most\nfirst=$(git ls-files -- "$one" | head -n 1)\n' > "$d/scripts/one.sh"
out=$(run "$d"); check "a reason on the line above passes" $? 0 "$out" "OK"

d=$(tree); printf 'set -o pipefail\nfirst=$(git ls-files | head -n 1) # pipe-read:\n' > "$d/scripts/one.sh"
out=$(run "$d"); check "a reason left empty is no reason" $? 1 "$out" "scripts/one.sh:2"

d=$(tree); printf 'set -o pipefail\n# git tag | head -n 1 cut the list\nfind / -name .git -print | head -5\ngit status --porcelain | grep "^R" >/dev/null\n' > "$d/scripts/fine.sh"
out=$(run "$d"); check "a comment, a .git path and a grep reading to the end pass" $? 0 "$out" "OK"

d=$(tree); out=$(GIT_PIPE_READERS_FLOOR=5 bash "$GATE" --root "$d" 2>&1); check "fewer scripts than the floor is refused" $? 1 "$out" "under the floor"

d=$(tree); rm -r "$d/infra"
out=$(run "$d"); check "a missing infra/ is refused, not skipped" $? 1 "$out" "found no infra/"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
