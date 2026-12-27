#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The list of what is newer than the tree's pins (scripts/outdated.sh), over a tree of its own, its registries answered
# by stand-ins for curl and git: the highest release of a pin's own shape, a version held by .outdatedhold, a package
# given up, and a registry, a pin or a hold that cannot be read said rather than passed over.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
lacks() { [[ "$2" != *"$3"* ]]; check "$1" $? 0 "$2" ""; }

tree=$TMPDIR/tree answers=$TMPDIR/answers
mkdir -p "$tree/scripts/lib" "$tree/api" "$tree/web" "$TMPDIR/bin" "$answers"
cp "$ROOT/scripts/outdated.sh" "$tree/scripts/"; cp "$ROOT/scripts/lib/host-needs.sh" "$tree/scripts/lib/"
# curl answers answers/<the address, every other sign a dash>, or fails as it does on a 404; what it is asked is written down.
cat > "$TMPDIR/bin/curl" <<STUB
#!/usr/bin/env bash
echo "\${!#}" >> "$TMPDIR/asked"
f="$answers/\$(printf '%s' "\${!#}" | tr -c 'A-Za-z0-9.' -)"
[[ -s "\$f" ]] && cat "\$f" || { echo "curl: (22) The requested URL returned error: 404" >&2; exit 22; }
STUB
cat > "$TMPDIR/bin/git" <<STUB
#!/usr/bin/env bash
f="$answers/\$(printf '%s' "\${!#}" | tr -c 'A-Za-z0-9.' -)"
[[ -s "\$f" ]] && cat "\$f" || { echo "fatal: repository not found" >&2; exit 128; }
STUB
chmod +x "$TMPDIR/bin/curl" "$TMPDIR/bin/git"
answer() { cat > "$answers/$(printf '%s' "$1" | tr -c 'A-Za-z0-9.' -)"; }
silent() { answer "$1" < /dev/null; } # the address no longer answers
composer() { # name, then its versions; ABANDONED as Packagist writes it
  local name=$1; shift
  jq -n --arg n "$name" --argjson a "${ABANDONED:-null}" '{packages: {($n): ($ARGS.positional | map({version: .}) | if $a then .[0].abandoned = $a else . end)}}' --args "$@" \
    | answer "https://repo.packagist.org/p2/$name.json"
}
npm() { # name, its « latest », then its versions; DEPRECATED on the latest
  local name=$1 latest=$2; shift 2
  jq -n --arg l "$latest" --arg d "${DEPRECATED:-}" '{"dist-tags": {latest: $l}, versions: ($ARGS.positional | map({(.): (if . == $l and $d != "" then {deprecated: $d} else {} end)}) | add)}' --args "$@" \
    | answer "https://registry.npmjs.org/${name/\//%2f}"
}
hub() { # repository, then its tags
  local name=$1; shift
  echo '{"token":"t"}' | answer "https://auth.docker.io/token?service=registry.docker.io&scope=repository:$name:pull"
  jq -n '{tags: $ARGS.positional}' --args "$@" | answer "https://registry-1.docker.io/v2/$name/tags/list"
}
tags() { local name=$1; shift; printf 'abc\trefs/tags/%s\n' "$@" | answer "https://github.com/$name"; }

# A tree with every pin at its newest, each case then moving one registry.
fresh() {
  : > "$TMPDIR/hold"
  echo '{"require":{"php":">=8.6","ext-intl":"*","acme/lib":"^2.3"},"require-dev":{"acme/tool":"^1.0"}}' > "$tree/api/composer.json"
  echo '{"packages":[{"name":"acme/lib","version":"v2.3.4"}],"packages-dev":[{"name":"acme/tool","version":"1.0.0"}]}' > "$tree/api/composer.lock"
  echo '{"dependencies":{"@ng/core":"^22.3.4"},"devDependencies":{"typescript":"~6.0.2"},"overrides":{"js-yaml":"4.3.3","@hey/shared":{"semver":"7.8.6"}}}' > "$tree/web/package.json"
  echo '{"packages":{"node_modules/@ng/core":{"version":"22.3.4"},"node_modules/typescript":{"version":"6.0.3"}}}' > "$tree/web/package-lock.json"
  cat > "$tree/scripts/versions.sh" <<'PINS'
cat <<'LIST'
Images (docker)
  caddy:2.11.9-alpine@sha256:003a compose.yaml                     
  caddy:2.11.9-alpine@sha256:003a compose.onprem.yaml                     
  postgres:18.7-trixie                     compose.yaml                     
  mcr.microsoft.com/dotnet/sdk:11.0-resolute@sha256:d50f infra/powershell/Dockerfile      

Runtimes
  PSSCRIPTANALYZER_VERSION                 infra/powershell/Dockerfile      1.25.0
  supercronic (backup image)               infra/postgres/Dockerfile        v0.2.52
  rclone (backup image)                    infra/postgres/Dockerfile        v1.76.1

CI actions (every workflow, pinned by commit; the release tag beside it)
  actions/cache/restore                    v6.1.0                           55cc
  actions/cache/save                       v6.1.0                           55cc
LIST
PINS
  composer acme/lib v2.3.4 v2.3.3; composer acme/tool 1.0.0
  npm @ng/core 22.3.4 22.3.3 22.3.4; npm typescript 6.0.3 6.0.3; npm js-yaml 4.3.3 4.3.3; npm semver 7.8.6 7.8.6
  hub library/caddy 2.11.9-alpine latest; hub library/postgres 18.7-trixie 18.7-alpine
  jq -n '{tags: ["11.0-resolute"]}' | answer "https://mcr.microsoft.com/v2/dotnet/sdk/tags/list"
  tags PowerShell/PSScriptAnalyzer 1.25.0; tags aptible/supercronic v0.2.52; tags rclone/rclone v1.76.1; tags actions/cache v6 v6.1.0
}
run() { : > "$TMPDIR/asked"; PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/outdated.sh" "$TMPDIR/hold" 2>&1; }

echo "outdated"
fresh; out=$(run); check "every pin at its newest: nothing to take" $? 0 "$out" "Nothing newer to take."
check "  every kind read, PHP and its extensions aside" 0 0 "$out" "outdated: 13 packages, images, actions and tools read"
lacks "  and no plan row" "$out" "The plan row"
check "  a pin held in two files asked once" "$(grep -c 'library/caddy/tags' "$TMPDIR/asked")" 1 "" ""
check "what is not read is said" 0 0 "$out" "Not read here: the Debian packages"

fresh; composer acme/lib v2.10.0 v2.9.0 v2.3.4 v3.0.0-beta1; out=$(run); check "a Composer package's newer release" $? 0 "$out" "| acme/lib | v2.3.4 | v2.10.0 | api/composer.json |"
check "  in the plan row" 0 0 "$out" "acme/lib v2.3.4 → v2.10.0 | S | todo |"
lacks "  never its pre-release" "$out" "beta"
fresh; composer acme/tool 1.0.1; out=$(run); check "a development package too" $? 0 "$out" "| acme/tool | 1.0.0 | 1.0.1 |"
fresh; npm @ng/core 22.4.0 22.3.4 22.4.0 23.0.0 23.0.0-next.1; out=$(run); check "an npm package's newer release, its scope read" $? 0 "$out" "| @ng/core | 22.3.4 | 22.4.0 | web/package.json |"
lacks "  never past what its author calls the latest" "$out" "23.0.0"
fresh; npm js-yaml 4.3.4 4.3.4; out=$(run); check "an npm override" $? 0 "$out" "| js-yaml | 4.3.3 | 4.3.4 |"
fresh; npm semver 7.9.0 7.9.0; out=$(run); check "  one inside another package's" $? 0 "$out" "| semver | 7.8.6 | 7.9.0 |"

fresh; hub library/caddy 2.11.9-alpine 2.12.0-alpine 2.13.0 3.0.0-beta.1-alpine; out=$(run)
check "an image's newer tag of its own shape, every file named" $? 0 "$out" "| caddy | 2.11.9-alpine | 2.12.0-alpine | compose.onprem.yaml, compose.yaml |"
lacks "  no other shape" "$out" "2.13.0"
check "  once in the plan row" "$(grep -o 'caddy 2.11.9-alpine → 2.12.0-alpine' <<<"$out" | grep -c .)" 1 "" ""
fresh; jq -n '{tags: ["11.0-resolute", "11.1-resolute"]}' | answer "https://mcr.microsoft.com/v2/dotnet/sdk/tags/list"
out=$(run); check "an image of Microsoft's registry" $? 0 "$out" "| mcr.microsoft.com/dotnet/sdk | 11.0-resolute | 11.1-resolute |"
fresh; tags actions/cache v6 v6.1.0 v7 v7.0.0; out=$(run); check "an action's newer release, never its moving tag" $? 0 "$out" "| actions/cache | v6.1.0 | v7.0.0 | .github/workflows |"
fresh; tags aptible/supercronic v0.2.52 v0.2.53; out=$(run); check "a tool a Dockerfile fetches" $? 0 "$out" "| aptible/supercronic | v0.2.52 | v0.2.53 | infra/postgres/Dockerfile |"
fresh; tags rclone/rclone v1.76.1 v1.77.0; out=$(run); check "  the other one" $? 0 "$out" "| rclone/rclone | v1.76.1 | v1.77.0 | infra/postgres/Dockerfile |"

fresh; npm typescript 7.1.2 6.0.3 7.0.1 7.1.2; echo 'typescript@7 exp:2099-01-01' > "$TMPDIR/hold"
out=$(run); check "a held version is set apart" $? 0 "$out" "Newer, held by .outdatedhold:"
check "  the newest of them" 0 0 "$out" "| typescript | 6.0.3 | 7.1.2 |"
check "  and nothing to take" 0 0 "$out" "Nothing newer to take."
fresh; npm typescript 7.1.2 6.0.3 6.0.4 7.1.2; echo 'typescript@7 exp:2099-01-01' > "$TMPDIR/hold"
out=$(run); check "the newest not held is still to take" $? 0 "$out" "typescript 6.0.3 → 6.0.4 | S"
fresh; hub library/postgres 18.7-trixie 18.8-trixie 19.0-trixie; echo 'postgres@19 exp:2099-01-01' > "$TMPDIR/hold"
out=$(run); check "an image's major held, its patch not" $? 0 "$out" "postgres 18.7-trixie → 18.8-trixie | S"
fresh; npm typescript 7.1.2 6.0.3 7.1.2; echo 'typescript@7 exp:2020-01-01' > "$TMPDIR/hold"
out=$(run); check "a hold past its date holds nothing" $? 0 "$out" "typescript 6.0.3 → 7.1.2 | S"
fresh; npm typescript 7.1.2 6.0.3 7.1.2; echo 'typescript@7' > "$TMPDIR/hold"
out=$(run); check "a hold without a date is refused" $? 1 "$out" "is not <name>@<version> exp:YYYY-MM-DD"

fresh; ABANDONED='"acme/next"' composer acme/lib v2.3.4; out=$(run); check "a package its author gave up" $? 0 "$out" "- acme/lib (api/composer.json): its author names acme/next in its place"
fresh; ABANDONED=true composer acme/lib v2.3.4; out=$(run); check "  without naming another" $? 0 "$out" "- acme/lib (api/composer.json): abandoned by its author"
fresh; DEPRECATED="use  the other" npm js-yaml 4.3.3 4.3.3; out=$(run); check "  an npm package deprecated" $? 0 "$out" "- js-yaml (web/package.json): use the other"

fresh; silent "https://repo.packagist.org/p2/acme/lib.json"; composer acme/tool 1.0.1; out=$(run); check "a registry that does not answer fails" $? 1 "$out" "- acme/lib (api/composer.json): curl: (22)"
check "  the rest still listed" 0 0 "$out" "| acme/tool | 1.0.0 | 1.0.1 |"
fresh; silent "https://github.com/actions/cache"; out=$(run); check "  a repository's tags too" $? 1 "$out" "- actions/cache (.github/workflows): fatal: repository not found"
fresh; echo '<html>' | answer "https://registry-1.docker.io/v2/library/caddy/tags/list"; out=$(run); check "  a page in the list's place too" $? 1 "$out" "- caddy (compose"
fresh; hub library/postgres 19-alpine; out=$(run); check "a pin like no tag listed fails" $? 1 "$out" "its pin « 18.7-trixie » is like no version its registry lists"
fresh; echo '{"packages":[],"packages-dev":[]}' > "$tree/api/composer.lock"; out=$(run); check "a package the lock does not hold fails" $? 1 "$out" "- acme/lib (api/composer.json): its pin « - »"
fresh; sed -i '/actions\/cache/d; /PSSCRIPT\|supercronic\|rclone/d' "$tree/scripts/versions.sh"
out=$(run); check "a kind with no pin left fails" $? 1 "$out" "no pin of the kind « repository » was found"
fresh; echo 'exit 1' > "$tree/scripts/versions.sh"; out=$(run); check "pins that cannot be read fail" $? 1 "$out" "could not read the pins"
fresh; out=$(PATH="$TMPDIR/bin:$PATH" bash "$tree/scripts/outdated.sh" a b 2>&1); check "one argument at most" $? 2 "$out" "Usage: outdated.sh"

echo "outdated: $pass passed, $fail failed"; ((fail == 0))
