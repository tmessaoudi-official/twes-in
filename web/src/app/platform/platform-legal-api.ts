// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  LegalDraftLegalDraftRead,
  LegalTextStatusLegalTextStatusRead,
  SettingChangesSettingChangesWriteRecordReviseValidationSettingChangesWriteRecordRevise as PlatformSettingChangesBody,
  SettingSettingRead,
  PlatformLegalTextPlatformLegalTextRead,
  PlatformLegalTextPlatformLegalTextReadValidationPlatformLegalTextValidate as LegalValidateAnswer,
  PlatformLegalTextPlatformLegalTextValidateValidationPlatformLegalTextValidate as LegalValidateBody,
  PlatformLegalTextPlatformLegalTextWrite,
} from '../api/types.gen';
import type { LegalLanguage } from '../shared/legal/legal-api';
import { isRecordChanged } from '../shared/errors/record-changed';
import { refusedFor } from '../shared/errors/said-already';
import { type FieldRefusal, refusalsIn } from '../shared/form/field-refusals';
import { formRefusalsIn } from '../shared/form/form-refusals-api';
import { TextsParts } from '../shared/i18n/texts-part';
import type { LegalPage } from '../shared/legal/legal-pages';
import type { LegalIdentity, LegalStatusRow, LegalVersionRow } from './platform-legal-types';
import { PLATFORM_COUNTRY } from './platform-types';

/** The identity's fields the API refused, each named by its placeholder, with the reason the screens translate. */
export class LegalIdentityRefused extends Error {
  constructor(readonly refusals: readonly FieldRefusal[]) {
    super('refused');
  }
}

/** A version the API refused, for what it holds: empty, or longer than a legal text may be. */
export class LegalTextRefused extends Error {
  constructor(readonly refusals: readonly FieldRefusal[]) {
    super('refused');
  }
}

