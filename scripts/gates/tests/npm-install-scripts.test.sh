#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/npm-install-scripts.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree shaped like the real one: the Makefile's install, the image's, the live container's, and the manifest's policy.
tree() {
  local d; d=$(mktemp -d); mkdir -p "$d/infra/web" "$d/web" "$d/.github/workflows" "$d/scripts/tests"
  printf 'NPM_INSTALL := { npm ci --strict-allow-scripts --no-audit --no-fund && touch x; }\n' > "$d/Makefile"
  cat > "$d/infra/web/Dockerfile" <<'EOF'
FROM node:26 AS build
RUN --mount=type=secret,id=extra_ca \
    if [ -s /run/secrets/extra_ca ]; then export NODE_EXTRA_CA_CERTS=/run/secrets/extra_ca; fi \
 && npm ci --strict-allow-scripts --no-audit --no-fund
EOF
  cat > "$d/infra/web/tools.Dockerfile" <<'EOF'
FROM node:26
RUN npm install --global --no-audit "playwright@1.60.0"
EOF
  printf '#!/bin/sh\n# npm ci in a comment is not an install\nnpm ci --strict-allow-scripts --no-audit\n' > "$d/infra/web/live.sh"
  printf '{\n  "name": "w",\n  "allowScripts": {\n    "esbuild": false\n  }\n}\n' > "$d/web/package.json"
  printf 'run_it() { npm ci; }\n' > "$d/scripts/tests/fixture.test.sh"
  echo "$d"
}
run() { bash "$GATE" --root "$1" 2>&1; }
echo "npm install scripts gate"

d=$(tree); out=$(run "$d"); check "every install under the policy passes, a global install and a test's fixture aside" $? 0 "$out" "OK — 3 installs"

d=$(tree); sed -i 's/npm ci --strict-allow-scripts/npm ci/' "$d/Makefile"
out=$(run "$d"); check "an npm ci in the Makefile without --strict-allow-scripts is refused with its line" $? 1 "$out" "Makefile:1"

d=$(tree); sed -i 's/ && npm ci --strict-allow-scripts/ \&\& npm ci/' "$d/infra/web/Dockerfile"
out=$(run "$d"); check "an image's npm ci on a continuation line is refused at that line" $? 1 "$out" "infra/web/Dockerfile:4"

d=$(tree); sed -i 's/^npm ci --strict-allow-scripts/npm ci/' "$d/infra/web/live.sh"
out=$(run "$d"); check "a container script's npm ci is refused too" $? 1 "$out" "infra/web/live.sh:3"

d=$(tree); printf 'jobs:\n  web:\n    steps:\n      - run: cd web && npm install\n' > "$d/.github/workflows/ci.yml"
out=$(run "$d"); check "a project npm install in a workflow is refused (it runs the same scripts)" $? 1 "$out" ".github/workflows/ci.yml:4"

# npm takes its options before its verb too, each with or without a value.
for written in 'npm --prefix web ci' 'npm -C web install' 'npm --loglevel=error --prefix web i' 'npm --silent ci'; do
  d=$(tree); printf 'web:\n\t%s\n' "$written" >> "$d/Makefile"
  out=$(run "$d"); check "« $written » is an install, refused without the flag" $? 1 "$out" "Makefile:3 runs npm"
done
d=$(tree); printf 'web:\n\tnpm --strict-allow-scripts --prefix web ci\n\tnpm --prefix web run ci\n' >> "$d/Makefile"
out=$(run "$d"); check "  passes with it, and a script of the manifest named ci is none" $? 0 "$out" "OK — 4 installs"

d=$(tree); printf '#!/usr/bin/env bash\nnpm ci\n' > "$d/scripts/twes"; printf 'npm ci\n' > "$d/scripts/NOTES"
out=$(run "$d"); check "a shell script with no extension is read by its first line" $? 1 "$out" "scripts/twes:2 runs npm ci"
[[ "$out" != *NOTES* ]]; check "  and a file that is no script is left out" $? 0 "$out" ""

