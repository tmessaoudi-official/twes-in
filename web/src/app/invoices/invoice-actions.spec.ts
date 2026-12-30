// SPDX-License-Identifier: AGPL-3.0-or-later

import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MatDialog } from '@angular/material/dialog';
import { provideRouter, Router } from '@angular/router';
import { provideTranslateService } from '@ngx-translate/core';
import { Observable, of } from 'rxjs';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthFacade } from '../auth/auth-facade';
import { RecurringApi } from '../recurring/recurring-api';
import { FormatFacade } from '../shared/i18n/format-facade';
import { TextsParts } from '../shared/i18n/texts-part';
import { onRecord, onRows } from '../shared/actions/record-action';
import { FileSaver } from '../shared/files/save-file';
import { RecordDeletes } from '../shared/records/record-deletes';
import { rareOn } from '../shared/list/list-types';
import { ReceiverDialog } from '../shared/receivers/receiver-dialog';
import {
  effectToasts,
  failureToasts,
  offeredNext,
  provideQuietFeedback,
} from '../shared/testing/feedback';
import type { FieldRefusal } from '../shared/form/field-refusals';
import { InvoiceActions, type InvoiceActionsOptions } from './invoice-actions';
import { InvoicesFacade } from './invoices-facade';
import type { InvoiceLine, InvoiceRow } from './invoices-types';

const base: InvoiceRow = {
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
  status: 'issued',
  customerId: 'k1',
  recordedCustomerName: 'Leïla Gharbi',
  customerName: 'Leïla Gharbi',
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
  subtotalNet: '100.000',
  documentDiscount: '0.000',
  savings: null,
  totalNet: '100.000',
  taxes: [],
  totalTax: '19.000',
  fixedTaxes: [],
  total: '119.000',
  withholdings: [],
  netToPay: '119.000',
  amountDue: '119.000',
  amountPaid: '0.000',
  amountCredited: '0.000',
  payments: [],
};

const draft: InvoiceRow = {
  ...base,
  number: null,
  status: 'draft',
  issueDate: null,
  dueDate: null,
};
const due = base;
const paid: InvoiceRow = { ...base, status: 'paid', amountDue: '0.000', amountPaid: '119.000' };
const abandoned: InvoiceRow = { ...draft, status: 'cancelled' };
const creditNote: InvoiceRow = {
  ...base,
  type: 'credit_note',
  correctsInvoiceId: 'i0',
  number: 'AV-2026-00002',
};

const STATES: Record<string, InvoiceRow> = { draft, due, paid, abandoned, creditNote };

