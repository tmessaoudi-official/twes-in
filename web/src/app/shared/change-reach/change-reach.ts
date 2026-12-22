// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable, signal } from '@angular/core';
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
 * Asks before a change that touches what is still to be issued, on every screen saving one: the reach is read,
 * and when it reaches nothing the save goes on unasked, as undo comes before questions; otherwise the dialog says what
 * follows for each kind and the person decides. A reach that could not be read is said in the dialog, never taken as
 * nothing. An answer for a session that moved, or for a form closed or left meanwhile, asks nothing and saves nothing.
 *
 * One question at a time: a save pressed again while the reach is read is that same save, so it is answered false, and
 * `asking` holds the screens' save meanwhile. A caller reads the version its save sends before it asks: a save made by
 * another person while the question is open is then refused and merged, never written over.
 */
@Injectable({ providedIn: 'root' })
export class ChangeReach {
  private readonly dialog = inject(MatDialog);
  private readonly texts = inject(TextsParts);

  private readonly askingSignal = signal(false);
  /** Whether a change is being asked about, from the press that saves it to the person's answer. */
  readonly asking = this.askingSignal.asReadonly();

  /**
   * Whether to save: true when nothing is reached or the person chose to save, false when they kept the form. `wanted`
   * says whether the form the change was typed in is still open.
   */
  async confirmed(
    change: ReachingChange,
    read: () => Promise<ChangeReachCounts>,
    wanted: () => boolean = () => true,
  ): Promise<boolean> {
    if (this.askingSignal()) return false;
    this.askingSignal.set(true);
    try {
      return await this.asked(change, read, wanted);
    } finally {
      this.askingSignal.set(false);
    }
  }

  private async asked(
    change: ReachingChange,
    read: () => Promise<ChangeReachCounts>,
    wanted: () => boolean,
  ): Promise<boolean> {
    let data: ChangeReachData;
    try {
      const counts = await read();
      if (!wanted()) return false;
      if (counts.uses.length === 0 && counts.lacking.length === 0) return true;
      data = { change, uses: counts.uses, lacking: counts.lacking, unread: false };
    } catch (error) {
      if (sessionLeft(error) || !wanted()) return false;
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
