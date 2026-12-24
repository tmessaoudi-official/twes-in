// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  output,
  signal,
  untracked,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { TranslatePipe } from '@ngx-translate/core';
import { InventoryFacade } from '../inventory/inventory-facade';
import { ProductsApi } from '../products/products-api';
import type { ProductSubstituteRow } from '../products/products-types';
import { LiveChanges } from '../shared/realtime/live-changes';
import type { OnHand } from '../shared/documents/line-stock';
import { FormatFacade } from '../shared/i18n/format-facade';

interface Known {
  own: OnHand;
  rows: readonly (ProductSubstituteRow & { readonly unitId: string | null })[];
}

/**
 * The substitutes a line could take when its product is short: shown only when the quantity asked is more than is on
 * hand of the line's product AND some substitute has that much, both on the shelves of the establishment the note is
 * made at. A product whose stock is not kept, and a person without the right to read stock, are answered nothing, so
 * nothing is offered: "short" cannot be known. No more is it where the line counts in another unit than the stock,
 * the product's or the substitute's: no unit converts into another.
 */
@Component({
  selector: 'app-line-substitutes',
  imports: [MatButtonModule, TranslatePipe],
  template: `
    @if (offered().length > 0) {
      <div class="flex flex-col gap-2 text-sm" data-testid="line-substitutes">
        <span>{{
          'delivery_notes.lines.substitutes.short' | translate: { quantity: ownText() }
        }}</span>
        <ul class="flex flex-wrap gap-2">
          @for (row of offered(); track row.id) {
            <li>
              <button
                mat-stroked-button
                type="button"
                (click)="swap.emit(row.id)"
                [attr.data-testid]="'line-substitute-' + row.reference"
              >
                {{
                  'delivery_notes.lines.substitutes.use'
                    | translate: { reference: row.reference, quantity: stockText(row) }
                }}
              </button>
            </li>
          }
        </ul>
      </div>
    }
  `,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class LineSubstitutes {
  private readonly api = inject(ProductsApi);
  private readonly inventory = inject(InventoryFacade);
  private readonly format = inject(FormatFacade);
  private request = 0;

  readonly companyId = input.required<string>();
  /** The establishment the note is made at; null for the main one. */
  readonly establishmentId = input.required<string | null>();
  readonly productId = input.required<string>();
  readonly quantity = input.required<string>();
  /** The unit the line counts in. */
  readonly unitId = input.required<string>();
  /** The id of the substitute the person chose to put on the line instead. */
  readonly swap = output<string>();

  private readonly known = signal<Known | null>(null);

  protected readonly offered = computed((): readonly ProductSubstituteRow[] => {
    const known = this.known();
    const need = Number(this.quantity());
    const unitId = this.unitId();
    if (known === null || !(need > 0)) return [];
    if (known.own.unitId !== unitId || Number(known.own.onHand) >= need) return [];
    return known.rows.filter(
      (row) => row.isActive && row.unitId === unitId && Number(row.onHand ?? 0) >= need,
    );
  });

  protected readonly ownText = computed(() =>
    this.format.quantity(String(Number(this.known()?.own.onHand ?? 0))),
  );

  constructor() {
    effect(() => {
      const companyId = this.companyId();
      const establishmentId = this.establishmentId();
      const productId = this.productId();
      void this.load(companyId, establishmentId, productId);
    });
    // What the product and its substitutes hold moves as anyone records stock: read again, keeping what is shown
    // meanwhile.
    inject(LiveChanges).reloadOn(
      ['stock', 'delivery_note', 'invoice'],
      () =>
        this.load(
          untracked(this.companyId),
          untracked(this.establishmentId),
          untracked(this.productId),
          true,
        ),
      inject(DestroyRef),
    );
  }

  protected stockText(row: ProductSubstituteRow): string {
    return row.onHand === null ? '' : this.format.quantity(row.onHand);
  }

  private async load(
    companyId: string,
    establishmentId: string | null,
    productId: string,
    again = false,
  ): Promise<void> {
    const request = ++this.request;
    if (!again) this.known.set(null);
    if (productId === '') return;
    try {
      const substitutes = await this.api.substitutes(companyId, productId);
      if (request !== this.request) return;
      if (substitutes.length === 0) {
        this.known.set(null);
        return;
      }
      const there = await this.inventory.onHand(companyId, establishmentId, [
        productId,
        ...substitutes.map((row) => row.id),
      ]);
      if (request !== this.request) return;
      const held = new Map(there.map((row) => [row.productId, row]));
      const own = held.get(productId);
      this.known.set(
        own === undefined
          ? null
          : {
              own,
              rows: substitutes.map((row) => ({
                ...row,
                onHand: held.get(row.id)?.onHand ?? null,
                unitId: held.get(row.id)?.unitId ?? null,
              })),
            },
      );
    } catch {
      // failure-kept: stock or the substitutes cannot be read here: nothing is offered rather than a guess.
    }
  }
}
