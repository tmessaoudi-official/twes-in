#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A text kept out of the language's own file (web/public/i18n/<part>/) is on screen only once its part is opened: by the
# route (`textsOpened`, `textsPart`) or by the code before it says it (`TextsParts.open`). A page that opens neither draws
# the key, « records.delete », to whoever comes straight to its address, and reads right to whoever passed by a page that
# opens it, so no walk through the menu ever sees it. For every route, and for what the application starts with, this
# follows the declarations its page names, templates and lazily fetched dialogs included, and reds where one reads a text
# only a part holds and nothing on the way opened that part.
# What the code cannot show is a line of screen-texts-opened.allowed:
#   skip <file>#<declaration> <key> <why>   the declaration (`*`, any of the file's) names this text, or those a `*`
#                                           ends, but never draws it unopened
#   read <file>#<declaration> <part> <why>  whoever names the declaration may say the part's words, joined elsewhere
#   route <route> <part> <why>              the page at this address never draws the part's words
# It cannot see a key joined under a prefix the language's own file holds too (`import.rejections.` + a code), nor tell
# that a declaration opening a part does so before each of its own texts.
# Usage: screen-texts-opened.sh [--root DIR] [--floor N]
set -uo pipefail
export LC_ALL=C
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
floor=1732
while (($#)); do
  case $1 in
    --root) root=$2; shift 2 ;;
    --floor) floor=$2; shift 2 ;;
    *) echo "screen-texts-opened: unknown argument $1"; exit 2 ;;
  esac
done
python3 -I - "$root" "$floor" <<'PY'
import json, re, sys
from functools import lru_cache
from pathlib import Path

root, floor = Path(sys.argv[1]).resolve(), int(sys.argv[2])
app, i18n = root / "web/src/app", root / "web/public/i18n"
unread = []


def keys(value, prefix=""):
    if not isinstance(value, dict):
        yield prefix
        return
    for name, child in value.items():
        yield from keys(child, prefix + "." + name if prefix else name)


main = set(keys(json.loads((i18n / "fr.json").read_text(encoding="utf-8"))))
owners = {}
for file in sorted(i18n.glob("*/fr.json")):
    for key in keys(json.loads(file.read_text(encoding="utf-8"))):
        if key not in main:
            owners.setdefault(key, set()).add(file.parent.name)


@lru_cache(maxsize=None)
def parts_of(said, joined):
    """The parts one of which must be opened before a quoted text is drawn; none when the language's own file has it."""
    if said in main:
        return frozenset()
    if said in owners:
        return frozenset(owners[said])
    stem = said if joined or said[-1] in "._" else said + "."
    if any(key.startswith(stem) for key in main):
        return frozenset()
    return frozenset(part for key, held in owners.items() if key.startswith(stem) for part in held)


def rel(path):
    return path.relative_to(app).as_posix()


def target(path, spec):
    if not spec.startswith("."):
        return None
    base = path.parent / spec
    for candidate in (Path(f"{base}.ts"), base / "index.ts"):
        if candidate.is_file():
            return candidate.resolve()
    if not Path(base).suffix and "/api/" not in f"{base.resolve()}/":
        unread.append(f"{rel(path)} imports {spec}, which is not there")
    return None


IMPORT = re.compile(r"^import\s+(type\s+)?(?:[\w*]+(?:\s+as\s+\w+)?\s*,?\s*)?(?:\{([^}]*)\}\s*)?(?:from\s*)?'([^']+)'[^;\n]*;", re.M)
REEXPORT = re.compile(r"^export\s+(?:type\s+)?\{([^}]*)\}\s*from\s*'([^']+)';", re.M)
DECLARED = re.compile(
    r"^(?:@\w+\(|(?:export\s+)?(?:default\s+)?(?:declare\s+)?(?:abstract\s+)?(?:async\s+)?"
    r"(?:const|let|function\*?|class|interface|type|enum)\s+(\w+))",
    re.M,
)
# A quoted text with a dot in it, a key or the start of one; followed by a colon it is an object's own key.
QUOTED = re.compile(r"(['\"`])([a-z][\w-]*\.(?:[\w-]+\.)*[\w-]*)(?:\1(?!:)|(\$\{))")


def named(listing):
    for one in listing.split(","):
        one = one.strip()
        if one and not one.startswith("type "):
            source, _, local = one.partition(" as ")
            yield (local or source).strip(), source.strip()


