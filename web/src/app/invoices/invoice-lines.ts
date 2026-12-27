// SPDX-License-Identifier: AGPL-3.0-or-later

import { NgTemplateOutlet } from '@angular/common';
import { everyTax, everyUnit } from '../shared/documents/retired-choices';
import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  ElementRef,
  inject,
  Injector,
  input,
  signal,
  untracked,
} from '@angular/core';
import { ReactiveFormsModule } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCheckboxModule } from '@angular/material/checkbox';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { CustomerNamed } from '../shared/documents/document-customer';
import { atScale } from '../shared/i18n/format';
import { AmountPipe } from '../shared/i18n/format-pipes';
import { FormatFacade } from '../shared/i18n/format-facade';
import { type IssuedLine, IssuedLines, type LineNote } from '../shared/ui/issued-lines';
import {
  applyProduct,
  countsAlreadyOut,
  dropRefusedLineTaxes,
  givesDiscountBack,
  leftBefore,
  mayComeBack,
  type LineControls,
  type LineGroup,
  lineDiscount,
  lineGroup,
  type LinesArray,
  lineStock,
  type OnHand,
  namesALot,
  offeredLineTaxes,
  pickedProduct,
  quantityLeaving,
  savedNetOf,
  sourceLeftOf,
} from './invoice-forms';
import type {
  CustomerOption,
  InvoiceOptions,
  ProductOption,
  TaxFamily,
  TaxOption,
} from './invoices-types';
import { Label } from '../shared/a11y/label';
import { DecimalInput } from '../shared/form/decimal-input';
import { lengthSaidOf } from '../shared/form/length-said';
import { SaidOf } from '../shared/form/refused/said-of';
import { RefusedField } from '../shared/form/refused-field';
import { PickField, type PickOption, type PickSearch } from '../shared/form/pick-field';
import { Select, type SelectOption } from '../shared/form/select';
import { ProductScans } from '../products/scan/product-scans';
import { InventoryFacade } from '../inventory/inventory-facade';
import { LineCatalogue } from './line-catalogue';
import { figuresByLine, type LineFigures } from '../shared/documents/document-figures';
import { LineFiguresView } from '../shared/documents/line-figures';
import { productPhotoUrl } from '../products/photos/product-photo-url';
import type { FieldRefusal } from '../shared/form/field-refusals';
import type { FieldError } from '../shared/form/form-builder';
import { LineRefusals, refusedOn } from '../shared/documents/line-refusals';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { refusalKey } from '../shared/errors/unknown-refusal';
import { LiveChanges } from '../shared/realtime/live-changes';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';

type CheckedField = keyof Omit<
  LineControls,
  | 'productId'
  | 'productReference'
  | 'productName'
  | 'productTracking'
  | 'taxComponentIds'
  | 'sourceDeliveryNoteLineId'
  | 'creditedLineId'
  | 'leftWithLineId'
  | 'alreadyOut'
  | 'discountKind'
>;

/**
 * A document's lines, edited in place: a product fills a line's description, unit, price and default taxes, a new
 * line takes the customer's discount, and every value stays editable. Each line tax the customer may be charged is a
 * box; a tax already on a line stays offered, so it can be taken off. A line drafted from a delivery note says so.
 * The API works the figures out when the document is saved. A quote's screen uses it too, providing its own
 * `LineCatalogue` and asking no lot.
 *
 * Kept apart from the delivery notes' lines on purpose: an invoice line adds a discount and where it came from, and a
 * shared document lines component is recorded for the architecture pass (docs/SPEC.md § 8 row 43).
 */
