#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Once a release is out, the schema only grows (docs/START.md § 16): an update that turns out unhealthy starts the
# release before it again on the new schema (scripts/onprem/twes), so that release must still read and write it. A
# migration added since the newest release tag therefore never contracts in up(): no table, view or column dropped,
# nothing renamed, no column's type changed, no NOT NULL set, no NOT NULL column added without a default, no default
# dropped (the release before inserts without the column). A contraction belongs to a later release than the one that
# stopped reading what it removes, and its line says so: `// contract: <why the release before no longer reads it>`.
# Before the first release there is nothing to roll back to, and every migration may still reshape the schema.
# Every method but down() is read, so a helper up() calls is judged too, and a new rule whose table is a placeholder or a
# variable is refused, since it cannot be read. A migration the release holds is never edited nor deleted, a statement is
# read whole however many lines it takes and however many strings PHP joins it from, a new CHECK, UNIQUE, EXCLUDE, trigger, or foreign key on columns it does not
# add, on a table the release holds contracts too (the release before writes rows it would refuse), and CONCURRENTLY is
# refused outright: the update runs every migration in one transaction, which it cannot join.
# Usage: additive-migrations.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
release_tags='v[0-9][0-9][0-9][0-9].[0-9][0-9].[0-9][0-9].*'
# A name may hold a digit or stand in quotes, and what follows it is anything: a comma, CASCADE, the string's end. Whatever
# an ALTER TABLE still drops once the loosening forms are taken out is a column, or a default.
name='"?[A-Z_][A-Z0-9_$]*"?'
contracting='\b(DROP[[:space:]]+(TABLE|(MATERIALIZED[[:space:]]+)?VIEW|COLUMN)|RENAME|SET[[:space:]]+NOT[[:space:]]+NULL|SET[[:space:]]+DATA[[:space:]]+TYPE|DROP[[:space:]]+DEFAULT)\b|\bALTER[[:space:]]+(COLUMN[[:space:]]+)?'"$name"'[[:space:]]+TYPE\b|\bALTER[[:space:]]+TABLE\b.*\bDROP\b'
# Dropping an index or a constraint, or a NOT NULL, loosens what the release before may write; it never contracts.
loosening='DROP[[:space:]]+(INDEX|CONSTRAINT|NOT[[:space:]]+NULL|TRIGGER)\b'

[[ -d "$root/api/migrations" ]] || { echo "additive-migrations: FAIL — found no api/migrations under $root"; exit 1; }
git -C "$root" rev-parse --git-dir >/dev/null 2>&1 || { echo "additive-migrations: FAIL — $root is not a git repository: the release tags are read from it"; exit 1; }
# A shallow clone (a cloud session's) holds no release tag, and « no release yet » there would let a migration that
# contracts the schema pass: it is refused, as decision-stamps refuses it.
if [[ "$(git -C "$root" rev-parse --is-shallow-repository 2>&1)" != "false" ]]; then
  echo "additive-migrations: FAIL — a shallow clone holds no release tag to judge the migrations since: check out the whole history (fetch-depth: 0 in CI; git fetch --unshallow --tags origin in a clone)"
  exit 1
fi
# The newest release this commit descends from, as signed-commits.sh, onprem-overlay.sh and tag-release.sh read it: a
# patch on a release's own branch is judged against its base, never against what master released since.
release=$(git -C "$root" tag --merged HEAD --list "$release_tags" --sort=-v:refname | sed -n 1p)
if [[ -z "$release" ]]; then
  echo "additive-migrations: OK — no release yet, so nothing runs an older one: every migration may still reshape the schema"
  exit 0
fi

problems=()
released=$(git -C "$root" ls-tree -r --name-only "$release" -- api/migrations)
# A migration the release holds is never edited: a shop that ran it keeps what it did, and the edit runs nowhere.
# Nor deleted: a shop that ran it holds a version this release no longer knows.
while IFS= read -r held; do
  [[ -n "$held" ]] || continue
  [[ -f "$root/$held" ]] || { problems+=("$held is gone since $release: a released migration is never deleted, a shop ran it"); continue; }
  git -C "$root" show "$release:$held" | cmp -s - "$root/$held" \
    || problems+=("$held differs from $release: a released migration is never edited; write a new one")
done <<<"$released"

since=()
for path in "$root"/api/migrations/*.php; do
  [[ -f "$path" ]] || continue
  grep -qxF -e "api/migrations/${path##*/}" <<<"$released" || since+=("$path")
