---
paths:
  - "infra/**"
  - "compose*.yaml"
  - "scripts/deploy/**"
  - "scripts/onprem/**"
  - "scripts/release/**"
  - "scripts/backup/**"
  - "scripts/monitor/**"
  - "scripts/staging/**"
  - "docs/START.md"
  - "docs/RUNBOOK.md"
  - "docs/UPDATE.md"
  - "TODO.md"
  - ".github/**"
---
# Images, deploying, a shop's computer, the monitor, backups — twes-in

What a session needs while working in those folders, beside CLAUDE.md, which keeps the process, the licensing
invariants, git, the commands and the lessons that apply before any file is read. A new lesson of this area goes at
the end of § Lessons here.

## Where things live

- `infra/api/Dockerfile` — FrankenPHP in worker mode in every target; two targets over one `base`: `dev`
  (`compose.yaml`, `make up`, CI's e2e) and `prod` (`compose.prod.yaml`, CI's `prod-image`: `php.ini-production`,
  `infra/api/conf.d/20-app.prod.ini` with preload, no dev packages, the cache warmed at build; `docs/START.md` § 10).
  PHP settings for every mode: `infra/api/conf.d/10-app.ini`.
- Backups (`docs/START.md` § 13): `compose.backup.yaml`, an opt-in layer over the production compose, builds the database
  from `infra/postgres/` (the same PostgreSQL plus pgBackRest, restic, supercronic; `pgbackrest.conf`, `backup/twes-backup`,
  `backup/crontab`) and adds the `backup` service; `make backup-drill` (`scripts/backup/restore-drill.sh`, compose project
  `twes-drill` only) restores from a stand-in bucket into empty volumes (`DRILL=local` a shop's folder and its bucket, `DRILL=drive` its copy on a Google Drive a folder plays, `drill-drive.compose.yaml`), as CI's `restore-drill` workflow does weekly.
  `BackupOverlayTest` pins the loss window and the encryption. The weekly `verify` reads the stored data back (a bucket's
  files in four parts), the hourly `archive-check` looks for a hole pgBackRest left without a word, and `offsite-check`
  reads one part in 28 of a shop's off-site copy a day. The files are copied hourly (`files`), the dump goes from `pg_dump` into
  restic without ever lying on a disk (two snapshots, `/twes.dump` then `/files`, so a reader names its `--path`), and `yearly`
  makes one archive a calendar year in a repository of its own, kept ten years, which `prune-offsite` refuses.
- Deploying (`docs/START.md` § 14): `compose.deploy.yaml` over compose.yaml + `compose.prod.yaml` + `compose.backup.yaml`
  adds the Caddy edge (`infra/edge/Caddyfile`: automatic certificates, HSTS for the host alone; every Caddy of the tree, the api's
  FrankenPHP included through `infra/api/log-filter.caddy`, writes a link's token [token] in its logs, `infra/edge/tests/token-free-logs.test.sh`), the only service that
  publishes a port, and derives every address from `TWES_HOST`; every value is required and comes from one file outside
  the checkout, written once by `scripts/deploy/new-instance.sh` (`--staging` for staging's) and handed to compose by
  `scripts/deploy/deploy.sh`, which refuses anything but a clean checkout, adds `compose.files-bucket.yaml` to a server whose values say
  `FILES_STORAGE=s3` (its key a compose secret; a shop is refused it) and takes a mode: `--release` (production: an
  annotated `vYYYY.MM.DD.N` tag naming the three images by digest, written by `scripts/release/tag-release.sh`
  (`make release-tag TAG=… COMMIT=…`, any commit master published; `make point-master COMMIT=…` moves staging's `:master`
  by hand, `scripts/release/point-master.sh`), started
  over `compose.release.yaml` with nothing built), `--staging <release file>` and `--build` (self-hosted, built from the
  tag). CI's `publish` job (`scripts/release/publish.sh`, behind the repository variable `PUBLISH_IMAGES`) pushes the
  images to GHCR by commit and moves `:master` forward only; staging pulls it with `scripts/deploy/staging-follow.sh`
  (`infra/staging/`, a systemd timer). Each digest deployment is written down in `releases/` beside the values.
  Procedures, each marked tried or untried: `docs/RUNBOOK.md`. `make staging-check` (`scripts/staging/`, compose project
  `twes-staging-check`, a registry on 127.0.0.1:5099) proves the road and the secret rotations on this machine. The first operator: `app:seed --without-company
  --operator-password-stdin`. `scripts/gates/deploy-overlay.sh` holds the overlay's shape in CI; `make deploy-check`
  (`scripts/deploy/deploy-check.sh`, compose project `twes-deploy-check` only, CI's `deploy-check` workflow) boots it and
  asks the edge for HSTS, the redirect, a sign-in, the socket and the client address.
- A shop's own computer (`docs/START.md` § 16): `compose.onprem.yaml` (its edge, `infra/onprem/Caddyfile`, which answers private addresses and the network around `LAN_HOST` alone,
  `infra/onprem/tests/shop-network-only.test.sh`: https://localhost
  for passkeys and https://<its network address> through an authority of its own, whose `root.crt` plain HTTP serves),
  `compose.backup-local.yaml` (backups in its own folder, run when due, `BACKUP_SCHEDULE=due`) and
  `compose.backup-offsite.yaml`, or `compose.backup-drive.yaml` for the shop's Google Drive (restic through rclone; `lib/offsite.sh`,
  whose code a person types on a phone; the developer's nightly pull of it, `scripts/backup/pull-drive-copy.sh`); values from `scripts/deploy/new-instance.sh --onprem`, `TWES_INSTALL=onprem`. Everything
  runs through `scripts/onprem/twes` (install, start, update with its backup and rollback, policy, offsite, tick, status,
  restore-commands, pin-key, tailscale on, off and status (`scripts/onprem/lib/tailscale.sh`: Tailscale on the computer answers its own name
  and passes requests to a loopback door of the edge, `compose.onprem-tailnet.yaml`, added only while `TAILNET_HOST` is given), public on, off and status (`scripts/onprem/lib/public.sh`: an
  edge of its own for the internet, `compose.onprem-public.yaml` and `infra/onprem/public.Caddyfile`, added only while `PUBLIC_HOST` is given), export and verify-export (`scripts/onprem/lib/export.sh`), escrow and escrow verify (`lib/escrow.sh`: the keys sealed apart, the tick asking weekly until a copy is proved), yearly (`lib/yearly.sh`: the year's archive on a drive, the tick asking monthly until it is made), rehearse (`lib/rehearse.sh`: a release tried on a copy of the latest backup beside the installation, closed by `compose.rehearsal.yaml`; its proof is asked for by `tag-release.sh`), import (`lib/import.sh`), recover (`lib/recover.sh`: a lost computer's shop from its escrow and its backups, made ready by `deploy.sh --prepare`, the folder by `twes-backup bring-back` or `folder-check`, everything restored before anything starts), reset (`lib/reset.sh`), schedule: Linux's systemd units; test `scripts/tests/twes.test.sh`), which reaches the stack
  through `deploy.sh --compose`. A rollback to a release older than a support grant's named operator ends those grants first
  (`lib/end-named-grants.sql`, docs/RUNBOOK.md « Release to the shops »); their owners are told at the next start of a release
  with the words (`app:support-access:tell-ended`). A release is taken only from a tag `scripts/release/tag-release.sh` signed, verified
  against the key pinned at install (`infra/onprem/release-key.asc`, the developer's public key, pinned once its
  fingerprint is confirmed). Windows: `scripts/onprem/install.ps1` (WSL, then `-Engine Desktop`, Docker Desktop and the
  `\twes-in\` start and tick tasks, or `-Engine Wsl`, Docker Engine inside Ubuntu through `scripts/onprem/wsl-engine.sh`,
  systemd's units and the `keep` task; the checkout verified against the fingerprint the installer carries before
  anything from it runs, its `$verify` line run by twes.test.sh, `twes install`, the authority trusted; ASCII only;
  `make gate-powershell`, part of `make gate-licences`, parses it, runs PSScriptAnalyzer and its `.wslconfig` editing in
  `infra/powershell/`'s image, the .NET SDK's, which is where Microsoft ships PowerShell now; built once per Dockerfile,
  `make ps-tools-tag` its name, and kept in CI's cache, since PowerShell Gallery fails now and then). `make onprem-check`
  (`scripts/onprem/onprem-check.sh`, compose project `twes-onprem-check`, ports 80 and 443, about ten minutes; CI's
  `onprem-check` workflow, weekly and on a shop's paths) installs,
  rolls back, restores and refuses an unsigned tag for real; the restore steps are docs/RUNBOOK.md « Restore a shop »,
  releasing to shops « Release to the shops ». `make move-check` (`scripts/onprem/move-check.sh`, compose projects
  `twes-move-check-from` and `-to`, 80 and 443, CI's `move-check` workflow beside `onprem-check`) exports a shop, takes it
  down and imports it on a clone where nothing was deployed, killed once in its checks and taken again. `make update-rehearsal FILES=<a shop's five import files> [FROM=<tag>]
  [TO=<commit>]` (`scripts/onprem/update-rehearsal.sh`, compose project `twes-update-rehearsal`, 80 and 443, about
  twenty minutes, never beside `make onprem-check`) takes the update that shop will take on its own files before each
  tag: the release out installed by `twes update`, the files imported, the commit taken by `twes update`, every table,
  the products list and the migrations read back. The three ask `scripts/lib/edge-ports.sh` first, which names whoever
  listens on 80 or 443 at any address: on some hosted runners it is GitHub's own proxy, and the job is run again.
- The monitor (`docs/START.md` § 15), on a machine of its own: `infra/monitor/compose.yaml` (Gatus reading `/api/health/deep`
  with `MONITOR_TOKEN` and taking the backups' heartbeats, alerting by mail and Telegram on a public page whose lines hide
  their details, `gatus.yaml`; GlitchTip all-in-one with no Valkey and its PostgreSQL; a Caddy edge), values from
  `scripts/monitor/new-monitor.sh`, started by `scripts/monitor/monitor-up.sh` (its digests of files and secrets), the secrets as
  compose secrets (GlitchTip through `sh /twes-secrets`, any `exec` there too; Gatus, which has no shell, through the one-shot
  `gatus-config`), the instance's project and DSN from `infra/monitor/bootstrap.py`. The API reports
  errors through `sentry/sentry-symfony` in prod only, through Monolog, scrubbed by `Shared/Infrastructure/ErrorReporting/
  ScrubPersonalData`; the web posts its own to `POST /api/client-errors` (`shared/errors/`). A heartbeat name carries no
  accent (Gatus takes none for one). `scripts/gates/monitor-config.sh` holds the monitor's shape; `make monitor-check`
  (`scripts/monitor/monitor-check.sh`, compose projects `twes-monitor-check` and `twes-monitor-check-app`, CI's
  `monitor-check` workflow) boots a deployment and a monitor side by side and reads Gatus and GlitchTip back.

## Gates (`scripts/gates/`)

  - `compose-log-rotation.sh` (every service of every installation, a server, a shop, development live and from the images, and the monitor, rotates its output, 10 MB × 5, through the `*logging` anchor, read from each one's merged configuration as `compose-restart.sh` reads it; a layer gone from where it was reds)
  - `compose-restart.sh` (every service of a server, a shop, development live and from the images, and the monitor says `restart: unless-stopped` if it runs or `"no"` if it does a job and exits: development's api once died of a PHP fault and stayed down while its workers came back)
  - `compose-init.sh` (every service of a server and a shop that archives its WAL runs under an init, `init: true`: as PID 1 postgres took the failed exit of pgBackRest's asynchronous archive-push child for a crash and cut every connection, every 12 seconds while the bucket was unreachable; the restore drill also fails on any such reset)
  - `version-pins.sh` (every copy of a version pin agrees, `docs/UPDATE.md`)
  - no gate, a weekly list: `scripts/outdated.sh` (`make outdated`, the `outdated` workflow) reads what is newer than each pin from its registry; `.outdatedhold` holds what cannot be taken yet, dated
  - `host-tools.sh` (CI names no `setup-php` or `setup-node`, and no step of it, one line or a block, runs `php`, `composer`, `npm`, `npx`, `node`, `bin/console` or anything under `vendor/bin` as a command of its own; the Makefile does only inside an `in-*` target. A command is read where the shell starts one, past make's `@`, `-`, `+` and the variables set for it, past what only starts another (`sudo`, `timeout`, `nice`, `env`, `xargs`, with their options) and in the script a host shell is handed (`bash -c`); what docker, make or a wrapper macro is handed runs in the container)
  - `action-pins.sh` (every action a workflow uses is pinned by its release's full commit SHA, the tag as a comment, and every use of an action by the same one, `docs/UPDATE.md`)
  - `release-lane.sh` (every workflow a push to master runs also runs on a release's branch, `release/**`, where a patch for the shops is built)
  - `docs-gates-paths.sh` (the paths `ci.yml` skips, its `paths-ignore`, are exactly those `decision-stamps.yml`, the `docs-gates` workflow, runs `make gate-docs` on: a docs-only push still meets every gate that reads those files, the Decisions Log stamps and coming-texts' roadmap rows among them)
  - `workflow-paths.sh` (a workflow run on a push to the paths it lists lists the script it runs and every file of the tree that script names, a compose layer, a script it calls: `restore-drill` once left out the `compose.yaml` it composes; a document, a comment and the cloud's CA layer aside; a floor of 7 workflows)
  - `build-extra-ca.sh` (every downloading RUN of a Dockerfile under `infra/` mounts the optional secret `extra_ca`, a proxy's CA added for that step only and in no layer; no file saying how something runs switches a TLS check off: the root's compose files and Makefile, everything under `infra/`, `scripts/` and `.github/`, and npm's, Composer's and the API's settings, tests aside, each command read with its continued lines, and a file it cannot read is a problem; `compose.extra-ca.yaml` hands it to every built service and the Makefile to every `docker build`, only when `CCS_EXTRA_CA_FILE` names a file, and mounts the file read-only into every `tools`-profile service for its runs, with the five variables naming it (OpenSSL, Node, Composer, Python, and git's `GIT_SSL_CAINFO`); every Makefile `docker run` carries `$(EXTRA_CA_RUN)`, the same mount, unless it says `--network none`; every script under `scripts/` building through compose with files of its own adds `compose.extra-ca.yaml` where `CCS_EXTRA_CA_FILE` names a file, after its last `COMPOSE_FILE=`, or says `# extra-ca: <why>` (a floor of 7); `scripts/security/image-scan.sh` hands Trivy the file itself; nothing switches a TLS check off; `compose.extra-ca.yaml` names only services `compose.yaml` defines, and `compose.live-extra-ca.yaml`, which the Makefile adds beside `compose.live.yaml` only, gives what only the live file builds its secret and hands the CA at run time to every live service downloading as it starts, a mounted start script found by itself, an image's own declared in `IMAGE_STARTS` (the web, also run as the host user), at least three)
  - `monitor-config.sh` (the monitor's compose: only its edge publishes, every value required but the two it lists with why each has a default, sign-up closed, every Gatus line hidden and alerting, a backup's heartbeat at the first failure (`*heartbeats`), no token written out, its heartbeats the backups' own)
  - `deploy-overlay.sh` (only the deploy edge publishes a port, every address derived from `TWES_HOST`, every value required, HSTS for the host alone, Gotenberg shut in as `lib/pdf-renderer.sh` says: no JavaScript, no URL but its own files, on an internal network only the api and the workers join)
  - `onprem-overlay.sh` (a shop's installation merged as `deploy.sh` merges it: only its edge publishes, on 80 and 443, and, once `TAILNET_HOST` is given, on localhost and `LAN_HOST` alone, since Tailscale holds 443 of its own address, with Tailscale's door on 127.0.0.1:8446, the one site that believes the client address it is told, and, once `PUBLIC_HOST` is given, an edge of its own for the internet on 8447 of localhost and `LAN_HOST`, which answers that name alone, with HSTS and a public authority's certificate, and marks its visitors for nginx to hold back, no port of any of them on an IPv6 address, passkeys bound to localhost and links to `LAN_HOST`, every secret a compose secret, Gotenberg shut in as on a server; its edge's certificates, and development's phone door's, last through a night asleep and are made again at every start; every value the files require and every secret they mount is one the newest release's installer wrote, or one `infra/onprem/values.defaults` fills, which `deploy.sh` adds to a shop's old values file on an update)
  - `tailnet-policy.sh` (the shop's Tailscale policy, `infra/onprem/tailnet-policy.hujson`, pasted whole into its admin console: the application on 443 to whoever is signed in, a shell on 22 to the maintainer's group, both on the tagged computer, nothing else, no section it does not read, its own tests denying the rest, no person's address)
  - `release-overlay.sh` (`compose.release.yaml` makes every service on a built image run the published one by the digest given, building nothing on the server, each digest required, and every third-party image a server or a shop starts is named by tag and index digest)
  - `secrets-overlay.sh` (a reading of a merged configuration that stops reds, never « nothing found »; every installation's secrets reach their containers as compose secrets, files under `/run/secrets`, never an environment: no value of the installation written in its merged configuration, every one from a variable of the values file, each mounted where its tool reads it (the api image through `Shared/Infrastructure/Secrets/ContainerSecrets`, loaded with Composer's autoloader so an exec'd console reads them too; the others through `infra/postgres/twes-secrets`, which a `docker compose exec` into them must name, as `twes-backup` does itself), no api-image environment holding a variable its secrets set, not even empty, since FrankenPHP's workers read the environment over what was set at boot (the addresses are `DATABASE_URL_TEMPLATE` and its migration twin, the passwords as placeholders), the owner's password to postgres and migrate alone; every service mounting a secret labelled `twes.secrets-digest`, the digest of the values `deploy.sh` hands compose, since Compose keeps a running container whose secret's value alone changed; every service mounting a file from the checkout (a Caddyfile, the shim, a live entrypoint) labelled `twes.mounts-digest`, the digest `scripts/deploy/mounts-digest.sh` makes of those files, which `deploy.sh`, `make up` and the monitor's start hand compose, since a checkout writes the file anew and the mount keeps the old one, read from a server's, a shop's, development's and the monitor's files; `deploy.sh` refuses a secret left empty, which compose would start with nothing mounted, and `make deploy-check` and `make onprem-check` read every running container's environment for the values, `scripts/deploy/secrets-stay-files.sh`)
  - `git-pipe-readers.sh` (in a shell script under `scripts/` or `infra/` setting pipefail, no git listing is piped into a reader that leaves early, `head`, `grep -q`, `-m`, `-l` and their long forms: past one write of git's output (about 4 KB, some 300 release tags) the reader closes the pipe, git dies of SIGPIPE, 141, and pipefail makes it the line's failure, which stopped `twes update`; read it whole, `sed -n 1p`, or say `# pipe-read: <why>` on the line or the one above; a floor of 302 scripts)
  - `php-snippets.sh` (no line of the Makefile, or of a script, workflow or compose file under `scripts/`, `infra/` and `.github/`, names an application class, `App\Kernel` or `App\Identity\…`: what a `php -r` runs, there or through a helper, no PHPStan reads and no test runs; a script reaches the application through a console command the suite runs; a comment line is not read; the shop's own command and every script with no extension included, known by its first line; a floor of 205 files)
  - `production-image.php`, run inside the production api image by CI's `prod-image` job

## Lessons

- The images build from the WORKING TREE (`COPY api/ ./`), untracked files included: proving a bring-up from a dirty
  tree tests the work in progress, not HEAD. Prove it from `git worktree add <tmp> HEAD` (2026-09-19, `ImportExport/` WIP).
- `tests/Architecture/ComposePortsTest` reads `compose.yaml`: run it after any compose edit, not only before. And a plain
  `docker compose up` rebuild drops what `make up` exports (`LAN_ORIGIN`): bring the stack back with `make up` (2026-09-23).
  `docker compose up <service>` also recreates what it depends on from `compose.yaml` alone, out of live mode: the api then
  served its image, and an e2e of an API change failed against the old code (2026-10-06).
- `docker compose restart api` keeps the image's own `docker-entrypoint`: an edit to `infra/api/docker-entrypoint.sh` runs only after
  `docker compose build api` and `make up` (2026-10-07: the new start step was missing from a September image).
- A Django service (GlitchTip) answers any host outside `ALLOWED_HOSTS` 400, `127.0.0.1` included: its healthcheck sends
  its own name as `Host`, or the container never turns healthy and whatever waits on it never starts. And a Sentry event
  carries the source lines around each frame: a leak search over events skips a frame's `context*` fields, or it finds
  the test's own literals in our code (2026-10-12, `make monitor-check`).
- A `docker compose run` without `< /dev/null` reads the input of whatever runs it: in a `while read` loop or a block of
  commands pasted into a terminal, it swallows the lines after it, which then never run, and the block reads as done.
  Every `run` line a person may paste ends `< /dev/null` (`docs-run-lines.sh` reads the docs for it); a check running such
  lines counts that all of them ran (2026-10-17).
- A file another process reads is written whole: `>` empties it before it writes, and a reader in between finds nothing
  (CI red 2026-11-05: the schedule's `due` read empty; a tight loop saw 145 empty reads of 145,076). In `twes-backup` every
  outcome goes through `put` (a file beside it, then `mv`); `backup-heartbeat.test.sh` reds on a direct redirect there. In
  `twes` every state file goes through `put`, or `note` when nothing should stop for it; `twes.test.sh` reds on a direct one.
- `set -e` is off inside any function called in a condition (`f || …`, `if f`, `why=$(f) || …`), however deep: `awk … > tmp`
  then `mv` moved a cut values file over a shop's only keys on a full disk, and a start that failed was said to run. Read
  the status of each step such a function depends on (`a && b && mv …`, `x || return 1`).
- When this machine's address changes, `lan`, `api`, `worker`, `demo-worker` and `centrifugo` keep the `LAN_HOST` they started with while
  the Makefile hands Playwright the new one: Caddy answers an empty 200, read by WebKit as « The string did not match the
  expected pattern » in `inACompany`. Compare `docker compose exec -T lan printenv LAN_HOST` with `ip -4 route get 1.1.1.1`,
  and recreate the five with `--no-build` (not `make up-images`, which builds the dirty tree) (2026-11-13).
- A `php -r` snippet naming application code is read by no PHPStan and run only where its script runs: staging-check,
  weekly and on its own paths, went red six days after a constructor took a key ring instead of a string. A script reaches
  application code through a console command the suite runs (`app:mfa:code`, `app:mail-stop:token`); `php-snippets.sh`
  refuses any line naming `App\` in the scripts, the Makefile, `infra/` and the workflows (2026-11-22, plan row S5.79).
- A toolchain run started by hand with `docker run` skips `compose.extra-ca.yaml`, and git in the toolchain reads neither
  `SSL_CERT_FILE` nor the system store's additions (Debian builds it on GnuTLS): in a cloud session `make playwright-browser`
  died on SELF_SIGNED_CERT_IN_CHAIN and `fetch-xsd.sh` said « not run » for Factur-X and CII, which skipped three API tests
  without a red. A new `docker run` in the Makefile takes `$(EXTRA_CA_RUN)`; a new tool behind the proxy, its own variable
  (`build-extra-ca.sh` reds the Makefile's; a script's is its own to carry) (2026-11-23).
- Docker Hub answers 429 to an anonymous pull here, and BuildKit asks it for a cached base's tag on every build: run a
  target whose toolchain images are built with `KEEP_IMAGES=1` (`make gate KEEP_IMAGES=1`), which every sub-make sees and
  which says each image kept; `make -o tools-image gate` does not help, as make hands no `-o` to the gate's six sub-makes
  (`scripts/tests/keep-images.test.sh`) (2026-11-23).
- An overlay goes with every file set the Makefile composes it into: `compose.extra-ca.yaml` named `migrate-watch`, which
  only `compose.live.yaml` defines, so `make up-images` in a cloud session built it from `./Dockerfile` and never started.
  And a CA handed only to builds misses what downloads as it STARTS (the live web's `npm ci`, the live entrypoint's
  `composer install`), where a fixed image uid (the live web's 1000) also cannot write a cloud tree, root's, nor read its
  0600 CA. Both live in `compose.live-extra-ca.yaml`, held by `build-extra-ca.sh`; `npm ci` runs only on a lock change, so
  prove it on an empty `web-node-modules` volume (2026-11-27).
- Probe a service's stop with `docker stop` on a throwaway container at each moment it can be in (starting, serving, mid-job):
  read the image's STOPSIGNAL first (postgres's is SIGINT, which a bash started with `&` ignores, so a test sends it through
  `env --default-signal=INT`). A start script as PID 1 hears no stop (glitchtip while migrating: killed at 10 s); supercronic
  waits for its job and signals it nothing, so `twes-backup run` stops its steps itself (`stop_steps`). `make tools` has no
  procps: walk `/proc` (2026-12-01, S1.8c).
- A check that sets its own `COMPOSE_FILE` or `-f` list replaces the Makefile's, and `compose.extra-ca.yaml` with it: in a
  cloud session `make backup-drill DRILL=local` died at the demo-worker's `composer install` (curl error 60), while `make
  chaos` had passed only on cached layers. Each such script adds the overlay itself; `build-extra-ca.sh` reads them (2026-12-02).
- On a server or a shop the api container holds no owner's address, so every `doctrine:migrations:*` command there (they
  run on the `owner` connection) reads `api/.env`'s development default and fails on 127.0.0.1:5433: `twes export` did, the
  first time it met a real installation (move-check). A script reads migrations as the owner through `compose exec -T
  postgres psql -U twes -d twes`; twes.test.sh's fake compose refuses the api-side call as a shop does (2026-12-10).
- `compose run <service> sh -c '…'` keeps the service's entrypoint: a shop's edge has `[sh, -c]`, so `twes import` ran a
  bare `sh` that read the authority's tar as its script (« sh: local/0000700…: not found »). Name the entrypoint
  (`--entrypoint sh edge -c '…'`) for a service that overrides it; the fake compose refuses the old form (2026-12-10).
- `docker compose exec -T` hands the container its caller's input too, and reads it whole (probed): in `twes reset`, the
  inventory read before the first question took every answer piped to it, and the reset refused its own name. `twes`'s
  `compose` reads /dev/null; a call fed on purpose goes through `compose_fed`; twes.test.sh's fake compose eats an exec's
  or run's input as compose does, so a new unfed call before a question reds there (2026-12-10).
- A plain `git status` writes the index under `.git/index.lock` whenever a file's time moved (strace: `O_CREAT|O_EXCL`,
  then a rename), and killed there it leaves the lock, which refuses the next `git checkout` (exit 128). move-check's kill
  landed inside `deploy.sh`'s status, run before every `twes` compose call, and the retaken import died at its checkout.
  A read of a checkout's state says `git --no-optional-locks status`; a step that is the checkout's only writer (a held
  import taken again, `take_back`) removes a lock its cut left. The tests hold the index's inode across a read (2026-12-10).
- A checker's verdict may be in its text alone: `pgbackrest verify` exits 0 on a damaged or absent repository (observed on
  2.60.1), `restic check` never opens a pack without `--read-data`, and `pgbackrest repo-ls` lists a missing path as empty,
  exit 0. Before a step trusts a tool's exit, damage a throwaway copy and read what it says; the stand-in in the test then
  answers as the tool did. A lock restic left behind refuses every exclusive command and every restore: `unlock` before
  it, `--no-lock` for a read (a config, a restore, a check under a key that cannot delete) (2026-12-22).
- A mark read by its existence says something before it holds anything: a full disk left `releases/starting` empty, and an
  update that had touched nothing was taken back. Write it beside its place, sync, move (`deploy.sh`'s `whole`), and sync
  what a later step relies on before removing it. And Docker makes a mounted folder that is not there: before any `compose
  run` that writes `/backup`, ask `backup_folder_ready`, or an unplugged drive's backups go to the computer's own disk, its
  name file with them.
- A failed read is not an empty one: `while read … done < <(jq …)`, `mapfile < <(…)`, `2>&1` into the value read and
  `a || b=''` each told an unreadable repository, registry or list as one holding nothing, and the run said OK. Take the
  output into a variable with its exit asked, its errors kept apart, its shape checked, and say what could not be read. An
  `exec` runs no EXIT trap: clean the temporary folder before it.
- A release out is copied, never built again: v2026.10.30.1's Dockerfile pins a pgBackRest package PGDG has since dropped,
  so `make update-rehearsal` could not build it seven weeks on; it takes the images the tag names (`buildx imagetools
  create`, the same digests). In a cloud session the deep health's 20 % of disk free is out of reach (0.14 read), and the
  install is refused for it: `scripts/lib/files-volume.sh` keeps a check's `api-files` volume in memory there.
- curl reads `NO_PROXY` by the URL's name, not by the address `--resolve` or `--connect-to` sends it to: a check calling
  the shop by name behind a proxy names it there, or it asks the proxy. The shop's edge refuses whoever comes from an
  address that is not a private one, so a check calling from outside asks at Docker's bridge.
- A port published on every address is refused while any program listens on any single one: some of GitHub's runners keep an
  egress proxy of their own on 127.0.0.2:443 (actions/runner-images#15496), and `onprem-check` went red there on « address
  already in use » with nothing of ours at fault, while asking 127.0.0.1 alone found the port free. `scripts/lib/edge-ports.sh`
  names who holds 80 and 443, and has the checks' own copy publish on 127.0.0.1 and the network address when it is such a
  neighbour; a rerun that lands on another machine is no fix (2026-12-25).
- `tailscale serve --https=443` listens on port 443 of the computer's own Tailscale address, beside anything Docker publishes
  there: published on every address and started first, the shop answered in Tailscale's place (a TLS « internal error » on that
  computer); started second, as after a restart, it did not start at all (« failed to bind host port 0.0.0.0:443 »). Every
  test with a stand-in was green and `tailscale serve status` read right; only `TWES_CHECK_TAILNET=real make onprem-check`
  met it. A stand-in for a program that listens listens too, and a command that opens an address asks that address before
  it says so (2026-12-25).
- A background child holds the output it was given: `twes-backup due` ended, but its keeper's `sleep 300` kept the pipe open,
  so whoever read that output waited five minutes more. Give such a child its own output (`> /dev/null 2>&1`), and stop it
  for sure: a kill sent between its fork and its exec reaches the shell, not the program it is about to become (2026-12-26).
- PostgreSQL compiles a statement (JIT) once the planner's guess passes a cost, and compiling costs more than these reads:
  the VAT rewrite of a list spent 337 ms of it on a request of 400 (`EXPLAIN (ANALYZE)` ends on a JIT line). `jit=off` is
  set in `compose.yaml` and `compose.backup.yaml`, held by `PostgresSettingsTest`; `make load` is what shows such a cost,
  on 100,000 invoices, and `var/stress/load-<time>/report.md` what to read after a change to a list (2026-12-26).
- nginx asks again for an upstream's address every `valid=5s`, but a lookup Docker's resolver answers « server failure »
  (no outside DNS, as in CI and a shop offline) only once `resolver_timeout` has passed, 30 s by default: a recreated api
  stayed a 502 for up to 28 s after `twes start` ended. A name simply not found hides it (`infra/web/tests/api-back.test.sh`
  starts its web tier with `--dns 127.0.0.1` to show it) (2026-12-27).