@Component({
  selector: 'app-invoice-lines',
  imports: [
    ReactiveFormsModule,
    MatButtonModule,
    MatCheckboxModule,
    MatFormFieldModule,
    MatInputModule,
    Select,
    TranslatePipe,
    DecimalInput,
    PickField,
    RefusedField,
    SaidOf,
    NgTemplateOutlet,
    AmountPipe,
    IssuedLines,
    LineFiguresView,
    Label,
  ],
  templateUrl: './invoice-lines.html',
  styleUrl: './invoice-lines.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class InvoiceLines {
  private readonly facade = inject(LineCatalogue);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly injector = inject(Injector);
  private readonly scans = inject(ProductScans);
  private readonly inventory = inject(InventoryFacade);
  private readonly translate = inject(TranslateService);
  private readonly format = inject(FormatFacade);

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
  readonly options = input.required<InvoiceOptions>();
  readonly customer = input<CustomerOption | null>(null);
  /** Whom the saved document names, whose row is read after it: showing it is nobody's choice. */
  readonly savedCustomerId = input<string | null>(null);
  /** Whether the company has price lists on: a line then starts from the price of the customer's list. */
  readonly priceLists = input(false);
  readonly readOnly = input(false);
  private readonly taxChoices = new Map<string, SelectOption[]>();
  /** The same function while a line charges the same taxes, so the figures are not handed a new input at every check. */
  private readonly taxNamers = new Map<string, (code: string) => string | null>();
  /** Whether the document is a credit note, whose lines may say their goods came back to stock. */
  readonly returnable = input(false);
  /** Whether a line names the lot or serial it sells: a document that hands goods over does, a quote does not. */
  readonly lots = input(true);
  /**
   * Whether each line says what is on hand of its product and what the document leaves: for a document that takes goods
   * out or will, read by somebody who may read stock, while the company keeps stock.
   */
  readonly stock = input(false);
  /** The establishment the document is made at, whose shelves the stock is read from; null for the main one. */
  readonly establishmentId = input<string | null>(null);
  /** Each line's net as last saved, by position, for a document read rather than edited. */
  readonly nets = input<readonly string[]>([]);
  /**
   * Each line's figures as the document stands typed, by position, or null where none are known yet; they take the
   * saved net's place.
   */
  readonly figures = input<readonly (LineFigures | null)[] | null>(null);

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
  private readonly excluded = computed<readonly TaxFamily[]>(
    () => this.customer()?.excludedFamilies ?? [],
  );
  private readonly offered = computed(
    () => new Set(offeredLineTaxes(this.options(), this.excluded()).map((tax) => tax.id)),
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
    return lineStock(this.lines(), this.onHand());
  });

  /** The lines as an issued invoice reads them: values, never fields drawn disabled. */
  protected readonly issued = computed<IssuedLine[]>(() => {
    this.revision();
    const units = new Map(everyUnit(this.options()).map((unit) => [unit.id, unit]));
    const taxes = new Map(everyTax(this.options()).map((tax) => [tax.id, tax.name]));
    return this.lines().controls.map((line, index) => {
      const value = line.getRawValue();
      const unit = units.get(value.unitId);
      const notes: LineNote[] = [];
      if (value.sourceDeliveryNoteLineId !== '')
        notes.push({ key: 'invoices.lines.from_delivery_note' });
      if (this.returnable() && value.returned) notes.push({ key: 'invoices.lines.returned' });
      const out = countsAlreadyOut(line) ? this.alreadyOutOf(line) : null;
      if (out !== null) notes.push(out);
      const givesBack = value.deductsInvoiceId !== '';
      if (givesBack) notes.push({ key: 'invoices.lines.gives_back' });
      return {
        description: value.description,
        reference: value.productId === '' ? null : value.productReference,
        lot: value.lotCode === '' ? null : value.lotCode,
        notes,
        // Billed back: minus one at the deposit's price, as Factur-X writes it.
        quantity: givesBack ? `-${value.quantity}` : value.quantity,
        quantityScale: unit?.decimals ?? null,
        unit: unit?.name ?? '',
        unitPrice: value.unitPriceNet,
        ...lineDiscount(value),
        taxes: value.taxComponentIds
          .map((id) => taxes.get(id) ?? '')
          .filter((name) => name !== '')
          .join(', '),
        net: this.nets()[index] ?? null,
      };
    });
  });

  constructor() {
    // Another customer may pay another price: the lines picked on this screen start again from their lists. One a
    // person named may refuse a tax they carry, which comes off.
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
            if (named) dropRefusedLineTaxes(line, this.options(), this.excluded());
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

  /** A line of a product tracked by lot or serial asks which one it sells. */
  protected namesALot(line: LineGroup): boolean {
    this.revision();
    return this.lots() && namesALot(line);
  }

  protected groups(): LineGroup[] {
    this.revision();
    return this.lines().controls;
  }

  protected unitOptionsOf(line: LineGroup): SelectOption[] {
    this.revision();
    return this.heldUnitOptions().get(line.controls.unitId.value) ?? this.unitOptions();
  }

  protected taxesOf(line: LineGroup): TaxOption[] {
    this.revision();
    const offered = this.offered();
    const charged = line.controls.taxComponentIds.value;
    return everyTax(this.options()).filter(
      (tax) => tax.kind === 'percentage_line' && (offered.has(tax.id) || charged.includes(tax.id)),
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

  /** A line giving a deposit invoice back: the API writes it from the deposit, so it is shown, never edited. */
  protected givesBack(line: LineGroup): boolean {
    this.revision();
    return line.controls.deductsInvoiceId.value !== '';
  }

  /** A line's taxes, named, for a line shown rather than edited. */
  protected taxNamesOf(line: LineGroup): string {
    this.revision();
    const names = new Map(everyTax(this.options()).map((tax) => [tax.id, tax.name]));
    return line.controls.taxComponentIds.value
      .map((id) => names.get(id) ?? '')
      .filter((name) => name !== '')
      .join(', ');
  }

  protected fromDeliveryNote(line: LineGroup): boolean {
    this.revision();
    return line.controls.sourceDeliveryNoteLineId.value !== '';
  }

  /**
   * What a line taken from a delivery note may still invoice, shown under its quantity, which it caps; the quantity's
   * error takes its place. One condition, since a hint nested in a second block is not projected under the field.
   */
  protected leftOf(line: LineGroup): string | null {
    this.revision();
    const left = sourceLeftOf(line);
    return left === null || this.readOnly() || this.errorOf(line, 'quantity') !== null
      ? null
      : this.format.quantity(left);
  }

  protected readonly figuresOf = figuresByLine(this.figures, this.lines);

  /** How a line's figures name its taxes: by the names of the taxes the line charges, found by their code. */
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

  protected netOf(line: LineGroup): string | null {
    this.revision();
    return line.pristine ? savedNetOf(line) : null;
  }

  /**
   * What is said under a line's field: what the API refused it for, first, since it is the latest word on the line,
   * else what the form itself finds wrong once the field was left.
   */
  protected errorOf(line: LineGroup, field: CheckedField): FieldError | null {
    this.revision();
    const control = line.controls[field];
    // Per unit, what is sent and refused is the line's amount worked out from it, said under the field typed.
    const sent = field === 'discountUnitAmount' ? line.controls.discountAmount : null;
    const refused = refusedOn(control) ?? (sent === null ? null : refusedOn(sent));
    if (refused !== null) return refused;
    // A value too long is said at once, the paste kept whole, so the person sees why before leaving the field.
    const tooLong = lengthSaidOf(control);
    if (tooLong !== null) return tooLong;
    if (!control.touched || control.disabled) return null;
    if (field === 'quantity' && control.valid && line.hasError('aboveSource')) {
      return { key: 'invoices.lines.errors.quantity_above_source', params: {} };
    }
    if (
      (field === 'discountAmount' || field === 'discountUnitAmount') &&
      control.valid &&
      sent?.invalid !== true &&
      line.hasError('discountAboveLine')
    ) {
      return { key: 'invoices.lines.errors.discount_above_line', params: {} };
    }
    const invalid =
      control.invalid ||
      sent?.invalid === true ||
      (field === 'quantity' && line.hasError('quantityDecimals'));
    return invalid ? refusalKey('invoices.lines.errors', field) : null;
  }

  /** Whether a field is wrong for what its line holds beside it, its own value being right: the save's cursor goes there. */
  protected wrongBeside(
    line: LineGroup,
    field: 'quantity' | 'discountAmount' | 'discountUnitAmount',
  ): boolean {
    this.revision();
    if (field === 'quantity')
      return line.hasError('aboveSource') || line.hasError('quantityDecimals');
    return (
      line.hasError('discountAboveLine') ||
      (field === 'discountUnitAmount' && line.controls.discountAmount.invalid)
    );
  }

  /** What the API refused a line's product or taxes for, which the form never checks itself. */
  protected refusedAt(line: LineGroup, field: 'productId' | 'taxComponentIds'): FieldError | null {
    this.revision();
    return refusedOn(line.controls[field]);
  }

  /**
   * Says each refusal of a line under its field and hands back the rest, the document's own; held until the next
   * change to the lines or the customer.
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
    if (this.givesBack(line)) return false;
    switch (field) {
      case 'productId':
      case 'description':
      case 'quantity':
      case 'unitId':
      case 'unitPriceNet':
        return true;
      case 'lotCode':
        return this.namesALot(line);
      case 'returned':
        return this.mayComeBack(line);
      case 'taxComponentIds':
        return this.taxesOf(line).length > 0;
      case 'discountAmount':
        return this.byAmount(line);
      default:
        return field === this.discountField(line);
    }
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

  /** Whether the line is discounted by an amount, off the line or off each unit, rather than a rate. */
  protected byAmount(line: LineGroup): boolean {
    this.revision();
    return line.controls.discountKind.value !== 'rate';
  }

  /** Whether the line's discount is typed for each unit, the line's amount worked out from it. */
  protected perUnit(line: LineGroup): boolean {
    this.revision();
    return line.controls.discountKind.value === 'unit_amount';
  }

  /** The field the line's discount is typed in, under which what is wrong with it is said. */
  protected discountField(line: LineGroup): CheckedField {
    this.revision();
    const kind = line.controls.discountKind.value;
    return kind === 'rate'
      ? 'discountRate'
      : kind === 'amount'
        ? 'discountAmount'
        : 'discountUnitAmount';
  }

  /**
   * The label of a discount amount off the whole line: said as the line's where the company types per unit, so a line
   * read for the whole line beside lines typed per unit is never taken for one of them.
   */
  protected lineAmountLabel(): string {
    return this.options().lineDiscountAmountEntry === 'per_unit'
      ? 'invoices.lines.discount_in_line_amount'
      : 'invoices.lines.discount_in_amount';
  }

  protected readonly givesDiscountBack = givesDiscountBack;

  /**
   * Discounts the line the other way, by a rate or by an amount, typed as the company types it; what was typed the first
   * way goes, since 10 % is not 10 dinars. The pressed button belongs to the field it replaces, so the new field takes the focus, named by its unit.
   */
  protected switchDiscount(line: LineGroup, index: number): void {
    const kind = line.controls.discountKind;
    const amount = this.options().lineDiscountAmountEntry === 'per_unit' ? 'unit_amount' : 'amount';
    kind.setValue(kind.value === 'rate' ? amount : 'rate');
    kind.markAsDirty();
    afterNextRender(
      () =>
        this.host
          .querySelector<HTMLInputElement>(`[data-testid="line-${index}-discount"]`)
          ?.focus(),
      { injector: this.injector },
    );
  }

  protected add(): void {
    this.lines().push(lineGroup(null, this.options(), this.customer()));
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
    this.facade.productSelector,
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
    applyProduct(line, product, this.options(), this.excluded());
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

  /**
   * What a line whose goods left before it is told: how much issuing takes out again, by whether it counts them out and
   * how much of them is. Null for any other line, and for one nothing is left to count on that does not claim it.
   */
  protected alreadyOutOf(line: LineGroup): LineNote | null {
    this.revision();
    const left = leftBefore(line);
    if (left === null) return null;
    const none = left.stillOut === '0';
    const params = {
      number: left.invoice ?? '',
      quantity: this.counted(left.stillOut, line.controls.unitId.value),
    };
    if (!line.controls.alreadyOut.value)
      return none ? null : { key: 'invoices.lines.already_out_again', params };
    if (none) return { key: 'invoices.lines.already_out_none', params };
    return quantityLeaving(line) === '0'
      ? { key: 'invoices.lines.already_out_whole', params }
      : { key: 'invoices.lines.already_out_part', params };
  }

  /** Whether the line may say its goods come back to stock. */
  protected mayComeBack(line: LineGroup): boolean {
    this.revision();
    return this.returnable() && mayComeBack(line);
  }

  /** Whether the line may say its goods are already out, whatever it says now. */
  protected leftBefore(line: LineGroup): boolean {
    this.revision();
    return leftBefore(line) !== null;
  }

  private counted(quantity: string, unitId: string): string {
    const { scale, name } = this.stockUnit(unitId);
    return `${this.format.amount(quantity, scale)} ${name}`;
  }

  protected toggleAlreadyOut(line: LineGroup, checked: boolean): void {
    line.controls.alreadyOut.setValue(checked);
    line.controls.alreadyOut.markAsDirty();
  }
}
