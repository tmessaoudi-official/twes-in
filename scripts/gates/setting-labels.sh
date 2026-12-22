#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every setting a company may set, every chain heading its settings page draws a section under, and every whole-number
# platform setting, which the operators' page draws by its declared label, has a label a person can read, in both
# languages (docs/SPEC.md § 3 Settings).
#
# The same drift `permission-labels.sh` guards one layer over: the settings catalogue is COLLECTED from every
# `DeclaresSettings` service, so declaring a setting is one `yield` and nothing warns that the settings page will
# then draw a raw dotted string where a sentence belongs. The keys live in the API's declarations; what a person
# reads lives in the SPA's own translations, as every other SPA string does. This ties the two together.
#
# The CHAIN HEADING is checked as well as the labels, and for the reason the permissions gate learned the hard way:
# they fail independently, so every setting of a chain can be labelled while the heading above them is a raw key.
# Adding the `venue` chain was exactly that shape.
#
# And each CHOICE of an enum setting, or of one holding several choices, which the page's select draws by
# `settings.choices.<key>.<choice>` (read from every literal `choices: [...]`, whatever the type): the third
# independent half, found when two presentation selects showed raw keys on the company settings page (2026-09-23).
#
# It discovers the keys from the source rather than listing them, and carries floors so that a pattern which stops
# matching reds instead of comparing two empty sets and passing.
# Usage: setting-labels.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
# Each floor sits three below what the tree holds (155 company settings, 193 choices, 7 platform numbers), or at it for the
# few chains, so a pattern that stops matching reds. What a count cannot see, as it grows past any one file, is held by
# name below: a declaration in a file this gate does not open, one that gives no label it can read, and a label built at
# run time, which is how eight of the venue settings' keys were found to be invisible to the first draft of this gate.
floor=${SETTING_LABELS_FLOOR:-152}
chains_floor=${SETTING_CHAINS_FLOOR:-4}
choices_floor=${SETTING_CHOICES_FLOOR:-190}
platform_floor=${SETTING_PLATFORM_FLOOR:-4}

# One key, one language: present, a string, and not blank, in the language's file or in one of its texts parts
# (web/public/i18n/<part>/<language>.json, shared/i18n/texts-part.ts), which the screens drawing a setting open: the
# settings' words live in the `settings` part, out of the file every screen waits for. The dots are nesting, as
# ngx-translate reads them.
labelled() {
  KEY="$1" DIR="$2" LANGUAGE="$3" python3 -c '
import glob, json, os, sys
files = [os.path.join(os.environ["DIR"], os.environ["LANGUAGE"] + ".json"),
         *sorted(glob.glob(os.path.join(os.environ["DIR"], "*", os.environ["LANGUAGE"] + ".json")))]
for file in files:
    if not os.path.isfile(file):
        continue
    node = json.load(open(file, encoding="utf-8"))
    for part in os.environ["KEY"].split("."):
        if not isinstance(node, dict) or part not in node:
            node = None
            break
        node = node[part]
    if isinstance(node, str) and node.strip():
        sys.exit(0)
sys.exit(1)
'
}

