// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import {
  HttpTestingController,
  provideHttpClientTesting,
  type TestRequest,
} from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ImportApi, ImportNotKept, ImportRefused } from './import-api';
import type { ImportJob } from './import-types';

describe('ImportApi', () => {
  let api: ImportApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [provideHttpClient(), provideHttpClientTesting()],
    });
    api = TestBed.inject(ImportApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  /** A file sent to the worker, then its job read once: what the screen reads of it. */
  async function run(...args: Parameters<ImportApi['send']>): Promise<ImportJob> {
    return api.job('c1', await api.send(...args));
  }

  /**
   * The API's two answers to a file sent: its job at once, then that job as the worker ended it, done with what it
   * kept, or refused with the file's refusal when what it kept names one (`error`).
   */
  async function ranAs(sent: TestRequest, kept: Record<string, unknown>): Promise<void> {
    sent.flush({ id: 'j1' }, { status: 202, statusText: 'Accepted' });
    const job = await vi.waitFor(() => http.expectOne('/api/companies/c1/import-jobs/j1'));
    const refused = typeof kept['error'] === 'string';
    job.flush({
      id: 'j1',
      subject: 'customers',
      fileName: 'f.csv',
      status: refused ? 'refused' : 'done',
      reason: refused ? kept['error'] : null,
      report: kept,
      kind: 'run',
      effects: [],
      createdAt: '2026-12-09T10:00:00+00:00',
      endedAt: '2026-12-09T10:00:02+00:00',
    });
  }

  it('reads the guide for one subject of one company', async () => {
    const pending = api.guide('c1', 'opening-stock');
    http.expectOne('/api/companies/c1/imports/opening-stock').flush({
      subject: 'opening-stock',
      identity: ['reference', 'location_code'],
      updates: false,
      maxRows: 2000,
      columns: [
        {
          key: 'reference',
          required: true,
          headingKey: 'import.opening_stock.reference',
          label: null,
          example: 'VIS-6X40',
          noteKey: null,
        },
      ],
      switches: [
        {
          key: 'recount',
          labelKey: 'import.stock.recount',
          noteKey: null,
          choices: [],
          ticked: true,
          answer: null,
        },
        {
          key: 'unreachable_gross',
          labelKey: 'import.products.unreachable_gross',
          noteKey: null,
          choices: [
            { key: 'below', labelKey: 'import.products.unreachable_gross_below' },
            { key: 'above', labelKey: 'import.products.unreachable_gross_above' },
          ],
          ticked: false,
          answer: 'above',
        },
      ],
      lastPairing: [],
    });

    const guide = await pending;
    expect(guide.updates).toBe(false);
    expect(guide.switches).toEqual([
      {
        key: 'recount',
        labelKey: 'import.stock.recount',
        noteKey: null,
        choices: [],
        ticked: true,
        answer: null,
      },
      {
        key: 'unreachable_gross',
        labelKey: 'import.products.unreachable_gross',
        noteKey: null,
        choices: [
          { key: 'below', labelKey: 'import.products.unreachable_gross_below' },
          { key: 'above', labelKey: 'import.products.unreachable_gross_above' },
        ],
        ticked: false,
        answer: 'above',
      },
    ]);
    expect(guide.identity).toEqual(['reference', 'location_code']);
    expect(guide.maxRows).toBe(2000);
    expect(guide.columns[0].key).toBe('reference');
  });

  it('sends the file as one multipart part named file, beside the mode and the preview flag', async () => {
    const file = new File(['reference,quantity\n'], 'stocks.csv', { type: 'text/csv' });
    const pending = run('c1', 'opening-stock', file, 'upsert', true);

    const request = http.expectOne('/api/companies/c1/import-jobs/opening-stock');
    expect(request.request.body).toBeInstanceOf(FormData);
    const body = request.request.body as FormData;
    expect((body.get('file') as File).name).toBe('stocks.csv');
    expect(body.get('mode')).toBe('upsert');
    expect(body.get('dryRun')).toBe('1');

    const note = {
      line: 2,
      column: 'reference',
      code: 'reference_given',
      params: { reference: 'ART-1' },
    };
    const change = { line: 3, column: 'name', before: 'Carthage', after: 'Carthage Conseil' };
    await ranAs(request, {
      committed: false,
      created: [2],
      updated: [3],
      unchanged: [4],
      rejected: [],
      changes: [change],
      notes: [note],
      alreadyImportedAt: null,
      encoding: 'utf-8',
    });
    const report = (await pending).report;
    expect(report).toEqual({
      committed: false,
      run: null,
      created: [2],
      updated: [3],
      unchanged: [4],
      rejected: [],
      changes: [change],
      notes: [note],
      alreadyImportedAt: null,
      encoding: 'utf-8',
    });
  });

  it('sends each switch ticked as switches[], and reads when the same file was imported', async () => {
    const file = new File(['reference,stock_count\n'], 'stocks.csv', { type: 'text/csv' });
    const pending = run('c1', 'opening-stock', file, 'upsert', true, ['recount'], null, [], {
      unreachable_gross: 'above',
    });

    const request = http.expectOne('/api/companies/c1/import-jobs/opening-stock');
    expect((request.request.body as FormData).getAll('switches[]')).toEqual(['recount']);
    expect((request.request.body as FormData).get('choices[unreachable_gross]')).toBe('above');
    await ranAs(request, {
      committed: false,
      created: [2],
      updated: [],
      rejected: [],
      notes: [],
      alreadyImportedAt: '2026-10-08T15:00:00+00:00',
    });

    expect((await pending).report?.alreadyImportedAt).toBe('2026-10-08T15:00:00+00:00');
  });

  it('reads a job whose rows were refused as done, its report saying which', async () => {
    const file = new File(['x'], 'stocks.csv');
    const pending = run('c1', 'customers', file, 'create', false);
    await ranAs(http.expectOne('/api/companies/c1/import-jobs/customers'), {
      committed: false,
      created: [],
      updated: [],
      rejected: [
        { line: 3, column: 'number', code: 'already_exists', params: {}, message: 'Already.' },
      ],
    });

    const job = await pending;
    expect(job.status).toBe('done');
    expect(job.refusal).toBeNull();
    expect(job.report?.committed).toBe(false);
    expect(job.report?.rejected[0].code).toBe('already_exists');
  });

  it('reads a job refusing the file whole, with the columns and the cap it names', async () => {
    const file = new File(['x'], 'stocks.csv');
    const pending = run('c1', 'customers', file, 'create', false);
    await ranAs(http.expectOne('/api/companies/c1/import-jobs/customers'), {
      error: 'unknown_columns',
      columns: ['nom', 'prenom'],
      limit: null,
      encoding: 'ebcdic',
    });

    const refused = await pending;
    expect(refused.status).toBe('refused');
    expect(refused.report).toBeNull();
    expect(refused.refusal).toEqual({
      reason: 'unknown_columns',
      columns: ['nom', 'prenom'],
      limit: null,
      encoding: null,
    });
  });

  it('reads a value the API refused on its field: the file, by what became of it, any other as a choice no longer offered', async () => {
    const violation = (
      propertyPath: string,
      reason: string,
      params: Record<string, number> = {},
    ) => ({
      violations: [{ propertyPath, message: 'Refused.', payload: { reason, params } }],
    });
    const answered = async (body: object): Promise<unknown> => {
      const pending = api.send('c1', 'customers', new File(['x'], 'clients.csv'), 'create', true);
      http
        .expectOne('/api/companies/c1/import-jobs/customers')
        .flush(body, { status: 422, statusText: 'Unprocessable Content' });
      return pending.catch((error: unknown) => error);
    };
    const reasonOf = async (body: object) =>
      ((await answered(body)) as ImportNotKept).refusal?.reason;

    expect(await reasonOf(violation('file', 'value_required'))).toBe('not_received');
    expect(await reasonOf(violation('file', 'file_not_received'))).toBe('not_received');
    expect(await reasonOf(violation('file', 'file_format'))).toBe('unreadable');
    for (const field of [
      'mode',
      'encoding',
      'decimalMark',
      'dayOrder',
      'switches',
      'choices',
      'pairing',
    ]) {
      expect(await reasonOf(violation(field, 'unknown_choice'))).toBe('unknown_choice');
    }
    const tooLarge = await answered(violation('file', 'file_too_large', { bytes: 10485760 }));
    expect(tooLarge).toBeInstanceOf(ImportRefused);
    expect((tooLarge as ImportRefused).code).toBe('file_too_large');
    const full = (await answered(violation('file', 'value_required'))) as ImportNotKept;
    expect(full).toBeInstanceOf(ImportNotKept);
    expect(full.report).toBeNull();
    expect(full.refusal).toEqual({
      reason: 'not_received',
      columns: [],
      limit: null,
      encoding: null,
    });
  });

  it('sends the encoding chosen for a CSV, none when the API is to find it, and reads the one used', async () => {
    const file = new File(['x'], 'clients.csv', { type: 'text/csv' });
    const chosen = run('c1', 'customers', file, 'create', true, [], 'windows-1256');
    const sent = http.expectOne('/api/companies/c1/import-jobs/customers');
    expect((sent.request.body as FormData).get('encoding')).toBe('windows-1256');
    await ranAs(sent, {
      committed: false,
      created: [2],
      updated: [],
      rejected: [],
      notes: [],
      alreadyImportedAt: null,
      encoding: 'windows-1256',
    });
    expect((await chosen).report?.encoding).toBe('windows-1256');

    const found = run('c1', 'customers', file, 'create', true);
    const asked = http.expectOne('/api/companies/c1/import-jobs/customers');
    expect((asked.request.body as FormData).has('encoding')).toBe(false);
    await ranAs(asked, {
      error: 'unreadable_encoding',
      columns: [],
      limit: null,
      encoding: 'utf-8',
    });
    const refused = await found;
    expect(refused.refusal).toEqual({
      reason: 'unreadable_encoding',
      columns: [],
      limit: null,
      encoding: 'utf-8',
    });
  });

  it('keeps the reason a workbook declaring a document type is refused with', async () => {
    const found = run('c1', 'customers', new File(['PK'], 'customers.xlsx'), 'create', true);
    await ranAs(http.expectOne('/api/companies/c1/import-jobs/customers'), {
      error: 'xml_doctype',
      columns: [],
      encoding: null,
    });
    expect((await found).refusal?.reason).toBe('xml_doctype');
  });

  it('reads the pairing the last import kept, a heading set aside included', async () => {
    const pending = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').flush({
      subject: 'customers',
      identity: ['number'],
      maxRows: 2000,
      columns: [],
      switches: [],
      lastPairing: [
        { heading: 'Réf. client', column: 'number' },
        { heading: 'Remarque', column: '' },
      ],
    });

    expect((await pending).lastPairing).toEqual([
      { heading: 'Réf. client', column: 'number' },
      { heading: 'Remarque', column: '' },
    ]);
  });

  it('reads the encoding the company starts a CSV at, automatic when it names none', async () => {
    const named = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').flush({
      subject: 'customers',
      identity: ['number'],
      maxRows: 2000,
      columns: [],
      switches: [],
      lastPairing: [],
      csvEncoding: 'windows-1256',
    });
    expect((await named).csvEncoding).toBe('windows-1256');

    const automatic = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').flush({
      subject: 'customers',
      identity: ['number'],
      maxRows: 2000,
      columns: [],
      switches: [],
      lastPairing: [],
      csvEncoding: null,
    });
    expect((await automatic).csvEncoding).toBeNull();
  });

  it('reads the notation the company starts a CSV at', async () => {
    const guide = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').flush({
      subject: 'customers',
      identity: ['number'],
      maxRows: 2000,
      columns: [],
      switches: [],
      lastPairing: [],
      csvEncoding: null,
      decimalMark: 'comma',
      dayOrder: 'year_first',
    });
    expect((await guide).notation).toEqual({ decimalMark: 'comma', dayOrder: 'year_first' });
  });

  it('sends the notation chosen for a CSV, and none for a workbook', async () => {
    const file = new File(['x'], 'clients.csv', { type: 'text/csv' });
    const chosen = run(
      'c1',
      'customers',
      file,
      'create',
      true,
      [],
      null,
      [],
      {},
      {
        decimalMark: 'point',
        dayOrder: 'month_first',
      },
    );
    const sent = http.expectOne('/api/companies/c1/import-jobs/customers');
    const body = sent.request.body as FormData;
    expect([body.get('decimalMark'), body.get('dayOrder')]).toEqual(['point', 'month_first']);
    await ranAs(sent, {
      committed: false,
      created: [],
      updated: [],
      rejected: [],
      notes: [],
      encoding: null,
    });
    await chosen;

    const workbook = run('c1', 'customers', file, 'create', true);
    const asked = http.expectOne('/api/companies/c1/import-jobs/customers');
    const none = asked.request.body as FormData;
    expect([none.has('decimalMark'), none.has('dayOrder')]).toEqual([false, false]);
    await ranAs(asked, {
      committed: false,
      created: [],
      updated: [],
      rejected: [],
      notes: [],
      encoding: null,
    });
    await workbook;
  });

  it('reads whether the company offers its last pairing again', async () => {
    const off = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').flush({
      subject: 'customers',
      identity: ['number'],
      maxRows: 2000,
      columns: [],
      switches: [],
      lastPairing: [],
      reusesLastPairing: false,
      csvEncoding: null,
    });
    expect((await off).reusesLastPairing).toBe(false);
  });

  it('sends the pairing as one object of headings to columns, and nothing when there is none', async () => {
    const file = new File(['x'], 'clients.csv', { type: 'text/csv' });
    const paired = run('c1', 'customers', file, 'create', true, [], null, [
      { heading: 'Réf. client', column: 'number' },
      { heading: 'Remarque', column: '' },
    ]);
    const sent = http.expectOne('/api/companies/c1/import-jobs/customers');
    expect(JSON.parse((sent.request.body as FormData).get('pairing') as string)).toEqual({
      'Réf. client': 'number',
      Remarque: '',
    });
    await ranAs(sent, { committed: false, created: [2], updated: [], rejected: [], notes: [] });
    await paired;

    const plain = run('c1', 'customers', file, 'create', true, [], null, []);
    const asked = http.expectOne('/api/companies/c1/import-jobs/customers');
    expect((asked.request.body as FormData).has('pairing')).toBe(false);
    await ranAs(asked, {
      error: 'invalid_pairing',
      columns: ['Réf. client'],
      limit: null,
      encoding: 'utf-8',
    });
    const refused = await plain;
    expect(refused.refusal?.reason).toBe('invalid_pairing');
    expect(refused.refusal?.columns).toEqual(['Réf. client']);
  });

  it('turns a 404 into not_found and an unreachable API into network', async () => {
    const missing = api.guide('c1', 'nothing');
    http
      .expectOne('/api/companies/c1/imports/nothing')
      .flush(null, { status: 404, statusText: 'Not Found' });
    expect(((await missing.catch((e: unknown) => e)) as ImportRefused).code).toBe('not_found');

    const offline = api.guide('c1', 'customers');
    http.expectOne('/api/companies/c1/imports/customers').error(new ProgressEvent('error'));
    expect(((await offline.catch((e: unknown) => e)) as ImportRefused).code).toBe('network');
  });

  it('opens the empty file at a same-origin address the session cookie reaches', () => {
    expect(api.templateUrl('c1', 'opening-stock', 'xlsx')).toBe(
      '/api/companies/c1/import-templates/opening-stock.xlsx',
    );
  });

  // docs/SPEC.md § 7, the step-up list: a file changing a vendor's bank details waits for the proof, and kept nothing.
  it('names the proof the API waits for before it keeps a file', async () => {
    const pending = api.send('c1', 'vendors', new File(['x'], 'vendors.csv'), 'upsert', false);
    http
      .expectOne('/api/companies/c1/import-jobs/vendors')
      .flush({ error: 'step_up_required' }, { status: 403, statusText: 'Forbidden' });
    const refused = await pending.catch((error: unknown) => error);
    expect(refused).toEqual(new ImportRefused('step_up_required'));
  });

  it('reads the import kept from a committed run, and none from a preview', async () => {
    const kept = run('c1', 'customers', new File(['x'], 'f.csv'), 'create', false);
    await ranAs(http.expectOne('/api/companies/c1/import-jobs/customers'), {
      committed: true,
      run: 'r1',
      created: [2],
      updated: [],
      rejected: [],
      notes: [],
    });
    expect((await kept).report?.run).toBe('r1');

    const preview = run('c1', 'customers', new File(['x'], 'f.csv'), 'create', true);
    await ranAs(http.expectOne('/api/companies/c1/import-jobs/customers'), {
      committed: false,
      run: null,
      created: [2],
      updated: [],
      rejected: [],
      notes: [],
    });
    expect((await preview).report?.run).toBeNull();
  });

  it.each([
    ['queued', null],
    ['running', null],
    ['step_up_required', 'step_up_required'],
    ['refused', 'not_a_member'],
    ['failed', 'worker_stopped'],
  ] as const)('reads a job %s with its reason, and no report', async (status, reason) => {
    const pending = api.job('c1', 'j1');
    http.expectOne('/api/companies/c1/import-jobs/j1').flush({
      id: 'j1',
      subject: 'vendors',
      fileName: 'vendors.csv',
      status,
      reason,
      report: null,
      createdAt: '2026-12-09T10:00:00+00:00',
      endedAt: null,
    });

    expect(await pending).toEqual({
      id: 'j1',
      kind: 'run',
      subject: 'vendors',
      status,
      reason,
      report: null,
      refusal: null,
      undone: null,
      stands: null,
      effects: [],
    });
  });

  it('turns a job the API no longer keeps into not_found', async () => {
    const pending = api.job('c1', 'j1');
    http
      .expectOne('/api/companies/c1/import-jobs/j1')
      .flush(null, { status: 404, statusText: 'Not Found' });

    expect(((await pending.catch((e: unknown) => e)) as ImportRefused).code).toBe('not_found');
  });

  it('reads « Imports récents » of the company', async () => {
    const pending = api.recent('c1');
    const run = {
      id: 'r1',
      subject: 'opening-stock',
      at: '2026-10-20T10:00:00+01:00',
      by: 'Sonia',
      created: 3,
      updated: 1,
      undoableUntil: '2026-10-21T10:00:00+01:00',
      undoneAt: null,
    };
    http.expectOne('/api/companies/c1/import-runs').flush([run]);

    expect(await pending).toEqual([run]);
  });

  it('sends « Annuler cet import » to the worker, and reads what its job did', async () => {
    const pending = api.undo('c1', 'r1');
    const request = http.expectOne('/api/companies/c1/import-runs/r1/undo-job');
    expect(request.request.method).toBe('POST');
    request.flush({ id: 'u1' }, { status: 202, statusText: 'Accepted' });
    expect(await pending).toBe('u1');

    const undone = {
      removal: 'rm1',
      removed: [{ id: 'x1', label: 'CLI-0001 Carthage' }],
      kept: [],
      rowsKept: [{ label: 'VIS-6X40', reason: 'vendor_has_code' }],
      stockTakenBack: [{ reference: 'VIS-6X40', location: 'A1', quantity: '3' }],
      stockKept: [{ reference: 'P-OLD', location: 'A1', reason: 'below_zero' }],
      costsKept: ['VIS-6X40'],
      updated: 2,
      changesPutBack: ['CLI-0002 Atlas'],
      changesKept: [
        { label: 'CLI-0003 Byrsa', column: 'name', reason: 'changed_since' },
        { label: 'CLI-0004', column: null, reason: 'gone' },
      ],
      changesNoted: [
        {
          label: 'CLI-0002 Atlas',
          column: 'tax_regime_code',
          code: 'regime_refuses_drafts',
          params: { regime: 'exempt', count: 1 },
        },
      ],
    };
    const effects = [{ kind: 'product.margin_moved', id: 'p1', params: {} }];
    const read = api.job('c1', 'u1');
    http.expectOne('/api/companies/c1/import-jobs/u1').flush({
      id: 'u1',
      kind: 'undo',
      subject: 'customers',
      status: 'done',
      reason: null,
      report: undone,
      effects,
    });

    expect(await read).toEqual(
      expect.objectContaining({
        kind: 'undo',
        status: 'done',
        report: null,
        refusal: null,
        undone,
        stands: null,
        effects,
      }),
    );
  });

  it('reads an undo the worker refused, with the products and places it met', async () => {
    const read = api.job('c1', 'u1');
    http.expectOne('/api/companies/c1/import-jobs/u1').flush({
      id: 'u1',
      kind: 'undo',
      subject: 'opening-stock',
      status: 'refused',
      reason: 'import_stock_stands',
      report: { stands: [{ reference: 'P-OLD', location: '000', reason: 'below_zero' }] },
      effects: [],
    });

    expect(await read).toEqual(
      expect.objectContaining({
        status: 'refused',
        reason: 'import_stock_stands',
        undone: null,
        stands: 'P-OLD (000)',
      }),
    );
  });

  it('names why an undo was refused, and asks for the proof the API wants', async () => {
    for (const [status, body, code] of [
      [409, { error: 'import_undone' }, 'import_undone'],
      [409, { error: 'import_final' }, 'import_final'],
      [403, { error: 'step_up_required' }, 'step_up_required'],
      [404, null, 'not_found'],
    ] as const) {
      const pending = api.undo('c1', 'r1');
      http
        .expectOne('/api/companies/c1/import-runs/r1/undo-job')
        .flush(body, { status, statusText: 'Refused' });
      await expect(pending).rejects.toEqual(new ImportRefused(code));
    }
  });

  it('names each product and place an undo refused whole met', async () => {
    const pending = api.undo('c1', 'r1');
    http.expectOne('/api/companies/c1/import-runs/r1/undo-job').flush(
      {
        error: 'import_stock_stands',
        stands: [
          { reference: 'P-OLD', location: '000', reason: 'below_zero' },
          { reference: 'VIS-8', location: 'A-12', reason: 'counted_since' },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );
    await expect(pending).rejects.toEqual(
      new ImportRefused('import_stock_stands', { places: 'P-OLD (000), VIS-8 (A-12)' }),
    );
  });
});
