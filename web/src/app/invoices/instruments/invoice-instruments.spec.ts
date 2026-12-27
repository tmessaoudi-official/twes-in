// SPDX-License-Identifier: AGPL-3.0-or-later

import { UnsavedChanges } from '../../shared/form/unsaved-changes';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { MATERIAL_ANIMATIONS } from '@angular/material/core';
import {
  provideTranslateLoader,
  provideTranslateService,
  TranslateLoader,
} from '@ngx-translate/core';
import { of } from 'rxjs';
import { AuthFacade } from '../../auth/auth-facade';
import { FormatFacade } from '../../shared/i18n/format-facade';
import { LiveChanges } from '../../shared/realtime/live-changes';
import { RecordDeletes } from '../../shared/records/record-deletes';
import { Session } from '../../shared/session/session';
import { BrowserStorageSettings } from '../../shared/settings/browser-storage-settings';
import {
  PageMemoryStorage,
  SETTINGS_STORAGE,
  SettingsFacade,
} from '../../shared/settings/settings-facade';
import { effectToasts, provideQuietFeedback, successToasts } from '../../shared/testing/feedback';
import { InvoiceInstruments } from './invoice-instruments';
import { InstrumentsApi } from './instruments-api';
import { InvoicesRefused } from '../invoices-api';
import type { InstrumentRow } from './instruments-types';

class StaticLoader implements TranslateLoader {
  getTranslation() {
    return of({
      import: { rejections: { instrument_not_held: 'Seul un chèque en portefeuille se remet.' } },
    });
  }
}

const held: InstrumentRow = {
  id: 'i1',
  kind: 'check',
  amount: '500.000',
  dueOn: '2026-11-15',
  bank: 'BT',
  number: 'CHQ-77',
  status: 'held',
  settledOn: null,
  paymentId: null,
};
const deposited: InstrumentRow = { ...held, id: 'i2', kind: 'draft', status: 'deposited' };
const cashed: InstrumentRow = {
  ...held,
  id: 'i3',
  status: 'cashed',
  settledOn: '2026-10-01',
  paymentId: 'p1',
};

