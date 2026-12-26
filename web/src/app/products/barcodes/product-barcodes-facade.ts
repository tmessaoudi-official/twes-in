// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../../shared/feedback/request-state';
import { inject, Injectable, signal } from '@angular/core';
import { VendorsApi, VendorsRefused } from '../../vendors/vendors-api';
import { unreadPart } from '../../shared/errors/unknown-refusal';
import { BarcodesRefused, ProductsApi } from '../products-api';
import { ProductsFacade } from '../products-facade';
import { keptAs } from '../../shared/form/form-merge';
import { everyRow } from '../../shared/list/every-row';
import type { BarcodesShown, ProductBarcode } from '../products-types';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/** A supplier a supplier's code can name. */
export interface SupplierChoice {
  id: string;
  label: string;
}

/** What a failure is said as: the codes' own refusal, under the row it names, or one of the whole tab. */
function refusalOf(error: unknown): BarcodesShown {
  if (error instanceof BarcodesRefused) return error.refusal;
  // The vendors are their module's to read: a refusal of theirs names them, never the codes.
  const code =
    error instanceof VendorsRefused ? unreadPart('vendors', error.code) : failureOf(error);
  return { code, index: null, field: null, heldBy: null, reason: null, params: {} };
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
  private readonly state = requestState(refusalOf);
  private readonly suppliersSignal = signal<readonly SupplierChoice[]>([]);
  private readonly leftSignal = signal<readonly ProductBarcode[] | null>(null);
  private readonly supplierReads = new LatestRequest();

  readonly busy = this.state.busy;
  readonly refusal = this.state.error;
  readonly suppliers = this.suppliersSignal.asReadonly();
  /** The codes the last save here left, as the API answered them: the product's own once it shows them. */
  readonly left = this.leftSignal.asReadonly();

  /**
   * The company's active suppliers a supplier's code may name, every one: the choice says nothing of one it leaves
   * out. Asked only where the vendors module is on and the person may read vendors: the screen decides, since only it
   * knows both. `named` are those the saved codes name: one switched off since is read by itself, so its code says whose
   * it is.
   */
  async loadSuppliers(companyId: string, named: readonly string[]): Promise<void> {
    try {
      await this.supplierReads.take(
        async () => {
          const active = await everyRow((page, itemsPerPage) =>
            this.vendors.vendors(companyId, {
              page,
              itemsPerPage,
              q: '',
              isActive: true,
              toCheck: null,
              intervals: {},
              order: null,
            }),
          );
          const off = named.filter((id) => !active.some((vendor) => vendor.id === id));
          return [
            ...active,
            ...(await Promise.all(off.map((id) => this.vendors.vendor(companyId, id)))),
          ];
        },
        (vendors) =>
          this.suppliersSignal.set(
            vendors.map((vendor) => ({
              id: vendor.id,
              label: `${vendor.number} · ${vendor.name}`,
            })),
          ),
      );
    } catch (error) {
      this.state.fail(error);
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
    let changed = false;
    const saved = await this.state.writeAnswer(
      () => this.api.replaceBarcodes(companyId, productId, rows, version),
      {
        code: (error) => {
          const refusal = refusalOf(error);
          changed = refusal.code === 'record_changed';
          return changed ? null : refusal;
        },
      },
    );
    if (saved !== null) {
      // answer-order: one save at a time, and the section takes it only for the list that save was sent over.
      this.leftSignal.set(saved.barcodes);
      this.products.barcodesSaved(productId, saved.barcodes, saved.version);
      return 'saved';
    }
    return changed
      ? this.state.marked(() => this.heldAsSent(companyId, productId, rows))
      : 'refused';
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
      // answer-order: one save at a time, and the section takes it only for the list that save was sent over.
      this.leftSignal.set(held.barcodes);
      this.products.barcodesSaved(productId, held.barcodes, held.version);
      return 'saved';
    } catch {
      // failure-kept: unread, the product page reads it again as after any save made since, and says it.
      return 'changed';
    }
  }

  forget(): void {
    this.state.clearError();
  }
}