mapfile -t files < <(git -C "$root" ls-files -- 'api/src/*Settings.php')
if ((${#files[@]} == 0)); then
  printf 'setting-labels: FAIL — found no *Settings.php declaration; the discovery pattern is broken\n'
  exit 1
fi

blind=()
while IFS= read -r path; do
  [[ "$path" == *Settings.php ]] || { blind+=("$path: declares a setting outside a *Settings.php, which is all this gate opens"); continue; }
  grep -qE "'settings\.[a-z][a-z0-9_]*\." "$root/$path" || blind+=("$path: declares a setting and writes no label key out")
done < <(git -C "$root" grep -lE 'new SettingDefinition\(' -- 'api/src/*.php')
while IFS= read -r hit; do
  blind+=("$(cut -d: -f1,2 <<<"$hit"): builds a label key at run time, which no search finds: write it out")
done < <(cd "$root" && grep -HnE "\"settings\.[^\"]*[\$\{]|'settings\.[^']*'[[:space:]]*\.[^.]" "${files[@]}")
if ((${#blind[@]})); then
  printf 'setting-labels: FAIL — %d declaration(s) whose label this gate cannot read:\n' "${#blind[@]}"
  printf '  %s\n' "${blind[@]}"
  exit 1
fi

# The label key of each declaration. Two kinds are left out here, each because no one ever reads the label:
#   - a PLATFORM setting is the operators' own screen, not a company's: its whole numbers are checked below, and
#     the rest sit on cards that carry their own texts;
#   - a key-PATTERN setting (`presentation.list.<id>`) is machine-written state, one row per list a person has
#     sorted, with no single key and no field on any page. Its declaration carries `keyPattern:`, which is the
#     property that makes it one, so that is what is matched rather than the names of today's two.
mapfile -t keys < <(
  cd "$root" && grep -hE "'settings\.[a-z]" "${files[@]}" | grep -v 'keyPattern:' |
    grep -oE "'settings\.[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+'" |
    tr -d "'" | grep -v '^settings\.platform\.' | sort -u
)

# Every setting a settings form draws says what it does in a sentence under its label, `<label>_hint`, which the form
# reads by that convention (web/src/app/shared/settings/setting-forms.ts `fieldOf`): a label alone left 79 of the
# company's 109 settings unexplained (developer ruling 2026-12-02: each parameter explains what it does). Left out, as
# no form draws them: a `Json` setting, which is machine-written state, and one only a person holds for themselves
# (`[SettingLevel::User]`), which « Mon compte » draws with its own texts.
mapfile -t hint_keys < <(
  cd "$root" && grep -hE "'settings\.[a-z]" "${files[@]}" | grep -v 'keyPattern:' | grep -v 'SettingType::Json' |
    grep -v '\[SettingLevel::User\]' |
    grep -oE "'settings\.[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+'" |
    tr -d "'" | grep -v '^settings\.platform\.' | sort -u
)

if ((${#keys[@]} < floor)); then
  printf 'setting-labels: FAIL — found only %d setting labels, below the floor of %d; the discovery pattern is broken\n' \
    "${#keys[@]}" "$floor"
  exit 1
fi

# The operators' page draws every whole-number platform setting as a field labelled by its declaration (the delays,
# the demo's count), so a new one has a raw key for a label unless it is written here too.
mapfile -t platform_keys < <(
  cd "$root" && grep -hE "SettingType::Int" "${files[@]}" |
    grep -oE "'settings\.platform\.[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*'" | tr -d "'" | sort -u
)

if ((${#platform_keys[@]} < platform_floor)); then
  printf 'setting-labels: FAIL — found only %d platform numbers, below the floor of %d; the discovery pattern is broken\n' \
    "${#platform_keys[@]}" "$platform_floor"
  exit 1
fi

# The headings the page draws its sections under: one per chain a company reads and sets, which the enum names
# itself. Reading `ofCompanies()` rather than every case is deliberate — a platform-only chain has no section.
chain_file=api/src/Settings/Domain/ValueObject/SettingChain.php
if [[ ! -f "$root/$chain_file" ]]; then
  printf 'setting-labels: FAIL — %s is missing; the chains cannot be discovered\n' "$chain_file"
  exit 1
fi

mapfile -t chains < <(
  cd "$root" && sed -n '/function ofCompanies/,/}/p' "$chain_file" |
    grep -oE 'self::[A-Z][A-Za-z]*' | sed 's/self:://' |
    while read -r case_name; do
      grep -oE "case $case_name = '[a-z_]+'" "$chain_file" | grep -oE "'[a-z_]+'" | tr -d "'"
    done | sort -u
)

if ((${#chains[@]} < chains_floor)); then
  printf 'setting-labels: FAIL — found only %d company chains, below the floor of %d; the discovery pattern is broken\n' \
    "${#chains[@]}" "$chains_floor"
  exit 1
fi

# The choice labels of every company setting: `settings.choices.<setting key>.<choice>`, one per value of a literal
# `choices: [...]`. A setting offering the languages the catalogue names for one of its uses (`choices:
# $this->languages->documents()`) needs none: the language dropdown names each language itself, in its own words and
# the screen's (web `languageOption`), so a language added to the catalogue asks no label in every other language. A
# list written any other way (a constant, another call) hides its values from a grep, so it is refused by name instead
# of skipped. Platform and key-pattern settings are left out, as above.
choice_out=$(
  cd "$root" && python3 - "${files[@]}" <<'PY'
import re, sys
bad = []
for path in sys.argv[1:]:
    for line in open(path, encoding="utf-8"):
        if "choices:" not in line or "keyPattern:" in line or "'settings.platform." in line:
            continue
        key = re.search(r"new SettingDefinition\(\s*'([^']+)'", line)
        values = re.search(r"choices:\s*\[([^\]]*)\]", line)
        catalogued = re.search(r"choices:\s*\$this->languages->(interface|documents|legal)\(\)", line)
        if key is None or (values is None and catalogued is None):
            bad.append(f"{path}: {line.strip()[:120]}")
            continue
        if values is None:
            continue
        for choice in re.findall(r"'([^']+)'", values.group(1)):
            print(f"settings.choices.{key.group(1)}.{choice}")
for entry in bad:
    print("BAD " + entry)
PY
)
if grep -q '^BAD ' <<<"$choice_out"; then
  printf 'setting-labels: FAIL — a choice list is not a literal list, so its labels cannot be checked:\n'
  grep '^BAD ' <<<"$choice_out" | sed 's/^BAD /  /'
  exit 1
fi
mapfile -t choices < <(grep -v '^$' <<<"$choice_out" | sort -u)

if ((${#choices[@]} < choices_floor)); then
  printf 'setting-labels: FAIL — found only %d choices, below the floor of %d; the discovery pattern is broken\n' \
    "${#choices[@]}" "$choices_floor"
  exit 1
fi

# The labels are wanted in every language the interface speaks, which the catalogue names.
catalogue="$root/web/src/app/shared/i18n/languages.json"
[[ -f "$catalogue" ]] || { printf '%s: FAIL — no language catalogue at %s\n' "$(basename "$0" .sh)" "${catalogue#"$root/"}"; exit 1; }
mapfile -t languages < <(jq -r '.languages[]? | select(.interface == true) | .tag' "$catalogue")
((${#languages[@]})) || { printf '%s: FAIL — the catalogue names no language the interface speaks\n' "$(basename "$0" .sh)"; exit 1; }

missing=()
for language in "${languages[@]}"; do
  texts="$root/web/public/i18n"
  for key in "${keys[@]}" "${platform_keys[@]}"; do
    labelled "$key" "$texts" "$language" || missing+=("$language: $key")
  done
  for key in "${hint_keys[@]}"; do
    labelled "${key}_hint" "$texts" "$language" || missing+=("$language: ${key}_hint")
  done
  for chain in "${chains[@]}"; do
    labelled "settings.chains.$chain" "$texts" "$language" || missing+=("$language: settings.chains.$chain")
  done
  for choice in "${choices[@]}"; do
    labelled "$choice" "$texts" "$language" || missing+=("$language: $choice")
  done
done

if ((${#missing[@]})); then
  printf 'setting-labels: FAIL — %d label(s) or hint(s) missing (add them to web/public/i18n/settings/<lang>.json):\n' "${#missing[@]}"
  printf '  %s\n' "${missing[@]}"
  exit 1
fi

printf 'setting-labels: OK — %d settings, %d platform numbers, %d choices and %d chain headings are labelled, %d settings explained, in %s\n' \
  "${#keys[@]}" "${#platform_keys[@]}" "${#choices[@]}" "${#chains[@]}" "${#hint_keys[@]}" "$(printf '%s, ' "${languages[@]}" | sed 's/, $//')"
