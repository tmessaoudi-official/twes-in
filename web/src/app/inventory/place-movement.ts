// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  linkedSignal,
  OnInit,
  output,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { MatButtonModule } from '@angular/material/button';
import { MatIconModule } from '@angular/material/icon';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { RefusalLine } from '../shared/documents/refusal-line';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { unsavedChanges } from '../shared/form/dirty-count';
import type { FormValues } from '../shared/form/form-types';
import type { PickOption } from '../shared/form/pick-field';
import { keptForm } from '../shared/form/kept/kept-form';
import { InventoryFacade } from './inventory-facade';
import { locationLabels, movementForm, movementInput, movementValues } from './inventory-forms';
import { countEffect } from './count-sheet';
import { CountEffectNote } from './count-effect-note';
import { startWith } from 'rxjs';
import type {
  CountContext,
  StockLevelRow,
  StockMovementInput,
  StockProductOption,
} from './inventory-types';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';
import { FormatFacade } from '../shared/i18n/format-facade';

/** What a line of « Ce qu'il y a ici » was asked to do: move it, count it where it is, or receive more of it there. */
export interface MovementAsked {
  readonly operation: 'move' | 'count' | 'receive';
  readonly line: StockLevelRow;
}

/**
 * A quantity as its unit counts it, read from the API's decimal string without a float: « 173.000 » of a unit counted
 * whole is « 173 ». Nothing is offered from a line holding none, or less than none: moving it is not a proposal.
 */
export function quantityOf(quantity: string, decimals: number): string {
  if (!/^\d+(\.\d+)?$/.test(quantity) || /^0*(\.0*)?$/.test(quantity)) return '';
  const [whole = '0', fraction = ''] = quantity.split('.');
  return decimals === 0 ? whole : `${whole}.${fraction.padEnd(decimals, '0').slice(0, decimals)}`;
}

/**
 * A movement of one article recorded from the stock map's panel, with the Stock page's own form: the line says what,
 * from where, and for a move how much; the plan says where to (docs/SPEC.md § 7, 2026-10-09 10:31 and 23:19). A move
 * done here is undone by a counter-movement, offered on its toast; nothing is erased.
 */
