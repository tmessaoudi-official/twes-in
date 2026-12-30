// SPDX-License-Identifier: AGPL-3.0-or-later

import { FormatFacade } from '../shared/i18n/format-facade';
import { RecordDeletes } from '../shared/records/record-deletes';
import { MatDialog } from '@angular/material/dialog';
import type { ReceiverDialogData } from '../shared/receivers/receiver-dialog';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import type { FormGroup } from '@angular/forms';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { ThemeFacade } from '../shared/theme/theme-facade';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { DeliveryNotePage } from './delivery-note-page';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { DeliveryNotesFacade } from './delivery-notes-facade';
import { ShortSales } from '../inventory/short-sale-dialog';
import { ProductScans } from '../products/scan/product-scans';
import { InventoryFacade } from '../inventory/inventory-facade';
import { ScanBus } from '../shared/scan/scan-bus';
import { ScreenActions } from '../shared/actions/screen-actions';
import { CustomerDisplay } from '../shared/customer-display/customer-display';
import type {
  CustomerOption,
  DeliveryNoteOptions,
  DeliveryNoteRow,
  DeliveryNotesError,
  ProductOption,
} from './delivery-notes-types';
import type { PickAsked } from '../shared/form/pick-api';
import { NOBODY } from '../shared/receivers/receiver';
import {
  effectsSaid,
  effectToasts,
  failureToasts,
  noticeToasts,
  offeredNext,
  provideQuietFeedback,
  successToasts,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { LiveChanges } from '../shared/realtime/live-changes';
import { TYPING_PAUSE } from '../shared/time/typing-pause';
import { RouteGates } from '../shell/permission-guard';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: {
        rejections: {
          lines_required: 'Ajoutez au moins une ligne.',
          product_deactivated: 'Le produit « {{reference}} » est désactivé.',
          customer_deactivated: 'Le client « {{number}} » est désactivé.',
          invalid_text: 'Texte refusé : {{max}} caractères au plus.',
          stock_short: '{{name}} : il en faut {{wanted}}, le stock en compte {{on_hand}}.',
          note_not_cancellable: 'Le bon « {{reference}} » ne s’annule plus.',
          note_cancelled_already: 'Le bon « {{reference}} » est déjà annulé.',
          note_on_draft_invoice: 'Le bon « {{reference}} » est déjà sur un brouillon.',
          note_delivered_already: 'Le bon « {{reference}} » est déjà livré.',
        },
      },
      delivery_notes: {
        credit_over: 'Plafond de crédit dépassé',
        actions: {
          validate_message_numbered: 'N° {{number}} · {{total}} · {{customer}}',
          validate_deliver_message_numbered: 'Livré N° {{number}} · {{total}} · {{customer}}',
        },
        errors: { conflict: 'La note a changé d’état entre-temps.' },
        statuses: { draft: 'Brouillon', validated: 'Validé', invoiced: 'Facturé' },
        fixed_notes: {
          validated: 'Numéroté, il peut encore être livré.',
          delivered: 'Livré, il attend sa facture.',
          cancelled: 'Annulé, il peut encore être imprimé.',
          delivered_billed: 'Livré, il peut encore être annulé.',
          on_draft_invoice: 'Pour l’annuler, abandonnez le brouillon.',
          on_issued_invoice: 'Une facture émise en porte une partie.',
        },
        invoiced_note: 'Ce bon est sur une facture.',
        on_invoices: 'Facturé sur',
        invoice_draft: 'facture en brouillon',
        invoice_part: { left: 'Il en reste {{left}}' },
      },
    });
  }
}

const options: DeliveryNoteOptions = {
  currency: 'TND',
  currencyScale: 3,
  establishments: [{ id: 'e1', code: 'SIEGE', name: 'Siège', isDefault: true, isActive: true }],
  retiredUnits: [],
  retiredTaxes: [],
  units: [{ id: 'u1', code: 'C62', name: 'Unité', decimals: 0 }],
  taxes: [
    {
      id: 't1',
      code: 'TVA19',
      name: 'TVA 19 %',
      family: 'vat',
      rate: '19',
      entersVatBase: false,
      isDefault: false,
    },
  ],
};
/** What the pickers answer; the page is never handed either list whole. */
const customers: CustomerOption[] = [
  {
    id: 'k1',
    number: 'CLI-1',
    name: 'Carthage',
    excludedFamilies: [],
    deliveryAddress: {
      line1: '12 rue de Marseille',
      line2: null,
      postalCode: '1000',
      city: 'Tunis',
      countryCode: 'TN',
    },
  },
  {
    id: 'k2',
    number: 'CLI-2',
    name: 'Export SA',
    excludedFamilies: ['vat'],
    deliveryAddress: { line1: null, line2: null, postalCode: null, city: null, countryCode: null },
  },
  {
    id: 'k3',
    number: 'CLI-3',
    name: 'Médina',
    excludedFamilies: [],
    deliveryAddress: { line1: null, line2: null, postalCode: null, city: null, countryCode: null },
  },
];
const products: ProductOption[] = [
  {
    id: 'p1',
    reference: 'ART-1',
    name: 'Portable 14"',
    unitId: 'u1',
    unitPriceNet: '1250.0000',
    defaultTaxComponentIds: ['t1'],
    tracking: 'none',
    active: true,
    mainPhotoId: 'ph1',
  },
];

const draft: DeliveryNoteRow = {
  id: 'n1',
  version: 1,
  offersCancel: true,
  number: null,
  status: 'draft',
  customerId: 'k1',
  establishmentId: 'e1',
  recordedCustomerName: null,
  customerName: 'Carthage',
  issueDate: null,
  deliveryDate: null,
  deliveredAt: null,
  deliveryAddress: { line1: null, line2: null, postalCode: null, city: null, countryCode: null },
  customerReference: null,
  remarksPrinted: null,
  notesInternal: null,
  lines: [
    {
      productId: 'p1',
      description: 'Portable 14"',
      quantity: '2.000',
      unitId: 'u1',
      unitPriceNet: '1250.0000',
      taxComponentIds: ['t1'],
      productReference: 'ART-1',
      productName: 'Portable 14"',
      productTracking: 'none',
      lotCode: null,
      discountRate: null,
      discountAmount: null,
      net: '2500.000',
    },
  ],
  subtotalNet: '2500.000',
  taxes: [{ code: 'TVA19', rate: '19.000', base: '2500.000', amount: '475.000' }],
  totalTax: '475.000',
  total: '2975.000',
  invoices: [],
  quote: null,
  invoice: null,
  receivedBy: null,
  receiverRule: 'optional',
};
const validated: DeliveryNoteRow = {
  ...draft,
  status: 'validated',
  number: 'BL-2026-00001',
  issueDate: '2026-09-15',
  recordedCustomerName: 'Carthage Conseil',
  receivedBy: null,
  receiverRule: 'optional',
};

