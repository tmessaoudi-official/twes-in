#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate on a frozen snapshot (docs/START.md § 7): what is staged is written as a commit object that no branch names,
# checked out in a worktree of its own and gated there, while work goes on in the main tree beside the live stack. A
# green tree is recorded by its hash, and only that exact tree is ever committed, so master never takes a red one; a
# red one is fixed on top of whatever was done meanwhile and gated again.
# Usage: snapshot-gate.sh run             gate the staged tree; exits as the gate did, 3 when another gate is running
#        snapshot-gate.sh commit <msg>    commit the last green tree onto HEAD, which must be where its snapshot began
#        snapshot-gate.sh inside          the gate itself, as the worktree runs it (the default SNAPSHOT_GATE_CMD)
# SNAPSHOT_GATE_CMD replaces the gate (its tests do), SNAPSHOT_GATE_LOCK the lock every heavy run of this tree shares,
# SNAPSHOT_GATE_MAIN_FIRST the mark that holds every builder's gate back while the main session's batch goes first,
# SNAPSHOT_GATE_WAIT=1 waiting for the lock rather than refusing.
# Exit 3: another gate is running, or the main session goes first.
set -uo pipefail
root=$(git rev-parse --show-toplevel) || exit 2
cd "$root" || exit 2
records=$root/var/claude/gates
# The newest tree that went green, kept once `commit` has taken its .green record away.
last_green=$records/last-green
worktree=$root/.claude/worktrees/gate
lock=${SNAPSHOT_GATE_LOCK:-/tmp/twes-in-gate.lock}
# While this mark exists the main session's batch goes first: flock serves its waiters in no order, and the main gate
# once waited 76 minutes behind builders' runs. A builder's worktree then runs make check and its own tests instead.
main_first=${SNAPSHOT_GATE_MAIN_FIRST:-/tmp/twes-in-gate.main-first}

refuse() { echo "snapshot-gate: $1" >&2; exit "${2:-2}"; }

# The main tree is the repository itself; a builder works in a linked worktree, whose git directory is not the common one.
is_main_tree() {
  [[ "$(git rev-parse --path-format=absolute --git-dir)" == "$(git rev-parse --path-format=absolute --git-common-dir)" ]]
}

# What a snapshot is measured against: the newest tree this checkout's gate recorded green, or, none being known, the
# branch as the remote holds it, which CI read. Never the commit under it: code committed without its gate would then be
# recorded green by a docs change staged on top, whose gates never read it. Prints the revision, then how it is called.
measured_from() {
  local tree branch
  tree=$(cat "$last_green" 2>/dev/null)
  if [[ -n "$tree" ]] && git cat-file -e "$tree^{tree}" 2>/dev/null; then
    printf '%s\tthe last green tree %s\n' "$tree" "${tree:0:8}"
    return
  fi
  branch=origin/$(git symbolic-ref -q --short HEAD)
  git rev-parse -q --verify "refs/remotes/$branch^{commit}" > /dev/null && printf '%s\t%s\n' "refs/remotes/$branch" "$branch"
}

