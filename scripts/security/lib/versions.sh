# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by the weekly advisory reads (advisory-feeds.sh for the Composer packages, runtime-advisories.sh for the
# runtimes the images carry): one reading of a version, of a range, of a repository's published advisories and of the
# triage file, so the two never disagree on whether a version is reached, a repository was read or an entry still holds.

# -1, 0 or 1 as $1 is below, equal to or above $2: their dotted numbers first (a leading v dropped), the shorter padded
# with zeros, so a bound of « <= 8.1 » holds 8.1.0. Then what follows the numbers: a version not released yet (2.0.0-rc.1,
# 2.0.0-RC1) is below its release, which sort -V alone puts above it, and a build's mark (+5) changes nothing.
compare() {
  local a=${1#v} b=${2#v} m n i x y
  a=${a%%+*} b=${b%%+*}
  m=${a%%[!0-9.]*} n=${b%%[!0-9.]*}
  IFS=. read -ra x <<<"$m"; IFS=. read -ra y <<<"$n"
  for ((i = 0; i < ${#x[@]} || i < ${#y[@]}; i++)); do
    ((10#0${x[i]:-} == 10#0${y[i]:-})) && continue
    ((10#0${x[i]:-} < 10#0${y[i]:-})) && echo -1 || echo 1
    return
  done
  a=${a#"$m"} b=${b#"$n"} a=${a#-} b=${b#-} a=${a,,} b=${b,,}
  if [[ "$a" == "$b" ]]; then echo 0
  elif [[ -z "$b" ]]; then echo -1
  elif [[ -z "$a" ]]; then echo 1
  elif [[ "$(printf '%s\n%s\n' "$a" "$b" | sort -V | head -n 1)" == "$a" ]]; then echo -1
  else echo 1; fi
}

# Whether version $1 lies in the range $2, as a maintainer types one: GitHub's own (">= 4.1.0, <= 5.0.7"), npm's
# (">=5.0.0 <5.0.5", "7.0.0 - 7.29.14", "5.x", "*"), or neither ("7.0.0 < 7.29.1", "=<2.1.0"). Ranges parted by ||, by a
# semicolon, or by nothing more than the comma that also parts two bounds: a bound that cannot belong with those before it
# (a second lower one, a lower one above the upper) starts a range of its own, for read as one they would hold no version
# and hide the advisory. So is a version or a wildcard on its own: Twig writes "2.16.*,>=3.9.0,<3.26.0" for either.
# 1 when it does not; 2 when any of it is words, or could be read two ways.
within() {
  local v=${1#v} range=$2 part comma op bound end low high hit=1 read=''
  local number='[0-9][0-9A-Za-z.+*-]*'
  local span="^[[:space:]]*,?[[:space:]]*v?($number)[[:space:]]+-[[:space:]]+v?($number)(.*)\$"
  local clause="^[[:space:]]*(,?)[[:space:]]*(>=|=>|<=|=<|==|>|<|=)?[[:space:]]*v?($number)(.*)\$"
  range=${range//||/;} range=${range//≤/<=} range=${range//≥/>=}
  while IFS= read -r part; do
    low='' high=''
    [[ "$part" =~ ^[[:space:]]*\*[[:space:]]*$ ]] && { read=yes hit=0; continue; }
    while [[ "$part" =~ [^[:space:]] ]]; do
      if [[ "$part" =~ $span ]]; then
        bound=${BASH_REMATCH[1]} end=${BASH_REMATCH[2]} part=${BASH_REMATCH[3]}
        plain_version "$bound" && plain_version "$end" || return 2
        [[ "$(compare "$v" "$bound")" != -1 && "$(compare "$v" "$end")" != 1 ]] && hit=0
        read=yes; continue
      fi
      [[ "$part" =~ $clause ]] || return 2
      comma=${BASH_REMATCH[1]} op=${BASH_REMATCH[2]} bound=${BASH_REMATCH[3]} part=${BASH_REMATCH[4]}
      # A version with no sign opens a range when an upper bound follows it; after another bound, a sign was left out.
      if [[ -z "$op" ]]; then
        [[ -n "$comma" || -z "$low$high" ]] || return 2
        [[ "$part" =~ ^[[:space:]]*(<|=<) ]] && op='>='
      fi
      if [[ "$op" == '' || "$op" == = || "$op" == == ]]; then
        if [[ "$bound" =~ ^([0-9]+(\.[0-9]+)*)(\.[*xX])+$ ]]; then
          [[ "$v" == "${BASH_REMATCH[1]}" || "$v" == "${BASH_REMATCH[1]}".* ]] && hit=0
        else
          plain_version "$bound" || return 2
          [[ "$(compare "$v" "$bound")" == 0 ]] && hit=0
        fi
        read=yes; continue
      fi
      plain_version "$bound" || return 2
      case "$op" in
        '>' | '>=' | '=>')
          if [[ -n "$low" ]] || { [[ -n "$high" ]] && [[ "$(compare "$bound" "${high#* }")" != -1 ]]; }; then
            holds "$v" "$low" "$high" && hit=0
            low='' high=''
          fi
          low="${op/=>/>=} $bound" ;;
        *)
          if [[ -n "$high" ]]; then holds "$v" "$low" "$high" && hit=0; low=''; fi
          high="${op/=</<=} $bound" ;;
      esac
    done
    [[ -n "$low$high" ]] || continue
    read=yes
    holds "$v" "$low" "$high" && hit=0
  done < <(tr ';' '\n' <<<"$range")
  [[ -n "$read" ]] || return 2
  return "$hit"
}

# A version a bound can be: no wildcard under a sign, and no two versions joined by a dash, which may be a range.
plain_version() { [[ ! "$1" =~ (^|\.)[*xX](\.|$) && ! "$1" =~ ^[0-9.]+-v?[0-9]+\.[0-9.]+$ ]]; }

# Whether version $1 is above the lower bound $2 and below the upper $3, each its sign and its version, or empty.
holds() {
  local c
  if [[ -n "$2" ]]; then
    c=$(compare "$1" "${2#* }")
    ((c > 0)) || { ((c == 0)) && [[ "$2" == '>='* ]]; } || return 1
  fi
  if [[ -n "$3" ]]; then
    c=$(compare "$1" "${3#* }")
    ((c < 0)) || { ((c == 0)) && [[ "$3" == '<='* ]]; } || return 1
  fi
}

# Fills the associative array `triaged` (declared by the caller) with every id the triage file $1 holds whose exp: date
# has not passed: « <id> exp:YYYY-MM-DD » on a line of its own, the verdict on the comment lines below it. An entry past
# its date fails again, as .trivyignore's do for the images.
read_triage() {
  local id exp _ today
  today=$(date -u +%F)
  [[ -f "$1" ]] || return 0
  while read -r id exp _; do
    [[ "$id" == \#* || -z "$id" ]] && continue
    [[ "$exp" =~ ^exp:([0-9]{4}-[0-9]{2}-[0-9]{2})$ ]] && [[ ! "${BASH_REMATCH[1]}" < "$today" ]] && triaged[$id]=1
  done < "$1"
}

# The advisories repository $1 publishes and has not withdrawn, as one JSON list; or status 1 with why they could not be
# read. gh's exit alone does not say they were: a page answered in the list's place, or nothing, says nothing of the
# repository, and what gh tells on the side is no part of the list.
published_advisories() {
  local err out why
  err=$(mktemp) || { echo "no temporary file"; return 1; }
  if ! out=$(gh api --paginate "repos/$1/security-advisories?state=published&per_page=100" 2>"$err"); then
    why=$(sed -n 1p "$err"); rm -f "$err"; echo "${why:-gh said nothing}"; return 1
  fi
  rm -f "$err"
  jq -cs 'if length == 0 or any(.[]; type != "array") then error("no list") else add | map(select(.withdrawn_at == null)) end' <<<"$out" 2>/dev/null \
    || { echo "GitHub answered no list of advisories: « $(sed -n 1p <<<"$out" | cut -c1-80) »"; return 1; }
}

# An advisory $1 that a person must read ($2 says why): said once a run in the caller's `problems`, or counted in its
# `kept` when `triaged` holds a person's verdict on it, what an advisory leaves out never changing once published.
unreadable() {
  [[ -n "${seen[unread|$1]:-}" ]] && return; seen[unread|$1]=1
  if [[ -n "${triaged[$1]:-}" ]]; then kept=$((kept + 1)); else problems+=("$2"); fi
}
