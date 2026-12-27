#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# The on-premises check (docs/START.md § 16): a shop's installation on this machine, run by scripts/onprem/twes as a
# shop's scheduled tasks run it, from a clone of an origin holding release tags, with a local registry standing in for
# GHCR:
#   install      twes update on a machine where nothing runs deploys the one release out (A) by digest
#   two doors    https://localhost and https://<this machine's address> answer, trusting the edge's own authority,
#                whose root certificate plain HTTP serves for a phone, and plain HTTP sends the rest on to HTTPS,
#                the authority's private keys beside it included, however their path is written
#   signing in   the operator app:seed --without-company makes signs in at https://localhost
#   tailscale    twes tailscale on opens one more door, on this computer alone, for the shop's Tailscale name: sign-in and
#                the realtime socket pass, the journal names the device Tailscale says, the shop's network reaches neither
#                that door nor another's address through its own, the shop starts again while Tailscale holds
#                port 443 of its own address, and off closes it. Tailscale is played by a stand-in,
#                or, with TWES_CHECK_TAILNET=real, is this machine's own, its name's port 443 free: https://<its name>,
#                with its real certificate, is then asked from here, and closed at the end
#   public       twes public on opens an edge of its own at a name of its own, whose certificate an authority of its own
#                signs here, as no public one can reach this machine: the name's address, its resolver and the shop's own
#                are stand-ins, the door is not. It answers that name alone, with HSTS, cuts a visitor that never ends its
#                headers and holds back one that asks too much, which the shop's own network never is, and refuses the
#                operator, whom only the shop reaches; off closes it
#   rehearsal    twes rehearse tries a second release (B) on a copy of the shop's latest backup: green, its proof naming
#                B's three images, then red naming the rule once a row of the shop breaks one B's migration adds for new
#                rows alone; the shop's containers, releases, database and backups stay as they were, and no copy is left
#   rollback     B, with one migration more and an api that fails its deep health: twes update
#                backs up first, deploys B, reads it unhealthy and starts A again on B's schema, where A answers; B is
#                written down as failed here, the operator is told in the application, and still signs in
#   restore      the commands twes restore-commands prints, the same a failed rollback's alert mails, run as written,
#                take the database back to the backup made before B: B's table gone, the operator there, A healthy
#   signatures   A and B are tagged by tag-release.sh with a key made for the check, which the shop pins as it would the
#                developer's; a newer tag nobody signed (C) is refused before anything moves, written down, and the
#                operator told in the application
#   breach       the two blocks of docs/RUNBOOK.md « A suspected breach on a shop's computer », read from the page and run:
#                every session ended, four values renewed, the old password refused, the shop healthy on the new ones
#   lost         the computer gone, its containers and volumes with it: on another clone, twes recover brings the shop back
#                from the keys twes escrow sealed and the backups' folder that survived, to its last archived change,
#                passing over the tag nobody signed (C), B taken back by its publisher; it signs in and backs up again
# What it checks is the working tree as it is, committed or not: a snapshot commit made through a temporary index (the
# real index is never touched), as make staging-check makes. B is that snapshot with one migration more, and an api
# whose secret MONITOR_TOKEN is another than the one its health is read with: it starts, on the shop's data as on the
# rehearsal's copy, and reads as unhealthy as a broken release does.
# The edge publishes 80 and 443, as a shop's does, so both must be free. Runs under the compose project
# `twes-onprem-check` only, with a registry of its own on 127.0.0.1, and removes its containers, volumes, images and
# directories at the end.
# Usage: [TWES_CHECK_TAILNET=real] scripts/onprem/onprem-check.sh   (make onprem-check)
set -euo pipefail

PROJECT=twes-onprem-check
REGISTRY_PORT=5099
PREFIX=localhost:$REGISTRY_PORT/twes-onprem-check
REGISTRY_NAME=$PROJECT-registry
REGISTRY_IMAGE=registry:3.1.5
A=v2026.10.20.1 B=v2026.10.21.1
OPERATOR=operator@onprem-check.twes.test
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
bash "$root/scripts/lib/host-needs.sh" onprem-check curl flock gpg ip jq python3
[[ "${COMPOSE_PROJECT_NAME:-$PROJECT}" == "$PROJECT" ]] || { echo "onprem-check: refuses COMPOSE_PROJECT_NAME=$COMPOSE_PROJECT_NAME, it runs as $PROJECT only" >&2; exit 2; }
# The project's name overrides the one compose.yaml gives, which is the development stack's; no profile of the
# Makefile's (its LAN door) reaches the shop's compose.
export COMPOSE_PROJECT_NAME=$PROJECT COMPOSE_PROFILES=
unset COMPOSE_FILE
WORK=$(mktemp -d)
shop=$WORK/shop/twes-in
values=$WORK/shop/etc/install.env
state=$WORK/shop/etc/state
export TWES_VALUES=$values
# The publisher's keyring holds the check's own key, never the developer's, and the host's git settings (a global
# commit.gpgsign among them) reach none of the check's repositories.
export GNUPGHOME=$WORK/gnupg GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
C=v2026.10.22.1
revisions=()

started=$(date +%s); step_started=$started
step() { local now; now=$(date +%s); printf 'onprem-check: %-62s %4ss\n' "$1" "$((now - step_started))"; step_started=$now; }
fail() { echo "onprem-check: FAIL — $*" >&2; exit 1; }
# Who holds the edge's ports, said when a start fails rather than « address already in use » left to be guessed at.
# shellcheck source=scripts/lib/edge-ports.sh
source "$root/scripts/lib/edge-ports.sh"
# shellcheck source=scripts/lib/files-volume.sh
source "$root/scripts/lib/files-volume.sh"
twes() { bash "$shop/scripts/onprem/twes" "$@"; }
dc() { (cd "$shop" && LAN_HOST=$(cat "$state/lan-host") bash scripts/deploy/deploy.sh --compose "$values" "$@"); }
sql() { dc exec -T postgres psql -U twes -d twes -tAc "$1"; }
value() { awk -v k="$1" 'index($0, k "=") == 1 { v = substr($0, length(k) + 2) } END { print v }' "$values"; }

