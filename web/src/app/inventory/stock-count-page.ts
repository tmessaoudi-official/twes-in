// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  ElementRef,
  inject,
  input,
  type OnInit,
  signal,
  untracked,
  viewChildren,
} from '@angular/core';
import { FormsModule, NgModel } from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatIconModule } from '@angular/material/icon';
import { MatInputModule } from '@angular/material/input';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { AuthFacade } from '../auth/auth-facade';
import { LOT_CODE_LENGTH } from '../products/products-types';
import { ProductScans } from '../products/scan/product-scans';
import { Label } from '../shared/a11y/label';
import { Feedback } from '../shared/feedback/feedback';
import { RefusalLine } from '../shared/documents/refusal-line';
import type { ReadFailure } from '../shared/errors/unknown-refusal';
import { ReadFailed } from '../shared/feedback/read-failed';
import { DecimalInput } from '../shared/form/decimal-input';
import type { FieldError } from '../shared/form/form-builder';
import { lengthSaid } from '../shared/form/length-said';
import { RefusalFigures } from '../shared/form/refusal-figures';
import { refusedError } from '../shared/form/refusal-words';
import { RefusedField } from '../shared/form/refused-field';
import { Select } from '../shared/form/select';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { SCAN_FAILED, type Scan, ScanBus, type ScanOutcome } from '../shared/scan/scan-bus';
import { PageTabs } from '../shared/ui/page-tabs';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { CountEffectNote } from './count-effect-note';
import type { CountContext, StockLocationRow } from './inventory-types';
import {
  askedLine,
  type CountLine,
  countEffect,
  countGroups,
  countInputs,
  countLine,
  locationScanned,
  PLACES_UNREAD,
  readyToRecord,
  repeatedLines,
} from './count-sheet';
import { InventoryFacade } from './inventory-facade';
import { locationLabels, QUANTITY_PATTERN } from './inventory-forms';
import { INVENTORY_TABS } from './inventory-nav';
import { typedText } from '../shared/form/typed-text';

/**
 * Count mode (docs/SPEC.md § 7, 2026-09-23 slice 8): walking the shelves with a scanner. The location counted is the
 * default one, or the one whose label's address opened the page, until a location's label — its address, or its
 * code — is scanned; every product scanned there is
 * tallied at it, the same product and lot counting on as a till does, and each line can be corrected by hand. A line
 * keeps the location it was scanned at, and the sheet is shown by location. Recording writes one count per line at its
 * own location, which sets what is on hand there to what was found; a line the API refused stays on the sheet with the
 * reason shown, and the others are gone, but for what was scanned or corrected meanwhile. Nothing is recorded of what
 * was not scanned.
 */