@lru_cache(maxsize=None)
def module(path):
    """A file's imports by their local name, and its top-level declarations, each with its decorator and template."""
    text = path.read_text(encoding="utf-8")
    text = re.sub(r"(^|[\s({\[])/\*.*?\*/", r"\1", text, flags=re.S)
    text = re.sub(r"(^|\s)//[^\n]*", r"\1", text)
    links = {}
    for only_types, listing, spec in IMPORT.findall(text):
        found = None if only_types else target(path, spec)
        if found:
            links.update({local: (found, source) for local, source in named(listing)})
    for listing, spec in REEXPORT.findall(text):
        found = target(path, spec)
        if found:
            links.update({local: (found, source) for local, source in named(listing)})
    text = IMPORT.sub("", text)
    starts, declared, waiting = list(DECLARED.finditer(text)), {}, ""
    for at, start in enumerate(starts):
        code = text[start.start() : starts[at + 1].start() if at + 1 < len(starts) else len(text)]
        if start.group(1) is None:
            waiting += code
            continue
        code, waiting = waiting + code, ""
        for template in re.findall(r"templateUrl:\s*'([^']+)'", code):
            html = (path.parent / template).read_text(encoding="utf-8")
            code += "\n" + re.sub(r"<!--.*?-->", "", html, flags=re.S)
        declared[start.group(1)] = declared.get(start.group(1), "") + code
    return links, declared


constants = {}
for file in app.rglob("*.ts"):
    if not file.name.endswith(".spec.ts"):
        for name, part in re.findall(r"const (\w+_TEXTS) = '([^']+)'", file.read_text(encoding="utf-8")):
            constants[name] = part

listing = root / "scripts/gates/screen-texts-opened.allowed"
allowed, used = {}, set()
for line in listing.read_text(encoding="utf-8").split("\n") if listing.is_file() else []:
    if not line or line.startswith("#"):
        continue
    words = line.split(" ", 3)
    if len(words) < 4 or words[0] not in ("skip", "read", "route"):
        unread.append(f"screen-texts-opened.allowed: « {line} » is not skip, read or route, then two names and why")
        continue
    allowed.setdefault(words[0], {}).setdefault(words[1], set()).add(words[2])


def passed_over(path, name, said):
    for place in (f"{rel(path)}#{name}", f"{rel(path)}#*"):
        for text in allowed.get("skip", {}).get(place, ()):
            if text == said or (text.endswith("*") and said.startswith(text[:-1])):
                used.add(("skip", place, text))
                return True
    return False


@lru_cache(maxsize=None)
def node(path, name):
    """What a declaration names, the texts it reads with the parts holding them, and the parts it opens itself."""
    links, declared = module(path)
    if name not in declared:
        if name in links:
            return (links[name],), (), frozenset()
        unread.append(f"{rel(path)} declares no {name}, which another file imports from it")
        return (), (), frozenset()
    code, place = declared[name], f"{rel(path)}#{name}"
    unquoted = re.sub(r"'(?:[^'\\\n]|\\.)*'", "''", code)
    words = set(re.findall(r"[A-Za-z_$][\w$]*", unquoted))
    ways = {links[word] for word in words if word in links}
    ways |= {(path, word) for word in words if word in declared and word != name}
    for spec in re.findall(r"import\(\s*'([^']+)'\s*\)", code):
        found = target(path, spec)
        if found:
            ways |= {(found, word) for word in words if word in module(found)[1]}
    texts = []
    for _, said, joined in QUOTED.findall(code):
        parts = parts_of(said, joined != "")
        if parts and not passed_over(path, name, said):
            texts.append((said, parts))
    for part in allowed.get("read", {}).get(place, ()):
        used.add(("read", place, part))
        texts.append((f"{part}/", frozenset([part])))
    opens = set(re.findall(r"\.open\(\s*'([^']+)'", code))
    if re.search(r"\.open\(", code):
        opens |= {constants[word] for word in words if word in constants}
    ways = tuple(sorted(way for way in ways if not way[0].name.endswith(".routes.ts")))
    return ways, tuple(texts), frozenset(opens)


routes, missing, read = [], {}, set()


