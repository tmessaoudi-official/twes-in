// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../shared/feedback/request-state';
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
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The fiscal setup of one company: its taxes, its units and the regimes its customers may be under. */
@Injectable({ providedIn: 'root' })
export class FiscalFacade {
  private readonly api = inject(FiscalApi);
  private readonly taxesSignal = sessionSignal<readonly TaxComponentRow[]>([]);
  private readonly unitsSignal = sessionSignal<readonly UnitRow[]>([]);
  private readonly regimesSignal = sessionSignal<readonly CustomerTaxRegimeRow[]>([]);
  private readonly refusalsSignal = sessionSignal<readonly FieldRefusal[]>([]);
  private readonly state = requestState(codeOf);

  readonly taxes = this.taxesSignal.asReadonly();
  readonly units = this.unitsSignal.asReadonly();
  readonly regimes = this.regimesSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  /** The fields the last save was refused on, each with the reason the screens translate. */
  readonly refusals = this.refusalsSignal.asReadonly();

  async loadTaxes(companyId: string): Promise<void> {
    await this.read(async () => {
      const [taxes, regimes] = await Promise.all([
        this.api.taxComponents(companyId),
        this.api.customerTaxRegimes(companyId),
      ]);
      this.taxesSignal.set(taxes);
      this.regimesSignal.set(regimes);
    });
  }

  async loadUnits(companyId: string): Promise<void> {
    await this.read(async () => this.unitsSignal.set(await this.api.units(companyId)));
  }

  /** True when the API accepted it; the list is read again either way it succeeds. */
  async createTax(companyId: string, input: TaxComponentInput): Promise<boolean> {
    return this.write(
      () => this.api.createTaxComponent(companyId, input),
      async () => this.taxesSignal.set(await this.api.taxComponents(companyId)),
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
      async () => this.taxesSignal.set(await this.api.taxComponents(companyId)),
    );
  }

  async createUnit(companyId: string, input: UnitInput): Promise<boolean> {
    return this.write(
      () => this.api.createUnit(companyId, input),
      async () => this.unitsSignal.set(await this.api.units(companyId)),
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
      async () => this.unitsSignal.set(await this.api.units(companyId)),
    );
  }

  clearError(): void {
    this.state.clearError();
  }

  private async read(load: () => Promise<void>): Promise<void> {
    await this.state.read(load);
  }

  private async write(call: () => Promise<unknown>, reload: () => Promise<void>): Promise<boolean> {
    this.refusalsSignal.set([]);
    return this.state.write(
      async () => {
        await call();
        await reload();
      },
      {
        failed: (error) =>
          this.refusalsSignal.set(error instanceof FiscalRefused ? error.refusals : []),
      },
    );
  }
}

function codeOf(error: unknown): FiscalError | UnknownRefusal {
  return error instanceof FiscalRefused ? error.code : failureOf(error);
}
