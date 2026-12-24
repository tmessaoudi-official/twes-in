// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { Feedback } from '../../shared/feedback/feedback';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { TextsParts } from '../../shared/i18n/texts-part';
import type { SessionEnd } from '../../shared/session/session-end';

/**
 * Says on the sign-in page what ended the session, in the words the act itself is said in: a new password and the
 * account's deletion whose answer was lost, or made on another device, would otherwise read as a session that ended.
 */
@Injectable({ providedIn: 'root' })
export class SessionEndSaid {
  private readonly texts = inject(TextsParts);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);

  async say(end: SessionEnd): Promise<void> {
    await this.texts.open('account');
    if (end.done === 'account_deletion' && end.finalAt !== null) {
      this.feedback.effect(
        'account.deletion.done',
        { day: this.format.day(end.finalAt) },
        'definitif_a_terme',
      );
    } else {
      this.feedback.success('account.password.changed');
    }
  }
}