describe('InvoiceInstruments', () => {
  let fixture: ComponentFixture<InvoiceInstruments>;
  let rows: InstrumentRow[];
  const api = {
    list: vi.fn(async () => rows),
    receive: vi.fn(),
    advance: vi.fn(),
  };
  const deletes = { remove: vi.fn() };
  const live = { reloadOn: vi.fn(), onReconnected: vi.fn() };
  const changes: unknown[] = [];

  const q = (testId: string): HTMLElement | null =>
    fixture.nativeElement.querySelector(`[data-testid="${testId}"]`);

  async function settle(): Promise<void> {
    fixture.detectChanges();
    await fixture.whenStable();
    // The facade's reads and writes are promises of its own: let them finish before what they changed is looked at.
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();
  }

  async function show(
    shown: InstrumentRow[],
    options: { mayPay?: boolean; mayRemove?: boolean; amountDue?: string } = {},
  ): Promise<void> {
    rows = shown;
    fixture.componentRef.setInput('mayPay', options.mayPay ?? true);
    fixture.componentRef.setInput('mayRemove', options.mayRemove ?? true);
    fixture.componentRef.setInput('amountDue', options.amountDue ?? '1178.100');
    await settle();
  }

  beforeEach(async () => {
    rows = [];
    changes.length = 0;
    api.list.mockClear();
    api.receive.mockReset().mockResolvedValue(held);
    api.advance.mockReset().mockResolvedValue(held);
    deletes.remove.mockReset().mockResolvedValue(true);
    live.reloadOn.mockReset();
    TestBed.configureTestingModule({
      imports: [InvoiceInstruments],
      providers: [
        ...provideQuietFeedback(),
        provideTranslateService({
          lang: 'fr',
          fallbackLang: 'fr',
          loader: provideTranslateLoader(() => new StaticLoader()),
        }),
        { provide: MATERIAL_ANIMATIONS, useValue: { animationsDisabled: true } },
        { provide: InstrumentsApi, useValue: api },
        { provide: RecordDeletes, useValue: deletes },
        { provide: LiveChanges, useValue: live },
        { provide: AuthFacade, useValue: { me: () => null } },
        { provide: Session, useExisting: AuthFacade },
        { provide: SettingsFacade, useClass: BrowserStorageSettings },
        { provide: SETTINGS_STORAGE, useValue: new PageMemoryStorage() },
      ],
    });
    fixture = TestBed.createComponent(InvoiceInstruments);
    fixture.componentRef.setInput('companyId', 'c1');
    fixture.componentRef.setInput('invoiceId', 'f1');
    fixture.componentRef.setInput('scale', 3);
    fixture.componentRef.setInput('today', '2026-10-04');
    fixture.componentInstance.changed.subscribe(() => changes.push(true));
  });

  it("reads the invoice's instruments when it opens, and says when it has none", async () => {
    await show([]);
    expect(api.list).toHaveBeenCalledWith('c1', 'f1');
    expect(q('invoice-instruments-none')).not.toBeNull();

    api.list.mockClear();
    rows = [held];
    fixture.componentRef.setInput('invoiceId', 'f2');
    await settle();
    expect(api.list).toHaveBeenCalledWith('c1', 'f2');
    expect(q('instrument-i1')).not.toBeNull();
  });

  // What the open ones promise is not known before they are read: the whole amount due was offered for a second cheque.
  it('says there is none, and offers to receive one, only once they were read', async () => {
    api.list.mockRejectedValueOnce(new InvoicesRefused('network'));
    await show([]);
    expect(q('instrument-error')).not.toBeNull();
    expect(q('invoice-instruments-none')).toBeNull();
    expect(q('instrument-receive')).toBeNull();

    q('instrument-retry')!.click();
    await settle();
    expect(q('invoice-instruments-none')).not.toBeNull();
    expect(q('instrument-receive')).not.toBeNull();
  });

  it('offers a held one every step, a deposited one all but the deposit and the deletion, a settled one none', async () => {
    await show([held, deposited, cashed]);

    expect(
      ['deposit', 'cash', 'unpaid', 'delete'].map((step) => q(`instrument-i1-${step}`) !== null),
    ).toEqual([true, true, true, true]);
    expect(
      ['deposit', 'cash', 'unpaid', 'delete'].map((step) => q(`instrument-i2-${step}`) !== null),
    ).toEqual([false, true, true, false]);
    expect(
      ['deposit', 'cash', 'unpaid', 'delete'].map((step) => q(`instrument-i3-${step}`) !== null),
    ).toEqual([false, false, false, false]);
  });

  it('offers no step and no way to receive to a member who may not record payments', async () => {
    await show([held], { mayPay: false });

    expect(q('instrument-i1-cash')).toBeNull();
    expect(q('instrument-receive')).toBeNull();
  });

  it('offers no delete to a member who may record payments but not remove them', async () => {
    await show([held], { mayRemove: false });

    expect(q('instrument-i1-cash')).not.toBeNull();
    expect(q('instrument-i1-delete')).toBeNull();
  });

  // Audit 2026-10-06, C-8: every step on a cheque or traite asks through the shared confirmation, which says it cannot
  // be taken back, « Remettre à l'encaissement » included; the toast after it says the same word.
  const dialog = (testId: string) => {
    const all = document.querySelectorAll(`[data-testid="${testId}"]`);
    return all[all.length - 1] as HTMLElement | undefined;
  };
  async function answer(testId: 'confirm-run' | 'confirm-keep'): Promise<void> {
    await vi.waitFor(() => expect(dialog(testId)).toBeDefined());
    dialog(testId)!.click();
    await settle();
  }

  it('asks before depositing, says it cannot be taken back, and deposits only once confirmed', async () => {
    await show([held]);

    q('instrument-i1-deposit')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(dialog('confirm-kind')?.getAttribute('data-kind')).toBe('definitif'),
    );
    // One of several cheques on the invoice: the question says which.
    expect(dialog('dialog-subject')?.textContent).toContain('CHQ-77');
    await answer('confirm-keep');
    expect(api.advance).not.toHaveBeenCalled();

    q('instrument-i1-deposit')!.click();
    await settle();
    await answer('confirm-run');
    await vi.waitFor(() =>
      expect(api.advance).toHaveBeenLastCalledWith('c1', 'f1', 'i1', 'deposit'),
    );
    expect(changes).toEqual([]);
    expect(effectToasts()).toEqual(['invoices.instruments.done.deposit:definitif']);
  });

  it('says a step the instrument’s state refuses in its reason’s words, and never for a later step', async () => {
    await show([held]);
    api.advance.mockRejectedValueOnce(
      new InvoicesRefused('conflict', [{ field: '', reason: 'instrument_not_held', params: {} }]),
    );

    api.list.mockClear();
    api.list.mockResolvedValueOnce([{ ...held, status: 'unpaid' }]);
    q('instrument-i1-deposit')!.click();
    await settle();
    await answer('confirm-run');

    await vi.waitFor(() =>
      expect(q('instrument-error')?.textContent?.trim()).toBe(
        'Seul un chèque en portefeuille se remet.',
      ),
    );
    await settle();
    expect(q('instrument-i1-deposit'), 'shown as it is now').toBeNull();
    api.list.mockResolvedValueOnce([held]);
    await live.reloadOn.mock.calls[0]![1]();
    await settle();
    api.receive.mockRejectedValueOnce(new InvoicesRefused('invalid'));
    q('instrument-receive')!.click();
    await settle();
    q('instrument-save')!.click();
    await settle();
    await vi.waitFor(() =>
      expect(q('instrument-error')?.textContent?.trim()).toBe('invoices.errors.invalid'),
    );
    api.advance.mockRejectedValueOnce(new InvoicesRefused('conflict'));
    q('instrument-i1-cash')!.click();
    await settle();
    await answer('confirm-run');
    await vi.waitFor(() =>
      expect(q('instrument-error')?.textContent?.trim()).toBe('invoices.errors.conflict'),
    );
  });

  it('cashes only once confirmed, which tells the page the invoice changed', async () => {
    await show([held]);

    q('instrument-i1-cash')!.click();
    await settle();
    await answer('confirm-run');
    await vi.waitFor(() => expect(api.advance).toHaveBeenLastCalledWith('c1', 'f1', 'i1', 'cash'));
    expect(changes).toEqual([true]);
    expect(effectToasts()).toEqual(['invoices.instruments.done.cash:definitif']);
  });

  it('tells the page the invoice changed when one is found cashed already', async () => {
    await show([held]);
    api.advance.mockRejectedValueOnce(
      new InvoicesRefused('conflict', [{ field: '', reason: 'instrument_settled', params: {} }]),
    );

    q('instrument-i1-cash')!.click();
    await settle();
    await answer('confirm-run');

    await vi.waitFor(() => expect(changes).toEqual([true]));
    expect(effectToasts()).toEqual([]);
  });

  it('marks unpaid only once confirmed, and deletes a held one without asking, as a record is', async () => {
    await show([held]);

    q('instrument-i1-unpaid')!.click();
    await settle();
    await answer('confirm-keep');
    expect(api.advance).not.toHaveBeenCalled();

    // Undone from its toast or « Récemment supprimés » within the day: nothing to confirm, named by its number.
    api.list.mockClear();
    q('instrument-i1-delete')!.click();
    await settle();
    expect(document.body.querySelector('[data-testid="confirm-run"]')).toBeNull();
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'payment_instrument', [
      { id: 'i1', label: 'CHQ-77 BT' },
    ]);
    expect(api.list).toHaveBeenCalledWith('c1', 'f1');
    expect(changes).toEqual([]);
  });

  it('names one with no number nor bank by its amount, written as the screen writes it', async () => {
    await show([{ ...held, number: null, bank: null, amount: '1250.000' }]);
    q('instrument-i1-delete')!.click();
    await settle();

    const written = TestBed.inject(FormatFacade).amount('1250.000', 3);
    expect(written).not.toBe('1250.000');
    expect(deletes.remove).toHaveBeenCalledWith('c1', 'payment_instrument', [
      { id: 'i1', label: written },
    ]);
  });

  it('reads its instruments again when one is deleted or put back, here or elsewhere', async () => {
    await show([held]);
    const [kinds, reload] = live.reloadOn.mock.calls[0]!;
    expect(kinds).toEqual(expect.arrayContaining(['payment_instrument', 'invoice']));
    api.list.mockClear();
    await reload();
    expect(api.list).toHaveBeenCalledWith('c1', 'f1');
  });

  it('starts a new one for what the open ones leave free, and sends what was typed', async () => {
    await show([held]);

    q('instrument-receive')!.click();
    await settle();
    const amount = q('field-amount') as HTMLInputElement;
    expect(amount.value).toBe('678,100');
    amount.value = '';
    amount.dispatchEvent(new Event('input'));
    q('instrument-save')!.click();
    await settle();
    expect(api.receive).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(amount);
    amount.value = '600';
    amount.dispatchEvent(new Event('input'));
    (q('field-number') as HTMLInputElement).value = 'CHQ-78';
    (q('field-number') as HTMLInputElement).dispatchEvent(new Event('input'));
    // An instrument typed and not received holds the page until it is.
    expect(TestBed.inject(UnsavedChanges).count()).toBe(2);
    q('instrument-save')!.click();
    await settle();
    expect(TestBed.inject(UnsavedChanges).count()).toBe(0);

    expect(api.receive).toHaveBeenCalledWith('c1', 'f1', {
      kind: 'check',
      amount: '600',
      dueOn: '2026-10-04',
      bank: null,
      number: 'CHQ-78',
    });
    expect(successToasts()).toContain('invoices.instruments.done.received');
    expect(q('instrument-save')).toBeNull();
  });

  // Audit 2026-10-06, E-8: what is left free is counted exactly, at the currency's decimals, never through a float.
  it('counts what is left free exactly and at the currency’s decimals', async () => {
    fixture.componentRef.setInput('scale', 2);
    await show(
      [
        { ...held, id: 'a', amount: '0.10' },
        { ...held, id: 'b', amount: '0.20' },
      ],
      { amountDue: '0.31' },
    );

    q('instrument-receive')!.click();
    await settle();
    expect((q('field-amount') as HTMLInputElement).value).toBe('0,01');
  });

  it('offers no new one once the open ones cover everything due', async () => {
    await show([{ ...held, amount: '1178.100' }]);

    expect(q('instrument-receive')).toBeNull();
  });

  it('keeps the form open and says why when the API refuses', async () => {
    await show([], { amountDue: '100.000' });
    q('instrument-receive')!.click();
    await settle();
    api.receive.mockRejectedValue(new InvoicesRefused('invalid'));
    q('instrument-save')!.click();
    await settle();

    expect(q('instrument-save')).not.toBeNull();
    expect(q('instrument-error')).not.toBeNull();
    // A refused save is not undone by reading again.
    expect(q('instrument-retry')).toBeNull();
  });

  it('says the instruments could not be read, and reads them again on « Réessayer »', async () => {
    api.list.mockRejectedValueOnce(new InvoicesRefused('network'));
    await show([]);
    expect(q('instrument-error')).not.toBeNull();
    const before = api.list.mock.calls.length;

    q('instrument-retry')!.click();
    await settle();

    expect(api.list).toHaveBeenCalledTimes(before + 1);
    expect(q('instrument-error')).toBeNull();
  });

  it('says a refusal naming its fields under them, what none takes on the form’s own line, and nothing else', async () => {
    await show([], { amountDue: '100.000' });
    q('instrument-receive')!.click();
    await settle();
    api.receive.mockRejectedValue(
      new InvoicesRefused('invalid', [
        { field: 'amount', reason: 'above_uncovered', params: { amount: '100.000' } },
        { field: 'invoice', reason: 'lines_required', params: {} },
      ]),
    );
    q('instrument-save')!.click();
    await settle();

    expect(q('instrument-save')).not.toBeNull();
    expect(q('field-error-amount')).not.toBeNull();
    expect(q('instrument-refused')).not.toBeNull();
    expect(q('instrument-error')).toBeNull();
    expect(successToasts()).not.toContain('invoices.instruments.done.received');
  });
});
