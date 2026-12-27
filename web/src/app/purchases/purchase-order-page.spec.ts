// SPDX-License-Identifier: AGPL-3.0-or-later

import { FormatFacade } from '../shared/i18n/format-facade';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MatDialog, type MatDialogRef } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { ScreenActions } from '../shared/actions/screen-actions';
import { UnsavedChanges } from '../shared/form/unsaved-changes';
import { AuthFacade } from '../auth/auth-facade';
import { Feedback } from '../shared/feedback/feedback';
import { RecordDeletes } from '../shared/records/record-deletes';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import {
  noticeToasts,
  provideQuietFeedback,
  type RecordedFeedback,
  successToasts,
  effectToasts,
  failureToasts,
  offeredNext,
} from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import { PurchaseOrderPage } from './purchase-order-page';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { PurchasesFacade } from './purchases-facade';
import type {
  ProductOption,
  PurchaseOrderRow,
  PurchaseOrderStatus,
  PurchasesError,
  Receiving,
  VendorOption,
} from './purchases-types';
import type { ReceiveDialogData } from './receive-dialog';
import type { ReceiverDialogData } from '../shared/receivers/receiver-dialog';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      activity: { deleted_account: 'Compte supprimé' },
      import: {
        rejections: {
          lines_required: 'Ajoutez au moins une ligne.',
          quantity_above_zero: 'Attendu : une quantité au-dessus de zéro.',
          vendor_deactivated: 'Le fournisseur « {{number}} » est désactivé.',
          order_cancelled_already: 'La commande « {{reference}} » est déjà annulée.',
          receipt_cancelled_already: 'Une réception de « {{reference}} » est déjà annulée.',
          order_closed_already: 'La commande « {{reference}} » est déjà clôturée.',
        },
      },
      purchases: {
        lines: { refused: 'Refusé par le serveur : {{ field }}', quantity: 'Quantité' },
        actions: {
          send_message_numbered: 'N° {{number}} · {{vendor}}',
          send_message_numbered_total: 'N° {{number}} · {{total}} · {{vendor}}',
        },
      },
    });
  }
}

const sotumag: VendorOption = { id: 'v1', number: 'FRN-0001', name: 'Sotumag', active: true };
const screws: ProductOption = {
  id: 'p1',
  reference: 'VIS-6',
  name: 'Vis 6 mm',
  unitId: 'u1',
  unitName: 'pièce',
  tracking: 'none',
  goods: true,
  active: true,
  costPrice: '0.1200',
};

function orderIn(status: PurchaseOrderStatus): PurchaseOrderRow {
  return {
    id: 'o1',
    version: 4,
    offersCancel: true,
    number: status === 'draft' ? null : 'BC-2026-0007',
    status,
    vendorId: 'v1',
    vendorName: 'Sotumag',
    recordedVendorNumber: status === 'draft' ? null : 'FRN-0001',
    establishmentId: null,
    issueDate: status === 'draft' ? null : '2026-10-10',
    expectedOn: null,
    late: false,
    remarksPrinted: null,
    notesInternal: null,
    lines: [
      {
        id: 'l1',
        productId: 'p1',
        productReference: 'VIS-6',
        productTracking: 'none',
        description: 'Vis 6 mm',
        quantity: '100.000',
        unitId: 'u1',
        unitCode: 'C62',
        unitName: 'pièce',
        unitPriceNet: '0.1200',
        net: '12.000',
        vendorCode: 'SUD-VIS6',
        received: status === 'partly_received' ? '40.000' : '0.000',
        outstanding: status === 'partly_received' ? '60.000' : '100.000',
        receivable: status === 'partly_received' ? '60.000' : '100.000',
      },
    ],
    totalNet: '12.000',
    currencyScale: 3,
    receipts:
      status === 'partly_received'
        ? [
            {
              id: 'r1',
              receivedOn: '2026-10-12',
              supplierReference: 'BL 77',
              receivedBy: { name: 'Sami Ben Ali', contactId: 'u7' },
              receivedByDeletedAccount: false,
              cancelledAt: null,
              lines: [
                {
                  orderLineId: 'l1',
                  locationId: 's1',
                  quantity: '40.000',
                  lotCode: null,
                  lotExpiresOn: null,
                  unitCost: null,
                },
              ],
            },
          ]
        : [],
    receivers: status === 'partly_received' ? 'Sami Ben Ali' : null,
    receiverRule: 'optional',
    printable: true,
  };
}

const receiving: Receiving = {
  places: [{ id: 's1', parentId: null, code: 'MAG', name: 'Magasin', isDefault: true }],
  homes: {},
  asksCostBasis: false,
};

