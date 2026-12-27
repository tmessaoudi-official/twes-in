# shellcheck shell=bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Sourced by the checks that install a shop for real (scripts/onprem/{onprem-check,move-check,update-rehearsal}.sh): who
# holds ports 80 and 443 on this machine, and what to do when it is the machine's own.
#
# A shop's edge publishes on every IPv4 address, and Linux refuses that while any program listens on any single one. Some of
# GitHub's runners start an egress proxy of theirs on 127.0.0.2:443 (actions/runner-images#15496): no fault of the shop's,
# nothing of ours to stop, and there again on the next run. The check's own copy then publishes on the two addresses the
# check asks, localhost and the machine's network one, and says so; the shop's file is never touched.

# What listens on 80 and 443, the program named where this account may read it, then the containers publishing them. Run on
# a failure's way out, under errexit: nothing in it may fail, and awk filters since finding nothing is no error here.
edge_ports_held() {
  echo "listening on 80 and 443 (ss), then the containers publishing them:" >&2
  if ! command -v ss >/dev/null; then echo "  (no ss here)" >&2
  elif ! { sudo -n ss -ltnp 2>/dev/null || ss -ltnp; } | awk 'NR == 1 || $4 ~ /:(80|443)$/' >&2; then echo "  (ss did not answer)" >&2; fi
  docker ps --format '{{.Names}} {{.Ports}}' | awk '/:(80|443)->/' >&2 || echo "  (docker ps did not answer)" >&2
}

# The loopback addresses other than 127.0.0.1 where a program holds 80 or 443; nothing when none does, or when one of the
# addresses the edge needs is held too, which nothing can be published around.
edge_ports_beside() {
  local listening
  command -v ss >/dev/null || return 0
  listening=$(ss -H -ltn) || return 1
  awk '$4 ~ /:(80|443)$/ { if ($4 ~ /^127\./ && $4 !~ /^127\.0\.0\.1:/) beside = beside (beside == "" ? "" : " ") $4; else needed = 1 }
    END { if (!needed && beside != "") print beside }' <<< "$listening"
}

# <tree> <index>: when such a program holds a port, compose.onprem.yaml in that copy of the index publishes on 127.0.0.1
# and this machine's network address instead of every address.
edge_ports_in_index() {
  local tree=$1 index=$2 beside lan file blob
  beside=$(edge_ports_beside) || { echo "edge-ports: ss did not say what listens here" >&2; return 1; }
  [[ -n "$beside" ]] || return 0
  lan=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p') || lan=
  [[ -n "$lan" ]] || { echo "edge-ports: $beside is held by this machine, and it has no network address to publish on beside localhost" >&2; return 1; }
  file=$(GIT_INDEX_FILE=$index git -C "$tree" show :compose.onprem.yaml) || return 1
  blob=$(awk -v lan="$lan" '
      match($0, /^ +- "0\.0\.0\.0:(80:80|443:443)"$/) {
        ports = $2; gsub(/"/, "", ports); sub(/^0\.0\.0\.0:/, "", ports); seen[ports]++; at = index($0, "-")
        printf "%s- \"127.0.0.1:%s\"\n%s- \"%s:%s\"\n", substr($0, 1, at - 1), ports, substr($0, 1, at - 1), lan, ports
        next
      }
      { print }
      END { exit !(seen["80:80"] == 1 && seen["443:443"] == 1) }' <<< "$file" | git -C "$tree" hash-object -w --stdin) \
    || { echo "edge-ports: compose.onprem.yaml no longer publishes \"0.0.0.0:80:80\" and \"0.0.0.0:443:443\", once each: read it again here" >&2; return 1; }
  GIT_INDEX_FILE=$index git -C "$tree" update-index --cacheinfo "100644,$blob,compose.onprem.yaml" || return 1
  echo "edge-ports: this machine holds $beside, so nothing here can publish on every address: the check's copy of the shop publishes on 127.0.0.1 and $lan" >&2
}
