#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/value-direction.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() { local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x"; echo "$d"; }
echo "value-direction gate"
d=$(repo); printf '<td class="truncate"><span class="twes-value" dir="auto">{{ row.name }}</span></td>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 0 --min-read 0 2>&1); check "a value in its own box passes" $? 0 "$out" "OK — 1 twes-value"
printf '<span class="grow truncate">{{ shape.name }}</span>\n' > "$d/web/src/app/x/b.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 0 --min-read 0 2>&1); check "a typed value cut by truncate is caught, by file and line" $? 1 "$out" "web/src/app/x/b.html:1 {{ shape.name }}"
d=$(repo); printf '<!-- value-direction: a label in the screen'"'"'s language -->\n<span class="truncate">{{ label() }}</span>\n<span class="truncate">{{ hint() }}</span><!-- value-direction: the screen'"'"'s words -->\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a cut text that says why, above or on its line, passes" $? 0 "$out" "OK"
printf '<!-- value-direction: a label -->\n<p>x</p>\n<span class="truncate">{{ shape.name }}</span>\n' > "$d/web/src/app/x/b.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a reason two lines up does not cover a cut value" $? 1 "$out" "b.html:3 {{ shape.name }}"
d=$(repo); printf '\n<span\n  class="block truncate"\n  data-testid="n"\n>{{\n  current.name\n}}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a tag and a value spread over lines are caught at the tag's line" $? 1 "$out" "a.html:2 {{ current.name }}"
d=$(repo); printf '<span class="truncate">{{ current()?.name ?? (%s | translate) }}</span>\n' "'company.choose'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value that falls back on a text is still a value" $? 1 "$out" "a.html:1"
d=$(repo); printf '<span class="truncate">{{ %s + company.role | translate }}</span>\n<span class="truncate">{{ %s | translate: { n: 2 } }}</span>\n' "'roles.'" "'x.y'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a text of the screen's own reads its way and passes" $? 0 "$out" "OK — 0 twes-value"
d=$(repo); printf '<p>{{ code | refusal: %s }}</p>\n<span class="truncate">{{ e | refusal: %s : { retry: 3 } }}</span>\n' "'x.errors'" "'y.errors'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a refusal said in the screen's own words is a screen text and passes" $? 0 "$out" "OK — 0 twes-value"
d=$(repo); printf '<p>{{ refusals }}</p>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value merely named like a refusal is still a value" $? 1 "$out" "a.html:1"
d=$(repo); printf '<span class="twes-value">{{ row.name }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a twes-value without dir=auto is caught" $? 1 "$out" "without dir=\"auto\""
d=$(repo); printf '<span class="twes-value" dir="ltr">{{ row.name }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a twes-value with a direction forced is caught too" $? 1 "$out" "a.html:1 <span>"
d=$(repo); printf "@Component({ template: \`<span class=\"truncate\">{{ chosen().label }}</span>\` })\nexport class A {}\n" > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "an inline template in a component is read too" $? 1 "$out" "web/src/app/x/a.ts:1 {{ chosen().label }}"
d=$(repo); printf '<span class="truncate">{{ row.name }}</span>\n' > "$d/web/src/app/x/a.spec.ts"; printf '<span class="twes-value" dir="auto">{{ a }}</span>\n' > "$d/web/src/app/x/b.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 0 --min-read 0 2>&1); check "specs are not read" $? 0 "$out" "OK — 1 twes-value"
d=$(repo); printf '<span class="truncate">Total {{ n }}</span>\n<span class="truncate-x">{{ n | amount: 3 }}</span>\n<span class="twes-value" dir="auto">{{ a }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 0 --min-read 0 2>&1); check "a text around a value and a class merely named like it are left alone" $? 0 "$out" "OK — 1 twes-value"
out=$(bash "$GATE" --root "$d" --min 2 --min-isolated 0 --min-read 0 2>&1); check "fewer than the floor is a failure, not a pass" $? 1 "$out" "fewer than the 2 expected"
d=$(repo); out=$(bash "$GATE" --root "$d" 2>&1); check "an empty tree is below the default floor" $? 1 "$out" "0 twes-value found"
d=$(repo); printf '<tr>\n  <td>{{ tax.name }}</td>\n</tr>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value standing alone outside a bdi is caught, by file and line" $? 1 "$out" "a.html:2 <td> {{ tax.name }}"
d=$(repo); printf '<td><bdi>{{ tax.name }}</bdi></td>\n<p dir="auto">{{ note }}</p>\n<span class="twes-value" dir="auto">{{ a }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 3 --min-read 0 2>&1); check "a value in a bdi, a dir=auto box or a twes-value is counted as reading its own way" $? 0 "$out" "and 3 value standing alone"
d=$(repo); printf '<span>{{ total | amount: 3 }}</span>\n<span>{{ due | day }}</span>\n<mat-icon>{{ action.icon }}</mat-icon>\n<kbd>{{ key }}</kbd>\n<span>{{ %s | translate }}</span>\n<span>Total {{ n }}</span>\n' "'a.b'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a figure, an icon, a key cap, a screen text and a value inside a sentence are left alone" $? 0 "$out" "OK — 0 twes-value and 0"
d=$(repo); printf '<span>{{ place.code }} · {{ place.name }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "two values with only a separator between them are caught too" $? 1 "$out" "a.html:1 <span> {{ place.code place.name }}"
d=$(repo); printf '<!-- value-direction: a count, which has no letter to turn -->\n<span>{{ n }}</span>\n@if (shown()) {\n  <p>{{ x }}</p>\n}\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value whose line says why, and only that one, is left alone" $? 1 "$out" "a.html:4 <p> {{ x }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<h1>
  @if (a()) {
    {{ row.name }}
  } @else {
    {{ 'x.new' | translate }}
  }