@Component({
  selector: 'app-stock-count-page',
  imports: [
    ReadFailed,
    FormsModule,
    MatButtonModule,
    MatFormFieldModule,
    MatIconModule,
    MatInputModule,
    Select,
    DecimalInput,
    RefusedField,
    Label,
    PageTabs,
    TranslatePipe,
    CountEffectNote,
  ],
  templateUrl: './stock-count-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class StockCountPage implements OnInit {
  private readonly facade = inject(InventoryFacade);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly productScans = inject(ProductScans);
  private readonly bus = inject(ScanBus);
  private readonly format = inject(FormatFacade);
  private readonly live = inject(LiveChanges);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly tabs = INVENTORY_TABS;

  /** The location a label's address named (`/stock/locations/:location`), counted from the start. */
  readonly location = input<string>();
  /** A product another screen asked to count there (`?product=`), « Sous zéro »: its line opens the sheet. */
  readonly product = input<string>();
  /** The lot of that product the place is short of (`?lot=`). */
  readonly lot = input<string>();
  /** The line the address asked for, which is no unsaved work until something is typed on it. */
  private readonly asked = signal<CountLine | null>(null);
  /** The product the address named is no longer there, so its line cannot open: said rather than an empty sheet. */
  protected readonly askedGone = signal(false);
  /** Why the product the address named could not be read: said as such, « Réessayer » opening its line. */
  protected readonly askedUnread = signal<ReadFailure | null>(null);

  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  protected readonly mayWrite = computed(() => this.auth.hasPermission('stock.write'));
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  /** Whether `error` is a read’s failure, which « Réessayer » answers; a refused step is not. */
  protected readonly readFailed = this.facade.readFailed;
  private readonly translate = inject(TranslateService);
  private readonly figures = inject(RefusalFigures);
  /** The line above the sheet: what no line says itself, or the error's own words. */
  protected readonly refusalLine = new RefusalLine(
    this.facade.refusals,
    'inventory.errors.',
    this.translate,
    this.figures,
  );
  /** Why the API refused a line kept on the sheet, in its reason's words, until the line is changed. */
  private readonly refusedOf = signal<ReadonlyMap<CountLine, FieldError>>(new Map());
  protected readonly locations = computed(() => [...locationLabels(this.facade.locations())]);
  protected readonly locationOptions = computed(() =>
    this.locations().map(([value, label]) => ({ value, label })),
  );
  /**
   * The location being counted; empty until the locations are read, then the one the address names or the first default
   * one. Empty again once it is gone: each count sets what is on hand, so a place is asked for, never put in its stead.
   */
  protected readonly locationId = signal('');
  /** Whether the locations were read since the page opened: a list held from before may miss a place, or keep one gone. */
  private readonly placesRead = signal(false);
  private readonly placeLost = signal(false);
  /** The location the address named, or the one being counted, is no longer there and none was chosen since. */
  protected readonly placeGone = computed(() => this.placeLost() && this.locationId() === '');
  protected readonly lines = signal<readonly CountLine[]>([]);
  protected readonly refusedLines = computed(() =>
    this.lines().map((line) => this.refusedOf().get(line) ?? null),
  );
  /** Whether each line names a lot another line of its place names too: one of them has to go. */
  protected readonly repeated = computed(() => {
    const repeated = repeatedLines(this.lines());
    return this.lines().map((line) => repeated.has(line));
  });
  /**
   * What a line stays through its corrections, each of which makes a new object: once the lines above it are recorded,
   * the field being typed in keeps its line, and a scan taken back finds its own.
   */
  private readonly keys = new WeakMap<CountLine, number>();
  private nextKey = 0;
  /** The sheet by location, each named as the location picker names it. */
  protected readonly groups = computed(() => {
    const names = new Map(this.locations());
    return countGroups(this.lines()).map((group) => ({
      ...group,
      entries: group.entries.map((entry) => ({ ...entry, key: this.keyOf(entry.line) })),
      name: names.get(group.locationId) ?? '',
    }));
  });
  /** A code typed by hand, for a label the scanner cannot read. */
  protected readonly code = signal('');
  protected readonly quantityPattern = QUANTITY_PATTERN;
  /** Each line's lot and count, which an attempt to record shows wrong under themselves. */
  private readonly lineFields = viewChildren('lineField', { read: NgModel });
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;

  /** What the API says of each product on the sheet before it is counted, by product id. */
  private readonly contexts = signal<ReadonlyMap<string, CountContext>>(new Map());
  /** What recording each line would change, said on the line: null until its product is read. */
  protected readonly effects = computed(() => {
    const contexts = this.contexts();
    const locations = this.facade.locations();
    return this.lines().map((line) => {
      const context = contexts.get(line.productId);
      return context === undefined ? null : countEffect(context, locations, line);
    });
  });
  protected readonly placeNames = computed<ReadonlyMap<string, string>>(
    () => new Map(this.locations()),
  );

  constructor() {
    // What is counted and not yet recorded is unsaved work: leaving the page would lose it.
    // The line an address asked for is not, until something is typed on it.
    inject(UnsavedChanges).declare(
      computed(() => this.lines().filter((line) => line !== this.asked()).length),
    );
    this.bus.handle((scan) => this.scanned(scan));
    effect(() => {
      const locations = this.facade.locations();
      const read = this.placesRead();
      const asked = this.location();
      untracked(() => this.standAt(locations, read, asked));
    });
    // A product scanned for the first time is read once; what is already known is read again only on a change.
    effect(() => {
      const products = this.products();
      untracked(() => void this.readContexts(products.filter((id) => !this.contexts().has(id))));
    });
  }

  /** Counts at the place the address names, else at the default one; a place gone is said, never replaced. */
  private standAt(
    locations: readonly StockLocationRow[],
    read: boolean,
    asked: string | undefined,
  ): void {
    const at = this.locationId();
    if (at !== '') {
      if (!read || locations.some((location) => location.id === at)) return;
      this.locationId.set('');
      this.placeLost.set(true);
      return;
    }
    if (this.placeLost()) return;
    const first = asked
      ? locations.find((location) => location.id === asked)
      : (locations.find((location) => location.isDefault) ?? locations[0]);
    if (first) this.locationId.set(first.id);
    else if (asked && read) this.placeLost.set(true);
  }

  private async readPlaces(companyId: string): Promise<void> {
    await this.facade.loadStockContext(companyId);
    if (!this.readFailed()) this.placesRead.set(true);
  }

  /** « Réessayer », offered only after a read failed: read again as on opening, the sheet kept. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.readPlaces(companyId);
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    // A count recorded here, in another tab or by someone else changes what each line expects.
    this.live.reloadOn(
      ['stock', 'product', 'stock_location'],
      () => this.readContexts([...new Set([...this.contexts().keys(), ...this.products()])]),
      this.destroyRef,
    );
    // What a shared location code names is the company's choice, read again when it changes, as the places are.
    this.live.reloadOn(
      ['setting', 'stock_location'],
      () => this.readPlaces(companyId),
      this.destroyRef,
    );
    await this.readPlaces(companyId);
    await this.openAsked();
  }

  /**
   * The product the address named, at the place it named, as a line of the sheet, after what was scanned while it was
   * read; a product no longer there (deleted, merged away since the link was drawn) is said, never an empty sheet.
   */
  protected async openAsked(): Promise<void> {
    const companyId = this.company()?.id;
    const productId = this.product();
    const locationId = this.location();
    if (!companyId || !productId || !locationId || !this.mayWrite()) return;
    // A place that is gone is said by the page: a line there would have nowhere to be recorded.
    const places = this.facade.locations();
    if (this.placesRead() && !places.some((place) => place.id === locationId)) return;
    this.askedUnread.set(null);
    const answer = await this.facade.productNamed(companyId, productId);
    if ('failure' in answer) {
      this.askedUnread.set(answer.failure);
      return;
    }
    const { product } = answer;
    if (product === null) {
      this.askedGone.set(true);
      return;
    }
    const line = askedLine(product, this.lot() ?? '', locationId);
    const there = this.lines().some(
      (each) =>
        each.productId === line.productId &&
        each.locationId === line.locationId &&
        each.lotCode === line.lotCode,
    );
    if (there) return;
    this.asked.set(line);
    this.lines.update((lines) => [line, ...lines]);
  }

  /** The products on the sheet, each once: the same list while only counts and lots are typed. */
  private readonly products = computed(
    () => [...new Set(this.lines().map((line) => line.productId))],
    { equal: (a, b) => a.length === b.length && a.every((id, at) => id === b[at]) },
  );
  /** The products asked and not answered yet. */
  private readonly asking = new Set<string>();

  private async readContexts(productIds: readonly string[]): Promise<void> {
    const companyId = this.company()?.id;
    // Each product is asked once until its answer is in, so a second scan of it asks nothing more; one whose read
    // failed is asked again by its next scan or by the next change of the stock.
    const asking = productIds.filter((id) => !this.asking.has(id) || this.contexts().has(id));
    if (!companyId || asking.length === 0) return;
    for (const id of asking) this.asking.add(id);
    const read = await this.facade.countContexts(companyId, asking);
    for (const id of asking) this.asking.delete(id);
    this.contexts.update((contexts) => {
      const next = new Map(contexts);
      for (const context of read) next.set(context.productId, context);
      return next;
    });
  }

  protected submit(event: Event): void {
    event.preventDefault();
    const code = typedText(this.code());
    if (code === '') return;
    this.code.set('');
    void this.bus.receive(code, 'wedge');
  }

  protected setCounted(index: number, counted: string): void {
    this.lines.update((lines) =>
      lines.map((line, at) =>
        at === index ? this.corrected(line, { ...line, counted: counted ?? '' }) : line,
      ),
    );
  }

  /** A lot past what a lot may hold, kept whole as pasted and said under its field. */
  protected lotTooLong(line: CountLine): FieldError | null {
    return lengthSaid(typedText(line.lotCode), LOT_CODE_LENGTH);
  }

  protected setLot(index: number, lotCode: string): void {
    this.lines.update((lines) =>
      lines.map((line, at) => (at === index ? this.corrected(line, { ...line, lotCode }) : line)),
    );
  }

  protected remove(index: number): void {
    this.lines.update((lines) => lines.filter((_, at) => at !== index));
  }

  private keyOf(line: CountLine): number {
    const key = this.keys.get(line) ?? this.nextKey++;
    this.keys.set(line, key);
    return key;
  }

  /** The same line as it now reads. */
  private corrected(line: CountLine, now: CountLine): CountLine {
    this.keys.set(now, this.keyOf(line));
    return now;
  }

  /**
   * Takes back what one scan did, and nothing else: a count typed since is the person's, and a line recorded since is
   * no longer on the sheet to give back.
   */
  private takeBack(landed: CountLine, before: CountLine | undefined): boolean {
    const key = this.keyOf(landed);
    if (!this.lines().some((line) => this.keyOf(line) === key && line.counted === landed.counted))
      return false;
    this.lines.update((lines) =>
      lines.flatMap((line) => {
        if (this.keyOf(line) !== key || line.counted !== landed.counted) return [line];
        if (before === undefined) return [];
        return [
          line === landed ? before : this.corrected(line, { ...line, counted: before.counted }),
        ];
      }),
    );
    return true;
  }

  /** Records each line as a count at the location it was found; what the API refused stays, the rest is done. */
  protected async record(): Promise<void> {
    const companyId = this.company()?.id;
    const lines = this.lines();
    if (!companyId || lines.length === 0 || this.busy()) return;
    if (!lines.every(readyToRecord)) {
      // Said under each field it concerns, the cursor in the first, as well as for the whole sheet.
      for (const field of this.lineFields()) field.control.markAsTouched();
      this.host.querySelector<HTMLElement>('input.ng-invalid')?.focus();
      this.feedback.failure('inventory.count.incomplete');
      return;
    }
    const long = lines.findIndex((line) => this.lotTooLong(line) !== null);
    if (long !== -1) {
      const said = this.lotTooLong(lines[long])!;
      this.host.querySelector<HTMLElement>(`[data-testid="stock-count-${long}-lot"]`)?.focus();
      this.feedback.failure(said.key, said.params);
      return;
    }
    const twice = this.repeated().indexOf(true);
    if (twice !== -1) {
      this.host.querySelector<HTMLElement>(`[data-testid="stock-count-${twice}-lot"]`)?.focus();
      this.feedback.failure('count_sheet.repeated');
      return;
    }
    const recorded = new Set<CountLine>();
    const refused = new Map<CountLine, FieldError>();
    for (const [index, input] of countInputs(lines).entries()) {
      if (await this.facade.record(companyId, input)) recorded.add(lines[index]);
      else refused.set(lines[index], this.whyRefused());
    }
    // Only what was sent leaves the sheet: a line scanned or corrected while the others were recorded is not that one.
    this.lines.update((now) => now.filter((line) => !recorded.has(line)));
    this.refusedOf.set(refused);
    // Each line kept says why on itself, so the line above does not say it again; a read that failed since is its own.
    if (refused.size > 0 && !this.readFailed()) this.facade.clearError();
    if (recorded.size > 0) {
      this.feedback.success('inventory.count.recorded', { count: recorded.size });
    }
  }

  /**
   * Why the line just sent was not recorded, read before the next one is sent, which clears it: the field's reason, or
   * the failure's own words. No code is a failure said elsewhere already, which does not say of which line it was.
   */
  private whyRefused(): FieldError {
    const [first] = this.facade.refusals();
    if (first !== undefined) {
      return refusedError(this.translate, first, first.params, this.figures);
    }
    const code = this.error();
    const said = code === null ? null : this.refusalLine.for(code);
    return said ?? { key: 'count_sheet.not_confirmed', params: {} };
  }

  private async scanned(scan: Scan): Promise<ScanOutcome> {
    const companyId = this.company()?.id;
    if (!companyId || !this.auth.hasPermission('stock.write')) return { kind: 'unclaimed' };

    const located = locationScanned(
      scan.code,
      this.facade.locations(),
      this.locationId(),
      this.facade.options()?.sharedLocationCode ?? null,
    );
    if (located?.kind === 'ambiguous') {
      return {
        kind: 'refused',
        key: 'inventory.scan.location_ambiguous',
        params: { code: typedText(scan.code) },
      };
    }
    if (located?.kind === 'unknown') {
      return { kind: 'refused', key: 'count_sheet.place_unknown' };
    }
    if (located?.kind === 'unread') return PLACES_UNREAD;
    if (located !== null) {
      const before = this.locationId();
      this.locationId.set(located.id);
      const name = this.locations().find(([id]) => id === located.id)?.[1] ?? scan.code;
      return {
        kind: 'done',
        key: 'inventory.count.at_location',
        params: { name },
        undo: () => {
          // Another place chosen since is the person's.
          if (this.locationId() !== located.id) return false;
          this.locationId.set(before);
          return true;
        },
      };
    }

    // Named by nothing read yet, a code may still be a place's.
    const unclaimed: ScanOutcome =
      this.facade.locations().length === 0 ? PLACES_UNREAD : { kind: 'unclaimed' };
    if (!this.auth.hasPermission('product.read')) return unclaimed;
    const named = await this.productScans.named(scan.code);
    if (named === null) return unclaimed;
    if (!named.isActive) {
      return { kind: 'refused', key: 'scan.retired', params: { name: named.name } };
    }
    const found = await this.facade.pickProducts(companyId, { ids: [named.productId] });
    if (found === null) return SCAN_FAILED;
    const [product] = found;
    if (product === undefined) return { kind: 'unclaimed' };
    if (this.locationId() === '') return { kind: 'refused', key: 'count_sheet.place_first' };

    const lot = named.lot ?? named.serial ?? '';
    const counted = countLine(
      this.lines(),
      product,
      lot,
      Math.max(named.quantity, 1) * scan.times,
      this.locationId(),
    );
    const [first] = counted.landed;
    const serial = product.tracking === 'serial';
    // One serial number is one piece: the same one scanned again is not one more. A line still waiting for its count,
    // as the address opens one, takes the first.
    const there = first.before !== undefined && Number(typedText(first.before.counted)) > 0;
    if (serial && lot !== '' && there) {
      return { kind: 'refused', key: 'scan.serial_present', params: { name: product.name } };
    }
    // A product new to the sheet is read by the effect above; one whose read failed is asked again here.
    const known = this.lines().some((line) => line.productId === product.id);
    for (const { now, before } of counted.landed) {
      if (before !== undefined) this.corrected(before, now);
    }
    this.lines.set(counted.lines);
    if (known && !this.contexts().has(product.id)) void this.readContexts([product.id]);
    const tallied = serial ? this.piecesHere(product.id) : first.now.counted;
    return {
      kind: 'done',
      key: 'inventory.count.tallied',
      params: {
        name: product.name,
        // The number chooses the plural; the figure is read as every other one.
        quantity: tallied,
        written: this.format.quantity(tallied),
      },
      product: { name: named.name, unitPrice: named.unitPriceGross },
      // Every line of the scan is taken back that still is as the scan left it.
      undo: () =>
        counted.landed.map(({ now, before }) => this.takeBack(now, before)).some((taken) => taken),
    };
  }

  /** The pieces of a product followed by serial number counted at this place, a line each. */
  private piecesHere(productId: string): string {
    const pieces = this.lines().filter(
      (line) =>
        line.productId === productId &&
        line.locationId === this.locationId() &&
        typedText(line.counted) !== '',
    );
    return String(pieces.length);
  }
}
