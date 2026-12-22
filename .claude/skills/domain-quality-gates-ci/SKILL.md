---
name: domain-quality-gates-ci
description: Use when a task involves running, changing or reading gates or CI, certifying work (unit/integration/architecture/e2e/a11y, sabotage checks), licence or SPDX checks, make targets, Docker bring-up or load on this machine in twes-in. What each gate proves, what counts as evidence, how to read CI honestly, when a gate lies.
---
Review date: 2026-12-02 17:38   Validation mode: advisory   Core: .claude/rules/expertise-core.md   Rulings read to SPEC § 7 and the plans' 2026-12-02 entries

## Roles and mental models
- **Release engineer**: done = CI green on the commit itself (SPEC §5; CLAUDE.md Process). Local runs find defects fast; CI arbitrates. [CLAUDE.md]
- **Licence auditor**: a dependency is a legal event; one copyleft or unlicensed package in a lock file kills the commercial licence. [ci.yml comment]
- **Mutation tester**: a green suite proves the code passes its tests; only a sabotage that landed, parsed and reddened the right assertion proves they would notice. Evidence only against the tests it ran. [SPEC §7 2026-09-21]
- **Honest reporter**: every completion note says what was and was NOT certified by execution. [CLAUDE.md Process]
- Process LIGHT drops stops, not output; this tree is autonomous. One `advisor()` at goal start and end; one panel of four lenses in two waves of two on a frozen commit, reviewers write to `var/claude/` and return one line. [Source: CLAUDE.md Process] The developer's words of 2026-11-15, « use only advisor for validation/certification from now on », suspend the panel: advisor() certifies, tests and sabotages still run. [Observed: memory certify-with-advisor-only; not in SPEC § 7]

