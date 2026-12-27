#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# gatus-config.sh <gatus.yaml> <written file>: Gatus's configuration with the monitor's secrets written in, read from the
# compose secrets under /run/secrets. Gatus reads a secret from nothing but its environment, where `docker inspect` and
# `docker compose config` show it, and its image holds no shell to read a file with, so the service gatus-config
# (infra/monitor/compose.yaml) writes this file into a volume only Gatus mounts, before Gatus starts. Every other ${…}
# is left for Gatus, which fills it in from its environment.
# A value is written as Gatus and YAML read it back: `$` doubled, `\` and `"` escaped, each sitting in double quotes.
# An empty secret, a ${…} neither a secret nor a variable of GATUS_FILLS, and a secret gatus.yaml never names are refused,
# by name, never by value. POSIX sh and awk: the image is Caddy's, with busybox only.
set -eu
[ $# -eq 2 ] || { echo "Usage: gatus-config.sh <gatus.yaml> <written file>" >&2; exit 2; }
directory=${TWES_SECRETS_DIRECTORY:-/run/secrets}
umask 077
trap 'rm -f "$2.new"' EXIT
# Written beside it, then moved there whole: Gatus reads its file again whenever it changes.
awk -v directory="$directory" -v fills=" ${GATUS_FILLS:-} " '
  function stop(why) { print "gatus-config: " why > "/dev/stderr"; exit 1 }
  function secret(name,   path, line, value, more, got, i, c, out) {
    path = directory "/" tolower(name)
    value = ""; more = 0
    while ((got = (getline line < path)) > 0) { value = value (more++ ? "\n" : "") line }
    close(path)
    if (got < 0) return 0
    if (value == "") stop("the secret " tolower(name) " is empty: set " name " in the values file")
    if (more > 1) stop("the secret " tolower(name) " holds more than one line")
    out = ""
    for (i = 1; i <= length(value); i++) {
      c = substr(value, i, 1)
      if (c == "$") c = "$$"; else if (c == "\\" || c == "\"") c = "\\" c
      out = out c
    }
    written[name] = out
    return 1
  }
  /^[[:space:]]*#/ { print; next }
  {
    rest = $0; line = ""
    while (match(rest, /\$\{[A-Z_][A-Z0-9_]*\}/)) {
      name = substr(rest, RSTART + 2, RLENGTH - 3)
      line = line substr(rest, 1, RSTART - 1)
      if (index(fills, " " name " ")) line = line substr(rest, RSTART, RLENGTH)
      else if ((name in written) || secret(name)) line = line written[name]
      else stop("nothing gives ${" name "} a value: mount it as a secret, or name it in GATUS_FILLS")
      rest = substr(rest, RSTART + RLENGTH)
    }
    print line rest
  }
' "$1" > "$2.new"
for path in "$directory"/*; do
  [ -f "$path" ] || continue
  name=$(printf '%s' "${path##*/}" | tr 'a-z' 'A-Z')
  grep -v '^[[:space:]]*#' "$1" | grep -qF -e "\${$name}" \
    || { echo "gatus-config: the secret ${path##*/} is mounted and gatus.yaml never names \${$name}" >&2; exit 1; }
done
mv "$2.new" "$2"
