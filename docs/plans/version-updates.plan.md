# version-updates Plan

Order item 2 at the head of SPEC § 8: every package, image, tool and CI action to its latest stable release, one
ecosystem a commit (§ 7 2026-10-16 17:24). The TypeScript 7 hold is kept; a licence change stops the bump.
Procedure: docs/UPDATE.md, "After every bump" for each commit.

## Decisions Log
- [2026-10-16 18:44] AGREED: one ecosystem a commit; TypeScript 7 stays held; a licence change stops the bump (SPEC § 7 2026-10-16 17:24).
- [2026-10-16 19:01] ASSUMED (review): the framework-bundle recipe's AGENTS.md and CLAUDE.md stay out of api/, as G1a removed them (459a705c): the project's own CLAUDE.md and SPEC carry the process, and the recipe's generic conventions (AbstractController, ask before generating) contradict the code's. Upstream's only change since install drops the CLAUDE.md shim, so recipes:update brings neither back. Alternatives: a two-line AGENTS.md pointing at CLAUDE.md (advisor's suggestion), or the recipe's file verbatim.
- [2026-10-16 19:56] AGREED: the MCP packages' MIT → Apache-2.0 transition, dev-only under @angular/cli 22.2.3, is accepted (SPEC § 7, asked under the 17:24 ruling)
- [2026-10-16 21:15] ASSUMED (review): axe 4.14 turns on label-content-name-mismatch (WCAG 2.5.3, RGAA 6.1.5): the flagged controls are fixed, not the rule silenced. Key hints, avatar initials and capped counts (« 9+ ») are drawn by the stylesheet (data-glyph) as non-text content, the exact figure staying in the name per the count-badge ruling; the folded bell's Material small badge becomes a text-free dot; controls that show words and had a sentence as aria-label (floor, read-only and coming stock views, company rail, line figures) are named by their words with the sentence as tooltip/description or a leading sr-only phrase; the layer show/lock toggles become switches; the member row is named with its role, the language button with its code. Basis: ACT 2ee8b8 (symbolic text is non-text, aria-hidden text still counts) and the advisor's read. Alternatives: the shortcut and initials written into each name; disabling the rule (refused: RGAA).
- [2026-11-05 11:38] AGREED: round 2 (2026-11-05): steps 7-14 as planned: the torn-read fix first, then PHP, npm, Trivy, image patches, image minors one commit each, make versions made complete; TypeScript 7 still held
- [2026-11-05 11:38] AGREED: pushes: the CI fix alone now, then each ecosystem committed after its own local gate and the bumps pushed once as one batch
- [2026-11-05 11:38] AGREED: runs-on ubuntu-latest, docker-ce in a shop's WSL and Docker Desktop through winget stay unpinned on purpose, written in docs/UPDATE.md « Not pinned here on purpose »: a shop gets Docker's security fixes without a release from us
- [2026-11-05 14:29] AGREED (ratified ASSUMED, developer 2026-11-05): pgBackRest 2.60.0 keeps its new default, a restore that stops on an invalid page checksum and an expire that refuses (rule: never silent; data checksums are on, show data_checksums = on); docs/RUNBOOK.md's two restores say to try an older --set, then --checksum-page-error=n with app:data:check and verify-chain. Alternatives: set checksum-page-error=n in pgbackrest.conf (warns only), or hold 2.59.3.
- [2026-11-05 15:14] AGREED (ratified ASSUMED, developer 2026-11-05): Mailpit 1.33.0, Gatus 5.38.0 and SeaweedFS 4.52 go in one commit rather than one each: none runs where a shop or a server serves (development, the monitor, the drill's stand-in bucket), each is proven by its own check (an e2e reading mail, make monitor-check, make backup-drill), and one gate instead of three saves about 30 minutes. Alternative: one commit and gate each, as step 12 first said.
- [2026-11-07 18:46] AGREED: rows 15-16 (2026-11-07): row 15 built now, create_sid made as Symfony's handlers make it; row 16 folded into row 18, as the Contracts type carries getListeners() only from Symfony 8.2 (8.1's dispatcher implements the Component interface alone); no one-member architecture test, row 17's RC lane being the class's gate
- [2026-11-08 09:26] ASSUMED (review): Row 17, the RC lane's triggers (rule: one canon per family): weekly, by hand, and on a push to master or release/** changing api/composer.*, infra/api/rc.Dockerfile, infra/api/conf.d, scripts/rc-lane or the workflow, as restore-drill (the other check ci.yml does not require) runs; not on every push, which would also spend Actions minutes on a known-red RC every commit. Alternatives: on every push in ci.yml with continue-on-error; schedule only.
- [2026-11-08 09:26] ASSUMED (review): Row 17, « non-blocking » read as: the lane's job is green whenever it ran and wrote its summary; a step that fails on the release candidate (resolve, deprecations, PHPStan, the suite) is a warning on the run's page and a line with its log's last 40 lines in the summary, never a red run; a red run means the lane itself could not run (image, copy, Docker). Alternatives: a red run on any failed step (a weekly red mail until row 18 lands); continue-on-error in ci.yml.
- [2026-11-08 09:26] ASSUMED (review): Row 17 class (rule: a fix is a class): the RC image is a second copy of two pins, Composer's image and the API's PHP extensions, so scripts/gates/version-pins.sh now holds both to infra/api/Dockerfile (Composer equal, every API extension installed by the lane too, mbstring allowed beyond, as FrankenPHP builds it in); docs/UPDATE.md lists both copies and the lane's moving php:X.Y-rc tag. Search: git grep -n 'COPY --from=composer:\|install-php-extensions' -- infra/ gives infra/api/Dockerfile and infra/api/rc.Dockerfile only.
- [2026-11-11 20:56] AGREED: Row 28 GlitchTip 7.0.0 as planned: GLITCHTIP_RETENTION_DAYS 30 (7.0 ignores GLITCHTIP_MAX_EVENT_LIFE_DAYS, default 90), bin/start.sh, monitor-check reads back the settings in effect and fails on a retired-name warning, monitor-config.sh refuses the retired names; a 6.2.6 database's upgrade not rehearsed (no monitor deployed, S2.23).
- [2026-11-13 09:09] AGREED: Row 27 takes Gotenberg 9.4.1 (newest, MIT; litho AGPL-3.0 is shipped inside Gotenberg under MIT by its owner, an aggregated service image), not the 9.4.0 the row named. A Factur-X Gotenberg reports non-conformant (Gotenberg-Remediation-Residual above 0, or the header absent) is REFUSED with a named reason, pdf_not_conformant, in the existing Factur-X refusal dialog, never delivered (the developer, over delivering with a log).
- [2026-11-13 09:09] AGREED: Row 27 adds --pdf-disable-stages to Gotenberg's flags, held by scripts/gates/lib/pdf-renderer.sh on every overlay; and certifies the Factur-X route end to end with a PHPUnit case against the real Gotenberg (issue, download factur-x.pdf, Gotenberg's validate: compliant, 0 fatal), run by make gate-api and CI's api job with Gotenberg started (the developer, over the probe as evidence and over a French e2e).
- [2027-01-02 19:27] AGREED: the sweep of 2027-01-02 takes every update the check found, indirect packages included, and webauthn-lib 6.0.1 now, in a commit of its own with a test that a passkey saved by 5.4.1 still signs in (the developer, by question); the name sent when a passkey is made becomes the address it opens.
- [2027-01-02 19:27] ASSUMED (review): Symfony's 14 recipe updates are left to row 31 — because they were not in the list agreed and reshape files this project wrote its own way. Alternatives: take them now, blind.

