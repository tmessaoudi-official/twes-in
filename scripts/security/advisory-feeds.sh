#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly read of the maintainers' own advisories (.github/workflows/advisory-feeds.yml; docs/UPDATE.md): composer audit
# reads GitHub's reviewed database, and an advisory a maintainer publishes on its repository reaches it only once GitHub
# reviews it, which may never happen (API Platform's and webauthn-framework's of November 2026 never did). This reads the
# published advisories of every repository a package of api/composer.lock comes from, and of the monorepos that publish
# for their split packages (ADVISORY_EXTRA_REPOS, the three below unless set), matches each against every locked package
# by name, and fails on one whose range holds the locked version, unless .advisoryignore names it with its verdict and a
# date not yet passed (exp:YYYY-MM-DD, after which it fails again), as .trivyignore does for the images.
# With --npm, the same for web/package-lock.json, which npm audit reads against that same database: this lock names no
# repository, so each package's is the one its locked version names in npm's registry, or, where that is missing or
# wrong, the one npm-repositories.txt gives it. A package whose maintainer publishes no list to read says so there with
# its reason, and the run tells it as a gap each time.
#   exit 0  nothing reaches a locked version outside .advisoryignore
#   exit 3  an advisory reaches one: take the fixed release, or triage it with its verdict
#   exit 1  a repository could not be read, or an advisory could not: one naming no package, or a range in words, is read
#           by a person, whose verdict in .advisoryignore the run then keeps
#   exit 2  usage, or a lock naming no package from GitHub
# Usage: advisory-feeds.sh [composer.lock] [.advisoryignore]     (gh reads GitHub: GH_TOKEN in CI, gh auth on a machine)
#        advisory-feeds.sh --npm [package-lock.json] [.advisoryignore] [npm-repositories.txt]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
ecosystem=composer label=Composer lock=$root/api/composer.lock
if [[ "${1:-}" == --npm ]]; then ecosystem=npm label=npm lock=$root/web/package-lock.json; shift; fi
bash "$root/scripts/lib/host-needs.sh" advisory-feeds curl gh jq || exit 2
# shellcheck source=lib/versions.sh
source "$root/scripts/security/lib/versions.sh"  # compare, within, read_triage, published_advisories, unreadable: shared with runtime-advisories.sh
lock=${1:-$lock} ignore=${2:-$root/.advisoryignore} repositories=${3:-$root/scripts/security/npm-repositories.txt}
[[ -f "$lock" ]] || { echo "advisory-feeds: found no lock at $lock" >&2; exit 2; }
# A split package comes from a read-only repository of its own, and its advisories are published on the monorepo it is
# split from: Symfony's components and contracts (symfony/symfony), its polyfills (symfony/polyfill), webauthn-lib
# (web-auth/webauthn-framework), async-aws's clients (async-aws/aws); Flysystem's adapters are read through
# thephpleague/flysystem, itself locked. GitHub marks no split as such: a split has its issues switched off (some also
# say « [READ ONLY] », symfony/cache does not), so a dependency from a repository without issues names its monorepo here
# (docs/UPDATE.md).
extra=${ADVISORY_EXTRA_REPOS-symfony/symfony symfony/polyfill web-auth/webauthn-framework async-aws/aws}

# `versions` holds each locked package's versions (npm may lock several of one), `wanted` each repository to read with the
# packages naming it. Both locks write a package's name in small letters; an advisory's is typed by hand.
declare -A versions=() wanted=()
nowhere=() gaps=()
want() { # repository, the package naming it
  case " ${wanted[$1]:-} " in *" $2 "*) ;; *) wanted[$1]="${wanted[$1]:+${wanted[$1]} }$2" ;; esac
}
cut_short() { echo "advisory-feeds: $lock could not be read whole: the run would say nothing of the packages left out" >&2; exit 2; }

