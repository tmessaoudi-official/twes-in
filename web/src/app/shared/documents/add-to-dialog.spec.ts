// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { type ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { By } from '@angular/platform-browser';
import { provideTranslateService, TranslateService } from '@ngx-translate/core';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { PickField } from '../form/pick-field';
import { FormatFacade } from '../i18n/format-facade';
import {
  AddToDialog,
  type AddToData,
  type AddToDraft,
  type AddToDrafts,
  type AddToTarget,
} from './add-to-dialog';

/** What every case shares: the products' question, no help. */
const asked = { subject: [], title: 'documents.add_to.title', help: null } as const;

const carthage: AddToDraft = {
  id: 'i1',
  customerName: 'Carthage',
  customerReference: 'BC-12',
  total: '119.000',
  lineCount: 2,
};

describe('AddToDialog', () => {
  const close = vi.fn();
  let fixture: ComponentFixture<AddToDialog>;

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  function target(kind: AddToTarget['kind'], drafts: readonly AddToDraft[]): AddToTarget {
    return {
      kind,
      party: kind === 'purchase_order' ? 'vendor' : 'customer',
      drafts: vi.fn(async () => ({ rows: drafts, total: drafts.length })),
      customers: vi.fn(async () => [{ id: 'k2', code: 'C-9', name: 'Sousse' }]),
    };
  }

  async function open(data: AddToData): Promise<void> {
    TestBed.configureTestingModule({
      imports: [AddToDialog],
      providers: [
        provideTranslateService(),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: MAT_DIALOG_DATA, useValue: data },
        { provide: MatDialogRef, useValue: { close } },
        { provide: FormatFacade, useValue: { amount: (value: string) => `~${value}` } },
      ],
    });
    const texts = TestBed.inject(TranslateService);
    texts.setTranslation('fr', {
      list: { paginator: { range: '{{start}} – {{end}} sur {{total}}' } },
      documents: {
        add_to: {
          draft: '{{total}}',
          draft_of: '{{customer}} · {{total}}',
          draft_bare: '{{lines}}',
          draft_of_bare: '{{customer}} · {{lines}}',
          lines: '{{count}} lignes',
        },
      },
      delivery_notes: { invoice_target: { help: 'Une facture émise n’est jamais modifiée' } },
    });
    texts.use('fr');
    fixture = TestBed.createComponent(AddToDialog);
    await settled();
  }

  /** The drafts are read once the dialog opens, and again on each kind or customer: wait until a reading is shown. */
  async function settled(): Promise<void> {
    fixture.detectChanges();
    await vi.waitFor(() => {
      fixture.detectChanges();
      expect(q('add-to-none') ?? q('add-to-unreadable') ?? q('add-to-list')).not.toBeNull();
    });
  }

  beforeEach(() => close.mockReset());

  it('offers a new draft or an open one of the only kind there is, and closes on the one chosen', async () => {
    const invoices = target('invoice', [carthage]);
    await open({ ...asked, targets: [invoices], count: 2, scale: 3, customerId: null });

    expect(invoices.drafts).toHaveBeenCalledExactlyOnceWith(null, 1);
    // One kind: nothing to choose between.
    expect(q('add-to-kind-invoice')).toBeNull();
    expect(q('add-to-draft-i1')?.textContent).toContain('Carthage');
    expect(q('add-to-draft-i1')?.textContent).toContain('BC-12');
    expect(q('add-to-draft-i1')?.textContent).toContain('~119.000');

    q('add-to-draft-i1')!.click();
    expect(close).toHaveBeenCalledExactlyOnceWith({ kind: 'invoice', draftId: 'i1' });

    q('add-to-new')!.click();
    expect(close).toHaveBeenLastCalledWith({ kind: 'invoice', draftId: null });
  });

  it('reads the drafts of the kind chosen, and of the customer chosen', async () => {
    const invoices = target('invoice', [carthage]);
    const quotes = target('quote', [{ ...carthage, id: 'q1', customerName: 'Sousse' }]);
    await open({ ...asked, targets: [invoices, quotes], count: 1, scale: 3, customerId: null });

    q('add-to-kind-quote')!.querySelector('input')!.click();
    await settled();
    expect(quotes.drafts).toHaveBeenCalledWith(null, 1);
    expect(q('add-to-draft-q1')?.textContent).toContain('Sousse');
    expect(q('add-to-draft-i1')).toBeNull();

    // The customer is found through the kind shown, and only that customer's drafts are then read.
    const pick = fixture.debugElement.query(By.directive(PickField)).componentInstance as PickField;
    expect(await pick.search()('sous')).toEqual([{ id: 'k2', code: 'C-9', name: 'Sousse' }]);
    expect(quotes.customers).toHaveBeenLastCalledWith('sous');
    pick.picked.emit({ id: 'k2', code: 'C-9', name: 'Sousse' });
    await settled();
    expect(quotes.drafts).toHaveBeenLastCalledWith('k2', 1);
    expect(invoices.customers).not.toHaveBeenCalledWith('sous');

    // Clearing the customer offers every customer's drafts again.
    pick.picked.emit(null);
    await settled();
    expect(quotes.drafts).toHaveBeenLastCalledWith(null, 1);

    q('add-to-new')!.click();
    expect(close).toHaveBeenCalledExactlyOnceWith({ kind: 'quote', draftId: null });
  });

  it('shows the drafts of the last customer chosen, whichever answer comes back first', async () => {
    let slow: (drafts: AddToDrafts) => void = () => undefined;
    const invoices: AddToTarget = {
      ...target('invoice', []),
      drafts: vi.fn((customerId: string | null) =>
        customerId === null
          ? new Promise<AddToDrafts>((resolve) => (slow = resolve))
          : Promise.resolve({
              rows: [{ ...carthage, id: 'i2', customerName: 'Sousse' }],
              total: 1,
            }),
      ),
    };
    TestBed.configureTestingModule({
      imports: [AddToDialog],
      providers: [
        provideTranslateService(),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        {
          provide: MAT_DIALOG_DATA,
          useValue: { ...asked, targets: [invoices], count: 1, scale: 3, customerId: null },
        },
        { provide: MatDialogRef, useValue: { close } },
        { provide: FormatFacade, useValue: { amount: (value: string) => `~${value}` } },
      ],
    });
    fixture = TestBed.createComponent(AddToDialog);
    fixture.detectChanges();
    const pick = fixture.debugElement.query(By.directive(PickField)).componentInstance as PickField;
    pick.picked.emit({ id: 'k2', code: 'C-9', name: 'Sousse' });
    await settled();
    expect(q('add-to-draft-i2')).not.toBeNull();

    // Every customer's drafts were asked first and answer last: what they say is no longer what was asked.
    expect(invoices.drafts).toHaveBeenCalledTimes(2);
    slow({ rows: [carthage], total: 1 });
    await new Promise((resolve) => setTimeout(resolve, 0));
    fixture.detectChanges();
    expect(q('add-to-draft-i1')).toBeNull();
    expect(q('add-to-draft-i2')).not.toBeNull();
  });

  it('offers the drafts of the customer the screen knows, with no customer to pick', async () => {
    const notes = target('delivery_note', [carthage]);
    await open({
      targets: [notes],
      count: 1,
      scale: 3,
      customerId: 'k1',
      subject: ['BL-2026-00001', 'Carthage'],
      title: 'delivery_notes.invoice_target.title',
      help: 'delivery_notes.invoice_target.help',
    });
    expect(notes.drafts).toHaveBeenCalledExactlyOnceWith('k1', 1);
    expect(q('add-to-customer')).toBeNull();
    // Every row is that customer's: it is not named again on each.
    expect(q('add-to-draft-i1')?.textContent).not.toContain('Carthage');
    expect(q('add-to-draft-i1')?.textContent).toContain('~119.000');
    expect(q('add-to-title')?.textContent).toContain('delivery_notes.invoice_target.title');
    expect(q('dialog-subject')?.textContent).toContain('BL-2026-00001');
    expect(fixture.nativeElement.textContent).toContain('Une facture émise n’est jamais modifiée');
  });

  it('finds an order to a vendor by its vendor, never by the customer the screen knows', async () => {
    const invoices = target('invoice', [carthage]);
    const orders = target('purchase_order', [
      { id: 'o1', customerName: 'Sotumag', customerReference: null, total: null, lineCount: 3 },
    ]);
    await open({ ...asked, targets: [invoices, orders], count: 1, scale: 3, customerId: 'k1' });
    expect(invoices.drafts).toHaveBeenCalledExactlyOnceWith('k1', 1);
    expect(q('add-to-customer')).toBeNull();

    q('add-to-kind-purchase_order')!.querySelector('input')!.click();
    await settled();
    expect(orders.drafts).toHaveBeenCalledExactlyOnceWith(null, 1);
    expect(q('add-to-customer')).toBeNull();
    expect(
      q('add-to-vendor')
        ?.closest('mat-form-field')
        ?.querySelector('mat-label')
        ?.textContent?.trim(),
    ).toBe('documents.add_to.vendor');
    // A draft priced by nobody yet comes to no total: its row says its vendor and its lines alone.
    expect(q('add-to-draft-o1')?.textContent?.trim()).toBe('Sotumag · 3 lignes');

    const pick = fixture.debugElement.query(By.directive(PickField)).componentInstance as PickField;
    pick.picked.emit({ id: 'v2', code: 'FRN-2', name: 'Sotumag' });
    await settled();
    expect(orders.drafts).toHaveBeenLastCalledWith('v2', 1);

    // Back on the invoices, the vendor picked names no customer: the screen's customer binds them again.
    q('add-to-kind-invoice')!.querySelector('input')!.click();
    await settled();
    expect(invoices.drafts).toHaveBeenLastCalledWith('k1', 1);
    expect(q('add-to-customer')).toBeNull();
  });

  it('says how many open drafts there are when it shows only some, and shows the others on asking', async () => {
    const all = Array.from({ length: 25 }, (_, at) => ({ ...carthage, id: `d${at}` }));
    const invoices: AddToTarget = {
      ...target('invoice', []),
      // A draft made meanwhile moves one row onto the next page: it is not listed twice.
      drafts: vi.fn(async (_: string | null, page: number) => ({
        rows: page === 1 ? all.slice(0, 20) : all.slice(19),
        total: 25,
      })),
    };
    await open({ ...asked, targets: [invoices], count: 1, scale: 3, customerId: 'k1' });
    const listed = () => q('add-to-list')!.querySelectorAll('li').length;
    expect(listed()).toBe(20);
    expect(q('add-to-shown')?.textContent).toContain('1 – 20 sur 25');

    q('add-to-more')!.click();
    await fixture.whenStable();
    fixture.detectChanges();

    expect(invoices.drafts).toHaveBeenLastCalledWith('k1', 2);
    expect(listed()).toBe(25);
    expect(q('add-to-shown')).toBeNull();
    expect(q('add-to-more')).toBeNull();
  });

  it('keeps the drafts shown when the others could not be read, says so, and asks again', async () => {
    const invoices: AddToTarget = {
      ...target('invoice', []),
      drafts: vi
        .fn(async () => ({ rows: [{ ...carthage, id: 'i2' }], total: 2 }))
        .mockResolvedValueOnce({ rows: [carthage], total: 2 })
        .mockRejectedValueOnce(new HttpErrorResponse({ status: 500 })),
    };
    await open({ ...asked, targets: [invoices], count: 1, scale: 3, customerId: 'k1' });

    q('add-to-more')!.click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('add-to-unreadable')?.textContent).toContain('feedback.unknown_refusal');
    expect(q('add-to-draft-i1')).not.toBeNull();

    q('add-to-retry')!.click();
    await fixture.whenStable();
    fixture.detectChanges();
    expect(q('add-to-unreadable')).toBeNull();
    expect(q('add-to-draft-i1'), 'the next page is asked again, not the first').not.toBeNull();
    expect(q('add-to-draft-i2')).not.toBeNull();
  });

  it('says when there is no open draft, and when the drafts could not be read', async () => {
    await open({
      ...asked,
      targets: [target('delivery_note', [])],
      count: 1,
      scale: 3,
      customerId: null,
    });
    expect(q('add-to-none')).not.toBeNull();
    expect(q('add-to-unreadable')).toBeNull();

    TestBed.resetTestingModule();
    const failing: AddToTarget = {
      ...target('invoice', []),
      drafts: vi.fn(async () => Promise.reject(new HttpErrorResponse({ status: 0 }))),
    };
    await open({ ...asked, targets: [failing], count: 1, scale: 3, customerId: null });
    expect(q('add-to-unreadable')).not.toBeNull();
    expect(q('add-to-none')).toBeNull();
    // A new draft needs nothing read.
    q('add-to-new')!.click();
    expect(close).toHaveBeenLastCalledWith({ kind: 'invoice', draftId: null });
  });

  it('reads the drafts again from the line saying they could not be read', async () => {
    const recovering: AddToTarget = {
      ...target('invoice', []),
      drafts: vi
        .fn()
        .mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }))
        .mockResolvedValue({ rows: [], total: 0 }),
    };
    await open({ ...asked, targets: [recovering], count: 1, scale: 3, customerId: null });

    q('add-to-retry')!.click();
    await settled();

    expect(q('add-to-unreadable')).toBeNull();
    expect(q('add-to-none')).not.toBeNull();
  });

  it('closes on nothing chosen', async () => {
    await open({
      ...asked,
      targets: [target('invoice', [])],
      count: 1,
      scale: 3,
      customerId: null,
    });
    q('add-to-close')!.click();
    expect(close).toHaveBeenCalledExactlyOnceWith(null);
  });
});
