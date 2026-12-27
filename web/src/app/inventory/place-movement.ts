// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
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
import { saidOfTheOneLeft } from '../shared/feedback/undone-elsewhere';
import { ReadFailed } from '../shared/feedback/read-failed';
import { LatestRequest } from '../shared/feedback/request-state';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RefusalLine } from '../shared/documents/refusal-line';
import { DescriptorForm } from '../shared/form/descriptor-form';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { unsavedChanges } from '../shared/form/dirty-count';
import type { DescriptorFormGroup } from '../shared/form/form-builder';
import type { FormValues } from '../shared/form/form-types';
import type { PickSearch } from '../shared/form/pick-field';
import { keptForm } from '../shared/form/kept/kept-form';
import { InventoryFacade } from './inventory-facade';
import { locationLabels, movementForm, movementInput, movementValues } from './inventory-forms';
import { countEffect } from './count-sheet';
import { CountEffectNote } from './count-effect-note';
import { startWith } from 'rxjs';
import type {
  CostOnReceive,
  CountContext,
  StockLevelRow,
  StockMovementInput,
  StockProductOption,
} from './inventory-types';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';
import { FormatFacade } from '../shared/i18n/format-facade';
import type { NotRead } from '../shared/errors/unknown-refusal';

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
 * from where, and for a move how much; the plan says where to. Each is a start a person may change, the product
 * included, which the form then follows as the Stock page's does. A move done here is undone by a counter-movement,
 * offered on its toast; nothing is erased.
 */
