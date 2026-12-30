# Runbook

What to do when something has to be done to a running instance, or something went wrong with one. Each procedure says
where it was tried:

- **tried on the check stack**: a script in CI runs it end to end on this machine's Docker, against stand-ins (a local
  registry for GHCR, SeaweedFS for the bucket, Caddy's own authority for Let's Encrypt). The script is named.
- **untried**: written from the code and the tools' documentation; nobody has run it yet. Run it on staging before you
  need it on production, then change the mark.

Nothing here has been tried on a real staging machine yet: there is none. Until there is, « tried on the check stack »
is the strongest claim this page makes.

In a command below, `docker compose …` stands for the installation's own files and values. On a shop's computer, in its
checkout, write `LAN_HOST=$(cat ~/.twes-in/state/lan-host) bash scripts/deploy/deploy.sh --compose ~/.twes-in/install.env`
in its place: a bare `docker compose` there reads development's files, not the shop's.

Bring-up, the values and the first deployment are in `docs/START.md` § 13–15; this page assumes them.

## The shape

| Machine | Runs | Gets new code |
|---|---|---|
| Production | a server's compose files with `compose.release.yaml` (`deploy.sh` holds the list): the images CI published, by digest | `deploy.sh --release`, by hand, on a release tag |
| Staging | the same files, with its own values (`DEPLOY_ENV=staging`), its own bucket and keys | `staging-follow.sh`, every five minutes (`STAGING_FOLLOW_INTERVAL`), from the registry |
| Monitor | `infra/monitor/compose.yaml`, on a machine of its own | by hand, `git pull` then `scripts/monitor/monitor-up.sh` (START § 15) |

CI builds the three images (api, web, database) once per green master commit and pushes them to GHCR as
`twes-in-<part>:sha-<commit>`, then moves `:master` forward (`scripts/release/publish.sh`, the `publish` job, on while the
repository variable `PUBLISH_IMAGES` is `true`). Every image carries the commit it was built from as its
`org.opencontainers.image.revision` label, and `deploy.sh` refuses one that disagrees with its release. GitHub holds no
credential of any server: staging pulls, production is deployed by hand.

