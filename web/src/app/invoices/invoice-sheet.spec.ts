// SPDX-License-Identifier: AGPL-3.0-or-later

import type { NotRead } from '../shared/errors/unknown-refusal';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../auth/auth-facade';
import { Session } from '../shared/session/session';
import { BrowserStorageSettings } from '../shared/settings/browser-storage-settings';
import { provideQuietFeedback } from '../shared/testing/feedback';
import { announceSaved } from '../shared/testing/live';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../shared/settings/settings-facade';
import { InvoiceSheet } from './invoice-sheet';
import { InvoicesFacade } from './invoices-facade';
import type { InvoiceOptions, InvoiceRow } from './invoices-types';
import { RouteGates } from '../shell/permission-guard';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      invoices: {
        statuses: { partially_paid: 'Partiellement payée', paid: 'Soldée', overdue: 'En retard' },
        fields: { issueDate: 'Émise le', dueDate: 'Échéance', establishmentId: 'Établissement' },
        payments: {
          title: 'Paiements',
          collect: 'Encaisser',
          from_credit: 'Crédit du client',
          methods: { transfer: 'Virement', other: 'Autre' },
        },
        due: { left: 'Reste à encaisser', paid_of: '{{paid}} payés sur {{total}}' },
        home: {
          late: '{{days}} j de retard',
          due_today: 'Échéance aujourd’hui',
          due_in: 'Échéance dans {{days}} j',
        },
        actions: { pdf: 'Télécharger le PDF' },
        sheet: {
          label: 'Aperçu de {{number}}',
          terms: '{{days}} jours',
          open: 'Ouvrir',
          close: 'Fermer l’aperçu',
          unreadable: 'Ce document ne peut pas être lu.',
        },
      },
    });
  }
}

const invoice: InvoiceRow = {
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
  customerName: 'Carthage (today)',
  establishmentId: 'e1',
  issueDate: '2026-09-10',
  dueDate: '2026-10-10',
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
  total: '11900.000',
  withholdings: [],
  netToPay: '11900.000',
  amountDue: '5950.000',
  amountPaid: '5950.000',
  amountCredited: '0.000',
  payments: [
    {
      id: 'p1',
      date: '2026-09-12',
      amount: '5950.000',
      method: 'transfer',
      reference: 'VIR 882104',
      notes: null,
      fromCredit: false,
    },
  ],
};

const options: InvoiceOptions = {
  currency: 'TND',
  currencyScale: 3,
  operationCategory: false,
  lineDiscountAmountEntry: 'per_line' as const,
  establishments: [{ id: 'e1', code: 'S', name: 'Siège — Tunis', isDefault: true, isActive: true }],
  retiredUnits: [],
  retiredTaxes: [],
  units: [],
  taxes: [],
};