cleanup() {
  local status=$? revision part
  # Before the installation goes: left open, this machine's Tailscale name would lead to nothing.
  [[ -z "${tailnet_open:-}" ]] || tailscale serve --https=443 off >/dev/null || echo "onprem-check: tailscale still serves port 443: tailscale serve --https=443 off" >&2
  if ((status != 0)) && [[ -f "$state/lan-host" ]]; then dc logs --no-color --tail 60 edge web api migrate backup 2>/dev/null || true; fi
  files_volume_gone "$PROJECT"
  # By the project's name alone: whichever release's checkout is current, its containers and volumes go.
  docker compose -p "$PROJECT" down --volumes --remove-orphans >/dev/null 2>&1 || true
  docker volume ls -q --filter "label=com.docker.compose.project=$PROJECT" | xargs -r docker volume rm -f >/dev/null 2>&1 || true
  # A rehearsal removes its own copy; one this check was cut in, or one that failed to, goes here.
  if [[ -d "$WORK/shop/etc/rehearsal" ]]; then
    docker compose -p twes-rehearsal down --volumes --remove-orphans >/dev/null 2>&1 || true
    docker volume ls -q --filter label=com.docker.compose.project=twes-rehearsal | xargs -r docker volume rm -f >/dev/null 2>&1 || true
  fi
  docker rm -f "$REGISTRY_NAME" "$PROJECT-tailscale" >/dev/null 2>&1 || true
  # Only what this check built and pulled: its two revisions' images, and whatever sits under its own prefix.
  for revision in "${revisions[@]}"; do
    for part in api web database; do docker image rm -f "twes-release-$part:$revision" >/dev/null 2>&1 || true; done
  done
  docker image ls --format '{{.Repository}}:{{.Tag}}' | grep "^$PREFIX/" | xargs -r docker image rm -f >/dev/null 2>&1 || true
  docker image ls --format '{{.Repository}}@{{.Digest}}' | grep "^$PREFIX/" | xargs -r docker image rm -f >/dev/null 2>&1 || true
  # The surviving folder's files belong to the database's own account, which only a container's root may remove.
  [[ ! -d "$WORK/drive" ]] || docker run --rm --network none -v "$WORK/drive:/drive" --entrypoint sh "$REGISTRY_IMAGE" -c 'rm -rf /drive/*' || true
  for part in "$GNUPGHOME" "$WORK/shop/etc/release-keys" "$WORK/new/etc/release-keys"; do [[ -d "$part" ]] && GNUPGHOME=$part gpgconf --kill all; done
  rm -rf "$WORK"
  exit "$status"
}
trap cleanup EXIT