# An install laid out over lines, or holding a quoted value, is still one install, told at the line it starts on.
d=$(tree); printf '#!/bin/sh\nset -eu\nnpm \\\n  --prefix web \\\n  ci\n' > "$d/scripts/laid.sh"
out=$(run "$d"); check "an install whose options and verb follow on the next lines is refused at its first" $? 1 "$out" "scripts/laid.sh:3 runs npm ci"
d=$(tree); printf 'npm \\\n  --prefix web \\\n  ci \\\n  --strict-allow-scripts\n' > "$d/scripts/laid.sh"
out=$(run "$d"); check "  passes with the flag on a line of its own" $? 0 "$out" "OK — 4 installs"
d=$(tree); printf 'FROM node:26\nRUN npm ci \\\n# reviewed scripts only\n  --strict-allow-scripts\n' > "$d/infra/web/b.Dockerfile"
out=$(run "$d"); check "  and past a comment an image's build drops" $? 0 "$out" "OK — 4 installs"
for written in 'npm --prefix "web dir" ci' "npm --prefix='web dir' ci" '[ $# -gt 0 ] || npm ci'; do
  d=$(tree); printf '%s\n' "$written" > "$d/scripts/quoted.sh"
  out=$(run "$d"); check "« $written » is an install" $? 1 "$out" "scripts/quoted.sh:1 runs npm ci"
done
for first in '#!/usr/bin/env sh' '#!/usr/bin/env -S sh -eu' '#!/bin/dash'; do
  d=$(tree); printf '%s\nnpm ci\n' "$first" > "$d/scripts/twes"
  out=$(run "$d"); check "« $first » is a shell script's first line" $? 1 "$out" "scripts/twes:2 runs npm ci"
done
d=$(tree); printf '#!/usr/bin/env fish\nnpm ci\n' > "$d/scripts/NOTES"
out=$(run "$d"); check "  and another program's is not" $? 0 "$out" "OK — 3 installs"

# npm's own way past the policy: its refusal names --dangerously-allow-all-scripts, and with it every denied script runs.
d=$(tree); sed -i 's/npm ci --strict-allow-scripts/npm ci --strict-allow-scripts --dangerously-allow-all-scripts/' "$d/Makefile"
out=$(run "$d"); check "an install that bypasses the policy with --dangerously-allow-all-scripts is refused" $? 1 "$out" "Makefile:1"

d=$(tree); printf 'export NPM_CONFIG_DANGEROUSLY_ALLOW_ALL_SCRIPTS=true\n' >> "$d/infra/web/live.sh"
out=$(run "$d"); check "  and so is its npm_config_ variable, in any case, anywhere the gate reads" $? 1 "$out" "infra/web/live.sh:4"

d=$(tree); printf '{\n  "name": "w"\n}\n' > "$d/web/package.json"
out=$(run "$d"); check "a manifest with no allowScripts is refused: the flag would stop every install" $? 1 "$out" "allowScripts"

d=$(tree); printf 'all:\n\ttrue\n' > "$d/Makefile"; rm "$d/infra/web/live.sh"
out=$(run "$d"); check "fewer installs than the floor is refused: a moved install is not a passing one" $? 1 "$out" "found 1"

# A reading cut short is no reading: what it had not reached was never held.
d=$(tree); ln -s /nowhere/at/all "$d/scripts/aaa.sh"; sed -i 's/npm ci --strict-allow-scripts/npm ci/' "$d/Makefile"
out=$(run "$d"); check "a file that cannot be read is refused by its name" $? 1 "$out" "scripts/aaa.sh cannot be read"
check "  and the others are still held" 1 1 "$out" "Makefile:1 runs npm ci without"
d=$(tree); mkdir "$d/bin"; printf '#!/bin/sh\necho found=3\nexit 3\n' > "$d/bin/python3"; chmod +x "$d/bin/python3"
out=$(PATH="$d/bin:$PATH" run "$d"); check "a reading that stopped before its end is refused, never read as no problem" $? 1 "$out" "stopped before its end"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
