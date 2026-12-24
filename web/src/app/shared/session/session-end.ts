// SPDX-License-Identifier: AGPL-3.0-or-later

/** What the person did that ended every session of their account, this one too; `finalAt` with a deletion alone. */
export interface SessionEnd {
  readonly done: 'password_changed' | 'account_deletion';
  readonly finalAt: string | null;
}