for port in 80 443 "$REGISTRY_PORT"; do
  (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null && { edge_ports_held; fail "127.0.0.1:$port is taken: a shop's edge needs 80 and 443, the check's registry $REGISTRY_PORT"; }
done

# The working tree as one commit on top of HEAD, made in a copy of the index.
git_dir=$(git -C "$root" rev-parse --absolute-git-dir)
cp "$git_dir/index" "$WORK/index"
GIT_INDEX_FILE=$WORK/index git -C "$root" add -A
edge_ports_in_index "$root" "$WORK/index" || fail "this machine's ports 80 and 443 cannot be published"
tree=$(GIT_INDEX_FILE=$WORK/index git -C "$root" write-tree)
snapshot=$(git -C "$root" -c user.name=onprem-check -c user.email=onprem-check@twes.test commit-tree "$tree" -p HEAD -m "onprem-check snapshot")
git init -q --bare "$WORK/origin.git"
git -C "$root" push -q "$WORK/origin.git" "$snapshot:refs/heads/master"
git clone -q "$WORK/origin.git" "$WORK/publish"
git -C "$WORK/publish" config user.name onprem-check
git -C "$WORK/publish" config user.email onprem-check@twes.test
mkdir -m 700 "$GNUPGHOME"
gpg --batch --quiet --passphrase '' --quick-generate-key 'onprem-check <onprem-check@twes.test>' ed25519 sign never
export TWES_RELEASE_KEY
TWES_RELEASE_KEY=$(gpg --batch --with-colons --list-secret-keys | awk -F: '$1 == "fpr" { print $10; exit }')
gpg --batch --armor --export "$TWES_RELEASE_KEY" > "$WORK/release-key.asc"
step "snapshot $snapshot cloned to an origin and a publisher, its release key made"

docker run -d --name "$REGISTRY_NAME" --log-opt max-size=10m --log-opt max-file=5 -p "127.0.0.1:$REGISTRY_PORT:5000" "$REGISTRY_IMAGE" >/dev/null
for _ in $(seq 1 30); do (exec 3<>"/dev/tcp/127.0.0.1/$REGISTRY_PORT") 2>/dev/null && break; sleep 1; done
files_volume "$PROJECT" "$REGISTRY_IMAGE" || fail "the files' volume could not be made"
release() { # tag: the publisher's HEAD built, pushed, tagged by digest, and the tag pushed to the origin
  revisions+=("$(git -C "$WORK/publish" rev-parse HEAD)")
  bash "$WORK/publish/scripts/release/publish.sh" "$PREFIX" "$WORK/$1.env" > "$WORK/publish-$1.log" 2>&1 \
    || { tail -n 40 "$WORK/publish-$1.log" >&2; fail "publish.sh failed for $1"; }
  git -C "$WORK/publish" fetch -q origin
  (cd "$WORK/publish" && bash scripts/release/tag-release.sh "$PREFIX" "$1") > "$WORK/tag-$1.log" 2>&1 \
    || { cat "$WORK/tag-$1.log" >&2; fail "tag-release.sh failed for $1"; }
  git -C "$WORK/publish" push -q origin "$1"
}
release "$A"
step "$A built from the snapshot, pushed and tagged by digest"

# The shop: a clone of the origin, its values as new-instance.sh --onprem writes them, its mail going nowhere.
git clone -q "$WORK/origin.git" "$shop"
mkdir -p "$(dirname "$values")"
bash "$shop/scripts/deploy/new-instance.sh" --onprem "$values" >/dev/null
fact() { sed -i "s|^$1=.*|$1=$2|" "$values"; grep -q "^$1=$2\$" "$values" || fail "could not set $1"; }
fact MAILER_DSN null://null
fact MAILER_SENDER no-reply@onprem-check.twes.test
out=$(twes pin-key "$WORK/release-key.asc" 2>&1) || fail "the shop could not pin the release key: $out"
[[ "$out" == *"$TWES_RELEASE_KEY"* ]] || fail "pinning did not show the key's fingerprint: $out"

# The operator signs in only from a private address (ShopNetwork): a machine whose own is none, as a cloud container's can
# be, is asked at Docker's bridge instead.
private() { [[ "$1" =~ ^(10\.|127\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.) ]]; }
found=$(ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p')
if [[ -n "$found" ]] && ! private "$found"; then
  bridge=$(docker network inspect bridge --format '{{(index .IPAM.Config 0).Gateway}}') || fail "Docker's bridge names no address"
  private "$bridge" || fail "neither this machine's address ($found) nor Docker's bridge ($bridge) is a private one"
  echo "LAN_HOST=$bridge" >> "$values"
  step "NOT CHECKED: how twes finds the shop's address, $found being no private one: asked at $bridge"
fi
out=$(twes update 2>&1) || { echo "$out" >&2; edge_ports_held; fail "the first install did not come up"; }
[[ "$out" == *"updated to $A"* ]] || fail "the first install did not deploy $A: $out"
step "installed: $A deployed by twes update, healthy through its edge"
# shellcheck source=scripts/deploy/secrets-stay-files.sh
source "$root/scripts/deploy/secrets-stay-files.sh"
secrets_stay_files "$values"
step "no container holds a secret in its environment"

lan=$(cat "$state/lan-host")
site=shop.onprem-check.test  # the public address asked for below
# Asked directly: an outbound proxy this machine may go through would be asked for its own address, and refuse it, which
# reads as a door that stays shut. curl looks for the name in the address, whatever --connect-to says.
direct="localhost,127.0.0.1,$lan,$site,elsewhere.example"
export NO_PROXY="${NO_PROXY:+$NO_PROXY,}$direct" no_proxy="${no_proxy:+$no_proxy,}$direct"
curl -fsS --max-time 10 -o "$WORK/root.crt" http://localhost/root.crt || fail "plain HTTP did not serve the root certificate"
ask() { curl -sS --max-time 15 --cacert "$WORK/root.crt" "$@"; }
for door in localhost "$lan"; do
  ask "https://$door/api/health" | grep -q '"status":"ok"' || fail "https://$door does not answer with a certificate the edge's authority signed"
done
redirect=$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' "http://$lan/invoices?x=1")
[[ "$redirect" == "308 https://$lan/invoices?x=1" ]] || fail "plain HTTP answered [$redirect], wanted 308 to https://$lan/invoices?x=1"
# The authority's private keys sit beside the root certificate plain HTTP serves to the shop's network: with one, anyone
# there could stand in for the installation before every phone that trusts it. Each way of naming them is sent on.
dc exec -T edge test -s /data/caddy/pki/authorities/local/root.key || fail "the edge's authority keeps no root.key where it was looked for"
for path in /root.key /intermediate.key /ROOT.KEY /root.crt/../root.key /root.crt%2F..%2Froot.key /%2e/root.key //root.key; do
  answer=$(curl -sS --path-as-is -o "$WORK/probe" -w '%{http_code}' "http://$lan$path")
  [[ "$answer" == 308 ]] && ! grep -q 'PRIVATE KEY' "$WORK/probe" || fail "plain HTTP answered $path with $answer, wanted the redirect and no key"
done
step "both doors answer: https://localhost and https://$lan; no key of the authority on plain HTTP"
# A computer's own IPv6 address is on the internet, no router's forward before it: nothing of the shop listens on one.
if [[ -s /proc/net/if_inet6 ]]; then
  for port in 80 443; do
    code=0; curl -gsS --noproxy '*' --max-time 5 -o /dev/null "http://[::1]:$port/" 2>/dev/null || code=$?
    [[ $code -eq 7 ]] || fail "port $port of this computer's IPv6 address was not refused (curl's exit $code): the shop is published there"
  done
  step "nothing answers on this computer's IPv6 addresses"
else step "NOT CHECKED: this computer has no IPv6, so nothing says the shop stays off it"; fi

password=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
printf '%s\n' "$password" | dc exec -T api bin/console app:seed --no-interaction --operator-email="$OPERATOR" --operator-password-stdin --without-company >/dev/null \
  || fail "app:seed --without-company could not make the operator"
signs_in() {
  local csrf code me
  csrf=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
  rm -f "$WORK/jar"
  code=$(ask -c "$WORK/jar" -o /dev/null -w '%{http_code}' -H 'Origin: https://localhost' -H "csrf-token: $csrf" -H 'Content-Type: application/json' \
    --data "{\"email\":\"$OPERATOR\",\"password\":\"$password\"}" https://localhost/api/auth/login)
  [[ "$code" == 200 ]] || fail "$1: signing in at https://localhost answered $code"
  me=$(ask -b "$WORK/jar" -H 'Origin: https://localhost' -H "csrf-token: $csrf" https://localhost/api/auth/me)
  [[ "$me" == *"\"$OPERATOR\""* ]] || fail "$1: the session did not read /api/auth/me: $me"
}
# 200 alone is a health with nothing to say: a start step that failed answers 200 too, named in the body.
deep() {
  local code
  code=$(ask -o "$WORK/deep.json" -w '%{http_code}' -H @"$WORK/health.header" https://localhost/api/health/deep)
  [[ "$code" != 200 || "$(jq -r .status "$WORK/deep.json")" == ok ]] || code="200, $(jq -c '.readings.failedStartSteps' "$WORK/deep.json") failed"
  echo "$code"
}
printf 'Authorization: Bearer %s\n' "$(value MONITOR_TOKEN)" > "$WORK/health.header"
signs_in "installed"
step "the operator signs in at https://localhost"

# Tailscale on: what the shop's own devices reach from anywhere.
case "${TWES_CHECK_TAILNET:-stand-in}" in
  real)
    export TWES_TAILSCALE=tailscale
    tailnet=$(tailscale status --json | jq -r '.Self.DNSName | rtrimstr(".")')
    [[ "$(tailscale serve status --json | jq -r '.TCP["443"] // "free"')" == free ]] || fail "port 443 of $tailnet is already used here (tailscale serve status)"
    tailnet_open=yes
    through() { curl -sS --max-time 90 "https://$tailnet$1" "${@:2}"; }
    device=$(tailscale ip -4) ;;
  stand-in)
    export TWES_TAILSCALE=$WORK/tailscale
    tailnet=shop-pc.tail0000.ts.net device=100.101.102.103
    cat > "$TWES_TAILSCALE" <<EOF
#!/usr/bin/env bash
case "\$*" in
  "status --json --peers=false") echo '{"BackendState": "Running", "Self": {"DNSName": "$tailnet."}, "CertDomains": ["$tailnet"]}' ;;
  "serve status --json") cat "$WORK/serve" 2>/dev/null || echo '{}' ;;
  # As Tailscale does, it listens on 443 of an address of its own, which a port published on every address refuses.
  "serve --bg --https=443 "*) docker run -d --name $PROJECT-tailscale -p 127.0.0.3:443:443 $REGISTRY_IMAGE >/dev/null || exit 1
    echo '{"TCP": {"443": {"HTTPS": true}}, "Web": {"$tailnet:443": {"Handlers": {"/": {"Proxy": "'"\${*: -1}"'"}}}}}' > "$WORK/serve" ;;
  "serve --https=443 off") docker rm -f $PROJECT-tailscale >/dev/null && rm "$WORK/serve" ;;
  *) exit 2 ;;