describe('DeliveryNotePage', () => {
  const shownOptions = signal<DeliveryNoteOptions | null>(options);
  const error = signal<DeliveryNotesError | null>(null);
  const readFailed = signal(false);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const shortSales = { confirmed: vi.fn<(said: readonly FieldRefusal[]) => Promise<boolean>>() };
  const note = signal<DeliveryNoteRow | null>(null);
  const facade = {
    options: shownOptions.asReadonly(),
    note: note.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refusals: refusals.asReadonly(),
    loadNote: vi.fn(),
    receivers: vi.fn(async () => []),
    correctReceiver: vi.fn(),
    deliveredCopyUrl: vi.fn(
      (companyId: string, id: string) =>
        `/api/companies/${companyId}/delivery-notes/${id}/pdf/delivered`,
    ),
    pickCustomers: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? customers.filter((each) => asked.ids.includes(each.id)) : customers,
    ),
    // The open note's customer, read as the picker's rows are; null is a failed read.
    readCustomers: vi.fn(
      async (companyId: string, ids: readonly string[]): Promise<CustomerOption[] | null> =>
        facade.pickCustomers(companyId, { ids }),
    ),
    pickProducts: vi.fn(async (_companyId: string, asked: PickAsked) =>
      'ids' in asked ? products.filter((each) => asked.ids.includes(each.id)) : products,
    ),
    productPrice: vi.fn(async () => null as unknown),
    create: vi.fn(),
    revise: vi.fn(),
    reviseAndValidate: vi.fn(),
    nextNumber: vi.fn(),
    reviseValidateAndDeliver: vi.fn(),
    deliver: vi.fn(),
    cancel: vi.fn(),
    duplicate: vi.fn(),
    invoice: vi.fn(),
    invoicePart: vi.fn(),
    draftsOf: vi.fn(),
    clearError: vi.fn(),
    credit: vi.fn(async () => null as unknown),
    left: vi.fn(),
    preview: vi.fn(),
    pdfUrl: (companyId: string, id: string) =>
      `/api/companies/${companyId}/delivery-notes/${id}/pdf`,
  };
  const scans = { piecesPerScan: vi.fn(), named: vi.fn() };
  const inventory = { onHand: vi.fn(), failedMoves: vi.fn() };
  const display = {
    show: vi.fn(),
    total: vi.fn(),
    reprice: vi.fn(),
    clear: vi.fn(),
    openWindow: vi.fn(),
  };
  const granted = new Set<string>();
  const modules = new Set<string>(['delivery_notes', 'invoices']);
  const deletes = { remove: vi.fn() };
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', timezone: 'Africa/Tunis' },
      plannedModules: [
        { key: 'mailing', planned: 'v1' },
        { key: 'whatsapp', planned: 'v1' },
        { key: 'quotes', planned: 'v1' },
      ],
    }),
    hasPermission: (permission: string) => granted.has(permission),
    grantedByRole: (permission: string) => granted.has(permission),
    hasModule: (module: string) => modules.has(module),
  };
  let fixture: ComponentFixture<DeliveryNotePage>;

  /** What a multiple Select offers: opened, its options' test ids read, closed. Nothing when it is not there. */
  async function offered(testId: string): Promise<string[]> {
    const trigger = q(testId);
    if (trigger === null) return [];
    trigger.click();
    await settle();
    const listbox = document.body.querySelector('[role="listbox"]');
    const ids = Array.from(listbox?.querySelectorAll('[role="option"]') ?? []).map(
      (option) => option.getAttribute('data-testid') ?? '',
    );
    listbox?.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await settle();
    return ids;
  }

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  // A menu and a dialog open in the CDK overlay, which hangs off the body rather than the component.
  const over = (testId: string): HTMLElement | null =>
    document.body.querySelector(
      `.cdk-overlay-container [data-testid="${testId}"]`,
    ) as HTMLElement | null;

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  /** The question before a number is given, which waits for the number the draft would take now. */
  async function asked(): Promise<void> {
    await settle();
    await vi.waitFor(() => expect(over('confirm-message')).not.toBeNull());
  }

  function type(testId: string, value: string): void {
    typeIn(q(testId) as HTMLInputElement, value);
  }

  function typeIn(input: HTMLInputElement, value: string): void {
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

  /**
   * Picks a row in a picker. Nothing is typed: the field asks the API once as it opens, on no words at all, so what
   * a person sees before typing is already there — which is exactly what the screen does.
   */
  async function pick(testId: string, label: string): Promise<void> {
    (q(testId) as HTMLInputElement).dispatchEvent(new Event('focusin'));
    await settle();
    const option = Array.from(document.body.querySelectorAll<HTMLElement>('mat-option')).find(
      (each) => each.textContent?.trim() === label,
    );
    expect(option, label).toBeDefined();
    option!.click();
    await settle();
  }

  async function open(deliveryNoteId: string | undefined): Promise<void> {
    fixture = TestBed.createComponent(DeliveryNotePage);
    if (deliveryNoteId !== undefined) {
      fixture.componentRef.setInput('deliveryNoteId', deliveryNoteId);
    }
    await settle();
    // The customer an open note names is resolved by id, one turn after the note itself. Flushing the
    // microtasks is enough and costs nothing: a second whenStable() per open makes this suite time out.
    await Promise.resolve();
    await Promise.resolve();
    fixture.detectChanges();
  }

  function arrange(): void {
    deletes.remove.mockReset().mockResolvedValue(true);
    scans.piecesPerScan.mockReset().mockResolvedValue(null);
    scans.named.mockReset().mockResolvedValue(null);
    Object.values(display).forEach((each) => each.mockReset());
    error.set(null);
    readFailed.set(false);
    refusals.set([]);
    note.set(null);
    granted.clear();
    [
      'delivery_note.read',
      'delivery_note.write',
      'delivery_note.remove',
      'delivery_note.validate',
      'invoice.write',
      'customer.read',
      'invoice.read',
    ].forEach((each) => granted.add(each));
    modules.clear();
    ['delivery_notes', 'invoices'].forEach((each) => modules.add(each));
    shownOptions.set(options);
    inventory.onHand.mockReset().mockResolvedValue([]);
    inventory.failedMoves.mockReset().mockResolvedValue([]);
    facade.preview.mockReset().mockResolvedValue(null);
    facade.invoice.mockReset().mockResolvedValue('i7');
    facade.invoicePart.mockReset().mockResolvedValue({ kept: 'i7' });
    facade.draftsOf.mockReset().mockResolvedValue([]);
    facade.loadNote.mockReset().mockResolvedValue(undefined);
    facade.create.mockReset().mockResolvedValue({ ...draft, id: 'n9' });
    facade.revise.mockReset().mockResolvedValue(draft);
    facade.reviseAndValidate.mockReset().mockResolvedValue(validated);
    facade.nextNumber.mockReset().mockResolvedValue(null);
    facade.reviseValidateAndDeliver
      .mockReset()
      .mockResolvedValue({ ...validated, status: 'delivered' });
    facade.deliver.mockReset().mockResolvedValue({ kept: { ...validated, status: 'delivered' } });
    facade.cancel.mockReset().mockResolvedValue({ ...validated, status: 'cancelled' });
    facade.duplicate.mockReset().mockResolvedValue({ ...draft, id: 'n8' });
    shortSales.confirmed.mockReset().mockResolvedValue(false);
    TestBed.configureTestingModule({
      imports: [DeliveryNotePage],
      providers: [
        ...provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: DeliveryNotesFacade, useValue: facade },
        { provide: ShortSales, useValue: shortSales },
        { provide: ProductScans, useValue: scans },
        { provide: InventoryFacade, useValue: inventory },
        { provide: CustomerDisplay, useValue: display },
        { provide: AuthFacade, useValue: auth },
        { provide: RecordDeletes, useValue: deletes },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: TYPING_PAUSE, useValue: 0 },
      ],
    });
  }

  // The page's first render on a fresh worker costs several cases' time, and under a loaded machine it outran the first
  // case's five seconds: it is paid here, once, under the hook's own limit.
  beforeAll(async () => {
    arrange();
    note.set(draft);
    await open('n1');
    fixture.destroy();
    TestBed.resetTestingModule();
  });

  beforeEach(arrange);

  /** The preview's answer, asked once typing rests: the zero delay, the API's promise, then what it sets. */
  async function figuresAnswered(): Promise<void> {
    await settle();
    await new Promise((resolve) => setTimeout(resolve, 0));
    for (let i = 0; i < 5; i++) await Promise.resolve();
    await settle();
  }

  const text = (testId: string): string => (q(testId)?.textContent ?? '').replace(/\s+/g, ' ');

  const typedFigures = {
    lines: [
      {
        amount: '3750.000',
        discount: '0.000',
        net: '3750.000',
        documentDiscount: '0.000',
        taxes: [{ code: 'TVA19', base: '3750.000', amount: '712.500' }],
        total: '4462.500',
        sentFrom: 0,
      },
    ],
    subtotalNet: '3750.000',
    documentDiscount: '0.000',
    savings: '0.000',
    totalNet: '3750.000',
    taxes: [{ code: 'TVA19', rate: '19.000', base: '3750.000', amount: '712.500' }],
    totalTax: '712.500',
    fixedTaxes: [],
    total: '4462.500',
    withholdings: [],
    netToPay: '4462.500',
  };

  // docs/SPEC.md § 7, the live line figures (row 224): a delivery note is worked out as it is typed, as an invoice is.
  it('works the note out as it is typed, and shows each line and the totals as they would be saved', async () => {
    note.set(draft);
    await open('n1');
    facade.preview.mockResolvedValue(typedFigures);

    type('line-0-quantity', '3');
    await figuresAnswered();

    expect(facade.preview).toHaveBeenLastCalledWith(
      'c1',
      'n1',
      expect.objectContaining({
        lines: [expect.objectContaining({ quantity: '3', lotCode: null })],
      }),
    );
    expect(text('line-0-net')).toContain('3 750,000');
    expect(text('line-0-total')).toContain('4 462,500');
    expect(text('delivery-note-total')).toContain('4 462,500');
    expect(text('delivery-note-totals-note')).toContain('document_figures.as_typed');
  });

  it('shows the saved figures while what is typed cannot be worked out', async () => {
    note.set(draft);
    await open('n1');

    type('line-0-price', '12a');
    await figuresAnswered();

    expect(facade.preview).not.toHaveBeenCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ lines: [expect.objectContaining({ unitPriceNet: '12a' })] }),
    );
    expect(q('line-0-net')).toBeNull();
    expect(text('delivery-note-total')).toContain('2 975,000');
    expect(text('delivery-note-totals-note')).toContain('delivery_notes.totals.as_saved');
  });

  it('goes back to the saved figures, never the last typed ones, once the API refuses what is typed', async () => {
    note.set(draft);
    await open('n1');
    facade.preview.mockResolvedValue(typedFigures);
    type('line-0-quantity', '3');
    await figuresAnswered();
    expect(text('delivery-note-total')).toContain('4 462,500');

    facade.preview.mockResolvedValue(null);
    type('line-0-quantity', '4');
    await figuresAnswered();

    expect(q('line-0-net')).toBeNull();
    expect(text('delivery-note-total')).toContain('2 975,000');
    expect(text('delivery-note-totals-note')).toContain('delivery_notes.totals.as_saved');
  });

  it('asks nothing for whoever may only read the draft, who sees what it was saved with', async () => {
    granted.delete('delivery_note.write');
    note.set(draft);
    await open('n1');
    await figuresAnswered();

    expect(facade.preview).not.toHaveBeenCalled();
    expect(text('delivery-note-total')).toContain('2 975,000');
    expect(text('delivery-note-totals-note')).toContain('delivery_notes.totals.as_saved');
  });

  it('lays the totals in the summary track, before the note itself', async () => {
    note.set(draft);
    await open('n1');
    await figuresAnswered();

    // Design proposal § 5: the figures stand in the summary track, read before the main one, which holds the rest.
    const summary = q('delivery-note-totals')?.closest('.twes-record-summary');
    expect(summary).not.toBeNull();
    const main = q('delivery-note-form')?.closest('.twes-record-main');
    expect(main).not.toBeNull();
    expect(main?.closest('.twes-record-summary')).toBeNull();
    expect(summary!.compareDocumentPosition(main!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  // One page a case: two pages in one case outran Vitest's five seconds under a gate's load.
  it.each([
    ['validate', 'N° BL-2026-00012'],
    ['validate-deliver', 'Livré N° BL-2026-00012'],
  ])(
    'says before %s the number the draft will carry, its total and who it is for',
    async (action, said) => {
      facade.nextNumber.mockResolvedValue('BL-2026-00012');
      note.set(draft);
      await open('n1');

      expect(facade.nextNumber).toHaveBeenCalledWith('c1', 'n1');
      q(`document-action-${action}`)!.click();
      await asked();

      const message = over('confirm-message')?.textContent ?? '';
      expect(message).toContain(said);
      expect(message).toContain('Carthage');
      expect(message).toMatch(/2\s?975/);
    },
  );

  // Another note numbered while this one stood open took the number read as it opened.
  it.each(['validate', 'validate-deliver'])(
    'asks before %s with the number the draft would carry now, not the one read as it opened',
    async (action) => {
      facade.nextNumber.mockResolvedValue('BL-2026-00012');
      note.set(draft);
      await open('n1');
      expect(facade.nextNumber).toHaveBeenCalledOnce();

      facade.nextNumber.mockResolvedValue('BL-2026-00013');
      q(`document-action-${action}`)!.click();
      await asked();

      await vi.waitFor(() =>
        expect(over('confirm-message')?.textContent).toContain('N° BL-2026-00013'),
      );
    },
  );

  it('says what validating does in general while something typed is unsaved, its total not yet known', async () => {
    facade.nextNumber.mockResolvedValue('BL-2026-00012');
    note.set(draft);
    await open('n1');

    type('line-0-quantity', '3');
    await settle();
    q('document-action-validate')!.click();
    await asked();

    expect(over('confirm-message')?.textContent ?? '').not.toContain('BL-2026-00012');
  });

  it('keeps each line’s figures with it when one above it is removed, until the API answers', async () => {
    const [line] = draft.lines;
    note.set({
      ...draft,
      lines: [line!, { ...line!, description: 'Pose', unitPriceNet: '40.0000' }],
    });
    const pose = { ...typedFigures.lines[0]!, net: '40.000', total: '47.600', sentFrom: 1 };
    facade.preview.mockResolvedValue({ ...typedFigures, lines: [typedFigures.lines[0]!, pose] });
    await open('n1');
    await figuresAnswered();
    expect(text('line-1-total')).toContain('47,600');

    facade.preview.mockReturnValue(new Promise(() => undefined));
    q('line-0-remove')!.click();
    await figuresAnswered();

    expect(text('line-0-total')).toContain('47,600');
  });

  it('asks nothing of a validated note', async () => {
    note.set(validated);
    await open('n1');
    await figuresAnswered();
    expect(facade.preview).not.toHaveBeenCalled();
    expect(text('delivery-note-total')).toContain('2 975,000');
  });

  it('asks nothing of a new note before it names its customer', async () => {
    note.set(null);
    await open(undefined);
    type('line-0-price', '10');
    await figuresAnswered();
    expect(facade.preview).not.toHaveBeenCalled();
    expect(q('delivery-note-totals')).toBeNull();
  });

  // Row 224: a note's lines say what is on hand where the note is made, as an invoice's do.
  describe('the stock under each line', () => {
    const fivePieces = [{ productId: 'p1', unitId: 'u1', onHand: '5.000' }];
    const stock = (): string => (q('line-0-stock')?.textContent ?? '').replace(/\s+/g, ' ');

    beforeEach(() => {
      modules.add('inventory');
      granted.add('stock.read');
      inventory.onHand.mockResolvedValue(fivePieces);
    });

    it('says what is on hand where the note is made, and in red when the note would leave too few', async () => {
      note.set(draft);
      await open('n1');
      await settle();

      expect(inventory.onHand).toHaveBeenLastCalledWith('c1', 'e1', ['p1']);
      expect(stock()).toContain('delivery_notes.lines.stock_left');
      expect(q('line-0-stock')?.classList).not.toContain('text-error');

      type('line-0-quantity', '7');
      await settle();
      expect(q('line-0-stock')?.classList).toContain('text-error');
      // Typing a quantity asks nothing more: what is on hand did not move.
      expect(inventory.onHand).toHaveBeenCalledTimes(1);
    });

    it('reads what is on hand again when anyone records stock, so the line never says what was taken since', async () => {
      note.set(draft);
      await open('n1');
      await settle();
      expect(inventory.onHand).toHaveBeenCalledTimes(1);

      await announceSaved('stock', 'm1');
      await settle();
      expect(inventory.onHand).toHaveBeenCalledTimes(2);
      expect(inventory.onHand).toHaveBeenLastCalledWith('c1', 'e1', ['p1']);
    });

    it('reads the shelves again when the note is made at another establishment', async () => {
      shownOptions.set({
        ...options,
        establishments: [
          ...options.establishments,
          { id: 'e2', code: 'DEPOT', name: 'Dépôt', isDefault: false, isActive: true },
        ],
      });
      note.set(draft);
      await open('n1');
      await settle();
      expect(inventory.onHand).toHaveBeenLastCalledWith('c1', 'e1', ['p1']);

      const page = fixture.componentInstance as unknown as { form: () => FormGroup };
      page.form().controls['establishmentId']!.setValue('e2');
      await settle();

      expect(inventory.onHand).toHaveBeenLastCalledWith('c1', 'e2', ['p1']);
      expect(inventory.onHand).toHaveBeenCalledTimes(2);
    });

    it('tells a line counted in another unit only what is on hand, since it moves none', async () => {
      shownOptions.set({
        ...options,
        units: [...options.units, { id: 'u2', code: 'KGM', name: 'Kilogramme', decimals: 3 }],
      });
      note.set({ ...draft, lines: [{ ...draft.lines[0]!, unitId: 'u2' }] });
      await open('n1');
      await settle();

      expect(stock()).toContain('delivery_notes.lines.stock_on_hand');
      expect(stock()).not.toContain('delivery_notes.lines.stock_left');
    });

    it.each([
      ['a line of its own goods', '', true],
      ['a line handing over an invoice’s goods, which the invoice took out already', 'il1', false],
    ])('offers what could stand in for a short product on %s: %#', async (_, source, offered) => {
      note.set({ ...draft, lines: [{ ...draft.lines[0]!, sourceInvoiceLineId: source || null }] });
      await open('n1');
      await settle();

      expect(fixture.nativeElement.querySelector('app-line-substitutes') !== null).toBe(offered);
    });

    // One page each: four pages in one case outran its five seconds under a loaded gate.
    it.each([
      ['without stock.read', () => granted.delete('stock.read')],
      ['with the module off', () => modules.delete('inventory')],
      ['to a reader', () => granted.delete('delivery_note.write')],
      ['on a validated note', () => note.set(validated)],
    ])('says nothing and asks nothing %s', async (_situation, arrange) => {
      note.set(draft);
      arrange();
      await open('n1');
      await settle();

      expect(q('line-0-stock')).toBeNull();
      expect(inventory.onHand).not.toHaveBeenCalled();
    });

    it('is typed the same when what is on hand cannot be read', async () => {
      inventory.onHand.mockResolvedValue([]);
      note.set(draft);
      await open('n1');
      await settle();

      expect(q('line-0-stock')).toBeNull();
      expect((q('line-0-quantity') as HTMLInputElement).disabled).toBe(false);
    });
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a page names nothing it has not loaded.
  it('titles a delivery note still loading as nothing, never as a new one', async () => {
    await open('n1');

    const title = q('delivery-note-title');
    expect(title?.textContent?.trim()).toBe('');
    expect(title?.getAttribute('aria-hidden')).toBe('true');
  });

  it('titles the page for a new delivery note as new', async () => {
    await open(undefined);

    expect(q('delivery-note-title')?.textContent).toContain('delivery_notes.new_title');
    expect(q('delivery-note-title')?.getAttribute('aria-hidden')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26 10:08 and 18:17 (row 150, slice 5).

  /** What the « ⋮ » menu lists under a test id prefix, in order, its headings left out. */
  async function inMenu(prefix: string): Promise<string[]> {
    const more = q('document-more');
    if (more === null) return [];
    more.click();
    await settle();
    const listed = [
      ...document.body.querySelectorAll(`.cdk-overlay-container [data-testid^="${prefix}"]`),
    ]
      .map((each) => each.getAttribute('data-testid') ?? '')
      .filter((id) => !id.endsWith('-heading') && id !== 'document-menu-final');
    (document.activeElement as HTMLElement | null)?.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
    );
    await settle();
    return listed;
  }
  /** What the menu lists as coming (audit 2026-10-06 V-3: no longer a group in the bar). */
  const plannedInMenu = () => inMenu('document-planned-');

  it('offers nothing planned while a delivery note is new', async () => {
    await open(undefined);
    expect(await plannedInMenu()).toEqual([]);
  });

  it('shows what a delivery note will offer once its planned modules ship', async () => {
    TestBed.inject(ThemeFacade).setShowComing(true);
    note.set(draft);
    await open('n1');
    expect(await plannedInMenu()).toEqual([
      'document-planned-mailing',
      'document-planned-whatsapp',
    ]);
  });

  // A failed read is said as one, never as a note naming nobody, and the customer can be read again.
  it('says the customer it names could not be read, saves nothing until it is read again, then saves', async () => {
    facade.readCustomers.mockResolvedValueOnce(null);
    note.set(draft);
    await open('n1');

    expect(q('delivery-note-customer-unread')?.textContent).toContain('documents.customer_unread');
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).not.toHaveBeenCalled();
    expect(q('delivery-note-customer-error')).toBeNull();
    expect(document.activeElement).toBe(q('delivery-note-customer-reread'));

    q('delivery-note-customer-reread')!.click();
    await vi.waitFor(() => expect(q('delivery-note-customer-unread')).toBeNull());
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toEqual(expect.objectContaining({ customerId: 'k1' }));
  });

  // The page is reused from one note to the next: a customer read for the first may answer over the second.
  it('shows the customer of the note open, never one read late for the note left', async () => {
    let late: (rows: CustomerOption[]) => void = () => undefined;
    facade.readCustomers.mockReturnValueOnce(new Promise((resolve) => (late = resolve)));
    note.set(draft);
    await open('n1');

    facade.readCustomers.mockResolvedValueOnce([{ ...customers[0], id: 'k7', name: 'Hannibal' }]);
    note.set({ ...draft, id: 'n2', customerId: 'k7' });
    fixture.componentRef.setInput('deliveryNoteId', 'n2');
    await settle();
    late([customers[0]]);
    await settle();

    expect((q('delivery-note-customer') as HTMLInputElement).value).toContain('Hannibal');
  });

  it('names nobody while the customer of the note just opened is read, then says it could not be', async () => {
    note.set(draft);
    await open('n1');
    let unread: (rows: null) => void = () => undefined;
    facade.readCustomers.mockReturnValueOnce(new Promise((resolve) => (unread = resolve)));
    note.set({ ...draft, id: 'n2', customerId: 'k7' });
    fixture.componentRef.setInput('deliveryNoteId', 'n2');
    await settle();
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('');

    unread(null);
    await vi.waitFor(() => expect(q('delivery-note-customer-unread')).not.toBeNull());
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('');
  });

  // An open note's customer is read after the note: a save pressed before it lands waits for it.
  it('saves a draft pressed before its customer is read once it is, never asking for one', async () => {
    let customerRead: () => void = () => undefined;
    const usual = facade.pickCustomers.getMockImplementation()!;
    onTestFinished(() => void facade.pickCustomers.mockImplementation(usual));
    facade.pickCustomers.mockImplementation(async (_companyId: string, asked: PickAsked) => {
      if (!('ids' in asked)) return customers;
      await new Promise<void>((resolve) => (customerRead = resolve));
      return customers.filter((each) => asked.ids.includes(each.id));
    });
    note.set(draft);
    await open('n1');

    q('document-action-save')!.click();
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).not.toHaveBeenCalled();
    expect(q('delivery-note-customer-error')).toBeNull();

    customerRead();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toEqual(expect.objectContaining({ customerId: 'k1' }));
    await settle();
    expect(facade.revise).toHaveBeenCalledTimes(1);
    expect(q('delivery-note-customer-error')).toBeNull();
  });

  it('drops the refusal of a customer switched off once another is picked', async () => {
    note.set(draft);
    await open('n1');
    error.set('customer_unavailable');
    await settle();
    expect(q('delivery-note-error')).not.toBeNull();

    facade.clearError.mockClear().mockImplementationOnce(() => error.set(null));
    await pick('delivery-note-customer', 'CLI-2 · Export SA');

    expect(facade.clearError).toHaveBeenCalled();
    expect(q('delivery-note-error')).toBeNull();
  });

  it('asks for the customer under the heading of its own section', async () => {
    await open(undefined);
    q('document-action-save')!.click();
    await settle();

    const section = q('delivery-note-customer')?.closest('fieldset');
    expect(section?.querySelector('.twes-form-section-title')?.textContent).toContain(
      'delivery_notes.sections.parties',
    );
    expect(q('delivery-note-customer-error')?.closest('fieldset')).toBe(section);
    expect(q('delivery-note-customer')?.getAttribute('aria-invalid')).toBe('true');
  });

  // A refused save shows every error and puts the cursor where the first one is, the customer first, then the lines.
  it('puts the cursor in the first field a save finds wrong: the customer, then a line', async () => {
    await open(undefined);
    q('document-action-save')!.click();
    await settle();
    expect(document.activeElement?.id).toBe('delivery-note-customer-input');

    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    type('line-0-quantity', '');
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('line-0-quantity'));
  });

  it('saves what was typed while the first save was on its way into the record it made, whoever received added once to the contacts', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    granted.add('customer.write');
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    type('delivery-note-receiver-name', 'Karim Jaziri');
    await settle();
    q('delivery-note-receiver-add')!.querySelector('input')!.click();
    await settle();
    facade.create.mockImplementationOnce(async () => {
      type('line-0-quantity', '7');
      return {
        ...draft,
        id: 'n9',
        version: 4,
        receivedBy: { name: 'Karim Jaziri', contactId: 'ct9' },
      };
    });
    facade.revise.mockResolvedValue({
      ...draft,
      id: 'n9',
      version: 4,
      receivedBy: { name: 'Karim Jaziri', contactId: 'ct9' },
    });
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n9'], { replaceUrl: true }),
    );
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'n9',
      expect.objectContaining({
        lines: [expect.objectContaining({ quantity: '7' })],
        receivedBy: { contactId: 'ct9', name: null, addToContacts: false },
      }),
      4,
    );
    expect(facade.revise.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        receivedBy: { contactId: null, name: 'Karim Jaziri', addToContacts: true },
      }),
    );
  });

  it('drafts a note for a customer with a line filled from a product, then opens it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(facade.loadNote).toHaveBeenCalledWith('c1', null);
    expect(q('document-action-validate')).toBeNull();
    expect(q('document-action-pdf')).toBeNull();

    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    type('line-0-quantity', '2');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        customerId: 'k1',
        establishmentId: 'e1',
        lines: [
          {
            productId: 'p1',
            description: 'Portable 14"',
            quantity: '2',
            unitId: 'u1',
            unitPriceNet: '1250.000',
            taxComponentIds: ['t1'],
            lotCode: null,
          },
        ],
      }),
    );
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('delivery_notes.saved');
  });

  it("names who will receive on a new note: a name typed, added to the customer's contacts when ticked", async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    type('delivery-note-receiver-name', ' Karim Jaziri ');
    await settle();
    expect(
      q('delivery-note-receiver-add'),
      'adding to the contacts takes the right to change customers',
    ).toBeNull();
    granted.add('customer.write');
    type('delivery-note-receiver-name', ' Karim Jaziri ');
    await settle();
    const add = q('delivery-note-receiver-add')?.querySelector('input');
    expect(add, 'a name that is no contact may be added to them').toBeTruthy();
    add!.click();
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        receivedBy: { contactId: null, name: 'Karim Jaziri', addToContacts: true },
      }),
    );
  });

  it('offers a contact another person added to the customer while the draft is open', async () => {
    // The clerk typed a name the owner had just added, ticked « Ajouter aux contacts », and the customer gained it twice.
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    await vi.waitFor(() => expect(facade.receivers).toHaveBeenCalledWith('c1', 'k1'));
    facade.receivers.mockClear();

    await announceSaved('contact', 'p9', { id: 'u2', name: 'Nadia' }, 'contact.created');

    expect(facade.receivers).toHaveBeenCalledWith('c1', 'k1');
  });

  // docs/SPEC.md § 7, 2026-09-19 21:55: a line's figures show the French decimal comma and take a comma or a point.
  // docs/SPEC.md § 7, 2026-09-23: a carton scanned into a line delivers the pieces it holds.
  it('shows each product’s main photo beside its words in a line’s picker', async () => {
    await open(undefined);
    (q('line-0-product') as HTMLInputElement).dispatchEvent(new Event('focusin'));
    await settle();

    const option = document.body.querySelector('[data-testid="line-0-product-option-p1"]');
    expect(option?.querySelector('img')?.getAttribute('src')).toBe(
      '/api/companies/c1/products/p1/photos/ph1/content?size=small',
    );
    expect(option?.textContent?.trim()).toBe('ART-1 · Portable 14"');
  });

  it('puts on a line the pieces a scanned pack holds', async () => {
    await open(undefined);
    scans.piecesPerScan.mockResolvedValue(12);
    const field = q('line-0-product') as HTMLInputElement;
    field.dispatchEvent(new Event('focusin'));
    for (const at of [...'13017620422000'].keys()) typeIn(field, '13017620422000'.slice(0, at + 1));
    field.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await settle();
    await vi.waitFor(() =>
      expect(scans.piecesPerScan).toHaveBeenCalledWith('13017620422000', 'p1'),
    );
    await settle();

    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('12');
  });

  it('prices a line for the pieces of the pack scanned into it, not for the one it started with', async () => {
    modules.add('price_lists');
    facade.productPrice.mockReset().mockImplementation((async (
      _company: string,
      _product: string,
      _customer: string | null,
      quantity: string,
    ) => ({
      unitPriceNet: quantity === '12' ? '8.0000' : '10.0000',
      priceListName: 'Gros',
    })) as unknown as () => Promise<unknown>);
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    scans.piecesPerScan.mockResolvedValue(12);
    const field = q('line-0-product') as HTMLInputElement;
    field.dispatchEvent(new Event('focusin'));
    for (const at of [...'13017620422000'].keys()) typeIn(field, '13017620422000'.slice(0, at + 1));
    field.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Enter', keyCode: 13, bubbles: true, cancelable: true }),
    );
    await vi.waitFor(async () => {
      await settle();
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('12');
    });
    await settle();

    expect((q('line-0-price') as HTMLInputElement).value).toBe('8,000');
  });

  it('shows a line’s price with a decimal comma, and sends a typed comma as a point', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    expect((q('line-0-price') as HTMLInputElement).value).toBe('1250,000');

    type('line-0-quantity', '2,000');
    type('line-0-price', '1250,5');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        lines: [expect.objectContaining({ quantity: '2.000', unitPriceNet: '1250.5' })],
      }),
    );
  });

  it('does not send a line the API would refuse, and says what is wrong with it', async () => {
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    type('line-0-description', 'Pièce');
    type('line-0-price', '10');
    type('line-0-quantity', '0');
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).not.toHaveBeenCalled();
    expect(q('line-0-quantity-error')).not.toBeNull();
  });

  it('adds and removes lines', async () => {
    note.set(draft);
    await open('n1');
    q('line-add')!.click();
    await settle();
    expect(q('line-1-description')).not.toBeNull();

    q('line-0-remove')!.click();
    await settle();
    expect(q('line-1-description')).toBeNull();
    expect((q('line-0-description') as HTMLInputElement).value).toBe('');
  });

  it('revises a draft and validates what is on screen', async () => {
    note.set(draft);
    await open('n1');
    expect(facade.loadNote).toHaveBeenCalledWith('c1', 'n1');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('2');
    expect(q('delivery-note-totals')?.textContent?.replace(/\s+/g, ' ')).toContain('TVA 19 %');
    expect(q('delivery-note-totals')?.textContent).not.toContain('TVA19');
    expect(q('delivery-note-totals')?.textContent?.replace(/\s/g, ' ')).toContain('2 975,000');

    type('line-0-quantity', '3');
    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '3' })] }),
      1,
    );
    expect(successToasts()).toContain('delivery_notes.saved');

    type('line-0-quantity', '4');
    q('document-action-validate')!.click();
    await asked();
    // Numbering is for good, so neither a click nor the bare key V validates unasked (EFF-01).
    expect(facade.reviseAndValidate).not.toHaveBeenCalled();
    over('confirm-run')!.click();
    await settle();
    expect(facade.reviseAndValidate).toHaveBeenCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '4' })] }),
      1,
      expect.any(Function),
      false,
    );
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['delivery_notes.validated:corrigeable']),
    );
    expect(effectsSaid()).toEqual([
      {
        key: 'delivery_notes.validated',
        params: {
          number: 'BL-2026-00001',
          party: 'Carthage Conseil',
          total: TestBed.inject(FormatFacade).amount('2975.000', 3),
          currency: 'TND',
        },
      },
    ]);
  });

  // docs/SPEC.md § 7, 2026-09-21 17:25: the step people skip is one action doing both moves, beside the two.
  it('validates and delivers what is on screen in one step, asked first', async () => {
    note.set(draft);
    await open('n1');
    expect(q('document-action-validate')).not.toBeNull();
    type('line-0-quantity', '5');
    q('document-action-validate-deliver')!.click();
    await asked();
    expect(facade.reviseValidateAndDeliver).not.toHaveBeenCalled();
    expect(over('confirm-run')?.textContent).toContain('delivery_notes.actions.validate_deliver');
    over('confirm-run')!.click();
    await settle();
    expect(facade.reviseValidateAndDeliver).toHaveBeenCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '5' })] }),
      1,
      expect.any(Function),
      false,
    );
    expect(facade.reviseAndValidate).not.toHaveBeenCalled();
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['delivery_notes.validated_delivered:corrigeable']),
    );
    expect(effectsSaid()[0]?.params).toEqual({
      number: 'BL-2026-00001',
      party: 'Carthage Conseil',
      total: TestBed.inject(FormatFacade).amount('2975.000', 3),
      currency: 'TND',
    });
  });

  // A sale beyond the stock recorded is said in its own dialog before anything is numbered.
  for (const [action, call, toast] of [
    ['validate', 'reviseAndValidate', 'delivery_notes.validated:corrigeable'],
    [
      'validate-deliver',
      'reviseValidateAndDeliver',
      'delivery_notes.validated_delivered:corrigeable',
    ],
  ] as const) {
    it(`numbers the note on the version the question was asked about (${action})`, async () => {
      facade[call].mockImplementationOnce(
        async (_c: string, _i: string, _input: unknown, _v: number, revised: () => void) => {
          note.set({ ...draft, version: 2 });
          revised();
          error.set('invalid');
          return null;
        },
      );
      shortSales.confirmed.mockImplementationOnce(async () => {
        facade.loadNote.mockImplementationOnce(async () => {
          note.set({ ...draft, notesInternal: 'Quai 2', version: 3 });
        });
        await announceSaved('delivery_note', 'n1');
        return true;
      });
      note.set(draft);
      await open('n1');
      q(`document-action-${action}`)!.click();
      await asked();
      over('confirm-run')!.click();
      await settle();

      // A save made while the question was open is refused as such, never written over with what was read before it.
      await vi.waitFor(() => expect(facade[call]).toHaveBeenCalledTimes(2));
      expect(note()?.version).toBe(3);
      expect(facade[call].mock.lastCall?.[3]).toBe(2);
      error.set(null);
    });

    it(`asks once about a sale beyond the stock when pressed again meanwhile (${action})`, async () => {
      // The question's words are fetched the first time, and nothing marks the page busy until it opens.
      let answer: (confirmed: boolean) => void = () => undefined;
      shortSales.confirmed.mockReturnValue(new Promise((resolve) => (answer = resolve)));
      facade[call].mockResolvedValueOnce(null);
      note.set(draft);
      await open('n1');
      for (let press = 0; press < 2; press++) {
        q(`document-action-${action}`)!.click();
        await asked();
        over('confirm-run')!.click();
        await settle();
      }
      expect(shortSales.confirmed).toHaveBeenCalledOnce();
      expect(facade[call]).toHaveBeenCalledOnce();

      answer(true);
      await vi.waitFor(() => expect(effectToasts()).toEqual([toast]));
      expect(facade[call]).toHaveBeenCalledTimes(2);
    });

    it(`numbers the note once a sale beyond the stock is confirmed (${action})`, async () => {
      const short: FieldRefusal = {
        field: 'lines[0].quantity',
        reason: 'stock_short_to_confirm',
        params: { name: 'Vis', wanted: '3', on_hand: '1' },
      };
      facade[call].mockImplementationOnce(async () => {
        error.set('invalid');
        refusals.set([short]);
        return null;
      });
      shortSales.confirmed.mockResolvedValueOnce(true);
      note.set(draft);
      await open('n1');
      type('line-0-quantity', '3');
      q(`document-action-${action}`)!.click();
      await asked();
      over('confirm-run')!.click();
      await settle();

      await vi.waitFor(() => expect(facade[call]).toHaveBeenCalledTimes(2));
      expect(shortSales.confirmed).toHaveBeenCalledWith([short]);
      expect(facade[call]).toHaveBeenLastCalledWith(
        'c1',
        'n1',
        expect.anything(),
        expect.anything(),
        expect.any(Function),
        true,
      );
      await vi.waitFor(() => expect(effectToasts()).toEqual([toast]));
      error.set(null);
    });
  }

  it('numbers nothing when a sale beyond the stock is not confirmed, and says it on its line', async () => {
    facade.reviseAndValidate.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        {
          field: 'lines[0].quantity',
          reason: 'stock_short',
          params: { name: 'Vis', wanted: '3', on_hand: '1' },
        },
      ]);
      return null;
    });
    note.set(draft);
    await open('n1');
    type('line-0-quantity', '3');
    q('document-action-validate')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('line-0-quantity-error')?.textContent).toContain(
        'Vis : il en faut 3, le stock en compte 1.',
      ),
    );
    expect(facade.reviseAndValidate).toHaveBeenCalledTimes(1);
    expect(effectToasts()).toEqual([]);
    error.set(null);
  });

  /** The next save is refused as made over a version saved since, and the read after it brings that version. */
  function savedSinceBy(call: 'revise' | 'reviseAndValidate' | 'reviseValidateAndDeliver'): void {
    facade[call].mockImplementationOnce(async () => {
      error.set('record_changed');
      return null;
    });
    facade.clearError.mockImplementationOnce(() => error.set(null));
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...draft, version: 2, customerReference: 'BC-7' }),
    );
  }

  /** The next save is refused for that field. */
  function refusedOn(field: string): void {
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field, reason: 'unknown_reason', params: {} }]);
      return null;
    });
  }

  it.each([
    ['the header', 'the lines', 'customerReference', 'line-0-quantity', '4'],
    ['a line', 'the header', 'lines[0].quantity', 'field-customerReference', 'BC-9'],
    ['« Reçu par »', 'the lines', 'receivedBy', 'line-0-quantity', '4'],
  ])(
    'asks the API again once what it refused in %s is mended in %s',
    async (_refused, _mended, field, mended, value) => {
      note.set(draft);
      await open('n1');
      refusedOn(field);
      type('line-0-quantity', '3');
      await settle();
      q('document-action-save')!.click();
      await settle();
      await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledOnce());

      type(mended, value);
      await settle();
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledTimes(2);
    },
  );

  it('puts the cursor on the line field the API refused', async () => {
    note.set(draft);
    await open('n1');
    refusedOn('lines[0].quantity');
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() => expect(document.activeElement).toBe(q('line-0-quantity')));
  });

  it('no longer says the customer refused once the same save is kept', async () => {
    note.set(draft);
    await open('n1');
    refusedOn('customerId');
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(q('delivery-note-customer-refused')).not.toBeNull());

    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(successToasts()).toContain('delivery_notes.saved'));
    expect(q('delivery-note-customer-refused')).toBeNull();
  });

  it('puts the saved header, lines and receiver back on « Rétablir »', async () => {
    note.set({ ...draft, receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' } });
    await open('n1');
    const revert = () =>
      TestBed.inject(ScreenActions)
        .actions()
        .find((each) => each.id === 'revert');
    expect(revert()).toBeUndefined();
    type('field-customerReference', 'BC-12');
    type('line-0-quantity', '7');
    type('delivery-note-receiver-name', 'Mme Ben Salah');
    await settle();
    expect(revert()).toBeDefined();

    revert()!.run!();
    await settle();
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('2');
    expect((q('delivery-note-receiver-name') as HTMLInputElement).value).toBe('Sami Trabelsi');
    expect(revert()).toBeUndefined();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('says each refusal of a save under its field: a line’s on its line, the customer, the header', async () => {
    note.set(draft);
    await open('n1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        {
          field: 'lines[0].productId',
          reason: 'product_deactivated',
          params: { reference: 'VIS-M6' },
        },
        { field: 'customerId', reason: 'customer_deactivated', params: { number: 'C-0042' } },
        { field: 'customerReference', reason: 'invalid_text', params: { max: 64 } },
      ]);
      return null;
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('line-0-product-error')?.textContent).toContain(
        'Le produit « VIS-M6 » est désactivé.',
      ),
    );
    expect(q('delivery-note-customer-refused')?.textContent).toContain(
      'Le client « C-0042 » est désactivé.',
    );
    expect(q('field-error-customerReference')?.textContent).toContain(
      'Texte refusé : 64 caractères au plus.',
    );
    expect(q('delivery-note-error')).toBeNull();
  });

  it('puts the cursor in the product a line was refused for, when the save is pressed again', async () => {
    note.set(draft);
    await open('n1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        {
          field: 'lines[0].productId',
          reason: 'product_deactivated',
          params: { reference: 'VIS-M6' },
        },
      ]);
      return null;
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() => expect(q('line-0-product-error')).not.toBeNull());
    expect(q('line-0-product')?.getAttribute('aria-invalid')).toBe('true');

    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(q('line-0-product'));
  });

  it('says above the form what a line is refused for on a value it does not show', async () => {
    note.set({ ...draft, lines: [{ ...draft.lines[0]!, sourceInvoiceLineId: 'il1' }] });
    await open('n1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([
        { field: 'lines[0].sourceInvoiceLineId', reason: 'invalid_text', params: { max: 64 } },
      ]);
      return null;
    });
    type('line-0-quantity', '1');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('delivery-note-error')?.textContent).toContain('Texte refusé : 64 caractères'),
    );
  });

  it('puts the cursor in « Reçu par » when it alone is refused, wherever the person pressed from', async () => {
    note.set({ ...draft, receiverRule: 'required' });
    await open('n1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'receivedBy', reason: 'receiver_required', params: {} }]);
      return null;
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() => expect(q('delivery-note-receiver-error')).not.toBeNull());
    expect(document.activeElement).toBe(q('delivery-note-receiver-name'));
    expect(q('delivery-note-error')).toBeNull();
  });

  it('says above the form, in its own words, a refusal no field takes, and nothing there once the fields say it all', async () => {
    note.set(draft);
    await open('n1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lines', reason: 'lines_required', params: {} }]);
      return null;
    });
    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('delivery-note-error')?.textContent?.trim()).toBe('Ajoutez au moins une ligne.'),
    );
  });

  it('after a save refused as made over a version saved since, merges what was saved, says nothing was, and saves on it next', async () => {
    note.set(draft);
    await open('n1');
    savedSinceBy('revise');

    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7'),
    );

    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('3');
    expect(error()).toBeNull();
    expect(failureToasts()).toEqual(['live.saved_since']);
    expect(successToasts()).not.toContain('delivery_notes.saved');

    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenLastCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ customerReference: 'BC-7' }),
      2,
    );
  });

  for (const [action, call] of [
    ['validate', 'reviseAndValidate'],
    ['validate-deliver', 'reviseValidateAndDeliver'],
  ] as const) {
    it(`numbers nothing over a version saved since (${action}): it merges it and says so`, async () => {
      note.set(draft);
      await open('n1');
      savedSinceBy(call);

      q(`document-action-${action}`)!.click();
      await asked();
      over('confirm-run')!.click();
      await settle();
      await vi.waitFor(() =>
        expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7'),
      );

      expect(facade[call]).toHaveBeenCalledWith(
        'c1',
        'n1',
        expect.anything(),
        1,
        expect.any(Function),
        false,
      );
      expect(error()).toBeNull();
      expect(failureToasts()).toEqual(['live.saved_since']);
      expect(effectToasts()).toEqual([]);
    });
  }

  it('validates again on the version its kept save gave, when validating was refused after it', async () => {
    note.set(draft);
    await open('n1');
    facade.reviseAndValidate.mockImplementationOnce(
      async (_c: string, _n: string, _input: unknown, _v: number, revised: () => void) => {
        note.set({ ...draft, version: 2 });
        revised();
        error.set('invalid');
        return null;
      },
    );

    q('document-action-validate')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    error.set(null);
    q('document-action-validate')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    expect(facade.reviseAndValidate).toHaveBeenLastCalledWith(
      'c1',
      'n1',
      expect.anything(),
      2,
      expect.any(Function),
      false,
    );
  });

  it('offers validating and delivering only to whoever may do both, on a draft', async () => {
    note.set(draft);
    granted.delete('delivery_note.validate');
    await open('n1');
    expect(q('document-action-validate-deliver')).toBeNull();
    granted.add('delivery_note.validate');
    note.set(validated);
    await settle();
    expect(q('document-action-validate-deliver')).toBeNull();
  });

  it('counts what is typed on a note, so leaving it asks first (RCH-01)', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    note.set(draft);
    await open('n1');
    expect(unsaved.count()).toBe(0);
    type('line-0-quantity', '3');
    await settle();
    expect(unsaved.count()).toBeGreaterThan(0);
  });

  // The customer's row is read after the note: reading it is nobody's choice, so a regime set since takes nothing off.
  it('keeps the taxes a saved note charges a customer whose regime now refuses them', async () => {
    note.set({ ...draft, customerId: 'k2', customerName: 'Export SA' });
    facade.revise.mockResolvedValue({ ...draft, customerId: 'k2' });
    await open('n1');
    await settle();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    type('line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await vi.waitFor(() => expect(facade.revise).toHaveBeenCalledTimes(1));
    expect(facade.revise.mock.calls[0]![2]).toMatchObject({ lines: [{ taxComponentIds: ['t1'] }] });
  });

  // Its totals count the discount: a line that named none would not add up to them.
  it("says on each line of a note the discount its quote's or its invoice's line gives", async () => {
    const line = validated.lines[0]!;
    note.set({
      ...validated,
      lines: [
        { ...line, discountRate: '10.000', net: '2250.000' },
        { ...line, discountAmount: '33.069', net: '2466.931' },
        line,
      ],
    });
    await open('n1');
    await settle();

    expect(text('line-0-discount')).toMatch(/10/);
    expect(text('line-1-discount')).toMatch(/33[.,]069/);
    expect(text('line-2-discount')).not.toMatch(/[1-9]/);
  });

  it('shows a validated note with the taxes it was validated with, and nothing to save', async () => {
    note.set({ ...validated, customerId: 'k2' });
    await open('n1');
    await settle();

    expect(q('delivery-note-lines-issued')?.textContent).toContain('TVA 19 %');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  describe('with a unit and a tax switched off since its lines were written', () => {
    beforeEach(() => {
      shownOptions.set({
        ...options,
        units: [{ id: 'u2', code: 'HUR', name: 'Heure', decimals: 2 }],
        retiredUnits: options.units,
        taxes: [{ ...options.taxes[0]!, id: 't2', code: 'TVA7', name: 'TVA 7 %', rate: '7' }],
        retiredTaxes: options.taxes,
      });
    });

    it('names them on the validated lines', async () => {
      note.set(validated);
      await open('n1');

      expect(q('delivery-note-lines-issued')?.textContent).toContain('Unité');
      expect(q('delivery-note-lines-issued')?.textContent).toContain('TVA 19 %');
    });

    it('keeps them on the draft line that holds them, and offers them to no other', async () => {
      note.set(draft);
      await open('n1');
      expect(q('line-0-unit')?.textContent).toContain('Unité');

      q('line-0-taxes')!.click();
      await settle();
      document.body.querySelector<HTMLElement>('[data-testid="line-0-tax-TVA7"]')!.click();
      await settle();
      expect(q('line-0-taxes')?.textContent).toContain('TVA 19 %');
      expect(q('line-0-taxes')?.textContent).toContain('TVA 7 %');

      q('line-add')!.click();
      await settle();
      expect(q('line-1-unit')?.textContent).toContain('Heure');
      expect(await offered('line-1-taxes')).toEqual(['line-1-tax-TVA7']);
    });
  });

  it('counts a new note once a customer is picked', async () => {
    const unsaved = TestBed.inject(UnsavedChanges);
    await open(undefined);
    expect(unsaved.count()).toBe(0);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    expect(unsaved.count()).toBeGreaterThan(0);
  });

  // Round 2: a related field offers its link. The note's address starts from where the customer's goods go.
  it('copies where the customer’s goods go into the note’s address, still editable', async () => {
    // Saved, the new note is opened at its own address, which this test has no route for.
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined);
    expect(q('delivery-note-copy-customer-address')).toBeNull();

    await pick('delivery-note-customer', 'CLI-2 · Export SA');
    expect(q('delivery-note-copy-customer-address')).toBeNull();

    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    const field = (id: string): HTMLInputElement =>
      fixture.nativeElement.querySelector(`[data-testid="field-${id}"]`);
    typeIn(field('deliveryAddressLine2'), 'Porte 3');
    q('delivery-note-copy-customer-address')!.click();
    await settle();

    expect(
      [
        'deliveryAddressLine1',
        'deliveryAddressLine2',
        'deliveryPostalCode',
        'deliveryCity',
        'deliveryCountryCode',
      ].map((id) => field(id).value),
    ).toEqual(['12 rue de Marseille', '', '1000', 'Tunis', 'TN']);
    typeIn(field('deliveryCity'), 'La Marsa');
    await pick('line-0-product', 'ART-1 · Portable 14"');
    type('line-0-quantity', '2');
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({
        deliveryAddress: {
          line1: '12 rue de Marseille',
          line2: null,
          postalCode: '1000',
          city: 'La Marsa',
          countryCode: 'TN',
        },
      }),
    );
  });

  it('offers no copy of the customer’s address on a note that no longer changes', async () => {
    note.set({ ...draft, status: 'validated', number: 'BL-1' });
    await open('n1');
    expect(q('delivery-note-copy-customer-address')).toBeNull();
  });

  // The draft names its customer by id: the picker and the question before the number follow the name they go by today.
  it('names a draft’s customer anew in its picker and its question once they are renamed elsewhere', async () => {
    facade.nextNumber.mockResolvedValue('N-1');
    note.set(draft);
    await open('n1');
    facade.loadNote.mockImplementation(async () =>
      note.set({ ...draft, customerName: 'Carthage Groupe' }),
    );
    facade.readCustomers.mockResolvedValueOnce([{ ...customers[0]!, name: 'Carthage Groupe' }]);

    await announceSaved('customer', 'k1');
    await settle();

    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-1 · Carthage Groupe');
    q('document-action-validate')!.click();
    await asked();
    expect(over('confirm-message')?.textContent).toContain('Carthage Groupe');
  });

  it.each(['setting', 'customer'])(
    'keeps the customer just named and what is typed when a %s changes elsewhere',
    async (kind) => {
      note.set(draft);
      await open('n1');
      type('line-0-quantity', '7');
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      facade.loadNote.mockImplementation(async () => note.set({ ...draft }));

      await announceSaved(kind, 'k9');
      await settle();

      expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-2 · Export SA');
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
    },
  );

  // What a document offers is read beside it: a tax added on the fiscal page was offered only after a reload, and never
  // on a document not saved yet.
  it.each([
    ['unit', 'n1'],
    ['tax_component', 'n1'],
    ['establishment', 'n1'],
    ['tax_component', null],
  ])(
    'offers what the company offers today once a %s changes elsewhere, keeping what is typed (%s)',
    async (kind, id) => {
      note.set(id === null ? null : draft);
      await open(id ?? undefined);
      type('line-0-quantity', '7');
      await settle();
      facade.loadNote.mockImplementation(async () =>
        shownOptions.set({
          ...options,
          taxes: [...options.taxes, { ...options.taxes[0]!, id: 't7', code: 'TVA7' }],
        }),
      );
      const reads = facade.loadNote.mock.calls.length;

      await announceSaved(kind, 'x1');
      await settle();

      expect(facade.loadNote.mock.calls.slice(reads)).toEqual([['c1', id]]);
      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
      expect(await offered('line-0-taxes')).toContain('line-0-tax-TVA7');
    },
  );

  it('reads the note again when a setting moves, so « Reçu par » follows the rule now in force', async () => {
    note.set({
      ...validated,
      status: 'delivered',
      deliveryDate: '2026-09-20',
      receiverRule: 'off',
    });
    await open('n1');
    expect(await inMenu('document-menu-')).toEqual(['document-menu-cancel']);
    facade.loadNote.mockImplementation(async () => {
      note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20' });
    });

    const reads = facade.loadNote.mock.calls.length;
    await announceSaved('setting', 's1', { id: 'u2', name: 'Nadia' }, 'setting.changed');
    await settle();

    expect(facade.loadNote.mock.calls.slice(reads)).toEqual([['c1', 'n1']]);
    expect(await inMenu('document-menu-')).toEqual([
      'document-menu-correct-receiver',
      'document-menu-cancel',
    ]);
  });

  it('takes the header and lines another person saved into a quiet draft', async () => {
    note.set(draft);
    await open('n1');
    facade.loadNote.mockImplementation(async () => {
      note.set({
        ...draft,
        customerReference: 'BC-7',
        lines: [{ ...draft.lines[0], quantity: '5.000' }],
      });
    });

    await announceSaved('delivery_note', 'n1');
    await settle();

    expect(facade.loadNote).toHaveBeenLastCalledWith('c1', 'n1');
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect((q('line-0-quantity') as HTMLInputElement).value).toMatch(/^5/);
    expect(q('record-changed')).toBeNull();
  });

  it('keeps lines being edited when another person saved other lines, and offers theirs', async () => {
    note.set(draft);
    await open('n1');
    type('line-0-quantity', '3');
    facade.loadNote.mockImplementation(async () => {
      note.set({ ...draft, lines: [{ ...draft.lines[0], quantity: '5.000' }] });
    });

    await announceSaved('delivery_note', 'n1');
    await settle();

    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('3');
    expect(q('record-changed')).not.toBeNull();
    q('field-take-theirs-lines')!.click();
    await settle();
    expect((q('line-0-quantity') as HTMLInputElement).value).toMatch(/^5/);
    expect(q('field-conflict-lines')).toBeNull();
  });

  it('reads a locked note rather than showing a form nobody may fill in', async () => {
    // Design review finding 3: a locked note was a form with every control disabled, plus an empty box per
    // unfilled field. A draft stays a form, which is what a person came to fill in.
    note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20' });
    await open('n1');
    expect(q('delivery-note-view')).not.toBeNull();
    expect(q('delivery-note-form')).toBeNull();
    expect(q('delivery-note-customer')).toBeNull();
    // The customer is a picker beside the form, so the read view left it out (visual audit 2026-10-06, V-25).
    expect(q('delivery-note-view-customer-label')?.textContent).toContain(
      'delivery_notes.fields.customerId',
    );
    expect(q('delivery-note-view-customer')?.textContent).toContain('Carthage Conseil');

    note.set(draft);
    await open('n1');
    expect(q('delivery-note-form')).not.toBeNull();
    expect(q('delivery-note-view')).toBeNull();
  });

  it('warns of a credit limit passed on a note still to deliver, and on no other', async () => {
    facade.credit.mockResolvedValue({
      limit: '100.000',
      owed: '90.000',
      noteTotal: '20.000',
      afterDelivery: '110.000',
      over: true,
    });
    note.set(validated);
    await open('n1');
    expect(q('delivery-note-credit-over')?.textContent).toContain('Plafond de crédit dépassé');

    facade.credit.mockClear();
    note.set({ ...validated, status: 'delivered' });
    await open('n1');
    expect(q('delivery-note-credit-over')).toBeNull();
    expect(facade.credit).not.toHaveBeenCalled();
  });

  // Audit 2026-10-06, A-F5: the notice shows the customer's account, which takes the statement's two rights.
  it('asks nothing of the credit limit for somebody who may not read the customer and its invoices', async () => {
    granted.delete('invoice.read');
    facade.credit.mockClear();
    note.set(validated);
    await open('n1');

    expect(facade.credit).not.toHaveBeenCalled();
    expect(q('delivery-note-credit-unchecked')).toBeNull();
  });

  it('says on a validated note that its stock did not move, to whoever reads the stock', async () => {
    // Workflow hunt CON-1: the stock keepers were told to call the platform administrator, who ran a console command.
    modules.add('inventory');
    granted.add('stock.read');
    inventory.failedMoves.mockResolvedValue([
      {
        id: 'f1',
        move: 'delivery_note',
        documentId: 'n1',
        number: 'BL-2026-00001',
        failedAt: '2026-10-26T03:10:00+00:00',
      },
    ]);
    note.set(validated);
    await open('n1');
    await settle();

    expect(inventory.failedMoves).toHaveBeenCalledWith('c1', 'n1');
    expect(q('stock-move-failure')).not.toBeNull();
  });

  it('shows a validated note as it was issued, with its PDF, its delivery and its cancellation', async () => {
    note.set(validated);
    await open('n1');

    expect(q('delivery-note-title')?.textContent).toContain('BL-2026-00001');
    expect(q('delivery-note-status')?.textContent).toContain('Validé');
    expect(q('delivery-note-fixed')?.textContent).toContain('peut encore être livré');
    expect(q('delivery-note-lines-issued')?.querySelector('table')).not.toBeNull();
    expect(q('delivery-note-lines')?.querySelector('input, app-select, app-pick-field')).toBeNull();
    expect(q('line-0-quantity')?.tagName).toBe('TD');
    expect(q('document-action-save')).toBeNull();
    expect(q('document-action-validate')).toBeNull();
    expect(q('line-add')).toBeNull();
    expect(q('document-action-pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/delivery-notes/n1/pdf',
    );

    // Delivering asks for its moment in a dialog, so the bar carries actions and not a date field. It opens on now
    // on the company's clock; left as it is, the API stamps its own now, which a browser clock running ahead cannot
    // push past.
    // At 23:30 in UTC it is already half past midnight the next day in Tunis.
    expect(q('delivery-note-delivered-on')).toBeNull();
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-09-20T23:30:00Z'));
    try {
      q('document-action-deliver')!.click();
      await settle();
    } finally {
      vi.useRealTimers();
    }
    expect((over('delivery-note-delivered-on') as HTMLInputElement).value).toBe('21/09/2026');
    expect((over('delivery-note-delivered-time') as HTMLInputElement).value).toBe('00:30');
    over('delivery-note-deliver')!.click();
    await vi.waitFor(() => expect(facade.deliver).toHaveBeenCalledWith('c1', 'n1', null, NOBODY));

    // A round recorded at its end: the moment written is sent as the company's clock reads it.
    facade.deliver.mockClear();
    q('document-action-deliver')!.click();
    await settle();
    // The time is written as a person writes it, on 24 hours: « 9h05 », « 9:05 » or « 0905 »; never a 24:00.
    typeIn(over('delivery-note-delivered-on') as HTMLInputElement, '2026-09-20');
    typeIn(over('delivery-note-delivered-time') as HTMLInputElement, '24:00');
    await settle();
    // Pressed anyway, it delivers nothing and says why under the time.
    over('delivery-note-deliver')!.click();
    await settle();
    expect(facade.deliver).not.toHaveBeenCalled();
    expect(over('delivery-note-delivered-time-error')?.textContent).toContain('form.errors.time');
    typeIn(over('delivery-note-delivered-time') as HTMLInputElement, '9h05');
    await settle();
    over('delivery-note-deliver')!.click();
    await vi.waitFor(() =>
      expect(facade.deliver).toHaveBeenCalledWith('c1', 'n1', '2026-09-20T09:05', NOBODY),
    );

    // Cancelling is destructive, so it is behind "⋮" and asks before it runs.
    expect(q('document-action-cancel')).toBeNull();
    q('document-more')!.click();
    await settle();
    over('document-menu-cancel')!.click();
    await settle();
    expect(facade.cancel).not.toHaveBeenCalled();
    over('confirm-run')!.click();
    await settle();
    expect(facade.cancel).toHaveBeenCalledWith('c1', 'n1');
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual([
        'delivery_notes.delivered:corrigeable',
        'delivery_notes.delivered:corrigeable',
        'delivery_notes.cancelled:definitif',
      ]),
    );
  });

  /** A draft's PDF is a preview, not the document: it says so, as an invoice's and a quote's do. */
  it('calls a draft’s PDF a preview and a numbered note’s the PDF itself', async () => {
    note.set(draft);
    await open('n1');
    expect(q('document-action-pdf')?.textContent).toContain('delivery_notes.actions.pdf_draft');

    note.set(validated);
    await settle();
    expect(q('document-action-pdf')?.textContent).toContain('delivery_notes.actions.pdf');
    expect(q('document-action-pdf')?.textContent).not.toContain('pdf_draft');
  });

  it('shows an invoiced note with its delivery moment and PDF, neither delivered nor cancelled again once delivered', async () => {
    note.set({
      ...validated,
      status: 'invoiced',
      deliveryDate: '2026-09-20',
      deliveredAt: '2026-09-20T13:05:00+00:00',
    });
    await open('n1');

    expect(q('delivery-note-status')?.textContent).toContain('Facturé');
    // The time the goods arrived, on the company's clock: 13:05 UTC is 14:05 in Tunis.
    expect(q('delivery-note-status')?.textContent).toContain('20/09/2026 14:05');
    expect(q('delivery-note-invoiced')?.textContent).toContain('sur une facture');
    expect(q('delivery-note-fixed')).toBeNull();
    expect(q('document-action-deliver')).toBeNull();
    expect(q('delivery-note-delivered-on')).toBeNull();
    // The copy saying who received, and putting that right, stay offered once the goods are invoiced.
    expect(await inMenu('document-menu-')).toEqual([
      'document-menu-pdf-delivered',
      'document-menu-correct-receiver',
    ]);
    expect(q('document-action-pdf')).not.toBeNull();
  });

  it('offers no proof of delivery on a note cancelled after it was said delivered', async () => {
    note.set({ ...validated, status: 'cancelled', deliveredAt: '2026-09-20T13:05:00+00:00' });
    await open('n1');

    expect(q('document-action-pdf')).not.toBeNull();
    expect(await inMenu('document-menu-')).not.toContain('document-menu-pdf-delivered');
  });

  it('tells whoever cannot validate that their draft waits for someone who can, and where they find it', async () => {
    // A clerk's draft had « Enregistrer » and no « Valider », and nothing said who validates it.
    granted.delete('delivery_note.validate');
    note.set(draft);
    await open('n1');
    expect(q('delivery-note-awaits-validation')?.textContent).toContain(
      'delivery_notes.awaits_validation',
    );
  });

  // One page a case: three pages in one case outran Vitest's five seconds under a gate's load.
  it.each([
    { whom: 'to whoever may validate the draft', validates: true, record: () => draft },
    { whom: 'of a note validated already', validates: false, record: () => validated },
  ])('says nothing waits $whom', async ({ validates, record }) => {
    if (validates) granted.add('delivery_note.validate');
    else granted.delete('delivery_note.validate');
    note.set(record());
    await open('n1');
    expect(q('delivery-note-awaits-validation')).toBeNull();
  });

  it('says a note invoiced before its goods left has no delivery recorded, and nothing of it once one is', async () => {
    // « Facturé · Reçu par Nour » read as if Nour had the goods, which had never left.
    note.set({
      ...validated,
      status: 'invoiced',
      deliveredAt: null,
      receivedBy: { name: 'Nour', contactId: null },
    });
    await open('n1');
    expect(q('delivery-note-not-delivered')?.textContent).toContain('delivery_notes.not_delivered');
    // Its goods leaving after the invoice are recorded on it, as on a validated note.
    expect(q('document-action-deliver')).not.toBeNull();
    fixture.destroy();

    note.set({ ...validated, status: 'invoiced', deliveredAt: '2026-09-20T13:05:00+00:00' });
    await open('n1');
    expect(q('delivery-note-not-delivered')).toBeNull();
    fixture.destroy();

    note.set(validated);
    await open('n1');
    expect(q('delivery-note-not-delivered')).toBeNull();
  });

  it('links to each invoice carrying the note, a draft by what it is, and says nothing when none does', async () => {
    note.set({
      ...validated,
      status: 'invoiced',
      invoices: [
        { invoiceId: 'i1', number: 'FAC-2026-10-00007', status: 'issued' },
        { invoiceId: 'i2', number: null, status: 'draft' },
      ],
    });
    await open('n1');

    const issued = q('delivery-note-invoice-i1');
    expect(q('delivery-note-invoices')?.textContent).toContain('Facturé sur');
    expect(issued?.textContent?.trim()).toBe('FAC-2026-10-00007');
    expect(issued?.getAttribute('href')).toBe('/invoices/i1');
    expect(q('delivery-note-invoice-i2')?.textContent?.trim()).toBe('facture en brouillon');
    expect(q('delivery-note-invoice-i2')?.getAttribute('href')).toBe('/invoices/i2');

    fixture.destroy();
    note.set({ ...validated, invoices: [] });
    await open('n1');
    expect(q('delivery-note-invoices')).toBeNull();
  });

  it('names its invoices and its quote without a link for whoever may not open them', async () => {
    vi.spyOn(TestBed.inject(RouteGates), 'opens').mockImplementation(
      ([page]) => page !== '/invoices' && page !== '/quotes',
    );
    note.set({
      ...validated,
      invoices: [{ invoiceId: 'i1', number: 'FAC-2026-10-00007', status: 'issued' }],
      quote: { quoteId: 'q1', number: 'DEV-2026-10-00003' },
      invoice: { invoiceId: 'i9', number: 'FAC-2026-10-00009' },
    });
    await open('n1');

    for (const [place, number] of [
      ['delivery-note-invoices', 'FAC-2026-10-00007'],
      ['delivery-note-quote', 'DEV-2026-10-00003'],
      ['delivery-note-invoice', 'FAC-2026-10-00009'],
    ]) {
      expect(q(place)?.textContent, place).toContain(number);
      expect(q(place)?.querySelector('a'), place).toBeNull();
    }
  });

  // An invoice's change is announced under the invoice, never under the notes it bills.
  it('reads a validated note again when an invoice changes, and names the invoice just made from it', async () => {
    note.set(validated);
    await open('n1');
    expect(q('delivery-note-invoice-i5')).toBeNull();
    facade.loadNote.mockImplementation(async () => {
      note.set({
        ...validated,
        invoices: [{ invoiceId: 'i5', number: 'FAC-2026-00012', status: 'issued' }],
      });
    });
    facade.loadNote.mockClear();

    await announceSaved('invoice', 'i5', null, 'invoice.issued');
    await settle();

    expect(facade.loadNote).toHaveBeenCalledWith('c1', 'n1');
    expect(q('delivery-note-invoice-i5')?.textContent).toContain('FAC-2026-00012');
    expect(noticeToasts()).toEqual([]);
  });

  it('never reads a draft note again for an invoice, which cannot bill it, and keeps what was typed', async () => {
    note.set(draft);
    await open('n1');
    type('field-customerReference', 'BC-9');
    await settle();
    facade.loadNote.mockClear();

    await announceSaved('invoice', 'i5', null, 'invoice.issued');
    await settle();

    expect(facade.loadNote).not.toHaveBeenCalled();
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-9');
  });

  it('links to the quote it delivers, and says nothing of a quote when it delivers none', async () => {
    granted.add('quote.read');
    modules.add('quotes');
    note.set({ ...validated, quote: { quoteId: 'q1', number: 'DEV-2026-10-00003' } });
    await open('n1');
    const link = q('delivery-note-quote-link');
    expect(link?.textContent?.trim()).toBe('DEV-2026-10-00003');
    expect(link?.getAttribute('href')).toBe('/quotes/q1');

    fixture.destroy();
    note.set({ ...validated, quote: null });
    await open('n1');
    expect(q('delivery-note-quote')).toBeNull();
  });

  it('links to the issued invoice it hands over the goods of, says it is billed already, and offers no invoicing', async () => {
    const ofInvoice = {
      ...validated,
      status: 'delivered' as const,
      deliveryDate: '2026-09-20',
      lines: validated.lines.map((line) => ({ ...line, sourceInvoiceLineId: 'il1' })),
      invoice: { invoiceId: 'i9', number: 'FAC-2026-10-00009' },
    };
    note.set(ofInvoice);
    await open('n1');
    const link = q('delivery-note-invoice-link');
    expect(link?.textContent?.trim()).toBe('FAC-2026-10-00009');
    expect(link?.getAttribute('href')).toBe('/invoices/i9');
    expect(q('delivery-note-billed-already')).not.toBeNull();
    expect(q('delivery-note-fixed')?.textContent?.trim()).toBe(
      'Livré, il peut encore être annulé.',
    );
    expect(q('document-action-invoice'), 'its invoice billed the goods already').toBeNull();
    expect(q('document-action-invoice-part')).toBeNull();
    expect(TestBed.inject(ScreenActions).next()?.id).not.toBe('invoice');

    fixture.destroy();
    note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20' });
    await open('n1');
    expect(q('delivery-note-invoice')).toBeNull();
    expect(q('delivery-note-billed-already')).toBeNull();
    expect(q('document-action-invoice'), 'a note of its own goods is invoiced').not.toBeNull();
  });

  it('tells a delivered or a cancelled note only what it can still become', async () => {
    note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20' });
    await open('n1');
    expect(q('delivery-note-fixed')?.textContent).toContain('attend sa facture');
    expect(q('delivery-note-fixed')?.textContent).not.toContain('livré.');
    // Who received is put right after the delivery; a cancelled note keeps it as it was.
    expect(await inMenu('document-menu-')).toEqual([
      'document-menu-correct-receiver',
      'document-menu-cancel',
    ]);

    note.set({ ...validated, status: 'cancelled' });
    await settle();
    expect(q('delivery-note-fixed')?.textContent).toContain('Annulé, il peut encore être imprimé');
    expect(q('document-action-deliver')).toBeNull();
    expect(await inMenu('document-menu-')).toEqual([]);
  });

  it.each([
    ['a draft invoice', null, 'draft', 'Pour l’annuler, abandonnez le brouillon.'],
    ['an issued invoice in part', 'FAC-9', 'issued', 'Une facture émise en porte une partie.'],
  ] as const)(
    'never tells a note on %s that it waits for its invoice or can be cancelled',
    async (_on, number, status, said) => {
      const invoices = [{ invoiceId: 'i9', number, status }];
      note.set({ ...validated, invoices });
      await open('n1');
      expect(q('delivery-note-fixed')?.textContent?.trim()).toBe(said);
      expect(await inMenu('document-menu-')).not.toContain('document-menu-cancel');

      note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20', invoices });
      await settle();
      expect(q('delivery-note-fixed')?.textContent?.trim()).toBe(said);
      expect(await inMenu('document-menu-')).not.toContain('document-menu-cancel');
    },
  );

  // A press on the wrong draft validates and delivers at once: its goods come back as a validated note's do.
  it.each([
    ['its goods back in stock', ['inventory'], 'cancel_message_stock'],
    ['its number alone where no stock is kept', [], 'cancel_message_numbered'],
  ])('cancels a delivered note, saying first %s', async (_what, kept, message) => {
    modules.delete('inventory');
    for (const module of kept) modules.add(module);
    note.set({ ...validated, status: 'delivered', deliveredAt: '2026-09-20T13:05:00+00:00' });
    await open('n1');
    q('document-more')!.click();
    await settle();
    over('document-menu-cancel')!.click();
    await asked();
    expect(over('confirm-message')?.textContent).toContain(`delivery_notes.actions.${message}`);
    over('confirm-run')!.click();
    await settle();
    expect(facade.cancel).toHaveBeenCalledWith('c1', 'n1');
    await vi.waitFor(() => expect(effectToasts()).toEqual(['delivery_notes.cancelled:definitif']));
  });

  it('offers no cancel of a delivered note to who may not validate one', async () => {
    granted.delete('delivery_note.validate');
    note.set({ ...validated, status: 'delivered' });
    await open('n1');
    expect(await inMenu('document-menu-')).toEqual(['document-menu-correct-receiver']);
  });

  // docs/SPEC.md § 7, 2026-09-24 22:51: E runs the state's next step, whichever document it is.
  it('gives E the next step of its state: validating, delivering, then invoicing', async () => {
    note.set(draft);
    await open('n1');
    const screen = TestBed.inject(ScreenActions);
    expect(screen.next()?.id).toBe('validate');

    note.set(validated);
    await settle();
    expect(screen.next()?.id).toBe('deliver');

    note.set({ ...validated, status: 'delivered', deliveryDate: '2026-09-20' });
    await settle();
    expect(screen.next()?.id).toBe('invoice');
  });

  it('shows a reader the note and its PDF without a way to change it', async () => {
    granted.clear();
    granted.add('delivery_note.read');
    note.set(draft);
    await open('n1');

    expect(q('delivery-note-read-only')).not.toBeNull();
    expect(q('document-action-save')).toBeNull();
    expect(q('document-action-validate')).toBeNull();
    expect(await inMenu('document-menu-')).toEqual([]);
    expect(q('line-add')).toBeNull();
    expect(q('document-action-pdf')).not.toBeNull();
  });

  it('offers « Réessayer » only after a read failed, never under a refused step, and reads again as on opening', async () => {
    await open('n1');
    error.set('network');
    await settle();
    expect(q('delivery-note-error')).not.toBeNull();
    expect(q('delivery-note-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    facade.loadNote.mockClear();
    q('delivery-note-retry')!.click();

    expect(facade.loadNote).toHaveBeenCalledExactlyOnceWith('c1', 'n1');
  });

  it('takes what « Réessayer » read of the open note into its form, and counts nothing nobody typed', async () => {
    note.set(draft);
    await open('n1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...draft, version: 2, customerReference: 'BC-7' }),
    );

    q('delivery-note-retry')!.click();
    await settle();
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('says why the API refused', async () => {
    error.set('conflict');
    note.set(draft);
    await open('n1');

    expect(q('delivery-note-error')?.textContent).toContain('changé d’état');
  });

  it('says a move the note’s state refuses in its reason’s words, not as a change meanwhile', async () => {
    error.set('conflict');
    refusals.set([{ field: '', reason: 'note_not_cancellable', params: { reference: 'BL-7' } }]);
    note.set(validated);
    await open('n1');

    expect(q('delivery-note-error')?.textContent?.trim()).toBe('Le bon « BL-7 » ne s’annule plus.');
  });
  it('drafts an invoice from a validated or delivered note and opens it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    note.set(validated);
    await open('n1');
    q('document-action-invoice')!.click();
    await settle();
    expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, undefined);
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'i7']));

    note.set({ ...validated, status: 'delivered' });
    await settle();
    expect(q('document-action-invoice')).not.toBeNull();
  });

  describe('where the note is invoiced', () => {
    const drafts = [
      { id: 'd1', total: '1190.000', lineCount: 2, customerReference: 'PO-7' },
      { id: 'd2', total: '30.000', lineCount: 1, customerReference: null },
    ];

    it('asks nothing when the customer has no draft to add to, and starts a new invoice', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      note.set(validated);
      await open('n1');

      q('document-action-invoice')!.click();
      await settle();

      expect(facade.draftsOf).toHaveBeenCalledWith(
        'c1',
        validated.customerId,
        validated.establishmentId,
      );
      expect(over('add-to-title')).toBeNull();
      await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'i7']));
      expect(successToasts().at(-1)).toBe('delivery_notes.invoiced');
    });

    it('invoices nothing when the drafts could not be read, and says so, whole or in part', async () => {
      facade.draftsOf.mockImplementation(async () => {
        error.set('network');
        return null;
      });
      facade.left.mockResolvedValue({
        lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '0.000', left: '10.000' }],
      });
      note.set(validated);
      await open('n1');

      q('document-action-invoice')!.click();
      await settle();
      await settle();
      expect(facade.invoice).not.toHaveBeenCalled();
      expect(q('delivery-note-error')).not.toBeNull();

      q('document-action-invoice-part')!.click();
      await settle();
      over('invoice-part-confirm')!.click();
      // The dialog leaves the page's own line in view, which says why.
      await vi.waitFor(() => expect(over('invoice-part-confirm')).toBeNull());
      expect(facade.invoicePart).not.toHaveBeenCalled();
      expect(q('delivery-note-error')).not.toBeNull();
    });

    it('offers the drafts beside a new invoice, and adds the note to the one chosen', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.draftsOf.mockResolvedValue(drafts);
      facade.invoice.mockResolvedValue('d1');
      note.set(validated);
      await open('n1');

      q('document-action-invoice')!.click();
      await settle();
      expect(over('add-to-new')).not.toBeNull();
      await vi.waitFor(() => expect(over('add-to-draft-d2')).not.toBeNull());
      // The note's customer is known: the drafts offered are theirs, with no customer to pick.
      expect(over('add-to-customer')).toBeNull();
      over('add-to-draft-d1')!.click();

      await vi.waitFor(() =>
        expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, 'd1'),
      );
      await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'd1']));
      expect(successToasts().at(-1)).toBe('delivery_notes.added_to_invoice');
    });

    it('starts a new invoice when that is the one chosen, and does nothing when the question is left', async () => {
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.draftsOf.mockResolvedValue(drafts);
      note.set(validated);
      await open('n1');

      q('document-action-invoice')!.click();
      await settle();
      over('add-to-close')!.click();
      // Asked only once the dialog has closed, or nothing it handed back has been read yet.
      await vi.waitFor(() => expect(over('add-to-title')).toBeNull());
      await settle();
      expect(facade.invoice).not.toHaveBeenCalled();

      q('document-action-invoice')!.click();
      await settle();
      over('add-to-new')!.click();
      await vi.waitFor(() =>
        expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, undefined),
      );
    });

    it('asks the same question when only part of the note is invoiced', async () => {
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.draftsOf.mockResolvedValue(drafts);
      facade.left.mockResolvedValue({
        lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '0.000', left: '10.000' }],
      });
      note.set(validated);
      await open('n1');

      q('document-action-invoice-part')!.click();
      await settle();
      over('invoice-part-confirm')!.click();
      await vi.waitFor(() => expect(over('add-to-draft-d2')).not.toBeNull());
      over('add-to-draft-d2')!.click();

      await vi.waitFor(() =>
        expect(facade.invoicePart).toHaveBeenCalledWith('c1', 'n1', { l1: '10' }, 'd2'),
      );
      await vi.waitFor(() =>
        expect(successToasts().at(-1)).toBe('delivery_notes.part_added_to_invoice'),
      );
    });

    it('keeps the part asked, as it was, when the person leaves the question of where it goes', async () => {
      facade.draftsOf.mockResolvedValue(drafts);
      facade.left.mockResolvedValue({
        lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '0.000', left: '10.000' }],
      });
      note.set(validated);
      await open('n1');

      q('document-action-invoice-part')!.click();
      await settle();
      typeIn(over('invoice-part-quantity-0') as HTMLInputElement, '3');
      over('invoice-part-confirm')!.click();
      await vi.waitFor(() => expect(over('add-to-title')).not.toBeNull());
      expect(over('dialog-subject')?.textContent).toContain('BL-2026-00001');
      (document.activeElement as HTMLElement | null)?.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, bubbles: true }),
      );
      await vi.waitFor(() => expect(over('add-to-title')).toBeNull());
      await settle();

      expect(facade.invoicePart).not.toHaveBeenCalled();
      expect((over('invoice-part-quantity-0') as HTMLInputElement).value).toBe('3');
      expect(over('invoice-part-refused')).toBeNull();
    });
  });

  it('invoices part of a note: each line starts at what is left, and only the quantities kept are sent', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.left.mockResolvedValue({
      lines: [
        { lineId: 'l1', quantity: '10.000', invoiced: '5.500', left: '4.500' },
        { lineId: 'l2', quantity: '2.000', invoiced: '2.000', left: '0.000' },
      ],
    });
    note.set(validated);
    await open('n1');

    q('document-action-invoice-part')!.click();
    await settle();
    expect(facade.left).toHaveBeenCalledWith('c1', 'n1');
    // Written as the screen writes figures, not as the API sends them (audit 2026-10-06, C-6).
    const quantity = over('invoice-part-quantity-0') as HTMLInputElement;
    expect(quantity.value).toBe('4,5');
    expect(over('invoice-part-left-0')?.textContent?.trim()).toBe('Il en reste 4,5');
    expect(over('invoice-part-quantity-1'), 'a line with nothing left is not offered').toBeNull();
    typeIn(quantity, '1,5');
    over('invoice-part-confirm')!.click();

    await vi.waitFor(() =>
      expect(facade.invoicePart).toHaveBeenCalledWith('c1', 'n1', { l1: '1.5' }, undefined),
    );
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'i7']));
  });

  it('keeps the part asked when a quantity is refused, saying it on its line', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.invoicePart.mockResolvedValueOnce({
      refused: [{ field: 'quantities[l1]', reason: 'above_left', params: { quantity: '4.500' } }],
    });
    facade.left.mockResolvedValue({
      lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '5.500', left: '4.500' }],
    });
    note.set(validated);
    await open('n1');

    q('document-action-invoice-part')!.click();
    await settle();
    over('invoice-part-confirm')!.click();

    await vi.waitFor(() => expect(over('invoice-part-error-0')).not.toBeNull());
    expect(over('invoice-part-title')).not.toBeNull();
    expect(over('dialog-subject')?.textContent).toContain('BL-2026-00001');
    expect(over('dialog-subject')?.textContent).toContain('Carthage Conseil');
    expect(navigate).not.toHaveBeenCalled();
  });

  it('drafts nothing when the dialog is dismissed or every quantity is zero', async () => {
    facade.left.mockResolvedValue({
      lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '0.000', left: '10.000' }],
    });
    facade.invoice.mockClear();
    note.set(validated);
    await open('n1');

    q('document-action-invoice-part')!.click();
    await settle();
    typeIn(over('invoice-part-quantity-0') as HTMLInputElement, '0');
    await settle();
    expect((over('invoice-part-confirm') as HTMLButtonElement).disabled).toBe(true);
    over('invoice-part-cancel')!.click();
    await settle();
    expect(facade.invoice).not.toHaveBeenCalled();
    expect(facade.invoicePart).not.toHaveBeenCalled();
  });

  /** The picked row carries the regime, and nothing else does: no list is held to look one up in. */
  it('stops offering a line tax once a customer whose regime refuses it is named', async () => {
    await open(undefined);
    await pick('delivery-note-customer', 'CLI-1 · Carthage');
    expect(await offered('line-0-taxes')).toContain('line-0-tax-TVA19');

    await pick('delivery-note-customer', 'CLI-2 · Export SA');

    expect(await offered('line-0-taxes')).not.toContain('line-0-tax-TVA19');
  });

  // docs/SPEC.md § 7, 2026-09-26, row 139: what was just done offers its next step, to whoever may take it.
  it('offers to invoice a note once it is validated, and invoices it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    note.set(draft);
    await open('n1');
    q('document-action-validate')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() => expect(offeredNext()?.key).toBe('delivery_notes.suggest.invoice'));

    offeredNext()!.run();
    await settle();
    await vi.waitFor(() =>
      expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, undefined),
    );
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/invoices', 'i7']));
  });

  // The toast stays up some seconds, long enough to go back to another note.
  it('invoices the note the toast named once another one is open, saying a refusal as a toast', async () => {
    note.set(validated);
    await open('n1');
    q('document-action-deliver')!.click();
    await settle();
    over('delivery-note-deliver')!.click();
    await vi.waitFor(() => expect(offeredNext()?.key).toBe('delivery_notes.suggest.invoice'));
    const next = offeredNext()!;

    note.set({ ...validated, id: 'n2', customerId: 'k2' });
    fixture.componentRef.setInput('deliveryNoteId', 'n2');
    await settle();
    facade.loadNote.mockClear();
    facade.invoice.mockImplementationOnce(async () => {
      error.set('conflict');
      return null;
    });
    next.run();

    await vi.waitFor(() =>
      expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, undefined),
    );
    expect(facade.draftsOf).toHaveBeenLastCalledWith(
      'c1',
      validated.customerId,
      validated.establishmentId,
    );
    await vi.waitFor(() => expect(failureToasts()).toEqual(['delivery_notes.errors.conflict']));
    expect(facade.loadNote).not.toHaveBeenCalled();
  });

  it('says a delivery once it is recorded, and offers to invoice the note', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    note.set(validated);
    await open('n1');
    q('document-action-deliver')!.click();
    await settle();
    over('delivery-note-deliver')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['delivery_notes.delivered:corrigeable']),
    );
    expect(effectsSaid()[0]!.params).toEqual(
      expect.objectContaining({ number: 'BL-2026-00001', currency: 'TND' }),
    );
    expect(offeredNext()?.key).toBe('delivery_notes.suggest.invoice');
    offeredNext()!.run();
    await vi.waitFor(() =>
      expect(facade.invoice).toHaveBeenCalledWith('c1', 'n1', undefined, undefined),
    );
  });

  it('reads a note someone else invoiced again, and says so, rather than keep offering to invoice it', async () => {
    note.set(validated);
    await open('n1');
    facade.invoice.mockImplementationOnce(async () => {
      error.set('conflict');
      refusals.set([{ field: '', reason: 'note_on_draft_invoice', params: { reference: 'BL-7' } }]);
      return null;
    });
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...validated, status: 'cancelled' }),
    );

    q('document-action-invoice')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(failureToasts()).toEqual(['import.rejections.note_on_draft_invoice']),
    );
    expect(facade.clearError).toHaveBeenCalled();
    expect(q('document-action-invoice')).toBeNull();
  });

  it('reads the note again once the dialog that said its part is refused for its state is left', async () => {
    facade.left.mockResolvedValue({
      lines: [{ lineId: 'l1', quantity: '10.000', invoiced: '0.000', left: '10.000' }],
    });
    note.set(validated);
    await open('n1');
    facade.invoicePart.mockResolvedValueOnce({
      refused: [{ field: '', reason: 'note_on_draft_invoice', params: { reference: 'BL-7' } }],
    });
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...validated, status: 'cancelled' }),
    );

    q('document-action-invoice-part')!.click();
    await settle();
    over('invoice-part-confirm')!.click();
    await settle();
    over('invoice-part-cancel')!.click();
    await settle();

    await vi.waitFor(() => expect(q('document-action-invoice-part')).toBeNull());
    expect(failureToasts(), 'the dialog said it').toEqual([]);
  });

  // The first press's answer was lost, or a colleague did it since: the page stood on a state that is gone.
  it('reads a note cancelled already again, and says so, rather than keep the state it showed', async () => {
    note.set(validated);
    await open('n1');
    facade.cancel.mockImplementationOnce(async () => {
      error.set('conflict');
      refusals.set([
        { field: '', reason: 'note_cancelled_already', params: { reference: 'BL-7' } },
      ]);
      return null;
    });
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...validated, status: 'cancelled' }),
    );

    q('document-more')!.click();
    await settle();
    over('document-menu-cancel')!.click();
    await settle();
    over('confirm-run')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(failureToasts()).toEqual(['import.rejections.note_cancelled_already']),
    );
    expect(facade.clearError).toHaveBeenCalled();
    expect(q('document-action-deliver')).toBeNull();
    expect(effectToasts()).toEqual([]);
  });

  it('reads a note delivered already again once the dialog that said so is left', async () => {
    note.set(validated);
    await open('n1');
    facade.deliver.mockResolvedValueOnce({
      refused: [{ field: '', reason: 'note_delivered_already', params: { reference: 'BL-7' } }],
    });
    facade.loadNote.mockImplementationOnce(async () =>
      note.set({ ...validated, status: 'delivered' }),
    );

    q('document-action-deliver')!.click();
    await settle();
    over('delivery-note-deliver')!.click();
    await settle();
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(over('deliver-refused')?.textContent?.trim()).toBe('Le bon « BL-7 » est déjà livré.');
    });
    over('deliver-cancel')!.click();
    await settle();

    await vi.waitFor(() => expect(q('document-action-deliver')).toBeNull());
    expect(failureToasts(), 'the dialog said it').toEqual([]);
  });

  it('says no delivery when the dialog is left without recording one', async () => {
    note.set(validated);
    await open('n1');
    q('document-action-deliver')!.click();
    await settle();
    over('deliver-cancel')!.click();
    await settle();

    expect(facade.deliver).not.toHaveBeenCalled();
    expect(effectToasts()).toEqual([]);
  });

  it('offers no invoice after validating without the invoices module', async () => {
    modules.delete('invoices');
    note.set(draft);
    await open('n1');
    q('document-action-validate')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['delivery_notes.validated:corrigeable']),
    );
    expect(offeredNext()).toBeNull();
  });

  it('offers no invoice for a draft, an invoiced note, without the invoices module or the permission', async () => {
    note.set(draft);
    await open('n1');
    expect(q('document-action-invoice')).toBeNull();

    note.set({ ...validated, status: 'invoiced' });
    await settle();
    expect(q('document-action-invoice')).toBeNull();

    note.set(validated);
    modules.delete('invoices');
    await open('n1');
    expect(q('document-action-invoice')).toBeNull();

    modules.add('invoices');
    granted.delete('invoice.write');
    await open('n1');
    expect(q('document-action-invoice')).toBeNull();
  });

  describe('a scan on the screen', () => {
    const laptop = {
      productId: 'p1',
      reference: 'ART-1',
      name: 'Portable 14"',
      isActive: true,
      code: '3017620422003',
      role: 'unit' as const,
      quantity: 1,
      lot: null,
      useBy: null,
      serial: null,
      unitPriceNet: '1000.0000',
      unitPriceGross: '1190.000',
      priceGross: '1190.000',
      active: true,
      mainPhotoId: null,
    };
    const scanned = (code: string) => TestBed.inject(ScanBus).receive(code, 'wedge');
    const quantityOf = (line: number) =>
      (q(`line-${line}-quantity`) as HTMLInputElement | null)?.value ?? null;

    beforeEach(() => granted.add('product.read'));

    /** « Aucun produit » would be a lie: the reading got no answer, so the person scans again. */
    it('says a scan failed when its product could not be read, and adds no line', async () => {
      scans.named.mockResolvedValue(laptop);
      fixture = TestBed.createComponent(DeliveryNotePage);
      await settle();
      facade.pickProducts.mockResolvedValueOnce(null as never);

      expect(await scanned('3017620422003')).toEqual({ kind: 'refused', key: 'scan.failed' });
      await settle();
      expect((q('line-0-description') as HTMLInputElement | null)?.value ?? '').toBe('');
    });

    it('starts a new document with the product a scan card sent here, once', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      scans.named.mockResolvedValue(laptop);
      fixture = TestBed.createComponent(DeliveryNotePage);
      fixture.componentRef.setInput('scan', '3017620422003');
      await settle();
      await vi.waitFor(() => expect(scans.named).toHaveBeenCalledWith('3017620422003'));
      await settle();

      expect((q('line-0-description') as HTMLInputElement).value).toBe('Portable 14"');
      expect(q('line-1')).toBeNull();
      // The address forgets the scan, so a reload does not add it again.
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { scan: null } }),
      );
      await settle();
      expect(scans.named).toHaveBeenCalledTimes(1);

      // Another code sent to the same page is played too.
      fixture.componentRef.setInput('scan', undefined);
      await settle();
      fixture.componentRef.setInput('scan', '5449000000996');
      await vi.waitFor(() => expect(scans.named).toHaveBeenLastCalledWith('5449000000996'));
    });

    // A scanned line is priced as a picked one: the customer's list, for the quantity the scans have reached.
    it('starts a scanned line at the customer’s list price, and asks again when a scan adds to it', async () => {
      modules.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1100.0000', priceListName: 'Gros' });
      note.set({ ...draft, lines: [] });
      await open('n1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(laptop);

      await scanned('3017620422003');
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1100,000');

      await scanned('3017620422003');
      await settle();
      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '2');
    });

    it('shows the customer display the line’s own price once its figures are worked out', async () => {
      note.set({ ...draft, lines: [] });
      await open('n1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue(laptop);
      facade.preview.mockResolvedValue({
        ...typedFigures,
        lines: [{ ...typedFigures.lines[0]!, total: '4462.500', net: '3750.000' }],
      });

      await scanned('3017620422003');
      await settle();
      await new Promise((resolve) => setTimeout(resolve, 0));
      await settle();

      expect(display.reprice).toHaveBeenLastCalledWith({
        name: 'Portable 14"',
        quantity: '1',
        unitPrice: '4462.500',
        unitPriceNet: '3750.000',
        priced: 'line',
      });
    });

    it('counts a product already on a draft line, and starts a line for another', async () => {
      note.set(draft);
      await open('n1');
      scans.named.mockResolvedValueOnce(laptop);

      expect(await scanned('3017620422003')).toMatchObject({
        kind: 'done',
        key: 'scan.incremented',
      });
      await settle();
      expect(quantityOf(0)).toBe('3');

      scans.named.mockResolvedValueOnce({ ...laptop, productId: 'p2', name: 'Souris' });
      facade.pickProducts.mockResolvedValueOnce([
        {
          id: 'p2',
          reference: 'SOU-1',
          name: 'Souris',
          unitId: 'u1',
          unitPriceNet: '30.0000',
          defaultTaxComponentIds: [],
          tracking: 'none',
          active: true,
          mainPhotoId: null,
        },
      ]);
      expect(await scanned('5449000000996')).toMatchObject({ kind: 'done', key: 'scan.added' });
      await settle();
      expect(quantityOf(1)).toBe('1');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Souris');
    });

    // docs/SPEC.md § 7, 2026-09-24 12:40 row 5: a line names the lot or serial handed over.
    it('puts the lot a GS1 label names on the line, and starts a line for another lot', async () => {
      note.set({ ...draft, lines: [] });
      await open('n1');
      const yoghurt: ProductOption = {
        id: 'p3',
        reference: 'YAO-1',
        name: 'Yaourt',
        unitId: 'u1',
        unitPriceNet: '1.2000',
        defaultTaxComponentIds: [],
        tracking: 'lot',
        active: true,
        mainPhotoId: null,
      };
      facade.pickProducts.mockResolvedValue([yoghurt]);
      scans.named.mockResolvedValue({ ...laptop, productId: 'p3', name: 'Yaourt', lot: 'L-12' });

      await scanned('0103017620422003' + '10L-12');
      await settle();
      await scanned('0103017620422003' + '10L-12');
      await settle();
      expect(quantityOf(0)).toBe('2');
      expect((q('line-0-lot') as HTMLInputElement).value).toBe('L-12');

      scans.named.mockResolvedValue({ ...laptop, productId: 'p3', name: 'Yaourt', lot: 'L-13' });
      await scanned('0103017620422003' + '10L-13');
      await settle();
      expect(quantityOf(1)).toBe('1');
      expect((q('line-1-lot') as HTMLInputElement).value).toBe('L-13');
    });

    it('asks no lot for an untracked product, even when its label carries one', async () => {
      note.set({ ...draft, lines: [] });
      await open('n1');
      facade.pickProducts.mockResolvedValue(products);
      scans.named.mockResolvedValue({ ...laptop, lot: 'L-12' });

      await scanned('0103017620422003' + '10L-12');
      await settle();
      expect(quantityOf(0)).toBe('1');
      expect(q('line-0-lot')).toBeNull();
    });

    // docs/SPEC.md § 7, 2026-09-23 slice 6: the customer display.
    it('shows the customer display the line a scan went onto, and empties it on undo and on leaving', async () => {
      note.set(draft);
      await open('n1');
      scans.named.mockResolvedValue(laptop);

      const outcome = await scanned('3017620422003');
      // A lent phone echoes what the customer pays, as the display does.
      expect(outcome).toMatchObject({ product: { name: 'Portable 14"', unitPrice: '1190.000' } });
      expect(display.show).toHaveBeenLastCalledWith({
        name: 'Portable 14"',
        quantity: '3',
        unitPrice: '1190.000',
        unitPriceNet: '1000.0000',
      });

      TestBed.inject(ScanBus).undoLast();
      expect(display.clear).toHaveBeenCalledTimes(1);
      fixture.destroy();
      expect(display.clear).toHaveBeenCalledTimes(2);
    });

    it('keeps the customer display when the count was typed since the scan, and says nothing was taken back', async () => {
      note.set(draft);
      await open('n1');
      scans.named.mockResolvedValue(laptop);
      await scanned('3017620422003');
      await settle();
      type('line-0-quantity', '5');
      await settle();

      TestBed.inject(ScanBus).undoLast();
      await settle();

      expect((q('line-0-quantity') as HTMLInputElement).value).toBe('5');
      expect(display.clear).not.toHaveBeenCalled();
      expect(noticeToasts()).toEqual([
        { key: 'scan.undo_kept', params: { code: '3017620422003' } },
      ]);
    });

    // One counter flow for every customer document: the total follows the note as an invoice's follows it.
    it('shows the customer display the note’s total, never an older one', async () => {
      note.set(draft);
      await open('n1');
      expect(display.total).toHaveBeenLastCalledWith('2975.000');

      note.set({ ...draft, total: '4165.000' });
      await settle();
      expect(display.total).toHaveBeenLastCalledWith('4165.000');
    });

    it('keeps the customer display through the first save, which opens the note at its own address', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-1 · Carthage');
      scans.named.mockResolvedValue(laptop);
      await scanned('3017620422003');
      await settle();

      q('document-action-save')!.click();
      await vi.waitFor(() =>
        expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n9'], { replaceUrl: true }),
      );
      fixture.destroy();

      expect(display.clear).not.toHaveBeenCalled();
    });

    it('empties the customer display when the screen goes on to another note', async () => {
      note.set(draft);
      await open('n1');
      scans.named.mockResolvedValue(laptop);
      await scanned('3017620422003');
      await settle();
      expect(display.clear).not.toHaveBeenCalled();

      fixture.componentRef.setInput('deliveryNoteId', 'n2');
      await settle();

      expect(display.clear).toHaveBeenCalledTimes(1);
    });

    it('offers to open the customer display on a draft', async () => {
      note.set(draft);
      await open('n1');
      const action = TestBed.inject(ScreenActions)
        .actions()
        .find((each) => each.id === 'customer-display');
      expect(action).toBeDefined();
      action?.run?.();
      expect(display.openWindow).toHaveBeenCalled();
    });

    /** Where to pick a note's goods is the stock map's to say, lit for every product the note names, each once. */
    it('opens the stock map on the note’s products for whoever reads the stock', async () => {
      modules.add('inventory');
      granted.add('stock.read');
      const line = validated.lines[0];
      note.set({
        ...validated,
        lines: [line, { ...line, productId: 'p2' }, { ...line }, { ...line, productId: null }],
      });
      await open('n1');
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);

      const action = TestBed.inject(ScreenActions)
        .actions()
        .find((each) => each.id === 'on-map');
      expect(action?.shown).toBe(true);
      action?.run?.();

      expect(navigate).toHaveBeenCalledWith(['/stock/plan'], {
        queryParams: { products: 'p1,p2', note: 'BL-2026-00001' },
      });
    });

    it('offers no stock map without the inventory module or the right to read the stock', async () => {
      granted.add('stock.read');
      note.set(validated);
      await open('n1');

      const action = TestBed.inject(ScreenActions)
        .actions()
        .find((each) => each.id === 'on-map');
      expect(action?.shown ?? false).toBe(false);
    });

    it('offers no stock map once the note is delivered or cancelled, when nothing is left to pick', async () => {
      modules.add('inventory');
      granted.add('stock.read');
      for (const status of ['delivered', 'cancelled'] as const) {
        note.set({ ...validated, status });
        await open('n1');

        const action = TestBed.inject(ScreenActions)
          .actions()
          .find((each) => each.id === 'on-map');
        expect(action?.shown ?? false, status).toBe(false);
      }
    });

    it('leaves a scan to the card once the note is validated', async () => {
      note.set(validated);
      await open('n1');
      scans.named.mockResolvedValue(laptop);

      expect(await scanned('3017620422003')).toEqual({ kind: 'unclaimed' });
      expect(scans.named).not.toHaveBeenCalled();
    });
  });

  describe('price lists', () => {
    beforeEach(() => facade.productPrice.mockReset());

    it('starts a line at the price of the customer’s list and says which list set it', async () => {
      modules.add('price_lists');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1100.0000', priceListName: 'Gros' });
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      await pick('line-0-product', 'ART-1 · Portable 14"');

      expect(facade.productPrice).toHaveBeenCalledWith('c1', 'p1', 'k2', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1100,000');
      expect(q('line-0-price-list')?.textContent).toContain('delivery_notes.lines.price_list');
    });

    // Audit 2026-10-06, G-4: a price the customer's list could not be asked about is marked, never left silently.
    it('marks the price as not checked when the customer’s list could not be read', async () => {
      modules.add('price_lists');
      facade.productPrice.mockResolvedValue(null);
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      await pick('line-0-product', 'ART-1 · Portable 14"');

      expect(q('line-0-price-unchecked')?.textContent).toContain(
        'delivery_notes.lines.price_unchecked',
      );
      expect(q('line-0-price-list')).toBeNull();
    });

    it('prices the lines again for another customer, who may have another list', async () => {
      modules.add('price_lists');
      facade.productPrice
        .mockResolvedValueOnce({ unitPriceNet: '1100.0000', priceListName: 'Gros' })
        .mockResolvedValueOnce({ unitPriceNet: '1250.0000', priceListName: null });
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      await pick('line-0-product', 'ART-1 · Portable 14"');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1100,000');

      await pick('delivery-note-customer', 'CLI-1 · Carthage');
      await settle();

      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k1', '1');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1250,000');
      expect(q('line-0-price-list')).toBeNull();
    });

    it('asks again for the new quantity, whose break may price it lower', async () => {
      modules.add('price_lists');
      facade.productPrice
        .mockResolvedValueOnce({ unitPriceNet: '1100.0000', priceListName: 'Gros' })
        .mockResolvedValueOnce({ unitPriceNet: '1000.0000', priceListName: 'Gros' });
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      await pick('line-0-product', 'ART-1 · Portable 14"');

      type('line-0-quantity', '10');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();

      expect(facade.productPrice).toHaveBeenLastCalledWith('c1', 'p1', 'k2', '10');
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1000,000');
    });

    it('leaves a price the person typed alone', async () => {
      modules.add('price_lists');
      facade.productPrice.mockResolvedValueOnce({
        unitPriceNet: '1100.0000',
        priceListName: 'Gros',
      });
      await open(undefined);
      await pick('delivery-note-customer', 'CLI-2 · Export SA');
      await pick('line-0-product', 'ART-1 · Portable 14"');
      type('line-0-price', '999');
      facade.productPrice.mockResolvedValue({ unitPriceNet: '1000.0000', priceListName: 'Gros' });

      type('line-0-quantity', '10');
      (q('line-0-quantity') as HTMLInputElement).dispatchEvent(new Event('blur'));
      await settle();

      expect((q('line-0-price') as HTMLInputElement).value).toBe('999');
    });

    it('keeps the shelf price, and asks nothing, where the company has no price lists', async () => {
      await open(undefined);
      await pick('line-0-product', 'ART-1 · Portable 14"');

      expect(facade.productPrice).not.toHaveBeenCalled();
      expect((q('line-0-price') as HTMLInputElement).value).toBe('1250,000');
    });
  });

  describe('products sent here by « Ajouter à… »', () => {
    const paper: ProductOption = {
      id: 'p2',
      reference: 'PAP-1',
      name: 'Papier',
      unitId: 'u1',
      unitPriceNet: '4.5000',
      defaultTaxComponentIds: ['t1'],
      tracking: 'none',
      active: true,
      mainPhotoId: null,
    };
    const readById = () =>
      facade.pickProducts.mock.calls
        .filter(([, asked]) => 'ids' in asked)
        .map(([, asked]) => asked);
    const quantityOf = (line: number) =>
      (q(`line-${line}-quantity`) as HTMLInputElement | null)?.value ?? null;

    beforeEach(() => {
      vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.pickProducts.mockClear();
      facade.pickProducts.mockImplementation(async (_companyId: string, asked: PickAsked) =>
        'ids' in asked ? [...products, paper].filter((each) => asked.ids.includes(each.id)) : [],
      );
    });

    it('puts them on an open draft as a scan would, unsaved', async () => {
      note.set(draft);
      fixture = TestBed.createComponent(DeliveryNotePage);
      fixture.componentRef.setInput('deliveryNoteId', 'n1');
      fixture.componentRef.setInput('add', ['p1', 'p2']);
      await settle();
      await vi.waitFor(() => expect(readById()).not.toEqual([]));
      await settle();

      expect(readById()).toEqual([{ ids: ['p1', 'p2'] }]);
      expect(quantityOf(0)).toBe('3');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect(facade.revise).not.toHaveBeenCalled();
      expect(noticeToasts()).toEqual([{ key: 'documents.add_to.taken_in', params: { count: 2 } }]);
    });

    it('leaves out a product switched off, which its save would refuse, and says so, but not one it already names', async () => {
      facade.pickProducts.mockImplementation(async (_companyId: string, asked: PickAsked) =>
        'ids' in asked
          ? [
              ...products.map((each) => ({ ...each, active: false })),
              paper,
              { ...paper, id: 'p3', reference: 'PAP-3', name: 'Papier retiré', active: false },
            ].filter((each) => asked.ids.includes(each.id))
          : [],
      );
      note.set(draft);
      fixture = TestBed.createComponent(DeliveryNotePage);
      fixture.componentRef.setInput('deliveryNoteId', 'n1');
      fixture.componentRef.setInput('add', ['p1', 'p3', 'p2']);
      await settle();
      await vi.waitFor(() => expect(readById()).not.toEqual([]));
      await settle();
      await settle();

      expect(quantityOf(0)).toBe('3');
      expect((q('line-1-description') as HTMLInputElement).value).toBe('Papier');
      expect(q('line-2')).toBeNull();
      expect(noticeToasts()).toEqual([
        { key: 'documents.add_to.taken_in', params: { count: 2 } },
        { key: 'documents.add_to.left_out_off', params: { count: 1 } },
      ]);
    });

    it('waits for the customer the draft names, whose regime says the taxes', async () => {
      let customerRead: () => void = () => undefined;
      const usual = facade.pickCustomers.getMockImplementation()!;
      onTestFinished(() => void facade.pickCustomers.mockImplementation(usual));
      facade.pickCustomers.mockImplementation(async (companyId: string, asked: PickAsked) => {
        if ('ids' in asked) await new Promise<void>((resolve) => (customerRead = resolve));
        return usual(companyId, asked);
      });
      note.set(draft);
      fixture = TestBed.createComponent(DeliveryNotePage);
      fixture.componentRef.setInput('deliveryNoteId', 'n1');
      fixture.componentRef.setInput('add', ['p2']);
      await settle();
      await settle();
      expect(readById()).toEqual([]);

      customerRead();
      await vi.waitFor(() => expect(readById()).toEqual([{ ids: ['p2'] }]));
    });

    it('adds nothing to a note already validated', async () => {
      note.set(validated);
      fixture = TestBed.createComponent(DeliveryNotePage);
      fixture.componentRef.setInput('deliveryNoteId', validated.id);
      fixture.componentRef.setInput('add', 'p2');
      await settle();
      await vi.waitFor(() =>
        expect(noticeToasts()).toEqual([{ key: 'documents.add_to.not_draft' }]),
      );
      expect(readById()).toEqual([]);
    });
  });

  it('says why « Annuler » could not put back who received, and offers nothing more', async () => {
    // The contact named before was removed meanwhile: the undo answered 422 and the screen said nothing.
    note.set({
      ...validated,
      status: 'delivered',
      deliveredAt: '2026-09-20T13:05:00+00:00',
      receivedBy: { name: 'Karim', contactId: 'kc1' },
    });
    await open('n1');
    let data: ReceiverDialogData | undefined;
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation((_, config) => {
      data = config?.data as ReceiverDialogData;
      return { afterClosed: () => of(true) } as never;
    });
    facade.correctReceiver.mockResolvedValue({ kept: note() });
    q('document-more')!.click();
    await settle();
    document.body
      .querySelector<HTMLElement>('[data-testid="document-menu-correct-receiver"]')!
      .click();
    await settle();
    await vi.waitFor(() => expect(data).toBeDefined());
    await vi.waitFor(() =>
      expect(effectToasts()).toEqual(['delivery_notes.receiver_corrected:corrigeable']),
    );

    facade.correctReceiver.mockResolvedValueOnce({
      refused: [{ field: 'receivedBy', reason: 'unknown_choice', params: {} }],
    });
    offeredNext()!.run();

    await vi.waitFor(() => expect(failureToasts()).toEqual(['receivers.undo_refused']));
    expect(effectToasts()).toEqual(['delivery_notes.receiver_corrected:corrigeable']);
  });

  it('duplicates a note of any state and opens the copy, saying so', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    note.set(validated);
    await open('n1');
    const action =
      q('document-action-duplicate') ??
      (q('document-more')!.click(),
      await settle(),
      document.body.querySelector<HTMLElement>(
        '.cdk-overlay-container [data-testid="document-menu-duplicate"]',
      ));
    action!.click();
    await settle();

    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'n1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n8']));
    expect(successToasts()).toContain('document.duplicated');
  });

  describe('deleting a draft', () => {
    async function menuEntry(id: string): Promise<HTMLElement | null> {
      q('document-more')?.click();
      await fixture.whenStable();
      fixture.detectChanges();
      return document.body.querySelector<HTMLElement>(`[data-testid="document-menu-${id}"]`);
    }

    it('deletes the draft without asking, said annulable, and goes back to the list once it is gone', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      note.set(draft);
      await open('n1');

      const entry = await menuEntry('delete');
      expect(entry?.getAttribute('data-kind')).toBe('annulable');
      entry!.click();
      await settle();

      // Not numbered yet, it is named by its customer.
      expect(deletes.remove).toHaveBeenCalledWith('c1', 'delivery_note', [
        { id: 'n1', label: 'Carthage' },
      ]);
      expect(navigate).toHaveBeenCalledWith(['/delivery-notes']);
    });

    it('stays on the draft when the delete is refused, and offers none once it left the draft stage or to a reader', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      deletes.remove.mockResolvedValue(false);
      note.set(draft);
      await open('n1');
      (await menuEntry('delete'))!.click();
      await settle();
      expect(navigate).not.toHaveBeenCalled();

      fixture.destroy();
      note.set(validated);
      await open('n1');
      expect(await menuEntry('delete')).toBeNull();

      fixture.destroy();
      granted.delete('delivery_note.write');
      note.set(draft);
      await open('n1');
      expect(await menuEntry('delete')).toBeNull();
    });

    it('offers a draft nothing names its delete alone where the company chose so, and its cancel to a validator who may not delete it', async () => {
      const inMenu = (id: string) =>
        document.body.querySelector(`[data-testid="document-menu-${id}"]`);
      note.set({ ...draft, offersCancel: false });
      await open('n1');
      expect(await menuEntry('delete')).not.toBeNull();
      expect(inMenu('cancel')).toBeNull();

      for (const lacking of ['delivery_note.remove', 'delivery_note.write']) {
        fixture.destroy();
        granted.delete(lacking);
        await open('n1');
        expect(await menuEntry('cancel'), lacking).not.toBeNull();
        expect(inMenu('delete'), lacking).toBeNull();
        granted.add(lacking);
      }
    });

    it('offers a validated note its cancel whatever its drafts offer', async () => {
      note.set({ ...validated, offersCancel: false });
      await open('n1');
      expect(await menuEntry('cancel')).not.toBeNull();
    });
  });

  it('asks once about what is typed before duplicating, and copies nothing for whoever stays', async () => {
    const asked = vi
      .spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave')
      .mockReturnValue(of(false));
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    note.set(draft);
    await open('n1');
    type('field-customerReference', 'Saisi');
    await settle();
    const duplicate = TestBed.inject(ScreenActions)
      .actions()
      .find((each) => each.id === 'duplicate');

    duplicate!.run!();
    // Pressed again before the question is answered: the first press's question stands.
    duplicate!.run!();
    await settle();
    expect(asked).toHaveBeenCalledOnce();
    expect(facade.duplicate).not.toHaveBeenCalled();
    expect((q('field-customerReference') as HTMLInputElement).value).toBe('Saisi');

    asked.mockReturnValue(of(true));
    duplicate!.run!();
    await settle();
    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'n1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalled());
  });

  it('keeps what is typed, lines included, when an establishment is renamed elsewhere, its new name offered', async () => {
    note.set(draft);
    await open('n1');
    type('field-customerReference', 'BC-12');
    type('line-0-quantity', '7');
    await settle();

    shownOptions.set({
      ...options,
      establishments: [
        { id: 'e1', code: 'SIEGE', name: 'Siège de Sfax', isDefault: true, isActive: true },
        { id: 'e2', code: 'DEPOT', name: 'Dépôt', isDefault: false, isActive: true },
      ],
    });
    note.set({ ...draft });
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-12');
    expect((q('line-0-quantity') as HTMLInputElement).value).toBe('7');
    expect(q('field-establishmentId')?.textContent).toContain('Siège de Sfax');
  });

  it('keeps the customer picked and not saved yet when the draft is read again, and saves them', async () => {
    note.set(draft);
    await open('n1');
    await pick('delivery-note-customer', 'CLI-2 · Export SA');
    facade.loadNote.mockImplementation(async () => {
      note.set({ ...draft, version: 2, customerReference: 'BC-7' });
    });

    await announceSaved('delivery_note', 'n1');
    await settle();

    expect((q('field-customerReference') as HTMLInputElement).value).toBe('BC-7');
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-2 · Export SA');
    expect(q('field-conflict-customerId')).toBeNull();
    // A connection that came back reads the draft again too, with nobody's change to say.
    TestBed.inject(LiveChanges).reconnected();
    await settle();
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-2 · Export SA');

    q('document-action-save')!.click();
    await settle();
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'n1',
      expect.objectContaining({ customerId: 'k2' }),
      2,
    );
  });

  it('offers the customer another person saved beside the one picked here', async () => {
    note.set(draft);
    await open('n1');
    await pick('delivery-note-customer', 'CLI-2 · Export SA');
    facade.loadNote.mockImplementation(async () => {
      note.set({ ...draft, version: 2, customerId: 'k3', customerName: 'Médina' });
    });

    await announceSaved('delivery_note', 'n1');
    await settle();
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-2 · Export SA');
    expect(q('field-conflict-customerId')?.textContent).toContain('live.customer_conflict');

    q('field-take-theirs-customerId')!.click();
    await settle();
    await settle();
    expect((q('delivery-note-customer') as HTMLInputElement).value).toBe('CLI-3 · Médina');
    expect(q('field-conflict-customerId')).toBeNull();
  });
});
