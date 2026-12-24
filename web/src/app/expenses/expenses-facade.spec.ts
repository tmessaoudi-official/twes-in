// SPDX-License-Identifier: AGPL-3.0-or-later

import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { saidAlready } from '../shared/errors/said-already';
import { ExpensesApi, ExpensesRefused } from './expenses-api';
import { ExpensesFacade } from './expenses-facade';
import type { ExpenseAttachment, ExpenseInput, ExpenseOptions, ExpenseRow } from './expenses-types';

const input: ExpenseInput = {
  date: '2026-09-10',
  reference: null,
  description: 'Gasoil',
  vendorId: null,
  payee: null,
  categoryId: 'k1',
  lines: [{ amountNet: '100.000', taxComponentIds: [] }],
  documentTaxComponentIds: [],
  printedTaxes: [],
  notes: null,
};
const draft: ExpenseRow = {
  ...input,
  id: 'e1',
  version: 1,
  status: 'draft',
  vendorName: null,
  categoryName: 'Carburant',
  taxes: [],
  amountNet: '100.000',
  taxAmount: '0.000',
  fixedAmount: '0.000',
  amountGross: '100.000',
  currency: 'TND',
  dueDate: null,
  late: false,
  paymentMethod: null,
  paidOn: null,
  withholdingRate: null,
  withholdingAmount: null,
  withholdingOperationCode: null,
  amountPaid: '0.000',
  suggestedWithholdingRate: null,
  attachmentCount: 0,
  amountToCheck: false,
};
const receipt: ExpenseAttachment = {
  id: 'a1',
  name: 'recu.pdf',
  mime: 'application/pdf',
  size: 1200,
  createdAt: '2026-09-15T08:00:00+00:00',
};
const options: ExpenseOptions = {
  currency: 'TND',
  currencyScale: 3,
  categories: [],
  taxes: [],
  charges: [],
  paymentMethods: ['transfer'],
  withholdingOperationCodes: [],
  withholdings: [],
};

