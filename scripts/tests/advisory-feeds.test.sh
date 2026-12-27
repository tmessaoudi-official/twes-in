#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly read of the maintainers' own advisories (scripts/security/advisory-feeds.sh), its gh a stand-in that answers
# each repository's published advisories from a fixture: an advisory reaching the locked version fails the run unless
# .advisoryignore names it with a date not yet passed, an advisory naming a package by name is matched whichever
# repository published it, and a repository that cannot be read or a range that cannot be read is said, never skipped.
# Composer's packages first, then npm's.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
SCRIPT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/scripts/security/advisory-feeds.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }

mkdir -p "$TMPDIR/bin" "$TMPDIR/feeds"
# gh api repos/<owner>/<repo>/security-advisories?… answers feeds/<owner>__<repo>.json, or fails as GitHub does for a
# repository it cannot read; every repository asked is written down. NOTICE is said on stderr beside whatever it answers.
cat > "$TMPDIR/bin/gh" <<EOF
#!/usr/bin/env bash
repo=\$(printf '%s\n' "\$@" | sed -n 's|^repos/\([^/]*/[^/]*\)/security-advisories.*|\1|p')
echo "\$repo" >> "$TMPDIR/asked"
f="$TMPDIR/feeds/\${repo/\//__}.json"
[[ -f "\$f" ]] || { echo "gh: Not Found (HTTP 404)" >&2; exit 1; }
[[ -z "\${NOTICE:-}" ]] || echo "\$NOTICE" >&2
cat "\$f"
EOF
chmod +x "$TMPDIR/bin/gh"

lock() {  # name@version@repository …
  local entries=() item name version repo
  for item in "$@"; do
    IFS=@ read -r name version repo <<<"$item"
    entries+=("{\"name\":\"$name\",\"version\":\"$version\",\"source\":{\"type\":\"git\",\"url\":\"https://github.com/$repo.git\"}}")
  done
  local joined; joined=$(IFS=,; echo "${entries[*]}")
  printf '{"packages":[%s],"packages-dev":[]}\n' "$joined" > "$TMPDIR/composer.lock"
}
feed() {  # repository, then ghsa|package|range …
  local repo=$1; shift; local items=() item id package range
  for item in "$@"; do
    IFS='|' read -r id package range <<<"$item"
    [[ "$range" == null ]] && range=null || range="\"$range\""
    items+=("{\"ghsa_id\":\"$id\",\"severity\":\"high\",\"summary\":\"a flaw\",\"withdrawn_at\":null,\"vulnerabilities\":[{\"package\":{\"ecosystem\":\"composer\",\"name\":\"$package\"},\"vulnerable_version_range\":$range}]}")
  done
  local joined; joined=$(IFS=,; echo "${items[*]}")
  printf '[%s]\n' "$joined" > "$TMPDIR/feeds/${repo/\//__}.json"
}
run() { rm -f "$TMPDIR/asked"; touch "$TMPDIR/ignore"; env PATH="$TMPDIR/bin:$PATH" ADVISORY_EXTRA_REPOS="${EXTRA:-}" "$@" bash "$SCRIPT" "$TMPDIR/composer.lock" "$TMPDIR/ignore" 2>&1; }
echo "advisory feeds"

lock "acme/lib@v2.3.4@acme/lib" "beta/tool@1.0.0@beta/tool"
feed acme/lib "GHSA-aaaa-aaaa-aaaa|acme/lib|>= 3.0.0, < 3.1.0" "GHSA-bbbb-bbbb-bbbb|acme/bundle|< 9.0.0"
feed beta/tool
out=$(run); check "nothing reaching the locked versions passes" $? 0 "$out" "advisory-feeds: OK — 2 repositories"
check "  every repository a locked package comes from is read" 0 0 "$(sort "$TMPDIR/asked" | tr '\n' ' ')" "acme/lib beta/tool"

feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>= 2.0.0, <= 2.3.4"
out=$(run); check "an advisory reaching the locked version fails" $? 3 "$out" "GHSA-cccc-cccc-cccc acme/lib v2.3.4 (>= 2.0.0, <= 2.3.4)"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|<2.3.5"
out=$(run); check "  a range written without spaces too" $? 3 "$out" "GHSA-cccc-cccc-cccc"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>=2.3.5"
out=$(run); check "  and a version past it passes" $? 0 "$out" "advisory-feeds: OK"
lock "acme/lib@v8.1.0@acme/lib"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>=8, <= 8.1"
out=$(run); check "  a bound shorter than the version reads as padded, 8.1.0 within <= 8.1" $? 3 "$out" "GHSA-cccc-cccc-cccc"
lock "acme/lib@v2.3.4@acme/lib" "beta/tool@1.0.0@beta/tool"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>= 2.0.0, < 2.10.0"
out=$(run); check "  versions compare as numbers, 2.3.4 below 2.10.0" $? 3 "$out" "GHSA-cccc-cccc-cccc"

