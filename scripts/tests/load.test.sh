#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
ROOT=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
JUDGE=$ROOT/scripts/stress/load-judge.py
LOAD=$ROOT/scripts/stress/load.sh
LAYER=$ROOT/scripts/stress/load.compose.yaml
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
echo "load"

# A run that kept every promise: 600 answers over 60 s in each shape, the sign-ins refused, the api's memory level once
# it has warmed up. PLAN is a line of python that changes it before it is written.
run() {
  local d; d=$(mktemp -d)
  PLAN=${1:-pass} python3 -I - "$d" <<'PY'
import json, os, pathlib, sys
out = pathlib.Path(sys.argv[1])
answers = [["large" if at < 60000 else "small", "GET /invoices" if n % 2 else "POST /invoices", 200 + n % 2, 100 + n % 50, at]
           for n, at in enumerate(range(0, 120000, 100))]
answers += [["flood", "GET /invoices", 200, 2000, 130000 + n] for n in range(50)]
answers += [["hash", "POST /auth/login, refused", 401, 90, 125000 + n] for n in range(20)]
answers += [["flood-sign-ins", "POST /auth/login, refused", 401, 900, 130000 + n] for n in range(50)]
memory = [[at, (300 if at > 20000 else 200) * 1048576 + at % 7000] for at in range(0, 120000, 2000)]
facts = {"sellers": 5, "slo_ms": 500, "cores": 2, "memory": "4 GB", "uptime": "large 0.5", "hash_cpu_ms": 1600, "hash_attempts": 20, "leak_kb": 16}
exec(os.environ["PLAN"])
(out / "answers.tsv").write_text("".join("\t".join(map(str, a)) + "\n" for a in answers))
(out / "memory.tsv").write_text("".join(f"{at}\t{held}\n" for at, held in memory))
(out / "run.json").write_text(json.dumps(facts))
PY
  echo "$d"
}
judge() { python3 -I "$JUDGE" "$1" 2>&1; }

d=$(run); out=$(judge "$d"); check "a run that kept every promise is green" $? 0 "$out" "every route kept its promise"
check "its report gives each route's times" 0 0 "$(cat "$d/report.md")" "| GET /invoices | 300 | "
check "and what a refused sign-in costs" 0 0 "$(cat "$d/report.md")" "costs 80 ms of processor"
check "and how busy the machine was" 0 0 "$(cat "$d/report.md")" "large 0.5"

d=$(run 'answers = [[p, r, c, 700 if p == "small" and r == "GET /invoices" and n % 10 < 2 else t, w] for n, (p, r, c, t, w) in enumerate(answers)]'); out=$(judge "$d")
check "a route slow for one answer in ten is red, named with its shape" $? 1 "$out" "small: GET /invoices took 700 ms at its p95"

d=$(run 'answers[41][3] = 9000'); out=$(judge "$d"); check "one slow answer among hundreds is not a p95" $? 0 "$out" "kept its promise"

d=$(run 'answers += [["large", "GET /pdf, perhaps drawn", 200, 1500, 100 + n] for n in range(30)]'); out=$(judge "$d")
check "a document drawn as it is first printed is written down, not judged on its time" $? 0 "$out" "kept its promise"
d=$(run 'answers += [["large", "GET /pdf, perhaps drawn", 503 if n == 3 else 200, 1500, 100 + n] for n in range(30)]'); out=$(judge "$d")
check "a document that could not be drawn is red" $? 1 "$out" "perhaps drawn answered 503"
d=$(run 'answers[41][2] = 500'); out=$(judge "$d"); check "one server fault is red" $? 1 "$out" "large: GET /invoices answered 500 1 time(s) of 300"
d=$(run 'answers[700][2] = 0'); out=$(judge "$d"); check "one request nothing answered is red" $? 1 "$out" "nothing answered 1 time(s)"
d=$(run 'answers[41][2] = 429'); out=$(judge "$d"); check "a seller held back is red" $? 1 "$out" "answered 429"
d=$(run 'answers[1205][2] = 503'); out=$(judge "$d"); check "a fault answered to a seller while the flood runs is red" $? 1 "$out" "flood: GET /invoices answered 503"
d=$(run 'answers[-1][2] = 200'); out=$(judge "$d"); check "a flooding sign-in let in is red" $? 1 "$out" "flood-sign-ins: POST /auth/login, refused answered 200"

d=$(run 'memory = [[at, held + at * 6000] for at, held in memory]'); out=$(judge "$d")
check "an api that keeps part of every request is red" $? 1 "$out" "the api leaks"
d=$(run 'memory = memory[:5]'); out=$(judge "$d"); check "a memory hardly sampled is red, never taken for level" $? 1 "$out" "not sampled enough"

for phase in large small flood hash flood-sign-ins; do
  d=$(run "answers = [a for a in answers if a[0] != '$phase']"); out=$(judge "$d")
  check "a run without its phase $phase is red" $? 1 "$out" "no answer of the phase $phase"
done
d=$(run 'answers = [a for n, a in enumerate(answers) if a[0] != "large" or n < 30]'); out=$(judge "$d")
check "a phase of a few answers is red: too little to judge" $? 1 "$out" "large: no route was asked 20 times"
d=$(run 'facts["hash_attempts"] = 0'); out=$(judge "$d"); check "a run that measured no sign-in's cost is red" $? 1 "$out" "no sign-in's cost"
d=$(run); echo "half a line" >> "$d/answers.tsv"; out=$(judge "$d"); check "a line that is no answer stops the judge" $? 1 "$out" "is not an answer"

# The machine the promise is made for: every container that answers shares two cores, and their memory adds up to 4 GB.
out=$(python3 -I - "$LAYER" <<'PY'
import re, sys
text = open(sys.argv[1]).read()
services = dict(re.findall(r"^  ([a-z-]+):\n((?:(?:    .*|\s*)\n)+)", text.split("\nservices:\n")[1], re.M))
measured = {name: body for name, body in services.items() if name not in ("loader", "sellers", "migrate")}
total = sum(int(re.search(r"mem_limit: (\d+)m", body).group(1)) for body in measured.values())
swap = [name for name, body in measured.items() if re.search(r"mem_limit: (\S+)", body).group(1) != re.search(r"memswap_limit: (\S+)", body).group(1)]
loose = [name for name, body in measured.items() if "<<: *machine" not in body]
print(f"{len(measured)} services, {total} MB, swap {swap}, off the shared cores {loose}, default {re.search('LOAD_CORES:-([0-9,]+)', text).group(1)}")
PY
)
check "the measured containers share two cores and 4 GB, with no swap" $? 0 "$out" "8 services, 4096 MB, swap [], off the shared cores [], default 0,1"
check "the api's workers live as long as the run, or a leak they keep is given back unseen" \
  "$(sed -n '/^  api:/,/^  [a-z]/p' "$LAYER" | grep -c 'FRANKENPHP_LOOP_MAX: "0"')" 1 "" ""

out=$(COMPOSE_PROJECT_NAME=twes-in bash "$LOAD" 2>&1); check "another compose project is refused" $? 2 "$out" "it runs as twes-load only"
out=$(bash "$LOAD" --quick 2>&1); check "an unknown argument is refused" $? 2 "$out" "unknown argument --quick"
out=$(LOAD_SECONDS=soon bash "$LOAD" 2>&1); check "a duration that is no number is refused" $? 2 "$out" "SECONDS_EACH is soon"
out=$(LOAD_COMPANIES=3 bash "$LOAD" 2>&1); check "fewer small companies than sellers is refused" $? 2 "$out" "each work in a small company"

echo "$pass passed, $fail failed"
((fail == 0))
