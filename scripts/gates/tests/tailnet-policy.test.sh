#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
GATE=$HERE/tailnet-policy.sh
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# The tree's policy, each case changing one thing in its own copy; a change that finds nothing to change fails its case.
policy() { # what jq does to it
  local d; d=$(mktemp -d); mkdir -p "$d/infra/onprem"
  grep -vE '^[[:space:]]*//' "$ROOT/infra/onprem/tailnet-policy.hujson" > "$d/before"
  jq "$1" "$d/before" > "$d/infra/onprem/tailnet-policy.hujson"
  echo "$d"
}
refused() { # case, what jq does, what is said
  local d out; d=$(policy "$2"); out=$(bash "$GATE" --root "$d" 2>&1); check "$1" $? 1 "$out" "$3"
}

echo "tailnet-policy gate"
out=$(bash "$GATE" 2>&1); check "the tree's policy passes" $? 0 "$out" "OK — "
d=$(policy .); out=$(bash "$GATE" --root "$d" 2>&1); check "  and so does a copy with nothing changed" $? 0 "$out" "OK — "

refused "another port for everyone" '.grants[0].ip += ["tcp:3389"]' "it opens more than the application"
refused "every port" '.grants[0].ip = ["*"]' "it opens more than the application"
refused "every device" '.grants[0].dst = ["*"]' "it opens more than the application"
refused "a grant more" '.grants += [{"src": ["autogroup:member"], "dst": ["autogroup:self"], "ip": ["*"]}]' '"autogroup:self"'
refused "the shell for everyone" '.grants[1].src = ["autogroup:member"]' '"tcp:22"'
refused "the application opened to nobody" '.grants |= .[1:]' "it no longer opens"
refused "the older section, which opens beside the grants" '.acls = [{"action": "accept", "src": ["*"], "dst": ["*:*"]}]' "« acls » is not a section"
refused "the internet's funnel" '.nodeAttrs = [{"target": ["tag:twes-shop"], "attr": ["funnel"]}]' "« nodeAttrs » is not a section"
refused "a shell never asked again" '.ssh[0].action = "accept"' "asked again (check)"
refused "root's shell" '.ssh[0].users += ["root"]' "never root's"
refused "the tag given by anyone" '.tagOwners["tag:twes-shop"] = ["autogroup:member"]' "the tag is given by others"
refused "the remote desktop no longer refused to a clerk" '.tests[0].deny -= ["tag:twes-shop:3389"]' "do not deny tag:twes-shop:3389 to clerk@example.com"
refused "the shared folders no longer refused to the maintainer" '.tests[1].deny -= ["tag:twes-shop:445"]' "do not deny tag:twes-shop:445 to maintainer@example.com"
refused "no tests at all" 'del(.tests)' "do not deny tag:twes-shop:22"
refused "a person's own address" '.groups["group:twes-maintainer"] = ["someone@shop.invalid"]' "it names someone@shop.invalid"

d=$(policy .); sed -i 's/^{$/{ \/\/ whole/' "$d/infra/onprem/tailnet-policy.hujson"
out=$(bash "$GATE" --root "$d" 2>&1); check "a policy that cannot be read is no pass" $? 1 "$out" "cannot be read"
rm "$d/infra/onprem/tailnet-policy.hujson"
out=$(bash "$GATE" --root "$d" 2>&1); check "nor one that is not there" $? 1 "$out" "found no infra/onprem/tailnet-policy.hujson"

echo "tailnet-policy gate: $pass passed, $fail failed"
((fail == 0))
