#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What a person just did (saved, added, recorded, invited) is said by a toast through the Feedback port, never by a
# status line a screen keeps under its title: one voice, one place, and the
# line never lingers after the next edit. A role="status" element stays only where it names the page's own state,
# and each of those is listed below by its test id, so adding one is a decision, and one no status line carries any more
# leaves the list. Reads templates and inline component templates from the index, specs excluded; a floor three below the
# status lines found today. Usage: outcomes-as-toasts.sh [--root DIR] [--floor N] [--states "ID ID"]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=42
states=
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    --states) states=" $2 "; shift 2 ;;
    *) echo "outcomes-as-toasts: unknown argument $1" >&2; exit 2 ;;
  esac
done
# The page states: the session that ended, the sign-up or password-link request sent, and a password chosen, in place of its form, the slow request, an empty
# palette search, a list or a place's contents holding nothing or matching nothing (`list-status`, `stock-contents-status`,
# said in a region there before the answer, so it is heard), a record another person saved while it was being edited here, and a declared payment waiting for the
# operator's decision — that one is what the subscription IS until it is answered, days after the toast that said the
# declaration was recorded — and how much of the open record is unsaved, which is what the form IS until
# it is saved or discarded and the only thing on the page saying it was left half-filled.
# `stock-plan-unsaved` is that same count for a floor's plan, which does not go through `RecordBar`: there shapes
# are dragged rather than typed, every one waits for the one « Enregistrer », and nothing else on the screen says the
# plan was moved and not yet saved. `stock-plan-kept` is a plan this browser kept from an earlier visit, waiting to be
# taken up or let go: what the board IS until it is answered. `stock-repeat-summary` is what the repeat panel WILL
# create — a count, a run of codes, or the reason it cannot be made — which changes under the person's fingers as they
# type and is the state the panel IS before anything is created; what the repeat DID is a toast like every other outcome.
# `product-scan-loading`, `product-scan-found` and `product-scan-none` are the scan card's whole content — looking the
# code up, the product it names, or that none does: what the card IS, arriving after it opened, and never the outcome
# of something the person did there. `phone-loading`, `phone-ended`, `phone-pair-opening` and
# `phone-pair-status` are what a phone lent as a scanner IS, on the phone and in the computer's dialog: being linked,
# no longer linked, the link being made, waiting for the phone or connected to it.
# `placement-status` is how much of a delivery shared over several places is still unplaced: it changes under the
# person's fingers with every quantity typed and is what the rows ARE until they add up, while what saving did is a toast.
# `documents-preview-loading` and `documents-preview-message` are what a design's preview IS: the picture on its way, or
# why there is none (no invoice yet, invoices not readable, a failure); what saving the design did is a toast.
# `new-version` is that the page runs an older build than the server holds: true until the page is reloaded, whatever
# the person does meanwhile, and never the outcome of something they did.
# `stock-volume-missing` and `stock-volume-failed` say the stock map's volume cannot be shown here, which stays true for as long
# as the volume is open, and the plan beside it shows the same floor.
# `stock-map-found` (and `stock-map-note`, a delivery note's lines looked for together) is what the map's search found — where the product is, on which floors, what lies undrawn — and
# what the board IS while the search stands, read again when stock moves; choosing the product was the person's act,
# and its outcome is the plan lit, not a moment to toast.
# `phone-photo-sending` is a photo on its way from the phone, what the phone IS until the answer; that it went is a toast.
# `stop-mail-done` is what the public stop page shows in place of its form once the link has stopped the mail, as
# `reset-done` does for a password chosen: there is no form left to say it under.
# `list-loading` is what a list IS until its first answer arrives, said in place of « vide », which a shop owner reads as
# lost data; it is never the outcome of something the person did there.
# `statement-loading` is the same of a customer's statement, whose former customer's figures are gone from the screen.
# `erasure-banner` is that an erasure of the company's data can still be undone: true on every page until it is undone or
# its 24 hours end, whoever made it and whatever the owner does meanwhile; that it was made or undone is a toast.
# `support-banner` is that the owner let support read the company until a given time: true on every page until that time or
# until the owner closes it, for the operator reading and for the members alike; opening or closing it is a toast.
# `demo-banner` is that the session is the demo's: a made-up company whose mail never leaves and whose documents have no
# fiscal value, true on every page until the visitor signs out.
# `passkeys-moved-banner` is that the account holds a passkey made for an address the installation has left, which no
# longer works: true on every page until the person removes it.
# `erasure-waiting` is the same state seen from « Effacer des données », said where the next erasure would be chosen.
# `list-selection-count` is how many rows a list holds selected, changing with every box ticked: a state of the page that
# the next action will act on, never the outcome of one.
# `document-taxes-stamp-status` holds which chosen charges the figures as typed leave out and why: a stamp the credit note
# completing the invoice gives back, a withholding under its threshold; true until the lines change again, and never the
# outcome of a save.
# `product-price-review` is that a delivery moved the product's cost and its price waits to be looked at: true, on every
# visit, until the price is adjusted or kept; what was then decided is a toast.
# `import-waiting` is a file sent to the worker, waiting its turn or being imported: what the import screen IS until
# the job ends, which then says its outcome as every other does.
# `legal-published-since` is `record-changed` for a legal text, whose history has versions and no fields to choose between:
# another operator published one while this was being written, true until it is taken or this one goes before it.
# `account-email-waiting` is an address asked for that waits for its code: true on every visit until it is confirmed, taken
# back or run out; the code sent and what became of it are toasts.
# `*-changes` is the record bar's count of what is typed and not saved, its test id bound from the page's own prefix
# (`testId() + '-changes'`): a bound id is read by its fixed end.
page_states=' document-taxes-stamp-status list-loading statement-loading list-status stock-contents-status phone-photo-sending stop-mail-done new-version login-expired signup-sent forgot-sent reset-done activity-slow command-empty record-changed *-changes stock-plan-unsaved stock-plan-kept stock-repeat-summary subscription-waiting product-scan-loading product-scan-found product-scan-none phone-loading phone-ended phone-pair-opening phone-pair-status placement-status documents-preview-loading documents-preview-message stock-map-found stock-map-note stock-volume-missing stock-volume-failed erasure-banner support-banner demo-banner passkeys-moved-banner erasure-waiting list-selection-count product-price-review import-waiting legal-published-since account-email-waiting '
[[ -n "$states" ]] && page_states=$states
mapfile -t files < <(git -C "$root" ls-files -- 'web/src/app/*.html' 'web/src/app/*.ts' | grep -v '\.spec\.ts$')
result=$(cd "$root" && perl -0777 -ne '
  while (/<[a-z][\w-]*\b[^>]*?\brole="status"[^>]*>/sg) {
    my ($tag, $at) = ($&, $-[0]);
    my $line = 1 + (substr($_, 0, $at) =~ tr/\n//);
    my $id = $tag =~ /\bdata-testid="([^"]+)"/ ? $1
      : $tag =~ /\[attr\.data-testid\]="[^"]*'"'"'(-[a-z0-9-]+)'"'"'"/ ? "*$1"
      : "(no test id)";
    print "STATUS $ARGV:$line $id\n";
  }
