// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { inject, Injectable, Injector } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { refusedFor } from '../errors/said-already';
import type { UnknownRefusal } from '../errors/unknown-refusal';
import { failureOf, isUnreachable, unknownRefusal } from '../errors/unknown-refusal-api';
import type { FieldRefusal } from '../form/field-refusals';
import { restoreRefusalsIn } from '../files/restore-refusals-api';

/** The records whose files « Récemment supprimés » lists when taken off. */
export type RemovedFileKind =
  | 'expense_attachment'
  | 'quote_attachment'
  | 'stock_loss_attachment'
  | 'product_photo'
  | 'company_logo';

/** A file taken off a record, put back by its record's own restore until `effectiveAt`. */
export interface RemovedFile {
  readonly id: string;
  readonly kind: RemovedFileKind;
  /** The file's name as it was sent. */
  readonly name: string;
  readonly parentId: string;
  /** How the record reads (an expense's reference, a product's name); null when it has none, such as a draft quote. */
  readonly parentLabel: string | null;
  /** ISO moments. */
  readonly removedAt: string;
  readonly effectiveAt: string;
  /** The record's own address putting it back, as the API names it. */
  readonly restorePath: string;
}

/**
 * Why a file could not come back: the record now holds as many files as it may (`files_full`), it is gone or the file
 * no longer waits (`not_found`), or the record refuses the move, said through its reason in `refusals`.
 */
export class FileRestoreRefused extends Error {
  constructor(
    readonly code: 'files_full' | 'not_found' | 'refused' | 'network' | UnknownRefusal,
    readonly refusals: readonly FieldRefusal[] = [],
  ) {
    super(typeof code === 'string' ? code : code.unknown);
  }
}

@Injectable({ providedIn: 'root' })
export class RemovedFilesApi {
  private readonly http = inject(HttpClient);
  private readonly injector = inject(Injector);

  /** The files taken off records within the company's window, of the records the person may write, the newest first. */
  async pending(companyId: string): Promise<RemovedFile[]> {
    return firstValueFrom(
      this.http.get<RemovedFile[]>(`/api/companies/${encodeURIComponent(companyId)}/removed-files`),
    );
  }

  /** Puts a file back on its record, where it was among the others, through the record's own rules. */
  async restore(file: RemovedFile): Promise<void> {
    try {
      await firstValueFrom(this.http.post(file.restorePath, null));
    } catch (error) {
      const [code, refusals] = await this.refusal(error);
      throw refusedFor(error, new FileRestoreRefused(code, refusals));
    }
  }

  private async refusal(
    error: unknown,
  ): Promise<[FileRestoreRefused['code'], readonly FieldRefusal[]]> {
    if (!(error instanceof HttpErrorResponse) || isUnreachable(error))
      return [failureOf(error), []];
    if (error.status === 404) return ['not_found', []];
    if (error.status === 422) return ['files_full', []];
    const refusals = await restoreRefusalsIn(this.injector, error);
    return refusals.length > 0 ? ['refused', refusals] : [unknownRefusal(error), []];
  }
}
