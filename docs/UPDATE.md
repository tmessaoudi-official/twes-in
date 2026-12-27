# Updating versions

Every version twes-in depends on, where it is written, which other files hold a copy of it, how to bump it and how
to prove the bump worked. To bring the project up, create users or start clean, see `docs/START.md`.

**This file holds no version numbers.** Numbers written in prose drift from what is actually pinned (`docs/SPEC.md`
§ 6 said Gotenberg 8.36 while `compose.yaml` pinned 8.37.0). The current values are printed from the files
themselves:

```sh
make versions
```

## The rules

1. **One subject per commit.** One image, one framework or one batch of patch releases. A red gate then points
   at one cause.
2. **Move every copy.** Several pins are written in more than one file (the "Copies" column below). The ones
   marked **gate** are checked by `scripts/gates/version-pins.sh`, which fails `make gate` and CI when two copies
   disagree. The ones marked **by hand** are not: follow the row.
3. **Any dependency change regenerates the notices and passes the licence gate**, even a patch release. Licences
   do change between versions. See "After every bump" below.
4. **A new licence identifier is a licensing decision, not a build fix** (`CLAUDE.md` § Licensing invariants). If
   the licence gate refuses a package after a bump, stop: do not widen the allowed list.
5. **The newest stable release is taken, an x.y.0 included**, runtime and dev tools alike. What stays behind is only
   what cannot be taken: a pre-release, a version another package's range refuses (TypeScript 7, while Angular and
   typescript-eslint ask for less than 6.1), one that breaks what a screen relies on until the code is ready for it
   (Doctrine ORM 3.8, which no longer counts two saves of one second as a change, so a document whose lines alone moved
   kept its version and a stale editor was not refused; DBAL 4.6 waits with it, deprecating what ORM 3.7 calls), a
   changed licence (rule 4), or a major that rewrites a shop's stored data and needs its own upgrade path first
   (PostgreSQL 19). `composer update … -W`, and `-w` too, moves transitive packages: compare the new lock with the old
   one before gating, so each move is seen.

## Find what is out of date

`make outdated` (`scripts/outdated.sh`; every Monday in CI, `.github/workflows/outdated.yml`) reads every direct package,
npm override, image, action and fetched tool against its own registry, and prints what is newer with the plan row naming
the bumps. It never bumps. What rule 5 leaves behind is in `.outdatedhold`, each with its reason and a date on which the
reason is read again. It sees an image's newer tag of the same shape only (`18.7-trixie` against `19.0-trixie`): the next
Debian or Alpine under an image, and the Debian packages `infra/postgres/Dockerfile` pins, are looked at by hand. The
places below are where each comes from:

| What                        | Command or place                                                                             |
|-----------------------------|----------------------------------------------------------------------------------------------|
| PHP packages                | `make tools CMD='cd api && composer outdated --direct'`                                      |
| npm packages                | `make web-tools CMD='npm outdated'`                                                          |
| Angular (framework + CLI)   | `make web-tools CMD='npx ng update'` (lists what `ng update` would migrate)                  |
| Docker images               | Docker Hub tags: `hub.docker.com/_/postgres`, `/_/node`, `/_/nginx`, `/_/composer`, `/r/dunglas/frankenphp`, `/r/gotenberg/gotenberg`, `/r/centrifugo/centrifugo`, `/r/axllent/mailpit`, `/_/caddy`, `/r/twinproduction/gatus`, `/r/glitchtip/glitchtip`, `/_/registry`, `/_/docker`, `/r/chrislusf/seaweedfs` |
| GitHub Actions              | each action's releases page, for example `github.com/actions/checkout/releases`; pinned by the release's full commit SHA with its tag as a comment (`@3d3c42e… # v7.0.1`), as GitHub's security hardening guide recommends: a tag can be moved, a commit cannot. The tag's commit: `gh api repos/actions/checkout/git/ref/tags/v7.0.1`, then its `object.sha` (an annotated tag: one `git/tags/<sha>` more) |
| PHP and Node themselves     | `php.net/supported-versions.php`, `nodejs.org/en/about/previous-releases`                    |

`composer outdated` never shows a new Symfony **minor**: `extra.symfony.require` in `api/composer.json` (`8.2.*`) makes
Flex filter every Symfony package to that line. Read `symfony.com/releases` for one, and move that pin and the
`symfony/*` constraints together. `composer recipes:update` refuses a tree with changes; run it in a fresh local clone
and carry its diff over.

