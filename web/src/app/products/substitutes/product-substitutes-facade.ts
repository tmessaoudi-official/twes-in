// SPDX-License-Identifier: AGPL-3.0-or-later

import { LatestRequest, requestState } from '../../shared/feedback/request-state';
import { OpenSubject } from '../../shared/feedback/open-subject';
import { inject, Injectable, signal } from '@angular/core';
import { ProductsApi, ProductsRefused } from '../products-api';
import type { ProductsError, ProductSubstituteRow } from '../products-types';
import type { UnknownRefusal } from '../../shared/errors/unknown-refusal';
import { failureOf } from '../../shared/errors/unknown-refusal-api';

/**
 * The products that can stand in for one, each with what is on hand of it. Its own facade, as the homes have theirs: a
 * section that fails to load says so about itself, not about the whole product screen.
 */
@Injectable()
export class ProductSubstitutes {
  private readonly api = inject(ProductsApi);
  private readonly rowsSignal = signal<readonly ProductSubstituteRow[]>([]);
  private readonly state = requestState<ProductsError | UnknownRefusal>((error) =>
    error instanceof ProductsRefused ? error.code : failureOf(error),
  );
  /** The product whose substitutes are held, one after the other on the same page. */
  private readonly product = new OpenSubject(() => this.rowsSignal.set([]));
  private readonly totals = new LatestRequest();

  readonly rows = this.rowsSignal.asReadonly();
  readonly busy = this.state.busy;
  readonly error = this.state.error;

  /**
   * The substitutes, then their stock: stock is another right, so a person without it still sees the substitutes, with
   * no quantity, rather than an error about a number they were never meant to read.
   */
  async load(companyId: string, productId: string): Promise<void> {
    await this.state.read(async () => {
      let substitutes: readonly ProductSubstituteRow[] = [];
      const latest = this.totals.next();
      const shown = await this.product.open(
        productId,
        () => this.api.substitutes(companyId, productId),
        (rows) => {
          substitutes = rows;
          this.rowsSignal.set(rows);
        },
      );
      if (!shown) return false;
      try {
        const totals = await this.api.stockTotals(
          companyId,
          substitutes.map((row) => row.id),
        );
        if (!latest()) return false;
        // answer-order: checked just above, against the same question as the substitutes.
        this.rowsSignal.set(
          substitutes.map((row) => ({ ...row, onHand: totals.get(row.id) ?? null })),
        );
      } catch {
        // failure-kept: kept without a quantity: the stock right is not this section's to demand.
      }
      return true;
    });
  }
}
