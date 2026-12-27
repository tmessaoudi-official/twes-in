#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What is newer than what the tree pins (make outdated; .github/workflows/outdated.yml, weekly; docs/UPDATE.md § « Find
# what is out of date »): every direct Composer and npm package, npm override, Docker image, GitHub action and tool a
# Dockerfile fetches, each read from its own registry against its pin. It lists and never bumps: a bump is a change made
# by hand, with its notices, its copies and the gate. What it prints ends in the plan row that names the bumps to make.
#   newest   the highest release: never a pre-release; for a package of npm never past its « latest », and for an image
#            or a tag never another shape (18.7-trixie is compared with 19.1-trixie, not with 19-alpine), so a base
#            image's next distribution (trixie to forky) is not seen here
#   held     a version .outdatedhold names, with the reason it cannot be taken yet and a date not passed: the newest one
#            not held is listed in its place
#   gone     a package its author abandoned or deprecated is said too, newer version or not
# Not read, and said so: the Debian packages infra/postgres/Dockerfile pins (apt-cache policy, in that image).
#   exit 0  everything was read, whatever is newer
#   exit 1  a registry, a pin or a version could not be read: the list says nothing of those
#   exit 2  usage, or a tool missing
# Usage: outdated.sh [.outdatedhold]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
bash "$root/scripts/lib/host-needs.sh" outdated curl jq || exit 2
(($# <= 1)) || { echo "Usage: outdated.sh [.outdatedhold]" >&2; exit 2; }
holds=${1:-$root/.outdatedhold}
work=$(mktemp -d) || exit 1; trap 'rm -rf "$work"' EXIT
unread=() pins=()

get() { curl -fsSL --max-time 60 --retry 2 "$@"; }

# Each reads what registry $1's kind holds of $2 into versions, one a line; and, on a line « gone », that it is given up.
packagist() {
  get "https://repo.packagist.org/p2/$1.json" \
    | jq -er --arg n "$1" '.packages[$n] | (.[].version), (.[0].abandoned // false | if . then "gone " + (if type == "string" then "its author names " + . + " in its place" else "abandoned by its author" end) else empty end)'
}
npm() {
  get -H 'Accept: application/vnd.npm.install-v1+json' "https://registry.npmjs.org/${1/\//%2f}" \
    | jq -er 'def n: split(".") | map(tonumber? // 0); ."dist-tags".latest as $l | (.versions | keys[] | select((contains("-") | not) and (n <= ($l | n)))), (.versions[$l].deprecated // empty | "gone " + gsub("\\s+"; " "))'
}
docker_hub() {
  local token; token=$(get "https://auth.docker.io/token?service=registry.docker.io&scope=repository:$1:pull" | jq -er .token) || return 1
  get -H "Authorization: Bearer $token" "https://registry-1.docker.io/v2/$1/tags/list" | jq -er '.tags[]'
}
image() {
  case "$1" in
    mcr.microsoft.com/*) get "https://mcr.microsoft.com/v2/${1#*/}/tags/list" | jq -er '.tags[]' ;;
    *.*/*) echo "no reader for the registry of $1" >&2; return 1 ;;
    */*) docker_hub "$1" ;;
    *) docker_hub "library/$1" ;;
  esac
}
repository() { GIT_TERMINAL_PROMPT=0 git ls-remote --tags --refs "https://github.com/$1" | sed -n 's|.*refs/tags/||p'; }

