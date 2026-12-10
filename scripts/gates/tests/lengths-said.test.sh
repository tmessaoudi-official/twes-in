#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/lengths-said.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# Three fields saying their length: in the template, through a member of the component, and in an inline template;
# fields that are not text, the descriptor form's own and a spec, none of which is counted.
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q
  mkdir -p "$d/web/src/app/units" "$d/web/src/app/shared/form"
  cat > "$d/web/src/app/units/units-page.html" <<'EOF'
<mat-form-field>
  <input matInput formControlName="name" data-testid="unit-name" />
  @if (lengthSaidOf(form.controls.name); as tooLong) {
    <mat-error>{{ tooLong.key | translate: tooLong.params }}</mat-error>
  }
</mat-form-field>
<mat-form-field>
  <input
    matInput
    [value]="code()"
  />
  @if (codeError(); as said) {
    <mat-error>{{ said.key | translate }}</mat-error>
  }
</mat-form-field>
<mat-form-field>
  <input matInput type="number" />
</mat-form-field>
<mat-form-field>
  <input matInput inputmode="decimal" />
</mat-form-field>
<mat-form-field>
  <input matInput type="tel" />
</mat-form-field>
EOF
  cat > "$d/web/src/app/units/units-page.ts" <<'EOF'
export class UnitsPage {
  protected readonly codeError = computed(
    () => lengthSaid(this.code(), 12) ?? null,
  );
}
EOF
  cat > "$d/web/src/app/units/unit-dialog.ts" <<'EOF'
@Component({
  template: `
    <mat-form-field>
      <textarea matInput [formControl]="value"></textarea>
      <mat-error>{{ valueTooLong() }}</mat-error>
    </mat-form-field>
  `,
})
export class UnitDialog {}
EOF
  printf '<mat-form-field><input matInput /></mat-form-field>\n' > "$d/web/src/app/shared/form/descriptor-form.html"
  printf 'const t = `<mat-form-field><input matInput /></mat-form-field>`;\n' > "$d/web/src/app/units/units-page.spec.ts"
  git -C "$d" add -A; echo "$d"
}
echo "lengths-said gate"
d=$(repo)
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "fields saying their length pass; not text, the descriptor form and a spec are not counted" $? 0 "$out" "ok — 3 fields typed by hand"
d=$(repo)
printf '<mat-form-field>\n  <input matInput formControlName="note" />\n</mat-form-field>\n' >> "$d/web/src/app/units/units-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a field saying no length is named with its line" $? 1 "$out" "web/src/app/units/units-page.html:26 is a field typed by hand that says no length"
d=$(repo)
printf '<!-- length-said: words searched for, never kept -->\n<mat-form-field>\n  <input matInput />\n</mat-form-field>\n' >> "$d/web/src/app/units/units-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a field saying why it has no length passes" $? 0 "$out" "ok — 4 fields typed by hand"
d=$(repo)
printf '<!-- length-said: -->\n<mat-form-field>\n  <input matInput />\n</mat-form-field>\n' >> "$d/web/src/app/units/units-page.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a marker giving no reason does not excuse" $? 1 "$out" "units-page.html:27 is a field typed by hand"
d=$(repo)
sed -i 's/lengthSaid(this.code(), 12)/this.refused()/' "$d/web/src/app/units/units-page.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a member that says no length does not excuse its field" $? 1 "$out" "units-page.html:8 is a field typed by hand"
d=$(repo)
sed -i 's/valueTooLong()/refusal()/' "$d/web/src/app/units/unit-dialog.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "an inline template's field is read" $? 1 "$out" "web/src/app/units/unit-dialog.ts:4 is a field typed by hand"
d=$(repo)
out=$(bash "$GATE" --root "$d" --floor 4 2>&1); check "fewer fields than the floor red rather than passing over nothing" $? 1 "$out" "3 fields typed by hand found, below the floor of 4"
d=$(repo); printf '<mat-form-field><input matInput /></mat-form-field>\n' > "$d/web/src/app/units/unstaged.html"
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a file outside the index is not read" $? 0 "$out" "ok — 3 fields typed by hand"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
