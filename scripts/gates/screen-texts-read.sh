#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A screen text nothing reads is still translated three times, offered on « Textes », where rewording it changes no
# screen, and counted in the texts budget. Every key of web/public/i18n is read by the shipped sources (web/src and the
# API's, specs excluded): named whole; under a prefix they join at run time (`'shop.states.' + s`, `shop.ask_${s}`) with
# what follows named there too, a dotted code read with « _ »; or a key that is read with an ending they add
# (`${label}_hint`). A key joined from pieces no source holds together is a line of screen-texts-read.allowed: <key> <how
# it is made>. It cannot see a dead key whose last word the sources use elsewhere under the same quoted prefix.
# Usage: screen-texts-read.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=6350
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "screen-texts-read: unknown argument $1"; exit 2 ;;
  esac
done
mapfile -t sources < <(cd "$root" && git ls-files -- web/src api/src api/config | grep -E '\.(ts|html|json|php|yaml|yml)$' | grep -vE '\.spec\.ts$|/testing/')
mapfile -t texts < <(cd "$root" && git ls-files -- 'web/public/i18n/*.json' | grep -E '/fr\.json$')
if ((${#sources[@]} == 0 || ${#texts[@]} == 0)); then
  echo "screen-texts-read: FAIL — read ${#sources[@]} sources and ${#texts[@]} text files: the gate would pass over nothing"
  exit 1
fi
printf '%s\n' "${sources[@]}" --texts-- "${texts[@]}" | python3 -I -c '
import json, re, sys
from pathlib import Path

root, floor = Path(sys.argv[1]), int(sys.argv[2])
listed = sys.stdin.read().split("\n")
cut = listed.index("--texts--")
source = "\n".join((root / path).read_text(encoding="utf-8") for path in listed[:cut] if (root / path).is_file())
texts = [path for path in listed[cut + 1:] if path]

QUOTE = r"[\x27\"`]"
DOTTED = r"[a-z][\w-]*(?:\.[\w-]+)"
names = set(re.findall(r"\w[\w-]*(?:\.\w[\w-]*)*", source))
words = {re.sub(r"[.-]", "_", name) for name in names} | {part for name in names for part in name.split(".")}
endings = set(re.findall(r"[\x27\"`}]_([a-z][a-z_]*)" + QUOTE, source))
whole = set(re.findall(QUOTE + "(" + DOTTED + "+)", source))
prefixes = set(re.findall(QUOTE + "(" + DOTTED + r"*)\.(?:" + QUOTE + r"|\$\{|%)", source))
prefixes |= set(re.findall(QUOTE + "(" + DOTTED + "+)" + QUOTE, source))
stems = set(re.findall(QUOTE + "(" + DOTTED + r"*\.\w*_)" + QUOTE, source))
stems |= set(re.findall(QUOTE + "(" + DOTTED + r"+)\$\{", source))


def said(piece):
    piece = piece.replace(".", "_").lstrip("_")
    if piece in words:
        return True
    parts = piece.split("_")
    return any("_".join(parts[at:]) in endings and "_".join(parts[:at]) in words for at in range(1, len(parts)))


def read(key):
    if key in whole or any(key.startswith(stem) and said(key[len(stem):]) for stem in stems):
        return True
    parts = key.split(".")
    for at in range(1, len(parts)):
        if ".".join(parts[:at]) in prefixes and (all(map(said, parts[at:])) or said("_".join(parts[at:]))):
            return True
    return any(key.endswith("_" + ending) and read(key[: -len(ending) - 1]) for ending in endings)


def keys(value, prefix=""):
    if not isinstance(value, dict):
        yield prefix
        return
    for name, child in value.items():
        yield from keys(child, prefix + "." + name if prefix else name)


listing = root / "scripts/gates/screen-texts-read.allowed"
lines = listing.read_text(encoding="utf-8").split("\n") if listing.is_file() else []
allowed = {line.split(" ", 1)[0] for line in lines if line and not line.startswith("#")}
held, dead = set(), []
for path in texts:
    for key in keys(json.loads((root / path).read_text(encoding="utf-8"))):
        held.add(key)
        if key not in allowed and not read(key):
            dead.append(f"{path}: {key}")
stale = sorted(allowed - held)
for line in dead:
    print(f"screen-texts-read: FAIL — {line} is read by nothing: delete it in every language, or list how it is made")
for key in stale:
    print(f"screen-texts-read: FAIL — screen-texts-read.allowed lists {key}, which no text holds: delete the line")
if len(held) < floor:
    print(f"screen-texts-read: FAIL — {len(held)} texts read, below the floor of {floor}")
    sys.exit(1)
if dead or stale:
    sys.exit(1)
print(f"screen-texts-read: OK — {len(held)} texts, each read by the sources")
' "$root" "$floor"
