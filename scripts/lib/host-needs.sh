#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# What a check run on the host itself needs there beyond docs/START.md § 1's Docker, make, bash and git: those that drive
# the host's Docker, sign with its keys or read GitHub as its user cannot run in the toolchain's container. Said before
# anything starts: a tool found missing halfway leaves containers, images and an hour behind it.
# Usage: host-needs.sh <the check's name> <tool>...     exit 2, naming each tool missing
set -uo pipefail
(($# >= 2)) || { echo "Usage: host-needs.sh <the check's name> <tool>..." >&2; exit 2; }
check=$1; shift
missing=()
for tool in "$@"; do type -P "$tool" >/dev/null || missing+=("$tool"); done
((${#missing[@]})) || exit 0
list=$(printf '%s, ' "${missing[@]}")
echo "$check: this check runs on the host and needs ${list%, } there: install what is missing, then run it again (docs/START.md § 1)" >&2
exit 2