esac
EOF
    chmod +x "$TWES_TAILSCALE"
    # What twes asks at the name itself is answered here as Tailscale would: by the door the rule names.
    mkdir "$WORK/bin"; real_curl=$(command -v curl)
    cat > "$WORK/bin/curl" <<EOF
#!/usr/bin/env bash
[[ "\$*" == *"https://$tailnet/"* && -s "$WORK/serve" ]] || exec "$real_curl" "\$@"
exec "$real_curl" -sS --max-time 15 -H "Host: $tailnet" -H 'X-Forwarded-Proto: https' "\$(jq -r '.Web[].Handlers["/"].Proxy' "$WORK/serve")/api/health"
EOF
    chmod +x "$WORK/bin/curl"; PATH=$WORK/bin:$PATH
    # As Tailscale passes a request on: the name as Host, https, and the device's address over whatever it claimed.
    through() { curl -sS --max-time 15 -H "Host: $tailnet" -H 'X-Forwarded-Proto: https' -H "X-Forwarded-For: $device" "$(jq -r '.Web[].Handlers["/"].Proxy' "$WORK/serve")$1" "${@:2}"; } ;;
  *) fail "TWES_CHECK_TAILNET=$TWES_CHECK_TAILNET: real, or nothing" ;;
esac
out=$(echo yes | twes tailscale on 2>&1) || fail "twes tailscale on: $out"
through /api/health | grep -q '"status":"ok"' || fail "https://$tailnet does not answer"
last_sign_in() { sql "SELECT ip FROM audit_log WHERE action = 'auth.login' ORDER BY id DESC LIMIT 1"; }
sign_in_through() { # what asks, the origin, then what it adds
  local csrf; csrf=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
  "$1" "$2/api/auth/login" -o "$WORK/signed-in.json" -w '%{http_code}' -H "Origin: $3" -H "csrf-token: $csrf" -H 'Content-Type: application/json' \
    --data "{\"email\":\"$OPERATOR\",\"password\":\"$password\"}" "${@:4}"
}
code=$(sign_in_through through '' "https://$tailnet")
[[ "$code" == 200 ]] || fail "signing in at https://$tailnet answered $code"
[[ "$(last_sign_in)" == "$device" ]] || fail "the journal names $(last_sign_in) for a sign-in from $device over Tailscale"
upgrade=$(through /connection/websocket -o /dev/null -w '%{http_code}' --http1.1 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
  -H "Sec-WebSocket-Key: $(head -c 16 /dev/urandom | base64)" -H "Origin: https://$tailnet" --max-time 3 2>/dev/null || true)
