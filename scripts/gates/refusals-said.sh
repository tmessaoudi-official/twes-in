#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A refusal said only by a disabled button says nothing of what to change: « Livrer » greyed out on a time it could not
# read, the role's « Enregistrer » on an emptied name, the stock count's on a missing lot, and the label sheets put
# « 150 » copies back to 100 without a word. Every template whose matInput carries a rule (required, min, max, pattern)
# or whose button is disabled on a value being wrong (`[disabled]="!valid()"`, `invalid`, `!savable()`, `!…Ready()`)
# says the problem beside it: a `<mat-error>` in its field (shown once the field is left or a save is tried, the first
# wrong field focused: shared/form/reveal-invalid.ts), a line of its own just after the field (`role="alert"`,
# `text-error`), or `refusal-said: <where>` when it is said further on; or the file is listed below with its reason. A field
# the screen refuses without a form control is refused as a form's field is, its outline red: `[appRefused]` on the
# input and a `<mat-error>` (shared/form/refused-field.ts); `aria-invalid` set by hand, or a hint in red, left the
# platform's fields grey under their refusal. A sentence drawn under a control rather than in a `<mat-error>` (the small
# red line, `text-xs text-error`) is tied to it, `[appRefusalOf]` naming the control (shared/form/refused/said-of.ts), or
# says `refusal-tied: <why>` in a comment just before it: untied, a screen reader coming back to the field reads its name
# and not why it is wrong. Usage: refusals-said.sh [--root DIR]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
declare -A exempt=(
  # None today: a file listed here as [path]="why" is passed over, its reason said in the gate's answer.
)
mapfile -t files < <(cd "$root" && git ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
status=0
ruled=0
tied=0
for file in "${files[@]}"; do
  [[ -n "${exempt[$file]:-}" ]] && continue
  path="$root/$file"
  # Each matInput carrying a rule is answered beside it: a <mat-error> in its field, or a line just after the field.
  # A button disabled on a value being wrong is answered anywhere in its file (a dialog says it under the field).
  # shellcheck disable=SC2016 # the Perl program is single-quoted on purpose
  report=$(perl -0777 -ne '
    my ($ruled, @unsaid, @grey) = (0);
    my $said = qr/<mat-error|role="alert"|text-error|refusal-said: \S/;
    my $anywhere = $_ =~ $said;
    while (/<(?:input|textarea)\b[^>]*\bmatInput\b[^>]*>/g) {
      my ($element, $at, $start) = ($&, pos, $-[0]);
      next unless $element =~ /\s\[?(?:required|min|max|pattern)\]?(?:=|\s|\/?>)/;
      $ruled++;
      my $rest = substr($_, $at);
      my $close = index($rest, "</mat-form-field>");
      my $beside = substr($rest, 0, ($close < 0 ? 0 : $close) + 400);
      push @unsaid, 1 + (substr($_, 0, $start) =~ tr/\n//) unless $beside =~ $said;
    }
    # A field the screen refuses without a form control turns red as a form field does: appRefused, never aria-invalid
    # set by hand (the outline stayed grey) nor the refusal said as a hint in red.
    while (/<(?:input|textarea)\b[^>]*\bmatInput\b[^>]*\[attr\.aria-invalid\][^>]*>|<mat-hint\b[^>]*\btext-error\b/g) {
      $ruled++;
      push @grey, 1 + (substr($_, 0, $-[0]) =~ tr/\n//);
    }
    while (/\[disabled\]="[^"]*(?:!valid\(\)|\binvalid\b|!savable\(|![a-z][A-Za-z]*Ready\(\))[^"]*"/g) {
      my $at = pos;
      $ruled++;
      push @unsaid, 1 + (substr($_, 0, $at) =~ tr/\n//) unless $anywhere;
    }
    my ($tied, @loose) = (0);
    while (/<(?!mat-error\b)[a-z][\w-]*\s(?:[^>"]|"[^"]*")*>/g) {
      my ($element, $start) = ($&, $-[0]);
      next unless $element =~ /\sclass="([^"]*)"/;
      my %classes = map { $_ => 1 } split " ", $1;
      next unless $classes{"text-xs"} && $classes{"text-error"};
      $tied++;
      next if $element =~ /\[appRefusalOf\]=/ || substr($_, 0, $start) =~ /<!--(?:(?!-->).)*refusal-tied: \S(?:(?!-->).)*-->\s*$/s;
      push @loose, 1 + (substr($_, 0, $start) =~ tr/\n//);
    }
    print join(";", $ruled, join(" ", @unsaid), join(" ", @grey), $tied, join(" ", @loose));
  ' "$path")
  IFS=';' read -r found unsaid grey sentences loose <<<"$report"
  tied=$((tied + sentences))
  for line in $loose; do
    printf 'refusals-said: FAIL — %s:%d says why a control is refused and is tied to none: name the control in [appRefusalOf] (shared/form/refused/said-of.ts)\n' "$file" "$line"
    status=1
  done
  ((found == 0)) && continue
  ruled=$((ruled + 1))
  for line in $unsaid; do
    printf 'refusals-said: FAIL — %s:%d refuses a value without a word: say it under the field with <mat-error> (revealInvalid on save), or on a line of its own beside it\n' "$file" "$line"
    status=1
  done
  for line in $grey; do
    printf 'refusals-said: FAIL — %s:%d refuses a value and leaves its field grey: mark the input [appRefused] and say it in <mat-error> (shared/form/refused-field.ts), never aria-invalid by hand nor a hint in red\n' "$file" "$line"
    status=1
  done
done
# Fifteen files with a ruled field or a value-disabled button when this gate was written: far fewer means it went blind.
if ((ruled < 14)); then
  printf 'refusals-said: FAIL — %d files with a ruled field found, 14 at least expected: the scan no longer sees them\n' "$ruled"
  exit 1
fi
# Sixty-one sentences under a control when they were tied: far fewer means their marks changed and it reads none of them.
if ((tied < 50)); then
  printf 'refusals-said: FAIL — %d sentences under a control found, 50 at least expected: the scan no longer sees them\n' "$tied"
  exit 1
fi
((status)) && exit 1
printf 'refusals-said: OK — %d files with a ruled field say what they refuse (%d exempt with a reason), %d sentences tied to their control\n' "$ruled" "${#exempt[@]}" "$tied"