# A maintainer writes one entry a branch: the same package, each entry its own range.
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>= 1.0.0, < 1.4.0" "GHSA-qqqq-qqqq-qqqq|acme/lib|< 1.0.0"
sed -i 's/"vulnerable_version_range":">= 1.0.0, < 1.4.0"}/&,{"package":{"ecosystem":"composer","name":"acme\/lib"},"vulnerable_version_range":">= 2.0.0, < 2.3.5"}/' "$TMPDIR/feeds/acme__lib.json"
out=$(run); check "an advisory naming the package once a branch is read for each" $? 3 "$out" "GHSA-cccc-cccc-cccc acme/lib v2.3.4 (>= 2.0.0, < 2.3.5)"

# A package locked with no source (its archive alone) names its repository in the archive's own address; one naming none
# of GitHub is said, never passed over.
printf '{"packages":[{"name":"acme/lib","version":"2.3.4","dist":{"type":"zip","url":"https://api.github.com/repos/acme/lib/zipball/abc"}}],"packages-dev":[]}\n' > "$TMPDIR/composer.lock"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|<= 2.3.4"
out=$(run); check "a package locked with its archive alone is read by the repository its address names" $? 3 "$out" "GHSA-cccc-cccc-cccc acme/lib 2.3.4"
printf '{"packages":[{"name":"acme/lib","version":"2.3.4","source":{"type":"git","url":"https://github.com/acme/lib.git"}},{"name":"far/away","version":"1.0","dist":{"type":"zip","url":"https://example.org/away.zip"}}],"packages-dev":[]}\n' > "$TMPDIR/composer.lock"
feed acme/lib
out=$(run); check "  one naming no repository of GitHub is said, never passed over" $? 1 "$out" "far/away: names no repository of GitHub"
lock "acme/lib@v2.3.4@acme/lib" "beta/tool@1.0.0@beta/tool"

# Ranges as maintainers write them: alternatives joined by ||, and a wildcard for a whole minor.
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>=1.0.0, <1.4.0 || >= 2.0.0, <2.3.5"
out=$(run); check "an advisory reaching it through its second alternative fails" $? 3 "$out" "GHSA-cccc-cccc-cccc"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|>=1.0.0, <1.4.0 || >= 2.4.0, <2.5.0"
out=$(run); check "  and through none passes" $? 0 "$out" "advisory-feeds: OK"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|2.3.*,>=3.9.0,<3.26.0"
out=$(run); check "a wildcard holding the locked version fails" $? 3 "$out" "GHSA-cccc-cccc-cccc"
feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|2.16.*"
out=$(run); check "  and one that does not, 2.3.4 outside 2.16.*, passes" $? 0 "$out" "advisory-feeds: OK"

feed acme/lib "GHSA-cccc-cccc-cccc|acme/lib|< 3.0.0"
printf 'GHSA-cccc-cccc-cccc exp:2099-01-01\n#   HIGH acme/lib: NOT REACHABLE, a reason\n' > "$TMPDIR/ignore.kept"
out=$(env PATH="$TMPDIR/bin:$PATH" ADVISORY_EXTRA_REPOS= bash "$SCRIPT" "$TMPDIR/composer.lock" "$TMPDIR/ignore.kept" 2>&1)
check "a triaged advisory passes" $? 0 "$out" "1 triaged"
printf 'GHSA-cccc-cccc-cccc exp:2020-01-01\n' > "$TMPDIR/ignore.old"
out=$(env PATH="$TMPDIR/bin:$PATH" ADVISORY_EXTRA_REPOS= bash "$SCRIPT" "$TMPDIR/composer.lock" "$TMPDIR/ignore.old" 2>&1)
check "  but not once its date has passed" $? 3 "$out" "GHSA-cccc-cccc-cccc"