## Formal Plan
Inventory on 2026-10-16 (`composer outdated --direct`, `npm outdated`, Packagist): Symfony 8.1.9 is the newest
release, so PHP moves by patches and two minors (PHPStan 2.3, phpstan-symfony 2.1); npm by patches and minors
(Angular 22.2.3, Playwright 1.64.1, angular-eslint 22.6, material-symbols 0.48, zxing-wasm 3.1.5); TypeScript 7.0
is out and held.

1. PHP packages: `composer update` of the direct packages, `make notices`, the gates.
2. npm packages but zxing-wasm: Angular through `ng update`, then the rest; Playwright with its ARG in
   `infra/web/tools.Dockerfile`; material-symbols re-cuts the font; `make notices`, the gates, the e2e.
3. zxing-wasm 3.1.5: the tarball read first (its zxing-cpp commit and what it compiles in), then the manifest.
   Read 2026-10-16 19:15: 3.1.5 (MIT, published 2026-10-06) ships the same file list as 3.1.4 and compiles zxing-cpp
   2ecec3f5be0ee803f6e14a5a2c7028c0cfe525b4 (from 0b2d9a8f…), wasm sha256
   aecc1876de036c62c8419f67a5e1a16b1698a325bcd190aa84810d516e263931. The 41 commits between add no file outside test/;
   the code they touch is zxing-cpp's own (librscpp included: Apache-2.0, its headers say so), and the wasm carries the
   same component markers. The manifest's components stay; its version, integrity and audit line move.
