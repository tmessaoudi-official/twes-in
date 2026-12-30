#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/one-page-per-case.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one, as prettier lays it out: one spec opening its page once per case, one case opening
# it twice through the spec's own helper.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/web/src/app/things" "$d/web/src/app/others"
  cat > "$d/web/src/app/things/things-page.spec.ts" <<'TS'
describe('ThingsPage', () => {
  let fixture: ComponentFixture<ThingsPage>;

  async function open(id: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(ThingsPage);
    await fixture.whenStable();
  }

  it('shows the thing', async () => {
    await open('t1');
    expect(q('title')).not.toBeNull();
  });

  it.each(['t1', 't2'])('shows %s on its own page', async (id) => {
    await open(id);
    expect(q('title')).not.toBeNull();
  });

  it('says ")" and open("x") in its words without opening anything', async () => {
    await open('t1');
    // open('t2') is only a comment
    expect(q('title')?.textContent).toBe(')');
  });

  it('offers no delete to a reader, then one to a writer', async () => {
    await open('t1');
    fixture.destroy();
    await open('t1');
    expect(q('delete')).not.toBeNull();
  });
});
TS
  cat > "$d/web/src/app/others/others-page.spec.ts" <<'TS'
describe('OthersPage', () => {
  const render = async (): Promise<ComponentFixture<OthersPage>> => {
    const made = TestBed.createComponent(OthersPage);
    await made.whenStable();
    return made;
  };

  it('remembers what was typed when the page is opened again', async () => {
    // two-pages: what is remembered is read by a second page
    await render();
    await render();
  });
});
TS
  echo "$d"
}
run() { bash "$GATE" --root "$1" --ceiling "${2:-1}" --floor "${3:-1}" 2>&1; }
echo "one-page-per-case gate"

d=$(tree); out=$(run "$d"); check "as many cases opening their page twice as the ceiling passes" $? 0 "$out" "OK — 2 spec files read, 1 cases still open their page more than once"

d=$(tree); out=$(run "$d" 0); check "at a ceiling of 0, a case opening its page twice through its helper is refused with its file and line" $? 1 "$out" "web/src/app/things/things-page.spec.ts:25 renders its page 2 times"

d=$(tree); cat >> "$d/web/src/app/others/others-page.spec.ts" <<'TS'
it('draws two codes', () => {
  const first = TestBed.createComponent(OthersPage);
  const second = TestBed.createComponent(OthersPage);
  expect(first).not.toBe(second);
});
TS
out=$(run "$d"); check "one more case rendering twice through TestBed itself is refused" $? 1 "$out" "over the ceiling of 1"
check "  and named with its file and line" 1 1 "$out" "web/src/app/others/others-page.spec.ts:14 renders its page 2 times"

# A helper is read past the braces of its own parameters and return type, and through another helper.
d=$(tree); cat >> "$d/web/src/app/others/others-page.spec.ts" <<'TS'
function opened(options = {}): { made: unknown } {
  return { made: TestBed.createComponent(OthersPage), ...options };
}
async function signedIn(as: { name: string } = { name: 'a' }): Promise<{ made: unknown }> {
  return opened({ as });
}
function later() {
  let opened = () => undefined;
  return { go: () => opened() };
}
it('opens none through a name of its own', () => {
  later();
  later();
});
it('opens it twice through a default', () => {
  opened();
  opened({ wide: true });
});
it('opens it twice through a helper of a helper', async () => {
  await signedIn();
  await signedIn();
});
TS
out=$(run "$d"); check "a helper whose parameters hold braces is read" $? 1 "$out" "others-page.spec.ts:28 renders its page 2 times"
[[ "$out" != *"others-page.spec.ts:24 "* ]]; check "  not a name a helper declares itself" $? 0 "$out" ""
check "  and one opening the page through another" 1 1 "$out" "others-page.spec.ts:32 renders its page 2 times"

# Two groups of cases may each name their helper the same: the one that opens a page is read whichever comes last.
d=$(tree); cat >> "$d/web/src/app/others/others-page.spec.ts" <<'TS'
describe('drawn', () => {
  function shown() {
    TestBed.createComponent(OthersPage);
  }
  it('opens it twice through a name another group has too', () => {
    shown();
    shown();
  });
});
describe('told', () => {
  function shown() {
    return 'nothing drawn';
  }
});
TS
at=$(grep -n 'a name another group has too' "$d/web/src/app/others/others-page.spec.ts" | cut -d: -f1)
out=$(run "$d"); check "a helper of a name declared twice in the file is read in each" $? 1 "$out" "others-page.spec.ts:$at renders its page 2 times"

d=$(tree); python3 -I - "$d/web/src/app/things/things-page.spec.ts" <<'PY'
import sys
p = sys.argv[1]; s = open(p).read()
s = s.replace("    fixture.destroy();\n    await open('t1');\n", '')
open(p, 'w').write(s)
PY
out=$(run "$d"); check "a case split to one page asks the ceiling to come down" $? 1 "$out" "lower the ceiling in scripts/gates/one-page-per-case.sh to 0"

d=$(tree); sed -i 's#    // two-pages: what is remembered is read by a second page##' "$d/web/src/app/others/others-page.spec.ts"
out=$(run "$d"); check "without its reason, a case opening two pages by design is counted" $? 1 "$out" "others-page.spec.ts:8 renders its page 2 times"

d=$(tree); sed -i 's#// two-pages: what is remembered is read by a second page#// two-pages:#' "$d/web/src/app/others/others-page.spec.ts"
out=$(run "$d"); check "a reason left empty excuses nothing" $? 1 "$out" "over the ceiling of 1"

d=$(tree); out=$(run "$d" 1 3); check "fewer spec files than the floor reds a gate gone blind" $? 1 "$out" "fewer than the floor of 3"

d=$(tree); rm -rf "$d/web/src/app"; out=$(run "$d"); check "no web/src/app reds" $? 1 "$out" "found no web/src/app"

echo "one-page-per-case: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
