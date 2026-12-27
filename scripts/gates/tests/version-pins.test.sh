#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -uo pipefail
TMPDIR=$(mktemp -d) || exit 1; export TMPDIR; trap 'rm -rf "$TMPDIR"' EXIT  # every case's fixture is made here and goes with it
GATE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/version-pins.sh
CADDY_DIGEST=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
pass=0; fail=0
check() { if [[ "$2" -eq "$3" && "$4" == *"$5"* ]]; then pass=$((pass+1)); echo "  ok   $1"; else fail=$((fail+1)); echo "  FAIL $1 (exit $2, wanted $3 with '$5')"; echo "$4" | sed 's/^/       /'; fi; }
# A tree in which every copy of every pin agrees, shaped like the real files.
tree() {
  local d; d=$(mktemp -d); git -C "$d" init -q
  mkdir -p "$d/infra/api" "$d/infra/web" "$d/infra/postgres" "$d/infra/monitor" "$d/api" "$d/web"
  cat > "$d/compose.yaml" <<'EOF'
services:
  postgres:
    image: postgres:18.6-trixie
  lan:
    image: caddy:2.11.6-alpine@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
  api:
    environment:
      DATABASE_URL: "postgresql://twes:x@postgres:5432/twes?serverVersion=18&charset=utf8"
EOF
  cat > "$d/infra/api/Dockerfile" <<'EOF'
FROM dunglas/frankenphp:1.12.7-php8.5-trixie
RUN install-php-extensions pdo_pgsql intl zip opcache bcmath
COPY --from=docker:29.9.2-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker:29.9.2-cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/libexec/docker/cli-plugins/docker-compose
COPY --from=composer:2.11.1 /usr/bin/composer /usr/bin/composer
EOF
  cat > "$d/infra/api/rc.Dockerfile" <<'EOF'
FROM php:8.6-rc-cli-trixie
RUN install-php-extensions pdo_pgsql intl zip opcache bcmath mbstring
COPY --from=composer:2.11.1 /usr/bin/composer /usr/bin/composer
EOF
  printf 'FROM postgres:18.6-trixie\nRUN apt-get install -y pgbackrest\n' > "$d/infra/postgres/Dockerfile"
  printf '[twes]\npg1-path=/var/lib/postgresql/18/docker\n' > "$d/infra/postgres/pgbackrest.conf"
  printf 'services:\n  edge:\n    image: caddy:2.11.6-alpine@sha256:%s\n' "$CADDY_DIGEST" > "$d/compose.deploy.yaml"
  printf 'services:\n  edge:\n    image: caddy:2.11.6-alpine@sha256:%s\n' "$CADDY_DIGEST" > "$d/compose.onprem.yaml"
  printf 'services:\n  public-edge:\n    image: caddy:2.11.6-alpine@sha256:%s\n' "$CADDY_DIGEST" > "$d/compose.onprem-public.yaml"
  printf 'services:\n  edge:\n    image: caddy:2.11.6-alpine@sha256:%s\n  glitchtip-db:\n    image: postgres:18.6-trixie\n' "$CADDY_DIGEST" > "$d/infra/monitor/compose.yaml"
  printf 'FROM node:26.8.2-alpine AS build\nFROM nginx:1.31.5-alpine-slim\n' > "$d/infra/web/Dockerfile"
  printf 'FROM node:26.8.2-trixie-slim\nARG PLAYWRIGHT_VERSION=1.63.0\n' > "$d/infra/web/tools.Dockerfile"
  printf '{"packages":{"node_modules/@playwright/test":{"version":"1.63.0"}}}\n' > "$d/web/package-lock.json"
  printf 'DATABASE_URL="postgresql://twes:twes@127.0.0.1:5433/twes?serverVersion=18&charset=utf8"\n' > "$d/api/.env"
  cat > "$d/api/composer.json" <<'EOF'
{
  "require": { "php": ">=8.5", "symfony/console": "8.1.*", "symfony/flex": "^2", "symfony/monolog-bundle": "^4.1" },
  "require-dev": { "symfony/browser-kit": "8.1.*" },
  "extra": { "symfony": { "require": "8.1.*" } }
}
EOF
  mkdir -p "$d/scripts/onprem" "$d/scripts/staging"
  printf 'REGISTRY_IMAGE=registry:3.1.2\n' > "$d/scripts/onprem/onprem-check.sh"
  printf 'REGISTRY_IMAGE=registry:3.1.2\n' > "$d/scripts/staging/staging-check.sh"
  printf 'REGISTRY_IMAGE=registry:3.1.2\n' > "$d/scripts/onprem/update-rehearsal.sh"
  printf 'REGISTRY_IMAGE=registry:3.1.2\n' > "$d/scripts/onprem/move-check.sh"
  printf '26\n' > "$d/web/.nvmrc"
  cat > "$d/web/package.json" <<'EOF'
{
  "engines": { "node": ">=26.0.0" },
  "dependencies": { "@angular/core": "^22.1.0", "@angular/material": "^22.1.6", "rxjs": "~7.8.0" },
  "devDependencies": { "@angular/cli": "^22.1.5" }
}
EOF
  echo "$d"
}
run() { git -C "$1" add -A && bash "$GATE" --root "$1" 2>&1; }
echo "version-pins gate"

