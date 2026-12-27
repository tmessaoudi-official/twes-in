#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Every setting a company may set, every chain heading its settings page draws a section under, and every platform
# setting, which the operators' page names by its declared label (its delays, and the values changed on the installation),
# has a label a person can read, in every language (docs/SPEC.md § 3 Settings).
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
# Each floor sits three below what the tree holds (155 company settings, 193 choices, 38 platform settings), or at it for the
# few chains, so a pattern that stops matching reds. What a count cannot see, as it grows past any one file, is held by
# name below: a declaration in a file this gate does not open, one that gives no label it can read, and a label built at
# run time in any way, which is how eight of the venue settings' keys were found to be invisible to the first draft of
# this gate.
floor=${SETTING_LABELS_FLOOR:-152}
chains_floor=${SETTING_CHAINS_FLOOR:-4}
choices_floor=${SETTING_CHOICES_FLOOR:-190}
platform_floor=${SETTING_PLATFORM_FLOOR:-35}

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

# Every declaration, read whole from its file whatever its layout, the comments left out. What it says, one thing a line:
#   BLIND     a declaration or a label key it cannot read, with its place: a key joined, printed or interpolated at run time
#             is no key a search finds;
#   KEY       a setting's label. Two kinds are left out, each because no one ever reads the label: a PLATFORM setting is
#             the operators' own screen, not a company's (PLATFORM below); a key-PATTERN setting (`presentation.list.<id>`) is machine-written state, one row per
#             list a person has sorted, with no single key and no field on any page. Its declaration carries `keyPattern:`,
#             which is the property that makes it one, so that is what is matched rather than the names of today's two;
#   HINT      one a settings form draws, which says what it does in a sentence under its label, `<label>_hint`: the form
#             reads it by that convention (web/src/app/shared/settings/setting-forms.ts `fieldOf`), as a label alone left
#             most of a company's settings unexplained. Left out, as no form draws them: a `Json` setting, machine-written
#             state, and one only a person holds for themselves (`[SettingLevel::User]`), which « Mon compte » draws with
#             its own texts;
#   PLATFORM  a platform setting, whatever its type: the operators' page draws its delays by their declaration's label, and
#             names by it every value changed on the installation, which showed the raw keys of 25 of them. The label is one
#             of `settings.platform.…`, or the words of the card that draws it, `platform.…`;
#   CHOICE    `settings.choices.<setting key>.<choice>`, one per value of a literal `choices: [...]`. A setting offering the
#             languages the catalogue names for one of its uses (`choices: $this->languages->documents()`) needs none: the
#             language dropdown names each language itself, in its own words and the screen's (web `languageOption`), so a
#             language added to the catalogue asks no label in every other language;
#   BAD       a list written any other way (a constant, another call), which hides its values: refused, not skipped.
read_out=$(
  cd "$root" && python3 -I - "${files[@]}" <<'PY'
import re, sys
TOKEN = re.compile(r"""//[^\n]*|\#(?!\[)[^\n]*|/\*.*?\*/|'(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*\"""", re.S)
LABEL = re.compile(r"'(settings\.[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)'$")
# A platform setting may also be named by the words of the operators' card that draws it.
CARD = re.compile(r"'(platform\.[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)'$")
PLATFORM = ('settings.platform.', 'platform.')
DECLARED = re.compile(r'\bnew\s+\\?(?:\w+\\)*SettingDefinition\s*\(')

def arguments(code, start):
    """The arguments of a call opened just before `start`, and its end: a string's commas and brackets are its own."""
    depth, quote, parts, cur, i = 0, '', [], '', start
    while i < len(code):
        ch = code[i]
        if quote:
            if ch == '\\':
                cur += ch
                i += 1
                ch = code[i]
            elif ch == quote:
                quote = ''
        elif ch in '\'"':
            quote = ch
        elif ch in '([{':
            depth += 1
        elif ch in ')]}':
            if depth == 0:
                break
            depth -= 1
        elif ch == ',' and depth == 0:
            parts.append(cur.strip())
            cur = ''
            i += 1
            continue
        cur += ch
        i += 1
    return parts + ([cur.strip()] if cur.strip() else []), i

for path in sys.argv[1:]:
    src = open(path, encoding='utf-8').read()
    code = TOKEN.sub(lambda m: m.group(0) if m.group(0)[0] in '\'"' else re.sub(r'[^\n]', ' ', m.group(0)), src)
    line = lambda at: src.count('\n', 0, at) + 1
    for m in TOKEN.finditer(code):
        written, after = m.group(0), code[m.end():].lstrip()
        if written[1:10] == 'settings.' and (not LABEL.match(written) or after[:1] == '.' or code[:m.start()].rstrip()[-1:] == '.'):
            print(f'BLIND {path}:{line(m.start())}: builds a label key at run time, which no search finds: write it out')
    said, spans = [], []
    for m in DECLARED.finditer(code):
        given, end = arguments(code, m.end())
        spans.append((m.start(), end))
        named = {a.split(':', 1)[0].strip(): a.split(':', 1)[1].strip() for a in given if re.match(r'\w+\s*:(?!:)', a)}
        placed = [a for a in given if not re.match(r'\w+\s*:(?!:)', a)]
        of = lambda name, place: named.get(name, placed[place] if len(placed) > place else '')
        label, kind, levels, choices = of('labelKey', 5), of('type', 1), of('overridableAt', 4), of('choices', 7)
        key = re.fullmatch(r"'([^']+)'", of('key', 0))
        wrote = LABEL.match(label) or CARD.match(label)
        pattern = 'keyPattern' in named
        if wrote:
            said.append((wrote.group(1), kind, levels, pattern))
        # A function of the file may take the label, written out where it is called.
        elif not (re.fullmatch(r'\$\w+', label) and re.search(r'\bstring\s+' + re.escape(label) + r'\b', code)):
            print(f'BLIND {path}:{line(m.start())}: gives no label key written out: {label[:80]}')
        if not choices or pattern or (wrote and wrote.group(1).startswith(PLATFORM)):
            continue
        values = re.fullmatch(r'\[([^\]]*)\]', choices)
        if key and values:
            for choice in re.findall(r"'([^']+)'", values.group(1)):
                print(f'CHOICE settings.choices.{key.group(1)}.{choice}')
        elif not (key and re.fullmatch(r'\$this->languages->(interface|documents|legal)\(\)', choices)):
            print(f'BAD {path}:{line(m.start())}: {choices[:120]}')
    # A label or a choice list outside any declaration is one handed to a function of the file that declares.
    outside = lambda at: not any(start <= at < end for start, end in spans)
    said += [(LABEL.match(m.group(0)).group(1), '', '', False) for m in TOKEN.finditer(code) if outside(m.start()) and LABEL.match(m.group(0))]
    for m in re.finditer(r'\bchoices:(?!:)', code):
        if outside(m.start()):
            print(f'BAD {path}:{line(m.start())}: {src.splitlines()[line(m.start()) - 1].strip()[:120]}')
    if DECLARED.search(code) and not said:
        print(f'BLIND {path}: declares a setting and writes no label key out')
    for label, kind, levels, pattern in said:
        if label.startswith(PLATFORM):
            print(f'PLATFORM {label}')
        elif not pattern:
            print(f'KEY {label}')
            if kind != 'SettingType::Json' and levels != '[SettingLevel::User]':
                print(f'HINT {label}')
PY
)
finished=$?
# What a reading that stopped had not reached was never held, so it is never an OK.
if ((finished)); then
  printf 'setting-labels: FAIL — the reading of the declarations stopped before its end (python3 answered %d)\n' "$finished"
  exit 1