`composer` and `npm` run in the toolchain containers (`docs/START.md` § 1): `make tools CMD='…'` for PHP, `make web-tools CMD='…'` for Node. Nothing is installed on the host.

## Every pin

### Docker images and runtimes

| Pin | Where | Copies that move with it | How to bump | Watch out for |
|---|---|---|---|---|
| **PostgreSQL** image | `compose.yaml`, service `postgres`, `image:` | none: CI starts this service. The same tag in `infra/postgres/Dockerfile`'s `FROM postgres:`, the backup overlay's image, and in `infra/monitor/compose.yaml`, service `glitchtip-db`, the error tracker's database (**gate**). The major also appears as `serverVersion=` in every database address (`compose.yaml`, `compose.prod.yaml`, `api/.env`, `scripts/onprem/twes`, `scripts/backup/restore-drill.sh`, the `Makefile`; `git grep serverVersion=` finds them all), and in `pg1-path=/var/lib/postgresql/<major>/docker` in `infra/postgres/pgbackrest.conf` (**gate**) | Edit the `image:` line and the Dockerfile's `FROM`. For a new major, also every `serverVersion=` and `pg1-path`, and where backups run, `twes-backup` stops archiving until `pgbackrest --stanza=twes stanza-upgrade` has run in the backup service, then a full backup (`twes-backup full`) | **A major bump does not upgrade your data.** The image keeps its data in `/var/lib/postgresql/<major>/docker` and the volume is mounted at `/var/lib/postgresql`, so PostgreSQL 19 starts an empty cluster next to the 18 one. Your data looks gone, and `infra/postgres/init.sql` runs again. In development, run `make reset`. To keep the data, run `pg_dump` before the bump and `pg_restore` after it. A minor bump (18.6 → 18.7) is a plain restart |
| **pgBackRest** (backups, MIT) | `infra/postgres/Dockerfile`, `ARG PGBACKREST_VERSION` (the PGDG package version for the image's Debian) | none | Change the ARG to a version `apt-cache policy pgbackrest` offers in the image, then `make backup-drill` | Read its release notes (pgbackrest.org/release.html). The database server and the backup service run the same image, so they never differ |
| **restic** (copy of the files and the nightly dump, BSD-2-Clause) | `infra/postgres/Dockerfile`, `ARG RESTIC_VERSION` (Debian's package) | none | Change the ARG to a version Debian offers, then `make backup-drill` | A new repository format version is read by newer restic only: never downgrade after a bump |
| **curl** (the backup steps' heartbeats to the monitor, curl licence, MIT-style) | `infra/postgres/Dockerfile`, `ARG CURL_VERSION` (Debian's package) | none | Change the ARG to a version `apt-cache policy curl` offers in the image (Debian removes a security release's predecessor from its mirror, so a stale pin stops the build), then `make backup-drill` | `scripts/tests/backup-heartbeat.test.sh` holds what each step sends |
| **supercronic** (the backup schedule, MIT) | `infra/postgres/Dockerfile`, two `ADD --checksum=sha256:…` URLs, one per architecture, each in its own stage so a build fetches only its own | none | Change both URLs and both checksums: download each asset, compare its sha1 with the one its release notes publish, then take its `sha256sum` | The build refuses an asset whose checksum differs |
| **rclone** (through which restic reaches a shop's Google Drive, MIT) | `infra/postgres/Dockerfile`, two `ADD --checksum=sha256:…` URLs of its `.deb`, as supercronic's | none | Change both URLs and both checksums, taken from the `SHA256SUMS` of the release | The build refuses an asset whose checksum differs |
| **SeaweedFS** (the drill's stand-in bucket, Apache-2.0, never shipped) | `scripts/backup/drill.compose.yaml`, service `s3` | none | Change the tag, then `make backup-drill` | The drill only: production writes to the instance's own bucket |
| **Trivy** (the weekly image scan, Apache-2.0, never shipped) | `scripts/security/image-scan.sh`, `TRIVY_IMAGE=aquasec/trivy:<tag>@sha256:<index digest>` | none: the workflow names no version of its own | Read the new digest with `docker buildx imagetools inspect aquasec/trivy:<tag>`, set both, then run the script once (`TRIVY_CACHE=var/cache/trivy bash scripts/security/image-scan.sh ghcr.io/<owner>`) | Never through `aquasecurity/trivy-action`, and never a release before reading its advisories: Trivy's releases and its action were compromised in March 2026 (binary 0.69.4, images 0.69.5 and 0.69.6, GHSA-69fq-xp46-6x23). Staying on an old release has its own price: 0.67.2, kept for being older than the compromise, was inside three advisories found later (GHSA-mcj4-mphf-j9ff, HIGH, fixed in 0.71.1). Read `gh api repos/aquasecurity/trivy/security-advisories` for the affected ranges. The script refuses an image not pinned by digest |
| **Distribution registry** (`registry`, the staging check's stand-in for GHCR, Apache-2.0, never shipped) | `scripts/staging/staging-check.sh`, `REGISTRY_IMAGE` | `scripts/onprem/onprem-check.sh`, `scripts/onprem/update-rehearsal.sh`, `scripts/onprem/move-check.sh`, `REGISTRY_IMAGE` (**gate**) | Change every tag, then `make staging-check` | The check only: CI publishes to GHCR |
| **FrankenPHP + PHP** | `infra/api/Dockerfile`, stage `base`, `FROM dunglas/frankenphp:<frankenphp>-php<X.Y>-<debian>` (the `dev`, `tools` and `prod` stages build on it, so it is written once) | PHP `X.Y`: `require.php` in `api/composer.json` (**gate**). Nothing on the host or in CI: the gates run in the `tools` stage | Change the tag. A FrankenPHP-only bump keeps the PHP part | A PHP minor bump: read the PHP migration guide, then run `make gate` (it rebuilds the `tools` image on the new PHP) |
| **PHP extensions** | `infra/api/Dockerfile`, stage `base`, `RUN install-php-extensions …` | the RC lane's `infra/api/rc.Dockerfile` installs every one of them too, and may add what FrankenPHP builds in (**gate**); the tools image builds on `base`, so the gates run on the same extensions | Add or remove the name in both files | `ext-*` in `api/composer.json` `require` declares what the code needs. Keep the two lists coherent |
| **Composer** | `infra/api/Dockerfile`, stage `base`, `COPY --from=composer:<v>` | `infra/api/rc.Dockerfile`'s copy (**gate**); the `tools` stage builds on `base` | Change the tag in both files | — |
| **The RC lane's PHP** | `infra/api/rc.Dockerfile`: `FROM php:<X.Y>-rc-cli-<debian>` and `mlocati/php-extension-installer:<v>` (the installer FrankenPHP's image carries) | none: a moving tag on purpose, it follows PHP's release candidates | Once the API is on that PHP, move the tag to the next release's `-rc` (or leave it, if none is announced yet); `RC_SYMFONY` in `scripts/rc-lane/rc-lane.sh` (default `8.3`) moves to the next Symfony minor once the API is on it | `make rc-lane`, or the `rc-lane` workflow by hand; read `var/rc-lane/summary.md` (the run's summary on GitHub) |
| **Node** | `infra/web/Dockerfile`, `FROM node:<X.Y.Z>-alpine` (full version) | the same full version in `infra/web/tools.Dockerfile`'s `FROM node:<X.Y.Z>-trixie-slim` (**gate**), and the major in `web/.nvmrc` and `engines.node` in `web/package.json` (**gate**) | A patch: the two Dockerfiles. A new major: those and the other two | The gates run on the tools image's Node, the app on the image's: the gate refuses the two to differ |
| **Docker CLI** (inside the `tools` image) | `infra/api/Dockerfile`, stage `tools`, `COPY --from=docker:<v>-cli` (two lines: the CLI and the Compose plugin) | the second line (**gate**) | Change both tags together, then `make tools-image` | Only the gates that start containers use it (`compose-log-rotation`, `forwarded-proto`, `access-log`, `live-proxy`); keep it near the host daemon's version |
| **nginx** | `infra/web/Dockerfile`, `FROM nginx:<v>-alpine-slim` | none | Change the tag, keeping `-alpine-slim` | Config lives in `infra/web/nginx.conf`. Check the WebSocket proxy (`/connection/websocket`) still upgrades. The slim variant has the full one's compiled-in modules (`nginx -V`: `sub_filter`, gzip, realip) but none of its dynamic ones (image_filter, xslt, geoip, njs, acme): a `load_module` added to the configuration needs the full image back, and the libraries it brings (the full 1.31.7 carried three HIGH findings, the slim none) |
| **Centrifugo** | `compose.yaml`, service `centrifugo`, `image: <name>:<tag>@sha256:<index digest>` (**gate**: a started third-party image by tag and digest, `release-overlay.sh`) | none | Change the tag and the digest together (see "A third-party image's digest" below) | A major can rename `CENTRIFUGO_*` settings: read its migration notes. The realtime e2e scenarios prove it |
| **Gotenberg** | `compose.yaml`, service `gotenberg`, `image: <name>:<tag>@sha256:<index digest>` (**gate**, as Centrifugo) | none | Change the tag and the digest together (below) | Look at a rendered invoice PDF, not only the tests: a renderer change moves margins (`api/tests/Unit/Shared/Infrastructure/PdfTemplateMarginsTest.php`). Check its `command:` flags still exist in the new version (`docker run --rm <image> gotenberg --help`): Gotenberg refuses to start on one it no longer knows, and `make deploy-check` proves what they shut in. `make gate-api` starts it, and `FacturXTest`'s compliant case has its own validator judge a real Factur-X it made: a route or field it renames reds there |
| **Mailpit** | `compose.yaml`, service `mailpit` | none | Change the tag | Development-only mail catcher, behind the `mailpit` profile: no shop or server starts it, so it keeps a tag alone |
| **Caddy** | `compose.yaml`, service `lan`, `image: caddy:<tag>@sha256:<index digest>` | The deploy overlay's edge, `compose.deploy.yaml`, service `edge`, a shop's, `compose.onprem.yaml`, service `edge`, its edge on the internet, `compose.onprem-public.yaml`, service `public-edge`, and the monitor's, `infra/monitor/compose.yaml`, service `edge`, tag and digest alike (**gate**) | Change the five lines' tag and digest together (below) | In development the HTTPS door for a phone (`infra/lan/Caddyfile`), proved by the phone-pairing e2e run locally; in a deployment the edge (`infra/edge/Caddyfile`), proved by `make deploy-check` (docs/START.md § 14). Read Caddy's release notes for its handling of `X-Forwarded-*` and `Strict-Transport-Security` |
| **Gatus** (the monitor, Apache-2.0) | `infra/monitor/compose.yaml`, service `gatus`, `image: <name>:<tag>@sha256:<index digest>` (read by the weekly image scan) | none | Change the tag and the digest together (below), then `make monitor-check` | Runs on the monitor's own machine (docs/START.md § 15). Read its release notes for changes to the configuration keys `infra/monitor/gatus.yaml` uses (`ui.hide-*`, `external-endpoints`, `heartbeat`, the email and Telegram alerts); `scripts/gates/monitor-config.sh` reads that file |
| **GlitchTip** (the error tracker, MIT) | `infra/monitor/compose.yaml`, service `glitchtip`, `image: <name>:<tag>@sha256:<index digest>` (read by the weekly image scan) | none | Change the tag and the digest together (below), then `make monitor-check` | Started with `bin/start.sh` and no Valkey; its migrations run at start and go one way (7.0 squashed its history and is reached only from 6.x): on a monitor that holds errors, `pg_dump` its `glitchtip-db` first. Read its release notes for the settings the compose file names (`ENABLE_USER_REGISTRATION`, `ENABLE_ORGANIZATION_CREATION`, `VALKEY_URL`, `GLITCHTIP_RETENTION_DAYS`) and for the models `infra/monitor/bootstrap.py` uses. A name GlitchTip retires is ignored with a warning and its default applies (7.0 renamed the retention, which would have fallen to 90 days): `scripts/gates/monitor-config.sh` refuses the retired names its `RETIRED` list copies from the release's `glitchtip/startup.py`, and `make monitor-check` fails on the warning and reads the applied values back |

#### A third-party image's digest

Every third-party image a shop or a server starts (Caddy, Gotenberg, Centrifugo) is named by its tag **and** its index
digest, `caddy:2.11.9-alpine@sha256:…`. A tag is resolved on each machine when it pulls, and its publisher may rebuild it
in place (Docker's official tags are), so two shops on one signed release could run different edges, neither the bytes
staging ran. The digest fixes them, and the signed release tag fixes the commit that names them.
`scripts/gates/release-overlay.sh` refuses a started service on a third-party image without both.

Take the **index** (manifest list) digest, never one platform's manifest, so an arm64 machine finds its own image:

```sh
docker buildx imagetools inspect caddy:<new tag>     # the "Digest:" line under "MediaType: …index…" or "…manifest.list…"
```

Write `<name>:<tag>@sha256:<that digest>` in every copy, then `make gate-licences`. The weekly image scan
(`.github/workflows/image-scan.yml`, `scripts/security/image-scan.sh`) says when a pinned image, or one of our three at
`:master`, has a CRITICAL or HIGH with a fix that `.trivyignore` does not hold: that is when to move it, or to triage
the finding into `.trivyignore` with its verdict and an `exp:` date.

#### A maintainer's own advisory

`composer audit` and `npm audit` read GitHub's reviewed database, which an advisory a maintainer publishes on its repository reaches only
once GitHub reviews it (API Platform's and webauthn-framework's of November 2026 never did). The weekly read
(`.github/workflows/advisory-feeds.yml`, `scripts/security/advisory-feeds.sh`, by hand `make advisories` with `gh`
signed in) reads the published advisories of every repository a package of `api/composer.lock` or `web/package-lock.json` comes
from, and fails on one reaching a locked version that `.advisoryignore` does not hold: take the fixed release, or triage it there with its
verdict and an `exp:` date. An advisory naming no package of the lock's kind (nothing given as affected, or filed under « other »),
no range, or a range in words (« 5.x (confirmed on 5.3.1) »; the forms people type by hand, `7.0.0 < 7.29.1; 8.0.0 < 8.10.2` among them, are read)
fails the run too, until a person reads it and writes there, « read by hand », whether it
reaches ours; so does a repository whose answer is not a list of advisories. A package whose repository is a split of a monorepo (its issues switched off, as Symfony's
components and polyfills, webauthn-lib, async-aws's clients) has its advisories on the monorepo: a new dependency from
such a family adds the monorepo to the script's `extra` list.

npm's lock names no repository, so the read asks npm's registry which one each package says is its own. A package naming
none on GitHub, or one that does not answer, fails the run by its name: write its line in
`scripts/security/npm-repositories.txt`, the right repository, or `-` when its maintainer publishes no list to read, with
the reason. The run tells each such gap every week; on 2026-12-26 there were two, of 580 packages and 310 repositories.

#### A runtime's own advisory

No package audit reads a runtime built from its own sources: php-src publishes for `ext-session`, which no lock holds,
and the api image's PHP rides on FrankenPHP's tag. The same weekly workflow's `runtimes` job
(`scripts/security/runtime-advisories.sh`, by hand `make runtime-advisories`, which pulls the images) reads the version
each published image at `:master` carries (PHP and FrankenPHP with its Caddy from the api image, nginx from the web image,
PostgreSQL from the database image, the proxy's Caddy by the digest the compose files pin; Node from the web build's pin,
as the web image carries none) and fails on: a php-src GitHub advisory whose range holds our PHP, a security release of
PHP's branch or Node's major newer than ours (triaged as `php-<release>` or `node-<release>`), a postgresql.org advisory whose fixed release of our major is past ours, an
nginx.org advisory whose vulnerable range holds ours, or a Caddy or FrankenPHP GitHub advisory whose range does. Take the
release, or triage it in `.advisoryignore`.
A push that moves a pin reads PHP, FrankenPHP, nginx and PostgreSQL from the base images its own Dockerfiles name instead
(`--tree`): `:master` still holds the images published before it.
The two pages it scrapes must read as at least as many advisories as they held (postgresql.org 60, nginx.org 50): fewer
means the page changed, and the run fails rather than reading a quiet week.
The binaries shipped beside the runtimes are read the same way, their own GitHub advisories by range against the version
their file pins (Trivy reads only their Go dependencies): Centrifugo and Gotenberg from `compose.yaml`, mailpit (development
only) from `compose.yaml`, Gatus from `infra/monitor/compose.yaml`, supercronic and rclone from `infra/postgres/Dockerfile`; a pin the
files no longer name fails the run. A Go advisory's entry for another major (a package named `…/v7` while ours is 9) is
another product line and left alone; a range written in words (« v2.4.0 and later », « all ») fails the run until a
person reads it and writes the verdict, « read by hand », in `.advisoryignore`. GlitchTip, on the monitor machine, publishes on GitLab and is not read: Trivy reads
its packages, and its own releases are read by hand when its pin moves.

### Frameworks and packages

| Pin | Where | Copies that move with it | How to bump | Watch out for |
|---|---|---|---|---|
| **Symfony** (minor, e.g. 8.1) | `api/composer.json`: `extra.symfony.require` | every `symfony/*` pinned `X.Y.*` in `require` and `require-dev` (**gate**) | Edit all of them, then `make tools CMD='cd api && composer update "symfony/*" --with-all-dependencies'`, then `composer recipes` to see recipe updates (`composer recipes:update <package>` applies one) | Read Symfony's `UPGRADE-X.Y.md`. Clear deprecations first: `bin/console debug:container --deprecations`. `symfony/flex`, `symfony/monolog-bundle` and `symfony/maker-bundle` version separately. A recipe new to the tree is applied by the update itself: read each file it writes against the tree's own configuration before keeping it (8.2's `symfony/security-csrf` recipe adds the form sign-in's CSRF token ids, which this API turns off for one header token, `framework.yaml`); a declined recipe's files are deleted and its `symfony.lock` entry kept, or the next update writes them again. Symfony writes `config/reference.php` and, since 8.2, `config/schema.json` at every debug boot: both are ignored |
| **API Platform, Doctrine, other PHP packages** | `api/composer.json` → `api/composer.lock` | none | `make tools CMD='cd api && composer update <package> --with-all-dependencies'`. `bump-after-update` is on, so `composer.json` is rewritten to the new floor | After an API Platform update: `bin/console cache:clear` **and** `bin/console cache:pool:clear --all` (also `--env=test`), or the OpenAPI export stays stale (the Lessons (CLAUDE.md and `.claude/rules/`)) |
| **Sentry's SDK** (`sentry/sentry-symfony`, MIT) | `api/composer.json` → `api/composer.lock` | none | `make tools CMD='cd api && composer update "sentry/*" -W'`, then `make notices` | Production only (`config/packages/sentry.yaml`, `when@prod`), reaching GlitchTip through Monolog alone with every listener of its own off. Read the release notes for `before_send`, `send_default_pii` and the HTTP timeouts that file sets; `ErrorReportingConfigTest` reads them. Then `make monitor-check`, which proves GlitchTip still takes what the new SDK sends |
| **PHPStan, PHPUnit, php-cs-fixer** | `api/composer.json` `require-dev` | none | `make tools CMD='cd api && composer update <package> -W'` | A new PHPStan or php-cs-fixer version may add rules: fix what it reports, do not baseline it |
| **Angular** (major, e.g. 22) | `web/package.json`: every `@angular/*` | all `@angular/*` share a major (**gate**). `angular-eslint` follows Angular's major (**by hand**) | `make web-tools CMD='npx ng update @angular/core @angular/cli @angular/cdk @angular/material'`, one major at a time. It runs the official migrations. Then `make web-tools CMD='npm install angular-eslint@<same major>'` | `typescript` must stay in the range Angular supports: `ng update` says so |
| **Other npm packages** | `web/package.json` → `web/package-lock.json` | none | `make web-tools CMD='npm install <package>@<version>'` | `@ngx-translate/core` and `@ngx-translate/http-loader` bump together, as do `eslint` and `@eslint/js`, and `tailwindcss` and `@tailwindcss/postcss`. `@hey-api/openapi-ts` generates the API types: the types are gitignored, so after a bump `make gate-web` (which regenerates them and builds) is what shows a changed shape |
| **zxing-wasm** (the camera's barcode decoder) | `web/package.json`, pinned exactly (see `make versions`) | `web/src/third-party/zxing-reader/COMPONENTS.json`: `version` and `integrity` must equal the lock's (**gate**) | Read the new tarball first: the zxing-cpp commit it builds (`ZXING_CPP_COMMIT`) and what that compiles in, as `var/claude/decoder-licence.md` did. Then `make web-tools CMD='npm install --save-exact zxing-wasm@<v>'`, update the manifest's version, integrity, `audit` line and components, and `make notices` | The licence gate refuses a bump the manifest has not caught up with, on purpose: a new wasm is unread code. Import `zxing-wasm/reader` only, never the bare package (its default is the full build with the writer) |
| **material-symbols** (the icon font) | `web/package.json` | `web/src/app/shared/icons/icons.ts`, the icons the font is cut to (**gate**: `scripts/gates/icons-declared.sh`, and the `IconName` type) | `make web-tools CMD='npm install material-symbols@<v>'` | The next build cuts the new font by itself (`web/scripts/subset-icons.mjs`). An icon renamed or dropped upstream fails the build, naming it: pick its new name in `icons.ts` and where it is used |
| **PowerShell and PSScriptAnalyzer** | `infra/powershell/Dockerfile`: `FROM mcr.microsoft.com/dotnet/sdk:<X.Y>-<ubuntu>@sha256:…` (PowerShell comes with the .NET SDK) and `ARG PSSCRIPTANALYZER_VERSION` | none | Read the new digest with `docker buildx imagetools inspect mcr.microsoft.com/dotnet/sdk:<X.Y>-<ubuntu>`, set both, then `make gate-powershell`, which builds the image anew because its name carries the Dockerfile's hash (CI's cache key is the same file) | A new analyzer rule may find something in `install.ps1`: fix it there, the gate takes no exception |
| **Playwright** | `web/package.json`: `@playwright/test` | `ARG PLAYWRIGHT_VERSION` in `infra/web/tools.Dockerfile`, which installs the system libraries for that browser build (**gate**: it must equal `web/package-lock.json`) | `make web-tools CMD='npm install -D @playwright/test@<v>'`, set the ARG, then `make web-tools-image` | `make e2e` downloads the new Chromium and WebKit into `var/cache/ms-playwright` on its next run |
| **GitHub Actions** | `.github/workflows/*.yml`: every `uses: <action>@<the release's full commit SHA> # <tag>` | the same action at the same commit in each workflow (**gate**: `scripts/gates/action-pins.sh` refuses a tag, a short SHA, or one action at two commits) | Read the release's commit (see "Find what is out of date"), then change the SHA and the tag comment in every workflow | Read the action's release notes: a major can drop or change inputs |

### Not pinned here on purpose

- **The operating system inside the images** (`-trixie`, `-alpine`) comes from the image tag. Moving it, say to
  a newer Debian, is a tag change like any other.
- **`install-php-extensions` itself** ships inside the FrankenPHP image, so it moves when that tag moves.
- **The host has no PHP or Node to pin**: the toolchain runs in the images above (`docs/START.md` § 1).
- **CI's runner** (`runs-on: ubuntu-latest` in every workflow): every job runs its tools in the images above, so the
  runner brings only Docker and git, and GitHub moves it forward.
- **Docker on a shop's computer**: `scripts/onprem/wsl-engine.sh` installs Docker Engine from Docker's signed apt
  repository, and `scripts/onprem/install.ps1` Docker Desktop through winget, each its newest release. A shop then takes
  Docker's security fixes without waiting for a release from us; the price is that a new Docker reaches a shop untested
  by us. `make onprem-check` runs on this machine's Docker before each tag (developer ruling, 2026-11-05).

## After every bump

Run these in order. Each one catches something the one before it cannot:

```sh
make notices                          # THIRD-PARTY-NOTICES.md regenerated from the lock files (commit it)
make gate-licences                    # licences permitted, every pin's copies agree, headers, gate self-tests
make gate                             # + API gate (style, PHPStan, PHPUnit on PostgreSQL) + web gate (lint, tests, build)
docker compose up -d --build --wait   # the images actually build and come up healthy
make e2e                              # a real browser through the rebuilt stack
```

`make gate-api` starts the PostgreSQL service itself. A green `make gate` now runs on the toolchain images (the same PHP
as the API image, the Node of the web build's pin), but the last two steps are still the only proof that the **runtime**
images build and come up healthy.

## Adding a new pin

A new image, service or runtime gets a row in the right table above. If its version is also written anywhere else,
add that pair to `scripts/gates/version-pins.sh`, with a case in `scripts/gates/tests/version-pins.test.sh` that
fails when the copies disagree. Otherwise the new copy can drift silently.
