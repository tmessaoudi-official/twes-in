#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/workflow-paths.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A drill run by make, its script composing two layers through $root and calling a script beside it.
tree() { # the workflow's paths
  local d item; d=$(mktemp -d); mkdir -p "$d/.github/workflows" "$d/scripts/backup" "$d/docs"
  { printf 'name: drill\non:\n  schedule:\n    - cron: "17 3 * * 1"\n  push:\n    branches: [master]\n    paths:\n      # what the drill reads\n'
    for item in "$@"; do printf '      - %s\n' "$item"; done
    printf '\njobs:\n  drill:\n    steps:\n      - run: bash scripts/build-version.sh --env >> "$GITHUB_ENV"\n      - run: make backup-drill DRILL=local\n'; } > "$d/.github/workflows/drill.yml"
  printf 'other:\n\tbash scripts/other.sh\n\nbackup-drill:  ## the drill\n\tbash scripts/backup/drill.sh $(DRILL)\n' > "$d/Makefile"
  cat > "$d/scripts/backup/drill.sh" <<'EOF'
#!/usr/bin/env bash
# beside compose.commented.yaml
export COMPOSE_FILE="$root/compose.yaml:$root/compose.backup.yaml"
source "$root/scripts/backup/bucket.sh"
echo "read docs/START.md"
[[ -z "$CA" ]] || COMPOSE_FILE+=":$root/compose.extra-ca.yaml"
EOF
  touch "$d/scripts/backup/bucket.sh" "$d/scripts/build-version.sh" "$d/scripts/other.sh" "$d/docs/START.md" \
    "$d/compose.yaml" "$d/compose.backup.yaml" "$d/compose.commented.yaml" "$d/compose.extra-ca.yaml"
  git -C "$d" init -q && git -C "$d" add -A
  echo "$d"
}
run() { bash "$GATE" --root "$1" --floor "${2:-1}" 2>&1; }
echo "workflow-paths gate"

d=$(tree compose.yaml compose.backup.yaml 'scripts/backup/**')
out=$(run "$d"); check "a workflow listing its script and what it names passes" $? 0 "$out" "OK — 1 workflows"

d=$(tree compose.backup.yaml 'scripts/backup/**')
out=$(run "$d"); check "a compose layer the script reads, not listed, is named" $? 1 "$out" "drill.yml: a push to compose.yaml, which scripts/backup/drill.sh reads"
check "  and it alone: a comment, a document and the proxy's layer are not asked for" 0 0 "$out" "1 problem(s)"

d=$(tree 'compose*.yaml' scripts/backup/drill.sh)
out=$(run "$d"); check "a script the script calls is named" $? 1 "$out" "a push to scripts/backup/bucket.sh"

d=$(tree 'compose*.yaml' scripts/backup/bucket.sh)
out=$(run "$d"); check "the script itself is asked for" $? 1 "$out" "a push to scripts/backup/drill.sh, which it runs"

d=$(tree 'compose*.yaml' 'scripts/*')
out=$(run "$d"); check "one star stops at a folder, as GitHub reads it" $? 1 "$out" "a push to scripts/backup/drill.sh"

d=$(tree 'compose*.yaml' 'scripts/backup/**'); sed -i 's/make backup-drill/make gone/' "$d/.github/workflows/drill.yml"
out=$(run "$d"); check "a run this cannot follow to a script is refused, not passed" $? 1 "$out" "runs no script this can read"

d=$(tree); sed -i 's/^    paths:$/    paths: [compose.yaml]/' "$d/.github/workflows/drill.yml"
out=$(run "$d"); check "paths written another way are refused, not passed" $? 1 "$out" "its paths could not be read"

d=$(tree 'compose*.yaml' 'scripts/backup/**')
out=$(run "$d" 2); check "fewer workflows than the floor is refused" $? 1 "$out" "under the floor of 2"

d=$(mktemp -d)
out=$(run "$d"); check "a folder git cannot list is refused" $? 1 "$out" "could not list"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
