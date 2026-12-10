# stable-release — FINAL PLAN (for docs/plans/stable-release.plan.md § Formal Plan)

> A frozen copy of the PC's `var/claude/hardening-map/plan-final.md`, revision 2, committed 2026-12-10 so a cloud
> session reads each row's steps instead of inventing them (stable-release.plan.md, Decisions Log 2026-12-10 12:32).
> It is not kept up to date: the live state of every row is `stable-release.plan.md` § Status, and a later Decisions
> Log entry wins over anything here. Paths under `var/claude/` it names (the maps, `final/steps.tsv`, the scripts)
> stay on the PC.

Written 2026-11-01 10:08 (read from the clock) at master `627907205` (signed G), from `plan-draft.md` (127 steps), the
maps in `var/claude/hardening-map/`, `var/claude/design-system/lively.md` (revision 2) and `proposal.md`, and the
Decisions Log of `docs/plans/stable-release.plan.md` up to 2026-11-01 10:01. **Revision 2, 2026-11-01 11:08** (read
from the clock): the findings of `plan-final-attack.md` applied, answered one by one in § 13 « Critic answers »; the
Decisions Log re-read to 10:14, which answered the 20:33 question (autonomous mode, keep-going, unattended, confident
picks: on) and started P0, so this file is no longer « to paste after an answer »: it is the Formal Plan of the running
release, and § 9's status block carries the live state and evidence of `stable-release.plan.md` by id (S0.1, S0.2,
S0.3, S0.10 done; S0.4, S0.12 doing). The previous revision is kept as `plan-final.pre-attack.md`. The steps' source
table is `final/steps.tsv` (edited from revision 1 by `final/apply_attack.py`); `final/build.py` regenerates the phase
tables, the status block (merged with the live Status) and the effort simulation from it, and `final/splice.py` puts them
in this file (all run with the python:3.13-slim image, never host Python).

Binding (AGREED; later wins): 19:29 one release with a longer freeze, an RC rehearsed on the shop's real data and a
tested rollback; 19:34/19:35 Tailscale first, public path built and off; 20:40 no patch tag before the stable tag, the
2026-12-15 interim-patch rule, the deferrals stay out; **20:55 the scope split**; 21:01 public path built, hardened,
tested, off, host and ports installation settings; 21:01/21:07 two profiles « Commerce avec stock » / « Atelier sur
commande »; 21:07 no cloud sessions, 2 builders + 1 hunter, a review lens at the end of each phase, the shop check gates
three access steps only; 21:14 the 28 marked answers (all option a) and Google Drive through rclone with the
developer's pull copy; 22:03/23:04 the mockup decisions D1-D3; 23:12 + 2026-11-01 10:01 the lively layer, 9 days.
ASSUMED (review) entries 09:48 (L2, L5, T2, T11) and 10:14 (L4 swipe scope) are applied as picks and appear on the
S9.0 QA page; 10:14 AGREED: implementation started with P0.

## 0. Scope, trimmed to the 20:55 split

Rule applied: a draft row ships when the 20:55 list names it or a later AGREED entry (a marked 21:14 answer, the lively
layer) reinstates it; a row named for the next release, or never named, is out. Borderline rows carry a verdict tagged
`[ASSUMED verdict]`; each is on the S9.0 QA page and in § 9 below for the developer.

