// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { SettingsApi, SettingsRefused } from '../shared/settings/settings-api';
import type {
  SettingLevel,
  SettingRow,
  SettingsError,
  PartySubject,
  VersionedSettingChange,
} from '../shared/settings/settings-types';
import { failureOf } from '../shared/errors/unknown-refusal-api';
import { sessionSignal } from '../shared/session/session-data';

/** The level a customer's or a customer group's own values are stored at. */
export const levelOf = (subject: PartySubject): SettingLevel =>
  'customerId' in subject ? 'customer' : 'customer_group';

/** The parties chain as one customer or one customer group sees it, read and changed at its own level. */
@Injectable({ providedIn: 'root' })
export class PartySettings {
  private readonly api = inject(SettingsApi);
  private readonly rowsSignal = sessionSignal<readonly SettingRow[]>([]);
  private readonly state = requestState(codeOf);
  /** Whose rows are held: they are shown, and what is typed is compared with them, for that subject alone. */
  private readonly held = new OpenSubject(() => this.rowsSignal.set([]));

  readonly rows = this.rowsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** What the last write refused, each on its setting's field, until the next write. */
  readonly refusals = this.state.refusals;

  async load(companyId: string, subject: PartySubject): Promise<void> {
    await this.state.read(() =>
      this.held.open(
        keyOf(subject),
        () => this.api.chain(companyId, 'parties', subject),
        (rows) => this.rowsSignal.set(rows),
      ),
    );
  }

  /**
   * The rows of `subject` as they are now, held or read: what « Annuler » on a toast stands on once another subject is
   * open. Null when they could not be read, said in `error`.
   */
  async rowsOf(companyId: string, subject: PartySubject): Promise<readonly SettingRow[] | null> {
    if (this.held.isOpen(keyOf(subject))) return this.rowsSignal();
    try {
      return await this.api.chain(companyId, 'parties', subject);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /** True when the API accepted every change, together; the chain is read again after. */
  async save(
    companyId: string,
    subject: PartySubject,
    changes: readonly VersionedSettingChange[],
  ): Promise<boolean> {
    return this.write(companyId, subject, () =>
      this.api.changeAll(companyId, levelOf(subject), changes, subject),
    );
  }

  /** Forgets the subject's own value: the setting falls back to the group's or the company's. */
  async reset(companyId: string, subject: PartySubject, key: string): Promise<boolean> {
    return this.write(companyId, subject, () =>
      this.api.reset(companyId, key, levelOf(subject), undefined, subject),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private async write(
    companyId: string,
    subject: PartySubject,
    call: () => Promise<unknown>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: () =>
        this.held.again(
          keyOf(subject),
          () => this.api.chain(companyId, 'parties', subject),
          (rows) => this.rowsSignal.set(rows),
        ),
    });
  }
}

/** The subject by its content: a page hands a new object naming the same one. */
function keyOf(subject: PartySubject): string {
  return JSON.stringify(subject);
}

function codeOf(error: unknown): SettingsError {
  return error instanceof SettingsRefused ? error.code : failureOf(error);
}