describe('PurchaseOrderPage', () => {
  const order = signal<PurchaseOrderRow | null>(null);
  const error = signal<PurchasesError | null>(null);
  const readFailed = signal(false);
  const refused = signal<string | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const facade = {
    order: order.asReadonly(),
    busy: signal(false).asReadonly(),
    error: error.asReadonly(),
    readFailed: readFailed.asReadonly(),
    refused: refused.asReadonly(),
    refusals: refusals.asReadonly(),
    loadOrder: vi.fn(),
    pickVendors: vi.fn(),
    pickProducts: vi.fn(),
    create: vi.fn(),
    revise: vi.fn(),
    reviseAndSend: vi.fn(),
    nextNumber: vi.fn(),
    receiving: vi.fn(),
    receive: vi.fn(),
    correctReceiver: vi.fn(),
    cancelReceipt: vi.fn(),
    receivers: vi.fn(),
    close: vi.fn(),
    cancel: vi.fn(),
    duplicate: vi.fn(),
    clearError: vi.fn(),
    pdfUrl: (companyId: string, id: string) =>
      `/api/companies/${companyId}/purchase-orders/${id}/pdf`,
  };
  const deletes = { remove: vi.fn() };
  const granted = new Set<string>();
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', currency: 'TND', timezone: 'Africa/Tunis' },
      plannedModules: [{ key: 'mailing', planned: 'v1' }],
    }),
    hasPermission: (permission: string) => granted.has(permission),
    hasModule: () => true,
  };
  let fixture: ComponentFixture<PurchaseOrderPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const over = (testId: string): HTMLElement | null =>
    document.body.querySelector(`.cdk-overlay-container [data-testid="${testId}"]`);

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
    const input = q(testId) as HTMLInputElement;
    input.value = value;
    input.dispatchEvent(new Event('input'));
  }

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

  async function open(id: string | undefined, vendorId?: string): Promise<void> {
    fixture = TestBed.createComponent(PurchaseOrderPage);
    if (id !== undefined) fixture.componentRef.setInput('purchaseOrderId', id);
    if (vendorId !== undefined) fixture.componentRef.setInput('vendorId', vendorId);
    await settle();
    await settle();
  }

  /** The actions the bar offers, drawn or folded into « ⋮ ». */
  async function offered(): Promise<string[]> {
    const drawn = [
      ...fixture.nativeElement.querySelectorAll('[data-testid^="document-action-"]'),
    ].map((each) => (each as HTMLElement).dataset['testid']!.replace('document-action-', ''));
    const more = q('document-more');
    if (more === null) return drawn.sort();
    more.click();
    await settle();
    const folded = [
      ...document.body.querySelectorAll('.cdk-overlay-container [data-testid^="document-menu-"]'),
    ]
      .map((each) => (each as HTMLElement).dataset['testid']!.replace('document-menu-', ''))
      .filter((id) => id !== 'final');
    // The menu closes as a person would leave it, so what is clicked next is the page, not the menu.
    document.body.querySelector<HTMLElement>('.cdk-overlay-backdrop')?.click();
    await settle();
    return [...drawn, ...folded].sort();
  }

  beforeEach(() => {
    order.set(null);
    error.set(null);
    readFailed.set(false);
    refused.set(null);
    refusals.set([]);
    granted.clear();
    for (const each of [
      'purchase.write',
      'purchase.remove',
      'purchase.receive',
      'product.cost.read',
    ]) {
      granted.add(each);
    }
    facade.loadOrder.mockReset().mockResolvedValue(undefined);
    facade.pickVendors.mockReset().mockResolvedValue([sotumag]);
    facade.pickProducts.mockReset().mockResolvedValue([screws]);
    facade.create.mockReset().mockResolvedValue({ ...orderIn('draft'), id: 'o9' });
    facade.revise.mockReset().mockResolvedValue(orderIn('draft'));
    facade.reviseAndSend.mockReset().mockResolvedValue(orderIn('sent'));
    facade.nextNumber.mockReset().mockResolvedValue(null);
    facade.receiving.mockReset().mockResolvedValue(receiving);
    facade.receive.mockReset().mockResolvedValue(orderIn('received'));
    facade.correctReceiver.mockReset().mockResolvedValue({ kept: orderIn('partly_received') });
    facade.cancelReceipt.mockReset().mockResolvedValue(orderIn('sent'));
    facade.receivers.mockReset().mockResolvedValue([{ contactId: 'u7', name: 'Sami Ben Ali' }]);
    facade.close.mockReset().mockResolvedValue(orderIn('closed'));
    facade.cancel.mockReset().mockResolvedValue(orderIn('cancelled'));
    facade.clearError.mockReset();
    deletes.remove.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      imports: [PurchaseOrderPage],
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
        { provide: PurchasesFacade, useValue: facade },
        { provide: RecordDeletes, useValue: deletes },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  afterEach(() => {
    document.body.querySelectorAll('.cdk-overlay-container').forEach((overlay) => overlay.remove());
  });

  it('starts an order for the vendor it was opened from, named in the header', async () => {
    await open(undefined, 'v1');

    expect(facade.loadOrder).toHaveBeenCalledWith('c1', null);
    expect(facade.pickVendors).toHaveBeenCalledWith('c1', { ids: ['v1'] });
    expect((q('field-vendorId') as HTMLInputElement).value).toContain('Sotumag');
    expect(await offered()).toEqual(['save']);
  });

  it('names nobody while the vendor of the order just opened is read, never the one of the order left', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    const shown = () => (q('field-vendorId') as HTMLInputElement).value;
    expect(shown()).toContain('Sotumag');
    let read: (found: unknown[]) => void = () => undefined;
    facade.pickVendors.mockReturnValueOnce(new Promise((resolve) => (read = resolve)));

    order.set({ ...orderIn('draft'), id: 'o2', vendorId: 'v2' });
    fixture.componentRef.setInput('purchaseOrderId', 'o2');
    await settle();
    expect(shown()).toBe('');

    read([{ ...sotumag, id: 'v2', name: 'Carthage Fournitures' }]);
    await settle();
    expect(shown()).toContain('Carthage Fournitures');
  });

  it('fills a chosen product’s name, cost and unit in, then creates the order and opens it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined, 'v1');

    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    expect((q('purchase-line-0-description') as HTMLInputElement).value).toBe('Vis 6 mm');
    expect((q('purchase-line-0-price') as HTMLInputElement).value).toBe('0,12');
    expect(q('purchase-line-0-unit')?.textContent?.trim()).toBe('pièce');
    type('purchase-line-0-quantity', '100');
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith('c1', {
      vendorId: 'v1',
      establishmentId: null,
      expectedOn: null,
      remarksPrinted: null,
      notesInternal: null,
      lines: [{ productId: 'p1', description: 'Vis 6 mm', quantity: '100', unitPriceNet: '0.12' }],
    });
    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/purchases', 'o9'], { replaceUrl: true }),
    );
    expect(successToasts()).toContain('purchases.saved');
  });

  it('saves what was typed while the first save was on its way into the record it made, before opening it', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined, 'v1');
    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    type('purchase-line-0-quantity', '100');
    await settle();
    facade.create.mockImplementationOnce(async () => {
      type('purchase-line-0-quantity', '120');
      return { ...orderIn('draft'), id: 'o9', version: 4 };
    });
    facade.revise.mockResolvedValue({ ...orderIn('draft'), id: 'o9', version: 4 });
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(navigate).toHaveBeenCalledWith(['/purchases', 'o9'], { replaceUrl: true }),
    );
    expect(facade.revise).toHaveBeenCalledWith(
      'c1',
      'o9',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '120' })] }),
      4,
    );
    expect(facade.revise.mock.invocationCallOrder[0]).toBeLessThan(
      navigate.mock.invocationCallOrder.at(-1)!,
    );
  });

  it('takes the next product’s cost when the product of a line is corrected, but keeps a price typed', async () => {
    const bolts = { ...screws, id: 'p2', reference: 'BOU-8', name: 'Boulon 8 mm' };
    facade.pickProducts.mockResolvedValue([
      screws,
      { ...bolts, costPrice: '3.0000' },
      { ...bolts, id: 'p3', reference: 'ECR-8', name: 'Écrou 8 mm', costPrice: null },
    ]);
    await open(undefined, 'v1');
    const price = () => (q('purchase-line-0-price') as HTMLInputElement).value;

    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    await pick('purchase-line-0-product', 'BOU-8 · Boulon 8 mm');
    expect(price()).toBe('3');
    // Of unknown cost: the price of the product before is not its own.
    await pick('purchase-line-0-product', 'ECR-8 · Écrou 8 mm');
    expect(price()).toBe('');

    type('purchase-line-0-price', '2,5');
    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    expect(price()).toBe('2,5');
  });

  // A refused save shows every error and puts the cursor in the first wrong field, a line's included.
  it('puts the cursor in the first line field a save finds wrong', async () => {
    await open(undefined, 'v1');
    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    type('purchase-line-0-quantity', '');
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(facade.create).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('purchase-line-0-quantity'));
  });

  it('neither shows nor sends a price to whoever may not read costs', async () => {
    granted.delete('product.cost.read');
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    await open(undefined, 'v1');

    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    expect(q('purchase-line-0-price')).toBeNull();
    type('purchase-line-0-quantity', '5');
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ lines: [expect.objectContaining({ unitPriceNet: null })] }),
    );
  });

  it('saves nothing while a line has no product, and says so on the line', async () => {
    await open(undefined, 'v1');
    type('purchase-line-0-quantity', '5');
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).not.toHaveBeenCalled();
    expect(q('purchase-line-0-product-error')?.textContent).toContain(
      'purchases.lines.errors.productId',
    );
    expect(document.activeElement).toBe(q('purchase-line-0-product'));
    expect(q('purchase-line-0-product')?.getAttribute('aria-invalid')).toBe('true');
  });

  it('puts the cursor in the vendor first when none is picked, since it leads the order', async () => {
    await open(undefined);
    await pick('purchase-line-0-product', 'VIS-6 · Vis 6 mm');
    type('purchase-line-0-quantity', '');
    await settle();
    q('document-action-save')!.click();
    await settle();

    expect(facade.create).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(q('field-vendorId'));
  });

  it('offers a draft its delete alone where the company offers its cancel once a delete is refused, and a sent order its cancel', async () => {
    order.set({ ...orderIn('draft'), offersCancel: false });
    await open('o1');
    expect(await offered()).toEqual(['delete', 'duplicate', 'pdf', 'save', 'send']);

    // Whoever may not delete it keeps the one way to end it.
    fixture.destroy();
    granted.delete('purchase.remove');
    await open('o1');
    expect(await offered()).toEqual(['cancel', 'duplicate', 'pdf', 'save', 'send']);

    fixture.destroy();
    order.set({ ...orderIn('sent'), offersCancel: false });
    await open('o1');
    expect(await offered()).toContain('cancel');
  });

  it.each([
    [
      'its total to whoever reads its prices',
      '12.000',
      'N° BCF-2026-12-00004 · 12,000 TND · Sotumag',
    ],
    ['no total where its prices are withheld', null, 'N° BCF-2026-12-00004 · Sotumag'],
  ])(
    'says before sending the number the draft will carry, its vendor and %s',
    async (_case, totalNet, said) => {
      facade.nextNumber.mockResolvedValue('BCF-2026-12-00004');
      order.set({ ...orderIn('draft'), totalNet });
      await open('o1');

      expect(facade.nextNumber).toHaveBeenCalledWith('c1', 'o1');
      q('document-action-send')!.click();
      await asked();

      expect((over('confirm-message')?.textContent ?? '').replace(/\s/g, ' ')).toContain(said);
    },
  );

  // Another order numbered while this one stood open took the number read as it opened.
  it('asks before sending with the number the draft would carry now, not the one read as it opened', async () => {
    facade.nextNumber.mockResolvedValue('BCF-2026-12-00004');
    order.set(orderIn('draft'));
    await open('o1');
    expect(facade.nextNumber).toHaveBeenCalledOnce();

    facade.nextNumber.mockResolvedValue('BCF-2026-12-00005');
    q('document-action-send')!.click();
    await asked();

    await vi.waitFor(() =>
      expect(over('confirm-message')?.textContent).toContain('N° BCF-2026-12-00005'),
    );
  });

  it('duplicates an order of any state and opens the copy, saying so', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    facade.duplicate.mockResolvedValue({ ...orderIn('draft'), id: 'o9' });
    order.set(orderIn('sent'));
    await open('o1');
    const action =
      q('document-action-duplicate') ??
      (q('document-more')!.click(),
      await settle(),
      document.body.querySelector<HTMLElement>(
        '.cdk-overlay-container [data-testid="document-menu-duplicate"]',
      ));

    action!.click();
    await settle();

    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'o1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/purchases', 'o9']));
    expect(successToasts()).toContain('document.duplicated');
  });

  it('sends a draft once confirmed, saving what is shown at the version it was opened at', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    expect(await offered()).toEqual(['cancel', 'delete', 'duplicate', 'pdf', 'save', 'send']);

    q('document-action-send')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    expect(facade.reviseAndSend).toHaveBeenCalledWith(
      'c1',
      'o1',
      expect.objectContaining({ lines: [expect.objectContaining({ quantity: '100' })] }),
      4,
      expect.any(Function),
    );
    const said = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1);
    // Which order left, to whom and for how much before tax.
    expect(said).toMatchObject({
      key: 'purchases.sent_total',
      params: {
        number: 'BC-2026-0007',
        party: 'Sotumag',
        total: TestBed.inject(FormatFacade).amount('12.000', 3),
        currency: 'TND',
      },
      effect: 'corrigeable',
      action: { key: 'purchases.suggest.receive' },
    });
  });

  // The toast stays up some seconds, long enough to go back to another order.
  it('receives the goods of the order the toast named once another one is open', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    q('document-action-send')!.click();
    await asked();
    over('confirm-run')!.click();
    await vi.waitFor(() =>
      expect((TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)?.action?.key).toBe(
        'purchases.suggest.receive',
      ),
    );
    const next = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1)!.action!;

    order.set({ ...orderIn('sent'), id: 'o2' });
    fixture.componentRef.setInput('purchaseOrderId', 'o2');
    await settle();
    facade.receiving.mockClear().mockResolvedValue(null);
    next.run();

    await vi.waitFor(() => expect(facade.receiving).toHaveBeenCalledWith('c1', 'o1'));
  });

  it('says an order sent without its total when its prices are not the reader’s to see', async () => {
    order.set(orderIn('draft'));
    facade.reviseAndSend.mockResolvedValueOnce({ ...orderIn('sent'), totalNet: null });
    await open('o1');

    q('document-action-send')!.click();
    await asked();
    over('confirm-run')!.click();
    await settle();

    const said = (TestBed.inject(Feedback) as RecordedFeedback).said.at(-1);
    expect(said?.key).toBe('purchases.sent');
    expect(said?.params).toEqual({ number: 'BC-2026-0007', party: 'Sotumag' });
  });

  it('lays the total in the summary track, before the order itself', async () => {
    order.set(orderIn('sent'));
    await open('o1');

    // Design proposal § 5: the figures stand in the summary track, read before the main one, which holds the rest.
    const summary = q('purchase-order-totals')?.closest('.twes-record-summary');
    expect(summary).not.toBeNull();
    const main = q('purchase-order-view')?.closest('.twes-record-main');
    expect(main).not.toBeNull();
    expect(main?.closest('.twes-record-summary')).toBeNull();
    expect(summary!.compareDocumentPosition(main!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('reads a sent order, offers to receive it or withdraw it, and nothing to type', async () => {
    order.set(orderIn('sent'));
    await open('o1');

    expect(q('purchase-order-view')).not.toBeNull();
    expect(q('purchase-order-form')).toBeNull();
    expect(q('purchase-order-lines-read')).not.toBeNull();
    expect(q('purchase-order-line-0-outstanding')?.textContent?.trim()).toBe('100');
    expect(await offered()).toEqual(['cancel', 'duplicate', 'pdf', 'receive']);
  });

  // The first press's answer was lost, or a colleague did it since: the page stood on a state that is gone.
  it.each([
    ['cancelled', 'cancel', 'sent', 'order_cancelled_already'],
    ['closed', 'close', 'partly_received', 'order_closed_already'],
  ] as const)(
    'reads an order %s already again, and says so, rather than keep the state it showed',
    async (reached, step, showed, reason) => {
      order.set(orderIn(showed));
      await open('o1');
      facade[step].mockImplementationOnce(async () => {
        error.set('conflict');
        refusals.set([{ field: '', reason, params: { reference: 'BCF-1' } }]);
        return null;
      });
      facade.loadOrder.mockImplementationOnce(async () => order.set(orderIn(reached)));

      if (step === 'cancel') {
        q('document-more')!.click();
        await settle();
      }
      (q(`document-action-${step}`) ?? over(`document-menu-${step}`))!.click();
      await settle();
      over('confirm-run')!.click();
      await settle();

      await vi.waitFor(() => expect(failureToasts()).toEqual([`import.rejections.${reason}`]));
      expect(facade.clearError).toHaveBeenCalled();
      expect(await offered()).toEqual(['duplicate', 'pdf']);
      expect(effectToasts()).toEqual([]);
    },
  );

  it('writes a price at the currency’s scale, as the printed order does, finer only when the price is', async () => {
    const sent = orderIn('sent');
    sent.lines = [
      sent.lines[0]!,
      { ...sent.lines[0]!, id: 'l2', unitPriceNet: '2.5625', net: '256.250' },
    ];
    order.set(sent);
    await open('o1');

    expect(q('purchase-order-line-0-price')?.textContent?.trim()).toMatch(/^0[,.]120$/);
    expect(q('purchase-order-line-1-price')?.textContent?.trim()).toMatch(/^2[,.]5625$/);
  });

  it('offers to receive the rest or close a part-received order, and lists what came', async () => {
    order.set(orderIn('partly_received'));
    await open('o1');

    expect(await offered()).toEqual(['close', 'duplicate', 'pdf', 'receive']);
    expect(q('purchase-order-line-0-received')?.textContent?.trim()).toBe('40');
    expect(q('purchase-order-receipt-r1')?.textContent).toContain('BL 77');
  });

  it('offers the printed order, its prices being costs, to a cost reader only', async () => {
    order.set(orderIn('sent'));
    await open('o1');

    expect(q('document-action-pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/purchase-orders/o1/pdf',
    );
    expect(q('document-action-pdf')?.textContent).not.toContain('pdf_draft');

    fixture.destroy();
    order.set(orderIn('draft'));
    await open('o1');
    expect(q('document-action-pdf')?.textContent).toContain('purchases.actions.pdf_draft');

    fixture.destroy();
    granted.delete('product.cost.read');
    order.set({ ...orderIn('sent'), printable: false });
    await open('o1');
    expect(await offered()).toEqual(['cancel', 'duplicate', 'receive']);
  });

  it('offers whoever may not read costs the order without its prices once the company lets them print it', async () => {
    granted.delete('product.cost.read');
    order.set({ ...orderIn('sent'), printable: true });
    await open('o1');

    expect(q('document-action-pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/purchase-orders/o1/pdf',
    );
    expect(q('document-action-pdf')?.textContent).toContain('purchases.actions.pdf_without_prices');

    fixture.destroy();
    order.set({ ...orderIn('draft'), printable: true });
    await open('o1');
    expect(q('document-action-pdf')?.textContent).toContain(
      'purchases.actions.pdf_draft_without_prices',
    );

    fixture.destroy();
    granted.add('product.cost.read');
    order.set({ ...orderIn('sent'), printable: true });
    await open('o1');
    expect(q('document-action-pdf')?.textContent).not.toContain('without_prices');
  });

  // The order says its vendor, its products and their units as they are called today: one renamed elsewhere is read
  // again without a word.
  it('says a sent order’s vendor by its new name once it is renamed elsewhere', async () => {
    order.set(orderIn('sent'));
    await open('o1');
    expect(fixture.nativeElement.textContent).toContain('FRN-0001 · Sotumag');
    facade.loadOrder.mockImplementation(async () =>
      order.set({ ...orderIn('sent'), vendorName: 'Sotumag Sfax' }),
    );

    await announceSaved('vendor', 'v1');
    await settle();

    expect(fixture.nativeElement.textContent).toContain('FRN-0001 · Sotumag Sfax');
  });

  it.each(['product', 'unit'])(
    'reads the order again when a %s changes elsewhere',
    async (kind) => {
      order.set(orderIn('sent'));
      await open('o1');
      const reads = facade.loadOrder.mock.calls.length;

      await announceSaved(kind, 'x1');

      expect(facade.loadOrder.mock.calls.slice(reads)).toEqual([['c1', 'o1']]);
    },
  );

  it('names a draft’s vendor anew in its picker once it is renamed elsewhere, keeping what is typed', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    type('purchase-line-0-quantity', '7');
    facade.pickVendors.mockResolvedValue([{ ...sotumag, name: 'Sotumag Sfax' }]);

    await announceSaved('vendor', 'v1');
    await settle();

    expect((q('field-vendorId') as HTMLInputElement).value).toBe('FRN-0001 · Sotumag Sfax');
    expect((q('purchase-line-0-quantity') as HTMLInputElement).value).toBe('7');
  });

  it.each(['product', 'unit'])(
    'names a draft’s product anew in its line once its %s is renamed elsewhere',
    async (kind) => {
      order.set(orderIn('draft'));
      await open('o1');
      const line = q('purchase-line-0-product') as HTMLInputElement;
      expect(line.value).toBe('VIS-6 · Vis 6 mm');
      facade.pickProducts.mockResolvedValue([{ ...screws, name: 'Vis inox 6 mm' }]);

      await announceSaved(kind, 'x1');
      await settle();

      expect(line.value).toBe('VIS-6 · Vis inox 6 mm');
    },
  );

  it('offers « Réessayer » only after a read failed, never under a refused step, and reads again as on opening', async () => {
    await open('o1');
    error.set('network');
    await settle();
    expect(q('purchase-order-error')).not.toBeNull();
    expect(q('purchase-order-retry')).toBeNull();

    readFailed.set(true);
    await settle();
    facade.loadOrder.mockClear();
    q('purchase-order-retry')!.click();

    expect(facade.loadOrder).toHaveBeenCalledExactlyOnceWith('c1', 'o1');
  });

  it('takes what « Réessayer » read of the open order into its form, and counts nothing nobody typed', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    readFailed.set(true);
    error.set('network');
    await settle();
    facade.loadOrder.mockImplementationOnce(async () =>
      order.set({ ...orderIn('draft'), version: 5, notesInternal: 'Livrer au quai 2' }),
    );

    q('purchase-order-retry')!.click();
    await settle();
    await settle();

    expect((q('field-notesInternal') as HTMLInputElement).value).toBe('Livrer au quai 2');
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('names each line by the vendor’s own code for its product, in a draft as on a sent order', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    expect(q('purchase-line-0-vendor-code')?.textContent).toContain('SUD-VIS6');

    fixture.destroy();
    order.set(orderIn('sent'));
    await open('o1');
    expect(q('purchase-order-line-0-vendor-code')?.textContent).toContain('SUD-VIS6');

    fixture.destroy();
    order.set({
      ...orderIn('sent'),
      lines: orderIn('sent').lines.map((line) => ({ ...line, vendorCode: null })),
    });
    await open('o1');
    expect(q('purchase-order-line-0-vendor-code')).toBeNull();
  });

  it('leaves the former vendor’s code off the lines once another vendor is chosen, until the order is saved', async () => {
    facade.pickVendors.mockResolvedValue([
      sotumag,
      { ...sotumag, id: 'v2', number: 'FRN-0002', name: 'Carthage Fournitures' },
    ]);
    order.set(orderIn('draft'));
    await open('o1');

    await pick('field-vendorId', 'FRN-0002 · Carthage Fournitures');
    expect(q('purchase-line-0-vendor-code')).toBeNull();

    const saved = orderIn('draft');
    order.set({
      ...saved,
      version: 5,
      vendorId: 'v2',
      vendorName: 'Carthage Fournitures',
      lines: saved.lines.map((line) => ({ ...line, vendorCode: 'CF-778' })),
    });
    await settle();
    expect(q('purchase-line-0-vendor-code')?.textContent).toContain('CF-778');
  });

  it('drops the refusal of a vendor taken away once another is picked', async () => {
    facade.pickVendors.mockResolvedValue([
      sotumag,
      { ...sotumag, id: 'v2', number: 'FRN-0002', name: 'Carthage Fournitures' },
    ]);
    order.set(orderIn('draft'));
    await open('o1');
    error.set('vendor_unavailable');
    await settle();
    expect(q('purchase-order-error')).not.toBeNull();

    facade.clearError.mockImplementationOnce(() => error.set(null));
    await pick('field-vendorId', 'FRN-0002 · Carthage Fournitures');

    expect(q('purchase-order-error')).toBeNull();
  });

  it('reads again the vendor a failed read left unnamed, with the order « Réessayer » reads', async () => {
    facade.pickVendors.mockResolvedValueOnce([]);
    order.set(orderIn('draft'));
    await open('o1');
    const shown = () => (q('field-vendorId') as HTMLInputElement).value;
    expect(shown()).toBe('');
    error.set('network');
    readFailed.set(true);
    await settle();

    q('purchase-order-retry')!.click();
    await settle();
    await settle();

    expect(shown()).toContain('Sotumag');
  });

  it('offers nothing on a sent order to whoever neither writes orders nor receives goods', async () => {
    granted.clear();
    order.set({ ...orderIn('sent'), printable: false });
    await open('o1');

    expect(await offered()).toEqual([]);
    expect(q('purchase-order-read-only')).not.toBeNull();
  });

  it('opens the receipt on the order’s lines and places, and says when everything has come', async () => {
    order.set(orderIn('sent'));
    await open('o1');
    const dialog = vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => {
        order.set(orderIn('received'));
        return of(true);
      },
    } as never);

    q('document-action-receive')!.click();
    await settle();

    await vi.waitFor(() => expect(dialog).toHaveBeenCalled());
    const data = dialog.mock.calls[0]?.[1]?.data as ReceiveDialogData;
    expect(data.subject).toEqual(['BC-2026-0007', 'Sotumag']);
    expect(facade.receiving).toHaveBeenCalledWith('c1', 'o1');
    expect(data).toMatchObject({
      receiving,
      seesCost: true,
      timeZone: 'Africa/Tunis',
      issueDate: '2026-10-10',
    });
    expect(data.lines.map((line) => line.id)).toEqual(['l1']);
    await vi.waitFor(() => expect(successToasts()).toContain('purchases.received_all'));
  });

  it('says the rest is still expected when only a part came', async () => {
    order.set(orderIn('sent'));
    await open('o1');
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockReturnValue({
      afterClosed: () => {
        order.set(orderIn('partly_received'));
        return of(true);
      },
    } as never);

    q('document-action-receive')!.click();
    await settle();

    await vi.waitFor(() => expect(successToasts()).toEqual(['purchases.received_part']));
  });

  it('records the receipt through the dialog, and hands it the refusal and its field', async () => {
    order.set(orderIn('sent'));
    await open('o1');
    let data: ReceiveDialogData | undefined;
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation((_, config) => {
      data = config?.data as ReceiveDialogData;
      return { afterClosed: () => of(undefined) } as never;
    });
    q('document-action-receive')!.click();
    await settle();
    await vi.waitFor(() => expect(data).toBeDefined());

    const input = {
      receivedOn: '2026-10-18',
      supplierReference: null,
      apply: null,
      lines: [],
      receivedBy: null,
    };
    expect(await data!.receive(input)).toBeNull();
    expect(facade.receive).toHaveBeenCalledWith('c1', 'o1', input);

    facade.receive.mockResolvedValue(null);
    error.set('invalid');
    refused.set('lines[0].lotCode');
    expect(await data!.receive(input)).toEqual({
      code: 'invalid',
      field: 'lines[0].lotCode',
      refusal: null,
    });

    // The refusal of the field named is handed over, for the dialog to say in its reason's words.
    const lot: FieldRefusal = { field: 'lines[0].lotCode', reason: 'lot_required', params: {} };
    refusals.set([{ field: 'receivedOn', reason: 'after_today', params: {} }, lot]);
    expect(await data!.receive(input)).toEqual({
      code: 'invalid',
      field: 'lines[0].lotCode',
      refusal: lot,
    });
    refusals.set([]);

    // No error held is a refusal an interceptor has said already: never « the server cannot be reached ».
    error.set(null);
    refused.set(null);
    expect(await data!.receive(input)).toEqual({ code: null, field: null, refusal: null });
    expect(facade.clearError).toHaveBeenCalled();
    expect(successToasts()).toEqual([]);
  });

  it('reads an order closed since again, once the receipt’s dialog that said so is left', async () => {
    order.set(orderIn('partly_received'));
    await open('o1');
    vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation(() => {
      error.set('conflict');
      refusals.set([{ field: '', reason: 'order_not_open', params: { reference: 'BCF-1' } }]);
      return { afterClosed: () => of(false) } as unknown as MatDialogRef<unknown>;
    });
    facade.loadOrder.mockImplementationOnce(async () => order.set(orderIn('closed')));

    q('document-action-receive')!.click();
    await settle();

    await vi.waitFor(() => expect(q('document-action-receive')).toBeNull());
    expect(failureToasts(), 'the dialog said it').toEqual([]);
  });

  describe('« Reçu par »', () => {
    it('asks who received in the receipt, unless the company’s receipts name nobody', async () => {
      const opened: ReceiveDialogData[] = [];
      vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation((_, config) => {
        opened.push(config?.data as ReceiveDialogData);
        return { afterClosed: () => of(undefined) } as never;
      });
      order.set({ ...orderIn('sent'), receiverRule: 'required' });
      await open('o1');
      q('document-action-receive')!.click();
      await settle();
      await vi.waitFor(() => expect(opened).toHaveLength(1));

      expect(opened[0]?.receiver?.required).toBe(true);
      expect(await opened[0]?.receiver?.members).toEqual([
        { contactId: 'u7', name: 'Sami Ben Ali' },
      ]);
      expect(facade.receivers).toHaveBeenCalledWith('c1');

      order.set({ ...orderIn('sent'), receiverRule: 'off' });
      await settle();
      q('document-action-receive')!.click();
      await settle();
      await vi.waitFor(() => expect(opened).toHaveLength(2));
      expect(opened[1]?.receiver).toBeUndefined();
    });

    it('cancels a receipt recorded by mistake, saying first what it takes back, then that it did', async () => {
      order.set(orderIn('partly_received'));
      await open('o1');

      q('purchase-order-receipt-r1-cancel')!.click();
      await asked();
      expect(over('confirm-message')?.textContent).toContain('purchases.receipts.cancel_message');
      expect(facade.cancelReceipt).not.toHaveBeenCalled();
      over('confirm-run')!.click();

      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['purchases.receipts.cancelled:corrigeable']),
      );
      expect(facade.cancelReceipt).toHaveBeenCalledWith('c1', 'o1', 'r1');
    });

    it('keeps the receipt when the question is answered no', async () => {
      order.set(orderIn('partly_received'));
      await open('o1');

      q('purchase-order-receipt-r1-cancel')!.click();
      await asked();
      over('confirm-keep')!.click();
      await settle();

      expect(facade.cancelReceipt).not.toHaveBeenCalled();
      expect(effectToasts()).toEqual([]);
    });

    it('says nothing was cancelled when it is refused, and reads the order again', async () => {
      order.set(orderIn('partly_received'));
      facade.cancelReceipt.mockImplementation(async () => {
        error.set('conflict');
        refusals.set([
          { field: '', reason: 'receipt_cancelled_already', params: { reference: 'BC-2026-0007' } },
        ]);
        return null;
      });
      await open('o1');
      const reads = facade.loadOrder.mock.calls.length;

      q('purchase-order-receipt-r1-cancel')!.click();
      await asked();
      over('confirm-run')!.click();

      await vi.waitFor(() => expect(facade.loadOrder.mock.calls.length).toBeGreaterThan(reads));
      await vi.waitFor(() =>
        expect(failureToasts()).toEqual(['import.rejections.receipt_cancelled_already']),
      );
      expect(effectToasts()).toEqual([]);
    });

    it('marks a cancelled receipt with its day, and offers nothing more on it', async () => {
      const received = orderIn('partly_received');
      order.set({
        ...received,
        receipts: received.receipts.map((receipt) => ({
          ...receipt,
          cancelledAt: '2026-10-13T09:00:00+00:00',
        })),
      });
      await open('o1');

      expect(q('purchase-order-receipt-r1-cancelled')).not.toBeNull();
      expect(q('purchase-order-receipt-r1-cancel')).toBeNull();
      expect(q('purchase-order-receipt-r1-correct-receiver')).toBeNull();
    });

    it('says who received each receipt, and offers whoever receives goods to put it right', async () => {
      order.set(orderIn('partly_received'));
      await open('o1');

      expect(q('purchase-order-receipt-r1-received-by')?.textContent).toContain('Sami Ben Ali');
      expect(q('purchase-order-receipt-r1-received-by')?.querySelector('bdi')).not.toBeNull();
      expect(q('purchase-order-receipt-r1-correct-receiver')).not.toBeNull();
    });

    it('says a member whose account was deleted received, as the journal says it, never their name', async () => {
      const received = orderIn('partly_received');
      order.set({
        ...received,
        receipts: received.receipts.map((receipt) => ({
          ...receipt,
          receivedBy: null,
          receivedByDeletedAccount: true,
        })),
      });
      await open('o1');

      expect(q('purchase-order-receipt-r1-received-by')?.textContent).toContain('Compte supprimé');
      expect(q('purchase-order-receipt-r1-received-by')?.textContent).not.toContain('Sami');
    });

    it('offers nothing to put right to whoever does not receive goods', async () => {
      granted.delete('purchase.receive');
      order.set(orderIn('partly_received'));
      await open('o1');

      expect(q('purchase-order-receipt-r1-received-by')?.textContent).toContain('Sami Ben Ali');
      expect(q('purchase-order-receipt-r1-correct-receiver')).toBeNull();
      expect(q('purchase-order-receipt-r1-cancel')).toBeNull();
    });

    it('offers, where it is switched off, only to take away a name recorded before', async () => {
      const named = { ...orderIn('partly_received'), receiverRule: 'off' as const };
      order.set(named);
      await open('o1');
      expect(q('purchase-order-receipt-r1-correct-receiver')).not.toBeNull();

      order.set({
        ...named,
        receipts: named.receipts.map((receipt) => ({ ...receipt, receivedBy: null })),
      });
      await settle();
      expect(q('purchase-order-receipt-r1-received-by')).toBeNull();
      expect(q('purchase-order-receipt-r1-correct-receiver')).toBeNull();
    });

    it('reads the order again when a setting moves, so « Reçu par » follows the rule now in force', async () => {
      const partly = orderIn('partly_received');
      const unnamed = {
        ...partly,
        receiverRule: 'off' as const,
        receipts: partly.receipts.map((receipt) => ({ ...receipt, receivedBy: null })),
      };
      order.set(unnamed);
      await open('o1');
      expect(q('purchase-order-receipt-r1-correct-receiver')).toBeNull();
      facade.loadOrder.mockImplementation(async () =>
        order.set({ ...unnamed, receiverRule: 'optional' }),
      );

      const reads = facade.loadOrder.mock.calls.length;
      await announceSaved('setting', 's1', { id: 'u2', name: 'Nadia' }, 'setting.changed');
      await settle();

      expect(facade.loadOrder.mock.calls.slice(reads)).toEqual([['c1', 'o1']]);
      expect(q('purchase-order-receipt-r1-correct-receiver')).not.toBeNull();
    });

    it('puts it right in the dialog every document shares, then says so', async () => {
      order.set({ ...orderIn('partly_received'), receiverRule: 'required' });
      await open('o1');
      let data: ReceiverDialogData | undefined;
      vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation((_, config) => {
        data = config?.data as ReceiverDialogData;
        return { afterClosed: () => of(true) } as never;
      });

      q('purchase-order-receipt-r1-correct-receiver')!.click();
      await settle();

      await vi.waitFor(() => expect(data).toBeDefined());
      expect(data).toMatchObject({
        title: 'purchases.receipts.correct_receiver',
        subject: ['BC-2026-0007', 'Sotumag'],
        current: { name: 'Sami Ben Ali', contactId: 'u7' },
        required: true,
        offersAdding: false,
        pickedHint: 'receivers.a_member',
      });
      const choice = { contactId: null, name: 'Sami Trabelsi', addToContacts: false };
      await data!.save(choice);
      expect(facade.correctReceiver).toHaveBeenCalledWith('c1', 'o1', 'r1', choice);
      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['purchases.receipts.receiver_corrected:corrigeable']),
      );

      offeredNext()!.run();
      await settle();
      expect(facade.correctReceiver).toHaveBeenLastCalledWith('c1', 'o1', 'r1', {
        contactId: 'u7',
        name: null,
        addToContacts: false,
      });
    });

    it('says why « Annuler » could not put back who received, and offers nothing more', async () => {
      // The member named before had left the company: the undo was refused and the screen said nothing.
      order.set({ ...orderIn('partly_received'), receiverRule: 'required' });
      await open('o1');
      let data: ReceiverDialogData | undefined;
      vi.spyOn(TestBed.inject(MatDialog), 'open').mockImplementation((_, config) => {
        data = config?.data as ReceiverDialogData;
        return { afterClosed: () => of(true) } as never;
      });
      q('purchase-order-receipt-r1-correct-receiver')!.click();
      await settle();
      await vi.waitFor(() => expect(data).toBeDefined());
      await data!.save({ contactId: null, name: 'Sami Trabelsi', addToContacts: false });
      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['purchases.receipts.receiver_corrected:corrigeable']),
      );

      facade.correctReceiver.mockResolvedValueOnce({
        refused: [{ field: 'receivedBy', reason: 'unknown_choice', params: {} }],
      });
      offeredNext()!.run();

      await vi.waitFor(() => expect(failureToasts()).toEqual(['receivers.undo_refused']));
      expect(effectToasts()).toEqual(['purchases.receipts.receiver_corrected:corrigeable']);
    });
  });

  it('keeps a saved line where it is, showing what the API kept, so nothing typed into is redrawn', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    const field = q('purchase-line-0-quantity') as HTMLInputElement;
    type('purchase-line-0-quantity', '120,5');
    await settle();
    const kept = orderIn('draft');
    const saved: PurchaseOrderRow = {
      ...kept,
      version: kept.version + 1,
      lines: kept.lines.map((line) => ({ ...line, quantity: '120.500' })),
    };
    facade.revise.mockImplementationOnce(async () => {
      order.set(saved);
      return saved;
    });
    q('document-action-save')!.click();
    await settle();

    expect(facade.revise).toHaveBeenCalled();
    expect(q('purchase-line-0-quantity')).toBe(field);
    expect(field.value.replace(',', '.')).toMatch(/^120\.50*$/);
  });

  it('shows a save refused on a line on that line', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    refused.set('lines[0].quantity');
    await settle();

    expect(q('purchase-line-0-refused')?.textContent?.trim()).toBe(
      'Refusé par le serveur : Quantité',
    );
  });

  it('says above the form a price refused to a person shown no cost', async () => {
    granted.delete('product.cost.read');
    order.set(orderIn('draft'));
    await open('o1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lines[0].unitPriceNet', reason: 'quantity_above_zero', params: {} }]);
      return null;
    });
    type('purchase-line-0-quantity', '7');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('purchase-order-error')?.textContent).toContain(
        'Attendu : une quantité au-dessus de zéro.',
      ),
    );
  });

  it('says each refusal of a save under its field, and no longer on the line as a whole', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refused.set('lines[0].quantity');
      refusals.set([
        { field: 'lines[0].quantity', reason: 'quantity_above_zero', params: {} },
        { field: 'vendorId', reason: 'vendor_deactivated', params: { number: 'F-0007' } },
      ]);
      return null;
    });
    type('purchase-line-0-quantity', '0');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('purchase-line-0-quantity-error')?.textContent).toContain(
        'Attendu : une quantité au-dessus de zéro.',
      ),
    );
    expect(q('field-error-vendorId')?.textContent).toContain(
      'Le fournisseur « F-0007 » est désactivé.',
    );
    expect(q('purchase-line-0-refused')).toBeNull();
    expect(q('purchase-order-error')).toBeNull();
  });

  /** The next save is refused for that field, the facade naming it as the API does. */
  function refusedOn(field: string): void {
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refused.set(field);
      refusals.set([{ field, reason: 'quantity_above_zero', params: {} }]);
      return null;
    });
  }

  it.each([
    ['the header', 'the lines', 'remarksPrinted', 'purchase-line-0-quantity', '4'],
    ['a line', 'the header', 'lines[0].quantity', 'field-remarksPrinted', 'Livrer au dépôt'],
  ])(
    'asks the API again once what it refused in %s is mended in %s',
    async (_refused, _mended, field, mended, value) => {
      order.set(orderIn('draft'));
      await open('o1');
      refusedOn(field);
      type('purchase-line-0-quantity', '3');
      await settle();
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledOnce();

      type(mended, value);
      await settle();
      q('document-action-save')!.click();
      await settle();
      expect(facade.revise).toHaveBeenCalledTimes(2);
    },
  );

  it('says a line put right is refused no more, neither under its field nor on the line as a whole', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    refusedOn('lines[0].quantity');
    type('purchase-line-0-quantity', '0');
    await settle();
    q('document-action-save')!.click();
    await settle();
    expect(q('purchase-line-0-quantity-error')).not.toBeNull();
    // The bar pressed may lie far below the line.
    await vi.waitFor(() => expect(document.activeElement).toBe(q('purchase-line-0-quantity')));

    type('purchase-line-0-quantity', '8');
    await settle();
    expect(q('purchase-line-0-quantity-error')).toBeNull();
    expect(q('purchase-line-0-refused')).toBeNull();
  });

  it('never says the line after a refused one removed is refused', async () => {
    const [line] = orderIn('draft').lines;
    order.set({ ...orderIn('draft'), lines: [line!, { ...line!, id: 'l2' }] });
    await open('o1');
    refusedOn('lines[0].quantity');
    type('purchase-line-0-quantity', '0');
    await settle();
    q('document-action-save')!.click();
    await settle();

    q('purchase-line-0-remove')!.click();
    await settle();
    expect(q('purchase-line-1-quantity')).toBeNull();
    expect(q('purchase-line-0-refused')).toBeNull();
  });

  it('puts the saved header, vendor and lines back on « Rétablir »', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    const revert = () =>
      TestBed.inject(ScreenActions)
        .actions()
        .find((each) => each.id === 'revert');
    expect(revert()).toBeUndefined();
    type('field-remarksPrinted', 'Livrer au dépôt');
    type('purchase-line-0-quantity', '7');
    await settle();
    expect(revert()).toBeDefined();

    revert()!.run!();
    await settle();
    expect((q('field-remarksPrinted') as HTMLInputElement).value).toBe('');
    expect((q('purchase-line-0-quantity') as HTMLInputElement).value).toBe('100');
    expect((q('field-vendorId') as HTMLInputElement).value).toContain('Sotumag');
    expect(revert()).toBeUndefined();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);
  });

  it('says above the form, in its own words, a refusal no field takes, and nothing there once the fields say it all', async () => {
    order.set(orderIn('draft'));
    await open('o1');
    facade.revise.mockImplementationOnce(async () => {
      error.set('invalid');
      refusals.set([{ field: 'lines', reason: 'lines_required', params: {} }]);
      return null;
    });
    type('purchase-line-0-quantity', '3');
    await settle();
    q('document-action-save')!.click();
    await settle();

    await vi.waitFor(() =>
      expect(q('purchase-order-error')?.textContent?.trim()).toBe('Ajoutez au moins une ligne.'),
    );
  });

  describe('the products « Ajouter à… » sends', () => {
    const paint: ProductOption = {
      ...screws,
      id: 'p2',
      reference: 'PEINT-1',
      name: 'Peinture blanche',
      unitId: 'u2',
      unitName: 'litre',
      costPrice: '3.5000',
    };
    const fitting: ProductOption = { ...screws, id: 'p3', name: 'Pose', goods: false };
    const retired: ProductOption = { ...screws, id: 'p4', name: 'Vis 4 mm', active: false };
    const value = (testId: string) => (q(testId) as HTMLInputElement | null)?.value ?? null;
    /** The products read by id outside the saved order's own, which is how what was sent here is read. */
    const readSent = () =>
      facade.pickProducts.mock.calls
        .map(([, asked]) => asked as { ids?: string[] })
        .filter((asked) => asked.ids !== undefined && asked.ids.some((id) => id !== 'p1'));
    let navigate: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
      navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      facade.pickProducts.mockImplementation(
        async (_companyId: string, asked: { ids?: string[] }) =>
          [screws, paint, fitting, retired].filter((each) => asked.ids?.includes(each.id)),
      );
    });

    async function openWith(id: string | undefined, add: string | string[]): Promise<void> {
      fixture = TestBed.createComponent(PurchaseOrderPage);
      if (id !== undefined) fixture.componentRef.setInput('purchaseOrderId', id);
      fixture.componentRef.setInput('add', add);
      await settle();
      await vi.waitFor(() => expect(noticeToasts()).not.toEqual([]));
      await settle();
    }

    it('puts them on an open draft as a scan would, unsaved, and the address forgets them', async () => {
      order.set(orderIn('draft'));
      await openWith('o1', ['p1', 'p2']);

      // The product already on a line counts one more; another starts its own line, named and priced at its cost.
      expect(value('purchase-line-0-quantity')).toBe('101');
      expect(value('purchase-line-1-description')).toBe('Peinture blanche');
      expect(value('purchase-line-1-quantity')).toBe('1');
      expect(value('purchase-line-1-price')).toBe('3,5');
      expect(q('purchase-line-1-unit')?.textContent).toContain('litre');
      expect(q('purchase-line-2')).toBeNull();
      expect(facade.revise).not.toHaveBeenCalled();
      expect(noticeToasts()).toEqual([{ key: 'documents.add_to.taken_in', params: { count: 2 } }]);
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { add: null }, replaceUrl: true }),
      );
      await settle();
      expect(readSent()).toHaveLength(1);
    });

    it('starts a new order with them in place of its empty line', async () => {
      await openWith(undefined, 'p2');

      expect(value('purchase-line-0-description')).toBe('Peinture blanche');
      expect(q('purchase-line-1')).toBeNull();
    });

    it('leaves a price for a cost reader to set', async () => {
      granted.delete('product.cost.read');
      await openWith(undefined, 'p2');

      expect(value('purchase-line-0-description')).toBe('Peinture blanche');
      expect(q('purchase-line-0-price')).toBeNull();
      const lines = (
        fixture.componentInstance as unknown as { lines: () => { getRawValue(): unknown } }
      )
        .lines()
        .getRawValue();
      expect(lines).toEqual([expect.objectContaining({ productId: 'p2', unitPriceNet: '' })]);
    });

    it('orders no service and no retired product, and says why apart from the ones not found', async () => {
      order.set(orderIn('draft'));
      await openWith('o1', ['p3', 'gone', 'p2', 'p4']);

      expect(value('purchase-line-1-description')).toBe('Peinture blanche');
      expect(q('purchase-line-2')).toBeNull();
      expect(value('purchase-line-0-quantity')).toBe('100');
      expect(noticeToasts()).toEqual([
        { key: 'documents.add_to.taken_in', params: { count: 1 } },
        { key: 'documents.add_to.left_out', params: { count: 1 } },
        { key: 'documents.add_to.left_out_goods', params: { count: 2 } },
      ]);
    });

    it('adds nothing to an order that is no longer a draft, and says why', async () => {
      order.set(orderIn('sent'));
      await openWith('o1', ['p2']);

      expect(noticeToasts()).toEqual([{ key: 'documents.add_to.not_draft' }]);
      expect(readSent()).toEqual([]);
    });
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
      order.set(orderIn('draft'));
      await open('o1');

      const entry = await menuEntry('delete');
      expect(entry?.getAttribute('data-kind')).toBe('annulable');
      entry!.click();
      await settle();

      // Not numbered yet, it is named by its vendor.
      expect(deletes.remove).toHaveBeenCalledWith('c1', 'purchase_order', [
        { id: 'o1', label: 'Sotumag' },
      ]);
      expect(navigate).toHaveBeenCalledWith(['/purchases']);
    });

    it('stays on the draft when the delete is refused, and offers none once sent or to whoever does not write orders', async () => {
      const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
      deletes.remove.mockResolvedValue(false);
      order.set(orderIn('draft'));
      await open('o1');
      (await menuEntry('delete'))!.click();
      await settle();
      expect(navigate).not.toHaveBeenCalled();

      fixture.destroy();
      order.set(orderIn('sent'));
      await open('o1');
      expect(await menuEntry('delete')).toBeNull();

      fixture.destroy();
      granted.delete('purchase.write');
      order.set(orderIn('draft'));
      await open('o1');
      expect(await menuEntry('delete')).toBeNull();
    });
  });

  it('asks once about what is typed before duplicating, and copies nothing for whoever stays', async () => {
    const asked = vi
      .spyOn(TestBed.inject(UnsavedChanges), 'confirmLeave')
      .mockReturnValue(of(false));
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    order.set(orderIn('draft'));
    await open('o1');
    type('field-notesInternal', 'Saisi');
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
    expect((q('field-notesInternal') as HTMLInputElement).value).toBe('Saisi');

    asked.mockReturnValue(of(true));
    duplicate!.run!();
    await settle();
    expect(facade.duplicate).toHaveBeenCalledWith('c1', 'o1');
    await vi.waitFor(() => expect(navigate).toHaveBeenCalled());
  });
});
