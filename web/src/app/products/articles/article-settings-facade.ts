// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../../shared/feedback/request-state';
import { OpenSubject } from '../../shared/feedback/open-subject';
import { inject, Injectable } from '@angular/core';
import { SettingsApi, SettingsRefused } from '../../shared/settings/settings-api';
import type {
  ArticleSubject,
  SettingLevel,
  SettingRow,
  SettingsError,
  VersionedSettingChange,
} from '../../shared/settings/settings-types';
import { failureOf } from '../../shared/errors/unknown-refusal-api';
import { sessionSignal } from '../../shared/session/session-data';

/** The level a product's, a product category's, an establishment's or a role's own values are stored at. */
export const articleLevelOf = (subject: ArticleSubject): SettingLevel =>
  'productId' in subject
    ? 'product'
    : 'establishmentId' in subject
      ? 'establishment'
      : 'roleId' in subject
        ? 'role'
        : 'product_category';

/** The articles chain as one product, product category or establishment sees it, read and changed at its own level. */
@Injectable({ providedIn: 'root' })
export class ArticleSettings {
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

  async load(companyId: string, subject: ArticleSubject): Promise<void> {
    await this.state.read(() =>
      this.held.open(
        keyOf(subject),
        () => this.api.chain(companyId, 'articles', subject),
        (rows) => this.rowsSignal.set(rows),
      ),
    );
  }

  /**
   * The rows of `subject` as they are now, held or read: what « Annuler » on a toast stands on once another subject is
   * open. Null when they could not be read, said in `error`.
   */
  async rowsOf(companyId: string, subject: ArticleSubject): Promise<readonly SettingRow[] | null> {
    if (this.held.isOpen(keyOf(subject))) return this.rowsSignal();
    try {
      return await this.api.chain(companyId, 'articles', subject);
    } catch (error) {
      this.state.fail(error);
      return null;
    }
  }

  /** True when the API accepted every change, together; the chain is read again after. */
  async save(
    companyId: string,
    subject: ArticleSubject,
    changes: readonly VersionedSettingChange[],
  ): Promise<boolean> {
    return this.write(companyId, subject, () =>
      this.api.changeAll(companyId, articleLevelOf(subject), changes, subject),
    );
  }

  /** Forgets the subject's own value: the setting falls back to the category's or the company's. */
  async reset(companyId: string, subject: ArticleSubject, key: string): Promise<boolean> {
    return this.write(companyId, subject, () =>
      this.api.reset(companyId, key, articleLevelOf(subject), undefined, subject),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private async write(
    companyId: string,
    subject: ArticleSubject,
    call: () => Promise<unknown>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: () =>
        this.held.again(
          keyOf(subject),
          () => this.api.chain(companyId, 'articles', subject),
          (rows) => this.rowsSignal.set(rows),
        ),
    });
  }
}

/** The subject by its content: a page hands a new object naming the same one. */
function keyOf(subject: ArticleSubject): string {
  return JSON.stringify(subject);
}

function codeOf(error: unknown): SettingsError {
  return error instanceof SettingsRefused ? error.code : failureOf(error);
}
