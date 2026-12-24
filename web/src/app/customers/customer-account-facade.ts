// SPDX-License-Identifier: AGPL-3.0-or-later

import { OpenSubject } from '../shared/feedback/open-subject';
import { requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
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
  private readonly state = requestState<CustomersError | UnknownRefusal>((error) =>
    error instanceof CustomersRefused ? error.code : failureOf(error),
  );
  /** The customer whose account is held: another one's balance is never left on screen while it is read. */
  private readonly customer = new OpenSubject(() => this.accountSignal.set(null));

  readonly account = this.accountSignal.asReadonly();
  readonly error = this.state.error;

  /** Reads the account; only the latest customer's answer is kept, an earlier one answering late is dropped. */
  async load(companyId: string, customerId: string): Promise<void> {
    await this.state.read(
      () =>
        this.customer.open(
          customerId,
          () => this.api.account(companyId, customerId),
          (account) => this.accountSignal.set(account),
        ),
      { failed: () => this.accountSignal.set(null) },
    );
  }
}
