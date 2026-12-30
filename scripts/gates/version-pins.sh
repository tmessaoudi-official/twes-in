#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Several versions are written in more than one file, and a bump that moves only one copy builds one thing locally and
# tests another in CI (docs/UPDATE.md lists every pin and its copies; docs/SPEC.md § 7, 2026-09-19). This gate
# refuses any copy that disagrees, and any copy that disappeared: a pin found nowhere is a failure, never a skip.
#   postgres image         compose.yaml (CI runs the compose service, never a pin of its own) = the backup overlay's
#                          image (infra/postgres/Dockerfile), which archives and restores beside that very server
#   postgres major         also pgBackRest's data directory (infra/postgres/pgbackrest.conf pg1-path)
#   Caddy                  compose.yaml's lan = compose.deploy.yaml's edge = a shop's edge (compose.onprem.yaml) and
#                          its public door (compose.onprem-public.yaml) = the
#                          monitor's edge (infra/monitor/compose.yaml), tag and digest alike (release-overlay.sh wants both)
#   monitor postgres       the monitor's error-tracker database (infra/monitor/compose.yaml) = compose.yaml's postgres,
#                          so one bump moves every server this project runs
#   serverVersion          every database address of the tree, wherever a tracked file writes one (the compose files,
#                          api/.env*, the shop's script, the restore drill, the Makefile; the tests and the documents
#                          write examples) = the postgres image's major
#   PHP                    infra/api/Dockerfile's frankenphp tag = composer.json's floor
#   Node                   web/.nvmrc = infra/web/Dockerfile's node image = web/package.json engines; and the
#                          tools image (infra/web/tools.Dockerfile) runs the same full version
#   Playwright             web/package-lock.json's @playwright/test = infra/web/tools.Dockerfile's ARG
#   Symfony minor          every symfony/* pinned "X.Y.*" = composer.json extra.symfony.require
#   Angular major          every @angular/* in web/package.json = @angular/core's
#   registry               the throwaway registry of the shop check (scripts/onprem/onprem-check.sh) = the staging
#                          check's (scripts/staging/staging-check.sh) = the update rehearsal's and the move check's
#   docker CLI             the tools image copies the CLI and its compose plugin from one docker image (infra/api/Dockerfile)
#   Composer               infra/api/Dockerfile's composer image = the RC lane's (infra/api/rc.Dockerfile)
#   PHP extensions         every extension infra/api/Dockerfile installs is installed by the RC lane too (it may add
#                          what FrankenPHP builds in), so the lane tests the PHP the API runs, one release later
# Usage: version-pins.sh [--root DIR]
set -uo pipefail
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
[[ "${1:-}" == "--root" && -n "${2:-}" ]] && root=$2
problems=()
problem() { problems+=("$1"); }
# grab FILE ERE: every match of ERE in FILE, one per line (nothing when the file is absent).
grab() { [[ -f "$root/$1" ]] && grep -oE "$2" "$root/$1"; }
# inline LINES: one line per value, as one space-separated line for a message.
inline() { tr '\n' ' ' <<<"$1" | sed 's/ *$//'; }

