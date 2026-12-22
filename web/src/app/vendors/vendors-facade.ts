// SPDX-License-Identifier: AGPL-3.0-or-later

import { inject, Injectable } from '@angular/core';
import type { ExportFormat } from '../shared/list/export-address';
import { LatestRequest, requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { StepUp } from '../shared/step-up/step-up';
import { VendorsApi, VendorsRefused } from './vendors-api';
import type {
  VendorInput,
  VendorOptions,
  VendorRow,
  VendorSearch,
  VendorsError,
} from './vendors-types';
import { sessionSignal } from '../shared/session/session-data';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** The vendors of the company being worked in, and the one open in the form. */
@Injectable({ providedIn: 'root' })
export class VendorsFacade {
  private readonly api = inject(VendorsApi);
  private readonly stepUp = inject(StepUp);
  private readonly vendorsSignal = sessionSignal<readonly VendorRow[]>([]);
  private readonly totalSignal = sessionSignal(0);
  private readonly pageRequests = new LatestRequest();
  /** The vendor open on screen: an answer about another one leaves it alone. */
  private readonly record = new OpenSubject();
  private readonly optionsSignal = sessionSignal<VendorOptions | null>(null);
  private readonly vendorSignal = sessionSignal<VendorRow | null>(null);
  private readonly state = requestState(codeOf);

  readonly vendors = this.vendorsSignal.asReadonly();
  /** How many vendors the last search found in all, the page shown being one part of them. */
  readonly total = this.totalSignal.asReadonly();
  readonly options = this.optionsSignal.asReadonly();
  readonly vendor = this.vendorSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, what a list says in place of its rows; a refused save is not. */
  readonly readFailed = this.state.readFailed;
  readonly readRefusedFilter = this.state.readRefusedFilter;
  /** The fields the last save was refused on, each with the reason the screens translate. */
  readonly refusals = this.state.refusals;

  exportUrl(companyId: string, search: VendorSearch, format: ExportFormat): string {
    return this.api.exportUrl(companyId, search, format);
  }

  /**
   * One page of the vendors the search finds. Only the latest search's answer is shown: typing sends one search per
   * pause, and an earlier one answering late would otherwise put back rows the words no longer find.
   */
  async loadPage(companyId: string, search: VendorSearch): Promise<void> {
    await this.read(() =>
      this.pageRequests.take(
        () => this.api.vendors(companyId, search),
        (page) => {
          this.vendorsSignal.set(page.rows);
          this.totalSignal.set(page.total);
        },
      ),
    );
  }

  /** What the vendor form needs: its options, and the vendor unless it is new. */
  async loadVendor(companyId: string, id: string | null): Promise<void> {
    await this.read(() =>
      this.record.open(
        id,
        () =>
          Promise.all([
            this.api.options(companyId),
            id === null ? Promise.resolve(null) : this.api.vendor(companyId, id),
          ]),
        ([options, vendor]) => {
          this.optionsSignal.set(options);
          this.vendorSignal.set(vendor);
        },
      ),
    );
  }

  /** The vendor as the API kept it, or null with the reason in `error`. */
  async createVendor(companyId: string, input: VendorInput): Promise<VendorRow | null> {
    return this.save(null, () => this.api.createVendor(companyId, input));
  }

  async reviseVendor(
    companyId: string,
    id: string,
    input: VendorInput,
    version: number | null,
  ): Promise<VendorRow | null> {
    return this.save(id, () => this.api.reviseVendor(companyId, id, input, version));
  }

  clearError(): void {
    this.state.clearError();
  }

  private async read(load: () => Promise<unknown>): Promise<void> {
    await this.state.read(load);
  }

  private async save(id: string | null, call: () => Promise<VendorRow>): Promise<VendorRow | null> {
    return this.state.writeAnswer(() =>
      this.record.act(
        id,
        // A vendor's bank details, set or changed, wait for the person to prove who they are again (docs/SPEC.md § 7).
        () =>
          this.stepUp.retrying(
            call,
            (error) => error instanceof VendorsRefused && error.code === 'step_up_required',
            'step_up.intro_sensitive',
          ),
        (vendor) => this.vendorSignal.set(vendor),
        (vendor) => vendor.id,
      ),
    );
  }
}

function codeOf(error: unknown): VendorsError | UnknownRefusal {
  return error instanceof VendorsRefused ? error.code : failureOf(error);
}
