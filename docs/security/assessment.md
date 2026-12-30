# Security assessment — 2026-10-25

What was checked on master at d60b916e, by what means, and what is left. No review proves an application safe. This one
ties each OWASP category to the code, test or gate that holds it, names every gap found, and checks every image a shop
runs against the public CVE databases. The four lens reports (file:line evidence, each claim graded) were written to
`var/claude/security/map-{access,auth,injection,supply}.md` on the developer's machine.

## How

- **Dependencies**: `make audit` (composer audit, npm audit on production dependencies): 0 vulnerabilities.
- **Images**: Trivy 0.67.2 (a version predating the March 2026 compromise of Trivy's releases, with a fresh database),
  HIGH and CRITICAL, over the seven images a shop runs: the release's api, web and database by digest
  (v2026.10.25.1), `caddy:2.11.7-alpine`, `centrifugo/centrifugo:v6.10.1`, `gotenberg/gotenberg:8.38.1`,
  `postgres:18.6-trixie`. Each critical traced to the process that loads it and the input that reaches it (`ldd`,
  `php -i`, `dpkg -l`, symbols in the binary). Gotenberg was scanned again at `9.4.1` on 2026-11-13, by its index
  digest with Trivy 0.76.2: no CRITICAL or HIGH with a fix, 497 without one (173 Chromium advisories among them). Every
  image was scanned again on 2026-12-22, the bases of our three and the five others at the versions the tree then took
  (PHP 8.6.1, `gotenberg:9.16.0`, `centrifugo:v6.10.6`, `glitchtip:7.0.2`): each fixable CRITICAL or HIGH left is in
  `.trivyignore` with its verdict. `gotenberg:9.17.0` and `glitchtip:7.0.3` were scanned alone on 2026-12-26, before they
  were taken: nothing for the first, for the second what `.trivyignore` already holds. `gotenberg:9.19.1`, taken for
  GHSA-qw86-6h7w-v3h8 and GHSA-5x54-82fr-655h, was scanned alone on 2026-12-30 with Trivy 0.77.0: no CRITICAL or
  HIGH with a fix.
- **Code**: four read-only reviews against OWASP Top 10:2025 and API Security Top 10:2023: access control; authentication,
  sessions and cryptography; injection, SSRF and errors; supply chain, configuration, integrity and logging.
- **Named recent vulnerabilities**: PHP2Shell (CVE-2026-109618, CVE-2026-109619, 2026-10-21): the release's api runs
  PHP 8.5.12 under FrankenPHP 1.13.1, the fixed release; upload progress is also turned off (8ee7a7ff). phpAfterShell
  (CVE-2026-126714, GHSA-fm2m-fjf5-v3cp, 2026-11-19, critical): an interrupted write of PHP's `files` session handler
  leaves the old session's tail behind, deserialized at the next read; fixed in 8.5.13, which master runs (FrankenPHP
  1.13.6). The release out (v2026.10.30.1) runs 8.5.12, ZTS, but writes no session file: its sessions are rows of
  PostgreSQL (`PostgresSessionHandler`, since 2026-09-09) and upload progress, the advisory's unauthenticated way in, is
  off, both read at that tag and in its image. Proved on master's images on 2026-11-22: an operator's sign-in with its
  second factor and the advisory's upload-progress multipart left no `sess_*` file in the api or the worker and one more
  row in `sessions`, while a session forced through the `files` handler in the same container is found. Not reachable;
  the next release carries 8.5.13 (developer ruling 2026-11-22). React2Shell
  (CVE-2025-55182): no React or Next.js in the tree. PHP-CGI argument injection (CVE-2024-4577): no php-cgi.

Not done: no attack was sent to a running stack (OWASP ZAP is the next step, never rushed), and no exploit was
reproduced.

## Result

