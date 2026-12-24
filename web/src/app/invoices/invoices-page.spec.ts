// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { computed, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { provideRouter, Router } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { WINDOW_CLASS, type WindowClass } from '../shared/ui/window-class';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import { provideQuietFeedback } from '../shared/testing/feedback';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { InvoicesFacade } from './invoices-facade';
import { InvoicesPage } from './invoices-page';
import type {
  InvoiceOptions,
  InvoiceRow,
  InvoicesError,
  InvoiceStatusCounts,
} from './invoices-types';
import { exportEntry } from '../shared/testing/list-export';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      invoices: {
        draft: 'Brouillon',
        types: { credit_note: 'Avoir' },
        statuses: {
          draft: 'Brouillon',
          issued: 'Émise',
          overdue: 'En retard',
          partially_paid: 'Partiellement payée',
          paid: 'Soldée',
        },
        errors: { network: 'Le serveur est injoignable.' },
      },
      import: {
        rejections: { invoice_not_cancellable: 'Le document « {{reference}} » est émis.' },
      },
    });
  }
}

const issued: InvoiceRow = {
  id: 'i1',
  version: 1,
  offersCancel: true,
  type: 'invoice',
  correctsInvoiceId: null,
  creditNoteReason: null,
  deposit: false,
  takesGoodsBack: false,
  quoteId: null,
  deliveryNotes: [],
  deliveredBy: [],
  delivery: 'none',
  deliveries: [],
  number: 'FAC-2026-00045',
  status: 'partially_paid',
  customerId: 'k1',
  recordedCustomerName: 'Groupe Carthage Médias',
  customerName: 'Groupe Carthage Médias',
  establishmentId: 'e1',
  issueDate: '2026-09-10',
  dueDate: '2999-10-10',
  supplyDate: null,
  paymentTermsDays: 30,
  customerReference: null,
  notesPrinted: null,
  notesInternal: null,
  receivedBy: null,
  receiverRule: 'optional',
  discountAmount: null,
  operationCategory: null,
  purchaseAttestationNumber: null,
  purchaseAttestationDate: null,
  vatOnDebits: null,
  documentTaxComponentIds: [],
  lines: [],
  subtotalNet: '10000.000',
  documentDiscount: '0.000',
  savings: null,
  totalNet: '10000.000',
  taxes: [],
  totalTax: '1900.000',
  fixedTaxes: [],
  total: '11900',
  withholdings: [],
  netToPay: '11900',
  amountDue: '5950',
  amountPaid: '5950.000',
  amountCredited: '0.000',
  payments: [],
};