/** The HTTP edge of the operator's legal pages (docs/SPEC.md § 8 row 148): the only code here that knows the endpoints. */
@Injectable({ providedIn: 'root' })
export class PlatformLegalApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  async overview(): Promise<LegalStatusRow[]> {
    const rows = await firstValueFrom(
      this.http.get<LegalTextStatusLegalTextStatusRead[]>('/api/platform/legal-texts'),
    );
    return rows.map((row) => ({
      page: row.page as LegalPage,
      language: row.language,
      written: row.written,
      publishedOn: row.publishedOn ?? null,
      validated: row.validated,
      draftChanged: row.draftChanged,
    }));
  }

  /** The draft the platform ships of a page in a language, in Markdown, as the release carries it. */
  async draft(page: LegalPage, language: LegalLanguage): Promise<string> {
    const draft = await firstValueFrom(
      this.http.get<LegalDraftLegalDraftRead>(this.path(page, language, 'draft')),
    );
    return draft.body;
  }

  async versions(page: LegalPage, language: LegalLanguage): Promise<LegalVersionRow[]> {
    const rows = await firstValueFrom(
      this.http.get<PlatformLegalTextPlatformLegalTextRead[]>(
        this.path(page, language, 'versions'),
      ),
    );
    return rows.map(toRow);
  }

  async write(page: LegalPage, language: LegalLanguage, body: string): Promise<LegalVersionRow> {
    const input: PlatformLegalTextPlatformLegalTextWrite = { body };
    try {
      return toRow(
        await firstValueFrom(
          this.http.post<PlatformLegalTextPlatformLegalTextRead>(
            this.path(page, language, 'versions'),
            input,
          ),
        ),
      );
    } catch (error) {
      const refusals = await formRefusalsIn(this.injector, error);
      if (refusals.length === 0) throw error;
      throw refusedFor(error, new LegalTextRefused(refusals));
    }
  }

  /** Validates the version read, by its id. `published_since`: another one was, and nothing was validated. */
  async validate(
    page: LegalPage,
    language: LegalLanguage,
    versionId: string,
  ): Promise<'validated' | 'published_since'> {
    const body: LegalValidateBody = { versionId };
    try {
      await firstValueFrom(
        this.http.post<LegalValidateAnswer>(this.path(page, language, 'validate'), body),
      );
      return 'validated';
    } catch (error) {
      if (
        error instanceof HttpErrorResponse &&
        error.status === 409 &&
        isRecordChanged(error.error)
      ) {
        return 'published_since';
      }
      throw error;
    }
  }

  /** The identity by placeholder, the empty ones included, with each one's row version, 0 where none is stored. */
  async identity(): Promise<LegalIdentity> {
    const rows = await firstValueFrom(
      this.http.get<SettingSettingRead[]>('/api/platform/settings'),
    );
    const values: Record<string, string> = {};
    const versions: Record<string, number> = {};
    let country: string | null = null;
    for (const row of rows) {
      if (row.key === PLATFORM_COUNTRY && typeof row.value === 'string') country = row.value;
      const key = row.key ?? '';
      if (key.startsWith(IDENTITY_PREFIX)) {
        const placeholder = key.slice(IDENTITY_PREFIX.length);
        values[placeholder] = typeof row.value === 'string' ? row.value : '';
        versions[placeholder] = row.versions?.['platform'] ?? 0;
      }
    }
    return { values, versions, country };
  }

  /**
   * Every placeholder the form changed, stored together or not at all, each with the version read. `saved_since`: one
   * was saved since, and nothing was kept.
   */
  async saveIdentity(
    changes: readonly { placeholder: string; value: string; version: number }[],
  ): Promise<'saved' | 'saved_since'> {
    const body: PlatformSettingChangesBody = {
      changes: changes.map(({ placeholder, value, version }) => ({
        key: IDENTITY_PREFIX + placeholder,
        value,
        version,
      })),
    };
    try {
      await firstValueFrom(this.http.put<null>('/api/platform/settings', body));
      return 'saved';
    } catch (error) {
      if (
        error instanceof HttpErrorResponse &&
        error.status === 409 &&
        isRecordChanged(error.error)
      ) {
        return 'saved_since';
      }
      const refusals =
        error instanceof HttpErrorResponse && error.status === 422
          ? refusalsIn(error.error).map((refusal) => ({
              ...refusal,
              field: refusal.field.startsWith(IDENTITY_PREFIX)
                ? refusal.field.slice(IDENTITY_PREFIX.length)
                : refusal.field,
            }))
          : [];
      if (refusals.length === 0) throw error;
      // A setting refused by its shape is said in the settings' refusal texts, which the platform's own do not carry.
      await this.openRefusalTexts();
      throw refusedFor(error, new LegalIdentityRefused(refusals));
    }
  }

  /** Texts that could not be fetched leave the field saying its key, and the next refusal asks again. */
  private async openRefusalTexts(): Promise<void> {
    let words: readonly string[];
    try {
      const [{ SETTING_REFUSAL_TEXTS }, { FORM_REFUSAL_TEXTS }] = await Promise.all([
        import('../shared/settings/setting-refusals'),
        import('../shared/form/form-refusal-texts'),
      ]);
      words = [SETTING_REFUSAL_TEXTS, FORM_REFUSAL_TEXTS];
    } catch {
      // failure-kept: the code holding the words could not be fetched: the refusal is said all the same, a field with no words saying « Valeur refusée. ».
      return;
    }
    // A phone's refusals are the phone field's own, whose words live with the form refusals.
    const parts = this.injector.get(TextsParts);
    await Promise.all(
      words.map((part) =>
        parts.open(part).catch(() => {
          // failure-kept: a read of words: unread, a refusal says « Valeur refusée. », as every form does for one it has no words for.
        }),
      ),
    );
  }

  private path(page: LegalPage, language: LegalLanguage, action: string): string {
    return `/api/platform/legal-texts/${page}/${language}/${action}`;
  }
}

/** The settings the legal texts' placeholders name (`LegalSettings` in the API). */
const IDENTITY_PREFIX = 'legal.';

function toRow(row: PlatformLegalTextPlatformLegalTextRead): LegalVersionRow {
  return {
    id: row.id,
    body: row.body,
    publishedOn: row.publishedOn,
    validated: row.validated,
    validatedAt: row.validatedAt ?? null,
    validatedBy: row.validatedBy ?? null,
    createdAt: row.createdAt,
    createdBy: row.createdBy ?? null,
  };
}