| Draft row | Verdict | Why |
|---|---|---|
| P0, P3, P4, P9 | IN whole | 20:55 « P0 whole », « P3 whole », « P4 whole », « P9 whole » |
| S1.1-S1.4, S1.6-S1.8, S1.10, S1.13, S1.14 | IN | the « uncorruptable core » list, item by item |
| S1.12 | IN, import files only | « fuzzing of import files »; public-route fuzzing is named next release |
| S1.11 | IN, load only | Q8 a / Q9 a marked; the 24 h soak is named next release |
| S1.9 | IN, trimmed | Q7 a marked: month grain, refusal of an earlier date, audited override |
| S1.5 | IN, trimmed to money and stock sites `[ASSUMED verdict]` | « concurrency of numbering and stock »; the other lock sites wait |
| S1.15 | IN `[ASSUMED verdict]` | data-integrity defects with a row are known bugs (DoD0) |
| S1.16 property tests, S1.17 long-open tab | OUT | named next release |
| S2.1-S2.14, S2.18-S2.22 | IN | « safe outside access » item by item, plus the public path (21:01) |
| S2.15 mail second channel | OUT, split | « a second alert channel » named next release; its link part is in S2.3 (Q6); its mail-budget part (critic K4a) is in S2.12 and the « mail cannot leave » alert (K4b) in S2.19, both outside-access risks (§ 13, finding 11) |
| S2.16 | IN | Q15 a and Q23 a marked; the rest are FC rows (known bugs) |
| S2.17 | PARKED, asked (§ 12) | W6 signs issued fiscal documents, a one-way door; 20:55 moves « threat-model items outside access does not need » to the next release while Q31 a says how its key is made if built; parked rather than picked, its 4 lane-days kept aside (§ 10 « with W6 »); TM#3f, W4 rest, W5, W7 are next release either way |
| S5.1-S5.4, S5.6, S5.13 | IN | « stale, silent, missing actions, refusal reasons, unsaved work, half-built rows » |
| S5.5 | IN | Q14 a marked |
| S5.7, S5.11 | IN `[ASSUMED verdict]` | known bugs on the screens used; a member off those screens moves to the next release at S5.13 |
| S5.8, S5.9, S5.10 | IN | small class gates; S5.9 is what the 125 % text size needs |
| S5.12 paper invoices | OUT | named next release (accountant) |
| S6.1, S6.2, S6.6, S6.7, S6.9 | IN | default semantics, dated law changes, limits and assumptions as settings, currencies as data |
| S6.4 | IN | Q20 a marked |
| S6.10 | IN as TWO profiles, data only | 21:01, 21:07; in-app editing and more profiles next release |
| S6.12, S6.15 | IN | fiscal honesty; R32 equivalence protects the shop's money |
| S6.3, S6.5, S6.8, S6.11, S6.13, S6.14 | OUT `[ASSUMED verdict]` | not in the « core configuration » list; S6.13's hunt is covered for limits and assumptions by S6.7 and S6.9; S6.8's known bug FC#113 moves into S5.11, and FC#40 (« FODEC dans le coût », blocked by design) is listed as moved under DoD0 (§ 2) |
| S7.0 | DONE | rulings recorded 2026-10-31 23:04, 23:12, 2026-11-01 10:01 |
| S7.1-S7.7, S7.9, S7.11 | IN | « tokens, empty states, phone cards, wide screens, text size, calme/vif, dark mode, home, small flaws » |
| S7.8 brand kit, S7.10 tours | OUT | named next release |
| Lively L1-L6 | IN, 9 days | 23:12, 10:01 (L3 « all of it »); the mockup update (0.75 d) is already spent, 8.25 d remain |
| S8.1-S8.4 | IN | configuration hierarchy, Tailscale, runbook; S8.3 because the public path is built |
| S8.5 staff guide | OUT | named next release |
| 20:40 deferrals (per-document currency, SPEC#274 Stage 3, price lists by kind, SPEC#332, screens-maturity beyond rulings, SPEC#171, full RGAA, outside-fact rows) | OUT | 20:40 « they stay out » |

New steps the draft lacked: S3.10 Google Drive via rclone (21:14), S2.2b and S2.4b (the shop-gated halves split out),
lively L1-L6, a phase-end lens per phase (21:07), S9.0 QA page, S9.11 alarm, S9.12 conditional interim patch; revision 2
adds S2.23 (the monitor machine, set up with the developer) and S7.12 (the 23:12 identity directions compared with the
owner and staff).

## 1. Lanes (21:07: 2 builders + 1 hunter, no cloud sessions)

| Lane | Who | Takes | Assumption |
|---|---|---|---|
| **B1** | builder 1 = the main session | every hot-file row (`scripts/onprem/twes`, `twes.test.sh`, `twes-backup`, compose overlays, `infra/onprem/Caddyfile`, `onprem-check.sh`, release scripts: the files whose proofs run only on the main tree's stacks); revision 2 retags S2.7, S2.9 and S2.21 to B1 and moves S2.10's compose plumbing into S2.3; integrates every batch, runs every `make gate-snapshot` / `commit-gated`, pushes, watches CI | effective 0.7 of a lane: integration and gating take the rest [Speculative] |
| **B2** | builder 2, in `.claude/worktrees/<name>` on a local branch | API and web rows (tagged `B` in the tables: either builder); never a hot file | 0.9 of a lane [Speculative] |
| **H** | the hunter | phase-end lenses, harnesses, gates and tests with no product code, fuzz, load, spikes, docs-following, panels, scans | 0.8 of a lane on rows, the rest hunting [Speculative] |

Each `B` row gets its builder (B1 or B2) when it is handed out, by which is idle and whose worktree shares no path with it;
the tables name `B1` only where the hot-file rule forces it.

Revision 2 rules (critic findings 5 to 8; § 13):
- **Hot list.** `api/migrations/*` and `api/config/services.yaml` leave the hot list: a migration is a new file with its
  own timestamped name, never edited by two branches, and its ordering and additivity are checked by
  `additive-migrations.sh` and B1's integration gate; `services.yaml` takes appended parameters, so it gets a path lock
  instead (below). Every row that writes a migration lists `api/migrations/*` (S1.10 and S6.9 now do).
- **Path-set locks.** A row is handed out only when no running row shares a lock with it (the `lock` column of
  `final/steps.tsv`, modelled in `build.py`): S5.3 runs alone against S5.1, S5.2, S5.4, S5.11, S1.15 and S2.16, as a
  codemod at a quiet moment; `styles.scss` (S5.9, S7.1, S7.7, L1, L5); `DataErasureTest.php` (S4.3, S4.6); the stress
  overlay (S1.1, S1.8, S1.11); `services.yaml` (S2.3, S2.10, S6.7). `docs/START.md`, `docs/RUNBOOK.md` and the main
  `fr/en/ar.json` are exempt: each row writes its own section or keys, B1 resolves the textual conflict at rebase, and the
  texts budget is measured by B1 on the merged tree before every gate (S0.14's reserve gate), not per branch.
- **SPEC § 7 and the plan's Decisions Log** are written by the main session only, in clock order; a builder or the hunter
  hands its entry's text to B1 (memory « Decisions Log must stay chronological », `decision-stamps.sh`).
- **One machine-wide heavy lock** beside `main-first` (`/tmp/twes-in-heavy.lock`, taken with `flock` by the run, not the
  row): a gate, any onprem-check or update-rehearsal leg, load, chaos, stress, fuzz, perf trace, ZAP scan or integrated
  e2e takes it; nothing heavy runs beside it (2026-10-26 16:39 ruling). A figure measured without the lock held is not
  evidence. Release legs run from `git worktree add <tmp> <sha>`, since the images build from the working tree
  (lesson 2026-09-19). `build.py` models it approximately: each heavy row's last `heavy` days cannot overlap another's.
- **Integrated e2e of B rows.** A worktree runs only `make check`, unit suites and host gates (lessons 2026-10-13,
  2026-10-20); the e2e that accepts a B row runs after integration, by the hunter (the slack lane), from `git worktree add <tmp>
  <integrated sha>` with its own compose project (never the live `make up` stack, which serves whatever B1 is editing),
  under the heavy lock. It adds what the per-batch gate does not: the `--repeat-each=10` flake proof of new specs and
  the phase-end whole-suite runs. Each such row carries + 0.2 lane-day of waiting in the tables.

Builder brief, hot-file rule, proofs-on-isolated-stacks, `main-first`, the gpg check before a gate, `--repeat-each=10`
for a new e2e, budgets before handing back: unchanged from `plan-draft.md` § 1 « Builder brief » (it still applies to
every row). Conventions for every row (test first and seen red for the stated reason, sabotage of the invariant via
`make mutants`, a fix is a class with its search pasted, additive migrations, rollback register) also unchanged.

## 2. Release definition of done, trimmed

DoD0-DoD19 of `plan-draft.md` § 0 apply, with three changes: **DoD5** drops the 24 h soak (load, chaos and stress
remain); **DoD0** counts the 20:55 « next release » items and the 20:40 deferrals as accepted (no Q35 left to ask);
**DoD18** is the S9.0 page; DoD0's « moved » list names FC#40 (« FODEC dans le coût », blocked by design, out with S6.8)
and FC#113 (moved into S5.11). DoD6 (update rehearsal on the shop's real files AND its rollback leg, plus `twes rehearse`
on the shop PC) and DoD16 (signed tag, rollback ready) are the 19:29 « RC rehearsed on real data, tested rollback ».

## 3. P0 in detail: land the built work first (verified 2026-11-01 10:05) — HISTORY

S0.3 is **done at c564b7742** (six fixes, the RecordVersions exemption and the plan diff, gate green on tree 16737b58)
and S0.2 at 2f140d410; S0.4 (FC#276) and S0.12 are doing (live Status, § 9). What follows records how S0.3 was
prepared; it is no longer an instruction: a builder never redoes the cherry-pick.

**State measured with git** [Verified: `git rev-list --left-right --count`, `git log --format=%G?`, `git patch-id --stable`]:

| Branch | vs master 627907205 | Commits ahead, all `%G? = G` |
|---|---|---|
| `nb1` | 1 behind, 5 ahead, merge-base 88a0e64d7 | c3c425fd7, 5b1e28f59, 06fe2fb69, fdf861945, 2eb444571 |
| `nb1-277` | 1 behind, 1 ahead, merge-base 88a0e64d7 | 8c0316be0 |
| `r32-next` | 1 behind, 4 ahead, merge-base 88a0e64d7 | 8c0316be0, b65624468, 85778bf24, 579689edb |

`git merge --ff-only r32-next` (the draft's S0.3) no longer works: master moved one commit (627907205, docs). Hence the
cherry-pick. Patch-ids show r32-next's three fixes are the same patches as nb1's three (ef5f79d32c27, 584a97d8431a,
532229c62ea2), so there are **six distinct fixes**:

| Order | Commit (full) | FC row | Fix |
|---|---|---|---|
| 1 | c3c425fd79bb65b967dd16b3e86aae384d8a4b9c (nb1; ≡ b65624468) | FC#266 | a customer that could not be read is said and read again |
| 2 | 5b1e28f590775f236269f345dd98aafe55b17db5 (nb1; ≡ 85778bf24) | FC#268 | the phone country picker stays where the number was typed |
| 3 | 06fe2fb69672d8dfcd84988dc20caebce70c9f2f (nb1; ≡ 579689edb) | FC#269 | the new company's country stays picked |
| 4 | fdf86194561d04e887f3266e43267c87bf9bed77 (nb1) | FC#264 | an invitation with a gone role refused on its role |
| 5 | 2eb4445710a3a066eafc795114edffd1cea2eff0 (nb1) | FC#265 | a spent second-factor budget says when to come back |
| 6 | 8c0316be012ba77ce518d7642670fffbf12fbb5d (nb1-277) | FC#277 | an operator withdraws an owner invitation |

Procedure for S0.3: `git switch -c land-p0 master`; `git cherry-pick -S -x` the six in order, **never a second copy of
a duplicate**; no commit touches `api/migrations/` [Verified: name-only, 0 each]; add the uncommitted
`RecordVersionsTest.php` line (the `/platform/companies/{companyId}/owner-invitations/{invitationId}` exemption that
FC#277's route needs; 8c0316be0 does not carry it [Verified: `git show --stat`]) and the first-client plan diff as the
seventh commit; FC#264, FC#265 and FC#277 touch `fr/en/ar.json` [Verified], so measure `ar.json` gzip-6 (39 B were left
at R32) BEFORE gating; then `make check` on the touched files plus every reader of the touched resources, `make gate` on
the branch tree, `git log --format=%G? master..land-p0` all `G` (cherry-pick honours `commit.gpgsign`; check it,
CLAUDE.md lesson on `commit-tree`), `git merge --ff-only land-p0` on master, push once, CI on the full SHA. If the ar.json
budget fails, S0.7 (texts parts) goes first and the batch is re-gated.

**FC#276** (S0.4): `refs/recovery/nb2-20261030` = 2360c5ddaae8588cc244c487e674d18ef4280ccb is a `git stash create`
object (parents 06fe2fb69 and index commit 0ba290df2, `%G? = N`, 40 files) [Verified: `git log -3`], so it is APPLIED,
not picked: `git diff 06fe2fb69 2360c5dda | git apply --3way` on master after S0.3, then the web half, e2e
`phone-policy-live.spec.ts`, mutants, landed by `make commit-gated`.

Branch `nb2` (4 commits ahead, 55 behind: 0a9b46c3e, 64a60c2e2, 7beadbdfd, 0f99be088, the password-lock work) needs
nothing: `git cherry master nb2` prints `-` for all four, i.e. their patches are already on master under other SHAs
[Verified]. nb2 is removable once the stash (FC#276) is applied; S0.6 removes it.

## 4. Phases, in order

Every table: id, what, the class it closes, files/areas, the acceptance with its failing test first, size (S 0.5,
M 1.5, L 4 lane-days; lively rows carry lively.md § 9's own days, lettered ≤ 0.5 S, ≤ 1.5 M, else L), dependencies,
lane (`B1` hot files, `B` either builder, `H` hunter). A days cell « x + 0.2 e2e » adds the integrated-e2e wait (§ 1);
**[DEVELOPER]** marks a row that waits for the developer (S2.23, S7.12), **[PARKED: asked]** a row out of the calendar
until he answers (S2.17), **[OPTION ASKED]** a row whose content waits for his pick (S9.12). **[SHOP CHECK]** marks the three steps that wait for the
developer's shop check (Tailscale netcheck, router and PC facts, 21:07); everything else proceeds without it.
Order inside the calendar: P0, then P1 and P2 together, P6's S6.1/S6.15/S6.2 pulled into the first two weeks on a
builder (2027-01-01 finance laws), P3 and P4 on B1 while builders take P5, P6, P7, P8 alongside P7, P9 last.

### P0 — Land the built work, bookkeeping, release safety

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S0.1 | Snapshot every unshipped tree into refs/recovery/stable-start-<stamp> (main tree via git stash create); confirm refs/recovery/nb2-20261030 (2360c5dda), nb1, nb1-277, r32-next, nb2 | uncommitted work at risk | refs only | git for-each-ref refs/recovery lists the new ref; git cherry master <b> counts pasted for nb1, nb1-277, r32-next, nb2 | S | 0.5 | - | B1 |
| S0.2 | Copy into SPEC 7, stamped from the clock: 2026-10-25 18:59, 2026-10-29 13:49, 2026-10-30 04:17-05:51, every stable-release entry 2026-10-31 19:29 to 2026-11-01 10:01 (scope split 20:55 included); a 7 entry superseding 2026-10-27 01:03 and rescoping FC#177/178 to Tailscale + public-off | a ruling only in a plan file | docs/SPEC.md, docs/plans/first-client.plan.md | make gate-stamps red on a future-stamp fixture (existing), then OK; git grep finds each stamp once in SPEC | S | 0.5 | S0.1 | B1 |
| S0.3 | Land the six built fixes by CHERRY-PICK (-S -x) onto a local branch land-p0 cut from master 627907205, in this order, never both copies of a duplicate: c3c425fd7 FC#266, 5b1e28f59 FC#268, 06fe2fb69 FC#269, fdf861945 FC#264, 2eb444571 FC#265 (from nb1), 8c0316be0 FC#277 (from nb1-277); r32-next's b65624468, 85778bf24, 579689edb are patch-id equal to the nb1 three and are NOT picked; add the uncommitted RecordVersionsTest line (owner-invitations route, needed by FC#277) and the first-client plan diff in the same batch; measure merged ar.json gzip-6 BEFORE gating; gate the branch tree, then master fast-forwards | a plan row whose evidence commit is not on shipped master | api/**, web/**, web/public/i18n/{fr,en,ar}.json, api/tests/Architecture/RecordVersionsTest.php, docs/plans/first-client.plan.md | each fix's own tests seen RED on master 627907205 first, then green on land-p0; RecordVersionsTest red without the added line; ar.json gzip-6 < 61,440 B; make gate green; git log --format=%G? master..land-p0 all G; CI full SHA green; git cherry master nb1 and nb1-277 print only - lines | M | 1.5 | S0.1 | B1 |
| S0.4 | Finish FC#276 (platform setting heard by every open tab, platform_setting live kind) from refs/recovery/nb2-20261030: it is a git-stash object (parents 06fe2fb69 + index 0ba290df2, unsigned, 40 files), NOT a commit to pick: git diff 06fe2fb69 2360c5dda applied onto master after S0.3, web half finished, e2e phone-policy-live.spec.ts, mutants; landed by commit-gated | a stale screen (a platform setting no open tab hears) | api/src/Settings/**, api/src/Shared/Infrastructure/Realtime/**, web/src/app/shared/session/**, web/src/app/platform/**, web/src/app/company/**, web/e2e/phone-policy-live.spec.ts, scripts/gates/live-reload.sh | the staged e2e red on master (a second tab keeps the old policy); removing the platform_setting stage in ChangeSettings reds e2e and API test; e2e --repeat-each=10 green; CI green | M | 1.5 + 0.2 e2e | S0.3 | B |
| S0.5 | Status blocks made true: FC 264-266, 268, 269, 276, 277 evidence to landed SHAs; SPEC#286, FC#244/248, SPEC rows 53, 67, 81, 114, 162, 169, 177, 258; FC#254, 159; stale notes (SPEC KI 6114, 6129, 6133; FC#226; TODO.md; threat-model W4/W5 parts) | a status block that lies | docs/SPEC.md, docs/plans/*.plan.md, TODO.md | project-state.sh output on every plan pasted BEFORE any edit (the rows to fix), then zero parse warnings and no done row off master | M | 1.5 | S0.3, S0.4 | H |
| S0.6 | Remove landed worktrees and branches (integ, bkp, batch4, r29fix, cloud-extra-ca, r32, nb1, nb1-277, r32-next), and nb2 once S0.4 applied its stash (its four commits are already on master by patch-id), keeping refs/recovery | worktree debris | .claude/worktrees/* | git cherry master <b> prints only - lines before each removal; git worktree list shows main + gate | S | 0.5 | S0.3, S0.4 | B1 |
| S0.7 | Texts parts before any new text: setting-labels.sh taught to read parts (proposal 7.2 step 0), every reader from git grep -l public/i18n api scripts run green, then the settings leaves move to web/public/i18n/settings/<lang>.json, parts home, list, refusals declared; 98 % warning line in the budget gate | texts budget blocks every new text | web/public/i18n/**, web/src/app/settings/**, web/src/app/app.routes.ts, scripts/gates/screen-texts-budget.sh, scripts/gates/setting-labels.sh, api/tests/** readers | i18n-parity.spec gains settings in parts (red until moved); one settings key put back in main ar.json reds the parity spec; main ar.json gzip-6 drop measured and pasted | M | 1.5 | S0.3 | B |
| S0.8 | Release-evidence gates: tag-release.sh refuses without rehearsal and onprem markers keyed on tree + three image digests, refuses an unsigned commit since the last tag, refuses a date inside 2026-12-20..2027-01-10 unless --hotfix on the maintenance lane (Q32); additive-migrations.sh fails on an edited released migration, multi-line DROP, new CHECK/UNIQUE on an existing table, CONCURRENTLY; CI licences job checks %G? | release evidence not bound to the tag | scripts/release/tag-release.sh, scripts/gates/additive-migrations.sh, scripts/gates/tests/*, .github/workflows/ci.yml, scripts/onprem/update-rehearsal.sh, scripts/onprem/onprem-check.sh | gate tests red on: edited released migration, multi-line DROP, unsigned fixture commit, missing marker, marker of another tree, a 2026-12-24 date; deleting the marker check reds its test | M | 1.5 | S0.3 | B1 |
| S0.9 | Flake classes as gates: limiter consumers declared per route family, e2e read not preceded by a settled poll, today or date( in api/tests outside ApiTestCase helpers (NumberingSeriesTest:189 fixed), docs run lines end < /dev/null | recurring flake class | api/tests/Architecture/LimiterPathsTest.php, scripts/gates/e2e-settled-reads.sh, scripts/gates/test-clock.sh, scripts/gates/docs-run-lines.sh | each gate's test red on a fixture member; adding an undeclared limiter consumer reds; floors set | M | 1.5 | S0.3 | H |
| S0.10 | Prepare the ASSUMED marking page early: every ASSUMED (review) pick this release's code rests on (fiscal, money, stock, deletion/undo, tenancy, lively L2/L5/T2/T11), so answers arrive while the code is built | an unratified pick shipped as if ruled | var/claude/assumed-stable/*, artifact | page published, its link in the plan; marked answers read back into SPEC 7 as AGREED | S | 0.5 | S0.2 | H |
| S0.11 | Values upgrade: R32's twes update calls the new deploy.sh with the shop's OLD values file, so every new value has a compose default or is filled from infra/onprem/values.defaults (labelled backup first) before compose config; generate only when marked generate, never the W6 master key (Q31) | a new installation value an update cannot carry | scripts/deploy/deploy.sh, infra/onprem/values.defaults, scripts/deploy/new-instance.sh, scripts/gates/onprem-overlay.sh, scripts/gates/tests/values-upgrade.test.sh | an R32-written values file plus a fixture :? value refused by today's deploy.sh (red); removing the fill step reds the test | M | 1.5 | S0.3 | B1 |
| S0.12 | snapshot-gate refuses a non-main tree while /tmp/twes-in-gate.main-first exists; landed ALONE; the manual path (commit-tree -S, update-ref) written in START | two writers gating at once | scripts/gate/snapshot-gate.sh, scripts/gates/tests/snapshot-gate*.sh, docs/START.md | builder tree with main-first present passes today (red); deleting the check reds its case; one commit landed through the changed script before any other row | S | 0.5 | S0.3 | B1 |
| S0.13 | WorkerModeTest by a mechanical rule: every service with a non-readonly property assigned outside its constructor implements ResetInterface or is listed with its reason | state kept across requests in worker mode | api/tests/Functional/WorkerModeTest.php, api/tests/Architecture/StatefulServicesTest.php | a fixture service keeping request state passes today (red); removing ResetInterface from StagedEffects reds | M | 1.5 | S0.3 | H |
| S0.14 | Budget reserve: first page and each language's texts measured after S0.7 (--stats-json), reserve set (first page 950 kB, texts 58 KB gzip-6 unless measured otherwise) and enforced for new rows; lively first-page headroom (lively 8: ~4.7 KB raw) written here | a budget spent by the last row in | web/angular.json, scripts/gates/screen-texts-budget.sh, scripts/gates/tests/screen-texts-budget*.sh, var/claude/budgets/* | fixture past the reserve red; measured numbers pasted | S | 0.5 | S0.7 | B |
| S0.15 | Baseline release proofs: make update-rehearsal FROM=v2026.10.30.1 TO=<master> and onprem-check split into legs (base, update+rollback, public under tls internal, host/ports change, reset scopes, export/import, address forge, Tailscale with a stand-in tailscale binary per Q33), each detached with its own marker read by a dry tag-release.sh | a release proof never run before the release | scripts/onprem/onprem-check.sh, scripts/onprem/update-rehearsal.sh, scripts/release/tag-release.sh, Makefile | dry tag-release with one leg marker missing refused (red until legs exist); every leg OK on master, markers listed | M | 1.5 | S0.8, S0.11 | B1 |
| S0.16 | Maintenance lane: tag-release.sh and twes accept a patch tag on release/2026.10.30 whose base is a release tag, same markers; the path of the 2026-12-15 interim patch and of any hotfix | no path for a patch while master carries unfrozen work | scripts/release/tag-release.sh, scripts/onprem/twes, scripts/tests/twes.test.sh, scripts/release/tests/* | a patch tag on the branch refused today (red); accepting any branch reds the base-is-a-release-tag case | S | 0.5 | S0.8 | B1 |
| S0.17 | Start steps never abort the start: announce-arrivals, platform:converge, legal:seed-drafts, invoices:seal-chain each catch and report through /api/health/deep; the start's converge only ADDS | a start step that takes the shop down | infra/api/docker-entrypoint.sh, api/src/Tenancy/Infrastructure/Console/ConvergePlatformCommand.php, api/src/Shared/Infrastructure/Http/HealthController.php, api/tests/Functional/StartStepsTest.php | a failing seal-chain exits the container today (red); onprem-check leg with unchained rows starts healthy; deep health names the failed step | M | 1.5 | S0.3 | B1 |
| S0.E | Phase-end lens (21:07): hunter reads the phase's diff for its classes; S0.15 legs green on the phase's last commit | a phase closed unreviewed | var/claude/phase-lens/P0.md | lens report written, each finding a commit or a row | S | 0.5 | S0.1-S0.17 | H |

### P1 — The uncorruptable core

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S1.1 | Concurrency harness: K connections released by a pg_advisory_lock barrier, 40P01 and lock timeouts counted as failures, own database, refuses compose project twes-in; make stress | lock taken, never contested | api/tests/Concurrency/Support/*, Makefile, api/phpunit.dist.xml | harness self-test: two writers without a lock lose an update (red), with the lock none; dropping the barrier hides the race | M | 1.5 | S0.E | H |
| S1.2 | Stock check under the stock lock in the issue transaction (InvoiceWorkflow, DeliveryNoteWorkflow) and the pre-check-before-lock class swept (credit limit, subscription standing, import duplicate, FC#260) | check-then-act outside the lock | api/src/Module/Invoices/**, api/src/Module/DeliveryNotes/**, api/src/Module/Inventory/Application/**, api/tests/Concurrency/Stock* | two connections sell the last unit under refuser: both pass today (red); moving the lock after the read reds; stock never < 0 | M | 1.5 | S1.1 | B |
| S1.3 | Every numbered series under N parallel issues (invoice, credit note, deposit, delivery note, quote, purchase order, references, customer/vendor numbers): 1..N, no gap, no 500, chain intact; unique violation or 40P01 answers 409 /problems/busy (FC#80) | gapless numbering under parallel load | api/tests/Concurrency/Numbering*, api/src/Shared/Infrastructure/ApiPlatform/**, api/src/Module/Customers/** | 8 parallel issues assert 1..8 + verify-chain; removing PESSIMISTIC_WRITE yields duplicate or 500 (red) | M | 1.5 | S1.1 | B |
| S1.4 | Double submits: same draft issued from two keys, same payment twice, simultaneous claim of one Idempotency-Key | duplicate write | api/tests/Concurrency/Submission*, api/src/Module/Invoices/** | the three races red or unproved today; ON CONFLICT DO NOTHING turned into a plain INSERT reds | S | 0.5 | S1.1 | B |
| S1.5 | Contest the money and stock lock sites left (payment declaration, customer credit, lots, product, reference sequence, import run, record removal, recurring) one test each, global lock order on the issue path; the other sites of stress 3 wait for the next release [ASSUMED verdict] | lock taken, never contested | api/tests/Concurrency/** | per site, removing its FOR UPDATE or advisory call reds its test; site-to-test table in the file header | M | 1.5 | S1.1 | H |
| S1.6 | Data checks for every invariant no constraint states (stock vs lots/serials, document arithmetic and gaps, credit notes vs invoice, payments vs due, credit balance, file rows vs stored objects, stuck submission_claim, KI D5/D6, audit gaps) + coverage test per money/stock module | invariants no constraint states | api/src/Module/*/Infrastructure/DataHealth/*, api/src/Files/Infrastructure/DataHealth/*, api/tests/Functional/DataCheckTest.php, api/tests/Architecture/DataCheckCoverageTest.php | each check against a corrupted fixture row red until it exists; app:data:check clean on the demo dataset | L | 4 | S1.1 | B |
| S1.7 | DB-level guard on issued fiscal rows (20:55 « DB triggers on issued invoices »): trigger refuses DELETE and value-to-other-value UPDATE of immutable columns, allows NULL-to-value sealing; every delete path listed and flagged or refused (RemoveClosedCompanies, RemoveSandboxes, ScaleGenerator, reset, erasure); CHECKs NOT VALID until twes rehearse proves the shop's rows; contract comment + rollback register | issued fiscal rows editable by SQL | api/migrations/Version2026110*.php, api/src/Tenancy/Application/Closing/RemoveClosedCompanies.php, api/src/Demo/**, api/src/DataFixtures/Scale/ScaleGenerator.php, api/tests/Integration/FiscalGuard*Test.php | an app-role UPDATE of an issued total succeeds today (red); coverage test reds on an unlisted issued table; seal under the trigger passes; R32 issue + seal + sandbox removal on the new schema green | L | 4 | S0.17, S4.6 | B1 |
| S1.8 | Kill mid-write: chaos script kills api/worker/postgres during issue + payment + stock loop, then data check + verify-chain clean, no replay double-write; orphan files swept; stop_grace_period; disk full answers 507/503 never corruption; each dependency down (Gotenberg, Centrifugo, SMTP, bucket) said in words; isolated project twes-stress | crash consistency | scripts/stress/chaos.sh, compose.stress.yaml, compose*.yaml, api/src/Files/** | chaos on master records the breakage (expected orphan files); removing the orphan sweep reds the file check; 50 cycles clean | L | 4 | S1.6 | B1 |
| S1.9 | Clock (Q7 marked a): month grain kept, a date before the previous document's day refused with its reason and an audited operator override; forward-jump recovery; FC#94 F3 company today; FC#99 F9; FC#201 WSL clock drift alert past 60 s | clock | api/src/Tenancy/Domain/Model/NumberingSeries.php, api/src/**/ClockInterface users, scripts/onprem/twes, infra/postgres/backup/twes-backup, scripts/tests/twes.test.sh | MockClock moved back within a month: refused with reason today absent (red); twes.test.sh clock cases; reverting the comparison reds | M | 1.5 | S1.1 | B1 |
| S1.10 | Imports, exports and PDFs off the request: worker run with a live progress record, a cut request leaves nothing half-written, import.max_rows within memory on 2 cores (SPEC#264, FC#279) | input size and duration | api/src/ImportExport/**, api/src/Module/*/Infrastructure/Import/*, web/src/app/shared/import/**, web/e2e/import*.spec.ts, api/migrations/* (import progress, additive) | the shop's 3-products.csv through the edge under load answers 504 today (red); running inline again reds | L | 4 | S1.6 | B |
| S1.11 | Load to the SLO (Q8 a: 5 writers, p95 < 500 ms, zero 5xx, 2 cores / 4 GB) with the own script in web-tools (Q9 a), scale DB and many-small-companies shapes, sign-in flood; NO 24 h soak (next release) | scale and leaks | scripts/stress/load.mjs, compose.stress.yaml, Makefile | the script detects a leaking fixture route (red); report p95 per route; uptime < 4 recorded beside each result; the sign-in flood records argon2id CPU per attempt and the p95 of other routes beside it (completeness A5) | M | 1.5 | S1.1 | H |
| S1.12 | Fuzz the import files (encodings, malformed XLSX/ODS, huge cells, formulas, DTD): no 500, no partial write; public-route fuzzing waits for the next release | untrusted file input | api/tests/Fuzz/** | removing the DTD refusal in OpenSpoutReader reds the XML corpus; N seeds clean, corpus kept | M | 1.5 | S1.1 | H |
| S1.13 | Restore fidelity: drill compares per company invoice count, totals, chain heads, stock sums, file sha256; dump and files from one point; monthly restore-into-throwaway + data check + pg_amcheck in the shop's verify; restore_drill relation root-caused | restore fidelity | scripts/backup/restore-drill.sh, infra/postgres/backup/twes-backup, infra/postgres/backup/crontab*, scripts/tests/backup-steps.test.sh | a file deleted between dump and copy passes today (red); comparing company count only reds the sabotage | M | 1.5 | S1.6 | B1 |
| S1.14 | Fiscal XML schema validation in CI: Factur-X/CII and TEJ XSDs fetched by pinned URL + sha256 at test time, the two skipped tests run | fiscal XML never schema-validated | api/tests/**/CiiInvoiceSchemaTest.php, api/tests/**/TejDeclarationSchemaTest.php, scripts/fiscal/fetch-xsd.sh, .github/workflows/ci.yml | CI asserts both ran (red: skipped today); a corrupted element reds | M | 1.5 | S0.E | H |
| S1.15 | Integrity defects with a row: FC#121, 122, 101, 32, 223; SPEC KI 6107, 6108, D8; plan KI restore-after-vendor-deleted and merge moving draft lines; ProductMergeTest flake; mail dedup on retry | data-integrity defect with a row | api/src/Module/**, api/tests/** | one failing test per member, its mutant per member | L | 4 | S1.6 | B |
| S1.E | Phase-end lens + S0.15 legs on the phase's last commit | a phase closed unreviewed | var/claude/phase-lens/P1.md | lens report; legs green | S | 0.5 | S1.1-S1.15 | H |

### P2 — Safe outside access; public path built, hardened, tested, off

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S2.1 | twes doctor --network: WAN vs public IP (CGNAT), IPv6, UPnP, gateway, DHCP lease, tailscale netcheck, sleep policy, UPS, engine; the developer runs it at the shop | network facts outside the repo | scripts/onprem/twes, scripts/onprem/install.ps1, scripts/tests/twes.test.sh | twes.test.sh stand-in per probe; a silenced probe reds its case; the shop's output pasted into Needs input | S | 0.5 | S0.E | B1 |
| S2.2 | Tailscale spike on a throwaway tailnet here: host client vs container vs tailscale serve, certificate path to Caddy, client address seen, licence files read; the RULING is recorded only once the shop's netcheck is in **[SHOP CHECK]** | Tailscale feasibility | var/claude/spikes/tailscale.md, docs/SPEC.md | table option x {address seen, certificate valid, renewal, licence} with outputs pasted; ruling recorded after the shop check | M | 1.5 | S2.1 | H |
| S2.2b | Q10 applied (marked a): Tailscale client on the Windows host installed by install.ps1, tailscale cert exported by tick and renewed, handed to Caddy, client address kept **[SHOP CHECK]** | Tailscale node and certificate | scripts/onprem/install.ps1, scripts/onprem/twes, infra/powershell/**, scripts/tests/twes.test.sh | gate-powershell case: the client and cert export step present (red today); stand-in tailscale cert renewal case in twes.test.sh | M | 1.5 | S2.2 | B1 |
| S2.3 | Host and origin values: TAILNET_HOST, PUBLIC_HOST (empty = off), PUBLIC_HTTPS_PORT 443, PUBLIC_HTTP_PORT off asked at install; every derived member (Caddy sites, DEFAULT_URI per Q6, PAIRING_ORIGIN, WebAuthn origins, Centrifugo origins, SecurityTxt, ScanPairing, PhoneAddress, trusted_hosts, install.ps1, twes status); mails carry the Q6 address and say how to join; also plumbs every new installation value into the api's environment, the passkey switch (S2.10) and the access signal TWES_ACCESS = lan, tailnet or public (S2.8, Q5 a), so no B row edits compose.onprem.yaml | a value derived from where the app is reached | compose.onprem.yaml, infra/onprem/Caddyfile, api/config/packages/framework.yaml, api/config/services.yaml, api/src/Legal/Application/SecurityTxt.php, api/src/Module/Scanning/**, scripts/onprem/twes, scripts/onprem/install.ps1, scripts/deploy/*.sh, scripts/gates/onprem-overlay.sh | onprem-overlay gate: TAILNET_HOST set must reach all six origin values (red today); a LAN_HOST change keeps an old-host client answered; every one of the 46 files accounted for; every mail to a customer (document sent, reminder) carries no app link, LAN or tailnet (critic C6; red if one does) | L | 4 | S0.11, S2.1 | B1 |
| S2.4 | Edge: LAN site unchanged, public site built and OFF (ACME TLS-ALPN on 443, HSTS for that host only, ban list, WebSocket cap), default_sni never serves the LAN leaf, timeouts, body cap, nginx limit_req and server_tokens off, Permissions-Policy/COOP/CORP, anonymous /api/health trimmed, /version.json behind the session | missing transport headers and edge limits | infra/onprem/Caddyfile, infra/web/nginx.conf, api/src/Shared/Infrastructure/Http/HealthController.php, api/tests/Functional/HealthTest.php, scripts/onprem/onprem-check.sh | onprem-check: public under tls internal answers HSTS, LAN does not; dropping HSTS reds; restoring health fields reds HealthTest; slowloris probe | L | 4 | S2.3 | B1 |
| S2.4b | Tailnet site: the ts.net name served with its real certificate from S2.2b, LAN and public sites untouched **[SHOP CHECK]** | Tailscale reachable | infra/onprem/Caddyfile, scripts/onprem/onprem-check.sh | onprem-check Tailscale leg with the stand-in binary (Q33): tailnet site answers with the handed certificate (red today); the realtime socket survives 15 idle minutes through the tailnet stand-in (Centrifugo ping below the idle timeout, critic K3g) | M | 1.5 | S2.2b, S2.4 | B1 |
| S2.5 | /platform, /api/platform/*, operator sign-in and /api/health/deep answer only from LAN ranges and 100.64.0.0/10, refused on the public site | privileged surface with no network restriction | infra/onprem/Caddyfile, infra/web/nginx.conf, api/config/packages/security.yaml, api/tests/Functional/PlatformReachTest.php | public client address to /api/platform/companies: 200 today (red); removing the matcher reds the public leg | M | 1.5 | S2.7 | B1 |
| S2.6 | Windows firewall rule to LocalSubnet (+ tailnet range), public rule only by twes ports when on, Linux nftables | LAN-only defaults | scripts/onprem/install.ps1, scripts/onprem/twes, scripts/onprem/wsl-engine.sh, infra/powershell/** | gate-powershell asserts -RemoteAddress (red today, install.ps1:373-374) | M | 1.5 | S2.3 | B1 |
| S2.7 | Client address proved: forged X-Forwarded-For leg, trusted_proxies narrowed (FC#81), a null getClientIp no longer shares one key; the 12 consumers listed with their key | client identity behind the network path | scripts/onprem/onprem-check.sh, api/config/packages/framework.yaml, the 12 getClientIp consumers, api/tests/Functional/AuthTest.php | onprem-check address leg (red: absent); trusting private_ranges again reds the forged leg | M | 1.5 | S2.4 | B1 |
| S2.8 | Lockout cannot be used against the owner: counter per (account, address) with a far higher account ceiling; passkey and recovery paths proved through a lock; MFA defaults per Q5 a read from TWES_ACCESS (S2.3): lan offers it, tailnet requires it for owners and admins, public requires it for everyone | a protection an outsider can trigger | api/src/Identity/**, api/src/Tenancy/Domain/Model/Company.php, api/tests/Functional/AuthTest.php | five wrong passwords from A lock the owner signing in from B today (red); per-account key again reds; a functional test per TWES_ACCESS state: an admin without a second factor signs in under tailnet today (red), refused after; under public every role refused | M | 1.5 | S2.7, S2.3 | B |
| S2.9 | Demo refused at the API on a shop install (TWES_INSTALL known to the API); twes status says it | LAN-only default | api/src/Demo/**, compose.onprem.yaml, scripts/onprem/twes, api/tests/Functional/Demo*Test.php | with TWES_INSTALL=onprem /api/auth/demo 403 (red today) | S | 0.5 | S0.E | B1 |
| S2.10 | Passkey RP id (Q1 a) as a platform setting OFF by default, refused while anyone's only factor is a passkey, re-enrolment said by mail and banner; switched at the shop only after the tailnet site works | one-way passkey binding | api/config/services.yaml, api/src/Identity/Infrastructure/Passkey/**, web/src/app/account/**, api/tests/Functional/Passkey*Test.php | an R32 passkey signs in after the update with the switch off (onprem leg); defaulting on reds it; dropping the only-factor refusal reds | M | 1.5 | S2.3 | B |
| S2.11 | twes host set (resolves to the WAN, says what breaks, labelled backup, typed confirmation, edge restart, LAN kept), twes ports set, twes public on/off, twes tailscale status | host and ports as installation settings | scripts/onprem/twes, scripts/tests/twes.test.sh, docs/START.md | a name not resolving to the WAN refused; no typed confirmation refused; skipping the resolve check reds | M | 1.5 | S2.3 | B1 |
| S2.12 | Detection: tick alerts on login.failed bursts, lockouts, 429/5xx, certificate renewal failure, public name drift, clock drift, network change; a release marked security applied at the next tick with a mail (Q24 a); the shop's mail budget counted per day (critic K4a): resets and invitations deferred before mails to customers once it nears its cap, the owner told | detection once reachable | scripts/onprem/twes, api/src/Installation/**, scripts/tests/twes.test.sh, scripts/release/tag-release.sh, scripts/release/tests/* | stand-in counts above threshold raise no alert today (red); a flood of reset requests past the budget leaves an invoice mail unsent today (red), sent once the cap rule defers the resets; Q24 a: tag-release.sh writes the security mark on a tag that asks for it (red without); a twes.test.sh case applies a security release at the next tick outside the window and mails the owner; removing the bypass reds | M | 2 | S2.3 | B1 |
| S2.13 | Backups the PC cannot destroy (Q12 a): write-only key on the PC, prune key with the developer, Object Lock if free; init only on not found, never on any error (FC#126 R3) | backups a compromised PC can destroy | infra/postgres/backup/twes-backup, compose.backup-offsite.yaml, scripts/onprem/twes, scripts/tests/backup-steps.test.sh | a stand-in bucket error on cat config runs init today (red) | M | 1.5 | S0.11 | B1 |
| S2.14 | PC as a server: no sleep on AC, Fast Startup off, update hours, .wslconfig caps, disk checks, VHDX size, data_checksums, low-battery shutdown, no Defender exclusion and BitLocker with escrowed key documented (Q13 a) | the shop PC as a server host | scripts/onprem/install.ps1, infra/powershell/**, scripts/onprem/twes, compose.onprem.yaml | .wslconfig caps test (red today); dropping the memory cap reds | M | 1.5 | S2.6 | B1 |
| S2.16 | Security leftovers: FC#136 writers store names only + Q15 a console command after a labelled backup, FC#82 bidi controls, FC#188, FC#115, FC#123, FC#185/186/187 per Q23 a, a console command ending every session after a compromise, entry-proof bound, KI 6112, 6113, ClientErrorController body cap, user files as attachment | security leftover with a row | api/src/Audit/**, api/src/Identity/**, api/src/Records/**, api/src/Module/**, api/src/Shared/Infrastructure/ErrorReporting/ClientErrorController.php, api/tests/** | one failing test per member, its search pasted first | L | 4 | S0.E | B |
| S2.17 | W6 only: per-company signing key in a separate signature table under a master key generated by twes escrow with the developer (Q31 a), signing off until it exists; verify-chain flags a missing signature only when signing was on. TM#3f, W4 rest, W5, W7 wait for the next release PARKED: a one-way door on issued fiscal documents; the developer says whether W6 rides this release (20:55 vs Q31 a); 4 lane-days kept aside **[PARKED: asked]** | issued documents not signed per company | api/src/Module/Invoices/**, api/src/Fiscal/**, api/migrations/* | an issued invoice verifies under its company key, a tampered one fails (red: none today); swapping the key reds; R32 issue after rollback verifies clean | L | 4 | S0.11, S2.16 | B |
| S2.18 | IPv6: ports bound per family to the LAN address and tailnet, never ::; Hyper-V rule; doctor red on WAN IPv6 exposure; AAAA refused by host set | IPv6 bypass | compose.onprem.yaml, scripts/onprem/install.ps1, scripts/onprem/twes, scripts/gates/onprem-overlay.sh | gate red on 443:443 (today); onprem leg over IPv6 refused | M | 1.5 | S2.4 | B1 |
| S2.19 | Outside-in liveness: tick heartbeat to the monitor's Gatus, Gatus checks the tailnet URL; a miss alerts by Telegram; the deep health says when mail cannot leave (an app password revoked, critic K4b) and Gatus alerts it by Telegram, the channel that does not depend on the shop's mail | the shop down and nobody knows | scripts/onprem/twes, infra/monitor/gatus.yaml, scripts/gates/monitor-config.sh, scripts/monitor/monitor-check.sh | monitor-check: a deployment stopping heartbeats raises no alert today (red); a refused SMTP login on the stand-in shows in the deep health and raises a Telegram alert (red today) | M | 1.5 | S2.12, S2.23 | B1 |
| S2.20 | Staff devices: the owner sees and ends members' sessions with device and address; outside-LAN session lifetime a company setting; lost-device runbook (Tailscale + app) | remote staff devices | api/src/Identity/**, web/src/app/company/**, web/src/app/account/**, web/e2e/sessions.spec.ts, docs/RUNBOOK.md | the owner ends a staff session and it still works today (red) | M | 1.5 | S2.7 | B |
| S2.21 | Tailnet ACL in the repo: staff tag to the app port only, developer device SSH to the WSL host (Q27 a), nothing to RDP/SMB; lint test | tailnet access policy | infra/onprem/tailnet-policy.hujson, docs/START.md, scripts/onprem/twes | policy lint red on a fixture reaching another port; widening to * reds | S | 0.5 | S2.2 | B1 |
| S2.22 | Host drift: every Windows-side setting only install.ps1 writes gets a doctor drift check at each tick, install.ps1 -Upgrade applies them idempotently | host changes the update cannot carry | scripts/onprem/install.ps1, infra/powershell/**, scripts/onprem/twes, scripts/tests/twes.test.sh | -Upgrade twice leaves one rule (red: no -Upgrade); drift case with a stand-in old rule | M | 1.5 | S2.6, S2.14 | B1 |
| S2.23 | The developer sets up the monitor machine (scripts/monitor/new-monitor.sh on a host of his, MONITOR_TOKEN, the Telegram bot, the mail sender); the hunter walks him through START 15 and records the values' place; SPEC#270's monitor half closed **[DEVELOPER]** | an alert path nobody set up | docs/START.md, infra/monitor/* | make monitor-check green against the real monitor's values; the shop install's heartbeat name present in gatus.yaml; a stopped heartbeat alerts by Telegram within its window | S | 0.5 | S0.E | H |
| S2.E | Phase-end lens (attacker lens over the public surface on up-images SEED=0) + S0.15 legs | a phase closed unreviewed | var/claude/phase-lens/P2.md | lens report; legs green | S | 0.5 | S2.1-S2.23 | H |

### P3 — Move a whole installation (export, import, Google Drive)

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S3.1 | twes export: hold, labelled final backup, one archive (backup folder, values re-encrypted with gpg --symmetric per Q17, release keys, releases/, state, optional CA, key slots incl. APP_MFA_KEY and W6), MANIFEST with digests, PG major, migration, counts, sha256, MAC; --with-images | state a move needs but no tool carries | scripts/onprem/twes, scripts/onprem/lib/export.sh, scripts/tests/twes.test.sh | a member changed after the manifest detected; dropping a member reds | L | 4 | S0.E | B1 |
| S3.2 | twes import: verify manifest + MAC, refuse newer release or other PG major, refuse a non-empty install without --replace + typed name, install THAT release, restore, verify-chain, data check, counts; re-pointing checklist | version refusal on a move | scripts/onprem/twes, scripts/onprem/lib/import.sh, infra/api/migrate.sh, scripts/tests/twes.test.sh | newer-release, PG-major, tampered manifest, no registry and no images: each refused (red); skipping the MAC reds | L | 4 | S3.1 | B1 |
| S3.3 | Move proved in CI: export on project A, import on B with another LAN_HOST, TOTP under the moved key, file sha256, chain; weekly onprem-check workflow | a documented step no test runs | scripts/onprem/move-check.sh, Makefile, .github/workflows/move-check.yml, .github/workflows/onprem-check.yml | the check fails on master before S3.1 (no verb); freshly drawn values red the TOTP leg | M | 1.5 | S3.2 | H |
| S3.4 | Escrow verifiable: twes escrow writes a sealed bundle (values + W6 master key), escrow verify decrypts and matches, tick reminds until verified; the bundle also carries the rclone remote's config when Drive is a destination | a single point of loss | scripts/onprem/twes, scripts/tests/twes.test.sh | tick with no verified escrow reminds nothing today (red) | M | 1.5 | S3.1 | B1 |
| S3.5 | Lost machine from backup automated: values from escrow, owner password and APP_MFA_KEY mismatch said before migrate, DrvFs ownership and fsync checked | recovery steps nobody tried | scripts/onprem/twes, infra/postgres/backup/twes-backup, scripts/tests/twes.test.sh, docs/RUNBOOK.md | mismatched owner password fails unexplained today (red); onprem lost-machine leg | M | 1.5 | S3.2 | B1 |
| S3.6 | Recovery points: files hourly, dump never plaintext in a volume (restic from stdin), WAL spool alert, yearly sealed archive off-site 10 years + USB (Q11 a); red status lines same disk / no off-site copy | uneven recovery point | infra/postgres/backup/twes-backup, infra/postgres/backup/crontab*, compose.backup*.yaml, scripts/tests/backup-steps.test.sh | a dump file found in the volume (red); dropping the same-disk check reds; Q11 a: the yearly archive is written with its own 10-year retention and a prune of it is refused (red without); the USB or second-disk copy checked by twes status | M | 2 | S2.13 | B1 |
| S3.7 | Ops leftovers: FC#18 Installation card and set_value CR/LF, FC#77/78 monitor tokens and S3 secret as compose secrets, FC#75, FC#99, FC#126, FC#128 | ops leftover with a row | scripts/onprem/twes, compose*.yaml, scripts/gates/secrets-overlay.sh, .github/workflows/*, scripts/tests/twes.test.sh | one failing case per member | L | 4 | S3.2 | B1 |
| S3.8 | Move docs: RUNBOOK Move a shop and Lost machine marked tried with measured RTO; network re-pointing checklist | a documented step no test runs | docs/RUNBOOK.md, docs/START.md | move-check runs the RUNBOOK commands verbatim | S | 0.5 | S3.3 | H |
| S3.9 | twes rehearse <tag> (Q28 a): latest local backup into a throwaway project on the shop PC, migrated by the candidate, data check, verify-chain, sign-in, CHECK validation dry-run, marker on tree + digests | the real data never rehearsed | scripts/onprem/twes, scripts/onprem/lib/rehearse.sh, scripts/release/tag-release.sh, scripts/onprem/onprem-check.sh | onprem leg: a backup row breaking a new CHECK makes rehearse red naming it; skipping the data check reds the sabotage | M | 1.5 | S1.13, S3.2 | B1 |
| S3.10 | Off-site to the shop's Google Drive (21:14): restic through rclone (MIT, recorded in notices), encrypted before it leaves, one destination beside S3-compatible ones as a setting; a synced Drive folder refused; the developer's nightly pull copy that never deletes (Q12 guarantee) with its script and RUNBOOK; a lost-machine leg restores from the stand-in rclone remote (and from the pulled copy) onto a fresh install; the rclone remote's config is named in the escrow bundle (S3.4) and the export manifest | backups a compromised PC can destroy | infra/postgres/Dockerfile, infra/postgres/backup/twes-backup, compose.backup-offsite.yaml, scripts/backup/pull-drive-copy.sh, scripts/tests/backup-steps.test.sh, THIRD-PARTY-NOTICES.md | stand-in rclone remote: a backup to drive: kind writes nothing today (red); a destination pointing into a synced folder refused; the pull script deletes nothing on a remote prune (red if it does); restore from the stand-in Drive remote onto a fresh install signs in and lists (red today: no leg); an escrow bundle without the rclone config reds | M | 2 | S3.6, S3.5 | B1 |
| S3.E | Phase-end lens + S0.15 legs | a phase closed unreviewed | var/claude/phase-lens/P3.md | lens report; legs green | S | 0.5 | S3.1-S3.10 | H |

### P4 — Wipe, three scopes, fiscal guard

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S4.1 | app:fiscal:inventory (exit 0 none / 3 present) per company with a coverage test over every issued table and pdf_file_id | derived fiscal state unseen | api/src/Fiscal/**, api/tests/Integration/FiscalInventoryCoverageTest.php, api/tests/Functional/FiscalInventoryTest.php | counts equal the demo dataset's (red: no command); dropping a member reds coverage | M | 1.5 | S0.E | B |
| S4.2 | Installation scope twes reset: refuse outside shop values, name the volumes, hold, inventory, kept-aside export proved by restore + verify-chain, fiscal inside retention refused unless --with-issued-documents + name + the typed count sentence (Q3 a), backups moved aside never deleted, fresh stanza after; app:platform:reset, make reset-empty, deploy.sh reset; the reset's own record (who, when, scope, counts) written into the kept-aside export and as a log line outside the volumes, since the reset removes audit_log | no wipe command at any scope | scripts/onprem/twes, scripts/deploy/deploy.sh, Makefile, api/src/Tenancy/Infrastructure/Console/PlatformResetCommand.php, scripts/tests/twes.test.sh, scripts/onprem/onprem-check.sh | refused without hold, refused on fiscal without the ack, export verified before removal, backups present after, first archive-push after reset succeeds; removing the fiscal check reds; after a reset the record reads back from the export and from the host log (red today) | L | 4 | S3.1, S4.1 | B1 |
| S4.3 | Company scope: SPEC#252 slices 2-3 and Tout effacer per Q2 a (refused until the archive is downloaded and verified, then acknowledged with the 10-year duty), queued mails purged, logs said and rotated, issued-document files refused within retention; the owner types the company's name before Tout effacer, and the erasure is recorded in the operator's trail, which outlives the company | company Tout effacer ruled not built | api/src/Erasure/**, api/src/Module/*/Infrastructure/Erasure/*, web/src/app/data-erasure/**, web/e2e/data-erasure.spec.ts, api/tests/Functional/DataErasureTest.php | Tout effacer on a company with one issued invoice behaves per Q2 (red); a queued mail of the wiped company still sent today (red); widening a part to issued rows reds ErasureCoverage; Tout effacer without the typed name refused (red); the operator's trail keeps an entry naming the company and its counts after the erasure | L | 4 | S4.1 | B |
| S4.4 | Test/demo-data scope: test mark at creation (additive column, banner), labelled backup, typed name, audit, inventory, fiscal refused unless acknowledged; an operator may mark an existing company as test with its typed name only while it has nothing issued; a company with issued test documents goes through the company scope (S4.3) with its archive | test data not marked | api/migrations/*, api/src/Tenancy/**, web/src/app/company/**, api/tests/Functional/TestCompanyWipeTest.php | a test company with an issued invoice refused without the ack (red: no scope); skipping the backup reds; marking a company with an issued invoice as test refused (red); marking an empty one with the typed name accepted and audited | M | 2 | S4.1 | B |
| S4.5 | make reset refuses on onprem values or fiscal data, CONFIRM=yes bypass lost then; RUNBOOK warns against bare down -v | destructive entry point unguarded | Makefile, docs/RUNBOOK.md, docs/START.md, scripts/gates/tests/* | a fixture with onprem values proceeds today (red) | S | 0.5 | S4.1 | B1 |
| S4.6 | Tests build issued state through the use case; a gate refuses SET status = 'issued' in api/tests (runs in P1 before S1.7) | issued-state tests through SQL shortcuts | api/tests/Functional/DataErasureTest.php, scripts/gates/test-issue-shortcut.sh | git grep lists the members (red); reintroducing one reds | S | 0.5 | S0.E | H |
| S4.7 | Closing removal offers the final archive: reminder mail and download before RemoveClosedCompanies at retain_until; operator told | back up first means a kept-aside export | api/src/Tenancy/Application/Closing/*, api/src/Inbox/**, api/tests/Functional/ClosedCompanyRemovalTest.php | removal without a reminder passes today (red) | M | 1.5 | S4.1 | B |
| S4.E | Phase-end lens + S0.15 legs; RC0 = P0-P4 recorded as a known-good SHA (DoD19) | a phase closed unreviewed | var/claude/phase-lens/P4.md, docs/plans/stable-release.plan.md | lens report; legs green; RC0 SHA in the Decisions Log | S | 0.5 | S4.1-S4.7 | H |

### P5 — Known bugs on the screens used

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S5.1 | Stale screen: FC#173, 174, 267, 36 (six effects never said), KI 6096, 6099, logout e2e expired | a stale screen | web/src/app/**, api/src/**, scripts/gates/live-reload.sh, scripts/gates/effect-kinds.sh | one spec or e2e per member red first; dropping its reloadOn kind or effect reds | M | 1.5 + 0.2 e2e | S0.7 | B |
| S5.2 | Silent result: FC#273, 154, 275, 261, 106, KI 6111 | a silent result | api/src/**, web/src/app/** | one failing test per member | M | 1.5 | S0.7 | B |
| S5.3 | Refusal reasons: about 360 throw sites onto the refusal contract (reason + params + field), domain-refusals.sh refusing the old shape with a falling floor; FC#33/84/155/156, 263, 270, 271/272, 103, 135, 85, 96, 124, 134, 215; run alone, as a codemod at a quiet moment: no other row on the processor globs runs beside it | an unclear error | api/src/**/Processor/*, api/src/**/Domain/Exception/*, web/src/app/**, scripts/gates/domain-refusals.sh, web/public/i18n/refusals/* | the extended gate counts the members (red at floor - 1); one plain 422 back reds | L | 4 | S0.7 | B |
| S5.4 | Missing actions: FC#168, 170, 167, 193, 262, KI 6122, 6123, Ouvrir l'entreprise consequence dialog, last-attempt warning, pause/resume recurring, delete names its version | an action missing where its subject appears | api/src/**, web/src/app/**, api/migrations/* (FC#262, additive) | one failing test per member | L | 4 | S0.7 | B |
| S5.5 | Money and stock mistakes put right (FC#146, Q14 a): cheque returned, expense corrected, import undo of updates, Annuler ce mouvement, country/currency before anything is issued, trop-percu; each a new record | a mistake that cannot be put right | api/src/Module/Invoices/**, api/src/Module/Expenses/**, api/src/Module/Inventory/**, api/src/ImportExport/**, web/src/app/** | per item the failing scenario; S1.6 data checks clean after each | L | 4 | S1.6 | B |
| S5.6 | Unsaved work kept across a session end (FC#93) | unsaved work lost | web/src/app/shared/form/**, web/src/app/shared/session/**, web/e2e/session-end-unsaved.spec.ts | session ends during an edit, values lost today (red) | M | 1.5 | S0.7 | B |
| S5.7 | One-canon rows on the screens used: FC#21 (Arabic round 6, a11y round, list floor), FC#54, 153, 181, 189, 192, 274, 278 (verify first) | one canon declared, not adopted | web/src/app/**, api/src/** | per member, named in the row's first commit | L | 4 | S0.7 | B |
| S5.8 | Invisible marks gate over web inputs taking a code or a name | an invisible character kept | scripts/gates/typed-codes.sh, web/src/app/shared/form/** | fixture input lacking typedText red | S | 0.5 | S0.E | H |
| S5.9 | 200 % text and 320 px reflow e2e over the main screens (RGAA 10.4, 10.11); motion tokens inside the reduced-motion reset | accessibility the design needs | web/e2e/reflow.spec.ts, web/src/styles.scss | reflow spec on master records failures; widening a fixed width reds | M | 1.5 | S0.E | H |
| S5.10 | Slow unit cases one page per case (FC#157), lint counting double opens | a unit case outrunning five seconds | web/src/app/**/*.spec.ts, scripts/gates/one-page-per-case.sh | lint lists the 26 members (red at floor - 1) | M | 1.5 | S0.E | H |
| S5.11 | Correction flows and contract leftovers: FC#94, 113 (every setting's hint accepted by both engines, from the OUT S6.8), 109, 125, 132, 133, 137, 169, 175, 176, 180, 182, 184, 172, 179, 183, 190, 191 | contract and correction leftover | web/src/app/**, api/src/**, web/e2e/** | per member, named in the row's first commit | L | 4 | S5.3 | B |
| S5.13 | Half-built rows finished or hidden: the 33 SPEC 8 doing rows and first-client 1, 7, 8, 84, screens-maturity 1, source-layout 8, threat-model 3, each with a verdict (finished here, hidden behind Bientot, or next release per the 20:55 split) | a half-built row visible | docs/SPEC.md, docs/plans/*.plan.md, web/src/app/** | the list pasted with zero rows lacking a verdict; DoD0 mapping green | M | 1.5 | S0.5 | B |
| S5.E | Phase-end lens (the four workflow lenses on real screens) + S0.15 legs | a phase closed unreviewed | var/claude/phase-lens/P5.md | lens report; legs green | S | 0.5 | S5.1-S5.13 | H |

### P6 — Core configuration and the two profiles

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S6.1 | Default-change semantics (20:55 « default semantics »): a constant turned setting keeps its value; a changed default needs a release-note line and tells owners who never chose | a default changed silently | api/src/Settings/**, api/tests/Architecture/SettingDefaultsChangedTest.php, docs/release-notes/* | a changed default with no note passes today (red) | S | 0.5 | S0.E | B |
| S6.15 | R32 equivalence: with every new money/config flag at its default, pricing vectors byte-equal for TN and the shop's preset yields R32's totals; lands before S6.2 and S6.4 | a money change reaching the shop by default | api/tests/Integration/R32EquivalenceTest.php, docs/spec/pricing-vectors.json | written green against today, a flag defaulting on reds | S | 0.5 | S0.E | B |
| S6.2 | Dated law changes reach existing companies: preset-born components marked, dated preset revisions, converge offers each difference to the owner (never silent), revise-away warns and audits; behind a platform flag defaulting to R32; LANDS IN THE FIRST TWO WEEKS (2027-01-01 finance laws; the 12-15 interim depends on it) | a law change never reaches an existing company | api/src/Fiscal/**, api/src/Tenancy/Infrastructure/Console/ConvergePlatformCommand.php, api/config/fiscal/*.yaml, api/migrations/*, web/src/app/fiscal/** | a preset rate change does not reach an existing company today (red); applying silently reds the reviewed test; owner screen e2e | L | 4 + 0.2 e2e | S6.1, S6.15, S0.17 | B |
| S6.4 | taxBasis wired through the five totals as Q20 a (preset default, overridable where the preset allows); rounding modes as a strategy registry; flag at R32's default | the pack promises more than the code reads | api/src/Module/*/Domain/**Totals.php, api/src/Shared/Domain/Service/DocumentCalculator.php, api/src/Fiscal/**, docs/spec/pricing-vectors.json | inclusive-basis vectors fail today (red); hard-coding Exclusive reds | M | 1.5 | S6.15 | B |
| S6.6 | Currencies as data: nouns for TND, EUR, USD, MAD, DZD (Arabic four forms), grammar stays code; a currency without nouns refuses amount_in_words | currency words are code | api/config/currencies.json, api/src/Shared/Domain/Service/AmountInWords.php, api/tests/Unit/AmountInWordsTest.php | MAD prints nothing today (red) | M | 1.5 | S0.E | B |
| S6.7 | Limits as settings: the 16 business caps (InvoiceDeliveryNotes MOST, ITEMS_MAX, LINES_MAX, 366-day periods, PACE_DAYS, MOST_PER_PASS, SHOWN, bulk MOST, QUALITY, COST_HISTORY_LIMIT...) into app.list_limits or settings at today's values; list-limits.sh extended | business caps as constants | api/src/**, api/config/services.yaml, scripts/gates/list-limits.sh | gate counting the constants red at floor; reintroducing one reds | M | 1.5 | S6.1 | B |
| S6.9 | Assumptions as settings: fiscal-year start (reset in a new column, R32 numbering unchanged at default), walk-in customer, FR legal identity from FR.md with the unvalidated wording | an assumption with no setting | api/src/Tenancy/**, api/src/Module/Reports/**, api/config/fiscal/FR.yaml, docs/fiscal/FR.md, api/templates/pdf/*, api/migrations/* (numbering reset column, additive) | a June-closing company reads calendar years today (red) | M | 1.5 | S6.1 | B |
| S6.10 | Two business profiles as data (21:01, 21:07): Commerce avec stock (ex. quincaillerie, droguerie) and Atelier sur commande (ex. tournage, usinage, menuiserie), each modules, defaults, units, catalogue structure, chosen at company creation, en and ar; no in-app editing | onboarding a business type | api/config/profiles/*.yaml, api/src/ModuleRegistry/**, api/src/FirstSteps/**, web/src/app/company/** | creating a company per profile switches its modules and defaults (red: none); ignoring a profile's module list reds; e2e per profile | M | 1.5 + 0.2 e2e | S0.7 | B |
| S6.12 | Stock-loss VAT effect said as not handled until the accountant answers | a fiscal effect left silent | api/src/Module/Inventory/**, web/src/app/inventory/** | the write-off screen says nothing today (red) | S | 0.5 | S0.7 | B |
| S6.E | Phase-end lens (fiscal lens on each preset change) + S0.15 legs | a phase closed unreviewed | var/claude/phase-lens/P6.md | lens report; legs green | S | 0.5 | S6.1-S6.15 | H |

### P7 — Design system renewed and the lively layer

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S7.1 | Renewed system (proposal 7.1-7.3, D1 vif for new accounts, D4 text-heading): theme ramp and presets, new roles, every text use of primary to accent-text, radii and elevation, h1/h2 to tokens, design-tokens.sh extended with a floor | one canon declared, not adopted | web/src/app/shared/theme/**, web/src/app/**/*.html, web/src/tailwind.css, web/src/styles.scss, scripts/gates/design-tokens.sh | accent-theme.spec ports every pair of proposal-tokens.py (red until ported); a raw h1 reds the gate; the three proposal sabotages red | L | 4 | S0.7, S0.14 | B |
| S7.2 | Empty states: EmptyState descriptor with the list's own action on the 31 lists; an outage shows the outage | silent empty state | web/src/app/shared/list/**, web/src/app/**/*-page.ts, web/public/i18n/list/* | data-list spec: empty list offers its create action (red); git grep -c emptyKey= reaches 0 | M | 1.5 | S7.1 | B |
| S7.3 | Phone cards: cardTitle name, cardSubtitle code, status top-end, amount the figure, filters folded, SPEC#176 mobile pass; members named in the commit | phone card hierarchy | web/src/app/shared/list/**, web/src/app/*/*-list descriptors, web/e2e/phone-lists.spec.ts | e2e at 360 px: card title is the code today (red) | M | 1.5 + 0.2 e2e | S7.1 | B |
| S7.4 | Wide screens: two-column read-only sections from 1,200 px, sticky inline-end summary on invoice/quote/delivery-note editors, detail sheet, list width 1086 + side sheet (Q22 never ruled: the 1086 px canon is an ASSUMED pick of 2026-10-19 01:08, on the S9.0 page); list-fit re-run | unused space | web/src/app/invoices/**, web/src/app/quotes/**, web/src/app/delivery-notes/**, web/src/app/purchases/**, web/e2e/list-fit.spec.ts | e2e at 1,440 px: summary beside lines (red); removing sticky reds | L | 4 + 0.2 e2e | S7.1 | B |
| S7.5 | Home structure: one KPI tile component, a panel or none-because for each of the ten modules, Marge card fixed or removed, 12-column grid, Premiers pas placed per T2 (the day tiles are L3) | module contributes no home panel | web/src/app/*/*-nav.ts, web/src/app/shared/ui/kpi-tile.ts, web/src/app/first-steps/**, api/src/Module/*/Infrastructure/Home/* | home spec: stock panel for a company with inventory (red); colouring a delta with the accent reds | M | 1.5 | S7.1 | B |
| S7.6 | Text size 100/112/125 % per device (D2), calme/vif per person, boot script, px to rem minimums, saved widths at 100 %, the 125 % e2e set | customisation gap | api/src/Settings/Application/PresentationSettings.php, web/src/app/shared/theme/**, web/src/app/shared/settings/** | presentation-settings-parity both ways; dropping rem scaling reds the 125 % spec | M | 1.5 | S7.1, S5.9 | B |
| S7.7 | Dark mode depth: raised cards, accent-soft header strips, KPI tints | accent absent from dark surfaces | web/src/styles.scss, web/src/app/shared/theme/** | axe contrast dark home and lists at rest; flat surface back reds | M | 1.5 | S7.1 | B |
| S7.9 | Small flaws and canon: SPEC#275 G1-G8, SPEC#154 tooltips, SPEC#155 legal line, D9 (one field style, compact filters, back link, cookie notice one line), D8 owner-ar re-shoot | small flaws | web/src/app/**, scripts/gates/* | per member | L | 4 | S7.1 | B |
| S7.11 | Client performance trace on shop-class hardware (CPU-throttled): sign-in, home, issue; budgets after P7 | client performance | web/e2e/perf-trace.spec.ts, var/claude/perf/* | numbers recorded (measurement) | S | 0.5 | S7.1-L6 | H |
| L1 | Lively: seven area colours (L1 b: close pairs separated by lightness, tokens recomputed and contrast re-checked, name + icon beside), light-dark() area roles, area on every route, areas-declared.sh, rail/menu/Plus glyphs, page headers | a colour per area | web/src/app/shared/theme/**, web/src/app/**/*.routes.ts, scripts/gates/areas-declared.sh, web/src/styles.scss | tokens test asserting lively-tokens.json (red until ported); a route without area reds the gate; axe both presets x schemes per area | M | 1.25 | S7.1 | B |
| L2 | Lively: 13 inline-SVG illustrations (empty lists, first steps, Bientot pages), aria-hidden, each under 1.5 KB | silent empty state | web/src/app/shared/illustrations/**, web/src/app/shared/list/** | e2e: one empty list per area renders its drawing aria-hidden (red) | M | 1 + 0.2 e2e | S7.2 | B |
| L3 | Lively: home Aujourd'hui (L6, L7): sales-days API read (company day, query count), Ventes du jour HT with caption, A relancer tile, low stock with action, curve (D3 mirrored in Arabic), steps celebrated, home texts part, two Atelier panels (devis en attente, BL a facturer) | the home says nothing of the day | api/src/Module/Reports/**, web/src/app/home/**, web/public/i18n/home/* | API test of the sales-days read (red); home spec per tile; Arabic axis mirrored spec | L | 2.5 | S7.5, S6.10 | B |
| L4 | Lively: list cues: initials (L5: coloured on customers/vendors, neutral beside a pill), paid bar, stock gauge with onHand/reorder point, received bar, thumbnails where a photo exists, forced colours; list-fit at 320 px / ar / 125 % | a list with no cue | web/src/app/shared/list/**, api/src/Module/Products/**, web/e2e/list-fit.spec.ts | gauge spec + API field test (red); list-fit reading each card's scrollWidth | M | 1.25 | S7.3 | B |
| L5 | Lively: motion M1, M2, M4-M7 (M3 dropped, T11 rows fade only after a skeleton), in-app Animations Systeme or Reduites setting, reduced-motion e2e | motion without meaning | web/src/styles.scss, web/src/app/shared/theme/**, web/src/app/app.config.ts | reduced-motion e2e: no running animation (red until the setting); presentation parity | M | 0.75 + 0.2 e2e | S7.6 | B |
| L6 | Lively: swipe cards on invoices and delivery notes (hand-written pointer directive), stretched link, WebKit @phone touch e2e incl. RTL and reduced motion | phone path | web/src/app/shared/list/swipe*.ts, web/e2e/swipe.spec.ts | @phone touch e2e red until built; RTL direction case | M | 1.5 + 0.2 e2e | S7.3, L4 | B |
| S7.12 | Present the 2-3 identity directions of var/claude/design-identity/ (23:12) on one page; the developer compares them with the shop's owner and staff; the choice recorded in SPEC 7 and on the S9.0 page; built in the next release **[DEVELOPER]** | a ruled exploration with no step | var/claude/design-identity/*, artifact | the page shows every direction on the same screens; the developer's choice and the owner's and staff's remarks recorded in SPEC 7 | S | 0.5 | - | H |
| S7.E | Phase-end lens (usability lens on real screens, fr/ar x light/dark x calme/vif) + S0.15 legs | a phase closed unreviewed | var/claude/phase-lens/P7.md | lens report with screenshots before/after; legs green | S | 0.5 | S7.1-L6 | H |

### P8 — Documentation in one hierarchy

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S8.1 | docs/CONFIGURATION.md: one hierarchy outside-in (level 0 outside the repo, values, twes verbs, platform, company, presets, profiles, app.* parameters), generated tables, entry page, config-documented.sh gate; config-documented.sh also reads infra/onprem/values.defaults, the new-instance prompts and the twes verbs (host, ports, public, export, import, reset scopes, the Drive destination) | configuration nobody can find | docs/CONFIGURATION.md, api/src/Settings/Infrastructure/Console/DumpSettingsCommand.php, scripts/gates/config-documented.sh, infra/onprem/values.defaults | an undocumented fixture setting reds the gate; a values key or a twes verb missing from CONFIGURATION.md reds the gate | L | 4.5 | S2.E, S3.E, S4.E, S6.E | B |
| S8.2 | Tailscale doc: account (free plan, business terms), installing on the PC and staff devices, netcheck, adding/removing a device, lost phone, developer as support | documentation hierarchy | docs/START.md, docs/RUNBOOK.md | the hunter follows it on the spike tailnet with outputs pasted | S | 0.5 | S2.4b | H |
| S8.3 | Public path doc (off by default): DDNS by the router's client (Q26 a), forward of 443 only, TLS-ALPN, host/ports/public verbs, what breaks, switching off | documentation hierarchy | docs/START.md, docs/RUNBOOK.md | onprem public leg runs the doc's commands verbatim | S | 0.5 | S2.11 | H |
| S8.4 | RUNBOOK: move, lost machine, reset three scopes, breach on a shop PC, Drive pull copy, each tried or untried | documentation hierarchy | docs/RUNBOOK.md | each procedure run by onprem-check or move-check where possible, the rest stated untried | M | 1.5 | S3.E, S4.E | H |
| S8.E | Phase-end lens: a reader follows the hierarchy from the entry page | a phase closed unreviewed | var/claude/phase-lens/P8.md | lens report | S | 0.5 | S8.1-S8.4 | H |

### P9 — QA page, freeze, panel, RC, rehearsals, tag, dated guards

| id | what | class it closes | files / areas | acceptance (failing test first) | size | days | deps | lane |
|---|---|---|---|---|---|---|---|---|
| S9.0 | QA page of the ASSUMED picks this release's code rests on (QA marked a), refreshed from S0.10 with every pick taken during the build; marked by the developer BEFORE the tag (DoD18); beside the 09:48 picks (L2, L5, T2, T11): the 10:14 L4 swipe scope, D3's mirrored chart axis to confirm with an Arabic reader, Q22's 1086 px list width, the interim option if still unanswered, the identity choice (S7.12) if made | an unratified pick shipped as if ruled | var/claude/assumed-stable/*, artifact | every pick marked or its acceptance recorded; answers in SPEC 7 | S | 0.5 | S0.E, S1.E, S2.E, S3.E, S4.E, S5.E, S6.E, S7.E, S8.E | H |
| S9.1 | Freeze: every row done; machine quiet; freeze SHA from git rev-parse; Arabic labelled apercu unless read (Q25 a); docs land before; at least 7 calendar days between S9.5 and the tag | freeze | docs/plans/stable-release.plan.md | DoD1 | S | 0.5 | S9.0 | B1 |
| S9.2 | Full gate and CI on the freeze SHA: gate-snapshot alone, commit-gated, push once, CI on the full SHA, attempt 1, images published | release gate | - | DoD2, DoD3, DoD4, DoD13, DoD14 | M | 1.5 | S9.1 | B1 |
| S9.3 | Panel round 1 on the freeze SHA: four lenses in two waves + the four-lens workflow hunt, unnamed, to var/claude/panel-<sha>/, one line back | reviewer panel | var/claude/panel-*/* | DoD12 round 1 | M | 1.5 | S9.2 | H |
| S9.4 | Fix every finding on top, regate, re-freeze, rounds until clean (cap 5, then ask) | panel findings | per finding | DoD12 clean | L | 4 | S9.3 | B1 |
| S9.5 | RC := the clean SHA with tree and image digests; make stress, chaos 50 cycles, load to the SLO in twes-stress (no soak) | release candidate | - | DoD5 without the soak | M | 1.5 | S9.4 | B1 |
| S9.6 | Rehearsals on the RC: make update-rehearsal FILES=<shop's real files> FROM=v2026.10.30.1 TO=<rc> with its ROLLBACK leg (R32 started on the RC's migrated real data: sign-in, list, issue); every onprem-check leg; twes rehearse <rc> run at the shop by the developer; FROM is the tag twes status reports at the shop, read before each rehearsal (not assumed to be v2026.10.30.1) | rollback never tested | - | DoD6, DoD7, markers on tree + digests | M | 1.5 | S9.5 | B1 |
| S9.7 | Move rehearsal to a fresh Windows PC (twes export A, import B) and the human restore drill by a named second person; TODO 6 checklist | move never tried | docs/RUNBOOK.md, TODO.md | DoD8, DoD9 | M | 1.5 | S9.5 | H |
| S9.8 | Pre-tag scan (OWASP ZAP in a container, Q9 a) of a test install built from the RC through a test tailnet and a public path on the developer's line, then off | external attack surface | var/claude/scans/* | DoD10 pre-tag half: no high finding open | M | 1.5 | S9.5 | H |
| S9.9 | Tag and ship outside the blackout: the developer runs make release-tag, pushes at a chosen hour; shop logs saved; health, monitor, LAN sign-in after; restore point noted; install.ps1 -Upgrade at the shop | release | - | DoD16, DoD17, DoD19 | S | 0.5 | S9.6, S9.7, S9.8 | B1 |
| S9.10 | Post-tag acceptance: Tailscale node joined, a 4G phone's 100.x address recorded, LAN phone's 192.168.x, rollback criteria applied; the passkey switch (S2.10) turned on only now | client address on the shop's engine | var/claude/scans/* | DoD10 post-tag half, DoD11 | M | 1.5 | S9.9 | H |
| S9.11 | Alarm 2026-12-10 (Q30 a: no cut): a scheduled check prints the plan's open rows, the RC state and the projected tag date, and asks the developer | a date passed unseen | CronCreate or a local timer, var/claude/alarm-20261210.md | the alarm fires on 2026-12-10 with the plan state | S | 0.5 | S0.10 | H |
| S9.12 | Interim patch, CONDITIONAL (20:40): if no stable tag by 2026-12-15, a patch tag on release/2026.10.30 carrying the TN 2027 finance-law values and their presets plus what the developer picks by 2026-12-05 (a: S6.2's offer behind its flag, b: a one-off console step after a labelled backup, c: the owner by hand told by a banner; and whether the seven built fixes ride it), rehearsed like a release (update-rehearsal + rollback + onprem legs), tagged before 2026-12-20 or as a hotfix inside the blackout **[OPTION ASKED]** | 2027 law not reaching the shop | release/2026.10.30, api/config/fiscal/TN.yaml, docs/fiscal/TN.md | R32 + patch on the shop's real files, per the option picked: (a) the 2027 rates offered to the owner and applied only on his yes, (b) the shop company's 2027 components written after a labelled backup, (c) the banner shown and the rates editable; 2026 documents unchanged in every option; markers present | M | 1.5 | S0.16 | B1 |

## 5. The three shop-gated steps, and what proceeds meanwhile

| Step | Waits for | Meanwhile |
|---|---|---|
| S2.2 Tailscale spike → ruling | the developer's `tailscale netcheck` and router/PC facts (S2.1's `twes doctor --network` run at the shop) | the spike itself runs here on a throwaway tailnet; only its ruling waits |
| S2.2b Q10 applied (client on Windows, `tailscale cert` to Caddy) | S2.2's ruling | S2.3 builds TAILNET_HOST, PUBLIC_HOST and the ports; S2.4 the LAN and public sites; P1, P3-P8 proceed |
| S2.4b the tailnet site | S2.2b | every other onprem leg; the Tailscale leg runs with the stand-in binary (Q33) |

S2.10's switch to the tailnet name is shipped OFF and turned on only after the tag, at S9.10 (Q1 a); it is not gated.

Two more rows wait for the developer rather than the shop check (`[DEVELOPER]` in the tables): **S2.23** the monitor
machine (S2.19 and DoD17 wait for it; the rest of P2 proceeds) and **S7.12** the identity directions compared with the
owner and staff (nothing waits for it; its choice goes on the S9.0 page if made by then, else into the next release's
plan). S2.17 (W6) is parked until the developer answers § 12.

## 6. The release, in order (P9 with the dated guards)

1. **S9.0 QA page of the ASSUMED picks** (QA a, DoD18): every `ASSUMED (review)` pick the release's code rests on,
   S0.10's early page refreshed with every pick taken during the build and the `[ASSUMED verdict]` rows of § 0; the
   developer marks it **before the freeze**; it also lists the 10:14 L4 swipe scope, D3's mirrored chart axis (to confirm
   with an Arabic reader), Q22's 1086 px list width (never ruled; an ASSUMED pick of 2026-10-19 01:08), the interim
   option if still unanswered and the S7.12 identity choice if made; marked answers become AGREED in SPEC § 7, a rejected one is fixed first.
2. **S9.1 freeze → S9.2 gate and CI → S9.3/S9.4 panel rounds** (cap 5, then ask) → **S9.5 RC** := the clean SHA with tree
   and image digests, `make stress`, chaos 50 cycles, load to the Q8 SLO (no soak).
3. **S9.6 rehearsal on the shop's real data and the tested rollback**: `make update-rehearsal FILES=<the shop's five
   import files> FROM=<the tag twes status reports at the shop> TO=<rc>` (about twenty minutes, never beside onprem-check) with its rollback leg
   (that tag, v2026.10.30.1 unless `twes status` says otherwise, started on the RC's migrated real data: sign-in, list, issue; every § 8 member's rollback test); every
   onprem-check leg detached with its marker; `twes rehearse <rc>` run by the developer on the shop PC (Q28 a), its
   marker read by `tag-release.sh`.
4. **S9.7** move to a fresh Windows PC and the human restore drill; **S9.8** pre-tag ZAP scan through a test tailnet and
   a public path on the developer's line, then off.
5. **At least 7 calendar days between S9.5 and the tag**; monitor green for the shop 24 h before it (DoD17).
6. **S9.9** the developer signs and pushes the tag, outside the blackout; the shop updates in its window;
   `install.ps1 -Upgrade`; **S9.10** post-tag acceptance (4G 100.x address, passkey switch).

Dated guards (all AGREED):

| Date | Rule | Step |
|---|---|---|
| 2026-12-10 | Q30 a: no cut; an alarm prints open rows, RC state, projected tag date, and asks the developer | S9.11 |
| 2026-12-15 | 20:40: if no stable tag by then, ONE interim patch on `release/2026.10.30` with only the TN 2027 finance-law values and their presets, rehearsed like a release (update rehearsal + rollback leg + onprem legs + markers) | S9.12, needs S0.16; see the note below on what it carries |
| 2026-12-20 .. 2027-01-10 | Q32 a: no tag except a hotfix on the maintenance lane; `tag-release.sh` checks the date | S0.8 |

**A contradiction the developer settles** [Verified: config map C3, R32 never carries a preset change to an existing
company]: « only the values and their presets » changes nothing for the shop's own company on R32. Three ways, his pick:
(a) the interim also carries S6.2's converge offer behind its flag (code, against the wording of 20:40); (b) a one-off
console step on the maintenance branch writes the 2027 components into the shop company after a labelled backup
(rehearsed); (c) the owner edits the rates by hand on 2027-01-01, told by a banner. Recommended: (b), the smallest code
that reaches the shop. Revision 2 (critic finding 4): S9.12 is **parked on this option**, its acceptance written for each
of (a), (b) and (c); the answer is needed by **2026-12-05**, since S9.12 must start by about 12-12 and option (a) needs
S6.2 on master by 12-08. The same question asks whether the interim also carries the seven built fixes (FC#264-266,
268, 269, 277 on master since c564b7742, FC#276 once S0.4 lands): the 20:40 refusal of a patch was made when the tag
looked about three weeks away, and § 10 now puts it in 2027 (§ 12, question 1).

**Every scenario of § 10 puts the stable tag after 2026-12-15, so S9.12 is expected to fire** [Speculative: from the
simulation]: S9.12 must start by about 2026-12-12 (a week of rehearsal before 12-20; S6.2 by 12-08 only if the developer picks (a)), and
the TN 2027 finance law's values must be known (usually voted in December; an outside fact).

## 7. Developer actions on the path (no step can do them)

At the shop: `tailscale netcheck`, router and PC facts, `twes doctor --network` (S2.1); `twes status` read before each
rehearsal, so FROM is the tag the shop really runs (S0.15, S9.6); joining the PC and staff devices;
the ACL (S2.21); `twes rehearse <rc>` (S9.6); `install.ps1 -Upgrade` and the 4G sign-in after the tag (S9.9, S9.10).
Elsewhere: **the monitor machine** (S2.23: a host, `scripts/monitor/new-monitor.sh`, `MONITOR_TOKEN`, the Telegram bot;
wanted in the first two weeks, since S2.19 and DoD17 wait for it); **the identity comparison** with the shop's owner and
staff (S7.12, any time before S9.0); escrow with `twes escrow`, and the W6 master key only if W6 rides this release (Q31);
the answers of § 12 questions 1 and 2 (the interim by 2026-12-05); the off-site bucket or the shop's Google Drive and the
pull copy on his machine (S2.13, S3.10); a fresh Windows PC and a second person (S9.7); the scan window (S9.8); marking
the S9.0 page; signing the tag; the TN 2027 values (S9.12); an agent TTL on the signing key for unattended nights.

## 8. Rollback-safety register, trimmed

Rule unchanged (`plan-draft.md` § 1.10): a new meaning lives in a new column or table read only by the new code; manual
rollback for 7 days after the update, a restore after. Members kept: fiscal guard trigger and CHECKs (S1.7), import run
on the worker (S1.10), W6 signature table (S2.17, only if the developer brings W6 into this release), fiscal-year numbering reset column (S6.9), inclusive tax basis behind
its flag (S6.4), dated preset revisions offered never applied (S6.2), FC#136 values by console command only (S2.16),
additive columns: test-company mark (S4.4), FC#262 confirmation (S5.4), import progress (S1.10), two profiles as data
(S6.10, no column meaning changed). Removed with their rows: units with conversion (S6.8, out). Each member's rollback-leg
test runs in S9.6.


## 9. Status (the live block of docs/plans/stable-release.plan.md, extended)

Rows S0.1-S0.15 are copied from the live Status with their state and evidence (read 2026-11-01 11:08); the rest are
added from `final/steps.tsv` as `todo`, S2.17 as `blocked` (parked, asked). Ids are the step ids the live block uses.
Regenerate with `final/build.py <final> docs/plans/stable-release.plan.md` before pasting, so a state changed since then
is carried.

<!-- progress-block v1 -->
| # | Step | Size | State | Evidence | Files |
|---|------|------|-------|----------|-------|
| S0.1 | Snapshot everything unshipped into refs/recovery (stable-start-20261101 59d21138; nb2-20261030, r32-next, nb1 kept) | S | done | - | - |
| S0.2 | Copy the 2026-10-25..11-01 rulings into SPEC § 7 (55 entries, in date order), stamped; supersede 2026-10-27 01:03, rescope FC#177/178; make gate-stamps OK | S | done | 2f140d410 | docs/SPEC.md |
| S0.3 | Land FC#264-266, 268, 269, 277 by cherry-pick (6 unique patches, all %G?=G), the RecordVersions exemption and the plan diff; ar.json 61,405 B of 61,440; gate green on tree 16737b58 | M | done | c564b7742 | api/** web/** docs/plans/** |
| S0.4 | Finish and land FC#276 (platform_setting live kind) from refs/recovery/nb2-20261030; applied clean, make check green, contracts 39 OK, sabotage of the stage caught | M | doing | - | api/src/** web/src/app/** web/e2e/** |
| S0.5 | Status-block truth across every plan and SPEC § 8 | M | todo | - | docs/** TODO.md |
| S0.6 | Remove landed worktrees and branches, keeping refs/recovery | S | todo | - | - |
| S0.7 | Settings texts part out of the main fr/en/ar files (ar has 35 B left) | M | todo | - | web/public/i18n/** web/src/app/settings/** |
| S0.8 | Release-evidence gates in tag-release.sh and additive-migrations.sh | M | todo | - | scripts/release/** scripts/gates/** |
| S0.9 | Flake and budget classes as gates (limiters, settled reads, test clock, docs run lines) | M | todo | - | api/tests/** scripts/gates/** |
| S0.10 | ASSUMED marking page: 304 picks published, artifact UqoJRxiEXufS3BeJ53GUdP db marks; read back before the tag | S | done | - | - |
| S0.11 | Values upgrade: new values filled from infra/onprem/values.defaults before compose config | M | todo | - | scripts/deploy/** infra/onprem/** |
| S0.12 | snapshot-gate refuses a non-main tree while main-first exists (landed alone); test 41 passed, check removed: 2 fail | S | doing | - | scripts/gate/** |
| S0.13 | StatefulServicesTest: every stateful service resets or is listed | M | todo | - | api/tests/** |
| S0.14 | Budget reserve measured and enforced | S | todo | - | web/angular.json scripts/gates/** |
| S0.15 | Baseline release proofs: update rehearsal and onprem-check legs with markers | M | todo | - | scripts/onprem/** scripts/release/** Makefile |
| S0.16 | Maintenance lane for patch tags | S | todo | - | scripts/release/tag-release.sh, scripts/onprem/twes, scripts/tests/twes.test.sh, scripts/release/tests/* |
| S0.17 | Start steps never abort the start | M | todo | - | infra/api/docker-entrypoint.sh, api/src/Tenancy/Infrastructure/Console/ConvergePlatformCommand.php, api/src/Shared/Infrastructure/Http/HealthController.php, api/tests/Functional/StartStepsTest.php |
| S0.E | P0 phase-end lens and legs | S | todo | - | - |
| S1.1 | Concurrency harness and make stress | M | todo | - | api/tests/Concurrency/Support/*, Makefile, api/phpunit.dist.xml |
| S1.2 | Stock check under the stock lock | M | todo | - | api/src/Module/Invoices/**, api/src/Module/DeliveryNotes/**, api/src/Module/Inventory/Application/**, api/tests/Concurrency/Stock* |
| S1.3 | Parallel issue on every numbered series, 409 not 500 | M | todo | - | api/tests/Concurrency/Numbering*, api/src/Shared/Infrastructure/ApiPlatform/**, api/src/Module/Customers/** |
| S1.4 | Double submits across tabs and keys | S | todo | - | api/tests/Concurrency/Submission*, api/src/Module/Invoices/** |
| S1.5 | Money and stock lock sites contested | M | todo | - | api/tests/Concurrency/** |
| S1.6 | Data checks for every unstated invariant | L | todo | - | api/src/Module/*/Infrastructure/DataHealth/*, api/src/Files/Infrastructure/DataHealth/*, api/tests/Functional/DataCheckTest.php, api/tests/Architecture/DataCheckCoverageTest.php |
| S1.7 | DB guard on issued fiscal rows | L | todo | - | api/migrations/Version2026110*.php, api/src/Tenancy/Application/Closing/RemoveClosedCompanies.php, api/src/Demo/**, api/src/DataFixtures/Scale/ScaleGenerator.php, api/tests/Integration/FiscalGuard*Test.php |
| S1.8 | Kill mid-write, orphan files, disk full, dependencies down | L | todo | - | scripts/stress/chaos.sh, compose.stress.yaml, compose*.yaml, api/src/Files/** |
| S1.9 | Clock: month grain, refusal with audited override, drift alert | M | todo | - | api/src/Tenancy/Domain/Model/NumberingSeries.php, api/src/**, scripts/onprem/twes, infra/postgres/backup/twes-backup, scripts/tests/twes.test.sh |
| S1.10 | Imports, exports and PDFs off the request | L | todo | - | api/src/ImportExport/**, api/src/Module/*/Infrastructure/Import/*, web/src/app/shared/import/**, web/e2e/import*.spec.ts, api/migrations/*, additive) |
| S1.11 | Load to the SLO, no soak | M | todo | - | scripts/stress/load.mjs, compose.stress.yaml, Makefile |
| S1.12 | Fuzz the import files | M | todo | - | api/tests/Fuzz/** |
| S1.13 | Restore fidelity and monthly shop verify | M | todo | - | scripts/backup/restore-drill.sh, infra/postgres/backup/twes-backup, infra/postgres/backup/crontab*, scripts/tests/backup-steps.test.sh |
| S1.14 | Fiscal XML schema validation in CI | M | todo | - | api/tests/**/CiiInvoiceSchemaTest.php, api/tests/**/TejDeclarationSchemaTest.php, scripts/fiscal/fetch-xsd.sh, .github/workflows/ci.yml |
| S1.15 | Remaining data-integrity defects | L | todo | - | api/src/Module/**, api/tests/** |
| S1.E | P1 phase-end lens and legs | S | todo | - | - |
| S2.1 | twes doctor --network | S | todo | - | scripts/onprem/twes, scripts/onprem/install.ps1, scripts/tests/twes.test.sh |
| S2.2 | Tailscale spike, ruling after the shop check (shop check) | M | todo | - | docs/SPEC.md |
| S2.2b | Q10: Tailscale client on Windows, cert handed to Caddy (shop check) | M | todo | - | scripts/onprem/install.ps1, scripts/onprem/twes, infra/powershell/**, scripts/tests/twes.test.sh |
| S2.3 | Host and origin values TAILNET_HOST, PUBLIC_HOST, ports | L | todo | - | compose.onprem.yaml, infra/onprem/Caddyfile, api/config/packages/framework.yaml, api/config/services.yaml, api/src/Legal/Application/SecurityTxt.php, api/src/Module/Scanning/**, scripts/onprem/twes, scripts/onprem/install.ps1, scripts/deploy/*.sh, scripts/gates/onprem-overlay.sh |
| S2.4 | Edge: LAN, public built and off, headers, limits, health trimmed | L | todo | - | infra/onprem/Caddyfile, infra/web/nginx.conf, api/src/Shared/Infrastructure/Http/HealthController.php, api/tests/Functional/HealthTest.php, scripts/onprem/onprem-check.sh |
| S2.4b | Tailnet site with its real certificate (shop check) | M | todo | - | infra/onprem/Caddyfile, scripts/onprem/onprem-check.sh |
| S2.5 | Platform and operator surfaces LAN and tailnet only | M | todo | - | infra/onprem/Caddyfile, infra/web/nginx.conf, api/config/packages/security.yaml, api/tests/Functional/PlatformReachTest.php |
| S2.6 | Windows firewall to the LAN | M | todo | - | scripts/onprem/install.ps1, scripts/onprem/twes, scripts/onprem/wsl-engine.sh, infra/powershell/** |
| S2.7 | Client address proved, trusted proxies narrowed | M | todo | - | scripts/onprem/onprem-check.sh, api/config/packages/framework.yaml, api/src/**, api/tests/Functional/AuthTest.php |
| S2.8 | Lockout keyed per account and address, MFA defaults | M | todo | - | api/src/Identity/**, api/src/Tenancy/Domain/Model/Company.php, api/tests/Functional/AuthTest.php |
| S2.9 | Demo refused at the API on a shop install | S | todo | - | api/src/Demo/**, compose.onprem.yaml, scripts/onprem/twes, api/tests/Functional/Demo*Test.php |
| S2.10 | Passkey RP id switch, off by default | M | todo | - | api/config/services.yaml, api/src/Identity/Infrastructure/Passkey/**, web/src/app/account/**, api/tests/Functional/Passkey*Test.php |
| S2.11 | twes host set, ports set, public on and off | M | todo | - | scripts/onprem/twes, scripts/tests/twes.test.sh, docs/START.md |
| S2.12 | Detection alerts and the security release channel | M | todo | - | scripts/onprem/twes, api/src/Installation/**, scripts/tests/twes.test.sh, scripts/release/tag-release.sh, scripts/release/tests/* |
| S2.13 | Off-site backups a compromised PC cannot destroy | M | todo | - | infra/postgres/backup/twes-backup, compose.backup-offsite.yaml, scripts/onprem/twes, scripts/tests/backup-steps.test.sh |
| S2.14 | Shop PC as a server | M | todo | - | scripts/onprem/install.ps1, infra/powershell/**, scripts/onprem/twes, compose.onprem.yaml |
| S2.16 | Security leftovers with a row | L | todo | - | api/src/Audit/**, api/src/Identity/**, api/src/Records/**, api/src/Module/**, api/src/Shared/Infrastructure/ErrorReporting/ClientErrorController.php, api/tests/** |
| S2.17 | W6 per-company signing key with escrowed master key (parked, asked) | L | blocked | - | api/src/Module/Invoices/**, api/src/Fiscal/**, api/migrations/* |
| S2.18 | IPv6 exposure closed | M | todo | - | compose.onprem.yaml, scripts/onprem/install.ps1, scripts/onprem/twes, scripts/gates/onprem-overlay.sh |
| S2.19 | Outside-in liveness heartbeat | M | todo | - | scripts/onprem/twes, infra/monitor/gatus.yaml, scripts/gates/monitor-config.sh, scripts/monitor/monitor-check.sh |
| S2.20 | Staff devices and sessions | M | todo | - | api/src/Identity/**, web/src/app/company/**, web/src/app/account/**, web/e2e/sessions.spec.ts, docs/RUNBOOK.md |
| S2.21 | Tailnet ACL and developer SSH | S | todo | - | infra/onprem/tailnet-policy.hujson, docs/START.md, scripts/onprem/twes |
| S2.22 | Host drift checks and install.ps1 -Upgrade | M | todo | - | scripts/onprem/install.ps1, infra/powershell/**, scripts/onprem/twes, scripts/tests/twes.test.sh |
| S2.23 | Monitor machine set up with the developer (developer) | S | todo | - | docs/START.md, infra/monitor/* |
| S2.E | P2 phase-end lens and legs | S | todo | - | - |
| S3.1 | twes export with manifest and sealed values | L | todo | - | scripts/onprem/twes, scripts/onprem/lib/export.sh, scripts/tests/twes.test.sh |
| S3.2 | twes import with version refusal and verification | L | todo | - | scripts/onprem/twes, scripts/onprem/lib/import.sh, infra/api/migrate.sh, scripts/tests/twes.test.sh |
| S3.3 | Move check and weekly onprem-check in CI | M | todo | - | scripts/onprem/move-check.sh, Makefile, .github/workflows/move-check.yml, .github/workflows/onprem-check.yml |
| S3.4 | Verifiable escrow | M | todo | - | scripts/onprem/twes, scripts/tests/twes.test.sh |
| S3.5 | Lost machine from backup automated | M | todo | - | scripts/onprem/twes, infra/postgres/backup/twes-backup, scripts/tests/twes.test.sh, docs/RUNBOOK.md |
| S3.6 | Recovery points, encrypted dump, yearly archive | M | todo | - | infra/postgres/backup/twes-backup, infra/postgres/backup/crontab*, compose.backup*.yaml, scripts/tests/backup-steps.test.sh |
| S3.7 | Ops leftovers FC#18, 75, 77, 78, 99, 126, 128 | L | todo | - | scripts/onprem/twes, compose*.yaml, scripts/gates/secrets-overlay.sh, .github/workflows/*, scripts/tests/twes.test.sh |
| S3.8 | Move docs and re-pointing checklist | S | todo | - | docs/RUNBOOK.md, docs/START.md |
| S3.9 | twes rehearse on the shop backup | M | todo | - | scripts/onprem/twes, scripts/onprem/lib/rehearse.sh, scripts/release/tag-release.sh, scripts/onprem/onprem-check.sh |
| S3.10 | Google Drive off-site via rclone and the developer pull copy | M | todo | - | infra/postgres/Dockerfile, infra/postgres/backup/twes-backup, compose.backup-offsite.yaml, scripts/backup/pull-drive-copy.sh, scripts/tests/backup-steps.test.sh, THIRD-PARTY-NOTICES.md |
| S3.E | P3 phase-end lens and legs | S | todo | - | - |
| S4.1 | app:fiscal:inventory with coverage test | M | todo | - | api/src/Fiscal/**, api/tests/Integration/FiscalInventoryCoverageTest.php, api/tests/Functional/FiscalInventoryTest.php |
| S4.2 | twes reset, installation scope | L | todo | - | scripts/onprem/twes, scripts/deploy/deploy.sh, Makefile, api/src/Tenancy/Infrastructure/Console/PlatformResetCommand.php, scripts/tests/twes.test.sh, scripts/onprem/onprem-check.sh |
| S4.3 | Company scope erasure and Tout effacer | L | todo | - | api/src/Erasure/**, api/src/Module/*/Infrastructure/Erasure/*, web/src/app/data-erasure/**, web/e2e/data-erasure.spec.ts, api/tests/Functional/DataErasureTest.php |
| S4.4 | Test-data scope with mark, backup and ack | M | todo | - | api/migrations/*, api/src/Tenancy/**, web/src/app/company/**, api/tests/Functional/TestCompanyWipeTest.php |
| S4.5 | make reset guarded | S | todo | - | Makefile, docs/RUNBOOK.md, docs/START.md, scripts/gates/tests/* |
| S4.6 | Tests issue through the use case, shortcut gated | S | todo | - | api/tests/Functional/DataErasureTest.php, scripts/gates/test-issue-shortcut.sh |
| S4.7 | Final archive offered before closed-company removal | M | todo | - | api/src/Tenancy/Application/Closing/*, api/src/Inbox/**, api/tests/Functional/ClosedCompanyRemovalTest.php |
| S4.E | P4 phase-end lens and legs, RC0 recorded | S | todo | - | docs/plans/stable-release.plan.md |
| S5.1 | Stale screen class | M | todo | - | web/src/app/**, api/src/**, scripts/gates/live-reload.sh, scripts/gates/effect-kinds.sh |
| S5.2 | Silent result class | M | todo | - | api/src/**, web/src/app/** |
| S5.3 | Refusal reasons onto the refusal contract | L | todo | - | api/src/**/Processor/*, api/src/**/Domain/Exception/*, web/src/app/**, scripts/gates/domain-refusals.sh, web/public/i18n/refusals/* |
| S5.4 | Missing action class | L | todo | - | api/src/**, web/src/app/**, api/migrations/*, additive) |
| S5.5 | Money and stock mistakes put right | L | todo | - | api/src/Module/Invoices/**, api/src/Module/Expenses/**, api/src/Module/Inventory/**, api/src/ImportExport/**, web/src/app/** |
| S5.6 | Unsaved work kept across a session end | M | todo | - | web/src/app/shared/form/**, web/src/app/shared/session/**, web/e2e/session-end-unsaved.spec.ts |
| S5.7 | One-canon rows on the screens used | L | todo | - | web/src/app/**, api/src/** |
| S5.8 | Invisible marks gate on web inputs | S | todo | - | scripts/gates/typed-codes.sh, web/src/app/shared/form/** |
| S5.9 | 200 percent text and reflow e2e | M | todo | - | web/e2e/reflow.spec.ts, web/src/styles.scss |
| S5.10 | Slow unit cases one page per case | M | todo | - | web/src/app/**/*.spec.ts, scripts/gates/one-page-per-case.sh |
| S5.11 | Correction flows and contract leftovers | L | todo | - | web/src/app/**, api/src/**, web/e2e/** |
| S5.13 | Half-built rows finished or hidden | M | todo | - | docs/SPEC.md, docs/plans/*.plan.md, web/src/app/** |
| S5.E | P5 phase-end lens and legs | S | todo | - | - |
| S6.1 | Default-change semantics | S | todo | - | api/src/Settings/**, api/tests/Architecture/SettingDefaultsChangedTest.php, docs/release-notes/* |
| S6.15 | R32 equivalence with flags at default | S | todo | - | api/tests/Integration/R32EquivalenceTest.php, docs/spec/pricing-vectors.json |
| S6.2 | Dated law changes reach existing companies | L | todo | - | api/src/Fiscal/**, api/src/Tenancy/Infrastructure/Console/ConvergePlatformCommand.php, api/config/fiscal/*.yaml, api/migrations/*, web/src/app/fiscal/** |
| S6.4 | taxBasis wired, rounding strategies | M | todo | - | api/src/Module/*/Domain/**Totals.php, api/src/Shared/Domain/Service/DocumentCalculator.php, api/src/Fiscal/**, docs/spec/pricing-vectors.json |
| S6.6 | Currencies as data | M | todo | - | api/config/currencies.json, api/src/Shared/Domain/Service/AmountInWords.php, api/tests/Unit/AmountInWordsTest.php |
| S6.7 | Business caps as settings | M | todo | - | api/src/**, api/config/services.yaml, scripts/gates/list-limits.sh |
| S6.9 | Fiscal year, walk-in customer, FR legal identity | M | todo | - | api/src/Tenancy/**, api/src/Module/Reports/**, api/config/fiscal/FR.yaml, docs/fiscal/FR.md, api/templates/pdf/*, api/migrations/*, additive) |
| S6.10 | Two business profiles as data | M | todo | - | api/config/profiles/*.yaml, api/src/ModuleRegistry/**, api/src/FirstSteps/**, web/src/app/company/** |
| S6.12 | Stock-loss VAT effect said | S | todo | - | api/src/Module/Inventory/**, web/src/app/inventory/** |
| S6.E | P6 phase-end lens and legs | S | todo | - | - |
| S7.1 | Renewed design system and token gate | L | todo | - | web/src/app/shared/theme/**, web/src/app/**/*.html, web/src/tailwind.css, web/src/styles.scss, scripts/gates/design-tokens.sh |
| S7.2 | Empty states with their action | M | todo | - | web/src/app/shared/list/**, web/src/app/**/*-page.ts, web/public/i18n/list/* |
| S7.3 | Phone list cards | M | todo | - | web/src/app/shared/list/**, web/src/app/**, web/e2e/phone-lists.spec.ts |
| S7.4 | Wide screens and sticky summary | L | todo | - | web/src/app/invoices/**, web/src/app/quotes/**, web/src/app/delivery-notes/**, web/src/app/purchases/**, web/e2e/list-fit.spec.ts |
| S7.5 | Home structure and KPI tile | M | todo | - | web/src/app/*/*-nav.ts, web/src/app/shared/ui/kpi-tile.ts, web/src/app/first-steps/**, api/src/Module/*/Infrastructure/Home/* |
| S7.6 | Text size per device, calme and vif per person | M | todo | - | api/src/Settings/Application/PresentationSettings.php, web/src/app/shared/theme/**, web/src/app/shared/settings/** |
| S7.7 | Dark mode depth | M | todo | - | web/src/styles.scss, web/src/app/shared/theme/** |
| S7.9 | Small flaws and canon | L | todo | - | web/src/app/**, scripts/gates/* |
| S7.11 | Client performance trace | S | todo | - | web/e2e/perf-trace.spec.ts |
| L1 | Lively: area colours and tokens | M | todo | - | web/src/app/shared/theme/**, web/src/app/**/*.routes.ts, scripts/gates/areas-declared.sh, web/src/styles.scss |
| L2 | Lively: illustrations | M | todo | - | web/src/app/shared/illustrations/**, web/src/app/shared/list/** |
| L3 | Lively: home Aujourd'hui | L | todo | - | api/src/Module/Reports/**, web/src/app/home/**, web/public/i18n/home/* |
| L4 | Lively: list cues | M | todo | - | web/src/app/shared/list/**, api/src/Module/Products/**, web/e2e/list-fit.spec.ts |
| L5 | Lively: motion and animations setting | M | todo | - | web/src/styles.scss, web/src/app/shared/theme/**, web/src/app/app.config.ts |
| L6 | Lively: phone swipe cards | M | todo | - | web/src/app/shared/list/swipe*.ts, web/e2e/swipe.spec.ts |
| S7.12 | Identity directions compared with the owner and staff (developer) | S | todo | - | - |
| S7.E | P7 phase-end lens and legs | S | todo | - | - |
| S8.1 | docs/CONFIGURATION.md hierarchy and gate | L | todo | - | docs/CONFIGURATION.md, api/src/Settings/Infrastructure/Console/DumpSettingsCommand.php, scripts/gates/config-documented.sh, infra/onprem/values.defaults |
| S8.2 | Tailscale doc | S | todo | - | docs/START.md, docs/RUNBOOK.md |
| S8.3 | Public path doc | S | todo | - | docs/START.md, docs/RUNBOOK.md |
| S8.4 | RUNBOOK procedures tried or untried | M | todo | - | docs/RUNBOOK.md |
| S8.E | P8 phase-end lens | S | todo | - | - |
| S9.0 | QA page of ASSUMED picks marked before the tag | S | todo | - | - |
| S9.1 | Freeze | S | todo | - | docs/plans/stable-release.plan.md |
| S9.2 | Full gate and CI on the freeze SHA | M | todo | - | - |
| S9.3 | Panel round 1 and workflow hunt | M | todo | - | - |
| S9.4 | Panel fixes until a clean round | L | todo | - | - |
| S9.5 | RC, stress and load | M | todo | - | - |
| S9.6 | Update rehearsal on the shop's real data with rollback leg, twes rehearse | M | todo | - | - |
| S9.7 | Move to a fresh Windows PC and human restore drill | M | todo | - | docs/RUNBOOK.md, TODO.md |
| S9.8 | Pre-tag external scan | M | todo | - | - |
| S9.9 | Signed tag and shop update | S | todo | - | - |
| S9.10 | Post-tag acceptance at the shop | M | todo | - | - |
| S9.11 | Alarm 2026-12-10 | S | todo | - | - |
| S9.12 | Interim TN 2027 patch if no tag by 2026-12-15 (option asked) | M | todo | - | api/config/fiscal/TN.yaml, docs/fiscal/TN.md |
<!-- /progress-block -->

## 10. Effort, critical path, calendar [Speculative throughout, except where a line says Verified]

**Unit.** Lane-days at 24/7, S = 0.5, M = 1.5, L = 4 (the draft's unit), lively rows at lively.md § 9's own days, plus
0.2 lane-day of integrated-e2e waiting on each B row an e2e accepts (§ 1). The unit agrees with the two recent estimates
the developer accepted (lively 9 days, Google Drive 1-1.5 days at 24/7) [Verified: the plan's 21:14 and 10:01 entries
and lively.md § 9], but none was measured against finished rows. Measured cadence: 363 `feat:`/`fix:` commits on master
from 2026-10-17 to 2026-10-31, about 24 a day over two or three lanes [Verified at revision 1: `git log
--since=2026-10-17 | grep -cE '(feat|fix)'`]; a plan step is several commits, so the range runs the unit from 0.5x to 1.4x.

**What revision 2 changed in the effort** [Verified: `final/effort.json` against `final.pre-attack/effort.json`]: +2
rows (S2.23 monitor, S7.12 identity: 1.0), S2.17 parked (−4.0, kept aside), larger rows S2.12 (+0.5, mail budget and
Q24), S3.6 (+0.5, Q11), S3.10 (+0.5, restore from Drive), S4.4 (+0.5, mark as test), S8.1 (+0.5, values and verbs),
integrated e2e on 9 B rows (+1.8); hot files retagged to B1 (S2.7, S2.9, S2.21: B1 81.0 → 85.0), S5.13 and S6.12 moved
from the hunter to B. Net 228.75 → **230.05 lane-days in 135 active steps**, **227.05 left** after the four done rows
(S0.1, S0.2, S0.3, S0.10); S2.17 adds 4.0 if the developer brings W6 in.

| Phase | Steps | Lane-days | B1 hot (main session only) | B either builder | H hunter | Left |
|---|---|---|---|---|---|---|
| P0 land, bookkeeping, release safety | 18 | 19.2 | 10.0 | 3.7 | 5.5 | 16.2 |
| P1 uncorruptable core | 16 | 34.5 | 11.0 | 15.5 | 8.0 | 34.5 |
| P2 safe outside access, public path off (S2.17 parked) | 24 | 39.0 | 28.0 | 8.5 | 2.5 | 39.0 |
| P3 move to another PC (+ Google Drive) | 11 | 23.0 | 20.5 | 0 | 2.5 | 23.0 |
| P4 wipe, three scopes | 8 | 14.5 | 4.5 | 9.0 | 1.0 | 14.5 |
| P5 known bugs on the screens used | 13 | 30.2 | 0 | 26.2 | 4.0 | 30.2 |
| P6 core configuration, two profiles | 10 | 13.9 | 0 | 13.4 | 0.5 | 13.9 |
| P7 design system + lively layer (8.25 d) + identity | 17 | 30.25 | 0 | 28.75 | 1.5 | 30.25 |
| P8 docs | 5 | 7.5 | 0 | 4.5 | 3.0 | 7.5 |
| P9 freeze to tag, dated guards | 13 | 18.0 | 11.0 | 0 | 7.0 | 18.0 |
| **Total** | **135** | **230.05** | **85.0** | **109.55** | **35.5** | **227.05** |

[Verified: `final/effort.json`, computed by `final/build.py` from `final/steps.tsv`; the sizes themselves are
Speculative.]

**Calendar model** (`build.py` `simulate`, revision 2): list scheduling 24/7 from 2026-11-01 12:00, done rows finished,
one row at a time per lane, a row starts when its dependencies are done; B1 takes hot rows first and helps with `B` rows
when idle; B2 takes `B` rows; H takes `H` rows. New in revision 2: **path-set locks** (a row never overlaps a running row
sharing a lock), **one machine-wide heavy lock** (each heavy row's last `heavy` days, and each B row's integrated e2e,
never overlap another heavy window), the two **developer rows** (S2.23, S7.12) start no earlier than his day (7 / 10 / 14
/ 30 by scenario), and his own time is added to S9.0 (marking the page), S9.6 and S9.7. Kept: the three shop-gated rows
wait for the shop check; at least 7 days from S9.5 to the tag; a tag falling in 2026-12-20..2027-01-10 moves to
2027-01-11. Gates stay inside B1's 0.7 speed: about 45-50 integrated batches, 15-55 h of serial gate time in all.

| Scenario | Unit x | Lane speeds B1/B2/H | Shop check / developer by day | P2 end | RC0 (P4 end) | Freeze | RC | **Tag** | S6.2 on master |
|---|---|---|---|---|---|---|---|---|---|
| optimistic (recent commit cadence holds) | 0.5 | 0.8/1.0/0.9 | 4 / 7 | 2026-12-03 | 2026-12-19 | 2026-12-28 | 2027-01-03 | **2027-01-11** (blackout end) | 2026-11-11 |
| middle | 0.75 | 0.75/0.95/0.85 | 5 / 10 | 2026-12-21 | 2027-01-15 | 2027-01-31 | 2027-02-08 | **2027-02-16** | 2026-11-17 |
| draft unit | 1.0 | 0.7/0.9/0.8 | 7 / 14 | 2027-01-12 | 2027-02-16 | 2027-03-10 | 2027-03-22 | **2027-03-30** | 2026-11-23 |
| draft unit, W6 brought in | 1.0 | 0.7/0.9/0.8 | 7 / 14 | 2027-01-12 | 2027-02-16 | 2027-03-14 | 2027-03-26 | **2027-04-02** | 2026-11-23 |
| pessimistic | 1.4 | 0.6/0.8/0.7 | 14 / 30 | 2027-03-05 | 2027-05-02 | 2027-06-08 | 2027-06-28 | **2027-07-08** | 2026-12-12 |

[Verified: simulation output in `final/effort.json`; Speculative: its inputs.]

Range: **earliest tag 2027-01-11** (the optimistic RC lands 2027-01-03, inside the blackout); **likely 2027-02-16 to
2027-03-30**; worst 2027-07-08 (was 2027-06-29). The locks and the heavy lock did not move the middle and draft-unit tags:
the path they serialise is off B1's chain, and B1 is still busy 135 of the 149 days of the draft unit. In every scenario
the 2026-12-15 interim patch fires.

**Lower bound, not a scenario** (critic finding 21). The model still leaves out: the developer's answer times (§ 12),
the time a gate under the heavy lock makes a hunter run wait (the lock is modelled between heavy windows only, not against
B1's gates, which sit inside B1's speed), rebase conflicts on the exempt docs and texts files, red gates beyond the third
assumed, and the identity comparison's own date (not on the path). Each can only delay the tag, so every date above is
the earliest that scenario allows.

**Critical path** (the draft unit): the hot-file lane B1. 85 lane-days only the main session may do, at 0.7, is about
121 days on its own, and it is busy 135 of the 149 days [Verified: simulation output; Speculative: its inputs]. The
chain: S0.4/S0.11/S0.12/S0.15/S0.16/S0.17 → S2.1 → S1.7 → S1.9 → S2.3 → S2.4 → S2.6 → S2.7/S2.9 (retagged) → S2.11 → S1.8 →
S1.13 → S2.2b → S2.4b (shop check) → S2.5 … S2.22 → S3.1 → S3.2 → S3.4 … S3.10 → S4.2 → S4.5 → (S9.12 interim) → S9.1 →
S9.2 → S9.4 → S9.5 → S9.6 (the developer at the shop) → 7-day floor → S9.9. The hunter is the slack lane (44 of 149 days
busy, 2.2 of them the builders' integrated e2e).

Levers that shorten it without dropping anything (21:07 « nothing sacrificed »):
1. Split the hot files between owners per path set (twes and twes-backup to B1, compose/Caddy/onprem-check to B2 while
   no concurrent row shares a path): it moves P2's end from 2027-01-12 to 2026-12-31 and RC0 three weeks earlier, but
   the greedy order then tags later (2027-04-08) [Verified: scenario `likely_split_hot`]; worth it only with a hand order.
2. Give the hunter the test-only halves of B rows (concurrency tests, data-check fixtures, e2e): about 10-15 lane-days
   off the builders [Speculative].
3. Fewer, larger batches per gate once a phase's rows are independent: the gate count, not lane-days, is the floor.

**Against the earlier ~3 weeks** [Unverified: the figure comes from the task brief; it is in no file under var/claude or
the plan]: three weeks of three lanes is about 63 lane-days, against 230 here; the trim kept ~92 % of the draft's 249
lane-days; 85 lane-days sit on files only one lane may touch; P9 has wall-clock floors (panel rounds, the 7-day rule,
24 h of monitor, the developer's shop day and fresh PC); and the blackout turns any RC after 2026-12-13 into a tag on
2027-01-11 at the earliest. Three weeks matches only P0-P2 at the optimistic unit (P2 ends 2026-12-03 there).

## 11. Top risks

1. **The hot-file lane is the release.** One owner for `twes`, compose, Caddy and the backup script makes B1 the
   bottleneck at every unit; any red on it stalls P2-P4. Mitigation: lever 1 with a hand order, S0.15 legs per phase,
   the heavy lock so a red is never a load artefact.
2. **The TN 2027 finance law vs the blackout.** Every scenario fires the 2026-12-15 interim patch; it needs the
   developer's pick of what it carries by 2026-12-05 (§ 6, § 12), S0.16, and the law's values, an outside fact voted in
   December. Mitigation: S6.2 is the first B row after P0; S9.11's alarm on 2026-12-10.
3. **The shop runs R32 for months.** With the tag in 2027, the six landed fixes and FC#276 (and FC#279, the 504 on a
   large import) wait at the shop unless the developer lets the interim carry them (§ 12 question 1).
4. **The shop check or the monitor is late** (Topnet router, CGNAT, Tailscale blocked; no monitor host): S2.2/S2.2b/S2.4b
   or S2.19 wait, DoD11 or DoD17 cannot pass. Mitigation: the developer runs the netcheck and sets up the monitor in the
   first two weeks; the rest proceeds.
5. **The DB fiscal guard and the money flags on the shop's real data** (S1.7, S6.2, S6.4): a CHECK the shop's history
   breaks, or a total that moves. Mitigation: CHECKs `NOT VALID` until `twes rehearse` proves the rows, R32 equivalence
   (S6.15), the update rehearsal's rollback leg on the real files.
6. **Budgets and machine load**: the first page is near 998 kB of 1 MB [Unverified: memory 2026-10-12, no build run]
   and Arabic had 35 B of texts left after S0.3 [Verified: live Status S0.3, 61,405 of 61,440 B]; the lively layer adds
   about 4.7 KB raw to the first page; parallel branches each fitting the budget can exceed it merged. Mitigation: S0.7
   and S0.14 first, the merged-tree budget check by B1 before every gate, `light-dark()`, lazy chunks, the heavy lock.

## 12. For the developer to decide

**Before or early in the build** (the answer changes work that is scheduled):

1. **The interim patch** (critic findings 3 and 4), answer by **2026-12-05**: the 20:40 refusal of a patch before the
   stable tag stands until he changes it, but it was given when the tag looked about three weeks away and § 10 now puts
   it between 2027-01-11 and 2027-03-30 (worst 2027-07-08). Options: (i) keep 20:40: the interim, if it fires, carries
   only the 2027 values; (ii) the interim also carries the seven built fixes (already on master, signed, gated), which
   reach the shop in December instead of 2027 — recommended; (iii) an earlier patch now with the seven fixes. And what
   reaches the shop's own company (§ 6): (a) S6.2's offer behind its flag, (b) a one-off console step after a labelled
   backup — recommended, (c) the owner by hand, told by a banner.
2. **W6 per-company signing (S2.17)** (finding 2): does it ride this release (Q31 a's key, a migration, a key ceremony
   with him, 4 lane-days, the tag about three days later in the draft unit), or the next one, per 20:55's « threat-model
   items outside access does not need »? Recommended: the next release (signing issued documents is not an access need,
   and it is a one-way door on fiscal records); parked until he says.
3. **The monitor machine** (finding 10): when he sets it up (S2.23); S2.19 and DoD17 wait for it. Wanted in the first two
   weeks.
4. **The identity comparison** (finding 9): when the 2-3 directions are shown to the owner and staff (S7.12). Nothing
   waits for it in this release.

**On the S9.0 page, before the freeze** (picks the code rests on):

- The `[ASSUMED verdict]` rows of § 0: S1.5 trimmed to money/stock sites; S1.15, S5.7, S5.11 in; S6.3, S6.5, S6.8,
  S6.11, S6.13, S6.14 out.
- Q22's 1086 px list width under S7.4 (finding 16), the 10:14 L4 swipe scope, D3's mirrored axis read by an Arabic
  reader, and the revision 2 picks of § 13 (migrations and `services.yaml` off the hot list; the docs and texts files
  exempt from path locks; e2e by the hunter).
- Whether to apply lever 1 (hot files split between two owners by path set).
- The TN 2027 values for S9.12, once voted.

**What ships against the original words** (finding 22; consistent with 20:55 and 23:12, said so the page does not read
as complete): « configuration for any business or fiscal regime » ships as two profiles with no fiscal-regime choice
inside them; the country pack (S6.5), editable presets (S6.3), the « everything parametrized » hunt (S6.13) and the
business hits (S6.14) are out. « Design renewed » ships as the renewed system plus the lively layer; the full new
identity is chosen in this release (S7.12) and built in the next.

## 13. Critic answers (`plan-final-attack.md`, 23 findings)

Rule used: a finding is applied when it is right; rejected, in whole or in part, only when it contradicts an AGREED
entry, rests on a claim this revision can disprove, or asks for something that cannot be produced honestly. Each answer
names the rows it changed in `final/steps.tsv` (edits in `final/apply_attack.py`).

| # | Sev | Verdict | What was done |
|---|---|---|---|
| 1 | P0 | Applied | § 9 now carries the live Status by id (S0.1-S0.3, S0.10 done with their evidence; S0.4, S0.12 doing), adds the other rows as `todo` and S2.17 as `blocked`; `build.py` merges it on every run and refuses a live row missing from the steps; the files tokenizer no longer splits inside `{…}`; § 3 is marked history (S0.3 done at c564b7742); the header no longer waits for the 20:33 answer (10:14 gave it). |
| 2 | P1 | Applied | S2.17 parked, not picked (one-way door); its 4 lane-days shown as the « W6 brought in » scenario; the question in § 12 with a recommendation; the rollback-register member made conditional; § 7's master-key action made conditional. |
| 3 | P1 | Applied as a question | 20:40 is AGREED and is not changed here; the re-ask with the 2027 calendar is § 12 question 1, with the option of the seven fixes riding the interim; risk 3 in § 11. |
| 4 | P1 | Applied | S9.12 parked on its option (`[OPTION ASKED]`), acceptance written per option (a, b, c), answer date 2026-12-05 in § 6 and § 12. |
| 5 | P1 | Applied in part | S2.7, S2.9, S2.21 retagged B1; S2.10's compose plumbing moved into S2.3 (with the TWES_ACCESS signal), so S2.10 stays B; S1.10 and S6.9 list their migrations. **Rejected in part**: retagging the migration rows (S2.17, S4.4, S5.4, S6.2) and the `services.yaml` rows (S6.7, S2.10) to B1 — a migration is a new uniquely named file that no two branches edit, already guarded by `additive-migrations.sh` and the integration gate, and `services.yaml` takes appended parameters, so both leave the hot list (migrations) or get a path lock (`services.yaml`) instead of loading the critical lane; S1.11 stays H, its `compose.stress.yaml` under the « stress » lock shared with S1.1 and S1.8. Simulation rerun. |
| 6 | P1 | Applied in part | Path-set locks in the `lock` column, modelled in `build.py`; S5.3 runs alone against the six processor rows; `styles.scss`, `DataErasureTest.php`, stress overlay, `services.yaml` locked; SPEC § 7 written by the main session only, in clock order. **Rejected in part**: locks on `docs/START.md`, `docs/RUNBOOK.md` and the main `fr/en/ar.json` — eleven doc rows and every text-adding row would serialise for conflicts that are textual and per-section; B1 resolves them at rebase, and the texts budget is checked on the merged tree before each gate, which is where the attack's overflow case appears. |
| 7 | P1 | Applied | Integrated e2e of B rows run by the hunter on the main tree under the heavy lock, + 0.2 lane-day of waiting on each of the 9 B rows an e2e accepts; the hunter's share reported (2.2 days, draft unit). |
| 8 | P1 | Applied | One machine-wide heavy lock (§ 1) taken by gates, onprem/rehearsal legs, load, chaos, stress, fuzz, perf, ZAP and integrated e2e; legs from `git worktree add <tmp> <sha>`; modelled approximately in `build.py` (heavy windows never overlap); its interaction with B1's gates is not modelled and is named under « lower bound ». |
| 9 | P1 | Applied | New row S7.12 (H, developer-gated): the directions presented, compared with the owner and staff, the choice in SPEC § 7 and on S9.0; § 7 and § 12 list the developer's part. |
| 10 | P1 | Applied | New row S2.23 (H, developer-gated): the monitor machine set up with him; S2.19 depends on it; § 7, § 11 and § 12 name it. Its « Needs input » line goes into the live plan when § 9 is pasted. |
| 11 | P2 | Applied | The mail budget (K4a) moved into S2.12 (acceptance: a reset flood no longer stops an invoice mail); the « mail cannot leave » alert (K4b) into S2.19 through Telegram; § 0's S2.15 line says so. |
| 12 | P2 | Applied | FC#113 into S5.11; FC#40 listed as moved under DoD0 (§ 2) and in § 0. |
| 13 | P2 | Applied | S2.12's acceptance tests Q24 a (the security mark written by `tag-release.sh`, applied at the next tick outside the window, the bypass sabotaged); its files name `tag-release.sh` (S2.12 is B1). |
| 14 | P2 | Applied | S3.6's acceptance tests Q11 a (the yearly archive's own 10-year retention, a refused prune, the USB or second-disk copy in `twes status`). |
| 15 | P2 | Applied | S2.8 reads `TWES_ACCESS` (lan, tailnet, public) plumbed by S2.3, with a functional test per state; S2.8 now depends on S2.3. |
| 16 | P2 | Applied | S1.7 cites 20:55 « DB triggers on issued invoices », S6.1 cites 20:55 « default semantics »; S7.4's 1086 px width is labelled an unratified pick and put on S9.0. |
| 17 | P2 | Applied | S9.0 also lists L4 (10:14), D3's Arabic reading, Q22, the interim option if unanswered and the identity choice (§ 6 and the S9.0 row). |
| 18 | P2 | Applied | S4.3: the typed company name and an entry in the operator's trail; S4.2: the reset's record in the kept-aside export and a host log line; S4.4: an operator « mark as test » with the typed name only while nothing is issued, a company with issued test documents going through S4.3's archive path (so the test scope never becomes a way round the fiscal guard). |
| 19 | P2 | Applied | S8.1 depends on S2.E, S3.E, S4.E and S6.E; `config-documented.sh` also reads `values.defaults`, the new-instance prompts and the `twes` verbs. |
| 20 | P2 | Applied | S3.10 gains a restore from the stand-in rclone remote (and the pulled copy) onto a fresh install and depends on S3.5; S3.4's escrow bundle and the export manifest carry the rclone config. |
| 21 | P2 | Applied | Simulation rerun after 5-8; § 10 labels every date a lower bound and lists what is still not modelled. |
| 22 | P3 | Applied | § 12 « What ships against the original words ». |
| 23 | P3 | Applied | S5.13 and S6.12 moved to B; S1.11 measures argon2id under the sign-in flood (A5); S2.4b keeps the socket alive through 15 idle tailnet minutes (K3g); S2.3 checks no customer mail carries an app link (C6); FROM is read from `twes status` at the shop (S9.6, § 6, § 7). |

**Rejected findings, in one line each**: finding 5's retag of migration and `services.yaml` rows to B1 (new files with
unique names already guarded by the additive-migrations gate; a path lock on `services.yaml` costs less than loading
the critical lane); finding 6's locks on `docs/START.md`, `docs/RUNBOOK.md` and the main `fr/en/ar.json` (per-section
textual conflicts resolved at rebase; the budget is checked on the merged tree, which a per-branch lock would not do).
Nothing else was rejected: findings 3 and 4 are answered as questions because the decision is the developer's.
