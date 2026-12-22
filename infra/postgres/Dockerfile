# SPDX-License-Identifier: AGPL-3.0-or-later
# The database of the backup overlay (compose.backup.yaml, docs/START.md § 13): the very server compose.yaml runs, plus
# what archives it off-site, the schedule that copies it and what tells the monitor each step went through. pgBackRest
# (MIT), restic (BSD-2-Clause) and curl (curl, MIT-style) come signed from the apt sources the base image already trusts;
# supercronic (MIT) is checked against the sha256 of its release asset, whose sha1 its release notes publish. Each pin
# and its copies: docs/UPDATE.md.

# One asset per architecture, each against its own checksum, and only the one this image runs on is fetched: the stage
# the final one copies from is named after the target, so the other is never built.
ARG TARGETARCH
FROM scratch AS supercronic-amd64
ADD --checksum=sha256:e618162b8c48b42027460defcfebf68349011c99c65e263a9965623a035be48f \
    https://github.com/aptible/supercronic/releases/download/v0.2.52/supercronic-linux-amd64 /supercronic
FROM scratch AS supercronic-arm64
ADD --checksum=sha256:24b5a952bd025cb4d49f900b9c68e3d7c525e155296b08457cb9bc6514be2a1d \
    https://github.com/aptible/supercronic/releases/download/v0.2.52/supercronic-linux-arm64 /supercronic
FROM supercronic-${TARGETARCH} AS supercronic

FROM postgres:18.7-trixie

ARG PGBACKREST_VERSION=2.60.1-1.pgdg13+1
ARG RESTIC_VERSION=0.18.0-1+b4
ARG CURL_VERSION=8.14.1-2+deb13u7

RUN apt-get update \
 && apt-get install -y --no-install-recommends "pgbackrest=${PGBACKREST_VERSION}" "restic=${RESTIC_VERSION}" "curl=${CURL_VERSION}" ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && install -d -o postgres -g postgres -m 0750 /var/spool/pgbackrest /var/lib/twes-backup /var/lib/twes-backup/dump

COPY --from=supercronic --chmod=0755 /supercronic /usr/local/bin/supercronic

COPY pgbackrest.conf /etc/pgbackrest/pgbackrest.conf
# Reads the compose secrets into the environment of what it runs (the server, the backup service): pgBackRest takes its
# passphrase and its bucket key from the environment only.
COPY --chmod=0755 twes-secrets /usr/local/bin/twes-secrets
COPY backup/twes-backup /usr/local/bin/twes-backup
COPY backup/crontab /etc/twes-backup/crontab
COPY backup/crontab.due /etc/twes-backup/crontab.due