# The pins, « <registry's kind> <name> <version> <file> ».
while read -r name version; do pins+=("packagist $name $version api/composer.json"); done < <(
  jq -r --slurpfile lock "$root/api/composer.lock" '
    ([$lock[0].packages[], $lock[0]."packages-dev"[]] | map({(.name): .version}) | add) as $locked
    | (.require + (."require-dev" // {})) | keys[] | select(contains("/")) | "\(.) \($locked[.] // "-")"' "$root/api/composer.json")
while read -r name version; do pins+=("npm $name $version web/package.json"); done < <(
  jq -r --slurpfile lock "$root/web/package-lock.json" '
    (((.dependencies // {}) + (.devDependencies // {})) | keys[] | "\(.) \($lock[0].packages["node_modules/" + .].version // "-")"),
    ((.overrides // {}) | [paths(strings) as $p | "\($p[-1]) \(getpath($p))"] | unique[])' "$root/web/package.json")
versions=$(bash "$root/scripts/versions.sh") || { echo "outdated: scripts/versions.sh could not read the pins" >&2; exit 1; }
while read -r kind name version file; do pins+=("$kind $name $version $file"); done < <(awk '
  /^[^ ]/ { part = $1 " " $2; next }
  part ~ /^Images/ && NF >= 2 { ref = $1; sub(/@sha256:.*/, "", ref); at = match(ref, /:[^:\/]*$/); print "image", substr(ref, 1, at - 1), substr(ref, at + 1), $2 }
  part ~ /^CI/ && NF >= 3 { split($1, p, "/"); print "repository", p[1] "/" p[2], $2, ".github/workflows" }
  $1 == "supercronic" { print "repository", "aptible/supercronic", $NF, $(NF - 1) }
  $1 == "rclone" { print "repository", "rclone/rclone", $NF, $(NF - 1) }
  $1 == "PSSCRIPTANALYZER_VERSION" { print "repository", "PowerShell/PSScriptAnalyzer", $3, $2 }' <<<"$versions" | sort -u)
listed=$(printf '\n%s' "${pins[@]}")
for kind in packagist npm image repository; do
  [[ "$listed" == *$'\n'"$kind "* ]] || unread+=("no pin of the kind « $kind » was found: the file that holds them is no longer read as it is laid out")
done

# Each source asked once, eight at a time: a pin held in several files is one question.
mapfile -t sources < <(printf '%s\n' "${pins[@]}" | cut -d' ' -f1,2 | sort -u)
for i in "${!sources[@]}"; do
  ((i % 8 || i == 0)) || wait
  read -r kind name <<<"${sources[i]}"
  { "$kind" "$name" > "$work/$i" 2> "$work/$i.why" && [[ -s "$work/$i" ]] && : > "$work/$i.read"; } &
done
wait

# « <name>@<version> exp:YYYY-MM-DD » and its reason on the comment lines below it, read again from its date on. The
# version holds everything beneath it: typescript@7 holds 7.0.2.
held=() today=$(date -u +%F)
if [[ -f "$holds" ]]; then
  while read -r id exp _; do
    [[ -z "$id" || "$id" == \#* ]] && continue
    if [[ ! "$id" =~ ^.+@v?[0-9] || ! "$exp" =~ ^exp:[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then unread+=("$(basename "$holds"): « $id $exp » is not <name>@<version> exp:YYYY-MM-DD"); continue; fi
    [[ "${exp#exp:}" < "$today" ]] || held+=("$id")
  done < "$holds"
fi

newer=() kept=() gone=()
declare -A seen=()
for pin in "${pins[@]}"; do
  read -r kind name version file <<<"$pin"
  i=0; while [[ "${sources[i]}" != "$kind $name" ]]; do i=$((i + 1)); done
  if [[ ! -e "$work/$i.read" ]]; then
    [[ -n "${seen[$kind $name]:-}" ]] || unread+=("$name ($file): $(sed -n 1p "$work/$i.why" | cut -c1-160)")
    seen[$kind $name]=1; continue
  fi
  if [[ -z "${seen[$kind $name]:-}" ]]; then
    why=$(sed -n 's/^gone //p' "$work/$i" | sed -n 1p); [[ -z "$why" ]] || gone+=("$name ($file): $why")
  fi
  seen[$kind $name]=1
  answer=$(jq -Rrn --arg kind "$kind" --arg name "$name" --arg pin "$version" --args '
    def numbers: [scan("[0-9]+") | tonumber];
    def shape: gsub("[0-9]+"; "N");
    def plain: ltrimstr("v");
    def package: $kind == "packagist" or $kind == "npm";
    ($ARGS.positional | map(select(startswith($name + "@")) | ltrimstr($name + "@") | plain)) as $holds
    | ([inputs | select(startswith("gone ") | not)
        | select(if package then plain | test("^[0-9]+([.][0-9]+)*$") else shape == ($pin | shape) end)] | unique_by(numbers)) as $all
    | (if package and ($pin | plain | test("^[0-9]+([.][0-9]+)*$") | not) then "unreadable" else empty end),
      ($all | map(select(numbers > ($pin | numbers))) as $past
        | ($past | map(select(plain as $v | $holds | any(. as $h | $v == $h or ($v | startswith($h + ".")) or ($v | startswith($h + "-"))) | not))) as $free
        | (if ($free | length) > 0 then "newer " + ($free | max_by(numbers)) else empty end),
          (if ($past | length) > ($free | length) then "held " + (($past - $free) | max_by(numbers)) else empty end)),
      (if ($all | length) == 0 then "unreadable" else empty end)' "${held[@]}" < "$work/$i" 2>"$work/$i.why") || answer=unreadable
  while read -r what version_there; do
    case "$what" in
      newer) newer+=("$name $version $version_there $file") ;;
      held) kept+=("$name $version $version_there $file") ;;
      unreadable) unread+=("$name ($file): its pin « $version » is like no version its registry lists") ;;
    esac
  done <<<"$answer"
done

table() { # the lines « <name> <pinned> <newest> <file> », the files of one pin joined
  echo "| What | Pinned | Newest | Where |"; echo "|---|---|---|---|"
  printf '%s\n' "$@" | sort -u | awk '{ k = $1 " | " $2 " | " $3; if (!(k in at)) { order[++n] = k; at[k] = $4 } else at[k] = at[k] ", " $4 }
    END { for (i = 1; i <= n; i++) print "| " order[i] " | " at[order[i]] " |" }'
}
echo "outdated: ${#sources[@]} packages, images, actions and tools read, on $today"
if ((${#newer[@]})); then echo; echo "Newer, to take (docs/UPDATE.md):"; echo; table "${newer[@]}"; else echo; echo "Nothing newer to take."; fi
if ((${#kept[@]})); then echo; echo "Newer, held by .outdatedhold:"; echo; table "${kept[@]}"; fi
if ((${#gone[@]})); then echo; echo "Given up by its author:"; echo; printf -- '- %s\n' "${gone[@]}"; fi
echo; echo "Not read here: the Debian packages infra/postgres/Dockerfile pins (docs/UPDATE.md says where)."
if ((${#newer[@]})); then
  echo; echo "The plan row:"; echo
  echo "| - | Bump what is newer on $today: $(printf '%s\n' "${newer[@]}" | awk '!s[$1, $3]++ { printf "%s%s %s → %s", n++ ? ", " : "", $1, $2, $3 }') | S | todo | - | docs/UPDATE.md |"
fi
if ((${#unread[@]})); then
  echo; echo "outdated: FAIL — ${#unread[@]} could not be read, of which this says nothing:"
  printf -- '- %s\n' "${unread[@]}"; exit 1
fi
