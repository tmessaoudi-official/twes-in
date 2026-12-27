// SPDX-License-Identifier: AGPL-3.0-or-later

import {
  afterNextRender,
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  ElementRef,
  inject,
  Injector,
  type OnInit,
  signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import {
  type AbstractControl,
  FormArray,
  FormControl,
  FormGroup,
  FormsModule,
  ReactiveFormsModule,
  Validators,
} from '@angular/forms';
import { MatButtonModule } from '@angular/material/button';
import { MatCardModule } from '@angular/material/card';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';
import { MatSlideToggleModule } from '@angular/material/slide-toggle';
import { NgTemplateOutlet } from '@angular/common';
import { TranslatePipe, TranslateService } from '@ngx-translate/core';
import { RefusalPipe } from '../shared/errors/refusal-pipe';
import { UnreadParts } from '../shared/feedback/unread-parts';
import { merge, type Subscription, take } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import type { DescriptorFormGroup, FieldError } from '../shared/form/form-builder';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { refusedError } from '../shared/form/refusal-words';
import type { FieldValue } from '../shared/form/form-types';
import type { FieldConflict } from '../shared/form/form-merge';
import { dirtyCount } from '../shared/form/dirty-count';
import { editorActions } from '../shared/form/editor-actions';
import { editedId } from '../shared/form/list-record';
import { liveRecord } from '../shared/form/live-record';
import { firstWrongShown, revealInvalid } from '../shared/form/reveal-invalid';
import { lengthSaidOf } from '../shared/form/length-said';
import { PRICE_LIST_NAME_MAX } from './price-list-rules';
import { RecordBar } from '../shared/form/record-bar';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { PartConflict } from '../shared/form/part-conflict';
import { RecordChanged } from '../shared/form/record-changed';
import { Select, type SelectOption } from '../shared/form/select';
import { DecimalInput } from '../shared/form/decimal-input';
import { DayCalendarButton } from '../shared/form/day-calendar-button';
import { DayInput } from '../shared/form/day-input';
import { PickField, type PickOption } from '../shared/form/pick-field';
import { atScale, currencyScale, plainDecimal } from '../shared/i18n/format';
import { FormatFacade } from '../shared/i18n/format-facade';
import { LiveChanges } from '../shared/realtime/live-changes';
import { RecordDeletes } from '../shared/records/record-deletes';
import { Feedback } from '../shared/feedback/feedback';
import { DataList, DataListCell } from '../shared/list/data-list';
import type { EmptyState, ListDescriptor } from '../shared/list/list-types';
import { editorOnAddress } from '../shared/list/editor-address';
import { LastPress } from '../shared/a11y/last-press';
import { StatusBadge } from '../shared/ui/status-badge';
import { PRICE_LISTS_LIST } from './price-lists-forms';
import { rowFigures, type RowFigures } from './price-lists-figures';
import { PriceListsFacade } from './price-lists-facade';
import {
  scopeOf,
  type PriceListInput,
  type PriceListItem,
  type PriceListRow,
  type PriceListScope,
} from './price-lists-types';
import { StickyHeaderSize } from '../shared/ui/sticky-header-size';
import { typedText } from '../shared/form/typed-text';
import { UnofferedProducts } from '../shared/unoffered/unoffered-products';
import { SettingsFacade } from '../shared/settings/settings-facade';
import { PRESENTATION } from '../shared/settings/settings-registry';
import { DayPipe } from '../shared/i18n/format-pipes';
import { type Words, WordsPipe } from '../shared/i18n/words/words';
import { LatestRequest } from '../shared/feedback/request-state';
import { SaidOf } from '../shared/form/refused/said-of';

const SCOPES: readonly PriceListScope[] = ['everyone', 'group', 'customer'];

type ItemGroup = FormGroup<{
  productId: FormControl<string>;
  productReference: FormControl<string>;
  productName: FormControl<string>;
  minQuantity: FormControl<string>;
  unitPriceNet: FormControl<string>;
}>;

/** A saved price as its row shows it: without the zeros the API pads it with, « 10,000 » reading as ten thousand. */
function shownItem(item: PriceListItem, scale: number): PriceListItem {
  return {
    ...item,
    minQuantity: plainDecimal(item.minQuantity),
    unitPriceNet: atScale(item.unitPriceNet, scale),
  };
}

function itemGroup(item: PriceListItem | null): ItemGroup {
  return new FormGroup({
    productId: new FormControl(item?.productId ?? '', { nonNullable: true }),
    productReference: new FormControl(item?.productReference ?? '', { nonNullable: true }),
    productName: new FormControl(item?.productName ?? '', { nonNullable: true }),
    minQuantity: new FormControl(item?.minQuantity ?? '1', { nonNullable: true }),
    unitPriceNet: new FormControl(item?.unitPriceNet ?? '', { nonNullable: true }),
  });
}

/** A price list's editor as one comparable value: each field, whom it is for, and its prices as one text. */
interface EditorState {
  readonly name: string;
  readonly validFrom: string;
  readonly validTo: string;
  readonly isActive: boolean;
  readonly scope: string;
  readonly items: string;
}

/** A saved list as its editor would show it. */
function savedState(row: PriceListRow, scale: number): EditorState {
  return {
    name: row.name,
    validFrom: row.validFrom ?? '',
    validTo: row.validTo ?? '',
    isActive: row.isActive,
    scope: `${scopeOf(row)}|${row.customerGroupId ?? ''}|${row.customerId ?? ''}`,
    items: pricesKey((row.items ?? []).map((item) => shownItem(item, scale))),
  };
}

/** The prices as one comparable text: equal texts are the same prices, in the same order. */
function pricesKey(
  items: readonly Pick<PriceListItem, 'productId' | 'minQuantity' | 'unitPriceNet'>[],
): string {
  return JSON.stringify(items.map((item) => [item.productId, item.minQuantity, item.unitPriceNet]));
}

/**
 * Price lists: each for everyone, for the customers of a group or for one customer, between two days or without end,
 * holding the net price of a product from a quantity up. An edit sends the whole list, its prices included, which
 * become exactly the rows shown. Another person's save of the open list merges into it: each field with a control on
 * its own, whom it is for and its prices each as one part.
 */
@Component({
  selector: 'app-price-lists-page',
  imports: [
    StickyHeaderSize,
    FormsModule,
    ReactiveFormsModule,
    Select,
    MatButtonModule,
    MatCardModule,
    MatFormFieldModule,
    MatInputModule,
    MatSlideToggleModule,
    TranslatePipe,
    WordsPipe,
    RefusalPipe,
    UnreadParts,
    DataList,
    DataListCell,
    DecimalInput,
    DayInput,
    DayCalendarButton,
    PickField,
    StatusBadge,
    RecordBar,
    RecordChanged,
    PartConflict,
    NgTemplateOutlet,
    DayPipe,
    SaidOf,
  ],
  templateUrl: './price-lists-page.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PriceListsPage implements OnInit {
  private readonly facade = inject(PriceListsFacade);
  private readonly auth = inject(AuthFacade);
  private readonly feedback = inject(Feedback);
  private readonly format = inject(FormatFacade);
  /** Whether the person reads a margin as a share of the price or of the cost. */
  private readonly marginBasis = inject(SettingsFacade).value(PRESENTATION.marginBasis);
  private readonly live = inject(LiveChanges);
  private readonly deletes = inject(RecordDeletes);
  private readonly destroyRef = inject(DestroyRef);
  private readonly translate = inject(TranslateService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
  private readonly showFirstWrong = firstWrongShown();
  private readonly injector = inject(Injector);
  private readonly lastPress = inject(LastPress);

  protected readonly scopes = SCOPES;
  protected readonly scopeOptions: SelectOption[] = SCOPES.map((known) => ({
    value: known,
    label: `price_lists.scopes.${known}`,
    testId: `price-list-scope-option-${known}`,
  }));
  protected readonly lists = this.facade.lists;
  protected readonly groups = this.facade.groups;
  /** « — » is no group yet: a list for a group is refused on that choice until one is named. */
  protected readonly groupOptions = computed<SelectOption[]>(() => [
    { value: '', label: '—', testId: 'price-list-group-option-none' },
    ...this.groups().map((group) => ({
      value: group.id,
      label: group.name,
      ownWords: true,
      testId: `price-list-group-option-${group.id}`,
    })),
  ]);
  protected readonly busy = this.facade.busy;
  protected readonly error = this.facade.error;
  protected readonly unreadParts = this.facade.unreadParts;
  protected readonly company = computed(() => this.auth.me()?.company ?? null);
  /** The company's own currency's decimals, which every price here is written with. */
  private readonly currencyScale = computed(() => currencyScale(this.company()?.currency) ?? 0);

  /** « Réessayer » on the list that could not be read: read as on opening, the activity bar showing it. */
  protected readAgain(): void {
    const companyId = this.company()?.id;
    if (companyId) void this.facade.load(companyId);
  }
  /** What the list says before it holds anything, offering the page's own create action where it is offered. */
  protected readonly emptyState = computed<EmptyState>(() => ({
    icon: 'sell',
    title: 'price_lists.none',
    action: {
      id: 'create',
      label: 'price_lists.add',
      icon: 'add',
      run: () => this.open('new'),
      shown: this.mayWrite() && this.editing() === null && this.company() !== null,
    },
  }));
  protected readonly mayWrite = computed(() => this.auth.hasPermission('product.write'));
  /** Only a writer can take a delete back, so nobody else is offered one its toast could not undo. */
  protected readonly mayRemove = computed(
    () => this.mayWrite() && this.auth.hasPermission('product.remove'),
  );
  protected readonly rowTestId = (row: PriceListRow): string => `price-list-${row.name}`;
  protected readonly scopeOf = scopeOf;

  private readonly unsaved = inject(UnsavedChanges);
  /** The list being edited; `'new'` for one not saved yet. */
  protected readonly editing = signal<PriceListRow | 'new' | null>(null);
  /** A list's name opens its editor, as « Modifier » does, and the address names what is open. */
  private readonly address = editorOnAddress({
    rows: this.lists,
    editing: this.editing,
    open: (row) => this.open(row),
  });
  protected readonly scope = signal<PriceListScope>('everyone');
  protected readonly customer = signal<PickOption | null>(null);
  /** What the API last refused about the customer, said under its picker, which holds no control. */
  protected readonly customerRefused = signal<FieldError | null>(null);
  /** Moves when a refusal is placed or dropped, so the editor reads its controls again. */
  private readonly revision = signal(0);
  /** Drops what the API last refused at the editor's next change. */
  private refusalsCleared: Subscription | null = null;
  /** The list's own fields, typed as the page reads them. */
  private readonly fields = {
    name: new FormControl('', {
      nonNullable: true,
      validators: [Validators.maxLength(PRICE_LIST_NAME_MAX)],
    }),
    customerGroupId: new FormControl('', {
      nonNullable: true,
      // A list for a group naming none would apply to every client, at a price meant for a few.
      validators: [
        ({ value }) => (this.scope() === 'group' && value === '' ? { required: true } : null),
      ],
    }),
    validFrom: new FormControl('', { nonNullable: true }),
    validTo: new FormControl('', { nonNullable: true }),
    isActive: new FormControl(true, { nonNullable: true }),
  };
  /** The same fields as a form the merge reads, each a control holding a value. */
  protected readonly form: DescriptorFormGroup = new FormGroup<
    Record<string, FormControl<FieldValue>>
  >(this.fields);
  /** The prices, a group of their own beside the form: they merge as one part, never field by field. */
  protected readonly prices = new FormGroup({ items: new FormArray<ItemGroup>([]) });
  /** The open list as it is saved, its prices included, read again when someone saves it. */
  private readonly saved = signal<PriceListRow | null>(null);

  /**
   * The saved version the open list stands on, and what another person's save changed in it. The group is left out of
   * the fields merged one by one: it is part of whom the list is for, and taken alone it could land behind another
   * scope, where nobody sees it and a save drops it.
   */
  protected readonly sync = liveRecord({
    kind: 'price_list',
    id: () => this.openId(),
    form: () => (this.openId() === null ? null : this.form),
    reload: () => this.readOpen(),
    saved: () => {
      const row = this.saved();
      return row === null
        ? null
        : {
            name: row.name,
            validFrom: row.validFrom ?? '',
            validTo: row.validTo ?? '',
            isActive: row.isActive,
          };
    },
    version: () => this.saved()?.version ?? null,
    parts: [
      {
        field: 'scope',
        saved: () => {
          const row = this.saved();
          return row === null
            ? null
            : `${scopeOf(row)}|${row.customerGroupId ?? ''}|${row.customerId ?? ''}`;
        },
        shown: () => {
          const scope = this.scope();
          const group = scope === 'group' ? this.fields.customerGroupId.value : '';
          return `${scope}|${group}|${scope === 'customer' ? (this.customer()?.id ?? '') : ''}`;
        },
        take: () => {
          const row = this.saved();
          if (row === null) return;
          this.showScope(row);
          void this.nameCustomer(row);
        },
      },
      {
        field: 'items',
        saved: () => {
          const items = this.saved()?.items;
          return items == null
            ? null
            : pricesKey(items.map((item) => shownItem(item, this.currencyScale())));
        },
        shown: () => pricesKey(this.prices.controls.items.getRawValue()),
        take: () => {
          const row = this.saved();
          if (row !== null) this.showPrices(row);
        },
      },
    ],
  });
  /** Which list was asked to open last: the one before, answering late, never takes its place. */
  private readonly openings = new LatestRequest();
  /** Bumped by every change typed in the list's fields or its prices, which are forms, not signals. */
  private readonly typed = signal(0);
  /** What a new list opened as, which what is typed in it is measured against. */
  private readonly opened = signal<EditorState | null>(null);
  /** What is changed and not saved: each field, whom the list is for, and its prices as one. */
  protected readonly changes = computed(() => {
    this.typed();
    if (this.editing() === null) return 0;
    const row = this.saved();
    return dirtyCount(
      this.shownState(),
      row === null ? this.opened() : savedState(row, this.currencyScale()),
    );
  });
  /** The editor's bar, stuck at its top: a list's prices run below the first screen. */
  protected readonly editorActions = editorActions({
    changes: this.changes,
    busy: this.busy,
    save: () => void this.save(),
    close: () => this.cancel(),
    closeLabel: 'customers.cancel',
    saveLabel: 'customers.save',
  });
  protected readonly isScopeConflict = (conflict: FieldConflict): boolean =>
    conflict.field === 'scope';
  protected readonly isPricesConflict = (conflict: FieldConflict): boolean =>
    conflict.field === 'items';

  protected readonly list = computed<ListDescriptor<PriceListRow>>(() => ({
    ...PRICE_LISTS_LIST,
    // Only where « Modifier » is offered: a reader opens no editor.
    ...(this.mayWrite() ? this.address : {}),
    actions: [
      {
        id: 'edit',
        label: 'price_lists.edit',
        icon: 'edit',
        run: (row) => void this.open(row),
        disabled: () => this.busy(),
        shown: () => this.mayWrite(),
      },
      {
        id: 'delete',
        label: 'price_lists.delete_named',
        labelParams: (row) => ({ name: row.name }),
        icon: 'delete',
        // Asks nothing: the toast offers « Annuler », and « Récemment supprimés » keeps the list a day, its prices with it.
        destructive: true,
        undoable: true,
        run: (row) => void this.remove(row),
        disabled: () => this.busy(),
        shown: () => this.mayRemove(),
      },
    ],
  }));

  constructor() {
    this.unsaved.declare(this.changes);
    this.form.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.typed.update((count) => count + 1));
    this.prices.valueChanges
      .pipe(takeUntilDestroyed())
      .subscribe(() => this.typed.update((count) => count + 1));
  }

  /** The editor as shown, as one value its saved state compares with. */
  private shownState(): EditorState {
    const scope = this.scope();
    const group = scope === 'group' ? this.fields.customerGroupId.value : '';
    return {
      name: this.fields.name.value,
      validFrom: this.fields.validFrom.value,
      validTo: this.fields.validTo.value,
      isActive: this.fields.isActive.value,
      scope: `${scope}|${group}|${scope === 'customer' ? (this.customer()?.id ?? '') : ''}`,
      items: pricesKey(this.prices.controls.items.getRawValue()),
    };
  }

  async ngOnInit(): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId) return;
    // A group renamed elsewhere changes the scope a list shows.
    this.live.reloadOn(
      ['price_list', 'customer_group'],
      () => this.facade.load(companyId),
      this.destroyRef,
    );
    // The price, the cost and the loss said beside each price are the product's, which a receipt moves at any moment.
    this.live.reloadOn(
      ['product'],
      async () => {
        if (this.editing() !== null) await this.readFigures();
      },
      this.destroyRef,
    );
    await this.facade.load(companyId);
  }

  protected groupName(row: PriceListRow): string {
    return this.groups().find((group) => group.id === row.customerGroupId)?.name ?? '';
  }

  /** A new list, or one opened with the prices it holds, which the collection does not carry. */
  protected async open(target: PriceListRow | 'new'): Promise<boolean> {
    // The list being written gives way to the one opened: what is typed in it is asked about first.
    if (!(await this.unsaved.leaving(this.changes(), () => undefined))) return false;
    this.facade.clearError();
    const latest = this.openings.next();
    const companyId = this.company()?.id;
    let row: PriceListRow | null = null;
    let customer: PickOption | null = null;
    if (target !== 'new') {
      row = companyId ? await this.facade.open(companyId, target.id) : null;
      if (row === null) return true;
      if (row.customerId) customer = await this.customerOf(row);
      // Everything is read before the editor changes hands: the fields of one list never stand over another's id.
      if (!latest()) return true;
    }
    this.form.reset({
      name: row?.name ?? '',
      customerGroupId: row?.customerGroupId ?? '',
      validFrom: row?.validFrom ?? '',
      validTo: row?.validTo ?? '',
      isActive: row?.isActive ?? true,
    });
    this.prices.controls.items.clear();
    if (row !== null) this.showPrices(row);
    this.showFor('everyone');
    this.customerRefused.set(null);
    if (row !== null) this.showScope(row);
    this.customer.set(customer);
    // Before the list counts as open: the form it is tracked from stands on this version.
    this.saved.set(row);
    this.opened.set(this.shownState());
    this.editing.set(target === 'new' ? 'new' : row);
    // Its fields are written here rather than drawn by a descriptor form, so it asks for the cursor as that form does.
    afterNextRender(
      () => {
        const form = this.host.querySelector<HTMLElement>('[data-testid="price-list-form"]');
        if (form !== null) this.lastPress.focusFirstField(form);
      },
      { injector: this.injector },
    );
    return true;
  }

  /** The id of the saved list open in the editor; null while none is, or a new one is written. */
  private openId(): string | null {
    const editing = this.editing();
    return editing === null || editing === 'new' ? null : editing.id;
  }

  /** Reads the open list again, its prices included, which the collection does not carry. */
  private async readOpen(): Promise<void> {
    const companyId = this.company()?.id;
    const id = this.openId();
    if (!companyId || id === null) return;
    const row = await this.facade.openAgain(companyId, id);
    if (row !== null && this.openId() === id) this.saved.set(row);
  }

  /** Whom the list is for, as saved: the scope, its group and its customer, named by `nameCustomer`. */
  private showScope(row: PriceListRow): void {
    this.showFor(scopeOf(row));
    this.fields.customerGroupId.setValue(row.customerGroupId ?? '');
    this.customer.set(row.customerId ? { id: row.customerId, code: '', name: '' } : null);
  }

  /** The saved list's customer named as the picker names one, unless another was picked meanwhile. */
  private async nameCustomer(row: PriceListRow): Promise<void> {
    const named = await this.customerOf(row);
    if (named !== null && this.customer()?.id === named.id) this.customer.set(named);
  }

  /** The customer a list is for, by its id alone where the name could not be read; null for a list of nobody's. */
  private async customerOf(row: PriceListRow): Promise<PickOption | null> {
    const companyId = this.company()?.id;
    if (!row.customerId || !companyId) return null;
    const [found] = await this.facade.pickCustomerIds(companyId, [row.customerId]);
    return found ?? { id: row.customerId, code: '', name: '' };
  }

  /** The list's prices as saved, each row with its product's figures. */
  private showPrices(row: PriceListRow): void {
    const items = this.prices.controls.items;
    items.clear();
    for (const item of row.items ?? [])
      items.push(itemGroup(shownItem(item, this.currencyScale())));
    void this.readFigures();
  }

  /** The figures of every product the open list prices, a row not saved yet included. */
  private async readFigures(): Promise<void> {
    const companyId = this.company()?.id;
    const ids = this.prices.controls.items
      .getRawValue()
      .map((item) => item.productId)
      .filter((id) => id !== '');
    if (companyId && ids.length > 0) await this.facade.loadFigures(companyId, ids);
  }

  /** Drops what was typed and shows the open list as it is saved. */
  protected reloadSaved(): void {
    this.sync.reloadSaved(this.form);
  }

  /** The choice made on what both sides changed: the saved version, or what is typed here. */
  protected resolve(choice: { field: string; choice: 'theirs' | 'mine' }): void {
    this.sync.resolve(this.form, choice);
  }

  /** The field both sides changed, when the field shown is one of them. */
  protected conflictOf(field: string): FieldConflict | null {
    return this.sync.conflicts().find((conflict) => conflict.field === field) ?? null;
  }

  /** What the saved version holds for a field both sides changed, as the field shows it. */
  protected theirsShown(conflict: FieldConflict): Words {
    if (typeof conflict.theirs === 'boolean') {
      return { label: conflict.theirs ? 'price_lists.active' : 'price_lists.inactive' };
    }
    const value = String(conflict.theirs ?? '');
    const said = value === '' || conflict.field === 'name' ? value : this.format.day(value);
    return { label: said === '' ? '—' : said, ownWords: true };
  }

  protected cancel(): void {
    // A list still being read when « Annuler » is pressed no longer opens.
    this.openings.next();
    this.editing.set(null);
    this.saved.set(null);
    this.facade.clearError();
  }

  protected chooseCustomer(option: PickOption | null): void {
    this.customer.set(option);
    this.customerRefused.set(null);
  }

  protected readonly lengthSaidOf = lengthSaidOf;

  /** What the API refused about a control, or that it is still to be filled in, once it is shown as touched. */
  protected refusedOf(control: AbstractControl | undefined): FieldError | null {
    this.revision();
    if (!control?.touched) return null;
    const refused = control.getError('refused') as FieldError | null;
    return refused ?? (control.hasError('required') ? { key: 'form.errors.required' } : null);
  }

  protected chooseScope(value: string): void {
    this.customerRefused.set(null);
    this.showFor(SCOPES.find((known) => known === value) ?? 'everyone');
  }

  /** Whom the list is for, and with it whether a group must be named. */
  private showFor(scope: PriceListScope): void {
    this.scope.set(scope);
    this.fields.customerGroupId.updateValueAndValidity();
  }

  protected addRow(): void {
    this.prices.controls.items.push(itemGroup(null));
  }

  protected removeRow(index: number): void {
    this.prices.controls.items.removeAt(index);
  }

  protected readonly searchProducts = async (words: string): Promise<readonly PickOption[]> =>
    this.facade.pickProducts(this.company()?.id ?? '', words);
  /** Why the product picker found nothing for words typed: the products switched off that they match. */
  protected readonly explainProducts = inject(UnofferedProducts).deactivatedExplainer((words) => {
    const companyId = this.company()?.id;
    return companyId ? this.facade.deactivatedProducts(companyId, words) : Promise.resolve(null);
  });

  protected readonly searchCustomers = async (words: string): Promise<readonly PickOption[]> =>
    this.facade.pickCustomers(this.company()?.id ?? '', words);

  protected productOf(row: ItemGroup): PickOption | null {
    const { productId, productReference, productName } = row.getRawValue();
    return productId === '' ? null : { id: productId, code: productReference, name: productName };
  }

  /**
   * Picking a product starts its price at the product's own, to be edited: a new price is made from the old one, never
   * typed from memory. A price already typed on the row is kept; one a former pick filled in was typed by nobody, and
   * gives way to the next product's.
   */
  protected chooseProduct(row: ItemGroup, option: PickOption | null): void {
    row.patchValue({
      productId: option?.id ?? '',
      productReference: option?.code ?? '',
      productName: option?.name ?? '',
    });
    const shelf = option === null ? undefined : this.facade.figures().get(option.id);
    const price = row.controls.unitPriceNet;
    if (
      shelf !== undefined &&
      (typedText(price.value) === '' || price.value === this.pickedPrices.get(row))
    ) {
      const picked = atScale(shelf.unitPriceNet, this.currencyScale());
      price.setValue(picked);
      this.pickedPrices.set(row, picked);
    }
    row.markAsDirty();
  }

  /** The price a pick filled in on each row, to tell it from one a person typed. */
  private readonly pickedPrices = new WeakMap<ItemGroup, string>();

  /** The days a list holds between, a period left open at one end said by the end it has. */
  protected validityKey(row: PriceListRow): string {
    if (row.validFrom === null && row.validTo === null) return 'price_lists.always';
    if (row.validTo === null) return 'price_lists.validity.from';
    return row.validFrom === null ? 'price_lists.validity.until' : 'price_lists.validity.between';
  }

  /** What the row's price means beside its product's: the shelf price, the change, the margin, a sale at a loss. */
  protected figuresOf(row: ItemGroup): RowFigures | null {
    const { productId, unitPriceNet } = row.getRawValue();
    return rowFigures(unitPriceNet, this.facade.figures().get(productId) ?? null);
  }

  /** The sentence under a row's price: the translation key and its words, with the cost only for who may read it. */
  protected lineOf(figures: RowFigures): { key: string; params: Record<string, string> } {
    const percent = (value: string | null): string =>
      value === null ? '—' : this.format.percent(value, 1);
    const params = {
      shelf: this.format.amount(figures.shelf, null),
      // A change keeps its sign written, and the formatter's marks keep it on the figure's left in Arabic, where a
      // sentence holds no <bdi>.
      change: figures.changePercent === null ? '—' : this.format.signed(figures.changePercent, 1),
      cost: figures.cost === null ? '' : this.format.amount(figures.cost, null),
      // The margin as the person reads it: a share of this price, or of the cost.
      margin: percent(
        this.marginBasis() === 'markup' ? figures.markupPercent : figures.marginPercent,
      ),
    };
    return {
      key:
        figures.cost === null
          ? 'price_lists.prices.figures'
          : this.marginBasis() === 'markup'
            ? 'price_lists.prices.figures_cost_markup'
            : 'price_lists.prices.figures_cost',
      params,
    };
  }

  protected async save(): Promise<void> {
    const companyId = this.company()?.id;
    const editing = this.editing();
    if (!companyId || editing === null || this.busy()) return;
    // The picker holds no control: a list for a client naming none would apply to every client.
    const nobody = this.scope() === 'customer' && this.customer() === null;
    if (nobody) this.customerRefused.set({ key: 'form.errors.required' });
    const missing = nobody ? '[data-testid="price-list-customer"]' : null;
    if (revealInvalid([this.form, this.prices], this.host, missing)) return;
    const value = {
      name: this.fields.name.value,
      customerGroupId: this.fields.customerGroupId.value,
      validFrom: this.fields.validFrom.value,
      validTo: this.fields.validTo.value,
      isActive: this.fields.isActive.value,
    };
    const scope = this.scope();
    const input: PriceListInput = {
      name: typedText(value.name),
      customerGroupId:
        scope === 'group' && value.customerGroupId !== '' ? value.customerGroupId : null,
      customerId: scope === 'customer' ? (this.customer()?.id ?? null) : null,
      validFrom: value.validFrom === '' ? null : value.validFrom,
      validTo: value.validTo === '' ? null : value.validTo,
      isActive: value.isActive,
      items: this.prices.controls.items.getRawValue().map((item) => ({ ...item })),
    };
    if (editing === 'new') {
      if (await this.facade.create(companyId, input)) this.closeSaved();
      else this.showRefused(this.facade.refusals());
      return;
    }
    const showed = this.sync.sending();
    const outcome = await this.facade.revise(
      companyId,
      editing.id,
      input,
      this.sync.version() ?? editing.version,
    );
    if (outcome === 'saved') {
      if (this.sync.typedSince(this.form, showed)) {
        // The collection carries no prices: the list typed in meanwhile stands on what was saved once it is read again.
        await this.readOpen();
        this.sync.savedHere(this.form, showed);
        this.feedback.success('price_lists.saved');
      } else this.closeSaved();
    } else if (outcome === 'changed') {
      if ((await this.sync.savedElsewhere(showed)) !== 'mine') return;
      if (this.sync.typedIn(this.form)) this.feedback.success('price_lists.saved');
      else this.closeSaved();
    } else this.showRefused(this.facade.refusals());
  }

  /**
   * What the API refused, each under its own field: the list's own, the customer under its picker, and a price's
   * product, quantity or price on its row, `items.2.minQuantity` from a rule or `items[2].minQuantity` from a
   * constraint. What no field carries stays in the line above the editor. A refusal holds the save until the next
   * change anywhere in the editor, which lets it ask the API again.
   */
  private showRefused(refusals: readonly FieldRefusal[]): void {
    let placed = false;
    for (const refusal of refusals) {
      const error = refusedError(this.translate, refusal);
      if (refusal.field === 'customerId' && this.scope() === 'customer') {
        this.customerRefused.set(error);
        placed = true;
        continue;
      }
      const control = this.controlAt(refusal.field);
      if (control === null) continue;
      control.setErrors({ refused: error });
      control.markAsTouched();
      placed = true;
    }
    if (!placed) return;
    this.showFirstWrong();
    this.refusalsCleared?.unsubscribe();
    this.refusalsCleared = merge(this.form.valueChanges, this.prices.valueChanges)
      .pipe(take(1), takeUntilDestroyed(this.destroyRef))
      .subscribe(() => {
        for (const control of this.refusedControls()) control.updateValueAndValidity();
        this.revision.update((revision) => revision + 1);
      });
    this.revision.update((revision) => revision + 1);
  }

  /** The control a refused field lands on, when the editor shows it. */
  private controlAt(field: string): AbstractControl | null {
    const item = /^items(?:\.(\d+)\.|\[(\d+)\]\.)(productId|minQuantity|unitPriceNet)$/.exec(field);
    if (item !== null) {
      const row = this.prices.controls.items.controls[Number(item[1] ?? item[2])];
      const name = item[3] as 'productId' | 'minQuantity' | 'unitPriceNet';
      return row === undefined ? null : row.controls[name];
    }
    const own = this.form.controls[field];
    return own === undefined || (field === 'customerGroupId' && this.scope() !== 'group')
      ? null
      : own;
  }

  private refusedControls(): AbstractControl[] {
    return [
      ...Object.values(this.form.controls),
      ...this.prices.controls.items.controls.flatMap((row) => Object.values(row.controls)),
    ].filter((control) => control.hasError('refused'));
  }

  /** The list was saved: the editor closes and says so. */
  private closeSaved(): void {
    this.editing.set(null);
    this.saved.set(null);
    this.feedback.success('price_lists.saved');
  }

  protected async remove(row: PriceListRow): Promise<void> {
    const companyId = this.company()?.id;
    if (!companyId || this.busy()) return;
    // The list reads again on the change the delete stages, and on its undo.
    const gone = await this.deletes.remove(companyId, 'price_list', [
      { id: row.id, label: row.name },
    ]);
    // Its editor goes with it: a save from there would be refused, the row being no more.
    if (gone && editedId(this.editing()) === row.id) this.cancel();
  }
}
