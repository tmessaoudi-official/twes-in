// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import type { PickOption } from '../shared/form/pick-field';
import type { AddToDrafts } from '../shared/documents/add-to-dialog';
import { customerOf, draftSearch, draftsOf } from '../shared/documents/add-to-reading';
import type { AddToReader } from '../shared/documents/add-to-sources';
import { InvoicesApi } from './invoices-api';

/** The open invoice drafts goods may go on; a credit note is corrected, never added to. */
@Injectable({ providedIn: 'root' })
export class InvoicesAddTo implements AddToReader {
  private readonly api = inject(InvoicesApi);

  async drafts(companyId: string, customerId: string | null, page: number): Promise<AddToDrafts> {
    const search = { ...draftSearch(customerId, page), documentType: ['invoice' as const] };
    return draftsOf(await this.api.invoices(companyId, search));
  }

  async customers(companyId: string, words: string): Promise<readonly PickOption[]> {
    return (await this.api.pickCustomers(companyId, { words })).map(customerOf);
  }
}