describe('ExpensesFacade', () => {
  const api = {
    options: vi.fn(),
    expenses: vi.fn(),
    expense: vi.fn(),
    createExpense: vi.fn(),
    reviseExpense: vi.fn(),
    recordExpense: vi.fn(),
    payExpense: vi.fn(),
    attachments: vi.fn(),
    attach: vi.fn(),
    detach: vi.fn(),
    restoreAttachment: vi.fn(),
    attachmentUrl: vi.fn(),
    categories: vi.fn(),
    createCategory: vi.fn(),
    reviseCategory: vi.fn(),
    statusCounts: vi.fn(),
    summary: vi.fn(),
  };
  let facade: ExpensesFacade;

  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset());
    TestBed.configureTestingModule({ providers: [{ provide: ExpensesApi, useValue: api }] });
    facade = TestBed.inject(ExpensesFacade);
  });

  const search = {
    page: 1,
    itemsPerPage: 25,
    q: '',
    status: [],
    paymentMethods: [],
    withheld: null,
    vendorIds: [],
    categoryIds: [],
    intervals: {},
    order: null,
  } as const;

  it('reads one page of expenses, with how many the search found in all', async () => {
    api.expenses.mockResolvedValue({ rows: [draft], total: 42 });

    await facade.loadPage('c1', search);

    expect(api.expenses).toHaveBeenCalledWith('c1', search);
    expect(facade.expenses()).toEqual([draft]);
    expect(facade.total()).toBe(42);
  });

  it('keeps the home summary of the company, and says nothing of it when it cannot be read', async () => {
    const summary = {
      currency: 'TND',
      currencyScale: 3,
      today: '2026-09-21',
      month: '150.000',
      lastMonth: '70.000',
    };
    api.summary
      .mockResolvedValueOnce(summary)
      .mockRejectedValueOnce(new HttpErrorResponse({ status: 0 }));

    expect(await facade.loadSummary('c1')).toBeNull();
    expect(facade.summary()).toEqual(summary);

    expect(await facade.loadSummary('c1')).toBe('network');
    expect(facade.summary()).toEqual(summary);
  });

  it('shows the chips’ counts of the latest search, whatever order the answers come back in', async () => {
    const counts = (all: number) => ({
      all,
      statuses: { draft: all, recorded: 0, paid: 0, late: 0 },
    });
    let answerStale: (value: ReturnType<typeof counts>) => void = () => undefined;
    api.statusCounts
      .mockReturnValueOnce(new Promise((resolve) => (answerStale = resolve)))
      .mockResolvedValueOnce(counts(4));

    const stale = facade.loadStatusCounts('c1', search);
    const latest = facade.loadStatusCounts('c1', { ...search, q: 'gasoil' });
    await latest;
    answerStale(counts(40));
    await stale;

    expect(facade.statusCounts()?.all).toBe(4);
  });

  it('shows the answer to the latest search, whatever order the answers come back in', async () => {
    // Typing sends one search per keystroke; an earlier answer arriving late must not replace a later one.
    let settleFirst = (): void => {
      throw new Error('the first search was answered before it was sent');
    };
    api.expenses
      .mockReturnValueOnce(
        new Promise((resolve) => {
          settleFirst = () => resolve({ rows: [draft], total: 1 });
        }),
      )
      .mockResolvedValueOnce({ rows: [], total: 0 });

    const stale = facade.loadPage('c1', { ...search, q: 'gas' });
    const latest = facade.loadPage('c1', { ...search, q: 'gasoil' });
    await latest;
    settleFirst();
    await stale;

    expect(facade.expenses()).toEqual([]);
    expect(facade.total()).toBe(0);
  });

  it('reads only the options for a new expense, and the expense with its files for an existing one', async () => {
    api.options.mockResolvedValue(options);
    api.expense.mockResolvedValue(draft);
    api.attachments.mockResolvedValue([receipt]);

    await facade.loadExpense('c1', null);
    expect(api.expense).not.toHaveBeenCalled();
    expect([facade.options(), facade.expense(), facade.attachments()]).toEqual([options, null, []]);

    await facade.loadExpense('c1', 'e1');
    expect([facade.expense(), facade.attachments()]).toEqual([draft, [receipt]]);
    expect(facade.error()).toBeNull();
  });

  it('keeps what the API refused of a file for the zone to say, says nothing around it, and lets it go', async () => {
    const refusal = { field: 'file', reason: 'file_empty', params: {} };
    api.attach.mockRejectedValueOnce(new ExpensesRefused('file_refused', [refusal]));

    expect(await facade.attach('c1', 'e1', new File([''], 'vide.pdf'))).toBe(false);
    expect([facade.fileRefusal(), facade.error()]).toEqual([refusal, null]);

    // Read again quietly, as on another person's save: the file is still not kept, and still said so.
    api.options.mockResolvedValue(options);
    api.attachments.mockResolvedValue([]);
    api.expense.mockResolvedValue(draft);
    await facade.loadExpense('c1', 'e1');
    expect(facade.fileRefusal()).toEqual(refusal);

    api.attach.mockResolvedValue(receipt);
    api.attachments.mockResolvedValue([receipt]);
    await facade.attach('c1', 'e1', new File(['%PDF'], 'recu.pdf'));
    expect(facade.fileRefusal()).toBeNull();
  });

  it('reads the files and the count again after a file is attached or removed', async () => {
    api.attach.mockResolvedValue(receipt);
    api.attachments.mockResolvedValue([receipt]);
    api.expense.mockResolvedValue({ ...draft, attachmentCount: 1 });
    const file = new File(['%PDF'], 'recu.pdf');

    expect(await facade.attach('c1', 'e1', file)).toBe(true);
    expect(api.attach).toHaveBeenCalledWith('c1', 'e1', file);
    expect(facade.attachments()).toEqual([receipt]);
    expect(facade.expense()?.attachmentCount).toBe(1);

    api.detach.mockRejectedValue(new ExpensesRefused('conflict'));
    expect(await facade.detach('c1', 'e1', 'a1')).toBe(false);
    expect(facade.error()).toBe('conflict');
    expect(facade.busy()).toBe(false);
  });

  it('puts a file back, reading the expense again only while it is still the one open', async () => {
    api.expense.mockResolvedValue(draft);
    api.attachments.mockResolvedValue([receipt]);
    api.options.mockResolvedValue(options);
    await facade.loadExpense('c1', 'e1');
    api.expense.mockClear();
    api.attachments.mockClear();
    api.restoreAttachment.mockResolvedValue(undefined);

    expect(await facade.restoreAttachment('c1', 'e1', 'a1')).toBeNull();
    expect(api.restoreAttachment).toHaveBeenCalledWith('c1', 'e1', 'a1');
    expect(api.attachments).toHaveBeenCalledWith('c1', 'e1');

    // The toast outlived its page: another expense is open now, and it keeps what it shows.
    api.attachments.mockClear();
    expect(await facade.restoreAttachment('c1', 'e7', 'a9')).toBeNull();
    expect(api.attachments).not.toHaveBeenCalled();
    expect([facade.expense(), facade.attachments()]).toEqual([draft, [receipt]]);

    // A refusal is the toast's to say, never written on the page open now.
    api.restoreAttachment.mockRejectedValue(new ExpensesRefused('files_full'));
    expect(await facade.restoreAttachment('c1', 'e1', 'a1')).toEqual(
      new ExpensesRefused('files_full'),
    );
    expect(facade.error()).toBeNull();

    // A refusal of the expense's state comes back with the reason it names, for the toast to say.
    const state = new ExpensesRefused('conflict', [
      { field: '', reason: 'expense_not_draft_changed', params: {} },
    ]);
    api.restoreAttachment.mockRejectedValue(state);
    expect(await facade.restoreAttachment('c1', 'e1', 'a1')).toBe(state);

    // No answer at all reads as the network's.
    api.restoreAttachment.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    expect(await facade.restoreAttachment('c1', 'e1', 'a1')).toEqual(
      new ExpensesRefused('network'),
    );

    // Whatever it came from stays readable, so a failure an interceptor said is not said again.
    api.restoreAttachment.mockRejectedValue(
      new HttpErrorResponse({ status: 403, error: { error: 'demo_refused' } }),
    );
    expect(saidAlready(await facade.restoreAttachment('c1', 'e1', 'a1'))).toBe(true);
  });

  it('puts a file back without reading its expense again for a page that was left', async () => {
    api.options.mockResolvedValue({});
    api.expense.mockResolvedValue(draft);
    api.attachments.mockResolvedValue([receipt]);
    await facade.loadExpense('c1', 'e1');
    facade.leaveExpense();
    api.attachments.mockClear().mockRejectedValue(new ExpensesRefused('network'));
    api.restoreAttachment.mockResolvedValue(undefined);

    expect(await facade.restoreAttachment('c1', 'e1', 'a1')).toBeNull();
    expect(api.attachments).not.toHaveBeenCalled();
    expect(facade.error()).toBeNull();
  });

  it('keeps the expense the API answered after each step, and the reason when it refused', async () => {
    api.recordExpense.mockResolvedValue({ ...draft, status: 'recorded' });
    expect((await facade.recordExpense('c1', 'e1'))?.status).toBe('recorded');
    expect(facade.expense()?.status).toBe('recorded');

    api.payExpense.mockRejectedValue(new ExpensesRefused('invalid'));
    expect(
      await facade.payExpense('c1', 'e1', {
        paymentMethod: 'cash',
        paidOn: '2026-09-01',
        withholdingRate: '0',
      }),
    ).toBeNull();
    expect(facade.error()).toBe('invalid');
    expect(facade.expense()?.status).toBe('recorded');

    api.createExpense.mockRejectedValue(new HttpErrorResponse({ status: 0 }));
    expect(await facade.createExpense('c1', input)).toBeNull();
    expect(facade.error()).toBe('network');
  });

  it('keeps the fields a save or a recording was refused on until the next one', async () => {
    const line = { field: 'lines[0].amountNet', reason: 'invalid_amount', params: { decimals: 3 } };
    api.createExpense.mockRejectedValueOnce(new ExpensesRefused('invalid', [line]));
    expect(await facade.createExpense('c1', input)).toBeNull();
    expect(facade.refusals()).toEqual([line]);

    api.recordExpense.mockResolvedValueOnce({ ...draft, status: 'recorded' });
    await facade.recordExpense('c1', 'e1');
    expect(facade.refusals()).toEqual([]);
  });

  // The list's category filter offers what the options hold: read once a session, a category just made was not found.
  it('reads the options again each time a screen asks, those held staying meanwhile and after a failure', async () => {
    api.options.mockResolvedValueOnce(options);
    await facade.loadOptions('c1');
    const rent = { id: 'k9', name: 'Loyer', parentId: null };
    api.options.mockResolvedValueOnce({ ...options, categories: [rent] });

    const again = facade.loadOptions('c1');
    expect(facade.options()).toEqual(options);
    await again;
    expect(facade.options()?.categories).toEqual([rent]);

    api.options.mockRejectedValueOnce(new ExpensesRefused('network'));
    await facade.loadOptions('c1');
    expect(facade.options()?.categories).toEqual([rent]);
  });

  it('reads the categories again after a change', async () => {
    api.createCategory.mockResolvedValue({
      id: 'k1',
      name: 'Carburant',
      parentId: null,
      isActive: true,
    });
    api.categories.mockResolvedValue([
      { id: 'k1', name: 'Carburant', parentId: null, isActive: true },
    ]);
    expect(
      await facade.createCategory('c1', { name: 'Carburant', parentId: null, isActive: true }),
    ).toBe(true);
    expect(facade.categories().map((category) => category.name)).toEqual(['Carburant']);
  });
});