| | P0 | P1 | P2 | P3 |
|---|---|---|---|---|
| Access control (A01, API1, API3, API4, API5, API6) | 0 | 0 | 4 | 3 |
| Authentication, sessions, cryptography (A04, A07, API2) | 0 | 1 | 3 | 8 |
| Injection, SSRF, exceptional conditions (A05, A10, API7, API10) | 0 | 0 | 1 | 4 |
| Supply chain, configuration, integrity, logging (A02, A03, A08, A09, API8, API9) | 0 | 1 | 6 | 7 |
| **Total** | **0** | **2** | **14** | **22** |

The counts are the day's; what has been closed since is in the State column below. No exploitable injection, cross-company read or authentication bypass was found. No image carries a CVE an
unauthenticated network actor can exploit with a fix to take today.

## CVE triage of the images

Each verdict was read on the image its row names. Those the tree has moved past say so; the weekly scan
(`.github/workflows/image-scan.yml`) reads the images in use, and `.trivyignore` carries each verdict still standing.

| CVE | Image | Verdict | Why, and the fix |
|---|---|---|---|
| CVE-2026-6653 libxml2 (critical) | api | reachable, DoS | An uploaded xlsx is parsed by libxml2; with the demo on, any visitor can upload. No Debian fix. Fixed in the app: an OOXML part holding `<!DOCTYPE` is refused before it is parsed (OOXML never has one), and a shop's installation keeps the demo closed (S3, S4 below). |
| CVE-2026-6653 libxml2 | database, postgres, gotenberg | not reachable | no XML from outside reaches them (Gotenberg 9's Factur-X reads only the XML the api writes); their ports are not published |
| CVE-2026-93221 linux-libc-dev | api | fixed | kernel headers left by the build toolchain, which the prod image no longer ships (S6 below), nor 59 HIGHs with it |
| GHSA-cxf3-9h37-7rr8 labstack/echo | gotenberg | fixed | the vulnerable proxy middleware was not compiled in; Gotenberg 8.39.0 carried the fix, and 9.4.1's Go binaries show nothing |
| 70 chromium advisories (2 critical: Video, Forms), CVE-2026-109518 apt | gotenberg 8.39.0 | fixed | Gotenberg 9.4.1 carries a Chromium and an apt with no fixable HIGH or CRITICAL left (rescan of 2026-11-13); its 71 entries left `.trivyignore` |
| 173 chromium advisories with no fix | gotenberg 9.4.1 | reachable, low | Chromium renders api-built HTML with JavaScript off, no URL but its own files, and the owner's raster logo, and its conversion route only converts (`--pdf-disable-stages`); no port published; the weekly scan fails on any once a fix ships, and then a Gotenberg release takes it |
| CVE-2026-125350 Chromium XML (exploited in the wild, fixed in Chrome 157) and Chrome 157/158's other fixes | gotenberg 9.4.1 | reachable, low | the flaw needs an XML or XSLT document; Chromium here gets only text/html the api builds, typed text escaped, JavaScript off, no URL but `file:///tmp/`, the logo a raster image, so no document a person wrote reaches its XML parser. Gotenberg 9.9.0 (2026-11-19) still ships Debian trixie's Chromium 156.0.8078.79, read with `chromium --version` on 2026-11-20: the fix arrives with the first Gotenberg build on Debian's Chromium 157 or later, which the weekly image scan reads. In use now: Gotenberg 9.11.1, still Chromium 156 |
| CVE-2025-68121 Go stdlib in gosu | database, postgres | not reachable | gosu runs once at start and opens no connection; arrives with the next postgres rebuild |
| CVE-2026-78669, CVE-2026-78667 Go stdlib | caddy (the edge) 2.11.7 | fixed | HTTP/2 and range-request CPU floods on the only published port; Caddy 2.11.9 is in use since 2026-11-11 (S7 below) |
| CVE-2026-116587 go-jose | caddy (the edge, the phone door, the monitor) 2.11.7 | fixed | a crafted JWK, never reachable (no Caddyfile loads a JWT or JWK module and ACME reads none from outside); fixed in Caddy 2.11.9, in use since 2026-11-11 |
| 60 GlitchTip advisories (certifi critical; libpq5, aiohttp, pyasn1, urllib3, zlib, dnspython, msgpack, oauthlib, setuptools), 3 Gatus (go-jose, klauspost/compress, x/image) | glitchtip 7.0.0, gatus v5.38.0 (the monitor) | not reachable | read in each image on 2026-11-20: aiohttp's fixes are server-side and granian serves GlitchTip; libpq5 holds none of PostgreSQL's server or tool code; the rest sit behind features the monitor does not configure (uptime, Stripe, social sign-in, cloud storage, Gatus' OIDC) or tools that never run (pip, easy_install, apt). GlitchTip 7.0.1 is in use since 2026-12-10; Gatus v5.38.0 still. Each id left is in `.trivyignore` with its reason, read by the weekly scan, which reads the monitor's compose file |
| brotli, expat, libx11 | web | not reachable | nginx loads none of them; `nginx:1.31.11-alpine-slim` ships none |

## Findings, worst first

The findings and their fixes are as written on 2026-10-25; the State column is the tree's of 2026-12-22.

| # | Sev | Finding | Fix | Size | State |
|---|---|---|---|---|---|
| A1 | P1 | A locked account answers the right password differently from a wrong one, so the lock never stops guessing spread over many addresses | while locked, answer every password alike; tell the owner by mail instead (touches the 2026-09-22 ruling: the developer's call) | S | closed 2026-10-25 (d8de41c90): while locked, no password is compared |
| S1 | P1 | Caddy, Gotenberg, Centrifugo and Mailpit reach a shop by a mutable tag, outside the signed digests | pin them by digest in the compose files, held by a gate | S | closed 2026-10-25 (2b0463fa5), held by `scripts/gates/release-overlay.sh`; Mailpit starts on no server and no shop |
| S3 | P2 | libxml2 CVE-2026-6653 reachable through the xlsx import | refuse `<!DOCTYPE` in OOXML parts before parsing; gate every XML read | S | closed 2026-10-25 (05fd8de5c), held by `scripts/gates/xml-reads.sh` |
| S4 | P2 | the demo is on by default on a shop's installation | off once `twes install` has run (ruled 2026-10-20); today the operator unticks it (install page § 4) | S | closed 2026-11-04 (1832ede16): a shop's installation keeps the demo closed |
| S2 | P2 | no image or OS CVE scan in CI, no scheduled audit or rebuild | weekly Trivy job, pinned by digest, triage kept in `.trivyignore` | S | closed 2026-10-25 (b8279554c), `.github/workflows/image-scan.yml` |
| I1 | P2 | Gotenberg's Chromium runs JavaScript with no outbound restriction on a flat network: a future HTML injection into a PDF becomes SSRF | allow-list `file:///tmp/`, JavaScript off, an internal network with the api and worker alone; test logos and fonts still render (threat-model plan W4) | S-M | closed 2026-10-26 (62deb9ee1) |
| C1 | P2 | a removed member still lists that company's notifications in the bell | scope the notification centre to current memberships | S | closed 2026-10-25 (dff322803) |
| C2 | P2 | no sweep holds each company route to its permission for a member who lacks it | a functional sweep over the router, as `UnauthenticatedSweepTest` does for public routes | M | open |
| C3 | P2 | long in-request work has no rate or concurrency limit on the shared worker pool | limiter on exports, imports and PDFs per company | S | partly: since 2026-12-10 imports, list files, reports, the TEJ declaration and the printing of a selection run on the import worker, one at a time; a single PDF is still made in its request |
| C4 | P2 | no gate requires a raw SQL read to name its company | gate over raw reads in `api/src` | S | open |
| A2 | P2 | the operator's password skips the password policy | run it through the same policy at seed and change | S | partly: a changed password follows the policy; the seed's does not yet |
| A3 | P2 | the ruled per-company fiscal signing key is not built: the invoice chain is unkeyed | build it (ruled 2026-09-20) | M | open, deferred to a later release |
| A4 | P2 | phones fetch the root certificate over plain HTTP with no fingerprint to compare | show the authority's fingerprint on the PC and on the page that serves it | S | open |
| S5 | P2 | no container hardening (`cap_drop`, `no-new-privileges`, read-only); the edge runs as root | a hardening anchor in compose, proved by deploy-check and onprem-check | S-M | open |
| S6 | P2 | the prod api image ships a C toolchain | purge it in the prod stage, asserted by `production-image.php` | S | closed 2026-10-25 (9b1bd120e) |
| S7 | P2 | the edge carries Go stdlib DoS CVEs with no fixed Caddy release | build the edge on a fixed Go, or take Caddy 2.11.8 when out | M | closed 2026-11-11 (6278da8e7): Caddy 2.11.9 |

The 22 P3 are in the lens reports: among them, raw exception text in some 4xx answers, an unbounded id list in a query
string, session ids stored raw, a notification stop token that never expires, `npm ci` running lifecycle scripts (closed 2026-11-23: every install
script denied unless reviewed, `--strict-allow-scripts` on every install, `scripts/gates/npm-install-scripts.sh`), no
top-level `permissions:` in the workflows (closed 2026-10-25, b8279554c), and base images in Dockerfiles by tag rather than digest.

## Class: an action that cuts a person's own access, or strands a company or the platform

Swept on 2026-10-25 after the developer saw « Retirer » offered on their own row. Leaving a company, deleting one's
account and removing someone are three different acts; none may happen by a slip, and none may leave a company with
no owner or the platform with no operator.

| Action | Guard | Evidence |
|---|---|---|
| Remove oneself from a company (« Retirer » on one's own row) | refused, own reason `own_membership`; not offered on one's own row | 7c5f82e2; `MembersTest` (only owner, one of two), `RemoveMemberTest`, `members-page.spec` |
| Remove a company's last owner | refused, `last_owner` | `RemoveMember.php`; `RemoveMemberTest` |
| Delete one's own account as a company's only owner, or as an operator | refused, the companies named | `DeleteOwnAccount.php:61` |
| An operator deactivating their own account | refused | `ManageAccounts.php:67`; `PlatformAccountsTest::testAnOperatorCannotDeactivateTheirOwnAccount` |
| Remove the last second factor a company requires (a passkey) | refused, `mfa_last_factor` | `RemovePasskey.php:63` |
| Remove a required authenticator | refused: replaced, never removed | ruling 2026-10-25 09:40, `RemoveAuthenticator.php` |
| Edit or delete a built-in role (the owner's) | refused | `RoleNotEditable` |
| Every factor lost (phone and recovery codes) | not stranded: `app:mfa:replace <e-mail>` on the installation's console; an operator's on-screen reset stays refused | `ReplaceSecondFactorsCommand.php`; docs/RUNBOOK.md « Replace a lost authenticator » |
| Password forgotten | reset by mail | the reset flow |

Left as they are, with the reason:
- A member with « user.write » on a custom role can remove permissions from the role they hold; the owner keeps every
  right, so the company is never stranded.
- Two operators deactivating each other in the same moment would leave none active; the installation's console seeds
  an operator again (`app:seed`). Not worth a lock at one operator per shop.
- Leaving a company on purpose has no screen yet: « Quitter l'entreprise » is its own act if it is ever wanted.

## Certified by execution, and not

- By execution: the audits, the seven image scans, library linkage and loaded versions inside the images, the PHP
  version of the release image, tag existence for every proposed bump.
- Not by execution: every code finding above was read in the code and its tests, not reproduced against a running
  stack; whether a crafted xlsx triggers CVE-2026-6653 was not tried.
