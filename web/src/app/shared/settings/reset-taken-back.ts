// SPDX-License-Identifier: AGPL-3.0-or-later

import type { TranslateService } from '@ngx-translate/core';
import type { Feedback } from '../feedback/feedback';
import { heldAt, versioned, versionsAt } from './setting-forms';
import type { SettingLevel, SettingRow, VersionedSettingChange } from './settings-types';

/** What a screen hands over to reset one key of its level and offer the value back. */
export interface ResetAtLevel {
  readonly key: string;
  readonly level: SettingLevel;
  /** The rows as the screen holds them now: read before the reset for the value, after it for the version. */
  readonly rows: () => readonly SettingRow[];
  /**
   * The rows « Annuler » stands on, null when they could not be read; `rows` when left out. Its toast outlives the
   * screen, so one that shows one subject after another answers those of the subject reset, never the one open by then.
   */
  readonly rowsToUndo?: () => Promise<readonly SettingRow[] | null>;
  readonly reset: () => Promise<boolean>;
  readonly save: (changes: readonly VersionedSettingChange[]) => Promise<boolean>;
  /** What the screen does after either write, such as showing the chain as the API now holds it. */
  readonly written: () => void;
  /** What says a refused « Annuler » where the screen no longer shows what was reset. */
  readonly undoRefused?: () => void;
}

/**
 * A reset gives up the level's own value, so it is never said as « enregistré »: the toast names the setting and offers
 * the value back, saved again on the version the reset left, and nothing asks first (undo first). A level holding no
 * value of its own has nothing to give back, so no « Annuler » is offered.
 */
export async function resetTakenBack(
  feedback: Feedback,
  translate: TranslateService,
  at: ResetAtLevel,
): Promise<void> {
  const rows = at.rows();
  const held = heldAt(rows, at.key, at.level);
  const labelKey = rows.find((row) => row.key === at.key)?.labelKey;
  const label: string = labelKey === undefined ? at.key : translate.instant(labelKey);
  if (!(await at.reset())) return;
  at.written();

  const putBack = async (value: VersionedSettingChange['value']): Promise<void> => {
    const now = at.rowsToUndo === undefined ? at.rows() : await at.rowsToUndo();
    if (
      now !== null &&
      (await at.save(versioned([{ key: at.key, value }], versionsAt(now, at.level))))
    ) {
      at.written();
      feedback.success('settings.overrides.put_back', { label });
    } else {
      at.undoRefused?.();
    }
  };
  feedback.success(
    'settings.overrides.reset_done',
    { label },
    held === null
      ? undefined
      : { key: 'settings.overrides.undo', run: () => void putBack(held.value) },
  );
}
