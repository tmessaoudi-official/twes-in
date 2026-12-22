// SPDX-License-Identifier: AGPL-3.0-or-later

import { OpenSubject } from '../shared/feedback/open-subject';
import { inject, Injectable } from '@angular/core';
import { sessionLeft } from '../shared/errors/said-already';
import { CustomersApi, CustomersRefused } from './customers-api';
import type { CustomerAccount, CustomersError } from './customers-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The customer's running account as it stands today, or why it is not there. */
@Injectable({ providedIn: 'root' })
export class CustomerAccountFacade {
  private readonly api = inject(CustomersApi);
  private readonly accountSignal = sessionSignal<CustomerAccount | null>(null);
  private readonly errorSignal = sessionSignal<CustomersError | UnknownRefusal | null>(null);
  /** The customer whose account is held: another one's balance is never left on screen while it is read. */
  private readonly customer = new OpenSubject(() => this.accountSignal.set(null));

  readonly account = this.accountSignal.asReadonly();
  readonly error = this.errorSignal.asReadonly();

  /** Reads the account; only the latest customer's answer is kept, an earlier one answering late is dropped. */
  async load(companyId: string, customerId: string): Promise<void> {
    this.errorSignal.set(null);
    try {
      await this.customer.open(
        customerId,
        () => this.api.account(companyId, customerId),
        (account) => this.accountSignal.set(account),
      );
    } catch (error) {
      // An answer for a session that moved is not this one's, as an earlier customer's is not.
      if (sessionLeft(error)) return;
      this.accountSignal.set(null);
      // answer-order: `open` lets only the latest question's failure through.
      this.errorSignal.set(error instanceof CustomersRefused ? error.code : failureOf(error));
    }
  }
}
