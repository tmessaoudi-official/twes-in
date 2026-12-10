#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: Takieddine MESSAOUDI
#
# make measure-imports: one PHPUnit process per subject, way of running and size (api/tests/Measure/ImportScaleTest),
# each appending its line to api/var/measure/imports.tsv, so a file that exhausts the process is told as such and the
# next case still runs. Run inside the tools container, from the checkout's root.
#
# Each case starts on the race tests' database made anew (their prepare step), as a shop's first import would: a case
# is rolled back, and once vacuum has counted its rows dead the tables read as holding none over pages that remain, on
# which PostgreSQL plans a product looked up by reference or name as a scan of the company's products. The next case
# then timed a lookup that grows with its own file: 5,000 products took 310 s there and 202 s on a fresh database.
#
#   scripts/measure/import-scale.sh "<rows …>" "<modes …>" "<subjects …>"
set -uo pipefail

rows_list=${1:?rows}
modes=${2:?modes: create preview update rejected undo restore}
subjects=${3:?subjects}
cd api || exit 1
mkdir -p var/measure
log=var/measure/last.log
failed=0
for rows in $rows_list; do
  for mode in $modes; do
    for subject in $subjects; do
      if ! php tests/Concurrency/Support/prepare.php >"$log" 2>&1; then
        echo "measure: the database could not be made anew for $subject $mode $rows:" >&2
        tail -n 5 "$log" >&2
        exit 1
      fi
      MEASURE_SUBJECT=$subject MEASURE_ROWS=$rows MEASURE_MODE=$mode vendor/bin/phpunit -c phpunit.measure.xml >"$log" 2>&1
      status=$?
      if [ "$status" -ne 0 ]; then
        failed=1
        printf '%s\t%s\t%s\tfailed\texit %s\n' "$subject" "$mode" "$rows" "$status" >>var/measure/imports.tsv
        echo "measure: $subject $mode $rows failed (exit $status):" >&2
        grep -m 5 -E 'Failed|Error|Exception|exhausted' "$log" | cut -c1-600 >&2
      fi
    done
  done
done
exit "$failed"
