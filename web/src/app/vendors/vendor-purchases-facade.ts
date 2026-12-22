// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, inject, Injectable, signal } from '@angular/core';
import { requestState } from '../shared/feedback/request-state';
import { OpenSubject } from '../shared/feedback/open-subject';
import { VendorsApi, VendorsRefused } from './vendors-api';
import type { VendorPurchaseRow, VendorsError } from './vendors-types';
import type { UnknownRefusal } from '../shared/errors/unknown-refusal';
import { failureOf } from '../shared/errors/unknown-refusal-api';

/** How many lines « Achats » reads at a time: one vendor sold this shop 1,024 lines. */
export const VENDOR_PURCHASES_PAGE = 50;

/**
 * What was bought from one vendor, a page at a time, each « Afficher plus » adding the next. Its own facade, as a
 * product's cost history has its own: a tab that fails to load says so about itself, not about the vendor's screen.
 */
@Injectable()
export class VendorPurchases {
  private readonly api = inject(VendorsApi);
  private readonly rowsSignal = signal<readonly VendorPurchaseRow[]>([]);
  private readonly totalSignal = signal<number | null>(null);
  private readonly state = requestState<VendorsError | UnknownRefusal>((error) =>
    error instanceof VendorsRefused ? error.code : failureOf(error),
  );
  /** The vendor whose lines are held; « Afficher plus » and a reading of the whole follow one order. */
  private readonly vendor = new OpenSubject(() => {
    this.rowsSignal.set([]);
    this.totalSignal.set(null);
    this.pages = 0;
  });
  /** How many pages are shown. */
  private pages = 0;

  readonly rows = this.rowsSignal.asReadonly();
  /** How many lines the vendor has in all; null until the first page is read. */
  readonly total = this.totalSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  readonly more = computed(() => {
    const total = this.totalSignal();
    return total !== null && this.rowsSignal().length < total;
  });

  /** Reads the lines, as many pages as are shown: a change elsewhere takes away none a person asked for. */
  async load(companyId: string, vendorId: string): Promise<void> {
    const pages = this.vendor.isOpen(vendorId) ? Math.max(1, this.pages) : 1;
    await this.state.read(() =>
      this.vendor.open(
        vendorId,
        () =>
          Promise.all(
            Array.from({ length: pages }, (_, at) => this.page(companyId, vendorId, at + 1)),
          ),
        (read) => {
          this.rowsSignal.set(read.flatMap((page) => page.rows));
          this.totalSignal.set(read[0]?.total ?? 0);
          this.pages = pages;
        },
      ),
    );
  }

  async loadMore(companyId: string, vendorId: string): Promise<void> {
    if (this.busy() || !this.more()) return;
    await this.state.read(() =>
      this.vendor.again(
        vendorId,
        () => this.page(companyId, vendorId, this.pages + 1),
        (page) => {
          this.rowsSignal.update((rows) => [...rows, ...page.rows]);
          this.totalSignal.set(page.total);
          this.pages += 1;
        },
      ),
    );
  }

  private page(
    companyId: string,
    vendorId: string,
    page: number,
  ): ReturnType<VendorsApi['purchases']> {
    return this.api.purchases(companyId, vendorId, page, VENDOR_PURCHASES_PAGE);
  }
}
