#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/session-answers.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A file keeping session values with $2 catch blocks RequestState handles, in prettier's layout, then whatever $3 adds.
facade() {
  { printf "@Injectable({ providedIn: 'root' })\nexport class AFacade {\n  private readonly rowsSignal = sessionSignal<string[]>([]);\n"
    for ((i = 0; i < $2; i++)); do
      printf '  async read%d(): Promise<void> {\n    try {\n      await this.api.read();\n    } catch (error) {\n      this.state.fail(error);\n    }\n  }\n' "$i"
    done
    printf '%b}\n' "${3:-}"; } > "$1"
}
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x"
  facade "$d/web/src/app/x/a-facade.ts" 50
  git -C "$d" add -A; echo "$d"
}
WRITES='  async load(): Promise<void> {\n    try {\n      this.rowsSignal.set(await this.api.rows());\n    } catch (error) {\n      this.rowsSignal.set([]);\n    }\n  }\n'
SAYS='  async go(): Promise<void> {\n    try {\n      await this.api.go();\n    } catch {\n      this.feedback.failure('"'"'x.failed'"'"');\n    }\n  }\n'
echo "session-answers gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" 2>&1); check "catch blocks leaving the failure to RequestState pass" $? 0 "$out" "OK — 50 catch blocks in 1 files"
facade "$d/web/src/app/x/a-facade.ts" 50 "$WRITES"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a catch block writing a kept value is named with its line" $? 1 "$out" "x/a-facade.ts:357 writes or says"
facade "$d/web/src/app/x/a-facade.ts" 50 "$SAYS"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a catch block saying a failure is named too" $? 1 "$out" "x/a-facade.ts:357 writes or says"
facade "$d/web/src/app/x/a-facade.ts" 50 "${WRITES/this.rowsSignal.set(\[\]);/if (sessionLeft(error)) return;\\n      this.rowsSignal.set([]);}"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a block reading sessionLeft passes" $? 0 "$out" "OK — 51 catch blocks"
facade "$d/web/src/app/x/a-facade.ts" 50 "${SAYS/this.feedback/if (saidAlready(error)) return;\\n      this.feedback}"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a block reading saidAlready passes" $? 0 "$out" "OK"
facade "$d/web/src/app/x/a-facade.ts" 50 "${WRITES/    \} catch/    \/\/ session-left: a count drops it\\n    \} catch}"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a block saying why on the line above passes" $? 0 "$out" "OK"
facade "$d/web/src/app/x/a-facade.ts" 50 '  ping(): Promise<void> {\n    return this.api.ping().catch(() => this.rowsSignal.set([]));\n  }\n'; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a promise .catch( is no catch block" $? 0 "$out" "OK — 50 catch blocks"
HANDS='  async load(): Promise<void> {\n    try {\n      await this.api.rows();\n    } catch (error) {\n      this.fail(error);\n    }\n  }\n'
WRITER='  private fail(error: unknown): void {\n    this.rowsSignal.set([]);\n  }\n'
facade "$d/web/src/app/x/a-facade.ts" 50 "$HANDS$WRITER"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a catch block handing the failure to a method of its own that writes is named, with the method" $? 1 "$out" "x/a-facade.ts:357 writes or says a failure through this.fail()"
facade "$d/web/src/app/x/a-facade.ts" 50 "$HANDS${WRITER/this.rowsSignal/if (sessionLeft(error)) return;\\n    this.rowsSignal}"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a method of its own reading sessionLeft passes" $? 0 "$out" "OK"
facade "$d/web/src/app/x/a-facade.ts" 50 "$HANDS"'  private readonly fail = (error: unknown): void => {\n    this.feedback.failure(error);\n  };\n'; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a method kept as an arrow is followed too" $? 1 "$out" "through this.fail()"
facade "$d/web/src/app/x/a-facade.ts" 50 "$HANDS"'  private fail(error: unknown): void {\n    this.state.fail(error);\n  }\n'; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a method of its own that only hands the failure to RequestState passes" $? 0 "$out" "OK"
facade "$d/web/src/app/x/a-facade.ts" 50 "$HANDS"'  private fail(error: unknown): void {\n    this.state.fail(error);\n    this.keep(error);\n  }\n  private keep(error: unknown): void {\n    this.rowsSignal.set([]);\n  }\n'; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a write two methods down is the block's too" $? 1 "$out" "through this.keep()"
facade "$d/web/src/app/x/a-facade.ts" 50 '  async load(): Promise<void> {\n    try {\n      await this.api.rows();\n    } catch (error) {\n      this.reload(error);\n      this.rowsSignal.set([]);\n    }\n  }\n  private reload(error: unknown): void {\n    if (sessionLeft(error)) return;\n  }\n'; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a guard in a method the block calls beside its write excuses nothing" $? 1 "$out" "x/a-facade.ts:357 writes or says"
d=$(repo); facade "$d/web/src/app/x/b-page.ts" 0 "$WRITES"; sed -i 's/sessionSignal<string\[\]>(\[\])/signal<string[]>([])/' "$d/web/src/app/x/b-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a file keeping no session values is not read" $? 0 "$out" "OK — 50 catch blocks in 1 files"
d=$(repo); facade "$d/web/src/app/x/a-facade.spec.ts" 0 "$WRITES"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "a spec is not read" $? 0 "$out" "OK — 50 catch blocks in 1 files"
d=$(repo); facade "$d/web/src/app/x/a-facade.ts" 10; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" 2>&1); check "far fewer catch blocks than written reds rather than passing over nothing" $? 1 "$out" "no longer sees"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
