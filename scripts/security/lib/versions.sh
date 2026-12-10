# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by the weekly advisory reads (advisory-feeds.sh for the Composer packages, runtime-advisories.sh for the
# runtimes the images carry): one reading of a version, of a range and of the triage file, so the two never disagree on
# whether a version is reached or an entry still holds.

# -1, 0 or 1 as $1 is below, equal to or above $2, both read as dotted numbers (a leading v dropped), the shorter padded
# with zeros: a bound of « <= 8.1 » holds 8.1.0, which sort -V alone puts above it.
compare() {
  local a=${1#v} b=${2#v} x y
  IFS=. read -ra x <<<"$a"; IFS=. read -ra y <<<"$b"
  while ((${#x[@]} < ${#y[@]})); do x+=(0); done
  while ((${#y[@]} < ${#x[@]})); do y+=(0); done
  a=$(IFS=.; echo "${x[*]}") b=$(IFS=.; echo "${y[*]}")
  [[ "$a" == "$b" ]] && { echo 0; return; }
  [[ "$(printf '%s\n%s\n' "$a" "$b" | sort -V | head -n 1)" == "$a" ]] && echo -1 || echo 1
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