[[ "$upgrade" == 101 ]] || fail "the realtime socket did not upgrade at https://$tailnet: $upgrade"
# The shop's network: the door is not there, and an address claimed at its own door is not believed.
! curl -s -o /dev/null --max-time 5 -H "Host: $tailnet" "http://$lan:8446/api/health" || fail "Tailscale's door answers on the shop's network, at http://$lan:8446"
code=$(sign_in_through ask "https://$lan" "https://$lan" -H 'X-Forwarded-For: 100.99.99.99')
[[ "$code" == 200 && "$(last_sign_in)" != 100.99.99.99 ]] || fail "https://$lan answered $code, and the journal took the address the client claimed: $(last_sign_in)"
[[ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 -H 'Host: elsewhere.example' http://127.0.0.1:8446/api/health || true)" != 200 || "$(curl -s --max-time 5 -H 'Host: elsewhere.example' http://127.0.0.1:8446/api/health)" != *status* ]] \
  || fail "Tailscale's door answers another name"
[[ "$(twes tailscale status)" == "https://$tailnet, which mailed links carry"* ]] || fail "twes tailscale status says: $(twes tailscale status)"
# The computer restarted: the edge comes back while Tailscale already listens.
dc rm -sf edge >/dev/null 2>&1
out=$(twes start 2>&1) || fail "the shop does not start again once Tailscale listens: $out"
through /api/health --retry 10 --retry-delay 1 --retry-all-errors | grep '"status":"ok"' >/dev/null || fail "https://$tailnet does not answer once the shop started again"
ask "https://$lan/api/health" --retry 10 --retry-delay 1 --retry-all-errors | grep '"status":"ok"' >/dev/null || fail "https://$lan does not answer once the shop started again"
out=$(echo yes | twes tailscale off 2>&1) || fail "twes tailscale off: $out"
tailnet_open=
! curl -s -o /dev/null --max-time 5 http://127.0.0.1:8446/ || fail "Tailscale's door is still open once off"
ask https://localhost/api/health | grep -q '"status":"ok"' || fail "https://localhost no longer answers once Tailscale is off"
step "Tailscale (${TWES_CHECK_TAILNET:-a stand-in}): signed in, the device named, the door shut to the shop, then off"

# Public on: what the whole internet reaches, through an edge of its own.
printf 'PUBLIC_CERTIFICATE=internal\n' >> "$values"
mkdir "$WORK/internet"
plain_curl=$(command -v curl)
# The internet as twes asks it: the shop's address, where its name leads, and its certificate, signed here by the public
# edge's own authority, whose root is read from it. The name itself is asked for real, at its door.
cat > "$WORK/internet/curl" <<EOF
#!/usr/bin/env bash
case "\$*" in
  *https://api.ipify.org*) echo 203.0.113.9 ;;
  *"name=$site&type=AAAA"*) echo '{"Status":0}' ;;
  *"name=$site&type=A"*) echo '{"Status":0,"Answer":[{"name":"$site.","type":1,"TTL":60,"data":"203.0.113.9"}]}' ;;
  *"https://$site/"*)
    edge=\$(docker ps -q --filter label=com.docker.compose.project=$PROJECT --filter label=com.docker.compose.service=public-edge)
    docker exec "\$edge" cat /data/caddy/pki/authorities/local/root.crt > "$WORK/public.crt" || exit 60
    exec "$plain_curl" --cacert "$WORK/public.crt" "\$@" ;;
  *) exec "$plain_curl" "\$@" ;;
esac
EOF
chmod +x "$WORK/internet/curl"; PATH=$WORK/internet:$PATH
at_door=(--connect-to "$site:443:127.0.0.1:8447")
outside() { curl -sS --max-time 15 "${at_door[@]}" "https://$site$1" "${@:2}"; }
out=$(echo "$site" | TWES_PUBLIC_PAUSE=2 twes public on "$site" 2>&1) || fail "twes public on: $out"
[[ "$(twes public status)" == "https://$site: its edge answers with a certificate, and its name leads to the shop's internet address (203.0.113.9). "* ]] || fail "twes public status says: $(twes public status)"
# The operator's side of the shop is not reached from the internet, their password right or not (`ShopNetwork`).
code=$(sign_in_through outside '' "https://$site")
[[ "$code" == 401 && "$(jq -r .error "$WORK/signed-in.json")" == operator_outside ]] || fail "the operator signing in at https://$site answered $code, $(cat "$WORK/signed-in.json")"
# The same person as one of the shop's own for that one sign-in: anybody else signs in there.
sql "UPDATE \"user\" SET is_platform_operator = false WHERE email = '$OPERATOR'" >/dev/null
code=$(sign_in_through outside '' "https://$site" -H 'X-Forwarded-For: 100.99.99.99')
sql "UPDATE \"user\" SET is_platform_operator = true WHERE email = '$OPERATOR'" >/dev/null
[[ "$code" == 200 && "$(last_sign_in)" != 100.99.99.99 ]] || fail "signing in at https://$site answered $code, and the journal names $(last_sign_in)"
upgrade=$(outside /connection/websocket -o /dev/null -w '%{http_code}' --http1.1 -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
  -H "Sec-WebSocket-Key: $(head -c 16 /dev/urandom | base64)" -H "Origin: https://$site" --max-time 3 2>/dev/null || true)
