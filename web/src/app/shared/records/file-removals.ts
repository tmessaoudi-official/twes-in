// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { Feedback } from '../feedback/feedback';
import { DurationWords } from '../i18n/duration-pipe';
import { TextsParts } from '../i18n/texts-part';
import { RECORDS_TEXTS } from './records-texts';

/**
 * A file taken off a record, said the same on every record that keeps files: by its name, as a delete is, with
 * « Annuler », and where it waits meanwhile, « Récemment supprimés », for the company's window. Its words are the
 * records', opened into the root, since the toast outlives a dialog closed under it.
 */
@Injectable({ providedIn: 'root' })
export class FileRemovals {
  private readonly feedback = inject(Feedback);
  private readonly durations = inject(DurationWords);
  private readonly texts = inject(TextsParts);

  async said(name: string, undo: () => void): Promise<void> {
    await this.texts.open(RECORDS_TEXTS).catch(() => {
      // failure-kept: the file is already off and « Annuler » still offered; unread, the toast shows its key rather than nothing.
    });
    this.feedback.effect(
      'records.file_removed',
      { name, duration: this.durations.recordsUndoable() },
      'annulable',
      { key: 'records.undo', run: undo },
    );
  }
}
