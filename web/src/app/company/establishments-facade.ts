// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { CompanyApi, CompanyRefused } from './company-api';
import type {
  CompanyError,
  EstablishmentInput,
  EstablishmentRow,
  NumberingChanges,
  NumberingSeriesRow,
} from './company-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The establishments of the company being worked in, and how each of them numbers its documents. */
@Injectable({ providedIn: 'root' })
export class EstablishmentsFacade {
  private readonly api = inject(CompanyApi);
  private readonly establishmentsSignal = sessionSignal<readonly EstablishmentRow[]>([]);
  private readonly seriesSignal = sessionSignal<readonly NumberingSeriesRow[]>([]);
  private readonly state = requestState(codeOf);
  private readonly establishmentReads = new LatestRequest();
  private readonly seriesReads = new LatestRequest();

  readonly establishments = this.establishmentsSignal.asReadonly();
  readonly series = this.seriesSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, for the form to say under each. */
  readonly refusals = this.state.refusals;

  async loadEstablishments(companyId: string): Promise<void> {
    await this.state.read(() => this.readEstablishments(companyId));
  }

  async loadSeries(companyId: string): Promise<void> {
    await this.state.read(() => this.readSeries(companyId));
  }

  /** True when the API accepted it; the list is read again, since a change of default touches two rows. */
  async createEstablishment(companyId: string, input: EstablishmentInput): Promise<boolean> {
    return this.write(
      () => this.api.createEstablishment(companyId, input),
      () => this.readEstablishments(companyId),
    );
  }

  async reviseEstablishment(
    companyId: string,
    id: string,
    input: EstablishmentInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseEstablishment(companyId, id, input, version),
      () => this.readEstablishments(companyId),
    );
  }

  async reviseSeries(
    companyId: string,
    id: string,
    changes: NumberingChanges,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseNumberingSeries(companyId, id, changes, version),
      () => this.readSeries(companyId),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private readEstablishments(companyId: string): Promise<boolean> {
    return this.establishmentReads.take(
      () => this.api.establishments(companyId),
      (establishments) => this.establishmentsSignal.set(establishments),
    );
  }

  private readSeries(companyId: string): Promise<boolean> {
    return this.seriesReads.take(
      () => this.api.numberingSeries(companyId),
      (series) => this.seriesSignal.set(series),
    );
  }

  private async write(
    call: () => Promise<unknown>,
    reload: () => Promise<unknown>,
  ): Promise<boolean> {
    return this.state.write(call, {
      reread: reload,
    });
  }
}

function codeOf(error: unknown): CompanyError | UnknownRefusal {
  return error instanceof CompanyRefused ? error.code : failureOf(error);
}