composer_packages() {
  local packages name ver url archive repo
  packages=$(jq -r '(.packages + (."packages-dev" // []))[] | [(.name | ascii_downcase), .version, (.source.url // ""), (.dist.url // "")] | map(if . == "" then "-" else . end) | @tsv' "$lock") || cut_short
  while IFS=$'\t' read -r name ver url archive; do
    [[ -n "$name" ]] || continue
    versions[$name]=$ver
    repo=$(sed -nE 's|^https://github\.com/([^/]+/[^/]+)/?$|\1|p' <<<"$url"); repo=${repo%.git}
    # Locked with its archive alone, as phpstan is, it names its repository in the archive's address.
    [[ -n "$repo" ]] || repo=$(sed -nE 's|^https://api\.github\.com/repos/([^/]+/[^/]+)/.*$|\1|p' <<<"$archive")
    if [[ -n "$repo" ]]; then want "$repo" "$name"; else nowhere+=("$name: names no repository of GitHub, so its maintainer's advisories are not read"); fi
  done <<<"$packages"
}

npm_packages() {
  local packages answers named name ver url repo why
  local -A corrected=() reason=() answered=()
  while read -r name repo why; do
    [[ -z "$name" || "$name" == \#* ]] && continue
    corrected[$name]=$repo reason[$name]=$why
  done < "$repositories"
  packages=$(jq -r '.packages | to_entries[] | select(.key != "" and (.value.link | not))
    | [(.value.name // (.key | sub("^.*node_modules/"; "")) | ascii_downcase), .value.version] | @tsv' "$lock" | sort -u) || cut_short
  [[ -n "$packages" ]] || return
  # Many addresses a run of curl, one connection kept: a request each would open six hundred. One it does not answer for
  # is missing from the answers, and said below by its name, which curl's own exit does not give.
  answers=$(mktemp) || exit 2
  awk -F'\t' '{ n = $1; gsub("/", "%2f", n); print "https://registry.npmjs.org/" n "/" $2 }' <<<"$packages" | xargs -n 60 curl -fsS --max-time 300 > "$answers"
  named=$(jq -r '[(.name | ascii_downcase), .version, (.repository | if type == "object" then .url else . end // "-" | if . == "" then "-" else . end)] | @tsv' "$answers")
  rm -f "$answers"
  while IFS=$'\t' read -r name ver url; do answered["$name@$ver"]=$url; done <<<"$named"
  while IFS=$'\t' read -r name ver; do
    versions[$name]="${versions[$name]:+${versions[$name]} }$ver"
    if [[ -n "${corrected[$name]:-}" ]]; then
      repo=${corrected[$name]}
      if [[ -z "${reason[$name]}" ]]; then nowhere+=("$name: npm-repositories.txt gives no reason beside « $repo »")
      elif [[ "$repo" == - ]]; then gaps+=("$name: not read, ${reason[$name]}")
      else want "$repo" "$name"; fi
      corrected[$name]=''; reason[$name]=''; answered["$name"]=1; continue
    fi
    [[ -n "${answered[$name]:-}" ]] && continue
    url=${answered["$name@$ver"]:-}
    if [[ -z "$url" ]]; then nowhere+=("$name@$ver: the registry did not answer for it"); continue; fi
    # git+https, git, ssh and scp addresses, a page inside the repository, and npm's own short form for GitHub.
    repo=$(sed -nE 's,^(github:)?([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)$,\2,p; s,^.*github\.com[/:]([^/#]+/[^/#]+)([/#].*)?$,\1,p' <<<"$url" | head -n 1); repo=${repo%.git}
    if [[ -n "$repo" ]]; then want "$repo" "$name"; else nowhere+=("$name: names no repository of GitHub ($url), so its maintainer's advisories are not read: name it in npm-repositories.txt"); fi
  done <<<"$packages"
  for name in "${!corrected[@]}"; do
    [[ -z "${corrected[$name]}" ]] || nowhere+=("$name: npm-repositories.txt names it, and it is no longer locked: take its line out")
  done
}

if [[ "$ecosystem" == npm ]]; then npm_packages; extra=''; else composer_packages; fi
((${#wanted[@]})) || { echo "advisory-feeds: found no package from GitHub in $lock: the run would read nothing" >&2; exit 2; }
for repo in $extra; do wanted[$repo]=${wanted[$repo]:-}; done

declare -A triaged=()
read_triage "$ignore"

found=() problems=() unread=("${nowhere[@]}") read=0 advisories=0 kept=0
declare -A seen=()
for repo in $(printf '%s\n' "${!wanted[@]}" | sort); do
  if ! page=$(published_advisories "$repo"); then unread+=("$repo: could not be read ($page)${wanted[$repo]:+, named by ${wanted[$repo]}}"); continue; fi
  # Each package of the lock's own kind an advisory names, its range beside it. One naming no package at all, or filed
  # under no ecosystem or « other », may be about ours all the same, and goes out as « - »; another kind's is another
  # product's.
  if ! rows=$(jq -r --arg ours "$ecosystem" '.[] | .ghsa_id as $id | (.severity // "-") as $s
      | (if (.summary // "") == "" then "-" else .summary | gsub("[\t\n]"; " ") end) as $t
      | [$id, "-", "null", $s, $t] as $unnamed | (.vulnerabilities // []) as $v
      | if ($v | type) != "array" then error("no list") elif ($v | length) == 0 then $unnamed
        else $v[] | ((.package.ecosystem // "") | ascii_downcase) as $e | ((.package.name // "") | ascii_downcase | gsub("\\s"; "")) as $n
          | if $e == $ours and $n != "" then [$id, $n, (if (.vulnerable_version_range // "") == "" then "null" else .vulnerable_version_range end), $s, $t]
            elif $e == "" or $e == $ours or $e == "other" then $unnamed else empty end
        end | @tsv' <<<"$page" 2>/dev/null); then
    unread+=("$repo: could not be read (an advisory is not in the shape known)"); continue
  fi
  read=$((read + 1)); advisories=$((advisories + $(jq length <<<"$page")))
  while IFS=$'\t' read -r id package range severity summary; do
    [[ -n "$id" ]] || continue
    if [[ "$package" == - ]]; then
      unreadable "$id" "$id names no $label package ($repo): read it, https://github.com/$repo/security/advisories/$id"; continue
    fi
    [[ -n "${versions[$package]:-}" && -z "${seen[$id|$package|$range]:-}" ]] || continue
    seen[$id|$package|$range]=1
    if [[ "$range" == null ]]; then unreadable "$id" "$id names no version range for $package ($repo)"; continue; fi
    for locked in ${versions[$package]}; do
      within "$locked" "$range"; status=$?
      if ((status == 2)); then unreadable "$id" "$id: the range « $range » for $package could not be read ($repo)"; continue; fi
      ((status == 0)) || continue
      if [[ -n "${triaged[$id]:-}" ]]; then kept=$((kept + 1)); continue; fi
      found+=("$id $package $locked ($range) $severity: $summary — https://github.com/$repo/security/advisories/$id")
    done
  done <<<"$rows"
done

if ((${#gaps[@]})); then
  echo "advisory-feeds: ${#gaps[@]} package(s) whose maintainers' advisories no run reads:"
  printf '  %s\n' "${gaps[@]}"
fi
if ((${#found[@]})); then
  echo "advisory-feeds: ${#found[@]} advisory(ies) reach a locked version:"
  printf '  %s\n' "${found[@]}"
  echo "Take the fixed release (docs/UPDATE.md), or triage it into .advisoryignore with its verdict and exp:."
fi
if ((${#unread[@]} + ${#problems[@]})); then
  echo "advisory-feeds: FAIL — what could not be read says nothing of its packages:"
  printf '  %s\n' "${unread[@]}" "${problems[@]}"
  exit 1
fi
((${#found[@]})) && exit 3
printf 'advisory-feeds: OK — %d repositories, %d advisories read, nothing reaches a locked version outside .advisoryignore (%d triaged)\n' \
  "$read" "$advisories" "$kept"
