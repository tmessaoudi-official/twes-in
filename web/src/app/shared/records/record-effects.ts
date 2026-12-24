// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable, Injector } from '@angular/core';
import type { EffectSayer, SaidEffect } from '../effects/effects';

/** The links a delete emptied, where the company has its deletes empty those (`RemoveRecords::LINKS_CLEARED`). */
export const LINKS_CLEARED = 'records.links_cleared';
/** The links a restore did not write back, set or gone since (`RestoreRecords::LINKS_NOT_RESTORED`). */
export const LINKS_NOT_RESTORED = 'records.links_not_restored';
/** What was only placed on a record and placed elsewhere since its delete (`RestoreRecords::PLACED_NOT_RESTORED`). */
export const PLACED_NOT_RESTORED = 'records.placed_not_restored';
/** The values changed on the record kept since a merge, which its undo left there (`RestoreRecords::MERGE_VALUES_KEPT`). */
export const MERGE_VALUES_KEPT = 'records.merge_values_kept';
/** What was put back under the record another was merged into since its delete (`FollowMerges::FOLLOWED`). */
export const FOLLOWED_MERGE = 'records.followed_merge';

/** An import's changes the bin's restore left, changed again since its undo (`RestoreUndoneImport::CHANGES_KEPT`). */
export const IMPORT_CHANGES_KEPT = 'records.import_changes_kept';
/** The records an import's restore leaves to look at, its values written again (`RestoreUndoneImport::CHANGES_NOTED`). */
export const IMPORT_CHANGES_NOTED = 'records.import_changes_noted';

/**
 * Says what a delete or a restore did to the records naming it, whichever screen sent it. Provided with the first page,
 * so it loads its words only when an answer first says one.
 */
@Injectable({ providedIn: 'root' })
export class RecordEffects implements EffectSayer {
  readonly kinds = [
    LINKS_CLEARED,
    LINKS_NOT_RESTORED,
    PLACED_NOT_RESTORED,
    MERGE_VALUES_KEPT,
    FOLLOWED_MERGE,
    IMPORT_CHANGES_KEPT,
    IMPORT_CHANGES_NOTED,
  ] as const;
  private readonly injector = inject(Injector);

  async say(effects: readonly SaidEffect[]): Promise<void> {
    const { RecordEffectsSaid } = await import('./record-effects-said');
    await this.injector.get(RecordEffectsSaid).said(effects);
  }
}