d=$(tree); out=$(run "$d"); check "every copy agreeing passes" $? 0 "$out" "OK — 12 pins agree"
d=$(tree); sed -i 's/caddy:2.11.6-alpine/caddy:2.11.5-alpine/' "$d/compose.deploy.yaml"
out=$(run "$d"); check "the edge on another Caddy than the LAN door is refused" $? 1 "$out" "caddy image"
d=$(tree); printf 'services:\n  edge:\n    image: nginx:1\n' > "$d/compose.deploy.yaml"
out=$(run "$d"); check "a deploy overlay without its Caddy edge is refused" $? 1 "$out" "caddy image"
d=$(tree); printf '  api:\n    environment:\n      DATABASE_URL: "postgresql://twes:x@postgres:5432/twes?serverVersion=17&charset=utf8"\n' >> "$d/compose.deploy.yaml"
out=$(run "$d"); check "the deploy overlay's database address on another major is refused" $? 1 "$out" "compose.deploy.yaml"

d=$(tree); sed -i 's/serverVersion=18/serverVersion=17/' "$d/api/.env"
out=$(run "$d"); check "a serverVersion that is not the image's major is named with its file" $? 1 "$out" "api/.env"

# A copy is found wherever it is written: the shop's script served a restored copy to a Doctrine told another major.
for copy in scripts/onprem/twes scripts/backup/restore-drill.sh Makefile; do
  d=$(tree); mkdir -p "$d/scripts/backup"
  printf 'compose exec -e "DATABASE_URL_TEMPLATE=postgresql://twes_app:{p}@backup:1/twes?serverVersion=17&charset=utf8" api true\n' > "$d/$copy"
  out=$(run "$d"); check "a serverVersion on another major in $copy is named with its file" $? 1 "$out" "serverVersion=17 in $copy, the postgres image is 18"
done
d=$(tree); mkdir -p "$d/docs" "$d/api/tests"; printf 'serverVersion=16 as an example\n' | tee "$d/docs/OLD.md" > "$d/api/tests/UrlTest.php"
out=$(run "$d"); check "an example in a document or a test is no address" $? 0 "$out" "OK"
d=$(tree); printf 'APP_ENV=dev\n' > "$d/api/.env"
out=$(run "$d"); check "an address that disappeared from api/.env is refused, not skipped" $? 1 "$out" "serverVersion: found none in api/.env"

d=$(tree); sed -i 's/">=8.5"/">=8.4"/' "$d/api/composer.json"
out=$(run "$d"); check "composer.json's php floor apart from the image is refused" $? 1 "$out" "PHP"

d=$(tree); sed -i 's/node:26.8.2/node:24.1.0/' "$d/infra/web/Dockerfile"
out=$(run "$d"); check "the web image's Node major apart from .nvmrc is refused" $? 1 "$out" "Node"

d=$(tree); sed -i '1a FROM node:24.1.0-alpine AS live' "$d/infra/web/Dockerfile"
out=$(run "$d"); check "a second Node image in the web Dockerfile is refused, whatever its version" $? 1 "$out" "Node"

