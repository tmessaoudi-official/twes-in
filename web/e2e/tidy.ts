// SPDX-License-Identifier: AGPL-3.0-or-later

import { test } from '@playwright/test';

/** What undoes something a case did. */
type Undoing = () => Promise<void>;

/**
 * What a case puts back or takes away once it is over, however it ended. Playwright closes the page of a case whose
 * time ran out before that case's `finally` goes on, so a cleanup written there fails and the record stays in the
 * company every scenario shares; an `afterEach` runs first, on a page still open and with a time of its own.
 *
 * Called once at the top of a spec, `const afterCase = tidiedAfterEach();`, then in a case where what it undoes begins:
 * `afterCase(async () => { … });`. The last asked is done first, and one that fails keeps none of the others from its
 * turn. A case that goes on once it is undone calls what it was handed, `const putBack = afterCase(…); await putBack();`,
 * and the end of the case does it only if that did not.
 */
export function tidiedAfterEach(): (undo: Undoing) => Undoing {
  let asked: Undoing[] = [];
  test.afterEach(async () => {
    const waiting = asked.reverse();
    asked = [];
    const failures: unknown[] = [];
    for (const undo of waiting) {
      try {
        await undo();
      } catch (error) {
        failures.push(error);
      }
    }
    if (failures.length === 1) throw failures[0];
    if (failures.length > 1) throw new AggregateError(failures, failures.map(String).join('\n'));
  });
  return (undo) => {
    asked.push(undo);
    return async () => {
      await undo();
      asked = asked.filter((other) => other !== undo);
    };
  };
}
