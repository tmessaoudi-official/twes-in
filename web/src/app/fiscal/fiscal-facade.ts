// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { inject, Injectable } from '@angular/core';
import { FiscalApi, FiscalRefused } from './fiscal-api';
import type {
  CustomerTaxRegimeRow,
  FiscalError,
  TaxComponentInput,
  TaxComponentRow,
  UnitInput,
  UnitRow,
} from './fiscal-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The fiscal setup of one company: its taxes, its units and the regimes its customers may be under. */
@Injectable({ providedIn: 'root' })
export class FiscalFacade {
  private readonly api = inject(FiscalApi);
  private readonly taxesSignal = sessionSignal<readonly TaxComponentRow[]>([]);
  private readonly unitsSignal = sessionSignal<readonly UnitRow[]>([]);
  private readonly regimesSignal = sessionSignal<readonly CustomerTaxRegimeRow[]>([]);
  private readonly state = requestState(codeOf);
  private readonly taxReads = new LatestRequest();
  private readonly unitReads = new LatestRequest();
  private readonly regimeReads = new LatestRequest();

  readonly taxes = this.taxesSignal.asReadonly();
  readonly units = this.unitsSignal.asReadonly();
  readonly regimes = this.regimesSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, each with the reason the screens translate. */
  readonly refusals = this.state.refusals;

  async loadTaxes(companyId: string): Promise<void> {
    await this.read(() => {
      const latest = this.taxReads.next();
      return this.regimeReads.take(
        () =>
          Promise.all([this.api.taxComponents(companyId), this.api.customerTaxRegimes(companyId)]),
        ([taxes, regimes]) => {
          if (latest()) this.taxesSignal.set(taxes);
          this.regimesSignal.set(regimes);
        },
      );
    });
  }

  async loadUnits(companyId: string): Promise<void> {
    await this.read(() => this.readUnits(companyId));
  }

  /** True when the API accepted it; the list is read again either way it succeeds. */
  async createTax(companyId: string, input: TaxComponentInput): Promise<boolean> {
    return this.write(
      () => this.api.createTaxComponent(companyId, input),
      () => this.readTaxes(companyId),
    );
  }

  async reviseTax(
    companyId: string,
    id: string,
    input: TaxComponentInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseTaxComponent(companyId, id, input, version),
      () => this.readTaxes(companyId),
    );
  }

  async createUnit(companyId: string, input: UnitInput): Promise<boolean> {
    return this.write(
      () => this.api.createUnit(companyId, input),
      () => this.readUnits(companyId),
    );
  }

  async reviseUnit(
    companyId: string,
    id: string,
    input: UnitInput,
    version: number | null,
  ): Promise<boolean> {
    return this.write(
      () => this.api.reviseUnit(companyId, id, input, version),
      () => this.readUnits(companyId),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private readTaxes(companyId: string): Promise<boolean> {
    return this.taxReads.take(
      () => this.api.taxComponents(companyId),
      (taxes) => this.taxesSignal.set(taxes),
    );
  }

  private readUnits(companyId: string): Promise<boolean> {
    return this.unitReads.take(
      () => this.api.units(companyId),
      (units) => this.unitsSignal.set(units),
    );
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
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

function codeOf(error: unknown): FiscalError | UnknownRefusal {
  return error instanceof FiscalRefused ? error.code : failureOf(error);
}
