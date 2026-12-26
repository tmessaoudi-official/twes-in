#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# A git listing is read whole under pipefail (docs/plans/stable-release.plan.md S1.13c): `head`, `grep -q`, `grep -m` or
# `grep -l`, wherever among its options, leave at their first line and close the pipe while git may still be writing, once its output passes one
# write (about 4 KB, 300 release tags), and pipefail turns git's SIGPIPE into the pipeline's failure: under set -e a
# shop's update stopped (measured: 4 runs in 50 at 300 tags, all at 3,000). A printf of a whole array is cut the same
# way, bash writing it one line at a time: a failed image scan at times left out how to settle it. In a shell script setting
# pipefail, either one piped into one of them is refused; read the list whole (`sed -n 1p`, `grep -c`, a comparison of its text), or
# say why on the line or the one above with `# pipe-read: <why>`.
# Usage: git-pipe-readers.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
# Three under the shell scripts read today; losing any folder of them reds.
FLOOR=${GIT_PIPE_READERS_FLOOR:-302}
problems=() scripts_read=0
# git, then a pipe into head or into a grep carrying -q, -m or -l (or a long form) among its options, before its command ends.
cut_short='(^|[^[:alnum:]_./-])(git[[:space:]][^|#]*|printf[[:space:]][^|#]*\[@\][^|#]*)\|[[:space:]]*(head|grep([[:space:]]+[^[:space:]|;&)]+)*[[:space:]]+(-[A-Za-z]*[qml][A-Za-z0-9]*|--(quiet|silent|max-count|files-with-matches)[=[:alnum:]]*))([[:space:]]|$)'

for dir in scripts infra; do
  [[ -d "$root/$dir" ]] || { problems+=("found no $dir/"); continue; }
done

while IFS= read -r -d '' file; do
  first=$(head -c 200 "$file" | sed -n 1p)
  [[ "$file" == *.sh || "$first" =~ ^#!.*[/[:space:]](ba|da|a|k|z)?sh([[:space:]]|$) ]] || continue
  # Its own test writes the refused lines as fixtures.
  [[ "$file" == "$root/scripts/gates/tests/git-pipe-readers.test.sh" ]] && continue
  grep -q 'pipefail' "$file" || continue
  scripts_read=$((scripts_read + 1))
  previous=''
  n=0
  while IFS= read -r line || [[ -n "$line" ]]; do
    n=$((n + 1))
    code=${line#"${line%%[![:space:]]*}"}
    if [[ "$code" != '#'* && "$code" =~ $cut_short ]] \
      && ! [[ "$line" =~ \#[[:space:]]*pipe-read:[[:space:]]*[^[:space:]] || "$previous" =~ \#[[:space:]]*pipe-read:[[:space:]]*[^[:space:]] ]]; then
      problems+=("${file#"$root/"}:$n: ${code:0:110}")
    fi
    previous=$line
  done < "$file"
done < <(find "$root/scripts" "$root/infra" -type f -print0 2>/dev/null)

((scripts_read >= FLOOR)) || problems+=("read $scripts_read shell scripts setting pipefail, under the floor of $FLOOR: a folder of them is no longer found")

if ((${#problems[@]})); then
  printf 'git-pipe-readers: FAIL — %d problem(s) (a git listing read by a reader that leaves early is cut off under pipefail: read it whole, or say # pipe-read: <why>):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'git-pipe-readers: OK — %d shell scripts setting pipefail, every git listing read whole\n' "$scripts_read"