' "${files[@]}" /dev/null)
checked=0; wrong=(); carried=" "
while IFS= read -r entry; do
  [[ -z "$entry" ]] && continue
  checked=$((checked + 1))
  id=${entry##* }
  carried+="$id "
  [[ "$page_states" == *" $id "* ]] || wrong+=("$entry")
done < <(sed -n 's/^STATUS //p' <<<"$result")
if ((checked < floor)); then
  printf 'outcomes-as-toasts: FAIL — read %d status line(s), below the floor of %d: the search reads less than it should\n' "$checked" "$floor"
  exit 1
fi
unused=()
read -ra allowed <<<"$page_states"  # never split by the shell itself: `*-changes` is an id, not a pattern of files
for id in "${allowed[@]}"; do [[ "$carried" == *" $id "* ]] || unused+=("$id"); done
if ((${#unused[@]})); then
  printf 'outcomes-as-toasts: FAIL — %d page state(s) this gate lists that no status line carries (take the id and its reason out):\n' "${#unused[@]}"
  printf '  %s\n' "${unused[@]}"
  exit 1
fi
if ((${#wrong[@]})); then
  printf 'outcomes-as-toasts: FAIL — %d status line(s) that are not a page state (fix: feedback.success(key) from the component, or list a real page state in this gate):\n' "${#wrong[@]}"
  printf '  %s\n' "${wrong[@]}"
  exit 1
fi
printf 'outcomes-as-toasts: OK — %d status lines, all page states\n' "$checked"
