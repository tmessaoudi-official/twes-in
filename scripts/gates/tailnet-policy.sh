#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The shop's Tailscale policy, infra/onprem/tailnet-policy.hujson, opens what docs/START.md § 16 says and nothing else:
# the application (tcp 443) to whoever is signed in to the network, a shell (tcp 22) to the maintainer's group alone, both
# on the shop's tagged computer. Any other grant, port, source or destination reds, as does a section the gate does not
# read (`acls`, `nodeAttrs`, which opens the internet's funnel): a policy is pasted whole, so whatever it says is live.
#   shell    asked again at each connection (`check`), never root's
#   tests    Tailscale refuses to save a policy they contradict: they deny 22 to a clerk, and 445, 3389 and Tailscale's
#            door (8446) to both
#   nobody   the only addresses are example.com's: the tree is public, and a person's address is given at the console
# Usage: tailnet-policy.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
file=infra/onprem/tailnet-policy.hujson
[[ -f "$root/$file" ]] || { echo "tailnet-policy: FAIL — found no $file"; exit 1; }
policy=$(grep -vE '^[[:space:]]*//' "$root/$file" | jq -c . 2>&1) \
  || { echo "tailnet-policy: FAIL — $file cannot be read (a comment has a line of its own, no comma follows a list's last item): $policy"; exit 1; }
problems=$(jq -r '
  def app: {src: ["autogroup:member"], dst: ["tag:twes-shop"], ip: ["tcp:443"]};
  def shell: {src: ["group:twes-maintainer"], dst: ["tag:twes-shop"], ip: ["tcp:22"]};
  def denied($src): [(.tests // [])[] | select(.src == $src) | (.deny // [])[]];
  def missing($src; $ports): [$ports[] | "tag:twes-shop:\(.)"] - denied($src) | .[] | "the tests do not deny \(.) to \($src)";
  (keys - ["groups", "tagOwners", "grants", "ssh", "tests"] | .[] | "« \(.) » is not a section this gate reads: what it opens is said by nobody"),
  ((.grants // []) - [app, shell] | .[] | "it opens more than the application and the maintainer'"'"'s shell: \(tojson)"),
  ([app, shell] - (.grants // []) | .[] | "it no longer opens \(tojson)"),
  (if .ssh == [{action: "check", src: ["group:twes-maintainer"], dst: ["tag:twes-shop"], users: ["autogroup:nonroot"]}] then empty
   else "the shell is not the maintainer'"'"'s alone, asked again (check) and never root'"'"'s: \(.ssh | tojson)" end),
  (if .tagOwners == {"tag:twes-shop": ["autogroup:admin"]} then empty else "the tag is given by others than the network'"'"'s administrators: \(.tagOwners | tojson)" end),
  missing("clerk@example.com"; [22, 445, 3389, 8446]), missing("maintainer@example.com"; [445, 3389, 8446]),
  ([.. | strings | scan("[^\\s\",:]+@[^\\s\",]+") | select(endswith("@example.com") | not)] | unique | .[] | "it names \(.): an address is given at the console, never kept in the tree")
' <<<"$policy" 2>&1) || problems="it could not be checked: $problems"
if [[ -n "$problems" ]]; then
  printf 'tailnet-policy: FAIL — %s:\n%s\n' "$file" "$(sed 's/^/  /' <<<"$problems")"
  exit 1
fi
echo "tailnet-policy: OK — the application to everyone signed in, a shell to the maintainer, nothing else"