describe('InvoicesPage', () => {
  const error = signal<InvoicesError | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const statusCounts = signal<InvoiceStatusCounts | null>(null);
  const facade = {
    busy: signal(false).asReadonly(),
    invoices: signal<readonly InvoiceRow[]>([
      issued,
      { ...issued, id: 'i2', number: 'FAC-2026-00043', status: 'issued', dueDate: '2000-01-01' },
      {
        ...issued,
        id: 'i3',
        number: null,
        status: 'draft',
        recordedCustomerName: null,
        dueDate: null,
      },
      { ...issued, id: 'i4', number: 'AV-2026-00001', type: 'credit_note', status: 'issued' },
    ]).asReadonly(),
    options: signal<InvoiceOptions | null>({
      currency: 'TND',
      currencyScale: 3,
      operationCategory: false,
      lineDiscountAmountEntry: 'per_line' as const,
      establishments: [],
      retiredUnits: [],
      retiredTaxes: [],
      units: [],
      taxes: [],
    }).asReadonly(),
    error: error.asReadonly(),
    refusals: refusals.asReadonly(),
    readFailed: computed(() => error() !== null),
    readRefusedFilter: signal(false).asReadonly(),
    total: signal(2).asReadonly(),
    statusCounts: statusCounts.asReadonly(),
    loadListContext: vi.fn(),
    loadPage: vi.fn(),
    loadStatusCounts: vi.fn(),
    peek: vi.fn(),
    exportUrl: (companyId: string, _search: unknown, format: string) =>
      `/api/companies/${companyId}/exports/invoices.${format}`,
    pdfUrl: (companyId: string, id: string) => `/api/companies/${companyId}/invoices/${id}/pdf`,
    pdfCopyUrl: (companyId: string, id: string, kind: string) =>
      `/api/companies/${companyId}/invoices/${id}/pdf/${kind}`,
  };
  const windowClass = signal<WindowClass>('expanded');
  const auth = {
    me: () => ({
      user: { id: 'u1' },
      company: { id: 'c1', name: 'Acme', timezone: 'Africa/Tunis' },
    }),
    hasPermission: vi.fn(),
    hasModule: () => true,
  };
  let fixture: ComponentFixture<InvoicesPage>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);
  const text = (testId: string): string => (q(testId)?.textContent ?? '').replace(/\s/g, ' ');
  const tone = (testId: string) =>
    q(testId)?.querySelector('app-status-badge')?.getAttribute('data-tone');

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  afterEach(() => {
    // A menu opened in a case draws over the page, outside the fixture.
    document.querySelectorAll('.cdk-overlay-container').forEach((element) => element.remove());
  });

  beforeEach(async () => {
    error.set(null);
    refusals.set([]);
    facade.loadListContext.mockReset().mockResolvedValue(undefined);
    facade.loadPage.mockReset().mockResolvedValue(undefined);
    facade.loadStatusCounts.mockReset().mockResolvedValue(undefined);
    statusCounts.set(null);
    windowClass.set('expanded');
    facade.peek.mockReset().mockResolvedValue(issued);
    auth.hasPermission.mockReset().mockReturnValue(true);
    TestBed.configureTestingModule({
      imports: [InvoicesPage],
      providers: [
        provideQuietFeedback(),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: InvoicesFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
        { provide: WINDOW_CLASS, useValue: windowClass },
      ],
    });
    fixture = TestBed.createComponent(InvoicesPage);
    await settle();
  });

  it('lists each invoice with its number, customer, amount still due and status, its total on request', () => {
    expect(facade.loadListContext).toHaveBeenCalledWith('c1');
    const row = text('invoice-i1');
    expect(row).toContain('FAC-2026-00045');
    expect(row).toContain('Groupe Carthage Médias');
    expect(row).not.toContain('11 900,000');
    expect(row).toContain('5 950,000');
    expect(row).toContain('Partiellement payée');
    expect(tone('invoice-i1')).toBe('warning');
    // The row's number IS the link now; "Ouvrir" is gone (design review finding 1).
    expect(q('list-link-i1')?.textContent).toContain('FAC-2026-00045');
    expect(q('invoice-open-i1')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-24 22:51 (row 123) and 2026-09-26: from a tablet up, an issued document opens as a sheet
  // over its list, named in the list's own address; a draft opens its editor, and a phone the record itself.
  it('offers what the list shows as a CSV or an Excel file', () => {
    expect(exportEntry(fixture, 'invoices-export', 'csv')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/invoices.csv',
    );
    expect(exportEntry(fixture, 'invoices-export', 'xlsx')?.getAttribute('data-address')).toBe(
      '/api/companies/c1/exports/invoices.xlsx',
    );
  });

  it('opens an issued document as a sheet over the list, and a draft in its editor', async () => {
    expect(q('list-link-i1')?.getAttribute('href')).toBe('/invoices?open=i1');
    expect(q('list-link-i4')?.getAttribute('href')).toBe('/invoices?open=i4');
    expect(q('list-link-i3')?.getAttribute('href')).toBe('/invoices/i3');

    windowClass.set('medium');
    await settle();
    expect(q('list-link-i1')?.getAttribute('href')).toBe('/invoices?open=i1');
  });

  it('opens every document at its own address on a phone, where a sheet would cover the list', async () => {
    windowClass.set('compact');
    await settle();
    expect(q('list-link-i1')?.getAttribute('href')).toBe('/invoices/i1');
    expect(q('list-link-i3')?.getAttribute('href')).toBe('/invoices/i3');
  });

  it('shows the sheet of the document its address names, and forgets it when the sheet is closed', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    expect(q('invoice-sheet')).toBeNull();
    fixture.componentRef.setInput('open', 'i1');
    await settle();
    expect(facade.peek).toHaveBeenCalledWith('c1', 'i1');
    expect(q('invoice-sheet')).not.toBeNull();
    // The list stays beside it, still usable.
    expect(q('invoice-i2')).not.toBeNull();
    // Its row says it is the one open.
    expect(q('invoice-i1')?.getAttribute('aria-current')).toBe('true');
    expect(q('invoice-i2')?.getAttribute('aria-current')).toBeNull();

    q('invoice-sheet-close')!.click();
    expect(navigate).toHaveBeenCalledWith(
      [],
      expect.objectContaining({ queryParams: { open: null }, queryParamsHandling: 'merge' }),
    );
  });

  it('opens at its own address a sheet named on a phone, as a link copied from a wider screen', async () => {
    const navigate = vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    windowClass.set('compact');
    fixture.componentRef.setInput('open', 'i1');
    await settle();
    expect(q('invoice-sheet')).toBeNull();
    expect(navigate).toHaveBeenCalledWith(['/invoices', 'i1'], { replaceUrl: true });
  });

  it('shows an issued invoice past its due day as overdue, in the danger tone', () => {
    expect(text('invoice-i2')).toContain('En retard');
    expect(tone('invoice-i2')).toBe('danger');
  });

  it('names a draft by today’s customer and marks a credit note as one', () => {
    expect(text('invoice-i3')).toContain('Brouillon');
    expect(text('invoice-i3')).toContain('Carthage');
    expect(tone('invoice-i3')).toBe('neutral');
    expect(text('invoice-i4')).toContain('Avoir');
  });

  // The cheque and traite portfolio was once reachable only by typing its address; it waits in the header's « ⋮ »,
  // between « Exporter ▾ » and the new invoice, so the one filled button stays last.
  it('leads to the cheque and traite portfolio from its header menu', () => {
    const head = (fixture.nativeElement as HTMLElement).querySelector('.twes-page-head')!;
    const order = [...head.querySelectorAll('[data-testid]')]
      .map((element) => element.getAttribute('data-testid'))
      .filter((id) => ['invoices-export', 'invoices-more', 'invoice-add'].includes(id!));
    expect(order).toEqual(['invoices-export', 'invoices-more', 'invoice-add']);
    expect(q('invoices-portfolio')).toBeNull();

    q('invoices-more')!.click();
    fixture.detectChanges();
    const entry = document.body.querySelector('[data-testid="invoices-portfolio"]');
    expect(entry?.getAttribute('href')).toBe('/instruments');
    expect(entry?.textContent).toContain('invoices.portfolio.open');
  });

  it('offers a new invoice to a writer only', async () => {
    expect(q('invoice-add')).not.toBeNull();

    auth.hasPermission.mockReturnValue(false);
    fixture = TestBed.createComponent(InvoicesPage);
    await settle();
    expect(q('invoice-add')).toBeNull();
  });

  // docs/SPEC.md § 7, 2026-09-26: each status chip says how many it would list, as the API counts them.
  it('asks the API what each status would list, and says it on the chips', async () => {
    expect(facade.loadStatusCounts).toHaveBeenCalledWith(
      'c1',
      expect.objectContaining({ q: '', documentType: [] }),
    );
    statusCounts.set({
      all: 48,
      statuses: { draft: 2, issued: 6, overdue: 3, partially_paid: 1, paid: 34, cancelled: 2 },
    });
    await settle();

    // The counts are in the Select's panel: open the facet, read the option, close it.
    const count = async (id: string): Promise<string | null | undefined> => {
      const trigger = q(`list-facet-${id.split('-')[2]}`)!;
      trigger.click();
      await settle();
      const text = document.body
        .querySelector(`[data-testid="${id}"] [data-option-count] [data-count]`)
        ?.textContent?.trim();
      trigger.click();
      await settle();
      return text;
    };
    // Status combines, so it has no « all » entry to carry the total: each option carries its own count.
    expect(await count('list-facet-status-overdue')).toBe('3');
    expect(await count('list-facet-status-paid')).toBe('34');
    // The kind has no counts from the API, so it shows none rather than the page's.
    expect(await count('list-facet-type-invoice')).toBeUndefined();
  });

  it('names the key that opens a new invoice from here (docs/SPEC.md § 7, 2026-09-24 22:51)', () => {
    expect(q('invoice-add')?.getAttribute('aria-keyshortcuts')).toBe('n');
    expect(q('invoice-add')?.querySelector('kbd')?.textContent).toBe('N');
  });

  it('says why the list could not be read', async () => {
    error.set('network');
    await settle();
    expect(q('invoices-error')?.textContent).toContain('injoignable');
  });

  it('says a row’s step its invoice’s state refuses in its reason’s words', async () => {
    error.set('conflict');
    refusals.set([
      { field: '', reason: 'invoice_not_cancellable', params: { reference: 'FAC-2026-00001' } },
    ]);
    await settle();
    expect(q('invoices-error')?.textContent?.trim()).toBe(
      'Le document « FAC-2026-00001 » est émis.',
    );
  });
});
