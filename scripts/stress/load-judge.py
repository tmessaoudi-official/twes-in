#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""The load script's judge (scripts/stress/load.sh): holds a run's answers to what is promised.

    load-judge.py <run folder>

It reads what the run wrote there and writes report.md beside it, one line per route:

    answers.tsv   phase, route, code, milliseconds, when: one line per answer (scripts/stress/load.mjs)
    memory.tsv    when (ms since the epoch), bytes the api holds of its own (its cgroup's anonymous memory)
    run.json      sellers, slo_ms, cores, memory, uptime, hash_cpu_ms, hash_attempts, leak_kb

Red, each named: a phase the run never made, an answer that is no answer or a server's fault, a refusal of a seller's
request, a route whose p95 passes the promised time while the sellers work, and an api whose memory goes on growing with
the requests it answers. Sign-ins refused on purpose are the flood's work: their answer is 401, and neither their time nor
the sellers' beside them is held to the promise, only written down. So is a document's first print, which draws it when the
worker has not yet: sellers who never pause issue faster than two cores draw. Its answer must still be the document.
"""
import json
import pathlib
import sys

SELLING = ("large", "small")  # the phases held to the promised time
BESIDE = "flood"  # the sellers' own answers while the flood runs
FLOODS = ("hash", "flood-sign-ins")
DRAWN = ", perhaps drawn"  # how a route that may draw a document ends: timed, never judged on its time
MOST_BEFORE_JUDGED = 20  # under this many answers a p95 is one unlucky request


def percentile(values, share):
    ordered = sorted(values)
    return ordered[min(len(ordered) - 1, max(0, -(-len(ordered) * share // 100) - 1))]


def median(values):
    return percentile(values, 50)


def memory_growth(samples, answered):
    """KB the api kept per request between the run's second quarter and its last: the first is its warming up."""
    if len(samples) < 12:
        return None
    start, end = samples[0][0], samples[-1][0]
    quarter = (end - start) / 4
    early = [s for s in samples if start + quarter <= s[0] < start + 2 * quarter]
    late = [s for s in samples if s[0] >= end - quarter]
    if not early or not late:
        return None
    between = sum(1 for at in answered if early[len(early) // 2][0] <= at <= late[len(late) // 2][0])
    kept = median([s[1] for s in late]) - median([s[1] for s in early])
    return (kept / 1024 / between if between else None, kept, between)


def judge(folder):
    run = json.loads((folder / "run.json").read_text())
    slo = run["slo_ms"]
    phases, reds, report = {}, [], []
    for number, line in enumerate((folder / "answers.tsv").read_text().splitlines(), 1):
        fields = line.split("\t")
        if len(fields) != 5:
            raise SystemExit(f"load-judge: line {number} of answers.tsv is not an answer: {line!r}")
        phase, route, code, took, when = fields
        phases.setdefault(phase, {}).setdefault(route, []).append((int(code), float(took), int(when)))

    for phase in (*SELLING, BESIDE, *FLOODS):
        if phase not in phases:
            reds.append(f"the run holds no answer of the phase {phase}: it never happened")

    report.append(f"# Load, {run['sellers']} sellers on {run['cores']} cores and {run['memory']}\n")
    report.append(f"Machine load when each phase began: {run['uptime']}.\n")
    for phase, routes in phases.items():
        report.append(f"\n## {phase}\n\n| route | answers | p50 ms | p95 ms | p99 ms | most ms |\n|---|---:|---:|---:|---:|---:|")
        for route, answers in sorted(routes.items(), key=lambda each: -percentile([a[1] for a in each[1]], 95)):
            times = [a[1] for a in answers]
            p95 = percentile(times, 95)
            report.append(f"| {route} | {len(times)} | {median(times):.0f} | {p95:.0f} | {percentile(times, 99):.0f} | {max(times):.0f} |")
            wanted = (lambda code: code == 401) if phase in FLOODS else (lambda code: 200 <= code <= 299)
            wrong = {}
            for code, _, _ in answers:
                if not wanted(code):
                    wrong[code] = wrong.get(code, 0) + 1
            for code, times_seen in sorted(wrong.items()):
                said = "nothing answered" if code == 0 else f"answered {code}"
                reds.append(f"{phase}: {route} {said} {times_seen} time(s) of {len(answers)}")
            if phase in SELLING and not route.endswith(DRAWN) and len(times) >= MOST_BEFORE_JUDGED and p95 >= slo:
                reds.append(f"{phase}: {route} took {p95:.0f} ms at its p95 over {len(times)} answers, promised under {slo}")
        if phase in SELLING and not any(len(a) >= MOST_BEFORE_JUDGED for a in routes.values()):
            reds.append(f"{phase}: no route was asked {MOST_BEFORE_JUDGED} times: too little to judge")

    samples = [tuple(int(v) for v in line.split("\t")) for line in (folder / "memory.tsv").read_text().splitlines()]
    answered = sorted(a[2] for phase in SELLING for answers in phases.get(phase, {}).values() for a in answers)
    growth = memory_growth(samples, answered)
    if growth is None or growth[0] is None:
        reds.append("the api's memory was not sampled enough to say whether it leaks")
    else:
        each, kept, between = growth
        report.append(f"\n## Memory\n\nThe api kept {kept / 1048576:.0f} MB more over {between} requests: {each:.1f} KB a request, at most {run['leak_kb']} allowed.")
        if each > run["leak_kb"]:
            reds.append(f"the api leaks: {each:.1f} KB kept by each of {between} requests, at most {run['leak_kb']} allowed")
    if run["hash_attempts"] > 0:
        report.append(f"\n## Sign-ins\n\nA refused sign-in costs {run['hash_cpu_ms'] / run['hash_attempts']:.0f} ms of processor ({run['hash_attempts']} made one after another).")
    else:
        reds.append("no sign-in's cost was measured")
    report.append("\n## Verdict\n\n" + ("Green." if not reds else "\n".join(f"- RED: {red}" for red in reds)))
    (folder / "report.md").write_text("\n".join(report) + "\n")
    return reds


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit("load-judge.py <run folder>")
    found = judge(pathlib.Path(sys.argv[1]))
    for each in found:
        print(f"load-judge: {each}", file=sys.stderr)
    if found:
        sys.exit(1)
    print("load-judge: every route kept its promise, nothing failed, the api kept its memory")
