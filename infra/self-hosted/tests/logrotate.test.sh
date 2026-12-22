#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The shipped logrotate configuration, run for real against a copy pointed at a temporary directory: it parses, it
# rotates every channel's file, and a writer that kept its file open (as the API's PHP workers do) still writes to
# the live file afterwards, not to the rotated one.
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
CONF=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/logrotate.conf
pass=0; fail=0
check() { if [[ "$2" == "$3" ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (got '$2', wanted '$3')"; fi; }
command -v logrotate >/dev/null || { echo "logrotate is not installed"; exit 1; }
echo "self-hosted logrotate"

dir=$(mktemp -d) || exit 1
sed "s#/var/log/twes-in/#$dir/#" "$CONF" > "$dir/twes-in.conf"
check "the copy points at the temporary directory" "$(grep -c "^$dir/\*\.log {" "$dir/twes-in.conf")" 1

out=$(logrotate -d -s "$dir/state" "$dir/twes-in.conf" 2>&1); code=$?
check "logrotate reads the configuration without an error" "$code" 0
check "and names no error" "$(grep -ci 'error' <<<"$out")" 0

printf '{"channel":"request","message":"before"}\n' > "$dir/request.log"
printf '{"channel":"doctrine","message":"before"}\n' > "$dir/doctrine.log"
exec 3>>"$dir/request.log"
logrotate -f -s "$dir/state" "$dir/twes-in.conf"; code=$?
check "a forced rotation succeeds" "$code" 0
check "each channel's file was rotated" "$(find "$dir" -name '*.log-*' | wc -l | tr -d ' ')" 2
check "the rotated request file holds what was written before" "$(cat "$dir"/request.log-* | grep -c before)" 1
printf '{"channel":"request","message":"after"}\n' >&3
exec 3>&-
check "a writer that kept the file open writes to the live file" "$(grep -c after "$dir/request.log")" 1
check "and not to the rotated one" "$(cat "$dir"/request.log-* | grep -c after)" 0

# The size limit is for a log that fills in an afternoon: past it, a later run the same day rotates again, unforced.
# Two rotations of one day under one name, and logrotate skipped the second: the file went on growing.
sed -i 's/maxsize 100M/maxsize 1k/' "$dir/twes-in.conf"
sleep 1 # a rotation's name holds its second
for ((line = 0; line < 100; line++)); do printf '{"channel":"request","message":"flood %d"}\n' "$line"; done >> "$dir/request.log"
out=$(logrotate -s "$dir/state" "$dir/twes-in.conf" 2>&1); code=$?
check "a file past the size limit, rotated already that day: rotated again" "$code" 0
check "  without a word of a name already taken" "$(grep -c 'already exists' <<<"$out")" 0
check "  the live file emptied" "$(wc -c < "$dir/request.log" | tr -d ' ')" 0
check "  each rotation kept" "$(find "$dir" -name 'request.log-*' | wc -l | tr -d ' ')" 2
check "  its lines in one of them, none lost" "$(find "$dir" -name 'request.log-*' -exec cat {} + | grep -c flood)" 100
check "a file under it waits for its day" "$(find "$dir" -name 'doctrine.log-*' | wc -l | tr -d ' ')" 1

rm -rf "$dir"

# A host that ran the configuration without the second in its names: logrotate looks for rotations by the names it writes
# now, so it would neither count nor remove those, and their lines, who asked for what included, would stay for good.
dir=$(mktemp -d) || exit 1
sed "s#/var/log/twes-in/#$dir/#" "$CONF" > "$dir/twes-in.conf"
rotate() { printf '{"channel":"security","message":"%s"}\n' "$1" > "$dir/security.log"; logrotate -f -s "$dir/state" "$dir/twes-in.conf" 2>&1; }
named() { find "$dir" -name "$1" | wc -l | tr -d ' '; }
for day in {01..13}; do : > "$dir/security.log-202612$day.gz"; done
: > "$dir/security.log-20261214"; : > "$dir/security.log-notes"; : > "$dir/mysecurity.log-20261201.gz"
out=$(rotate first); code=$?
check "rotations named before the second was added: a rotation succeeds" "$code" 0
check "  and says nothing" "$out" ""
check "  the oldest gives way, fourteen in all" "$(named 'security.log-2*')" 14
check "  the oldest, and not another" "$(named 'security.log-20261201.gz') $(named 'security.log-20261202.gz') $(named 'security.log-20261214')" "0 1 1"
check "  what is no rotation of this log stays" "$(named 'security.log-notes') $(named 'mysecurity.log-20261201.gz')" "1 1"
for day in {01..13}; do : > "$dir/security.log-202612$day-17960000$day.gz"; done
sleep 1 # a rotation's name holds its second
out=$(rotate last)
check "  once fourteen bear the new name, none of the old is left" "$(named 'security.log-????????') $(named 'security.log-????????.gz') $(named 'security.log-????????-*')" "0 0 14"

rm -rf "$dir"
echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
