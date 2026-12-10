#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/taken-conflicts.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A processor shaped as php-cs-fixer lays one out: a value already held refused on its field.
processor() {
  printf '<?php\nfinal class %s\n{\n    public function process(): void\n    {\n        try {\n            $this->manage->create();\n        } catch (%s $taken) {\n            %s\n        } catch (InvalidThing $refused) {\n            throw new ConflictHttpException($refused->getMessage(), $refused);\n        }\n    }\n}\n' "$1" "$2" "$3"
}
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/api/src/Things"
  processor CreateThing ThingNameTaken "throw DomainRule::conflict('name', \$taken->getMessage(), 'name_taken', [], \$taken);" > "$d/api/src/Things/CreateThing.php"
  echo "$d"
}
run() { TAKEN_CONFLICTS_FLOOR=${FLOOR:-1} bash "$GATE" --root "$1" 2>&1; }
echo "taken-conflicts gate"

d=$(tree); out=$(run "$d"); check "a taken value refused on its field passes, and a bare 409 of another catch is not read" $? 0 "$out" "OK — 1 catch"

d=$(tree); processor ReviseThing ThingNameTaken 'throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/ReviseThing.php"
out=$(run "$d"); check "a bare 409 from a *Taken catch is refused with its file and line" $? 1 "$out" "ReviseThing.php:9"

d=$(tree); processor InviteOne AlreadyAMember 'throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/InviteOne.php"
out=$(run "$d"); check "an AlreadyAMember catch is read" $? 1 "$out" "InviteOne.php:9"

d=$(tree); processor ShowInterest ModuleAlreadyAvailable 'throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/ShowInterest.php"
out=$(run "$d"); check "a module already available is an act's refusal, not a value held, and is not read" $? 0 "$out" "OK — 1 catch"

d=$(tree); processor ReviseSeries SeriesOverlap 'throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/ReviseSeries.php"
out=$(run "$d"); check "an *Overlap catch is read" $? 1 "$out" "ReviseSeries.php:9"

d=$(tree); processor IssueThing 'NoSeries|ThingNumberTaken' 'throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/IssueThing.php"
out=$(run "$d"); check "a *Taken class among several caught is read" $? 1 "$out" "IssueThing.php:9"

d=$(tree); processor IssueThing 'NoSeries|ThingNumberTaken' 'throw new ConflictHttpException($taken->getMessage(), $taken); // taken-conflict: a number taken at issue is the act'"'"'s' > "$d/api/src/Things/IssueThing.php"
out=$(run "$d"); check "a bare 409 whose line says why it is an act passes" $? 0 "$out" "OK — 2 catch"

d=$(tree); processor IssueThing ThingNumberTaken '// taken-conflict: a number taken at issue is the act'"'"'s
            throw new ConflictHttpException($taken->getMessage(), $taken);' > "$d/api/src/Things/IssueThing.php"
out=$(run "$d"); check "a reason on the line above passes" $? 0 "$out" "OK"

d=$(tree); processor IssueThing ThingNumberTaken 'throw new ConflictHttpException($taken->getMessage(), $taken); // taken-conflict:' > "$d/api/src/Things/IssueThing.php"
out=$(run "$d"); check "a reason left empty is no reason" $? 1 "$out" "IssueThing.php:9"

d=$(tree); out=$(FLOOR=2 run "$d"); check "fewer catches than the floor reds" $? 1 "$out" "under the floor of 2"

d=$(tree); rm -r "$d/api/src"
out=$(run "$d"); check "a missing api/src is refused, not skipped" $? 1 "$out" "found no"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