# postgres image
compose_pg=$(grab compose.yaml 'image: postgres:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
pg_major=
if [[ -z "$compose_pg" ]]; then problem "postgres image: found none in compose.yaml"
elif [[ "$(wc -l <<<"$compose_pg")" -ne 1 ]]; then problem "postgres image: compose.yaml names more than one ($(inline "$compose_pg"))"
else pg_major=${compose_pg#postgres:}; pg_major=${pg_major%%[.-]*}; fi

# The backup image is the same server with pgBackRest added: a backup taken by one release and restored by another is
# what the drill would not see.
backup_pg=$(grab infra/postgres/Dockerfile '^FROM postgres:[^[:space:]]+' | sed 's/^FROM //' | sort -u)
if [[ -z "$backup_pg" ]]; then problem "postgres image: found none in infra/postgres/Dockerfile (FROM postgres:<tag>)"
elif [[ -n "$compose_pg" && "$backup_pg" != "$compose_pg" ]]; then problem "postgres image: infra/postgres/Dockerfile builds on $backup_pg, compose.yaml runs $compose_pg"; fi
pg_path=$(grab infra/postgres/pgbackrest.conf '^pg1-path=/var/lib/postgresql/[0-9]+/' | grep -oE '[0-9]+/$' | tr -d /)
if [[ -z "$pg_path" ]]; then problem "postgres major: found no pg1-path=/var/lib/postgresql/<major>/… in infra/postgres/pgbackrest.conf"
elif [[ -n "$pg_major" && "$pg_path" != "$pg_major" ]]; then problem "postgres major: infra/postgres/pgbackrest.conf reads /var/lib/postgresql/$pg_path, the image is $pg_major"; fi

# Caddy: the deployment's edge and the development LAN door are one TLS terminator, tested in development as it serves.
lan_caddy=$(grab compose.yaml 'image: caddy:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
edge_caddy=$(grab compose.deploy.yaml 'image: caddy:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
if [[ -z "$lan_caddy" ]]; then problem "caddy image: found none in compose.yaml (the lan service)"
elif [[ -z "$edge_caddy" ]]; then problem "caddy image: found none in compose.deploy.yaml (the edge service)"
elif [[ "$edge_caddy" != "$lan_caddy" ]]; then problem "caddy image: compose.deploy.yaml's edge runs $(inline "$edge_caddy"), compose.yaml's lan $lan_caddy"; fi
shop_caddy=$(grab compose.onprem.yaml 'image: caddy:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
if [[ -z "$shop_caddy" ]]; then problem "caddy image: found none in compose.onprem.yaml (a shop's edge)"
elif [[ -n "$lan_caddy" && "$shop_caddy" != "$lan_caddy" ]]; then problem "caddy image: compose.onprem.yaml's edge runs $(inline "$shop_caddy"), compose.yaml's lan $lan_caddy"; fi
public_caddy=$(grab compose.onprem-public.yaml 'image: caddy:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
if [[ -z "$public_caddy" ]]; then problem "caddy image: found none in compose.onprem-public.yaml (a shop's edge on the internet)"
elif [[ -n "$lan_caddy" && "$public_caddy" != "$lan_caddy" ]]; then problem "caddy image: compose.onprem-public.yaml's edge runs $(inline "$public_caddy"), compose.yaml's lan $lan_caddy"; fi
monitor_caddy=$(grab infra/monitor/compose.yaml 'image: caddy:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
monitor_pg=$(grab infra/monitor/compose.yaml 'image: postgres:[^[:space:]"]+' | sed 's/^image: //' | sort -u)
if [[ -z "$monitor_caddy" ]]; then problem "caddy image: found none in infra/monitor/compose.yaml (the monitor's edge)"
elif [[ -n "$lan_caddy" && "$monitor_caddy" != "$lan_caddy" ]]; then problem "caddy image: infra/monitor/compose.yaml's edge runs $(inline "$monitor_caddy"), compose.yaml's lan $lan_caddy"; fi
if [[ -z "$monitor_pg" ]]; then problem "postgres image: found none in infra/monitor/compose.yaml (the error tracker's database)"
elif [[ -n "$compose_pg" && "$monitor_pg" != "$compose_pg" ]]; then problem "postgres image: infra/monitor/compose.yaml runs $(inline "$monitor_pg"), compose.yaml $compose_pg"; fi

# serverVersion follows the image's major
declare -A addressed=()
while IFS=: read -r file v; do
  [[ "$file" == docs/* || "$file" == *.md || "$file" == tests/* || "$file" == */tests/* ]] && continue
  addressed[$file]=1
  v=${v#serverVersion=}
  [[ -n "$pg_major" && "${v%%.*}" != "$pg_major" ]] && problem "serverVersion=$v in $file, the postgres image is $pg_major"
done < <(git -C "$root" grep -oE 'serverVersion=[0-9.]+')
# The two addresses every clone needs: one gone, or a tree git cannot search, is refused rather than read as agreement.
for file in compose.yaml api/.env; do
  [[ -n "${addressed[$file]:-}" ]] || problem "serverVersion: found none in $file"
done

# PHP minor
image_php=$(grab infra/api/Dockerfile 'frankenphp:[^[:space:]]*-php[0-9]+\.[0-9]+' | sed 's/.*-php//' | head -1)
composer_php=$([[ -f "$root/api/composer.json" ]] && jq -r '.require.php // empty' "$root/api/composer.json" | grep -oE '[0-9]+\.[0-9]+' | head -1)
if [[ -z "$image_php" ]]; then problem "PHP: found none in infra/api/Dockerfile (dunglas/frankenphp:<v>-php<X.Y>-<os>)"
elif [[ -z "$composer_php" ]]; then problem "PHP: found none in api/composer.json require.php"
elif [[ "$composer_php" != "$image_php" ]]; then problem "PHP: api/composer.json requires >=$composer_php, infra/api/Dockerfile runs $image_php"; fi

# Node major
nvmrc=$([[ -f "$root/web/.nvmrc" ]] && tr -d ' v\n' < "$root/web/.nvmrc"); nvmrc=${nvmrc%%.*}
image_node=$(grab infra/web/Dockerfile 'FROM node:[0-9]+' | grep -oE '[0-9]+$' | head -1)
# One Node image: every stage that runs Node starts from the stage that names it, so this is the only copy to read.
node_images=$(grab infra/web/Dockerfile 'FROM node:[^ ]+' | wc -l)
engines=$([[ -f "$root/web/package.json" ]] && jq -r '.engines.node // empty' "$root/web/package.json" | grep -oE '[0-9]+' | head -1)
if [[ -z "$nvmrc" ]]; then problem "Node: found none in web/.nvmrc"
else
  if [[ -z "$image_node" ]]; then problem "Node: found none in infra/web/Dockerfile (FROM node:<v>)"
  elif [[ "$image_node" != "$nvmrc" ]]; then problem "Node: infra/web/Dockerfile runs $image_node, web/.nvmrc says $nvmrc"; fi
  ((node_images > 1)) && problem "Node: infra/web/Dockerfile names $node_images node images; start every stage from the one that names it"
  if [[ -z "$engines" ]]; then problem "Node: found none in web/package.json engines.node"
  elif [[ "$engines" != "$nvmrc" ]]; then problem "Node: web/package.json engines wants >=$engines, web/.nvmrc says $nvmrc"; fi
fi

# The tools image runs the web image's Node, to the patch: a gate that passes on one and ships on another proves nothing.
image_node_full=$(grab infra/web/Dockerfile 'FROM node:[0-9]+\.[0-9]+\.[0-9]+' | head -1 | sed 's/^FROM node://')
tools_node_full=$(grab infra/web/tools.Dockerfile 'FROM node:[0-9]+\.[0-9]+\.[0-9]+' | head -1 | sed 's/^FROM node://')
if [[ -z "$tools_node_full" ]]; then problem "Node: found none in infra/web/tools.Dockerfile (FROM node:<X.Y.Z>-...)"
elif [[ -n "$image_node_full" && "$tools_node_full" != "$image_node_full" ]]; then
  problem "Node: infra/web/tools.Dockerfile runs $tools_node_full, infra/web/Dockerfile runs $image_node_full"
elif [[ -n "$nvmrc" && "${tools_node_full%%.*}" != "$nvmrc" ]]; then
  problem "Node: infra/web/tools.Dockerfile runs $tools_node_full, web/.nvmrc says $nvmrc"; fi

# Playwright: the browser build the tools image's system libraries are installed for is the one the tests run
pw_lock=$([[ -f "$root/web/package-lock.json" ]] && jq -r '.packages["node_modules/@playwright/test"].version // empty' "$root/web/package-lock.json")
pw_image=$(grab infra/web/tools.Dockerfile 'ARG PLAYWRIGHT_VERSION=[0-9.]+' | head -1 | sed 's/.*=//')
if [[ -z "$pw_lock" ]]; then problem "Playwright: found no @playwright/test in web/package-lock.json"
elif [[ -z "$pw_image" ]]; then problem "Playwright: found no ARG PLAYWRIGHT_VERSION in infra/web/tools.Dockerfile"
elif [[ "$pw_lock" != "$pw_image" ]]; then problem "Playwright: infra/web/tools.Dockerfile installs $pw_image, web/package-lock.json locks $pw_lock"; fi

# Symfony minor
if [[ -f "$root/api/composer.json" ]]; then
  sf=$(jq -r '.extra.symfony.require // empty' "$root/api/composer.json")
  mapfile -t sf_pins < <(jq -r '(.require + (."require-dev" // {})) | to_entries[] | select(.key | startswith("symfony/")) | select(.value | test("^[0-9]+\\.[0-9]+\\.\\*$")) | "\(.key) \(.value)"' "$root/api/composer.json")
  if [[ -z "$sf" ]]; then problem "Symfony: found no extra.symfony.require in api/composer.json"
  elif ((${#sf_pins[@]} == 0)); then problem "Symfony: found no symfony/* package pinned X.Y.* in api/composer.json"
  else for p in "${sf_pins[@]}"; do [[ "${p#* }" == "$sf" ]] || problem "Symfony: ${p%% *} is ${p#* }, extra.symfony.require is $sf"; done; fi
else problem "Symfony: found no api/composer.json"; fi

# Angular major
if [[ -f "$root/web/package.json" ]]; then
  mapfile -t ng < <(jq -r '((.dependencies // {}) + (.devDependencies // {})) | to_entries[] | select(.key | startswith("@angular/")) | "\(.key) \(.value)"' "$root/web/package.json")
  core=$(printf '%s\n' "${ng[@]}" | awk '$1 == "@angular/core" {print $2}' | grep -oE '[0-9]+' | head -1)
  if [[ -z "$core" ]]; then problem "Angular: found no @angular/core in web/package.json"
  else for p in "${ng[@]}"; do m=$(grep -oE '[0-9]+' <<<"${p#* }" | head -1); [[ "$m" == "$core" ]] || problem "Angular: ${p%% *} is ${p#* }, @angular/core is major $core"; done; fi
else problem "Angular: found no web/package.json"; fi

# registry: both proofs of the road push to the same registry release
onprem_registry=$(grab scripts/onprem/onprem-check.sh '^REGISTRY_IMAGE=registry:[^[:space:]]+' | sed 's/.*=//' | sort -u)
staging_registry=$(grab scripts/staging/staging-check.sh '^REGISTRY_IMAGE=registry:[^[:space:]]+' | sed 's/.*=//' | sort -u)
if [[ -z "$onprem_registry" ]]; then problem "registry image: found none in scripts/onprem/onprem-check.sh (REGISTRY_IMAGE=registry:<tag>)"
elif [[ -z "$staging_registry" ]]; then problem "registry image: found none in scripts/staging/staging-check.sh (REGISTRY_IMAGE=registry:<tag>)"
elif [[ "$staging_registry" != "$onprem_registry" ]]; then problem "registry image: scripts/staging/staging-check.sh runs $(inline "$staging_registry"), scripts/onprem/onprem-check.sh $(inline "$onprem_registry")"; fi
# The shop's other two checks start the same registry: the update rehearsal and the move check.
for copy in scripts/onprem/update-rehearsal.sh scripts/onprem/move-check.sh; do
  found=$(grab "$copy" '^REGISTRY_IMAGE=registry:[^[:space:]]+' | sed 's/.*=//' | sort -u)
  if [[ -z "$found" ]]; then problem "registry image: found none in $copy (REGISTRY_IMAGE=registry:<tag>)"
  elif [[ -n "$onprem_registry" && "$found" != "$onprem_registry" ]]; then problem "registry image: $copy runs $(inline "$found"), scripts/onprem/onprem-check.sh $(inline "$onprem_registry")"; fi
done

# docker CLI: the compose plugin is built for the CLI it ships beside
docker_cli=$(grab infra/api/Dockerfile 'COPY --from=docker:[^[:space:]]+' | sed 's/.*=//' | sort -u)
if [[ -z "$docker_cli" ]]; then problem "docker CLI: found no COPY --from=docker:<tag> in infra/api/Dockerfile"
elif [[ "$(wc -l <<<"$docker_cli")" -ne 1 ]]; then problem "docker CLI: infra/api/Dockerfile copies from $(inline "$docker_cli")"; fi

# Composer and the extensions: the RC lane (infra/api/rc.Dockerfile) is the API's toolchain on the next PHP
api_composer=$(grab infra/api/Dockerfile 'COPY --from=composer:[^[:space:]]+' | sed 's/.*=//' | sort -u)
rc_composer=$(grab infra/api/rc.Dockerfile 'COPY --from=composer:[^[:space:]]+' | sed 's/.*=//' | sort -u)
if [[ -z "$api_composer" ]]; then problem "Composer: found no COPY --from=composer:<tag> in infra/api/Dockerfile"
elif [[ "$(wc -l <<<"$api_composer")" -ne 1 ]]; then problem "Composer: infra/api/Dockerfile copies from $(inline "$api_composer")"
elif [[ ! -f "$root/infra/api/rc.Dockerfile" ]]; then problem "Composer: infra/api/rc.Dockerfile (the RC lane) is missing"
elif [[ "$rc_composer" != "$api_composer" ]]; then problem "Composer: infra/api/rc.Dockerfile copies from $(inline "${rc_composer:-nothing}"), infra/api/Dockerfile from $api_composer"; fi
exts() { grab "$1" 'install-php-extensions( +[a-z0-9_]+)+' | sed 's/install-php-extensions//' | tr ' ' '\n' | sed '/^$/d' | sort -u; }
if [[ -f "$root/infra/api/rc.Dockerfile" ]]; then
  api_ext=$(exts infra/api/Dockerfile)
  missing_ext=$(comm -23 <(printf '%s\n' "$api_ext") <(exts infra/api/rc.Dockerfile) | sed '/^$/d')
  if [[ -z "$api_ext" ]]; then problem "PHP extensions: found no install-php-extensions in infra/api/Dockerfile"
  elif [[ -n "$missing_ext" ]]; then problem "PHP extensions: infra/api/rc.Dockerfile does not install $(inline "$missing_ext"), which infra/api/Dockerfile does"; fi
fi

if ((${#problems[@]})); then
  printf 'version-pins: FAIL — %d cop(ies) disagree (a bump moves every copy: docs/UPDATE.md):\n' "${#problems[@]}"
  printf '  %s\n' "${problems[@]}"
  exit 1
fi
printf 'version-pins: OK — 12 pins agree across their copies (postgres %s, Caddy %s, PHP %s, Node %s, Playwright %s, Symfony %s, Angular %s, registry %s, docker CLI %s, Composer %s, the RC lane'"'"'s %s extensions)\n' \
  "${compose_pg#postgres:}" "$(sed 's/^caddy://; s/@sha256:\(.\{12\}\).*/@\1…/' <<<"$lan_caddy")" "$image_php" "$nvmrc" "$pw_lock" "$sf" "$core" "${onprem_registry#registry:}" "${docker_cli#docker:}" "${api_composer#composer:}" "$(wc -l <<<"$api_ext")"
