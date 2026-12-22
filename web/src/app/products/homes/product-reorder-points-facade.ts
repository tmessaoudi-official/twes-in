// SPDX-License-Identifier: AGPL-3.0-or-later

import { requestState } from '../../shared/feedback/request-state';
import { OpenSubject } from '../../shared/feedback/open-subject';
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
  /** The product whose points are held, one after the other on the same page. */
  private readonly product = new OpenSubject(() => this.rowsSignal.set([]));

  readonly rows = this.rowsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;
  /** Whether `error` is a read's failure, which « Réessayer » answers; a refused save is not. */
  readonly readFailed = this.state.readFailed;

  async load(companyId: string, productId: string): Promise<void> {
    await this.state.read(() =>
      this.product.open(
        productId,
        () => this.api.reorderPoints(companyId, productId),
        (rows) => this.rowsSignal.set(rows),
      ),
    );
  }

  clearError(): void {
    this.state.clearError();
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
    const left = await this.state.writeAnswer(
      () => this.api.setReorderPoint(companyId, productId, establishmentId, quantity, version),
      {
        reread: (moved) => {
          this.products.versionMoved(productId, moved);
          return this.read(companyId, productId);
        },
      },
    );
    if (left !== null) return 'saved';
    if (this.state.error() !== 'record_changed') return 'refused';
    this.state.clearError();
    const read = await this.read(companyId, productId);
    // Sent again after its answer was lost, the point met the version its own first send moved on: the establishment
    // holding the quantity sent, it is this write, which the product page takes as saved beside its form.
    const held = this.rowsSignal().find((row) => row.establishmentId === establishmentId);
    if (read && held !== undefined && keptAs(quantity, held.quantity)) return 'saved';
    return 'changed';
  }

  /** The points read again after a write on `productId`, unless another product is open by now. */
  private read(companyId: string, productId: string): Promise<boolean> {
    return this.state.read(() =>
      this.product.again(
        productId,
        () => this.api.reorderPoints(companyId, productId),
        (rows) => this.rowsSignal.set(rows),
      ),
    );
  }
}