lock "acme/component@v8.1.3@acme/component"
feed acme/component
feed acme/mono "GHSA-dddd-dddd-dddd|acme/component|>=8, <8.1.4"
out=$(EXTRA=acme/mono run); check "an advisory a monorepo publishes for a split package is matched" $? 3 "$out" "GHSA-dddd-dddd-dddd acme/component v8.1.3"
feed symfony/symfony; feed symfony/polyfill; feed web-auth/webauthn-framework; feed async-aws/aws
rm -f "$TMPDIR/asked"; env -u ADVISORY_EXTRA_REPOS PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" "$TMPDIR/composer.lock" "$TMPDIR/ignore" >/dev/null 2>&1
for mono in symfony/symfony symfony/polyfill web-auth/webauthn-framework async-aws/aws; do
  grep -qx "$mono" "$TMPDIR/asked"; check "  and $mono, a monorepo publishing for its splits, is read unless told otherwise" $? 0 "$(cat "$TMPDIR/asked")" ""
done

lock "acme/lib@2.0.0@acme/lib"
feed acme/lib "GHSA-eeee-eeee-eeee|acme/lib|null"
out=$(run); check "an advisory naming no range is said, never skipped" $? 1 "$out" "GHSA-eeee-eeee-eeee names no version range"
printf 'GHSA-eeee-eeee-eeee exp:2099-01-01\n#   read by hand\n' > "$TMPDIR/ignore"
out=$(run); check "  until a person's verdict on it is in .advisoryignore" $? 0 "$out" "1 triaged"
: > "$TMPDIR/ignore"

# One that names no package of Composer's may be about ours all the same: its maintainer left the product blank, or chose
# « other ». A real other ecosystem is another product's.
one() { # ghsa, its vulnerabilities as JSON
  printf '[{"ghsa_id":"%s","severity":null,"summary":null,"withdrawn_at":null,"vulnerabilities":%s}]\n' "$1" "$2" > "$TMPDIR/feeds/acme__lib.json"
}
lock "acme/lib@2.3.4@acme/lib"
one GHSA-nnnn-nnnn-nnnn '[]'
out=$(run); check "an advisory naming no affected product is said, never skipped" $? 1 "$out" "GHSA-nnnn-nnnn-nnnn names no Composer package (acme/lib)"
printf 'GHSA-nnnn-nnnn-nnnn exp:2099-01-01\n#   read by hand\n' > "$TMPDIR/ignore"
out=$(run); check "  until a person's verdict on it is in .advisoryignore" $? 0 "$out" "1 triaged"
: > "$TMPDIR/ignore"
one GHSA-nnnn-nnnn-nnnn null
out=$(run); check "  as is one with no list of them at all" $? 1 "$out" "GHSA-nnnn-nnnn-nnnn names no Composer package"
one GHSA-nnnn-nnnn-nnnn '[{"package":{"ecosystem":"other","name":""},"vulnerable_version_range":"< 9"}]'
out=$(run); check "  one filed under « other »" $? 1 "$out" "GHSA-nnnn-nnnn-nnnn names no Composer package"
one GHSA-nnnn-nnnn-nnnn '[{"package":null,"vulnerable_version_range":"< 9"}]'
out=$(run); check "  and one filed under nothing" $? 1 "$out" "GHSA-nnnn-nnnn-nnnn names no Composer package"
one GHSA-nnnn-nnnn-nnnn '[{"package":{"ecosystem":"composer","name":" "},"vulnerable_version_range":"< 9"}]'
out=$(run); check "  or whose Composer package is left blank" $? 1 "$out" "GHSA-nnnn-nnnn-nnnn names no Composer package"
one GHSA-nnnn-nnnn-nnnn '[{"package":{"ecosystem":"npm","name":"acme-lib"},"vulnerable_version_range":"< 9"}]'
out=$(run); check "one of another ecosystem leaves ours alone, counted among those read" $? 0 "$out" "OK — 1 repositories, 1 advisories read"
one GHSA-nnnn-nnnn-nnnn '[{"package":{"ecosystem":"Composer","name":"Acme/Lib"},"vulnerable_version_range":"<= 2.3.4"}]'
out=$(run); check "a package's name is matched whatever its capitals, a blank summary shifting nothing" $? 3 "$out" "GHSA-nnnn-nnnn-nnnn acme/lib 2.3.4 (<= 2.3.4) -: -"