d=$(tree); sed -i 's/>=26.0.0/>=24.0.0/' "$d/web/package.json"
out=$(run "$d"); check "package.json engines apart from .nvmrc is refused" $? 1 "$out" "Node"

d=$(tree); sed -i 's|"symfony/browser-kit": "8.1.\*"|"symfony/browser-kit": "8.0.*"|' "$d/api/composer.json"
out=$(run "$d"); check "a symfony/* package left on the old minor is named" $? 1 "$out" "symfony/browser-kit"

d=$(tree); sed -i 's|"@angular/cli": "^22.1.5"|"@angular/cli": "^21.2.0"|' "$d/web/package.json"
out=$(run "$d"); check "an @angular/* package on another major is named" $? 1 "$out" "@angular/cli"

d=$(tree); sed -i '/image: postgres/d' "$d/compose.yaml"
out=$(run "$d"); check "a pin that disappeared from one file is refused, not skipped" $? 1 "$out" "found none"

d=$(tree); sed -i 's/serverVersion=18/serverVersion=17/' "$d/compose.yaml" "$d/api/.env"
out=$(run "$d"); check "every serverVersion agreeing with each other but not the image is still refused" $? 1 "$out" "serverVersion"

d=$(tree); sed -i 's/node:26.8.2-trixie-slim/node:26.9.0-trixie-slim/' "$d/infra/web/tools.Dockerfile"
out=$(run "$d"); check "the tools image's Node apart from the web image's is refused" $? 1 "$out" "tools.Dockerfile"

d=$(tree); sed -i 's/^FROM node:26.8.2-trixie-slim/FROM node:24.1.0-trixie-slim/' "$d/infra/web/tools.Dockerfile"
out=$(run "$d"); check "the tools image on another Node major is refused" $? 1 "$out" "Node"

d=$(tree); sed -i 's/PLAYWRIGHT_VERSION=1.63.0/PLAYWRIGHT_VERSION=1.62.0/' "$d/infra/web/tools.Dockerfile"
out=$(run "$d"); check "a Playwright version in the tools image apart from the lock file is refused" $? 1 "$out" "Playwright"

d=$(tree); rm "$d/infra/web/tools.Dockerfile"
out=$(run "$d"); check "a missing tools Dockerfile is refused, not skipped" $? 1 "$out" "found none"

d=$(tree); sed -i 's/"1.63.0"/"1.62.0"/' "$d/web/package-lock.json"
out=$(run "$d"); check "a lock file apart from the tools image names Playwright too" $? 1 "$out" "Playwright"

d=$(tree); sed -i 's/postgres:18.6-trixie/postgres:18.7-trixie/' "$d/infra/postgres/Dockerfile"
out=$(run "$d"); check "the backup image built on another postgres than compose.yaml's is named with its file" $? 1 "$out" "infra/postgres/Dockerfile"

d=$(tree); rm "$d/infra/postgres/Dockerfile"
out=$(run "$d"); check "a missing backup image is refused, not skipped" $? 1 "$out" "infra/postgres/Dockerfile"

d=$(tree); sed -i 's|postgresql/18/docker|postgresql/17/docker|' "$d/infra/postgres/pgbackrest.conf"
out=$(run "$d"); check "pgBackRest's data directory on another major than the image is named" $? 1 "$out" "pgbackrest.conf"

d=$(tree); sed -i '/pg1-path/d' "$d/infra/postgres/pgbackrest.conf"
out=$(run "$d"); check "a pgBackRest configuration naming no data directory is refused" $? 1 "$out" "pgbackrest.conf"

d=$(tree); sed -i 's/caddy:2.11.6-alpine/caddy:2.11.5-alpine/' "$d/compose.onprem.yaml"
out=$(run "$d"); check "a shop's edge on another Caddy than the LAN door is named with its file" $? 1 "$out" "compose.onprem.yaml"

d=$(tree); sed -i "s/@sha256:$CADDY_DIGEST/@sha256:$(printf 'b%.0s' {1..64})/" "$d/compose.onprem.yaml"
out=$(run "$d"); check "a shop's edge on the same tag but another digest is refused" $? 1 "$out" "compose.onprem.yaml's edge runs"

