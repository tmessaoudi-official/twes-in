// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import type { EffectSayer, SaidEffect } from '../../shared/effects/effects';
import { Feedback } from '../../shared/feedback/feedback';

/** The contacts a restore put back beside a main contact chosen since (`ContactRemovals::MAIN_CONTACT_KEPT`). */
export const MAIN_CONTACT_KEPT = 'customers.main_contact_kept';

/**
 * Says that a contact put back from the bin came back beside the main contact chosen since its delete, rather than as
 * the main one it was, once the restore's own toast has closed (never silent): the person chooses again if they meant it.
 */
@Injectable({ providedIn: 'root' })
export class ContactEffects implements EffectSayer {
  readonly kinds = [MAIN_CONTACT_KEPT] as const;
  private readonly feedback = inject(Feedback);

  async say(effects: readonly SaidEffect[]): Promise<void> {
    const count = effects
      .filter((effect) => effect.kind === MAIN_CONTACT_KEPT)
      .reduce((sum, effect) => sum + countOf(effect), 0);
    if (count === 0) return;
    await this.feedback.idle();
    this.feedback.notice(MAIN_CONTACT_KEPT, { count });
  }
}

/** How many contacts an answer says came back beside another main contact; a folded answer carries its count too. */
function countOf(effect: SaidEffect): number {
  const count = effect.params['count'];
  if (typeof count === 'number' && Number.isInteger(count) && count > 0) return count;
  // An answer past what a header carries folds the kind to how many it said, each at least one contact.
  return effect.count ?? 0;
}
