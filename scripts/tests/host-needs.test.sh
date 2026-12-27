#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The checks run on the host itself (they drive its Docker) say at once what they need and the machine lacks, before
# they start anything, and docs/START.md § 1 names each of those tools.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
pass=0; fail=0
check() { if [[ "$2" == 0 ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1"; echo "${3:-}" | sed -n '1,6s/^/       /p'; fi; }
TOOLS='curl|flock|gh|gpg|ip|jq|python3'

# A machine holding what every Linux host does and none of the tools above; its docker writes down that it was called.
bin=$TMPDIR/bin; mkdir "$bin"
for tool in awk basename bash cat chmod cp cut date dirname env find git grep head id ls mkdir mktemp mv printf rm sed seq sleep sort stat tail tee touch tr uname uniq wc xargs; do
  path=$(type -P "$tool") && ln -s "$path" "$bin/$tool"
done
printf '#!%s\necho "$*" >> "%s/docker-calls"; exit 1\n' "$(type -P bash)" "$TMPDIR" > "$bin/docker"; chmod +x "$bin/docker"

echo "host-needs: a check says the tools it needs and the machine lacks before it starts anything"
# Each check with the arguments it would be given; deploy-check and the restore drill need Docker alone. A line running
# in a container (exec -T) calls that container's own tools.
guide=$(sed -n '/^## 1\. /,/^## 2\. /p' "$root/docs/START.md")
while read -r script args; do
  used=$(grep -v '^[[:space:]]*#' "$root/$script" | grep -v 'exec -T' | grep -oE "(^|[|;&(!{]|\\\$\(|<\(|\bif|\bthen|\bdo) *($TOOLS) " | grep -oE "$TOOLS" | sort -u | tr '\n' ' ')
  declared=$(sed -nE 's#^bash "\$root/scripts/lib/host-needs\.sh" [a-z-]+ ([a-z0-9 ]+)( \|\| exit 2)?$#\1#p' "$root/$script" | tr ' ' '\n' | sort -u | tr '\n' ' ')
  missing=; for tool in $used; do [[ " $declared" == *" $tool "* ]] || missing+="$tool "; done
  check "$script declares the tools it calls: ${used:-none}" "$([[ -z "$missing" ]]; echo $?)" "not declared: $missing"
  [[ "$args" != none ]] || continue
  rm -f "$TMPDIR/docker-calls"; before=$(ls "$root/var/stress" 2>/dev/null)
  read -ra given <<<"${args/none-given/}"
  out=$(env -i HOME="$TMPDIR" TMPDIR="$TMPDIR" PATH="$bin" "$bin/bash" "$root/$script" "${given[@]}" 2>&1); code=$?
  unnamed=; for tool in $declared; do [[ "$out" == *"$tool"* ]] || unnamed+="$tool "; done
  check "  without them it stops, exit 2, naming each" "$([[ $code -eq 2 && -n "$declared" && -z "$unnamed" && "$out" == *"needs"* ]]; echo $?)" "exit $code, not named: $unnamed$out"
  check "  with nothing started" "$([[ ! -e "$TMPDIR/docker-calls" && "$(ls "$root/var/stress" 2>/dev/null)" == "$before" ]]; echo $?)" "$(cat "$TMPDIR/docker-calls" 2>/dev/null)"
  for tool in $declared; do
    [[ "$guide" == *"\`$tool\`"* ]]; check "  docs/START.md § 1 names $tool" $?
  done
done <<LIST
scripts/onprem/onprem-check.sh none-given
scripts/onprem/move-check.sh none-given
scripts/onprem/update-rehearsal.sh $TMPDIR
scripts/monitor/monitor-check.sh none-given
scripts/staging/staging-check.sh none-given
scripts/stress/chaos.sh none-given
scripts/stress/load.sh none-given
scripts/security/advisory-feeds.sh none-given
scripts/security/runtime-advisories.sh --images localhost/x
scripts/outdated.sh none-given
scripts/release/tag-release.sh localhost/x v2026.01.01.1
scripts/deploy/deploy-check.sh none
scripts/backup/restore-drill.sh none
LIST

out=$(bash "$root/scripts/lib/host-needs.sh" some-check bash sed 2>&1); check "a machine holding them all goes on, without a word" "$([[ $? -eq 0 && -z "$out" ]]; echo $?)" "$out"
out=$(bash "$root/scripts/lib/host-needs.sh" some-check bash no-such-tool 2>&1); code=$?
check "only what is missing is named" "$([[ $code -eq 2 && "$out" == *"no-such-tool"* && "$out" != *"bash,"* ]]; echo $?)" "$out"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
