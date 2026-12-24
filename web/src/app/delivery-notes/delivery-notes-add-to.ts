// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import type { PickOption } from '../shared/form/pick-field';
import type { AddToDrafts } from '../shared/documents/add-to-dialog';
import { customerOf, draftSearch, draftsOf } from '../shared/documents/add-to-reading';
import type { AddToReader } from '../shared/documents/add-to-sources';
import { DeliveryNotesApi } from './delivery-notes-api';

/** The open delivery note drafts goods may go on. */
@Injectable({ providedIn: 'root' })
export class DeliveryNotesAddTo implements AddToReader {
  private readonly api = inject(DeliveryNotesApi);

  async drafts(companyId: string, customerId: string | null, page: number): Promise<AddToDrafts> {
    return draftsOf(await this.api.notes(companyId, draftSearch(customerId, page)));
  }

  async customers(companyId: string, words: string): Promise<readonly PickOption[]> {
    return (await this.api.pickCustomers(companyId, { words })).map(customerOf);
  }
}