@Component({
  selector: 'app-place-movement',
  imports: [
    MatButtonModule,
    MatIconModule,
    TranslatePipe,
    DescriptorForm,
    ReadFailed,
    CountEffectNote,
  ],
  templateUrl: './place-movement.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PlaceMovement implements OnInit {
  private readonly facade = inject(InventoryFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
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

  /** The read of the line's product, which the form opens on; `gone`: deleted or merged away since the line was drawn. */
  protected readonly lineRead = signal<'reading' | 'read' | 'gone' | NotRead>('reading');
  /** Why the line's product could not be read; null while it is, or was. */
  protected readonly lineFailure = computed(() => {
    const read = this.lineRead();
    return typeof read === 'string' ? null : read.failure;
  });
  /** The product the form names as the picker answers it, the line's to start with: a tracked one's form asks its lot. */
  private readonly product = signal<StockProductOption | null>(null);
  protected readonly decimals = computed(
    () => this.product()?.unitDecimals ?? this.asked().line.unitDecimals,
  );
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
  protected readonly searchProducts: PickSearch = async (words) => {
    const found = await this.facade.pickProducts(this.companyId(), { words });
    if (found === null) return null;
    for (const product of found) this.known.set(product.id, product);
    return found.map((product) => ({
      id: product.id,
      code: product.reference,
      name: product.name,
    }));
  };

  /** What the company leaves to a receipt's cost, once asked, or why it could not be read. */
  private readonly costChoice = signal<{ readonly mode: CostOnReceive } | NotRead | null>(null);
  private readonly costMode = computed(() => {
    const choice = this.costChoice();
    return choice !== null && 'mode' in choice ? choice.mode : null;
  });
  protected readonly costFailure = computed(() => {
    const choice = this.costChoice();
    return choice !== null && 'failure' in choice ? choice.failure : null;
  });
  private readonly asksCost = computed(
    () => this.asked().operation === 'receive' && this.auth.hasPermission('product.cost.read'),
  );

  protected readonly descriptor = computed(() =>
    this.lineRead() === 'read'
      ? movementForm(
          this.asked().operation,
          this.facade.locations(),
          this.product()?.tracking ?? 'none',
          // As on the Stock page: left out, the receipt would wait for a cost the person had at hand.
          this.asksCost(),
          this.costMode(),
        )
      : null,
  );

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
      this.companyId();
      this.asked();
      untracked(() => void this.readProduct());
    });
    // What the form names once another product is chosen on it: its lot, its unit, what it holds, never the line's.
    effect((onCleanup) => {
      const form = this.form();
      const subscription = form?.get('productId')?.valueChanges.subscribe((productId) => {
        this.choose(
          form,
          typeof productId === 'string' ? (this.known.get(productId) ?? null) : null,
        );
      });
      onCleanup(() => subscription?.unsubscribe());
    });
    effect(() => {
      this.companyId();
      this.counted();
      untracked(() => void this.readCountContext());
    });
    effect(() => {
      this.companyId();
      this.asked();
      const asks = this.asksCost();
      untracked(() => {
        this.costChoice.set(null);
        if (asks) void this.readCostChoice();
      });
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
  /** What the API says of the product counted, read when a count is asked; null otherwise. */
  private readonly countContext = signal<CountContext | null>(null);
  protected readonly placeNames = computed<ReadonlyMap<string, string>>(() =>
    locationLabels(this.facade.locations()),
  );
  /** What recording the count would change, said under the form as on the Stock page. */
  protected readonly countNote = computed(() => {
    const context = this.countContext();
    const product = this.product();
    const typed = this.typed();
    // What was read of the product chosen before is never said of this one.
    if (this.asked().operation !== 'count' || context?.productId !== product?.id) return null;
    if (context === null || product === null) return null;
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

  /** The product counted; null for any other movement, and while none is chosen. */
  private readonly counted = computed(() =>
    this.asked().operation === 'count' ? (this.product()?.id ?? null) : null,
  );
  private readonly contextRequests = new LatestRequest();

  private async readCountContext(): Promise<void> {
    const current = this.contextRequests.next();
    const productId = this.counted();
    if (productId === null) {
      this.countContext.set(null);
      return;
    }
    const [context] = await this.facade.countContexts(this.companyId(), [productId]);
    if (current()) this.countContext.set(context ?? null);
  }

  /** Reads the line's product, as on opening: also what « Réessayer » does once that read failed. */
  protected async readProduct(): Promise<void> {
    const asked = this.asked();
    this.facade.clearError();
    this.lineRead.set('reading');
    this.product.set(null);
    const answer = await this.facade.productNamed(this.companyId(), asked.line.productId);
    if (this.asked() !== asked) return;
    const product = 'failure' in answer ? null : answer.product;
    if (product === null) {
      this.lineRead.set('failure' in answer ? answer : 'gone');
      return;
    }
    this.known.set(product.id, product);
    this.product.set(product);
    this.lineRead.set('read');
  }

  /** The mode is the company's, whatever the product: asked once for the receipt, and again on « Réessayer ». */
  protected async readCostChoice(): Promise<void> {
    const asked = this.asked();
    const cost = await this.facade.receiptCost(this.companyId(), asked.line.productId, '1', '0');
    if (this.asked() === asked) this.costChoice.set(cost);
  }

  /**
   * Another product on the form: what the line proposed gives way, its lot and all it holds being its own product's,
   * and is proposed again when that one is chosen back. What a person typed stays, but for the quantity of a serial
   * number, which is one piece.
   */
  private choose(form: DescriptorFormGroup, product: StockProductOption | null): void {
    this.product.set(product);
    // The form follows its descriptor when read: the lot's field is there, or gone, before anything is put in it.
    this.form();
    const proposed = this.startingValues(this.asked());
    for (const id of ['lotCode', 'quantity']) {
      const control = form.get(id);
      const onePiece = id === 'quantity' && product?.tracking === 'serial';
      if (!control || (control.dirty && !onePiece)) continue;
      control.setValue(proposed[id] ?? '');
      control.markAsPristine();
    }
  }

  ngOnInit(): void {
    // What a count changes is said from the stock as it stands, which a sale or a move elsewhere changes meanwhile.
    this.live.reloadOn(
      ['stock', 'delivery_note', 'invoice'],
      () => this.readCountContext(),
      this.destroyRef,
    );
    this.inputsSet.set(true);
  }

  private startingValues({ operation, line }: MovementAsked): FormValues {
    const product = this.product();
    const lines = product?.id === line.productId;
    return {
      ...movementValues(this.facade.locations()),
      productId: line.productId,
      locationId: line.locationId,
      toLocationId: this.destination() ?? '',
      // The line is that lot when it is moved or counted; a delivery is a lot of its own, typed by the person.
      lotCode: operation !== 'receive' && lines ? (line.lotCode ?? '') : '',
      quantity:
        operation === 'move' && lines
          ? quantityOf(line.quantity, line.unitDecimals)
          : // One serial number is one piece: its quantity is not typed, so it is there from the start.
            product?.tracking === 'serial'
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
    const product = this.product()?.name ?? line.productName;
    if (!(await this.facade.record(companyId, movement))) {
      // Each field the API refused said on that field; the line above the form says what none of them took.
      const refusals = this.facade.refusals();
      this.refusalLine.placed(refusals, this.editor()?.showRefused(refusals) ?? refusals);
      return;
    }
    // Every panel showing what moved, this place's own contents included, hears this tab's change and reads again.
    if (operation === 'move') {
      this.feedback.success(
        'inventory.plan.move.moved',
        {
          quantity: this.format.quantity(movement.quantity),
          product,
          from: this.codeOf(movement.locationId),
          to: this.codeOf(movement.toLocationId ?? ''),
        },
        {
          key: 'inventory.plan.move.undo',
          run: () => void this.putBack(companyId, movement, product),
        },
      );
    } else {
      this.feedback.success('inventory.stock.recorded');
    }
    this.closed.emit();
  }

  /** The counter-movement: the same goods, the same lot, back where they were. */
  private async putBack(
    companyId: string,
    moved: StockMovementInput,
    product: string,
  ): Promise<void> {
    const back: StockMovementInput = {
      ...moved,
      locationId: moved.toLocationId ?? '',
      toLocationId: moved.locationId,
    };
    if (await this.facade.record(companyId, back)) {
      this.feedback.success('inventory.plan.move.undone', {
        product,
        from: this.codeOf(moved.locationId),
      });
      return;
    }
    // No error is a failure an interceptor said in words already, which is not said again.
    const error = this.facade.error();
    if (error === 'network' || (error !== null && typeof error !== 'string')) {
      // No answer, or one that names no reason, says nothing of where the goods are.
      saidOfTheOneLeft(this.feedback, 'inventory.errors', this.facade);
    } else if (error !== null) {
      // The toast says it: left on the facade, whichever stock page is open by now would say it as its own.
      this.facade.clearError();
      this.feedback.failure('inventory.plan.move.undo_failed', { product });
    }
  }

  private codeOf(locationId: string): string {
    return this.facade.locations().find((location) => location.id === locationId)?.code ?? '';
  }
}
