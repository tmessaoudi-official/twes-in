#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/permission-labels.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

# A tree holding one permission class and the two translation files, with whatever labels the case wants.
# The language catalogue the gate reads its languages from: each tag given, spoken by the interface.
speaks() {
  local d=$1 tag sep=''; shift
  mkdir -p "$d/web/src/app/shared/i18n"
  { printf '{"default": "fr", "languages": ['; for tag in "$@"; do printf '%s{"tag": "%s", "interface": true}' "$sep" "$tag"; sep=', '; done; printf ']}\n'; } \
    > "$d/web/src/app/shared/i18n/languages.json"
}
repo() {
  local d; d=$(mktemp -d); git -C "$d" init -q
  mkdir -p "$d/api/src/Module/Shop/Infrastructure/Module" "$d/web/public/i18n" \
    "$d/api/src/ModuleRegistry/Infrastructure/Permission"
  cat > "$d/api/src/ModuleRegistry/Infrastructure/Permission/DeclaredPermissions.php" <<'PHP'
<?php
final readonly class DeclaredPermissions implements KnownPermissions
{
    private const array UNMODULED = [
        'members' => [MemberPermission::READ],
    ];
}
PHP
  cat > "$d/api/src/Module/Shop/Infrastructure/Module/ShopModule.php" <<'PHP'
<?php
final readonly class ShopModule implements DeclaresModule
{
    public function manifest(): ModuleManifest
    {
        return new ModuleManifest(self::KEY, 'modules.shop', [], [ShopPermission::READ]);
    }
}
PHP
  cat > "$d/api/src/Module/Shop/ShopPermission.php" <<'PHP'
<?php
final class ShopPermission
{
    public const string READ = 'shop.read';
    public const string WRITE = 'shop.write';
    public const string PLATFORM = 'platform.shop.audit';
}
PHP
  speaks "$d" fr en
  echo "$d"
}
labels() { printf '%s\n' "$2" > "$1/web/public/i18n/fr.json"; printf '%s\n' "$3" > "$1/web/public/i18n/en.json"; }

# A whole translation file: the module heading, the unmoduled group heading, and the two permission labels. Every
# case starts from this and withholds exactly the one thing it is about, so a red names that thing and nothing else.
HEAD_MOD='"modules":{"shop":"Shop"}'
HEAD_GRP='"groups":{"members":"Team"}'
SHOP='"shop":{"read":"a","write":"b"}'
BOTH='{'"$HEAD_MOD"',"permissions":{'"$HEAD_GRP"','"$SHOP"'}}'

echo "permission-labels gate"

d=$(repo); labels "$d" "$BOTH" "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "every permission labelled in every language the interface speaks passes" $? 0 "$out" "OK — 2 permissions"
check "a platform permission is not wanted, so it is not counted" 0 0 "$out" "OK — 2 permissions"

d=$(repo); labels "$d" "$BOTH" '{'"$HEAD_MOD"',"permissions":{'"$HEAD_GRP"',"shop":{"read":"a"}}}'; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a label missing in one language only is caught, and names the language" $? 1 "$out" "en: permissions.shop.write"

d=$(repo); labels "$d" '{'"$HEAD_MOD"',"permissions":{'"$HEAD_GRP"',"shop":{"read":"a","write":"   "}}}' "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a blank label is not a label" $? 1 "$out" "fr: permissions.shop.write"

d=$(repo); labels "$d" '{'"$HEAD_MOD"',"permissions":{'"$HEAD_GRP"',"shop":"a"}}' "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a string where the nesting expects an object is caught, not crashed on" $? 1 "$out" "fr: permissions.shop.read"

# A group's HEADING is the line above the labels, and the matrix draws it the same way. The permission labels can
# all be present while the heading over them is a raw dotted key — which is how `modules.invoices` and
# `modules.expenses` shipped unlabelled under a green gate (row 104, found at the end-of-goal review).
d=$(repo); labels "$d" '{"permissions":{'"$HEAD_GRP"','"$SHOP"'}}' "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a module group heading with no label is caught" $? 1 "$out" "fr: modules.shop"

d=$(repo); labels "$d" "$BOTH" '{"modules":{"shop":"  "},"permissions":{'"$HEAD_GRP"','"$SHOP"'}}'; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a blank heading is not a heading" $? 1 "$out" "en: modules.shop"

# The three groups the screen shows that belong to no module are keyed permissions.groups.<key> by the collector.
d=$(repo); labels "$d" "$BOTH" "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "the headings are counted in the report, so a silent zero is visible" $? 0 "$out" "headings"

# Same shape as the permission floor: a manifest pattern that stops matching must red, not compare nothing.
d=$(repo); labels "$d" "$BOTH" "$BOTH"; rm -f "$d/api/src/ModuleRegistry/Infrastructure/Permission/DeclaredPermissions.php"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "the unmoduled groups' own source going missing reds, rather than dropping three headings quietly" $? 1 "$out" "DeclaredPermissions.php is missing"

# However many headings the modules give: each source is held to its own, as a count grown past it hides one.
d=$(repo); labels "$d" "$BOTH" "$BOTH"; sed -i "s/'members' =>/self::MEMBERS =>/" "$d/api/src/ModuleRegistry/Infrastructure/Permission/DeclaredPermissions.php"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=1 bash "$GATE" --root "$d" 2>&1)
check "an unmoduled group written in a way the gate does not read reds, whatever the modules give" $? 1 "$out" "read 0 of the 1 groups"

d=$(repo); labels "$d" "$BOTH" "$BOTH"; mkdir -p "$d/api/src/Module/Till/Infrastructure/Module"
printf '<?php\nreturn new ModuleManifest(self::KEY, self::LABEL, [], []);\n' > "$d/api/src/Module/Till/Infrastructure/Module/TillModule.php"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=1 bash "$GATE" --root "$d" 2>&1)
check "a manifest whose heading is not read is named" $? 1 "$out" "Till/Infrastructure/Module/TillModule.php"

d=$(repo); labels "$d" "$BOTH" "$BOTH"; rm -rf "$d/api/src/Module/Shop/Infrastructure"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "no module manifest at all reds rather than passing over nothing" $? 1 "$out" "module manifest"

# The floor is what stops a broken discovery pattern comparing two empty sets and reading as a pass.
d=$(repo); labels "$d" "$BOTH" "$BOTH"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=99 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "fewer permissions than the floor reds rather than passing over nothing" $? 1 "$out" "below the floor"

d=$(mktemp -d); git -C "$d" init -q
out=$(bash "$GATE" --root "$d" 2>&1)
check "a tree with no permission class at all reds, rather than passing" $? 1 "$out" "found no *Permission.php"


# The languages labelled are the catalogue's, so switching one on asks for its labels.
d=$(repo); labels "$d" "$BOTH" "$BOTH"; speaks "$d" fr en ar; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a language the catalogue switches on without its labels reds" $? 1 "$out" "ar: permissions."
d=$(repo); labels "$d" "$BOTH" "$BOTH"; rm "$d/web/src/app/shared/i18n/languages.json"; git -C "$d" add -A
out=$(PERMISSION_LABELS_FLOOR=2 PERMISSION_GROUPS_FLOOR=2 bash "$GATE" --root "$d" 2>&1)
check "a tree without the language catalogue reds rather than checking no language" $? 1 "$out" "no language catalogue"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
