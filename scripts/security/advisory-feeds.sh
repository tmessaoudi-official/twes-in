#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The weekly read of the maintainers' own advisories (.github/workflows/advisory-feeds.yml; docs/UPDATE.md): composer audit
# reads GitHub's reviewed database, and an advisory a maintainer publishes on its repository reaches it only once GitHub
# reviews it, which may never happen (API Platform's and webauthn-framework's of November 2026 never did). This reads the
# published advisories of every repository a package of api/composer.lock comes from, and of the monorepos that publish
# for their split packages (ADVISORY_EXTRA_REPOS, the three below unless set), matches each against every locked package
# by name, and fails on one whose range holds the locked version, unless .advisoryignore names it with its verdict and a
# date not yet passed (exp:YYYY-MM-DD, after which it fails again), as .trivyignore does for the images.
#   exit 0  nothing reaches a locked version outside .advisoryignore
#   exit 3  an advisory reaches one: take the fixed release, or triage it with its verdict
#   exit 1  a repository could not be read, or an advisory could not: one naming no package, or a range in words, is read
#           by a person, whose verdict in .advisoryignore the run then keeps
#   exit 2  usage, or a lock naming no package from GitHub
# Usage: advisory-feeds.sh [composer.lock] [.advisoryignore]     (gh reads GitHub: GH_TOKEN in CI, gh auth on a machine)
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
bash "$root/scripts/lib/host-needs.sh" advisory-feeds gh jq || exit 2
# shellcheck source=lib/versions.sh
source "$root/scripts/security/lib/versions.sh"  # compare, within, read_triage, published_advisories, unreadable: shared with runtime-advisories.sh
lock=${1:-$root/api/composer.lock} ignore=${2:-$root/.advisoryignore}
[[ -f "$lock" ]] || { echo "advisory-feeds: found no lock at $lock" >&2; exit 2; }
# A split package comes from a read-only repository of its own, and its advisories are published on the monorepo it is
# split from: Symfony's components and contracts (symfony/symfony), its polyfills (symfony/polyfill), webauthn-lib
# (web-auth/webauthn-framework), async-aws's clients (async-aws/aws); Flysystem's adapters are read through
# thephpleague/flysystem, itself locked. GitHub marks no split as such: a split has its issues switched off (some also
# say « [READ ONLY] », symfony/cache does not), so a dependency from a repository without issues names its monorepo here
# (docs/UPDATE.md).
extra=${ADVISORY_EXTRA_REPOS-symfony/symfony symfony/polyfill web-auth/webauthn-framework async-aws/aws}

# Composer writes a package's name in small letters in the lock; an advisory's is typed by hand.
declare -A version=() wanted=()
packages=$(jq -r '(.packages + (."packages-dev" // []))[] | [(.name | ascii_downcase), .version, (.source.url // ""), (.dist.url // "")] | map(if . == "" then "-" else . end) | @tsv' "$lock") \
  || { echo "advisory-feeds: $lock could not be read whole: the run would say nothing of the packages left out" >&2; exit 2; }
nowhere=()
while IFS=$'\t' read -r name ver url archive; do
  [[ -n "$name" ]] || continue
  version[$name]=$ver
  repo=$(sed -nE 's|^https://github\.com/([^/]+/[^/]+)/?$|\1|p' <<<"$url"); repo=${repo%.git}
  # Locked with its archive alone, as phpstan is, it names its repository in the archive's address.
  [[ -n "$repo" ]] || repo=$(sed -nE 's|^https://api\.github\.com/repos/([^/]+/[^/]+)/.*$|\1|p' <<<"$archive")
  if [[ -n "$repo" ]]; then wanted[$repo]=1; else nowhere+=("$name: names no repository of GitHub, so its maintainer's advisories are not read"); fi
done <<<"$packages"
((${#wanted[@]})) || { echo "advisory-feeds: found no package from GitHub in $lock: the run would read nothing" >&2; exit 2; }
for repo in $extra; do wanted[$repo]=1; done

declare -A triaged=()
read_triage "$ignore"

found=() problems=() unread=("${nowhere[@]}") read=0 advisories=0 kept=0
declare -A seen=()
for repo in $(printf '%s\n' "${!wanted[@]}" | sort); do
  if ! page=$(published_advisories "$repo"); then unread+=("$repo: could not be read ($page)"); continue; fi
  # Each Composer package an advisory names, its range beside it. One naming no package at all, or filed under no
  # ecosystem or « other », may be about ours all the same, and goes out as « - »; npm's or Go's is another product's.
  if ! rows=$(jq -r '.[] | .ghsa_id as $id | (.severity // "-") as $s
      | (if (.summary // "") == "" then "-" else .summary | gsub("[\t\n]"; " ") end) as $t
      | [$id, "-", "null", $s, $t] as $unnamed | (.vulnerabilities // []) as $v
      | if ($v | type) != "array" then error("no list") elif ($v | length) == 0 then $unnamed
        else $v[] | ((.package.ecosystem // "") | ascii_downcase) as $e | ((.package.name // "") | ascii_downcase | gsub("\\s"; "")) as $n
          | if $e == "composer" and $n != "" then [$id, $n, (if (.vulnerable_version_range // "") == "" then "null" else .vulnerable_version_range end), $s, $t]
            elif $e == "" or $e == "composer" or $e == "other" then $unnamed else empty end
        end | @tsv' <<<"$page" 2>/dev/null); then
    unread+=("$repo: could not be read (an advisory is not in the shape known)"); continue
  fi
  read=$((read + 1)); advisories=$((advisories + $(jq length <<<"$page")))
  while IFS=$'\t' read -r id package range severity summary; do
    [[ -n "$id" ]] || continue
    if [[ "$package" == - ]]; then
      unreadable "$id" "$id names no Composer package ($repo): read it, https://github.com/$repo/security/advisories/$id"; continue
    fi
    [[ -n "${version[$package]:-}" && -z "${seen[$id|$package]:-}" ]] || continue
    seen[$id|$package]=1
    if [[ "$range" == null ]]; then unreadable "$id" "$id names no version range for $package ($repo)"; continue; fi
    within "${version[$package]}" "$range"; status=$?
    if ((status == 2)); then unreadable "$id" "$id: the range « $range » for $package could not be read ($repo)"; continue; fi
    ((status == 0)) || continue
    if [[ -n "${triaged[$id]:-}" ]]; then kept=$((kept + 1)); continue; fi
    found+=("$id $package ${version[$package]} ($range) $severity: $summary — https://github.com/$repo/security/advisories/$id")
  done <<<"$rows"
done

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