@Component({
  selector: 'app-place-movement',
  imports: [MatButtonModule, MatIconModule, TranslatePipe, DescriptorForm, CountEffectNote],
  templateUrl: './place-movement.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PlaceMovement implements OnInit {
  private readonly facade = inject(InventoryFacade);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);

  readonly companyId = input.required<string>();
  readonly asked = input.required<MovementAsked>();
  /** The place touched on the plan as where the goods go; the form's own box names it too. */
  readonly destination = input<string | null>(null);
  /** Where the goods are going as the form now says, for the plan to outline. */
  readonly heading = output<string | null>();
  /** Saved or let go: the panel goes back to what the place holds. */
  readonly closed = output<void>();

  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  /** The line above the form: what no field took, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'inventory.errors.',
    inject(TranslateService),
    inject(RefusalFigures),
  );
  private readonly editor = viewChild(DescriptorForm);

  /** The line's product as the picker answers it, by id: a tracked one's form asks its lot. */
  private readonly product = signal<StockProductOption | null>(null);
  private readonly known = new Map<string, StockProductOption>();
  protected readonly productShown = computed(() => {
    const product = this.product();
    return product === null
      ? null
      : { id: product.id, code: product.reference, name: product.name };
  });
  /** Why the product picker found nothing for words typed: what they match that it does not offer. */
  protected readonly explainProducts = inject(UnofferedProducts).explainer(
    () => this.companyId(),
    'stock-options',
  );
  protected readonly searchProducts = async (words: string): Promise<readonly PickOption[]> => {
    const found = await this.facade.pickProducts(this.companyId(), { words });
    for (const product of found) this.known.set(product.id, product);
    return found.map((product) => ({
      id: product.id,
      code: product.reference,
      name: product.name,
    }));
  };

  protected readonly descriptor = computed(() => {
    const product = this.product();
    const operation = this.asked().operation;
    return product === null
      ? null
      : movementForm(
          operation,
          this.facade.locations(),
          product.tracking,
          // Its cost is entered later, « à compléter », or on the Stock page, which shows what it would do to the cost.
          false,
        );
  });

  /** Which asking this is: the same movement asked again starts anew. */
  private readonly asking = linkedSignal<MovementAsked, number>({
    source: () => this.asked(),
    computation: (_, previous) => (previous?.value ?? 0) + 1,
  });
  /** One form per movement asked: locations read meanwhile come into it, over nothing typed. */
  protected readonly form = keptForm({
    id: () => String(this.asking()),
    descriptor: this.descriptor,
    values: () => this.startingValues(this.asked()),
  });

  /** Whether the movement asked has its form yet: the measure below is taken once it has, never on a rebuild. */
  private readonly opening = computed(
    () => ({ asked: this.asked(), ready: this.form() !== null }),
    { equal: (a, b) => a.asked === b.asked && a.ready === b.ready },
  );
  /** What the form opened with for the movement asked: what was picked or typed since is unsaved. */
  private readonly opened = linkedSignal<
    { asked: MovementAsked; ready: boolean },
    FormValues | null
  >({
    source: this.opening,
    computation: ({ ready }) =>
      ready ? untracked(() => this.form()?.getRawValue() ?? null) : null,
  });

  /**
   * Set once the panel has its inputs: the page's count is read from outside the panel, possibly before its first
   * check, and the form derives from the movement asked, which is not there yet.
   */
  private readonly inputsSet = signal(false);

  constructor() {
    unsavedChanges(
      computed(() => (this.inputsSet() ? this.form() : null)),
      this.opened,
    );
    effect(() => {
      const companyId = this.companyId();
      const productId = this.asked().line.productId;
      untracked(() => void this.readProduct(companyId, productId));
    });
    effect(() => {
      const companyId = this.companyId();
      const asked = this.asked();
      untracked(() => void this.readCountContext(companyId, asked));
    });
    effect((onCleanup) => {
      const form = this.form();
      if (form === null) return;
      const subscription = form.valueChanges
        .pipe(startWith(null))
        .subscribe(() => this.typed.set(form.getRawValue()));
      onCleanup(() => subscription.unsubscribe());
    });
    // A place touched on the plan is the destination, as if chosen in the box.
    effect(() => {
      const destination = this.destination();
      const control = this.form()?.get('toLocationId');
      if (destination !== null && control !== null && control !== undefined) {
        untracked(() => {
          control.setValue(destination);
          control.markAsDirty();
        });
      }
    });
    effect((onCleanup) => {
      const control = this.form()?.get('toLocationId');
      if (control === null || control === undefined) return;
      const subscription = control.valueChanges.subscribe((value) =>
        this.heading.emit(typeof value === 'string' && value !== '' ? value : null),
      );
      onCleanup(() => subscription.unsubscribe());
    });
  }

  /** What the form holds as it is typed, which a count's note is said from. */
  private readonly typed = signal<FormValues | null>(null);
  /** What the API says of the line's product, read when a count is asked; null otherwise. */
  private readonly countContext = signal<CountContext | null>(null);
  protected readonly placeNames = computed<ReadonlyMap<string, string>>(() =>
    locationLabels(this.facade.locations()),
  );
  /** What recording the count would change, said under the form as on the Stock page. */
  protected readonly countNote = computed(() => {
    const context = this.countContext();
    const product = this.product();
    const typed = this.typed();
    if (this.asked().operation !== 'count' || context === null || product === null) return null;
    const text = (id: string): string => {
      const value = typed?.[id];
      return typeof value === 'string' ? value : '';
    };
    return countEffect(context, this.facade.locations(), {
      locationId: text('locationId'),
      lotCode: text('lotCode'),
      counted: text('quantity'),
      tracking: product.tracking,
    });
  });

  private async readCountContext(companyId: string, asked: MovementAsked): Promise<void> {
    if (asked.operation !== 'count') {
      this.countContext.set(null);
      return;
    }
    const [context] = await this.facade.countContexts(companyId, [asked.line.productId]);
    if (this.asked() === asked) this.countContext.set(context ?? null);
  }

  private async readProduct(companyId: string, productId: string): Promise<void> {
    this.facade.clearError();
    const [product] = await this.facade.pickProducts(companyId, { ids: [productId] });
    if (product === undefined || this.asked().line.productId !== productId) return;
    this.known.set(product.id, product);
    this.product.set(product);
  }

  ngOnInit(): void {
    this.inputsSet.set(true);
  }

  private startingValues({ operation, line }: MovementAsked): FormValues {
    return {
      ...movementValues(this.facade.locations()),
      productId: line.productId,
      locationId: line.locationId,
      toLocationId: this.destination() ?? '',
      // The line is that lot when it is moved or counted; a delivery is a lot of its own, typed by the person.
      lotCode: operation === 'receive' ? '' : (line.lotCode ?? ''),
      quantity:
        operation === 'move'
          ? quantityOf(line.quantity, line.unitDecimals)
          : // One serial number is one piece: its quantity is not typed, so it is there from the start.
            this.product()?.tracking === 'serial'
            ? '1'
            : '',
    };
  }

  protected back(): void {
    this.facade.clearError();
    this.closed.emit();
  }

  protected async save(values: FormValues): Promise<void> {
    const companyId = this.companyId();
    const { operation, line } = this.asked();
    if (this.busy()) return;
    const movement = movementInput(operation, values);
    if (!(await this.facade.record(companyId, movement))) {
      // Each field the API refused said on that field; the line above the form says what none of them took.
      const refusals = this.facade.refusals();
      this.refusalLine.placed(refusals, this.editor()?.showRefused(refusals) ?? refusals);
      return;
    }
    await this.readAgain(companyId);
    if (operation === 'move') {
      this.feedback.success(
        'inventory.plan.move.moved',
        {
          quantity: this.format.quantity(movement.quantity),
          product: line.productName,
          from: this.codeOf(movement.locationId),
          to: this.codeOf(movement.toLocationId ?? ''),
        },
        { key: 'inventory.plan.move.undo', run: () => void this.putBack(companyId, movement) },
      );
    } else {
      this.feedback.success('inventory.stock.recorded');
    }
    this.closed.emit();
  }

  /** The counter-movement: the same goods, the same lot, back where they were. */
  private async putBack(companyId: string, moved: StockMovementInput): Promise<void> {
    const back: StockMovementInput = {
      ...moved,
      locationId: moved.toLocationId ?? '',
      toLocationId: moved.locationId,
    };
    if (await this.facade.record(companyId, back)) {
      await this.readAgain(companyId);
      this.feedback.success('inventory.plan.move.undone', {
        product: this.asked().line.productName,
        from: this.codeOf(moved.locationId),
      });
    } else if (this.facade.error() !== null) {
      // No error is a failure an interceptor said in words already, which is not said again.
      this.feedback.failure('inventory.plan.move.undo_failed', {
        product: this.asked().line.productName,
      });
    }
  }

  /**
   * What this tab just changed never comes back to it as a live change: the panel, each place's count and the
   * search's lights are read again here.
   */
  private async readAgain(companyId: string): Promise<void> {
    await Promise.all([
      this.facade.reloadContents(companyId),
      this.facade.reloadHoldings(companyId),
      this.facade.reloadWhereabouts(companyId),
    ]);
  }

  private codeOf(locationId: string): string {
    return this.facade.locations().find((location) => location.id === locationId)?.code ?? '';
  }
}
