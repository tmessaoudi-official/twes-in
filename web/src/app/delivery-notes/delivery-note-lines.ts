// SPDX-License-Identifier: AGPL-3.0-or-later

import { everyTax, everyUnit } from '../shared/documents/retired-choices';
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  input,
  signal,
  untracked,
} from '@angular/core';
import { ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import {
  applyProduct,
  dropRefusedTaxes,
  type LineControls,
  type LineGroup,
  lineGroup,
  type LinesArray,
  lineStock,
  namesALot,
  offeredTaxes,
  pickedProduct,
} from './delivery-note-forms';
import { CustomerNamed } from '../shared/documents/document-customer';
import { atScale } from '../shared/i18n/format';
import { AmountPipe } from '../shared/i18n/format-pipes';
import type {
  CustomerOption,
  DeliveryNoteLine,
  DeliveryNoteOptions,
  LineTaxOption,
  ProductOption,
  TaxFamily,
} from './delivery-notes-types';
import { DecimalInput } from '../shared/form/decimal-input';
import { lengthSaidOf } from '../shared/form/length-said';
import { SaidOf } from '../shared/form/refused/said-of';
import { RefusedField } from '../shared/form/refused-field';
import { PickField, type PickOption, type PickSearch } from '../shared/form/pick-field';
import { Select, type SelectOption } from '../shared/form/select';
import { type IssuedLine, IssuedLines } from '../shared/ui/issued-lines';
import { LineSubstitutes } from './delivery-note-line-substitutes';
import { ProductScans } from '../products/scan/product-scans';
import { DeliveryNotesFacade } from './delivery-notes-facade';
import { productPhotoUrl } from '../products/photos/product-photo-url';
import { InventoryFacade } from '../inventory/inventory-facade';
import type { OnHand } from '../shared/documents/line-stock';
import { figuresByLine, type LineFigures } from '../shared/documents/document-figures';
import { LineFiguresView } from '../shared/documents/line-figures';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { FieldError } from '../shared/form/form-builder';
import { LineRefusals, refusedOn } from '../shared/documents/line-refusals';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { LiveChanges } from '../shared/realtime/live-changes';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';

type CheckedField = keyof Omit<
  LineControls,
  'productId' | 'productReference' | 'productName' | 'productTracking' | 'taxComponentIds'
>;

/**
 * A note's lines, edited in place: a product fills a line's description, unit, price and default taxes, and every
 * value stays editable. Each tax the customer may be charged is a box; a tax already on a line stays offered, so it
 * can be taken off. Each line's figures are the API's, worked out as the note is typed (row 224), and shown folded.
 */
@Component({
  selector: 'app-delivery-note-lines',
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatInputModule,
    Select,
    TranslatePipe,
    DecimalInput,
    PickField,
    RefusedField,
    SaidOf,
    LineSubstitutes,
    IssuedLines,
    LineFiguresView,
    AmountPipe,
  ],
  templateUrl: './delivery-note-lines.html',
  styleUrl: './delivery-note-lines.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DeliveryNoteLines {
  private readonly facade = inject(DeliveryNotesFacade);
  private readonly scans = inject(ProductScans);
  private readonly inventory = inject(InventoryFacade);
  private readonly translate = inject(TranslateService);

  readonly lines = input.required<LinesArray>();
  /** Whose company's catalogue the pickers ask; a line is never offered another company's products. */
  readonly companyId = input.required<string>();
  protected readonly unitOptions = computed(() =>
    this.options().units.map((unit) => ({ value: unit.id, label: unit.name })),
  );
  /** Today's units with one switched off since, for the line that counts in it: the array is kept, as the taxes' are. */
  private readonly heldUnitOptions = computed(
    () =>
      new Map(
        this.options().retiredUnits.map((unit) => [
          unit.id,
          [...this.unitOptions(), { value: unit.id, label: unit.name }],
        ]),
      ),
  );
  readonly options = input.required<DeliveryNoteOptions>();
  readonly excludedFamilies = input<readonly TaxFamily[]>([]);
  readonly readOnly = input(false);
  private readonly taxChoices = new Map<string, SelectOption[]>();
  /** Whose note it is: their price lists decide what a line starts at. */
  readonly customer = input<CustomerOption | null>(null);
  /** Whom the saved document names, whose row is read after it: showing it is nobody's choice. */
  readonly savedCustomerId = input<string | null>(null);
  readonly priceLists = input(false);
  /**
   * Whether each line says what is on hand of its product and what the note leaves: for whoever may read stock, while
   * the company keeps stock.
   */
  readonly stock = input(false);
  /** The establishment the note is made at, whose shelves the stock is read from; null for the main one. */
  readonly establishmentId = input<string | null>(null);
  /** The note's lines as the API last read them, by position: the discount each takes is no field of the note's own. */
  readonly saved = input<readonly DeliveryNoteLine[]>([]);
  /** Each line's figures as the note stands typed, by position, or null where none could be worked out yet. */
  readonly figures = input<readonly (LineFigures | null)[] | null>(null);
  /** A tax's name by its code, for the taxes a line charges, kept while they stay the same so a fold stays open. */
  private readonly taxNamers = new Map<string, (code: string) => string | null>();

  /** Bumped on every value, status or touched change, so an OnPush template re-reads the lines. */
  private readonly revision = signal(0);
  /** Every product the pickers have answered, so what is chosen on a line can be found again from its id. */
  private readonly known = new Map<string, ProductOption>();
  /** The price list that set each line's price, with the price it set. */
  private readonly listed = new WeakMap<LineGroup, { name: string; price: string }>();
  /** The price a line held when its list could not be asked, while it still holds it. */
  private readonly unchecked = new WeakMap<LineGroup, string>();
  /** The latest question asked for each line: an earlier quantity's answer arriving late is dropped. */
  private readonly asked = new WeakMap<LineGroup, number>();
  private asking = 0;
  private readonly offered = computed(
    () => new Set(offeredTaxes(this.options(), this.excludedFamilies()).map((tax) => tax.id)),
  );
  /** What the establishment holds of the lines' products whose stock is kept, by product. */
  private readonly onHand = signal<ReadonlyMap<string, OnHand>>(new Map());
  private stockRequest = 0;
  /** What to ask of stock: the company, the establishment and the products named, each once, in a stable order. */
  private readonly stockAsked = computed(
    () => {
      this.revision();
      if (!this.stock() || this.readOnly() || this.companyId() === '') return null;
      const products = [
        ...new Set(this.lines().controls.map((line) => line.controls.productId.value)),
      ]
        .filter((id) => id !== '')
        .sort();
      return { companyId: this.companyId(), establishmentId: this.establishmentId(), products };
    },
    { equal: (a, b) => JSON.stringify(a) === JSON.stringify(b) },
  );
  protected readonly stocks = computed(() => {
    this.revision();
    return this.stockAsked() === null ? [] : lineStock(this.lines(), this.onHand());
  });
  /** The lines as a validated note reads them: values, never fields drawn disabled. */
  protected readonly issued = computed<IssuedLine[]>(() => {
    this.revision();
    const units = new Map(everyUnit(this.options()).map((unit) => [unit.id, unit]));
    const taxes = new Map(everyTax(this.options()).map((tax) => [tax.id, tax.name]));
    return this.lines().controls.map((line, i) => {
      const value = line.getRawValue();
      const saved = this.saved()[i];
      const unit = units.get(value.unitId);
      return {
        description: value.description,
        reference: value.productId === '' ? null : value.productReference,
        lot: value.lotCode === '' ? null : value.lotCode,
        notes: [],
        quantity: value.quantity,
        quantityScale: unit?.decimals ?? null,
        unit: unit?.name ?? '',
        unitPrice: value.unitPriceNet,
        discountRate: saved?.discountRate ?? null,
        discountAmount: saved?.discountAmount ?? null,
        taxes: value.taxComponentIds
          .map((id) => taxes.get(id) ?? '')
          .filter((name) => name !== '')
          .join(', '),
        net: null,
      };
    });
  });

  constructor() {
    // Another customer may pay another price, and its regime may refuse a tax a line carries: the lines picked on this
    // screen start again from their lists, and lose what the regime of one a person named refuses, as an invoice's do.
    const onScreen = new CustomerNamed();
    effect(() => {
      const { another, named } = onScreen.read({
        id: this.customer()?.id ?? null,
        savedId: this.savedCustomerId(),
        lines: this.lines(),
        readOnly: this.readOnly(),
      });
      if (another) {
        untracked(() =>
          this.lines().controls.forEach((line) => {
            if (named) dropRefusedTaxes(line, this.options(), this.excludedFamilies());
            void this.reprice(line);
          }),
        );
        untracked(() => this.refusals.clear());
      }
    });
    effect(() => {
      const asked = this.stockAsked();
      untracked(() => void this.readStock(asked));
    });
    // What is on hand moves as other notes, invoices and counts are recorded, here or by anyone else: the figures
    // under the lines are read again, or a clerk validates on a stock another has taken since.
    inject(LiveChanges).reloadOn(
      ['stock', 'delivery_note', 'invoice'],
      () => this.readStock(untracked(() => this.stockAsked())),
      inject(DestroyRef),
    );
    effect((onCleanup) => {
      const subscription = this.lines().events.subscribe(() =>
        this.revision.update((revision) => revision + 1),
      );
      onCleanup(() => subscription.unsubscribe());
    });
  }

  /** A line of a product tracked by lot or serial asks which one it hands over. */
  protected namesALot(line: LineGroup): boolean {
    this.revision();
    return namesALot(line);
  }

  protected groups(): LineGroup[] {
    this.revision();
    return this.lines().controls;
  }

  protected unitOptionsOf(line: LineGroup): SelectOption[] {
    this.revision();
    return this.heldUnitOptions().get(line.controls.unitId.value) ?? this.unitOptions();
  }

  protected taxesOf(line: LineGroup): LineTaxOption[] {
    this.revision();
    const offered = this.offered();
    const charged = line.controls.taxComponentIds.value;
    return everyTax(this.options()).filter(
      (tax) => offered.has(tax.id) || charged.includes(tax.id),
    );
  }

  /**
   * What a line's taxes Select offers. The array is the same one while the offer is, so the Select is not handed a
   * new input at every check.
   */
  protected taxOptionsOf(line: LineGroup, index: number): SelectOption[] {
    const taxes = this.taxesOf(line);
    const key = `${index}|${taxes.map((tax) => `${tax.id}:${tax.name}`).join(',')}`;
    let options = this.taxChoices.get(key);
    if (options === undefined) {
      options = taxes.map((tax) => ({
        value: tax.id,
        label: tax.name,
        testId: `line-${index}-tax-${tax.code}`,
      }));
      this.taxChoices.set(key, options);
    }
    return options;
  }

  /**
   * What is said under a line's field: what the API refused it for, first, since it is the latest word on the line,
   * else what the form itself finds wrong once the field was left.
   */
  protected errorOf(line: LineGroup, field: CheckedField): FieldError | null {
    this.revision();
    const control = line.controls[field];
    const refused = refusedOn(control);
    if (refused !== null) return refused;
    // A value too long is said at once, the paste kept whole, so the person sees why before leaving the field.
    const tooLong = lengthSaidOf(control);
    if (tooLong !== null) return tooLong;
    if (!control.touched || control.disabled) return null;
    const invalid = control.invalid || (field === 'quantity' && line.hasError('quantityDecimals'));
    return invalid ? refusalKey('delivery_notes.lines.errors', field) : null;
  }

  /** What the API refused a line's product or taxes for, which the form never checks itself. */
  protected refusedAt(line: LineGroup, field: 'productId' | 'taxComponentIds'): FieldError | null {
    this.revision();
    return refusedOn(line.controls[field]);
  }

  /**
   * Says each refusal of a line under its field and hands back the rest, the note's own; held until the next change
   * to the lines or the customer.
   */
  showRefused(refusals: readonly FieldRefusal[]): readonly FieldRefusal[] {
    return this.refusals.show(refusals);
  }

  private readonly refusals = new LineRefusals(
    () => this.lines(),
    this.translate,
    inject(RefusalFigures),
    () => this.revision.update((revision) => revision + 1),
    (index, field) => this.shows(index, field),
  );

  /** Whether a line draws a field with its error beside it, as the template does. */
  private shows(index: number, field: string): boolean {
    const line = this.lines().at(index);
    switch (field) {
      case 'productId':
      case 'description':
      case 'quantity':
      case 'unitId':
      case 'unitPriceNet':
        return true;
      case 'lotCode':
        return this.namesALot(line);
      case 'taxComponentIds':
        return this.taxesOf(line).length > 0;
      default:
        return false;
    }
  }

  protected add(): void {
    this.lines().push(lineGroup(null, this.options(), this.excludedFamilies()));
  }

  protected remove(index: number): void {
    this.lines().removeAt(index);
  }

  /** What the picker shows on a line: the product it names, in the words the line itself carries. */
  protected productOf(line: LineGroup): PickOption | null {
    this.revision();
    return pickedProduct(line);
  }

  /** Why the product picker found nothing for words typed: what they match that it does not offer. */
  protected readonly explainProducts = inject(UnofferedProducts).explainer(
    () => this.companyId(),
    'delivery-note-options',
  );
  protected readonly searchProducts: PickSearch = async (words) => {
    const found = await this.facade.pickProducts(this.companyId(), { words });
    if (found === null) return null;
    for (const product of found) this.known.set(product.id, product);
    return found.map((product) => ({
      id: product.id,
      code: product.reference,
      name: product.name,
      picture:
        product.mainPhotoId === null
          ? null
          : productPhotoUrl(this.companyId(), product.id, product.mainPhotoId, 'small'),
    }));
  };

  /**
   * A pack scanned into the line enters the pieces it holds, priced for that many as when they are typed; a single
   * piece leaves the quantity as it is.
   */
  protected async scannedInto(line: LineGroup, code: string): Promise<void> {
    const productId = line.controls.productId.value;
    if (productId === '') return;
    const pieces = await this.scans.piecesPerScan(code, productId);
    if (pieces === null || line.controls.productId.value !== productId) return;
    line.controls.quantity.setValue(String(pieces));
    line.markAsDirty();
    void this.reprice(line);
  }

  protected chooseProduct(line: LineGroup, option: PickOption | null): void {
    const product = option === null ? null : (this.known.get(option.id) ?? null);
    applyProduct(line, product, this.options(), this.excludedFamilies());
    line.markAsDirty();
    this.listed.delete(line);
    void this.reprice(line);
  }

  /**
   * A scan put this product on the line, as a pick would: the line is priced from the customer's list for the quantity
   * the scans have reached, a price somebody typed on it staying theirs.
   */
  scanned(line: LineGroup, product: ProductOption): void {
    this.known.set(product.id, product);
    void this.reprice(line);
  }

  /** Whether the line's price is one its list could not be asked about, while it is still on the line. */
  protected priceUnchecked(line: LineGroup): boolean {
    this.revision();
    const held = this.unchecked.get(line);
    return held !== undefined && held === line.controls.unitPriceNet.value;
  }

  /** The price list that set a line's price, while the price on the line is still the one it set. */
  protected listOf(line: LineGroup): string | null {
    this.revision();
    const set = this.listed.get(line);
    return set !== undefined && set.price === line.controls.unitPriceNet.value ? set.name : null;
  }

  /**
   * Starts the line at the price the customer's list gives for its quantity. A price the person typed is theirs and
   * stays: only the shelf price, or the price a list set a moment ago, is replaced.
   */
  protected async reprice(line: LineGroup): Promise<void> {
    const productId = line.controls.productId.value;
    const product = this.known.get(productId);
    if (!this.priceLists() || product === undefined) return;
    const quantity = line.controls.quantity.value;
    const ask = ++this.asking;
    this.asked.set(line, ask);
    const resolved = await this.facade.productPrice(
      this.companyId(),
      productId,
      this.customer()?.id ?? null,
      quantity === '' ? '1' : quantity,
    );
    if (this.asked.get(line) !== ask || line.controls.productId.value !== productId) return;
    if (resolved === null) {
      // A wrong price on a fiscal document is the expensive failure: the line says its price was not checked.
      this.unchecked.set(line, line.controls.unitPriceNet.value);
      this.listed.delete(line);
      this.revision.update((revision) => revision + 1);
      return;
    }
    this.unchecked.delete(line);
    const scale = this.options().currencyScale;
    const current = line.controls.unitPriceNet.value;
    if (
      current !== atScale(product.unitPriceNet, scale) &&
      current !== this.listed.get(line)?.price
    )
      return;
    const next = atScale(resolved.unitPriceNet, scale);
    if (next !== current) {
      line.controls.unitPriceNet.setValue(next);
      line.markAsDirty();
    }
    if (resolved.priceListName === null) this.listed.delete(line);
    else this.listed.set(line, { name: resolved.priceListName, price: next });
    this.revision.update((revision) => revision + 1);
  }

  /** Puts a substitute on the line in place of its product, the quantity asked staying as it is. */
  protected async swapTo(line: LineGroup, productId: string): Promise<void> {
    const replaced = line.controls.productId.value;
    const product = (await this.facade.pickProducts(this.companyId(), { ids: [productId] }))?.[0];
    // Another product chosen on the line meanwhile is the person's later word.
    if (product === undefined || line.controls.productId.value !== replaced) return;
    this.known.set(product.id, product);
    this.chooseProduct(line, { id: product.id, code: product.reference, name: product.name });
  }

  /** How a quantity of stock counted in `unitId` is shown: at its unit's decimals, with its name. */
  protected stockUnit(unitId: string): { scale: number | null; name: string } {
    const unit = everyUnit(this.options()).find((each) => each.id === unitId);
    return { scale: unit?.decimals ?? null, name: unit?.name ?? '' };
  }

  protected short(left: string | null): boolean {
    return left !== null && left.startsWith('-');
  }

  /** Reads the stock again for what is asked; an answer to an earlier question is dropped. */
  private async readStock(
    asked: { companyId: string; establishmentId: string | null; products: string[] } | null,
  ): Promise<void> {
    const request = ++this.stockRequest;
    const rows =
      asked === null || asked.products.length === 0
        ? []
        : await this.inventory.onHand(asked.companyId, asked.establishmentId, asked.products);
    if (request !== this.stockRequest) return;
    this.onHand.set(
      new Map(rows.map((row) => [row.productId, { unitId: row.unitId, onHand: row.onHand }])),
    );
  }

  protected readonly figuresOf = figuresByLine(this.figures, this.lines);

  /** How a line's figures name its taxes: by the names of the taxes the line charges. */
  protected taxNamesFor(line: LineGroup): (code: string) => string | null {
    this.revision();
    const charged = new Set(line.controls.taxComponentIds.value);
    const pairs = everyTax(this.options())
      .filter((tax) => charged.has(tax.id))
      .map((tax): [string, string] => [tax.code, tax.name]);
    const key = JSON.stringify(pairs);
    let named = this.taxNamers.get(key);
    if (named === undefined) {
      const names = new Map(pairs);
      named = (code: string) => names.get(code) ?? null;
      this.taxNamers.set(key, named);
    }
    return named;
  }
}