done
# The tables made since the release: a rule added to one of them refuses nothing an older release wrote.
new_tables=" "
for path in "${since[@]}"; do
  while read -r name; do new_tables+="${name//\"/} "; done < <(grep -oiE 'CREATE[[:space:]]+TABLE[[:space:]]+(IF[[:space:]]+NOT[[:space:]]+EXISTS[[:space:]]+)?"?[A-Za-z_][A-Za-z0-9_]*' "$path" \
    | awk '{ print tolower($NF) }')
done

# Whether a statement adds a NOT NULL column with no default, which the release before inserts without. Read clause by
# clause: one column's default says nothing of the next one's.
adds_unfilled() { # the statement, in capitals
  STATEMENT=$1 perl -e '
    my $s = $ENV{STATEMENT};
    exit 1 unless $s =~ /\bALTER\s+TABLE\b/;
    for (split /;|,(?=\s*(?:ADD|ALTER|DROP|VALIDATE|SET|ENABLE|DISABLE|OWNER|INHERIT|ATTACH|REPLICA)\b)/, $s) {
      next unless /\bADD\s+(?!(?:CONSTRAINT|CHECK|UNIQUE|PRIMARY|FOREIGN|EXCLUDE)\b)/;
      exit 0 if /\bNOT\s+NULL\b/ && !/\bDEFAULT\b/;
    }
    exit 1;'
}

