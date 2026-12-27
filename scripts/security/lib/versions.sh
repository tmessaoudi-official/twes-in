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

# Whether version $1 lies in GitHub's range $2: alternatives joined by ||, each of clauses joined by commas that must all
# hold (">= 4.1.0, <= 5.0.7"). A wildcard ("2.16.*") is read as an alternative of its own, wherever it is written: Twig
# writes "2.16.*,>=3.9.0,<3.26.0" for either, which read as one conjunction would match nothing and hide the advisory.
# 1 when it does not; 2 when a clause cannot be read.
within() {
  local alternative clause op bound c holds plain v=${1#v}
  local -a alternatives clauses
  mapfile -t alternatives < <(sed 's/||/\n/g' <<<"$2")
  for alternative in "${alternatives[@]}"; do
    IFS=',' read -ra clauses <<<"$alternative"
    plain=()
    for clause in "${clauses[@]}"; do
      if [[ "$clause" =~ ^[[:space:]]*v?([0-9]+(\.[0-9]+)*)\.\*[[:space:]]*$ ]]; then
        [[ "$v" == "${BASH_REMATCH[1]}" || "$v" == "${BASH_REMATCH[1]}".* ]] && return 0
      else
        plain+=("$clause")
      fi
    done
    ((${#plain[@]})) || continue
    holds=yes
    for clause in "${plain[@]}"; do
      [[ "$clause" =~ ^[[:space:]]*(>=|<=|>|<|=)?[[:space:]]*v?([0-9][0-9A-Za-z.+-]*)[[:space:]]*$ ]] || return 2
      op=${BASH_REMATCH[1]:-=} bound=${BASH_REMATCH[2]}
      c=$(compare "$v" "$bound")
      case "$op" in
        '>=') ((c >= 0)) ;; '<=') ((c <= 0)) ;; '>') ((c > 0)) ;; '<') ((c < 0)) ;; '=') ((c == 0)) ;;
      esac || { holds=no; break; }
    done
    [[ "$holds" == yes ]] && return 0
  done
  return 1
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
