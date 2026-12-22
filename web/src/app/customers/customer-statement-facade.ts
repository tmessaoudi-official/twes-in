// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { CustomersApi, CustomersRefused } from './customers-api';
import type { CustomersError, CustomerStatement } from './customers-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The statement of account being read: the customer's account over the period asked for, or why it is not there. */
@Injectable({ providedIn: 'root' })
export class CustomerStatementFacade {
  private readonly api = inject(CustomersApi);
  private readonly statementSignal = sessionSignal<CustomerStatement | null>(null);
  private readonly state = requestState<CustomersError | UnknownRefusal>((error) =>
    error instanceof CustomersRefused ? error.code : failureOf(error),
  );
  /** The customer whose statement is held: a new period keeps it while the next is read, another customer empties it. */
  private readonly customer = new OpenSubject(() => this.statementSignal.set(null));

  readonly statement = this.statementSignal.asReadonly();
  readonly error = this.state.error;
  readonly busy = this.state.busy;

  /**
   * Reads the account. Only the latest question's answer is shown: changing a day sends a request, and an earlier one
   * answering late would put back a period nobody asked for any more.
   */
  async load(
    companyId: string,
    customerId: string,
    period: { from?: string; to?: string },
  ): Promise<void> {
    await this.state.read(
      () =>
        this.customer.open(
          customerId,
          () => this.api.statement(companyId, customerId, period),
          (statement) => this.statementSignal.set(statement),
        ),
      { failed: () => this.statementSignal.set(null) },
    );
  }

  pdfUrl(companyId: string, customerId: string, period: { from?: string; to?: string }): string {
    return this.api.statementPdfUrl(companyId, customerId, period);
  }
}
