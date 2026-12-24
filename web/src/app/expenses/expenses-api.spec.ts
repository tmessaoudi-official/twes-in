// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ImportJobs } from '../shared/import/import-jobs';
import { TextsParts } from '../shared/i18n/texts-part';
import { ExpensesApi, ExpensesRefused } from './expenses-api';
import type { ExpenseInput, ExpenseSearch } from './expenses-types';

const fuel: ExpenseInput = {
  date: '2026-09-10',
  reference: 'F-2026-118',
  description: 'Gasoil',
  vendorId: 'v1',
  payee: null,
  categoryId: 'k1',
  lines: [{ amountNet: '100.000', taxComponentIds: ['t1'] }],
  documentTaxComponentIds: [],
  printedTaxes: [],
  notes: null,
};

describe('ExpensesApi', () => {
  let api: ExpensesApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: { open: vi.fn(() => Promise.resolve()) } },
        // The job a made file waits on is the waiter's own spec; here it has ended by the time it is asked.
        { provide: ImportJobs, useValue: { until: vi.fn(() => Promise.resolve({})) } },
      ],
    });
    api = TestBed.inject(ExpensesApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads an expense with the figures the API worked out, and no value where it has none', async () => {
    const pending = api.expense('c1', 'e 1');
    http.expectOne('/api/companies/c1/expenses/e%201').flush({
      id: 'e 1',
      version: 4,
      status: 'recorded',
      date: '2026-09-10',
      description: 'Gasoil',
      lines: [{ amountNet: '100.000', taxComponentIds: ['t1'], taxCodes: ['TVA19'] }],
      taxes: [
        {
          code: 'TVA19',
          kind: 'percentage_line',
          rate: '19.000',
          base: '100.000',
          workedOut: '19.000',
          amount: '19.000',
        },
      ],
      amountNet: '100.000',
      taxAmount: '19.000',
      fixedAmount: '0.000',
      amountGross: '119.000',
      currency: 'TND',
      attachmentCount: 2,
    });

    expect(await pending).toEqual({
      id: 'e 1',
      version: 4,
      status: 'recorded',
      date: '2026-09-10',
      reference: null,
      description: 'Gasoil',
      vendorId: null,
      vendorName: null,
      payee: null,
      categoryId: null,
      categoryName: null,
      lines: [{ amountNet: '100.000', taxComponentIds: ['t1'], taxCodes: ['TVA19'] }],
      documentTaxComponentIds: [],
      printedTaxes: [],
      taxes: [
        {
          code: 'TVA19',
          kind: 'percentage_line',
          rate: '19.000',
          base: '100.000',
          workedOut: '19.000',
          amount: '19.000',
        },
      ],
      amountNet: '100.000',
      taxAmount: '19.000',
      fixedAmount: '0.000',
      amountGross: '119.000',
      currency: 'TND',
      dueDate: null,
      late: false,
      paymentMethod: null,
      paidOn: null,
      notes: null,
      attachmentCount: 2,
      amountToCheck: false,
      withholdingRate: null,
      withholdingAmount: null,
      withholdingOperationCode: null,
      amountPaid: '119.000',
      suggestedWithholdingRate: null,
    });
  });

  it('names the file of what the list shows, with its words, choices and order and no page', () => {
    const search: ExpenseSearch = {
      page: 2,
      itemsPerPage: 50,
      q: ' gasoil ',
      status: ['recorded'],
      paymentMethods: [],
      withheld: 'yes',
      vendorIds: ['v1'],
      categoryIds: [],
      intervals: { 'date.to': '2026-09-30' },
      order: { key: 'date', direction: 'desc' },
    };

    expect(decodeURIComponent(api.exportUrl('c/1', search, 'csv'))).toBe(
      '/api/companies/c/1/exports/expenses.csv?q=gasoil&status[]=recorded&withheld=yes&vendorId[]=v1&date[to]=2026-09-30&order[date]=desc',
    );
  });

  it('asks the API for one page of expenses, with what it searches, narrows and sorts by', async () => {
    const pending = api.expenses('c1', {
      page: 2,
      itemsPerPage: 50,
      q: '  gasoil  ',
      status: ['recorded', 'paid'],
      paymentMethods: ['cash'],
      withheld: 'no',
      vendorIds: ['v1', 'v2'],
      categoryIds: ['k1'],
      intervals: { 'date.from': '2026-09-01', 'amountGross.min': '100' },
      order: { key: 'amountGross', direction: 'desc' },
    });
    const request = http.expectOne(
      (candidate) => candidate.url === '/api/companies/c1/expenses' && candidate.method === 'GET',
    );
    expect(request.request.headers.get('Accept')).toBe('application/ld+json');
    expect(request.request.params.get('page')).toBe('2');
    expect(request.request.params.get('itemsPerPage')).toBe('50');
    // Trimmed, so a trailing space is not a different search.
    expect(request.request.params.get('q')).toBe('gasoil');
    // Several values of one filter repeat its name; the API ORs them, and ANDs the filters.
    expect(request.request.params.getAll('status[]')).toEqual(['recorded', 'paid']);
    expect(request.request.params.getAll('paymentMethod[]')).toEqual(['cash']);
    expect(request.request.params.get('withheld')).toBe('no');
    expect(request.request.params.getAll('vendorId[]')).toEqual(['v1', 'v2']);
    expect(request.request.params.getAll('categoryId[]')).toEqual(['k1']);
    expect(request.request.params.get('date[from]')).toBe('2026-09-01');
    expect(request.request.params.get('amountGross[min]')).toBe('100');
    expect(request.request.params.get('order[amountGross]')).toBe('desc');
    request.flush({
      member: [{ id: 'e1', description: 'Gasoil', amountGross: '119.000' }],
      totalItems: 64,
    });

    const page = await pending;
    expect(page.rows.map((row) => row.description)).toEqual(['Gasoil']);
    expect(page.total).toBe(64);
  });

  // docs/SPEC.md § 7, 2026-09-26: « Dépenses »'s chips say how many each would list.
  it('asks how many expenses each status would list, under every other filter of the list', async () => {
    const pending = api.statusCounts('c1', {
      page: 2,
      itemsPerPage: 50,
      q: '  gasoil  ',
      status: ['recorded', 'paid'],
      paymentMethods: ['cash'],
      withheld: 'no',
      vendorIds: ['v1', 'v2'],
      categoryIds: ['k1'],
      intervals: { 'date.from': '2026-09-01', 'amountGross.min': '100' },
      order: { key: 'amountGross', direction: 'desc' },
    });
    const request = http.expectOne(
      (candidate) =>
        candidate.url === '/api/companies/c1/expense-status-counts' && candidate.method === 'GET',
    );
    // The chips narrow by status themselves, and a count has no page or order.
    expect(request.request.params.keys().sort()).toEqual([
      'amountGross[min]',
      'categoryId[]',
      'date[from]',
      'paymentMethod[]',
      'q',
      'vendorId[]',
      'withheld',
    ]);
    expect(request.request.params.get('q')).toBe('gasoil');
    const statuses = { draft: 2, recorded: 5, paid: 9 };
    request.flush({ all: 16, statuses });
    expect(await pending).toEqual({ all: 16, statuses });
  });

  it('reads the home summary: what was recorded this month and over the same days of last month', async () => {
    const pending = api.summary('c1');
    http.expectOne('/api/companies/c1/expense-summary').flush({
      currency: 'TND',
      currencyScale: 3,
      today: '2026-09-21',
      month: '150.000',
      lastMonth: '70.000',
    });

    expect(await pending).toEqual({
      currency: 'TND',
      currencyScale: 3,
      today: '2026-09-21',
      month: '150.000',
      lastMonth: '70.000',
    });
  });

  it('refuses a summary that came without its figures', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.summary('c1');
    http.expectOne('/api/companies/c1/expense-summary').flush({ currency: 'TND' });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('refuses counts that came without their figures, rather than showing none as nothing', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.statusCounts('c1', {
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
    });
    http.expectOne('/api/companies/c1/expense-status-counts').flush({ all: 5 });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('refuses a page that came without its total, rather than showing one page as the whole list', async () => {
    // An answer the page cannot read is its own fault, reported to the error log.
    const report = vi.spyOn(globalThis, 'reportError').mockImplementation(() => undefined);
    const pending = api.expenses('c1', {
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
    });
    const request = http.expectOne(
      (candidate) => candidate.url === '/api/companies/c1/expenses' && candidate.method === 'GET',
    );
    expect(request.request.params.has('q')).toBe(false);
    expect(request.request.params.has('status')).toBe(false);
    request.flush({ member: [] });
    await expect(pending).rejects.toThrow();
    expect(report).toHaveBeenCalledOnce();
    report.mockRestore();
  });

  it('sends what was typed, records and pays on their own addresses', async () => {
    const created = api.createExpense('c1', fuel);
    const post = http.expectOne('/api/companies/c1/expenses');
    expect(post.request.method).toBe('POST');
    expect(post.request.body).toEqual(fuel);
    post.flush({ ...fuel, id: 'e1', status: 'draft' });
    await created;

    const recorded = api.recordExpense('c1', 'e1');
    const record = http.expectOne('/api/companies/c1/expenses/e1/record');
    expect(record.request.method).toBe('POST');
    record.flush({ id: 'e1', status: 'recorded' });
    expect((await recorded).status).toBe('recorded');

    // A copy is a new draft: its answer names the copy, which the page opens.
    const duplicated = api.duplicateExpense('c1', 'e1');
    const duplicate = http.expectOne('/api/companies/c1/expenses/e1/duplicate');
    expect([duplicate.request.method, duplicate.request.body]).toEqual(['POST', null]);
    duplicate.flush({ id: 'e2', status: 'draft' });
    expect((await duplicated).id).toBe('e2');

    const paid = api.payExpense('c1', 'e1', {
      paymentMethod: 'cash',
      paidOn: '2026-09-12',
      withholdingRate: '1',
    });
    const pay = http.expectOne('/api/companies/c1/expenses/e1/pay');
    expect(pay.request.body).toEqual({
      paymentMethod: 'cash',
      paidOn: '2026-09-12',
      withholdingRate: '1',
    });
    pay.flush({
      id: 'e1',
      status: 'paid',
      paymentMethod: 'cash',
      paidOn: '2026-09-12',
      amountGross: '1190.000',
      withholdingRate: '1.000',
      withholdingAmount: '11.900',
      amountPaid: '1178.100',
    });
    expect(await paid).toMatchObject({
      status: 'paid',
      paymentMethod: 'cash',
      withholdingRate: '1.000',
      withholdingAmount: '11.900',
      amountPaid: '1178.100',
    });
  });

  // docs/SPEC.md § 7, 2026-09-26 00:22: the TEJ operation a withholding is declared under, never worked out here.
  it('reads the TEJ operations a Tunisian company may declare, and sends one only when chosen', async () => {
    const options = api.options('c1');
    http.expectOne('/api/companies/c1/expense-options').flush({
      currency: 'TND',
      currencyScale: 3,
      withholdingOperationCodes: [{ code: 'RS7_000006', label: 'Honoraires exonérés' }],
      withholdings: [{ code: 'RS1', name: 'Retenue', rate: '1.000', threshold: '1000.000' }],
    });
    expect((await options).withholdingOperationCodes).toEqual([
      { code: 'RS7_000006', label: 'Honoraires exonérés' },
    ]);
    expect((await options).withholdings).toEqual([
      { code: 'RS1', name: 'Retenue', rate: '1.000', threshold: '1000.000' },
    ]);

    const paid = api.payExpense('c1', 'e1', {
      paymentMethod: 'transfer',
      paidOn: '2026-09-12',
      withholdingRate: '0',
      withholdingOperationCode: 'RS7_000006',
    });
    const pay = http.expectOne('/api/companies/c1/expenses/e1/pay');
    expect(pay.request.body).toEqual({
      paymentMethod: 'transfer',
      paidOn: '2026-09-12',
      withholdingRate: '0',
      withholdingOperationCode: 'RS7_000006',
    });
    pay.flush({ id: 'e1', status: 'paid', withholdingOperationCode: 'RS7_000006' });
    expect((await paid).withholdingOperationCode).toBe('RS7_000006');

    const classified = api.classifyWithholding('c1', 'e1', 'RS1_000001', 'v1');
    const classify = http.expectOne('/api/companies/c1/expenses/e1/withholding-operation');
    expect(classify.request.method).toBe('POST');
    expect(classify.request.body).toEqual({
      withholdingOperationCode: 'RS1_000001',
      vendorId: 'v1',
    });
    classify.flush({ id: 'e1', status: 'paid', withholdingOperationCode: 'RS1_000001' });
    expect((await classified).withholdingOperationCode).toBe('RS1_000001');
  });

  it('puts right the vendor a paid expense names, a refusal kept on its field', async () => {
    const corrected = api.correctVendor('c1', 'e1', 'v2');
    const correct = http.expectOne('/api/companies/c1/expenses/e1/vendor');
    expect(correct.request.method).toBe('POST');
    expect(correct.request.body).toEqual({ vendorId: 'v2' });
    correct.flush({ id: 'e1', status: 'paid', vendorId: 'v2' });
    expect((await corrected).vendorId).toBe('v2');

    const refused = api.correctVendor('c1', 'e1', 'v3').catch((error: unknown) => error);
    http.expectOne('/api/companies/c1/expenses/e1/vendor').flush(
      {
        violations: [
          { propertyPath: 'vendorId', message: 'x', payload: { reason: 'unknown_choice' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );
    expect(await refused).toMatchObject({
      refusals: [{ field: 'vendorId', reason: 'unknown_choice', params: {} }],
    });
  });

  // The month's TEJ file (docs/SPEC.md § 7, 2026-09-26 00:22): the file as the API names it, or why it was refused.
  // Made by the import worker: asked for, waited on, then fetched from the address the ask named.
  const asked = (month: string): void => {
    const ask = http.expectOne(
      (request) =>
        request.url === '/api/companies/c1/exports/tej.xml' &&
        request.params.get('month') === month,
    );
    expect(ask.request.method).toBe('POST');
    ask.flush({
      id: 'j1',
      job: '/api/companies/c1/import-jobs/j1',
      file: '/api/companies/c1/export-jobs/j1/file',
    });
  };
  const fetched = async (): Promise<ReturnType<HttpTestingController['expectOne']>> => {
    // The wait on the job resolves before the file is fetched.
    await new Promise((resolve) => setTimeout(resolve));
    const fetch = http.expectOne('/api/companies/c1/export-jobs/j1/file');
    expect(fetch.request.method).toBe('GET');
    return fetch;
  };
  const refusal = {
    code: 'incomplete_expenses',
    params: { count: 1 },
    message: 'not for a person',
    expenses: [
      {
        expenseId: 'e1',
        paidOn: '2026-08-12',
        description: 'Honoraires',
        reference: 'F-1',
        vendorName: null,
        problems: ['vendor_missing', 'operation_code_missing'],
      },
    ],
  };
  const refused = {
    kind: 'refused',
    code: 'incomplete_expenses',
    params: { count: 1 },
    expenses: [
      {
        id: 'e1',
        paidOn: '2026-08-12',
        description: 'Honoraires',
        reference: 'F-1',
        vendorName: null,
        problems: ['vendor_missing', 'operation_code_missing'],
      },
    ],
  };

  it('fetches a month’s TEJ file under the name the API gives it', async () => {
    const pending = api.tejFile('c1', '2026-08');
    asked('2026-08');
    (await fetched()).flush(new Blob(['<DeclarationsRS/>'], { type: 'application/xml' }), {
      headers: { 'Content-Disposition': 'attachment; filename=1234567A-2026-08-0.xml' },
    });
    const answer = await pending;
    expect(answer.kind).toBe('file');
    if (answer.kind !== 'file') return;
    expect(answer.filename).toBe('1234567A-2026-08-0.xml');
    expect(await answer.file.text()).toBe('<DeclarationsRS/>');
  });

  it('reads why a month cannot be declared when asked, each payment with what it lacks', async () => {
    const pending = api.tejFile('c1', '2026-08');
    http
      .expectOne((request) => request.url === '/api/companies/c1/exports/tej.xml')
      .flush(refusal, { status: 422, statusText: 'Unprocessable Content' });
    expect(await pending).toEqual(refused);
  });

  it('reads why a month cannot be declared when fetched, a payment changed meanwhile', async () => {
    const pending = api.tejFile('c1', '2026-08');
    asked('2026-08');
    (await fetched()).flush(new Blob([JSON.stringify(refusal)], { type: 'application/json' }), {
      status: 422,
      statusText: 'Unprocessable Content',
    });
    expect(await pending).toEqual(refused);

    const failing = api.tejFile('c1', '2026-07');
    asked('2026-07');
    (await fetched()).flush(new Blob(['oops']), { status: 500, statusText: 'Server Error' });
    await expect(failing).rejects.toThrow();
  });

  it('refuses a month the API could not read as any refusal, not as TEJ’s answer', async () => {
    const pending = api.tejFile('c1', '2026-13');
    http
      .expectOne((request) => request.url === '/api/companies/c1/exports/tej.xml')
      .flush(
        {
          violations: [
            {
              propertyPath: 'month',
              code: 'invalid_value',
              message: 'A month is written YYYY-MM.',
            },
          ],
        },
        { status: 422, statusText: 'Unprocessable Content' },
      );
    await expect(pending).rejects.toThrow();
  });

  it('reads that the file waits for who is at the screen to prove it again, when asked and when fetched', async () => {
    const pending = api.tejFile('c1', '2026-08');
    http
      .expectOne((request) => request.url === '/api/companies/c1/exports/tej.xml')
      .flush({ error: 'step_up_required' }, { status: 403, statusText: 'Forbidden' });
    expect(await pending).toEqual({ kind: 'step_up' });

    const fetching = api.tejFile('c1', '2026-08');
    asked('2026-08');
    (await fetched()).flush(new Blob([JSON.stringify({ error: 'step_up_required' })]), {
      status: 403,
      statusText: 'Forbidden',
    });
    expect(await fetching).toEqual({ kind: 'step_up' });
  });

  it('sends back the version it revises, and reads the one saved', async () => {
    const revised = api.reviseExpense('c1', 'e1', fuel, 2);
    const put = http.expectOne('/api/companies/c1/expenses/e1');
    expect(put.request.body).toMatchObject({ version: 2, description: fuel.description });
    put.flush({ id: 'e1', version: 3 });
    expect((await revised).version).toBe(3);
  });

  it('tells a refused expense from a refused category and a refused file', async () => {
    const recorded = api.reviseExpense('c1', 'e1', fuel, 1);
    http
      .expectOne('/api/companies/c1/expenses/e1')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(recorded).rejects.toEqual(new ExpensesRefused('conflict'));

    const changed = api.reviseExpense('c1', 'e1', fuel, 1);
    http
      .expectOne('/api/companies/c1/expenses/e1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new ExpensesRefused('record_changed'));

    const invalid = api.createExpense('c1', fuel);
    http
      .expectOne('/api/companies/c1/expenses')
      .flush(null, { status: 422, statusText: 'Unprocessable Content' });
    await expect(invalid).rejects.toEqual(new ExpensesRefused('invalid'));

    const taken = api.createCategory('c1', { name: 'Carburant', parentId: null, isActive: true });
    http
      .expectOne('/api/companies/c1/expense-categories')
      .flush(
        { violations: [{ propertyPath: 'name', message: 'x', payload: { reason: 'name_taken' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(taken).rejects.toEqual(
      new ExpensesRefused('invalid', [{ field: 'name', reason: 'name_taken', params: {} }]),
    );

    const cycle = api.createCategory('c1', { name: 'Carburant', parentId: 'k2', isActive: true });
    http.expectOne('/api/companies/c1/expense-categories').flush(
      {
        violations: [
          {
            propertyPath: 'parentId',
            message: 'A category never sits under itself or under one of its own subcategories.',
            payload: { reason: 'under_itself' },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(cycle).rejects.toEqual(
      new ExpensesRefused('invalid', [{ field: 'parentId', reason: 'under_itself', params: {} }]),
    );

    const fuelCategory = { name: 'Carburant', parentId: null, isActive: true };
    const revised = api.reviseCategory('c1', 'k1', fuelCategory, 2);
    const put = http.expectOne('/api/companies/c1/expense-categories/k1');
    expect([put.request.method, put.request.body]).toEqual([
      'PUT',
      { ...fuelCategory, version: 2 },
    ]);
    put.flush({ id: 'k1', ...fuelCategory, version: 3 });
    expect((await revised).version).toBe(3);

    const stale = api.reviseCategory('c1', 'k1', fuelCategory, 2);
    http
      .expectOne('/api/companies/c1/expense-categories/k1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(stale).rejects.toEqual(new ExpensesRefused('record_changed'));

    const file = new File(['Bonjour'], 'facture.pdf', { type: 'application/pdf' });
    const refused = api.attach('c1', 'e1', file);
    http.expectOne('/api/companies/c1/expenses/e1/attachments').flush(
      {
        violations: [
          {
            propertyPath: 'file',
            message: 'A file of type text/plain is not attached.',
            payload: { reason: 'file_type', params: { types: 'application/pdf,image/png' } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(refused).rejects.toEqual(
      new ExpensesRefused('file_refused', [
        { field: 'file', reason: 'file_type', params: { types: 'application/pdf,image/png' } },
      ]),
    );

    const large = api.attach('c1', 'e1', file);
    http
      .expectOne('/api/companies/c1/expenses/e1/attachments')
      .flush(null, { status: 413, statusText: 'Payload Too Large' });
    await expect(large).rejects.toEqual(new ExpensesRefused('file_too_large'));

    const kept = api.detach('c1', 'e1', 'a1');
    http
      .expectOne('/api/companies/c1/expenses/e1/attachments/a1')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(kept).rejects.toEqual(new ExpensesRefused('conflict'));

    const full = api.restoreAttachment('c1', 'e1', 'a1');
    const restore = http.expectOne('/api/companies/c1/expenses/e1/attachments/a1/restore');
    expect(restore.request.method).toBe('POST');
    restore.flush(
      {
        violations: [
          {
            propertyPath: '',
            message: 'full',
            payload: { reason: 'too_many_files', params: { max: 10 } },
          },
        ],
      },
      { status: 422, statusText: 'Unprocessable Entity' },
    );
    await expect(full).rejects.toEqual(new ExpensesRefused('files_full'));
    const restoreRecorded = api.restoreAttachment('c1', 'e1', 'a1');
    http
      .expectOne('/api/companies/c1/expenses/e1/attachments/a1/restore')
      .flush(null, { status: 409, statusText: 'Conflict' });
    await expect(restoreRecorded).rejects.toEqual(new ExpensesRefused('conflict'));
  });

  it.each([
    [
      'records',
      (api: ExpensesApi) => api.recordExpense('c1', 'e1'),
      '/api/companies/c1/expenses/e1/record',
    ],
    [
      'classifies',
      (api: ExpensesApi) => api.classifyWithholding('c1', 'e1', '1', null),
      '/api/companies/c1/expenses/e1/withholding-operation',
    ],
    [
      'detaches a file from',
      (api: ExpensesApi) => api.detach('c1', 'e1', 'a1'),
      '/api/companies/c1/expenses/e1/attachments/a1',
    ],
    [
      'puts a file back on',
      (api: ExpensesApi) => api.restoreAttachment('c1', 'e1', 'a1'),
      '/api/companies/c1/expenses/e1/attachments/a1/restore',
    ],
    [
      'revises',
      (api: ExpensesApi) => api.reviseExpense('c1', 'e1', fuel, 1),
      '/api/companies/c1/expenses/e1',
    ],
    [
      'pays',
      (api: ExpensesApi) =>
        api.payExpense('c1', 'e1', {
          paymentMethod: 'cash',
          paidOn: '2026-09-12',
          withholdingRate: '1',
        }),
      '/api/companies/c1/expenses/e1/pay',
    ],
  ] as const)(
    'hands over the reason a 409 names when it %s an expense its state refuses',
    async (_, call, url) => {
      const refused = call(api);
      http.expectOne(url).flush(
        {
          violations: [
            { propertyPath: '', message: 'x', payload: { reason: 'expense_not_draft_changed' } },
          ],
        },
        { status: 409, statusText: 'Conflict' },
      );
      await expect(refused).rejects.toEqual(
        new ExpensesRefused('conflict', [
          { field: '', reason: 'expense_not_draft_changed', params: {} },
        ]),
      );
    },
  );

  it('names each field a save, a recording or a payment was refused on, a line by its place', async () => {
    const violations = (path: string, reason: string, params?: Record<string, unknown>) => ({
      violations: [{ propertyPath: path, message: 'x', payload: { reason, params } }],
    });
    const unprocessable = { status: 422, statusText: 'Unprocessable Content' };

    const created = api.createExpense('c1', fuel);
    http
      .expectOne('/api/companies/c1/expenses')
      .flush(violations('lines[1].amountNet', 'invalid_amount', { decimals: 3 }), unprocessable);
    await expect(created).rejects.toMatchObject({
      code: 'invalid',
      refusals: [
        { field: 'lines[1].amountNet', reason: 'invalid_amount', params: { decimals: 3 } },
      ],
    });

    const revised = api.reviseExpense('c1', 'e1', fuel, 1);
    http
      .expectOne('/api/companies/c1/expenses/e1')
      .flush(violations('categoryId', 'unknown_choice'), unprocessable);
    await expect(revised).rejects.toMatchObject({
      refusals: [{ field: 'categoryId', reason: 'unknown_choice', params: {} }],
    });

    const recorded = api.recordExpense('c1', 'e1');
    http
      .expectOne('/api/companies/c1/expenses/e1/record')
      .flush(violations('categoryId', 'value_required'), unprocessable);
    await expect(recorded).rejects.toMatchObject({
      refusals: [{ field: 'categoryId', reason: 'value_required', params: {} }],
    });

    const paid = api.payExpense('c1', 'e1', {
      paymentMethod: 'cash',
      paidOn: '2026-09-01',
      withholdingRate: '0',
    });
    http
      .expectOne('/api/companies/c1/expenses/e1/pay')
      .flush(violations('paidOn', 'paid_before_expense'), unprocessable);
    await expect(paid).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'paidOn', reason: 'paid_before_expense', params: {} }],
    });

    // A category's refusals name its fields too, which its page says under each.
    const category = api.createCategory('c1', { name: 'x', parentId: null, isActive: true });
    http
      .expectOne('/api/companies/c1/expense-categories')
      .flush(violations('name', 'invalid_text'), unprocessable);
    await expect(category).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'name', reason: 'invalid_text', params: {} }],
    });
  });

  it('uploads a file as one multipart part named file, and opens it at a same-origin address', async () => {
    const file = new File(['%PDF-1.4'], 'reçu.pdf', { type: 'application/pdf' });
    const pending = api.attach('c1', 'e1', file);
    const request = http.expectOne('/api/companies/c1/expenses/e1/attachments');
    expect(request.request.body).toBeInstanceOf(FormData);
    const part = (request.request.body as FormData).get('file') as File;
    expect(part.name).toBe('reçu.pdf');
    request.flush({
      id: 'a1',
      name: 'reçu.pdf',
      mime: 'application/pdf',
      size: 8,
      createdAt: '2026-09-15T08:00:00+00:00',
    });
    expect((await pending).mime).toBe('application/pdf');

    expect(api.attachmentUrl('c1', 'e1', 'a 1')).toBe(
      '/api/companies/c1/expenses/e1/attachments/a%201/content',
    );
  });

  it('reads the options and the categories', async () => {
    const options = api.options('c1');
    http.expectOne('/api/companies/c1/expense-options').flush({
      currency: 'TND',
      currencyScale: 3,
      categories: [{ id: 'k1', name: 'Carburant', parentId: null }],
      taxes: [{ id: 't1', code: 'TVA19', name: 'TVA', rate: '19.000', entersVatBase: false }],
      charges: [{ id: 's1', code: 'TIMBRE', name: 'Droit de timbre', amount: '1.000' }],
      paymentMethods: ['transfer', 'cash'],
    });
    expect(await options).toEqual({
      currency: 'TND',
      currencyScale: 3,
      categories: [{ id: 'k1', name: 'Carburant', parentId: null }],
      taxes: [{ id: 't1', code: 'TVA19', name: 'TVA', rate: '19.000', entersVatBase: false }],
      charges: [{ id: 's1', code: 'TIMBRE', name: 'Droit de timbre', amount: '1.000' }],
      paymentMethods: ['transfer', 'cash'],
      withholdingOperationCodes: [],
      withholdings: [],
    });

    // The book of suppliers is asked for a few at a time, never handed over with the options.
    const picked = api.pickVendors('c1', { words: ' sotu ' });
    const ask = http.expectOne(
      (request) => request.url === '/api/companies/c1/expense-options/vendors',
    );
    expect(ask.request.params.get('q')).toBe('sotu');
    ask.flush([
      {
        id: 'v1',
        number: 'FRN-1',
        name: 'Sotumag',
        paymentTermsDays: 30,
        defaultExpenseCategoryId: 'k1',
      },
    ]);
    expect(await picked).toEqual([
      {
        id: 'v1',
        number: 'FRN-1',
        name: 'Sotumag',
        paymentTermsDays: 30,
        defaultExpenseCategoryId: 'k1',
      },
    ]);

    const categories = api.categories('c1');
    http
      .expectOne('/api/companies/c1/expense-categories')
      .flush([{ id: 'k1', name: 'Carburant', parentId: null, isActive: false }]);
    expect(await categories).toEqual([
      { id: 'k1', name: 'Carburant', parentId: null, isActive: false, version: 0 },
    ]);
  });
});
