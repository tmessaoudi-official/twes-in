// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable, signal } from '@angular/core';
import { type FormAnswer, requestState } from '../../shared/feedback/request-state';
import { movedOnRefusal } from '../../shared/documents/refusal-line';
import { OpenSubject } from '../../shared/feedback/open-subject';
import { InstrumentsApi } from './instruments-api';
import type { InstrumentInput, InstrumentRow, InstrumentStep } from './instruments-types';
import { InvoicesRefused } from '../invoices-api';
import type { InvoicesError } from '../invoices-types';
import type { UnknownRefusal } from '../../shared/errors/unknown-refusal';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/**
 * The cheques and traites of the one invoice a panel shows, so each panel has its own (provided by the component, not
 * the root). A step that works re-reads the list: the API is what says a cheque is cashed.
 */
@Injectable()
export class InstrumentsFacade {
  private readonly api = inject(InstrumentsApi);

  private readonly itemsSignal = signal<readonly InstrumentRow[] | null>(null);
  private readonly state = requestState<InvoicesError | UnknownRefusal>((error) =>
    error instanceof InvoicesRefused ? error.code : failureOf(error),
  );
  /** The invoice whose instruments are held. */
  private readonly invoice = new OpenSubject(() => this.itemsSignal.set(null));

  /** Null until the open invoice's were read: that it has none is not known before. */
  readonly items = this.itemsSignal.asReadonly();
  /** Why the last step was refused, with the error it came with: a move the instrument's state no longer allows. */
  readonly refusals = this.state.refusals;
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  async load(companyId: string, invoiceId: string): Promise<void> {
    await this.state.read(() =>
      this.invoice.open(
        invoiceId,
        () => this.api.list(companyId, invoiceId),
        (items) => this.itemsSignal.set(items),
      ),
    );
  }

  /** The cheque or traite received, the list read again; a refusal naming fields is the form's to say under them. */
  async receive(
    companyId: string,
    invoiceId: string,
    input: InstrumentInput,
  ): Promise<FormAnswer<unknown>> {
    return this.state.writeOrRefuse(
      () => this.api.receive(companyId, invoiceId, input),
      (error) => (error instanceof InvoicesRefused ? error.refusals : []),
      { reread: () => this.reload(companyId, invoiceId) },
    );
  }

  async advance(
    companyId: string,
    invoiceId: string,
    instrumentId: string,
    step: InstrumentStep,
  ): Promise<boolean> {
    const kept = await this.state.write(
      () => this.api.advance(companyId, invoiceId, instrumentId, step),
      { reread: () => this.reload(companyId, invoiceId) },
    );
    // Refused for the state it has moved to: shown as it is, beside the refusal that says so.
    if (!kept && movedOnRefusal(this.error(), this.refusals()) !== null) {
      await this.state.readAfter(() => this.reload(companyId, invoiceId));
    }
    return kept;
  }

  clearError(): void {
    this.state.clearError();
  }

  private reload(companyId: string, invoiceId: string): Promise<boolean> {
    return this.invoice.again(
      invoiceId,
      () => this.api.list(companyId, invoiceId),
      (items) => this.itemsSignal.set(items),
    );
  }
}