fi
said() { sed -n "s/^$1 //p" <<<"$read_out"; }

mapfile -t blind < <(
  while IFS= read -r path; do
    [[ "$path" == *Settings.php ]] || printf '%s: declares a setting outside a *Settings.php, which is all this gate opens\n' "$path"
  done < <(git -C "$root" grep -lE 'new[[:space:]]+[\\A-Za-z]*SettingDefinition[[:space:]]*\(' -- 'api/src/*.php')
  said BLIND
)
if ((${#blind[@]})); then
  printf 'setting-labels: FAIL — %d declaration(s) whose label this gate cannot read:\n' "${#blind[@]}"
  printf '  %s\n' "${blind[@]}"
  exit 1
fi

mapfile -t keys < <(said KEY | sort -u)
mapfile -t hint_keys < <(said HINT | sort -u)
if ((${#keys[@]} < floor)); then
  printf 'setting-labels: FAIL — found only %d setting labels, below the floor of %d; the discovery pattern is broken\n' \
    "${#keys[@]}" "$floor"
  exit 1
fi

mapfile -t platform_keys < <(said PLATFORM | sort -u)
if ((${#platform_keys[@]} < platform_floor)); then
  printf 'setting-labels: FAIL — found only %d platform settings, below the floor of %d; the discovery pattern is broken\n' \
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

if grep -q '^BAD ' <<<"$read_out"; then
  printf 'setting-labels: FAIL — a choice list is not a literal list, so its labels cannot be checked:\n'
  said BAD | sed 's/^/  /'
  exit 1
fi
mapfile -t choices < <(said CHOICE | sort -u)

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

printf 'setting-labels: OK — %d settings, %d platform settings, %d choices and %d chain headings are labelled, %d settings explained, in %s\n' \
  "${#keys[@]}" "${#platform_keys[@]}" "${#choices[@]}" "${#chains[@]}" "${#hint_keys[@]}" "$(printf '%s, ' "${languages[@]}" | sed 's/, $//')"