# A change touching only what CI's own paths-ignore lists (ci.yml's push trigger) is gated by every gate of the licence
# list and none of the suites, `make gate-docs`, about a minute against a whole gate's half hour. The list is read from
# ci.yml, so the two never disagree; a list that cannot be read, any other path (either end of a move counts), a snapshot
# changing nothing, nothing known green to measure from, or SNAPSHOT_GATE_FULL=1 gets the whole gate.
# Sets `scope`, and `why` when the whole gate runs for something the person may not have staged themselves.
scope_of() {
  local snap=$1 path pattern matched changed=0 patterns=() from called
  scope=full why=
  [[ "${SNAPSHOT_GATE_FULL:-}" == 1 ]] && return
  mapfile -t patterns < <(awk '/^    paths-ignore:/ { on = 1; next } on && /^      - / { sub(/^      - /, ""); print; next } on && /^      #/ { next } on { exit }' \
    .github/workflows/ci.yml 2>/dev/null)
  ((${#patterns[@]})) || return
  IFS=$'\t' read -r from called < <(measured_from)
  [[ -n "$from" ]] || { why="no tree is known green here, and this branch is not on the remote"; return; }
  while IFS= read -r path; do
    changed=1 matched=0
    for pattern in "${patterns[@]}"; do
      # shellcheck disable=SC2053 # the pattern is a glob: docs/plans/** matches below it
      [[ "$path" == $pattern ]] && { matched=1; break; }
    done
    ((matched)) || { why="$path changed since $called"; return; }
  done < <(git diff --name-only --no-renames "$from" "$snap")
  if ((changed)); then scope=docs; else why="nothing changed since $called"; fi
}

run() {
  local tree snap code log scope why label
  if [[ -e "$main_first" ]] && ! is_main_tree; then
    refuse "the main session goes first while $main_first exists: run make check and the tests of your files, and gate once it is gone" 3
  fi
  mkdir -p "$records"
  exec 9> "$lock"
  # SNAPSHOT_GATE_WAIT=1 waits for the lock instead: builders' short runs queue on it back to back, and a gate refusing
  # at once never finds it free.
  if [[ "${SNAPSHOT_GATE_WAIT:-}" == 1 ]]; then
    flock 9 || refuse "the lock $lock could not be taken"
  else
    flock -n 9 || refuse "a gate is running (lock $lock); wait for it, never two side by side" 3
  fi
  tree=$(git write-tree) || refuse "the index cannot be written as a tree: is a merge unfinished?"
  snap=$(git commit-tree "$tree" -p HEAD -m "gate snapshot of $tree") || refuse "the snapshot commit could not be made"
  if [[ -e "$worktree/.git" ]]; then
    git -C "$worktree" checkout -q --detach --force "$snap" || refuse "the gate worktree could not take the snapshot"
    # What the last gate left is cleaned; what is ignored (vendor, node_modules, caches) is kept, which is the point.
    git -C "$worktree" clean -fdq
  else
    git worktree add -q --detach "$worktree" "$snap" || refuse "the gate worktree could not be made at $worktree"
  fi
  log=$records/$snap.log
  scope_of "$snap"
  label=$([[ $scope == docs ]] && echo "docs only" || echo full)
  echo "snapshot-gate: gating ${snap:0:8} (tree ${tree:0:8}, $label) in $worktree, log $log"
  [[ -n "$why" ]] && echo "snapshot-gate: the whole gate runs because $why"
  (cd "$worktree" && SNAPSHOT_GATE_SCOPE=$scope bash -c "${SNAPSHOT_GATE_CMD:-bash scripts/gate/snapshot-gate.sh inside}") > "$log" 2>&1
  code=$?
  rm -f "$records/$tree.green" "$records/$tree.red"
  if [[ $code -eq 0 ]]; then
    printf '%s\n' "$snap" > "$records/$tree.green"
    printf '%s\n' "$tree" > "$last_green"
    echo "snapshot-gate: ${snap:0:8} tree ${tree:0:8} green, $label"
  else
    printf '%s\n' "$snap" > "$records/$tree.red"
    [[ "$(cat "$last_green" 2>/dev/null)" == "$tree" ]] && rm -f "$last_green"
    echo "snapshot-gate: ${snap:0:8} tree ${tree:0:8} red (exit $code), log $log"
  fi
  return "$code"
}

commit() {
  local message=${1:-} green snap tree head parent commit branch sign
  [[ -f "$message" ]] || refuse "commit needs a message file"
  green=$(ls -t "$records"/*.green 2>/dev/null | head -n 1)
  [[ -n "$green" ]] || refuse "no green snapshot to commit: run the gate first"
  snap=$(cat "$green"); tree=$(basename "$green" .green)
  head=$(git rev-parse HEAD)
  parent=$(git rev-parse "$snap^") || refuse "the green snapshot $snap is not in this repository"
  [[ "$parent" == "$head" ]] || refuse "master moved since snapshot ${snap:0:8} began from ${parent:0:8}: gate again on top of ${head:0:8}"
  branch=$(git symbolic-ref -q --short HEAD) || refuse "HEAD names no branch"
  # commit-tree never reads commit.gpgsign: signed as `git commit` would sign it, or refused when the signature fails.
  # The snapshot above is not, as no branch names it and a gate must never wait on a key.
  sign=()
  [[ "$(git config --type=bool commit.gpgsign)" == true ]] && sign=(-S)
  commit=$(git commit-tree "${sign[@]}" "$tree" -p "$head" -F "$message") || refuse "the commit could not be made"
  # Moves the branch only from where the snapshot began: anything that moved it meanwhile makes this refuse.
  git update-ref -m "commit (snapshot gate): $(head -n 1 "$message")" "refs/heads/$branch" "$commit" "$head" || refuse "the branch moved while committing"
  rm -f "$green"
  head -n 1 "$message"
  git --no-optional-locks status --porcelain
  git log --oneline -1
}

# The real gate, in the worktree: its own test databases and temporary directory, so the main tree's suites and
# make check go on beside it, and a postgres start that leaves the live stack's container as it is.
inside() {
  local token=_gate
  if [[ "${SNAPSHOT_GATE_SCOPE:-full}" == docs ]]; then
    make --no-print-directory gate-docs TOOLS_TMP="/tmp/twes-in-tools-$(id -u)$token" < /dev/null
    return
  fi
  grep -qx "TEST_TOKEN=$token" api/.env.test.local 2>/dev/null || printf 'TEST_TOKEN=%s\n' "$token" > api/.env.test.local
  docker compose up -d --wait --no-recreate postgres || return 2
  docker compose up -d --wait gotenberg || return 2
  if ! docker compose exec -T postgres psql -U twes -d twes -tAc "SELECT 1 FROM pg_database WHERE datname = 'twes_test$token'" | grep -qx 1; then
    docker compose exec -T postgres psql -U twes -d twes -qc "CREATE DATABASE twes_test$token OWNER twes" || return 2
  fi
  make --no-print-directory gate TOOLS_TMP="/tmp/twes-in-tools-$(id -u)$token" < /dev/null
}

case "${1:-}" in
  run) run ;;
  commit) commit "${2:-}" ;;
  inside) inside ;;
  *) refuse "usage: snapshot-gate.sh run | commit <message file> | inside" ;;
esac
