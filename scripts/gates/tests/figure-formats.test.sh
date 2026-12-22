#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/figure-formats.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
tree() { local d; d=$(mktemp -d); mkdir -p "$d/web/src/app/shared/i18n" "$d/web/src/app/x"; echo "$d"; }
echo "figure-formats gate"
d=$(tree); printf '<td>{{ row.total | amount: 3 }}</td>\n<td>{{ row.rate | rate }}</td>\n<td>{{ row.size | fileSize }}</td>\n<p>Remise de 10 %%</p>\n' > "$d/web/src/app/x/a.html"
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "figures through the pipes pass, and a percentage in words" $? 0 "$out" "OK — 3 figure"
out=$(bash "$GATE" --root "$d" --floor 4 2>&1); check "fewer than the floor is a failure, not a pass" $? 1 "$out" "fewer than the 4 expected"
d=$(tree); printf '<td>\n  {{ row.rate }}&nbsp;%%\n</td>\n<td>{{ row.rate }} %%</td>\n' > "$d/web/src/app/x/a.html"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "a percent sign after a value is refused, by file and line" $rc 1 "$out" "a.html:2 a percent sign"
check "  ... however its space is written" $rc 1 "$out" "a.html:4 a percent sign"
d=$(tree); printf 'const a = `${tax.code} ${rate}\\u00a0%%`;\n' > "$d/web/src/app/x/a.ts"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "one built in code is refused too" $? 1 "$out" "a.ts:1 a percent sign"
d=$(tree); printf '<span>{{ file.size }} KB</span>\n<span><bdi>{{ mega }}</bdi> Mo</span>\n' > "$d/web/src/app/x/a.html"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "a file size written by hand is refused" $rc 1 "$out" "a.html:1 a size"
check "  ... in any language's unit" $rc 1 "$out" "a.html:2 a size"
d=$(tree); printf "const plain = (v: string) => v.replace(/\\\\.?0+\$/, '');\nconst shown = v.replace('.', ',');\n" > "$d/web/src/app/x/a.ts"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "zeros cut by hand are refused" $rc 1 "$out" "a.ts:1 zeros cut"
check "a decimal comma written by hand is refused" $rc 1 "$out" "a.ts:2 a decimal comma"
cp "$d/web/src/app/x/a.ts" "$d/web/src/app/shared/i18n/format.ts"; mv "$d/web/src/app/x/a.ts" "$d/web/src/app/x/a.spec.ts"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); check "the file the ways are written in, and a spec, are not read" $? 0 "$out" "OK"
d=$(tree); printf '<dd>{{ from | day }} → {{ to | day }}</dd>\n<li><bdi>{{ a }}</bdi> → <bdi>{{ b }}</bdi></li>\n<a>{{ label }} →</a>\n' > "$d/web/src/app/x/a.html"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "an arrow between two values is refused" $rc 1 "$out" "a.html:1 an arrow"
check "  ... each in its own box or not, and an arrow ending a line is not one" $rc 1 "$out" "2 figure written by hand"
d=$(tree); printf "const today = new Date().toISOString().slice(0, 10);\nconst before = date.toISOString().slice(0, 10);\n" > "$d/web/src/app/x/a.ts"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "Greenwich's day taken for today is refused" $rc 1 "$out" "a.ts:1 Greenwich"
check "  ... a day computed from another is not" $rc 1 "$out" "1 figure written by hand"
d=$(tree); printf "// figure-kept: compared, never shown\nconst same = a.replace(/0+\$/, '') === b;\nconst other = a.replace(/0+\$/, '');\n" > "$d/web/src/app/x/a.ts"
out=$(bash "$GATE" --root "$d" --floor 0 2>&1); rc=$?; check "a line saying why keeps its own" $rc 1 "$out" "a.ts:3 zeros cut"
check "  ... and no other" $rc 1 "$out" "1 figure written by hand"
d=$(mktemp -d); out=$(bash "$GATE" --root "$d" 2>&1); check "no web sources at all is a failure" $? 1 "$out" "found no web/src/app"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
