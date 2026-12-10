#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: Takieddine MESSAOUDI
#
# make measure-imports: one PHPUnit process per subject, way of running and size (api/tests/Measure/ImportScaleTest),
# each appending its line to api/var/measure/imports.tsv, so a file that exhausts the process is told as such and the
# next case still runs. Run inside the tools container, from the checkout's root, after the race tests' prepare step.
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
