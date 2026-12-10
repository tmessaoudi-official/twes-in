// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { CustomFieldsApi, CustomFieldsRefused } from './custom-fields-api';
import type { CustomFieldInput } from './custom-fields-types';
import { TextsParts } from '../i18n/texts-part';

const sector: CustomFieldInput = {
  entity: 'customer',
  key: 'sector',
  label: 'Secteur',
  type: 'choice',
  required: true,
  choices: ['retail', 'wholesale'],
  sortOrder: 0,
  isActive: true,
};

describe('CustomFieldsApi', () => {
  let api: CustomFieldsApi;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        // A refused save opens the texts its reasons are said in; their fetch is the texts part's own concern.
        { provide: TextsParts, useValue: { open: vi.fn(async () => undefined) } },
      ],
    });
    api = TestBed.inject(CustomFieldsApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it("reads a company's fields for one kind of record, filling what the API leaves out", async () => {
    const pending = api.list('c1', 'customer');
    const request = http.expectOne(
      (candidate) => candidate.url === '/api/companies/c1/custom-fields',
    );
    expect(request.request.params.get('entity')).toBe('customer');
    request.flush([
      { id: 'f1', key: 'sector', label: 'Secteur', type: 'choice', choices: ['retail'] },
    ]);

    expect(await pending).toEqual([
      {
        id: 'f1',
        entity: 'customer',
        key: 'sector',
        label: 'Secteur',
        type: 'choice',
        required: false,
        choices: ['retail'],
        sortOrder: 0,
        isActive: true,
        version: 0,
      },
    ]);
  });

  it('declares a field and revises one by id', async () => {
    const created = api.create('c1', sector);
    const post = http.expectOne('/api/companies/c1/custom-fields');
    expect([post.request.method, post.request.body]).toEqual(['POST', sector]);
    post.flush({ ...sector, id: 'f1' });
    expect((await created).id).toBe('f1');

    const revised = api.revise('c1', 'f1', { ...sector, label: 'Activité' }, 3);
    const put = http.expectOne('/api/companies/c1/custom-fields/f1');
    expect([put.request.method, put.request.body.label, put.request.body.version]).toEqual([
      'PUT',
      'Activité',
      3,
    ]);
    put.flush({ ...sector, id: 'f1', label: 'Activité', version: 4 });
    expect(await revised).toMatchObject({ label: 'Activité', version: 4 });
  });

  it('tells a field saved elsewhere since from a key another field has', async () => {
    const changed = api.revise('c1', 'f1', sector, 1);
    http
      .expectOne('/api/companies/c1/custom-fields/f1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toEqual(new CustomFieldsRefused('record_changed'));
  });

  it('names each field a save was refused on', async () => {
    const pending = api.create('c1', sector);
    http.expectOne('/api/companies/c1/custom-fields').flush(
      {
        violations: [
          { propertyPath: 'choices', message: 'x', payload: { reason: 'choice_twice' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable Content' },
    );
    await expect(pending).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'choices', reason: 'choice_twice', params: {} }],
    });
  });

  it('names why the API refused', async () => {
    const cases: [number, string][] = [
      [409, 'key_taken'],
      [404, 'not_found'],
      [422, 'invalid'],
      [0, 'network'],
    ];
    for (const [status, code] of cases) {
      const pending = api.create('c1', sector);
      http
        .expectOne('/api/companies/c1/custom-fields')
        .flush(null, { status, statusText: String(status) });
      await expect(pending).rejects.toEqual(new CustomFieldsRefused(code as never));
    }
  });

  it('keeps the key another field holds as refused on the key, for the form to say it there', async () => {
    const pending = api.create('c1', sector);
    http
      .expectOne('/api/companies/c1/custom-fields')
      .flush(
        { violations: [{ propertyPath: 'key', message: 'x', payload: { reason: 'key_taken' } }] },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(pending).rejects.toMatchObject({
      code: 'key_taken',
      refusals: [{ field: 'key', reason: 'key_taken', params: {} }],
    });
  });
});
