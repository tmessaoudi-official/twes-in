// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest } from '../../shared/feedback/request-state';
import { inject, Injectable, signal } from '@angular/core';
import { VendorsApi, VendorsRefused } from '../../vendors/vendors-api';
import { unreadPart } from '../../shared/errors/unknown-refusal';
import { BarcodesRefused, ProductsApi } from '../products-api';
import { ProductsFacade } from '../products-facade';
import { keptAs } from '../../shared/form/form-merge';
import { everyRow } from '../../shared/list/every-row';
import type { BarcodesRefusal, BarcodesShown, ProductBarcode } from '../products-types';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/** A supplier a supplier's code can name. */
export interface SupplierChoice {
  id: string;
  label: string;
}

/**
 * The codes of one product (docs/SPEC.md § 7, 2026-09-22 11:05), saved on their own like the product's other tabs.
 *
 * Its own facade, as the homes tab has one: a refused code says so under its row, instead of putting the whole
 * product screen in an error. What the product holds is still `ProductsFacade.product()`; a save writes the answer
 * back there, so the record and this tab never disagree about what is saved.
 */
@Injectable()
export class ProductBarcodes {
  private readonly api = inject(ProductsApi);
  private readonly vendors = inject(VendorsApi);
  private readonly products = inject(ProductsFacade);
  private readonly busySignal = signal(false);
  private readonly refusalSignal = signal<BarcodesShown | null>(null);
  private readonly suppliersSignal = signal<readonly SupplierChoice[]>([]);
  private readonly supplierReads = new LatestRequest();

  readonly busy = this.busySignal.asReadonly();
  readonly refusal = this.refusalSignal.asReadonly();
  readonly suppliers = this.suppliersSignal.asReadonly();

  /**
   * The company's active suppliers a supplier's code may name, every one: the choice says nothing of one it leaves
   * out. Asked only where the vendors module is on and the person may read vendors: the screen decides, since only it
   * knows both.
   */
  async loadSuppliers(companyId: string): Promise<void> {
    try {
      await this.supplierReads.take(
        () =>
          everyRow((page, itemsPerPage) =>
            this.vendors.vendors(companyId, {
              page,
              itemsPerPage,
              q: '',
              isActive: true,
              toCheck: null,
              intervals: {},
              order: null,
            }),
          ),
        (vendors) =>
          this.suppliersSignal.set(
            vendors.map((vendor) => ({
              id: vendor.id,
              label: `${vendor.number} · ${vendor.name}`,
            })),
          ),
      );
    } catch (error) {
      // answer-order: `take` lets only the latest question's failure through.
      this.refusalSignal.set({
        // The vendors are their module's to read: a refusal of theirs names them, never the codes.
        code:
          error instanceof VendorsRefused ? unreadPart('vendors', error.code) : failureOf(error),
        index: null,
        field: null,
        heldBy: null,
        reason: null,
        params: {},
      });
    }
  }

  /**
   * Makes the product's codes exactly these, on the product's version they were read at. `refused` keeps the refusal
   * to show; `changed` is a product saved since, which the product page reads again rather than this tab saying it.
   */
  async save(
    companyId: string,
    productId: string,
    rows: readonly ProductBarcode[],
    version: number,
  ): Promise<'saved' | 'refused' | 'changed'> {
    this.busySignal.set(true);
    this.refusalSignal.set(null);
    try {
      const saved = await this.api.replaceBarcodes(companyId, productId, rows, version);
      this.products.barcodesSaved(productId, saved.barcodes, saved.version);
      return 'saved';
    } catch (error) {
      const refusal: BarcodesRefusal =
        error instanceof BarcodesRefused
          ? error.refusal
          : {
              code: failureOf(error),
              index: null,
              field: null,
              heldBy: null,
              reason: null,
              params: {},
            };
      if (refusal.code === 'record_changed')
        return await this.heldAsSent(companyId, productId, rows);
      // answer-order: one save at a time, of the one product this section was made for.
      this.refusalSignal.set(refusal);
      return 'refused';
    } finally {
      this.busySignal.set(false);
    }
  }

  /**
   * Sent again after its answer was lost, the list met the version its own first send moved on: the product holding the
   * codes sent, it is this save, kept as saved; otherwise a product saved since, which the product page reads again.
   */
  private async heldAsSent(
    companyId: string,
    productId: string,
    rows: readonly ProductBarcode[],
  ): Promise<'saved' | 'changed'> {
    try {
      const held = await this.api.product(companyId, productId);
      // The API answers them by role, then by code, whatever the order sent: each held code answers one sent.
      const left = [...held.barcodes];
      const same =
        left.length === rows.length &&
        rows.every((row) => {
          const at = left.findIndex(
            (kept) =>
              kept.role === row.role &&
              keptAs(row.code, kept.code) &&
              kept.quantity === row.quantity &&
              (kept.supplierId ?? null) === (row.supplierId ?? null),
          );
          if (at < 0) return false;
          left.splice(at, 1);
          return true;
        });
      if (!same) return 'changed';
      this.products.barcodesSaved(productId, held.barcodes, held.version);
      return 'saved';
    } catch {
      // failure-kept: unread, the product page reads it again as after any save made since, and says it.
      return 'changed';
    }
  }

  forget(): void {
    this.refusalSignal.set(null);
  }
}
