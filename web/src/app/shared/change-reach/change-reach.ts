// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { firstValueFrom } from 'rxjs';
import { sessionLeft } from '../errors/said-already';
import { TextsParts } from '../i18n/texts-part';
import type { ChangeReachCounts } from './change-reach-api';
import {
  ChangeReachDialog,
  type ChangeReachData,
  type ReachingChange,
} from './change-reach-dialog';

/**
 * Asks before a change that touches what is still to be issued (FC#32), on every screen saving one: the reach is read,
 * and when it reaches nothing the save goes on unasked, as undo comes before questions; otherwise the dialog says what
 * follows for each kind and the person decides. A reach that could not be read is said in the dialog, never taken as
 * nothing. An answer for a session that moved asks nothing and saves nothing.
 */
@Injectable({ providedIn: 'root' })
export class ChangeReach {
  private readonly dialog = inject(MatDialog);
  private readonly texts = inject(TextsParts);

  /** Whether to save: true when nothing is reached or the person chose to save, false when they kept the form. */
  async confirmed(
    change: ReachingChange,
    read: () => Promise<ChangeReachCounts>,
  ): Promise<boolean> {
    let data: ChangeReachData;
    try {
      const counts = await read();
      if (counts.uses.length === 0 && counts.lacking.length === 0) return true;
      data = { change, uses: counts.uses, lacking: counts.lacking, unread: false };
    } catch (error) {
      if (sessionLeft(error)) return false;
      data = { change, uses: [], lacking: [], unread: true };
    }
    await this.texts.open('change-reach').catch(() => {
      // failure-kept: a read of words, not a write: the question is asked all the same.
    });
    const answer = await firstValueFrom(
      this.dialog
        .open<ChangeReachDialog, ChangeReachData, boolean>(ChangeReachDialog, {
          data,
          autoFocus: 'dialog',
        })
        .afterClosed(),
    );
    return answer === true;
  }
}
