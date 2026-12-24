#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/read-retry.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
repo() { local d; d=$(mktemp -d); git -C "$d" init -q; mkdir -p "$d/web/src/app/x" "$d/web/src/app/shared/feedback"; echo "$d"; }
echo "read-retry gate"
d=$(repo)
printf '<app-read-failed\n  testId="a-error"\n  retryTestId="a-retry"\n  (retry)="readAgain()"\n>\n  {{ x }}\n</app-read-failed>\n' > "$d/web/src/app/x/a.html"
printf '<p>no</p>\n<!-- read-retry: the form above sends the words again -->\n' > "$d/web/src/app/x/b.html"
printf "template: \`<button>{{ 'feedback.retry' | translate }}</button>\`\n" > "$d/web/src/app/shared/feedback/read-failed.ts"
git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a failed line through the shared one and a marker with its reason pass" $? 0 "$out" "OK — 1 lines read again through app-read-failed, 1 say why not"
printf '<app-read-failed testId="c-error" retryTestId="c-retry">{{ x }}</app-read-failed>\n' > "$d/web/src/app/x/c.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a shared line with no (retry) is named" $? 1 "$out" "x/c.html:1"
printf '<app-read-failed testId="c-error" retryTestId="c-retry" [retryable]="readFailed()" (retry)="again()">{{ x }}</app-read-failed>\n' > "$d/web/src/app/x/c.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a (retry) after another binding counts" $? 0 "$out" "OK — 2 "
printf '<p role="alert">x</p>\n<button mat-button (click)="again()">\n  {{ '"'"'feedback.retry'"'"' | translate }}\n</button>\n' > "$d/web/src/app/x/e.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a page's own « Réessayer » outside the shared line is named" $? 1 "$out" "x/e.html:3"
rm "$d/web/src/app/x/e.html"; git -C "$d" add -A
printf '<!-- read-retry: -->\n' > "$d/web/src/app/x/f.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a marker giving no reason is named" $? 1 "$out" "x/f.html:1"
rm "$d/web/src/app/x/f.html"; git -C "$d" add -A
printf '<!--\n  read-retry: the reason\n  runs onto a second line\n-->\n' > "$d/web/src/app/x/g.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a marker whose reason runs over lines counts" $? 0 "$out" "2 say why not"
printf '<!-- read-retry:\n\n-->\n' > "$d/web/src/app/x/g.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a marker over lines with no reason is named" $? 1 "$out" "x/g.html:1"
rm "$d/web/src/app/x/g.html"; git -C "$d" add -A
printf '<p role="alert" class="text-error" data-testid="devices-unreachable">\n  {{ x }}\n</p>\n' > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a line of its own saying what could not be read, with no way to read it again, is named" $? 1 "$out" "x/h.html:1"
printf '<p\n  data-testid="vendor-unread"\n  role="alert"\n>\n  {{ x }}\n</p>\n<button (click)="reread()">y</button>\n' > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "one with its own words to read again beside it passes" $? 0 "$out" "OK"
printf '<!-- read-retry: the form sends it again -->\n<p role="alert" data-testid="photo-unreadable">\n  {{ x }}\n</p>\n' > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "one saying why it offers no retry passes" $? 0 "$out" "OK"
rm "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "fewer shared lines than the floor reds" $? 1 "$out" "floor"
printf '<app-read-failed testId="s-error" retryTestId="s-retry" (retry)="x()">y</app-read-failed>\n' > "$d/web/src/app/x/s.spec.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a spec's host is not counted" $? 0 "$out" "OK — 2 "
rm "$d/web/src/app/x/s.spec.ts"
fixed="{{ 'x.unread' | translate }}"
printf '<app-read-failed testId="h-error" retryTestId="h-retry" (retry)="again()">\n  %s\n</app-read-failed>\n' "$fixed" > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 1 2>&1); check "a fixed sentence that hands no failure is named" $? 1 "$out" "x/h.html:1 says a fixed sentence"
printf '<app-read-failed testId="h-error" retryTestId="h-retry" [failure]="failure()" (retry)="again()">\n  %s\n</app-read-failed>\n' "$fixed" > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a fixed sentence handing its failure passes" $? 0 "$out" "OK — 3 "
printf '<app-read-failed testId="h-error" retryTestId="h-retry" (retry)="again()">\n  {{ error() | refusal: '"'x.errors'"' }}\n</app-read-failed>\n' > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "words read from the refusal need no failure beside them" $? 0 "$out" "OK — 3 "
printf '<app-read-failed testId="h-error" retryTestId="h-retry" (retry)="again()">\n  %s {{ code | refusal: '"'x.errors'"' }}\n</app-read-failed>\n' "$fixed" > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a sentence with the refusal after it needs no failure" $? 0 "$out" "OK — 3 "
printf '<app-read-failed testId="h-error" retryTestId="h-retry" (retry)="again()">\n  <!-- read-failure: the browser refused, no answer to name -->\n  %s\n</app-read-failed>\n' "$fixed" > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a fixed sentence saying why it names no answer passes" $? 0 "$out" "OK — 3 "
printf '<app-read-failed testId="h-error" retryTestId="h-retry" (retry)="again()">\n  <!-- read-failure: -->\n  %s\n</app-read-failed>\n' "$fixed" > "$d/web/src/app/x/h.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 3 2>&1); check "a read-failure marker with no reason is named" $? 1 "$out" "x/h.html:1 says a fixed sentence"
rm "$d/web/src/app/x/h.html"
printf '<p>one</p>\n<app-data-list\n  [failed]="failed()"\n  (retry)="again()"\n/>\n' > "$d/web/src/app/x/l.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a list told it failed by its page's own mark, with no failure, is named" $? 1 "$out" "x/l.html:2 a list says"
printf '<app-data-list [failed]="failed()" [failure]="failure()" (retry)="again()" />\n' > "$d/web/src/app/x/l.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a list handing its failure passes" $? 0 "$out" "OK — 2 "
printf '<app-data-list [failed]="facade.readFailed()" (retry)="again()" />\n' > "$d/web/src/app/x/l.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a list whose page says its facade's error passes" $? 0 "$out" "OK — 2 "
printf '<!-- read-failure: the line above names it -->\n<app-data-list [failed]="failed()" (retry)="again()" />\n' > "$d/web/src/app/x/l.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a list saying why it hands none passes" $? 0 "$out" "OK — 2 "
printf '<!-- read-failure: -->\n<app-data-list [failed]="failed()" (retry)="again()" />\n' > "$d/web/src/app/x/l.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a list whose reason is empty is named" $? 1 "$out" "x/l.html:2 a list says"
rm "$d/web/src/app/x/l.html"
printf '<button [appLabel]="%s">\n  %s\n</button>\n' "'feedback.retry_panel' | translate" "{{ 'feedback.retry' | translate }}" > "$d/web/src/app/x/p.html"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "a home panel drawing its own button is named" $? 1 "$out" "x/p.html:2 draws its own"
mv "$d/web/src/app/x/p.html" "$d/web/src/app/shared/feedback/panel-failed.ts"; git -C "$d" add -A
out=$(bash "$GATE" --root "$d" --floor 2 2>&1); check "the panels' shared line draws it" $? 0 "$out" "OK — 2 "
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
