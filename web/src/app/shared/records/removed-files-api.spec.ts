// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { TextsParts } from '../i18n/texts-part';
import { FileRestoreRefused, RemovedFilesApi, type RemovedFile } from './removed-files-api';

const FILE: RemovedFile = {
  id: 'a1',
  kind: 'expense_attachment',
  name: 'recu.pdf',
  parentId: 'e1',
  parentLabel: 'F-2026-118',
  removedAt: '2026-10-20T04:30:00+00:00',
  effectiveAt: '2026-10-21T04:30:00+00:00',
  restorePath: '/api/companies/c1/expenses/e1/attachments/a1/restore',
};

describe('RemovedFilesApi', () => {
  let api: RemovedFilesApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: TextsParts, useValue: { open: vi.fn().mockResolvedValue(undefined) } },
      ],
    });
    api = TestBed.inject(RemovedFilesApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads the files taken off within the window of the company named', async () => {
    const read = api.pending('c 1');
    http.expectOne({ method: 'GET', url: '/api/companies/c%201/removed-files' }).flush([FILE]);

    expect(await read).toEqual([FILE]);
  });

  it('puts a file back at the address its record answers', async () => {
    const done = api.restore(FILE);
    http
      .expectOne({ method: 'POST', url: FILE.restorePath })
      .flush(null, { status: 204, statusText: 'No Content' });

    await expect(done).resolves.toBeUndefined();
  });

  it.each([
    [
      422,
      'files_full',
      { violations: [{ propertyPath: '', payload: { reason: 'too_many_files' } }] },
    ],
    [404, 'not_found', null],
  ])('reads a %i as %s, whatever words the record gave it', async (status, code, body) => {
    const done = api.restore(FILE);
    http.expectOne(FILE.restorePath).flush(body, { status, statusText: String(status) });

    await expect(done).rejects.toMatchObject({ code, refusals: [] });
  });

  it('keeps the move its record refuses, which a 409 names, for the record’s own words', async () => {
    const done = api.restore(FILE);
    http.expectOne(FILE.restorePath).flush(
      {
        violations: [
          { propertyPath: '', message: 'x', payload: { reason: 'expense_not_draft_changed' } },
        ],
      },
      { status: 409, statusText: 'Conflict' },
    );

    const refused = await done.catch((error: unknown) => error);
    expect(refused).toBeInstanceOf(FileRestoreRefused);
    expect(refused).toMatchObject({
      code: 'refused',
      refusals: [{ field: '', reason: 'expense_not_draft_changed', params: {} }],
    });
  });
});
