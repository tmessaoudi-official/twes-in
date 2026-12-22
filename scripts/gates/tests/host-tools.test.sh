#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/host-tools.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: CI calls make, the Makefile keeps host tools only in its in-* targets.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/.github/workflows"
  printf 'jobs:\n  api:\n    steps:\n      - uses: actions/checkout@v7\n      - run: make gate-api\n' > "$d/.github/workflows/ci.yml"
  printf 'gate-api: tools-image\n\t$(TOOLS) make --no-print-directory in-gate-api\nin-gate-api:\n\tcd api && composer gate\n\tphp -v\n\nup:\n\tdocker compose up -d\n' > "$d/Makefile"
  echo "$d"
}
run() { bash "$GATE" --root "$1" 2>&1; }
echo "host-tools gate"

d=$(tree); out=$(run "$d"); check "a tree whose host tools sit only in in-* targets passes" $? 0 "$out" "OK"

d=$(tree); printf '      - uses: shivammathur/setup-php@v2\n' >> "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "setup-php in CI is refused" $? 1 "$out" "setup-php"

d=$(tree); printf '      - uses: actions/setup-node@v7\n' >> "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "setup-node in CI is refused" $? 1 "$out" "setup-node"

d=$(tree); printf '      - run: composer install\n' >> "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "a bare composer step in CI is refused" $? 1 "$out" "composer"

d=$(tree); printf '      - run: npx playwright test\n' >> "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "a bare npx step in CI is refused" $? 1 "$out" "npx"

d=$(tree); printf '\ntest-api:\n\tcd api && vendor/bin/phpunit\n' >> "$d/Makefile"
out=$(run "$d"); check "a host phpunit in a public Makefile target is named with its target" $? 1 "$out" "test-api"

d=$(tree); printf '\nlint:\n\tnpm run lint\n' >> "$d/Makefile"
out=$(run "$d"); check "a host npm in a public Makefile target is refused" $? 1 "$out" "npm"

d=$(tree); printf '\nnotices: tools-image\n\t$(TOOLS) php scripts/n.php\n' >> "$d/Makefile"
out=$(run "$d"); check "a host tool inside a wrapper macro line passes" $? 0 "$out" "OK"

d=$(tree); rm "$d/Makefile"
out=$(run "$d"); check "a missing Makefile is refused, not skipped" $? 1 "$out" "found no Makefile"

d=$(tree); rm "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "a missing CI file is refused, not skipped" $? 1 "$out" "found no"

d=$(tree); printf 'jobs:\n  drill:\n    steps:\n      - uses: actions/setup-node@v7\n' > "$d/.github/workflows/restore-drill.yml"
out=$(run "$d"); check "a host toolchain step in another workflow is named with its file" $? 1 "$out" "restore-drill.yml"

# Each way a recipe line runs a host tool: named, behind make's own prefixes, a variable set for it, or a first command.
refused=('vendor/bin/phpstan analyse' '@vendor/bin/phpstan analyse' 'bin/console cache:clear' 'api/bin/console cache:clear'
  '-npm ci' '@-npm ci' 'CI=1 npm ci' 'mkdir -p web && cd web && npm ci' 'test -d web || npx prettier .; echo done'
  'if [ -d web ]; then npm ci; fi' 'timeout 600 npm ci' 'timeout -k 5 --signal=TERM 600 npm ci' 'sudo npm ci' 'sudo -u www-data -E npm ci'
  'nice npm ci' 'nice -n 19 npm ci' 'ionice -c3 nice -19 npm ci' 'env -u CI npm ci' 'env -i A=1 npm ci' 'sudo env CI=1 timeout 9 npm ci' 'time -p npm ci'
  'find . -name x | xargs -n 1 npx prettier' 'flock -w 5 /tmp/x npm ci' 'bash -c "npm ci"' "sh -c 'cd web && npm ci'" 'bash -euo pipefail -c "npm ci"'
  '/bin/sh -ec "npm ci"' 'timeout 600 bash -c "npm ci"' 'eval "npm ci"')
for recipe in "${refused[@]}"; do
  d=$(tree); printf '\nlint:\n\t%s\n' "$recipe" >> "$d/Makefile"
  out=$(run "$d"); check "the recipe « $recipe » in a public target is refused" $? 1 "$out" "target lint, runs a host tool"
done

# What a wrapper runs in the container is no host tool, whatever its quotes hold or however many lines it spreads over.
kept=('timeout 600 $(WEB_TOOLS) npm ci' 'sudo docker run --rm node:26 sh -c "npm ci"' 'bash -c "make in-npm npm ci"' 'bash scripts/x.sh npm'
  'command -v npm' 'bash -c "echo npm; docker run node:26 npm ci"' 'timeout --help npm ci' '$(WEB_TOOLS) sh -c "cd web && npm ci && npx ng test"' 'docker run --rm node:26 \\\n\t  npm ci'
  '@echo "npm ci" # && composer install')
for recipe in "${kept[@]}"; do
  d=$(tree); printf '\nlint:\n\t%b\n' "$recipe" >> "$d/Makefile"
  out=$(run "$d"); check "the recipe « $recipe » runs none on the host and passes" $? 0 "$out" "OK"
done

step() { local d; d=$(tree); printf '%b' "$1" >> "$d/.github/workflows/ci.yml"; echo "$d"; }
d=$(step '      - run: |\n          make bootstrap\n          npm ci\n')
out=$(run "$d"); check "a host tool on a later line of a step's block is refused by its line" $? 1 "$out" "ci.yml:8 names a host toolchain step: npm ci"
d=$(step '      - name: Types\n        run: >-\n          composer install\n        env:\n          A: 1\n')
out=$(run "$d"); check "a folded block is read as a block too" $? 1 "$out" "ci.yml:8 names a host toolchain step: composer install"
d=$(step '      - run: cd web && npm ci\n')
out=$(run "$d"); check "a host tool after another command of the step is refused" $? 1 "$out" "ci.yml:6"
d=$(step '      - run: "CI=1 vendor/bin/phpunit"\n')
out=$(run "$d"); check "vendor/bin in a quoted step is refused" $? 1 "$out" "ci.yml:6"
d=$(step '      - name: Build with npm\n        run: |\n          docker run --rm node:26 \\\n            npm ci\n          # npm ci would run on the runner\n          make tools CMD="php -v"\n        shell: bash\n')
out=$(run "$d"); check "a step naming a tool in its title, a container's command, a comment or make's own argument passes" $? 0 "$out" "OK"

# Every file a workflow's steps may live in is read: an action of ours, and either ending a workflow may carry.
d=$(tree); mkdir -p "$d/.github/actions/x"
printf 'runs:\n  using: composite\n  steps:\n    - shell: bash\n      run: npm ci\n' > "$d/.github/actions/x/action.yml"
out=$(run "$d"); check "an action of ours running a host tool is refused by its line" $? 1 "$out" ".github/actions/x/action.yml:5 names a host toolchain step: run: npm ci"
d=$(tree); printf 'jobs:\n  web:\n    steps:\n      - run: npm ci\n' > "$d/.github/workflows/nightly.yaml"
out=$(run "$d"); check "a workflow whose name ends in .yaml is read too" $? 1 "$out" ".github/workflows/nightly.yaml:4 names a host toolchain step: - run: npm ci"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