# An answer that is not GitHub's list says nothing of the repository, whatever gh's exit; its notices are no part of it.
echo '<html>blocked</html>' > "$TMPDIR/feeds/acme__lib.json"
out=$(run); check "a page answered in the list's place is a repository not read" $? 1 "$out" "acme/lib: could not be read"
[[ "$out" != *"advisory-feeds: OK"* ]]; check "  never told as read" $? 0 "$out" ""
echo '{"message":"moved"}' > "$TMPDIR/feeds/acme__lib.json"
out=$(run); check "  nor is JSON that is no list" $? 1 "$out" "acme/lib: could not be read"
: > "$TMPDIR/feeds/acme__lib.json"
out=$(run); check "  nor an empty answer" $? 1 "$out" "acme/lib: could not be read"
one GHSA-nnnn-nnnn-nnnn '"all of them"'
out=$(run); check "  nor a list whose entries are not of the shape known" $? 1 "$out" "acme/lib: could not be read"
feed acme/lib "GHSA-oooo-oooo-oooo|acme/lib|<= 2.3.4"
out=$(NOTICE="A new release of gh is available" run); check "a notice beside a list hides nothing of it" $? 3 "$out" "GHSA-oooo-oooo-oooo"
{ cat "$TMPDIR/feeds/acme__lib.json"; echo '[]'; } > "$TMPDIR/pages"; cat "$TMPDIR/pages" > "$TMPDIR/feeds/acme__lib.json"
out=$(run); check "  nor does a second page" $? 3 "$out" "GHSA-oooo-oooo-oooo"

printf '{"packages":[{"name":"acme/lib","version":"2.3.4","source":{"url":"https://github.com/acme/lib.git"}},"cut"],"packages-dev":[]}\n' > "$TMPDIR/composer.lock"
feed acme/lib
out=$(run); check "a lock read only in part reads nothing and fails" $? 2 "$out" "could not be read whole"

lock "acme/lib@2.0.0@acme/lib" "gone/lib@1.0.0@gone/lib"
feed acme/lib
out=$(run); check "a repository that cannot be read fails the run" $? 1 "$out" "gone/lib: could not be read"
[[ "$out" != *"advisory-feeds: OK"* ]]; check "  and is never told as read" $? 0 "$out" ""

printf '{"packages":[],"packages-dev":[]}\n' > "$TMPDIR/composer.lock"
out=$(run); check "a lock naming no GitHub package reads nothing and fails" $? 2 "$out" "found no package"