// docs/SPEC.md § 7, 2026-10-11 08:26: one declaration per record type, read by the page, the sheet and the rows.
describe('InvoiceActions', () => {
  const granted = new Set<string>();
  const modules = new Set<string>();
  let country = 'TN';
  let formats: string[] = [];
  const error = signal<string | null>(null);
  const refusals = signal<readonly FieldRefusal[]>([]);
  const facade = {
    busy: signal(false).asReadonly(),
    pdfUrl: (companyId: string, id: string) => `/api/companies/${companyId}/invoices/${id}/pdf`,
    pdfCopyUrl: (companyId: string, id: string, kind: string) =>
      `/api/companies/${companyId}/invoices/${id}/pdf?copy=${kind}`,
    recordPayment: vi.fn().mockResolvedValue({ kept: true }),
    cancel: vi.fn(),
    error: error.asReadonly(),
    refusals: refusals.asReadonly(),
    clearError: vi.fn(),
  };
  const dialog = { open: vi.fn() };
  const deletes = { remove: vi.fn() };

  function actions(): InvoiceActions {
    return TestBed.inject(InvoiceActions);
  }

  /** What the record's page offers of the declaration for a document: its ids, as placed, rare read first as the bars do. */
  function onPage(invoice: InvoiceRow): string[] {
    return onRecord(actions().declare(), invoice, false)
      .filter((action) => action.shown !== false)
      .map(
        (action) =>
          `${action.id}:${action.rare || action.destructive ? 'rare' : action.primary ? 'next' : 'frequent'}`,
      );
  }

  /** What the same document's row offers. */
  function onRow(invoice: InvoiceRow): string[] {
    return onRows(actions().declare())
      .filter((action) => action.shown?.(invoice) ?? true)
      .map(
        (action) =>
          `${action.id}:${rareOn(action, invoice) ? 'rare' : action.next?.(invoice) ? 'next' : 'frequent'}`,
      );
  }

  beforeEach(() => {
    granted.clear();
    for (const permission of [
      'invoice.write',
      'invoice.remove',
      'invoice.issue',
      'invoice.credit',
      'payment.write',
      'customer.read',
    ]) {
      granted.add(permission);
    }
    modules.clear();
    modules.add('recurring');
    country = 'TN';
    formats = [];
    dialog.open.mockReset();
    facade.recordPayment.mockClear();
    deletes.remove.mockReset().mockResolvedValue(true);
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideTranslateService(),
        provideQuietFeedback(),
        { provide: InvoicesFacade, useValue: facade },
        {
          provide: AuthFacade,
          useValue: {
            me: () => ({
              company: {
                id: 'c1',
                timezone: 'Africa/Tunis',
                currency: 'TND',
                countryCode: country,
                eInvoicingFormats: formats,
              },
            }),
            hasPermission: (permission: string) => granted.has(permission),
            hasModule: (module: string) => modules.has(module),
          },
        },
        { provide: MatDialog, useValue: dialog },
        { provide: FileSaver, useValue: { save: vi.fn() } },
        { provide: RecurringApi, useValue: { create: vi.fn() } },
        { provide: FormatFacade, useValue: { locale: () => 'fr-TN' } },
        { provide: TextsParts, useValue: { open: () => Promise.resolve() } },
        { provide: RecordDeletes, useValue: deletes },
      ],
    });
  });

  it('offers a row exactly what the document’s page offers, in every state', () => {
    for (const [state, invoice] of Object.entries(STATES)) {
      expect(onRow(invoice), state).toEqual(onPage(invoice));
    }
  });

  it('offers each state what the confirmed design draws', () => {
    expect(onPage(due)).toEqual([
      'record-payment:next',
      'pdf:frequent',
      'duplicate:frequent',
      'print-duplicate:rare',
      'print-current:rare',
      'make-recurring:rare',
      'credit-note:rare',
    ]);
    expect(onPage(draft)).toEqual([
      'pdf:rare',
      'duplicate:rare',
      'make-recurring:rare',
      'cancel:rare',
      'delete:rare',
    ]);
    expect(onPage(paid)).toEqual([
      'pdf:frequent',
      'duplicate:frequent',
      'print-duplicate:rare',
      'print-current:rare',
      'record-overpayment:rare',
      'make-recurring:rare',
      'credit-note:rare',
    ]);
    expect(onPage(abandoned)).toEqual(['pdf:frequent', 'duplicate:frequent']);
    // A credit note is paid back, never collected.
    expect(onPage(creditNote)).toEqual([
      'pdf:frequent',
      'print-duplicate:rare',
      'print-current:rare',
    ]);
  });

  it.each([
    [
      'the duplicate of a credit note, which would correct its invoice twice',
      creditNote,
      'duplicate',
    ],
    [
      'the duplicate of a deposit, which its quote would never give back',
      { ...due, deposit: true },
      'duplicate',
    ],
    ['a schedule made from a cancelled invoice', abandoned, 'make-recurring'],
  ])('offers no action the API always refuses: %s', (_what, invoice, action) => {
    expect(onPage(invoice).map((offered) => offered.split(':')[0])).not.toContain(action);
    expect(onPage(due).map((offered) => offered.split(':')[0])).toContain(action);
  });

  it('offers a credit note while the invoice has something left to credit, paid or not, as the API takes one', () => {
    const credits = (invoice: InvoiceRow) => onPage(invoice).includes('credit-note:rare');
    // Goods returned after the invoice was paid in full are credited: the excess dialog says where the money goes.
    expect(credits(paid)).toBe(true);
    expect(credits({ ...paid, amountCredited: '100.000' })).toBe(true);
    // Credited down to its net to pay, it has nothing left, withheld at source or not.
    expect(credits({ ...paid, amountCredited: '119.000' })).toBe(false);
    expect(
      credits({ ...paid, total: '119.000', netToPay: '117.810', amountCredited: '117.810' }),
    ).toBe(false);
    expect(
      credits({ ...paid, total: '119.000', netToPay: '117.810', amountCredited: '117.800' }),
    ).toBe(true);
  });

  it('offers « Trop-perçu » only to who takes payments and reads customers, as the API asks both', () => {
    const overpays = () => onPage(paid).includes('record-overpayment:rare');
    expect(overpays()).toBe(true);
    granted.delete('customer.read');
    expect(overpays(), 'no right to read customers').toBe(false);
    expect(onPage(due), 'a payment asks nothing of the customer').toContain('record-payment:next');
  });

  it('offers nothing a person may not do', () => {
    granted.clear();
    expect(onPage(due)).toEqual(['pdf:frequent', 'print-duplicate:rare', 'print-current:rare']);
    expect(onPage(draft)).toEqual(['pdf:rare']);
  });

  it('offers « Livrer » on an issued invoice of goods with something left, to a writer of notes with the module on', async () => {
    const left = (value: string) => ({
      lineId: 'l1',
      description: 'Tour CNC',
      quantity: '6.000',
      returned: '0.000',
      onNotes: '0.000',
      delivered: '0.000',
      left: value,
    });
    const goods: InvoiceRow = { ...due, deliveries: [left('6.000')] };
    const delivers = (invoice: InvoiceRow) =>
      onPage(invoice).filter((id) => id.startsWith('deliver'));
    expect(delivers(goods), 'no right to write notes').toEqual([]);

    granted.add('delivery_note.write');
    expect(delivers(goods), 'the module off').toEqual([]);
    modules.add('delivery_notes');
    expect(delivers(goods)).toEqual(['deliver:frequent', 'deliver-part:frequent']);
    expect(onRow(goods)).toEqual(onPage(goods));
    expect(delivers({ ...paid, deliveries: [left('0.500')] })).toHaveLength(2);
    expect(delivers({ ...goods, deliveries: [left('0.000')] }), 'nothing left').toEqual([]);
    expect(delivers({ ...goods, deliveries: [left('-2.000')] }), 'taken back beyond').toEqual([]);
    expect(delivers({ ...goods, status: 'draft' }), 'a draft bills nothing yet').toEqual([]);
    expect(delivers({ ...goods, status: 'cancelled' })).toEqual([]);
    expect(delivers({ ...goods, deposit: true }), 'a deposit delivers no goods').toEqual([]);
    expect(delivers({ ...creditNote, deliveries: [left('1.000')] })).toEqual([]);

    const deliver = Object.assign(facade, { deliver: vi.fn().mockResolvedValue('n1') });
    const router = TestBed.inject(Router);
    const navigate = vi.spyOn(router, 'navigate').mockResolvedValue(true);
    onRecord(actions().declare(), goods, false)
      .find((action) => action.id === 'deliver')!
      .run?.();
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n1']));
    expect(deliver.deliver).toHaveBeenCalledWith('c1', 'i1', null);
    expect(dialog.open, '« Livrer » asks nothing').not.toHaveBeenCalled();

    // « Livrer une partie » drafts from the dialog, which closes on the note it drafted.
    const part = Object.assign(facade, { deliverPart: vi.fn().mockResolvedValue({ kept: 'n2' }) });
    deliver.deliver.mockClear();
    dialog.open.mockReturnValue({ afterClosed: () => of('n2') });
    onRecord(actions().declare(), goods, false)
      .find((action) => action.id === 'deliver-part')!
      .run?.();
    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith(['/delivery-notes', 'n2']));
    const data = dialog.open.mock.calls[0]?.[1].data;
    expect(data.lines).toEqual(goods.deliveries);
    expect(data.subject).toEqual(['FAC-2026-00045', 'Leïla Gharbi']);
    await data.deliver({ l1: '2' });
    expect(part.deliverPart).toHaveBeenCalledWith('c1', 'i1', { l1: '2' });
    expect(deliver.deliver, 'the part is drafted by the dialog').not.toHaveBeenCalled();

    navigate.mockClear();
    dialog.open.mockReturnValue({ afterClosed: () => of(null) });
    onRecord(actions().declare(), goods, false)
      .find((action) => action.id === 'deliver-part')!
      .run?.();
    await vi.waitFor(() => expect(dialog.open).toHaveBeenCalledTimes(2));
    expect(navigate, 'closing the dialog opens nothing').not.toHaveBeenCalled();
  });

  it('drafts one delivery note, and opens one dialog, however often it is pressed before its words are read', async () => {
    vi.spyOn(TestBed.inject(Router), 'navigate').mockResolvedValue(true);
    modules.add('delivery_notes');
    const ofGoods: InvoiceRow = {
      ...due,
      deliveries: [
        {
          lineId: 'l1',
          description: 'Tour CNC',
          quantity: '6.000',
          returned: '0.000',
          onNotes: '0.000',
          delivered: '0.000',
          left: '6.000',
        },
      ],
    };
    const press = (id: string): void => {
      const action = onRecord(actions().declare(), ofGoods, false).find((one) => one.id === id)!;
      action.run?.();
      action.run?.();
    };
    const deliver = Object.assign(facade, { deliver: vi.fn().mockResolvedValue(null) });
    press('deliver');
    await new Promise((done) => setTimeout(done));
    expect(deliver.deliver).toHaveBeenCalledTimes(1);

    dialog.open.mockReturnValue({ afterClosed: () => of(null) });
    press('deliver-part');
    await new Promise((done) => setTimeout(done));
    expect(dialog.open).toHaveBeenCalledTimes(1);
  });

  it('offers the Factur-X files only where the company’s preset writes them, of an issued document', () => {
    // The preset decides, never the country: a Tunisian company whose preset wrote Factur-X would be offered it.
    formats = ['factur_x'];
    expect(onPage(due)).toContain('factur-x-pdf:rare');
    expect(onPage(due)).toContain('factur-x-xml:rare');
    expect(onPage(draft)).not.toContain('factur-x-pdf:rare');
    expect(onPage(abandoned)).not.toContain('factur-x-pdf:rare');
  });

  it('offers no Factur-X to a French company whose preset writes none', () => {
    country = 'FR';
    formats = [];
    expect(onPage(due)).not.toContain('factur-x-pdf:rare');
    expect(onPage(due)).not.toContain('factur-x-xml:rare');
  });

  it('asks before abandoning a draft, with the words that say it is for good', () => {
    const abandon = onRecord(actions().declare(), draft, false).find(
      (action) => action.id === 'cancel',
    );

    expect(abandon?.confirm).toEqual({
      kind: 'definitif',
      subject: ['Leïla Gharbi'],
      title: 'invoices.actions.cancel_title',
      message: 'invoices.actions.cancel_message',
      confirmLabel: 'invoices.actions.confirm_cancel',
      keepLabel: 'invoices.actions.keep',
    });
    expect(abandon?.icon).toBe('delete_forever');
  });

  // Pressed on one row among others that look alike, a draft having no number: the question names whose it is.
  it('names the draft it asks to abandon', () => {
    const ask = onRows(actions().declare()).find((action) => action.id === 'cancel')!.confirm!;

    expect(ask(draft).subject).toEqual(['Leïla Gharbi']);
  });

  // The first press's answer was lost, or a colleague issued it since: the row stood on a state that is gone.
  it('reads the screen again when an abandon is refused for the state reached, and says that state', async () => {
    const changed = vi.fn();
    error.set('conflict');
    refusals.set([{ field: '', reason: 'invoice_cancelled_already', params: {} }]);
    facade.cancel.mockResolvedValue(null);

    onRows(actions().declare({ changed }))
      .find((action) => action.id === 'cancel')!
      .run?.(draft);

    await vi.waitFor(() => expect(changed).toHaveBeenCalledWith(draft));
    expect(facade.clearError).toHaveBeenCalled();
    expect(failureToasts()).toHaveLength(1);
    expect(effectToasts()).toEqual([]);
  });

  it('leaves the screen, and its own line, an abandon refused for anything else', async () => {
    const changed = vi.fn();
    error.set('network');
    refusals.set([]);
    facade.clearError.mockClear();
    facade.cancel.mockClear().mockResolvedValue(null);

    onRows(actions().declare({ changed }))
      .find((action) => action.id === 'cancel')!
      .run?.(draft);

    await vi.waitFor(() => expect(facade.cancel).toHaveBeenCalled());
    await Promise.resolve();
    expect(changed).not.toHaveBeenCalled();
    expect(facade.clearError).not.toHaveBeenCalled();
    expect(failureToasts()).toEqual([]);
  });

  it('deletes a draft without asking, then tells the screen it is gone, or that it changed when it says nothing', async () => {
    const gone = vi.fn();
    const changed = vi.fn();
    const remove = (options: InvoiceActionsOptions) =>
      onRecord(actions().declare(options), draft, false).find((action) => action.id === 'delete')!;

    expect(remove({}).confirm).toBeUndefined();
    remove({ gone, changed }).run?.();
    await vi.waitFor(() => expect(gone).toHaveBeenCalled());
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'invoice', [
      { id: draft.id, label: draft.customerName },
    ]);
    expect(changed).not.toHaveBeenCalled();

    onRows(actions().declare({ changed }))
      .find((action) => action.id === 'delete')!
      .run?.(draft);
    await vi.waitFor(() => expect(changed).toHaveBeenCalledWith(draft));
  });

  it('leaves the screen as it is when the draft is refused, being named by another record', async () => {
    deletes.remove.mockResolvedValue(false);
    const gone = vi.fn();
    const changed = vi.fn();
    onRecord(actions().declare({ gone, changed }), draft, false)
      .find((action) => action.id === 'delete')!
      .run?.();
    await vi.waitFor(() => expect(deletes.remove).toHaveBeenCalled());
    await Promise.resolve();
    expect(gone).not.toHaveBeenCalled();
    expect(changed).not.toHaveBeenCalled();
  });

  it('offers a draft its delete alone where the company offers the cancel only once a delete is refused', () => {
    const deleteAlone: InvoiceRow = { ...draft, offersCancel: false };

    expect(onPage(deleteAlone)).toEqual([
      'pdf:rare',
      'duplicate:rare',
      'make-recurring:rare',
      'delete:rare',
    ]);
    expect(onRow(deleteAlone)).toEqual(onPage(deleteAlone));

    // Whoever may not delete it keeps the one way to end it.
    granted.delete('invoice.remove');
    expect(onPage(deleteAlone)).toContain('cancel:rare');
    expect(onPage(deleteAlone)).not.toContain('delete:rare');
    expect(onRow(deleteAlone)).toEqual(onPage(deleteAlone));
  });

  it('reads a draft offering its delete alone again once that delete is refused, so its cancel is offered', async () => {
    deletes.remove.mockResolvedValue(false);
    const deleteAlone: InvoiceRow = { ...draft, offersCancel: false };
    const gone = vi.fn();
    const changed = vi.fn();
    onRecord(actions().declare({ gone, changed }), deleteAlone, false)
      .find((action) => action.id === 'delete')!
      .run?.();

    await vi.waitFor(() => expect(changed).toHaveBeenCalledWith(deleteAlone));
    expect(gone).not.toHaveBeenCalled();
  });

  describe('« Corriger qui a reçu… »', () => {
    const goodsLine: InvoiceLine = {
      productId: 'p1',
      description: 'Tour CNC',
      quantity: '1.000',
      unitId: 'u1',
      unitPriceNet: '100.0000',
      discountRate: null,
      discountAmount: null,
      taxComponentIds: [],
      sourceDeliveryNoteLineId: null,
      sourceLeft: null,
      productReference: 'TOUR-1',
      productName: 'Tour CNC',
      productTracking: null,
      lotCode: null,
      returned: false,
      takesGoodsBack: false,
      deductsInvoiceId: null,
      section: null,
      creditedLineId: null,
      givesDiscountBack: false,
      leftWithLineId: null,
      alreadyOut: false,
      alreadyOutQuantity: null,
      leftWithInvoice: null,
      net: '100.000',
    };
    const wrong = { name: 'Mauvais 4821', contactId: null };
    const handed: InvoiceRow = { ...due, lines: [goodsLine], receivedBy: wrong };
    const corrects = (invoice: InvoiceRow) => onPage(invoice).includes('correct-receiver:rare');

    it('is offered on an issued invoice handing its own goods, to whoever writes invoices, alike on its row', () => {
      expect(corrects(handed)).toBe(true);
      expect(onRow(handed)).toEqual(onPage(handed));
      expect(corrects({ ...handed, receivedBy: null }), 'nobody named yet').toBe(true);
      expect(corrects({ ...paid, lines: [goodsLine] }), 'paid, the goods still left').toBe(true);
      expect(corrects({ ...handed, receiverRule: null }), 'a row reads no rule').toBe(true);
      // A row that reads no rule offers it only where someone is named: its customer may name nobody, which its page,
      // reading the rule, would say by not offering it.
      expect(
        corrects({ ...handed, receiverRule: null, receivedBy: null }),
        'a row naming nobody',
      ).toBe(false);

      expect(corrects({ ...handed, status: 'draft' }), 'a draft names it in its form').toBe(false);
      expect(corrects({ ...handed, status: 'cancelled' })).toBe(false);
      expect(corrects({ ...creditNote, lines: [goodsLine] }), 'a credit note hands nothing').toBe(
        false,
      );
      expect(corrects({ ...handed, deposit: true }), 'nor does a deposit').toBe(false);
      expect(corrects({ ...handed, lines: [{ ...goodsLine, productId: null }] }), 'services').toBe(
        false,
      );
      expect(
        corrects({ ...handed, lines: [{ ...goodsLine, sourceDeliveryNoteLineId: 'dl1' }] }),
        'its notes handed the goods',
      ).toBe(false);
      expect(
        corrects({ ...handed, receiverRule: 'off', receivedBy: null }),
        'its customer names nobody',
      ).toBe(false);
      expect(corrects({ ...handed, receiverRule: 'off' }), 'named, it can be taken away').toBe(
        true,
      );
      granted.delete('invoice.write');
      expect(corrects(handed), 'without invoice.write').toBe(false);
    });

    function correctReceiver(answer: unknown = null, changed = vi.fn()) {
      const receivers = vi.fn().mockResolvedValue([{ contactId: 'ct1', name: 'Sami Trabelsi' }]);
      const correct = vi.fn().mockResolvedValue(answer);
      Object.assign(facade, { receivers, correctReceiver: correct });
      onRecord(actions().declare({ changed }), handed, false)
        .find((action) => action.id === 'correct-receiver')!
        .run?.();
      return { receivers, correct, changed };
    }

    it('asks in the shared dialog, then says it with « Annuler », which names again whoever was named before', async () => {
      const sami = { ...handed, receivedBy: { name: 'Sami Trabelsi', contactId: 'ct1' } };
      dialog.open.mockImplementation((_component, config) => ({
        afterClosed: () => {
          return new Observable((subscriber) => {
            void config.data
              .save({ contactId: 'ct1', name: null, addToContacts: false })
              .then(() => subscriber.next(true));
          });
        },
      }));
      const { receivers, correct, changed } = correctReceiver({ kept: sami });

      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['invoices.receiver_corrected:corrigeable']),
      );
      const data = dialog.open.mock.calls[0]![1].data;
      expect(dialog.open.mock.calls[0]![0]).toBe(ReceiverDialog);
      expect(data.subject).toEqual(['FAC-2026-00045', 'Leïla Gharbi']);
      expect([data.title, data.current, data.required]).toEqual([
        'invoices.actions.correct_receiver',
        wrong,
        false,
      ]);
      expect(await data.contacts).toEqual([{ contactId: 'ct1', name: 'Sami Trabelsi' }]);
      expect(receivers).toHaveBeenCalledWith('c1', 'k1');
      expect(correct).toHaveBeenCalledWith('c1', 'i1', {
        contactId: 'ct1',
        name: null,
        addToContacts: false,
      });
      expect(changed).toHaveBeenCalledWith(sami);

      const undo = offeredNext();
      expect(undo?.key).toBe('receivers.undo');
      correct.mockResolvedValue({ kept: handed });
      undo?.run();
      await vi.waitFor(() =>
        expect(correct).toHaveBeenLastCalledWith('c1', 'i1', {
          contactId: null,
          name: 'Mauvais 4821',
          addToContacts: false,
        }),
      );
      await vi.waitFor(() =>
        expect(effectToasts()).toEqual([
          'invoices.receiver_corrected:corrigeable',
          'invoices.receiver_corrected:corrigeable',
        ]),
      );
      expect(changed).toHaveBeenLastCalledWith(handed);

      // Undone in turn, it names again whom the correction named: the same contact.
      correct.mockResolvedValue({ kept: sami });
      offeredNext()?.run();
      await vi.waitFor(() =>
        expect(correct).toHaveBeenLastCalledWith('c1', 'i1', {
          contactId: 'ct1',
          name: null,
          addToContacts: false,
        }),
      );
    });

    it('says why when « Annuler » is refused, and that the name was not put back', async () => {
      dialog.open.mockReturnValue({ afterClosed: () => of(true) });
      const { correct, changed } = correctReceiver();
      await vi.waitFor(() =>
        expect(effectToasts()).toEqual(['invoices.receiver_corrected:corrigeable']),
      );
      expect(changed).toHaveBeenCalled();
      correct.mockResolvedValue({
        refused: [{ field: 'receivedBy', reason: 'receiver_off', params: {} }],
      });
      offeredNext()?.run();
      await vi.waitFor(() => expect(failureToasts()).toEqual(['receivers.undo_refused']));
    });

    it('says nothing when the dialog is left', async () => {
      dialog.open.mockReturnValue({ afterClosed: () => of(false) });
      const { changed } = correctReceiver();
      await vi.waitFor(() => expect(dialog.open).toHaveBeenCalled());
      await Promise.resolve();
      expect(effectToasts()).toEqual([]);
      expect(changed).not.toHaveBeenCalled();
    });
  });

  it('records a payment from a row, asked in the dialog with what the row still owes, and says the row changed', async () => {
    dialog.open.mockReturnValue({ afterClosed: () => of(true) });
    const changed = vi.fn();
    const pay = onRows(actions().declare({ changed })).find(
      (action) => action.id === 'record-payment',
    )!;

    pay.run?.(due);
    await vi.waitFor(() => expect(changed).toHaveBeenCalledWith(due));

    // The dialog records through the page, and closes on what was kept.
    const data = dialog.open.mock.calls[0]![1].data;
    expect(data.group.getRawValue().amount).toBe('119.000');
    await data.record(data.group.getRawValue());
    expect(facade.recordPayment).toHaveBeenCalledWith(
      'c1',
      'i1',
      expect.objectContaining({ amount: '119.000' }),
    );
  });
});