d=$(tree); rm "$d/compose.onprem.yaml"
out=$(run "$d"); check "a missing shop overlay is refused, not skipped" $? 1 "$out" "compose.onprem.yaml"

d=$(tree); sed -i 's/caddy:2.11.6-alpine/caddy:2.11.5-alpine/' "$d/compose.onprem-public.yaml"
out=$(run "$d"); check "a shop's edge on the internet on another Caddy is named with its file" $? 1 "$out" "compose.onprem-public.yaml's edge runs"

d=$(tree); rm "$d/compose.onprem-public.yaml"
out=$(run "$d"); check "that layer missing is refused, not skipped" $? 1 "$out" "found none in compose.onprem-public.yaml"

d=$(tree); sed -i 's/caddy:2.11.6-alpine/caddy:2.11.5-alpine/' "$d/infra/monitor/compose.yaml"
out=$(run "$d"); check "the monitor's edge on another Caddy than the LAN door is named with its file" $? 1 "$out" "infra/monitor/compose.yaml"

d=$(tree); sed -i 's/postgres:18.6-trixie/postgres:17.6-trixie/' "$d/infra/monitor/compose.yaml"
out=$(run "$d"); check "the monitor's database on another postgres than compose.yaml's is named with its file" $? 1 "$out" "infra/monitor/compose.yaml"

d=$(tree); rm "$d/infra/monitor/compose.yaml"
out=$(run "$d"); check "a missing monitor compose file is refused, not skipped" $? 1 "$out" "infra/monitor/compose.yaml"

d=$(tree); sed -i 's/registry:3.1.2/registry:3.0.0/' "$d/scripts/staging/staging-check.sh"
out=$(run "$d"); check "the staging check's registry apart from the shop check's is named with its file" $? 1 "$out" "scripts/staging/staging-check.sh"

d=$(tree); rm "$d/scripts/onprem/onprem-check.sh"
out=$(run "$d"); check "a missing shop check is refused, not skipped" $? 1 "$out" "scripts/onprem/onprem-check.sh"

for copy in update-rehearsal move-check; do
  d=$(tree); sed -i 's/registry:3.1.2/registry:3.0.0/' "$d/scripts/onprem/$copy.sh"
  out=$(run "$d"); check "the $copy's registry apart from the shop check's is named with its file" $? 1 "$out" "scripts/onprem/$copy.sh"
  d=$(tree); rm "$d/scripts/onprem/$copy.sh"
  out=$(run "$d"); check "a missing $copy is refused, not skipped" $? 1 "$out" "scripts/onprem/$copy.sh"
done

d=$(tree); sed -i '0,/docker:29.9.2-cli/s//docker:29.9.0-cli/' "$d/infra/api/Dockerfile"
out=$(run "$d"); check "the docker CLI and its compose plugin copied from two releases are refused" $? 1 "$out" "docker CLI"

d=$(tree); sed -i '/COPY --from=docker/d' "$d/infra/api/Dockerfile"
out=$(run "$d"); check "a tools image copying no docker CLI is refused, not skipped" $? 1 "$out" "docker CLI"

d=$(tree); sed -i 's/composer:2.11.1/composer:2.10.3/' "$d/infra/api/rc.Dockerfile"
out=$(run "$d"); check "the RC lane on another Composer than the API image is named with its file" $? 1 "$out" "infra/api/rc.Dockerfile"

d=$(tree); sed -i '/COPY --from=composer/d' "$d/infra/api/Dockerfile"
out=$(run "$d"); check "an API image copying no Composer is refused, not skipped" $? 1 "$out" "Composer"

d=$(tree); rm "$d/infra/api/rc.Dockerfile"
out=$(run "$d"); check "a missing RC lane image is refused, not skipped" $? 1 "$out" "infra/api/rc.Dockerfile"

d=$(tree); sed -i 's/ bcmath mbstring/ mbstring/' "$d/infra/api/rc.Dockerfile"
out=$(run "$d"); check "the RC lane missing an extension the API installs is named with the extension" $? 1 "$out" "bcmath"

d=$(tree)
out=$(run "$d"); check "the RC lane may add an extension FrankenPHP builds in (mbstring)" $? 0 "$out" "version-pins: OK"

echo; echo "$pass passed, $fail failed"; [[ $fail -eq 0 ]]
