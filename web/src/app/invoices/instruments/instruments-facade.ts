// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable, signal } from '@angular/core';
import { type FormAnswer, requestState } from '../../shared/feedback/request-state';
import type { FieldRefusal } from '../../shared/form/field-refusals';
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

  private readonly itemsSignal = signal<readonly InstrumentRow[]>([]);
  private readonly refusalsSignal = signal<readonly FieldRefusal[]>([]);
  private readonly state = requestState<InvoicesError | UnknownRefusal>((error) =>
    error instanceof InvoicesRefused ? error.code : failureOf(error),
  );

  readonly items = this.itemsSignal.asReadonly();
  /** Why the last step was refused, with the error it came with: a move the instrument's state no longer allows. */
  readonly refusals = this.refusalsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  async load(companyId: string, invoiceId: string): Promise<void> {
    await this.state.read(() => this.reload(companyId, invoiceId));
  }

  /** The cheque or traite received, the list read again; a refusal naming fields is the form's to say under them. */
  async receive(
    companyId: string,
    invoiceId: string,
    input: InstrumentInput,
  ): Promise<FormAnswer<unknown>> {
    // The line under the list says this answer's refusal, never an earlier step's.
    this.refusalsSignal.set([]);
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
    this.refusalsSignal.set([]);
    return this.state.write(() => this.api.advance(companyId, invoiceId, instrumentId, step), {
      reread: () => this.reload(companyId, invoiceId),
      failed: (error) =>
        this.refusalsSignal.set(error instanceof InvoicesRefused ? error.refusals : []),
    });
  }

  clearError(): void {
    this.state.clearError();
  }

  private async reload(companyId: string, invoiceId: string): Promise<void> {
    this.itemsSignal.set(await this.api.list(companyId, invoiceId));
  }
}
