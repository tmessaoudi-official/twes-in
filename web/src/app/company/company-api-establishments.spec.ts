// SPDX-License-Identifier: AGPL-3.0-or-later

import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { CompanyApi } from './company-api';
import type { EstablishmentInput } from './company-types';
import { TextsParts } from '../shared/i18n/texts-part';

const sfax: EstablishmentInput = {
  code: '001',
  name: 'Agence de Sfax',
  addressLine1: null,
  addressLine2: null,
  postalCode: null,
  city: 'Sfax',
  phone: null,
  email: null,
  isDefault: false,
  isActive: true,
};

describe('CompanyApi establishments and numbering', () => {
  let api: CompanyApi;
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
    api = TestBed.inject(CompanyApi);
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => http.verify());

  it('reads establishments, filling what the API left out', async () => {
    const pending = api.establishments('c1');
    http.expectOne('/api/companies/c1/establishments').flush([
      {
        id: 'e1',
        code: '000',
        name: 'Acme',
        isDefault: true,
        isActive: true,
        codePattern: '^[0-9]{3}$',
        contactsToCheck: ['phone', 'fax'],
      },
    ]);

    expect(await pending).toEqual([
      {
        id: 'e1',
        code: '000',
        name: 'Acme',
        addressLine1: null,
        addressLine2: null,
        postalCode: null,
        city: null,
        phone: null,
        email: null,
        isDefault: true,
        isActive: true,
        codePattern: '^[0-9]{3}$',
        codeLocked: false,
        contactsToCheck: ['phone'],
        version: 0,
      },
    ]);
  });

  it('names a code another establishment already has', async () => {
    const pending = api.createEstablishment('c1', sfax);
    const request = http.expectOne('/api/companies/c1/establishments');
    expect(request.request.method).toBe('POST');
    expect(request.request.body).toEqual(sfax);
    request.flush({ detail: 'taken' }, { status: 409, statusText: 'Conflict' });

    await expect(pending).rejects.toMatchObject({ code: 'code_taken' });
  });

  it('reads a code another establishment has, named on the code, as a refusal said under it', async () => {
    const pending = api.createEstablishment('c1', sfax);
    const taken = {
      propertyPath: 'code',
      message: 'x',
      payload: { reason: 'establishment_code_taken' },
    };
    const request = http.expectOne('/api/companies/c1/establishments');
    request.flush({ violations: [taken] }, { status: 409, statusText: 'Conflict' });

    await expect(pending).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'code', reason: 'establishment_code_taken', params: {} }],
    });
  });

  it('names an establishment refused for what it says', async () => {
    const pending = api.reviseEstablishment('c1', 'e 1', sfax, 3);
    const request = http.expectOne('/api/companies/c1/establishments/e%201');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ ...sfax, version: 3 });
    request.flush(
      {
        detail: 'isDefault: A company keeps one default establishment.',
        violations: [
          { propertyPath: 'isDefault', message: 'x', payload: { reason: 'default_kept' } },
        ],
      },
      { status: 422, statusText: 'Unprocessable' },
    );

    await expect(pending).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'isDefault', reason: 'default_kept', params: {} }],
    });
  });

  it('tells an establishment saved elsewhere since from a code another one has', async () => {
    const changed = api.reviseEstablishment('c1', 'e1', sfax, 1);
    http
      .expectOne('/api/companies/c1/establishments/e1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );
    await expect(changed).rejects.toMatchObject({ code: 'record_changed' });

    const taken = api.reviseEstablishment('c1', 'e1', sfax, 1);
    http
      .expectOne('/api/companies/c1/establishments/e1')
      .flush({ detail: 'taken' }, { status: 409, statusText: 'Conflict' });
    await expect(taken).rejects.toMatchObject({ code: 'code_taken' });
  });

  it('revises a series with its format, the number it resumes at and when it starts again', async () => {
    const changes = { format: 'F-{EST}-{SEQ:4}', nextNumber: 12, resetPeriod: 'monthly' } as const;
    const pending = api.reviseNumberingSeries('c1', 's1', changes, 4);
    const request = http.expectOne('/api/companies/c1/numbering-series/s1');
    expect(request.request.method).toBe('PUT');
    expect(request.request.body).toEqual({ ...changes, version: 4 });
    request.flush({
      id: 's1',
      establishmentId: 'e1',
      establishmentCode: '000',
      documentType: 'invoice',
      ...changes,
      isDefault: true,
      isActive: true,
      numbered: true,
      preview: 'F-000-0012',
      nextByResetPeriod: { yearly: 1, monthly: 1, never: 12 },
      version: 5,
    });

    expect(await pending).toMatchObject({
      preview: 'F-000-0012',
      nextByResetPeriod: { yearly: 1, monthly: 1, never: 12 },
      numbered: true,
      version: 5,
    });
  });

  it('says a series moved on since the form opened rather than writing its number back', async () => {
    const changes = { format: 'F-{SEQ}', nextNumber: 2, resetPeriod: 'never' } as const;
    const pending = api.reviseNumberingSeries('c1', 's1', changes, 1);
    http
      .expectOne('/api/companies/c1/numbering-series/s1')
      .flush(
        { type: '/problems/record-changed', status: 409 },
        { status: 409, statusText: 'Conflict' },
      );

    await expect(pending).rejects.toMatchObject({ code: 'record_changed' });
  });

  it('reads a format that could print another series’ numbers as a refusal said under the format', async () => {
    const changes = { format: 'F-{SEQ}', nextNumber: 2, resetPeriod: 'never' } as const;
    const pending = api.reviseNumberingSeries('c1', 's1', changes, 1);
    const params = { establishment: '000', format: 'F-{SEQ}' };
    const overlap = {
      propertyPath: 'format',
      message: 'x',
      payload: { reason: 'series_format_overlaps', params },
    };
    const request = http.expectOne('/api/companies/c1/numbering-series/s1');
    request.flush({ violations: [overlap] }, { status: 409, statusText: 'Conflict' });

    await expect(pending).rejects.toMatchObject({
      code: 'invalid',
      refusals: [{ field: 'format', reason: 'series_format_overlaps', params }],
    });
  });

  it('keeps a reset period it does not know from reaching the page', async () => {
    const pending = api.numberingSeries('c1');
    http
      .expectOne('/api/companies/c1/numbering-series')
      .flush([{ id: 's1', documentType: 'invoice', resetPeriod: 'weekly' }]);

    expect((await pending)[0]?.resetPeriod).toBe('yearly');
  });
});