def read_routes(path, inherited):
    text = path.read_text(encoding="utf-8")
    text = re.sub(r"(^|\s)//[^\n]*", r"\1", text)
    starts, above = list(re.finditer(r"^( *)(?:\{ )?path: '([^']*)'", text, re.M)), []
    for at, start in enumerate(starts):
        block = text[start.start() : starts[at + 1].start() if at + 1 < len(starts) else len(text)]
        depth, route = len(start.group(1)), start.group(2)
        while above and above[-1][0] >= depth:
            above.pop()
        opened = set(above[-1][1] if above else inherited)
        opened |= set(re.findall(r"textsPart\(\s*'([^']+)'", block))
        for constant in re.findall(r"textsOpened\(\s*(\w+)\s*\)", block):
            if constant in constants:
                opened.add(constants[constant])
            else:
                unread.append(f"{rel(path)}: /{route} opens {constant}, which is no part's name")
        above.append((depth, opened))
        for title in re.findall(r"\btitle: '([^']+)'", block):
            parts = parts_of(title, False)
            read.update([(f"/{route}", title)] if parts else [])
            if parts and not parts & opened:
                missing[(f"/{route}", "+".join(sorted(parts)))] = [f"its own title, « {title} »"]
        loads = re.findall(r"load(Component|Children):\s*\(\)\s*=>\s*import\('([^']+)'\)\.then\(\s*\(m\)\s*=>\s*m\.(\w+)", block)
        drawn = re.findall(r"\bcomponent: (\w+)", block)
        if len(loads) + len(drawn) != len(re.findall(r"\b(?:loadComponent|loadChildren|component)\b", block)):
            unread.append(f"{rel(path)}: how /{route} fetches its page is not read")
        for kind, spec, name in loads:
            found = target(path, spec)
            if found is None:
                continue
            if kind == "Children":
                read_routes(found, opened)
            else:
                routes.append((f"/{route}", frozenset(opened), (found, name)))
        for name in drawn:
            routes.append((f"/{route}", frozenset(opened), module(path)[0].get(name, (path, name))))


def reached(start, stopping):
    """Every declaration reached from one without passing by a declaration that opens one of the parts."""
    came, queue = {start: None}, [start]
    for one in queue:
        ways, _, opens = node(*one)
        if opens & stopping:
            continue
        for way in ways:
            if way not in came:
                came[way] = one
                queue.append(way)
    return came


read_routes(app / "app.routes.ts", frozenset())
if not routes:
    unread.append("app.routes.ts holds no route")
routes.append(("app.ts", frozenset(), (app / "app.ts", "App")))
routes.append(("app.config.ts", frozenset(), (app / "app.config.ts", "appConfig")))
for route, opened, start in routes:
    wanted = set()
    for one in reached(start, frozenset()):
        for said, parts in node(*one)[1]:
            read.add((one, said))
            if not parts & opened:
                wanted.add(parts)
    for parts in sorted(wanted, key=sorted):
        came = reached(start, parts)
        for one in came:
            if node(*one)[2] & parts:
                continue
            for said, holding in node(*one)[1]:
                if holding != parts:
                    continue
                name = "+".join(sorted(parts))
                if name in allowed.get("route", {}).get(route, ()):
                    used.add(("route", route, name))
                    continue
                way, step = [], one
                while step:
                    way.append(step[1])
                    step = came[step]
                missing.setdefault((route, name), []).append(f"« {said} » in {rel(one[0])}#{one[1]} ({' < '.join(way)})")

for line in dict.fromkeys(unread):
    print(f"screen-texts-opened: FAIL — cannot be read: {line}")
for (route, part), texts in missing.items():
    print(f"screen-texts-opened: FAIL — {route} never opens i18n/{part}, and draws {texts[0]}, {len(texts)} in all")
stale = [
    f"{verb} {place} {what}"
    for verb, places in allowed.items()
    for place, whats in places.items()
    for what in sorted(whats)
    if (verb, place, what) not in used
]
for line in stale:
    print(f"screen-texts-opened: FAIL — screen-texts-opened.allowed lists « {line} », which nothing meets: delete the line")
if len(read) < floor:
    print(f"screen-texts-opened: FAIL — {len(read)} texts of the parts read, below the floor of {floor}")
if unread or missing or stale or len(read) < floor:
    sys.exit(1)
print(f"screen-texts-opened: OK — {len(routes)} pages, {len(read)} texts of the parts, each opened before it is drawn")
PY
