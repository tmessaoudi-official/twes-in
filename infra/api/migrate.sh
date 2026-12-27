#!/bin/sh
# SPDX-License-Identifier: AGPL-3.0-or-later
# The migrate service (compose.yaml): the one container that holds the schema owner's address. It waits for the
# database, applies pending migrations all or nothing, then gives the application's role its password and its grants
# (app:database:app-role), and exits. The api and the worker start only once it has succeeded, and connect as that role:
# a statement they are tricked into running can read and write rows, never rewrite the journal or reach the server.
set -e

# How far a server replaying its WAL has got; nothing from one that replays none, or does not answer.
replayed() {
	php bin/console dbal:run-sql --connection=owner "SELECT 'replayed to ' || pg_last_wal_replay_lsn() AS position WHERE pg_is_in_recovery()" 2>/dev/null \
		| sed -n 's/.*replayed to \([0-9A-F]*\/[0-9A-F]*\).*/\1/p'
}

# Until it takes writes, not only reads: a server restored from a backup answers reads while it replays its WAL, and
# refuses to assign a transaction id until it is promoted, which the migrations and the grants below both need. A day's
# WAL fetched from a bucket takes longer than any fixed wait, and nothing runs this service again: a replay is waited for
# as long as it moves, and given up only once it stands still, as one paused short of its target would.
echo 'Waiting for the database...'
attempts=60
position=''
until [ "$attempts" -eq 0 ] || error="$(php bin/console dbal:run-sql --connection=owner -q 'SELECT pg_current_xact_id()' 2>&1)"; do
	# A password refused is refused on every try: the volume keeps the one it was made with, whatever the values say since.
	case "$error" in
	*'password authentication failed'*)
		echo "The database answers and refuses the owner's password: POSTGRES_PASSWORD in the values is not the one it was made or restored with. Put that one back, or give it this one, as docs/RUNBOOK.md « Rotate a secret » does."
		echo "$error"
		exit 1
		;;
	esac
	sleep 1
	reached="$(replayed)"
	if [ -n "$reached" ] && [ "$reached" != "$position" ]; then
		position=$reached
		attempts=300
		echo "The database is replaying the changes written after its backup, at $position: waiting until it takes writes."
		continue
	fi
	attempts=$((attempts - 1))
	echo "Still waiting for the database... $attempts attempts left."
done
if [ "$attempts" -eq 0 ]; then
	if [ -n "$position" ]; then
		echo "The database is up but takes no writes: its replay has not moved from $position in 300 tries. Its own log says what it waits for; run the start again once it has ended."
	else
		echo 'The database is not up or not reachable:'
	fi
	echo "$error"
	exit 1
fi

if [ "$(find ./migrations -iname '*.php' -print -quit)" ]; then
	php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
fi
php bin/console app:database:app-role --no-interaction
