// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  inject,
  input,
  type OnInit,
  output,
  signal,
} from '@angular/core';
import { FormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe } from '@ngx-translate/core';
import { AuthFacade } from '../../auth/auth-facade';
import { Label } from '../../shared/a11y/label';
import { Feedback } from '../../shared/feedback/feedback';
import { saidOfTheOneLeft } from '../../shared/feedback/undone-elsewhere';
import { DecimalInput } from '../../shared/form/decimal-input';
import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { PartConflict } from '../../shared/form/part-conflict';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { ProductReorderPoints, type ReorderPointWrite } from './product-reorder-points-facade';
import type { ProductReorderPointRow } from '../products-types';
import { typedText } from '../../shared/form/typed-text';
import { ReadFailed } from '../../shared/feedback/read-failed';
import { RefusalPipe } from '../../shared/errors/refusal-pipe';
import { plainDecimal } from '../../shared/i18n/format';
import { QuantityPipe } from '../../shared/i18n/format-pipes';
import { SaidOf } from '../../shared/form/refused/said-of';

/** A quantity from 0 with at most three decimals, as the API takes it; whether the unit counts that finely is its rule. */
const QUANTITY = /^(0|[1-9][0-9]{0,10})(\.[0-9]{1,3})?$/;

/** What the field holds for a point: nothing where there is none. */
function plain(quantity: string | null): string {
  return quantity === null ? '' : plainDecimal(quantity);
}

/**
 * The quantity at or under which the product is to be reordered, in each establishment (docs/SPEC.md § 7, 2026-09-24
 * 11:40). Empty means no alert there; the alert itself reads it elsewhere. Clearing is an ordinary button: nothing is
 * lost that one step cannot put back. Another person's change is read again as it happens; a point being typed is kept
 * over it, and the conflict says so.
 */