# npm's half (--npm): web/package-lock.json names no repository, so each package's comes from what its own version says
# in npm's registry, a stand-in here, or from npm-repositories.txt where that is missing or wrong.
mkdir -p "$TMPDIR/registry"
cat > "$TMPDIR/bin/curl" <<EOF
#!/usr/bin/env bash
status=0
for url in "\$@"; do
  [[ "\$url" == https://registry.npmjs.org/* ]] || continue
  f="$TMPDIR/registry/\${url#https://registry.npmjs.org/}"
  if [[ -f "\$f" ]]; then cat "\$f"; else echo "curl: (22) The requested URL returned error: 404" >&2; status=22; fi
done
exit \$status
EOF
chmod +x "$TMPDIR/bin/curl"
manifest() { # name, version, its repository as JSON
  mkdir -p "$TMPDIR/registry/${1/\//%2f}"
  printf '{"name":"%s","version":"%s","repository":%s}' "$1" "$2" "$3" > "$TMPDIR/registry/${1/\//%2f}/$2"
}
npmlock() { # path under node_modules@version …
  local entries=() item
  for item in "$@"; do entries+=("\"node_modules/${item%@*}\":{\"version\":\"${item##*@}\"}"); done
  local joined; joined=$(IFS=,; echo "${entries[*]}")
  printf '{"packages":{"":{"name":"ours","version":"0.1.0"},%s}}\n' "$joined" > "$TMPDIR/package-lock.json"
}
npmfeed() { feed "$@"; sed -i 's/"ecosystem":"composer"/"ecosystem":"npm"/g' "$TMPDIR/feeds/${1/\//__}.json"; }
npm() { rm -f "$TMPDIR/asked"; touch "$TMPDIR/ignore" "$TMPDIR/repositories"; env PATH="$TMPDIR/bin:$PATH" bash "$SCRIPT" --npm "$TMPDIR/package-lock.json" "$TMPDIR/ignore" "$TMPDIR/repositories" 2>&1; }

npmlock "@acme/lib@2.3.4" "tool@1.0.0"
manifest @acme/lib 2.3.4 '{"type":"git","url":"git+https://github.com/acme/lib.git","directory":"packages/lib"}'
manifest tool 1.0.0 '"beta/tool"'
npmfeed acme/lib; npmfeed beta/tool
out=$(npm); check "npm: nothing reaching the locked versions passes" $? 0 "$out" "advisory-feeds: OK — 2 repositories"
check "  every repository the registry names is read, whichever way it is written" 0 0 "$(sort "$TMPDIR/asked" | tr '\n' ' ')" "acme/lib beta/tool"
for written in 'git://github.com/acme/lib.git' 'git+ssh://git@github.com/acme/lib.git' 'git@github.com:acme/lib.git' 'https://github.com/acme/lib/tree/main/packages/lib' 'github:acme/lib' 'https://github.com/acme/lib#readme'; do
  manifest @acme/lib 2.3.4 "{\"url\":\"$written\"}"
  npm > /dev/null; check "  $written too" 0 0 "$(sort "$TMPDIR/asked" | tr '\n' ' ')" "acme/lib beta/tool"
done
npmfeed acme/lib "GHSA-pppp-pppp-pppp|@acme/lib|<= 2.3.4"
out=$(npm); check "npm: an advisory reaching a locked version fails" $? 3 "$out" "GHSA-pppp-pppp-pppp @acme/lib 2.3.4 (<= 2.3.4)"
feed acme/lib "GHSA-pppp-pppp-pppp|@acme/lib|<= 2.3.4"
out=$(npm); check "  Composer's of the same name leaves npm's alone" $? 0 "$out" "advisory-feeds: OK"
npmfeed acme/lib "GHSA-pppp-pppp-pppp||<= 2.3.4"
out=$(npm); check "  one naming no npm package is said" $? 1 "$out" "names no npm package (acme/lib)"

# A package locked before its release: 2.0.0-beta.2 is below 2.0.0, above 2.0.0-beta.1 and beside 1.x.
prerelease() { # expected status, locked version, range, words
  npmlock "@acme/lib@$2" "tool@1.0.0"; manifest @acme/lib "$2" '{"url":"https://github.com/acme/lib"}'
  npmfeed acme/lib "GHSA-pppp-pppp-pppp|@acme/lib|$3"
  out=$(npm); check "npm: $2 $4 « $3 »" $? "$1" "$out" "advisory-feeds"
}
prerelease 3 2.0.0-beta.2 "< 2.0.0" "is below its release, so in"
prerelease 0 2.0.0-beta.2 ">= 2.0.0" "is not in"
prerelease 0 2.0.0-beta.2 "<= 1.9.9" "is not in"
prerelease 3 2.0.0-beta.2 ">= 2.0.0-alpha.6, < 2.0.0-beta.10" "is in"
prerelease 0 2.0.0-beta.10 "< 2.0.0-beta.2" "is not in"
prerelease 0 2.0.0-beta.2 "<= 2.0.0-alpha.6" "is not in"
prerelease 0 2.0.0 "< 2.0.0-rc.1" "is not in"
prerelease 3 2.0.0 ">= 2.0.0-rc.1" "is in"
prerelease 3 2.0.0-RC1 "< 2.0.0" "is below its release, so in"
prerelease 0 2.0.0-RC1 ">= 2.0.0" "is not in"
prerelease 0 2.0.0 "< 2.0.0-RC1" "is not in"
prerelease 3 2.0.0-beta2 "< 2.0.0-RC1" "is in"
prerelease 3 2.0.0-beta "< 2.0.0-beta.1" "is in"
prerelease 3 2.0.0+build5 "<= 2.0.0" "is in"
prerelease 3 2.0.0+build.5 "<= 2.0.0" "is in"
prerelease 0 2.0.0 "< 2.0.0+build.5" "is not in"

# A maintainer types a range by hand, as npm writes one or as it comes: every form below is one npm's own packages publish.
prerelease 3 22.0.1 ">= 22.0.0-next.0 < 22.0.2" "is between bounds with no comma,"
prerelease 0 22.3.4 ">= 22.0.0-next.0 < 22.0.2" "is past bounds with no comma,"
prerelease 3 7.2.0 "< 6.28.1; 7.0.0 < 7.29.1; 8.0.0 < 8.10.2" "is in the second of the ranges a semicolon parts,"
prerelease 0 8.14.1 "< 6.28.1; 7.0.0 < 7.29.1; 8.0.0 < 8.10.2" "is in none of the ranges a semicolon parts,"
prerelease 3 3.0.1 "<=2.4.0; 3.0.0<= 3.1.0" "is in, with no space before the sign,"
prerelease 3 3.0.1 ">=5.0.0 <5.0.5, >=3.0.0 < 3.0.2, >=2.0.0 <2.0.3" "is in the second range of a list by commas,"
prerelease 3 1.7.0 ">= 2.0.0, < 2.1.1, >= 1.0.0, < 1.8.4" "is in the second, every bound parted by a comma,"
prerelease 3 2.0.5 "< 1.8.4, >= 2.0.0, < 2.1.1" "is in the second, the first with no lower bound,"
prerelease 0 1.9.0 "< 1.8.4, >= 2.0.0, < 2.1.1" "is between the two,"
prerelease 3 1.2.4 "1.2.3, 1.2.4" "is in a list of versions,"
prerelease 3 4.0.0 "< 5.0.0, >= 3.0.0" "is in, the upper bound first,"
prerelease 0 2.0.0 "< 5.0.0, >= 3.0.0" "is not in, the upper bound first,"
prerelease 3 7.29.14 "7.0.0 - 7.29.14" "is in, both ends counted,"
prerelease 0 7.29.15 "7.0.0 - 7.29.14, 8.0.0 - 8.0.3" "is not in"
prerelease 3 8.0.2 "7.0.0 - 7.29.14, 8.0.0 - 8.0.3" "is in the second"
prerelease 3 2.0.5 "=>2.0.0, =<2.1.0" "is in, the signs turned round,"
prerelease 3 8.0.0 "==8.0.0" "is it,"
prerelease 3 3.4.1 "≤ 3.4.1  " "is in"
prerelease 3 1.0.0 "*" "is in, as every version is,"
prerelease 3 5.3.1 "5.x" "is in"
prerelease 0 6.0.0 "5.x" "is not in"
prerelease 1 9.0.0 "5.x (confirmed on 5.3.1)" "is not told by words,"
prerelease 1 9.0.0 "<=5 1.4" "is not told by a sign left out,"
prerelease 1 9.0.0 "<= 5.x" "is not told by a bound with no number,"
prerelease 1 9.0.0 "7.3.27-7.3.33" "is not told by what may be a range or a version,"
prerelease 1 9.0.0 "<= lib@6.0.0-rc.1" "is not told by a name in the range,"
prerelease 1 9.0.0 "all versions" "is not told by words,"

npmlock "@acme/lib@3.0.0" "tool@1.0.0" "tool/node_modules/@acme/lib@2.3.4"
manifest @acme/lib 3.0.0 '{"url":"https://github.com/acme/lib"}'
npmfeed acme/lib "GHSA-pppp-pppp-pppp|@acme/lib|<= 2.3.4"
out=$(npm); check "npm: a second version of a package, locked under another, is read too" $? 3 "$out" "GHSA-pppp-pppp-pppp @acme/lib 2.3.4"
npmfeed acme/lib

manifest tool 1.0.0 '{"url":"git+https://gitlab.com/beta/tool.git"}'
out=$(npm); check "npm: a package naming no repository of GitHub is said, never passed over" $? 1 "$out" "tool: names no repository of GitHub"
printf '# corrections\ntool beta/tool its registry entry names a mirror\n' > "$TMPDIR/repositories"
out=$(npm); check "  until npm-repositories.txt names the right one" $? 0 "$out" "2 repositories"
printf 'tool - GitLab publishes no list of advisories\n' > "$TMPDIR/repositories"
out=$(npm); check "  or says no list exists, which the run then tells as a gap" $? 0 "$out" "tool: not read, GitLab publishes no list of advisories"
printf 'tool -\n' > "$TMPDIR/repositories"
out=$(npm); check "  never without its reason" $? 1 "$out" "tool: npm-repositories.txt gives no reason"
printf 'tool beta/tool a mirror\nleft-pad beta/pad gone since\n' > "$TMPDIR/repositories"
out=$(npm); check "  and a line for a package no longer locked is said" $? 1 "$out" "left-pad: npm-repositories.txt names it, and it is no longer locked"
: > "$TMPDIR/repositories"

rm "$TMPDIR/registry/tool/1.0.0"
out=$(npm); check "npm: a package the registry does not answer for is said" $? 1 "$out" "tool@1.0.0: the registry did not answer for it"
manifest tool 1.0.0 '{"url":"https://github.com/moved/away"}'
out=$(npm); check "npm: a repository that cannot be read names the packages that named it" $? 1 "$out" "moved/away: could not be read (gh: Not Found (HTTP 404)), named by tool"
printf '{"packages":{"":{"name":"ours"}}}\n' > "$TMPDIR/package-lock.json"
out=$(npm); check "npm: a lock naming no package reads nothing and fails" $? 2 "$out" "found no package"

echo "advisory feeds: $pass passed, $fail failed"
((fail == 0))
