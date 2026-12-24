#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/empty-catches.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one, in prettier's layout: each empty catch saying why, the ways the sources write it.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/web/src/app/shared" "$d/web/src/app/api"
  cat > "$d/web/src/app/shared/kept.ts" <<'TS'
export class Kept {
  remember(storage: Storage): void {
    try {
      storage.setItem('twes.x', '1');
    } catch {
      // failure-kept: storage refused, the choice holds for this page.
    }
  }

  async words(parts: { open(name: string): Promise<void> }): Promise<void> {
    await parts.open('forms').catch(() => {
      // failure-kept: a read of words.
    });
    // failure-kept: a product that cannot be read shows none.
    const read = await fetch('/x').catch(() => null);
    void read;
  }

  said(feedback: { failure(key: string): void }): void {
    fetch('/y').catch(() => feedback.failure('x.not_kept'));
  }
}
TS
  echo 'export const generated = () => fetch("/z").catch(() => undefined);' > "$d/web/src/app/api/index.ts"
  echo 'it("drops", () => fetch("/z").catch(() => undefined));' > "$d/web/src/app/shared/kept.spec.ts"
  echo "$d"
}
source_file() { printf 'export function f(): void {\n%s\n}\n' "$2" > "$1"; }
run() { bash "$GATE" --root "$1" --floor 3 2>&1; }
echo "empty-catches gate"

d=$(tree); out=$(run "$d"); check "kept catches saying why in the body or above pass; a catch that says its failure is not empty" $? 0 "$out" "OK — 3 "

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  void fetch('/save', { method: 'PUT' }).catch(() => undefined);"
out=$(run "$d"); check "a write dropped with () => undefined is refused with its file and line" $? 1 "$out" "web/src/app/shared/save.ts:2"

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    localStorage.setItem('a', 'b');
  } catch (error) {
    // Nothing to do.
  }"
out=$(run "$d"); check "a block holding only a comment that says no why is refused" $? 1 "$out" "save.ts:4"

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    localStorage.setItem('a', 'b');
  } catch {}"
out=$(run "$d"); check "an empty block is refused" $? 1 "$out" "save.ts:4"

for given in "null" "[]" "false" "'0'" "{ enabled: false, countries: [] }" "new PageMemoryStorage()" "" "this.fallback"; do
  d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    return this.api.save();
  } catch {
    // It could not be kept.
    return${given:+ $given};
  }"
  out=$(run "$d"); check "a block handing back ${given:-nothing} is refused" $? 1 "$out" "save.ts:4"
done

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  return this.api.save().then(() => true).catch((error: unknown) => false);"
out=$(run "$d"); check "an arrow handing back a literal is refused" $? 1 "$out" "save.ts:2"

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  return this.api.save().then(
    () => true,
    () => false,
  );"
out=$(run "$d"); check "a then's second answer handing back a literal is refused" $? 1 "$out" "save.ts:2"

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    return this.api.words();
  } catch {
    // failure-kept: a read of words, said by its key.
    return null;
  }"
out=$(run "$d"); check "a block handing back a literal and saying why passes" $? 0 "$out" "OK — 4 "

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    return this.api.save();
  } catch (error) {
    return { ok: false, error: codeOf(error) };
  }"
out=$(run "$d"); check "a block handing back what the failure was is not dropping it" $? 0 "$out" "OK — 3 "

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    return this.api.save();
  } catch {
    return this.unread('forms');
  }"
out=$(run "$d"); check "a block handing on to the page's own method is not dropping it" $? 0 "$out" "OK — 3 "

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  try {
    return this.api.save();
  } catch {
    this.failed.set(true);
    return null;
  }"
out=$(run "$d"); check "a block marking the failure before it hands back is not dropping it" $? 0 "$out" "OK — 3 "

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  void fetch('/a').catch((error: unknown) => {});
  void fetch('/b').catch(() => void 0);"
out=$(run "$d"); check "a typed parameter and void 0 are read as empty, each refused" $? 1 "$out" "2 catch(es)"

d=$(tree); source_file "$d/web/src/app/shared/save.ts" "  // failure-kept: said far above.

  void fetch('/a').catch(() => undefined);"
out=$(run "$d"); check "a reason two lines above does not count" $? 1 "$out" "save.ts:4"

d=$(tree); out=$(bash "$GATE" --root "$d" --floor 4 2>&1); check "under the floor reds" $? 1 "$out" "under the floor of 4"

d=$(mktemp -d); out=$(bash "$GATE" --root "$d" 2>&1); check "a root with no web/src/app is refused" $? 1 "$out" "found no web/src/app"

echo "empty-catches tests: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