@Component({
  selector: 'app-product-reorder-points',
  imports: [
    RefusalPipe,
    ReadFailed,
    FormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    TranslatePipe,
    Label,
    DecimalInput,
    PartConflict,
    QuantityPipe,
    SaidOf,
  ],
  templateUrl: './product-reorder-points.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ProductReorderPointsSection implements OnInit {
  private readonly points = inject(ProductReorderPoints);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly destroyRef = inject(DestroyRef);

  readonly productId = input.required<string>();
  /** The product's version, which a write sends back: the points are shown beside the product form and move it. */
  readonly version = input.required<number>();
  readonly readOnly = input(false);
  /**
   * The product's version moved here (`saved`), or a write was refused as made over one saved since (`changed`): the
   * product page reads the product again, so its form stands on the version the points left.
   */
  readonly moved = output<'saved' | 'changed'>();

  protected readonly rows = this.points.rows;
  protected readonly busy = this.points.busy;
  protected readonly error = this.points.error;
  protected readonly readFailed = this.points.readFailed;
  /** What is typed per establishment, until it is saved. */
  private readonly typed = signal<Record<string, string>>({});
  /** The point each typed value was typed over: one saved since by someone else is a conflict to resolve. */
  private readonly bases = signal<Record<string, string | null>>({});
  /** The points typed that differ from what is kept. */
  private readonly unsaved = computed(() => {
    const typed = this.typed();
    return this.rows().filter(
      (row) =>
        row.establishmentId in typed &&
        typedText(typed[row.establishmentId]) !== plain(row.quantity),
    ).length;
  });

  private readonly companyId = computed(() => this.auth.me()?.company?.id ?? null);

  constructor() {
    inject(UnsavedChanges).declare(this.unsaved);
    // Each point names its establishment, which may be renamed elsewhere.
    inject(LiveChanges).reloadOn(
      ['product_reorder_point', 'establishment'],
      () => this.load(),
      this.destroyRef,
    );
  }

  /** « Réessayer », offered only after a read failed: read again as on opening. */
  protected readAgain(): void {
    void this.load();
  }

  async ngOnInit(): Promise<void> {
    await this.load();
  }

  private async load(): Promise<void> {
    const companyId = this.companyId();
    if (companyId !== null) await this.points.load(companyId, this.productId());
  }

  protected valueOf(row: ProductReorderPointRow): string {
    return this.typed()[row.establishmentId] ?? plain(row.quantity);
  }

  protected type(row: ProductReorderPointRow, value: string): void {
    if (!(row.establishmentId in this.bases())) {
      this.bases.update((bases) => ({ ...bases, [row.establishmentId]: row.quantity }));
    }
    this.typed.update((typed) => ({ ...typed, [row.establishmentId]: value }));
  }

  /** A point saved by someone else while this one was being typed. */
  protected changedSince(row: ProductReorderPointRow): boolean {
    const bases = this.bases();
    return (
      row.establishmentId in bases && plain(bases[row.establishmentId]) !== plain(row.quantity)
    );
  }

  /** Theirs replaces what was typed; mine keeps it, to be saved over theirs. */
  protected resolve(row: ProductReorderPointRow, choice: 'theirs' | 'mine'): void {
    if (choice === 'theirs') this.forget(row);
    else this.bases.update((bases) => ({ ...bases, [row.establishmentId]: row.quantity }));
  }

  /** Whether what is typed is a quantity the API would take, or nothing for no alert, and differs from what is kept. */
  protected savable(row: ProductReorderPointRow): boolean {
    const value = typedText(this.valueOf(row));
    return (value === '' || QUANTITY.test(value)) && value !== plain(row.quantity);
  }

  protected malformed(row: ProductReorderPointRow): boolean {
    const value = typedText(this.valueOf(row));
    return value !== '' && !QUANTITY.test(value);
  }

  protected async save(row: ProductReorderPointRow): Promise<void> {
    const companyId = this.companyId();
    if (companyId === null || !this.savable(row)) return;
    const quantity = typedText(this.valueOf(row));
    // An emptied field is the point cleared, said and undone as the cross beside it does.
    if (quantity === '') return this.clear(row);
    const sent = this.typed()[row.establishmentId];
    const outcome = await this.points.set(
      companyId,
      this.productId(),
      row.establishmentId,
      quantity,
      this.version(),
    );
    if (outcome === 'saved') {
      this.written(row, sent, quantity);
      this.feedback.success('products.reorder.saved');
    }
    this.told(outcome);
  }

  protected async clear(row: ProductReorderPointRow): Promise<void> {
    const companyId = this.companyId();
    if (companyId === null) return;
    const sent = this.typed()[row.establishmentId];
    const outcome = await this.points.set(
      companyId,
      this.productId(),
      row.establishmentId,
      null,
      this.version(),
    );
    // Undo first: nothing asks before a point is cleared, and « Annuler » sets the one it held again.
    if (outcome === 'saved') {
      this.written(row, sent, null);
      const held = row.quantity;
      this.feedback.success(
        'products.reorder.cleared',
        {},
        held === null
          ? undefined
          : { key: 'products.reorder.undo', run: () => void this.putBack(companyId, row, held) },
      );
    }
    this.told(outcome);
  }

  /** On the version the product holds when « Annuler » is pressed, which the clearing moved. */
  private async putBack(
    companyId: string,
    row: ProductReorderPointRow,
    quantity: string,
  ): Promise<void> {
    const outcome = await this.points.set(
      companyId,
      this.productId(),
      row.establishmentId,
      quantity,
      this.version(),
    );
    if (outcome === 'saved') this.feedback.success('products.reorder.put_back');
    if (!this.destroyRef.destroyed) this.told(outcome);
    // The toast outlived the tab: another product may be open, whose page must not say this one's refusal as its own.
    else if (outcome === 'changed') this.feedback.failure('live.saved_since');
    else if (outcome === 'refused') saidOfTheOneLeft(this.feedback, 'products.errors', this.points);
  }

  private told(outcome: ReorderPointWrite): void {
    if (outcome !== 'refused') this.moved.emit(outcome);
  }

  /** What was typed while the write was on its way stays, unsaved over the point just written. */
  private written(
    row: ProductReorderPointRow,
    sent: string | undefined,
    quantity: string | null,
  ): void {
    if (this.typed()[row.establishmentId] === sent) this.forget(row);
    else this.bases.update((bases) => ({ ...bases, [row.establishmentId]: quantity }));
  }

  private forget(row: ProductReorderPointRow): void {
    const without = <T>(record: Record<string, T>): Record<string, T> => {
      const rest = { ...record };
      delete rest[row.establishmentId];
      return rest;
    };
    this.typed.update(without);
    this.bases.update(without);
  }
}