# The statement as the database is sent it: the strings PHP joins are one, or a clause split between two would be read as
# none, and a variable or a constant joined into it stands as `$`, a name not written out.
joined() { # the statement as written
  STATEMENT=$1 perl -e '
    my $s = $ENV{STATEMENT};
    my $quote = qr/["\x27]/;
    $s =~ s{$quote\s*(?://[^"\x27]*?)?\s*\.\s*$quote}{}g;
    $s =~ s{$quote\s*\.\s*[\$A-Za-z_\\][^"\x27]*?\s*\.\s*$quote}{\$}g;
    print $s;'
}

# Judges one statement of up(), written on one line or over several, reported at the line it starts on.
judge() { # file, line, the statement as written
  local file=$1 n=$2 code=$3 statement table
  code=$(joined "$3") || { problems+=("api/migrations/$file:$n: perl could not read the statement: ${3:0:90}"); return; }
  statement=$(tr '[:lower:]' '[:upper:]' <<<"$code" | sed -E 's#//[^'"'"'"]*$##')
  # The update migrates all or nothing in one transaction, which CONCURRENTLY cannot join: no reason makes it fit.
  if grep -qE '\bCONCURRENTLY\b' <<<"$statement"; then
    problems+=("api/migrations/$file:$n: CONCURRENTLY cannot run inside the update's one transaction: ${code:0:90}"); return
  fi
  [[ "$3" =~ //[[:space:]]*contract:[[:space:]]*[^[:space:]] ]] && return
  statement=$(sed -E "s/$loosening//g" <<<"$statement")
  # A NOT NULL column added with no default: the release before inserts rows without it, which are refused.
  if grep -qE "$contracting" <<<"$statement" || adds_unfilled "$statement"; then
    problems+=("api/migrations/$file:$n: ${code:0:110}"); return
  fi
  # A new CHECK, UNIQUE, EXCLUDE or trigger on a table the release before writes to refuses what it writes; a foreign key
  # too, unless its columns are added in the same migration, which the release before leaves null.
  table=''
  if grep -qE '\bALTER[[:space:]]+TABLE\b.*\bADD[[:space:]]+(CONSTRAINT[[:space:]]+[^[:space:]]+[[:space:]]+)?(CHECK|UNIQUE|EXCLUDE)\b' <<<"$statement"; then
    table=$(sed -nE 's/.*\bALTER[[:space:]]+TABLE[[:space:]]+(IF[[:space:]]+EXISTS[[:space:]]+)?(ONLY[[:space:]]+)?"?([A-Z_][A-Z0-9_]*).*/\3/p' <<<"$statement")
  elif [[ "$statement" =~ ADD[[:space:]]+(CONSTRAINT[[:space:]]+[^[:space:]]+[[:space:]]+)?FOREIGN[[:space:]]+KEY[[:space:]]*\(([^\)]*)\) ]] \
    && grep -qE '\bALTER[[:space:]]+TABLE\b' <<<"$statement"; then
    local column added=yes
    for column in ${BASH_REMATCH[2]//,/ }; do
      column=${column//\"/}
      grep -qiE "\\bADD[[:space:]]+(COLUMN[[:space:]]+)?\"?${column}\"?[[:space:]]" "$root/api/migrations/$file" || added=no
    done
    [[ "$added" == yes ]] || table=$(sed -nE 's/.*\bALTER[[:space:]]+TABLE[[:space:]]+(IF[[:space:]]+EXISTS[[:space:]]+)?(ONLY[[:space:]]+)?"?([A-Z_][A-Z0-9_]*).*/\3/p' <<<"$statement")
  elif grep -qE '\bCREATE[[:space:]]+(OR[[:space:]]+REPLACE[[:space:]]+)?(CONSTRAINT[[:space:]]+)?TRIGGER\b' <<<"$statement"; then
    table=$(sed -nE 's/.*\bON[[:space:]]+(ONLY[[:space:]]+)?"?([A-Z_][A-Z0-9_]*).*/\2/p' <<<"$statement")
  elif grep -qE '\bCREATE[[:space:]]+UNIQUE[[:space:]]+INDEX\b' <<<"$statement"; then
    table=$(sed -nE 's/.*\bON[[:space:]]+(ONLY[[:space:]]+)?"?([A-Z_][A-Z0-9_]*).*/\2/p' <<<"$statement")
  fi
  # A rule whose table is a placeholder or a variable (sprintf, a loop) cannot be read, so it is refused: write it out.
  if grep -qE '\bALTER[[:space:]]+TABLE[[:space:]]+(IF[[:space:]]+EXISTS[[:space:]]+)?(ONLY[[:space:]]+)?[%$]|\bON[[:space:]]+(ONLY[[:space:]]+)?[%$]' <<<"$statement" \
    && grep -qE '\bADD[[:space:]]+(CONSTRAINT[[:space:]]+[^[:space:]]+[[:space:]]+)?(CHECK|UNIQUE|EXCLUDE|FOREIGN[[:space:]]+KEY)\b|\bCREATE[[:space:]]+(UNIQUE[[:space:]]+INDEX|(OR[[:space:]]+REPLACE[[:space:]]+)?(CONSTRAINT[[:space:]]+)?TRIGGER)\b' <<<"$statement"; then
    problems+=("api/migrations/$file:$n: a new rule whose table is not written out, which this gate cannot judge: ${code:0:90}"); return
  fi
  if [[ -n "$table" && "$new_tables" != *" ${table,,} "* ]]; then
    problems+=("api/migrations/$file:$n: a new rule on ${table,,}, which the release before writes to: ${code:0:90}")
  fi
}

for path in "${since[@]}"; do
  file=${path##*/}
  n=0 inside=0 pending='' start=0 heredoc=''
  while IFS= read -r line || [[ -n "$line" ]]; do
    n=$((n + 1))
    # Every method but down() is read as up(): a helper up() calls migrates as up() does, and down() is the way back.
    if [[ "$line" =~ function[[:space:]]+([a-zA-Z_][a-zA-Z0-9_]*)[[:space:]]*\( ]]; then
      # A statement still open when a method ends is judged as read, never dropped unseen.
      [[ -n "$pending" ]] && judge "$file" "$start" "$pending"
      pending='' heredoc=''
      [[ "${BASH_REMATCH[1]}" == down ]] && inside=0 || inside=1
      continue
    fi
    ((inside)) || continue
    code=${line#"${line%%[![:space:]]*}"}
    if [[ -z "$pending" ]]; then
      [[ -z "$code" || "$code" == '*'* || "$code" == '/*'* || "$code" == '//'* || "$code" == '#'* ]] && continue
      start=$n pending=$code
    else
      pending+=" $code"
    fi
    # A heredoc is read to the line closing it, whatever the lines of its SQL end with.
    if [[ -n "$heredoc" ]]; then
      [[ "$code" =~ ^"$heredoc"([^A-Za-z0-9_]|$) ]] || continue
      heredoc=''
    elif [[ "$code" =~ \<\<\<[[:space:]]*[\'\"]?([A-Za-z_][A-Za-z0-9_]*)[\'\"]?[[:space:]]*$ ]]; then
      heredoc=${BASH_REMATCH[1]}
      continue
    fi
    # An addSql call whose closing `);` is not yet read continues on the next line.
    [[ "$pending" == *'addSql('* && ! "$pending" =~ \)[[:space:]]*\;[[:space:]\;]*(//.*)?$ ]] && continue
    judge "$file" "$start" "$pending"
    pending=''
  done < "$path"
  [[ -n "$pending" ]] && judge "$file" "$start" "$pending"
done

if ((${#problems[@]})); then
  printf 'additive-migrations: FAIL — %d statement(s) since %s contract the schema the release before it still runs on (add instead; contract in a later release, its line saying // contract: <why>):\n' "${#problems[@]}" "$release"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'additive-migrations: OK — every migration since %s only adds to the schema, or says why its contraction is safe\n' "$release"
