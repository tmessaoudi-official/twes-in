// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import type {
  ModuleModuleInterestValidationModuleInterest as ModuleModuleInterest,
  ModuleModuleRead,
  ModuleModuleWriteValidationModuleWrite as ModuleModuleWrite,
} from '../api/types.gen';
import type { ModuleRow } from './modules-types';
import { refusedFor } from '../shared/errors/said-already';
import { refusalsIn, WHOLE_REQUEST } from '../shared/form/field-refusals';
import { failureOf, isUnreachable, unnamedRefusal } from '../shared/errors/unknown-refusal-api';
import { codeText, type UnknownRefusal } from '../shared/errors/unknown-refusal';

/**
 * What a 409 may mean, by the reason the API gives: a module switched on before what it needs, or while it is only
 * planned; switched off while an enabled module still needs it; or asked to be told of though it is already here.
 */
const CONFLICTS = ['needs_modules', 'not_available', 'still_needed', 'already_available'] as const;

/** Why the API refused, as the screen translates it. */
export type ModulesError = 'network' | 'not_found' | (typeof CONFLICTS)[number] | 'invalid';

/** Thrown when the API refuses; carries the code the UI translates. */
export class ModulesRefused extends Error {
  constructor(readonly code: ModulesError | UnknownRefusal) {
    super(codeText(code));
  }
}

/** The HTTP edge of the module registry: the only code here that knows its endpoints and generated types. */
@Injectable({ providedIn: 'root' })
export class ModulesApi {
  private readonly http = inject(HttpClient);

  /** Every module the company can have, in key order. */
  async list(companyId: string): Promise<ModuleRow[]> {
    try {
      return (await firstValueFrom(this.http.get<ModuleModuleRead[]>(path(companyId)))).map(toRow);
    } catch (error) {
      throw refusedFor(error, new ModulesRefused(codeOf(error)));
    }
  }

  async switch(companyId: string, key: string, enabled: boolean): Promise<ModuleRow> {
    const body: ModuleModuleWrite = { enabled };
    try {
      return toRow(
        await firstValueFrom(
          this.http.put<ModuleModuleRead>(`${path(companyId)}/${encodeURIComponent(key)}`, body),
        ),
      );
    } catch (error) {
      throw refusedFor(error, new ModulesRefused(codeOf(error)));
    }
  }

  /** « Me prévenir » on a planned module, or its withdrawal; a module that already ships answers 409. */
  async setInterest(companyId: string, key: string, interested: boolean): Promise<ModuleRow> {
    const body: ModuleModuleInterest = { interested };
    try {
      return toRow(
        await firstValueFrom(
          this.http.put<ModuleModuleRead>(
            `${path(companyId)}/${encodeURIComponent(key)}/interest`,
            body,
          ),
        ),
      );
    } catch (error) {
      throw refusedFor(error, new ModulesRefused(codeOf(error)));
    }
  }
}

function codeOf(error: unknown): ModulesError | UnknownRefusal {
  if (!(error instanceof HttpErrorResponse) || isUnreachable(error)) {
    return failureOf(error);
  }
  switch (error.status) {
    case 404:
      return 'not_found';
    case 409: {
      const reason = refusalsIn(error.error).find(
        (refusal) => refusal.field === WHOLE_REQUEST,
      )?.reason;
      return CONFLICTS.find((known) => known === reason) ?? unnamedRefusal(error);
    }
    default:
      return unnamedRefusal(error);
  }
}

const path = (companyId: string): string =>
  `/api/companies/${encodeURIComponent(companyId)}/modules`;

function toRow(raw: ModuleModuleRead): ModuleRow {
  return {
    key: raw.key,
    labelKey: raw.labelKey,
    dependencies: [...raw.dependencies],
    permissions: [...raw.permissions],
    enabled: raw.enabled === true,
    ...(raw.planned ? { planned: raw.planned, interested: raw.interested === true } : {}),
  };
}