// docs/SPEC.md § 7, 2026-09-24 22:51 and 2026-09-26: from a tablet up, a document opens as a sheet over its list.
describe('InvoiceSheet', () => {
  const facade = {
    options: signal<InvoiceOptions | null>(options).asReadonly(),
    busy: signal(false).asReadonly(),
    peek: vi.fn(),
    peekAgain: vi.fn(),
    loadListContext: vi.fn(),
    pdfUrl: (companyId: string, id: string) => `/api/companies/${companyId}/invoices/${id}/pdf`,
    pdfCopyUrl: (companyId: string, id: string, kind: string) =>
      `/api/companies/${companyId}/invoices/${id}/pdf/${kind}`,
  };
  const granted = new Set(['payment.write']);
  const auth = {
    me: () => ({ user: { id: 'u1' }, company: { id: 'c1', timezone: 'Africa/Tunis' } }),
    hasPermission: (permission: string) => granted.has(permission),
    grantedByRole: (permission: string) => granted.has(permission),
    hasModule: (module: string) => modules.has(module),
  };
  const modules = new Set(['customers']);
  let fixture: ComponentFixture<InvoiceSheet>;
  let closed = 0;

  const q = (id: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${id}"]`);
  const text = (id: string) => (q(id)?.textContent ?? '').replace(/\s+/g, ' ').trim();

  async function open(row: InvoiceRow | NotRead = invoice, today = '2026-09-16'): Promise<void> {
    facade.peek.mockReset().mockResolvedValue(row);
    fixture = TestBed.createComponent(InvoiceSheet);
    fixture.componentRef.setInput('invoiceId', 'i1');
    fixture.componentRef.setInput('today', today);
    fixture.componentInstance.closed.subscribe(() => (closed += 1));
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
  }

  beforeEach(() => {
    closed = 0;
    granted.clear();
    granted.add('payment.write');
    modules.clear();
    modules.add('customers');
    TestBed.configureTestingModule({
      imports: [InvoiceSheet],
      providers: [
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: InvoicesFacade, useValue: facade },
        { provide: AuthFacade, useValue: auth },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
  });

  it('reads the document it is given and says what is still to collect, and by when', async () => {
    granted.add('customer.read');
    await open();
    expect(facade.peek).toHaveBeenCalledWith('c1', 'i1');

    expect(text('invoice-sheet-title')).toBe('FAC-2026-00045');
    expect(text('invoice-sheet-status')).toContain('Partiellement payée');
    // The customer as the document recorded them, leading to their record.
    expect(text('invoice-sheet-customer')).toContain('Groupe Carthage Médias');
    expect(q('invoice-sheet-customer')?.getAttribute('href')).toBe('/customers/k1');
    expect(text('invoice-sheet-due')).toContain('Reste à encaisser');
    expect(text('invoice-sheet-due')).toContain('5 950,000');
    expect(text('invoice-sheet-due')).toContain('TND');
    expect(text('invoice-sheet-due')).toContain('5 950,000 payés sur 11 900,000');
    expect(text('invoice-sheet-due')).toContain('Échéance dans 24 j');
    expect(q('invoice-sheet-progress')?.getAttribute('aria-valuenow')).toBe('50');
  });

  it('counts what is paid against the net to pay, as what is left is, when a tax is withheld at source', async () => {
    await open({
      ...invoice,
      total: '2143.000',
      withholdings: [{ code: 'RS1', rate: '1.000', base: '2143.000', amount: '21.430' }],
      netToPay: '2121.570',
      amountPaid: '1060.785',
      amountDue: '1060.785',
    });

    expect(text('invoice-sheet-due')).toContain('1 060,785 payés sur 2 121,570');
    expect(q('invoice-sheet-progress')?.getAttribute('aria-label')).toMatch(/sur 2\s121,570$/);
    expect(q('invoice-sheet-progress')?.getAttribute('aria-valuenow')).toBe('50');
  });

  it('reads the document again when somebody else changes it, leaving the focus where it is', async () => {
    await open();
    const elsewhere = document.createElement('button');
    document.body.append(elsewhere);
    elsewhere.focus();
    facade.peekAgain.mockReset().mockResolvedValue({
      ...invoice,
      status: 'paid',
      amountDue: '0.000',
      amountPaid: '11900.000',
    });

    await announceSaved('invoice', 'i1', { id: 'u2', name: 'Nadia' }, 'invoice.payment_recorded');
    await fixture.whenStable();
    fixture.detectChanges();

    expect(facade.peekAgain).toHaveBeenCalledExactlyOnceWith('c1', invoice);
    expect(text('invoice-sheet-status')).toContain('Soldée');
    expect(q('invoice-sheet-due')).toBeNull();
    expect(q('document-action-record-payment')).toBeNull();
    expect(document.activeElement).toBe(elsewhere);
    elsewhere.remove();
  });

  it('shows the document opened last, whatever answers after it', async () => {
    let late: (row: InvoiceRow) => void = () => undefined;
    facade.peek
      .mockReset()
      .mockImplementationOnce(() => new Promise((resolve) => (late = resolve)))
      .mockResolvedValue({ ...invoice, id: 'i2', number: 'FAC-2026-00046' });
    fixture = TestBed.createComponent(InvoiceSheet);
    fixture.componentRef.setInput('invoiceId', 'i1');
    fixture.componentRef.setInput('today', '2026-09-16');
    fixture.detectChanges();
    fixture.componentRef.setInput('invoiceId', 'i2');
    fixture.detectChanges();
    await fixture.whenStable();

    late(invoice);
    await fixture.whenStable();
    fixture.detectChanges();

    expect(text('invoice-sheet-title')).toBe('FAC-2026-00046');
  });

  it('names the customer without a link where the customers module is off', async () => {
    modules.clear();
    await open();
    expect(text('invoice-sheet-customer')).toContain('Groupe Carthage Médias');
    expect(q('invoice-sheet-customer')?.getAttribute('href')).toBeNull();
  });

  it('names the customer without a link to whoever may not open customers', async () => {
    vi.spyOn(TestBed.inject(RouteGates), 'opens').mockImplementation(
      ([page]) => page !== '/customers',
    );
    await open();
    expect(text('invoice-sheet-customer')).toContain('Groupe Carthage Médias');
    expect(q('invoice-sheet-customer')?.getAttribute('href')).toBeNull();
  });

  it('names its establishment as it is called today once it is renamed elsewhere', async () => {
    await open();
    facade.loadListContext.mockClear();

    await announceSaved('establishment', 'e1');

    expect(facade.loadListContext).toHaveBeenCalledWith('c1');
  });

  it('lays out when it was issued, its terms, its establishment and its payments', async () => {
    await open();
    expect(text('invoice-sheet-details')).toContain('10/09/2026');
    expect(text('invoice-sheet-details')).toContain('10/10/2026 · 30 jours');
    expect(text('invoice-sheet-details')).toContain('Siège — Tunis');
    expect(text('invoice-sheet-payment-p1')).toContain('Virement');
    expect(text('invoice-sheet-payment-p1')).toContain('12/09/2026');
    expect(text('invoice-sheet-payment-p1')).toContain('VIR 882104');
    expect(text('invoice-sheet-payment-p1')).toContain('5 950,000');
  });

  it('reads a payment’s notes back, and says one made of the customer’s credit instead of « Autre »', async () => {
    const [transfer] = invoice.payments;
    await open({
      ...invoice,
      payments: [
        { ...transfer!, notes: 'Reçu au salon, par Mme Trabelsi' },
        { ...transfer!, id: 'p2', method: 'other', reference: null, fromCredit: true },
      ],
    });
    expect(text('invoice-sheet-payment-notes-p1')).toBe('Reçu au salon, par Mme Trabelsi');
    expect(text('invoice-sheet-payment-p2')).toContain('Crédit du client');
    expect(text('invoice-sheet-payment-p2')).not.toContain('Autre');
    expect(q('invoice-sheet-payment-notes-p2')).toBeNull();
  });

  it('gives a credit note no due day nor terms, which only an invoice has', async () => {
    await open({ ...invoice, type: 'credit_note', correctsInvoiceId: 'i0', status: 'issued' });
    expect(text('invoice-sheet-details')).toContain('10/09/2026');
    expect(text('invoice-sheet-details')).not.toContain('Échéance');
    expect(text('invoice-sheet-details')).not.toContain('30 jours');
  });

  it('says how late a document is once its due day has passed', async () => {
    await open(invoice, '2026-10-13');
    expect(text('invoice-sheet-due')).toContain('3 j de retard');
  });

  it('opens the record, and offers the record page’s own actions: the payment taken in place, the PDF', async () => {
    await open();
    expect(q('invoice-sheet-open')?.getAttribute('href')).toBe('/invoices/i1');
    expect(q('document-action-record-payment')?.tagName).toBe('BUTTON');
    expect(text('document-action-record-payment')).toContain('Encaisser');
    expect(q('document-action-pdf')?.getAttribute('href')).toBe(
      '/api/companies/c1/invoices/i1/pdf',
    );
  });

  it('offers no payment to somebody who may not record one, nor on a settled document', async () => {
    granted.clear();
    await open();
    expect(q('document-action-record-payment')).toBeNull();

    granted.add('payment.write');
    await open({ ...invoice, status: 'paid', amountDue: '0.000', amountPaid: '11900.000' });
    expect(q('document-action-record-payment')).toBeNull();
    expect(q('invoice-sheet-due')).toBeNull();
  });

  it('closes when asked, from its button or with Escape', async () => {
    await open();
    q('invoice-sheet-close')!.click();
    q('invoice-sheet')!.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    );
    expect(closed).toBe(2);
  });

  it('says so when the document cannot be read', async () => {
    await open({ failure: { unknown: 'not_found' } });
    expect(q('invoice-sheet-unreadable')?.textContent).toContain(
      'Ce document ne peut pas être lu.',
    );
    expect(q('invoice-sheet-unreadable')?.textContent).toContain('feedback.unknown_refusal');
    expect(q('invoice-sheet-title')).toBeNull();
  });

  it('reads the document again from the line saying it could not be read', async () => {
    await open({ failure: 'network' });
    facade.peek.mockResolvedValue(invoice);

    q('invoice-sheet-retry')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(q('invoice-sheet-unreadable')).toBeNull();
    expect(q('invoice-sheet-title')).not.toBeNull();
  });
});
