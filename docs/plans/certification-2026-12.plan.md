# certification-2026-12 Plan

## Goal
The developer asked on 2026-12-21: verify and certify everything implemented here, in as many rounds as it takes, until no
finding of any severity (P0 to P4) is left.

What « clean » means here: for a layer below, two rounds in a row with fresh reviewers found nothing new, every check
that can run was run, and every one that could not is named. It is a statement about that layer, never « no bug exists ».

## Decisions Log
- [2026-12-21 22:18] AGREED: Certify everything implemented here, in as many rounds as it takes, until no finding from P0 to P4 is left (the developer, 2026-12-21).
- [2026-12-21 22:18] ASSUMED (review): Scope is the widest reading, the whole tree, worked narrowest first: the red scans, the last batch, everything since the last release tag, then the rest — because the developer said absolutely everything and this session had written no code; advisor() agreed. Alternatives: the last batch alone, or since the last tag alone.
- [2026-12-21 22:18] ASSUMED (review): For this certification only, independent reviewers find and refute beside advisor(), the five-round cap is lifted and P2 and P3 are fixed rather than deferred — because the developer asked for rounds until nothing is left with multi-agent work switched on, which is later than the advisor-only ruling of 2026-11-15 and the deferral ruling of 2026-11-10; both stand for everything else. Alternatives: advisor() alone, which cannot read the code itself.
- [2026-12-21 22:19] AGREED: The scope is the whole platform, every area of the tree, not the last batch nor what a session wrote (the developer, 2026-12-21, by message).
- [2026-12-22 05:59] AGREED: Wrap up: everything green, committed and pushed, then stop (the developer, 2026-12-22, by message). It ends « until nothing is left » above: the rounds stopped before any area had two clean ones.
- [2026-12-22 05:59] AGREED: Every version, pin, dependency and package goes to the latest possible (the developer, 2026-12-22, by message).
- [2026-12-22 05:59] ASSUMED (review): Doctrine ORM stays at 3.7 — because 3.8 compares a date by its stored value, so two saves in one second no longer move the version of a document whose lines alone changed, and a stale editor was not refused; the four documents' own test caught it. Alternatives: a version moved by hand wherever children change, to be built before 3.8 is taken.
- [2026-12-22 05:59] ASSUMED (review): The 148 other picks made while the fixes were written are in `certification-2026-12.picks.md`, one line each — because they are too many to read here. Alternatives: all of them in this log.

## Formal Plan

1. **L0, the red scans**: every advisory and image finding of `advisory-feeds` and `image-scan` taken by its fixed release.
   One with no fixed release is triaged with its verdict and date, and stays listed below as open.
2. **L1, the baseline by execution**: `make gate`, `make stress`, `make e2e`, on the frozen commit.
3. **L2, the last batch**: `a9964850b..dd867bbae` (36 commits, 439 files), read as changes.
4. **L3, the whole platform, area by area** (6,123 files): every API context and module, every web feature and its shared
   canon, the images, scripts, gates and documents. Money, fiscal, tenancy and sign-in first.
5. **L4, the whole platform across areas**: each role's jobs, each record's life, each write's stale screens, each input's
   way back, and the running application in a browser.

A round: reviewers read a frozen commit in `.claude/worktrees/cert-r<N>`, read-only, at most five at once, running no
suite. Others then try to refute each finding. What survives gets a failing test, its fix, its class swept, and one gate
per batch. The next round reads the fixes too, and is told what was already found or refuted.

Severity: P0 breaks a law, loses data or opens a hole; P1 a wrong result a person meets; P2 a wrong result in a corner, or
a missing guard; P3 a quality defect with no wrong result; P4 wording, a stale comment, a stale document.

A security finding is named here in general terms only (docs/SPEC.md § 7, 2026-12-02); its detail stays out of the tree.

## Status
<!-- progress-block v1 -->
| # | Step | Size | State | Evidence | Files |
|---|------|------|-------|----------|-------|
| L0 | The red weekly scans | M | doing | - | - |
| L1 | Baseline: gate, stress, e2e | M | doing | - | - |
| L2 | The last batch, 36 commits | L | doing | - | - |
| L3 | The whole platform, area by area | L | todo | - | - |
| L4 | The whole platform across areas, and in a browser | L | todo | - | - |
<!-- /progress-block -->
### Blocked
### Needs input
### Needs research
### Fragile
### Known issues
- 2026-12-22 00:35, found by a builder, not yet built: goods delivered, invoiced from their note and credited whole cannot be invoiced again from it (`invoicedQuantities` counts the credited invoice), and lines typed by hand move the stock a second time. Wanted: an invoice credited whole gives its delivery-note quantities back, except those its credit notes returned to stock, and the note reads as before it was invoiced.
- 2026-12-22 00:35: rows of `stable-release.plan.md` marked `deferred` (P2/P3 for the next release, S1.15c among them) are open findings of this platform; the certification counts them until fixed.
