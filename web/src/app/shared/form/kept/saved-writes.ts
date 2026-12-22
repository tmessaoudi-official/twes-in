// SPDX-License-Identifier: AGPL-3.0-or-later

let writing = 0;

/**
 * Writes saved values into a form: another person's version merged, « Rétablir », their value taken in a conflict. Each
 * field is written on its own, so a rule that fills one field from another must not answer meanwhile (`fromSave`).
 */
export function writeSaved(write: () => void): void {
  writing += 1;
  try {
    write();
  } finally {
    writing -= 1;
  }
}

/** Whether the change a form is telling of is a saved value being written into it, and not a person's own. */
export function fromSave(): boolean {
  return writing > 0;
}