[[ "$upgrade" == 101 ]] || fail "the realtime socket did not upgrade at https://$site: $upgrade"
[[ "$(outside / -o /dev/null -D -)" == *[Ss]trict-[Tt]ransport-[Ss]ecurity:\ max-age=31536000* ]] || fail "https://$site sends no HSTS"
[[ "$(ask "https://$lan/" -o /dev/null -D -)" != *[Ss]trict-[Tt]ransport-[Ss]ecurity* ]] || fail "https://$lan sends HSTS: its phones would refuse that address for a year once it changes hands"
# Refused in the TLS handshake itself (curl's 35): a certificate shown and not trusted, 60, would be an answer.
cut_short() { local code=0; curl -sS --noproxy '*' -o /dev/null --max-time 5 "$@" 2>/dev/null || code=$?; [[ $code -eq 35 ]] || { echo "curl's exit $code" >&2; return 1; }; }
cut_short --connect-to elsewhere.example:443:127.0.0.1:8447 https://elsewhere.example/ || fail "the public door answers another name"
cut_short https://127.0.0.1:8447/ || fail "the public door shows a certificate to a visitor naming no address"
python3 - "$site" <<'PY' || fail "a visitor that never ends its headers is not cut within twenty seconds"
import socket, ssl, sys
loose = ssl.create_default_context()
loose.check_hostname, loose.verify_mode = False, ssl.CERT_NONE
with loose.wrap_socket(socket.create_connection(("127.0.0.1", 8447), 5), server_hostname=sys.argv[1]) as visitor:
    visitor.sendall(b"GET /api/health HTTP/1.1\r\nHost: " + sys.argv[1].encode() + b"\r\nX-Slow: ")
    visitor.settimeout(20)
    while visitor.recv(4096):
        pass
PY
# Asked 600 times at once, past the burst nginx lets one visitor have (infra/web/nginx.conf).
held() { "$@" -Z --parallel-max 50 -o /dev/null -w '%{http_code}\n' 2>/dev/null | grep -c '^429$' || true; }
greedy=$(held outside '/api/health?[1-600]') within=$(held ask "https://$lan/api/health?[1-600]")
((greedy > 0)) || fail "a visitor asking 600 times at once is never held back at https://$site"
((within == 0)) || fail "the shop's own network is held back as the internet is: $within of 600"
out=$(echo yes | twes public off 2>&1) || fail "twes public off: $out"
! (exec 3<>/dev/tcp/127.0.0.1/8447) 2>/dev/null || fail "the public door is still open once off"
ask https://localhost/api/health | grep -q '"status":"ok"' || fail "https://localhost no longer answers once the public door is off"
step "public: one name, HSTS, a slow and a greedy visitor held, the shop's network never, off"

# B: one migration more, a table and a rule held of new rows alone, and an api that fails its deep health.
sql "CREATE TABLE onprem_check_rows (quantity INT NOT NULL)" > /dev/null
cat > "$WORK/publish/api/migrations/Version20991231000000.php" <<'PHP'
<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20991231000000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE onprem_check_b (id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('ALTER TABLE onprem_check_rows ADD CONSTRAINT onprem_check_positive CHECK (quantity > 0) NOT VALID');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE onprem_check_rows DROP CONSTRAINT onprem_check_positive');
        $this->addSql('DROP TABLE onprem_check_b');
    }
}
PHP
python3 - "$WORK/publish/compose.onprem.yaml" <<'PY'
import sys
path = sys.argv[1]
text = open(path).read()
old = "  monitor_token:\n    environment: MONITOR_TOKEN\n"
new = "  monitor_token:\n    environment: MONITOR_HEARTBEAT_TOKEN\n"
if text.count(old) != 1:
    sys.exit("compose.onprem.yaml no longer declares the monitor's token as the check expects")
open(path, "w").write(text.replace(old, new))
PY
git -C "$WORK/publish" add -A
git -C "$WORK/publish" commit -qm "onprem-check: a release with a migration more and an unhealthy api"
git -C "$WORK/publish" push -q origin HEAD:master
release "$B"
step "$B built: one migration more, its api unhealthy"

# B tried on a copy of the shop's latest backup: on rows its rule holds of, then on one that breaks it. The shop goes on.
backed_up() { dc exec -T backup twes-backup before-update < /dev/null > "$WORK/rehearsed-backup.log" 2>&1 || { cat "$WORK/rehearsed-backup.log" >&2; fail "a backup to rehearse on was not made"; }; }
repository() { dc exec -T backup twes-secrets gosu postgres pgbackrest --stanza=twes info --output=json < /dev/null | jq -c '[.[].backup[].label]'; }
as_it_was() { # when
  [[ "$(docker ps -q --no-trunc --filter "label=com.docker.compose.project=$PROJECT" | sort)" == "$running_before" ]] || fail "$1: the shop's containers are not those it ran"
  [[ "$(tail -n 1 "$WORK/shop/etc/releases/history")" == "$release_before" ]] || fail "$1: the history of its releases moved"
  [[ "$(sql "SELECT to_regclass('onprem_check_b') IS NULL")" == t ]] || fail "$1: $B's migration reached the shop's own database"
  [[ "$(repository)" == "$backups_before" ]] || fail "$1: the shop's backups changed: $(repository), they were $backups_before"
  [[ -z "$(docker ps -aq --filter label=com.docker.compose.project=twes-rehearsal; docker volume ls -q --filter label=com.docker.compose.project=twes-rehearsal; docker network ls -q --filter label=com.docker.compose.project=twes-rehearsal)" ]] \
    || fail "$1: something of the copy is still here"
  [[ ! -e "$WORK/shop/etc/rehearsal" ]] || fail "$1: the copy's values are still here"
}
sql "INSERT INTO onprem_check_rows VALUES (1)" > /dev/null
backed_up
running_before=$(docker ps -q --no-trunc --filter "label=com.docker.compose.project=$PROJECT" | sort) release_before=$(tail -n 1 "$WORK/shop/etc/releases/history") backups_before=$(repository)
twes rehearse "$B" > "$WORK/rehearse.log" 2>&1 || { cat "$WORK/rehearse.log" >&2; fail "$B does not rehearse on the shop's data"; }
proof=$WORK/shop/etc/rehearsals/$(git -C "$shop" rev-parse "$B^{tree}").ok
for part in API WEB DATABASE; do
  grep -qxF -e "$(git -C "$shop" for-each-ref --format='%(contents)' "refs/tags/$B" | grep "^TWES_${part}_IMAGE=")" "$proof" || { cat "$proof" >&2; fail "the rehearsal's proof does not name the $part image $B names"; }
done
as_it_was "$B rehearsed"
sql "INSERT INTO onprem_check_rows VALUES (0)" > /dev/null
backed_up; backups_before=$(repository)
! twes rehearse "$B" > "$WORK/rehearse.log" 2>&1 || { cat "$WORK/rehearse.log" >&2; fail "$B rehearses green on a row its rule refuses"; }
grep "rows of the shop break a rule" "$WORK/rehearse.log" | grep -qF -e onprem_check_positive || { cat "$WORK/rehearse.log" >&2; fail "the rehearsal does not name the rule the shop's row breaks"; }
[[ ! -e "$proof" ]] || fail "the proof of an earlier rehearsal still stands once $B went red"
as_it_was "$B refused by its rehearsal"
step "$B rehearsed beside the shop: green, then red on a row its rule refuses, nothing of the shop moved"

out=$(twes update 2>&1) && fail "an unhealthy $B was kept: $out"
[[ "$out" == *"$B is unhealthy"*"starting $A again"* ]] || fail "twes update did not start $A again: $out"
[[ "$(tail -n 1 "$WORK/shop/etc/releases/history")" == *" started $snapshot again" ]] \
  || fail "the history does not end on $A started again: $(tail -n 3 "$WORK/shop/etc/releases/history")"
[[ "$(cat "$state/failed-releases")" == "$B" ]] || fail "$B is not written down as failed here"
code=$(deep); [[ "$code" == 200 ]] || fail "$A started again answers its deep health $code"
[[ "$(sql "SELECT to_regclass('onprem_check_b') IS NOT NULL")" == t ]] || fail "$B's migration did not run: the rollback was not tried on a newer schema"
signs_in "rolled back"
[[ "$(sql "SELECT count(*) FROM inbox_item WHERE type = 'installation.rolled_back'")" == 1 ]] || fail "the operator was not told of the rollback in the application"
label=$(awk '{ print $3 }' "$state/last-update")
dc exec -T backup twes-secrets gosu postgres pgbackrest --stanza=twes info | grep -F -- "$label" >/dev/null || fail "the backup made before $B, $label, is not in the repository"
step "$B unhealthy: $A again on $B's schema, told, nothing lost"

twes restore-commands > "$WORK/restore.txt" || fail "twes restore-commands printed nothing to run"
grep -q -- "--set=$label " "$WORK/restore.txt" || fail "the restore commands do not name the backup made before $B: $(cat "$WORK/restore.txt")"
# Read by the shell as a block pasted into a terminal is, from its input: a command reading that input would take the
# lines after it, and the line put after the block would never be said.
{ sed -n 's/^  //p' "$WORK/restore.txt"; echo '[[ $? == 0 ]] && echo "the block ran whole"'; } > "$WORK/restore.sh"
# The hold, the stop, the checkout, the two restores, the release gone back from written down, the hold ended, the start.
[[ "$(wc -l < "$WORK/restore.sh")" == 9 ]] || { cat "$WORK/restore.txt" >&2; fail "twes restore-commands does not print its 8 commands"; }
(cd "$shop" && bash -s < "$WORK/restore.sh") > "$WORK/restore.log" 2>&1 || true
grep -qx "the block ran whole" "$WORK/restore.log" || { cat "$WORK/restore.txt" "$WORK/restore.log" >&2; fail "the restore commands, pasted as one block, did not all run"; }
gone=$(sql "SELECT to_regclass('onprem_check_b') IS NULL" 2>&1) || true
if [[ "$gone" != t ]]; then
  cat "$WORK/restore.log" >&2
  dc logs --no-color postgres 2>&1 | grep -iE 'recovery|restor|promot|redo|consistent|timeline|archive' | tail -n 40 >&2 || true
  fail "the database was not taken back to before $B (asked whether B's table is gone, it answered: $gone)"
fi
code=$(deep); [[ "$code" == 200 ]] || fail "$A after the restore answers its deep health $code"
signs_in "restored"
step "the restore commands took it back to before $B"

# C: a newer tag nobody signed, as one pushed by someone who is not the developer would be.
before=$(tail -n 1 "$WORK/shop/etc/releases/history")
git -C "$WORK/publish" tag -a "$C" -m "$C" --no-sign
git -C "$WORK/publish" push -q origin "$C"
out=$(twes update 2>&1) && fail "an unsigned $C was applied: $out"
[[ "$out" == *"refused: $C is not signed by the release key pinned here"* ]] || fail "twes update did not refuse $C for its signature: $out"
[[ "$(tail -n 1 "$WORK/shop/etc/releases/history")" == "$before" ]] || fail "refusing $C moved the release: $(tail -n 2 "$WORK/shop/etc/releases/history")"
grep -qxF -e "$C" "$state/refused-releases" || fail "$C is not written down as refused here"
code=$(deep); [[ "$code" == 200 ]] || fail "$A after refusing $C answers its deep health $code"
[[ "$(sql "SELECT count(*) FROM inbox_item WHERE type = 'installation.update_refused'")" == 1 ]] || fail "the operator was not told of the refused $C in the application"
step "$C unsigned: refused before anything moved, told"

# A suspected breach: the two blocks of docs/RUNBOOK.md, read from it and run as a person pastes them, its values' folder
# being this shop's here.
documented() { # the block's name in the page
  local block
  block=$(awk -v mark="<!-- check: $1 -->" '$0 == mark { on = 1; next } on && /^```/ { if (inside) exit; inside = 1; next } on && inside' "$root/docs/RUNBOOK.md")
  [[ -n "$block" ]] || fail "docs/RUNBOOK.md has no block « $1 »"
  block=${block//"~/.twes-in"/"$(dirname "$values")"}
  printf '%s\n' "${block//'$HOME/.twes-in'/"$(dirname "$values")"}"
}
documented breach-sessions > "$WORK/breach-sessions.sh" && documented breach-values > "$WORK/breach-values.sh"
signs_in "before the breach"
(cd "$shop" && bash -s < "$WORK/breach-sessions.sh") > "$WORK/breach.log" 2>&1 || { cat "$WORK/breach.log" >&2; fail "the runbook's block ending every session did not run"; }
code=$(ask -b "$WORK/jar" -o /dev/null -w '%{http_code}' -H 'Origin: https://localhost' https://localhost/api/auth/me)
[[ "$code" == 401 ]] || fail "a session opened before the breach still reads /api/auth/me: $code"
renewed=(APP_SECRET REALTIME_TOKEN_KEY REALTIME_API_KEY POSTGRES_APP_PASSWORD)
declare -A before_renewal
for name in "${renewed[@]}"; do before_renewal[$name]=$(value "$name"); done
(cd "$shop" && bash -s < "$WORK/breach-values.sh") > "$WORK/breach.log" 2>&1 || { cat "$WORK/breach.log" >&2; fail "the runbook's block renewing the values did not run"; }
for name in "${renewed[@]}"; do [[ -n "$(value "$name")" && "$(value "$name")" != "${before_renewal[$name]}" ]] || fail "$name was not renewed"; done
app_opens() { dc exec -T -e PGPASSWORD="$1" backup psql -h postgres -U twes_app -d twes -tAc 'SELECT 1' < /dev/null 2>/dev/null || true; }
[[ "$(app_opens "${before_renewal[POSTGRES_APP_PASSWORD]}")" != 1 ]] || fail "the database still takes the application's old password"
[[ "$(app_opens "$(value POSTGRES_APP_PASSWORD)")" == 1 ]] || fail "the database refuses the application's new password"
[[ "$(dc exec -T api cat /run/secrets/app_secret < /dev/null)" == "$(value APP_SECRET)" ]] || fail "the api still holds the old APP_SECRET"
# The api came back at another address, which the web tier asks for every five seconds (infra/web/nginx.conf): a shop is
# not left on a 502 beyond that.
back=$SECONDS; code=$(deep)
while [[ "$code" != 200 ]] && ((SECONDS - back < 15)); do sleep 1; code=$(deep); done
[[ "$code" == 200 ]] || fail "$A after its values were renewed still answers its deep health $code, $((SECONDS - back)) s after its start"
signs_in "after the breach"
step "a suspected breach: the runbook's blocks ended every session and renewed four values"

# The computer lost: its backups' folder is all that is left of it, and the keys sealed on a stick. A change made after the
# last backup, archived, comes back too.
passphrase='a passphrase for the check'
mkdir "$WORK/stick" "$WORK/drive" "$WORK/away"
printf '%s\n%s\n' "$passphrase" "$passphrase" | twes escrow "$WORK/stick" > "$WORK/escrow.log" 2>&1 || { cat "$WORK/escrow.log" >&2; fail "twes escrow did not seal the keys"; }
sealed=$(compgen -G "$WORK/stick/twes-escrow-*.gpg") || fail "twes escrow left no file on the stick"
dc exec -T api sh -c 'echo kept > /app/var/files/onprem-check-kept' < /dev/null || fail "a file could not be written beside the shop's own"
dc exec -T backup twes-backup before-update < /dev/null > "$WORK/last-backup.log" 2>&1 || { cat "$WORK/last-backup.log" >&2; fail "the last backup before the loss was not made"; }
sql "CREATE TABLE onprem_check_after AS SELECT 1 AS id" > /dev/null
written=$(sql "SELECT pg_walfile_name(pg_switch_wal())")
for _ in $(seq 1 60); do
  archived=$(sql "SELECT coalesce(last_archived_wal, '') >= '$written' FROM pg_stat_archiver")
  [[ "$archived" != t ]] || break
  sleep 1
done
[[ "$archived" == t ]] || fail "the last change before the loss was never archived ($written)"
dc stop < /dev/null > /dev/null 2>&1 || fail "the shop could not be stopped"
# `cp -a` gives the folder the volume's owner too; a folder on a second disk stays the account's own, which recover asks.
docker run --rm --network none -v "${PROJECT}_backup-local:/backup:ro" -v "$WORK/drive:/drive" --entrypoint sh "$REGISTRY_IMAGE" \
  -c 'cp -a /backup/. /drive/ && chown "$0" /drive && chmod 755 /drive' "$(id -u):$(id -g)" \
  || fail "the backups' folder could not be copied to the drive that survives"
files_volume_gone "$PROJECT"
docker compose -p "$PROJECT" down --volumes --remove-orphans > /dev/null 2>&1
docker volume ls -q --filter "label=com.docker.compose.project=$PROJECT" | xargs -r docker volume rm -f > /dev/null
files_volume "$PROJECT" "$REGISTRY_IMAGE" || fail "the new computer's files' volume could not be made"
git -C "$WORK/publish" push -q origin ":refs/tags/$B"

# Another computer: systemd is not this machine's to change, so the units are written aside and what is asked of it kept.
shop=$WORK/new/twes-in values=$WORK/new/etc/install.env state=$WORK/new/etc/state
export TWES_VALUES=$values
git clone -q "$WORK/origin.git" "$shop"
mkdir -p "$WORK/new/etc" "$WORK/units"
# An install begun here pinned the check's key, the checkout naming the developer's.
bash "$shop/scripts/deploy/new-instance.sh" --onprem "$values" > /dev/null
twes pin-key "$WORK/release-key.asc" > /dev/null 2>&1 || fail "the new computer could not pin the release key"
printf '#!/usr/bin/env bash\necho "$*" >> %q\n' "$WORK/systemctl.calls" > "$WORK/away/systemctl"
printf '#!/usr/bin/env bash\nexec "$@"\n' > "$WORK/away/sudo"
chmod +x "$WORK/away/systemctl" "$WORK/away/sudo"
printf '%s\n%s\n' "$passphrase" "$WORK/drive" \
  | PATH="$WORK/away:$PATH" TWES_SYSTEMD_DIR=$WORK/units TWES_BIN_DIR=$WORK/shortcut twes recover "$sealed" > "$WORK/recover.log" 2>&1 \
  || { cat "$WORK/recover.log" >&2; fail "twes recover did not bring the shop back"; }
grep -q "brought back: $A, healthy, the chains verified and the data checked" "$WORK/recover.log" || { cat "$WORK/recover.log" >&2; fail "twes recover did not end on $A healthy"; }
grep -q "$C is not signed by the release key pinned here: passed over" "$WORK/recover.log" || { cat "$WORK/recover.log" >&2; fail "twes recover did not pass over $C"; }
[[ "$(sql "SELECT count(*) FROM onprem_check_after")" == 1 ]] || fail "the change made after the last backup did not come back"
[[ "$(dc exec -T api cat /app/var/files/onprem-check-kept < /dev/null)" == kept ]] || fail "the shop's files did not come back beside its database"
curl -fsS --max-time 10 -o "$WORK/root.crt" http://localhost/root.crt || fail "the new computer's plain HTTP did not serve its root certificate"
code=$(deep); [[ "$code" == 200 ]] || fail "$A on the new computer answers its deep health $code"
signs_in "recovered"
dc exec -T backup twes-backup before-update < /dev/null > "$WORK/next-backup.log" 2>&1 || { cat "$WORK/next-backup.log" >&2; fail "the recovered shop's backups do not go on in the folder that survived"; }
step "the computer lost: the shop back on another from its sealed keys and its backups' drive"

# The proof tag-release.sh asks for, keyed on the tree checked: the same tree committed and signed later keeps it.
mkdir -p "$root/var/claude/gates/proofs"
printf 'onprem-check OK %s snapshot %s\n' "$(date -Iseconds)" "$snapshot" > "$root/var/claude/gates/proofs/onprem-$tree.ok"
printf 'onprem-check: OK — installed, rolled back, restored, an unsigned release refused and a lost shop recovered in %ss in all\n' "$(($(date +%s) - started))"
echo "onprem-check: proof written for tree ${tree:0:12}: var/claude/gates/proofs/onprem-$tree.ok"
