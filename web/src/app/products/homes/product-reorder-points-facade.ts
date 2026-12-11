// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../../shared/feedback/request-state';
import { inject, Injectable, signal } from '@angular/core';
import { ProductsApi, ProductsRefused } from '../products-api';
import { ProductsFacade } from '../products-facade';
import type { ProductReorderPointRow, ProductsError } from '../products-types';
import type { UnknownRefusal } from '../../shared/errors/unknown-refusal';
import { keptAs } from '../../shared/form/form-merge';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/** What became of a write: `changed` is a product saved since, which the product page reads again and says. */
export type ReorderPointWrite = 'saved' | 'refused' | 'changed';

/**
 * One product's reorder point in each establishment (docs/SPEC.md § 7, 2026-09-24 11:40). Its own facade, as the homes
 * have theirs: a section that fails to load or is saving says so about itself, not about the whole product screen.
 */
@Injectable()
export class ProductReorderPoints {
  private readonly api = inject(ProductsApi);
  private readonly products = inject(ProductsFacade);
  private readonly rowsSignal = signal<readonly ProductReorderPointRow[]>([]);
  private readonly state = requestState<ProductsError | UnknownRefusal>((error) =>
    error instanceof ProductsRefused ? error.code : failureOf(error),
  );

  readonly rows = this.rowsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  async load(companyId: string, productId: string): Promise<void> {
    await this.run(
      async () => this.rowsSignal.set(await this.api.reorderPoints(companyId, productId)),
      true,
    );
  }

  /**
   * Sets the point on the product's version the points were read at, or clears it with no quantity: they are shown
   * beside the product form and move it. The version the write left is the product's before this says it is done, so
   * a change straight after sends it. Over a product saved since, the points are read again and what was typed is the
   * screen's to keep.
   */
  async set(
    companyId: string,
    productId: string,
    establishmentId: string,
    quantity: string | null,
    version: number,
  ): Promise<ReorderPointWrite> {
    const done = await this.run(async () => {
      this.products.versionMoved(
        productId,
        await this.api.setReorderPoint(companyId, productId, establishmentId, quantity, version),
      );
      this.rowsSignal.set(await this.api.reorderPoints(companyId, productId));
    });
    if (done) return 'saved';
    if (this.state.error() !== 'record_changed') return 'refused';
    this.state.clearError();
    const read = await this.run(
      async () => this.rowsSignal.set(await this.api.reorderPoints(companyId, productId)),
      true,
    );
    // Sent again after its answer was lost, the point met the version its own first send moved on: the establishment
    // holding the quantity sent, it is this write, which the product page takes as saved beside its form.
    const held = this.rowsSignal().find((row) => row.establishmentId === establishmentId);
    if (read && held !== undefined && keptAs(quantity, held.quantity)) return 'saved';
    return 'changed';
  }

  /** `reading` marks a read: one nobody asked for leaves busy as it is (QuietReads); a write is always marked. */
  private async run(work: () => Promise<void>, reading = false): Promise<boolean> {
    return reading ? this.state.read(work) : this.state.write(work);
  }
}