Every deployment by digest is written down beside its values: `releases/<commit>.env` (the three images it started; found
empty after a full disk, `deploy.sh --release` on that release's tag writes it again) and
`releases/history` (one line per attempt: when, `deployed` or `failed`, the commit, `staging` or `release`).

## Setting up staging, once

Untried. A small VM, like production's but smaller, at a provider of your choice; a DNS name of its own.

1. Docker with the Compose plugin, `git`; only 22, 80 and 443 open at the provider's firewall (`docs/START.md` § 14).
2. A user that owns the checkout and the values and belongs to the `docker` group, here `twes`.
3. The checkout, which `staging-follow.sh` moves from commit to commit: `sudo install -d -o twes /srv/twes-in && sudo -u
   twes git clone https://github.com/tmessaoudi-official/twes-in.git /srv/twes-in`.
4. The values: `sudo install -d -m 700 -o twes /etc/twes-in` then, as `twes`,
   `bash /srv/twes-in/scripts/deploy/new-instance.sh --staging /etc/twes-in/deploy.env`. Fill in its facts as for
   production, with **staging's own bucket and keys**: keys that can reach nothing of production's, since anyone who
   gets into staging holds them. Its backups also go under the prefix `staging/`, so even production's bucket given by
   mistake would not be written over. Staging never restores production's data: test data only.
5. The monitor: staging gets its own GlitchTip project, `infra/monitor/bootstrap.py` run again as docs/START.md § 15 does
   with `-e PROJECT=twes-in-staging` beside `OPERATOR_EMAIL`; the DSN it prints is staging's `SENTRY_DSN`. The Gatus lines
   shipped watch one host, production's, so none tells of staging: after a deployment that failed, read `systemctl status
   twes-staging-follow` and its journal there.
6. The timer: `sudo cp /srv/twes-in/infra/staging/twes-staging-follow.{service,timer} /etc/systemd/system/`, then
   `sudo cp /srv/twes-in/infra/staging/staging-follow.env.example /etc/twes-in/staging-follow.env` and edit it if the paths
   differ (`STAGING_FOLLOW_INTERVAL`, how often it asks the registry: from `1min` to `1h`, `5min` when unset), then write
   that interval over the timer (it refuses one below a minute or above an hour):

   ```
   sudo bash /srv/twes-in/scripts/deploy/staging-follow-interval.sh /etc/twes-in/staging-follow.env /etc/systemd/system/twes-staging-follow.timer.d
   ```

   then `sudo systemctl daemon-reload && sudo systemctl enable --now twes-staging-follow.timer`. After changing
   the interval, run the script and `daemon-reload` again. Untried on a real machine; `staging-follow-interval.test.sh`
   reads the drop-in it writes.
7. The first operator, as in `docs/START.md` § 14.

Watch it work: `journalctl -u twes-staging-follow -f`. Each run says `waiting` (the three `:master` images do not agree
yet, a publish is under way), `already deployed here`, `already failed here`, `held by …`, or `deploying <commit>`.

## Deploy to staging

Tried on the check stack (`make staging-check`: publish, follow, every container proved to run its digest, nothing
built, a second follow doing nothing).

Nothing to do: merge to master; once CI is green it publishes, and staging follows within the interval (five minutes unless `STAGING_FOLLOW_INTERVAL` says otherwise). To follow now,
`sudo systemctl start twes-staging-follow`.

A commit that failed to start is written down as `failed` and not tried again until master moves on. Read why with
`journalctl -u twes-staging-follow` and the stack's logs (`docker compose … logs api`), fix it on master, and the next
commit is followed.

## Promote to production

Untried end to end; `tag-release.sh`, `point-master.sh` and `deploy.sh --release` each have their test
(`scripts/release/tests/`, `scripts/tests/deploy.test.sh`).

1. Pick the commit staging runs and you have tried there: `tail -1 /etc/twes-in/releases/history` on staging. Any
   commit master holds and CI published can be tagged, not only the last one; nothing is checked out.
2. On your machine, in the main checkout: `git fetch origin`, then
   `make release-tag TAG=v<YYYY.MM.DD.N> COMMIT=<commit>` (`scripts/release/tag-release.sh`; without `COMMIT`, HEAD).
   It refuses a commit master does not hold, a commit whose three images were never published, images that say they
   were built from another commit, and a tag that exists. It also refuses a commit whose tree the update rehearsal,
   `make onprem-check` and the shop's own rehearsal have not proved (the first two write
   `var/claude/gates/proofs/<rehearsal|onprem>-<tree>.ok` when they pass, so the same tree re-signed keeps them; the third
   is copied there from the shop as `shop-<tree>.ok`, « Release to the shops », and must name the three images the tag
   will, which a re-signed commit does not have), any commit since the last release tag without a good
   signature, and a tag dated in, or made during, the year-end freeze (`TWES_RELEASE_FREEZE`, 2026.12.20-2027.01.10 by
   default). `UNREHEARSED=<why>` and `HOTFIX=<why>` let one through, and the tag's message says why. Nothing lets
   through a commit whose `api/composer.json` allows pre-releases (`minimum-stability` other than `stable`) or whose
   `api/composer.lock` holds one among the packages the images ship: master may try a framework's beta, a shop never
   runs one; tag a `release/<YYYY.MM.DD>` lane that never left the stable versions instead. A release that mends a security defect is tagged with `SECURITY=<why>`: each shop applies it at its next tick, outside its update window, and its owners are mailed (`twes tick`), an ordinary release made since that holds it included: the mark is never repeated; in the freeze it still needs `HOTFIX=<why>`. Each why is one line. It writes the three digests into the annotated tag, signs it
   with your git `user.signingkey` (or `TWES_RELEASE_KEY`), which shops verify before taking it, and verifies it once
   made. It reads each image's label and digest from the registry without pulling it (`docker buildx imagetools`, a
   few seconds an image, one line each). The date is the day you tag, `.N` that day's count of releases.
3. Push the tag: `git push origin v<YYYY.MM.DD.N>`. A pushed tag is never moved.
4. Announce the window (about 30 seconds of restart; migrations run at start, so a migration is written to be safe
   while the previous version still runs: expand first, contract in a later release).
5. On production: `git fetch --tags && git checkout v<YYYY.MM.DD.N>` then
   `bash scripts/deploy/deploy.sh --release /etc/twes-in/deploy.env`.
6. Check: the footer's build line, `/api/health`, the monitor's lines green, a sign-in.

## Point :master

`:master` is what staging follows; shops never read it. CI's publish job moves it only forward, and once it stands on a
commit master no longer follows the job goes red (« :master kept behind »), its commit's own images pushed all the same.
So after a history rewrite (the re-signing of 2026-10-24 left it on 19f0ee08) or to put staging back on an older commit, move it by hand,
logged in to GHCR with `write:packages`: `make point-master COMMIT=<commit>` (`scripts/release/point-master.sh`). It
refuses a commit master does not hold and one whose three images are missing or built from another commit, moves none
unless all three can, copies the per-commit images in the registry (nothing is built or pushed from your machine), and
prints the commit `:master` left. Tested against a stand-in registry; untried against GHCR.

## Release to the shops

Tried on the check stack (`make onprem-check`: two releases signed with a key made for the check and pinned by the shop,
the first installed, the second rolled back, then a newer unsigned tag refused with the release unchanged). Untried with
GHCR and a shop's own computer.

Once, before the first release:

1. The repository variable `PUBLISH_IMAGES=true` (GitHub, Settings, Secrets and variables, Actions, Variables), so CI's
   `publish` job pushes the images.
2. After that first publish, each of the three packages (`twes-in-api`, `twes-in-web`, `twes-in-database`) made public
   in its package settings: GitHub creates a package private, whatever the repository's visibility, and a shop pulls
   with no credential. Making a package public cannot be undone.
3. The release key: the public half is `infra/onprem/release-key.asc`, the fingerprint the one `docs/START.md` § 16
   gives and the one `scripts/onprem/install.ps1` carries; the shop gets `install.ps1` and the fingerprint from you, out
   of band (a USB key, a message, a call), never from the repository alone. The secret half never leaves your machine;
   keep a copy offline, since a lost key means every shop pins a new one by hand (`twes pin-key <file>`).
4. A tag ruleset on the repository for `v*` (GitHub, Settings, Rules, Rulesets): only you may create one, and none may
   be updated or deleted. A signed tag already stops a forged release at the shops; the ruleset stops one being pushed.

Before each release, the update a shop will take, on that shop's own files: `make update-rehearsal FILES=<directory of
its five import files> TO=<the commit to tag>` installs the release out (the newest tag, or `FROM=`), its own images
copied from where it published them (the network and the registry are needed), by `twes update`,
imports the files as the import screen sends them, publishes the commit and takes it by `twes update`, then reads every
table, the products list and the migrations back (about twenty minutes, on 80 and 443: never beside `make onprem-check`).
Tried on this machine: v2026.10.27.1 to c162caa3 on the hardware shop's files, nothing lost (2026-10-28).

Then the same release on that shop's own data, on the shop's computer, the shop open: `twes rehearse <the commit to tag>`,
once CI has published its images (docs/START.md § 16 says what it tries and what it does not). It ends OK, and names the file to copy to
`var/claude/gates/proofs/` of the checkout that tags, or RED with what the shop would have met. While the release running
there has no such command, it runs from a clone at that commit, the clone's `origin` this repository:
`TWES_VALUES="$HOME/.twes-in/install.env" bash <the clone>/scripts/onprem/twes rehearse <the commit>`. Tried by
`make onprem-check`; untried on a shop's computer.

Each release: on the commit to tag, the lines of `docs/release-notes/next.md` « Defaults changed » move into that
release's notes and `api/tests/Architecture/setting-defaults.json` is written again from what ships (the message of
`SettingDefaultsChangedTest` prints it), so the next release's notes start empty; a default changed under the shops
is told to them, never found. Untried: the first release since it exists does it first. Then steps 1 to 3 of
« Promote to production ». Shops then take it by their policy: `auto` inside their daily
window, `notify` tells their owners, who update with `twes update`; never in the minutes after a start.

A container's logs are the container's: an update recreates every service whose image or configuration changed, and
`… logs` then reads only the new one's start. A page or a person asking a shop for a service's logs asks for them
before `twes update` (the release 28 day's backup log held the new container's first minute alone).

**A shop refused a release.** The mail and the operators' notification say « Mise à jour refusée »: the newest tag did
not verify against the key that shop pinned. Nothing changed there. Check the tag with `git verify-tag v<…>`; a tag you
did not make means someone could push to the repository: rotate the token or key that let them, delete the tag
(`git push origin :refs/tags/v<…>`), and tell the shops. A tag you made with another key: tag again with the right one,
under the next number.

**A shop rolled back from the first release naming a support grant's operator.** A release older than that name
(v2026.10.30.1 and before) reads a grant naming one operator as open to every operator. `twes` ends such grants before
it starts the older release again, and the mail says how many (« Accès du support nommant un opérateur fermés »); but
an update found unhealthy is taken back by the `twes` the update started with, the older release's, which does not.
When the « Mise à jour … annulée » mail from such an update says nothing of « Accès du support », end them by hand. On
the shop's computer, in the checkout, `git show <the tag taken back from>:scripts/onprem/lib/end-named-grants.sql | …
deploy.sh --compose <values> exec -T postgres psql -U twes -d twes -v ON_ERROR_STOP=1 -qtAX` prints how many it ended,
each journalled as « Accès du support » ended by the installation. Each company's owners are told which access was closed
and why, in the application and by mail, when a release that has the words next starts (`app:support-access:tell-ended`,
which this release brings). Untried on a shop; the statement is the one
`EndNamedGrantsTest` runs and `twes.test.sh` hands to the database.

**A shop taken back to v2026.10.30.1 keeps a container of the release it left.** That release's `deploy.sh` leaves the
containers of services it does not define, and the release after it adds one, `import-worker`, which then goes on running
the withdrawn release's code at every start of the computer. On the shop's computer, `docker rm -f $(docker ps -aq
--filter label=com.docker.compose.project=twes-in --filter label=com.docker.compose.service=import-worker)` removes it; it
holds no data, and the next update makes it again. Later releases remove such a container themselves.

**The first update of a shop scheduled by v2026.10.30.1 on Linux, or with Docker Engine inside WSL.** Its systemd units
require Docker, so while Docker is down nothing runs and nobody is told. An update cannot write them again: `twes tick`
mails it once and `twes status` says it until `twes schedule` is run on that computer, which asks for sudo.

## Patch a release

Tried in the scripts' own tests (`scripts/release/tests/tag-release.test.sh`, `publish.test.sh`,
`scripts/tests/twes.test.sh`: a signed patch tag on a release's branch is made, published without moving `:master`, and
taken by `twes update` with none of master's work since). Untried with GHCR and a shop.

For a fix the shops need while master carries work not ready to ship (a hotfix, the finance law's values of a new year):

1. A branch named for the release it patches, grown from its tag: `git switch -c release/2026.10.30 v2026.10.30.1`. The
   fix goes on it as signed commits (cherry-picked from master where it landed there first), then `git push origin
   release/2026.10.30`. CI runs on it as on master, and its `publish` job pushes the images by commit only
   (`publish.sh --no-master`): `:master`, which staging follows, stays on master's newest.
2. The proofs, on the branch's commit: `twes rehearse <the patch commit>` on the shop's computer (« Release to the
   shops »), `make update-rehearsal FILES=… FROM=v2026.10.30.1 TO=<the patch commit>` and
   `make onprem-check` from a clean checkout of it, as for any release.
3. The tag, dated after the release it patches: `make release-tag TAG=v2026.12.15.1 COMMIT=<the patch commit>`.
   `tag-release.sh` takes a commit `origin/master` does not hold only when an `origin/release/<YYYY.MM.DD>` branch holds
   it and grows from that day's release tag, and says « maintenance lane release/… from v… ». Inside the year-end freeze
   it also wants `--hotfix <why>`. Push the tag; each shop takes it as its newest by its policy.

The next release from master is tagged later, so it sorts after the patch, and a shop on the patch takes it as any other
update. The patch's own commits come back to master by cherry-pick if master does not hold them yet.

## Roll back

Tried on the check stack for staging (`make staging-check`: the deployment's images removed from the machine, the
recorded release started again, pulled back from the registry, the data kept).

A rollback starts the previous release's images again; it does not undo a migration. Check first whether the release
being left ran one: `git diff --stat <previous tag> <current tag> -- api/migrations`. If none, roll back freely. If one,
the previous code must still run on the newer schema (expand/contract makes that so); if it cannot, restore instead.

- **Production**: `git checkout <previous tag>` then `bash scripts/deploy/deploy.sh --release /etc/twes-in/deploy.env`.
- **Staging**: first stop the follower from undoing it, `echo "rolled back from <commit>: <why>" >
  /etc/twes-in/releases/hold`; then `git -C /srv/twes-in checkout --detach <previous commit>` and
  `bash /srv/twes-in/scripts/deploy/deploy.sh --staging /etc/twes-in/deploy.env /etc/twes-in/releases/<previous commit>.env`.
  Remove the hold once master carries the fix.

Before any risky release, note a restore point: the time, from the database's clock
(`docker compose … exec postgres psql -U twes -d twes -tAc 'SELECT now()'`). Point-in-time recovery reaches any moment of
the last 14 days outside a hole in the archive (« A hole in the archive » below).

## Restore

Tried on the check stack (`make backup-drill`: the database to a moment and to the latest, the files and the nightly
dump, from the bucket alone into empty volumes, then the API healthy and `app:data:check` clean).

The commands are in `docs/START.md` § 13. On the machine that lost its database:

1. Stop the stack: `docker compose --env-file /etc/twes-in/deploy.env -f compose.yaml -f compose.prod.yaml
   -f compose.backup.yaml -f compose.backup-bucket.yaml -f compose.deploy.yaml -f compose.release.yaml down` (no `--volumes`).
2. Keep what is left: `docker volume create twes-pg-broken-<date>` and copy the database volume into it, or rename the
   volume with your provider's snapshot. pgBackRest fills only an empty volume.
3. Empty the database volume (`docker volume rm <project>_postgres-data`), then the two `restore` commands of § 13, with
   the same files as above and `--env-file`.
4. Start: `deploy.sh --release` at the tag that ran. The migrate service waits while the server fetches and replays the
   changes written after its base backup, up to a day of them, and says how far it is (`… logs -f migrate`). It gives up
   only when that stands still for 300 tries; read `… logs postgres`, then run the start again.
5. `docker compose … exec api bin/console app:data:check` must find nothing, and `app:invoices:verify-chain` must answer
   every series intact. Tell the companies the window between the restore point and the incident; issued numbers in it
   are gone, and a gap in a series is a fiscal incident to explain to their accountant.

The ruling allows 4 hours back and 15 minutes lost. Neither has been measured on a real database: time the first real
restore on staging and write the figure here.

## A shop's backups say they stopped

The mail « Les sauvegardes ne tournent plus » (`installation.backup_stopped`), once a day while it lasts. Untried on a
shop's computer; each reading below is what `scripts/tests/twes.test.sh` and `backup-heartbeat.test.sh` prove of the
scripts. On the shop's computer, in the checkout, `…` standing for `bash scripts/deploy/deploy.sh --compose <values>`:

1. `bash scripts/onprem/twes status`: the backups' lines, each step's last outcome and the schedule's own,
   `due-age <seconds> ran` or `due-age <seconds> running <step>`.
2. `… logs --since 4h backup`: what each step said, a failure with its reason, « stopped after its time limit ». Read
   it before any `twes update`, which recreates the backup service and its logs with it.
3. `tail -n 40 <the values' folder>/state/twes.log`: the ticks' own account.

Then read which it was:

- **The computer slept or was off.** `twes.log` shows a gap between two ticks (they come every quarter hour) and
  « the computer slept or was off for N min ». From the release after v2026.10.25.1 a waking is never counted: the
  alert needs an hour and a half awake with the schedule silent. Up to v2026.10.25.1, the first tick after a long sleep
  alerted at once: a false alarm, nothing to do.
- **A step ran long.** The schedule's line reads `running <step>` and a fresh age: a first full backup, a weekly
  read-back, or the first off-site copy sending the whole folder. Nothing to do; every step ends within its time
  (`BACKUP_STEP_LIMIT`, 4 h; `BACKUP_OFFSITE_LIMIT`, 12 h), or fails as itself, which its own mail says, and the
  schedule tries it again at its next half hour. A step that keeps failing on its limit on a slow upload: raise
  `BACKUP_OFFSITE_LIMIT` in the values, then `twes start`.
- **A step was stopped with the service.** Its line reads `stopped with the service`: the computer was switched off,
  Docker stopped, or the service recreated (an update, `twes start` after the values changed), while the step ran. The step was asked to stop at once,
  wrote that down, and its tools were asked to let their locks go (untried with the real tools; the off-site
  repository keeps restic's, which the computer's key cannot remove and « Prune a shop's off-site copy » removes, as it
  does each copy's); it is no failure, sends no
  mail, and a shop's schedule runs it again at its next half hour (a server's, the next night). A step that reads so night after night stops before it
  ends: leave the computer on through one night, or run it now, `… exec backup twes-backup due`. A shop's ticks then
  mail « Sauvegarde en retard » (below).
- **« Sauvegarde en retard : <step> ».** The step's last success is older than its period (20 hours for the base backup
  and the copy, a week for the read-back and a full backup, a month for the restore check, `BACKUP_OFFSITE_EVERY` for
  the off-site copy), and the time the computer was on while it was late, the schedule running it or nothing, passed
  its own time limit and an hour: it had a whole try and did not succeed, without failing, so no « Sauvegarde en échec »
  came. `twes status` lists it, `late: <step>, due for N h` (or `never done`), and its line says why: `stopped with the
  service`, the computer switched off before it ends each time (leave it on through one night); no line at all, it never
  started (the logs' `due` lines, and `… exec backup twes-backup late`, which prints what the schedule reads). Once a
  day per step while it lasts; untried on a shop's computer.
- **A lock left by a power cut.** A step's log says « repository is already locked »: the computer lost power, Windows
  ended WSL, or the service was killed while restic wrote. Nothing to do: `copy`, `verify` and an update's own backup
  first remove the locks of processes that no longer run, and one they cannot tell once it is half an hour old, so a
  later half-hourly run goes through. Up to v2026.10.30.1 nothing removed it: `… exec backup flock /tmp/twes-backup.lock
  twes-secrets restic unlock`, then `… exec backup twes-backup due`.
- **The schedule itself died.** The age keeps growing with nothing running: `… ps backup` (restarting, or exited), then
  `… up -d backup` through `bash scripts/onprem/twes start`, and the logs' last lines for why.
- **The two clocks disagree.** `date -u` on the computer and `… exec -T backup date -u` minutes apart (Docker Desktop's
  virtual machine after a sleep): the age is read on the service's own clock, so the alert stays right; restart Docker
  Desktop to put its clock back.

Whichever it was, a step that failed is mailed on its own (« Sauvegarde en échec : <step> »), once a day while it keeps
failing. An off-site copy that could not reach its bucket is no failure: it leaves once the internet is back, and is
mailed as late if it does not. `… exec backup twes-backup
due` runs what is due at once.

**« Sauvegarde en échec : restore-check ».** The month's restore check could not give the latest backup back, or found
it damaged. Its log says which: `… logs backup` around the alert. « needs N bytes … not run »: free room on the computer's
disk, then `… exec backup twes-backup restore-check`. A pgBackRest error during the restore, or a `pg_amcheck` line
naming a table or index: the backups themselves are in doubt; take a full backup now (`… exec backup twes-backup full`),
run the check again, and if it still fails, keep the folder as it is and call the developer before anything is
removed. It tries again by itself the next day. Untried on a real shop.

**« Sauvegarde en retard : archive-check ».** The hourly look for a hole in the archive fails, or never ran: its line in
`twes status` says why (« the archive lists no segment »: the backups' drive is away, which has a mail of its own).

**« Sauvegarde en échec : restore-check-data ».** The application's data checks found something on the month's restored
copy (`twes status` names the count): the backup holds what the live installation would hold, so read the same checks
on the live database (`… exec api bin/console app:data:check --quietly`) and follow what each names; a check found on
the copy and not live is something since put right, or the backup's, which the developer reads. « not run by twes
tick » or « no twes tick checked the copy's data within N s » is never mailed: the computer slept through the wait,
and next month's check tries again. Untried on a real shop; the restore drill (`make backup-drill DRILL=local`) plays
tick's part.

## A read-back found damage

« Sauvegarde en échec : verify » or « : offsite-check » on a shop, `Relecture` on a server. Read `… logs backup` first: a
bucket or a drive out of reach also fails the read-back (« could not be read »), and is no damage. Steps 2 and 3 were
tried on a repository damaged on purpose, in a container of the backup image; nothing here on a real shop or server. `R`
stands for `… exec backup flock /tmp/twes-backup.lock twes-secrets`, which waits for a step under way.

1. Remove nothing, and look at the disk: a damaged file on a drive announces others. A shop's drive that damages files is
   replaced (`BACKUP_DIRECTORY` naming a new folder, `BACKUP_FOLDER_ID=` left blank, `twes start`), the old one kept aside.
2. « the database's repository is damaged »: the log's `status: invalid` line names the backup, and the counts under each
   (`missing`, `checksum invalid`, `size invalid`) say whether it is a backup or the archive. Take a full backup now,
   `… exec backup twes-backup full`: every moment from it on restores whatever is damaged before it. The read-back stays
   red until the damaged part leaves the 14 days; a restore to an earlier moment avoids the backup named (another `--set`).
3. « the files' repository is damaged »: the log prints `restic repair packs <ids>`. The files themselves are still in the
   application, so the repository is mended from them: `R restic repair packs <ids>`, `R restic repair index`, then
   `… exec backup twes-backup copy` twice. The first names each file it stores again and exits 3; the second must end
   `dump and files copied`. `R restic check` then finds nothing; when it still names a file, only an older copy lost it
   for good, and `R restic repair snapshots --forget` drops that file from it.
4. « the off-site copy is damaged »: the computer's key cannot mend it. Run « Prune a shop's off-site copy » below, whose
   check says what is missing. If damage stays, give the shop a new prefix (`BACKUP_S3_PREFIX=` in its values, then `twes
   start`; on a Drive, a new `BACKUP_DRIVE_FOLDER=`): the next copy sends the whole folder anew, and the old prefix is
   emptied by hand 14 days later. Untried.
5. `… exec backup twes-backup verify` (or `offsite-check`) reads the same part again, and must end `read back`.

## A stored file is lost

« N file the dump names is still missing from the files after 3 copies » in `… logs backup`, « Sauvegarde en échec : copy »
or an update, an export or a yearly archive refused for its backup: the database names a stored file (an issued PDF, a
photo, an attachment) whose bytes are gone from the disk. A restore leaves some, as the database comes back to its last
minutes and the files to their last hourly copy: `twes recover` names them and writes them down by itself. Tried in the
step's own tests and on a PostgreSQL in a container of the backup image; untried on a shop.

1. `… exec backup twes-backup lost-files` names each: its company, its name and the day it was stored. It writes nothing.
2. Look for them before giving them up, unless a restore just explained them: files that vanish by themselves are a disk
   failing, or a volume that is not the shop's (every file lost at once). An older copy may hold them:
   `… exec backup twes-secrets restic find '<the file's id>' --no-lock`, the id being what its line under
   `companies/<company>/` ends with, then a restore of that snapshot's path.
3. `… exec backup twes-backup lost-files --record` writes down those still lost, in `twes-lost-files` in the backups'
   folder (beside the steps' outcomes on a server): the copies, the updates and the exports go on without them, and any
   other file lost later refuses them again. The document stays and says its file cannot be opened: the mail that sent an
   invoice holds its PDF, a photo is taken again.
4. The nightly data check goes on naming the count to the operators (`files.stored`, « file rows whose bytes are gone »).

## A hole in the archive

« Sauvegarde en échec : archive-hole » on a shop, `Base` red on a server with « the archive misses the changes written
between … ». The bucket was out of reach, or the shop's backups' drive away, until 4 GiB of changes waited; pgBackRest then
dropped them so that the disk does not fill (`archive-push-queue-max`). Tried in a container of the backup image.

- Nothing is lost in the application. What can no longer be made is a restore to a moment between the two times named, or
  to the latest from a base backup older than them.
- The step took a base backup at once: check it, `… exec backup twes-secrets gosu postgres pgbackrest --stanza=twes
  info`, whose last backup must start after the second time. While none does, the step tries again every hour.
- Find why the archive was out of reach (`… logs postgres`, the lines naming `archive-push`): a bucket's key, its line, a
  drive unplugged. The deep health's archive line is red while it lasts, and turns green at the drop itself.
- It is told once; a server's monitor that was out of reach is told again each hour until it takes it. The hole leaves by
  itself with the 14 days, which `archive-hole` then says in `twes status`.

## Changes wait for the archive

« Sauvegarde en échec : archive-waiting » on a shop, `Base` red on a server with « wait for the archive »: the archive, a
bucket or the shop's backups' drive, has been out of reach while the shop worked, and the changes pile up on the
database's disk. Nothing is lost yet; past 4 GiB pgBackRest drops them (« A hole in the archive » above). It is told past
1,024 MB, or `BACKUP_ARCHIVE_WAITING_LIMIT` in the values. The threshold was tried in the step's own test, not on a shop.

1. Find why: `… logs postgres`, the lines naming `archive-push`; the drive unplugged (`twes status` says it), the bucket's
   key or its line.
2. Once it answers, the changes leave by themselves. `… exec backup twes-backup archive-check` must then say nothing waits.

## The yearly archive

One dump and one copy of the files a calendar year, kept ten years in a repository of its own: `<BACKUP_S3_PREFIX>yearly`
in the bucket, made by the backup service, and `twes-yearly/` on the drive `twes yearly <folder>` wrote. Both open with
`BACKUP_FILES_PASSPHRASE`, which `twes escrow` seals: without it neither opens. Making, reading back and refusing the
fourteen days' prune were tried on the drill's bucket (`make backup-drill`); a real drive and a real bucket were not.

- « Sauvegarde en échec : yearly »: read `… logs backup`. A bucket out of reach is tried again the next day; « damaged » is
  « A read-back found damage » above, with `restic -r <the yearly repository>` in place of the files' own.
- What says that a year's archive in the bucket failed stays on the computer that made it. If that computer is lost before
  the archive is made again, the next day, its replacement takes the year as archived: when the last « yearly » message
  before the loss was a failure, make that year's copy on a drive too, `twes yearly <folder>`, which is read back whole.
- To read a year again, on any machine with Docker, the image as `~/.twes-in/releases/<commit>.env` names it
  (`TWES_DATABASE_IMAGE`), a file `yearly.env` of mode 600 holding `RESTIC_PASSWORD=<BACKUP_FILES_PASSPHRASE>`, and the drive's folder:

  ```bash
  docker run --rm --env-file yearly.env -v <the folder>/twes-yearly:/yearly --entrypoint restic <TWES_DATABASE_IMAGE> -r /yearly --no-lock snapshots < /dev/null
  docker run --rm --env-file yearly.env -v <the folder>/twes-yearly:/yearly --entrypoint restic <TWES_DATABASE_IMAGE> -r /yearly --no-lock dump --tag <year> --path /twes.dump latest /twes.dump < /dev/null > twes-<year>.dump
  docker run --rm --env-file yearly.env -v <the folder>/twes-yearly:/yearly -v <an empty folder>:/out --entrypoint restic <TWES_DATABASE_IMAGE> -r /yearly --no-lock restore latest --tag <year> --path /files --target /out < /dev/null
  ```

  The dump goes into an empty PostgreSQL of that major with `pg_restore`; the release that ran then reads it. For the
  bucket's, `-r s3:https://<endpoint>:<port>/<bucket>/<BACKUP_S3_PREFIX>yearly` and the bucket's key in `yearly.env`. For a
  shop's Drive, the `yearly` folder of your own pulled copy (below), in place of `<the folder>/twes-yearly`.
- What the application erases afterwards (docs/SPEC.md § 7: records tied to issued documents are kept, the others go)
  stays in the years already archived: answer a person who asks that the archive is encrypted, kept for the law's ten years, and never read
  for anything else.

## Restore a shop

Tried on the check stack (`make onprem-check`: a release with one migration more rolled back, then these commands run as
printed, in one block as a paste would, the database back to the backup made before the update, the operator still
signing in, the deep health green). Untried on a shop's Windows computer.

Never wipe a shop to start again: `make reset` refuses on a shop's computer (`scripts/reset-guard.sh`), and a bare
`docker compose down --volumes` in its checkout deletes the shop's database and issued PDFs with no question, since its
compose project is `twes-in` like development's. A shop goes back to a backup, through the commands below.

A shop's update backs up first and keeps that backup's label; when the update and its own rollback both fail, the mail
to `ALERT_EMAIL` carries the commands below, filled in. `twes restore-commands` prints them again, for the last update made
there, as long as that backup is kept (14 days): past it, or once `twes reset` moved the backups aside, it says so. They
are one block to paste: each line ends in `&&`, so one that fails stops the rest, the installation held; read its answer,
then paste what is left from that line on. Each restore reads no input (`< /dev/null`), since compose's `run` would
otherwise take the lines after it as its own and they would never run. On the shop's computer, in the
checkout:

1. `bash scripts/onprem/twes hold on`: the scheduled tick, an update and the start at boot act on nothing until the hold
   ends; without it a tick in the middle of the restore starts the installation again on a database being written back.
2. `… deploy.sh --compose <values> stop`: every container stopped, no volume removed, while the checkout still names every
   service of the release that runs; the one gone back to may not know them all. With `twes tailscale` on and a release
   without `compose.onprem-tailnet.yaml` to go back to, then `tailscale serve --https=443 off` (`tailscale.exe` under WSL):
   that release publishes 443 on every address, and does not start while Tailscale holds it. The commands printed say it.
   The three images of the release gone back to must be on the computer, as step 7 fetches none: before stopping
   anything, `docker image inspect <image>` for each one `~/.twes-in/releases/<commit>.env` names, and
   `docker pull <image>` for one that was removed.
   Going back to a release from before the hold (v2026.10.22.1), the commands take the update's lock here and let it go
   before the start, in that same terminal, since that release's tick would otherwise start the shop in the middle.
3. `git checkout --detach <the release before the update>`: the code that ran on that backup. Where the checkout had gone
   back already, a container of the release left may still run: « A shop taken back to v2026.10.30.1 keeps a container of
   the release it left », above, removes it.
4. `… run --rm --no-deps restore gosu postgres pgbackrest … --set=<label> --type=immediate --target-action=promote --delta
   restore < /dev/null`: the database's volume written back to the end of that backup; `--delta` rewrites only what differs.
   If it stops on an invalid page checksum, that backup holds a damaged page and the database is left unable to start:
   run the line again on an older `--set` first; only when every set holds one, add `--checksum-page-error=n`, which
   restores the page as stored and lists it, and read `app:data:check` and `app:invoices:verify-chain` before the shop works.
5. `… run --rm --no-deps restore restic restore latest --tag <label> --host twes --path /files --include /files --target / --no-lock < /dev/null`: the
   stored files as they were then, whatever lock a power cut left on them. A backup made before the copies carried its label
   is under `--tag before-update`, whose latest an export replaces; `twes restore-commands` prints the one to use. Under that tag
   alone, on a computer whose clock ran ahead since, name the copy instead of `latest`: `… restic snapshots --tag before-update --no-lock
   < /dev/null` lists each with its day.
6. `grep … state/failed-releases || echo <the release gone back from> >> <the values' folder>/state/failed-releases`: that
   release written down as failed, so the update window never takes the shop to it again by itself, whichever release's
   script runs next: `twes update`, by hand, once it is understood. No such line when the release stays the same. Then
   `rm -f <the values' folder>/state/hold`: the hold ended by its file's name, since the release gone back to may predate
   `twes hold off`.
7. `bash scripts/onprem/twes start`: the release started again. Its migrate service waits until the restored database
   takes writes, as it does once promoted.
8. `twes status` must read health ok. Tell the shop the window between the backup and now: what was written in it is
   gone, and an invoice issued in it leaves a gap in its series to explain to their accountant. The files written in it
   stay in the files volume with no row naming them, and the worker's hourly task removes them once a day old
   (`app.files.unnamed_removed_after`): a document the shop needs from that window is found among them before then, by
   its date under `companies/<company id>/`.

## A reset cut short

`twes reset` stopped after it began (the computer switched off, Docker stopped, a step refused) leaves the installation
held, neither the old one nor a new one: `twes start`, `twes hold off`, `twes tick` and `twes status` all name the
command that takes it back. pgBackRest's restore over the newer database was tried in a container, the commands with
stand-ins (`scripts/tests/twes.test.sh`); the whole is untried on a shop's computer.

1. `bash scripts/onprem/twes import <the archive named>`, under `~/.twes-in/kept-aside/`, with the passphrase typed at the
   reset, the backups' drive plugged in and mounted: it refuses while the folder `BACKUP_DIRECTORY` names is not there or is
   another one (its drive back under another path or letter: name that path in `~/.twes-in/install.env` first). It needs no
   network when the release's images are still on the computer. The backups are moved back from
   `before-reset-<moment>/` in their folder; what the reset had begun beside them is kept in
   `after-before-reset-<moment>/`, to delete by hand once the shop works. The database and the files are restored, the
   chains, the data and the counts checked, and the installation starts, no longer held.
2. Cut short itself, the same command takes it again from the start. `resets.log` beside the values ends with `undone`.
3. The archive lost or its passphrase forgotten: move the backups back in their folder by hand, follow « Restore a shop »
   above from its step 2 (the release that ran), and at its step 6 remove `state/reset-in-progress` with `state/hold`.

## Move a shop to another computer

Tried on the check stack (`make move-check`, every week in CI, which runs the commands below in this order, the import cut
once in its middle and taken again): 11 s to export a small shop, 23 s to import it and start it
in the take that was not cut, once the release's images are on the computer. A real shop's time is its database's and its files' copy, and the images' download. Untried between
two computers of a shop.

Do it while the shop is closed: what is written after step 1 stays on the old computer.

1. On the old computer, in the checkout, with a drive that will travel: `bash scripts/onprem/twes export <folder>`. It backs
   up, asks a passphrase twice, writes one archive and reads it back; `--with-images` takes the release's images too, for a
   place whose internet is slow.
2. On the old computer: `bash scripts/onprem/twes hold on`, so that no tick starts it again, then switch it off and leave
   it off: Docker brings its containers back at a boot, and two installations of one shop would number the same series twice.
3. On the new one, Docker and the checkout as for an install (docs/START.md § 16), but no `twes install`:
   `bash scripts/onprem/twes import <the archive>`. It ends with the chains verified, the data checked and the counts equal
   to the archive's, or says what differs and stays held. Cut short, the same command takes it again from the start.
4. Point everything back at the shop, in this order. Nothing of it is done by the import, which ends with the same list:
   - **The address**: in the router, the old computer's reserved address given to the new one, or a new one reserved; then
     `LAN_HOST=<it>` in `~/.twes-in/install.env` and `bash scripts/onprem/twes start`. With the same address, no phone
     and no till has anything to change.
   - **The phones, tills and other computers**: when the address changed, the new one opened once on each, and the
     shortcut on its home screen made again. The authority they trust came along: no certificate to install again.
   - **The barcode phones and the customer screens** paired before: they open the old address, so pair them again if it
     changed.
   - **Tailscale**, when the shop had it: in its admin console, the old computer removed, its name given to this one, then
     `bash scripts/onprem/twes tailscale on`. Under another name, every passkey made at that address stops working.
   - **The public name**, when the shop had one: port 443 of the router forwarded to the new computer; the name itself
     follows the shop's internet line, not its computer. Then `bash scripts/onprem/twes public status`.
   - **The backups' drive**: `BACKUP_DIRECTORY` in the values, then `bash scripts/onprem/twes start`; until it is named, the
     backups are on this computer's own disk. The off-site copy goes on as it was.
   - **The start at boot and the tick**: `bash scripts/onprem/twes schedule` (Windows: `install.ps1`).
   - **The sealed keys**: `bash scripts/onprem/twes escrow <folder>` again, as the reminder starts anew here.
5. `bash scripts/onprem/twes status` reads health ok and `bash scripts/onprem/twes doctor --network` finds nothing. Sign in from
   a phone, open the last invoice, print one page.
6. Keep the old computer off, untouched, until the new one has two nights of backups. Then its disk is wiped, since it
   holds the shop's data and keys, and the archive with it.

## Restore a lost shop machine

`twes recover` does it from two things: the sealed keys (`twes escrow`, docs/START.md § 16) with their passphrase, and
the backups, on their own drive if it survived or in the off-site copy (`twes offsite on`). With neither the drive nor an
off-site copy, a lost machine is lost; without the sealed keys, no backup opens.

Tried: the steps on the off-site copy, every week in CI (`make backup-drill DRILL=local`, and `DRILL=drive` with a folder
standing for the shop's Google Drive: the folder lost, brought back, the database and the files restored, the API healthy,
the data check clean). Untried: the command itself on a shop's own
computer. Run it once on a spare one before relying on it.

1. On the new computer, Docker and the checkout as for an install (docs/START.md § 16), but no `twes install`. Bring the
   sealed file, and the backups' drive if it survived, or an empty folder on a second disk to fill.
2. `bash scripts/onprem/twes recover <the twes-escrow file>`. It asks the passphrase, then the backups' folder: the
   surviving drive's (the one holding `pgbackrest` and `restic`), an empty one, which it fills from the off-site copy, or
   nothing for this computer's own disk; then to confirm the release key, as an install does. It refuses, nothing
   written, whatever would fail later: a wrong passphrase, a missing key, a folder holding something else, a computer
   already holding a shop.
3. It takes the newest release and fetches its images, restores the database to its last archived change and the files,
   and only then starts anything. On the way it says, when it is so, that the database was backed up under another owner's
   password (given the sealed keys' own) or that the authenticators do not open with the sealed `APP_MFA_KEY`: those keys
   are older than the last change of it, so look for a later copy, or type `yes` and let each person enrol again.
4. It ends with the chains verified, the data checked, the start and the quarter-hour tick scheduled on Linux, and the
   list of what only a person can do, in order: the lost computer never started again, the window lost told to the shop, the
   stored files made after their last copy, each named (« A stored file is lost » above), the
   authority trusted on its phones and tills, the router and the public name, Tailscale's, the sealed file put away.

Cut short, whatever the reason, the installation is held and the same command takes it again from the start; an off-site
copy that came whole is not fetched twice. Held on what its own checks found, it is set up whole, scheduled and its list
said: understand the finding, then `twes hold off`.

If the database's restore stops on an invalid page checksum, that backup holds a damaged page. List the sets, the newest
last, and take the command again from the one before (its full one, `…F`, when the damaged one is a `…D` or a `…I`): the
changes archived since are replayed over it, so nothing more is lost.

```bash
export LAN_HOST=$(cat ~/.twes-in/state/lan-host) C="bash scripts/deploy/deploy.sh --compose $HOME/.twes-in/install.env"
$C run --rm --no-deps restore gosu postgres pgbackrest --stanza=twes --spool-path=/tmp info < /dev/null
bash scripts/onprem/twes recover --set <older set> <the twes-escrow file>
```

Only when every set holds a damaged page, `twes recover --damaged-pages <the twes-escrow file>` restores each page as it is
stored: read what pgBackRest lists of them, and what the chains' and the data's checks say, before the shop works.

A shop whose copy is on its Google Drive, when that Drive was emptied too or its access taken back: your own pulled copy
is the one left (« The developer's copy of a shop's Drive » below). Its `offsite` folder is brought back into an empty
backups' folder, which `twes recover` is then given as a drive that survived; `folder.env`, mode 600, holds
`RESTIC_PASSWORD=<BACKUP_FILES_PASSPHRASE>` and `OFFSITE_REPOSITORY=/copy/offsite`:

```bash
docker run --rm --env-file folder.env -v <your folder>:/copy:ro -v <an empty folder on a drive>:/backup --entrypoint twes-backup <TWES_DATABASE_IMAGE> bring-back < /dev/null
```

Tried on the drill's folders only (`make backup-drill DRILL=drive`, the Drive and the shop's folder both emptied).

## Give a shop's backups its Google Drive

A shop with no second disk or bucket may keep its off-site copy on a Google Drive of its own, encrypted before it leaves
the computer (docs/START.md § 16). The Google client is yours, once for every shop; the account is the shop's.

1. Once, at `https://console.cloud.google.com`, under your own account: a project, the Google Drive API switched on, the
   consent screen (« Google Auth Platform ») for external users, with the application's name, your address and the one
   scope `https://www.googleapis.com/auth/drive.file`. Then **Publish**: in « Testing », Google ends every access after
   seven days, and the shop's copy with it. That scope reads nothing but the files the application wrote, and is not one
   Google asks a review for.
2. A client of the kind « TVs and Limited Input devices »: its id and its secret are typed at the shop. No other kind
   works by a code.
3. At the shop, `twes offsite drive`. It asks the client's id and secret the first time, then prints a web address and a
   code: on a phone signed in to the shop's own Google account, open the address, type the code, allow it. The copy goes there from
   then on, into `twes-in-<computer>-<date>`; a bucket it went to before is left as it is.
4. `twes escrow <folder>` again, then `verify`: the sealed keys now hold the Drive's too, and are what opens it on
   another computer.
5. Your own nightly copy of it, below. Without it, whoever takes the shop's computer can erase the copy with it: Google
   gives no key that only adds.

To know beforehand: a free account holds 15 GB, its mails and photos included, and a full one refuses the copy (« Sauvegarde
en échec : offsite »); Google ends an access unused for six months, taken back at `https://myaccount.google.com/connections`, or, for some
accounts, when their password changes: `twes offsite drive` again gives another, on the same folder. A company account's
administrator may refuse it.

Untried on a real Google account: the drill plays the Drive with a folder, through the same tools. The first shop's says
whether the code, the speed and Google's limits are as its documents describe them.

## The developer's copy of a shop's Drive

Nightly, from a machine that is not the shop's: what is new on the shop's Drive is added to a folder of your own, and
nothing is ever taken out of it. A file erased there stays here; one changed there is said and left as it was here.

1. The image as the shop's `~/.twes-in/releases/<commit>.env` names it (`TWES_DATABASE_IMAGE`), and a file of mode 600
   holding, from its escrowed values, `BACKUP_OFFSITE_KIND`, the four `BACKUP_DRIVE_*` and `BACKUP_FILES_PASSPHRASE`.
2. The first time, into an empty folder: `bash scripts/backup/pull-drive-copy.sh --first <that file> <folder> <image>`.
3. Every night after, by cron or a timer of yours, the same without `--first`: a folder with no earlier copy is refused,
   as its disk is then not mounted. It exits 1, and says why, when the Drive cannot be read, when its newest copy is
   more than a week old, when a file changed there, or when what it pulled does not read back.
4. An exit other than 0 is for you to read the same day: a Drive emptied is a shop's computer taken over.

Tried on the drill's folders (`make backup-drill DRILL=drive`); untried on a real Drive.

## Prune a shop's off-site copy

The shop's computer only adds to its off-site copy: its bucket key cannot delete (docs/START.md § 16), so what is past
14 days stays there until you prune it with the bucket's prune key, which never goes on the computer. Once a month, or
when the bucket's size says so, from a machine of your own:

1. A file `prune.env`, mode 600, outside any checkout, from the shop's escrowed values (a bucket's; a Drive's below):
   `OFFSITE_REPOSITORY=s3:https://<BACKUP_S3_ENDPOINT>:<BACKUP_S3_PORT, 443 if blank>/<BACKUP_S3_BUCKET>/<BACKUP_S3_PREFIX>offsite`,
   `BACKUP_S3_URI_STYLE` (host or path, as the values say), `AWS_DEFAULT_REGION=<BACKUP_S3_REGION>`,
   `RESTIC_PASSWORD=<BACKUP_FILES_PASSPHRASE>`, and the prune key as `OFFSITE_PRUNE_KEY` and `OFFSITE_PRUNE_SECRET`.
2. `docker run --rm --env-file prune.env --entrypoint twes-backup <the shop's TWES_DATABASE_IMAGE> prune-offsite < /dev/null`,
   the image as the shop's `~/.twes-in/releases/<commit>.env` names it. It removes the stale locks the computer's copies
   could not, keeps 14 days, prunes the rest, checks that nothing the copies need is missing, and ends with `off site:
   kept 14d, the rest pruned`. « pruned, but the off-site copy is damaged »: « A read-back found damage » above, and keep
   `prune.env` until it is mended. What the packs hold is read by the shop's own `offsite-check`. It refuses to run
   without the prune key, or with the computer's own.
3. Delete `prune.env`.

It never touches the yearly archives, and refuses to when handed their address. Those past ten years go by `prune-yearly`,
with `YEARLY_REPOSITORY=…/<BACKUP_S3_PREFIX>yearly` in the same file: nothing to remove before 2037.

A shop's Drive has no second key: its own access prunes it, so it is pruned only once your own copy of it is of the day
(« The developer's copy of a shop's Drive »), and you say so. The same command and the same end, with these lines in
`prune.env`: `OFFSITE_REPOSITORY=rclone:drive:<BACKUP_DRIVE_FOLDER>/offsite`, `OFFSITE_PRUNE_DRIVE=yes`,
`RCLONE_CONFIG_DRIVE_TYPE=drive`, `RCLONE_CONFIG_DRIVE_SCOPE=drive.file`, `RCLONE_CONFIG_DRIVE_CLIENT_ID=<BACKUP_DRIVE_CLIENT_ID>`,
`RCLONE_CONFIG_DRIVE_CLIENT_SECRET=<BACKUP_DRIVE_CLIENT_SECRET>`, `OFFSITE_DRIVE_TOKEN=<BACKUP_DRIVE_TOKEN>` and
`RESTIC_PASSWORD=<BACKUP_FILES_PASSPHRASE>`. What is pruned waits thirty days in the Drive's bin, and counts in its 15 GB
until then. Untried on a real Drive.

Untried on a real bucket: under Object Lock, a delete only hides an object until its 14 days are over, and a provider
whose lock refuses deletes outright stops the prune at its first delete; read its output.

## Rotate a secret

The ten values `new-instance.sh` draws. For each: change it in `/etc/twes-in/deploy.env` (keep the old one until the
procedure is done), then redeploy (`deploy.sh --release` at the running tag, or `--staging` with the running release).
Redeploy through `deploy.sh`, never a bare `docker compose up`: Compose keeps a running container whose secret's value
alone changed, reading the old one, and `deploy.sh` hands it the digest of the values (`TWES_SECRETS_DIGEST`), a label of
every service that mounts a secret, so a rotation recreates them (postgres and the backup among them, a few seconds down).
It hands the same for the files a service mounts from the checkout (`TWES_MOUNTS_DIGEST`, `scripts/deploy/mounts-digest.sh`):
an update that changes a Caddyfile or the secrets' shim recreates the edge or centrifugo, which a bare `up` would leave
reading the old file.

| Value | What changing it does | Procedure | Tried |
|---|---|---|---|
| `APP_MFA_KEY` | every enrolled authenticator becomes unreadable until resealed | stop api and the workers (`docker compose … stop api worker demo-worker import-worker`); new key in the values; `printf '%s\n' "<old key>" \| docker compose … run --rm --no-deps -T api bin/console app:keys:rotate-mfa` (it answers `Resealed N …`, or refuses and changes nothing if a secret opens with neither key); redeploy | on the check stack (`make staging-check`: an enrolled operator refused under the new key alone, signed in after the reseal) |
| `APP_SECRET` | the links already mailed to stop a kind of mail stop working, unless `app.notification.stop_keys` (`api/config/services.yaml`) lists a key of its own before `'%kernel.secret%'`, which keeps them; nothing else (sessions are stored in the database) | new value, redeploy | on the check stack (a link made before refused, one made after taken) |
| `REALTIME_TOKEN_KEY` | open realtime connections are dropped and reconnect with a new token | new value, redeploy (api and Centrifugo restart together) | on the check stack (the old token refused by Centrifugo, a new one taken) |
| `REALTIME_API_KEY` | nothing visible | new value, redeploy | on the check stack (the old key refused by Centrifugo's API, the new one taken) |
| `POSTGRES_PASSWORD` | nothing visible if done in this order | `docker compose … exec postgres psql -U twes -d twes -c "ALTER ROLE twes PASSWORD '<new>'"`, then the values, then redeploy | on the check stack (the old password refused, the deployment healthy) |
| `POSTGRES_APP_PASSWORD` | nothing visible: the migrate service sets the application role's password before api and worker start | new value, redeploy | on the check stack (the old password refused, the deployment healthy) |
| `BACKUP_FILES_PASSPHRASE` | nothing, done in place: restic keeps its repository and changes the key that opens it | `docker compose … exec backup flock /tmp/twes-backup.lock twes-secrets restic key passwd` (under the steps' lock, so no scheduled step meets it; it asks for the new passphrase); the same with `restic -r "$YEARLY_REPOSITORY" key passwd` inside `sh -c`, where the instance has a yearly archive, and on the shop's off-site copy with `-r "$OFFSITE_REPOSITORY"`; then the values, then redeploy; the escrowed copy is replaced. A yearly drive kept elsewhere still opens with the old passphrase only: keep the old escrow with it, or change its key the same way when it is next plugged in | untried |
| `BACKUP_DATABASE_PASSPHRASE` | a new one means a new repository: pgBackRest 2.59 has no command that re-encrypts one (`pgbackrest help` lists none) | new passphrase in the values and a new `BACKUP_S3_PREFIX` (such as `2026b/`), redeploy, `docker compose … exec backup twes-backup init` then `twes-backup full`; keep the old prefix and its passphrase in escrow for 14 days, when its last backup expires, then delete it from the bucket | untried |
| `BACKUP_DRIVE_TOKEN` (a shop's) | the old access keeps working until it is taken back at the shop's Google account | `twes offsite drive`, then the old one removed at `https://myaccount.google.com/connections` and the command run once more, as Google ends every access of the application there; `twes escrow` again, and the values of your nightly copy | untried |
| `BACKUP_DRIVE_CLIENT_SECRET` (yours, every shop's) | nothing while Google keeps the two | a second secret made in the Google console, given to each shop (`BACKUP_DRIVE_CLIENT_SECRET=` in its values, `twes start`) and to your nightly copies, then the first one removed | untried |
| `MONITOR_TOKEN` | the monitor's deep-health line goes red until both sides agree | new value in the instance's values and in the monitor's (`/etc/twes-monitor/monitor.env`), redeploy the instance and run `scripts/monitor/monitor-up.sh` | untried |
| `MONITOR_HEARTBEAT_TOKEN` | the backups' heartbeats are refused until both sides agree | as `MONITOR_TOKEN` | untried |

After any rotation, update the escrowed copies (`new-instance.sh` lists which; a shop's, `twes escrow <folder>` then `verify`). A suspected leak of one value is a
rotation now, not later.

## Replace a lost authenticator

First, whoever can still sign in replaces it themselves: with the old phone still working, a recovery code or a
passkey, they open « Vérification en deux étapes » from the account menu, choose « Remplacer l’application », prove
it is them with their password (or a passkey), scan the new code with the new app and type one of its codes. The old app
keeps working until then; once confirmed it stops, new recovery codes are shown and every other session ends
(`AuthenticatorReplacementTest`, `web/e2e/two-factor.spec.ts`). Nothing below is needed then.

The server command is for the rest. Untried on an instance; `ReplaceSecondFactorsCommandTest` runs the command against
the test database. For an account that must have a second factor (every operator, and the members of a company that requires one) and lost the phone its
authenticator lived on, with no passkey and no recovery code left: on screen it cannot remove its last factor, and no
operator can reset another's, so whoever runs the installation does it from the server.

1. Make sure it is the person: call them on a number you already had, never one the request gives.
2. `docker compose … exec -T api bin/console app:mfa:replace <their e-mail> --force` (without `--force`, from a terminal,
   it asks first). Add `--with-passkeys` when a passkey may have lived on the lost phone. It answers what it removed and
   what the next sign-in asks: a passkey it kept is still asked there, so when the person has none at hand, or the answer
   says none works at any address the installation has now, run it again with `--with-passkeys`. It ends every session of the account and records `auth.second_factors_replaced` in the audit, with no one as its author.
   The account is told by mail that its factors were reset, once the worker runs: if the worker is down, the mail
   leaves when it comes back (`docker compose … ps worker`).
3. They sign in with their password and are held at the set-up until they enrol a new authenticator or passkey; the new
   recovery codes come with it. Tell them to add a passkey too, so one lost phone no longer locks them out.

## A staff phone or computer is lost

Two doors to close, the network's first, then the application's.

1. The network. When the device reached the shop through Tailscale, whoever administers the shop's tailnet removes it
   from the tailnet in Tailscale's admin console (the « Machines » page, that device's menu, « Remove »): it no longer
   reaches the shop at all, signed in or not. When the account it was signed in to was on it, change that account's
   password too, or the phone may join again. Untried here: this step is Tailscale's, not the application's.
2. The application. The company's owner opens « Membres », the member's « ⋮ », « Appareils connectés »: each browser
   the member is signed in on that entered this company, by browser, address and last use. « Déconnecter » ends one,
   « Tout déconnecter » all of them, after the owner proves it is them. The session ends at its next request and its
   live connection closes; the member is told by mail, and the company's « Journal d’activité » records it
   (`MemberSessionsTest`). A session the person used only in another company is not listed: that company's owner ends
   it, or the person does from « Mon compte › Appareils connectés ».
3. The password. Ending a session does not stop someone who knows the password: the member changes it in « Mon compte »
   and ends every other session there with « Déconnecter tous les autres ». Until they can, the owner may remove them
   from « Membres » and invite them again afterwards.
4. The owner's own device is ended from « Mon compte › Appareils connectés » on another one. When the lost phone held an
   authenticator, follow « Replace a lost authenticator » above.

## The disk fills

Untried. The deep health turns red under 20 % free on the files volume (`app.health.disk_free_minimum`), and Gatus's
« Traitements » line alerts. Once it is full, a write the database or the files' storage has no room for, a file a
download or an import prepares on the server, and a file sent that PHP had no room to keep answer 507
`/problems/storage-full`: the person sees « Le disque de l’installation est plein : cela n’a pas pu être fait, et rien
n’a été enregistré », nothing of that request is kept, and the api logs `The installation's disk is full` at critical,
with which disk. The same request goes through once room is made.

1. `df -h` and `docker system df` on the machine.
2. Logs cannot be it for long: every service rotates at 10 MB × 5 (`compose-log-rotation.sh` holds it).
3. The changes waiting to be archived: while the bucket is unreachable they stay in the database's own volume
   (`pg_wal`), the archive line of the deep health red. Past 4 GiB pgBackRest drops them all and that line turns green, the
   point-in-time window left with a hole (« A hole in the archive » above). Fix the bucket first.
4. Old images, on a server: `docker image prune -a` removes the images no container uses; going back to the previous
   release there is a deployment, which pulls its images again. Never on a shop's computer: going back there starts the
   images it already holds and fetches nothing, so the previous release's must stay. There, `docker image ls --digests`,
   then `docker image rm <name>@<digest>` for each `twes-in-…` image that neither the release that runs nor the one
   `twes restore-commands` goes back to names in its `~/.twes-in/releases/<commit>.env`.
5. Still full: grow the disk at the provider. Do not delete volumes.
6. On a shop's computer, `twes start` once there is room: what it could not write while the disk was full (the backups'
   folder's name, its own notes) stayed as it was, and is written then.

## A shop's clock ran ahead

Untried. A computer whose clock ran ahead numbers documents on days still to come. Once the clock is right again,
numbering refuses every new document: its day is before the last one numbered (`before_last_day`), or in an earlier month
or year than a sequence that has started again there (`before_last_period`). The screen gives both days: « Le dernier
numéro a été donné le …, et l’horloge de l’ordinateur où l’application est installée indique le … ». Nothing is lost;
nothing new is numbered until this is done.

1. Put the clock right first: Windows' date and time, or on Linux its own. Then read it where the application does,
   `docker compose … exec -T api date -u`, against a phone's, as `twes status` says nothing of the clock (under WSL, `twes
   tick` tells the operators when Linux's is more than a minute off Windows'; whether Windows' is right it cannot tell).
   Allowing earlier days on a clock still wrong moves the problem, it does not end it.
2. Find the company: `docker compose … exec -T api bin/console app:numbering:allow-earlier-days --help`, and its id in
   « Plateforme › Entreprises » (the address of its page).
3. `docker compose … exec -T api bin/console app:numbering:allow-earlier-days <company id> <hours> --reason='<why>'`:
   every series the company numbers with takes a day before its last number's until then (at most
   `app.numbering.earlier_days_hours_max`, 72), one line per series in its trail, with the reason and what the server's
   clock read. It answers the moment it ends. Given to the wrong company, or no longer needed:
   `docker compose … exec -T api bin/console app:numbering:allow-earlier-days <company id> --end --reason='<why>'` ends
   it at once, said in the trail too.
4. The documents numbered meanwhile keep their numbers in order, dated as issued: an invoice numbered after one dated
   on a day still to come carries an earlier date than it. Tell the company's accountant which numbers and days, from
   the invoices list sorted by number.
5. The allowance never takes a monthly or yearly sequence back into an earlier month or year once it has started again
   there: those numbers were given, and giving them again would number two documents alike. Such a series stays
   refused until the clock reaches its last number's period. Do not edit the series: call the developer, who asks the
   company's accountant what the law there wants (an open question, stable-release plan row S1.9b).
   A series given its format, or an establishment added, while the clock was ahead was held against the numbers of that
   day and later alone. Should issuing refuse a number as already taken once the clock is right, give that series
   another format under « Paramètres › Numérotation »: it is then held against every number given.
6. The copies made meanwhile are dated on days still to come. Nothing removes them, and a restore passes them over
   (`twes recover`, `twes import`, `twes-backup restore-files`): it takes the newest copy dated before now and says which
   day's, and how many it left. `latest`, asked of restic by hand, is still one of them.
   A step whose last success is dated after now is read as never done, so the next half-hourly run takes the copy, the
   read-back and a full backup of the database again; `twes tick` counts the schedule's silence from the tick
   that first read its last word dated ahead, and alerts after an hour and a half of it as usual. What `twes` itself
   wrote on the wrong clock (its last start, its last wake) is counted from now at the next tick, said in
   `state/twes.log`, so its repairs, alerts and updates go on.
7. Only when « Sauvegarde en échec : full » says that the last full backup is dated on a day still to come: pgBackRest
   takes no full one before that day, a differential one a day meanwhile, all resting on that one. Tried on the real
   pgBackRest in a container of the backup image. Put the database's backups aside in their folder, which begins new ones;
   until the last line ends, the changes wait in PostgreSQL, and nothing restores the database but what is aside:

   ```bash
   docker compose … exec -T backup flock /tmp/twes-backup.lock mv /backup/pgbackrest /backup/clock-ahead < /dev/null
   docker compose … exec -T backup twes-backup init < /dev/null
   docker compose … exec -T backup twes-backup full < /dev/null
   ```

   Keep `clock-ahead` fourteen days: it alone goes back to a moment before today, moved back in the place of the new
   one. Then delete it by hand. A differential, or the backup before an update, dated ahead needs nothing: a full one is
   taken instead.
8. The worker's tasks (reminders, recurring drafts, the nightly checks) need nothing either: a consumer that sees the
   clock put back leaves and is started again, and a schedule whose last run is dated ahead is counted from now, both
   said in the worker's log (« the clock was put back »).

## A shop cannot read its releases

`twes status` says « releases: AT RISK », and the developer is mailed once a week of it: every quarter hour the shop asks
where the application is published, and cannot. No update reaches it, a security one included. In its checkout (the folder
`install.ps1` or `git clone` made, `~/twes-in` as START § 16 writes it):

1. `git -C ~/twes-in fetch --force --tags origin` says why. No network, a name that does not resolve: the shop's line, and
   the next `twes tick` reads them again by itself.
2. « cannot lock ref », « File exists »: git was cut by a power loss and left its lock. « bad object refs/tags/… »: it left
   a tag's file empty. With no git running (`pgrep -a git` prints nothing), this names those files, and nothing else:
   `find ~/twes-in/.git \( -name '*.lock' -o -path '*/refs/*' -type f -size 0 \) -print`. Remove each file it names, then
   run the first line again.
3. « not found », « Authentication failed », « could not read Username »: the repository moved or is no longer public.
   `git -C ~/twes-in remote set-url origin <its new address>`; a release still counts only when the key pinned here signed it.
4. `twes tick`, then `twes status`: « releases: last read » says now.

## The database does not answer

Untried. While PostgreSQL is stopped, restarting or out of reach, a request needing it answers 503
`/problems/database-unreachable` with `Retry-After: 5`: the screen says the server cannot be reached (« Le serveur est
injoignable »), nothing of that request is kept, and the api logs `The database did not answer` at critical, with
whether no connection opened or one was cut. The same request goes through once it answers. A request that had already
kept something before the connection went keeps its own error: sent again, it would be made twice.

1. `docker compose … ps postgres` and `… logs --tail 100 postgres`: stopped, restarting, or refusing (a full disk:
   « The disk fills » above).
2. Restarted on its own after a crash: wait for `healthy`; the workers and the api reconnect by themselves.
3. Still down: `docker compose … up -d postgres`. Do not remove its volume.

## The queue is stuck

Untried. Mails (invitations, password resets, notifications) leave through the Messenger queue on PostgreSQL, and so does
what one module does when another changes, on a queue of its own, `events`: the stock an issued document moves, first of
all. While the worker is down none of it happens, and none of it is lost: each is stored with the change that caused it.
The deep health turns red when a message waited over 600 seconds or any message failed for good. A file to import or a
demo's build waiting its turn behind one still running is given two hours: each takes minutes, one at a time.

1. Is the worker running? `docker compose … ps worker` and `… logs --tail 100 worker`. It reads the mails' queue
   (`async`), then `events`, then the schedule. The demo sandboxes' builds are the `demo-worker`'s, and the files to
   import, an import's undo or restore and the files to write the `import-worker`'s, each on a queue of its own, so a
   mail never waits behind one.
2. What waits: `docker compose … exec api bin/console messenger:stats`.
3. What failed for good after three tries: `… exec api bin/console messenger:failed:show`. Fix the cause (the mail
   relay, usually), then `messenger:failed:retry`. The operators are told by the bell whose mail never left, and
   « Plateforme » counts them.
4. Restart the worker: `docker compose … restart worker`. With api and worker restarted together on a live cache, start
   one after the other.

## A stock movement went missing

Untried on staging; `app:stock:replay-delivery-note` and `app:stock:replay-invoice` have their tests.

The nightly `app:data:check` mails the operators the check, the company and a count, never a document's contents.
Stock moves when a delivery note is validated or cancelled, or an invoice or credit note issued. The move is stored on
the `events` queue in the document's own transaction, and the worker runs it: a crash loses nothing, since a move whose
worker died is handed out again two minutes later, and one that breaks is tried three times more.
A move that failed with an error is recorded: the stock keepers are notified with the document's number, the document's
page offers « Remettre le stock à jour » and « C'est réglé » to whoever writes the stock, and « À surveiller » lists it,
so the company puts it right itself. The replay commands below are for a move that failed for good without that record,
or a company that asks.

1. Is it only waiting? `… exec api bin/console messenger:stats`: messages on `events` are moves still to run, so go to
   « The queue is stuck » above and replay nothing; they run once the worker does. One on `failed` failed for good: read
   it (`messenger:failed:show`), fix its cause and `messenger:failed:retry` it, which is the move itself.
2. Run the check by hand to see the current state: `docker compose … exec api bin/console app:data:check`.
3. For a delivery note whose move is missing: `… exec api bin/console app:stock:replay-delivery-note <company id>
   <delivery note id>`. It moves what the note says, and answers « already moved: nothing to do » for a note whose stock moved; either
   way the note's recorded failure is settled with it, and leaves its page. An error « moved no stock », exit 1, means the
   goods are still counted on the shelf: it, or the reasons above it, say what to put right (a lot, a unit, the company's
   stock module switched off) before running it again, unless the note's products keep no stock.
4. For an issued invoice or credit note whose move is missing: `… exec api bin/console app:stock:replay-invoice <company id>
   <invoice id>`. It runs the move its issue ran, from the same lines, and answers the same way, whether its stock
   moved or not.
5. Anything else the check names has no replay command yet: read the record, correct it through the screens (an
   inventory adjustment says why), and tell the company.

## A suspected breach

Untried. The clocks that matter, under the RGPD: for the companies' data twes-in is their processor and tells each
affected company without undue delay (art. 33(2)), because each, as controller, has 72 hours from becoming aware to
notify its authority (art. 33(1)); for what twes-in controls itself (the accounts people sign in with), twes-in notifies
the CNIL within those 72 hours. The lawyer confirms both before the first French customer; for Tunisia (loi 2004-63),
ask the lawyer before the pilot what is owed and to whom [unverified: not researched here].

1. Write down what you saw and when, before touching anything.
2. Contain: if the machine itself is suspect, take a snapshot at the provider first (evidence), then stop the edge
   (`docker compose … stop edge`): the instance stops answering.
3. Every session ends: `docker compose … exec api bin/console app:sessions:end-all --force < /dev/null`. Each
   account is told by mail and signs in again; the journal records it against each account, with no one as its actor.
4. Rotate every secret (above), the bucket keys, the mail relay's password, and your own accounts (GitHub, the
   provider, the registry). An attacker on the machine had the values file.
5. Read the audit log for what was done and by whom: `SELECT at, company_id, entity_type, entity_id, action, actor_user_id, ip FROM
   audit_log WHERE at > '<since>' ORDER BY at`. It records which fields changed, never their values.
6. If the machine is suspect, rebuild it: a new machine, a restore from before the intrusion, new values.
7. Tell the companies now and notify within the 72 hours where twes-in is controller, then write what happened and what
   changed here.

## A suspected breach on a shop's computer

The same reading as above, on a computer in a shop: nobody can take a snapshot of it, the backups lie on it or beside it,
and the shop still sells. Steps 3 and 4 are tried on the check stack (`make onprem-check` runs the two blocks as they are
written here); the rest is untried.

1. Write down what was seen and when. Leave the computer on, and take it off the network: its cable out, its Wi-Fi off, or
   the router's internet side unplugged when the tills must still reach it. The shop goes on at `https://localhost`.
   When it can be reached from outside, close that first, while it still has a network: `twes public off`, then
   `twes tailscale off`, and the router's forward removed.
2. Keep what will be needed, on a drive that then leaves with you: `bash scripts/onprem/twes export <folder>` (the whole
   installation, under a passphrase you choose now), and what the containers wrote, which their next start drops:
   `docker compose … logs --no-color > <folder>/logs.txt < /dev/null`, with `~/.twes-in/state/twes.log`.
3. End every session of every account; each person signs in again, and is told by mail once the network is back:

<!-- check: breach-sessions -->
```bash
export LAN_HOST=$(cat ~/.twes-in/state/lan-host) C="bash scripts/deploy/deploy.sh --compose $HOME/.twes-in/install.env"
$C exec -T api bin/console app:sessions:end-all --force < /dev/null
```

4. Whoever was on the computer could read its values. These four are renewed in one go, the file as it was kept beside it;
   links already mailed stop working, and nothing else is seen:

<!-- check: breach-values -->
```bash
cp -p ~/.twes-in/install.env ~/.twes-in/install.env.before-renewal
for name in APP_SECRET REALTIME_TOKEN_KEY REALTIME_API_KEY POSTGRES_APP_PASSWORD; do
  sed -i "s/^$name=.*/$name=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')/" ~/.twes-in/install.env
done
bash scripts/onprem/twes start
```

   Then « Rotate a secret » above for `POSTGRES_PASSWORD`, `APP_MFA_KEY` and the backups' two passphrases, and at their
   own providers the mail account's password, the bucket's keys, or the Drive's access (removed at
   `https://myaccount.google.com/connections`, then `twes offsite drive`). Delete `install.env.before-renewal`, which still
   holds the old keys, once the shop works, and seal the new ones: `twes escrow <folder>`, then `twes escrow verify <file>`;
   the older sealed files still open the older backups, so keep them until those are gone.
5. Every person changes their password (« Mon compte »), the owners and the operator first; « Membres » and « Appareils
   connectés » are read for anybody and anything the shop does not know.
6. Read the journal, as in step 5 of the server's procedure.
7. The computer itself in doubt (a program nobody installed, a remote session, a ransom note): do not clean it. Set the
   shop up on another one with `twes recover` (« Restore a lost shop machine » above), or from an export made before the
   doubt with `twes import`, then renew the values there. A backup made after the intrusion holds what the intruder
   wrote: `twes recover --set <label>` starts from an older one but replays the changes since, so read what was issued and
   paid in the doubtful days with the owner.
8. Whom to tell: the shop decides for its own customers and staff, whose data it is, and must know at once; its country's
   authority and delay are the lawyer's to confirm, as above [unverified: not researched here].

## Forget the journal's old values

Steps 1 and 3 were run as written on a development stack of images, and `OwnerJournalValuesTest` runs them on a
database of its own; step 2 needs a shop's stack, the one with the `backup` service. The journal holds names only: an
entry names a person or a business by its id, never by an address, a phone, an IBAN or a name. Entries written before
that may still hold one, and no migration rewrites the journal's history. On an installation that ran before it, you
make each such value « erased », as an erased account's address already is, nothing else of an entry changed:

1. Count them, changing nothing: `docker compose … run --rm --no-deps migrate bin/console app:audit:forget-values --dry-run < /dev/null`.
2. Take a backup, the only way back: `docker compose … exec -T backup twes-backup before-update` prints its label.
3. <!-- run-input: it asks for the count typed back, so it is run alone from a terminal, never pasted with others -->
   `docker compose … run --rm --no-deps migrate bin/console app:audit:forget-values --backup-label <the label>`: it
   counts again and asks you to type that count; only then is every value rewritten, in one transaction. It runs in
   `migrate`, the one service holding the schema owner's address, as the application's own role cannot rewrite the
   journal. Run again, it finds nothing left. Started with its input closed, it still gets a terminal from Compose,
   so it stops at the question with « Aborted. » and changes nothing: run it again from a terminal.

## The monitor alerts

The monitor check proves the readings, and that a failed backup's heartbeat raises its alert at the first, not that a
mail or a Telegram message arrives (`make monitor-check`).

| Line | Means | First look |
|---|---|---|
| Site | the edge does not answer, or its certificate has under two weeks left | the machine, then `docker compose … logs edge` (Let's Encrypt renewals) |
| Site, 502 or 504 | the edge answers but the api does not | `docker compose … logs web`: a request's line ends `upstream="<address>" <status> <connect time>`, « - » for no connection (nginx writes no error line about a request: it would carry a link's token), then `logs api` |
| Traitements | `/api/health/deep` answered 503, or 200 with `"status":"warning"` where a start step failed alone | its body names the failing part: the queue (above), the disk (above), the archive (the bucket), or `startSteps`: a start step that failed (`readings.failedStartSteps` names it; `docker compose exec api cat var/start-steps/<step>.failed` shows what it said; the server started without it, and the next start runs it again) |
| Base / Copie / Fichiers / Annuelle / Relecture | a backup step failed, or did not report within its interval: told at the first, red until its next success. Base also: a hole in the archive, or changes waiting for it | `docker compose … logs backup`, then « A hole in the archive », « Changes wait for the archive », « The yearly archive » or « A read-back found damage » when the log says so; otherwise run the step by hand, `… exec backup twes-backup diff` (or `copy`, `files`, `yearly`, `verify`) |
| Suivi des erreurs | GlitchTip itself is down | the monitor's machine |

A new error in GlitchTip that repeats is a bug for master; one that comes with a red line is an incident here.