</h1>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value alone in an @if block is caught, whatever the other block says" $? 1 "$out" "a.html:3 <h1> {{ row.name }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<h1>
  @if (a(')') > 0 && b(c())) {
    {{ 'x.new' | translate }}
  } @else if (d) {
    · {{ row.name }}
  }
</h1>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value beside a separator in an @else if is caught, the condition's own brackets and signs read whole" $? 1 "$out" "a.html:5 <h1> {{ row.name }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<h1>
  @if (a()) {
    <bdi>{{ row.name }}</bdi>
  } @else {
    {{ 'x.new' | translate }}
  }
</h1>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 1 --min-read 0 2>&1); check "the same value in its own bdi passes" $? 0 "$out" "and 1 value standing alone"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<ng-template let-row>
  @switch (row.kind) {
    @case ('day') {
      {{ row.day | day }}
    }
    @default {
      {{ value }}
    }
  }
</ng-template>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value alone in an @default is caught, a figure in its @case is not" $? 1 "$out" "a.html:7 <ng-template> {{ value }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<button>
  <mat-icon aria-hidden="true">check</mat-icon>
  {{ view.name }}
</button>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value after another element is alone too" $? 1 "$out" "a.html:3 <button> {{ view.name }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<p>{{ a }}&nbsp;&middot; {{ b }}</p>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "an entity between two values is no text to read around them" $? 1 "$out" "a.html:1 <p> {{ a b }}"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<td>{{ row.actor ?? (key(row) | translate) }}</td>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value that falls back on a screen text is still a value" $? 1 "$out" "a.html:1 <td>"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<td>{{ a ? ('x.a' | translate: { n: f(n) }) : b ? '—' : ('x.b' | translate) }}{{ last ? '' : ' · ' }}</td>
@let label = 'x.do' | translate: action.params?.(row);
<button><mat-icon>add</mat-icon>{{ label }}</button>
<p>{{ row.due ? (row.due | day) : '—' }}</p>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "what only ever writes the screen's words, a figure or a mark is no value" $? 0 "$out" "OK"
d=$(repo); cat > "$d/web/src/app/x/a.html" <<'HTML'
<p>
  @if (a()) {
    <!-- value-direction: a text in the screen's language -->
    {{ sentence() }}
  } @else {
    {{ row.name }}
  }
</p>
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a reason above the value of one block does not cover the other" $? 1 "$out" "a.html:6 <p> {{ row.name }}"
d=$(repo); cat > "$d/web/src/app/x/a.ts" <<'HTML'
@Component({
  template: `
    <p>
      @if (a) {
        {{ named }}
      }
    </p>
  `,
})
export class A { b = c<D>(`{{ e }}`); }
HTML
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "an inline template's blocks are read, and nothing but its template" $? 1 "$out" "a.ts:5 <p> {{ named }}"
d=$(repo); printf '<span><bdi>{{ a }}</bdi></span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 2 --min-read 0 2>&1); check "fewer values reading their own way than the floor is a failure" $? 1 "$out" "1 value standing alone in its own box, fewer than the 2 expected"
d=$(repo); printf '<span>{{ row.change | percent: %s }}</span>\n' "'1.1-1'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "Angular's percent pipe is refused, by file and line" $? 1 "$out" "a.html:1 | percent"
d=$(repo); printf "const shown = new Intl.NumberFormat('fr', {\n  signDisplay: 'always',\n}).format(x);\n" > "$d/web/src/app/x/a.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a signDisplay is refused wherever it is" $? 1 "$out" "a.ts:2 signDisplay"
d=$(repo); printf '<p>Evolution <bdi>+{{ month.change }}</bdi></p>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a plus written before a value is a hand-built sign" $? 1 "$out" "a.html:1 +{{"
d=$(repo); printf '<p>Evolution <bdi>{{ change > 0 ? %s : %s }}{{ change }}</bdi></p>\n' "'+'" "''" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a plus built inside an interpolation is a hand-built sign" $? 1 "$out" "hand-built"
d=$(repo); printf '<p>Evolution <bdi dir="ltr">{{ month.change | signed: 1 }}</bdi></p>\n' > "$d/web/src/app/x/a.html"; printf "if (typed.startsWith('+')) return \`+\${code}\`;\nconst keys = { '+': zoomIn };\n" > "$d/web/src/app/x/b.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 1 2>&1); check "a signed figure in a left-to-right bdi passes, and a plus in code is no template" $? 0 "$out" "1 signed figure"
d=$(repo); printf '<p>Evolution <span>{{ month.change | signed: 1 }}</span></p>\n<p>Avant <bdi>{{ previous | signed: 1 }}</bdi></p>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); rc=$?; check "a signed figure outside a left-to-right bdi is refused" $rc 1 "$out" "2 signed figure"
check "  ... each by file and line" $rc 1 "$out" "a.html:2 <bdi>"
d=$(repo); printf '<span class="twes-value" dir="auto">{{ note.number }} · {{ note.issueDate | day }}</span>\n<span\n  class="twes-value"\n  dir="auto"\n>{{ a }}&nbsp;&middot;&nbsp;<b>{{ b }}</b></span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); rc=$?; check "a twes-value holding a joined value is refused, written either way" $rc 1 "$out" "a.html:2 <span>"
check "  ... the first one too" $rc 1 "$out" "a.html:1 <span>"
d=$(repo); printf '<span class="flex"><bdi>{{ note.number }}</bdi> · <bdi>{{ note.issueDate | day }}</bdi></span>\n<span class="twes-value" dir="auto">{{ a }}<span class="twes-value" dir="auto">{{ b }}</span></span> · <bdi>{{ c }}</bdi>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "each part in its own bdi, the separator outside its box, passes" $? 0 "$out" "OK"
d=$(repo); printf '<!-- value-direction: a calling code, which a phone number writes with its plus -->\n<span>+{{ code }}</span>\n<span>+{{ other }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a hand-built sign whose line says why, and only that one, is left alone" $? 1 "$out" "a.html:3 +{{"
d=$(repo); printf '<span class="twes-value" dir="auto">{{ a }}</span>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 1 --min-isolated 0 --min-read 2 2>&1); check "fewer interpolations read than the floor is a failure" $? 1 "$out" "1 interpolation read, fewer than the 2 expected"
d=$(repo); printf '<h1>\n  @if (order.number) {\n    {{ order.number }}\n  } @else {\n    {{ %s | translate }}\n  }\n</h1>\n' "'a.draft'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value alone in a branch of its box is caught, at the value's own line" $? 1 "$out" "a.html:3 <h1> {{ order.number }}"
d=$(repo); printf '<p>\n  <span>{{ %s | translate }}</span>\n  {{ vendor }}\n</p>\n' "'a.b'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value after a closing tag is caught" $? 1 "$out" "a.html:3 <p> {{ vendor }}"
d=$(repo); printf '<td>{{ row.number ?? (%s | translate) }}</td>\n<td>{{ taxes || (%s | translate) }}</td>\n' "'a.draft'" "'a.none'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value that falls back on a screen text is caught, whichever way it is written" $? 1 "$out" "a.html:2 <td>"
d=$(repo); printf '<bdi>\n  @if (x) {\n    <b>{{ row.name }}</b>\n  } @else {\n    {{ row.code }}\n  }\n</bdi>\n<p>{{ n | quantity }} · {{ r | rate }} · {{ s | fileSize }}</p>\n<li>{{ last ? %s : %s }}</li>\n' "''" "', '" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value under a bdi however deep, a figure of any kind and a separator are left alone" $? 0 "$out" "OK"
d=$(repo); printf '<ng-template let-row>{{ row.description }}</ng-template>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a value written straight into a cell is caught" $? 1 "$out" "a.html:1 <ng-template> {{ row.description }}"
d=$(repo); printf '<div>\n  <img src="a.png" alt="">\n  <!-- <b> {{ gone }} -->\n  <p>{{ count }} jours</p>\n  <!-- value-direction: a text of the screen -->\n  {{ label }}\n</div>\n' > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a tag that never closes, a comment, a sentence and a value whose line says why are left alone" $? 0 "$out" "OK"
d=$(repo); printf '<dt>{{ taxName(tax.code) ?? tax.code + %s + (tax.rate | rate) }}</dt>\n<td>{{ row.gone ? (%s | translate) : row.name }}</td>\n' "' '" "'a.gone'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); rc=$?; check "a name chosen beside a figure is caught" $rc 1 "$out" "a.html:1 <dt>"
check "  ... and one chosen beside a screen text" $rc 1 "$out" "a.html:2 <td>"
d=$(repo); printf '<td>{{ row.left === null ? (%s | translate) : (row.left | quantity) }}</td>\n<td>{{ (open() ? %s : %s) | translate }}</td>\n<td>{{ a() ? (%s | translate) : b?.c ? (row.on | day) : %s }}</td>\n' "'a.none'" "'a.close'" "'a.open'" "'a.b'" "'—'" > "$d/web/src/app/x/a.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --min 0 --min-isolated 0 --min-read 0 2>&1); check "a choice between screen texts, figures and signs of the template is left alone" $? 0 "$out" "OK"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