4. Docker images: each tag in `make versions` against its registry, every copy moved (`version-pins.sh`).
   Registries read 2026-10-16 19:05: mailpit v1.31.4 → v1.31.6, caddy 2.11.6 → 2.11.7 (app, deploy and monitor),
   gotenberg 8.37.0 → 8.38.1, frankenphp 1.12.7 → 1.13.0 (php8.5-trixie), docker 29.8.2 → 29.9.0 (cli),
   node 26.10.0 → 26.12.0 (alpine), nginx 1.31.6 → 1.31.7 (alpine), supercronic v0.2.49 → v0.2.50 (sha256 re-taken
   against its release notes' sha1). Current: centrifugo v6.9.7, postgres 18.6-trixie, seaweedfs 4.48, composer 2.10.3,
   gatus v5.37.0, glitchtip 6.2.6; pgBackRest and restic are trixie packages, moved only with Debian.
5. GitHub Actions: each `uses:` against its releases.
   Read 2026-10-16 20:31: `actions/checkout@v7` (latest v7.0.1) and `actions/upload-artifact@v7` (latest v7.0.2), the
   only two, are on their latest major, which their tags follow: nothing moves. Pinning by commit is the tool audit's to weigh.

### Round 2 (2026-11-05)

Inventory read 2026-11-05 11:00-11:35 (`composer outdated`, `npm outdated`, Docker Hub tags, `gh api` releases,
`apt-cache policy` in `postgres:18.6-trixie`, symfony.com/releases.json, nodejs.org/dist/index.json). Already newest:
Symfony 8.1.11 (8.2 maintained, not stable), postgres 18.6, registry 3.1.2, glitchtip 6.2.6, PSScriptAnalyzer 1.25.0,
restic 0.18.0-1+b4 and curl 8.14.1-2+deb13u7 (the Debian candidates), zxing-wasm, the three actions (SHA pins stand).
Held: TypeScript 7.0.2 (ruled), Node 27 (alpha; 26 is the LTS « Lithium »).

7. CI red on 98fc86b46 (`backup heartbeat: 28 passed, 1 failed`, « the schedule says it is alive while a step runs »,
   its marker read empty): a torn read. `echo … > due` truncates before it writes; a tight-loop reader saw 75 empty reads
   of 80,945 with the keeper writing every millisecond. The class: the ten writes of `twes-backup` into
   `$OUTCOME_DIRECTORY` (lines 111, 141 ×2, 143, 175, 176, 186, 200, 206, 230), read by `twes tick` (`due`, each step's
   line), `since` (`<step>.ok`) and the keeper (`due.step`). One helper writes a temporary file beside each and renames
   it. Search: `grep -nE '>>? *"?\$OUTCOME_DIRECTORY' infra/postgres/backup/twes-backup`.
8. PHP: the 13 direct packages composer outdated lists (api-platform 5.0.5 → `cache:pool:clear --all`).
9. npm: Angular 22.2.4/22.2.6 through `ng update`, ngx-translate and tailwind in pairs, eslint, typescript-eslint,
   vitest, tslib, marked, harfbuzzjs, postcss, material-symbols 0.48.3, three and @types/three 0.187 (imports only core
   classes and OrbitControls, none removed in r187).
10. Trivy 0.67.2 → 0.76.1 by index digest: 0.67.2 is inside GHSA-mcj4-mphf-j9ff (HIGH, < 0.71.1), GHSA-8rc5-4fr6-64pw
    and GHSA-q3fv-x8vg-qqm4; the March compromise touched 0.69.4-0.69.6 only.
11. Image patches: frankenphp 1.13.5 (published 2026-11-05, past the 1.13.4 first read), docker-cli 29.9.3 (the host daemon's), node 26.13.0, nginx 1.31.8, caddy 2.11.8,
    centrifugo 6.10.2, the .NET SDK 10.0-noble digest, supercronic 0.2.51.
12. Image minors, one commit each: gotenberg 8.39.0, pgBackRest 2.60.0, composer 2.11.1 (its one BC break,
    `source-fallback`, unused here), mailpit 1.33.0, gatus 5.38.0, seaweedfs 4.52.
13. `make versions` prints every pin: every `ARG *_VERSION` of every Dockerfile (curl, PSScriptAnalyzer and Playwright
    were missing), every action of every workflow with its tag (only `ci.yml`'s were read), no empty `PHP (CI)` row;
    docs/UPDATE.md's Actions row says SHA, and the three unpinned items are written as deliberate.
14. Research: which of the 18 `echo > "$state/…"` writes of `scripts/onprem/twes` another process reads while written.
    Read 2026-11-05: no fix. Every state file read for its content is read under the lock its writer holds
    (`update-in-progress` at 735-738 and `last-update` under `update.lock`), by `status`, which only shows it, or by
    `onprem-check.sh` and `update-rehearsal.sh` after the run; a tick never overlaps itself (systemd, and Windows'
    `-MultipleInstances IgnoreNew`). The worst torn read skips an interrupted update's resume for one tick (line 733's
    `-s`), which the next tick takes. Search: `grep -noE '> *"\$state/[a-z.-]+"' scripts/onprem/twes`; 26 files, the
    content readers traced, the rest not (Inferred).

### Round 3 (2026-11-07): the coming releases

Ruled in `docs/plans/stable-release.plan.md`'s Decisions Log (2026-11-07 16:14, 17:37): a readiness map of every pin, a
probe of what already allows PHP 8.6 and Symfony 8.2, a non-blocking CI lane on the release candidates, the switch once a
release is out and green on its first patch release.

| Pin | Ours | Next | When (source) | Kind |
|---|---|---|---|---|
| Symfony | 8.1.11 | 8.2 (`v8.2.0-BETA1` tagged) | Nov 2026; **8.1 unsupported from Jan 2027**, 8.2 until Jul 2027, then 9.0 and 8.4 LTS (symfony.com/releases) | minor, required |
| PHP | 8.5 (FrankenPHP 1.13.5) | 8.6.0 (RC5 on php.net, `php:8.6-rc` RC4 on Docker Hub) | GA planned 19 Nov 2026 (wiki.php.net/todo/php86) | minor |
| FrankenPHP | 1.13.5-php8.5 | a php8.6 image | none yet: 0 `php8.6` tags on Docker Hub (2026-11-07) | gate for PHP 8.6 |
| PostgreSQL | 18.6 | 19 (`postgres:19rc1`, 2026-11-06) | GA after the RCs | **major: data upgrade on every shop** |
| Node | 26.13 | 27 (alpha) | 26 LTS since 2026-10-28, supported to 2029-04-30 (nodejs/Release) | nothing to do |
| Angular | 22.2.4 | 22.3 (`next` 22.3.0-next.4); no 23 published | npm dist-tags | watch |
| TypeScript | 6.0.3 | 7.0.2 latest | held back by ruling (EXPERTISE §2) | held |
| minimatch (dev-only) | 10.2.6 | 11.0.1 | Dependabot #5, moderate DoS, never shipped | patch when dependents allow |

The probe (`var/claude/release-probe/`, worktree `.claude/worktrees/probe86`, image `twes-in-tools-php86`: PHP 8.6.0RC4,
the same eight extensions as FrankenPHP's, Symfony 8.2.0-BETA1):
- Composer resolves both: PHP 8.6 with no package refusing it; Symfony 8.2 moves the 42 `symfony/*` packages and drops
  `symfony/polyfill-uuid`, no third-party bundle in the way.
- PHP 8.6 alone (Symfony 8.1): one blocker, `PostgresSessionHandler` lacks `create_sid()` (PHP 8.6 warns « will be
  required in PHP 9.0 », and the dev error handler stops the container's build on it); with it, PHPStan clean and the 98
  tests below green. php-cs-fixer 3.95.28 refuses to run on 8.6 (« supports PHP syntax only up to PHP 8.5 »).
- Symfony 8.2 (on PHP 8.6): the full suite 5,184 tests, 9 failures, all from `MailerAssertionsTrait` now counting the
  mails of every kernel a test booted (`TestContainer::getKeptState`), where 8.1 counted the last request's; not in
  framework-bundle's CHANGELOG at BETA1. PHPStan: 8 errors, one spot (`tests/Functional/RouteSweep.php:67-68`, a
  `string|non-decimal-int-string`), reported per class using it. Deprecations: 3, all ours (below).
- Not proven: the worker runtime on PHP 8.6 (no FrankenPHP image), the web half (no Node or Angular change involved),
  the e2e, PostgreSQL 19.

## Completion note
- Certified by CI only, never run locally: the full e2e (`stock-map.spec.ts:429` included), the production images, the
  deploy check and the staging check, all green on 9f62df7c (six workflows of six).
- Certified locally: `make gate` (API 3,256 tests, web 3,495, licences, budgets), the six Label in Name mutants killed,
  the before and after captures identical to the pixel.
- Step 5 confirmed currency only: `actions/checkout@v7` and `actions/upload-artifact@v7` are the majors of the latest
  releases (v7.0.1, v7.0.2, `gh release list` 2026-10-16); no commit was needed. Pinning by tag rather than by commit is
  the tool audit's finding D-2.
- Round 2 (steps 7-14), pushed 9cbac74fc..9921cb725: CI green on 9921cb725, five workflows of five, twelve jobs (api,
  web, licences, prod-image, the three e2e shards, publish, the deploy, staging, restore-drill and monitor checks).
  Certified locally besides: each step's `make gate-snapshot`, `make backup-drill` on pgBackRest 2.60.0 and SeaweedFS
  4.52, `make monitor-check` on Gatus 5.38.0, the stock-map e2e on the patched images, a credit note's PDF looked at on
  Gotenberg 8.39.0. Not certified by execution: the go-jose verdict in `.trivyignore` (Inferred from where Caddy uses it),
  pgBackRest's damaged-page and refused-expire paths (its release notes only), the local api image scanned being the
  development target rather than the release's.

## Status
<!-- progress-block v1 -->
| # | Step | Size | State | Evidence | Files |
|---|------|------|-------|----------|-------|
| 1 | PHP packages | M | done | dca1b5e27 | api/composer.json api/composer.lock THIRD-PARTY-NOTICES.md |
| 2 | npm packages (zxing-wasm apart) | M | done | 25adca69a | web/package.json web/package-lock.json infra/web/tools.Dockerfile THIRD-PARTY-NOTICES.md |
| 3 | zxing-wasm | S | done | 454f5d108 | web/package.json web/package-lock.json web/src/third-party/** |
| 4 | Docker images | M | done | 9f62df7c9 | compose*.yaml infra/** |
| 6 | axe 4.14's Label in Name on master | S | done | efe7c9783 | web/src/** web/e2e/** web/public/i18n/** |
| 5 | GitHub Actions | S | done | - | .github/workflows/** |
| 7 | Outcome files written whole (CI red) | S | done | 9cbac74fc | infra/postgres/backup/twes-backup scripts/tests/backup-heartbeat.test.sh |
| 8 | PHP packages, round 2 | M | done | 388c23770 | api/composer.json api/composer.lock THIRD-PARTY-NOTICES.md |
| 9 | npm packages, round 2 | M | done | 14231bb16 | web/package.json web/package-lock.json THIRD-PARTY-NOTICES.md |
| 10 | Trivy 0.76.1 | S | done | 9c64cd80d | scripts/security/image-scan.sh scripts/tests/image-scan.test.sh |
| 11 | Image patches | M | done | 46ace95a0 | compose*.yaml infra/** |
| 12 | Image minors | M | done | 177e5d6a2 | compose.yaml infra/** scripts/backup/** |
| 13 | make versions complete | S | done | 9921cb725 | scripts/versions.sh docs/UPDATE.md |
| 14 | twes state writes: torn reads | S | done | - | scripts/onprem/twes |
| 15 | PHP 8.6 blocker now: `PostgresSessionHandler::create_sid()`, made as Symfony's handlers make it (`session_create_id()`), not through the wrapped handler: PHP asks Symfony's proxy, so ours answers 8.6's declaration check and opens nothing. Class: an interface we implement gaining a required method; one member (`git grep` over api/src: PostgresSessionHandler alone implements `\SessionHandlerInterface` itself); its mechanical gate is PHP's own warning on row 17's RC lane, not a one-member test | S | done | 633c8674a | api/src/Identity/Infrastructure/Session/PostgresSessionHandler.php |
| 16 | ~~Symfony 8.2 deprecation now~~ folded into row 18: Symfony 8.1's dispatcher implements only the Component interface and Contracts 3.8.1's has `dispatch()` alone, while `SymfonyDomainEvents` needs `getListeners()`, which 8.2 moves to Contracts' `ListenerIntrospectionInterface` and aliases | S | moved | → 18 | api/src/Shared/Infrastructure/Events/SymfonyDomainEvents.php |
| 17 | RC lane: a non-blocking CI job on PHP 8.6 RC + Symfony 8.2 beta/RC (the probe's image into infra/, its deprecations listed per run): `infra/api/rc.Dockerfile`, `scripts/rc-lane/rc-lane.sh` on a copy of api/ outside the tree, `make rc-lane`, the `rc-lane` workflow (weekly, by hand, on a dependency push), version-pins holding its Composer and extensions, the scale guard taking its token `_rc`. Run here on 8.6.0RC4 + 8.2.0-BETA1: 5,189 tests, 9 failures (mail), PHPStan's RouteSweep spot, 3 deprecations, as the probe found. First GitHub run (42466562784, on c98fb2ded): green in 8.5 min, every step as here, warnings for `static` and `suite`; its counts sat only on the run's page, so the summary step now also writes them to the log (`tee`) | M | done | 4d8ff4d97 | .github/workflows/rc-lane.yml infra/api/rc.Dockerfile scripts/rc-lane/** scripts/tests/rc-lane.test.sh scripts/gates/version-pins.sh Makefile docs/UPDATE.md docs/START.md CLAUDE.md api/src/Shared/Infrastructure/Doctrine/ScaleDatabase.php |
| 18 | Symfony 8.2 switch, at 8.2.1, before 8.1's January 2027 end: a mail-count helper marking before the request (the 9 tests), RouteSweep's type, `security.route_loader`, the csrf_protection recipe, the ping middleware (doctrine-bundle 3.3.4 still wires the deprecated class), `OutboxDomainEvents` (`SymfonyDomainEvents` until S1.8h) on two Contracts parameters (`EventDispatcherInterface` for the listener's third argument, `ListenerIntrospectionInterface` for `getListeners()`, both aliased from 8.2) | M | todo | - | api/composer.* api/config/** api/tests/** |
| 19 | PHP 8.6 switch at 8.6.1: waits on a FrankenPHP php8.6 image and php-cs-fixer support for 8.6 (taken at 8.6.0, the developer's 2026-11-23 10:35; the switch that let php-cs-fixer start on it went with 3.96.3) | M | done | edaa4d9ab | infra/api/Dockerfile api/composer.json |
| 20 | PostgreSQL 19 at 19.1: dump and restore on every shop, `pgbackrest stanza-upgrade`, rehearsed by `make onprem-check` and `make update-rehearsal` | L | todo | - | compose*.yaml infra/postgres/** scripts/onprem/** |
| 21 | Class « a release learnt of late »: a script reading each pin's upstream calendar (php.net, symfony.com/releases, Docker Hub tags, npm dist-tags, Node's schedule) beside `make versions` | M | todo | - | scripts/versions.sh scripts/** |
| 22 | minimatch 11.0.1 (dev-only, Dependabot #5) once its dependents allow | S | blocked | - | web/package.json web/package-lock.json |
| 23 | The RC lane's targets once released: Docker Hub keeps an `X.Y-rc` tag after the release (`8.4-rc-cli`, `8.5-rc-cli-trixie` both active, last pushed 2026-10-21), so from PHP 8.6.0 (19 Nov) the lane would test the last RC in silence: move `infra/api/rc.Dockerfile` to `php:8.6-cli-trixie` until row 19 switches the API, then to `8.7-rc` when one is published. Symfony is loud by design: once the API is on 8.2, `rewrite` refuses « already on 8.2 » and the run goes red until `RC_SYMFONY` names the next minor | S | blocked | - | infra/api/rc.Dockerfile scripts/rc-lane/rc-lane.sh docs/UPDATE.md |
| 24 | PHP packages of 2026-11-11 (the newest release that can be taken, always, SPEC § 7 2026-11-11 11:21): API Platform 5.0.6, DBAL 4.5.1, Sentry 4.36.0 (its own `make monitor-check`, against GlitchTip 6.2.6, before row 28 changes the tracker) and nine patches, every licence unchanged. Gate green (API 5218, web 6240); `make up-images` then e2e 7 of 7 (customers, the invoice's whole life); `make monitor-check` OK on a worktree of the commit (errors reached GlitchTip 6.2.6 masked), after a first run lost migrate's connection to S5.54's reset | S | done | eda0442cf | api/composer.json api/composer.lock THIRD-PARTY-NOTICES.md |
| 25 | npm packages of 2026-11-11: Angular 22.2.5 (cdk and material 22.2.7), Playwright 1.65.0 (and `PLAYWRIGHT_VERSION`), jsdom 31 (its new CSS engine; its own commit if it reddens the web tests), tailwind 4.3.5, marked 18.2.0; the first page measured against the 986 kB ruling; an `@phone` e2e on Chromium and WebKit Done: every range's floor raised to the version locked (no resolved version moved); prettier 3.10 laid out five files anew (layout only), found by the gate; jsdom 31 green without a split; first page 958.12 kB; snapshot gate green (API 5218, web 514 files); `make up-images` then e2e 18 of 18, `@phone` on Chromium and WebKit, the four migrated dialogs opened; CI green on f7ff9032f (run 43070956622). | M | done | e86be4303 | web/package.json web/package-lock.json infra/web/tools.Dockerfile THIRD-PARTY-NOTICES.md |
| 26 | Images of 2026-11-11: Caddy 2.11.9 (four copies; its breaking changes touch `client_auth` and FastCGI, neither used), Centrifugo 6.10.3, Mailpit 1.33.1, SeaweedFS 4.53, Composer 2.11.2, Trivy 0.76.2 (no advisory covers 0.72 and later), the .NET SDK's rebuilt digest; proved by `make deploy-check`, `make backup-drill`, `make gate-powershell` and the realtime e2e Done: snapshot gate green (version-pins: 12 pins agree); `make up-images` brought Caddy 2.11.9 (the LAN door, 200 over HTTP/2), Centrifugo 6.10.3 and Mailpit 1.33.1 up, then e2e: `live.spec.ts` 2 of 2 through Centrifugo, `company.spec.ts`, `customer-screen.spec.ts` on Chromium and WebKit; `make deploy-check` OK (318 s, the realtime socket upgraded through the edge), `make backup-drill` OK (108 s, SeaweedFS 4.53, no connection cut), `make gate-powershell` 21 of 21 on the new SDK digest, `make monitor-check` OK (131 s), `make onprem-check` OK (971 s, on HEAD and the plans); Trivy 0.76.2 ran and reds on findings older than this row (weekly scan red since 2026-10-26, S5.57), Caddy 2.11.9 carrying one fewer than 2.11.8; one WebKit wait of `customer-display.spec.ts` lost once (S5.56); CI green on f7ff9032f (run 43070956622, with rc-lane on Composer 2.11.2) | M | done | 6278da8e7 | compose*.yaml infra/** scripts/backup/drill.compose.yaml scripts/security/image-scan.sh docs/UPDATE.md |
| 27 | Gotenberg 9 (9.4.0, MIT), a migration (AGREED 2026-11-11 12:55: in the stable release, after S5.53): `GotenbergFacturXPdf` posts to `/forms/pdfengines/factur-x`, which becomes `/forms/pdf/remediate` with `profile=Factur-X`, `xml` and `level` (the `facturx*` fields gone); litho replaces pdfcpu, QPDF and ExifTool; MINIMUM and BASIC WL now embed with the relationship `Data`. Check every `command:` flag of compose's `gotenberg` against `gotenberg --help`, look at a rendered invoice PDF (`PdfTemplateMarginsTest`), validate the Factur-X output, then `make deploy-check` and `make onprem-check`. Stored issued PDFs are never replaced: only new ones change. Done at 9.4.1: the eight `command:` flags all in 9.4.1's `gotenberg --help` (98 listed); snapshot gate green on its tree 7ec0aa3f (5,231 API tests, among them the Factur-X case validating a file the gate's Gotenberg made and `PdfTemplateMarginsTest` reading the rendered pages; no PDF looked at by eye); `make deploy-check` green (598 s, Chromium's refused request read in Gotenberg 9's log format); `make onprem-check` green on the same tree (860 s); the image scan clean for `gotenberg:9.4.1` with 8.39's entries gone from `.trivyignore` (213 lines, none flagged by any image); CI run 43585687128 green, 8 of 8 jobs, the three e2e shards included | L | done | 126360f94 | compose.yaml api/src/Shared/Infrastructure/Pdf/** api/tests/** |
| 28 | GlitchTip 7 (7.0.0, MIT, released 2026-11-09; AGREED 2026-11-11 12:55: right after row 26): one process, started by `bin/start.sh` instead of `bin/run-all-in-one.sh` (`infra/monitor/compose.yaml`); read its notes for `ENABLE_USER_REGISTRATION`, `VALKEY_URL`, `GLITCHTIP_MAX_EVENT_LIFE_DAYS` and the models `bootstrap.py` uses, then `make monitor-check` Done: the 16 settings the compose file gives GlitchTip read in the 7.0.0 image's `settings.py` and `startup.py` (class: a setting the tracker ignores without failing; one member, `GLITCHTIP_MAX_EVENT_LIFE_DAYS`, retired for `GLITCHTIP_RETENTION_DAYS` and falling to 90 days, the 15 others read as before); `bootstrap.py`'s and the check's models import in 7.0.0, `/_health/` routed, LICENSE MIT. `monitor-config.sh` refuses the 14 retired names and a retention left to the default (test 16 of 16, red first on the shipped file); `make monitor-check` fails on GlitchTip's « no longer has any effect » warning and reads the applied retention, sign-up, organisations and uptime back against the compose file: red on 7.0.0 with the old name (the warning, 36 s), green after the rename (115 s, errors reached GlitchTip 7 masked), a sabotage `GLITCHTIP_EVENT_RETENTION_DAYS: "90"` reddened the readback alone ([90 …] against [30 …]). Not run: a 6.2.6 database's upgrade (no monitor deployed, S2.23; docs/UPDATE.md says to `pg_dump` first) and GlitchTip's own mail; `TRUSTED_PROXIES`, which 7.0.0 narrows from `*` to private addresses, read only behind the check's edge on a private network, never a public one | M | done | 4a3216671 (make gate green on its tree 431da6bf, 2026-11-11; make monitor-check green again on master d683511f4, 2026-11-12, 437 s; Actions minutes out, local CI arbitrates) | infra/monitor/compose.yaml scripts/monitor/monitor-check.sh scripts/gates/monitor-config.sh scripts/gates/tests/monitor-config.test.sh docs/UPDATE.md |
| 29 | TypeScript 7 (7.0.2), once Angular takes it: `@angular/compiler-cli` 22.2.5 asks `typescript >=6.0 <6.1` and `typescript-eslint` 8.72.2 `<6.1.0` (npm registry, 2026-11-11) | M | blocked | - | web/package.json web/package-lock.json |
| 30 | Everything of 2027-01-02, the developer's « Everything », indirect packages included: two advisories (openspout 5.21.0, cbor-php 3.5.2), Symfony 8.2.3, PHPUnit 13.5.7 and its packages, otphp 11.6.2, psr7 3.8.0, php-cs-fixer 3.96.3 (reads PHP 8.6, so row 19's wait on it is over; it rewrote 838 files, one released migration put back and left out), webauthn-lib 6.0.1 (a release on 5.3.9 meets two changes that came with 5.4.1: a passkey whose « can be backed up » flag changed since it was made is refused, as the standard asks; one made with ESP256, which we never ask for, is taken and would not read after a rollback. A passkey made on 6.0.1 signs in on the release's own 5.3.9, run 2027-01-02), the web's direct and indirect packages, zxing-wasm 3.1.10 (the same wasm), Mailpit 1.35.2, SeaweedFS 4.60, pgBackRest 2.60.2, the .NET SDK's rebuilt digest | M | done | c63a7933b | api/composer.json api/composer.lock web/package.json web/package-lock.json compose.yaml infra/** scripts/backup/** |
| 31 | Symfony's recipes, 14 updated since 8.2 (read 2027-01-02, none taken: most only rename our keys to 8.2's root ones, `cache:`, `messenger:`, over files written our way). To weigh, each with a test: `user_checker_on_refresh` (a deactivated account already loses its session, `SecurityUser::isEqualTo`; an operator who leaves the shop's network mid-session is what it would add), `session.isolate_attributes`, the profiler's `excluded_paths`, and the root keys themselves. Migrations stay in `api/migrations` (the recipe moves them under `src/`), and no AGENTS.md or CLAUDE.md (ruled out above) | S | todo | - | api/config/packages/** |
<!-- /progress-block -->
### Blocked
- 22, read again 2026-11-30: the dependents allow 11 now, but only from new minors (eslint 10.15.0/10.16.0 `^11.0.5`, @eslint/config-array 0.23.6, @typescript-eslint/typescript-estree 8.73.0/8.74.0 `^11.0.1`), which the 2026-11-22 14:37 x.y.0 rule holds; neither tool ships a .1, so the developer decides (stable-release W10).
- 29: Angular 22.2.5 asks TypeScript `>=6.0 <6.1` (npm registry, 2026-11-11).
- 22 (stale since 2026-11-13, kept for its reasoning; read again 2026-11-30 above): every dependent still asked `^10` in its latest release (eslint 10.14.0 of 2026-10-30, @eslint/config-array 0.23.5,
  @typescript-eslint/typescript-estree 8.72.1; npm registry, 2026-11-08), and GHSA-g3hv-75wg-m249 is fixed only in 11.0.1, no
  10.x patch. An npm override would break the range eslint declares; the alert's scope is development (eslint reads our own
  patterns). Read again at each eslint or typescript-eslint release.
- 23: PHP 8.6 is out and the API runs on it (row 19): the lane's next candidate is PHP 8.7's, once it has one.
### Needs input
- npm 11.20 warns that five packages run install scripts not covered by `allowScripts` (@parcel/watcher, esbuild, lmdb,
  msgpackr-extract, protobufjs; they still run, 2026-11-05). Approving them is a supply-chain choice, for the developer,
  before an npm release makes the list required.
### Needs research
### Fragile
### Known issues