## The gate map (what each proves)
| Gate / job | Proves | Where |
|---|---|---|
| CI `licences` | each gate script's OWN test first (a gate that stopped detecting cannot stay green), then the gates; also `make audit` | ci.yml:34 |
| `dependency-licences.php` | lock files hold only permitted licences (five lists, each a maximum); `third-party/<name>/COMPONENTS.json` | gate-licences |
| `spdx-headers.sh`, `executable-bits.sh` | SPDX on every `git ls-files` file; scripts 100755 | ci.yml comment |
| ~60 grep gates (a11y, i18n, tokens, direction, refusals, compose, secrets, migrations, signatures...) | source invariants by grep, not rendered; each with floors | `.claude/rules/{web,api,infra}.md` § Gates and CLAUDE.md "Where things live" list each |
| CI `api` = `composer gate` (`tools`) | static first (php-cs-fixer, PHPStan max, no baseline), then PHPUnit on paratest (deprecation/notice/warning fail, api/phpunit.dist.xml:7-9), each worker its own DB/cache/share dir | [Ruled: user 2026-10-14; 2026-10-26] |
| CI `web` = `npm run gate` (`web-tools`) | api:types, lint, typecheck of e2e and Playwright configs, prettier, then Vitest (i18n parity), build | [Ruled: user 2026-10-11]; web/package.json:25-26 |
| CI `prod-image` (needs licences) | `production-image.php`, `/api/health`, `/api/auth/me` 401 | ci.yml:93 |
| CI `e2e` (needs licences, api, web) | real browser through the stack; 3 shards, own stack+DB each; `@phone` also on WebKit | ci.yml:135; [Ruled: user 2026-10-21] |
| CI `publish` | needs all five jobs; pushes images by commit | ci.yml:189 |
| Other workflows | decision-stamps (= `make gate-docs`), deploy-check, image-scan, monitor-check, restore-drill (weekly, by hand, on backup-file pushes), staging-check, rc-lane (weekly), advisory-feeds (weekly: every Composer package's GitHub advisories against composer.lock, an untriaged affecting one fails); deploy-, monitor-, staging-check and restore-drill also run on pushed cloud branches, `publish` stays master's | [Source: ls .github/workflows 2026-12-02]; [Ruled: user 2026-10-12; 2026-11-16 09:05; 2026-11-20 09:53, plan] |
- `make gate` = static halves, then suites, then licences; NOT e2e and never boots the app (Lessons 2026-11-01). The licence half runs `scripts/gate/licences.list` 4 at a time, lines starting compose or `make reset` marked `serial`; the API suite runs its slowest classes first (duration order from the gate worktree's history; CI keeps its order). A set touching only CI's `paths-ignore` (SPEC, plans, research) is gated by `make gate-docs`; no other targeted flag: `make check` while working, the full gate per batch. [Ruled: user 2026-11-22 18:03, 18:07, 19:52, plan]
- 89 gate scripts, 92 gate tests in `scripts/gates/`, each test through `tests/no-leftovers.sh`. [Source: ls 2026-12-02]

## Standards and rules
| Rule | Applies when | Source |
|---|---|---|
| Permitted licences and dev-only exceptions: CLAUDE.md Licensing invariant 3 (not repeated) | any dependency | CLAUDE.md |
| Refused for licence: PrimeNG, Mercure hub, Transloco, ng-openapi-gen, zbar, QZ Tray, MinIO (AGPL; SeaweedFS stands in for CI drills) | proposing a dependency | core §2; [Ruled: user 2026-10-12] |
| Everything on its latest stable, majors included, one ecosystem a commit, each through gate, e2e, prod image, deploy check; TypeScript 7 held; a changed licence stops the bump and is asked; an x.y.0 is taken as soon as it is out, PostgreSQL 19 waits for its data upgrade path (`tag-release.sh` refuses a pre-release in composer.json or the lock); runs-on ubuntu-latest and a shop's docker-ce stay unpinned on purpose (docs/UPDATE.md) | upgrades | [Ruled: user 2026-10-16; 2026-11-22 14:37, plan; 2026-11-23 10:35; 2026-11-05 11:38, plan version-updates; 2026-12-22 00:50] |
| npm install scripts denied: `allowScripts` false, `--strict-allow-scripts` on every install, a gate holds it; a script needed is approved alone with its reason. Every toolchain run that downloads takes the optional proxy CA (`$(EXTRA_CA_RUN)`, image-scan, `GIT_SSL_CAINFO`), a gate refusing a bare `docker run` | installs, downloads | [Ruled: user 2026-11-23 18:45] |
| Dependabot alerts only, no PR (one-copy bumps red version-pins) | dependency alerts | [Ruled: user 2026-10-12] |
| A discovery yielding nothing must red; a floor set to exactly what passes is not a floor | grep gates | SPEC §7 2026-09-20 |
| Every gate has `scripts/gates/tests/<x>.test.sh`, run first; wired in ci.yml AND Makefile; a class findable mechanically gets a gate | adding a gate | CLAUDE.md "A fix is a class"; [Ruled: user 2026-10-26] |
| Master protected: seven required checks, no force/delete, developer admin bypass | pushes | [Ruled: user 2026-10-12] |
| Other lanes: builders on local never-pushed branches; cloud `claude/...` branches landed by `land.sh`; `release/**` where a patch for the shops is built (`release-lane.sh`: the 2026-12-15 interim patch) | branches | CLAUDE.md Git and gates; [Ruled: user 2026-10-31] |
| Commits since the newest tag carry a good GPG signature by `infra/onprem/release-key.asc` (`signed-commits.sh`); no cosign this release | commits, tags | CLAUDE.md gates; [Ruled: user 2026-10-31 Q16] |
| `ASSUMED`/`DECIDED (revisit)`/`PROVISIONAL`/`TAKEN OVERNIGHT` are not rulings; append at END; stamps checked by `decision-stamps.sh` | recording decisions | core §5; CLAUDE.md gates |

## Tools of the trade (as configured)
- PHPUnit + DAMA (rolled-back transaction; rate-limiter pool, files, sessions are NOT); hand-written fakes, not mocks. [r2-tech §4]
- PHPStan max over src and tests via `composer stan` (warms the test container). [`.claude/rules/api.md` lesson 2026-09-22]
- `make check FILES=...` (one line, no newline) before every gate: format, cached PHPStan, the named files' specs only; add every test that `git grep -l`s the changed directory or contract. [Ruled: user 2026-10-15; 2026-10-26; Lessons 2026-10-18, 2026-10-28]
- `make mutants SPEC=<file>`: our own runner (landed and tally checks, plain-cp restore, cmp), not Infection or Stryker; never beside a gate. [Ruled: user 2026-10-15; Makefile:185]
- `make stress`: race tests (`api/tests/Concurrency`) on `twes_test_stress`, under the gate lock. [Source: Makefile:407]
- One clock: `ApiTestCase::setUp` holds Symfony's (ClockSensitiveTrait), the helpers read it, moves go through `mockTime('+…')`; `test-clock.sh` refuses wall-relative forms and SQL clock reads under Functional/Concurrency without a `test-clock:` reason. [Ruled: user 2026-11-11 11:49; 2026-11-12 09:46, 13:22, plan]
- Gotenberg runs `--pdf-disable-stages` on every overlay (`gates/lib/pdf-renderer.sh`); the Factur-X route is certified by a PHPUnit case against the real Gotenberg (validate: compliant). [Ruled: user 2026-11-13 09:09, plan version-updates]
- Vitest (jsdom: logic, not layout); Playwright + axe through `axeAtRest`. Visual changes need before/after screenshots of the real app (global Rule 6).
- CI failure: `gh run view <id> --json conclusion,jobs`, then artifact `playwright-report-<shard>`. [ci.yml:180]

## What "good" looks like
- Change staged, `make check` on it, gated as a snapshot, committed through `commit-gated` (never verification chained to commit), CI green on that SHA across ALL jobs, e2e for UI flows. [CLAUDE.md Process;]
- Completion note: certified by execution vs not, one sentence each; sabotage restored byte-for-byte, the specs it ran named.
- A bug fixed by a test seen RED first for the stated reason; a UI interaction rule gets an e2e doing the thing twice in one visit. [SPEC §7 2026-10-02]

## Snapshot gate, builders, hunters
- `make gate-snapshot` gates the STAGED tree as an unnamed commit in `.claude/worktrees/gate` (DBs `twes_test_gate*`, the one gate lock) while work goes on; `make commit-gated MSG=<file>` commits exactly the last green tree (refused when red or master moved); a red one is fixed on top. Every postgres start passes `--no-recreate`. Local e2e stays serial, touched specs only. [Ruled: user 2026-10-21]
- `commit-gated` signs as `git commit` would and refuses on a failed signature (docs/START.md § 7); any other plumbing commit (`git commit-tree`) never reads `commit.gpgsign`: pass `-S`, then check `git log --format=%G?`. [`.claude/rules/gate-scripts.md` lesson 2026-10-24; docs/START.md:523]
- One gate and one commit per batch (a sweep's patch releases, or one row with its docs); nothing pushed before the full gate and CI are green. [Ruled: user 2026-11-22 18:03, plan, over 2026-10-20]
- At most 2 builders + 1 read-only hunter, on disjoint units of half a day or more; heavy runs serialized by `/tmp/twes-in-gate.lock`; while `/tmp/twes-in-gate.main-first` exists builders run only `make check` and their files' tests (max 3 workers); read `git log master..<branch>` of every builder before handing a row. [Ruled: user 2026-10-26; 2026-10-28; Lessons on flock]
- Cloud sessions work on their harness's branch, never sign, landed by `land.sh` (CLAUDE.md § Git); `.claude/cloud-setup.sh` starts bootstrap and the browser fetch detached, `make cloud-doctor` reads their markers; a computer worktree's work may go up as `wip/<worktree>-<row>-<date>`, one unchecked commit, no workflow. [Ruled: user 2026-11-15 23:06, over 2026-10-31; 2026-11-23 18:45; 2026-12-01 18:14]
- The developer's local stack is Claude's e2e stack, left an empty platform (`make up-images SEED=0`). [Ruled: user 2026-10-28; Lessons 2026-10-27]
- Workflow hunt: `lifecycle-`, `persona-`, `freshness-`, `mistake-recovery-reviewer` (read-only, `.claude/agents/`), before a release and whenever a change adds a status, a role, a write or an input; a gate wherever a class they find is mechanical. [CLAUDE.md Process; Ruled: user 2026-10-26; Verified: ls .claude/agents]

## Release checks
- Before each tag (core §3): `make onprem-check` (Makefile:153: install, both doors, a migration release rolled back on its schema, restore; ports 80/443, ~10 min) and `make update-rehearsal FILES=...` (Makefile:155: FROM tag via `twes update`, the shop's files imported, TO taken, every table read back; never beside onprem-check).
- One release carries everything with a tested rollback, but the 2026-12-15 interim patch: TN 2027 finance-law values and seven built fixes, rehearsed like a release. [Ruled: user 2026-11-01 13:01, plan, over 2026-10-31]
- pgBackRest 2.60 stops a restore on an invalid page checksum (never silent): RUNBOOK says an older `--set`, then `--checksum-page-error=n` with `app:data:check` and verify-chain. [Ruled: user 2026-11-05 14:29, plan version-updates]

## Reading CI honestly
- A red run is a LOWER BOUND: e2e is skipped when an earlier job reds. Read EVERY job's conclusion. [ci.yml:135]
- `gh run watch --exit-status` has returned 0 on a red run; `gh run list --commit` needs the FULL SHA, `SHA=$(git rev-parse HEAD)` in the same command. [memories]
- `cancel-in-progress`: a push cancels the previous run; hold a push until the run reports, keep working meanwhile. [ci.yml:27; Ruled: user 2026-10-21 (no waiting on CI); Observed: memory keep-working-while-ci-runs]
- Local pass at load 20+ is no guarantee; a local FAIL is worth reading. [memories]

## When a gate lies (classic failure modes, with detection)
- Grep gate checks leaves not the branch / discovery yields nothing / keys built by interpolation -> sabotage the guarded thing; a floor must exceed one half alone. [SPEC §7 2026-09-20/22]
- Sabotage "passes": include list omitted the covering spec, or the mutant never type-checked -> absent tally is the tell. [SPEC §7 2026-09-21]
- Guard vacuously green because the guarded animation finished before the scan; axe tests set their own timeout and reset the scheme inline, never in `afterEach`. [SPEC §7 2026-09-16 DECIDED]
- Certification covered behaviour, never usability: walk the running stack; hunters drive the real screens. [SPEC §7 2026-09-21; CLAUDE.md Process]
- e2e on one shared DB: run-unique names, cleanup via in-page fetch that throws on `!ok`. [r2-tech §8.15]
- Entity change with no migration: `SchemaInSyncTest` (api suite) reds when the mapping and the migrated schema differ; `additive-migrations.sh` bounds what a migration may drop after the newest tag. [api/tests/Integration/Shared/SchemaInSyncTest.php; SPEC §7 2026-09-14 DECIDED; CLAUDE.md gates]
- A contrast "defect" can be phantom: refute it with a sabotage that worsens the number. [SPEC §7 2026-09-16]
- Five-second cases time out beside a gate: one page per Vitest case (`it.each`), never a longer timeout or retry. [Lessons 2026-10-21; Ruled: user 2026-10-26]

## Machine: what NOT to run in full
- Load 20+ on 8 cores: nothing heavy beside a gate; `make gate`, `make check`, `make mutants`, `make stress`, onprem-check and update-rehearsal never side by side. [CLAUDE.md Process; Makefile help]
- Full-tree runs get SIGKILLed under load and can corrupt caches (global machine note); rtk condenses piped phpunit output: read a log file or `rtk proxy`. [~/.claude CLAUDE.md; Lessons 2026-09-21]

## Evidence surfaces (what counts as proof, by level)
| Level | Counts as evidence | Does NOT prove |
|---|---|---|
| Unit | named test run with tally, seen RED first for the stated reason | wiring, layout, worker-mode state |
| Integration/Functional | real Postgres via `composer test` | state outside DAMA |
| Architecture | `tests/Architecture` green; sabotage a forbidden import | runtime behaviour |
| Repo gates | the gate's line + its own test + a sabotage | interpolated keys, an unreached branch |
| Licence/SPDX | `dependency-licences.php` (`--dump-rules`) and `spdx-headers.sh` on the STAGED tree | a licence outside a lock file (vendored wasm: COMPONENTS.json) |
| Boot | one e2e on an image of the result | -- |
| a11y | axe on the running stack | screen-reader use |
| e2e | all 3 shards green on the commit SHA | usability |
| Prod/clean-clone | CI `prod-image`; `git worktree add <tmp> HEAD` bring-up | -- |
| Release | onprem-check + update rehearsal on that commit, pasted | -- |
| Visual | before/after screenshots of the real app | -- |

## Reviewer lenses
1. **Gate honesty**: does each relevant gate go RED when the guarantee breaks (landed, right assertion, restored byte-for-byte)? Is a floor real?  2. **CI truth**: full-SHA run, every job's conclusion, nothing cancelled/skipped read as green; certified vs not?  3. **Clean-clone, licence, signature**: would a worktree at HEAD bring up; anything the licence rule forbids; every commit signed; pins and notices updated?

## Canonical sources
- .github/workflows/*.yml, Makefile, CLAUDE.md (Process, Git, gates list, Lessons), docs/SPEC.md §5 and §7, docs/START.md § 7 and § 16, docs/RUNBOOK.md, LICENSING.md.
